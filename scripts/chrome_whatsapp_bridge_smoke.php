<?php
// =========================================================
// scripts/chrome_whatsapp_bridge_smoke.php
//
// ASYA WHATSAPP WEB BRIDGE (Aşama 1) — İzole PHP Smoke Testi
// Bellek içi SQLite + mock AI HTTP transport kullanır; canlı DB'ye ve ağa dokunmaz.
// =========================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
// Ortak izole önyükleme (bellek içi SQLite + stub'lar; v644'te popup fixture ile paylaşılır)
require_once $root . '/scripts/_chrome_whatsapp_bridge_boot.php';

$tests = 0;
$fails = 0;
function ok(string $label, bool $cond): void
{
    global $tests, $fails;
    $tests++;
    if (!$cond) {
        $fails++;
        echo "FAIL: {$label}\n";
    }
}

// ── 1. Gerçek Yeni Beyan Form Şeması ──────────────────────
$schema = cw_bridge_beyan_schema($pdo, true);
$fieldNames = array_column($schema['fields'], 'name');
ok('şema versiyonu tanımlı', $schema['version'] === CW_BRIDGE_SCHEMA_VERSION);
foreach ([
    'party_no', 'buyer_name', 'exit_depot', 'transport_type', 'line_type',
    'sender_company_name', 'hks_ulke_id', 'tractor_plate', 'vehicle_plate',
    'driver_name', 'driver_phone', 'product_name', 'hks_urun_id',
    'product_variety', 'brand', 'pallet_count', 'crate_count', 'crate_type',
    'gross_kg', 'net_kg', 'sample_crate_count', 'sample_crate_type',
    'sample_gross_kg', 'sample_net_kg', 'company_name', 'contact_person',
    'company_address', 'status', 'note', 'sample_taken_at',
    'analysis_result_at', 'analysis_note', 'raw_text', 'unmatched_text',
] as $expectedField) {
    ok("şema gerçek Yeni Beyan alanını içerir: {$expectedField}", in_array($expectedField, $fieldNames, true));
}
ok('şema HKS firmalarını okur', count($schema['hks_firmalar']) === 1 && $schema['hks_firmalar'][0]['id'] === 'F1');
ok('şema HKS ülke kataloğunu okur', count($schema['hks_ulkeler']) === 2);
ok('şema varsayılan durum taslak', current(array_filter($schema['fields'], fn($f) => $f['name'] === 'status'))['default'] === 'taslak');

// ── 2. AI JSON Şeması, Prompt, Sanitizer ve Mock Yanıt ────
$openAiSchema = AIParserService::beyanBridgeSemaOpenAi();
$geminiSchema = AIParserService::beyanBridgeSemaGemini();
ok('OpenAI şeması strict uyumlu (additionalProperties=false)', $openAiSchema['additionalProperties'] === false && $openAiSchema['properties']['fields']['additionalProperties'] === false);
ok('Gemini şeması OBJECT ve zorunlu alanlı', $geminiSchema['type'] === 'OBJECT' && in_array('fields', $geminiSchema['required'], true));

$prompt = AIParserService::beyanBridgeSistemTalimati([
    'schema_version' => $schema['version'],
    'fields'         => $schema['fields'],
    'hks_companies'  => ['TEST İHRACAT A.Ş.'],
    'hks_countries'  => ['RUSYA', 'ALMANYA'],
]);
ok('prompt gerçek alan adlarını içerir', str_contains($prompt, 'sender_company_name') && str_contains($prompt, 'gross_kg'));
ok('prompt uydurma yasağını içerir', str_contains($prompt, 'uydurma') && str_contains($prompt, 'conflicts'));

// Mock AI (1. çağrı geçici 503 → 2. çağrı başarılı JSON — retry testi)
$calls = 0;
$mockPayload = [
    'is_beyan' => true,
    'fields' => [
        'party_no' => '901-A',
        'buyer_name' => 'MOCK ALICI',
        'exit_depot' => 'MOCK DEPO',
        'transport_type' => 'DENİZYOLU',
        'line_type' => 'MOCK HAT',
        'sender_company_name' => 'TEST İHRACAT A.Ş.',
        'country_name' => 'RUSYA',
        'tractor_plate' => '34 abc 123',
        'vehicle_plate' => '34 ddd 456',
        'driver_name' => 'Test Şoför',
        'driver_phone' => '+90 555 111 22 33',
        'product_name' => 'DOMATES',
        'product_variety' => 'Salkım',
        'brand' => 'MOCKMARKA',
        'pallet_count' => 12,
        'crate_count' => 1200,
        'crate_type' => 'PLASTİK',
        'gross_kg' => '6.400',
        'net_kg' => '5.800',
        'sample_crate_count' => null,
        'sample_crate_type' => null,
        'sample_gross_kg' => null,
        'sample_net_kg' => null,
        'company_name' => null,
        'contact_person' => null,
        'company_address' => null,
        'note' => 'Sentetik birim test verisi',
    ],
    'confidence' => 88,
    'field_confidence' => [
        ['field' => 'party_no', 'level' => 'high'],
        ['field' => 'brand', 'level' => 'low'],
    ],
    'uncertain_fields' => ['brand'],
    'conflicts' => [],
    'missing_required' => [],
    'explanation' => 'Sentetik test eşleştirmesi.',
    'unmatched_text' => 'Ek kontrol satırı',
];

$mockAi = new AIParserService('groq', 'test-key', 'openai/gpt-oss-120b', function () use (&$calls, $mockPayload): array {
    $calls++;
    if ($calls === 1) {
        return ['status' => 503, 'body' => '{"error":{"message":"transient"}}'];
    }
    return [
        'status' => 200,
        'body' => json_encode(['choices' => [['message' => ['content' => json_encode($mockPayload, JSON_UNESCAPED_UNICODE)]]]]),
    ];
});

$parsedAi = $mockAi->parseBeyanBridge('Sentetik test metni', ['schema_version' => $schema['version'], 'fields' => $schema['fields']]);
ok('geçici 503 hatasında 1 kez tekrar dener', $calls === 2);
ok('parseBeyanBridge is_beyan=true döner', $parsedAi['is_beyan'] === true);
ok('Türkçe binlik sayı doğru çevrilir (6.400 -> 6400)', $parsedAi['fields']['gross_kg'] === 6400.0 && $parsedAi['fields']['net_kg'] === 5800.0);
ok('düşük güvenli alan uncertain_fields içine alınır', in_array('brand', $parsedAi['uncertain_fields'], true));

// Groq HTTP 400 json_schema doğrulama hatasında json_object fallback testi
$fbCalls = 0;
$fbBodyTypes = [];
$mockSchemaFbAi = new AIParserService('groq', 'test-key', 'openai/gpt-oss-120b', function ($u, $h, $b) use (&$fbCalls, &$fbBodyTypes, $mockPayload): array {
    $fbCalls++;
    $req = json_decode($b, true);
    $fbBodyTypes[] = (string)($req['response_format']['type'] ?? '');
    if ($fbCalls === 1) {
        return ['status' => 400, 'body' => '{"error":{"message":"Generated JSON does not match the expected schema."}}'];
    }
    return [
        'status' => 200,
        'body' => json_encode(['choices' => [['message' => ['content' => json_encode($mockPayload, JSON_UNESCAPED_UNICODE)]]]]),
    ];
});
$fbRes = $mockSchemaFbAi->parseBeyanBridge('Sentetik fallback testi', ['schema_version' => $schema['version'], 'fields' => $schema['fields']]);
ok('Groq HTTP 400 schema hatasında json_object kipine düşüp başarıyla çözer',
    $fbCalls === 2 && $fbBodyTypes === ['json_schema', 'json_object'] && $fbRes['is_beyan'] === true);

