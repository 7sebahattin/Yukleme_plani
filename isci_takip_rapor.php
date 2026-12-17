<?php
// =========================================================
// isci_takip_rapor.php — İşçi Takip Raporları (6 Sekme)
//
// Sekmeler:
//   gunluk      — Günlük Döküm
//   haftalik    — Haftalık Özet
//   aylik       — Aylık Toplu Özet
//   odeme       — Ödeme Raporu
//   secili      — Seçili İşçi(ler) Dökümü (çoklu seçim + birleşik/bireysel)
//   eksik_ucret — Eksik Ücret Kontrolü
//
// Her sekme KPI kartları, Yazdır (isci_takip_yazdir.php?tip=rapor),
// CSV/XLSX dışa aktarım (reports.export + export_audit) ve alt toplamlı
// table.data-table.tablo-kart içerir.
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

$turler = [
    'gunluk'      => 'Günlük Döküm',
    'haftalik'    => 'Haftalık Özet',
    'aylik'       => 'Aylık Toplu Özet',
    'odeme'       => 'Ödeme Raporu',
    'secili'      => 'Seçili İşçi(ler) Dökümü',
    'eksik_ucret' => 'Eksik Ücret Kontrolü',
];
$tur = trim((string)($_GET['tur'] ?? 'gunluk'));
if (!isset($turler[$tur])) {
    $tur = 'gunluk';
}

$bugun = date('Y-m-d');
$bugunDt = new DateTimeImmutable($bugun);
$buAyBas = $bugunDt->format('Y-m-01');
$buAyBit = $bugunDt->format('Y-m-t');
$dow = (int)$bugunDt->format('N');
$buHaftaBas = $bugunDt->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
$buHaftaBit = $bugunDt->modify('+' . (7 - $dow) . ' days')->format('Y-m-d');
$gecenAyDt = $bugunDt->modify('first day of last month');
$gecenAyBas = $gecenAyDt->format('Y-m-01');
$gecenAyBit = $gecenAyDt->format('Y-m-t');
$buYilBas = $bugunDt->format('Y-01-01');
$buYilBit = $bugunDt->format('Y-12-31');

$tarihParam = trim((string)($_GET['tarih'] ?? ''));
$ayParam = trim((string)($_GET['ay'] ?? ''));
$basParam = trim((string)($_GET['baslangic'] ?? ''));
$bitParam = trim((string)($_GET['bitis'] ?? ''));

if ($tarihParam !== '' && it_tarih_gecerli($tarihParam) && $basParam === '' && $bitParam === '') {
    $bas = $tarihParam;
    $bit = $tarihParam;
} elseif ($ayParam !== '' && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ayParam) && $basParam === '' && $bitParam === '') {
    $bas = $ayParam . '-01';
    $bit = (new DateTimeImmutable($bas))->modify('last day of this month')->format('Y-m-d');
} else {
    $bas = it_tarih_gecerli($basParam) ? $basParam : $buAyBas;
    $bit = it_tarih_gecerli($bitParam) ? $bitParam : $buAyBit;
}
if ($bas > $bit) {
    [$bas, $bit] = [$bit, $bas];
}

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$pasif = !empty($_GET['pasif']);
$odemeTipleri = it_odeme_tipleri();
$odemeTipi = strtoupper(trim((string)($_GET['odeme_tipi'] ?? '')));
if ($odemeTipi !== '' && !isset($odemeTipleri[$odemeTipi])) {
    $odemeTipi = '';
}
$odemeDurum = trim((string)($_GET['durum'] ?? 'tumu'));
if (!in_array($odemeDurum, ['tumu', 'gecerli', 'iptal'], true)) {
    $odemeDurum = 'tumu';
}

$seciliIds = [];
$hamIsciIds = $_GET['isci_ids'] ?? ($_GET['isci_id'] ?? []);
if (!is_array($hamIsciIds)) {
    $hamIsciIds = [$hamIsciIds];
}
foreach ($hamIsciIds as $rawId) {
    $iid = (int)$rawId;
    if ($iid > 0) {
        $seciliIds[$iid] = $iid;
    }
}
$seciliIds = array_values($seciliIds);

$urlOlustur = static function (array $ek = [], string $dosya = 'isci_takip_rapor.php') use (
    $tur, $bas, $bit, $q, $pasif, $odemeTipi, $odemeDurum, $seciliIds, $tumYetki, $ownerUid
): string {
    $p = array_merge([
        'tur'        => $tur,
        'baslangic'  => $bas,
        'bitis'      => $bit,
        'q'          => $q !== '' ? $q : null,
        'pasif'      => $pasif ? '1' : null,
        'odeme_tipi' => $odemeTipi !== '' ? $odemeTipi : null,
        'durum'      => $odemeDurum !== 'tumu' ? $odemeDurum : null,
        'isci_ids'   => $seciliIds !== [] ? $seciliIds : null,
    ], $ek);
    if ($tumYetki && $ownerUid > 0 && !array_key_exists('cavus_uid', $p)) {
        $p['cavus_uid'] = (string)$ownerUid;
    }
    $p = array_filter($p, static fn($v): bool => $v !== null && $v !== '' && $v !== []);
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
    render_header('Raporlar · İşçi Takip');
    echo '<link rel="stylesheet" href="assets/isci_takip.css?v=' . (@filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1) . '">' . "\n";
    echo '<script defer src="assets/isci_takip.js?v=' . (@filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1) . '"></script>' . "\n";
    render_flash();
    echo '<div class="it-sayfa" id="itRaporKok" data-it-cavus-uid="' . $ownerUid . '">';
    isci_takip_ust_bar('rapor', 'Raporlar', $ownerBilgi, 'Günlük, haftalık, aylık mesai, ödeme ve işçi bazlı tüm raporlar');
    isci_takip_kurulum_uyari_ciz();
    echo '</div>';
    render_footer();
    exit;
}

// ── Rapor Verisini Hazırla ──
$aktifFiltre = $pasif ? 'tumu' : '1';
$genelFiltre = [
    'baslangic'  => $bas,
    'bitis'      => $bit,
    'q'          => $q,
    'aktif'      => $aktifFiltre,
    'odeme_tipi' => $odemeTipi,
    'durum'      => $odemeDurum,
];

$rapor = [];
$bireyselDokumler = [];
$tumIsciler = ($tur === 'secili')
    ? it_isci_listele($pdo, $ownerUid, ['aktif' => $aktifFiltre])
    : [];

if ($tur === 'gunluk') {
    if ($bas === $bit) {
        $rapor = it_rapor_verisi($pdo, $ownerUid, 'gunluk', [
            'tarih' => $bas,
            'q'     => $q,
            'aktif' => $aktifFiltre,
        ]);
    } else {
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, [
            'q'     => $q,
            'aktif' => $aktifFiltre,
        ]);
        $isciHarita = [];
        foreach ($hakedis['isciler'] as $w) {
            $isciHarita[(int)$w['isci_id']] = $w;
        }
        $kayitlar = [];
        if ($ownerUid > 0 && $isciHarita !== []) {
            $tumUcretler = it_ucret_listele($pdo, $ownerUid);
            $stM = $pdo->prepare(
                'SELECT * FROM it_mesailer WHERE owner_user_id = ? AND tarih >= ? AND tarih <= ? ORDER BY tarih DESC, isci_id ASC'
            );
            $stM->execute([$ownerUid, $bas, $bit]);
            foreach ($stM->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $iid = (int)$m['isci_id'];
                if (!isset($isciHarita[$iid])) {
                    continue;
                }
                $g = (string)$m['gun_tipi'];
                $f = (int)$m['fazla_saat'];
                if ($g === '' && $f <= 0) {
                    continue;
                }
                $t = substr((string)$m['tarih'], 0, 10);
                $wTipId = $isciHarita[$iid]['isci_tipi_id'] !== null ? (int)$isciHarita[$iid]['isci_tipi_id'] : null;
                $tutar = it_mesai_tutar($m, it_ucret_coz($tumUcretler, $iid, $t, $wTipId));
                $kayitlar[] = [
                    'isci_id'      => $iid,
                    'ad_soyad'     => (string)$isciHarita[$iid]['ad_soyad'],
                    'tc'           => (string)$isciHarita[$iid]['tc'],
                    'isci_tipi_id' => $wTipId,
                    'isci_tipi_ad' => (string)($isciHarita[$iid]['isci_tipi_ad'] ?? ''),
                    'tarih'        => $t,
                    'gun_tipi'     => $g,
                    'fazla_saat'   => $f,
                    'kod'          => it_mesai_kod_olustur($g, $f),
                    'gun_tutar'    => $tutar['gun_tutar'],
                    'fazla_tutar'  => $tutar['fazla_tutar'],
                    'toplam'       => $tutar['toplam'],
                    'ucret_eksik'  => $tutar['ucret_eksik'],
                    'notlar'       => (string)($m['notlar'] ?? ''),
                ];
            }
        }
        $rapor = [
            'tur'       => 'gunluk',
            'baslik'    => 'Günlük Rapor',
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $hakedis['isciler'],
            'kayitlar'  => $kayitlar,
            'ozet'      => $hakedis['toplamlar'],
        ];
    }
} elseif ($tur === 'aylik') {
    $ayAday = substr($bas, 0, 7);
    $tamAyMi = ($bas === $ayAday . '-01')
        && ($bit === (new DateTimeImmutable($bas))->modify('last day of this month')->format('Y-m-d'));
    if ($tamAyMi) {
        $rapor = it_rapor_verisi($pdo, $ownerUid, 'aylik', [
            'ay'    => $ayAday,
            'q'     => $q,
            'aktif' => $aktifFiltre,
        ]);
    } else {
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, [
            'q'     => $q,
            'aktif' => $aktifFiltre,
        ]);
        $rapor = [
            'tur'       => 'aylik',
            'baslik'    => 'Aylık Rapor',
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $hakedis['isciler'],
            'ozet'      => $hakedis['toplamlar'],
        ];
    }
} elseif ($tur === 'secili') {
    $rapor = it_rapor_verisi($pdo, $ownerUid, 'secili', $genelFiltre + ['isci_ids' => $seciliIds]);
    if ($seciliIds !== []) {
        $bireyselLimit = array_slice($seciliIds, 0, 20);
        foreach ($bireyselLimit as $sid) {
            $dok = it_cari_dokum($pdo, $ownerUid, $sid, $bas, $bit);
            if ($dok !== null) {
                $bireyselDokumler[] = $dok;
            }
        }
    }
} else {
    $rapor = it_rapor_verisi($pdo, $ownerUid, $tur, $genelFiltre);
}

