<?php
// =========================================================
// scripts/yukleme_dugme_v686_smoke.php — v686: SEBO araç yüklemesinin Kayıt Görünümü'nde eski düğmeler
//   (Firebird GEREKMEZ; geçici SQLite, uydurma veri)   php scripts/yukleme_dugme_v686_smoke.php → çıkış kodu 0 = hepsi geçti
// Kapsam: 1 bağ tablosu migrate kartında · 2 başlık kaydı açılır / tazelenir / silinmişse yeniden açılır ·
//   3 paletler bağlı palet fişlerinden (stok kartı adı, SEBO palet fişi no, negatif sözde tanım) · 4 başlık listelere/sayıma girmez ·
//   5 record_view ?sebo= düğmeler (Maliyet Oluştur yok), ?id= yönlenir, yazdırma · 6 Özet Yazdır / Excel / Kalan / Malzeme Çıkışı ·
//   7 Düzenle: SEBO alanları kilitli, yerel alan kaydedilir, paletlere dokunulmaz · 8 statik: SEBO'ya yazma yok, silme yok.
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



echo "=== 1. Bağ tablosu ===\n";
ok('kurulum öncesi bağ tablosu yok; başlık açılmaz', !syk_hazir($db) && syk_kayit_hazirla($db, ['sebo_ref' => 904]) === null);
$r = sebo_pe_migrate($db);
ok('SEBO Palet Eşleme kartı sebo_yukleme_kayit tablosunu kurar', syk_hazir($db) && in_array('sebo_yukleme_kayit', array_column($r, 'tablo'), true));
ok('DDL yalnız ekleyici (ALTER / DROP / FOREIGN KEY yok)', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', syk_ddl()));
$mg = (string)file_get_contents($ROOT . '/migrate.php');
ok('migrate.php kartı tabloyu anlatır ve durumunda bekler', str_contains($mg, 'sebo_yukleme_kayit') && str_contains($mg, 'syk_hazir($pdo)'));

$db->exec("UPDATE stok_kartlar SET birim_dara_kg = 25 WHERE kod = 'P1'");
$db->exec("UPDATE stok_kartlar SET birim_dara_kg = 1.8 WHERE kod = 'K1'");
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
sebo_kopru_palet($db, ['satirlar' => [$fis(101), $fis(102), $fis(103)]]);
$rid = static fn(int $ref): int => (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = ?', [$ref]);
[$r1, $r2, $r3] = [$rid(101), $rid(102), $rid(103)];
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(904, [$satir(9402, 1, 102), $satir(9401, 2, 101), $satir(9403, 3, 0)], ['sofor_tel' => '0555 111 22 33', 'notlar' => 'Örnek not'])]]);
$palet0 = (int)$tek('SELECT COUNT(*) FROM loading_pallets');
$dara0  = (string)$tek('SELECT SUM(dara_kg) FROM loading_pallets');

echo "\n=== 2. Başlık kaydı ===\n";
require_once $ROOT . '/config/yukleme_sebo_gorunum.php';
$b = ysg_veri($db, 904);
ok('ysg_veri SEBO yüklemesini okur', is_array($b) && (int)$b['sebo_ref'] === 904, json_encode(array_keys((array)$b)));
$h = syk_kayit_hazirla($db, $b);
$rec = $db->query("SELECT * FROM loading_records WHERE id = " . (int)$h)->fetch();
ok('başlık kaydı açıldı: type yukleme, paletsiz, bağ satırı', $h > 0 && $rec['type'] === 'yukleme' && $say('loading_pallets', 'loading_record_id = ?', [$h]) === 0
    && syk_kayit_id($db, 904) === $h && syk_sebo_ref($db, $h) === 904 && syk_sebo_ref($db, $r1) === null);
ok('SEBO alanları eşlendi (Firma←cari, Nakliye←Nakliyatçı, Şoför, Tel, Plaka, Dorse, Not←Notlar, Parti)', $rec['firma'] !== '' && $rec['nakliye_sirketi'] !== '' && $rec['sofor_adi'] === 'ÖRNEK ŞOFÖR'
    && $rec['telefon'] === '0555 111 22 33' && $rec['on_plaka'] === '34ABC123' && $rec['arka_plaka'] === '34DRS12' && $rec['etiket'] === 'Örnek not' && $rec['parti_no'] === 'Y-904' && $rec['tarih'] === '2026-12-19', json_encode($rec, JSON_UNESCAPED_UNICODE));
