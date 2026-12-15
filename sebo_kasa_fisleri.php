<?php
// =========================================================
// sebo_kasa_fisleri.php — SEBO Kasa Fişleri: SEBO kasa hareketlerinin SALT OKUNUR ikizi (kasa defteri). YALNIZ GET.
//   ?bas=&bit= (varsayılan son 30 gün) · ?kasa= · ?tip= (hareket tipi) · ?cari= · ?belge= (tarihleri geçersiz kılar) · ?silinen=1 · ?sayfa=
//   Yalnız tarih + kasa süzgecinde devir ve yürüyen bakiye gösterilir.
// Veri: köprü ajanının aynaladığı sebo_kasa_hareketleri (SEBO KASAHAREKET; düzenleme/silme YOK).
// Kapı: muhasebe_sayfa_can('sebo_kasa_fisleri') — Roller › muhasebe.sebo_kasa_fisleri.read (VARSAYILAN KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_kasa_fisleri')) { forbidden(); }   // = sebo_kasa_can()
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Kasa Fişleri');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Kasa Fişleri</h1><p class="muted">SEBO\'daki kasa hareketleri: salt okunur ikiz. Kayıtlar SEBO\'da değişir; burada düzenlenmez.</p></div>';

if (!sebo_kopru_hazir($pdo) || !sebo_kasa_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO kasa fişi aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$tarihSaat = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
$gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$para = static fn(mixed $v): string => sebo_alis_para($v);
$paraSifirsiz = static fn(mixed $v): string => (float)($v ?? 0) != 0.0 ? sebo_alis_para($v) : '';
$cariEkstreCan = muhasebe_sayfa_can('sebo_cari_hareketler');

$f = sebo_kasa_suzgec($_GET);
$durum = sebo_kasa_durum($pdo);
echo '<div class="card sebo-palet-durum"><span>Aynada <b>' . $durum['aktif'] . '</b> kasa hareketi' . ($durum['silinen'] ? ' · SEBO\'da silinen ' . $durum['silinen'] : '') . '</span>'
    . '<span>Son senkron: ' . h($tarihSaat($durum['son_damga'])) . '</span><span>Son tam okuma: ' . h($tarihSaat($durum['son_tam'])) . '</span></div>';
if ($durum['gunce'] === null) {
    echo '<div class="card sebo-uyari">Köprü ajanı kasa hareketlerini henüz okumadı. İlk tam okuma, köprü programı 1.9.0 ya da üstü çalıştığında otomatik yapılır.</div>';
}

$sec = sebo_kasa_secenekler($pdo);
$secenek = static function (array $liste, string $secili): string {
    $o = '<option value="">Tümü</option>';
    foreach ($liste as $k => $ad) $o .= '<option value="' . (int)$k . '"' . ($secili === (string)$k ? ' selected' : '') . '>' . h($ad) . '</option>';
    return $o;
};
echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec">'
    . '<label>Başlangıç <input type="date" name="bas" value="' . h($f['bas']) . '"></label>'
    . '<label>Bitiş <input type="date" name="bit" value="' . h($f['bit']) . '"></label>'
    . (count($sec['kasa']) > 1 ? '<label>Kasa <select name="kasa">' . $secenek($sec['kasa'], $f['kasa']) . '</select></label>' : '')
    . '<label>Hareket tipi <select name="tip">' . $secenek($sec['tip'], $f['tip']) . '</select></label>'
    . '<label>Belge no <input type="text" name="belge" value="' . h($f['belge']) . '" inputmode="numeric" maxlength="12" data-buyuk-harf="hayir"></label>'
    . '<label>Cari <input type="search" name="cari" value="' . h($f['cari']) . '" maxlength="60" placeholder="Ünvan / kod"></label>'
    . '<label class="sebo-kucuk"><input type="checkbox" name="silinen" value="1"' . ($f['silinen'] ? ' checked' : '') . '> SEBO\'da silinenler</label>'
    . '<button class="btn btn-primary" type="submit">Getir</button></form>';

$l = sebo_kasa_liste($pdo, $f);
$c = sebo_palet_kart_cozum($pdo, $l['satirlar'], [['cari', 'cari_ref']]);
$bakiyeVar = $l['bakiye_bas'] !== null;
$sayfaSay = max(1, (int)ceil($l['adet'] / SEBO_KASA_SAYFA));
$tp = $l['toplam'];
echo '<div class="card"><p class="muted sebo-palet-ozet">' . $l['adet'] . ' kasa hareketi' . ($sayfaSay > 1 ? ' · sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay : '')
    . ' · giren <b>' . h($para($tp['giren'])) . '</b> · çıkan <b>' . h($para($tp['cikan'])) . '</b>'
    . ($bakiyeVar ? ' · devir ' . h($para($l['devir'])) . ' · dönem sonu <b>' . h($para((float)$l['devir'] + $tp['giren'] - $tp['cikan'])) . '</b> TL' : '') . '</p>';
if (!$l['satirlar']) {
    echo '<p class="muted">Bu süzgeçte kasa hareketi yok. Tarih aralığını genişletin ya da belge numarasıyla arayın.</p></div>';
} else {
    $kasaSutun = count($sec['kasa']) > 1;
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-alis-tablo"><thead><tr>'
        . '<th>Tarih</th><th class="sayi">Belge No</th>' . ($kasaSutun ? '<th>Kasa</th>' : '') . '<th>Hareket Tipi</th><th>Kodu</th><th>Ünvanı</th><th>Açıklama</th>'
        . '<th class="sayi">Giren</th><th class="sayi">Çıkan</th>' . ($bakiyeVar ? '<th class="sayi">Bakiye</th>' : '') . '<th>Kullanıcı</th>'
        . '</tr></thead><tbody>';
    if ($bakiyeVar && $f['sayfa'] === 1) {
        echo '<tr class="sebo-devir"><td colspan="' . (8 + ($kasaSutun ? 1 : 0)) . '">Devir (' . h($gun($f['bas'])) . ' öncesi)</td><td class="sayi"><b>' . h($para($l['devir'])) . '</b></td><td></td></tr>';
    }
    foreach ($l['satirlar'] as $r) {
        $sinif = trim(((int)$r['silindi'] === 1 ? 'sebo-silindi' : '') . ((int)$r['iptal'] === 1 ? ' sebo-iptal' : ''));
        $rozet = ((int)$r['iptal'] === 1 ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '')
            . ((int)$r['etkisiz'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">Etkisiz</span>' : '')
            . ((int)$r['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">SEBO\'da silindi</span>' : '');
        $kod = (string)($c['cari'][(string)(int)($r['cari_ref'] ?? 0)]['kod'] ?? '');
        $ad = (int)($r['cari_ref'] ?? 0) > 0 ? ($c['cari'][(string)(int)$r['cari_ref']]['ad'] ?? ('#' . (int)$r['cari_ref'])) : '';
        $unvan = $ad === '' ? '<span class="muted">—</span>'
            : ($cariEkstreCan ? '<a href="sebo_cari_hareketler.php?cari=' . (int)$r['cari_ref'] . '">' . h($ad) . '</a>' : h($ad));
        $aciklama = trim(implode(' · ', array_filter([(string)$r['aciklama'], (string)$r['aciklama2']])));
        echo '<tr class="' . $sinif . '">'
            . '<td>' . h($gun($r['tarih'])) . '</td>'
            . '<td class="sayi">' . h((string)($r['belge_no'] ?? '')) . $rozet . '</td>'
            . ($kasaSutun ? '<td>' . h((string)$r['kasa_adi']) . '</td>' : '')
            . '<td>' . h((string)$r['hareket_tipi_adi']) . '</td>'
            . '<td>' . h($kod) . '</td>'
            . '<td class="sebo-unvan">' . $unvan . '</td>'
            . '<td>' . h($aciklama) . '</td>'
            . '<td class="sayi">' . h($paraSifirsiz($r['giren'])) . '</td>'
            . '<td class="sayi">' . h($paraSifirsiz($r['cikan'])) . '</td>'
            . ($bakiyeVar ? '<td class="sayi">' . h($para($r['bakiye'])) . '</td>' : '')
            . '<td>' . h((string)$r['user_name']) . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><th colspan="' . (6 + ($kasaSutun ? 1 : 0)) . '">Toplam (' . $tp['adet'] . ' hareket; iptal, etkisiz ve silinen hariç)</th>'
        . '<th class="sayi">' . h($para($tp['giren'])) . '</th><th class="sayi">' . h($para($tp['cikan'])) . '</th>'
        . ($bakiyeVar ? '<th class="sayi">' . h($para((float)$l['devir'] + $tp['giren'] - $tp['cikan'])) . '</th>' : '') . '<th></th></tr></tfoot></table></div>';
    if ($sayfaSay > 1) {
        $q = static fn(int $s): string => 'sebo_kasa_fisleri.php?' . http_build_query(array_filter(['bas' => $f['bas'], 'bit' => $f['bit'], 'kasa' => $f['kasa'], 'tip' => $f['tip'],
            'belge' => $f['belge'], 'cari' => $f['cari'], 'silinen' => $f['silinen'] ? 1 : null, 'sayfa' => $s], static fn($v) => $v !== null && $v !== ''));
        echo '<nav class="sebo-sayfalama" aria-label="Sayfalar">'
            . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
            . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
    }
    echo '</div>';
}
echo '<p class="muted">Tutarlar TL. Bakiye yalnız tarih (ve kasa) süzgecinde gösterilir: devir = başlangıçtan önceki tüm giren − çıkan. '
    . 'Hareket tipi, cari ya da belge no ile süzerken yalnız toplamlar verilir.</p>';
echo '</div>';
render_footer();
