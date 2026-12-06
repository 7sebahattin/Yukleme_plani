<?php
// =========================================================
// puantaj_cizelgesi_yazdir.php — Aylık Puantaj Çizelgesi (yazdırma, v552)
//
// puantaj_cizelgesi.php'nin SALT OKUNUR yatay A4 çıktısı. render_header ÇAĞIRMAZ
// (sidebar/bottomnav yok). AYNI kapılar: role_pdks_require_request() (rota kayıtlı) +
// monthly_timesheet + sekmenin kaynağı Gör. Veri config/puantaj_cizelgesi.php'den;
// ekranla aynı filtreler (sekme/ay/q/pasif). GET-only, CSRF/POST yok.
// v620: ?sekme=giris&gorunum=kisiler → Puantaj Girişi KİŞİLER listesi (ID · Ad · [kimlik] · Görev · [IBAN] · [Çavuş] · Durum · Gün kaydı);
// kapı pg_kisi_disa_can(); kimlik/IBAN sütunları yalnız kolon + kendi izinleriyle. Ekranla aynı süzgeç (q/durum/cavus).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/pdks.php';
require_once __DIR__ . '/config/pdks_gunluk.php';
require_once __DIR__ . '/config/pdks_hakedis.php';
require_once __DIR__ . '/config/pdks_cari.php';
require_once __DIR__ . '/config/pdks_rapor.php';
require_once __DIR__ . '/config/pdks_faz8b_cavus_b.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/print_helpers.php';
require_once __DIR__ . '/config/puantaj_cizelgesi.php';

$auth_user = require_login();
role_pdks_require_request();
if (function_exists('enforce_active_depot')) enforce_active_depot();

$pdo = db();
[$sekmeler, $girisHazir] = pc_sekmeler_hazir($pdo);
if (!$sekmeler) forbidden('Bu sayfaya erişim yetkiniz yok.');
$sekme = (string)pc_sekme_sec((string)($_GET['sekme'] ?? ''), $sekmeler);
$ay = pc_ay_dogrula((string)($_GET['ay'] ?? ''));
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$pasif = in_array($sekme, ['personel', 'giris'], true) && !empty($_GET['pasif']);
$depo = function_exists('active_depot') ? (active_depot() ?? '') : '';

// ── v620: Kişiler listesi yazdırma ──
if ($sekme === 'giris' && ($_GET['gorunum'] ?? '') === 'kisiler') {
    if (!pg_kisi_disa_can()) forbidden('Kişiler listesini yazdırma yetkiniz yok.');
    $kHata = null; $kisiler = [];
    $durum = in_array((string)($_GET['durum'] ?? ''), ['aktif', 'pasif'], true) ? (string)$_GET['durum'] : 'hepsi';
    $cavusVar = pg_hazir($pdo) && pg_cavus_kolon_var($pdo);
    $cavusF = $cavusVar ? pg_cavus_suz_dogrula($_GET['cavus'] ?? '') : '';
    if (!pg_hazir($pdo)) $kHata = 'Puantaj Girişi tabloları henüz kurulmamış.';
    else {
        try { $kisiler = pg_kisiler_filtrele(pg_kisiler_yonetim($pdo), $q, $durum, $cavusF); }
        catch (Throwable $e) { error_log('[puantaj_giris] kisiler yazdir: ' . $e->getMessage()); $kHata = 'Kişi listesi şu anda okunamadı.'; }
    }
    $sut = $kHata === null ? pg_kisi_sutunlar(pg_kimlik_kolon_var($pdo) && pg_kimlik_can(), pg_iban_kolon_var($pdo) && pg_iban_can(), $cavusVar) : [];
    $geriUrl = pc_url('puantaj_cizelgesi.php', ['sekme' => 'giris', 'gorunum' => 'kisiler', 'q' => $q, 'durum' => $durum === 'hepsi' ? '' : $durum, 'cavus' => $cavusF]);
    render_print_page_start('Puantaj Girişi — Kişiler', 'daily', 'detail', 'landscape', ['print_pdks.css', 'print_puantaj_cizelgesi.css']);
    ?>
<div class="print-sheet" style="max-width:none">
    <div class="pr-actions no-print">
        <button type="button" onclick="window.print()" class="pr-btn pr-btn-primary">🖨️ Yazdır</button>
        <a href="<?= h($geriUrl) ?>" class="pr-btn">← Kişilere Dön</a>
    </div>
    <?= render_print_header_html(
        'PUANTAJ GİRİŞİ — KİŞİLER',
        ($depo !== '' ? $depo : 'Tüm depolar') . ($q !== '' ? ' · Arama: ' . $q : '') . ($durum !== 'hepsi' ? ' · ' . ($durum === 'aktif' ? 'Aktif' : 'Pasif') : ''),
        'Yazdırma: ' . date('d.m.Y H:i')
    ) ?>
    <?php if ($kHata !== null): ?><p><?= h($kHata) ?></p>
    <?php elseif (!$kisiler): ?><p>Listede kişi yok.</p>
    <?php else: ?>
    <table class="pcy-kisi-tablo">
        <thead><tr><?php foreach ($sut as $c): ?><th class="pcy-k-<?= h($c['k']) ?>"><?= h($c['baslik']) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach (pg_kisi_disa_satirlar($kisiler, $sut) as $r): ?>
        <tr><?php foreach ($sut as $i => $c): ?><td class="pcy-k-<?= h($c['k']) ?>"><?= h((string)($r[$i] ?? '')) ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="<?= count($sut) ?>">Toplam <?= count($kisiler) ?> kişi</td></tr></tfoot>
    </table>
    <?php endif; ?>
</div>
<?php
    render_print_page_end();
    exit;
}

