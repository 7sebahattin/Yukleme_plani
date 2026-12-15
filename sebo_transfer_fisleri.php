<?php
// =========================================================
// sebo_transfer_fisleri.php — SEBO Transfer Fişleri: SEBO depolar arası transfer fişlerinin SALT OKUNUR ikizi. YALNIZ GET.
//   Liste: ?bas=&bit= · ?belge= · ?ara= · ?durum= · ?sayfa= · Ayrıntı: ?ref=<SEBO REF>
// Veri: köprü ajanının aynaladığı SEBO kayıtları (sebo_ek_ayna_kumeler() › 'transfer'; imzayla tam okuma; düzenleme/silme YOK). Ekran: config/sebo_ek_ayna_ui.php.
// Kapı: muhasebe_sayfa_can('sebo_transfer_fisleri') — Roller › muhasebe.sebo_transfer_fisleri.read (VARSAYILAN KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_ek_ayna_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_transfer_fisleri')) { forbidden(); }   // = sebo_ek_ayna_can('transfer')
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Transfer Fişleri');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Transfer Fişleri</h1><p class="muted">SEBO\'daki depolar arası transfer fişleri: salt okunur ikiz. Kayıtlar SEBO\'da değişir; burada düzenlenmez.</p></div>';
if (!sebo_kopru_hazir($pdo) || !sebo_ek_ayna_hazir($pdo, 'transfer')) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>Bu SEBO aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div>';
} else {
    sebo_ek_ayna_ekran($pdo, 'transfer');
}
echo '</div>';
render_footer();
