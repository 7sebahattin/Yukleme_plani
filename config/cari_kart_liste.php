<?php
// =========================================================
// config/cari_kart_liste.php — Cari Kayıt Kartları: Palet Fişleri / SEBO ikizi liste (v781; include-only)
//
// Tek mavi araç çubuğu (solda Cari Kart Tipi + Pasif Kayıtları Göster, sağda Yazdır · Excel · Düzelt · Bul · F3-Sil · Çoğalt · F2-Ekle)
// + tam genişlik 28 sütunlu tek tablo (27 SEBO sırası + sonda Bakiye) + altta Açıklama ve T.Kayıt şeridi.
// Yalnız OKUR; hiçbir yazma yapmaz. Çıktılar: ?cikti=yazdir ve ?cikti=xlsx (reports.export + export_audit).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * 28 sütun (SEBO sırasıyla 27 sütun + sonda bizim Bakiye sütunu).
 * [anahtar => [başlık, varsayılan genişlik px, sayısal/sağ mı]]
 * @return array<string,array{0:string,1:int,2:bool}>
 */
function ckl_kolonlar(): array
{
    return [
        'kod'       => ['Kodu', 62, false],
        'unvan'     => ['Ünvanı', 168, false],
        'tip'       => ['Cari Tipi', 56, false],
        'ftr_tipi'  => ['Ftr.Tipi', 48, false],
        'grup'      => ['Grubu', 44, false],
        'ozel_kod1' => ['Ö.Kodu', 56, false],
        'ozel_kod2' => ['Ö.Kodu2', 64, false],
        'gsm'       => ['Gsm', 60, false],
        'tel1'      => ['Tel-1', 38, false],
        'tel2'      => ['Tel-2', 38, false],
        'whatsapp'  => ['WhatsApp', 52, false],
        'faks'      => ['Faks', 34, false],
        'vtck'      => ['VTCK No', 72, false],
        'il'        => ['İl', 48, false],
        'ilce'      => ['İlçe', 44, false],
        'ref'       => ['Ref', 30, true],
        'sinif'     => ['Sınıf', 34, false],
        'sube'      => ['Şube', 46, false],
        'p'         => ['P', 18, true],
        'kisa_kod'  => ['Kısa Kodu', 46, true],
        'doviz'     => ['Döviz', 34, false],
        'eposta'    => ['e-Posta', 68, false],
        'm'         => ['M', 18, true],
        'x'         => ['x', 18, true],
        'islem'     => ['İşlem', 44, false],
        'kullanici' => ['Kullanıcı', 58, false],
        'zaman'     => ['İ.Zamanı', 86, false],
        'bakiye'    => ['Bakiye', 82, true],
    ];
}

/** SEBO tip açılır listesi sırası (önce SEBO'nun 8 tipi, ardından bizim ek tiplerimiz). @return array<string,string> */
function ckl_tip_secenekleri(PDO $pdo): array
{
    $tum = cari_tipler($pdo, true);
    $sira = [
        'musteri'        => 'MÜŞTERİ',
        'mustahsil'      => 'ÜRETİCİ',
        'diger'          => 'DİĞER',
        'tedarikci'      => 'SATICI',
        'uye'            => 'ÜYE',
        'banka'          => 'BANKA',
        'personel'       => 'PERSONEL',
        'yardimci_hesap' => 'YARDIMCI HESAPLAR',
        'ikisi'          => 'MÜŞTERİ+TEDARİKÇİ',
        'nakliyeci'      => 'NAKLİYECİ',
        'gumrukcu'       => 'GÜMRÜKÇÜ',
    ];
    $out = [];
    foreach ($sira as $kod => $varsayilanAd) {
        if (isset($tum[$kod])) {
            $out[$kod] = $kod === 'mustahsil' ? 'ÜRETİCİ' : ($kod === 'tedarikci' ? 'SATICI' : ($kod === 'personel' ? 'PERSONEL' : $tum[$kod]));
        }
    }
    foreach ($tum as $kod => $ad) {
        if (!isset($out[$kod])) $out[$kod] = $ad;
    }
    return $out;
}

