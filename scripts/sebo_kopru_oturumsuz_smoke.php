<?php
// =========================================================
// scripts/sebo_kopru_oturumsuz_smoke.php — v720: sebo_kopru.php (auth.php OLMADAN) eşitleme testi
//   php scripts/sebo_kopru_oturumsuz_smoke.php   → çıkış kodu 0 = hepsi geçti
//
// Gerçek sebo_kopru.php ortamını birebir taklit eder: config/auth.php YÜKLENMEZ
// (depot_options, depot_visible_to_user, active_depot, current_user tanımlı değildir).
// Şunları bellek içi SQLite üzerinde uçtan uca doğrular:
//   1. sebo_oto_cekirdekleri_yukle() → depo_core.php (depo_gecis_aktif, depo_aktif_adlar, depo_fold) yükler
//   2. sebo_sg_tetik($pdo, 'stok_giris') → SEBO stok giriş fişini stok_fisler + stok_hareketler + cari_hareketler'e aktarır
//      ve eşlemesi eksik fişi sebo_stok_giris_bag'da 'bekliyor' + nedeni ile işaretler
//   3. sebo_sg_tetik($pdo, 'transfer') → SEBO transfer fişini iki depo arasında (depo_fold dahil) aktarır
//   4. yukleme_stok_senkronize() + yukleme_stok_iptal() → auth.php olmadan SARF çıkış fişi açıp iptal eder
// =========================================================
declare(strict_types=1);

$ROOT = dirname(__DIR__);
require_once $ROOT . '/config/helpers.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/yukleme_stok_kopru.php';

$pass = 0; $fail = 0;
function ok(string $ad, bool $kosul, string $detay = ''): void {
    global $pass, $fail;
    if ($kosul) { $pass++; echo "PASS $ad\n"; }
    else { $fail++; echo "FAIL $ad" . ($detay !== '' ? " :: $detay" : '') . "\n"; }
}

