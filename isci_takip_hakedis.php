<?php
// =========================================================
// isci_takip_hakedis.php — İşçi Takip: 5. Hakedişler
//
// Ücret tanımlarına göre işçi bazında mesai kırılımı,
// dönem hakediş/ödemesi, genel kalan alacak ve XLSX/CSV çıktı.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/isci_takip_core.php';
require_once __DIR__ . '/config/xlsx_export.php';

$authUser = require_isci_takip('read');
$exportBicim = isset($_GET['xlsx']) ? 'xlsx' : (isset($_GET['csv']) ? 'csv' : '');
if ($exportBicim !== '') {
    require_perm('reports.export');
}

$pdo = db();
$hazir = isci_takip_sayfa_hazir_mi($pdo);
if (!$hazir && $exportBicim !== '') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'İşçi Takip tabloları henüz kurulmamış.';
    exit;
}

$ownerBilgi = isci_takip_owner_coz($pdo);
$ownerUid = (int)$ownerBilgi['owner_uid'];
$createCan = isci_takip_can('create');

$bugun = date('Y-m-d');
$ayBasi = date('Y-m-01');
$tumZaman = ((string)($_GET['tum_zaman'] ?? '')) === '1';

if ($tumZaman) {
    $bas = null;
    $bit = null;
} else {
    if (array_key_exists('baslangic', $_GET)) {
        $basHam = trim((string)$_GET['baslangic']);
        $bas = it_tarih_gecerli($basHam) ? $basHam : null;
    } else {
        $bas = $ayBasi;
    }
    if (array_key_exists('bitis', $_GET)) {
        $bitHam = trim((string)$_GET['bitis']);
        $bit = it_tarih_gecerli($bitHam) ? $bitHam : null;
    } else {
        $bit = $bugun;
    }
    if ($bas !== null && $bit !== null && $bas > $bit) {
        [$bas, $bit] = [$bit, $bas];
    }
    if ($bas === null && $bit === null) {
        $tumZaman = true;
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$pasif = ((string)($_GET['pasif'] ?? '')) === '1';

$filtreSorgu = [];
if (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0) {
    $filtreSorgu['cavus_uid'] = $ownerUid;
}
if ($tumZaman) {
    $filtreSorgu['tum_zaman'] = '1';
} else {
    $filtreSorgu['baslangic'] = $bas ?? '';
    $filtreSorgu['bitis'] = $bit ?? '';
}
if ($q !== '') {
    $filtreSorgu['q'] = $q;
}
if ($pasif) {
    $filtreSorgu['pasif'] = '1';
}

$csvUrl = 'isci_takip_hakedis.php?' . http_build_query($filtreSorgu + ['csv' => '1'], '', '&', PHP_QUERY_RFC3986);
$xlsxUrl = 'isci_takip_hakedis.php?' . http_build_query($filtreSorgu + ['xlsx' => '1'], '', '&', PHP_QUERY_RFC3986);
$yazdirUrl = 'isci_takip_yazdir.php?' . http_build_query(['tip' => 'hakedis'] + $filtreSorgu, '', '&', PHP_QUERY_RFC3986);

$donemMetin = $tumZaman
    ? 'Tüm Zamanlar'
    : (($bas !== null ? fmt_date($bas) : 'Başlangıç') . ' – ' . ($bit !== null ? fmt_date($bit) : 'Bugün'));

$hakedis = [
    'isciler'   => [],
    'toplamlar' => [
        'isci_say'           => 0,
        'tam'                => 0,
        'yarim'              => 0,
        'cift'               => 0,
        'fazla_saat'         => 0,
        'donem_hakedis'      => 0.0,
        'donem_odeme'        => 0.0,
        'genel_hakedis'      => 0.0,
        'toplam_odeme'       => 0.0,
        'genel_kalan_alacak' => 0.0,
        'ucret_eksik_gun'    => 0,
    ],
];

if ($hazir && $ownerUid > 0) {
    $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, [
        'q'           => $q,
        'pasif_dahil' => $pasif,
        'aktif'       => $pasif ? 'tumu' : '1',
    ]);
}

$satirlar = $hakedis['isciler'];
$top = $hakedis['toplamlar'];

if ($exportBicim === 'csv') {
    export_prepare_runtime(256, 120);
    export_audit('isci_takip', 'hakedis', 'csv', count($satirlar), $filtreSorgu);
    $dosya = 'isci_hakedis_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $dosya . '"');
    header('Cache-Control: no-store, private');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $csvPara = static fn(float $v): string => number_format($v, 2, ',', '');
    $csvTemiz = static function (mixed $v): string {
        $s = (string)$v;
        if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) {
            return "'" . $s;
        }
        return $s;
    };
    fputcsv($out, [
        'İşçi', 'İşçi Tipi', 'TC / Kimlik', 'Durum', 'Tam Gün (X)', 'Yarım Gün (Y)', 'Çift Yevmiye (Ç)',
        'Fazla Mesai (sa)', 'Dönem Hakediş (₺)', 'Dönem Ödeme (₺)',
        'Genel Hakediş (₺)', 'Toplam Ödeme (₺)', 'Genel Kalan Alacak (₺)', 'Ücretsiz Gün (Eksik Ücret)',
    ], ';', '"', '\\');
    foreach ($satirlar as $r) {
        fputcsv($out, [
            $csvTemiz($r['ad_soyad']),
            $csvTemiz($r['isci_tipi_ad'] ?? ''),
            $csvTemiz(it_kimlik_goster($r, false)),
            (int)$r['aktif'] === 1 ? 'Aktif' : 'Pasif',
            (int)$r['tam'],
            (int)$r['yarim'],
            (int)$r['cift'],
            (int)$r['fazla_saat'],
            $csvPara((float)$r['donem_hakedis']),
            $csvPara((float)$r['donem_odeme']),
            $csvPara((float)$r['genel_hakedis']),
            $csvPara((float)$r['toplam_odeme']),
            $csvPara((float)$r['genel_kalan_alacak']),
            (int)$r['ucret_eksik_gun'],
        ], ';', '"', '\\');
    }
    fputcsv($out, [
        'TOPLAM', '', '', count($satirlar) . ' işçi',
        (int)$top['tam'], (int)$top['yarim'], (int)$top['cift'], (int)$top['fazla_saat'],
        $csvPara((float)$top['donem_hakedis']),
        $csvPara((float)$top['donem_odeme']),
        $csvPara((float)$top['genel_hakedis']),
        $csvPara((float)$top['toplam_odeme']),
        $csvPara((float)$top['genel_kalan_alacak']),
        (int)$top['ucret_eksik_gun'],
    ], ';', '"', '\\');
    fclose($out);
    exit;
}

