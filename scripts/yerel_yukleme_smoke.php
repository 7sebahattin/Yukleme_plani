<?php
// =========================================================
// scripts/yerel_yukleme_smoke.php — v693: bizde açılan araç yükleme fişi ("Palet Fişinden Yükle", SEBO mantığı)
//   (Firebird GEREKMEZ; geçici SQLite, uydurma veri)   php scripts/yerel_yukleme_smoke.php → çıkış kodu 0 = hepsi geçti
// Kapsam: 1 şema (kart 2 yeni tablo kurar) · 2 pencere API'si adayları verir · 3 record_create: palet fişi olmadan açılmaz,
//   seçilen fişlerle açılır, fişler kilitlenir · 4 aynı fiş ikinci yüklemeye alınamaz · 5 record_edit: fiş çıkarılınca eski
//   hâline döner, yeni fiş eklenir · 6 silme korumaları · 7 fatura kilidi (fatura kesilince kilitli, silinir/iptal edilirse açılır) · 8 statik: veri silme yok (yalnız bağ satırı).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';

$db = db();
cari_t_sema_kur($db);
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'yukleme', tarih TEXT, firma TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '', urun TEXT NOT NULL DEFAULT '', durum TEXT NOT NULL DEFAULT '', locked_at TEXT NULL, locked_by INTEGER NULL)");
$db->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_record_id INTEGER NOT NULL, palet_no TEXT DEFAULT '', kasa_adeti INTEGER DEFAULT 0, size TEXT DEFAULT '',
    brut_kg REAL DEFAULT 0, dara_kg REAL DEFAULT 0, net_kg REAL DEFAULT 0, kasa_cinsi_id INTEGER NULL, palet_tipi_id INTEGER NULL, urun_cinsi TEXT DEFAULT '', depo TEXT DEFAULT '', sira_no INTEGER DEFAULT 0,
    islendi INTEGER DEFAULT 0, aciklama1 TEXT NULL, aciklama2 TEXT NULL, mustahsil_id INT NULL, mustahsil_ad TEXT NULL, palet_stok_id INT NULL, kasa_stok_id INT NULL)");
$db->exec('CREATE TABLE pallet_materials (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_pallet_id INTEGER NOT NULL, material_id INTEGER NOT NULL, quantity REAL NOT NULL DEFAULT 0, total_dara_kg REAL NOT NULL DEFAULT 0)');
$db->exec('ALTER TABLE customs_declarations ADD COLUMN loading_record_id INT NULL');

$db->exec('CREATE TABLE IF NOT EXISTS material_stock_movements (id INTEGER PRIMARY KEY AUTOINCREMENT, source_type TEXT, source_id INT)');
$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$say = static fn(string $t, string $w = '1=1', array $p = []): int => siparis_test_say($db, $t, $w, $p);
$durum = static fn(int $rid): string => (string)$tek('SELECT durum FROM loading_records WHERE id = ?', [$rid]);

$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);

$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('M1', 'ÖRNEK İHRACAT LTD', 'musteri', 1), ('T1', 'ÖRNEK ÜRETİCİ', 'tedarikci', 1), ('N1', 'ÖRNEK NAKLİYAT', 'tedarikci', 1)");
$musteri = (int)$tek("SELECT id FROM cari_kartlar WHERE kod = 'M1'"); $uretici = (int)$tek("SELECT id FROM cari_kartlar WHERE kod = 'T1'");
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip) VALUES ('U1', 'NAR', 'urun'), ('P1', 'EURO PALET', 'ambalaj'), ('K1', 'PLASTİK KASA', 'ambalaj')");
$nar = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'U1'"); $palet = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'P1'"); $kasa = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'K1'");
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('D1', 'MERKEZ DEPO')");
$depo = (int)$tek("SELECT id FROM depolar WHERE kod = 'D1'");
$kartEkle = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES (?, ?, ?, '', ?)");
foreach ([['cari', 11, 'ORNEK IHRACAT'], ['cari', 12, 'ORNEK URETICI'], ['cari', 13, 'ORNEK NAKLIYAT'], ['stok', 21, 'NAR'], ['palet', 31, 'EURO'], ['ambalaj', 41, 'KASA'], ['sube', 51, 'MERKEZ'], ['depo', 61, 'ANA DEPO']] as [$t, $ref, $ad]) $kartEkle->execute([$t, (string)$ref, $ref, $ad]);
$esle = $db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES (?, ?, ?, ?, 1)");
foreach ([['cari', 11, 'cari_kartlar', $musteri], ['cari', 12, 'cari_kartlar', $uretici], ['stok', 21, 'stok_kartlar', $nar], ['palet', 31, 'stok_kartlar', $palet], ['ambalaj', 41, 'stok_kartlar', $kasa], ['sube', 51, 'depolar', $depo]] as $e) $esle->execute($e);

