<?php
// =========================================================
// scripts/_mail_fake_imap.php — Test için bellek içi SAHTE IMAP sunucusu (include-only).
// MailStream arayüzünü uygular; gerçek sunucunun önemli davranışlarını taklit eder:
//  • "UID n:*" tuzağı (n son UID'den büyükse son mesajı yine döndürür)
//  • literal ({n}\r\n…) biçimli FETCH yanıtları, BODY.PEEK[] → BODY[], kısmi <0.N> → <0>
//  • AUTHENTICATE PLAIN devam isteği (+), LOGIN, EXAMINE (UIDVALIDITY/UIDNEXT/EXISTS)
//  • hata enjeksiyonu: yanlış şifre, bağlantı kopması, yarım literal, UIDVALIDITY değişimi
// $received tüm istemci komutlarını tutar → testler UNSEEN/STORE/\Seen DEĞİŞTİRİLMEDİĞİNİ denetler.
// Yazma katmanı (config/mail_imap_yaz.php) için: LIST (+ RETURN (SPECIAL-USE)), SELECT (READ-WRITE), STATUS,
// UID STORE / COPY / MOVE (COPYUID) / EXPUNGE, düz EXPUNGE (testler GÖNDERİLMEDİĞİNİ denetler). Yetenekler
// cfg['caps'] ile aç/kapa (MOVE / UIDPLUS / SPECIAL-USE). Çok klasörlü kip cfg['klasorler'] anahtarları KABLO
// adıdır (mUTF-7, ör. mail_imap_utf7_encode('Gönderilmiş')); boşluklu adlar desteklenir. Klasör seçenekleri:
// 'nitelik' => ['\Sent'] (SPECIAL-USE yoksa gizlenir) · 'uidvalidity' · 'uidnext'. cfg: 'ayirac' (LIST ayırıcısı,
// null = NIL), 'liste_ham' (LIST'e olduğu gibi eklenen ham satırlar, literal olabilir), 'status_literal',
// 'copyuid_etiketli' (MOVE'da COPYUID'i etiketli OK'ye koy), 'select_salt_okunur'.
// =========================================================
declare(strict_types=1);

final class FakeMailStream implements MailStream
{
    public array $received = [];
    public ?FakeMailStream $kok = null;
    /** APPEND ile alınan mesajlar: [['klasor'=>, 'bayrak'=>, 'ham'=>]] */
    public array $eklenen = [];
    private ?array $appendBekle = null;   // şablon sunucu: her bağlantının komutları buraya da yazılır
    public bool $kapandi = false;
    public ?string $secili = null;          // çok klasörlü kip: şu an EXAMINE edilen klasör
    public bool $yazilabilir = false;       // SELECT ile (READ-WRITE) açıldı mı
    private string $in = '';
    private string $out = '';
    private ?string $bekleyenTag = null;   // AUTHENTICATE devam bekliyor
    private int $komutSayisi = 0;
    private bool $dusuruldu = false;
    public array $mesajlar;                // uid => ['raw'=>, 'flags'=>[], 'date'=>]

    /** @param array $cfg user,pass,uidvalidity,mesajlar,caps,auth_plain,drop_after,drop_in_fetch,uidnext */
    public function __construct(public array $cfg)
    {
        $this->cfg += ['user' => 'u', 'pass' => 'p', 'uidvalidity' => 1000, 'caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'UIDPLUS'],
            'drop_after' => null, 'drop_in_fetch' => false, 'uidnext' => null, 'bye_on_fetch' => false];
        $this->mesajlar = $cfg['mesajlar'] ?? [];
        $this->out = "* OK [CAPABILITY IMAP4rev1] Fake ready\r\n";
    }

    public function readLine(int $max): ?string
    {
        if ($this->dusuruldu) return null;
        $p = strpos($this->out, "\r\n");
        if ($p === false) return null;
        $l = substr($this->out, 0, $p);
        $this->out = substr($this->out, $p + 2);
        // Gerçek akış (MailSocketStream) gibi satır sınırını uygular: uzun SEARCH yanıtı testleri ancak böyle anlamlıdır.
        if (strlen($l) > $max + 2) throw new MailImapException('limit', 'Sunucu satırı çok uzun.');
        $this->enUzunSatir = max($this->enUzunSatir, strlen($l));
        if ($this->kok) $this->kok->enUzunSatir = max($this->kok->enUzunSatir, strlen($l));
        return $l;
    }
    public int $enUzunSatir = 0;
    public function readBytes(int $n): ?string
    {
        if ($this->dusuruldu) return null;
        if (strlen($this->out) < $n) { $this->out = ''; return null; }
        $b = substr($this->out, 0, $n);
        $this->out = substr($this->out, $n);
        return $b;
    }
    public function startTls(): bool { return true; }
    public function close(): void { $this->kapandi = true; }

