<?php
// =========================================================
// config/ihracat_maliyet_ekran.php — İhracat ve Maliyet: TEK FATURA EKRANI (v740, 2. aşama)
//   Kesilmiş fatura (?ref=) ile taslak (?taslak=) aynı yerleşimi kullanır: üst çubuk · belge alanları · satırlar +
//   satır maliyet şeridi · Miktarlar / Partiler / Toplam. Buradaki işlevler yalnız HTML üretir; SORGU ve YAZMA YOK.
//   Şeridi ve telefon kartındaki A–E kutularını assets/ihracat_maliyet.js satırın data-im-* verisinden doldurur.
// =========================================================
declare(strict_types=1);

/** Telefonda "Diğer alanlar"ın içinde duran belge alanları. */
const IM_SEYREK_ALANLAR = ['gonderici', 'cikis_yeri', 'teslim_yeri', 'avans', 'gcb_no', 'takip_no', 'aciklama'];
const IM_DAGILIM_GRUPLARI = ['a' => 'A · Ürün', 'b' => 'B · Ambalaj', 'c' => 'C · Palet', 'd' => 'D · Ortak', 'e' => 'E · Özel'];

/**
 * Fiyatı girilmemiş maliyet kalemi olan gruplar, satır satır (yalnız taslakta: kalemin fiyat_kaynak'ı 'yok').
 * Kural im_satir_dagilim() ile aynı: A ve E ürüne, B ürün + ambalaja, C satırın palet tanımlarına (bağ bilinmiyorsa ürüne), D bütün satırlara yazılır.
 * @return array<int,list<string>> satır anahtarı => ['b','c',…]
 */
function im_satir_eksik_gruplar(array $satirlar, array $maliyet): array
{
    $urun = ['A' => [], 'E' => []];
    $amb = $palet = [];
    $ortak = false;
    foreach ($maliyet as $m) {
        if ((string)($m['fiyat_kaynak'] ?? '') !== 'yok') continue;
        $g = (string)$m['grubu'];
        $u = (int)($m['urun_ref'] ?? 0);
        if ($g === 'A' || $g === 'E') $urun[$g][$u] = true;
        elseif ($g === 'C') $palet[$u][] = (int)($m['tanim_ref'] ?? 0);
        elseif ($g === 'B') $amb[$u . '|' . (int)($m['tanim_ref'] ?? 0)] = true;
        elseif ($g === 'D') $ortak = true;
    }
    $o = [];
    foreach ($satirlar as $s) {
        $u = (int)$s['stok_ref'];
        $l = [];
        if (isset($urun['A'][$u])) $l[] = 'a';
        if (isset($amb[$u . '|' . (int)($s['ambalaj_ref'] ?? 0)])) $l[] = 'b';
        $pt = $s['palet_tanimlari'] ?? null;
        if (is_array($pt) ? array_intersect($palet[$u] ?? [], $pt) : isset($palet[$u])) $l[] = 'c';
        if ($ortak) $l[] = 'd';
        if (isset($urun['E'][$u])) $l[] = 'e';
        $o[im_satir_anahtar($s)] = $l;
    }
    return $o;
}

/** Üst çubuk: başlık + açıklama satırı + düğmeler. $geriHtml: başlıktaki "Listeye dön"; düğmelerin dışında durur, telefonda alta inmez. $altCubuk: telefonda düğmeler altta sabit durur (taslakta orada Kaydet şeridi var). */
function im_ekran_ust(string $baslikHtml, string $altHtml, string $dugmeHtml, string $geriHtml = '', bool $altCubuk = false): string
{
    return '<div class="card im-ust' . ($altCubuk ? ' im-ust-altta' : '') . '"><div class="im-ust-sol"><h1>' . $baslikHtml . '</h1>' . ($altHtml !== '' ? '<p class="muted">' . $altHtml . '</p>' : '') . '</div>'
        . '<div class="im-dugmeler">' . $dugmeHtml . '</div>' . $geriHtml . '</div>';
}

/** Pencerenin en altındaki bilgi şeridi (Ref, işlem, kullanıcı, tarih). Boş değer yazılmaz. @param array<string,string> $kalemler etiket => düz metin */
function im_ekran_dip(array $kalemler): string
{
    $s = '';
    foreach ($kalemler as $ad => $deger) {
        if (trim($deger) !== '') $s .= '<li><span>' . h($ad) . '</span> <b>' . h($deger) . '</b></li>';
    }
    return $s === '' ? '' : '<ul class="pt-dip">' . $s . '</ul>';
}

