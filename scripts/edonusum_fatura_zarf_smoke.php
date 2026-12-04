<?php
// =========================================================
// scripts/edonusum_fatura_zarf_smoke.php — edonusum_zarf_olustur() fatura_id ön-doldurma testi
//   php scripts/edonusum_fatura_zarf_smoke.php   → çıkış 0 = geçti
//
// Bellek içi SQLite; cari_kartlar / fatura_belgeler / fatura_satirlar tabloları GERÇEK
// DDL'den (cari_tablolar() / fatura_tablolar()) kurulur — sorgudaki kolon adı DDL'de
// yoksa (ör. cari_kartlar.ilce, fatura_satirlar.net_tutar) bu test yakalar.
// Sağlayıcı: EdonusumTestProvider (ağ yok).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }

$ROOT = dirname(__DIR__);
define('EDONUSUM_CRED_KEY', 'test_fatura_zarf_master_key_32b_ok');

$__audit = [];
function db(): PDO { global $pdo; return $pdo; }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function csrf_token(): string { return 'csrf-fatura-zarf-test'; }
function is_admin(): bool { return true; }
function can(string $p): bool { return true; }
function active_depot(): ?string { return 'MERKEZ DEPO'; }
function audit_log_event(string $a, string $m, $id = null, $o = null, $n = null): void {
    global $__audit;
    $__audit[] = ['action' => $a, 'module' => $m, 'id' => $id, 'new' => $n];
}

require_once $ROOT . '/config/db_tx_helpers.php';
require_once $ROOT . '/config/fatura_core.php';      // fatura_tablolar() + (stok_core üzerinden) cari_tablolar()
require_once $ROOT . '/config/edonusum_core.php';

$pass = 0; $fail = 0;
function ok(string $ad, bool $k, string $ip = ''): void {
    global $pass, $fail;
    if ($k) $pass++; else $fail++;
    echo sprintf("%-82s %s%s\n", $ad, $k ? 'OK' : '*** FAIL', $k ? '' : '  ' . $ip);
}