// Çelişki ve beyan-olmayan mesaj sanitizer testleri
$conflictSan = AIParserService::sanitizeBeyanBridge([
    'is_beyan' => true,
    'fields' => ['gross_kg' => 1000, 'net_kg' => 1500, 'party_no' => 'X1'],
    'confidence' => 50,
    'field_confidence' => [],
    'uncertain_fields' => [],
    'conflicts' => [],
    'missing_required' => [],
    'explanation' => '',
    'unmatched_text' => null,
]);
ok('net_kg > gross_kg çelişkisi gizlenmez', count($conflictSan['conflicts']) >= 1 && in_array('net_kg', $conflictSan['uncertain_fields'], true));

$nonBeyanSan = AIParserService::sanitizeBeyanBridge([
    'is_beyan' => false,
    'fields' => ['party_no' => '999', 'product_name' => 'DOMATES'],
    'confidence' => 80,
]);
ok('is_beyan=false ise tüm alanlar null ve confidence=0', $nonBeyanSan['fields']['party_no'] === null && $nonBeyanSan['confidence'] === 0);

// ── 3. Eşleştirme Kodu (Tek Kullanımlık / Süreli) + Token Hash & İptal ──
$pair = cw_bridge_create_pairing_code($pdo, 1, 600);
ok('eşleştirme kodu üretilir', str_starts_with($pair['code'], 'ASYA-'));
$storedCode = (string)$pdo->query('SELECT code_hash FROM cw_bridge_pairings ORDER BY id DESC LIMIT 1')->fetchColumn();
ok('eşleştirme kodu DB\'de düz metin değil hash saklanır', $storedCode !== $pair['code'] && strlen($storedCode) === 64);

$ex1 = cw_bridge_exchange_pairing_code($pdo, $pair['code'], 'Test Chrome');
ok('eşleştirme kodu token üretir', $ex1['ok'] === true && str_starts_with((string)$ex1['token'], 'cwb_'));
$storedTok = (string)$pdo->query('SELECT token_hash FROM cw_bridge_tokens ORDER BY id DESC LIMIT 1')->fetchColumn();
ok('token DB\'de hash olarak saklanır', $storedTok !== $ex1['token'] && strlen($storedTok) === 64);

$exReuse = cw_bridge_exchange_pairing_code($pdo, $pair['code'], 'Tekrar');
ok('tek kullanımlık kod ikinci kez reddedilir', $exReuse['ok'] === false);

// Süresi dolmuş kod reddedilir
$pairExp = cw_bridge_create_pairing_code($pdo, 1, 600);
$pdo->exec("UPDATE cw_bridge_pairings SET expires_at = '2020-01-01 00:00:00' WHERE code_hash = " . $pdo->quote(cw_bridge_hash_secret($pairExp['code'])));
ok('süresi dolmuş kod reddedilir', cw_bridge_exchange_pairing_code($pdo, $pairExp['code'])['ok'] === false);

// Pasif kullanıcı kodu reddedilir
$pairPassive = cw_bridge_create_pairing_code($pdo, 2, 600);
ok('pasif kullanıcı eşleştirmesi reddedilir', cw_bridge_exchange_pairing_code($pdo, $pairPassive['code'])['ok'] === false);

// Token doğrulama ve iptal
$authOk = cw_bridge_authenticate_token($pdo, (string)$ex1['token']);
ok('geçerli token kullanıcıyı doğrular', $authOk !== null && $authOk['user']['id'] === 1);
ok('token iptal edilir', cw_bridge_revoke_token($pdo, (int)$ex1['token_id'], 1) === true);
ok('iptal edilen token reddedilir', cw_bridge_authenticate_token($pdo, (string)$ex1['token']) === null);

// ── 4. Mesaj İşleme, Mükerrer Kontrolü, Katalog Eşleştirme ─
$mockAiOk = new AIParserService('groq', 'test-key', 'openai/gpt-oss-120b', static function () use ($mockPayload): array {
    return [
        'status' => 200,
        'body' => json_encode(['choices' => [['message' => ['content' => json_encode($mockPayload, JSON_UNESCAPED_UNICODE)]]]]),
    ];
});

$proc1 = cw_bridge_process_message($pdo, [
    'chat_name' => 'Test Grup',
    'chat_type' => 'group',
    'source_message_id' => 'msg_001',
    'sender_name' => 'Kullanıcı A',
    'message_timestamp' => '10:00, 27.11.2026',
    'raw_text' => 'Sentetik beyan mesajı 901-A',
], ['id' => 1], 1, $mockAiOk);

ok('mesaj AI ile işlenir (henüz beyan tablosuna yazmaz)', $proc1['ok'] === true && $proc1['duplicate'] === false && (int)$pdo->query('SELECT COUNT(*) FROM customs_declarations')->fetchColumn() === 0);
ok('HKS firma, ürün ve ülke katalogdan çözülür',
    $proc1['ai_result']['form_fields']['hks_firma_id'] === 'F1'
    && $proc1['ai_result']['form_fields']['hks_urun_id'] === '102'
    && $proc1['ai_result']['form_fields']['hks_ulke_id'] === '643');

// Aynı mesaj tekrar gelirse mükerrer yakalanır
$procDup = cw_bridge_process_message($pdo, [
    'chat_name' => 'Test Grup',
    'chat_type' => 'group',
    'source_message_id' => 'msg_001',
    'sender_name' => 'Kullanıcı A',
    'message_timestamp' => '10:00, 27.11.2026',
    'raw_text' => 'Sentetik beyan mesajı 901-A',
], ['id' => 1], 1, $mockAiOk);
ok('aynı mesaj tekrar tarandığında mükerrer olarak yakalanır', $procDup['ok'] === true && $procDup['duplicate'] === true);

// ── 5. Onay, Validasyon, Geçersiz Seçenekler, Yetki ve DB Kaydı ─
$noConfirm = cw_bridge_create_beyan_draft($pdo, $proc1['ai_result']['form_fields'], ['id' => 1], $proc1['bridge_message_id'], false);
ok('kullanıcı onayı olmadan kayıt reddedilir', $noConfirm['ok'] === false && $noConfirm['http_status'] === 422);

$badStatus = cw_bridge_create_beyan_draft($pdo, array_merge($proc1['ai_result']['form_fields'], ['status' => 'uydurma_durum']), ['id' => 1], $proc1['bridge_message_id'], true);
ok('geçersiz durum seçeneği reddedilir', $badStatus['ok'] === false);

