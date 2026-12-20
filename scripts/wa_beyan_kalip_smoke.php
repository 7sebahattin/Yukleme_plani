<?php
// =========================================================
// scripts/wa_beyan_kalip_smoke.php — v686 WhatsApp beyan: kural tabanlı kalıp + yapay zekâ birleştirme +
// Groq ↔ Gemini yedeğe geçiş + yedek anahtar ayarı + resim okuma isteği (Gemini).
// Bellek içi SQLite + sahte AI taşıyıcıları (ağ YOK, canlı DB YOK). Örneklerde kişisel isim yok.
// Kullanım: php scripts/wa_beyan_kalip_smoke.php
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!defined('HKS_CRED_KEY')) define('HKS_CRED_KEY', 'test-ana-anahtar-0123456789abcdef');
ob_start();
require_once __DIR__ . '/_chrome_whatsapp_bridge_boot.php';
require_once dirname(__DIR__) . '/config/whatsapp_core.php';
ob_end_clean();
/** @var PDO $pdo */

$gecen = 0; $kalan = 0;
function ok(string $ad, bool $kosul, $ek = null): void
{
    global $gecen, $kalan;
    if ($kosul) { $gecen++; echo "PASS $ad\n"; return; }
    $kalan++;
    echo "FAIL $ad" . ($ek !== null ? ' :: ' . (is_string($ek) ? $ek : json_encode($ek, JSON_UNESCAPED_UNICODE)) : '') . "\n";
}
cw_bridge_ensure_schema($pdo);
$schema = cw_bridge_beyan_schema($pdo, true);

// Gerçek mesaj #30'un anonim hâli (ilgili kişi adı yerine birim adı)
$m30 = "09/07 parti\n26 PALET KABAK\nBÜRÜT 21.700\nNET 19.500\nTAHTA 2.870 KASA\nALICI LTD PROGRESI\nİLGİLİ SATIŞ BİRİMİ\nÇıkış POMONA";

echo "=== 1. Kalıp (etiket / blok / desen) ===\n";
$k = beyan_kalip_coz($m30, $schema['fields']);
$f = $k['fields'];
ok('#30: tek ürün bloğu → ürün, kasa cinsi, palet, kasa, brüt, net', ($f['product_name'] ?? '') === 'KABAK' && ($f['crate_type'] ?? '') === 'TAHTA'
    && ($f['pallet_count'] ?? 0) === 26 && ($f['crate_count'] ?? 0) === 2870 && (int)($f['gross_kg'] ?? 0) === 21700 && (int)($f['net_kg'] ?? 0) === 19500, $f);
ok('#30: etiketsiz "09/07 parti" + ALICI / İLGİLİ / ÇIKIŞ etiketleri', ($f['party_no'] ?? '') === '09/07' && ($f['buyer_name'] ?? '') === 'LTD PROGRESI'
    && ($f['contact_person'] ?? '') === 'SATIŞ BİRİMİ' && ($f['exit_depot'] ?? '') === 'POMONA', $f);
ok('#30: kaynak bilgisi (blok / etiket) + blok sayısı 1', ($k['kaynak']['product_name'] ?? '') === 'blok' && ($k['kaynak']['buyer_name'] ?? '') === 'etiket' && $k['blok_sayisi'] === 1, $k['kaynak']);

$k = beyan_kalip_coz("PARTİ: 61-300\nÇEKİCİ: 55 ASY 69 DORSE: 55ASD12\nŞOFÖR: örnek şoför\nTEL: 0532 111 22 33", $schema['fields']);
$f = $k['fields'];
ok('aynı satırda iki etiket (ÇEKİCİ … DORSE:) ayrı alanlara bölünür; plaka boşluksuz', ($f['tractor_plate'] ?? '') === '55ASY69' && ($f['vehicle_plate'] ?? '') === '55ASD12', $f);
ok('şoför adı BÜYÜK HARF, telefon "0 5XX XXX XX XX"', ($f['driver_name'] ?? '') === 'ÖRNEK ŞOFÖR' && ($f['driver_phone'] ?? '') === '0 532 111 22 33' && ($f['party_no'] ?? '') === '61-300', $f);

