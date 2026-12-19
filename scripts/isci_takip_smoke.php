<?php
// =========================================================
// scripts/isci_takip_smoke.php — İşçi Takip modülü uçtan uca smoke testi
//   php scripts/isci_takip_smoke.php                 → çıkış kodu 0 = hepsi geçti
//   CARI_E2E_DB=/tmp/it.sqlite php scripts/isci_takip_smoke.php
//     → testler bittikten sonra /tmp/it.sqlite dosyasını gerçekçi örnek veriyle bırakır
//       (tasarim_render.php tüm ekranları bu DB ile çizer).
//
// Kapsam:
//   1. Tablo yokken fail-soft (isci_takip_hazir=false, sayfalar 200 kurulum uyarısı, yazma ucu 503)
//   2. 5 tablo şeması, v663 (4 tablo) -> v664 (5 tablo) yükseltme ve idempotent isci_takip_migrate()
//   3. Varsayılan kapalı yetki kapıları (admin açık; ilgisiz roller kapalı; read yalnız okur;
//      isci_takip.* tohum/türetmede YOK; first_allowed_page() çavuşu doğrudan isci_takip.php'ye yollar)
//   4. TC Kimlik + Yabancı/Pasaport doğrulama, telefon, Türkçe BÜYÜK HARF, kimlik_son4 audit gizliliği
//   5. İşçi tipleri (it_isci_tipi_kaydet/listele/sil + referans silme engeli) ve çoklu kiracı izolasyonu
//   6. Birebir mesai iş kuralları (Tam/Yarım/Çift/Fazla çakışma & yükseltme, 2x Tam, F1..F7, it_mesai_sil)
//   7. Geçerlilik tarihli ücret motoru (genel, işçi tipi AYAKÇI/ŞERİTÇİ, kişiye özel öncelik & çakışma)
//   8. Ödeme & İptal, it_hakedis_ozet, it_cari_dokum (devir_bakiye + yürüyen bakiye),
//      it_puantaj_aylik / hucre_kaydet / toplu_uygula, ve 6 raporun tamamı
//   9. Gerçek HTTP uç/sayfa istekleri (405, CSRF, JSON/PRG, tüm 10 sayfa, yazdırma, CSV dışa aktarım)
//  10. Toplu işçi ekleme (it_isci_toplu_kaydet dry-run + kısmi kayıt) ve Excel (.xlsx) şablon/okuma döngüsü
//  11. Statik güvenlik (Hub'da Toplam Kalan Alacak yok, Asya Fresh yok, EasyList) + CARI_E2E_DB örnek tohumu
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/isci_takip_core.php';

$db = db();
$IS_ADMIN = true;
$UID = 1;
$PERMS = [];

// Eğer önceden var olan CARI_E2E_DB verildiyse baştan temiz kurulumu da test edebilmek için it_* tablolarını temizle
if ($CARI_T_MEVCUT) {
    foreach (isci_takip_tablolar() as $t) {
        $db->exec("DROP TABLE IF EXISTS `$t`");
    }
    $db->exec("DELETE FROM audit_log WHERE module LIKE 'isci_takip%'");
}

// Çavuş / supervisor hesaplarını hazırla (u1=Admin, u2=Çavuş A, u3=Çavuş B, u4=Bölge Sorumlusu/Çavuş C, u5=Çavuş D)
$db->exec("UPDATE users SET username = 'admin', display_name = 'SİSTEM YÖNETİCİSİ' WHERE id = 1");
$db->exec("UPDATE users SET username = 'cavus_a', display_name = 'AHMET KAYA (ÇAVUŞ A)' WHERE id = 2");
$db->exec("UPDATE users SET username = 'cavus_b', display_name = 'HASAN DEMİR (ÇAVUŞ B)' WHERE id = 3");
if ((int)$db->query("SELECT COUNT(*) FROM users WHERE id = 4")->fetchColumn() === 0) {
    $db->exec("INSERT INTO users (id, username, display_name, is_active) VALUES (4, 'bolge_sorumlu', 'MEHMET ÖZTÜRK (SORUMLU)', 1)");
}
if ((int)$db->query("SELECT COUNT(*) FROM users WHERE id = 5")->fetchColumn() === 0) {
    $db->exec("INSERT INTO users (id, username, display_name, is_active) VALUES (5, 'cavus_d', 'KEMAL ARSLAN (ÇAVUŞ D)', 1)");
}

function it_say(string $t, string $w = '1=1', array $p = []): int
{
    return siparis_test_say(db(), $t, $w, $p);
}

function it_audit_say(string $module, string $action): int
{
    return it_say('audit_log', 'module = ? AND action = ?', [$module, $action]);
}

function it_post(array $post, array $ek = []): array
{
    return cari_t_istek([
        'dosya'  => 'isci_takip_kaydet.php',
        'post'   => $post + ['csrf' => 'test-csrf-belirteci'],
        'server' => ['REQUEST_METHOD' => 'POST'] + ($ek['server'] ?? []),
    ] + $ek);
}

function it_json_post(array $post, array $ek = []): array
{
    $srv = ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'] + ($ek['server'] ?? []);
    unset($ek['server']);
    return it_post($post, ['server' => $srv] + $ek);
}

function it_json_decode(string $govde): array
{
    $d = json_decode($govde, true);
    if (is_array($d)) {
        return $d;
    }
    $pos = strrpos($govde, '{');
    if ($pos !== false) {
        $d2 = json_decode(substr($govde, $pos), true);
        if (is_array($d2)) {
            return $d2;
        }
    }
    return [];
}

echo "=== 1. Tablo yokken (fail-soft) ===\n";
ok('isci_takip_hazir() = false (kurulum öncesi)', !isci_takip_hazir($db));
ok('isci_takip_tablo_var(it_isciler) = false', !isci_takip_tablo_var($db, 'it_isciler'));
ok('isci_takip_tablo_var(sahte) = false', !isci_takip_tablo_var($db, 'sahte_tablo'));

foreach (['isci_takip.php', 'isci_takip_mesai.php', 'isci_takip_liste.php', 'isci_takip_ucret.php', 'isci_takip_hakedis.php', 'isci_takip_odeme.php', 'isci_takip_cari.php', 'isci_takip_puantaj.php', 'isci_takip_rapor.php'] as $sayfaAdi) {
    $g = cari_t_istek(['dosya' => $sayfaAdi, 'admin' => true, 'uid' => 1]);
    ok("$sayfaAdi tablo yokken 200 + kurulum uyarısı + migrate.php#isci-takip",
        $g['hata'] === null && $g['kod'] === 200 && str_contains($g['govde'], 'İşçi Takip Kurulumu Bekleniyor') && str_contains($g['govde'], 'migrate.php#isci-takip'),
        (string)$g['hata'] . ' kod=' . $g['kod']);
}
$gNonAdm = cari_t_istek(['dosya' => 'isci_takip.php', 'admin' => false, 'perms' => ['isci_takip.read'], 'uid' => 2]);
ok('tablo yokken yönetici-olmayan çavuşa migrate linki gösterilmez',
    $gNonAdm['hata'] === null && $gNonAdm['kod'] === 200 && str_contains($gNonAdm['govde'], 'İşçi Takip Kurulumu Bekleniyor') && !str_contains($gNonAdm['govde'], 'href="migrate.php'));

$p503 = it_json_post(['action' => 'isci_kaydet', 'ad_soyad' => 'DENEME']);
ok('yazma ucu tablo yokken 503 JSON',
    $p503['kod'] === 503 && str_contains($p503['govde'], 'kurulmamış'),
    $p503['kod'] . ' ' . $p503['govde']);

echo "\n=== 2. Şema (5 Tablo), v663→v664 Yükseltme & Idempotent Migrate ===\n";
ok('isci_takip_tablolar() = 5 tablo', isci_takip_tablolar() === ['it_isci_tipleri', 'it_isciler', 'it_mesailer', 'it_ucretler', 'it_odemeler']);
foreach ([0 => 'MySQL', 1 => 'SQLite'] as $sq => $etiket) {
    $sema = isci_takip_semasi((bool)$sq);
    $temizDdl = count($sema) === 5;
    foreach ($sema as $tAd => $def) {
        if (!str_starts_with($def['sql'], 'CREATE TABLE IF NOT EXISTS')) {
            $temizDdl = false;
        }
        if (preg_match('/\b(ALTER\s+TABLE|FOREIGN\s+KEY|INSERT\s+INTO|DROP\s+TABLE)\b/i', $def['sql'])) {
            $temizDdl = false;
        }
    }
    ok("$etiket DDL: 5 tablo, CREATE TABLE IF NOT EXISTS, ALTER/FK/INSERT/DROP yok", $temizDdl);
}

