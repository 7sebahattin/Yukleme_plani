<?php
// =========================================================
// cari_logo_aktarim.php — Logo Aktarım (Logo Go Wings → Asya Fresh). YALNIZ GET; yazmalar cari_logo_kaydet.php'de.
//   ?sekme=yukle|cari|kasa|stok|bakiye|kontrol  ?onizle=1 (cari: plan, hiçbir şey yazmaz)  ?not=<kod>&sayfa=N (kontrol listesi)
// Kapı: muhasebe_sayfa_can('cari_logo_aktarim') (Roller; VARSAYILAN KAPALI, yönetici her zaman) → cari_kapi('read');
//       yükleme/aktarma düğmeleri logo_cari_can('yukle'|'aktar') ile çizilir. Tablolar yoksa kurulum notu (migrate.php › Logo Aktarım).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';
require_once __DIR__ . '/config/cari_ui.php';
require_once __DIR__ . '/config/logo_cari.php';
require_once __DIR__ . '/config/logo_aktarim_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('cari_logo_aktarim')) { forbidden(); }
cari_kapi('read');
cari_no_store();
$pdo = db();
cari_sayfa_kapisi($pdo);

$firma = (int)($_GET['firma'] ?? LOGO_FIRMA_VARSAYILAN);
$donem = (int)($_GET['donem'] ?? LOGO_DONEM_VARSAYILAN);
if ($firma < 1 || $firma > 999) $firma = LOGO_FIRMA_VARSAYILAN;
if ($donem < 2000 || $donem > 2100) $donem = LOGO_DONEM_VARSAYILAN;
$sekme = in_array($_GET['sekme'] ?? '', ['yukle', 'cari', 'kasa', 'stok', 'bakiye', 'kontrol'], true) ? (string)$_GET['sekme'] : 'yukle';
if ($sekme === 'kasa') require_once __DIR__ . '/config/logo_kasa.php';   // v632: 3. aşama (kasa_core'u yükler)
if ($sekme === 'stok') require_once __DIR__ . '/config/logo_stok.php';   // v632: 4. aşama (stok_core'u yükler)
if ($sekme === 'bakiye') require_once __DIR__ . '/config/logo_cari_bakiye.php';   // v633: 5. aşama (cari bakiyeleri + mutabakat)

render_header('Logo Aktarım');
cari_assets();
echo '<link rel="stylesheet" href="assets/logo_aktarim.css?v=' . h(APP_SURUM) . '">';
echo '<div class="logo-sayfa">';
render_flash();
echo logo_ui_baslik($firma, $donem);
if (!logo_aktarim_hazir($pdo)) {
    echo '<div class="card logo-kart"><h2>Kurulum gerekli</h2><p>Logo Aktarım tabloları kurulmamış. Yönetici: Şema Migrasyon › <b>Logo Aktarım</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#logo-aktarim">Şema Migrasyon › Logo Aktarım</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}
echo logo_ui_sekmeler($sekme, $firma, $donem);
if ($sekme === 'yukle') {
    app_session_start();
    $sonuclar = is_array($_SESSION['logo_aktarim_sonuc'] ?? null) ? $_SESSION['logo_aktarim_sonuc'] : [];
    unset($_SESSION['logo_aktarim_sonuc']);
    echo logo_ui_yukle_govde($pdo, $firma, $donem, logo_cari_can('yukle'), $sonuclar);
} elseif ($sekme === 'cari') {
    @set_time_limit(300);
    echo logo_ui_cari_govde($pdo, $firma, $donem, ($_GET['onizle'] ?? '') === '1', logo_cari_can('aktar'));
} elseif ($sekme === 'kasa') {
    echo logo_ui_kasa_govde($pdo, $firma, $donem, logo_kasa_can());
} elseif ($sekme === 'stok') {
    echo logo_ui_stok_govde($pdo, $firma, $donem, logo_stok_can());
} elseif ($sekme === 'bakiye') {
    @set_time_limit(300);
    echo logo_ui_bakiye_govde($pdo, $firma, $donem, logo_bakiye_can(), ($_GET['tumu'] ?? '') === '1');
} else {
    echo logo_ui_kontrol_govde($pdo, $firma, $donem, (string)($_GET['not'] ?? ''), max(1, (int)($_GET['sayfa'] ?? 1)));
}
echo '</div>';
echo '<script src="assets/logo_aktarim.js?v=' . h(APP_SURUM) . '" defer></script>';
render_footer();