ok('audit: sebo_yukleme_baslik', $say('audit_log', "action = 'sebo_yukleme_baslik'") === 1);
$db->prepare("UPDATE loading_records SET gumruk = 'YEREL GÜMRÜK' WHERE id = ?")->execute([$h]);
$b2 = $b; $b2['plaka'] = '06XYZ99';
ok('ikinci açılış aynı kaydı döndürür, değişen SEBO alanını tazeler, yerel alana dokunmaz', syk_kayit_hazirla($db, $b2) === $h && $tek('SELECT on_plaka FROM loading_records WHERE id = ?', [$h]) === '06XYZ99'
    && $tek('SELECT gumruk FROM loading_records WHERE id = ?', [$h]) === 'YEREL GÜMRÜK' && $say('sebo_yukleme_kayit') === 1 && $say('audit_log', "action = 'sebo_yukleme_baslik'") === 1);
$db->prepare('DELETE FROM loading_records WHERE id = ?')->execute([$h]);
$h2 = syk_kayit_hazirla($db, $b);
ok('başlık elle silinmişse yenisi açılır, bağ satırı ona çevrilir', $h2 > 0 && $h2 !== $h && syk_kayit_id($db, 904) === $h2 && $say('sebo_yukleme_kayit') === 1);
$h = $h2;

echo "\n=== 3. Paletler bağlı palet fişlerinden ===\n";
ok('bağlı kayıtlar SEBO satır sırasıyla; normal kayıt kendisi', syk_palet_kayitlari($db, $h) === [$r2, $r1] && syk_palet_kayitlari($db, $r1) === [$r1]);
$pp = syk_baslik_paletleri($db, $h);
ok('başlık paletleri: 2 palet, Palet No = SEBO palet fişi no', is_array($pp) && count($pp) === 2 && $pp[0]['palet_no'] === '1102' && $pp[1]['palet_no'] === '1101', json_encode(array_column((array)$pp, 'palet_no')));
ok('kasa/palet adı ve birim dara stok kartından, negatif sözde tanım id', $pp[0]['kasa_cinsi_adi'] === 'PLASTİK KASA' && (int)$pp[0]['kasa_cinsi_id'] === -$kasa && (int)$pp[0]['palet_tipi_id'] === -$palet
    && abs((float)$pp[0]['palet_tipi_kg'] - 25) < 0.001 && abs((float)$pp[0]['kasa_cinsi_kg'] - 1.8) < 0.001, json_encode($pp[0], JSON_UNESCAPED_UNICODE));
ok('normal kayıtta başlık paletleri null', syk_baslik_paletleri($db, $r1) === null);
$tn = syk_tanimlar($pp);
ok('sözde tanımlar: kasa_cinsi / palet_tipi türleri', ($tn[-$kasa]['type'] ?? '') === 'kasa_cinsi' && ($tn[-$palet]['type'] ?? '') === 'palet_tipi');
$tt = syk_toplamlar($pp);
ok('toplamlar palet fişlerinin SEBO değerleri', (int)$tt['palet_count'] === 2 && abs((float)$tt['toplam_net'] - 1534) < 0.01, json_encode($tt));

echo "\n=== 4. Başlık listelere / sayıma girmez ===\n";
$eski = (int)$tek("SELECT COUNT(*) FROM loading_records r WHERE r.type = 'yukleme' AND NOT EXISTS (SELECT 1 FROM sebo_palet_bag b WHERE b.loading_record_id = r.id)");
ok('SEBO dışı eski kayıt sayımı başlığı saymaz', $eski === 1 && sebo_ye_eski_sayi($db) === 0);
$an = sebo_ye_plan_anahtarlari($db, 50, 0, static fn(string $a, string $pfx): array => ['', []]);
ok('Yükleme Planları birleşik listesinde başlık ayrı satır değil', !in_array(['k' => 'R', 'id' => $h], $an['anahtarlar'], true), json_encode($an));

echo "\n=== 5. Kayıt Görünümü ===\n";
$db->exec("INSERT INTO material_definitions (type, name, unit_dara_kg) VALUES ('kosebent', 'KÖŞEBENT', 0.5)");
$kose = (int)$db->lastInsertId();
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '904'], 'perms' => ['records.read', 'records.loading.read', 'records.loading.edit', 'reports.export']]);
$gv = (string)$g['govde'];
ok('?sebo= açılır: eski düğmeler + SEBO gövdesi', $g['kod'] === 200 && str_contains($gv, 'record_edit.php?id=' . $h) && str_contains($gv, 'record_view.php?id=' . $h . '&print=1')
    && str_contains($gv, 'print_loading.php?id=' . $h . '&mode=summary') && str_contains($gv, 'record_excel_template.php?id=' . $h) && str_contains($gv, 'id="bmOpenBtn"')
    && str_contains($gv, 'id="kalanOpenBtn"') && str_contains($gv, 'rv-sebo'), (string)$g['hata'] . ' ' . mb_substr($gv, 0, 800));
