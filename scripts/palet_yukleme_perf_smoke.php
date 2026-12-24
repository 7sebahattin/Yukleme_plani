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

echo "Performans paketi 1: $gecti geçti, $kaldi kaldı\n";
exit($kaldi ? 1 : 0);