$closedNoPerm = cw_bridge_create_beyan_draft($pdo, array_merge($proc1['ai_result']['form_fields'], ['status' => 'yuklendi']), ['id' => 1], $proc1['bridge_message_id'], true);
ok('yetkisiz kapalı durum reddedilir', $closedNoPerm['ok'] === false);

$badHksCountry = cw_bridge_create_beyan_draft($pdo, array_merge($proc1['ai_result']['form_fields'], ['hks_ulke_id' => '999999']), ['id' => 1], $proc1['bridge_message_id'], true);
ok('katalog dışı HKS ülke ID reddedilir', $badHksCountry['ok'] === false);

$missingSender = cw_bridge_create_beyan_draft($pdo, array_merge($proc1['ai_result']['form_fields'], ['sender_company_name' => '']), ['id' => 1], $proc1['bridge_message_id'], true);
ok('zorunlu Gönderici Firma boşsa reddedilir', $missingSender['ok'] === false);

$netGtGross = cw_bridge_create_beyan_draft($pdo, array_merge($proc1['ai_result']['form_fields'], ['gross_kg' => '100', 'net_kg' => '200']), ['id' => 1], $proc1['bridge_message_id'], true);
ok('net KG > brüt KG reddedilir', $netGtGross['ok'] === false);

// Yetkisiz kullanıcı (beyan.create = false) reddedilir
$GLOBALS['_test_perms']['create'] = false;
$noPerm = cw_bridge_create_beyan_draft($pdo, $proc1['ai_result']['form_fields'], ['id' => 1], $proc1['bridge_message_id'], true);
ok('beyan.create yetkisi yoksa 403 döner', $noPerm['ok'] === false && $noPerm['http_status'] === 403);
$GLOBALS['_test_perms']['create'] = true;

// Geçerli onaylı taslak kaydı
$saved = cw_bridge_create_beyan_draft($pdo, $proc1['ai_result']['form_fields'], ['id' => 1], $proc1['bridge_message_id'], true);
ok('onay sonrası beyan taslağı customs_declarations tablosuna kaydedilir', $saved['ok'] === true && $saved['declaration_id'] > 0 && $saved['status'] === 'taslak');

$declRow = $pdo->query('SELECT * FROM customs_declarations WHERE id = ' . (int)$saved['declaration_id'])->fetch();
ok('kayıtta orijinal raw_text, plaka normalize ve HKS eşleşmeleri korunur',
    $declRow['raw_text'] === 'Sentetik beyan mesajı 901-A'
    && $declRow['tractor_plate'] === '34ABC123'
    && $declRow['vehicle_plate'] === '34DDD456'
    && $declRow['hks_firma_id'] === 'F1'
    && $declRow['hks_ulke_id'] === '643'
    && $declRow['status'] === 'taslak');

$msgRow = $pdo->query('SELECT status, declaration_id FROM cw_bridge_messages WHERE id = ' . (int)$proc1['bridge_message_id'])->fetch();
ok('cw_bridge_messages kaydı oluşturulan beyan ID ile bağlanır', $msgRow['status'] === 'draft_created' && (int)$msgRow['declaration_id'] === (int)$saved['declaration_id']);
ok('audit_log_event chrome_whatsapp_bridge kaynağıyla çağrılır', count($GLOBALS['_test_audit_events']) === 1 && $GLOBALS['_test_audit_events'][0]['new']['source'] === 'chrome_whatsapp_bridge');

// Aynı köprü mesajıyla 2. kez taslak oluşturma engellenir (409)
$dupDraft = cw_bridge_create_beyan_draft($pdo, $proc1['ai_result']['form_fields'], ['id' => 1], $proc1['bridge_message_id'], true);
ok('aynı köprü mesajı için ikinci taslak 409 ile engellenir', $dupDraft['ok'] === false && $dupDraft['http_status'] === 409);

// Farklı mesaj ama aynı parti numarası → uyarı döner, mevcut kayda dokunmaz
$procSameRef = cw_bridge_process_message($pdo, [
    'chat_name' => 'Test Grup',
    'chat_type' => 'group',
    'source_message_id' => 'msg_002',
    'sender_name' => 'Kullanıcı B',
    'message_timestamp' => '10:05, 27.11.2026',
    'raw_text' => 'Farklı mesaj ama aynı parti 901-A',
], ['id' => 1], 1, $mockAiOk);
ok('farklı mesajda aynı parti no için referans uyarısı döner', $procSameRef['ok'] === true && count($procSameRef['duplicate_reference_warnings']) >= 1);

// ── 6. Güvenlik: CORS, HTTPS ve Hız Sınırı ────────────────
ok('CORS yalnız izinli originleri kabul eder',
    cw_bridge_allowed_origin('https://asya.scai.tr') === 'https://asya.scai.tr'
    && cw_bridge_allowed_origin('chrome-extension://aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa') !== null
    && cw_bridge_allowed_origin('https://evil.example.com') === null);

$rl1 = cw_bridge_rate_limit('test-bucket', 2, 60, 1000);
$rl2 = cw_bridge_rate_limit('test-bucket', 2, 60, 1001);
$rl3 = cw_bridge_rate_limit('test-bucket', 2, 60, 1002);
ok('hız sınırı limiti aşılınca engeller', $rl1['ok'] === true && $rl2['ok'] === true && $rl3['ok'] === false && $rl3['retry_after'] >= 1);

// AI hata senaryoları (quota 429 → HTTP 429)
$mockQuotaAi = new AIParserService('groq', 'test-key', 'openai/gpt-oss-120b', static fn() => ['status' => 429, 'body' => '{"error":{"message":"rate limit"}}']);
$procErr = cw_bridge_process_message($pdo, [
    'chat_name' => 'Test Grup',
    'source_message_id' => 'msg_err_1',
    'raw_text' => 'Hata testi mesajı',
], ['id' => 1], 1, $mockQuotaAi);
ok('AI 429 kota hatası düzgün HTTP 429 olarak döner', $procErr['ok'] === false && $procErr['http_status'] === 429);

// ── 7. Chrome Eklentisi Tek-Tık ZIP Paketi ────────────────
$extZip = cw_bridge_extension_zip($root . '/chrome-extension/asya-whatsapp-bridge');
ok('eklenti ZIP geçerli PKZIP başlığıyla üretilir', strncmp($extZip, "PK\x03\x04", 4) === 0 && strlen($extZip) > 5000);
foreach (['manifest.json', 'service-worker.js', 'content.js', 'popup.html', 'popup.css', 'popup.js', 'README.md'] as $zf) {
    ok("eklenti ZIP dosyasını içerir: {$zf}", str_contains($extZip, 'asya-whatsapp-bridge/' . $zf));
}

