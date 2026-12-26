<?php
// =========================================================
// ihracat_maliyet_yazdir.php — İhracat ve Maliyet A4 yazdırma formu (Aşama 4 / A4.4, K8). YALNIZ GET.
//   ?ref=N           SEBO ihracat faturası (maliyet dökümü yok)
//   ?ref=N&maliyet=1 Fatura + maliyet dökümü (sunucu sebo_fatura_maliyet_can() denetler)
//   ?taslak=N        Taslak ("TASLAK" damgalı; &maliyet=1 ile maliyet dökümü)
// Kapı: ihracat_maliyet.php ile aynı (im_can + im_fatura_can / sfh_can). Yeni yetki anahtarı yok.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/ihracat_maliyet_core.php';
require_once __DIR__ . '/config/print_helpers.php';

$auth_user = require_login();
if (!im_can()) { forbidden(); }
header('Cache-Control: no-store');

$pdo = db();
$ref = isset($_GET['ref']) && is_string($_GET['ref']) && ctype_digit($_GET['ref']) ? (int)$_GET['ref'] : 0;
$taslakId = isset($_GET['taslak']) && is_string($_GET['taslak']) && ctype_digit($_GET['taslak']) ? (int)$_GET['taslak'] : 0;
$maliyetIstek = (string)($_GET['maliyet'] ?? '') === '1';

if ($ref <= 0 && $taslakId <= 0) {
    header('Location: ihracat_maliyet.php', true, 302);
    exit;
}

$gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$para = static fn(mixed $v): string => sebo_fatura_para($v);
$ondalik = static fn(mixed $v, int $hane = 4): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, $hane, ',', '.'), '0'), ',');
$kg = static fn(mixed $v): string => sebo_palet_kg($v);
$kartAd = static function (array $c, string $tur, mixed $refId): string {
    if ($refId === null || $refId === '' || (int)$refId <= 0) return '—';
    $k = $c[$tur][(string)(int)$refId] ?? null;
    return $k === null ? '#' . (int)$refId : ($k['ad'] !== '' ? (string)$k['ad'] : (string)$k['kod']);
};
$dovizFn = static fn(array $r): string => (string)($r['dov_kodu'] ?? '') !== '' ? (string)$r['dov_kodu'] : ((int)($r['dov_ref'] ?? 0) > 0 ? '#' . (int)$r['dov_ref'] : '');

$taslakMi = $taslakId > 0 && $ref <= 0;
$maliyetCan = false;
$maliyetGoster = false;
$baslikMetin = '';
$altBaslik = '';
$bilgiler = [];
$satirlar = [];
$partiler = [];
$cokluYukleme = false;
$toplamlar = [];
$miktarlar = [];
$maliyetGruplar = [];
$dv = '';
$faturaUrl = '';
$maliyetUrl = '';
$durumDamga = '';
$durumSinif = '';

