<?php
// =========================================================
// config/sebo_fatura_belge.php — Alış ve Satış Faturaları ↔ SEBO alış / satış faturası: alan çevirileri (include-only; yalnız fonksiyon bildirir)
//
// Akış (sıra, bağ, kuyruk, iptal, ekran) config/sebo_stok_giris.php motorundadır (modüller alis_fatura · satis_fatura, defter = fatura).
// SEBO fiyatı ve tutarı TL'dir; yalnız KAĞIT fatura yazılır (e-fatura / e-arşiv SEBO'da gönderim sırasına girer). İade faturası eşitlenmez.
// SEBO'da fatura numarası alanı yoktur: SEBO'dan gelen belge "SEBO <belge no>" numarasıyla açılır.
// SEBO'da stok ve cari hareketini fatura kendisi yapar: faturanın bizde açtığı stok fişi SEBO'ya AYRICA yazılmaz.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** Gerekli tabloların hepsi kurulu mu? */
function sebo_ab_hazir(PDO $pdo, string $m): bool
{
    return function_exists('fatura_hazir') && fatura_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, SEBO_STOK_FIS[$m]['bag']) && sebo_duzeltme_hazir($pdo)
        && sebo_alis_tur_hazir($pdo, SEBO_STOK_FIS[$m]['tur']);
}

/** Satırın stoğunu kaynak irsaliye mi işledi? (Siparişten dönüşen satırın stoğu işlenmemiştir.) */
function sebo_ab_irsaliyeden(PDO $pdo, mixed $kaynakSatirId): bool
{
    if ($kaynakSatirId === null) return false;
    $st = $pdo->prepare("SELECT 1 FROM fatura_satirlar s JOIN fatura_belgeler b ON b.id = s.belge_id WHERE s.id = ? AND b.tur = 'irsaliye' AND s.stoklu = 1");
    $st->execute([(int)$kaynakSatirId]);
    return $st->fetchColumn() !== false;
}

