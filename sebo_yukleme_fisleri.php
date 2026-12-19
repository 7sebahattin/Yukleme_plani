<?php
// =========================================================
// sebo_yukleme_fisleri.php — SEBO Araç Yüklemeleri: SEBO araç yüklemelerinin SALT OKUNUR ikiz görünümü. YALNIZ GET.
//   Liste: ?bas=&bit= (varsayılan son 30 gün) · ?belge= (tarihleri geçersiz kılar) · ?parti= · ?cari= (müşteri ya da nakliyatçı) · ?plaka= · ?silinen=1 · ?sayfa=
//   Ayrıntı: ?ref=<SEBO REF> — satırlar, bağlı SEBO palet fişi (aynadaki belge no) ve tutarlılık denetimi.
// Veri: köprü ajanının aynaladığı sebo_yukleme_fisleri + sebo_yukleme_detaylari (SEBO'daki gibi; düzenleme/silme YOK).
// Kapı: muhasebe_sayfa_can('sebo_yukleme_fisleri') — Roller › muhasebe.sebo_yukleme_fisleri.read (VARSAYILAN KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_yukleme_fisleri')) { forbidden(); }
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Araç Yüklemeleri');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Araç Yüklemeleri</h1><p class="muted">SEBO\'daki araç yüklemelerinin salt okunur ikizi. Kayıtlar SEBO\'da değişir; burada düzenlenmez.'
    . (function_exists('sebo_ye_ekran_modu') && sebo_ye_ekran_modu($pdo) && sebo_ye_gorebilir() ? ' <a href="sebo_yukleme_bag.php">Palet fişi bağları →</a>' : '') . '</p></div>';

