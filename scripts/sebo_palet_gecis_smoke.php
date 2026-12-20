<?php
// =========================================================
// scripts/sebo_palet_gecis_smoke.php — SEBO palet eşlemesi öncesi TEMİZ GEÇİŞ + ilk yükleme ekranı (geçici SQLite, uydurma veri)
//   php scripts/sebo_palet_gecis_smoke.php → çıkış kodu 0 = hepsi geçti
// Kapsam: önizleme hiçbir şey silmez · HKS'ye gönderilmiş / OGL'ye bağlı beyanname ve yükleme kaydı korunur · engeller (yedek yok/eski,
//   eşleştirici açık, SEBO verisi var, yanlış onay) · çalıştırma doğru satırları siler + audit · ekran: sekme yalnız yönetici, önizleme,
//   POST onaysız reddedilir, onaylı çalışır, "Eşlemeyi aç" ilk yüklemeyi yapar · statik: şema/Firebird yok, stok fişi silinmez (iptal).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/sebo_palet_gecis.php';

$db = db();
cari_t_sema_kur($db);
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
sebo_pe_migrate($db);
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'yukleme', tarih TEXT, firma TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '', urun TEXT NOT NULL DEFAULT '', durum TEXT NOT NULL DEFAULT '', locked_at TEXT NULL)");
$db->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_record_id INTEGER NOT NULL, palet_no TEXT DEFAULT '', kasa_adeti INTEGER DEFAULT 0, size TEXT DEFAULT '',
    brut_kg REAL DEFAULT 0, dara_kg REAL DEFAULT 0, net_kg REAL DEFAULT 0, kasa_cinsi_id INTEGER NULL, palet_tipi_id INTEGER NULL, urun_cinsi TEXT DEFAULT '', depo TEXT DEFAULT '', sira_no INTEGER DEFAULT 0,
    islendi INTEGER DEFAULT 0, aciklama1 TEXT NULL, aciklama2 TEXT NULL, mustahsil_id INT NULL, mustahsil_ad TEXT NULL, palet_stok_id INT NULL, kasa_stok_id INT NULL)");
$db->exec('CREATE TABLE pallet_materials (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_pallet_id INTEGER NOT NULL, material_id INTEGER NOT NULL, quantity REAL NOT NULL DEFAULT 0, total_dara_kg REAL NOT NULL DEFAULT 0)');
$db->exec('ALTER TABLE customs_declarations ADD COLUMN loading_record_id INT NULL'); // test şeması (SQLite)
$db->exec('CREATE TABLE customs_declaration_items (id INTEGER PRIMARY KEY AUTOINCREMENT, declaration_id INT NOT NULL, sira INT NOT NULL DEFAULT 1)');
$db->exec("CREATE TABLE beyan_hks_bildirim (id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT NOT NULL, durum TEXT NOT NULL DEFAULT 'taslak')");
$db->exec("CREATE TABLE siparis_beyan (id INTEGER PRIMARY KEY AUTOINCREMENT, sevkiyat_id INT NOT NULL, beyan_id INT NOT NULL, durum TEXT NOT NULL DEFAULT 'aktif')");
$db->exec("CREATE TABLE kantar_fisleri (id INTEGER PRIMARY KEY AUTOINCREMENT, fis_no TEXT DEFAULT '', giris_tarih TEXT DEFAULT '')");
$db->exec('CREATE TABLE kantar_gruplar (id INTEGER PRIMARY KEY AUTOINCREMENT, fis_id INT NOT NULL)');
$db->exec('CREATE TABLE kantar_kasa_palet_satir (id INTEGER PRIMARY KEY AUTOINCREMENT, fis_id INT NOT NULL)');
$db->exec("CREATE TABLE material_stock_movements (id INTEGER PRIMARY KEY AUTOINCREMENT, movement_date TEXT, movement_type TEXT DEFAULT 'giris', quantity REAL DEFAULT 0, source_type TEXT NOT NULL DEFAULT '', source_id INT NULL)");
$db->exec("CREATE TABLE stok_fisler (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT NOT NULL, durum TEXT NOT NULL DEFAULT 'gecerli', kaynak_modul TEXT NULL, kaynak_id INT NULL)");
$db->exec("CREATE TABLE database_backups (id INTEGER PRIMARY KEY AUTOINCREMENT, backup_date TEXT, filename TEXT NOT NULL, file_path TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'success', created_at TEXT NOT NULL)");
$db->exec("CREATE TABLE hks_gonderilenler_ornek (id INTEGER PRIMARY KEY)");   // korunan tablo örneği: araç ona dokunmaz

