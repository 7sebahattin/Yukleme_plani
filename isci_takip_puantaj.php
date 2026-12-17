<?php
// =========================================================
// isci_takip_puantaj.php — Aylık Puantaj Çizelgesi (İşçi Takip)
//
// Mesai girişi (it_mesailer) ve ücret tanımları (it_ucretler) ile %100
// senkron aylık 31 günlük çizelge. Masaüstünde (≥768px) yatay ızgara,
// mobilde (<768px) dokunmatik takvim kartları. Hücre ve toplu düzenleme
// isci_takip_kaydet.php (POST + CSRF) üzerinden yapılır.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/xlsx_export.php';
require_once __DIR__ . '/config/isci_takip_core.php';

$authUser = require_isci_takip('read');

$csvIst = isset($_GET['csv']);
$xlsxIst = isset($_GET['xlsx']);
if ($csvIst || $xlsxIst) {
    require_perm('reports.export');
}

$pdo = db();
$hazir = isci_takip_sayfa_hazir_mi($pdo);
$ownerBilgi = isci_takip_owner_coz($pdo);
$ownerUid = (int)$ownerBilgi['owner_uid'];
$tumYetki = !empty($ownerBilgi['tum_yetki']);
$duzenleYetki = $hazir && isci_takip_can('edit');

$ay = trim((string)($_GET['ay'] ?? ''));
if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $ay, $ayM) || (int)$ayM[1] < 2000 || (int)$ayM[1] > 2100) {
    $ay = date('Y-m');
}
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$pasif = !empty($_GET['pasif']);

$basDt = new DateTimeImmutable($ay . '-01');
$oncekiAy = $basDt->modify('-1 month')->format('Y-m');
$sonrakiAy = $basDt->modify('+1 month')->format('Y-m');

$urlOlustur = static function (array $ek = [], string $dosya = 'isci_takip_puantaj.php') use ($ay, $q, $pasif, $tumYetki, $ownerUid): string {
    $p = array_merge([
        'ay'    => $ay,
        'q'     => $q !== '' ? $q : null,
        'pasif' => $pasif ? '1' : null,
    ], $ek);
    if ($tumYetki && $ownerUid > 0 && !array_key_exists('cavus_uid', $p)) {
        $p['cavus_uid'] = (string)$ownerUid;
    }
    $p = array_filter($p, static fn($v): bool => $v !== null && $v !== '');
    $qs = http_build_query($p);
    return $qs !== '' ? ($dosya . '?' . $qs) : $dosya;
};

if (!$hazir) {
    if ($csvIst || $xlsxIst) {
        if (function_exists('set_flash')) {
            set_flash('error', 'İşçi Takip tabloları henüz kurulmamış.');
        }
        header('Location: ' . $urlOlustur());
        exit;
    }
    render_header('Aylık Puantaj Çizelgesi');
    echo '<link rel="stylesheet" href="assets/isci_takip.css?v=' . (@filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1) . '">' . "\n";
    echo '<script defer src="assets/isci_takip.js?v=' . (@filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1) . '"></script>' . "\n";
    render_flash();
    echo '<div class="it-sayfa" id="itPuantajKok" data-it-cavus-uid="' . $ownerUid . '" data-ay="' . h($ay) . '" data-can-edit="0">';
    isci_takip_ust_bar('puantaj', 'Aylık Puantaj Çizelgesi', $ownerBilgi, 'Mesai girişi ve cari döküm ile senkronize aylık çizelge');
    isci_takip_kurulum_uyari_ciz();
    echo '</div>';
    render_footer();
    exit;
}

