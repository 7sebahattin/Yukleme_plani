<?php
// =========================================================
// scripts/yukleme_sebo_esitle_v742_smoke.php — v742: Yükleme Planı (araç yükleme fişi) SEBO ile eşitlendi
//   (Firebird GEREKMEZ; geçici SQLite, uydurma veri)   php scripts/yukleme_sebo_esitle_v742_smoke.php → çıkış kodu 0 = hepsi geçti
// Kapsam: 1 form: SEBO'da olmayan 10 alan, Toplu Raporla ve Raporlandı özeti yok; Seçilenleri / Tümünü Çıkar, sütun süzgeçleri,
//   Toplu Düzenle SEBO satırı (Palet Fişi … Net) · 2 yeni fiş bu alanlar olmadan açılır, Ürün fişten · 3 ESKİ KAYIT: açıp kaydedince
//   10 alan, paletlerin Size / Depo / Cinsi ve Raporlandı işareti aynen kalır; formdan boş GÖNDERİLEN alan yine boş yazılır
//   · 4 eski (SEBO'suz) form değişmedi · 5 SEBO başlığında Döviz / Kur ve Bek.Ref yok, Fatura Ref var · 6 statik (JS).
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





sebo_pe_migrate($db);
$fisAc = static function (string $parti) use ($db, $kasa, $palet): int {
    $db->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', '2026-12-18', 'ÖRNEK İHRACAT LTD', ?, 'NAR')")->execute([$parti]);
    $id = (int)$db->lastInsertId();
    $p = $db->prepare("INSERT INTO loading_pallets (loading_record_id, palet_no, kasa_adeti, brut_kg, dara_kg, net_kg, urun_cinsi, depo, sira_no, kasa_stok_id, palet_stok_id) VALUES (?, ?, 60, 900, 133, 767, 'NAR', 'MERKEZ DEPO', ?, ?, ?)");
    for ($i = 1; $i <= 2; $i++) $p->execute([$id, $parti . '-' . $i, $i, $kasa, $palet]);
    return $id;
};
$f1 = $fisAc('PF-1'); $f2 = $fisAc('PF-2');
$db->exec("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', '2026-12-18', 'ESKİ PLAN', 'ESKİ-1', 'NAR')");
$eski = (int)$db->lastInsertId();
$_yt = ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit', 'records.loading.create'];
const ON_ALAN = ['bolge', 'alici', 'urun', 'urun_cesidi', 'urun_sahibi_id', 'brand', 'gumruk', 'casus_no', 'ulasim', 'gidecek_ulke'];
const KALAN_ALAN = ['firma', 'parti_no', 'tarih', 'depo_varsayilan', 'etiket', 'nakliye_sirketi', 'sofor_adi', 'telefon', 'on_plaka', 'arka_plaka'];
$alanVar = static fn(string $html, string $ad): bool => (bool)preg_match('/name="' . preg_quote($ad, '/') . '"/', $html);

