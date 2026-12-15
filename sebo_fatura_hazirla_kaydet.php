<?php
// =========================================================
// sebo_fatura_hazirla_kaydet.php — SEBO Fatura Hazırlama (adım 3): TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → sayfa kapısı → şema kapısı → işleme göre kapı.
// İşlemler (`islem`):
//   olustur (create)                          — yüklemeden taslak hazırla
//   kaydet · yenile · fiyat_oner (edit)       — fire/fiyat/tutar; yüklemeden yeniden hesapla; maliyet fiyatlarını yeniden öner
//   sil (delete)
// Kapı: sfh_islem_can() = muhasebe.sebo_fatura_hazirla.{create,edit,delete} (VARSAYILAN KAPALI; yönetici her zaman).
// YALNIZ yerel taslak tablolarına yazar; SEBO'ya ve aynaya YAZMAZ. Hepsi audit yazar (çekirdekte).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_fatura_hazirla_core.php';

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
if (!sfh_can()) { forbidden(); }
$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);
$islem = (string)($_POST['islem'] ?? '');
$id = (int)($_POST['id'] ?? 0);
$git = static function (string $tip, string $mesaj, array $p) : never {
    set_flash($tip, $mesaj);
    header('Location: sebo_fatura_hazirla.php' . ($p ? '?' . http_build_query($p) : ''), true, 303);
    exit;
};
if (!sfh_hazir($pdo)) $git('error', 'Fatura hazırlama tabloları kurulmamış (Şema Migrasyon › SEBO Köprüsü).', []);
$kapi = ['olustur' => 'create', 'kaydet' => 'edit', 'yenile' => 'edit', 'fiyat_oner' => 'edit', 'sil' => 'delete'];
if (!isset($kapi[$islem])) $git('error', 'Bilinmeyen işlem.', []);
if (!sfh_islem_can($kapi[$islem])) {
    forbidden('SEBO fatura taslağı ' . match ($kapi[$islem]) { 'create' => 'hazırlama', 'edit' => 'düzenleme', default => 'silme' } . ' yetkiniz yok.');
}
$taslakSayfa = static fn(int $i): array => $i > 0 ? ['id' => $i] : [];

try {
    switch ($islem) {
        case 'olustur':
            $yeni = sfh_taslak_olustur($pdo, (int)($_POST['yukleme_ref'] ?? 0), $uid);
            $git('success', 'Fatura taslağı hazırlandı. Satış fiyatlarını ve fireyi girip kaydedin.', ['id' => $yeni]);

        case 'kaydet':
            sfh_taslak_kaydet($pdo, $id, $_POST, $uid);
            $git('success', 'Taslak kaydedildi.', $taslakSayfa($id));

        case 'yenile':
            sfh_taslak_yenile($pdo, $id, $uid);
            $git('success', 'Taslak araç yüklemesinden yeniden hesaplandı; fire ve elle girilen fiyatlar korundu.', $taslakSayfa($id));

        case 'fiyat_oner':
            sfh_taslak_yenile($pdo, $id, $uid, true);
            $git('success', 'Maliyet fiyatları yeniden önerildi.', $taslakSayfa($id));

        case 'sil':
            sfh_taslak_sil($pdo, $id, $uid);
            $git('success', 'Taslak silindi.', []);
    }
} catch (InvalidArgumentException | RuntimeException | LogicException $e) {
    $hedef = $islem === 'olustur' ? ['sekme' => 'yuklemeler'] : $taslakSayfa($id);
    if ($e instanceof PDOException) {
        error_log('[sebo_fatura_hazirla_kaydet] ' . $e->getMessage());
        $git('error', 'Veritabanı hatası (ayrıntı sunucu günlüğünde).', $hedef);
    }
    if ($islem === 'kaydet') {
        // Doğrulama hatasında yazılanlar kaybolmasın: form bir kez bu girdiyle yeniden doldurulur.
        app_session_start();
        $_SESSION['sfh_girdi'] = ['id' => $id, 'g' => array_intersect_key($_POST, array_flip(['tarih', 'dov_kuru', 'aciklama', 'fire', 'fiyat', 'tutar', 'tutar_elle', 'mfiyat', 'mtutar', 'mmiktar', 'mtutar_elle']))];
    }
    $git('error', $e->getMessage(), $hedef);
}
