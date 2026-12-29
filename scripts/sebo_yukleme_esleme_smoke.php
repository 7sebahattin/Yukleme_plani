<?php
// =========================================================
// scripts/sebo_yukleme_esleme_smoke.php — Yükleme Planları = SEBO araç yüklemeleri + yüklenen palet fişi kilidi
//   (Firebird GEREKMEZ; geçici SQLite, uydurma veri)   php scripts/sebo_yukleme_esleme_smoke.php → çıkış kodu 0 = hepsi geçti
// Kapsam: 1 şema (kilit tablosu ayrı listede; eşleştirici onu beklemez) · 2 araç yüklemesi gelince satırdaki palet fişleri
//   "yüklendi" olur, önceki durum saklanır · 3 kullanıcının elle kilitlediği kayıt yüklemeden çıkınca da kilitli kalır ·
//   4 bizim kilidimiz eşleştiriciyi durdurmaz (SEBO ana veritabanı) · 5 yükleme iptal / silme → kilit açılır ·
//   6 satır başka yüklemeye taşınınca kilit yükleme REF'i güncellenir · 7 kapalıyken hiçbir şey yapmaz, tetik hata fırlatmaz ·
//   8 liste / ayrıntı sorguları · 9 records.php SEBO görünümü + SEBO dışı eski kayıtlar · 10 statik: SEBO'ya yazma yok, ekranda yazma yok.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';

$db = db();
cari_t_sema_kur($db);
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'yukleme', tarih TEXT, firma TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '', urun TEXT NOT NULL DEFAULT '', durum TEXT NOT NULL DEFAULT '', locked_at TEXT NULL, locked_by INTEGER NULL, telefon TEXT NULL)");
$db->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_record_id INTEGER NOT NULL, palet_no TEXT DEFAULT '', kasa_adeti INTEGER DEFAULT 0, size TEXT DEFAULT '',
    brut_kg REAL DEFAULT 0, dara_kg REAL DEFAULT 0, net_kg REAL DEFAULT 0, kasa_cinsi_id INTEGER NULL, palet_tipi_id INTEGER NULL, urun_cinsi TEXT DEFAULT '', depo TEXT DEFAULT '', sira_no INTEGER DEFAULT 0,
    islendi INTEGER DEFAULT 0, aciklama1 TEXT NULL, aciklama2 TEXT NULL, mustahsil_id INT NULL, mustahsil_ad TEXT NULL, palet_stok_id INT NULL, kasa_stok_id INT NULL)");
$db->exec('CREATE TABLE pallet_materials (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_pallet_id INTEGER NOT NULL, material_id INTEGER NOT NULL, quantity REAL NOT NULL DEFAULT 0, total_dara_kg REAL NOT NULL DEFAULT 0)');
$db->exec('ALTER TABLE customs_declarations ADD COLUMN loading_record_id INT NULL');

$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$say = static fn(string $t, string $w = '1=1', array $p = []): int => siparis_test_say($db, $t, $w, $p);
$durum = static fn(int $rid): string => (string)$tek('SELECT durum FROM loading_records WHERE id = ?', [$rid]);

echo "=== 1. Şema ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
ok('kurulum öncesi kilit tablosu yok', !sebo_ye_hazir($db));
$r = sebo_pe_migrate($db);
ok('SEBO Palet Eşleme kartı kilit + başlık bağ tablosunu da kurar (9 tablo, v693: araç yükleme fişi tabloları + v706 yeni palet fişi + v708 yeni yükleme bağı dahil)', count(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu')) === 9 && in_array('yerel_yukleme_kayit', array_column($r, 'tablo'), true) && in_array('sebo_yukleme_kilit', array_column($r, 'tablo'), true) && in_array('sebo_yukleme_kayit', array_column($r, 'tablo'), true));
ok('kilit tablosu hazır; sebo_pe_tablolar onu içermez (eşleştirici yeni tabloyu beklemez)', sebo_ye_hazir($db) && !isset(sebo_pe_tablolar()['sebo_yukleme_kilit']));
ok('DDL: ALTER / DROP / FOREIGN KEY yok', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_ye_tablolar())));
ok('eşleştirici kapalıyken ekran modu kapalı, kilit eşitleyici çalışmaz', !sebo_ye_ekran_modu($db) && sebo_ye_kilit_esitle($db) === null);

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

echo "\n=== 2. Araç yüklemesi → palet fişleri yüklendi ===\n";
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
ok('eşleştirici açık + araç yükleme aynası kurulu → SEBO ekran modu', sebo_ye_ekran_modu($db));
sebo_kopru_palet($db, ['satirlar' => [$fis(101), $fis(102), $fis(103), $fis(104)]]);
$rid = static fn(int $ref): int => (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = ?', [$ref]);
[$r1, $r2, $r3, $r4] = [$rid(101), $rid(102), $rid(103), $rid(104)];
ok('4 palet fişi bizde açıldı, hiçbiri yüklendi değil', $r1 > 0 && $r4 > 0 && $say('loading_records', "durum = 'yuklendi'") === 0);
$db->prepare("UPDATE loading_records SET durum = 'yuklendi', locked_at = '2026-12-01 08:00:00' WHERE id = ?")->execute([$r3]);   // kullanıcı elle kilitledi
$y = sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(900, [$satir(9001, 1, 101), $satir(9002, 2, 102), $satir(9003, 3, 103), $satir(9004, 4, 0)])]]);
ok('ayna yazıldı', $y['yeni'] === 1);
ok('satırdaki palet fişleri yüklendi, locked_at dolu', $durum($r1) === 'yuklendi' && $durum($r2) === 'yuklendi' && $tek('SELECT locked_at FROM loading_records WHERE id = ?', [$r1]) !== null);
ok('yüklemede olmayan palet fişi açık', $durum($r4) === '');
ok('kilit kaydı: 3 palet fişi, yükleme REF 900, önceki durum saklı', $say('sebo_yukleme_kilit') === 3 && (int)$tek('SELECT yukleme_sebo_ref FROM sebo_yukleme_kilit WHERE loading_record_id = ?', [$r1]) === 900
    && $tek('SELECT onceki_durum FROM sebo_yukleme_kilit WHERE loading_record_id = ?', [$r1]) === '' && $tek('SELECT onceki_durum FROM sebo_yukleme_kilit WHERE loading_record_id = ?', [$r3]) === 'yuklendi');
