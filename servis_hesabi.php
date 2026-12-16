<?php
// =========================================================
// servis_hesabi.php — Servis Hesabı (servisçi cari; v532)
//
// Servis çavuş hakedişinden AYRI hesaplaşılır. Bu sayfa:
//  • seçilen aralıkta günlük/çavuş bazlı Büyük/Küçük adet × fiyat dökümü (SALT OKUNUR, canlı),
//  • servisçiye ödeme kaydı (DEĞİŞMEZ; yalnız gerekçeli iptal) ve güncel bakiye.
// Servis GİRİŞİ hâlâ çavuşun Mesai Detayı › 🚌 Servis Ücreti'nde yapılır. Hesap mantığı
// config/pdks_servis_hesap.php'dedir; burada SQL/hesap YAZMA.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/pdks_gunluk.php';
require_once __DIR__ . '/config/pdks_hakedis.php';
require_once __DIR__ . '/config/pdks_servis_hesap.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/pdks_cari.php';
require_once __DIR__ . '/config/xlsx_export.php';
$auth_user = require_login();
require_pdks_cari('accounts');
if (isset($_GET['xlsx'])) { require_perm('reports.export'); }

$pdo = db();
pdks_gunluk_sayfa_kapisi($pdo);

$depo = function_exists('active_depot') ? (active_depot() ?? '') : '';
$depoF = $depo !== '' ? $depo : null;
$servisHazir = pdks_servis_sema_hazir($pdo);

