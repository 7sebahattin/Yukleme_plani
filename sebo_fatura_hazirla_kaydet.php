<?php
// =========================================================
// sebo_fatura_hazirla_kaydet.php — İhracat ve Maliyet taslakları (v711; eski adı SEBO Fatura Hazırlama): TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → sayfa kapısı → şema kapısı → işleme göre kapı.
// İşlemler (`islem`):
//   olustur (create)                          — yüklemeden taslak hazırla; varsa yarım kalanı açar
//   duzelt (create + fatura + maliyet görme)           — SEBO'daki faturadan düzeltme taslağı aç (fatura_ref); varsa olanı açar
//   kaydet · yenile · fiyat_oner (edit)       — fire/fiyat/tutar; yüklemeden yeniden hesapla; maliyet fiyatlarını yeniden öner
//   sil (delete)
// Kapı: sfh_islem_can() = muhasebe.sebo_fatura_hazirla.{create,edit,delete} (VARSAYILAN KAPALI; yönetici her zaman).
// Dönüş: ihracat_maliyet.php (?taslak=N · ?sekme=yuklemeler · ?sekme=taslaklar · ?ref=N).
// YALNIZ yerel taslak tablolarına yazar; SEBO'ya ve aynaya YAZMAZ. Hepsi audit yazar (çekirdekte).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/ihracat_maliyet_core.php';
require_once __DIR__ . '/config/sebo_fatura_yaz.php';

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
    header('Location: ' . im_url($p), true, 303);
    exit;
};
if (!sfh_hazir($pdo)) $git('error', 'Fatura hazırlama tabloları kurulmamış (Şema Migrasyon › SEBO Köprüsü).', ['sekme' => 'taslaklar']);
$kapi = ['olustur' => 'create', 'duzelt' => 'create', 'kaydet' => 'edit', 'yenile' => 'edit', 'fiyat_oner' => 'edit', 'yukleme_ekle' => 'edit', 'yukleme_cikar' => 'edit', 'sil' => 'delete', 'sebo_gonder' => 'create', 'sebo_iptal' => 'delete'];
if (!isset($kapi[$islem])) $git('error', 'Bilinmeyen işlem.', ['sekme' => 'taslaklar']);
if (!sfh_islem_can($kapi[$islem])) {
    forbidden('SEBO fatura taslağı ' . match ($kapi[$islem]) { 'create' => 'hazırlama', 'edit' => 'düzenleme', default => 'silme' } . ' yetkiniz yok.');
}
if ($islem === 'duzelt' && (!im_fatura_can() || !sebo_fatura_maliyet_can())) { forbidden('İhracat faturalarını ve maliyetlerini görme yetkiniz yok.'); }   // taslak faturanın maliyetini kopyalar
$taslakSayfa = static fn(int $i): array => $i > 0 ? ['taslak' => $i] : ['sekme' => 'taslaklar'];
$faturaRef = (int)($_POST['fatura_ref'] ?? 0);
$ykRefler = array_slice(array_values(array_unique(array_filter(array_map(static fn(mixed $v): int => is_scalar($v) ? (int)$v : 0, (array)($_POST['yukleme_ref'] ?? [])), static fn(int $r): bool => $r > 0))), 0, 50);   // tek değer ya da yukleme_ref[]
if ($islem === 'sebo_gonder' || $islem === 'sebo_iptal') {
    if (!sfy_can()) { forbidden('SEBO\'ya fatura yazma yetkiniz yok.'); }
    if (!im_fatura_can() || !sebo_fatura_maliyet_can()) { forbidden('İhracat faturalarını ve maliyetlerini görme yetkiniz yok.'); }
}
if ($islem === 'sebo_gonder' && !sfh_islem_can('edit') && (int)(sfh_taslak_getir($pdo, $id)['taslak']['sebo_ref'] ?? 0) > 0) { forbidden('SEBO\'daki faturayı düzeltmek için düzenleme yetkisi gerekir.'); }

