<?php
// =========================================================
// stok_kaydet.php — Stok (muhasebe): TÜM yazmaların TEK ucu (yalnız POST; GET → 405). cari_kaydet.php aynası.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → şema kapısı → işleme göre stok_kapi → yalnız config/stok_core.php fonksiyonu.
// İşlemler (`islem`): kart_kaydet · kart_durum · kart_sil · tanim_kaydet · tanim_durum · tanim_sil · fis_kaydet (write) · fis_iptal (delete).
//   fis_kaydet: satırlar paralel dizilerle (kart_id[] kart_ara[] miktar[] birim[] birim_fiyat[] kdv_orani[] lot[] yon[]); 409 yetersiz_stok → eksiye_izin=1 ile yeniden.
// Yanıt: fetch (X-Requested-With: fetch ya da ajax=1) → JSON {ok, id, fis_no, hata, alanlar{ad:hata}, uyari, yonlendir, kod, ...};
//        klasik form → set_flash + 303 `geri`'ye (YALNIZ ^(stok_[a-z_]+|transfer_fisleri)\.php(\?…)?$ yerel adres; aksi stok_kartlari.php).
// Her yazma stok_core'da audit_log_event'li. Defter tablosuna bu dosya DOĞRUDAN yazmaz.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/stok_core.php';
require_once __DIR__ . '/config/sebo_kart_yaz.php';   // v710: kaydedilen kart SEBO'ya da yazılır (kapalıyken hiçbir şey yapmaz)
require_once __DIR__ . '/config/sebo_stok_giris.php';   // v712: stok giriş fişi SEBO ile eşit tutulur (kapalıyken hiçbir şey yapmaz)
require_once __DIR__ . '/config/stok_giris_kayit.php';  // stok giriş ek alanları + ikinci Sil (listeden kaldırma)
require_once __DIR__ . '/config/kullanici_tercih.php';  // liste sütun düzeni (stok_giris_fisleri.tablo)

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
stok_no_store();
$json = stok_json_mi();
if ($json) header('Content-Type: application/json; charset=utf-8');   // csrf_check başarısızlığı da JSON döner
csrf_check($_POST['csrf'] ?? null);
$pdo = db();
stok_sayfa_kapisi($pdo);

$islem = (string)($_POST['islem'] ?? '');
$uid   = (int)($auth_user['id'] ?? 0);
$geri  = stok_geri_guvenli($_POST['geri'] ?? '');
$P     = $_POST;
$yok   = ['ok' => false, 'hata' => 'Bilinmeyen işlem.'];
$id    = (int)($P['id'] ?? 0);