// ── Filtre ──
$ay = trim((string)($_GET['ay'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ay)) $ay = date('Y-m');
$bas = $ay . '-01';
$bit = date('Y-m-t', strtotime($bas));
$cavusId = filter_var($_GET['cavus'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$cavusId = $cavusId === false ? null : (int)$cavusId;

$cavuslar = $pdo->query('SELECT id, name FROM foremen ORDER BY is_active DESC, name ASC')->fetchAll();
$turler = pdks_servis_turleri();
$satirlar = $servisHazir ? pdks_servis_hesap_satirlari($bas, $bit, $depoF, $cavusId, $pdo) : [];
$ozet = pdks_servis_hesap_ozet($satirlar);
$cavusOzet = pdks_servis_hesap_cavus_ozet($satirlar);   // v662: üstte çavuş toplamları
$bakiye = $servisHazir ? pdks_servis_bakiye($depoF, $pdo) : [];
$tl = static fn(int $k): string => number_format($k / 100, 2, ',', '.');
$tarihTr = static fn(string $d): string => date('d.m.Y', strtotime($d));

// v662 — XLSX (Çavuş Toplu Döküm deseni): Çavuş Toplamları + Günlük Döküm (gün bandı). Kapı reports.export.
if (isset($_GET['xlsx'])) {
    $koyu = 'FF1F3A5F';
    $kol = static function (string $b, string $tip = 'metin', bool $topla = false, ?string $dolgu = null, ?string $bd = null) use ($koyu): array {
        $k = ['baslik' => $b, 'tip' => $tip, 'topla' => $topla, 'baslik_dolgu' => $bd ?? $koyu, 'baslik_yazi' => $bd === null ? 'FFFFFFFF' : 'FF1F2937'];
        if ($dolgu !== null) $k['dolgu'] = $dolgu;
        return $k;
    };
    $tekPara = count(array_unique(array_column($cavusOzet, 'para'))) <= 1;   // tutar yalnız tek para biriminde toplanır
    $c1 = [$kol('Çavuş'), $kol('Gün', 'tamsayi', true),
           $kol('Büyük (adet)', 'tamsayi', true, 'FFE0F2FE', 'FFA5D4F0'), $kol('Küçük (adet)', 'tamsayi', true, 'FFFEF3C7', 'FFFCD34D'),
           $kol('Tutar', 'tutar', $tekPara), $kol('Para Birimi'), $kol('Not')];
    $x1 = [];
    foreach ($cavusOzet as $c) {
        $x1[] = [$c['cavus'], $c['gun'], $c['buyuk'], $c['kucuk'], $c['tutar_kurus'] / 100, $c['para'],
                 trim(($c['fiyatsiz_gun'] ? $c['fiyatsiz_gun'] . ' gün fiyatsız' : '') . ($c['eski_kurus'] ? ' · çavuş hakedişinde ödenen: ' . $tl($c['eski_kurus']) : ''), ' ·')];
    }
    $c2 = [$kol('Tarih', 'tarih'), $kol('Çavuş'),
           $kol('Büyük (adet)', 'tamsayi', true, 'FFE0F2FE', 'FFA5D4F0'), $kol('Büyük Birim', 'tutar'),
           $kol('Küçük (adet)', 'tamsayi', true, 'FFFEF3C7', 'FFFCD34D'), $kol('Küçük Birim', 'tutar'),
           $kol('Tutar', 'tutar', $tekPara), $kol('Para Birimi'), $kol('Not')];
    $x2 = []; $bant = []; $ust = []; $gSon = null; $gNo = 1;
    foreach ($satirlar as $i => $sr) {
        if ($gSon !== $sr['tarih']) { $gNo = 1 - $gNo; $gSon = $sr['tarih']; if ($i > 0) $ust[] = $i; }
        $bant[$i] = $gNo;
        $not = [];
        if ($sr['fiyatsiz']) $not[] = 'Fiyat yok: ' . implode(', ', $sr['fiyatsiz']);
        if ($sr['hakedis_eski']) $not[] = 'Çavuş hakedişinde ödendi (bakiyeye katılmaz)';
        $x2[] = [$sr['tarih'], $sr['cavus'],
                 $sr['adet']['BUYUK'], $sr['birim']['BUYUK'] === null ? null : $sr['birim']['BUYUK'] / 100,
                 $sr['adet']['KUCUK'], $sr['birim']['KUCUK'] === null ? null : $sr['birim']['KUCUK'] / 100,
                 $sr['tutar_kurus'] / 100, $sr['para'], implode(' · ', $not)];
    }
    $cavusAd = $cavusId !== null ? (string)(current(array_filter($cavuslar, fn($c) => (int)$c['id'] === $cavusId))['name'] ?? 'Çavuş') : 'Tüm çavuşlar';
    $sayfa = [
        'ad' => 'Servis Hesabı', 'baslik' => 'Servis Hesabı — ' . $tarihTr($bas) . ' – ' . $tarihTr($bit),
        'aciklama' => ($depo !== '' ? $depo : 'Tüm depolar') . ' · ' . $cavusAd,
        'bloklar' => [
            ['baslik' => 'Çavuş Toplamları', 'sutunlar' => $c1, 'satirlar' => $x1, 'toplam' => true],
            ['baslik' => 'Günlük Döküm', 'sutunlar' => $c2, 'satirlar' => $x2, 'toplam' => true,
             'satir_bant' => $bant, 'bant_dolgu' => 'FFE2ECFA', 'satir_ust_cizgi' => $ust, 'ust_cizgi_renk' => 'FF9DB4D3'],
        ],
    ];
    export_audit('pdks', 'servis_hesabi', 'xlsx', count($x2), ['ay' => $ay, 'cavus' => $cavusId, 'depo' => $depo]);
    xlsx_indir('servis_hesabi_' . $ay . '.xlsx', [$sayfa]);
}

render_header('Servis Hesabı');
render_flash();
$base = function_exists('base_url') ? base_url() : '';
echo '<link rel="stylesheet" href="' . h($base) . 'assets/pdks.css?v=' . (int)@filemtime(__DIR__ . '/assets/pdks.css') . '">';
?>
<style>
@media print { .topbar, .sidebar, .bottomnav, .no-print, .page-head-actions { display:none !important; } .card { box-shadow:none; } }
/* v662: kutular kart zeminli + belirteç renkli (açık temada okunur, koyu temada kendiliğinden) */
.sv-h-kutular { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:10px; margin:0 0 16px; }
.sv-h-kutu { background:var(--card); border:1px solid var(--border); border-radius:var(--radius,10px); padding:10px 14px; box-shadow:var(--shadow); color:var(--text); }
.sv-h-kutu > span { display:block; color:var(--muted); font-size:.85rem; font-weight:600; }
.sv-h-kutu b { display:block; font-size:1.25rem; margin-top:2px; }
.sv-h-kutu.sv-h-borc b { color:var(--danger, #c0392b); }
.sv-h-sayi { text-align:right; white-space:nowrap; }
.sv-filtre { display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end; margin:0 0 18px; }
.sv-filtre label { display:flex; flex-direction:column; gap:4px; margin:0; }
.sv-filtre input[type="month"], .sv-filtre select { height:42px; width:auto; min-width:170px; padding:0 12px; border:1px solid var(--border-strong, var(--border)); border-radius:8px; background:var(--card); color:var(--text); font:inherit; box-sizing:border-box; }
.sv-filtre .btn { height:42px; }
@media (max-width:767px) { .sv-filtre input[type="month"], .sv-filtre select { font-size:16px; } }
.sv-h-baslik { font-size:1rem; margin:20px 0 8px; color:var(--text); }
.sv-h-aciklama { color:var(--text); opacity:.8; margin-top:0; }
.sv-h-tablo th, .sv-h-tablo td { padding:8px 12px; }
.sv-h-soluk { color:var(--muted); font-size:.85em; }
.sv-h-fiyatsiz { color:var(--danger, #c0392b); font-weight:600; }
.sv-h-tablo tfoot td { font-weight:700; background:var(--surface-2); border-top:2px solid var(--border-strong, var(--border)); }
/* Gün bandı (Çavuş Toplu Döküm ile aynı): aynı tarih aynı ton, tarih değişince ton + üst çizgi değişir */
#svTablo tbody tr.sv-g1 > td { background:#e2ecfa; }
#svTablo tbody tr.sv-g0 > td { background:var(--card); }
#svTablo tbody tr.sv-gyeni > td { border-top:2px solid #9db4d3; }
html[data-theme="dark"] #svTablo tbody tr.sv-g1 > td { background:#20314a; }
html[data-theme="dark"] #svTablo tbody tr.sv-gyeni > td { border-top-color:#41608a; }
#svTablo .sv-h-tarih { font-weight:700; }
/* Telefonda (kart görünümü) bant kartın tamamını boyar; hücre başı kalın çizgi yok */
@media (max-width:767px) {
    #svTablo tbody tr.sv-g1 { background:#e2ecfa; border-color:#9db4d3; }
    html[data-theme="dark"] #svTablo tbody tr.sv-g1 { background:#20314a; border-color:#41608a; }
    #svTablo tbody tr.sv-g1 > td, #svTablo tbody tr.sv-g0 > td { background:transparent; }
    #svTablo tbody tr.sv-gyeni > td { border-top:0; }
    .sv-h-tablo tfoot td { border-top:0; background:transparent; }
}
@media print { #svTablo tbody tr.sv-g1 > td { background:#f1f5fb; -webkit-print-color-adjust:exact; print-color-adjust:exact; } }
</style>

<div class="page-head">
    <h1>🚌 Servis Hesabı</h1>
    <div class="page-head-actions no-print">
        <a href="servis_odemeleri.php" class="btn btn-primary">💳 Servis Ödemeleri</a>
        <?php if ($servisHazir && can('reports.export')): ?><a href="<?= h('servis_hesabi.php?' . http_build_query(array_filter(['ay' => $ay, 'cavus' => $cavusId, 'xlsx' => '1'], fn($v) => $v !== null && $v !== ''))) ?>" class="btn">📊 XLSX İndir</a><?php endif; ?>
        <button type="button" class="btn btn-ghost" onclick="window.print()">🖨️ Yazdır</button>
        <a href="personel_takip.php" class="btn btn-geri btn-geri-ptak">← Personel Takibi</a>
    </div>
</div>

<p class="sv-h-aciklama">Servisçi ile ayrı hesaplaşılır; servis tutarı <b>çavuş hakedişine/bakiyesine yazılmaz</b>.
   Servis girişi çavuşun Mesai Detayı › 🚌 Servis Ücreti'nde yapılır; fiyat Çavuş Ücretleri › Servis Ücreti'ndedir.</p>

<?php if (!$servisHazir): ?>
<div class="card" style="padding:14px 16px">Servis tabloları kurulmamış (migrate.php › Servis Ücreti).</div>
<?php else: ?>

<form method="get" class="sv-filtre no-print" data-oto-filtre>
    <label><span class="form-label">Ay</span><input type="month" name="ay" value="<?= h($ay) ?>"></label>
    <label><span class="form-label">Çavuş</span>
        <select name="cavus"><option value="">Tümü</option>
        <?php foreach ($cavuslar as $c): ?>
            <option value="<?= (int)$c['id'] ?>"<?= $cavusId === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option>
        <?php endforeach; ?></select></label>
    <button class="btn btn-primary" type="submit">Göster</button>
</form>

<h2 class="sv-h-baslik">Güncel Bakiye (tüm zamanlar<?= $depo !== '' ? ' · ' . h($depo) : '' ?>)</h2>
<?php if (!$bakiye): ?><p class="muted">Henüz servis kaydı yok.</p><?php endif; ?>
<div class="sv-h-kutular">
<?php foreach ($bakiye as $cur => $b): ?>
    <div class="sv-h-kutu"><span>Servis tutarı (<?= h($cur) ?>)</span><b><?= $tl($b['servis_kurus']) ?></b></div>
    <div class="sv-h-kutu"><span>Ödenen</span><b><?= $tl($b['odeme_kurus']) ?></b></div>
    <div class="sv-h-kutu<?= $b['bakiye_kurus'] > 0 ? ' sv-h-borc' : '' ?>"><span><?= $b['bakiye_kurus'] >= 0 ? 'Servisçiye borç' : 'Avans (fazla ödeme)' ?></span><b><?= $tl(abs($b['bakiye_kurus'])) ?></b></div>
<?php endforeach; ?>
</div>

<h2 class="sv-h-baslik"><?= h($tarihTr($bas)) ?> – <?= h($tarihTr($bit)) ?> · Çavuş Toplamları</h2>
<div class="sv-h-kutular">
    <?php foreach ($ozet as $cur => $o): ?>
    <div class="sv-h-kutu"><span>Büyük servis (adet)</span><b><?= (int)$o['buyuk'] ?></b></div>
    <div class="sv-h-kutu"><span>Küçük servis (adet)</span><b><?= (int)$o['kucuk'] ?></b></div>
    <div class="sv-h-kutu"><span>Dönem servis tutarı (<?= h($cur) ?>)</span><b><?= $tl($o['tutar_kurus']) ?></b></div>
    <?php endforeach; ?>
</div>
<?php $paraSay = count(array_unique(array_column($cavusOzet, 'para'))); ?>
<div class="table-wrap">
<table class="data-table tablo-kart sv-h-tablo" id="svCavusTablo">
    <thead><tr>
        <th>Çavuş</th><th class="sv-h-sayi">Gün</th>
        <th class="sv-h-sayi">Büyük</th><th class="sv-h-sayi">Küçük</th>
        <th class="sv-h-sayi">Tutar</th><th>Not</th>
    </tr></thead>
    <tbody>
    <?php if (!$cavusOzet): ?><tr><td colspan="6" class="muted">Bu dönemde servis kaydı yok.</td></tr><?php endif; ?>
    <?php foreach ($cavusOzet as $c): ?>
        <tr>
            <td><strong><?= h($c['cavus']) ?></strong></td>
            <td class="sv-h-sayi"><?= (int)$c['gun'] ?></td>
            <td class="sv-h-sayi"><strong><?= (int)$c['buyuk'] ?></strong></td>
            <td class="sv-h-sayi"><strong><?= (int)$c['kucuk'] ?></strong></td>
            <td class="sv-h-sayi"><span><?= $tl($c['tutar_kurus']) ?> <span class="sv-h-soluk"><?= h($c['para']) ?></span></span></td>
            <td><?php if ($c['fiyatsiz_gun'] || $c['eski_kurus']): ?><span><?php if ($c['fiyatsiz_gun']): ?><span class="sv-h-fiyatsiz"><?= (int)$c['fiyatsiz_gun'] ?> gün fiyatsız</span> <?php endif; ?><?php if ($c['eski_kurus']): ?><span class="sv-h-soluk">Çavuş hakedişinde ödenen: <?= $tl($c['eski_kurus']) ?></span><?php endif; ?></span><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if (count($cavusOzet) > 1): ?>
    <tfoot><tr>
        <td>TOPLAM</td>
        <td class="sv-h-sayi"><?= array_sum(array_column($cavusOzet, 'gun')) ?></td>
        <td class="sv-h-sayi"><?= array_sum(array_column($cavusOzet, 'buyuk')) ?></td>
        <td class="sv-h-sayi"><?= array_sum(array_column($cavusOzet, 'kucuk')) ?></td>
        <td class="sv-h-sayi"><?= $paraSay === 1 ? '<span>' . $tl(array_sum(array_column($cavusOzet, 'tutar_kurus'))) . ' <span class="sv-h-soluk">' . h($cavusOzet[0]['para']) . '</span></span>' : '—' ?></td>
        <td></td>
    </tr></tfoot>
    <?php endif; ?>
</table>
</div>

<h2 class="sv-h-baslik"><?= h($tarihTr($bas)) ?> – <?= h($tarihTr($bit)) ?> · Günlük Döküm</h2>
<div class="table-wrap">
<table class="data-table tablo-kart sv-h-tablo" id="svTablo">
    <thead><tr>
        <th>Tarih</th><th>Çavuş</th>
        <th class="sv-h-sayi">Büyük</th><th class="sv-h-sayi">Küçük</th>
        <th class="sv-h-sayi">Tutar</th><th>Not</th>
    </tr></thead>
    <tbody>
    <?php if (!$satirlar): ?><tr><td colspan="6" class="muted">Bu dönemde servis kaydı yok.</td></tr><?php endif; ?>
    <?php $gSon = null; $gNo = 1; foreach ($satirlar as $s):
        $gYeni = ($gSon !== $s['tarih']); if ($gYeni) { $gNo = 1 - $gNo; $gSon = $s['tarih']; } ?>
        <tr class="sv-g<?= $gNo ?><?= $gYeni ? ' sv-gyeni' : '' ?>">
            <td class="sv-h-tarih"><a href="gunluk_isci_puantaj_detay.php?id=<?= (int)$s['session_id'] ?>"><?= h($tarihTr($s['tarih'])) ?></a></td>
            <td><?= h($s['cavus']) ?></td>
            <?php foreach (array_keys($turler) as $t): ?>
            <td class="sv-h-sayi"><span><?= (int)$s['adet'][$t] > 0 ? '<strong>' . (int)$s['adet'][$t] . '</strong>' : '<span class="sv-h-soluk">0</span>' ?><?php if ($s['adet'][$t] > 0 && $s['birim'][$t] !== null): ?> <span class="sv-h-soluk">× <?= $tl($s['birim'][$t]) ?></span><?php endif; ?></span></td>
            <?php endforeach; ?>
            <td class="sv-h-sayi"><span><?= $tl($s['tutar_kurus']) ?> <span class="sv-h-soluk"><?= h($s['para']) ?></span></span></td>
            <td><?php if ($s['fiyatsiz'] || $s['hakedis_eski']): ?><span><?php if ($s['fiyatsiz']): ?><span class="sv-h-fiyatsiz">Fiyat yok: <?= h(implode(', ', $s['fiyatsiz'])) ?></span> <?php endif; ?><?php if ($s['hakedis_eski']): ?><span class="sv-h-soluk">Çavuş hakedişinde ödendi (bakiyeye katılmaz)</span><?php endif; ?></span><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php endif; ?>
<?php render_footer(); ?>