echo "=== 1. Yeni araç yükleme formu ===\n";
ok('alan listesi config ile aynı (10 alan)', YY_FORMDA_OLMAYAN_ALANLAR === ON_ALAN);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'get' => [], 'perms' => $_yt]);
$gv = (string)$g['govde'];
ok('form açılır (araç yükleme)', $g['kod'] === 200 && str_contains($gv, 'data-yerel-yukleme="1"') && str_contains($gv, 'data-arac-yukleme="1"'), (string)$g['hata'] . mb_substr(strip_tags($gv), 0, 300));
$_yok = array_values(array_filter(ON_ALAN, static fn($a) => $alanVar($gv, $a)));
ok('SEBO\'da olmayan 10 alan formda yok', $_yok === [], json_encode($_yok));
$_eksik = array_values(array_filter(KALAN_ALAN, static fn($a) => !$alanVar($gv, $a)));
ok('SEBO\'da olan Genel + Nakliye alanları duruyor', $_eksik === [], json_encode($_eksik));
ok('Marka kolonu uyarısı ve Ürün Sahibi seçimi yok', !str_contains($gv, 'id="urunSahibiSel"') && !str_contains($gv, 'loading_records.brand'));
ok('Toplu Raporla düğmesi ve Raporlandı özeti yok', !str_contains($gv, 'topluIsleBtn') && !str_contains($gv, 'Toplu Raporla') && !str_contains($gv, 'islendiOzetWrap'));
ok('Seçilenleri Çıkar (başta kapalı) ve Tümünü Çıkar düğmeleri var', (bool)preg_match('/id="seciliCikarBtn" disabled/', $gv) && str_contains($gv, 'id="tumunuCikarBtn"'));
preg_match('#<table class="toplu-tablo">.*?</thead>#s', $gv, $_t);
$_th = array_map(static fn($x) => trim(strip_tags($x)), preg_match_all('#<th[^>]*>(.*?)</th>#s', $_t[0] ?? '', $_m) ? $_m[1] : []);
ok('Toplu Düzenle sütunları SEBO satırı gibi', $_th === ['#', 'Palet Fişi', 'Ürün', 'Kasa Cinsi', 'Palet Tipi', 'Kasa Adeti', 'Brüt KG', 'Dara', 'Net', ''], json_encode($_th, JSON_UNESCAPED_UNICODE));
preg_match('#<tr class="pfs-suz-satir" id="pfsSuzSatir">(.*?)</tr>#s', $gv, $_s);
ok('Palet Fişinden Yükle: her sütunun altında süz kutusu (12) ve temizle', preg_match_all('/data-pfs-suz="(\d+)"/', $_s[1] ?? '', $_sm) === 12 && $_sm[1] === array_map('strval', range(1, 12)) && str_contains($_s[1] ?? '', 'id="pfsSuzTemizle"'));
ok('süz kutuları başlık sırasıyla etiketli (mobil kart görünümü için)', str_contains($_s[1] ?? '', 'data-label="Belge No"') && str_contains($_s[1] ?? '', 'data-label="Depo"'));

echo "\n=== 2. Yeni fiş bu alanlar olmadan açılır ===\n";
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'tarih' => '2026-12-21', 'firma' => 'ÖRNEK İHRACAT LTD', 'parti_no' => 'Y-1',
    'sofor_adi' => 'ÖRNEK ŞOFÖR', 'palet_fisleri' => [(string)$f1]], 'perms' => $_yt]);
