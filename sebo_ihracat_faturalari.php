<?php
// =========================================================
// sebo_ihracat_faturalari.php — SEBO İhracat Faturaları: SEBO ihracat faturalarının (ve maliyetlerinin) SALT OKUNUR ikizi. YALNIZ GET.
//   Liste: ?bas=&bit= (varsayılan son 30 gün) · ?belge= / ?fatura= (tarihleri geçersiz kılar) · ?cari= · ?takip= · ?silinen=1 · ?sayfa=
//   Ayrıntı: ?ref=<SEBO REF> — satırlar (bağlı araç yüklemesi), maliyet dökümü (A ürün · B ambalaj · C palet · D ortak) ve tutarlılık.
// Veri: köprü ajanının aynaladığı sebo_ihracat_faturalari + _fatura_detaylari + _fatura_maliyetleri (SEBO'daki gibi; düzenleme/silme YOK).
// Kapı: muhasebe_sayfa_can('sebo_ihracat_faturalari') — Roller › muhasebe.sebo_ihracat_faturalari.read (VARSAYILAN KAPALI; yönetici her zaman).
// Maliyet sütunu + maliyet dökümü ayrıca içerik anahtarı ui.sebo.fatura_maliyet (VARSAYILAN KAPALI) — sebo_fatura_maliyet_can().
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_ihracat_faturalari')) { forbidden(); }   // = sebo_fatura_can()
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO İhracat Faturaları');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO İhracat Faturaları</h1><p class="muted">SEBO\'daki ihracat faturalarının salt okunur ikizi. Kayıtlar SEBO\'da değişir; burada düzenlenmez.</p></div>';