/** Liste satırında kısa tip etiketi (SEBO uyumlu, bizim özel tiplerimizi de korur). */
function ckl_tip_etiket(string $kod, array $tipler): string
{
    return match ($kod) {
        'musteri'        => 'MÜŞTERİ',
        'mustahsil'      => 'ÜRETİCİ',
        'diger'          => 'DİĞER',
        'tedarikci'      => 'SATICI',
        'uye'            => 'ÜYE',
        'banka'          => 'BANKA',
        'personel'       => 'PERSONEL',
        'yardimci_hesap' => 'YARDIMCI HESAPLAR',
        default          => $tipler[$kod] ?? $kod,
    };
}

/** YYYY-MM-DD HH:MM:SS → GG.AA.YYYY SS:DD */
function ckl_zaman_bicim(?string $z): string
{
    if ($z === null || trim($z) === '') return '';
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', trim($z), $m)) {
        return "{$m[3]}.{$m[2]}.{$m[1]} {$m[4]}:{$m[5]}";
    }
    return cari_tarih_tr(trim($z));
}

/**
 * Cari listesi satırlarını SEBO ek alanları, SEBO eşleme REF'i, son işlem ve bakiyelerle birleştirir.
 * @param array{tip?:string,pasif?:bool,q?:string,grup?:string,bakiye?:string} $f
 * @return array{satirlar:list<array<string,mixed>>,toplam:int,kesildi:bool,sebo_ek_var:bool}
 */
