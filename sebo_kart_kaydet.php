<?php
// =========================================================
// sebo_kart_kaydet.php — Kart ekranındaki SEBO durum satırının düğmeleri (yalnız POST; v710)
//   ac    = eşi olmayan kart için SEBO kartı aç (aynısı varsa ona eşle)
//   al    = yazılamayan değişiklikte SEBO'daki bilgiyi bizim karta al
//   tamam = uyarıyı kapat
// Kapı: içerik izni ui.sebo.kart (VARSAYILAN KAPALI) + kartın kendi düzenleme izni. İş kuralları config/sebo_kart_yaz.php.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kart_yaz.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
csrf_check($_POST['csrf'] ?? null);
sebo_oto_cekirdekleri_yukle();
$modul = (string)($_POST['modul'] ?? '') === 'stok' ? 'stok' : 'cari';
if (!sebo_kart_can() || !($modul === 'cari' ? cari_can('edit') : stok_can('edit'))) forbidden('SEBO\'ya kart yazma yetkiniz yok.');

$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);
$id  = (int)($_POST['id'] ?? 0);
$git = static function (string $tur, string $mesaj) use ($modul, $id): never {
    set_flash($tur, $mesaj);
    header('Location: ' . $modul . '_kartlari.php?id=' . $id, true, 303);
    exit;
};
try {
    $kart = sebo_kart_yerel($pdo, $modul, $id);
    $tur = $kart !== null ? sebo_kart_tur($pdo, $modul, $kart) : null;
    if ($tur === null) $git('error', 'Kart bulunamadı ya da SEBO karşılığı yok.');
    $bag = sebo_kart_bagli($pdo, $tur, $id);
    $hedef = $bag !== null ? (int)$bag['sebo_ref'] : -$id;
    $did = (int)($_POST['duzeltme'] ?? 0);
    switch ((string)($_POST['islem'] ?? '')) {
        case 'ac':
            $git('success', sebo_kart_ac($pdo, $modul, $id, $uid));

        case 'al':
            $st = $pdo->prepare('SELECT * FROM sebo_duzeltmeler WHERE id = ? AND modul = ? AND hedef_ref = ?');
            $st->execute([$did, 'kart_' . $tur, $hedef]);
            $r = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
            if ($r === null || $bag === null) $git('error', 'Kayıt bulunamadı. Sayfayı yenileyin.');
            $deger = sebo_kart_birlestir(sebo_kart_ayna($tur, $bag));
            $al = [];
            foreach (sebo_kart_fark_alanlari($tur, $kart, $bag, $r) as $a) { $a = str_starts_with($a, 'adres') ? 'adres' : $a; $al[$a] = $deger[$a]; }
            $s = sebo_kart_uygula($pdo, $tur, $id, $al, $uid);
            if ($s['kalan']) $git('error', 'SEBO\'daki bilginin bir kısmı alınamadı: ' . implode(' ', $s['kalan']));
            sebo_duzeltme_goruldu($pdo, 'kart_' . $tur, $hedef, $did);
            $git('success', 'SEBO\'daki bilgi karta alındı.');

        case 'tamam':
            sebo_duzeltme_goruldu($pdo, 'kart_' . $tur, $hedef, $did);
            $git('success', 'Uyarı kapatıldı.');
    }
    $git('error', 'Bilinmeyen işlem.');
} catch (InvalidArgumentException $e) {
    $git('error', 'SEBO\'ya yazılmadı: ' . $e->getMessage());
} catch (PDOException $e) {
    error_log('[sebo_kart_kaydet] ' . $e->getMessage());
    $git('error', 'İşlem sırasında sunucu hatası oluştu.');
}
