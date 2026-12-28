<?php
// =========================================================
// scripts/sebo_palet_esleme_smoke.php — SEBO palet fişi → Palet Fişleri eşleştiricisi (Firebird GEREKMEZ; geçici SQLite, uydurma veri)
//   php scripts/sebo_palet_esleme_smoke.php → çıkış kodu 0 = hepsi geçti
// Kapsam: 1 şema (yalnız CREATE, idempotent, anahtarlar KAPALI) · 2 anahtar kapalıyken ayna yazımı loading_* tablolarına DOKUNMAZ ·
//   3 açılınca yeni fiş → kayıt + palet + satır bağı · 4 kart eşlemesi eksik → kayıt açılmaz, sarı, eksik kart yazılır; eşleme sonra tamamlanınca açılır ·
//   5 SEBO değişikliği → bizdeki kayıt güncellenir, önceki değer saklanır · 6 karışık palet (2 detay → 2 satır, palet kartı yalnız ilk satırda) ·
//   7 iptal → satırlar kalkar, bağ "iptal" · 8 silme → çöp kutusu, HKS bağlı kayıt satırı korunur · 9 kapsam (1 Ekim öncesi açılmaz) ·
//   10 çöp 30 gün temizliği · 11 tetik hiç hata fırlatmaz · 12 statik: Firebird'e yazma yok, DDL'de ALTER/DROP/FK yok.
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
$db->exec('ALTER TABLE customs_declarations ADD COLUMN loading_record_id INT NULL'); // test şeması (SQLite)

$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$satir = static function (string $q, array $p = []) use ($db): array { $st = $db->prepare($q); $st->execute($p); return $st->fetch(PDO::FETCH_ASSOC) ?: []; };
$say = static fn(string $t, string $w = '1=1', array $p = []): int => siparis_test_say($db, $t, $w, $p);

echo "=== 1. Şema ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
ok('kurulum öncesi sebo_pe_hazir false', !sebo_pe_hazir($db));
$r = sebo_pe_migrate($db);
ok('9 tablo oluşturuldu (yükleme kilidi + v686 başlık bağı + v693 araç yükleme fişi + v706 yeni palet fişi + v708 yeni yükleme bağı dahil)', count(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu')) === 9);
ok('ikinci çalıştırma: hepsi "var"', array_unique(array_column(sebo_pe_migrate($db), 'durum')) === ['var']);
ok('DDL: ALTER / DROP / FOREIGN KEY yok', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_pe_tablolar())));
ok('eşleştirici ve SEBO yazma anahtarı varsayılan KAPALI', !sebo_pe_acik($db) && !sebo_pe_yazma_acik($db));
ok('başlangıç varsayılanı 2026-10-01', sebo_pe_baslangic($db) === '2026-10-01');

// Kartlar: SEBO kartları + yerel kartlar + eşleme
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('M1', 'ÖRNEK İHRACAT LTD', 'musteri', 1), ('T1', 'ÖRNEK ÜRETİCİ', 'tedarikci', 1)");
$musteri = (int)$tek("SELECT id FROM cari_kartlar WHERE kod = 'M1'"); $uretici = (int)$tek("SELECT id FROM cari_kartlar WHERE kod = 'T1'");
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip) VALUES ('U1', 'NAR', 'urun'), ('U2', 'LİMON', 'urun'), ('P1', 'EURO PALET', 'ambalaj'), ('K1', 'PLASTİK KASA', 'ambalaj')");
$nar = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'U1'"); $limon = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'U2'");
$palet = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'P1'"); $kasa = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'K1'");
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('D1', 'MERKEZ DEPO')");
$depo = (int)$tek("SELECT id FROM depolar WHERE kod = 'D1'");
$kartEkle = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES (?, ?, ?, '', ?)");
foreach ([['cari', 11, 'ORNEK IHRACAT'], ['cari', 12, 'ORNEK URETICI'], ['stok', 21, 'NAR'], ['stok', 22, 'LIMON'], ['palet', 31, 'EURO'], ['ambalaj', 41, 'KASA'], ['sube', 51, 'MERKEZ']] as [$t, $ref, $ad]) $kartEkle->execute([$t, (string)$ref, $ref, $ad]);
$esle = $db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES (?, ?, ?, ?, 1)");
foreach ([['cari', 11, 'cari_kartlar', $musteri], ['cari', 12, 'cari_kartlar', $uretici], ['stok', 21, 'stok_kartlar', $nar], ['palet', 31, 'stok_kartlar', $palet], ['ambalaj', 41, 'stok_kartlar', $kasa], ['sube', 51, 'depolar', $depo]] as $e) $esle->execute($e);

