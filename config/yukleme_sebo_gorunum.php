<?php
// =========================================================
// config/yukleme_sebo_gorunum.php — SEBO araç yüklemesinin Kayıt Görünümü (record_view.php?sebo=REF) (v681).
// Sahip isteği (2026-12-20): Yükleme Planları'nda SEBO satırına girince ayrı "Araç Yükleme Bağları" sayfası değil,
// record_view.php'nin düzeni (üst kart · Yükleme Planı tablosu · sağ özet sütunu)
// bozulmadan, SEBO Araç Yükleme Fişi'ne göre doldurulmuş hali açılır.
// Yalnız okur (GET); hiçbir kayıt silinmez/değişmez, SEBO'ya yazılmaz. Şoför telefonu / not köprüyle hiç gelmez (gösterilmez).
// Kapı: record_view.php'nin kendi okuma kapısı + sebo_ye_ekran_modu() + sebo_ye_gorebilir() (Yükleme Planları'ndaki SEBO satırlarıyla aynı).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_yukleme_core.php';     // sebo_ye_* (eşleme) + kart çözümü
require_once __DIR__ . '/yukleme_plani_liste.php';   // ypl_tarih / ypl_tam / ypl_kullanici_adlari

/**
 * Görünüm verisi: başlık + palet satırları (kart adları, palet tipi, palet fişi) + ürün/ambalaj özeti + toplamlar.
 * @return array<string,mixed>|null null = böyle bir SEBO araç yüklemesi yok
 */
function ysg_veri(PDO $pdo, int $ref): ?array
{
    if ($ref <= 0) return null;
    $b = sebo_ye_plan_satirlari($pdo, [$ref])[$ref] ?? null;
    if ($b === null) return null;
    // Palet tipi adı + cari kodu (sebo_ye_plan_satirlari bunları çözmez)
    $kart = sebo_palet_kart_cozum($pdo, array_merge([array_diff_key($b, ['satirlar' => 1])], $b['satirlar']), [['palet', 'palet_ref'], ['cari', 'cari_ref']]);
    $paletAd = static function (mixed $r) use ($kart): string {
        if ($r === null || $r === '' || (int)$r === 0) return '';
        $k = $kart['palet'][(string)(int)$r] ?? null;
        if ($k === null) return '#' . (int)$r;
        if (($k['eslesen'] ?? null) !== null && $k['eslesen'] !== '') return (string)$k['eslesen'];   // bizdeki eşlenen kart adı önce (diğer adlar gibi)
        return (string)$k['ad'] !== '' ? (string)$k['ad'] : (string)$k['kod'];
    };
    $cari = $kart['cari'][(string)(int)($b['cari_ref'] ?? 0)] ?? null;
    $b['cari_kod'] = $cari === null ? '' : (string)$cari['kod'];
    foreach ($b['satirlar'] as &$s) $s['palet_ad'] = $paletAd($s['palet_ref'] ?? null);
    unset($s);
    ysg_yerel_paletler($pdo, $b['satirlar']);   // v700: bizde düzeltilen paletin güncel değerleri (tablo, özet ve toplam birlikte)
    $ozet = [];
    $top = ['palet' => 0, 'adet' => 0.0, 'darali' => 0.0, 'dara' => 0.0, 'safi' => 0.0];
    foreach ($b['satirlar'] as $s) {
        $k = $s['stok_ad'] . '|' . $s['ambalaj_ad'];
        $ozet[$k] ??= ['urun' => $s['stok_ad'], 'ambalaj' => $s['ambalaj_ad'], 'palet' => 0, 'adet' => 0.0, 'darali' => 0.0, 'dara' => 0.0, 'safi' => 0.0];
        $ozet[$k]['palet']++;
        $top['palet']++;
        foreach (['adet', 'darali', 'dara', 'safi'] as $a) { $ozet[$k][$a] += (float)($s[$a] ?? 0); $top[$a] += (float)($s[$a] ?? 0); }
    }
    // Toplam = listelenen satırların toplamı (tablo, özet ve toplam aynı sayıyı göstersin); satırı hiç olmayan yüklemede SEBO başlığındaki toplam.
    if ($b['satirlar'] === []) foreach (['palet', 'adet', 'darali', 'dara', 'safi'] as $a) if ($b[$a] !== null && $b[$a] !== '') $top[$a] = (float)$b[$a];
    $kul = trim((string)($b['user_name'] ?? ''));
    $b['kullanici_ad'] = $kul === '' ? '' : (ypl_kullanici_adlari($pdo, [$kul])[$kul] ?? $kul);
    $b['ozet'] = array_values($ozet);
    $b['toplam'] = $top;
    return $b;
}

