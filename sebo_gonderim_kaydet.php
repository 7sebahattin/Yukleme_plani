<?php
// =========================================================
// sebo_gonderim_kaydet.php — SEBO Gönderim (Faz 3): TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → şema kapısı → sayfa kapısı → işleme göre kapı.
// İşlemler (`islem`):
//   kaydet  (id yok = create, id var = edit)  · sil (delete)       — sebo_gonderim_islem_can (muhasebe.sebo_gonderim.*)
//   gonder · geri_al · incelendi                                    — sebo_gonderim_gonder_can (ui.sebo.gonder)
//   ayar                                                            — sebo_gonderim_ayar_can (YALNIZ yönetici)
// SEBO'ya (Firebird) DOĞRUDAN yazmaz: "gönder" yalnız kuyruğa iş koyar; yazmayı köprü ajanı yapar. Hepsi audit yazar (çekirdekte).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';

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
if (!muhasebe_sayfa_can('sebo_gonderim')) { forbidden(); }   // = sebo_gonderim_can()
$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);
$islem = (string)($_POST['islem'] ?? '');
$id = (int)($_POST['id'] ?? 0);
$git = static function (string $tip, string $mesaj, array $p) : never {
    set_flash($tip, $mesaj);
    header('Location: sebo_gonderim.php?' . http_build_query($p), true, 303);
    exit;
};
$fisSayfa = static fn(int $i): array => $i > 0 ? ['sekme' => 'form', 'id' => $i] : ['sekme' => 'form'];
if (!sebo_kopru_hazir($pdo) || !sebo_gonderim_hazir($pdo)) $git('error', 'SEBO gönderim tabloları kurulmamış (Şema Migrasyon › SEBO Köprüsü).', ['sekme' => 'liste']);

try {
    switch ($islem) {
        case 'kaydet':
            if (!sebo_gonderim_islem_can($id > 0 ? 'edit' : 'create')) forbidden('SEBO Gönderim taslağı ' . ($id > 0 ? 'düzenleme' : 'ekleme') . ' yetkiniz yok.');
            $yeni = sebo_gonderim_fis_kaydet($pdo, $id, sebo_gonderim_girdi($_POST), $uid);
            $git('success', 'Taslak kaydedildi.', $fisSayfa($yeni));

        case 'sil':
            if (!sebo_gonderim_islem_can('delete')) forbidden('SEBO Gönderim taslağı silme yetkiniz yok.');
            sebo_gonderim_fis_sil($pdo, $id, $uid);
            $git('success', 'Taslak silindi.', ['sekme' => 'liste']);

        case 'gonder':
            if (!sebo_gonderim_gonder_can()) forbidden('SEBO\'ya gönderme yetkiniz yok.');
            $isId = sebo_gonderim_gonder($pdo, $id, $uid);
            $git('success', 'Gönderim kuyruğa alındı (iş #' . $isId . '). Köprü ajanı bir sonraki turunda SEBO\'ya yazacak.', $fisSayfa($id));

        case 'geri_al':
            if (!sebo_gonderim_gonder_can()) forbidden('SEBO\'ya gönderme yetkiniz yok.');
            sebo_gonderim_geri_al($pdo, $id, $uid);
            $git('success', 'Gönderim geri alındı; fiş taslakta.', $fisSayfa($id));

        case 'incelendi':
            if (!sebo_gonderim_gonder_can()) forbidden('SEBO\'ya gönderme yetkiniz yok.');
            $h = sebo_gonderim_incelendi($pdo, $id, $uid);
            $git('success', $h === SeboKayitDurumu::ESITLENDI ? 'Fiş eşitlendi olarak işaretlendi.' : 'Fiş taslağa alındı.', $fisSayfa($id));

        case 'ayar':
            if (!sebo_gonderim_ayar_can()) forbidden('Gönderim ayarlarını yalnız yönetici değiştirebilir.');
            $a = sebo_gonderim_ayar_kaydet($pdo, [
                'acik' => ($_POST['acik'] ?? '') === '1' ? '1' : '0', 'hedef_db' => (string)($_POST['hedef_db'] ?? ''),
                'user_act' => (string)($_POST['user_act'] ?? ''), 'belge_kapsam' => (string)($_POST['belge_kapsam'] ?? ''),
                'gunluk_sinir' => (string)($_POST['gunluk_sinir'] ?? '0'),
            ], $uid);
            $git('success', $a['acik'] === '1' ? 'Ayarlar kaydedildi: gönderim AÇIK (hedef ' . $a['hedef_db'] . ').' : 'Ayarlar kaydedildi: gönderim KAPALI.', ['sekme' => 'ayar']);

        default:
            $git('error', 'Bilinmeyen işlem.', ['sekme' => 'liste']);
    }
} catch (InvalidArgumentException | RuntimeException | LogicException $e) {
    if ($islem === 'kaydet' && !$e instanceof PDOException) {
        // Doğrulama hatasında kullanıcının yazdıkları kaybolmasın: form bir kez bu girdiyle yeniden doldurulur (sır yok).
        app_session_start();
        $g = array_intersect_key($_POST, array_flip(['tarih', 'parti_no', 'cari_id', 'palet_id', 'plt_dara', 'sube_id', 'aciklama', 'aciklama2', 'satir']));
        $_SESSION['sebo_gonderim_girdi'] = ['id' => $id, 'g' => $g];
    }
    if ($e instanceof PDOException) {
        error_log('[sebo_gonderim_kaydet] ' . $e->getMessage());
        $git('error', 'Veritabanı hatası (ayrıntı sunucu günlüğünde).', $islem === 'ayar' ? ['sekme' => 'ayar'] : $fisSayfa($id));
    }
    $git('error', $e->getMessage(), $islem === 'ayar' ? ['sekme' => 'ayar'] : ($islem === 'sil' ? $fisSayfa($id) : $fisSayfa($id)));
}
