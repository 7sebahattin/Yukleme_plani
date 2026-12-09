<?php
// Kalemli beyan çekirdeği (config/beyan_kalem.php) — bellek içi SQLite; gerçek DB/HKS yok, migrate ASLA gerçek DB'de çalışmaz.
// Çalıştırma: php scripts/beyan_kalem_smoke.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$kok = dirname(__DIR__);
require_once $kok . '/config/buyuk_harf.php';
require_once $kok . '/config/beyan_kalem.php';

// helpers.php üst düzeyde auto-migration içerir; yalnız ihtiyaç duyulan gerçek fonksiyonlar tokenizer ile yüklenir.
$wanted = array_flip(['beyan_num_or_null', 'beyan_int_or_null', 'hks_eslesme_norm', 'bb_tahmin', 'bb_urun_benzer',
    'beyan_hks_urun_otomatik', 'beyan_edit_token']);
$tokens = token_get_all((string)file_get_contents($kok . '/config/helpers.php'));
for ($i = 0, $n = count($tokens); $i < $n; $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
    $j = $i + 1;
    while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
    if (!isset($tokens[$j]) || !is_array($tokens[$j]) || !isset($wanted[$tokens[$j][1]])) continue;
    $code = '';
    $depth = 0;
    $started = false;
    for (; $i < $n; $i++) {
        $token = $tokens[$i];
        $code .= is_array($token) ? $token[1] : $token;
        if ($token === '{') { $depth++; $started = true; }
        if ($token === '}' && --$depth === 0 && $started) break;
    }
    eval($code);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function db(): PDO { global $pdo; return $pdo; }
$pdo->exec("CREATE TABLE customs_declarations (
    id INTEGER PRIMARY KEY AUTOINCREMENT, party_no VARCHAR(100), pallet_count INT, product_name VARCHAR(150),
    product_variety VARCHAR(150), gross_kg DECIMAL(12,3), net_kg DECIMAL(12,3), crate_count INT, crate_type VARCHAR(100),
    hks_urun_id VARCHAR(40), hks_urun_ad VARCHAR(150), status VARCHAR(50) DEFAULT 'beyan_acildi',
    updated_by INT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME, deleted_at DATETIME)");
$pdo->exec("CREATE TABLE beyan_hks_bildirim (id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT NOT NULL, durum VARCHAR(20) DEFAULT 'taslak')");

$fails = 0; $tests = 0;
function t(string $etiket, bool $ok, string $ek = ''): void {
    global $fails, $tests;
    $tests++;
    if (!$ok) { $fails++; echo "FAIL: $etiket" . ($ek !== '' ? " :: $ek" : '') . "\n"; }
}
function atar(callable $f, string $sinif): bool {
    try { $f(); } catch (Throwable $e) { return $e instanceof $sinif; }
    return false;
}
function satir(int $id): array {
    $st = db()->prepare('SELECT * FROM customs_declarations WHERE id = ?'); $st->execute([$id]); return $st->fetch() ?: [];
}
function say_kalem(int $id): int {
    $st = db()->prepare('SELECT COUNT(*) FROM customs_declaration_items WHERE declaration_id = ?'); $st->execute([$id]); return (int)$st->fetchColumn();
}

$katalog = [['id' => '101', 'ad' => 'Nar'], ['id' => '202', 'ad' => 'Biber Salçalık (Kapya)'], ['id' => '303', 'ad' => 'Limon']];
$k3 = [
    ['product_name' => 'nar', 'product_variety' => 'hicaz', 'pallet_count' => '4', 'crate_count' => '576', 'crate_type' => 'tahta', 'gross_kg' => '3.716', 'net_kg' => '3.328'],
    ['product_name' => 'nar', 'product_variety' => 'hicaz', 'pallet_count' => '2', 'crate_count' => '288', 'crate_type' => 'plastik', 'gross_kg' => '1.866', 'net_kg' => '1.730'],
    ['product_name' => 'kapya biber', 'product_variety' => '', 'pallet_count' => '20', 'crate_count' => '1.936', 'crate_type' => 'plastik', 'gross_kg' => '11.630', 'net_kg' => '9.960'],
];

echo "=== 1. Tablo YOKKEN eski davranış ===\n";
$pdo->exec("INSERT INTO customs_declarations (party_no, product_name, gross_kg, net_kg, pallet_count, hks_urun_id, hks_urun_ad) VALUES ('P-1', 'KAYISI', 1000, 900, 3, '55', 'Kayısı')");
$tek = (int)$pdo->lastInsertId();
t('hazir() false', beyan_kalem_hazir($pdo) === false);
t('bag kolonu yok', beyan_kalem_bag_kolonu_var($pdo) === false);
$kl = beyan_kalemleri($tek);
t('sentetik tek kalem', count($kl) === 1 && $kl[0]['id'] === null && $kl[0]['sira'] === 1 && $kl[0]['product_name'] === 'KAYISI'
    && $kl[0]['gross_kg'] === 1000.0 && $kl[0]['pallet_count'] === 3 && $kl[0]['hks_urun_id'] === '55' && $kl[0]['crate_type'] === '');
t('dizi girdisiyle de aynı', beyan_kalemleri(satir($tek)) === $kl);
t('olmayan beyan id → []', beyan_kalemleri(99999) === []);
t('kalemli_mi false', beyan_kalemli_mi($tek) === false);
t('digest boş', beyan_kalem_ozet_digest($tek) === '');
$satirTek = satir($tek);
$eskiTok = (function (array $row): string { ksort($row); return hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); })($satirTek);
t('token tablo yokken ESKİSİYLE birebir', beyan_edit_token($satirTek) === $eskiTok);
t('≥2 kalem tablo yokken RuntimeException', atar(fn() => beyan_kalem_kaydet($pdo, $tek, $k3, 1, $katalog), RuntimeException::class));
t('hata sonrası ana satır değişmedi', satir($tek)['product_name'] === 'KAYISI');
$r = beyan_kalem_kaydet($pdo, $tek, [['product_name' => 'kayısı', 'net_kg' => '800', 'gross_kg' => '950']], 7, $katalog);
t('tek kalem tablosuz: ana satır kalemle güncellendi', $r['kalemli'] === false && satir($tek)['product_name'] === 'KAYISI' && (float)satir($tek)['net_kg'] === 800.0 && (int)satir($tek)['updated_by'] === 7);
$bosR = beyan_kalem_kaydet($pdo, $tek, [['product_name' => ''], []], 7, $katalog);
t('tamamen boş liste: hiçbir şey değişmez', $bosR['kalem_sayisi'] === 0 && (float)satir($tek)['net_kg'] === 800.0);

