<?php
// =========================================================
// cari_logo_kaydet.php — Logo Aktarım: TÜM yazmaların TEK ucu (yalnız POST; GET → 405). Klasik form → set_flash + 303.
// Sıra: yöntem → require_login → csrf_check (yazmadan ÖNCE) → şema kapısı → sayfa kapısı → işleme göre logo_cari_can.
// İşlemler (`islem`): yukle (XML/zip → hazırlık alanı; dosya diske KALICI yazılmaz) · cari_aktar (2. aşama: cari kartlar)
//   · kasa_aktar (3. aşama: banka hesapları + kasalar → kasa kartları; config/logo_kasa.php → kasa_kart_kaydet).
//   · stok_aktar (4. aşama: dönemde faturalarda kullanılan malzeme kartları → stok kartları; config/logo_stok.php → stok_kart_kaydet).
//   · bakiye_aktar (5. aşama: 31.08 devir + 01.09 sonrası Logo fiş satırları → cari hareketleri; config/logo_cari_bakiye.php → cari_hareket_ekle).
// Yazma YALNIZ config/logo_xml.php (logo_dosya_isle), config/logo_cari.php (→ cari_kart_kaydet), config/logo_kasa.php (→ kasa_kart_kaydet),
// config/logo_stok.php (→ stok_kart_kaydet) ve config/logo_cari_bakiye.php (→ cari_hareket_ekle / cari_kaynakli_iptal) ile.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
cari_no_store();
csrf_check($_POST['csrf'] ?? null);
$pdo = db();
cari_sayfa_kapisi($pdo);
if (!muhasebe_sayfa_can('cari_logo_aktarim')) { forbidden(); }
cari_kapi('read');
require_once __DIR__ . '/config/logo_cari.php';

$firma = (int)($_POST['firma'] ?? LOGO_FIRMA_VARSAYILAN);
$donem = (int)($_POST['donem'] ?? LOGO_DONEM_VARSAYILAN);
if ($firma < 1 || $firma > 999) $firma = LOGO_FIRMA_VARSAYILAN;
if ($donem < 2000 || $donem > 2100) $donem = LOGO_DONEM_VARSAYILAN;
$uid = (int)($auth_user['id'] ?? 0);
$git = static function (string $sekme, string $tip, string $mesaj) use ($firma, $donem): never {
    set_flash($tip, $mesaj);
    header('Location: cari_logo_aktarim.php?' . http_build_query(['sekme' => $sekme, 'firma' => $firma, 'donem' => $donem]), true, 303);
    exit;
};
if (!logo_aktarim_hazir($pdo)) $git('yukle', 'error', 'Logo Aktarım tabloları kurulmamış (Şema Migrasyon › Logo Aktarım).');
@set_time_limit(600);

