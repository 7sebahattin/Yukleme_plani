<?php
// =========================================================
// scripts/chrome_whatsapp_bridge_popup_fixture.php — popup.js (eklenti) Playwright testi için GERÇEK sunucu çıktıları
// JSON üretir: gerçek cw_bridge_beyan_schema + gerçek cw_bridge_process_message (sahte AI) sonuçları.
// Bellek içi SQLite; canlı DB/ağ YOK. Kullanım: php scripts/chrome_whatsapp_bridge_popup_fixture.php [kalem_tablosu_yok]
// =========================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/scripts/_chrome_whatsapp_bridge_boot.php';

$kalemTablosuYok = in_array('kalem_tablosu_yok', $argv ?? [], true);
if (!$kalemTablosuYok) {
    beyan_kalem_migrate($pdo);   // yalnız bu bellek içi DB
}

$ctx = ['chat_name' => 'Fixture Grup', 'chat_type' => 'group', 'sender_name' => 'Kullanıcı A', 'message_timestamp' => '11:00, 09.12.2026'];
$multi = cw_bridge_process_message($pdo, $ctx + ['source_message_id' => 'fx1', 'raw_text' => $ornekMesaj], ['id' => 1], 1,
    kalem_ai(kalem_payload($topAlan, [])));
$tek = cw_bridge_process_message($pdo, $ctx + ['source_message_id' => 'fx2', 'raw_text' => "Yeni beyan\n12 PALET DOMATES\nBRÜT: 6.400\nNET: 5.800"], ['id' => 1], 1,
    kalem_ai(kalem_payload(['product_name' => 'DOMATES', 'pallet_count' => 12, 'gross_kg' => '6.400', 'net_kg' => '5.800'], [])));

echo json_encode([
    'schema' => cw_bridge_beyan_schema($pdo, true),
    'multi'  => $multi,
    'single' => $tek,
    'ornek'  => $ornekMesaj,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
