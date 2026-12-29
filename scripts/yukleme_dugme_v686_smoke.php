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
    'sofor' => 'ÖRNEK ŞOFÖR', 'aciklama' => 'GÜMRÜK', 'aciklama2' => '', 'depo_ref' => 61, 'dov_ref' => null, 'dov_kuru' => null, 'ftr_ref' => null, 'sube_ref' => 51, 'bek_ref' => null,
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
ok('başlık paletleri: ekrandaki 3 satır, Palet No = SEBO palet fişi no; v761 fişsiz satırda satır no', is_array($pp) && count($pp) === 3 && array_column($pp, 'palet_no') === ['1102', '1101', '3']
    && !empty($pp[2]['kayitsiz']) && !empty($pp[2]['fissiz']) && (int)$pp[2]['id'] === -9403 && $pp[2]['urun_cinsi'] === 'NAR' && $pp[2]['kasa_cinsi_adi'] === 'PLASTİK KASA' && (int)$pp[2]['kasa_cinsi_id'] === -$kasa && (int)$pp[2]['palet_tipi_id'] === -$palet, json_encode(array_column((array)$pp, 'palet_no')));
ok('kasa/palet adı ve birim dara stok kartından, negatif sözde tanım id', $pp[0]['kasa_cinsi_adi'] === 'PLASTİK KASA' && (int)$pp[0]['kasa_cinsi_id'] === -$kasa && (int)$pp[0]['palet_tipi_id'] === -$palet
    && abs((float)$pp[0]['palet_tipi_kg'] - 25) < 0.001 && abs((float)$pp[0]['kasa_cinsi_kg'] - 1.8) < 0.001, json_encode($pp[0], JSON_UNESCAPED_UNICODE));
ok('normal kayıtta başlık paletleri null', syk_baslik_paletleri($db, $r1) === null);
$tn = syk_tanimlar($pp);
ok('sözde tanımlar: kasa_cinsi / palet_tipi türleri', ($tn[-$kasa]['type'] ?? '') === 'kasa_cinsi' && ($tn[-$palet]['type'] ?? '') === 'palet_tipi');
$tt = syk_toplamlar($pp);
ok('v761 toplamlar ekrandaki toplamla aynı (fişsiz satır dahil)', (int)$tt['palet_count'] === (int)$b['toplam']['palet'] && $tt['toplam_kasa'] === 180 && abs((float)$tt['toplam_net'] - (float)$b['toplam']['safi']) < 0.01 && abs((float)$tt['toplam_net'] - 2301) < 0.01, json_encode($tt));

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
ok('Malzeme Çıkışı: fişli iki palet seçilir; v761 fişsiz satır listede, seçilemez, nedeni yazar', substr_count($gv, 'class="bm-pallet-cb"') === 2 && substr_count($gv, 'data-kayitsiz="1"') === 1
    && str_contains($gv, '(2 palet seçildi)') && str_contains($gv, '1 palet seçilemez'));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$h], 'perms' => ['records.read', 'records.loading.read']]);
ok('başlık ?id= ile açılırsa SEBO görünümüne yönlenir', in_array($g['kod'], [301, 302, 303], true) || preg_grep('/record_view\.php\?sebo=904/', (array)$g['basliklar']), json_encode($g['basliklar']) . ' ' . $g['kod']);
$_duzAc = static fn(array $perms): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '904', 'duzelt' => '1'], 'admin' => false, 'perms' => $perms]);
$_duzOkur = ['records.read', 'records.loading.read', 'muhasebe.sebo_yukleme_fisleri.read'];
$g = $_duzAc([...$_duzOkur, 'records.edit', 'records.loading.edit']); $g2 = $_duzAc($_duzOkur);
ok('v766: listedeki Düzelt (&duzelt=1) doğrudan düzenleme formunu açar; düzenleme yetkisi yoksa görünümde kalır', (bool)preg_grep('/Location: record_edit\.php\?id=' . $h . '$/', (array)$g['basliklar'])
    && !preg_grep('/record_edit\.php/', (array)$g2['basliklar']) && str_contains((string)$g2['govde'], 'rv-sebo'), json_encode([$g['basliklar'], $g2['basliklar'], $g2['hata']]));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$h, 'print' => '1'], 'perms' => ['records.read', 'records.loading.read']]);
ok('Yazdır (şimdiki şablon) başlıkla açılır: 3 palet (v761 fişsiz dahil), stok kartı kasa adı', $g['kod'] === 200 && str_contains((string)$g['govde'], 'asya-pallets') && substr_count((string)$g['govde'], '<td class="small">PLASTİK KASA</td>') === 3, (string)$g['hata'] . ' ' . mb_substr((string)$g['govde'], 0, 400));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['id' => (string)$r1], 'perms' => ['records.read', 'records.loading.read']]);
ok('normal kayıt eskisi gibi açılır (yönlenmez)', $g['kod'] === 200 && !preg_grep('/sebo=/', (array)$g['basliklar']) && !str_contains((string)$g['govde'], 'rv-sebo'), (string)$g['hata'] . json_encode($g['basliklar']) . preg_replace('/\s+/', ' ', strip_tags(mb_substr((string)$g['govde'], -3000))));

echo "\n=== 6. Özet Yazdır · Excel · Kalan · Malzeme Çıkışı ===\n";
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'print_loading.php', 'get' => ['id' => (string)$h, 'mode' => 'summary'], 'perms' => ['records.read', 'records.loading.read']]);
ok('Özet Yazdır açılır', $g['kod'] === 200 && trim(strip_tags((string)$g['govde'])) !== '', (string)$g['hata'] . ' ' . mb_substr((string)$g['govde'], 0, 400));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'api_bulk_material.php', 'get' => ['record_id' => (string)$h], 'perms' => ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit']]);
ok('Malzeme Çıkışı GET: başlık için geçerli yanıt', is_array(json_decode((string)$g['govde'], true)) && (json_decode((string)$g['govde'], true)['ok'] ?? false) === true, mb_substr((string)$g['govde'], 0, 300));
$ak = (string)file_get_contents($ROOT . '/api_kalan.php'); $bm = (string)file_get_contents($ROOT . '/api_bulk_material.php');
ok('Kalan Palet: palet sorguları başlıkta bağlı kayıtları kapsar (syk_palet_brut)', substr_count($ak, 'syk_palet_brut(db(), $rid') === 3 && !preg_match('/loading_pallets[^;]*loading_record_id\s*=\s*\?/s', $ak));
ok('Malzeme Çıkışı: palet sorguları kapsamı kullanır; başlıkta dara/net yeniden hesaplanmaz', str_contains($bm, 'bm_kapsam(') && str_contains($bm, '{$_kIn}') && str_contains($bm, 'if (!$_bm_baslik)') && str_contains($bm, 'bm_sync('));
// v761: fişsiz satırın darası SEBO'da elle yazılmış (139; formül 133) → her çıktıda SEBO'daki değer
$db->exec('UPDATE sebo_yukleme_detaylari SET dara = 139, safi = 761 WHERE sebo_ref = 9403');
ok('v761 Kalan Palet: 3 palet, 2700 kg brüt; kasa ortalaması fişsiz satırı da sayar; normal kayıt kendi paletiyle', syk_palet_brut($db, $h) === ['cnt' => 3, 'total_kg' => 2700.0]
    && syk_palet_brut($db, $h, 60) === ['cnt' => 3, 'total_kg' => 2700.0] && syk_palet_brut($db, $h, 61)['cnt'] === 0 && syk_palet_brut($db, $r1)['cnt'] === 1, json_encode([syk_palet_brut($db, $h), syk_palet_brut($db, $h, 60)]));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_excel_template.php', 'get' => ['id' => (string)$h, 'debug' => '1'], 'admin' => true]);
