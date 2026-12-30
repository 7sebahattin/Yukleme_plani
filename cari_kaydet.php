<?php
// =========================================================
// cari_kaydet.php — Cari İşlemler: TÜM yazmaların TEK ucu (yalnız POST; GET → 405).
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → şema kapısı → işleme göre cari_kapi → yalnız config/cari_core.php fonksiyonu.
// İşlemler (`islem`): kart_kaydet · kart_durum · kart_sil · hareket_ekle (tur=virman + hedef_id → virman) · virman_ekle · hareket_iptal ·
//                    tanim_kaydet · tanim_durum · tanim_sil.
// Yanıt: fetch (X-Requested-With: fetch ya da ajax=1) → JSON {ok, id, belge_no, hata, alanlar{ad:hata}, uyari, yonlendir, ...};
//        klasik form → set_flash + 303 `geri`'ye (YALNIZ ^cari_[a-z]+\.php(\?…)?$ yerel adres; aksi cari_kartlari.php — açık yönlendirme YOK).
// Her yazma cari_core'da audit_log_event'li. Hareket tablosuna bu dosya DOĞRUDAN yazmaz.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';
require_once __DIR__ . '/config/sebo_kart_yaz.php';   // v710: kaydedilen kart SEBO'ya da yazılır (kapalıyken hiçbir şey yapmaz)
require_once __DIR__ . '/config/stok_core.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';   // dövizli cari fiş / cari dekont SEBO'ya da yazılır, iptali de (kapalıyken hiçbir şey yapmaz)

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
cari_no_store();
$json = cari_json_mi();
if ($json) header('Content-Type: application/json; charset=utf-8');   // csrf_check başarısızlığı da JSON döner
csrf_check($_POST['csrf'] ?? null);
$pdo = db();
cari_sayfa_kapisi($pdo);

$islem = (string)($_POST['islem'] ?? '');
$uid   = (int)($auth_user['id'] ?? 0);
$geri  = cari_geri_guvenli($_POST['geri'] ?? '');
$P     = $_POST;
$yok   = ['ok' => false, 'hata' => 'Bilinmeyen işlem.'];
$id    = (int)($P['id'] ?? 0);