if ($taslakMi) {
    if (!sfh_can() || !sebo_kopru_hazir($pdo) || !sebo_fatura_hazir($pdo) || !sfh_hazir($pdo)) { forbidden(); }
    $t = sfh_taslak_getir($pdo, $taslakId);
    if ($t === null) {
        http_response_code(404);
        echo '<!doctype html><meta charset="utf-8"><p>Taslak bulunamadı.</p>';
        exit;
    }
    $durumDamga = 'TASLAK';
    $durumSinif = 'im-pr-taslak';
    $maliyetCan = true;
    $maliyetGoster = $maliyetIstek;
    $b = $t['taslak'];
    $dv = $dovizFn($b);
    $oz = sfh_ozet($b, $t['satirlar'], $t['maliyet']);
    $kdvBilgi = im_taslak_kdv($pdo, $b);
    $tTop = im_taslak_toplam($b, $oz, $kdvBilgi['oran']);
    $dag = $maliyetGoster ? im_satir_dagilim($b, $t['satirlar'], $t['maliyet']) : [];
    $yuk = array_values(array_filter(array_column($t['yuklemeler'], 'yukleme_ref'), static fn(int $r): bool => $r > 0));
    $cokluYukleme = count($yuk) > 1;
    $ykEtiket = im_yukleme_etiketleri($pdo, $yuk);
    $kartSatir = [['cari_ref' => $b['cari_ref']]];
    foreach ($t['satirlar'] as $s) $kartSatir[] = ['stok_ref' => $s['stok_ref'], 'ambalaj_ref' => $s['ambalaj_ref']];
    if ($maliyetGoster) {
        foreach ($t['maliyet'] as $m) {
            $kartSatir[] = ['stok_ref' => $m['stok_ref'], 'urun_ref' => $m['urun_ref']]
                + ($m['grubu'] === 'B' ? ['ambalaj_ref' => $m['tanim_ref']] : [])
                + ($m['grubu'] === 'C' ? ['palet_ref' => $m['tanim_ref']] : []);
        }
    }
    $c = sebo_palet_kart_cozum($pdo, $kartSatir, [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['stok', 'urun_ref'], ['palet', 'palet_ref']]);
    $cariAd = $kartAd($c, 'cari', $b['cari_ref']);
    $baslikMetin = 'İhracat Faturası (Taslak #' . $taslakId . ')';
    $altBaslik = $cariAd;
    $bilgiler = [
        'Cari' => $cariAd,
        'Tarih' => $gun((string)$b['tarih']),
        'Döviz / Kur' => trim($dv . ($b['dov_kuru'] !== null && (float)$b['dov_kuru'] > 0 ? ' · ' . $ondalik($b['dov_kuru']) : '')),
        'Araç yüklemesi' => $yuk ? implode(' · ', array_map(static fn(int $r): string => $ykEtiket[$r] ?? ('#' . $r), $yuk)) : '—',
    ];
    if (($b['fatura_no'] ?? null) !== null && $b['fatura_no'] !== '') $bilgiler['Fatura No (Logo)'] = (string)(int)$b['fatura_no'];
    if ((string)($b['gcb_no'] ?? '') !== '') $bilgiler['GÇB No'] = (string)$b['gcb_no'];
    if ((string)($b['takip_no'] ?? '') !== '') $bilgiler['Takip No'] = (string)$b['takip_no'];
    if ((string)($b['gonderici'] ?? '') !== '') $bilgiler['Gönderici'] = (string)$b['gonderici'];
    if (($b['avans'] ?? null) !== null && $b['avans'] !== '') $bilgiler['Avans'] = $para($b['avans']);
    if ((string)($b['teslim_kodu'] ?? '') !== '') $bilgiler['Teslim kodu'] = (string)$b['teslim_kodu'];
    if ((string)($b['teslim_yeri'] ?? '') !== '') $bilgiler['Teslim yeri'] = (string)$b['teslim_yeri'];
    if ((string)($b['cikis_yeri'] ?? '') !== '') $bilgiler['Çıkış yeri'] = (string)$b['cikis_yeri'];
    if ((int)($b['gonderim_sekli'] ?? 0) > 0) $bilgiler['Gönderim şekli'] = im_gonderim_metin($b['gonderim_sekli']);
    if (($yer = im_cari_sehir_ulke($pdo, $b['cari_ref'])) !== '') $bilgiler['Şehir / Ülke'] = $yer;
    if ((string)$b['aciklama'] !== '') $bilgiler['Açıklama'] = (string)$b['aciklama'];
    foreach ($t['satirlar'] as $s) {
        $d = $dag[(int)$s['id']] ?? null;
        $satirlar[] = [
            'no' => (string)(int)$s['satir_no'],
            'urun' => $kartAd($c, 'stok', $s['stok_ref']),
            'ambalaj' => $kartAd($c, 'ambalaj', $s['ambalaj_ref']),
            'palet' => $kg($s['palet']),
            'adet' => $kg($s['adet']),
            'brut' => $kg($s['darali']),
            'safi' => $kg($s['safi']),
            'fire' => $kg($s['fire']),
            'net' => $kg($s['net']),
            'fiyat' => $ondalik($s['fiyat']),
            'tutar' => $para($s['tutar']),
            'mal_fiyat' => $d === null ? '' : $ondalik($d['fiyat']),
            'satir_mal' => $d === null ? '' : $para($d['maliyet']),
        ];
    }
    $partiler = $yuk ? im_partiler_yuklemeler($pdo, $yuk) : [];
    $kzDurum = (string)($tTop['kz_durum'] ?? 'var');
    $kzMetin = $tTop['kz'] === null
        ? match ($kzDurum) { 'fiyat_yok' => 'fiyat yok', 'maliyet_yok' => 'maliyet yok', default => 'kur yok' }
        : $para($tTop['kz']);
    $toplamlar = [
        ['Tutar', $para($oz['tutar']) . ($dv !== '' ? ' ' . $dv : ''), false],
        ...((float)$tTop['masraf'] != 0.0 ? [['Masraf', $para($tTop['masraf']), false], ['Net tutar', $para($tTop['net_tutar']) . ($dv !== '' ? ' ' . $dv : ''), false]] : []),
        ['KDV %' . sebo_fatura_oran($kdvBilgi['oran']), $tTop['kdv_tl'] === null ? '—' : $para($tTop['kdv_tl']), false],
        ['Tutar (TL)', $tTop['tl_tutar'] === null ? 'kur yok' : $para($tTop['tl_tutar']), true],
    ];
    if ($maliyetGoster) {
        $toplamlar[] = ['Maliyet (TL)', $para($oz['maliyet']), false];
        $toplamlar[] = ['K/Z (TL)', $kzMetin, true];
    }
    $miktarlar = [
        ['Palet', $kg($b['palet'])],
        ['Kasa adedi', $kg($b['adet'])],
        ['Net KG', $kg($oz['safi'])],
        ['Fire', $kg($b['fire'])],
        ['Fatura KG', $kg($oz['net'])],
    ];
    if ($maliyetGoster) {
        $ortakAd = [];
        foreach (sfh_ortak_tanimlar($pdo) as $o) $ortakAd[(int)$o['sebo_ref']] = (string)$o['adi'];
        $gruplu = [];
        foreach ($t['maliyet'] as $m) $gruplu[$m['grubu']][] = $m;
        foreach (SFH_GRUPLAR as $gKod => $gAd) {
            $liste = $gruplu[$gKod] ?? [];
            if (!$liste) continue;
            $sat = [];
            foreach ($liste as $m) {
                $kalem = $gKod === 'D' && $m['ortak_ref'] !== null
                    ? ($ortakAd[(int)$m['ortak_ref']] ?? ('ortak #' . (int)$m['ortak_ref'])) . ' (' . $kartAd($c, 'stok', $m['stok_ref']) . ')'
                    : $kartAd($c, 'stok', $m['stok_ref']);
                $fiyatYok = (string)$m['fiyat_kaynak'] === 'yok';   // girilmemiş fiyat 0 gibi basılmaz
                $sat[] = [
                    'kalem' => $kalem,
                    'urun' => (int)($m['urun_ref'] ?? 0) > 0 ? $kartAd($c, 'stok', $m['urun_ref']) : 'Tüm ürünler',
                    'miktar' => $ondalik($m['miktar']),
                    'fiyat' => $fiyatYok ? '—' : $ondalik($m['fiyat']),
                    'tutar' => $fiyatYok ? '—' : $para($m['tutar']),
                ];
            }
            $maliyetGruplar[] = ['kod' => $gKod, 'ad' => $gAd, 'toplam' => $para($oz['grup'][$gKod] ?? 0), 'satirlar' => $sat];
        }
    }
    $faturaUrl = 'ihracat_maliyet_yazdir.php?taslak=' . $taslakId;
    $maliyetUrl = 'ihracat_maliyet_yazdir.php?taslak=' . $taslakId . '&maliyet=1';
} else {
    if (!im_fatura_can() || !sebo_kopru_hazir($pdo) || !sebo_fatura_hazir($pdo)) { forbidden(); }
    $y = sebo_fatura_detay($pdo, $ref);
    if ($y === null) {
        http_response_code(404);
        echo '<!doctype html><meta charset="utf-8"><p>Fatura bulunamadı.</p>';
        exit;
    }
    $maliyetCan = sebo_fatura_maliyet_can();
    // Sunucu yetki denetimi: maliyet yetkisi yoksa ?maliyet=1 elle yazılsa bile maliyet dökümü çıkarılmaz.
    $maliyetGoster = $maliyetIstek && $maliyetCan;
    $b = $y['baslik'];
    if ((int)($b['iptal'] ?? 0) === 1) {
        $durumDamga = 'İPTAL';
        $durumSinif = 'im-pr-iptal';
    } elseif ((int)($b['silindi'] ?? 0) === 1) {
        $durumDamga = 'SİLİNDİ';
        $durumSinif = 'im-pr-silindi';
    }
    $dv = $dovizFn($b);
    $mal = $maliyetGoster ? $y['maliyet'] : [];
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar'], $mal), sebo_fatura_kart_alanlari());
    $yuk = im_fatura_yuklemeleri($pdo, $ref);
    $ykEtiket = im_yukleme_etiketleri($pdo, $yuk);
    $cariAd = $kartAd($c, 'cari', $b['cari_ref']);
    $belgeNo = (string)($b['belge_no'] ?? '');
    $faturaNo = (int)($b['fatura_no'] ?? 0) > 0 ? (string)(int)$b['fatura_no'] : '—';
    $baslikMetin = 'İhracat Faturası · Belge No ' . ($belgeNo !== '' ? $belgeNo : '#' . $ref);
    $altBaslik = $cariAd;
    $bilgiler = [
        'Cari' => $cariAd,
        'Tarih' => $gun($b['tarih']),
        'Belge No' => $belgeNo !== '' ? $belgeNo : '—',
        'Fatura No (Logo)' => $faturaNo,
        'Döviz / Kur' => trim($dv . ($b['dov_kuru'] !== null && (float)$b['dov_kuru'] > 0 ? ' · ' . $ondalik($b['dov_kuru']) : '')),
        'Araç yüklemesi' => $yuk ? implode(' · ', array_map(static fn(int $r): string => $ykEtiket[$r] ?? ('#' . $r), $yuk)) : '—',
        'Şehir / Ülke' => im_cari_sehir_ulke($pdo, $b['cari_ref']) ?: '—',
        'Gönderici' => (string)$b['gonderici'] !== '' ? (string)$b['gonderici'] : '—',
        'Çıkış / Teslim' => trim((string)$b['cikis_yeri'] . ' → ' . (string)$b['teslim_yeri'], ' →') ?: '—',
        'Teslim kodu' => (string)$b['teslim_kodu'] !== '' ? (string)$b['teslim_kodu'] : '—',
        'GÇB / Takip No' => trim((string)$b['gcb_no'] . ' · ' . (string)$b['takip_no'], ' ·') ?: '—',
        'Açıklama' => (string)$b['aciklama'] !== '' ? (string)$b['aciklama'] : '—',
    ];
    $malToplamSatir = array_sum(array_map(static fn(array $m): float => (float)($m['tutar'] ?? 0), $mal));
    $satirMalYok = $maliyetGoster && (!$mal || (im_maliyet_yok($b) && $malToplamSatir == 0.0));
    $dag = ($maliyetGoster && !$satirMalYok) ? im_satir_dagilim($b, $y['satirlar'], $mal) : [];
    foreach ($y['satirlar'] as $r) {
        $d = $dag[im_satir_anahtar($r)] ?? null;
        $satirlar[] = [
            'no' => (string)($r['satir_no'] ?? ''),
            'urun' => $kartAd($c, 'stok', $r['stok_ref']),
            'ambalaj' => $kartAd($c, 'ambalaj', $r['ambalaj_ref']),
            'palet' => $kg($r['palet']),
            'adet' => $kg($r['adet']),
            'brut' => $kg($r['darali']),
            'safi' => $kg($r['safi']),
            'fire' => $kg($r['fire']),
            'net' => $kg($r['net']),
            'fiyat' => $ondalik($r['fiyat']),
            'tutar' => $para($r['tutar']),
            'mal_fiyat' => $satirMalYok ? '—' : ($d === null ? '' : $ondalik($d['fiyat'])),
            'satir_mal' => $satirMalYok ? 'maliyet yok' : ($d === null ? '' : $para($d['maliyet'])),
        ];
    }
    $partiler = $yuk ? im_partiler_yuklemeler($pdo, $yuk) : [];
    $cokluYukleme = count($yuk) > 1;
    $kurYok = sebo_fatura_kur_yok($b);
    $toplamlar = [
        ['Tutar', $para($b['tutar']) . ($dv !== '' ? ' ' . $dv : ''), false],
        ...((float)($b['masraf_tutar'] ?? 0) != 0.0 ? [['Masraf', $para($b['masraf_tutar']), false], ['Net tutar', $para($b['net_tutar']) . ($dv !== '' ? ' ' . $dv : ''), false]] : []),
        ['KDV %' . sebo_fatura_oran($b['kdv_orani']), $para($b['kdv_tutari']), false],
        ['Tutar (TL)', $kurYok ? 'kur yok' : $para(sebo_fatura_tl_tutar($b)), true],
    ];
    if ($maliyetGoster) {
        $kzVal = im_kz($b);
        $kzDur = im_kz_durum($b);
        $toplamlar[] = ['Maliyet (TL)', im_maliyet_yok($b) ? 'maliyet yok' : $para($b['maliyet_tutar']), false];
        $toplamlar[] = ['K/Z (TL)', $kzVal === null ? ($kzDur === 'maliyet_yok' ? 'maliyet yok' : 'kur yok') : $para($kzVal), true];
    }
    $miktarlar = [
        ['Palet', $kg($b['palet'])],
        ['Kasa adedi', $kg($b['adet'])],
        ['Brüt KG', $kg($b['darali'])],
        ['Dara KG', $kg($b['dara'])],
        ['Net KG', $kg($b['safi'])],
        ['Fire', $kg($b['fire'])],
        ['Fatura KG', $kg($b['net'])],
    ];
    if ($maliyetGoster) {
        foreach (sebo_fatura_maliyet_gruplari($mal) as $gKod => $g) {
            $sat = [];
            foreach ($g['satirlar'] as $m) {
                $sat[] = [
                    'kalem' => $kartAd($c, 'stok', $m['stok_ref']),
                    'urun' => (int)($m['urun_ref'] ?? 0) > 0 ? $kartAd($c, 'stok', $m['urun_ref']) : 'Tüm ürünler',
                    'miktar' => $ondalik($m['miktar']),
                    'fiyat' => $ondalik($m['fiyat']),
                    'tutar' => $para($m['tutar']),
                ];
            }
            $maliyetGruplar[] = ['kod' => $gKod, 'ad' => $g['ad'], 'toplam' => $para($g['tutar']), 'satirlar' => $sat];
        }
    }
    $faturaUrl = 'ihracat_maliyet_yazdir.php?ref=' . $ref;
    $maliyetUrl = 'ihracat_maliyet_yazdir.php?ref=' . $ref . '&maliyet=1';
}

