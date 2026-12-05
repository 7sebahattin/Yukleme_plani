<?php
// =========================================================
// config/logo_xml.php — Logo Go Wings XML dışa aktarımlarını okur ve hazırlık alanına (logo_ham) yazar (include-only)
//
// - Kodlama: Logo başlıkta ISO-8859-9 yazar ama içerik Windows-1254'tür. Dosya akış hâlinde (parça parça) UTF-8'e çevrilir;
//   içerik zaten geçerli UTF-8 ise çevrilmez. Tanımsız bayt (0x81 0x8D 0x8F 0x90 0x9D), U+FFFD, denetim karakteri ya da
//   çift kodlama izi ("Ä±", "ÅŸ" …) "bozuk harf" sayılır; bozuk harf > 0 ise dosya hazırlık alanına HİÇ yazılmaz.
// - Tür, dosya adından DEĞİL kök etiketten tanınır (AR_APS → cari, GL_VOUCHERS → gl_fis …).
// - .zip içindeki .xml dosyaları sırayla işlenir (diske çıkarılmaz; geçici dosya istek sonunda silinir).
// - Tekrarsızlık: (firma, dönem, tür, Logo iç referansı) anahtarı. Aynı içerik → "aynı" (yazılmaz), değişmiş içerik →
//   güncellenir ("değişen"). Aynı dosya (sha256) aynı firma/dönem/türde daha önce TAMAM yüklendiyse hiç işlenmez.
// Yazan fonksiyonlar yetki DENETLEMEZ (uç: cari_logo_kaydet.php).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/logo_aktarim_sema.php';

const LOGO_ZIP_EN_COK_DOSYA = 60;
const LOGO_ZIP_EN_COK_BAYT  = 400 * 1024 * 1024;   // açılmış toplam

/** Kök etiket → [tür, Türkçe ad]. Boş dışa aktarımlar (ör. EXIMCREDITS) tanınır ama kayıt taşımaz. @return array<string,array{0:string,1:string}> */
function logo_kok_turleri(): array
{
    return [
        'AR_APS'            => ['cari', 'Cari kartlar'],
        'GL_VOUCHERS'       => ['gl_fis', 'Muhasebe fişleri'],
        'GL_ACCOUNTS'       => ['gl_hesap', 'Muhasebe hesap planı'],
        'SALES_INVOICES'    => ['satis_fatura', 'Satış faturaları'],
        'PURCHASE_INVOICES' => ['alis_fatura', 'Satınalma faturaları'],
        'BANK_VOUCHERS'     => ['banka_fis', 'Banka fişleri'],
        'BANK_ACCOUNTS'     => ['banka_hesap', 'Banka hesapları'],
        'BANKS'             => ['banka', 'Bankalar'],
        'BANK_CREDITS'      => ['banka_kredi', 'Banka kredileri'],
        'CQPN_ROLLS'        => ['cek_bordro', 'Çek-senet bordroları'],
        'CQPN_TRANSFERS'    => ['cek_devir', 'Devir çek-senetleri'],
        'ITEMS'             => ['malzeme', 'Malzeme kartları'],
        'SAFE_DEPOSITS'     => ['kasa', 'Kasalar'],
        'SD_TRANSACTIONS'   => ['kasa_islem', 'Kasa işlemleri'],
        'OHP_ACCOUNTS'      => ['masraf_merkezi', 'Masraf merkezleri'],
        'Repayplans'        => ['geri_odeme', 'Geri ödeme planları'],
        'EXIMCREDITS'       => ['ihracat_kredi', 'İhracat kredileri'],
        'EXTYPPINV'         => ['ihr_alis_fatura', 'İhracat kayıtlı satınalma faturaları'],
        'EXTYPSINV'         => ['ihr_satis_fatura', 'İhracat kayıtlı satış faturaları'],
        'DATEDIFF_INVOICES' => ['vade_farki', 'Vade farkı faturaları'],
    ];
}

