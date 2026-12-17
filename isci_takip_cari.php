<?php
// =========================================================
// isci_takip_cari.php — İşçi Takip: 7. İşçi Cari Döküm
//
// İşçi bazında kronolojik hakediş/ödeme ekstresi, yürüyen
// bakiye, WhatsApp PNG özet görseli verisi, yazdır ve XLSX/CSV.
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

$isciId = max(0, (int)($_GET['isci_id'] ?? 0));
$basHam = trim((string)($_GET['baslangic'] ?? ''));
$bitHam = trim((string)($_GET['bitis'] ?? ''));
$bas = it_tarih_gecerli($basHam) ? $basHam : null;
$bit = it_tarih_gecerli($bitHam) ? $bitHam : null;
if ($bas !== null && $bit !== null && $bas > $bit) {
    [$bas, $bit] = [$bit, $bas];
}

$donemMetin = ($bas !== null || $bit !== null)
    ? (($bas !== null ? fmt_date($bas) : 'Başlangıç') . ' – ' . ($bit !== null ? fmt_date($bit) : 'Bugün'))
    : 'Tüm Zamanlar';

$tumIsciler = [];
$cari = null;
if ($hazir && $ownerUid > 0) {
    $tumIsciler = it_isci_listele($pdo, $ownerUid, ['aktif' => 'tumu']);
    if ($isciId > 0) {
        $cari = it_cari_dokum($pdo, $ownerUid, $isciId, $bas, $bit);
    }
}

$filtreSorgu = array_filter([
    'cavus_uid' => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
    'isci_id'   => $isciId > 0 ? $isciId : null,
    'baslangic' => $bas,
    'bitis'     => $bit,
], static fn($v): bool => $v !== null && $v !== '');

