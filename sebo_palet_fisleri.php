<?php
// =========================================================
// sebo_palet_fisleri.php — SEBO Palet Fişleri (Faz 2): SEBO palet fişlerinin SALT OKUNUR ikiz görünümü. YALNIZ GET.
//   ?bas=YYYY-AA-GG&bit=YYYY-AA-GG (varsayılan son 7 gün) · ?belge= (belge no; tarih süzgecini geçersiz kılar) · ?parti= · ?cari= · ?silinen=1 · ?sayfa=
// Veri: köprü ajanının aynaladığı sebo_palet_fisleri + sebo_palet_detaylari (SEBO'daki gibi; düzenleme/silme YOK).
// Her detay satırı bir satır (SEBO "Palet Fişleri (Detaylı)" ekranı gibi); SEBO kart adı + bizim eşleşen kart gösterilir.
// Kapı: muhasebe_sayfa_can('sebo_palet_fisleri') — Roller › muhasebe.sebo_palet_fisleri.read (VARSAYILAN KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_palet_fisleri')) { forbidden(); }
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Palet Fişleri');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Palet Fişleri</h1><p class="muted">SEBO\'daki palet fişlerinin salt okunur ikizi. Kayıtlar SEBO\'da değişir; burada düzenlenmez.</p></div>';

