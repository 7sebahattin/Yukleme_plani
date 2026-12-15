<?php
// =========================================================
// sebo_fatura_hazirla.php — SEBO Fatura Hazırlama (adım 3): SEBO araç yüklemesinden YEREL ihracat faturası + maliyet taslağı. YALNIZ GET.
//   ?sekme=taslaklar (varsayılan)   yerel taslaklar: satış, maliyet, kâr, durum
//   ?sekme=yuklemeler&bas=          faturası SEBO'da henüz kesilmemiş araç yüklemeleri → "Taslak hazırla"
//   ?id=N                           taslak: satırlar (fire, satış fiyatı/tutarı), maliyet dökümü A/B/C/D (fiyat/tutar; D'de miktar),
//                                   özet (kâr, kg başı), yükleme değişti uyarısı, SEBO'da faturası kesildiyse karşılaştırma
// Yazma: sebo_fatura_hazirla_kaydet.php (TEK uç). SEBO'ya HİÇBİR ŞEY yazılmaz (gönderim adım 4, ayrı GO).
// Kapı: muhasebe_sayfa_can('sebo_fatura_hazirla') — Roller › muhasebe.sebo_fatura_hazirla.read (+ create/edit/delete); VARSAYILAN KAPALI.
// Kurallar ve doğrulama: config/sebo_fatura_hazirla_core.php · docs/SEBO_FATURA_HAZIRLAMA.md
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/sebo_fatura_hazirla_core.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('sebo_fatura_hazirla')) { forbidden(); }   // = sfh_can()
header('Cache-Control: no-store');
$pdo = db();

render_header('SEBO Fatura Hazırlama');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa sfh-sayfa">';
echo '<div class="sebo-baslik"><h1>SEBO Fatura Hazırlama</h1><p class="muted">SEBO araç yüklemesinden ihracat faturası ve maliyet taslağı hazırlayın. Miktarlar ve maliyet SEBO\'nun kurallarıyla dolar; taslak yalnız burada durur, SEBO\'ya hiçbir şey yazılmaz.</p></div>';
render_flash();

if (!sebo_kopru_hazir($pdo) || !sfh_hazir($pdo)) {
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>Fatura hazırlama tabloları ya da SEBO aynaları kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

$createCan = sfh_islem_can('create');
$editCan = sfh_islem_can('edit');
$deleteCan = sfh_islem_can('delete');
$csrf = '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
$gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$para = static fn(mixed $v): string => $v === null || $v === '' ? '' : number_format((float)$v, 2, ',', '.');
$ondalik = static fn(mixed $v, int $hane = 4): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, $hane, ',', '.'), '0'), ',');
$giris = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, ',', ''), '0'), ',');
$kg = static fn(mixed $v): string => sebo_palet_kg($v);
$url = static fn(array $p): string => 'sebo_fatura_hazirla.php' . ($p ? '?' . http_build_query($p) : '');
$kaynakRozet = static function (string $k): string {
    $sinif = match ($k) { 'sebo' => 'sebo-cevrimici', 'son' => '', 'elle' => 'sfh-elle', default => 'sebo-yok' };
    return '<span class="sebo-rozet ' . $sinif . '">' . h(SFH_KAYNAKLAR[$k] ?? ($k === '' ? '—' : $k)) . '</span>';
};
$kartAd = static function (array $c, string $tur, mixed $ref): string {
    if ($ref === null || $ref === '' || (int)$ref <= 0) return '<span class="muted">—</span>';
    $k = $c[$tur][(string)(int)$ref] ?? null;
    return $k === null ? '<span class="sebo-eksik" title="SEBO kart listesinde yok">#' . (int)$ref . '</span>' : h($k['ad'] !== '' ? $k['ad'] : $k['kod']);
};

// Maliyet tanımlarının durumu (adım 2 aynası) — taslak bunlarla hesaplanır
$mDurum = sebo_maliyet_durum($pdo);
if (!$mDurum['var']) {
    echo '<div class="card sebo-uyari"><b>Maliyet tanımları henüz SEBO\'dan gelmedi.</b> Ambalaj/palet reçeteleri, ortak maliyetler ve güncel fiyatlar köprü programı 1.7.0 ve üstüyle okunur; gelene dek taslak hazırlanamaz.</div>';
} elseif ($mDurum['fiyat_durum'] === 'yordam_guvensiz') {
    echo '<div class="card sebo-uyari"><b>SEBO maliyet fiyatı okunamadı:</b> ' . h($mDurum['fiyat_neden']) . ' Öneriler son bilinen fiyatlardan ya da son faturalardan gelir.</div>';
}

