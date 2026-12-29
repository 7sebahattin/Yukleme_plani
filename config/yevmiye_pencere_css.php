<?php
// config/yevmiye_pencere_css.php — v775: Yevmiye Fişleri ekranının ortak pencere tasarımı; .pt sınıfını almayan ekran değişmez.
// Yalnız ekrana uygulanır (media="screen"): yazdırma çıktısı değişmez. Kullanan: muh_yevmiye.php (muh_head_varlik()'ten SONRA). Diğer muhasebe ekranları (.pt yok) değişmez.
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
foreach (['pencere-tasarim.css', 'pencere-yevmiye.css'] as $_yp_css) {
    echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $_yp_css . '?v=' . h(APP_SURUM) . '">' . "\n";
}