ok('v761 Excel: 3 palet satırı; elle yazılmış dara sayı olarak, diğerleri formül', str_contains((string)$g['govde'], 'E12=139') && str_contains((string)$g['govde'], 'E10==ROUND(') && str_contains((string)$g['govde'], 'A12=3'), (string)$g['hata'] . mb_substr(strip_tags((string)$g['govde']), 0, 900));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'print_loading.php', 'get' => ['id' => (string)$h, 'mode' => 'detail'], 'perms' => ['records.read', 'records.loading.read']]);
ok('v761 Özet / ayrıntılı yazdır: net toplam 2295 (fişsiz satır, elle dara)', (bool)preg_match('/2[.\s ]?295/u', (string)$g['govde']), (string)$g['hata']);
$db->exec('UPDATE sebo_yukleme_detaylari SET dara = 133, safi = 767 WHERE sebo_ref = 9403');
ok('palet satırı silinmedi', $say('loading_pallets') === $palet0 && (string)$tek('SELECT SUM(dara_kg) FROM loading_pallets') === $dara0);

echo "\n=== 7. Düzenle ===\n";
$_yt = ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit'];
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$h], 'perms' => $_yt]);
$gv = (string)$g['govde'];
$_pl = preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', $gv, $_m) ? (array)json_decode($_m[1], true) : [];
$_alan = static fn(string $gv, string $a): ?string => preg_match('/<input type="text" value="([^"]*)"[^>]*readonly data-sebo-alan="' . $a . '"/', $gv, $_m) ? html_entity_decode($_m[1], ENT_QUOTES) : null;
ok('v701 Düzenle: SEBO araç yüklemesi alanları salt okunur (Belge No, Firma Kodu, Şube, Açıklama, Fatura Ref, nakliye…)', $_alan($gv, 'belge_no') === '1404' && $_alan($gv, 'firma') === 'ÖRNEK İHRACAT LTD'
    && $_alan($gv, 'sube') === 'MERKEZ DEPO' && $_alan($gv, 'aciklama') === 'GÜMRÜK' && $_alan($gv, 'ftr_ref') === '' && $_alan($gv, 'on_plaka') === '34ABC123' && $_alan($gv, 'sofor_adi') === 'ÖRNEK ŞOFÖR'
    && $_alan($gv, 'cari_kod') !== null && $_alan($gv, 'sofor_not') !== null, json_encode(array_map(static fn($a) => $_alan($gv, $a), ['belge_no', 'firma', 'sube', 'aciklama', 'ftr_ref', 'on_plaka', 'sofor_adi']), JSON_UNESCAPED_UNICODE));
ok('v701 Düzenle: SEBO araç yüklemesinde olmayan alanlar yok', !preg_match('/name="(firma|bolge|alici|urun|urun_cesidi|depo_varsayilan|urun_sahibi_id|brand|gumruk|casus_no|ulasim|gidecek_ulke)"/', $gv));
ok('v691 Düzenle: eski palet kartları (salt okunur tablo yok)', $g['kod'] === 200
    && !str_contains($gv, 'syk-palet-tablo') && str_contains($gv, 'data-sebo-form="1"') && str_contains($gv, 'id="palletList"'), (string)$g['hata'] . ' ' . mb_substr($gv, 0, 600));
ok('v691 Düzenle: paletler bağlı palet fişlerinden; Palet No = SEBO belge no; kasa/palet = -stok kartı id', count($_pl) === 2 && in_array('1101', array_column($_pl, 'palet_no'), true)
    && (int)$_pl[0]['kasa_cinsi_id'] === -$kasa && (int)$_pl[0]['palet_tipi_id'] === -$palet && (int)$_pl[0]['sebo_pid'] > 0, json_encode($_pl, JSON_UNESCAPED_UNICODE));
ok('v691 Düzenle: kasa/palet listesi stok kartları, depo listesi SEBO depoları; Yeni Palet / Yapıştır yok', str_contains($gv, '"id":-' . $kasa) && str_contains($gv, 'PLASTİK KASA') && str_contains($gv, 'MERKEZ DEPO')
    && !str_contains($gv, 'id="addPalletBtn"') && !str_contains($gv, 'id="yapistirAcBtn"') && str_contains($gv, 'id="topluAcBtn"'));
$_p1 = $db->query("SELECT * FROM loading_pallets WHERE loading_record_id = " . (int)$r1)->fetch();
$_p2 = $db->query("SELECT * FROM loading_pallets WHERE loading_record_id = " . (int)$r2)->fetch();
$_gonder = static fn(array $p, array $ek = []): array => $ek + ['sebo_pid' => (string)$p['id'], 'palet_no' => '', 'kasa_adeti' => (string)$p['kasa_adeti'], 'brut_kg' => (string)$p['brut_kg'],
    'kasa_cinsi_id' => (string)(-(int)$p['kasa_stok_id']), 'palet_tipi_id' => (string)(-(int)$p['palet_stok_id']), 'urun_cinsi' => (string)$p['urun_cinsi'], 'depo' => (string)$p['depo']];
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'gumruk' => 'YENİ GÜMRÜK',
    'pallets' => [['palet_no' => '1', 'kasa_adeti' => '5', 'brut_kg' => '100']]], 'perms' => $_yt]);
