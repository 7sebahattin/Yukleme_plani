<?php
// =========================================================
// sebo_kopru.php — SEBO köprü ajanının TEK giriş ucu (Faz 1; POST + JSON)
//
// Ajan (tools/sebo_kopru, SEBO ağındaki makinede) yalnız DIŞARIYA, bu adrese bağlanır; siteden ajana bağlantı yoktur.
// Oturum/CSRF YOK (makineden makineye); kimlik = paylaşılan anahtarla HMAC imza + zaman penceresi + artan sayaç
// (config/sebo_kopru_core.php › sebo_kopru_istek). Firebird'e bağlanmaz, SEBO'ya yazmaz; yalnız MySQL'deki
// sebo_kartlar / sebo_kopru / sebo_sync_state tablolarını günceller. Ajan, yöneticinin "Durdur" komutunu nabız yanıtında alır.
// =========================================================
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
ob_start();   // db.php bağlantı hatasında HTML basabilir; yanıta karışmasın

/** @param array<string,mixed> $govde */
function sebo_kopru_yanit(int $kod, array $govde): never
{
    while (ob_get_level() > 0) @ob_end_clean();
    http_response_code($kod);
    echo json_encode($govde, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    sebo_kopru_yanit(405, ['ok' => false, 'hata' => 'yontem', 'mesaj' => 'Yalnız POST.']);
}

try {
    require_once __DIR__ . '/config/db.php';
    require_once __DIR__ . '/config/sebo_kopru_core.php';
    $govde = (string)file_get_contents('php://input', false, null, 0, SEBO_KOPRU_GOVDE_AZAMI + 1);
    $baslik = [
        'x-sebo-zaman' => (string)($_SERVER['HTTP_X_SEBO_ZAMAN'] ?? ''),
        'x-sebo-sayac' => (string)($_SERVER['HTTP_X_SEBO_SAYAC'] ?? ''),
        'x-sebo-imza'  => (string)($_SERVER['HTTP_X_SEBO_IMZA'] ?? ''),
    ];
    $r = sebo_kopru_istek(db(), $baslik, $govde, time(), (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    sebo_kopru_yanit($r['kod'], $r['yanit']);
} catch (Throwable $e) {
    error_log('[sebo_kopru] ' . get_class($e) . ': ' . $e->getMessage());
    sebo_kopru_yanit(500, ['ok' => false, 'hata' => 'dahili', 'mesaj' => 'Sunucu hatası.']);
}