switch ((string)($_POST['islem'] ?? '')) {
    case 'yukle':
        if (!logo_cari_can('yukle')) forbidden('Logo dosyası yükleme yetkiniz yok.');
        $F = $_FILES['dosya'] ?? null;
        if (!is_array($F) || !isset($F['name'])) $git('yukle', 'error', 'Dosya seçilmedi (ya da sunucu yükleme sınırı aşıldı).');
        $adlar = (array)$F['name']; $tmp = (array)$F['tmp_name']; $hata = (array)$F['error'];
        $sonuclar = [];
        foreach ($adlar as $i => $ad) {
            $ad = basename(str_replace('\\', '/', (string)$ad));
            if (!mb_check_encoding($ad, 'UTF-8')) $ad = 'dosya-' . ((int)$i + 1);
            $e = (int)($hata[$i] ?? UPLOAD_ERR_NO_FILE);
            if ($e === UPLOAD_ERR_NO_FILE) continue;
            if ($e !== UPLOAD_ERR_OK || !is_uploaded_file((string)($tmp[$i] ?? ''))) {
                $sonuclar[] = ['ok' => false, 'dosya' => $ad, 'tur_ad' => '', 'kodlama' => '', 'kayit' => 0, 'yeni' => 0, 'degisen' => 0, 'ayni' => 0,
                    'mesaj' => in_array($e, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Dosya sunucu sınırından büyük: zip ile yükleyin.' : 'Dosya yüklenemedi.'];
                continue;
            }
            foreach (logo_dosya_isle($pdo, (string)$tmp[$i], $ad, $firma, $donem, $uid) as $r) $sonuclar[] = $r;
        }
        if (!$sonuclar) $git('yukle', 'error', 'Dosya seçilmedi.');
        app_session_start();
        $_SESSION['logo_aktarim_sonuc'] = array_slice($sonuclar, 0, 80);
        $bad = count(array_filter($sonuclar, static fn(array $r): bool => empty($r['ok'])));
        $git('yukle', $bad ? 'error' : 'success', count($sonuclar) . ' dosya işlendi' . ($bad ? ', ' . $bad . ' dosyada sorun var.' : '.'));

    case 'cari_aktar':
        if (!logo_cari_can('aktar')) forbidden('Cari kartlara aktarma yetkiniz yok.');
        cari_kapi('create');
        if (!cari_ek_hazir($pdo)) $git('cari', 'error', 'Önce Şema Migrasyon › "Cari — Tipler · TCKN/Doğum tarihi · Hızlı ekleme" kartını çalıştırın.');
        $s = logo_cari_aktar($pdo, $firma, $donem, $uid);
        if (!empty($s['hatalar'])) $s['mesaj'] .= ' — ' . implode(' | ', array_slice($s['hatalar'], 0, 5));
        $git('cari', $s['ok'] ? 'success' : 'error', $s['mesaj']);

    case 'kasa_aktar':
        require_once __DIR__ . '/config/logo_kasa.php';
        if (!logo_kasa_can()) forbidden('Kasa kartlarına aktarma yetkiniz yok.');
        if (!kasa_hazir($pdo)) $git('kasa', 'error', 'Önce Şema Migrasyon › "Kasa" kartını çalıştırın.');
        $s = logo_kasa_aktar($pdo, $firma, $donem, $uid, array_map('strval', (array)($_POST['grup'] ?? [])), ($_POST['pasif'] ?? '') === '1');
        if (!empty($s['hatalar'])) $s['mesaj'] .= ' — ' . implode(' | ', array_slice($s['hatalar'], 0, 5));
        $git('kasa', $s['ok'] ? 'success' : 'error', $s['mesaj']);

    case 'stok_aktar':
        require_once __DIR__ . '/config/logo_stok.php';
        if (!logo_stok_can()) forbidden('Stok kartlarına aktarma yetkiniz yok.');
        if (!stok_hazir($pdo)) $git('stok', 'error', 'Önce Şema Migrasyon › "Stok (muhasebe)" kartını çalıştırın.');
        @set_time_limit(300);
        $s = logo_stok_aktar($pdo, $firma, $donem, $uid, array_map('strval', (array)($_POST['grup'] ?? [])));
        if (!empty($s['hatalar'])) $s['mesaj'] .= ' — ' . implode(' | ', array_slice($s['hatalar'], 0, 5));
        $git('stok', $s['ok'] ? 'success' : 'error', $s['mesaj']);

    case 'bakiye_aktar':
        require_once __DIR__ . '/config/logo_cari_bakiye.php';
        if (!logo_bakiye_can()) forbidden('Cari bakiyelerini aktarma yetkiniz yok.');
        if (($_POST['onay'] ?? '') !== '1') $git('bakiye', 'error', 'Aktarmadan önce onay kutusunu işaretleyin.');
        @set_time_limit(600);
        $s = logo_bakiye_aktar($pdo, $firma, $donem, $uid);
        if (!empty($s['hatalar'])) $s['mesaj'] .= ' — ' . implode(' | ', array_slice(array_unique($s['hatalar']), 0, 5));
        $git('bakiye', $s['ok'] ? 'success' : 'error', $s['mesaj']);

    default:
        $git('yukle', 'error', 'Bilinmeyen işlem.');
}