$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$say = static fn(string $t, string $w = '1=1', array $p = []): int => siparis_test_say($db, $t, $w, $p);
$ekle = static function (string $sql, array $p = []) use ($db): int { $db->prepare($sql)->execute($p); return (int)$db->lastInsertId(); };

// Örnek veri: 4 yükleme kaydı; 3 beyanname (biri HKS'ye gönderilmiş, biri OGL'ye bağlı, biri test); kantar, malzeme, stok giriş
$r1 = $ekle("INSERT INTO loading_records (tarih, firma) VALUES ('2026-09-10', 'ESKİ TEST')");
$r2 = $ekle("INSERT INTO loading_records (tarih, firma) VALUES ('2026-11-05', 'HKS BAĞLI')");
$r3 = $ekle("INSERT INTO loading_records (tarih, firma) VALUES ('2026-11-06', 'OGL BAĞLI')");
$r4 = $ekle("INSERT INTO loading_records (tarih, firma) VALUES ('2026-11-07', 'TEST BEYANLI')");
$pal = [];
foreach ([$r1, $r2, $r3, $r4] as $r) { $pal[$r] = $ekle('INSERT INTO loading_pallets (loading_record_id, kasa_adeti) VALUES (?, 60)', [$r]); $ekle('INSERT INTO pallet_materials (loading_pallet_id, material_id, quantity) VALUES (?, 1, 2)', [$pal[$r]]); }
foreach ([$r1, $r2, $r3, $r4] as $r) $ekle("INSERT INTO material_stock_movements (movement_date, movement_type, source_type, source_id) VALUES ('2026-11-01', 'kullanim', 'loading', ?)", [$r]);
$ekle("INSERT INTO material_stock_movements (movement_date, movement_type, source_type) VALUES ('2026-10-01', 'giris', '')");
$bHks = $ekle("INSERT INTO customs_declarations (status, loading_record_id) VALUES ('beyan_acildi', ?)", [$r2]);
$bOgl = $ekle("INSERT INTO customs_declarations (status, loading_record_id) VALUES ('beyan_acildi', ?)", [$r3]);
$bTest = $ekle("INSERT INTO customs_declarations (status, loading_record_id) VALUES ('beyan_acildi', ?)", [$r4]);
$ekle("INSERT INTO beyan_hks_bildirim (beyan_id, durum) VALUES (?, 'gonderildi')", [$bHks]);
$ekle("INSERT INTO beyan_hks_bildirim (beyan_id, durum) VALUES (?, 'taslak')", [$bTest]);
$ekle("INSERT INTO siparis_beyan (sevkiyat_id, beyan_id, durum) VALUES (7, ?, 'aktif')", [$bOgl]);
$ekle("INSERT INTO siparis_beyan (sevkiyat_id, beyan_id, durum) VALUES (8, ?, 'kaldirildi')", [$bTest]);
foreach ([$bHks, $bOgl, $bTest] as $b) $ekle('INSERT INTO customs_declaration_items (declaration_id) VALUES (?)', [$b]);
$k1 = $ekle("INSERT INTO kantar_fisleri (fis_no) VALUES ('K1')"); $ekle('INSERT INTO kantar_gruplar (fis_id) VALUES (?)', [$k1]); $ekle('INSERT INTO kantar_kasa_palet_satir (fis_id) VALUES (?)', [$k1]);
$ekle("INSERT INTO stok_fisler (tur) VALUES ('giris')"); $ekle("INSERT INTO stok_fisler (tur, kaynak_modul) VALUES ('giris', 'fatura')"); $ekle("INSERT INTO stok_fisler (tur) VALUES ('cikis')");
$ekle('INSERT INTO hks_gonderilenler_ornek (id) VALUES (1)');
$hepsi = ['beyanname', 'palet', 'mal_kabul', 'malzeme_stok'];