/**
 * v700: yükleme satırlarını bizdeki paletlere (loading_pallets) bağlar: `palet_id` = satıra tıklayınca düzenlenecek palet.
 * Palet burada düzeltilmişse (SEBO palet fişi satırından farklıysa) satır düzeltilmiş değerleri gösterir; yazdırma ve Excel de bunları kullanır.
 * `duzeltildi` = düzeltmeden önceki değerlerin kısa metni. Yalnız durumu "eslesti" olan fişler bağlanır; bağ tabloları yoksa satırlar değişmez.
 * Eşleme SEBO ↔ SEBO satırı üzerinden yapılır (karışık palet: ürün, kasa, adet, brüt), bizdeki düzeltmeden etkilenmez.
 * @param list<array<string,mixed>> $satirlar
 */
function ysg_yerel_paletler(PDO $pdo, array &$satirlar): void
{
    $fisler = [];
    foreach ($satirlar as $i => $s) {
        $satirlar[$i]['palet_id'] = 0;
        $satirlar[$i]['duzeltildi'] = '';
        if (($s['pf_bizde'] ?? null) !== null && (string)($s['pf_bag_durum'] ?? '') === 'eslesti') $fisler[(int)$s['paletfisi_ref']][] = $i;
    }
    if (!$fisler || !function_exists('syk_karsilastirma_paletleri')) return;
    $ph = implode(',', array_fill(0, count($fisler), '?'));
    try {
        $st = $pdo->prepare("SELECT d.belge_ref, d.stok_ref, d.ambalaj_ref, d.adet, d.darali, d.dara, d.safi, f.palet_ref, b.loading_pallet_id, b.sira
            FROM sebo_palet_detaylari d
            JOIN sebo_palet_bag_satir b ON b.sebo_detay_ref = d.sebo_ref
            JOIN sebo_palet_fisleri f ON f.sebo_ref = d.belge_ref
            WHERE d.belge_ref IN ($ph) ORDER BY d.belge_ref, b.sira, d.sebo_ref");
        $st->execute(array_keys($fisler));
        $detay = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) $detay[(int)$d['belge_ref']][] = $d;
        $yerel = [];
        foreach (syk_karsilastirma_paletleri($pdo, array_values(array_unique(array_map(static fn(array $l): int => (int)$satirlar[$l[0]]['pf_bizde'], $fisler)))) as $p) $yerel[(int)$p['id']] = $p;
        // Ürün adı farkı yalnız listeden başka bir ürün kartı seçildiyse düzeltmedir; kartın adı sonradan değiştiyse eski ad düzeltme sayılmaz.
        $kartAd = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_map(static fn(array $p): string => trim((string)($p['urun_cinsi'] ?? '')), $yerel)))), 500) as $adlar) {
            $st = $pdo->prepare('SELECT ad FROM stok_kartlar WHERE ad IN (' . implode(',', array_fill(0, count($adlar), '?')) . ')');
            $st->execute($adlar);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ad) $kartAd[trim((string)$ad)] = true;
        }
        foreach ($yerel as &$p) $p['urun_kart_var'] = isset($kartAd[trim((string)($p['urun_cinsi'] ?? ''))]);
        unset($p);
    } catch (PDOException $e) {
        return;
    }
    $ayniRef = static fn(array $s, array $d, string $k): bool => (int)($s[$k] ?? 0) === (int)($d[$k] ?? 0);
    $esit = static fn(mixed $x, mixed $y): bool => abs((float)$x - (float)$y) < 0.01;
    foreach ($fisler as $ref => $idx) {
        $kalan = $detay[$ref] ?? [];
        // Önce birebir satır, sonra aynı ürün, en son sıradaki satır
        foreach ([static fn(array $s, array $d): bool => $ayniRef($s, $d, 'stok_ref') && $ayniRef($s, $d, 'ambalaj_ref') && $esit($s['adet'] ?? 0, $d['adet'] ?? 0) && $esit($s['darali'] ?? 0, $d['darali'] ?? 0),
            static fn(array $s, array $d): bool => $ayniRef($s, $d, 'stok_ref'), static fn(array $s, array $d): bool => true] as $kural) {
            foreach ($idx as $n => $i) {
                foreach ($kalan as $k => $d) {
                    if (!isset($yerel[(int)$d['loading_pallet_id']]) || !$kural($satirlar[$i], $d)) continue;
                    ysg_yerel_uygula($satirlar[$i], $d, $yerel[(int)$d['loading_pallet_id']]);
                    unset($kalan[$k], $idx[$n]);
                    break;
                }
            }
        }
    }
}

