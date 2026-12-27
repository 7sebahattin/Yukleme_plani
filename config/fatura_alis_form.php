<?php
// =========================================================
// config/fatura_alis_form.php — v752: Alış ve Satış Faturaları'nda düzenlenebilir fatura penceresi (yalnız çizim; yazma fatura_kaydet.php → config/fatura_alis_kayit.php).
// Yerleşim salt okunur pencereyle AYNIdır: fal_form_html / fal_toplam_html kutularına düz metin yerine giriş alanı verilir. Sevk irsaliyesi de aynı penceredir (fik('sevk'); künye, tevkifat, ödeme çizilmez, lot / kilo / kap satırdadır). Adres: ?duzenle=yeni · ?duzenle=yeni&kaynak=ID (sipariş → irsaliye) · ?duzenle=1&id=N · ?duzenle=1&sebo=REF (satışta &ref=REF; &eski=1: uygulanmayan düzeltme).
// Satırlar tarayıcıda (assets/fatura-alis-duzenle.js) tek JSON alanında toplanır. Şoför TC'nin girişi yoktur, hiç okunmaz.
// =========================================================
declare(strict_types=1);

function faf_duzenlenir(PDO $pdo): bool { return fatura_can('edit') && fak_hazir($pdo); }

/** Yeni fatura adresi: her zaman bu pencere (v756; kurulum eksikse pencere bunu söyler). İhracat gibi özel türler ayrıntılı formdadır. */
function faf_yeni_url(PDO $pdo, string $tur): string
{
    if (fik('tur_ozel') !== null && $tur === fik('tur_ozel')) return fik('sayfa') . '?yeni=1' . ($tur !== '' ? '&tur=' . $tur : '');
    if (fik('sevk') && !fak_hazir($pdo)) return fik('sayfa') . '?yeni=1';   // kayıt tablosu kurulana kadar irsaliye ayrıntılı formda açılır
    return fik('sayfa') . '?duzenle=yeni' . (fik('tur_iade') !== null && $tur === fik('tur_iade') ? '&iade=1' : '');
}

/** Siparişteki "İrsaliye oluştur" bağı (?yeni=1&tur=irsaliye&kaynak=ID): kayıt tablosu kuruluysa aynı işi pencere yapar. */
function faf_kaynak_al(PDO $pdo): void
{
    if (($_GET['yeni'] ?? '') !== '1' || !fatura_kaynak_idler($_GET['kaynak'] ?? '') || !fatura_can('create') || !fak_hazir($pdo)) return;
    unset($_GET['yeni'], $_GET['tur']);
    $_GET['duzenle'] = 'yeni';
}

/** $k: ['id'=>N] ya da ['sebo'=>REF]; adreste ayna faturasının parametresi fik('ref')'tir. */
function faf_url(array $k, array $q = []): string
{
    if (isset($k['sebo'])) $k = [fik('ref') => $k['sebo']] + array_diff_key($k, ['sebo' => 1]);
    return fik('sayfa') . '?' . http_build_query($k + ['duzenle' => '1'] + $q);
}

/** v756: kaydetme tablosu yoksa nedenini ve kimin ne yapacağını söyler (kuruluysa boş). */
function faf_kurulum_notu(PDO $pdo): string
{
    if (fak_hazir($pdo)) return '';
    return '<div class="ft-belge-uyari" role="note" data-dz-kurulum><b>Kaydetme henüz açık değil:</b> veritabanı kurulumu eksik. ' . (is_admin() ? '<a href="migrate.php">Kurulum sayfasındaki</a> köprü kartını bir kez çalıştırın.' : 'Yöneticinin kurulum sayfasındaki köprü kartını bir kez çalıştırması gerekiyor.') . '</div>';
}

/** Okuma penceresinde Düzelt neden yok? (yetkisi olmayana ve iptal faturada boş) */
function faf_neden_notu(PDO $pdo, bool $iptal, ?array $b = null): string
{
    if ($iptal || !fatura_can('edit')) return '';
    if (($n = faf_kurulum_notu($pdo)) !== '') return $n;
    $e = $b !== null ? fak_belge_engel($pdo, $b) : null;
    return $e !== null ? '<div class="ft-belge-uyari" role="note" data-dz-engel>' . h($e) . '</div>' : '';
}

/** Okuma penceresinin satır ekleme düğmesi: düzenlemeye geçip en alttaki ürün kutusuna gider. */
function faf_ekle_dugmesi(array $k, array $q = []): string { return '<a class="btn" href="' . h(faf_url($k, $q)) . '" data-dz-ekle title="' . fik_metin('Faturaya') . ' ürün satırı ekler (F2)">F2 - Ekle</a>'; }

/** Okuma penceresinin düğmeleri: F2 - Ekle · Düzelt · Sil (yetkiye ve kuruluma göre). $k: ['id'=>N] ya da ['sebo'=>REF] */
function faf_dugmeler(PDO $pdo, array $k, bool $iptal, string $damga, string $no, array $q = []): string
{
    $o = '';
    if (!$iptal && faf_duzenlenir($pdo)) $o .= faf_ekle_dugmesi($k, $q) . '<a class="btn btn-primary" href="' . h(faf_url($k, $q)) . '" data-dz-ac>Düzelt</a>';
    return $o . faf_sil_dugmesi($pdo, $k, $iptal, $damga, $no);
}

function faf_sil_dugmesi(PDO $pdo, array $k, bool $iptal, string $damga, string $no): string
{
    if (!fatura_can('delete') || !fak_hazir($pdo)) return '';
    return '<button type="button" class="btn ft-tehlike" data-dz-sil data-' . array_key_first($k) . '="' . (int)reset($k) . '" data-damga="' . h($damga) . '" data-no="' . h($no) . '" data-adim="' . ($iptal ? 'kaldir' : 'iptal') . '">Sil</button>';
}

/** Veritabanı sayısı → kutuya yazılacak metin ("1500.500" → "1500,5"); binlik ayraç yok. $bos: sıfır boş yazılsın mı. */
function faf_say(mixed $v, int $hane, bool $bos = true): string
{
    if ($v === null || $v === '' || ((float)$v == 0.0 && $bos)) return $bos ? '' : '0';
    $s = number_format((float)$v, $hane, ',', '');
    return $hane > 0 ? rtrim(rtrim($s, '0'), ',') : $s;
}