// ── 8. Şehir/Ülke Çıkarımı + Deterministik Alan Destekleri ─
$fbVal = cw_bridge_validate_and_match_ai($pdo, [
    'fields' => [
        'party_no' => '61-272',
        'buyer_name' => 'TUNCAY MOSKOVA',
        'sender_company_name' => 'TUNCAY MOSKOVA', // alıcı yanlışlıkla göndericiye yazıldıysa temizlenmeli
        'transport_type' => 'DENİZYOLU',
        'line_type' => null,
        'crate_type' => 'TAHTA',
        'crate_count' => null,
        'country_name' => null,
    ],
    'uncertain_fields' => ['line_type', 'crate_count', 'hks_ulke_id'],
    'conflicts' => [],
    'missing_required' => [],
], $schema, "DENİZYOLU(YEŞİLHAT)\nTAHTA KASA: 4.680\nALICI: TUNCAY MOSKOVA");
ok('DENİZYOLU(YEŞİLHAT) satırından line_type YEŞİL HAT çözülür', $fbVal['form_fields']['line_type'] === 'YEŞİL HAT');
ok('TAHTA KASA: 4.680 satırından crate_count 4680 çözülür', (int)$fbVal['form_fields']['crate_count'] === 4680);
ok('MOSKOVA ifadesinden HKS ülkesi RUSYA (643) eşleştirilir', $fbVal['form_fields']['hks_ulke_id'] === '643');
ok('alıcı firma yanlışlıkla sender_company_name olduysa temizlenir', $fbVal['form_fields']['sender_company_name'] === '');

// RUSYA FEDERASYONU + BEYAZ RUSYA aynı katalogdayken çakışma regresyon testi
$hksDisambig = [
    ['id' => '112', 'ad' => 'BEYAZ RUSYA'],
    ['id' => '643', 'ad' => 'RUSYA FEDERASYONU'],
    ['id' => '368', 'ad' => 'IRAK'],
];
ok('BEYAZ RUSYA varken MOSKOVA → RUSYA FEDERASYONU (643) seçilir',
    cw_bridge_infer_country_from_text('ALICI: SÜLEYMAN MOSKOVA', $hksDisambig)['id'] === '643');
ok('BEYAZ RUSYA varken RUSYA → RUSYA FEDERASYONU (643) seçilir',
    cw_bridge_match_hks_country('RUSYA', $hksDisambig)['id'] === '643');

// ── 9. KALEMLİ BEYAN (v644): çoklu ürün bloğu → ürün kalemleri ─────────────
// Örnek mesaj + AI yardımcıları (kalem_ai, kalem_payload, $ornekMesaj, $ornekKalemler, $topAlan) ortak önyüklemede.

// 9a. Şema v2 + AI şemaları + talimat
$schemaV2 = cw_bridge_beyan_schema($pdo, true);
ok('şema sürümü beyan-schema-v2', $schemaV2['version'] === 'beyan-schema-v2' && CW_BRIDGE_SCHEMA_VERSION === 'beyan-schema-v2');
ok('şema item_fields + max_items tanımlı', count($schemaV2['item_fields']) === 8 && $schemaV2['max_items'] === 20
    && in_array('hks_urun_id', array_column($schemaV2['item_fields'], 'name'), true));
ok('kalem tablosu kurulu değilken items_enabled=false', $schemaV2['items_enabled'] === false);
$oa = AIParserService::beyanBridgeSemaOpenAi();
$gm = AIParserService::beyanBridgeSemaGemini();
$oaItems = $oa['properties']['fields']['properties']['items'] ?? [];
ok('OpenAI/Groq şeması fields.items kalem dizisi (strict uyumlu)',
    ($oaItems['type'] ?? '') === 'array' && ($oaItems['items']['additionalProperties'] ?? true) === false
    && in_array('items', $oa['properties']['fields']['required'], true)
    && isset($oaItems['items']['properties']['net_kg'], $oaItems['items']['properties']['product_variety']));
$gmItems = $gm['properties']['fields']['properties']['items'] ?? [];
ok('Gemini şeması fields.items ARRAY/OBJECT kalem dizisi',
    ($gmItems['type'] ?? '') === 'ARRAY' && ($gmItems['items']['type'] ?? '') === 'OBJECT'
    && in_array('items', $gm['properties']['fields']['required'], true) && isset($gmItems['items']['properties']['gross_kg']));
$p2 = AIParserService::beyanBridgeSistemTalimati(['schema_version' => 'beyan-schema-v2', 'fields' => $schemaV2['fields']]);
ok('talimat madde 7 + kalem kuralı (fields.items) içerir',
    str_contains($p2, 'fields.items') && str_contains($p2, 'ÇOKLU ÜRÜN KALEMLERİ') && str_contains($p2, 'AYRI bir kalem')
    && !str_contains($p2, 'toplamlarını yaz; kırılımı'));
ok('talimat örnek blok başlığını ve toplam kuralını anlatır', str_contains($p2, '<N> PALET <ÜRÜN>') && str_contains($p2, 'TOPLAMINI'));

// 9b. sanitizeBeyanBridge items sıkı doğrulama
$san = AIParserService::sanitizeBeyanBridge(kalem_payload(['pallet_count' => 99, 'crate_count' => 5], $ornekKalemler));
ok('sanitize: 3 kalem korunur, Türkçe sayı çözülür (3.716 → 3716)',
    count($san['items']) === 3 && $san['items'][0]['gross_kg'] === 3716.0 && $san['items'][2]['product_name'] === 'KAPYA BİBER');
ok('sanitize: toplamlar kalemlerden yeniden hesaplanır (AI 99/5 yok sayılır)',
    $san['fields']['pallet_count'] === 26 && $san['fields']['crate_count'] === 2800
    && $san['fields']['gross_kg'] === 17212.0 && $san['fields']['net_kg'] === 15018.0);
ok('sanitize: AI toplamı kalemlerle uyuşmuyorsa conflicts\'e yazılır', count(array_filter($san['conflicts'], fn($c) => str_contains($c, 'uyuşmuyor'))) >= 2);
$bigItems = array_fill(0, 30, ['product_name' => 'X', 'net_kg' => 5]);
ok('sanitize: en çok 20 kalem', count(AIParserService::sanitizeBeyanBridge(kalem_payload([], $bigItems))['items']) === 20);
$dirty = AIParserService::sanitizeBeyanBridge(kalem_payload([], [
    'metin', ['product_name' => str_repeat('A', 300), 'net_kg' => '-5', 'gross_kg' => 'abc', 'pallet_count' => '3'], [], ['product_name' => null, 'net_kg' => null],
    ['product_name' => 'B', 'hks_urun_id' => '999'],
]));
ok('sanitize: boş/dizi olmayan kalem atılır, metin ≤120, geçersiz sayı null, hks_urun_id şemada yok',
    count($dirty['items']) === 2 && mb_strlen((string)$dirty['items'][0]['product_name']) === 120
    && $dirty['items'][0]['net_kg'] === null && $dirty['items'][0]['gross_kg'] === null && $dirty['items'][0]['pallet_count'] === 3
    && !array_key_exists('hks_urun_id', $dirty['items'][1]));