$tablo = it_puantaj_aylik($pdo, $ownerUid, $ay, $q, $pasif);
$gunKisa = [1 => 'Pt', 2 => 'Sa', 3 => 'Ça', 4 => 'Pe', 5 => 'Cu', 6 => 'Ct', 7 => 'Pz'];
$gunUzun = [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'];

// ── CSV / XLSX Dışa Aktarım ──
if ($csvIst || $xlsxIst) {
    $filtreAudit = [
        'ay'        => $ay,
        'owner_uid' => $ownerUid,
        'q'         => $q,
        'pasif'     => $pasif ? '1' : '0',
    ];
    $satirSay = count($tablo['satirlar']);
    $dosyaAdi = 'isci_takip_puantaj_' . $ay;
    $cavusAd = (string)($ownerBilgi['owner_ad'] ?? '');

    if ($xlsxIst) {
        export_audit('isci_takip', 'aylik_puantaj', 'xlsx', $satirSay, $filtreAudit);
        $sutunlar = [
            ['baslik' => 'İşçi', 'tip' => 'metin'],
            ['baslik' => 'Durum', 'tip' => 'metin'],
        ];
        foreach ($tablo['gunler'] as $g) {
            $sutunlar[] = [
                'baslik'       => $g['n'] . ' ' . $gunKisa[$g['hg']],
                'tip'          => 'metin',
                'baslik_dolgu' => $g['hs'] ? 'FFE5E8ED' : null,
                'dolgu'        => $g['hs'] ? 'FFF7F8FA' : null,
            ];
        }
        $sutunlar[] = ['baslik' => 'X (Tam)', 'tip' => 'tamsayi', 'topla' => true];
        $sutunlar[] = ['baslik' => 'Y (Yarım)', 'tip' => 'tamsayi', 'topla' => true];
        $sutunlar[] = ['baslik' => 'Ç (Çift)', 'tip' => 'tamsayi', 'topla' => true];
        $sutunlar[] = ['baslik' => 'F (sa)', 'tip' => 'tamsayi', 'topla' => true];
        $sutunlar[] = ['baslik' => 'Hakediş (₺)', 'tip' => 'tutar', 'topla' => true];

        $xlsxSatirlar = [];
        foreach ($tablo['satirlar'] as $s) {
            $row = [
                (string)$s['ad_soyad'],
                ((int)$s['aktif'] === 1) ? 'Aktif' : 'Pasif',
            ];
            foreach ($tablo['gunler'] as $g) {
                $h = $s['hucre'][$g['tarih']] ?? null;
                $row[] = $h !== null ? (string)$h['kod'] : '';
            }
            $oz = $s['ozet'];
            $row[] = (int)$oz['tam'];
            $row[] = (int)$oz['yarim'];
            $row[] = (int)$oz['cift'];
            $row[] = (int)$oz['fazla_saat'];
            $row[] = (float)$oz['toplam_hakedis'];
            $xlsxSatirlar[] = $row;
        }

        $gunSaySatir = [];
        foreach ($tablo['gunler'] as $g) {
            $go = $tablo['gun_ozet'][$g['tarih']] ?? ['calisan' => 0, 'tam' => 0, 'yarim' => 0, 'cift' => 0, 'fazla_saat' => 0];
            $gunSaySatir[] = [
                $g['tarih'],
                $gunUzun[$g['hg']],
                (int)$go['calisan'],
                (int)$go['tam'],
                (int)$go['yarim'],
                (int)$go['cift'],
                (int)$go['fazla_saat'],
            ];
        }

        $aciklama = $tablo['ay_baslik']
            . ($cavusAd !== '' ? ' · Çavuş: ' . $cavusAd : '')
            . ($q !== '' ? ' · Arama: ' . $q : '')
            . ($pasif ? ' · Pasifler dahil' : '');

        $sayfalar = [
            [
                'ad'       => 'Puantaj ' . $ay,
                'baslik'   => 'İşçi Takip — Aylık Puantaj Çizelgesi (' . $tablo['ay_baslik'] . ')',
                'aciklama' => $aciklama . ' · Kodlar: X=Tam, Y=Yarım, Ç=Çift (2x), F1..F7=Fazla Mesai',
                'bilgi'    => [
                    ['Çavuş', $cavusAd !== '' ? $cavusAd : '—', 'metin'],
                    ['Dönem', $tablo['ay_baslik'], 'metin'],
                    ['İşçi Sayısı', (int)$tablo['genel']['isci_say'], 'tamsayi'],
                    ['Toplam Hakediş', (float)$tablo['genel']['toplam_hakedis'], 'tutar'],
                ],
                'sutunlar' => $sutunlar,
                'satirlar' => $xlsxSatirlar,
                'toplam'   => true,
            ],
            [
                'ad'       => 'Gün Özeti',
                'baslik'   => 'Gün Bazlı Çalışan Sayıları (' . $tablo['ay_baslik'] . ')',
                'aciklama' => $aciklama,
                'sutunlar' => [
                    ['baslik' => 'Tarih', 'tip' => 'tarih'],
                    ['baslik' => 'Gün', 'tip' => 'metin'],
                    ['baslik' => 'Çalışan İşçi', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'X (Tam)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Y (Yarım)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Ç (Çift)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Fazla Mesai (sa)', 'tip' => 'tamsayi', 'topla' => true],
                ],
                'satirlar' => $gunSaySatir,
                'toplam'   => true,
            ],
        ];
        xlsx_indir($dosyaAdi . '.xlsx', $sayfalar, $urlOlustur(['csv' => '1']), [
            'baslik' => 'Aylık Puantaj Çizelgesi — ' . $tablo['ay_baslik'],
            'yazar'  => 'İşçi Takip',
        ]);
    }

    export_audit('isci_takip', 'aylik_puantaj', 'csv', $satirSay, $filtreAudit);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $dosyaAdi . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, "\xEF\xBB\xBF");

    $baslik = ['İşçi', 'Durum'];
    foreach ($tablo['gunler'] as $g) {
        $baslik[] = $g['n'] . ' ' . $gunKisa[$g['hg']];
    }
    array_push($baslik, 'X (Tam)', 'Y (Yarım)', 'Ç (Çift)', 'F (sa)', 'Hakediş (₺)');
    fputcsv($out, $baslik, ';', '"', '\\');

    $csvTemiz = static function (mixed $v): string {
        $s = (string)$v;
        if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) {
            return "'" . $s;
        }
        return $s;
    };

    foreach ($tablo['satirlar'] as $s) {
        $r = [
            $csvTemiz($s['ad_soyad']),
            ((int)$s['aktif'] === 1) ? 'Aktif' : 'Pasif',
        ];
        foreach ($tablo['gunler'] as $g) {
            $h = $s['hucre'][$g['tarih']] ?? null;
            $r[] = $h !== null ? $csvTemiz($h['kod']) : '';
        }
        $oz = $s['ozet'];
        array_push(
            $r,
            (int)$oz['tam'],
            (int)$oz['yarim'],
            (int)$oz['cift'],
            (int)$oz['fazla_saat'],
            number_format((float)$oz['toplam_hakedis'], 2, ',', '')
        );
        fputcsv($out, $r, ';', '"', '\\');
    }

    $gunSat = ['O gün çalışan', ''];
    foreach ($tablo['gunler'] as $g) {
        $gunSat[] = (int)($tablo['gun_ozet'][$g['tarih']]['calisan'] ?? 0);
    }
    array_push($gunSat, '', '', '', '', '');
    fputcsv($out, $gunSat, ';', '"', '\\');

    $ge = $tablo['genel'];
    $genelSat = ['GENEL TOPLAM (' . (int)$ge['isci_say'] . ' işçi)', ''];
    foreach ($tablo['gunler'] as $_) {
        $genelSat[] = '';
    }
    array_push(
        $genelSat,
        (int)$ge['tam'],
        (int)$ge['yarim'],
        (int)$ge['cift'],
        (int)$ge['fazla_saat'],
        number_format((float)$ge['toplam_hakedis'], 2, ',', '')
    );
    fputcsv($out, $genelSat, ';', '"', '\\');
    fclose($out);
    exit;
}

