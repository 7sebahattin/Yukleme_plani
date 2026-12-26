<?php
// =========================================================
// alis_faturalari.php — Alış Faturaları (Fatura modülü).
//   Alış faturaları (Normal · Müstahsil makbuzu · Alış İadesi). Kayıtta cari alacak dekontu (iadede borç) ve stok girişi (varsayılan açık) yazılır.
//   Sol liste (GET süzgeç: ?ara= &tur= &durum=tumu|gecerli|iptal &donem=tumu|30g|bu_ay|gecen_ay|ozel (&bas= &bit=) &cari= &sd=) + sağ panel:
//   ?id=N detay · ?sebo=REF SEBO alış faturası (v695; config/fatura_sebo_alis.php) · ?yeni=1[&tur=] form · ?kopya=ID · ?yeni=1&tur=X&kaynak=ID[,ID] dönüşüm formu ·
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
require_once __DIR__ . '/config/fatura_sebo_alis.php';   // v695: SEBO alış faturaları Alış / Alış İadesi türünde (salt okunur)
$auth_user = require_login();
if (!muhasebe_sayfa_can('alis_faturalari')) { forbidden(); }
fatura_kapi('read');
fatura_no_store();
$pdo = db();
fatura_sayfa_kapisi($pdo);

if (fatura_parca($pdo, 'alis')) exit;   // kısmi yanıt

render_header('Alış Faturaları');
fatura_assets();
render_flash();
echo fatura_sayfa_govde($pdo, 'alis');
fatura_scripts();
render_footer();
