<?php
// =========================================================
// config/ihracat_maliyet_pencere.php — İhracat ve Maliyet: "Maliyetler" penceresi (v741). SEBO'nun Maliyet Tablosu gibi tek düz liste.
//   Fatura ekranının (?ref) ve taslağın (?taslak) üstünde <dialog> olarak açılır; sayfada yalnız grup toplamları (özet kartı) kalır.
//   Taslakta pencere #sfhForm'un İÇİNDEDİR: kutular aynı formla kaydedilir, Kapat yazılanları silmez.
//   Fiyat kuralı (SEBO): hesaplanan fiyat varsa kutuya yazılır, yoksa kutu BOŞ kalır; son faturanın fiyatı yalnız düğmeyle yazılır.
// Aynı kalem listesi (im_maliyet_kalemleri) ekranda, pencerede ve Excel'de kullanılır.
// Canlı hesap: assets/sebo_fatura_hazirla.js · aç/kapat ve karşılaştırma: assets/ihracat_maliyet.js · görünüm: .imm-* (assets/ihracat_maliyet.css)
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/ihracat_maliyet_core.php';

/** Taslağın kart adları (cari, stok, ambalaj, palet) ve ortak maliyet adları. @return array{0:array<string,mixed>,1:array<int,string>} */
function im_taslak_kartlari(PDO $pdo, array $t): array
{
    $satir = [['cari_ref' => $t['taslak']['cari_ref']]];
    foreach ($t['satirlar'] as $s) $satir[] = ['stok_ref' => $s['stok_ref'], 'ambalaj_ref' => $s['ambalaj_ref']];
    foreach ($t['maliyet'] as $m) {
        $satir[] = ['stok_ref' => $m['stok_ref'], 'urun_ref' => $m['urun_ref']] + ($m['grubu'] === 'B' ? ['ambalaj_ref' => $m['tanim_ref']] : []) + ($m['grubu'] === 'C' ? ['palet_ref' => $m['tanim_ref']] : []);
    }
    $ortak = [];
    foreach (sfh_ortak_tanimlar($pdo) as $o) $ortak[(int)$o['sebo_ref']] = (string)$o['adi'];
    return [sebo_palet_kart_cozum($pdo, $satir, [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['stok', 'urun_ref'], ['palet', 'palet_ref']]), $ortak];
}

/** Taslağın fatura numarası: düzeltmede kesilmiş faturanın, yenide araç yüklemesinin belge numarası. $yk okunmuşsa verilir. */
function im_taslak_belge_no(PDO $pdo, array $b, ?array $yk = null): string
{
    if ((int)($b['sebo_ref'] ?? 0) > 0) return im_fatura_belge_no($pdo, (int)$b['sebo_ref']);
    $yk ??= sfh_yukleme_oku($pdo, (int)$b['yukleme_ref']);
    return (string)($yk['baslik']['belge_no'] ?? '');
}

/** Fiyat ile hesaplanan fiyat aynı sayılır mı (4 hane)? */
function im_fiyat_ayni(float $fiyat, float $hesaplanan): bool { return abs($fiyat - $hesaplanan) < 0.00005; }

/**
 * Maliyet satırlarını ekran/Excel için düz listeye çevirir (sıra korunur: grup, sonra kayıt sırası).
 * fiyat null = girilmemiş (taslakta fiyat_kaynak 'yok'); hesaplanan null = yok (0 da yok sayılır).
 * @param list<array<string,mixed>> $maliyet @param array<string,mixed> $c kart çözümü @param array<int,string> $ortakAd
 * @return list<array{id:int,grubu:string,stok_ref:int,urun_ref:int,tanim_ref:int,kalem:string,urun:string,tanim:string,yer:string,alt:string,miktar:?float,fiyat:?float,hesaplanan:?float,tutar:?float,kaynak:string,fark:?float}>
 */
