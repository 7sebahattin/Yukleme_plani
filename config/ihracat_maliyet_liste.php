<?php
// =========================================================
// config/ihracat_maliyet_liste.php — İhracat ve Maliyet liste sekmeleri (Aşama 2: Palet Fişleri düzeni)
//   Faturalar · Faturası kesilmemiş yüklemeler · Taslaklar
//   Liste verisi, Excel (CSV/XLSX) ve canlı yenileme (?canli=) render_header()'dan ÖNCE çalışır.
//   Yetki ve hesap kuralları Aşama 1 ile aynıdır; maliyet yetkisi yoksa Maliyet/K/Z ne HTML'de, ne data-*,
//   ne CSV/XLSX'te ne de ?canli= yanıtında yer alır.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/kullanici_tercih.php';
require_once __DIR__ . '/xlsx_export.php';
require_once __DIR__ . '/ihracat_maliyet_yukleme_sec.php';
require_once __DIR__ . '/palet_fisleri_core.php';   // Bul (sütunda arama) kuralları Palet Fişleri ile AYNI: pf_bul_*

/**
 * Sekmeye göre varsayılan sütun tanımları:
 * [anahtar => [etiket, sayi_mi, varsayilan_genislik_px, xlsx_tip, xlsx_topla]]
 * Faturalar sekmesinde ilk 10 sütun toplam ~1010 px → 1280 px ekranda yatay kaydırmadan görünür.
 */
function im_liste_kolonlar(string $sekme, bool $seboMaliyetCan): array
{
    if ($sekme === 'yuklemeler') {
        $k = im_yukleme_kolonlar();
        $i = (int)array_search('safi', array_keys($k), true) + 1;   // İşlem, Net KG'nin yanında kalır
        return array_slice($k, 0, $i, true) + ['islem' => ['İşlem', false, 92, 'metin', false]] + array_slice($k, $i, null, true);
    }
    if ($sekme === 'taslaklar') {
        return [
            'tarih'   => ['Tarih',          false, 84,  'tarih', false],
            'yukleme' => ['Araç yüklemesi', false, 172, 'metin', false],
            'cari'    => ['Cari',           false, 184, 'metin', false],
            'net'     => ['Fatura KG',      true,  82,  'kg',    true],
            'tutar'   => ['Tutar',          true,  112, 'metin', false],
            'maliyet' => ['Maliyet (TL)',   true,  106, 'tutar', true],
            'kz'      => ['K/Z (TL)',       true,  124, 'tutar', true],
            'durum'   => ['Durum',          false, 126, 'metin', false],
        ];
    }
    $k = [
        'tarih'     => ['Tarih',      false, 82,  'tarih', false],
        'belge_no'  => ['Belge No',   true,  76,  'metin', false],
        'cari'      => ['Cari',       false, 168, 'metin', false],
        'fatura_no' => ['Fatura No',  true,  76,  'metin', false],
        'net'       => ['Fatura KG',  true,  78,  'kg',    true],
        'tutar'     => ['Tutar',      true,  92,  'tutar', false],
        'doviz'     => ['Döviz',      false, 52,  'metin', false],
        'tl_tutar'  => ['Tutar (TL)', true,  104, 'tutar', true],
    ];
    if ($seboMaliyetCan) {
        $k['maliyet'] = ['Maliyet (TL)', true, 106, 'tutar', true];
        $k['kz']      = ['K/Z (TL)',     true, 106, 'tutar', true];
    }
    return $k + [
        'masraf'       => ['Masraf',          true,  84,  'tutar', false],
        'net_tutar'    => ['Net tutar',       true,  96,  'tutar', false],
        'palet'        => ['Palet',           true,  66,  'kg',    true],
        'adet'         => ['Adet',            true,  76,  'kg',    true],
        'fire'         => ['Fire',            true,  68,  'kg',    true],
        'takip_no'     => ['Takip No',        false, 100, 'metin', false],
        'plaka'        => ['Plaka / Dorse',   false, 150, 'metin', false],
        'parti_no'     => ['Parti No',        false, 110, 'metin', false],
        'gonderici'    => ['Gönderici',       false, 140, 'metin', false],
        'cikis_teslim' => ['Çıkış / Teslim',  false, 150, 'metin', false],
        'avans'        => ['Avans (Cash)',           true,  96,  'tutar', false],
        'aciklama'     => ['Açıklama',        false, 180, 'metin', false],
        'sebo_ref'     => ['Ref',             true,  68,  'tamsayi', false],
    ];
}

/** CSV hücresinde formül enjeksiyonuna karşı metin koruması (negatif sayılar hariç). */
function im_csv_metin(string $s): string
{
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $s;
    }
    return $s;
}

/** CSV çıktı gönderir ve çıkar (UTF-8 BOM, ; ayraçlı, binlik ayraçsız sayı). */
function im_csv_gonder(string $dosyaAdi, array $basliklar, array $sutunTipleri, array $satirlar): never
{
    while (ob_get_level() > 0) { ob_end_clean(); }
    $dosyaAdi = preg_replace('/[^A-Za-z0-9._-]+/', '_', $dosyaAdi) ?: 'ihracat_maliyet';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $dosyaAdi . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $basliklar, ';', '"', '\\');
    foreach ($satirlar as $row) {
        $x = [];
        foreach ($row as $i => $val) {
            $tip = $sutunTipleri[$i] ?? 'metin';
            if ($val === null || $val === '') {
                $x[] = '';
            } elseif ($tip === 'tutar') {
                $x[] = number_format((float)$val, 2, ',', '');
            } elseif ($tip === 'kg') {
                $x[] = rtrim(rtrim(number_format((float)$val, 3, ',', ''), '0'), ',');
            } elseif ($tip === 'tamsayi') {
                $x[] = (string)(int)round((float)$val);
            } elseif ($tip === 'tarih') {
                $ts = strtotime((string)$val);
                $x[] = $ts ? date('d.m.Y', $ts) : (string)$val;
            } else {
                $x[] = im_csv_metin((string)$val);
            }
        }
        fputcsv($out, $x, ';', '"', '\\');
    }
    fclose($out);
    exit;
}

/** Geçerli YYYY-MM-DD tarih kontrolü. */
function im_tarih_param(mixed $v): string
{
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return '';
    return checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)) ? $v : '';
}

/** Üst çubuktaki Belge No: yalnız rakam (SEBO belge numarası). */
function im_belge_param(mixed $v): string
{
    return is_string($v) ? mb_substr(preg_replace('/\D+/', '', $v) ?? '', 0, 12) : '';
}

/** Mavi çubuk: Belge No kutusu + Getir (SEBO'daki gibi). */
function im_belge_kutusu(string $belge): string
{
    return '<label class="pf-f-alan im-f-belge">Belge No <input type="text" name="belge" inputmode="numeric" maxlength="12" autocomplete="off" data-buyuk-harf="hayir" value="' . h($belge) . '"></label>'
        . '<button type="submit" class="pf-getir">Getir</button>';
}

/** Hücrenin aranan / kopyalanan metni: ekranda ne yazıyorsa o; boş yerine çizilen "—" boş sayılır. */
function im_hucre_deger(string $gorunen): string
{
    return $gorunen === '—' ? '' : $gorunen;
}

/**
 * Bul süzgeçlerine uyan satırların data-record-id'leri. Aranan metin satırın kendi data-value'sudur
 * (istemci de aynısını okur) → sunucu ile ekran araması ayrışamaz; yetkisizde basılmayan sütun aranamaz.
 * @param array<string,array{mod:string,metin:string}> $suz  @return array<string,true>
 */
