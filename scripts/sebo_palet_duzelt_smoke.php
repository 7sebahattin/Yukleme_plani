<?php
// =========================================================
// scripts/sebo_palet_duzelt_smoke.php — Palet Fişleri düzeltme / silme → SEBO farkı (config/sebo_palet_duzelt_core.php)
//   (Firebird GEREKMEZ; geçici SQLite, uydurma veri)   php scripts/sebo_palet_duzelt_smoke.php → çıkış kodu 0 = hepsi geçti
// Kapsam: 1 SEBO satır hesabı · 2 fark yoksa yük yok · 3 başlık/satır farkları (yalnız değişen alan, eski + yeni) · 4 kart değişimi
//   (birincil eşleme, SEBO kartının darası) · 5 çok satırlı fişte dara dağıtımı · 6 reddedilenler · 7 iptal · 8 statik: hiçbir yere yazmaz.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/sebo_palet_duzelt_core.php';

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

$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
sebo_pe_migrate($db);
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

$db->exec("INSERT INTO stok_kartlar (kod, ad, tip) VALUES ('U2', 'ÜZÜM', 'urun'), ('U3', 'LİMON', 'urun'), ('K2', 'KARTON KASA', 'ambalaj'), ('P2', 'AĞIR PALET', 'ambalaj')");
$stokId = static fn(string $kod): int => (int)$tek('SELECT id FROM stok_kartlar WHERE kod = ?', [$kod]);
foreach ([['stok', 22, 'UZUM'], ['ambalaj', 42, 'KARTON'], ['ambalaj', 43, 'KASA ESKI'], ['palet', 32, 'AGIR']] as [$t, $ref, $ad]) $kartEkle->execute([$t, (string)$ref, $ref, $ad]);
foreach ([['stok', 22, 'stok_kartlar', $stokId('U2')], ['ambalaj', 42, 'stok_kartlar', $stokId('K2')], ['palet', 32, 'stok_kartlar', $stokId('P2')], ['kullanici', 'SEBOKUL1', 'users', 1]] as $e) $esle->execute($e);
$db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('ambalaj', '43', 'stok_kartlar', ?, 0)")->execute([$kasa]);   // aynı kasaya bağlı ikinci SEBO kartı
$db->exec("UPDATE sebo_kartlar SET agirlik = 0.5 WHERE tur = 'ambalaj' AND sebo_anahtar = '42'");
$db->exec("UPDATE sebo_kartlar SET agirlik = 30 WHERE tur = 'palet' AND sebo_anahtar = '32'");

sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
$satirD = static fn(int $dref, array $ek = []): array => $ek + ['ref' => $dref, 'cari_ref' => 12, 'stok_ref' => 21, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '60', 'darali' => '900.0000', 'dara' => '133.0000', 'safi' => '767.0000'];
sebo_kopru_palet($db, ['satirlar' => [
    $fis(101), $fis(102), $fis(103, ['yukleme_ref' => 900]), $fis(104, ['detay' => [$satirD(1040, ['ambalaj_ref' => 43])]]),
    $fis(105, ['detay' => [$satirD(1050, ['adet' => '30', 'darali' => '300', 'dara' => '61', 'safi' => '239']), $satirD(1051, ['stok_ref' => 22, 'adet' => '60', 'darali' => '600', 'dara' => '125', 'safi' => '475'])]]),
    $fis(106, ['parti_no' => 'p-kucuk']),
]]);
$rid = static fn(int $ref): int => (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = ?', [$ref]);
$kayit = static function (int $ref, string $set, array $p = []) use ($db, $rid): void { $db->prepare("UPDATE loading_records SET $set WHERE id = ?")->execute([...$p, $rid($ref)]); };
$palSatir = static function (int $dref, string $set, array $p = []) use ($db): void { $db->prepare("UPDATE loading_pallets SET $set WHERE id = (SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_detay_ref = ?)")->execute([...$p, $dref]); };
$red = static function (callable $f, string $parca): bool { try { $f(); return false; } catch (InvalidArgumentException $e) { return str_contains($e->getMessage(), $parca); } };
$fark = static fn(int $ref, int $uid = 1): ?array => sebo_pd_fark($db, $ref, $uid);

echo "=== 1. SEBO satır hesabı ===\n";
ok('tek satır: 60 × 1,8 + 25 = 133', sebo_pd_hesapla([['adet' => 60, 'darali' => 900.0, 'amb_dara' => 1.8]], 25.0) === [['dara' => 133, 'safi' => 767]]);
ok('palet darası daralıya oranla dağılır (30 kg: 10 + 20)', sebo_pd_hesapla([['adet' => 10, 'darali' => 300.0, 'amb_dara' => 1.0], ['adet' => 20, 'darali' => 600.0, 'amb_dara' => 1.0]], 30.0) === [['dara' => 20, 'safi' => 280], ['dara' => 40, 'safi' => 560]]);
ok('palet darası 0 → dağıtım yok', sebo_pd_hesapla([['adet' => 10, 'darali' => 100.0, 'amb_dara' => 1.0]], 0.0) === [['dara' => 10, 'safi' => 90]]);

echo "\n=== 2. Fark yok ===\n";
ok('6 fiş bizde açıldı', $rid(101) > 0 && $rid(106) > 0);
ok('REF kayıttan bulunur; bağsız kayıt null', sebo_pd_ref($db, $rid(101)) === 101 && sebo_pd_ref($db, 99999) === null);
ok('değişmeyen fiş → null', $fark(101) === null);
ok('aynı karta bağlı ikinci (birincil olmayan) SEBO kasası değişmiş SAYILMAZ', $fark(104) === null);
$kayit(106, "parti_no = 'P-KUCUK'");
ok('yalnız büyük/küçük harf farkı değişiklik değildir', $fark(106) === null);

echo "\n=== 3. Başlık ve satır farkı ===\n";
$kayit(101, "parti_no = 'YENİ-1', tarih = '2026-12-20'");
$palSatir(1010, "aciklama2 = 'NOT'");
$y = $fark(101);
ok('yalnız değişen başlık alanları, eski + yeni', $y['degisen'] === ['tarih' => ['eski' => '2026-12-18', 'yeni' => '2026-12-20'], 'parti_no' => ['eski' => 'P-101', 'yeni' => 'YENİ-1'], 'aciklama2' => ['eski' => '', 'yeni' => 'NOT']] && $y['detay'] === []);
ok('yük ortak doğrulamadan geçer: SEBO kullanıcısı, belge no, fişin satır listesi', $y['user_name'] === 'SEBOKUL1' && $y['belge_no'] === 1101 && $y['satirlar'] === [1010] && $y['hedef_ref'] === 101 && $y['islem'] === 'duzelt' && sebo_palet_duzelt_yuk_dogrula($y) === $y);
$palSatir(1010, 'kasa_adeti = 70, brut_kg = 1000');
$d = $fark(101)['detay'][1010];
ok('adet + daralı değişince dara ve safi SEBO kuralıyla (70 × 1,8 + 25 = 151)', array_keys($d) === ['adet', 'darali', 'dara', 'safi'] && $d['adet'] === ['eski' => '60', 'yeni' => '70'] && $d['dara']['yeni'] === '151.0000' && $d['safi']['yeni'] === '849.0000');

echo "\n=== 4. Kart değişimi ===\n";
$palSatir(1020, 'kasa_stok_id = ?, palet_stok_id = ?, urun_cinsi = ?', [$stokId('K2'), $stokId('P2'), 'ÜZÜM']);
$y = $fark(102);
ok('palet: REF + SEBO kart ağırlığı', $y['degisen'] === ['palet_ref' => ['eski' => 31, 'yeni' => 32], 'plt_dara' => ['eski' => $y['degisen']['plt_dara']['eski'], 'yeni' => '30.0000']]);
ok('ürün + ambalaj REF, ambalaj darası, dara (60 × 0,5 + 30 = 60)', $y['detay'][1020]['stok_ref']['yeni'] === 22 && $y['detay'][1020]['ambalaj_ref']['yeni'] === 42 && $y['detay'][1020]['amb_dara']['yeni'] === '0.50' && $y['detay'][1020]['dara']['yeni'] === '60.0000' && $y['detay'][1020]['safi']['yeni'] === '840.0000');

echo "\n=== 5. Çok satırlı fiş ===\n";
$palSatir(1050, 'brut_kg = 400');
$y = $fark(105);
ok('bir satırın kilosu değişince palet darası iki satıra yeniden dağılır', $y['detay'][1050]['darali']['yeni'] === '400.0000' && $y['detay'][1050]['dara']['yeni'] === '64.0000' && $y['detay'][1051]['dara']['yeni'] === '123.0000' && !isset($y['detay'][1051]['darali']));

echo "\n=== 6. Reddedilenler ===\n";
ok('araca yüklenmiş fiş', $red(fn() => $fark(103), 'araca yüklenmiş') && $red(fn() => sebo_pd_iptal($db, 103, 1), 'araca yüklenmiş'));
ok('eşlemesiz kullanıcı', $red(fn() => $fark(101, 2), 'SEBO karşılığı yok'));
$palSatir(1010, "urun_cinsi = 'LİMON'");
ok('eşlemesiz ürün', $red(fn() => $fark(101), 'birincil SEBO eşlemesi yok'));
$palSatir(1010, "urun_cinsi = 'NAR', mustahsil_id = NULL");
ok('müstahsil boşaltılamaz', $red(fn() => $fark(101), 'Müstahsil boş'));
$palSatir(1010, 'mustahsil_id = ?, kasa_adeti = 0', [$uretici]);
ok('adet 0', $red(fn() => $fark(101), 'Kasa adedi'));
$palSatir(1010, 'kasa_adeti = 70, brut_kg = 100');
ok('dara > brüt', $red(fn() => $fark(101), 'Dara, brüt'));
$palSatir(1010, 'brut_kg = 1000');
$kayit(101, 'parti_no = ?', [str_repeat('A', 21)]);
ok('parti no 20 karakteri aşamaz', $red(fn() => $fark(101), 'en çok 20'));
$kayit(101, "parti_no = 'P-101', firma = 'OLMAYAN FİRMA'");
ok('kartı olmayan müşteri', $red(fn() => $fark(101), 'bulunamadı'));
$kayit(101, "firma = 'ÖRNEK İHRACAT LTD'");
$db->prepare("INSERT INTO loading_pallets (loading_record_id, urun_cinsi) VALUES (?, 'NAR')")->execute([$rid(102)]);
ok("SEBO'da olmayan satır", $red(fn() => $fark(102), 'satır ekleme'));
ok('aynada olmayan fiş', $red(fn() => $fark(777), 'henüz okunmadı'));

echo "\n=== 7. İptal ===\n";
$y = sebo_pd_iptal($db, 101, 1);
ok('iptal yükü: alan taşımaz, satır listesini taşır', $y['islem'] === 'iptal' && $y['degisen'] === [] && $y['detay'] === [] && $y['satirlar'] === [1010]);
sebo_kopru_palet($db, ['satirlar' => [$fis(104, ['user_act' => 'İptal', 'detay' => []])]]);
ok('iptal edilmiş fiş yeniden iptal edilemez', $red(fn() => sebo_pd_iptal($db, 104, 1), 'iptal edilmiş'));

echo "\n=== 8. Statik ===\n";
$k = (string)file_get_contents($ROOT . '/config/sebo_palet_duzelt_core.php');
ok('çekirdek hiçbir yere yazmaz (INSERT / UPDATE / DELETE yok)', !preg_match('/["\'](INSERT|UPDATE|DELETE|REPLACE)\b/i', $k));

siparis_test_bitir();