echo "=== 2. Migrate (idempotent) ===\n";
$m1 = beyan_kalem_migrate($pdo);
$d1 = array_column($m1, 'durum', 'tablo');
t('ilk: tablo olusturuldu + kalem_id eklendi', ($d1['customs_declaration_items'] ?? '') === 'olusturuldu' && ($d1['beyan_hks_bildirim.kalem_id'] ?? '') === 'eklendi', json_encode($m1));
$m2 = beyan_kalem_migrate($pdo);
$d2 = array_column($m2, 'durum', 'tablo');
t('ikinci: ikisi de mevcut', ($d2['customs_declaration_items'] ?? '') === 'mevcut' && ($d2['beyan_hks_bildirim.kalem_id'] ?? '') === 'mevcut', json_encode($m2));
t('hazir() true + bag kolonu', beyan_kalem_hazir($pdo) && beyan_kalem_bag_kolonu_var($pdo));
$pdo2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$m3 = array_column(beyan_kalem_migrate($pdo2), 'durum', 'tablo');
t('bildirim tablosu yoksa kalem_id adımı atlanır, tablo kurulur', ($m3['beyan_hks_bildirim.kalem_id'] ?? '') === 'atlandi' && ($m3['customs_declaration_items'] ?? '') === 'olusturuldu');
t('migrate sonrası kalemsiz beyanda token hâlâ eskisiyle aynı', beyan_edit_token(satir($tek)) === (function (array $row): string { ksort($row); return hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); })(satir($tek)));
$bag = $pdo->prepare('INSERT INTO beyan_hks_bildirim (beyan_id, kalem_id) VALUES (?, ?)');
t('kalem_id kolonu yazılabilir', $bag->execute([$tek, null]));