ok('v691 kaydet: SEBO bağı olmayan yeni palet reddedilir, hiçbir şey yazılmaz', $tek('SELECT gumruk FROM loading_records WHERE id = ?', [$h]) !== 'YENİ GÜMRÜK' && $say('loading_pallets') === $palet0
    && str_contains((string)$g['govde'], 'yeni palet eklenemez'));
$db->prepare("UPDATE loading_records SET gumruk = 'YEREL GÜMRÜK', fatura_no = 'F-9', alici = 'ESKİ ALICI', avans = 5, urun_sahibi_id = 7 WHERE id = ?")->execute([$h]);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'firma' => 'BAŞKA FİRMA', 'sofor_adi' => 'BAŞKA ŞOFÖR', 'gumruk' => 'YENİ GÜMRÜK',
    'pallets' => [$_gonder($_p1, ['brut_kg' => '950']), $_gonder($_p2, ['kasa_adeti' => '50'])]], 'perms' => $_yt]);
$rec = $db->query("SELECT * FROM loading_records WHERE id = " . (int)$h)->fetch();
ok('v701 kaydet: ekrandan kalkan alanlar kayıtlı eski değerleriyle, SEBO alanları DB değeriyle kalır', $rec['gumruk'] === 'YEREL GÜMRÜK' && $rec['fatura_no'] === 'F-9' && $rec['alici'] === 'ESKİ ALICI' && (float)$rec['avans'] === 5.0 && (int)$rec['urun_sahibi_id'] === 7 && $rec['sofor_adi'] === 'ÖRNEK ŞOFÖR' && $rec['firma'] !== 'BAŞKA FİRMA', json_encode($rec, JSON_UNESCAPED_UNICODE) . (string)$g['hata'] . ' ' . json_encode($g['basliklar']) . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . (preg_match_all('/class="(?:flash|err|error|alert)[^"]*"[^>]*>(.*?)<\//s', (string)$g['govde'], $_m) ? implode(' | ', $_m[1]) : ''));
$_y1 = $db->query("SELECT * FROM loading_pallets WHERE id = " . (int)$_p1['id'])->fetch();
$_y2 = $db->query("SELECT * FROM loading_pallets WHERE id = " . (int)$_p2['id'])->fetch();
ok('v691 kaydet: paletler yerinde güncellenir (aynı id, aynı palet fişi kaydı, SEBO satır bağı korunur)', $say('loading_pallets') === $palet0 && (int)$_y1['loading_record_id'] === $r1 && (int)$_y2['loading_record_id'] === $r2
    && $say('loading_pallets', 'loading_record_id = ?', [$h]) === 0 && $say('sebo_palet_bag_satir', 'loading_pallet_id IN (?, ?)', [(int)$_p1['id'], (int)$_p2['id']]) === 2);
ok('v691 kaydet: kasa adeti/kasa/palet aynıysa SEBO darası kalır, brüt/net güncellenir', abs((float)$_y1['brut_kg'] - 950) < 0.001 && abs((float)$_y1['dara_kg'] - (float)$_p1['dara_kg']) < 0.001 && abs((float)$_y1['net_kg'] - (950 - (float)$_p1['dara_kg'])) < 0.001, json_encode($_y1));
ok('v691 kaydet: kasa adeti değişince dara stok kartı birim daralarıyla (50 × 1,8 + 25 = 115)', (int)$_y2['kasa_adeti'] === 50 && abs((float)$_y2['dara_kg'] - 115) < 0.001 && abs((float)$_y2['net_kg'] - ((float)$_y2['brut_kg'] - 115)) < 0.001, json_encode($_y2));
ok('v691 kaydet: audit sebo_palet_guncellenen', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE new_values LIKE '%sebo_palet_guncellenen%'") >= 1);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'pallets' => [$_gonder($_y1, ['depo' => 'OLMAYAN DEPO'])]], 'perms' => $_yt]);
ok('v691 kaydet: SEBO depoları dışında depo reddedilir; gönderilmeyen palet silinmez', str_contains((string)$g['govde'], 'SEBO depoları arasında yok') && $say('loading_pallets') === $palet0);
$_pi = static function (string $gv): array { return preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', $gv, $_m) ? (array)json_decode($_m[1], true) : []; };
$db->prepare('UPDATE loading_pallets SET kasa_cinsi_id = 99 WHERE id = ?')->execute([(int)$_y1['id']]);
$_a0 = $say('audit_log');
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'gumruk' => 'GÜMRÜK 2',
    'pallets' => [$_gonder($_y1, ['brut_kg' => '955']), $_gonder($_y2)]], 'perms' => $_yt]);
$_z1 = $db->query("SELECT * FROM loading_pallets WHERE id = " . (int)$_y1['id'])->fetch();
ok('v691 kaydet: stok kartı yazılan satırda eski kasa tanımı kimliği boşaltılır (görünüm/yazdır eski adı göstermez)', abs((float)$_z1['brut_kg'] - 955) < 0.001 && $_z1['kasa_cinsi_id'] === null, json_encode($_z1));
ok('v691 kaydet: değişmeyen palet yazılmaz, audit yalnız değişeni sayar', str_contains((string)$tek("SELECT new_values FROM audit_log WHERE new_values LIKE '%sebo_palet_guncellenen%' ORDER BY id DESC LIMIT 1"), '"sebo_palet_guncellenen":1'));
$db->prepare('UPDATE loading_pallets SET kasa_stok_id = NULL, kasa_cinsi_id = 99 WHERE id = ?')->execute([(int)$_y2['id']]);
$_y2b = $db->query("SELECT * FROM loading_pallets WHERE id = " . (int)$_y2['id'])->fetch();
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h,
    'pallets' => [$_gonder($_y2b, ['kasa_adeti' => '51', 'kasa_cinsi_id' => '', 'brut_kg' => '901'])]], 'perms' => $_yt]);
