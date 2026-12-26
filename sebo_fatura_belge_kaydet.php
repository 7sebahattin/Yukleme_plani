<?php
// =========================================================
// sebo_fatura_belge_kaydet.php — Alış ve Satış Faturaları'ndaki SEBO durum satırının düğmeleri (yalnız POST)
//   gonder = SEBO'da olmayan / yazılamamış faturayı SEBO'ya yaz
//   tamam  = uyarıyı kapat
// Kapı: faturanın türüne göre içerik izni ui.sebo.alis_fatura / ui.sebo.satis_fatura (VARSAYILAN KAPALI) + fatura kaydetme izni. İş kuralları config/sebo_stok_giris.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/fatura_core.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
csrf_check($_POST['csrf'] ?? null);
$pdo = db();
$id  = (int)($_POST['id'] ?? 0);
$f   = fatura_hazir($pdo) ? fatura_ham($pdo, $id) : null;
$m   = sebo_sg_modul((string)($f['tur'] ?? 'alis')) ?? 'alis_fatura';
if (!sebo_sg_can($m) || !fatura_can('create')) forbidden('SEBO\'ya ' . SEBO_STOK_FIS[$m]['ad'] . ' yazma yetkiniz yok.');
$git = static function (string $tur, string $mesaj) use ($id, $m): never {
    set_flash($tur, $mesaj);
    header('Location: ' . SEBO_STOK_FIS[$m]['sayfa'] . '?id=' . $id, true, 303);
    exit;
};
try {
    if ($f === null || $f['tur'] !== SEBO_STOK_FIS[$m]['tur'] || !fatura_gorunur($f) || !sebo_sg_hazir($pdo, $m)) $git('error', 'Fatura bulunamadı.');
    switch ((string)($_POST['islem'] ?? '')) {
        case 'gonder':
            sebo_sg_gonder($pdo, $id, (int)($auth_user['id'] ?? 0), 'fatura');
            $git('success', 'Fatura SEBO\'ya yazılıyor; birkaç saniye içinde SEBO belge numarası görünür.');

        case 'tamam':
            $bag = sebo_sg_bag($pdo, $m, $id);
            foreach ([-$id, (int)($bag['sebo_ref'] ?? 0)] as $hedef) sebo_duzeltme_goruldu($pdo, $m, $hedef, (int)($_POST['duzeltme'] ?? 0));
            $git('success', 'Uyarı kapatıldı.');
    }
    $git('error', 'Bilinmeyen işlem.');
} catch (InvalidArgumentException $e) {
    $git('error', 'SEBO\'ya yazılmadı: ' . $e->getMessage());
} catch (PDOException $e) {
    error_log('[sebo_fatura_belge_kaydet] ' . $e->getMessage());
    $git('error', 'İşlem sırasında sunucu hatası oluştu.');
}
