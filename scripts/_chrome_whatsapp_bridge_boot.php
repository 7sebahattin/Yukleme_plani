<?php
// =========================================================
// scripts/_chrome_whatsapp_bridge_boot.php — Chrome WhatsApp Bridge testleri için ORTAK izole önyükleme
// (chrome_whatsapp_bridge_smoke.php + chrome_whatsapp_bridge_popup_fixture.php). Bellek içi SQLite + stub'lar;
// canlı DB'ye, ağa, migrate'e dokunmaz. Doğrudan çalıştırılmaz.
// =========================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/config/beyan_permissions.php';
require_once $root . '/config/buyuk_harf.php';   // tr_buyuk (kalemli beyan çekirdeği kullanır)

// helpers.php üst düzeyde auto-migration tetikleyebildiğinden yalnız ilgili gerçek
// beyan yardımcı fonksiyonlarını tokenizer ile izole yükle (beyan_data_smoke.php deseni).
$wanted = array_flip([
    'tr_upper',
    'hks_eslesme_norm',
    'beyan_statuses',
    'beyan_durum_akis_sirasi',
    'beyan_kapali_durumlar',
    'beyan_suggest_fields',
    'beyan_suggest_normalize',
    'beyan_num_or_null',
    'beyan_int_or_null',
    'beyan_veri_dogrula',
    'beyan_plaka_normalize',
    'beyan_telefon_normalize',
    'beyan_gonderici_coz',
    'beyan_hks_secimleri_coz',
    'beyan_hks_form_oku',
    'beyan_hks_urun_otomatik',
    'beyan_hks_urun_post_coz',
    'bb_tahmin',
    'bb_urun_benzer',
]);

$tokens = token_get_all((string)file_get_contents($root . '/config/helpers.php'));
for ($i = 0, $n = count($tokens); $i < $n; $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
    $j = $i + 1;
    while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
    if (!isset($tokens[$j]) || !is_array($tokens[$j]) || !isset($wanted[$tokens[$j][1]])) continue;
    $code = '';
    $depth = 0;
    $started = false;
    for (; $i < $n; $i++) {
        $tok = $tokens[$i];
        $code .= is_array($tok) ? $tok[1] : $tok;
        if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            $started = true;
        }
        if ($tok === '}' && --$depth === 0 && $started) break;
    }
    eval($code);
}

// İzole DB + yetki + katalog stubları (canlı DB YOK)
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));

function db(): PDO
{
    global $pdo;
    return $pdo;
}

$GLOBALS['_test_perms'] = [
    'create' => true, 'read' => true, 'status' => true,
    'contact.read' => true, 'contact.write' => true,
    'analysis.read' => true, 'analysis.write' => true,
    'source.read' => true, 'source.write' => true,
    'hks.read' => true, 'hks.write' => true,
];
$GLOBALS['_test_kap_edit'] = false;
$GLOBALS['_test_audit_events'] = [];

function can_beyan(string $perm): bool
{
    return (bool)($GLOBALS['_test_perms'][$perm] ?? false);
}
function beyan_kart_of(string $status): string
{
    return in_array($status, beyan_kapali_durumlar(), true) ? 'kap' : 'acik';
}
function can_beyan_kart(string $status, string $action): bool
{
    if (beyan_kart_of($status) === 'kap') return (bool)$GLOBALS['_test_kap_edit'];
    return true;
}
function bb_katalog(): array
{
    return [
        'urunler' => [
            ['id' => '101', 'ad' => 'BİBER (KAPYA)'],
            ['id' => '102', 'ad' => 'DOMATES'],
            ['id' => '103', 'ad' => 'NAR'],
        ],
        'ulkeler' => [
            ['id' => '643', 'ad' => 'RUSYA'],
            ['id' => '276', 'ad' => 'ALMANYA'],
        ],
    ];
}
function hks_eslesme_bul(string $tip, string $ad): ?array { return null; }
function audit_log_event(string $action, string $entity, int $id, $old = null, $new = null): void
{
    $GLOBALS['_test_audit_events'][] = compact('action', 'entity', 'id', 'new');
}

// Test tabloları (users, hks_firmalar, customs_declarations)
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT, display_name TEXT, is_active INTEGER)');
$pdo->exec("INSERT INTO users VALUES (1, 'op1', 'op1@example.test', 'Operatör Bir', 1)");
$pdo->exec("INSERT INTO users VALUES (2, 'pasif', 'p@example.test', 'Pasif Kullanıcı', 0)");

$pdo->exec('CREATE TABLE hks_firmalar (id TEXT PRIMARY KEY, ad TEXT)');
$pdo->exec("INSERT INTO hks_firmalar VALUES ('F1', 'TEST İHRACAT A.Ş.')");