/** tür → Türkçe ad. */
function logo_tur_adi(string $tur): string
{
    foreach (logo_kok_turleri() as [$t, $ad]) if ($t === $tur) return $ad;
    return $tur;
}

/** "dd.mm.yyyy" → "yyyy-mm-dd" (geçersizse null). */
function logo_tarih(?string $s): ?string
{
    $s = trim((string)$s);
    if (!preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $s, $m)) return null;
    return checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? "$m[3]-$m[2]-$m[1]" : null;
}

/** Bir UTF-8 metindeki bozuk harf sayısı: U+FFFD + denetim karakteri + çift kodlama izi. */
function logo_bozuk_say(string $utf8): int
{
    $n = substr_count($utf8, "\u{FFFD}");
    $n += (int)preg_match_all('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $utf8);
    $n += (int)preg_match_all('/Ä±|ÅŸ|Ã§|Ã¼|Ã¶|Ä°|ÄŸ|Åž|Ã‡|Ãœ|Ã–|Äž/u', $utf8);
    return $n;
}

/**
 * Dosya gerçekten UTF-8 mi? Akış hâlinde (1 MB) denetler; çok baytlı karakterin parça sınırında bölünmesine karşı
 * her parçayı son ASCII baytından keser, kalanını sonrakine taşır.
 * @return array{utf8:bool, bildirilen:string}
 */
function logo_kodlama_bul(string $yol): array
{
    $f = fopen($yol, 'rb');
    if ($f === false) return ['utf8' => false, 'bildirilen' => ''];
    $bas = (string)fread($f, 512);
    $bildirilen = preg_match('/<\?xml[^>]*encoding=["\']([^"\']+)["\']/i', $bas, $m) ? strtoupper($m[1]) : '';
    rewind($f);
    $tasima = ''; $utf8 = true;
    while (!feof($f)) {
        $parca = $tasima . (string)fread($f, 1048576);
        if ($parca === '') break;
        if (feof($f)) { $tasima = ''; $kes = strlen($parca); }
        else {
            $kes = strlen($parca);
            while ($kes > 0 && ord($parca[$kes - 1]) >= 0x80) $kes--;
            $tasima = substr($parca, $kes);
        }
        if ($kes > 0 && preg_match('//u', substr($parca, 0, $kes)) !== 1) { $utf8 = false; break; }
        if (strlen($tasima) > 64) { $utf8 = false; break; }   // ASCII'siz uzun dizi: UTF-8 değil
    }
    fclose($f);
    return ['utf8' => $utf8, 'bildirilen' => $bildirilen];
}

/**
 * Kaynak dosyayı UTF-8 geçici dosyaya çevirir (başlık encoding="UTF-8" olur). Windows-1254 tek baytlıdır: parça sınırı güvenli.
 * @return array{ok:bool, yol?:string, kodlama:string, bozuk:int, hata?:string}
 */
function logo_utf8e_cevir(string $kaynak): array
{
    $k = logo_kodlama_bul($kaynak);
    $kodlama = $k['utf8'] ? 'UTF-8' : 'WINDOWS-1254';
    $hedef = tempnam(sys_get_temp_dir(), 'logox');
    if ($hedef === false) return ['ok' => false, 'kodlama' => $kodlama, 'bozuk' => 0, 'hata' => 'Geçici dosya açılamadı.'];
    $in = fopen($kaynak, 'rb'); $out = fopen($hedef, 'wb');
    if ($in === false || $out === false) { @unlink($hedef); return ['ok' => false, 'kodlama' => $kodlama, 'bozuk' => 0, 'hata' => 'Dosya okunamadı.']; }
    $bozuk = 0; $ilk = true; $sonKarakter = ''; $tasima = '';
    $iz = '/Ä±|ÅŸ|Ã§|Ã¼|Ã¶|Ä°|ÄŸ|Åž|Ã‡|Ãœ|Ã–|Äž/u';
    while (true) {
        $ham = feof($in) ? '' : (string)fread($in, 1048576);
        $son = $ham === '';
        if ($k['utf8']) {
            // UTF-8: çok baytlı karakter parça sınırında bölünmesin diye son ASCII baytından kes, kalanı taşı
            $parca = $tasima . $ham;
            if ($son) { $metin = $parca; $tasima = ''; }
            else {
                $kes = strlen($parca);
                while ($kes > 0 && ord($parca[$kes - 1]) >= 0x80) $kes--;
                $metin = substr($parca, 0, $kes); $tasima = substr($parca, $kes);
            }
        } else {
            $bozuk += (int)preg_match_all('/[\x81\x8D\x8F\x90\x9D]/', $ham);   // Windows-1254'te tanımsız baytlar
            $metin = $ham === '' ? '' : mb_convert_encoding($ham, 'UTF-8', 'Windows-1254');
        }
        if ($metin !== '') {
            if ($ilk) {
                $metin = (string)preg_replace('/^(\xEF\xBB\xBF)?(<\?xml[^>]*?)encoding=["\'][^"\']*["\']/', '$2encoding="UTF-8"', $metin, 1);
                $ilk = false;
            }
            if (!mb_check_encoding($metin, 'UTF-8')) $bozuk++;
            $bozuk += logo_bozuk_say($metin);
            // Çift kodlama izi iki karakterdir: parça sınırına denk gelirse (önceki son + bu ilk karakter) ayrıca say
            if ($sonKarakter !== '') $bozuk += (int)preg_match_all($iz, $sonKarakter . mb_substr($metin, 0, 1, 'UTF-8'));
            $sonKarakter = mb_substr($metin, -1, 1, 'UTF-8');
            fwrite($out, $metin);
        }
        if ($son) break;
    }
    fclose($in); fclose($out);
    return ['ok' => true, 'yol' => $hedef, 'kodlama' => $kodlama, 'bozuk' => max(0, $bozuk)];
}

/** DOM öğesi → dizi (boş değerler atlanır; "XS > X*" kapları liste olur; nitelikler atlanır). */
function logo_dom_dizi(DOMElement $el): array|string
{
    $cocuk = [];
    foreach ($el->childNodes as $c) if ($c instanceof DOMElement) $cocuk[] = $c;
    if (!$cocuk) return trim((string)$el->textContent);
    $adlar = array_unique(array_map(static fn(DOMElement $c): string => $c->tagName, $cocuk));
    if (count($adlar) === 1 && (count($cocuk) > 1 || $el->tagName === $adlar[0] . 'S' || $el->tagName === $adlar[0] . 'ES')) {
        $liste = [];
        foreach ($cocuk as $c) { $v = logo_dom_dizi($c); if ($v !== '' && $v !== []) $liste[] = $v; }
        return $liste;
    }
    $out = [];
    foreach ($cocuk as $c) {
        $v = logo_dom_dizi($c);
        if ($v === '' || $v === []) continue;
        $t = $c->tagName;
        if (!array_key_exists($t, $out)) $out[$t] = $v;
        else { if (!is_array($out[$t]) || !array_is_list($out[$t])) $out[$t] = [$out[$t]]; $out[$t][] = $v; }
    }
    return $out;
}

/**
 * UTF-8 XML'in kök etiketini ve kayıtlarını akış hâlinde verir: önce ['kok' => ad], sonra her kayıt için dizi.
 * @return Generator<int,array>
 */
function logo_xml_kayitlar(string $utf8Yol): Generator
{
    $r = new XMLReader();
    if (!@$r->open($utf8Yol, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) throw new RuntimeException('XML açılamadı.');
    $kok = null;
    $onceki = libxml_use_internal_errors(true);
    try {
        while (@$r->read()) {
            if ($r->nodeType !== XMLReader::ELEMENT) continue;
            if ($r->depth === 0) { $kok = $r->name; yield ['kok' => $kok]; continue; }
            if ($r->depth === 1) {
                $dom = $r->expand();
                if (!$dom instanceof DOMElement) throw new RuntimeException('XML kaydı okunamadı.');
                $v = logo_dom_dizi($dom);
                yield is_array($v) ? $v : [];
                $r->next();
                while ($r->nodeType === XMLReader::ELEMENT && $r->depth === 1) {   // next() sonraki kardeşte durur
                    $dom = $r->expand();
                    if (!$dom instanceof DOMElement) throw new RuntimeException('XML kaydı okunamadı.');
                    $v = logo_dom_dizi($dom);
                    yield is_array($v) ? $v : [];
                    $r->next();
                }
            }
        }
        $hata = libxml_get_last_error();
        if ($hata !== false && $hata->level >= LIBXML_ERR_ERROR) throw new RuntimeException('XML bozuk (satır ' . $hata->line . ').');
        if ($kok === null) throw new RuntimeException('XML kök etiketi bulunamadı.');
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($onceki);
        $r->close();
    }
}

/** Kayıttan anahtar alanlar: logo_ref, guid, kod, alt_tur, tarih. */
function logo_kayit_anahtar(string $tur, array $v): array
{
    $s = static fn(string $k): string => is_string($v[$k] ?? null) ? trim($v[$k]) : '';
    $kod = $tur === 'gl_fis' ? $s('NUMBER') : ($s('CODE') !== '' ? $s('CODE') : ($s('NUMBER') !== '' ? $s('NUMBER') : $s('FICHENO')));
    $alt = match ($tur) {
        'cari'   => $s('RECORD_STATUS') === '1' ? 'pasif' : 'aktif',
        'gl_fis' => 'm' . ($s('SOURCE_MODULE') !== '' ? $s('SOURCE_MODULE') : '0'),
        default  => $s('TYPE') !== '' ? mb_substr($s('TYPE'), 0, 20) : null,
    };
    return [
        'logo_ref' => ctype_digit($s('INTERNAL_REFERENCE')) ? (int)$s('INTERNAL_REFERENCE') : 0,
        'guid'     => $s('GUID') !== '' ? mb_substr($s('GUID'), 0, 64) : null,
        'kod'      => $kod !== '' ? mb_substr($kod, 0, 80) : null,
        'alt_tur'  => $alt,
        'tarih'    => logo_tarih($s('DATE')),
    ];
}

/** Bir dosyanın daha önce aynı firma/dönem/türde başarıyla (tamam ya da boş) yüklenmiş partisi (sha256 ile). */
function logo_parti_ayni_dosya(PDO $pdo, int $firma, int $donem, string $tur, string $sha): ?array
{
    $st = $pdo->prepare("SELECT * FROM logo_partiler WHERE firma_no = ? AND donem_no = ? AND tur = ? AND sha256 = ? AND durum IN ('tamam', 'bos') ORDER BY id LIMIT 1");
    $st->execute([$firma, $donem, $tur, $sha]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

function logo_parti_ekle(PDO $pdo, array $p, int $uid): int
{
    $pdo->prepare('INSERT INTO logo_partiler (firma_no, donem_no, tur, dosya_adi, sha256, boyut, kodlama, durum, ozet, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$p['firma'], $p['donem'], $p['tur'], mb_substr($p['dosya_adi'], 0, 200), $p['sha256'], $p['boyut'], $p['kodlama'], $p['durum'],
            json_encode($p['ozet'] ?? [], JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $uid ?: null]);
    return (int)$pdo->lastInsertId();
}

/**
 * Tek bir XML dosyasını işler (kodlama → kök → kayıtlar → logo_ham). Hata ya da bozuk harfte hazırlık alanına HİÇ yazmaz.
 * @return array{ok:bool, dosya:string, tur:string, tur_ad:string, parti_id:?int, kayit:int, yeni:int, degisen:int, ayni:int, kodlama:string, bozuk:int, zaten:bool, mesaj:string}
 */
function logo_xml_isle(PDO $pdo, string $yol, string $ad, int $firma, int $donem, int $uid): array
{
    $son = ['ok' => false, 'dosya' => $ad, 'tur' => '', 'tur_ad' => '', 'parti_id' => null, 'kayit' => 0, 'yeni' => 0, 'degisen' => 0, 'ayni' => 0,
        'kodlama' => '', 'bozuk' => 0, 'zaten' => false, 'mesaj' => ''];
    $sha = (string)hash_file('sha256', $yol);
    $boyut = (int)filesize($yol);
    $c = logo_utf8e_cevir($yol);
    $son['kodlama'] = $c['kodlama']; $son['bozuk'] = $c['bozuk'];
    $parti = ['firma' => $firma, 'donem' => $donem, 'tur' => '?', 'dosya_adi' => $ad, 'sha256' => $sha, 'boyut' => $boyut, 'kodlama' => $c['kodlama'], 'durum' => 'hata'];
    if (!$c['ok']) { $son['mesaj'] = (string)($c['hata'] ?? 'Dosya okunamadı.'); return $son; }
    $tmp = (string)$c['yol'];
    try {
        $gen = logo_xml_kayitlar($tmp);
        $kok = (string)($gen->current()['kok'] ?? '');
        $tanim = logo_kok_turleri()[$kok] ?? null;
        if ($tanim === null) {
            $son['mesaj'] = 'Tanınmayan Logo dosyası (kök etiket: ' . mb_substr($kok, 0, 40) . ').';
            $son['parti_id'] = logo_parti_ekle($pdo, $parti + ['ozet' => ['mesaj' => $son['mesaj']]], $uid);
            return $son;
        }
        [$tur, $turAd] = $tanim;
        $son['tur'] = $tur; $son['tur_ad'] = $turAd; $parti['tur'] = $tur;
        if ($c['bozuk'] > 0) {
            $son['mesaj'] = 'Bozuk harf bulundu (' . $c['bozuk'] . ' adet): dosya hazırlık alanına yazılmadı. Logo\'dan yeniden dışa aktarın.';
            $son['parti_id'] = logo_parti_ekle($pdo, $parti + ['ozet' => ['mesaj' => $son['mesaj'], 'bozuk' => $c['bozuk']]], $uid);
            return $son;
        }
        $once = logo_parti_ayni_dosya($pdo, $firma, $donem, $tur, $sha);
        if ($once !== null) {
            $son['ok'] = true; $son['zaten'] = true; $son['parti_id'] = (int)$once['id']; $son['kayit'] = (int)$once['kayit_say'];
            $son['mesaj'] = 'Bu dosya daha önce yüklendi (parti #' . (int)$once['id'] . '); yeniden yazılmadı.';
            return $son;
        }
        $partiId = logo_parti_ekle($pdo, ['durum' => 'isleniyor'] + $parti, $uid);
        $son['parti_id'] = $partiId;

        $mevcut = [];
        $st = $pdo->prepare('SELECT logo_ref, id, ozet_hash FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur = ?');
        $st->execute([$firma, $donem, $tur]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['logo_ref']] = [(int)$r['id'], (string)$r['ozet_hash']];
        $ins = $pdo->prepare('INSERT INTO logo_ham (firma_no, donem_no, tur, logo_ref, guid, kod, alt_tur, tarih, veri, ozet_hash, parti_id, ilk_parti_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $upd = $pdo->prepare('UPDATE logo_ham SET guid = ?, kod = ?, alt_tur = ?, tarih = ?, veri = ?, ozet_hash = ?, parti_id = ?, updated_at = ? WHERE id = ?');
        $refsiz = 0; $gorulen = []; $simdi = date('Y-m-d H:i:s'); $bekleyen = 0;
        $pdo->beginTransaction();
        $gen->next();
        while ($gen->valid()) {
            $v = $gen->current();
            $gen->next();
            $a = logo_kayit_anahtar($tur, $v);
            if ($a['logo_ref'] <= 0) { $refsiz++; continue; }
            $son['kayit']++;
            $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $hash = sha1((string)$json);
            if (isset($gorulen[$a['logo_ref']])) continue;   // aynı dosyada yinelenen referans: ilki geçerli
            $gorulen[$a['logo_ref']] = true;
            $m = $mevcut[$a['logo_ref']] ?? null;
            if ($m === null) {
                $ins->execute([$firma, $donem, $tur, $a['logo_ref'], $a['guid'], $a['kod'], $a['alt_tur'], $a['tarih'], $json, $hash, $partiId, $partiId, $simdi]);
                $son['yeni']++;
            } elseif ($m[1] !== $hash) {
                $upd->execute([$a['guid'], $a['kod'], $a['alt_tur'], $a['tarih'], $json, $hash, $partiId, $simdi, $m[0]]);
                $son['degisen']++;
            } else {
                $son['ayni']++;
            }
            if ($m === null || $m[1] !== $hash) $bekleyen++;
            if ($bekleyen >= 400) { $pdo->commit(); $pdo->beginTransaction(); $bekleyen = 0; }
        }
        $pdo->commit();
        $ozet = ['refsiz' => $refsiz];
        $pdo->prepare("UPDATE logo_partiler SET tur = ?, kayit_say = ?, yeni_say = ?, degisen_say = ?, ayni_say = ?, durum = ?, ozet = ? WHERE id = ?")
            ->execute([$tur, $son['kayit'], $son['yeni'], $son['degisen'], $son['ayni'], $son['kayit'] > 0 ? 'tamam' : 'bos', json_encode($ozet), $partiId]);
        $son['ok'] = true;
        $son['mesaj'] = $son['kayit'] > 0 ? 'Yüklendi.' : 'Dosya boş (kayıt yok).';
        if (function_exists('audit_log_event')) {
            audit_log_event('import', 'logo_aktarim', $partiId, null, ['firma' => $firma, 'donem' => $donem, 'tur' => $tur, 'kayit' => $son['kayit'], 'yeni' => $son['yeni'], 'degisen' => $son['degisen']]);
        }
        return $son;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[logo_xml_isle] ' . $e->getMessage());
        $son['ok'] = false;
        $son['mesaj'] = $e instanceof RuntimeException && !$e instanceof PDOException ? $e->getMessage() : 'Dosya işlenemedi (ayrıntı sunucu günlüğünde).';
        if ($son['parti_id'] !== null) {
            try { $pdo->prepare("UPDATE logo_partiler SET durum = 'hata', ozet = ? WHERE id = ? AND durum = 'isleniyor'")->execute([json_encode(['mesaj' => $son['mesaj']], JSON_UNESCAPED_UNICODE), $son['parti_id']]); } catch (Throwable $e2) {}
        }
        return $son;
    } finally {
        @unlink($tmp);
    }
}

/**
 * Yüklenen dosyayı işler: .zip ise içindeki her .xml, değilse tek XML. Dosya diske KALICI yazılmaz.
 * @return list<array> logo_xml_isle sonuçları (zip hatası tek satır)
 */
function logo_dosya_isle(PDO $pdo, string $yol, string $ad, int $firma, int $donem, int $uid): array
{
    $bas = (string)@file_get_contents($yol, false, null, 0, 4);
    if (strncmp($bas, "PK\x03\x04", 4) !== 0) return [logo_xml_isle($pdo, $yol, $ad, $firma, $donem, $uid)];
    $hata = static fn(string $m): array => [['ok' => false, 'dosya' => $ad, 'tur' => '', 'tur_ad' => '', 'parti_id' => null, 'kayit' => 0, 'yeni' => 0, 'degisen' => 0, 'ayni' => 0, 'kodlama' => '', 'bozuk' => 0, 'zaten' => false, 'mesaj' => $m]];
    if (!class_exists('ZipArchive')) return $hata('Sunucuda zip desteği yok: XML dosyalarını tek tek yükleyin.');
    $z = new ZipArchive();
    if ($z->open($yol) !== true) return $hata('Zip dosyası açılamadı.');
    $out = []; $toplam = 0; $sayi = 0;
    try {
        for ($i = 0; $i < $z->numFiles; $i++) {
            $s = $z->statIndex($i);
            if ($s === false) continue;
            $icAd = (string)$s['name'];
            if (str_ends_with($icAd, '/') || !preg_match('/\.xml$/i', $icAd)) continue;
            if (++$sayi > LOGO_ZIP_EN_COK_DOSYA) { $out = array_merge($out, $hata('Zip içinde çok fazla dosya var (en çok ' . LOGO_ZIP_EN_COK_DOSYA . ').')); break; }
            $toplam += (int)$s['size'];
            if ($toplam > LOGO_ZIP_EN_COK_BAYT) { $out = array_merge($out, $hata('Zip içeriği çok büyük.')); break; }
            $tmp = tempnam(sys_get_temp_dir(), 'logoz');
            $gir = $z->getStream($icAd);
            $cik = $tmp !== false ? fopen($tmp, 'wb') : false;
            if ($gir === false || $cik === false) { if ($tmp !== false) @unlink($tmp); $out = array_merge($out, $hata('Zip içindeki bir dosya okunamadı.')); continue; }
            $yazilan = stream_copy_to_stream($gir, $cik, LOGO_ZIP_EN_COK_BAYT);
            fclose($gir); fclose($cik);
            $gosterAd = basename(str_replace('\\', '/', $icAd));
            if (!mb_check_encoding($gosterAd, 'UTF-8')) $gosterAd = 'dosya-' . ($i + 1) . '.xml';
            try {
                $out[] = $yazilan === (int)$s['size'] ? logo_xml_isle($pdo, (string)$tmp, $gosterAd, $firma, $donem, $uid) : $hata('Zip içindeki dosya eksik açıldı.')[0];
            } finally {
                @unlink((string)$tmp);
            }
        }
    } finally {
        $z->close();
    }
    if (!$out) return $hata('Zip içinde XML dosyası yok.');
    return $out;
}

/** Hazırlık alanı özeti: tür → kayıt sayısı + son yükleme. @return list<array{tur:string,tur_ad:string,kayit:int,son:?string}> */
function logo_ham_ozet(PDO $pdo, int $firma, int $donem): array
{
    $st = $pdo->prepare('SELECT tur, COUNT(*) AS n FROM logo_ham WHERE firma_no = ? AND donem_no = ? GROUP BY tur');
    $st->execute([$firma, $donem]);
    $say = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $say[(string)$r['tur']] = (int)$r['n'];
    $st = $pdo->prepare("SELECT tur, MAX(created_at) AS son FROM logo_partiler WHERE firma_no = ? AND donem_no = ? AND durum = 'tamam' GROUP BY tur");
    $st->execute([$firma, $donem]);
    $son = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $son[(string)$r['tur']] = (string)$r['son'];
    $out = [];
    foreach (logo_kok_turleri() as [$tur, $ad]) {
        if (!isset($say[$tur]) && !isset($son[$tur])) continue;
        $out[] = ['tur' => $tur, 'tur_ad' => $ad, 'kayit' => $say[$tur] ?? 0, 'son' => $son[$tur] ?? null];
    }
    return $out;
}

/** Son partiler (aktarım günlüğü). */
function logo_partiler_liste(PDO $pdo, int $firma, int $donem, int $limit = 60): array
{
    $st = $pdo->prepare('SELECT p.*, u.display_name AS kullanici FROM logo_partiler p LEFT JOIN users u ON u.id = p.created_by WHERE p.firma_no = ? AND p.donem_no = ? ORDER BY p.id DESC LIMIT ' . max(1, min(500, $limit)));
    $st->execute([$firma, $donem]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