$_pe = $_pi((string)$g['govde']);
$_pe2 = array_values(array_filter($_pe, static fn($x) => (int)($x['sebo_pid'] ?? 0) === (int)$_y2['id']))[0] ?? [];
ok('v691 kaydet: eski kasa tanımlı (kartsız) satırda dara yeniden hesaplanacaksa kasa kartı istenir, yazılmaz', str_contains((string)$g['govde'], 'kasa cinsi stok kartı seçilmeli') && (int)$tek('SELECT kasa_adeti FROM loading_pallets WHERE id = ?', [(int)$_y2['id']]) === 50);
ok('v691 kaydet hatası: form gönderilen değerlerle yeniden dolar (DB değeriyle değil)', (int)($_pe2['kasa_adeti'] ?? 0) === 51 && abs((float)($_pe2['brut_kg'] ?? 0) - 901) < 0.001, json_encode($_pe2));
$db->prepare('UPDATE loading_pallets SET kasa_stok_id = ?, kasa_cinsi_id = NULL WHERE id = ?')->execute([$kasa, (int)$_y2['id']]);
$_js = (string)file_get_contents($ROOT . '/assets/app.js');
ok('v691 app.js: SEBO formunda yeni palet yolları kapalı (pencere, boş liste, alt düğme, Toplu boş satır, yapıştırma, Enter) · v749: araç yüklemede (palet fişsiz) açık', str_contains($_js, "if (SEBO_FORM && !YEREL_YUKLEME && idx === -1) return;") && str_contains($_js, "if (SEBO_FORM && !YEREL_YUKLEME) return;\n        const addBottom")
    && str_contains($_js, "} else if (!SEBO_FORM || YEREL_YUKLEME) {\n                addRow(refData(), -1);") && str_contains($_js, 'if (!tr && SEBO_FORM && !YEREL_YUKLEME) return;') && str_contains($_js, "if (SEBO_FORM && !YEREL_YUKLEME) return;   // v691: SEBO kaydına yeni satır eklenmez"));
// palet fişi kaydı (yüklemeye girmemiş tek SEBO palet fişi; yüklenmiş olan SEBO kilidiyle kapalıdır) — aynı form; tarih/firma/parti/ürün kilitli
$_p3 = $db->query("SELECT * FROM loading_pallets WHERE loading_record_id = " . (int)$r3)->fetch();
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$r3], 'perms' => $_yt]);
$gv = (string)$g['govde'];
ok('v691 palet fişi kaydı Düzenle: SEBO formu, firma/parti kilitli, tek palet kartı', $g['kod'] === 200 && str_contains($gv, 'data-sebo-form="1"') && preg_match('/name="firma"[^>]*disabled/', $gv) && preg_match('/name="parti_no"[^>]*disabled/', $gv)
    && preg_match('#<script id="palletsInit" type="application/json">(.*?)</script>#s', $gv, $_m) && count((array)json_decode($_m[1], true)) === 1, (string)$g['hata'] . mb_substr($gv, 0, 300));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$r3, 'firma' => 'BAŞKA', 'parti_no' => 'X-1',
    'pallets' => [$_gonder($_p3, ['brut_kg' => '960'])]], 'perms' => $_yt]);
ok('v691 palet fişi kaydet: palet yerinde güncellenir, firma/parti SEBO değeriyle kalır', abs((float)$tek('SELECT brut_kg FROM loading_pallets WHERE id = ?', [(int)$_p3['id']]) - 960) < 0.001
    && $tek('SELECT parti_no FROM loading_records WHERE id = ?', [$r3]) === 'P-103' && $tek('SELECT firma FROM loading_records WHERE id = ?', [$r3]) !== 'BAŞKA' && $say('loading_pallets') === $palet0, (string)$g['hata']);

echo "\n=== 7c. v701: başlık SEBO'ya yazılır (Kaydet) ===\n";
$_yo = array_merge($_yt, ['muhasebe.sebo_yukleme_fisleri.read']);   // görür, düzeltemez
$_yz = array_merge($_yo, ['ui.sebo.duzelt']);
$_ac = static fn(array $perms, array $ek = []): string => (string)cari_t_istek($ek + ['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'get' => ['id' => (string)$h], 'perms' => $perms, 'admin' => false])['govde'];
ok('anahtar kapalı: kutular salt okunur (v749: üstte SEBO uyarı kutusu yok)', !str_contains($_ac($_yz), 'data-sebo-yaz') && !str_contains($_ac($_yz), 'yazma kapalı'));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'DENEME.FDB', 'duzeltme_acik' => '1'], 1);
ok('kullanıcı eşlemesi yok: salt okunur (v749: uyarı kutusu yok)', !str_contains($_ac($_yz), 'data-sebo-yaz') && !str_contains($_ac($_yz), 'SEBO Eşleme › Kullanıcı'));
$db->exec("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
ok('izni olmayan rol: salt okunur', !str_contains($_ac($_yo), 'data-sebo-yaz'));
$gv = $_ac($_yz);
$_kutular = preg_match_all('/name="sebo_yeni\[([a-z0-9_]+)\]"/', $gv, $_m) ? $_m[1] : [];
ok('izinli rol: 12 alan yazılabilir (firma dahil); Belge No / Şube / Fatura Ref salt okunur', count($_kutular) === 12 && in_array('cari_ref', $_kutular, true)
    && $_alan($gv, 'belge_no') === '1404' && $_alan($gv, 'ftr_ref') === '', json_encode($_kutular));
ok('nakliye şirketi ve depo yazarak seçilir (data-arama), kayıttaki değer seçili', preg_match('/<select name="sebo_yeni\[nakliyatci_ref\]"[^>]*data-arama>.*?<option value="13" selected>/s', $gv) === 1
    && preg_match('/<select name="sebo_yeni\[depo_ref\]"[^>]*data-arama>.*?<option value="61" selected>/s', $gv) === 1);
preg_match_all('/name="sebo_eski\[([a-z0-9_]+)\]" value="([^"]*)"/', $gv, $_m);
$_eski = array_combine($_m[1], array_map(static fn($x) => html_entity_decode($x, ENT_QUOTES), $_m[2]));
$_kay = static fn(array $yeni, array $perms): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'perms' => $perms, 'admin' => false,
    'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'sebo_eski' => $_eski, 'sebo_yeni' => $yeni + $_eski]]);
$_dzSay = static fn(): int => $say('sebo_duzeltmeler');
$g = $_kay(['sofor' => 'izinsiz'], $_yo);
ok('izinsiz istek: hiçbir şey kuyruğa girmez, neden yazılır', $_dzSay() === 0 && str_contains((string)$g['govde'], 'yetkiniz yok'));
$g = $_kay(['parti_no' => 'ON ALTI KARAKTERLİ PARTİ'], $_yz);
ok('SEBO sınırını aşan değer: hata, yazılan kutuda kalır, kuyruğa girmez', $_dzSay() === 0 && str_contains((string)$g['govde'], 'en çok 15 karakter') && str_contains((string)$g['govde'], 'value="ON ALTI KARAKTERLİ PARTİ"'), (string)$g['hata']);
$g = $_kay([], $_yz);
ok('değişiklik yoksa kuyruğa iş girmez', $_dzSay() === 0 && ($g['flash']['type'] ?? '') === 'success' && !str_contains((string)$g['flash']['msg'], 'SEBO'), json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . $g['hata']);
$g = $_kay(['sofor' => 'yeni ışık şoför', 'nakliyatci_ref' => '11'], $_yz);
$_yk = json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true);
ok('kaydet: değişen alanlar BÜYÜK HARF kuyruğa girer', array_keys($_yk['degisen'] ?? []) === ['nakliyatci_ref', 'sofor'] && $_yk['degisen']['sofor']['yeni'] === 'YENİ IŞIK ŞOFÖR'
    && $_yk['hedef_ref'] === 904 && str_contains((string)$g['flash']['msg'], 'Şoför Adı'), json_encode([$_yk, $g['flash']], JSON_UNESCAPED_UNICODE));
