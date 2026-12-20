<?php
// =========================================================
// scripts/_wa_dinleyici_kopru.php — wa_dinleyici_js_smoke.js için GERÇEK site ucu (satır protokolü). Doğrudan çalıştırılmaz.
// Bellek içi SQLite + gerçek wa_dinleyici_istek() + gerçek cw_bridge_process_message + sahte AI (ağ YOK).
// Açılışta tek satır: {"anahtar": "..."}. Sonra her girdi satırı:
//   {"basliklar": {...}, "govde": "..."}  → {"kod":..,"yanit":{..}}
//   {"komut": "durum", "calis": true|false} → dinleyiciyi başlat/durdur
//   {"komut": "sorgu"}                      → mesaj kayıtları + taslak sayısı
//   {"komut": "resim_ac"}                   → v685: yedek Gemini anahtarı + resim okumayı aç (görsel AI sahte)
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
define('HKS_CRED_KEY', 'test-ana-anahtar-0123456789abcdef');
ob_start();
require_once __DIR__ . '/_chrome_whatsapp_bridge_boot.php';
require_once dirname(__DIR__) . '/config/wa_dinleyici_core.php';
require_once dirname(__DIR__) . '/config/whatsapp_core.php';
/** @var PDO $pdo */
cw_bridge_ensure_schema($pdo);
$pdo->exec("INSERT INTO users VALUES (5, 'servis', 's@example.test', 'Servis Kullanıcı', 1)");
wa_dinleyici_migrate($pdo);
$anahtar = wa_dinleyici_anahtar_uret($pdo, 5);
$AI_SAYAC = 0;
$ai = new AIParserService('groq', 'test-key', 'openai/gpt-oss-120b', static function () use (&$AI_SAYAC): array {
    $AI_SAYAC++;
    $p = kalem_payload(['party_no' => '61-285'], $GLOBALS['ornekKalemler']);
    return ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['content' => json_encode($p, JSON_UNESCAPED_UNICODE)]]]])];
});
// v685: resim okuma için sahte Gemini (ağ YOK): Excel tablosu görüntüsünden çekici/dorse/şoför/telefon
$GORSEL_SAYAC = 0;
$gorsel = new AIParserService('gemini', 'test-gemini-key-0123456789', 'gemini-3.5-flash-lite', static function () use (&$GORSEL_SAYAC): array {
    $GORSEL_SAYAC++;
    $j = ['arac_bilgisi_var' => true, 'tractor_plate' => '55ASY69', 'vehicle_plate' => '55ASD12', 'driver_name' => 'ÖRNEK ŞOFÖR', 'driver_phone' => '0 532 111 22 33', 'guven' => 90];
    return ['status' => 200, 'body' => json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($j, JSON_UNESCAPED_UNICODE)]]]]]])];
});
ob_end_clean();

$yaz = static function (array $v): void { fwrite(STDOUT, json_encode($v, JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); };
$yaz(['anahtar' => $anahtar, 'ornek' => $GLOBALS['ornekMesaj']]);
while (($satir = fgets(STDIN)) !== false) {
    $g = json_decode(trim($satir), true);
    if (!is_array($g)) { $yaz(['kod' => 0, 'yanit' => ['hata' => 'bozuk_girdi']]); continue; }
    try {
        if (($g['komut'] ?? '') === 'durum') {
            wa_dinleyici_durum_ayarla($pdo, !empty($g['calis']) ? 'calis' : 'dur', 5);
            $yaz(['kod' => 200, 'yanit' => ['ok' => true]]);
        } elseif (($g['komut'] ?? '') === 'sorgu') {
            $yaz(['kod' => 200, 'yanit' => [
                'mesajlar' => $pdo->query('SELECT wa_mesaj_id, durum, duzenlendi, silindi FROM wa_dinleyici_mesajlar ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
                'gruplar' => $pdo->query('SELECT grup_jid, grup_adi, aktif, uye_sayisi FROM wa_dinleyici_gruplar ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
                'ayar' => array_intersect_key(wa_dinleyici_ayar($pdo), array_flip(['istemci_durum', 'wa_numara', 'istemci_surum', 'waweb_surum', 'qr_metin', 'son_hata'])),
                'beyan' => (int)$pdo->query('SELECT COUNT(*) FROM customs_declarations')->fetchColumn(),
                'ai' => $AI_SAYAC,
                'gorsel' => $GORSEL_SAYAC,
                'resim_birlesen' => (int)$pdo->query("SELECT COUNT(*) FROM cw_bridge_messages WHERE ai_result_json LIKE '%55ASY69%'")->fetchColumn(),
            ]]);
        } elseif (($g['komut'] ?? '') === 'resim_ac') {
            whatsapp_migrate($pdo);
            wa_ai_ayar_kaydet($pdo, 'groq', '', false, 5, 'AIzaORNEKyedekAnahtar0123456789abcdef');
            wa_dinleyici_resim_ayarla($pdo, true, 5);
            $yaz(['kod' => 200, 'yanit' => ['ok' => true]]);
        } elseif (($g['komut'] ?? '') === 'grup_ac') {
            $pdo->prepare('UPDATE wa_dinleyici_gruplar SET aktif = 1 WHERE grup_jid = ?')->execute([(string)$g['jid']]);
            $yaz(['kod' => 200, 'yanit' => ['ok' => true]]);
        } else {
            $b = array_change_key_case((array)($g['basliklar'] ?? []), CASE_LOWER);
            $yaz(wa_dinleyici_istek($pdo, $b, (string)($g['govde'] ?? ''), time(), '127.0.0.1', $ai, $gorsel));
        }
    } catch (Throwable $e) {
        $yaz(['kod' => 500, 'yanit' => ['hata' => 'istisna', 'mesaj' => $e->getMessage()]]);
    }
}
