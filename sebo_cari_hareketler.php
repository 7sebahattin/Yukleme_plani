<?php
// =========================================================
// sebo_cari_hareketler.php — SEBO Cari Hareketleri: SEBO cari hareketlerinin SALT OKUNUR ikizi. YALNIZ GET.
//   Bakiyeler: ?ara= (ünvan / kod) · ?pb= (para birimi) · ?sifir=1 (bakiyesi sıfır olanlar da) · ?sayfa=
//   Ekstre: ?cari=<SEBO cari REF> · ?bas=&bit= — para birimine göre ayrı bölümler, devir + yürüyen bakiye, belgeye bağlantı.
// Veri: köprü ajanının aynaladığı sebo_cari_hareketleri (SEBO CARIHAREKET; tam okuma ile tazelenir; düzenleme/silme YOK).
// Tutarlar belgenin para birimindedir; farklı para birimleri asla toplanmaz.
// Kapı: muhasebe_sayfa_can('sebo_cari_hareketler') — Roller › muhasebe.sebo_cari_hareketler.read (VARSAYILAN KAPALI; yönetici her zaman).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_cari_hareketler')) { forbidden(); }   // = sebo_cari_hareket_can()
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Cari Hareketleri');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Cari Hareketleri</h1><p class="muted">SEBO\'daki cari hareketleri ve ekstreler: salt okunur ikiz. Kayıtlar SEBO\'da değişir; burada düzenlenmez.</p></div>';