$gv = $_ac($_yz);
$_gr = (string)cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '904'], 'admin' => true])['govde'];
ok('yeni değer formda ve Kayıt Görünümü\'nde hemen görünür, "kaydediliyor" yazar', str_contains($gv, 'value="YENİ IŞIK ŞOFÖR"') && str_contains($gv, 'kaydediliyor, birkaç saniye') && str_contains($_gr, 'YENİ IŞIK ŞOFÖR') && str_contains($_gr, 'kaydediliyor, birkaç saniye'));
$db->exec("DELETE FROM sebo_duzeltmeler"); $db->exec("DELETE FROM sebo_sync_jobs WHERE modul = 'yukleme_duzelt'");

echo "\n=== 7d. v761: ihracat faturası olan yükleme SEBO'daki gibi tümden kilitli ===\n";
$db->exec('UPDATE sebo_yukleme_fisleri SET ftr_ref = 7001 WHERE sebo_ref = 904');
$_yr = ['records.read', 'records.loading.read', 'muhasebe.sebo_yukleme_fisleri.read', 'records.edit', 'records.loading.edit'];
$_ftrGor = static fn(array $perms): string => (string)cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '904'], 'admin' => false, 'perms' => $perms])['govde'];
$gv = $_ac($_yz);
ok('Düzenle: neden yazar, hiçbir kutu yazılmaz, paletler kapalı, Güncelle yok', str_contains($gv, 'data-fatura-kilidi') && str_contains($gv, 'Fatura Ref 7001') && !str_contains($gv, 'data-sebo-yaz')
    && preg_match('/class="card fatura-kilitli" inert/', $gv) === 1 && !str_contains($gv, 'btn-lg" type="submit"') && $_alan($gv, 'ftr_ref') === '7001');
ok('Faturayı aç bağlantısı yalnız faturayı görebilende', !str_contains($gv, '>Faturayı aç</a>') && str_contains($_ac([...$_yz, 'muhasebe.sebo_ihracat_faturalari.read']), 'ihracat_maliyet.php?ref=7001">Faturayı aç</a>'));
$_gv = $_ftrGor($_yr);
ok('Kayıt Görünümü: neden yazar, satırlar tıklanmaz, pencere yok', str_contains($_gv, 'data-fatura-kilidi') && !str_contains($_gv, 'data-palet-sec') && !str_contains($_gv, 'id="pmOverlay"'));
$g = $_duzAc($_yr);
ok('v766: listedeki Düzelt faturalı yüklemede formu açmaz, görünüm nedeni gösterir', !preg_grep('/record_edit\.php/', (array)$g['basliklar']) && str_contains((string)$g['govde'], 'data-fatura-kilidi'), json_encode($g['basliklar']));
$_say0 = $say('audit_log');
$g = $_kay(['sofor' => 'kilitli deneme', 'cari_ref' => '12'], $_yz);
ok('başlık kaydı reddedilir: kuyruğa girmez, neden söylenir', $_dzSay() === 0 && ($g['flash']['type'] ?? '') === 'error' && str_contains((string)$g['flash']['msg'], 'Fatura Ref 7001'), json_encode($g['flash'], JSON_UNESCAPED_UNICODE));
$_fp = $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p1['id'])->fetch();
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_edit.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'pallets' => [$_gonder($_fp, ['brut_kg' => '801'])]], 'perms' => $_yt]);
$g2 = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'yukleme_palet_kaydet.php', 'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'pallets' => [$_gonder($_fp, ['brut_kg' => '801'])]], 'perms' => $_yt]);
ok('palet kaydı da reddedilir (form ve pencere)', $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p1['id'])->fetch() === $_fp && $g2['kod'] === 409 && str_contains((string)$g2['govde'], 'Fatura Ref 7001') && $say('audit_log') === $_say0, $g2['kod'] . (string)$g2['govde']);
$db->exec('UPDATE sebo_yukleme_fisleri SET ftr_ref = NULL WHERE sebo_ref = 904');
ok('fatura kalkınca kilit kendiliğinden açılır', str_contains($_ac($_yz), 'data-sebo-yaz') && !str_contains($_ac($_yz), 'data-fatura-kilidi') && str_contains($_ftrGor($_yr), 'data-palet-sec'));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);

echo "\n=== 7a-2. v767: Yükleme Planları ▸ listesinde satıra tıklayınca palet penceresi ===\n";
$_pt = ['records.read', 'records.loading.read', 'muhasebe.sebo_yukleme_fisleri.read', 'records.edit', 'records.loading.edit'];
$_pen = static fn(array $get, array $perms): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'yukleme_palet_pencere.php', 'get' => $get, 'admin' => false, 'perms' => $perms]);
$_ned = static fn(array $g): string => preg_match('#<p class="rec-pencere-neden">(.*?)</p>#s', (string)$g['govde'], $_m) ? html_entity_decode($_m[1], ENT_QUOTES) : '(neden yok) kod ' . $g['kod'] . ' ' . $g['hata'];
$_det = static fn(array $perms): string => (string)(json_decode((string)cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'records.php', 'get' => ['detay' => 's904'], 'admin' => false, 'perms' => $perms])['govde'], true)['html'] ?? '');
$_dh = $_det($_pt); $_do = $_det(array_slice($_pt, 0, 3));
ok('▸ alt liste: üç satırın tamamı tıklanır, fiş numarası bağlantı değil', substr_count($_dh, 'data-palet-pencere="sebo=904&amp;satir=') === 3 && str_contains($_dh, 'satir=9401"') && str_contains($_dh, '1101') && !str_contains($_dh, '<a '), mb_substr($_dh, 0, 600));
ok('▸ alt liste: yalnız görme yetkisinde satır tıklanmaz, bağlantı da yok', str_contains($_do, '1101') && !str_contains($_do, 'data-palet-pencere') && !str_contains($_do, '<a '));
$g = $_pen(['sebo' => '904', 'satir' => '9401'], $_pt); $_pg = $_pi((string)$g['govde']);
ok('pencere: yalnız o satırın paleti, çerçeve formu, menü ve üst çubuk yok', $g['kod'] === 200 && count($_pg) === 1 && (int)$_pg[0]['sebo_pid'] === (int)$_p1['id'] && str_contains((string)$g['govde'], 'data-cerceve="1"')
    && substr_count((string)$g['govde'], 'id="pmOverlay"') === 1 && str_contains((string)$g['govde'], 'assets/app.js') && !str_contains((string)$g['govde'], 'class="topbar') && !str_contains((string)$g['govde'], 'bottomnav"'), $g['kod'] . $g['hata'] . mb_substr((string)$g['govde'], 0, 300));
