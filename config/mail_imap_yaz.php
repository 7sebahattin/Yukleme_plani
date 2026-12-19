<?php
// =========================================================
// config/mail_imap_yaz.php — IMAP YAZMA katmanı (webmail F2)
//
// Sahip kararı (2026-12-19): sil / taşı / okundu işaretleri GERÇEK posta sunucusuna da yansır
// (Roundcube'da aynı görünür). Senkron yolu (config/mail_imap.php + config/mail_sync.php) SALT
// OKUNUR kalır (EXAMINE + BODY.PEEK); sunucu durumunu değiştiren komutlar YALNIZ bu dosyadadır:
//   SELECT · UID STORE (+/-FLAGS.SILENT) · UID MOVE · UID COPY · UID EXPUNGE · LIST · STATUS
// Düz EXPUNGE ASLA gönderilmez (başka istemcinin \Deleted işaretlediği mesajları da silerdi);
// kalıcı silme yalnız UIDPLUS varsa UID EXPUNGE ile, yalnız verilen UID'lere uygulanır.
// mail_sync.php bu dosyayı require ETMEZ (scripts/mail_gate_static_smoke.php denetler).
//
// Klasör adları UTF-8 alınır/verilir; kabloda mUTF-7 (mail_imap_utf7_encode/_decode) + quoted.
// Taşıma katmanı MailStream → testte sahte sunucu (scripts/_mail_fake_imap.php).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/mail_imap.php';

/** İzinli sistem bayrakları (UID STORE). Anahtar: büyük harf, değer: kanonik yazım. */
const MAIL_IMAP_BAYRAKLAR = ['\\SEEN' => '\\Seen', '\\FLAGGED' => '\\Flagged', '\\ANSWERED' => '\\Answered', '\\DELETED' => '\\Deleted', '\\DRAFT' => '\\Draft'];

/** Tek komutta gönderilen en çok UID (uzun komut satırı + sunucu sınırlarına karşı). */
const MAIL_IMAP_PARCA = 500;

