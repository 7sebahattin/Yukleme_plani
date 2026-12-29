<?php
// =========================================================
// kasa_fisleri.php — Kasa Fişleri: sol kasa kartları + sağ hareket listesi (YALNIZ GET; yazmalar kasa_kaydet.php'de).
//   ?kasa=ID (yoksa tümü) · ?id=N hareket detayı · süzgeç: ara, tur, durum (varsayılan gecerli), donem (+bas, bit), sayfa
//   ?parca=detay&id=N · ?parca=canli&iz= (SEBO eşitlemesi açıkken sayfa birkaç saniyede bir sorar; değişmediyse 204) kısmi yanıt (header/footer YOK)
// Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → kasa_kapi('read'); tablo yoksa şema uyarı kartı. Gövde config/kasa_ui.php kasa_fisleri_govde().
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kasa_core.php';
require_once __DIR__ . '/config/stok_core.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';   // v719: SEBO durumu ve bekleyen SEBO fişleri
require_once __DIR__ . '/config/kasa_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('kasa_fisleri')) { forbidden(); }
kasa_kapi('read');
kasa_no_store();
$pdo = db();
kasa_sayfa_kapisi($pdo);

if (kasa_parca($pdo)) exit;   // kısmi yanıt

render_header('Kasa Fişleri');
kasa_assets();
require __DIR__ . '/config/kasa_pencere_css.php';
render_flash();
echo kasa_fisleri_govde($pdo);
kasa_scripts();
render_footer();