$donemEtiket = fmt_date($bas) . ($bas !== $bit ? ' – ' . fmt_date($bit) : '');
$cavusAd = (string)($ownerBilgi['owner_ad'] ?? '');

// ── CSV / XLSX Dışa Aktarım ──
if ($csvIst || $xlsxIst) {
    $dosyaAdi = 'isci_takip_rapor_' . $tur . '_' . $bas . '_' . $bit;
    $aciklama = $turler[$tur] . ' · Dönem: ' . $donemEtiket
        . ($cavusAd !== '' ? ' · Çavuş: ' . $cavusAd : '')
        . ($q !== '' ? ' · Arama: ' . $q : '');

    $csvTemiz = static function (mixed $v): string {
        $s = (string)$v;
        if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) {
            return "'" . $s;
        }
        return $s;
    };
    $csvPara = static fn(float $v): string => number_format($v, 2, ',', '');

    $sayfalar = [];
    $csvBaslik = [];
    $csvSatirlar = [];
    $satirSay = 0;

    if ($tur === 'gunluk') {
        $kayitlar = (array)($rapor['kayitlar'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
        $satirSay = count($kayitlar);

        $gunTop = 0.0;
        $fazlaTop = 0.0;
        $genTop = 0.0;
        $xlsxSatir = [];
        $csvBaslik = ['Tarih', 'İşçi', 'İşçi Tipi', 'Mesai Kodu', 'Gün Tutarı (₺)', 'Fazla Mesai (₺)', 'Toplam (₺)', 'Ücret Durumu', 'Not'];
        foreach ($kayitlar as $k) {
            $gunTop = round($gunTop + (float)$k['gun_tutar'], 2);
            $fazlaTop = round($fazlaTop + (float)$k['fazla_tutar'], 2);
            $genTop = round($genTop + (float)$k['toplam'], 2);
            $dur = !empty($k['ucret_eksik']) ? 'Ücret Eksik' : 'Normal';
            $tipAdK = (string)($k['isci_tipi_ad'] ?? '');
            $xlsxSatir[] = [
                (string)$k['tarih'],
                (string)$k['ad_soyad'],
                $tipAdK,
                (string)$k['kod'],
                (float)$k['gun_tutar'],
                (float)$k['fazla_tutar'],
                (float)$k['toplam'],
                $dur,
                (string)$k['notlar'],
            ];
            $csvSatirlar[] = [
                fmt_date((string)$k['tarih']),
                $csvTemiz($k['ad_soyad']),
                $csvTemiz($tipAdK),
                $csvTemiz($k['kod']),
                $csvPara((float)$k['gun_tutar']),
                $csvPara((float)$k['fazla_tutar']),
                $csvPara((float)$k['toplam']),
                $dur,
                $csvTemiz($k['notlar']),
            ];
        }
        $csvSatirlar[] = ['TOPLAM', $satirSay . ' kayıt', '', '', $csvPara($gunTop), $csvPara($fazlaTop), $csvPara($genTop), '', ''];
        $sayfalar[] = [
            'ad'       => 'Günlük Döküm',
            'baslik'   => 'İşçi Takip — Günlük Döküm',
            'aciklama' => $aciklama,
            'bilgi'    => [
                ['Çavuş', $cavusAd, 'metin'],
                ['Dönem', $donemEtiket, 'metin'],
                ['Kayıt Sayısı', $satirSay, 'tamsayi'],
                ['Toplam Hakediş', $genTop, 'tutar'],
            ],
            'sutunlar' => [
                ['baslik' => 'Tarih', 'tip' => 'tarih'],
                ['baslik' => 'İşçi', 'tip' => 'metin'],
                ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
                ['baslik' => 'Mesai Kodu', 'tip' => 'metin'],
                ['baslik' => 'Gün Tutarı (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Fazla Mesai (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Toplam (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Ücret Durumu', 'tip' => 'metin'],
                ['baslik' => 'Not', 'tip' => 'metin'],
            ],
            'satirlar' => $xlsxSatir,
            'toplam'   => true,
        ];
    } elseif ($tur === 'haftalik') {
        $gunler = (array)($rapor['gunler'] ?? []);
        $isciler = (array)($rapor['satirlar'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
        $satirSay = count($gunler);
        $gunAdTr = [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'];

        $csvBaslik = ['Tarih', 'Gün', 'Çalışan', 'X (Tam)', 'Y (Yarım)', 'Ç (Çift)', 'F (sa)', 'Hakediş (₺)'];
        $xlsxGun = [];
        $topCal = 0; $topTam = 0; $topYarim = 0; $topCift = 0; $topF = 0; $topHak = 0.0;
        foreach ($gunler as $g) {
            $hg = (int)(new DateTimeImmutable((string)$g['tarih']))->format('N');
            $gAd = $gunAdTr[$hg] ?? '';
            $topCal += (int)$g['calisan_say'];
            $topTam += (int)$g['tam'];
            $topYarim += (int)$g['yarim'];
            $topCift += (int)$g['cift'];
            $topF += (int)$g['fazla_saat'];
            $topHak = round($topHak + (float)$g['toplam_hakedis'], 2);

            $xlsxGun[] = [
                (string)$g['tarih'],
                $gAd,
                (int)$g['calisan_say'],
                (int)$g['tam'],
                (int)$g['yarim'],
                (int)$g['cift'],
                (int)$g['fazla_saat'],
                (float)$g['toplam_hakedis'],
            ];
            $csvSatirlar[] = [
                fmt_date((string)$g['tarih']),
                $gAd,
                (int)$g['calisan_say'],
                (int)$g['tam'],
                (int)$g['yarim'],
                (int)$g['cift'],
                (int)$g['fazla_saat'],
                $csvPara((float)$g['toplam_hakedis']),
            ];
        }
        $csvSatirlar[] = ['TOPLAM', '', $topCal, $topTam, $topYarim, $topCift, $topF, $csvPara($topHak)];

        $xlsxIsci = [];
        foreach ($isciler as $w) {
            $xlsxIsci[] = [
                (string)$w['ad_soyad'],
                (string)($w['isci_tipi_ad'] ?? ''),
                (int)$w['tam'],
                (int)$w['yarim'],
                (int)$w['cift'],
                (int)$w['fazla_saat'],
                (float)$w['toplam_hakedis'],
                (float)$w['donem_odeme'],
                (float)$w['donem_net'],
                (float)$w['genel_kalan_alacak'],
            ];
        }

        $sayfalar = [
            [
                'ad'       => 'Günlük Dağılım',
                'baslik'   => 'İşçi Takip — Haftalık Özet (Gün Bazlı)',
                'aciklama' => $aciklama,
                'sutunlar' => [
                    ['baslik' => 'Tarih', 'tip' => 'tarih'],
                    ['baslik' => 'Gün', 'tip' => 'metin'],
                    ['baslik' => 'Çalışan', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'X (Tam)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Y (Yarım)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Ç (Çift)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'F (sa)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
                ],
                'satirlar' => $xlsxGun,
                'toplam'   => true,
            ],
            [
                'ad'       => 'İşçi Özeti',
                'baslik'   => 'Dönem İşçi Özeti',
                'aciklama' => $aciklama,
                'sutunlar' => [
                    ['baslik' => 'İşçi', 'tip' => 'metin'],
                    ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
                    ['baslik' => 'X', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Y', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Ç', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'F (sa)', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Dönem Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
                    ['baslik' => 'Dönem Ödeme (₺)', 'tip' => 'tutar', 'topla' => true],
                    ['baslik' => 'Dönem Net (₺)', 'tip' => 'tutar', 'topla' => true],
                    ['baslik' => 'Genel Kalan Alacak (₺)', 'tip' => 'tutar', 'topla' => true],
                ],
                'satirlar' => $xlsxIsci,
                'toplam'   => true,
            ],
        ];
    } elseif ($tur === 'aylik' || $tur === 'secili') {
        $isciler = (array)($rapor['satirlar'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
        $satirSay = count($isciler);
        $csvBaslik = ['İşçi', 'İşçi Tipi', 'Durum', 'X (Tam)', 'Y (Yarım)', 'Ç (Çift)', 'F (sa)', 'Gün Hakediş (₺)', 'Fazla Hakediş (₺)', 'Dönem Hakediş (₺)', 'Dönem Ödeme (₺)', 'Dönem Net (₺)', 'Genel Kalan Alacak (₺)'];
        $xlsxSatir = [];
        foreach ($isciler as $w) {
            $dur = ((int)$w['aktif'] === 1) ? 'Aktif' : 'Pasif';
            $tipAdW = (string)($w['isci_tipi_ad'] ?? '');
            $xlsxSatir[] = [
                (string)$w['ad_soyad'],
                $tipAdW,
                $dur,
                (int)$w['tam'],
                (int)$w['yarim'],
                (int)$w['cift'],
                (int)$w['fazla_saat'],
                (float)$w['gun_hakedis'],
                (float)$w['fazla_hakedis'],
                (float)$w['toplam_hakedis'],
                (float)$w['donem_odeme'],
                (float)$w['donem_net'],
                (float)$w['genel_kalan_alacak'],
            ];
            $csvSatirlar[] = [
                $csvTemiz($w['ad_soyad']),
                $csvTemiz($tipAdW),
                $dur,
                (int)$w['tam'],
                (int)$w['yarim'],
                (int)$w['cift'],
                (int)$w['fazla_saat'],
                $csvPara((float)$w['gun_hakedis']),
                $csvPara((float)$w['fazla_hakedis']),
                $csvPara((float)$w['toplam_hakedis']),
                $csvPara((float)$w['donem_odeme']),
                $csvPara((float)$w['donem_net']),
                $csvPara((float)$w['genel_kalan_alacak']),
            ];
        }
        $csvSatirlar[] = [
            'TOPLAM',
            '',
            $satirSay . ' işçi',
            (int)($oz['tam'] ?? 0),
            (int)($oz['yarim'] ?? 0),
            (int)($oz['cift'] ?? 0),
            (int)($oz['fazla_saat'] ?? 0),
            $csvPara((float)($oz['gun_hakedis'] ?? 0)),
            $csvPara((float)($oz['fazla_hakedis'] ?? 0)),
            $csvPara((float)($oz['toplam_hakedis'] ?? 0)),
            $csvPara((float)($oz['donem_odeme'] ?? 0)),
            $csvPara((float)($oz['donem_net'] ?? 0)),
            $csvPara((float)($oz['genel_kalan_alacak'] ?? 0)),
        ];
        $sayfalar[] = [
            'ad'       => $tur === 'aylik' ? 'Aylık Özet' : 'Seçili İşçiler',
            'baslik'   => 'İşçi Takip — ' . $turler[$tur],
            'aciklama' => $aciklama,
            'sutunlar' => [
                ['baslik' => 'İşçi', 'tip' => 'metin'],
                ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
                ['baslik' => 'Durum', 'tip' => 'metin'],
                ['baslik' => 'X (Tam)', 'tip' => 'tamsayi', 'topla' => true],
                ['baslik' => 'Y (Yarım)', 'tip' => 'tamsayi', 'topla' => true],
                ['baslik' => 'Ç (Çift)', 'tip' => 'tamsayi', 'topla' => true],
                ['baslik' => 'F (sa)', 'tip' => 'tamsayi', 'topla' => true],
                ['baslik' => 'Gün Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Fazla Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Dönem Hakediş (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Dönem Ödeme (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Dönem Net (₺)', 'tip' => 'tutar', 'topla' => true],
                ['baslik' => 'Genel Kalan Alacak (₺)', 'tip' => 'tutar', 'topla' => true],
            ],
            'satirlar' => $xlsxSatir,
            'toplam'   => true,
        ];
        if ($tur === 'secili' && $bireyselDokumler !== []) {
            $bireyselSatir = [];
            foreach ($bireyselDokumler as $dok) {
                $wIsim = (string)$dok['isci']['ad_soyad'];
                $wTipAd = (string)($dok['isci']['isci_tipi_ad'] ?? '');
                foreach ($dok['hareketler'] as $hr) {
                    $bireyselSatir[] = [
                        $wIsim,
                        $wTipAd,
                        (string)$hr['tarih'],
                        $hr['tip'] === 'mesai' ? 'Mesai' : 'Ödeme',
                        (string)$hr['kod'],
                        (string)$hr['aciklama'],
                        (float)$hr['hakedis'] > 0 ? (float)$hr['hakedis'] : null,
                        (float)$hr['odeme'] > 0 ? (float)$hr['odeme'] : null,
                        (float)$hr['bakiye'],
                    ];
                }
            }
            $sayfalar[] = [
                'ad'       => 'Bireysel Hareketler',
                'baslik'   => 'Seçili İşçiler — Bireysel Hareket Dökümü',
                'aciklama' => $aciklama,
                'sutunlar' => [
                    ['baslik' => 'İşçi', 'tip' => 'metin'],
                    ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
                    ['baslik' => 'Tarih', 'tip' => 'tarih'],
                    ['baslik' => 'Hareket', 'tip' => 'metin'],
                    ['baslik' => 'Kod', 'tip' => 'metin'],
                    ['baslik' => 'Açıklama', 'tip' => 'metin'],
                    ['baslik' => 'Hakediş (₺)', 'tip' => 'tutar'],
                    ['baslik' => 'Ödeme (₺)', 'tip' => 'tutar'],
                    ['baslik' => 'Yürüyen Bakiye (₺)', 'tip' => 'tutar'],
                ],
                'satirlar' => $bireyselSatir,
                'toplam'   => false,
            ];
        }
    } elseif ($tur === 'odeme') {
        $odemeler = (array)($rapor['odemeler'] ?? []);
        $tipOzeti = (array)($rapor['tip_ozeti'] ?? []);
        $oz = (array)($rapor['ozet'] ?? []);
        $satirSay = count($odemeler);
        $csvBaslik = ['Tarih', 'İşçi', 'İşçi Tipi', 'Ödeme Tipi', 'Tutar (₺)', 'Durum', 'Açıklama / İptal Nedeni'];
        $xlsxSatir = [];
        $iptalVar = false;
        foreach ($odemeler as $o) {
            $iptalMi = (string)$o['durum'] !== 'gecerli';
            if ($iptalMi) $iptalVar = true;
            $durMetin = $iptalMi ? 'İptal' : 'Geçerli';
            $acikMetin = (string)($o['aciklama'] ?? '');
            if ($iptalMi && !empty($o['iptal_nedeni'])) {
                $acikMetin = ($acikMetin !== '' ? $acikMetin . ' · ' : '') . 'İptal: ' . (string)$o['iptal_nedeni'];
            }
            $tipAdO = (string)($o['isci_tipi_ad'] ?? '');
            $xlsxSatir[] = [
                (string)$o['odeme_tarihi'],
                (string)($o['isci_ad_soyad'] ?? ('İŞÇİ #' . (int)$o['isci_id'])),
                $tipAdO,
                (string)$o['odeme_tipi_ad'],
                (float)$o['tutar'],
                $durMetin,
                $acikMetin,
            ];
            $csvSatirlar[] = [
                fmt_date((string)$o['odeme_tarihi']),
                $csvTemiz($o['isci_ad_soyad'] ?? ('İŞÇİ #' . (int)$o['isci_id'])),
                $csvTemiz($tipAdO),
                $csvTemiz($o['odeme_tipi_ad']),
                $csvPara((float)$o['tutar']),
                $durMetin,
                $csvTemiz($acikMetin),
            ];
        }
        $csvSatirlar[] = ['TOPLAM (Geçerli)', (int)($oz['gecerli_adet'] ?? 0) . ' ödeme', '', '', $csvPara((float)($oz['gecerli_toplam'] ?? 0)), '', ''];

        $tipSatir = [];
        foreach ($tipOzeti as $tp) {
            $tipSatir[] = [(string)$tp['ad'], (int)$tp['adet'], (float)$tp['toplam']];
        }
        $sayfalar = [
            [
                'ad'       => 'Ödeme Raporu',
                'baslik'   => 'İşçi Takip — Ödeme Raporu',
                'aciklama' => $aciklama . ($iptalVar ? ' · Not: İptal edilen kayıtlar geçerli toplama dahil değildir' : ''),
                'bilgi'    => [
                    ['Geçerli Ödeme Adedi', (int)($oz['gecerli_adet'] ?? 0), 'tamsayi'],
                    ['Geçerli Ödeme Toplamı', (float)($oz['gecerli_toplam'] ?? 0), 'tutar'],
                    ['İptal Adedi', (int)($oz['iptal_adet'] ?? 0), 'tamsayi'],
                    ['İptal Toplamı', (float)($oz['iptal_toplam'] ?? 0), 'tutar'],
                ],
                'sutunlar' => [
                    ['baslik' => 'Tarih', 'tip' => 'tarih'],
                    ['baslik' => 'İşçi', 'tip' => 'metin'],
                    ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
                    ['baslik' => 'Ödeme Tipi', 'tip' => 'metin'],
                    ['baslik' => 'Tutar (₺)', 'tip' => 'tutar', 'topla' => !$iptalVar],
                    ['baslik' => 'Durum', 'tip' => 'metin'],
                    ['baslik' => 'Açıklama', 'tip' => 'metin'],
                ],
                'satirlar' => $xlsxSatir,
                'toplam'   => !$iptalVar,
            ],
            [
                'ad'       => 'Tip Özeti',
                'baslik'   => 'Ödeme Tipine Göre Dağılım (Geçerli)',
                'aciklama' => $aciklama,
                'sutunlar' => [
                    ['baslik' => 'Ödeme Tipi', 'tip' => 'metin'],
                    ['baslik' => 'Adet', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'Toplam (₺)', 'tip' => 'tutar', 'topla' => true],
                ],
                'satirlar' => $tipSatir,
                'toplam'   => true,
            ],
        ];
    } else { // eksik_ucret
        $kayitlar = (array)($rapor['kayitlar'] ?? []);
        $isciOzet = (array)($rapor['isci_ozet'] ?? []);
        $satirSay = count($kayitlar);
        $csvBaslik = ['Tarih', 'İşçi', 'İşçi Tipi', 'Mesai Kodu'];
        $xlsxSatir = [];
        foreach ($kayitlar as $k) {
            $tipAdK = (string)($k['isci_tipi_ad'] ?? '');
            $xlsxSatir[] = [(string)$k['tarih'], (string)$k['ad_soyad'], $tipAdK, (string)$k['kod']];
            $csvSatirlar[] = [fmt_date((string)$k['tarih']), $csvTemiz($k['ad_soyad']), $csvTemiz($tipAdK), $csvTemiz($k['kod'])];
        }
        $csvSatirlar[] = ['TOPLAM', $satirSay . ' eksik kayıt', '', ''];
        $xlsxIsci = [];
        foreach ($isciOzet as $io) {
            $xlsxIsci[] = [(string)$io['ad_soyad'], (string)($io['isci_tipi_ad'] ?? ''), (int)$io['eksik_gun_say'], (string)$io['ilk_tarih'], (string)$io['son_tarih']];
        }
        $sayfalar = [
            [
                'ad'       => 'Eksik Ücret Kayıtları',
                'baslik'   => 'İşçi Takip — Eksik Ücret Kontrolü',
                'aciklama' => $aciklama,
                'sutunlar' => [
                    ['baslik' => 'Tarih', 'tip' => 'tarih'],
                    ['baslik' => 'İşçi', 'tip' => 'metin'],
                    ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
                    ['baslik' => 'Mesai Kodu', 'tip' => 'metin'],
                ],
                'satirlar' => $xlsxSatir,
                'toplam'   => false,
            ],
            [
                'ad'       => 'İşçi Özeti',
                'baslik'   => 'Eksik Ücret — İşçi Özeti',
                'aciklama' => $aciklama,
                'sutunlar' => [
                    ['baslik' => 'İşçi', 'tip' => 'metin'],
                    ['baslik' => 'İşçi Tipi', 'tip' => 'metin'],
                    ['baslik' => 'Eksik Gün', 'tip' => 'tamsayi', 'topla' => true],
                    ['baslik' => 'İlk Tarih', 'tip' => 'tarih'],
                    ['baslik' => 'Son Tarih', 'tip' => 'tarih'],
                ],
                'satirlar' => $xlsxIsci,
                'toplam'   => true,
            ],
        ];
    }

    export_audit('isci_takip', 'rapor_' . $tur, $xlsxIst ? 'xlsx' : 'csv', $satirSay, [
        'tur'       => $tur,
        'baslangic' => $bas,
        'bitis'     => $bit,
        'owner_uid' => $ownerUid,
    ]);

    if ($xlsxIst) {
        xlsx_indir($dosyaAdi . '.xlsx', $sayfalar, $urlOlustur(['csv' => '1']), [
            'baslik' => 'İşçi Takip — ' . $turler[$tur],
            'yazar'  => 'İşçi Takip',
        ]);
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $dosyaAdi . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, "\xEF\xBB\xBF");
    fputcsv($out, $csvBaslik, ';', '"', '\\');
    foreach ($csvSatirlar as $sat) {
        fputcsv($out, $sat, ';', '"', '\\');
    }
    fclose($out);
    exit;
}

$yazdirUrl = $urlOlustur(['tip' => 'rapor'], 'isci_takip_yazdir.php');
$csvUrl = $urlOlustur(['csv' => '1']);
$xlsxUrl = $urlOlustur(['xlsx' => '1']);
$cavusQueryEk = ($tumYetki && $ownerUid > 0) ? ('&cavus_uid=' . $ownerUid) : '';

$presetler = [
    ['etiket' => 'Bugün',     'bas' => $bugun,      'bit' => $bugun],
    ['etiket' => 'Bu Hafta',  'bas' => $buHaftaBas, 'bit' => $buHaftaBit],
    ['etiket' => 'Bu Ay',     'bas' => $buAyBas,    'bit' => $buAyBit],
    ['etiket' => 'Geçen Ay',  'bas' => $gecenAyBas, 'bit' => $gecenAyBit],
    ['etiket' => 'Bu Yıl',    'bas' => $buYilBas,   'bit' => $buYilBit],
];

render_header('Raporlar · İşçi Takip');
?>
<style>
.it-rapor-filtre { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px 14px; }
.it-rapor-alan { display: flex; flex-direction: column; gap: 4px; min-width: 140px; }
.it-rapor-alan-ara { flex: 1 1 200px; min-width: 180px; }
.it-rapor-presetler { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
.it-rapor-aksiyon { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-left: auto; }
.it-kpi { margin-bottom: 0; padding: 12px 14px; }
.it-kpi-vurgu { border-color: var(--primary); background: var(--primary-soft); }
.it-kpi-uyari { border-color: var(--danger); background: var(--danger-soft); }
.it-secili-kutu { width: 100%; border-top: 1px solid var(--border); padding-top: 12px; margin-top: 6px; }
.it-secili-ust { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
.it-secili-liste { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 6px 10px; max-height: 220px; overflow-y: auto; padding: 8px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--surface-2); }
.it-secili-oge { display: flex; align-items: center; gap: 6px; font-size: .88rem; cursor: pointer; }
.it-durum-rozet { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: .76rem; font-weight: 600; white-space: nowrap; }
.it-durum-gecerli { background: var(--success-soft); color: var(--success); }
.it-durum-iptal { background: var(--danger-soft); color: var(--danger); }
.it-durum-uyari { background: var(--warn-soft); color: var(--warn); }
.it-tip-etiket { font-size: .72rem; padding: 1px 7px; margin-left: 4px; vertical-align: middle; }
.it-rapor-bireysel summary { cursor: pointer; font-weight: 600; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; align-items: center; }
.it-rapor-bireysel-ozet { display: flex; flex-wrap: wrap; gap: 6px; font-size: .84rem; font-weight: 500; }
@media (max-width: 767px) {
    .it-rapor-alan { width: 100%; min-width: 0; }
    .it-rapor-aksiyon { width: 100%; margin-left: 0; justify-content: flex-end; }
}
</style>
<link rel="stylesheet" href="assets/isci_takip.css?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.css') ?: 1 ?>">
<script defer src="assets/isci_takip.js?v=<?= @filemtime(__DIR__ . '/assets/isci_takip.js') ?: 1 ?>"></script>
<?php render_flash(); ?>

<div class="it-sayfa it-kok" id="itRaporKok" data-it-cavus-uid="<?= $ownerUid ?>" data-tur="<?= h($tur) ?>">

<?php isci_takip_ust_bar('rapor', 'Raporlar', $ownerBilgi, 'Günlük, haftalık, aylık mesai, ödeme ve işçi bazlı tüm raporlar'); ?>

<nav class="filter-pills" aria-label="Rapor türleri">
    <?php foreach ($turler as $slug => $etiket): ?>
    <a href="<?= h($urlOlustur(['tur' => $slug])) ?>"
       class="pill<?= $tur === $slug ? ' active' : '' ?>"<?= $tur === $slug ? ' aria-current="page"' : '' ?>><?= h($etiket) ?></a>
    <?php endforeach; ?>
</nav>

<div class="card">
    <div class="it-rapor-presetler" aria-label="Hızlı dönem seçimi">
        <?php foreach ($presetler as $pr):
            $aktifPr = ($bas === $pr['bas'] && $bit === $pr['bit']);
        ?>
        <a href="<?= h($urlOlustur(['baslangic' => $pr['bas'], 'bitis' => $pr['bit']])) ?>"
           class="pill<?= $aktifPr ? ' active' : '' ?>"><?= h($pr['etiket']) ?></a>
        <?php endforeach; ?>
    </div>

    <form method="get" action="isci_takip_rapor.php" class="it-rapor-filtre">
        <input type="hidden" name="tur" value="<?= h($tur) ?>">
        <?php if ($tumYetki && $ownerUid > 0): ?>
        <input type="hidden" name="cavus_uid" value="<?= $ownerUid ?>">
        <?php endif; ?>

        <div class="it-rapor-alan">
            <label for="itRaporBas" class="form-label">Başlangıç</label>
            <input type="date" id="itRaporBas" name="baslangic" value="<?= h($bas) ?>">
        </div>
        <div class="it-rapor-alan">
            <label for="itRaporBit" class="form-label">Bitiş</label>
            <input type="date" id="itRaporBit" name="bitis" value="<?= h($bit) ?>">
        </div>

        <?php if ($tur === 'odeme'): ?>
        <div class="it-rapor-alan">
            <label for="itRaporOdemeTipi" class="form-label">Ödeme Tipi</label>
            <select id="itRaporOdemeTipi" name="odeme_tipi">
                <option value="">Tüm Tipler</option>
                <?php foreach ($odemeTipleri as $tk => $ta): ?>
                <option value="<?= h($tk) ?>"<?= $odemeTipi === $tk ? ' selected' : '' ?>><?= h($ta) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="it-rapor-alan">
            <label for="itRaporOdemeDurum" class="form-label">Durum</label>
            <select id="itRaporOdemeDurum" name="durum">
                <option value="tumu"<?= $odemeDurum === 'tumu' ? ' selected' : '' ?>>Tümü</option>
                <option value="gecerli"<?= $odemeDurum === 'gecerli' ? ' selected' : '' ?>>Geçerli</option>
                <option value="iptal"<?= $odemeDurum === 'iptal' ? ' selected' : '' ?>>İptal</option>
            </select>
        </div>
        <?php endif; ?>

        <?php if ($tur !== 'secili'): ?>
        <div class="it-rapor-alan it-rapor-alan-ara">
            <label for="itRaporAra" class="form-label">Arama</label>
            <input type="search" id="itRaporAra" name="q" value="<?= h($q) ?>" placeholder="İşçi adı, tipi veya açıklama ara…" maxlength="80">
        </div>
        <?php endif; ?>

        <?php if ($tur !== 'odeme'): ?>
        <label class="it-secili-oge" style="min-height:42px">
            <input type="checkbox" name="pasif" value="1"<?= $pasif ? ' checked' : '' ?>>
            Pasif işçileri dahil et
        </label>
        <?php endif; ?>

        <?php if ($tur === 'secili'): ?>
        <div class="it-secili-kutu">
            <div class="it-secili-ust">
                <strong class="form-label" style="margin:0">İşçi Seçimi (<?= count($seciliIds) ?> seçili)</strong>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <button type="button" class="btn btn-sm btn-ghost" data-it-secili-hepsi="1">Tümünü Seç</button>
                    <button type="button" class="btn btn-sm btn-ghost" data-it-secili-hepsi="0">Seçimi Temizle</button>
                </div>
            </div>
            <?php if ($tumIsciler === []): ?>
            <p class="muted">Seçilecek işçi kaydı bulunamadı.</p>
            <?php else: ?>
            <div class="it-secili-liste">
                <?php $seciliSet = array_flip($seciliIds); ?>
                <?php foreach ($tumIsciler as $w):
                    $wid = (int)$w['id'];
                    $seciliMi = isset($seciliSet[$wid]);
                ?>
                <label class="it-secili-oge">
                    <input type="checkbox" name="isci_ids[]" value="<?= $wid ?>"<?= $seciliMi ? ' checked' : '' ?>>
                    <span><?= h($w['ad_soyad']) ?><?php if (!empty($w['isci_tipi_ad'])): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($w['isci_tipi_ad']) ?></span><?php endif; ?><?= ((int)$w['aktif'] === 0) ? ' (Pasif)' : '' ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="it-rapor-aksiyon">
            <button type="submit" class="btn btn-sm btn-primary">Raporu Göster</button>
            <a class="btn btn-sm btn-ghost" target="_blank" rel="noopener" href="<?= h($yazdirUrl) ?>">🖨️ Yazdır</a>
            <?= export_menu($csvUrl, $xlsxUrl, 'Excel İndir') ?>
        </div>
    </form>
</div>

<?php if ($tur === 'gunluk'):
    $kayitlar = (array)($rapor['kayitlar'] ?? []);
    $oz = (array)($rapor['ozet'] ?? []);
?>
<div class="it-kpi-grid">
    <div class="card it-kpi"><div class="it-kpi-etiket">Dönem</div><div class="it-kpi-deger" style="font-size:1rem"><?= h($donemEtiket) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Mesai Kaydı</div><div class="it-kpi-deger"><?= count($kayitlar) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Tam (X) / Yarım (Y) / Çift (Ç)</div><div class="it-kpi-deger"><?= (int)($oz['tam'] ?? 0) ?> / <?= (int)($oz['yarim'] ?? 0) ?> / <?= (int)($oz['cift'] ?? 0) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Fazla Mesai</div><div class="it-kpi-deger"><?= (int)($oz['fazla_saat'] ?? 0) ?> sa</div></div>
    <div class="card it-kpi it-kpi-vurgu"><div class="it-kpi-etiket">Toplam Hakediş</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['toplam_hakedis'] ?? 0))) ?></div></div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Günlük Mesai Dökümü</h2>
        <span class="muted"><?= count($kayitlar) ?> kayıt</span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>Tarih</th>
                    <th>İşçi</th>
                    <th>Mesai Kodu</th>
                    <th class="num">Gün Tutarı</th>
                    <th class="num">Fazla Mesai</th>
                    <th class="num">Toplam Hakediş</th>
                    <th>Not</th>
                </tr>
            </thead>
            <tbody>
            <?php
            $gunTop = 0.0; $fazlaTop = 0.0; $genTop = 0.0;
            foreach ($kayitlar as $k):
                $gunTop = round($gunTop + (float)$k['gun_tutar'], 2);
                $fazlaTop = round($fazlaTop + (float)$k['fazla_tutar'], 2);
                $genTop = round($genTop + (float)$k['toplam'], 2);
            ?>
            <tr>
                <td><?= h(fmt_date((string)$k['tarih'])) ?></td>
                <td><a href="isci_takip_cari.php?isci_id=<?= (int)$k['isci_id'] ?><?= h($cavusQueryEk) ?>"><?= h($k['ad_soyad']) ?></a><?php if (!empty($k['isci_tipi_ad'])): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($k['isci_tipi_ad']) ?></span><?php endif; ?></td>
                <td><strong><?= h($k['kod']) ?></strong><?php if (!empty($k['ucret_eksik'])): ?> <span class="it-durum-rozet it-durum-uyari">Ücret Eksik</span><?php endif; ?></td>
                <td class="num"><?= h(it_para_fmt((float)$k['gun_tutar'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$k['fazla_tutar'])) ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$k['toplam'])) ?></strong></td>
                <td><?= $k['notlar'] !== '' ? h($k['notlar']) : '<span class="muted">—</span>' ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if ($kayitlar === []): ?>
            <tr><td colspan="7" class="empty tk-tek">Seçilen tarih aralığında mesai kaydı bulunamadı. Tarih aralığını genişletebilir veya Mesai Girişi sayfasından kayıt ekleyebilirsiniz.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($kayitlar !== []): ?>
            <tfoot>
            <tr>
                <td colspan="3">TOPLAM (<?= count($kayitlar) ?> kayıt)</td>
                <td class="num"><?= h(it_para_fmt($gunTop)) ?></td>
                <td class="num"><?= h(it_para_fmt($fazlaTop)) ?></td>
                <td class="num"><?= h(it_para_fmt($genTop)) ?></td>
                <td></td>
            </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php elseif ($tur === 'haftalik'):
    $gunler = (array)($rapor['gunler'] ?? []);
    $isciler = (array)($rapor['satirlar'] ?? []);
    $oz = (array)($rapor['ozet'] ?? []);
    $gunAdTr = [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'];
?>
<div class="it-kpi-grid">
    <div class="card it-kpi"><div class="it-kpi-etiket">Tam (X) / Yarım (Y) / Çift (Ç)</div><div class="it-kpi-deger"><?= (int)($oz['tam'] ?? 0) ?> / <?= (int)($oz['yarim'] ?? 0) ?> / <?= (int)($oz['cift'] ?? 0) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Fazla Mesai</div><div class="it-kpi-deger"><?= (int)($oz['fazla_saat'] ?? 0) ?> sa</div></div>
    <div class="card it-kpi it-kpi-vurgu"><div class="it-kpi-etiket">Dönem Hakediş</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['donem_hakedis'] ?? 0))) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Dönem Ödeme</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Dönem Net</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['donem_net'] ?? 0))) ?></div></div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Gün Bazlı Haftalık / Dönem Özet</h2>
        <span class="muted"><?= h($donemEtiket) ?></span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>Tarih</th>
                    <th>Gün</th>
                    <th class="num">Çalışan</th>
                    <th class="num">X (Tam)</th>
                    <th class="num">Y (Yarım)</th>
                    <th class="num">Ç (Çift)</th>
                    <th class="num">F (sa)</th>
                    <th class="num">Hakediş</th>
                </tr>
            </thead>
            <tbody>
            <?php
            $tCal = 0; $tTam = 0; $tYarim = 0; $tCift = 0; $tF = 0; $tHak = 0.0;
            foreach ($gunler as $g):
                $hg = (int)(new DateTimeImmutable((string)$g['tarih']))->format('N');
                $tCal += (int)$g['calisan_say'];
                $tTam += (int)$g['tam'];
                $tYarim += (int)$g['yarim'];
                $tCift += (int)$g['cift'];
                $tF += (int)$g['fazla_saat'];
                $tHak = round($tHak + (float)$g['toplam_hakedis'], 2);
            ?>
            <tr>
                <td><?= h(fmt_date((string)$g['tarih'])) ?></td>
                <td><?= h($gunAdTr[$hg] ?? '') ?></td>
                <td class="num"><?= (int)$g['calisan_say'] ?></td>
                <td class="num"><?= (int)$g['tam'] ?></td>
                <td class="num"><?= (int)$g['yarim'] ?></td>
                <td class="num"><?= (int)$g['cift'] ?></td>
                <td class="num"><?= (int)$g['fazla_saat'] ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$g['toplam_hakedis'])) ?></strong></td>
            </tr>
            <?php endforeach; ?>
            <?php if ($gunler === []): ?>
            <tr><td colspan="8" class="empty tk-tek">Seçilen dönem için gün verisi bulunamadı.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($gunler !== []): ?>
            <tfoot>
            <tr>
                <td colspan="2">TOPLAM (<?= count($gunler) ?> gün)</td>
                <td class="num"><?= $tCal ?></td>
                <td class="num"><?= $tTam ?></td>
                <td class="num"><?= $tYarim ?></td>
                <td class="num"><?= $tCift ?></td>
                <td class="num"><?= $tF ?></td>
                <td class="num"><?= h(it_para_fmt($tHak)) ?></td>
            </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php if ($isciler !== []): ?>
