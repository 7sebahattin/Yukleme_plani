<?php
// =========================================================
// alis_faturalari.php — Alış Faturaları (Fatura modülü).
//   Alış faturaları (Normal · Müstahsil makbuzu · Alış İadesi). Kayıtta cari alacak dekontu (iadede borç) ve stok girişi (varsayılan açık) yazılır.
//   v750: ikiz görünüm (config/fatura_alis_liste.php): tam genişlik 26 sütunlu tek liste (GET süzgeç: ?bas= &bit= &belge= &ara= &tur= &durum=tumu|gecerli|iptal &cari= &k[sütun]=mod:metin &s=sayfa;
//   eski ?donem= bağları da çalışır), fatura pencerede açılır: ?id=N bizim belge · ?sebo=REF köprü aynasındaki fatura · ?yeni=1[&tur=] form · ?kopya=ID · ?duzenle=yeni | ?duzenle=1&id=N | ?duzenle=1&sebo=REF düzenlenebilir pencere (v752) · ?yeni=1&tur=X&kaynak=ID[,ID] dönüşüm formu ·
//   ?parca=liste|detay|cari_ozet|kaynaklar|kaynak_satirlari kısmi yanıt (header/footer YOK).
// YALNIZ GET; yazma fatura_kaydet.php'de. Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → fatura_kapi('read'); tablo yoksa şema uyarı kartı.
// Ortak gövde config/fatura_ui.php fatura_sayfa_govde(); kurallar config/fatura_core.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/fatura_core.php';
require_once __DIR__ . '/config/fatura_ui.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';
require_once __DIR__ . '/config/fatura_sebo_alis.php';   // v695: SEBO alış faturaları (salt okunur)
require_once __DIR__ . '/config/fatura_alis_liste.php';   // v750: tek liste + fatura penceresi
$auth_user = require_login();
if (!muhasebe_sayfa_can('alis_faturalari')) { forbidden(); }
fatura_kapi('read');
fatura_no_store();
$pdo = db();
fatura_sayfa_kapisi($pdo);

if (fatura_parca($pdo, 'alis')) exit;   // kısmi yanıt

render_header('Alış Faturaları');
fatura_assets();
echo '<link rel="stylesheet" href="assets/palet-fisleri.css?v=' . (int)@filemtime(__DIR__ . '/assets/palet-fisleri.css') . '">' . "\n";   // araç düğmeleri (.pf-tb) ve Bul penceresi (.pf-bul-dialog) ortak
echo '<link rel="stylesheet" href="assets/fatura-alis.css?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis.css') . '">' . "\n";
require __DIR__ . '/config/fatura_pencere_css.php';
render_flash();
echo fatura_sayfa_govde($pdo, 'alis');
echo '<input type="hidden" id="ftDzAnahtar" value="' . h(csrf_token()) . '">';
fatura_scripts(true);
echo '<script defer src="assets/fatura-liste-duzen.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-liste-duzen.js') . '"></script>' . "\n";
echo '<script defer src="assets/fatura-alis.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis.js') . '"></script>' . "\n";
echo '<script defer src="assets/fatura-alis-duzenle.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis-duzenle.js') . '"></script>' . "\n";
render_footer();