/** Salt okunur alan. Değer boşsa çizgi. $sinif: alanın yeri (im-a-…); im-seyrek telefonda "Diğer alanlar"ın içinde durur. */
function im_ekran_alan(string $etiket, string $degerHtml, string $sinif = ''): string
{
    return '<div class="im-alan im-salt' . ($sinif !== '' ? ' ' . $sinif : '') . '"><span>' . h($etiket) . '</span><b>' . ($degerHtml === '' ? '—' : $degerHtml) . '</b></div>';
}

/**
 * Belge ve sevk bilgileri. Bilgisayarda bütün alanlar görünür; telefonda seyrek kullanılanlar (im-seyrek) "Diğer alanlar" düğmesinin
 * arkasında kapalı başlar (assets/ihracat_maliyet.js). $acikTut: yazılanlar geri döndüyse telefonda da açık kalır.
 */
function im_ekran_belge(string $alanlarHtml, string $altHtml = '', bool $acikTut = false): string
{
    $seyrek = substr_count($alanlarHtml, 'im-seyrek');
    return '<section class="card im-belge" data-im-belge' . ($acikTut ? '="acik"' : '') . ' aria-label="Belge ve sevk bilgileri"><div class="im-alanlar" id="imAlanlar">' . $alanlarHtml . '</div>'
        . ($seyrek > 0 ? '<button type="button" class="pt-diger" data-im-belge-ac aria-expanded="true" aria-controls="imAlanlar">Diğer alanlar (' . $seyrek . ')</button>' : '') . $altHtml . '</section>';
}

/** Satırın dağılım verisi (tr data-im-*); $d null ise boş. @param list<string> $eksik */
function im_ekran_satir_veri(?array $d, string $urun, array $eksik, string $kzMetin): string
{
    if ($d === null) return '';
    $o = im_ekran_dagilim_metin($d) + ['kz' => $kzMetin];
    $s = ' data-im-urun="' . h($urun) . '"';
    foreach ($o as $k => $v) $s .= ' data-im-' . $k . '="' . h($v) . '"';
    return $s . ($eksik ? ' data-im-eksik="' . h(implode(' ', $eksik)) . '"' : '');
}

/** @return array{a:string,b:string,c:string,d:string,e:string,fiyat:string,maliyet:string} */
function im_ekran_dagilim_metin(array $d): array
{
    $on = static fn(mixed $v): string => rtrim(rtrim(number_format((float)$v, 4, ',', '.'), '0'), ',');
    return ['a' => $on($d['A']), 'b' => $on($d['B']), 'c' => $on($d['C']), 'd' => $on($d['D']), 'e' => $on($d['E']), 'fiyat' => $on($d['fiyat']), 'maliyet' => sebo_fatura_para($d['maliyet'])];
}

/** Grup değeri: fiyatı girilmemiş ve değeri 0 olan grupta "fiyat yok". JS (yazGrup) ile aynı kural. */
function im_ekran_grup_metin(string $deger, bool $eksik): string
{
    return $eksik && $deger === '0' ? 'fiyat yok' : $deger;
}

/** Telefon kartında satırın A–E kutuları + satır maliyeti (geniş ekranda gizli hücre). @param list<string> $eksik */
function im_ekran_satir_kutulari(?array $d, array $eksik): string
{
    if ($d === null) return '<td class="im-h-dagilim"></td>';
    $m = im_ekran_dagilim_metin($d);
    $k = '';
    foreach (IM_DAGILIM_GRUPLARI as $g => $ad) {
        $e = in_array($g, $eksik, true);
        $k .= '<span data-im-kutu="' . $g . '"' . ($e ? ' class="im-fiyatsiz"' : '') . '><i>' . h(substr($ad, strpos($ad, '· ') + 3)) . '</i><b>' . h(im_ekran_grup_metin($m[$g], $e)) . '</b></span>';
    }
    return '<td class="im-h-dagilim"><div class="im-kutular">' . $k . '</div><div class="im-kutu-alt"><i>Satır maliyeti</i><b data-im-kutu="maliyet">' . h($m['maliyet']) . '</b></div></td>';
}