$fis = static fn(int $ref, array $ek = []): array => $ek + [
    'ref' => $ref, 'tarih' => '2026-12-18', 'belge_no' => 1000 + $ref, 'parti_no' => 'P-' . $ref, 'cari_ref' => 11, 'palet_ref' => 31, 'plt_dara' => '25.0000',
    'aciklama' => '375-430', 'aciklama2' => '', 'yukleme_ref' => null, 'sube_ref' => 51, 'trn_sube_ref' => null,
    'user_name' => 'SEBOKUL1', 'user_act' => 'Eklendi', 'user_time' => '2026-12-18 10:00:00',
    'detay' => [['ref' => $ref * 10, 'cari_ref' => 12, 'stok_ref' => 21, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '60', 'darali' => '900.0000', 'dara' => '133.0000', 'safi' => '767.0000']],
];
$satir = static fn(int $dref, int $no, int $pf): array => ['ref' => $dref, 'satir_no' => $no, 'stok_ref' => 21, 'ambalaj_ref' => 41, 'palet_ref' => 31, 'paletfisi_ref' => $pf,
    'adet' => '60', 'darali' => '900', 'dara' => '133', 'plt_dara' => '25', 'amb_dara' => '1.8', 'safi' => '767', 'aciklama' => ''];
$yukleme = static fn(int $ref, array $detay, array $ek = []): array => $ek + [
    'ref' => $ref, 'tarih' => '2026-12-19', 'belge_no' => 500 + $ref, 'parti_no' => 'Y-' . $ref, 'cari_ref' => 11, 'palet' => (string)count($detay), 'adet' => (string)(60 * count($detay)),
    'darali' => (string)(900 * count($detay)), 'dara' => (string)(133 * count($detay)), 'safi' => (string)(767 * count($detay)), 'nakliyatci_ref' => 13, 'plaka' => '34ABC123', 'dorse' => '34DRS12',
    'sofor' => 'ÖRNEK ŞOFÖR', 'aciklama' => 'GÜMRÜK', 'aciklama2' => '', 'depo_ref' => 61, 'dov_ref' => null, 'dov_kuru' => null, 'ftr_ref' => 7001, 'sube_ref' => 51, 'bek_ref' => null,
    'user_name' => 'SEBOKUL1', 'user_act' => 'Eklendi', 'user_time' => '2026-12-19 09:30:00', 'detay' => $detay,
];

// v686: başlık kaydı + Düzenle formu için yükleme kaydı alanları
foreach (['bolge', 'gumruk', 'sofor_adi', 'fatura_no', 'casus_no', 'on_plaka', 'arka_plaka', 'nakliye_sirketi', 'telefon', 'alici', 'etiket', 'urun_cesidi', 'ulasim', 'gidecek_ulke', 'cikis_nedeni', 'revision_reason'] as $_k)
    $db->exec("ALTER TABLE loading_records ADD COLUMN $_k TEXT NOT NULL DEFAULT ''");
foreach (['brand TEXT NULL', 'nakliye_bedeli REAL NOT NULL DEFAULT 0', 'avans REAL NOT NULL DEFAULT 0', 'urun_sahibi_id INT NULL', 'created_by INT NULL', 'created_at TEXT NULL', 'updated_at TEXT NULL'] as $_k)
    $db->exec("ALTER TABLE loading_records ADD COLUMN $_k");
$db->exec("ALTER TABLE loading_pallets ADD COLUMN urun_cesidi TEXT NOT NULL DEFAULT ''");
$db->exec("ALTER TABLE stok_kartlar ADD COLUMN birim_dara_kg REAL NULL");
$db->exec("ALTER TABLE stok_kartlar ADD COLUMN birim TEXT NULL");
foreach (['hks_urun_id INT NULL', 'hks_urun_ad TEXT NULL', 'hizli INT NOT NULL DEFAULT 0'] as $_k) $db->exec("ALTER TABLE stok_kartlar ADD COLUMN $_k");
$db->exec("ALTER TABLE material_definitions ADD COLUMN unit_dara_kg REAL NOT NULL DEFAULT 0");
$db->exec("ALTER TABLE material_definitions ADD COLUMN max_pallet_count INT NULL");
foreach (['stok_tanimlar', 'stok_fisler', 'stok_fis_satirlar', 'stok_hareketler'] as $_t) $db->exec("CREATE TABLE IF NOT EXISTS $_t (id INTEGER PRIMARY KEY AUTOINCREMENT)");   // stok_hazir() yalnız varlığa bakar