echo "=== 1. Önizleme ===\n";
$on = sebo_gecis_onizle($db, $hepsi);
ok('önizleme: 1 beyanname, kalemi ve HKS taslağı silinir', ($on['silinecek']['customs_declarations'] ?? 0) === 1 && ($on['silinecek']['customs_declaration_items'] ?? 0) === 1 && ($on['silinecek']['beyan_hks_bildirim'] ?? 0) === 1, json_encode($on['silinecek']));
ok('önizleme: 2 yükleme kaydı + 2 palet + 2 palet malzemesi silinir', ($on['silinecek']['loading_records'] ?? 0) === 2 && ($on['silinecek']['loading_pallets'] ?? 0) === 2 && ($on['silinecek']['pallet_materials'] ?? 0) === 2);
ok('önizleme: kantar fişi + grubu + kasa/palet satırı', ($on['silinecek']['kantar_fisleri'] ?? 0) === 1 && ($on['silinecek']['kantar_gruplar'] ?? 0) === 1 && ($on['silinecek']['kantar_kasa_palet_satir'] ?? 0) === 1);
ok('önizleme: malzeme hareketi 3 (2 silinen kaydınki + 1 elle)', ($on['silinecek']['material_stock_movements'] ?? 0) === 3);
ok('önizleme: korunanlar HKS 1, OGL 1, yükleme kaydı 2', ($on['korunacak']["HKS'ye gönderilmiş beyanname"] ?? 0) === 1 && ($on['korunacak']['OGL sevkiyatına bağlı beyanname'] ?? 0) === 1 && ($on['korunacak']['Korunan beyannamelerin yükleme kaydı'] ?? 0) === 2);
ok('önizleme: stok giriş seçilmedi → iptal yok', $on['iptal'] === []);
$on2 = sebo_gecis_onizle($db, ['stok_giris']);
ok('stok giriş seçilince yalnız kaynaksız giriş fişi iptal listesinde (faturadan gelen ve çıkış hariç)', ($on2['iptal']['stok_fisler (giriş)'] ?? 0) === 1 && $on2['silinecek'] === []);
ok('önizleme hiçbir şey silmedi', $say('loading_records') === 4 && $say('customs_declarations') === 3 && $say('kantar_fisleri') === 1);

