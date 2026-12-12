<?php
// =========================================================
// scripts/invoice_ui_e2e_setup.php — scripts/invoice_ui_smoke.js için KALICI dosya SQLite (canlı DB'ye HİÇ dokunmaz).
//   php scripts/invoice_ui_e2e_setup.php <db-yolu> [bos|sablon|sema]
//   bos = invoices tablosu boş · sablon = aynı alıcının kayıtlı bir faturası (e-posta/adres şablonu) · sema = tablo YOK
//   php scripts/invoice_ui_e2e_setup.php <db-yolu> say   → JSON {adet, son}
// =========================================================
$yol = (string)($argv[1] ?? '');
if ($yol === '') { fwrite(STDERR, "Kullanım: php scripts/invoice_ui_e2e_setup.php <db-yolu> [bos|sablon|sema|say]\n"); exit(2); }
putenv('STOK_E2E_DB=' . $yol);
require_once __DIR__ . '/_stok_test_lib.php';
require_once dirname(__DIR__) . '/config/invoice_core.php';
$mod = (string)($argv[2] ?? 'bos');
if ($mod === 'say') {
    $son = db()->query('SELECT id, invoice_number, container_no, buyer_name, parti_no, grand_total, payload_json FROM invoices ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    echo json_encode(['adet' => (int)db()->query('SELECT COUNT(*) FROM invoices')->fetchColumn(), 'son' => $son,
        'audit' => db()->query("SELECT action FROM audit_log WHERE module = 'invoice' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($mod !== 'sema') {
    $GLOBALS['_invoice_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void {
        [$c, $ix] = siparis_ddl_sqlite($ddl);
        $p->exec($c);
        foreach ($ix as $x) $p->exec($x);
    };
    invoice_migrate(db());
}
if ($mod === 'sablon') {
    invoice_kaydet(db(), ['fields' => ['invoiceNumber' => 'IHR2026000000099', 'invoiceDate' => '01.12.2026', 'exporterName' => 'ÖRNEK TARIM A.Ş',
        'buyerName' => 'ORNEK FRESH TRADING CO.', 'buyerAddr1' => 'SAMPLE ADDRESS LINE 1', 'buyerAddr2' => 'SAMPLE ADDRESS LINE 2', 'buyerCity' => 'SAMPLE CITY',
        'buyerEmail' => 'alici@example.com', 'containerNo' => 'OLDU0000001', 'notes' => 'Kayıtlı şablon notu'],
        'rows' => [['no' => '1', 'pallets' => '20', 'boxes' => '3.000', 'packing' => 'PLASTIC<br>CASE', 'desc' => 'FRESH POMEGRANATE', 'gross' => '20.000 KG', 'net' => '18.000 KG', 'price' => '$0,40', 'total' => '$7.200,00']],
        'logoVisible' => true, 'footerVisible' => true, 'stampVisible' => true, 'autoCalcEnabled' => true, 'partiNo' => '10-20'], 1);
}
echo "hazir $mod\n";
