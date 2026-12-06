<?php
// =========================================================
// operasyon_tanim_kaydet.php — Operasyon Tanımları: TÜM yazmaların TEK ucu (yalnız POST; GET → 405). stok_kaydet.php aynası.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → yazma kapısı (op_tanim_yaz_can(eylem), v613 Roller anahtarları) → yalnız config/operasyon_tanim.php fonksiyonu.
// İşlemler (`islem`): tanim_kaydet (id yoksa ekle, varsa düzenle) · tanim_durum · tanim_sil. Her yazma çekirdekte audit_log_event'li.
// Yanıt: fetch (X-Requested-With: fetch ya da ajax=1) → JSON {ok, id, hata, alanlar, yonlendir}; klasik form → set_flash + 303 `geri`'ye (yalnız ihracat_tanimlari.php).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/operasyon_tanim.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
if (!headers_sent()) { header('Cache-Control: no-store, private'); header('Pragma: no-cache'); }
$json = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch' || ($_REQUEST['ajax'] ?? '') === '1';
if ($json) header('Content-Type: application/json; charset=utf-8');   // csrf_check başarısızlığı da JSON döner
csrf_check($_POST['csrf'] ?? null);

/** Sonucu JSON ya da PRG olarak gönderir. */
function op_tanim_cevap(array $s, string $geri, string $okMesaj, bool $json): never
{
    $ok = !empty($s['ok']);
    if ($json) {
        if (!$ok) http_response_code(422);
        echo json_encode(['ok' => $ok, 'id' => $s['id'] ?? null, 'hata' => $ok ? null : (string)($s['hata'] ?? 'İşlem yapılamadı.'),
            'alanlar' => (object)($s['alanlar'] ?? []), 'yonlendir' => $geri], JSON_UNESCAPED_UNICODE);
        exit;
    }
    set_flash($ok ? 'success' : 'error', $ok ? $okMesaj : (string)($s['hata'] ?? 'İşlem yapılamadı.'));
    header('Location: ' . $geri, true, 303);
    exit;
}

$geri = op_tanim_geri_guvenli($_POST['geri'] ?? '');
// v613: işlem başına Roller anahtarı — tanim_kaydet (id yok) = create, (id var) / tanim_durum = edit, tanim_sil = delete.
$op_islem = (string)($_POST['islem'] ?? '');
$op_eylem = match ($op_islem) {
    'tanim_kaydet' => (int)($_POST['id'] ?? 0) > 0 ? 'edit' : 'create',
    'tanim_durum'  => 'edit',
    'tanim_sil'    => 'delete',
    default        => 'create',
};
if (!op_tanim_yaz_can($op_eylem)) {
    if ($json) { http_response_code(403); echo json_encode(['ok' => false, 'hata' => 'Bu işlem için yetkiniz yok.'], JSON_UNESCAPED_UNICODE); exit; }
    forbidden('Bu işlem için yetkiniz yok.');
}
$pdo = db();
if (!op_tanim_hazir($pdo)) {
    if ($json) { http_response_code(503); echo json_encode(['ok' => false, 'hata' => 'Operasyon Tanımları tablosu kurulmamış. Yönetici: Şema Migrasyon › Operasyon Tanımları.'], JSON_UNESCAPED_UNICODE); exit; }
    op_tanim_cevap(['ok' => false, 'hata' => 'Operasyon Tanımları tablosu kurulmamış. Yönetici: Şema Migrasyon › Operasyon Tanımları.'], $geri, '', false);
}

$P = $_POST;
$uid = (int)($auth_user['id'] ?? 0);
$id = (int)($P['id'] ?? 0);
try {
    switch ((string)($P['islem'] ?? '')) {
        case 'tanim_kaydet':
            $s = op_tanim_kaydet($pdo, (string)($P['tur'] ?? ''), (string)($P['ad'] ?? ''), (int)($P['sira'] ?? 0), $uid, $id > 0 ? $id : null);
            op_tanim_cevap($s, $geri, $id > 0 ? 'Tanım güncellendi' : 'Tanım eklendi', $json);
        case 'tanim_durum':
            $s = op_tanim_durum($pdo, $id, !empty($P['aktif']) && (string)$P['aktif'] !== '0', $uid);   // onay kutusu: gelmediyse pasif
            op_tanim_cevap($s, $geri, 'Tanım güncellendi', $json);
        case 'tanim_sil':
            $s = op_tanim_sil($pdo, $id, $uid);
            op_tanim_cevap($s, $geri, 'Tanım silindi', $json);
        default:
            op_tanim_cevap(['ok' => false, 'hata' => 'Bilinmeyen işlem.'], $geri, '', $json);
    }
} catch (PDOException $e) {
    error_log('[operasyon_tanim_kaydet] ' . $e->getMessage());
    if ($json) http_response_code(500);
    op_tanim_cevap(['ok' => false, 'hata' => 'İşlem sırasında sunucu hatası oluştu.'], $geri, '', $json);
}