try {
    switch ($islem) {
        case 'kart_kaydet':
            stok_kapi($id > 0 ? 'edit' : 'create');
            $P['aktif'] = isset($P['aktif']) && (string)$P['aktif'] !== '0' ? '1' : '0';   // onay kutusu: gelmediyse pasif
            $once = sebo_kart_once($pdo, 'stok', $id);
            $s = sebo_kart_sonra($pdo, 'stok', stok_kart_kaydet($pdo, $P, $uid, $id > 0 ? $id : null), $once, $uid);
            if (!empty($s['ok']) && $id <= 0 && !str_contains($geri, 'id=')) $geri = 'stok_kartlari.php?id=' . (int)$s['id'];
            stok_cevap($s, $geri, $id > 0 ? 'Stok kartı güncellendi' : 'Stok kartı kaydedildi', $json);

        case 'kart_durum':
            stok_kapi('edit');
            $once = sebo_kart_once($pdo, 'stok', $id);
            $s = sebo_kart_sonra($pdo, 'stok', stok_kart_durum($pdo, $id, (string)($P['aktif'] ?? '') === '1', $uid), $once, $uid);
            stok_cevap($s, $geri, 'Stok kartı güncellendi', $json);

        case 'kart_sil':
            stok_kapi('delete');
            $s = stok_kart_sil($pdo, $id, $uid);
            if (!empty($s['ok'])) $geri = 'stok_kartlari.php';
            stok_cevap($s, $geri, 'Stok kartı silindi', $json);

        case 'tanim_kaydet':
            stok_kapi($id > 0 ? 'edit' : 'create');
            $s = stok_tanim_kaydet($pdo, (string)($P['tur'] ?? ''), (string)($P['ad'] ?? ''), (int)($P['sira'] ?? 0), $uid, $id > 0 ? $id : null);
            stok_cevap($s, $geri, $id > 0 ? 'Tanım güncellendi' : 'Tanım eklendi', $json);

        case 'tanim_durum':
            stok_kapi('edit');
            $s = stok_tanim_durum($pdo, $id, !empty($P['aktif']) && (string)$P['aktif'] !== '0', $uid);   // onay kutusu: gelmediyse pasif
            stok_cevap($s, $geri, 'Tanım güncellendi', $json);

        case 'tanim_sil':
            stok_kapi('delete');
            $s = stok_tanim_sil($pdo, $id, $uid);
            stok_cevap($s, $geri, 'Tanım silindi', $json);

        case 'fis_kaydet':
            stok_kapi('create');
            $s = stok_fis_kaydet($pdo, $P, $uid);
            $s = sebo_sg_sonra($pdo, $s, $uid);
            $ekHata = false;
            if (!empty($s['ok']) && empty($s['tekrar']) && (string)($P['tur'] ?? '') === 'giris') {
                try {
                    stok_giris_kayit_sonra($pdo, (int)$s['id'], $P, $uid);
                } catch (Throwable $e) {
                    error_log('[stok_kaydet] ek_kayit: ' . $e->getMessage());
                    $ekHata = true;
                }
            }
            $turSayfa = stok_fis_turleri()[(string)($P['tur'] ?? '')]['sayfa'] ?? 'stok_giris_fisleri.php';
            if (!empty($s['ok'])) $geri = $turSayfa . '?id=' . (int)$s['id'];
            if ($ekHata) $s['mesaj'] = 'Fiş kaydedildi, ek bilgiler kaydedilemedi';
            stok_cevap($s, $geri, !empty($s['tekrar']) ? 'Fiş zaten kaydedilmişti' : ($ekHata ? 'Fiş kaydedildi, ek bilgiler kaydedilemedi' : 'Fiş kaydedildi'), $json);

        case 'fis_duzelt':
            stok_kapi('create');
            stok_kapi('delete');
            $s = sebo_sg_duzelt($pdo, $id, $P, $uid);
            $ekHata = false;
            if (!empty($s['ok']) && (string)($P['tur'] ?? '') === 'giris') {
                try {
                    stok_giris_kayit_sonra($pdo, (int)$s['id'], $P, $uid, $id);
                } catch (Throwable $e) {
                    error_log('[stok_kaydet] ek_kayit_duzelt: ' . $e->getMessage());
                    $ekHata = true;
                }
            }
            $turSayfa = stok_fis_turleri()[(string)($P['tur'] ?? '')]['sayfa'] ?? 'stok_giris_fisleri.php';
            if (!empty($s['ok'])) $geri = $turSayfa . '?id=' . (int)$s['id'];
            if ($ekHata) $s['mesaj'] = 'Fiş kaydedildi, ek bilgiler kaydedilemedi';
            stok_cevap($s, $geri, $ekHata ? 'Fiş kaydedildi, ek bilgiler kaydedilemedi' : 'Fiş güncellendi', $json);

        case 'fis_iptal':
            stok_kapi('delete');
            if ((string)($P['adim'] ?? '') === 'kaldir') {
                $s = stok_giris_kaldir($pdo, $id, $uid);
            } else {
                $s = sebo_sg_iptal($pdo, $id, (string)($P['neden'] ?? ''), $uid) ?? stok_fis_iptal($pdo, $id, (string)($P['neden'] ?? ''), $uid);   // fiş SEBO'daysa önce orada iptal
            }
            stok_cevap($s, $geri, $s['mesaj'] ?? 'Fiş iptal edildi', $json);

        case 'tercih_kaydet':
            stok_kapi('read');
            $an = (string)($P['anahtar'] ?? '');
            $s = in_array($an, ['stok_giris_fisleri.tablo'], true) && kt_hazir($pdo) && kt_yaz($pdo, $uid, $an, json_decode((string)($P['deger'] ?? ''), true))
                ? ['ok' => true, 'hata' => null] : ['ok' => false, 'hata' => 'Tercih kaydedilemedi.'];
            stok_cevap($s, $geri, 'Düzen kaydedildi', $json);

        default:
            stok_cevap($yok, $geri, '', $json);
    }
} catch (PDOException $e) {
    error_log('[stok_kaydet] ' . $islem . ': ' . $e->getMessage());
    if ($json) http_response_code(500);
    stok_cevap(['ok' => false, 'hata' => 'İşlem sırasında sunucu hatası oluştu.'], $geri, '', $json);
}