// ---------------------------------------------------------------- Taslak editörü
$id = isset($_GET['id']) && is_string($_GET['id']) && ctype_digit($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id > 0) {
    $t = sfh_taslak_getir($pdo, $id);
    echo '<p><a href="' . h($url([])) . '">← Taslaklar</a></p>';
    if ($t === null) {
        echo '<div class="card"><p>Taslak bulunamadı (silinmiş olabilir).</p></div></div>';
        render_footer();
        exit;
    }
    app_session_start();
    $geri = $_SESSION['sfh_girdi'] ?? null;
    unset($_SESSION['sfh_girdi']);
    $geri = is_array($geri) && (int)($geri['id'] ?? 0) === $id && is_array($geri['g'] ?? null) ? $geri['g'] : null;
    $gv = static function (string $alan, mixed $id2, string $varsayilan) use ($geri): string {
        if ($geri === null) return $varsayilan;
        $v = $id2 === null ? ($geri[$alan] ?? null) : (is_array($geri[$alan] ?? null) ? ($geri[$alan][$id2] ?? null) : null);
        return is_string($v) ? $v : $varsayilan;
    };
    $b = $t['taslak'];
    $yd = sfh_taslak_yukleme_durumu($pdo, $b);
    $oz = sfh_ozet($b, $t['satirlar'], $t['maliyet']);
    $yk = sfh_yukleme_oku($pdo, (int)$b['yukleme_ref']);
    $kartSatir = [['cari_ref' => $b['cari_ref']]];
    foreach ($t['satirlar'] as $s) $kartSatir[] = ['stok_ref' => $s['stok_ref'], 'ambalaj_ref' => $s['ambalaj_ref']];
    foreach ($t['maliyet'] as $m) {
        $kartSatir[] = ['stok_ref' => $m['stok_ref'], 'urun_ref' => $m['urun_ref']] + ($m['grubu'] === 'B' ? ['ambalaj_ref' => $m['tanim_ref']] : []) + ($m['grubu'] === 'C' ? ['palet_ref' => $m['tanim_ref']] : []);
    }
    $c = sebo_palet_kart_cozum($pdo, $kartSatir, [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['stok', 'urun_ref'], ['palet', 'palet_ref']]);
    $ortakAd = [];
    foreach (sfh_ortak_tanimlar($pdo) as $o) $ortakAd[(int)$o['sebo_ref']] = (string)$o['adi'];
    $dv = (string)$b['dov_kodu'] !== '' ? (string)$b['dov_kodu'] : ((int)($b['dov_ref'] ?? 0) > 0 ? '#' . (int)$b['dov_ref'] : '');
    $duzenlenir = $editCan && $b['durum'] === 'taslak';
    $dis = $duzenlenir ? '' : ' disabled';
    $ykBaslik = $yk === null ? 'ref ' . (int)$b['yukleme_ref'] : (string)$yk['baslik']['belge_no'] . ((string)$yk['baslik']['plaka'] !== '' ? ' · ' . (string)$yk['baslik']['plaka'] : '');

    echo '<div class="card sebo-yukleme-baslik"><h2>Fatura taslağı #' . $id . ' <span class="sebo-rozet">Taslak</span></h2>'
        . '<p class="muted">Araç yüklemesi ' . (muhasebe_sayfa_can('sebo_yukleme_fisleri') ? '<a href="sebo_yukleme_fisleri.php?ref=' . (int)$b['yukleme_ref'] . '">' . h($ykBaslik) . '</a>' : h($ykBaslik))
        . ' · Cari ' . $kartAd($c, 'cari', $b['cari_ref']) . ' · Hazırlandı ' . h($gun(substr((string)$b['created_at'], 0, 10))) . ($b['updated_at'] ? ' · Son düzeltme ' . h($gun(substr((string)$b['updated_at'], 0, 10))) : '') . '</p></div>';

    if ($yd['yok']) {
        echo '<div class="card sebo-uyari"><b>Araç yüklemesi SEBO\'da silinmiş ya da iptal edilmiş.</b> Bu taslak artık bir yüklemeye dayanmıyor; silebilirsiniz.</div>';
    } elseif ($yd['degisti']) {
        echo '<div class="card sebo-uyari"><b>Araç yüklemesi SEBO\'da değişti.</b> Miktarları güncellemek için “Yüklemeden yeniden hesapla”ya basın (fire ve elle girdiğiniz fiyatlar korunur).</div>';
    }
    $kars = $yd['fatura_ref'] !== null ? sfh_sebo_karsilastir($pdo, (int)$yd['fatura_ref'], $oz) : null;
    if ($yd['fatura_ref'] !== null) {
        echo '<div class="card"><h3>Bu yüklemenin faturası SEBO\'da kesildi</h3>';
        if ($kars === null) {
            echo '<p class="muted">Fatura (ref ' . (int)$yd['fatura_ref'] . ') henüz aynada yok.</p></div>';
        } else {
            $fl = muhasebe_sayfa_can('sebo_ihracat_faturalari') ? '<a href="sebo_ihracat_faturalari.php?ref=' . (int)$kars['fatura']['sebo_ref'] . '">' . h((string)$kars['fatura']['belge_no']) . '</a>' : h((string)$kars['fatura']['belge_no']);
            echo '<p class="muted">SEBO faturası ' . $fl . ' · ' . h($gun($kars['fatura']['tarih'])) . '. Taslak ile SEBO\'daki tutarlar:</p>'
                . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Kalem</th><th class="sayi">Taslak</th><th class="sayi">SEBO</th><th class="sayi">Fark</th></tr></thead><tbody>';
            $satirK = ['Satış tutarı (' . $dv . ')' => $kars['satir']];
            foreach (SFH_GRUPLAR as $g => $ad) $satirK[$g . ' · ' . $ad . ' (TL)'] = $kars['grup'][$g];
            foreach ($satirK as $ad => $v) {
                $fark = round($v['taslak'] - $v['sebo'], 2);
                echo '<tr><td>' . h($ad) . '</td><td class="sayi">' . h($para($v['taslak'])) . '</td><td class="sayi">' . h($para($v['sebo'])) . '</td>'
                    . '<td class="sayi">' . (abs($fark) < 0.01 ? '<span class="sebo-rozet sebo-cevrimici">aynı</span>' : h($para($fark))) . '</td></tr>';
            }
            echo '</tbody></table></div></div>';
        }
    }

    // Özet (JS canlı günceller)
    $kar = $oz['kar'];
    echo '<div class="card"><h3>Özet</h3><ul class="sebo-fatura-mozet sfh-ozet" id="sfhOzet">'
        . '<li><span>Net</span><b data-oz="net">' . h($kg($oz['net'])) . ' kg</b></li>'
        . '<li><span>Satış</span><b data-oz="tutar">' . h($para($oz['tutar'])) . ' ' . h($dv) . '</b></li>'
        . '<li><span>Satış (TL)</span><b data-oz="satis_tl">' . ($oz['satis_tl'] === null ? '<span class="muted">kur yok</span>' : h($para($oz['satis_tl']))) . '</b></li>'
        . '<li><span>Maliyet (TL)</span><b data-oz="maliyet">' . h($para($oz['maliyet'])) . '</b></li>'
        . '<li class="sebo-fatura-mtoplam"><span>Kâr (TL)</span><b data-oz="kar">' . ($kar === null ? '—' : h($para($kar)) . ($oz['kar_orani'] !== null ? ' <small>(%' . h($ondalik($oz['kar_orani'], 2)) . ')</small>' : '')) . '</b></li>'
        . '<li><span>Kg başı maliyet</span><b data-oz="kg_maliyet">' . ($oz['kg_maliyet'] === null ? '—' : h($ondalik($oz['kg_maliyet'], 4))) . ' TL</b></li>'
        . '<li><span>Kg başı satış</span><b data-oz="kg_satis_tl">' . ($oz['kg_satis_tl'] === null ? '—' : h($ondalik($oz['kg_satis_tl'], 4))) . ' TL</b></li>'
        . '</ul>'
        . ($oz['eksik_satis'] > 0 ? '<p class="sebo-uyari-metin">⚠ ' . $oz['eksik_satis'] . ' satırın satış fiyatı boş.</p>' : '')
        . ($oz['eksik_maliyet'] > 0 ? '<p class="sebo-uyari-metin">⚠ ' . $oz['eksik_maliyet'] . ' maliyet kaleminin fiyatı bulunamadı (0 yazıldı); kontrol edin.</p>' : '')
        . '</div>';

    echo '<form method="post" action="sebo_fatura_hazirla_kaydet.php" id="sfhForm" data-kur="' . h((string)($oz['kur'] ?? '')) . '">' . $csrf
        . '<input type="hidden" name="islem" value="kaydet"><input type="hidden" name="id" value="' . $id . '">';
    echo '<div class="card"><h3>Fatura bilgileri</h3><div class="sebo-form-izgara">'
        . '<label>Tarih<input type="date" name="tarih" required value="' . h($gv('tarih', null, (string)$b['tarih'])) . '"' . $dis . '></label>'
        . '<label>Döviz<input type="text" value="' . h($dv !== '' ? $dv : '—') . '" disabled></label>'
        . '<label>Kur<input type="text" name="dov_kuru" inputmode="decimal" data-sfh="kur" value="' . h($gv('dov_kuru', null, $giris($b['dov_kuru']))) . '"' . $dis . '></label>'
        . '<label class="sebo-genis">Açıklama<input type="text" name="aciklama" maxlength="160" value="' . h($gv('aciklama', null, (string)$b['aciklama'])) . '"' . $dis . '></label>'
        . '</div></div>';

    // Satırlar
    echo '<div class="card"><h3>Fatura satırları (' . count($t['satirlar']) . ')</h3><p class="muted">Miktarlar SEBO araç yüklemesinden gelir. Fire girin; fiyat ya da tutardan birini yazın (tutar yazılırsa fiyat = tutar ÷ net). Palet: SEBO her satıra yüklemenin toplam paletini yazar.</p>'
        . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-satirlar"><thead><tr>'
        . '<th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Safi</th><th class="sayi">Fire</th><th class="sayi">Net</th>'
        . '<th class="sayi">Fiyat (' . h($dv) . ')</th><th class="sayi">Tutar (' . h($dv) . ')</th><th class="sayi">Kg maliyet (' . h($dv) . ')</th><th>Fiyat kaynağı</th></tr></thead><tbody>';
    foreach ($t['satirlar'] as $s) {
        $sid = (int)$s['id'];
        $sm = $oz['satir_maliyet'][$sid] ?? null;
        echo '<tr data-satir="' . $sid . '" data-stok="' . (int)$s['stok_ref'] . '" data-amb="' . (int)$s['ambalaj_ref'] . '" data-safi="' . h((string)(float)$s['safi']) . '">'
            . '<td>' . $kartAd($c, 'stok', $s['stok_ref']) . '</td><td>' . $kartAd($c, 'ambalaj', $s['ambalaj_ref']) . '</td>'
            . '<td class="sayi">' . h($kg($s['palet'])) . '</td><td class="sayi">' . h($kg($s['adet'])) . '</td><td class="sayi">' . h($kg($s['safi'])) . '</td>'
            . '<td class="sayi"><input type="text" inputmode="decimal" name="fire[' . $sid . ']" data-sfh="fire" aria-label="Fire" value="' . h($gv('fire', $sid, $giris($s['fire']))) . '"' . $dis . '></td>'
            . '<td class="sayi" data-sfh="net">' . h($kg($s['net'])) . '</td>'
            . '<td class="sayi"><input type="text" inputmode="decimal" name="fiyat[' . $sid . ']" data-sfh="fiyat" aria-label="Fiyat" value="' . h($gv('fiyat', $sid, $giris($s['fiyat']))) . '"' . $dis . '></td>'
            . '<td class="sayi"><input type="text" inputmode="decimal" name="tutar[' . $sid . ']" data-sfh="tutar" aria-label="Tutar" value="' . h($gv('tutar', $sid, $s['tutar'] === null ? '' : number_format((float)$s['tutar'], 2, ',', ''))) . '"' . $dis . '>'
            . '<input type="hidden" name="tutar_elle[' . $sid . ']" data-sfh="tutar_elle" value="' . h($gv('tutar_elle', $sid, '0')) . '"></td>'
            . '<td class="sayi" data-sfh="kg_maliyet">' . h($sm === null || $sm['doviz'] === null ? '' : $ondalik($sm['doviz'])) . '</td>'
            . '<td>' . $kaynakRozet((string)$s['fiyat_kaynak']) . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><th colspan="2">Toplam</th><th class="sayi">' . h($kg($b['palet'])) . '</th><th class="sayi">' . h($kg($b['adet'])) . '</th><th class="sayi">' . h($kg($oz['safi'])) . '</th>'
        . '<th class="sayi" data-oz="fire">' . h($kg($b['fire'])) . '</th><th class="sayi" data-oz="net2">' . h($kg($oz['net'])) . '</th><th></th><th class="sayi" data-oz="tutar2">' . h($para($oz['tutar'])) . '</th><th colspan="2"></th></tr></tfoot></table></div></div>';

    // Maliyet dökümü
    echo '<div class="card"><h3>Maliyet dökümü <span class="muted">(TL)</span></h3><p class="muted">Miktarlar SEBO reçetelerinden gelir (ortak maliyette miktar değiştirilebilir). Fiyat önerisi: SEBO\'nun hesapladığı güncel maliyet fiyatı, yoksa aynı kalemin son SEBO faturasındaki fiyatı. Fiyat ya da tutardan birini yazın.</p>';
    $gruplu = [];
    foreach ($t['maliyet'] as $m) $gruplu[$m['grubu']][] = $m;
    foreach (SFH_GRUPLAR as $g => $gAd) {
        $liste = $gruplu[$g] ?? [];
        echo '<details class="sebo-fatura-grup" open data-grup="' . h($g) . '"><summary>' . h($g . ' · ' . $gAd) . ' — <span data-oz="grup_' . h($g) . '">' . h($para($oz['grup'][$g])) . '</span> TL <span class="muted">(' . count($liste) . ' kalem)</span></summary>';
        if (!$liste) {
            echo '<p class="muted">' . ($g === 'B' ? 'Bu ambalajların SEBO reçetesi yok.' : ($g === 'C' ? 'Bu paletlerin SEBO reçetesi yok.' : 'Kalem yok.')) . '</p></details>';
            continue;
        }
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-maliyet"><thead><tr><th>Kalem</th>'
            . ($g === 'D' ? '<th>Miktar yeri</th>' : '<th>Ürün</th>') . ($g === 'B' ? '<th>Ambalaj</th>' : ($g === 'C' ? '<th>Palet</th>' : ''))
            . '<th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi">Tutar</th><th class="sayi">SEBO hesabı</th><th>Fiyat kaynağı</th></tr></thead><tbody>';
        foreach ($liste as $m) {
            $mid = (int)$m['id'];
            $kalem = $g === 'D' ? h($ortakAd[(int)$m['ortak_ref']] ?? ('ortak #' . (int)$m['ortak_ref'])) . '<br><span class="muted">' . $kartAd($c, 'stok', $m['stok_ref']) . '</span>' : $kartAd($c, 'stok', $m['stok_ref']);
            $yer = match ((int)($m['miktar_yeri'] ?? 0)) { 3 => 'kg başı (toplam safi)', 1, 6 => 'sevkiyat başı', default => '—' };
            echo '<tr data-maliyet="' . $mid . '" data-grup="' . h($g) . '" data-urun="' . (int)$m['urun_ref'] . '" data-tanim="' . (int)$m['tanim_ref'] . '"><td>' . $kalem . '</td>'
                . ($g === 'D' ? '<td>' . h($yer) . '</td>' : '<td>' . $kartAd($c, 'stok', $m['urun_ref']) . '</td>')
                . ($g === 'B' ? '<td>' . $kartAd($c, 'ambalaj', $m['tanim_ref']) . '</td>' : ($g === 'C' ? '<td>' . $kartAd($c, 'palet', $m['tanim_ref']) . '</td>' : ''))
                . '<td class="sayi">' . ($g === 'D'
                    ? '<input type="text" inputmode="decimal" name="mmiktar[' . $mid . ']" data-sfh="mmiktar" aria-label="Miktar" value="' . h($gv('mmiktar', $mid, $giris($m['miktar']))) . '"' . $dis . '>'
                    : '<span data-sfh="mmiktar_metin" data-deger="' . h((string)(float)$m['miktar']) . '">' . h($ondalik($m['miktar'])) . '</span>') . '</td>'
                . '<td class="sayi"><input type="text" inputmode="decimal" name="mfiyat[' . $mid . ']" data-sfh="mfiyat" aria-label="Fiyat" value="' . h($gv('mfiyat', $mid, $giris($m['fiyat']))) . '"' . $dis . '></td>'
                . '<td class="sayi"><input type="text" inputmode="decimal" name="mtutar[' . $mid . ']" data-sfh="mtutar" aria-label="Tutar" value="' . h($gv('mtutar', $mid, number_format((float)$m['tutar'], 2, ',', ''))) . '"' . $dis . '>'
                . '<input type="hidden" name="mtutar_elle[' . $mid . ']" data-sfh="mtutar_elle" value="' . h($gv('mtutar_elle', $mid, '0')) . '"></td>'
                . '<td class="sayi">' . ($m['hesaplanan_fiyat'] === null ? '<span class="muted">—</span>' : h($ondalik($m['hesaplanan_fiyat']))) . '</td>'
                . '<td>' . $kaynakRozet((string)$m['fiyat_kaynak']) . '</td></tr>';
        }
        echo '</tbody></table></div></details>';
    }
    echo '</div>';
    if ($duzenlenir) echo '<div class="sebo-dugmeler sfh-kaydet"><button type="submit" class="btn btn-primary">Kaydet</button></div>';
    echo '</form>';

    if ($duzenlenir || ($deleteCan && $b['durum'] === 'taslak')) {
        echo '<div class="card"><h3>Diğer işlemler</h3><div class="sebo-dugmeler">';
        $islemForm = static fn(string $islem, string $etiket, string $onay = '', string $sinif = 'btn'): string => '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form"'
            . ($onay !== '' ? ' data-onay="' . h($onay) . '"' : '') . '>' . $csrf . '<input type="hidden" name="islem" value="' . h($islem) . '"><input type="hidden" name="id" value="' . $id . '">'
            . '<button type="submit" class="' . h($sinif) . '">' . h($etiket) . '</button></form>';
        if ($duzenlenir && !$yd['yok']) {
            echo $islemForm('yenile', 'Yüklemeden yeniden hesapla', 'Miktarlar SEBO araç yüklemesinden ve reçetelerden yeniden hesaplanacak; fire ve fiyatlar korunur. Kaydedilmemiş değişiklikler kaybolur. Devam edilsin mi?');
            echo $islemForm('fiyat_oner', 'Maliyet fiyatlarını yeniden öner', 'Tüm maliyet fiyatları SEBO\'nun güncel önerisine dönecek (elle girdikleriniz dahil). Satış fiyatı ve fire korunur. Devam edilsin mi?');
        }
        if ($deleteCan && $b['durum'] === 'taslak') echo $islemForm('sil', 'Taslağı sil', 'Taslak kalıcı olarak silinecek. Emin misiniz?', 'btn btn-danger');
        echo '</div></div>';
    }
    echo '<script src="assets/sebo_fatura_hazirla.js?v=' . h(APP_SURUM) . '" defer></script>';
    echo '</div>';
    render_footer();
    exit;
}

// ---------------------------------------------------------------- Liste sekmeleri
$sekmeler = ['taslaklar' => 'Taslaklar', 'yuklemeler' => 'Faturası kesilmemiş yüklemeler'];
$sekme = isset($sekmeler[(string)($_GET['sekme'] ?? '')]) ? (string)$_GET['sekme'] : 'taslaklar';
echo '<nav class="sebo-sekmeler" aria-label="Fatura hazırlama sekmeleri">';
foreach ($sekmeler as $k => $et) echo '<a href="' . h($url(['sekme' => $k])) . '"' . ($k === $sekme ? ' class="aktif" aria-current="page"' : '') . '>' . h($et) . '</a>';
echo '</nav>';

if ($sekme === 'yuklemeler') {
    $bas = isset($_GET['bas']) && is_string($_GET['bas']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['bas']) && checkdate((int)substr($_GET['bas'], 5, 2), (int)substr($_GET['bas'], 8, 2), (int)substr($_GET['bas'], 0, 4))
        ? $_GET['bas'] : date('Y-m-d', strtotime('-60 days'));
    $liste = sfh_yukleme_adaylari($pdo, ['bas' => $bas]);
    $c = sebo_palet_kart_cozum($pdo, $liste, [['cari', 'cari_ref']]);
    echo '<form method="get" class="card sebo-suzgec"><input type="hidden" name="sekme" value="yuklemeler"><label>Başlangıç tarihi <input type="date" name="bas" value="' . h($bas) . '" onchange="this.form.submit()"></label>'
        . '<span class="muted">SEBO\'da faturası kesilmemiş, iptal edilmemiş araç yüklemeleri (en yeniden).</span></form>';
    echo '<div class="card"><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Yükleme</th><th>Tarih</th><th>Cari</th><th>Plaka</th><th class="sayi">Palet</th><th class="sayi">Safi kg</th><th>İşlem</th></tr></thead><tbody>';
    if (!$liste) echo '<tr><td colspan="7" class="tk-tek">Bu tarihten sonra faturası kesilmemiş araç yüklemesi yok.</td></tr>';
    foreach ($liste as $r) {
        $tid = (int)($r['taslak_id'] ?? 0);
        $islem = $tid > 0 ? '<a class="btn btn-sm" href="' . h($url(['id' => $tid])) . '">Taslağı aç</a>'
            : ($createCan && $mDurum['var'] ? '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form">' . $csrf . '<input type="hidden" name="islem" value="olustur">'
                . '<input type="hidden" name="yukleme_ref" value="' . (int)$r['sebo_ref'] . '"><button type="submit" class="btn btn-sm btn-primary">Taslak hazırla</button></form>' : '<span class="muted">—</span>');
        echo '<tr><td>' . (muhasebe_sayfa_can('sebo_yukleme_fisleri') ? '<a href="sebo_yukleme_fisleri.php?ref=' . (int)$r['sebo_ref'] . '">' . h((string)$r['belge_no']) . '</a>' : h((string)$r['belge_no'])) . '</td>'
            . '<td>' . h($gun($r['tarih'])) . '</td><td>' . $kartAd($c, 'cari', $r['cari_ref']) . '</td><td>' . h((string)$r['plaka']) . '</td>'
            . '<td class="sayi">' . h($kg($r['palet'])) . '</td><td class="sayi">' . h($kg($r['safi'])) . '</td><td>' . $islem . '</td></tr>';
    }
    echo '</tbody></table></div></div></div>';
    render_footer();
    exit;
}

$liste = sfh_taslak_liste($pdo);
$c = sebo_palet_kart_cozum($pdo, $liste, [['cari', 'cari_ref']]);
echo '<div class="card"><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Taslak</th><th>Araç yüklemesi</th><th>Cari</th><th class="sayi">Net kg</th><th class="sayi">Satış</th><th class="sayi">Maliyet (TL)</th><th class="sayi">Kâr (TL)</th><th>Durum</th></tr></thead><tbody>';
if (!$liste) echo '<tr><td colspan="8" class="tk-tek">Henüz taslak yok. “Faturası kesilmemiş yüklemeler” sekmesinden bir yükleme seçip “Taslak hazırla”ya basın.</td></tr>';
foreach ($liste as $r) {
    $kur = (float)($r['dov_kuru'] ?? 0);
    $kar = $kur > 0 && $r['tutar'] !== null ? round((float)$r['tutar'] * $kur - (float)$r['maliyet_tutar'], 2) : null;
    $dv = (string)$r['dov_kodu'];
    if ($r['yk_belge_no'] === null || (int)$r['yk_silindi'] === 1 || (int)$r['yk_iptal'] === 1) $durum = '<span class="sebo-rozet sebo-yok">Yükleme yok / iptal</span>';
    elseif ((int)($r['yk_ftr_ref'] ?? 0) > 0) $durum = '<span class="sebo-rozet sebo-cevrimici">SEBO\'da faturası kesildi</span>';
    elseif ((string)$r['yk_hash'] !== (string)$r['yukleme_hash']) $durum = '<span class="sebo-rozet sebo-gecikmeli">Yükleme değişti</span>';
    else $durum = '<span class="sebo-rozet">Taslak</span>';
    echo '<tr><td><a href="' . h($url(['id' => (int)$r['id']])) . '">#' . (int)$r['id'] . ' · ' . h($gun($r['tarih'])) . '</a></td>'
        . '<td>' . h(trim((string)($r['yk_belge_no'] ?? ('ref ' . (int)$r['yukleme_ref'])) . ((string)($r['yk_plaka'] ?? '') !== '' ? ' · ' . (string)$r['yk_plaka'] : ''))) . '</td>'
        . '<td>' . $kartAd($c, 'cari', $r['cari_ref']) . '</td><td class="sayi">' . h($kg($r['net'])) . '</td>'
        . '<td class="sayi">' . h($para($r['tutar'])) . ' ' . h($dv) . '</td><td class="sayi">' . h($para($r['maliyet_tutar'])) . '</td>'
        . '<td class="sayi">' . ($kar === null ? '<span class="muted">kur yok</span>' : h($para($kar))) . '</td><td>' . $durum . '</td></tr>';
}
echo '</tbody></table></div></div></div>';
render_footer();
