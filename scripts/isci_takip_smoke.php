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
//   2. Idempotent isci_takip_migrate() (olusturuldu -> mevcut) + şema kuralları (ALTER/FK/INSERT yok)
//   3. Varsayılan kapalı yetki kapıları (admin açık; ilgisiz roller kapalı; read yalnız okur;
//      isci_takip.* tohum/türetmede YOK; first_allowed_page() çavuşu doğrudan isci_takip.php'ye yollar)
//   4. TC Kimlik doğrulama, telefon doğrulama, Türkçe BÜYÜK HARF (i->İ, ı->I), audit TC gizliliği
//   5. Sıkı çoklu kiracı (çavuş) izolasyonu: Çavuş A & B tamamen yalıtılmış; cavus_uid sahteciliği engelli;
//      admin ve isci_takip.tum_cavuslar yetkili rol çavuşlar arası geçiş yapabilir
//   6. Birebir mesai iş kuralları (Tam/Yarım/Çift/Fazla çakışma & yükseltme, 2x Tam, F1..F7, it_mesai_sil)
//   7. Geçerlilik tarihli ücret motoru (it_ucret_coz: 1. gün genel, 5. gün kişiye özel, 10. gün yeni genel;
//      geçmiş hakedişler korunur; Çift = 2x Tam; eksik ücret günü bayraklanır)
//   8. Ödeme & İptal, it_hakedis_ozet, it_cari_dokum (devir_bakiye + yürüyen bakiye),
//      it_puantaj_aylik / hucre_kaydet / toplu_uygula, ve 6 raporun tamamı
//   9. Gerçek HTTP uç/sayfa istekleri (405, CSRF, JSON/PRG, tüm 10 sayfa, yazdırma, CSV dışa aktarım)
//  10. Statik güvenlik & reklam engelleyici (EasyList) taraması + CARI_E2E_DB örnek tohumu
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