ok('elle kilitlenen kaydın locked_at değeri değişmedi', $tek('SELECT locked_at FROM loading_records WHERE id = ?', [$r3]) === '2026-12-01 08:00:00');
ok('audit: sebo_yukleme_kilit özeti', $say('audit_log', "action = 'sebo_yukleme_kilit'") === 1);
ok('aynı durum tekrar eşitlenince değişiklik yok', sebo_ye_kilit_esitle($db) === ['kilitlenen' => 0, 'acilan' => 0, 'guncellenen' => 0, 'toplam' => 3]);

echo "\n=== 3–4. Kilit eşleştiriciyi durdurmaz (SEBO geçerli) ===\n";
ok('bizim kilidimiz: eşleştirici için kilitli değil', !sebo_pe_kayit_kilitli($db, $r1) && sebo_ye_kilit_bizim($db, $r1));
sebo_kopru_palet($db, ['satirlar' => [$fis(101, ['parti_no' => 'P-101B', 'user_act' => 'Düzeltildi'])]]);
ok('yüklenen palet fişine SEBO düzeltmesi işlendi, kilit korunur', $tek('SELECT parti_no FROM loading_records WHERE id = ?', [$r1]) === 'P-101B' && $durum($r1) === 'yuklendi'
    && $tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = 101') === 'eslesti');
$db->prepare("UPDATE loading_records SET durum = 'yuklendi' WHERE id = ?")->execute([$r4]);   // yüklemede olmayan, elle kilitli
ok('yüklemede olmayan elle kilitli kayıt eşleştirici için kilitli', sebo_pe_kayit_kilitli($db, $r4));
$db->prepare("UPDATE loading_records SET durum = '' WHERE id = ?")->execute([$r4]);

echo "\n=== 6. Satır başka yüklemeye taşınır ===\n";
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(900, [$satir(9001, 1, 101), $satir(9003, 3, 103)], ['user_act' => 'Düzeltildi']), $yukleme(901, [$satir(9102, 1, 102)])]]);
ok('102 yeni yüklemede: kilit REF 901, kayıt yüklendi', (int)$tek('SELECT yukleme_sebo_ref FROM sebo_yukleme_kilit WHERE loading_record_id = ?', [$r2]) === 901 && $durum($r2) === 'yuklendi');

echo "\n=== 5. Yükleme iptal / silme → kilit açılır ===\n";
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(900, [], ['user_act' => 'İptal'])]]);
ok('iptal: 101 eski hâline döndü (açık)', $durum($r1) === '' && $tek('SELECT locked_at FROM loading_records WHERE id = ?', [$r1]) === null);
ok('iptal: kullanıcının elle kilitlediği 103 kilitli kalır', $durum($r3) === 'yuklendi' && $tek('SELECT locked_at FROM loading_records WHERE id = ?', [$r3]) === '2026-12-01 08:00:00');
ok('iptal: yalnız 102 (yükleme 901) kilit kaydında', $say('sebo_yukleme_kilit') === 1);
$r = sebo_kopru_yukleme_sil($db, ['refler' => [901]]);
ok('silme: 102 açıldı, kilit kaydı boş', $r['silinen'] === 1 && $durum($r2) === '' && $say('sebo_yukleme_kilit') === 0);
ok('hiçbir kayıt silinmedi', $say('loading_records') === 4 && $say('loading_pallets') === 4);
$db->prepare("UPDATE loading_records SET durum = 'yuklendi' WHERE id = ?")->execute([$r2]);   // kullanıcı kilitledi
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(902, [$satir(9201, 1, 102)])]]);
$db->prepare("UPDATE loading_records SET durum = '' WHERE id = ?")->execute([$r2]);           // kullanıcı records.unlock ile açtı
sebo_kopru_yukleme_sil($db, ['refler' => [902]]);
ok('kullanıcının açtığı kayda dokunulmaz (yalnız kilit kaydı kalkar)', $durum($r2) === '' && $say('sebo_yukleme_kilit') === 0);
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(906, [$satir(9601, 1, 102)])]]);
ok('bizim kilidimiz locked_by boş bırakır', $durum($r2) === 'yuklendi' && $tek('SELECT locked_by FROM loading_records WHERE id = ?', [$r2]) === null && sebo_ye_kilit_bizim($db, $r2));
$db->prepare("UPDATE loading_records SET durum = 'yuklendi', locked_at = '2026-12-19 12:00:00', locked_by = 1 WHERE id = ?")->execute([$r2]);   // kullanıcı açıp kendisi kilitledi
ok('kullanıcı yeniden kilitleyince kilit onun: eşleştirici için kilitli', !sebo_ye_kilit_bizim($db, $r2) && sebo_pe_kayit_kilitli($db, $r2));
sebo_kopru_yukleme_sil($db, ['refler' => [906]]);
ok('yüklemeden çıkınca kullanıcının kilidi kalır', $durum($r2) === 'yuklendi' && (int)$tek('SELECT locked_by FROM loading_records WHERE id = ?', [$r2]) === 1 && $say('sebo_yukleme_kilit') === 0);
$db->prepare("UPDATE loading_records SET durum = '', locked_at = NULL, locked_by = NULL WHERE id = ?")->execute([$r2]);