/** MySQL CREATE TABLE → SQLite (kolon tanımları aynen; KEY'ler ayrı CREATE INDEX). */
function ddl_sqlite(string $mysql): array
{
    if (!preg_match('/CREATE TABLE IF NOT EXISTS\s+`([^`]+)`\s*\((.*)\)\s*ENGINE=/si', $mysql, $m)) {
        throw new RuntimeException('DDL ayrıştırılamadı');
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
    $kolonlar = []; $ix = [];
    foreach ($parcalar as $p) {
        $p = preg_replace('/\s+/', ' ', $p);
        if (preg_match('/^UNIQUE KEY `([^`]+)` \((.+)\)$/i', $p, $mm)) { $ix[] = "CREATE UNIQUE INDEX `{$mm[1]}` ON `{$tablo}` ({$mm[2]})"; continue; }
        if (preg_match('/^(?:INDEX|KEY) `([^`]+)` \((.+)\)$/i', $p, $mm)) { $ix[] = "CREATE INDEX `{$mm[1]}` ON `{$tablo}` ({$mm[2]})"; continue; }
        if (preg_match('/^CONSTRAINT `([^`]+)` FOREIGN KEY/i', $p)) continue;
        $kolonlar[] = preg_replace('/\b(?:INT|BIGINT) AUTO_INCREMENT PRIMARY KEY\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $p);
    }
    return ["CREATE TABLE `{$tablo}` (\n  " . implode(",\n  ", $kolonlar) . "\n)", $ix];
}

/** Yeni bellek içi DB; $tablolar = kurulacak cari/fatura tabloları (gerçek DDL). */
function yeni_db(array $tablolar): PDO
{
    $p = new PDO('sqlite::memory:');
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $ddl = cari_tablolar() + fatura_tablolar();
    foreach ($tablolar as $t) {
        [$c, $ix] = ddl_sqlite($ddl[$t]);
        $p->exec($c);
        foreach ($ix as $x) $p->exec($x);
    }
    edonusum_migrate($p);
    return $p;
}

function cari_ekle(PDO $p, array $k): int
{
    $p->prepare('INSERT INTO `cari_kartlar` (kod, unvan, tip, vergi_dairesi, vergi_no, adres, il) VALUES (?, ?, ?, ?, ?, ?, ?)')
      ->execute([$k['kod'], $k['unvan'], 'musteri', $k['vd'], $k['vkn'], $k['adres'], $k['il']]);
    return (int)$p->lastInsertId();
}

/** Fatura başlığı + satırlar (satırlar boş verilebilir). */
function fatura_ekle(PDO $p, ?int $cariId, array $ek = [], array $satirlar = []): int
{
    $p->prepare(
        'INSERT INTO `fatura_belgeler` (tur, belge_no, tarih, depo, cari_id, cari_kod, cari_unvan, cari_vergi_dairesi, cari_vergi_no, cari_adres, cari_il,
         para_birimi, net_toplam, kdv_toplam, genel_toplam, durum) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        'satis', $ek['belge_no'] ?? 'SF2026000001', '2026-11-30', 'MERKEZ DEPO', $cariId ?? 0, 'C0001', 'ÖRNEK GIDA A.Ş.',
        $ek['snap_vd'] ?? null, '1112223334', $ek['snap_adres'] ?? null, $ek['snap_il'] ?? null,
        'TRY', 1750.00, 315.00, 2065.00, 'gecerli',
    ]);
    $fid = (int)$p->lastInsertId();
    if ($satirlar !== []) {
        $st = $p->prepare('INSERT INTO `fatura_satirlar` (belge_id, sira, urun_adi, birim, miktar, birim_fiyat, brut_tutar, tutar, kdv_orani, kdv_tutar)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($satirlar as $i => $s) {
            $st->execute([$fid, $i + 1, $s[0], $s[1], $s[2], $s[3], $s[4], $s[4], $s[5], round($s[4] * $s[5] / 100, 2)]);
        }
    }
    return $fid;
}

function ubl_oku(PDO $p, int $zarfId): string
{
    $st = $p->prepare('SELECT ubl_xml FROM `edonusum_zarflar` WHERE id = ?');
    $st->execute([$zarfId]);
    return (string)$st->fetchColumn();
}

/** UBL'deki AccountingCustomerParty bloğu. */
function alici_blok(string $ubl): string
{
    return preg_match('#<cac:AccountingCustomerParty>(.*?)</cac:AccountingCustomerParty>#s', $ubl, $m) ? $m[1] : '';
}

$prov = new EdonusumTestProvider();
$SATIRLAR = [
    // urun_adi, birim, miktar, birim_fiyat, tutar, kdv_orani
    ['SALKIM DOMATES', 'kg', 100.0, 12.5, 1250.00, 18],
    ['KIRMIZI BİBER',  'kg',  40.0, 12.5,  500.00, 18],
];

echo "=== 1. Fatura + cari kartından alıcı ve satırlar (gerçek DDL) ===\n";
$pdo = yeni_db(['cari_kartlar', 'fatura_belgeler', 'fatura_satirlar']);
$cid = cari_ekle($pdo, ['kod' => 'C0001', 'unvan' => 'ÖRNEK GIDA A.Ş.', 'vd' => 'ANTALYA KURUMLAR', 'vkn' => '1112223334',
                        'adres' => 'HAL KOMPLEKSİ NO:5', 'il' => 'ANTALYA']);
$fid = fatura_ekle($pdo, $cid, [], $SATIRLAR);

$z = edonusum_zarf_olustur($pdo, ['belge_turu' => 'efatura', 'fatura_id' => $fid], 1, $prov);
ok('fatura_id ile zarf oluşturulur (VKN/ünvan faturadan)', !empty($z['ok']) && !empty($z['id']), json_encode($z, JSON_UNESCAPED_UNICODE));
$ubl = ubl_oku($pdo, (int)($z['id'] ?? 0));
$al  = alici_blok($ubl);
ok('UBL alıcı vergi dairesi cari kartından (PartyTaxScheme)',
    str_contains($al, '<cac:PartyTaxScheme><cac:TaxScheme><cbc:Name>ANTALYA KURUMLAR</cbc:Name>'));