if ($exportBicim === 'xlsx') {
    export_audit('isci_takip', 'hakedis', 'xlsx', count($satirlar), $filtreSorgu);
    $xlsxSatirlar = [];
    foreach ($satirlar as $r) {
        $xlsxSatirlar[] = [
            (string)$r['ad_soyad'],
            (string)($r['isci_tipi_ad'] ?? ''),
            it_kimlik_goster($r, false),
            (int)$r['aktif'] === 1 ? 'Aktif' : 'Pasif',
            (int)$r['tam'],
            (int)$r['yarim'],
            (int)$r['cift'],
            (int)$r['fazla_saat'],
            (float)$r['donem_hakedis'],
            (float)$r['donem_odeme'],
            (float)$r['genel_hakedis'],
            (float)$r['toplam_odeme'],
            (float)$r['genel_kalan_alacak'],
            (int)$r['ucret_eksik_gun'],
        ];
    }
    $sayfa = [
        'ad'       => 'Hakedişler',
        'baslik'   => 'İşçi Hakediş Özeti — ' . (string)$ownerBilgi['owner_ad'],
        'aciklama' => 'Dönem: ' . $donemMetin . ($q !== '' ? ' · Arama: ' . $q : '') . ($pasif ? ' · Pasif işçiler dahil' : ' · Yalnız aktif işçiler'),
        'bilgi'    => [
            ['Çavuş', (string)$ownerBilgi['owner_ad'], 'metin'],
            ['Dönem', $donemMetin, 'metin'],
            ['İşçi Sayısı', count($satirlar), 'tamsayi'],
            ['Dönem Hakediş', (float)$top['donem_hakedis'], 'tutar'],
            ['Dönem Ödeme', (float)$top['donem_odeme'], 'tutar'],
            ['Genel Kalan Alacak', (float)$top['genel_kalan_alacak'], 'tutar'],
        ],
        'sutunlar' => [
            ['baslik' => 'İşçi', 'tip' => 'metin'],
            ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
            ['baslik' => 'TC / Kimlik', 'tip' => 'metin'],
            ['baslik' => 'Durum', 'tip' => 'metin'],
            ['baslik' => 'Tam (X)', 'tip' => 'tamsayi', 'topla' => true],
            ['baslik' => 'Yarım (Y)', 'tip' => 'tamsayi', 'topla' => true],
            ['baslik' => 'Çift (Ç)', 'tip' => 'tamsayi', 'topla' => true],
            ['baslik' => 'Fazla (sa)', 'tip' => 'tamsayi', 'topla' => true],
            ['baslik' => 'Dönem Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
            ['baslik' => 'Dönem Ödeme (₺)', 'tip' => 'tutar', 'topla' => true],
            ['baslik' => 'Genel Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
            ['baslik' => 'Toplam Ödeme (₺)', 'tip' => 'tutar', 'topla' => true],
            ['baslik' => 'Genel Kalan Alacak (₺)', 'tip' => 'tutar', 'topla' => true],
            ['baslik' => 'Ücretsiz Gün', 'tip' => 'tamsayi', 'topla' => true],
        ],
        'satirlar' => $xlsxSatirlar,
        'toplam'   => true,
    ];
    xlsx_indir('isci_hakedis_' . date('Y-m-d') . '.xlsx', [$sayfa], $csvUrl, ['baslik' => 'İşçi Hakedişleri', 'yazar' => 'İşçi Takip']);
}

$bakiyeSinifi = static function (float $v): string {
    if ($v > 0.005) {
        return 'it-bakiye-alacak';
    }
    if ($v < -0.005) {
        return 'it-bakiye-avans';
    }
    return 'it-bakiye-denk';
};

$kpiAlacakDurum = (float)$top['genel_kalan_alacak'] > 0.005
    ? 'is-tehlike'
    : ((float)$top['genel_kalan_alacak'] < -0.005 ? 'is-ana' : 'is-basari');

$buAyAktif = !$tumZaman && $bas === $ayBasi && $bit === $bugun;
$buAyHref = 'isci_takip_hakedis.php?' . http_build_query(array_filter([
    'cavus_uid' => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
    'baslangic' => $ayBasi,
    'bitis'     => $bugun,
    'q'         => $q !== '' ? $q : null,
    'pasif'     => $pasif ? '1' : null,
], static fn($v): bool => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);

$tumZamanHref = 'isci_takip_hakedis.php?' . http_build_query(array_filter([
    'cavus_uid' => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
    'tum_zaman' => '1',
    'q'         => $q !== '' ? $q : null,
    'pasif'     => $pasif ? '1' : null,
], static fn($v): bool => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);

render_header('Hakedişler');
?>
<link rel="stylesheet" href="assets/isci_takip.css?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1 ?>">
<style>
.it-hizli-filtre{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px}
.it-kpi-alt{font-size:.8rem;color:var(--muted);margin-top:4px}
.it-isci-link{font-weight:600;color:var(--primary)}
.it-tip-etiket{font-size:.7rem;padding:2px 7px;vertical-align:middle}
.it-bakiye-alacak{color:var(--danger);font-weight:700}
.it-bakiye-avans{color:var(--primary);font-weight:700}
.it-bakiye-denk{color:var(--success);font-weight:700}
</style>
<script defer src="assets/isci_takip.js?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1 ?>"></script>
<?php render_flash(); ?>

<div class="it-sayfa it-kok" id="itHakedisKok" data-it-cavus-uid="<?= (int)$ownerUid ?>">
    <?php isci_takip_ust_bar('hakedis', 'Hakedişler', $ownerBilgi, 'Ücret tanımlarına göre işçi mesai hakedişleri ve kalan alacaklar'); ?>

    <?php if (!$hazir): ?>
        <?php isci_takip_kurulum_uyari_ciz(); ?>
    <?php else: ?>

        <section class="card">
            <div class="it-hizli-filtre">
                <a href="<?= h($buAyHref) ?>" class="pill<?= $buAyAktif ? ' active' : '' ?>">Bu Ay</a>
                <a href="<?= h($tumZamanHref) ?>" class="pill<?= $tumZaman ? ' active' : '' ?>">Tüm Zamanlar</a>
            </div>

            <form method="get" action="isci_takip_hakedis.php" id="itHakedisFiltreForm" class="it-filtre-bar">
                <?php if (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0): ?>
                    <input type="hidden" name="cavus_uid" value="<?= (int)$ownerUid ?>">
                <?php endif; ?>
                <div class="it-filtre-alan">
                    <label for="itHakBas">Başlangıç</label>
                    <input type="date" id="itHakBas" name="baslangic" value="<?= h($tumZaman ? '' : ($bas ?? '')) ?>">
                </div>
                <div class="it-filtre-alan">
                    <label for="itHakBit">Bitiş</label>
                    <input type="date" id="itHakBit" name="bitis" value="<?= h($tumZaman ? '' : ($bit ?? '')) ?>">
                </div>
                <div class="it-filtre-alan">
                    <label for="itHakAra">İşçi Ara</label>
                    <input type="search" id="itHakAra" name="q" value="<?= h($q) ?>" placeholder="Ad soyad, tip, kimlik veya telefon...">
                </div>
                <div class="it-filtre-eylem">
                    <label class="switch">
                        <input type="checkbox" name="pasif" value="1"<?= $pasif ? ' checked' : '' ?>>
                        <span>Pasifleri dahil et</span>
                    </label>
                </div>
                <div class="it-filtre-eylem">
                    <button type="submit" class="btn btn-primary">Filtrele</button>
                    <?php if ($q !== '' || $pasif || !$buAyAktif): ?>
                        <a href="isci_takip_hakedis.php<?= !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '' ?>" class="btn btn-ghost">Bu Aya Dön</a>
                    <?php endif; ?>
                    <?= export_menu($csvUrl, $xlsxUrl, 'Excel İndir', 'btn btn-ghost') ?>
                    <a href="<?= h($yazdirUrl) ?>" target="_blank" rel="noopener" class="btn btn-ghost">🖨️ Yazdır</a>
                </div>
            </form>
        </section>

        <div class="it-kpi-grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr))">
            <div class="it-kpi-kutu">
                <span class="it-kpi-etiket"><?= $tumZaman ? 'Toplam Hakediş' : 'Dönem Hakediş' ?></span>
                <strong class="it-kpi-deger"><?= h(it_para_fmt((float)$top['donem_hakedis'])) ?></strong>
                <div class="it-kpi-alt">
                    <?= (int)$top['tam'] ?> Tam · <?= (int)$top['yarim'] ?> Yarım · <?= (int)$top['cift'] ?> Çift · <?= (int)$top['fazla_saat'] ?> sa FM
                </div>
            </div>

            <div class="it-kpi-kutu is-basari">
                <span class="it-kpi-etiket"><?= $tumZaman ? 'Yapılan Ödeme' : 'Dönem Ödeme' ?></span>
                <strong class="it-kpi-deger"><?= h(it_para_fmt((float)$top['donem_odeme'])) ?></strong>
                <div class="it-kpi-alt">Tüm zamanlar toplamı: <?= h(it_para_fmt((float)$top['toplam_odeme'])) ?></div>
            </div>

            <div class="it-kpi-kutu <?= h($kpiAlacakDurum) ?>">
                <span class="it-kpi-etiket">Genel Kalan Alacak</span>
                <strong class="it-kpi-deger"><?= h(it_para_fmt((float)$top['genel_kalan_alacak'])) ?></strong>
                <div class="it-kpi-alt">
                    <?= (float)$top['genel_kalan_alacak'] > 0.005 ? 'İşçilere ödenecek bakiye' : ((float)$top['genel_kalan_alacak'] < -0.005 ? 'Avans / fazla ödeme' : 'Hesaplar denk') ?>
                </div>
            </div>

            <?php if ((int)$top['ucret_eksik_gun'] > 0): ?>
            <div class="it-kpi-kutu is-uyari">
                <span class="it-kpi-etiket">Eksik Ücretli Gün</span>
                <strong class="it-kpi-deger"><?= (int)$top['ucret_eksik_gun'] ?> gün</strong>
                <div class="it-kpi-alt">
                    Fiyat tanımlı değil. <a href="isci_takip_ucret.php<?= !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '' ?>">Ücret Girişi →</a>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <section class="card">
            <div class="card-head">
                <h2>İşçi Hakediş Listesi</h2>
                <span class="muted"><?= h($donemMetin) ?> · <?= count($satirlar) ?> işçi</span>
            </div>

            <?php if ($satirlar === []): ?>
                <div class="empty">
                    <p>Seçilen kriterlere uygun işçi bulunamadı. Tarih aralığını genişletin, arama kutusunu temizleyin veya pasif işçileri dahil edin.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table tablo-kart it-tablo">
                        <thead>
                            <tr>
                                <th>İşçi</th>
                                <th class="num">Tam (X)</th>
                                <th class="num">Yarım (Y)</th>
                                <th class="num">Çift (Ç)</th>
                                <th class="num">Fazla (sa)</th>
                                <th class="num">Dönem Hakediş</th>
                                <th class="num">Dönem Ödeme</th>
                                <th class="num">Genel Kalan Alacak</th>
                                <th class="actions-col">İşlem</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($satirlar as $r):
                                $iid = (int)$r['isci_id'];
                                $kalan = (float)$r['genel_kalan_alacak'];
                                $cariParam = ['isci_id' => $iid];
                                if (!$tumZaman) {
                                    if ($bas !== null) {
                                        $cariParam['baslangic'] = $bas;
                                    }
                                    if ($bit !== null) {
                                        $cariParam['bitis'] = $bit;
                                    }
                                }
                                if (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0) {
                                    $cariParam['cavus_uid'] = $ownerUid;
                                }
                                $cariLink = 'isci_takip_cari.php?' . http_build_query($cariParam, '', '&', PHP_QUERY_RFC3986);
                                $odemeParam = ['isci_id' => $iid];
                                if (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0) {
                                    $odemeParam['cavus_uid'] = $ownerUid;
                                }
                                $odemeLink = 'isci_takip_odeme.php?' . http_build_query($odemeParam, '', '&', PHP_QUERY_RFC3986);
                            ?>
                                <tr>
                                    <td>
                                        <a href="<?= h($cariLink) ?>" class="it-isci-link"><strong><?= h($r['ad_soyad']) ?></strong></a>
                                        <?php if (!empty($r['isci_tipi_ad'])): ?>
                                            <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h((string)$r['isci_tipi_ad']) ?></span>
                                        <?php endif; ?>
                                        <?php if ((int)$r['aktif'] === 0): ?>
                                            <span class="it-rozet it-rozet-pasif">Pasif</span>
                                        <?php endif; ?>
                                        <?php if ((int)$r['ucret_eksik_gun'] > 0): ?>
                                            <span class="it-rozet it-rozet-uyari"><?= (int)$r['ucret_eksik_gun'] ?> gün ücretsiz</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><?= (int)$r['tam'] ?></td>
                                    <td class="num"><?= (int)$r['yarim'] ?></td>
                                    <td class="num"><?= (int)$r['cift'] ?></td>
                                    <td class="num"><?= (int)$r['fazla_saat'] ?></td>
                                    <td class="num"><?= h(it_para_fmt((float)$r['donem_hakedis'])) ?></td>
                                    <td class="num"><?= h(it_para_fmt((float)$r['donem_odeme'])) ?></td>
                                    <td class="num <?= h($bakiyeSinifi($kalan)) ?>"><?= h(it_para_fmt($kalan)) ?></td>
                                    <td class="actions-col">
                                        <span class="it-islem-grup">
                                            <?php if ($createCan): ?>
                                                <a href="<?= h($odemeLink) ?>" class="btn btn-sm">Ödeme</a>
                                            <?php endif; ?>
                                            <a href="<?= h($cariLink) ?>" class="btn btn-sm btn-ghost">Cari</a>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th>TOPLAM (<?= count($satirlar) ?> işçi)</th>
                                <td class="num"><strong><?= (int)$top['tam'] ?></strong></td>
                                <td class="num"><strong><?= (int)$top['yarim'] ?></strong></td>
                                <td class="num"><strong><?= (int)$top['cift'] ?></strong></td>
                                <td class="num"><strong><?= (int)$top['fazla_saat'] ?></strong></td>
                                <td class="num"><strong><?= h(it_para_fmt((float)$top['donem_hakedis'])) ?></strong></td>
                                <td class="num"><strong><?= h(it_para_fmt((float)$top['donem_odeme'])) ?></strong></td>
                                <td class="num <?= h($bakiyeSinifi((float)$top['genel_kalan_alacak'])) ?>">
                                    <strong><?= h(it_para_fmt((float)$top['genel_kalan_alacak'])) ?></strong>
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </section>

    <?php endif; ?>
</div>

<?php render_footer(); ?>