$csvUrl = 'isci_takip_cari.php?' . http_build_query($filtreSorgu + ['csv' => '1'], '', '&', PHP_QUERY_RFC3986);
$xlsxUrl = 'isci_takip_cari.php?' . http_build_query($filtreSorgu + ['xlsx' => '1'], '', '&', PHP_QUERY_RFC3986);
$yazdirUrl = 'isci_takip_yazdir.php?' . http_build_query(['tip' => 'cari'] + $filtreSorgu, '', '&', PHP_QUERY_RFC3986);
$odemeUrl = 'isci_takip_odeme.php?' . http_build_query(array_filter([
    'cavus_uid' => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
    'isci_id'   => $isciId > 0 ? $isciId : null,
], static fn($v): bool => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);

if ($exportBicim !== '') {
    if ($cari === null) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Dışa aktarım için geçerli bir işçi seçilmelidir.';
        exit;
    }
    $exIsci = $cari['isci'];
    $exOzet = $cari['ozet'];
    $exHar = $cari['hareketler'];

    if ($exportBicim === 'csv') {
        export_prepare_runtime(256, 120);
        export_audit('isci_takip', 'cari', 'csv', count($exHar), $filtreSorgu);
        $dosya = 'isci_cari_' . $isciId . '_' . date('Y-m-d') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $dosya . '"');
        header('Cache-Control: no-store, private');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $csvPara = static fn(float $v): string => number_format($v, 2, ',', '');
        fputcsv($out, ['Tarih', 'Tür', 'Kod', 'Açıklama', 'Hakediş (₺)', 'Ödeme (₺)', 'Yürüyen Bakiye (₺)'], ';', '"', '\\');
        if ($bas !== null) {
            fputcsv($out, [
                fmt_date($bas),
                'Devir',
                '',
                'Dönem öncesi devir bakiye',
                '',
                '',
                $csvPara((float)$exOzet['devir']),
            ], ';', '"', '\\');
        }
        foreach ($exHar as $h) {
            fputcsv($out, [
                fmt_date((string)$h['tarih']),
                $h['tip'] === 'mesai' ? 'Mesai' : 'Ödeme',
                (string)$h['kod'],
                (string)$h['aciklama'] . (!empty($h['ucret_eksik']) ? ' (ÜCRET TANIMSIZ)' : ''),
                (float)$h['hakedis'] > 0 ? $csvPara((float)$h['hakedis']) : '',
                (float)$h['odeme'] > 0 ? $csvPara((float)$h['odeme']) : '',
                $csvPara((float)$h['bakiye']),
            ], ';', '"', '\\');
        }
        fputcsv($out, [
            '',
            'DÖNEM TOPLAMI',
            '',
            $donemMetin,
            $csvPara((float)$exOzet['donem_hakedis']),
            $csvPara((float)$exOzet['donem_odeme']),
            $csvPara((float)$exOzet['kalan_alacak']),
        ], ';', '"', '\\');
        fclose($out);
        exit;
    }

    export_audit('isci_takip', 'cari', 'xlsx', count($exHar), $filtreSorgu);
    $xlsxSatirlar = [];
    if ($bas !== null) {
        $xlsxSatirlar[] = [
            $bas,
            'Devir',
            '',
            'Dönem öncesi devir bakiye',
            null,
            null,
            (float)$exOzet['devir'],
        ];
    }
    foreach ($exHar as $h) {
        $xlsxSatirlar[] = [
            (string)$h['tarih'],
            $h['tip'] === 'mesai' ? 'Mesai' : 'Ödeme',
            (string)$h['kod'],
            (string)$h['aciklama'] . (!empty($h['ucret_eksik']) ? ' (ÜCRET TANIMSIZ)' : ''),
            (float)$h['hakedis'] > 0 ? (float)$h['hakedis'] : null,
            (float)$h['odeme'] > 0 ? (float)$h['odeme'] : null,
            (float)$h['bakiye'],
        ];
    }

    $exBilgi = [
        ['İşçi', (string)$exIsci['ad_soyad'], 'metin'],
        [(!empty($exIsci['yabanci']) ? 'Kimlik / Pasaport' : 'TC Kimlik No'), it_kimlik_goster($exIsci, false), 'metin'],
    ];
    if (!empty($exIsci['isci_tipi_ad'])) {
        $exBilgi[] = ['İşçi Tipi', (string)$exIsci['isci_tipi_ad'], 'metin'];
    }
    $exBilgi = array_merge($exBilgi, [
        ['Telefon', (string)$exIsci['telefon'], 'metin'],
        ['Çavuş', (string)$ownerBilgi['owner_ad'], 'metin'],
        ['Dönem', $donemMetin, 'metin'],
        ['Devir Bakiye', (float)$exOzet['devir'], 'tutar'],
        ['Dönem Hakediş', (float)$exOzet['donem_hakedis'], 'tutar'],
        ['Dönem Ödeme', (float)$exOzet['donem_odeme'], 'tutar'],
        ['Kalan Alacak', (float)$exOzet['kalan_alacak'], 'tutar'],
    ]);

    $sayfa = [
        'ad'       => 'Cari Ekstre',
        'baslik'   => 'İşçi Cari Dökümü — ' . (string)$exIsci['ad_soyad'],
        'aciklama' => 'Çavuş: ' . (string)$ownerBilgi['owner_ad'] . ' · Dönem: ' . $donemMetin,
        'bilgi'    => $exBilgi,
        'sutunlar' => [
            ['baslik' => 'Tarih', 'tip' => 'tarih'],
            ['baslik' => 'Tür', 'tip' => 'metin'],
            ['baslik' => 'Kod', 'tip' => 'metin'],
            ['baslik' => 'Açıklama', 'tip' => 'metin'],
            ['baslik' => 'Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
            ['baslik' => 'Ödeme (₺)', 'tip' => 'tutar', 'topla' => true],
            ['baslik' => 'Yürüyen Bakiye (₺)', 'tip' => 'tutar'],
        ],
        'satirlar' => $xlsxSatirlar,
        'toplam'   => true,
    ];
    xlsx_indir('isci_cari_' . $isciId . '_' . date('Y-m-d') . '.xlsx', [$sayfa], $csvUrl, ['baslik' => 'İşçi Cari Dökümü', 'yazar' => 'İşçi Takip']);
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

render_header('İşçi Cari Döküm');
?>
<link rel="stylesheet" href="assets/isci_takip.css?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1 ?>">
<style>
.it-kimlik-dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px 18px;margin:0}
.it-kimlik-dl>div{display:grid;grid-template-columns:minmax(90px,40%) 1fr;gap:8px;padding:6px 0;border-bottom:1px dashed var(--border);align-items:baseline}
.it-kimlik-dl dt{color:var(--muted);font-size:.82rem;font-weight:600;margin:0}
.it-kimlik-dl dd{margin:0;font-weight:500;word-break:break-word}
.it-kpi-alt{font-size:.8rem;color:var(--muted);margin-top:4px}
.it-kod{display:inline-block;padding:2px 6px;border-radius:var(--radius-sm);background:var(--surface-2);border:1px solid var(--border);font-size:.82rem;font-weight:600}
.it-bakiye-alacak{color:var(--danger);font-weight:700}
.it-bakiye-avans{color:var(--primary);font-weight:700}
.it-bakiye-denk{color:var(--success);font-weight:700}
</style>
<script defer src="assets/isci_takip.js?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1 ?>"></script>
<?php render_flash(); ?>

