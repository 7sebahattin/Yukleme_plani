<?php
// =========================================================
// sebo_gonderim_kaydet.php — SEBO Gönderim (Faz 3): TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → şema kapısı → sayfa kapısı → işleme göre kapı.
// İşlemler (`islem`):
//   kaydet  (id yok = create, id var = edit)  · sil (delete)       — sebo_gonderim_islem_can (muhasebe.sebo_gonderim.*)
//   gonder · geri_al · incelendi                                    — sebo_gonderim_gonder_can (ui.sebo.gonder)
//   yk_kaydet (id yok = create, id var = edit) · yk_sil (delete)  — araç yükleme taslağı, aynı kapı (sebo_gonderim_islem_can)
//   yk_gonder · yk_geri_al · yk_incelendi                           — sebo_yukleme_gonder_can (ui.sebo.yukleme_gonder)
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
$ykSayfa = static fn(int $i): array => $i > 0 ? ['sekme' => 'yukleme_form', 'id' => $i] : ['sekme' => 'yukleme_form'];
$yk = str_starts_with($islem, 'yk_');
if ($yk && !sebo_yukleme_gonderim_hazir($pdo)) $git('error', 'Araç yükleme gönderim tabloları kurulmamış (Şema Migrasyon › SEBO Köprüsü).', ['sekme' => 'liste']);
if (!sebo_kopru_hazir($pdo) || !sebo_gonderim_hazir($pdo)) $git('error', 'SEBO gönderim tabloları kurulmamış (Şema Migrasyon › SEBO Köprüsü).', ['sekme' => 'liste']);

