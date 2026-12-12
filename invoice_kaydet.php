<?php
// =========================================================
// invoice_kaydet.php — Invoice Hazırla: TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Yanıt her zaman JSON.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → Roller kapısı (invoice_can(eylem)) → tablo kapısı → config/invoice_core.php.
// İşlemler (`islem`):
//   kaydet      — payload (JSON metni) + id (0 = yeni → create, >0 → edit) + ayni_no_onay + kaynak_id (Çoğalt) + efatura (bilgi)
//   sil         — id (delete; KALICI, istemci onay sorar; audit'e içerik yazılır)
//   efatura_oku — `pdf` dosyası (create|edit): GİB e-fatura PDF'inden alanları çıkarır + eşleştirir. Dosya DİSKE KAYDEDİLMEZ (sahip kararı).
// Her yazma audit_log_event'li (çekirdekte); efatura_oku da audit'e özet yazar.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/invoice_core.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
if (!headers_sent()) { header('Cache-Control: no-store, private'); header('Pragma: no-cache'); header('Content-Type: application/json; charset=utf-8'); }
csrf_check($_POST['csrf'] ?? null);

/** JSON yanıt + çıkış. */
function invoice_cevap(array $v, int $kod = 200): never
{
    http_response_code($kod);
    echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$islem = (string)($_POST['islem'] ?? '');
$id = max(0, (int)($_POST['id'] ?? 0));
$izinli = match ($islem) {
    'kaydet' => invoice_can($id > 0 ? 'edit' : 'create'),
    'sil' => invoice_can('delete'),
    'efatura_oku' => invoice_can('create') || invoice_can('edit'),
    default => true,
};
if (!$izinli) invoice_cevap(['ok' => false, 'hata' => 'Bu işlem için yetkiniz yok.'], 403);
$pdo = db();
if (!invoice_hazir($pdo)) invoice_cevap(['ok' => false, 'hata' => 'Invoice arşivi tablosu kurulmamış. Yönetici: Şema Migrasyon › Invoice Arşivi.'], 503);
$uid = (int)($auth_user['id'] ?? 0);

try {
    switch ($islem) {
        case 'kaydet':
            $ham = json_decode((string)($_POST['payload'] ?? ''), true);
            if (!is_array($ham)) invoice_cevap(['ok' => false, 'hata' => 'Fatura verisi okunamadı.'], 422);
            $s = invoice_kaydet($pdo, $ham, $uid, $id, ($_POST['ayni_no_onay'] ?? '') === '1', max(0, (int)($_POST['kaynak_id'] ?? 0)), ($_POST['efatura'] ?? '') === '1');
            if (!$s['ok']) invoice_cevap($s, isset($s['ayni_no']) ? 409 : 422);
            $r = invoice_getir($pdo, (int)$s['id']);
            invoice_cevap(['ok' => true, 'id' => $s['id'], 'yeni' => $id === 0, 'ozet' => $s['ozet'], 'guncelleme' => (string)($r['updated_at'] ?? '')]);
        case 'sil':
            $s = invoice_sil($pdo, $id, $uid);
            invoice_cevap($s, $s['ok'] ? 200 : 404);
        case 'efatura_oku':
            $f = $_FILES['pdf'] ?? null;
            if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) invoice_cevap(['ok' => false, 'hata' => 'PDF dosyası yüklenemedi.'], 422);
            $tmp = (string)$f['tmp_name'];
            if (!is_uploaded_file($tmp) && empty($GLOBALS['INVOICE_TEST_YUKLEME'])) invoice_cevap(['ok' => false, 'hata' => 'Geçersiz yükleme.'], 422);
            if ((int)$f['size'] <= 0 || (int)$f['size'] > INVOICE_MAX_PDF) invoice_cevap(['ok' => false, 'hata' => 'PDF en çok ' . (INVOICE_MAX_PDF >> 20) . ' MB olabilir.'], 422);
            $bas = (string)@file_get_contents($tmp, false, null, 0, 5);
            if (!str_starts_with($bas, '%PDF')) invoice_cevap(['ok' => false, 'hata' => 'Dosya PDF değil.'], 422);
            $coz = invoice_efatura_oku($tmp);
            @unlink($tmp);                                   // diske kaydedilmez: geçici dosya hemen silinir
            if (!$coz['ok']) invoice_cevap(['ok' => false, 'hata' => (string)($coz['hata'] ?? 'E-fatura okunamadı.')], 422);
            $es = invoice_efatura_eslestir($pdo, $coz);
            if (function_exists('audit_log_event')) {
                audit_log_event('efatura_oku', 'invoice', $es['mevcut']['id'] ?? null, null, [
                    'invoice_number' => (string)($coz['alanlar']['invoiceNumber'] ?? ''), 'parti_no' => $coz['parti_no'], 'satir_sayisi' => count($coz['satirlar']),
                    'mevcut_id' => $es['mevcut']['id'] ?? null, 'sablon_id' => $es['sablon']['id'] ?? null]);
            }
            invoice_cevap(['ok' => true, 'sonuc' => $coz, 'eslesme' => $es]);
        default:
            invoice_cevap(['ok' => false, 'hata' => 'Bilinmeyen işlem.'], 400);
    }
} catch (PDOException $e) {
    error_log('[invoice_kaydet] ' . $e->getMessage());
    invoice_cevap(['ok' => false, 'hata' => 'İşlem sırasında sunucu hatası oluştu.'], 500);
} catch (Throwable $e) {
    error_log('[invoice_kaydet] ' . get_class($e) . ': ' . $e->getMessage());
    invoice_cevap(['ok' => false, 'hata' => 'İşlem yapılamadı.'], 500);
}