$pdo->exec('CREATE TABLE customs_declarations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    raw_text TEXT, unmatched_text TEXT, declaration_title TEXT, company_name TEXT, company_address TEXT,
    transport_type TEXT, vehicle_plate TEXT, line_type TEXT, party_no TEXT, pallet_count INTEGER,
    product_name TEXT, product_variety TEXT, gross_kg NUMERIC, net_kg NUMERIC, crate_count INTEGER,
    crate_type TEXT, exit_depot TEXT, contact_person TEXT, buyer_name TEXT, brand TEXT, status TEXT,
    analysis_note TEXT, sample_taken_at TEXT, analysis_result_at TEXT,
    hks_firma_id TEXT, hks_urun_id TEXT, hks_urun_ad TEXT, hks_ulke_id TEXT, hks_ulke_ad TEXT, note TEXT,
    sample_gross_kg NUMERIC, sample_net_kg NUMERIC, sample_crate_type TEXT, sample_crate_count INTEGER,
    tractor_plate TEXT, sender_company_name TEXT, driver_name TEXT, driver_phone TEXT,
    created_by INTEGER, updated_by INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT
)');

require_once $root . '/config/chrome_whatsapp_bridge.php';

$rlTmp = sys_get_temp_dir() . '/cw_bridge_rl_test_' . getmypid();
@mkdir($rlTmp, 0700, true);
$GLOBALS['_cw_bridge_rl_dir'] = $rlTmp;
register_shutdown_function(static function () use ($rlTmp): void {
    foreach (glob($rlTmp . '/*') ?: [] as $f) @unlink($f);
    @rmdir($rlTmp);
});

// ── v644 ortak test verisi: örnek çok ürünlü mesaj + sahte AI taşıyıcısı ──
// Gerçek WhatsApp mesajı (kişisel isim yok). Eklenti ekran görüntüsündeki toplam: Palet 26 / Kasa 2800 / Brüt 17212 / Net 15018.
$ornekMesaj = "Yeni beyan\nLTD PROGRESI\nGÜRCİSTAN/KARAYOLU\n\n61-285 parti\n\n"
    . "4 PALET  NAR HİCAZ\nBÜRÜT      : 3.716\nNET           : 3.328\nTAHTA      : 576 KASA\n\n"
    . "2 PALET  NAR HİCAZ\nBÜRÜT      : 1.866\nNET           : 1.730\nPLASTİK     : 288 KASA\n\n"
    . "20 PALET  KAPYA BİBER\nBÜRÜT      : 11.630\nNET           : 9.960\nPLASTİK     : 1.936 KASA\n"
    . "                                   ALICI: LTD PROGRESI\nİLGİLİ: ANIL BEY\nÇıkış : RENOVA";

function kalem_ai(array $payload): AIParserService
{
    return new AIParserService('groq', 'test-key', 'openai/gpt-oss-120b', static fn(): array => [
        'status' => 200,
        'body' => json_encode(['choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]]]),
    ]);
}
function kalem_payload(array $fields, array $items, array $extra = []): array
{
    $bos = array_fill_keys(array_keys(AIParserService::beyanAlanlar()), null);
    return array_merge([
        'is_beyan' => true,
        'fields' => array_merge($bos, ['party_no' => '61-285', 'buyer_name' => 'LTD PROGRESI', 'exit_depot' => 'RENOVA',
            'sender_company_name' => 'TEST İHRACAT A.Ş.', 'country_name' => 'GÜRCİSTAN', 'transport_type' => 'KARAYOLU'], $fields, ['items' => $items]),
        'confidence' => 85, 'field_confidence' => [], 'uncertain_fields' => [], 'conflicts' => [],
        'missing_required' => [], 'explanation' => 'Sentetik.', 'unmatched_text' => null,
    ], $extra);
}
$ornekKalemler = [
    ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 4, 'crate_count' => 576, 'crate_type' => 'TAHTA', 'gross_kg' => '3.716', 'net_kg' => '3.328'],
    ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 2, 'crate_count' => 288, 'crate_type' => 'PLASTİK', 'gross_kg' => '1.866', 'net_kg' => '1.730'],
    ['product_name' => 'KAPYA BİBER', 'product_variety' => null, 'pallet_count' => 20, 'crate_count' => 1936, 'crate_type' => 'PLASTİK', 'gross_kg' => '11.630', 'net_kg' => '9.960'],
];
$topAlan = ['pallet_count' => 26, 'crate_count' => 2800, 'gross_kg' => '17.212', 'net_kg' => '15.018', 'product_name' => 'NAR', 'crate_type' => 'TAHTA'];

