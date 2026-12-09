<?php
// =============================================================================
// config/beyan_kalem_ui.php — KALEMLİ BEYAN form/kayıt yardımcıları (v644, UI katmanı)
// =============================================================================
// Çekirdek (okuma/yazma/doğrulama) config/beyan_kalem.php'dedir; burası YALNIZ form katmanıdır:
//   • POST `items[N][alan]` ek kalem bloklarını okur (beyan_kalem_ek_oku),
//   • kalem#1 (ana alanlar) + ek bloklarla tam kalem listesini kurar ve beyan satırı yazılmadan ÖNCE doğrular,
//   • "＋ Ürün ekle" arayüzünü (ek bloklar + şablon + toplam şeridi) çizer.
// Kalem tablosuna BURADAN yazılmaz — tek yazma yolu beyan_kalem_kaydet(). Tablo yoksa (beyan_kalem_hazir() false)
// arayüz hiç çizilmez ve sayfalar BİREBİR eskisi gibi çalışır.
// Include-only: doğrudan erişim 404.
// =============================================================================
declare(strict_types=1);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

/** Form bloğundaki kalem alanları (hks_urun_ad sunucuda katalogdan çözülür, formdan alınmaz). */
function beyan_kalem_ui_alanlari(): array {
    return ['product_name', 'product_variety', 'hks_urun_id', 'pallet_count', 'crate_count', 'crate_type', 'gross_kg', 'net_kg'];
}

/**
 * POST `items` → ek kalem listesi (kalem#2..). Anahtar sırası sayısal; tamamen boş bloklar atılır; metinler
 * 200 karaktere kırpılır (asıl sınırlar beyan_kalem_dogrula'dadır). En çok BEYAN_KALEM_MAX blok okunur
 * (fazlası doğrulamada "en fazla 20 ürün" hatası verir).
 * @param mixed $items
 */
function beyan_kalem_ek_oku($items): array {
    if (!is_array($items)) return [];
    uksort($items, static fn($a, $b) => (int)$a <=> (int)$b);
    $out = [];
    foreach ($items as $ham) {
        if (!is_array($ham)) continue;
        $k = [];
        $dolu = false;
        foreach (beyan_kalem_ui_alanlari() as $a) {
            $v = $ham[$a] ?? '';
            $v = is_scalar($v) ? trim((string)$v) : '';
            if (mb_strlen($v, 'UTF-8') > 200) $v = mb_substr($v, 0, 200, 'UTF-8');
            $k[$a] = $v;
            if ($v !== '') $dolu = true;
        }
        if ($dolu) $out[] = $k;
        if (count($out) >= BEYAN_KALEM_MAX) break;
    }
    return $out;
}

/** Ana alanlardan kalem#1 (ham, doğrulanmamış). */
function beyan_kalem_birinci(array $f, string $hksUrunId = ''): array {
    $k = [];
    foreach (['product_name', 'product_variety', 'pallet_count', 'crate_count', 'crate_type', 'gross_kg', 'net_kg'] as $a) {
        $v = $f[$a] ?? '';
        $k[$a] = is_scalar($v) ? (string)$v : '';
    }
    $k['hks_urun_id'] = $hksUrunId;
    return $k;
}

/** HKS ürün kataloğu (yalnız ürünler); katalog yoksa []. */
function beyan_kalem_katalog_urunler(): array {
    if (!function_exists('bb_katalog')) return [];
    try { return (array)(bb_katalog()['urunler'] ?? []); } catch (Throwable $e) { return []; }
}

/**
 * Kalem#1 (ana alanlar) + ek bloklarla tam kalem listesini kurar ve DOĞRULAR (beyan satırı yazılmadan ÖNCE çağrılır).
 *  • $mevcutHatalar: sayfanın zaten topladığı hatalar — "1. ürün: <aynı mesaj>" kopyaları atılır.
 *  • $eskiKalemler + !$hksYazabilir: HKS yazma yetkisi olmayan kullanıcı HKS ürün seçimini DEĞİŞTİREMEZ; kayıtlı
 *    kalem sırasındaki hks_urun_id korunur.
 *  • Ek blok yoksa ve beyan kalemli değilse çağrılmaz (eski tek ürün yolu). Kalemli beyan tek ürüne indirilirken
 *    ($ek boş) liste [kalem#1] olur.
 * Dönüş: ['items' => doğrulanmış kalem değerleri (≥1) | null, 'errors' => [...]]
 */
