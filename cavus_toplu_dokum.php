<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/pdks_gunluk.php';
require_once __DIR__ . '/config/pdks_hakedis.php';
require_once __DIR__ . '/config/pdks_cari.php';
require_once __DIR__ . '/config/pdks_rapor.php';
require_once __DIR__ . '/config/pdks_faz8b_cavus_b.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/pdks_faz8j.php';
require_once __DIR__ . '/config/xlsx_export.php';
require_once __DIR__ . '/config/puantaj_cizelgesi.php';

$auth_user = require_login();
require_pdks_rapor();
if (isset($_GET['xlsx'])) { require_perm('reports.export'); }

$pdo = db();
pdks_gunluk_sayfa_kapisi($pdo);

// v618: ay varsayılan (ayın tamamı) + isteğe bağlı gün aralığı (bas/bit) — TEK kural pdks_rapor_toplu_dokum_aralik()
$aralik = pdks_rapor_toplu_dokum_aralik($_GET);
$ay = $aralik['ay'];
$start = $aralik['bas'];
$end = $aralik['bit'];
$qBas = $aralik['tam_ay'] ? null : $start;   // ayın tamamıysa URL'ye gün yazılmaz
$qBit = $aralik['tam_ay'] ? null : $end;
$aralikQ = ['ay' => $ay, 'bas' => $qBas, 'bit' => $qBit];