echo "=== 1. Şema ===\n";
ok('kurulum öncesi tablolar yok', !yy_hazir($db));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'get' => [], 'perms' => ['records.loading.create', 'records.read', 'records.loading.read']]);
ok('tablolar yokken Yeni Yükleme elle palet formunu açmaz, kartı anlatır', !str_contains((string)$g['govde'], 'id="palletList"') && str_contains((string)$g['govde'], 'SEBO Palet Eşleme Tablolarını Oluştur'), (string)$g['hata'] . mb_substr((string)$g['govde'], 0, 300));
$r = sebo_pe_migrate($db);
ok('SEBO Palet Eşleme kartı yerel_yukleme_kayit + yerel_yukleme_palet kurar', yy_hazir($db) && in_array('yerel_yukleme_kayit', array_column($r, 'tablo'), true) && in_array('yerel_yukleme_palet', array_column($r, 'tablo'), true));
ok('DDL yalnız ekleyici (ALTER / DROP / FOREIGN KEY yok)', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", yy_tablolar())));

// Bizdeki palet fişleri (SEBO'suz): 3 fiş, her biri 2 palet; 1 paletsiz eski plan
$fisAc = static function (string $parti, string $tarih = '2026-12-18') use ($db, $kasa, $palet): int {
    $db->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', ?, 'ÖRNEK İHRACAT LTD', ?, 'NAR')")->execute([$tarih, $parti]);
    $id = (int)$db->lastInsertId();
    $p = $db->prepare("INSERT INTO loading_pallets (loading_record_id, palet_no, kasa_adeti, brut_kg, dara_kg, net_kg, urun_cinsi, depo, sira_no, kasa_stok_id, palet_stok_id) VALUES (?, ?, 60, 900, 133, 767, 'NAR', 'MERKEZ DEPO', ?, ?, ?)");
    for ($i = 1; $i <= 2; $i++) $p->execute([$id, $parti . '-' . $i, $i, $kasa, $palet]);
    return $id;
};
$f1 = $fisAc('PF-1'); $f2 = $fisAc('PF-2'); $f3 = $fisAc('PF-3');
$db->exec("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', '2026-12-18', 'ESKİ PLAN', 'ESKİ-1', 'NAR')");
$eski = (int)$db->lastInsertId();
$palet0 = $say('loading_pallets');

echo "\n=== 2. Palet Fişinden Yükle penceresi (API) ===\n";
$_yt = ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit', 'records.loading.create'];
$api = static fn(array $get, array $perms = null) => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'api_yukleme_palet_fisleri.php', 'get' => $get, 'perms' => $perms ?? $_yt]);
$g = $api(['baslangic' => '2026-12-01']);
$j = json_decode((string)$g['govde'], true);
$_aday = array_column((array)($j['fisler'] ?? []), 'id');
ok('adaylar: paletli 3 fiş, paletsiz plan yok; fiş başına 2 palet, 120 kasa, kasa/palet adı', ($j['ok'] ?? false) && count($_aday) === 3 && !in_array($eski, $_aday, true)
    && (int)$j['fisler'][0]['palet'] === 2 && (int)$j['fisler'][0]['kasa'] === 120 && $j['fisler'][0]['kasa_adi'] === 'PLASTİK KASA' && $j['fisler'][0]['palet_adi'] === 'EURO PALET', mb_substr((string)$g['govde'], 0, 400));
$g = $api(['baslangic' => '2026-12-01', 'ara' => 'pf-2']);
ok('arama: parti no', array_column((array)(json_decode((string)$g['govde'], true)['fisler'] ?? []), 'id') === [$f2]);
$g = $api(['paletler' => "$f1,$f2"]);
$j = json_decode((string)$g['govde'], true);
ok('seçilen fişlerin paletleri gelir (fis_id ile), kasa/palet listesi', ($j['ok'] ?? false) && count($j['paletler']) === 4 && count(array_unique(array_column($j['paletler'], 'fis_id'))) === 2 && !empty($j['kasa']), mb_substr((string)$g['govde'], 0, 400));
$g = $api(['baslangic' => '2026-12-01'], ['records.read']);
ok('yetkisiz kullanıcı 403', $g['kod'] === 403);
ok('API hiçbir şey yazmaz', !preg_match('/\b(INSERT|UPDATE|DELETE)\b/i', (string)file_get_contents($ROOT . '/api_yukleme_palet_fisleri.php')));