if (!sebo_kopru_hazir($pdo) || !sebo_cari_hareket_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>SEBO cari hareketleri aynası kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$tarihSaat = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
$gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$para = static fn(mixed $v): string => sebo_alis_para($v);
$paraSifirsiz = static fn(mixed $v): string => (float)($v ?? 0) != 0.0 ? sebo_alis_para($v) : '';
/** Bakiye: tutar + (B) borçlu / (A) alacaklı. */
$bakiye = static fn(float $v): string => abs($v) < 0.005 ? '0,00' : sebo_alis_para(abs($v)) . ($v > 0 ? ' (B)' : ' (A)');
$durum = sebo_cari_hareket_durum($pdo);
$durumKart = '<div class="card sebo-palet-durum"><span>Aynada <b>' . $durum['satir'] . '</b> hareket · ' . $durum['cari'] . ' cari</span>'
    . '<span>Son tam okuma: ' . h($tarihSaat($durum['son_tam'])) . '</span></div>';

// ---------------------------------------------------------------- Ekstre
$e = sebo_cari_ekstre_suzgec($_GET);
if ($e['cari'] > 0) {
    $c = sebo_palet_kart_cozum($pdo, [['cari_ref' => $e['cari']]], [['cari', 'cari_ref']]);
    $k = $c['cari'][(string)$e['cari']] ?? null;
    echo '<p><a href="sebo_cari_hareketler.php">← Cari bakiyeleri</a></p>';
    echo '<div class="card sebo-yukleme-baslik"><h2>' . h($k !== null ? ($k['ad'] !== '' ? $k['ad'] : $k['kod']) : ('Cari #' . $e['cari'])) . '</h2><dl class="sebo-yukleme-bilgi">'
        . '<div><dt>Kodu</dt><dd>' . ($k !== null && $k['kod'] !== '' ? '<code>' . h($k['kod']) . '</code>' : '<span class="muted">—</span>') . '</dd></div>'
        . '<div><dt>Bizim kart</dt><dd>' . ($k !== null && $k['eslesen'] !== null ? h($k['eslesen']) : '<span class="sebo-rozet sebo-yok">eşlenmemiş</span>') . '</dd></div>'
        . '<div><dt>SEBO Ref</dt><dd><code>' . $e['cari'] . '</code></dd></div></dl></div>';
    echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec"><input type="hidden" name="cari" value="' . $e['cari'] . '">'
        . '<label>Başlangıç <input type="date" name="bas" value="' . h($e['bas']) . '"></label>'
        . '<label>Bitiş <input type="date" name="bit" value="' . h($e['bit']) . '"></label>'
        . '<button class="btn btn-primary" type="submit">Getir</button></form>';
    $bolumler = sebo_cari_ekstre($pdo, $e);
    if (!$bolumler) {
        echo '<div class="card"><p class="muted">Bu cari için bu tarih aralığında hareket yok.</p></div></div>';
        render_footer();
        exit;
    }
    $aynalar = sebo_cari_belge_aynalari();
    foreach ($bolumler as $pb => $b) {
        $son = $b['devir'] + $b['borc'] - $b['alacak'];
        $dovizVar = $pb !== 'TL' && array_filter($b['satirlar'], static fn(array $r): bool => (float)($r['dov_kuru'] ?? 0) > 0 && (float)$r['dov_kuru'] != 1.0) !== [];
        echo '<div class="card"><h3>Ekstre — ' . h($pb) . ' <span class="muted">· bakiye ' . h($bakiye($son)) . '</span></h3>';
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-alis-tablo"><thead><tr>'
            . '<th>Tarih</th><th>Belge</th><th class="sayi">Belge No</th><th>Açıklama</th><th class="sayi">Borç</th><th class="sayi">Alacak</th><th class="sayi">Bakiye</th>'
            . ($dovizVar ? '<th class="sayi">Kur</th>' : '') . '</tr></thead><tbody>';
        if ($e['bas'] !== '') {
            echo '<tr class="sebo-devir"><td colspan="6">Devir (' . h($gun($e['bas'])) . ' öncesi)</td><td class="sayi"><b>' . h($bakiye($b['devir'])) . '</b></td>' . ($dovizVar ? '<td></td>' : '') . '</tr>';
        }
        foreach ($b['satirlar'] as $r) {
            $tip = (string)$r['belge_tipi'];
            $no = $r['belge_no'];
            $a = $aynalar[$tip] ?? null;
            $noHucre = ($no === null || (string)$no === '') ? '' : (($a !== null && muhasebe_sayfa_can($a['sayfa']))
                ? '<a href="' . h($a['sayfa']) . '.php?' . ($a['bag'] === 'belge' ? 'belge=' . rawurlencode((string)$no) : 'ref=' . (int)$r['belge_ref']) . '">' . h((string)$no) . '</a>' : h((string)$no));
            $aciklama = trim((string)$r['aciklama']) !== '' ? (string)$r['aciklama'] : (string)$r['sistem_aciklama'];
            echo '<tr><td>' . h($gun($r['tarih'])) . '</td><td>' . h(sebo_cari_belge_ad($tip)) . '</td><td class="sayi">' . $noHucre . '</td>'
                . '<td>' . h($aciklama) . '</td><td class="sayi">' . h($paraSifirsiz($r['borc'])) . '</td><td class="sayi">' . h($paraSifirsiz($r['alacak'])) . '</td>'
                . '<td class="sayi">' . h($bakiye((float)$r['bakiye'])) . '</td>'
                . ($dovizVar ? '<td class="sayi">' . h((float)($r['dov_kuru'] ?? 0) > 0 ? rtrim(rtrim(number_format((float)$r['dov_kuru'], 4, ',', '.'), '0'), ',') : '') . '</td>' : '') . '</tr>';
        }
        echo '</tbody><tfoot><tr><th colspan="4">Dönem toplamı (' . count($b['satirlar']) . ' hareket)</th><th class="sayi">' . h($para($b['borc'])) . '</th>'
            . '<th class="sayi">' . h($para($b['alacak'])) . '</th><th class="sayi">' . h($bakiye($son)) . '</th>' . ($dovizVar ? '<th></th>' : '') . '</tr></tfoot></table></div></div>';
    }
    echo '<p class="muted">Tutarlar belgenin para birimindedir; her para birimi ayrı ekstredir. Bakiye = borç − alacak: (B) cari borçlu, (A) cari alacaklı.</p>';
    echo '</div>';
    render_footer();
    exit;
}

// ---------------------------------------------------------------- Bakiyeler
echo $durumKart;
if ($durum['gunce'] === null) {
    echo '<div class="card sebo-uyari">Köprü ajanı cari hareketlerini henüz okumadı. İlk tam okuma, köprü programı 1.9.0 ya da üstü çalıştığında otomatik yapılır.</div>';
}
$f = sebo_cari_bakiye_suzgec($_GET);
$pbler = $pdo->query('SELECT DISTINCT ' . sebo_cari_pb_sql() . ' AS pb FROM sebo_cari_hareketleri h ORDER BY pb')->fetchAll(PDO::FETCH_COLUMN);
$pbSec = '<option value="">Tümü</option>';
foreach ($pbler as $p) $pbSec .= '<option value="' . h((string)$p) . '"' . ($f['pb'] === (string)$p ? ' selected' : '') . '>' . h((string)$p) . '</option>';
echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec">'
    . '<label>Cari <input type="search" name="ara" value="' . h($f['ara']) . '" maxlength="60" placeholder="Ünvan / kod"></label>'
    . '<label>Para birimi <select name="pb">' . $pbSec . '</select></label>'
    . '<label class="sebo-kucuk"><input type="checkbox" name="sifir" value="1"' . ($f['sifir'] ? ' checked' : '') . '> Bakiyesi sıfır olanlar da</label>'
    . '<button class="btn btn-primary" type="submit">Getir</button></form>';

$l = sebo_cari_bakiyeler($pdo, $f);
$sayfaSay = max(1, (int)ceil($l['adet'] / SEBO_CARI_HAREKET_SAYFA));
echo '<div class="card"><p class="muted sebo-palet-ozet">' . $l['adet'] . ' cari bakiyesi' . ($sayfaSay > 1 ? ' · sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay : '') . '</p>';
if (!$l['satirlar']) {
    echo '<p class="muted">Bu süzgeçte cari bakiyesi yok.' . (!$f['sifir'] ? ' Bakiyesi sıfır olanları da görmek için kutuyu işaretleyin.' : '') . '</p></div>';
} else {
    echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-alis-tablo"><thead><tr>'
        . '<th>Ünvanı</th><th>Kodu</th><th>Para Birimi</th><th class="sayi">Borç</th><th class="sayi">Alacak</th><th class="sayi">Bakiye</th>'
        . '<th class="sayi">Hareket</th><th>Son Hareket</th></tr></thead><tbody>';
    foreach ($l['satirlar'] as $r) {
        $ad = (string)($r['ad'] ?? '') !== '' ? (string)$r['ad'] : ('#' . (int)$r['cari_ref']);
        echo '<tr><td class="sebo-unvan"><a href="sebo_cari_hareketler.php?cari=' . (int)$r['cari_ref'] . '">' . h($ad) . '</a></td>'
            . '<td>' . h((string)($r['kod'] ?? '')) . '</td><td>' . h((string)$r['pb']) . '</td>'
            . '<td class="sayi">' . h($para($r['borc'])) . '</td><td class="sayi">' . h($para($r['alacak'])) . '</td>'
            . '<td class="sayi"><b>' . h($bakiye((float)$r['borc'] - (float)$r['alacak'])) . '</b></td>'
            . '<td class="sayi">' . (int)$r['adet'] . '</td><td>' . h($gun($r['son_tarih'])) . '</td></tr>';
    }
    echo '</tbody><tfoot>';
    foreach ($l['toplam'] as $pb => $t) {
        echo '<tr><th colspan="3">Toplam ' . h($pb) . '</th><th class="sayi">' . h($para($t['borc'])) . '</th><th class="sayi">' . h($para($t['alacak'])) . '</th>'
            . '<th class="sayi">' . h($bakiye($t['borc'] - $t['alacak'])) . '</th><th colspan="2"></th></tr>';
    }
    echo '</tfoot></table></div>';
    if ($sayfaSay > 1) {
        $q = static fn(int $s): string => 'sebo_cari_hareketler.php?' . http_build_query(array_filter(['ara' => $f['ara'], 'pb' => $f['pb'], 'sifir' => $f['sifir'] ? 1 : null, 'sayfa' => $s],
            static fn($v) => $v !== null && $v !== ''));
        echo '<nav class="sebo-sayfalama" aria-label="Sayfalar">'
            . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
            . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
    }
    echo '</div>';
}
echo '<p class="muted">Tutarlar belgenin para birimindedir (SEBO dövizli belgede cari kaydını döviz tutarıyla tutar); para birimleri ayrı toplanır. '
    . 'Bakiye = borç − alacak: (B) cari borçlu, (A) cari alacaklı. Ekstre için ünvana tıklayın.</p>';
echo '</div>';
render_footer();
