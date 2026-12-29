<?php
// =========================================================
// ihracat_tanimlari.php — "Operasyon Tanımları" (v612; dosya adı + yetki slug'ı `ihracat_tanimlari` SABİT). YALNIZ GET; yazmalar operasyon_tanim_kaydet.php'de.
//   ?sekme=bolge|lokasyon|sofor|plaka|ulke|gumruk_kapisi|hat|marka|urun_cesidi
// Kapı: muhasebe_sayfa_can('ihracat_tanimlari') (varsayılan yalnız yönetici; Roller'den "görüntüle"). Tablo yoksa kurulum notu (fail-soft).
// Gövde config/operasyon_tanim_ui.php; görünüm Stok Tanımları ile aynı (assets/stok.css/js).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/operasyon_tanim.php';
require_once __DIR__ . '/config/operasyon_tanim_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('ihracat_tanimlari')) { forbidden(); }
if (!headers_sent()) { header('Cache-Control: no-store, private'); header('Pragma: no-cache'); }
$pdo = db();

render_header('Operasyon Tanımları');
op_tanim_assets();
require_once __DIR__ . '/config/tanim_pencere_css.php';
tanim_pencere_css();
render_flash();
echo op_tanim_govde($pdo);
op_tanim_scripts();
render_footer();
