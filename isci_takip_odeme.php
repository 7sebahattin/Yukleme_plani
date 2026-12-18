<?php
// =========================================================
// isci_takip_odeme.php — İşçi Takip: 6. İşçi Ödeme Girişi
//
// Tüm işçilerin güncel hakediş / ödeme / kalan alacak özetini
// listeler; satıra veya düğmeye basınca ödeme modalını açar.
// Alt bölümde son ödemeler listesi, filtreler, XLSX/CSV ve iptal yer alır.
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
$deleteCan = isci_takip_can('delete');

$q = trim((string)($_GET['q'] ?? ''));
$sadeceAktif = ((string)($_GET['aktif'] ?? '')) === '1';
$basHam = trim((string)($_GET['baslangic'] ?? ''));
$bitHam = trim((string)($_GET['bitis'] ?? ''));
$bas = it_tarih_gecerli($basHam) ? $basHam : '';
$bit = it_tarih_gecerli($bitHam) ? $bitHam : '';
if ($bas !== '' && $bit !== '' && $bas > $bit) {
    [$bas, $bit] = [$bit, $bas];
}

$odemeTipleri = it_odeme_tipleri();
$odemeTipF = strtoupper(trim((string)($_GET['odeme_tipi'] ?? '')));
if (!isset($odemeTipleri[$odemeTipF])) {
    $odemeTipF = '';
}
$durumF = trim((string)($_GET['durum'] ?? 'tumu'));
if (!in_array($durumF, ['tumu', 'gecerli', 'iptal'], true)) {
    $durumF = 'tumu';
}

$seciliIsciId = max(0, (int)($_GET['isci_id'] ?? 0));

$sayfaParam = array_filter([
    'cavus_uid'  => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
    'q'          => $q !== '' ? $q : null,
    'aktif'      => $sadeceAktif ? '1' : null,
    'baslangic'  => $bas !== '' ? $bas : null,
    'bitis'      => $bit !== '' ? $bit : null,
    'odeme_tipi' => $odemeTipF !== '' ? $odemeTipF : null,
    'durum'      => $durumF !== 'tumu' ? $durumF : null,
], static fn($v): bool => $v !== null && $v !== '');

$geriUrl = 'isci_takip_odeme.php' . ($sayfaParam ? ('?' . http_build_query($sayfaParam, '', '&', PHP_QUERY_RFC3986)) : '');
$csvUrl = 'isci_takip_odeme.php?' . http_build_query($sayfaParam + ['csv' => '1'], '', '&', PHP_QUERY_RFC3986);
$xlsxUrl = 'isci_takip_odeme.php?' . http_build_query($sayfaParam + ['xlsx' => '1'], '', '&', PHP_QUERY_RFC3986);

$isciler = [];
$odemeler = [];
$seciliIsci = null;

if ($hazir && $ownerUid > 0) {
    $hakedis = it_hakedis_ozet($pdo, $ownerUid, null, null, ['pasif_dahil' => true]);
    $tumIsciSatirlari = $hakedis['isciler'];

    foreach ($tumIsciSatirlari as $r) {
        if ($seciliIsciId > 0 && (int)$r['isci_id'] === $seciliIsciId) {
            $seciliIsci = $r;
        }
        if ($q !== '') {
            $qKucuk = tr_kucuk($q);
            $eslesti = str_contains(tr_kucuk((string)$r['ad_soyad']), $qKucuk)
                || str_contains(tr_kucuk((string)($r['isci_tipi_ad'] ?? '')), $qKucuk)
                || str_contains((string)$r['tc'], $q)
                || str_contains(tr_kucuk((string)($r['pasaport_no'] ?? '')), $qKucuk)
                || str_contains((string)$r['telefon'], $q);
            if (!$eslesti) {
                continue;
            }
        }
        $isciler[] = $r;
    }

    $odemeler = it_odeme_listele($pdo, $ownerUid, [
        'baslangic'  => $bas,
        'bitis'      => $bit,
        'odeme_tipi' => $odemeTipF,
        'durum'      => $durumF,
        'q'          => $q,
    ]);
}

