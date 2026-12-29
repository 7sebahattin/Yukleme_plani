<?php
// config/tanim_pencere_css.php — v776: Tanım ekranlarının (Operasyon, Cari, Kasa, Çek, Fatura, Döviz) ortak pencere tasarımı; .pt sınıfını almayan ekran değişmez.
// Yalnız ekrana uygulanır (media="screen"). Sayfa, kendi modülünün *_assets() çağrısından SONRA tanim_pencere_css('modül') çağırır. Stok Tanımları bu dosyayı kullanmaz.
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** $modul: '' ya da pencere-<modul>.css'i olan modül (cari, kasa, ceksenet, fatura). */
function tanim_pencere_css(string $modul = ''): void
{
    $dosyalar = ['pencere-tasarim.css'];
    if (in_array($modul, ['cari', 'kasa', 'ceksenet', 'fatura'], true)) $dosyalar[] = 'pencere-' . $modul . '.css';
    $dosyalar[] = 'pencere-tanim.css';
    foreach ($dosyalar as $css) {
        echo '<link rel="stylesheet" media="screen" href="' . base_url() . 'assets/' . $css . '?v=' . h(APP_SURUM) . '">' . "\n";
    }
}