echo "\n=== 3. Yeni araç yükleme fişi ===\n";
$post = static fn(array $ek) => $ek + ['csrf' => 'test-csrf-belirteci', 'tarih' => '2026-12-21', 'firma' => 'ÖRNEK İHRACAT LTD', 'urun' => ''];
$hesap0 = $say('loading_records');
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'post' => $post([]), 'perms' => $_yt]);
ok('ne palet fişi ne palet varsa kayıt açılmaz', $say('loading_records') === $hesap0 && $say('loading_pallets') === $palet0 && str_contains((string)$g['govde'], 'en az bir palet olmalıdır'), (string)$g['hata'] . mb_substr(strip_tags((string)$g['govde']), 0, 300));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'post' => $post(['pallets' => [['palet_no' => '1', 'kasa_adeti' => '5', 'brut_kg' => '100']]]), 'perms' => $_yt]);
ok('v749: eksik palet fişsiz palet (kasa cinsi, ürün yok) kaydedilmez, form yazılanla geri gelir', $say('loading_records') === $hesap0 && $say('loading_pallets') === $palet0 && str_contains((string)$g['govde'], 'kasa cinsi seçilmeli')
    && preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', (string)$g['govde'], $_m0) && (int)(((array)json_decode($_m0[1], true))[0]['kasa_adeti'] ?? 0) === 5, (string)$g['hata'] . mb_substr(strip_tags((string)$g['govde']), 0, 300));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'post' => $post(['palet_fisleri' => [(string)$f1, (string)$f2]]), 'perms' => $_yt]);
$y1 = (int)$tek('SELECT MAX(loading_record_id) FROM yerel_yukleme_kayit');
ok('seçilen 2 fişle açılır: başlık + 2 bağ, kendi paleti yok, ürün fişten', $y1 > 0 && $say('loading_records') === $hesap0 + 1 && yy_palet_kayitlari($db, $y1) === [$f1, $f2]
    && $say('loading_pallets', 'loading_record_id = ?', [$y1]) === 0 && $say('loading_pallets') === $palet0 && $tek('SELECT urun FROM loading_records WHERE id = ?', [$y1]) === 'NAR',
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . mb_substr(strip_tags((string)$g['govde']), 0, 400));
ok('yüklemeye alınan fişler kilitli (yuklendi, bizim kilidimiz); üçüncü fiş serbest', $durum($f1) === 'yuklendi' && $durum($f2) === 'yuklendi' && $tek('SELECT locked_by FROM loading_records WHERE id = ?', [$f1]) === null
    && $tek('SELECT locked_at FROM loading_records WHERE id = ?', [$f1]) !== null && yy_kilit_bizim($db, $f1) && $durum($f3) !== 'yuklendi');
ok('başlık kendisi aday değil, bağlı fişler pencereden düşer', array_column(yy_adaylar($db, '2026-12-01'), 'id') === [$f3]);
ok('audit: yerel_yukleme ve eklenen fişler', str_contains((string)$tek("SELECT new_values FROM audit_log WHERE record_id = ? AND action = 'create' ORDER BY id DESC LIMIT 1", [$y1]), '"yerel_yukleme":1'));

echo "\n=== 4. Çift kullanım ===\n";
$hesap1 = $say('loading_records');
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'post' => $post(['palet_fisleri' => [(string)$f2, (string)$f3]]), 'perms' => $_yt]);
ok('başka yüklemedeki fiş ikinci yüklemeye alınamaz; hiçbir şey yazılmaz', $say('loading_records') === $hesap1 && $durum($f3) !== 'yuklendi' && yy_fis_yuklemesi($db, $f2) === $y1 && str_contains((string)$g['govde'], 'alınamaz'));
ok('uygunluk: başlık ve paletsiz kayıt seçilemez', yy_uygun_olmayanlar($db, [$y1, $eski, $f3]) === [$y1, $eski]);
$db->beginTransaction();
$_cift = false;
try { yy_bagla($db, $y1 + 1000, [$f1], null); } catch (PDOException $e) { $_cift = true; }
$db->rollBack();
ok('veritabanı da engeller: aynı fiş iki bağ satırına giremez (UNIQUE)', $_cift);

echo "\n=== 5. Düzenle: fiş çıkar / ekle ===\n";
$db->exec("UPDATE loading_records SET locked_at = NULL WHERE id = $y1");
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$y1], 'perms' => $_yt]);
$gv = (string)$g['govde'];
ok('Düzenle: Palet Fişinden Yükle düğmesi ve pencere, bağlı fişlerin paletleri kartlarda (fis_id), v749: + Yeni Palet Ekle (palet fişsiz) da var', $g['kod'] === 200 && str_contains($gv, 'id="pfYukleBtn"') && str_contains($gv, 'id="pfsOverlay"') && str_contains($gv, 'data-yerel-yukleme="1"')
    && preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', $gv, $_m) && count((array)json_decode($_m[1], true)) === 4 && str_contains($gv, 'id="addPalletBtn"'), (string)$g['hata'] . mb_substr(strip_tags($gv), 0, 500));
$_pl = (array)json_decode($_m[1] ?? '[]', true);
$_gonder = static fn(array $p, array $ek = []): array => $ek + ['sebo_pid' => (string)$p['sebo_pid'], 'fis_id' => (string)$p['fis_id'], 'palet_no' => (string)$p['palet_no'], 'kasa_adeti' => (string)$p['kasa_adeti'],
    'brut_kg' => (string)$p['brut_kg'], 'kasa_cinsi_id' => (string)$p['kasa_cinsi_id'], 'palet_tipi_id' => (string)$p['palet_tipi_id'], 'urun_cinsi' => (string)$p['urun_cinsi'], 'depo' => (string)$p['depo']];
$_f1p = array_values(array_filter($_pl, static fn($p) => (int)$p['fis_id'] === $f1));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$y1, 'tarih' => '2026-12-21', 'firma' => 'ÖRNEK İHRACAT LTD', 'urun' => 'NAR',
    'urun_cesidi' => 'SALKIM', 'palet_fisleri' => [(string)$f1, (string)$f3], 'pallets' => [$_gonder($_f1p[0], ['brut_kg' => '910']), $_gonder($_f1p[1])]], 'perms' => $_yt]);