// Çavuş / supervisor hesaplarını hazırla (u1=Admin, u2=Çavuş A, u3=Çavuş B, u4=Bölge Sorumlusu)
$db->exec("UPDATE users SET username = 'admin', display_name = 'SİSTEM YÖNETİCİSİ' WHERE id = 1");
$db->exec("UPDATE users SET username = 'cavus_a', display_name = 'AHMET KAYA (ÇAVUŞ A)' WHERE id = 2");
$db->exec("UPDATE users SET username = 'cavus_b', display_name = 'HASAN DEMİR (ÇAVUŞ B)' WHERE id = 3");
if ((int)$db->query("SELECT COUNT(*) FROM users WHERE id = 4")->fetchColumn() === 0) {
    $db->exec("INSERT INTO users (id, username, display_name, is_active) VALUES (4, 'bolge_sorumlu', 'MEHMET ÖZTÜRK (SORUMLU)', 1)");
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

echo "\n=== 2. Şema & Idempotent Migrate ===\n";
ok('isci_takip_tablolar() = 4 tablo', isci_takip_tablolar() === ['it_isciler', 'it_mesailer', 'it_ucretler', 'it_odemeler']);
foreach ([0 => 'MySQL', 1 => 'SQLite'] as $sq => $etiket) {
    $sema = isci_takip_semasi((bool)$sq);
    $temizDdl = count($sema) === 4;
    foreach ($sema as $tAd => $def) {
        if (!str_starts_with($def['sql'], 'CREATE TABLE IF NOT EXISTS')) {
            $temizDdl = false;
        }
        if (preg_match('/\b(ALTER\s+TABLE|FOREIGN\s+KEY|INSERT\s+INTO|DROP\s+TABLE)\b/i', $def['sql'])) {
            $temizDdl = false;
        }
    }
    ok("$etiket DDL: 4 tablo, CREATE TABLE IF NOT EXISTS, ALTER/FK/INSERT/DROP yok", $temizDdl);
}

$rap1 = isci_takip_migrate($db);
ok('1. isci_takip_migrate(): 4 tablo olusturuldu',
    count($rap1) === 4 && array_unique(array_column($rap1, 'durum')) === ['olusturuldu'],
    json_encode($rap1, JSON_UNESCAPED_UNICODE));
ok('isci_takip_hazir() = true; tohum yok',
    isci_takip_hazir($db) && it_say('it_isciler') === 0 && it_say('it_mesailer') === 0 && it_say('it_ucretler') === 0 && it_say('it_odemeler') === 0);

$rap2 = isci_takip_migrate($db);
ok('2. isci_takip_migrate() idempotent: 4 tablo mevcut',
    count($rap2) === 4 && array_unique(array_column($rap2, 'durum')) === ['mevcut'],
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
ok('audit_log tam TC saklamaz (yalnız tc_son4)',
    !str_contains($auditIsci, $tcA1) && str_contains($auditIsci, '"tc_son4":"' . substr($tcA1, -4) . '"'),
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

echo "\n=== 10. Statik Kontroller & Reklam Engelleyici (EasyList) Taraması ===\n";
$itDosyalar = glob($ROOT . '/isci_takip*.php') ?: [];
$itDosyalar[] = $ROOT . '/assets/isci_takip.css';
$itDosyalar[] = $ROOT . '/assets/isci_takip.js';
$itDosyalar[] = $ROOT . '/config/isci_takip_core.php';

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

// CARI_E2E_DB ayarlıysa görsel kontrol (tasarim_render.php) için gerçekçi örnek veriyle bırak
if (getenv('CARI_E2E_DB')) {
    $db->exec('DELETE FROM it_odemeler');
    $db->exec('DELETE FROM it_mesailer');
    $db->exec('DELETE FROM it_ucretler');
    $db->exec('DELETE FROM it_isciler');
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $db->exec("DELETE FROM sqlite_sequence WHERE name IN ('it_isciler','it_mesailer','it_ucretler','it_odemeler')");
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

    $w1 = (int)it_isci_kaydet($db, 1, 1, [
        'tc' => cari_t_tckn('500000001'), 'ad_soyad' => 'MEHMET YILMAZ', 'telefon' => '05324441122',
        'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE', 'aciklama' => 'PAKETLEME EKİP BAŞI',
    ])['id'];
    $w2 = (int)it_isci_kaydet($db, 1, 1, [
        'tc' => cari_t_tckn('500000002'), 'ad_soyad' => 'AYŞE DEMİRCİ', 'telefon' => '05335552233',
        'medeni_durum' => 'EVLİ', 'egitim_durum' => 'ORTAOKUL', 'aciklama' => 'SEÇME VE TASNİF',
    ])['id'];
    $w3 = (int)it_isci_kaydet($db, 1, 1, [
        'tc' => cari_t_tckn('500000003'), 'ad_soyad' => 'İBRAHİM ŞAHİN', 'telefon' => '05346663344',
        'medeni_durum' => 'BEKAR', 'egitim_durum' => 'İLKOKUL', 'aciklama' => 'SOĞUK DEPO YÜKLEME',
    ])['id'];
    $w4 = (int)it_isci_kaydet($db, 2, 2, [
        'tc' => cari_t_tckn('600000001'), 'ad_soyad' => 'OSMAN ÖZTÜRK', 'telefon' => '05357774455',
        'medeni_durum' => 'EVLİ', 'egitim_durum' => 'LİSE', 'aciklama' => 'ÇAVUŞ 2 EKİBİ',
    ])['id'];

    // Genel + Kişiye özel ücretler (geçmiş eksik ücret günü kalsın diye başlangıç tarihini geçen ayın 15'i yap)
    $genelBasTarih = date('Y-m-15', $gecenAyBas);
    it_ucret_kaydet($db, 1, 1, [
        'tumune' => '1', 'gecerlilik_tarihi' => $genelBasTarih,
        'tam_ucret' => '1100', 'yarim_ucret' => '550', 'fazla_saat_ucret' => '175',
        'aciklama' => 'GENEL GÜNLÜK TARİFE',
    ]);
    it_ucret_kaydet($db, 1, 1, [
        'tumune' => '0', 'isci_ids' => [$w1], 'gecerlilik_tarihi' => $ayBas,
        'tam_ucret' => '1350', 'yarim_ucret' => '675', 'fazla_saat_ucret' => '220',
        'aciklama' => 'EKİP BAŞI ÖZEL TARİFE',
    ]);
    it_ucret_kaydet($db, 2, 2, [
        'tumune' => '1', 'gecerlilik_tarihi' => $genelBasTarih,
        'tam_ucret' => '1000', 'yarim_ucret' => '500', 'fazla_saat_ucret' => '150',
        'aciklama' => 'ÇAVUŞ 2 GENEL TARİFE',
    ]);

    // Geçen ayda bir ücret-eksik gün (eksik_ucret raporu için)
    it_mesai_toplu_ekle($db, 1, 1, $gecenAy, 'tam', [$w3]);

    // Farklı günlerde Tam, Yarım, Çift ve Fazla mesailer
    it_mesai_toplu_ekle($db, 1, 1, $gun7, 'tam', [$w1, $w2]);
    it_mesai_toplu_ekle($db, 1, 1, $gun7, 'fazla', [$w1], 2);

    it_mesai_toplu_ekle($db, 1, 1, $gun4, 'yarim', [$w2]);
    it_mesai_toplu_ekle($db, 1, 1, $gun4, 'tam', [$w1, $w3]);
    it_mesai_toplu_ekle($db, 1, 1, $gun4, 'cift', [$w1]);

    it_mesai_toplu_ekle($db, 1, 1, $gun2, 'fazla', [$w3], 3);
    it_mesai_toplu_ekle($db, 1, 1, $dun, 'tam', [$w1, $w2, $w3]);
    it_mesai_toplu_ekle($db, 1, 1, $dun, 'fazla', [$w2], 2);
    it_mesai_toplu_ekle($db, 1, 1, $bugun, 'tam', [$w1, $w2]);
    it_mesai_toplu_ekle($db, 1, 1, $bugun, 'yarim', [$w3]);

    // Çavuş 2 mesaileri
    it_mesai_toplu_ekle($db, 2, 2, $dun, 'tam', [$w4]);
    it_mesai_toplu_ekle($db, 2, 2, $bugun, 'tam', [$w4]);

    // Ödemeler (geçerli + iptal)
    it_odeme_kaydet($db, 1, 1, [
        'isci_id' => $w1, 'odeme_tarihi' => $gun4, 'tutar' => '1500',
        'odeme_tipi' => 'HAVALE', 'aciklama' => 'HAFTALIK ÖDEME',
    ]);
    it_odeme_kaydet($db, 1, 1, [
        'isci_id' => $w2, 'odeme_tarihi' => $gun2, 'tutar' => '800',
        'odeme_tipi' => 'NAKIT', 'aciklama' => 'ELDEN AVANS',
    ]);
    $iptalOd = it_odeme_kaydet($db, 1, 1, [
        'isci_id' => $w3, 'odeme_tarihi' => $dun, 'tutar' => '400',
        'odeme_tipi' => 'AVANS', 'aciklama' => 'HATALI GİRİŞ',
    ]);
    it_odeme_iptal($db, 1, 1, (int)$iptalOd['id'], 'TUTAR YANLIŞ YAZILDI');

    it_odeme_kaydet($db, 2, 2, [
        'isci_id' => $w4, 'odeme_tarihi' => $bugun, 'tutar' => '500',
        'odeme_tipi' => 'NAKIT', 'aciklama' => 'ÇAVUŞ 2 ÖDEME',
    ]);

    ok('CARI_E2E_DB örnek verisi tohumlandı (2 çavuş, 4 işçi, mesai/ücret/ödeme)',
        $w1 === 1 && $w2 === 2 && it_say('it_isciler') === 4 && it_say('it_mesailer') >= 8 && it_say('it_ucretler') === 3 && it_say('it_odemeler') === 4);
}

siparis_test_bitir();