function im_maliyet_kalemleri(array $maliyet, array $c, array $ortakAd = []): array
{
    $o = [];
    foreach ($maliyet as $m) {
        $g = (string)($m['grubu'] ?? '');
        $ortak = (int)($m['ortak_ref'] ?? 0);
        $stok = im_kart_metin($c, 'stok', $m['stok_ref'] ?? null);
        $kalem = $g === 'D' && $ortak > 0 ? ($ortakAd[$ortak] ?? 'ortak #' . $ortak) : $stok;
        $urun = (int)($m['urun_ref'] ?? 0) > 0 ? im_kart_metin($c, 'stok', $m['urun_ref']) : 'Tüm ürünler';
        $tanim = $g === 'B' ? im_kart_metin($c, 'ambalaj', $m['tanim_ref'] ?? null) : ($g === 'C' ? im_kart_metin($c, 'palet', $m['tanim_ref'] ?? null) : '');
        $yer = match ((int)($m['miktar_yeri'] ?? 0)) { 3 => 'kg başı (toplam net KG)', 1, 6 => 'sevkiyat başı', default => '' };
        $alt = array_values(array_unique(array_filter([$ortak > 0 && $stok !== $kalem ? $stok : '', $tanim, $urun !== $kalem ? $urun : '', $yer], static fn(string $x): bool => $x !== '')));
        $kaynak = (string)($m['fiyat_kaynak'] ?? '');
        $fiyat = $kaynak === 'yok' || $m['fiyat'] === null ? null : (float)$m['fiyat'];
        $hes = ($m['hesaplanan_fiyat'] ?? null) === null || (float)$m['hesaplanan_fiyat'] <= 0 ? null : (float)$m['hesaplanan_fiyat'];
        $o[] = ['id' => (int)($m['id'] ?? 0), 'grubu' => $g, 'stok_ref' => (int)($m['stok_ref'] ?? 0), 'urun_ref' => (int)($m['urun_ref'] ?? 0), 'tanim_ref' => (int)($m['tanim_ref'] ?? 0),
            'kalem' => $kalem, 'urun' => $urun, 'tanim' => $tanim, 'yer' => $yer, 'alt' => implode(' · ', $alt),
            'miktar' => $m['miktar'] === null ? null : (float)$m['miktar'], 'fiyat' => $fiyat, 'hesaplanan' => $hes,
            'tutar' => $kaynak === 'yok' || $m['tutar'] === null ? null : (float)$m['tutar'], 'kaynak' => $kaynak,
            'fark' => $fiyat === null || $hes === null ? null : (im_fiyat_ayni($fiyat, $hes) ? 0.0 : round($fiyat - $hes, 4))];
    }
    return $o;
}

/** Fark sütunu metni: aynı · +0,25 · −0,10; hesaplanan yoksa fiyatın nereden geldiği (elle / son fatura). JS'teki farkYaz() ile aynı. */
function im_maliyet_fark_metin(array $k): string
{
    if ($k['fiyat'] === null) return '';
    if ($k['fark'] === null) return in_array($k['kaynak'], ['elle', 'son'], true) ? SFH_KAYNAKLAR[$k['kaynak']] : '';
    if ($k['fark'] === 0.0) return 'aynı';
    return ($k['fark'] > 0 ? '+' : '−') . rtrim(rtrim(number_format(abs($k['fark']), 4, ',', '.'), '0'), ',');
}

/** "Fiyatları karşılaştır"da kalan satır: fiyatı girilmemiş ya da hesaplanandan farklı. */
function im_maliyet_farkli(array $k): bool { return $k['fiyat'] === null || ($k['fark'] !== null && $k['fark'] !== 0.0); }

/** Eksik fiyat uyarısı (özet kartı); JS sayı değişince aynı metni yazar. */
function im_maliyet_eksik_metin(int $n): string { return '⚠ ' . $n . ' maliyet kaleminin fiyatı girilmemiş.'; }

/**
 * Grup toplamları listesi. $gruplar: kod => [ad, tutar]; $canli = true → JS'in güncellediği data-oz kancaları.
 */
function im_maliyet_grup_listesi(array $gruplar, callable $para, bool $canli): string
{
    $o = '<ul class="sebo-fatura-mozet imm-gruplar">';
    $top = 0.0;
    foreach ($gruplar as $kod => [$gAd, $tutar]) {
        $top += (float)$tutar;
        $o .= '<li><span>' . h($kod . ' · ' . $gAd) . '</span><b' . ($canli ? ' data-oz="grup_' . h((string)$kod) . '"' : '') . '>' . h($para($tutar)) . '</b></li>';
    }
    return $o . '<li class="sebo-fatura-mtoplam"><span>Toplam</span><b' . ($canli ? ' data-oz="maliyet"' : '') . '>' . h($para($top)) . '</b></li></ul>';
}

