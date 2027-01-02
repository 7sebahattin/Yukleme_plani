<?php
// =========================================================
// sebo_fatura_hazirla_kaydet.php — İhracat ve Maliyet taslakları (v711; eski adı SEBO Fatura Hazırlama): TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → sayfa kapısı → şema kapısı → işleme göre kapı.
// İşlemler (`islem`):
//   olustur (create)                          — yüklemeden taslak hazırla; varsa yarım kalanı açar. fatura_ref ile: Çoğalt (im_taslak_cogalt)
//   duzelt (create + fatura + maliyet görme)           — SEBO'daki faturadan düzeltme taslağı aç (fatura_ref); varsa olanı açar
//   kaydet · yenile · fiyat_oner (edit)       — fire/fiyat/tutar; yüklemeden yeniden hesapla; maliyet fiyatlarını yeniden öner
//   kaydet, yazma açıksa faturayı SEBO'ya da yazar (sfy_kaydedince; v762: ayrı "gönder" işlemi yok). Yazılamazsa kayıt yine bizde durur.
//   sil (delete) · sebo_iptal (delete)        — SEBO'daki faturayı iptal
//   geri_al (create)                          — iptal edilmiş faturayı yeni belge numarasıyla yeniden kes (sfy_geri_al, v779)
// Kapı: sfh_islem_can() = muhasebe.sebo_fatura_hazirla.{create,edit,delete} (VARSAYILAN KAPALI; yönetici her zaman).
// Dönüş: ihracat_maliyet.php (?taslak=N · ?sekme=yuklemeler · ?sekme=taslaklar · ?ref=N).
// Yerel taslak tablolarına ve SEBO kuyruğuna yazar; aynaya YAZMAZ. Hepsi audit yazar (çekirdekte).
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
$kapi = ['olustur' => 'create', 'duzelt' => 'create', 'kaydet' => 'edit', 'yenile' => 'edit', 'fiyat_oner' => 'edit', 'yukleme_ekle' => 'edit', 'yukleme_cikar' => 'edit', 'sil' => 'delete', 'sebo_iptal' => 'delete', 'geri_al' => 'create'];
if (!isset($kapi[$islem])) $git('error', 'Bilinmeyen işlem.', ['sekme' => 'taslaklar']);
if (!sfh_islem_can($kapi[$islem])) {
    forbidden('SEBO fatura taslağı ' . match ($kapi[$islem]) { 'create' => 'hazırlama', 'edit' => 'düzenleme', default => 'silme' } . ' yetkiniz yok.');
}
if ($islem === 'duzelt' && (!im_fatura_can() || !sebo_fatura_maliyet_can())) { forbidden('İhracat faturalarını ve maliyetlerini görme yetkiniz yok.'); }   // taslak faturanın maliyetini kopyalar
$taslakSayfa = static fn(int $i): array => $i > 0 ? ['taslak' => $i] : ['sekme' => 'taslaklar'];
$faturaRef = (int)($_POST['fatura_ref'] ?? 0);
$ykRefler = array_slice(array_values(array_unique(array_filter(array_map(static fn(mixed $v): int => is_scalar($v) ? (int)$v : 0, (array)($_POST['yukleme_ref'] ?? [])), static fn(int $r): bool => $r > 0))), 0, 50);   // tek değer ya da yukleme_ref[]
if ($islem === 'sebo_iptal' || $islem === 'geri_al') {
    if (!sfy_can()) { forbidden('SEBO\'ya fatura yazma yetkiniz yok.'); }
    if (!im_fatura_can() || !sebo_fatura_maliyet_can()) { forbidden('İhracat faturalarını ve maliyetlerini görme yetkiniz yok.'); }
}