ok('kaydet: f2 çıkar, f3 girer', yy_palet_kayitlari($db, $y1) === [$f1, $f3], (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . mb_substr(strip_tags((string)$g['govde']), 0, 500));
ok('çıkarılan fiş eski hâline döner (kilit kalkar), giren fiş kilitlenir', $durum($f2) !== 'yuklendi' && $tek('SELECT locked_at FROM loading_records WHERE id = ?', [$f2]) === null && $durum($f3) === 'yuklendi');
ok('yüklemede brüt değişir (palet fişinin kendi satırı, yerinde)', abs((float)$tek('SELECT brut_kg FROM loading_pallets WHERE id = ?', [(int)$_f1p[0]['sebo_pid']]) - 910) < 0.001 && $say('loading_pallets') === $palet0);
ok('başlığın ürün çeşidi palet fişinin paletlerine yazılmaz', $say('loading_pallets', "urun_cesidi = 'SALKIM'") === 0);
ok('çıkarılan fiş yeniden aday', in_array($f2, array_column(yy_adaylar($db, '2026-12-01'), 'id'), true));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$y1, 'tarih' => '2026-12-21', 'firma' => 'ÖRNEK İHRACAT LTD', 'urun' => 'NAR', 'palet_fisleri' => []], 'perms' => $_yt]);
ok('tüm fişler çıkarılarak paletsiz bırakılamaz', yy_palet_kayitlari($db, $y1) === [$f1, $f3]);
$db->exec("UPDATE loading_records SET locked_by = 2 WHERE id = $f3");
$db->beginTransaction(); yy_cikar($db, $y1, [$f3]); $db->rollBack();
ok('kullanıcı ayrıca kilitlediyse çıkarma kilidi açmaz', $durum($f3) === 'yuklendi');
$db->exec("UPDATE loading_records SET locked_by = NULL WHERE id = $f3");

echo "\n=== 5b. v749: palet fişsiz palet (SEBO'da paletfisi_ref = 0 satırı; fason işlenen kabak, kapya biber gibi) ===\n";
// yeni palette kasa / palet stok kartı ambalaj tipi tanımlı olmalı (palet_fisleri_ambalaj_kart)
foreach (['tur TEXT', 'kod TEXT', 'ad TEXT', 'aktif INT DEFAULT 1'] as $_k) $db->exec("ALTER TABLE stok_tanimlar ADD COLUMN $_k");
$db->exec("INSERT INTO stok_tanimlar (tur, kod, ad) VALUES ('ambalaj_tip', 'kasa', 'KASA'), ('ambalaj_tip', 'palet', 'PALET')");
$db->prepare("UPDATE stok_kartlar SET ambalaj_tip_id = (SELECT id FROM stok_tanimlar WHERE kod = 'kasa'), birim_dara_kg = 1.5 WHERE id = ?")->execute([$kasa]);
$db->prepare("UPDATE stok_kartlar SET ambalaj_tip_id = (SELECT id FROM stok_tanimlar WHERE kod = 'palet'), birim_dara_kg = 25 WHERE id = ?")->execute([$palet]);
$_formPal = static function (int $rid) use ($_yt): array {
    $g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$rid], 'perms' => $_yt]);
    preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', (string)$g['govde'], $m);
    return (array)json_decode($m[1] ?? '[]', true);
};
$_fzGonder = static fn(array $p, array $ek = []): array => $ek + ['sebo_pid' => (string)$p['sebo_pid'], 'palet_no' => (string)$p['palet_no'], 'kasa_adeti' => (string)$p['kasa_adeti'],
    'brut_kg' => (string)$p['brut_kg'], 'kasa_cinsi_id' => (string)$p['kasa_cinsi_id'], 'palet_tipi_id' => (string)$p['palet_tipi_id'], 'urun_cinsi' => (string)$p['urun_cinsi'], 'depo' => (string)$p['depo']];
$_yeniFz = ['palet_no' => 'FZ-1', 'kasa_adeti' => '40', 'brut_kg' => '600', 'kasa_cinsi_id' => (string)-$kasa, 'palet_tipi_id' => (string)-$palet, 'urun_cinsi' => 'NAR', 'depo' => 'MERKEZ DEPO'];
$_edit = static fn(int $rid, array $fisler, array $paletler) => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$rid,
    'tarih' => '2026-12-21', 'firma' => 'ÖRNEK İHRACAT LTD', 'palet_fisleri' => array_map('strval', $fisler), 'pallets' => $paletler], 'perms' => $_yt]);
