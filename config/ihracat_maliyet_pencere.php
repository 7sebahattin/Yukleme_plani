<?php
// =========================================================
// config/ihracat_maliyet_pencere.php — İhracat ve Maliyet: "Maliyetler" penceresi (v741). SEBO'nun Maliyet Tablosu gibi tek düz liste.
//   Fatura ekranının (?ref) ve taslağın (?taslak) üstünde <dialog> olarak açılır; sayfada yalnız "Maliyet (TL)" toplamı kalır.
//   Sıra SEBO'daki gibi: kalemler (Grup · Kalem · Miktar · Fiyat · Tutar), seçili kalemin hesaplanan maliyeti, grup toplamları, toplam maliyet ve Ref.
//   Hesaplanan ve Fark sütunları yalnız "Fiyatları karşılaştır" açıkken görünür (bizim kolaylığımız).
//   Taslakta pencere #sfhForm'un İÇİNDEDİR: kutular aynı formla kaydedilir, Kapat yazılanları silmez.
//   Fiyat kuralı (SEBO): hesaplanan fiyat varsa kutuya yazılır, yoksa kutu BOŞ kalır; son faturanın fiyatı yalnız düğmeyle yazılır.
// Aynı kalem listesi (im_maliyet_kalemleri) ekranda, pencerede ve Excel'de kullanılır.
// Canlı hesap: assets/sebo_fatura_hazirla.js · aç/kapat ve karşılaştırma: assets/ihracat_maliyet.js · görünüm: .imm-* (assets/ihracat_maliyet.css)
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/ihracat_maliyet_core.php';

/** Grup toplamlarındaki adlar (SEBO'nun Maliyet Tablosu'ndaki gibi). */
const IM_MALIYET_GRUP_ADLARI = ['A' => 'Ürün Maliyetleri', 'B' => 'Ambalaj Maliyetleri', 'C' => 'Palet Maliyetleri', 'D' => 'Ortak (Diğer) Maliyetler', 'E' => 'Özel Maliyetler'];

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

/** Eksik fiyat uyarısı (Toplam kartı); JS sayı değişince aynı metni yazar. */
function im_maliyet_eksik_metin(int $n): string { return '⚠ ' . $n . ' maliyet kaleminin fiyatı girilmemiş.'; }

/**
 * Grup toplamları: SEBO'nun Maliyet Tablosu alt listesi (Grup · Açıklama · Miktar · Ort. fiyat = tutar ÷ miktar · Tutar). A-D her zaman, E varsa.
 * @param list<array<string,mixed>> $kalemler @return array<string,array{ad:string,miktar:float,ort:float,tutar:float}>
 */
function im_maliyet_gruplari(array $kalemler): array
{
    $o = [];
    foreach (IM_MALIYET_GRUP_ADLARI as $g => $ad) if ($g !== 'E' || in_array('E', array_column($kalemler, 'grubu'), true)) $o[$g] = ['ad' => $ad, 'miktar' => 0.0, 'ort' => 0.0, 'tutar' => 0.0];
    foreach ($kalemler as $k) {
        if (!isset($o[$k['grubu']])) continue;
        $o[$k['grubu']]['miktar'] += (float)$k['miktar'];
        $o[$k['grubu']]['tutar'] += (float)$k['tutar'];
    }
    foreach ($o as $g => $v) $o[$g]['ort'] = $v['miktar'] > 0 ? round($v['tutar'] / $v['miktar'], 4) : 0.0;
    return $o;
}

/** SEBO'nun 4 haneli fiyat yazımı (2,3852 · 0,0000); assets/sebo_fatura_hazirla.js dort() ile aynı. */
function im_maliyet_dort(?float $v): string { return number_format((float)$v, 4, ',', '.'); }

/** Grup toplamları tablosu; $canli = true → JS'in güncellediği data-oz kancaları. */
function im_maliyet_grup_tablosu(array $gruplar, callable $para, callable $ondalik, bool $canli): string
{
    $oz = static fn(string $k): string => $canli ? ' data-oz="' . $k . '"' : '';
    $o = '<table class="imm-gruplar"><thead><tr><th>Grup</th><th>Açıklama</th><th class="sayi">Miktar</th><th class="sayi">Ort. fiyat</th><th class="sayi">Tutar</th></tr></thead><tbody>';
    foreach ($gruplar as $g => $v) {
        $o .= '<tr><td>' . h($g) . '</td><td>' . h($v['ad']) . '</td><td class="sayi"' . $oz('grupm_' . $g) . '>' . h($ondalik($v['miktar'])) . '</td>'
            . '<td class="sayi"' . $oz('grupo_' . $g) . '>' . h(im_maliyet_dort($v['ort'])) . '</td><td class="sayi"><b' . $oz('grup_' . $g) . '>' . h($para($v['tutar'])) . '</b></td></tr>';
    }
    return $o . '</tbody></table>';
}