$tek = AIParserService::sanitizeBeyanBridge(kalem_payload([], [['product_name' => 'NAR', 'net_kg' => '1.000']]));
ok('sanitize: tek kalem = kalemli değil (items boş, üst alan doldurulur)', $tek['items'] === [] && $tek['fields']['product_name'] === 'NAR' && $tek['fields']['net_kg'] === 1000.0);
$eskiCikti = AIParserService::sanitizeBeyanBridge(['is_beyan' => true, 'fields' => ['product_name' => 'DOMATES', 'net_kg' => 1000]]);
ok('sanitize: items\'sız eski AI çıktısı çalışır (items=[])', $eskiCikti['items'] === [] && $eskiCikti['fields']['net_kg'] === 1000.0);
ok('sanitize: is_beyan=false ise items boş', AIParserService::sanitizeBeyanBridge(kalem_payload([], $ornekKalemler, ['is_beyan' => false]))['items'] === []);
$jsonObj = AIParserService::sanitizeBeyanBridge(['is_beyan' => true, 'fields' => ['product_name' => 'X'], 'items' => $ornekKalemler]);
ok('sanitize: json_object kipinde üst düzey items de kabul edilir', count($jsonObj['items']) === 3);
$ncGross = AIParserService::sanitizeBeyanBridge(kalem_payload([], [
    ['product_name' => 'A', 'gross_kg' => 100, 'net_kg' => 200], ['product_name' => 'B', 'gross_kg' => 100, 'net_kg' => 50]]));
ok('sanitize: kalemde net > brüt çelişkisi gizlenmez', count(array_filter($ncGross['conflicts'], fn($c) => str_contains($c, '1. ürün'))) === 1);

// 9c. cw_bridge_validate_and_match_ai: AI tek kalem/ürün döndürse bile örnek mesajdan 3 kalem
$aiTekOut = AIParserService::sanitizeBeyanBridge(kalem_payload($topAlan, []));
$v1 = cw_bridge_validate_and_match_ai($pdo, $aiTekOut, $schemaV2, $ornekMesaj);
ok('AI kalem vermedi → mesaj metninden 3 kalem', count($v1['items']) === 3);
ok('metin kalemleri: ürün/çeşit/palet/kasa/cins/brüt/net doğru',
    $v1['items'][0]['product_name'] === 'NAR' && $v1['items'][0]['product_variety'] === 'HİCAZ' && $v1['items'][0]['pallet_count'] === 4
    && $v1['items'][0]['crate_count'] === 576 && $v1['items'][0]['crate_type'] === 'TAHTA'
    && (float)$v1['items'][0]['gross_kg'] === 3716.0 && (float)$v1['items'][0]['net_kg'] === 3328.0
    && $v1['items'][1]['crate_type'] === 'PLASTİK' && (float)$v1['items'][1]['net_kg'] === 1730.0
    && $v1['items'][2]['product_name'] === 'KAPYA BİBER' && $v1['items'][2]['pallet_count'] === 20 && $v1['items'][2]['crate_count'] === 1936);
$f1 = $v1['form_fields'];
ok('ana satır = TOPLAM: palet 26 / kasa 2800 / brüt 17212 / net 15018',
    (int)$f1['pallet_count'] === 26 && (int)$f1['crate_count'] === 2800 && (float)$f1['gross_kg'] === 17212.0 && (float)$f1['net_kg'] === 15018.0);
ok('ana satır ürün/çeşit/kasa cinsi ayrık adlarla " + "', $f1['product_name'] === 'NAR + KAPYA BİBER' && $f1['product_variety'] === 'HİCAZ' && $f1['crate_type'] === 'TAHTA + PLASTİK');
ok('kalemli beyanda ana satır HKS ürünü boş', $f1['hks_urun_id'] === '' && $f1['hks_urun_ad'] === '');
ok('her kalem HKS ürünle eşleşir (NAR → 103, KAPYA BİBER → 101)',
    $v1['items'][0]['hks_urun_id'] === '103' && $v1['items'][1]['hks_urun_id'] === '103' && $v1['items'][2]['hks_urun_id'] === '101'
    && $v1['items'][0]['hks_matched'] === true && $v1['items'][2]['hks_matched'] === true);
ok('AI kalem vermeyince conflicts\'e "metninden alındı" notu düşer', count(array_filter($v1['conflicts'], fn($c) => str_contains($c, 'mesaj metninden alındı'))) === 1);
ok('kalemli beyanda toplam alanları uncertain\'dan çıkar, ön doğrulama hatası yok', $v1['validation_errors'] === []);

// AI 3 kalemi doğru döndürürse: çelişki yok, aynı sonuç
$aiUcOut = AIParserService::sanitizeBeyanBridge(kalem_payload(['product_name' => 'NAR + KAPYA BİBER'], $ornekKalemler));
$v2 = cw_bridge_validate_and_match_ai($pdo, $aiUcOut, $schemaV2, $ornekMesaj);
ok('AI 3 kalem: çelişki notu yok, toplamlar aynı',
    count($v2['items']) === 3 && $v2['conflicts'] === [] && (int)$v2['form_fields']['pallet_count'] === 26 && (float)$v2['form_fields']['net_kg'] === 15018.0);
// AI 3 kalem ama bir değer metinle uyuşmuyor → AI kalemi kullanılır, uyuşmazlık bildirilir
$bozukKalemler = $ornekKalemler;
$bozukKalemler[1]['net_kg'] = '1.700';
$v3 = cw_bridge_validate_and_match_ai($pdo, AIParserService::sanitizeBeyanBridge(kalem_payload([], $bozukKalemler)), $schemaV2, $ornekMesaj);
ok('AI değeri metinle çelişirse conflicts\'e yazılır', count(array_filter($v3['conflicts'], fn($c) => str_contains($c, '2. ürün'))) === 1);
// Kalemli beyanda "Deterministik destek 2" (KASA satırı toplama) devre dışı: toplam kalemlerden gelir
$v4 = cw_bridge_validate_and_match_ai($pdo, AIParserService::sanitizeBeyanBridge(kalem_payload([], [
    ['product_name' => 'NAR', 'crate_count' => 100, 'net_kg' => 10], ['product_name' => 'DOMATES', 'crate_count' => 200, 'net_kg' => 20],
])), $schemaV2, "TAHTA KASA: 4.680\nPLASTİK: 2.704 KASA");
ok('kalemli beyanda kasa satırı toplama devre dışı (300, 7384 değil)', (int)$v4['form_fields']['crate_count'] === 300);
// Tek ürünlü mesaj: items yok, eski davranış (kasa toplama desteği sürer)
$vTek = cw_bridge_validate_and_match_ai($pdo, AIParserService::sanitizeBeyanBridge(kalem_payload(['product_name' => 'DOMATES'], [])), $schemaV2, "TAHTA KASA: 4.680\n5 PALET DOMATES");
ok('tek ürünlü mesajda items=[] ve kasa desteği çalışır', $vTek['items'] === [] && (int)$vTek['form_fields']['crate_count'] === 4680 && $vTek['form_fields']['hks_urun_id'] === '102');
// Eski AI çıktısı (items anahtarı hiç yok) çalışır
$vEski = cw_bridge_validate_and_match_ai($pdo, ['fields' => ['product_name' => 'DOMATES', 'net_kg' => 1000], 'uncertain_fields' => [], 'conflicts' => []], $schemaV2, 'tek urun');
ok('items anahtarı olmayan eski AI çıktısı çalışır', $vEski['items'] === [] && $vEski['form_fields']['hks_urun_id'] === '102');

