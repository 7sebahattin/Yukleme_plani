<?php
// =========================================================
// config/yukleme_sebo_ekran.php — Yükleme Planları (SEBO görünümü). YALNIZ records.php içinden; YALNIZ GET, yalnız okur.
//   Liste: SEBO araç yüklemeleri (IHRACATYUKLEME aynası) — Atlas "Araç Yükleme Fişleri" sütunları, eşleme başlangıcından beri.
//     ?bas=&bit=&belge=&parti=&cari=&plaka=&sayfa=
//   Ayrıntı: ?ref=<SEBO REF> — palet satırları, her satırın bizdeki palet fişi, ürün/ambalaj özeti.
// Araç yüklemesi SEBO'da yapılır ve buraya kendiliğinden gelir; bu ekranda ekleme/düzenleme/silme YOKTUR.
// SEBO dışı eski yükleme kayıtları: records.php?eski=1 (eski liste; hiçbir kayıt silinmedi).
// Kapı: records.php sayfa kapısı + sebo_ye_gorebilir() (yönetici ya da muhasebe.sebo_yukleme_fisleri.read, depo kısıtsız; VARSAYILAN KAPALI — diğerleri eski listeyi görür).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
if (!isset($auth_user)) { http_response_code(404); exit; }

$pdo = db();
header('Cache-Control: no-store');

$ysGun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$ysSaat = static fn(?string $t): string => ($t ?? '') === '' ? '' : date('d.m.Y H:i', (int)strtotime((string)$t));
$ysKg = static fn(mixed $v): string => sebo_palet_kg($v);
/** SEBO kart adı (yoksa #ref); bizde eşlenmemişse küçük rozet. */
$ysKart = static function (array $c, string $tur, mixed $ref, bool $rozet = true): string {
    if ($ref === null || $ref === '' || (int)$ref === 0) return '<span class="muted">—</span>';
    $k = $c[$tur][(string)(int)$ref] ?? null;
    if ($k === null) return '<span class="sebo-eksik" title="SEBO kart listesinde yok">#' . (int)$ref . '</span>';
    $ad = h($k['ad'] !== '' ? $k['ad'] : $k['kod']);
    if ($k['eslesen'] !== null) return '<span title="Bizde: ' . h($k['eslesen']) . '">' . $ad . '</span>';
    return $ad . ($rozet ? ' <span class="sebo-rozet sebo-yok" title="Bu SEBO kartı bizde eşlenmemiş">eşlenmemiş</span>' : '');
};
$ysEskiSay = sebo_ye_eski_sayi($pdo);
$ysKilit = sebo_ye_kilit_sayi($pdo);

render_header('Yükleme Planları');
render_flash();
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa ys-sayfa">';
echo '<div class="sebo-baslik"><h1>Yükleme Planları</h1><p class="muted">Araç yüklemeleri SEBO\'dan gelir: SEBO\'da yapılan araç yüklemesi buraya kendiliğinden düşer, '
    . 'satırlarındaki palet fişleri bizde "yüklendi" olarak kilitlenir. Bu ekranda ekleme ya da düzeltme yapılmaz.</p></div>';