    public function write(string $data): void
    {
        $this->in .= $data;
        if ($this->appendBekle !== null) {   // APPEND literal'i: n bayt + CRLF
            $n = $this->appendBekle['n'];
            if (strlen($this->in) < $n + 2) return;
            $ham = substr($this->in, 0, $n); $this->in = substr($this->in, $n + 2);
            $kayit = ['klasor' => $this->appendBekle['klasor'], 'bayrak' => $this->appendBekle['bayrak'], 'ham' => $ham];
            $this->eklenen[] = $kayit; if ($this->kok) $this->kok->eklenen[] = $kayit;
            $tag = $this->appendBekle['tag']; $this->appendBekle = null;
            $kad = $kayit['klasor'];
            if (isset($this->cfg['klasorler'][$kad])) {   // çok klasörlü kip: mesaj gerçekten klasöre girer, gerçek APPENDUID
                $uid = $this->klasorUidNext($kad);
                $msj = $this->klasorMesajlar($kad);
                $msj[$uid] = ['raw' => $ham, 'flags' => preg_split('/\s+/', trim($kayit['bayrak'])) ?: [], 'date' => gmdate('Y-m-d H:i:s')];
                $msj[$uid]['flags'] = array_values(array_filter($msj[$uid]['flags'], static fn($x) => $x !== ''));
                $this->klasorYaz($kad, $msj, $uid + 1);
                $this->cevap("$tag OK [APPENDUID " . $this->klasorUidv($kad) . " $uid] APPEND completed\r\n");
                return;
            }
            $this->cevap("$tag OK [APPENDUID 1 1] APPEND completed\r\n");
            return;
        }
        while (($p = strpos($this->in, "\r\n")) !== false) {
            $satir = substr($this->in, 0, $p);
            $this->in = substr($this->in, $p + 2);
            $this->isle($satir);
        }
    }

    private function cevap(string $s): void
    {
        if (!empty($this->cfg['inject_tag'])) $s = "A999 OK injected\r\n" . $s;   // araya sahte etiketli satır sokan kötü sunucu
        $this->out .= $s;
    }
    private function kaydet(string $s): void { $this->received[] = $s; if ($this->kok) $this->kok->received[] = $s; }

    /** Yeni bağlantı: aynı posta kutusu ve ayarlar, TAZE oturum (selamlama, sayaçlar). */
    public function yeniBaglanti(): self
    {
        $c = new self($this->cfg + ['mesajlar' => $this->mesajlar]);
        $c->mesajlar = $this->mesajlar;
        $c->kok = $this;
        return $c;
    }