/** Karşılaştırma için katlama: Türkçe büyük/küçük + aksan (Gönderilmiş ≈ gonderilmis, Çöp ≈ cop, İstenmeyen ≈ istenmeyen). */
function mail_klasor_katla(string $s): string
{
    $s = str_replace(['İ', 'I', 'ı'], 'i', trim($s));
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, ['ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
    return (string)preg_replace('/[\s_-]+/u', ' ', $s);
}

/**
 * Klasörün rolünü tahmin eder: inbox | sent | drafts | trash | junk | archive | custom.
 * Önce SPECIAL-USE niteliği ($ozel), sonra ad yedeği (büyük/küçük ve Türkçe karakter duyarsız;
 * "INBOX." / "INBOX/" ön eki ve herhangi bir tek karakterli ayırıcı kabul edilir). Alt klasörler
 * (ör. "Archive/2024") özel klasördür → custom.
 */
function mail_klasor_rol_tahmin(string $ad, ?string $ozel): string
{
    if (in_array($ozel, ['sent', 'drafts', 'trash', 'junk', 'archive'], true)) return $ozel;
    $ad = trim($ad);
    if (strcasecmp($ad, 'INBOX') === 0) return 'inbox';
    // "INBOX<ayırıcı>" ya da "[Gmail]<ayırıcı>" ön eki (ayırıcı: harf/rakam/boşluk olmayan tek karakter)
    $kok = (string)preg_replace('/^(?:INBOX|\[(?:Gmail|Google Mail)\])[^\p{L}\p{N}\s]/iu', '', $ad);
    $k = mail_klasor_katla($kok);
    static $adlar = [
        'sent'    => ['sent', 'sent items', 'sent messages', 'sent mail', 'gonderilmis', 'gonderilenler', 'gonderilen', 'gonderilmis ogeler', 'gonderilen ogeler', 'giden', 'giden kutusu'],
        'trash'   => ['trash', 'deleted items', 'deleted messages', 'deleted', 'bin', 'cop', 'cop kutusu', 'silinmis', 'silinmis ogeler', 'silinenler'],
        'drafts'  => ['drafts', 'draft', 'taslak', 'taslaklar'],
        'junk'    => ['junk', 'spam', 'junk e mail', 'junk email', 'junk mail', 'bulk mail', 'istenmeyen', 'istenmeyen e posta', 'istenmeyen posta', 'gereksiz', 'gereksiz e posta'],
        'archive' => ['archive', 'archives', 'arsiv', 'arsivler'],
    ];
    foreach ($adlar as $rol => $liste) {
        if (in_array($k, $liste, true)) return $rol;
    }
    return 'custom';
}

/** IMAP sequence-set'i (yalnız sayı ve n:m) listeye açar; '*' ya da bozuk parça → null. En çok $sinir öğe. */
function mail_imap_kume_ac(string $kume, int $sinir = 100000): ?array
{
    $out = [];
    foreach (explode(',', trim($kume)) as $p) {
        if (preg_match('/^(\d{1,10})$/', $p, $m)) { $out[] = (int)$m[1]; }
        elseif (preg_match('/^(\d{1,10}):(\d{1,10})$/', $p, $m)) {
            $a = (int)$m[1]; $b = (int)$m[2];
            if ($a > $b) [$a, $b] = [$b, $a];
            if ($b - $a + 1 + count($out) > $sinir) return null;
            for ($u = $a; $u <= $b; $u++) $out[] = $u;
        } else return null;
        if (count($out) > $sinir) return null;
    }
    return $out;
}

/**
 * COPYUID yanıt kodunu çözer: "[COPYUID 1001 4:6,9 21:24]" → ['uidv'=>1001, 'eslesme'=>[4=>21,5=>22,6=>23,9=>24]].
 * @param string $metin yanıt kodunu içeren metin (untagged OK ya da etiketli OK'nin metni)
 */
function mail_imap_copyuid_coz(string $metin): ?array
{
    if (!preg_match('/\[COPYUID (\d{1,10}) ([0-9:,]+) ([0-9:,]+)\]/i', $metin, $m)) return null;
    $kaynak = mail_imap_kume_ac($m[2]); $hedef = mail_imap_kume_ac($m[3]);
    if ($kaynak === null || $hedef === null || count($kaynak) !== count($hedef) || (int)$m[1] <= 0) return null;
    return ['uidv' => (int)$m[1], 'eslesme' => array_combine($kaynak, $hedef)];
}

class MailImapYazici extends MailImapClient
{
    public function yetenekVar(string $ad): bool
    {
        return in_array(strtoupper($ad), $this->yetenekler, true);
    }

    /** Klasör adı doğrulama + kablo biçimi (mUTF-7, quoted). */
    private function klasorKablo(string $klasor): string
    {
        if ($klasor === '' || strlen($klasor) > 1000 || preg_match('/[\r\n\0]/', $klasor)) throw new MailImapException('bad', 'Geçersiz klasör adı.');
        return $this->astring(mail_imap_utf7_encode($klasor));
    }

    /**
     * UID listesini doğrular: yalnız pozitif tam sayı (ya da yalnız rakamdan oluşan dizge), ≤ 2^32-1.
     * @return list<int> artan, tekrarsız
     */
    public static function uidDogrula(array $uids): array
    {
        $out = [];
        foreach ($uids as $u) {
            if (is_string($u) && preg_match('/^[0-9]{1,10}$/', $u)) $u = (int)$u;
            if (!is_int($u) || $u <= 0 || $u > 4294967295) throw new MailImapException('bad', 'Geçersiz UID.');
            $out[$u] = true;
        }
        $out = array_keys($out);
        sort($out, SORT_NUMERIC);
        return $out;
    }

    /** @return list<string> kanonik bayraklar; beyaz liste dışı → bad */
    public static function bayrakDogrula(array $bayraklar): array
    {
        $out = [];
        foreach ($bayraklar as $b) {
            $k = is_string($b) ? strtoupper(trim($b)) : '';
            if (!isset(MAIL_IMAP_BAYRAKLAR[$k])) throw new MailImapException('bad', 'İzin verilmeyen bayrak.');
            $out[MAIL_IMAP_BAYRAKLAR[$k]] = true;
        }
        if (!$out) throw new MailImapException('bad', 'Bayrak verilmedi.');
        return array_keys($out);
    }

    /** Klasör listesi alınırken sunucunun SPECIAL-USE niteliğinden rol. */
    private static function ozelNitelik(array $nitelik): ?string
    {
        static $harita = ['\\SENT' => 'sent', '\\TRASH' => 'trash', '\\DRAFTS' => 'drafts', '\\JUNK' => 'junk', '\\ARCHIVE' => 'archive'];
        foreach ($nitelik as $n) {
            $k = strtoupper($n);
            if (isset($harita[$k])) return $harita[$k];
        }
        return null;
    }

    /**
     * Sunucudaki klasörler. SPECIAL-USE destekleniyorsa LIST … RETURN (SPECIAL-USE), değilse düz LIST.
     * @return list<array{ad:string,ham:string,ayirac:?string,nitelik:list<string>,ozel:?string,secilebilir:bool,rol:string}>
     */
    public function klasorListe(): array
    {
        $cmd = 'LIST "" "*"' . ($this->yetenekVar('SPECIAL-USE') ? ' RETURN (SPECIAL-USE)' : '');
        $r = $this->komut($cmd);
        $out = [];
        foreach ($r['untagged'] as $u) {
            if ($u['tip'] !== 'LIST') continue;
            $b = $u['belirtec'];
            if (!is_array($b[0] ?? null) || !array_key_exists(1, $b) || !is_string($b[2] ?? null)) continue;
            $ham = $b[2];
            if ($ham === '' || preg_match('/[\r\n\0]/', $ham)) continue;
            if (strcasecmp($ham, 'INBOX') === 0) $ham = 'INBOX';
            if (isset($out[$ham])) continue;
            $nitelik = array_values(array_filter(array_map(static fn($x) => is_string($x) ? $x : '', $b[0]), static fn($x) => $x !== ''));
            $buyuk = array_map('strtoupper', $nitelik);
            $ozel = self::ozelNitelik($nitelik);
            $ad = mail_imap_utf7_decode($ham);
            $out[$ham] = [
                'ad'          => $ad,
                'ham'         => $ham,
                'ayirac'      => is_string($b[1]) && $b[1] !== '' ? $b[1] : null,
                'nitelik'     => $nitelik,
                'ozel'        => $ozel,
                'secilebilir' => !in_array('\\NOSELECT', $buyuk, true) && !in_array('\\NONEXISTENT', $buyuk, true),
                'rol'         => mail_klasor_rol_tahmin($ad, $ozel),
            ];
            if (count($out) >= 2000) break;   // kötü/bozuk sunucuya karşı üst sınır
        }
        return array_values($out);
    }

    /**
     * Klasörü YAZILABİLİR seçer (SELECT). Sunucu READ-ONLY açarsa yazma yapılamaz → no.
     * @return array{uidvalidity:int,uidnext:int,exists:int}
     */
    public function klasorSec(string $klasor): array
    {
        $r = $this->komut('SELECT ' . $this->klasorKablo($klasor));
        $out = ['uidvalidity' => 0, 'uidnext' => 0, 'exists' => 0];
        foreach ($r['untagged'] as $u) {
            if ($u['tip'] === 'EXISTS') $out['exists'] = (int)$u['sayi'];
            if ($u['tip'] === 'OK' && ($u['belirtec'][0] ?? '') === 'UIDVALIDITY') $out['uidvalidity'] = (int)$u['belirtec'][1];
            if ($u['tip'] === 'OK' && ($u['belirtec'][0] ?? '') === 'UIDNEXT') $out['uidnext'] = (int)$u['belirtec'][1];
        }
        if ($out['uidvalidity'] <= 0) throw new MailImapException('protocol', 'Sunucu UIDVALIDITY bildirmedi; güvenli yazma yapılamaz.');
        if (preg_match('/^\[READ-ONLY\]/i', (string)$r['tamam'])) throw new MailImapException('no', 'Klasör yalnız okunabilir açıldı; değişiklik yapılamaz.');
        return $out;
    }

    /** @return list<string> ≤ MAIL_IMAP_PARCA UID'lik sequence-set parçaları */
    private static function parcalar(array $uids): array
    {
        return array_map(static fn($p) => self::uidKumesi($p), array_chunk($uids, MAIL_IMAP_PARCA));
    }

    /**
     * Bayrak ekle/kaldır (UID STORE ±FLAGS.SILENT). Bayraklar beyaz listede: \Seen \Flagged \Answered \Deleted \Draft.
     */
    public function bayrakDegistir(string $klasor, array $uids, bool $ekle, array $bayraklar): void
    {
        $uids = self::uidDogrula($uids);
        $bayraklar = self::bayrakDogrula($bayraklar);
        if (!$uids) return;
        $this->klasorSec($klasor);
        $this->storeParcali($uids, $ekle, $bayraklar);
    }

    private function storeParcali(array $uids, bool $ekle, array $bayraklar): void
    {
        $liste = implode(' ', $bayraklar);
        foreach (self::parcalar($uids) as $kume) {
            $this->komut('UID STORE ' . $kume . ' ' . ($ekle ? '+' : '-') . 'FLAGS.SILENT (' . $liste . ')');
        }
    }

    /** Yanıt kodlarından COPYUID topla (untagged OK + etiketli OK). */
    private static function copyuidTopla(array $r, array &$eslesme, ?int &$uidv): void
    {
        $metinler = [(string)$r['tamam']];
        foreach ($r['untagged'] as $u) if ($u['tip'] === 'OK') $metinler[] = (string)$u['ham'];
        foreach ($metinler as $mt) {
            $c = mail_imap_copyuid_coz($mt);
            if ($c === null) continue;
            $uidv = $c['uidv'];
            foreach ($c['eslesme'] as $k => $h) $eslesme[$k] = $h;
        }
    }

    /**
     * Mesajları başka klasöre taşır. MOVE varsa UID MOVE; yoksa UID COPY + \Deleted + (UIDPLUS varsa) UID EXPUNGE.
     * UIDPLUS yoksa kaynakta \Deleted işaretli kopya KALIR (düz EXPUNGE gönderilmez) → 'kaynakta_isaretli'.
     * @return array{eslesme:array<int,int>,hedef_uidv:?int,yontem:string,kaynakta_isaretli:list<int>}
     *         eslesme: kaynak UID → hedef UID (sunucu COPYUID bildirdiyse; yoksa boş → yeniden senkron gerekir)
     */
    public function tasi(string $kaynak, array $uids, string $hedef): array
    {
        $uids = self::uidDogrula($uids);
        $hedefKablo = $this->klasorKablo($hedef);
        $this->klasorKablo($kaynak);
        if ($kaynak === $hedef) throw new MailImapException('bad', 'Kaynak ve hedef klasör aynı.');
        $move = $this->yetenekVar('MOVE');
        $sonuc = ['eslesme' => [], 'hedef_uidv' => null, 'yontem' => $move ? 'move' : 'copy', 'kaynakta_isaretli' => []];
        if (!$uids) return $sonuc;
        $this->klasorSec($kaynak);
        $eslesme = []; $uidv = null;
        $uidplus = $this->yetenekVar('UIDPLUS');
        foreach (array_chunk($uids, MAIL_IMAP_PARCA) as $parca) {
            $kume = self::uidKumesi($parca);
            if ($move) {
                self::copyuidTopla($this->komut('UID MOVE ' . $kume . ' ' . $hedefKablo), $eslesme, $uidv);
                continue;
            }
            self::copyuidTopla($this->komut('UID COPY ' . $kume . ' ' . $hedefKablo), $eslesme, $uidv);
            $this->komut('UID STORE ' . $kume . ' +FLAGS.SILENT (\\Deleted)');
            if ($uidplus) $this->komut('UID EXPUNGE ' . $kume);
            else array_push($sonuc['kaynakta_isaretli'], ...$parca);
        }
        $sonuc['eslesme'] = $eslesme;
        $sonuc['hedef_uidv'] = $uidv;
        return $sonuc;
    }

    /**
     * Kalıcı silme: \Deleted + UID EXPUNGE (yalnız verilen UID'ler). UIDPLUS yoksa HİÇBİR şey yapmaz → false.
     */
    public function kaliciSil(string $klasor, array $uids): bool
    {
        $uids = self::uidDogrula($uids);
        $this->klasorKablo($klasor);
        if (!$this->yetenekVar('UIDPLUS')) return false;
        if (!$uids) return true;
        $this->klasorSec($klasor);
        foreach (self::parcalar($uids) as $kume) {
            $this->komut('UID STORE ' . $kume . ' +FLAGS.SILENT (\\Deleted)');
            $this->komut('UID EXPUNGE ' . $kume);
        }
        return true;
    }

    /**
     * Klasörü seçmeden sayaçlar (STATUS).
     * @return array{messages:int,unseen:int,uidnext:int,uidvalidity:int}
     */
    public function durum(string $klasor): array
    {
        $kablo = mail_imap_utf7_encode($klasor);
        $r = $this->komut('STATUS ' . $this->klasorKablo($klasor) . ' (MESSAGES UNSEEN UIDNEXT UIDVALIDITY)');
        $out = ['messages' => 0, 'unseen' => 0, 'uidnext' => 0, 'uidvalidity' => 0];
        $bulundu = null;
        foreach ($r['untagged'] as $u) {
            if ($u['tip'] !== 'STATUS' || !is_array($u['belirtec'][1] ?? null)) continue;
            $ad = $u['belirtec'][0] ?? null;
            if ($bulundu === null || $ad === $kablo || (is_string($ad) && strcasecmp($ad, 'INBOX') === 0 && strcasecmp($kablo, 'INBOX') === 0)) {
                $bulundu = $u['belirtec'][1];
                if ($ad === $kablo) break;
            }
        }
        if ($bulundu === null) throw new MailImapException('protocol', 'Sunucu STATUS yanıtı vermedi.');
        $harita = ['MESSAGES' => 'messages', 'UNSEEN' => 'unseen', 'UIDNEXT' => 'uidnext', 'UIDVALIDITY' => 'uidvalidity'];
        for ($i = 0; $i + 1 < count($bulundu); $i += 2) {
            $k = strtoupper((string)$bulundu[$i]);
            if (isset($harita[$k]) && is_string($bulundu[$i + 1]) && ctype_digit($bulundu[$i + 1])) $out[$harita[$k]] = (int)$bulundu[$i + 1];
        }
        return $out;
    }
}

/**
 * Yazma bağlantısı (MailImapYazici) kurar ve oturum açar. Senkron için mail_imap_baglan() (salt okunur) kullanılır.
 * @param array $hesap mail_hesap_cred_oku() çıktısı (şifreler çözülmüş)
 */
function mail_imap_yazici_baglan(array $hesap, ?float $timeout = null): MailImapYazici
{
    $stream = MailSocketStream::baglan((string)$hesap['imap_host'], (int)$hesap['imap_port'], (string)$hesap['imap_security'], $timeout ?? 20.0);
    $c = new MailImapYazici($stream);
    try {
        $c->baslat($hesap['imap_security'] === 'starttls');
        $c->girisYap((string)$hesap['imap_user'], (string)$hesap['imap_pass']);
    } catch (Throwable $e) {
        $c->kapatZorla();
        throw $e;
    }
    return $c;
}