$k = beyan_kalip_coz("YENİ BEYAN\n55ASY69 55ASD12\nörnek 05321112233");
ok('etiketsiz satırda tam iki plaka = çekici + dorse; tek telefon = şoför telefonu (desen)', ($k['fields']['tractor_plate'] ?? '') === '55ASY69'
    && ($k['fields']['vehicle_plate'] ?? '') === '55ASD12' && ($k['fields']['driver_phone'] ?? '') === '0 532 111 22 33' && ($k['kaynak']['driver_phone'] ?? '') === 'desen', $k);
$k = beyan_kalip_coz($ornekMesaj, $schema['fields']);
ok('çok ürünlü mesaj (3 blok): üst düzey ürün/sayı YAZILMAZ (kalemler yapay zekâdan)', !isset($k['fields']['product_name']) && !isset($k['fields']['gross_kg'])
    && $k['blok_sayisi'] === 3 && ($k['fields']['party_no'] ?? '') === '61-285', $k['fields']);
ok('geçersiz plaka (il kodu 99) plaka sayılmaz', beyan_kalip_plaka_gecerli('55ASY69') && !beyan_kalip_plaka_gecerli('99ABC12') && !beyan_kalip_plaka_gecerli('ABC1234'));
ok('boş metin → boş sonuç', beyan_kalip_coz('')['fields'] === []);
ok('beyan_kalem_metinden: tek blokta kalem yok, çok blokta 3 kalem', beyan_kalem_metinden($m30) === [] && count(beyan_kalem_metinden($ornekMesaj)) === 3);

echo "\n=== 2. Yapay zekâ ↔ kalıp birleştirme ===\n";
$aiBos = kalem_payload(['party_no' => '09/07', 'buyer_name' => 'LTD PROGRESI', 'exit_depot' => 'POMONA', 'country_name' => null, 'transport_type' => null], [],
    ['uncertain_fields' => ['product_name'], 'missing_required' => ['product_name']]);
$v = cw_bridge_validate_and_match_ai($pdo, $aiBos, $schema, $m30);
$ff = $v['form_fields'];
ok('#30: yapay zekâ ürünü boş bıraktı → kalıptan KABAK, sayılar dolar', ($ff['product_name'] ?? '') === 'KABAK' && (int)($ff['pallet_count'] ?? 0) === 26
    && (int)($ff['gross_kg'] ?? 0) === 21700 && (int)($ff['net_kg'] ?? 0) === 19500 && (int)($ff['crate_count'] ?? 0) === 2870 && ($ff['crate_type'] ?? '') === 'TAHTA', $ff);
ok('#30: kalıpla dolan alan "emin değil" ve "eksik" listesinden çıkar', !in_array('product_name', $v['uncertain_fields'], true) && !in_array('product_name', $v['missing_required'], true), $v);
ok('#30: kalıp uygulananlar sonuçta raporlanır', in_array('product_name', $v['kalip']['uygulanan'] ?? [], true) && ($v['kalip']['fields']['product_name'] ?? '') === 'KABAK', $v['kalip'] ?? null);
ok('#30: HKS ürün eşleşmesi kalıpla gelen ürünle de denenir (katalogda yok → boş, hata yok)', array_key_exists('hks_urun_id', $ff));

$aiCatisma = kalem_payload(['party_no' => '09/07', 'buyer_name' => 'LTD PROGRESI CO', 'product_name' => 'KABAK', 'gross_kg' => '21.000', 'pallet_count' => 26], []);
$v = cw_bridge_validate_and_match_ai($pdo, $aiCatisma, $schema, $m30);
ok('sayı çatışması: mesaj metnindeki değer kullanılır + açıklama', (int)($v['form_fields']['gross_kg'] ?? 0) === 21700
    && (bool)array_filter($v['conflicts'], static fn($c) => is_string($c) && str_contains($c, 'mesaj metninde') && str_contains($c, 'metindeki değer kullanıldı')), $v['conflicts']);
