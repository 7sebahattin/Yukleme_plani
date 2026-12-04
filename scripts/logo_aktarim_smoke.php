<?php
// =========================================================
// scripts/logo_aktarim_smoke.php — Logo Aktarım (v626) 1. + 2. aşama testi
//   php scripts/logo_aktarim_smoke.php     → çıkış kodu 0 = hepsi geçti
// Dosya tabanlı geçici SQLite (scripts/_cari_test_lib.php). Canlı DB'ye ve gerçek Logo verisine HİÇ dokunmaz.
// Bütün Logo dosyaları burada ÜRETİLİR (Windows-1254, başlık ISO-8859-9 — Logo'nun yaptığı gibi); ünvanlar uydurma,
// VKN/TCKN algoritmadan üretilmiş SENTETİK değerlerdir (gerçek kişi/şirket değil).
// Kapsam: şema kartı (iki kez) · kodlama + bozuk harf reddi · zip · tekrar yükleme (zaten / değişen) · plan (son işlem /
//         KONK / değişiklik, kimlikle birleşme, müşteri+tedarikçi = ikisi, müstahsil) · aktarım (cari_kart_kaydet, defter,
//         e-Dönüşüm, parça parça, yeniden çalıştırma güvenli, mevcut karta bağlama + boş alan doldurma) · kontrol listesi ·
//         Logo kodu gösterimi/arama · yetki kapısı (yönetici açık / ilgisiz rol kapalı / yalnız yeni kutulu rol açık) ·
//         audit'te kişisel değer yok · sayfa + uç (GET/POST, CSRF, 405).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/logo_cari.php';
require_once $ROOT . '/config/logo_aktarim_ui.php';

ini_set('session.save_path', sys_get_temp_dir()); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', '');
@session_start();   // csrf_token() çıktıdan sonra oturum açmaya çalışmasın
$pdo = db();
$UID = 1; $IS_ADMIN = true; $PERMS = [];
$FIRMA = 3; $DONEM = 2026;
$GEC = sys_get_temp_dir() . '/logo_t_' . getmypid() . '_' . bin2hex(random_bytes(3));
@mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });

/** Sentetik geçerli TCKN / VKN (cari_ek_smoke ile aynı algoritma). */
function t_tckn(string $d9): string
{
    $d = array_map('intval', str_split($d9));
    $d10 = ((($d[0] + $d[2] + $d[4] + $d[6] + $d[8]) * 7 - ($d[1] + $d[3] + $d[5] + $d[7])) % 10 + 10) % 10;
    return $d9 . $d10 . ((array_sum($d) + $d10) % 10);
}
function t_vkn(string $d9): string
{
    $d = array_map('intval', str_split($d9));
    $top = 0;
    for ($i = 0; $i < 9; $i++) {
        $t = ($d[$i] + 9 - $i) % 10;
        $p = ($t * (2 ** (9 - $i))) % 9;
        if ($t !== 0 && $p === 0) $p = 9;
        $top += $p;
    }
    return $d9 . ((10 - $top % 10) % 10);
}
function t_bozuk(string $s): string { return substr($s, 0, -1) . ((((int)substr($s, -1)) + 1) % 10); }