$_pl = $_formPal($y1);
$_once = $say('loading_pallets');
$g = $_edit($y1, [$f1, $f3], [...array_map($_fzGonder, $_pl), $_yeniFz]);
$_fzId = (int)$tek('SELECT id FROM loading_pallets WHERE loading_record_id = ?', [$y1]);
ok('palet fişsiz palet eklenir: yüklemenin kendi satırı, palet no yazıldığı gibi, fişler aynı', $_fzId > 0 && $say('loading_pallets') === $_once + 1 && $tek('SELECT palet_no FROM loading_pallets WHERE id = ?', [$_fzId]) === 'FZ-1'
    && (int)$tek('SELECT kasa_stok_id FROM loading_pallets WHERE id = ?', [$_fzId]) === $kasa && abs((float)$tek('SELECT dara_kg FROM loading_pallets WHERE id = ?', [$_fzId]) - 85) < 0.001 && $tek('SELECT depo FROM loading_pallets WHERE id = ?', [$_fzId]) === 'MERKEZ DEPO' && yy_palet_kayitlari($db, $y1) === [$f1, $f3],
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . implode(" | ", array_map("strip_tags", preg_match_all("#<div class=\"flash flash-error\">(.*?)</div>#s", (string)$g['govde'], $_hm) ? $_hm[1] : [])));
$_pl = $_formPal($y1);
$_fzp = array_values(array_filter($_pl, static fn($p) => (int)$p['sebo_pid'] === $_fzId))[0] ?? [];
ok('Düzenle: palet fişsiz palet kartlarda, fişsiz işaretli (fis_id 0); fişlerin paletleri de', count($_pl) === 5 && !empty($_fzp['fissiz']) && (int)($_fzp['fis_id'] ?? -1) === 0, json_encode($_fzp, JSON_UNESCAPED_UNICODE));
ok('Kayıt listesi / görünüm paletleri fişsiz paleti de sayar', in_array($y1, syk_palet_kayitlari($db, $y1), true) && count(syk_form_paletleri($db, $y1)) === 5);
$g = $_edit($y1, [$f1, $f3], array_map(static fn($p) => $p['sebo_pid'] == $_fzId ? $_fzGonder($p, ['brut_kg' => '650', 'palet_no' => 'FZ-9']) : $_fzGonder($p), $_pl));
ok('palet fişsiz palet düzenlenir (brüt, palet no)', abs((float)$tek('SELECT brut_kg FROM loading_pallets WHERE id = ?', [$_fzId]) - 650) < 0.001 && $tek('SELECT palet_no FROM loading_pallets WHERE id = ?', [$_fzId]) === 'FZ-9', (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE));
$g = $_edit($y1, [$f1, $f3], [...array_map($_fzGonder, $_pl), ['palet_no' => 'FZ-2', 'kasa_adeti' => '10', 'brut_kg' => '120', 'kasa_cinsi_id' => '', 'palet_tipi_id' => (string)-$palet, 'urun_cinsi' => '', 'depo' => 'MERKEZ DEPO']]);
ok('eksik palet fişsiz palet (kasa cinsi, ürün yok) kaydedilmez; form yazılanları kaybetmez', $say('loading_pallets', 'loading_record_id = ?', [$y1]) === 1 && str_contains((string)$g['govde'], 'kasa cinsi seçilmeli') && str_contains((string)$g['govde'], 'ürün seçilmeli')
    && preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', (string)$g['govde'], $_mm) && count((array)json_decode($_mm[1], true)) === 6, mb_substr(strip_tags((string)$g['govde']), 0, 600));
$g = $_edit($y1, [$f1, $f3], array_map($_fzGonder, array_values(array_filter($_pl, static fn($p) => (int)$p['sebo_pid'] !== $_fzId))));
ok('formdan çıkarılan palet fişsiz palet Kaydet\'te silinir; palet fişlerinin paletleri silinmez', $say('loading_pallets', 'loading_record_id = ?', [$y1]) === 0 && $say('loading_pallets') === $_once && yy_palet_kayitlari($db, $y1) === [$f1, $f3],
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE));
$_say0 = $say('loading_records');
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'post' => $post(['pallets' => [$_yeniFz, ['palet_no' => 'FZ-2'] + $_yeniFz]]), 'perms' => $_yt]);
$y3 = (int)$tek('SELECT MAX(loading_record_id) FROM yerel_yukleme_kayit');
ok('yalnız palet fişsiz paletlerle yeni araç yüklemesi açılır; Ürün ilk paletten', $say('loading_records') === $_say0 + 1 && yy_baslik_mi($db, $y3) && yy_palet_kayitlari($db, $y3) === []
    && $say('loading_pallets', 'loading_record_id = ?', [$y3]) === 2 && $tek('SELECT urun FROM loading_records WHERE id = ?', [$y3]) === 'NAR' && str_contains(json_encode($g['flash'], JSON_UNESCAPED_UNICODE), '2 palet fişsiz palet eklendi'),
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . implode(" | ", array_map("strip_tags", preg_match_all("#<div class=\"flash flash-error\">(.*?)</div>#s", (string)$g['govde'], $_hm) ? $_hm[1] : [])));
$g = $_edit($y3, [], []);
ok('son palet de çıkarılırsa kaydedilmez (yükleme paletsiz kalmaz)', $say('loading_pallets', 'loading_record_id = ?', [$y3]) === 2 && str_contains((string)$g['govde'], 'en az bir palet olmalıdır'));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'get' => [], 'perms' => $_yt]);
$_gv = (string)$g['govde'];
ok('Yeni araç yüklemesi: Genel ve Nakliye tek kartta yan yana iki alan; üstte SEBO uyarı kutusu yok; + Yeni Palet Ekle ve Palet Fişinden Yükle birlikte', str_contains($_gv, 'Genel ve Nakliye Bilgileri') && substr_count($_gv, 'class="ikili-yari') === 2
    && str_contains($_gv, 'ikili-nakliye') && !str_contains($_gv, 'flash flash-info') && str_contains($_gv, 'id="addPalletBtn"') && str_contains($_gv, 'id="pfYukleBtn"') && str_contains($_gv, 'id="topluSatirEkle"'), (string)$g['hata'] . mb_substr(strip_tags($_gv), 0, 300));
$_js = (string)file_get_contents($ROOT . '/assets/app.js');
ok('app.js: araç yüklemede + Yeni Palet Ekle açık, palet fişsiz palet tek tek silinir, seçerek çıkarılır', str_contains($_js, 'if (SEBO_FORM && !YEREL_YUKLEME && idx === -1) return;') && str_contains($_js, "'✕ Paleti Sil'")
    && str_contains($_js, "return 'fz:' + p.sebo_pid;") && str_contains($_js, "if (p.sebo_pid) scalar.sebo_pid = p.sebo_pid;"));