echo "\n=== 7. Kapalı / bozuk ===\n";
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(903, [$satir(9301, 1, 104)])]]);
ok('yeniden yükleme → 104 kilitli', $durum($r4) === 'yuklendi');
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
sebo_kopru_yukleme_sil($db, ['refler' => [903]]);
ok('eşleştirici kapalıyken kilit değişmez (sonraki açılışta eşitlenir)', $durum($r4) === 'yuklendi' && sebo_ye_tetik($db) === null);
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
ok('açılınca eşitlenir', is_array(sebo_ye_tetik($db)) && $durum($r4) === '');
$db->exec('ALTER TABLE sebo_palet_bag RENAME TO sebo_palet_bag_x');
ok('tablo bozukken tetik null döner, istisna yok', (function () use ($db): bool { try { return sebo_ye_tetik($db) === null; } catch (Throwable $e) { return false; } })());
$db->exec('ALTER TABLE sebo_palet_bag_x RENAME TO sebo_palet_bag');

echo "\n=== 8. Liste / ayrıntı sorguları ===\n";
// v682: ek tablo yokken (göç kartı henüz çalıştırılmamış) ayna yine yazılır; ek alanlar sessizce atlanır
$db->exec('ALTER TABLE sebo_yukleme_ek RENAME TO sebo_yukleme_ek_x');
$ekOnce = (function () use ($db, $yukleme, $satir): ?array { try { return sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(980, [], ['sofor_tel' => '0555 000 00 00', 'tarih' => '2026-09-21'])]]); } catch (Throwable $e) { return null; } })();
ok('v682: ek tablo kurulmadan da araç yüklemesi aynası yazılır (eski ajan / göç öncesi bozulmaz)', ($ekOnce['yeni'] ?? 0) === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE sebo_ref = 980') === 1, json_encode($ekOnce));
$db->exec('ALTER TABLE sebo_yukleme_ek_x RENAME TO sebo_yukleme_ek');
$ekYuk = ['sofor_tel' => '0555 111 22 33', 'sofor_not' => 'Gümrükte bekleyecek', 'notlar' => "Birinci satır\nİkinci <satır>"];
$r8 = sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(904, [$satir(9401, 1, 101), $satir(9402, 2, 555)], $ekYuk), $yukleme(905, [$satir(9501, 1, 102)], ['tarih' => '2026-09-20']), $yukleme(980, [], ['sofor_tel' => '0555 000 00 00', 'tarih' => '2026-09-21'])]]);
ok('v682: ek alanlar başlık özetine girmez (aynı başlık "aynı" kalır, fatura taslağı yanlış "değişti" demez); ek satırı yine yazılır', $r8['yeni'] === 2 && $r8['ayni'] === 1
    && $tek('SELECT sofor_tel FROM sebo_yukleme_ek WHERE sebo_ref = 980') === '0555 000 00 00', json_encode($r8));
$h904 = $tek('SELECT ozet_hash FROM sebo_yukleme_fisleri WHERE sebo_ref = 904');
ok('v682: özet hash ek alansız hesapla aynı', $h904 === sebo_yukleme_satir_normal($yukleme(904, [$satir(9401, 1, 101), $satir(9402, 2, 555)]))['baslik']['ozet_hash']);
ok('v682: Şoför telefonu / notu / notlar ek tabloya yazılır', $tek('SELECT sofor_tel FROM sebo_yukleme_ek WHERE sebo_ref = 904') === '0555 111 22 33'
    && $tek('SELECT sofor_not FROM sebo_yukleme_ek WHERE sebo_ref = 904') === 'Gümrükte bekleyecek' && $tek('SELECT notlar FROM sebo_yukleme_ek WHERE sebo_ref = 904') === "Birinci satır\nİkinci <satır>"
    && $tek('SELECT COUNT(*) FROM sebo_yukleme_ek WHERE sebo_ref = 905') == 0);