/**
 * v759: Palet fişi olduğu hâlde tıklanamayan satırların nedeni, aynı neden tek satırda: neden => [fiş no, …].
 * Fişsiz satır (fason) ve SEBO'da iptal/silinmiş fiş (rozeti var) yazılmaz. $b = ysg_veri() sonucu; yalnız okur.
 * @return array<string,list<string>>
 */
function ysg_tiklanmayanlar(PDO $pdo, array $b): array
{
    $satirlar = array_filter($b['satirlar'], static fn(array $s): bool => (int)($s['paletfisi_ref'] ?? 0) > 0 && (int)($s['palet_id'] ?? 0) === 0
        && !in_array((string)($s['pf_bag_durum'] ?? ''), ['iptal', 'silindi'], true));
    if (!$satirlar) return [];
    $refler = array_values(array_unique(array_map(static fn(array $s): int => (int)$s['paletfisi_ref'], $satirlar)));
    $bag = [];
    $bas = '';
    try {
        $st = $pdo->prepare('SELECT f.sebo_ref, f.tarih, f.iptal, f.silindi, b.durum, b.hata_alanlari, b.hata_mesaji FROM sebo_palet_fisleri f
            LEFT JOIN sebo_palet_bag b ON b.sebo_ref = f.sebo_ref WHERE f.sebo_ref IN (' . implode(',', array_fill(0, count($refler), '?')) . ')');
        $st->execute($refler);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $bag[(int)$x['sebo_ref']] = $x;
        $bas = sebo_pe_baslangic($pdo);
    } catch (PDOException $e) {
        return [];
    }
    $sonuc = [];
    foreach ($satirlar as $s) {
        $ref = (int)$s['paletfisi_ref'];
        $x = $bag[$ref] ?? null;
        $durum = (string)($x['durum'] ?? '');
        if ($x !== null && ((int)$x['silindi'] === 1 || (int)$x['iptal'] === 1)) {
            $neden = "SEBO'da " . ((int)$x['silindi'] === 1 ? 'silinmiş' : 'iptal edilmiş') . '.';
        } elseif ($x === null) {
            $neden = 'Palet fişi SEBO\'dan henüz gelmedi.';
        } elseif ($durum === 'eslesmedi') {
            $kart = [];
            $bosMusteri = false;
            foreach ((array)json_decode((string)$x['hata_alanlari'], true) as $k) {
                if (!is_array($k)) continue;
                if ((int)($k['sebo_ref'] ?? 0) === 0) { $bosMusteri = true; continue; }
                $kart[] = (string)($k['etiket'] ?? '') . ' ' . ((string)($k['ad'] ?? '') !== '' ? (string)$k['ad'] : 'Ref ' . (int)$k['sebo_ref']);
            }
            $neden = trim(($kart ? 'Eşlenmemiş kart: ' . implode(', ', $kart) . '.' : '') . ($bosMusteri ? " SEBO'daki fişte müşteri boş." : ''));
            if ($neden === '') $neden = 'Kart eşlemesi eksik.';
        } elseif ($durum === 'gonderimde') {
            $neden = "Değişiklik kaydediliyor.";
        } elseif ($durum === 'hatali') {
            $yazma = in_array('yazma', (array)json_decode((string)$x['hata_alanlari'], true), true);   // veritabanı hata metni ekrana basılmaz
            $neden = (string)$x['hata_mesaji'] !== '' && !$yazma ? (string)$x['hata_mesaji'] : 'Fiş işlenemedi.';
        } elseif ($durum === 'eslesti') {
            $neden = 'Bu satırın karşılığı palet fişinde bulunamadı.';
        } elseif ((string)($x['tarih'] ?? '') !== '' && (string)$x['tarih'] < $bas) {
            $neden = 'Fiş tarihi eşleme başlangıcından (' . ypl_tarih($bas) . ') önce.';
        } else {
            $neden = 'Eşleme sırasını bekliyor; biraz sonra sayfayı yenileyin.';
        }
        $no = (string)($s['pf_belge_no'] ?? ('ref ' . $ref));
        if (!in_array($no, $sonuc[$neden] ?? [], true)) $sonuc[$neden][] = $no;
    }
    return $sonuc;
}

/** v759: ysg_tiklanmayanlar() kutusu; eşleme sayfasının bağlantısı yalnız o sayfayı açabilen yöneticiye. @param array<string,list<string>> $liste */
function ysg_tiklanmayan_kutusu(array $liste): string
{
    if (!$liste) return '';
    $h = '<div class="ysg-tiklanmayan no-print"><strong>Düzenlenemeyen palet fişleri</strong><ul>';
    foreach ($liste as $neden => $nolar) $h .= '<li><b>' . h(implode(', ', $nolar)) . '</b> · ' . h((string)$neden) . '</li>';
    $h .= '</ul>';
    if (sebo_kopru_yonet_can()) $h .= '<a href="sebo_esleme.php?sekme=palet_gecis#eslesmeyen">Eşleşmeyen fişleri aç</a>';
    return $h . '</div>';
}

/**
 * v700: Yükleme Planları listesi ve ▸ detayı, Kayıt Görünümü ile aynı düzeltilmiş değerleri gösterir.
 * SEBO başlık toplamları korunur, yalnız düzeltilen satırların farkı eklenir. $rows = sebo_ye_plan_satirlari() sonucu.
 * @param array<int,array<string,mixed>> $rows
 */
function ysg_liste_uygula(PDO $pdo, array &$rows): void
{
    $duz = [];
    $yer = [];
    foreach ($rows as $ref => $b) foreach ($b['satirlar'] as $i => $s) { $duz[] = $s; $yer[] = [$ref, $i]; }
    if (!$duz) return;
    $once = $duz;
    ysg_yerel_paletler($pdo, $duz);
    foreach ($duz as $n => $s) {
        if (($s['duzeltildi'] ?? '') === '') continue;
        [$ref, $i] = $yer[$n];
        $rows[$ref]['satirlar'][$i] = $s;
        foreach (['adet', 'darali', 'dara', 'safi'] as $a) $rows[$ref][$a] = (float)($rows[$ref][$a] ?? 0) + (float)($s[$a] ?? 0) - (float)($once[$n][$a] ?? 0);
        $rows[$ref]['urun_ad'] = implode(', ', array_unique(array_filter(array_map(static fn(array $x): string => (string)$x['stok_ad'], $rows[$ref]['satirlar']), 'strlen')));
    }
}

/** Tek satır: palet bağı + (düzeltilmişse) bizdeki değerler. $d = SEBO palet fişi satırı, $p = syk_karsilastirma_paletleri() satırı. */
function ysg_yerel_uygula(array &$s, array $d, array $p): void
{
    $s['palet_id'] = (int)$p['id'];
    $eski = [];
    foreach ([['adet', 'kasa_adeti', 'Kasa Adeti'], ['darali', 'brut_kg', 'Brüt KG'], ['dara', 'dara_kg', 'Dara KG'], ['safi', 'net_kg', 'Net KG']] as [$k, $y, $et]) {
        $fark = $k === 'adet' ? (int)round((float)($d[$k] ?? 0)) !== (int)$p[$y] : abs((float)($d[$k] ?? 0) - (float)$p[$y]) >= 0.01;
        if (!$fark) continue;
        $eski[] = $et . ' ' . fmt_kg((float)($s[$k] ?? 0));
        $s[$k] = (float)$p[$y];
    }
    // Adlar yalnız yükleme satırı ile palet fişi aynı karttaysa karşılaştırılır; karışık palette palet tipi yalnız ilk satırdadır.
    foreach ([['stok_ad', 'urun_cinsi', 'stok_ref', 'Ürün'], ['ambalaj_ad', 'kasa_cinsi_adi', 'ambalaj_ref', 'Kasa Cinsi'], ['palet_ad', 'palet_tipi_adi', 'palet_ref', 'Palet Tipi']] as [$k, $y, $r, $et]) {
        $ad = trim((string)($p[$y] ?? ''));
        if (!isset($s[$k]) || ($k === 'stok_ad' && empty($p['urun_kart_var']))) continue;
        if ($ad === '' || (int)($s[$r] ?? 0) !== (int)($d[$r] ?? 0) || $ad === mb_substr(trim((string)$s[$k]), 0, 150, 'UTF-8')) continue;
        $eski[] = $et . ' ' . (string)$s[$k];
        $s[$k] = $ad;
    }
    $s['duzeltildi'] = implode(' · ', $eski);
}

/**
 * Düğmesiz salt okunur sayfa (render_header … render_footer). $b = ysg_veri() sonucu.
 * v686: başlık kaydı açılabildiğinde record_view.php eski düğme çubuğunu çizip yalnız ysg_govde() çağırır;
 * bu sayfa yalnız bağ tablosu (sebo_yukleme_kayit) henüz kurulmamışken açılır.
 */
function ysg_sayfa(array $b): void
{
    $ref = (int)$b['sebo_ref'];
    render_header(($b['cari_ad'] ?? '') !== '' ? (string)$b['cari_ad'] : 'Araç Yükleme', false);   // render_header kendisi kaçışlar
    render_flash();
    require __DIR__ . '/yukleme_pencere_css.php';
    ?>
<div class="page-head rv-head">
    <a href="records.php" class="btn btn-geri rv-back" data-list-back="records" data-record-id="s<?= $ref ?>">← Liste</a>
    <div class="rv-actions">
        <button type="button" class="btn btn-primary rv-act-btn" onclick="window.print()"><span>Yazdır</span></button>
    </div>
</div>
<?php if (function_exists('is_admin') && is_admin()): ?>
<div class="flash flash-info">Düzenle, Yazdır, Özet Yazdır, Excel İndir, Malzeme Çıkışı ve Kalan Palet düğmeleri için
    <a href="migrate.php#sebo-palet-esleme">Şema Migrasyon › SEBO Palet Eşleme</a> kartını bir kez çalıştırın (yalnız yeni tablo ekler).</div>
<?php endif; ?>
<?php
    ysg_govde($b);
    render_footer(false);
}

/**
 * Görünüm gövdesi: "Yükleme Planı — Özet" yazdırmasının düzeninde üst bölüm (etiketli tablo + Palet/Kasa/Brüt/Dara/Net kutuları),
 * Yükleme Planı tablosu, sağda Ürün Cinsi · Kasa Cinsi · Palet Tipi tabloları. render_header'dan sonra çağrılır.
 * $duzenle: palet fişi satırı tıklanınca düzenleme penceresi açılır (çağıran ypsf_pencere_formu() da basar).
 * $tiklanmayan: ysg_tiklanmayan_kutusu() HTML'i (v759), tablonun üstünde.
 */
function ysg_govde(array $b, bool $duzenle = false, string $tiklanmayan = ''): void
{
    $ref = (int)$b['sebo_ref'];
    $n0 = static fn(mixed $x): string => fmt_kg((float)$x);
    $bos = static fn(string $x): string => trim($x) !== '' ? trim($x) : '—';
    $al = static fn(string $k): string => trim((string)($b[$k] ?? ''));
    $islem = trim(implode(' ', array_filter([$al('user_act'), ypl_tarih($b['user_time'] ?? null, true)])));
    $top = $b['toplam'];
    $tarih = ypl_tarih($b['tarih'] ?? null);
    $kod = $al('cari_kod');
    $depo = $al('depo_ad');
    $sube = $al('sube_ad');
    $subeAyri = $sube !== '' && $depo !== '' && $sube !== $depo;
    $ust = [
        [['Firma', $al('cari_ad')], ['Nakliye Şirketi', $al('nakliyatci_ad')]],
        [['Tarih', $tarih], ['Şoför', $al('sofor')]],
        [['Parti No', $al('parti_no')], ['Telefon', $al('sofor_tel')]],
        [['Belge No', (string)ypl_tam($b['belge_no'] ?? null)], ['Ön Plaka', $al('plaka')]],
        [[$subeAyri ? 'Depo / Şube' : 'Depo', $subeAyri ? $depo . ' / ' . $sube : ($depo !== '' ? $depo : $sube)], ['Arka Plaka', $al('dorse')]],
    ];
    $notlar = array_filter([['Açıklama', $al('aciklama')], ['Açıklama 2', $al('aciklama2')], ['Şoför Notu', $al('sofor_not')]], static fn(array $x): bool => $x[1] !== '');
    $kutular = [['Palet', (string)(int)$top['palet'], 'adet'], ['Kasa', $n0($top['adet']), 'adet'], ['Brüt KG', $n0($top['darali']), 'kg'], ['Dara KG', $n0($top['dara']), 'kg'], ['Net KG', $n0($top['safi']), 'kg']];
    // Sağ sütun: ürün → kasa + net, kasa cinsi → kasa, palet tipi → palet (karışık palet tek palet sayılır)
    $urun = $kasa = $tip = $sayilan = [];
    foreach ($b['satirlar'] as $s) {
        $u = $bos((string)$s['stok_ad']);
        $urun[$u] ??= [0.0, 0.0];
        $urun[$u][0] += (float)($s['adet'] ?? 0);
        $urun[$u][1] += (float)($s['safi'] ?? 0);
        $k = $bos((string)$s['ambalaj_ad']);
        $kasa[$k] = ($kasa[$k] ?? 0.0) + (float)($s['adet'] ?? 0);
        $pf = (int)($s['paletfisi_ref'] ?? 0);
        if ($pf > 0 && isset($sayilan[$pf])) continue;
        $sayilan[$pf] = true;
        $t = $bos((string)$s['palet_ad']);
        $tip[$t] = ($tip[$t] ?? 0) + 1;
    }
    $aciklamaVar = array_filter($b['satirlar'], static fn(array $s): bool => trim((string)($s['aciklama'] ?? '')) !== '') !== [];
    // v762: palet fişsiz satır Paletleri Değiştir sayfasında açılır (o sayfanın kapısı burada da geçerli)
    $fzDuzen = $duzenle && function_exists('sebo_ypl_can') && sebo_ypl_can() && sebo_ypl_acik(db()) && sebo_ypl_kapali($b) === '';
    $fzUrl = static fn(array $s): string => $fzDuzen && (int)($s['paletfisi_ref'] ?? 0) === 0 ? 'sebo_yukleme_palet.php?ref=' . $ref . '&satir=' . (int)($s['sebo_ref'] ?? 0) : '';
    $sec = static fn(array $s): string => $duzenle && (int)($s['palet_id'] ?? 0) > 0 ? ' data-palet-sec="' . (int)$s['palet_id'] . '" title="Palet fişini düzenle"'
        : ($fzUrl($s) !== '' ? ' class="row-link" data-href="' . h($fzUrl($s)) . '" title="Fişsiz paleti düzenle"' : '');
    $duz = 'ypl_duzeltildi';
    ?>
<section class="print-sheet view-sheet rv-sebo pt pt-sayfa" data-sebo-ref="<?= $ref ?>">

<?php if ((int)($b['silindi'] ?? 0) === 1 || (int)($b['iptal'] ?? 0) === 1): ?>
<div class="flash flash-error"><?= (int)($b['silindi'] ?? 0) === 1 ? 'Bu araç yüklemesi silinmiş.' : 'Bu araç yüklemesi iptal edilmiş.' ?></div>
<?php endif; ?>

<div class="ysg-ust">
    <div class="ysg-bas">
        <div>
            <div class="ysg-marka">ASYA FRESH</div>
            <div class="ysg-alt-bas">YÜKLEME PLANI</div>
        </div>
        <div class="ysg-bas-sag"><strong><?= h($bos($tarih)) ?></strong><span>Parti: <?= h($bos($al('parti_no'))) ?></span></div>
    </div>
    <dl class="ysg-bilgi">
        <?php foreach ($ust as $satir): foreach ($satir as $sag => [$l, $v]): ?>
        <div<?= $sag ? ' class="ysg-sag"' : '' ?>><dt><?= h($l) ?></dt><dd><?= h($bos($v)) ?><?= $l === 'Firma' && $kod !== '' ? ' <span class="ysg-kod">' . h($kod) . '</span>' : '' ?></dd></div>
        <?php endforeach; endforeach; ?>
        <?php foreach ($notlar as [$l, $v]): ?>
        <div class="ysg-genis"><dt><?= h($l) ?></dt><dd class="rv-notlar"><?= nl2br(h($v)) ?></dd></div>
        <?php endforeach; ?>
    </dl>
    <div class="ysg-kutular">
        <?php foreach ($kutular as [$l, $v, $br]): ?>
        <div class="ysg-kutu<?= $l === 'Net KG' ? ' ysg-kutu-net' : '' ?>"><span><?= h($l) ?></span><strong><?= h($v) ?></strong><small><?= $br ?></small></div>
        <?php endforeach; ?>
    </div>
    <div class="ysg-ust-alt">Ref <?= $ref ?><?php if ($islem !== ''): ?> · son işlem <?= h($islem) ?><?= ($b['kullanici_ad'] ?? '') !== '' ? ' · ' . h((string)$b['kullanici_ad']) : '' ?><?php endif; ?></div>
</div>

<h3 class="section-title">Yükleme Planı</h3>
<?= $tiklanmayan ?>

<div class="rv-layout">
<div class="rv-pallet-col">

<div class="view-table-wrap">
    <table class="print-table view-table rv-sebo-tablo">
        <thead>
        <tr>
            <th class="center">Palet No</th>
            <th>Palet Fişi</th>
            <th>Ürün</th>
            <th>Kasa Cinsi</th>
            <th>Palet Tipi</th>
            <th class="num">Kasa Adeti</th>
            <th class="num">Brüt KG</th>
            <th class="num">Dara KG</th>
            <th class="num">Net KG</th>
            <?php if ($aciklamaVar): ?><th>Açıklama</th><?php endif; ?>
        </tr>
        </thead>
        <tbody>
        <?php if (!$b['satirlar']): ?>
            <tr><td colspan="9" class="muted center">Bu araç yüklemesinde palet satırı yok.</td></tr>
        <?php endif; ?>
        <?php foreach ($b['satirlar'] as $s): ?>
            <tr<?= $sec($s) ?>>
                <td class="center"><?= h((string)($s['satir_no'] ?? '')) ?></td>
                <td class="ysg-fis"><?= ypl_palet_fisi_hucre($s, $fzUrl($s)) . $duz($s) ?></td>
                <td><?= h((string)$s['stok_ad']) ?></td>
                <td><?= h((string)$s['ambalaj_ad']) ?></td>
                <td><?= h((string)$s['palet_ad']) ?></td>
                <td class="num"><?= h($n0($s['adet'] ?? 0)) ?></td>
                <td class="num"><?= h($n0($s['darali'] ?? 0)) ?></td>
                <td class="num"><?= h($n0($s['dara'] ?? 0)) ?></td>
                <td class="num strong"><?= h($n0($s['safi'] ?? 0)) ?></td>
                <?php if ($aciklamaVar): ?><td><?= h((string)($s['aciklama'] ?? '')) ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="view-cards mobile-only">
    <?php if (!$b['satirlar']): ?><p class="muted">Bu araç yüklemesinde palet satırı yok.</p><?php endif; ?>
    <?php foreach ($b['satirlar'] as $s): ?>
        <div class="view-card"<?= $fzUrl($s) === '' ? $sec($s) : '' ?>>
            <div class="vc-head">
                <div class="vc-no">Palet <?= h((string)($s['satir_no'] ?? '')) ?></div>
            </div>
            <div class="vc-grid">
                <div><span>Palet Fişi</span><strong class="ysg-fis"><?= ypl_palet_fisi_hucre($s, $fzUrl($s)) . $duz($s) ?></strong></div>
                <div><span>Ürün</span><strong><?= h($bos((string)$s['stok_ad'])) ?></strong></div>
                <div><span>Kasa Cinsi</span><strong><?= h($bos((string)$s['ambalaj_ad'])) ?></strong></div>
                <div><span>Palet Tipi</span><strong><?= h($bos((string)$s['palet_ad'])) ?></strong></div>
                <?php if (trim((string)($s['aciklama'] ?? '')) !== ''): ?><div class="span-2"><span>Açıklama</span><strong><?= h((string)$s['aciklama']) ?></strong></div><?php endif; ?>
            </div>
            <div class="vc-totals">
                <div class="vc-tot-kasa"><span>Kasa</span><strong><?= h($n0($s['adet'] ?? 0)) ?></strong></div>
                <div class="vc-tot-brut"><span>Brüt KG</span><strong><?= h($n0($s['darali'] ?? 0)) ?></strong></div>
                <div><span>Dara KG</span><strong><?= h($n0($s['dara'] ?? 0)) ?></strong></div>
                <div><span>Net KG</span><strong class="strong"><?= h($n0($s['safi'] ?? 0)) ?></strong></div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
</div><!-- /.rv-pallet-col -->

<?php if ($b['satirlar']): ?>
<div class="rv-materials-col">
    <div class="ysg-ozet-bas">Ürün Cinsi</div>
    <table class="data-table ysg-ozet" data-tablo="urun">
        <thead><tr><th>Ürün</th><th class="num">Kasa</th><th class="num">Net KG</th></tr></thead>
        <tbody><?php foreach ($urun as $ad => [$a, $n]): ?><tr><td><?= h((string)$ad) ?></td><td class="num"><?= h($n0($a)) ?></td><td class="num"><?= h($n0($n)) ?></td></tr><?php endforeach; ?></tbody>
    </table>
    <div class="ysg-ozet-bas">Kasa Cinsi</div>
    <table class="data-table ysg-ozet">
        <thead><tr><th>Kasa Cinsi</th><th class="num">Adet</th></tr></thead>
        <tbody><?php foreach ($kasa as $ad => $a): ?><tr><td><?= h((string)$ad) ?></td><td class="num"><?= h($n0($a)) ?></td></tr><?php endforeach; ?></tbody>
    </table>
    <div class="ysg-ozet-bas">Palet Tipi</div>
    <table class="data-table ysg-ozet">
        <thead><tr><th>Palet Tipi</th><th class="num">Adet</th></tr></thead>
        <tbody><?php foreach ($tip as $ad => $a): ?><tr><td><?= h((string)$ad) ?></td><td class="num"><?= (int)$a ?></td></tr><?php endforeach; ?></tbody>
    </table>
</div>
<?php endif; ?>
</div><!-- /.rv-layout -->
</section>
<?php
}