function beyan_kalem_post_hazirla(array $f, string $hksUrunId1, array $ek, array $mevcutHatalar = [],
                                  array $eskiKalemler = [], bool $hksYazabilir = true, ?array $katalog = null): array {
    $katalog = $katalog ?? beyan_kalem_katalog_urunler();
    $liste = array_merge([beyan_kalem_birinci($f, $hksUrunId1)], $ek);
    if (!$hksYazabilir) {
        foreach ($liste as $i => $_) $liste[$i]['hks_urun_id'] = (string)($eskiKalemler[$i]['hks_urun_id'] ?? '');
    } elseif ($katalog) {
        // Kalem#1'in HKS id'si zaten beyan_hks_form_oku ile doğrulandı; "katalogda yok" (eski kayıt) ise boş bırak —
        // aksi halde eski bir seçim kalemli kayda geçerken gereksiz hata verirdi.
        $idler = array_flip(array_map(static fn($u) => (string)($u['id'] ?? ''), $katalog));
        if ($liste[0]['hks_urun_id'] !== '' && !isset($idler[$liste[0]['hks_urun_id']])) $liste[0]['hks_urun_id'] = '';
    }
    $d = beyan_kalem_listesi_dogrula($liste, $katalog);
    $hatalar = [];
    foreach ($d['errors'] as $e) {
        if (preg_match('/^1\. ürün: (.*)$/su', $e, $m) && in_array($m[1], $mevcutHatalar, true)) continue;   // aynı hata zaten gösteriliyor
        $hatalar[] = $e;
    }
    if (!$d['items'] && !$hatalar) $hatalar[] = 'Kalemli beyanda en az bir ürün için ürün adı veya KG girilmelidir.';
    return ['items' => $d['items'] ?: null, 'errors' => $hatalar];
}

/** Kalem (beyan_kalemleri çıktısı) → form kutularının metin değerleri. */
function beyan_kalem_form_degerleri(array $kalem): array {
    return [
        'product_name'    => (string)($kalem['product_name'] ?? ''),
        'product_variety' => (string)($kalem['product_variety'] ?? ''),
        'hks_urun_id'     => (string)($kalem['hks_urun_id'] ?? ''),
        'pallet_count'    => ($kalem['pallet_count'] ?? null) !== null ? (string)(int)$kalem['pallet_count'] : '',
        'crate_count'     => ($kalem['crate_count'] ?? null) !== null ? (string)(int)$kalem['crate_count'] : '',
        'crate_type'      => (string)($kalem['crate_type'] ?? ''),
        'gross_kg'        => function_exists('beyan_edit_kg') ? beyan_edit_kg($kalem['gross_kg'] ?? null) : '',
        'net_kg'          => function_exists('beyan_edit_kg') ? beyan_edit_kg($kalem['net_kg'] ?? null) : '',
    ];
}

/** Düzenleme formu: kalemli beyanda 1. blok = kalem#1 (ana satırın TOPLAM değerleri 1. blokta GÖSTERİLMEZ). */
function beyan_kalem_f_uygula(array $f, array $kalem1): array {
    $v = beyan_kalem_form_degerleri($kalem1);
    foreach (['product_name', 'product_variety', 'pallet_count', 'crate_count', 'crate_type', 'gross_kg', 'net_kg', 'hks_urun_id'] as $a) $f[$a] = $v[$a];
    return $f;
}

/** Audit için kalem özeti (kişisel veri yok): ürün/çeşit/palet/net. */
function beyan_kalem_audit_ozet(array $items): array {
    $o = [];
    foreach ($items as $k) {
        $o[] = [
            'urun'  => (string)($k['product_name'] ?? ''),
            'cesit' => (string)($k['product_variety'] ?? ''),
            'palet' => $k['pallet_count'] ?? null,
            'net'   => $k['net_kg'] ?? null,
        ];
    }
    return $o;
}

