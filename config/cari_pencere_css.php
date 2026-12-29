<?php
// config/cari_pencere_css.php — v772: Cari ekranlarının ortak pencere tasarımı; .pt sınıfını almayan ekran değişmez.
// Yalnız ekrana uygulanır (media="screen"): yazdırma çıktısı değişmez. Kullananlar: cari_kartlari.php, cari_fisler.php, cari_dekontlar.php (cari_assets()'ten SONRA).
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
foreach (['pencere-tasarim.css', 'pencere-cari.css'] as $_cp_css) {
    echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $_cp_css . '?v=' . h(APP_SURUM) . '">' . "\n";
}