$cp = $partiler ? sebo_palet_kart_cozum($pdo, $partiler, [['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref']]) : [];
$orientation = $maliyetGoster ? 'landscape' : 'portrait';
render_print_page_start($baslikMetin, 'ihracat', $maliyetGoster ? 'detail' : 'summary', $orientation);
?>
<style>
.im-pr-wrap { max-width: 1020px; margin: 0 auto; padding: 14px 18px 28px; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: #111827; font-size: 12px; line-height: 1.4; }
.im-pr-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 10px 14px; margin-bottom: 14px; background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 8px; }
.im-pr-bar-btn { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.im-pr-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; color: #111827; font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; }
.im-pr-btn.aktif { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
.im-pr-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding-bottom: 10px; border-bottom: 2px solid #111827; margin-bottom: 12px; }
.im-pr-head h1 { margin: 0; font-size: 18px; }
.im-pr-head p { margin: 3px 0 0; color: #4b5563; font-size: 12px; }
.im-pr-taslak, .im-pr-iptal, .im-pr-silindi { display: inline-block; padding: 3px 10px; border: 2px solid #b45309; color: #b45309; font-weight: 800; font-size: 13px; letter-spacing: .08em; border-radius: 4px; flex: none; }
.im-pr-iptal { border-color: #b91c1c; color: #b91c1c; background: #fef2f2; }
.im-pr-silindi { border-color: #991b1b; color: #991b1b; background: #f3f4f6; }
.im-pr-bilgi { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px 14px; margin: 0 0 14px; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; }
.im-pr-bilgi div { display: flex; flex-direction: column; gap: 1px; min-width: 0; }
.im-pr-bilgi dt { font-size: 10px; text-transform: uppercase; letter-spacing: .04em; color: #6b7280; }
.im-pr-bilgi dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.im-pr-sec { margin: 0 0 14px; break-inside: avoid; }
.im-pr-sec h2 { margin: 0 0 6px; font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: #1f2937; border-bottom: 1px solid #d1d5db; padding-bottom: 3px; }
.im-pr-tbl { width: 100%; border-collapse: collapse; font-size: 11px; }
.im-pr-tbl th, .im-pr-tbl td { border: 1px solid #d1d5db; padding: 4px 6px; text-align: left; }
.im-pr-tbl th { background: #f3f4f6; font-weight: 700; }
.im-pr-tbl th.sayi, .im-pr-tbl td.sayi { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.im-pr-ozet-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin: 0 0 14px; break-inside: avoid; }
.im-pr-dl { margin: 0; border: 1px solid #d1d5db; border-radius: 6px; padding: 8px 10px; }
.im-pr-dl > div { display: flex; justify-content: space-between; gap: 8px; padding: 3px 0; border-bottom: 1px solid #e5e7eb; }
.im-pr-dl > div:last-child { border-bottom: 0; }
.im-pr-dl dt { color: #4b5563; }
.im-pr-dl dd { margin: 0; font-variant-numeric: tabular-nums; font-weight: 600; }
.im-pr-dl .im-pr-vurgu dt, .im-pr-dl .im-pr-vurgu dd { color: #111827; font-weight: 800; }
.im-pr-grup { margin: 0 0 10px; break-inside: avoid; }
.im-pr-grup h3 { margin: 0 0 4px; font-size: 12px; display: flex; justify-content: space-between; }
@media print {
  .no-print { display: none !important; }
  .im-pr-wrap { max-width: none; padding: 0; }
}
</style>
<div class="im-pr-wrap">
  <div class="im-pr-bar no-print">
    <div class="im-pr-bar-btn">
      <a class="im-pr-btn<?= !$maliyetGoster ? ' aktif' : '' ?>" href="<?= h($faturaUrl) ?>">Fatura</a>
      <?php if ($maliyetCan): ?>
      <a class="im-pr-btn<?= $maliyetGoster ? ' aktif' : '' ?>" href="<?= h($maliyetUrl) ?>">Fatura + maliyet dökümü</a>
      <?php endif; ?>
    </div>
    <div class="im-pr-bar-btn">
      <button type="button" class="im-pr-btn aktif" onclick="window.print()">Yazdır</button>
      <button type="button" class="im-pr-btn" onclick="window.close()">Kapat</button>
    </div>
  </div>

  <header class="im-pr-head">
    <div>
      <h1><?= h($baslikMetin) ?></h1>
      <p><?= h($altBaslik) ?> · Yazdırma tarihi: <?= h(date('d.m.Y H:i')) ?></p>
    </div>
    <?php if ($durumDamga !== ''): ?>
    <span class="<?= h($durumSinif) ?>"><?= h($durumDamga) ?></span>
    <?php endif; ?>
  </header>

  <dl class="im-pr-bilgi">
    <?php foreach ($bilgiler as $et => $val): ?>
    <div><dt><?= h($et) ?></dt><dd><?= h($val) ?></dd></div>
    <?php endforeach; ?>
  </dl>

  <section class="im-pr-sec">
    <h2>Satırlar (<?= count($satirlar) ?>)</h2>
    <table class="im-pr-tbl">
      <thead><tr>
        <th class="sayi">#</th><th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th>
        <th class="sayi">Brüt KG</th><th class="sayi">Net KG</th><th class="sayi">Fire</th><th class="sayi">Fatura KG</th>
        <th class="sayi">Fiyat (<?= h($dv) ?>)</th><th class="sayi">Tutar</th>
        <?php if ($maliyetGoster): ?>
        <th class="sayi">Maliyet fiyatı (TL)</th><th class="sayi">Satır maliyeti</th>
        <?php endif; ?>
      </tr></thead>
      <tbody>
        <?php foreach ($satirlar as $s): ?>
        <tr>
          <td class="sayi"><?= h($s['no']) ?></td><td><?= h($s['urun']) ?></td><td><?= h($s['ambalaj']) ?></td>
          <td class="sayi"><?= h($s['palet']) ?></td><td class="sayi"><?= h($s['adet']) ?></td>
          <td class="sayi"><?= h($s['brut']) ?></td><td class="sayi"><?= h($s['safi']) ?></td>
          <td class="sayi"><?= h($s['fire']) ?></td><td class="sayi"><b><?= h($s['net']) ?></b></td>
          <td class="sayi"><?= h($s['fiyat']) ?></td><td class="sayi"><?= h($s['tutar']) ?></td>
          <?php if ($maliyetGoster): ?>
          <td class="sayi"><?= h($s['mal_fiyat']) ?></td><td class="sayi"><?= h($s['satir_mal']) ?></td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <?php if ($partiler): ?>
  <section class="im-pr-sec">
    <h2>Partiler</h2>
    <table class="im-pr-tbl">
      <thead><tr>
        <?php if ($cokluYukleme): ?><th>Yükleme</th><?php endif; ?>
        <th>Parti</th><th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Brüt KG</th><th class="sayi">Net KG</th>
      </tr></thead>
      <tbody>
        <?php foreach ($partiler as $p): ?>
        <tr>
          <?php if ($cokluYukleme): ?><td><?= h($p['yukleme_belge_no'] !== '' ? $p['yukleme_belge_no'] : '#' . $p['yukleme_ref']) ?></td><?php endif; ?>
          <td><?= h($p['parti'] !== '' ? $p['parti'] : '—') ?></td>
          <td><?= h($kartAd($cp, 'stok', $p['stok_ref'])) ?></td>
          <td><?= h($kartAd($cp, 'ambalaj', $p['ambalaj_ref'])) ?></td>
          <td class="sayi"><?= (int)$p['palet'] ?></td><td class="sayi"><?= h($kg($p['adet'])) ?></td>
          <td class="sayi"><?= h($kg($p['darali'])) ?></td><td class="sayi"><?= h($kg($p['safi'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <?php endif; ?>

  <div class="im-pr-ozet-grid">
    <section class="im-pr-sec">
      <h2>Toplamlar</h2>
      <dl class="im-pr-dl">
        <?php foreach ($toplamlar as [$et, $val, $vurgu]): ?>
        <div<?= $vurgu ? ' class="im-pr-vurgu"' : '' ?>><dt><?= h($et) ?></dt><dd><?= h($val) ?></dd></div>
        <?php endforeach; ?>
      </dl>
    </section>
    <section class="im-pr-sec">
      <h2>Miktar toplamları</h2>
      <dl class="im-pr-dl">
        <?php foreach ($miktarlar as [$et, $val]): ?>
        <div><dt><?= h($et) ?></dt><dd><?= h($val) ?></dd></div>
        <?php endforeach; ?>
      </dl>
    </section>
  </div>

  <?php if ($maliyetGoster): ?>
  <section class="im-pr-sec" id="im-pr-maliyet">
    <h2>Maliyet dökümü (TL)</h2>
    <?php if (!$maliyetGruplar): ?>
    <p>Bu belgede maliyet kalemi yok.</p>
    <?php else: foreach ($maliyetGruplar as $g): ?>
    <div class="im-pr-grup">
      <h3><span><?= h($g['kod'] . ' · ' . $g['ad']) ?></span><span><?= h($g['toplam']) ?> TL</span></h3>
      <table class="im-pr-tbl">
        <thead><tr><th>Kalem</th><th>Ürün</th><th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi">Tutar (TL)</th></tr></thead>
        <tbody>
          <?php foreach ($g['satirlar'] as $m): ?>
          <tr><td><?= h($m['kalem']) ?></td><td><?= h($m['urun']) ?></td><td class="sayi"><?= h($m['miktar']) ?></td><td class="sayi"><?= h($m['fiyat']) ?></td><td class="sayi"><?= h($m['tutar']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endforeach; endif; ?>
  </section>
  <?php endif; ?>
</div>
<?php render_print_page_end(); ?>