echo "=== 3. Üç kalemli kayıt → ana satır özeti ===\n";
$pdo->exec("INSERT INTO customs_declarations (party_no, product_name) VALUES ('61-285', 'X')");
$id3 = (int)$pdo->lastInsertId();
$tokOnce = beyan_edit_token(satir($id3));
$r = beyan_kalem_kaydet($pdo, $id3, $k3, 5, $katalog);
t('dönüş: kalemli 3', $r['kalemli'] === true && $r['kalem_sayisi'] === 3);
$a = satir($id3);
t('palet 26', (int)$a['pallet_count'] === 26);
t('kasa 2800', (int)$a['crate_count'] === 2800);
t('brüt 17212', (float)$a['gross_kg'] === 17212.0);
t('net 15018', (float)$a['net_kg'] === 15018.0);
t('product_name "NAR + KAPYA BİBER"', $a['product_name'] === 'NAR + KAPYA BİBER', (string)$a['product_name']);
t('product_variety "HİCAZ"', $a['product_variety'] === 'HİCAZ', (string)$a['product_variety']);
t('crate_type "TAHTA + PLASTİK"', $a['crate_type'] === 'TAHTA + PLASTİK', (string)$a['crate_type']);
t('hks_urun_id/ad NULL', $a['hks_urun_id'] === null && $a['hks_urun_ad'] === null);
t('tabloda 3 satır', say_kalem($id3) === 3);
$kl = beyan_kalemleri($id3);
t('beyan_kalemleri: 3 kalem, sira 1..3, id dolu', count($kl) === 3 && array_column($kl, 'sira') === [1, 2, 3] && !in_array(null, array_column($kl, 'id'), true));
t('kalem hks eşlemesi sunucuda çözüldü (NAR→101, KAPYA BİBER→202)', $kl[0]['hks_urun_id'] === '101' && $kl[0]['hks_urun_ad'] === 'Nar' && $kl[2]['hks_urun_id'] === '202', json_encode([$kl[0]['hks_urun_id'], $kl[2]['hks_urun_id']]));
t('kalem değerleri', $kl[2]['pallet_count'] === 20 && $kl[2]['crate_count'] === 1936 && $kl[2]['gross_kg'] === 11630.0 && $kl[2]['net_kg'] === 9960.0 && $kl[2]['product_name'] === 'KAPYA BİBER' && $kl[2]['crate_type'] === 'PLASTİK');
t('kalemli_mi true', beyan_kalemli_mi($id3) === true);
t('dizi girdisi (ana satırla) aynı kalemleri verir', beyan_kalemleri(satir($id3)) === $kl);
$tokSonra = beyan_edit_token($a);
t('kalemli beyanda token kalem özetini içerir (eskisinden farklı)', $tokSonra !== (function (array $row): string { ksort($row); return hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); })($a));
$dig1 = beyan_kalem_ozet_digest($id3);
t('digest dolu ve kararlı', $dig1 !== '' && $dig1 === beyan_kalem_ozet_digest($id3));
// ana satır AYNI kalıp yalnız bir kalem değişirse token değişmeli
$pdo->prepare('UPDATE customs_declaration_items SET net_kg = 1700 WHERE declaration_id = ? AND sira = 2')->execute([$id3]);
t('yalnız kalem değişince token değişir', beyan_edit_token($a) !== $tokSonra);
// yeniden yaz (aynı içerik) → digest eski içerikle aynı
beyan_kalem_kaydet($pdo, $id3, $k3, 5, $katalog);
t('aynı içerik yeniden yazılınca digest geri döner (kimliklerden bağımsız)', beyan_kalem_ozet_digest($id3) === $dig1);
t('yeniden yazma satır sayısını katlamadı', say_kalem($id3) === 3);
$ozetT = beyan_kalem_toplam($kl);
t('beyan_kalem_toplam saf özet', $ozetT['pallet_count'] === 26 && $ozetT['net_kg'] === 15018.0 && $ozetT['kalem_sayisi'] === 3 && $ozetT['hks_urun_id'] === null);
$ozet1 = beyan_kalem_toplam([$kl[0]]);
t('toplam tek kalem = kalemin kendisi (hks dahil)', $ozet1['product_name'] === 'NAR' && $ozet1['hks_urun_id'] === '101' && $ozet1['gross_kg'] === 3716.0);
t('toplam boş kalem listesi güvenli', beyan_kalem_toplam([])['kalem_sayisi'] === 0 && beyan_kalem_toplam([])['gross_kg'] === null);
t('toplam hepsi boşsa NULL', beyan_kalem_toplam([['product_name' => 'A'], ['product_name' => 'B']])['pallet_count'] === null);
t('toplam ayrık adlar (TR-duyarsız tekrar elenir)', beyan_kalem_toplam([['product_name' => 'NAR'], ['product_name' => 'nar'], ['product_name' => 'ELMA']])['product_name'] === 'NAR + ELMA');
$uzun = beyan_kalem_toplam([['product_name' => str_repeat('A', 100)], ['product_name' => str_repeat('B', 100)]]);
t('toplam product_name ≤150 kesilir', mb_strlen((string)$uzun['product_name'], 'UTF-8') <= 150 && $uzun['product_name'] !== null);

