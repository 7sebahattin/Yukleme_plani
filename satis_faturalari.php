<?php
// =========================================================
// satis_faturalari.php — Satış Faturaları (Fatura modülü).
//   Satış faturaları (Normal · İhracat · Satış İadesi). Kayıtta cari borç dekontu (iadede alacak) ve isteğe bağlı stok çıkışı (irsaliyesiz) yazılır.
//   Sol liste (GET süzgeç: ?ara= &tur= &durum=tumu|gecerli|iptal &donem=tumu|30g|bu_ay|gecen_ay|ozel (&bas= &bit=) &cari= &sd=) + sağ panel:
//   ?id=N detay · ?sebo=REF SEBO ihracat faturası (v694; config/fatura_sebo_ihracat.php) · ?yeni=1[&tur=] form · ?kopya=ID · ?yeni=1&tur=X&kaynak=ID[,ID] dönüşüm formu ·
//   ?parca=detay|cari_ozet|kaynaklar|kaynak_satirlari kısmi yanıt (header/footer YOK).
// YALNIZ GET; yazma fatura_kaydet.php'de. Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → fatura_kapi('read'); tablo yoksa şema uyarı kartı.
// Ortak gövde config/fatura_ui.php fatura_sayfa_govde(); kurallar config/fatura_core.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/fatura_core.php';
require_once __DIR__ . '/config/fatura_ui.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';
require_once __DIR__ . '/config/fatura_sebo_ihracat.php';   // v694: SEBO ihracat faturaları İhracat türünde (salt okunur + GİB işareti)
$auth_user = require_login();
// v705: SEBO ihracat faturası artık Operasyon › İhracat ve Maliyet'te; eski ?sebo=REF bağlantıları oraya gider.
fsi_eski_bag_yonlendir();
if (!muhasebe_sayfa_can('satis_faturalari')) { forbidden(); }
fatura_kapi('read');
fatura_no_store();
$pdo = db();
fatura_sayfa_kapisi($pdo);

if (fatura_parca($pdo, 'satis')) exit;   // kısmi yanıt

render_header('Satış Faturaları');
fatura_assets();
render_flash();
echo fatura_sayfa_govde($pdo, 'satis');
fatura_scripts();
render_footer();
