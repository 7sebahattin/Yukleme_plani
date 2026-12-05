<?php
// =========================================================
// siparis_push.php — OGL Siparişler Chrome bildirimleri ucu (v634; JSON)
//
// GET  ?anahtar=1            → VAPID açık anahtarı (SALT okunur; yoksa ok:false, yok:true)
// POST {csrf, islem: anahtar} → VAPID anahtarını yoksa üretir ve açık anahtarı döndürür
// GET  ?olaylar=1&son=<id>   → Service Worker'ın gösterdiği, BU kullanıcıya görünen yeni olaylar (en çok 5)
// POST {csrf, islem: abone|iptal, uc}  → tarayıcı aboneliğini kaydet / sil (yalnız kendi kaydı; aynı kaydın günlük yenilemesi audit YAZMAZ)
// Kapı: require_siparis('read') + siparis_push_kapi() (ui.siparis.push_bildirim; varsayılan kapalı, yönetici açık).
// Dosya adı TEK alt çizgili ek: sw.js bypass regex'i (/siparis(ler|_[a-z]+)?\.php/) önbelleğe almaz.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/mail_core.php';
require_once __DIR__ . '/config/mail_imap.php';
require_once __DIR__ . '/config/mail_mime.php';
require_once __DIR__ . '/config/mail_sync.php';
require_once __DIR__ . '/config/mail_view.php';
require_once __DIR__ . '/config/siparis_core.php';
require_once __DIR__ . '/config/siparis_pdf.php';
require_once __DIR__ . '/config/siparis_eslestir.php';
require_once __DIR__ . '/config/siparis_cari.php';
require_once __DIR__ . '/config/siparis_push.php';
$auth_user = require_login();
require_siparis('read');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$json = static function (array $p, int $kod = 200): never {
    http_response_code($kod);
    echo json_encode($p, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
if (!siparis_push_kapi()) $json(['ok' => false, 'error' => 'Chrome bildirimleri için yetkiniz yok.'], 403);
$pdo = db();
if (!siparis_mail_hazir($pdo)) $json(['ok' => false, 'error' => 'Bildirim altyapısı kurulu değil (Sipariş / Mail şeması ya da hks_kv eksik).'], 409);
$uid = (int)$auth_user['id'];
$depo = (string)(active_depot() ?? '');
$odemeGor = siparis_cari_yetkili() && icerik_can('siparis.odeme');   // zil ile AYNI ödeme görünürlüğü (siparisler.php)

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    session_write_close();
    if (isset($_GET['anahtar'])) {   // salt okunur; anahtar yoksa istemci POST {islem:'anahtar'} ile ürettirir
        $v = siparis_push_vapid($pdo, false);
        $json($v === null ? ['ok' => false, 'yok' => true, 'error' => 'Bildirim anahtarı henüz üretilmedi.'] : ['ok' => true, 'anahtar' => $v['pub']]);
    }
    if (isset($_GET['olaylar'])) {
        $son = max(0, (int)($_GET['son'] ?? 0));
        $json(['ok' => true] + siparis_push_olaylar($pdo, $depo, $odemeGor, $son, time()));
    }
    $json(['ok' => false, 'error' => 'Geçersiz istek.'], 400);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: GET, POST'); $json(['ok' => false, 'error' => 'Yalnız GET / POST.'], 405); }

$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 4000) $json(['ok' => false, 'error' => 'İstek çok uzun.'], 413);
$in = json_decode($raw, true);
if (!is_array($in)) $in = [];
csrf_check(is_string($in['csrf'] ?? null) ? $in['csrf'] : null);   // JSON-aware 403; ilk mutasyondan ÖNCE
$islem = (string)($in['islem'] ?? '');
$uc = is_string($in['uc'] ?? null) ? trim((string)$in['uc']) : '';

if ($islem === 'anahtar') {   // VAPID anahtarını (yoksa) üretir — yazma yalnız POST + CSRF
    $v = siparis_push_vapid($pdo, true);
    if ($v === null) $json(['ok' => false, 'error' => 'Bildirim anahtarı üretilemedi (sunucuda OpenSSL gerekir).'], 500);
    $json(['ok' => true, 'anahtar' => $v['pub']]);
}
if ($islem === 'abone') {
    if (siparis_push_vapid($pdo, true) === null) $json(['ok' => false, 'error' => 'Bildirim anahtarı üretilemedi.'], 500);
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($https && preg_match('~^[a-z0-9.-]+(:\d+)?$~', $host)) siparis_push_koken_yaz($pdo, 'https://' . $host);
    $r = siparis_push_abone_ekle($pdo, $uid, $uc, $odemeGor, $depo, time());
    if (!$r['ok']) $json(['ok' => false, 'error' => $r['hata'] ?? 'Kaydedilemedi.'], 400);
    if (!empty($r['degisti'])) audit_log_event('siparis_push_abone', 'siparis', null, null, ['odeme' => $odemeGor ? 1 : 0]);   // uç adresi YAZILMAZ
    $json(['ok' => true]);
}
if ($islem === 'iptal') {
    $silindi = $uc !== '' && siparis_push_abone_sil($pdo, $uc, $uid);
    if ($silindi) audit_log_event('siparis_push_iptal', 'siparis', null, null, ['ok' => 1]);
    $json(['ok' => true, 'silindi' => $silindi]);
}
$json(['ok' => false, 'error' => 'Geçersiz istek.'], 400);
