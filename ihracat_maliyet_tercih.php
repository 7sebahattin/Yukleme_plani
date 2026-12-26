<?php
// =========================================================
// ihracat_maliyet_tercih.php — İhracat ve Maliyet tablo düzeni kaydetme ucu (YALNIZ POST)
//   ihracat_maliyet.php yalnız GET kabul ettiği için sütun sırası/genişliği/gizli kaydı bu ayrı uçtadır.
//   Kapı: require_login() + im_can() + csrf_check + yalnız ihracat_maliyet.* anahtarları.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kullanici_tercih.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/ihracat_maliyet_core.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'hata' => 'Yalnız POST kabul edilir.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$auth_user = require_login();
if (!im_can()) { forbidden(); }
csrf_check($_POST['csrf'] ?? null);

const IM_TERCIH_ANAHTARLAR = ['ihracat_maliyet.tablo', 'ihracat_maliyet.taslak', 'ihracat_maliyet.yukleme'];

$anahtar = is_string($_POST['anahtar'] ?? null) ? $_POST['anahtar'] : '';
$deger = json_decode(is_string($_POST['deger'] ?? null) ? $_POST['deger'] : '', true);
if (!in_array($anahtar, IM_TERCIH_ANAHTARLAR, true) || !is_array($deger)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'sunucu' => true, 'hata' => 'Geçersiz tablo tercihi anahtarı veya değeri.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
if (!kt_hazir($pdo)) {
    echo json_encode(['ok' => true, 'sunucu' => false], JSON_UNESCAPED_UNICODE);
    exit;
}

$ok = kt_yaz($pdo, (int)($auth_user['id'] ?? 0), $anahtar, $deger);
if (!$ok) http_response_code(400);
echo json_encode(['ok' => $ok, 'sunucu' => true, 'hata' => $ok ? '' : 'Tercih kaydedilemedi.'], JSON_UNESCAPED_UNICODE);
