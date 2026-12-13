<?php
// =========================================================
// sebo_izleme_kaydet.php — SEBO İzleme (Faz 4): TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → sayfa kapısı → işlem kapısı (muhasebe.sebo_izleme.edit).
// İşlemler (`islem`): aciklama (farkı açıkla / güncelle / boş = kaldır) · uzlastir (SEBO'da silinen ↔ eşit durum düzeltmesi).
// SEBO'ya (Firebird) YAZMAZ. Hepsi audit yazar (çekirdekte).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_izleme_core.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
header('Cache-Control: no-store');
csrf_check($_POST['csrf'] ?? null);
if (!muhasebe_sayfa_can('sebo_izleme')) { forbidden(); }   // = sebo_izleme_can()
if (!sebo_izleme_yaz_can()) forbidden('SEBO İzleme düzenleme yetkiniz yok.');
$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);
$islem = (string)($_POST['islem'] ?? '');
$gun = sebo_izleme_donem($_POST['gun'] ?? 7);
$git = static function (string $tip, string $mesaj) use ($gun): never {
    set_flash($tip, $mesaj);
    header('Location: sebo_izleme.php?' . http_build_query(['gun' => $gun]), true, 303);
    exit;
};
if (!sebo_kopru_hazir($pdo) || !sebo_gonderim_hazir($pdo) || !sebo_palet_hazir($pdo)) $git('error', 'SEBO köprüsü tabloları kurulmamış (Şema Migrasyon › SEBO Köprüsü).');

try {
    switch ($islem) {
        case 'aciklama':
            $s = sebo_izleme_aciklama_kaydet($pdo, (int)($_POST['fis_id'] ?? 0), (string)($_POST['imza'] ?? ''), (string)($_POST['aciklama'] ?? ''), $uid);
            $git('success', ['eklendi' => 'Fark açıklandı.', 'guncellendi' => 'Açıklama güncellendi.', 'silindi' => 'Açıklama kaldırıldı.'][$s] ?? 'Kaydedildi.');

        case 'uzlastir':
            $r = sebo_izleme_uzlastir($pdo, $uid);
            $git('success', 'Uzlaştırma: SEBO\'da silindi işaretlenen ' . $r['silindi'] . ' · yeniden eşit ' . $r['geri'] . '.');

        default:
            $git('error', 'Bilinmeyen işlem.');
    }
} catch (InvalidArgumentException | RuntimeException | LogicException $e) {
    if ($e instanceof PDOException) {
        error_log('[sebo_izleme_kaydet] ' . $e->getMessage());
        $git('error', 'Veritabanı hatası (ayrıntı sunucu günlüğünde).');
    }
    $git('error', $e->getMessage());
}