echo "=== 3b. Toplu okuma ===\n";
$toplu = beyan_kalemleri_toplu([satir($tek), satir($id3)]);
t('toplu: kalemsiz 1 sentetik, kalemli 3', count($toplu[$tek]) === 1 && $toplu[$tek][0]['id'] === null && count($toplu[$id3]) === 3);
t('toplu = tekil okuma', $toplu[$id3] === beyan_kalemleri($id3));

echo "=== 4. Kalem sayısını 1'e indirme ===\n";
$r = beyan_kalem_kaydet($pdo, $id3, [$k3[2]], 5, $katalog);
t('kalemli=false, tablo satırları silindi', $r['kalemli'] === false && say_kalem($id3) === 0);
$a = satir($id3);
t('ana satır kalemle güncellendi (hks dahil)', $a['product_name'] === 'KAPYA BİBER' && (int)$a['pallet_count'] === 20 && (int)$a['crate_count'] === 1936
    && (float)$a['gross_kg'] === 11630.0 && (float)$a['net_kg'] === 9960.0 && $a['crate_type'] === 'PLASTİK' && $a['hks_urun_id'] === '202' && $a['product_variety'] === null);
$kl = beyan_kalemleri($id3);
t('tek kalem → sentetik', count($kl) === 1 && $kl[0]['id'] === null && $kl[0]['product_name'] === 'KAPYA BİBER');
t('digest tekrar boş', beyan_kalem_ozet_digest($id3) === '');

echo "=== 5. Doğrulama hataları ===\n";
$h = beyan_kalem_dogrula(['product_name' => 'nar', 'gross_kg' => '100', 'net_kg' => '200'], $katalog);
t('net>brüt reddedilir', count($h['errors']) === 1 && str_contains($h['errors'][0], 'Net KG'));
$h = beyan_kalem_dogrula(['product_name' => 'ŞU ÜRÜN YOK', 'hks_urun_id' => '999'], $katalog);
t('katalog dışı hks_urun_id reddedilir', count($h['errors']) === 1 && str_contains($h['errors'][0], 'kataloğunda') && $h['values']['hks_urun_id'] === '', json_encode($h));
$h = beyan_kalem_dogrula(['product_name' => 'ŞU ÜRÜN YOK', 'hks_urun_id' => '303'], $katalog);
t('katalogdaki hks_urun_id kabul + ad katalogdan', $h['errors'] === [] && $h['values']['hks_urun_id'] === '303' && $h['values']['hks_urun_ad'] === 'Limon');
$h = beyan_kalem_dogrula(['product_name' => 'nar', 'hks_urun_id' => '303'], $katalog);
t('otomatik eşleşen üründe gönderilen id yok sayılır (sunucu karar verir)', $h['values']['hks_urun_id'] === '101');
$h = beyan_kalem_dogrula(['product_name' => 'ŞU ÜRÜN YOK'], $katalog);
t('eşleşme yoksa hks boş, hata yok', $h['errors'] === [] && $h['values']['hks_urun_id'] === '');
$h = beyan_kalem_dogrula(['product_name' => 'nar', 'hks_urun_id' => '777'], []);
t('katalog boş → doğrulanamayan hks alanları temizlenir, hata yok', $h['errors'] === [] && $h['values']['hks_urun_id'] === '');
$h = beyan_kalem_dogrula(['product_name' => str_repeat('A', 151)], $katalog);
t('ürün adı >150 reddedilir', count($h['errors']) === 1);
$h = beyan_kalem_dogrula(['product_name' => 'nar', 'gross_kg' => '-5'], $katalog);
t('negatif sayı reddedilir', $h['errors'] !== []);
$h = beyan_kalem_dogrula(['product_name' => 'nar', 'pallet_count' => '2,5'], $katalog);
t('kesirli palet reddedilir', $h['errors'] !== []);
$h = beyan_kalem_dogrula(['product_name' => ' ', 'gross_kg' => '', 'net_kg' => null], $katalog);
t('tamamen boş kalem bos=true', $h['bos'] === true && $h['errors'] === []);
$h = beyan_kalem_dogrula(['product_name' => 'nar'], $katalog);
t('dolu kalem bos=false', $h['bos'] === false && array_keys($h['values']) === beyan_kalem_alanlari());