function ddl_sqlite(string $mysql): array {
    if (!preg_match('/CREATE TABLE IF NOT EXISTS\s+`([^`]+)`\s*\((.*)\)\s*ENGINE=/si', $mysql, $m)) {
        throw new RuntimeException('DDL ayrıştırılamadı: ' . substr($mysql, 0, 80));
    }
    $tablo = $m[1]; $govde = $m[2];
    $parcalar = []; $buf = ''; $d = 0;
    for ($i = 0, $n = strlen($govde); $i < $n; $i++) {
        $c = $govde[$i];
        if ($c === '(') $d++;
        if ($c === ')') $d--;
        if ($c === ',' && $d === 0) { $parcalar[] = trim($buf); $buf = ''; continue; }
        $buf .= $c;
    }
    if (trim($buf) !== '') $parcalar[] = trim($buf);
    $kolonlar = []; $indeksler = [];
    foreach ($parcalar as $p) {
        $p = (string)preg_replace('/\s+/', ' ', $p);
        if (preg_match('/^UNIQUE KEY `([^`]+)` \((.+)\)$/i', $p, $mm)) { $indeksler[] = "CREATE UNIQUE INDEX `{$mm[1]}` ON `{$tablo}` ({$mm[2]})"; continue; }
        if (preg_match('/^(?:INDEX|KEY) `([^`]+)` \((.+)\)$/i', $p, $mm)) { $indeksler[] = "CREATE INDEX `{$mm[1]}` ON `{$tablo}` ({$mm[2]})"; continue; }
        if (preg_match('/^CONSTRAINT `([^`]+)` FOREIGN KEY/i', $p)) continue;
        $p = (string)preg_replace('/\b(?:INT|BIGINT) AUTO_INCREMENT PRIMARY KEY\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $p);
        $kolonlar[] = $p;
    }
    return ["CREATE TABLE `{$tablo}` (\n  " . implode(",\n  ", $kolonlar) . "\n)", $indeksler];
}

echo "=== 1. Gerçek sebo_kopru.php ortamı (auth.php YOK) ===\n";
ok('auth.php fonksiyonları tanımlı değil', !function_exists('depot_options') && !function_exists('depot_visible_to_user') && !function_exists('active_depot') && !function_exists('current_user'));

sebo_oto_cekirdekleri_yukle();
ok('sebo_oto_cekirdekleri_yukle() depo_core.php fonksiyonlarını yükledi',
    function_exists('depo_gecis_aktif') && function_exists('depo_aktif_adlar') && function_exists('depo_fold'));

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function db(): PDO { global $pdo; return $pdo; }
$kur = static function (PDO $p, string $sql): void { [$c, $ix] = ddl_sqlite($sql); $p->exec($c); foreach ($ix as $i) $p->exec($i); };

$pdo->exec("CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, action TEXT, module TEXT, record_id INT, old_values TEXT, new_values TEXT, ip TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
foreach (depo_tablolar() as $sql) $kur($pdo, $sql);
$pdo->exec("INSERT INTO depolar (kod, ad, ad_anahtar, aktif, created_at) VALUES ('MRK', 'MERKEZ DEPO', 'merkez depo', 1, '2026-09-01 00:00:00'), ('FNK', 'FİNİKE DEPO', 'finike depo', 1, '2026-09-01 00:00:00')");
$pdo->exec("INSERT INTO depo_ayar (anahtar, deger, updated_at) VALUES ('gecis_tarihi', '2026-09-01 00:00:00', '2026-09-01 00:00:00')");
depo_onbellek_sifirla();

$ddlHook = static function (PDO $p, string $ad, string $ddl) use ($kur): void { $kur($p, $ddl); };
$GLOBALS['_cari_ddl_calistir'] = $ddlHook;
$GLOBALS['_stok_ddl_calistir'] = $ddlHook;
$GLOBALS['_sebo_ddl_calistir'] = $ddlHook;
cari_migrate($pdo);
stok_migrate($pdo);
stok_ek_migrate($pdo);
sebo_kopru_migrate($pdo);
stok_giris_sebo_migrate($pdo);

ok('auth.php yokken stok_depo_gecis_acik($pdo) = true', stok_depo_gecis_acik($pdo));

$c = cari_kart_kaydet($pdo, ['kod' => 'C-01', 'unvan' => 'TEST TEDARİKÇİ', 'tip' => 'tedarikci'], 1);
$k = stok_kart_kaydet($pdo, ['kod' => 'S-01', 'ad' => 'EURO PALET', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '20'], 1);
$depolar = $pdo->query('SELECT id, ad FROM depolar ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$d1 = (int)$depolar[0]['id'];
$d2 = (int)$depolar[1]['id'];

$pdo->exec("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id) VALUES
  ('cari', '10', 'cari_kartlar', {$c['id']}),
  ('sube', '1', 'depolar', {$d1}),
  ('depo', '101', 'depolar', {$d1}),
  ('depo', '102', 'depolar', {$d2}),
  ('stok', '20', 'stok_kartlar', {$k['id']})");
$pdo->exec("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ek) VALUES
  ('cari', '10', 10, 'C1', 'TEST TEDARİKÇİ', NULL),
  ('cari', '99', 99, 'C99', 'EŞLENMEMİŞ CARİ', NULL),
  ('sube', '1', 1, 'S1', 'MERKEZ DEPO', NULL),
  ('depo', '101', 101, 'D1', 'MERKEZ DEPO', NULL),
  ('depo', '102', 102, 'D2', 'FİNİKE DEPO', NULL),
  ('stok', '20', 20, 'K1', 'EURO PALET', '{\"birim_ref\":1,\"birim_kodu\":\"ADET\"}')");

sebo_gonderim_ayar_kaydet($pdo, [
    'duzeltme_acik'  => '1',
    'hedef_db'       => 'ASYAFRESH.FDB',
    'stok_giris_oto' => '1',
    'stok_giris_bas' => '2026-09-01',
    'transfer_oto'   => '1',
    'transfer_bas'   => '2026-09-01',
], 1);

echo "\n=== 2. SEBO → Stok Giriş Fişleri (oturumsuz) ===\n";
$pdo->exec("INSERT INTO sebo_stok_giris_fisleri (sebo_ref, belge_no, tarih, cari_ref, sube_ref, irsaliye_no, aciklama, fatura_toplami, iade, iptal, silindi, ozet_hash, user_name) VALUES
  (501, 449, '2026-12-24', 10, 1, 'IRS-1', 'OTURUMSUZ TEST', 1200.00, 0, 0, 0, 'hash501', 'SEBO'),
  (502, 450, '2026-12-24', 99, 1, 'IRS-2', 'EKSİK CARİ', 1200.00, 0, 0, 0, 'hash502', 'SEBO')");
$pdo->exec("INSERT INTO sebo_stok_giris_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, birim_ref, birim_kodu, miktar, fiyat, indirim_orani1, indirim_tutari2, indirim_tutari3, kdv_orani, kdv_tutari, net_tutar, parti_no, aciklama) VALUES
  (601, 501, 1, 20, 1, 'ADET', 10, 100.0000, 0, 0, 0, 20, 200.00, 1200.00, '', ''),
  (602, 502, 1, 20, 1, 'ADET', 10, 100.0000, 0, 0, 0, 20, 200.00, 1200.00, '', '')");

$nSg = sebo_sg_tetik($pdo, 'stok_giris');
$bag501 = $pdo->query('SELECT durum, fis_id, neden FROM sebo_stok_giris_bag WHERE sebo_ref = 501')->fetch();
$bag502 = $pdo->query('SELECT durum, fis_id, neden FROM sebo_stok_giris_bag WHERE sebo_ref = 502')->fetch();
$girisSay = (int)$pdo->query("SELECT COUNT(*) FROM stok_fisler WHERE tur = 'giris' AND durum = 'gecerli'")->fetchColumn();
$cariHarSay = (int)$pdo->query("SELECT COUNT(*) FROM cari_hareketler WHERE kaynak_modul = 'stok'")->fetchColumn();
ok('stok_giris 2 fiş işlendi: 501 eşit + stok_fisler & cari_hareketler oluştu',
    $nSg === 2 && $girisSay === 1 && $cariHarSay === 1 && ($bag501['durum'] ?? '') === 'esit',
    json_encode(['n' => $nSg, 'giris' => $girisSay, 'cari' => $cariHarSay, 'b501' => $bag501], JSON_UNESCAPED_UNICODE));
ok('eşlemesi eksik fiş 502 bekliyor + nedeni yazıldı',
    ($bag502['durum'] ?? '') === 'bekliyor' && str_contains((string)($bag502['neden'] ?? ''), 'EŞLENMEMİŞ CARİ'),
    json_encode($bag502, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. SEBO → Transfer Fişleri (oturumsuz + depo_fold) ===\n";
$pdo->exec("INSERT INTO sebo_transfer_fisleri (sebo_ref, belge_no, tarih, gonderen_depo_ref, alan_depo_ref, aciklama, user_act, user_name, ozet_hash, tam_kimlik)
  VALUES (701, 88, '2026-12-24', 101, 102, 'TRANSFER TEST', 'Eklendi', 'SEBO', 'htr701', 'tk1')");
$pdo->exec("INSERT INTO sebo_transfer_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, adet, miktar, parti_no, aciklama, tam_kimlik)
  VALUES (801, 701, 1, 20, 4, 4, '', '', 'tk1')");
sebo_ek_ayna_durum_yaz($pdo, 'ek_transfer_kimlik', null, 'tk1', '2026-12-25 10:00:00');

$nTr = sebo_sg_tetik($pdo, 'transfer');
$bag701 = $pdo->query('SELECT durum, fis_id, neden FROM sebo_transfer_bag WHERE sebo_ref = 701')->fetch();
$trSay = (int)$pdo->query("SELECT COUNT(*) FROM stok_fisler WHERE tur = 'transfer' AND durum = 'gecerli'")->fetchColumn();
ok('transfer fişi oturumsuz aktarıldı (MERKEZ DEPO → FİNİKE DEPO)',
    $nTr === 1 && $trSay === 1 && ($bag701['durum'] ?? '') === 'esit',
    json_encode(['n' => $nTr, 'tr' => $trSay, 'b701' => $bag701], JSON_UNESCAPED_UNICODE));

echo "\n=== 4. Yükleme → Stok Kartları SARF köprüsü (oturumsuz) ===\n";
$pdo->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY, type TEXT, tarih TEXT, firma TEXT, parti_no TEXT, urun TEXT)");
$pdo->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY, loading_record_id INTEGER, depo TEXT, kasa_adeti INTEGER, kasa_stok_id INTEGER, palet_stok_id INTEGER)");
$pdo->exec("INSERT INTO loading_records VALUES (901, 'yukleme', '2026-12-25', 'TEST', 'P-1', 'NAR')");
$pdo->exec("INSERT INTO loading_pallets VALUES (9001, 901, 'MERKEZ DEPO', 5, NULL, {$k['id']})");

$sr = yukleme_stok_senkronize($pdo, 901, 0);
ok('yukleme_stok_senkronize oturumsuz SARF çıkış fişi açtı',
    $sr['islem'] === 'guncellendi' && count($sr['olusan']) === 1,
    json_encode($sr, JSON_UNESCAPED_UNICODE));
$ir = yukleme_stok_iptal($pdo, 901, 0, 'SEBO SİLİNDİ');
ok('yukleme_stok_iptal oturumsuz SARF çıkış fişini iptal etti',
    count($ir['iptal']) === 1,
    json_encode($ir, JSON_UNESCAPED_UNICODE));

echo "\n=== 5. SEBO → Kasa Fişleri (oturumsuz: kasa_gorunur current_user() hatası yok) ===\n";
$GLOBALS['_kasa_ddl_calistir'] = $ddlHook;
kasa_migrate($pdo);
stok_giris_sebo_migrate($pdo);
$ks = kasa_kart_kaydet($pdo, ['kod' => 'KS-001', 'ad' => 'MERKEZ TL KASA', 'tur' => 'nakit', 'para_birimi' => 'TRY', 'depo' => ''], 1);
ok('kasa kartı oluşturuldu', !empty($ks['ok']), json_encode($ks, JSON_UNESCAPED_UNICODE));
sebo_gonderim_ayar_kaydet($pdo, [
    'duzeltme_acik' => '1',
    'hedef_db'      => 'ASYAFRESH.FDB',
    'kasa_oto'      => '1',
    'kasa_bas'      => '2026-09-01',
    'kasa_esleme'   => [1 => (int)$ks['id']],
], 1);
$pdo->exec("INSERT INTO sebo_kasa_hareketleri (sebo_ref, belge_no, belge_tipi, tarih, kasa_ref, kasa_adi, cari_ref, giren, cikan, aciklama, aciklama2, iptal, silindi, ozet_hash, user_name)
  VALUES (951, 133, 'KF', '2026-12-23', 1, 'MERKEZ TL KASA', 10, 180000.00, 0.00, 'OTURUMSUZ TAHSİL', '', 0, 0, 'hkf951', 'SEBO')");

$nKf = sebo_sg_tetik($pdo, 'kasa');
$bag951 = $pdo->query('SELECT durum, fis_id, neden FROM sebo_kasa_bag WHERE sebo_ref = 951')->fetch();
$kasaHarSay = (int)$pdo->query("SELECT COUNT(*) FROM kasa_hareketler WHERE durum = 'gecerli'")->fetchColumn();
ok('kasa fişi oturumsuz aktarıldı (kasa_hareketler + sebo_kasa_bag=esit)',
    $nKf === 1 && $kasaHarSay === 1 && ($bag951['durum'] ?? '') === 'esit',
    json_encode(['n' => $nKf, 'har' => $kasaHarSay, 'b951' => $bag951], JSON_UNESCAPED_UNICODE));

echo "\n=== 6. Yetim SEBO Cari REF (sebo_kartlar'da yok ama palet fişinde geçiyor) ===\n";
$pdo->exec("INSERT INTO sebo_palet_fisleri (sebo_ref, belge_no, tarih, cari_ref, sube_ref, parti_no, ozet_hash, iptal, silindi)
  VALUES (12939, 12582, '2026-12-17', 372, 1, 'ÖZKAN TARIM', 'hp12939', 0, 0)");
$yetimRes = sebo_esleme_kaydet($pdo, 'cari', '372', (int)$c['id'], false, 'YETİM CARİ', 1);
ok('yetim SEBO 372 cari REF elle eşlenebildi',
    (int)($yetimRes['yeni']['yerel_id'] ?? 0) === (int)$c['id']);
$sahteRed = false;
try {
    sebo_esleme_kaydet($pdo, 'cari', '999999', (int)$c['id'], false, '', 1);
} catch (InvalidArgumentException $e) {
    $sahteRed = str_contains($e->getMessage(), 'SEBO kartı bulunamadı');
}
ok('hiçbir yerde geçmeyen uydurma SEBO REF hâlâ reddedilir', $sahteRed);

echo "\n=== 7. SEBO → Cari Fişler / Cari Dekontlar (oturumsuz) ===\n";
sebo_gonderim_ayar_kaydet($pdo, ['dovizli_oto' => '1', 'dovizli_bas' => '2026-09-01', 'dekont_oto' => '1', 'dekont_bas' => '2026-09-01'], 1);
$pdo->exec("INSERT INTO sebo_dovizli_fisler (sebo_ref, belge_no, tarih, cari_ref, giren, cikan, tanim_ref, sube_ref, aciklama, aciklama2, etkisiz, dov_ref, dov_kuru, dov_giren, dov_cikan, user_name, ozet_hash, tam_kimlik)
  VALUES (1101, 5, '2026-12-23', 10, 250, 0, 1, 1, 'OTURUMSUZ DÖVİZLİ', '', 0, 1, 1, 250, 0, 'SEBO', 'hdc1101', 'tk2')");
$pdo->exec("INSERT INTO sebo_cari_dekontlari (sebo_ref, belge_no, tarih, borc, alacak, sube_ref, aciklama, user_name, ozet_hash, tam_kimlik) VALUES (1201, 3, '2026-12-23', 75, 0, 1, 'OTURUMSUZ DEKONT', 'SEBO', 'hcd1201', 'tk3')");
$pdo->exec("INSERT INTO sebo_cari_dekont_detaylari (sebo_ref, belge_ref, satir_no, cari_ref, cari_dov_ref, evrak_no, borc, alacak, aciklama, tam_kimlik) VALUES (1301, 1201, 1, 10, 1, '', 75, 0, '', 'tk3')");
sebo_ek_ayna_durum_yaz($pdo, 'ek_dovizli_fis_kimlik', null, 'tk2', '2026-12-25 10:00:00');
sebo_ek_ayna_durum_yaz($pdo, 'ek_cari_dekont_kimlik', null, 'tk3', '2026-12-25 10:00:00');
$nDc = sebo_sg_tetik($pdo, 'dovizli');
$nCd = sebo_sg_tetik($pdo, 'dekont');
$turler = $pdo->query("SELECT tur FROM cari_hareketler WHERE durum = 'gecerli' AND kaynak_modul IS NULL ORDER BY tur")->fetchAll(PDO::FETCH_COLUMN);
ok('dövizli cari fişi ve cari dekontu oturumsuz aktarıldı', $nDc === 1 && $nCd === 1 && $turler === ['borc_dekont', 'tahsilat'],
    json_encode([$nDc, $nCd, $turler, $pdo->query('SELECT durum, neden FROM sebo_dovizli_bag')->fetchAll(), $pdo->query('SELECT durum, neden FROM sebo_dekont_bag')->fetchAll()], JSON_UNESCAPED_UNICODE));

echo "\n=== 8. SEBO → Çek (oturumsuz) ===\n";
require_once $ROOT . '/config/ceksenet_core.php';
foreach (ceksenet_tablolar() as $ad => $ddl) $kur($pdo, $ddl);
sebo_gonderim_ayar_kaydet($pdo, ['cek_oto' => '1', 'cek_bas' => '2026-12-01'], 1);
$cek = static fn(int $ref, string $tarih, float $giren, float $cikan, string $act, string $hash) => $pdo->exec("INSERT OR REPLACE INTO sebo_cek_dekontlari (sebo_ref, belge_no, tarih, cari_ref, giren, cikan, vade, evrak_no, sube_ref, aciklama, user_name, user_act, ozet_hash, tam_kimlik)
  VALUES ($ref, $ref, '$tarih', 10, $giren, $cikan, '2027-02-17', 'S$ref', 1, 'ÇEK', 'SEBO', '$act', '$hash', 'tk4')");
$cek(1, '2026-10-20', 500, 0, 'Eklendi', 'a');   // eski: listeye alınır, cariye işlenmez
$cek(2, '2026-12-20', 0, 700, 'Eklendi', 'b');   // yeni: cariye işlenir
sebo_ek_ayna_durum_yaz($pdo, 'ek_cek_kimlik', null, 'tk4', '2026-12-25 10:00:00');
require_once $ROOT . '/config/sebo_cek.php';
$say = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM cari_hareketler WHERE kaynak_modul = 'ceksenet' AND durum = 'gecerli'")->fetchColumn();
$n = sebo_ck_tetik($pdo);
ok('iki çek aktarıldı, yalnız yenisi cariye işlendi', $n === 2 && $say() === 1 && (int)$pdo->query('SELECT COUNT(*) FROM ceksenet_kayitlar')->fetchColumn() === 2,
    json_encode([$n, $say(), $pdo->query('SELECT durum, neden FROM sebo_cek_bag')->fetchAll()], JSON_UNESCAPED_UNICODE));
ok('tekrar çalışınca ikinci kayıt açılmaz', sebo_ck_tetik($pdo) === 0 && (int)$pdo->query('SELECT COUNT(*) FROM ceksenet_kayitlar')->fetchColumn() === 2);
$pdo->exec("INSERT INTO sebo_cek_hareketleri (sebo_ref, belge_ref, tarih, islem_tipi, cari_ref, ilkdekont, user_act, tam_kimlik) VALUES (9, 1, '2026-12-22', 8, 10, 0, 'Eklendi', 'tk4')");
sebo_ck_tetik($pdo);
$d = $pdo->query("SELECT k.durum FROM sebo_cek_bag b JOIN ceksenet_kayitlar k ON k.id = b.fis_id WHERE b.sebo_ref = 1")->fetchColumn();
ok('SEBO cirosu bizde ciro olur ve (yeni tarihli) cariye işlenir', $d === 'ciro' && $say() === 2, json_encode([$d, $say(), $pdo->query('SELECT durum, neden FROM sebo_cek_bag')->fetchAll()], JSON_UNESCAPED_UNICODE));
$cek(2, '2026-12-20', 0, 700, 'İptal', 'c');
sebo_ck_tetik($pdo);
ok('SEBO iptali bizde çeki ve cari kaydını iptal eder', $say() === 1 && $pdo->query("SELECT k.durum FROM sebo_cek_bag b JOIN ceksenet_kayitlar k ON k.id = b.fis_id WHERE b.sebo_ref = 2")->fetchColumn() === 'iptal');

echo "\n=== 9. SEBO → Alış Faturaları (oturumsuz) ===\n";
require_once $ROOT . '/config/fatura_core.php';
$GLOBALS['_fatura_ddl_calistir'] = $ddlHook;
fatura_migrate($pdo);
sebo_gonderim_ayar_kaydet($pdo, ['alis_fatura_oto' => '1', 'alis_fatura_bas' => '2026-12-01'], 1);
$pdo->exec("INSERT INTO sebo_alis_faturalari (sebo_ref, belge_no, tarih, cari_ref, sube_ref, depo_ref, aciklama, fatura_toplami, rusum_toplami, kdv_tev_toplami, ilk_tahsilat, iade, iptal, silindi, ozet_hash, user_name)
  VALUES (1401, 9, '2026-12-24', 10, 1, 1, 'OTURUMSUZ ALIŞ', 1200.00, 0, 0, 0, 0, 0, 0, 'haf1401', 'SEBO')");
$pdo->exec("INSERT INTO sebo_alis_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, birim_ref, birim_kodu, miktar, fiyat, indirim_orani1, indirim_tutari2, indirim_tutari3, kdv_orani, kdv_tutari, net_tutar, parti_no, aciklama)
  VALUES (1501, 1401, 1, 20, 1, 'ADET', 10, 100.0000, 0, 0, 0, 20, 200.00, 1200.00, '', '')");
$nAf = sebo_sg_tetik($pdo, 'alis_fatura');
$bagAf = $pdo->query('SELECT durum, neden FROM sebo_alis_fatura_bag WHERE sebo_ref = 1401')->fetch();
ok('alış faturası oturumsuz aktarıldı', $nAf === 1 && ($bagAf['durum'] ?? '') === 'esit' && (int)$pdo->query("SELECT COUNT(*) FROM fatura_belgeler WHERE tur = 'alis'")->fetchColumn() === 1,
    json_encode([$nAf, $bagAf], JSON_UNESCAPED_UNICODE));

echo "\n$pass geçti, $fail kaldı\n";
exit($fail > 0 ? 1 : 0);