ok('Maliyet Oluştur yok; ← Liste SEBO satırına döner', !str_contains($gv, 'Maliyet Oluştur') && !str_contains($gv, 'maliyet_form.php') && str_contains($gv, 'data-record-id="s904"'));
ok('Malzeme Çıkışı modalı bağlı palet fişlerinin paletlerini listeler', substr_count($gv, 'class="bm-pallet-cb"') === 2);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$h], 'perms' => ['records.read', 'records.loading.read']]);
ok('başlık ?id= ile açılırsa SEBO görünümüne yönlenir', in_array($g['kod'], [301, 302, 303], true) || preg_grep('/record_view\.php\?sebo=904/', (array)$g['basliklar']), json_encode($g['basliklar']) . ' ' . $g['kod']);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$h, 'print' => '1'], 'perms' => ['records.read', 'records.loading.read']]);
ok('Yazdır (şimdiki şablon) başlıkla açılır: bağlı 2 palet, stok kartı kasa adı', $g['kod'] === 200 && str_contains((string)$g['govde'], 'asya-pallets') && substr_count((string)$g['govde'], '<td class="small">PLASTİK KASA</td>') === 2, (string)$g['hata'] . ' ' . mb_substr((string)$g['govde'], 0, 400));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$r1], 'perms' => ['records.read', 'records.loading.read']]);
ok('normal kayıt eskisi gibi açılır (yönlenmez)', $g['kod'] === 200 && !preg_grep('/sebo=/', (array)$g['basliklar']) && !str_contains((string)$g['govde'], 'rv-sebo'), (string)$g['hata'] . json_encode($g['basliklar']) . preg_replace('/\s+/', ' ', strip_tags(mb_substr((string)$g['govde'], -3000))));

echo "\n=== 6. Özet Yazdır · Excel · Kalan · Malzeme Çıkışı ===\n";
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'print_loading.php', 'get' => ['id' => (string)$h, 'mode' => 'summary'], 'perms' => ['records.read', 'records.loading.read']]);
ok('Özet Yazdır açılır', $g['kod'] === 200 && trim(strip_tags((string)$g['govde'])) !== '', (string)$g['hata'] . ' ' . mb_substr((string)$g['govde'], 0, 400));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'api_bulk_material.php', 'get' => ['record_id' => (string)$h], 'perms' => ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit']]);
ok('Malzeme Çıkışı GET: başlık için geçerli yanıt', is_array(json_decode((string)$g['govde'], true)) && (json_decode((string)$g['govde'], true)['ok'] ?? false) === true, mb_substr((string)$g['govde'], 0, 300));
$ak = (string)file_get_contents($ROOT . '/api_kalan.php'); $bm = (string)file_get_contents($ROOT . '/api_bulk_material.php');
ok('Kalan Palet: palet sorguları başlıkta bağlı kayıtları kapsar (syk_in)', substr_count($ak, 'syk_in(') >= 3 && !preg_match('/loading_pallets[^;]*loading_record_id\s*=\s*\?/s', $ak));
ok('Malzeme Çıkışı: palet sorguları kapsamı kullanır; başlıkta dara/net yeniden hesaplanmaz', str_contains($bm, 'bm_kapsam(') && str_contains($bm, '{$_kIn}') && str_contains($bm, 'if (!$_bm_baslik)') && str_contains($bm, 'bm_sync('));
ok('palet satırı silinmedi', $say('loading_pallets') === $palet0 && (string)$tek('SELECT SUM(dara_kg) FROM loading_pallets') === $dara0);

echo "\n=== 7. Düzenle ===\n";
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$h], 'perms' => ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit']]);
$gv = (string)$g['govde'];
ok('Düzenle açılır: SEBO alanları kilitli, salt okunur palet tablosu', $g['kod'] === 200 && preg_match('/name="sofor_adi"[^>]*disabled/', $gv) && preg_match('/name="firma"[^>]*disabled/', $gv)
    && str_contains($gv, 'syk-palet-tablo') && str_contains($gv, 'data-syk-baslik="1"') && !preg_match('/name="gumruk"[^>]*disabled/', $gv), (string)$g['hata'] . ' ' . mb_substr($gv, 0, 600));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'firma' => 'BAŞKA FİRMA', 'sofor_adi' => 'BAŞKA ŞOFÖR', 'gumruk' => 'YENİ GÜMRÜK',
    'pallets' => [['palet_no' => '1', 'kasa_adeti' => '5', 'brut_kg' => '100']]], 'perms' => ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit']]);