// 9d. cw_bridge_process_message: AI tek ürün döndürse bile 3 kalem + kalem listesi saklanır
$procK = cw_bridge_process_message($pdo, [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_001',
    'sender_name' => 'Kullanıcı A', 'message_timestamp' => '11:00, 09.12.2026', 'raw_text' => $ornekMesaj,
], ['id' => 1], 1, kalem_ai(kalem_payload($topAlan, [])));
ok('process: örnek mesaj 3 kalem + toplam 26/2800/17212/15018',
    $procK['ok'] === true && count($procK['ai_result']['items']) === 3
    && (int)$procK['ai_result']['form_fields']['pallet_count'] === 26 && (int)$procK['ai_result']['form_fields']['crate_count'] === 2800
    && (float)$procK['ai_result']['form_fields']['gross_kg'] === 17212.0 && (float)$procK['ai_result']['form_fields']['net_kg'] === 15018.0);
ok('process: beyan tablosuna hâlâ yazmaz', (int)$pdo->query('SELECT COUNT(*) FROM customs_declarations WHERE party_no = \'61-285\'')->fetchColumn() === 0);
ok('process: ai_result_json içinde items saklanır', count(json_decode((string)$pdo->query('SELECT ai_result_json FROM cw_bridge_messages WHERE id = ' . (int)$procK['bridge_message_id'])->fetchColumn(), true)['items']) === 3);
$procK3 = cw_bridge_process_message($pdo, [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_002',
    'sender_name' => 'Kullanıcı A', 'message_timestamp' => '11:05, 09.12.2026', 'raw_text' => $ornekMesaj . "\n(AI 3 kalem)",
], ['id' => 1], 1, kalem_ai(kalem_payload(['product_name' => 'NAR + KAPYA BİBER'], $ornekKalemler)));
ok('process: AI 3 kalem döndürünce de 3 kalem', $procK3['ok'] === true && count($procK3['ai_result']['items']) === 3);
$procTek = cw_bridge_process_message($pdo, [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_003',
    'sender_name' => 'Kullanıcı A', 'message_timestamp' => '11:10, 09.12.2026', 'raw_text' => "Yeni beyan\n12 PALET DOMATES\nBRÜT: 6.400\nNET: 5.800",
], ['id' => 1], 1, kalem_ai(kalem_payload(['product_name' => 'DOMATES', 'pallet_count' => 12, 'gross_kg' => '6.400', 'net_kg' => '5.800'], [])));
ok('process: tek ürünlü mesajda items boş, eski form alanları', $procTek['ok'] === true && $procTek['ai_result']['items'] === []
    && $procTek['ai_result']['form_fields']['hks_urun_id'] === '102' && (int)$procTek['ai_result']['form_fields']['pallet_count'] === 12);

// 9e. Taslak oluşturma — kalem tablosu KURULU DEĞİLKEN ≥2 kalem net hata verir (sessizce toplamlara çökmez)
$kalemForm = $procK['ai_result']['form_fields'];
$kalemItems = array_map(static function (array $k): array {
    return array_intersect_key($k, array_flip(['product_name', 'product_variety', 'hks_urun_id', 'pallet_count', 'crate_count', 'crate_type', 'gross_kg', 'net_kg']));
}, $procK['ai_result']['items']);
$sayDecl = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM customs_declarations')->fetchColumn();
$onceDecl = $sayDecl();
$noTable = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $kalemItems);
ok('kalem tablosu yokken ≥2 kalem net hata (409) — taslak yazılmaz',
    $noTable['ok'] === false && $noTable['http_status'] === 409 && str_contains(implode(' ', $noTable['errors']), 'Beyan Kalemleri')
    && $sayDecl() === $onceDecl
    && $pdo->query('SELECT declaration_id FROM cw_bridge_messages WHERE id = ' . (int)$procK['bridge_message_id'])->fetchColumn() === null);

// Kurulum YALNIZ bu bellek içi test DB'sinde (gerçek DB'de migrate.php kartı + açık GO gerekir)
$mig = beyan_kalem_migrate($pdo);
ok('test DB: kalem tablosu kuruldu, şema items_enabled=true', in_array('olusturuldu', array_column($mig, 'durum'), true) && cw_bridge_beyan_schema($pdo, true)['items_enabled'] === true);

// Kapılar: yetki, onay, geçersiz kalem
$GLOBALS['_test_perms']['create'] = false;
$k403 = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $kalemItems);
$GLOBALS['_test_perms']['create'] = true;
ok('items ile de beyan.create yetkisi şart (403)', $k403['ok'] === false && $k403['http_status'] === 403 && $sayDecl() === $onceDecl);
$kNoConf = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], false, $kalemItems);
ok('items ile de kullanıcı onayı şart (422)', $kNoConf['ok'] === false && $kNoConf['http_status'] === 422 && $sayDecl() === $onceDecl);
$kCloseNoPerm = cw_bridge_create_beyan_draft($pdo, array_merge($kalemForm, ['status' => 'yuklendi']), ['id' => 1], $procK['bridge_message_id'], true, $kalemItems);
ok('items ile de yetkisiz kapalı durum reddedilir', $kCloseNoPerm['ok'] === false && $sayDecl() === $onceDecl);
$badNet = $kalemItems; $badNet[1]['net_kg'] = 9999;
$kBadNet = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $badNet);
ok('kalemde net > brüt reddedilir (422), taslak yazılmaz', $kBadNet['ok'] === false && $kBadNet['http_status'] === 422 && $sayDecl() === $onceDecl
    && str_contains(implode(' ', $kBadNet['errors']), '2. ürün'));
$badHks = $kalemItems; $badHks[0]['hks_urun_id'] = '999999'; $badHks[0]['product_name'] = 'BİLİNMEYEN ÜRÜN XYZ';
$kBadHks = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $badHks);
ok('katalog dışı kalem HKS ürün kimliği reddedilir', $kBadHks['ok'] === false && $sayDecl() === $onceDecl && str_contains(implode(' ', $kBadHks['errors']), '1. ürün'));
$tooMany = array_fill(0, 21, ['product_name' => 'NAR', 'net_kg' => 1, 'gross_kg' => 2]);
$kMany = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $tooMany);
ok('21 kalem reddedilir', $kMany['ok'] === false && $sayDecl() === $onceDecl);

// Atomiklik: kalem yazımı patlarsa beyan satırı da geri alınır, köprü mesajı bağlanmaz
$pdo->exec("CREATE TRIGGER kalem_patlat BEFORE INSERT ON customs_declaration_items BEGIN SELECT RAISE(ABORT, 'test'); END");
$kAtom = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $kalemItems);
$pdo->exec('DROP TRIGGER kalem_patlat');
ok('kalem yazımı patlarsa beyan satırı da geri alınır (aynı transaction)',
    $kAtom['ok'] === false && $sayDecl() === $onceDecl
    && $pdo->query('SELECT declaration_id FROM cw_bridge_messages WHERE id = ' . (int)$procK['bridge_message_id'])->fetchColumn() === null);

