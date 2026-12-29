<?php
// =========================================================
// sevk_irsaliyeleri.php — Sevk İrsaliyeleri (Fatura modülü).
//   Sevk irsaliyeleri (her satırda stok kartı; kayıtta stok çıkışı). Cari hareketi oluşmaz; "Faturalaştır" ile satış faturasına dönüşür.
//   v757: ikiz görünüm, Alış / Satış Faturaları ile AYNI kod (sınıf bilgisi config/fatura_ikiz.php, 'irsaliye'): tam genişlik tek liste
//   (GET süzgeç: ?bas= &bit= &belge= &ara= &durum= &cari= &sd=bekleyen|kismi|tam &k[sütun]=mod:metin &s=sayfa), irsaliye pencerede açılır: ?id=N · ?duzenle=yeni · ?duzenle=1&id=N ·
//   ?duzenle=yeni&kaynak=ID[,ID] siparişten irsaliye (?yeni=1&tur=irsaliye&kaynak=ID aynı pencereyi açar) · ?yeni=1 ayrıntılı form · ?kopya=ID ·
//   ?parca=liste|detay|dz_listeler|cari_ozet|kaynaklar|kaynak_satirlari kısmi yanıt (header/footer YOK).
//   Pencerenin kayıt tablosu kurulmadıysa yeni irsaliye ayrıntılı formda açılır; ekranın kalanı çalışır.
// YALNIZ GET; yazma fatura_kaydet.php'de. Kapı: muhasebe_sayfa_can (Roller; varsayılan kapalı, yönetici her zaman) → fatura_kapi('read'); tablo yoksa şema uyarı kartı.
// Ortak gövde config/fatura_ui.php fatura_sayfa_govde(); kurallar config/fatura_core.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/fatura_core.php';
require_once __DIR__ . '/config/fatura_ui.php';
require_once __DIR__ . '/config/sebo_stok_giris.php';
require_once __DIR__ . '/config/fatura_sebo_alis.php';     // ikiz görünümün ortak parçaları
require_once __DIR__ . '/config/fatura_alis_liste.php';
fik_sinif('irsaliye');
$auth_user = require_login();
if (!muhasebe_sayfa_can('sevk_irsaliyeleri')) { forbidden(); }
fatura_kapi('read');
fatura_no_store();
$pdo = db();
fatura_sayfa_kapisi($pdo);

if (fatura_parca($pdo, 'irsaliye')) exit;   // kısmi yanıt
faf_kaynak_al($pdo);   // siparişten gelen bağ aynı adreste pencereyi açar

render_header('Sevk İrsaliyeleri');
fatura_assets();
echo '<link rel="stylesheet" href="assets/palet-fisleri.css?v=' . (int)@filemtime(__DIR__ . '/assets/palet-fisleri.css') . '">' . "\n";   // araç düğmeleri (.pf-tb) ve Bul penceresi (.pf-bul-dialog) ortak
echo '<link rel="stylesheet" href="assets/fatura-alis.css?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis.css') . '">' . "\n";
require __DIR__ . '/config/fatura_pencere_css.php';
render_flash();
echo fatura_sayfa_govde($pdo, 'irsaliye');
echo '<input type="hidden" id="ftDzAnahtar" value="' . h(csrf_token()) . '" data-sil="' . h(fik('sil')) . '">';
fatura_scripts(true);
echo '<script defer src="assets/fatura-liste-duzen.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-liste-duzen.js') . '"></script>' . "\n";
echo '<script defer src="assets/fatura-alis.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis.js') . '"></script>' . "\n";
echo '<script defer src="assets/fatura-alis-duzenle.js?v=' . (int)@filemtime(__DIR__ . '/assets/fatura-alis-duzenle.js') . '"></script>' . "\n";
render_footer();
