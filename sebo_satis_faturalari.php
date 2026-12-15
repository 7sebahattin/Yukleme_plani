<?php
// =========================================================
// sebo_satis_faturalari.php — SEBO Satış Faturaları: SEBO satış faturalarının SALT OKUNUR ikizi. YALNIZ GET.
//   Liste: ?bas=&bit= (varsayılan son 30 gün) · ?belge= · ?cari= · ?silinen=1 · ?sayfa= · Ayrıntı: ?ref=<SEBO REF>
// Veri: köprü ajanının aynaladığı sebo_satis_faturalari + sebo_satis_fatura_detaylari (SEBO SATISFATURASI / DETAY; düzenleme/silme YOK).
// SEBO'da satış faturası alış faturasıyla AYNI kolon ve toplam kurallarını taşır → ekran ortak: sebo_alis_ekran($pdo, 'satis').
// Kapı: muhasebe_sayfa_can('sebo_satis_faturalari') — Roller › muhasebe.sebo_satis_faturalari.read (VARSAYILAN KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_alis_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_satis_faturalari')) { forbidden(); }   // = sebo_alis_can('satis')
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Satış Faturaları');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Satış Faturaları</h1><p class="muted">SEBO\'daki satış faturalarının salt okunur ikizi. Kayıtlar SEBO\'da değişir; burada düzenlenmez.</p></div>';
if (!sebo_kopru_hazir($pdo) || !sebo_alis_tur_hazir($pdo, 'satis')) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO satış faturası aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div>';
} else {
    sebo_alis_ekran($pdo, 'satis');
}
echo '</div>';
render_footer();