// Başarılı 3 kalemli taslak
$auditOnce = count($GLOBALS['_test_audit_events']);
$kSaved = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $kalemItems);
ok('3 kalemli taslak oluşturulur', $kSaved['ok'] === true && $kSaved['declaration_id'] > 0 && $kSaved['kalem_sayisi'] === 3 && $kSaved['status'] === 'taslak');
$kRow = $pdo->query('SELECT * FROM customs_declarations WHERE id = ' . (int)$kSaved['declaration_id'])->fetch();
ok('ana satır toplamı 26 / 2800 / 17212 / 15018',
    (int)$kRow['pallet_count'] === 26 && (int)$kRow['crate_count'] === 2800 && (float)$kRow['gross_kg'] === 17212.0 && (float)$kRow['net_kg'] === 15018.0);
ok('ana satır ürün/çeşit/kasa cinsi özeti, HKS ürün NULL, raw_text korunur',
    $kRow['product_name'] === 'NAR + KAPYA BİBER' && $kRow['product_variety'] === 'HİCAZ' && $kRow['crate_type'] === 'TAHTA + PLASTİK'
    && $kRow['hks_urun_id'] === null && $kRow['hks_urun_ad'] === null && $kRow['raw_text'] === $ornekMesaj && $kRow['party_no'] === '61-285'
    && $kRow['status'] === 'taslak' && $kRow['hks_firma_id'] === 'F1');
$kItems = $pdo->query('SELECT * FROM customs_declaration_items WHERE declaration_id = ' . (int)$kSaved['declaration_id'] . ' ORDER BY sira')->fetchAll();
ok('kalem tablosu 3 satır (sira 1..3)', count($kItems) === 3 && array_column($kItems, 'sira') == [1, 2, 3]);
ok('kalem değerleri doğru (BÜYÜK HARF, HKS ürün kalem başına)',
    $kItems[0]['product_name'] === 'NAR' && $kItems[0]['product_variety'] === 'HİCAZ' && (int)$kItems[0]['pallet_count'] === 4
    && (int)$kItems[0]['crate_count'] === 576 && $kItems[0]['crate_type'] === 'TAHTA' && (float)$kItems[0]['gross_kg'] === 3716.0 && (float)$kItems[0]['net_kg'] === 3328.0
    && $kItems[0]['hks_urun_id'] === '103'
    && $kItems[2]['product_name'] === 'KAPYA BİBER' && (int)$kItems[2]['pallet_count'] === 20 && (float)$kItems[2]['net_kg'] === 9960.0 && $kItems[2]['hks_urun_id'] === '101');
$kMsg = $pdo->query('SELECT status, declaration_id FROM cw_bridge_messages WHERE id = ' . (int)$procK['bridge_message_id'])->fetch();
ok('köprü mesajı oluşan beyana bağlanır', $kMsg['status'] === 'draft_created' && (int)$kMsg['declaration_id'] === (int)$kSaved['declaration_id']);
$kAudit = array_slice($GLOBALS['_test_audit_events'], $auditOnce);
ok('audit: kaynak chrome_whatsapp_bridge + kalem_sayisi', count($kAudit) === 1 && $kAudit[0]['new']['source'] === 'chrome_whatsapp_bridge' && $kAudit[0]['new']['kalem_sayisi'] === 3);
$kDup = cw_bridge_create_beyan_draft($pdo, $kalemForm, ['id' => 1], $procK['bridge_message_id'], true, $kalemItems);
ok('mükerrer: aynı mesajdan ikinci kalemli taslak 409', $kDup['ok'] === false && $kDup['http_status'] === 409 && $sayDecl() === $onceDecl + 1);
ok('mükerrer: aynı mesaj tekrar taranınca duplicate', cw_bridge_process_message($pdo, [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_001', 'sender_name' => 'Kullanıcı A',
    'message_timestamp' => '11:00, 09.12.2026', 'raw_text' => $ornekMesaj,
], ['id' => 1], 1, kalem_ai(kalem_payload($topAlan, [])))['duplicate'] === true);

// v645: v644 öncesi önbelleğe alınmış (items alanı olmayan, beyana dönüşmemiş) sonuç yeniden ayrıştırılır
$eskiMsg = [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_eski', 'sender_name' => 'Kullanıcı A',
    'message_timestamp' => '12:00, 09.12.2026', 'raw_text' => $ornekMesaj . "\nNot: eski önbellek denemesi",
];
$eskiIlk = cw_bridge_process_message($pdo, $eskiMsg, ['id' => 1], 1, kalem_ai(kalem_payload($topAlan, [])));
$pdo->prepare('UPDATE cw_bridge_messages SET ai_result_json = ? WHERE id = ?')->execute([
    json_encode(['form_fields' => ['product_name' => '', 'net_kg' => 15018], 'hks_matches' => []]), (int)$eskiIlk['bridge_message_id'],
]);
$eskiYeni = cw_bridge_process_message($pdo, $eskiMsg, ['id' => 1], 1, kalem_ai(kalem_payload($topAlan, [])));
ok('eski (items alanı olmayan) önbellek sonucu sunulmaz: yeniden ayrıştırılır, 3 kalem + ürün adı dolu',
    $eskiYeni['ok'] === true && $eskiYeni['duplicate'] === false && count($eskiYeni['ai_result']['items']) === 3
    && $eskiYeni['ai_result']['form_fields']['product_name'] === 'NAR + KAPYA BİBER');
ok('yeni sonuçta items alanı var → ikinci tarama yine mükerrer (sonsuz yeniden ayrıştırma yok)',
    cw_bridge_process_message($pdo, $eskiMsg, ['id' => 1], 1, kalem_ai(kalem_payload($topAlan, [])))['duplicate'] === true);

// Eski eklenti sürümü: items YOK → birebir eski akış (kalem tablosu kurulu olsa bile satır yazılmaz)
$legacyFields = $procTek['ai_result']['form_fields'];
$legacy = cw_bridge_create_beyan_draft($pdo, $legacyFields, ['id' => 1], $procTek['bridge_message_id'], true);
$lRow = $pdo->query('SELECT * FROM customs_declarations WHERE id = ' . (int)$legacy['declaration_id'])->fetch();
ok('items göndermeyen eski eklenti: tek ürünlü taslak eskisi gibi, kalem satırı yok',
    $legacy['ok'] === true && $lRow['product_name'] === 'DOMATES' && (int)$lRow['pallet_count'] === 12 && $lRow['hks_urun_id'] === '102'
    && (int)$pdo->query('SELECT COUNT(*) FROM customs_declaration_items WHERE declaration_id = ' . (int)$legacy['declaration_id'])->fetchColumn() === 0);

// Tek kalemli items: ana satırın kendi alanları o kalemle dolar, kalem tablosuna yazılmaz
$procTek2 = cw_bridge_process_message($pdo, [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_004',
    'sender_name' => 'Kullanıcı A', 'message_timestamp' => '11:20, 09.12.2026', 'raw_text' => "Yeni beyan\n7 PALET NAR\nBRÜT: 2.000\nNET: 1.800",
], ['id' => 1], 1, kalem_ai(kalem_payload(['product_name' => 'NAR', 'pallet_count' => 7, 'gross_kg' => 2000, 'net_kg' => 1800], [])));
$tekItem = cw_bridge_create_beyan_draft($pdo, $procTek2['ai_result']['form_fields'], ['id' => 1], $procTek2['bridge_message_id'], true,
    [['product_name' => 'nar', 'pallet_count' => '9', 'gross_kg' => '2.500', 'net_kg' => '2.200']]);
