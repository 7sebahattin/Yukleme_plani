<?php
// =========================================================
// api_whatsapp_dinleyici.php — WhatsApp Otomatik Dinleyici'nin TEK giriş ucu (Faz 1; POST + JSON)
//
// Dinleyici (tools/wa_dinleyici, şirket sunucusunda) yalnız DIŞARIYA, bu adrese bağlanır; siteden dinleyiciye bağlantı yoktur.
// Oturum/CSRF YOK (makineden makineye); kimlik = paylaşılan anahtarla HMAC imza + zaman penceresi + artan sayaç
// (config/wa_dinleyici_core.php › wa_dinleyici_istek). Faz 1: beyan TASLAĞI AÇMAZ, HKS'ye hiçbir şey göndermez.
// =========================================================
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
ob_start();   // db.php bağlantı hatasında HTML basabilir; yanıta karışmasın

/** @param array<string,mixed> $govde */
function wa_dinleyici_yanit(int $kod, array $govde): never
{
    while (ob_get_level() > 0) @ob_end_clean();
    http_response_code($kod);
    echo json_encode($govde, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    wa_dinleyici_yanit(405, ['ok' => false, 'hata' => 'yontem', 'mesaj' => 'Yalnız POST.']);
}

try {
    require_once __DIR__ . '/config/db.php';
    require_once __DIR__ . '/config/wa_dinleyici_core.php';
    @set_time_limit(120);   // AI ayrıştırma birkaç saniye sürebilir
    // v685: resim isteği ≤ 4,5 MB okunur; diğer işlemler çekirdekte 256 KB ile sınırlıdır
    $govde = (string)file_get_contents('php://input', false, null, 0, WA_DINLEYICI_RESIM_GOVDE_AZAMI + 1);
    $baslik = [
        'x-wa-zaman' => (string)($_SERVER['HTTP_X_WA_ZAMAN'] ?? ''),
        'x-wa-sayac' => (string)($_SERVER['HTTP_X_WA_SAYAC'] ?? ''),
        'x-wa-imza'  => (string)($_SERVER['HTTP_X_WA_IMZA'] ?? ''),
    ];
    $r = wa_dinleyici_istek(db(), $baslik, $govde, time(), (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    wa_dinleyici_yanit($r['kod'], $r['yanit']);
} catch (Throwable $e) {
    error_log('[wa_dinleyici] ' . get_class($e) . ': ' . $e->getMessage());
    wa_dinleyici_yanit(500, ['ok' => false, 'hata' => 'dahili', 'mesaj' => 'Sunucu hatası.']);
}