/**
 * Elle (listeden) seçilen HKS ürünlerini ÖĞRENİR — ana alandaki v349 kuralının ek kalemler için karşılığı:
 * yalnız ad otomatik eşleşmiyorsa ve kullanıcı açık alandan seçtiyse. Kalem#1 mevcut yoldan öğrenilir (atlanır).
 */
function beyan_kalem_hks_ogren(array $items, array $katalog): void {
    if (!$katalog || !function_exists('hks_eslesme_yaz')) return;
    foreach (array_slice(array_values($items), 1) as $k) {
        $ad = (string)($k['product_name'] ?? '');
        $id = (string)($k['hks_urun_id'] ?? '');
        if ($ad === '' || $id === '') continue;
        if (beyan_hks_urun_otomatik($ad, $katalog)['id'] !== '') continue;
        try { hks_eslesme_yaz('urun', $ad, $id, (string)($k['hks_urun_ad'] ?? '')); } catch (Throwable $e) { /* öğrenme yardımcıdır */ }
    }
}

// ── ÇİZİM ───────────────────────────────────────────────────────────────────
/** Ek kalem bloğu için HKS ürün kutusunun durumu: ana alanın v348-v350 kuralının AYNASI (JS: assets/beyan_kalem.js). */
function beyan_kalem_hks_durum(array $k, array $urunler): array {
    $ad = trim((string)($k['product_name'] ?? ''));
    $id = trim((string)($k['hks_urun_id'] ?? ''));
    if ($ad === '' || !$urunler) return ['kilit' => true, 'id' => ''];
    $t = beyan_hks_urun_otomatik($ad, $urunler);
    if ($t['id'] !== '') return ['kilit' => true, 'id' => (string)$t['id']];
    return ['kilit' => false, 'id' => $id];
}

/** Tek ek kalem bloğu (sunucu çizimi ve JS şablonu AYNI kaynaktan: şablonda $n = '__N__'). */
function beyan_kalem_blok_html(string $n, array $k, array $urunler, bool $hksGoster, bool $hksYaz, array $oneri = []): string {
    $v = static fn(string $a): string => (string)($k[$a] ?? '');
    $id = static fn(string $a): string => 'bk2_' . $n . '_' . $a;
    $nm = static fn(string $a): string => 'items[' . $n . '][' . $a . ']';
    $liste = static fn(string $a): string => !empty($oneri[$a]) ? ' list="bk2Lst_' . $a . '"' : '';
    $girdi = static function (string $a, string $etiket, string $ikon, string $mod = '') use ($v, $id, $nm, $liste): string {
        $tip = $mod !== '' ? ' inputmode="' . h($mod) . '"' : ' data-uppercase="tr"' . $liste($a);
        return '<div class="form-group" data-ic="' . h($ikon) . '"><label class="form-label" for="' . h($id($a)) . '">' . h($etiket) . '</label>'
             . '<input type="text" id="' . h($id($a)) . '" name="' . h($nm($a)) . '" class="form-control" value="' . h($v($a)) . '"'
             . $tip . ' data-bk2-alan="' . h($a) . '" autocomplete="off"></div>';
    };
    $h = '<div class="bk2-blok" data-bk2-blok>'
       . '<div class="bk2-blok-bas"><span class="bk2-baslik" data-bk2-baslik>Ürün</span>'
       . '<button type="button" class="btn btn-ghost btn-sm bk2-kaldir" data-bk2-kaldir>Kaldır</button></div>'
       . '<div class="beyan-form-grid beyan-workspace-fields">'
       . $girdi('product_name', 'Ürün Adı', 'elma');
    if ($hksGoster) {
        $d = beyan_kalem_hks_durum($k, $urunler);
        $ad = '';
        foreach ($urunler as $u) if ((string)($u['id'] ?? '') === $d['id']) { $ad = (string)($u['ad'] ?? ''); break; }
        $kilit = $d['kilit'] || !$hksYaz;
        $h .= '<div class="form-group" data-ic="paket"><label class="form-label" for="' . h($id('hks_urun_id')) . '">HKS Ürün Adı</label>'
            . '<select id="' . h($id('hks_urun_id')) . '" name="' . h($nm('hks_urun_id')) . '" class="form-control" data-bk2-alan="hks_urun_id"'
            . ($kilit ? ' data-hks-kilit="1" disabled' : ' data-hks-serbest="1"') . '>'
            . '<option value="">— seçilmedi —</option>'
            . ($d['id'] !== '' && $ad !== '' ? '<option value="' . h($d['id']) . '" selected>' . h($ad) . '</option>' : '')
            . '</select></div>';
    }
    $h .= $girdi('product_variety', 'Ürün Çeşidi', 'etiket')
        . '</div><div class="beyan-form-grid beyan-workspace-quantities">'
        . $girdi('pallet_count', 'Palet Adedi', 'katman', 'numeric')
        . $girdi('crate_count', 'Kasa Adedi', 'kutu', 'numeric')
        . $girdi('crate_type', 'Kasa Cinsi', 'kasa')
        . $girdi('gross_kg', 'Brüt KG', 'agirlik', 'decimal')
        . $girdi('net_kg', 'Net KG', 'terazi', 'decimal')
        . '</div></div>';
    return $h;
}