/** Kesilmiş faturanın penceresindeki satırlar (yalnız okunur). @param list<array<string,mixed>> $kalemler */
function im_maliyet_satirlar_salt(array $kalemler, callable $ondalik, callable $para): string
{
    $o = '';
    foreach ($kalemler as $k) {
        $fark = im_maliyet_fark_metin($k);
        $o .= '<tr class="imm-salt" tabindex="0"' . (im_maliyet_farkli($k) ? ' data-fark="1"' : '') . im_maliyet_satir_veri($k) . '>' . im_maliyet_bas_hucre($k)
            . '<td class="sayi imm-h-miktar">' . h($ondalik($k['miktar'])) . '</td>'
            . '<td class="sayi imm-h-fiyat">' . ($k['fiyat'] === null ? '—' : h(im_maliyet_dort($k['fiyat']))) . '</td>'
            . '<td class="sayi imm-h-hes">' . ($k['hesaplanan'] === null ? '<span class="muted">yok</span>' : h(im_maliyet_dort($k['hesaplanan']))) . '</td>'
            . '<td class="sayi imm-h-fark"><span class="imm-fark' . ($fark === 'aynı' ? ' imm-ayni' : '') . '">' . h($fark) . '</span></td>'
            . '<td class="sayi imm-h-tutar">' . h($para($k['tutar'])) . '</td></tr>';
    }
    return $o;
}

/** Satır seçilince "Hesaplanan maliyet"i yazmak için: hesaplanan fiyat ve miktar (assets/ihracat_maliyet.js okur). */
function im_maliyet_satir_veri(array $k): string
{
    return ' data-hes="' . h($k['hesaplanan'] === null ? '' : (string)$k['hesaplanan']) . '" data-miktar="' . h((string)(float)$k['miktar']) . '"';
}

/** Her satırın ilk iki hücresi: grup harfi ve kalem (altında ambalaj / palet / ürün / miktar yeri). */
function im_maliyet_bas_hucre(array $k): string
{
    return '<td class="imm-h-grup"><b title="' . h(SFH_GRUPLAR[$k['grubu']] ?? '') . '">' . h($k['grubu']) . '</b></td>'
        . '<td class="imm-h-kalem"><b>' . h($k['kalem'] !== '' ? $k['kalem'] : '—') . '</b>' . ($k['alt'] !== '' ? '<small>' . h($k['alt']) . '</small>' : '') . '</td>';
}

/**
 * Taslağın penceresindeki satırlar (fiyat, tutar; ürün ve ortak maliyette miktar da yazılır — SEBO'da da ambalaj ve palet miktarı kilitlidir).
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
            . ' data-maliyet="' . $id . '" data-grup="' . h($g) . '" data-urun="' . $k['urun_ref'] . '" data-tanim="' . $k['tanim_ref'] . '"' . im_maliyet_satir_veri($k) . ' data-fiyat="' . h($fiyatDb) . '">'
            . im_maliyet_bas_hucre($k)
            . '<td class="sayi imm-h-miktar">' . (in_array($g, SFH_MIKTAR_YAZILAN, true) ? $kutu('mmiktar', 'miktar', 'miktar', $miktarDb) . $not('mmiktar', $id, $miktarDb)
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
 * Pencere. $p: cari + belge (başlık) · ref (faturanın Ref'i; 0 = henüz yok) · kalemler (toplamlar için) · satirlar (HTML) · para, kg, ondalik (biçim)
 *   · canli (taslak) · eksik (sayı) · sonVar (son fiyatı bilinen boş kalem) · not (HTML'siz ek açıklama) · excel (adres ya da '') · kaydet (bool) · kirli (bool)
 */