$cavusId = filter_var(
    $_GET['cavus'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$cavusId = $cavusId === false ? null : (int)$cavusId;

$depo = function_exists('active_depot')
    ? (active_depot() ?? '')
    : '';

$cavuslar = $pdo->query(
    "SELECT id, code, name, is_active
       FROM foremen
      ORDER BY is_active DESC, name ASC"
)->fetchAll();

$faz8aHazir = pdks_gunluk_faz8a_sema_hazir($pdo);

// v669: Toplu İşlem penceresi (Günlük Puantaj ile AYNI partial + uçlar; yalnız yönetici, aktif depo, şema hazır). Gün varsayılanı = bugün,
// pencerede Tarih kutusundan geçmiş gün seçilebilir; çavuş pencerede seçilir. Yazma yolu pdks_faz8j_toplu_ekle() (ikinci yol YOK).
$bugunTr = date('Y-m-d');
$topluYetkili = function_exists('is_admin') && is_admin() && $depo !== ''
    && function_exists('pdks_faz8j_sema_hazir') && pdks_faz8j_sema_hazir($pdo) && function_exists('pdks_faz8j_gecmis_ekle');
$topluKartlar = $topluTipler = [];
if ($topluYetkili) {
    $topluTipler = pdks_gunluk_desteklenen_tip_listele($pdo);
    $ekleKartlar = pdks_faz8j_bos_kartlar($bugunTr, $pdo, null, $depo);
    if ($ekleKartlar) {
        $stTk = $pdo->prepare('SELECT id, card_no, worker_type_id FROM worker_cards WHERE id IN (' . implode(',', array_fill(0, count($ekleKartlar), '?')) . ') ORDER BY card_no');
        $stTk->execute(array_map('intval', array_column($ekleKartlar, 'id')));
        $topluKartlar = $stTk->fetchAll();
        $ekleTanim = array_column($ekleKartlar, null, 'id');
        foreach ($topluKartlar as &$tk) $tk += array_diff_key($ekleTanim[(int)$tk['id']] ?? [], ['id' => 1, 'card_no' => 1]);
        unset($tk);
    }
}
$topluAjaxKapi = $topluYetkili;
$topluAjaxSabit = ['foreman_id' => null, 'work_date' => $bugunTr, 'depo' => $depo];
if ($topluYetkili) require __DIR__ . '/_puantaj_toplu_ajax.php';   // yalnız yönetici; ajax POST'ları burada karşılanır

$finansalGosterilebilir =
    pdks_rapor_can('financial')
    && function_exists('pdks_hakedis_sema_hazir')
    && pdks_hakedis_sema_hazir($pdo);

$satirlar = $faz8aHazir
    ? pdks_rapor_cavus_toplu_dokum(
        $ay,
        $depo !== '' ? $depo : null,
        $cavusId,
        $finansalGosterilebilir,
        $pdo,
        $start,
        $end
    )
    : [];

$bKapanislar = ($finansalGosterilebilir && pdks_faz8b_cavus_ucret_b_sema_hazir($pdo))
    ? pdks_faz8b_cavus_ucret_b_kapanis_listesi($cavusId, $start, $end, 'valid', $pdo)
    : [];

$toplamIsci = 0;
$toplamTip = [];       // v299: tip kayıt defterinden — sutun anahtarı => toplam (kadin/erkek/rampaci/karisik)
foreach (pdks_gunluk_tip_sutunlari() as $tc) $toplamTip[$tc['sutun']] = 0;
$toplamFm = 0;   // v407: toplam fazla mesai saati
$toplamSvB = 0; $toplamSvK = 0;   // v512: toplam servis adedi (Büyük / Küçük)
$toplamCift = 0;   // çift yevmiyeli kişi sayısı (Toplam İşçi'nin İÇİNDE — ayrıca toplanmaz)
$toplamYarim = 0;  // v661: yarım gün kişi sayısı (Toplam İşçi'nin İÇİNDE — ayrıca toplanmaz); sütun HEP görünür

foreach ($satirlar as $r) {
    $toplamIsci += (int)$r['toplam_isci'];
    foreach ($toplamTip as $sk => $_) $toplamTip[$sk] += (int)($r[$sk] ?? 0);
    $toplamFm    += (int)($r['fm_saat'] ?? 0);
    $toplamSvB   += (int)($r['servis_buyuk'] ?? 0);
    $toplamSvK   += (int)($r['servis_kucuk'] ?? 0);
    $toplamCift  += (int)($r['cift'] ?? 0);
    $toplamYarim += (int)($r['yarim'] ?? 0);
}
$svGoster = ($toplamSvB + $toplamSvK) > 0;   // v512: ayda servis varsa Servis — Büyük / Küçük sütunları açılır
$ciftGoster = $toplamCift > 0;   // çift yevmiyeli kişi varsa "Çift Yevmiye" sütunu açılır (Toplam İşçi'ye katılmaz)

// Rampacı sütunu 0 olsa da görünür; Karışık yalnız atanmamış kayıt varsa.
$tipSut = array_values(array_filter(pdks_gunluk_tip_sutunlari(), static fn($c) => $c['sistem'] || (int)($toplamTip[$c['sutun']] ?? 0) > 0));

// v407 — renkli XLSX (yalnız XLSX kolu). Ekranla AYNI veri/yetki: Hakediş sütunları yalnız finansal yetkide.
// Gün bandı / gün başı çizgisi ekrandaki $gNo/$gYeni mantığıyla aynıdır. Kapı: reports.export.
if (isset($_GET['xlsx'])) {
    $tipRenk = [
        'kadin'   => ['ac' => 'FFFCE4EC', 'koyu' => 'FFF4B6C8'],
        'erkek'   => ['ac' => 'FFE3F0FD', 'koyu' => 'FFAFCDEE'],
        'rampaci' => ['ac' => 'FFFFEDD5', 'koyu' => 'FFF8C998'],
        'seritci' => ['ac' => 'FFCCFBF1', 'koyu' => 'FF8EDBC9'],
        'karisik' => ['ac' => 'FFEDE7F6', 'koyu' => 'FFCBBCE6'],
    ];
    $baslikKoyu = 'FF1F3A5F';
    $kol = function (string $baslik, string $tip = 'metin', bool $topla = false, ?string $dolgu = null, ?string $baslikDolgu = null) use ($baslikKoyu): array {
        $k = ['baslik' => $baslik, 'tip' => $tip, 'topla' => $topla,
              'baslik_dolgu' => $baslikDolgu ?? $baslikKoyu, 'baslik_yazi' => $baslikDolgu === null ? 'FFFFFFFF' : 'FF1F2937'];
        if ($dolgu !== null) $k['dolgu'] = $dolgu;
        return $k;
    };
    $sutunlar = [$kol('Tarih', 'tarih'), $kol('Çavuş')];   // v661: Çavuş Kodu sütunu kalktı
    foreach ($tipSut as $tc) {
        $rn = $tipRenk[$tc['sutun']] ?? ['ac' => 'FFF3F4F6', 'koyu' => 'FFD1D5DB'];
        $sutunlar[] = $kol((string)$tc['kisa'], 'tamsayi', true, $rn['ac'], $rn['koyu']);
    }
    $sutunlar[] = $kol('Toplam İşçi', 'tamsayi', true);
    $sutunlar[] = $kol('Yarım Gün (kişi)', 'tamsayi', true, 'FFEDE9FE', 'FFC4B5FD');   // v661: Toplam İşçi'nin kaçı yarım gün
    for ($fs = 1; $fs <= PDKS_FAZ8B_OZET_FM_SUTUN; $fs++) {   // v562: 1.–5+ Saat Toplam İşçi'nin hemen sağında
        $sutunlar[] = $kol($fs . ($fs === PDKS_FAZ8B_OZET_FM_SUTUN ? '+' : '.') . ' Saat', 'tamsayi', true, 'FFFFF8E1', 'FFFFE082');
    }
    if ($ciftGoster) {   // bilgi: Toplam İşçi'nin kaçı çift yevmiyeli
        $sutunlar[] = $kol('Çift Yevmiye (kişi)', 'tamsayi', true, 'FFFEF3C7', 'FFFCD34D');
    }
    $sutunlar[] = $kol('Toplam FM (saat)', 'tamsayi', true, 'FFE8F5E9', 'FFB7DFB9');
    if ($svGoster) {   // v512: servis adedi (+ finansal yetkide tutarı); Toplam İşçi'ye katılmaz
        $sutunlar[] = $kol('Servis — Büyük (adet)', 'tamsayi', true, 'FFE0F2FE', 'FFA5D4F0');
        $sutunlar[] = $kol('Servis — Küçük (adet)', 'tamsayi', true, 'FFE0F2FE', 'FFA5D4F0');
        if ($finansalGosterilebilir) {
            $sutunlar[] = $kol('Servis — Büyük Tutar', 'tutar', false, 'FFE0F2FE', 'FFA5D4F0');   // tutarlar TOPLANMAZ
            $sutunlar[] = $kol('Servis — Küçük Tutar', 'tutar', false, 'FFE0F2FE', 'FFA5D4F0');
        }
    }
    if ($finansalGosterilebilir) {
        $sutunlar[] = $kol('Hakediş', 'tutar');          // para birimleri/tutarlar ASLA toplanmaz
        $sutunlar[] = $kol('Para Birimi');
        $sutunlar[] = $kol('Durum');
    }
    // v661 (sahip kararı): İlk Giriş / Son Çıkış / Eksik Çıkış sütunları bu raporda YOK (kart dökümünde durur).

    $xs = []; $bant = []; $ust = [];
    $gSonX = null; $gNoX = 1;
    foreach ($satirlar as $i => $r) {
        $yeni = ($gSonX !== $r['tarih']);
        if ($yeni) { $gNoX = 1 - $gNoX; $gSonX = $r['tarih']; if ($i > 0) $ust[] = $i; }
        $bant[$i] = $gNoX;
        $h = $r['hakedis'] ?? null;
        $sat = [$r['tarih'], (string)$r['cavus_adi']];
        foreach ($tipSut as $tc) $sat[] = (int)($r[$tc['sutun']] ?? 0);
        $sat[] = (int)$r['toplam_isci'];
        $sat[] = (int)($r['yarim'] ?? 0);
        foreach (pdks_faz8b_fm_kovalari((array)($r['fm_dagilim'] ?? [])) as $kv) $sat[] = $kv;
        if ($ciftGoster) $sat[] = (int)($r['cift'] ?? 0);
        $sat[] = (int)($r['fm_saat'] ?? 0);
        if ($svGoster) {
            $sat[] = (int)($r['servis_buyuk'] ?? 0);
            $sat[] = (int)($r['servis_kucuk'] ?? 0);
            if ($finansalGosterilebilir) {
                $sat[] = ($r['servis_buyuk_tutar'] ?? null) === null ? null : (float)$r['servis_buyuk_tutar'];
                $sat[] = ($r['servis_kucuk_tutar'] ?? null) === null ? null : (float)$r['servis_kucuk_tutar'];
            }
        }
        if ($finansalGosterilebilir) {
            $sat[] = $h === null ? null : (float)$h['total_amount'];
            $sat[] = $h === null ? '' : (string)$h['currency'];
            $sat[] = $h === null ? 'Hesaplanmadı' : ($h['status'] === 'final' ? 'Kesin' : 'Taslak');
        }
        $xs[] = $sat;
    }
    $sayfa = [
        'ad' => 'Toplu Döküm', 'baslik' => 'Çavuş Toplu Döküm — ' . $aralik['etiket'],
        'aciklama' => ($depo !== '' ? $depo : 'Tüm depolar') . ' · ' . ($cavusId !== null
            ? (string)(current(array_filter($cavuslar, fn($c) => (int)$c['id'] === $cavusId))['name'] ?? 'Çavuş') : 'Tüm çavuşlar'),
        'bloklar' => [[
            'baslik' => null, 'sutunlar' => $sutunlar, 'satirlar' => $xs, 'toplam' => true,
            'satir_bant' => $bant, 'bant_dolgu' => 'FFE2ECFA', 'satir_ust_cizgi' => $ust, 'ust_cizgi_renk' => 'FF9DB4D3',
        ]],
    ];
    export_audit('pdks', 'cavus_toplu_dokum', 'xlsx', count($xs), ['ay' => $ay, 'bas' => $start, 'bit' => $end, 'cavus' => $cavusId, 'depo' => $depo]);
    xlsx_indir('cavus_toplu_dokum_' . ($aralik['tam_ay'] ? $ay : $start . '_' . $end) . '.xlsx', [$sayfa]);
}

render_header('Çavuş Toplu Döküm');
$base = base_url();
echo '<link rel="stylesheet" href="' . $base . 'assets/pdks.css?v='
    . @filemtime(__DIR__ . '/assets/pdks.css') . '">';
echo '<link rel="stylesheet" href="' . $base . 'assets/puantaj_cizelgesi.css?v='
    . @filemtime(__DIR__ . '/assets/puantaj_cizelgesi.css') . '">';
render_flash();
?>

<div class="page-head">
    <div>
        <h1>👷 Çavuş Toplu Döküm</h1>
        <p class="muted" style="margin:4px 0 0">
            Aylık (ya da seçilen gün aralığı) günlük işçi, yarım gün, fazla mesai ve hakediş özeti
        </p>
    </div>
    <div class="page-head-actions">
        <?php if ($topluYetkili): ?><button type="button" class="btn btn-primary" onclick="pdksPuantajDialogAc('toplu')">👥 Toplu İşlem</button><?php endif; ?>
        <a href="<?= h('cavus_toplu_dokum_yazdir.php?' . http_build_query(array_filter(['ay' => $ay, 'bas' => $qBas, 'bit' => $qBit, 'cavus' => $cavusId], fn($v) => $v !== null && $v !== ''))) ?>" class="btn" target="_blank" rel="noopener">🖨️ Yazdır</a>
        <?php if (can('reports.export')): ?><a href="<?= h('cavus_toplu_dokum.php?' . http_build_query(array_filter(['ay' => $ay, 'bas' => $qBas, 'bit' => $qBit, 'cavus' => $cavusId, 'xlsx' => '1'], fn($v) => $v !== null && $v !== ''))) ?>" class="btn">📊 XLSX İndir</a><?php endif; ?>
        <a href="personel_takip.php" class="btn btn-geri btn-geri-ptak">← Personel Takibi</a>
    </div>
</div>

<form method="get" class="pdks-filter-bar" data-oto-filtre>
    <label>
        <span class="form-label">Ay</span>
        <input type="month" name="ay" value="<?= h($ay) ?>" data-ctd-ay>
    </label>

    <label>
        <span class="form-label">Başlangıç</span>
        <input type="date" name="bas" value="<?= h($start) ?>" data-ctd-bas>
    </label>

    <label>
        <span class="form-label">Bitiş</span>
        <input type="date" name="bit" value="<?= h($end) ?>" data-ctd-bit>
    </label>

    <label>
        <span class="form-label">Çavuş</span>
        <select name="cavus">
            <option value="">Tüm çavuşlar</option>
            <?php foreach ($cavuslar as $c): ?>
            <option
                value="<?= (int)$c['id'] ?>"
                <?= $cavusId === (int)$c['id'] ? 'selected' : '' ?>
            >
                <?= h($c['name']) ?><?= $c['is_active'] ? '' : ' (pasif)' ?>
            </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>
        <span class="form-label">Depo</span>
        <select disabled>
            <option><?= h($depo !== '' ? $depo : 'Tüm depolar') ?></option>
        </select>
    </label>

    <?php if (!$aralik['tam_ay']): ?>
    <a class="btn btn-ghost ctd-tum-ay" href="<?= h('cavus_toplu_dokum.php?' . http_build_query(array_filter(['ay' => $ay, 'cavus' => $cavusId], fn($v) => $v !== null && $v !== ''))) ?>" title="Seçili ayın tamamına dön">↺ Tüm ay</a>
    <?php endif; ?>

    <?= pdks_oto_filtre_noscript('Göster') ?>
</form>
<script>
// v618: Ay değişince gün aralığı o ayın tamamına çekilir (sonra otomatik filtre gönderir).
(function () {
    var ay = document.querySelector('[data-ctd-ay]'),
        bas = document.querySelector('[data-ctd-bas]'),
        bit = document.querySelector('[data-ctd-bit]');
    if (!ay || !bas || !bit) return;
    ay.addEventListener('change', function () {
        var m = /^(\d{4})-(\d{2})$/.exec(ay.value);
        if (!m) return;
        var son = new Date(+m[1], +m[2], 0).getDate();
        bas.value = m[1] + '-' + m[2] + '-01';
        bit.value = m[1] + '-' + m[2] + '-' + (son < 10 ? '0' : '') + son;
    });
})();
</script>

<?php if (!$faz8aHazir): ?>
<div class="card" style="padding:18px;margin:16px 0">
    <strong>Çavuş Toplu Döküm henüz kullanılamıyor.</strong>
    <p class="muted" style="margin-bottom:0">
        Günlük işçi work-period şeması hazır değil.
    </p>
</div>
<?php else: ?>

<?php
// v663: Aylık Puantaj › Günlük İşçi çizelgesinin kopyası (çavuş × gün; salt okunur, aynı satırlardan türetilir) — özetin üstünde
$pcTablo = pc_tablo_gunluk_kur($ay, $satirlar);
if (!empty($pcTablo['satirlar'])): ?>
<div class="ctd-puantaj" style="margin-bottom:16px">
    <h3 style="margin:0 0 6px">📅 Günlük İşçi Çizelgesi — <?= h(pc_ay_basligi($ay)) ?></h3>
    <p class="muted" style="margin:0 0 8px;font-size:.85em">Satır = çavuş, hücre = o gün çavuşun mesaisinde giriş yapan kart sayısı. ! = çıkışı eksik kart var.</p>
    <?php pc_gunluk_blok_ciz($pcTablo, $ay); ?>
</div>
<?php endif; ?>

<div class="pdks-kiosk-counters rapor-genis" style="margin-bottom:16px">
    <h3><?= h($aralik['etiket']) ?> Özeti</h3>
    <div class="pdks-kiosk-counter-totals">
        <?php foreach ($tipSut as $tc): /* v299: Kadın + Erkek + Rampacı (+ atanmamış Karışık varsa) = Toplam */ ?>
        <div class="pdks-kiosk-counter-box">
            <div class="lbl"><?= h($tc['sayac']) ?></div>
            <div class="val"><?= (int)$toplamTip[$tc['sutun']] ?></div>
        </div>
        <?php endforeach; ?>
        <div class="pdks-kiosk-counter-box">
            <div class="lbl">Toplam İşçi</div>
            <div class="val"><?= $toplamIsci ?></div>
        </div>
        <div class="pdks-kiosk-counter-box">
            <div class="lbl">Yarım Gün</div>
            <div class="val"><?= $toplamYarim ?></div>
        </div>
        <?php if ($ciftGoster): ?>
        <div class="pdks-kiosk-counter-box">
            <div class="lbl">Çift Yevmiye</div>
            <div class="val"><?= $toplamCift ?></div>
        </div>
        <?php endif; ?>
        <?php if ($svGoster): ?>
        <div class="pdks-kiosk-counter-box">
            <div class="lbl">Servis — Büyük</div>
            <div class="val"><?= $toplamSvB ?></div>
        </div>
        <div class="pdks-kiosk-counter-box">
            <div class="lbl">Servis — Küçük</div>
            <div class="val"><?= $toplamSvK ?></div>
        </div>
        <?php endif; ?>
        <div class="pdks-kiosk-counter-box">
            <div class="lbl">Toplam FM (saat)</div>
            <div class="val"><?= $toplamFm ?></div>
        </div>
    </div>
</div>

<?php if (!$satirlar): ?>
<div class="pdks-empty">
    <span class="pdks-empty-icon">📭</span>
    <p>Seçilen <?= $aralik['tam_ay'] ? 'ay' : 'tarih aralığı' ?> için kayıt bulunamadı.</p>
</div>
<?php else: ?>

<div class="table-wrap">
<table class="data-table tablo-kart" id="ctdTable">
    <thead>
    <tr>
        <th>Tarih</th>
        <th>Çavuş</th>
        <?php foreach ($tipSut as $tc): ?><th><?= h($tc['kisa']) ?></th><?php endforeach; ?>
        <th>Toplam İşçi</th>
        <th class="num" title="Toplam İşçi'nin kaçı yarım gün (Yarım Mesai) çalıştı">Yarım Gün</th>
        <?php for ($fs = 1; $fs <= PDKS_FAZ8B_OZET_FM_SUTUN; $fs++): ?><th class="num ctd-fm-th"><?= $fs ?><?= $fs === PDKS_FAZ8B_OZET_FM_SUTUN ? '+' : '.' ?> Saat</th><?php endfor; ?>
        <?php if ($ciftGoster): ?><th class="num">Çift Yevmiye</th><?php endif; ?>
        <th class="num" title="Bu günün toplam fazla mesai saati (onaylı)">Toplam FM (saat)</th>
        <?php if ($svGoster): ?><th class="num">Servis — Büyük</th><th class="num">Servis — Küçük</th><?php endif; ?>
        <th>Hakediş</th>
    </tr>
    </thead>
    <tbody>
    <?php $gSon = null; $gNo = 1; /* v296-B: gün grubu — aynı tarih aynı ton, tarih değişince ton ve üst çizgi değişir */
    foreach ($satirlar as $r):
        $gYeni = ($gSon !== $r['tarih']);
        if ($gYeni) { $gNo = 1 - $gNo; $gSon = $r['tarih']; }
        $gSinif = 'ctd-g' . $gNo . ($gYeni ? ' ctd-gyeni' : '');
        $detayUrl = 'gunluk_isci_puantaj_detay.php?id=' . (int)$r['session_id'];   // v669: satır → Mesai Detayı

        $hakedis = $r['hakedis'];
    ?>
    <tr
        class="pdks-satir-link <?= $gSinif ?>"
        tabindex="0"
        data-href="<?= h($detayUrl) ?>"
        title="Mesai detayını aç"
    >
        <td><a href="<?= h($detayUrl) ?>" class="pdks-satir-ana"><strong><?= h(date('d.m.Y', strtotime($r['tarih']))) ?></strong></a></td>
        <td>
            <strong><?= h($r['cavus_adi']) ?></strong>
            <div class="muted" style="font-size:.78rem"><?= h($r['cavus_kodu']) ?></div>
        </td>
        <?php foreach ($tipSut as $tc): ?><td><?= (int)($r[$tc['sutun']] ?? 0) ?></td><?php endforeach; ?>
        <td><strong><?= (int)$r['toplam_isci'] ?></strong><?php if ((int)($r['karisik'] ?? 0) > 0): ?><div class="muted" style="font-size:.78rem"><?= (int)$r['karisik'] ?> Karışık</div><?php endif; ?></td>
        <?php $yarimN = (int)($r['yarim'] ?? 0); $yarimKir = pdks_rapor_cift_tip_metni((array)($r['yarim_tipler'] ?? [])); ?>
        <td class="num ctd-yarim"><?php if ($yarimN > 0): ?><strong><?= $yarimN ?></strong><?php if ($yarimKir !== ''): ?><div class="muted" style="font-size:.78rem"><?= h($yarimKir) ?></div><?php endif; ?><?php else: ?><span class="muted">0</span><?php endif; ?></td>
        <?php foreach (pdks_faz8b_fm_kovalari((array)($r['fm_dagilim'] ?? [])) as $kv): ?>
        <td class="num ctd-fm"><?= $kv > 0 ? '<strong>' . (int)$kv . '</strong>' : '<span class="muted">0</span>' ?></td>
        <?php endforeach; ?>
        <?php if ($ciftGoster): $ciftN = (int)($r['cift'] ?? 0); $ciftKir = pdks_rapor_cift_tip_metni((array)($r['cift_tipler'] ?? [])); ?>
        <td class="num ctd-cift"><?php if ($ciftN > 0): ?><strong><?= $ciftN ?></strong><?php if ($ciftKir !== ''): ?><div class="muted" style="font-size:.78rem"><?= h($ciftKir) ?></div><?php endif; ?><?php else: ?><span class="muted">0</span><?php endif; ?></td>
        <?php endif; ?>
        <?php $fmT = (int)($r['fm_saat'] ?? 0); ?>
        <td class="num ctd-fmtop"><?= $fmT > 0 ? '<strong>' . $fmT . '</strong>' : '<span class="muted">0</span>' ?></td>
        <?php if ($svGoster): foreach (['buyuk', 'kucuk'] as $svAn): $svAdet = (int)($r['servis_' . $svAn] ?? 0); $svTutar = $r['servis_' . $svAn . '_tutar'] ?? null; ?>
        <td class="num ctd-sv"><?php if ($svAdet > 0): ?><strong><?= $svAdet ?></strong><?php if ($finansalGosterilebilir && $svTutar !== null && $hakedis !== null): ?><div class="muted" style="font-size:.78rem"><?= h(pdks_rapor_para_formatla($svTutar)) ?> <?= h($hakedis['currency']) ?></div><?php endif; ?><?php else: ?><span class="muted">0</span><?php endif; ?></td>
        <?php endforeach; endif; ?>

        <td>
            <?php if (!$finansalGosterilebilir): ?>
                <span class="muted">—</span>
            <?php elseif ($hakedis === null): ?>
                <span class="muted">Hesaplanmadı</span>
            <?php else: ?>
                <strong>
                    <?= h(pdks_rapor_para_formatla($hakedis['total_amount'])) ?>
                    <?= h($hakedis['currency']) ?>
                </strong>
                <div class="muted" style="font-size:.78rem">
                    <?= $hakedis['status'] === 'final' ? 'Kesin' : 'Taslak' ?>
                </div>
            <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<p class="muted" style="font-size:.82rem">
    Satıra tıklayarak o çavuşun o günkü Mesai Detayı sayfasını açabilirsiniz.
</p>


<?php endif; ?>

<?php if ($bKapanislar): ?>
<h2 style="font-size:1.05rem;margin-top:24px">🧮 Çavuş Hakedişi (Yöntem B) — <?= h($aralik['etiket']) ?> Kapanışları</h2>
<p class="muted" style="font-size:.82rem">Kapanış ödeme tarihine göre bu <?= $aralik['tam_ay'] ? 'aya' : 'aralığa' ?> düşer; depo filtresi uygulanmaz (dönem birden çok gün/depoyu kapsar).</p>
<div class="table-wrap">
<table class="data-table tablo-kart">
<thead><tr><th>Kapanış Tarihi</th><th>Çavuş</th><th>Devreden</th><th>Dönem Kişi-Gün</th><th>Hakediş Adedi</th><th>Birim Ücret</th><th>Tutar</th><th>Yeni Devir</th></tr></thead>
<tbody>
<?php $bToplamlar = []; foreach ($bKapanislar as $k): $bToplamlar[$k['currency']] = ($bToplamlar[$k['currency']] ?? 0) + (float)$k['amount']; ?>
<tr>
    <td><?= h(date('d.m.Y', strtotime($k['closure_date']))) ?></td>
    <td><?= h($k['foreman_name']) ?></td>
    <td><?= (int)$k['carry_in'] ?></td>
    <td><?= (int)$k['period_person_days'] ?></td>
    <td><strong><?= (int)$k['earned_units'] ?></strong> <span class="muted" style="font-size:.78rem">(<?= (int)($k['unit_size'] ?? 25) ?> kişi-gün = 1)</span></td>
    <td><?= h(number_format((float)$k['unit_rate'], 2, ',', '.')) ?> <?= h($k['currency']) ?></td>
    <td><strong><?= h(number_format((float)$k['amount'], 2, ',', '.')) ?> <?= h($k['currency']) ?></strong></td>
    <td><?= (int)$k['carry_out'] ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<p style="font-weight:700">
<?php foreach ($bToplamlar as $cur => $tp): ?>
Toplam: <?= h(number_format($tp, 2, ',', '.')) ?> <?= h($cur) ?><br>
<?php endforeach; ?>
</p>
<?php endif; ?>

<?php endif; ?>

<?php if ($topluYetkili):
    // v669: Toplu İşlem penceresi (Günlük Puantaj'dakiyle aynı; çavuş pencerede seçilir)
    $topluWorkDate = $bugunTr; $topluCavuslar = $cavuslar; $topluSabitCavus = null;
    $topluUrlOnizle = 'cavus_toplu_dokum.php?ajax=toplu_onizle';
    $topluUrlEkle   = 'cavus_toplu_dokum.php?ajax=toplu_ekle';
    require __DIR__ . '/_puantaj_toplu.php'; ?>
<script>
function pdksPuantajDialogAc(id) {
    document.querySelectorAll('dialog[open]').forEach(function (d) { d.close(); });
    document.getElementById(id).showModal();
}
</script>
<?php endif; ?>
<?php pdks_liste_ui_js(); ?>
<?php render_footer(); ?>
