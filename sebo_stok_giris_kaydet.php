<?php
// =========================================================
// sebo_stok_giris_kaydet.php — Stok Giriş Fişleri'ndeki SEBO durum satırının düğmeleri (yalnız POST; v712)
//   gonder = SEBO'da olmayan / yazılamamış fişi SEBO'ya yaz
//   tamam  = uyarıyı kapat
// Kapı: içerik izni ui.sebo.stok_giris (VARSAYILAN KAPALI) + stok fişi kaydetme izni. İş kuralları config/sebo_stok_giris.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/stok_core.php';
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
if (!sebo_sg_can() || !stok_can('create')) forbidden('SEBO\'ya stok giriş fişi yazma yetkiniz yok.');

$pdo = db();
$id  = (int)($_POST['id'] ?? 0);
$git = static function (string $tur, string $mesaj) use ($id): never {
    set_flash($tur, $mesaj);
    header('Location: stok_giris_fisleri.php?id=' . $id, true, 303);
    exit;
};
try {
    $f = sebo_sg_hazir($pdo) ? stok_fis_ham($pdo, $id) : null;
    if ($f === null || $f['tur'] !== 'giris' || !stok_fis_gorunur($f)) $git('error', 'Fiş bulunamadı.');
    switch ((string)($_POST['islem'] ?? '')) {
        case 'gonder':
            sebo_sg_gonder($pdo, $id, (int)($auth_user['id'] ?? 0));
            $git('success', 'Fiş SEBO\'ya yazılıyor; birkaç saniye içinde SEBO belge numarası görünür.');

        case 'tamam':
            $bag = sebo_sg_bag($pdo, $id);
            foreach ([-$id, (int)($bag['sebo_ref'] ?? 0)] as $hedef) sebo_duzeltme_goruldu($pdo, SEBO_SG_MODUL, $hedef, (int)($_POST['duzeltme'] ?? 0));
            $git('success', 'Uyarı kapatıldı.');
    }
    $git('error', 'Bilinmeyen işlem.');
} catch (InvalidArgumentException $e) {
    $git('error', 'SEBO\'ya yazılmadı: ' . $e->getMessage());
} catch (PDOException $e) {
    error_log('[sebo_stok_giris_kaydet] ' . $e->getMessage());
    $git('error', 'İşlem sırasında sunucu hatası oluştu.');
}
