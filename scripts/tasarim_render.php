<?php
// =========================================================
// scripts/tasarim_render.php — Tasarım kontrolü için GERÇEK sayfaları HTML dosyasına çizer (yalnız CLI; canlı DB'ye HİÇ bağlanmaz).
//   Önce modülün smoke testini kalıcı SQLite ile çalıştır (örnek veri dolsun), sonra sayfaları çiz:
//     CARI_E2E_DB=/tmp/x.sqlite php scripts/sebo_kopru_smoke.php
//     CARI_E2E_DB=/tmp/x.sqlite php scripts/tasarim_render.php <cikti-dizini> sebo_esleme.php '{}' sebo_esleme.php '{"sekme":"cari"}'
//     node scripts/_tasarim_kontrol.js <cikti-dizini>/*.html
//   Sayfa yönetici olarak çizilir; varlık yolları repo köküne bağlanır (<base href="file://…/">) ki style.css/app.js yüklensin.
//   Ayrıntı: skill `tasarim-sistemi`.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if ($argc < 3) { fwrite(STDERR, "Kullanım: CARI_E2E_DB=<db> php scripts/tasarim_render.php <cikti-dizini> <sayfa.php> [get-json] ...\n"); exit(2); }
require_once __DIR__ . '/_cari_test_lib.php';
$kok = dirname(__DIR__);
$dizin = rtrim($argv[1], '/');
if (!is_dir($dizin) && !mkdir($dizin, 0777, true)) { fwrite(STDERR, "Çıktı dizini açılamadı: $dizin\n"); exit(2); }
$hata = 0;
for ($k = 2; $k < $argc; $k += 2) {
    $dosya = $argv[$k];
    $get = json_decode($argv[$k + 1] ?? '{}', true);
    if (!is_array($get)) $get = [];
    $on = preg_match('/role_require_|syk_gorebilir/', (string)@file_get_contents("$kok/$dosya")) ? ['on_yukle' => ['role_data_scope.php'], 'perms' => ['records.read', 'records.edit', 'records.loading.read', 'records.loading.edit', 'reports.export']] : [];   // kayıt sayfaları gerçek depo/rol kapsamını ister
    $r = cari_t_istek($on + ['dosya' => $dosya, 'get' => $get, 'admin' => true]);
    $govde = (string)preg_replace('#"(\.\./)+(assets/|manifest)#', '"$2', (string)$r['govde']);
    $govde = (string)preg_replace('/<head>/i', '<head><base href="file://' . $kok . '/">', $govde, 1);
    $ad = preg_replace('/\W+/', '_', basename($dosya, '.php') . ($get ? '_' . http_build_query($get) : ''));
    file_put_contents("$dizin/$ad.html", $govde);
    echo "$dizin/$ad.html  kod={$r['kod']}" . ($r['hata'] ? '  HATA: ' . $r['hata'] : '') . "\n";
    if ($r['kod'] !== 200 || $r['hata']) $hata++;
}
exit($hata ? 1 : 0);