function im_bul_kimlikler(string $govde, array $suz, array $kolonlar): array
{
    $sayi = array_keys(array_filter($kolonlar, static fn(array $m): bool => (bool)$m[1]));
    $o = [];
    foreach (explode('</tr>', $govde) as $tr) {
        if (!preg_match('/<tr\b[^>]*\bdata-record-id="([^"]+)"/', $tr, $m)) continue;
        preg_match_all('/<td\b[^>]*\bdata-col="([^"]+)" data-value="([^"]*)"/', $tr, $h, PREG_SET_ORDER);
        $hucre = [];
        foreach ($h as [, $kol, $v]) $hucre[$kol] = trim(html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (pf_bul_uyar(static fn(string $kol): string => $hucre[$kol] ?? '', $suz, $sayi)) $o[$m[1]] = true;
    }
    return $o;
}

/** İhracat ve Maliyet liste sekmelerini çalıştırır (export + canlı yanıt + HTML). */
function im_liste_calistir(PDO $pdo, array $ctx): never
{
    $authUser       = $ctx['auth_user'];
    $faturaCan      = (bool)$ctx['faturaCan'];
    $taslakCan      = (bool)$ctx['taslakCan'];
    $seboMaliyetCan = (bool)$ctx['seboMaliyetCan'];
    $createCan      = (bool)$ctx['createCan'];
    $csrf           = (string)$ctx['csrf'];
    $gun            = $ctx['gun'];
    $tarihSaat      = $ctx['tarihSaat'];
    $para           = $ctx['para'];
    $kg             = $ctx['kg'];
    $kz             = $ctx['kz'];
    $maliyetYokRozet = (string)$ctx['maliyetYokRozet'];
    $kurYokRozet    = (string)$ctx['kurYokRozet'];
    $kartAd         = $ctx['kartAd'];
    $doviz          = $ctx['doviz'];
    $no             = $ctx['no'];
    $ykBagla        = $ctx['ykBagla'];

    $eklenir = $taslakCan && $createCan;   // Ekle (F2) ve Yükleme seç penceresi
    if (isset($_GET['secim'])) im_yukleme_sec_yanit($pdo, $eklenir, $gun, $kg);

    $sekmeler = [];
    if ($faturaCan) $sekmeler['faturalar'] = 'Faturalar';
    if ($taslakCan) {
        $sekmeler['yuklemeler'] = 'Faturası kesilmemiş yüklemeler';
        $sekmeler['taslaklar']  = 'Taslaklar';
    }
    $sekme = isset($sekmeler[(string)($_GET['sekme'] ?? '')]) ? (string)$_GET['sekme'] : (string)array_key_first($sekmeler);
    $durum = sebo_fatura_durum($pdo);
    $taslakSay = $taslakCan ? (int)$pdo->query("SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE durum = 'taslak'")->fetchColumn() : 0;

    $export = in_array((string)($_GET['export'] ?? ''), ['csv', 'xlsx'], true) ? (string)$_GET['export'] : '';
    if ($export !== '' && !can('reports.export')) {
        forbidden();
    }

    $uid = (int)($authUser['id'] ?? 0);
    $anahtarMap = [
        'faturalar'  => 'ihracat_maliyet.tablo',
        'taslaklar'  => 'ihracat_maliyet.taslak',
        'yuklemeler' => 'ihracat_maliyet.yukleme',
    ];
    $lsMap = [
        'faturalar'  => 'asya.ihracat-maliyet.tablo.v1',
        'taslaklar'  => 'asya.ihracat-maliyet.taslak.v1',
        'yuklemeler' => 'asya.ihracat-maliyet.yukleme.v1',
    ];
    $tercihAnahtar = $anahtarMap[$sekme];
    $kolonlar = im_liste_kolonlar($sekme, $seboMaliyetCan);
    $mevcutKolon = array_keys($kolonlar);
    $hamTercih = kt_oku($pdo, $uid, $tercihAnahtar);
    $tabloDuzen = kt_tablo_duzen($mevcutKolon, $hamTercih);
    $varsayilanGen = [];
    foreach ($kolonlar as $ck => $meta) $varsayilanGen[$ck] = $meta[2];

    // Bul (Boşluk): ?k[sütun]=biçim:metin → süzgecin tüm sayfalarında arar; kartlar, sayfalama ve Excel de buna uyar.
    // Yalnız bu kullanıcıya basılan sütunlar aranır (maliyet yetkisi yoksa k[maliyet] / k[kz] yok sayılır).
    $bulSuz = pf_bul_coz($_GET['k'] ?? null, array_values(array_diff($mevcutKolon, ['islem'])));
    $bulParam = $bulSuz ? array_map(static fn(array $b): string => $b['mod'] . ':' . $b['metin'], $bulSuz) : null;
    $bulGizli = '';
    foreach ($bulParam ?? [] as $bk => $bv) $bulGizli .= '<input type="hidden" name="k[' . h($bk) . ']" value="' . h($bv) . '">';
    $bulAudit = $bulParam ? ['bul' => $bulParam] : [];
    $sayfaSay = 1;

    // Her sekme kendi verisini, export çıktısını, satır HTML'ini ve özet kartlarını hazırlar
    $uyarilar = [];
    $ekleHtml = $eklenir ? '<a href="' . h(im_url(['sekme' => 'yuklemeler'])) . '" id="imAddBtn" class="pf-tb pf-tb-ekle" data-yukleme-sec title="Yükleme seçip fatura aç (F2)">F2 - Ekle</a>' : '';
    // Seçili satırın işlemleri. "neden" doluysa düğme yalnız nedeni söyler; asıl kapı sebo_fatura_hazirla_kaydet.php'dedir.
    $silCan = $taslakCan && sfh_islem_can('delete');
    $islemKonf = ['sil' => null, 'duzelt' => false, 'cogalt' => false];
    $aktifCipler = [];
    $filtreBarHtml = '';
    $kartHtml = '';
    $kartSinif = 'im-bottom-5';
    $altMetinHtml = '';
    $dovizHtml = '';
    $dovizSay = 0;
    $canliOzet = [];
    $govde = '';
    $satirSay = 0;
    $toplamKayit = 0;
    $bosMetin = 'Bu süzgeçte kayıt yok.';
    $exportCsvUrl = '';
    $exportXlsxUrl = '';
    $varsayilanBulKolon = 'cari';

    // =========================================================================
    // 1) FATURASI KESİLMEMİŞ YÜKLEMELER
    // =========================================================================
    if ($sekme === 'yuklemeler') {
        $mDurum = sebo_maliyet_durum($pdo);
        if (!$mDurum['var']) {
            $uyarilar[] = '<b>Maliyet tanımları henüz SEBO\'dan gelmedi.</b> Ambalaj/palet reçeteleri, ortak maliyetler ve güncel fiyatlar köprü programı 1.7.0 ve üstüyle okunur; gelene dek fatura açılamaz.';
        } elseif ($mDurum['fiyat_durum'] === 'yordam_guvensiz') {
            $uyarilar[] = '<b>SEBO maliyet fiyatı okunamadı:</b> ' . h($mDurum['fiyat_neden']) . ' Hesaplanan fiyatı olmayan kalemler taslakta boş kalır; fiyatı kendiniz yazarsınız.';
        }
        $bas = im_tarih_param($_GET['bas'] ?? null);
        $bit = im_tarih_param($_GET['bit'] ?? null);
        if ($bas === '' && $bit === '' && !isset($_GET['bas'])) {
            $bas = sfh_yukleme_bas();
        }
        $ara = is_string($_GET['ara'] ?? null) ? mb_substr(trim($_GET['ara']), 0, 80) : '';
        $belge = im_belge_param($_GET['belge'] ?? null);
        if ($belge !== '') $uyarilar[] = 'Belge No ile aranıyor, tarih aralığı uygulanmadı.';
        $ykFiltre = ['bas' => $belge === '' ? $bas : '', 'bit' => $belge === '' ? $bit : '', 'ara' => $ara, 'belge_tam' => $belge];
        $liste = sfh_yukleme_adaylari($pdo, $ykFiltre);
        $c = sebo_palet_kart_cozum($pdo, $liste, im_yukleme_kart_alanlari());
        $ykKolon = im_yukleme_kolonlar();
        $ykParam = static fn(array $ek = []): array => array_merge(['sekme' => 'yuklemeler', 'bas' => $bas, 'bit' => $bit, 'ara' => $ara, 'belge' => $belge, 'k' => $bulParam], $ek);

        $limitUlasildi = count($liste) >= SFH_YUKLEME_LIMIT;
        if ($limitUlasildi) {
            $uyarilar[] = 'En çok ' . SFH_YUKLEME_LIMIT . ' yükleme listelenir (sınıra ulaşıldı). Daha eski kayıtlar için Boşluk ile arayın.';
        }

        // Satır faturayı açar (taslak varsa onu, yoksa yenisini); Belge No bağlantısı araç yüklemesine gider.
        $ykKayitHref = static function (int $ref): string {
            if (function_exists('sebo_ye_gorebilir') && sebo_ye_gorebilir()) return 'record_view.php?sebo=' . $ref;
            if (function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_yukleme_fisleri')) return 'sebo_yukleme_fisleri.php?ref=' . $ref;
            return '';
        };
        $acilir = $createCan && $mDurum['var'];

        $satirCiz = static function (array $liste) use ($kolonlar, $c, $gun, $kg, $kartAd, $csrf, $acilir, $ykKayitHref): string {
        ob_start();
        foreach ($liste as $r) {
            $refId = (int)$r['sebo_ref'];
            $tid = (int)($r['taslak_id'] ?? 0);
            $kayitHref = $ykKayitHref($refId);
            $taslakHref = $tid > 0 ? im_url(['taslak' => $tid]) : '';
            $href = $taslakHref !== '' ? $taslakHref : ($acilir ? '' : $kayitHref);
            $fatAc = $tid <= 0 && $acilir;
            $islemMetin = $tid > 0 ? 'Taslağı aç' : ($fatAc ? 'Fatura aç' : '');
            $islemHtml = $tid > 0
                ? '<a class="btn btn-sm im-satir-btn" href="' . h($taslakHref) . '">Taslağı aç</a>'
                : ($fatAc
                    ? '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form">' . $csrf . '<input type="hidden" name="islem" value="olustur">'
                        . '<input type="hidden" name="yukleme_ref" value="' . $refId . '"><button type="submit" class="btn btn-sm btn-primary im-satir-btn">Fatura aç</button></form>'
                    : '<span class="muted">—</span>');
            echo '<tr' . ($href !== '' || $fatAc ? ' class="row-link"' : '') . ' data-record-id="y' . $refId . '"'
                . ($href !== '' ? ' data-href="' . h($href) . '"' : '') . ($fatAc ? ' data-fatura-ac="' . $refId . '"' : '')
                . ' data-palet="' . h((string)(float)($r['palet'] ?? 0)) . '" data-safi="' . h((string)(float)($r['safi'] ?? 0)) . '">';
            foreach ($kolonlar as $k => [$et, $sayi]) {
                if ($k === 'islem') {
                    echo '<td class="pf-cell im-islem-td" data-col="islem" data-value="' . h($islemMetin) . '">' . $islemHtml . '</td>';
                    continue;
                }
                $v = im_yukleme_hucre($k, $r, $c);
                $metin = $k === 'tarih' ? $gun($v) : ($sayi && $k !== 'sebo_ref' && $k !== 'bek_ref' ? $kg($v) : (string)$v);
                $html = match ($k) {
                    'belge_no' => $kayitHref !== '' ? '<a class="row-link-a" href="' . h($kayitHref) . '" title="Araç yüklemesini aç"><b>' . h($metin) . '</b></a>' : '<b>' . h($metin) . '</b>',
                    'cari'     => $kartAd($c, 'cari', $r['cari_ref']),
                    'safi'     => '<b>' . h($metin) . '</b>',
                    default    => h($metin),
                };
                echo '<td class="pf-cell' . ($sayi ? ' pf-num' : '') . '" data-col="' . $k . '" data-value="' . h(im_hucre_deger($metin)) . '">' . $html . '</td>';
            }
            echo '</tr>';
        }
        return (string)ob_get_clean();
        };
        if ($bulSuz) {
            $uyan = im_bul_kimlikler($satirCiz($liste), $bulSuz, $kolonlar);
            $liste = array_values(array_filter($liste, static fn(array $r): bool => isset($uyan['y' . (int)$r['sebo_ref']])));
        }

        $topPalet = 0.0;
        $topSafi = 0.0;
        foreach ($liste as $r) {
            $topPalet += (float)($r['palet'] ?? 0);
            $topSafi += (float)($r['safi'] ?? 0);
        }

        if ($export !== '') {
            $expBas = array_merge(array_column($ykKolon, 0), ['Durum']);
            $expTip = array_merge(array_column($ykKolon, 3), ['metin']);
            $expTopla = array_merge(array_column($ykKolon, 4), [false]);
            $expSatir = [];
            foreach ($liste as $r) {
                $tid = (int)($r['taslak_id'] ?? 0);
                $satir = array_map(static fn(string $k) => im_yukleme_hucre($k, $r, $c), array_keys($ykKolon));
                $satir[] = $tid > 0 ? 'Taslak var (#' . $tid . ')' : 'Fatura açılabilir';
                $expSatir[] = $satir;
            }
            export_audit('ihracat_maliyet', 'ihracat_yuklemeler', $export, count($expSatir), $ykFiltre + $bulAudit);
            $dosya = 'ihracat_yuklemeler_' . date('Y-m-d');
            if ($export === 'csv') {
                im_csv_gonder($dosya, $expBas, $expTip, $expSatir);
            }
            $csvUrl = im_url($ykParam(['export' => 'csv']));
            $sut = [];
            foreach ($expBas as $i => $bAd) {
                $sut[] = ['baslik' => $bAd, 'tip' => $expTip[$i]] + ($expTopla[$i] ? ['topla' => true] : []);
            }
            xlsx_indir($dosya . '.xlsx', [[
                'ad'       => 'Yüklemeler',
                'baslik'   => 'Asya Fresh — Faturası Kesilmemiş Yüklemeler',
                'aciklama' => trim(($bas !== '' ? 'Başlangıç: ' . $gun($bas) : '') . ($bit !== '' ? ' · Bitiş: ' . $gun($bit) : '') . ($ara !== '' ? ' · Ara: ' . $ara : '') . ($belge !== '' ? ' · Belge No: ' . $belge : '') . ' · ' . count($expSatir) . ' yükleme', ' ·'),
                'bilgi'    => [
                    ['Yükleme', count($expSatir), 'tamsayi'],
                    ['Palet', $topPalet, 'kg'],
                    ['Net KG', $topSafi, 'kg'],
                ],
                'sutunlar' => $sut,
                'satirlar' => $expSatir,
                'toplam'   => true,
            ]], $csvUrl);
        }

        $satirSay = count($liste);
        $toplamKayit = $satirSay;
        $bosMetin = 'Bu süzgeçte faturası kesilmemiş araç yüklemesi yok.';
        $exportCsvUrl = im_url($ykParam(['export' => 'csv']));
        $exportXlsxUrl = im_url($ykParam(['export' => 'xlsx']));

        $govde = $satirCiz($liste);

        $canliOzet = [
            'sekme' => 'yuklemeler',
            'yukleme' => $satirSay,
            'palet' => $topPalet,
            'safi' => $topSafi,
            'limit_ulasildi' => $limitUlasildi,
        ];
        $kartSinif = 'im-bottom-3';
        $kartHtml = '<div class="pf-kart"><i aria-hidden="true">▤</i><div><span><em class="pf-u">Yükleme</em><em class="pf-k">YÜK.</em></span><strong data-sum="yukleme">' . $satirSay . '</strong></div></div>'
            . '<div class="pf-kart"><i aria-hidden="true">▥</i><div><span><em class="pf-u">Palet</em><em class="pf-k">PALET</em></span><strong data-sum="palet">' . h($kg($topPalet)) . '</strong></div></div>'
            . '<div class="pf-kart"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">Net KG</em><em class="pf-k">NET KG</em></span><strong data-sum="safi">' . h($kg($topSafi)) . '</strong></div></div>';

        // Üst çubuk palet fişindeki gibi: yalnız başlangıç tarihi. Bağlantıdan gelen ?bit= / ?ara= etikette durur, tarih değişince düşmez.
        if ($bit !== '') $aktifCipler[] = ['etiket' => 'Bitiş: ' . $gun($bit), 'url' => im_url($ykParam(['bit' => null]))];
        if ($ara !== '') $aktifCipler[] = ['etiket' => 'Ara: ' . $ara, 'url' => im_url($ykParam(['ara' => null]))];
        if ($belge !== '') $aktifCipler[] = ['etiket' => 'Belge No: ' . $belge, 'url' => im_url($ykParam(['belge' => null]))];
        foreach (['bit' => $bit, 'ara' => $ara] as $gk => $gv) {
            if ($gv !== '') $bulGizli .= '<input type="hidden" name="' . $gk . '" value="' . h($gv) . '">';
        }

        $filtreBarHtml = '<input type="hidden" name="sekme" value="yuklemeler">' . $bulGizli
            . '<label class="pf-f-alan">Başlangıç Tarihi <input type="date" name="bas" value="' . h($bas) . '" required data-im-oto></label>'
            . im_belge_kutusu($belge);
        $duzeltEtiket = $eklenir ? 'Fatura aç' : 'Aç';

    // =========================================================================
    // 2) TASLAKLAR
    // =========================================================================
    } elseif ($sekme === 'taslaklar') {
        $ara = is_string($_GET['ara'] ?? null) ? mb_substr(trim($_GET['ara']), 0, 80) : '';
        $durumSec = in_array((string)($_GET['durum'] ?? ''), ['taslak', 'duzeltme', 'degisti', 'kesildi', 'yok'], true) ? (string)$_GET['durum'] : '';
        $belge = im_belge_param($_GET['belge'] ?? null);
        $tFiltre = ['ara' => $ara, 'durum' => $durumSec, 'belge' => $belge];
        $tParam = static fn(array $ek = []): array => array_merge(['sekme' => 'taslaklar', 'ara' => $ara, 'durum' => $durumSec, 'belge' => $belge, 'k' => $bulParam], $ek);
        $liste = sfh_taslak_liste($pdo, $tFiltre);
        $c = sebo_palet_kart_cozum($pdo, $liste, [['cari', 'cari_ref']]);

        $limitUlasildi = count($liste) >= SFH_TASLAK_LIMIT;
        if ($limitUlasildi) {
            $uyarilar[] = 'En çok ' . SFH_TASLAK_LIMIT . ' taslak listelenir (sınıra ulaşıldı). Daha fazlası için arayın ya da durum seçin.';
        }

        $topNet = 0.0;
        $topMal = 0.0;
        $topKz = 0.0;
        $topKzSay = 0;
        $topKurYok = 0;
        $topFiyatYok = 0;
        $topMalYok = 0;
        $kzDurumEtiket = ['kur_yok' => 'kur yok', 'fiyat_yok' => 'fiyat yok', 'maliyet_yok' => 'maliyet yok'];
        $satirVeri = [];
        foreach ($liste as $r) {
            $kdvBilgi = im_taslak_kdv($pdo, $r);
            $tTop = im_taslak_toplam($r, null, $kdvBilgi['oran']);
            $karT = $tTop['kz'];
            $kzDurum = (string)($tTop['kz_durum'] ?? ($karT === null ? 'kur_yok' : 'var'));
            $eksikMalSay = (int)($r['eksik_maliyet'] ?? 0);
            $dv = (string)$r['dov_kodu'];
            $duz = (int)($r['sebo_ref'] ?? 0) > 0;
            $ykler = $r['yuklemeler'] ?? [] ?: [['yukleme_ref' => $r['yukleme_ref'], 'yukleme_hash' => $r['yukleme_hash'], 'belge_no' => $r['yk_belge_no'], 'plaka' => $r['yk_plaka'],
                'ozet_hash' => $r['yk_hash'], 'silindi' => $r['yk_silindi'], 'iptal' => $r['yk_iptal'], 'ftr_ref' => $r['yk_ftr_ref'] ?? null]];
            $ykBiri = static fn(callable $k): bool => (bool)array_filter($ykler, $k);
            if ($ykBiri(static fn(array $y): bool => $y['belge_no'] === null || (int)$y['silindi'] === 1 || (int)$y['iptal'] === 1)) {
                $durumMetin = 'Yükleme yok / iptal';
                $durumRozet = '<span class="sebo-rozet sebo-yok">Yükleme yok / iptal</span>';
            } elseif ($duz) {
                $durumMetin = 'Düzeltme';
                $durumRozet = '<span class="sebo-rozet sfh-elle">Düzeltme</span>';
            } elseif ($ykBiri(static fn(array $y): bool => (int)($y['ftr_ref'] ?? 0) > 0)) {
                $durumMetin = 'Faturası kesildi';
                $durumRozet = '<span class="sebo-rozet sebo-cevrimici">Faturası kesildi</span>';
            } elseif ($ykBiri(static fn(array $y): bool => (string)$y['ozet_hash'] !== (string)$y['yukleme_hash'])) {
                $durumMetin = 'Yükleme değişti';
                $durumRozet = '<span class="sebo-rozet sebo-gecikmeli">Yükleme değişti</span>';
            } else {
                $durumMetin = 'Taslak';
                $durumRozet = '<span class="sebo-rozet">Taslak</span>';
            }
            $ykMetin = implode(' + ', array_map(static fn(array $y): string => trim((string)($y['belge_no'] ?? ('ref ' . (int)$y['yukleme_ref'])) . ((string)($y['plaka'] ?? '') !== '' ? ' · ' . (string)$y['plaka'] : '')), $ykler));
            $satirVeri[] = [
                'r' => $r, 'tTop' => $tTop, 'karT' => $karT, 'kzDurum' => $kzDurum, 'eksikMalSay' => $eksikMalSay,
                'dv' => $dv, 'durumMetin' => $durumMetin, 'durumRozet' => $durumRozet, 'ykMetin' => $ykMetin,
            ];
        }
        $satirCiz = static function (array $satirVeri) use ($c, $gun, $kg, $para, $kz, $kartAd, $kzDurumEtiket): string {
        ob_start();
        foreach ($satirVeri as $sv) {
            $r = $sv['r'];
            $tid = (int)$r['id'];
            $u = im_url(['taslak' => $tid]);
            $cariMetin = im_kart_metin($c, 'cari', $r['cari_ref']);
            $eksikRozet = $sv['eksikMalSay'] > 0
                ? ' <span class="sebo-rozet sebo-gecikmeli" title="' . $sv['eksikMalSay'] . ' maliyet kaleminin fiyatı girilmemiş">eksik fiyat</span>' : '';
            $tutarMetin = trim($para($r['tutar']) . ' ' . $sv['dv']);
            $kzMetin = $sv['karT'] === null ? ($kzDurumEtiket[$sv['kzDurum']] ?? 'kur yok') : $para($sv['karT']);
            echo '<tr class="row-link" data-record-id="t' . $tid . '" data-href="' . h($u) . '"'
                . ' data-net="' . h((string)(float)($r['net'] ?? 0)) . '"'
                . ' data-mal="' . h((string)round((float)($r['maliyet_tutar'] ?? 0), 2)) . '"'
                . ' data-kz="' . ($sv['karT'] === null ? '' : h((string)$sv['karT'])) . '"'
                . ' data-kz-durum="' . h($sv['kzDurum']) . '"'
                . ' data-kur-yok="' . ($sv['kzDurum'] === 'kur_yok' ? '1' : '0') . '">'
                . '<td class="pf-cell" data-col="tarih" data-value="' . h(im_hucre_deger($gun($r['tarih']))) . '">' . h($gun($r['tarih'])) . '</td>'
                . '<td class="pf-cell" data-col="yukleme" data-value="' . h($sv['ykMetin'] . ' #' . $tid) . '"><a class="row-link-a" href="' . h($u) . '"><b>' . h($sv['ykMetin']) . '</b></a> <small class="im-taslak-no">#' . $tid . '</small></td>'
                . '<td class="pf-cell" data-col="cari" data-value="' . h($cariMetin) . '">' . $kartAd($c, 'cari', $r['cari_ref']) . '</td>'
                . '<td class="pf-cell pf-num" data-col="net" data-value="' . h(im_hucre_deger($kg($r['net']))) . '"><b>' . h($kg($r['net'])) . '</b></td>'
                . '<td class="pf-cell pf-num" data-col="tutar" data-value="' . h($tutarMetin) . '">' . h($tutarMetin) . '</td>'
                . '<td class="pf-cell pf-num" data-col="maliyet" data-value="' . h(im_hucre_deger($para($r['maliyet_tutar']))) . '">' . h($para($r['maliyet_tutar'])) . '</td>'
                . '<td class="pf-cell pf-num" data-col="kz" data-value="' . h($kzMetin) . '">' . $kz($sv['karT'], $sv['kzDurum']) . $eksikRozet . '</td>'
                . '<td class="pf-cell" data-col="durum" data-value="' . h($sv['durumMetin']) . '">' . $sv['durumRozet'] . '</td>'
                . '</tr>';
        }
        return (string)ob_get_clean();
        };
        if ($bulSuz) {
            $uyan = im_bul_kimlikler($satirCiz($satirVeri), $bulSuz, $kolonlar);
            $satirVeri = array_values(array_filter($satirVeri, static fn(array $sv): bool => isset($uyan['t' . (int)$sv['r']['id']])));
        }
        foreach ($satirVeri as ['r' => $r, 'karT' => $karT, 'kzDurum' => $kzDurum]) {
            $topNet += (float)($r['net'] ?? 0);
            $topMal += (float)($r['maliyet_tutar'] ?? 0);
            if ($karT !== null) {
                $topKz += $karT;
                $topKzSay++;
            } elseif ($kzDurum === 'fiyat_yok') {
                $topFiyatYok++;
            } elseif ($kzDurum === 'maliyet_yok') {
                $topMalYok++;
            } else {
                $topKurYok++;
            }
        }
        $topMal = round($topMal, 2);
        $topKz = round($topKz, 2);

        if ($export !== '') {
            $expBas = ['Tarih', 'Taslak #', 'Araç yüklemesi', 'Cari', 'Fatura KG', 'Tutar', 'Döviz', 'Maliyet (TL)', 'K/Z (TL)', 'Durum'];
            $expTip = ['tarih', 'tamsayi', 'metin', 'metin', 'kg', 'tutar', 'metin', 'tutar', 'tutar', 'metin'];
            $expTopla = [false, false, false, false, true, false, false, true, true, false];
            $expSatir = [];
            foreach ($satirVeri as $sv) {
                $r = $sv['r'];
                $dNot = $sv['durumMetin'];
                if ($sv['karT'] === null) $dNot .= ' · ' . ($kzDurumEtiket[$sv['kzDurum']] ?? 'kur yok');
                if ($sv['eksikMalSay'] > 0) $dNot .= ' · eksik fiyat';
                $expSatir[] = [
                    (string)($r['tarih'] ?? ''),
                    (int)$r['id'],
                    $sv['ykMetin'],
                    im_kart_metin($c, 'cari', $r['cari_ref']),
                    $r['net'] === null ? null : (float)$r['net'],
                    $r['tutar'] === null ? null : (float)$r['tutar'],
                    $sv['dv'],
                    $r['maliyet_tutar'] === null ? null : round((float)$r['maliyet_tutar'], 2),
                    $sv['karT'],
                    $dNot,
                ];
            }
            export_audit('ihracat_maliyet', 'ihracat_taslaklar', $export, count($expSatir), $tFiltre + $bulAudit);
            $dosya = 'ihracat_taslaklar_' . date('Y-m-d');
            if ($export === 'csv') {
                im_csv_gonder($dosya, $expBas, $expTip, $expSatir);
            }
            $csvUrl = im_url($tParam(['export' => 'csv']));
            $sut = [];
            foreach ($expBas as $i => $bAd) {
                $sut[] = ['baslik' => $bAd, 'tip' => $expTip[$i]] + ($expTopla[$i] ? ['topla' => true] : []);
            }
            xlsx_indir($dosya . '.xlsx', [[
                'ad'       => 'Taslaklar',
                'baslik'   => 'Asya Fresh — İhracat Fatura Taslakları',
                'aciklama' => trim(($ara !== '' ? 'Ara: ' . $ara : '') . ($belge !== '' ? ' · Belge No: ' . $belge : '') . ($durumSec !== '' ? ' · Durum: ' . $durumSec : '') . ' · ' . count($expSatir) . ' taslak', ' ·'),
                'bilgi'    => [
                    ['Taslak', count($expSatir), 'tamsayi'],
                    ['Fatura KG', $topNet, 'kg'],
                    ['Maliyet (TL)', $topMal, 'tutar'],
                    ['K/Z (TL)', $topKzSay > 0 ? $topKz : null, 'tutar'],
                ],
                'sutunlar' => $sut,
                'satirlar' => $expSatir,
                'toplam'   => true,
            ]], $csvUrl);
        }

        $satirSay = count($satirVeri);
        $toplamKayit = $satirSay;
        $bosMetin = $ara !== '' || $belge !== '' || $durumSec !== '' || $bulSuz
            ? 'Bu süzgeçte taslak yok.'
            : 'Bekleyen taslak yok. Yeni fatura için “Faturası kesilmemiş yüklemeler” sekmesinden “Fatura aç”a, kesilmiş bir faturayı düzeltmek için üst çubukta “Düzelt”e basın.';
        $exportCsvUrl = im_url($tParam(['export' => 'csv']));
        $exportXlsxUrl = im_url($tParam(['export' => 'xlsx']));

        $govde = $satirCiz($satirVeri);

        $canliOzet = [
            'sekme' => 'taslaklar',
            'taslak' => $satirSay,
            'net' => $topNet,
            'maliyet' => $topMal,
            'kz' => $topKzSay > 0 ? $topKz : null,
            'kur_yok' => $topKurYok,
            'fiyat_yok' => $topFiyatYok,
            'maliyet_yok' => $topMalYok,
            'limit_ulasildi' => $limitUlasildi,
        ];
        $kartSinif = 'im-bottom-4';
        $kartHtml = '<div class="pf-kart"><i aria-hidden="true">▤</i><div><span><em class="pf-u">Taslak</em><em class="pf-k">TASLAK</em></span><strong data-sum="taslak">' . $satirSay . '</strong></div></div>'
            . '<div class="pf-kart"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">Fatura KG</em><em class="pf-k">KG</em></span><strong data-sum="net">' . h($kg($topNet)) . '</strong></div></div>'
            . '<div class="pf-kart"><i aria-hidden="true">₺</i><div><span><em class="pf-u">Maliyet (TL)</em><em class="pf-k">MALİYET</em></span><strong data-sum="maliyet">' . h($para($topMal)) . '</strong></div></div>'
            . '<div class="pf-kart"><i aria-hidden="true">±</i><div><span><em class="pf-u">K/Z (TL)</em><em class="pf-k">K/Z</em></span><strong data-sum="kz">' . ($topKzSay > 0 ? $kz($topKz, 'var') : '<span class="muted">—</span>') . '</strong></div></div>';
        $disiParca = [];
        if ($topKurYok > 0) $disiParca[] = 'kuru girilmemiş ' . $topKurYok;
        if ($topFiyatYok > 0) $disiParca[] = 'satış fiyatı boş ' . $topFiyatYok;
        if ($topMalYok > 0) $disiParca[] = 'maliyeti olmayan ' . $topMalYok;
        if ($disiParca) {
            $notMetin = implode(', ', $disiParca) . ' taslak K/Z toplamına girmedi.';
            $notMetin = mb_strtoupper(mb_substr($notMetin, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($notMetin, 1, null, 'UTF-8');
            $altMetinHtml = '<span class="im-foot-not" id="imKzNot">' . h($notMetin) . '</span>';
        } else {
            $altMetinHtml = '<span class="im-foot-not" id="imKzNot" hidden></span>';
        }

        $durumAdlari = ['taslak' => 'Taslak', 'duzeltme' => 'Düzeltme', 'degisti' => 'Yükleme değişti', 'kesildi' => 'Faturası kesildi', 'yok' => 'Yükleme yok / iptal'];
        if ($ara !== '') $aktifCipler[] = ['etiket' => 'Ara: ' . $ara, 'url' => im_url($tParam(['ara' => null]))];
        if ($belge !== '') $aktifCipler[] = ['etiket' => 'Belge No: ' . $belge, 'url' => im_url($tParam(['belge' => null]))];
        if ($durumSec !== '') $aktifCipler[] = ['etiket' => 'Durum: ' . ($durumAdlari[$durumSec] ?? $durumSec), 'url' => im_url($tParam(['durum' => null]))];

        $filtreBarHtml = '<input type="hidden" name="sekme" value="taslaklar">' . $bulGizli . ($durumSec !== '' ? '<input type="hidden" name="durum" value="' . h($durumSec) . '">' : '')
            . ($ara !== '' ? '<input type="hidden" name="ara" value="' . h($ara) . '">' : '')
            . im_belge_kutusu($belge);
        $duzeltEtiket = $taslakCan && sfh_islem_can('edit') ? 'Düzelt' : 'Aç';
        if ($silCan) $islemKonf['sil'] = ['islem' => 'sil', 'neden' => ''];

    // =========================================================================
    // 3) FATURALAR (varsayılan)
    // =========================================================================
    } else {
        if (!$faturaCan) { forbidden(); }
        $f = sebo_fatura_suzgec($_GET);
        if ($durum['gunce'] === null) {
            $uyarilar[] = 'Köprü programı henüz ihracat faturalarını okumadı. İlk tam okuma, köprü 1.6.0 ya da üstü çalıştığında kendiliğinden yapılır.';
        }
        $numaraEtiket = $f['belge'] !== '' && $f['fatura'] !== '' ? 'Belge No ve Fatura No'
            : ($f['belge'] !== '' ? 'Belge No' : ($f['fatura'] !== '' ? 'Fatura No' : ''));
        if ($numaraEtiket !== '') {
            $uyarilar[] = h($numaraEtiket) . ' ile aranıyor, tarih aralığı uygulanmadı.';
        } elseif ($f['ara'] !== '' && ctype_digit($f['ara'])) {
            $uyarilar[] = 'Sayısal arama: Belge No / Fatura No tam eşleşmesinde tarih aralığı uygulanmadı.';
        }

        $qParam = static fn(array $ek = []): array => array_merge([
            'bas'        => $f['bas'],
            'bit'        => $f['bit'],
            'ara'        => $f['ara'],
            'belge'      => $f['belge'],
            'fatura'     => $f['fatura'],
            'cari'       => $f['cari'],
            'takip'      => $f['takip'],
            'doviz'      => $f['doviz'],
            'maliyetsiz' => $f['maliyetsiz'] ? 1 : null,
            'silinen'    => $f['silinen'] ? 1 : null,
            'k'          => $bulParam,
        ], $ek);

        $satirCiz = static function (array $satirlar, array $c) use ($gun, $kg, $para, $kz, $no, $doviz, $kartAd, $seboMaliyetCan, $maliyetYokRozet, $kurYokRozet): string {
        ob_start();
        foreach ($satirlar as $r) {
            $refId = (int)$r['sebo_ref'];
            $u = im_url(['ref' => $refId]);
            $iptalMi = (int)$r['iptal'] === 1;
            $silindiMi = (int)$r['silindi'] === 1;
            $etkinMi = !$iptalMi && !$silindiMi;
            $sinif = trim('row-link' . ($silindiMi ? ' sebo-silindi' : '') . ($iptalMi ? ' sebo-iptal' : ''));
            $cariMetin = im_kart_metin($c, 'cari', $r['cari_ref']);
            $cikis = trim((string)$r['cikis_yeri'] . ' → ' . (string)$r['teslim_yeri'], ' →');
            $dvKod = $doviz($r);
            $kurYokMu = sebo_fatura_kur_yok($r);
            $tlVal = $kurYokMu ? null : sebo_fatura_tl_tutar($r);
            $tlMetin = $kurYokMu ? 'kur yok' : $para($tlVal);

            // Yetki sınırı: maliyet ve K/Z nitelikleri YALNIZ $seboMaliyetCan varsa basılır
            $malData = '';
            $malHucreler = '';
            if ($seboMaliyetCan) {
                $malYokMu = im_maliyet_yok($r);
                $kzDurum = im_kz_durum($r);
                $kzVal = im_kz($r);
                $malVal = round((float)($r['maliyet_tutar'] ?? 0), 2);
                $malMetin = $malYokMu ? 'maliyet yok' : $para($malVal);
                $kzMetin = $kzVal === null ? ($kzDurum === 'maliyet_yok' ? 'maliyet yok' : 'kur yok') : $para($kzVal);
                $malData = ' data-mal-yok="' . ($malYokMu ? '1' : '0') . '"'
                    . ' data-mal="' . h((string)$malVal) . '"'
                    . ' data-kz-durum="' . h($kzDurum) . '"'
                    . ' data-kz="' . ($kzVal === null ? '' : h((string)$kzVal)) . '"';
                $malHucreler = '<td class="pf-cell pf-num" data-col="maliyet" data-value="' . h($malMetin) . '">' . ($malYokMu ? $maliyetYokRozet : h($para($malVal))) . '</td>'
                    . '<td class="pf-cell pf-num" data-col="kz" data-value="' . h($kzMetin) . '">' . $kz($kzVal, $kzDurum) . '</td>';
            }

            echo '<tr class="' . h($sinif) . '" data-record-id="f' . $refId . '" data-href="' . h($u) . '"'
                . ' data-etkin="' . ($etkinMi ? '1' : '0') . '"'
                . ' data-net="' . h((string)(float)($r['net'] ?? 0)) . '"'
                . ' data-kur-yok="' . ($kurYokMu ? '1' : '0') . '"'
                . ' data-tl="' . ($tlVal === null ? '' : h((string)$tlVal)) . '"'
                . $malData . '>'
                . '<td class="pf-cell" data-col="tarih" data-value="' . h(im_hucre_deger($gun($r['tarih']))) . '">' . h($gun($r['tarih'])) . '</td>'
                . '<td class="pf-cell pf-num" data-col="belge_no" data-value="' . h((string)($r['belge_no'] ?? '')) . '"><a class="row-link-a" href="' . h($u) . '"><b>' . h((string)($r['belge_no'] ?? '')) . '</b></a>'
                . ($iptalMi ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '') . ($silindiMi ? ' <span class="sebo-rozet sebo-gecikmeli">silindi</span>' : '') . '</td>'
                . '<td class="pf-cell" data-col="cari" data-value="' . h($cariMetin) . '">' . $kartAd($c, 'cari', $r['cari_ref']) . '</td>'
                . '<td class="pf-cell pf-num" data-col="fatura_no" data-value="' . h($no($r['fatura_no'])) . '">' . h($no($r['fatura_no'])) . '</td>'
                . '<td class="pf-cell pf-num" data-col="net" data-value="' . h(im_hucre_deger($kg($r['net']))) . '"><b>' . h($kg($r['net'])) . '</b></td>'
                . '<td class="pf-cell pf-num" data-col="tutar" data-value="' . h(im_hucre_deger($para($r['tutar']))) . '">' . h($para($r['tutar'])) . '</td>'
                . '<td class="pf-cell" data-col="doviz" data-value="' . h($dvKod) . '">' . h($dvKod) . '</td>'
                . '<td class="pf-cell pf-num" data-col="tl_tutar" data-value="' . h($tlMetin) . '">' . ($kurYokMu ? $kurYokRozet : h($para($tlVal))) . '</td>'
                . $malHucreler
                . '<td class="pf-cell pf-num" data-col="masraf" data-value="' . h((float)($r['masraf_tutar'] ?? 0) != 0.0 ? $para($r['masraf_tutar']) : '') . '">' . ((float)($r['masraf_tutar'] ?? 0) != 0.0 ? h($para($r['masraf_tutar'])) : '') . '</td>'
                . '<td class="pf-cell pf-num" data-col="net_tutar" data-value="' . h($r['net_tutar'] === null ? '' : $para($r['net_tutar'])) . '">' . ($r['net_tutar'] === null ? '' : h($para($r['net_tutar']))) . '</td>'
                . '<td class="pf-cell pf-num" data-col="palet" data-value="' . h(im_hucre_deger($kg($r['palet']))) . '">' . h($kg($r['palet'])) . '</td>'
                . '<td class="pf-cell pf-num" data-col="adet" data-value="' . h(im_hucre_deger($kg($r['adet']))) . '">' . h($kg($r['adet'])) . '</td>'
                . '<td class="pf-cell pf-num" data-col="fire" data-value="' . h(im_hucre_deger($kg($r['fire']))) . '">' . h($kg($r['fire'])) . '</td>'
                . '<td class="pf-cell" data-col="takip_no" data-value="' . h((string)$r['takip_no']) . '">' . h((string)$r['takip_no']) . '</td>'
                . '<td class="pf-cell" data-col="plaka" data-value="' . h($r['yk_plaka']) . '">' . h($r['yk_plaka']) . '</td>'
                . '<td class="pf-cell" data-col="parti_no" data-value="' . h($r['yk_parti']) . '">' . h($r['yk_parti']) . '</td>'
                . '<td class="pf-cell" data-col="gonderici" data-value="' . h((string)$r['gonderici']) . '">' . h((string)$r['gonderici']) . '</td>'
                . '<td class="pf-cell" data-col="cikis_teslim" data-value="' . h($cikis) . '">' . h($cikis) . '</td>'
                . '<td class="pf-cell pf-num" data-col="avans" data-value="' . h((float)($r['avans'] ?? 0) != 0.0 ? $para($r['avans']) : '') . '">' . ((float)($r['avans'] ?? 0) != 0.0 ? h($para($r['avans'])) : '') . '</td>'
                . '<td class="pf-cell" data-col="aciklama" data-value="' . h((string)$r['aciklama']) . '">' . h((string)$r['aciklama']) . '</td>'
                . '<td class="pf-cell pf-num" data-col="sebo_ref" data-value="' . $refId . '">' . $refId . '</td>'
                . '</tr>';
        }
        return (string)ob_get_clean();
        };
        if ($bulSuz) {
            // Aranacak küme = üst süzgecin tamamı; uyan kayıtlar kimlikle geri verilir → sayı, toplam, sayfa ve Excel aynı kümeden
            $lb = sebo_fatura_liste($pdo, $f, 0);
            $lb['satirlar'] = sebo_fatura_yukleme_bilgi($pdo, $lb['satirlar']);
            $uyan = im_bul_kimlikler($satirCiz($lb['satirlar'], sebo_palet_kart_cozum($pdo, $lb['satirlar'], [['cari', 'cari_ref']])), $bulSuz, $kolonlar);
            $f['refler'] = array_map(static fn(string $id): int => (int)substr($id, 1), array_map('strval', array_keys($uyan)));
            unset($lb, $uyan);
        }

        // Excel aktarımı: süzgecin TAMAMI ($limit = 0), yalnız ekrandaki sayfa değil
        if ($export !== '') {
            $le = sebo_fatura_liste($pdo, $f, 0);
            $le['satirlar'] = sebo_fatura_yukleme_bilgi($pdo, $le['satirlar']);
            $te = $le['toplam'];
            $ce = sebo_palet_kart_cozum($pdo, $le['satirlar'], [['cari', 'cari_ref']]);

            $expBas = ['Tarih', 'Belge No', 'Cari', 'Fatura No', 'Fatura KG', 'Tutar', 'Döviz', 'Tutar (TL)'];
            $expTip = ['tarih', 'metin', 'metin', 'metin', 'kg', 'tutar', 'metin', 'tutar'];
            $expTopla = [false, false, false, false, true, false, false, true];
            if ($seboMaliyetCan) {
                array_push($expBas, 'Maliyet (TL)', 'K/Z (TL)');
                array_push($expTip, 'tutar', 'tutar');
                array_push($expTopla, true, true);
            }
            array_push($expBas, 'Masraf', 'Net tutar', 'Palet', 'Adet', 'Fire', 'Takip No', 'Plaka / Dorse', 'Parti No', 'Gönderici', 'Çıkış / Teslim', 'Avans', 'Açıklama', 'Ref', 'Durum');
            array_push($expTip, 'tutar', 'tutar', 'kg', 'kg', 'kg', 'metin', 'metin', 'metin', 'metin', 'metin', 'tutar', 'metin', 'tamsayi', 'metin');
            array_push($expTopla, false, false, true, true, true, false, false, false, false, false, false, false, false, false);

            $expSatir = [];
            foreach ($le['satirlar'] as $r) {
                $kurYokMu = sebo_fatura_kur_yok($r);
                $iptalMi = (int)$r['iptal'] === 1;
                $silindiMi = (int)$r['silindi'] === 1;
                $durumlar = [];
                if ($iptalMi) $durumlar[] = 'İptal';
                if ($silindiMi) $durumlar[] = 'Silindi';
                if (!$iptalMi && !$silindiMi) {
                    if ($kurYokMu) $durumlar[] = 'kur yok';
                    if ($seboMaliyetCan && im_maliyet_yok($r)) $durumlar[] = 'maliyet yok';
                }
                $tlVal = $kurYokMu ? null : sebo_fatura_tl_tutar($r);
                $cikis = trim((string)$r['cikis_yeri'] . ' → ' . (string)$r['teslim_yeri'], ' →');
                $satir = [
                    (string)($r['tarih'] ?? ''),
                    (string)($r['belge_no'] ?? ''),
                    im_kart_metin($ce, 'cari', $r['cari_ref']),
                    $no($r['fatura_no']),
                    $r['net'] === null ? null : (float)$r['net'],
                    $r['tutar'] === null ? null : round((float)$r['tutar'], 2),
                    $doviz($r),
                    $tlVal,
                ];
                if ($seboMaliyetCan) {
                    $malYokMu = im_maliyet_yok($r);
                    $satir[] = $malYokMu ? null : round((float)$r['maliyet_tutar'], 2);
                    $satir[] = im_kz($r);
                }
                array_push($satir,
                    $r['masraf_tutar'] === null ? null : round((float)$r['masraf_tutar'], 2),
                    $r['net_tutar'] === null ? null : round((float)$r['net_tutar'], 2),
                    $r['palet'] === null ? null : (float)$r['palet'],
                    $r['adet'] === null ? null : (float)$r['adet'],
                    $r['fire'] === null ? null : (float)$r['fire'],
                    (string)$r['takip_no'],
                    $r['yk_plaka'],
                    $r['yk_parti'],
                    (string)$r['gonderici'],
                    $cikis,
                    (float)($r['avans'] ?? 0) != 0.0 ? round((float)$r['avans'], 2) : null,
                    (string)$r['aciklama'],
                    (int)$r['sebo_ref'],
                    implode(', ', $durumlar)
                );
                $expSatir[] = $satir;
            }
            $auditFiltre = array_filter([
                'bas' => $f['bas'], 'bit' => $f['bit'], 'ara' => $f['ara'], 'belge' => $f['belge'], 'fatura' => $f['fatura'],
                'cari' => $f['cari'], 'takip' => $f['takip'], 'doviz' => $f['doviz'],
                'maliyetsiz' => $seboMaliyetCan && $f['maliyetsiz'] ? 1 : '', 'silinen' => $f['silinen'] ? 1 : '',
            ] + $bulAudit, static fn($v): bool => $v !== '');
            export_audit('ihracat_maliyet', 'ihracat_faturalar', $export, count($expSatir), $auditFiltre);
            $dosya = 'ihracat_faturalar_' . date('Y-m-d');
            if ($export === 'csv') {
                im_csv_gonder($dosya, $expBas, $expTip, $expSatir);
            }
            $csvUrl = im_url($qParam(['export' => 'csv']));
            $sut = [];
            foreach ($expBas as $i => $bAd) {
                $sut[] = ['baslik' => $bAd, 'tip' => $expTip[$i]] + ($expTopla[$i] ? ['topla' => true] : []);
            }
            $bilgi = [
                ['Fatura', (int)$te['fatura'], 'tamsayi'],
                ['Fatura KG', (float)$te['net'], 'kg'],
                ['Tutar (TL)', (float)$te['tl_tutar'], 'tutar'],
            ];
            if ($seboMaliyetCan) {
                $bilgi[] = ['Maliyet (TL)', (float)$te['kz_maliyet'], 'tutar'];
                $bilgi[] = ['K/Z (TL)', (float)$te['kz'], 'tutar'];
            }
            xlsx_indir($dosya . '.xlsx', [[
                'ad'       => 'Faturalar',
                'baslik'   => 'Asya Fresh — İhracat Faturaları',
                'aciklama' => trim(($f['bas'] !== '' ? 'Başlangıç: ' . $gun($f['bas']) : '') . ($f['bit'] !== '' ? ' · Bitiş: ' . $gun($f['bit']) : '') . ($f['ara'] !== '' ? ' · Ara: ' . $f['ara'] : '') . ' · ' . count($expSatir) . ' satır', ' ·'),
                'bilgi'    => $bilgi,
                'sutunlar' => $sut,
                'satirlar' => $expSatir,
                'toplam'   => true,
            ]], $csvUrl);
        }

        $tumu = ($_GET['tum'] ?? '') === '1';   // Yazdır: süzgecin bütün sayfaları tek listede
        if ($tumu) $f['sayfa'] = 1;
        $l = sebo_fatura_liste($pdo, $f, $tumu ? 0 : null);
        $l['satirlar'] = sebo_fatura_yukleme_bilgi($pdo, $l['satirlar']);
        $t = $l['toplam'];
        $c = sebo_palet_kart_cozum($pdo, $l['satirlar'], [['cari', 'cari_ref']]);
        $satirSay = count($l['satirlar']);
        $toplamKayit = (int)$l['adet_baslik'];
        $sayfaSay = $tumu ? 1 : max(1, (int)ceil($toplamKayit / SEBO_FATURA_SAYFA));
        $bosMetin = $bulSuz ? 'Filtreye uyan kayıt yok. Filtreyi kaldırmak için alttaki × işaretine basın.' : "Bu tarihten sonra fatura yok. Eskileri görmek için Başlangıç Tarihi'ni geriye alın.";
        $exportCsvUrl = im_url($qParam(['export' => 'csv']));
        $exportXlsxUrl = im_url($qParam(['export' => 'xlsx']));

        $govde = $satirCiz($l['satirlar'], $c);

        $maliyetsizUrl = im_url($qParam(['maliyetsiz' => 1]));
        $canliOzet = [
            'sekme' => 'faturalar',
            'fatura' => (int)$t['fatura'],
            'net' => (float)$t['net'],
            'tl_tutar' => (float)$t['tl_tutar'],
            'kur_yok' => (int)$t['kur_yok'],
            'doviz' => array_map(static fn(array $d): array => [
                'dov_kodu' => (string)$d['dov_kodu'],
                'fatura'   => (int)$d['fatura'],
                'tutar'    => round((float)$d['tutar'], 2),
                'kdv'      => round((float)$d['kdv'], 2),
                'avans'    => round((float)$d['avans'], 2),
            ], $l['doviz']),
        ];
        if ($seboMaliyetCan) {
            $canliOzet += [
                'kz_maliyet'       => (float)$t['kz_maliyet'],
                'kz'               => (float)$t['kz'],
                'kz_tutar'         => (float)$t['kz_tutar'],
                'kz_fatura'        => (int)$t['kz_fatura'],
                'maliyetsiz'       => (int)$t['maliyetsiz'],
                'maliyetsiz_tutar' => (float)$t['maliyetsiz_tutar'],
                'kur_yok_maliyet'  => (float)$t['kur_yok_maliyet'],
                'maliyetsiz_url'   => $maliyetsizUrl,
            ];
        }

        $kartSinif = $seboMaliyetCan ? 'im-bottom-5' : 'im-bottom-3';
        $kartHtml = '<div class="pf-kart"><i aria-hidden="true">▤</i><div><span><em class="pf-u">Fatura</em><em class="pf-k">FATURA</em></span><strong data-sum="fatura">' . (int)$t['fatura'] . '</strong></div></div>'
            . '<div class="pf-kart"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">Fatura KG</em><em class="pf-k">KG</em></span><strong data-sum="net">' . h($kg($t['net'])) . '</strong></div></div>'
            . '<div class="pf-kart"><i aria-hidden="true">₺</i><div><span><em class="pf-u">Tutar (TL)</em><em class="pf-k">TUTAR</em></span><strong data-sum="tl_tutar">' . h($para($t['tl_tutar'])) . '</strong></div></div>';
        if ($seboMaliyetCan) {
            $kartHtml .= '<div class="pf-kart"><i aria-hidden="true">◫</i><div><span><em class="pf-u">Maliyet (TL)</em><em class="pf-k">MALİYET</em></span><strong data-sum="maliyet">' . h($para($t['kz_maliyet'])) . '</strong></div></div>'
                . '<div class="pf-kart"><i aria-hidden="true">±</i><div><span><em class="pf-u">K/Z (TL)</em><em class="pf-k">K/Z</em></span><strong data-sum="kz">' . $kz((float)$t['kz'], 'var') . '</strong></div></div>';
        }

        if ($seboMaliyetCan) {
            if ($t['maliyetsiz'] > 0 || $t['kur_yok'] > 0) {
                $disi = [];
                if ($t['maliyetsiz'] > 0) {
                    $disi[] = '<a href="' . h($maliyetsizUrl) . '">' . (int)$t['maliyetsiz'] . ' faturanın maliyeti yok</a> (tutarı ' . h($para($t['maliyetsiz_tutar'])) . ')';
                }
                if ($t['kur_yok'] > 0) {
                    $disi[] = (int)$t['kur_yok'] . ' faturanın kuru yok (maliyeti ' . h($para($t['kur_yok_maliyet'])) . ')';
                }
                $altMetinHtml = '<span class="im-foot-not" id="imKzNot">K/Z hesabı: ' . h($para($t['kz_tutar'])) . ' tutar eksi ' . h($para($t['kz_maliyet'])) . ' maliyet · ' . (int)$t['kz_fatura'] . ' fatura. Hesap dışı: ' . implode(', ', $disi) . '.</span>';
            } else {
                $altMetinHtml = '<span class="im-foot-not" id="imKzNot" hidden></span>';
            }
        } elseif ($t['kur_yok'] > 0) {
            $altMetinHtml = '<span class="im-foot-not" id="imKzNot">Kuru girilmemiş ' . (int)$t['kur_yok'] . ' döviz faturası TL tutara girmedi.</span>';
        } else {
            $altMetinHtml = '<span class="im-foot-not" id="imKzNot" hidden></span>';
        }

        // Döviz toplamları açılır bölmesi
        $dovizSay = count($l['doviz']);
        if ($dovizSay > 0) {
            $dRows = '';
            foreach ($l['doviz'] as $d) {
                $dRows .= '<tr><td>' . h((string)$d['dov_kodu'] !== '' ? (string)$d['dov_kodu'] : '—') . '</td>'
                    . '<td class="pf-num">' . (int)$d['fatura'] . '</td>'
                    . '<td class="pf-num">' . h($para($d['tutar'])) . '</td>'
                    . '<td class="pf-num">' . h($para($d['kdv'])) . '</td>'
                    . '<td class="pf-num">' . h($para($d['avans'])) . '</td></tr>';
            }
            $dovizHtml = '<div class="im-doviz-wrap">'
                . '<button type="button" class="im-foot-btn" id="imDovizBtn" aria-expanded="false" aria-controls="imDovizPanel">Döviz toplamları ▾</button>'
                . '<div class="im-doviz-panel" id="imDovizPanel" hidden>'
                . '<table class="im-doviz-tablo"><thead><tr><th>Döviz</th><th class="pf-num">Fatura</th><th class="pf-num">Tutar</th><th class="pf-num">KDV</th><th class="pf-num">Avans</th></tr></thead>'
                . '<tbody id="imDovizBody">' . $dRows . '</tbody></table></div></div>';
        }

        // Etkin süzgeçler (tek tek kaldırılabilir etiketler)
        if ($f['bit'] !== '') $aktifCipler[] = ['etiket' => 'Bitiş: ' . $gun($f['bit']), 'url' => im_url($qParam(['bit' => null]))];
        if ($f['ara'] !== '') $aktifCipler[] = ['etiket' => 'Ara: ' . $f['ara'], 'url' => im_url($qParam(['ara' => null]))];
        if ($f['belge'] !== '') $aktifCipler[] = ['etiket' => 'Belge No: ' . $f['belge'], 'url' => im_url($qParam(['belge' => null]))];
        if ($f['fatura'] !== '') $aktifCipler[] = ['etiket' => 'Fatura No: ' . $f['fatura'], 'url' => im_url($qParam(['fatura' => null]))];
        if ($f['cari'] !== '') $aktifCipler[] = ['etiket' => 'Cari: ' . $f['cari'], 'url' => im_url($qParam(['cari' => null]))];
        if ($f['takip'] !== '') $aktifCipler[] = ['etiket' => 'Takip No: ' . $f['takip'], 'url' => im_url($qParam(['takip' => null]))];
        if ($f['doviz'] !== '') $aktifCipler[] = ['etiket' => 'Döviz: ' . $f['doviz'], 'url' => im_url($qParam(['doviz' => null]))];
        if ($seboMaliyetCan && $f['maliyetsiz']) $aktifCipler[] = ['etiket' => 'Maliyeti yok', 'url' => im_url($qParam(['maliyetsiz' => null]))];
        if ($f['silinen']) $aktifCipler[] = ['etiket' => 'Silinenler', 'url' => im_url($qParam(['silinen' => null]))];

        // Eski bağlantılardan gelen süzgeçler (?bit= ?ara= ?fatura= ?cari= ?takip= ?doviz= ?maliyetsiz=) etikette durur; tarih değişince düşmesin
        foreach (['bit', 'ara', 'fatura', 'cari', 'takip', 'doviz'] as $gk) {
            if ($f[$gk] !== '') $bulGizli .= '<input type="hidden" name="' . $gk . '" value="' . h($f[$gk]) . '">';
        }
        if ($seboMaliyetCan && $f['maliyetsiz']) $bulGizli .= '<input type="hidden" name="maliyetsiz" value="1">';

        $filtreBarHtml = $bulGizli
            . '<label class="pf-f-alan">Başlangıç Tarihi <input type="date" name="bas" value="' . h($f['bas']) . '" required data-im-oto></label>'
            . im_belge_kutusu($f['belge'])
            . '<label class="pf-f-alan pf-f-chk">Silinenleri Göster <input type="checkbox" name="silinen" value="1"' . ($f['silinen'] ? ' checked' : '') . ' data-im-oto></label>';
        $islemKonf['duzelt'] = $taslakCan && $createCan && $seboMaliyetCan;
        $duzeltEtiket = $islemKonf['duzelt'] ? 'Düzelt' : 'Aç';
        $islemKonf['cogalt'] = $eklenir;
        if ($silCan && $seboMaliyetCan) {
            $islemKonf['sil'] = ['islem' => 'sebo_iptal', 'neden' => !sfy_can() ? 'Fatura iptal etme yetkiniz yok.'
                : (!sfy_acik($pdo) ? 'Fatura iptali kapalı: köprünün fatura yazması açık değil (SEBO Gönderim › Ayarlar).' : '')];
        }
    }

    // Üst sıra SEBO'daki gibi (28.12.2026): Ekle · Çoğalt · Sil · Bul · Düzelt; sağda Yazdır ve Excel. Altında mavi çubuk ($filtreBarHtml).
    $aracHtml = '<div class="pf-toolbar im-pf-araclar" role="toolbar" aria-label="Liste araçları"><div class="pf-tb-grup">' . $ekleHtml
        . ($islemKonf['cogalt'] ? '<button type="button" class="pf-tb im-tb-satir" data-im="cogalt" title="Seçili faturanın bilgilerini ve satış fiyatlarını yeni faturaya taşır (Ctrl+Shift+D)">Çoğalt</button>' : '')
        . ($islemKonf['sil'] ? '<button type="button" class="pf-tb pf-tb-sil im-tb-satir" data-im="sil" title="' . ($sekme === 'faturalar' ? 'Seçili faturayı iptal eder (F3 / Delete)' : 'Seçili taslağı siler (F3 / Delete)') . '">F3 - Sil</button>' : '')
        . '<button type="button" class="pf-tb" data-im="bul" title="Seçili sütunda arar (Boşluk)">Bul</button>'
        . '<button type="button" class="pf-tb im-tb-satir" data-im="duzelt" title="Seçili satırı ' . ($islemKonf['duzelt'] ? 'düzeltmek için açar. Yalnız bakmak için çift tık / F4' : 'açar (F4 / çift tık)') . '">' . $duzeltEtiket . '</button>'
        . '</div><div class="pf-tb-grup"><button type="button" class="pf-tb" data-im="yazdir" title="Listeyi yazdırır">⎙ Yazdır</button>'
        . (can('reports.export') ? export_menu($exportCsvUrl, $exportXlsxUrl, 'Excel', 'pf-tb pf-tb-xl') : '') . '</div></div>';

    // Kişisel sütun sırasını ilk çizimden önce uygula (tablo zıplamaz)
    $siralanmis = kt_satir_sirala($govde, 'td', $mevcutKolon, $tabloDuzen['sira']);
    if ($siralanmis !== null) $govde = $siralanmis;

    // Alt satır (sayfalama + canlı özet verisi — pf_canli_yanit $alt içinde taşınır)
    ob_start();
    if ($sekme === 'faturalar') {
        if ($toplamKayit > $satirSay) echo ' / ' . $toplamKayit;
        if ($sayfaSay > 1) {
            echo '<span class="pf-sayfalama im-sayfalama">';
            if ($f['sayfa'] > 1) echo '<a class="btn btn-sm btn-ghost" href="' . h(im_url($qParam(['sayfa' => $f['sayfa'] - 1]))) . '">‹ Önceki</a>';
            echo '<span>Sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay . '</span>';
            if ($f['sayfa'] < $sayfaSay) echo '<a class="btn btn-sm btn-ghost" href="' . h(im_url($qParam(['sayfa' => $f['sayfa'] + 1]))) . '">Sonraki ›</a>';
            echo '</span>';
        }
    }
    $canliOzetJson = (string)json_encode($canliOzet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo '<span class="im-canli-ozet" data-im-canli-ozet="' . h($canliOzetJson) . '" hidden></span>';
    $alt = (string)ob_get_clean();

    // Canlı liste ucu (?canli=<iz>): aynıysa kısa yanıt, değiştiyse satırlar + alt (kart verisiyle)
    $canliNit = pf_canli_yanit($govde, $alt);

    // Gizli sütunlar için ilk CSS (sayfa yüklenirken gizli sütunlar hiç görünmez)
    $gizliCss = '';
    if ($tabloDuzen['gizli']) {
        $seciciler = array_map(static fn(string $c): string => '#imTable [data-col="' . $c . '"]', $tabloDuzen['gizli']);
        $gizliCss = '<style id="imGizliIlk">' . implode(',', $seciciler) . '{display:none}</style>';
    }

    // Başlık hücreleri (kişisel sırada)
    $baslikHtml = '';
    foreach ($tabloDuzen['sira'] as $ck) {
        [$cl, $isNum] = $kolonlar[$ck];
        $baslikHtml .= '<th data-col="' . h($ck) . '"' . ($isNum ? ' data-tip="sayi"' : '') . '>' . h($cl) . '</th>';
    }

    // İstemci yapılandırması (yetkisizde maliyet/kz bilgisi HİÇ verilmez)
    $jsKolon = [];
    foreach ($mevcutKolon as $ck) {
        $jsKolon[] = ['k' => $ck, 'ad' => $kolonlar[$ck][0], 'sayi' => $kolonlar[$ck][1], 'w' => $kolonlar[$ck][2]];
    }
    $jsKonf = [
        'sekme'         => $sekme,
        'maliyetCan'    => $sekme === 'faturalar' ? $seboMaliyetCan : ($sekme === 'taslaklar'),
        'taslakCan'     => $eklenir,
        'islem'         => $islemKonf,
        'yuklemelerUrl' => im_url(['sekme' => 'yuklemeler']),
        'tercihUrl'     => 'ihracat_maliyet_tercih.php',
        'tercihSunucu'  => kt_hazir($pdo),
        'tercih'        => [
            'genislik' => (object)$tabloDuzen['genislik'],
            'sira'     => $tabloDuzen['sira'],
            'gizli'    => $tabloDuzen['gizli'],
        ],
        'anahtar'       => $tercihAnahtar,
        'lsAnahtar'     => $lsMap[$sekme],
        'kolonlar'      => $jsKolon,
        'bulVarsayilan' => $varsayilanBulKolon,
        'suz'           => (object)$bulSuz,
        'sayfali'       => $sayfaSay > 1,
        'ozet'          => $canliOzet,
    ];

    $ykSay = $taslakCan ? sfh_yukleme_say($pdo) : 0;

    render_header('İhracat ve Maliyet');
    echo '<link rel="stylesheet" href="assets/palet-fisleri.css?v=' . (int)@filemtime(__DIR__ . '/../assets/palet-fisleri.css') . '">';
    echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
    echo '<link rel="stylesheet" href="assets/ihracat_maliyet.css?v=' . (int)@filemtime(__DIR__ . '/../assets/ihracat_maliyet.css') . '">';
    echo $gizliCss;
    render_flash();

    echo '<section class="pf-page im-pf-page" id="imPage" ' . $canliNit . ' data-sekme="' . h($sekme) . '" data-csrf="' . h(csrf_token()) . '">';
    echo pf_sayfa_ilk_boy('imPage');

    // Üst alan: sekmeler + filtre bandı + etkin etiketler + uyarılar
    echo '<div class="pf-top im-pf-top">';
    echo '<div class="im-pf-sekme-satir"><nav class="sebo-sekmeler im-pf-sekmeler" aria-label="İhracat ve Maliyet sekmeleri">';
    foreach ($sekmeler as $k => $et) {
        $say = $k === 'faturalar' ? (int)$durum['gecerli'] : ($k === 'taslaklar' ? $taslakSay : $ykSay);
        $ipucu = match ($k) {
            'faturalar'  => ' title="Tüm tarihler, iptal ve silinen hariç"',
            'yuklemeler' => ' title="' . h($gun(sfh_yukleme_bas())) . ' tarihinden beri fatura bekleyen yükleme"',
            default      => '',
        };
        echo '<a href="' . h(im_url(['sekme' => $k === 'faturalar' ? null : $k])) . '"' . ($k === $sekme ? ' class="aktif" aria-current="page"' : '') . '>'
            . h($et) . ($say ? ' <span class="im-sayac"' . $ipucu . '>' . $say . '</span>' : '') . '</a>';
    }
    echo '</nav><span class="im-esitleme muted">Son eşitleme ' . h($tarihSaat($durum['son_damga'])) . '</span></div>';

    echo '<div class="im-pf-ust">' . $aracHtml . '<form method="get" action="' . h(IM_SAYFA) . '" class="pf-filtre" id="imFiltre">'
        . $filtreBarHtml
        . '</form></div>';

    if ($aktifCipler) {
        echo '<div class="im-aktif-suzgecler" aria-label="Etkin süzgeçler">';
        foreach ($aktifCipler as $cip) {
            echo '<a class="im-chip" href="' . h($cip['url']) . '">' . h($cip['etiket']) . ' <span aria-hidden="true">×</span></a>';
        }
        echo '</div>';
    }
    foreach ($uyarilar as $uy) {
        echo '<div class="im-pf-uyari" role="status">' . $uy . '</div>';
    }
    echo '</div>';   // .pf-top

    // Özet kartları (HTML'de tablodan önce; CSS order:2 ile altta sabit)
    echo '<div class="pf-bottom ' . h($kartSinif) . '" id="imOzet">' . $kartHtml . '</div>';

    // Alt satır (CSS order:3)
    echo '<div class="pf-foot im-pf-foot">'
        . '<span class="im-foot-say">T.Kayıt: <strong id="imCount">' . $satirSay . '</strong><span id="imAlt">' . $alt . '</span></span>'
        . '<span class="pf-filtreler" id="imFiltreler" hidden></span>'
        . $altMetinHtml
        . $dovizHtml
        . '<span class="pf-status" id="imStatus" role="status" aria-live="polite"></span>'
        . '</div>';

    // Tablo (CSS order:1; kendi içinde kayar)
    echo '<div class="pf-table-wrap" id="imWrap" tabindex="0" aria-label="İhracat ve maliyet tablosu">'
        . '<table class="pf-table im-pf-table" id="imTable">'
        . '<thead><tr id="imHead">' . $baslikHtml . '</tr></thead>'
        . kt_genislik_betigi('imTable', $tabloDuzen, $varsayilanGen)
        . '<tbody id="imBody">' . $govde . '</tbody>'
        . '</table>'
        . '<div class="pf-empty" id="imEmpty"' . ($satirSay > 0 ? ' hidden' : '') . '>' . h($bosMetin) . '</div>'
        . '</div>';

    echo '</section>';

    // Bul penceresi (seçili sütunda arar; Palet Fişleri ile aynı)
    echo '<dialog class="pf-dialog pf-bul-dialog" id="imBulDialog">'
        . '<form id="imBulForm" method="dialog" autocomplete="off">'
        . '<div class="pf-bul-baslik" id="imBulBaslik">Bul</div>'
        . '<select id="imBulMod" aria-label="Arama biçimi">'
        . '<option value="basla">Başlayan</option><option value="icinde">İçinde geçen</option><option value="esit">Eşit Olan</option>'
        . '<option value="basla_degil">İle Başlamayan</option><option value="icinde_degil">İçinde Geçmeyen</option><option value="akilli" selected>Akıllı arama</option>'
        . '<option value="bos">Boş Olan</option><option value="dolu">Dolu Olan</option><option value="esit_degil">Eşit Olmayan</option>'
        . '</select>'
        . '<input id="imBulMetin" type="text" aria-label="Aranacak değer" placeholder="Aranacak değer">'
        . '<div class="pf-bul-dugme"><button type="submit" class="pf-bul-tamam" id="imBulTamam" title="Uygula (Enter)" aria-label="Uygula">✔</button>'
        . '<button type="button" class="pf-bul-iptal" id="imBulIptal" title="Vazgeç (Esc)" aria-label="Vazgeç">✖</button></div>'
        . '</form></dialog>';

    // Sütunlar penceresi (başlığa çift tık)
    echo '<dialog class="pf-dialog pf-sutun-dialog" id="imSutunDialog">'
        . '<div class="pf-dialog-head"><div><h2>Sütunlar</h2></div><button type="button" class="pf-close" id="imSutunKapat" aria-label="Kapat">×</button></div>'
        . '<div class="pf-sutun-liste" id="imSutunListe"></div>'
        . '<div class="pf-dialog-foot"><button type="button" class="btn btn-ghost" id="imSutunHepsi" style="margin-right:auto">Tümünü göster</button>'
        . '<button type="button" class="btn btn-primary" id="imSutunTamam">Tamam</button></div>'
        . '</dialog>';

    // Fatura penceresi (Palet Fişi penceresi gibi: başlığından taşınır, küçülür, büyür; içi ihracat_maliyet.php?ref= / ?taslak=)
    echo '<div class="mk-win imf-win" id="imfDialog" hidden role="dialog" aria-modal="false" aria-labelledby="imfBaslik" tabindex="-1">'
        . '<div class="mk-win-bar" id="imfCubuk"><div class="mk-win-bar-left"><span class="mk-win-bar-ico" aria-hidden="true">🧾</span><h2 class="mk-win-bar-title" id="imfBaslik">İhracat Faturası</h2></div>'
        . '<div class="mk-win-ctrl"><button type="button" class="mk-win-btn" data-imf-kucult title="Küçült" aria-label="Küçült">—</button>'
        . '<button type="button" class="mk-win-btn" data-mk-win-max data-imf-buyut title="Büyüt / Küçült" aria-label="Büyüt / Küçült">□</button>'
        . '<button type="button" class="mk-win-btn mk-win-btn--close" data-imf-kapat title="Kapat (Esc)" aria-label="Kapat">✕</button></div></div>'
        . '<div class="mk-win-body imf-kap" id="imfKap"><p class="imf-durum" id="imfDurum" role="status">Açılıyor…</p></div>'
        . implode('', array_map(static fn(string $y): string => '<div class="mk-win-rh" data-dir="' . $y . '"></div>', ['n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw']))
        . '</div>'
        . '<div class="mk-win-dock" id="imfDok" hidden><button type="button" class="mk-win-dock-restore" data-imf-geri title="Pencereyi geri yükle"><span aria-hidden="true">🧾</span><span id="imfDokBaslik">İhracat Faturası</span></button>'
        . '<button type="button" class="mk-win-dock-close" data-imf-kapat title="Kapat" aria-label="Kapat">✕</button></div>';
    if ($eklenir) echo im_yukleme_sec_pencere($csrf, sebo_taslak_yukleme_hazir($pdo));
    if ($taslakCan) echo '<form method="post" action="sebo_fatura_hazirla_kaydet.php" id="imIslemForm" hidden>' . $csrf . '<input type="hidden" name="islem" value=""><input type="hidden" name="fatura_ref" value=""><input type="hidden" name="id" value=""></form>';

    echo '<script>window.IM_LISTE = ' . json_encode($jsKonf, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo '<script src="assets/canli-liste.js?v=' . (int)@filemtime(__DIR__ . '/../assets/canli-liste.js') . '"></script>';
    echo '<script src="assets/ihracat-maliyet-fatura-pencere.js?v=' . (int)@filemtime(__DIR__ . '/../assets/ihracat-maliyet-fatura-pencere.js') . '"></script>';
    if ($eklenir) echo '<script src="assets/ihracat-maliyet-yukleme-sec.js?v=' . (int)@filemtime(__DIR__ . '/../assets/ihracat-maliyet-yukleme-sec.js') . '"></script>';
    echo '<script src="assets/ihracat-maliyet-liste.js?v=' . (int)@filemtime(__DIR__ . '/../assets/ihracat-maliyet-liste.js') . '"></script>';
    render_footer();
    exit;
}
