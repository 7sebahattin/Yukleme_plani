<?php
// =========================================================
// scripts/yukleme_stok_kopru_smoke.php — v715: Yükleme / Palet Fişi → Stok Kartları Köprüsü testi
//   php scripts/yukleme_stok_kopru_smoke.php     → çıkış kodu 0 = hepsi geçti
// Bellek içi SQLite + gerçek stok_core.php (stok_fis_kaydet / stok_fis_iptal). Canlı DB'ye DOKUNMAZ.
// Kapsam:
//   1) yukleme_stok_sarf_migrate() idempotent + ✓ koşulu (pallet_materials.stok_kart_id + idx_pm_stok_kart)
//   2) yukleme_stok_senkronize(): kasa_stok_id + palet_stok_id + pallet_materials.stok_kart_id → tek SARF çıkış fişi
//   3) İdempotentlik: 2. çağrıda yeni/iptal fiş üretilmez
//   4) Güncelleme: kasa_adeti değişince eski fiş iptal (ters defter satırı) + yeni fiş oluşur
//   5) Çıkma kaydı: çıkış fişi üretmez; yükleme → çıkma dönüşümünde mevcut fiş iptal edilir
//   6) Ürün koruma: tip='urun' kartı yükleme senkronundan ASLA düşülmez (çift düşüm koruması)
//   7) Silme: yukleme_stok_iptal() bağlı geçerli fişi iptal eder, defter bakiyesi sıfırlanır
//   8) Rapor özeti: yukleme_stok_malzeme_ozeti() iptal edilen fişleri şişirmeden doğru giriş/çıkış/kalan döner
//   9) cost_link_materials(): yeni kasa_stok_id / palet_stok_id kayıtlarını okur
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_stok_test_lib.php';
require_once $ROOT . '/config/palet_fisleri_core.php';
require_once $ROOT . '/config/yukleme_stok_kopru.php';

$db = db();

// Yükleme tabloları (eski şema: pallet_materials.stok_kart_id YOK)
$db->exec("CREATE TABLE loading_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL DEFAULT 'yukleme',
    tarih TEXT,
    firma TEXT NOT NULL DEFAULT '',
    alici TEXT NOT NULL DEFAULT '',
    brand TEXT NOT NULL DEFAULT '',
    gumruk TEXT NOT NULL DEFAULT '',
    on_plaka TEXT NOT NULL DEFAULT '',
    arka_plaka TEXT NOT NULL DEFAULT '',
    parti_no TEXT NOT NULL DEFAULT '',
    urun TEXT NOT NULL DEFAULT '',
    durum TEXT NOT NULL DEFAULT '',
    locked_at TEXT NULL
)");
$db->exec("CREATE TABLE loading_pallets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    loading_record_id INTEGER NOT NULL,
    palet_no TEXT DEFAULT '',
    kasa_adeti INTEGER DEFAULT 0,
    size TEXT DEFAULT '',
    brut_kg REAL DEFAULT 0,
    dara_kg REAL DEFAULT 0,
    net_kg REAL DEFAULT 0,
    kasa_cinsi_id INTEGER NULL,
    palet_tipi_id INTEGER NULL,
    urun_cinsi TEXT DEFAULT '',
    depo TEXT DEFAULT '',
    sira_no INTEGER DEFAULT 0,
    islendi INTEGER DEFAULT 0
)");
$db->exec("CREATE TABLE pallet_materials (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    loading_pallet_id INTEGER NOT NULL,
    material_id INTEGER NOT NULL,
    quantity REAL NOT NULL DEFAULT 0,
    total_dara_kg REAL NOT NULL DEFAULT 0
)");

// Stok (muhasebe) + ek şema + palet_fisleri kolonları
stok_t_sema_kur($db);
$O = stok_t_ornek_veri($db);
palet_fisleri_migrate($db);