/** Sayfadaki özet kartı (#im-maliyet): grup toplamları + eksik fiyat uyarısı + Maliyetleri aç. $uyari hazır HTML. */
function im_maliyet_ozet_karti(array $gruplar, int $kalemSayisi, callable $para, bool $canli, string $uyari = ''): string
{
    return '<div class="card" id="im-maliyet"><div class="imm-ozet-ust"><h3>Maliyet <span class="muted">(TL)</span></h3>'
        . ($kalemSayisi > 0 ? '<button type="button" class="btn" data-im-maliyet-ac aria-haspopup="dialog">Maliyetleri aç <span class="muted">· ' . $kalemSayisi . ' kalem</span></button>' : '') . '</div>'
        . $uyari
        . ($kalemSayisi > 0 ? im_maliyet_grup_listesi($gruplar, $para, $canli) : '<p class="muted">Bu faturada maliyet satırı yok.</p>') . '</div>';
}

/** Kesilmiş faturanın penceresindeki satırlar (yalnız okunur). @param list<array<string,mixed>> $kalemler */
function im_maliyet_satirlar_salt(array $kalemler, callable $ondalik, callable $para): string
{
    $o = '';
    foreach ($kalemler as $k) {
        $fark = im_maliyet_fark_metin($k);
        $o .= '<tr class="imm-salt"' . (im_maliyet_farkli($k) ? ' data-fark="1"' : '') . '>' . im_maliyet_bas_hucre($k)
            . '<td class="sayi imm-h-miktar">' . h($ondalik($k['miktar'])) . '</td>'
            . '<td class="sayi imm-h-fiyat">' . ($k['fiyat'] === null ? '—' : h($ondalik($k['fiyat']))) . '</td>'
            . '<td class="sayi imm-h-hes">' . ($k['hesaplanan'] === null ? '<span class="muted">yok</span>' : h($ondalik($k['hesaplanan']))) . '</td>'
            . '<td class="sayi imm-h-fark"><span class="imm-fark' . ($fark === 'aynı' ? ' imm-ayni' : '') . '">' . h($fark) . '</span></td>'
            . '<td class="sayi imm-h-tutar">' . h($para($k['tutar'])) . '</td></tr>';
    }
    return $o;
}

/** Her satırın ilk iki hücresi: grup harfi ve kalem (altında ambalaj / palet / ürün / miktar yeri). */
function im_maliyet_bas_hucre(array $k): string
{
    return '<td class="imm-h-grup"><b title="' . h(SFH_GRUPLAR[$k['grubu']] ?? '') . '">' . h($k['grubu']) . '</b></td>'
        . '<td class="imm-h-kalem"><b>' . h($k['kalem'] !== '' ? $k['kalem'] : '—') . '</b>' . ($k['alt'] !== '' ? '<small>' . h($k['alt']) . '</small>' : '') . '</td>';
}

/**
 * Taslağın penceresindeki satırlar (fiyat, tutar, ortak maliyette miktar yazılır).
 * $x: gv(alan,id,db) · kayitliNot(alan,id,db) · tutarEsas(kalem) · dis · giris · ondalik · son ("grup|stok" → fiyat, tarih) · gun
 */
