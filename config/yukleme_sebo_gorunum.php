<?php
// =========================================================
// config/yukleme_sebo_gorunum.php — SEBO araç yüklemesinin Kayıt Görünümü (record_view.php?sebo=REF) (v681).
// Sahip isteği (2026-12-20): Yükleme Planları'nda SEBO satırına girince ayrı "Araç Yükleme Bağları" sayfası değil,
// record_view.php'nin düzeni (başlık kartı · Genel/Nakliye Bilgileri · Yükleme Planı tablosu · sağ özet sütunu)
// bozulmadan, SEBO Araç Yükleme Fişi'ne göre doldurulmuş hali açılır.
// Yalnız okur (GET); hiçbir kayıt silinmez/değişmez, SEBO'ya yazılmaz. Şoför telefonu / not köprüyle hiç gelmez (gösterilmez).
// Kapı: record_view.php'nin kendi okuma kapısı + sebo_ye_ekran_modu() + sebo_ye_gorebilir() (Yükleme Planları'ndaki SEBO satırlarıyla aynı).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_yukleme_core.php';     // sebo_ye_* (eşleme) + kart çözümü
require_once __DIR__ . '/yukleme_plani_liste.php';   // ypl_tarih / ypl_tam / ypl_kullanici_adlari

/**
 * Görünüm verisi: başlık + palet satırları (kart adları, palet tipi, bizdeki palet fişi) + ürün/ambalaj özeti + toplamlar.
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
    $ozet = [];
    $top = ['palet' => 0, 'adet' => 0.0, 'darali' => 0.0, 'dara' => 0.0, 'safi' => 0.0];
    foreach ($b['satirlar'] as &$s) {
        $s['palet_ad'] = $paletAd($s['palet_ref'] ?? null);
        $k = $s['stok_ad'] . '|' . $s['ambalaj_ad'];
        $ozet[$k] ??= ['urun' => $s['stok_ad'], 'ambalaj' => $s['ambalaj_ad'], 'palet' => 0, 'adet' => 0.0, 'darali' => 0.0, 'dara' => 0.0, 'safi' => 0.0];
        $ozet[$k]['palet']++;
        $top['palet']++;
        foreach (['adet', 'darali', 'dara', 'safi'] as $a) { $ozet[$k][$a] += (float)($s[$a] ?? 0); $top[$a] += (float)($s[$a] ?? 0); }
    }
    unset($s);
    // Toplam = listelenen satırların toplamı (tablo, özet ve toplam aynı sayıyı göstersin); satırı hiç olmayan yüklemede SEBO başlığındaki toplam.
    if ($b['satirlar'] === []) foreach (['palet', 'adet', 'darali', 'dara', 'safi'] as $a) if ($b[$a] !== null && $b[$a] !== '') $top[$a] = (float)$b[$a];
    $kul = trim((string)($b['user_name'] ?? ''));
    $b['kullanici_ad'] = $kul === '' ? '' : (ypl_kullanici_adlari($pdo, [$kul])[$kul] ?? $kul);
    $b['ozet'] = array_values($ozet);
    $b['toplam'] = $top;
    return $b;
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

/** Görünüm gövdesi (başlık kartı · Genel/Nakliye Bilgileri · Yükleme Planı tablosu · sağ özet). render_header'dan sonra çağrılır. */
function ysg_govde(array $b): void
{
    $ref = (int)$b['sebo_ref'];
    $n0 = static fn(mixed $x): string => fmt_kg((float)$x);
    $bos = static fn(string $x): string => $x !== '' ? $x : '—';
    $rozetler = [
        'eslesti'   => ['sebo-cevrimici', 'eşleşti', ''],
        'eslesmedi' => ['sebo-gecikmeli', 'eşleşmedi', 'Palet fişinin kartları bizde eşlenmemiş'],
        'hatali'    => ['sebo-gecikmeli', 'hatalı', 'Eşlemede hata var; palet fişinden düzeltilip yeniden eşlenebilir'],
        'iptal'     => ['sebo-yok', 'SEBO\'da iptal', ''],
        'silindi'   => ['sebo-yok', 'SEBO\'da silindi', ''],
    ];
    $bizde = static function (array $s) use ($rozetler): string {
        $pf = (int)($s['paletfisi_ref'] ?? 0);
        $rid = $s['pf_bizde'] === null ? 0 : (int)$s['pf_bizde'];
        $rz = $rozetler[(string)($s['pf_bag_durum'] ?? '')] ?? null;
        $rzHtml = $rz ? ' <span class="sebo-rozet ' . $rz[0] . '"' . ($rz[2] !== '' ? ' title="' . h($rz[2]) . '"' : '') . '>' . h($rz[1]) . '</span>' : '';
        if ($pf <= 0) return '<span class="muted">bağsız</span>';
        if ($rid > 0) return '<a href="record_view.php?id=' . $rid . '">' . $rid . '</a>' . $rzHtml;
        if ($rz) return ltrim($rzHtml);
        return '<span class="sebo-rozet sebo-yok">bizde yok</span>';
    };
    $islem = trim(implode(' ', array_filter([trim((string)($b['user_act'] ?? '')), ypl_tarih($b['user_time'] ?? null, true)])));
    $top = $b['toplam'];
    $nakliye = array_filter([
        ['Nakliye Şirketi', (string)($b['nakliyatci_ad'] ?? '')],
        ['Şoför Adı', (string)($b['sofor'] ?? '')],
        ['Telefon', (string)($b['sofor_tel'] ?? '')],
        ['Ön Plaka No', (string)($b['plaka'] ?? '')],
        ['Arka Plaka No', (string)($b['dorse'] ?? '')],
        ['Şoför Notu', (string)($b['sofor_not'] ?? '')],
    ], static fn($x) => trim($x[1]) !== '');
    ?>
<section class="print-sheet view-sheet rv-sebo" data-sebo-ref="<?= $ref ?>">

<?php if ((int)($b['silindi'] ?? 0) === 1 || (int)($b['iptal'] ?? 0) === 1): ?>
<div class="flash flash-error"><?= (int)($b['silindi'] ?? 0) === 1 ? 'Bu araç yüklemesi SEBO\'da silinmiş.' : 'Bu araç yüklemesi SEBO\'da iptal edilmiş.' ?></div>
<?php endif; ?>

<div class="view-hdr-card">
    <div class="view-hdr-main">
        <div class="view-hdr-firma"><?= h($bos((string)($b['cari_ad'] ?? ''))) ?></div>
        <div class="view-hdr-parti">Parti No: <strong><?= h($bos((string)($b['parti_no'] ?? ''))) ?></strong></div>
    </div>
    <div class="view-hdr-meta">
        <div><span>SEBO Belge No:</span> <?= h($bos(ypl_tam($b['belge_no'] ?? null))) ?> · <span>Ref:</span> <?= $ref ?></div>
        <?php if ($islem !== ''): ?><div><span>SEBO işlem:</span> <?= h($islem) ?><?= ($b['kullanici_ad'] ?? '') !== '' ? ' · ' . h((string)$b['kullanici_ad']) : '' ?></div><?php endif; ?>
    </div>
</div>

<div class="view-info-cols<?= $nakliye ? '' : ' view-info-cols-single' ?>">
    <div class="view-info-col">
        <h3 class="section-title">Genel Bilgiler</h3>
        <div class="info-grid">
            <div><span class="lbl">Tarih</span><strong><?= h($bos(ypl_tarih($b['tarih'] ?? null))) ?></strong></div>
            <div><span class="lbl">Belge No</span><strong><?= h($bos(ypl_tam($b['belge_no'] ?? null))) ?></strong></div>
            <div><span class="lbl">Firma Kodu</span><strong><?= h($bos((string)($b['cari_kod'] ?? ''))) ?></strong></div>
            <div><span class="lbl">Ürün</span><strong><?= h($bos((string)($b['urun_ad'] ?? ''))) ?></strong></div>
            <div><span class="lbl">Depo</span><strong><?= h($bos((string)($b['depo_ad'] ?? ''))) ?></strong></div>
            <?php if (($b['sube_ad'] ?? '') !== ''): ?><div><span class="lbl">Şube</span><strong><?= h((string)$b['sube_ad']) ?></strong></div><?php endif; ?>
            <div class="span-2"><span class="lbl">Açıklama</span><strong><?= h($bos((string)($b['aciklama'] ?? ''))) ?></strong></div>
            <?php if (trim((string)($b['aciklama2'] ?? '')) !== ''): ?><div class="span-2"><span class="lbl">Açıklama 2</span><strong><?= h((string)$b['aciklama2']) ?></strong></div><?php endif; ?>
            <?php if (trim((string)($b['notlar'] ?? '')) !== ''): ?><div class="span-2"><span class="lbl">Not</span><strong class="rv-notlar"><?= nl2br(h(trim((string)$b['notlar']))) ?></strong></div><?php endif; ?>
        </div>
    </div>
    <?php if ($nakliye): ?>
    <div class="view-info-col">
        <h3 class="section-title">Nakliye Bilgileri</h3>
        <div class="info-grid">
            <?php foreach ($nakliye as [$l, $v]): ?><div><span class="lbl"><?= h($l) ?></span><strong><?= h($v) ?></strong></div><?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<h3 class="section-title">Yükleme Planı <span class="muted" style="font-weight:400;font-size:.8rem">· palet fişi <?= (int)($b['pf_bizde_say'] ?? 0) ?> / <?= (int)($b['pf_say'] ?? 0) ?> bizde eşleşti</span></h3>

<div class="rv-layout">
<div class="rv-pallet-col">

<div class="view-table-wrap">
    <table class="print-table view-table rv-sebo-tablo">
        <thead>
        <tr>
            <th class="num">Palet No</th>
            <th>Palet Fişi (SEBO)</th>
            <th>Bizdeki Palet Fişi</th>
            <th>Ürün</th>
            <th>Kasa Cinsi</th>
            <th>Palet Tipi</th>
            <th class="num">Kasa Adeti</th>
            <th class="num">Brüt KG</th>
            <th class="num">Palet Darası</th>
            <th class="num">Kasa Darası</th>
            <th class="num">Dara KG</th>
            <th class="num">Net KG</th>
            <th>Açıklama</th>
        </tr>
        </thead>
        <tbody>
        <?php if (!$b['satirlar']): ?>
            <tr><td colspan="13" class="muted center">Bu araç yüklemesinde palet satırı yok.</td></tr>
        <?php endif; ?>
        <?php foreach ($b['satirlar'] as $s): $pf = (int)($s['paletfisi_ref'] ?? 0); ?>
            <tr>
                <td class="num"><?= h((string)($s['satir_no'] ?? '')) ?></td>
                <td><?= $pf > 0 ? h((string)($s['pf_belge_no'] ?? ('ref ' . $pf))) : '—' ?></td>
                <td><?= $bizde($s) ?></td>
                <td><?= h((string)$s['stok_ad']) ?></td>
                <td><?= h((string)$s['ambalaj_ad']) ?></td>
                <td><?= h((string)$s['palet_ad']) ?></td>
                <td class="num"><?= h($n0($s['adet'] ?? 0)) ?></td>
                <td class="num"><?= h($n0($s['darali'] ?? 0)) ?></td>
                <td class="num"><?= h(number_format((float)($s['plt_dara'] ?? 0), 2, ',', '.')) ?></td>
                <td class="num"><?= h(number_format((float)($s['amb_dara'] ?? 0), 2, ',', '.')) ?></td>
                <td class="num"><?= h($n0($s['dara'] ?? 0)) ?></td>
                <td class="num strong"><?= h($n0($s['safi'] ?? 0)) ?></td>
                <td><?= h((string)($s['aciklama'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
        <tr class="totals-row">
            <td class="right strong" colspan="5">TOPLAM</td>
            <td class="num strong"><?= (int)$top['palet'] ?> palet</td>
            <td class="num strong"><?= h($n0($top['adet'])) ?></td>
            <td class="num strong"><?= h($n0($top['darali'])) ?></td>
            <td colspan="2"></td>
            <td class="num strong tot-orange"><?= h($n0($top['dara'])) ?></td>
            <td class="num strong tot-orange"><?= h($n0($top['safi'])) ?></td>
            <td></td>
        </tr>
        </tfoot>
    </table>
</div>

<div class="view-cards mobile-only">
    <?php if (!$b['satirlar']): ?><p class="muted">Bu araç yüklemesinde palet satırı yok.</p><?php endif; ?>
    <?php foreach ($b['satirlar'] as $s): $pf = (int)($s['paletfisi_ref'] ?? 0); ?>
        <div class="view-card">
            <div class="vc-head">
                <div class="vc-no">Palet <?= h((string)($s['satir_no'] ?? '')) ?></div>
                <div class="vc-kasa"><?= h($n0($s['adet'] ?? 0)) ?> adet</div>
            </div>
            <div class="vc-grid">
                <div><span>Ürün</span><strong><?= h($bos((string)$s['stok_ad'])) ?></strong></div>
                <div><span>Kasa Cinsi</span><strong><?= h($bos((string)$s['ambalaj_ad'])) ?></strong></div>
                <div><span>Palet Tipi</span><strong><?= h($bos((string)$s['palet_ad'])) ?></strong></div>
                <div><span>Palet Fişi</span><strong><?= $pf > 0 ? h((string)($s['pf_belge_no'] ?? ('ref ' . $pf))) : '—' ?></strong></div>
                <div class="span-2"><span>Bizdeki Palet Fişi</span><strong><?= $bizde($s) ?></strong></div>
                <?php if (trim((string)($s['aciklama'] ?? '')) !== ''): ?><div class="span-2"><span>Açıklama</span><strong><?= h((string)$s['aciklama']) ?></strong></div><?php endif; ?>
            </div>
            <div class="vc-totals">
                <div><span>Brüt KG</span><strong><?= h($n0($s['darali'] ?? 0)) ?></strong></div>
                <div><span>Dara KG</span><strong><?= h($n0($s['dara'] ?? 0)) ?></strong></div>
                <div><span>Net KG</span><strong class="strong"><?= h($n0($s['safi'] ?? 0)) ?></strong></div>
            </div>
        </div>
    <?php endforeach; ?>
    <div class="totals view-totals-mobile">
        <div><span>Palet Sayısı</span><strong><?= (int)$top['palet'] ?></strong></div>
        <div><span>Kasa Adeti</span><strong><?= h($n0($top['adet'])) ?></strong></div>
        <div><span>Brüt KG</span><strong><?= h($n0($top['darali'])) ?></strong></div>
        <div class="tot-orange"><span>Dara KG</span><strong><?= h($n0($top['dara'])) ?></strong></div>
        <div class="tot-orange"><span>Net KG</span><strong class="strong"><?= h($n0($top['safi'])) ?></strong></div>
    </div>
</div>
</div><!-- /.rv-pallet-col -->

<div class="rv-materials-col">
    <?php if ($b['ozet']): ?>
    <div class="rv-mat-section">
        <div class="rv-mat-section-title">Ürün / Kasa Cinsi Özeti</div>
        <?php foreach ($b['ozet'] as $o): ?>
        <div class="rv-mat-item">
            <div class="rv-mat-name"><?= h($bos((string)$o['urun'])) ?><?= $o['ambalaj'] !== '' ? ' · ' . h((string)$o['ambalaj']) : '' ?></div>
            <div class="rv-mat-meta"><?= (int)$o['palet'] ?> palet · <?= h($n0($o['adet'])) ?> kasa · brüt <?= h($n0($o['darali'])) ?> · dara <?= h($n0($o['dara'])) ?> · net <?= h($n0($o['safi'])) ?></div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="rv-mat-section">
        <div class="rv-mat-section-title">Toplam</div>
        <div class="rv-mat-row"><span>Palet Sayısı</span><strong><?= (int)$top['palet'] ?></strong></div>
        <div class="rv-mat-row"><span>Kasa Adeti</span><strong><?= h($n0($top['adet'])) ?></strong></div>
        <div class="rv-mat-row"><span>Brüt KG</span><strong><?= h($n0($top['darali'])) ?></strong></div>
        <div class="rv-mat-row"><span>Dara KG</span><strong><?= h($n0($top['dara'])) ?></strong></div>
        <div class="rv-mat-row rv-mat-total"><span>Net KG</span><strong><?= h($n0($top['safi'])) ?></strong></div>
    </div>
</div>
</div><!-- /.rv-layout -->
</section>
<?php
}