$KASA  = $O['kart']["Kasa 6'lı Plastik"];
$PALET = $O['kart']['Euro Palet'];
$URUN  = $O['kart']['Domates (Salkım)'];
$GIRIS_NEDEN = (int)$db->query("SELECT id FROM stok_tanimlar WHERE tur='giris_neden' AND kod='alis' LIMIT 1")->fetchColumn();

// Bir sarf malzeme kartı aç (Şapka)
$sr = stok_kart_kaydet($db, ['kod' => 'SRF-001', 'ad' => 'KARTON ŞAPKA', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '20'], 1);
ok('sarf malzeme stok kartı açıldı', !empty($sr['ok']), json_encode($sr, JSON_UNESCAPED_UNICODE));
$SAPKA = (int)$sr['id'];

// Bir kasa-bazlı sarf kartı (Etiket)
$er = stok_kart_kaydet($db, ['kod' => 'SRF-002', 'ad' => '30X50 ETİKET', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '20'], 1);
ok('etiket malzeme stok kartı açıldı', !empty($er['ok']));
$ETIKET = (int)$er['id'];

// material_definitions içine kasa bazlı tip örneği (etiket)
$db->exec("INSERT INTO material_definitions (id, type, name, is_active) VALUES (50, 'sapka', 'KARTON ŞAPKA', 1), (51, 'kasa_etiketi', '30X50 ETİKET', 1)");

// Depoya başlangıç girişi (Kasa 500, Palet 50, Şapka 100)
$gr = stok_fis_kaydet($db, [
    'tur' => 'giris', 'tarih' => '2026-12-01', 'depo' => 'Merkez Depo', 'neden_id' => (string)$GIRIS_NEDEN,
    'satir' => [
        ['kart_id' => (string)$KASA, 'miktar' => '500', 'birim' => 'adet'],
        ['kart_id' => (string)$PALET, 'miktar' => '50', 'birim' => 'adet'],
        ['kart_id' => (string)$SAPKA, 'miktar' => '100', 'birim' => 'adet'],
    ],
], 1);
ok('başlangıç stok giriş fişi kaydedildi', !empty($gr['ok']), json_encode($gr, JSON_UNESCAPED_UNICODE));

$kasa0  = stok_bakiye($db, $KASA)['toplam_milli'];
$palet0 = stok_bakiye($db, $PALET)['toplam_milli'];
$sapka0 = stok_bakiye($db, $SAPKA)['toplam_milli'];
$urun0  = stok_bakiye($db, $URUN)['toplam_milli'];
$oz0    = [];
foreach (yukleme_stok_malzeme_ozeti($db, 'Merkez Depo', false) as $r) $oz0[$r['material_name']] = $r;
$kasaGiris0 = (float)($oz0["KASA 6'LI PLASTİK"]['total_giris'] ?? 0);
$kasaCikis0 = (float)($oz0["KASA 6'LI PLASTİK"]['total_cikis'] ?? 0);
$kasaKalan0 = (float)($oz0["KASA 6'LI PLASTİK"]['kalan'] ?? 0);

echo "\n=== 1. Fail-soft (stok_kart_id kolonu yokken kasa/palet çalışır) + sarf migrate ===\n";
ok('migrate öncesi yukleme_stok_sarf_hazir = false', !yukleme_stok_sarf_hazir($db));