/** Listelerdeki kutu: <input>. $ek: güvenli öznitelik metni. */
function faf_kutu(string $ad, mixed $deger, string $etiket, string $ek = '', string $tip = 'text'): array
{
    return ['html' => '<input type="' . $tip . '" name="' . $ad . '" value="' . h((string)($deger ?? '')) . '" aria-label="' . h($etiket) . '" autocomplete="off"' . ($ek !== '' ? ' ' . $ek : '') . '>'];
}

/** @param array<string|int,string> $secenek değer → ad; seçili değer listede yoksa numarasıyla eklenir */
function faf_secim(string $ad, mixed $deger, array $secenek, string $etiket, string $ek = ''): array
{
    $d = (string)($deger ?? '');
    if ($d !== '' && !array_key_exists($d, $secenek)) $secenek[$d] = $d;
    $o = '';
    foreach ($secenek as $k => $v) $o .= '<option value="' . h((string)$k) . '"' . ((string)$k === $d ? ' selected' : '') . '>' . h((string)$v) . '</option>';
    return ['html' => '<select name="' . $ad . '" aria-label="' . h($etiket) . '"' . ($ek !== '' ? ' ' . $ek : '') . '>' . $o . '</select>'];
}

function faf_tik(string $ad, bool $v, string $etiket): array
{
    return ['html' => '<input type="checkbox" class="ft-dz-tik" name="' . $ad . '" value="1" aria-label="' . h($etiket) . '"' . ($v ? ' checked' : '') . '>'];
}

/**
 * Seçim listeleri (?parca=dz_listeler; sayfada bir kez istenir). Bizim faturada kendi kartlarımız, köprüden gelen faturada köprü kartları.
 */
function faf_listeler_html(PDO $pdo): string
{
    $o = '';
    $liste = static function (string $id, array $l) use (&$o): void {
        $o .= '<datalist id="' . $id . '">';
        foreach ($l as [$metin, $ek]) $o .= '<option value="' . h($metin) . '"' . $ek . '></option>';
        $o .= '</datalist>';
    };
    $k = [];
    foreach (stok_kart_secenekleri($pdo) as $x) $k[] = [fak_kart_metin($x['kod'], $x['ad']), ' data-birim="' . h((string)$x['birim']) . '" data-kdv="' . h((string)($x['kdv_orani'] ?? $x['kdv'] ?? '')) . '"'];
    $liste('ftDzStok', $k);
    $k = [];
    foreach (fatura_cari_secenekleri($pdo) as $x) $k[] = [fak_kart_metin($x['kod'], $x['unvan']), ''];
    $liste('ftDzCari', $k);
    if (fsa_kullanilir($pdo)) {
        $st = $pdo->query("SELECT tur, kod, ad FROM sebo_kartlar WHERE tur IN ('stok', 'cari', 'depo', 'ambalaj', 'sube') AND pasif = 0 ORDER BY tur, ad");
        $g = ['stok' => [], 'cari' => [], 'depo' => [], 'ambalaj' => [], 'sube' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) if (($m = fak_kart_metin($x['kod'], $x['ad'])) !== '') $g[$x['tur']][] = [$m, ''];
        foreach (['stok' => 'ftDzKStok', 'cari' => 'ftDzKCari', 'depo' => 'ftDzKDepo', 'ambalaj' => 'ftDzKKap', 'sube' => 'ftDzKSube'] as $t => $id) $liste($id, $g[$t]);
    }
    foreach (['ftDzBirim' => ['KG', 'ADET', 'KASA', 'KOLI', 'PALET'], 'ftDzProfil' => ['TEMELFATURA', 'TICARIFATURA', 'KAGITFATURA'], 'ftDzTip' => ['SATIS', 'IADE', 'TEVKIFAT', 'ISTISNA']] as $id => $l) $liste($id, array_map(static fn(string $x): array => [$x, ''], $l));
    return '<div id="ftDzListeler" hidden>' . $o . '</div>';
}

/** Satırın tevkifat sütunları (kod numarası · oran · tutar). Bizim belgede tevkifat satırda değil belgede seçilir (fatura_core tanımları). */
const FAF_TEVKIFAT_KOL = ['tev_kod' => 'Tev. Kodu', 'tev_oran' => 'Tevkifat %', 'tev' => 'Tevkifat'];

/** Düzenleme penceresinin satır sütunları, karşı programdaki sırada: satışta Rüsum % KDV %'nin yanında, Üretici de vardır; ek sütunlar sağda. $bizde: tevkifat sütunları çizilmez. @return array<string,string> */
function faf_kolonlar(bool $bizde = false): array
{
    if (fik('sevk')) return ['urun' => 'Ürün', 'miktar' => 'Miktar', 'birim' => 'Birimi', 'lot' => 'Lot', 'brut_kg' => 'Brüt Kg', 'net_kg' => 'Net Kg', 'kap_adedi' => 'Kap Adedi', 'fiyat' => 'Fiyat', 'isk1' => 'İsk %', 'kdv_oran' => 'KDV %', 'net' => 'Net Tutar',
        'parca' => 'Parça', 'isk2' => 'İsk 2 %', 'isk3' => 'İsk 3 %', 'kdv' => 'KDV Tutarı', 'tutar' => 'Tutar (KDV hariç)', 'aciklama' => 'Açıklama'];
    $son = ['kar_orani' => 'K.O %'] + ($bizde ? [] : FAF_TEVKIFAT_KOL) + (fik('uretici') ? [] : ['uretici' => 'Üretici']) + ['kap' => 'Kap', 'marka' => 'Marka', 'parti_no' => 'Parti No', 'aciklama' => 'Açıklama'];
    $ad = ['urun' => 'Ürün', 'miktar' => 'Miktar', 'birim' => 'Birimi', 'fiyat' => 'Fiyat', 'parca' => 'Parça', 'isk1' => 'İsk %', 'kdv_oran' => 'KDV %', 'brut' => 'Brüt Tutar', 'net' => 'Net Tutar', 'a_kunye' => 'A.Künye', 's_kunye' => 'S.Künye',
        'isk2' => 'İsk 2 %', 'isk3' => 'İsk 3 %', 'rusum_oran' => 'Rüsum %', 'kdv' => 'KDV Tutarı', 'tutar' => 'Tutar (KDV hariç)'];
    if (!fik('uretici')) return $ad + $son;
    $o = [];
    foreach (['urun', 'miktar', 'birim', 'fiyat', 'parca', 'isk1', 'kdv_oran', 'rusum_oran', 'brut', 'a_kunye', 's_kunye', 'uretici', 'net', 'isk2', 'isk3', 'kdv', 'tutar'] as $k) $o[$k] = $ad[$k] ?? 'Üretici';
    return $o + $son;
}