$yazdirUrl = $urlOlustur(['tip' => 'puantaj'], 'isci_takip_yazdir.php');
$csvUrl = $urlOlustur(['csv' => '1']);
$xlsxUrl = $urlOlustur(['xlsx' => '1']);
$geriUrl = $urlOlustur();
$cavusQueryEk = ($tumYetki && $ownerUid > 0) ? ('&cavus_uid=' . $ownerUid) : '';
$gunler = $tablo['gunler'];
$satirlar = $tablo['satirlar'];
$genel = $tablo['genel'];
$gunSay = count($gunler);
$ilkHg = $gunler !== [] ? (int)$gunler[0]['hg'] : 1;

render_header('Aylık Puantaj Çizelgesi');
?>
<style>
.it-sayfa input[type="month"] {
    min-height: 42px;
    padding: 8px 10px;
    border: 1px solid var(--border-strong);
    border-radius: var(--radius-sm);
    background: var(--card);
    color: var(--text);
    font: inherit;
}
.it-pnt-kontrol { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
.it-pnt-ay { display: inline-flex; align-items: center; gap: 4px; }
.it-pnt-ay > .btn { min-width: 36px; min-height: 42px; padding: 0 10px; font-size: 1.05rem; }
.it-pnt-ara { flex: 1 1 200px; max-width: 320px; }
.it-pnt-pasif { display: inline-flex; align-items: center; gap: 6px; font-size: .9rem; color: var(--muted); cursor: pointer; white-space: nowrap; }
.it-pnt-aksiyon { display: inline-flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-left: auto; }
.it-pnt-serit { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; font-size: .86rem; color: var(--muted); }
.it-pnt-gbtn { display: inline-flex; flex-direction: column; align-items: center; justify-content: center; gap: 1px; width: 100%; min-width: 34px; padding: 2px; cursor: pointer; user-select: none; }
.it-pnt-gun-cb { width: 14px; height: 14px; margin: 0; accent-color: var(--primary); cursor: pointer; }
.it-pnt-gn { font-weight: 700; font-size: .84rem; line-height: 1.1; }
.it-pnt-gk { font-size: .68rem; color: var(--muted); line-height: 1.1; }
.it-pnt-ozet-grup { display: inline-flex; flex-wrap: wrap; gap: 4px; }
.it-pnt-kisi-isim { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
.it-pnt-kisi-alt { padding: 8px 10px 10px; border-top: 1px solid var(--border); }
.it-pnt-kisi-aksiyon { display: flex; justify-content: flex-end; margin-bottom: 6px; }
.it-pnt-t-gunno { font-size: .7rem; color: var(--muted); line-height: 1; }
.it-pnt-t-kod { font-size: .78rem; font-weight: 700; margin-top: 2px; }
.it-hucre-alan { margin-bottom: 12px; }
.it-pnt-tum-sec { display: inline-flex; align-items: center; gap: 6px; cursor: pointer; }
.it-pnt-tum-sec input { width: 16px; height: 16px; margin: 0; accent-color: var(--primary); }
.it-pnt-cubuk-tipler { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.it-pnt-ustune { display: inline-flex; align-items: center; gap: 6px; font-size: .88rem; cursor: pointer; }
.it-pnt-tip-etiket { display: inline-block; margin-left: 4px; padding: 1px 5px; border-radius: 4px; font-size: .68rem; font-weight: 700; line-height: 1.25; background: var(--primary-soft); color: var(--primary); vertical-align: middle; white-space: nowrap; }
@media (max-width: 767px) {
    .it-sayfa input[type="month"] { font-size: 16px; flex: 1 1 auto; min-width: 0; }
    .it-pnt-ay { width: 100%; }
    .it-pnt-ay > .btn { min-width: 40px; min-height: 42px; }
    .it-pnt-ara { max-width: none; flex: 1 1 100%; }
    .it-pnt-aksiyon { margin-left: 0; width: 100%; justify-content: flex-end; }
    .it-pnt-masaustu { display: none; }
}
</style>
<link rel="stylesheet" href="assets/isci_takip.css?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1 ?>">
<script defer src="assets/isci_takip.js?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1 ?>"></script>
<?php render_flash(); ?>

<div class="it-sayfa it-kok" id="itPuantajKok"
     data-it-cavus-uid="<?= $ownerUid ?>"
     data-ay="<?= h($ay) ?>"
     data-can-edit="<?= $duzenleYetki ? '1' : '0' ?>"
     data-csrf="<?= h(csrf_token()) ?>"
     data-kaydet-url="isci_takip_kaydet.php">

<?php isci_takip_ust_bar('puantaj', 'Aylık Puantaj Çizelgesi', $ownerBilgi, 'Mesai girişi ve cari döküm ile senkronize aylık çizelge'); ?>

<div class="card">
    <form method="get" action="isci_takip_puantaj.php" class="it-pnt-kontrol">
        <?php if ($tumYetki && $ownerUid > 0): ?>
        <input type="hidden" name="cavus_uid" value="<?= $ownerUid ?>">
        <?php endif; ?>
        <div class="it-pnt-ay">
            <a class="btn btn-sm btn-ghost" href="<?= h($urlOlustur(['ay' => $oncekiAy])) ?>" aria-label="Önceki ay" title="Önceki ay">‹</a>
            <input type="month" name="ay" value="<?= h($ay) ?>" onchange="this.form.submit()" aria-label="Ay seçimi">
            <a class="btn btn-sm btn-ghost" href="<?= h($urlOlustur(['ay' => $sonrakiAy])) ?>" aria-label="Sonraki ay" title="Sonraki ay">›</a>
        </div>
        <div class="it-pnt-ara">
            <input type="search" name="q" value="<?= h($q) ?>" placeholder="İşçi adı, tip, kimlik veya telefon ara…" aria-label="İşçi ara" maxlength="80">
        </div>
        <label class="it-pnt-pasif">
            <input type="checkbox" name="pasif" value="1"<?= $pasif ? ' checked' : '' ?> onchange="this.form.submit()">
            Pasif işçileri göster
        </label>
        <button type="submit" class="btn btn-sm btn-ghost">Göster</button>
        <div class="it-pnt-aksiyon">
            <a class="btn btn-sm btn-ghost" target="_blank" rel="noopener" href="<?= h($yazdirUrl) ?>">🖨️ Yazdır</a>
            <?= export_menu($csvUrl, $xlsxUrl, 'Excel İndir') ?>
        </div>
    </form>
</div>

<div class="card it-pnt-serit">
    <span><span class="it-pnt-kod it-pnt-kod-tam">X</span> = Çalıştı (Tam Mesai)</span>
    <span><span class="it-pnt-kod it-pnt-kod-yarim">Y</span> = Yarım Gün</span>
    <span><span class="it-pnt-kod it-pnt-kod-cift">Ç</span> = Çift Yevmiye (2x Tam)</span>
    <span><span class="it-pnt-kod it-pnt-kod-fazla">F1–F7</span> = Fazla Mesai (ör. 2 saat → <strong>F2</strong>, Tam + 2 saat → <strong>X+F2</strong>)</span>
    <?php if ($duzenleYetki): ?>
    <span class="muted">· Hücreye tıklayarak tek gün düzenleyin; toplu işaretleme için işçi ve gün kutularını seçin.</span>
    <?php endif; ?>
</div>

<?php if ($duzenleYetki && $satirlar !== []): ?>
<div class="it-pnt-arac" role="toolbar" aria-label="Hızlı gün seçimi">
    <span class="muted">Gün seç:</span>
    <button type="button" class="btn btn-sm btn-ghost" data-it-pnt-gunsec="tum">Tüm Ay</button>
    <button type="button" class="btn btn-sm btn-ghost" data-it-pnt-gunsec="haftaici">Hafta İçi</button>
    <button type="button" class="btn btn-sm btn-ghost" data-it-pnt-gunsec="haftasonu">Hafta Sonu</button>
    <button type="button" class="btn btn-sm btn-ghost" data-it-pnt-gunsec="temizle">Seçimi Temizle</button>
</div>
<?php endif; ?>

<?php if ((int)$genel['ucret_eksik_gun'] > 0): ?>
<div class="it-uyari-kutu" role="status">
    <?= (int)$genel['ucret_eksik_gun'] ?> mesai gününde geçerli ücret tanımı eksik olduğu için tutar 0,00 ₺ görünüyor.
    <a href="<?= h($urlOlustur(['tur' => 'eksik_ucret'], 'isci_takip_rapor.php')) ?>">Eksik Ücret Kontrolü →</a>
</div>
<?php endif; ?>

<?php if ($satirlar === []): ?>
<div class="empty">
    <?php if ($q !== ''): ?>
        <p><strong>"<?= h($q) ?>"</strong> aramasına uyan işçi bulunamadı.</p>
        <p><a class="btn btn-sm btn-ghost" href="<?= h($urlOlustur(['q' => null])) ?>">Aramayı Temizle</a></p>
    <?php elseif (!$pasif): ?>
        <p>Bu çavuş için aktif işçi kaydı bulunamadı.</p>
        <p class="muted">Yeni işçi eklemek için İşçi Ekle sayfasını kullanabilir veya pasif işçileri gösterebilirsiniz.</p>
        <p>
            <a class="btn btn-sm btn-primary" href="<?= h($urlOlustur([], 'isci_takip_ekle.php')) ?>">+ İşçi Ekle</a>
            <a class="btn btn-sm btn-ghost" href="<?= h($urlOlustur(['pasif' => '1'])) ?>">Pasif İşçileri Göster</a>
        </p>
    <?php else: ?>
        <p>Kayıtlı işçi bulunamadı.</p>
        <p><a class="btn btn-sm btn-primary" href="<?= h($urlOlustur([], 'isci_takip_ekle.php')) ?>">+ İşçi Ekle</a></p>
    <?php endif; ?>
</div>
<?php else: ?>

<!-- ≥768px: 31 Günlük Puantaj Matrisi -->
<div class="it-pnt-masaustu">
    <div class="it-pnt-wrap" data-tasarim="serbest">
        <table class="it-pnt-grid it-pnt-tablo">
            <thead>
            <tr>
                <th class="it-pnt-isim" scope="col">
                    <?php if ($duzenleYetki): ?>
                    <label class="it-pnt-tum-sec">
                        <input type="checkbox" id="itPntTumIsciler" aria-label="Tüm işçileri seç">
                        <span>İşçi (<?= count($satirlar) ?>)</span>
                    </label>
                    <?php else: ?>
                    <span>İşçi (<?= count($satirlar) ?>)</span>
                    <?php endif; ?>
                </th>
                <?php foreach ($gunler as $g): ?>
                <th class="it-pnt-gun-th<?= $g['hs'] ? ' it-hs' : '' ?><?= $g['bugun'] ? ' it-bugun' : '' ?>" scope="col" data-tarih="<?= h($g['tarih']) ?>">
                    <label class="it-pnt-gbtn" title="<?= h($g['n'] . ' ' . $tablo['ay_baslik'] . ' ' . $gunUzun[$g['hg']]) ?>">
                        <?php if ($duzenleYetki): ?>
                        <input type="checkbox"
                               class="it-pnt-gun-cb"
                               data-it-pnt-gun="<?= h($g['tarih']) ?>"
                               value="<?= h($g['tarih']) ?>"
                               data-tarih="<?= h($g['tarih']) ?>"
                               data-hs="<?= $g['hs'] ? '1' : '0' ?>"
                               aria-label="<?= h($g['n'] . ' ' . $tablo['ay_baslik'] . ' seç') ?>">
                        <?php endif; ?>
                        <span class="it-pnt-gn"><?= (int)$g['n'] ?></span>
                        <span class="it-pnt-gk"><?= h($gunKisa[$g['hg']]) ?></span>
                    </label>
                </th>
                <?php endforeach; ?>
                <th class="it-pnt-ozet" scope="col" title="Tam Mesai">X</th>
                <th class="it-pnt-ozet" scope="col" title="Yarım Gün">Y</th>
                <th class="it-pnt-ozet" scope="col" title="Çift Yevmiye">Ç</th>
                <th class="it-pnt-ozet" scope="col" title="Fazla Mesai (saat)">F(sa)</th>
                <th class="it-pnt-ozet" scope="col" title="Dönem Hakediş">Hakediş ₺</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($satirlar as $s):
                $iid = (int)$s['id'];
                $isim = (string)$s['ad_soyad'];
                $tipAd = trim((string)($s['isci_tipi_ad'] ?? ''));
                $aktifMi = (int)$s['aktif'] === 1;
                $oz = $s['ozet'];
            ?>
            <tr class="<?= $aktifMi ? '' : 'it-pasif' ?>" data-isci-id="<?= $iid ?>" data-aktif="<?= $aktifMi ? '1' : '0' ?>">
                <th class="it-pnt-isim" scope="row">
                    <?php if ($duzenleYetki): ?>
                    <input type="checkbox" data-it-pnt-isci="<?= $iid ?>" value="<?= $iid ?>" aria-label="Seç: <?= h($isim) ?>">
                    <?php endif; ?>
                    <a href="isci_takip_cari.php?isci_id=<?= $iid ?><?= h($cavusQueryEk) ?>"><?= h($isim) ?></a>
                    <?php if ($tipAd !== ''): ?><span class="it-pnt-tip-etiket"><?= h($tipAd) ?></span><?php endif; ?>
                    <?php if (!$aktifMi): ?><small class="muted">(Pasif)</small><?php endif; ?>
                </th>
                <?php foreach ($gunler as $g):
                    $t = $g['tarih'];
                    $h = $s['hucre'][$t] ?? null;
                    $gTip = $h ? (string)$h['gun_tipi'] : '';
                    $fSaat = $h ? (int)$h['fazla_saat'] : 0;
                    $kod = $h ? (string)$h['kod'] : '';
                    $notlar = $h ? (string)$h['notlar'] : '';
                    $uEksik = $h && !empty($h['ucret_eksik']);
                    $rozetCls = match ($gTip) {
                        'tam'   => 'it-pnt-kod-tam',
                        'yarim' => 'it-pnt-kod-yarim',
                        'cift'  => 'it-pnt-kod-cift',
                        default => $fSaat > 0 ? 'it-pnt-kod-fazla' : '',
                    };
                    $hucreSinif = 'it-pnt-hucre';
                    if ($gTip !== '') {
                        $hucreSinif .= ' it-h-' . $gTip;
                    } elseif ($fSaat > 0) {
                        $hucreSinif .= ' it-h-fazla';
                    } else {
                        $hucreSinif .= ' it-h-bos';
                    }
                    if ($g['hs']) $hucreSinif .= ' it-hs';
                    if ($g['bugun']) $hucreSinif .= ' it-bugun';
                    if ($uEksik) $hucreSinif .= ' it-ucret-eksik';
                    if ($duzenleYetki) $hucreSinif .= ' it-duz';
                    $titleParca = [];
                    if ($kod !== '') $titleParca[] = $kod;
                    if ($notlar !== '') $titleParca[] = $notlar;
                    if ($uEksik) $titleParca[] = 'Ücret tanımlı değil';
                ?>
                <td class="<?= h($hucreSinif) ?>"
                    data-it-hucre
                    data-isci-id="<?= $iid ?>"
                    data-isci-isim="<?= h($isim) ?>"
                    data-isim="<?= h($isim) ?>"
                    data-tarih="<?= h($t) ?>"
                    data-gun-tipi="<?= h($gTip) ?>"
                    data-fazla-saat="<?= $fSaat ?>"
                    data-notlar="<?= h($notlar) ?>"
                    data-aktif="<?= $aktifMi ? '1' : '0' ?>"
                    <?= $titleParca !== [] ? 'title="' . h(implode(' · ', $titleParca)) . '"' : '' ?>><?php if ($kod !== ''): ?><span class="it-pnt-kod <?= h($rozetCls) ?>"><?= h($kod) ?></span><?php else: ?><span class="muted">·</span><?php endif; ?></td>
                <?php endforeach; ?>
                <td class="it-pnt-ozet num" data-it-ozet="tam"><?= (int)$oz['tam'] ?></td>
                <td class="it-pnt-ozet num" data-it-ozet="yarim"><?= (int)$oz['yarim'] ?></td>
                <td class="it-pnt-ozet num" data-it-ozet="cift"><?= (int)$oz['cift'] ?></td>
                <td class="it-pnt-ozet num" data-it-ozet="fazla_saat"><?= (int)$oz['fazla_saat'] ?></td>
                <td class="it-pnt-ozet num" data-it-ozet="toplam_hakedis"><?= h(it_para_fmt((float)$oz['toplam_hakedis'])) ?><?= (int)$oz['ucret_eksik_gun'] > 0 ? ' <span title="Ücret eksik gün var">⚠</span>' : '' ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr class="it-pnt-gunozet">
                <th class="it-pnt-isim" scope="row">O gün çalışan</th>
                <?php foreach ($gunler as $g):
                    $cSay = (int)($tablo['gun_ozet'][$g['tarih']]['calisan'] ?? 0);
                ?>
                <td class="<?= $g['hs'] ? 'it-hs' : '' ?><?= $g['bugun'] ? ' it-bugun' : '' ?>" data-it-gun-say="<?= h($g['tarih']) ?>"><?= $cSay > 0 ? $cSay : '·' ?></td>
                <?php endforeach; ?>
                <td colspan="5"></td>
            </tr>
            <tr class="it-pnt-genel">
                <th class="it-pnt-isim" scope="row">Genel Toplam</th>
                <td colspan="<?= $gunSay ?>"><?= (int)$genel['isci_say'] ?> işçi</td>
                <td class="it-pnt-ozet num" data-it-genel="tam"><?= (int)$genel['tam'] ?></td>
                <td class="it-pnt-ozet num" data-it-genel="yarim"><?= (int)$genel['yarim'] ?></td>
                <td class="it-pnt-ozet num" data-it-genel="cift"><?= (int)$genel['cift'] ?></td>
                <td class="it-pnt-ozet num" data-it-genel="fazla_saat"><?= (int)$genel['fazla_saat'] ?></td>
                <td class="it-pnt-ozet num" data-it-genel="toplam_hakedis"><?= h(it_para_fmt((float)$genel['toplam_hakedis'])) ?></td>
            </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- <768px: Mobil Takvim Kartları -->
<div class="it-pnt-mobil">
    <div class="card it-pnt-genel-kart">
        <div class="it-pnt-ozet-grup">
            <strong><?= (int)$genel['isci_say'] ?> işçi</strong>
            <span class="it-rozet">X: <?= (int)$genel['tam'] ?></span>
            <span class="it-rozet">Y: <?= (int)$genel['yarim'] ?></span>
            <span class="it-rozet">Ç: <?= (int)$genel['cift'] ?></span>
            <span class="it-rozet it-rozet-fazla">F: <?= (int)$genel['fazla_saat'] ?> sa</span>
            <span class="it-rozet it-rozet-cift"><?= h(it_para_fmt((float)$genel['toplam_hakedis'])) ?></span>
        </div>
    </div>

    <?php foreach ($satirlar as $s):
        $iid = (int)$s['id'];
        $isim = (string)$s['ad_soyad'];
        $tipAd = trim((string)($s['isci_tipi_ad'] ?? ''));
        $aktifMi = (int)$s['aktif'] === 1;
        $oz = $s['ozet'];
    ?>
    <details class="card it-pnt-kisi<?= $aktifMi ? '' : ' it-pasif' ?>" data-isci-id="<?= $iid ?>">
        <summary>
            <?php if ($duzenleYetki): ?>
            <input type="checkbox" class="it-pnt-msec" data-it-pnt-isci="<?= $iid ?>" value="<?= $iid ?>" aria-label="Seç: <?= h($isim) ?>" onclick="event.stopPropagation()">
            <?php endif; ?>
            <span class="it-pnt-kisi-isim">
                <strong><?= h($isim) ?></strong>
                <?php if ($tipAd !== ''): ?><span class="it-pnt-tip-etiket"><?= h($tipAd) ?></span><?php endif; ?>
                <?php if (!$aktifMi): ?><small class="muted">(Pasif)</small><?php endif; ?>
            </span>
            <span class="it-pnt-ozet-grup">
                <span class="it-rozet it-rozet-tam">X <?= (int)$oz['tam'] ?></span>
                <span class="it-rozet it-rozet-yarim">Y <?= (int)$oz['yarim'] ?></span>
                <span class="it-rozet it-rozet-cift">Ç <?= (int)$oz['cift'] ?></span>
                <span class="it-rozet it-rozet-fazla">F <?= (int)$oz['fazla_saat'] ?> sa</span>
                <span class="it-rozet"><?= h(it_para_fmt((float)$oz['toplam_hakedis'])) ?></span>
            </span>
        </summary>
        <div class="it-pnt-kisi-alt">
            <div class="it-pnt-kisi-aksiyon">
                <a class="btn btn-sm btn-ghost" href="isci_takip_cari.php?isci_id=<?= $iid ?><?= h($cavusQueryEk) ?>">Cari Döküm →</a>
            </div>
            <div class="it-pnt-takvim" role="grid" aria-label="<?= h($isim . ' — ' . $tablo['ay_baslik']) ?>">
                <?php foreach ($gunKisa as $hn => $hk): ?>
                <span class="it-pnt-tbas<?= $hn >= 6 ? ' it-hs' : '' ?>"><?= h($hk) ?></span>
                <?php endforeach; ?>
                <?php for ($i = 1; $i < $ilkHg; $i++): ?>
                <span class="it-pnt-bos" aria-hidden="true"></span>
                <?php endfor; ?>
                <?php foreach ($gunler as $g):
                    $t = $g['tarih'];
                    $h = $s['hucre'][$t] ?? null;
                    $gTip = $h ? (string)$h['gun_tipi'] : '';
                    $fSaat = $h ? (int)$h['fazla_saat'] : 0;
                    $kod = $h ? (string)$h['kod'] : '';
                    $notlar = $h ? (string)$h['notlar'] : '';
                    $rozetCls = match ($gTip) {
                        'tam'   => 'it-pnt-kod-tam',
                        'yarim' => 'it-pnt-kod-yarim',
                        'cift'  => 'it-pnt-kod-cift',
                        default => $fSaat > 0 ? 'it-pnt-kod-fazla' : '',
                    };
                ?>
                <button type="button"
                        class="it-pnt-gun<?= $g['hs'] ? ' it-hs' : '' ?><?= $g['bugun'] ? ' it-bugun' : '' ?>"
                        data-it-hucre
                        data-isci-id="<?= $iid ?>"
                        data-isci-isim="<?= h($isim) ?>"
                        data-isim="<?= h($isim) ?>"
                        data-tarih="<?= h($t) ?>"
                        data-gun-tipi="<?= h($gTip) ?>"
                        data-fazla-saat="<?= $fSaat ?>"
                        data-notlar="<?= h($notlar) ?>"
                        data-aktif="<?= $aktifMi ? '1' : '0' ?>"<?= $duzenleYetki ? '' : ' disabled' ?>>
                    <span class="it-pnt-t-gunno"><?= (int)$g['n'] ?></span>
                    <span class="it-pnt-t-kod"><?= $kod !== '' ? '<span class="it-pnt-kod ' . h($rozetCls) . '">' . h($kod) . '</span>' : '·' ?></span>
                </button>
                <?php endforeach; ?>
            </div>
        </div>
    </details>
    <?php endforeach; ?>
</div>

<?php endif; ?>

<?php if ($duzenleYetki): ?>
<!-- Tek Hücre Düzenleme Modalı -->
<div class="pm-overlay" id="itHucreModal" hidden>
    <div class="pm-dialog" role="dialog" aria-modal="true" aria-labelledby="itHucreBaslik">
        <div class="pm-header">
            <h2 class="pm-title" id="itHucreBaslik">Mesai Düzenle</h2>
            <button type="button" class="pm-close" data-it-modal-kapat aria-label="Kapat">×</button>
        </div>
        <form id="itHucreForm" method="post" action="isci_takip_kaydet.php">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="puantaj_hucre_kaydet">
            <input type="hidden" name="cavus_uid" value="<?= $ownerUid ?>">
            <input type="hidden" name="geri" value="<?= h($geriUrl) ?>">
            <input type="hidden" name="isci_id" id="itHucreIsciId" value="">
            <input type="hidden" name="tarih" id="itHucreTarih" value="">
            <input type="hidden" name="gun_tipi" id="itHucreGunTipi" value="">
            <div class="pm-body">
                <p class="it-modal-hata" id="itHucreHata" role="alert" hidden></p>
                <div class="it-hucre-alan">
                    <span class="form-label">Gün Türü</span>
                    <div class="it-hucre-tip-grup" role="group" aria-label="Gün türü seçimi">
                        <button type="button" class="it-hucre-tip-btn" data-it-hucre-gun="" data-tip="">Yok</button>
                        <button type="button" class="it-hucre-tip-btn" data-it-hucre-gun="tam" data-tip="tam">X · Çalıştı</button>
                        <button type="button" class="it-hucre-tip-btn" data-it-hucre-gun="yarim" data-tip="yarim">Y · Yarım</button>
                        <button type="button" class="it-hucre-tip-btn" data-it-hucre-gun="cift" data-tip="cift">Ç · Çift (2x)</button>
                    </div>
                </div>
                <div class="it-hucre-alan">
                    <label for="itHucreFazla" class="form-label">Fazla Mesai</label>
                    <select id="itHucreFazla" name="fazla_saat">
                        <option value="0">Yok</option>
                        <?php for ($fs = 1; $fs <= 7; $fs++): ?>
                        <option value="<?= $fs ?>">F<?= $fs ?> (<?= $fs ?> saat)</option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="it-hucre-alan">
                    <label for="itHucreNot" class="form-label">Not</label>
                    <input type="text" id="itHucreNot" name="notlar" maxlength="255" placeholder="İsteğe bağlı mesai notu">
                </div>
            </div>
            <div class="pm-footer">
                <button type="button" class="btn btn-danger pm-del-btn" id="itHucreTemizleBtn">Temizle</button>
                <button type="button" class="btn btn-ghost" data-it-modal-kapat>İptal</button>
                <button type="submit" class="btn btn-primary">Kaydet</button>
            </div>
        </form>
    </div>
</div>

<!-- Yapışkan Toplu İşlem Çubuğu -->
<div class="it-pnt-cubuk" id="itPntCubuk" role="region" aria-label="Toplu puantaj uygulama" hidden>
    <input type="hidden" id="itPntTip" value="tam">
    <div class="it-pnt-cubuk-ust">
        <strong id="itPntSayac">0 işçi × 0 gün</strong>
    </div>
    <div class="it-pnt-cubuk-tipler" role="group" aria-label="Uygulanacak mesai tipi">
        <button type="button" class="it-pnt-tip-btn is-aktif" data-it-pnt-tip="tam" data-tip="tam" aria-pressed="true">X · Tam</button>
        <button type="button" class="it-pnt-tip-btn" data-it-pnt-tip="yarim" data-tip="yarim" aria-pressed="false">Y · Yarım</button>
        <button type="button" class="it-pnt-tip-btn" data-it-pnt-tip="cift" data-tip="cift" aria-pressed="false">Ç · Çift</button>
        <button type="button" class="it-pnt-tip-btn" data-it-pnt-tip="fazla" data-tip="fazla" aria-pressed="false">F · Fazla</button>
        <button type="button" class="it-pnt-tip-btn" data-it-pnt-tip="temizle" data-tip="temizle" aria-pressed="false">Temizle</button>
        <select id="itPntFazlaSaat" aria-label="Fazla mesai saati" style="width:auto;min-width:130px" hidden>
            <?php for ($fs = 1; $fs <= 7; $fs++): ?>
            <option value="<?= $fs ?>">F<?= $fs ?> (<?= $fs ?> saat)</option>
            <?php endfor; ?>
        </select>
    </div>
    <div class="it-pnt-cubuk-alt">
        <label class="it-pnt-ustune">
            <input type="checkbox" id="itPntUstune" onchange="var y=document.getElementById('itPntUstuneYaz');if(y)y.checked=this.checked;">
            <input type="checkbox" id="itPntUstuneYaz" hidden aria-hidden="true">
            Mevcut kayıtların üzerine yaz
        </label>
        <button type="button" class="btn btn-sm btn-primary" id="itPntUygulaBtn">Toplu Uygula</button>
    </div>
</div>
<?php endif; ?>

</div>
<?php render_footer(); ?>