function im_maliyet_satirlar_yaz(array $kalemler, array $x): string
{
    $gv = $x['gv'];
    $not = $x['kayitliNot'];
    $o = '';
    foreach ($kalemler as $k) {
        $id = $k['id'];
        $g = $k['grubu'];
        $bos = $k['fiyat'] === null;
        $miktarDb = ($x['giris'])($k['miktar']);
        $fiyatDb = $bos ? '' : ($x['giris'])($k['fiyat']);
        $tutarDb = $k['tutar'] === null ? '' : number_format($k['tutar'], 2, ',', '');
        $son = $x['dis'] === '' ? ($x['son'][$g . '|' . $k['stok_ref']] ?? null) : null;
        $fark = im_maliyet_fark_metin($k);
        $kutu = static fn(string $alan, string $sinif, string $etiket, string $db, string $ek = ''): string => '<input class="im-giris im-giris-' . $sinif . '" type="text" inputmode="decimal" autocomplete="off" name="' . $alan . '[' . $id . ']" data-sfh="' . $alan . '" aria-label="'
            . h($k['kalem'] . ' ' . $etiket) . '"' . $ek . ' value="' . h($gv($alan, $id, $db)) . '"' . $x['dis'] . '>';
        $o .= '<tr id="im-maliyet-' . $id . '"' . ($bos ? ' class="im-eksik-satir" data-eksik-fiyat="1"' : '') . (im_maliyet_farkli($k) ? ' data-fark="1"' : '')
            . ' data-maliyet="' . $id . '" data-grup="' . h($g) . '" data-urun="' . $k['urun_ref'] . '" data-tanim="' . $k['tanim_ref'] . '" data-hes="' . h($k['hesaplanan'] === null ? '' : (string)$k['hesaplanan']) . '" data-fiyat="' . h($fiyatDb) . '">'
            . im_maliyet_bas_hucre($k)
            . '<td class="sayi imm-h-miktar">' . ($g === 'D' ? $kutu('mmiktar', 'miktar', 'miktar', $miktarDb) . $not('mmiktar', $id, $miktarDb)
                : '<span data-sfh="mmiktar_metin" data-deger="' . h((string)(float)$k['miktar']) . '">' . h(($x['ondalik'])($k['miktar'])) . '</span>') . '</td>'
            . '<td class="sayi imm-h-fiyat">' . $kutu('mfiyat', 'fiyat', 'fiyatı', $fiyatDb, ' placeholder="fiyat gir"')
            . ($son !== null ? '<button type="button" class="imm-son" data-sfh-son="' . h(($x['giris'])($son['fiyat'])) . '" title="Son faturadaki fiyatı, ' . h(($x['gun'])($son['tarih'])) . '">son ' . h(($x['ondalik'])($son['fiyat'])) . '</button>' : '')
            . $not('mfiyat', $id, $fiyatDb) . '</td>'
            . '<td class="sayi imm-h-hes">' . ($k['hesaplanan'] === null ? '<span class="muted">yok</span>' : h(($x['ondalik'])($k['hesaplanan']))) . '</td>'
            . '<td class="sayi imm-h-fark"><span class="imm-fark' . ($fark === 'aynı' ? ' imm-ayni' : '') . '" data-sfh="mfark">' . h($fark) . '</span></td>'
            . '<td class="sayi imm-h-tutar">' . $kutu('mtutar', 'tutar', 'tutarı', $tutarDb)
            . '<input type="hidden" name="mtutar_elle[' . $id . ']" data-sfh="mtutar_elle" value="' . h($gv('mtutar_elle', $id, ($x['tutarEsas'])($k))) . '">' . $not('mtutar', $id, $tutarDb) . '</td></tr>';
    }
    return $o;
}

/**
 * Pencere. $p: belge (başlıktaki "Fatura 638") · satirlar (HTML) · gruplar + para · canli (taslak) · eksik (sayı) · sonVar (son fiyatı bilinen boş kalem)
 *   · not (HTML'siz ek açıklama) · excel (adres ya da '') · kaydet (bool) · kirli (bool)
 */
function im_maliyet_pencere(array $p): string
{
    $canli = (bool)$p['canli'];
    $eksik = (int)($p['eksik'] ?? 0);
    $sonVar = (int)($p['sonVar'] ?? 0);
    $kaydet = '<button type="submit" class="btn btn-primary" data-imm-kaydet>Kaydet <kbd>F10</kbd></button>';
    return '<dialog class="imm-dialog" id="immDialog" aria-labelledby="immBaslik" tabindex="-1">'
        . '<div class="imm-ust"><h2 id="immBaslik">Maliyetler</h2>' . ($p['belge'] !== '' ? '<span class="imm-belge">Fatura ' . h($p['belge']) . '</span>' : '')
        . ($canli ? '<span class="sebo-rozet sebo-gecikmeli" data-sfh-eksik-say' . ($eksik > 0 ? '' : ' hidden') . '>' . $eksik . ' fiyat eksik</span>'
            . '<span class="sebo-rozet sebo-gecikmeli im-kirli-rozet" data-sfh-durum' . (!empty($p['kirli']) ? '' : ' hidden') . '>Kaydedilmedi</span>' : '')
        . '<div class="imm-dugmeler"><button type="button" class="btn btn-sm" data-imm-fark aria-pressed="false" title="Yalnız fiyatı hesaplanandan farklı olan ya da girilmemiş kalemler">Fiyatları karşılaştır</button>'
        . ($p['excel'] !== '' ? '<a class="btn btn-sm" href="' . h($p['excel']) . '" download data-imm-excel>Excel</a>' : '')
        . (!empty($p['kaydet']) ? str_replace('btn btn-primary', 'btn btn-sm btn-primary imm-genis-kaydet', $kaydet) : '')
        . '<button type="button" class="btn btn-sm" data-imm-kapat>Kapat</button></div></div>'
        . ($canli ? '<div class="imm-eksik" data-sfh-eksik-serit data-son="' . $sonVar . '"' . ($eksik > 0 ? '' : ' hidden') . '><span><span data-sfh-eksik-say>' . $eksik . ' fiyat eksik</span><span class="imm-once-yazi">, önce onlar</span></span>'
            . '<button type="button" class="btn btn-sm" data-sfh-son-hepsi' . ($sonVar > 0 ? '' : ' hidden') . '><span>Boş fiyatlara son fiyatı yaz (<span data-sfh-son-say>' . $sonVar . '</span>)</span></button></div>' : '')
        . '<div class="imm-govde"><div class="table-wrap imm-kap"><table class="data-table sebo-tablo tablo-kart imm-tablo"><thead><tr>'
        . '<th>Grup</th><th>Kalem</th><th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi">Hesaplanan</th><th class="sayi">Fark</th><th class="sayi">Tutar</th></tr></thead><tbody>'
        . $p['satirlar'] . '</tbody></table><p class="imm-ayni-not" data-imm-ayni hidden>Bütün fiyatlar hesaplananla aynı.</p></div>'
        . '<aside class="imm-yan"><section><h3>Grup toplamları <span class="muted">(TL)</span></h3>' . im_maliyet_grup_listesi($p['gruplar'], $p['para'], $canli) . '</section>'
        . '<section class="imm-bilgi"><h3>Hesaplanan fiyat nedir?</h3><p>Son alışlardan çıkan bir tahmindir. Faturayı kaydedince fiyat saklanır. Sonradan eski bir alış değişirse hesaplanan değişir, senin kaydettiğin değişmez.</p>'
        . ($canli && !empty($p['kaydet']) ? '<p>Fiyat ya da tutardan birini yaz. Hesaplananı olmayan kalemin kutusu boş gelir.</p>' : '')
        . (($p['not'] ?? '') !== '' ? '<p>' . h($p['not']) . '</p>' : '') . '</section></aside></div>'
        . '<div class="imm-alt"><div><span>Toplam maliyet</span><b' . ($canli ? ' data-oz="maliyet"' : '') . '>' . h(($p['para'])(array_sum(array_map(static fn(array $g): float => (float)$g[1], $p['gruplar'])))) . '</b></div>'
        . (!empty($p['kaydet']) ? $kaydet : '<button type="button" class="btn" data-imm-kapat>Kapat</button>') . '</div></dialog>';
}