/** Düzenleme penceresinin satırı. $uretici / $kap: üretici ve kap kartının metni, $ureticiAcik: ikisi de yazılabilir mi (kartlar okunuyorsa). $r: ayna kolon adlarıyla satır (boş dizi = yeni satır); $n: eski satırın sırası (yeni satırda boş). */
function faf_satir_html(array $r, string $n, string $urun, int $kart, string $stokListe, string $uretici = '', bool $ureticiAcik = false, string $kap = '', bool $bizde = false): string
{
    $kr = static fn(string $k): int => (int)fal_kurus($r[$k] ?? 0);
    $isk = $kr('indirim_tutari1') + $kr('indirim_tutari2') + $kr('indirim_tutari3');
    $matrah = $kr('burut_tutar') - $isk + $kr('rusum_tutari');
    $var = $r !== [];
    $h = static function (string $k, string $et, string $deger, string $sinif = 'ft-sayi', string $ek = ''): string {
        return '<td class="ft-al-h-' . $k . ($sinif !== '' ? ' ' . $sinif : '') . '" data-label="' . $et . '"><input type="text" data-dz="' . $k . '" value="' . h($deger) . '" aria-label="' . $et . '" autocomplete="off"' . ($sinif !== '' ? ' inputmode="decimal"' : '') . $ek . '></td>';
    };
    $c = static fn(string $k, string $et, string $v): string => '<td class="ft-al-h-' . $k . ' ft-sayi" data-label="' . $et . '" data-dz-hesap="' . $k . '">' . h($v) . '</td>';
    $hucre = [
        'urun' => $h('urun', 'Ürün', $urun, '', ' list="' . $stokListe . '" maxlength="200"'), 'miktar' => $h('miktar', 'Miktar', faf_say($r['miktar'] ?? null, 3)), 'birim' => $h('birim', 'Birimi', $var ? tr_buyuk((string)($r['birim_kodu'] ?? '')) : '', '', ' list="ftDzBirim" maxlength="10"'),
        'fiyat' => $h('fiyat', 'Fiyat', faf_say($r['fiyat'] ?? null, 4)), 'parca' => $h('parca', 'Parça', faf_say($r['adet'] ?? null, 3)), 'isk1' => $h('isk1', 'İsk %', faf_say($r['indirim_orani1'] ?? null, 2)), 'kdv_oran' => $h('kdv_oran', 'KDV %', $var ? faf_say($r['kdv_orani'] ?? null, 2, false) : ''),
        'brut' => $c('brut', 'Brüt Tutar', $var ? fal_para($kr('burut_tutar')) : ''), 'net' => $c('net', 'Net Tutar', $var ? fal_para($kr('net_tutar')) : ''),
        'a_kunye' => $h('a_kunye', 'A.Künye', (string)($r['a_kunye'] ?? ''), '', ' maxlength="40"'), 's_kunye' => $h('s_kunye', 'S.Künye', (string)($r['s_kunye'] ?? ''), '', ' maxlength="40"'),
        'uretici' => $h('uretici', 'Üretici', $uretici, '', ' list="ftDzKCari" maxlength="250"' . ($ureticiAcik ? '' : ' readonly')),
        'kap' => $h('kap', 'Kap', $kap, '', ' list="ftDzKKap" maxlength="200"' . ($ureticiAcik ? '' : ' readonly')), 'marka' => $h('marka', 'Marka', (string)($r['marka'] ?? ''), '', ' maxlength="30"'), 'parti_no' => $h('parti_no', 'Parti No', (string)($r['parti_no'] ?? ''), '', ' maxlength="15"'),
        'kar_orani' => $h('kar_orani', 'K.O %', faf_say($r['kar_orani'] ?? null, 2)), 'tev_kod' => $h('tev_kod', 'Tev. Kodu', (int)($r['kdv_tev_ref'] ?? 0) > 0 ? (string)(int)$r['kdv_tev_ref'] : '', 'ft-sayi', ' maxlength="9"'),
        'tev_oran' => $h('tev_oran', 'Tevkifat %', faf_say($r['kdv_tev_orani'] ?? null, 2)), 'tev' => $c('tev', 'Tevkifat', $var && $kr('kdv_tev_tutari') !== 0 ? fal_para($kr('kdv_tev_tutari')) : ''),
        'isk2' => $h('isk2', 'İsk 2 %', faf_say($r['indirim_orani2'] ?? null, 2)), 'isk3' => $h('isk3', 'İsk 3 %', faf_say($r['indirim_orani3'] ?? null, 2)), 'rusum_oran' => $h('rusum_oran', 'Rüsum %', faf_say($r['rusum_orani'] ?? null, 2)),
        'kdv' => $c('kdv', 'KDV Tutarı', $var ? fal_para($kr('kdv_tutari')) : ''), 'tutar' => $c('tutar', 'Tutar (KDV hariç)', $var ? fal_para($matrah) : ''), 'aciklama' => $h('aciklama', 'Açıklama', (string)($r['aciklama'] ?? ''), '', ' maxlength="100"')];
    $kay = $r['kaynak'] ?? [];
    if (fik('sevk')) {
        $hucre['lot'] = $h('lot', 'Lot', (string)($kay['lot'] ?? ''), '', ' maxlength="60"');
        foreach (['brut_kg' => 'Brüt Kg', 'net_kg' => 'Net Kg', 'kap_adedi' => 'Kap Adedi'] as $a => $et) $hucre[$a] = $h($a, $et, fak_tam_metin($kay[$a] ?? null), 'ft-sayi', ' maxlength="11"');
    }
    return '<tr data-al-kalem data-dz-satir data-eski="' . $n . '" data-kart="' . ($kart > 0 ? $kart : '') . '"' . ($n === '' && (int)($kay['kaynak_satir_id'] ?? 0) > 0 ? ' data-kaynak="' . (int)$kay['kaynak_satir_id'] . '"' : '') . ' aria-selected="false" data-tutar="' . implode(',', [$kr('burut_tutar'), $kr('indirim_tutari1'), $kr('indirim_tutari2'), $kr('indirim_tutari3'), $kr('rusum_tutari'), $matrah, $kr('kdv_tutari'), $kr('net_tutar'), $kr('kdv_tev_tutari')]) . '"'
        . ' data-kar-orani="' . h(isset($r['kar_orani']) ? sebo_alis_oran($r['kar_orani']) : '') . '" data-tev-kod="" data-a-kunye="' . h((string)($r['a_kunye'] ?? '')) . '" data-s-kunye="' . h((string)($r['s_kunye'] ?? '')) . '" data-isk1="' . h(faf_say($r['indirim_orani1'] ?? 0, 2)) . '" data-rusum-oran="' . h(faf_say($r['rusum_orani'] ?? 0, 2)) . '" data-kdv-oran="' . h(faf_say($r['kdv_orani'] ?? 0, 2)) . '" data-kdv="' . h($var ? fal_para($kr('kdv_tutari')) : '') . '">'
        . implode('', array_map(static fn(string $k): string => $hucre[$k], array_keys(faf_kolonlar($bizde))))
        . '<td class="ft-dz-satirsil"><button type="button" data-dz-satirsil aria-label="Satırı sil" title="Satırı sil">&#10005;</button></td></tr>';
}