ok('metin alanı: yapay zekâ değeri korunur (kalıp ezmez)', ($v['form_fields']['buyer_name'] ?? '') === 'LTD PROGRESI CO', $v['form_fields']['buyer_name'] ?? null);

$aiTekKalem = kalem_payload(['party_no' => '09/07'], [['product_name' => 'KABAK', 'product_variety' => null, 'pallet_count' => 26, 'crate_count' => 2870, 'crate_type' => 'TAHTA', 'gross_kg' => '21.700', 'net_kg' => '19.500']]);
$aiTekKalem['items'] = $aiTekKalem['fields']['items'];   // parseBeyanBridge çıktısında kalemler üst düzeydedir
$v = cw_bridge_validate_and_match_ai($pdo, $aiTekKalem, $schema, "09/07 parti\nKABAK beyanı");
ok('yapay zekâ tek ürünü yalnız kalemde verdi → üst düzeye taşınır, kalem listesi boş', ($v['form_fields']['product_name'] ?? '') === 'KABAK' && (int)($v['form_fields']['pallet_count'] ?? 0) === 26 && $v['items'] === [], $v['items']);
$v = cw_bridge_validate_and_match_ai($pdo, kalem_payload([], $ornekKalemler), $schema, $ornekMesaj);
ok('çok ürünlü mesaj: kalemler korunur, kalıp kalemlere dokunmaz', count($v['items']) === 3, count($v['items']));

echo "\n=== 3. Yedeğe geçiş (Groq ↔ Gemini) ===\n";
$GLOBALS['sayac'] = ['groq' => 0, 'gemini' => 0];
$groq = static fn(int $kod) => new AIParserService('groq', 'gsk_test-key-0123456789', 'openai/gpt-oss-120b', static function () use ($kod): array {
    $GLOBALS['sayac']['groq']++;
    return $kod === 200
        ? ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['content' => json_encode(kalem_payload(['party_no' => '09/07'], []), JSON_UNESCAPED_UNICODE)]]]])]
        : ['status' => $kod, 'body' => '{"error":{"message":"rate limit"}}'];
});
$gemini = static fn(int $kod) => new AIParserService('gemini', 'AIza-test-key-0123456789', 'gemini-3.5-flash-lite', static function () use ($kod): array {
    $GLOBALS['sayac']['gemini']++;
    return $kod === 200
        ? ['status' => 200, 'body' => json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode(kalem_payload(['party_no' => '09/07'], []), JSON_UNESCAPED_UNICODE)]]]]]])]
        : ['status' => $kod, 'body' => '{"error":{"message":"quota"}}'];
});
$msj = static fn(string $id, string $metin) => ['chat_name' => 'BEYAN GRUBU', 'chat_type' => 'group', 'source_message_id' => $id, 'sender_name' => 'OPERASYON', 'message_timestamp' => '', 'raw_text' => $metin];

$p = cw_bridge_process_message($pdo, $msj('Y1', $m30), ['id' => 1], null, $groq(429), $gemini(200));
$sat = $pdo->query('SELECT ai_provider, ai_result_json FROM cw_bridge_messages WHERE id = ' . (int)($p['bridge_message_id'] ?? 0))->fetch();
$j = json_decode((string)($sat['ai_result_json'] ?? ''), true);
ok('birincil Groq 429 → yedek Gemini ile ayrıştırılır', $p['ok'] === true && ($sat['ai_provider'] ?? '') === 'gemini' && $GLOBALS['sayac']['gemini'] >= 1, $p);
ok('kayıtta geçiş notu (birincil, hata türü, yedek)', ($j['ai_gecis']['birincil'] ?? '') === 'groq' && ($j['ai_gecis']['yedek'] ?? '') === 'gemini' && ($j['ai_gecis']['hata_turu'] ?? '') === 'quota', $j['ai_gecis'] ?? null);
ok('kayıtta kalıp + yapay zekânın ham çıktısı', ($j['kalip']['fields']['product_name'] ?? '') === 'KABAK' && ($j['ai_ham']['fields']['party_no'] ?? '') === '09/07' && ($j['form_fields']['product_name'] ?? '') === 'KABAK', $j['kalip'] ?? null);

