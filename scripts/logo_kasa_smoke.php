<?php
// =========================================================
// scripts/logo_kasa_smoke.php — Logo Aktarım 3. aşama (v632): banka hesapları + kasalar → kasa kartları
//   php scripts/logo_kasa_smoke.php     → çıkış kodu 0 = hepsi geçti
// Dosya tabanlı geçici SQLite (scripts/_cari_test_lib.php). Canlı DB'ye ve gerçek Logo verisine HİÇ dokunmaz.
// Logo dosyaları burada ÜRETİLİR (Windows-1254); banka/hesap adları uydurma, IBAN'lar yalnız biçimce geçerli SENTETİK değerlerdir.
// Kapsam: kasa şeması yoksa kurulum notu · plan (grup, kod türetme + çakışma soneki, para birimi tanımsız, eksi izni, KONK) ·
//         aktarım (kasa_kart_kaydet, defter, aynı IBAN'a bağlama, pasif, seçilmeyen grup) · tekrar güvenli · audit'te IBAN yok ·
//         kapı (yönetici açık / yalnız Logo yetkili rol kapalı / Logo + kasa yetkili rol açık) · sayfa + uç.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/logo_kasa.php';
require_once $ROOT . '/config/logo_aktarim_ui.php';

ini_set('session.save_path', sys_get_temp_dir()); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', '');
@session_start();
$pdo = db();
$UID = 1; $IS_ADMIN = true; $PERMS = [];
$FIRMA = 3; $DONEM = 2026;
$GEC = sys_get_temp_dir() . '/logo_k_' . getmypid() . '_' . bin2hex(random_bytes(3));
@mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });

function t_xml(string $kok, string $etiket, array $kayitlar): string
{
    $o = "<?xml version=\"1.0\" encoding=\"ISO-8859-9\"?>\n<$kok>\n";
    foreach ($kayitlar as $r) {
        $o .= "  <$etiket DBOP=\"INS\" >\n";
        foreach ($r as $k => $v) $o .= "    <$k>" . htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</$k>\n";
        $o .= "  </$etiket>\n";
    }
    return $o . "</$kok>\n";
}
function t_yukle(string $ad, string $utf8): array
{
    global $GEC, $FIRMA, $DONEM;
    $yol = $GEC . '/' . $ad;
    file_put_contents($yol, mb_convert_encoding($utf8, 'Windows-1254', 'UTF-8'));
    return logo_dosya_isle(db(), $yol, $ad, $FIRMA, $DONEM, 1);
}
/** Biçimce geçerli sentetik TR IBAN (TR + 24 hane; gerçek hesap değil). */
function t_iban(string $n): string { return 'TR' . str_pad($n, 24, '0', STR_PAD_LEFT); }
function esl(string $tur, int $ref): ?array
{
    $st = db()->prepare('SELECT * FROM logo_eslesme WHERE tur = ? AND logo_ref = ?');
    $st->execute([$tur, $ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}
function kk(string $tur, int $ref): ?array { $e = esl($tur, $ref); return ($e && $e['hedef_id']) ? kasa_kart_oku(db(), (int)$e['hedef_id']) : null; }

echo "=== 1. Şema ===\n";
cari_t_sema_kur($pdo); cari_ek_migrate($pdo);
$GLOBALS['_logo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$GLOBALS['_kasa_ddl_calistir'] = $GLOBALS['_logo_ddl_calistir'];
logo_aktarim_migrate($pdo);
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'kasa']]);
ok('kasa şeması yokken Kasa / Banka sekmesi: 200 + "Kasa modülü kurulu değil" (form yok)', $r['hata'] === null && $r['kod'] === 200 && str_contains($r['govde'], 'Kasa modülü kurulu değil') && !str_contains($r['govde'], 'kasa_aktar'), (string)$r['hata']);
kasa_migrate($pdo);
ok('kasa_hazir', kasa_hazir($pdo));

