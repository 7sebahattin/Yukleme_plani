<?php
// =========================================================
// config/stok_giris_form.php — Stok Giriş Fişleri: SEBO ikizi kutulu fiş penceresi (okuma / ekleme / düzeltme) + yazdırma + iptal / kantar modalları.
// Yalnız çizim; yazmalar stok_kaydet.php (stok_core + stok_giris_kayit) üzerindendir.
// Tarih öncesi / eşitleme dışı SEBO ayna fişleri (?sebo=REF) KESİNLİKLE salt okunurdur (stok/cari yazılmaz, düzelt/sil kapalıdır).
// Şoför TC alanı YOKTUR, hiç okunmaz. İşlemeyen kutular (İade, İsk 2/3, Rüsum, Tevkifat, K.O %, Navlun, Sigorta, e-Profil, e-Belge Tipi, HKS vb.) görünür ama yazmaya kapalıdır.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** Ayna fişini ve satırlarını okur (yalnız okuma; varsayılan olarak depo yetkisini denetler). @return array{b:array<string,mixed>,s:list<array<string,mixed>>}|null */
function sgf_ayna_detay(PDO $pdo, int $ref, bool $depoKontrol = true): ?array
{
    if ($ref <= 0 || !sgl_ayna_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT * FROM sebo_stok_giris_fisleri WHERE sebo_ref = ? AND silindi = 0 LIMIT 1');
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    if ($depoKontrol && !sgl_ayna_depo_izinli($pdo, $b)) return null;
    $s = [];
    if (stok_giris_sebo_var($pdo, 'SELECT sebo_ref FROM sebo_stok_giris_detaylari LIMIT 0')) {
        $stS = $pdo->prepare('SELECT * FROM sebo_stok_giris_detaylari WHERE belge_ref = ? ORDER BY satir_no, sebo_ref');
        $stS->execute([$ref]);
        $s = $stS->fetchAll(PDO::FETCH_ASSOC);
    }
    return ['b' => $b, 's' => $s];
}

/** Fiş penceresinde SEBO uyarı/işlem şeridi ("SEBO'ya yazılamadı", Yeniden dene, SEBO'daki hâline dön, Tamam). Eşit fişlerde sade belge satırı bastırılmaz. */
function sgf_sebo_durum_html(PDO $pdo, array $fis): string
{
    if (!function_exists('sebo_sg_durum_html')) return '';
    $html = sebo_sg_durum_html($pdo, $fis);
    return str_starts_with($html, '<p class="sebo-kart-kod">') ? '' : $html;
}

/** Veritabanı sayısını kutu metnine çevirir ("1500.500" → "1500,5"). $bos: 0 ise boş. */
function sgf_say(mixed $v, int $hane, bool $bos = true): string
{
    if ($v === null || $v === '' || ((float)$v == 0.0 && $bos)) return $bos ? '' : '0';
    $s = number_format((float)$v, $hane, ',', '');
    return $hane > 0 ? rtrim(rtrim($s, '0'), ',') : $s;
}

/** Okuma kutusu: null = henüz SEBO'dan okunmuyor (kesik çizgili kutu, asla boş beyaz ya da 0 gibi değil). */
function sgf_kutu_oku(mixed $v, string $ekSinif = '', string $etiket = ''): string
{
    if ($v === null) {
        return '<span class="sg-k sg-k--yok' . ($ekSinif !== '' ? ' ' . $ekSinif : '') . '" title="Henüz SEBO\'dan okunmuyor" aria-label="' . h($etiket !== '' ? $etiket . ' (henüz okunmuyor)' : 'Henüz okunmuyor') . '"></span>';
    }
    return '<span class="sg-k' . ($ekSinif !== '' ? ' ' . $ekSinif : '') . '">' . h((string)$v) . '</span>';
}

/** Form giriş kutusu. $bagliDegil=true iken SEBO'ya henüz gitmeyen alan yazmaya kapatılır. */
function sgf_kutu_yaz(string $name, mixed $val, string $etiket, string $tip = 'text', string $ekAttr = '', bool $bagliDegil = false, bool $okunmadi = false, bool $tabloYok = false): string
{
    $cls = 'sg-girdi';
    $dis = '';
    $ph = '';
    $title = '';
    if ($okunmadi) $cls .= ' sg-k--yok';
    if ($bagliDegil) {
        $cls .= ' sg-k--bagli-degil';
        $dis = ' disabled';
        $ph = ($val === null || $val === '') ? ' placeholder="Henüz bağlı değil"' : '';
        $title = ' title="SEBO köprüsüne henüz bağlı değil"';
    } elseif ($tabloYok) {
        $cls .= ' sg-k--bagli-degil';
        $dis = ' disabled';
        $ph = ' placeholder="Kurulum bekliyor"';
        $title = ' title="Ek bilgi tablosu henüz kurulmamış"';
    }
    $deger = $val === null ? '' : (string)$val;
    if ($tip === 'date' && ($bagliDegil || $tabloYok)) {
        $gor = $deger !== '' ? (sgl_gun($deger) ?: $deger) : '';
        return '<input type="text" class="' . $cls . '" name="' . h($name) . '" value="' . h($gor) . '" data-iso="' . h($deger) . '" aria-label="' . h($etiket) . '"' . $ph . $title . ' disabled>';
    }
    return '<input type="' . $tip . '" class="' . $cls . '" name="' . h($name) . '" value="' . h($deger) . '" aria-label="' . h($etiket) . '" autocomplete="off"' . $ph . $title . $dis . ($ekAttr !== '' ? ' ' . $ekAttr : '') . '>';
}

/** Her zaman kapalı (henüz bağlı olmayan) SEBO kutusu: görünür, POST'a gitmez, sessiz kayıt yapmaz. */
function sgf_kutu_kapali(mixed $val, string $etiket, string $ekSinif = '', bool $okunmadi = false, string $phMetin = 'Henüz bağlı değil'): string
{
    $deger = $val === null ? '' : (string)$val;
    $cls = 'sg-girdi sg-k--bagli-degil' . ($okunmadi ? ' sg-k--yok' : '') . ($ekSinif !== '' ? ' ' . $ekSinif : '');
    $ph = $deger === '' ? ' placeholder="' . h($okunmadi ? '' : $phMetin) . '"' : '';
    $title = $okunmadi ? 'Henüz SEBO\'dan okunmuyor — yazmaya kapalı' : 'Henüz bağlı değil — yazmaya kapalı';
    return '<input type="text" class="' . $cls . '" value="' . h($deger) . '" aria-label="' . h($etiket) . '"' . $ph . ' title="' . h($title) . '" disabled>';
}

/** Seçenek kutusu (<select>). */
function sgf_secim(string $name, mixed $val, array $secenek, string $etiket, string $ekAttr = '', bool $bagliDegil = false, bool $tabloYok = false): string
{
    $d = (string)($val ?? '');
    if ($d !== '' && !array_key_exists($d, $secenek)) $secenek[$d] = $d;
    $cls = 'sg-girdi' . ($bagliDegil || $tabloYok ? ' sg-k--bagli-degil' : '');
    $dis = $bagliDegil || $tabloYok ? ' disabled' : '';
    $title = $bagliDegil ? ' title="SEBO köprüsüne henüz bağlı değil"' : ($tabloYok ? ' title="Ek bilgi tablosu henüz kurulmamış"' : '');
    $o = '';
    foreach ($secenek as $k => $v) $o .= '<option value="' . h((string)$k) . '"' . ((string)$k === $d ? ' selected' : '') . '>' . h((string)$v) . '</option>';
    return '<select class="' . $cls . '" name="' . h($name) . '" aria-label="' . h($etiket) . '"' . $title . $dis . ($ekAttr !== '' ? ' ' . $ekAttr : '') . '>' . $o . '</select>';
}

/** Cari kart bilgileri (yerel cari_id → kod, ünvan, vergi, adres). @return array<string,string> */
function sgf_yerel_cari(PDO $pdo, ?int $cariId): array
{
    $bos = ['kod' => '', 'unvan' => '', 'vergi_d' => '', 'vergi_no' => '', 'adres' => '', 'ilce' => '', 'il' => ''];
    if ($cariId === null || $cariId <= 0 || !function_exists('cari_hazir') || !cari_hazir($pdo)) return $bos;
    $c = cari_kart_oku($pdo, $cariId);
    if ($c === null) return $bos;
    return [
        'kod' => (string)($c['kod'] ?? ''), 'unvan' => (string)($c['unvan'] ?? ''),
        'vergi_d' => (string)($c['vergi_dairesi'] ?? ''), 'vergi_no' => (string)($c['vergi_no'] ?? ''),
        'adres' => (string)($c['adres'] ?? ''), 'ilce' => (string)($c['ilce'] ?? ''), 'il' => (string)($c['il'] ?? ''),
    ];
}

/** SEBO cari bilgileri. @return array<string,string> */
function sgf_sebo_cari(PDO $pdo, int $cariRef, array $seboKart): array
{
    $c = $seboKart['cari'][(string)$cariRef] ?? null;
    return [
        'kod' => (string)($c['kod'] ?? ''),
        'unvan' => $c !== null && $c['ad'] !== '' ? $c['ad'] : ($cariRef > 0 ? '#' . $cariRef : ''),
        'vergi_d' => '', 'vergi_no' => '', 'adres' => '', 'ilce' => '', 'il' => '',
    ];
}

/** Ortak 23 sütunlu SEBO satır tablosu başlığı (okuma ve düzenleme penceresinde birebir aynı). */
function sgf_satir_thead_html(bool $formMu): string
{
    return '<thead><tr>'
        . '<th>Ürün</th><th>Miktar</th><th>Birimi</th><th>Fiyat</th><th>Parça</th><th>Açıklama</th>'
        . '<th>İsk %</th><th>KDV %</th><th>Brüt Tutar</th><th>Net Tutar</th><th>KDV Tev.</th><th>Üretici</th>'
        . '<th>İsk 2 %</th><th>İsk 3 %</th><th>Rüsum %</th><th>K.O %</th><th>Tev. Kodu</th><th>Tev. %</th>'
        . '<th>A.Künye</th><th>S.Künye</th><th>Kap</th><th>Marka</th><th>Parti / Lot</th>'
        . ($formMu ? '<th class="sg-sil-th" aria-label="Sil"></th>' : '')
        . '</tr></thead>';
}

/** Pencere alt durum çubuğu (Ref / Şube / Muh. Fiş / İşlem / Kullanıcı / Zaman / Satır-Sayfa) — tüm kiplerde aynı. */
function sgf_durum_cubugu_html(array $d): string
{
    $refHtml = $d['ref'] !== '' ? '<b>' . h($d['ref']) . '</b>' : '<b>—</b>';
    $muhHtml = $d['muh_fis'] === null
        ? '<span class="sg-k sg-k--yok sg-k--mini" title="Henüz SEBO\'dan okunmuyor"></span>'
        : '<b>' . h($d['muh_fis'] !== '' ? $d['muh_fis'] : '—') . '</b>';
    $cariHar = (string)($d['cari_har'] ?? '');
    $satirSay = max(0, (int)($d['satir_say'] ?? 0));
    $sayfa = trim((string)($d['sayfa'] ?? '1'));
    if ($sayfa === '' || $sayfa === '0') $sayfa = '1';
    return '<div class="sg-durum" role="status" aria-label="Fiş kayıt bilgisi">'
        . '<span>Ref: ' . $refHtml . '</span>'
        . '<span>Şube: <b>' . h($d['sube'] !== '' ? $d['sube'] : '—') . '</b></span>'
        . '<span>Muh. Fiş: ' . $muhHtml . '</span>'
        . $cariHar
        . '<span>İşlem: <b>' . h($d['islem'] !== '' ? $d['islem'] : '—') . '</b></span>'
        . '<span class="sg-durum--kim">Kullanıcı: <b>' . h($d['kullanici'] !== '' ? $d['kullanici'] : '—') . '</b></span>'
        . '<span>' . h($d['zaman'] !== '' ? $d['zaman'] : '—') . '</span>'
        . '<span>Satır / Sayfa: <b data-sg-satir-say>(' . $satirSay . ') (' . h($sayfa) . ')</b></span>'
        . '</div>';
}

/** Pencere iç HTML'i (GET ?id= / ?duzelt= / ?yeni=1 / ?kopya= / ?sebo= ve ?parca=detay). */
function sgf_pencere_icerik_html(PDO $pdo): string
{
    $seboRef = max(0, (int)($_GET['sebo'] ?? 0));
    $duzeltId = max(0, (int)($_GET['duzelt'] ?? 0));
    $id = max(0, (int)($_GET['id'] ?? 0));
    $kopyaId = max(0, (int)($_GET['kopya'] ?? 0));
    $yeni = ($_GET['yeni'] ?? '') === '1';

    if ($seboRef > 0) {
        return sgf_ayna_pencere_html($pdo, $seboRef);
    }
    if ($duzeltId > 0) {
        $fis = stok_fis_oku($pdo, $duzeltId);
        if ($fis === null || $fis['tur'] !== 'giris' || !stok_fis_gorunur($fis)) {
            $m = $fis !== null && $fis['tur'] === 'giris' ? 'Bu fiş aktif deponuzda görünmüyor.' : 'Fiş bulunamadı.';
            return '<div class="sg-detay-bos" id="sgDetay" data-baslik="Stok Giriş Fişi">' . h($m) . '</div>';
        }
        $engel = stok_fis_duzelt_engeli($fis);
        if ($engel !== null || !stok_can('create') || !stok_can('delete')) {
            return sgf_yerel_okuma_html($pdo, $fis, $engel ?? 'Bu fişi düzeltme yetkiniz yok.');
        }
        return sgf_yerel_form_html($pdo, $fis, 'duzelt');
    }
    if ($yeni || $kopyaId > 0) {
        if (!stok_can('create')) {
            return '<div class="sg-detay-bos" id="sgDetay" data-baslik="Stok Giriş Fişi">Yeni fiş ekleme yetkiniz yok.</div>';
        }
        $kaynak = null;
        if ($kopyaId > 0) {
            $k = stok_fis_oku($pdo, $kopyaId);
            if ($k !== null && $k['tur'] === 'giris' && stok_fis_gorunur($k)) $kaynak = $k;
        }
        return sgf_yerel_form_html($pdo, $kaynak, $kaynak !== null ? 'kopya' : 'yeni');
    }
    if ($id > 0) {
        $fis = stok_fis_oku($pdo, $id);
        if ($fis === null || $fis['tur'] !== 'giris' || !stok_fis_gorunur($fis)) {
            $m = $fis !== null && $fis['tur'] === 'giris' ? 'Bu fiş aktif deponuzda görünmüyor.' : 'Fiş bulunamadı.';
            return '<div class="sg-detay-bos" id="sgDetay" data-baslik="Stok Giriş Fişi">' . h($m) . '</div>';
        }
        if (($_GET['duzenle'] ?? '') === '1' && stok_fis_duzelt_engeli($fis) === null && stok_can('create') && stok_can('delete')) {
            return sgf_yerel_form_html($pdo, $fis, 'duzelt');
        }
        return sgf_yerel_okuma_html($pdo, $fis);
    }
    return '<div class="sg-detay-bos" id="sgDetay" data-baslik="Stok Giriş Fişi">Bir fiş seçin ya da yeni fiş oluşturun.</div>';
}

// ── 1. Tarih Öncesi / Eşitleme Dışı SEBO Ayna Penceresi (SALT OKUNUR) ───────

function sgf_ayna_pencere_html(PDO $pdo, int $ref): string
{
    $ayna = sgf_ayna_detay($pdo, $ref);
    if ($ayna === null) {
        return '<div class="sg-detay-bos" id="sgDetay" data-baslik="Stok Giriş Fişi">Bu SEBO fişi bulunamadı.</div>';
    }
    $b = $ayna['b'];
    $satirlar = $ayna['s'];
    $iptal = (int)($b['iptal'] ?? 0) === 1;
    $refler = [(int)($b['cari_ref'] ?? 0), (int)($b['sube_ref'] ?? 0), (int)($b['depo_ref'] ?? 0)];
    foreach ($satirlar as $s) {
        $refler[] = (int)($s['stok_ref'] ?? 0);
        $refler[] = (int)($s['mustahsil_ref'] ?? 0);
        $refler[] = (int)($s['kap_ref'] ?? 0);
    }
    $kart = sgl_sebo_kartlar($pdo, ['cari', 'sube', 'depo', 'stok', 'ambalaj'], $refler);
    $ck = sgf_sebo_cari($pdo, (int)($b['cari_ref'] ?? 0), $kart);
    $sube = $kart['sube'][(string)(int)($b['sube_ref'] ?? 0)] ?? null;
    $depo = $kart['depo'][(string)(int)($b['depo_ref'] ?? 0)] ?? null;
    $subeAd = $sube !== null ? ($sube['ad'] !== '' ? $sube['ad'] : $sube['kod']) : '';
    $depoAd = $depo !== null ? ($depo['ad'] !== '' ? $depo['ad'] : $depo['kod']) : $subeAd;
    $belgeNo = $b['belge_no'] !== null ? (string)(int)$b['belge_no'] : '#' . $ref;
    $baslik = 'Stok Giriş Fişi — ' . $belgeNo . ' (Ref: ' . $ref . ')';

    $arac = '<div class="sg-m-arac" role="toolbar" aria-label="Fiş işlemleri">'
        . '<button type="button" class="btn btn-sm" disabled title="Eşitleme dışı eski SEBO fişi düzeltilemez">✎ Düzelt</button>'
        . '<button type="button" class="btn btn-sm" disabled title="Eşitleme dışı eski SEBO fişi silinemez">🗑 F3 - Sil</button>'
        . '<a class="btn btn-sm" href="stok_giris_fisleri.php?cikti=fis&amp;sebo=' . $ref . '" target="_blank" rel="noopener">⎙ Yazdır</a>'
        . '</div>';

    $not = '<div class="sg-uyari sg-uyari--bilgi" role="note" data-salt-okunur-neden>'
        . '<b>Yalnız okunur (eski SEBO fişi):</b> Bu fiş eşitleme başlangıç tarihinden önce (veya eşitleme dışı) SEBO\'dan geldi. Stok ve cari bakiyeleri değişmesin diye burada düzeltilemez ve silinemez.'
        . '</div>'
        . ($iptal ? '<div class="sg-uyari sg-uyari--iptal" role="note"><b>İPTAL:</b> Bu fiş SEBO\'da iptal durumundadır.</div>' : '');

    $belgeTip = $b['fatura_tipi'] !== null ? (SGL_BELGE_TIPLERI[(string)(int)$b['fatura_tipi']] ?? (string)(int)$b['fatura_tipi']) : '';
    $cariRefMetin = (int)($b['cari_ref'] ?? 0) > 0 ? (string)(int)$b['cari_ref'] : '';
    $form = '<div class="sg-form">'
        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-al"><dt>Kodu</dt><dd>' . sgf_kutu_oku($ck['kod'], '', 'Cari Kodu') . sgf_kutu_oku($cariRefMetin, 'sg-k--dar sg-k--sayi', 'Cari Ref') . '</dd></div>'
        . '<div class="sg-al"><dt>Cari Ünvanı</dt><dd>' . sgf_kutu_oku($ck['unvan'], 'sg-k--kalin', 'Cari Ünvanı') . '</dd></div>'
        . '<div class="sg-al"><dt>Şubesi</dt><dd>' . sgf_kutu_oku(null, '', 'Cari Şubesi') . '</dd></div>'
        . '<div class="sg-al"><dt>Vergi D./No</dt><dd>' . sgf_kutu_oku($ck['vergi_d']) . sgf_kutu_oku($ck['vergi_no']) . '</dd></div>'
        . '<div class="sg-al"><dt>Adres</dt><dd>' . sgf_kutu_oku($ck['adres']) . '</dd></div>'
        . '<div class="sg-al"><dt>İlçe / İl</dt><dd>' . sgf_kutu_oku($ck['ilce']) . sgf_kutu_oku($ck['il']) . '</dd></div>'
        . '<div class="sg-al"><dt>Açıklama</dt><dd>' . sgf_kutu_oku(trim((string)($b['aciklama'] ?? '')), 'sg-k--yaz', 'Açıklama') . '</dd></div>'
        . '<div class="sg-al"><dt>Giriş Nedeni</dt><dd>' . sgf_kutu_oku('', '') . '</dd></div>'
        . '</dl></div>'

        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-al"><dt>Belge Tipi</dt><dd>' . sgf_kutu_oku($belgeTip, 'sg-k--yaz', 'Belge Tipi') . '</dd></div>'
        . '<div class="sg-al"><dt>e-Profil</dt><dd>' . sgf_kutu_oku(null, '', 'e-Profil') . '</dd></div>'
        . '<div class="sg-al"><dt>e-Belge Tipi</dt><dd>' . sgf_kutu_oku(null, '', 'e-Belge Tipi') . '</dd></div>'
        . '<div class="sg-al"><dt>Tarih / Vade</dt><dd>' . sgf_kutu_oku(sgl_gun((string)($b['tarih'] ?? '')), 'sg-k--yaz sg-k--kalin', 'Tarih') . sgf_kutu_oku(sgl_gun((string)($b['vade'] ?? '')), 'sg-k--yaz', 'Vade') . '</dd></div>'
        . '<div class="sg-al"><dt>Belge No / Ref</dt><dd>' . sgf_kutu_oku(null, 'sg-k--seri', 'Seri') . sgf_kutu_oku($belgeNo, 'sg-k--yaz sg-k--kalin', 'Belge No') . sgf_kutu_oku((string)$ref, 'sg-k--ref sg-k--sayi', 'Ref') . '</dd></div>'
        . '<div class="sg-al"><dt>İrsaliye</dt><dd>' . sgf_kutu_oku(trim((string)($b['irsaliye_no'] ?? '')), 'sg-k--yaz', 'İrsaliye No') . sgf_kutu_oku(sgl_gun((string)($b['irsaliye_tarihi'] ?? '')), 'sg-k--yaz', 'İrsaliye Tarihi') . '</dd></div>'
        . '<div class="sg-al"><dt>Depo</dt><dd>' . sgf_kutu_oku($depoAd, 'sg-k--yaz', 'Depo') . '</dd></div>'
        . '<div class="sg-al"><dt>Plaka</dt><dd>' . sgf_kutu_oku(null, '', 'Plaka') . '</dd></div>'
        . '</dl></div>'

        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>İhracat</dt><dd><span class="sg-tik sg-k--yok" title="Henüz SEBO\'dan okunmuyor"></span></dd></div><div class="sg-al"><dt>İade</dt><dd><span class="sg-tik">' . ((int)($b['iade'] ?? 0) === 1 ? '✓' : '') . '</span></dd></div></div>'
        . '<div class="sg-al"><dt>İade Belge No</dt><dd>' . sgf_kutu_oku(trim((string)($b['iade_belge_no'] ?? '')), 'sg-k--yaz') . '</dd></div>'
        . '<div class="sg-al"><dt>İade Tarihi</dt><dd>' . sgf_kutu_oku(sgl_gun((string)($b['iade_belge_tarihi'] ?? '')), 'sg-k--yaz') . '</dd></div>'
        . '<div class="sg-al"><dt>Teslim Kodu</dt><dd>' . sgf_kutu_oku(null, '', 'Teslim Kodu') . '</dd></div>'
        . '<div class="sg-al"><dt>Gönderim Şekli</dt><dd>' . sgf_kutu_oku(null, '', 'Gönderim Şekli') . '</dd></div>'
        . '<div class="sg-al"><dt>Döviz / Kur</dt><dd>' . sgf_kutu_oku('TRY', 'sg-k--dar') . sgf_kutu_oku(sgf_say($b['doviz_kuru'] ?? null, 4, false), 'sg-k--sayi') . '</dd></div>'
        . '<div class="sg-al"><dt>Bildirim</dt><dd>' . sgf_kutu_oku(null, '', 'HKS Bildirim') . '</dd></div>'
        . '<div class="sg-al"><dt>İşyeri ID / Sıfat</dt><dd>' . sgf_kutu_oku(null, '', 'İşyeri ID') . sgf_kutu_oku(null, 'sg-k--dar', 'Sıfat') . '</dd></div>'
        . '</dl></div></div>';

    $satTr = '';
    $birimTop = [];
    $parcaTop = 0.0;
    $isk1Top = 0; $isk2Top = 0; $isk3Top = 0;
    $kdvDag = [];
    foreach ($satirlar as $idx => $r) {
        $sk = $kart['stok'][(string)(int)($r['stok_ref'] ?? 0)] ?? null;
        $urunAd = $sk !== null ? trim(($sk['kod'] !== '' ? $sk['kod'] . ' — ' : '') . $sk['ad']) : ((int)($r['stok_ref'] ?? 0) > 0 ? '#' . (int)$r['stok_ref'] : '—');
        $mk = $kart['cari'][(string)(int)($r['mustahsil_ref'] ?? 0)] ?? null;
        $kp = $kart['ambalaj'][(string)(int)($r['kap_ref'] ?? 0)] ?? null;
        $birim = tr_buyuk(trim((string)($r['birim_kodu'] ?? '')));
        $mik = (float)($r['miktar'] ?? 0);
        $prc = (float)($r['adet'] ?? 0);
        $parcaTop += $prc;
        if ($birim !== '' && $mik > 0) $birimTop[$birim] = ($birimTop[$birim] ?? 0.0) + $mik;
        $isk1Top += sgl_kurus($r['indirim_tutari1'] ?? 0) ?? 0;
        $isk2Top += sgl_kurus($r['indirim_tutari2'] ?? 0) ?? 0;
        $isk3Top += sgl_kurus($r['indirim_tutari3'] ?? 0) ?? 0;
        $kdvOr = (int)round((float)($r['kdv_orani'] ?? 0));
        $kdvTut = sgl_kurus($r['kdv_tutari'] ?? 0) ?? 0;
        $tevTut = sgl_kurus($r['kdv_tev_tutari'] ?? 0) ?? 0;
        $matSat = (sgl_kurus($r['net_tutar'] ?? 0) ?? 0) - $kdvTut;
        $kdvDag[$kdvOr] = ['matrah' => ($kdvDag[$kdvOr]['matrah'] ?? 0) + $matSat, 'kdv' => ($kdvDag[$kdvOr]['kdv'] ?? 0) + $kdvTut];
        $satTr .= '<tr data-sg-kalem aria-selected="' . ($idx === 0 ? 'true' : 'false') . '"'
            . ' data-ko="0,0"'
            . ' data-isk1="' . h(sgf_say($r['indirim_orani1'] ?? 0, 2, false)) . '"'
            . ' data-rusum="' . h(sgf_say($r['rusum_orani'] ?? 0, 2, false)) . '"'
            . ' data-kdv-oran="' . h(sgf_say($r['kdv_orani'] ?? 0, 2, false)) . '"'
            . ' data-kdv="' . h(sgl_para($kdvTut)) . '"'
            . ' data-tev-kod="' . h(trim((string)($r['kdv_tev_kodu'] ?? ''))) . '"'
            . ' data-parca="' . h(sgf_say($r['adet'] ?? 0, 3)) . '"'
            . ' data-parti="' . h(trim((string)($r['parti_no'] ?? ''))) . '"'
            . ' data-marka="' . h(trim((string)($r['marka'] ?? ''))) . '"'
            . ' data-uretici="' . h($mk !== null ? $mk['ad'] : '') . '"'
            . ' data-kap="' . h($kp !== null ? $kp['ad'] : '') . '">'
            . '<td class="sg-h-urun" data-label="Ürün">' . h($urunAd) . '</td>'
            . '<td class="sg-sayi" data-label="Miktar">' . h($birim === 'KG' ? number_format($mik, 0, ',', '.') : sgf_say($mik, 3, false)) . '</td>'
            . '<td data-label="Birimi">' . h($birim) . '</td>'
            . '<td class="sg-sayi" data-label="Fiyat">' . h(sgf_say($r['fiyat'] ?? 0, 4, false)) . '</td>'
            . '<td class="sg-sayi" data-label="Parça">' . h(sgf_say($r['adet'] ?? null, 3)) . '</td>'
            . '<td data-label="Açıklama">' . h(trim((string)($r['aciklama'] ?? ''))) . '</td>'
            . '<td class="sg-sayi" data-label="İsk %">' . h(sgf_say($r['indirim_orani1'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="KDV %">' . h(sgf_say($r['kdv_orani'] ?? 0, 2, false)) . '</td>'
            . '<td class="sg-sayi sg-h-brut" data-label="Brüt Tutar">' . h(sgl_para(sgl_kurus($r['burut_tutar'] ?? 0))) . '</td>'
            . '<td class="sg-sayi sg-h-net" data-label="Net Tutar">' . h(sgl_para(sgl_kurus($r['net_tutar'] ?? 0))) . '</td>'
            . '<td class="sg-sayi" data-label="KDV Tev.">' . h($tevTut > 0 ? sgl_para($tevTut) : '') . '</td>'
            . '<td data-label="Üretici">' . h($mk !== null ? $mk['ad'] : '') . '</td>'
            . '<td class="sg-sayi" data-label="İsk 2 %">' . h(sgf_say($r['indirim_orani2'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="İsk 3 %">' . h(sgf_say($r['indirim_orani3'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="Rüsum %">' . h(sgf_say($r['rusum_orani'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="K.O %"></td>'
            . '<td data-label="Tev. Kodu">' . h(trim((string)($r['kdv_tev_kodu'] ?? ''))) . '</td>'
            . '<td class="sg-sayi" data-label="Tev. %">' . h(sgf_say($r['kdv_tev_orani'] ?? null, 2)) . '</td>'
            . '<td data-label="A.Künye"></td>'
            . '<td data-label="S.Künye"></td>'
            . '<td data-label="Kap">' . h($kp !== null ? $kp['ad'] : '') . '</td>'
            . '<td data-label="Marka">' . h(trim((string)($r['marka'] ?? ''))) . '</td>'
            . '<td data-label="Parti / Lot">' . h(trim((string)($r['parti_no'] ?? ''))) . '</td>'
            . '</tr>';
    }
    if ($satTr === '') {
        $satTr = '<tr class="sg-bossatir"><td colspan="23" class="sg-satir-yok">' . ($iptal ? 'İptal edilmiş fişte satır bulunmuyor.' : 'Satır bulunmuyor.') . '</td></tr>';
    }

    $tablo = '<div class="sg-satirlar table-wrap"><table class="sg-dtablo tablo-kart">'
        . sgf_satir_thead_html(false) . '<tbody>' . $satTr . '</tbody></table></div>';

    $sekmeler = '<div class="sg-sekmeler">'
        . '<input type="radio" name="sgAltSekme" id="sgSNakliye" class="sr-only" checked><label for="sgSNakliye">Nakliye</label>'
        . '<input type="radio" name="sgAltSekme" id="sgSKunye" class="sr-only"><label for="sgSKunye">Künyeler</label>'
        . '<input type="radio" name="sgAltSekme" id="sgSNot" class="sr-only"><label for="sgSNot">Notlar</label>'
        . '<div class="sg-sekme sg-sekme--nakliye"><dl>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Navlun</dt><dd>' . sgf_kutu_oku(null, 'sg-k--sayi', 'Navlun') . '</dd></div><div class="sg-al"><dt>Sigorta</dt><dd>' . sgf_kutu_oku(null, 'sg-k--sayi', 'Sigorta') . '</dd></div></div>'
        . '<div class="sg-al"><dt>Çıkış Yeri</dt><dd>' . sgf_kutu_oku(null, '', 'Çıkış Yeri') . '</dd></div>'
        . '<div class="sg-al"><dt>Teslim Yeri</dt><dd>' . sgf_kutu_oku(null, '', 'Teslim Yeri') . '</dd></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Plaka</dt><dd>' . sgf_kutu_oku(null, '', 'Plaka') . '</dd></div><div class="sg-al"><dt>Nak.Firması</dt><dd>' . sgf_kutu_oku(null, '', 'Nakliyatçı') . '</dd></div></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Şoför</dt><dd>' . sgf_kutu_oku(null, '', 'Şoför') . '</dd></div><div class="sg-al"><dt>Tel</dt><dd>' . sgf_kutu_oku(null, '', 'Telefon') . '</dd></div></div>'
        . '<div class="sg-al"><dt>Not</dt><dd>' . sgf_kutu_oku(null, '', 'Şoför Not') . '</dd></div>'
        . '</dl></div>'
        . '<div class="sg-sekme sg-sekme--kunye"><dl>'
        . '<div class="sg-al"><dt>A.Künye</dt><dd>' . sgf_kutu_oku(null, '', 'A.Künye') . '</dd></div>'
        . '<div class="sg-al"><dt>S.Künye</dt><dd>' . sgf_kutu_oku(null, '', 'S.Künye') . '</dd></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Parti No</dt><dd><span class="sg-k" data-sg-s-parti>' . h(trim((string)($satirlar[0]['parti_no'] ?? ''))) . '</span></dd></div><div class="sg-al"><dt>Marka</dt><dd><span class="sg-k" data-sg-s-marka>' . h(trim((string)($satirlar[0]['marka'] ?? ''))) . '</span></dd></div></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Üretici</dt><dd><span class="sg-k" data-sg-s-uretici></span></dd></div><div class="sg-al"><dt>Kap</dt><dd><span class="sg-k" data-sg-s-kap></span></dd></div></div>'
        . '</dl></div>'
        . '<div class="sg-sekme sg-sekme--not"><dl>'
        . '<div class="sg-al"><dt>Plasiyer</dt><dd>' . sgf_kutu_oku(null, '', 'Plasiyer') . '</dd></div>'
        . '<div class="sg-al"><dt>Notlar</dt><dd>' . sgf_kutu_oku(null, 'sg-k--buyuk', 'Notlar') . '</dd></div>'
        . '</dl></div></div>';

    $ilk = $satirlar[0] ?? [];
    $orta = sgf_orta_blok_html(
        [
            'ko' => '0,0', 'isk1' => sgf_say($ilk['indirim_orani1'] ?? 0, 2, false),
            'rusum' => sgf_say($ilk['rusum_orani'] ?? 0, 2, false),
            'kdv_oran' => sgf_say($ilk['kdv_orani'] ?? 0, 2, false),
            'kdv' => sgl_para(sgl_kurus($ilk['kdv_tutari'] ?? 0)),
            'tev_kod' => trim((string)($ilk['kdv_tev_kodu'] ?? '')),
            'tev_top' => sgl_kurus($b['kdv_tev_toplami'] ?? 0) ?? 0,
            'isk1_top' => $isk1Top, 'isk2_top' => $isk2Top, 'isk3_top' => $isk3Top,
            'parca_top' => $parcaTop,
        ],
        $birimTop, $kdvDag, 'TRY'
    );

    $sag = sgf_sag_toplam_html([
        'brut' => sgl_kurus($b['burut_toplam'] ?? 0), 'indirim' => sgl_kurus($b['indirim_toplami'] ?? 0),
        'rusum' => sgl_kurus($b['rusum_toplami'] ?? 0),
        'matrah' => sgl_kurus($b['matrah_toplami'] ?? 0), 'kdv' => sgl_kurus($b['kdv_toplami'] ?? 0),
        'fatura' => sgl_kurus($b['fatura_toplami'] ?? 0),
        'odenecek' => sgl_kurus($b['belge_toplami'] ?? $b['fatura_toplami'] ?? 0),
    ], 'TRY');

    $durum = sgf_durum_cubugu_html([
        'ref' => (string)$ref, 'sube' => $subeAd, 'muh_fis' => null,
        'islem' => sgl_islem((string)($b['user_act'] ?? ''), $iptal),
        'kullanici' => trim((string)($b['user_name'] ?? '')),
        'zaman' => sgl_zaman((string)($b['user_time'] ?? '')),
        'satir_say' => count($satirlar), 'sayfa' => (string)($b['sayfa'] ?? '1'),
    ]);

    return '<div class="sg-detay" id="sgDetay" data-baslik="' . h($baslik) . '" data-kaynak="ayna" data-sebo-ref="' . $ref . '" data-salt-okunur="1">'
        . $arac . $not . $form . $tablo
        . '<div class="sg-toplam">' . $sekmeler . $orta . $sag . '</div>'
        . $durum . '</div>';
}

// ── 2. Yerel Fiş Okuma Penceresi (iptal / salt okunur / önizleme) ───────────

function sgf_yerel_okuma_html(PDO $pdo, array $fis, string $uyariMetin = ''): string
{
    $fid = (int)$fis['id'];
    $iptal = $fis['durum'] === 'iptal';
    $ek = sgk_oku($pdo, $fid);
    $ekB = $ek['icerik']['b'] ?? [];
    $ekS = $ek['icerik']['s'] ?? [];
    $seboBag = sgk_fis_sebo_bag($pdo, $fid);
    $seboRef = $seboBag['sebo_ref'] ?? null;
    $ayna = $seboRef !== null ? sgf_ayna_detay($pdo, $seboRef, false) : null;
    $aynaB = $ayna['b'] ?? null;
    $aynaS = $ayna['s'] ?? [];
    $seboDurum = sgf_sebo_durum_html($pdo, $fis);

    $ck = sgf_yerel_cari($pdo, $fis['cari_id'] !== null ? (int)$fis['cari_id'] : null);
    $belgeNo = ($aynaB !== null && $aynaB['belge_no'] !== null && (int)$aynaB['belge_no'] > 0)
        ? (string)(int)$aynaB['belge_no']
        : ($seboBag !== null && $seboBag['belge_no'] !== null ? (string)$seboBag['belge_no'] : (string)$fis['fis_no']);
    $baslik = 'Stok Giriş Fişi — ' . $belgeNo . ($seboRef !== null ? ' (Ref: ' . $seboRef . ')' : '');
    $pb = (string)$fis['para_birimi'];
    $kaynakli = (string)($fis['kaynak_modul'] ?? '') !== '' && $fis['kaynak_modul'] !== 'kantar';
    $duzeltAcik = !$iptal && !$kaynakli && stok_fis_duzelt_engeli($fis) === null && stok_can('create') && stok_can('delete');
    $silAcik = !$kaynakli && stok_can('delete') && (!$iptal || stok_giris_kayit_hazir($pdo));

    $arac = '<div class="sg-m-arac" role="toolbar" aria-label="Fiş işlemleri">';
    if (stok_can('create')) {
        $arac .= '<a class="btn btn-sm" href="stok_giris_fisleri.php?yeni=1" data-sg-pencere-git>＋ F2 - Ekle</a>';
    }
    if ($duzeltAcik) {
        $arac .= '<a class="btn btn-sm btn-primary" href="stok_giris_fisleri.php?duzelt=' . $fid . '" data-sg-pencere-git>✎ Düzelt</a>';
    }
    if (stok_can('create')) {
        $arac .= '<a class="btn btn-sm" href="stok_giris_fisleri.php?kopya=' . $fid . '" data-sg-pencere-git>⧉ Çoğalt</a>';
    }
    if (!$iptal && $kaynakli) {
        $arac .= '<span class="sg-not-satir">Kaynak belgeden iptal edilir.</span>';
    } elseif ($silAcik) {
        $arac .= '<button type="button" class="btn btn-sm btn-danger sg-btn-tehlike" data-sg-sil data-id="' . $fid . '" data-durum="' . h($fis['durum']) . '" data-belge-no="' . h($belgeNo) . '">🗑 ' . ($iptal ? 'Listeden Kaldır' : 'F3 - Sil') . '</button>';
    }
    $arac .= '<a class="btn btn-sm" href="stok_giris_fisleri.php?cikti=fis&amp;id=' . $fid . '" target="_blank" rel="noopener">⎙ Yazdır</a>';
    $arac .= '</div>';

    $not = $seboDurum;
    if ($kaynakli) {
        $not .= '<div class="sg-uyari sg-uyari--bilgi" role="note"><b>Kaynak belge #' . (int)$fis['kaynak_id'] . ':</b> Bu fiş başka bir belgeden otomatik üretildi. Kaynak belgeden iptal edilir.</div>';
    }
    if ($iptal) {
        $not .= '<div class="sg-uyari sg-uyari--iptal" role="note"><b>İPTAL EDİLDİ</b>'
            . (!empty($fis['iptal_neden']) ? ' — ' . h((string)$fis['iptal_neden']) : '')
            . ' <small>(' . h(sgl_zaman((string)($fis['iptal_at'] ?? ''))) . ')</small>. '
            . (stok_giris_kayit_hazir($pdo) ? 'İkinci kez Sil\'e basarsanız listeden kaldırılır; stok ve cari hareketleri korunur.' : '')
            . '</div>';
    }
    if ($uyariMetin !== '') $not .= '<div class="sg-uyari sg-uyari--bilgi" role="note">' . h($uyariMetin) . '</div>';
    if (!empty($fis['uyari']) && !$iptal) $not .= '<div class="sg-uyari sg-uyari--bilgi" role="note"><b>Eksi stok uyarısı:</b> ' . h((string)$fis['uyari']) . '</div>';

    $bagli = $seboRef !== null;
    $ekAl = static function (string $k) use ($ekB, $bagli): mixed {
        if ($bagli) return array_key_exists($k, $ekB) ? (string)$ekB[$k] : null;
        return (string)($ekB[$k] ?? '');
    };
    $vade = $aynaB !== null && !empty($aynaB['vade']) ? sgl_gun((string)$aynaB['vade']) : sgl_gun((string)($ekB['vade'] ?? ''));
    $irsT = $aynaB !== null && !empty($aynaB['irsaliye_tarihi']) ? sgl_gun((string)$aynaB['irsaliye_tarihi']) : sgl_gun((string)($ekB['irsaliye_tarihi'] ?? ''));
    $belgeTip = $aynaB !== null && $aynaB['fatura_tipi'] !== null
        ? (SGL_BELGE_TIPLERI[(string)(int)$aynaB['fatura_tipi']] ?? (string)(int)$aynaB['fatura_tipi'])
        : 'Normal';
    $iade = ($aynaB !== null && (int)($aynaB['iade'] ?? 0) === 1) || !empty($ekB['iade']);
    $cariRefMetin = $aynaB !== null && (int)($aynaB['cari_ref'] ?? 0) > 0
        ? (string)(int)$aynaB['cari_ref']
        : ($fis['cari_id'] !== null ? (string)(int)$fis['cari_id'] : '');

    $form = '<div class="sg-form">'
        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-al"><dt>Kodu</dt><dd>' . sgf_kutu_oku($ck['kod'], '', 'Cari Kodu') . sgf_kutu_oku($cariRefMetin, 'sg-k--dar sg-k--sayi', 'Cari Ref') . '</dd></div>'
        . '<div class="sg-al"><dt>Cari Ünvanı</dt><dd>' . sgf_kutu_oku($ck['unvan'], 'sg-k--kalin', 'Cari Ünvanı') . '</dd></div>'
        . '<div class="sg-al"><dt>Şubesi</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'Cari Şubesi') . '</dd></div>'
        . '<div class="sg-al"><dt>Vergi D./No</dt><dd>' . sgf_kutu_oku($ck['vergi_d']) . sgf_kutu_oku($ck['vergi_no']) . '</dd></div>'
        . '<div class="sg-al"><dt>Adres</dt><dd>' . sgf_kutu_oku($ck['adres']) . '</dd></div>'
        . '<div class="sg-al"><dt>İlçe / İl</dt><dd>' . sgf_kutu_oku($ck['ilce']) . sgf_kutu_oku($ck['il']) . '</dd></div>'
        . '<div class="sg-al"><dt>Açıklama</dt><dd>' . sgf_kutu_oku(trim((string)($fis['aciklama'] ?? '')), 'sg-k--yaz') . '</dd></div>'
        . '<div class="sg-al"><dt>Giriş Nedeni</dt><dd>' . sgf_kutu_oku((string)($fis['neden_ad'] ?? ''), 'sg-k--yaz') . '</dd></div>'
        . '</dl></div>'

        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-al"><dt>Belge Tipi</dt><dd>' . sgf_kutu_oku($belgeTip, 'sg-k--yaz', 'Belge Tipi') . '</dd></div>'
        . '<div class="sg-al"><dt>e-Profil</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'e-Profil') . '</dd></div>'
        . '<div class="sg-al"><dt>e-Belge Tipi</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'e-Belge Tipi') . '</dd></div>'
        . '<div class="sg-al"><dt>Tarih / Vade</dt><dd>' . sgf_kutu_oku(sgl_gun((string)$fis['tarih']), 'sg-k--yaz sg-k--kalin', 'Tarih') . sgf_kutu_oku($vade, 'sg-k--yaz', 'Vade') . '</dd></div>'
        . '<div class="sg-al"><dt>Belge No / Ref</dt><dd>' . sgf_kutu_oku($bagli ? null : '', 'sg-k--seri', 'Seri') . sgf_kutu_oku($belgeNo, 'sg-k--yaz sg-k--kalin', 'Belge No') . sgf_kutu_oku($seboRef !== null ? (string)$seboRef : '—', 'sg-k--ref sg-k--sayi', 'Ref') . '</dd></div>'
        . '<div class="sg-al"><dt>İrsaliye</dt><dd>' . sgf_kutu_oku(trim((string)($fis['evrak_no'] ?? '')), 'sg-k--yaz', 'İrsaliye No') . sgf_kutu_oku($irsT, 'sg-k--yaz', 'İrsaliye Tarihi') . '</dd></div>'
        . '<div class="sg-al"><dt>Depo</dt><dd>' . sgf_kutu_oku((string)$fis['depo'], 'sg-k--yaz', 'Depo') . '</dd></div>'
        . '<div class="sg-al"><dt>Plaka</dt><dd>' . sgf_kutu_oku($ekAl('plaka'), '', 'Plaka') . '</dd></div>'
        . '</dl></div>'

        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>İhracat</dt><dd><span class="sg-tik' . ($bagli ? ' sg-k--yok' : '') . '"></span></dd></div><div class="sg-al"><dt>İade</dt><dd><span class="sg-tik">' . ($iade ? '✓' : '') . '</span></dd></div></div>'
        . '<div class="sg-al"><dt>İade Belge No</dt><dd>' . sgf_kutu_oku($aynaB !== null ? trim((string)($aynaB['iade_belge_no'] ?? '')) : '', 'sg-k--yaz') . '</dd></div>'
        . '<div class="sg-al"><dt>İade Tarihi</dt><dd>' . sgf_kutu_oku($aynaB !== null ? sgl_gun((string)($aynaB['iade_belge_tarihi'] ?? '')) : '', 'sg-k--yaz') . '</dd></div>'
        . '<div class="sg-al"><dt>Teslim Kodu</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'Teslim Kodu') . '</dd></div>'
        . '<div class="sg-al"><dt>Gönderim Şekli</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'Gönderim Şekli') . '</dd></div>'
        . '<div class="sg-al"><dt>Döviz / Kur</dt><dd>' . sgf_kutu_oku($pb, 'sg-k--dar') . sgf_kutu_oku($fis['kur'] !== null ? sgf_say($fis['kur'], 4, false) : '0,0000', 'sg-k--sayi') . '</dd></div>'
        . '<div class="sg-al"><dt>Bildirim</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'HKS Bildirim') . '</dd></div>'
        . '<div class="sg-al"><dt>İşyeri ID / Sıfat</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'İşyeri ID') . sgf_kutu_oku($bagli ? null : '', 'sg-k--dar', 'Sıfat') . '</dd></div>'
        . '</dl></div></div>';

    $satTr = ''; $brutTop = 0; $indTop = 0; $matTop = 0; $kdvTop = 0; $parcaTop = 0.0; $birimTop = []; $kdvDag = [];
    $ilkMarka = '';
    foreach ($fis['satirlar'] as $idx => $s) {
        $es = sgk_satir_bul($ekS, $s, $idx);
        $as = $aynaS[$idx] ?? null;
        $birim = tr_buyuk((string)$s['ana_birim']);
        $mik = (float)$s['miktar'];
        if ($birim !== '' && $mik > 0) $birimTop[$birim] = ($birimTop[$birim] ?? 0.0) + $mik;
        $br = $s['birim_fiyat'] !== null ? (int)round($mik * (float)$s['birim_fiyat'] * 100) : 0;
        $mat = $s['tutar'] !== null ? cari_kurus($s['tutar']) : 0;
        $isk = max(0, $br - $mat);
        $kdv = $s['kdv_tutar'] !== null ? cari_kurus($s['kdv_tutar']) : 0;
        $net = $mat + $kdv;
        $brutTop += $br; $indTop += $isk; $matTop += $mat; $kdvTop += $kdv;
        $kdvOr = (int)($s['kdv_orani'] ?? 0);
        $kdvDag[$kdvOr] = ['matrah' => ($kdvDag[$kdvOr]['matrah'] ?? 0) + $mat, 'kdv' => ($kdvDag[$kdvOr]['kdv'] ?? 0) + $kdv];
        $parcaHam = $as !== null && $as['adet'] !== null ? (float)$as['adet'] : (float)($es['parca'] ?? 0);
        $parcaTop += $parcaHam;
        $parca = sgf_say($parcaHam, 3);
        $marka = (string)($es['marka'] ?? ($as['marka'] ?? ''));
        if ($idx === 0) $ilkMarka = $marka;
        $satTr .= '<tr data-sg-kalem aria-selected="' . ($idx === 0 ? 'true' : 'false') . '"'
            . ' data-ko="0,0" data-isk1="' . h(sgf_say($s['indirim_orani'] ?? 0, 2, false)) . '"'
            . ' data-rusum="' . h(sgf_say($as['rusum_orani'] ?? 0, 2, false)) . '"'
            . ' data-kdv-oran="' . h((string)$kdvOr) . '" data-kdv="' . h(sgl_para($kdv, $pb)) . '"'
            . ' data-tev-kod="' . h(trim((string)($as['kdv_tev_kodu'] ?? ''))) . '"'
            . ' data-parca="' . h($parca) . '" data-parti="' . h((string)($s['lot'] ?? '')) . '"'
            . ' data-marka="' . h($marka) . '" data-uretici="" data-kap="">'
            . '<td class="sg-h-urun" data-label="Ürün">' . h(trim((string)($s['kod'] ?? '') . ' — ' . (string)($s['ad'] ?? ''))) . '</td>'
            . '<td class="sg-sayi" data-label="Miktar">' . h($birim === 'KG' ? number_format($mik, 0, ',', '.') : sgf_say($mik, 3, false)) . '</td>'
            . '<td data-label="Birimi">' . h($birim) . '</td>'
            . '<td class="sg-sayi" data-label="Fiyat">' . h($s['birim_fiyat'] !== null ? sgf_say($s['birim_fiyat'], 4, false) : '') . '</td>'
            . '<td class="sg-sayi" data-label="Parça">' . h($parca) . '</td>'
            . '<td data-label="Açıklama">' . h((string)($s['aciklama'] ?? '')) . '</td>'
            . '<td class="sg-sayi" data-label="İsk %">' . h(sgf_say($s['indirim_orani'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="KDV %">' . h($s['kdv_orani'] !== null ? (string)(int)$s['kdv_orani'] : '') . '</td>'
            . '<td class="sg-sayi sg-h-brut" data-label="Brüt Tutar">' . h($br > 0 ? sgl_para($br, $pb) : '') . '</td>'
            . '<td class="sg-sayi sg-h-net" data-label="Net Tutar">' . h($net > 0 ? sgl_para($net, $pb) : '') . '</td>'
            . '<td class="sg-sayi" data-label="KDV Tev.">' . h($as !== null && (float)($as['kdv_tev_tutari'] ?? 0) > 0 ? sgl_para(sgl_kurus($as['kdv_tev_tutari']), $pb) : '') . '</td>'
            . '<td data-label="Üretici"></td>'
            . '<td class="sg-sayi" data-label="İsk 2 %">' . h(sgf_say($as['indirim_orani2'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="İsk 3 %">' . h(sgf_say($as['indirim_orani3'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="Rüsum %">' . h(sgf_say($as['rusum_orani'] ?? null, 2)) . '</td>'
            . '<td class="sg-sayi" data-label="K.O %"></td>'
            . '<td data-label="Tev. Kodu">' . h(trim((string)($as['kdv_tev_kodu'] ?? ''))) . '</td>'
            . '<td class="sg-sayi" data-label="Tev. %">' . h(sgf_say($as['kdv_tev_orani'] ?? null, 2)) . '</td>'
            . '<td data-label="A.Künye"></td>'
            . '<td data-label="S.Künye"></td>'
            . '<td data-label="Kap"></td>'
            . '<td data-label="Marka">' . h($marka) . '</td>'
            . '<td data-label="Parti / Lot">' . h((string)($s['lot'] ?? '')) . '</td>'
            . '</tr>';
    }
    $tablo = '<div class="sg-satirlar table-wrap"><table class="sg-dtablo tablo-kart">'
        . sgf_satir_thead_html(false) . '<tbody>' . $satTr . '</tbody></table></div>';

    $sekmeler = '<div class="sg-sekmeler">'
        . '<input type="radio" name="sgAltSekme" id="sgSNakliye" class="sr-only" checked><label for="sgSNakliye">Nakliye</label>'
        . '<input type="radio" name="sgAltSekme" id="sgSKunye" class="sr-only"><label for="sgSKunye">Künyeler</label>'
        . '<input type="radio" name="sgAltSekme" id="sgSNot" class="sr-only"><label for="sgSNot">Notlar</label>'
        . '<div class="sg-sekme sg-sekme--nakliye"><dl>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Navlun</dt><dd>' . sgf_kutu_oku($bagli ? null : '', 'sg-k--sayi', 'Navlun') . '</dd></div><div class="sg-al"><dt>Sigorta</dt><dd>' . sgf_kutu_oku($bagli ? null : '', 'sg-k--sayi', 'Sigorta') . '</dd></div></div>'
        . '<div class="sg-al"><dt>Çıkış Yeri</dt><dd>' . sgf_kutu_oku($ekAl('cikis_yeri'), '', 'Çıkış Yeri') . '</dd></div>'
        . '<div class="sg-al"><dt>Teslim Yeri</dt><dd>' . sgf_kutu_oku($ekAl('teslim_yeri'), '', 'Teslim Yeri') . '</dd></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Plaka</dt><dd>' . sgf_kutu_oku($ekAl('plaka'), '', 'Plaka') . '</dd></div><div class="sg-al"><dt>Nak.Firması</dt><dd>' . sgf_kutu_oku($ekAl('nakliyatci'), '', 'Nakliyatçı') . '</dd></div></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Şoför</dt><dd>' . sgf_kutu_oku($ekAl('sofor'), '', 'Şoför') . '</dd></div><div class="sg-al"><dt>Tel</dt><dd>' . sgf_kutu_oku($ekAl('sofor_tel'), '', 'Telefon') . '</dd></div></div>'
        . '<div class="sg-al"><dt>Not</dt><dd>' . sgf_kutu_oku($ekAl('sofor_not'), '', 'Şoför Not') . '</dd></div>'
        . '</dl></div>'
        . '<div class="sg-sekme sg-sekme--kunye"><dl>'
        . '<div class="sg-al"><dt>A.Künye</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'A.Künye') . '</dd></div>'
        . '<div class="sg-al"><dt>S.Künye</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'S.Künye') . '</dd></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Parti No</dt><dd><span class="sg-k" data-sg-s-parti>' . h((string)($fis['satirlar'][0]['lot'] ?? '')) . '</span></dd></div><div class="sg-al"><dt>Marka</dt><dd><span class="sg-k" data-sg-s-marka>' . h($ilkMarka) . '</span></dd></div></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Üretici</dt><dd><span class="sg-k" data-sg-s-uretici></span></dd></div><div class="sg-al"><dt>Kap</dt><dd><span class="sg-k" data-sg-s-kap></span></dd></div></div>'
        . '</dl></div>'
        . '<div class="sg-sekme sg-sekme--not"><dl>'
        . '<div class="sg-al"><dt>Plasiyer</dt><dd>' . sgf_kutu_oku($bagli ? null : '', '', 'Plasiyer') . '</dd></div>'
        . '<div class="sg-al"><dt>Notlar</dt><dd>' . sgf_kutu_oku($ekAl('notlar'), 'sg-k--buyuk', 'Notlar') . '</dd></div>'
        . '</dl></div></div>';

    $ilk = $fis['satirlar'][0] ?? [];
    $orta = sgf_orta_blok_html(
        [
            'ko' => '0,0', 'isk1' => sgf_say($ilk['indirim_orani'] ?? 0, 2, false),
            'rusum' => sgf_say($aynaS[0]['rusum_orani'] ?? 0, 2, false),
            'kdv_oran' => (string)(int)($ilk['kdv_orani'] ?? 0),
            'kdv' => sgl_para(cari_kurus($ilk['kdv_tutar'] ?? 0), $pb),
            'tev_kod' => trim((string)($aynaS[0]['kdv_tev_kodu'] ?? '')),
            'tev_top' => $aynaB !== null ? (sgl_kurus($aynaB['kdv_tev_toplami'] ?? 0) ?? 0) : 0,
            'isk1_top' => $indTop, 'isk2_top' => 0, 'isk3_top' => 0,
            'parca_top' => $parcaTop,
        ],
        $birimTop, $kdvDag, $pb
    );
    $sag = sgf_sag_toplam_html([
        'brut' => $brutTop, 'indirim' => $indTop, 'rusum' => 0,
        'matrah' => $matTop, 'kdv' => $kdvTop, 'fatura' => $matTop + $kdvTop, 'odenecek' => $matTop + $kdvTop,
    ], $pb);

    $kul = sgl_kullanicilar($pdo, [(int)($iptal ? ($fis['iptal_by'] ?? 0) : ($fis['created_by'] ?? 0))]);
    $kulAd = $aynaB !== null && trim((string)$aynaB['user_name']) !== '' ? trim((string)$aynaB['user_name']) : ($kul[(int)($iptal ? ($fis['iptal_by'] ?? 0) : ($fis['created_by'] ?? 0))] ?? '');
    $zaman = $aynaB !== null && !empty($aynaB['user_time']) ? sgl_zaman((string)$aynaB['user_time']) : sgl_zaman((string)($iptal ? ($fis['iptal_at'] ?? '') : ($fis['created_at'] ?? '')));
    $cariHarHtml = !empty($fis['cari_hareket']) ? '<span>Cari Hareket: <a href="cari_kartlari.php?id=' . (int)$fis['cari_hareket']['cari_id'] . '"><b>' . h((string)$fis['cari_hareket']['belge_no']) . '</b></a></span>' : '';
    $durum = sgf_durum_cubugu_html([
        'ref' => $seboRef !== null ? (string)$seboRef : '',
        'sube' => (string)$fis['depo'],
        'muh_fis' => $bagli ? null : '',
        'cari_har' => $cariHarHtml,
        'islem' => $iptal ? 'İptal' : ($aynaB !== null ? sgl_islem((string)($aynaB['user_act'] ?? ''), false) : 'Eklendi'),
        'kullanici' => $kulAd, 'zaman' => $zaman,
        'satir_say' => count($fis['satirlar']), 'sayfa' => $aynaB !== null ? (string)($aynaB['sayfa'] ?? '1') : '1',
    ]);

    return '<div class="sg-detay" id="sgDetay" data-baslik="' . h($baslik) . '" data-kaynak="yerel" data-id="' . $fid . '" data-durum="' . h($fis['durum']) . '">'
        . $arac . $not . $form . $tablo
        . '<div class="sg-toplam">' . $sekmeler . $orta . $sag . '</div>'
        . $durum . '</div>';
}

// ── 3. Yerel Fiş Ekleme / Düzeltme Penceresi (SEBO İkizi Kutulu Form) ───────

/** @param 'yeni'|'duzelt'|'kopya' $kip */
function sgf_yerel_form_html(PDO $pdo, ?array $fis, string $kip): string
{
    $duzelt = $kip === 'duzelt' && $fis !== null;
    $fid = $duzelt ? (int)$fis['id'] : 0;
    $tabloHazir = stok_giris_kayit_hazir($pdo);
    $seboKilitli = sgk_sebo_kilitli($pdo, $fid);
    $seboBag = $duzelt ? sgk_fis_sebo_bag($pdo, $fid) : null;
    $seboRef = $seboBag['sebo_ref'] ?? null;
    $ayna = $seboRef !== null ? sgf_ayna_detay($pdo, $seboRef, false) : null;
    $aynaB = $ayna['b'] ?? null;
    $aynaS = $ayna['s'] ?? [];
    $ek = ($fis !== null) ? sgk_oku($pdo, (int)$fis['id']) : null;
    $ekB = $ek['icerik']['b'] ?? [];
    $ekS = $ek['icerik']['s'] ?? [];
    $bagli = $seboRef !== null;
    $seboDurum = $duzelt ? sgf_sebo_durum_html($pdo, $fis) : '';

    // Kantar önerisi (?yeni=1&kantar_id=N)
    $kantarBilgi = '';
    $kantarOneri = null;
    $kid = $kip === 'yeni' ? max(0, (int)($_GET['kantar_id'] ?? 0)) : 0;
    if ($kid > 0 && ($kn = stok_kantar_oneri($pdo, $kid)) !== null) {
        if (!empty($kn['aktarildi'])) {
            $kantarBilgi = 'Bu mal kabul fişi zaten ' . $kn['aktarildi']['fis_no'] . ' ile aktarılmış.';
        } else {
            $kantarOneri = $kn;
            $kantarBilgi = 'Kantar #' . $kn['kantar_no'] . '’ten dolduruldu · ' . stok_miktar_birim((int)$kn['miktar_milli'], 'kg') . ' net'
                . ($kn['kart_id'] === null && $kn['urun'] !== '' ? ' · ürün: ' . $kn['urun'] . ' (kartı seçin)' : '');
        }
    }

    $belgeNo = $duzelt
        ? (($aynaB !== null && (int)($aynaB['belge_no'] ?? 0) > 0)
            ? (string)(int)$aynaB['belge_no']
            : ($seboBag !== null && $seboBag['belge_no'] !== null ? (string)$seboBag['belge_no'] : (string)$fis['fis_no']))
        : 'Otomatik';
    $baslik = $duzelt
        ? 'Stok Giriş Fişi — ' . $belgeNo . ($seboRef !== null ? ' (Ref: ' . $seboRef . ')' : '')
        : ($kip === 'kopya' ? 'Yeni Stok Giriş Fişi (Çoğalt)' : 'Yeni Stok Giriş Fişi');

    $tarih = $fis !== null ? ($kip === 'kopya' ? date('Y-m-d') : substr((string)$fis['tarih'], 0, 10)) : ($kantarOneri['tarih'] ?? date('Y-m-d'));
    $depoSec = $fis !== null ? (string)$fis['depo'] : (string)($kantarOneri['depo'] ?? (active_depot() ?? ''));
    $nedenId = $fis !== null ? (int)($fis['neden_id'] ?? 0) : 0;
    $cariId = $fis !== null ? (int)($fis['cari_id'] ?? 0) : (int)($kantarOneri['cari_id'] ?? 0);
    $pb = $duzelt ? (string)$fis['para_birimi'] : ($seboKilitli ? 'TRY' : ($fis !== null ? (string)$fis['para_birimi'] : 'TRY'));
    $kur = ($duzelt && $fis['kur'] !== null) ? sgf_say($fis['kur'], 4) : ((!$seboKilitli && $fis !== null && $fis['kur'] !== null) ? sgf_say($fis['kur'], 4) : '');
    $evrakNo = $fis !== null ? ($kip === 'kopya' ? '' : (string)($fis['evrak_no'] ?? '')) : '';
    $aciklama = $fis !== null ? (string)($fis['aciklama'] ?? '') : '';

    $depoGecis = stok_depo_gecis_acik($pdo);
    $depolar = [];
    foreach (stok_depo_secenekleri($pdo) as $d) if (depot_visible_to_user((string)$d)) $depolar[(string)$d] = (string)$d;
    if (!$depoGecis) $depoSec = '';
    elseif ($depoSec === '' && count($depolar) === 1) $depoSec = (string)reset($depolar);
    $nedenler = [];
    foreach (stok_tanim_listesi($pdo, 'giris_neden', true) as $n) {
        $nedenler[(string)$n['id']] = (string)$n['ad'];
        if ($nedenId === 0 && (string)$n['kod'] === 'alis') $nedenId = (int)$n['id'];
    }
    $cariler = function_exists('cari_hazir') && cari_hazir($pdo) ? (cari_kart_listesi($pdo, ['aktif' => 1])['satirlar'] ?? []) : [];
    $cariMap = [];
    $cariDl = '';
    foreach ($cariler as $c) {
        $etiket = trim($c['kod'] . ' — ' . $c['unvan']);
        $cariMap[(int)$c['id']] = [
            'id' => (int)$c['id'], 'etiket' => $etiket, 'kod' => (string)$c['kod'], 'unvan' => (string)$c['unvan'],
            'vergi_d' => (string)($c['vergi_dairesi'] ?? ''), 'vergi_no' => (string)($c['vergi_no'] ?? ''),
            'adres' => (string)($c['adres'] ?? ''), 'ilce' => (string)($c['ilce'] ?? ''), 'il' => (string)($c['il'] ?? ''),
        ];
        $cariDl .= '<option value="' . h($etiket) . '"></option>';
    }
    $ck = $cariId > 0 ? ($cariMap[$cariId] ?? sgf_yerel_cari($pdo, $cariId)) : ['kod' => '', 'unvan' => '', 'vergi_d' => '', 'vergi_no' => '', 'adres' => '', 'ilce' => '', 'il' => '', 'etiket' => ''];
    $cariMetin = $ck['etiket'] ?? ($ck['kod'] !== '' ? trim($ck['kod'] . ' — ' . $ck['unvan']) : $ck['unvan']);
    $cariRefMetin = $aynaB !== null && (int)($aynaB['cari_ref'] ?? 0) > 0
        ? (string)(int)$aynaB['cari_ref']
        : ($cariId > 0 ? (string)$cariId : '');

    $kartlar = stok_kart_secenekleri($pdo);
    $stokDl = '';
    $kartBilgi = [];
    foreach ($kartlar as $k) {
        $et = trim($k['kod'] . ' — ' . $k['ad']);
        $stokDl .= '<option value="' . h($et) . '"></option>';
        $birimler = [(string)$k['birim']];
        if (!empty($k['cevrim_birim'])) $birimler[] = (string)$k['cevrim_birim'];
        $kartBilgi[(int)$k['id']] = ['id' => (int)$k['id'], 'etiket' => $et, 'kod' => (string)$k['kod'], 'ad' => (string)$k['ad'], 'birim' => (string)$k['birim'], 'birimler' => $birimler, 'kdv' => (int)($k['kdv'] ?? 0)];
    }

    // Araç çubuğu (Sahip kararı #4: Kantardan Doldur kalsın; Beklet/Bekleyenler/Masraflar/Sipariş Yükle YOK)
    $arac = '<div class="sg-m-arac" role="toolbar" aria-label="Fiş işlemleri">'
        . '<button type="button" class="btn btn-sm" data-sg-satir-ekle title="Yeni ürün satırı ekler (F2)">＋ F2 - Ekle</button>';
    if ($duzelt && stok_can('delete')) {
        $arac .= '<button type="button" class="btn btn-sm btn-danger sg-btn-tehlike" data-sg-sil data-id="' . $fid . '" data-durum="gecerli" data-belge-no="' . h($belgeNo) . '">🗑 F3 - Sil</button>';
    }
    if (!$duzelt) {
        $arac .= '<button type="button" class="btn btn-sm" data-sg-kantar-ac title="Mal kabul (kantar) fişinden otomatik doldur">⚖ Kantardan Doldur</button>';
    }
    if ($duzelt) {
        $arac .= '<a class="btn btn-sm" href="stok_giris_fisleri.php?cikti=fis&amp;id=' . $fid . '" target="_blank" rel="noopener">⎙ Yazdır</a>';
    }
    $arac .= '<button type="submit" class="btn btn-sm btn-primary sg-btn-kaydet" data-sg-kaydet' . ($depoGecis ? '' : ' disabled') . ' title="Fişi kaydeder (F9)">✔ F9 - Kaydet</button>'
        . '</div>';

    $not = '<div class="flash flash-error sg-form-hata" role="alert" hidden></div>';
    if (!$depoGecis) {
        $not .= '<div class="sg-uyari sg-uyari--iptal" role="alert" data-depo-gecis><b>' . h(STOK_DEPO_GECIS_MESAJ) . '</b> Stok fişi yalnız Depo Tanımları\'ndaki aktif depolarla kaydedilir.</div>';
    }
    if ($kip === 'kopya' && $fis !== null) {
        $not .= '<div class="sg-uyari sg-uyari--bilgi" role="note"><b>' . h((string)$fis['fis_no']) . '</b> numaralı fişten kopyalandı; tarih ve bilgileri kontrol edip kaydedin.</div>';
    }
    if ($seboKilitli) {
        $not .= '<div class="sg-uyari sg-uyari--bilgi" role="note" data-sebo-kilit-not>'
            . '<b>SEBO eşitlemesi etkin:</b> Henüz köprüye bağlı olmayan alanlar (Vade, İrsaliye Tarihi, Plaka, Parça, Teslim Yeri, Döviz vb.) yazmaya kapalıdır <span class="sg-bag-not">Henüz bağlı değil</span>.'
            . '</div>';
    } elseif (!$tabloHazir) {
        $not .= '<div class="sg-uyari sg-uyari--bilgi" role="note" data-ek-kurulum-not>'
            . 'Ek bilgi tablosu henüz kurulmamış; ek alanlar şimdilik kapalı, temel fiş kaydı çalışır.'
            . '</div>';
    }
    if ($kantarBilgi !== '') {
        $not .= '<div class="sg-uyari sg-uyari--bilgi" role="note" data-kantar-bilgi>' . h($kantarBilgi) . '</div>';
    }
    $not .= '<div class="sg-uyari sg-uyari--iptal" id="stEksik" hidden role="alert"><b>Yetersiz stok:</b> <span data-eksik-metin></span> '
        . '<button type="button" class="btn btn-sm btn-danger sg-btn-tehlike" data-sg-eksi-onay>Yine de kaydet</button></div>';

    // Ek alan değerleri: bağlı SEBO fişinde Vade / İrsaliye Tarihi aynadan doğru okunur; okunmayanlar kesik çizgili olur
    $bagliDegil = $seboKilitli;
    $tabloYok = !$tabloHazir && !$seboKilitli;
    $ekVal = static function (string $k) use ($ekB, $bagli): array {
        if ($bagli) {
            return array_key_exists($k, $ekB) ? [(string)$ekB[$k], false] : [null, true];
        }
        return [(string)($ekB[$k] ?? ''), false];
    };
    $vadeVal = $aynaB !== null && !empty($aynaB['vade']) ? substr((string)$aynaB['vade'], 0, 10) : (string)($ekB['vade'] ?? '');
    $irsTVal = $aynaB !== null && !empty($aynaB['irsaliye_tarihi']) ? substr((string)$aynaB['irsaliye_tarihi'], 0, 10) : (string)($ekB['irsaliye_tarihi'] ?? '');
    [$plakaV, $plakaYok] = $ekVal('plaka');
    [$cikisV, $cikisYok] = $ekVal('cikis_yeri');
    [$teslimYV, $teslimYYok] = $ekVal('teslim_yeri');
    [$nakV, $nakYok] = $ekVal('nakliyatci');
    [$sofV, $sofYok] = $ekVal('sofor');
    [$sofTelV, $sofTelYok] = $ekVal('sofor_tel');
    [$sofNotV, $sofNotYok] = $ekVal('sofor_not');
    [$notlarV, $notlarYok] = $ekVal('notlar');

    $belgeTipMetin = $aynaB !== null && $aynaB['fatura_tipi'] !== null
        ? (SGL_BELGE_TIPLERI[(string)(int)$aynaB['fatura_tipi']] ?? (string)(int)$aynaB['fatura_tipi'])
        : 'Normal';
    $iadeV = $aynaB !== null && (int)($aynaB['iade'] ?? 0) === 1;
    $iadeNoV = $aynaB !== null ? trim((string)($aynaB['iade_belge_no'] ?? '')) : '';
    $iadeTarV = $aynaB !== null && !empty($aynaB['iade_belge_tarihi']) ? sgl_gun((string)$aynaB['iade_belge_tarihi']) : '';

    // Döviz / Kur kutuları: SEBO eşitlemesi açıkken yazmaya kapalıdır; önceden girilmiş dövizli fiş varsa para birimi ve kuru korunarak gönderilir
    $dovizHtml = $seboKilitli
        ? '<input type="hidden" name="para_birimi" value="' . h($pb) . '" data-sg-pb>'
            . ($pb !== 'TRY' && $kur !== '' ? '<input type="hidden" name="kur" value="' . h($kur) . '">' : '')
            . sgf_kutu_kapali($pb, 'Para Birimi', 'sg-k--dar', false, $pb)
            . sgf_kutu_kapali($pb !== 'TRY' ? $kur : ($aynaB !== null ? sgf_say($aynaB['doviz_kuru'] ?? null, 4) : ''), 'Döviz Kuru', 'sg-k--sayi', false, 'Henüz bağlı değil')
        : sgf_secim('para_birimi', $pb, ['TRY' => 'TRY', 'USD' => 'USD', 'EUR' => 'EUR', 'GBP' => 'GBP'], 'Para Birimi', 'style="flex:0 0 64px" data-sg-pb')
            . sgf_kutu_yaz('kur', $kur, 'Kur', 'text', 'inputmode="decimal" placeholder="Kur" data-sg-kur' . ($pb === 'TRY' ? ' disabled' : ''));

    // 3 sütunlu kutulu başlık (SEBO image_3.png birebir düzeni)
    $baslikForm = '<div class="sg-form">'
        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-al"><dt>Kodu</dt><dd><span class="sg-k" data-sg-cari="kod">' . h($ck['kod']) . '</span><span class="sg-k sg-k--dar sg-k--sayi" data-sg-cari="ref">' . h($cariRefMetin) . '</span></dd></div>'
        . '<div class="sg-al"><dt>Cari Ünvanı</dt><dd>'
        . '<input type="hidden" name="cari_id" id="sgCariId" value="' . ($cariId > 0 ? $cariId : '') . '">'
        . '<input type="text" class="sg-girdi sg-k--kalin" name="cari_ara" id="sgCariAra" list="sgCariDl" value="' . h($cariMetin) . '" placeholder="Cari kodu veya ünvan yazın" aria-label="Cari Ünvanı" autocomplete="off">'
        . '</dd></div>'
        . '<div class="sg-al"><dt>Şubesi</dt><dd>' . sgf_kutu_kapali('', 'Cari Şubesi', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>Vergi D./No</dt><dd><span class="sg-k" data-sg-cari="vergi_d">' . h($ck['vergi_d']) . '</span><span class="sg-k" data-sg-cari="vergi_no">' . h($ck['vergi_no']) . '</span></dd></div>'
        . '<div class="sg-al"><dt>Adres</dt><dd><span class="sg-k" data-sg-cari="adres">' . h($ck['adres']) . '</span></dd></div>'
        . '<div class="sg-al"><dt>İlçe / İl</dt><dd><span class="sg-k" data-sg-cari="ilce">' . h($ck['ilce']) . '</span><span class="sg-k" data-sg-cari="il">' . h($ck['il']) . '</span></dd></div>'
        . '<div class="sg-al"><dt>Açıklama</dt><dd>' . sgf_kutu_yaz('aciklama', $aciklama, 'Açıklama', 'text', 'maxlength="500"') . '</dd></div>'
        . '<div class="sg-al"><dt>Giriş Nedeni</dt><dd>' . sgf_secim('neden_id', (string)$nedenId, ['' => 'Seçiniz'] + $nedenler, 'Giriş Nedeni', 'required') . '</dd></div>'
        . '</dl></div>'

        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-al"><dt>Belge Tipi</dt><dd>' . sgf_kutu_kapali($belgeTipMetin, 'Belge Tipi') . '</dd></div>'
        . '<div class="sg-al"><dt>e-Profil</dt><dd>' . sgf_kutu_kapali('', 'e-Profil', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>e-Belge Tipi</dt><dd>' . sgf_kutu_kapali('', 'e-Belge Tipi', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>Tarih / Vade</dt><dd>' . sgf_kutu_yaz('tarih', $tarih, 'Tarih', 'date', 'required') . sgf_kutu_yaz('ek_vade', $vadeVal, 'Vade', 'date', '', $bagliDegil, false, $tabloYok) . '</dd></div>'
        . '<div class="sg-al"><dt>Belge No / Ref</dt><dd>'
        . sgf_kutu_kapali('', 'Seri', 'sg-k--seri', $bagli, 'Seri')
        . '<span class="sg-k sg-k--kalin sg-k--yaz" title="Belge Numarası">' . h($belgeNo) . '</span>'
        . '<span class="sg-k sg-k--ref sg-k--sayi" title="SEBO Ref">' . ($seboRef !== null ? (string)$seboRef : '—') . '</span>'
        . '</dd></div>'
        . '<div class="sg-al"><dt>İrsaliye</dt><dd>' . sgf_kutu_yaz('evrak_no', $evrakNo, 'İrsaliye No', 'text', 'maxlength="60"') . sgf_kutu_yaz('ek_irsaliye_tarihi', $irsTVal, 'İrsaliye Tarihi', 'date', '', $bagliDegil, false, $tabloYok) . '</dd></div>'
        . '<div class="sg-al"><dt>Depo *</dt><dd>' . sgf_secim('depo', $depoSec, ($depoGecis ? ['' => 'Seçiniz'] + $depolar : ['' => 'Depo Tanımları geçişi bekleniyor']), 'Depo', 'required') . '</dd></div>'
        . '<div class="sg-al"><dt>Plaka</dt><dd>' . sgf_kutu_yaz('ek_plaka', $plakaV, 'Plaka', 'text', 'maxlength="20" data-sg-es="plaka"', $bagliDegil, $plakaYok, $tabloYok) . '</dd></div>'
        . '</dl></div>'

        . '<div class="sg-sutun"><dl>'
        . '<div class="sg-ikili">'
        . '<div class="sg-al"><dt>İhracat</dt><dd><input type="checkbox" class="sg-tik-chk' . ($bagli ? ' sg-k--yok' : '') . '" aria-label="İhracat" title="Henüz bağlı değil" disabled></dd></div>'
        . '<div class="sg-al"><dt>İade</dt><dd><input type="checkbox" class="sg-tik-chk" aria-label="İade" title="Henüz bağlı değil — iade hesabı henüz kapalı"' . ($iadeV ? ' checked' : '') . ' disabled></dd></div>'
        . '</div>'
        . '<div class="sg-al"><dt>İade Belge No</dt><dd>' . sgf_kutu_kapali($iadeNoV, 'İade Belge No') . '</dd></div>'
        . '<div class="sg-al"><dt>İade Tarihi</dt><dd>' . sgf_kutu_kapali($iadeTarV, 'İade Tarihi') . '</dd></div>'
        . '<div class="sg-al"><dt>Teslim Kodu</dt><dd>' . sgf_kutu_kapali('', 'Teslim Kodu', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>Gönderim Şekli</dt><dd>' . sgf_kutu_kapali('', 'Gönderim Şekli', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>Döviz / Kur</dt><dd>' . $dovizHtml . '</dd></div>'
        . '<div class="sg-al"><dt>Bildirim</dt><dd>' . sgf_kutu_kapali('', 'HKS Bildirim', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>İşyeri ID / Sıfat</dt><dd>' . sgf_kutu_kapali('', 'İşyeri ID', '', $bagli, 'Henüz bağlı değil') . sgf_kutu_kapali('', 'Sıfat', 'sg-k--dar', $bagli, '') . '</dd></div>'
        . '</dl></div></div>';

    // Satırlar
    $hazirSatirlar = [];
    if ($fis !== null) {
        foreach ($fis['satirlar'] as $idx => $s) {
            $es = sgk_satir_bul($ekS, $s, $idx);
            $as = $aynaS[$idx] ?? null;
            $hazirSatirlar[] = [
                'satir_id' => $duzelt ? (int)($s['id'] ?? 0) : 0,
                'kart_id' => (int)$s['kart_id'],
                'kart_ara' => trim((string)($s['kod'] ?? '') . ' — ' . (string)($s['ad'] ?? '')),
                'miktar' => sgf_say($s['miktar'], tr_buyuk((string)$s['ana_birim']) === 'KG' ? 0 : 3, false),
                'birim' => (string)$s['ana_birim'],
                'fiyat' => $s['birim_fiyat'] !== null ? sgf_say($s['birim_fiyat'], 4, false) : '',
                'parca' => $as !== null && $as['adet'] !== null ? sgf_say($as['adet'], 3) : sgf_say($es['parca'] ?? null, 3),
                'isk1' => sgf_say($s['indirim_orani'] ?? null, 2),
                'kdv_oran' => $s['kdv_orani'] !== null ? (string)(int)$s['kdv_orani'] : '',
                'lot' => (string)($s['lot'] ?? ''),
                'aciklama' => (string)($s['aciklama'] ?? ''),
                'ek' => $es + ($as !== null ? [
                    'marka' => (string)($as['marka'] ?? ''),
                    'isk2' => sgf_say($as['indirim_orani2'] ?? null, 2),
                    'isk3' => sgf_say($as['indirim_orani3'] ?? null, 2),
                    'rusum_oran' => sgf_say($as['rusum_orani'] ?? null, 2),
                    'tev_kod' => trim((string)($as['kdv_tev_kodu'] ?? '')),
                    'tev_oran' => sgf_say($as['kdv_tev_orani'] ?? null, 2),
                    'tev_tutar' => (float)($as['kdv_tev_tutari'] ?? 0) > 0 ? sgl_para(sgl_kurus($as['kdv_tev_tutari']), $pb) : '',
                ] : []),
            ];
        }
    } elseif ($kantarOneri !== null) {
        $knKart = $kantarOneri['kart_id'] !== null ? ($kartBilgi[(int)$kantarOneri['kart_id']] ?? null) : null;
        $hazirSatirlar[] = [
            'satir_id' => 0,
            'kart_id' => (int)($kantarOneri['kart_id'] ?? 0),
            'kart_ara' => $knKart !== null ? $knKart['etiket'] : (string)($kantarOneri['urun'] ?? ''),
            'miktar' => sgf_say(((int)$kantarOneri['miktar_milli']) / 1000, 0, false),
            'birim' => $knKart !== null ? $knKart['birim'] : 'kg',
            'fiyat' => '', 'parca' => '', 'isk1' => '', 'kdv_oran' => $knKart !== null ? (string)$knKart['kdv'] : '1',
            'lot' => '', 'aciklama' => '', 'ek' => [],
        ];
    }
    if (!$hazirSatirlar) {
        $hazirSatirlar[] = ['satir_id' => 0, 'kart_id' => 0, 'kart_ara' => '', 'miktar' => '', 'birim' => '', 'fiyat' => '', 'parca' => '', 'isk1' => '', 'kdv_oran' => '', 'lot' => '', 'aciklama' => '', 'ek' => []];
    }

    $indHazir = stok_indirim_hazir($pdo);
    $satTr = '';
    foreach ($hazirSatirlar as $idx => $sr) {
        $satTr .= sgf_form_satir_html($sr, $idx === 0, $indHazir, $bagliDegil, $tabloYok);
    }
    $sablonSatir = sgf_form_satir_html(['satir_id' => 0, 'kart_id' => 0, 'kart_ara' => '', 'miktar' => '', 'birim' => '', 'fiyat' => '', 'parca' => '', 'isk1' => '', 'kdv_oran' => '', 'lot' => '', 'aciklama' => '', 'ek' => []], false, $indHazir, $bagliDegil, $tabloYok);

    $tablo = '<div class="sg-satirlar table-wrap"><table class="sg-dtablo sg-dtablo--form tablo-kart" id="sgSatirTablo">'
        . sgf_satir_thead_html(true)
        . '<tbody id="sgSatirGovde">' . $satTr . '</tbody></table></div>'
        . '<template id="sgSatirSablon">' . $sablonSatir . '</template>';

    $sekmeler = '<div class="sg-sekmeler">'
        . '<input type="radio" name="sgAltSekme" id="sgSNakliye" class="sr-only" checked><label for="sgSNakliye">Nakliye</label>'
        . '<input type="radio" name="sgAltSekme" id="sgSKunye" class="sr-only"><label for="sgSKunye">Künyeler</label>'
        . '<input type="radio" name="sgAltSekme" id="sgSNot" class="sr-only"><label for="sgSNot">Notlar</label>'
        . '<div class="sg-sekme sg-sekme--nakliye"><dl>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Navlun</dt><dd>' . sgf_kutu_kapali('', 'Navlun', 'sg-k--sayi', $bagli) . '</dd></div><div class="sg-al"><dt>Sigorta</dt><dd>' . sgf_kutu_kapali('', 'Sigorta', 'sg-k--sayi', $bagli) . '</dd></div></div>'
        . '<div class="sg-al"><dt>Çıkış Yeri</dt><dd>' . sgf_kutu_yaz('ek_cikis_yeri', $cikisV, 'Çıkış Yeri', 'text', 'maxlength="120"', $bagliDegil, $cikisYok, $tabloYok) . '</dd></div>'
        . '<div class="sg-al"><dt>Teslim Yeri</dt><dd>' . sgf_kutu_yaz('ek_teslim_yeri', $teslimYV, 'Teslim Yeri', 'text', 'maxlength="120"', $bagliDegil, $teslimYYok, $tabloYok) . '</dd></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Plaka</dt><dd>' . sgf_kutu_yaz('ek_plaka_alt', $plakaV, 'Plaka', 'text', 'maxlength="20" data-sg-es="plaka"', $bagliDegil, $plakaYok, $tabloYok) . '</dd></div><div class="sg-al"><dt>Nak.Firması</dt><dd>' . sgf_kutu_yaz('ek_nakliyatci', $nakV, 'Nakliyatçı', 'text', 'maxlength="80"', $bagliDegil, $nakYok, $tabloYok) . '</dd></div></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Şoför</dt><dd>' . sgf_kutu_yaz('ek_sofor', $sofV, 'Şoför', 'text', 'maxlength="60"', $bagliDegil, $sofYok, $tabloYok) . '</dd></div><div class="sg-al"><dt>Tel</dt><dd>' . sgf_kutu_yaz('ek_sofor_tel', $sofTelV, 'Telefon', 'text', 'maxlength="40"', $bagliDegil, $sofTelYok, $tabloYok) . '</dd></div></div>'
        . '<div class="sg-al"><dt>Not</dt><dd>' . sgf_kutu_yaz('ek_sofor_not', $sofNotV, 'Şoför Not', 'text', 'maxlength="160"', $bagliDegil, $sofNotYok, $tabloYok) . '</dd></div>'
        . '</dl></div>'
        . '<div class="sg-sekme sg-sekme--kunye"><dl>'
        . '<div class="sg-al"><dt>A.Künye</dt><dd>' . sgf_kutu_kapali('', 'A.Künye', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>S.Künye</dt><dd>' . sgf_kutu_kapali('', 'S.Künye', '', $bagli) . '</dd></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Parti No</dt><dd><span class="sg-k" data-sg-s-parti></span></dd></div><div class="sg-al"><dt>Marka</dt><dd><span class="sg-k" data-sg-s-marka></span></dd></div></div>'
        . '<div class="sg-ikili"><div class="sg-al"><dt>Üretici</dt><dd>' . sgf_kutu_kapali('', 'Üretici', '', $bagli) . '</dd></div><div class="sg-al"><dt>Kap</dt><dd>' . sgf_kutu_kapali('', 'Kap', '', $bagli) . '</dd></div></div>'
        . '</dl></div>'
        . '<div class="sg-sekme sg-sekme--not"><dl>'
        . '<div class="sg-al"><dt>Plasiyer</dt><dd>' . sgf_kutu_kapali('', 'Plasiyer', '', $bagli) . '</dd></div>'
        . '<div class="sg-al"><dt>Notlar</dt><dd><textarea class="sg-girdi sg-k--buyuk' . ($bagliDegil || $tabloYok ? ' sg-k--bagli-degil' : '') . ($notlarYok ? ' sg-k--yok' : '') . '" name="ek_notlar" rows="3" maxlength="4000" aria-label="Notlar"' . ($bagliDegil ? ' placeholder="Henüz bağlı değil" disabled' : ($tabloYok ? ' placeholder="Kurulum bekliyor" disabled' : '')) . '>' . h((string)($notlarV ?? '')) . '</textarea></dd></div>'
        . '</dl></div></div>';

    $orta = sgf_orta_blok_html(['ko' => '0,0', 'isk1' => '0,0', 'rusum' => '0,0', 'kdv_oran' => '0', 'kdv' => '0,00 ₺', 'tev_kod' => '', 'tev_top' => 0, 'isk1_top' => 0, 'isk2_top' => 0, 'isk3_top' => 0, 'parca_top' => 0.0], [], [], $pb, true);
    $sag = sgf_sag_toplam_html(['brut' => 0, 'indirim' => 0, 'rusum' => 0, 'matrah' => 0, 'kdv' => 0, 'fatura' => 0, 'odenecek' => 0], $pb, true);

    // Alt durum çubuğu (düzenleme / yeni fiş penceresinde de her zaman görünür)
    $uCur = function_exists('current_user') ? current_user() : null;
    $aktifKul = trim((string)($uCur['display_name'] ?? '')) !== '' ? (string)$uCur['display_name'] : (string)($uCur['username'] ?? '');
    if ($duzelt) {
        $kulMap = sgl_kullanicilar($pdo, [(int)($fis['created_by'] ?? 0)]);
        $kulAd = $aynaB !== null && trim((string)($aynaB['user_name'] ?? '')) !== '' ? trim((string)$aynaB['user_name']) : ($kulMap[(int)($fis['created_by'] ?? 0)] ?? $aktifKul);
        $zamanMetin = $aynaB !== null && !empty($aynaB['user_time']) ? sgl_zaman((string)$aynaB['user_time']) : sgl_zaman((string)($fis['created_at'] ?? ''));
        $islemMetin = $aynaB !== null ? sgl_islem((string)($aynaB['user_act'] ?? ''), false) : 'Değişti';
        $cariHarHtml = !empty($fis['cari_hareket']) ? '<span>Cari Hareket: <a href="cari_kartlari.php?id=' . (int)$fis['cari_hareket']['cari_id'] . '"><b>' . h((string)$fis['cari_hareket']['belge_no']) . '</b></a></span>' : '';
    } else {
        $kulAd = $aktifKul;
        $zamanMetin = date('d.m.Y H:i');
        $islemMetin = $kip === 'kopya' ? 'Çoğalt' : 'Yeni';
        $cariHarHtml = '';
    }
    $durum = sgf_durum_cubugu_html([
        'ref' => $seboRef !== null ? (string)$seboRef : '',
        'sube' => $depoSec,
        'muh_fis' => $bagli ? null : '',
        'cari_har' => $cariHarHtml,
        'islem' => $islemMetin,
        'kullanici' => $kulAd, 'zaman' => $zamanMetin,
        'satir_say' => count($hazirSatirlar), 'sayfa' => $aynaB !== null ? (string)($aynaB['sayfa'] ?? '1') : '1',
    ]);

    $veri = json_encode(['cariler' => array_values($cariMap), 'kartlar' => array_values($kartBilgi), 'pb' => $pb], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

    return '<div class="sg-detay sg-detay--form" id="sgDetay"'
        . ' data-baslik="' . h($baslik) . '" data-kaynak="yerel" data-kip="' . h($kip) . '" data-id="' . $fid . '">'
        . $seboDurum
        . '<form class="sg-detay sg-form-kok" id="sgFisForm" method="post" action="stok_kaydet.php" autocomplete="off" novalidate>'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="islem" value="' . ($duzelt ? 'fis_duzelt' : 'fis_kaydet') . '">'
        . '<input type="hidden" name="tur" value="giris">'
        . '<input type="hidden" name="id" value="' . $fid . '">'
        . '<input type="hidden" name="geri" value="stok_giris_fisleri.php">'
        . '<input type="hidden" name="istek_anahtari" value="' . h(bin2hex(random_bytes(12))) . '">'
        . '<input type="hidden" name="eksiye_izin" value="0">'
        . '<input type="hidden" name="kaynak_modul" value="' . ($kantarOneri !== null ? 'kantar' : '') . '">'
        . '<input type="hidden" name="kaynak_id" value="' . ($kantarOneri !== null ? (int)$kantarOneri['kantar_id'] : '') . '">'
        . $arac . $not . $baslikForm . $tablo
        . '<div class="sg-toplam">' . $sekmeler . $orta . $sag . '</div>'
        . $durum
        . '<datalist id="sgCariDl">' . $cariDl . '</datalist>'
        . '<datalist id="sgStokDl">' . $stokDl . '</datalist>'
        . '<script type="application/json" id="sgFormVeri">' . $veri . '</script>'
        . '</form></div>';
}

/** Form içindeki tek ürün satırı (23 SEBO sütunu + silme hücresi — okuma penceresiyle birebir aynı sütunlar). */
function sgf_form_satir_html(array $r, bool $secili, bool $indHazir, bool $bagliDegil, bool $tabloYok): string
{
    $ek = $r['ek'] ?? [];
    $ekCls = 'sg-girdi' . ($bagliDegil || $tabloYok ? ' sg-k--bagli-degil' : '');
    $ekDis = $bagliDegil || $tabloYok ? ' disabled' : '';
    $ekPh = $bagliDegil ? ' placeholder="—" title="SEBO köprüsüne henüz bağlı değil"' : ($tabloYok ? ' placeholder="—"' : '');
    $kap = static fn(string $val, string $et, string $sinif = ''): string =>
        '<input type="text" class="sg-girdi sg-k--bagli-degil' . ($sinif !== '' ? ' ' . $sinif : '') . '" value="' . h($val) . '" aria-label="' . h($et) . '" placeholder="—" title="Henüz bağlı değil" disabled>';
    return '<tr data-sg-satir-form data-sg-kalem aria-selected="' . ($secili ? 'true' : 'false') . '">'
        . '<td class="sg-h-urun" data-label="Ürün">'
        . '<input type="hidden" name="ek_satir_id[]" value="' . ((int)($r['satir_id'] ?? 0) > 0 ? (int)$r['satir_id'] : '') . '">'
        . '<input type="hidden" name="kart_id[]" value="' . ((int)$r['kart_id'] > 0 ? (int)$r['kart_id'] : '') . '">'
        . '<input type="hidden" name="yon[]" value="G">'
        . '<input type="text" class="sg-girdi" name="kart_ara[]" list="sgStokDl" value="' . h((string)$r['kart_ara']) . '" placeholder="Ürün kodu veya adı" aria-label="Ürün" autocomplete="off">'
        . '</td>'
        . '<td class="sg-sayi" data-label="Miktar"><input type="text" class="sg-girdi sg-sayi" name="miktar[]" value="' . h((string)$r['miktar']) . '" inputmode="decimal" aria-label="Miktar" autocomplete="off"></td>'
        . '<td data-label="Birimi"><input type="text" class="sg-girdi" name="birim[]" value="' . h((string)$r['birim']) . '" maxlength="10" aria-label="Birimi" autocomplete="off"></td>'
        . '<td class="sg-sayi" data-label="Fiyat"><input type="text" class="sg-girdi sg-sayi" name="birim_fiyat[]" value="' . h((string)$r['fiyat']) . '" inputmode="decimal" aria-label="Fiyat" autocomplete="off"></td>'
        . '<td class="sg-sayi" data-label="Parça"><input type="text" class="' . $ekCls . ' sg-sayi" name="ek_parca[]" value="' . h((string)$r['parca']) . '" inputmode="decimal" aria-label="Parça" autocomplete="off"' . $ekPh . $ekDis . '></td>'
        . '<td data-label="Açıklama"><input type="text" class="sg-girdi" name="satir_aciklama[]" value="' . h((string)$r['aciklama']) . '" maxlength="200" aria-label="Açıklama" autocomplete="off"></td>'
        . '<td class="sg-sayi" data-label="İsk %"><input type="text" class="sg-girdi sg-sayi" name="indirim_orani[]" value="' . h((string)$r['isk1']) . '" inputmode="decimal" aria-label="İndirim %"' . ($indHazir ? '' : ' disabled title="İndirim kolonu kurulmamış"') . ' autocomplete="off"></td>'
        . '<td class="sg-sayi" data-label="KDV %"><select class="sg-girdi sg-sayi" name="kdv_orani[]" aria-label="KDV %">'
        . implode('', array_map(static fn(int $k): string => '<option value="' . $k . '"' . ((string)$r['kdv_oran'] === (string)$k ? ' selected' : '') . '>%' . $k . '</option>', stok_kdv_oranlari()))
        . '</select></td>'
        . '<td class="sg-sayi sg-h-brut" data-label="Brüt Tutar" data-sg-h="brut"></td>'
        . '<td class="sg-sayi sg-h-net" data-label="Net Tutar" data-sg-h="net"></td>'
        . '<td class="sg-sayi" data-label="KDV Tev.">' . $kap((string)($ek['tev_tutar'] ?? ''), 'KDV Tev.', 'sg-sayi') . '</td>'
        . '<td data-label="Üretici">' . $kap('', 'Üretici') . '</td>'
        . '<td class="sg-sayi" data-label="İsk 2 %">' . $kap((string)($ek['isk2'] ?? ''), 'İsk 2 %', 'sg-sayi') . '</td>'
        . '<td class="sg-sayi" data-label="İsk 3 %">' . $kap((string)($ek['isk3'] ?? ''), 'İsk 3 %', 'sg-sayi') . '</td>'
        . '<td class="sg-sayi" data-label="Rüsum %">' . $kap((string)($ek['rusum_oran'] ?? ''), 'Rüsum %', 'sg-sayi') . '</td>'
        . '<td class="sg-sayi" data-label="K.O %">' . $kap('', 'K.O %', 'sg-sayi') . '</td>'
        . '<td data-label="Tev. Kodu">' . $kap((string)($ek['tev_kod'] ?? ''), 'Tev. Kodu') . '</td>'
        . '<td class="sg-sayi" data-label="Tev. %">' . $kap((string)($ek['tev_oran'] ?? ''), 'Tev. %', 'sg-sayi') . '</td>'
        . '<td data-label="A.Künye">' . $kap('', 'A.Künye') . '</td>'
        . '<td data-label="S.Künye">' . $kap('', 'S.Künye') . '</td>'
        . '<td data-label="Kap">' . $kap('', 'Kap') . '</td>'
        . '<td data-label="Marka"><input type="text" class="' . $ekCls . '" name="ek_marka[]" value="' . h((string)($ek['marka'] ?? '')) . '" maxlength="30" aria-label="Marka" autocomplete="off"' . $ekPh . $ekDis . '></td>'
        . '<td data-label="Parti / Lot"><input type="text" class="sg-girdi" name="lot[]" value="' . h((string)$r['lot']) . '" maxlength="60" aria-label="Parti / Lot" autocomplete="off"></td>'
        . '<td class="sg-satirsil"><button type="button" data-sg-satir-sil aria-label="Satırı sil" title="Satırı sil">&#10005;</button></td>'
        . '</tr>';
}

// ── Ortak Alt Bloklar (SEBO image_3.png birebir yerleşimi) ──────────────────

function sgf_orta_blok_html(array $sec, array $birimTop, array $kdvDag, string $pb, bool $canli = false): string
{
    $mikMetin = [];
    foreach ($birimTop as $bi => $m) $mikMetin[] = ($bi === 'KG' ? number_format($m, 0, ',', '.') : sgf_say($m, 3, false)) . ' ' . $bi;
    $parcaTop = (float)($sec['parca_top'] ?? 0);
    $parcaStr = $parcaTop > 0 ? sgf_say($parcaTop, 3, false) : '0';
    return '<div class="sg-bloklar">'
        . '<dl class="sg-blok sg-blok--iki" aria-label="Parça ve miktar özeti">'
        . '<div><dt>Parça</dt><dd data-sg-top-parca>' . h($parcaStr) . '</dd></div>'
        . '<div><dt>Miktar</dt><dd data-sg-top-miktar>' . h($mikMetin ? implode(' · ', $mikMetin) : '0') . '</dd></div>'
        . '</dl>'
        . '<dl class="sg-blok" aria-label="İndirim toplamları">'
        . '<div><dt>İsk1 Toplamı</dt><dd data-sg-top-isk1>' . h(sgl_para((int)($sec['isk1_top'] ?? 0), $pb)) . '</dd></div>'
        . '<div><dt>İsk-2 Toplamı</dt><dd data-sg-top-isk2>' . h(sgl_para((int)($sec['isk2_top'] ?? 0), $pb)) . '</dd></div>'
        . '<div><dt>İsk-3 Toplamı</dt><dd data-sg-top-isk3>' . h(sgl_para((int)($sec['isk3_top'] ?? 0), $pb)) . '</dd></div>'
        . '</dl>'
        . '<div class="sg-tev-satir" aria-label="Tevkifat kodu ve toplamı">'
        . '<span class="sg-tev-etiket">Tevkifat Kodu/Toplamı</span>'
        . '<span class="sg-tev-kod" data-sg-s-tev-kod>' . h((string)($sec['tev_kod'] ?? '')) . '</span>'
        . '<span class="sg-tev-tutar" data-sg-top-tev>' . h(sgl_para((int)($sec['tev_top'] ?? 0), $pb)) . '</span>'
        . '</div>'
        . '<dl class="sg-blok sg-blok--bes" aria-label="Seçili satır oranları">'
        . '<div><dt>K.O %</dt><dd data-sg-s-ko>' . h((string)($sec['ko'] ?? '0,0')) . '</dd></div>'
        . '<div><dt>İsk %</dt><dd data-sg-s-isk1>' . h((string)($sec['isk1'] ?? '0,0')) . '</dd></div>'
        . '<div><dt>Rsm %</dt><dd data-sg-s-rusum>' . h((string)($sec['rusum'] ?? '0,0')) . '</dd></div>'
        . '<div><dt>KDV %</dt><dd data-sg-s-kdv-oran>' . h((string)($sec['kdv_oran'] ?? '0')) . '</dd></div>'
        . '<div><dt>Satır KDV</dt><dd data-sg-s-kdv>' . h((string)($sec['kdv'] ?? '0,00 ₺')) . '</dd></div>'
        . '</dl>'
        . '</div>';
}

function sgf_sag_toplam_html(array $t, string $pb, bool $canli = false): string
{
    $p = static fn(string $k): string => sgl_para($t[$k] ?? 0, $pb);
    return '<dl class="sg-tsag" aria-label="Fiş toplamları">'
        . '<div><dt>Brüt Toplam</dt><dd data-sg-top="brut">' . h($p('brut')) . '</dd></div>'
        . '<div><dt>İskonto</dt><dd data-sg-top="indirim">' . h($p('indirim')) . '</dd></div>'
        . '<div><dt>Rüsum</dt><dd data-sg-top="rusum">' . h($p('rusum')) . '</dd></div>'
        . '<div><dt>Matrah</dt><dd data-sg-top="matrah">' . h($p('matrah')) . '</dd></div>'
        . '<div><dt>KDV</dt><dd data-sg-top="kdv">' . h($p('kdv')) . '</dd></div>'
        . '<div class="sg-t-fatura"><dt>Fatura Toplamı</dt><dd data-sg-top="fatura">' . h($p('fatura')) . '</dd></div>'
        . '<div class="sg-t-ode"><dt>Ödenecek Top.</dt><dd data-sg-top="odenecek">' . h($p('odenecek')) . '</dd></div>'
        . '</dl>';
}

// ── İptal ve Kantar Modalları ───────────────────────────────────────────────

function sgf_modal_iptal_html(string $listeUrl): string
{
    return '<div class="pm-overlay" id="sgModalIptal" hidden>'
        . '<div class="pm-dialog sg-dialog--dar pt" role="dialog" aria-modal="true" aria-labelledby="sgIptalBaslik">'
        . '<div class="pm-header"><h2 class="pm-title" id="sgIptalBaslik">Fişi iptal et — <span data-iptal-no></span></h2>'
        . '<button type="button" class="pm-close" data-sg-modal-kapat aria-label="Kapat">&#10005;</button></div>'
        . '<form method="post" action="stok_kaydet.php" id="sgIptalForm" novalidate>'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="islem" value="fis_iptal">'
        . '<input type="hidden" name="id" value="">'
        . '<input type="hidden" name="geri" value="' . h($listeUrl) . '">'
        . '<div class="pm-body">'
        . '<div class="flash flash-error sg-form-hata" role="alert" hidden></div>'
        . '<div class="sg-uyari sg-uyari--iptal" role="note">İlk Sil fişi iptal eder (stok ve cari terslenir), satır listede kırmızı kalır. İkinci Sil iptal edilmiş fişi listeden kaldırır.</div>'
        . '<label class="pm-label"><span>İptal nedeni *</span><textarea name="neden" rows="3" minlength="3" maxlength="500" required placeholder="En az 3 karakter yazın"></textarea></label>'
        . '</div>'
        . '<div class="pm-footer"><button type="button" class="btn" data-sg-modal-kapat>Vazgeç</button>'
        . '<button type="submit" class="btn btn-danger sg-btn-tehlike">Fişi İptal Et</button></div>'
        . '</form></div></div>';
}

function sgf_modal_kantar_html(PDO $pdo): string
{
    return stok_modal_kantar($pdo);
}

// ── Tek Fiş Yazdırma (?cikti=fis&id=N | &sebo=REF) ──────────────────────────

function sgf_yazdir_html(PDO $pdo): string
{
    $id = max(0, (int)($_GET['id'] ?? 0));
    $ref = max(0, (int)($_GET['sebo'] ?? 0));
    $baslik = 'Stok Giriş Fişi';
    $bilgi = [];
    $satirlar = [];
    $toplamlar = [];
    $pb = 'TRY';
    if ($ref > 0 && ($a = sgf_ayna_detay($pdo, $ref)) !== null) {
        $b = $a['b'];
        $refler = [(int)($b['cari_ref'] ?? 0), (int)($b['sube_ref'] ?? 0)];
        foreach ($a['s'] as $s) $refler[] = (int)($s['stok_ref'] ?? 0);
        $kart = sgl_sebo_kartlar($pdo, ['cari', 'sube', 'stok'], $refler);
        $ck = sgf_sebo_cari($pdo, (int)($b['cari_ref'] ?? 0), $kart);
        $sb = $kart['sube'][(string)(int)($b['sube_ref'] ?? 0)] ?? null;
        $baslik = 'Stok Giriş Fişi — ' . ($b['belge_no'] ?? ('#' . $ref));
        $bilgi = ['Belge No' => (string)($b['belge_no'] ?? ''), 'Ref' => (string)$ref, 'Tarih' => sgl_gun((string)($b['tarih'] ?? '')), 'Vade' => sgl_gun((string)($b['vade'] ?? '')),
            'Cari' => trim($ck['kod'] . ' ' . $ck['unvan']), 'Şube' => $sb ? ($sb['ad'] ?: $sb['kod']) : '', 'İrsaliye' => trim((string)($b['irsaliye_no'] ?? '')), 'Açıklama' => trim((string)($b['aciklama'] ?? ''))];
        foreach ($a['s'] as $s) {
            $sk = $kart['stok'][(string)(int)($s['stok_ref'] ?? 0)] ?? null;
            $satirlar[] = [$sk ? trim($sk['kod'] . ' ' . $sk['ad']) : '#' . (int)$s['stok_ref'], sgf_say($s['miktar'] ?? 0, 3, false), tr_buyuk((string)($s['birim_kodu'] ?? '')),
                sgf_say($s['fiyat'] ?? 0, 4, false), sgf_say($s['indirim_orani1'] ?? null, 2), sgf_say($s['kdv_orani'] ?? 0, 2, false), sgl_para(sgl_kurus($s['net_tutar'] ?? 0))];
        }
        $toplamlar = ['Brüt' => sgl_para(sgl_kurus($b['burut_toplam'] ?? 0)), 'İndirim' => sgl_para(sgl_kurus($b['indirim_toplami'] ?? 0)),
            'Matrah' => sgl_para(sgl_kurus($b['matrah_toplami'] ?? 0)), 'KDV' => sgl_para(sgl_kurus($b['kdv_toplami'] ?? 0)), 'Ödenecek Top.' => sgl_para(sgl_kurus($b['belge_toplami'] ?? $b['fatura_toplami'] ?? 0))];
    } elseif ($id > 0 && ($f = stok_fis_oku($pdo, $id)) !== null && $f['tur'] === 'giris' && stok_fis_gorunur($f)) {
        $pb = (string)$f['para_birimi'];
        $ck = sgf_yerel_cari($pdo, $f['cari_id'] !== null ? (int)$f['cari_id'] : null);
        $ek = sgk_oku($pdo, $id)['icerik']['b'] ?? [];
        $seboBag = sgk_fis_sebo_bag($pdo, $id);
        $aynaB = $seboBag !== null ? (sgf_ayna_detay($pdo, $seboBag['sebo_ref'], false)['b'] ?? null) : null;
        $belgeNo = ($aynaB !== null && (int)($aynaB['belge_no'] ?? 0) > 0)
            ? (string)(int)$aynaB['belge_no']
            : ($seboBag !== null && $seboBag['belge_no'] !== null ? (string)$seboBag['belge_no'] : (string)$f['fis_no']);
        $baslik = 'Stok Giriş Fişi — ' . $belgeNo;
        $bilgi = ['Belge No' => $belgeNo, 'Ref' => $seboBag !== null ? (string)$seboBag['sebo_ref'] : '',
            'Tarih' => sgl_gun((string)$f['tarih']), 'Vade' => sgl_gun((string)($aynaB['vade'] ?? $ek['vade'] ?? '')),
            'Cari' => trim($ck['kod'] . ' ' . $ck['unvan']), 'Depo' => (string)$f['depo'], 'İrsaliye' => trim((string)($f['evrak_no'] ?? '')), 'Plaka' => (string)($ek['plaka'] ?? ''), 'Açıklama' => trim((string)($f['aciklama'] ?? ''))];
        $matTop = cari_kurus($f['toplam_tutar'] ?? 0); $kdvTop = cari_kurus($f['toplam_kdv'] ?? 0);
        foreach ($f['satirlar'] as $s) {
            $net = cari_kurus($s['tutar'] ?? 0) + cari_kurus($s['kdv_tutar'] ?? 0);
            $satirlar[] = [trim((string)($s['kod'] ?? '') . ' ' . (string)($s['ad'] ?? '')), sgf_say($s['miktar'], 3, false), tr_buyuk((string)$s['ana_birim']),
                $s['birim_fiyat'] !== null ? sgf_say($s['birim_fiyat'], 4, false) : '', sgf_say($s['indirim_orani'] ?? null, 2), $s['kdv_orani'] !== null ? (string)(int)$s['kdv_orani'] : '', $net > 0 ? sgl_para($net, $pb) : ''];
        }
        $toplamlar = ['Matrah' => sgl_para($matTop, $pb), 'KDV' => sgl_para($kdvTop, $pb), 'Ödenecek Top.' => sgl_para($matTop + $kdvTop, $pb)];
    } else {
        http_response_code(404);
        return '<!doctype html><html lang="tr"><meta charset="utf-8"><p>Fiş bulunamadı.</p></html>';
    }
    $metaHtml = '';
    foreach ($bilgi as $k => $v) if ($v !== '') $metaHtml .= '<div><b>' . h($k) . ':</b> ' . h($v) . '</div>';
    $trHtml = '';
    foreach ($satirlar as $r) $trHtml .= '<tr><td>' . h($r[0]) . '</td><td class="r">' . h($r[1]) . '</td><td>' . h($r[2]) . '</td><td class="r">' . h($r[3]) . '</td><td class="r">' . h($r[4]) . '</td><td class="r">' . h($r[5]) . '</td><td class="r">' . h($r[6]) . '</td></tr>';
    $topHtml = '';
    foreach ($toplamlar as $k => $v) $topHtml .= '<tr><th>' . h($k) . '</th><td class="r">' . h($v) . '</td></tr>';
    header('Content-Type: text/html; charset=utf-8');
    return '<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>' . h($baslik) . '</title><style>'
        . '@page{size:A4 portrait;margin:12mm}body{font:12px/1.4 system-ui,sans-serif;color:#111;margin:0}'
        . '.ust{display:flex;justify-content:space-between;align-items:center;border-bottom:2px solid #0e477c;padding-bottom:6px;margin-bottom:10px}.ust h1{margin:0;font-size:16px;color:#0e477c}'
        . '.btn{padding:5px 12px;border:1px solid #0e477c;background:#0e477c;color:#fff;border-radius:4px;cursor:pointer}'
        . '.meta{display:grid;grid-template-columns:repeat(2,1fr);gap:4px 16px;margin-bottom:10px}table{width:100%;border-collapse:collapse;margin-bottom:10px}'
        . 'th,td{border:1px solid #cbd5e1;padding:4px 6px;text-align:left}thead th{background:#0e477c;color:#fff}.r{text-align:right;font-variant-numeric:tabular-nums}'
        . '.top{width:260px;margin-left:auto}.top th{background:#f1f5f9}@media print{.btn{display:none}}</style></head><body>'
        . '<div class="ust"><h1>' . h($baslik) . '</h1><button class="btn" onclick="window.print()">Yazdır</button></div>'
        . '<div class="meta">' . $metaHtml . '</div>'
        . '<table><thead><tr><th>Ürün</th><th class="r">Miktar</th><th>Birim</th><th class="r">Fiyat</th><th class="r">İsk %</th><th class="r">KDV %</th><th class="r">Net Tutar</th></tr></thead><tbody>' . $trHtml . '</tbody></table>'
        . '<table class="top"><tbody>' . $topHtml . '</tbody></table></body></html>';
}