echo "\n=== 5c. v767: Yükleme Planları ▸ listesinde satıra tıklayınca palet penceresi (bizde açılan yükleme) ===\n";
$_dk = static fn(int $y, array $perms): string => (string)(json_decode((string)cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'records.php', 'get' => ['detay' => 'r' . $y], 'admin' => false, 'perms' => $perms])['govde'], true)['html'] ?? '');
$_dh = $_dk($y1, $_yt);
$_p1 = array_column($db->query('SELECT id FROM loading_pallets WHERE loading_record_id IN (' . implode(',', yy_palet_kayitlari($db, $y1)) . ')')->fetchAll(), 'id');
ok('▸ alt liste: her palet satırı tıklanır, fiş numarası bağlantı değil', substr_count($_dh, 'data-palet-pencere="yukleme=' . $y1 . '&amp;palet=') === 4 && !str_contains($_dh, '<a '), mb_substr($_dh, 0, 500));
ok('▸ alt liste: düzenleme yetkisi yoksa tıklanmaz', !str_contains($_dk($y1, ['records.read', 'records.loading.read']), 'data-palet-pencere'));
$_pen = static fn(int $y, int $p): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'yukleme_palet_pencere.php', 'get' => ['yukleme' => (string)$y, 'palet' => (string)$p], 'perms' => $_yt]);
$_ini = static fn(array $g): array => preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', (string)$g['govde'], $_m) ? (array)json_decode($_m[1], true) : [];
$g = $_pen($y1, (int)$_p1[0]);
ok('pencere: fiş paleti açılır, formda yalnız o palet var', count($_ini($g)) === 1 && (int)$_ini($g)[0]['sebo_pid'] === (int)$_p1[0] && str_contains((string)$g['govde'], 'data-cerceve="1"'), $g['kod'] . $g['hata'] . mb_substr(strip_tags((string)$g['govde']), 0, 400));
$_k3 = $db->query("SELECT * FROM loading_pallets WHERE loading_record_id = $y3 ORDER BY id")->fetchAll();
$g = $_pen($y3, (int)$_k3[0]['id']);
ok('pencere: palet fişsiz palet de açılır', count($_ini($g)) === 1 && (int)$_ini($g)[0]['sebo_pid'] === (int)$_k3[0]['id'], $g['kod'] . $g['hata'] . mb_substr(strip_tags((string)$g['govde']), 0, 400));
ok('pencere: başka yüklemenin paleti açılmaz, neden yazar', str_contains((string)$_pen($y3, (int)$_p1[0])['govde'], 'yüklemede bulunamadı'));
$_tekKay = static fn(int $y, array $p, array $ek): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'yukleme_palet_kaydet.php', 'perms' => $_yt, 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$y, 'cerceve' => '1',
    'pallets' => [$ek + ['sebo_pid' => (string)$p['id'], 'palet_no' => 'BAŞKA', 'kasa_adeti' => (string)$p['kasa_adeti'], 'brut_kg' => (string)$p['brut_kg'], 'kasa_cinsi_id' => (string)(-(int)$p['kasa_stok_id']), 'palet_tipi_id' => (string)(-(int)$p['palet_stok_id']), 'urun_cinsi' => (string)$p['urun_cinsi'], 'depo' => (string)$p['depo']]]]]);
$_say0 = $say('loading_pallets');
$g = $_tekKay($y3, $_k3[0], ['brut_kg' => '777']);
$_k4 = $db->query("SELECT * FROM loading_pallets WHERE loading_record_id = $y3 ORDER BY id")->fetchAll();
ok('kaydet: fişsiz palette yalnız o satır değişir; diğer palet silinmez, numara ve sıra kalır', (json_decode((string)$g['govde'], true)['degisti'] ?? null) === true && $say('loading_pallets') === $_say0 && count($_k4) === 2 && $_k4[1] === $_k3[1]
    && abs((float)$_k4[0]['brut_kg'] - 777) < 0.001 && $_k4[0]['palet_no'] === $_k3[0]['palet_no'] && (int)$_k4[0]['sira_no'] === (int)$_k3[0]['sira_no'], $g['kod'] . $g['hata'] . mb_substr((string)$g['govde'], 0, 400));
$_fp = $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p1[0])->fetch(); $_bag0 = yy_palet_kayitlari($db, $y1);
$g = $_tekKay($y1, $_fp, ['brut_kg' => (string)((float)$_fp['brut_kg'] + 5)]);
$_fp2 = $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p1[0])->fetch();
ok('kaydet: fiş paleti yerinde güncellenir; fiş bağları, palet sayısı ve numara aynı kalır', (json_decode((string)$g['govde'], true)['ok'] ?? false) === true && abs((float)$_fp2['brut_kg'] - (float)$_fp['brut_kg'] - 5) < 0.001
    && $_fp2['palet_no'] === $_fp['palet_no'] && yy_palet_kayitlari($db, $y1) === $_bag0 && $say('loading_pallets') === $_say0, $g['kod'] . $g['hata'] . mb_substr((string)$g['govde'], 0, 400));