// ---------------------------------------------------------------- Ayrıntı
$ysRef = isset($_GET['ref']) && is_string($_GET['ref']) && ctype_digit($_GET['ref']) ? (int)$_GET['ref'] : 0;
if ($ysRef > 0) {
    $y = sebo_ye_satirlar($pdo, $ysRef);
    echo '<p><a href="records.php">← Yükleme Planları</a></p>';
    if ($y === null) {
        echo '<div class="card"><p>Bu araç yüklemesi SEBO aynasında yok ya da SEBO\'da silinmiş.</p></div></div>';
        render_footer();
        exit;
    }
    $b = $y['baslik'];
    $alanlar = array_merge(sebo_yukleme_kart_alanlari(), [['depo', 'depo_ref']]);
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar']), $alanlar);
    $iptal = (int)$b['iptal'] === 1;
    // "yüklendi" rozeti yalnız kilidi koyan yüklemede: iptal edilmemiş ve eşleme başlangıcından sonraki yükleme.
    $ysBas = function_exists('sebo_pe_baslangic') ? sebo_pe_baslangic($pdo) : '2026-10-01';
    $ysKilitler = !$iptal && ((string)($b['tarih'] ?? '') === '' || substr((string)$b['tarih'], 0, 10) >= $ysBas);
    $acik = trim((string)$b['aciklama'] . ((string)$b['aciklama2'] !== '' ? ' · ' . (string)$b['aciklama2'] : ''), ' ·');
    echo '<div class="card sebo-yukleme-baslik"><h2>Araç Yükleme ' . h((string)($b['belge_no'] ?? '')) . ($iptal ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '') . '</h2>'
        . '<dl class="sebo-yukleme-bilgi">'
        . '<div><dt>Tarih</dt><dd>' . h($ysGun($b['tarih'])) . '</dd></div>'
        . '<div><dt>Cari</dt><dd>' . $ysKart($c, 'cari', $b['cari_ref']) . '</dd></div>'
        . '<div><dt>Parti No</dt><dd>' . h((string)$b['parti_no']) . '</dd></div>'
        . '<div><dt>Nakliyatçı</dt><dd>' . $ysKart($c, 'cari', $b['nakliyatci_ref']) . '</dd></div>'
        . '<div><dt>Şoför</dt><dd>' . h((string)$b['sofor']) . '</dd></div>'
        . '<div><dt>Plaka / Dorse</dt><dd>' . h(trim($b['plaka'] . ' / ' . $b['dorse'], ' /')) . '</dd></div>'
        . '<div><dt>Depo</dt><dd>' . $ysKart($c, 'depo', $b['depo_ref']) . '</dd></div>'
        . '<div><dt>Şube</dt><dd>' . $ysKart($c, 'sube', $b['sube_ref']) . '</dd></div>'
        . '<div><dt>Açıklama</dt><dd>' . ($acik !== '' ? h($acik) : '<span class="muted">—</span>') . '</dd></div>'
        . '<div><dt>İşlem</dt><dd>' . h(trim((string)$b['user_act'])) . ' · ' . h((string)$b['user_name']) . '<br><span class="muted">' . h($ysSaat($b['user_time'])) . '</span></dd></div>'
        . '<div><dt>Ref</dt><dd><code>' . (int)$b['sebo_ref'] . '</code>' . ((int)($b['ftr_ref'] ?? 0) > 0 ? ' · İF Ref <code>' . (int)$b['ftr_ref'] . '</code>' : '') . '</dd></div>'
        . '</dl></div>';

    echo '<div class="card"><h3>Paletler (' . count($y['satirlar']) . ')</h3>';
    if (!$y['satirlar']) {
        echo '<p class="muted">' . ($iptal ? 'İptal edilen araç yüklemesinin satırları SEBO\'da silinir; palet fişlerinin kilidi açılır.' : 'Satır yok.') . '</p></div>';
    } else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart ys-satir-tablo"><thead><tr>'
            . '<th class="sayi">Pl.No</th><th>Palet Fişi (SEBO)</th><th>Bizdeki palet fişi</th><th>Ürün</th><th>Ambalaj</th><th>Palet</th>'
            . '<th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th><th>Açıklama</th>'
            . '</tr></thead><tbody>';
        foreach ($y['satirlar'] as $s) {
            $pfRef = (int)($s['paletfisi_ref'] ?? 0);
            $sebo = $pfRef <= 0 ? '<span class="muted">bağsız</span>'
                : ($s['pf_belge_no'] === null ? '<span class="sebo-eksik" title="Palet fişi SEBO aynasında yok">ref ' . $pfRef . '</span>' : h((string)$s['pf_belge_no']));
            $rid = $s['pf_bizde'] === null ? 0 : (int)$s['pf_bizde'];
            if ($rid > 0) $bizde = '<a href="record_view.php?id=' . $rid . '">' . $rid . '</a>' . ($ysKilitler ? ' <span class="sebo-rozet sebo-cevrimici">yüklendi</span>' : '');
            elseif ($pfRef > 0 && (string)($s['pf_bag_durum'] ?? '') === 'eslesmedi') $bizde = '<span class="sebo-rozet sebo-gecikmeli" title="Palet fişinin kartları bizde eşlenmemiş">eşleşmedi</span>';
            elseif ($pfRef > 0) $bizde = '<span class="sebo-rozet sebo-yok">bizde yok</span>';
            else $bizde = '<span class="muted">—</span>';
            echo '<tr><td class="sayi">' . h((string)($s['satir_no'] ?? '')) . '</td><td>' . $sebo . '</td><td>' . $bizde . '</td>'
                . '<td>' . $ysKart($c, 'stok', $s['stok_ref'], false) . '</td><td>' . $ysKart($c, 'ambalaj', $s['ambalaj_ref'], false) . '</td>'
                . '<td>' . $ysKart($c, 'palet', $s['palet_ref'], false) . '</td>'
                . '<td class="sayi">' . h($ysKg($s['adet'])) . '</td><td class="sayi">' . h($ysKg($s['darali'])) . '</td>'
                . '<td class="sayi">' . h($ysKg($s['dara'])) . '</td><td class="sayi"><b>' . h($ysKg($s['safi'])) . '</b></td>'
                . '<td>' . h((string)$s['aciklama']) . '</td></tr>';
        }
        echo '</tbody><tfoot><tr><th colspan="6">Toplam (SEBO)</th><th class="sayi">' . h($ysKg($b['adet'])) . '</th><th class="sayi">' . h($ysKg($b['darali'])) . '</th>'
            . '<th class="sayi">' . h($ysKg($b['dara'])) . '</th><th class="sayi">' . h($ysKg($b['safi'])) . '</th><th></th></tr></tfoot></table></div></div>';

        echo '<div class="card"><h3>Ürün / ambalaj özeti</h3><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart ys-ozet-tablo"><thead><tr>'
            . '<th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th>'
            . '</tr></thead><tbody>';
        foreach ($y['ozet'] as $o) {
            echo '<tr><td>' . $ysKart($c, 'stok', $o['stok_ref'], false) . '</td><td>' . $ysKart($c, 'ambalaj', $o['ambalaj_ref'], false) . '</td>'
                . '<td class="sayi">' . (int)$o['palet'] . '</td><td class="sayi">' . h($ysKg($o['adet'])) . '</td><td class="sayi">' . h($ysKg($o['darali'])) . '</td>'
                . '<td class="sayi">' . h($ysKg($o['dara'])) . '</td><td class="sayi"><b>' . h($ysKg($o['safi'])) . '</b></td></tr>';
        }
        echo '</tbody></table></div></div>';
    }
    echo '</div>';
    render_footer();
    exit;
}