if (!sebo_kopru_hazir($pdo) || !sebo_palet_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO palet fişi aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$f = sebo_palet_suzgec($_GET);
$durum = sebo_palet_durum($pdo);
$tarih = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
echo '<div class="card sebo-palet-durum"><span>Aynada <b>' . $durum['aktif'] . '</b> fiş' . ($durum['silinen'] ? ' · SEBO\'da silinen ' . $durum['silinen'] : '') . '</span>'
    . '<span>Son senkron: ' . h($tarih($durum['son_damga'])) . '</span><span>Son tam okuma: ' . h($tarih($durum['son_tam'])) . '</span>'
    . (muhasebe_sayfa_can('sebo_esleme') ? '<a href="sebo_esleme.php">SEBO Eşleme →</a>' : '') . '</div>';
if ($durum['gunce'] === null) {
    echo '<div class="card sebo-uyari">Köprü ajanı henüz palet fişlerini okumadı. İlk tam okuma ajan çalıştırıldığında otomatik yapılır.</div>';
}

echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec">'
    . '<label>Başlangıç <input type="date" name="bas" value="' . h($f['bas']) . '"></label>'
    . '<label>Bitiş <input type="date" name="bit" value="' . h($f['bit']) . '"></label>'
    . '<label>Belge no <input type="text" name="belge" value="' . h($f['belge']) . '" inputmode="numeric" maxlength="12" data-buyuk-harf="hayir"></label>'
    . '<label>Parti <input type="search" name="parti" value="' . h($f['parti']) . '" maxlength="40"></label>'
    . '<label>Cari <input type="search" name="cari" value="' . h($f['cari']) . '" maxlength="60"></label>'
    . '<label class="sebo-kucuk"><input type="checkbox" name="silinen" value="1"' . ($f['silinen'] ? ' checked' : '') . '> SEBO\'da silinenler</label>'
    . '<button class="btn btn-primary" type="submit">Getir</button></form>';

$l = sebo_palet_liste($pdo, $f);
$c = sebo_palet_kart_cozum($pdo, $l['satirlar']);
/** SEBO kart hücresi: SEBO adı + altında bizim eşleşen kart ya da "eşlenmemiş". */
$kart = static function (string $tur, mixed $ref) use ($c): string {
    if ($ref === null || $ref === '') return '<span class="muted">—</span>';
    $k = $c[$tur][(string)(is_numeric($ref) ? (int)$ref : trim((string)$ref))] ?? null;
    if ($k === null) return '<span class="sebo-eksik" title="SEBO kart listesinde yok">#' . h((string)$ref) . '</span>';
    return h($k['ad'] !== '' ? $k['ad'] : $k['kod']) . ($k['silindi'] ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da yok</span>' : '')
        . '<br>' . ($k['eslesen'] !== null ? '<span class="sebo-yerel">↳ ' . h($k['eslesen']) . '</span>' : '<span class="sebo-rozet sebo-yok">eşlenmemiş</span>');
};

$sayfaSay = max(1, (int)ceil($l['adet_baslik'] / SEBO_PALET_SAYFA));
echo '<div class="card"><p class="muted sebo-palet-ozet">' . $l['adet_baslik'] . ' fiş' . ($sayfaSay > 1 ? ' · sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay : '') . '</p>';
if (!$l['satirlar']) {
    echo '<p class="muted">Bu süzgeçte fiş yok.</p></div>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-palet-tablo"><thead><tr>'
        . '<th>Tarih</th><th class="sayi">Belge No</th><th>Parti No</th><th>Müşteri</th><th>Müstahsil</th><th>Ürün</th><th>Ambalaj</th>'
        . '<th class="sayi">Adet</th><th class="sayi">Daralı</th><th class="sayi">Dara</th><th class="sayi">Safi</th><th>Palet</th><th>Kullanıcı</th><th>Açıklama</th><th class="sayi">Ref</th>'
        . '</tr></thead><tbody>';
    foreach ($l['satirlar'] as $r) {
        $sinif = ((int)$r['silindi'] === 1 ? 'sebo-silindi' : '') . ((int)$r['iptal'] === 1 ? ' sebo-iptal' : '');
        $rozet = ((int)$r['iptal'] === 1 ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '') . ((int)$r['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da silindi</span>' : '');
        $acik = trim((string)$r['aciklama'] . ((string)$r['aciklama2'] !== '' ? ' · ' . (string)$r['aciklama2'] : ''), ' ·');
        echo '<tr class="' . trim($sinif) . '">'
            . '<td>' . h($r['tarih'] ? date('d.m.Y', (int)strtotime((string)$r['tarih'])) : '—') . '</td>'
            . '<td class="sayi">' . h((string)($r['belge_no'] ?? '')) . $rozet . '</td>'
            . '<td>' . h((string)$r['parti_no']) . '</td>'
            . '<td>' . $kart('cari', $r['cari_ref']) . '</td>'
            . '<td>' . $kart('cari', $r['d_cari_ref']) . '</td>'
            . '<td>' . $kart('stok', $r['stok_ref']) . '</td>'
            . '<td>' . $kart('ambalaj', $r['ambalaj_ref']) . ($r['amb_dara'] !== null ? '<br><span class="muted">' . h(rtrim(rtrim((string)$r['amb_dara'], '0'), '.')) . ' kg</span>' : '') . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['adet'])) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['darali'])) . '</td>'
            . '<td class="sayi">' . h(sebo_palet_kg($r['dara'])) . '</td>'
            . '<td class="sayi"><b>' . h(sebo_palet_kg($r['safi'])) . '</b></td>'
            . '<td>' . $kart('palet', $r['palet_ref']) . '</td>'
            . '<td>' . $kart('kullanici', trim((string)$r['user_name']) !== '' ? trim((string)$r['user_name']) : null) . '</td>'
            . '<td>' . h($acik) . '</td>'
            . '<td class="sayi"><code>' . (int)$r['sebo_ref'] . '</code></td></tr>';
    }
    $t = $l['toplam'];
    echo '</tbody><tfoot><tr><th colspan="7">Toplam (' . $t['satir'] . ' satır; iptal ve silinen hariç)</th>'
        . '<th class="sayi">' . h(sebo_palet_kg($t['adet'])) . '</th><th class="sayi">' . h(sebo_palet_kg($t['darali'])) . '</th>'
        . '<th class="sayi">' . h(sebo_palet_kg($t['dara'])) . '</th><th class="sayi">' . h(sebo_palet_kg($t['safi'])) . '</th><th colspan="4"></th></tr></tfoot></table></div>';
    if ($sayfaSay > 1) {
        $q = static fn(int $s): string => 'sebo_palet_fisleri.php?' . http_build_query(array_filter(['bas' => $f['bas'], 'bit' => $f['bit'], 'belge' => $f['belge'], 'parti' => $f['parti'], 'cari' => $f['cari'], 'silinen' => $f['silinen'] ? 1 : null, 'sayfa' => $s], static fn($v) => $v !== null && $v !== ''));
        echo '<nav class="sebo-sayfalama" aria-label="Sayfalar">'
            . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
            . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
    }
    echo '</div>';
}
echo '<p class="muted">Toplamlar süzgeçteki TÜM fişleri kapsar (yalnız bu sayfayı değil). KG tam sayıya yuvarlanarak gösterilir; ayna SEBO\'daki ondalıklı değeri saklar.</p>';
echo '</div>';
render_footer();