echo "\n=== 2. Engeller ===\n";
ok('yedek yokken engel', (bool)array_filter($on['engel'], fn($e) => str_contains($e, 'yedeği yok')));
$ekle("INSERT INTO database_backups (filename, created_at) VALUES ('eski.sql.gz', ?)", [date('Y-m-d H:i:s', time() - 13 * 3600)]);
ok('yedek 12 saatten eskiyse engel', !sebo_gecis_yedek_taze($db));
$ekle("INSERT INTO database_backups (filename, status, created_at) VALUES ('bozuk.sql.gz', 'failed', ?)", [date('Y-m-d H:i:s')]);
ok('başarısız yedek sayılmaz', !sebo_gecis_yedek_taze($db));
$ekle("INSERT INTO database_backups (filename, created_at) VALUES ('taze.sql.gz', ?)", [date('Y-m-d H:i:s', time() - 600)]);
ok('taze yedekle engel kalkar', sebo_gecis_yedek_taze($db) && sebo_gecis_onizle($db, $hepsi)['engel'] === []);
ok('hiç grup seçilmezse engel', (bool)sebo_gecis_onizle($db, [])['engel']);
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
ok('eşleştirici açıkken engel', (bool)array_filter(sebo_gecis_onizle($db, $hepsi)['engel'], fn($e) => str_contains($e, 'eşleştiricisi açık')));
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
$ekle("INSERT INTO sebo_palet_bag (sebo_ref, loading_record_id, durum, created_at) VALUES (999, ?, 'eslesti', ?)", [$r1, date('Y-m-d H:i:s')]);
ok('SEBO\'dan yüklenmiş kayıt varken engel', (bool)array_filter(sebo_gecis_onizle($db, $hepsi)['engel'], fn($e) => str_contains($e, 'yüklenmiş')));
$db->exec('DELETE FROM sebo_palet_bag');
$kfis = $ekle("INSERT INTO stok_fisler (tur, kaynak_modul, kaynak_id) VALUES ('giris', 'kantar', ?)", [$k1]);
$e = sebo_gecis_onizle($db, $hepsi)['engel'];
ok('mal kabul silinirken ona bağlı geçerli stok giriş fişi varsa engel (Stok giriş grubu seçilmemiş)', (bool)array_filter($e, fn($x) => str_contains($x, 'bağlı 1 geçerli stok giriş')));
ok('Stok giriş grubu da seçilince bu engel kalkar', !array_filter(sebo_gecis_onizle($db, array_merge($hepsi, ['stok_giris']))['engel'], fn($x) => str_contains($x, 'stok giriş fişi var')));
$db->prepare("UPDATE stok_fisler SET durum = 'iptal' WHERE id = ?")->execute([$kfis]);
$imza = sebo_gecis_onizle($db, $hepsi)['imza'];
$r = sebo_gecis_calistir($db, $hepsi, 'TEMİZ GEÇİŞ', 1, 'yanlis-imza');
ok('önizleme imzası tutmazsa çalışmaz', !$r['ok'] && str_contains((string)$r['hata'], 'yeniden Önizle') && $say('loading_records') === 4);
$r = sebo_gecis_calistir($db, $hepsi, 'evet', 1, $imza);
ok('yanlış onayla çalışmaz, hiçbir şey silinmez', !$r['ok'] && str_contains((string)$r['hata'], 'TEMİZ GEÇİŞ') && $say('loading_records') === 4);

echo "\n=== 3. Çalıştırma ===\n";
$r = sebo_gecis_calistir($db, $hepsi, 'temiz geçiş', 1, $imza);
ok('küçük harfle yazılan onay kabul (TR büyük harf)', $r['ok'] === true, (string)($r['hata'] ?? ''));
ok('test beyannamesi, kalemi ve taslağı silindi', $say('customs_declarations', 'id = ?', [$bTest]) === 0 && $say('customs_declaration_items', 'declaration_id = ?', [$bTest]) === 0 && $say('beyan_hks_bildirim', 'beyan_id = ?', [$bTest]) === 0);
ok('HKS\'ye gönderilmiş ve OGL bağlı beyannameler duruyor (bildirim ve OGL bağı dahil)', $say('customs_declarations') === 2 && $say('beyan_hks_bildirim', "durum = 'gonderildi'") === 1 && $say('siparis_beyan') === 2);
ok('korunan beyannamelerin yükleme kayıtları paletleriyle duruyor', $say('loading_records') === 2 && $say('loading_records', 'id IN (?, ?)', [$r2, $r3]) === 2 && $say('loading_pallets') === 2 && $say('pallet_materials') === 2);
ok('korunan kayıtların malzeme hareketleri duruyor, diğerleri silindi', $say('material_stock_movements') === 2 && $say('material_stock_movements', "source_type = 'loading' AND source_id IN (?, ?)", [$r2, $r3]) === 2);
ok('kantar fişi ve bağlı satırları silindi', $say('kantar_fisleri') === 0 && $say('kantar_gruplar') === 0 && $say('kantar_kasa_palet_satir') === 0);
ok('stok fişlerine ve diğer tablolara dokunulmadı', $say('stok_fisler', "durum = 'gecerli'") === 3 && $say('hks_gonderilenler_ornek') === 1 && $say('database_backups') === 3);
ok('audit: sebo_temiz_gecis kaydı (gruplar, silinen sayılar, yedek adı)', $say('audit_log', "action = 'sebo_temiz_gecis'") === 1
    && str_contains((string)$tek("SELECT new_values FROM audit_log WHERE action = 'sebo_temiz_gecis'"), 'taze.sql.gz'));
ok('ikinci çalıştırma: silinecek bir şey kalmadı', sebo_gecis_onizle($db, $hepsi)['silinecek'] === []);

