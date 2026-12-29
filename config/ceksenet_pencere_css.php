<?php
// config/ceksenet_pencere_css.php — v773: Çek-Senet ekranlarının ortak pencere tasarımı; .pt sınıfını almayan ekran değişmez.
// Yalnız ekrana uygulanır (media="screen"): yazdırma çıktısı değişmez. Kullananlar: cek_dekontu.php, senet_dekontu.php (ceksenet_assets()'ten SONRA).
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
foreach (['pencere-tasarim.css', 'pencere-ceksenet.css'] as $_csp_css) {
    echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $_csp_css . '?v=' . h(APP_SURUM) . '">' . "\n";
}