try {
    switch ($islem) {
        case 'kaydet':
            if (!sebo_gonderim_islem_can($id > 0 ? 'edit' : 'create')) forbidden('SEBO Gönderim taslağı ' . ($id > 0 ? 'düzenleme' : 'ekleme') . ' yetkiniz yok.');
            if (sebo_py_kayit($pdo, $id) !== null) throw new InvalidArgumentException('Bu fiş Palet Fişleri\'nde açıldı; oradan düzeltin, değişiklik SEBO\'ya kendiliğinden gider.');
            $yeni = sebo_gonderim_fis_kaydet($pdo, $id, sebo_gonderim_girdi($_POST), $uid);
            $git('success', 'Taslak kaydedildi.', $fisSayfa($yeni));

        case 'sil':
            if (!sebo_gonderim_islem_can('delete')) forbidden('SEBO Gönderim taslağı silme yetkiniz yok.');
            if (sebo_py_kayit($pdo, $id) !== null) throw new InvalidArgumentException('Bu fiş Palet Fişleri\'nde açıldı; oradan silin.');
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

        case 'yk_kaydet':
            if (!sebo_gonderim_islem_can($id > 0 ? 'edit' : 'create')) forbidden('Araç yükleme taslağı ' . ($id > 0 ? 'düzenleme' : 'ekleme') . ' yetkiniz yok.');
            if (sebo_yn_kayit($pdo, $id) !== null) throw new InvalidArgumentException('Bu yükleme Yükleme Planları\'nda açıldı; oradan düzenleyin, değişiklik SEBO\'ya kendiliğinden gider.');
            $yeni = sebo_yukleme_gonderim_kaydet($pdo, $id, sebo_yukleme_gonderim_girdi($_POST), $uid);
            $git('success', 'Araç yükleme taslağı kaydedildi.', $ykSayfa($yeni));

        case 'yk_sil':
            if (!sebo_gonderim_islem_can('delete')) forbidden('Araç yükleme taslağı silme yetkiniz yok.');
            if (sebo_yn_kayit($pdo, $id) !== null) throw new InvalidArgumentException('Bu yükleme Yükleme Planları\'nda açıldı; oradan silin.');
            sebo_yukleme_gonderim_sil($pdo, $id, $uid);
            $git('success', 'Araç yükleme taslağı silindi.', ['sekme' => 'yukleme']);

        case 'yk_gonder':
            if (!sebo_yukleme_gonder_can()) forbidden('Araç yüklemesini SEBO\'ya gönderme yetkiniz yok.');
            $isId = sebo_yukleme_gonderim_gonder($pdo, $id, $uid);
            $git('success', 'Araç yüklemesi kuyruğa alındı (iş #' . $isId . '). Köprü ajanı (1.5.0+) bir sonraki turunda SEBO\'ya yazacak.', $ykSayfa($id));

        case 'yk_geri_al':
            if (!sebo_yukleme_gonder_can()) forbidden('Araç yüklemesini SEBO\'ya gönderme yetkiniz yok.');
            sebo_gonderim_geri_al($pdo, $id, $uid, SEBO_GONDERIM_MODUL_YUKLEME);
            $git('success', 'Gönderim geri alındı; yükleme taslakta.', $ykSayfa($id));

        case 'yk_incelendi':
            if (!sebo_yukleme_gonder_can()) forbidden('Araç yüklemesini SEBO\'ya gönderme yetkiniz yok.');
            $h = sebo_gonderim_incelendi($pdo, $id, $uid, SEBO_GONDERIM_MODUL_YUKLEME);
            $git('success', $h === SeboKayitDurumu::ESITLENDI ? 'Yükleme eşitlendi olarak işaretlendi.' : 'Yükleme taslağa alındı.', $ykSayfa($id));

        case 'ayar':
            if (!sebo_gonderim_ayar_can()) forbidden('Gönderim ayarlarını yalnız yönetici değiştirebilir.');
            sebo_oto_cekirdekleri_yukle();
            $a = sebo_gonderim_ayar_kaydet($pdo, [
                'acik' => ($_POST['acik'] ?? '') === '1' ? '1' : '0',
                ...(sebo_yukleme_gonderim_hazir($pdo) ? ['yukleme_acik' => ($_POST['yukleme_acik'] ?? '') === '1' ? '1' : '0'] : []),
                ...(sebo_duzeltme_hazir($pdo) ? ['duzeltme_acik' => ($_POST['duzeltme_acik'] ?? '') === '1' ? '1' : '0'] : []),
                ...(sebo_duzeltme_hazir($pdo) ? ['kart_oto' => ($_POST['kart_oto'] ?? '') === '1' ? '1' : '0'] : []),
                ...(sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo) ? ['stok_giris_oto' => ($_POST['stok_giris_oto'] ?? '') === '1' ? '1' : '0', 'stok_giris_bas' => (string)($_POST['stok_giris_bas'] ?? '')] : []),
                ...(sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_transfer_bag') ? ['transfer_oto' => ($_POST['transfer_oto'] ?? '') === '1' ? '1' : '0', 'transfer_bas' => (string)($_POST['transfer_bas'] ?? '')] : []),
                ...(sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_dovizli_bag') ? ['dovizli_oto' => ($_POST['dovizli_oto'] ?? '') === '1' ? '1' : '0', 'dovizli_bas' => (string)($_POST['dovizli_bas'] ?? '')] : []),
                ...(sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_dekont_bag') ? ['dekont_oto' => ($_POST['dekont_oto'] ?? '') === '1' ? '1' : '0', 'dekont_bas' => (string)($_POST['dekont_bas'] ?? '')] : []),
                ...(sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_alis_fatura_bag') ? ['alis_fatura_oto' => ($_POST['alis_fatura_oto'] ?? '') === '1' ? '1' : '0', 'alis_fatura_bas' => (string)($_POST['alis_fatura_bas'] ?? '')] : []),
                ...(sebo_duzeltme_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_satis_fatura_bag') ? ['satis_fatura_oto' => ($_POST['satis_fatura_oto'] ?? '') === '1' ? '1' : '0', 'satis_fatura_bas' => (string)($_POST['satis_fatura_bas'] ?? '')] : []),
                ...(stok_giris_sebo_bag_hazir($pdo, true, 'sebo_cek_bag') ? ['cek_oto' => ($_POST['cek_oto'] ?? '') === '1' ? '1' : '0', 'cek_bas' => (string)($_POST['cek_bas'] ?? '')] : []),
                ...(sebo_duzeltme_hazir($pdo) ? ['ihracat_fatura_oto' => ($_POST['ihracat_fatura_oto'] ?? '') === '1' ? '1' : '0'] : []),
                ...(sebo_py_hazir($pdo) ? ['palet_oto' => ($_POST['palet_oto'] ?? '') === '1' ? '1' : '0'] : []),
                ...(sebo_yn_hazir($pdo) ? ['yukleme_oto' => ($_POST['yukleme_oto'] ?? '') === '1' ? '1' : '0'] : []),
                'hedef_db' => (string)($_POST['hedef_db'] ?? ''),
                'user_act' => (string)($_POST['user_act'] ?? ''), 'belge_kapsam' => (string)($_POST['belge_kapsam'] ?? ''),
                ...(sebo_kf_hazir($pdo) ? ['kasa_oto' => ($_POST['kasa_oto'] ?? '') === '1' ? '1' : '0', 'kasa_bas' => (string)($_POST['kasa_bas'] ?? ''), 'kasa_esleme' => $_POST['kasa_esleme'] ?? []] : []),
                ...(sebo_kf_hazir($pdo) && isset($_POST['kasa_tip']) ? ['kasa_tip' => (string)$_POST['kasa_tip']] : []),
                'gunluk_sinir' => (string)($_POST['gunluk_sinir'] ?? '0'),
            ], $uid);
            $git('success', 'Ayarlar kaydedildi: palet fişi gönderimi ' . ($a['acik'] === '1' ? 'AÇIK' : 'KAPALI') . ', araç yükleme gönderimi ' . ($a['yukleme_acik'] === '1' ? 'AÇIK' : 'KAPALI') . ', kayıt düzeltme ' . ($a['duzeltme_acik'] === '1' ? 'AÇIK' : 'KAPALI')
                . ($a['hedef_db'] !== '' ? ' (hedef ' . $a['hedef_db'] . ')' : '') . '.', ['sekme' => 'ayar']);

        default:
            $git('error', 'Bilinmeyen işlem.', ['sekme' => 'liste']);
    }
} catch (InvalidArgumentException | RuntimeException | LogicException $e) {
    if ($islem === 'yk_kaydet' && !$e instanceof PDOException) {
        app_session_start();
        $g = array_intersect_key($_POST, array_flip(['tarih', 'parti_no', 'cari_id', 'nakliyatci_id', 'plaka', 'dorse', 'sofor', 'aciklama', 'aciklama2', 'depo_id', 'sube_id', 'palet']));
        $_SESSION['sebo_yukleme_girdi'] = ['id' => $id, 'g' => $g];
    }
    if ($islem === 'kaydet' && !$e instanceof PDOException) {
        // Doğrulama hatasında kullanıcının yazdıkları kaybolmasın: form bir kez bu girdiyle yeniden doldurulur (sır yok).
        app_session_start();
        $g = array_intersect_key($_POST, array_flip(['tarih', 'parti_no', 'cari_id', 'palet_id', 'plt_dara', 'sube_id', 'aciklama', 'aciklama2', 'satir']));
        $_SESSION['sebo_gonderim_girdi'] = ['id' => $id, 'g' => $g];
    }
    if ($e instanceof PDOException) {
        error_log('[sebo_gonderim_kaydet] ' . $e->getMessage());
        $git('error', 'Veritabanı hatası (ayrıntı sunucu günlüğünde).', $islem === 'ayar' ? ['sekme' => 'ayar'] : ($yk ? $ykSayfa($id) : $fisSayfa($id)));
    }
    $git('error', $e->getMessage(), $islem === 'ayar' ? ['sekme' => 'ayar'] : ($yk ? $ykSayfa($id) : $fisSayfa($id)));
}
