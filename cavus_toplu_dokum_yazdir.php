<?php
// =========================================================
// cavus_toplu_dokum_yazdir.php — Çavuş Toplu Döküm (Sprint Print-PDKS-01)
//
// cavus_toplu_dokum.php'nin YAZDIRILABİLİR, SALT OKUNUR görünümü — MEVCUT
// filtreleri (ay/çavuş) AYNEN uygular ve KENDİ agregasyon mantığını YAZMAZ:
// pdks_rapor_cavus_toplu_dokum() REUSE edilir (rapor_yazdir.php emsali).
//
// ⚠ Güvenlik: sayfa require_pdks_rapor() ile açılır — cavus_toplu_dokum.php
// İLE AYNI yetki. Hakediş kolonu AYRICA pdks_rapor_can('financial') ister;
// bu kontrol sunucu tarafında ZORUNLUDUR, URL ile ATLANAMAZ.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/pdks_gunluk.php';
require_once __DIR__ . '/config/pdks_hakedis.php';
require_once __DIR__ . '/config/pdks_cari.php';
require_once __DIR__ . '/config/pdks_rapor.php';
require_once __DIR__ . '/config/pdks_faz8b_cavus_b.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/print_helpers.php';
$auth_user = require_login();
require_pdks_rapor();

$pdo = db();
pdks_gunluk_sayfa_kapisi($pdo);

// v618: ekranla AYNI tarih kuralı (ay varsayılan + isteğe bağlı bas/bit gün aralığı)
$aralik = pdks_rapor_toplu_dokum_aralik($_GET);
$ay = $aralik['ay'];
$start = $aralik['bas'];
$end = $aralik['bit'];