if (!sebo_kopru_hazir($pdo) || !sebo_fatura_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO ihracat faturası aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$maliyetCan = sebo_fatura_maliyet_can();
$yuklemeCan = muhasebe_sayfa_can('sebo_yukleme_fisleri');
$esleCan = muhasebe_sayfa_can('sebo_esleme');
$tarihSaat = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
$gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$ondalik = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, ',', '.'), '0'), ',');
$para = static fn(mixed $v): string => sebo_fatura_para($v);
/** SEBO kart hücresi: SEBO adı + altında bizim eşleşen kart ya da "eşlenmemiş". 0 / boş = yok. */
$kartHucre = static function (array $c, string $tur, mixed $ref, bool $esleme = true): string {
    if ($ref === null || $ref === '' || (is_numeric($ref) && (int)$ref <= 0)) return '<span class="muted">—</span>';
    $k = $c[$tur][(string)(int)$ref] ?? null;
    if ($k === null) return '<span class="sebo-eksik" title="SEBO kart listesinde yok">#' . h((string)$ref) . '</span>';
    return h($k['ad'] !== '' ? $k['ad'] : $k['kod']) . ($k['silindi'] ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da yok</span>' : '')
        . (!$esleme ? '' : '<br>' . ($k['eslesen'] !== null ? '<span class="sebo-yerel">↳ ' . h($k['eslesen']) . '</span>' : '<span class="sebo-rozet sebo-yok">eşlenmemiş</span>'));
};
$rozetler = static fn(array $r): string => ((int)$r['iptal'] === 1 ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '')
    . ((int)$r['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da silindi</span>' : '');
$no = static fn(mixed $v): string => (int)($v ?? 0) > 0 ? (string)(int)$v : '';   // SEBO 0 = numara verilmemiş
$doviz = static fn(array $r): string => (string)$r['dov_kodu'] !== '' ? (string)$r['dov_kodu'] : ((int)($r['dov_ref'] ?? 0) > 0 ? '#' . (int)$r['dov_ref'] : '');

// ---------------------------------------------------------------- Ayrıntı
$ref = isset($_GET['ref']) && is_string($_GET['ref']) && ctype_digit($_GET['ref']) ? (int)$_GET['ref'] : 0;
if ($ref > 0) {
    $y = sebo_fatura_detay($pdo, $ref);
    echo '<p><a href="sebo_ihracat_faturalari.php">← İhracat faturaları</a></p>';
    if ($y === null) {
        echo '<div class="card"><p>Bu SEBO kaydı aynada yok.</p></div></div>';
        render_footer();
        exit;
    }
    $b = $y['baslik'];
    $dv = $doviz($b);
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar'], $maliyetCan ? $y['maliyet'] : []), sebo_fatura_kart_alanlari());
    echo '<div class="card sebo-yukleme-baslik"><h2>Fatura ' . h((string)($b['belge_no'] ?? '')) . $rozetler($b) . '</h2><dl class="sebo-yukleme-bilgi">'
        . '<div><dt>Tarih</dt><dd>' . h($gun($b['tarih'])) . '</dd></div>'
        . '<div><dt>Fatura No</dt><dd>' . ($no($b['fatura_no']) !== '' ? h($no($b['fatura_no'])) : '<span class="muted">—</span>') . '</dd></div>'
        . '<div><dt>Cari</dt><dd>' . $kartHucre($c, 'cari', $b['cari_ref']) . '</dd></div>'
        . '<div><dt>Takip No / GÇB No</dt><dd>' . h(trim((string)$b['takip_no'] . ' / ' . (string)$b['gcb_no'], ' /')) . '</dd></div>'
        . '<div><dt>Gönderici</dt><dd>' . h((string)$b['gonderici']) . '</dd></div>'
        . '<div><dt>Çıkış / Teslim yeri</dt><dd>' . h(trim((string)$b['cikis_yeri'] . ' → ' . (string)$b['teslim_yeri'], ' →')) . '</dd></div>'
        . '<div><dt>Teslim şekli</dt><dd>' . h((string)$b['teslim_kodu']) . '</dd></div>'
        . '<div><dt>Döviz / Kur</dt><dd>' . h($dv) . ($b['dov_kuru'] !== null ? ' · ' . h($ondalik($b['dov_kuru'])) : '') . '</dd></div>'
        . '<div><dt>Tutar</dt><dd><b>' . h($para($b['tutar'])) . '</b> ' . h($dv) . '</dd></div>'
        . '<div><dt>KDV</dt><dd>' . h($para($b['kdv_tutari'])) . ' <span class="muted">(%' . h(sebo_fatura_oran($b['kdv_orani'])) . ')</span></dd></div>'
        . '<div><dt>TL Tutar</dt><dd>' . (sebo_fatura_kur_yok($b) ? '<span class="sebo-rozet sebo-gecikmeli">kur yok</span> <span class="muted">SEBO\'da kur girilmemiş; TL karşılığı hesaplanamaz</span>' : h($para(sebo_fatura_tl_tutar($b))) . ' TL') . '</dd></div>'
        . ($maliyetCan ? '<div><dt>Maliyet</dt><dd><b>' . h($para($b['maliyet_tutar'])) . '</b> TL</dd></div>' : '')
        . '<div><dt>Avans</dt><dd>' . h($para($b['avans'])) . '</dd></div>'
        . '<div><dt>Açıklama</dt><dd>' . h((string)$b['aciklama']) . '</dd></div>'
        . '<div><dt>Şube</dt><dd>' . $kartHucre($c, 'sube', $b['sube_ref']) . '</dd></div>'
        . '<div><dt>Kullanıcı</dt><dd>' . h((string)$b['user_name']) . ' · ' . h(trim((string)$b['user_act'])) . '<br><span class="muted">' . h($tarihSaat($b['user_time'])) . '</span></dd></div>'
        . '<div><dt>SEBO Ref</dt><dd><code>' . (int)$b['sebo_ref'] . '</code></dd></div>'
        . '</dl></div>';
    $denetim = $maliyetCan ? $y['denetim'] : sebo_fatura_denetim($b, $y['satirlar'], [], sebo_yukleme_hazir($pdo), false);
    if ($denetim) {
        echo '<div class="card"><h3>Tutarlılık (SEBO toplam kuralı aynada)</h3><ul class="sebo-yukleme-denetim">';
        foreach ($denetim as $dn) {
            echo '<li class="' . ($dn['ok'] ? 'sebo-ok' : 'sebo-hata') . '">' . ($dn['ok'] ? '✓ ' : '✗ ') . h($dn['ad']) . ' <span class="muted">(' . h($dn['deger']) . ')</span></li>';
        }
        echo '</ul></div>';
    }
    echo '<div class="card"><h3>Satırlar (' . count($y['satirlar']) . ')</h3>';
    if (!$y['satirlar']) {
        echo '<p class="muted">' . ((int)$b['iptal'] === 1 ? 'İptal edilen faturanın satırları SEBO\'da silinir.' : 'Satır yok.') . '</p></div>';
    } else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-fatura-tablo"><thead><tr>'
            . '<th class="sayi">#</th><th>Araç yüklemesi</th><th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th>'
            . '<th class="sayi">Safi</th><th class="sayi">Fire</th><th class="sayi">Net</th><th class="sayi">Fiyat</th><th class="sayi">Tutar</th>' . ($maliyetCan ? '<th class="sayi">Maliyet fiyatı</th>' : '') . '<th class="sayi">Ref</th>'
            . '</tr></thead><tbody>';
        foreach ($y['satirlar'] as $r) {
            $ykRef = (int)($r['yukleme_ref'] ?? 0);
            if ($ykRef <= 0) $yk = '<span class="muted">bağsız</span>';
            elseif ($r['yk_belge_no'] === null) $yk = '<span class="sebo-eksik" title="Araç yüklemesi aynada yok">ref ' . $ykRef . '</span>';
            else {
                $etiket = h((string)$r['yk_belge_no']) . ((string)($r['yk_plaka'] ?? '') !== '' ? ' · ' . h((string)$r['yk_plaka']) : '');
                $ftr = (int)($r['yk_ftr_ref'] ?? 0);
                $yk = ($yuklemeCan ? '<a href="sebo_yukleme_fisleri.php?ref=' . $ykRef . '">' . $etiket . '</a>' : $etiket)
                    . ((int)$r['yk_silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">silindi</span>' : '')
                    . ($ftr === (int)$b['sebo_ref'] ? '' : ($ftr === 0 ? ' <span class="sebo-rozet sebo-gecikmeli" title="Yükleme aynası henüz tazelenmedi">işaret bekliyor</span>'
                        : ' <span class="sebo-rozet sebo-yok" title="Yükleme aynada başka bir faturaya bağlı">bağ farklı</span>'));
            }
            echo '<tr><td class="sayi">' . h((string)($r['satir_no'] ?? '')) . '</td><td>' . $yk . '</td>'
                . '<td>' . $kartHucre($c, 'stok', $r['stok_ref']) . '</td><td>' . $kartHucre($c, 'ambalaj', $r['ambalaj_ref']) . '</td>'
                . '<td class="sayi">' . h(sebo_palet_kg($r['palet'])) . '</td><td class="sayi">' . h(sebo_palet_kg($r['adet'])) . '</td>'
                . '<td class="sayi">' . h(sebo_palet_kg($r['darali'])) . '</td><td class="sayi">' . h(sebo_palet_kg($r['dara'])) . '</td>'
                . '<td class="sayi">' . h(sebo_palet_kg($r['safi'])) . '</td><td class="sayi">' . h(sebo_palet_kg($r['fire'])) . '</td><td class="sayi"><b>' . h(sebo_palet_kg($r['net'])) . '</b></td>'
                . '<td class="sayi">' . h($ondalik($r['fiyat'])) . '</td><td class="sayi">' . h($para($r['tutar'])) . '</td>'
                . ($maliyetCan ? '<td class="sayi">' . h($ondalik($r['maliyet_fiyat'])) . '</td>' : '')
                . '<td class="sayi"><code>' . (int)$r['sebo_ref'] . '</code></td></tr>';
        }
        echo '</tbody><tfoot><tr><th colspan="4">Başlık toplamı (SEBO)</th><th class="sayi">' . h(sebo_palet_kg($b['palet'])) . '</th><th class="sayi">' . h(sebo_palet_kg($b['adet'])) . '</th>'
            . '<th class="sayi">' . h(sebo_palet_kg($b['darali'])) . '</th><th class="sayi">' . h(sebo_palet_kg($b['dara'])) . '</th><th class="sayi">' . h(sebo_palet_kg($b['safi'])) . '</th>'
            . '<th class="sayi">' . h(sebo_palet_kg($b['fire'])) . '</th><th class="sayi">' . h(sebo_palet_kg($b['net'])) . '</th><th></th><th class="sayi">' . h($para($b['tutar'])) . ' ' . h($dv) . '</th>'
            . '<th colspan="' . ($maliyetCan ? 2 : 1) . '"></th></tr></tfoot></table></div></div>';
    }
    if ($maliyetCan) {
        $gruplar = sebo_fatura_maliyet_gruplari($y['maliyet']);
        echo '<div class="card"><h3>Maliyet dökümü <span class="muted">(TL · kalemleri görmek için gruba dokunun)</span></h3>';
        if (!$gruplar) {
            echo '<p class="muted">Bu faturada SEBO maliyet satırı yok.</p>';
        } else {
            echo '<ul class="sebo-fatura-mozet">';
            foreach ($gruplar as $g) echo '<li><span>' . h($g['ad']) . '</span><b>' . h($para($g['tutar'])) . '</b></li>';
            echo '<li class="sebo-fatura-mtoplam"><span>Toplam</span><b>' . h($para(array_sum(array_column($gruplar, 'tutar')))) . '</b></li></ul>';
            foreach ($gruplar as $kod => $g) {
                $tanimTur = match ($kod) { 'B' => 'ambalaj', 'C' => 'palet', default => '' };
                echo '<details class="sebo-fatura-grup"><summary>' . h($g['ad']) . ' <span class="muted">· ' . count($g['satirlar']) . ' kalem · ' . h($para($g['tutar'])) . ' TL</span></summary>'
                    . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr>'
                    . '<th>Kalem</th><th>Ürün</th>' . ($tanimTur !== '' ? '<th>' . ($tanimTur === 'ambalaj' ? 'Ambalaj' : 'Palet') . ' tanımı</th>' : '')
                    . '<th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi">Tutar</th></tr></thead><tbody>';
                foreach ($g['satirlar'] as $m) {
                    echo '<tr><td>' . $kartHucre($c, 'stok', $m['stok_ref'], false) . '</td>'
                        . '<td>' . ((int)($m['urun_ref'] ?? 0) > 0 ? $kartHucre($c, 'stok', $m['urun_ref'], false) : '<span class="muted">Tüm ürünler</span>') . '</td>'
                        . ($tanimTur !== '' ? '<td>' . $kartHucre($c, $tanimTur, $m['tanim_ref'], false) . '</td>' : '')
                        . '<td class="sayi">' . h($ondalik($m['miktar'])) . '</td><td class="sayi">' . h($ondalik($m['fiyat'])) . '</td><td class="sayi">' . h($para($m['tutar'])) . '</td></tr>';
                }
                echo '</tbody></table></div></details>';
            }
        }
        echo '</div>';
    }
    echo '</div>';
    render_footer();
    exit;
}

// ---------------------------------------------------------------- Liste
$f = sebo_fatura_suzgec($_GET);
$durum = sebo_fatura_durum($pdo);
echo '<div class="card sebo-palet-durum"><span>Aynada <b>' . $durum['aktif'] . '</b> fatura' . ($durum['silinen'] ? ' · SEBO\'da silinen ' . $durum['silinen'] : '') . '</span>'
    . '<span>Son senkron: ' . h($tarihSaat($durum['son_damga'])) . '</span><span>Son tam okuma: ' . h($tarihSaat($durum['son_tam'])) . '</span>'
    . ($esleCan ? '<a href="sebo_esleme.php">SEBO Eşleme →</a>' : '') . '</div>';
if ($durum['gunce'] === null) {
    echo '<div class="card sebo-uyari">Köprü ajanı henüz ihracat faturalarını okumadı. İlk tam okuma, ajan 1.6.0 ya da üstü çalıştığında otomatik yapılır.</div>';
}

echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec">'
    . '<label>Başlangıç <input type="date" name="bas" value="' . h($f['bas']) . '"></label>'
    . '<label>Bitiş <input type="date" name="bit" value="' . h($f['bit']) . '"></label>'
    . '<label>Belge no <input type="text" name="belge" value="' . h($f['belge']) . '" inputmode="numeric" maxlength="12" data-buyuk-harf="hayir"></label>'
    . '<label>Fatura no <input type="text" name="fatura" value="' . h($f['fatura']) . '" inputmode="numeric" maxlength="12" data-buyuk-harf="hayir"></label>'
    . '<label>Cari <input type="search" name="cari" value="' . h($f['cari']) . '" maxlength="60" placeholder="Ünvan / kod"></label>'
    . '<label>Takip no <input type="search" name="takip" value="' . h($f['takip']) . '" maxlength="20"></label>'
    . '<label class="sebo-kucuk"><input type="checkbox" name="silinen" value="1"' . ($f['silinen'] ? ' checked' : '') . '> SEBO\'da silinenler</label>'
    . '<button class="btn btn-primary" type="submit">Getir</button></form>';

$l = sebo_fatura_liste($pdo, $f);
$c = sebo_palet_kart_cozum($pdo, $l['satirlar'], [['cari', 'cari_ref']]);
$sayfaSay = max(1, (int)ceil($l['adet_baslik'] / SEBO_FATURA_SAYFA));
echo '<div class="card"><p class="muted sebo-palet-ozet">' . $l['adet_baslik'] . ' fatura' . ($sayfaSay > 1 ? ' · sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay : '') . '</p>';
if (!$l['satirlar']) {
    echo '<p class="muted">Bu süzgeçte fatura yok. Tarih aralığını genişletin ya da belge / fatura numarasıyla arayın.</p></div>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-fatura-tablo"><thead><tr>'
        . '<th>Tarih</th><th class="sayi">Belge No</th><th>Cari</th><th class="sayi">Fatura No</th><th>Takip No</th><th>Gönderici</th><th>Döviz</th>'
        . '<th class="sayi">Fire</th><th class="sayi">Net</th>' . ($maliyetCan ? '<th class="sayi">Maliyet (TL)</th>' : '') . '<th class="sayi">Tutar</th><th class="sayi">TL Tutar</th><th class="sayi">Avans</th>'
        . '<th>Çıkış Yeri</th><th>Teslim Yeri</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th>Açıklama</th><th class="sayi">Ref</th>'
        . '</tr></thead><tbody>';
    foreach ($l['satirlar'] as $r) {
        $sinif = trim(((int)$r['silindi'] === 1 ? 'sebo-silindi' : '') . ((int)$r['iptal'] === 1 ? ' sebo-iptal' : ''));
        echo '<tr class="' . $sinif . '">'
            . '<td>' . h($gun($r['tarih'])) . '</td>'
            . '<td class="sayi"><a href="sebo_ihracat_faturalari.php?ref=' . (int)$r['sebo_ref'] . '">' . h((string)($r['belge_no'] ?? '')) . '</a>' . $rozetler($r) . '</td>'
            . '<td>' . $kartHucre($c, 'cari', $r['cari_ref']) . '</td>'
            . '<td class="sayi">' . h($no($r['fatura_no'])) . '</td>'
            . '<td>' . h((string)$r['takip_no']) . '</td>'
            . '<td>' . h((string)$r['gonderici']) . '</td>'
            . '<td>' . h($doviz($r)) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['fire'])) . '</td>'
            . '<td class="sayi"><b>' . h(sebo_palet_kg($r['net'])) . '</b></td>'
            . ($maliyetCan ? '<td class="sayi">' . h($para($r['maliyet_tutar'])) . '</td>' : '')
            . '<td class="sayi">' . h($para($r['tutar'])) . '</td>'
            . '<td class="sayi">' . (sebo_fatura_kur_yok($r) ? '<span class="sebo-rozet sebo-gecikmeli" title="SEBO\'da kur girilmemiş; TL toplamına girmez">kur yok</span>' : h($para(sebo_fatura_tl_tutar($r)))) . '</td>'
            . '<td class="sayi">' . ((float)($r['avans'] ?? 0) != 0.0 ? h($para($r['avans'])) : '') . '</td>'
            . '<td>' . h((string)$r['cikis_yeri']) . '</td>'
            . '<td>' . h((string)$r['teslim_yeri']) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['palet'])) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['adet'])) . '</td>'
            . '<td>' . h((string)$r['aciklama']) . '</td>'
            . '<td class="sayi"><code>' . (int)$r['sebo_ref'] . '</code></td></tr>';
    }
    $t = $l['toplam'];
    echo '</tbody><tfoot><tr><th colspan="7">Toplam (' . $t['fatura'] . ' fatura; iptal ve silinen hariç' . ($t['kur_yok'] ? '; kuru girilmemiş ' . $t['kur_yok'] . ' döviz faturası TL tutara girmedi' : '') . ')</th>'
        . '<th class="sayi">' . h(sebo_palet_kg($t['fire'])) . '</th><th class="sayi">' . h(sebo_palet_kg($t['net'])) . '</th>'
        . ($maliyetCan ? '<th class="sayi">' . h($para($t['maliyet'])) . '</th>' : '')
        . '<th class="sayi muted">döviz ayrı ↓</th><th class="sayi">' . h($para($t['tl_tutar'])) . '</th><th colspan="3"></th>'
        . '<th class="sayi">' . h(sebo_palet_kg($t['palet'])) . '</th><th class="sayi">' . h(sebo_palet_kg($t['adet'])) . '</th><th colspan="2"></th></tr></tfoot></table></div>';
    if ($sayfaSay > 1) {
        $q = static fn(int $s): string => 'sebo_ihracat_faturalari.php?' . http_build_query(array_filter(['bas' => $f['bas'], 'bit' => $f['bit'], 'belge' => $f['belge'], 'fatura' => $f['fatura'], 'cari' => $f['cari'], 'takip' => $f['takip'], 'silinen' => $f['silinen'] ? 1 : null, 'sayfa' => $s], static fn($v) => $v !== null && $v !== ''));
        echo '<nav class="sebo-sayfalama" aria-label="Sayfalar">'
            . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
            . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
    }
    if ($l['doviz']) {
        echo '<h3>Döviz bazında toplam</h3><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Döviz</th><th class="sayi">Fatura</th><th class="sayi">Tutar</th><th class="sayi">KDV</th><th class="sayi">Avans</th></tr></thead><tbody>';
        foreach ($l['doviz'] as $d) {
            echo '<tr><td>' . h((string)$d['dov_kodu'] !== '' ? (string)$d['dov_kodu'] : '—') . '</td><td class="sayi">' . (int)$d['fatura'] . '</td><td class="sayi">' . h($para($d['tutar'])) . '</td>'
                . '<td class="sayi">' . h($para($d['kdv'])) . '</td><td class="sayi">' . h($para($d['avans'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';
}
echo '<p class="muted">Toplamlar süzgeçteki TÜM faturaları kapsar. Döviz tutarları para birimine göre ayrı toplanır; TL Tutar = tutar × kur + KDV (SEBO "TLTutar")'
    . ($maliyetCan ? ', maliyet SEBO\'da her zaman TL\'dir' : '') . '. KG tam sayıya yuvarlanarak gösterilir; ayna SEBO\'daki değeri saklar.</p>';
echo '</div>';
render_footer();
