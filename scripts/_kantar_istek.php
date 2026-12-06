<?php
// =========================================================
// scripts/_kantar_istek.php — Mal Kabul testleri için TEK İSTEK çalıştırıcı (SADECE CLI; alt süreç). scripts/_stok_istek.php'yi kullanır;
// yalnız rol-veri kapsamı kapılarını (config/role_data_scope.php) etkisiz stub'lar (kapsam testleri role_data_scope_smoke'ta).
// Girdi/çıktı _stok_istek.php ile aynı (STOK_T_SPEC ortam değişkeni → "@@STOK@@" + JSON).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
function role_require_depot_value(?string $depot): void {}
function role_require_kantar_scope(int $id): void {}
require __DIR__ . '/_stok_istek.php';