try {
    switch ($islem) {
        case 'olustur':
            $cogalt = $faturaRef > 0;   // Çoğalt: seçili faturanın bilgileri yeni faturaya taşınır
            if ($cogalt && !im_fatura_can()) { forbidden('İhracat faturalarını görme yetkiniz yok.'); }
            if ($cogalt && sebo_fatura_detay($pdo, $faturaRef) === null) throw new InvalidArgumentException('Çoğaltılacak fatura bulunamadı.');
            $acildi = static function (int $yeni) use ($pdo, $faturaRef, $uid, $git): never {
                $say = im_taslak_cogalt($pdo, $yeni, $faturaRef, $uid);
                $git('success', 'Fatura çoğaltıldı: ' . ($say > 0 ? 'gönderici, teslim bilgileri ve satış fiyatları' : 'gönderici ve teslim bilgileri') . ' geldi, miktarlar seçtiğiniz yüklemeden. Kontrol edip kaydedin.', ['taslak' => $yeni]);
            };
            if (count($ykRefler) > 1) {
                $yeni = sfh_taslak_olustur($pdo, $ykRefler, $uid);
                if ($cogalt) $acildi($yeni);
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
            if ($cogalt) $acildi($yeni);
            $git('success', 'Fatura taslağı hazırlandı. Satış fiyatlarını ve fireyi girip kaydedin.', ['taslak' => $yeni]);

        case 'duzelt':
            $onceki = im_duzeltme_taslak_id($pdo, $faturaRef);
            $yeni = im_duzeltme_olustur($pdo, $faturaRef, $uid);
            $git('success', $onceki !== null ? 'Bu faturanın düzeltme taslağı zaten var; o açıldı.' : 'Düzeltme taslağı açıldı. Değerleri düzeltip kaydedin; kesilmiş fatura siz kaydedene dek değişmez.', ['taslak' => $yeni]);

        case 'kaydet':
            $damga = is_string($_POST['damga'] ?? null) ? trim($_POST['damga']) : '';
            $yenilenen = sfh_taslak_kaydet($pdo, $id, $_POST, $uid, $damga);
            if ($yenilenen) {
                app_session_start();
                $_SESSION['sfh_yenilenen_fiyat'] = ['id' => $id, 'satirlar' => $yenilenen];
                $t = sfh_taslak_getir($pdo, $id);
                $yazilir = $t !== null && sfy_kaydet_can($pdo, $t['taslak']);
                $mesaj = 'Kaydedildi. Döviz değiştiği için satış fiyatı yenilendi.'
                    . ($yazilir ? ' Fiyatı kontrol edip yeniden Kaydet\'e basın; fatura o zaman SEBO\'ya yazılır.' : '');
                $git('success', $mesaj, $taslakSayfa($id));
            }
            $maliyetFarkOnay = ($_POST['maliyet_fark_onay'] ?? '') === '1';
            [$tip, $mesaj] = sfy_kaydedince($pdo, $id, $uid, $maliyetFarkOnay);
            $git($tip, $mesaj, $taslakSayfa($id));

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

        case 'sebo_iptal':
            if (($_POST['onay'] ?? '') !== '1') throw new InvalidArgumentException('Fatura iptal edilmedi: önce onaylamanız gerekir. Sayfayı yenileyip yeniden deneyin.');
            sfy_iptal($pdo, $faturaRef, $uid);
            $git('success', 'Fatura iptal ediliyor, birkaç saniye sürer.', ['ref' => $faturaRef]);

        case 'geri_al':
            if (($_POST['onay'] ?? '') !== '1') throw new InvalidArgumentException('Fatura geri alınmadı: önce onaylamanız gerekir. Sayfayı yenileyip yeniden deneyin.');
            [$tip, $mesaj, $hedef] = sfy_geri_al($pdo, $faturaRef, $uid);
            $git($tip, $mesaj, $hedef);

        case 'sil':
            sfh_taslak_sil($pdo, $id, $uid);
            $git('success', 'Taslak silindi.', ['sekme' => 'taslaklar']);
    }
} catch (SfhTaslakDegistiException $e) {
    app_session_start();
    $koru = array_merge(['tarih', 'dov_ref', 'dov_kuru', 'aciklama', 'fire', 'fiyat', 'tutar', 'tutar_elle', 'mfiyat', 'mtutar', 'mmiktar', 'mtutar_elle'], array_keys(SFH_EK_ALANLAR + SFH_EK2_ALANLAR));
    $_SESSION['sfh_girdi'] = [
        'id'      => $id,
        'degisti' => true,
        'mesaj'   => $e->getMessage(),
        'g'       => array_intersect_key($_POST, array_flip($koru)),
    ];
    $git('error', $e->getMessage(), $taslakSayfa($id));
} catch (InvalidArgumentException | RuntimeException | LogicException $e) {
    $hedef = match ($islem) { 'olustur' => ['sekme' => 'yuklemeler'], 'duzelt', 'sebo_iptal', 'geri_al' => $faturaRef > 0 ? ['ref' => $faturaRef] : ['sekme' => 'taslaklar'], default => $taslakSayfa($id) };
    if ($e instanceof PDOException) {
        error_log('[sebo_fatura_hazirla_kaydet] ' . $e->getMessage());
        $git('error', 'Veritabanı hatası (ayrıntı sunucu günlüğünde).', $hedef);
    }
    if ($islem === 'kaydet') {
        // Doğrulama hatasında yazılanlar kaybolmasın: form bir kez bu girdiyle yeniden doldurulur.
        app_session_start();
        $koru = array_merge(['tarih', 'dov_ref', 'dov_kuru', 'aciklama', 'fire', 'fiyat', 'tutar', 'tutar_elle', 'mfiyat', 'mtutar', 'mmiktar', 'mtutar_elle'], array_keys(SFH_EK_ALANLAR + SFH_EK2_ALANLAR));
        $_SESSION['sfh_girdi'] = ['id' => $id, 'g' => array_intersect_key($_POST, array_flip($koru))];
    }
    $git('error', $e->getMessage(), $hedef);
}
