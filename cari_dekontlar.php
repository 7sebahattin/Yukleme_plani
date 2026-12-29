<?php
// =========================================================
// cari_dekontlar.php — Cari Dekontlar: pb×tür özet şeridi + süzgeç + liste + "+ Yeni" modalı. YALNIZ GET; yazmalar cari_kaydet.php'de.
//   ?bas= &bit= (varsayılan Bu yıl) &tur= &pb= &cari_q= &durum=gecerli|iptal|tumu &q= &s=<sayfa> &yeni=<tür>[&cari=<id>]
// Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → cari_kapi('read'); tablo yoksa şema uyarı kartı. Gövde config/cari_ui.php cari_hareket_sayfa_govde('dekont').
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';
require_once __DIR__ . '/config/xlsx_export.php';   // export_menu
require_once __DIR__ . '/config/cari_ui.php';
require_once __DIR__ . '/config/stok_core.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';   // SEBO durumu (kapalıyken hiçbir şey çizmez)
$auth_user = require_login();
if (!muhasebe_sayfa_can('cari_dekontlar')) { forbidden(); }
cari_kapi('read');
cari_no_store();
$pdo = db();
cari_sayfa_kapisi($pdo);

render_header('Cari Dekontlar');
cari_assets();
require __DIR__ . '/config/cari_pencere_css.php';
render_flash();
echo cari_hareket_sayfa_govde($pdo, 'dekont');
cari_scripts();
render_footer();