<div class="it-sayfa it-kok" id="itCariKok" data-it-cavus-uid="<?= (int)$ownerUid ?>">
    <?php isci_takip_ust_bar('cari', 'İşçi Cari Döküm', $ownerBilgi, 'İşçi bazında tüm hakediş, ödeme ve bakiye ekstresi'); ?>

    <?php if (!$hazir): ?>
        <?php isci_takip_kurulum_uyari_ciz(); ?>
    <?php else: ?>

        <section class="card">
            <form method="get" action="isci_takip_cari.php" id="itCariFiltreForm" class="it-filtre-bar">
                <?php if (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0): ?>
                    <input type="hidden" name="cavus_uid" value="<?= (int)$ownerUid ?>">
                <?php endif; ?>
                <div class="it-filtre-alan it-cari-sec-sarici">
                    <label for="itCariIsciAra">İşçi Ara</label>
                    <input type="search" id="itCariIsciAra" placeholder="İşçi adı yazın..." autocomplete="off">
                </div>
                <div class="it-filtre-alan">
                    <label for="itCariIsciSec">İşçi Seç <span class="it-zorunlu">*</span></label>
                    <select name="isci_id" id="itCariIsciSec" required>
                        <option value="">— İşçi seçin —</option>
                        <?php foreach ($tumIsciler as $w):
                            $wTip = trim((string)($w['isci_tipi_ad'] ?? ''));
                        ?>
                            <option value="<?= (int)$w['id'] ?>"
                                    data-isim="<?= h($w['ad_soyad']) ?>"<?= (int)$w['id'] === $isciId ? ' selected' : '' ?>>
                                <?= h($w['ad_soyad']) ?><?= $wTip !== '' ? ' (' . h($wTip) . ')' : '' ?><?= (int)$w['aktif'] === 0 ? ' (PASİF)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="it-filtre-alan">
                    <label for="itCariBas">Başlangıç</label>
                    <input type="date" id="itCariBas" name="baslangic" value="<?= h($bas ?? '') ?>">
                </div>
                <div class="it-filtre-alan">
                    <label for="itCariBit">Bitiş</label>
                    <input type="date" id="itCariBit" name="bitis" value="<?= h($bit ?? '') ?>">
                </div>
                <div class="it-filtre-eylem">
                    <button type="submit" id="itCariSorgulaBtn" class="btn<?= $cari === null ? ' btn-primary' : '' ?>">Sorgula</button>
                    <?php if ($isciId > 0 || $bas !== null || $bit !== null): ?>
                        <a href="isci_takip_cari.php<?= !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '' ?>" class="btn btn-ghost">Temizle</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <?php if ($isciId <= 0): ?>
            <div class="empty">
                <p>Cari hareket dökümünü görmek için yukarıdan bir işçi seçip <strong>Sorgula</strong> düğmesine basın veya <a href="isci_takip_hakedis.php<?= !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '' ?>">Hakedişler</a> tablosundan işçi adına tıklayın.</p>
            </div>
        <?php elseif ($cari === null): ?>
            <div class="empty">
                <p>Seçilen işçi bulunamadı veya seçili çavuşa ait değil. Listeden geçerli bir işçi seçin.</p>
            </div>
        <?php else:
            $isci = $cari['isci'];
            $ozet = $cari['ozet'];
            $hareketler = $cari['hareketler'];

            $kimlikTam = it_kimlik_goster($isci, false);
            $kimlikMaske = it_kimlik_goster($isci, true);
            $isciTipiAd = trim((string)($isci['isci_tipi_ad'] ?? ''));
            $yabanciMi = !empty($isci['yabanci']);

            $hareketlerWp = [];
            foreach ($hareketler as $h) {
                $hareketlerWp[] = [
                    'tarih'       => (string)$h['tarih'],
                    'tarih_tr'    => fmt_date((string)$h['tarih']),
                    'tip'         => (string)$h['tip'],
                    'kod'         => (string)$h['kod'],
                    'aciklama'    => (string)$h['aciklama'],
                    'hakedis'     => (float)$h['hakedis'],
                    'odeme'       => (float)$h['odeme'],
                    'bakiye'      => (float)$h['bakiye'],
                    'ucret_eksik' => !empty($h['ucret_eksik']),
                ];
            }

            $wpPayload = [
                'cavus'        => (string)$ownerBilgi['owner_ad'],
                'isci'         => [
                    'id'       => (int)$isci['id'],
                    'isim'     => (string)$isci['ad_soyad'],
                    'ad_soyad' => (string)$isci['ad_soyad'],
                    'kimlik'   => $kimlikMaske,
                    'tip'      => $isciTipiAd,
                    'tc_maske' => $kimlikMaske,
                    'tc'       => $kimlikMaske,
                    'telefon'  => (string)$isci['telefon'],
                ],
                'tarih_aralik' => $donemMetin,
                'donem'        => $donemMetin,
                'olusturma'    => date('d.m.Y H:i'),
                'dosya'        => 'isci_cari_' . $isciId . '_' . date('Y-m-d'),
                'baslik'       => (string)$isci['ad_soyad'] . ' — Cari Ekstre',
                'ozet'         => $ozet,
                'hareketler'   => $hareketlerWp,
            ];

            $kalanDurumSinif = (float)$ozet['kalan_alacak'] > 0.005
                ? 'is-tehlike'
                : ((float)$ozet['kalan_alacak'] < -0.005 ? 'is-ana' : 'is-basari');
        ?>

            <div class="it-arac-bar">
                <div class="it-arac-eylem">
                    <button type="button" class="btn btn-primary" id="itCariWpBtn">💬 WhatsApp Resim Gönder</button>
                    <a href="<?= h($yazdirUrl) ?>" target="_blank" rel="noopener" class="btn">🖨️ Yazdır</a>
                    <?= export_menu($csvUrl, $xlsxUrl, 'Excel İndir', 'btn btn-ghost') ?>
                    <?php if ($createCan): ?>
                        <a href="<?= h($odemeUrl) ?>" class="btn btn-ghost">💸 Ödeme Gir</a>
                    <?php endif; ?>
                </div>
            </div>

            <div id="itCariWpDurum" class="it-wp-durum" role="status" aria-live="polite" hidden></div>
            <script type="application/json" id="itCariWpVeri"><?= json_html($wpPayload) ?></script>

            <section class="card">
                <div class="card-head">
                    <h2><?= h((string)$isci['ad_soyad']) ?></h2>
                    <span class="it-rozet <?= (int)$isci['aktif'] === 1 ? 'it-rozet-aktif' : 'it-rozet-pasif' ?>">
                        <?= (int)$isci['aktif'] === 1 ? 'Aktif' : 'Pasif' ?>
                    </span>
                </div>
                <dl class="it-kimlik-dl">
                    <div>
                        <dt><?= $yabanciMi ? 'Kimlik / Pasaport' : 'TC Kimlik No' ?></dt>
                        <dd>
                            <?php if ($kimlikMaske !== ''): ?>
                                <code><?= h($kimlikMaske) ?></code>
                                <?php if ($kimlikTam !== '' && $kimlikTam !== $kimlikMaske): ?>
                                    <small class="muted">(<?= h($kimlikTam) ?>)</small>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <?php if ($isciTipiAd !== ''): ?>
                    <div>
                        <dt>İşçi Tipi</dt>
                        <dd><span class="it-rozet it-rozet-cift"><?= h($isciTipiAd) ?></span></dd>
                    </div>
                    <?php endif; ?>
                    <div>
                        <dt>Telefon</dt>
                        <dd><a href="tel:<?= h((string)$isci['telefon']) ?>"><?= h((string)$isci['telefon']) ?></a></dd>
                    </div>
                    <div>
                        <dt>Çavuş</dt>
                        <dd><?= h((string)$ownerBilgi['owner_ad']) ?></dd>
                    </div>
                    <div>
                        <dt>Dönem</dt>
                        <dd><?= h($donemMetin) ?></dd>
                    </div>
                    <div>
                        <dt>Çalışma Özeti</dt>
                        <dd><?= (int)$ozet['tam_gun'] ?> Tam · <?= (int)$ozet['yarim_gun'] ?> Yarım · <?= (int)$ozet['cift_gun'] ?> Çift · <?= (int)$ozet['fazla_saat'] ?> sa FM</dd>
                    </div>
                    <?php if (!empty($isci['aciklama'])): ?>
                    <div>
                        <dt>Açıklama</dt>
                        <dd><?= h((string)$isci['aciklama']) ?></dd>
                    </div>
                    <?php endif; ?>
                </dl>
            </section>

            <div class="it-kpi-grid">
                <div class="it-kpi-kutu">
                    <span class="it-kpi-etiket">Devir Bakiye</span>
                    <strong class="it-kpi-deger"><?= h(it_para_fmt((float)$ozet['devir'])) ?></strong>
                    <div class="it-kpi-alt"><?= $bas !== null ? (h(fmt_date($bas)) . ' öncesi devir') : 'Dönem başlangıcı sıfır' ?></div>
                </div>
                <div class="it-kpi-kutu is-basari">
                    <span class="it-kpi-etiket">Dönem Hakediş</span>
                    <strong class="it-kpi-deger"><?= h(it_para_fmt((float)$ozet['donem_hakedis'])) ?></strong>
                    <div class="it-kpi-alt"><?= (int)$ozet['tam_gun'] + (int)$ozet['yarim_gun'] + (int)$ozet['cift_gun'] ?> gün mesai</div>
                </div>
                <div class="it-kpi-kutu is-ana">
                    <span class="it-kpi-etiket">Dönem Ödeme</span>
                    <strong class="it-kpi-deger"><?= h(it_para_fmt((float)$ozet['donem_odeme'])) ?></strong>
                    <div class="it-kpi-alt">Geçerli ödeme ve avanslar</div>
                </div>
                <div class="it-kpi-kutu <?= h($kalanDurumSinif) ?>">
                    <span class="it-kpi-etiket">Kalan Alacak</span>
                    <strong class="it-kpi-deger"><?= h(it_para_fmt((float)$ozet['kalan_alacak'])) ?></strong>
                    <div class="it-kpi-alt">
                        <?= (float)$ozet['kalan_alacak'] > 0.005 ? 'İşçiye ödenecek bakiye' : ((float)$ozet['kalan_alacak'] < -0.005 ? 'Avans / fazla ödeme' : 'Hesap denk') ?>
                    </div>
                </div>
            </div>

            <?php if ((int)$ozet['ucret_eksik_gun'] > 0): ?>
                <div class="it-uyari-kutu" role="alert">
                    ⚠️ Bu dönemde <strong><?= (int)$ozet['ucret_eksik_gun'] ?></strong> mesai günü için geçerli ücret tanımı bulunamadı ve 0,00 ₺ hesaplandı.
                    <a href="isci_takip_ucret.php<?= !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('?cavus_uid=' . $ownerUid) : '' ?>">Ücret Girişi →</a>
                </div>
            <?php endif; ?>

            <section class="card">
                <div class="card-head">
                    <h2>Cari Hareket Ekstresi</h2>
                    <span class="muted"><?= count($hareketler) ?> hareket · <?= h($donemMetin) ?></span>
                </div>

                <?php if ($hareketler === [] && $bas === null): ?>
                    <div class="empty">
                        <p>Bu işçi için henüz mesai veya ödeme hareketi bulunmuyor.</p>
                    </div>
                <?php elseif ($hareketler === [] && abs((float)$ozet['devir']) < 0.005): ?>
                    <div class="empty">
                        <p>Seçilen tarih aralığında mesai veya ödeme hareketi bulunamadı.</p>
                    </div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="data-table tablo-kart it-tablo">
                            <thead>
                                <tr>
                                    <th>Tarih</th>
                                    <th>Tür</th>
                                    <th>Kod</th>
                                    <th>Açıklama</th>
                                    <th class="num">Hakediş (₺)</th>
                                    <th class="num">Ödeme (₺)</th>
                                    <th class="num">Yürüyen Bakiye (₺)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($bas !== null): ?>
                                    <tr>
                                        <td><strong><?= h(fmt_date($bas)) ?></strong></td>
                                        <td><span class="it-rozet it-rozet-pasif">Devir</span></td>
                                        <td><span class="muted">—</span></td>
                                        <td>Dönem öncesi devir bakiye</td>
                                        <td class="num muted">—</td>
                                        <td class="num muted">—</td>
                                        <td class="num <?= h($bakiyeSinifi((float)$ozet['devir'])) ?>">
                                            <strong><?= h(it_para_fmt((float)$ozet['devir'])) ?></strong>
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($hareketler as $h):
                                    $mesaiMi = $h['tip'] === 'mesai';
                                    $bakiye = (float)$h['bakiye'];
                                ?>
                                    <tr>
                                        <td><strong><?= h(fmt_date((string)$h['tarih'])) ?></strong></td>
                                        <td>
                                            <span class="it-rozet <?= $mesaiMi ? 'it-rozet-cift' : 'it-rozet-tam' ?>">
                                                <?= $mesaiMi ? 'Mesai' : 'Ödeme' ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?= $h['kod'] !== '' ? ('<span class="it-kod">' . h((string)$h['kod']) . '</span>') : '<span class="muted">—</span>' ?>
                                        </td>
                                        <td>
                                            <?= h((string)$h['aciklama']) ?>
                                            <?php if (!empty($h['ucret_eksik'])): ?>
                                                <span class="it-rozet it-rozet-uyari">Ücret Yok</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="num"><?= (float)$h['hakedis'] > 0 ? h(it_para_fmt((float)$h['hakedis'])) : '<span class="muted">—</span>' ?></td>
                                        <td class="num"><?= (float)$h['odeme'] > 0 ? h(it_para_fmt((float)$h['odeme'])) : '<span class="muted">—</span>' ?></td>
                                        <td class="num <?= h($bakiyeSinifi($bakiye)) ?>">
                                            <strong><?= h(it_para_fmt($bakiye)) ?></strong>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>DÖNEM TOPLAMI</th>
                                    <td></td>
                                    <td></td>
                                    <td><?= h($donemMetin) ?></td>
                                    <td class="num"><strong><?= h(it_para_fmt((float)$ozet['donem_hakedis'])) ?></strong></td>
                                    <td class="num"><strong><?= h(it_para_fmt((float)$ozet['donem_odeme'])) ?></strong></td>
                                    <td class="num <?= h($bakiyeSinifi((float)$ozet['kalan_alacak'])) ?>">
                                        <strong><?= h(it_para_fmt((float)$ozet['kalan_alacak'])) ?></strong>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

        <?php endif; ?>

    <?php endif; ?>
</div>

<?php render_footer(); ?>