/**
 * "＋ Ürün ekle" bölümü: gizli işaret (bk_alan), ek bloklar, toplam şeridi, ekle düğmesi, JS şablonu.
 * Yalnız beyan_kalem_hazir() iken çağrılır (sayfa bunu denetler). $ek = ek kalem listesi (form metin değerleri).
 * $oneri = ['product_name' => [...], 'product_variety' => [...], 'crate_type' => [...]] (datalist önerileri).
 */
function beyan_kalem_form_bolumu(array $ek, array $oneri = [], bool $hksGoster = false, bool $hksYaz = false): void {
    $urunler = $hksGoster ? beyan_kalem_katalog_urunler() : [];
    $hksGoster = $hksGoster && $urunler !== [];
    $oneriTemiz = [];
    foreach (['product_name', 'product_variety', 'crate_type'] as $a) {
        $l = [];
        foreach ((array)($oneri[$a] ?? []) as $x) {
            $x = trim((string)$x);
            if ($x === '' || str_contains($x, ' + ')) continue;   // kalemli beyanın ayrık-ad özeti öneri DEĞİLDİR
            $l[] = $x;
            if (count($l) >= 400) break;
        }
        $oneriTemiz[$a] = $l;
    }
    echo '<div class="bk2" data-bk2 data-bk2-max="' . (int)BEYAN_KALEM_MAX . '" data-bk2-sonraki="' . (count($ek) + 1) . '">';
    echo '<input type="hidden" name="bk_alan" value="1">';
    foreach ($oneriTemiz as $a => $l) {
        if (!$l) continue;
        echo '<datalist id="bk2Lst_' . h($a) . '">';
        foreach ($l as $x) echo '<option value="' . h($x) . '"></option>';
        echo '</datalist>';
    }
    echo '<div class="bk2-liste" data-bk2-liste>';
    foreach (array_values($ek) as $i => $k) echo beyan_kalem_blok_html((string)($i + 1), $k, $urunler, $hksGoster, $hksYaz, $oneriTemiz);
    echo '</div>';
    echo '<div class="bk2-toplam" data-bk2-toplam role="status" aria-live="polite"' . ($ek ? '' : ' hidden') . '>'
       . '<span class="bk2-toplam-baslik">Toplam</span>'
       . '<span class="bk2-t"><small>Palet</small><b data-bk2-t="pallet_count">0</b></span>'
       . '<span class="bk2-t"><small>Kasa</small><b data-bk2-t="crate_count">0</b></span>'
       . '<span class="bk2-t"><small>Brüt KG</small><b data-bk2-t="gross_kg">0</b></span>'
       . '<span class="bk2-t"><small>Net KG</small><b data-bk2-t="net_kg">0</b></span>'
       . '</div>';
    echo '<div class="bk2-eylem"><button type="button" class="btn btn-secondary bk2-ekle" data-bk2-ekle>＋ Ürün ekle</button></div>';
    echo '<template data-bk2-sablon>' . beyan_kalem_blok_html('__N__', [], $urunler, $hksGoster, $hksYaz, $oneriTemiz) . '</template>';
    echo '</div>';
}