$gecerliSay = 0;
$gecerliToplam = 0.0;
$iptalSay = 0;
foreach ($odemeler as $o) {
    if ((string)$o['durum'] === 'gecerli') {
        $gecerliSay++;
        $gecerliToplam = round($gecerliToplam + (float)$o['tutar'], 2);
    } else {
        $iptalSay++;
    }
}

if ($exportBicim === 'csv') {
    export_prepare_runtime(256, 120);
    export_audit('isci_takip', 'odemeler', 'csv', count($odemeler), $sayfaParam);
    $dosya = 'isci_odemeler_' . date('Y-m-d') . '.csv';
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
    fputcsv($out, ['Tarih', 'İşçi', 'İşçi Tipi', 'TC / Kimlik', 'Ödeme Tipi', 'Tutar (₺)', 'Açıklama', 'Durum', 'İptal Nedeni'], ';', '"', '\\');
    foreach ($odemeler as $o) {
        $kimlikCsv = it_kimlik_goster([
            'tc'          => $o['isci_tc'] ?? '',
            'yabanci'     => $o['isci_yabanci'] ?? 0,
            'pasaport_no' => $o['isci_pasaport_no'] ?? null,
        ], false);
        fputcsv($out, [
            fmt_date((string)$o['odeme_tarihi']),
            $csvTemiz($o['isci_ad_soyad'] ?? ('İŞÇİ #' . (int)$o['isci_id'])),
            $csvTemiz($o['isci_tipi_ad'] ?? ''),
            $csvTemiz($kimlikCsv),
            $csvTemiz($o['odeme_tipi_ad']),
            $csvPara((float)$o['tutar']),
            $csvTemiz($o['aciklama'] ?? ''),
            (string)$o['durum'] === 'gecerli' ? 'Geçerli' : 'İptal',
            $csvTemiz($o['iptal_nedeni'] ?? ''),
        ], ';', '"', '\\');
    }
    fclose($out);
    exit;
}