ok('UBL alıcı il + adres cari kartından',
    str_contains($al, '<cbc:CityName>ANTALYA</cbc:CityName>') && str_contains($al, '<cbc:StreetName>HAL KOMPLEKSİ NO:5</cbc:StreetName>'));
ok('UBL tam olarak 2 fatura satırı içerir', substr_count($ubl, '<cac:InvoiceLine>') === 2, 'satır=' . substr_count($ubl, '<cac:InvoiceLine>'));
ok('Satır adları ve sırası korunur',
    ($a = strpos($ubl, '<cbc:Name>SALKIM DOMATES</cbc:Name>')) !== false
    && ($b = strpos($ubl, '<cbc:Name>KIRMIZI BİBER</cbc:Name>')) !== false && $a < $b);
ok('Satır tutarı fatura_satirlar.tutar kolonundan (1250.00 / 500.00)',
    str_contains($ubl, '<cbc:LineExtensionAmount currencyID="TRY">1250.00</cbc:LineExtensionAmount>')
    && str_contains($ubl, '<cbc:LineExtensionAmount currencyID="TRY">500.00</cbc:LineExtensionAmount>'));
ok('Satır miktarı, birim kodu (KGM), fiyatı ve KDV oranı aktarılır',
    str_contains($ubl, 'unitCode="KGM">100.00</cbc:InvoicedQuantity>')
    && str_contains($ubl, '<cbc:PriceAmount currencyID="TRY">12.50</cbc:PriceAmount>')
    && str_contains($ubl, '<cbc:Percent>18.00</cbc:Percent>'));
ok('Yedek "Muhtelif Mal/Hizmet" satırı KULLANILMAZ', !str_contains($ubl, 'Muhtelif Mal/Hizmet'));

echo "\n=== 2. Cari kartında boş alan → faturanın alıcı anlık görüntüsü ===\n";
$cid2 = cari_ekle($pdo, ['kod' => 'C0002', 'unvan' => 'İKİNCİ GIDA A.Ş.', 'vd' => null, 'vkn' => '1112223335', 'adres' => null, 'il' => null]);
$fid2 = fatura_ekle($pdo, $cid2, ['belge_no' => 'SF2026000002', 'snap_vd' => 'MURATPAŞA', 'snap_il' => 'ANTALYA', 'snap_adres' => 'SANAYİ CAD. 7'], $SATIRLAR);
$z2  = edonusum_zarf_olustur($pdo, ['belge_turu' => 'efatura', 'fatura_id' => $fid2], 1, $prov);
$al2 = alici_blok(ubl_oku($pdo, (int)($z2['id'] ?? 0)));
ok('Vergi dairesi / il / adres fatura_belgeler.cari_* anlık görüntüsünden dolar',
    !empty($z2['ok']) && str_contains($al2, '<cbc:Name>MURATPAŞA</cbc:Name>')
    && str_contains($al2, '<cbc:CityName>ANTALYA</cbc:CityName>') && str_contains($al2, '<cbc:StreetName>SANAYİ CAD. 7</cbc:StreetName>'));

echo "\n=== 3. Elle girilen alıcı bilgisi ve satırlar ezilmez ===\n";
$fid3 = fatura_ekle($pdo, $cid, ['belge_no' => 'SF2026000003'], $SATIRLAR);
$z3 = edonusum_zarf_olustur($pdo, [
    'belge_turu' => 'efatura', 'fatura_id' => $fid3, 'alici_vd' => 'ELLE VD', 'alici_ilce' => 'KEPEZ',
    'satirlar'   => [['ad' => 'ELLE SATIR', 'miktar' => 1, 'birim' => 'adet', 'birim_fiyat' => 10, 'kdv_oran' => 20, 'tutar' => 10]],
], 1, $prov);
$ubl3 = ubl_oku($pdo, (int)($z3['id'] ?? 0));
$al3  = alici_blok($ubl3);
ok('Elle verilen vergi dairesi korunur, boş il/adres yine cari kartından dolar',
    !empty($z3['ok']) && str_contains($al3, '<cbc:Name>ELLE VD</cbc:Name>') && !str_contains($al3, 'ANTALYA KURUMLAR')
    && str_contains($al3, '<cbc:CityName>ANTALYA</cbc:CityName>') && str_contains($al3, '<cbc:CitySubdivisionName>KEPEZ</cbc:CitySubdivisionName>'));