$r8b = sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(904, [$satir(9401, 1, 101), $satir(9402, 2, 555)], $ekYuk)]]);
ok('v682: değişmeyen satır yeniden yazılmaz; ek satırı tek kalır', $r8b['ayni'] === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_ek WHERE sebo_ref = 904') === 1, json_encode($r8b));
$r8c = sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(980, [], ['sofor_tel' => '0555 999 99 99', 'tarih' => '2026-09-21'])]]);
ok('v682: yalnız telefon değişince başlık değişmiş sayılmaz, ek satırı güncellenir', $r8c['ayni'] === 1 && $tek('SELECT sofor_tel FROM sebo_yukleme_ek WHERE sebo_ref = 980') === '0555 999 99 99', json_encode($r8c));
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(904, [$satir(9401, 1, 101), $satir(9402, 2, 555)])]]);
ok('v682: eski ajan (ek anahtarı yok) kayıtlı telefon / notları SİLMEZ', $tek('SELECT sofor_tel FROM sebo_yukleme_ek WHERE sebo_ref = 904') === '0555 111 22 33' && $tek('SELECT notlar FROM sebo_yukleme_ek WHERE sebo_ref = 904') === "Birinci satır\nİkinci <satır>");
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(904, [$satir(9401, 1, 101), $satir(9402, 2, 555)], ['sofor_tel' => '0555 111 22 33', 'sofor_not' => 'Gümrükte bekleyecek'])]]);
ok('v682: not okunamadığında (notlar anahtarı yok) kayıtlı not korunur', $tek('SELECT notlar FROM sebo_yukleme_ek WHERE sebo_ref = 904') === "Birinci satır\nİkinci <satır>");
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(980, [], ['sofor_tel' => '0555 999 99 99', 'sofor_not' => null, 'notlar' => 'Geçici', 'tarih' => '2026-09-21'])]]);
sebo_kopru_yukleme($db, ['satirlar' => [$yukleme(980, [], ['sofor_tel' => '0555 999 99 99', 'sofor_not' => null, 'notlar' => null, 'tarih' => '2026-09-21'])]]);
ok('v682: SEBO\'da boşaltılan not (anahtar var, değer boş) sitede de boşalır', $tek('SELECT notlar FROM sebo_yukleme_ek WHERE sebo_ref = 980') === null);
ok('v682: ek tablo göç kartında; DDL ALTER/DROP içermez', isset(sebo_yukleme_ek_tablolar()['sebo_yukleme_ek']) && !preg_match('/\b(ALTER|DROP|FOREIGN\s+KEY)\b/i', implode("\n", sebo_yukleme_ek_tablolar())));
$pl = sebo_ye_plan_satirlari($db, [904, 980]);
ok('v682: plan satırı ek alanları taşır', ($pl[904]['sofor_tel'] ?? '') === '0555 111 22 33' && ($pl[904]['sofor_not'] ?? '') === 'Gümrükte bekleyecek' && ($pl[980]['notlar'] ?? 'x') === '');
$f = sebo_ye_suzgec($db, []);
ok('süzgeç: başlangıç eşleme başlangıcı, öncesi verilemez', $f['bas'] === '2026-10-01' && sebo_ye_suzgec($db, ['bas' => '2026-01-01'])['bas'] === '2026-10-01');
$l = sebo_ye_liste($db, $f);
$refler = array_map(static fn($x) => (int)$x['sebo_ref'], $l['satirlar']);
ok('liste: silinenler yok, kapsam dışı (Eylül) yok, iptal üstte görünür', !in_array(901, $refler, true) && !in_array(905, $refler, true) && in_array(900, $refler, true) && in_array(904, $refler, true), json_encode($refler));
$s904 = array_values(array_filter($l['satirlar'], static fn($x) => (int)$x['sebo_ref'] === 904))[0];
ok('palet fişi bağı: 1 / 2 (555 bizde yok)', (int)$s904['satir_say'] === 2 && (int)$s904['bizde_say'] === 1);
ok('toplamlar iptali saymaz (sayfalama adedi iptal dahil, YÜKLEME sayısı iptalsiz)', $l['toplam']['palet'] === 2.0 && $l['adet'] === 2 && $l['canli'] === 1);
ok('süzgeç: sayfa üst sınırı', sebo_ye_suzgec($db, ['sayfa' => '99999999999'])['sayfa'] === 100000);
ok('süzgeç: cari adı (nakliyatçı) ile', sebo_ye_liste($db, sebo_ye_suzgec($db, ['cari' => 'NAKLIYAT']))['adet'] === 2 && sebo_ye_liste($db, sebo_ye_suzgec($db, ['cari' => 'YOKBOYLE']))['adet'] === 0);
ok('süzgeç: belge no ve plaka', sebo_ye_liste($db, sebo_ye_suzgec($db, ['belge' => '1404']))['adet'] === 1 && sebo_ye_liste($db, sebo_ye_suzgec($db, ['plaka' => 'DRS']))['adet'] === 2);
$d = sebo_ye_satirlar($db, 904);
ok('ayrıntı: 2 satır, 101 bizde (kayıt no), 555 yok; özet 1 ürün/ambalaj 2 palet', count($d['satirlar']) === 2 && (int)$d['satirlar'][0]['pf_bizde'] === $r1 && $d['satirlar'][1]['pf_bizde'] === null
    && count($d['ozet']) === 1 && $d['ozet'][0]['palet'] === 2);
ok('ayrıntı: silinen yükleme gösterilmez', sebo_ye_satirlar($db, 901) === null);

echo "\n=== 9. records.php ===\n";
foreach (['alici', 'bolge', 'casus_no', 'gumruk', 'sofor_adi', 'on_plaka', 'arka_plaka', 'nakliye_sirketi', 'ulasim', 'gidecek_ulke', 'fatura_no', 'created_at', 'updated_at'] as $k) $db->exec("ALTER TABLE loading_records ADD COLUMN $k TEXT NULL");
foreach (['nakliye_bedeli', 'avans', 'urun_sahibi_id'] as $k) $db->exec("ALTER TABLE loading_records ADD COLUMN $k REAL NULL");
$db->exec("INSERT INTO loading_records (type, tarih, firma, parti_no) VALUES ('yukleme', '2026-11-05', 'ESKİ PLAN FİRMA', 'ESKİ-1')");
$eskiId = (int)$db->lastInsertId();
$db->exec("INSERT INTO audit_log (user_id, action, module, record_id, created_at) VALUES (2, 'create', 'records', $eskiId, '2026-11-05 09:00:00'), (3, 'update', 'records', $eskiId, '2026-11-06 10:30:00')");
$db->exec("INSERT INTO loading_records (type, tarih, firma, parti_no) VALUES ('yukleme', NULL, 'TARİHSİZ PLAN', 'T-0')");
$tarihsizId = (int)$db->lastInsertId();
// v693: bizde Palet Fişinden Yükle ile açılan araç yükleme fişleri listelenir; paletsiz eski plan gizlenir (silinmez).
$db->exec("INSERT INTO yerel_yukleme_kayit (loading_record_id, olusturma) VALUES ($eskiId, '2026-11-05 09:00:00'), ($tarihsizId, '2026-11-05 09:00:00')");
$db->exec("INSERT INTO loading_records (type, tarih, firma, parti_no) VALUES ('yukleme', '2026-11-07', 'PALETSİZ ESKİ PLAN', 'GİZ-1')");
$gizliId = (int)$db->lastInsertId();
$g = cari_t_istek(['dosya' => 'records.php', 'get' => []]);