function ckl_satirlar(PDO $pdo, array $f = []): array
{
    $sorgu = [];
    if (!empty($f['tip'])) $sorgu['tip'] = (string)$f['tip'];
    if (empty($f['pasif'])) $sorgu['aktif'] = 1;
    if (!empty($f['q'])) $sorgu['q'] = (string)$f['q'];
    if (!empty($f['bakiye'])) $sorgu['bakiye'] = (string)$f['bakiye'];

    $L = cari_kart_listesi($pdo, $sorgu);
    $ham = $L['satirlar'];
    if (!empty($f['grup'])) {
        $gs = (string)$f['grup'];
        $ham = array_values(array_filter($ham, static fn(array $k): bool => cari_slug((string)($k['grup_adi'] ?? '')) === $gs));
    }

    $ids = array_map(static fn(array $k): int => (int)$k['id'], $ham);
    $seboEkVar = cari_sebo_ek_hazir($pdo);
    $ekMap = $seboEkVar ? cari_sebo_ek_toplu($pdo, $ids) : [];
    $esMap = cari_sebo_esleme_toplu($pdo, $ids);
    $islMap = cari_son_islem_toplu($pdo, $ids);
    $tipler = cari_tipler($pdo, true);
    $ftrAd = cari_sebo_fatura_tipleri();

    $satirlar = [];
    foreach ($ham as $k) {
        $id = (int)$k['id'];
        $ek = $ekMap[$id] ?? [];
        $es = $esMap[$id] ?? null;
        $isl = $islMap[$id] ?? null;
        $pasif = (int)$k['aktif'] !== 1;

        $vtck = trim((string)($k['vergi_no'] ?? ''));
        if ($vtck === '') $vtck = trim((string)($k['tckn'] ?? ''));

        $ftr = '';
        if (isset($ek['fatura_tipi']) && $ek['fatura_tipi'] !== null && $ek['fatura_tipi'] !== '') {
            $ftk = (int)$ek['fatura_tipi'];
            $ftr = $ftrAd[$ftk] ?? ('Kod #' . $ftk);
        }

        $ref = (int)($es['sebo_ref'] ?? 0);
        $sonIslem = (string)($ek['sebo_son_islem'] ?? ($isl['islem'] ?? ($k['updated_at'] ? 'Değişti' : 'Eklendi')));
        $sonKul   = (string)($ek['sebo_son_kullanici'] ?? ($isl['kullanici'] ?? ''));
        $sonZam   = (string)($ek['sebo_son_zaman'] ?? ($isl['zaman'] ?? ($k['updated_at'] ?: $k['created_at'] ?? '')));

        $bakMetin = [];
        $bakHtml = '';
        $bak = cari_pb_sirala((array)($k['bakiyeler'] ?? []));
        foreach ($bak as $pb => $kurus) {
            $kurus = (int)$kurus;
            $yon = cari_yon_h($kurus);
            $txt = cari_tutar_bicim(abs($kurus), (string)$pb) . ' ' . strtoupper($yon);
            $bakMetin[] = $txt;
            $bakHtml .= '<span class="ck-bk ck-bk--' . $yon . '">' . h($txt) . '</span>';
        }
        if ($bakHtml === '') {
            $pb0 = (string)$k['para_birimi'];
            $txt0 = cari_tutar_bicim(0, $pb0) . ' D';
            $bakMetin[] = $txt0;
            $bakHtml = '<span class="ck-bk ck-bk--d">' . h($txt0) . '</span>';
        }

        $eksikler = array_values(cari_kart_vurgu_eksik($k));
        $logoKod = is_array($k['logo_kodlar'] ?? null) ? $k['logo_kodlar'] : [];
        $kodGor = (string)$k['kod'];
        if ($es && $es['kod'] !== '' && $es['kod'] !== $kodGor) {
            // SEBO kodu farklıysa kendi kodumuz korunur, tooltip'te ikisi de görünür
        }

        $mutVal = array_key_exists('mutabakat', $ek) && $ek['mutabakat'] !== null ? (string)(int)$ek['mutabakat'] : '';
        $kisaVal = array_key_exists('kisa_kod', $ek) && $ek['kisa_kod'] !== null ? (string)(int)$ek['kisa_kod'] : '';

        $satirlar[] = [
            'id'         => $id,
            'aktif'      => $pasif ? 0 : 1,
            'tip_kod'    => (string)$k['tip'],
            'hizli'      => (int)($k['hizli'] ?? 0),
            'eksikler'   => $eksikler,
            'logo_kod'   => implode(', ', $logoKod),
            'aciklama'   => (string)($ek['aciklama'] ?? ''),
            'sube_alt'   => (string)($ek['sube_adi'] ?? ''),
            'bakiye_html'=> $bakHtml,
            'hucre'      => [
                'kod'       => $kodGor,
                'unvan'     => (string)$k['unvan'],
                'tip'       => ckl_tip_etiket((string)$k['tip'], $tipler),
                'ftr_tipi'  => $ftr,
                'grup'      => (string)($k['grup_adi'] ?? ''),
                'ozel_kod1' => (string)($ek['ozel_kod1'] ?? ''),
                'ozel_kod2' => (string)($ek['ozel_kod2'] ?? ''),
                'gsm'       => (string)($k['telefon'] ?? ''),
                'tel1'      => (string)($ek['tel1'] ?? ''),
                'tel2'      => (string)($ek['tel2'] ?? ''),
                'whatsapp'  => (string)($ek['whatsapp_tel'] ?? ''),
                'faks'      => (string)($ek['faks'] ?? ''),
                'vtck'      => $vtck,
                'il'        => (string)($k['il'] ?? ''),
                'ilce'      => (string)($ek['ilce'] ?? ''),
                'ref'       => $ref > 0 ? (string)$ref : '',
                'sinif'     => (string)($ek['sinif_adi'] ?? ''),
                'sube'      => (string)($ek['sube_adi'] ?? ''),
                'p'         => $pasif ? '1' : '0',
                'kisa_kod'  => $kisaVal,
                'doviz'     => cari_sebo_pb_gor((string)$k['para_birimi']),
                'eposta'    => (string)($k['eposta'] ?? ''),
                'm'         => $mutVal,
                'x'         => '',   // Sahip kararı: 4. aşamada SEBO kopyasından kesinleşene kadar boş
                'islem'     => $sonIslem,
                'kullanici' => $sonKul,
                'zaman'     => ckl_zaman_bicim($sonZam),
                'bakiye'    => implode(' · ', $bakMetin),
            ],
        ];
    }

    // İlk açılış sırası SEBO gibi Kodu'na göre artan (Türkçe harf sırası uyumlu)
    $trSira = static function (string $s): string {
        return strtr(tr_buyuk($s), [
            'Ç' => 'C~', 'Ğ' => 'G~', 'I' => 'H~', 'İ' => 'I', 'Ö' => 'O~', 'Ş' => 'S~', 'Ü' => 'U~',
        ]);
    };
    usort($satirlar, static function (array $a, array $b) use ($trSira): int {
        $c = strnatcasecmp($trSira((string)$a['hucre']['kod']), $trSira((string)$b['hucre']['kod']));
        return $c !== 0 ? $c : ((int)$a['id'] <=> (int)$b['id']);
    });

    return ['satirlar' => $satirlar, 'toplam' => count($satirlar), 'kesildi' => $L['kesildi'], 'sebo_ek_var' => $seboEkVar];
}