$rec = $db->query("SELECT * FROM loading_records WHERE id = " . (int)$h)->fetch();
ok('kaydet: yerel alan yazılır, SEBO alanları DB değeriyle kalır', $rec['gumruk'] === 'YENİ GÜMRÜK' && $rec['sofor_adi'] === 'ÖRNEK ŞOFÖR' && $rec['firma'] !== 'BAŞKA FİRMA', (string)$g['hata'] . ' ' . json_encode($g['basliklar']) . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . (preg_match_all('/class="(?:flash|err|error|alert)[^"]*"[^>]*>(.*?)<\//s', (string)$g['govde'], $_m) ? implode(' | ', $_m[1]) : ''));
ok('kaydet: gönderilen paletler yok sayılır, bağlı paletlere dokunulmaz', $say('loading_pallets', 'loading_record_id = ?', [$h]) === 0 && $say('loading_pallets') === $palet0);

echo "\n=== 7b. Yetki · kilit · silinmiş yükleme ===\n";
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$h, 'print' => '1'], 'admin' => false, 'perms' => ['records.read', 'records.loading.read']]);
ok('SEBO görme yetkisi olmayan başlığı ?id&print ile de açamaz', ($g['kod'] === 403 || str_contains((string)$g['hata'], 'forbidden')) && !str_contains((string)$g['govde'], 'asya-pallets'), $g['kod'] . ' ' . (string)$g['hata']);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_excel_template.php', 'get' => ['id' => (string)$h], 'admin' => false, 'perms' => ['records.read', 'records.loading.read', 'reports.export']]);
ok('SEBO görme yetkisi olmayan başlığın Excel\'ini indiremez', $g['kod'] === 403 || str_contains((string)$g['hata'], 'forbidden'), $g['kod'] . ' ' . (string)$g['hata']);
ok('bağlı palet fişlerinde kullanıcı kilidi yok (SEBO yükleme kilidi sayılmaz)', !syk_bagli_kilitli($db, $h) && !syk_bagli_kilitli($db, $r1));
$db->prepare('UPDATE loading_records SET locked_at = ?, locked_by = 1 WHERE id = ?')->execute(['2026-12-20 10:00:00', $r2]);
ok('bağlı bir palet fişi kullanıcı tarafından kilitlenince başlık kilitli sayılır', syk_bagli_kilitli($db, $h));
$db->prepare('UPDATE loading_records SET locked_at = NULL, locked_by = NULL WHERE id = ?')->execute([$r2]);
$db->prepare("UPDATE loading_records SET locked_at = '2026-12-20 11:00:00', tarih = '2026-12-21' WHERE id = ?")->execute([$h]);
ok('kilitli başlık açılışta SEBO değerleriyle tazelenmez', syk_kayit_hazirla($db, $b) === $h && $tek('SELECT tarih FROM loading_records WHERE id = ?', [$h]) === '2026-12-21');
$db->prepare('UPDATE loading_records SET locked_at = NULL WHERE id = ?')->execute([$h]);
$bs = $b; $bs['silindi'] = 1;
ok('SEBO\'da silinmiş yüklemeye başlık açılmaz/döndürülmez (salt okunur görünüm)', syk_kayit_hazirla($db, $bs) === null && syk_kayit_hazirla($db, ['iptal' => 1] + $b) === null);
$db->exec('UPDATE sebo_yukleme_fisleri SET silindi = 1 WHERE sebo_ref = 904');
ok('silinmiş yüklemenin başlığında bağlı palet yok (Malzeme/Kalan boş kalır)', syk_palet_kayitlari($db, $h) === [] && syk_baslik_paletleri($db, $h) === []);
$db->exec('UPDATE sebo_yukleme_fisleri SET silindi = 0 WHERE sebo_ref = 904');

echo "\n=== 8. Statik ===\n";
$k = (string)file_get_contents($ROOT . '/config/sebo_yukleme_kayit.php');
ok('Firebird\'e bağlanmaz, SEBO tablolarına / aynasına yazmaz, silme yok', !preg_match('/ibase_|fbird_|sebo_fb_|IHRACAT/i', $k) && !preg_match('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?sebo_(palet|yukleme_(fis|det|ek|kilit))/i', $k) && !preg_match('/DELETE\s+FROM/i', $k));
ok('doğrudan erişim 404', str_contains($k, 'http_response_code(404)'));
$rv = (string)file_get_contents($ROOT . '/record_view.php');
ok('record_view: başlıkta maliyet uygunluğu kapalı', str_contains($rv, "\$_syk_ref === null && can_maliyet('read')"));

siparis_test_bitir();