// ---------------------------------------------------------------- Liste
$f = sebo_ye_suzgec($pdo, $_GET);
$l = sebo_ye_liste($pdo, $f);
$c = sebo_palet_kart_cozum($pdo, $l['satirlar'], array_merge(sebo_yukleme_kart_alanlari(), [['depo', 'depo_ref']]));
$sayfaSay = max(1, (int)ceil($l['adet'] / SEBO_YE_SAYFA));

$bilgi = [];
$bilgi[] = '<span>' . $l['canli'] . ' araç yüklemesi' . ($l['adet'] > $l['canli'] ? ' (+' . ($l['adet'] - $l['canli']) . ' iptal)' : '') . ' · ' . h($ysGun($f['bas'])) . ($f['bit'] !== '' ? ' – ' . h($ysGun($f['bit'])) : ' sonrası') . '</span>';
if ($ysKilit !== null) $bilgi[] = '<span>Yüklendi olarak kilitli palet fişi: <b>' . $ysKilit . '</b></span>';
elseif (is_admin()) $bilgi[] = '<span class="sebo-eksik">Palet fişi kilidi için Şema Migrasyon › <a href="migrate.php#sebo-palet-esleme">SEBO Palet Eşleme</a> kartını çalıştırın.</span>';
if ($ysEskiSay > 0) $bilgi[] = '<a href="records.php?eski=1">SEBO dışı eski kayıtlar (' . $ysEskiSay . ') →</a>';
echo '<div class="card sebo-palet-durum">' . implode('', $bilgi) . '</div>';

echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec" action="records.php">'
    . '<label>Başlangıç <input type="date" name="bas" value="' . h($f['bas']) . '"></label>'
    . '<label>Bitiş <input type="date" name="bit" value="' . h($f['bit']) . '"></label>'
    . '<label>Belge no <input type="text" name="belge" value="' . h($f['belge']) . '" inputmode="numeric" maxlength="12" data-buyuk-harf="hayir"></label>'
    . '<label>Parti <input type="search" name="parti" value="' . h($f['parti']) . '" maxlength="40"></label>'
    . '<label>Cari <input type="search" name="cari" value="' . h($f['cari']) . '" maxlength="60" placeholder="Cari / nakliyatçı"></label>'
    . '<label>Plaka <input type="search" name="plaka" value="' . h($f['plaka']) . '" maxlength="20"></label>'
    . '<button class="btn btn-primary" type="submit">Getir</button></form>';