/** Yazdırma (?cikti=yazdir) ve Excel (?cikti=xlsx) çıktıları. */
function ckl_cikti(PDO $pdo, string $tur, array $f): never
{
    $kolonlar = ckl_kolonlar();
    $L = ckl_satirlar($pdo, $f);

    if ($tur === 'xlsx') {
        require_perm('reports.export');
        export_audit('cari_kartlari', 'xlsx', ['tip' => $f['tip'] ?? '', 'pasif' => !empty($f['pasif']) ? 1 : 0, 'satir' => $L['toplam']]);
        require_once __DIR__ . '/xlsx_export.php';
        $baslik = [];
        foreach ($kolonlar as $k => [$ad, $w, $num]) {
            $baslik[] = ['baslik' => $ad, 'genislik' => max(8, (int)round($w / 7.5)), 'tur' => $num && $k !== 'bakiye' ? 'metin' : 'metin'];
        }
        $rows = [];
        foreach ($L['satirlar'] as $s) {
            $r = [];
            foreach (array_keys($kolonlar) as $k) $r[] = (string)($s['hucre'][$k] ?? '');
            $rows[] = $r;
        }
        xlsx_indir('cari_kayit_kartlari_' . date('Ymd_Hi') . '.xlsx', [
            ['ad' => 'Cari Kartları', 'sutunlar' => $baslik, 'satirlar' => $rows],
        ]);
        exit;
    }

    // Yazdır (otomatik window.print YOK)
    require_once __DIR__ . '/print_helpers.php';
    render_print_page_start('Cari Kayıt Kartları', 'Cari Kayıt Kartları Listesi (' . $L['toplam'] . ' kayıt)');
    echo '<table class="print-table"><thead><tr>';
    foreach ($kolonlar as $k => [$ad]) echo '<th>' . h($ad) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($L['satirlar'] as $s) {
        echo '<tr>';
        foreach ($kolonlar as $k => [$ad, $w, $num]) {
            echo '<td' . ($num ? ' style="text-align:right"' : '') . '>' . h((string)($s['hucre'][$k] ?? '')) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table>';
    render_print_page_end(false);
    exit;
}

/** Liste ekranının tüm HTML gövdesi (tek mavi çubuk + tam genişlik tablo + alt şerit + Bul/Sütunlar/Sağ tık). */
function ckl_sayfa_html(PDO $pdo, array $L, array $f, ?int $seciliId, string $hkDugme, array $tercih, string $acikPencereHtml = '', string $acikPencereBaslik = 'Cari Kayıt Kartı', string $ekModallarHtml = ''): string
{
    $kolonlar = ckl_kolonlar();
    $sira = array_values(array_intersect((array)($tercih['sira'] ?? []), array_keys($kolonlar)));
    foreach (array_keys($kolonlar) as $k) if (!in_array($k, $sira, true)) $sira[] = $k;
    $gizli = array_flip((array)($tercih['gizli'] ?? []));
    $gen = (array)($tercih['genislik'] ?? []);

    $tipler = ckl_tip_secenekleri($pdo);
    $tipOpt = '';
    foreach ($tipler as $kod => $ad) {
        $tipOpt .= '<option value="' . h($kod) . '"' . (($f['tip'] ?? '') === $kod ? ' selected' : '') . '>' . h($ad) . '</option>';
    }
    $tipOpt .= '<option value=""' . (($f['tip'] ?? '') === '' ? ' selected' : '') . '>-TÜM KAYITLAR-</option>';

    $qs = [];
    if (!empty($f['tip'])) $qs['tip'] = (string)$f['tip'];
    if (!empty($f['pasif'])) $qs['pasif'] = '1';
    $qsStr = $qs ? '&' . http_build_query($qs) : '';

    $canCreate = cari_can('create');
    $canEdit   = cari_can('edit');
    $canDel    = cari_can('delete');
    $canXlsx   = function_exists('can') ? can('reports.export') : true;

    $colsHtml = '';
    $thsHtml = '';
    foreach ($sira as $k) {
        [$ad, $w, $num] = $kolonlar[$k];
        $cw = isset($gen[$k]) ? (int)$gen[$k] : $w;
        $g = isset($gizli[$k]) ? ' hidden' : '';
        $colsHtml .= '<col data-col="' . h($k) . '" data-def-w="' . $w . '" style="width:' . $cw . 'px"' . $g . '>';
        $thsHtml .= '<th data-col="' . h($k) . '" title="Sütunları düzenlemek için çift tıklayın"' . $g . '>' . h($ad) . '<span class="ck-rs" data-rs="' . h($k) . '"></span></th>';
    }

    $trs = '';
    $ilkAciklama = '';
    $ilkSube = '';
    foreach ($L['satirlar'] as $i => $s) {
        $sec = $seciliId !== null ? ((int)$s['id'] === $seciliId) : ($i === 0);
        if ($sec) { $ilkAciklama = (string)$s['aciklama']; $ilkSube = (string)$s['sube_alt']; }
        $cls = [];
        if ($s['aktif'] === 0) $cls[] = 'ck-satir--pasif';
        if ($s['eksikler'] !== []) $cls[] = 'ck-satir--eksik';
        if ($sec) $cls[] = 'ck-row-selected';
        $eksikTitle = $s['eksikler'] ? 'Eksik bilgi: ' . implode(', ', $s['eksikler']) : '';
        $trs .= '<tr data-id="' . (int)$s['id'] . '" data-aktif="' . (int)$s['aktif'] . '" data-tip="' . h((string)$s['tip_kod']) . '"'
            . ' data-unvan="' . h((string)$s['hucre']['unvan']) . '" data-kod="' . h((string)$s['hucre']['kod']) . '"'
            . ' data-aciklama="' . h((string)$s['aciklama']) . '" data-sube="' . h((string)$s['sube_alt']) . '"'
            . ($s['hizli'] === 1 ? ' data-hizli="1"' : '')
            . ($s['eksikler'] ? ' data-eksik="1"' : '')
            . ' aria-selected="' . ($sec ? 'true' : 'false') . '"'
            . ($cls ? ' class="' . implode(' ', $cls) . '"' : '') . '>';
        foreach ($sira as $k) {
            [, , $num] = $kolonlar[$k];
            $g = isset($gizli[$k]) ? ' hidden' : '';
            $tdCls = $num ? ' class="ck-num' . ($sec && $k === 'kod' ? ' ck-cell-selected' : '') . '"' : ($sec && $k === 'kod' ? ' class="ck-cell-selected"' : '');
            $val = (string)($s['hucre'][$k] ?? '');
            if ($k === 'bakiye') {
                $icerik = $s['bakiye_html'];
            } elseif ($k === 'unvan' && $s['eksikler'] !== []) {
                $icerik = '<span class="ck-eksik-nokta" title="' . h($eksikTitle) . '" aria-label="Eksik bilgi">●</span> ' . h($val);
            } else {
                $icerik = h($val);
            }
            $trs .= '<td data-col="' . h($k) . '"' . $tdCls . $g . ' data-val="' . h($val) . '">' . $icerik . '</td>';
        }
        $trs .= '</tr>';
    }
    if ($trs === '') {
        $trs = '<tr class="ck-bos-satir"><td colspan="' . count($sira) . '">Kayıt bulunamadı.</td></tr>';
    }

    // Bul dialog sütun seçenekleri
    $bulOpt = '';
    foreach ($kolonlar as $k => [$ad]) $bulOpt .= '<option value="' . h($k) . '">' . h($ad) . '</option>';

    // Sütunlar dialog checkbox'ları
    $sutunList = '';
    foreach ($sira as $k) {
        [$ad] = $kolonlar[$k];
        $chk = isset($gizli[$k]) ? '' : ' checked';
        $sutunList .= '<label class="ck-sutun-oge"><input type="checkbox" value="' . h($k) . '"' . $chk . '><span>' . h($ad) . '</span></label>';
    }

    ob_start(); ?>
<div class="ck-page pt cari" id="ckPage"
     data-csrf="<?= h(csrf_token()) ?>"
     data-can-create="<?= $canCreate ? '1' : '0' ?>"
     data-can-edit="<?= $canEdit ? '1' : '0' ?>"
     data-can-delete="<?= $canDel ? '1' : '0' ?>"
     data-can-xlsx="<?= $canXlsx ? '1' : '0' ?>"
     data-sebo-ek="<?= $L['sebo_ek_var'] ? '1' : '0' ?>"
     data-secili-id="<?= $seciliId !== null ? (int)$seciliId : 0 ?>">

  <!-- Tek mavi üst çubuk (Palet Fişleri + SEBO Cari düzeni) -->
  <div class="ck-top">
    <form class="ck-filtre" id="ckFiltreForm" method="get" action="cari_kartlari.php">
      <h1 class="ck-baslik">Cari Kayıt Kartları</h1>
      <label class="ck-f-alan">
        <span>Cari Kart Tipi</span>
        <select name="tip" id="ckTipSec" aria-label="Cari Kart Tipi"><?= $tipOpt ?></select>
      </label>
      <label class="ck-f-chk">
        <input type="checkbox" name="pasif" value="1" id="ckPasifChk"<?= !empty($f['pasif']) ? ' checked' : '' ?>>
        <span>Pasif Kayıtları Göster</span>
      </label>
      <div class="ck-tb-grup" role="toolbar" aria-label="Cari işlemleri">
        <a class="ck-tb" id="ckBtnYazdir" href="cari_kartlari.php?cikti=yazdir<?= h($qsStr) ?>" target="_blank" rel="noopener">🖨 Yazdır</a>
        <?php if ($canXlsx): ?>
        <a class="ck-tb ck-tb-xl" id="ckBtnExcel" href="cari_kartlari.php?cikti=xlsx<?= h($qsStr) ?>">📊 Excel</a>
        <?php endif; ?>
        <button type="button" class="ck-tb" id="ckBtnDuzelt"<?= !$canEdit ? ' disabled' : '' ?>>✏ Düzelt</button>
        <button type="button" class="ck-tb" id="ckBtnBul">🔍 Bul</button>
        <button type="button" class="ck-tb ck-tb-sil" id="ckBtnSil"<?= !$canDel ? ' disabled' : '' ?>>🗑 F3 - Sil</button>
        <button type="button" class="ck-tb" id="ckBtnCogalt"<?= !$canCreate ? ' disabled' : '' ?>>📋 Çoğalt</button>
        <button type="button" class="ck-tb ck-tb-ekle" id="ckBtnEkle"<?= !$canCreate ? ' disabled' : '' ?>>＋ F2 - Ekle</button>
        <?= $hkDugme ?>
      </div>
    </form>
  </div>

  <!-- Tam genişlik tek liste (28 sütun) -->
  <div class="ck-table-wrap" id="ckListeKol">
    <table class="ck-table" id="ckListe" aria-label="Cari Kayıt Kartları listesi">
      <colgroup><?= $colsHtml ?></colgroup>
      <thead><tr><?= $thsHtml ?></tr></thead>
      <tbody id="ckListeGovde"><?= $trs ?></tbody>
    </table>
  </div>

  <!-- Alt mavi Açıklama / Şube şeridi + Toplam Kayıt -->
  <div class="ck-alt-bar" aria-live="polite">
    <span class="ck-alt-aciklama">Açıklama: <b id="ckAltAciklama"><?= h($ilkAciklama) ?></b></span>
    <span class="ck-alt-sube" id="ckAltSube"><?= h($ilkSube) ?></span>
  </div>
  <div class="ck-foot">
    <span>T.Kayıt: <strong id="ckToplamSayi"><?= (int)$L['toplam'] ?></strong><?= $L['kesildi'] ? ' (ilk 2000)' : '' ?></span>
    <span class="ck-filtreler" id="ckBulCipler"></span>
    <span class="ck-ipucu-kisa">Çift tık / Enter: Kartı aç · Boşluk: Bul · Sağ tık: İşlemler · Başlığa çift tık: Sütunlar</span>
  </div>

  <!-- Kart penceresi (listenin üstünde açılır, taşınabilir, büyütülebilir; ?id/?yeni/?kopya ile sunucudan açık gelir) -->
  <div class="ck-ortu" id="ckPencere"<?= $acikPencereHtml !== '' ? '' : ' hidden' ?>>
    <div class="ck-pencere pm-dialog pt" role="dialog" aria-modal="true" aria-labelledby="ckPencereBaslik">
      <div class="pm-header" id="ckPencereSurukle">
        <h2 class="pm-title" id="ckPencereBaslik"><?= h($acikPencereBaslik) ?></h2>
        <div class="mk-win-ctrl">
          <button type="button" class="mk-win-btn" data-pencere="buyut" title="Büyüt / Küçült" aria-label="Büyüt">□</button>
          <button type="button" class="pm-close" data-pencere="kapat" title="Kapat (Esc)" aria-label="Kapat">✕</button>
        </div>
      </div>
      <div class="pm-body" id="ckPencereGovde"><?= $acikPencereHtml ?></div>
    </div>
  </div>

  <!-- Bul (sütunda arama) penceresi -->
  <dialog class="pf-bul-dialog pt" id="ckBulDialog" aria-label="Bul">
    <form method="dialog" id="ckBulForm">
      <div class="pf-bul-baslik">Bul</div>
      <select id="ckBulKolon" aria-label="Sütun"><?= $bulOpt ?></select>
      <select id="ckBulMod" aria-label="Koşul">
        <option value="icerir">İçerir</option>
        <option value="esit">Eşittir</option>
        <option value="baslar">İle başlar</option>
        <option value="dolu">Dolu olanlar</option>
        <option value="bos">Boş olanlar</option>
      </select>
      <input type="text" id="ckBulMetin" autocomplete="off" placeholder="Aranacak metin…">
      <div class="pf-bul-dugme">
        <button type="button" class="btn btn-sm" id="ckBulTemizle">Temizle</button>
        <button type="submit" class="pf-bul-tamam" title="Ara (Enter)">✓</button>
        <button type="button" class="pf-bul-iptal" id="ckBulKapat" title="Vazgeç (Esc)">✕</button>
      </div>
    </form>
  </dialog>

  <!-- Sütunlar penceresi -->
  <dialog class="ck-sutun-dialog pt" id="ckSutunDialog" aria-label="Sütunlar">
    <div class="pm-header">
      <h3 class="pm-title">Görünür Sütunlar</h3>
      <button type="button" class="pm-close" id="ckSutunKapat" aria-label="Kapat">✕</button>
    </div>
    <div class="ck-sutun-liste" id="ckSutunListe"><?= $sutunList ?></div>
    <div class="pm-footer">
      <button type="button" class="btn btn-sm" id="ckSutunSifirla">Varsayılana Dön</button>
      <button type="button" class="btn btn-primary btn-sm" id="ckSutunUygula">Uygula</button>
    </div>
  </dialog>

  <!-- Sağ tık bağlam menüsü (listeden tüm Cari işlemlerine doğrudan erişim) -->
  <ul class="ck-baglam" id="ckBaglamMenu" role="menu" hidden>
    <li><button type="button" role="menuitem" data-ck-act="ac">📄 Kartı Aç / Düzelt</button></li>
    <?php if ($canCreate): ?><li><button type="button" role="menuitem" data-ck-act="cogalt">📋 Çoğalt</button></li><?php endif; ?>
    <li class="ck-ayrac" role="separator"></li>
    <?php if ($canCreate): ?>
    <li><button type="button" role="menuitem" data-ck-act="tahsilat">💰 Tahsilat</button></li>
    <li><button type="button" role="menuitem" data-ck-act="odeme">💸 Ödeme</button></li>
    <li><button type="button" role="menuitem" data-ck-act="borc_dekont">➕ Borç Dekontu</button></li>
    <li><button type="button" role="menuitem" data-ck-act="alacak_dekont">➖ Alacak Dekontu</button></li>
    <li><button type="button" role="menuitem" data-ck-act="virman">🔁 Virman</button></li>
    <li><button type="button" role="menuitem" data-ck-act="acilis">📌 Açılış / Devir</button></li>
    <li class="ck-ayrac" role="separator"></li>
    <?php endif; ?>
    <li><button type="button" role="menuitem" data-ck-act="ekstre">📑 Ekstre Göster</button></li>
    <li><button type="button" role="menuitem" data-ck-act="ekstre_yazdir">🖨 Ekstre Yazdır</button></li>
    <?php if ($canXlsx): ?><li><button type="button" role="menuitem" data-ck-act="ekstre_xlsx">📊 Ekstre Excel</button></li><?php endif; ?>
    <li class="ck-ayrac" role="separator"></li>
    <?php if ($canEdit): ?><li><button type="button" role="menuitem" data-ck-act="durum" id="ckCtxDurum">⏸ Pasifleştir</button></li><?php endif; ?>
    <?php if ($canDel): ?><li><button type="button" role="menuitem" class="ck-tehlike" data-ck-act="sil">🗑 Sil</button></li><?php endif; ?>
  </ul>
  <?= $ekModallarHtml ?>
</div>
<?php
    return (string)ob_get_clean();
}