$fis = static fn(int $ref, array $ek = [], ?array $detay = null): array => $ek + [
    'ref' => $ref, 'tarih' => '2026-12-18', 'belge_no' => 1000 + $ref, 'parti_no' => 'P-' . $ref, 'cari_ref' => 11, 'palet_ref' => 31, 'plt_dara' => '25.0000',
    'aciklama' => '375-430', 'aciklama2' => 'KALINTILI', 'yukleme_ref' => null, 'sube_ref' => 51, 'trn_sube_ref' => null,
    'user_name' => 'SEBOKUL1', 'user_act' => 'Eklendi', 'user_time' => '2026-12-18 10:00:00',
    'detay' => $detay ?? [['ref' => $ref * 10, 'cari_ref' => 12, 'stok_ref' => 21, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '60', 'darali' => '900.0000', 'dara' => '133.0000', 'safi' => '767.0000']],
];

echo "\n=== 2. Anahtar kapalı: ayna çalışır, Palet Fişleri'ne dokunulmaz ===\n";
$r = sebo_kopru_palet($db, ['satirlar' => [$fis(1)]]);
ok('ayna yazıldı (yeni 1), eşleme sonucu yok', $r['yeni'] === 1 && !isset($r['esleme']));
ok('loading_records / loading_pallets / bağ BOŞ', $say('loading_records') === 0 && $say('loading_pallets') === 0 && $say('sebo_palet_bag') === 0);

echo "\n=== 3. Anahtar açık: yeni fiş → kayıt ===\n";
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
ok('eşleştirici açık', sebo_pe_acik($db));
$r = sebo_kopru_palet($db, ['satirlar' => [$fis(2)]]);
ok('tetik: bekleyen 2 fiş işlendi (anahtar kapalıyken gelen dahil), ikisi eşleşti', ($r['esleme']['islenen'] ?? 0) === 2 && ($r['esleme']['eslesti'] ?? 0) === 2, json_encode($r));
$b = $satir('SELECT * FROM sebo_palet_bag WHERE sebo_ref = 2');
$k = $satir('SELECT * FROM loading_records WHERE id = ?', [(int)$b['loading_record_id']]);
$p = $satir('SELECT * FROM loading_pallets WHERE loading_record_id = ?', [(int)$b['loading_record_id']]);
ok('bağ: eslesti, SEBO belge no ve palet darası saklı', $b['durum'] === 'eslesti' && (int)$b['sebo_belge_no'] === 1002 && (float)$b['plt_dara'] === 25.0);
ok('kayıt: tarih, müşteri ünvanı, parti, ürün adı', $k['tarih'] === '2026-12-18' && $k['firma'] === 'ÖRNEK İHRACAT LTD' && $k['parti_no'] === 'P-2' && $k['urun'] === 'NAR');
ok('palet: adet/daralı/dara/safi aynen', (int)$p['kasa_adeti'] === 60 && (float)$p['brut_kg'] === 900.0 && (float)$p['dara_kg'] === 133.0 && (float)$p['net_kg'] === 767.0);
ok('palet: açıklama-1/2, müstahsil, palet + kasa kartı, depo', $p['aciklama1'] === '375-430' && $p['aciklama2'] === 'KALINTILI' && (int)$p['mustahsil_id'] === $uretici
    && $p['mustahsil_ad'] === 'ÖRNEK ÜRETİCİ' && (int)$p['palet_stok_id'] === $palet && (int)$p['kasa_stok_id'] === $kasa && $p['depo'] === 'MERKEZ DEPO');
