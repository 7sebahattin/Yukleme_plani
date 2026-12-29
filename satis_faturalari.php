<?php
// =========================================================
// satis_faturalari.php — Satış Faturaları (Fatura modülü).
//   Satış faturaları (Normal · İhracat · Satış İadesi). Kayıtta cari borç dekontu (iadede alacak) ve isteğe bağlı stok çıkışı (irsaliyesiz) yazılır.
//   v754: ikiz görünüm, Alış Faturaları ile AYNI kod (sınıf bilgisi config/fatura_ikiz.php): tam genişlik tek liste (GET süzgeç: ?bas= &bit= &belge= &ara= &tur= &durum= &cari= &k[sütun]=mod:metin &s=sayfa),
//   fatura pencerede açılır: ?id=N bizim belge · ?ref=REF köprü aynasındaki fatura (?sebo=REF eski ihracat bağıdır, İhracat ve Maliyet'e yönlenir) · ?duzenle=yeni | ?duzenle=1&id=N | ?duzenle=1&ref=REF ·
//   ?yeni=1[&tur=] ayrıntılı form · ?kopya=ID · ?yeni=1&tur=X&kaynak=ID[,ID] ya da &kaynak_ogl= / &kaynak_frugro= dönüşüm formu · ?parca=liste|detay|dz_listeler|cari_ozet|kaynaklar|kaynak_satirlari kısmi yanıt (header/footer YOK).
// YALNIZ GET; yazma fatura_kaydet.php'de. Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → fatura_kapi('read'); tablo yoksa şema uyarı kartı.
// Ortak gövde config/fatura_ui.php fatura_sayfa_govde(); kurallar config/fatura_core.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/fatura_core.php';
require_once __DIR__ . '/config/fatura_ui.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';
require_once __DIR__ . '/config/fatura_sebo_ihracat.php';   // v694: SEBO ihracat faturaları (eski bağ yönlendirmesi)
require_once __DIR__ . '/config/fatura_sebo_alis.php';     // v754: ikiz görünüm, Alış Faturaları ile ortak
require_once __DIR__ . '/config/fatura_alis_liste.php';
fik_sinif('satis');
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
echo '<link rel="stylesheet" href="assets/palet-fisleri.css?v=' . (int)@filemtime(__DIR__ . '/assets/palet-fisleri.css') . '">' . "\n";   // araç düğmeleri (.pf-tb) ve Bul penceresi (.pf-bul-dialog) ortak
echo '<link rel="stylesheet" href="assets/fatura-alis.css?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis.css') . '">' . "\n";
require __DIR__ . '/config/fatura_pencere_css.php';
render_flash();
echo fatura_sayfa_govde($pdo, 'satis');
echo '<input type="hidden" id="ftDzAnahtar" value="' . h(csrf_token()) . '" data-sil="' . h(fik('sil')) . '">';
fatura_scripts(true);
echo '<script defer src="assets/fatura-liste-duzen.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-liste-duzen.js') . '"></script>' . "\n";
echo '<script defer src="assets/fatura-alis.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis.js') . '"></script>' . "\n";
echo '<script defer src="assets/fatura-alis-duzenle.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis-duzenle.js') . '"></script>' . "\n";
render_footer();
