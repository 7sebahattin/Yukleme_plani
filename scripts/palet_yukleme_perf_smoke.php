<?php
/**
 * Palet Fişleri / Yükleme Planı performans paketi 1 — hızlandırılan okumalar eski sorgularla AYNI sonucu vermeli.
 * Çalıştır: php scripts/palet_yukleme_perf_smoke.php   (bellek içi SQLite; veritabanına dokunmaz)
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
require_once dirname(__DIR__) . '/config/sebo_yukleme_kayit.php';

$gecti = 0; $kaldi = 0;
function ok(string $ad, bool $k): void { global $gecti, $kaldi; $k ? $gecti++ : $kaldi++; if (!$k) echo "  ✗ $ad\n"; }

/** Çalıştırılan sorguları sayan PDO. */
class SayanPdo extends PDO {
    public int $n = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false { $this->n++; return parent::prepare($query, $options); }
}
$db = new SayanPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

// ── Ek malzemeler: tek sorgu = palet başına sorgu ──
$db->exec("CREATE TABLE material_definitions (id INTEGER PRIMARY KEY, type TEXT, name TEXT, unit_dara_kg REAL)");
$db->exec("CREATE TABLE pallet_materials (id INTEGER PRIMARY KEY, loading_pallet_id INT, material_id INT, quantity REAL, total_dara_kg REAL)");
foreach ([[1, 'kose', 'KÖŞE', 0.1], [2, 'serit', 'ŞERİT', 0.02], [3, 'file', 'FİLE', 0.3]] as $m) $db->prepare('INSERT INTO material_definitions VALUES (?,?,?,?)')->execute($m);
mt_srand(7);
for ($i = 1; $i <= 900; $i++) {
    $p = mt_rand(1, 700);
    if ($p % 5 === 0) continue;                                   // malzemesiz paletler
    $db->prepare('INSERT INTO pallet_materials VALUES (?,?,?,?,?)')->execute([$i, $p, mt_rand(1, 4), mt_rand(1, 9), 0]);   // 4 = silinmiş tanım
}
$idler = range(1, 700); shuffle($idler);
foreach ([true, false] as $adli) {
    $eskiSql = $adli
        ? 'SELECT pm.*, m.id AS def_id, m.name AS material_name, m.type AS material_type, m.unit_dara_kg AS material_unit FROM pallet_materials pm JOIN material_definitions m ON m.id = pm.material_id WHERE pm.loading_pallet_id = ? ORDER BY pm.id'
        : 'SELECT * FROM pallet_materials WHERE loading_pallet_id = ? ORDER BY id';
    $st = $db->prepare($eskiSql);
    $eski = [];
    foreach ($idler as $id) { $st->execute([$id]); $eski[$id] = $st->fetchAll(); }
    $db->n = 0;
    $yeni = syk_palet_malzemeleri($db, $idler, $adli);
    ok('malzemeler palet palet aynı (' . ($adli ? 'adlı' : 'ham') . ')', $yeni === $eski);
    ok('700 palet = 2 sorgu', $db->n === 2);
    ok('malzemesiz palet boş liste', $yeni[5] === [] && count(array_filter($yeni)) > 300);
}
$db->n = 0;
ok('palet yoksa sorgu da yok', syk_palet_malzemeleri($db, [], true) === [] && $db->n === 0);

// ── Dar palet okuması (Yükleme Planları) = tam okumanın aynı alanları ──
require_once dirname(__DIR__) . '/config/palet_fisleri_core.php';
require_once dirname(__DIR__) . '/config/stok_core.php';
if (is_file(dirname(__DIR__) . '/config/stok_ek_sema.php')) require_once dirname(__DIR__) . '/config/stok_ek_sema.php';
foreach (array_keys(stok_tablolar()) as $t) {
    $db->exec("CREATE TABLE `$t` (id INTEGER PRIMARY KEY" . ($t === 'stok_kartlar' ? ', kod TEXT, ad TEXT, ambalaj_tip_id INT, birim_dara_kg REAL, hks_urun_id TEXT, hks_urun_ad TEXT, hizli INT' : '') . ')');
}
$db->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY, loading_record_id INT, sira_no INT, palet_no TEXT, urun_cinsi TEXT, kasa_adeti INT, brut_kg REAL, dara_kg REAL,
    net_kg REAL, depo TEXT, kasa_cinsi_id INT, palet_tipi_id INT, kasa_stok_id INT, palet_stok_id INT)");
$kartSql = $db->prepare('INSERT INTO stok_kartlar (id, kod, ad) VALUES (?,?,?)');
foreach ([[11, 'S11', 'PLASTİK KASA'], [12, 'S12', 'TAHTA KASA'], [13, 'S13', 'EURO PALET']] as $k) $kartSql->execute($k);
$sec = static fn(array $l): ?int => $l[mt_rand(0, count($l) - 1)];
for ($i = 1; $i <= 400; $i++) {
    // eski tanım / silinmiş tanım (99) / 0 / boş × stok kartı / olmayan kart (77) / boş
    $db->prepare('INSERT INTO loading_pallets VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$i, mt_rand(1, 60), mt_rand(1, 3), 'P' . $i, 'NAR', mt_rand(0, 90), mt_rand(1, 9999) / 10, 5.5,
        mt_rand(1, 9999) / 10, '', $sec([null, 0, 1, 99]), $sec([null, 0, 2, 99]), $sec([null, 0, 11, 12, 77]), $sec([null, 0, 13, 77])]);
}
$alan = array_flip(['id', 'kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'urun_cinsi', 'kasa_cinsi_adi', 'palet_tipi_adi']);
$dar = static function (array $rows) use ($alan): array {
    $o = [];
    foreach ($rows as $r) { $r = array_intersect_key($r, $alan); ksort($r); $o[(int)$r['id']] = $r; }
    ksort($o);
    return $o;
};
$kayitlar = [5, 3, 3, 40, 12, 60, 999, ...range(20, 35)];
$tam = $dar(syk_kayit_paletleri($db, $kayitlar));
ok('dar okuma = tam okuma', count($tam) > 50 && $dar(syk_karsilastirma_paletleri($db, $kayitlar)) === $tam);
ok('stok kartı adı örnekte var', in_array('PLASTİK KASA', array_column($tam, 'kasa_cinsi_adi'), true) && in_array('', array_column($tam, 'kasa_cinsi_adi'), true) && in_array(null, array_column($tam, 'palet_tipi_adi'), true));
ok('kayıt yoksa boş', syk_karsilastirma_paletleri($db, []) === []);

// ── Oturum kilidi: SEBO'ya yazılmamış yeni fişte bırakılmaz (Güncelle ile 'sebo_gonder' yarışmasın), diğerlerinde bırakılır ──
$pf = (string)file_get_contents(dirname(__DIR__) . '/palet_fisleri.php');
ok('kilit koşullu bırakılır', substr_count($pf, 'session_write_close()') === 1
    && str_contains($pf, "if (!pf_sebo_yazilmamis(\$pdo, (int)(\$_POST['id'] ?? 0))) session_write_close();")
    && strpos($pf, 'csrf_check(') < strpos($pf, 'session_write_close()'));

echo "Performans paketi 1: $gecti geçti, $kaldi kaldı\n";
exit($kaldi ? 1 : 0);
