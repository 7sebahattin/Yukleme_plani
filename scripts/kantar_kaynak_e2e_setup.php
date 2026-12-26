<?php
// =========================================================
// scripts/kantar_kaynak_e2e_setup.php — scripts/kantar_kaynak_smoke.js için KALICI dosya SQLite hazırlar (canlı DB'ye HİÇ dokunmaz).
//   php scripts/kantar_kaynak_e2e_setup.php <db-yolu>            → örnek veri (kk_kur)
//   php scripts/kantar_kaynak_e2e_setup.php <db-yolu> say <sql>  → tek sayı (SELECT COUNT(*) …) yazar (DB gerçeği)
// =========================================================
$yol = (string)($argv[1] ?? '');
if ($yol === '') { fwrite(STDERR, "Kullanım: php scripts/kantar_kaynak_e2e_setup.php <db-yolu> [say <sql>]\n"); exit(2); }
putenv('STOK_E2E_DB=' . $yol);
require_once __DIR__ . '/_stok_test_lib.php';
require_once __DIR__ . '/_kantar_test_lib.php';
require_once dirname(__DIR__) . '/config/kantar_alanlari_core.php';
if (($argv[2] ?? '') === 'say') {
    $sql = (string)($argv[3] ?? '');
    if (!preg_match('/^SELECT COUNT\(\*\) FROM [a-z_]+( WHERE [^;]*)?$/i', $sql)) { fwrite(STDERR, "yalnız SELECT COUNT(*)\n"); exit(2); }
    echo (int)db()->query($sql)->fetchColumn(), "\n";
    exit(0);
}
kk_kur(db());
kantar_alanlari_migrate(db());   // v730: dağıtım seçimi açık (migrate kartına basılmış hâl)
echo "hazir\n";