$db->exec("INSERT INTO loading_records (id, type, tarih, firma, parti_no, urun) VALUES (101, 'yukleme', '2026-12-10', 'TEST MÜŞTERİ', 'P-101', 'DOMATES (SALKIM)')");
$db->prepare("INSERT INTO loading_pallets (id, loading_record_id, palet_no, kasa_adeti, brut_kg, dara_kg, net_kg, kasa_stok_id, palet_stok_id, urun_cinsi, depo) VALUES
    (1001, 101, '1', 80, 1000, 169, 831, ?, ?, 'DOMATES (SALKIM)', 'Merkez Depo'),
    (1002, 101, '2', 40,  500,  97, 403, ?, ?, 'DOMATES (SALKIM)', 'Merkez Depo')")->execute([$KASA, $PALET, $KASA, $PALET]);

$s1 = yukleme_stok_senkronize($db, 101, 1);
ok('kolon yokken de kasa + palet için SARF çıkış fişi oluştu', $s1['islem'] === 'guncellendi' && count($s1['olusan']) === 1, json_encode($s1, JSON_UNESCAPED_UNICODE));
$fis1 = $s1['olusan'][0] ?? 0;
ok('fiş kaynak_modul=yukleme, kaynak_id=101, tur=cikis, durum=gecerli',
    siparis_test_say($db, 'stok_fisler', "id = ? AND kaynak_modul = 'yukleme' AND kaynak_id = 101 AND tur = 'cikis' AND durum = 'gecerli'", [$fis1]) === 1);
ok('kasa bakiyesi -120; palet bakiyesi -2',
    stok_bakiye($db, $KASA)['toplam_milli'] === $kasa0 - 120000 && stok_bakiye($db, $PALET)['toplam_milli'] === $palet0 - 2000,
    json_encode([stok_bakiye($db, $KASA)['toplam_milli'] - $kasa0, stok_bakiye($db, $PALET)['toplam_milli'] - $palet0]));

echo "\n=== 2. İdempotentlik ===\n";
$s2 = yukleme_stok_senkronize($db, 101, 1);
ok('2. çağrı degismedi döner; yeni/iptal fiş yok', $s2['islem'] === 'degismedi' && $s2['olusan'] === [] && $s2['iptal'] === [], json_encode($s2));
ok('toplam yükleme fiş sayısı hâlâ 1', siparis_test_say($db, 'stok_fisler', "kaynak_modul = 'yukleme' AND kaynak_id = 101") === 1);

echo "\n=== 3. Sarf kolonu migrasyonu + ek sarf (palet & kasa bazlı) ===\n";
$m1 = yukleme_stok_sarf_migrate($db);
$m2 = yukleme_stok_sarf_migrate($db);
ok('yukleme_stok_sarf_migrate idempotent ve hazır', yukleme_stok_sarf_hazir($db) && !array_filter($m2, static fn($x) => $x['durum'] !== 'var'), json_encode([$m1, $m2]));
ok('ad ile stok kartı eşleme (TR büyük harf)', yukleme_stok_kart_esle_ad($db, 'karton şapka') === $SAPKA);

// Palet 1001'e 2 Şapka (palet bazlı → 2) + 1 Etiket (kasa bazlı → 1*80=80) ekle
$db->prepare("INSERT INTO pallet_materials (loading_pallet_id, material_id, stok_kart_id, quantity, total_dara_kg) VALUES (1001, 50, ?, 2, 0), (1001, 51, ?, 1, 0)")->execute([$SAPKA, $ETIKET]);
$s3 = yukleme_stok_senkronize($db, 101, 1);
ok('sarf eklenince eski fiş iptal + yeni fiş oluştu', $s3['islem'] === 'guncellendi' && $s3['iptal'] === [$fis1] && count($s3['olusan']) === 1, json_encode($s3));
$fis2 = $s3['olusan'][0] ?? 0;
ok('bakiyeler: Kasa -120, Palet -2, Şapka -2, Etiket -80 (eksiye_izin=1 ile bloklamaz)',
    stok_bakiye($db, $KASA)['toplam_milli'] === $kasa0 - 120000
    && stok_bakiye($db, $PALET)['toplam_milli'] === $palet0 - 2000
    && stok_bakiye($db, $SAPKA)['toplam_milli'] === $sapka0 - 2000
    && stok_bakiye($db, $ETIKET)['toplam_milli'] === -80000);

echo "\n=== 4. Çift düşüm koruması: tip='urun' kartı yüklemeden düşülmez ===\n";
$db->prepare("INSERT INTO loading_records (id, type, tarih, firma, parti_no, urun) VALUES (102, 'yukleme', '2026-12-11', 'F', 'P-102', 'DOMATES')")->execute();
$db->prepare("INSERT INTO loading_pallets (id, loading_record_id, palet_no, kasa_adeti, kasa_stok_id, palet_stok_id, depo) VALUES (1003, 102, '1', 10, ?, NULL, 'Merkez Depo')")->execute([$URUN]);
$su = yukleme_stok_senkronize($db, 102, 1);
ok('tip=urun kartı için fiş üretilmedi', $su['olusan'] === [] && stok_bakiye($db, $URUN)['toplam_milli'] === $urun0);

echo "\n=== 5. Çıkma kaydı + Silme (yukleme_stok_iptal) ===\n";
$db->exec("INSERT INTO loading_records (id, type, tarih, firma, parti_no, urun) VALUES (103, 'cikma', '2026-12-11', 'F', 'C-1', 'DOMATES')");
$db->prepare("INSERT INTO loading_pallets (id, loading_record_id, palet_no, kasa_adeti, kasa_stok_id, palet_stok_id, depo) VALUES (1004, 103, '1', 10, ?, ?, 'Merkez Depo')")->execute([$KASA, $PALET]);
$sc = yukleme_stok_senkronize($db, 103, 1);
ok('çıkma kaydı stok çıkışı üretmez', $sc['olusan'] === [] && siparis_test_say($db, 'stok_fisler', "kaynak_modul = 'yukleme' AND kaynak_id = 103") === 0);

echo "\n=== 6. Rapor özeti (iptal edilen fişler şişirmez) ===\n";
$ozet = yukleme_stok_malzeme_ozeti($db, 'Merkez Depo', false);
$ozByAd = [];
foreach ($ozet as $r) $ozByAd[$r['material_name']] = $r;
ok('malzeme özeti iptal edilen fişi saymaz: Kasa giriş değişmez, çıkış +120, kalan -120',
    isset($ozByAd["KASA 6'LI PLASTİK"])
    && (float)$ozByAd["KASA 6'LI PLASTİK"]['total_giris'] === $kasaGiris0
    && (float)$ozByAd["KASA 6'LI PLASTİK"]['total_cikis'] === $kasaCikis0 + 120.0
    && (float)$ozByAd["KASA 6'LI PLASTİK"]['kalan'] === $kasaKalan0 - 120.0,
    json_encode($ozByAd["KASA 6'LI PLASTİK"] ?? null, JSON_UNESCAPED_UNICODE));
ok('malzeme özeti negatif kalanı (Etiket -80) gösterir',
    isset($ozByAd['30X50 ETİKET']) && (float)$ozByAd['30X50 ETİKET']['kalan'] === -80.0);

$ip = yukleme_stok_iptal($db, 101, 1, 'YÜKLEME KAYDI SİLİNDİ');
ok('yukleme_stok_iptal: geçerli fiş iptal oldu, tüm bakiyeler başlangıca döndü',
    $ip['iptal'] === [$fis2]
    && stok_bakiye($db, $KASA)['toplam_milli'] === $kasa0
    && stok_bakiye($db, $PALET)['toplam_milli'] === $palet0
    && stok_bakiye($db, $SAPKA)['toplam_milli'] === $sapka0
    && stok_bakiye($db, $ETIKET)['toplam_milli'] === 0,
    json_encode($ip));

echo "\n=== 7. cost_link_materials() yeni kasa_stok_id / palet_stok_id desteği ===\n";
foreach (['/config/cost_calc.php', '/config/cost_link.php'] as $cf) {
    $src = (string)file_get_contents($ROOT . $cf);
    $src = preg_replace('/^<\?php\s*/', '', $src);
    $src = preg_replace('/^\s*declare\(strict_types=1\);\s*$/m', '', $src);
    $src = preg_replace('/^\s*require_once\b[^\n]*$/m', '', $src);
    eval($src);
}
if (!function_exists('syk_haric_sql')) { function syk_haric_sql(PDO $p, string $a = 'r'): string { return ''; } }
$PERMS = ['records.loading.read'];
$cl = cost_link_materials(101);
$clNames = array_column($cl, 'name');
$clQtys = array_column($cl, 'qty', 'name');
ok('cost_link_materials: yeni kasa_stok_id (120) ve palet_stok_id (2) okundu',
    in_array("KASA 6'LI PLASTİK", $clNames, true) && (float)($clQtys["KASA 6'LI PLASTİK"] ?? 0) === 120.0
    && in_array('EURO PALET', $clNames, true) && (float)($clQtys['EURO PALET'] ?? 0) === 2.0,
    json_encode($cl, JSON_UNESCAPED_UNICODE));

echo "\n=== 8. yukleme_stok_material_id_esle() + ypsf_yaz() stok_kart_id koruması (v700/v715) ===\n";
$esle = yukleme_stok_material_id_esle($db, [50, 51, 999]);
ok('yukleme_stok_material_id_esle: ad eşleşen malzemeler stok_kart_id döner',
    ($esle[50] ?? null) === $SAPKA && ($esle[51] ?? null) === $ETIKET && !isset($esle[999]),
    json_encode($esle));

// ypsf_yaz() yukleme_palet_kaydet.php (v700) ve record_edit.php (SEBO) tarafından kullanılır:
// pallet_materials yeniden yazılırken mevcut stok_kart_id korunmalı, yeni eklenenler adla eşlenmelidir.
$db->exec("ALTER TABLE loading_pallets ADD COLUMN urun_cesidi TEXT DEFAULT ''");
$db->exec("INSERT INTO material_definitions (id, type, name, is_active) VALUES (53, 'etiket', 'STOK KARTI OLMAYAN', 1)");
// Palet 1001 üzerinde 50 (SAPKA) + 51 (ETIKET, adla eşleşecek) + 53 (eşleşmeyecek → NULL) yaz:
$ypsfSrc = (string)file_get_contents($ROOT . '/config/yp_sebo_form.php');
$ypsfSrc = preg_replace('/^<\?php\s*/', '', $ypsfSrc);
$ypsfSrc = preg_replace('/^\s*declare\(strict_types=1\);\s*$/m', '', $ypsfSrc);
$ypsfSrc = preg_replace('/^\s*require_once\b[^\n]*$/m', '', $ypsfSrc);
eval($ypsfSrc);
$degKayit = ypsf_yaz($db, [[
    'degisti' => true, 'id' => 1001, 'loading_record_id' => 101,
    'kasa_adeti' => 80, 'brut_kg' => 500.0, 'dara_kg' => 50.0, 'net_kg' => 450.0,
    'kasa_stok_id' => $KASA, 'palet_stok_id' => $PALET,
    'urun_cinsi' => 'DOMATES', 'urun_cesidi' => '', 'size' => '', 'depo' => 'Merkez Depo', 'islendi' => 0,
    'materials' => [
        ['material_id' => 50, 'quantity' => 2.0, 'total_dara_kg' => 0.0],
        ['material_id' => 51, 'quantity' => 1.0, 'total_dara_kg' => 0.0],
        ['material_id' => 53, 'quantity' => 1.0, 'total_dara_kg' => 0.0],
    ],
]]);
$pmSatir = [];
foreach ($db->query('SELECT material_id, stok_kart_id FROM pallet_materials WHERE loading_pallet_id = 1001')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $pmSatir[(int)$r['material_id']] = $r['stok_kart_id'] === null ? null : (int)$r['stok_kart_id'];
}
ok('ypsf_yaz: pallet_materials.stok_kart_id korundu/eşlendi (50→SAPKA, 51→ETIKET, 53→null)',
    $degKayit === [101] && ($pmSatir[50] ?? -1) === $SAPKA && ($pmSatir[51] ?? -1) === $ETIKET && array_key_exists(53, $pmSatir) && $pmSatir[53] === null,
    json_encode($pmSatir));

echo "\n$pass geçti, $fail kaldı\n";
exit($fail > 0 ? 1 : 0);