// Bizde önceden var olan iki kasa kartı: biri aynı IBAN'lı (bağlanmalı), biri Logo koduyla çakışan kodlu
$IB_VAR = t_iban('9001');
$onceki = kasa_kart_kaydet($pdo, ['kod' => 'BH-1', 'ad' => 'Elle Açılmış Banka', 'tip' => 'banka', 'para_birimi' => 'TRY', 'iban' => $IB_VAR, 'aktif' => '1'], 1);
$cakisan = kasa_kart_kaydet($pdo, ['kod' => '102.02.001', 'ad' => 'Elle Açılmış Kasa', 'tip' => 'nakit', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
ok('ön koşul: iki elle kart', $onceki['ok'] && $cakisan['ok']);

echo "\n=== 2. Yükleme ===\n";
$bankalar = [['INTERNAL_REFERENCE' => '1', 'CODE' => '001', 'TITLE' => 'ÖRNEK BANKASI A.Ş.'], ['INTERNAL_REFERENCE' => '2', 'CODE' => 'KONK', 'TITLE' => 'DENEME KATILIM BANKASI']];
$H = static fn(string $ref, string $tip, string $kod, string $acik, array $ek = []): array => array_merge(['INTERNAL_REFERENCE' => $ref, 'ACCOUNT_TYPE' => $tip, 'CODE' => $kod, 'DESCRIPTION' => $acik, 'BANK_CODE' => '001', 'BRANCH' => '00'], $ek);
$hesaplar = [
    $H('11', '1', '102.01.001', 'ÖRNEK VADESİZ TL', ['IBAN' => t_iban('1001')]),
    $H('12', '1', '102.01.001', 'ESKİ VADESİZ TL', ['RECORD_STATUS' => '1']),                       // aynı Logo kodu + pasif
    $H('13', '2', '300.01.L001', 'ÖRNEK SPOT KREDİ'),                                                // kredi → eksi izinli
    $H('14', '3', '102.02.001', 'ÖRNEK USD HESAP', ['CURRENCY' => '1', 'IBAN' => 'GECERSIZ']),       // kodu bizde dolu → -2; geçersiz IBAN boş
    $H('15', '3', '102.02.002', 'ÖRNEK GBP HESAP', ['CURRENCY' => '17']),                           // GBP tanımsız → atlanır
    $H('16', '5', '12345 678', 'ÖRNEK KREDİ KARTI'),                                                 // boşluk → '-'
    $H('17', '1', '102.09.001', 'KONKORDATO VADESİZ', ['BANK_CODE' => 'KONK']),                      // KONK → varsayılan seçilmez
    $H('18', '4', '102.03.00Ö', 'ÖRNEK EUR KREDİ', ['CURRENCY' => '20']),                           // Ö → O; döviz kredi eksi izinli
    $H('19', '1', '102.01.009', 'AYNI IBANLI HESAP', ['IBAN' => $IB_VAR]),                          // bizdeki BH-1'e bağlanır
];
$kasalar = [['INTERNAL_REFERENCE' => '31', 'CODE' => '00001', 'DESCRIPTION' => 'MERKEZ KASA']];
$y = array_merge(t_yukle('bankalar.xml', t_xml('BANKS', 'BANK', $bankalar)), t_yukle('bankahesaplari.xml', t_xml('BANK_ACCOUNTS', 'BANK_ACCOUNT', $hesaplar)), t_yukle('kasa.xml', t_xml('SAFE_DEPOSITS', 'SAFE_DEPOSIT', $kasalar)));
ok('3 dosya yüklendi (banka 2 · hesap 9 · kasa 1)', count(array_filter($y, static fn(array $r): bool => !empty($r['ok']))) === 3 && array_sum(array_column($y, 'kayit')) === 12, json_encode($y, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Plan (yazmaz) ===\n";
$aSay = (int)$pdo->query('SELECT COUNT(*) FROM kasa_kartlar')->fetchColumn();
$P = logo_kasa_plan($pdo, $FIRMA, $DONEM);
$S = []; foreach ($P['satirlar'] as $s) $S[$s['tur'] . ':' . $s['ref']] = $s;
ok('plan 10 satır, DB değişmez', count($P['satirlar']) === 10 && (int)$pdo->query('SELECT COUNT(*) FROM kasa_kartlar')->fetchColumn() === $aSay);
ok('gruplar: nakit · vadesiz · kredi · doviz · kredi_karti · konk · doviz_kredi', $S['kasa:31']['grup'] === 'nakit' && $S['banka_hesap:11']['grup'] === 'vadesiz' && $S['banka_hesap:13']['grup'] === 'kredi'
    && $S['banka_hesap:14']['grup'] === 'doviz' && $S['banka_hesap:16']['grup'] === 'kredi_karti' && $S['banka_hesap:17']['grup'] === 'konk' && $S['banka_hesap:18']['grup'] === 'doviz_kredi');
ok('kod: Logo kodu; aynı Logo kodu → -2; bizde dolu kod → -2; boşluk → -; Ö → O', $S['banka_hesap:11']['g']['kod'] === '102.01.001' && $S['banka_hesap:12']['g']['kod'] === '102.01.001-2'
    && $S['banka_hesap:14']['g']['kod'] === '102.02.001-2' && $S['banka_hesap:16']['g']['kod'] === '12345-678' && $S['banka_hesap:18']['g']['kod'] === '102.03.00O' && $S['kasa:31']['g']['kod'] === '00001',
    json_encode(array_map(static fn(array $s): string => $s['g']['kod'] ?? '-', $S)));
ok('para birimi: USD/EUR tanımlı; GBP tanımsız → pb_yok; nakit TRY', $S['banka_hesap:14']['g']['para_birimi'] === 'USD' && $S['banka_hesap:18']['g']['para_birimi'] === 'EUR'
    && $S['banka_hesap:15']['durum'] === 'pb_yok' && $P['ozet']['pb_yok'] === ['GBP' => 1] && $S['kasa:31']['g']['para_birimi'] === 'TRY');
ok('eksi izni: kredi / döviz kredi / kredi kartı 1; vadesiz / döviz / nakit 0', $S['banka_hesap:13']['g']['eksi_izin'] === 1 && $S['banka_hesap:18']['g']['eksi_izin'] === 1 && $S['banka_hesap:16']['g']['eksi_izin'] === 1
    && $S['banka_hesap:11']['g']['eksi_izin'] === 0 && $S['banka_hesap:14']['g']['eksi_izin'] === 0 && $S['kasa:31']['g']['eksi_izin'] === 0);
ok('banka adı BANKS\'tan; geçersiz IBAN → null; pasif → aktif 0; tip banka / nakit', $S['banka_hesap:11']['g']['banka_adi'] === 'ÖRNEK BANKASI A.Ş.' && $S['banka_hesap:14']['g']['iban'] === null
    && $S['banka_hesap:12']['g']['aktif'] === 0 && $S['banka_hesap:11']['g']['tip'] === 'banka' && $S['kasa:31']['g']['tip'] === 'nakit');
ok('varsayılan gruplar konkordatoyu içermez', !in_array('konk', logo_kasa_varsayilan_gruplar(), true) && in_array('kredi', logo_kasa_varsayilan_gruplar(), true));

echo "\n=== 4. Sayfa önizleme ===\n";
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'kasa']]);
$b = $r['govde'];
if (($cik = getenv('LOGO_KASA_HTML')) !== false && $cik !== '') file_put_contents($cik, $b);   // görsel deneme için (ör. _test_logo_kasa.html)
ok('Kasa / Banka sekmesi: 200, sekme bağlantısı, kasa_aktar formu, GBP uyarısı', $r['hata'] === null && $r['kod'] === 200 && str_contains($b, 'sekme=kasa') && str_contains($b, 'value="kasa_aktar"') && str_contains($b, 'Tanımsız para birimi: GBP (1)'), (string)$r['hata']);
ok('grup kutuları: KONK işaretsiz, diğerleri işaretli; pasif kutusu işaretli', str_contains($b, 'value="konk" aria-label="Konkordato hesabı aktar">') && str_contains($b, 'value="kredi" aria-label="Kredi hesabı (TL) aktar" checked')
    && str_contains($b, 'name="pasif" value="1" checked'));

echo "\n=== 5. Aktarım ===\n";
$a0 = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'kasa'")->fetchColumn();
$s = logo_kasa_aktar($pdo, $FIRMA, $DONEM, 1, logo_kasa_varsayilan_gruplar(), true);
ok('sonuç: yeni 7 · bağlanan 1 · pb atlanan 1 · seçilmeyen (KONK) 1 · hata 0', $s['ok'] && $s['yeni'] === 7 && $s['bagla'] === 1 && $s['atlanan_pb'] === 1 && $s['atlanan_secim'] === 1 && $s['hata'] === 0, json_encode($s, JSON_UNESCAPED_UNICODE));
$k11 = kk('banka_hesap', 11); $k12 = kk('banka_hesap', 12); $k13 = kk('banka_hesap', 13); $k14 = kk('banka_hesap', 14); $k31 = kk('kasa', 31);
ok('kart: vadesiz — kod/ad/tip/pb/banka adı/IBAN/açıklama LOGO kodu', $k11 && $k11['kod'] === '102.01.001' && $k11['ad'] === 'ÖRNEK VADESİZ TL' && $k11['tip'] === 'banka' && $k11['para_birimi'] === 'TRY'
    && $k11['banka_adi'] === 'ÖRNEK BANKASI A.Ş.' && $k11['iban'] === t_iban('1001') && str_contains((string)$k11['aciklama'], 'LOGO 102.01.001') && (int)$k11['aktif'] === 1 && $k11['depo'] === '', json_encode($k11, JSON_UNESCAPED_UNICODE));
ok('kart: pasif Logo hesabı pasif kart; kredi eksi izinli; USD kart -2 kodlu; nakit kasa', $k12 && (int)$k12['aktif'] === 0 && $k12['kod'] === '102.01.001-2' && $k13 && (int)$k13['eksi_izin'] === 1
    && $k14 && $k14['kod'] === '102.02.001-2' && $k14['para_birimi'] === 'USD' && $k31 && $k31['tip'] === 'nakit' && $k31['ad'] === 'MERKEZ KASA' && $k31['banka_adi'] === null);
ok('aynı IBAN → bizdeki karta bağlandı (yeni kart yok), defter baglandi', ($e = esl('banka_hesap', 19)) && (int)$e['hedef_id'] === (int)$onceki['id'] && $e['durum'] === 'baglandi' && $e['hedef_tablo'] === 'kasa_kartlar');
ok('GBP + KONK için defter satırı YOK (sonra aktarılabilir)', esl('banka_hesap', 15) === null && esl('banka_hesap', 17) === null);
ok('kasa hareketi açılmadı (bakiye yok)', (int)$pdo->query('SELECT COUNT(*) FROM kasa_hareketler')->fetchColumn() === 0);

echo "\n=== 6. Tekrar + konkordato ===\n";
$n0 = (int)$pdo->query('SELECT COUNT(*) FROM kasa_kartlar')->fetchColumn();
$s2 = logo_kasa_aktar($pdo, $FIRMA, $DONEM, 1, logo_kasa_varsayilan_gruplar(), true);
ok('tekrar: yeni 0, zaten 8 (7 yeni + 1 bağlanan), kart sayısı aynı', $s2['yeni'] === 0 && $s2['zaten'] === 8 && (int)$pdo->query('SELECT COUNT(*) FROM kasa_kartlar')->fetchColumn() === $n0, json_encode($s2, JSON_UNESCAPED_UNICODE));
$s3 = logo_kasa_aktar($pdo, $FIRMA, $DONEM, 1, ['konk'], true);
ok('yalnız konkordato seçilince: 1 yeni', $s3['yeni'] === 1 && ($k17 = kk('banka_hesap', 17)) && $k17['banka_adi'] === 'DENEME KATILIM BANKASI');
ok('grup seçilmezse hiçbir şey yapılmaz', !logo_kasa_aktar($pdo, $FIRMA, $DONEM, 1, [], true)['ok']);
$pasifsiz = logo_kasa_plan($pdo, $FIRMA, $DONEM)['ozet'];
ok('plan özeti: GBP hâlâ bekliyor', $pasifsiz['pb_yok'] === ['GBP' => 1] && $pasifsiz['yeni'] === 0);

echo "\n=== 7. Audit ===\n";
$aud = implode("\n", $pdo->query("SELECT COALESCE(old_values, '') || ' ' || COALESCE(new_values, '') FROM audit_log WHERE module IN ('kasa', 'logo_kasa')")->fetchAll(PDO::FETCH_COLUMN));
ok("audit'te IBAN DEĞERİ yok ([var] bayrağı var)", !str_contains($aud, 'TR0000') && !str_contains($aud, t_iban('1001')) && str_contains($aud, '[var]'));
ok('özet audit: import / logo_kasa', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'logo_kasa' AND action = 'import'")->fetchColumn() >= 3);
ok('kart create auditleri yazıldı', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'kasa'")->fetchColumn() >= $a0 + 7);

echo "\n=== 8. Kapı ===\n";
ok('yönetici: logo_kasa_can açık', logo_kasa_can());
$IS_ADMIN = false;
$PERMS = ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.cari.create'];
ok('yalnız Logo Aktarım (+ cari) yetkili rol: kapalı (kasa yazma yok)', !logo_kasa_can());
$PERMS = ['users.admin', 'muhasebe.kasa_fisleri.read', 'muhasebe.kasa.create', 'muhasebe.kasa.edit'];
ok('yalnız kasa yetkili rol: kapalı (Logo Aktarım işlemi yok)', !logo_kasa_can());
$PERMS = ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.kasa_fisleri.read', 'muhasebe.kasa.create', 'muhasebe.kasa.edit'];
ok('Logo Aktarım işlem + kasa yazma yetkili rol: açık', logo_kasa_can());
$IS_ADMIN = true; $PERMS = [];

echo "\n=== 9. Uç ===\n";
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'kasa_aktar', 'csrf' => 'test-csrf-belirteci', 'grup' => ['kredi']], 'admin' => false,
    'perms' => ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.cari_kartlari.read', 'muhasebe.cari.create']]);
ok('uç: kasa yetkisi olmayan rol kasa_aktar → forbidden', str_contains((string)$r['hata'], 'forbidden'), json_encode([$r['kod'], $r['hata']]));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'kasa_aktar', 'csrf' => 'yanlis', 'grup' => ['kredi']]]);
ok('uç: yanlış CSRF reddedilir', $r['kod'] === 403 || str_contains((string)$r['hata'], 'csrf') || str_contains($r['govde'], 'CSRF'));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'kasa_aktar', 'csrf' => 'test-csrf-belirteci', 'grup' => ['kredi', 'vadesiz'], 'pasif' => '1']]);
ok('uç: yönetici kasa_aktar → 303 sekme=kasa + başarı', $r['kod'] === 303 && (bool)array_filter($r['basliklar'], static fn(string $h): bool => str_contains($h, 'sekme=kasa'))
    && ($r['flash']['type'] ?? $r['flash']['tip'] ?? '') === 'success', json_encode([$r['kod'], $r['flash'], $r['hata']], JSON_UNESCAPED_UNICODE));
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'kasa']]);
ok('sayfa: bekleyen yalnız GBP → form GBP için durur (konk/diğerleri aktarılmış)', $r['hata'] === null && str_contains($r['govde'], 'value="kasa_aktar"') && str_contains($r['govde'], 'Tanımsız para birimi: GBP (1)'));

siparis_test_bitir();