/** Maliyet dökümünü Excel olarak indirir ve biter (kayıtlı değerler). @param list<array<string,mixed>> $kalemler */
function im_maliyet_xlsx(array $kalemler, string $belge, string $cari, string $tarih, string $dosyaEk, array $filtre): never
{
    require_once __DIR__ . '/xlsx_export.php';
    $sat = [];
    $grup = [];
    foreach ($kalemler as $k) {
        $sat[] = [$k['grubu'] . ' · ' . (SFH_GRUPLAR[$k['grubu']] ?? ''), $k['kalem'], $k['urun'], $k['tanim'] !== '' ? $k['tanim'] : $k['yer'], $k['miktar'], $k['fiyat'], $k['hesaplanan'], $k['fark'], $k['tutar'], SFH_KAYNAKLAR[$k['kaynak']] ?? ''];
        $grup[$k['grubu']] = ($grup[$k['grubu']] ?? 0.0) + (float)($k['tutar'] ?? 0);
    }
    $bilgi = [['Cari', $cari], ['Tarih', $tarih, 'tarih']];
    foreach ($grup as $g => $t) $bilgi[] = [$g . ' · ' . (SFH_GRUPLAR[$g] ?? ''), $t, 'tutar'];
    $bilgi[] = ['Toplam maliyet (TL)', array_sum($grup), 'tutar'];
    export_audit('ihracat_maliyet', 'ihracat_maliyet_dokumu', 'xlsx', count($sat), $filtre);
    xlsx_indir('maliyet_' . $dosyaEk . '.xlsx', [[
        'ad' => 'Maliyetler', 'baslik' => 'Asya Fresh — Maliyet Dökümü' . ($belge !== '' ? ' · Fatura ' . $belge : ''), 'aciklama' => 'Tutarlar TL', 'bilgi' => $bilgi,
        'sutunlar' => [['baslik' => 'Grup'], ['baslik' => 'Kalem'], ['baslik' => 'Ürün'], ['baslik' => 'Ambalaj / Palet / Miktar yeri'], ['baslik' => 'Miktar', 'tip' => 'ondalik'], ['baslik' => 'Fiyat', 'tip' => 'ondalik'],
            ['baslik' => 'Hesaplanan', 'tip' => 'ondalik'], ['baslik' => 'Fark', 'tip' => 'ondalik'], ['baslik' => 'Tutar', 'tip' => 'tutar', 'topla' => true], ['baslik' => 'Fiyat kaynağı']],
        'satirlar' => $sat, 'toplam' => true,
    ]]);
}