$ld = beyan_kalem_listesi_dogrula(array_fill(0, 21, ['product_name' => 'nar', 'net_kg' => '10']), $katalog);
t('21. kalem reddedilir', in_array('En fazla 20 ürün (kalem) girilebilir.', $ld['errors'], true), json_encode($ld['errors']));
$ld = beyan_kalem_listesi_dogrula(array_fill(0, 20, ['product_name' => 'nar', 'net_kg' => '10']), $katalog);
t('20 kalem kabul', $ld['errors'] === [] && count($ld['items']) === 20);
$ld = beyan_kalem_listesi_dogrula([['crate_type' => 'plastik'], ['pallet_count' => '3']], $katalog);
t('hiç kalemde ürün adı/kg yok → hata', $ld['errors'] === ['En az bir ürün için ürün adı veya KG girilmelidir.'], json_encode($ld['errors']));
$ld = beyan_kalem_listesi_dogrula([['product_name' => 'nar', 'gross_kg' => 1, 'net_kg' => 2], [], ['product_name' => 'elma']], $katalog);
t('hata mesajı kalem sırasını taşır, boş atlanır', count($ld['items']) === 2 && str_starts_with($ld['errors'][0], '1. ürün: '), json_encode($ld['errors']));
t('kaydet doğrulama hatasında InvalidArgumentException', atar(fn() => beyan_kalem_kaydet($pdo, $id3, [['product_name' => 'a', 'gross_kg' => 1, 'net_kg' => 2], ['product_name' => 'b']], 1, $katalog), InvalidArgumentException::class));
t('hata sonrası beyan değişmedi', satir($id3)['product_name'] === 'KAPYA BİBER' && say_kalem($id3) === 0);
$cok = array_fill(0, 21, ['product_name' => 'nar', 'net_kg' => '10']);
t('kaydet 21 kalemde reddeder', atar(fn() => beyan_kalem_kaydet($pdo, $id3, $cok, 1, $katalog), InvalidArgumentException::class) && say_kalem($id3) === 0);
t('bulunamayan beyan', atar(fn() => beyan_kalem_kaydet($pdo, 424242, $k3, 1, $katalog), InvalidArgumentException::class));
$pdo->exec("INSERT INTO customs_declarations (party_no, product_name, deleted_at) VALUES ('SİLİK', 'X', '2026-01-01 00:00:00')");
$idSilik = (int)$pdo->lastInsertId();
t('silinmiş beyana kalem yazılmaz', atar(fn() => beyan_kalem_kaydet($pdo, $idSilik, $k3, 1, $katalog), InvalidArgumentException::class) && say_kalem($idSilik) === 0);

