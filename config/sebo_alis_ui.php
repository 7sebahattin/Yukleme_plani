<?php
// =========================================================
// config/sebo_alis_ui.php — SEBO alış faturası + stok giriş fişi aynası EKRANI (include-only; yalnız fonksiyon bildirir)
// Üç sayfa (sebo_alis_faturalari.php · sebo_stok_giris_fisleri.php · sebo_satis_faturalari.php) kendi kapısından geçtikten sonra sebo_alis_ekran($pdo, $tur) çağırır.
// SEBO'da iki belge AYNI kolon ve toplam kurallarını taşır (sebo_alis_core); fark yalnız fatura tipi / e-belge alanlarıdır (stok girişte gösterilmez).
// Salt okunur: düzenleme/silme YOK. YALNIZ GET.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_alis_core.php';

/** "stok giriş fişleri" → "Stok giriş fişleri" (Türkçe ilk harf). */
function sebo_ilk_buyuk(string $s): string
{
    return $s === '' ? '' : tr_buyuk(mb_substr($s, 0, 1)) . mb_substr($s, 1);
}

/**
 * Sayfa gövdesi (.sebo-sayfa kabının İÇİ: durum, süzgeç, liste ya da ?ref= ayrıntısı). Çağıran sayfa kapıyı, başlığı, kurulum
 * denetimini (sebo_kopru_hazir + sebo_alis_tur_hazir) ve render_header/render_footer'ı kendisi yapar.
 */