ok('pencere: düzenleme yetkisi yoksa 403', $_pen(['sebo' => '904', 'satir' => '9401'], array_slice($_pt, 0, 3))['hata'] === 'RuntimeException: forbidden: yetki: records.edit');
ok('pencere: SEBO görünüm yetkisi yoksa 403', str_contains((string)$_pen(['sebo' => '904', 'satir' => '9401'], ['records.read', 'records.loading.read', 'records.edit', 'records.loading.edit'])['hata'], 'forbidden'));
ok('pencere: fişsiz satır nedenini yazar', str_contains($_ned($_pen(['sebo' => '904', 'satir' => '9403'], $_pt)), 'palet fişinden gelmiyor'), $_ned($_pen(['sebo' => '904', 'satir' => '9403'], $_pt)));
ok('pencere: yüklemede olmayan satır nedenini yazar', str_contains($_ned($_pen(['sebo' => '904', 'satir' => '1'], $_pt)), 'yüklemede bulunamadı'));
ok('pencere: bilinmeyen kayıt 404', $_pen(['yukleme' => '999999', 'palet' => '1'], $_pt)['kod'] === 404);
$db->exec('UPDATE sebo_yukleme_fisleri SET ftr_ref = 7001 WHERE sebo_ref = 904');
$g = $_pen(['sebo' => '904', 'satir' => '9401'], $_pt);
ok('pencere: faturalı yükleme düzenlenmez, neden yazar', str_contains($_ned($g), 'Fatura Ref 7001') && !str_contains((string)$g['govde'], 'palletsInit'), $_ned($g));
$db->exec('UPDATE sebo_yukleme_fisleri SET ftr_ref = NULL WHERE sebo_ref = 904');
$_bagD = $db->query('SELECT * FROM sebo_palet_bag WHERE loading_record_id = ' . $r1)->fetch();
$db->exec("UPDATE sebo_palet_bag SET durum = 'iptal' WHERE loading_record_id = $r1");
ok('pencere: iptal edilmiş palet fişi nedenini yazar (v759: sessiz kalmaz)', !str_contains($_ned($g = $_pen(['sebo' => '904', 'satir' => '9401'], $_pt)), '(neden yok)'), $_ned($g));
$db->prepare("UPDATE sebo_palet_bag SET durum = ? WHERE loading_record_id = $r1")->execute([$_bagD['durum']]);
$_c0 = $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p1['id'])->fetch(); $_c2 = $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p2['id'])->fetch();
$_cKay = static fn(string $brut): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'yukleme_palet_kaydet.php', 'perms' => $_yt,
    'post' => ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h, 'cerceve' => '1', 'pallets' => [$_gonder($_c0, ['brut_kg' => $brut])]]]);
$g = $_cKay('911');
ok('çerçeveden kaydet: yalnız o palet güncellenir, sayfaya bildirim bırakılmaz', (json_decode((string)$g['govde'], true)['ok'] ?? false) === true && (json_decode((string)$g['govde'], true)['degisti'] ?? null) == 1 && empty($g['flash'])
    && abs((float)$tek('SELECT brut_kg FROM loading_pallets WHERE id = ?', [(int)$_p1['id']]) - 911) < 0.001 && $db->query('SELECT * FROM loading_pallets WHERE id = ' . (int)$_p2['id'])->fetch() === $_c2, $g['kod'] . $g['hata'] . mb_substr((string)$g['govde'], 0, 300));
$_cKay((string)$_c0['brut_kg']);

echo "\n=== 7a. v700: satıra tıklayınca palet penceresi ===\n";
$_uc = static fn(array $post, array $ek = []): array => cari_t_istek($ek + ['on_yukle' => ['role_data_scope.php'], 'dosya' => 'yukleme_palet_kaydet.php', 'post' => $post + ['csrf' => 'test-csrf-belirteci', 'id' => (string)$h], 'perms' => $_yt]);
$_al = static fn(int $id): array => (array)$db->query('SELECT * FROM loading_pallets WHERE id = ' . $id)->fetch();
$db->prepare("UPDATE loading_pallets SET size = '40', urun_cesidi = 'HİCAZ', islendi = 1 WHERE id = ?")->execute([(int)$_p1['id']]);
$_v1 = $_al((int)$_p1['id']);
$_rv = static fn(array $perms): string => (string)cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '904'], 'admin' => false, 'perms' => $perms])['govde'];
$_sg = ['records.read', 'records.loading.read', 'muhasebe.sebo_yukleme_fisleri.read'];
$gv = $_rv([...$_sg, 'records.edit', 'records.loading.edit']);
ok('düzenleme yetkisiyle: bağlı iki satır tıklanır (tablo + kart), bağsız satır tıklanmaz; pencere ve tek palet formu var', substr_count($gv, 'data-palet-sec="' . (int)$_p1['id'] . '"') === 2 && substr_count($gv, 'data-palet-sec="') === 4
    && str_contains($gv, 'data-tek-palet="1"') && substr_count($gv, 'id="pmOverlay"') === 1, mb_substr($gv, 0, 300));
$_gs = $_rv($_sg);
ok('yalnız görme yetkisiyle: satır tıklanmaz, pencere yok, fiş numarası bağlantı kalır', str_contains($_gs, 'rv-sebo-tablo') && !str_contains($_gs, 'data-palet-sec') && !str_contains($_gs, 'id="pmOverlay"') && str_contains($_gs, 'record_view.php?id=' . $r1), mb_substr($_gs, 0, 300));
$g = $_uc(['pallets' => [1 => $_gonder($_v1, ['brut_kg' => '940', 'size' => 'X', 'urun_cesidi' => 'X', 'islendi' => '0'])]]);
$_v2 = $_al((int)$_p1['id']);
ok('kaydet: tek palet yerinde güncellenir; Size, Cinsi ve Raporlandı kayıttaki değerle kalır', (json_decode((string)$g['govde'], true)['ok'] ?? false) === true && abs((float)$_v2['brut_kg'] - 940) < 0.001
    && $_v2['size'] === '40' && $_v2['urun_cesidi'] === 'HİCAZ' && (int)$_v2['islendi'] === 1 && $say('loading_pallets') === $palet0, $g['kod'] . ' ' . $g['hata'] . mb_substr((string)$g['govde'], 0, 400));
