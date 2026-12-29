<?php
// config/kasa_pencere_css.php — v773: Kasa ekranlarının ortak pencere tasarımı; .pt sınıfını almayan ekran değişmez.
// Yalnız ekrana uygulanır (media="screen"): yazdırma çıktısı değişmez. Kullanan: kasa_fisleri.php (kasa_assets()'ten SONRA).
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
foreach (['pencere-tasarim.css', 'pencere-kasa.css'] as $_kp_css) {
    echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $_kp_css . '?v=' . h(APP_SURUM) . '">' . "\n";
}