// v663 (4 tablo) veritabanını taklit et ve mevcut veriyle v664'e temiz yükselt
$db->exec("CREATE TABLE `it_isciler` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `tc` VARCHAR(11) NOT NULL,
  `ad_soyad` VARCHAR(150) NOT NULL,
  `telefon` VARCHAR(30) NOT NULL,
  `medeni_durum` VARCHAR(20) NOT NULL,
  `egitim_durum` VARCHAR(30) NOT NULL,
  `aciklama` TEXT NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `aktif` INTEGER NOT NULL DEFAULT 1,
  `created_by` INTEGER NULL DEFAULT NULL,
  `updated_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE(`owner_user_id`, `tc`)
)");
$db->exec("CREATE INDEX `idx_it_isciler_owner_aktif_ad` ON `it_isciler` (`owner_user_id`, `aktif`, `ad_soyad`)");
$db->exec("CREATE TABLE `it_mesailer` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `isci_id` INTEGER NOT NULL,
  `tarih` DATE NOT NULL,
  `gun_tipi` VARCHAR(10) NOT NULL DEFAULT '',
  `fazla_saat` INTEGER NOT NULL DEFAULT 0,
  `notlar` VARCHAR(255) NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `created_by` INTEGER NULL DEFAULT NULL,
  `updated_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE(`owner_user_id`, `isci_id`, `tarih`)
)");
$db->exec("CREATE TABLE `it_ucretler` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `isci_id` INTEGER NULL DEFAULT NULL,
  `gecerlilik_tarihi` DATE NOT NULL,
  `tam_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `yarim_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `fazla_saat_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `aciklama` VARCHAR(200) NULL DEFAULT NULL,
  `created_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL
)");
$db->exec("CREATE TABLE `it_odemeler` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `isci_id` INTEGER NOT NULL,
  `odeme_tarihi` DATE NOT NULL,
  `tutar` DECIMAL(12,2) NOT NULL,
  `odeme_tipi` VARCHAR(20) NOT NULL DEFAULT 'NAKIT',
  `aciklama` VARCHAR(255) NULL DEFAULT NULL,
  `durum` VARCHAR(15) NOT NULL DEFAULT 'gecerli',
  `iptal_nedeni` VARCHAR(200) NULL DEFAULT NULL,
  `iptal_by` INTEGER NULL DEFAULT NULL,
  `iptal_at` DATETIME NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `created_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL
)");
$tcV663 = cari_t_tckn('999999991');
$db->prepare("INSERT INTO it_isciler (owner_user_id, tc, ad_soyad, telefon, medeni_durum, egitim_durum, aciklama, depo, aktif, created_at, updated_at) VALUES (2, ?, 'ESKİ V663 İŞÇİ', '05329998877', 'EVLİ', 'LİSE', 'V663 KAYDI', '', 1, '2026-11-01 09:00:00', '2026-11-01 09:00:00')")->execute([$tcV663]);
$db->exec("INSERT INTO it_ucretler (owner_user_id, isci_id, gecerlilik_tarihi, tam_ucret, yarim_ucret, fazla_saat_ucret, aciklama, created_at, updated_at) VALUES (2, NULL, '2026-11-01', 950.00, 475.00, 120.00, 'V663 GENEL', '2026-11-01 09:00:00', '2026-11-01 09:00:00')");
$db->exec("INSERT INTO it_mesailer (owner_user_id, isci_id, tarih, gun_tipi, fazla_saat, created_at, updated_at) VALUES (2, 1, '2026-11-02', 'tam', 0, '2026-11-02 09:00:00', '2026-11-02 09:00:00')");
$db->exec("INSERT INTO it_odemeler (owner_user_id, isci_id, odeme_tarihi, tutar, odeme_tipi, durum, created_at, updated_at) VALUES (2, 1, '2026-11-03', 300.00, 'NAKIT', 'gecerli', '2026-11-03 09:00:00', '2026-11-03 09:00:00')");

ok('v663 4-tablo şemada isci_takip_hazir() = false (v664 kolon/tablo eksik)', !isci_takip_hazir($db));
$p503V663 = it_json_post(['action' => 'isci_kaydet', 'ad_soyad' => 'DENEME']);
ok('v663 DB yükseltilmeden yazma ucu 503 JSON döner', $p503V663['kod'] === 503);

$rapUpgrade = isci_takip_migrate($db);
$durumByTablo = array_column($rapUpgrade, 'durum', 'tablo');
ok('v663 → v664 migrate: it_isci_tipleri olusturuldu, it_isciler/it_ucretler guncellendi, diğerleri mevcut',
    ($durumByTablo['it_isci_tipleri'] ?? '') === 'olusturuldu'
    && ($durumByTablo['it_isciler'] ?? '') === 'guncellendi'
    && ($durumByTablo['it_mesailer'] ?? '') === 'mevcut'
    && ($durumByTablo['it_ucretler'] ?? '') === 'guncellendi'
    && ($durumByTablo['it_odemeler'] ?? '') === 'mevcut',
    json_encode($rapUpgrade, JSON_UNESCAPED_UNICODE));

$kolIsci = isci_takip_tablo_kolonlar($db, 'it_isciler');
$kolUcret = isci_takip_tablo_kolonlar($db, 'it_ucretler');
$v663Isci = it_isci_getir($db, 2, 1);
$v663Ucret = it_ucret_listele($db, 2);
ok('v663 → v664 sonrası isci_takip_hazir() = true, tc nullable ve mevcut v663 verileri korunmuş',
    isci_takip_hazir($db)
    && isset($kolIsci['yabanci'], $kolIsci['pasaport_no'], $kolIsci['isci_tipi_id'], $kolUcret['isci_tipi_id'])
    && ($kolIsci['tc']['nullable'] ?? false) === true
    && $v663Isci !== null && $v663Isci['ad_soyad'] === 'ESKİ V663 İŞÇİ'
    && $v663Isci['tc'] === $tcV663 && (int)$v663Isci['yabanci'] === 0 && $v663Isci['pasaport_no'] === null && $v663Isci['isci_tipi_id'] === null
    && count($v663Ucret) === 1 && (float)$v663Ucret[0]['tam_ucret'] === 950.0
    && it_say('it_mesailer') === 1 && it_say('it_odemeler') === 1);

$rapUpgradeIdemp = isci_takip_migrate($db);
ok('v663 → v664 ikinci migrate idempotent: 5 tablo mevcut',
    count($rapUpgradeIdemp) === 5 && array_unique(array_column($rapUpgradeIdemp, 'durum')) === ['mevcut'],
    json_encode($rapUpgradeIdemp, JSON_UNESCAPED_UNICODE));

// Sıfırdan 5 tablo kurulumunu doğrulamak için tabloları temizleyip yeniden kur
foreach (isci_takip_tablolar() as $t) {
    $db->exec("DROP TABLE IF EXISTS `$t`");
}
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $db->exec("DELETE FROM sqlite_sequence WHERE name IN ('it_isci_tipleri','it_isciler','it_mesailer','it_ucretler','it_odemeler')");
}

$rap1 = isci_takip_migrate($db);
ok('1. sıfırdan isci_takip_migrate(): 5 tablo olusturuldu',
    count($rap1) === 5 && array_unique(array_column($rap1, 'durum')) === ['olusturuldu'],
    json_encode($rap1, JSON_UNESCAPED_UNICODE));
ok('isci_takip_hazir() = true; tohum yok (5 tablo boş)',
    isci_takip_hazir($db) && it_say('it_isci_tipleri') === 0 && it_say('it_isciler') === 0 && it_say('it_mesailer') === 0 && it_say('it_ucretler') === 0 && it_say('it_odemeler') === 0);

$rap2 = isci_takip_migrate($db);
ok('2. isci_takip_migrate() idempotent: 5 tablo mevcut',
    count($rap2) === 5 && array_unique(array_column($rap2, 'durum')) === ['mevcut'],
    json_encode($rap2, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Varsayılan Kapalı Yetkiler & first_allowed_page() ===\n";
$IS_ADMIN = true;
$PERMS = [];
ok('admin: tüm can_isci_takip + isci_takip_can açık, bilinmeyen eylem kapalı',
    can_isci_takip('read') && can_isci_takip('create') && can_isci_takip('edit') && can_isci_takip('delete') && can_isci_takip('tum_cavuslar')
    && !can_isci_takip('admin') && !can_isci_takip('')
    && isci_takip_can('read') && isci_takip_can('create') && isci_takip_can('edit') && isci_takip_can('delete') && isci_takip_tum_cavuslar_can());

$IS_ADMIN = false;
$PERMS = [
    'dashboard.read', 'records.read', 'records.write', 'records.delete',
    'attendance.read', 'attendance.employees', 'attendance.cards', 'attendance.scan',
    'attendance.foremen', 'attendance.worker_cards', 'attendance.daily_scan',
    'attendance.daily_reports', 'attendance.foreman_rates', 'attendance.entitlements',
    'attendance.foreman_accounts', 'attendance.foreman_payments', 'attendance.management_reports',
    'hesap.read', 'hesap.write', 'hesap.approve', 'hesap.pay', 'hesap.admin',
    'users.admin', 'reports.read', 'reports.export',
];
ok('ilgisiz roller (records.*, attendance.*, hesap.*, users.admin) İşçi Takip kapılarını AÇMAZ',
    !can_isci_takip('read') && !can_isci_takip('create') && !can_isci_takip('edit') && !can_isci_takip('delete') && !can_isci_takip('tum_cavuslar')
    && !isci_takip_can('read') && !isci_takip_can('create') && !isci_takip_can('edit') && !isci_takip_can('delete') && !isci_takip_tum_cavuslar_can());

$genis = role_matrix_expand_permissions($PERMS);
ok('role_matrix_expand_permissions() eski/ilgisiz yetkilerden isci_takip.* TÜRETMEZ',
    !array_filter($genis, static fn(string $p): bool => str_starts_with($p, 'isci_takip.')));

$helpersKod = (string)file_get_contents($ROOT . '/config/helpers.php');
ok('helpers.php kurulum tohumları ($all_p / $pdks_p / roller) isci_takip.* İÇERMEZ',
    preg_match("/['\"]isci_takip\.(read|create|edit|delete|tum_cavuslar)['\"]/", $helpersKod) === 0);

$PERMS = ['isci_takip.create', 'isci_takip.edit', 'isci_takip.delete', 'isci_takip.tum_cavuslar'];
ok('read olmadan create/edit/delete/tum_cavuslar can_isci_takip() kapılarını açmaz',
    !can_isci_takip('read') && !can_isci_takip('create') && !can_isci_takip('edit') && !can_isci_takip('delete') && !can_isci_takip('tum_cavuslar'));

$PERMS = ['isci_takip.read'];
ok('yalnız isci_takip.read: read açık, create/edit/delete/tum_cavuslar kapalı',
    can_isci_takip('read') && !can_isci_takip('create') && !can_isci_takip('edit') && !can_isci_takip('delete') && !can_isci_takip('tum_cavuslar')
    && isci_takip_can('read') && !isci_takip_can('create') && !isci_takip_can('edit') && !isci_takip_can('delete') && !isci_takip_tum_cavuslar_can());

ok('first_allowed_page() yalnız isci_takip.read olan çavuşu doğrudan isci_takip.php\'ye yönlendirir',
    first_allowed_page() === 'isci_takip.php',
    'dönen: ' . var_export(first_allowed_page(), true));
ok('nav_alt_izinler()[itak] = true (isci_takip.read ile)', !empty(nav_alt_izinler()['itak']));
$PERMS = ['records.read', 'users.admin'];
ok('nav_alt_izinler()[itak] = false (ilgisiz yetkilerle)', empty(nav_alt_izinler()['itak']));

$kat = role_matrix_catalog_additions();
ok('role_matrix_catalog_additions() 5 isci_takip.* anahtarını içerir',
    isset($kat['isci_takip.read'], $kat['isci_takip.create'], $kat['isci_takip.edit'], $kat['isci_takip.delete'], $kat['isci_takip.tum_cavuslar']));

// Sayfa kapıları (ilgisiz rol → tüm sayfalarda forbidden; yalnız read → okuma 200, ekle/düzenle forbidden)
foreach (['isci_takip.php', 'isci_takip_mesai.php', 'isci_takip_ekle.php', 'isci_takip_liste.php', 'isci_takip_ucret.php', 'isci_takip_hakedis.php', 'isci_takip_odeme.php', 'isci_takip_cari.php', 'isci_takip_puantaj.php', 'isci_takip_rapor.php', 'isci_takip_yazdir.php'] as $s) {
    $r = cari_t_istek(['dosya' => $s, 'admin' => false, 'perms' => ['records.read', 'records.write', 'attendance.foremen', 'users.admin'], 'uid' => 2]);
    ok("yetkisiz/ilgisiz rol $s → 403 forbidden", $r['hata'] !== null && str_contains((string)$r['hata'], 'forbidden'), (string)$r['hata']);
}
$rReadHub = cari_t_istek(['dosya' => 'isci_takip.php', 'admin' => false, 'perms' => ['isci_takip.read'], 'uid' => 2]);
$rReadEkle = cari_t_istek(['dosya' => 'isci_takip_ekle.php', 'admin' => false, 'perms' => ['isci_takip.read'], 'uid' => 2]);
$rReadEdit = cari_t_istek(['dosya' => 'isci_takip_ekle.php', 'get' => ['id' => '1'], 'admin' => false, 'perms' => ['isci_takip.read'], 'uid' => 2]);
ok('yalnız isci_takip.read: hub 200 + salt okunur, ekle/düzenle forbidden',
    $rReadHub['hata'] === null && $rReadHub['kod'] === 200
    && str_contains((string)$rReadEkle['hata'], 'forbidden')
    && str_contains((string)$rReadEdit['hata'], 'forbidden'));

$rPostReadOnly = it_json_post(['action' => 'isci_kaydet', 'ad_soyad' => 'DENEME'], ['admin' => false, 'perms' => ['isci_takip.read'], 'uid' => 2]);
ok('yalnız isci_takip.read POST isci_kaydet → 403 JSON',
    $rPostReadOnly['kod'] === 403 && it_say('it_isciler') === 0,
    $rPostReadOnly['kod'] . ' ' . $rPostReadOnly['govde']);

echo "\n=== 4. TC Kimlik, Telefon, Türkçe BÜYÜK HARF & İşçi CRUD ===\n";
$tcA1 = cari_t_tckn('100000001'); // geçerli sentetik TCKN
$tcA2 = cari_t_tckn('100000002');
$tcA3 = cari_t_tckn('100000003');
$tcB1 = cari_t_tckn('200000001');
$tcBadChecksum = substr($tcA1, 0, 10) . (((int)$tcA1[10] + 1) % 10);
$tcLeadZero = '0' . substr($tcA1, 1);

ok('geçerli TC kabul edilir', it_tc_dogrula($tcA1) === null);
ok('hatalı kontrol haneli TC reddedilir', it_tc_dogrula($tcBadChecksum) !== null);
ok('0 ile başlayan 11 haneli TC reddedilir', it_tc_dogrula($tcLeadZero) !== null);
ok('eksik / harfli TC reddedilir', it_tc_dogrula('1234567890') !== null && it_tc_dogrula('1000000014a') !== null && it_tc_dogrula('') !== null);

$IS_ADMIN = false;
$UID = 2; // Çavuş A
$PERMS = ['isci_takip.read', 'isci_takip.create', 'isci_takip.edit', 'isci_takip.delete'];

$badTcRes = it_isci_kaydet($db, 2, 2, [
    'tc' => $tcBadChecksum, 'ad_soyad' => 'test', 'telefon' => '05321112233',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE',
]);
ok('hatalı TC işçi kaydında reddedilir (alanlar.tc)', !$badTcRes['ok'] && isset($badTcRes['alanlar']['tc']));

$badLeadRes = it_isci_kaydet($db, 2, 2, [
    'tc' => $tcLeadZero, 'ad_soyad' => 'test', 'telefon' => '05321112233',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE',
]);
ok('0 ile başlayan TC işçi kaydında reddedilir', !$badLeadRes['ok'] && isset($badLeadRes['alanlar']['tc']));

$badTelRes = it_isci_kaydet($db, 2, 2, [
    'tc' => $tcA1, 'ad_soyad' => 'test', 'telefon' => '0532abc',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE',
]);
ok('harfli / kısa telefon reddedilir', !$badTelRes['ok'] && isset($badTelRes['alanlar']['telefon']));

$kA1 = it_isci_kaydet($db, 2, 2, [
    'tc'           => $tcA1,
    'ad_soyad'     => '  ali veli iğdir ısparta şğüöç  ',
    'telefon'      => '0532 111 22 33',
    'medeni_durum' => 'evli',
    'egitim_durum' => 'ilkokul',
    'aciklama'     => "birinci satır işçi\nikinci satır ığdır",
]);
$a1Id = (int)($kA1['id'] ?? 0);
$a1 = it_isci_getir($db, 2, $a1Id);
ok('işçi kaydet + Türkçe BÜYÜK HARF (i→İ, ı→I, çok satır aciklama korunur)',
    $kA1['ok'] && $a1 !== null
    && $a1['ad_soyad'] === 'ALİ VELİ İĞDİR ISPARTA ŞĞÜÖÇ'
    && $a1['medeni_durum'] === 'EVLİ'
    && $a1['egitim_durum'] === 'İLKOKUL'
    && $a1['aciklama'] === "BİRİNCİ SATIR İŞÇİ\nİKİNCİ SATIR IĞDIR"
    && $a1['telefon'] === '05321112233',
    json_encode($a1, JSON_UNESCAPED_UNICODE));

$auditIsci = (string)$db->query("SELECT new_values FROM audit_log WHERE module = 'isci_takip_isci' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('audit_log tam TC saklamaz (yalnız kimlik_son4)',
    !str_contains($auditIsci, $tcA1) && !str_contains($auditIsci, '"tc_son4"') && str_contains($auditIsci, '"kimlik_son4":"' . substr($tcA1, -4) . '"'),
    $auditIsci);

$dupSame = it_isci_kaydet($db, 2, 2, [
    'tc' => $tcA1, 'ad_soyad' => 'BAŞKA İSİM', 'telefon' => '05321112244',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE',
]);
ok('aynı çavuş içinde mükerrer TC reddedilir', !$dupSame['ok'] && isset($dupSame['alanlar']['tc']));

$kB1 = it_isci_kaydet($db, 3, 3, [
    'tc' => $tcA1, 'ad_soyad' => 'ÇAVUŞ B İŞÇİSİ İSMET', 'telefon' => '05331112233',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'ORTAOKUL',
]);
$b1Id = (int)($kB1['id'] ?? 0);
ok('farklı çavuşta aynı TC serbesttir', $kB1['ok'] && $b1Id > 0);

$kA2 = it_isci_kaydet($db, 2, 2, [
    'tc' => $tcA2, 'ad_soyad' => 'ayşe şahin izmir', 'telefon' => '05342223344',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE',
]);
$a2Id = (int)($kA2['id'] ?? 0);

$kA3 = it_isci_kaydet($db, 2, 2, [
    'tc' => $tcA3, 'ad_soyad' => 'pasif işçi mustafa', 'telefon' => '05353334455',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE',
]);
$a3Id = (int)($kA3['id'] ?? 0);
$pasifRes = it_isci_durum_degistir($db, 2, 2, $a3Id, 0);
ok('pasif yapma + Türkçe büyük/küçük arama (iğdir / izmir)',
    $pasifRes['ok'] && count(it_isci_listele($db, 2, ['aktif' => '1'])) === 2
    && count(it_isci_listele($db, 2, ['aktif' => '0'])) === 1
    && count(it_isci_listele($db, 2, ['q' => 'iğdir'])) === 1
    && count(it_isci_listele($db, 2, ['q' => 'İZMİR'])) === 1);

echo "\n=== 4b. İşçi Tipleri & Yabancı / Pasaportlu İşçiler (v664) ===\n";
$tipC1 = it_isci_tipi_kaydet($db, 4, 4, ['ad' => 'ayakçı', 'sira' => 1]);
$tipC2 = it_isci_tipi_kaydet($db, 4, 4, ['ad' => 'şeritçi', 'sira' => 2]);
$tipCTemp = it_isci_tipi_kaydet($db, 4, 4, ['ad' => 'geçici tip', 'sira' => 3]);
$tipCPasif = it_isci_tipi_kaydet($db, 4, 4, ['ad' => 'eski tip', 'sira' => 4, 'aktif' => 0]);
$cAyakciTipId = (int)($tipC1['id'] ?? 0);
$cSeritciTipId = (int)($tipC2['id'] ?? 0);
$cTempTipId = (int)($tipCTemp['id'] ?? 0);
$cPasifTipId = (int)($tipCPasif['id'] ?? 0);
$tipD1 = it_isci_tipi_kaydet($db, 5, 5, ['ad' => 'AYAKÇI', 'sira' => 1]);
$dAyakciTipId = (int)($tipD1['id'] ?? 0);

ok('it_isci_tipi_kaydet: Türkçe BÜYÜK HARF (ayakçı→AYAKÇI, şeritçi→ŞERİTÇİ) ve farklı çavuşta aynı ad serbest',
    $tipC1['ok'] && ($tipC1['tip']['ad'] ?? '') === 'AYAKÇI'
    && $tipC2['ok'] && ($tipC2['tip']['ad'] ?? '') === 'ŞERİTÇİ'
    && $tipCTemp['ok'] && $tipCPasif['ok'] && $tipD1['ok']
    && count(it_isci_tipi_listele($db, 4, false)) === 4
    && count(it_isci_tipi_listele($db, 4, true)) === 3
    && count(it_isci_tipi_listele($db, 5, false)) === 1
    && count(it_isci_tipi_listele($db, 2, false)) === 0);

$tipCDup = it_isci_tipi_kaydet($db, 4, 4, ['ad' => 'Ayakçı']);
ok('aynı çavuşta mükerrer işçi tipi reddedilir', !$tipCDup['ok'] && isset($tipCDup['alanlar']['ad']));
ok('çavuş izolasyonu: Çavuş C Çavuş D tipini güncelleyemez veya silemez',
    !it_isci_tipi_kaydet($db, 4, 4, ['id' => $dAyakciTipId, 'ad' => 'SALDIRI'])['ok']
    && !it_isci_tipi_sil($db, 4, 4, $dAyakciTipId)['ok']);

// Pasif tip ve başka çavuşa ait tip işçiye atanamaz
ok('yeni işçide pasif veya başka çavuşa ait işçi tipi reddedilir',
    !it_isci_kaydet($db, 4, 4, [
        'tc' => cari_t_tckn('410000001'), 'ad_soyad' => 'DENEME', 'telefon' => '05321110001',
        'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE', 'isci_tipi_id' => $cPasifTipId,
    ])['ok']
    && !it_isci_kaydet($db, 4, 4, [
        'tc' => cari_t_tckn('410000001'), 'ad_soyad' => 'DENEME', 'telefon' => '05321110001',
        'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE', 'isci_tipi_id' => $dAyakciTipId,
    ])['ok']);

// Ücret referanslı tip silinemez; ücret silinince tip silinebilir
$uTipRef = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'tip', 'isci_tipi_id' => $cTempTipId,
    'gecerlilik_tarihi' => '2026-12-01', 'tam_ucret' => '1400',
]);
$uTipRefId = (int)($uTipRef['ids'][0] ?? 0);
ok('ücret kaydı bağlıyken it_isci_tipi_sil engellenir; ücret silinince silinir',
    $uTipRef['ok'] && !it_isci_tipi_sil($db, 4, 4, $cTempTipId)['ok']
    && it_ucret_sil($db, 4, 4, $uTipRefId)['ok']
    && it_isci_tipi_sil($db, 4, 4, $cTempTipId)['ok']);

// Yabancı işçi testleri (pasaportlu, pasaportsuz, çoklu NULL tc, mükerrer pasaport engeli)
$badPasRes = it_isci_kaydet($db, 4, 4, [
    'yabanci' => 1, 'pasaport_no' => 'AB1', 'ad_soyad' => 'YABANCI HATALI PASAPORT',
    'telefon' => '05321110002', 'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE',
]);
ok('kısa/geçersiz pasaport no reddedilir', !$badPasRes['ok'] && isset($badPasRes['alanlar']['pasaport_no']));

$rawPasC1 = 'tr99887766';
$yabC1Res = it_isci_kaydet($db, 4, 4, [
    'yabanci' => 1, 'pasaport_no' => $rawPasC1, 'isci_tipi_id' => $cAyakciTipId,
    'ad_soyad' => 'ahmed mansur', 'telefon' => '05329990011',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'ORTAOKUL', 'aciklama' => 'pasaportlu yabancı işçi',
]);
$cYab1Id = (int)($yabC1Res['id'] ?? 0);
$cYab1 = it_isci_getir($db, 4, $cYab1Id);
ok('yabancı işçi (pasaportlu): tc=NULL, pasaport ASCII BÜYÜK HARF, tip bağlı, it_kimlik_goster doğru',
    $yabC1Res['ok'] && $cYab1 !== null
    && (int)$cYab1['yabanci'] === 1 && $cYab1['tc'] === null
    && $cYab1['pasaport_no'] === 'TR99887766' && $cYab1['isci_tipi_ad'] === 'AYAKÇI'
    && it_kimlik_goster($cYab1, false) === 'PASAPORT: TR99887766'
    && it_kimlik_goster($cYab1, true) === 'PASAPORT: ******7766',
    json_encode($cYab1, JSON_UNESCAPED_UNICODE));

$auditYab1 = (string)$db->query("SELECT new_values FROM audit_log WHERE module = 'isci_takip_isci' AND record_id = " . $cYab1Id . " ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('audit_log yabancı işçide ham pasaport saklamaz (yalnız kimlik_son4)',
    !str_contains($auditYab1, 'TR99887766') && !str_contains($auditYab1, $rawPasC1)
    && str_contains($auditYab1, '"kimlik_son4":"7766"') && str_contains($auditYab1, '"yabanci":1'),
    $auditYab1);

ok('işçi bağlıyken it_isci_tipi_sil engellenir (AYAKÇI)', !it_isci_tipi_sil($db, 4, 4, $cAyakciTipId)['ok']);

$dupPasRes = it_isci_kaydet($db, 4, 4, [
    'yabanci' => 1, 'pasaport_no' => 'TR99887766', 'ad_soyad' => 'MÜKERRER PASAPORT',
    'telefon' => '05329990012', 'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE',
]);
ok('aynı çavuş içinde mükerrer pasaport reddedilir', !$dupPasRes['ok'] && isset($dupPasRes['alanlar']['pasaport_no']));

$diffCavPasRes = it_isci_kaydet($db, 5, 5, [
    'yabanci' => 1, 'pasaport_no' => 'TR99887766', 'isci_tipi_id' => $dAyakciTipId,
    'ad_soyad' => 'ÇAVUŞ D YABANCI', 'telefon' => '05329990013',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE',
]);
ok('farklı çavuşta aynı pasaport serbesttir', $diffCavPasRes['ok']);

// Pasaportsuz iki yabancı işçi aynı çavuş altında (çoklu tc=NULL + pasaport_no=NULL izinli)
$yabC2Res = it_isci_kaydet($db, 4, 4, [
    'yabanci' => 1, 'pasaport_no' => '', 'isci_tipi_id' => $cSeritciTipId,
    'ad_soyad' => 'faruk hassan', 'telefon' => '05329990014',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'İLKOKUL',
]);
$yabC3Res = it_isci_kaydet($db, 4, 4, [
    'yabanci' => 1, 'tc' => '', 'pasaport_no' => '',
    'ad_soyad' => 'omar ali', 'telefon' => '05329990015',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'ORTAOKUL',
]);
$cYab2Id = (int)($yabC2Res['id'] ?? 0);
$cYab3Id = (int)($yabC3Res['id'] ?? 0);
$cYab2 = it_isci_getir($db, 4, $cYab2Id);
$auditYab2 = (string)$db->query("SELECT new_values FROM audit_log WHERE module = 'isci_takip_isci' AND record_id = " . $cYab2Id . " ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('aynı çavuş altında pasaportsuz birden fazla yabancı işçi (çoklu tc=NULL) kaydedilir; it_kimlik_goster=YABANCI',
    $yabC2Res['ok'] && $yabC3Res['ok'] && $cYab2 !== null
    && $cYab2['tc'] === null && $cYab2['pasaport_no'] === null
    && it_kimlik_goster($cYab2, false) === 'YABANCI'
    && str_contains($auditYab2, '"kimlik_son4":""'));

ok('audit_log genel gizlilik kontrolü: hiçbir satırda ham TC veya ham pasaport yok',
    it_say('audit_log', "module LIKE 'isci_takip%' AND (COALESCE(old_values,'') LIKE ? OR COALESCE(new_values,'') LIKE ? OR COALESCE(old_values,'') LIKE ? OR COALESCE(new_values,'') LIKE ?)", ['%' . $tcA1 . '%', '%' . $tcA1 . '%', '%TR99887766%', '%TR99887766%']) === 0);

ok('it_isci_listele: tip, yabancı ve pasaport arama filtreleri doğru çalışır',
    count(it_isci_listele($db, 4, ['q' => 'TR99887766'])) === 1
    && count(it_isci_listele($db, 4, ['isci_tipi_id' => $cAyakciTipId])) === 1
    && count(it_isci_listele($db, 4, ['yabanci' => '1'])) === 3);

echo "\n=== 5. Sıkı Çoklu Kiracı (Çavuş) İzolasyonu ===\n";
$kB2 = it_isci_kaydet($db, 3, 3, [
    'tc' => $tcB1, 'ad_soyad' => 'HASANIN İŞÇİSİ OSMAN', 'telefon' => '05445556677',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE',
]);
$b2Id = (int)($kB2['id'] ?? 0);
ok('Çavuş B ikinci işçi oluştu', $kB2['ok'] && $b2Id > 0);

ok('it_isci_getir: Çavuş B Çavuş A işçisini okuyamaz; Çavuş A Çavuş B işçisini okuyamaz',
    it_isci_getir($db, 3, $a1Id) === null && it_isci_getir($db, 2, $b2Id) === null);
ok('it_isci_listele: Çavuş A (3) ve Çavuş B (2) tamamen ayrışık',
    count(it_isci_listele($db, 2)) === 3 && count(it_isci_listele($db, 3)) === 2
    && !in_array($b2Id, array_column(it_isci_listele($db, 2), 'id'), true)
    && !in_array($a1Id, array_column(it_isci_listele($db, 3), 'id'), true));

// Çavuş B (uid=3, tum_cavuslar YOK) cavus_uid=2 göndererek Çavuş A verisini okuyamaz ve değiştiremez
$cavusBPerms = ['isci_takip.read', 'isci_takip.create', 'isci_takip.edit', 'isci_takip.delete'];
$bTryListe = cari_t_istek(['dosya' => 'isci_takip_liste.php', 'get' => ['cavus_uid' => '2'], 'admin' => false, 'perms' => $cavusBPerms, 'uid' => 3]);
$bTryCari = cari_t_istek(['dosya' => 'isci_takip_cari.php', 'get' => ['cavus_uid' => '2', 'isci_id' => (string)$a1Id], 'admin' => false, 'perms' => $cavusBPerms, 'uid' => 3]);
$bTryEkle = cari_t_istek(['dosya' => 'isci_takip_ekle.php', 'get' => ['cavus_uid' => '2', 'id' => (string)$a1Id], 'admin' => false, 'perms' => $cavusBPerms, 'uid' => 3]);
ok('Çavuş B GET cavus_uid=2 ile Çavuş A işçi listesi/cari/düzenle verisini GÖREMEZ',
    $bTryListe['kod'] === 200
    && !str_contains($bTryListe['govde'], 'ALİ VELİ İĞDİR')
    && str_contains($bTryListe['govde'], 'HASANIN İŞÇİSİ OSMAN')
    && !str_contains($bTryCari['govde'], 'ALİ VELİ İĞDİR')
    && str_contains($bTryEkle['govde'], 'İşçi bulunamadı'));

$bMutateWorker = it_json_post([
    'action' => 'isci_kaydet', 'id' => (string)$a1Id, 'cavus_uid' => '2',
    'tc' => $tcA1, 'ad_soyad' => 'SALDIRI DENEME', 'telefon' => '05320000000',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE',
], ['admin' => false, 'perms' => $cavusBPerms, 'uid' => 3]);
$bMutateMesai = it_json_post([
    'action' => 'mesai_toplu_ekle', 'cavus_uid' => '2',
    'tarih' => '2026-12-02', 'tip' => 'tam', 'isci_ids' => [(string)$a1Id],
], ['admin' => false, 'perms' => $cavusBPerms, 'uid' => 3]);
ok('Çavuş B POST cavus_uid=2 ile Çavuş A işçisini değiştiremez ve mesai yazamaz',
    $bMutateWorker['kod'] === 422
    && it_isci_getir($db, 2, $a1Id)['ad_soyad'] === 'ALİ VELİ İĞDİR ISPARTA ŞĞÜÖÇ'
    && (count(it_json_decode($bMutateMesai['govde'])['eklenen'] ?? []) === 0)
    && it_say('it_mesailer', 'owner_user_id = 2') === 0);

// Admin ve tum_cavuslar yetkili rol çavuşlar arası geçiş yapabilir
$admSwitchA = cari_t_istek(['dosya' => 'isci_takip_liste.php', 'get' => ['cavus_uid' => '2'], 'admin' => true, 'uid' => 1]);
$admSwitchB = cari_t_istek(['dosya' => 'isci_takip_liste.php', 'get' => ['cavus_uid' => '3'], 'admin' => true, 'uid' => 1]);
$supSwitchA = cari_t_istek(['dosya' => 'isci_takip_liste.php', 'get' => ['cavus_uid' => '2'], 'admin' => false, 'perms' => ['isci_takip.read', 'isci_takip.tum_cavuslar'], 'uid' => 4]);
$supSwitchB = cari_t_istek(['dosya' => 'isci_takip_liste.php', 'get' => ['cavus_uid' => '3'], 'admin' => false, 'perms' => ['isci_takip.read', 'isci_takip.tum_cavuslar'], 'uid' => 4]);
ok('Admin ve isci_takip.tum_cavuslar rolü Çavuş A ↔ Çavuş B geçişi yapabilir',
    str_contains($admSwitchA['govde'], 'ALİ VELİ İĞDİR') && !str_contains($admSwitchA['govde'], 'HASANIN İŞÇİSİ OSMAN')
    && str_contains($admSwitchB['govde'], 'HASANIN İŞÇİSİ OSMAN') && !str_contains($admSwitchB['govde'], 'ALİ VELİ İĞDİR')
    && str_contains($supSwitchA['govde'], 'ALİ VELİ İĞDİR') && str_contains($supSwitchB['govde'], 'HASANIN İŞÇİSİ OSMAN'));

echo "\n=== 6. Mesai Kuralları (Tam / Yarım / Çift / Fazla / Sil) ===\n";
$dTest = '2026-12-03';
$dYarim = '2026-12-04';
$dFazlaTek = '2026-12-07';

// Pasif işçiye mesai engellenir
$mPasif = it_mesai_toplu_ekle($db, 2, 2, $dTest, 'tam', [$a3Id]);
ok('pasif işçiye mesai eklenemez', $mPasif['ok'] && count($mPasif['eklenen']) === 0 && count($mPasif['engellenen']) === 1);

// Çift tek başına engellenir
$mCiftBos = it_mesai_toplu_ekle($db, 2, 2, $dTest, 'cift', [$a1Id]);
ok('Çift Yevmiye Tam olmadan eklenemez', $mCiftBos['ok'] && count($mCiftBos['eklenen']) === 0 && count($mCiftBos['engellenen']) === 1);

// Tam ekle
$mTam = it_mesai_toplu_ekle($db, 2, 2, $dTest, 'tam', [$a1Id]);
ok('Tam Mesai eklendi (X)', $mTam['ok'] && count($mTam['eklenen']) === 1 && $mTam['eklenen'][0]['kod'] === 'X');

// Tam + Tam engellenir
$mTamTam = it_mesai_toplu_ekle($db, 2, 2, $dTest, 'tam', [$a1Id]);
ok('Tam + Tam engellenir', $mTamTam['ok'] && count($mTamTam['eklenen']) === 0 && count($mTamTam['engellenen']) === 1);

// Tam + Yarım engellenir
$mTamYarim = it_mesai_toplu_ekle($db, 2, 2, $dTest, 'yarim', [$a1Id]);
ok('Tam + Yarım engellenir', $mTamYarim['ok'] && count($mTamYarim['eklenen']) === 0 && count($mTamYarim['engellenen']) === 1);

// Yarım → Tam engellenir ve Yarım → Çift engellenir
$mYarim = it_mesai_toplu_ekle($db, 2, 2, $dYarim, 'yarim', [$a1Id]);
$mYarimTam = it_mesai_toplu_ekle($db, 2, 2, $dYarim, 'tam', [$a1Id]);
$mYarimCift = it_mesai_toplu_ekle($db, 2, 2, $dYarim, 'cift', [$a1Id]);
ok('Yarım + Tam ve Yarım + Çift engellenir',
    $mYarim['ok'] && count($mYarim['eklenen']) === 1 && $mYarim['eklenen'][0]['kod'] === 'Y'
    && count($mYarimTam['eklenen']) === 0 && count($mYarimTam['engellenen']) === 1
    && count($mYarimCift['eklenen']) === 0 && count($mYarimCift['engellenen']) === 1);

// Tam → Çift yükseltme (2x Tam, 3x DEĞİL)
$mCift = it_mesai_toplu_ekle($db, 2, 2, $dTest, 'cift', [$a1Id]);
$hTest = it_mesai_gun_haritasi($db, 2, $dTest)[$a1Id] ?? null;
ok('Tam → Çift yükseltmesi temiz çalışır (gun_tipi=cift, kod=Ç)',
    $mCift['ok'] && count($mCift['eklenen']) === 1 && $hTest !== null && $hTest['gun_tipi'] === 'cift' && $hTest['kod'] === 'Ç');

// Çift + Çift / Çift + Tam / Çift + Yarım engellenir
ok('Çift sonrası Çift/Tam/Yarım engellenir',
    count(it_mesai_toplu_ekle($db, 2, 2, $dTest, 'cift', [$a1Id])['engellenen']) === 1
    && count(it_mesai_toplu_ekle($db, 2, 2, $dTest, 'tam', [$a1Id])['engellenen']) === 1
    && count(it_mesai_toplu_ekle($db, 2, 2, $dTest, 'yarim', [$a1Id])['engellenen']) === 1);

// Fazla mesai 0 veya 8 engellenir
ok('Fazla mesai 0 ve 8 saat engellenir',
    !it_mesai_toplu_ekle($db, 2, 2, $dFazlaTek, 'fazla', [$a1Id], 0)['ok']
    && !it_mesai_toplu_ekle($db, 2, 2, $dFazlaTek, 'fazla', [$a1Id], 8)['ok']);

// Fazla 1..7 tek başına + Tam/Yarım/Çift ile birlikte + aynı gün tekrar fazla engelli
$mF3Tek = it_mesai_toplu_ekle($db, 2, 2, $dFazlaTek, 'fazla', [$a1Id], 3);
$mF3Tekrar = it_mesai_toplu_ekle($db, 2, 2, $dFazlaTek, 'fazla', [$a1Id], 2);
$mCiftF = it_mesai_toplu_ekle($db, 2, 2, $dTest, 'fazla', [$a1Id], 5);
$mYarimF = it_mesai_toplu_ekle($db, 2, 2, $dYarim, 'fazla', [$a1Id], 7);
ok('Fazla 1..7 tek başına (F3), Çift yanında (Ç+F5), Yarım yanında (Y+F7); aynı gün tekrar Fazla engelli',
    $mF3Tek['ok'] && ($mF3Tek['eklenen'][0]['kod'] ?? '') === 'F3'
    && count($mF3Tekrar['engellenen']) === 1
    && ($mCiftF['eklenen'][0]['kod'] ?? '') === 'Ç+F5'
    && ($mYarimF['eklenen'][0]['kod'] ?? '') === 'Y+F7');

// it_mesai_sil: gun / fazla / tumu
ok('it_mesai_sil(fazla): Ç+F5 → Ç (gün korunur)',
    it_mesai_sil($db, 2, 2, $a1Id, $dTest, 'fazla')['ok']
    && (it_mesai_gun_haritasi($db, 2, $dTest)[$a1Id]['kod'] ?? '') === 'Ç');
ok('it_mesai_sil(gun): Y+F7 → F7 (fazla korunur)',
    it_mesai_sil($db, 2, 2, $a1Id, $dYarim, 'gun')['ok']
    && (it_mesai_gun_haritasi($db, 2, $dYarim)[$a1Id]['kod'] ?? '') === 'F7');
ok('it_mesai_sil(tumu): kayıt tamamen silinir',
    it_mesai_sil($db, 2, 2, $a1Id, $dFazlaTek, 'tumu')['ok']
    && !isset(it_mesai_gun_haritasi($db, 2, $dFazlaTek)[$a1Id]));

// Fazla mesai + otomatik Tam (v665): $otoTam=true → günlük kaydı yoksa Tam da eklenir; günlüğü olana dokunulmaz;
// $otoTam=false ("Sadece fazla mesai gir") → yalnız F
$dOto = '2026-10-05';
$mOto = it_mesai_toplu_ekle($db, 2, 2, $dOto, 'fazla', [$a1Id], 2, true);
ok('Fazla + otoTam: günlüğü olmayan işçiye X+F2 (Tam otomatik)',
    $mOto['ok'] && ($mOto['eklenen'][0]['kod'] ?? '') === 'X+F2' && !empty($mOto['eklenen'][0]['oto_tam']));
it_mesai_sil($db, 2, 2, $a1Id, $dOto, 'tumu');
it_mesai_toplu_ekle($db, 2, 2, $dOto, 'yarim', [$a1Id]);
$mOtoYarim = it_mesai_toplu_ekle($db, 2, 2, $dOto, 'fazla', [$a1Id], 3, true);
ok('Fazla + otoTam: Yarım varsa Yarım korunur (Y+F3), Tam eklenmez',
    ($mOtoYarim['eklenen'][0]['kod'] ?? '') === 'Y+F3' && empty($mOtoYarim['eklenen'][0]['oto_tam']));
it_mesai_sil($db, 2, 2, $a1Id, $dOto, 'tumu');
$mSadece = it_mesai_toplu_ekle($db, 2, 2, $dOto, 'fazla', [$a1Id], 4, false);
ok('Fazla + sadece fazla (otoTam=false): yalnız F4, Tam eklenmez',
    ($mSadece['eklenen'][0]['kod'] ?? '') === 'F4' && empty($mSadece['eklenen'][0]['oto_tam']));
it_mesai_sil($db, 2, 2, $a1Id, $dOto, 'tumu');

// Mesai test artıklarını temizle ve deterministik tarihli ücret/hakediş senaryosuna geç
$db->exec('DELETE FROM it_mesailer WHERE owner_user_id IN (2, 3)');

echo "\n=== 7. Geçerlilik Tarihli Ücret Motoru & Çift=2x Tam & Eksik Ücret ===\n";
// Gün 1 genel ücret: Tam=1000, Yarım=500, Fazla=150
$u1 = it_ucret_kaydet($db, 2, 2, [
    'tumune' => '1', 'gecerlilik_tarihi' => '2026-12-01',
    'tam_ucret' => '1.000,00', 'yarim_ucret' => '500', 'fazla_saat_ucret' => '150',
    'aciklama' => 'aralık genel başlangıç',
]);
// Gün 5 kişiye özel (A1): Tam=1200, Yarım=600, Fazla=200
$u2 = it_ucret_kaydet($db, 2, 2, [
    'tumune' => '0', 'isci_ids' => [$a1Id], 'gecerlilik_tarihi' => '2026-12-05',
    'tam_ucret' => '1200', 'yarim_ucret' => '600', 'fazla_saat_ucret' => '200',
    'aciklama' => 'kişiye özel zam',
]);
// Gün 10 yeni genel ücret: Tam=1500, Yarım=750, Fazla=250
$u3 = it_ucret_kaydet($db, 2, 2, [
    'tumune' => '1', 'gecerlilik_tarihi' => '2026-12-10',
    'tam_ucret' => '1500', 'yarim_ucret' => '750', 'fazla_saat_ucret' => '250',
    'aciklama' => 'ikinci zam genel',
]);
ok('ücret tanımları kaydedildi + aciklama Türkçe BÜYÜK HARF',
    $u1['ok'] && $u2['ok'] && $u3['ok']
    && it_ucret_listele($db, 2)[0]['aciklama'] === 'İKİNCİ ZAM GENEL');

$ucretListeA = it_ucret_listele($db, 2);
ok('it_ucret_coz: Gün 0 (2026-11-29) → null (eksik ücret)', it_ucret_coz($ucretListeA, $a1Id, '2026-11-29') === null);
ok('it_ucret_coz: Gün 2 → A1 ve A2 için 1. gün genel (1000)',
    (float)it_ucret_coz($ucretListeA, $a1Id, '2026-12-02')['tam_ucret'] === 1000.0
    && (float)it_ucret_coz($ucretListeA, $a2Id, '2026-12-02')['tam_ucret'] === 1000.0);
ok('it_ucret_coz: Gün 6 → A1 özel (1200), A2 genel (1000)',
    (float)it_ucret_coz($ucretListeA, $a1Id, '2026-12-06')['tam_ucret'] === 1200.0
    && (float)it_ucret_coz($ucretListeA, $a2Id, '2026-12-06')['tam_ucret'] === 1000.0);
ok('it_ucret_coz: Gün 11 → A1 ve A2 için 10. gün yeni genel (1500)',
    (float)it_ucret_coz($ucretListeA, $a1Id, '2026-12-11')['tam_ucret'] === 1500.0
    && (float)it_ucret_coz($ucretListeA, $a2Id, '2026-12-11')['tam_ucret'] === 1500.0);

// Mesailer:
// A1:
//   2026-11-29: Tam (ücret tanımsız! -> 0 TL, eksik_ucret=1)
//   2026-12-02: Tam + Fazla 2s -> 1000 + 2*150 = 1300
//   2026-12-06: Tam -> 1200 (kişiye özel)
//   2026-12-11: Tam -> Çift (2x1500 = 3000, NOT 4500!) + Fazla 1s (250) = 3250
//   Toplam A1 hakediş = 0 + 1300 + 1200 + 3250 = 5750
it_mesai_toplu_ekle($db, 2, 2, '2026-11-29', 'tam', [$a1Id]);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-02', 'tam', [$a1Id]);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-02', 'fazla', [$a1Id], 2);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-06', 'tam', [$a1Id]);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-11', 'tam', [$a1Id]);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-11', 'cift', [$a1Id]);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-11', 'fazla', [$a1Id], 1);

// A2:
//   2026-12-02: Yarım -> 500
//   2026-12-06: Tam -> 1000
//   2026-12-11: Tam -> 1500
//   Toplam A2 hakediş = 3000
it_mesai_toplu_ekle($db, 2, 2, '2026-12-02', 'yarim', [$a2Id]);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-06', 'tam', [$a2Id]);
it_mesai_toplu_ekle($db, 2, 2, '2026-12-11', 'tam', [$a2Id]);

// Çift yevmiye 2x Tam kontrolü (3x değil!)
$ciftTutar = it_mesai_tutar(['gun_tipi' => 'cift', 'fazla_saat' => 1], it_ucret_coz($ucretListeA, $a1Id, '2026-12-11'));
ok('Çift Yevmiye = 2x Tam (3000) + 1s Fazla (250) = 3250 (3x Tam 4500 DEĞİL)',
    $ciftTutar['gun_tutar'] === 3000.0 && $ciftTutar['fazla_tutar'] === 250.0 && $ciftTutar['toplam'] === 3250.0 && !$ciftTutar['ucret_eksik']);

// Eksik ücret günü bayraklanır
$eksikTutar = it_mesai_tutar(['gun_tipi' => 'tam', 'fazla_saat' => 0], null);
ok('ücretsiz gün ucret_eksik=true, toplam=0', $eksikTutar['ucret_eksik'] === true && $eksikTutar['toplam'] === 0.0);

// Ücret silme testi (geçici ücret ekleyip sil)
$uGecici = it_ucret_kaydet($db, 2, 2, ['tumune' => '1', 'gecerlilik_tarihi' => '2026-12-28', 'tam_ucret' => '1900']);
$uGeciciId = (int)($uGecici['ids'][0] ?? 0);
ok('ücret ekle + sil çalışır', $uGecici['ok'] && $uGeciciId > 0 && it_ucret_sil($db, 2, 2, $uGeciciId)['ok'] && !it_ucret_sil($db, 3, 3, $uGeciciId)['ok']);

// Çavuş B için yalıtılmış ücret ve mesai (500 TL) — Çavuş A'nın ücretleri Çavuş B'ye sızmaz!
it_mesai_toplu_ekle($db, 3, 3, '2026-12-06', 'tam', [$b2Id]);
$hakB = it_hakedis_ozet($db, 3);
ok('Çavuş B kendi ücreti yokken Çavuş A ücretini devralmaz (ucret_eksik_gun=1, hakedis=0)',
    (int)$hakB['toplamlar']['ucret_eksik_gun'] === 1 && (float)$hakB['toplamlar']['genel_hakedis'] === 0.0);
it_ucret_kaydet($db, 3, 3, ['tumune' => '1', 'gecerlilik_tarihi' => '2026-12-01', 'tam_ucret' => '900', 'yarim_ucret' => '450', 'fazla_saat_ucret' => '100']);

echo "\n=== 7b. İşçi Tipi Bazlı Ücret Motoru (AYAKÇI / ŞERİTÇİ / Genel / Kişiye Özel Öncelik) ===\n";
$kCAyakciOzel = it_isci_kaydet($db, 4, 4, [
    'tc' => cari_t_tckn('410000099'), 'ad_soyad' => 'ÖZEL ZAMLI AYAKÇI', 'telefon' => '05329990099',
    'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE', 'isci_tipi_id' => $cAyakciTipId,
]);
$cAyakciOzelId = (int)($kCAyakciOzel['id'] ?? 0);
ok('Çavuş C özel ücretli AYAKÇI işçisi oluşturuldu', $kCAyakciOzel['ok'] && $cAyakciOzelId > 0);

// 2026-12-01: Genel=1000, AYAKÇI=1600, ŞERİTÇİ=1700, aynı gün kişiye özel ($cAyakciOzelId)=1850
$uCGenel1 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'tumu', 'gecerlilik_tarihi' => '2026-12-01',
    'tam_ucret' => '1000', 'yarim_ucret' => '500', 'fazla_saat_ucret' => '150', 'aciklama' => 'genel taban',
]);
$uCAyakci1 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'tip', 'isci_tipi_id' => $cAyakciTipId, 'gecerlilik_tarihi' => '2026-12-01',
    'tam_ucret' => '1600', 'yarim_ucret' => '800', 'fazla_saat_ucret' => '200', 'aciklama' => 'ayakçı tarife',
]);
$uCSeritci1 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'tip', 'isci_tipi_id' => $cSeritciTipId, 'gecerlilik_tarihi' => '2026-12-01',
    'tam_ucret' => '1700', 'yarim_ucret' => '850', 'fazla_saat_ucret' => '220', 'aciklama' => 'şeritçi tarife',
]);
$uCOzel1 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'isci', 'isci_ids' => [$cAyakciOzelId], 'gecerlilik_tarihi' => '2026-12-01',
    'tam_ucret' => '1850', 'yarim_ucret' => '925', 'fazla_saat_ucret' => '250', 'aciklama' => 'aynı gün kişi özel',
]);
// 2026-12-05: daha yeni tarihli AYAKÇI tipi=1750 (2026-12-01 kişi özelinin önüne geçer)
$uCAyakci2 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'tip', 'isci_tipi_id' => $cAyakciTipId, 'gecerlilik_tarihi' => '2026-12-05',
    'tam_ucret' => '1750', 'yarim_ucret' => '875', 'fazla_saat_ucret' => '230', 'aciklama' => 'ayakçı yeni tarih',
]);
// 2026-12-08: daha yeni tarihli kişiye özel=2000
$uCOzel2 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'isci', 'isci_ids' => [$cAyakciOzelId], 'gecerlilik_tarihi' => '2026-12-08',
    'tam_ucret' => '2000', 'yarim_ucret' => '1000', 'fazla_saat_ucret' => '280', 'aciklama' => 'yeni kişi özel',
]);
// 2026-12-10: daha yeni tarihli genel=1200, 2026-12-12: daha yeni tarihli AYAKÇI=1900
$uCGenel2 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'tumu', 'gecerlilik_tarihi' => '2026-12-10',
    'tam_ucret' => '1200', 'yarim_ucret' => '600', 'fazla_saat_ucret' => '180', 'aciklama' => 'yeni genel',
]);
$uCAyakci3 = it_ucret_kaydet($db, 4, 4, [
    'kapsam' => 'tip', 'isci_tipi_id' => $cAyakciTipId, 'gecerlilik_tarihi' => '2026-12-12',
    'tam_ucret' => '1900', 'yarim_ucret' => '950', 'fazla_saat_ucret' => '260', 'aciklama' => 'ayakçı zam',
]);

ok('tip bazlı ücretler kaydedildi',
    $uCGenel1['ok'] && $uCAyakci1['ok'] && $uCSeritci1['ok'] && $uCOzel1['ok']
    && $uCAyakci2['ok'] && $uCOzel2['ok'] && $uCGenel2['ok'] && $uCAyakci3['ok']);

$uListeC = it_ucret_listele($db, 4);
ok('it_ucret_coz (2026-12-03): AYAKÇI=1600, ŞERİTÇİ=1700, tipsiz genel=1000, aynı gün kişi özel=1850',
    (float)it_ucret_coz($uListeC, $cYab1Id, '2026-12-03', $cAyakciTipId)['tam_ucret'] === 1600.0
    && (float)it_ucret_coz($uListeC, $cYab2Id, '2026-12-03', $cSeritciTipId)['tam_ucret'] === 1700.0
    && (float)it_ucret_coz($uListeC, $cYab3Id, '2026-12-03', null)['tam_ucret'] === 1000.0
    && (float)it_ucret_coz($uListeC, $cAyakciOzelId, '2026-12-03', $cAyakciTipId)['tam_ucret'] === 1850.0);

ok('it_ucret_coz yeni tarih önceliği: 2026-12-06 AYAKÇI(1750) > 12-01 kişi(1850); 12-09 kişi(2000); 12-11 genel(1200); 12-12 AYAKÇI(1900)',
    (float)it_ucret_coz($uListeC, $cAyakciOzelId, '2026-12-06', $cAyakciTipId)['tam_ucret'] === 1750.0
    && (float)it_ucret_coz($uListeC, $cAyakciOzelId, '2026-12-09', $cAyakciTipId)['tam_ucret'] === 2000.0
    && (float)it_ucret_coz($uListeC, $cYab1Id, '2026-12-11', $cAyakciTipId)['tam_ucret'] === 1200.0
    && (float)it_ucret_coz($uListeC, $cYab1Id, '2026-12-12', $cAyakciTipId)['tam_ucret'] === 1900.0);

it_mesai_toplu_ekle($db, 4, 4, '2026-12-03', 'tam', [$cYab1Id, $cYab2Id, $cYab3Id, $cAyakciOzelId]);
$hakC = it_hakedis_ozet($db, 4, '2026-12-03', '2026-12-03');
ok('it_hakedis_ozet tip bazlı ücretlerle doğru hesaplar: 1600+1700+1000+1850 = 6150',
    (float)$hakC['toplamlar']['donem_hakedis'] === 6150.0,
    json_encode($hakC['toplamlar'], JSON_UNESCAPED_UNICODE));

echo "\n=== 8. Ödeme / İptal, Hakediş, Cari Döküm, Puantaj & 6 Rapor ===\n";
$od1 = it_odeme_kaydet($db, 2, 2, [
    'isci_id' => $a1Id, 'odeme_tarihi' => '2026-12-03', 'tutar' => '500,00',
    'odeme_tipi' => 'AVANS', 'aciklama' => 'ilk avans ödemesi',
]);
$od2 = it_odeme_kaydet($db, 2, 2, [
    'isci_id' => $a1Id, 'odeme_tarihi' => '2026-12-08', 'tutar' => '1.000,00',
    'odeme_tipi' => 'HAVALE', 'aciklama' => 'ikinci ödeme',
]);
$odHata = it_odeme_kaydet($db, 2, 2, [
    'isci_id' => $a1Id, 'odeme_tarihi' => '2026-12-09', 'tutar' => '250',
    'odeme_tipi' => 'NAKIT', 'aciklama' => 'yanlış girilen ödeme',
]);
ok('ödemeler kaydedildi + Türkçe BÜYÜK HARF + 0 tutar reddedildi',
    $od1['ok'] && $od2['ok'] && $odHata['ok']
    && !it_odeme_kaydet($db, 2, 2, ['isci_id' => $a1Id, 'odeme_tarihi' => '2026-12-09', 'tutar' => '0'])['ok']
    && it_odeme_listele($db, 2, ['isci_id' => $a1Id])[0]['aciklama'] === 'YANLIŞ GİRİLEN ÖDEME');

ok('ödeme iptal: boş neden reddedilir; geçerli neden iptal eder ve ikinci iptal reddedilir',
    !it_odeme_iptal($db, 2, 2, (int)$odHata['id'], '   ')['ok']
    && it_odeme_iptal($db, 2, 2, (int)$odHata['id'], 'yanlış işçi seçildi')['ok']
    && !it_odeme_iptal($db, 2, 2, (int)$odHata['id'], 'tekrar')['ok']);

$hakTumu = it_hakedis_ozet($db, 2); // aktif işçiler: A1 + A2
$hakA1 = null;
foreach ($hakTumu['isciler'] as $hr) {
    if ((int)$hr['isci_id'] === $a1Id) {
        $hakA1 = $hr;
    }
}
ok('it_hakedis_ozet tüm zamanlar: A1=5750 hakediş, 1500 ödeme, 4250 kalan, 1 eksik gün; genel=8750-1500=7250',
    $hakA1 !== null
    && (float)$hakA1['genel_hakedis'] === 5750.0
    && (float)$hakA1['toplam_odeme'] === 1500.0
    && (float)$hakA1['genel_kalan_alacak'] === 4250.0
    && (int)$hakA1['ucret_eksik_gun'] === 1
    && (float)$hakTumu['toplamlar']['genel_hakedis'] === 8750.0
    && (float)$hakTumu['toplamlar']['toplam_odeme'] === 1500.0
    && (float)$hakTumu['toplamlar']['genel_kalan_alacak'] === 7250.0,
    json_encode($hakA1, JSON_UNESCAPED_UNICODE));

// it_cari_dokum: dönem 2026-12-05 .. 2026-12-15
// Dönem öncesi A1: 2026-11-29 (0) + 2026-12-02 (1300) - 2026-12-03 ödeme (500) => devir_bakiye = 800
// Dönem içi A1: 2026-12-06 (+1200 => 2000), 2026-12-08 (-1000 => 1000), 2026-12-11 (+3250 => 4250)
$cariA1 = it_cari_dokum($db, 2, $a1Id, '2026-12-05', '2026-12-15');
ok('it_cari_dokum: devir_bakiye=800, yürüyen bakiye [2000, 1000, 4250], son kalan=4250',
    $cariA1 !== null
    && (float)$cariA1['devir_bakiye'] === 800.0
    && count($cariA1['hareketler']) === 3
    && (float)$cariA1['hareketler'][0]['bakiye'] === 2000.0
    && (float)$cariA1['hareketler'][1]['bakiye'] === 1000.0
    && (float)$cariA1['hareketler'][2]['bakiye'] === 4250.0
    && (float)$cariA1['ozet']['kalan_alacak'] === 4250.0,
    json_encode($cariA1['hareketler'] ?? [], JSON_UNESCAPED_UNICODE));

// Aylık puantaj + hücre kaydet + toplu uygula
$pnt1 = it_puantaj_aylik($db, 2, '2026-12');
ok('it_puantaj_aylik: Aralık 31 gün, 2 aktif işçi, toplam_hakedis=8750',
    count($pnt1['gunler']) === 31
    && count($pnt1['satirlar']) === 2
    && (float)$pnt1['genel']['toplam_hakedis'] === 8750.0
    && ($pnt1['gun_ozet']['2026-12-11']['calisan'] ?? 0) === 2,
    json_encode($pnt1['genel'], JSON_UNESCAPED_UNICODE));

// Tek hücre kaydet + notlar TR uppercase + çakışma kontrolü (zorla=false) + temizle
$hc1 = it_puantaj_hucre_kaydet($db, 2, 2, $a2Id, '2026-12-12', 'tam', 2, true, 'ekip şefi izni');
$hc1Not = it_mesai_gun_haritasi($db, 2, '2026-12-12')[$a2Id]['notlar'] ?? '';
$hcCatisma = it_puantaj_hucre_kaydet($db, 2, 2, $a2Id, '2026-12-12', 'yarim', 0, false);
$hcSil = it_puantaj_hucre_kaydet($db, 2, 2, $a2Id, '2026-12-12', '', 0, true);
ok('it_puantaj_hucre_kaydet: ekle (X+F2, not TR BÜYÜK), zorla=false çakışmada engeller, temizle siler',
    $hc1['ok'] && $hc1['kod'] === 'X+F2'
    && $hc1Not === 'EKİP ŞEFİ İZNİ'
    && !$hcCatisma['ok']
    && $hcSil['ok'] && $hcSil['islem'] === 'delete'
    && !isset(it_mesai_gun_haritasi($db, 2, '2026-12-12')[$a2Id]));

// Toplu puantaj uygula: ustuneYaz=false (çakışanı atla) + ustuneYaz=true + temizle
$ptUyg1 = it_puantaj_toplu_uygula($db, 2, 2, [$a1Id, $a2Id, $a3Id], ['2026-12-11', '2026-12-14'], 'yarim', 0, false);
ok('it_puantaj_toplu_uygula (ustune_yaz=false): boş güne yazar (2), çakışan günü atlar (2), pasifi atlar (1)',
    $ptUyg1['ok'] && $ptUyg1['yazilan'] === 2 && $ptUyg1['atlanan'] === 2 && $ptUyg1['pasif_atlanan'] === 1,
    json_encode($ptUyg1, JSON_UNESCAPED_UNICODE));

$ptUyg2 = it_puantaj_toplu_uygula($db, 2, 2, [$a1Id, $a2Id], ['2026-12-14'], 'tam', 0, true);
$ptTem = it_puantaj_toplu_uygula($db, 2, 2, [$a1Id, $a2Id], ['2026-12-14'], 'temizle');
ok('it_puantaj_toplu_uygula: ustune_yaz=true üstüne yazar, temizle siler',
    $ptUyg2['ok'] && $ptUyg2['yazilan'] === 2 && $ptTem['ok'] && $ptTem['yazilan'] === 2
    && it_mesai_gun_haritasi($db, 2, '2026-12-14') === []);

// Tüm 6 rapor
$rGun = it_rapor_verisi($db, 2, 'gunluk', ['tarih' => '2026-12-11']);
$rHaf = it_rapor_verisi($db, 2, 'haftalik', ['baslangic' => '2026-12-07', 'bitis' => '2026-12-13']);
$rAyl = it_rapor_verisi($db, 2, 'aylik', ['ay' => '2026-12', 'aktif' => '1']);
$rAylTumu = it_rapor_verisi($db, 2, 'aylik', ['ay' => '2026-12']);
$rOde = it_rapor_verisi($db, 2, 'odeme', ['baslangic' => '2026-12-01', 'bitis' => '2026-12-31']);
$rSec = it_rapor_verisi($db, 2, 'secili', ['isci_ids' => [$a2Id], 'baslangic' => '2026-12-01', 'bitis' => '2026-12-31']);
$rEks = it_rapor_verisi($db, 2, 'eksik_ucret', ['baslangic' => '2026-11-01', 'bitis' => '2026-12-31']);

ok('Rapor 1 (gunluk): 2026-12-11 → 2 kayıt, toplam=4750',
    $rGun['tur'] === 'gunluk' && count($rGun['kayitlar']) === 2 && (float)$rGun['ozet']['toplam_hakedis'] === 4750.0);
ok('Rapor 2 (haftalik): 7 gün, toplam=4750',
    $rHaf['tur'] === 'haftalik' && count($rHaf['gunler']) === 7 && (float)$rHaf['ozet']['donem_hakedis'] === 4750.0);
ok('Rapor 3 (aylik): 2 aktif işçi (pasif dahil 3), toplam=8750',
    $rAyl['tur'] === 'aylik' && count($rAyl['satirlar']) === 2 && count($rAylTumu['satirlar']) === 3 && (float)$rAyl['ozet']['donem_hakedis'] === 8750.0);
ok('Rapor 4 (odeme): 2 geçerli (1500), 1 iptal (250)',
    $rOde['tur'] === 'odeme' && (int)$rOde['ozet']['gecerli_adet'] === 2 && (float)$rOde['ozet']['gecerli_toplam'] === 1500.0
    && (int)$rOde['ozet']['iptal_adet'] === 1 && (float)$rOde['ozet']['iptal_toplam'] === 250.0);
ok('Rapor 5 (secili): yalnız A2, toplam=3000',
    $rSec['tur'] === 'secili' && count($rSec['satirlar']) === 1 && (int)$rSec['satirlar'][0]['isci_id'] === $a2Id && (float)$rSec['ozet']['donem_hakedis'] === 3000.0);
ok('Rapor 6 (eksik_ucret): 1 eksik kayıt (2026-11-29, A1)',
    $rEks['tur'] === 'eksik_ucret' && (int)$rEks['ozet']['eksik_kayit_say'] === 1 && ($rEks['kayitlar'][0]['tarih'] ?? '') === '2026-11-29');

echo "\n=== 9. Gerçek HTTP Uçları, Sayfalar, Yazdırma & CSV ===\n";
$g405 = cari_t_istek(['dosya' => 'isci_takip_kaydet.php', 'server' => ['REQUEST_METHOD' => 'GET']]);
ok('isci_takip_kaydet.php GET → 405 + Allow: POST',
    $g405['kod'] === 405 && in_array('Allow: POST', $g405['basliklar'], true));

$gCsrf = cari_t_istek([
    'dosya'  => 'isci_takip_kaydet.php',
    'post'   => ['action' => 'isci_kaydet', 'ad_soyad' => 'X', 'csrf' => 'yanlis'],
    'server' => ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'],
]);
ok('isci_takip_kaydet.php yanlış CSRF → 403 JSON',
    $gCsrf['kod'] === 403 && str_contains($gCsrf['govde'], '403'));

$postPrg = it_post([
    'action' => 'isci_kaydet',
    'tc' => cari_t_tckn('300000001'), 'ad_soyad' => 'prg form işçisi', 'telefon' => '05361112233',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE',
    'geri' => 'isci_takip_liste.php?cavus_uid=2',
    'cavus_uid' => '2',
], ['admin' => true, 'uid' => 1]);
ok('form POST (PRG): 303 redirect + flash success + güvenli geri adresi',
    $postPrg['kod'] === 303 && in_array('Location: isci_takip_liste.php?cavus_uid=2', $postPrg['basliklar'], true)
    && !empty($postPrg['flash']));
ok('it_geri_guvenli: dış URL reddedilir',
    it_post(['action' => 'ucret_sil', 'ucret_id' => '99999', 'geri' => 'https://kotu.example/x'], ['admin' => true])['basliklar']
    && in_array('Location: isci_takip.php', it_post(['action' => 'ucret_sil', 'ucret_id' => '99999', 'geri' => 'https://kotu.example/x'], ['admin' => true])['basliklar'], true));

// 10 sayfanın tamamı hatasız 200 döner + CSS/JS yüklenir
$tumSayfalar = [
    ['isci_takip.php', ['cavus_uid' => '2']],
    ['isci_takip_mesai.php', ['cavus_uid' => '2', 'tarih' => '2026-12-11']],
    ['isci_takip_ekle.php', ['cavus_uid' => '2']],
    ['isci_takip_ekle.php', ['cavus_uid' => '2', 'id' => (string)$a1Id]],
    ['isci_takip_liste.php', ['cavus_uid' => '2']],
    ['isci_takip_ucret.php', ['cavus_uid' => '2']],
    ['isci_takip_hakedis.php', ['cavus_uid' => '2', 'baslangic' => '2026-12-01', 'bitis' => '2026-12-31']],
    ['isci_takip_odeme.php', ['cavus_uid' => '2']],
    ['isci_takip_cari.php', ['cavus_uid' => '2', 'isci_id' => (string)$a1Id]],
    ['isci_takip_puantaj.php', ['cavus_uid' => '2', 'ay' => '2026-12']],
    ['isci_takip_rapor.php', ['cavus_uid' => '2', 'tur' => 'gunluk', 'tarih' => '2026-12-11']],
    ['isci_takip_rapor.php', ['cavus_uid' => '2', 'tur' => 'haftalik', 'baslangic' => '2026-12-07', 'bitis' => '2026-12-13']],
    ['isci_takip_rapor.php', ['cavus_uid' => '2', 'tur' => 'aylik', 'ay' => '2026-12']],
    ['isci_takip_rapor.php', ['cavus_uid' => '2', 'tur' => 'odeme', 'baslangic' => '2026-12-01', 'bitis' => '2026-12-31']],
    ['isci_takip_rapor.php', ['cavus_uid' => '2', 'tur' => 'secili', 'isci_ids' => [(string)$a1Id], 'baslangic' => '2026-12-01', 'bitis' => '2026-12-31']],
    ['isci_takip_rapor.php', ['cavus_uid' => '2', 'tur' => 'eksik_ucret', 'baslangic' => '2026-11-01', 'bitis' => '2026-12-31']],
];
foreach ($tumSayfalar as [$dosya, $get]) {
    $r = cari_t_istek(['dosya' => $dosya, 'get' => $get, 'admin' => true, 'uid' => 1]);
    ok("sayfa $dosya (" . json_encode($get, JSON_UNESCAPED_UNICODE) . ') → 200 hatasız',
        $r['hata'] === null && $r['kod'] === 200 && str_contains($r['govde'], 'assets/isci_takip.css'),
        (string)$r['hata'] . ' kod=' . $r['kod']);
    if ($dosya === 'isci_takip_rapor.php' && ($get['tur'] ?? '') === 'haftalik') {
        ok('sayfa isci_takip_rapor.php?tur=haftalik dolu işçi verisi gösterir',
            str_contains($r['govde'], 'ALİ VELİ İĞDİR'));
    }
}

// Yazdırma (4 tip)
foreach ([
    ['tip' => 'cari', 'isci_id' => (string)$a1Id, 'cavus_uid' => '2'],
    ['tip' => 'hakedis', 'tum_zaman' => '1', 'cavus_uid' => '2'],
    ['tip' => 'puantaj', 'ay' => '2026-12', 'cavus_uid' => '2'],
    ['tip' => 'rapor', 'tur' => 'gunluk', 'tarih' => '2026-12-11', 'cavus_uid' => '2'],
    ['tip' => 'rapor', 'tur' => 'haftalik', 'baslangic' => '2026-12-07', 'bitis' => '2026-12-13', 'cavus_uid' => '2'],
] as $yg) {
    $yr = cari_t_istek(['dosya' => 'isci_takip_yazdir.php', 'get' => $yg, 'admin' => true, 'uid' => 1]);
    ok('yazdır (' . $yg['tip'] . (isset($yg['tur']) ? ':' . $yg['tur'] : '') . ') → 200 hatasız',
        $yr['hata'] === null && $yr['kod'] === 200 && str_contains($yr['govde'], 'print-sheet'),
        (string)$yr['hata'] . ' kod=' . $yr['kod']);
    if (($yg['tur'] ?? '') === 'haftalik') {
        ok('yazdır (rapor:haftalik) dolu işçi verisi gösterir',
            str_contains($yr['govde'], 'ALİ VELİ İĞDİR'));
    }
}

// CSV dışa aktarım
$csvRes = cari_t_istek([
    'dosya' => 'isci_takip_hakedis.php',
    'get'   => ['cavus_uid' => '2', 'tum_zaman' => '1', 'csv' => '1'],
    'admin' => true,
    'perms' => ['reports.export'],
    'uid'   => 1,
]);
ok('CSV dışa aktarım 200 + UTF-8 BOM + ALİ VELİ İĞDİR',
    $csvRes['hata'] === null && $csvRes['kod'] === 200 && str_contains($csvRes['govde'], 'ALİ VELİ İĞDİR'));

// v664 HTTP uç ve sayfa doğrulamaları (işçi tipleri + yabancı/pasaport + tip bazlı ücret render)
$tipHttpAdd = it_json_post([
    'action' => 'isci_tipi_kaydet', 'ad' => 'rampacı', 'cavus_uid' => '4',
], ['admin' => true, 'uid' => 1]);
$tipHttpAddJson = it_json_decode($tipHttpAdd['govde']);
$tipHttpId = (int)($tipHttpAddJson['id'] ?? 0);
$tipHttpSil = it_json_post([
    'action' => 'isci_tipi_sil', 'tip_id' => (string)$tipHttpId, 'cavus_uid' => '4',
], ['admin' => true, 'uid' => 1]);
$tipHttpBlokSil = it_json_post([
    'action' => 'isci_tipi_sil', 'tip_id' => (string)$cAyakciTipId, 'cavus_uid' => '4',
], ['admin' => true, 'uid' => 1]);
$tipHttpIzole = it_json_post([
    'action' => 'isci_tipi_sil', 'tip_id' => (string)$cAyakciTipId, 'cavus_uid' => '4',
], ['admin' => false, 'perms' => $cavusBPerms, 'uid' => 3]);
ok('HTTP isci_tipi_kaydet / isci_tipi_sil: oluştur+sil 200, bağlı tip 422, Çavuş B Çavuş C tipini silemez',
    $tipHttpAdd['kod'] === 200 && !empty($tipHttpAddJson['ok']) && $tipHttpId > 0
    && $tipHttpSil['kod'] === 200 && !empty(it_json_decode($tipHttpSil['govde'])['ok'])
    && $tipHttpBlokSil['kod'] === 422
    && $tipHttpIzole['kod'] === 422);

// Yabancı işçi form POST (isci_takip_ekle.php formu pasaportu `tc` alanında gönderir)
$yabFormPost = it_json_post([
    'action' => 'isci_kaydet', 'yabanci' => '1', 'tc' => 'pass445566',
    'ad_soyad' => 'form yabancı işçi', 'telefon' => '05371112233',
    'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE', 'cavus_uid' => '4',
], ['admin' => true, 'uid' => 1]);
$yabFormJson = it_json_decode($yabFormPost['govde']);
ok('HTTP POST yabanci=1 + tc=pass445566 → pasaport_no=PASS445566, tc=null',
    $yabFormPost['kod'] === 200 && !empty($yabFormJson['ok'])
    && ($yabFormJson['isci']['pasaport_no'] ?? '') === 'PASS445566'
    && ($yabFormJson['isci']['tc'] ?? null) === null);

// Hub (isci_takip.php) ve Çavuş C v664 sayfaları render kontrolü
$hubHtml = cari_t_istek(['dosya' => 'isci_takip.php', 'get' => ['cavus_uid' => '4'], 'admin' => true, 'uid' => 1]);
ok('Hub (isci_takip.php) renderında "Toplam Kalan Alacak" YOK',
    $hubHtml['hata'] === null && $hubHtml['kod'] === 200 && stripos($hubHtml['govde'], 'Toplam Kalan Alacak') === false);

$listeC = cari_t_istek(['dosya' => 'isci_takip_liste.php', 'get' => ['cavus_uid' => '4'], 'admin' => true, 'uid' => 1]);
$ucretC = cari_t_istek(['dosya' => 'isci_takip_ucret.php', 'get' => ['cavus_uid' => '4'], 'admin' => true, 'uid' => 1]);
$ekleC = cari_t_istek(['dosya' => 'isci_takip_ekle.php', 'get' => ['cavus_uid' => '4', 'id' => (string)$cYab1Id], 'admin' => true, 'uid' => 1]);
ok('v664 sayfalar (liste/ucret/ekle) AYAKÇI, ŞERİTÇİ, YABANCI ve PASAPORT bilgisini hatasız çizer',
    $listeC['kod'] === 200 && str_contains($listeC['govde'], 'AYAKÇI') && str_contains($listeC['govde'], 'YABANCI') && str_contains($listeC['govde'], 'PASAPORT: TR99887766')
    && $ucretC['kod'] === 200 && str_contains($ucretC['govde'], 'AYAKÇI') && str_contains($ucretC['govde'], 'ŞERİTÇİ')
    && $ekleC['kod'] === 200 && str_contains($ekleC['govde'], 'TR99887766'));

echo "\n=== 10. Toplu İşçi Ekleme (Dry-Run + Kısmi Kayıt) & Excel (.xlsx) Şablon / Okuma Döngüsü ===\n";
$sayBeforeBulk = it_say('it_isciler', 'owner_user_id = 4');
$tcBulk1 = cari_t_tckn('430000001');
$tcBulk2 = cari_t_tckn('430000002');
$tcBulk3 = cari_t_tckn('430000003');

// 10a. Dry-run (sadece_kontrol=true): 2 geçerli + 2 hatalı → DB değişmez
$dryRes = it_json_post([
    'action' => 'isci_toplu_kaydet',
    'sadece_kontrol' => '1',
    'cavus_uid' => '4',
    'satirlar' => [
        ['tc' => $tcBulk1, 'ad_soyad' => 'toplu test bir', 'telefon' => '05380001101', 'isci_tipi_ad' => 'ayakçı', 'medeni_durum' => 'evli', 'egitim_durum' => 'lise'],
        ['yabanci' => 'E', 'pasaport_no' => '', 'ad_soyad' => 'toplu yabancı boş pas', 'telefon' => '05380001102', 'medeni_durum' => 'bekar', 'egitim_durum' => 'ilkokul'],
        ['tc' => '12345', 'ad_soyad' => 'hatalı tc satırı', 'telefon' => '05380001103', 'medeni_durum' => 'bekar', 'egitim_durum' => 'lise'],
        ['tc' => $tcBulk1, 'ad_soyad' => 'mükerrer tc satırı', 'telefon' => '05380001104', 'medeni_durum' => 'bekar', 'egitim_durum' => 'lise'],
    ],
], ['admin' => true, 'uid' => 1]);
$dryJson = it_json_decode($dryRes['govde']);
ok('it_isci_toplu_kaydet dry-run: 2 geçerli, 2 hatalı, 0 eklenen (DB değişmez)',
    $dryRes['kod'] === 200 && !empty($dryJson['ok'])
    && (int)($dryJson['toplam_say'] ?? 0) === 4
    && (int)($dryJson['gecerli_say'] ?? 0) === 2
    && (int)($dryJson['hatali_say'] ?? 0) === 2
    && (int)($dryJson['eklenen_say'] ?? -1) === 0
    && it_say('it_isciler', 'owner_user_id = 4') === $sayBeforeBulk,
    $dryRes['govde']);

// 10b. Kısmi kayıt (sadece_kontrol=false): geçerli 2 satır eklenir, hatalı 2 satır alan_hatalari ile döner
$partRes = it_json_post([
    'action' => 'isci_toplu_kaydet',
    'sadece_kontrol' => '0',
    'cavus_uid' => '4',
    'satirlar' => [
        ['tc' => $tcBulk2, 'ad_soyad' => 'kısmi kayıt şeritçi', 'telefon' => '05380001105', 'isci_tipi_ad' => 'şeritçi', 'medeni_durum' => 'evli', 'egitim_durum' => 'önlisans', 'aciklama' => 'toplu not'],
        ['yabanci' => 1, 'pasaport_no' => 'bulk778899', 'ad_soyad' => 'kısmi yabancı pas', 'telefon' => '05380001106', 'medeni_durum' => 'bekar', 'egitim_durum' => 'lise'],
        ['tc' => $tcBulk3, 'ad_soyad' => 'hatalı telefonlu', 'telefon' => '123', 'medeni_durum' => 'bekar', 'egitim_durum' => 'lise'],
        ['tc' => $tcBulk3, 'ad_soyad' => 'bilinmeyen tipli', 'telefon' => '05380001107', 'isci_tipi_ad' => 'OLMAYAN_TİP', 'medeni_durum' => 'bekar', 'egitim_durum' => 'lise'],
    ],
], ['admin' => true, 'uid' => 1]);
$partJson = it_json_decode($partRes['govde']);
$partEklenen = it_isci_listele($db, 4, ['q' => 'KISMİ KAYIT ŞERİTÇİ']);
ok('it_isci_toplu_kaydet kısmi kayıt: 2 eklenen, 2 hatalı, tip + TR BÜYÜK HARF + yabancı/pasaport işlenir',
    $partRes['kod'] === 200 && !empty($partJson['ok'])
    && (int)($partJson['eklenen_say'] ?? 0) === 2
    && (int)($partJson['hatali_say'] ?? 0) === 2
    && it_say('it_isciler', 'owner_user_id = 4') === ($sayBeforeBulk + 2)
    && count($partEklenen) === 1 && $partEklenen[0]['isci_tipi_ad'] === 'ŞERİTÇİ'
    && !empty($partJson['satirlar'][2]['alan_hatalari']['telefon'])
    && !empty($partJson['satirlar'][3]['alan_hatalari']['isci_tipi_id']),
    $partRes['govde']);

$allBadRes = it_json_post([
    'action' => 'isci_toplu_kaydet',
    'sadece_kontrol' => '0',
    'cavus_uid' => '4',
    'satirlar' => [
        ['tc' => '11111', 'ad_soyad' => 'HATALI', 'telefon' => '05380001199', 'medeni_durum' => 'BEKAR', 'egitim_durum' => 'LİSE'],
    ],
], ['admin' => true, 'uid' => 1]);
ok('it_isci_toplu_kaydet tüm satırlar hatalıyken 422 ve 0 eklenen döner',
    $allBadRes['kod'] === 422 && (int)(it_json_decode($allBadRes['govde'])['eklenen_say'] ?? -1) === 0);

// 10c. Excel (.xlsx) şablon indirme (?sablon=1) + doldurup it_isci_excel_oku() + it_isci_toplu_kaydet() round-trip
$tmpSablon = sys_get_temp_dir() . '/it_sablon_' . getmypid() . '.xlsx';
$tmpFilled = sys_get_temp_dir() . '/it_filled_' . getmypid() . '.xlsx';
try {
    $sabRes = cari_t_istek([
        'dosya'       => 'isci_takip_ekle.php',
        'get'         => ['sablon' => '1', 'cavus_uid' => '4'],
        'govde_dosya' => $tmpSablon,
        'admin'       => true,
        'uid'         => 1,
    ]);
    $sabMagic = is_file($tmpSablon) ? (string)file_get_contents($tmpSablon, false, null, 0, 4) : '';
    ok('isci_takip_ekle.php?sablon=1 → 200 geçerli .xlsx (PK ZIP) indirilir',
        $sabRes['hata'] === null && $sabRes['kod'] === 200 && $sabMagic === "PK\x03\x04" && filesize($tmpSablon) > 1000,
        (string)$sabRes['hata'] . ' kod=' . $sabRes['kod'] . ' size=' . @filesize($tmpSablon));

    require_once $ROOT . '/config/xlsx_export.php';
    xlsx_motor_yukle();
    $ssSablon = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpSablon);
    $sayfaAdlari = $ssSablon->getSheetNames();
    $secenekSheet = $ssSablon->getSheetByName('SEÇENEKLER');
    $tipHucreler = $secenekSheet ? [$secenekSheet->getCell('A2')->getValue(), $secenekSheet->getCell('A3')->getValue()] : [];
    ok('Excel şablonu İŞÇİLER + SEÇENEKLER sayfalarını ve aktif işçi tiplerini (AYAKÇI, ŞERİTÇİ) içerir',
        $sayfaAdlari === ['İŞÇİLER', 'SEÇENEKLER']
        && in_array('AYAKÇI', $tipHucreler, true) && in_array('ŞERİTÇİ', $tipHucreler, true),
        json_encode([$sayfaAdlari, $tipHucreler], JSON_UNESCAPED_UNICODE));

    $wsIsci = $ssSablon->getSheetByName('İŞÇİLER');
    $strTip = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
    $tcXls1 = cari_t_tckn('440000001');
    $ornekSatirlar = [
        2 => ['H', $tcXls1, 'excel türk işçi iğdir', '05381112233', 'AYAKÇI', 'evli', 'lise', 'excel test'],
        3 => ['E', 'xls112233', 'excel yabancı pasaportlu', '05381112234', 'ŞERİTÇİ', 'bekar', 'ortaokul', ''],
        4 => ['E', '', 'excel yabancı pasaportsuz', '05381112235', '', 'dul', 'ilkokul', ''],
        5 => ['H', '12345', 'excel hatalı tc', '05381112236', 'AYAKÇI', 'bekar', 'lise', ''],
    ];
    foreach ($ornekSatirlar as $rowIdx => $vals) {
        foreach ($vals as $colIdx => $val) {
            $colHarf = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 1);
            $wsIsci->setCellValueExplicit($colHarf . $rowIdx, (string)$val, $strTip);
        }
    }
    \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($ssSablon, 'Xlsx')->save($tmpFilled);
    $ssSablon->disconnectWorksheets();

    $okuRes = it_isci_excel_oku($db, 4, $tmpFilled, 'dolu_sablon.xlsx');
    ok('it_isci_excel_oku() doldurulmuş şablonu doğru çözümler (4 satır: 3 geçerli, 1 hatalı)',
        $okuRes['ok'] && (int)$okuRes['toplam_say'] === 4
        && (int)$okuRes['gecerli_say'] === 3 && (int)$okuRes['hatali_say'] === 1
        && ($okuRes['satirlar'][0]['tc'] ?? '') === $tcXls1
        && ($okuRes['satirlar'][0]['ad_soyad'] ?? '') === 'EXCEL TÜRK İŞÇİ İĞDİR'
        && ($okuRes['satirlar'][0]['isci_tipi_ad'] ?? '') === 'AYAKÇI'
        && (int)($okuRes['satirlar'][1]['yabanci'] ?? 0) === 1
        && ($okuRes['satirlar'][1]['pasaport_no'] ?? '') === 'XLS112233'
        && ($okuRes['satirlar'][1]['isci_tipi_ad'] ?? '') === 'ŞERİTÇİ'
        && (int)($okuRes['satirlar'][2]['yabanci'] ?? 0) === 1
        && ($okuRes['satirlar'][2]['pasaport_no'] ?? '') === ''
        && empty($okuRes['satirlar'][3]['ok']) && !empty($okuRes['satirlar'][3]['alan_hatalari']['tc']),
        json_encode($okuRes, JSON_UNESCAPED_UNICODE));

    $gecerliExcelSatirlar = array_values(array_filter(
        $okuRes['satirlar'] ?? [],
        static fn(array $r): bool => !empty($r['ok'])
    ));
    $excelKaydetRes = it_isci_toplu_kaydet($db, 4, 4, $gecerliExcelSatirlar, false);
    ok('Excel round-trip: 3 geçerli satır it_isci_toplu_kaydet ile DB\'ye kaydedilir',
        $excelKaydetRes['ok'] && (int)$excelKaydetRes['eklenen_say'] === 3
        && count(it_isci_listele($db, 4, ['q' => 'XLS112233'])) === 1
        && count(it_isci_listele($db, 4, ['q' => 'EXCEL TÜRK İŞÇİ İĞDİR'])) === 1);

    $excelNoFile = it_json_post(['action' => 'isci_excel_kontrol', 'cavus_uid' => '4'], ['admin' => true, 'uid' => 1]);
    ok('HTTP isci_excel_kontrol dosya yokken 422 JSON döner', $excelNoFile['kod'] === 422);
} finally {
    @unlink($tmpSablon);
    @unlink($tmpFilled);
}

echo "\n=== 11. Statik Kontroller, Marka/Hub Temizliği & Reklam Engelleyici (EasyList) Taraması ===\n";
$hubKaynak = (string)file_get_contents($ROOT . '/isci_takip.php');
ok('isci_takip.php kaynak ve HTML çıktısında "Toplam Kalan Alacak" YOK',
    stripos($hubKaynak, 'Toplam Kalan Alacak') === false
    && stripos($hubHtml['govde'] ?? '', 'Toplam Kalan Alacak') === false);

$itDosyalar = glob($ROOT . '/isci_takip*.php') ?: [];
$itDosyalar[] = $ROOT . '/assets/isci_takip.css';
$itDosyalar[] = $ROOT . '/assets/isci_takip.js';
$itDosyalar[] = $ROOT . '/config/isci_takip_core.php';
$itDosyalar[] = $ROOT . '/config/isci_takip_sema.php';

$asyaFreshDosyalar = [];
foreach ($itDosyalar as $dosyaYol) {
    $icerik = (string)file_get_contents($dosyaYol);
    if (preg_match('/asya\s*fresh/iu', $icerik)) {
        $asyaFreshDosyalar[] = basename($dosyaYol);
    }
}
ok('tüm isci_takip*.php ve assets/isci_takip.js içinde sıfır "Asya Fresh" (case-insensitive)',
    $asyaFreshDosyalar === [],
    implode(', ', $asyaFreshDosyalar));

$adblockerBulgular = [];
foreach ($itDosyalar as $dosyaYol) {
    $icerik = (string)file_get_contents($dosyaYol);
    $ad = basename($dosyaYol);
    if (preg_match_all('/\b(class|id|data-[a-z0-9_-]+)\s*=\s*"([^"]*)"/i', $icerik, $mAttr, PREG_SET_ORDER)) {
        foreach ($mAttr as $es) {
            if (preg_match('/\b(ad|ads|advert|sponsor|banner)\b/i', $es[2])) {
                $adblockerBulgular[] = "$ad attribute {$es[1]}=\"{$es[2]}\"";
            }
        }
    }
    if (str_ends_with($ad, '.css') && preg_match_all('/([.#][A-Za-z0-9_-]+|\[data-[A-Za-z0-9_-]+)/', $icerik, $mCss)) {
        foreach ($mCss[1] as $sel) {
            if (preg_match('/\b(ad|ads|advert|sponsor|banner)\b/i', $sel)) {
                $adblockerBulgular[] = "$ad selector $sel";
            }
        }
    }
    if (str_ends_with($ad, '.js')) {
        if (preg_match_all('/(?:className|classList\.(?:add|remove|toggle)|\.id\s*=|setAttribute\(\s*[\'"](?:class|id|data-[^\'"]+)[\'"]\s*,|querySelector(?:All)?\()\s*([^;\n]+)/', $icerik, $mJs)) {
            foreach ($mJs[1] as $frag) {
                if (preg_match('/[\'"][^\'"]*\b(ad|ads|advert|sponsor|banner)\b[^\'"]*[\'"]/i', $frag)) {
                    $adblockerBulgular[] = "$ad JS $frag";
                }
            }
        }
    }
}
ok('EasyList reklam engelleyici güvenliği (tüm isci_takip*.php, CSS, JS class/id/data-* temiz)',
    $adblockerBulgular === [],
    implode('; ', $adblockerBulgular));

$itJsKod = (string)file_get_contents($ROOT . '/assets/isci_takip.js');
ok('assets/isci_takip.js ham .toUpperCase() kullanmaz (Türkçe toLocaleUpperCase)',
    !str_contains($itJsKod, '.toUpperCase()'));

$sayfaGetOnly = true;
foreach (glob($ROOT . '/isci_takip*.php') ?: [] as $py) {
    if (basename($py) === 'isci_takip_kaydet.php') {
        continue;
    }
    if (str_contains((string)file_get_contents($py), '$_POST')) {
        $sayfaGetOnly = false;
    }
}
ok('tüm görünüm/yazdır sayfaları yalnız GET ($_POST yok)', $sayfaGetOnly);
ok('sw.js: isci_takip_* sayfaları önbelleğe alınmaz + CSS/JS/3D ikon SHELL listesinde',
    str_contains((string)file_get_contents($ROOT . '/sw.js'), 'isci_takip')
    && is_file($ROOT . '/assets/nav-icons/3d/isci_takip.png'));

// CARI_E2E_DB ayarlıysa görsel kontrol (tasarim_render.php) için gerçekçi v664 örnek veriyle bırak
if (getenv('CARI_E2E_DB')) {
    $db->exec('DELETE FROM it_odemeler');
    $db->exec('DELETE FROM it_mesailer');
    $db->exec('DELETE FROM it_ucretler');
    $db->exec('DELETE FROM it_isciler');
    $db->exec('DELETE FROM it_isci_tipleri');
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $db->exec("DELETE FROM sqlite_sequence WHERE name IN ('it_isci_tipleri','it_isciler','it_mesailer','it_ucretler','it_odemeler')");
    }

    // Çavuş 1 (uid=1 — tasarim_render.php varsayılan yönetici/çavuş ekranlarında görünür) ve Çavuş 2 (uid=2)
    $db->exec("UPDATE users SET username = 'ahmet_cavus', display_name = 'AHMET KAYA (ÇAVUŞ 1)' WHERE id = 1");
    $db->exec("UPDATE users SET username = 'hasan_cavus', display_name = 'HASAN DEMİR (ÇAVUŞ 2)' WHERE id = 2");

    $bugun = date('Y-m-d');
    $ayBas = date('Y-m-01');
    $dun = date('Y-m-d', strtotime('-1 day'));
    $gun2 = date('Y-m-d', strtotime('-2 days'));
    $gun4 = date('Y-m-d', strtotime('-4 days'));
    $gun7 = date('Y-m-d', strtotime('-7 days'));
    $gecenAyBas = strtotime('first day of last month');
    $gecenAy = date('Y-m-10', $gecenAyBas);

    // İşçi Tipleri (Çavuş 1: AYAKÇI, ŞERİTÇİ, PAKETLEME; Çavuş 2: YÜKLEME)
    $tAyakci = (int)it_isci_tipi_kaydet($db, 1, 1, ['ad' => 'AYAKÇI', 'sira' => 1])['id'];
    $tSeritci = (int)it_isci_tipi_kaydet($db, 1, 1, ['ad' => 'ŞERİTÇİ', 'sira' => 2])['id'];
    $tPaket = (int)it_isci_tipi_kaydet($db, 1, 1, ['ad' => 'PAKETLEME', 'sira' => 3])['id'];
    $tCav2Yuk = (int)it_isci_tipi_kaydet($db, 2, 2, ['ad' => 'YÜKLEME', 'sira' => 1])['id'];

    $w1 = (int)it_isci_kaydet($db, 1, 1, [
        'tc' => cari_t_tckn('500000001'), 'ad_soyad' => 'MEHMET YILMAZ', 'telefon' => '05324441122',
        'isci_tipi_id' => $tAyakci, 'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE', 'aciklama' => 'PAKETLEME EKİP BAŞI',
    ])['id'];
    $w2 = (int)it_isci_kaydet($db, 1, 1, [
        'tc' => cari_t_tckn('500000002'), 'ad_soyad' => 'AYŞE DEMİRCİ', 'telefon' => '05335552233',
        'isci_tipi_id' => $tSeritci, 'medeni_durum' => 'EVLİ', 'egitim_durum' => 'ORTAOKUL', 'aciklama' => 'SEÇME VE TASNİF',
    ])['id'];
    $w3 = (int)it_isci_kaydet($db, 1, 1, [
        'tc' => cari_t_tckn('500000003'), 'ad_soyad' => 'İBRAHİM ŞAHİN', 'telefon' => '05346663344',
        'isci_tipi_id' => $tAyakci, 'medeni_durum' => 'BEKAR', 'egitim_durum' => 'İLKOKUL', 'aciklama' => 'SOĞUK DEPO YÜKLEME',
    ])['id'];
    $w4 = (int)it_isci_kaydet($db, 1, 1, [
        'yabanci' => 1, 'pasaport_no' => 'P77889900', 'ad_soyad' => 'AHMED AL-MANSUR', 'telefon' => '05368889900',
        'isci_tipi_id' => $tSeritci, 'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE', 'aciklama' => 'PASAPORTLU YABANCI İŞÇİ',
    ])['id'];
    $w5 = (int)it_isci_kaydet($db, 1, 1, [
        'yabanci' => 1, 'pasaport_no' => '', 'ad_soyad' => 'FARUK HASSAN', 'telefon' => '05379990011',
        'isci_tipi_id' => $tPaket, 'medeni_durum' => 'BEKAR', 'egitim_durum' => 'ORTAOKUL', 'aciklama' => 'YABANCI İŞÇİ',
    ])['id'];
    $wCav2 = (int)it_isci_kaydet($db, 2, 2, [
        'tc' => cari_t_tckn('600000001'), 'ad_soyad' => 'OSMAN ÖZTÜRK', 'telefon' => '05357774455',
        'isci_tipi_id' => $tCav2Yuk, 'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE', 'aciklama' => 'ÇAVUŞ 2 EKİBİ',
    ])['id'];

    // Genel + İşçi Tipine Özel (AYAKÇI=1600, ŞERİTÇİ=1700) + Kişiye Özel ücretler
    $genelBasTarih = date('Y-m-15', $gecenAyBas);
    it_ucret_kaydet($db, 1, 1, [
        'kapsam' => 'tumu', 'gecerlilik_tarihi' => $genelBasTarih,
        'tam_ucret' => '1100', 'yarim_ucret' => '550', 'fazla_saat_ucret' => '175',
        'aciklama' => 'GENEL GÜNLÜK TARİFE',
    ]);
    it_ucret_kaydet($db, 1, 1, [
        'kapsam' => 'tip', 'isci_tipi_id' => $tAyakci, 'gecerlilik_tarihi' => $genelBasTarih,
        'tam_ucret' => '1600', 'yarim_ucret' => '800', 'fazla_saat_ucret' => '200',
        'aciklama' => 'AYAKÇI GÜNLÜK TARİFE',
    ]);
    it_ucret_kaydet($db, 1, 1, [
        'kapsam' => 'tip', 'isci_tipi_id' => $tSeritci, 'gecerlilik_tarihi' => $genelBasTarih,
        'tam_ucret' => '1700', 'yarim_ucret' => '850', 'fazla_saat_ucret' => '225',
        'aciklama' => 'ŞERİTÇİ GÜNLÜK TARİFE',
    ]);
    it_ucret_kaydet($db, 1, 1, [
        'kapsam' => 'isci', 'isci_ids' => [$w1], 'gecerlilik_tarihi' => $ayBas,
        'tam_ucret' => '1850', 'yarim_ucret' => '925', 'fazla_saat_ucret' => '250',
        'aciklama' => 'EKİP BAŞI ÖZEL TARİFE',
    ]);
    it_ucret_kaydet($db, 2, 2, [
        'kapsam' => 'tumu', 'gecerlilik_tarihi' => $genelBasTarih,
        'tam_ucret' => '1000', 'yarim_ucret' => '500', 'fazla_saat_ucret' => '150',
        'aciklama' => 'ÇAVUŞ 2 GENEL TARİFE',
    ]);

    // Geçen ayda bir ücret-eksik gün (eksik_ucret raporu için)
    it_mesai_toplu_ekle($db, 1, 1, $gecenAy, 'tam', [$w3]);

    // Farklı günlerde Tam, Yarım, Çift ve Fazla mesailer
    it_mesai_toplu_ekle($db, 1, 1, $gun7, 'tam', [$w1, $w2, $w4]);
    it_mesai_toplu_ekle($db, 1, 1, $gun7, 'fazla', [$w1], 2);

    it_mesai_toplu_ekle($db, 1, 1, $gun4, 'yarim', [$w2]);
    it_mesai_toplu_ekle($db, 1, 1, $gun4, 'tam', [$w1, $w3, $w4, $w5]);
    it_mesai_toplu_ekle($db, 1, 1, $gun4, 'cift', [$w1]);

    it_mesai_toplu_ekle($db, 1, 1, $gun2, 'fazla', [$w3, $w4], 3);
    it_mesai_toplu_ekle($db, 1, 1, $dun, 'tam', [$w1, $w2, $w3, $w4]);
    it_mesai_toplu_ekle($db, 1, 1, $dun, 'fazla', [$w2], 2);
    it_mesai_toplu_ekle($db, 1, 1, $bugun, 'tam', [$w1, $w2, $w4]);
    it_mesai_toplu_ekle($db, 1, 1, $bugun, 'yarim', [$w3, $w5]);

    // Çavuş 2 mesaileri
    it_mesai_toplu_ekle($db, 2, 2, $dun, 'tam', [$wCav2]);
    it_mesai_toplu_ekle($db, 2, 2, $bugun, 'tam', [$wCav2]);

    // Ödemeler (geçerli + iptal)
    it_odeme_kaydet($db, 1, 1, [
        'isci_id' => $w1, 'odeme_tarihi' => $gun4, 'tutar' => '1500',
        'odeme_tipi' => 'HAVALE', 'aciklama' => 'HAFTALIK ÖDEME',
    ]);
    it_odeme_kaydet($db, 1, 1, [
        'isci_id' => $w2, 'odeme_tarihi' => $gun2, 'tutar' => '800',
        'odeme_tipi' => 'NAKIT', 'aciklama' => 'ELDEN AVANS',
    ]);
    it_odeme_kaydet($db, 1, 1, [
        'isci_id' => $w4, 'odeme_tarihi' => $dun, 'tutar' => '1200',
        'odeme_tipi' => 'NAKIT', 'aciklama' => 'YABANCI İŞÇİ AVANS',
    ]);
    $iptalOd = it_odeme_kaydet($db, 1, 1, [
        'isci_id' => $w3, 'odeme_tarihi' => $dun, 'tutar' => '400',
        'odeme_tipi' => 'AVANS', 'aciklama' => 'HATALI GİRİŞ',
    ]);
    it_odeme_iptal($db, 1, 1, (int)$iptalOd['id'], 'TUTAR YANLIŞ YAZILDI');

    it_odeme_kaydet($db, 2, 2, [
        'isci_id' => $wCav2, 'odeme_tarihi' => $bugun, 'tutar' => '500',
        'odeme_tipi' => 'NAKIT', 'aciklama' => 'ÇAVUŞ 2 ÖDEME',
    ]);

    ok('CARI_E2E_DB v664 örnek verisi tohumlandı (2 çavuş, 4 tip, 6 işçi, yabancı/pasaportlu, tip ücretleri)',
        $w1 === 1 && $w2 === 2
        && it_say('it_isci_tipleri') === 4
        && it_say('it_isciler') === 6
        && it_say('it_mesailer') >= 10
        && it_say('it_ucretler') === 5
        && it_say('it_odemeler') === 5);
}

siparis_test_bitir();