<div class="card">
    <div class="card-head">
        <h2>Dönem İşçi Özeti</h2>
        <span class="muted"><?= count($isciler) ?> işçi</span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>İşçi</th>
                    <th class="num">X</th>
                    <th class="num">Y</th>
                    <th class="num">Ç</th>
                    <th class="num">F (sa)</th>
                    <th class="num">Dönem Hakediş</th>
                    <th class="num">Dönem Ödeme</th>
                    <th class="num">Dönem Net</th>
                    <th class="num">Genel Kalan Alacak</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($isciler as $w): ?>
            <tr>
                <td><a href="isci_takip_cari.php?isci_id=<?= (int)$w['isci_id'] ?><?= h($cavusQueryEk) ?>"><?= h($w['ad_soyad']) ?></a><?php if (!empty($w['isci_tipi_ad'])): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($w['isci_tipi_ad']) ?></span><?php endif; ?></td>
                <td class="num"><?= (int)$w['tam'] ?></td>
                <td class="num"><?= (int)$w['yarim'] ?></td>
                <td class="num"><?= (int)$w['cift'] ?></td>
                <td class="num"><?= (int)$w['fazla_saat'] ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['toplam_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_odeme'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_net'])) ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$w['genel_kalan_alacak'])) ?></strong></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr>
                <td>TOPLAM</td>
                <td class="num"><?= (int)($oz['tam'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['yarim'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['cift'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['fazla_saat'] ?? 0) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['toplam_hakedis'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['donem_net'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></td>
            </tr>
            </tfoot>
        </table>
    </div>
</div>
<?php endif; ?>

<?php elseif ($tur === 'aylik'):
    $isciler = (array)($rapor['satirlar'] ?? []);
    $oz = (array)($rapor['ozet'] ?? []);
?>
<div class="it-kpi-grid">
    <div class="card it-kpi"><div class="it-kpi-etiket">İşçi Sayısı</div><div class="it-kpi-deger"><?= (int)($oz['isci_say'] ?? 0) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">X / Y / Ç / F(sa)</div><div class="it-kpi-deger" style="font-size:1.05rem"><?= (int)($oz['tam'] ?? 0) ?> / <?= (int)($oz['yarim'] ?? 0) ?> / <?= (int)($oz['cift'] ?? 0) ?> / <?= (int)($oz['fazla_saat'] ?? 0) ?></div></div>
    <div class="card it-kpi it-kpi-vurgu"><div class="it-kpi-etiket">Dönem Hakediş</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['donem_hakedis'] ?? 0))) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Dönem Ödeme</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Genel Kalan Alacak</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></div></div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Aylık Toplu Özet</h2>
        <span class="muted"><?= h($donemEtiket) ?> · <?= count($isciler) ?> işçi</span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>İşçi</th>
                    <th class="num">X</th>
                    <th class="num">Y</th>
                    <th class="num">Ç</th>
                    <th class="num">F (sa)</th>
                    <th class="num">Gün Hakediş</th>
                    <th class="num">Fazla Hakediş</th>
                    <th class="num">Dönem Hakediş</th>
                    <th class="num">Dönem Ödeme</th>
                    <th class="num">Dönem Net</th>
                    <th class="num">Genel Kalan</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($isciler as $w): ?>
            <tr>
                <td>
                    <a href="isci_takip_cari.php?isci_id=<?= (int)$w['isci_id'] ?><?= h($cavusQueryEk) ?>"><?= h($w['ad_soyad']) ?></a><?php if (!empty($w['isci_tipi_ad'])): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($w['isci_tipi_ad']) ?></span><?php endif; ?>
                    <?php if ((int)$w['aktif'] === 0): ?><small class="muted"> (Pasif)</small><?php endif; ?>
                </td>
                <td class="num"><?= (int)$w['tam'] ?></td>
                <td class="num"><?= (int)$w['yarim'] ?></td>
                <td class="num"><?= (int)$w['cift'] ?></td>
                <td class="num"><?= (int)$w['fazla_saat'] ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['gun_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['fazla_hakedis'])) ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$w['toplam_hakedis'])) ?></strong></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_odeme'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_net'])) ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$w['genel_kalan_alacak'])) ?></strong></td>
            </tr>
            <?php endforeach; ?>
            <?php if ($isciler === []): ?>
            <tr><td colspan="11" class="empty tk-tek">Kayıtlı işçi bulunamadı.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($isciler !== []): ?>
            <tfoot>
            <tr>
                <td>TOPLAM (<?= count($isciler) ?> işçi)</td>
                <td class="num"><?= (int)($oz['tam'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['yarim'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['cift'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['fazla_saat'] ?? 0) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['gun_hakedis'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['fazla_hakedis'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['toplam_hakedis'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['donem_net'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></td>
            </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php elseif ($tur === 'odeme'):
    $odemeler = (array)($rapor['odemeler'] ?? []);
    $tipOzeti = (array)($rapor['tip_ozeti'] ?? []);
    $oz = (array)($rapor['ozet'] ?? []);
?>
<div class="it-kpi-grid">
    <div class="card it-kpi"><div class="it-kpi-etiket">Geçerli Ödeme</div><div class="it-kpi-deger"><?= (int)($oz['gecerli_adet'] ?? 0) ?> kayıt</div></div>
    <div class="card it-kpi it-kpi-vurgu"><div class="it-kpi-etiket">Geçerli Toplam</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['gecerli_toplam'] ?? 0))) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">İptal Edilen</div><div class="it-kpi-deger"><?= (int)($oz['iptal_adet'] ?? 0) ?> kayıt</div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">İptal Toplamı</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['iptal_toplam'] ?? 0))) ?></div></div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Ödeme Tipi Özeti (Geçerli)</h2>
        <span class="muted"><?= h($donemEtiket) ?></span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>Ödeme Tipi</th>
                    <th class="num">Ödeme Adedi</th>
                    <th class="num">Toplam Tutar</th>
                </tr>
            </thead>
            <tbody>
            <?php
            $tAdet = 0; $tTut = 0.0;
            foreach ($tipOzeti as $tp):
                $tAdet += (int)$tp['adet'];
                $tTut = round($tTut + (float)$tp['toplam'], 2);
            ?>
            <tr>
                <td><?= h($tp['ad']) ?></td>
                <td class="num"><?= (int)$tp['adet'] ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$tp['toplam'])) ?></strong></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr>
                <td>TOPLAM (Geçerli)</td>
                <td class="num"><?= $tAdet ?></td>
                <td class="num"><?= h(it_para_fmt($tTut)) ?></td>
            </tr>
            </tfoot>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Ödeme Hareketleri</h2>
        <span class="muted"><?= count($odemeler) ?> kayıt</span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>Tarih</th>
                    <th>İşçi</th>
                    <th>Ödeme Tipi</th>
                    <th class="num">Tutar</th>
                    <th>Durum</th>
                    <th>Açıklama</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($odemeler as $o):
                $iptalMi = (string)$o['durum'] !== 'gecerli';
                $acik = (string)($o['aciklama'] ?? '');
                if ($iptalMi && !empty($o['iptal_nedeni'])) {
                    $acik = ($acik !== '' ? $acik . ' · ' : '') . 'İptal Nedeni: ' . (string)$o['iptal_nedeni'];
                }
            ?>
            <tr>
                <?php $oTipAd = (string)($o['isci_tipi_ad'] ?? (isset($isciHarita[(int)$o['isci_id']]) ? ($isciHarita[(int)$o['isci_id']]['isci_tipi_ad'] ?? '') : '')); ?>
                <td><?= h(fmt_date((string)$o['odeme_tarihi'])) ?></td>
                <td><a href="isci_takip_cari.php?isci_id=<?= (int)$o['isci_id'] ?><?= h($cavusQueryEk) ?>"><?= h($o['isci_ad_soyad'] ?? ('İŞÇİ #' . (int)$o['isci_id'])) ?></a><?php if ($oTipAd !== ''): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($oTipAd) ?></span><?php endif; ?></td>
                <td><?= h($o['odeme_tipi_ad']) ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$o['tutar'])) ?></strong></td>
                <td><span class="it-durum-rozet <?= $iptalMi ? 'it-durum-iptal' : 'it-durum-gecerli' ?>"><?= $iptalMi ? 'İptal' : 'Geçerli' ?></span></td>
                <td><?= $acik !== '' ? h($acik) : '<span class="muted">—</span>' ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if ($odemeler === []): ?>
            <tr><td colspan="6" class="empty tk-tek">Seçilen filtrelerde ödeme kaydı bulunamadı.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($odemeler !== []): ?>
            <tfoot>
            <tr>
                <td colspan="3">GEÇERLİ ÖDEMELER TOPLAMI (<?= (int)($oz['gecerli_adet'] ?? 0) ?> kayıt)</td>
                <td class="num"><?= h(it_para_fmt((float)($oz['gecerli_toplam'] ?? 0))) ?></td>
                <td colspan="2"></td>
            </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php elseif ($tur === 'secili'):
    $isciler = (array)($rapor['satirlar'] ?? []);
    $oz = (array)($rapor['ozet'] ?? []);
?>
<?php if ($seciliIds === []): ?>
<div class="empty">
    <p><strong>Henüz işçi seçilmedi.</strong></p>
    <p class="muted">Yukarıdaki listeden 1 veya daha fazla işçi işaretleyip <strong>Raporu Göster</strong> düğmesine basın; birleşik özet ve bireysel hareket dökümleri burada listelenecektir.</p>
</div>
<?php else: ?>
<div class="it-kpi-grid">
    <div class="card it-kpi"><div class="it-kpi-etiket">Seçili İşçi</div><div class="it-kpi-deger"><?= count($isciler) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">X / Y / Ç / F(sa)</div><div class="it-kpi-deger" style="font-size:1.05rem"><?= (int)($oz['tam'] ?? 0) ?> / <?= (int)($oz['yarim'] ?? 0) ?> / <?= (int)($oz['cift'] ?? 0) ?> / <?= (int)($oz['fazla_saat'] ?? 0) ?></div></div>
    <div class="card it-kpi it-kpi-vurgu"><div class="it-kpi-etiket">Seçili Dönem Hakediş</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['donem_hakedis'] ?? 0))) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Seçili Dönem Ödeme</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Genel Kalan Alacak</div><div class="it-kpi-deger"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></div></div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Seçili İşçiler — Birleşik Özet</h2>
        <span class="muted"><?= h($donemEtiket) ?> · <?= count($isciler) ?> işçi</span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>İşçi</th>
                    <th class="num">X</th>
                    <th class="num">Y</th>
                    <th class="num">Ç</th>
                    <th class="num">F (sa)</th>
                    <th class="num">Gün Hakediş</th>
                    <th class="num">Fazla Hakediş</th>
                    <th class="num">Dönem Hakediş</th>
                    <th class="num">Dönem Ödeme</th>
                    <th class="num">Dönem Net</th>
                    <th class="num">Genel Kalan</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($isciler as $w): ?>
            <tr>
                <td><a href="isci_takip_cari.php?isci_id=<?= (int)$w['isci_id'] ?><?= h($cavusQueryEk) ?>"><?= h($w['ad_soyad']) ?></a><?php if (!empty($w['isci_tipi_ad'])): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($w['isci_tipi_ad']) ?></span><?php endif; ?></td>
                <td class="num"><?= (int)$w['tam'] ?></td>
                <td class="num"><?= (int)$w['yarim'] ?></td>
                <td class="num"><?= (int)$w['cift'] ?></td>
                <td class="num"><?= (int)$w['fazla_saat'] ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['gun_hakedis'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['fazla_hakedis'])) ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$w['toplam_hakedis'])) ?></strong></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_odeme'])) ?></td>
                <td class="num"><?= h(it_para_fmt((float)$w['donem_net'])) ?></td>
                <td class="num"><strong><?= h(it_para_fmt((float)$w['genel_kalan_alacak'])) ?></strong></td>
            </tr>
            <?php endforeach; ?>
            <?php if ($isciler === []): ?>
            <tr><td colspan="11" class="empty tk-tek">Seçilen işçiler bulunamadı.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($isciler !== []): ?>
            <tfoot>
            <tr>
                <td>BİRLEŞİK TOPLAM (<?= count($isciler) ?> işçi)</td>
                <td class="num"><?= (int)($oz['tam'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['yarim'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['cift'] ?? 0) ?></td>
                <td class="num"><?= (int)($oz['fazla_saat'] ?? 0) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['gun_hakedis'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['fazla_hakedis'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['toplam_hakedis'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['donem_odeme'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['donem_net'] ?? 0))) ?></td>
                <td class="num"><?= h(it_para_fmt((float)($oz['genel_kalan_alacak'] ?? 0))) ?></td>
            </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php if ($bireyselDokumler !== []): ?>
<?php if (count($seciliIds) > 20): ?>
<p class="muted">Not: Performans için bireysel hareket dökümü ilk 20 seçili işçi için gösterilmektedir.</p>
<?php endif; ?>
<?php $tekSecili = count($bireyselDokumler) === 1; ?>
<?php foreach ($bireyselDokumler as $dok):
    $dw = $dok['isci'];
    $doz = $dok['ozet'];
    $dHar = $dok['hareketler'];
?>
<details class="card it-rapor-bireysel"<?= $tekSecili ? ' open' : '' ?>>
    <summary>
        <span><?= h($dw['ad_soyad']) ?><?php if (!empty($dw['isci_tipi_ad'])): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($dw['isci_tipi_ad']) ?></span><?php endif; ?></span>
        <span class="it-rapor-bireysel-ozet">
            <span>Devir: <?= h(it_para_fmt((float)$doz['devir'])) ?></span>
            <span>· Hakediş: <?= h(it_para_fmt((float)$doz['donem_hakedis'])) ?></span>
            <span>· Ödeme: <?= h(it_para_fmt((float)$doz['donem_odeme'])) ?></span>
            <span>· Kalan: <strong><?= h(it_para_fmt((float)$doz['kalan_alacak'])) ?></strong></span>
        </span>
    </summary>
    <div style="margin-top:12px">
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-bottom:8px;flex-wrap:wrap">
            <a class="btn btn-sm btn-ghost" href="isci_takip_cari.php?isci_id=<?= (int)$dw['id'] ?>&baslangic=<?= h($bas) ?>&bitis=<?= h($bit) ?><?= h($cavusQueryEk) ?>">Cari Sayfasında Aç →</a>
            <a class="btn btn-sm btn-ghost" target="_blank" rel="noopener" href="isci_takip_yazdir.php?tip=cari&isci_id=<?= (int)$dw['id'] ?>&baslangic=<?= h($bas) ?>&bitis=<?= h($bit) ?><?= h($cavusQueryEk) ?>">🖨️ Cari Yazdır</a>
        </div>
        <div class="table-wrap">
            <table class="data-table tablo-kart">
                <thead>
                    <tr>
                        <th>Tarih</th>
                        <th>Tür / Kod</th>
                        <th>Açıklama</th>
                        <th class="num">Hakediş</th>
                        <th class="num">Ödeme</th>
                        <th class="num">Bakiye</th>
                    </tr>
                </thead>
                <tbody>
                <tr>
                    <td><?= h(fmt_date($bas)) ?></td>
                    <td>Devir</td>
                    <td>Dönem öncesi bakiye</td>
                    <td class="num">—</td>
                    <td class="num">—</td>
                    <td class="num"><strong><?= h(it_para_fmt((float)$dok['devir_bakiye'])) ?></strong></td>
                </tr>
                <?php foreach ($dHar as $hr): ?>
                <tr>
                    <td><?= h(fmt_date((string)$hr['tarih'])) ?></td>
                    <td><?= $hr['tip'] === 'mesai' ? 'Mesai' : 'Ödeme' ?> (<?= h($hr['kod']) ?>)</td>
                    <td><?= h($hr['aciklama']) ?><?php if (!empty($hr['ucret_eksik'])): ?> <span class="it-durum-rozet it-durum-uyari">Ücret Eksik</span><?php endif; ?></td>
                    <td class="num"><?= (float)$hr['hakedis'] > 0 ? h(it_para_fmt((float)$hr['hakedis'])) : '—' ?></td>
                    <td class="num"><?= (float)$hr['odeme'] > 0 ? h(it_para_fmt((float)$hr['odeme'])) : '—' ?></td>
                    <td class="num"><strong><?= h(it_para_fmt((float)$hr['bakiye'])) ?></strong></td>
                </tr>
                <?php endforeach; ?>
                <?php if ($dHar === []): ?>
                <tr><td colspan="6" class="muted tk-tek">Bu dönemde mesai veya ödeme hareketi yok.</td></tr>
                <?php endif; ?>
                </tbody>
                <tfoot>
                <tr>
                    <td colspan="3">DÖNEM SONU</td>
                    <td class="num"><?= h(it_para_fmt((float)$doz['donem_hakedis'])) ?></td>
                    <td class="num"><?= h(it_para_fmt((float)$doz['donem_odeme'])) ?></td>
                    <td class="num"><?= h(it_para_fmt((float)$doz['kalan_alacak'])) ?></td>
                </tr>
                </tfoot>
            </table>
        </div>
    </div>
</details>
<?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>

<?php else: // eksik_ucret
    $kayitlar = (array)($rapor['kayitlar'] ?? []);
    $isciOzet = (array)($rapor['isci_ozet'] ?? []);
    $oz = (array)($rapor['ozet'] ?? []);
    $eksikSay = (int)($oz['eksik_kayit_say'] ?? 0);
?>
<div class="it-kpi-grid">
    <div class="card it-kpi<?= $eksikSay > 0 ? ' it-kpi-uyari' : '' ?>"><div class="it-kpi-etiket">Ücret Eksik Gün</div><div class="it-kpi-deger"><?= $eksikSay ?></div></div>
    <div class="card it-kpi"><div class="it-kpi-etiket">Etkilenen İşçi</div><div class="it-kpi-deger"><?= (int)($oz['etkilenen_isci'] ?? 0) ?></div></div>
</div>

<?php if ($isciOzet !== []): ?>
<div class="card">
    <div class="card-head">
        <h2>İşçi Bazlı Eksik Ücret Özeti</h2>
        <a class="btn btn-sm btn-primary" href="isci_takip_ucret.php<?= $cavusQueryEk !== '' ? ('?' . ltrim($cavusQueryEk, '&')) : '' ?>">Ücret Tanımla →</a>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>İşçi</th>
                    <th class="num">Eksik Gün</th>
                    <th>İlk Tarih</th>
                    <th>Son Tarih</th>
                    <th class="actions-col">İşlem</th>
                </tr>
            </thead>
            <tbody>
            <?php
            $tEksik = 0;
            foreach ($isciOzet as $io):
                $tEksik += (int)$io['eksik_gun_say'];
            ?>
            <tr>
                <?php $ioTipAd = (string)($io['isci_tipi_ad'] ?? (isset($isciHarita[(int)$io['isci_id']]) ? ($isciHarita[(int)$io['isci_id']]['isci_tipi_ad'] ?? '') : '')); ?>
                <td><a href="isci_takip_cari.php?isci_id=<?= (int)$io['isci_id'] ?><?= h($cavusQueryEk) ?>"><?= h($io['ad_soyad']) ?></a><?php if ($ioTipAd !== ''): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($ioTipAd) ?></span><?php endif; ?></td>
                <td class="num"><strong><?= (int)$io['eksik_gun_say'] ?></strong></td>
                <td><?= h(fmt_date((string)$io['ilk_tarih'])) ?></td>
                <td><?= h(fmt_date((string)$io['son_tarih'])) ?></td>
                <td class="actions-col"><a class="btn btn-sm btn-ghost" href="isci_takip_ucret.php?isci_id=<?= (int)$io['isci_id'] ?><?= h($cavusQueryEk) ?>">Ücret Gir</a></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
            <tr>
                <td>TOPLAM</td>
                <td class="num"><?= $tEksik ?></td>
                <td colspan="3"></td>
            </tr>
            </tfoot>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-head">
        <h2>Eksik Ücretli Mesai Kayıtları</h2>
        <span class="muted"><?= $eksikSay ?> kayıt</span>
    </div>
    <div class="table-wrap">
        <table class="data-table tablo-kart">
            <thead>
                <tr>
                    <th>Tarih</th>
                    <th>İşçi</th>
                    <th>Mesai Kodu</th>
                    <th class="actions-col">İşlem</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($kayitlar as $k): ?>
            <tr>
                <td><?= h(fmt_date((string)$k['tarih'])) ?></td>
                <?php $kTipAd = (string)($k['isci_tipi_ad'] ?? (isset($isciHarita[(int)$k['isci_id']]) ? ($isciHarita[(int)$k['isci_id']]['isci_tipi_ad'] ?? '') : '')); ?>
                <td><a href="isci_takip_cari.php?isci_id=<?= (int)$k['isci_id'] ?><?= h($cavusQueryEk) ?>"><?= h($k['ad_soyad']) ?></a><?php if ($kTipAd !== ''): ?> <span class="it-rozet it-rozet-cift it-tip-etiket"><?= h($kTipAd) ?></span><?php endif; ?></td>
                <td><span class="it-durum-rozet it-durum-uyari"><?= h($k['kod']) ?></span></td>
                <td class="actions-col"><a class="btn btn-sm btn-ghost" href="isci_takip_ucret.php?isci_id=<?= (int)$k['isci_id'] ?>&tarih=<?= h($k['tarih']) ?><?= h($cavusQueryEk) ?>">Ücret Gir</a></td>
            </tr>
            <?php endforeach; ?>
            <?php if ($kayitlar === []): ?>
            <tr><td colspan="4" class="empty tk-tek">Seçilen dönemde ücreti tanımlanmamış mesai kaydı yok. Tüm hakedişler hesaplanabilir durumda.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($kayitlar !== []): ?>
            <tfoot>
            <tr>
                <td colspan="2">TOPLAM EKSİK KAYIT</td>
                <td colspan="2"><strong><?= $eksikSay ?> gün</strong></td>
            </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
<?php endif; ?>

</div>
<?php if ($tur === 'secili'): ?>
<script>
document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-it-secili-hepsi]');
    if (!btn) return;
    var kok = document.getElementById('itRaporKok');
    if (!kok) return;
    var sec = btn.getAttribute('data-it-secili-hepsi') === '1';
    kok.querySelectorAll('input[name="isci_ids[]"]').forEach(function (cb) {
        cb.checked = sec;
    });
});
</script>
<?php endif; ?>
<?php render_footer(); ?>
