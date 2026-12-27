<?php
// scripts/_fatura_cogalt.php — include-only yardımcı (test değil): scripts/fatura_hiz_smoke.js için uydurma ayna faturasını 730 kez çoğaltır.
//   php scripts/_fatura_cogalt.php <db-yolu> alis|satis   → toplam fatura sayısını basar
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$db = new PDO('sqlite:' . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
[$b, $d] = ($argv[2] ?? 'alis') === 'satis' ? ['sebo_satis_faturalari', 'sebo_satis_fatura_detaylari'] : ['sebo_alis_faturalari', 'sebo_alis_fatura_detaylari'];
$r = $db->query("SELECT * FROM $b ORDER BY sebo_ref LIMIT 1")->fetch();
$ds = $db->query("SELECT * FROM $d WHERE belge_ref = " . (int)$r['sebo_ref'])->fetchAll();
unset($r['id']);
$ekle = static function (string $t, array $x) use ($db): void {
    $db->prepare("INSERT INTO $t (" . implode(',', array_keys($x)) . ') VALUES (' . implode(',', array_fill(0, count($x), '?')) . ')')->execute(array_values($x));
};
$db->beginTransaction();
for ($i = 1; $i <= 730; $i++) {
    $x = ['sebo_ref' => 900000 + $i, 'belge_no' => 5000 + $i, 'tarih' => date('Y-m-d', strtotime('2026-12-20') - 86400 * intdiv($i, 3))] + $r;
    $ekle($b, $x);
    foreach ($ds as $j => $q) { unset($q['id']); $ekle($d, ['sebo_ref' => 9000000 + $i * 10 + $j, 'belge_ref' => $x['sebo_ref']] + $q); }
}
$db->commit();
echo $db->query("SELECT COUNT(*) FROM $b")->fetchColumn(), "\n";