$cavusId = filter_var($_GET['cavus'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$cavusId = $cavusId === false ? null : (int)$cavusId;

$depo = function_exists('active_depot') ? (active_depot() ?? '') : '';

$faz8aHazir = pdks_gunluk_faz8a_sema_hazir($pdo);

$finansalGosterilebilir =
    pdks_rapor_can('financial')
    && function_exists('pdks_hakedis_sema_hazir')
    && pdks_hakedis_sema_hazir($pdo);

$satirlar = $faz8aHazir
    ? pdks_rapor_cavus_toplu_dokum($ay, $depo !== '' ? $depo : null, $cavusId, $finansalGosterilebilir, $pdo, $start, $end)
    : [];

$bKapanislar = ($finansalGosterilebilir && pdks_faz8b_cavus_ucret_b_sema_hazir($pdo))
    ? pdks_faz8b_cavus_ucret_b_kapanis_listesi($cavusId, $start, $end, 'valid', $pdo)
    : [];

$cavusAdi = null;
if ($cavusId !== null) {
    $stC = $pdo->prepare("SELECT name FROM foremen WHERE id = ?");
    $stC->execute([$cavusId]);
    $cavusAdi = $stC->fetchColumn() ?: null;
}

$toplamIsci = 0;
$toplamTip = [];       // v299: tip kayıt defterinden — sutun anahtarı => toplam
foreach (pdks_gunluk_tip_sutunlari() as $tc) $toplamTip[$tc['sutun']] = 0;
$toplamEksik = 0;
$toplamFm = 0;   // v407: toplam fazla mesai saati
$toplamSvB = 0; $toplamSvK = 0;   // v512: toplam servis adedi
$toplamCift = 0;   // çift yevmiyeli kişi (Toplam İşçi'nin İÇİNDE)
foreach ($satirlar as $r) {
    $toplamCift  += (int)($r['cift'] ?? 0);
    $toplamIsci  += (int)$r['toplam_isci'];
    foreach ($toplamTip as $sk => $_) $toplamTip[$sk] += (int)($r[$sk] ?? 0);
    $toplamEksik += (int)$r['eksik_cikis'];
    $toplamFm    += (int)($r['fm_saat'] ?? 0);
    $toplamSvB   += (int)($r['servis_buyuk'] ?? 0);
    $toplamSvK   += (int)($r['servis_kucuk'] ?? 0);
}
$svGoster = ($toplamSvB + $toplamSvK) > 0;   // v512: ekranla AYNI kural
$ciftGoster = $toplamCift > 0;               // ekranla AYNI kural

// Hakediş kolonu yalnız yetkiliye çizilir; yetkisizde kolon hiç AÇILMAZ
// (bir kolon dolusu "—" basmak kâğıtta yer kaybıdır).
// Rampacı sütunu 0 olsa da görünür; Karışık yalnız atanmamış kayıt varsa.
$tipSut = array_values(array_filter(pdks_gunluk_tip_sutunlari(), static fn($c) => $c['sistem'] || (int)($toplamTip[$c['sutun']] ?? 0) > 0));
$kolonSayisi = ($finansalGosterilebilir ? 8 : 7) + PDKS_FAZ8B_OZET_FM_SUTUN + count($tipSut) + ($svGoster ? 2 : 0) + ($ciftGoster ? 1 : 0);
$mode = 'summary';
$orientation = print_orientation($mode, $kolonSayisi);

$geriUrl = 'cavus_toplu_dokum.php?' . http_build_query(array_filter([
    'ay' => $ay,
    'bas' => $aralik['tam_ay'] ? null : $start,
    'bit' => $aralik['tam_ay'] ? null : $end,
    'cavus' => $cavusId,
], fn($v) => $v !== null && $v !== ''));

render_print_page_start('Çavuş Toplu Döküm', 'account', $mode, $orientation, ['print_pdks.css']);
?>
<div class="print-sheet">
    <div class="pr-actions no-print">
        <button type="button" onclick="window.print()" class="pr-btn pr-btn-primary">🖨️ Yazdır</button>
        <a href="<?= h($geriUrl) ?>" class="pr-btn">← Döküme Dön</a>
    </div>

    <?= render_print_header_html(
        'ÇAVUŞ TOPLU DÖKÜM',
        $aralik['etiket']
            . ($depo !== '' ? ' · ' . $depo : '')
            . ($cavusAdi !== null ? ' · ' . $cavusAdi : ' · Tüm çavuşlar'),
        'Yazdırma: ' . date('d.m.Y H:i')
    ) ?>

    <?php if (!$faz8aHazir): ?>
    <p style="font-size:.9rem">Günlük işçi work-period şeması hazır olmadığı için döküm üretilemiyor.</p>
    <?php else: ?>

    <h3 class="pr-section"><?= $aralik['tam_ay'] ? 'Ay Özeti' : 'Aralık Özeti' ?></h3>
    <div class="print-summary-row">
        <?php foreach ($tipSut as $tc): ?><div class="print-summary-box"><div class="psb-label"><?= h($tc['sayac']) ?></div><div class="psb-value"><?= (int)$toplamTip[$tc['sutun']] ?></div></div><?php endforeach; ?>
        <div class="print-summary-box"><div class="psb-label">Toplam İşçi</div><div class="psb-value"><?= $toplamIsci ?></div></div>
        <?php if ($ciftGoster): ?><div class="print-summary-box"><div class="psb-label">Çift Yevmiye</div><div class="psb-value"><?= $toplamCift ?></div></div><?php endif; ?>
        <div class="print-summary-box<?= $toplamEksik > 0 ? ' psb-warn' : '' ?>"><div class="psb-label">Eksik Çıkış</div><div class="psb-value"><?= $toplamEksik ?></div></div>
        <?php if ($svGoster): ?><div class="print-summary-box"><div class="psb-label">Servis — Büyük</div><div class="psb-value"><?= $toplamSvB ?></div></div>
        <div class="print-summary-box"><div class="psb-label">Servis — Küçük</div><div class="psb-value"><?= $toplamSvK ?></div></div><?php endif; ?>
        <div class="print-summary-box"><div class="psb-label">Toplam FM (saat)</div><div class="psb-value"><?= $toplamFm ?></div></div>
        <div class="print-summary-box"><div class="psb-label">Mesai Günü</div><div class="psb-value"><?= count($satirlar) ?></div></div>
    </div>

    <h3 class="pr-section">Gün Bazlı Döküm</h3>
    <table class="print-table">
        <thead>
        <tr>
            <th>Tarih</th>
            <th>Çavuş</th>
            <?php foreach ($tipSut as $tc): ?><th><?= h($tc['kisa']) ?></th><?php endforeach; ?>
            <th>Toplam İşçi</th>
            <?php for ($fs = 1; $fs <= PDKS_FAZ8B_OZET_FM_SUTUN; $fs++): ?><th><?= $fs ?><?= $fs === PDKS_FAZ8B_OZET_FM_SUTUN ? '+' : '.' ?> Saat</th><?php endfor; ?>
            <?php if ($ciftGoster): ?><th>Çift Yevmiye</th><?php endif; ?>
            <th>Toplam FM (sa)</th>
            <?php if ($svGoster): ?><th>Servis — Büyük</th><th>Servis — Küçük</th><?php endif; ?>
            <?php if ($finansalGosterilebilir): ?><th>Hakediş</th><?php endif; ?>
            <th>İlk Giriş</th>
            <th>Son Çıkış</th>
            <th>Eksik Çıkış</th>
        </tr>
        </thead>
        <tbody>
        <?php $gSon = null; $gNo = 1; foreach ($satirlar as $r): $hakedis = $r['hakedis'];
            $gYeni = ($gSon !== $r['tarih']); if ($gYeni) { $gNo = 1 - $gNo; $gSon = $r['tarih']; } ?>
        <tr class="ctd-g<?= $gNo ?><?= $gYeni ? ' ctd-gyeni' : '' ?>">
            <td><?= h(date('d.m.Y', strtotime($r['tarih']))) ?></td>
            <td><?= h($r['cavus_adi']) ?><?= $r['cavus_kodu'] !== '' ? ' (' . h($r['cavus_kodu']) . ')' : '' ?></td>
            <?php foreach ($tipSut as $tc): ?><td class="num"><?= (int)($r[$tc['sutun']] ?? 0) ?></td><?php endforeach; ?>
            <td class="num"><?= (int)$r['toplam_isci'] ?></td>
            <?php foreach (pdks_faz8b_fm_kovalari((array)($r['fm_dagilim'] ?? [])) as $kv): ?><td class="num"><?= $kv > 0 ? (int)$kv : '·' ?></td><?php endforeach; ?>
            <?php if ($ciftGoster): $ciftN = (int)($r['cift'] ?? 0); $ciftKir = pdks_rapor_cift_tip_metni((array)($r['cift_tipler'] ?? [])); ?>
            <td class="num"><?php if ($ciftN > 0): ?><?= $ciftN ?><?php if ($ciftKir !== ''): ?><br><small><?= h($ciftKir) ?></small><?php endif; ?><?php else: ?>·<?php endif; ?></td>
            <?php endif; ?>
            <td class="num"><?= (int)($r['fm_saat'] ?? 0) > 0 ? (int)$r['fm_saat'] : '·' ?></td>
            <?php if ($svGoster): foreach (['buyuk', 'kucuk'] as $svAn): $svAdet = (int)($r['servis_' . $svAn] ?? 0); $svTutar = $r['servis_' . $svAn . '_tutar'] ?? null; ?>
            <td class="num"><?php if ($svAdet > 0): ?><?= $svAdet ?><?php if ($finansalGosterilebilir && $svTutar !== null && $hakedis !== null): ?><br><small><?= h(pdks_rapor_para_formatla($svTutar)) ?> <?= h($hakedis['currency']) ?></small><?php endif; ?><?php else: ?>·<?php endif; ?></td>
            <?php endforeach; endif; ?>
            <?php if ($finansalGosterilebilir): ?>
            <td><?php if ($hakedis === null): ?>Hesaplanmadı<?php else: ?><?= h(pdks_rapor_para_formatla($hakedis['total_amount'])) ?> <?= h($hakedis['currency']) ?> (<?= $hakedis['status'] === 'final' ? 'Kesin' : 'Taslak' ?>)<?php endif; ?></td>
            <?php endif; ?>
            <td><?= $r['ilk_giris'] ? h(date('H:i', strtotime($r['ilk_giris']))) : '—' ?></td>
            <td><?= $r['son_cikis'] ? h(date('H:i', strtotime($r['son_cikis']))) : '—' ?></td>
            <td class="num"><?= (int)$r['eksik_cikis'] ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($satirlar)): ?>
        <tr><td colspan="<?= $kolonSayisi ?>" class="pr-empty">Seçilen <?= $aralik['tam_ay'] ? 'ay' : 'tarih aralığı' ?> için kayıt bulunamadı.</td></tr>
        <?php endif; ?>
        </tbody>
        <?php if (!empty($satirlar)): ?>
        <tfoot>
        <tr>
            <td colspan="2">TOPLAM (<?= count($satirlar) ?> mesai günü)</td>
            <?php foreach ($tipSut as $tc): ?><td class="num"><?= (int)$toplamTip[$tc['sutun']] ?></td><?php endforeach; ?>
            <td class="num"><?= $toplamIsci ?></td>
            <?php $kvTop = array_fill(1, PDKS_FAZ8B_OZET_FM_SUTUN, 0);
            foreach ($satirlar as $r) foreach (pdks_faz8b_fm_kovalari((array)($r['fm_dagilim'] ?? [])) as $kn => $kv) $kvTop[$kn] += $kv;
            foreach ($kvTop as $kv): ?><td class="num"><?= (int)$kv ?></td><?php endforeach; ?>
            <?php if ($ciftGoster): ?><td class="num"><?= $toplamCift ?></td><?php endif; ?>
            <td class="num"><?= $toplamFm ?></td>
            <?php if ($svGoster): ?><td class="num"><?= $toplamSvB ?></td><td class="num"><?= $toplamSvK ?></td><?php endif; ?>
            <?php if ($finansalGosterilebilir): ?><td>—</td><?php endif; ?>
            <td>—</td>
            <td>—</td>
            <td class="num"><?= $toplamEksik ?></td>
        </tr>
        </tfoot>
        <?php endif; ?>
    </table>

    <?php endif; ?>

    <?php if ($bKapanislar): ?>
    <h3 class="pr-section">Çavuş Hakedişi (Yöntem B) — <?= h($aralik['etiket']) ?> Kapanışları</h3>
    <table class="print-table">
        <thead>
        <tr><th>Kapanış Tarihi</th><th>Çavuş</th><th>Devreden</th><th>Dönem Kişi-Gün</th><th>Hakediş Adedi</th><th>Birim Ücret</th><th>Tutar</th><th>Yeni Devir</th></tr>
        </thead>
        <tbody>
        <?php $bToplamlar = []; foreach ($bKapanislar as $k): $bToplamlar[$k['currency']] = ($bToplamlar[$k['currency']] ?? 0) + (float)$k['amount']; ?>
        <tr>
            <td><?= h(date('d.m.Y', strtotime($k['closure_date']))) ?></td>
            <td><?= h($k['foreman_name']) ?></td>
            <td class="num"><?= (int)$k['carry_in'] ?></td>
            <td class="num"><?= (int)$k['period_person_days'] ?></td>
            <td class="num"><?= (int)$k['earned_units'] ?> <small>(<?= (int)($k['unit_size'] ?? 25) ?> kişi-gün = 1)</small></td>
            <td><?= h(number_format((float)$k['unit_rate'], 2, ',', '.')) ?> <?= h($k['currency']) ?></td>
            <td><?= h(number_format((float)$k['amount'], 2, ',', '.')) ?> <?= h($k['currency']) ?></td>
            <td class="num"><?= (int)$k['carry_out'] ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p><?php foreach ($bToplamlar as $cur => $tp): ?>Toplam: <?= h(number_format($tp, 2, ',', '.')) ?> <?= h($cur) ?><br><?php endforeach; ?></p>
    <?php endif; ?>
</div>
<?php render_print_page_end(); ?>