echo "\n=== 4. Ekran (SEBO Eşleme › Palet geçişi) ===\n";
$CSRF = 'test-csrf-belirteci';
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['sekme' => 'palet_gecis']]);
ok('yönetici: sekme açılır, durum + temiz geçiş + ilk yükleme kartları', $g['hata'] === null && str_contains($g['govde'], '1 · Temiz geçiş') && str_contains($g['govde'], 'ilk yükleme')
    && str_contains($g['govde'], 'Eşlemeyi aç ve ilk yüklemeyi başlat') && str_contains($g['govde'], 'KAPALI'), (string)$g['hata'] . mb_substr(strip_tags($g['govde']), 0, 300));
ok('stok giriş varsayılan seçili değil', !preg_match('/value="stok_giris" checked/', $g['govde']) && preg_match('/value="palet" checked/', $g['govde']) === 1);
$db->prepare("INSERT INTO loading_records (tarih, firma) VALUES ('2026-11-09', 'YENİ TEST')")->execute();
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['sekme' => 'palet_gecis', 'g' => ['palet']]]);
ok('önizleme tablosu + onay kutusu + çalıştır düğmesi', str_contains($g['govde'], 'Silinir') && str_contains($g['govde'], 'Korunur') && str_contains($g['govde'], 'name="onay"') && str_contains($g['govde'], 'Temiz geçişi çalıştır'));
ok('ilk yükleme kartı SEBO dışı kayıt uyarısı verir', str_contains($g['govde'], 'önce temiz geçişi yapın'));
$n = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit'], 'get' => ['sekme' => 'palet_gecis']]);
ok('yönetici olmayan: sekme yok (Özet\'e düşer)', !str_contains($n['govde'], 'Temiz geçiş') && !str_contains($n['govde'], 'Palet geçişi'));
$n = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit'], 'post' => ['islem' => 'palet_gecis', 'g' => ['palet'], 'onay' => 'TEMİZ GEÇİŞ', 'csrf' => $CSRF]]);
$nj = json_encode([$n['kod'], $n['hata'], $n['flash']], JSON_UNESCAPED_UNICODE);
ok('yönetici olmayan: temiz geçiş POST reddedilir, hiçbir şey silinmez', ((int)$n['kod'] === 403 || str_contains((string)$nj, 'forbidden') || str_contains((string)$nj, 'Yalnız yönetici')) && $say('loading_records') === 3, (string)$nj);
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_gecis', 'g' => ['palet'], 'onay' => '', 'csrf' => $CSRF]]);
ok('onaysız POST reddedilir', str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'Temiz geçiş yapılmadı') && $say('loading_records') === 3);
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_gecis', 'g' => ['palet'], 'onay' => 'TEMİZ GEÇİŞ', 'imza' => 'eski', 'csrf' => $CSRF]]);
ok('imzasız/eski imzalı POST reddedilir', str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'yeniden Önizle') && $say('loading_records') === 3);
ok('önizleme formu imzayı taşır', str_contains($g['govde'], 'name="imza" value="' . sebo_gecis_onizle($db, ['palet'])['imza'] . '"'));
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_gecis', 'g' => ['palet'], 'onay' => 'TEMİZ GEÇİŞ', 'imza' => sebo_gecis_onizle($db, ['palet'])['imza'], 'csrf' => $CSRF]]);
ok('onaylı POST: yeni test kaydı silindi, korunanlar duruyor', str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'Temiz geçiş tamam') && $say('loading_records') === 2, json_encode($p['flash'], JSON_UNESCAPED_UNICODE));

