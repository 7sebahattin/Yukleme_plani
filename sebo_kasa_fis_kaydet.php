<?php
// =========================================================
// sebo_kasa_fis_kaydet.php — Kasa Fişleri'ndeki SEBO durum satırının düğmeleri (yalnız POST; v719)
//   gonder = SEBO'da olmayan / yazılamamış fişi SEBO'ya yaz · tamam = uyarıyı kapat
// Kapı: içerik izni ui.sebo.kasa (VARSAYILAN KAPALI) + kasa hareketi kaydetme izni. İş kuralları config/sebo_stok_giris.php + config/sebo_kasa_fis.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kasa_core.php';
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
if (!sebo_sg_can('kasa') || !kasa_can('create')) forbidden('SEBO\'ya kasa fişi yazma yetkiniz yok.');
$pdo = db();
$id  = (int)($_POST['id'] ?? 0);
$git = static function (string $tur, string $mesaj) use ($id): never {
    set_flash($tur, $mesaj);
    header('Location: kasa_fisleri.php?id=' . $id, true, 303);
    exit;
};
try {
    $f = sebo_sg_hazir($pdo, 'kasa') ? sebo_kf_oku($pdo, $id) : null;
    if ($f === null || !sebo_kf_gorunur($pdo, $f)) $git('error', 'Hareket bulunamadı.');
    $id = (int)$f['id'];
    switch ((string)($_POST['islem'] ?? '')) {
        case 'gonder':
            sebo_sg_gonder($pdo, $id, (int)($auth_user['id'] ?? 0), 'kasa');
            $git('success', 'Fiş SEBO\'ya yazılıyor; birkaç saniye içinde SEBO belge numarası görünür.');

        case 'tamam':
            $bag = sebo_sg_bag($pdo, 'kasa', $id);
            foreach ([-$id, (int)($bag['sebo_ref'] ?? 0)] as $hedef) sebo_duzeltme_goruldu($pdo, 'kasa', $hedef, (int)($_POST['duzeltme'] ?? 0));
            $git('success', 'Uyarı kapatıldı.');
    }
    $git('error', 'Bilinmeyen işlem.');
} catch (InvalidArgumentException $e) {
    $git('error', 'SEBO\'ya yazılmadı: ' . $e->getMessage());
} catch (PDOException $e) {
    error_log('[sebo_kasa_fis_kaydet] ' . $e->getMessage());
    $git('error', 'İşlem sırasında sunucu hatası oluştu.');
}