echo '<div class="card">';
if (!$l['satirlar']) {
    echo '<p class="muted">Bu süzgeçte araç yüklemesi yok.</p>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart ys-tablo"><thead><tr>'
        . '<th>Tarih</th><th class="sayi">Belge No</th><th>Cari Ünvanı</th><th>Parti No</th><th>Nakliyeci</th><th>Şoför</th><th>Plaka</th><th>Dorse</th><th>Depo</th>'
        . '<th class="sayi">İF Ref</th><th class="sayi">Bİ Ref</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th>'
        . '<th>Açıklama</th><th class="sayi">Ref</th><th>Şube</th><th>İşlem</th><th>Kullanıcı</th><th>İ.Zamanı</th><th>Palet fişi</th>'
        . '</tr></thead><tbody>';
    foreach ($l['satirlar'] as $r) {
        $iptal = (int)$r['iptal'] === 1;
        $acik = trim((string)$r['aciklama'] . ((string)$r['aciklama2'] !== '' ? ' · ' . (string)$r['aciklama2'] : ''), ' ·');
        $satirSay = (int)$r['satir_say'];
        $bizde = (int)$r['bizde_say'];
        $bag = $satirSay === 0 ? '<span class="muted">—</span>'
            : ($bizde === $satirSay ? '<span class="sebo-rozet sebo-cevrimici" title="Bizdeki palet fişi / SEBO satırı">' . $bizde . ' / ' . $satirSay . '</span>'
                : '<span class="sebo-rozet sebo-gecikmeli" title="Bizdeki palet fişi / SEBO satırı">' . $bizde . ' / ' . $satirSay . '</span>');
        $refNum = static fn(mixed $v): string => (int)($v ?? 0) > 0 ? '<code>' . (int)$v . '</code>' : '<span class="muted">—</span>';
        echo '<tr class="' . ($iptal ? 'sebo-iptal' : '') . '">'
            . '<td>' . h($ysGun($r['tarih'])) . '</td>'
            . '<td class="sayi"><a href="records.php?ref=' . (int)$r['sebo_ref'] . '">' . h((string)($r['belge_no'] ?? '')) . '</a>' . ($iptal ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '') . '</td>'
            . '<td>' . $ysKart($c, 'cari', $r['cari_ref']) . '</td>'
            . '<td>' . h((string)$r['parti_no']) . '</td>'
            . '<td>' . $ysKart($c, 'cari', $r['nakliyatci_ref'], false) . '</td>'
            . '<td>' . h((string)$r['sofor']) . '</td>'
            . '<td>' . h((string)$r['plaka']) . '</td>'
            . '<td>' . h((string)$r['dorse']) . '</td>'
            . '<td>' . $ysKart($c, 'depo', $r['depo_ref'], false) . '</td>'
            . '<td class="sayi">' . $refNum($r['ftr_ref']) . '</td>'
            . '<td class="sayi">' . $refNum($r['bek_ref']) . '</td>'
            . '<td class="sayi">' . h($ysKg($r['palet'])) . '</td>'
            . '<td class="sayi">' . h($ysKg($r['adet'])) . '</td>'
            . '<td class="sayi">' . h($ysKg($r['darali'])) . '</td>'
            . '<td class="sayi">' . h($ysKg($r['dara'])) . '</td>'
            . '<td class="sayi"><b>' . h($ysKg($r['safi'])) . '</b></td>'
            . '<td>' . h($acik) . '</td>'
            . '<td class="sayi"><code>' . (int)$r['sebo_ref'] . '</code></td>'
            . '<td>' . $ysKart($c, 'sube', $r['sube_ref'], false) . '</td>'
            . '<td>' . h(trim((string)$r['user_act'])) . '</td>'
            . '<td>' . h((string)$r['user_name']) . '</td>'
            . '<td>' . h($ysSaat($r['user_time'])) . '</td>'
            . '<td>' . $bag . '</td></tr>';
    }
    echo '</tbody></table></div>';
    if ($sayfaSay > 1) {
        $q = static fn(int $s): string => 'records.php?' . http_build_query(array_filter(['bas' => $f['bas'], 'bit' => $f['bit'], 'belge' => $f['belge'], 'parti' => $f['parti'],
            'cari' => $f['cari'], 'plaka' => $f['plaka'], 'sayfa' => $s > 1 ? $s : null], static fn($v) => $v !== null && $v !== ''));
        echo '<nav class="sebo-sayfalama" aria-label="Sayfalar"><span class="muted">Sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay . '</span>'
            . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
            . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
    }
}
echo '</div>';

$t = $l['toplam'];
echo '<div class="ys-ozet" aria-label="Toplamlar (iptal hariç)">';
foreach ([['YÜKLEME', (string)$l['canli']], ['PALET', $ysKg($t['palet'])], ['ADET', $ysKg($t['adet'])], ['DARALI', $ysKg($t['darali'])], ['DARA', $ysKg($t['dara'])], ['SAFİ', $ysKg($t['safi'])]] as [$etiket, $deger]) {
    echo '<div class="card ys-ozet-kart"><span>' . h($etiket) . '</span><strong>' . h($deger) . '</strong></div>';
}
echo '</div>';
echo '<p class="muted">Toplamlar süzgeçteki tüm araç yüklemelerini kapsar; iptal edilenler hariçtir. "Palet fişi" = bizdeki palet fişine bağlı satır / SEBO satırı. '
    . 'KG tam sayıya yuvarlanarak gösterilir.</p>';
echo '</div>';
render_footer();