// İlk yükleme: kartlar + SEBO fişi
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('M1', 'ÖRNEK İHRACAT LTD', 'musteri', 1)");
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip) VALUES ('U1', 'NAR', 'urun')");
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('D1', 'MERKEZ DEPO')");
foreach ([['cari', 11, 'cari_kartlar', 'M1', 'cari_kartlar'], ['stok', 21, 'stok_kartlar', 'U1', 'stok_kartlar'], ['sube', 51, 'depolar', 'D1', 'depolar']] as [$t, $ref, $tab, $kod, $_]) {
    $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES (?, ?, ?, '', ?)")->execute([$t, (string)$ref, $ref, $kod]);
    $db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES (?, ?, ?, ?, 1)")->execute([$t, (string)$ref, $tab, (int)$tek("SELECT id FROM $tab WHERE kod = ?", [$kod])]);
}
sebo_kopru_palet($db, ['satirlar' => [['ref' => 7, 'tarih' => '2026-12-18', 'belge_no' => 70, 'parti_no' => 'P7', 'cari_ref' => 11, 'palet_ref' => null, 'plt_dara' => '25', 'aciklama' => '', 'aciklama2' => '',
    'yukleme_ref' => null, 'sube_ref' => 51, 'trn_sube_ref' => null, 'user_name' => 'X', 'user_act' => 'Eklendi', 'user_time' => '2026-12-18 10:00:00',
    'detay' => [['ref' => 71, 'cari_ref' => null, 'stok_ref' => 21, 'ambalaj_ref' => null, 'amb_dara' => '0', 'adet' => '10', 'darali' => '100', 'dara' => '10', 'safi' => '90']]]]]);
ok('eşleme kapalıyken ayna yazıldı ama Palet Fişleri\'ne gelmedi', $say('sebo_palet_fisleri') === 1 && $say('sebo_palet_bag') === 0);
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_esleme_ac', 'csrf' => $CSRF]]);
ok('Eşlemeyi aç: anahtar açıldı, bekleyen fiş işlendi (1 eşleşti)', sebo_pe_acik($db) && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 7') === 'eslesti'
    && str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), '1 eşleşti'), json_encode($p['flash'], JSON_UNESCAPED_UNICODE));
ok('audit: sebo_esleme_ac', $say('audit_log', "action = 'sebo_esleme_ac'") === 1);
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['sekme' => 'palet_gecis', 'g' => ['palet']]]);
ok('açıkken: durum AÇIK, Toplu eşle + Eşlemeyi kapat, temiz geçiş engelli', str_contains($g['govde'], 'AÇIK') && str_contains($g['govde'], 'Toplu eşle') && str_contains($g['govde'], 'Eşlemeyi kapat')
    && str_contains($g['govde'], 'eşleştiricisi açık') && !str_contains($g['govde'], 'Temiz geçişi çalıştır'));
cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_esleme_kapat', 'csrf' => $CSRF]]);
ok('Eşlemeyi kapat: anahtar kapandı, kayıtlar duruyor', !sebo_pe_acik($db) && $say('sebo_palet_bag', "durum = 'eslesti'") === 1);
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_gecis', 'g' => ['palet'], 'onay' => 'TEMİZ GEÇİŞ', 'csrf' => $CSRF]]);
ok('SEBO verisi geldikten sonra temiz geçiş reddedilir', str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'yüklenmiş') && $say('sebo_palet_bag', 'loading_record_id IS NOT NULL') === 1);

echo "\n=== 4b. Eşleşmeyen fişler: eksik kart listesi, öneriyi onayla → fiş hemen açılır ===\n";
cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_esleme_ac', 'csrf' => $CSRF]]);
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip) VALUES ('U9', 'KAYISI', 'urun')");
$kayisi = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'U9'");
$db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, kullanim_say) VALUES ('stok', '29', 29, 'K29', 'KAYISI', 1)")->execute();
sebo_kopru_palet($db, ['satirlar' => [['ref' => 8, 'tarih' => '2026-12-18', 'belge_no' => 80, 'parti_no' => 'P8', 'cari_ref' => 11, 'palet_ref' => null, 'plt_dara' => '25', 'aciklama' => '', 'aciklama2' => '',
    'yukleme_ref' => null, 'sube_ref' => 51, 'trn_sube_ref' => null, 'user_name' => 'X', 'user_act' => 'Eklendi', 'user_time' => '2026-12-18 10:00:00',
    'detay' => [['ref' => 81, 'cari_ref' => null, 'stok_ref' => 29, 'ambalaj_ref' => null, 'amb_dara' => '0', 'adet' => '10', 'darali' => '100', 'dara' => '10', 'safi' => '90']]]]]);
