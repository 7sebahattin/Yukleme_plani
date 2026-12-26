<?php
// =========================================================
// ana_sayfa_tercih.php — Ana sayfa kişisel tercih ucu (YALNIZ POST, v746)
//   islem=say    : menüden açılan sayfanın sayacını artırır (assets/app.js sendBeacon)
//   islem=favori : yuva (0-5) + href ('' = kaldır)
//   islem=favori_tasi : yuva <-> hedef yer değiştirir
//   islem=duzen  : sayi (sütun sayısı) + sutunlar (JSON; '' = otomatik düzene dön)
//   Kullanıcı id'si oturumdan; sayfa yalnız kullanıcının KENDİ menüsünde varsa kabul edilir.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kullanici_tercih.php';
require_once __DIR__ . '/config/ana_sayfa.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function as_yanit(int $kod, array $d): never
{
    http_response_code($kod);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') as_yanit(405, ['ok' => false, 'hata' => 'Yalnız POST kabul edilir.']);
$auth_user = require_login();
csrf_check($_POST['csrf'] ?? null);

$uid   = (int)($auth_user['id'] ?? 0);
$islem = is_string($_POST['islem'] ?? null) ? $_POST['islem'] : '';
$href  = is_string($_POST['href'] ?? null) ? $_POST['href'] : '';
$izinli = as_menu_sayfalari(nav_menu_modeli(''));
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // açılmakta olan sayfa oturum kilidini beklemesin

$pdo = db();
if ($islem === 'say') {
    if (!isset($izinli[$href])) as_yanit(200, ['ok' => false]);
    as_yanit(200, ['ok' => kt_yaz($pdo, $uid, 'ana_sayfa.sayac', as_sayac_artir(kt_oku($pdo, $uid, 'ana_sayfa.sayac') ?? [], $href))]);
}
if ($islem === 'favori') {
    $yuva = filter_var($_POST['yuva'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => AS_FAVORI_ADET - 1]]);
    if ($yuva === false || ($href !== '' && !isset($izinli[$href]))) as_yanit(400, ['ok' => false, 'hata' => 'Bu sayfa favoriye eklenemez.']);
    if (!kt_hazir($pdo)) as_yanit(409, ['ok' => false, 'hata' => 'Favoriler için yönetici Şema Migrasyon › Kullanıcı Tercihleri kartını çalıştırmalı.']);
    $yeni = as_favori_yerlestir(kt_oku($pdo, $uid, 'ana_sayfa.favori') ?? [], $yuva, $href);
    if (!kt_yaz($pdo, $uid, 'ana_sayfa.favori', $yeni)) as_yanit(500, ['ok' => false, 'hata' => 'Favori kaydedilemedi. Tekrar deneyin.']);
    as_yanit(200, ['ok' => true, 'favori' => $yeni]);
}
if ($islem === 'favori_tasi' || $islem === 'duzen') {
    $sayi = static fn(string $ad, int $min, int $max): int|false => filter_var($_POST[$ad] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if (!kt_hazir($pdo)) as_yanit(409, ['ok' => false, 'hata' => 'Düzen için yönetici Şema Migrasyon › Kullanıcı Tercihleri kartını çalıştırmalı.']);
    if ($islem === 'favori_tasi') {
        $a = $sayi('yuva', 0, AS_FAVORI_ADET - 1); $b = $sayi('hedef', 0, AS_FAVORI_ADET - 1);
        if ($a === false || $b === false) as_yanit(400, ['ok' => false, 'hata' => 'Favori taşınamadı.']);
        $yeni = as_favori_tasi(kt_oku($pdo, $uid, 'ana_sayfa.favori') ?? [], $a, $b);
        if (!kt_yaz($pdo, $uid, 'ana_sayfa.favori', $yeni)) as_yanit(500, ['ok' => false, 'hata' => 'Favori taşınamadı. Tekrar deneyin.']);
        as_yanit(200, ['ok' => true, 'favori' => $yeni]);
    }
    $n = $sayi('sayi', 1, 6);
    $ham = is_string($_POST['sutunlar'] ?? null) ? $_POST['sutunlar'] : '';
    $duzen = kt_oku($pdo, $uid, 'ana_sayfa.duzen') ?? [];
    if ($n !== false) unset($duzen[$n]);
    if ($n !== false && $ham !== '') {
        $temiz = strlen($ham) <= 2000 ? kt_dogrula('ana_sayfa.duzen', [$n => json_decode($ham, true)]) : null;
        if (!$temiz) $n = false;
        else $duzen += $temiz;
    }
    if ($n === false) as_yanit(400, ['ok' => false, 'hata' => 'Düzen kaydedilemedi. Sayfayı yenileyip tekrar deneyin.']);
    if (!kt_yaz($pdo, $uid, 'ana_sayfa.duzen', $duzen)) as_yanit(500, ['ok' => false, 'hata' => 'Düzen kaydedilemedi. Tekrar deneyin.']);
    as_yanit(200, ['ok' => true]);
}
as_yanit(400, ['ok' => false, 'hata' => 'Geçersiz işlem.']);
