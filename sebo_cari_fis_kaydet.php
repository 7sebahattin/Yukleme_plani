<?php
// =========================================================
// sebo_cari_fis_kaydet.php — Cari Fişler / Cari Dekontlar'daki SEBO durum satırının düğmeleri (yalnız POST)
//   gonder = SEBO'da olmayan / yazılamamış fişi SEBO'ya yaz · tamam = uyarıyı kapat
// Kapı: içerik izni ui.sebo.dovizli / ui.sebo.dekont (VARSAYILAN KAPALI) + cari fişi kaydetme izni. İş kuralları config/sebo_stok_giris.php + config/sebo_cari_fis.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';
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
$pdo  = db();
$id   = (int)($_POST['id'] ?? 0);
$geri = cari_geri_guvenli($_POST['geri'] ?? '');
$git  = static function (string $tur, string $mesaj) use ($geri): never {
    set_flash($tur, $mesaj);
    header('Location: ' . $geri, true, 303);
    exit;
};
try {
    $f = sebo_cf_oku($pdo, $id);
    $m = $f === null ? null : sebo_sg_fis_modul($f);
    if ($m === null || !sebo_sg_hazir($pdo, $m)) $git('error', 'Fiş bulunamadı.');
    if (!sebo_sg_can($m) || !cari_can('create')) forbidden('SEBO\'ya cari fişi yazma yetkiniz yok.');
    switch ((string)($_POST['islem'] ?? '')) {
        case 'gonder':
            sebo_sg_gonder($pdo, $id, (int)($auth_user['id'] ?? 0), 'cari');
            $git('success', 'Fiş SEBO\'ya yazılıyor; birkaç saniye içinde SEBO belge numarası görünür.');

        case 'tamam':
            $bag = sebo_sg_bag($pdo, $m, $id);
            foreach ([-$id, (int)($bag['sebo_ref'] ?? 0)] as $hedef) sebo_duzeltme_goruldu($pdo, $m, $hedef, (int)($_POST['duzeltme'] ?? 0));
            $git('success', 'Uyarı kapatıldı.');
    }
    $git('error', 'Bilinmeyen işlem.');
} catch (InvalidArgumentException $e) {
    $git('error', 'SEBO\'ya yazılmadı: ' . $e->getMessage());
} catch (PDOException $e) {
    error_log('[sebo_cari_fis_kaydet] ' . $e->getMessage());
    $git('error', 'İşlem sırasında sunucu hatası oluştu.');
}