/**
 * Siparişten irsaliye (?duzenle=yeni&kaynak=1,2): başlık ilk görünen siparişten, satırlar kalan miktarlardan dolu gelir.
 * @return array{b:array<string,mixed>,s:list<array<string,mixed>>,belge:?array<string,mixed>,not:string}
 */
function faf_kaynak_hal(PDO $pdo, array $idler): array
{
    $o = ['b' => [], 's' => [], 'belge' => null, 'not' => ''];
    if (!$idler) return $o;
    foreach ($idler as $id) if (($k = fatura_oku($pdo, $id)) !== null && fatura_gorunur($k) && in_array((string)$k['tur'], fatura_gecisler()[fik('tur')] ?? [], true)) { $o['belge'] = $k; break; }
    $l = $o['belge'] !== null ? fatura_kaynak_satirlari($pdo, $idler, fik('tur')) : [];
    if (!$l) { $o['belge'] = null; $o['not'] = 'Seçilen siparişte açılacak satır kalmamış.'; return $o; }
    $k = $o['belge'];
    $o['b'] = ['doviz_kuru' => (string)($k['kur'] ?? ''), 'plaka' => (string)($k['plaka'] ?? ''), 'sofor' => (string)($k['sofor_adi'] ?? ''), 'teslim_yeri' => (string)($k['teslim_yeri'] ?? ''), 'sevk_adresi' => (string)($k['sevk_adresi'] ?? '')];
    foreach ($l as $x) {
        $f = $x['birim_fiyat'] !== '' ? fak_sayi((string)$x['birim_fiyat'], 4, 9) : null; $i = (int)fak_sayi((string)$x['iskonto'], 2, 3); $v = (int)round((float)$x['kdv_orani'] * 100);
        $t = fak_satir_hesapla((int)$x['kalan_milli'], (int)$f, [$i, 0, 0], 0, $v);
        $o['s'][] = ['kart_id' => (int)$x['kart_id'], 'urun_metin' => fak_kart_metin($x['kart_id'] !== null ? $x['kart_kod'] : '', $x['urun_adi']), 'birim_kodu' => $x['birim'], 'miktar' => fak_db((int)$x['kalan_milli'], 3), 'fiyat' => $f === null ? null : fak_db($f, 4),
            'kdv_orani' => $x['kdv_orani'] === '' ? null : fak_db($v, 2), 'indirim_orani1' => fak_db($i, 2), 'indirim_tutari1' => fak_db($t['isk'][0], 2), 'burut_tutar' => fak_db($t['brut'], 2), 'kdv_tutari' => fak_db($t['kdv'], 2), 'net_tutar' => fak_db($t['net'], 2),
            'aciklama' => $x['satir_aciklama'], 'kaynak' => ['kaynak_satir_id' => $x['kaynak_satir_id'], 'lot' => $x['lot']]];
    }
    $o['not'] = 'Satırlar ' . implode(', ', array_unique(array_column($l, 'kaynak_belge_no'))) . ' siparişinin kalan miktarlarıyla geldi; istediğinizi değiştirin ya da silin.';
    return $o;
}

/**
 * Düzenleme penceresi; açılamıyorsa null (çağıran okuma penceresini çizer). $k: [] yeni · ['id'=>N] · ['sebo'=>REF].
 */