ok('v680: Yükleme Planları Palet Fişleri tablosu düzeninde, SEBO alanları sütun, eski alanlar sütun değil', $g['kod'] === 200 && str_contains($g['govde'], 'id="recTable"') && str_contains($g['govde'], 'class="pf-table rec-table"')
    && str_contains($g['govde'], '<th data-col="nakliyeci">Nakliye Şirketi</th>') && str_contains($g['govde'], '<th data-col="ftr_ref">Fatura Ref</th>') && str_contains($g['govde'], '<th data-col="sebo">SEBO</th>')
    && !str_contains($g['govde'], 'data-col="casus_no"') && !str_contains($g['govde'], 'data-col="alici"'), (string)$g['hata'] . mb_substr($g['govde'], 0, 300));
ok('▸ düğmesi en solda (ilk sütun), alt liste sayfada çizilmez', (bool)preg_match('/<tr id="recHead">\s*<th class="rec-exp-th" data-col="_detay"/', $g['govde']) && !str_contains($g['govde'], 'rec-detail-row') && !str_contains($g['govde'], 'rec-sebo-palet-tablo'));
ok('araç yüklemesi başına satır: SEBO 904 tek satır, palet fişi kayıtları ayrı satır değil', str_contains($g['govde'], 'data-record-id="s904"') && !str_contains($g['govde'], 'data-record-id="r' . $r1 . '"')
    && !str_contains($g['govde'], 'data-record-id="s900"') && !str_contains($g['govde'], 'data-record-id="s905"'));