try {
    switch ($islem) {
        case 'kart_kaydet':
            cari_kapi($id > 0 ? 'edit' : 'create');
            if (isset($P['pasif_form'])) {
                $P['aktif'] = (!empty($P['pasif']) && (string)$P['pasif'] !== '0') ? '0' : '1';
            } else {
                $P['aktif'] = isset($P['aktif']) && (string)$P['aktif'] !== '0' ? '1' : '0';   // onay kutusu: gelmediyse pasif
            }
            if (array_key_exists('vtck_no', $P) && !array_key_exists('vergi_no', $P)) {
                $vtm = preg_replace('/\s+/', '', (string)$P['vtck_no']) ?? '';
                $mevcutKart = $id > 0 ? cari_kart_oku($pdo, $id) : null;
                if ($vtm === '') {
                    $P['vergi_no'] = '';
                    $P['tckn'] = '';
                } elseif (strlen($vtm) === 11 && cari_ek_hazir($pdo) && ($mevcutKart === null || (string)($mevcutKart['vergi_no'] ?? '') !== $vtm)) {
                    $P['tckn'] = $vtm;
                    $P['vergi_no'] = '';
                } else {
                    $P['vergi_no'] = $vtm;
                    $P['tckn'] = '';
                }
            }
            $once = sebo_kart_once($pdo, 'cari', $id);
            $s = cari_kart_kaydet($pdo, $P, $uid, $id > 0 ? $id : null);
            if (!empty($s['ok']) && (int)($s['id'] ?? 0) > 0 && !empty($P['sebo_ek_form'])) {
                $ekS = cari_sebo_ek_kaydet($pdo, (int)$s['id'], $P, $uid);
                if (empty($ekS['ok'])) {
                    $ekMsg = 'Cari kaydedildi, ek bilgiler kaydedilemedi: ' . (string)($ekS['hata'] ?? '');
                    $s['uyari'] = trim((string)($s['uyari'] ?? '')) !== '' ? $s['uyari'] . ' · ' . $ekMsg : $ekMsg;
                }
            }
            $s = sebo_kart_sonra($pdo, 'cari', $s, $once, $uid);
            if (!empty($s['ok']) && $id <= 0 && !str_contains($geri, 'id=')) $geri = 'cari_kartlari.php?id=' . (int)$s['id'];
            cari_cevap($s, $geri, $id > 0 ? 'Cari güncellendi' : 'Cari kaydedildi', $json);

        case 'kart_durum':
            cari_kapi('edit');
            $once = sebo_kart_once($pdo, 'cari', $id);
            $s = sebo_kart_sonra($pdo, 'cari', cari_kart_durum($pdo, $id, (string)($P['aktif'] ?? '') === '1', $uid), $once, $uid);
            cari_cevap($s, $geri, 'Cari güncellendi', $json);

        case 'kart_sil':
            cari_kapi('delete');
            $s = cari_kart_sil($pdo, $id, $uid);
            if (!empty($s['ok'])) $geri = 'cari_kartlari.php';
            cari_cevap($s, $geri, 'Cari silindi', $json);

        case 'hareket_ekle':
            cari_kapi('create');
            if ((string)($P['tur'] ?? '') === 'virman' && (int)($P['hedef_id'] ?? 0) > 0) {   // JS'siz yedek: tek modal → virman
                $P['kaynak_id'] = $P['kaynak_id'] ?? ($P['cari_id'] ?? 0);
                $s = cari_virman_ekle($pdo, $P, $uid);
            } else {
                $s = cari_hareket_ekle($pdo, $P, $uid);
            }
            $s = sebo_sg_sonra($pdo, $s, $uid, 'cari');
            cari_cevap($s, $geri, 'Kaydedildi', $json);

        case 'virman_ekle':
            cari_kapi('create');
            $P['kaynak_id'] = $P['kaynak_id'] ?? ($P['cari_id'] ?? 0);
            $s = sebo_sg_sonra($pdo, cari_virman_ekle($pdo, $P, $uid), $uid, 'cari');
            cari_cevap($s, $geri, 'Virman kaydedildi', $json);

        case 'hareket_iptal':
            cari_kapi('delete');
            $s = sebo_sg_iptal($pdo, $id, (string)($P['neden'] ?? ''), $uid, 'cari') ?? cari_hareket_iptal($pdo, $id, (string)($P['neden'] ?? ''), $uid);   // fiş SEBO'daysa önce orada iptal
            cari_cevap($s, $geri, 'Belge iptal edildi', $json);

        case 'tanim_kaydet':
            cari_kapi($id > 0 ? 'edit' : 'create');
            $s = cari_tanim_kaydet($pdo, (string)($P['tur'] ?? ''), (string)($P['ad'] ?? ''), (int)($P['sira'] ?? 0), $uid, $id > 0 ? $id : null);
            cari_cevap($s, $geri, $id > 0 ? 'Tanım güncellendi' : 'Tanım eklendi', $json);

        case 'tanim_durum':
            cari_kapi('edit');
            $s = cari_tanim_durum($pdo, $id, !empty($P['aktif']) && (string)$P['aktif'] !== '0', $uid);   // onay kutusu: gelmediyse pasif
            cari_cevap($s, $geri, 'Tanım güncellendi', $json);

        case 'tanim_sil':
            cari_kapi('delete');
            $s = cari_tanim_sil($pdo, $id, $uid);
            cari_cevap($s, $geri, 'Tanım silindi', $json);

        default:
            cari_cevap($yok, $geri, '', $json);
    }
} catch (PDOException $e) {
    error_log('[cari_kaydet] ' . $islem . ': ' . $e->getMessage());
    if ($json) http_response_code(500);
    cari_cevap(['ok' => false, 'hata' => 'İşlem sırasında sunucu hatası oluştu.'], $geri, '', $json);
}