$y1 = (int)$tek('SELECT MAX(loading_record_id) FROM yerel_yukleme_kayit');
$r = $db->query("SELECT * FROM loading_records WHERE id = $y1")->fetch(PDO::FETCH_ASSOC) ?: [];
ok('kayıt açılır; Ürün ilk palet fişinden (zorunluluğa takılmaz)', $y1 > 0 && ($r['urun'] ?? '') === 'NAR' && ($r['sofor_adi'] ?? '') === 'ÖRNEK ŞOFÖR', (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . mb_substr(strip_tags((string)$g['govde']), 0, 400));
ok('formda olmayan alanlar boş (Marka / Ürün Sahibi NULL)', ($r['bolge'] ?? 'x') === '' && ($r['alici'] ?? 'x') === '' && ($r['casus_no'] ?? 'x') === '' && ($r['brand'] ?? null) === null && ($r['urun_sahibi_id'] ?? null) === null, json_encode($r, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Eski kayıt: açıp kaydedince veri korunur ===\n";
// v742 öncesi açılmış gibi: 10 alan dolu (beyan eşleştirme / eski form yazmış), paletlerde Size, Cinsi, başka depo ve Raporlandı işareti
$db->exec("INSERT INTO material_definitions (type, name, is_active) VALUES ('firma', 'ÖRNEK SAHİP', 1)");
$sahip = (int)$db->lastInsertId();
$db->exec("INSERT INTO material_definitions (type, name, is_active) VALUES ('marka', 'ASYA', 1)");
$eskiDeger = ['bolge' => 'EGE', 'alici' => 'ÖRNEK ALICI GMBH', 'urun' => 'NAR', 'urun_cesidi' => 'HİCAZ', 'urun_sahibi_id' => $sahip, 'brand' => 'ASYA',
    'gumruk' => 'MERSİN', 'casus_no' => 'C-77', 'ulasim' => 'KARAYOLU', 'gidecek_ulke' => 'ALMANYA'];
$db->prepare('UPDATE loading_records SET ' . implode(', ', array_map(static fn($k) => "$k = ?", array_keys($eskiDeger))) . ', locked_at = NULL WHERE id = ?')->execute([...array_values($eskiDeger), $y1]);
$db->exec("UPDATE loading_pallets SET size = '6-7', urun_cesidi = 'HİCAZ', depo = 'YAN DEPO', islendi = 1 WHERE loading_record_id = $f1");
$_paletOnce = $db->query("SELECT id, size, urun_cesidi, depo, islendi FROM loading_pallets WHERE loading_record_id = $f1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$y1], 'perms' => $_yt]);
$gv = (string)$g['govde'];
ok('Düzenle formunda da 10 alan, Toplu Raporla ve Raporlandı özeti yok', $g['kod'] === 200 && !array_filter(ON_ALAN, static fn($a) => $alanVar($gv, $a)) && !str_contains($gv, 'topluIsleBtn') && !str_contains($gv, 'islendiOzetWrap'), (string)$g['hata'] . mb_substr(strip_tags($gv), 0, 300));
preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', $gv, $_m);
$_pl = (array)json_decode($_m[1] ?? '[]', true);
ok('kartlara paletin Size, Cinsi, Depo ve Raporlandı değeri gelir (JS aynen geri gönderir)', count($_pl) === 2 && $_pl[0]['size'] === '6-7' && $_pl[0]['urun_cesidi'] === 'HİCAZ' && $_pl[0]['depo'] === 'YAN DEPO' && $_pl[0]['islendi'] === true, mb_substr($_m[1] ?? '', 0, 300));
// Form ne gönderiyorsa o: yalnız görünen başlık alanları + kartların gizli palet alanları (app.js generateHiddenInputs)
$_gonder = static fn(array $p, array $ek = []): array => $ek + ['sebo_pid' => (string)$p['sebo_pid'], 'palet_no' => (string)$p['palet_no'], 'kasa_adeti' => (string)$p['kasa_adeti'],
    'brut_kg' => (string)$p['brut_kg'], 'kasa_cinsi_id' => (string)$p['kasa_cinsi_id'], 'palet_tipi_id' => (string)$p['palet_tipi_id'], 'urun_cinsi' => (string)$p['urun_cinsi'],
    'urun_cesidi' => (string)$p['urun_cesidi'], 'size' => (string)$p['size'], 'depo' => (string)$p['depo'], 'islendi' => $p['islendi'] ? '1' : '0'];
$_post = ['csrf' => 'test-csrf-belirteci', 'id' => (string)$y1, 'tarih' => '2026-12-22', 'firma' => 'ÖRNEK İHRACAT LTD', 'parti_no' => 'Y-1', 'depo_varsayilan' => '', 'etiket' => 'YENİ NOT',
    'nakliye_sirketi' => '', 'sofor_adi' => 'BAŞKA ŞOFÖR', 'telefon' => '', 'on_plaka' => '34ABC123', 'arka_plaka' => '', 'palet_fisleri' => [(string)$f1],
    'pallets' => [$_gonder($_pl[0], ['brut_kg' => '905']), $_gonder($_pl[1])]];
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => $_post, 'perms' => $_yt]);
$r = $db->query("SELECT * FROM loading_records WHERE id = $y1")->fetch(PDO::FETCH_ASSOC) ?: [];
ok('görünen alanlar yazılır (tarih, not, şoför, plaka)', ($r['tarih'] ?? '') === '2026-12-22' && ($r['etiket'] ?? '') === 'YENİ NOT' && ($r['sofor_adi'] ?? '') === 'BAŞKA ŞOFÖR' && ($r['on_plaka'] ?? '') === '34ABC123',
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . mb_substr(strip_tags((string)$g['govde']), 0, 400));
$_degisen = [];
foreach ($eskiDeger as $k => $v) if ((string)($r[$k] ?? '') !== (string)$v) $_degisen[$k] = $r[$k] ?? null;
ok('formda olmayan 10 alan kayıttaki değeriyle kalır', $_degisen === [], json_encode($_degisen, JSON_UNESCAPED_UNICODE));
$_paletSonra = $db->query("SELECT id, size, urun_cesidi, depo, islendi FROM loading_pallets WHERE loading_record_id = $f1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
ok('paletlerin Size, Cinsi, Depo ve Raporlandı işareti değişmez', $_paletSonra == $_paletOnce, json_encode([$_paletOnce, $_paletSonra], JSON_UNESCAPED_UNICODE));
ok('paletin brütü yerinde güncellenir', abs((float)$tek('SELECT brut_kg FROM loading_pallets WHERE id = ?', [(int)$_pl[0]['sebo_pid']]) - 905) < 0.001);
// Alan formdan GELİRSE (boş da olsa) her zamanki gibi yazılır — "gelmedi" ile "boş gönderildi" karışmaz
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['alici' => '', 'gumruk' => 'İZMİR'] + $_post, 'perms' => $_yt]);
$r = $db->query("SELECT * FROM loading_records WHERE id = $y1")->fetch(PDO::FETCH_ASSOC) ?: [];
ok('gönderilen alan yazılır (boş Alıcı boş, Gümrük yeni), gönderilmeyenler kalır', ($r['alici'] ?? 'x') === '' && ($r['gumruk'] ?? '') === 'İZMİR' && ($r['casus_no'] ?? '') === 'C-77' && (int)($r['urun_sahibi_id'] ?? 0) === $sahip && ($r['brand'] ?? '') === 'ASYA',
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . json_encode($r, JSON_UNESCAPED_UNICODE));
// Eski fişte Ürün boşsa yine ilk palet fişinden dolar (zorunluluğa takılmaz)
$db->exec("UPDATE loading_records SET urun = '' WHERE id = $y1");
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => $_post, 'perms' => $_yt]);
ok('Ürün boş eski fiş kaydedilir, Ürün palet fişinden', $tek('SELECT urun FROM loading_records WHERE id = ?', [$y1]) === 'NAR', (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE));