function im_maliyet_pencere(array $p): string
{
    $canli = (bool)$p['canli'];
    $eksik = (int)($p['eksik'] ?? 0);
    $sonVar = (int)($p['sonVar'] ?? 0);
    $gruplar = im_maliyet_gruplari($p['kalemler']);
    $toplam = h(($p['para'])(array_sum(array_column($gruplar, 'tutar'))));
    $kaydet = '<button type="submit" class="btn btn-primary" data-imm-kaydet>Kaydet <kbd>F10</kbd></button>';
    return '<dialog class="imm-dialog" id="immDialog" aria-labelledby="immBaslik" tabindex="-1">'
        . '<div class="imm-ust"><h2 id="immBaslik">Maliyetler</h2><span class="imm-belge">' . h(implode(' · ', array_filter([(string)($p['cari'] ?? ''), $p['belge'] !== '' ? 'Fatura ' . $p['belge'] : '']))) . '</span>'
        . ($canli ? '<span class="sebo-rozet sebo-gecikmeli" data-sfh-eksik-say' . ($eksik > 0 ? '' : ' hidden') . '>' . $eksik . ' fiyat eksik</span>'
            . '<span class="sebo-rozet sebo-gecikmeli im-kirli-rozet" data-sfh-durum' . (!empty($p['kirli']) ? '' : ' hidden') . '>Kaydedilmedi</span>' : '')
        . '<div class="imm-dugmeler"><button type="button" class="btn btn-sm" data-imm-fark aria-pressed="false" title="Hesaplanan fiyatı yanına yazar; yalnız farklı olan ya da fiyatı girilmemiş kalemler kalır">Fiyatları karşılaştır</button>'
        . ($p['excel'] !== '' ? '<a class="btn btn-sm" href="' . h($p['excel']) . '" download data-imm-excel>Excel</a>' : '')
        . (!empty($p['kaydet']) ? str_replace('btn btn-primary', 'btn btn-sm btn-primary imm-genis-kaydet', $kaydet) : '')
        . '<button type="button" class="btn btn-sm" data-imm-kapat>Kapat</button></div></div>'
        . ($canli ? '<div class="imm-eksik" data-sfh-eksik-serit data-son="' . $sonVar . '"' . ($eksik > 0 ? '' : ' hidden') . '><span><span data-sfh-eksik-say>' . $eksik . ' fiyat eksik</span><span class="imm-once-yazi">, önce onlar</span></span>'
            . '<button type="button" class="btn btn-sm" data-sfh-son-hepsi' . ($sonVar > 0 ? '' : ' hidden') . '><span>Boş fiyatlara son fiyatı yaz (<span data-sfh-son-say>' . $sonVar . '</span>)</span></button></div>' : '')
        . '<div class="imm-govde"><div class="table-wrap imm-kap"><table class="data-table sebo-tablo tablo-kart imm-tablo"><thead><tr>'
        . '<th>Grup</th><th>Kalem</th><th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi imm-h-hes">Hesaplanan</th><th class="sayi imm-h-fark">Fark</th><th class="sayi">Tutar</th></tr></thead><tbody>'
        . $p['satirlar'] . '</tbody></table>'
        . (!$p['kalemler'] ? '<p class="imm-ayni-not">Bu faturada maliyet kalemi yok.</p>' : '<p class="imm-ayni-not" data-imm-ayni hidden>Bütün fiyatlar hesaplananla aynı.</p>') . '</div>'
        . '<div class="imm-yan"><div class="imm-sol"><div class="imm-hes" aria-live="polite"><span>Hesaplanan maliyet</span><small data-imm-hes-kalem></small><b data-imm-hes-fiyat>0,0000</b><b data-imm-hes-tutar>0,00</b></div>'
        . '<details class="imm-bilgi"><summary>Maliyet hesaplaması hakkında</summary><p>Hesaplanan fiyat, son alışlardan çıkan bir tahmindir. Faturayı kaydedince fiyat saklanır. Sonradan eski bir alış değişirse hesaplanan değişir, senin kaydettiğin değişmez.</p>'
        . ($canli && !empty($p['kaydet']) ? '<p>Fiyat ya da tutardan birini yaz. Hesaplananı olmayan ürün, ambalaj ve paletin kutusu boş gelir.</p>' : '')
        . (($p['not'] ?? '') !== '' ? '<p>' . h($p['not']) . '</p>' : '') . '</details></div>'
        . im_maliyet_grup_tablosu($gruplar, $p['para'], $p['ondalik'], $canli) . '</div></div>'
        . '<div class="imm-alt"><p class="imm-say">' . count($p['kalemler']) . ' kalem' . ((int)($p['ref'] ?? 0) > 0 ? ' · Ref ' . (int)$p['ref'] : '') . '</p>'
        . '<div class="imm-top"><span>Toplam maliyet</span><b' . ($canli ? ' data-oz="maliyet"' : '') . '>' . $toplam . '</b></div>'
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
