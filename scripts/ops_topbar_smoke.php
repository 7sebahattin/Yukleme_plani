<?php
// scripts/ops_topbar_smoke.php — Dinamik test topbar smoke testi (DB gerektirmez).
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Yetki fonksiyonları: tüm grupları test edebilmek için yönetici taklidi
function is_admin(): bool { return true; }
function can(string $k): bool { return true; }
function current_user(): ?array { return ['id' => 1, 'username' => 'admin', 'display_name' => 'Admin']; }
function user_primary_role(): ?array { return ['label' => 'Yönetici']; }
function active_depot(): ?string { return null; }

require_once __DIR__ . '/../config/helpers.php';
@app_session_start();

$hata = 0;
$test = function (bool $kosul, string $ad) use (&$hata): void {
    if ($kosul) {
        echo "  [OK]   $ad\n";
    } else {
        echo "  [FAIL] $ad\n";
        $hata++;
    }
};

echo "=== ops_topbar_smoke ===\n";

// 1. Host kapısı testleri
foreach (['asya.scai.tr', 'ASYA.SCAI.TR', 'localhost', '127.0.0.1', 'example.com', ''] as $h) {
    $_SERVER['HTTP_HOST'] = $h;
    $test(ops_topbar_test_ortami_mi() === false, "Host '$h' kapalı");
}
foreach (['test.scai.tr', 'TEST.SCAI.TR', 'test.scai.tr:443', 'test.asia.tr', 'test.asya.tr'] as $h) {
    $_SERVER['HTTP_HOST'] = $h;
    $test(ops_topbar_test_ortami_mi() === true, "Host '$h' açık");
}

// 2. Canlı ortamda (asya.scai.tr) sıfır çıktı
$_SERVER['HTTP_HOST'] = 'asya.scai.tr';
$_SERVER['PHP_SELF'] = '/palet_fisleri.php';
ob_start();
render_ops_topbar_css('');
render_ops_topbar('');
$canliCikti = ob_get_clean();
$test($canliCikti === '', 'Canlı host (asya.scai.tr) sıfır HTML/CSS üretir');
$test(ops_topbar_hazirla('') === null, 'Canlı host ops_topbar_hazirla() === null');

// 3. Test ortamında tüm sol sidebar gruplarına göre dinamik değişim
$_SERVER['HTTP_HOST'] = 'test.scai.tr';
$gruplar = [
    '/halkayit/index.php'   => ['operasyon', 'HAL BİLDİRİMİ', '../'],
    '/palet_fisleri.php'    => ['operasyon', 'PALET FİŞLERİ', ''],
    '/siparisler.php'       => ['siparis', 'OGL SİPARİŞLER', ''],
    '/cari_kartlari.php'    => ['cari', 'CARİ KAYIT KARTLARI', ''],
    '/kasa_fisleri.php'     => ['kasa', 'KASA FİŞLERİ', ''],
    '/cek_dekontu.php'      => ['cek_senet', 'ÇEK DEKONTU', ''],
    '/stok_kartlari.php'    => ['stok', 'STOK KARTLARI', ''],
    '/satis_faturalari.php' => ['fatura', 'SATIŞ FATURALARI', ''],
    '/muh_hesap_plani.php'  => ['genel_muhasebe', 'TDHP HESAP PLANI', ''],
    '/rapor_merkezi.php'    => ['raporlar_grup', 'RAPORLAMA &amp; BI MERKEZİ', ''],
    '/sifre_degistirme.php' => ['kullanici_konsolu', 'ŞİFRE DEĞİŞTİRME', ''],
    '/users.php'            => ['yonetim', 'KULLANICILAR', ''],
];

foreach ($gruplar as $phpSelf => [$beklenenSlug, $beklenenEtiket, $base]) {
    $_SERVER['PHP_SELF'] = $phpSelf;
    $grup = ops_topbar_hazirla($base);
    $test($grup !== null && ($grup['slug'] ?? '') === $beklenenSlug, "Sayfa $phpSelf -> grup '$beklenenSlug'");

    ob_start();
    render_ops_topbar($base, $grup);
    $html = ob_get_clean();
    $test(strpos($html, 'data-ops-grup="' . $beklenenSlug . '"') !== false, "HTML data-ops-grup='$beklenenSlug'");
    $test(strpos($html, 'class="ops-tab is-active" aria-current="page"') !== false, "Aktif sekme işaretli ($phpSelf)");
    $test(strpos($html, $beklenenEtiket) !== false, "Türkçe büyük harf etiket mevcut ($beklenenEtiket)");
    $test(strpos($html, '<svg viewBox="0 0 24 24"') !== false, "SVG ikon basılıyor ($phpSelf)");
}

// 4. Ana sayfada (index.php) aktif grup yok -> topbar basılmaz
$_SERVER['PHP_SELF'] = '/index.php';
$test(ops_topbar_hazirla('') === null, 'Ana sayfada (index.php) topbar gizli');

// 5. CSS koyu + açık tema + mobil/print kuralları
$css = (string)file_get_contents(__DIR__ . '/../assets/ops-topbar.css');
$test(strpos($css, 'html[data-theme="dark"]') !== false, 'CSS koyu tema kuralları var');
$test(strpos($css, 'html:not([data-theme="dark"])') !== false, 'CSS açık tema kuralları var');
$test(strpos($css, '@media (min-width: 900px)') !== false, 'CSS yalnız masaüstü (>=900px) kuralı var');
$test(strpos($css, '@media print') !== false && strpos($css, 'body.print-mode') !== false, 'CSS print koruması var');

// 6. render_header() uçtan uca entegrasyon kontrolü
$_SERVER['PHP_SELF'] = '/palet_fisleri.php';
$_SERVER['HTTP_HOST'] = 'test.scai.tr';
ob_start();
render_header('Palet Fişleri');
$testHeader = ob_get_clean();
$test(strpos($testHeader, 'assets/ops-topbar.css') !== false, 'render_header() test.scai.tr üzerinde CSS ekler');
$test(strpos($testHeader, 'has-ops-topbar') !== false, 'render_header() test.scai.tr üzerinde body.has-ops-topbar ekler');
$test(strpos($testHeader, 'class="ops-topbar-wrapper"') !== false, 'render_header() test.scai.tr üzerinde topbar basar');

$_SERVER['HTTP_HOST'] = 'asya.scai.tr';
ob_start();
render_header('Palet Fişleri');
$liveHeader = ob_get_clean();
$test(strpos($liveHeader, 'assets/ops-topbar.css') === false, 'render_header() asya.scai.tr üzerinde CSS EKLEMEZ');
$test(strpos($liveHeader, 'has-ops-topbar') === false, 'render_header() asya.scai.tr üzerinde body.has-ops-topbar EKLEMEZ');
$test(strpos($liveHeader, 'class="ops-topbar-wrapper"') === false, 'render_header() asya.scai.tr üzerinde topbar BASMAZ');

echo $hata === 0 ? "SONUÇ: TÜM TESTLER BAŞARILI\n" : "SONUÇ: $hata HATA\n";
exit($hata === 0 ? 0 : 1);
