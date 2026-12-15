<?php
// =========================================================
// sebo_alis_faturalari.php — SEBO Alış Faturaları: SEBO alış faturalarının SALT OKUNUR ikizi. YALNIZ GET.
//   Liste: ?bas=&bit= (varsayılan son 30 gün) · ?belge= (tarihleri geçersiz kılar) · ?cari= · ?tip= · ?silinen=1 · ?sayfa=
//   Ayrıntı: ?ref=<SEBO REF> — tutarlar, satırlar (stok, miktar, fiyat, indirim, KDV) ve tutarlılık.
// Veri: köprü ajanının aynaladığı sebo_alis_faturalari + sebo_alis_fatura_detaylari (SEBO'daki gibi; düzenleme/silme YOK).
// Ekran ortak: config/sebo_alis_ui.php sebo_alis_ekran($pdo, 'alis') (stok giriş fişi aynasıyla aynı).
// Kapı: muhasebe_sayfa_can('sebo_alis_faturalari') — Roller › muhasebe.sebo_alis_faturalari.read (VARSAYILAN KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_alis_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_alis_faturalari')) { forbidden(); }   // = sebo_alis_can()
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Alış Faturaları');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Alış Faturaları</h1><p class="muted">SEBO\'daki alış faturalarının salt okunur ikizi. Kayıtlar SEBO\'da değişir; burada düzenlenmez.</p></div>';
if (!sebo_kopru_hazir($pdo) || !sebo_alis_tur_hazir($pdo, 'alis')) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO alış faturası aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div>';
} else {
    sebo_alis_ekran($pdo, 'alis');
}
echo '</div>';
render_footer();
