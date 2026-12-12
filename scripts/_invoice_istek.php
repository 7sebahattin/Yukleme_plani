<?php
// =========================================================
// scripts/_invoice_istek.php — Invoice testleri için TEK İSTEK çalıştırıcı (SADECE CLI; alt süreç). scripts/_stok_istek.php'yi sarar:
// spec.files verilirse $_FILES doldurulur ve $GLOBALS['INVOICE_TEST_YUKLEME'] açılır (CLI'de is_uploaded_file her zaman false).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$__spec = json_decode((string)base64_decode((string)getenv('STOK_T_SPEC'), true), true);
if (is_array($__spec) && !empty($__spec['files']) && is_array($__spec['files'])) {
    $_FILES = $__spec['files'];
    $GLOBALS['INVOICE_TEST_YUKLEME'] = true;
}
unset($__spec);
require __DIR__ . '/_stok_istek.php';