$tRow = $pdo->query('SELECT * FROM customs_declarations WHERE id = ' . (int)$tekItem['declaration_id'])->fetch();
ok('tek kalem: ana satır kalemle dolar (9 palet, 2500/2200), tabloya yazılmaz',
    $tekItem['ok'] === true && $tekItem['kalem_sayisi'] === 1 && (int)$tRow['pallet_count'] === 9 && (float)$tRow['gross_kg'] === 2500.0
    && $tRow['product_name'] === 'NAR' && $tRow['hks_urun_id'] === '103'
    && (int)$pdo->query('SELECT COUNT(*) FROM customs_declaration_items WHERE declaration_id = ' . (int)$tekItem['declaration_id'])->fetchColumn() === 0);

// Eklenti istemci üst alanları yanlış gönderse bile (salt-okunur toplam) sunucu kalemlerden hesaplar
$procK4 = cw_bridge_process_message($pdo, [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_005',
    'sender_name' => 'Kullanıcı A', 'message_timestamp' => '11:30, 09.12.2026', 'raw_text' => $ornekMesaj . "\n(ikinci)",
], ['id' => 1], 1, kalem_ai(kalem_payload($topAlan, [])));
$yanlisTop = array_merge($procK4['ai_result']['form_fields'], ['pallet_count' => '1', 'net_kg' => '5', 'gross_kg' => '9', 'product_name' => 'XYZ', 'hks_urun_id' => '102']);
$kTop = cw_bridge_create_beyan_draft($pdo, $yanlisTop, ['id' => 1], $procK4['bridge_message_id'], true, $kalemItems);
$kTopRow = $pdo->query('SELECT * FROM customs_declarations WHERE id = ' . (int)$kTop['declaration_id'])->fetch();
ok('istemci üst alanları ne gönderirse göndersin ana satır kalem toplamıdır (HKS ürün NULL)',
    $kTop['ok'] === true && (int)$kTopRow['pallet_count'] === 26 && (float)$kTopRow['net_kg'] === 15018.0 && (float)$kTopRow['gross_kg'] === 17212.0
    && $kTopRow['product_name'] === 'NAR + KAPYA BİBER' && $kTopRow['hks_urun_id'] === null);

// Popup'ın gönderdiği biçim: TÜM değerler string (Türkçe binlik, küçük harf, boş kalem) — sunucu çözer/büyütür/atar
$procK5 = cw_bridge_process_message($pdo, [
    'chat_name' => 'Kalem Grup', 'chat_type' => 'group', 'source_message_id' => 'k_006',
    'sender_name' => 'Kullanıcı A', 'message_timestamp' => '11:40, 09.12.2026', 'raw_text' => $ornekMesaj . "\n(popup biçimi)",
], ['id' => 1], 1, kalem_ai(kalem_payload($topAlan, [])));
$popupItems = [
    ['product_name' => 'nar', 'product_variety' => 'hicaz', 'hks_urun_id' => '103', 'pallet_count' => '4', 'crate_count' => '576', 'crate_type' => 'tahta', 'gross_kg' => '3.716', 'net_kg' => '3328'],
    ['product_name' => 'limon', 'product_variety' => '', 'hks_urun_id' => '', 'pallet_count' => '3', 'crate_count' => '', 'crate_type' => '', 'gross_kg' => '1.000,5', 'net_kg' => '900'],
    ['product_name' => '', 'product_variety' => '', 'hks_urun_id' => '', 'pallet_count' => '', 'crate_count' => '', 'crate_type' => '', 'gross_kg' => '', 'net_kg' => ''],
];
$popupFields = array_merge($procK5['ai_result']['form_fields'], ['pallet_count' => '7', 'crate_count' => '576', 'gross_kg' => '4716', 'net_kg' => '4228', 'product_name' => 'NAR + LİMON']);
$kPopup = cw_bridge_create_beyan_draft($pdo, $popupFields, ['id' => 1], $procK5['bridge_message_id'], true, $popupItems);
$pRow = $pdo->query('SELECT * FROM customs_declarations WHERE id = ' . (int)$kPopup['declaration_id'])->fetch();
$pItems = $pdo->query('SELECT * FROM customs_declaration_items WHERE declaration_id = ' . (int)$kPopup['declaration_id'] . ' ORDER BY sira')->fetchAll();
ok('popup biçimi (string, boş kalem): boş atılır, 2 kalem, büyük harf, toplam kalemlerden',
    $kPopup['ok'] === true && count($pItems) === 2 && $pItems[1]['product_name'] === 'LİMON' && $pItems[0]['crate_type'] === 'TAHTA'
    && (float)$pItems[1]['gross_kg'] === 1000.5 && $pItems[1]['hks_urun_id'] === null
    && (int)$pRow['pallet_count'] === 7 && (int)$pRow['crate_count'] === 576 && (float)$pRow['gross_kg'] === 4716.5 && (float)$pRow['net_kg'] === 4228.0
    && $pRow['product_name'] === 'NAR + LİMON');

// 9f. Eklenti kaynakları: manifest sürümü, README, popup/SW kalem desteği
$extRoot = $root . '/chrome-extension/asya-whatsapp-bridge';
$man = json_decode((string)file_get_contents($extRoot . '/manifest.json'), true);
ok('manifest sürümü artırıldı (>1.2.0)', version_compare((string)$man['version'], '1.2.0', '>'));
ok('README çoklu ürünü anlatır', str_contains((string)file_get_contents($extRoot . '/README.md'), 'Ürün ekle') && str_contains((string)file_get_contents($extRoot . '/README.md'), 'Çoklu Ürün'));
$popupSrc = (string)file_get_contents($extRoot . '/popup.js');
ok('popup: CREATE_DRAFT items gönderir, ＋ Ürün ekle + Kaldır + canlı toplam',
    str_contains($popupSrc, 'payload.items') && str_contains($popupSrc, '＋ Ürün ekle') && str_contains($popupSrc, 'removeItem') && str_contains($popupSrc, 'itemsTotals'));
ok('popup: kalem tablosu kurulu değilken (items_enabled!==true) çok ürünlü arayüz kapalı', str_contains($popupSrc, 'items_enabled === true'));
ok('service-worker: CREATE_DRAFT items\'ı iletir', str_contains((string)file_get_contents($extRoot . '/service-worker.js'), 'items: msg.items'));
$apiSrc = (string)file_get_contents($root . '/api_chrome_whatsapp.php');
ok('api: create_draft items\'ı geçirir; token/yetki/gövde sınırı kapıları yerinde',
    str_contains($apiSrc, "\$body['items']") && str_contains($apiSrc, '$canCreate') && str_contains($apiSrc, 'CW_BRIDGE_MAX_BODY_BYTES') && str_contains($apiSrc, 'cw_bridge_authenticate_token'));

echo "chrome_whatsapp_bridge_smoke.php: {$tests} test, {$fails} başarısız\n";
exit($fails === 0 ? 0 : 1);
