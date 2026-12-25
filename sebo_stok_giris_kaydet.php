<?php
// =========================================================
// sebo_stok_giris_kaydet.php — Stok Giriş Fişleri ve Transfer Fişleri'ndeki SEBO durum satırının düğmeleri (yalnız POST; v712 · v714)
//   gonder = SEBO'da olmayan / yazılamamış fişi SEBO'ya yaz
//   tamam  = uyarıyı kapat
// Kapı: fişin türüne göre içerik izni ui.sebo.stok_giris / ui.sebo.transfer (VARSAYILAN KAPALI) + stok fişi kaydetme izni. İş kuralları config/sebo_stok_giris.php.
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
$pdo = db();
$id  = (int)($_POST['id'] ?? 0);
$f   = stok_hazir($pdo) ? stok_fis_ham($pdo, $id) : null;
$m   = sebo_sg_modul((string)($f['tur'] ?? 'giris')) ?? 'stok_giris';
if (!sebo_sg_can($m) || !stok_can('create')) forbidden('SEBO\'ya ' . SEBO_STOK_FIS[$m]['ad'] . ' yazma yetkiniz yok.');
$git = static function (string $tur, string $mesaj) use ($id, $m): never {
    set_flash($tur, $mesaj);
    header('Location: ' . SEBO_STOK_FIS[$m]['sayfa'] . '?id=' . $id, true, 303);
    exit;
};
try {
    if ($f === null || $f['tur'] !== SEBO_STOK_FIS[$m]['tur'] || !stok_fis_gorunur($f) || !sebo_sg_hazir($pdo, $m)) $git('error', 'Fiş bulunamadı.');
    switch ((string)($_POST['islem'] ?? '')) {
        case 'gonder':
            sebo_sg_gonder($pdo, $id, (int)($auth_user['id'] ?? 0));
            $git('success', 'Fiş SEBO\'ya yazılıyor; birkaç saniye içinde SEBO belge numarası görünür.');

        case 'sebo_hali':
            if (!stok_can('delete')) forbidden('Bu işlem için yetkiniz yok.');
            sebo_sg_sebo_hali($pdo, $m, $id);
            $yeni = stok_fis_guncel_id($pdo, stok_fis_ham($pdo, $id));
            set_flash('success', $yeni > 0 ? 'Fiş SEBO\'daki hâline döndü.' : 'Fiş birkaç saniye içinde SEBO\'daki hâline dönecek.');
            header('Location: ' . SEBO_STOK_FIS[$m]['sayfa'] . '?id=' . ($yeni ?: $id), true, 303);
            exit;

        case 'tamam':
            $bag = sebo_sg_bag($pdo, $m, $id);
            foreach ([-$id, (int)($bag['sebo_ref'] ?? 0)] as $hedef) sebo_duzeltme_goruldu($pdo, $m, $hedef, (int)($_POST['duzeltme'] ?? 0));
            $git('success', 'Uyarı kapatıldı.');
    }
    $git('error', 'Bilinmeyen işlem.');
} catch (InvalidArgumentException $e) {
    $git('error', 'SEBO\'ya yazılmadı: ' . $e->getMessage());
} catch (PDOException $e) {
    error_log('[sebo_stok_giris_kaydet] ' . $e->getMessage());
    $git('error', 'İşlem sırasında sunucu hatası oluştu.');
}