function sebo_alis_ekran(PDO $pdo, string $tur): void
{
    $t = sebo_alis_tur($tur);
    $url = $t['sayfa'] . '.php';
    $fatura = $tur !== 'stok_giris';   // fatura tipi / e-belge alanları yalnız faturalarda (alış + satış)
    $satis = $tur === 'satis';
    $odemeSi = $satis ? 'tahsilatı' : 'ödemesi';   // "Belge ödemesi" / "Belge tahsilatı"
    $esleCan = muhasebe_sayfa_can('sebo_esleme');
    $tarihSaat = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
    $gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
    $ondalik = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, ',', '.'), '0'), ',');
    $para = static fn(mixed $v): string => sebo_alis_para($v);
    $paraSifirsiz = static fn(mixed $v): string => (float)($v ?? 0) != 0.0 ? sebo_alis_para($v) : '';
    /** SEBO kart hücresi: SEBO adı + altında bizim eşleşen kart ya da "eşlenmemiş". 0 / boş = yok. */
    $kartHucre = static function (array $c, string $tur, mixed $ref, bool $esleme = true): string {
        if ($ref === null || $ref === '' || (is_numeric($ref) && (int)$ref <= 0)) return '<span class="muted">—</span>';
        $k = $c[$tur][(string)(int)$ref] ?? null;
        if ($k === null) return '<span class="sebo-eksik" title="SEBO kart listesinde yok">#' . h((string)$ref) . '</span>';
        return h($k['ad'] !== '' ? $k['ad'] : $k['kod']) . ($k['silindi'] ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da yok</span>' : '')
            . (!$esleme ? '' : '<br>' . ($k['eslesen'] !== null ? '<span class="sebo-yerel">↳ ' . h($k['eslesen']) . '</span>' : '<span class="sebo-rozet sebo-yok">eşlenmemiş</span>'));
    };
    $kartKod = static fn(array $c, string $tur, mixed $ref): string => (string)($c[$tur][(string)(int)($ref ?? 0)]['kod'] ?? '');
    $rozetler = static fn(array $r): string => ((int)$r['iptal'] === 1 ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '')
        . ((int)$r['iade'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">İade</span>' : '')
        . ((int)$r['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da silindi</span>' : '');
    $eDurum = static fn(array $r): string => (int)($r['e_fatura_ref'] ?? 0) > 0 ? 'e-belge bağlı' : '';

    // ---------------------------------------------------------------- Ayrıntı
    $ref = isset($_GET['ref']) && is_string($_GET['ref']) && ctype_digit($_GET['ref']) ? (int)$_GET['ref'] : 0;
    if ($ref > 0) {
        $y = sebo_alis_detay($pdo, $ref, $tur);
        echo '<p><a href="' . h($url) . '">← ' . h(sebo_ilk_buyuk($t['ad_cogul'])) . '</a></p>';
        if ($y === null) {
            echo '<div class="card"><p>Bu SEBO kaydı aynada yok.</p></div>';
            return;
        }
        $b = $y['baslik'];
        $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar']), sebo_alis_kart_alanlari());
        $kod = $kartKod($c, 'cari', $b['cari_ref']);
        $odeme = (float)($b['ilk_tahsilat'] ?? 0) != 0.0
            ? h($para($b['ilk_tahsilat'])) . ((int)($b['tahsil_kasa_ref'] ?? 0) > 0 ? ' <span class="muted">(kasadan)</span>' : ((int)($b['tahsil_pos_ref'] ?? 0) > 0 ? ' <span class="muted">(POS)</span>' : ''))
            : '<span class="muted">yok</span>';
        echo '<div class="card sebo-yukleme-baslik"><h2>' . h(sebo_ilk_buyuk($t['ad'])) . ' ' . h((string)($b['belge_no'] ?? '')) . $rozetler($b) . '</h2><dl class="sebo-yukleme-bilgi">'
            . '<div><dt>Tarih</dt><dd>' . h($gun($b['tarih'])) . '</dd></div>'
            . '<div><dt>Vade</dt><dd>' . h($gun($b['vade'])) . '</dd></div>'
            . '<div><dt>Cari</dt><dd>' . ($kod !== '' ? '<code>' . h($kod) . '</code> ' : '') . $kartHucre($c, 'cari', $b['cari_ref']) . '</dd></div>'
            . ($fatura ? '<div><dt>Fatura tipi</dt><dd>' . h(sebo_alis_tip_ad($b['fatura_tipi'])) . ((string)$b['e_profil'] !== '' ? ' <span class="muted">· ' . h((string)$b['e_profil']) . ' ' . h((string)$b['e_belgetipi']) . '</span>' : '') . '</dd></div>'
            . '<div><dt>e-Durum</dt><dd>' . ($eDurum($b) !== '' ? h($eDurum($b)) : '<span class="muted">—</span>') . '</dd></div>' : '')
            . '<div><dt>Sayfa</dt><dd>' . h((string)($b['sayfa'] ?? '')) . '</dd></div>'
            . '<div><dt>İrsaliye</dt><dd>' . h(trim((string)$b['irsaliye_no'])) . ((string)$b['irsaliye_no'] !== '' ? ' · ' : '') . h($gun($b['irsaliye_tarihi'])) . '</dd></div>'
            . ((int)$b['iade'] === 1 ? '<div><dt>İade edilen belge</dt><dd>' . h((string)$b['iade_belge_no']) . ' · ' . h($gun($b['iade_belge_tarihi'])) . '</dd></div>' : '')
            . '<div><dt>Brüt</dt><dd>' . h($para($b['burut_toplam'])) . '</dd></div>'
            . '<div><dt>İndirim</dt><dd>' . h($para($b['indirim_toplami'])) . '</dd></div>'
            . '<div><dt>Matrah</dt><dd>' . h($para($b['matrah_toplami'])) . '</dd></div>'
            . '<div><dt>Rüsum</dt><dd>' . h($para($b['rusum_toplami'])) . '</dd></div>'
            . '<div><dt>KDV</dt><dd>' . h($para($b['kdv_toplami'])) . '</dd></div>'
            . '<div><dt>KDV tevkifatı</dt><dd>' . h($para($b['kdv_tev_toplami'])) . '</dd></div>'
            . '<div><dt>' . ($fatura ? 'Fatura toplamı' : 'Belge toplamı') . '</dt><dd><b>' . h($para($b['fatura_toplami'])) . '</b> TL</dd></div>'
            . '<div><dt>' . ($satis ? 'Tahsil edilecek toplam' : 'Ödenecek toplam') . '</dt><dd><b>' . h($para($b['belge_toplami'])) . '</b> TL</dd></div>'
            . '<div><dt>Belge ' . $odemeSi . '</dt><dd>' . $odeme . '</dd></div>'
            . '<div><dt>Açıklama</dt><dd>' . h((string)$b['aciklama']) . '</dd></div>'
            . '<div><dt>Depo / Şube</dt><dd>' . $kartHucre($c, 'depo', $b['depo_ref'], false) . ' · ' . $kartHucre($c, 'sube', $b['sube_ref'], false) . '</dd></div>'
            . '<div><dt>Kullanıcı</dt><dd>' . h((string)$b['user_name']) . ' · ' . h(trim((string)$b['user_act'])) . '<br><span class="muted">' . h($tarihSaat($b['user_time'])) . '</span></dd></div>'
            . '<div><dt>SEBO Ref</dt><dd><code>' . (int)$b['sebo_ref'] . '</code></dd></div>'
            . '</dl></div>';
        if ($y['denetim']) {
            echo '<div class="card"><h3>Tutarlılık (SEBO toplam kuralı aynada)</h3><ul class="sebo-yukleme-denetim">';
            foreach ($y['denetim'] as $dn) {
                echo '<li class="' . ($dn['ok'] ? 'sebo-ok' : 'sebo-hata') . '">' . ($dn['ok'] ? '✓ ' : '✗ ') . h($dn['ad']) . ' <span class="muted">(' . h($dn['deger']) . ')</span></li>';
            }
            echo '</ul></div>';
        }
        echo '<div class="card"><h3>Satırlar (' . count($y['satirlar']) . ')</h3>';
        if (!$y['satirlar']) {
            echo '<p class="muted">' . ((int)$b['iptal'] === 1 ? 'İptal edilen belgenin satırları SEBO\'da silinir.' : 'Satır yok.') . '</p></div>';
        } else {
            $mustahsilVar = array_filter($y['satirlar'], static fn(array $r): bool => (int)($r['mustahsil_ref'] ?? 0) > 0) !== [];
            echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-fatura-tablo"><thead><tr>'
                . '<th>Stok</th><th class="sayi">#</th>' . ($mustahsilVar ? '<th>Müstahsil</th>' : '') . '<th class="sayi">Miktar</th><th>Birim</th><th class="sayi">Fiyat</th><th class="sayi">Brüt</th>'
                . '<th class="sayi">İndirim</th><th class="sayi">KDV %</th><th class="sayi">KDV</th><th class="sayi">Net</th><th>Açıklama</th><th class="sayi">Ref</th>'
                . '</tr></thead><tbody>';
            foreach ($y['satirlar'] as $r) {
                $ek = trim(implode(' · ', array_filter([(string)$r['marka'], (string)$r['parti_no'] !== '' ? 'Parti ' . $r['parti_no'] : '', (string)$r['aciklama']])));
                echo '<tr><td>' . $kartHucre($c, 'stok', $r['stok_ref']) . '</td><td class="sayi">' . h((string)($r['satir_no'] ?? '')) . '</td>'
                    . ($mustahsilVar ? '<td>' . $kartHucre($c, 'cari', $r['mustahsil_ref'], false) . '</td>' : '')
                    . '<td class="sayi">' . h((string)$r['birim_kodu'] === 'KG' ? sebo_palet_kg($r['miktar']) : $ondalik($r['miktar'])) . '</td><td>' . h((string)$r['birim_kodu']) . '</td>'
                    . '<td class="sayi">' . h($ondalik($r['fiyat'])) . '</td><td class="sayi">' . h($para($r['burut_tutar'])) . '</td>'
                    . '<td class="sayi">' . h($paraSifirsiz(sebo_alis_satir_indirim($r))) . '</td><td class="sayi">' . h(sebo_alis_oran($r['kdv_orani'])) . '</td>'
                    . '<td class="sayi">' . h($para($r['kdv_tutari'])) . '</td><td class="sayi"><b>' . h($para($r['net_tutar'])) . '</b></td>'
                    . '<td>' . h($ek) . '</td><td class="sayi"><code>' . (int)$r['sebo_ref'] . '</code></td></tr>';
            }
            echo '</tbody><tfoot><tr><th colspan="' . ($mustahsilVar ? 6 : 5) . '">Başlık toplamı (SEBO)</th><th class="sayi">' . h($para($b['burut_toplam'])) . '</th>'
                . '<th class="sayi">' . h($paraSifirsiz($b['indirim_toplami'])) . '</th><th></th><th class="sayi">' . h($para($b['kdv_toplami'])) . '</th>'
                . '<th class="sayi">' . h($para($b['net_toplam'])) . '</th><th colspan="2"></th></tr></tfoot></table></div></div>';
        }
        return;
    }

    // ---------------------------------------------------------------- Liste
    $f = sebo_alis_suzgec($_GET);
    $durum = sebo_alis_durum($pdo, $tur);
    echo '<div class="card sebo-palet-durum"><span>Aynada <b>' . $durum['aktif'] . '</b> ' . h($t['ad']) . ($durum['silinen'] ? ' · SEBO\'da silinen ' . $durum['silinen'] : '') . '</span>'
        . '<span>Son senkron: ' . h($tarihSaat($durum['son_damga'])) . '</span><span>Son tam okuma: ' . h($tarihSaat($durum['son_tam'])) . '</span>'
        . ($esleCan ? '<a href="sebo_esleme.php">SEBO Eşleme →</a>' : '') . '</div>';
    if ($durum['gunce'] === null) {
        echo '<div class="card sebo-uyari">Köprü ajanı bu belgeleri henüz okumadı. İlk tam okuma, köprü programı ' . ($satis ? '1.10.0' : ($fatura ? '1.8.0' : '1.9.0')) . ' ya da üstü çalıştığında otomatik yapılır.</div>';
    }

    $tipSec = '<option value="">Tümü</option>';
    foreach (SEBO_ALIS_FATURA_TIPLERI as $k => $ad) $tipSec .= '<option value="' . $k . '"' . ($f['tip'] === (string)$k ? ' selected' : '') . '>' . h($ad) . '</option>';
    echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec">'
        . '<label>Başlangıç <input type="date" name="bas" value="' . h($f['bas']) . '"></label>'
        . '<label>Bitiş <input type="date" name="bit" value="' . h($f['bit']) . '"></label>'
        . '<label>Belge no <input type="text" name="belge" value="' . h($f['belge']) . '" inputmode="numeric" maxlength="12" data-buyuk-harf="hayir"></label>'
        . '<label>Cari <input type="search" name="cari" value="' . h($f['cari']) . '" maxlength="60" placeholder="Ünvan / kod"></label>'
        . ($fatura ? '<label>Fatura tipi <select name="tip">' . $tipSec . '</select></label>' : '')
        . '<label class="sebo-kucuk"><input type="checkbox" name="silinen" value="1"' . ($f['silinen'] ? ' checked' : '') . '> SEBO\'da silinenler</label>'
        . '<button class="btn btn-primary" type="submit">Getir</button></form>';

    $l = sebo_alis_liste($pdo, $f, $tur);
    $c = sebo_palet_kart_cozum($pdo, $l['satirlar'], [['cari', 'cari_ref']]);
    $sayfaSay = max(1, (int)ceil($l['adet_baslik'] / SEBO_ALIS_SAYFA));
    echo '<div class="card"><p class="muted sebo-palet-ozet">' . $l['adet_baslik'] . ' ' . h($t['ad']) . ($sayfaSay > 1 ? ' · sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay : '') . '</p>';
    if (!$l['satirlar']) {
        echo '<p class="muted">Bu süzgeçte ' . h($t['ad']) . ' yok. Tarih aralığını genişletin ya da belge numarasıyla arayın.</p></div>';
    } else {
        $eVar = $fatura && array_filter($l['satirlar'], static fn(array $r): bool => $eDurum($r) !== '') !== [];   // e-Durum sütunu yalnız dolu satır varsa
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-alis-tablo"><thead><tr>'
            . '<th>Tarih</th><th class="sayi">Belge No</th><th class="sayi">Sayfa</th>' . ($fatura ? '<th>F.Tipi</th>' : '') . ($eVar ? '<th>e-Durum</th>' : '') . '<th>Kodu</th><th>Ünvanı</th>'
            . '<th class="sayi">' . ($fatura ? 'Fatura Toplamı' : 'Belge Toplamı') . '</th><th class="sayi">' . ($satis ? 'Tahsil Edilecek' : 'Ödenecek Toplam') . '</th><th class="sayi">Brüt</th><th class="sayi">İndirim</th><th class="sayi">Matrah</th>'
            . '<th class="sayi">Rüsum</th><th class="sayi">KDV</th><th class="sayi">KDV Tev.</th><th>Açıklama</th>'
            . '</tr></thead><tbody>';
        foreach ($l['satirlar'] as $r) {
            $sinif = trim(((int)$r['silindi'] === 1 ? 'sebo-silindi' : '') . ((int)$r['iptal'] === 1 ? ' sebo-iptal' : ''));
            echo '<tr class="' . $sinif . '">'
                . '<td>' . h($gun($r['tarih'])) . '</td>'
                . '<td class="sayi"><a href="' . h($url) . '?ref=' . (int)$r['sebo_ref'] . '">' . h((string)($r['belge_no'] ?? '')) . '</a>' . $rozetler($r) . '</td>'
                . '<td class="sayi">' . h((string)($r['sayfa'] ?? '')) . '</td>'
                . ($fatura ? '<td>' . h(sebo_alis_tip_ad($r['fatura_tipi'])) . '</td>' : '')
                . ($eVar ? '<td>' . h($eDurum($r)) . '</td>' : '')
                . '<td>' . h($kartKod($c, 'cari', $r['cari_ref'])) . '</td>'
                . '<td class="sebo-unvan">' . $kartHucre($c, 'cari', $r['cari_ref']) . '</td>'
                . '<td class="sayi"><b>' . h($para($r['fatura_toplami'])) . '</b></td>'
                . '<td class="sayi">' . h($para($r['belge_toplami'])) . '</td>'
                . '<td class="sayi">' . h($para($r['burut_toplam'])) . '</td>'
                . '<td class="sayi">' . h($paraSifirsiz($r['indirim_toplami'])) . '</td>'
                . '<td class="sayi">' . h($para($r['matrah_toplami'])) . '</td>'
                . '<td class="sayi">' . h($paraSifirsiz($r['rusum_toplami'])) . '</td>'
                . '<td class="sayi">' . h($para($r['kdv_toplami'])) . '</td>'
                . '<td class="sayi">' . h($paraSifirsiz($r['kdv_tev_toplami'])) . '</td>'
                . '<td>' . h((string)$r['aciklama']) . '</td></tr>';
        }
        $tp = $l['toplam'];
        echo '</tbody><tfoot><tr><th colspan="' . (5 + ($fatura ? 1 : 0) + ($eVar ? 1 : 0)) . '">Toplam (' . $tp['fatura'] . ' belge; iptal ve silinen hariç)</th>'
            . '<th class="sayi">' . h($para($tp['fatura_toplami'])) . '</th><th class="sayi">' . h($para($tp['belge_toplami'])) . '</th>'
            . '<th class="sayi">' . h($para($tp['burut_toplam'])) . '</th><th class="sayi">' . h($para($tp['indirim_toplami'])) . '</th>'
            . '<th class="sayi">' . h($para($tp['matrah_toplami'])) . '</th><th class="sayi">' . h($para($tp['rusum_toplami'])) . '</th>'
            . '<th class="sayi">' . h($para($tp['kdv_toplami'])) . '</th><th class="sayi">' . h($para($tp['kdv_tev_toplami'])) . '</th><th></th></tr></tfoot></table></div>';
        if ($sayfaSay > 1) {
            $q = static fn(int $s): string => $url . '?' . http_build_query(array_filter(['bas' => $f['bas'], 'bit' => $f['bit'], 'belge' => $f['belge'], 'cari' => $f['cari'], 'tip' => $f['tip'], 'silinen' => $f['silinen'] ? 1 : null, 'sayfa' => $s], static fn($v) => $v !== null && $v !== ''));
            echo '<nav class="sebo-sayfalama" aria-label="Sayfalar">'
                . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
                . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
        }
        echo '</div>';
    }
    echo '<p class="muted">Toplamlar süzgeçteki TÜM belgeleri kapsar (TL).' . ($fatura ? ' Belge ' . $odemeSi . ' yalnız faturaya bağlı ilk ' . ($satis ? 'tahsilattır' : 'ödemedir') . '; sonradan yapılan ' . ($satis ? 'tahsilatlar' : 'ödemeler') . ' ve kalan ' . ($satis ? 'alacak' : 'borç') . ' SEBO\'da cari hareketlerinden hesaplanır' . (muhasebe_sayfa_can('sebo_cari_hareketler') ? ' (<a href="sebo_cari_hareketler.php">SEBO Cari Hareketleri</a>)' : '') . '.' : '') . '</p>';
}