ok('Elle verilen satırlar fatura satırlarıyla değiştirilmez',
    substr_count($ubl3, '<cac:InvoiceLine>') === 1 && str_contains($ubl3, 'ELLE SATIR') && !str_contains($ubl3, 'SALKIM DOMATES'));

echo "\n=== 4. Fail-soft: cari_kartlar / fatura_satirlar tablosu yok ===\n";
$pdo2 = yeni_db(['fatura_belgeler']);
$fid4 = fatura_ekle($pdo2, 7, ['snap_vd' => 'KONYAALTI', 'snap_il' => 'ANTALYA']);
$z4   = edonusum_zarf_olustur($pdo2, ['belge_turu' => 'efatura', 'fatura_id' => $fid4], 1, $prov);
$ubl4 = ubl_oku($pdo2, (int)($z4['id'] ?? 0));
ok('Eksik tablolar zarf oluşturmayı engellemez (anlık görüntü + yedek satır)',
    !empty($z4['ok']) && str_contains(alici_blok($ubl4), '<cbc:Name>KONYAALTI</cbc:Name>')
    && substr_count($ubl4, '<cac:InvoiceLine>') === 1 && str_contains($ubl4, 'Muhtelif Mal/Hizmet'));

echo "\n=== 5. Statik: sorgular DDL'de olmayan kolon adı taşımaz ===\n";
$src = (string)file_get_contents($ROOT . '/config/edonusum_core.php');
$cariKolon = [];
if (preg_match('/CREATE TABLE IF NOT EXISTS `cari_kartlar` \((.*?)\) ENGINE/s', cari_tablolar()['cari_kartlar'], $mm)) {
    preg_match_all('/^\s*`([a-z_]+)`/m', $mm[1], $kk);
    $cariKolon = $kk[1];
}
$satirKolon = [];
if (preg_match('/CREATE TABLE IF NOT EXISTS `fatura_satirlar` \((.*?)\) ENGINE/s', fatura_tablolar()['fatura_satirlar'], $mm)) {
    preg_match_all('/^\s*`([a-z_]+)`/m', $mm[1], $kk);
    $satirKolon = $kk[1];
}
$kontrol = static function (string $tablo, array $kolonlar) use ($src): array {
    $eksik = [];
    if (preg_match_all('/SELECT ([a-z_, ]+(?: AS [a-z_]+)?(?:, [a-z_]+)*) FROM `' . $tablo . '`/', $src, $q)) {
        foreach ($q[1] as $liste) {
            foreach (array_map('trim', explode(',', $liste)) as $k) {
                $k = preg_replace('/\s+AS\s+.*/i', '', $k);
                if ($k !== '' && !in_array($k, $kolonlar, true)) $eksik[] = $k;
            }
        }
    }
    return $eksik;
};
$e1 = $kontrol('cari_kartlar', $cariKolon);
$e2 = $kontrol('fatura_satirlar', $satirKolon);
ok('edonusum_core cari_kartlar sorgusu yalnız var olan kolonları okur', $cariKolon !== [] && $e1 === [], implode(',', $e1));
ok('edonusum_core fatura_satirlar sorgusu yalnız var olan kolonları okur', $satirKolon !== [] && $e2 === [], implode(',', $e2));

echo "\nÖZET: $pass geçti, $fail kaldı\n";
exit($fail > 0 ? 1 : 0);