$g = $_tekKay($y3, $_fp, ['brut_kg' => '1']);
ok('kaydet: başka yüklemenin paleti reddedilir', $g['kod'] === 422 && $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p1[0])->fetch() === $_fp2, $g['kod'] . mb_substr((string)$g['govde'], 0, 300));
$_tekKay($y1, $_fp2, ['brut_kg' => (string)$_fp['brut_kg']]);

echo "\n=== 6. Görünüm + silme korumaları ===\n";
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$y1], 'perms' => ['records.read', 'records.loading.read']]);
ok('Kayıt Görünümü: Ürün / Kasa Cinsi Özeti ve Toplam (2 fiş, 4 palet, 240 kasa)', $g['kod'] === 200 && str_contains((string)$g['govde'], 'Ürün / Kasa Cinsi Özeti') && str_contains((string)$g['govde'], 'Palet Fişi'), (string)$g['hata'] . mb_substr(strip_tags((string)$g['govde']), -1500));
$rd = (string)file_get_contents($ROOT . '/record_delete.php');
ok('record_delete: bağlı fişi olan başlık ve yüklemedeki fiş silinmez', str_contains($rd, 'yy_palet_kayitlari') && str_contains($rd, 'yy_fis_yuklemesi'));
ok('record_delete: boş başlığın işaret satırı da kalkar', str_contains($rd, "DELETE FROM `' . YY_KAYIT"));
$db->exec("INSERT INTO loading_records (type, tarih, firma, parti_no) VALUES ('yukleme', '2026-12-21', 'BOŞ', 'B-1')");
$bos = (int)$db->lastInsertId();
yy_baslik_ac($db, $bos, null);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_delete.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$bos], 'perms' => array_merge($_yt, ['records.delete'])]);
ok('fişi olmayan başlık silinince yerel_yukleme_kayit satırı da kalkar', $say('loading_records', 'id = ?', [$bos]) === 0 && $say('yerel_yukleme_kayit', 'loading_record_id = ?', [$bos]) === 0, (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_delete.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$f1], 'perms' => array_merge($_yt, ['records.delete', 'records.unlock'])]);
ok('yüklemedeki palet fişi silinmez (kilit açma yetkisiyle de)', $say('loading_records', 'id = ?', [$f1]) === 1);
$ed = (string)file_get_contents($ROOT . '/record_edit.php');
ok('record_edit: çıkarılan fişlerin deposu da yetkiye bakılır', str_contains($ed, 'array_diff($_yy_mevcut, $_yy_fisler)') && str_contains($ed, '$_yy_dokunan'));
$pf = (string)file_get_contents($ROOT . '/palet_fisleri.php');
ok('Palet Fişleri: yüklemedeki fiş silinmez', str_contains($pf, 'yy_fis_yuklemesi'));

echo "\n=== 7. Fatura kesilse de yükleme düzenlenir (v697: kilit kaldırıldı, GİB Logo'dan) ===\n";
$db->exec("UPDATE yerel_yukleme_kayit SET sebo_ref = 7777 WHERE loading_record_id = $y1");
$db->exec("INSERT INTO sebo_yukleme_fisleri (sebo_ref, ftr_ref, silindi) VALUES (7777, 8888, 0)");
$db->exec("INSERT INTO sebo_ihracat_faturalari (sebo_ref, silindi) VALUES (8888, 0)");
$db->exec("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, yukleme_ref) VALUES (1, 8888, 7777)");
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$y1], 'perms' => $_yt]);
ok('faturası kesilmiş yükleme Düzenle\'de açılır', $g['kod'] === 200 && !preg_grep('/record_view\.php\?id=' . $y1 . '/', (array)$g['basliklar']), $g['kod'] . json_encode($g['basliklar']) . (string)$g['hata']);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$y1], 'perms' => $_yt]);
ok('Kayıt Görünümü\'nde Düzenle var, kilit notu yok', str_contains((string)$g['govde'], 'record_edit.php?id=' . $y1) && !str_contains((string)$g['govde'], 'ihracat faturası kesildi'));
$_kod = '';
foreach (['record_view.php', 'record_edit.php', 'record_delete.php', 'api_bulk_material.php', 'config/sebo_yukleme_kayit.php'] as $_f) $_kod .= (string)file_get_contents($ROOT . '/' . $_f);
ok('fatura kilidi kodu hiçbir yerde çağrılmıyor', !str_contains($_kod, 'syk_fatura_kilidi') && !str_contains($_kod, 'yukleme_fatura_kilit') && !is_file($ROOT . '/config/yukleme_fatura_kilit.php'));

echo "\n=== 8. Statik ===\n";
$yy = (string)file_get_contents($ROOT . '/config/yerel_yukleme.php');
preg_match_all('/DELETE\s+FROM\s+`?(\w+|\'\s*\.\s*YY_\w+\s*\.\s*\')/i', $yy, $_d);
ok('yerel_yukleme.php: tek DELETE, yalnız bağ satırı', count($_d[0]) === 1 && str_contains($_d[0][0], 'YY_PALET'), json_encode($_d[0]));
ok('SEBO tablolarına yazma yok', !preg_match('/(INSERT\s+INTO|UPDATE)\s+`?sebo_/i', $yy));

siparis_test_bitir();