ok('SEBO satırı: ünvan = eşlenen cari, eşleme kutusu Eksik 1/2', str_contains($g['govde'], 'ÖRNEK İHRACAT LTD') && str_contains($g['govde'], 'Eksik 1/2 · 1404'));
ok('v693: bizde açılan araç yükleme fişi listede, kutusu "Bizde açıldı"', str_contains($g['govde'], 'ESKİ PLAN FİRMA') && str_contains($g['govde'], 'data-record-id="r' . $eskiId . '"') && str_contains($g['govde'], '>Bizde açıldı</span>'));
ok('v693: paletsiz eski plan Yükleme Planları\'nda gizli, veritabanında duruyor', !str_contains($g['govde'], 'data-record-id="r' . $gizliId . '"') && !str_contains($g['govde'], 'PALETSİZ ESKİ PLAN') && (int)$tek('SELECT COUNT(*) FROM loading_records WHERE id = ?', [$gizliId]) === 1);
ok('v767: alt özet kartları yok; T.Kayıt 3 (1 SEBO + 2 SEBO dışı)', (bool)preg_match('/id="recCount">3</', $g['govde']) && !str_contains($g['govde'], 'data-sum=') && !str_contains($g['govde'], 'pf-kart'), (string)(preg_match('/id="recCount">(\d+)</', $g['govde'], $_m) ? $_m[1] : '?'));
ok('tarihi boş SEBO dışı plan da listede', str_contains($g['govde'], 'data-record-id="r' . $tarihsizId . '"'));
ok('SEBO dışı planın İşlem / Kullanıcı sütunu işlem kaydından (son işlem: Düzeltildi, Kullanıcı 3)', (bool)preg_match('/data-record-id="r' . $eskiId . '".*?data-col="islem" data-value="Düzeltildi".*?data-col="kullanici" data-value="Kullanıcı 3"/s', $g['govde']));
$dj = cari_t_istek(['dosya' => 'records.php', 'get' => ['detay' => 's904'], 'perms' => ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit']]);
$dv = json_decode($dj['govde'], true);
ok('▸ alt liste istenince gelir: v697 tek "Palet Fişi" sütunu; v767 numara bağlantı değil, satırın tamamı pencereyi açar; "bizdeki" sütunu ve "bizde yok" yok', is_array($dv) && ($dv['ok'] ?? false) && str_contains($dv['html'], '<th>Palet Fişi</th>') && !str_contains($dv['html'], '<a ') && str_contains($dv['html'], 'data-palet-pencere="sebo=904&amp;satir=') && str_contains($dv['html'], 'ref 555')
    && !str_contains($dv['html'], 'izdeki') && !str_contains($dv['html'], 'bizde yok') && !str_contains($dv['html'], 'bizde eşleşti') && str_contains($dv['html'], 'rec-sebo-palet-tablo'), mb_substr($dj['govde'], 0, 300));
$dj = cari_t_istek(['dosya' => 'records.php', 'get' => ['detay' => 'r' . $eskiId]]);
$dv = json_decode($dj['govde'], true);
ok('▸ SEBO dışı planın alt bilgisi gelir', is_array($dv) && ($dv['ok'] ?? false) && str_contains($dv['html'], 'rec-detail-wrap'), mb_substr($dj['govde'], 0, 300) . (string)$dj['hata']);
$dj = cari_t_istek(['dosya' => 'records.php', 'get' => ['detay' => 's99999']]);
ok('▸ olmayan kayıt 404', $dj['kod'] === 404 && str_contains($dj['govde'], '"ok":false'), 'kod ' . $dj['kod']);
$g = cari_t_istek(['dosya' => 'records.php', 'get' => [], 'admin' => false, 'perms' => ['records.loading.read', 'records.read']]);
ok('SEBO görünüm yetkisi olmayan kullanıcı Yükleme Planları\'nda bizdeki araç yükleme fişlerini görür (SEBO satırı/sütunu, palet fişi ve paletsiz plan yok)', $g['kod'] === 200 && str_contains($g['govde'], 'data-record-id="r' . $eskiId . '"') && !str_contains($g['govde'], 'data-record-id="r' . $r1 . '"') && !str_contains($g['govde'], 'data-record-id="r' . $gizliId . '"')
    && !str_contains($g['govde'], 'data-record-id="s904"') && !str_contains($g['govde'], 'data-col="sebo"'), (string)$g['hata']);
$dj = cari_t_istek(['dosya' => 'records.php', 'get' => ['detay' => 's904'], 'admin' => false, 'perms' => ['records.loading.read', 'records.read']]);
ok('SEBO görünüm yetkisi olmayan kullanıcı SEBO alt listesini alamaz', $dj['kod'] === 404, 'kod ' . $dj['kod']);
$db->exec("UPDATE sebo_palet_bag SET durum = 'hatali' WHERE loading_record_id = $r1");
$dj = cari_t_istek(['dosya' => 'records.php', 'get' => ['detay' => 's904'], 'perms' => ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit']]);
$dv = json_decode($dj['govde'], true);
ok('v697/v767: hatalı bağ rozeti gösterilmez, satır yine tıklanır (nedeni pencerede)', is_array($dv) && str_contains($dv['html'], 'data-palet-pencere="sebo=904&amp;satir=') && !str_contains($dv['html'], '>hatalı</span>'));
// ── v681: SEBO satırı Kayıt Görünümü'nde (record_view.php?sebo=REF) açılır; Belge No tek tıkla açar ──
$g = cari_t_istek(['dosya' => 'records.php', 'get' => []]);
ok('v681: SEBO satırının ayrıntısı Kayıt Görünümü (data-href + Belge No bağlantısı), eski bağlar sayfası değil', str_contains($g['govde'], 'data-href="record_view.php?sebo=904"')
    && str_contains($g['govde'], '<a class="rec-ac" href="record_view.php?sebo=904"') && !str_contains($g['govde'], 'data-href="sebo_yukleme_bag.php'));
ok('v682: Yükleme Planları\'nda Tel ve Notlar sütunları; çok satırlı not tek satır', str_contains($g['govde'], 'data-col="sofor_tel"') && str_contains($g['govde'], 'data-col="notlar"')
    && str_contains($g['govde'], '0555 111 22 33') && str_contains($g['govde'], 'Birinci satır · İkinci &lt;satır&gt;'));
ok('v681: SEBO dışı planın Belge No\'su da kendi kayıt görünümünü açar', str_contains($g['govde'], '<a class="rec-ac" href="record_view.php?id=' . $eskiId . '"'));
ok('v684: Yükleme Planları sayfa yüksekliği ilk çizimden önce verilir (tablodan önce satır içi betik)', ($ia = strpos($g['govde'], "document.getElementById('recPage')")) !== false && $ia > strpos($g['govde'], 'id="recPage"') && $ia < strpos($g['govde'], 'id="recWrap"'));
ok('v681: alt satır tablodan önce yazılır (yüklenirken zıplamaz)', strpos($g['govde'], 'id="recCount"') !== false
    && strpos($g['govde'], 'id="recCount"') < strpos($g['govde'], 'id="recWrap"'));
$rv = cari_t_istek(['dosya' => 'record_view.php', 'get' => ['sebo' => '904']]);
ok('v681/v698: record_view?sebo — Kayıt Görünümü düzeni (üst kart, Yükleme Planı, sağ özet), SEBO alanları', $rv['kod'] === 200 && str_contains($rv['govde'], 'class="ysg-ust"') && str_contains($rv['govde'], 'ÖRNEK İHRACAT LTD')
    && str_contains($rv['govde'], 'Yükleme Planı') && str_contains($rv['govde'], 'rv-sebo-tablo') && str_contains($rv['govde'], 'data-tablo="urun"')
    && str_contains($rv['govde'], '<th>Palet Fişi</th>') && !str_contains($rv['govde'], 'Bizdeki Palet Fişi') && !str_contains($rv['govde'], 'Palet Darası') && !str_contains($rv['govde'], 'Kasa Darası')
    && str_contains($rv['govde'], '<th class="num">Dara KG</th>') && str_contains($rv['govde'], 'data-record-id="s904"'), (string)$rv['hata'] . mb_substr($rv['govde'], 0, 400));
ok('v697: record_view?sebo — SEBO palet fişi no bizdeki fişe bağlantı, rozet/"bizde yok"/"bizde eşleşti" yok; eski alanlar ve Düzenle yok', str_contains($rv['govde'], 'href="record_view.php?id=' . $r1 . '"') && str_contains($rv['govde'], 'ref 555') && !str_contains($rv['govde'], '>hatalı</span>')
    && !str_contains($rv['govde'], 'bizde yok') && !str_contains($rv['govde'], 'bizde eşleşti') && !str_contains($rv['govde'], 'Casus No') && !str_contains($rv['govde'], '>Alıcı<') && !str_contains($rv['govde'], 'record_edit.php'));
ok('v682/v700: record_view?sebo — Tel ve Şoför Notu görünür; Notlar ve alt TOPLAM satırı çıkmaz (sahip isteği)', str_contains($rv['govde'], '<dt>Telefon</dt><dd>0555 111 22 33</dd>')
    && str_contains($rv['govde'], '<dt>Şoför Notu</dt><dd class="rv-notlar">Gümrükte bekleyecek</dd>') && !str_contains($rv['govde'], '<dt>Not</dt>') && !str_contains($rv['govde'], 'Birinci satır') && !str_contains($rv['govde'], 'TOPLAM'));
$ust = (string)preg_replace('~^.*?<div class="ysg-ust">(.*?)<h3 class="section-title">Yükleme Planı</h3>.*$~s', '$1', $rv['govde']);
ok('v700: üst bölüm özet yazdırma düzeninde — bilgi tablosu + 5 kutu; ürün, bölge, alıcı, fatura no ve SEBO ayrımı yok', $ust !== $rv['govde'] && substr_count($ust, 'class="ysg-kutu') - substr_count($ust, 'class="ysg-kutular') === 5
    && !array_filter(['Firma', 'Tarih', 'Parti No', 'Belge No', 'Nakliye Şirketi', 'Şoför', 'Telefon', 'Ön Plaka', 'Arka Plaka'], static fn($x) => !str_contains($ust, "<dt>$x</dt>"))
    && !array_filter(['Ürün', 'Bölge', 'Alıcı', 'Fatura No'], static fn($x) => str_contains($ust, "<dt>$x</dt>")) && str_contains($ust, 'Ref 904 · son işlem') && !str_contains($ust, 'SEBO '), mb_substr($ust, 0, 600));
$rv906 = cari_t_istek(['dosya' => 'record_view.php', 'get' => ['sebo' => '980']]);
ok('v682: notu olmayan yüklemede Notlar alanı çıkmaz', $rv906['kod'] === 200 && str_contains($rv906['govde'], '0555 999 99 99') && !str_contains($rv906['govde'], '<dt>Not</dt>') && !str_contains($rv906['govde'], 'Şoför Notu'));
sebo_kopru_yukleme_sil($db, ['refler' => [980]]);
ok('v682: SEBO\'da silinen yüklemenin şoför telefonu / notları ek tablodan silinir (başlık aynası kalır)', (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_ek WHERE sebo_ref = 980') === 0
    && (int)$tek('SELECT silindi FROM sebo_yukleme_fisleri WHERE sebo_ref = 980') === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_ek WHERE sebo_ref = 904') === 1);
$rv = cari_t_istek(['dosya' => 'record_view.php', 'get' => ['sebo' => '99999']]);
ok('v681: record_view?sebo — olmayan ref listeye döner', in_array('Location: records.php', $rv['basliklar'] ?? [], true) && !str_contains($rv['govde'], 'rv-sebo-tablo'), 'kod ' . $rv['kod'] . ' ' . json_encode($rv['basliklar'] ?? []));
$rv = cari_t_istek(['dosya' => 'record_view.php', 'get' => ['sebo' => '904'], 'admin' => false, 'perms' => ['records.loading.read', 'records.read']]);
ok('v681: record_view?sebo — SEBO görme yetkisi olmayan açamaz', ($rv['kod'] === 403 || str_contains((string)$rv['hata'], 'forbidden')) && !str_contains($rv['govde'], 'rv-sebo-tablo'), 'kod ' . $rv['kod'] . ' ' . $rv['hata']);
$db->exec("UPDATE sebo_palet_bag SET durum = 'eslesti' WHERE loading_record_id = $r1");
$kisitsiz = static fn(string $a, string $pfx): array => ['', []];
$an = sebo_ye_plan_anahtarlari($db, 50, 0, $kisitsiz);
ok('plan anahtarları: iptal/silinen yok, palet fişi kaydı yok, tarih sırası', $an['toplam'] === 3 && array_column($an['anahtarlar'], 'k') === ['S', 'R', 'R'] && $an['anahtarlar'][0]['id'] === 904 && $an['anahtarlar'][1]['id'] === $eskiId && $an['anahtarlar'][2]['id'] === $tarihsizId);
$_ids = array_column(sebo_ye_plan_anahtarlari($db, 50, 0, $kisitsiz, '2026-11-10')['anahtarlar'], 'id');
ok('plan anahtarları: başlangıç tarihi SEBO dışı tarihli planları süzer, tarihsizi bırakır', !in_array($eskiId, $_ids, true) && in_array($tarihsizId, $_ids, true), json_encode($_ids));
ok('plan anahtarları: sayfalama', count(sebo_ye_plan_anahtarlari($db, 1, 1, $kisitsiz)['anahtarlar']) === 1 && sebo_ye_plan_anahtarlari($db, 1, 1, $kisitsiz)['anahtarlar'][0]['id'] === $eskiId);
$_tam = sebo_ye_plan_anahtarlari($db, 1000, 0, $kisitsiz);
$_tutar = $_tam['toplam'] === count($_tam['anahtarlar']) && $_tam['toplam'] >= 2;   // perf: dolmayan sayfada toplam ayrıca sayılmaz, sonuç aynı kalmalı
for ($_l = 1; $_l <= $_tam['toplam'] + 1; $_l++) for ($_o = 0; $_o <= $_tam['toplam'] + 2; $_o++) {
    $_s = sebo_ye_plan_anahtarlari($db, $_l, $_o, $kisitsiz);
    $_tutar = $_tutar && $_s['toplam'] === $_tam['toplam'] && $_s['anahtarlar'] === array_slice($_tam['anahtarlar'], $_o, $_l);
}
ok('plan anahtarları: her sayfa boyu ve başlangıçta toplam aynı', $_tutar);
$depoKisit = static fn(string $hedef): callable => static fn(string $a, string $pfx): array => [" AND {$a}.id = {$pfx}0 ", [$pfx . '0' => $hedef]];
$an = sebo_ye_plan_anahtarlari($db, 50, 0, $depoKisit((string)$r1));
ok('depo kısıtı: paleti kullanıcının deposundaki SEBO yüklemesi görünür, diğerleri görünmez', $an['toplam'] === 1 && $an['anahtarlar'][0] === ['k' => 'S', 'id' => 904]);
ok('depo kısıtı: hiçbir paleti görmeyen kullanıcı SEBO satırı görmez', sebo_ye_plan_anahtarlari($db, 50, 0, $depoKisit('0'))['toplam'] === 0);
$ps = sebo_ye_plan_satirlari($db, [904, 904]);
ok('plan satırları: cari/ürün adı, palet sayısı ve bizdeki palet fişleri', count($ps) === 1 && $ps[904]['pf_say'] === 2 && $ps[904]['pf_bizde_say'] === 1 && count($ps[904]['satirlar']) === 2 && $ps[904]['cari_ad'] !== '');
$g = cari_t_istek(['dosya' => 'sebo_yukleme_bag.php', 'get' => []]);
ok('Araç Yükleme Bağları: Atlas sütunları, belge no bağlantısı', $g['kod'] === 200 && str_contains($g['govde'], 'Firma') && str_contains($g['govde'], 'Nakliye Şirketi')
    && str_contains($g['govde'], 'Fatura Ref') && str_contains($g['govde'], 'sebo_yukleme_bag.php?ref=904') && !str_contains($g['govde'], 'records.php?'), (string)$g['hata'] . mb_substr($g['govde'], 0, 600));
ok('Araç Yükleme Bağları: kart adı + yerel eşleme, iptal üstü çizili', str_contains($g['govde'], 'ORNEK IHRACAT') && str_contains($g['govde'], 'class="sebo-iptal"'));
$g = cari_t_istek(['dosya' => 'sebo_yukleme_bag.php', 'get' => ['ref' => '904']]);
ok('ayrıntı: bizdeki palet fişi bağlantısı ve "bizde yok"', $g['kod'] === 200 && str_contains($g['govde'], 'record_view.php?id=' . $r1) && str_contains($g['govde'], 'bizde yok') && str_contains($g['govde'], 'Ürün / kasa cinsi özeti'));
$g = cari_t_istek(['dosya' => 'sebo_yukleme_bag.php', 'get' => [], 'admin' => false, 'perms' => ['records.loading.read', 'records.read']]);
ok('yetkisiz kullanıcı Araç Yükleme Bağları\'nı açamaz', $g['kod'] === 403 || str_contains((string)$g['hata'], 'forbidden'), 'kod ' . $g['kod'] . ' ' . $g['hata']);
$g = cari_t_istek(['dosya' => 'sebo_yukleme_fisleri.php', 'get' => []]);
ok('SEBO Araç Yüklemeleri sayfasında bağlar bağlantısı', $g['kod'] === 200 && str_contains($g['govde'], 'sebo_yukleme_bag.php'), (string)$g['hata']);
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
$g = cari_t_istek(['dosya' => 'records.php', 'get' => []]);
ok('v693: eşleştirici kapalıyken Yükleme Planları bizdeki araç yükleme fişlerini listeler (SEBO sütunu yok, palet fişi ve paletsiz plan gizli)', $g['kod'] === 200 && str_contains($g['govde'], 'data-record-id="r' . $eskiId . '"')
    && !str_contains($g['govde'], 'data-record-id="r' . $r1 . '"') && !str_contains($g['govde'], 'data-record-id="r' . $gizliId . '"') && !str_contains($g['govde'], 'data-col="sebo"'), (string)$g['hata']);
$g = cari_t_istek(['dosya' => 'sebo_yukleme_bag.php', 'get' => []]);
ok('eşleştirici kapalıyken Araç Yükleme Bağları kurulum bilgisi verir', $g['kod'] === 200 && str_contains($g['govde'], 'palet eşlemesi açık'), (string)$g['hata']);
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);

echo "\n=== 10. Statik ===\n";
$kod = (string)file_get_contents($ROOT . '/config/sebo_yukleme_esleme.php') . (string)file_get_contents($ROOT . '/config/yukleme_sebo_ekran.php') . (string)file_get_contents($ROOT . '/sebo_yukleme_bag.php');
ok('records.php SEBO listesi görünümüne geçmez (v676)', !str_contains((string)file_get_contents($ROOT . '/records.php'), 'yukleme_sebo_ekran'));
$satirKod = (string)file_get_contents($ROOT . '/config/yukleme_plani_liste.php');
ok('liste yardımcıları: doğrudan erişim 404, yazma yok', str_contains($satirKod, 'http_response_code(404)') && !preg_match('/\$_POST|INSERT\s|UPDATE\s|DELETE\s/i', $satirKod));
ok('Firebird\'e bağlanmaz / SEBO tablolarına yazmaz', !preg_match('/ibase_|fbird_|sebo_fb_|(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+IHRACAT/i', $kod) && !str_contains($kod, 'sebo_gonderim'));
ok('kilit yalnız loading_records.durum/locked_at değiştirir; DELETE yalnız kilit tablosunda', !preg_match('/DELETE\s+FROM\s+(?!sebo_yukleme_kilit)/i', $kod) && !preg_match('/UPDATE\s+(sebo_palet|sebo_yukleme_fis|sebo_yukleme_det|loading_pallets)/i', $kod));
$ekran = (string)file_get_contents($ROOT . '/config/yukleme_sebo_ekran.php');
ok('ekran: doğrudan erişim 404, POST/INSERT/UPDATE yok', str_contains($ekran, 'http_response_code(404)') && !preg_match('/\$_POST|INSERT\s|UPDATE\s/i', $ekran));

siparis_test_bitir();
