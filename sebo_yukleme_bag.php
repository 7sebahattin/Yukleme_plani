<?php
// =========================================================
// sebo_yukleme_bag.php — Araç Yükleme Bağları: SEBO araç yüklemeleri + satırlarındaki palet fişlerinin bizdeki karşılığı.
// YALNIZ GET, yalnız okur. Görünüm: config/yukleme_sebo_ekran.php (v677'te Yükleme Planları'nın yerine açılıyordu; v676 sahip
// isteğiyle Yükleme Planları eski ekranına döndü, bu görünüm buraya taşındı).
// Kapı: sebo_ye_gorebilir() — yönetici ya da Roller › muhasebe.sebo_yukleme_fisleri.read ve depo kısıtı yok (VARSAYILAN KAPALI).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_yukleme_core.php';
$auth_user = require_login();
if (!sebo_ye_gorebilir()) { forbidden(); }

if (!sebo_ye_ekran_modu(db())) {
    header('Cache-Control: no-store');
    render_header('Araç Yükleme Bağları');
    echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
    echo '<div class="sebo-sayfa"><div class="sebo-baslik"><h1>Araç Yükleme Bağları</h1></div>'
        . '<div class="card"><p>Bu görünüm SEBO palet eşlemesi açık ve araç yükleme aynası kuruluyken çalışır.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="sebo_esleme.php?sekme=palet_gecis">SEBO Eşleme › Palet geçişi</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}
require __DIR__ . '/config/yukleme_sebo_ekran.php';