// v744 (yeni fişin paletleri sunucuda fişten gelir; formdaki eski kartlar gönderilmez): Ürün formda yok → her kayıtta yüklü ilk palet fişinden yeniden alınır (fişler başka ürünle değişince eski ürün kalmaz)
ok('v744: Ürün formdan gönderilmiyor', !array_key_exists('urun', $_post));
$f3 = $fisAc('PF-3'); $db->exec("UPDATE loading_records SET urun = 'LİMON' WHERE id = $f3");
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['palet_fisleri' => [(string)$f3], 'pallets' => []] + $_post, 'perms' => $_yt]);
ok('v744: fiş LİMON fişiyle değişince başlıktaki Ürün LİMON olur', yy_palet_kayitlari($db, $y1) === [$f3] && $tek('SELECT urun FROM loading_records WHERE id = ?', [$y1]) === 'LİMON',
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . ' urun=' . $tek('SELECT urun FROM loading_records WHERE id = ?', [$y1]));
$f4 = $fisAc('PF-4'); $db->exec("UPDATE loading_records SET urun = '' WHERE id = $f4");
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['palet_fisleri' => [(string)$f4], 'pallets' => []] + $_post, 'perms' => $_yt]);
ok('v744: fişte ürün boşsa kayıttaki Ürün kalır', yy_palet_kayitlari($db, $y1) === [$f4] && $tek('SELECT urun FROM loading_records WHERE id = ?', [$y1]) === 'LİMON',
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE));
ok('v744: 10 alanın ötekileri yine kalır', $tek('SELECT casus_no FROM loading_records WHERE id = ?', [$y1]) === 'C-77' && $tek('SELECT alici FROM loading_records WHERE id = ?', [$y1]) === '');

// İkinci fiş eklenir (palet_pencere / yukleme_sebo_esitle_v742_smoke.js bu kaydı kartlarıyla açar: 2 fiş, 4 palet)
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['palet_fisleri' => [(string)$f1, (string)$f2]] + $_post, 'perms' => $_yt]);
ok('ikinci palet fişi eklenir; 10 alan yine kalır, Ürün yeniden NAR', yy_palet_kayitlari($db, $y1) === [$f1, $f2] && $tek('SELECT casus_no FROM loading_records WHERE id = ?', [$y1]) === 'C-77' && $tek('SELECT urun FROM loading_records WHERE id = ?', [$y1]) === 'NAR' && $y1 === 4,
    (string)$g['hata'] . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . " y1=$y1");