$GLOBALS['sayac'] = ['groq' => 0, 'gemini' => 0];
$p = cw_bridge_process_message($pdo, $msj('Y2', $m30 . "\nİKİNCİ"), ['id' => 1], null, $groq(200), $gemini(200));
ok('birincil başarılıysa yedek ÇAĞRILMAZ', $p['ok'] === true && $GLOBALS['sayac']['groq'] === 1 && $GLOBALS['sayac']['gemini'] === 0, $GLOBALS['sayac']);
$p = cw_bridge_process_message($pdo, $msj('Y3', $m30 . "\nÜÇÜNCÜ"), ['id' => 1], null, $groq(429), $gemini(429));
$hata = (string)$pdo->query('SELECT error_message FROM cw_bridge_messages WHERE id = ' . (int)($p['bridge_message_id'] ?? 0))->fetchColumn();
ok('ikisi de hata → kayıt hata, mesajda "Birincil (groq) ve yedek" öneki', $p['ok'] === false && str_starts_with($hata, 'Birincil (groq) ve yedek yapay zekâ hata verdi.'), $hata);
$p = cw_bridge_process_message($pdo, $msj('Y4', $m30 . "\nDÖRDÜNCÜ"), ['id' => 1], null, $groq(429));
$hata = (string)$pdo->query('SELECT error_message FROM cw_bridge_messages WHERE id = ' . (int)($p['bridge_message_id'] ?? 0))->fetchColumn();
ok('yedek yokken: hata, önek YOK', $p['ok'] === false && ($p['http_status'] ?? 0) === 429 && !str_contains($hata, 'yedek'), $hata);

echo "\n=== 4. Yedek anahtar ayarı + servis listesi ===\n";
whatsapp_migrate($pdo);
ok('WhatsApp şeması yedek kolonuyla tam', whatsapp_sema_tam($pdo) && wa_ai_yedek_kolon_var($pdo));
ok('yedek sağlayıcı = birincilin tersi', wa_yedek_saglayici('groq') === 'gemini' && wa_yedek_saglayici('gemini') === 'groq');
$GLOBALS['_test_audit_events'] = [];
wa_ai_ayar_kaydet($pdo, 'groq', 'gsk_ORNEKbirincil0123456789abcdef', false, 1);
$sv = cw_bridge_ai_servisleri($pdo);
ok('yedek yokken tek servis (birincil Groq)', count($sv) === 1 && $sv[0]->saglayici() === 'groq');
ok('Gemini servisi yok (resim okuma açılamaz)', cw_bridge_gemini_servisi($pdo) === null);
$atti = false;
try { wa_ai_ayar_kaydet($pdo, 'groq', '', false, 1, 'kisa'); } catch (InvalidArgumentException $e) { $atti = true; }
ok('kısa yedek anahtar reddedilir', $atti);
wa_ai_ayar_kaydet($pdo, 'groq', '', false, 1, 'AIzaORNEKyedek0123456789abcdefgh');
$sv = cw_bridge_ai_servisleri($pdo);
ok('yedek tanımlıyken iki servis: Groq → Gemini', count($sv) === 2 && $sv[0]->saglayici() === 'groq' && $sv[1]->saglayici() === 'gemini' && $sv[1]->anahtarVar());
ok('Gemini servisi yedekten bulunur', ($g = cw_bridge_gemini_servisi($pdo)) !== null && $g->saglayici() === 'gemini');
ok('cw_bridge_resolve_ai_service = birincil', cw_bridge_resolve_ai_service($pdo)->saglayici() === 'groq');
$a = wa_ai_ayar_oku($pdo);
ok('ayar özeti: yedek var, kaynak panel, sağlayıcı gemini', $a['yedek_var'] && $a['yedek_kaynak'] === 'panel' && $a['yedek_saglayici'] === 'gemini', $a);
$aud = json_encode($GLOBALS['_test_audit_events'], JSON_UNESCAPED_UNICODE);
ok('audit: anahtar değerleri YOK, yalnız işaretler', !str_contains($aud, 'ORNEKyedek') && !str_contains($aud, 'ORNEKbirincil') && str_contains($aud, 'yedek_degisti'), $aud);
wa_ai_ayar_kaydet($pdo, 'groq', '', false, 1, '', true);
ok('yedek silinince tek servise döner', count(cw_bridge_ai_servisleri($pdo)) === 1 && !wa_ai_ayar_oku($pdo)['yedek_var']);
wa_ai_ayar_kaydet($pdo, 'gemini', 'AIzaORNEKbirincilGemini0123456789', false, 1, 'gsk_ORNEKyedekGroq0123456789abcd');
$sv = cw_bridge_ai_servisleri($pdo);
ok('birincil Gemini ise yedek Groq', count($sv) === 2 && $sv[0]->saglayici() === 'gemini' && $sv[1]->saglayici() === 'groq');