ok('satır bağı: detay REF → palet satırı', (int)$tek('SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_detay_ref = 20') === (int)$p['id']);
ok('audit: sebo_ekle kaydı', $say('audit_log', "module = 'palet_fisleri' AND action = 'sebo_ekle'") === 2);
$r = sebo_kopru_palet($db, ['satirlar' => [$fis(2)]]);
ok('aynı veri tekrar gelince hiçbir şey değişmez', $r['ayni'] === 1 && $say('loading_records') === 2 && $say('loading_pallets') === 2);

echo "\n=== 4. Kart eşlemesi eksik ===\n";
$r = sebo_kopru_palet($db, ['satirlar' => [$fis(3, [], [['ref' => 30, 'cari_ref' => 12, 'stok_ref' => 22, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '50', 'darali' => '700', 'dara' => '115', 'safi' => '585']])]]);
$b = $satir('SELECT * FROM sebo_palet_bag WHERE sebo_ref = 3');
ok('kayıt açılmadı, bağ "eslesmedi", eksik kart yazılı (Ürün LIMON)', $b['durum'] === 'eslesmedi' && $b['loading_record_id'] === null && str_contains((string)$b['hata_mesaji'], 'Ürün LIMON') && $say('loading_records') === 2);
ok('bekleyenler: 10 dk dolmadan eşleşmeyen tekrar denenmez', !in_array(3, sebo_pe_bekleyenler($db), true));
ok('bekleyenler: 10 dk sonra tekrar denenir', in_array(3, sebo_pe_bekleyenler($db, 300, time() + 601), true));
$esle->execute(['stok', 22, 'stok_kartlar', $limon]);
$r = sebo_pe_esle_ref($db, 3, true);
ok('eşleme tamamlanınca Tekrar eşle kaydı açar', $r['durum'] === 'eslesti' && (string)$tek('SELECT urun FROM loading_records WHERE id = ?', [$r['loading_record_id']]) === 'LİMON');
$r = sebo_kopru_palet($db, ['satirlar' => [$fis(4, ['cari_ref' => null])]]);
ok('müşterisi boş SEBO fişi: eslesmedi', $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 4') === 'eslesmedi');

echo "\n=== 5. SEBO'da değişiklik (SEBO geçerli) ===\n";
$rid2 = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 2');
$db->prepare("UPDATE loading_pallets SET aciklama2 = 'BİZDE DEĞİŞTİ' WHERE loading_record_id = ?")->execute([$rid2]);
sebo_kopru_palet($db, ['satirlar' => [$fis(2, ['parti_no' => 'P-2B', 'user_act' => 'Düzeltildi'], [['ref' => 20, 'cari_ref' => 12, 'stok_ref' => 21, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '62', 'darali' => '930', 'dara' => '136.6', 'safi' => '793.4']])]]);
$p = $satir('SELECT * FROM loading_pallets WHERE loading_record_id = ?', [$rid2]);
ok('aynı kayıt güncellendi (yeni kayıt açılmadı)', (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 2') === $rid2 && $tek('SELECT parti_no FROM loading_records WHERE id = ?', [$rid2]) === 'P-2B');
ok('SEBO değeri geçerli: adet 62, açıklama-2 SEBO\'daki', (int)$p['kasa_adeti'] === 62 && $p['aciklama2'] === 'KALINTILI');
ok('bizdeki önceki değer bağ tablosunda saklı', str_contains((string)$tek('SELECT onceki_yerel FROM sebo_palet_bag WHERE sebo_ref = 2'), 'BİZDE DEĞİŞTİ'));
ok('palet satırı kimliği korundu (satır bağı aynı)', (int)$tek('SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_detay_ref = 20') === (int)$p['id']);

echo "\n=== 6. Karışık palet ===\n";
$mix = [['ref' => 50, 'cari_ref' => 12, 'stok_ref' => 21, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '30', 'darali' => '450', 'dara' => '79', 'safi' => '371'],
        ['ref' => 51, 'cari_ref' => 12, 'stok_ref' => 22, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '30', 'darali' => '420', 'dara' => '54', 'safi' => '366']];
sebo_kopru_palet($db, ['satirlar' => [$fis(5, [], $mix)]]);
$rid5 = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 5');
$ps = $db->query("SELECT * FROM loading_pallets WHERE loading_record_id = $rid5 ORDER BY sira_no")->fetchAll(PDO::FETCH_ASSOC);
ok('2 detay → 2 satır, sıra 0/1', count($ps) === 2 && (int)$ps[0]['sira_no'] === 0 && (int)$ps[1]['sira_no'] === 1);
ok('palet kartı yalnız ilk satırda (fiş tek palet)', (int)$ps[0]['palet_stok_id'] === $palet && $ps[1]['palet_stok_id'] === null);
ok('ürünler satır satır', $ps[0]['urun_cinsi'] === 'NAR' && $ps[1]['urun_cinsi'] === 'LİMON');
sebo_kopru_palet($db, ['satirlar' => [$fis(5, ['user_act' => 'Düzeltildi'], [$mix[0]])]]);
ok('SEBO\'da satır silinince bizde de kalkar', $say('loading_pallets', 'loading_record_id = ?', [$rid5]) === 1 && $say('sebo_palet_bag_satir', 'sebo_ref = 5') === 1);

echo "\n=== 7. SEBO'da iptal ===\n";
sebo_kopru_palet($db, ['satirlar' => [$fis(5, ['user_act' => 'İptal'], [])]]);
$b = $satir('SELECT * FROM sebo_palet_bag WHERE sebo_ref = 5');
ok('iptal (1. adım): bağ "iptal", kayıt satırı kalır (üstü çizili), paletleri kalkar', $b['durum'] === 'iptal' && (int)$b['loading_record_id'] === $rid5 && $say('loading_records', 'id = ?', [$rid5]) === 1 && $say('loading_pallets', 'loading_record_id = ?', [$rid5]) === 0);
ok('iptal edilen fişin son hâli bağda saklı', str_contains((string)$b['onceki_yerel'], 'NAR'));
ok('iptal çöp kutusuna gitmez', $say('sebo_palet_cop') === 0);

echo "\n=== 8. SEBO'da silme ===\n";
$rid3 = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 3');
$db->prepare('INSERT INTO customs_declarations (loading_record_id) VALUES (?)')->execute([$rid2]);
$r = sebo_kopru_palet_sil($db, ['refler' => [2, 3, 5]]);
ok('silme tetikledi', ($r['esleme']['silindi'] ?? 0) === 3, json_encode($r));
ok('silinen fişler çöp kutusunda (3)', $say('sebo_palet_cop', "neden = 'sebo_silindi'") === 3 && str_contains((string)$tek('SELECT veri FROM sebo_palet_cop WHERE sebo_ref = 3'), 'LİMON'));
ok('iptalden sonra silinen fiş (2. adım): çöp kutusunda, kayıt satırı kalktı', $say('sebo_palet_cop', 'sebo_ref = 5') === 1 && $say('loading_records', 'id = ?', [$rid5]) === 0);
ok('bağsız kayıt tamamen kalktı', $say('loading_records', 'id = ?', [$rid3]) === 0 && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 3') === 'silindi');
ok('HKS beyannamesi bağlı kayıt satırı korundu, paletleri kalktı, not düşüldü', $say('loading_records', 'id = ?', [$rid2]) === 1 && $say('loading_pallets', 'loading_record_id = ?', [$rid2]) === 0
    && str_contains((string)$tek('SELECT hata_mesaji FROM sebo_palet_bag WHERE sebo_ref = 2'), 'beyanname'));

echo "\n=== 9. Kapsam ===\n";
sebo_kopru_palet($db, ['satirlar' => [$fis(6, ['tarih' => '2026-09-30'])]]);
ok('1 Ekim öncesi fiş açılmaz, bağ da yazılmaz', $say('sebo_palet_bag', 'sebo_ref = 6') === 0);
$db->exec("INSERT INTO sebo_palet_bag (sebo_ref, durum, kaynak_ozet, son_senkron) VALUES (6, 'eslesmedi', 'eski', '2026-01-01 00:00:00')");
ok('kaydı açılmamış eski bağ bekleyenlerde', in_array(6, sebo_pe_bekleyenler($db), true));
sebo_pe_esle_ref($db, 6);
ok('kapsam dışına çıkan fişin kayıtsız bağı kalkar, bekleyenlerde dönmez', $say('sebo_palet_bag', 'sebo_ref = 6') === 0 && !in_array(6, sebo_pe_bekleyenler($db, 300, time() + 601), true));

echo "\n=== 10. Çöp kutusu 30 gün ===\n";
ok('30 gün dolmadan silinmez', sebo_pe_cop_temizle($db) === 0);
ok('30 gün dolunca silinir', sebo_pe_cop_temizle($db, time() + 31 * 86400) === 3 && $say('sebo_palet_cop') === 0);

echo "\n=== 10b. Kilitli kayıt (yüklendi) ===\n";
sebo_kopru_palet($db, ['satirlar' => [$fis(7)]]);
$rid7 = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 7');
$db->prepare("UPDATE loading_records SET durum = 'yuklendi', parti_no = 'KİLİTLİ' WHERE id = ?")->execute([$rid7]);
sebo_kopru_palet($db, ['satirlar' => [$fis(7, ['parti_no' => 'P-7B', 'user_act' => 'Düzeltildi'])]]);
ok('yüklendi kaydına SEBO değişikliği uygulanmaz, bağ hatalı + kilit notu', $tek('SELECT parti_no FROM loading_records WHERE id = ?', [$rid7]) === 'KİLİTLİ'
    && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 7') === 'hatali' && str_contains((string)$tek('SELECT hata_mesaji FROM sebo_palet_bag WHERE sebo_ref = 7'), 'kilitli'));
sebo_kopru_palet_sil($db, ['refler' => [7]]);
ok('yüklendi kaydı SEBO silmesinde de korunur', $say('loading_records', 'id = ?', [$rid7]) === 1 && $say('loading_pallets', 'loading_record_id = ?', [$rid7]) === 1);

echo "\n=== 10c. Toplu eşle tekrar denemesi ===\n";
sebo_kopru_palet($db, ['satirlar' => [$fis(8, [], [['ref' => 80, 'cari_ref' => 12, 'stok_ref' => 23, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '10', 'darali' => '150', 'dara' => '20', 'safi' => '130']])]]);
ok('eksik kartlı fiş eşleşmedi', $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 8') === 'eslesmedi');
$esle->execute(['stok', 23, 'stok_kartlar', $limon]);
ok('10 dk dolmadan bekleyenlerde yok ama tekrar listesinde var', !in_array(8, sebo_pe_bekleyenler($db), true) && in_array(8, sebo_pe_tekrar_denenecekler($db), true));
$t = sebo_pe_isle($db, sebo_pe_tekrar_denenecekler($db), 300, true);
ok('zorla tekrar deneme eşler', $t['eslesti'] >= 1 && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 8') === 'eslesti');
ok('süre sınırı: 0 sn sınırda ilk fiş işlenir, kalan işaretlenir', (function () use ($db): bool { $r = sebo_pe_isle($db, [8, 8, 8], 300, true, 0.000001); return $r['islenen'] >= 1 && ($r['islenen'] === 3 || $r['kalan']); })());

echo "\n=== 10d. Eşleşmeyen fişler listesi + kart eşleyince yeniden deneme ===\n";
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip) VALUES ('U3', 'ARMUT', 'urun')");
$armut = (int)$tek("SELECT id FROM stok_kartlar WHERE kod = 'U3'");
$kartEkle->execute(['stok', '24', 24, 'ARMUT']);
$kartEkle->execute(['ambalaj', '42', 42, 'KARTON']);
$det = static fn(int $ref, int $stok, int $amb): array => [['ref' => $ref, 'cari_ref' => 12, 'stok_ref' => $stok, 'ambalaj_ref' => $amb, 'amb_dara' => '1.80', 'adet' => '10', 'darali' => '150', 'dara' => '20', 'safi' => '130']];
sebo_kopru_palet($db, ['satirlar' => [$fis(9, [], $det(90, 24, 41)), $fis(10, [], $det(100, 24, 41)), $fis(11, [], $det(110, 21, 42))]]);
$ee = sebo_pe_eslesmeyenler($db);
$k0 = $ee['kartlar'][0] ?? [];
ok('liste: 4 eşleşmeyen fiş (9, 10, 11 + müşterisi boş 4), 1 müşteri boş', $ee['fis_say'] === 4 && $ee['bos_musteri'] === 1, json_encode($ee, JSON_UNESCAPED_UNICODE));
ok('kartlar fiş sayısına göre: önce Ürün ARMUT (2 fiş), sonra Ambalaj KARTON (1 fiş)', ($k0['tur'] ?? '') === 'stok' && (int)($k0['sebo_ref'] ?? 0) === 24 && (int)$k0['fis_say'] === 2 && ($k0['ad'] ?? '') === 'ARMUT'
    && ($ee['kartlar'][1]['tur'] ?? '') === 'ambalaj' && (int)$ee['kartlar'][1]['fis_say'] === 1 && count($ee['kartlar']) === 2, json_encode($ee['kartlar'], JSON_UNESCAPED_UNICODE));
ok('eşlenmemiş kartta aynı adlı bizim kart öneri olarak gelir', ($k0['esli'] ?? true) === false && ($k0['oneri'] ?? null) === $armut, json_encode($k0, JSON_UNESCAPED_UNICODE));
ok('fiş listesi eksik kartı yazar', (function () use ($ee): bool { foreach ($ee['fisler'] as $f) if ($f['sebo_ref'] === 11) return str_contains($f['eksik'], 'KARTON'); return false; })());
$t = sebo_pe_eslesmeyen_tekrar($db, [['stok', 24]]);
ok('kart eşlenmeden yeniden deneme: 2 aday, eşleşen yok', $t['aday'] === 2 && $t['eslesti'] === 0 && $t['eslesmedi'] === 2, json_encode($t));
$esle->execute(['stok', 24, 'stok_kartlar', $armut]);
ok('liste: eşlenen kart "eşlendi" görünür', (sebo_pe_eslesmeyenler($db)['kartlar'][0]['esli'] ?? false) === true);
$t = sebo_pe_eslesmeyen_tekrar($db, [['stok', '24']]);
ok('ARMUT eşlenince yalnız onu bekleyen 2 fiş denenir ve açılır', $t['aday'] === 2 && $t['eslesti'] === 2 && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 9') === 'eslesti'
    && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 11') === 'eslesmedi', json_encode($t));
ok('bildirim cümlesi', sebo_pe_tekrar_metni($t) === ' Bekleyen 2 palet fişi yeniden denendi: 2 eşleşti.' && sebo_pe_tekrar_metni(['aday' => 0]) === '');
$t = sebo_pe_eslesmeyen_tekrar($db, null);
ok('tümü (otomatik eşleme sonrası): kalan 2 fiş denenir, kartı eksik olan eşleşmez', $t['aday'] === 2 && $t['eslesti'] === 0 && $t['eslesmedi'] === 2, json_encode($t));
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
ok('eşleme kapalıyken yeniden deneme hiçbir şey yapmaz', sebo_pe_eslesmeyen_tekrar($db, null)['aday'] === 0);
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);

echo "\n=== 10a. v759: eski eşleşmeyenler yeni fişi sırada bekletmez ===\n";
$esk = array_map(static fn(int $r): array => $fis($r, [], [['ref' => $r * 10, 'cari_ref' => 12, 'stok_ref' => 29, 'ambalaj_ref' => 41, 'amb_dara' => '1.80', 'adet' => '50', 'darali' => '700', 'dara' => '115', 'safi' => '585']]), range(2001, 2045));
sebo_kopru_palet($db, ['satirlar' => $esk]);
sebo_pe_esle_bekleyen($db);
$db->exec("UPDATE sebo_palet_bag SET son_senkron = '2026-12-01 08:00:00' WHERE sebo_ref BETWEEN 2001 AND 2045");
$db->exec("UPDATE sebo_palet_bag SET son_senkron = '2026-12-01 07:00:00' WHERE sebo_ref = 2030");
ok('hazırlık: ' . SEBO_PE_TETIK_AZAMI . ' sınırından çok eşleşmeyen fiş tekrar sırasında', $say('sebo_palet_bag', "durum = 'eslesmedi' AND sebo_ref BETWEEN 2001 AND 2045") === 45);
$r = sebo_kopru_palet($db, ['satirlar' => [$fis(2099)]]);
ok('yeni gelen fiş aynı köprü turunda eşleşir', $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 2099') === 'eslesti', json_encode($r));
$db->exec("UPDATE sebo_palet_bag SET son_senkron = '2026-12-01 08:00:00' WHERE sebo_ref BETWEEN 2001 AND 2045");
$db->exec("UPDATE sebo_palet_bag SET son_senkron = '2026-12-01 07:00:00' WHERE sebo_ref = 2030");
ok('tekrar denenecekler: en uzun süredir denenmeyen önce', (array_values(array_filter(sebo_pe_bekleyenler($db), static fn(int $x): bool => $x > 2000))[0] ?? 0) === 2030);

echo "\n=== 11. Tetik hata fırlatmaz ===\n";
$db->exec('ALTER TABLE sebo_palet_bag RENAME TO sebo_palet_bag_x');
ok('tablo bozukken tetik null döner, istisna yok', (function () use ($db): bool { try { sebo_pe_tetik($db); return true; } catch (Throwable $e) { return false; } })());
$db->exec('ALTER TABLE sebo_palet_bag_x RENAME TO sebo_palet_bag');
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
ok('anahtar kapatılınca tetik hiçbir şey yapmaz', sebo_pe_tetik($db) === null);

echo "\n=== 11b. SEBO ana sistem: silinmiş ve adı okunmamış kartların fişleri ===\n";
require_once $ROOT . '/config/sebo_ana_esleme.php';
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
$ks = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, silindi, ilk_gorulme) VALUES ('cari', ?, ?, '', ?, ?, '2026-12-01 00:00:00')");
$ks->execute(['901', 901, 'SEBODA SİLİNMİŞ MÜŞTERİ', 1]);
$ks->execute(['345', 345, '', 0]);
sebo_kopru_palet($db, ['satirlar' => [$fis(901, ['cari_ref' => 901]), $fis(902, ['cari_ref' => 345])]]);
$dr = static fn(int $ref): string => (string)$tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = ' . $ref);
ok('ikisi de önce eşleşmedi', $dr(901) === 'eslesmedi' && $dr(902) === 'eslesmedi', $dr(901) . $dr(902));
sebo_ana_tetik($db);
$ypc = $satir("SELECT c.* FROM sebo_esleme e JOIN cari_kartlar c ON c.id = e.yerel_id WHERE e.tur = 'cari' AND e.sebo_anahtar = '901'");
ok('silinmiş müşterinin karşılığı pasif açılır, fişi hemen gelir', ($ypc['unvan'] ?? '') === 'SEBODA SİLİNMİŞ MÜŞTERİ' && (int)$ypc['aktif'] === 0 && $dr(901) === 'eslesti', json_encode([$ypc['aktif'] ?? null, $dr(901)]));
ok('adı okunmamış kart uydurulmaz: fiş bekler, kart adsız listesinde', $dr(902) === 'eslesmedi' && in_array('345', array_column(sebo_ana_durum($db)['sinif']['adsiz'], 'sebo_anahtar'), true));

echo "\n=== 12. Statik ===\n";
$kod = (string)file_get_contents($ROOT . '/config/sebo_palet_esleme.php');
ok('eşleştirici Firebird\'e bağlanmaz / SEBO\'ya yazmaz', !preg_match('/ibase_|fbird_|sebo_fb_|IHRACATPALET\b/i', $kod));
ok('eşleştirici sebo_gonderim anahtarını açmaz (yalnız okur)', !str_contains($kod, "'palet_yazma_acik', '1'"));

siparis_test_bitir();