echo "\n=== 4. Eski (SEBO'suz) form değişmedi ===\n";
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$eski], 'perms' => $_yt]);
$gv = (string)$g['govde'];
ok('eski kayıtta 10 alan, Toplu Raporla ve Raporlandı özeti duruyor; çıkarma düğmeleri yok', $g['kod'] === 200 && !array_filter(ON_ALAN, static fn($a) => !$alanVar($gv, $a))
    && str_contains($gv, 'id="topluIsleBtn"') && str_contains($gv, 'id="islendiOzetWrap"') && !str_contains($gv, 'seciliCikarBtn') && !str_contains($gv, 'data-arac-yukleme') && str_contains($gv, '<th>Size</th>'),
    (string)$g['hata'] . mb_substr(strip_tags($gv), 0, 300));
$fm = (string)file_get_contents($ROOT . '/_form.php');
ok('çıkma formu: değişiklikler yalnız araç yükleme bayrağına bağlı ($_form_yerel / $_form_arac)', str_contains($fm, '$_form_arac    = $_form_yerel || $form_syk;') && !str_contains($fm, '$form_is_cikma && $_form_yerel'));

echo "\n=== 5. SEBO araç yüklemesi başlığı ===\n";
require_once $ROOT . '/config/yp_baslik_kart.php';
ob_start();
ypsf_baslik_kartlari(['firma' => 'ÖRNEK İHRACAT LTD', 'tarih' => '2026-12-19', 'parti_no' => 'Y-1'], ['belge_no' => 501, 'ftr_ref' => 0, 'dov_ref' => 3, 'dov_kuru' => 36.5, 'bek_ref' => 9, 'cari_kod' => 'M1'], false, null);
$bk = (string)ob_get_clean();
ok('Döviz / Kur ve Bek.Ref yok; Fatura Ref, Belge No, Firma Kodu var', !str_contains($bk, 'Döviz') && !str_contains($bk, 'Bek.Ref') && !str_contains($bk, 'data-sebo-alan="bek_ref"')
    && str_contains($bk, 'Fatura Ref') && str_contains($bk, 'data-sebo-alan="ftr_ref"') && str_contains($bk, 'Belge No') && str_contains($bk, 'Firma Kodu'), mb_substr(strip_tags($bk), 0, 400));

echo "\n=== 6. Statik (app.js) ===\n";
$js = (string)file_get_contents($ROOT . '/assets/app.js');
ok('ARAC_YUKLEME bayrağı yalnız SEBO formunda', str_contains($js, "const ARAC_YUKLEME = SEBO_FORM && formEl.dataset.aracYukleme === '1';"));
ok('kart ✓ yalnız araç yükleme dışında; işaret ?. ile bağlanır (öğe yoksa hata yok)', str_contains($js, "card.querySelector('[data-isle]')?.addEventListener") && str_contains($js, 'const _done = !ARAC_YUKLEME && !!p.islendi;'));
ok('Raporlandı değeri gizli alanla aynen geri gider', str_contains($js, 'islendi: p.islendi ? 1 : 0,'));
ok('toplu çıkarma fiş fiş, onay sorulur, veri silinmez (yalnız kartlardan düşer)', str_contains($js, 'function fisleriCikar(fisler)') && str_contains($js, 'yüklemeden çıkarılsın mı? ${ek.join(\' \')}') && str_contains($js, "Kaydet'e basınca fişler Palet Fişleri'nde yeniden boşa düşer.")
    && str_contains($js, 'Yüklemede hiç palet kalmayacak.') && str_contains($js, "Palet fişsiz paletler Kaydet'e basınca silinir."));
ok('Toplu Düzenle: gizlenen hücreler satırda kalır (Size / Depo / Cinsi geri gider)', str_contains($js, '[psTd, sizeTd, depTd, cesitTd].forEach(td => {') && str_contains($js, "tr.append(noTd, fisTd, urunTd2, kcTd, ptTd, kaTd, brutTd, daraTd, netTd, silTd, psTd, sizeTd, depTd, cesitTd);"));
ok('palet penceresi: araç yüklemede Depo gizli, paletin deposu kalır', str_contains($js, "depo:          (ARAC_YUKLEME && prev) ? (prev.depo || '') : pmDepo.value.trim(),"));
ok('Tümünü seç yalnız süzgeçle görünen satırları işaretler', str_contains($js, "pfsGovde?.querySelectorAll('tr:not([hidden]) input.pfs-cb')"));
ok('süzgeç liste her yüklendiğinde yeniden uygulanır', str_contains($js, "window.tabloKartEtiketle(pfsGovde.closest('table'));\n            pfsSuz();"));

siparis_test_bitir();