    private function isle(string $satir): void
    {
        if ($this->bekleyenTag !== null) {   // AUTHENTICATE PLAIN ikinci adım: base64 kimlik
            $tag = $this->bekleyenTag; $this->bekleyenTag = null;
            $this->kaydet('[auth-data]');
            $p = explode("\0", (string)base64_decode($satir));
            $ok = ($p[1] ?? '') === $this->cfg['user'] && ($p[2] ?? '') === $this->cfg['pass'];
            $this->cevap($ok ? "$tag OK Authenticated\r\n" : "$tag NO [AUTHENTICATIONFAILED] Invalid credentials\r\n");
            return;
        }
        $this->kaydet($satir);
        $this->komutSayisi++;
        if ($this->cfg['drop_after'] !== null && $this->komutSayisi > $this->cfg['drop_after']) { $this->dusuruldu = true; return; }
        if (!preg_match('/^(\S+)\s+(\S+)\s*(.*)$/', $satir, $m)) { return; }
        [, $tag, $verb, $arg] = $m;
        $verb = strtoupper($verb);
        switch ($verb) {
            case 'CAPABILITY':
                $this->cevap('* CAPABILITY ' . implode(' ', $this->cfg['caps']) . "\r\n$tag OK done\r\n");
                break;
            case 'STARTTLS':
                $this->cevap("$tag OK Begin TLS\r\n");
                break;
            case 'AUTHENTICATE':
                $this->bekleyenTag = $tag;
                $this->cevap("+ \r\n");
                break;
            case 'LOGIN':
                preg_match('/^"((?:[^"\\\\]|\\\\.)*)"\s+"((?:[^"\\\\]|\\\\.)*)"$/', $arg, $mm);
                $u = stripcslashes($mm[1] ?? ''); $pw = stripcslashes($mm[2] ?? '');
                $this->cevap($u === $this->cfg['user'] && $pw === $this->cfg['pass'] ? "$tag OK logged in\r\n" : "$tag NO [AUTHENTICATIONFAILED] bad login\r\n");
                break;
            case 'EXAMINE': case 'SELECT':
                // Çok klasörlü kip (cfg['klasorler'] = ad => ['mesajlar'=>…, 'uidvalidity'=>…]): seçilen klasörün mesajlarına geçilir.
                // Tek klasörlü eski testler cfg['klasorler'] vermez → davranış aynı kalır. Listede olmayan klasör NO döner (gerçek sunucu gibi).
                $uidvKlasor = $this->cfg['uidvalidity'];
                if (isset($this->cfg['klasorler']) && preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $arg, $km)) {
                    $kad = stripcslashes($km[1]);
                    if (!isset($this->cfg['klasorler'][$kad])) { $this->cevap("$tag NO [NONEXISTENT] Mailbox does not exist\r\n"); break; }
                    $this->mesajlar = $this->cfg['klasorler'][$kad]['mesajlar'] ?? [];
                    $uidvKlasor = $this->cfg['klasorler'][$kad]['uidvalidity'] ?? $uidvKlasor;
                    $this->secili = $kad;
                }
                $uids = array_keys($this->mesajlar); $max = $uids ? max($uids) : 0;
                $yaz = $verb === 'SELECT' && empty($this->cfg['select_salt_okunur']);
                $this->yazilabilir = $yaz;
                $uidnext = ($this->secili !== null && isset($this->cfg['klasorler'][$this->secili]['uidnext'])) ? $this->klasorUidNext($this->secili) : ($this->cfg['uidnext'] ?? $max + 1);
                $this->cevap('* ' . count($uids) . " EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY {$uidvKlasor}] ok\r\n"
                    . '* OK [UIDNEXT ' . $uidnext . "] next\r\n* FLAGS (\\Seen \\Answered)\r\n"
                    . ($yaz ? "$tag OK [READ-WRITE] selected\r\n" : "$tag OK [READ-ONLY] examined\r\n"));
                break;
            case 'LIST':
                $this->listeKomutu($tag, $arg);
                break;
            case 'STATUS':
                $this->durumKomutu($tag, $arg);
                break;
            case 'EXPUNGE':   // düz EXPUNGE: TÜM \Deleted mesajları siler (istemci bunu ASLA göndermemeli; testler denetler)
                if (!$this->yazilabilir) { $this->cevap("$tag NO [READ-ONLY] mailbox is read-only\r\n"); break; }
                $this->sil($this->deletedOlanlar(array_keys($this->mesajlar)));
                $this->cevap("$tag OK Expunge completed\r\n");
                break;
            case 'UID':
                $this->uidKomutu($tag, $arg);
                break;
            case 'APPEND':
                if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"\s+\(([^)]*)\)\s+\{(\d+)\}$/', $arg, $mm)) { $mm[1] = stripcslashes($mm[1]); $this->appendBekle = ['tag' => $tag, 'klasor' => $mm[1], 'bayrak' => $mm[2], 'n' => (int)$mm[3]]; $this->cevap("+ Ready for literal data\r\n"); if (!empty($this->cfg['double_continuation'])) $this->cevap("+ Ready again\r\n"); }
                else $this->cevap("$tag BAD APPEND syntax\r\n");
                break;
            case 'LOGOUT':
                $this->cevap("* BYE bye\r\n$tag OK logged out\r\n");
                break;
            default:
                $this->cevap("$tag BAD unknown command\r\n");
        }
    }

    // ── Çok klasörlü kip yardımcıları (yazma testleri) ─────────────────────────
    private function yetenek(string $c): bool { return in_array($c, $this->cfg['caps'], true); }
    private function klasorMesajlar(string $ad): array { return $this->cfg['klasorler'][$ad]['mesajlar'] ?? []; }
    private function klasorUidv(string $ad): int { return (int)($this->cfg['klasorler'][$ad]['uidvalidity'] ?? $this->cfg['uidvalidity']); }
    private function klasorUidNext(string $ad): int
    {
        $u = array_keys($this->klasorMesajlar($ad));
        return max((int)($this->cfg['klasorler'][$ad]['uidnext'] ?? 0), $u ? max($u) + 1 : 1);
    }
    /** Klasör içeriğini yazar (bu bağlantı + şablon sunucu); seçili klasörse $mesajlar da güncellenir. */
    private function klasorYaz(string $ad, array $mesajlar, ?int $uidnext = null): void
    {
        foreach (array_filter([$this, $this->kok]) as $h) {
            if (!isset($h->cfg['klasorler'][$ad])) $h->cfg['klasorler'][$ad] = [];
            $h->cfg['klasorler'][$ad]['mesajlar'] = $mesajlar;
            if ($uidnext !== null) $h->cfg['klasorler'][$ad]['uidnext'] = max($uidnext, (int)($h->cfg['klasorler'][$ad]['uidnext'] ?? 0));
        }
        if ($this->secili === $ad) $this->mesajlar = $mesajlar;
    }
    /** Seçili klasörün mesajlarını yazar (tek klasörlü kipte $mesajlar + şablon). */
    private function seciliYaz(array $mesajlar): void
    {
        if ($this->secili !== null) { $this->klasorYaz($this->secili, $mesajlar); return; }
        $this->mesajlar = $mesajlar;
        if ($this->kok) $this->kok->mesajlar = $mesajlar;
    }
    private function deletedOlanlar(array $uids): array
    {
        return array_values(array_filter($uids, fn($u) => isset($this->mesajlar[$u]) && in_array('\Deleted', $this->mesajlar[$u]['flags'] ?? [], true)));
    }
    /** Seçili klasörden UID'leri kaldırır, "* n EXPUNGE" (sıra numarası, büyükten küçüğe) basar. */
    private function sil(array $uids): void
    {
        $sira = array_keys($this->mesajlar); sort($sira);
        $sn = [];
        foreach ($uids as $u) { $i = array_search($u, $sira, true); if ($i !== false) $sn[] = $i + 1; }
        rsort($sn);
        $m = $this->mesajlar;
        foreach ($uids as $u) unset($m[$u]);
        $this->seciliYaz($m);
        foreach ($sn as $n) $this->cevap("* $n EXPUNGE\r\n");
    }
    private static function kumeYaz(array $uids): string
    {
        $p = []; $i = 0; $n = count($uids);
        while ($i < $n) { $j = $i; while ($j + 1 < $n && $uids[$j + 1] === $uids[$j] + 1) $j++; $p[] = $i === $j ? (string)$uids[$i] : $uids[$i] . ':' . $uids[$j]; $i = $j + 1; }
        return implode(',', $p);
    }
    private static function kabloAd(string $ad): string { return '"' . addcslashes($ad, "\\\"") . '"'; }

    private function listeKomutu(string $tag, string $arg): void
    {
        if (!preg_match('/^""\s+"\*"(?:\s+RETURN\s+\(SPECIAL-USE\))?$/i', $arg)) { $this->cevap("$tag BAD LIST syntax\r\n"); return; }
        if (stripos($arg, 'RETURN') !== false && !$this->yetenek('SPECIAL-USE')) { $this->cevap("$tag BAD RETURN not supported\r\n"); return; }
        $ayr = array_key_exists('ayirac', $this->cfg) ? $this->cfg['ayirac'] : '.';
        $ozelNit = ['\Sent', '\Trash', '\Drafts', '\Junk', '\Archive', '\All', '\Flagged'];
        $adlar = isset($this->cfg['klasorler']) ? array_keys($this->cfg['klasorler']) : ['INBOX'];
        foreach ($adlar as $ad) {
            $nit = $this->cfg['klasorler'][$ad]['nitelik'] ?? [];
            if (!$this->yetenek('SPECIAL-USE')) $nit = array_values(array_diff($nit, $ozelNit));
            $nit[] = '\HasNoChildren';
            $this->cevap('* LIST (' . implode(' ', $nit) . ') ' . ($ayr === null ? 'NIL' : self::kabloAd($ayr)) . ' ' . self::kabloAd((string)$ad) . "\r\n");
        }
        foreach ($this->cfg['liste_ham'] ?? [] as $l) $this->cevap($l . "\r\n");
        $this->cevap("$tag OK List completed\r\n");
    }

    private function durumKomutu(string $tag, string $arg): void
    {
        if (!preg_match('/^"((?:[^"\\\\]|\\\\.)*)"\s+\(([A-Z ]+)\)$/i', $arg, $m)) { $this->cevap("$tag BAD STATUS syntax\r\n"); return; }
        $ad = stripcslashes($m[1]);
        if (!isset($this->cfg['klasorler'][$ad])) { $this->cevap("$tag NO [NONEXISTENT] Mailbox does not exist\r\n"); return; }
        $msj = $this->klasorMesajlar($ad);
        $okunmamis = count(array_filter($msj, static fn($x) => !in_array('\Seen', $x['flags'] ?? [], true)));
        $deger = ['MESSAGES' => count($msj), 'UNSEEN' => $okunmamis, 'UIDNEXT' => $this->klasorUidNext($ad), 'UIDVALIDITY' => $this->klasorUidv($ad)];
        $p = [];
        foreach (preg_split('/\s+/', strtoupper(trim($m[2]))) as $k) if (isset($deger[$k])) $p[] = "$k {$deger[$k]}";
        $adYaz = !empty($this->cfg['status_literal']) ? '{' . strlen($ad) . "}\r\n" . $ad : self::kabloAd($ad);
        $this->cevap("* STATUS $adYaz (" . implode(' ', $p) . ")\r\n$tag OK Status completed\r\n");
    }

    /** UID STORE / COPY / MOVE / EXPUNGE */
    private function uidYazma(string $tag, string $verb, string $arg): void
    {
        $uids = array_keys($this->mesajlar); sort($uids);
        if ($verb === 'STORE') {
            if (!preg_match('/^(\S+)\s+([+-]?)FLAGS(\.SILENT)?\s+\(([^)]*)\)$/i', $arg, $m)) { $this->cevap("$tag BAD STORE syntax\r\n"); return; }
            if (!$this->yazilabilir) { $this->cevap("$tag NO [READ-ONLY] mailbox is read-only\r\n"); return; }
            $bay = array_values(array_filter(preg_split('/\s+/', trim($m[4])) ?: [], static fn($x) => $x !== ''));
            $msj = $this->mesajlar; $yanit = '';
            foreach ($this->kume($m[1], $uids) as $u) {
                if (!isset($msj[$u])) continue;
                $f = $msj[$u]['flags'] ?? [];
                if ($m[2] === '+') $f = array_values(array_unique(array_merge($f, $bay)));
                elseif ($m[2] === '-') $f = array_values(array_diff($f, $bay));
                else $f = $bay;
                $msj[$u]['flags'] = $f;
                if ($m[3] === '') $yanit .= '* ' . (array_search($u, $uids, true) + 1) . " FETCH (UID $u FLAGS (" . implode(' ', $f) . "))\r\n";
            }
            $this->seciliYaz($msj);
            $this->cevap($yanit . "$tag OK Store completed\r\n");
            return;
        }
        if ($verb === 'EXPUNGE') {
            if (!$this->yetenek('UIDPLUS')) { $this->cevap("$tag BAD UID EXPUNGE requires UIDPLUS\r\n"); return; }
            if (!$this->yazilabilir) { $this->cevap("$tag NO [READ-ONLY] mailbox is read-only\r\n"); return; }
            $this->sil($this->deletedOlanlar($this->kume(trim($arg), $uids)));
            $this->cevap("$tag OK Expunge completed\r\n");
            return;
        }
        // COPY / MOVE <set> "hedef"
        if (!preg_match('/^(\S+)\s+"((?:[^"\\\\]|\\\\.)*)"$/', $arg, $m)) { $this->cevap("$tag BAD $verb syntax\r\n"); return; }
        if ($verb === 'MOVE' && !$this->yetenek('MOVE')) { $this->cevap("$tag BAD unknown command\r\n"); return; }
        if ($verb === 'MOVE' && !$this->yazilabilir) { $this->cevap("$tag NO [READ-ONLY] mailbox is read-only\r\n"); return; }
        $hedef = stripcslashes($m[2]);
        if (!isset($this->cfg['klasorler'][$hedef])) { $this->cevap("$tag NO [TRYCREATE] Mailbox does not exist\r\n"); return; }
        if ($hedef === $this->secili) { $this->cevap("$tag NO same mailbox\r\n"); return; }
        $kaynak = array_values(array_filter($this->kume($m[1], $uids), fn($u) => isset($this->mesajlar[$u])));
        sort($kaynak);
        $hm = $this->klasorMesajlar($hedef); $yeni = $this->klasorUidNext($hedef); $dst = [];
        foreach ($kaynak as $u) {
            $kopya = $this->mesajlar[$u];
            $kopya['flags'] = array_values(array_diff($kopya['flags'] ?? [], ['\Deleted']));
            $hm[$yeni] = $kopya; $dst[] = $yeni; $yeni++;
        }
        $this->klasorYaz($hedef, $hm, $yeni);
        $kod = ($kaynak && $this->yetenek('UIDPLUS')) ? '[COPYUID ' . $this->klasorUidv($hedef) . ' ' . self::kumeYaz($kaynak) . ' ' . self::kumeYaz($dst) . '] ' : '';
        if ($verb === 'COPY') { $this->cevap("$tag OK {$kod}Copy completed\r\n"); return; }
        $etiketli = !empty($this->cfg['copyuid_etiketli']);
        if ($kod !== '' && !$etiketli) $this->cevap("* OK {$kod}Moved UIDs.\r\n");
        $this->sil($kaynak);
        $this->cevap("$tag OK " . ($etiketli ? $kod : '') . "Move completed\r\n");
    }

    private function uidKomutu(string $tag, string $arg): void
    {
        if (preg_match('/^(STORE|COPY|MOVE|EXPUNGE)\s+(.*)$/is', $arg, $w)) { $this->uidYazma($tag, strtoupper($w[1]), $w[2]); return; }
        if (!preg_match('/^(SEARCH|FETCH)\s+(.*)$/is', $arg, $m)) { $this->cevap("$tag BAD\r\n"); return; }
        $uids = array_keys($this->mesajlar); sort($uids);
        $max = $uids ? max($uids) : 0;
        if (strtoupper($m[1]) === 'SEARCH') {
            $kriter = $m[2]; $sec = [];
            if (preg_match('/^UID (\d+):(\d+|\*)$/', $kriter, $k)) {
                $a = (int)$k[1]; $b = $k[2] === '*' ? PHP_INT_MAX : (int)$k[2];
                foreach ($uids as $u) if ($u >= $a && $u <= $b) $sec[] = $u;
                // RFC 3501 tuzağı: n:* aralığı DAİMA en az bir mesaj içerir (en büyük UID).
                if ($k[2] === '*' && !$sec && $uids) $sec[] = $max;
            } elseif (preg_match('/^SINCE (\d{2})-([A-Za-z]{3})-(\d{4})$/', $kriter, $k)) {
                $ts = strtotime("{$k[1]} {$k[2]} {$k[3]} 00:00:00 UTC");
                foreach ($uids as $u) if (strtotime($this->mesajlar[$u]['date'] ?? 'now') >= $ts) $sec[] = $u;
            } elseif ($kriter === 'ALL') { $sec = $uids; }
            $this->cevap('* SEARCH' . ($sec ? ' ' . implode(' ', $sec) : '') . "\r\n$tag OK SEARCH completed\r\n");
            return;
        }
        // FETCH <set> (<items>)
        if (!preg_match('/^(\S+)\s+\((.*)\)$/s', $m[2], $f)) { $this->cevap("$tag BAD\r\n"); return; }
        $set = $this->kume($f[1], $uids); $items = $f[2];
        if ($this->cfg['bye_on_fetch'] && str_contains($items, 'BODY.PEEK[')) { $this->cevap("* BYE server shutting down\r\n"); return; }
        foreach ($set as $uid) {
            if (!isset($this->mesajlar[$uid])) continue;
            if (isset($this->cfg['fetch_kanca']) && str_contains($items, 'BODY.PEEK[')) ($this->cfg['fetch_kanca'])($uid);   // test: gövde çekimi anı
            $ms = $this->mesajlar[$uid]; $raw = $ms['raw'];
            $idx = array_search($uid, $uids, true) + 1;
            $p = ["UID $uid"];
            if (str_contains($items, 'FLAGS')) $p[] = 'FLAGS (' . implode(' ', $ms['flags'] ?? []) . ')';
            if (str_contains($items, 'INTERNALDATE')) $p[] = 'INTERNALDATE "' . gmdate('d-M-Y H:i:s', strtotime($ms['date'] ?? 'now')) . ' +0000"';
            if (str_contains($items, 'RFC822.SIZE')) $p[] = 'RFC822.SIZE ' . strlen($raw);
            $lit = '';
            if (str_contains($items, 'BODY.PEEK[]')) { $p[] = 'BODY[] {' . strlen($raw) . "}\r\n" . $raw; }
            if (preg_match('/BODY\.PEEK\[HEADER\]/', $items)) {
                $h = substr($raw, 0, (int)strpos($raw, "\r\n\r\n") + 4);
                $p[] = 'BODY[HEADER] {' . strlen($h) . "}\r\n" . $h;
            }
            if (preg_match('/BODY\.PEEK\[TEXT\]<0\.(\d+)>/', $items, $tm)) {
                $t = substr($raw, (int)strpos($raw, "\r\n\r\n") + 4); $t = substr($t, 0, (int)$tm[1]);
                $p[] = 'BODY[TEXT]<0> {' . strlen($t) . "}\r\n" . $t;
            }
            if (preg_match('/BODY\.PEEK\[(\d+(?:\.\d+)*)\]/', $items, $pm)) {
                $parca = $this->mesajlar[$uid]['parcalar'][$pm[1]] ?? '';
                $p[] = "BODY[{$pm[1]}] {" . strlen($parca) . "}\r\n" . $parca;
            }
            $yanit = "* $idx FETCH (" . implode(' ', $p) . ")\r\n";
            if ($this->cfg['drop_in_fetch'] && str_contains($items, 'BODY.PEEK[')) {
                // Literal'in yarısında bağlantı kopar
                $this->out .= substr($yanit, 0, (int)(strlen($yanit) / 2));
                $this->dusuruldu = true; return;
            }
            $this->cevap($yanit);
        }
        $this->cevap("$tag OK FETCH completed\r\n");
    }

    private function kume(string $set, array $uids): array
    {
        $out = []; $max = $uids ? max($uids) : 0;
        foreach (explode(',', $set) as $r) {
            if (preg_match('/^(\d+):(\d+|\*)$/', $r, $m)) {
                $a = (int)$m[1]; $b = $m[2] === '*' ? $max : (int)$m[2];
                for ($u = $a; $u <= $b && $u - $a < 100000; $u++) $out[] = $u;
            } elseif (ctype_digit($r)) $out[] = (int)$r;
        }
        return $out;
    }
}

/** Basit RFC822 mesajı üretici (test). */
function mail_test_raw(array $o = []): string
{
    $o += ['from' => 'Ahmet <ahmet@musteri.com>', 'to' => 'info@asya.com', 'subject' => 'Test', 'msgid' => '<m' . uniqid() . '@musteri.com>',
        'date' => 'Mon, 05 Oct 2026 10:00:00 +0300', 'body' => "Merhaba\r\nDünya", 'extra' => [], 'ctype' => 'text/plain; charset=UTF-8', 'cte' => '8bit'];
    $h = ["From: {$o['from']}", "To: {$o['to']}", "Subject: {$o['subject']}", "Date: {$o['date']}"];
    if ($o['msgid'] !== null) $h[] = "Message-ID: {$o['msgid']}";
    foreach ($o['extra'] as $x) $h[] = $x;
    $h[] = 'MIME-Version: 1.0'; $h[] = "Content-Type: {$o['ctype']}"; $h[] = "Content-Transfer-Encoding: {$o['cte']}";
    return implode("\r\n", $h) . "\r\n\r\n" . $o['body'];
}
