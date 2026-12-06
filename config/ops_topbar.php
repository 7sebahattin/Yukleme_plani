<?php
// =========================================================
// config/ops_topbar.php
// Dinamik masaüstü bağlamsal üst menü çubuğu (modüler bileşen).
// Yalnız test ortamlarında aktiftir (asya.scai.tr etkilenmez).
// =========================================================

declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

/**
 * Katı test ortamı kapısı — canlı asya.scai.tr üzerinde sıfır etki.
 * Test için OPS_TOPBAR_ZORLA sabiti tanımlanabilir.
 */
function ops_topbar_test_ortami_mi(): bool {
    if (defined('OPS_TOPBAR_ZORLA')) {
        return (bool)OPS_TOPBAR_ZORLA;
    }
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($host === '') {
        return false;
    }
    $host = (string)preg_replace('/:\d+$/', '', $host);
    return in_array($host, ['test.scai.tr', 'test.asia.tr', 'test.asya.tr'], true);
}

/**
 * Etkin sidebar grubunu nav_menu_modeli() üzerinden döndürür.
 * Tüm rol izinleri (can, is_admin, muhasebe_sayfa_can, role_matrix_page_can)
 * nav_menu_modeli() içinde zaten uygulanmıştır.
 */
function ops_topbar_aktif_grup(string $base, ?array $menu = null): ?array {
    if ($menu === null) {
        if (!function_exists('nav_menu_modeli')) {
            return null;
        }
        $menu = nav_menu_modeli($base);
    }
    foreach ($menu['gruplar'] ?? [] as $g) {
        if (!empty($g['aktif']) && !empty($g['ogeler'])) {
            return $g;
        }
    }
    return null;
}

/**
 * Türkçe büyük harf dönüşümü.
 */
