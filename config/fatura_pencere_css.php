<?php
// config/fatura_pencere_css.php — v771: fatura pencerelerinin ortak pencere tasarımı; .pt sınıfını almayan pencere değişmez.
// Yalnız ekrana uygulanır (media="screen"): yazdırma çıktısı değişmez. Kullananlar: alis_faturalari.php, satis_faturalari.php, sevk_irsaliyeleri.php, invoice_hazirla.php.
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
foreach (['pencere-tasarim.css', 'pencere-fatura.css'] as $_fp_css) {
    echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $_fp_css . '?v=' . h(APP_SURUM) . '">' . "\n";
}