/** Logo biçiminde XML üretir. $kayitlar: list<array>; alt liste = [ETIKET_S => [[...], ...]] (TRANSACTIONS → TRANSACTION). */
function t_xml(string $kok, string $etiket, array $kayitlar): string
{
    $yaz = static function (array $v, string $girinti) use (&$yaz): string {
        $o = '';
        foreach ($v as $k => $x) {
            if (is_array($x)) {
                $tek = preg_replace('/S$/', '', (string)$k);
                $o .= "$girinti<$k>\n";
                foreach ($x as $alt) $o .= "$girinti  <$tek>\n" . $yaz($alt, $girinti . '    ') . "$girinti  </$tek>\n";
                $o .= "$girinti</$k>\n";
            } else {
                $o .= "$girinti<$k>" . htmlspecialchars((string)$x, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</$k>\n";
            }
        }
        return $o;
    };
    $o = "<?xml version=\"1.0\" encoding=\"ISO-8859-9\"?>\n<$kok>\n";
    foreach ($kayitlar as $r) $o .= "  <$etiket DBOP=\"INS\" >\n" . $yaz($r, '    ') . "  </$etiket>\n";
    return $o . "</$kok>\n";
}
/** UTF-8 metni Windows-1254 dosyaya yazar (Logo dışa aktarımının gerçek kodlaması). */
function t_dosya(string $ad, string $utf8, bool $cp1254 = true): string
{
    global $GEC;
    $yol = $GEC . '/' . $ad;
    file_put_contents($yol, $cp1254 ? mb_convert_encoding($utf8, 'Windows-1254', 'UTF-8') : $utf8);
    return $yol;
}
function t_zip(string $ad, array $icerik): string
{
    global $GEC;
    $yol = $GEC . '/' . $ad;
    $z = new ZipArchive();
    $z->open($yol, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($icerik as $n => $v) $z->addFromString($n, $v);
    $z->close();
    return $yol;
}
function t_kart(string $ref, string $kod, string $unvan, array $ek = []): array
{
    return array_merge(['INTERNAL_REFERENCE' => $ref, 'RECORD_STATUS' => '0', 'CODE' => $kod, 'TITLE' => $unvan], $ek);
}
function t_fis(string $ref, string $no, string $tarih, string $modul, array $hesaplar): array
{
    $v = ['INTERNAL_REFERENCE' => $ref, 'TYPE' => '4', 'NUMBER' => $no, 'DATE' => $tarih];
    if ($modul !== '') $v['SOURCE_MODULE'] = $modul;
    $v['TRANSACTIONS'] = array_map(static fn(string $h, int $i): array => ['INTERNAL_REFERENCE' => (string)((int)$ref * 10 + $i), 'GL_CODE' => $h, 'DEBIT' => '1'], $hesaplar, array_keys($hesaplar));
    return $v;
}
function eslesme(string $kod): ?array
{
    $st = db()->prepare("SELECT * FROM logo_eslesme WHERE tur = 'cari' AND logo_kod = ?");
    $st->execute([$kod]);
    $r = $st->fetch();
    return $r === false ? null : $r;
}
function kart_by_kod(string $logoKod): ?array
{
    $e = eslesme($logoKod);
    return ($e && $e['hedef_id']) ? cari_kart_oku(db(), (int)$e['hedef_id']) : null;
}
function notlar(?array $e): array { return $e ? array_column(json_decode((string)$e['kontrol'], true) ?: [], 'kod') : []; }

// --- Sentetik kimlikler ---
$V1 = t_vkn('110000001'); $V2 = t_vkn('220000002'); $V3 = t_vkn('330000003'); $V4 = t_vkn('440000004'); $V5 = t_vkn('550000005');
$T1 = t_tckn('100000001');
$VBOZUK = t_bozuk(t_vkn('660000006'));

// --- Logo cari kartları (13: 12 aktif + 1 pasif) ---
$kartlar = [
    // Grup A (V1): müşteri + tedarikçi, ikisinde de ticari hareket var → son işlem A2 (20.05) — devir/elle fişler sayılmaz
    t_kart('101', '120.01.001', 'ÖRNEK ĞIDA ÇİFTLİK ÜRÜNLERİ LTD. ŞTİ.', ['TAX_ID' => $V1, 'DATE_MODIFIED' => '01.03.2026', 'TELEPHONE1' => '0 (532) 000 00 01']),
    t_kart('102', '320.KONK.001', 'ÖRNEK ĞIDA ÇİFTLİK (KONK)', ['TAX_ID' => $V1, 'DATE_MODIFIED' => '01.06.2026', 'ACCEPT_EINV' => '1', 'PROFILE_ID' => '2', 'POST_LABEL' => 'urn:mail:pk@ornek.test', 'ACCEPT_DESP' => '1']),
    t_kart('103', '320.01.001', 'ÖRNEK ĞIDA (ESKİ, PASİF)', ['TAX_ID' => $V1, 'RECORD_STATUS' => '1']),
    // Grup B (V2): hareketsiz, biri KONK → KONK seçilir (daha eski değişiklik tarihine rağmen)
    t_kart('201', '320.KONK.002', 'İKİNCİ ÖRNEK TARIM A.Ş.', ['TAX_ID' => $V2, 'DATE_MODIFIED' => '01.01.2026']),
    t_kart('202', '320.01.002', 'İKİNCİ ÖRNEK TARIM (YENİ)', ['TAX_ID' => $V2, 'DATE_MODIFIED' => '05.05.2026']),
    // Grup C (V3): hareketsiz, KONK yok → en son değiştirilen (aynı gün, saat farkı)
    t_kart('301', '120.01.003', 'ÜÇÜNCÜ ÖRNEK SEBZE', ['TAX_ID' => $V3, 'DATE_MODIFIED' => '01.02.2026', 'HOUR_MODIFIED' => '12']),
    t_kart('302', '120.02.003', 'ÜÇÜNCÜ ÖRNEK SEBZE MEYVE', ['TAX_ID' => $V3, 'DATE_MODIFIED' => '01.02.2026', 'HOUR_MODIFIED' => '13']),
    // D: şahıs, yalnız TCKN, tedarikçi hesabı → müstahsil
    t_kart('401', '320.01.004', 'örnek üretici ılgın', ['PERSCOMPANY' => '1', 'TCKNO' => $T1, 'TELEPHONE1' => '+90 532 000 00 04']),
    // E: 1111111111 → boş + not
    t_kart('501', '120.01.005', 'BEŞİNCİ ÖRNEK PAZARLAMA', ['TAX_ID' => '1111111111', 'TELEPHONE1' => '05320000005']),
    // F: geçersiz VKN + bozuk e-posta + biçimsiz telefon
    t_kart('601', '120.01.006', 'ALTINCI ÖRNEK LOJİSTİK', ['TAX_ID' => $VBOZUK, 'E_MAIL' => 'kutu@', 'TELEPHONE1' => '0 (532) 000 00 06']),
    // G: yurt dışı alıcı (2222222222), EUR, yabancı telefon, e-arşiv elektronik
    t_kart('701', '120.03.007', 'EXAMPLE FOODS GMBH', ['TAX_ID' => '2222222222', 'ISFOREIGN' => '1', 'COUNTRY_CODE' => 'DE', 'CURRENCY' => '20', 'TELEPHONE1' => '+49 30 0000007', 'EARCHIVE_SEND_MODE' => '2', 'E_MAIL' => 'ithalat@ornek.test']),
    // H (V4): bizde zaten kartı var → bağlanır, yalnız boş alanlar dolar
    t_kart('801', '120.01.008', 'SEKİZİNCİ ÖRNEK (LOGO ADI)', ['TAX_ID' => $V4, 'TELEPHONE1' => '0532 000 00 08', 'E_MAIL' => 'muhasebe@ornek.test', 'CITY' => 'ANTALYA']),
    // J (V5): e-fatura ama senaryo kodu bilinmiyor → senaryo_yok
    t_kart('901', '120.01.009', 'DOKUZUNCU ÖRNEK', ['TAX_ID' => $V5, 'ACCEPT_EINV' => '1', 'PROFILE_ID' => '9']),
];
$fisler = [
    t_fis('5001', '000001', '10.05.2026', '3', ['120.01.001', '600.01.001']),   // satış → A1
    t_fis('5002', '000002', '20.05.2026', '4', ['320.KONK.001']),               // cari fişi (tek satır) → A2
    t_fis('5003', '000003', '30.06.2026', '1', ['120.01.001']),                 // devir: SAYILMAZ
    t_fis('5004', '000004', '01.07.2026', '', ['120.01.001', '420.01.001']),    // elle mahsup (modül yok): SAYILMAZ
];
$CARI_XML = t_xml('AR_APS', 'AR_AP', $kartlar);
$GL_XML = t_xml('GL_VOUCHERS', 'GL_VOUCHER', $fisler);

echo "=== 1. Şema kartı: logo_aktarim_migrate (iki kez) ===\n";
cari_t_sema_kur($pdo);
cari_ek_migrate($pdo);
ok('kurulumdan önce logo_aktarim_hazir false', !logo_aktarim_hazir($pdo));
$GLOBALS['_logo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$m = logo_aktarim_migrate($pdo);
ok('4 tablo oluşturuldu', array_column($m, 'durum', 'tablo') === ['logo_partiler' => 'olusturuldu', 'logo_ham' => 'olusturuldu', 'logo_eslesme' => 'olusturuldu', 'cari_edonusum' => 'olusturuldu'], json_encode($m));
ok('ikinci çalıştırma: hepsi "var" (idempotent), hazır', array_unique(array_column(logo_aktarim_migrate($pdo), 'durum')) === ['var'] && logo_aktarim_hazir($pdo));
$ddlMetin = implode("\n", logo_aktarim_tablolar());
ok('DDL yalnız CREATE TABLE IF NOT EXISTS (ALTER/FOREIGN KEY/DROP yok); her tabloda firma_no ya da cari_id', substr_count($ddlMetin, 'CREATE TABLE IF NOT EXISTS') === 4 && !preg_match('/ALTER|FOREIGN KEY|DROP/i', $ddlMetin)
    && str_contains(logo_aktarim_tablolar()['logo_ham'], 'firma_no') && str_contains(logo_aktarim_tablolar()['logo_eslesme'], 'firma_no'));

echo "\n=== 2. Kodlama + bozuk harf ===\n";
$c = logo_utf8e_cevir(t_dosya('cari.xml', $CARI_XML));
$cevrilen = (string)@file_get_contents((string)($c['yol'] ?? ''));
ok('Windows-1254 dosya: kodlama WINDOWS-1254, bozuk 0, Türkçe harfler doğru, başlık UTF-8', $c['ok'] && $c['kodlama'] === 'WINDOWS-1254' && $c['bozuk'] === 0
    && str_contains($cevrilen, 'ÖRNEK ĞIDA ÇİFTLİK ÜRÜNLERİ LTD. ŞTİ.') && str_contains($cevrilen, 'örnek üretici ılgın') && str_contains($cevrilen, 'encoding="UTF-8"') && mb_check_encoding($cevrilen, 'UTF-8'), json_encode(['kodlama' => $c['kodlama'], 'bozuk' => $c['bozuk']]));
@unlink((string)($c['yol'] ?? ''));
$c = logo_utf8e_cevir(t_dosya('cari_utf8.xml', $CARI_XML, false));
ok('UTF-8 dosya: kodlama UTF-8, bozuk 0, içerik aynı kalır', $c['ok'] && $c['kodlama'] === 'UTF-8' && $c['bozuk'] === 0 && str_contains((string)file_get_contents((string)$c['yol']), 'ÜÇÜNCÜ ÖRNEK SEBZE'));
@unlink((string)$c['yol']);
// Büyük dosya: 1 MB parça sınırını aşar (Türkçe harfler her yerde)
$cok = [];
for ($i = 1; $i <= 6000; $i++) $cok[] = t_kart((string)(100000 + $i), sprintf('120.99.%05d', $i), 'ŞİŞLİ ÇİĞDEM ÖĞÜT ĞÜLÜŞ IŞIK ' . $i, ['ADDRESS1' => str_repeat('İĞNEADA ÇAĞLAYAN ŞÜKRÜ ÖZÜ ', 4)]);
$buyukYol = t_dosya('buyuk.xml', t_xml('AR_APS', 'AR_AP', $cok));
$c = logo_utf8e_cevir($buyukYol);
ok('büyük CP1254 dosya (' . round(filesize($buyukYol) / 1048576, 1) . ' MB, birden çok parça): bozuk 0, kayıt sayısı tam', $c['ok'] && $c['bozuk'] === 0 && filesize($buyukYol) > 1048576
    && substr_count((string)file_get_contents((string)$c['yol']), 'ŞİŞLİ ÇİĞDEM') === 6000);
@unlink((string)$c['yol']);
$buyukU = t_dosya('buyuk_utf8.xml', t_xml('AR_APS', 'AR_AP', $cok), false);
$c = logo_utf8e_cevir($buyukU);
ok('büyük UTF-8 dosya: çok baytlı harf parça sınırında bölünse de bozuk 0', $c['ok'] && $c['kodlama'] === 'UTF-8' && $c['bozuk'] === 0 && substr_count((string)file_get_contents((string)$c['yol']), 'ŞİŞLİ ÇİĞDEM') === 6000);
@unlink((string)$c['yol']);
unset($cok);
ok('logo_bozuk_say: temiz 0 · U+FFFD · denetim karakteri · çift kodlama izi', logo_bozuk_say('ŞİĞÜÖÇ ığüşöç') === 0 && logo_bozuk_say("a\u{FFFD}b") === 1 && logo_bozuk_say("a\x01b") === 1 && logo_bozuk_say('Ã¼rÃ¼n') === 2);

$mojibake = str_replace('ÖRNEK ĞIDA ÇİFTLİK ÜRÜNLERİ', 'Ã–RNEK ÄžIDA', $CARI_XML);   // çift kodlanmış dosya
$r = logo_xml_isle($pdo, t_dosya('mojibake.xml', $mojibake, false), 'mojibake.xml', $FIRMA, $DONEM, $UID);
ok('çift kodlanmış dosya REDDEDİLİR: ok=false, bozuk>0, hazırlık alanına hiç yazılmaz, parti "hata"', !$r['ok'] && $r['bozuk'] > 0 && str_contains($r['mesaj'], 'Bozuk harf')
    && say_t('logo_ham') === 0 && say_t('logo_partiler', "durum = 'hata'") === 1, json_encode($r, JSON_UNESCAPED_UNICODE));
$tanimsiz = str_replace('<TITLE>BE', '<TITLE>' . "\x81" . 'BE', mb_convert_encoding($CARI_XML, 'Windows-1254', 'UTF-8'));
$r = logo_xml_isle($pdo, t_dosya('tanimsiz.xml', $tanimsiz, false), 'tanimsiz.xml', $FIRMA, $DONEM, $UID);
ok('Windows-1254\'te tanımsız bayt (0x81) → bozuk, yazılmaz', !$r['ok'] && $r['bozuk'] >= 1 && say_t('logo_ham') === 0);
$r = logo_xml_isle($pdo, t_dosya('bilinmeyen.xml', t_xml('FOO_RECORDS', 'FOO', [['INTERNAL_REFERENCE' => '1']])), 'bilinmeyen.xml', $FIRMA, $DONEM, $UID);
ok('tanınmayan kök etiket → ok=false, "Tanınmayan", yazılmaz', !$r['ok'] && str_contains($r['mesaj'], 'Tanınmayan') && say_t('logo_ham') === 0);
$r = logo_xml_isle($pdo, t_dosya('kirik.xml', "<?xml version=\"1.0\" encoding=\"ISO-8859-9\"?>\n<AR_APS>\n  <AR_AP><INTERNAL_REFERENCE>1</INTERNAL_REFERENCE><CODE>X</AR_AP>\n"), 'kirik.xml', $FIRMA, $DONEM, $UID);
ok('bozuk XML → ok=false, hazırlık alanı boş kalır (geri alındı)', !$r['ok'] && say_t('logo_ham') === 0, json_encode($r, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Yükleme: zip + tekrar yükleme ===\n";
$zip = t_zip('AKTARMA.zip', ['AKTARMA/cari.xml' => mb_convert_encoding($CARI_XML, 'Windows-1254', 'UTF-8'), 'AKTARMA/masraffisleri.xml' => mb_convert_encoding($GL_XML, 'Windows-1254', 'UTF-8'), 'AKTARMA/oku.txt' => 'x']);
$rs = logo_dosya_isle($pdo, $zip, 'AKTARMA.zip', $FIRMA, $DONEM, $UID);
ok('zip: yalnız 2 XML işlendi (txt atlandı), ikisi de ok', count($rs) === 2 && $rs[0]['ok'] && $rs[1]['ok'] && $rs[0]['tur'] === 'cari' && $rs[1]['tur'] === 'gl_fis', json_encode($rs, JSON_UNESCAPED_UNICODE));
ok('cari: 13 kayıt yeni; gl_fis: 4 kayıt yeni', $rs[0]['kayit'] === 13 && $rs[0]['yeni'] === 13 && $rs[1]['kayit'] === 4 && $rs[1]['yeni'] === 4);
ok('logo_ham: firma/dönem damgalı 17 satır; pasif kart alt_tur=pasif; fiş modülü alt_tur=m<N>', say_t('logo_ham', 'firma_no = 3 AND donem_no = 2026') === 17
    && say_t('logo_ham', "tur = 'cari' AND alt_tur = 'pasif'") === 1 && say_t('logo_ham', "tur = 'gl_fis' AND alt_tur IN ('m3','m4','m1','m0')") === 4);
ok('geçici dosya kalmadı (zip içi dosyalar diske kalıcı yazılmaz)', !glob(sys_get_temp_dir() . '/logoz*') && !glob(sys_get_temp_dir() . '/logox*'));
$rs2 = logo_dosya_isle($pdo, $zip, 'AKTARMA.zip', $FIRMA, $DONEM, $UID);
ok('aynı zip yeniden: iki dosya da "zaten", hiçbir satır eklenmez', count($rs2) === 2 && $rs2[0]['zaten'] && $rs2[1]['zaten'] && say_t('logo_ham') === 17);
$bosXml = t_dosya('bos_tur.xml', t_xml('EXTYPSINV', 'INVOICE', []));
$r1 = logo_xml_isle($pdo, $bosXml, 'bos_tur.xml', $FIRMA, $DONEM, $UID); $r2 = logo_xml_isle($pdo, $bosXml, 'bos_tur.xml', $FIRMA, $DONEM, $UID);
ok('boş dosya: ilk yüklemede "boş", ikincide "zaten" (yeniden işlenmez)', $r1['ok'] && !$r1['zaten'] && $r1['kayit'] === 0 && $r2['zaten']);
ok('zip içinde XML yok → tek hata satırı', ($z = logo_dosya_isle($pdo, t_zip('bos.zip', ['a.txt' => 'x']), 'bos.zip', $FIRMA, $DONEM, $UID)) && count($z) === 1 && !$z[0]['ok']);
$r = logo_dosya_isle($pdo, t_dosya('cari.xml', $CARI_XML), 'cari.xml', 4, $DONEM, $UID)[0];
ok('aynı dosya BAŞKA firmaya (4) ayrı yüklenir; firma 3 etkilenmez', $r['ok'] && !$r['zaten'] && $r['yeni'] === 13 && say_t('logo_ham', 'firma_no = 3') === 17 && say_t('logo_ham', 'firma_no = 4') === 13);
$pdo->exec('DELETE FROM logo_ham WHERE firma_no = 4'); $pdo->exec('DELETE FROM logo_partiler WHERE firma_no = 4');
$ozet = logo_ham_ozet($pdo, $FIRMA, $DONEM);
ok('logo_ham_ozet: cari 13 · gl_fis 4', (array_column($ozet, 'kayit', 'tur')['cari'] ?? 0) === 13 && (array_column($ozet, 'kayit', 'tur')['gl_fis'] ?? 0) === 4, json_encode($ozet, JSON_UNESCAPED_UNICODE));

echo "\n=== 4. Temizlik kuralları (logo_cari_temizle) ===\n";
$pb = cari_para_birimleri($pdo);
$tF = logo_cari_temizle($kartlar[9], $pb);
ok('geçersiz VKN → boş + vkn_gecersiz + kimlik_yok; bozuk e-posta → boş + eposta_gecersiz; telefon 10 hane', $tF['g']['vergi_no'] === null && $tF['anahtar'] === null
    && array_intersect(['vkn_gecersiz', 'kimlik_yok', 'eposta_gecersiz'], array_column($tF['kontrol'], 'kod')) === ['vkn_gecersiz', 'kimlik_yok', 'eposta_gecersiz'] && $tF['g']['eposta'] === null && $tF['g']['telefon'] === '5320000006', json_encode($tF['g']));
$tE = logo_cari_temizle($kartlar[8], $pb);
ok('1111111111 → boş + vkn_1111; telefon 0 olmadan 10 hane', $tE['g']['vergi_no'] === null && in_array('vkn_1111', array_column($tE['kontrol'], 'kod'), true) && $tE['g']['telefon'] === '5320000005');
$tG = logo_cari_temizle($kartlar[10], $pb);
ok('yurt dışı: 2222222222 korunur ama birleşme anahtarı değil; EUR; yabancı telefon olduğu gibi + not; e-arşiv elektronik', $tG['g']['vergi_no'] === '2222222222' && $tG['anahtar'] === null
    && $tG['g']['para_birimi'] === (in_array('EUR', $pb, true) ? 'EUR' : 'TRY') && in_array('telefon_yabanci', array_column($tG['kontrol'], 'kod'), true) && !in_array('kimlik_yok', array_column($tG['kontrol'], 'kod'), true)
    && $tG['edon']['earsiv_gonderim'] === 'elektronik' && $tG['edon']['efatura'] === 0, json_encode([$tG['g']['telefon'], $tG['kontrol']]));
$tD = logo_cari_temizle($kartlar[7], $pb);
ok('şahıs TCKN: anahtar T…, sahis_tc, telefon +90 → 10 hane', $tD['anahtar'] === 'T' . $T1 && $tD['sahis_tc'] && $tD['g']['tckn'] === $T1 && $tD['g']['telefon'] === '5320000004');
$tA2 = logo_cari_temizle($kartlar[1], $pb);
ok('e-fatura: PROFILE_ID 2 → TICARIFATURA, PK, e-irsaliye; KONK bayrağı; sınıf t', $tA2['edon']['efatura'] === 1 && $tA2['edon']['efatura_senaryo'] === 'TICARIFATURA' && $tA2['edon']['efatura_pk'] === 'urn:mail:pk@ornek.test'
    && $tA2['edon']['eirsaliye'] === 1 && $tA2['konk'] && $tA2['sinif'] === 't');
ok('e-posta yer tutucusu ("-", ".", "- -") boş sayılır, not YOK; geçerli + yer tutucu karışığında geçerli alınır', ($tY = logo_cari_temizle(t_kart('1', '120.9', 'YER TUTUCU', ['E_MAIL' => '- -', 'E_MAIL2' => '.']), $pb)) && $tY['g']['eposta'] === null
    && !in_array('eposta_gecersiz', array_column($tY['kontrol'], 'kod'), true) && logo_cari_temizle(t_kart('1', '120.9', 'X', ['E_MAIL' => '-', 'E_MAIL2' => 'satis@ornek.test']), $pb)['g']['eposta'] === 'satis@ornek.test');
ok('e-fatura bilinmeyen senaryo kodu → senaryo boş + senaryo_yok', in_array('senaryo_yok', array_column(logo_cari_temizle($kartlar[12], $pb)['kontrol'], 'kod'), true));
ok('logo_cari_sinif: 120→m · 320/420→t · 600→d', logo_cari_sinif('120.01') === 'm' && logo_cari_sinif('320.01') === 't' && logo_cari_sinif('420.01') === 't' && logo_cari_sinif('600.01') === 'd');

echo "\n=== 5. Plan (DB'ye yazmaz) ===\n";
// Bizde önceden açılmış kart (H ile aynı VKN): telefon/e-posta BOŞ
$hOnce = cari_kart_kaydet($pdo, ['kod' => '', 'unvan' => 'SEKİZİNCİ ÖRNEK (BİZDEKİ AD)', 'tip' => 'musteri', 'vergi_no' => $V4, 'para_birimi' => 'TRY', 'aktif' => '1'], $UID);
ok('ön koşul: bizde V4 kimlikli kart var', $hOnce['ok'] === true, json_encode($hOnce, JSON_UNESCAPED_UNICODE));
$kartOnce = say_t('cari_kartlar');
$plan = logo_cari_plan($pdo, $FIRMA, $DONEM);
$oz = $plan['ozet'];
$G = []; foreach ($plan['gruplar'] as $g) $G[$g['temsilci']['kod']] = $g;
ok('plan: 12 aktif · 1 pasif · 9 kart (8 yeni + 1 bağlanacak) · 3 birleşen grup (6 Logo kartı)', $oz['aktif'] === 12 && $oz['pasif'] === 1 && $oz['kart'] === 9 && $oz['yeni'] === 8 && $oz['bagla'] === 1
    && $oz['birlesen_grup'] === 3 && $oz['birlesen_kart'] === 6, json_encode($oz, JSON_UNESCAPED_UNICODE));
ok('plan DB\'ye yazmadı (kart + defter değişmedi)', say_t('cari_kartlar') === $kartOnce && say_t('logo_eslesme') === 0);
ok('A: son ticari işlem 320.KONK.001 (20.05; devir 30.06 ve elle mahsup 01.07 SAYILMADI) · tip ikisi', isset($G['320.KONK.001']) && $G['320.KONK.001']['kural'] === 'son_islem' && $G['320.KONK.001']['tip'] === 'ikisi'
    && count($G['320.KONK.001']['uyeler']) === 2 && array_intersect(['birlesti', 'musteri_tedarikci', 'coklu_hareketli'], array_column($G['320.KONK.001']['grup_not'], 'kod')) === ['birlesti', 'musteri_tedarikci', 'coklu_hareketli']);
ok('B: hareketsiz → KONK kartı seçilir (değişiklik tarihi daha eski olsa da) · tedarikci · secim_yedek', isset($G['320.KONK.002']) && $G['320.KONK.002']['kural'] === 'konk' && $G['320.KONK.002']['tip'] === 'tedarikci'
    && in_array('secim_yedek', array_column($G['320.KONK.002']['grup_not'], 'kod'), true));
ok('C: hareketsiz, KONK yok → en son değiştirilen (saat 13) · musteri', isset($G['120.02.003']) && $G['120.02.003']['kural'] === 'degisiklik' && $G['120.02.003']['tip'] === 'musteri');
ok('D: şahıs + yalnız TCKN + 320 → mustahsil', ($G['320.01.004']['tip'] ?? '') === 'mustahsil');
ok('H: bizde aynı VKN → durum bagla, hedef mevcut kart', ($G['120.01.008']['durum'] ?? '') === 'bagla' && $G['120.01.008']['hedef'] === (int)$hOnce['id']);
ok('kural sayıları: son_islem 1 · konk 1 · degisiklik 1 · tek 6', $oz['kural'] === ['tek' => 6, 'son_islem' => 1, 'konk' => 1, 'degisiklik' => 1, 'referans' => 0], json_encode($oz['kural']));

$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'cari', 'onizle' => '1']]);
ok('sayfa önizlemesi (aktarımdan önce): Oluşacak cari 9 + Aktar formu (csrf) + birleşen kartlar tablosu', $r['hata'] === null && $r['kod'] === 200 && str_contains($r['govde'], 'value="cari_aktar"')
    && str_contains($r['govde'], 'name="csrf"') && (bool)preg_match('#Oluşacak cari</span><b>9</b>#u', $r['govde']) && str_contains($r['govde'], 'Birleşecek kartlar (3 grup)'), (string)$r['hata']);
ok('önizleme sayfası da hiçbir şey yazmadı', say_t('cari_kartlar') === $kartOnce && say_t('logo_eslesme') === 0);

echo "\n=== 6. Aktar (parça parça) ===\n";
$a1 = logo_cari_aktar($pdo, $FIRMA, $DONEM, $UID, 3);
ok('ilk basış (en çok 3 grup): 3 işlendi, 6 grup kaldı, pasif atlandı, hata 0', $a1['yeni'] + $a1['bagla'] === 3 && $a1['kalan'] === 6 && $a1['pasif'] === 1 && $a1['hata'] === 0 && str_contains($a1['mesaj'], 'Devam'), json_encode($a1, JSON_UNESCAPED_UNICODE));
$a2 = logo_cari_aktar($pdo, $FIRMA, $DONEM, $UID);
ok('ikinci basış: kalan 6 grup işlendi, kalan 0, hata 0; toplam 8 yeni + 1 bağlı', $a2['kalan'] === 0 && $a2['hata'] === 0 && $a1['yeni'] + $a2['yeni'] === 8 && $a1['bagla'] + $a2['bagla'] === 1 && $a2['pasif'] === 0, json_encode($a2, JSON_UNESCAPED_UNICODE));
ok('cari_kartlar: önceki + 8 yeni kart (birleşen Logo kartları TEK kart)', say_t('cari_kartlar') === $kartOnce + 8);
ok('defter: 13 satır = 8 aktarildi + 1 baglandi + 3 birlesti + 1 atlandi', say_t('logo_eslesme') === 13 && say_t('logo_eslesme', "durum = 'aktarildi'") === 8 && say_t('logo_eslesme', "durum = 'baglandi'") === 1
    && say_t('logo_eslesme', "durum = 'birlesti'") === 3 && say_t('logo_eslesme', "durum = 'atlandi'") === 1);
$eA2 = eslesme('320.KONK.001'); $eA1 = eslesme('120.01.001'); $eA3 = eslesme('320.01.001');
ok('A: 320.KONK.001 birincil (kural:son_islem), 120.01.001 aynı karta birlesti, pasif 320.01.001 atlandi (hedefsiz)', $eA2['durum'] === 'aktarildi' && (int)$eA2['birincil'] === 1 && $eA2['neden'] === 'kural:son_islem'
    && $eA1['durum'] === 'birlesti' && (int)$eA1['hedef_id'] === (int)$eA2['hedef_id'] && $eA3['durum'] === 'atlandi' && $eA3['hedef_id'] === null && $eA3['neden'] === 'pasif');
$kA = kart_by_kod('320.KONK.001');
ok('A kartı: ünvan temsilciden, tip ikisi, VKN, otomatik bizim kod (C…)', $kA && $kA['unvan'] === 'ÖRNEK ĞIDA ÇİFTLİK (KONK)' && $kA['tip'] === 'ikisi' && $kA['vergi_no'] === $V1 && preg_match('/^[A-Z]+\d+$/', (string)$kA['kod']) === 1, json_encode($kA, JSON_UNESCAPED_UNICODE));
$ed = cari_edonusum_oku($pdo, (int)$kA['id']);
ok('A e-Dönüşüm: e-fatura TICARIFATURA + PK + e-irsaliye, kaynak logo', $ed && (int)$ed['efatura'] === 1 && $ed['efatura_senaryo'] === 'TICARIFATURA' && $ed['efatura_pk'] === 'urn:mail:pk@ornek.test' && (int)$ed['eirsaliye'] === 1 && $ed['kaynak'] === 'logo');
ok('e-Dönüşüm metni (cari detayında gösterilen)', cari_edonusum_metni($ed) === 'E-fatura mükellefi · TICARIFATURA · PK: urn:mail:pk@ornek.test · E-irsaliye mükellefi' && cari_edonusum_metni(null) === '');
$lk = cari_logo_kodlari($pdo, [(int)$kA['id']])[(int)$kA['id']] ?? [];
ok('Logo kodları: birincil önce, pasif (atlandi) yok', $lk === ['320.KONK.001', '120.01.001'], json_encode($lk));
ok('gösterim "C00001 - 320.KONK.001"; Logo kodu yoksa yalnız bizim kod', cari_logo_kod_metni((string)$kA['kod'], $lk) === $kA['kod'] . ' - 320.KONK.001' && cari_logo_kod_metni('C00099', []) === 'C00099');
$kD = kart_by_kod('320.01.004');
ok('D: müstahsil, TCKN, ünvan Türkçe BÜYÜK HARF (ı→I, i→İ)', $kD && $kD['tip'] === 'mustahsil' && $kD['tckn'] === $T1 && $kD['unvan'] === 'ÖRNEK ÜRETİCİ ILGIN', json_encode($kD, JSON_UNESCAPED_UNICODE));
$kF = kart_by_kod('120.01.006');
ok('F: kimliksiz kart açıldı (VKN boş, e-posta boş, telefon 10 hane); notlar defterde', $kF && $kF['vergi_no'] === null && $kF['eposta'] === null && $kF['telefon'] === '5320000006'
    && array_intersect(['vkn_gecersiz', 'eposta_gecersiz'], notlar(eslesme('120.01.006'))) === ['vkn_gecersiz', 'eposta_gecersiz']);
$kG = kart_by_kod('120.03.007');
ok('G: yurt dışı 2222222222 kart, e-posta korunur (küçük harf), e-arşiv elektronik', $kG && $kG['vergi_no'] === '2222222222' && $kG['eposta'] === 'ithalat@ornek.test' && (cari_edonusum_oku($pdo, (int)$kG['id'])['earsiv_gonderim'] ?? '') === 'elektronik');
$kH = cari_kart_oku($pdo, (int)$hOnce['id']);
ok('H: mevcut karta BAĞLANDI — yeni kart yok, bizdeki ünvan korunur, yalnız BOŞ alanlar doldu (telefon/e-posta/il)', (int)eslesme('120.01.008')['hedef_id'] === (int)$hOnce['id'] && eslesme('120.01.008')['durum'] === 'baglandi'
    && $kH['unvan'] === 'SEKİZİNCİ ÖRNEK (BİZDEKİ AD)' && $kH['telefon'] === '5320000008' && $kH['eposta'] === 'muhasebe@ornek.test' && $kH['il'] === 'ANTALYA' && in_array('mevcut_karta', notlar(eslesme('120.01.008')), true), json_encode($kH, JSON_UNESCAPED_UNICODE));

echo "\n=== 7. Yeniden çalıştırma + yeni Logo kaydı ===\n";
$kartSay = say_t('cari_kartlar'); $eslSay = say_t('logo_eslesme');
$a3 = logo_cari_aktar($pdo, $FIRMA, $DONEM, $UID);
ok('yeniden Aktar: hiçbir şey yapılmaz (yeni 0, bağla 0, tamamlanan 0), kart/defter sayısı aynı', $a3['yeni'] === 0 && $a3['bagla'] === 0 && $a3['zaten'] === 0 && $a3['hata'] === 0 && say_t('cari_kartlar') === $kartSay && say_t('logo_eslesme') === $eslSay);
ok('plan: bekleyen grup 0, bekleyen pasif 0', ($p2 = logo_cari_plan($pdo, $FIRMA, $DONEM)['ozet']) && $p2['bekleyen_grup'] === 0 && $p2['bekleyen_pasif'] === 0 && $p2['zaten'] === 9);
// Logo'da A grubuna yeni hesap + F'nin telefonu değişti → değişen dosya
$kartlar2 = $kartlar;
$kartlar2[9]['TELEPHONE1'] = '0 (532) 000 00 66';
$kartlar2[] = t_kart('104', '120.05.001', 'ÖRNEK ĞIDA (YENİ ŞUBE HESABI)', ['TAX_ID' => $V1]);
$r = logo_dosya_isle($pdo, t_dosya('cari2.xml', t_xml('AR_APS', 'AR_AP', $kartlar2)), 'cari2.xml', $FIRMA, $DONEM, $UID)[0];
ok('değişen dosya: 1 yeni · 1 değişen · 12 aynı (yinelenmez)', $r['ok'] && !$r['zaten'] && $r['yeni'] === 1 && $r['degisen'] === 1 && $r['ayni'] === 12 && say_t('logo_ham', "tur = 'cari'") === 14, json_encode($r, JSON_UNESCAPED_UNICODE));
$a4 = logo_cari_aktar($pdo, $FIRMA, $DONEM, $UID);
ok('Aktar: yeni Logo hesabı mevcut A kartına bağlandı (tamamlanan 1), yeni kart AÇILMADI', $a4['zaten'] === 1 && $a4['yeni'] === 0 && say_t('cari_kartlar') === $kartSay
    && eslesme('120.05.001')['durum'] === 'birlesti' && (int)eslesme('120.05.001')['hedef_id'] === (int)$kA['id']);

echo "\n=== 8. Kontrol listesi + defter özeti + arama ===\n";
$kl = logo_cari_kontrol_listesi($pdo, $FIRMA, 'vkn_1111');
ok('kontrol: vkn_1111 süzgeci 1 satır (bağlı cari kodu ile)', $kl['toplam'] === 1 && $kl['satirlar'][0]['logo_kod'] === '120.01.005' && $kl['satirlar'][0]['cari_kod'] !== null);
ok('kontrol: birlesti notu 3 grup · tümü ≥ 6 · geçersiz süzgeç kodu yok sayılır', logo_cari_kontrol_listesi($pdo, $FIRMA, 'birlesti')['toplam'] === 3 && logo_cari_kontrol_listesi($pdo, $FIRMA)['toplam'] >= 6
    && logo_cari_kontrol_listesi($pdo, $FIRMA, "x' OR 1=1 --")['toplam'] === logo_cari_kontrol_listesi($pdo, $FIRMA)['toplam']);
$do = logo_cari_defter_ozet($pdo, $FIRMA);
ok('defter özeti: 9 farklı cari kartı', $do['_cari'] === 9 && ($do['aktarildi'] ?? 0) === 8, json_encode($do));
$liste = cari_kart_listesi($pdo, ['q' => '320.KONK.001']);
ok('Cari Kartları araması Logo koduyla bulur ve satıra logo_kodlar ekler', count($liste['satirlar']) === 1 && (int)$liste['satirlar'][0]['id'] === (int)$kA['id'] && ($liste['satirlar'][0]['logo_kodlar'][0] ?? '') === '320.KONK.001');
$satirHtml = cari_kart_satiri($liste['satirlar'][0], false);
ok('kart satırı alt bilgisi "C… - 320.KONK.001"', str_contains($satirHtml, h($kA['kod'] . ' - 320.KONK.001')));
$detay = cari_detay_html($pdo, $kA, cari_ekstre_durum($pdo, $kA, []), 'bilgiler');
ok('cari detayı: Logo kodları + e-Dönüşüm bilgisi', str_contains($detay, 'Logo kodları') && str_contains($detay, '120.05.001') && str_contains($detay, 'e-Dönüşüm') && str_contains($detay, 'TICARIFATURA'));

echo "\n=== 9. Audit: kişisel değer YOK ===\n";
$audit = json_encode($pdo->query('SELECT * FROM audit_log')->fetchAll(), JSON_UNESCAPED_UNICODE);
$sizan = array_filter([$V1, $V2, $V3, $V4, $V5, $T1, '5320000006', '5320000008', 'muhasebe@ornek.test', 'ithalat@ornek.test', 'urn:mail:pk@ornek.test'], static fn(string $x): bool => str_contains((string)$audit, $x));
ok('audit_log\'da VKN/TCKN/telefon/e-posta değeri yok', $sizan === [], implode(',', $sizan));
ok('audit: import logo_aktarim (yükleme) + import logo_cari (aktarım) kayıtları var', say_t('audit_log', "module = 'logo_aktarim' AND action = 'import'") >= 3 && say_t('audit_log', "module = 'logo_cari' AND action = 'import'") >= 4);
$ib = cari_kart_kaydet($pdo, ['kod' => '', 'unvan' => 'IBAN DENEME', 'tip' => 'musteri', 'para_birimi' => 'TRY', 'aktif' => '1', 'iban' => 'TR330006100519786457841326', 'eposta' => 'iban@ornek.test'], $UID);
$audit = json_encode($pdo->query('SELECT * FROM audit_log')->fetchAll(), JSON_UNESCAPED_UNICODE);
ok('cari kart audit: IBAN ve e-posta da maskeli (v626)', $ib['ok'] && !str_contains((string)$audit, 'TR330006100519786457841326') && !str_contains((string)$audit, 'iban@ornek.test'));

echo "\n=== 10. Yetki kapısı ===\n";
$IS_ADMIN = true; $PERMS = [];
ok('yönetici: read + yukle + aktar açık', logo_cari_can('read') && logo_cari_can('yukle') && logo_cari_can('aktar'));
$IS_ADMIN = false;
$PERMS = ['users.admin', 'records.read', 'records.write', 'reports.export', 'muhasebe.cari_kartlari.read', 'muhasebe.cari_dekontlar.read', 'muhasebe.cari_fisler.read', 'muhasebe.cari_tanimlari.read', 'muhasebe.cari.create', 'muhasebe.cari.edit', 'muhasebe.cari.delete', 'hizli_kart.create'];
ok('ilgisiz izinli rol (tüm cari izinleri + users.admin): hepsi KAPALI', !logo_cari_can('read') && !logo_cari_can('yukle') && !logo_cari_can('aktar'));
$PERMS = ['muhasebe.cari_logo_aktarim.read'];
ok('yalnız Gör kutusu: read açık, yükle/aktar kapalı', logo_cari_can('read') && !logo_cari_can('yukle') && !logo_cari_can('aktar'));
$PERMS = ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create'];
ok('Gör + Ekle: yükle açık; aktar ayrıca cari Ekle ister', logo_cari_can('yukle') && !logo_cari_can('aktar'));
$PERMS[] = 'muhasebe.cari.create';
ok('+ cari Ekle: aktar açık', logo_cari_can('aktar'));
ok('edit/delete anahtarı tanımsız (yalnız create)', muhasebe_sayfa_islem_eylemleri('cari_logo_aktarim') === ['create'] && !muhasebe_sayfa_islem_can('cari_logo_aktarim', 'edit') && !muhasebe_sayfa_islem_can('cari_logo_aktarim', 'delete'));
$IS_ADMIN = true; $PERMS = [];
$genis = role_matrix_expand_permissions(['users.admin', 'records.read', 'records.write', 'muhasebe.cari.create', 'muhasebe.cari.edit', 'muhasebe.cari_kartlari.read', 'siparis.read', 'hks.access']);
ok('varsayılan KAPALI: eski izinlerden türetilmez', !array_filter($genis, static fn(string $p): bool => str_contains($p, 'cari_logo_aktarim')));
$helpersMetin = (string)file_get_contents($ROOT . '/config/helpers.php');
preg_match_all('/\$(all_p|pdks_p)\s*=\s*\[(.*?)\];/s', $helpersMetin, $tohum);
ok('kurulum tohumunda ($all_p/$pdks_p) anahtar yok', $tohum[0] !== [] && !str_contains(implode("\n", $tohum[2]), 'cari_logo_aktarim'));

echo "\n=== 11. Sayfa + uç (alt süreç) ===\n";
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'yukle']]);
ok('yönetici GET yükle sekmesi: 200, form cari_logo_kaydet.php multipart, csrf, hazırlık özeti', $r['hata'] === null && $r['kod'] === 200 && str_contains($r['govde'], 'action="cari_logo_kaydet.php"')
    && str_contains($r['govde'], 'multipart/form-data') && str_contains($r['govde'], 'name="csrf"') && str_contains($r['govde'], 'name="dosya[]"'), (string)$r['hata'] . substr($r['govde'], 0, 300));
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'cari', 'onizle' => '1']]);
ok('cari sekmesi önizleme (hepsi aktarılmış): Aktar formu YOK, "aktarılmış" bilgisi', $r['hata'] === null && $r['kod'] === 200 && !str_contains($r['govde'], 'value="cari_aktar"') && str_contains($r['govde'], 'Bütün aktif Logo kartları aktarılmış'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'kontrol', 'not' => 'vkn_1111']]);
ok('kontrol sekmesi: süzgeçli liste 120.01.005 içerir', $r['hata'] === null && str_contains($r['govde'], '120.01.005'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'admin' => false, 'perms' => ['users.admin', 'muhasebe.cari_kartlari.read', 'muhasebe.cari.create']]);
ok('ilgisiz rol GET: forbidden', str_contains((string)$r['hata'], 'forbidden'));
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'admin' => false, 'perms' => ['muhasebe.cari_logo_aktarim.read']]);
ok('yalnız Gör kutulu rol GET: 200, Aktar/yükle formu YOK', $r['hata'] === null && $r['kod'] === 200 && !str_contains($r['govde'], 'name="dosya[]"'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'get' => ['islem' => 'cari_aktar']]);
ok('uç GET → 405', $r['kod'] === 405);
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'cari_aktar', 'csrf' => 'yanlis']]);
ok('uç POST yanlış CSRF → reddedilir, hiçbir şey yazılmaz', $r['kod'] === 403 || str_contains((string)$r['hata'], 'csrf') || str_contains($r['govde'], 'CSRF'), $r['kod'] . ' ' . (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'cari_aktar', 'csrf' => 'test-csrf-belirteci'], 'admin' => false, 'perms' => ['muhasebe.cari_logo_aktarim.read']]);
ok('uç POST yalnız Gör yetkisiyle cari_aktar → forbidden', str_contains((string)$r['hata'], 'forbidden'));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'cari_aktar', 'csrf' => 'test-csrf-belirteci']]);
ok('uç POST yönetici cari_aktar → 303 cari sekmesine + başarı bildirimi', $r['kod'] === 303 && (bool)array_filter($r['basliklar'], static fn(string $h): bool => str_contains($h, 'cari_logo_aktarim.php?sekme=cari'))
    && ($r['flash']['type'] ?? $r['flash']['tip'] ?? '') === 'success', json_encode([$r['kod'], $r['basliklar'], $r['flash'], $r['hata']], JSON_UNESCAPED_UNICODE));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'yukle', 'csrf' => 'test-csrf-belirteci']]);
ok('uç POST yukle dosyasız → 303 + hata bildirimi', $r['kod'] === 303 && in_array($r['flash']['type'] ?? $r['flash']['tip'] ?? '', ['error', 'danger'], true), json_encode([$r['kod'], $r['flash'], $r['hata']], JSON_UNESCAPED_UNICODE));

siparis_test_bitir();

function say_t(string $t, string $w = '1=1'): int { return siparis_test_say(db(), $t, $w); }