try {
    switch ($islem) {
        case 'olustur':
            if (count($ykRefler) > 1) {
                $yeni = sfh_taslak_olustur($pdo, $ykRefler, $uid);
                $git('success', count($ykRefler) . ' yüklemeyle tek fatura taslağı hazırlandı. Satış fiyatlarını ve fireyi girip kaydedin.', ['taslak' => $yeni]);
            }
            $ykRef = $ykRefler[0] ?? 0;
            $yarim = sfh_yukleme_taslak_id($pdo, $ykRef);
            if ($yarim === null) {
                try {
                    $yeni = sfh_taslak_olustur($pdo, $ykRef, $uid);
                } catch (InvalidArgumentException $e) {   // aynı anda iki kez basıldıysa ilk açılan
                    $yarim = sfh_yukleme_taslak_id($pdo, $ykRef);
                    if ($yarim === null) throw $e;
                }
            }
            if ($yarim !== null) $git('success', 'Bu yüklemenin yarım kalan faturası açıldı.', ['taslak' => $yarim]);
            $git('success', 'Fatura taslağı hazırlandı. Satış fiyatlarını ve fireyi girip kaydedin.', ['taslak' => $yeni]);

        case 'duzelt':
            $onceki = im_duzeltme_taslak_id($pdo, $faturaRef);
            $yeni = im_duzeltme_olustur($pdo, $faturaRef, $uid);
            $git('success', $onceki !== null ? 'Bu faturanın düzeltme taslağı zaten var; o açıldı.' : 'Düzeltme taslağı açıldı. Değerleri düzeltip kaydedin; SEBO\'daki fatura, “SEBO\'ya gönder” demeden değişmez.', ['taslak' => $yeni]);

        case 'kaydet':
            $damga = is_string($_POST['damga'] ?? null) ? trim($_POST['damga']) : '';
            sfh_taslak_kaydet($pdo, $id, $_POST, $uid, $damga);
            $git('success', 'Taslak kaydedildi.', $taslakSayfa($id));

        case 'yenile':
            sfh_taslak_yenile($pdo, $id, $uid);
            $git('success', 'Taslak araç yüklemesinden yeniden hesaplandı; fire ve elle girilen fiyatlar korundu.', $taslakSayfa($id));

        case 'fiyat_oner':
            sfh_taslak_yenile($pdo, $id, $uid, true);
            $git('success', 'Maliyet fiyatları yeniden önerildi.', $taslakSayfa($id));

        case 'yukleme_ekle':
            $say = sfh_taslak_yukleme_ekle($pdo, $id, $ykRefler, $uid);
            $git('success', $say > 0 ? $say . ' yükleme faturaya eklendi; miktarlar yeniden hesaplandı. Yeni satırların fiyatına bakın.' : 'Seçilen yükleme bu faturada zaten var.', $taslakSayfa($id));

        case 'yukleme_cikar':
            sfh_taslak_yukleme_cikar($pdo, $id, $ykRefler[0] ?? 0, $uid);
            $git('success', 'Yükleme faturadan çıkarıldı; miktarlar yeniden hesaplandı.', $taslakSayfa($id));

        case 'sebo_gonder':
            sfy_gonder($pdo, $id, $uid);
            $git('success', 'Fatura SEBO\'ya gönderiliyor. Köprü programı açıksa birkaç saniye sürer.', $taslakSayfa($id));

        case 'sebo_iptal':
            sfy_iptal($pdo, $faturaRef, $uid);
            $git('success', 'İptal SEBO\'ya gönderiliyor. Köprü programı açıksa birkaç saniye sürer.', ['ref' => $faturaRef]);

        case 'sil':
            sfh_taslak_sil($pdo, $id, $uid);
            $git('success', 'Taslak silindi.', ['sekme' => 'taslaklar']);
    }
} catch (SfhTaslakDegistiException $e) {
    app_session_start();
    $koru = array_merge(['tarih', 'dov_kuru', 'aciklama', 'fire', 'fiyat', 'tutar', 'tutar_elle', 'mfiyat', 'mtutar', 'mmiktar', 'mtutar_elle'], array_keys(SFH_EK_ALANLAR + SFH_EK2_ALANLAR));
    $_SESSION['sfh_girdi'] = [
        'id'      => $id,
        'degisti' => true,
        'mesaj'   => $e->getMessage(),
        'g'       => array_intersect_key($_POST, array_flip($koru)),
    ];
    $git('error', $e->getMessage(), $taslakSayfa($id));
} catch (InvalidArgumentException | RuntimeException | LogicException $e) {
    $hedef = match ($islem) { 'olustur' => ['sekme' => 'yuklemeler'], 'duzelt', 'sebo_iptal' => $faturaRef > 0 ? ['ref' => $faturaRef] : ['sekme' => 'taslaklar'], default => $taslakSayfa($id) };
    if ($e instanceof PDOException) {
        error_log('[sebo_fatura_hazirla_kaydet] ' . $e->getMessage());
        $git('error', 'Veritabanı hatası (ayrıntı sunucu günlüğünde).', $hedef);
    }
    if ($islem === 'kaydet') {
        // Doğrulama hatasında yazılanlar kaybolmasın: form bir kez bu girdiyle yeniden doldurulur.
        app_session_start();
        $koru = array_merge(['tarih', 'dov_kuru', 'aciklama', 'fire', 'fiyat', 'tutar', 'tutar_elle', 'mfiyat', 'mtutar', 'mmiktar', 'mtutar_elle'], array_keys(SFH_EK_ALANLAR + SFH_EK2_ALANLAR));
        $_SESSION['sfh_girdi'] = ['id' => $id, 'g' => array_intersect_key($_POST, array_flip($koru))];
    }
    $git('error', $e->getMessage(), $hedef);
}