ok('kartı eşlenmemiş fiş eşleşmedi', $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 8') === 'eslesmedi');
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['sekme' => 'palet_gecis']]);
ok('Palet geçişi: Eşleşmeyen fişler kartı, eksik kart KAYISI, öneri + Öneriyi onayla + Elle eşle + fiş listesi', $g['hata'] === null && str_contains($g['govde'], '3 · Eşleşmeyen fişler')
    && str_contains($g['govde'], 'KAYISI') && str_contains($g['govde'], 'Öneriyi onayla') && str_contains($g['govde'], 'name="don" value="palet_gecis"') && str_contains($g['govde'], 'Elle eşle')
    && str_contains($g['govde'], 'Fiş listesi') && str_contains($g['govde'], 'Otomatik eşleme önizlemesi'), (string)$g['hata']);
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'esle', 'tur' => 'stok', 'anahtar' => '29', 'yerel_id' => (string)$kayisi, 'don' => 'palet_gecis', 'csrf' => $CSRF]]);
$fl = (string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE);
ok('Öneriyi onayla: kart eşlendi, bekleyen fiş hemen açıldı, bildirimde yazılı', $tek("SELECT yerel_id FROM sebo_esleme WHERE tur = 'stok' AND sebo_anahtar = '29'") == $kayisi
    && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 8') === 'eslesti' && str_contains($fl, '1 palet fişi yeniden denendi: 1 eşleşti'), $fl);
ok('Palet geçişi sekmesine döner', str_contains(implode("\n", $p['basliklar'] ?? []), 'sekme=palet_gecis'), json_encode($p['basliklar'] ?? null));
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['sekme' => 'palet_gecis']]);
ok('liste boşaldı', str_contains($g['govde'], 'Kart eşlemesi bekleyen fiş yok'));
cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'palet_esleme_kapat', 'csrf' => $CSRF]]);

echo "\n=== 5. Statik ===\n";
$kod = (string)file_get_contents($ROOT . '/config/sebo_palet_gecis.php');
ok('şema değiştirmez (CREATE/ALTER/DROP/TRUNCATE yok)', !preg_match('/\b(CREATE|ALTER|DROP|TRUNCATE)\s+TABLE\b/i', $kod));
ok('Firebird\'e bağlanmaz', !preg_match('/ibase_|fbird_|IHRACATPALET\b/i', $kod));
ok('stok fişleri silinmez, stok modülünün iptaliyle iptal edilir', !preg_match('/DELETE FROM `?stok_/i', $kod) && str_contains($kod, 'stok_fis_iptal('));
$kay = (string)file_get_contents($ROOT . '/sebo_esleme_kaydet.php');
ok('personel takibi ve diğer korunan tablolara silme kod düzeyinde engelli', str_contains($kod, 'SEBO_GECIS_KORUNAN_DESEN') && preg_match(SEBO_GECIS_KORUNAN_DESEN, 'daily_work_sessions') === 1
    && preg_match(SEBO_GECIS_KORUNAN_DESEN, 'pdks_kartlar') === 1 && preg_match(SEBO_GECIS_KORUNAN_DESEN, 'puantaj_giris_gunler') === 1 && preg_match(SEBO_GECIS_KORUNAN_DESEN, 'loading_records') === 0);
ok('silinen tabloların hiçbiri korunan desene uymuyor', (function () use ($kod): bool { preg_match_all('/\$sil\(\'([a-z_]+)\'/', $kod, $m); return count($m[1]) >= 8 && !array_filter($m[1], fn($t) => preg_match(SEBO_GECIS_KORUNAN_DESEN, $t)); })());
ok('ekranda dokunulmayan veri listesi (personel takibi dahil)', in_array('Personel takibi (PDKS, puantaj, işçi takip)', sebo_gecis_korunan_veri(), true));
ok('uç: palet işlemleri yalnız yönetici (sebo_kopru_yonet_can)', substr_count($kay, "if (!sebo_kopru_yonet_can()) forbidden('Yalnız yönetici.');") >= 3);

siparis_test_bitir();
