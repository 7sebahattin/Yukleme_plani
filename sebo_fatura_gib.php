<?php
// =========================================================
// sebo_fatura_gib.php — v694: SEBO ihracat faturasına "GİB'e gönderildi" işaretini koyar / kaldırır (yalnız POST; GET → 405).
//   Alanlar: csrf · ref (SEBO ihracat faturası REF) · gonderildi (1 koy / 0 kaldır) · aciklama (isteğe bağlı; ör. Logo fatura no) · geri.
//   Yazılan tek tablo bizim sebo_fatura_gib'imiz; SEBO'ya ve SEBO aynasına HİÇBİR ŞEY yazılmaz. Cari / stok hareketi yok.
// Kapı: Satış Faturaları sayfası + fatura 'edit' + SEBO İhracat Faturaları okuma izni (fsi_kullanilir) + içerik anahtarı
//   ui.sebo.fatura_gib (fsi_gib_can; ekrandaki düğmeyle aynı kapı, varsayılan KAPALI). Her değişiklik audit_log'da.
// Yanıt: fetch (X-Requested-With: fetch) → JSON {ok, hata, yonlendir}; klasik form → set_flash + 303 geri.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/fatura_core.php';
require_once __DIR__ . '/config/fatura_sebo_ihracat.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Yalnızca POST.';
    exit;
}
$auth_user = require_login();
fatura_no_store();
$json = fatura_json_mi();
if ($json) header('Content-Type: application/json; charset=utf-8');
csrf_check($_POST['csrf'] ?? null);
if (!muhasebe_sayfa_can('satis_faturalari')) { forbidden(); }
fatura_kapi('edit');
$pdo = db();

$geri = fatura_geri_guvenli($_POST['geri'] ?? '');
$cevap = static function (array $s, int $kod = 200) use ($json, $geri): never {
    if ($json) {
        http_response_code($kod);
        echo json_encode($s + ['yonlendir' => $s['ok'] ? $geri : null], JSON_UNESCAPED_UNICODE);
        exit;
    }
    set_flash($s['ok'] ? 'success' : 'error', $s['mesaj'] ?? $s['hata'] ?? '');
    header('Location: ' . $geri, true, 303);
    exit;
};

if (!fsi_kullanilir($pdo)) $cevap(['ok' => false, 'hata' => 'SEBO ihracat faturalarını görme izniniz yok ya da ayna kurulmamış.'], 403);
if (!fsi_gib_can()) $cevap(['ok' => false, 'hata' => 'GİB işaretini koyma izniniz yok (Roller › SEBO İhracat Faturaları › GİB işareti).'], 403);
$ref = (int)($_POST['ref'] ?? 0);
if ($ref <= 0) $cevap(['ok' => false, 'hata' => 'Fatura seçilmedi.'], 422);
$gonderildi = (string)($_POST['gonderildi'] ?? '') === '1';
$r = fsi_gib_isaretle($pdo, $ref, $gonderildi, (int)($auth_user['id'] ?? 0), (string)($_POST['aciklama'] ?? ''));
$cevap($r['ok'] ? ['ok' => true, 'mesaj' => $r['mesaj']] : ['ok' => false, 'hata' => $r['mesaj']], $r['ok'] ? 200 : 422);