echo "\n=== 5. Resimden araç bilgisi isteği (Gemini) ===\n";
$istek = null;
$g = new AIParserService('gemini', 'AIza-test-key-0123456789', 'gemini-3.5-flash-lite', static function (string $url, array $b, string $govde) use (&$istek): array {
    $istek = ['url' => $url, 'b' => $b, 'govde' => json_decode($govde, true)];
    $j = ['arac_bilgisi_var' => true, 'tractor_plate' => '55ASY69', 'vehicle_plate' => '55ASD12', 'driver_name' => 'ÖRNEK ŞOFÖR', 'driver_phone' => '0 532 111 22 33', 'guven' => 88];
    return ['status' => 200, 'body' => json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($j, JSON_UNESCAPED_UNICODE)]]]]]])];
});
$png = "\x89PNG\r\n\x1A\n" . str_repeat("\0", 32);
$r = $g->aracResmiOku($png, 'image/png', '61-300 PARTİ');
$parcalar = $istek['govde']['contents'][0]['parts'] ?? [];
ok('istek: resim inline_data (base64) + açıklama VERİ olarak; anahtar başlıkta, adreste yok', ($parcalar[0]['inline_data']['mime_type'] ?? '') === 'image/png'
    && ($parcalar[0]['inline_data']['data'] ?? '') === base64_encode($png) && str_contains((string)($parcalar[1]['text'] ?? ''), '<aciklama>')
    && in_array('x-goog-api-key: AIza-test-key-0123456789', $istek['b'], true) && !str_contains($istek['url'], 'AIza'), $istek['url'] ?? null);
ok('istek: JSON şemalı yanıt + tablo düzenini anlatan talimat', ($istek['govde']['generationConfig']['responseMimeType'] ?? '') === 'application/json'
    && isset($istek['govde']['generationConfig']['responseSchema']['properties']['tractor_plate'])
    && str_contains(json_encode($istek['govde']['systemInstruction'], JSON_UNESCAPED_UNICODE), 'DORSE'));
ok('yanıt: çekici, dorse, şoför, telefon, güven', $r['arac_bilgisi_var'] === true && $r['tractor_plate'] === '55ASY69' && $r['vehicle_plate'] === '55ASD12'
    && $r['driver_name'] === 'ÖRNEK ŞOFÖR' && $r['driver_phone'] === '0 532 111 22 33' && (int)$r['guven'] === 88, $r);
$tur = '';
try { (new AIParserService('groq', 'gsk_test-key-0123456789', 'openai/gpt-oss-120b'))->aracResmiOku($png, 'image/png'); } catch (AIParserException $e) { $tur = $e->tur; }
ok('Groq ile resim okunmaz (config hatası)', $tur === 'config', $tur);
$tur = '';
try { $g->aracResmiOku('GIF89a', 'image/gif'); } catch (AIParserException $e) { $tur = $e->tur; }
ok('desteklenmeyen tür reddedilir (ağa gitmeden)', $tur === 'perm', $tur);

echo "\n$gecen geçti, $kalan kaldı\n";
exit($kalan === 0 ? 0 : 1);
