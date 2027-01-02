<?php
// =========================================================
// stok_giris_fisleri.php — Stok Giriş Fişleri (Giriş fişi — alış, açılış/devir, sayım fazlası; isteğe bağlı cari (alacak dekontu) ve Kantardan doldur).
//   Sol liste (GET süzgeç: ?ara= &durum=tumu|gecerli|iptal &donem=tumu|30g|bu_ay|gecen_ay &neden=<id>) + sağ panel:
//   ?id=N detay · ?yeni=1 form · ?kopya=ID kopya formu · ?yeni=1&kantar_id=ID kantar önerili form
//   ?parca=detay&id=N kısmi yanıt (header/footer YOK) · ?parca=kantar_oneri&kantar_id=ID (JSON) · ?parca=canli&id=&iz= (liste + ayrıntı; değişmediyse 204)
// YALNIZ GET; yazma (fis_kaydet / fis_iptal) stok_kaydet.php'de. Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → stok_kapi('read'); tablo yoksa şema uyarı kartı.
// Ortak gövde config/stok_ui.php stok_fis_sayfa_govde(); kurallar config/stok_core.php (Parça B).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/stok_core.php';
require_once __DIR__ . '/config/stok_ui.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';   // v712: SEBO ile eşit fişler (rozet, bekleyenler, canlı liste)
require_once __DIR__ . '/config/stok_giris_liste.php';  // SEBO ikizi tek liste + kutulu fiş penceresi
$auth_user = require_login();
if (!muhasebe_sayfa_can('stok_giris_fisleri')) { forbidden(); }
stok_kapi('read');
stok_no_store();
$pdo = db();
stok_sayfa_kapisi($pdo);

if (stok_fis_parca($pdo, 'giris')) exit;   // kısmi yanıt / yazdırma / Excel

render_header('Stok Giriş Fişleri');
stok_assets();
sgl_assets();
render_flash();
echo stok_fis_sayfa_govde($pdo, 'giris');
stok_scripts();
sgl_scripts();
render_footer();