$gv = $_rv([...$_sg, 'records.edit', 'records.loading.edit']);
ok('kaydedilen değer ekranda görünür, "düzeltildi" önceki brütü söyler; toplam da değişir', str_contains($gv, '<td class="num">940</td>') && preg_match('/title="Önceki: [^"]*Brüt KG 900/u', $gv) === 1
    && str_contains($gv, '<strong>' . fmt_kg(940 + (float)$_al((int)$_p2['id'])['brut_kg'] + 900) . '</strong>'));
require_once dirname(__DIR__) . '/config/yukleme_sebo_gorunum.php';
$_lb = sebo_ye_plan_satirlari($db, [904]); $_l0 = $_lb[904];
ysg_liste_uygula($db, $_lb);
$_rvT = ysg_veri($db, 904)['toplam'];
ok('Yükleme Planları listesi ve detayı da düzeltilmiş brütü gösterir (başlık yalnız fark kadar değişir)', abs((float)$_lb[904]['darali'] - (float)$_l0['darali'] - 40) < 0.001
    && abs(array_sum(array_column($_lb[904]['satirlar'], 'darali')) - (float)$_rvT['darali']) < 0.001 && str_contains(ypl_detay_sebo($_lb[904]), 'düzeltildi'), json_encode([$_l0['darali'], $_lb[904]['darali'], $_rvT]));
$_ucAd = (string)$_v2['urun_cinsi'];
$db->prepare("UPDATE loading_pallets SET urun_cinsi = 'KARTIN ESKİ ADI' WHERE id = ?")->execute([(int)$_p1['id']]);
$_ad = array_column(ysg_veri($db, 904)['satirlar'], 'stok_ad');
ok('ürün kartının adı sonradan değiştiyse eski ad düzeltme sayılmaz', !in_array('KARTIN ESKİ ADI', $_ad, true), json_encode($_ad, JSON_UNESCAPED_UNICODE));
$db->prepare('UPDATE loading_pallets SET urun_cinsi = ? WHERE id = ?')->execute([$_ucAd, (int)$_p1['id']]);
$db->exec("INSERT INTO material_definitions (type, name, unit_dara_kg, is_active) VALUES ('kosebent', 'PASİF KÖŞEBENT', 1, 0)");
$_pm = (int)$db->lastInsertId();
$_ml = array_column(malzeme_listesi_kullanilanla([['materials' => [['material_id' => $_pm]]]]), 'name');
ok('palette kayıtlı pasif malzeme pencere listesinde kalır, kullanılmayan pasif gelmez', in_array('PASİF KÖŞEBENT', $_ml, true) && !in_array('PASİF KÖŞEBENT', array_column(malzeme_listesi_kullanilanla([]), 'name'), true));
$db->exec('DELETE FROM material_definitions WHERE id = ' . $_pm);
$_r = static fn(array $g): bool => (json_decode((string)$g['govde'], true)['ok'] ?? null) !== true;
$_h0 = json_encode([$_al((int)$_p1['id']), $_al((int)$_p3['id'])]);
$_red = ['başka fişin paleti' => $_uc(['pallets' => [$_gonder($_al((int)$_p3['id']), ['brut_kg' => '1'])]]), 'yeni palet' => $_uc(['pallets' => [['kasa_adeti' => '5', 'brut_kg' => '100']]]),
    'dara brütten büyük' => $_uc(['pallets' => [$_gonder($_v2, ['brut_kg' => '10'])]]), 'SEBO yüklemesi olmayan kayıt' => $_uc(['id' => (string)$r1, 'pallets' => [$_gonder($_v2, ['brut_kg' => '930'])]]),
    'düzenleme yetkisi yok' => $_uc(['pallets' => [$_gonder($_v2, ['brut_kg' => '930'])]], ['admin' => false, 'perms' => $_sg]), 'SEBO görme yetkisi yok' => $_uc(['pallets' => [$_gonder($_v2, ['brut_kg' => '930'])]], ['admin' => false, 'perms' => $_yt])];
ok('reddedilenler hiçbir şey yazmaz', !array_filter($_red, static fn($g) => !$_r($g)) && json_encode([$_al((int)$_p1['id']), $_al((int)$_p3['id'])]) === $_h0, json_encode(array_map(static fn($g) => [$g['kod'], mb_substr((string)$g['govde'], 0, 120)], $_red), JSON_UNESCAPED_UNICODE));
$db->prepare("UPDATE loading_records SET locked_at = '2026-12-20 11:00:00' WHERE id = ?")->execute([$h]);
$g = $_uc(['pallets' => [$_gonder($_v2, ['brut_kg' => '930'])]], ['admin' => false, 'perms' => [...$_yt, 'muhasebe.sebo_yukleme_fisleri.read']]);
ok('kilitli yüklemede kilit açma yetkisi olmadan kaydedilmez', $g['kod'] === 403 && abs((float)$_al((int)$_p1['id'])['brut_kg'] - 940) < 0.001, $g['kod'] . ' ' . mb_substr((string)$g['govde'], 0, 200));
$db->prepare('UPDATE loading_records SET locked_at = NULL WHERE id = ?')->execute([$h]);