/** Satır sırasıyla bizdeki fatura satırları. @return list<array<string,mixed>> */
function sebo_ab_satirlar(PDO $pdo, int $belgeId): array
{
    $st = $pdo->prepare('SELECT s.*, k.ana_birim FROM fatura_satirlar s LEFT JOIN stok_kartlar k ON k.id = s.kart_id WHERE s.belge_id = ? ORDER BY s.sira, s.id');
    $st->execute([$belgeId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** İçerik özeti (ayna satırı ve gönderdiğimiz yük AYNI alanlardan). */
function sebo_ab_icerik(array $b, array $satirlar): string
{
    $n = static fn(mixed $v, int $o): string => number_format((float)($v ?? 0), $o, '.', '');
    $h = [substr((string)$b['tarih'], 0, 10), (int)$b['cari_ref'], (int)$b['sube_ref'], trim((string)($b['aciklama'] ?? '')), $n($b['fatura_toplami'], 2)];
    foreach ($satirlar as $s) {
        $h[] = [(int)$s['stok_ref'], $n($s['miktar'], 2), $n($s['fiyat'], 4), $n($s['indirim_orani1'], 2), (int)$s['kdv_orani'], $n($s['net_tutar'], 2), trim((string)($s['parti_no'] ?? '')), trim((string)($s['aciklama'] ?? ''))];
    }
    return sha1((string)json_encode($h, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * SEBO faturasını fatura_kaydet girdisine çevirir.
 * @return array{0:array<string,mixed>,1:array<string,mixed>} [girdi, iç seçenekler] @throws InvalidArgumentException faturanın neden açılamadığı
 */
function sebo_ab_cevir(PDO $pdo, string $m, array $b, array $satirlar, ?array $eski = null): array
{
    if (!$satirlar) throw new InvalidArgumentException('Faturanın satırı yok.');
    if ((int)$b['iade'] === 1) throw new InvalidArgumentException('İade faturası; iade faturaları eşitlenmez.');
    foreach (['rusum_toplami' => 'Rüsum', 'kdv_tev_toplami' => 'KDV tevkifatı', 'ilk_tahsilat' => 'Fatura üzerinden ödeme'] as $k => $ad) {
        if (abs((float)($b[$k] ?? 0)) >= 0.005) throw new InvalidArgumentException("$ad var; bu fatura elle girilmeli.");
    }
    $tur = SEBO_STOK_FIS[$m]['tur'];
    // Bizdeki belge irsaliyeye / siparişe bağlıysa ya da stoğa işlemiyorsa SEBO'daki hâliyle yeniden kurulamaz (stok iki kez oynar, bağ kopar).
    if ($eski !== null && $eski['durum'] === 'gecerli') {
        $bagli = array_filter(sebo_ab_satirlar($pdo, (int)$eski['id']), static fn(array $s): bool => $s['kaynak_satir_id'] !== null);
        if ($bagli || (int)($eski['stok_etkisi'] ?? 1) !== 1) throw new InvalidArgumentException('Bizdeki belge irsaliye / siparişe bağlı ya da stoğa işlenmemiş; SEBO\'daki değişiklik elle işlenmeli.');
    }
    $stokRef = [];
    foreach ($satirlar as $s) $stokRef[(string)(int)$s['stok_ref']] = true;
    $bul = sebo_sg_kart_bul($pdo, ['cari' => [(string)(int)$b['cari_ref'] => true], 'sube' => [(string)(int)$b['sube_ref'] => true], 'stok' => $stokRef]);
    $cari = $bul('cari', (int)$b['cari_ref'], 'Cari');
    $sube = $bul('sube', (int)$b['sube_ref'], 'Şube');
    $birimler = $pdo->query('SELECT id, ana_birim FROM stok_kartlar')->fetchAll(PDO::FETCH_KEY_PAIR);
    $sayi = static fn(mixed $v, int $o): string => str_replace('.', ',', number_format((float)($v ?? 0), $o, '.', ''));
    $kurus = static fn(float $v): int => (int)round(round($v, 4) * 100);
    $g = []; $tutar = []; $toplam = 0; $buyuk = 0;
    foreach (array_values($satirlar) as $i => $s) {
        $no = $i + 1;
        $kart = $bul('stok', (int)$s['stok_ref'], 'Stok kartı');
        $birim = (string)($birimler[$kart['id']] ?? '');
        if ((SEBO_SG_BIRIM[$birim] ?? 0) !== (int)$s['birim_ref']) throw new InvalidArgumentException("Satır $no: SEBO birimi (" . (trim((string)$s['birim_kodu']) ?: '—') . ") bizdeki kartın birimiyle ($birim) aynı değil: " . $kart['ad'] . '.');
        if (abs((float)$s['indirim_tutari2']) >= 0.005 || abs((float)$s['indirim_tutari3']) >= 0.005) throw new InvalidArgumentException("Satır $no: ikinci indirim var; bizde tek indirim tutulur.");
        if ((float)$s['fiyat'] <= 0) throw new InvalidArgumentException("Satır $no: fiyatı 0; bizdeki faturada fiyat zorunlu.");
        $kdv = $kurus((float)$s['kdv_tutari']);
        $net = $kurus((float)$s['net_tutar'] - (float)$s['kdv_tutari']);
        $g[] = ['kart_id' => (string)$kart['id'], 'miktar' => sebo_sg_miktar($s['miktar']), 'birim_fiyat' => $sayi($s['fiyat'], 4), 'iskonto' => (float)$s['indirim_orani1'] > 0 ? sebo_sg_miktar($s['indirim_orani1']) : '',
            'kdv_orani' => (string)(int)$s['kdv_orani'], 'lot' => (string)$s['parti_no'], 'satir_aciklama' => (string)$s['aciklama']];
        $tutar[$i] = [$net, $kdv]; $toplam += $net + $kdv;
        if ($net > $tutar[$buyuk][0]) $buyuk = $i;
    }
    // SEBO 4 ondalıkla toplar, cariye 2 ondalık yazar: yuvarlama farkı en büyük satıra verilir ki belge ve cari toplamı kuruşu kuruşuna aynı olsun.
    $fark = $kurus((float)$b['fatura_toplami']) - $toplam;
    if (abs($fark) > count($satirlar)) throw new InvalidArgumentException('Faturanın genel toplamı satırların toplamını tutmuyor.');
    if ($fark !== 0) $tutar[$buyuk][$tutar[$buyuk][1] + $fark > 0 ? 1 : 0] += $fark;

    $tarih = substr((string)$b['tarih'], 0, 10);
    $vade = substr((string)($b['vade'] ?? ''), 0, 10);
    $no = 'SEBO ' . (int)$b['belge_no'];
    $g = ['tur' => $tur, 'tarih' => $tarih, 'depo' => $sube['ad'], 'cari_id' => (string)$cari['id'], 'para_birimi' => 'TRY', 'vade_tarihi' => $vade > $tarih ? $vade : '',
        'aciklama' => (string)$b['aciklama'], 'stok_etkisi' => '1', 'eksiye_izin' => '1', 'satir' => $g];
    $ic = ['depolar' => sebo_sg_depo_adlar($pdo), 'tutar' => $tutar];
    // Düzeltme: bizdeki numara ve SEBO'nun tutmadığı alanlar (vade, ödeme şekli) korunur.
    if ($eski !== null) {
        if ($g['vade_tarihi'] === '' && (string)($eski['vade_tarihi'] ?? '') >= $tarih) $g['vade_tarihi'] = (string)$eski['vade_tarihi'];
        $g['odeme_sekli'] = (string)($eski['odeme_sekli'] ?? '');
        if (trim((string)($eski['fatura_no'] ?? '')) !== '') $no = (string)$eski['fatura_no'];
    }
    // SEBO'da aynı belge no iki faturada olabiliyor: ikincisine kayıt kimliği eklenir.
    // Yeni sürümün yerini aldığı eski kayıt ($eski) sayılmaz: o, yenisi yazılmadan önce iptal edilir.
    $ayni = fatura_mukerrer_bul($pdo, (string)fatura_tur_bilgi($tur)['sinif'], (int)$cari['id'], $no);
    if ($ayni !== null && (int)$ayni['id'] !== (int)($eski['id'] ?? 0)) $no .= '-' . (int)$b['sebo_ref'];
    if (fatura_tur_bilgi($tur)['duzenleyen'] === 'biz') $ic['fatura_no'] = $no; else $g['fatura_no'] = $no;
    return [$g, $ic];
}

/** Bizdeki faturadan SEBO yükü ($koru: bkz. sebo_sg_koru). @throws InvalidArgumentException faturanın neden yazılamadığı */
function sebo_ab_yuk(PDO $pdo, string $m, array $f, string $kul): array
{
    $ne = SEBO_STOK_FIS[$m]['ad'];
    if ((string)$f['para_birimi'] !== 'TRY') throw new InvalidArgumentException('SEBO faturası yalnız TL tutar.');
    foreach (['tevkifat_tutar' => 'tevkifatlı', 'stopaj_tutar' => 'stopajlı', 'bagkur_tutar' => 'Bağ-Kur kesintili'] as $k => $ad) {
        if (cari_kurus($f[$k] ?? 0) !== 0) throw new InvalidArgumentException("$ad fatura SEBO'ya yazılamaz.");
    }
    $satirlar = sebo_ab_satirlar($pdo, (int)$f['id']);
    if (!$satirlar) throw new InvalidArgumentException('faturanın satırı yok.');
    $cari = sebo_sg_sebo_ref($pdo, 'cari', (int)$f['cari_id'], 'cari (' . $f['cari_unvan'] . ')');
    $sube = sebo_sg_sebo_ref($pdo, 'sube', sebo_sg_depo_id($pdo, (string)$f['depo']), 'depo (' . $f['depo'] . ')');
    $ayna = sebo_alis_tur(SEBO_STOK_FIS[$m]['tur'])['baslik'];
    $st = $pdo->prepare("SELECT depo_ref FROM $ayna WHERE depo_ref > 0 ORDER BY CASE WHEN sube_ref = ? THEN 0 ELSE 1 END, sebo_ref DESC LIMIT 1");
    $st->execute([$sube]);
    $depoRef = (int)$st->fetchColumn();
    if ($depoRef <= 0) throw new InvalidArgumentException("SEBO deposu bilinmiyor; SEBO'da en az bir $ne olmalı.");
    $p = static fn(int $kurus): string => number_format($kurus / 100, 4, '.', '');
    $o = []; $T = ['brut' => 0, 'ara' => 0, 'kdv' => 0];
    foreach ($satirlar as $i => $s) {
        $no = $i + 1;
        if ($s['kart_id'] === null) throw new InvalidArgumentException("satır $no: stok kartı yok (\"" . $s['urun_adi'] . '"); SEBO faturasının her satırı stok kartıdır.');
        // SEBO faturası stoğu kendisi oynatır: bizde stoğa işlemeyen (ve irsaliyesinden de gelmeyen) satır iki tarafta farklı stok verirdi.
        if ((int)$s['stoklu'] !== 1 && !sebo_ab_irsaliyeden($pdo, $s['kaynak_satir_id'])) throw new InvalidArgumentException("satır $no stoğa işlenmemiş; SEBO faturası stoğu da işler.");
        [$birim, $miktar] = sebo_sg_satir_miktar(['ana_birim' => (string)$s['ana_birim'], 'milli' => stok_milli($s['miktar'])], $no);
        if ((string)$s['birim'] !== (string)$s['ana_birim']) throw new InvalidArgumentException("satır $no: birim kartın ana birimi olmalı.");
        if ($s['birim_fiyat'] === null) throw new InvalidArgumentException("satır $no: fiyatı yok.");
        $net = cari_kurus($s['tutar'] ?? 0); $kdv = cari_kurus($s['kdv_tutar'] ?? 0); $brut = max($net, cari_kurus($s['brut_tutar'] ?? 0));
        $T['brut'] += $brut; $T['ara'] += $net; $T['kdv'] += $kdv;
        $o[] = ['satir_no' => $no, 'stok_ref' => sebo_sg_sebo_ref($pdo, 'stok', (int)$s['kart_id'], 'stok kartı (' . $s['urun_adi'] . ')'), 'birim_ref' => $birim, 'miktar' => $miktar,
            'fiyat' => number_format((float)$s['birim_fiyat'], 4, '.', ''), 'indirim_orani1' => number_format((int)$s['iskonto_bp'] / 100, 2, '.', ''), 'indirim_tutari1' => $p($brut - $net),
            'kdv_orani' => (int)($s['kdv_orani'] ?? 0), 'kdv_tutari' => $p($kdv), 'burut_tutar' => $p($brut), 'net_tutar' => $p($net + $kdv),
            'parti_no' => sebo_sg_kes($s['lot'] ?? '', 15), 'aciklama' => sebo_sg_kes($s['aciklama'] ?? '', 60)];
    }
    $a = sebo_gonderim_ayar($pdo);
    return ['islem' => 'ekle', 'hedef_ref' => -(int)$f['id'], 'user_name' => $kul, 'user_act' => $a['user_act'], 'belge_kapsam' => $a['belge_kapsam'],
        'fis' => ['tarih' => substr((string)$f['tarih'], 0, 10), 'cari_ref' => $cari, 'depo_ref' => $depoRef, 'sube_ref' => $sube, 'irsaliye_no' => '', 'aciklama' => sebo_sg_kes($f['aciklama'] ?? '', 100),
            'burut_toplam' => $p($T['brut']), 'indirim_toplami' => $p($T['brut'] - $T['ara']), 'ara_toplam' => $p($T['ara']), 'kdv_toplami' => $p($T['kdv']), 'fatura_toplami' => $p($T['ara'] + $T['kdv'])],
        'satirlar' => $o];
}
