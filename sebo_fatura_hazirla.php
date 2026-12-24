<?php
// =========================================================
// sebo_fatura_hazirla.php — v709'ten beri Operasyon › İhracat ve Maliyet'e (ihracat_maliyet.php) taşındı.
// Eski bağlantılar kırılmasın diye yönlendirir: ?id=N → ?taslak=N · ?sekme=yuklemeler(&bas=) → aynı · diğer → ?sekme=taslaklar.
// Kapı aynı: Roller › muhasebe.sebo_fatura_hazirla.read (VARSAYILAN KAPALI).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/ihracat_maliyet_core.php';
require_login();
if (!muhasebe_sayfa_can('sebo_fatura_hazirla')) { forbidden(); }
$id = isset($_GET['id']) && is_string($_GET['id']) && ctype_digit($_GET['id']) ? (int)$_GET['id'] : 0;
$p = $id > 0 ? ['taslak' => $id]
    : ((string)($_GET['sekme'] ?? '') === 'yuklemeler' ? ['sekme' => 'yuklemeler', 'bas' => is_string($_GET['bas'] ?? null) ? $_GET['bas'] : null] : ['sekme' => 'taslaklar']);
$q = substr(im_url($p), strlen(IM_SAYFA));
header('Location: ihracat_maliyet.php' . $q, true, 302);
exit;