function ops_topbar_etiket_buyuk(string $metin): string {
    if (function_exists('tr_buyuk')) {
        return tr_buyuk($metin);
    }
    return mb_strtoupper(strtr($metin, ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
}

/**
 * Dahili HTML kaçışı (helpers.php yüklenmemiş olsa bile güvenli).
 */
function _ops_topbar_h($v): string {
    if (function_exists('h')) {
        return h($v);
    }
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Sayfa href değerine göre net, renkli 24x24 SVG ikon döndürür.
 * Tüm ikonlar dark/light tema uyumlu CSS değişkenleri ve data-stroke-only /
 * data-fill-only öznitelikleri kullanır.
 */
function ops_topbar_ikon_svg(string $href): string {
    $yol = (string)(parse_url($href, PHP_URL_PATH) ?? $href);
    $yol = ltrim($yol, '/');
    $yol = (string)preg_replace('#^(?:\.\.?/)+#', '', $yol);

    static $ikonlar = null;
    if ($ikonlar === null) {
        $ikonlar = [
            // ── Operasyon grubu (9 birebir referans geometri) ──
            'halkayit/index.php' =>
                '<path data-fill-only="" fill="var(--ops-c-slate1, #cbd5e1)" d="M12 2L2 7v2h20V7L12 2z"/>'
                . '<path data-fill-only="" fill="var(--ops-c-slate2, #94a3b8)" d="M4 10h3v8H4v-8zm6.5 0h3v8h-3v-8zM17 10h3v8h-3v-8z"/>'
                . '<path data-fill-only="" fill="var(--ops-c-slate3, #e2e8f0)" d="M2 19h20v2H2v-2z"/>',

            'mail.php' =>
                '<rect data-stroke-only="" x="2.5" y="4.5" width="19" height="15" rx="2.2" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="2"/>'
                . '<path data-stroke-only="" d="M3.5 6.5L12 12.8L20.5 6.5" stroke="var(--ops-c-indigo2, #c7d2fe)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',

            'whatsapp_beyan_aktar.php' =>
                '<path data-stroke-only="" d="M20.5 11.8a8.5 8.5 0 0 1-12.5 7.5L3.5 20.5l1.3-4.3A8.5 8.5 0 1 1 20.5 11.8z" stroke="var(--ops-c-green, #22c55e)" stroke-width="2" stroke-linejoin="round"/>'
                . '<path data-fill-only="" fill="var(--ops-c-green2, #4ade80)" d="M9.6 8.3c-.2-.5-.5-.5-.7-.5h-.6c-.2 0-.6.1-.9.4-.3.3-1.1 1.1-1.1 2.6s1.1 3 1.3 3.2c.2.2 2.2 3.4 5.4 4.7 2.6 1 3.2.8 3.7.8.6-.1 1.8-.7 2.1-1.5.3-.7.3-1.4.2-1.5-.1-.1-.3-.2-.6-.4l-1.8-.9c-.3-.1-.5-.2-.7.1-.2.3-.8 1-.9 1.2-.2.2-.3.2-.6.1-.3-.1-1.2-.4-2.3-1.4-.9-.8-1.4-1.7-1.6-2-.2-.3 0-.4.1-.6l.5-.5c.2-.2.2-.3.3-.5.1-.2 0-.4 0-.5l-.8-2.1z"/>',

            'arac_yukleme_fisleri.php' =>
                '<path data-stroke-only="" d="M2 5.5A1.5 1.5 0 0 1 3.5 4H14v12H2V5.5z" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="2" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M14 8h4.2l3.3 3.5V16H14V8z" stroke="var(--ops-c-emerald, #34d399)" stroke-width="2" stroke-linejoin="round"/>'
                . '<circle data-fill-only="" cx="6.5" cy="18" r="2.2" fill="var(--ops-c-slate3, #e2e8f0)"/>'
                . '<circle data-fill-only="" cx="17.5" cy="18" r="2.2" fill="var(--ops-c-slate3, #e2e8f0)"/>',

            'palet_fisleri.php' =>
                '<path data-stroke-only="" d="M12 2.5L21 7.3v9.4L12 21.5 3 16.7V7.3L12 2.5z" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="2" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M3 7.3L12 12l9-4.7M12 12v9.5M7.5 4.9L16.5 9.6" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',

            'mal_kabul_fisleri.php' =>
                '<path data-stroke-only="" d="M12 3v17M7 20h10M4 7h16" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="2" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M6 7L3.5 13h5L6 7zm12 0l-2.5 6h5L18 7z" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-fill-only="" d="M3.2 13a2.8 2.8 0 0 0 5.6 0H3.2zm12 0a2.8 2.8 0 0 0 5.6 0h-5.6z" fill="var(--ops-c-amber2, #fbbf24)"/>',

            'ihracat_tanimlari.php' =>
                '<rect data-stroke-only="" x="4" y="3" width="16" height="18" rx="2" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="2"/>'
                . '<line data-stroke-only="" x1="4" y1="12" x2="20" y2="12" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="2"/>'
                . '<line data-stroke-only="" x1="9.5" y1="7.5" x2="14.5" y2="7.5" stroke="var(--ops-c-violet2, #c4b5fd)" stroke-width="2.2" stroke-linecap="round"/>'
                . '<line data-stroke-only="" x1="9.5" y1="16.5" x2="14.5" y2="16.5" stroke="var(--ops-c-violet2, #c4b5fd)" stroke-width="2.2" stroke-linecap="round"/>',

            'hizli_maliyet.php' =>
                '<rect data-stroke-only="" x="4" y="2.5" width="16" height="19" rx="2" stroke="var(--ops-c-rose, #fb7185)" stroke-width="2"/>'
                . '<rect data-fill-only="" x="7" y="5.5" width="10" height="3.5" rx="0.8" fill="var(--ops-c-sky, #38bdf8)"/>'
                . '<circle data-fill-only="" cx="8" cy="12.5" r="1.2" fill="var(--ops-c-amber2, #fbbf24)"/>'
                . '<circle data-fill-only="" cx="12" cy="12.5" r="1.2" fill="var(--ops-c-emerald, #34d399)"/>'
                . '<circle data-fill-only="" cx="16" cy="12.5" r="1.2" fill="var(--ops-c-pink, #f472b6)"/>'
                . '<circle data-fill-only="" cx="8" cy="16.5" r="1.2" fill="var(--ops-c-amber2, #fbbf24)"/>'
                . '<circle data-fill-only="" cx="12" cy="16.5" r="1.2" fill="var(--ops-c-emerald, #34d399)"/>'
                . '<circle data-fill-only="" cx="16" cy="16.5" r="1.2" fill="var(--ops-c-pink, #f472b6)"/>',

            'personel_takip.php' =>
                '<path data-stroke-only="" d="M4 8.5h15m0 0l-4-4m4 4l-4 4" stroke="var(--ops-c-green, #22c55e)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M20 15.5H5m0 0l4-4m-4 4l4 4" stroke="var(--ops-c-red, #ef4444)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>',

            // ── Sipariş grubu ──
            'beyanlar.php' =>
                '<path data-stroke-only="" d="M6 3h9l4 4v14H6a1.5 1.5 0 0 1-1.5-1.5v-15A1.5 1.5 0 0 1 6 3z" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M15 3v4h4M8.5 11h7" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M8.5 15.5l2 2 4.5-4.5" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>',

            'siparisler.php' =>
                '<path data-stroke-only="" d="M4 7.5L12 3l8 4.5v9L12 21l-8-4.5v-9z" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M4 7.5L12 12l8-4.5M12 12v9M8 5.25l8 4.5" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>',

            'frugro_siparis.php' =>
                '<rect data-stroke-only="" x="3.5" y="6" width="17" height="14" rx="2" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M8 6V4.5a4 4 0 0 1 8 0V6" stroke="var(--ops-c-green2, #4ade80)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M8 12h8M8 16h5" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.7" stroke-linecap="round"/>',

            'urun_siparis.php' =>
                '<path data-stroke-only="" d="M3 4h2.5l2.2 10.5h10.8l2-7.5H6.5" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<circle data-stroke-only="" cx="9" cy="18.5" r="1.6" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.8"/>'
                . '<circle data-stroke-only="" cx="17" cy="18.5" r="1.6" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.8"/>',

            // ── Cari grubu ──
            'cari_kartlari.php' =>
                '<rect data-stroke-only="" x="2.5" y="5" width="19" height="14" rx="2.2" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8"/>'
                . '<circle data-stroke-only="" cx="8.5" cy="10.5" r="2" stroke="var(--ops-c-indigo2, #c7d2fe)" stroke-width="1.7"/>'
                . '<path data-stroke-only="" d="M5.5 16c.6-1.7 5.4-1.7 6 0M14 10h4.5M14 14h4.5" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.7" stroke-linecap="round"/>',

            'cari_dekontlar.php' =>
                '<rect data-stroke-only="" x="4" y="3" width="16" height="18" rx="2" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M8.5 8.5h7M12 6v5M8.5 15.5h7" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.8" stroke-linecap="round"/>',

            'cari_fisler.php' =>
                '<path data-stroke-only="" d="M5 3h14v18l-2.5-1.8L14 21l-2-1.8L10 21l-2.5-1.8L5 21V3z" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M8.5 8h7M8.5 12h7M8.5 16h4.5" stroke="var(--ops-c-violet2, #c4b5fd)" stroke-width="1.7" stroke-linecap="round"/>',

            'cari_tanimlari.php' =>
                '<path data-stroke-only="" d="M3 6.5A2 2 0 0 1 5 4.5h4.5l2 2H19a2 2 0 0 1 2 2v9.5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6.5z" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M8 13h8M8 16h5" stroke="var(--ops-c-violet2, #c4b5fd)" stroke-width="1.7" stroke-linecap="round"/>',

            'cari_logo_aktarim.php' =>
                '<path data-stroke-only="" d="M4.5 12a7.5 7.5 0 0 1 13-5.1M19.5 4.5v3.2h-3.2" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M19.5 12a7.5 7.5 0 0 1-13 5.1M4.5 19.5v-3.2h3.2" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>',

            // ── Kasa grubu ──
            'kasa_fisleri.php' =>
                '<rect data-stroke-only="" x="2.5" y="6" width="19" height="12" rx="2" stroke="var(--ops-c-green, #22c55e)" stroke-width="1.8"/>'
                . '<circle data-stroke-only="" cx="12" cy="12" r="2.8" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M6 9.5v5M18 9.5v5" stroke="var(--ops-c-green2, #4ade80)" stroke-width="1.7" stroke-linecap="round"/>',

            'gunluk_kurlar.php' =>
                '<path data-stroke-only="" d="M4 19h16M4 5v14" stroke="var(--ops-c-slate2, #94a3b8)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M6.5 15l4-4 3.5 2.5 5-6" stroke="var(--ops-c-green2, #4ade80)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<circle data-fill-only="" cx="19" cy="7.5" r="1.6" fill="var(--ops-c-amber2, #fbbf24)"/>',

            'doviz_tanimlari.php' =>
                '<circle data-stroke-only="" cx="10" cy="12" r="6" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8"/>'
                . '<circle data-stroke-only="" cx="15" cy="12" r="6" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M10 9.5v5M8.5 11h3" stroke="var(--ops-c-slate3, #e2e8f0)" stroke-width="1.6" stroke-linecap="round"/>',

            'kasa_tanimlari.php' =>
                '<rect data-stroke-only="" x="3.5" y="4" width="17" height="16" rx="2" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.8"/>'
                . '<circle data-stroke-only="" cx="12" cy="12" r="3.2" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M12 12l2-1.5M6.5 8v8" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.7" stroke-linecap="round"/>',

            // ── Çek-Senet grubu ──
            'cek_dekontu.php' =>
                '<rect data-stroke-only="" x="2.5" y="6.5" width="19" height="11" rx="1.8" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M6 10.5h7M6 14h4.5" stroke="var(--ops-c-indigo2, #c7d2fe)" stroke-width="1.7" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M14.5 14.5l4-4 1.5 1.5-4 4-2 .5.5-2z" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.6" stroke-linejoin="round"/>',

            'senet_dekontu.php' =>
                '<rect data-stroke-only="" x="4" y="3.5" width="16" height="17" rx="2" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M8 8h8M8 11.5h8M8 15h4" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.7" stroke-linecap="round"/>'
                . '<circle data-stroke-only="" cx="15.5" cy="16" r="2" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.7"/>',

            'cek_tanimlari.php' =>
                '<rect data-stroke-only="" x="3.5" y="5" width="17" height="14" rx="2" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M3.5 9.5h17M7.5 13.5h5M7.5 16h9" stroke="var(--ops-c-violet2, #c4b5fd)" stroke-width="1.7" stroke-linecap="round"/>',

            // ── Stok grubu ──
            'stok_kartlari.php' =>
                '<rect data-stroke-only="" x="3" y="5" width="18" height="14" rx="2" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M6.5 9v6M9.5 9v6M12 9v6M15.5 9v6M17.5 9v6" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.7" stroke-linecap="round"/>',

            'stok_giris_fisleri.php' =>
                '<path data-stroke-only="" d="M4 11v8a1.5 1.5 0 0 0 1.5 1.5h13A1.5 1.5 0 0 0 20 19v-8" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M12 3.5v10M8.5 10l3.5 3.5 3.5-3.5" stroke="var(--ops-c-green, #22c55e)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',

            'stok_cikis_fisleri.php' =>
                '<path data-stroke-only="" d="M4 11v8a1.5 1.5 0 0 0 1.5 1.5h13A1.5 1.5 0 0 0 20 19v-8" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M12 13.5v-10M8.5 7L12 3.5 15.5 7" stroke="var(--ops-c-rose, #fb7185)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',

            'transfer_fisleri.php' =>
                '<path data-stroke-only="" d="M4 8h15M15 4.5L19 8l-4 3.5" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M20 16H5M9 12.5L5 16l4 3.5" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>',

            'stok_tanimlari.php' =>
                '<rect data-stroke-only="" x="3.5" y="3.5" width="17" height="17" rx="2" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M3.5 9.5h17M3.5 15h17M10 9.5v11" stroke="var(--ops-c-violet2, #c4b5fd)" stroke-width="1.7" stroke-linecap="round"/>',

            'malzeme_stok.php' =>
                '<path data-stroke-only="" d="M12 3l7.5 4v6L12 17l-7.5-4V7L12 3z" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M4.5 7L12 11l7.5-4M12 11v6M5.5 16.5L12 20l6.5-3.5" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>',

            // ── Fatura grubu ──
            'alis_faturalari.php' =>
                '<path data-stroke-only="" d="M5.5 3h11v18l-2.5-1.6-3 1.6-3-1.6L5.5 21V3z" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M8.5 8h5M8.5 11.5h5" stroke="var(--ops-c-slate2, #94a3b8)" stroke-width="1.7" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M18 11v7M15.5 15.5L18 18l2.5-2.5" stroke="var(--ops-c-green, #22c55e)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>',

            'satis_faturalari.php' =>
                '<path data-stroke-only="" d="M5.5 3h11v18l-2.5-1.6-3 1.6-3-1.6L5.5 21V3z" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M8.5 8h5M8.5 11.5h5" stroke="var(--ops-c-slate2, #94a3b8)" stroke-width="1.7" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M18 18v-7M15.5 13.5L18 11l2.5 2.5" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>',

            'sevk_irsaliyeleri.php' =>
                '<rect data-stroke-only="" x="4" y="3.5" width="16" height="17" rx="2" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M8 8.5h8M8 12h5M8 16h3.5l2-2 2.5 2" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',

            'alinan_siparis_fisleri.php' =>
                '<rect data-stroke-only="" x="5" y="4.5" width="14" height="16.5" rx="2" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M9 3h6v3H9z" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.7" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M8.5 11h7M8.5 15h5" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.7" stroke-linecap="round"/>',

            'fatura_tanimlari.php' =>
                '<path data-stroke-only="" d="M5 3.5h14v17l-2.5-1.5-2.5 1.5-2.5-1.5-2.5 1.5-2.5-1.5L5 20.5v-17z" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<circle data-stroke-only="" cx="12" cy="11" r="2.5" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.7"/>',

            // ── Genel Muhasebe grubu ──
            'muh_hesap_plani.php' =>
                '<rect data-stroke-only="" x="4" y="3.5" width="16" height="17" rx="2" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M8 7.5v9M8 10h6M8 14h8" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linecap="round"/>',

            'muh_yevmiye.php' =>
                '<rect data-stroke-only="" x="5" y="3.5" width="15" height="17" rx="2" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M3.5 8h3M3.5 12h3M3.5 16h3" stroke="var(--ops-c-slate3, #e2e8f0)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M9.5 8.5h7M9.5 12h7M9.5 15.5h5" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.7" stroke-linecap="round"/>',

            'muh_mali_tablolar.php' =>
                '<rect data-stroke-only="" x="3.5" y="4" width="17" height="16" rx="2" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M8 16v-4M12 16V9M16 16v-6" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="2" stroke-linecap="round"/>',

            'edonusum_belgeler.php' =>
                '<path data-stroke-only="" d="M6 3h8l4.5 4.5V20a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M12.5 9.5l-2.5 4h3l-1.5 4" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>',

            'muh_mutabakat.php' =>
                '<path data-stroke-only="" d="M4 7h11M11 4l4 3-4 3" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M20 17H9M13 14l-4 3 4 3" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<circle data-fill-only="" cx="18.5" cy="7" r="1.4" fill="var(--ops-c-amber2, #fbbf24)"/>'
                . '<circle data-fill-only="" cx="5.5" cy="17" r="1.4" fill="var(--ops-c-amber2, #fbbf24)"/>',

            // ── Raporlar grubu ──
            'rapor_merkezi.php' =>
                '<path data-stroke-only="" d="M3.5 20h17" stroke="var(--ops-c-slate2, #94a3b8)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M6.5 17v-5M12 17V7M17.5 17v-8" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="2.4" stroke-linecap="round"/>'
                . '<path data-stroke-only="" d="M6.5 9.5L12 5l5.5 2.5" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>',

            'rapor_tanimlari.php' =>
                '<rect data-stroke-only="" x="3.5" y="3.5" width="17" height="17" rx="2" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="1.8"/>'
                . '<rect data-stroke-only="" x="6.5" y="6.5" width="4.5" height="4.5" rx="0.8" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.6"/>'
                . '<rect data-stroke-only="" x="13" y="6.5" width="4.5" height="11" rx="0.8" stroke="var(--ops-c-pink, #f472b6)" stroke-width="1.6"/>'
                . '<rect data-stroke-only="" x="6.5" y="13" width="4.5" height="4.5" rx="0.8" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.6"/>',

            'raporlar_listeler.php' =>
                '<rect data-stroke-only="" x="3.5" y="4.5" width="17" height="15" rx="2" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M3.5 9.5h17M9 9.5v10M13 13h4.5M13 16h4.5" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.7" stroke-linecap="round"/>',

            'reports.php' =>
                '<path data-stroke-only="" d="M12 4a8 8 0 1 0 8 8h-8V4z" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M14.5 3.5A7.5 7.5 0 0 1 20.5 9.5h-6v-6z" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.8" stroke-linejoin="round"/>',

            // ── Kullanıcı Ayarları grubu ──
            'sifre_degistirme.php' =>
                '<rect data-stroke-only="" x="5" y="10.5" width="14" height="10" rx="2" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M8 10.5V7.5a4 4 0 0 1 8 0v3" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<circle data-fill-only="" cx="12" cy="15.5" r="1.4" fill="var(--ops-c-rose, #fb7185)"/>',

            'ajanda.php' =>
                '<rect data-stroke-only="" x="3.5" y="5" width="17" height="15.5" rx="2" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M3.5 9.5h17M8 3v3.5M16 3v3.5" stroke="var(--ops-c-rose, #fb7185)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<circle data-fill-only="" cx="9" cy="14" r="1.2" fill="var(--ops-c-sky, #38bdf8)"/>'
                . '<circle data-fill-only="" cx="15" cy="14" r="1.2" fill="var(--ops-c-emerald, #34d399)"/>',

            'kullanici_tercihleri.php' =>
                '<path data-stroke-only="" d="M4 7h16M4 12h16M4 17h16" stroke="var(--ops-c-slate2, #94a3b8)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<circle data-fill-only="" cx="9" cy="7" r="2.1" fill="var(--ops-c-sky, #38bdf8)"/>'
                . '<circle data-fill-only="" cx="15.5" cy="12" r="2.1" fill="var(--ops-c-amber2, #fbbf24)"/>'
                . '<circle data-fill-only="" cx="10.5" cy="17" r="2.1" fill="var(--ops-c-emerald, #34d399)"/>',

            'hesap.php' =>
                '<rect data-stroke-only="" x="3" y="4.5" width="18" height="15" rx="2.2" stroke="var(--ops-c-emerald, #34d399)" stroke-width="1.8"/>'
                . '<circle data-stroke-only="" cx="12" cy="10" r="2.3" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.7"/>'
                . '<path data-stroke-only="" d="M7.5 16.5c.8-2 8.2-2 9 0" stroke="var(--ops-c-indigo2, #c7d2fe)" stroke-width="1.7" stroke-linecap="round"/>',

            // ── Yönetim grubu ──
            'depo_tanimlari.php' =>
                '<path data-stroke-only="" d="M3 10l9-6 9 6v10H3V10z" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<rect data-stroke-only="" x="8" y="13" width="8" height="7" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="1.7" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M8 16.5h8" stroke="var(--ops-c-amber, #f59e0b)" stroke-width="1.6"/>',

            'whatsapp_yonetim.php' =>
                '<path data-stroke-only="" d="M19.5 11a7.5 7.5 0 0 1-11 6.6L4.5 19l1.3-3.8A7.5 7.5 0 1 1 19.5 11z" stroke="var(--ops-c-green, #22c55e)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
                . '<circle data-stroke-only="" cx="12" cy="11" r="2.3" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.7"/>',

            'users.php' =>
                '<circle data-stroke-only="" cx="9.5" cy="8.5" r="3" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M3.5 19c.6-3.2 11.4-3.2 12 0" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linecap="round"/>'
                . '<circle data-stroke-only="" cx="16.5" cy="9.5" r="2.2" stroke="var(--ops-c-indigo2, #c7d2fe)" stroke-width="1.7"/>'
                . '<path data-stroke-only="" d="M16.5 14.5c2 .3 3.6 1.6 4 3.5" stroke="var(--ops-c-indigo2, #c7d2fe)" stroke-width="1.7" stroke-linecap="round"/>',

            'roles.php' =>
                '<path data-stroke-only="" d="M12 3l7.5 3v5.5c0 4.6-3.1 8-7.5 9.5-4.4-1.5-7.5-4.9-7.5-9.5V6L12 3z" stroke="var(--ops-c-violet, #a78bfa)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<path data-stroke-only="" d="M9 12l2 2 4-4" stroke="var(--ops-c-emerald, #34d399)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',

            'audit.php' =>
                '<path data-stroke-only="" d="M6 3.5h9l3.5 3.5v13.5H6a1.5 1.5 0 0 1-1.5-1.5V5A1.5 1.5 0 0 1 6 3.5z" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.8" stroke-linejoin="round"/>'
                . '<circle data-stroke-only="" cx="11.5" cy="12" r="3" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M13.8 14.3l2.2 2.2" stroke="var(--ops-c-amber2, #fbbf24)" stroke-width="2" stroke-linecap="round"/>',

            'admin_db_backups.php' =>
                '<ellipse data-stroke-only="" cx="12" cy="6" rx="7" ry="2.8" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M5 6v6c0 1.5 3.1 2.8 7 2.8s7-1.3 7-2.8V6" stroke="var(--ops-c-indigo, #818cf8)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M5 12v5.5c0 1.5 3.1 2.8 7 2.8s7-1.3 7-2.8V12" stroke="var(--ops-c-indigo2, #c7d2fe)" stroke-width="1.8"/>'
                . '<path data-stroke-only="" d="M12 13v6M9.5 16.5L12 19l2.5-2.5" stroke="var(--ops-c-green2, #4ade80)" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
        ];
    }

    $fallback =
        '<rect data-stroke-only="" x="4" y="4" width="16" height="16" rx="2.5" stroke="var(--ops-c-slate1, #cbd5e1)" stroke-width="1.8"/>'
        . '<path data-stroke-only="" d="M8 9h8M8 13h8M8 17h5" stroke="var(--ops-c-sky, #38bdf8)" stroke-width="1.8" stroke-linecap="round"/>';

    $govde = $ikonlar[$yol] ?? $ikonlar[basename($yol)] ?? $fallback;
    return '<svg viewBox="0 0 24 24" width="26" height="26" fill="none">' . $govde . '</svg>';
}

/**
 * Header çiziminden önce çağrılabilir: test ortamındaysa aktif grubu döndürür,
 * canlıda null döner (böylece <body>'ye has-ops-topbar eklenip eklenmeyeceği bilinir).
 */
function ops_topbar_hazirla(string $base, ?array $menu = null): ?array {
    if (!ops_topbar_test_ortami_mi()) {
        return null;
    }
    return ops_topbar_aktif_grup($base, $menu);
}

/**
 * Test ortamında assets/ops-topbar.css bağlantısını yazar; canlıda hiçbir şey basmaz.
 */
function render_ops_topbar_css(string $base): void {
    if (!ops_topbar_test_ortami_mi()) {
        return;
    }
    $cssYol = __DIR__ . '/../assets/ops-topbar.css';
    $v = (int)@filemtime($cssYol);
    echo '<link rel="stylesheet" href="' . _ops_topbar_h($base) . 'assets/ops-topbar.css?v=' . $v . '">' . "\n";
}

/**
 * Aktif sidebar grubunun bağlamsal üst menü çubuğunu çizer.
 */
function render_ops_topbar(string $base, ?array $grup = null): void {
    if (!ops_topbar_test_ortami_mi()) {
        return;
    }
    if ($grup === null) {
        $grup = ops_topbar_aktif_grup($base);
    }
    if (empty($grup) || empty($grup['ogeler'])) {
        return;
    }

    $ogeler = array_values((array)$grup['ogeler']);
    $cols = count($ogeler);
    if ($cols <= 0) {
        return;
    }

    $slug = (string)($grup['slug'] ?? '');
    $ad = (string)($grup['ad'] ?? '');
    $ariaLabel = $ad !== '' ? ($ad . ' Menüsü') : 'Modül Menüsü';

    echo '<header class="ops-topbar-wrapper" data-ops-grup="' . _ops_topbar_h($slug) . '">' . "\n";
    echo '  <nav class="ops-topbar show-red-accent" style="--ops-cols: ' . $cols . '" aria-label="' . _ops_topbar_h($ariaLabel) . '">' . "\n";
    foreach ($ogeler as $o) {
        $href = (string)($o['href'] ?? '');
        $etiket = (string)($o['etiket'] ?? '');
        $aktif = !empty($o['aktif']);
        $rozet = (int)($o['rozet'] ?? 0);

        $cls = 'ops-tab' . ($aktif ? ' is-active' : '');
        $ariaCurrent = $aktif ? ' aria-current="page"' : '';
        $etiketBuyuk = ops_topbar_etiket_buyuk($etiket);
        $ikonSvg = ops_topbar_ikon_svg($href);
        $rozetMetni = $rozet > 99 ? '99+' : (string)$rozet;

        echo '    <a href="' . _ops_topbar_h($base . $href) . '" class="' . $cls . '"' . $ariaCurrent . '>';
        echo '<span class="ops-icon" aria-hidden="true">' . $ikonSvg . '</span>';
        echo '<span class="ops-label">' . _ops_topbar_h($etiketBuyuk) . '</span>';
        if ($rozet > 0) {
            echo '<span class="ops-badge">' . _ops_topbar_h($rozetMetni) . '</span>';
        }
        echo '</a>' . "\n";
    }
    echo '  </nav>' . "\n";
    echo '</header>' . "\n";
    echo '<script>(function(){'
        . 'var tb=document.querySelector(".ops-topbar-wrapper");'
        . 'if(!tb)return;'
        . 'var mq=window.matchMedia("(min-width: 900px)");'
        . 'var tasinan=null;'
        . 'function olc(){'
        . 'var h=tb.offsetHeight;'
        . 'if(h>0)document.documentElement.style.setProperty("--ops-tb-h",h+"px");'
        . '}'
        . 'function yerlestir(){'
        . 'if(!tasinan)return;'
        . 'if(mq.matches){'
        . 'if(tasinan.el.parentNode!==tasinan.kok||tasinan.kok.firstElementChild!==tasinan.el){'
        . 'tasinan.kok.insertBefore(tasinan.el,tasinan.kok.firstChild);'
        . '}'
        . 'tasinan.el.classList.add("ops-page-bar","ops-page-bar-flush","ops-mod-subbar");'
        . '}else{'
        . 'tasinan.el.classList.remove("ops-page-bar","ops-page-bar-flush","ops-mod-subbar");'
        . 'if(tasinan.eskiParent){'
        . 'if(tasinan.sonraki&&tasinan.sonraki.parentNode===tasinan.eskiParent){'
        . 'tasinan.eskiParent.insertBefore(tasinan.el,tasinan.sonraki);'
        . '}else{tasinan.eskiParent.appendChild(tasinan.el);}'
        . '}'
        . '}'
        . '}'
        . 'function bagla(){'
        . 'olc();'
        . 'var m=document.querySelector("main.container");'
        . 'if(!m)return;'
        . 'var adaylar=m.querySelectorAll(".page-head,.cari-ustsatir,.st-ustsatir,.ks-ustsatir,.cs-ustsatir,.ft-ustsatir,.muh-ustsatir");'
        . 'var hedef=null;'
        . 'for(var i=0;i<adaylar.length;i++){'
        . 'var el=adaylar[i];'
        . 'if(el.closest("form,dialog,.pm-overlay,.modal,.card,.pf-page"))continue;'
        . 'var h1=el.querySelector("h1");'
        . 'var act=el.querySelector(".page-head-actions");'
        . 'if(el.classList.contains("page-head")&&!h1&&!act)continue;'
        . 'hedef=el;break;'
        . '}'
        . 'if(hedef){'
        . 'hedef.classList.add("ops-page-bar");'
        . 'var mr=m.getBoundingClientRect(),hr=hedef.getBoundingClientRect();'
        . 'if(hr.top-mr.top<46)hedef.classList.add("ops-page-bar-flush");'
        . 'var a=hedef.querySelector(".page-head-actions")||(hedef.children.length>1?hedef.lastElementChild:null);'
        . 'if(a&&a.tagName!=="H1"&&a.tagName!=="A"&&a.tagName!=="BUTTON"){a.classList.add("ops-page-bar-actions");'
        . 'var tasma=function(){a.classList.toggle("ops-bar-scroll",a.scrollWidth>a.clientWidth+4);};'
        . 'tasma();window.addEventListener("resize",tasma,{passive:true});'
        . '}'
        . 'return;'
        . '}'
        . 'var modCiftleri=['
        . '["#cari",".cari-liste-ust"],'
        . '["#stok",".st-liste-ust"],'
        . '["#fatura",".ft-liste-ust"],'
        . '["#kasa",".ks-eylemler"],'
        . '["#ceksenet","header.cs-baslik"],'
        . '["#doviz","header.dv-ust"],'
        . '[".muh-wrap",".muh-kart > .muh-baslik-bar"],'
        . '[".muh-wrap",".muh-kart > .muh-eylem-satir"]'
        . '];'
        . 'for(var j=0;j<modCiftleri.length;j++){'
        . 'var kok=m.querySelector(modCiftleri[j][0]);'
        . 'if(!kok)continue;'
        . 'var sub=kok.querySelector(modCiftleri[j][1]);'
        . 'if(!sub||sub.closest("dialog,.pm-overlay,.modal"))continue;'
        . 'tasinan={kok:kok,el:sub,eskiParent:sub.parentNode,sonraki:sub.nextSibling};'
        . 'yerlestir();'
        . 'if(mq.addEventListener)mq.addEventListener("change",yerlestir);'
        . 'break;'
        . '}'
        . '}'
        . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",bagla);}'
        . 'else{bagla();}'
        . 'window.addEventListener("resize",olc,{passive:true});'
        . '})();</script>' . "\n";
}
