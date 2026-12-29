<?php
// config/yukleme_pencere_css.php — v769: Yükleme Planı pencerelerinin görünümü (ortak pencere tasarımı + bu ekranların yerleşimi).
// Yalnız ekrana uygulanır (media="screen"): yazdırma çıktısı değişmez. Kullananlar: _form.php, record_view.php, yukleme_palet_pencere.php.
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
foreach (['pencere-tasarim.css', 'yukleme-pencere.css'] as $_yk_css) {
    echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $_yk_css . '?v=' . h(APP_SURUM) . '">' . "\n";
}
