<?php
// config/yuzen_pencere_css.php — v770: yüzen pencerelerin (Palet Fişi, Mal Kabul) ortak pencere tasarımı; .pt sınıfını almayan pencere değişmez.
// Yalnız ekrana uygulanır (media="screen"): yazdırma çıktısı değişmez. Kullananlar: palet_fisleri.php, _kantar_form.php.
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
foreach (['pencere-tasarim.css', 'pencere-yuzen.css'] as $_yz_css) {
    echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $_yz_css . '?v=' . h(APP_SURUM) . '">' . "\n";
}