echo "=== 6. BÜYÜK HARF + transaction ===\n";
beyan_kalem_kaydet($pdo, $id3, [['product_name' => 'limon', 'product_variety' => 'ınci', 'crate_type' => 'karton', 'net_kg' => 5], ['product_name' => 'şeftali', 'product_variety' => 'iri']], 1, $katalog);
$kl = beyan_kalemleri($id3);
t('kalemler Türkçe BÜYÜK HARF', $kl[0]['product_name'] === 'LİMON' && $kl[0]['product_variety'] === 'INCİ' && $kl[0]['crate_type'] === 'KARTON' && $kl[1]['product_name'] === 'ŞEFTALİ' && $kl[1]['product_variety'] === 'İRİ', json_encode([$kl[0]['product_name'], $kl[0]['product_variety'], $kl[1]['product_name'], $kl[1]['product_variety']]));
$a = satir($id3);
t('ana satır özeti de BÜYÜK HARF', $a['product_name'] === 'LİMON + ŞEFTALİ' && $a['product_variety'] === 'INCİ + İRİ');
$onceki = say_kalem($id3);
$pdo->beginTransaction();
beyan_kalem_kaydet($pdo, $id3, $k3, 5, $katalog);
$pdo->rollBack();
t('çağıranın transaction\'ına katılır (rollback geri alır)', say_kalem($id3) === $onceki && satir($id3)['product_name'] === 'LİMON + ŞEFTALİ');

echo "=== 7. beyan_kalem_metinden ===\n";
$ornek = "Yeni beyan\nLTD PROGRESI\nGÜRCİSTAN/KARAYOLU\n\n61-285 parti\n\n4 PALET  NAR HİCAZ\nBÜRÜT      : 3.716\nNET           : 3.328\nTAHTA      : 576 KASA\n\n2 PALET  NAR HİCAZ\nBÜRÜT      : 1.866\nNET           : 1.730\nPLASTİK     : 288 KASA\n\n20 PALET  KAPYA BİBER\nBÜRÜT      : 11.630\nNET           : 9.960\nPLASTİK     : 1.936 KASA\n                                   ALICI: LTD PROGRESI\nİLGİLİ: ANIL BEY\nÇıkış : RENOVA\n";
$e = beyan_kalem_metinden($ornek);
t('örnek mesaj: tam 3 kalem', count($e) === 3, (string)count($e));
$beklenen = [
    ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 4, 'crate_count' => 576, 'crate_type' => 'TAHTA', 'gross_kg' => 3716, 'net_kg' => 3328],
    ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 2, 'crate_count' => 288, 'crate_type' => 'PLASTİK', 'gross_kg' => 1866, 'net_kg' => 1730],
    ['product_name' => 'KAPYA BİBER', 'product_variety' => '', 'pallet_count' => 20, 'crate_count' => 1936, 'crate_type' => 'PLASTİK', 'gross_kg' => 11630, 'net_kg' => 9960],
];
t('örnek mesaj: kalemler birebir', $e === $beklenen, json_encode($e, JSON_UNESCAPED_UNICODE));
$tp = beyan_kalem_toplam($e);
t('örnek toplam: palet 26 / kasa 2800 / brüt 17212 / net 15018', $tp['pallet_count'] === 26 && $tp['crate_count'] === 2800 && (int)$tp['gross_kg'] === 17212 && (int)$tp['net_kg'] === 15018 && $tp['product_name'] === 'NAR + KAPYA BİBER');
$tek = "Yeni beyan\nLTD X\n\n10 PALET  NAR HİCAZ\nBRÜT : 5.000\nNET : 4.500\nTAHTA : 100 KASA\nALICI: X\n";
t('tek ürünlü mesaj → []', beyan_kalem_metinden($tek) === []);
t('boş / alakasız metin → []', beyan_kalem_metinden('') === [] && beyan_kalem_metinden("merhaba\nnasılsın") === []);
$yaz = "3 palet kapya biber\nbrut: 1.000\nnet: 900,5\nplastik: 120 kasa\n5 Palet Limon\nBRUT 2000\nNET 1800\nKARTON : 60 KASA\n";
$e = beyan_kalem_metinden($yaz);
t('küçük harf başlık + BRUT/ondalık virgül/ayraçsız', count($e) === 2 && $e[0]['product_name'] === 'KAPYA BİBER' && $e[0]['gross_kg'] === 1000 && $e[0]['net_kg'] === 900.5
    && $e[1]['product_name'] === 'LİMON' && $e[1]['gross_kg'] === 2000 && $e[1]['crate_type'] === 'KARTON' && $e[1]['crate_count'] === 60, json_encode($e, JSON_UNESCAPED_UNICODE));