function faf_html(PDO $pdo, array $k, array $q = []): ?string
{
    $ref = (int)($k['sebo'] ?? 0); $id = (int)($k['id'] ?? 0); $kurulum = faf_kurulum_notu($pdo);
    if ($kurulum !== '' && $ref + $id > 0) return null;
    $bizde = $ref === 0; $b = null; $sevk = fik('sevk'); $ks = null; $ksNot = '';
    if ($ref > 0) {
        if (!fatura_can('edit') || !fsa_kullanilir($pdo) || fak_ayna_bagli($pdo, $ref)) return null;
        $H = fak_ayna_oku($pdo, $ref, ($_GET['eski'] ?? '') === '1');
        if ($H === null || (int)$H['b']['iptal'] === 1) return null;
    } elseif ($id > 0) {
        $b = fatura_can('edit') ? fatura_oku($pdo, $id) : null;
        if ($b === null || !in_array((string)$b['tur'], [fik('tur'), fik('tur_iade')], true) || !fatura_gorunur($b) || fak_belge_engel($pdo, $b) !== null) return null;
        $H = fak_belge_hal($pdo, $b);
    } else {
        if (!fatura_can('create')) return null;
        $H = ['b' => ['tarih' => date('Y-m-d'), 'iade' => ($_GET['iade'] ?? '') === '1' && fik('tur_iade') !== null ? 1 : 0, 'fatura_tipi' => 1], 's' => [], 'damga' => ''];
        if ($sevk) { $kh = faf_kaynak_hal($pdo, fatura_kaynak_idler($_GET['kaynak'] ?? '')); $H['b'] += $kh['b']; $H['s'] = $kh['s']; $ks = $kh['belge']; $ksNot = $kh['not']; }
    }
    $x = $H['b'];
    $kart = $bizde ? ($H['s'] && fsa_kullanilir($pdo) ? sebo_palet_kart_cozum($pdo, $H['s'], sebo_alis_kart_alanlari()) : []) : sebo_palet_kart_cozum($pdo, array_merge([$x], $H['s']), sebo_alis_kart_alanlari());
    $ad = static function (string $t, mixed $r) use ($kart): string {
        if ((int)($r ?? 0) <= 0) return '';
        $c = $kart[$t][(string)(int)$r] ?? null;
        return $c === null || fak_kart_metin($c['kod'], $c['ad']) === '' ? '#' . (int)$r : fak_kart_metin($c['kod'], $c['ad']);
    };
    $al = static fn(string $a): string => trim((string)($x[$a] ?? ''));
    $gun = static fn(string $a): string => substr($al($a), 0, 10);
    $no = static fn(string $a): string => (int)($x[$a] ?? 0) !== 0 ? (string)(int)$x[$a] : '';
    if ($bizde) {
        $bk = $b ?? $ks;   // yeni belgede cari ve depo, açıldığı siparişten gelir
        $cariM = $bk !== null ? fak_kart_metin($bk['cari_kod'], $bk['cari_unvan']) : ''; $cid = $bk !== null ? (int)$bk['cari_id'] : 0;
        $ck = ['vergi_d' => (string)($bk['cari_vergi_dairesi'] ?? ''), 'vergi_no' => (string)($bk['cari_vergi_no'] ?? ''), 'adres1' => (string)($bk['cari_adres'] ?? ''), 'adres2' => '', 'ilce' => '', 'il' => (string)($bk['cari_il'] ?? '')];
        $dl = [];
        foreach (depot_options() as $d) if (depot_visible_to_user((string)$d)) $dl[(string)$d] = (string)$d;
        $dv = $bk !== null ? (string)$bk['depo'] : (string)(active_depot() ?? (count($dl) === 1 ? reset($dl) : ''));
        $depo = faf_secim('depo', $dv, ['' => 'Seçin'] + $dl, 'Depo', 'required');
    } else {
        $cariM = $ad('cari', $x['cari_ref'] ?? 0); $cid = (int)($x['cari_ref'] ?? 0);
        $e = fal_cari_ek($pdo, $cid);
        $ck = ['vergi_d' => $e['vergi_dairesi'] ?? '', 'vergi_no' => $e['vtck'] ?? '', 'adres1' => $e['adres1'] ?? '', 'adres2' => $e['adres2'] ?? '', 'ilce' => $e['ilce'] ?? '', 'il' => $e['sehir'] ?? ''];
        $depo = ['html' => faf_kutu('depo', $ad('depo', $x['depo_ref'] ?? 0), 'Depo', 'list="ftDzKDepo"')['html'] . '<input type="hidden" name="depo_id" value="' . (int)($x['depo_ref'] ?? 0) . '">'];
    }
    foreach ($ck as $a => $v) $ck[$a] = ['html' => '<span data-dz-cari>' . h((string)$v) . '</span>'];
    $aMax = $bizde ? FAK_METIN_BIZDE['aciklama'] : FAK_METINLER['aciklama'];
    $form = $ck + ['kod' => ['html' => '<span data-dz-cari>' . h(explode(' — ', $cariM)[0]) . '</span>'], 'cari_ref' => !$bizde && $cid > 0 ? (string)$cid : '', 'sube' => faf_kutu('cari_sube', $no('cari_sube_ref'), 'Şubesi', 'inputmode="numeric" maxlength="9" placeholder="Şube numarası"'),
        'unvan' => ['html' => faf_kutu('cari_ara', $cariM, 'Cari', 'list="' . ($bizde ? 'ftDzCari' : 'ftDzKCari') . '" maxlength="250" required placeholder="Kod ya da ünvan yazın"')['html'] . '<input type="hidden" name="cari_id" value="' . $cid . '">'],
        'aciklama' => faf_kutu('aciklama', $al('aciklama'), 'Açıklama', 'maxlength="' . $aMax . '"'), 'belge_tipi' => faf_secim('fatura_tipi', $x['fatura_tipi'] ?? '', ['' => ''] + SEBO_ALIS_FATURA_TIPLERI, 'Belge Tipi'),
        'profil' => faf_kutu('e_profil', $al('e_profil'), 'Profil', 'list="ftDzProfil" maxlength="30"'), 'tip_kodu' => faf_kutu('e_belgetipi', $al('e_belgetipi'), 'Tip Kodu', 'list="ftDzTip" maxlength="30"'),
        'tarih' => faf_kutu('tarih', $gun('tarih'), 'Tarih', 'required', 'date'), 'vade' => faf_kutu('vade', $gun('vade'), 'Vade', '', 'date'), 'seri' => faf_kutu('seri', $al('seri'), 'Seri', 'maxlength="10"'),
        'belge_no' => faf_kutu('belge_no', $al('belge_no'), 'Belge No', $bizde ? 'maxlength="60"' : 'inputmode="numeric" maxlength="15" required'), 'irsaliye' => faf_kutu('irsaliye_no', $al('irsaliye_no'), 'İrsaliye No', 'maxlength="50"'),
        'irsaliye_t' => faf_kutu('irsaliye_tarihi', $gun('irsaliye_tarihi'), 'İrsaliye Tarihi', '', 'date'), 'depo' => $depo, 'plaka' => faf_kutu('plaka', $al('plaka'), 'Plaka', 'maxlength="' . ($bizde ? 60 : 20) . '" data-dz-es="plaka"'),
        'ihracat' => faf_tik('ihracat', (int)($x['hks_ihracat'] ?? 0) !== 0, 'İhracat'), 'iade' => faf_tik('iade', (int)($x['iade'] ?? 0) === 1, 'İade'), 'iade_no' => faf_kutu('iade_belge_no', $al('iade_belge_no'), 'İade Belge No', 'maxlength="16"'),
        'iade_t' => faf_kutu('iade_belge_tarihi', $gun('iade_belge_tarihi'), 'İade Tarihi', '', 'date'), 'teslim' => faf_kutu('teslim_kodu', $al('teslim_kodu'), 'Teslim Kodu', 'maxlength="20"'), 'gonderim' => faf_kutu('gonderim_sekli', $no('gonderim_sekli'), 'Gönderim Şekli', 'inputmode="numeric" maxlength="9" placeholder="Yok"'),
        'kur' => faf_kutu('doviz_kuru', faf_say($x['doviz_kuru'] ?? null, 4), 'Döviz Kuru', 'inputmode="decimal" placeholder="0,0000"'), 'bildirim' => faf_secim('hks_bildirim_turu', $no('hks_bildirim_turu'), ['' => '', '195' => 'ALIŞ', '197' => 'SATIŞ'], 'Bildirim'),
        'isyeri' => faf_kutu('hks_isyeri_id', $no('hks_isyeri_id'), 'İşyeri ID', 'inputmode="numeric" maxlength="15"'), 'sifat' => faf_kutu('hks_sifat', $no('hks_sifat'), 'Sıfat', 'inputmode="numeric" maxlength="15"'), 'e_durum' => ''];
    if ($sevk) $form += ['sevk_adresi' => faf_kutu('sevk_adresi', $al('sevk_adresi'), 'Sevk Adresi', 'maxlength="500"'), 'sofor' => faf_kutu('sofor', $al('sofor'), 'Şoför', 'maxlength="60" data-dz-es="sofor"'),
        'brut_kg' => faf_kutu('brut_kg', $al('brut_kg'), 'Brüt Kg', 'inputmode="numeric" maxlength="11"'), 'net_kg' => faf_kutu('net_kg', $al('net_kg'), 'Net Kg', 'inputmode="numeric" maxlength="11"'), 'kap_adedi' => faf_kutu('kap_adedi', $al('kap_adedi'), 'Kap Adedi', 'inputmode="numeric" maxlength="7"')];
    $nakAd = fak_nak_ad($pdo, $x['nakliyatci'] ?? null) ?? $al('nakliyatci');
    $nak = ['navlun' => faf_kutu('navlun', faf_say($x['navlun'] ?? null, 2), 'Navlun', 'inputmode="decimal"'), 'sigorta' => faf_kutu('sigorta', faf_say($x['sigorta'] ?? null, 2), 'Sigorta', 'inputmode="decimal"'),
        'cikis' => faf_kutu('cikis_yeri', $al('cikis_yeri'), 'Çıkış Yeri', 'maxlength="120"'), 'teslim_yeri' => faf_kutu('teslim_yeri', $al('teslim_yeri'), 'Teslim Yeri', 'maxlength="' . ($bizde ? 150 : 120) . '"'),
        'plaka' => ['html' => '<input type="text" value="' . h($al('plaka')) . '" aria-label="Plaka" autocomplete="off" maxlength="' . ($bizde ? 60 : 20) . '" data-dz-es="plaka">'], 'nakliyeci' => faf_kutu('nakliyatci', $nakAd, 'Nakliye Firması', 'maxlength="80"'),
        'sofor' => $sevk ? ['html' => '<input type="text" value="' . h($al('sofor')) . '" aria-label="Şoför" autocomplete="off" maxlength="60" data-dz-es="sofor">'] : faf_kutu('sofor', $al('sofor'), 'Şoför', 'maxlength="60"'), 'tel' => faf_kutu('sofor_tel', $al('sofor_tel'), 'Telefon', 'maxlength="40"'), 'sofor_not' => faf_kutu('sofor_not', $al('sofor_not'), 'Not', 'maxlength="160"'),
        'notlar' => ['html' => '<textarea name="notlar" rows="4" maxlength="4000" aria-label="Notlar">' . h($al('notlar')) . '</textarea>']];
    // Satırlar
    $ur = fsa_kullanilir($pdo);   // üretici ve kap karşı programın kartlarından seçilir
    $sl = $bizde ? 'ftDzStok' : 'ftDzKStok'; $tr = ''; $t = ['brut' => 0, 'isk' => 0, 'rusum' => 0, 'matrah' => 0, 'kdv' => 0, 'net' => 0]; $i3 = [0, 0, 0]; $gr = []; $mik = []; $parca = 0.0; $tev = 0;
    foreach ($H['s'] as $i => $r) {
        $tr .= faf_satir_html($r, $ks === null ? (string)$i : '', $bizde ? (string)$r['urun_metin'] : $ad('stok', $r['stok_ref'] ?? 0), $bizde ? (int)$r['kart_id'] : (int)($r['stok_ref'] ?? 0), $sl, $ur ? $ad('cari', $r['mustahsil_ref'] ?? 0) : '', $ur, $ur ? $ad('ambalaj', $r['kap_ref'] ?? 0) : '', $bizde);
        $kr = static fn(string $a): int => (int)fal_kurus($r[$a] ?? 0);
        $is = 0; foreach ([1, 2, 3] as $n) { $i3[$n - 1] += $kr("indirim_tutari$n"); $is += $kr("indirim_tutari$n"); }
        $m = $kr('burut_tutar') - $is + $kr('rusum_tutari'); $o = sebo_alis_oran($r['kdv_orani'] ?? 0);
        $gr[$o] = [($gr[$o][0] ?? 0) + $m, ($gr[$o][1] ?? 0) + $kr('kdv_tutari')]; $tev += $kr('kdv_tev_tutari');
        foreach (['brut' => $kr('burut_tutar'), 'isk' => $is, 'rusum' => $kr('rusum_tutari'), 'matrah' => $m, 'kdv' => $kr('kdv_tutari'), 'net' => $kr('net_tutar')] as $a => $v) $t[$a] += $v;
        $bi = tr_buyuk((string)($r['birim_kodu'] ?? '')); $mik[$bi] = ($mik[$bi] ?? 0.0) + (float)($r['miktar'] ?? 0); $parca += (float)($r['adet'] ?? 0);
    }
    ksort($gr);
    $th = '';
    foreach (faf_kolonlar($bizde) as $a => $et)
        $th .= '<th scope="col" class="ft-al-h-' . $a . (in_array($a, ['urun', 'birim', 'a_kunye', 's_kunye', 'uretici', 'kap', 'marka', 'parti_no', 'lot', 'aciklama'], true) ? '' : ' ft-sayi') . '">' . $et . '</th>';
    $bosTr = faf_satir_html([], '', '', 0, $sl, '', $ur, '', $bizde);
    $tablo = '<div class="table-wrap ft-al-satirlar ft-dz-satirlar" tabindex="-1" role="region" aria-label="' . fik_metin('Fatura satırları') . '"><table class="data-table tablo-kart ft-al-dtablo ft-dz-tablo"><caption class="ft-sr">' . fik_metin('Fatura satırları') . '; Enter sonraki kutuya, yukarı ve aşağı ok aynı sütunda gezdirir</caption><thead><tr>' . $th . '<th scope="col"><span class="ft-sr">Sil</span></th></tr></thead><tbody data-dz-govde>'
        . $tr . $bosTr . '</tbody></table></div><template data-dz-bos><table><tbody>' . $bosTr . '</tbody></table></template>';
    // Ödemeler kaydedilmiş faturadan okunur (düzeltme ekranı ödeme yazmaz); Kalan, yazdıkça yeni toplamdan hesaplanır.
    $od = $sevk ? null : ($ref > 0 || $id > 0 ? (fal_satirlar($pdo, [['kaynak' => $ref > 0 ? 'ayna' : 'yerel', 'id' => $ref > 0 ? $ref : $id]])[0]['d'] ?? null) : fao_alanlar(null, 0, false));
    $od = $od['toplam_odeme'] ?? null;
    // Bizim belgede tevkifat belgenin seçimidir (çekirdeğin tanımları); köprüden gelende satırdadır.
    $tp = $bizde ? fatura_tanimlar_paket($pdo) : []; $kop = $b !== null ? fatura_kopya_eslestir(fatura_kopya($b), $tp) : [];
    $tevSec = $bizde && array_filter(array_filter([fik('tur'), fik('tur_iade')]), static fn(string $t): bool => !empty(fatura_tur_bilgi($t)['tevkifat_izin']));
    if ($b !== null) $tev = cari_kurus($b['tevkifat_tutar'] ?? 0);
    $ode = $b !== null ? cari_kurus($b['cari_tutar'] ?? 0) : fak_odenecek($t['net'], $t['matrah'] + $t['kdv'], $tev);
    // "Seçili satır" kutuları ve künye sekmesi: seçili satırın kutularıyla iki yönlü bağlıdır (data-dz-sec; kendileri gönderilmez).
    $sec = static fn(string $k, string $et, string $ek = ' inputmode="decimal"'): array => ['html' => '<input type="text" data-dz-sec="' . $k . '" value="" aria-label="Seçili satır: ' . $et . '" autocomplete="off"' . $ek . '>'];
    $ilk = ['a_kunye' => $sec('a_kunye', 'Alış Künye', ' maxlength="40"'), 's_kunye' => $sec('s_kunye', 'Satış Künye', ' maxlength="40"'), 'kar_orani' => $sec('kar_orani', 'K.O %'), 'isk1' => $sec('isk1', 'İsk %'), 'rusum_oran' => $sec('rusum_oran', 'Rsm %'), 'kdv_oran' => $sec('kdv_oran', 'KDV %'),
        'tev_kod' => !$bizde ? $sec('tev_kod', 'Tevkifat Kodu') : ($tevSec ? ['html' => fatura_tanim_select('tevkifat_id', $tp['tevkifat'], (string)($kop['tevkifat_id'] ?? ''), 'Yok', ' aria-label="Tevkifat"')] : '')];
    $toplam = fal_toplam_html(['parca' => $parca != 0.0 ? fal_miktar($parca, '') : '', 'miktar' => fal_miktar_toplam($mik), 'isk1' => fal_para($i3[0]), 'isk2' => fal_para($i3[1]), 'isk3' => fal_para($i3[2]), 'tevkifat' => fal_para($tev)], $gr,
        $sevk ? [['Brüt Toplam', $t['brut'], 'ft-dz-t-brut', false], ['İskonto', $t['isk'], 'ft-dz-t-isk', false], ['Matrah', $t['matrah'], 'ft-dz-t-matrah', false], ['KDV', $t['kdv'], 'ft-dz-t-kdv', false], ['İrsaliye Toplamı', $t['net'], 'ft-al-t-fatura ft-dz-t-net', false]]
        : [['Brüt Toplam', $t['brut'], 'ft-dz-t-brut', false], ['İskonto', $t['isk'], 'ft-dz-t-isk', false], ['Rüsum', $t['rusum'], 'ft-dz-t-rusum', false], ['Matrah', $t['matrah'], 'ft-dz-t-matrah', false], ['KDV', $t['kdv'], 'ft-dz-t-kdv', false], ['Fatura Toplamı', $t['net'], 'ft-al-t-fatura ft-dz-t-net', false], ['Ödenecek Toplam', $ode, 'ft-al-t-ode ft-dz-t-ode', false],
         [fik('odeme')['toplam_odeme'], $od, 'ft-dz-t-odeme', false], ['Kalan', $od === null ? null : $ode - $od, 'ft-al-t-kalan ft-dz-t-kalan', false]], 'TRY', $nak, $ilk);
    $sagEk = [['Plasiyer', faf_kutu('plasiyer', $no('plasiyer_ref'), 'Plasiyer', 'inputmode="numeric" maxlength="9" placeholder="Plasiyer numarası"')]];
    if (!$bizde) $sagEk[] = ['Belge Şubesi', faf_kutu('sube', $ad('sube', $x['sube_ref'] ?? 0), 'Belge Şubesi', 'list="ftDzKSube" maxlength="200"')];
    elseif (!$sevk) {
        $os = array_combine($tp['odeme_sekli'], $tp['odeme_sekli']);
        $sagEk[] = ['Ödeme Şekli', faf_secim('odeme_sekli', $kop['odeme_sekli'] ?? '', ['' => ''] + $os, 'Ödeme Şekli')];
        $sagEk[] = ['KDV İstisnası', ['html' => fatura_tanim_select('istisna_id', $tp['istisna'], (string)($kop['istisna_id'] ?? ''), 'Yok', ' aria-label="KDV İstisnası"', 'kod_ad')]];
    }
    $gizli = '<input type="hidden" name="islem" value="' . fik('kaydet') . '"><input type="hidden" name="damga" value="' . h($H['damga']) . '"><input type="hidden" name="satirlar" value="">' . ($ref > 0 ? '<input type="hidden" name="sebo" value="' . $ref . '">' : '') . ($id > 0 ? '<input type="hidden" name="id" value="' . $id . '">' : '')
        . (($_GET['eski'] ?? '') === '1' ? '<input type="hidden" name="kendi" value="1">' : '') . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="eksiye_izin" value="0"><input type="hidden" name="istek_anahtari" value="' . h(bin2hex(random_bytes(12))) . '">'
        . '<input type="hidden" name="geri" value="' . h(fik('sayfa') . ($q ? '?' . http_build_query($q) : '')) . '">';
    $bizim = '';
    if ($bizde) {
        $pb = (string)(($b ?? $ks)['para_birimi'] ?? 'TRY');
        $bizim = '<div class="ft-dz-ek"><label>Para Birimi ' . faf_secim('para_birimi', $pb, array_combine(cari_para_birimleri(), cari_para_birimleri()), 'Para Birimi')['html'] . '</label>' . ($sevk ? '<input type="hidden" name="stok_etkisi" value="1">' : '<label><input type="checkbox" name="stok_etkisi" value="1"' . ($b === null || (int)$b['stok_etkisi'] === 1 ? ' checked' : '') . '> Stoğa işle</label>')
            . ($id === 0 ? '<a href="' . fik('sayfa') . '?yeni=1">' . fik('ozel_bag') . '</a>' : '') . '</div>';
    }
    $baslik = $id + $ref === 0 ? 'Yeni ' . fik('kisa') : $al('belge_no');
    $okuma = $id > 0 ? fal_url(['kaynak' => 'yerel', 'id' => $id], $q) : ($ref > 0 ? fal_url(['kaynak' => 'ayna', 'id' => $ref], $q) : '');
    $kim = $id + $ref === 0 ? '' : fal_durum_metni($pdo, $bizde ? null : $x, $b);
    return '<section class="ft-detay ft-dz" id="ftDetay" data-tur="' . ((int)($x['iade'] ?? 0) === 1 ? fik('tur_iade') : fik('tur')) . '" data-durum="gecerli"' . ($ref > 0 ? ' data-sebo-ref="' . $ref . '"' : ($id > 0 ? ' data-id="' . $id . '"' : '')) . ' aria-label="' . fik_metin('Fatura düzenleme') . '"><form class="ft-detay-kart" id="ftDzForm" method="post" action="fatura_kaydet.php" autocomplete="off" novalidate>' . $gizli
        . '<header class="ft-baslik"><div class="ft-baslik-satir"><h2 class="ft-unvan">' . h($baslik) . '</h2></div></header>'
        . '<div class="ft-islemler" role="toolbar" aria-label="Belge işlemleri">' . '<button type="button" class="btn" data-dz-satirekle title="En alttaki satıra ürün ekler (F2)">F2 - Ekle</button>'
        . '<button type="submit" class="btn btn-primary" title="Ctrl+S"' . ($kurulum !== '' ? ' disabled' : '') . '>Kaydet</button>'
        . ($id + $ref > 0 ? faf_sil_dugmesi($pdo, $k, false, $H['damga'], $al('belge_no')) . '<a class="btn" href="fatura_cikti.php?' . ($id > 0 ? 'id=' . $id : h(fal_cikti_ayna($ref))) . '" target="_blank" rel="noopener" data-yazdir>Yazdır</a>' : '')
        . '<button type="button" class="btn" data-dz-vazgec' . ($okuma !== '' ? ' data-okuma="' . h($okuma) . '"' : '') . '>Vazgeç</button></div>'
        . '<div class="flash flash-error ft-dz-hata" role="alert" data-dz-hata hidden></div>' . $kurulum . ($ksNot !== '' ? '<div class="ft-belge-uyari" role="note" data-dz-kaynak-not>' . h($ksNot) . '</div>' : '') . '<div class="ft-detay-icerik">' . fal_form_html($form, $sagEk) . $bizim . $tablo . $toplam . $kim . '</div></form></section>';
}

/** Durum çubuğu (düzenleme penceresinde de kim, ne zaman görünsün). */
function fal_durum_metni(PDO $pdo, ?array $h, ?array $b): string
{
    if ($h !== null) return fal_durum_cubugu('', trim((string)($h['user_name'] ?? '')), fal_zaman($h['user_time'] ?? ''), fal_islem($h['user_act'] ?? ''), 0, (string)($h['sayfa'] ?? ''), (string)(int)$h['sebo_ref']);
    $kul = fal_kullanicilar($pdo, [$b['created_by'] ?? 0]);
    return fal_durum_cubugu((string)$b['depo'], (string)($kul[(int)($b['created_by'] ?? 0)] ?? ''), fal_zaman($b['created_at']), 'Eklendi', 0, '', '');
}
