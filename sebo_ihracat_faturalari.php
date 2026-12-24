<?php
// =========================================================
// sebo_ihracat_faturalari.php — v706'ten beri Operasyon › İhracat ve Maliyet'e (ihracat_maliyet.php) taşındı.
// Eski bağlantılar kırılmasın diye yönlendirir: ?ref=N → ?ref=N, diğer süzgeçler aynen.
// Kapı aynı: Roller › muhasebe.sebo_ihracat_faturalari.read (VARSAYILAN KAPALI).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/ihracat_maliyet_core.php';
require_login();
if (!muhasebe_sayfa_can('sebo_ihracat_faturalari')) { forbidden(); }
$p = array_intersect_key($_GET, array_flip(['ref', 'bas', 'bit', 'belge', 'fatura', 'cari', 'takip', 'silinen', 'sayfa']));
$p = array_filter($p, 'is_string');
$q = substr(im_url($p), strlen(IM_SAYFA));
header('Location: ihracat_maliyet.php' . $q, true, 302);
exit;