/** Seçili satırın maliyet şeridi. @param list<string> $eksik */
function im_ekran_serit(array $d, string $urun, array $eksik): string
{
    $m = im_ekran_dagilim_metin($d);
    $s = '<div class="im-serit" data-im-dagilim aria-live="polite"><p class="im-serit-ad">Kg başına maliyet (TL)<b data-im-alan="urun">' . h($urun) . '</b></p><ul>';
    foreach (IM_DAGILIM_GRUPLARI as $g => $ad) {
        $e = in_array($g, $eksik, true);
        $s .= '<li' . ($e ? ' class="im-fiyatsiz"' : '') . '><span>' . h($ad) . '</span><b data-im-alan="' . $g . '">' . h(im_ekran_grup_metin($m[$g], $e)) . '</b></li>';
    }
    return $s . '<li class="im-vurgu"><span>Maliyet fiyatı</span><b data-im-alan="fiyat">' . h($m['fiyat']) . '</b></li>'
        . '<li><span>Satır maliyeti</span><b data-im-alan="maliyet">' . h($m['maliyet']) . '</b></li></ul></div>';
}

/** SEBO'daki Notlar penceresi. $yaz: taslakta formun parçası olan kutu; null ise yalnız okunur. */
function im_ekran_notlar(string $metin, ?string $yaz = null): string
{
    $govde = $yaz ?? ($metin === '' ? '<p class="muted">Bu faturada not yok.</p>' : '<p class="imn-metin">' . nl2br(h($metin)) . '</p>');
    return '<dialog class="imn-dialog" id="imnDialog" aria-labelledby="imnBaslik" tabindex="-1"><div class="imn-ust"><h2 id="imnBaslik">Notlar</h2>'
        . '<button type="button" class="btn btn-sm" data-imn-kapat>' . ($yaz === null ? 'Kapat' : 'Tamam') . '</button></div><div class="imn-govde">' . $govde . '</div></dialog>';
}

/** Notlar düğmesi; not varsa işaretli. */
function im_ekran_not_dugmesi(bool $dolu): string
{
    return '<button type="button" class="btn btn-sm im-not-ac" data-im-not-ac aria-haspopup="dialog"' . ($dolu ? ' data-dolu="1" title="Not var"' : '') . '>Notlar</button>';
}

/** Miktarlar: [etiket => [değer, data-oz|'' , not|'']]. */
function im_ekran_miktarlar(array $kalemler): string
{
    $s = '<section class="card im-miktarlar"><h3>Miktarlar</h3><ul>';
    foreach ($kalemler as $ad => [$deger, $oz, $not]) {
        $s .= '<li><span>' . h($ad) . '</span><b' . ($oz !== '' ? ' data-oz="' . h($oz) . '"' : '') . '>' . ($deger === '' ? '—' : h($deger)) . '</b>' . ($not !== '' ? '<small>' . h($not) . '</small>' : '') . '</li>';
    }
    return $s . '</ul></section>';
}

/** Satırların paletleri toplamı fatura paletinden büyükse aynı palet birden çok satırda sayılmıştır. */
function im_ekran_palet_notu(array $satirlar, mixed $faturaPalet): string
{
    $t = array_sum(array_map(static fn(array $s): float => (float)($s['palet'] ?? 0), $satirlar));
    return count($satirlar) > 1 && (float)$faturaPalet > 0 && $t > (float)$faturaPalet + 0.0001 ? 'ortak palet' : '';
}

/** Partiler tablosu. @param list<array<string,mixed>> $partiler im_partiler_yuklemeler() çıktısı */
function im_ekran_partiler(array $partiler, bool $cokluYukleme, callable $stokAd, callable $ambAd): string
{
    if (!$partiler) return '';
    $s = '<section class="card im-partiler"><h3>Partiler</h3><div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr>'
        . ($cokluYukleme ? '<th>Yükleme</th>' : '')
        . '<th>Parti</th><th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Brüt KG</th><th class="sayi">Net KG</th></tr></thead><tbody>';
    foreach ($partiler as $p) {
        $s .= '<tr>' . ($cokluYukleme ? '<td>' . h($p['yukleme_belge_no'] !== '' ? $p['yukleme_belge_no'] : '#' . $p['yukleme_ref']) . '</td>' : '')
            . '<td>' . ($p['parti'] !== '' ? h($p['parti']) : '<span class="muted">—</span>') . '</td><td>' . $stokAd($p['stok_ref']) . '</td><td>' . $ambAd($p['ambalaj_ref']) . '</td>'
            . '<td class="sayi">' . (int)$p['palet'] . '</td><td class="sayi">' . h(sebo_palet_kg($p['adet'])) . '</td><td class="sayi">' . h(sebo_palet_kg($p['darali'])) . '</td><td class="sayi">' . h(sebo_palet_kg($p['safi'])) . '</td></tr>';
    }
    return $s . '</tbody></table></div></section>';
}