if (!sebo_kopru_hazir($pdo) || !sebo_yukleme_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO araç yükleme aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$tarihSaat = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
$gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$ondalik = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');
$esleCan = muhasebe_sayfa_can('sebo_esleme');
$paletCan = muhasebe_sayfa_can('sebo_palet_fisleri');
/** SEBO kart hücresi: SEBO adı + altında bizim eşleşen kart ya da "eşlenmemiş". 0 / boş = yok. */
$kartHucre = static function (array $c, string $tur, mixed $ref): string {
    if ($ref === null || $ref === '' || (is_numeric($ref) && (int)$ref === 0)) return '<span class="muted">—</span>';
    $k = $c[$tur][(string)(is_numeric($ref) ? (int)$ref : trim((string)$ref))] ?? null;
    if ($k === null) return '<span class="sebo-eksik" title="SEBO kart listesinde yok">#' . h((string)$ref) . '</span>';
    return h($k['ad'] !== '' ? $k['ad'] : $k['kod']) . ($k['silindi'] ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da yok</span>' : '')
        . '<br>' . ($k['eslesen'] !== null ? '<span class="sebo-yerel">↳ ' . h($k['eslesen']) . '</span>' : '<span class="sebo-rozet sebo-yok">eşlenmemiş</span>');
};
$rozetler = static fn(array $r): string => ((int)$r['iptal'] === 1 ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '')
    . ((int)$r['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da silindi</span>' : '');

// ---------------------------------------------------------------- Ayrıntı
$ref = isset($_GET['ref']) && is_string($_GET['ref']) && ctype_digit($_GET['ref']) ? (int)$_GET['ref'] : 0;
if ($ref > 0) {
    $y = sebo_yukleme_detay($pdo, $ref);
    echo '<p><a href="sebo_yukleme_fisleri.php">← Araç yüklemeleri</a></p>';
    if ($y === null) {
        echo '<div class="card"><p>Bu SEBO kaydı aynada yok.</p></div></div>';
        render_footer();
        exit;
    }
    $b = $y['baslik'];
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar']), sebo_yukleme_kart_alanlari());
    echo '<div class="card sebo-yukleme-baslik"><h2>Yükleme ' . h((string)($b['belge_no'] ?? '')) . $rozetler($b) . '</h2><dl class="sebo-yukleme-bilgi">'
        . '<div><dt>Tarih</dt><dd>' . h($gun($b['tarih'])) . '</dd></div>'
        . '<div><dt>Parti No</dt><dd>' . h((string)$b['parti_no']) . '</dd></div>'
        . '<div><dt>Müşteri</dt><dd>' . $kartHucre($c, 'cari', $b['cari_ref']) . '</dd></div>'
        . '<div><dt>Nakliyatçı</dt><dd>' . $kartHucre($c, 'cari', $b['nakliyatci_ref']) . '</dd></div>'
        . '<div><dt>Plaka / Dorse</dt><dd>' . h(trim($b['plaka'] . ' / ' . $b['dorse'], ' /')) . '</dd></div>'
        . '<div><dt>Şoför</dt><dd>' . h((string)$b['sofor']) . '</dd></div>'
        . '<div><dt>Açıklama</dt><dd>' . h(trim($b['aciklama'] . ((string)$b['aciklama2'] !== '' ? ' · ' . $b['aciklama2'] : ''), ' ·')) . '</dd></div>'
        . '<div><dt>Şube / Depo</dt><dd>' . $kartHucre($c, 'sube', $b['sube_ref']) . ((int)($b['depo_ref'] ?? 0) > 0 ? '<br><span class="muted">SEBO depo #' . (int)$b['depo_ref'] . '</span>' : '') . '</dd></div>'
        . '<div><dt>Kullanıcı</dt><dd>' . h((string)$b['user_name']) . ' · ' . h(trim((string)$b['user_act'])) . '<br><span class="muted">' . h($tarihSaat($b['user_time'])) . '</span></dd></div>'
        . '<div><dt>SEBO Ref</dt><dd><code>' . (int)$b['sebo_ref'] . '</code>' . ((int)($b['ftr_ref'] ?? 0) > 0
            ? ' · ' . (sebo_fatura_can() ? '<a href="sebo_ihracat_faturalari.php?ref=' . (int)$b['ftr_ref'] . '">ihracat faturası</a>' : 'fatura ref <code>' . (int)$b['ftr_ref'] . '</code>') : '') . '</dd></div>'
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
        echo '<p class="muted">' . ((int)$b['iptal'] === 1 ? 'İptal edilen yüklemenin satırları SEBO\'da silinir.' : 'Satır yok.') . '</p></div>';
    } else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-yukleme-tablo"><thead><tr>'
            . '<th class="sayi">#</th><th>Palet Fişi</th><th>Ürün</th><th>Ambalaj</th><th>Palet</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th><th>Açıklama</th><th class="sayi">Ref</th>'
            . '</tr></thead><tbody>';
        foreach ($y['satirlar'] as $r) {
            $pfRef = (int)($r['paletfisi_ref'] ?? 0);
            if ($pfRef <= 0) $pf = '<span class="muted">bağsız</span>';
            elseif ($r['pf_belge_no'] === null) $pf = '<span class="sebo-eksik" title="Palet fişi aynada yok">ref ' . $pfRef . '</span>';
            else {
                $etiket = h((string)$r['pf_belge_no']);
                $pf = ($paletCan ? '<a href="sebo_palet_fisleri.php?belge=' . h((string)$r['pf_belge_no']) . '">' . $etiket . '</a>' : $etiket)
                    . ((int)$r['pf_silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">silindi</span>' : '')
                    . (($pfY = (int)($r['pf_yukleme_ref'] ?? 0)) === (int)$b['sebo_ref'] ? ''
                        : ($pfY === 0 ? ' <span class="sebo-rozet sebo-gecikmeli" title="Palet fişi aynası henüz tazelenmedi">işaret bekliyor</span>'
                            : ' <span class="sebo-rozet sebo-yok" title="Palet fişi aynada başka bir yüklemeye işaretli">bağ farklı</span>'));
            }
            echo '<tr><td class="sayi">' . h((string)($r['satir_no'] ?? '')) . '</td><td>' . $pf . '</td>'
                . '<td>' . $kartHucre($c, 'stok', $r['stok_ref']) . '</td>'
                . '<td>' . $kartHucre($c, 'ambalaj', $r['ambalaj_ref']) . ($r['amb_dara'] !== null ? '<br><span class="muted">' . h($ondalik($r['amb_dara'])) . ' kg</span>' : '') . '</td>'
                . '<td>' . $kartHucre($c, 'palet', $r['palet_ref']) . ($r['plt_dara'] !== null ? '<br><span class="muted">' . h($ondalik($r['plt_dara'])) . ' kg</span>' : '') . '</td>'
                . '<td class="sayi">' . h(sebo_palet_kg($r['adet'])) . '</td><td class="sayi">' . h(sebo_palet_kg($r['darali'])) . '</td>'
                . '<td class="sayi">' . h(sebo_palet_kg($r['dara'])) . '</td><td class="sayi"><b>' . h(sebo_palet_kg($r['safi'])) . '</b></td>'
                . '<td>' . h((string)$r['aciklama']) . '</td><td class="sayi"><code>' . (int)$r['sebo_ref'] . '</code></td></tr>';
        }
        echo '</tbody><tfoot><tr><th colspan="5">Başlık toplamı (SEBO)</th><th class="sayi">' . h(sebo_palet_kg($b['adet'])) . '</th><th class="sayi">' . h(sebo_palet_kg($b['darali'])) . '</th>'
            . '<th class="sayi">' . h(sebo_palet_kg($b['dara'])) . '</th><th class="sayi">' . h(sebo_palet_kg($b['safi'])) . '</th><th colspan="2"></th></tr></tfoot></table></div></div>';
    }
    echo '</div>';
    render_footer();
    exit;
}

// ---------------------------------------------------------------- Liste
$f = sebo_yukleme_suzgec($_GET);
$durum = sebo_yukleme_durum($pdo);
echo '<div class="card sebo-palet-durum"><span>Aynada <b>' . $durum['aktif'] . '</b> yükleme' . ($durum['silinen'] ? ' · SEBO\'da silinen ' . $durum['silinen'] : '') . '</span>'
    . '<span>Son senkron: ' . h($tarihSaat($durum['son_damga'])) . '</span><span>Son tam okuma: ' . h($tarihSaat($durum['son_tam'])) . '</span>'
    . ($esleCan ? '<a href="sebo_esleme.php">SEBO Eşleme →</a>' : '') . '</div>';
if ($durum['gunce'] === null) {
    echo '<div class="card sebo-uyari">Köprü ajanı henüz araç yüklemelerini okumadı. İlk tam okuma, ajan 1.4.0 ya da üstü çalıştığında otomatik yapılır.</div>';
}

echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec">'
    . '<label>Başlangıç <input type="date" name="bas" value="' . h($f['bas']) . '"></label>'
    . '<label>Bitiş <input type="date" name="bit" value="' . h($f['bit']) . '"></label>'
    . '<label>Belge no <input type="text" name="belge" value="' . h($f['belge']) . '" inputmode="numeric" maxlength="12" data-buyuk-harf="hayir"></label>'
    . '<label>Parti <input type="search" name="parti" value="' . h($f['parti']) . '" maxlength="40"></label>'
    . '<label>Cari <input type="search" name="cari" value="' . h($f['cari']) . '" maxlength="60" placeholder="Müşteri / nakliyatçı"></label>'
    . '<label>Plaka <input type="search" name="plaka" value="' . h($f['plaka']) . '" maxlength="20"></label>'
    . '<label class="sebo-kucuk"><input type="checkbox" name="silinen" value="1"' . ($f['silinen'] ? ' checked' : '') . '> SEBO\'da silinenler</label>'
    . '<button class="btn btn-primary" type="submit">Getir</button></form>';

$l = sebo_yukleme_liste($pdo, $f);
$c = sebo_palet_kart_cozum($pdo, $l['satirlar'], sebo_yukleme_kart_alanlari());
$sayfaSay = max(1, (int)ceil($l['adet_baslik'] / SEBO_YUKLEME_SAYFA));
echo '<div class="card"><p class="muted sebo-palet-ozet">' . $l['adet_baslik'] . ' yükleme' . ($sayfaSay > 1 ? ' · sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay : '') . '</p>';
if (!$l['satirlar']) {
    echo '<p class="muted">Bu süzgeçte yükleme yok.</p></div>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-yukleme-tablo"><thead><tr>'
        . '<th>Tarih</th><th class="sayi">Belge No</th><th>Parti No</th><th>Müşteri</th><th>Plaka</th><th>Şoför</th><th>Nakliyatçı</th>'
        . '<th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th><th>Palet fişi bağı</th><th>Açıklama</th><th class="sayi">Ref</th>'
        . '</tr></thead><tbody>';
    foreach ($l['satirlar'] as $r) {
        $sinif = trim(((int)$r['silindi'] === 1 ? 'sebo-silindi' : '') . ((int)$r['iptal'] === 1 ? ' sebo-iptal' : ''));
        $acik = trim((string)$r['aciklama'] . ((string)$r['aciklama2'] !== '' ? ' · ' . (string)$r['aciklama2'] : ''), ' ·');
        $satirSay = (int)$r['satir_say'];
        echo '<tr class="' . $sinif . '">'
            . '<td>' . h($gun($r['tarih'])) . '</td>'
            . '<td class="sayi"><a href="sebo_yukleme_fisleri.php?ref=' . (int)$r['sebo_ref'] . '">' . h((string)($r['belge_no'] ?? '')) . '</a>' . $rozetler($r) . '</td>'
            . '<td>' . h((string)$r['parti_no']) . '</td>'
            . '<td>' . $kartHucre($c, 'cari', $r['cari_ref']) . '</td>'
            . '<td>' . h((string)$r['plaka']) . ((string)$r['dorse'] !== '' && $r['dorse'] !== $r['plaka'] ? '<br><span class="muted">' . h((string)$r['dorse']) . '</span>' : '') . '</td>'
            . '<td>' . h((string)$r['sofor']) . '</td>'
            . '<td>' . $kartHucre($c, 'cari', $r['nakliyatci_ref']) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['palet'])) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['adet'])) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['darali'])) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['dara'])) . '</td>'
            . '<td class="sayi"><b>' . h(sebo_palet_kg($r['safi'])) . '</b></td>'
            . '<td>' . ($satirSay ? (int)$r['bagli_say'] . ' / ' . $satirSay : '<span class="muted">—</span>') . '</td>'
            . '<td>' . h($acik) . '</td>'
            . '<td class="sayi"><code>' . (int)$r['sebo_ref'] . '</code></td></tr>';
    }
    $t = $l['toplam'];
    echo '</tbody><tfoot><tr><th colspan="7">Toplam (' . $t['yukleme'] . ' yükleme; iptal ve silinen hariç)</th>'
        . '<th class="sayi">' . h(sebo_palet_kg($t['palet'])) . '</th><th class="sayi">' . h(sebo_palet_kg($t['adet'])) . '</th><th class="sayi">' . h(sebo_palet_kg($t['darali'])) . '</th>'
        . '<th class="sayi">' . h(sebo_palet_kg($t['dara'])) . '</th><th class="sayi">' . h(sebo_palet_kg($t['safi'])) . '</th><th colspan="3"></th></tr></tfoot></table></div>';
    if ($sayfaSay > 1) {
        $q = static fn(int $s): string => 'sebo_yukleme_fisleri.php?' . http_build_query(array_filter(['bas' => $f['bas'], 'bit' => $f['bit'], 'belge' => $f['belge'], 'parti' => $f['parti'], 'cari' => $f['cari'], 'plaka' => $f['plaka'], 'silinen' => $f['silinen'] ? 1 : null, 'sayfa' => $s], static fn($v) => $v !== null && $v !== ''));
        echo '<nav class="sebo-sayfalama" aria-label="Sayfalar">'
            . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
            . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
    }
    echo '</div>';
}
echo '<p class="muted">Toplamlar süzgeçteki TÜM yüklemeleri kapsar. "Palet fişi bağı" = SEBO palet fişine bağlı satır / toplam satır. KG tam sayıya yuvarlanarak gösterilir; ayna SEBO\'daki değeri saklar. Şoför TC ve telefonu aynalanmaz.</p>';
echo '</div>';
render_footer();