echo "\n=== 7a2. v759: palet fişi olan her satır tıklanır; tıklanamayanın nedeni yazar ===\n";
$_yd = [...$_sg, 'records.edit', 'records.loading.edit'];
$_ac5 = static fn(array $ek): string => (string)cari_t_istek($ek + ['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '905'], 'admin' => false])['govde'];
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);   // ayna yazılır, eşleştirici henüz sırasına gelmemiş gibi
$_dt = static fn(int $ref, array $ek): array => ['detay' => [$ek + ['ref' => $ref * 10, 'cari_ref' => 12, 'stok_ref' => 21, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '60', 'darali' => '900.0000', 'dara' => '133.0000', 'safi' => '767.0000']]];
sebo_kopru_palet($db, ['satirlar' => [$fis(111), $fis(112), $fis(113, $_dt(113, ['stok_ref' => 29])), $fis(114, ['cari_ref' => null]), $fis(115, ['tarih' => '2026-09-01'])]]);
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(905, [$satir(9501, 1, 111), $satir(9502, 2, 112), $satir(9503, 3, 113), $satir(9504, 4, 114), $satir(9505, 5, 115), $satir(9506, 6, 999), $satir(9507, 7, 0)])]]);
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
$_k0 = $say('loading_records');
$gv = $_ac5(['perms' => $_sg]);
ok('yalnız görme yetkisiyle açmak palet fişi kaydı açmaz, neden kutusu yok', $say('sebo_palet_bag', 'sebo_ref BETWEEN 111 AND 115') === 0 && !str_contains($gv, 'ysg-tiklanmayan') && $say('loading_records') === $_k0 + 1);
$gv = $_ac5(['perms' => $_yd]);
$_p5 = static fn(int $ref): int => (int)$tek('SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_ref = ?', [$ref]);
ok('düzenleme yetkisiyle: bekleyen iki fiş açılışta eşlenir ve hemen tıklanır', $_p5(111) > 0 && $_p5(112) > 0 && substr_count($gv, 'data-palet-sec="' . $_p5(111) . '"') === 2
    && substr_count($gv, 'data-palet-sec="' . $_p5(112) . '"') === 2 && substr_count($gv, 'data-palet-sec="') === 4, mb_substr($gv, 0, 300));
$_ku = preg_match('/<div class="ysg-tiklanmayan no-print">.*?<\/div>/s', $gv, $_m) === 1 ? html_entity_decode($_m[0], ENT_QUOTES) : '';
ok('eşleşmeyenin nedeni yazar: eksik kart, boş müşteri, kapsam öncesi, gelmemiş fiş', str_contains($_ku, '<b>1113</b> · Eşlenmemiş kart: Ürün') && str_contains($_ku, "<b>1114</b> · SEBO'daki fişte müşteri boş.")
    && str_contains($_ku, '<b>1115</b> · Fiş tarihi eşleme başlangıcından (01.10.2026) önce.') && str_contains($_ku, "<b>ref 999</b> · Palet fişi SEBO'dan henüz gelmedi."), $_ku);
ok('fişsiz (fason) satır ve tıklanan fiş kutuda yok; eşleme bağlantısı yalnız yöneticide', substr_count($_ku, '<li>') === 4 && !str_contains($_ku, '1111') && !str_contains($_ku, 'sebo_esleme.php')
    && str_contains($_ac5(['admin' => true, 'perms' => $_yd]), 'sebo_esleme.php?sekme=palet_gecis#eslesmeyen'), $_ku);
$_d0 = (int)$tek('SELECT deneme_sayisi FROM sebo_palet_bag WHERE sebo_ref = 113');
$_ac5(['perms' => $_yd]);
ok('yeniden açmak 10 dk dolmadan tekrar denemez', (int)$tek('SELECT deneme_sayisi FROM sebo_palet_bag WHERE sebo_ref = 113') === $_d0 && $_d0 === 1);
$db->prepare('UPDATE loading_pallets SET brut_kg = 955 WHERE id = ?')->execute([$_p5(111)]);
$_ac5(['perms' => $_yd]);
ok('bizde düzeltilen palete dokunulmaz', abs((float)$tek('SELECT brut_kg FROM loading_pallets WHERE id = ?', [$_p5(111)]) - 955) < 0.001);
$_h5 = (int)syk_kayit_id($db, 905);
$g = $_uc(['id' => (string)$_h5, 'pallets' => [$_gonder($_al($_p5(112)), ['brut_kg' => '945'])]]);
ok('yeni eşlenen palet pencereden kaydedilir', (json_decode((string)$g['govde'], true)['ok'] ?? false) === true && abs((float)$_al($_p5(112))['brut_kg'] - 945) < 0.001, $g['kod'] . ' ' . $g['hata'] . mb_substr((string)$g['govde'], 0, 300));
ok('kutusuz yükleme: bütün fişler tıklanıyorsa neden kutusu çıkmaz', !str_contains($_rv($_yd), 'ysg-tiklanmayan'));

// Köprü okuması sürerken plan açılır: çift kayıt olmaz, sonradan gelen okuma aynı kaydı kullanır
$_ac6 = static fn(bool $y = false): string => (string)cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '906'], 'admin' => $y, 'perms' => $_yd])['govde'];
$_fk = static fn(): int => $say('loading_records', "parti_no IN ('P-121', 'P-122')");
$_bg = static fn(int $ref): int => (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = ?', [$ref]);
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(906, [$satir(9601, 1, 121), $satir(9602, 2, 122)])]]);
$gv = $_ac6(true);   // depo kapsamlı kullanıcı, deposu belli olmayan (hiç fişi gelmemiş) yüklemeyi zaten göremez
ok('okuma sürüyor, yükleme geldi fişler gelmedi: kayıt açılmaz, neden yazar', $_fk() === 0 && !str_contains($gv, 'data-palet-sec="') && str_contains($gv, 'henüz gelmedi'));
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
sebo_kopru_palet($db, ['satirlar' => [$fis(121)]]);
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
$gv = $_ac6(); $_b121 = $_bg(121);
ok('fişlerin yarısı geldi: gelen tıklanır, gelmeyen bekler', $_b121 > 0 && $_fk() === 1 && substr_count($gv, 'data-palet-sec="') === 2 && str_contains($gv, 'henüz gelmedi'));
sebo_kopru_palet($db, ['satirlar' => [$fis(121), $fis(122)]]);
$gv = $_ac6(); $_ac6();
ok('okuma bitti: ikisi de tıklanır, her fişin tek kaydı var, ilk kayıt aynı', $_fk() === 2 && $_bg(121) === $_b121 && $say('sebo_palet_bag', 'sebo_ref IN (121, 122)') === 2
    && $say('loading_pallets', 'loading_record_id IN (?, ?)', [$_b121, $_bg(122)]) === 2 && substr_count($gv, 'data-palet-sec="') === 4 && !str_contains($gv, 'ysg-tiklanmayan'));
sebo_kopru_palet($db, ['satirlar' => [$fis(121, $_dt(121, ['adet' => '64', 'darali' => '960.0000', 'safi' => '827.0000']))]]);
ok('açılıştan sonra SEBO\'da değişen fiş aynı kaydı günceller', $_fk() === 2 && $_bg(121) === $_b121 && abs((float)$tek('SELECT brut_kg FROM loading_pallets WHERE loading_record_id = ?', [$_b121]) - 960) < 0.001);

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
ok('record_view: başlıkta maliyet uygunluğu kapalı', str_contains($rv, "\$_syk_ref === null && !\$_yy_baslik && can_maliyet('read')"));

siparis_test_bitir();