$bil = "2 PALET  ŞALGAM KARA\nNET : 100\n3 PALET  GARİP ÜRÜN ADI\nNET : 200\n";
$e = beyan_kalem_metinden($bil);
t('bilinen ürün öneki → ürün/çeşit; bilinmeyen → tüm kalıntı ürün (tahmin yok)', count($e) === 2 && $e[0]['product_name'] === 'ŞALGAM' && $e[0]['product_variety'] === 'KARA'
    && $e[1]['product_name'] === 'GARİP ÜRÜN ADI' && $e[1]['product_variety'] === '', json_encode($e, JSON_UNESCAPED_UNICODE));
$kat = beyan_kalem_metinden("1 PALET  ZENCEFİL TAZE\nNET : 5\n1 PALET  NAR\nNET : 6\n", [['id' => '9', 'ad' => 'Zencefil']]);
t('katalog ürünü bilinen sayılır', $kat[0]['product_name'] === 'ZENCEFİL' && $kat[0]['product_variety'] === 'TAZE' && $kat[1]['product_name'] === 'NAR');
$eksik = beyan_kalem_metinden("2 PALET NAR\n3 PALET ELMA\n");
t('sayı satırı olmayan bloklar null alanlı', count($eksik) === 2 && $eksik[0]['gross_kg'] === null && $eksik[0]['crate_count'] === null && $eksik[0]['crate_type'] === '');
t('beyan_kalem_sayi_oku Türkçe binlik', beyan_kalem_sayi_oku('3.716') === 3716.0 && beyan_kalem_sayi_oku('11.630') === 11630.0 && beyan_kalem_sayi_oku('1.936') === 1936.0
    && beyan_kalem_sayi_oku('12,5') === 12.5 && beyan_kalem_sayi_oku('1.234.567') === 1234567.0 && beyan_kalem_sayi_oku('abc') === null && beyan_kalem_sayi_oku('3716.') === 3716.0);

// v645: tek satıra sığmış / madde imli / yıldızlı mesaj biçimleri de 3 kalem verir
$bes = beyan_kalem_beklenen3();
$tekSatir = "61-285 parti\n4 PALET NAR HİCAZ tahta 576 kasa brüt 3.716 net 3.328\n2 PALET NAR HİCAZ plastik 288 kasa brüt 1.866 net 1.730\n20 PALET KAPYA BİBER plastik 1.936 kasa brüt 11.630 net 9.960\nALICI: LTD";
t('tek satır biçimi: 3 kalem birebir', beyan_kalem_metinden($tekSatir) === $bes, json_encode(beyan_kalem_metinden($tekSatir), JSON_UNESCAPED_UNICODE));
$madde = "• 4 PALET NAR HİCAZ\n- BRÜT 3.716 NET 3.328\n- TAHTA 576 KASA\n\n*2 PALET NAR HİCAZ*\nBRÜT 1.866 / NET 1.730\n288 PLASTİK KASA\n\n\u{200E}20 PALET KAPYA BİBER\nBRÜT:11.630 NET:9.960\nPLASTİK: 1.936 KASA";
t('madde imli/yıldızlı/aynı satırda brüt+net biçimi: 3 kalem birebir', beyan_kalem_metinden($madde) === $bes, json_encode(beyan_kalem_metinden($madde), JSON_UNESCAPED_UNICODE));
function beyan_kalem_beklenen3(): array {
    return [
        ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 4, 'crate_count' => 576, 'crate_type' => 'TAHTA', 'gross_kg' => 3716, 'net_kg' => 3328],
        ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 2, 'crate_count' => 288, 'crate_type' => 'PLASTİK', 'gross_kg' => 1866, 'net_kg' => 1730],
        ['product_name' => 'KAPYA BİBER', 'product_variety' => '', 'pallet_count' => 20, 'crate_count' => 1936, 'crate_type' => 'PLASTİK', 'gross_kg' => 11630, 'net_kg' => 9960],
    ];
}

echo "\n";
if ($fails > 0) { echo "SONUÇ: $fails / $tests BAŞARISIZ\n"; exit(1); }
echo "SONUÇ: $tests / $tests geçti\n";