$tablo = $sekme === 'personel'
    ? pc_tablo_personel($pdo, $ay, $q, $pasif)
    : ($sekme === 'giris' ? pg_tablo($pdo, $ay, $q, $pasif, pg_cavus_suz_dogrula($_GET['cavus'] ?? '')) : pc_tablo_gunluk($pdo, $ay, $depo, $q));
$hata = $tablo['hata'] ?? null;
$tur = $sekme === 'gunluk' ? 'gunluk' : ($sekme === 'giris' ? 'giris' : 'personel');
$gunluk = $tur === 'gunluk';
$giris = $tur === 'giris';

$geriUrl = pc_url('puantaj_cizelgesi.php', ['sekme' => $sekme, 'ay' => $ay, 'q' => $q, 'pasif' => $pasif ? '1' : '']);
render_print_page_start('Aylık Puantaj Çizelgesi', 'daily', 'detail', 'landscape', ['print_pdks.css', 'print_puantaj_cizelgesi.css']);
?>
<div class="print-sheet" style="max-width:none">
    <div class="pr-actions no-print">
        <button type="button" onclick="window.print()" class="pr-btn pr-btn-primary">🖨️ Yazdır</button>
        <a href="<?= h($geriUrl) ?>" class="pr-btn">← Çizelgeye Dön</a>
    </div>

    <?= render_print_header_html(
        'AYLIK PUANTAJ ÇİZELGESİ — ' . ($gunluk ? 'GÜNLÜK İŞÇİ' : ($giris ? 'PUANTAJ GİRİŞİ' : 'PERSONEL')),
        pc_ay_basligi($ay) . ' · ' . ($depo !== '' ? $depo : 'Tüm depolar') . ($q !== '' ? ' · Arama: ' . $q : ''),
        'Yazdırma: ' . date('d.m.Y H:i')
    ) ?>

    <?php if ($hata !== null): ?>
    <p><?= h($hata) ?></p>
    <?php elseif (!$tablo['satirlar']): ?>
    <p>Seçilen ay için kayıt bulunamadı.</p>
    <?php else:
        $gunler = $tablo['gunler']; $genel = $tablo['genel']; ?>
    <p class="pcy-lejant"><?= h(pc_lejant_metni($tur, pi_hazir($pdo))) ?></p>
    <?php if ($gunluk): ?><p class="pcy-not">Günlük işçide kişi değil kart / çavuş bazında sayılır.</p><?php endif; ?>
    <table class="pcy-tablo">
        <thead>
        <tr>
            <th class="pcy-isim"><?= $gunluk ? 'Çavuş' : ($giris ? 'Kişi' : 'Personel') ?> (<?= count($tablo['satirlar']) ?>)</th>
            <?php foreach ($gunler as $g): ?><th class="<?= $g['hs'] ? 'pcy-hs' : '' ?>"><?= $g['n'] ?><span class="pcy-gk"><?= h($g['ad']) ?></span></th><?php endforeach; ?>
            <th class="pcy-oz">Gün</th>
            <?php if (!$giris): ?><th class="pcy-oz"><?= $gunluk ? 'İşçi-gün' : 'Saat' ?></th><th class="pcy-oz">Eksik</th><?php endif; ?>
            <?php if (!$gunluk): ?><th class="pcy-oz">İzin</th><th class="pcy-oz">Rapor</th><th class="pcy-oz pcy-dv">Devamsız</th><?php endif; ?>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($tablo['satirlar'] as $s): ?>
        <tr>
            <td class="pcy-isim"><?= h($s['ad']) ?><?= !empty($s['pasif']) ? ' (pasif)' : '' ?><?php if ($s['alt'] !== ''): ?><small><?= h($s['alt']) ?></small><?php endif; ?><?php if (!empty($s['cavus'])): ?><small>Çavuş: <?= h($s['cavus']) ?></small><?php endif; ?></td>
            <?php foreach ($gunler as $g): [$cls, $ic] = pc_hucre_goster($tur, $s['hucre'][$g['tarih']] ?? null); ?>
            <td class="<?= h(str_replace('pc-', 'pcy-', $cls)) ?><?= $g['hs'] ? ' pcy-hs' : '' ?>"><?= $ic ?></td>
            <?php endforeach; ?>
            <td class="pcy-oz"><?= $giris ? h(pg_gun_fmt($s['ozet']['gun'])) : (int)$s['ozet']['gun'] ?></td>
            <?php if (!$giris): ?>
            <td class="pcy-oz"><?= $gunluk ? (int)$s['ozet']['toplam'] : h(pc_sayi_fmt($s['ozet']['toplam'])) ?></td>
            <td class="pcy-oz<?= $s['ozet']['eksik'] >= 1 ? ' pcy-uyari' : '' ?>"><?= (int)$s['ozet']['eksik'] >= 1 ? '! ' . (int)$s['ozet']['eksik'] : '0' ?></td>
            <?php endif; ?>
            <?php if (!$gunluk): ?><td class="pcy-oz"><?= (int)$s['ozet']['izin'] ?></td><td class="pcy-oz"><?= (int)$s['ozet']['rapor'] ?></td><td class="pcy-oz"><?= (int)$s['ozet']['devamsiz'] ?></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
        <tr>
            <td class="pcy-isim"><?= $gunluk ? 'O gün toplam işçi' : 'O gün çalışan' ?></td>
            <?php foreach ($gunler as $g): $n = (int)($tablo['gun_say'][$g['tarih']] ?? 0); ?><td><?= $n > 0 ? $n : '·' ?></td><?php endforeach; ?>
            <td colspan="<?= $gunluk ? 3 : ($giris ? 4 : 6) ?>"></td>
        </tr>
        <tr>
            <td class="pcy-isim">GENEL TOPLAM (<?= (int)$genel['kisi'] ?>)</td>
            <td colspan="<?= count($gunler) ?>"></td>
            <td class="pcy-oz"><?= $giris ? h(pg_gun_fmt($genel['gun'])) : (int)$genel['gun'] ?></td>
            <?php if (!$giris): ?>
            <td class="pcy-oz"><?= $gunluk ? (int)$genel['toplam'] : h(pc_sayi_fmt($genel['toplam'])) ?></td>
            <td class="pcy-oz"><?= (int)$genel['eksik'] ?></td>
            <?php endif; ?>
            <?php if (!$gunluk): ?><td class="pcy-oz"><?= (int)$genel['izin'] ?></td><td class="pcy-oz"><?= (int)$genel['rapor'] ?></td><td class="pcy-oz"><?= (int)$genel['devamsiz'] ?></td><?php endif; ?>
        </tr>
        </tfoot>
    </table>
    <?php endif; ?>
</div>
<?php render_print_page_end(); ?>