if ($exportBicim === 'xlsx') {
    export_audit('isci_takip', 'odemeler', 'xlsx', count($odemeler), $sayfaParam);
    $xlsxSatirlar = [];
    foreach ($odemeler as $o) {
        $kimlikXlsx = it_kimlik_goster([
            'tc'          => $o['isci_tc'] ?? '',
            'yabanci'     => $o['isci_yabanci'] ?? 0,
            'pasaport_no' => $o['isci_pasaport_no'] ?? null,
        ], false);
        $xlsxSatirlar[] = [
            (string)$o['odeme_tarihi'],
            (string)($o['isci_ad_soyad'] ?? ('İŞÇİ #' . (int)$o['isci_id'])),
            (string)($o['isci_tipi_ad'] ?? ''),
            $kimlikXlsx,
            (string)$o['odeme_tipi_ad'],
            (float)$o['tutar'],
            (string)($o['aciklama'] ?? ''),
            (string)$o['durum'] === 'gecerli' ? 'Geçerli' : 'İptal',
            (string)($o['iptal_nedeni'] ?? ''),
        ];
    }
    $filtreMetin = [];
    if ($bas !== '' || $bit !== '') {
        $filtreMetin[] = 'Tarih: ' . ($bas !== '' ? fmt_date($bas) : '…') . ' – ' . ($bit !== '' ? fmt_date($bit) : '…');
    }
    if ($odemeTipF !== '') {
        $filtreMetin[] = 'Tip: ' . ($odemeTipleri[$odemeTipF] ?? $odemeTipF);
    }
    if ($durumF !== 'tumu') {
        $filtreMetin[] = 'Durum: ' . ($durumF === 'gecerli' ? 'Geçerli' : 'İptal');
    }
    if ($q !== '') {
        $filtreMetin[] = 'Arama: ' . $q;
    }

    $sayfa = [
        'ad'       => 'Ödemeler',
        'baslik'   => 'İşçi Ödemeleri — ' . (string)$ownerBilgi['owner_ad'],
        'aciklama' => $filtreMetin ? implode(' · ', $filtreMetin) : 'Tüm ödemeler',
        'bilgi'    => [
            ['Çavuş', (string)$ownerBilgi['owner_ad'], 'metin'],
            ['Toplam Kayıt', count($odemeler), 'tamsayi'],
            ['Geçerli Ödeme Adedi', $gecerliSay, 'tamsayi'],
            ['Geçerli Ödeme Toplamı', $gecerliToplam, 'tutar'],
        ],
        'sutunlar' => [
            ['baslik' => 'Tarih', 'tip' => 'tarih'],
            ['baslik' => 'İşçi', 'tip' => 'metin'],
            ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
            ['baslik' => 'TC / Kimlik', 'tip' => 'metin'],
            ['baslik' => 'Ödeme Tipi', 'tip' => 'metin'],
            ['baslik' => 'Tutar (₺)', 'tip' => 'tutar', 'topla' => $durumF === 'gecerli'],
            ['baslik' => 'Açıklama', 'tip' => 'metin'],
            ['baslik' => 'Durum', 'tip' => 'metin'],
            ['baslik' => 'İptal Nedeni', 'tip' => 'metin'],
        ],
        'satirlar' => $xlsxSatirlar,
        'toplam'   => $durumF === 'gecerli',
    ];
    xlsx_indir('isci_odemeler_' . date('Y-m-d') . '.xlsx', [$sayfa], $csvUrl, ['baslik' => 'İşçi Ödemeleri', 'yazar' => 'İşçi Takip']);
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

$bugun = date('Y-m-d');
$otomatikIsciId = ($createCan && $seciliIsci !== null) ? (int)$seciliIsci['isci_id'] : 0;

render_header('İşçi Ödeme Girişi');
?>
<link rel="stylesheet" href="assets/isci_takip.css?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1 ?>">
<style>
.it-isci-link{font-weight:600;color:var(--primary)}
.it-tip-etiket{font-size:.7rem;padding:2px 7px;vertical-align:middle}
.it-bakiye-alacak{color:var(--danger);font-weight:700}
.it-bakiye-avans{color:var(--primary);font-weight:700}
.it-bakiye-denk{color:var(--success);font-weight:700}
.it-odeme-satir{cursor:pointer}
#itOdemeModal .pm-close{min-width:38px;min-height:38px;display:inline-flex;align-items:center;justify-content:center}
</style>
<script defer src="assets/isci_takip.js?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1 ?>"></script>
<?php render_flash(); ?>

<div class="it-sayfa it-kok" id="itOdemeKok" data-it-cavus-uid="<?= (int)$ownerUid ?>" data-it-otomatik-isci="<?= $otomatikIsciId ?>">
    <?php isci_takip_ust_bar('odeme', 'İşçi Ödeme Girişi', $ownerBilgi, 'İşçiye tıklayarak ödeme veya avans girişi yapın'); ?>

    <?php if (!$hazir): ?>
        <?php isci_takip_kurulum_uyari_ciz(); ?>
    <?php else: ?>

        <section class="card">
            <form method="get" action="isci_takip_odeme.php" id="itOdemeFiltreForm" class="it-filtre-bar">
                <?php if (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0): ?>
                    <input type="hidden" name="cavus_uid" value="<?= (int)$ownerUid ?>">
                <?php endif; ?>
                <div class="it-filtre-alan">
                    <label for="itOdemeAra">İşçi / Açıklama Ara</label>
                    <input type="search" id="itOdemeAra" name="q" value="<?= h($q) ?>" placeholder="İşçi adı yazın..." autocomplete="off">
                </div>
                <div class="it-filtre-alan">
                    <label for="itOdemeBas">Ödeme Başlangıç</label>
                    <input type="date" id="itOdemeBas" name="baslangic" value="<?= h($bas) ?>">
                </div>
                <div class="it-filtre-alan">
                    <label for="itOdemeBit">Ödeme Bitiş</label>
                    <input type="date" id="itOdemeBit" name="bitis" value="<?= h($bit) ?>">
                </div>
                <div class="it-filtre-alan">
                    <label for="itOdemeTipFiltre">Ödeme Tipi</label>
                    <select id="itOdemeTipFiltre" name="odeme_tipi">
                        <option value="">Tümü</option>
                        <?php foreach ($odemeTipleri as $kod => $etiket): ?>
                            <option value="<?= h($kod) ?>"<?= $odemeTipF === $kod ? ' selected' : '' ?>><?= h($etiket) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="it-filtre-alan">
                    <label for="itOdemeDurumFiltre">Ödeme Durumu</label>
                    <select id="itOdemeDurumFiltre" name="durum">
                        <option value="tumu"<?= $durumF === 'tumu' ? ' selected' : '' ?>>Tümü</option>
                        <option value="gecerli"<?= $durumF === 'gecerli' ? ' selected' : '' ?>>Yalnız Geçerli</option>
                        <option value="iptal"<?= $durumF === 'iptal' ? ' selected' : '' ?>>Yalnız İptal</option>
                    </select>
                </div>
                <div class="it-filtre-eylem">
                    <label class="switch">
                        <input type="checkbox" id="itOdemeYalnizAktif" name="aktif" value="1"<?= $sadeceAktif ? ' checked' : '' ?>>
                        <span>Yalnız aktifler</span>
                    </label>
                </div>
                <div class="it-filtre-eylem">
                    <button type="submit" class="btn">Filtrele</button>
                    <?php if ($q !== '' || $sadeceAktif || $bas !== '' || $bit !== '' || $odemeTipF !== '' || $durumF !== 'tumu'): ?>
                        <a href="isci_takip_odeme.php<?= !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '' ?>" class="btn btn-ghost">Temizle</a>
                    <?php endif; ?>
                    <?= export_menu($csvUrl, $xlsxUrl, 'Excel İndir', 'btn btn-ghost') ?>
                </div>
            </form>
        </section>

        <section class="card">
            <div class="card-head">
                <h2>İşçi Bakiyeleri</h2>
                <span class="muted"><?= count($isciler) ?> işçi · Satıra tıklayarak ödeme girebilirsiniz</span>
            </div>

            <?php if ($isciler === []): ?>
                <div class="empty">
                    <p>Listelenecek işçi bulunamadı. Arama kriterini temizleyin veya <a href="isci_takip_ekle.php">İşçi Ekle</a> sayfasından işçi ekleyin.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table tablo-kart it-tablo">
                        <thead>
                            <tr>
                                <th>İşçi</th>
                                <th class="num">Toplam Hakediş</th>
                                <th class="num">Toplam Ödeme</th>
                                <th class="num">Kalan Alacak</th>
                                <th class="actions-col">İşlem</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($isciler as $r):
                                $iid = (int)$r['isci_id'];
                                $kalan = (float)$r['kalan_alacak'];
                                $kalanStr = it_para_fmt($kalan);
                                $aktifMi = (int)$r['aktif'] === 1;
                                $gizliMi = $sadeceAktif && !$aktifMi;
                                $cariLink = 'isci_takip_cari.php?' . http_build_query(array_filter([
                                    'isci_id'   => $iid,
                                    'cavus_uid' => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
                                ], static fn($v): bool => $v !== null), '', '&', PHP_QUERY_RFC3986);
                            ?>
                                <tr class="it-odeme-satir"
                                    data-it-odeme-satir
                                    data-isim="<?= h($r['ad_soyad'] . (!empty($r['isci_tipi_ad']) ? ' ' . $r['isci_tipi_ad'] : '')) ?>"
                                    data-aktif="<?= $aktifMi ? '1' : '0' ?>"<?= $gizliMi ? ' hidden' : '' ?>>
                                    <td>
                                        <strong><?= h($r['ad_soyad']) ?></strong>
                                        <?php if (!empty($r['isci_tipi_ad'])): ?>
                                            <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h((string)$r['isci_tipi_ad']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!$aktifMi): ?>
                                            <span class="it-rozet it-rozet-pasif">Pasif</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num"><?= h(it_para_fmt((float)$r['genel_hakedis'])) ?></td>
                                    <td class="num"><?= h(it_para_fmt((float)$r['toplam_odeme'])) ?></td>
                                    <td class="num <?= h($bakiyeSinifi($kalan)) ?>"><?= h($kalanStr) ?></td>
                                    <td class="actions-col">
                                        <span class="it-islem-grup">
                                            <?php if ($createCan): ?>
                                                <button type="button"
                                                        class="btn btn-sm btn-secondary"
                                                        data-it-odeme-ac
                                                        data-isci-id="<?= $iid ?>"
                                                        data-isci-isim="<?= h($r['ad_soyad']) ?>"
                                                        data-isim="<?= h($r['ad_soyad']) ?>"
                                                        data-kalan="<?= h($kalanStr) ?>">Ödeme Gir</button>
                                            <?php endif; ?>
                                            <a href="<?= h($cariLink) ?>" class="btn btn-sm btn-ghost">Cari</a>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card" id="itSonOdemeler">
            <div class="card-head">
                <h2>Son Ödemeler</h2>
                <span class="muted">
                    <?= count($odemeler) ?> kayıt · Geçerli toplam: <strong><?= h(it_para_fmt($gecerliToplam)) ?></strong>
                    <?php if ($iptalSay > 0): ?> · <?= $iptalSay ?> iptal<?php endif; ?>
                </span>
            </div>

            <?php if ($odemeler === []): ?>
                <div class="empty">
                    <p>Seçilen filtrelere uygun ödeme kaydı bulunamadı.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table tablo-kart it-tablo">
                        <thead>
                            <tr>
                                <th>Tarih</th>
                                <th>İşçi</th>
                                <th>Ödeme Tipi</th>
                                <th class="num">Tutar</th>
                                <th>Açıklama</th>
                                <th>Durum</th>
                                <?php if ($deleteCan): ?><th class="actions-col">İşlem</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($odemeler as $o):
                                $gecerliMi = (string)$o['durum'] === 'gecerli';
                                $oiid = (int)$o['isci_id'];
                                $oIsciAd = (string)($o['isci_ad_soyad'] ?? ('İŞÇİ #' . $oiid));
                                $oCariLink = 'isci_takip_cari.php?' . http_build_query(array_filter([
                                    'isci_id'   => $oiid,
                                    'cavus_uid' => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
                                ], static fn($v): bool => $v !== null), '', '&', PHP_QUERY_RFC3986);
                            ?>
                                <tr class="<?= $gecerliMi ? '' : 'it-odeme-iptal-satir' ?>">
                                    <td><strong><?= h(fmt_date((string)$o['odeme_tarihi'])) ?></strong></td>
                                    <td>
                                        <a href="<?= h($oCariLink) ?>" class="it-isci-link"><?= h($oIsciAd) ?></a>
                                        <?php if (!empty($o['isci_tipi_ad'])): ?>
                                            <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h((string)$o['isci_tipi_ad']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="it-rozet it-rozet-cift"><?= h((string)$o['odeme_tipi_ad']) ?></span></td>
                                    <td class="num"><strong><?= h(it_para_fmt((float)$o['tutar'])) ?></strong></td>
                                    <td>
                                        <?= ($o['aciklama'] !== null && $o['aciklama'] !== '') ? h((string)$o['aciklama']) : '<span class="muted">—</span>' ?>
                                        <?php if (!$gecerliMi && !empty($o['iptal_nedeni'])): ?>
                                            <small class="muted"> · İptal nedeni: <?= h((string)$o['iptal_nedeni']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="it-rozet <?= $gecerliMi ? 'it-rozet-aktif' : 'it-rozet-borc' ?>">
                                            <?= $gecerliMi ? 'Geçerli' : 'İptal' ?>
                                        </span>
                                    </td>
                                    <?php if ($deleteCan): ?>
                                        <td class="actions-col">
                                            <?php if ($gecerliMi): ?>
                                                <button type="button"
                                                        class="btn btn-sm btn-danger"
                                                        data-it-odeme-iptal
                                                        data-odeme-id="<?= (int)$o['id'] ?>"
                                                        data-etiket="<?= h($oIsciAd . ' · ' . it_para_fmt((float)$o['tutar'])) ?>">İptal</button>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th>GEÇERLİ TOPLAM (<?= $gecerliSay ?>)</th>
                                <td></td>
                                <td></td>
                                <td class="num"><strong><?= h(it_para_fmt($gecerliToplam)) ?></strong></td>
                                <td></td>
                                <td></td>
                                <?php if ($deleteCan): ?><td></td><?php endif; ?>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($createCan): ?>
        <div id="itOdemeModal" class="pm-overlay" role="dialog" aria-modal="true" aria-labelledby="itOdemeIsciBaslik" hidden>
            <div class="pm-dialog">
                <form method="post" action="isci_takip_kaydet.php" id="itOdemeForm">
                    <div class="pm-header">
                        <h2 class="pm-title" id="itOdemeIsciBaslik">Ödeme Girişi</h2>
                        <button type="button" class="pm-close" data-it-modal-kapat aria-label="Kapat">×</button>
                    </div>
                    <div class="pm-body">
                        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="odeme_kaydet">
                        <input type="hidden" name="cavus_uid" value="<?= (int)$ownerUid ?>">
                        <input type="hidden" name="geri" value="<?= h($geriUrl) ?>">
                        <input type="hidden" name="isci_id" id="itOdemeIsciId" value="">

                        <div id="itOdemeHata" class="it-modal-hata" role="alert" hidden></div>

                        <div class="pm-calc">
                            <div class="pm-calc-item">
                                <div class="pm-calc-label">Güncel Bakiye</div>
                                <div class="pm-calc-val" id="itOdemeKalanBilgi">0,00 ₺</div>
                            </div>
                        </div>

                        <div class="it-form-grid">
                            <div class="it-alan">
                                <label for="itOdemeTarih">Ödeme Tarihi <span class="it-zorunlu">*</span></label>
                                <input type="date" name="odeme_tarihi" id="itOdemeTarih" value="<?= h($bugun) ?>" required>
                            </div>
                            <div class="it-alan">
                                <label for="itOdemeTutar">Tutar (₺) <span class="it-zorunlu">*</span></label>
                                <input type="text" name="tutar" id="itOdemeTutar" inputmode="decimal" placeholder="ör. 1500 veya 1500,50" autocomplete="off" required>
                            </div>
                            <div class="it-alan">
                                <label for="itOdemeTip">Ödeme Tipi</label>
                                <select name="odeme_tipi" id="itOdemeTip">
                                    <?php foreach ($odemeTipleri as $kod => $etiket): ?>
                                        <option value="<?= h($kod) ?>"><?= h($etiket) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="it-alan">
                                <label for="itOdemeAciklama">Açıklama</label>
                                <input type="text" name="aciklama" id="itOdemeAciklama" maxlength="255" placeholder="Opsiyonel açıklama...">
                            </div>
                        </div>
                    </div>
                    <div class="pm-footer">
                        <button type="button" class="btn btn-ghost" data-it-modal-kapat>İptal</button>
                        <button type="submit" class="btn btn-primary">Ödemeyi Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var kok = document.getElementById('itOdemeKok');
    if (!kok) return;

    function trUp(s) {
        return String(s || '').replace(/[iI]\u0307/g, 'İ').toLocaleUpperCase('tr-TR');
    }

    var araInput = document.getElementById('itOdemeAra');
    var aktifCb = document.getElementById('itOdemeYalnizAktif');

    function filtrele() {
        var q = araInput ? trUp(araInput.value).trim() : '';
        var yalnizAktif = !!(aktifCb && aktifCb.checked);
        var satirlar = kok.querySelectorAll('tr[data-it-odeme-satir]');
        for (var i = 0; i < satirlar.length; i++) {
            var tr = satirlar[i];
            var isim = trUp(tr.getAttribute('data-isim') || '');
            var aktif = tr.getAttribute('data-aktif') === '1';
            var gizle = (q !== '' && isim.indexOf(q) < 0) || (yalnizAktif && !aktif);
            tr.hidden = gizle;
        }
    }

    if (araInput) araInput.addEventListener('input', filtrele);
    if (aktifCb) aktifCb.addEventListener('change', filtrele);

    kok.addEventListener('click', function (e) {
        var satir = e.target && e.target.closest ? e.target.closest('tr[data-it-odeme-satir]') : null;
        if (!satir) return;
        if (e.target.closest('a, button, input, select, [data-it-odeme-ac]')) return;
        var btn = satir.querySelector('[data-it-odeme-ac]');
        if (btn) btn.click();
    });

    var otoId = parseInt(kok.getAttribute('data-it-otomatik-isci') || '0', 10);
    if (otoId > 0) {
        var hedefBtn = kok.querySelector('[data-it-odeme-ac][data-isci-id="' + otoId + '"]');
        if (hedefBtn) {
            hedefBtn.click();
            if (window.history && window.history.replaceState) {
                try {
                    var u = new URL(window.location.href);
                    u.searchParams.delete('isci_id');
                    window.history.replaceState(null, '', u.toString());
                } catch (_) {}
            }
        }
    }
});
</script>

<?php render_footer(); ?>
