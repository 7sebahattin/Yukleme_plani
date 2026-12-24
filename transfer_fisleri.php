<?php
// =========================================================
// transfer_fisleri.php — Transfer Fişleri (Depolar arası transfer — kaynaktan ortalamayla çıkar, hedefe aynı değerle girer (ürün ortalaması değişmez)).
//   Sol liste (GET süzgeç: ?ara= &durum=tumu|gecerli|iptal &donem=tumu|30g|bu_ay|gecen_ay) + sağ panel:
//   ?id=N detay · ?yeni=1 form · ?kopya=ID kopya formu
//   ?parca=detay&id=N kısmi yanıt (header/footer YOK) · ?parca=canli&id=&iz= (liste + ayrıntı; değişmediyse 204)
// YALNIZ GET; yazma (fis_kaydet / fis_iptal) stok_kaydet.php'de. Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → stok_kapi('read'); tablo yoksa şema uyarı kartı.
// Ortak gövde config/stok_ui.php stok_fis_sayfa_govde(); kurallar config/stok_core.php (Parça B).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/stok_core.php';
require_once __DIR__ . '/config/stok_ui.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';   // v713: SEBO ile eşit fişler (rozet, bekleyenler, canlı liste)
$auth_user = require_login();
if (!muhasebe_sayfa_can('transfer_fisleri')) { forbidden(); }
stok_kapi('read');
stok_no_store();
$pdo = db();
stok_sayfa_kapisi($pdo);

if (stok_fis_parca($pdo, 'transfer')) exit;   // kısmi yanıt

render_header('Transfer Fişleri');
stok_assets();
render_flash();
echo stok_fis_sayfa_govde($pdo, 'transfer');
stok_scripts();
render_footer();
