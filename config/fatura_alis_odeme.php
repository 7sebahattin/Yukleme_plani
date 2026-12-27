<?php
// =========================================================
// config/fatura_alis_odeme.php — v753: alış faturasının ödemeleri (Nakit / Pos / Banka, Diğer Ödemeler, Toplam Ödeme, Kalan). Hiçbir tabloya yazmaz.
//   Belge Ödemesi  = faturanın kendi içinde alınan ödeme (ayna: ilk_tahsilat + tahsil_kasa_ref / tahsil_pos_ref).
//   Diğer Ödemeler = bu faturaya bağlanmış cari hareketleri (sebo_cari_hareketleri.ilgi_bt = 'AF', ilgi_ref = fatura; ajan 1.32.0).
//   Toplam Ödeme   = Belge Ödemesi + Diğer Ödemeler · Kalan = Ödenecek Toplam − Toplam Ödeme.
// Bağ alanları henüz okunmadıysa ya da bağlı ödeme TL değilse tutar NULL'dır (ekranda boş): eksik ödemeyle Kalan uydurulmaz.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_sema.php';

/** Ödemenin türü kasanın ya da hareket tipinin adından anlaşılır (tanımda ayrı tür alanı bilinmiyor). Kasa fişi olmayan ödemenin türü boştur. */
function fao_tur(string $kasa, string $tip): string
{
    $x = strtr(mb_strtoupper($kasa . ' ' . $tip, 'UTF-8'), ['İ' => 'I']);
    if (preg_match('/\bPOS\b|KREDI KART/u', $x)) return 'pos';
    return preg_match('/BANKA|HAVALE|\bEFT\b/u', $x) ? 'banka' : 'nakit';
}

/** Köprü ödemelerin fatura bağını okumuş mu? */
function fao_okundu(PDO $pdo): bool
{
    if (!sebo_cari_hareket_hazir($pdo) || !sebo_cari_ilgi_hazir($pdo)) return false;
    try { return (bool)$pdo->query('SELECT 1 FROM sebo_cari_hareketleri WHERE ilgi_ref IS NOT NULL LIMIT 1')->fetchColumn(); } catch (PDOException $e) { return false; }
}

/**
 * Ayna başlıklarına bağlı ödemeleri ekler: $h['_odeme'] = null (okunmadı) | [nakit, pos, banka, diger (hepsi kuruş; diger = üçü + türü bilinmeyen), dov: TL olmayan ödeme var mı].
 * Faturanın kendi hareketi (belge tipi AF / SF) sayılmaz: o tutar zaten Belge Ödemesi'dir. İade faturasında ödeme ters yöndedir; satışta tahsilat alacak yönündedir (fik('yon')).
 */
function fao_ekle(PDO $pdo, array $basliklar): array
{
    $ref = array_values(array_unique(array_filter(array_map(static fn(array $h): int => (int)($h['sebo_ref'] ?? 0), $basliklar))));
    $okundu = $ref !== [] && fao_okundu($pdo);
    $kasa = $okundu && sebo_kasa_hazir($pdo);
    $satir = []; $kasaAd = [];
    foreach ($okundu ? array_chunk($ref, 500) : [] as $g) {
        $st = $pdo->prepare('SELECT c.ilgi_ref, c.belge_tipi, c.borc, c.alacak, c.dov_kodu, ' . ($kasa ? 'k.belge_tipi AS k_tip, k.kasa_adi, k.hareket_tipi_adi FROM sebo_cari_hareketleri c LEFT JOIN sebo_kasa_hareketleri k ON c.belge_tipi = \'KF\' AND k.sebo_ref = c.belge_ref'
            : "NULL AS k_tip, NULL AS kasa_adi, NULL AS hareket_tipi_adi FROM sebo_cari_hareketleri c") . " WHERE c.ilgi_bt = '" . fik('belge_tipi') . "' AND c.belge_tipi <> '" . fik('belge_tipi') . "' AND c.ilgi_ref IN (" . implode(',', array_fill(0, count($g), '?')) . ')');
        $st->execute($g);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ((string)$r['k_tip'] !== fik('belge_tipi')) $satir[(int)$r['ilgi_ref']][] = $r;
    }
    if ($kasa && array_filter($basliklar, static fn(array $h): bool => (int)($h['tahsil_kasa_ref'] ?? 0) > 0)) {
        foreach ($pdo->query('SELECT kasa_ref, MAX(kasa_adi) AS ad FROM sebo_kasa_hareketleri WHERE kasa_ref > 0 GROUP BY kasa_ref')->fetchAll(PDO::FETCH_ASSOC) as $r) $kasaAd[(int)$r['kasa_ref']] = (string)$r['ad'];
    }
    foreach ($basliklar as &$h) {
        $r = (int)($h['sebo_ref'] ?? 0);
        $h['_odeme_kasa'] = $kasaAd[(int)($h['tahsil_kasa_ref'] ?? 0)] ?? '';
        if ($r > 0 && !$okundu) { $h['_odeme'] = null; continue; }
        $o = ['nakit' => 0, 'pos' => 0, 'banka' => 0, 'diger' => 0, 'dov' => false];
        foreach ($satir[$r] ?? [] as $x) {
            if (!in_array(trim((string)$x['dov_kodu']), ['', 'TL', 'TRY'], true)) { $o['dov'] = true; continue; }
            $t = (int)round(((float)$x['borc'] - (float)$x['alacak']) * 100) * fik('yon') * ((int)($h['iade'] ?? 0) === 1 ? -1 : 1);
            $o['diger'] += $t;
            if ($x['kasa_adi'] !== null) $o[fao_tur((string)$x['kasa_adi'], (string)$x['hareket_tipi_adi'])] += $t;
        }
        $h['_odeme'] = $o;
    }
    unset($h);
    return $basliklar;
}

/**
 * Liste ve pencere alanları (kuruş; null = henüz okunmuyor). $h: fao_ekle'den geçmiş ayna başlığı; null = yalnız bizdeki belge (ödeme yok, Kalan = ödenecek).
 * $pb: belgenin para birimi (TL dışı belgede ayna ödemesi TL olduğundan karşılaştırılmaz). İptal faturanın Kalan'ı 0'dır.
 * @return array{toplam_odeme:?int,nakit:?int,pos:?int,banka:?int,kalan:?int,diger_odeme:?int}
 */
function fao_alanlar(?array $h, ?int $odenecek, bool $iptal, string $pb = 'TRY'): array
{
    $o = $h === null ? ['nakit' => 0, 'pos' => 0, 'banka' => 0, 'diger' => 0, 'dov' => false] : ($h['_odeme'] ?? null);
    $belge = $h === null ? 0 : (int)round((float)($h['ilk_tahsilat'] ?? 0) * 100);
    if ($o === null || $o['dov'] || ($pb !== 'TRY' && ($belge !== 0 || $o['diger'] !== 0))) return ['toplam_odeme' => null, 'nakit' => null, 'pos' => null, 'banka' => null, 'kalan' => null, 'diger_odeme' => null];
    if ($belge !== 0) {
        if ((int)($h['tahsil_pos_ref'] ?? 0) > 0) $o['pos'] += $belge;
        elseif ((int)($h['tahsil_kasa_ref'] ?? 0) > 0) $o[fao_tur((string)($h['_odeme_kasa'] ?? ''), '')] += $belge;
    }
    $t = $belge + $o['diger'];
    return ['toplam_odeme' => $t, 'nakit' => $o['nakit'], 'pos' => $o['pos'], 'banka' => $o['banka'], 'kalan' => $iptal ? 0 : ($odenecek === null ? null : $odenecek - $t), 'diger_odeme' => $o['diger']];
}

/** Pencerenin sağ altı: [etiket, kuruş|null, sınıf, sıfırsa gizle]. $d: liste satırının alanları. */
function fao_kutular(array $d): array
{
    $e = fik('odeme');
    return [[$e['belge_odemesi'], (int)$d['belge_odemesi'], '', true], [$e['diger_odeme'], $d['diger_odeme'], '', $d['diger_odeme'] !== null], [$e['toplam_odeme'], $d['toplam_odeme'], '', false], [$e['kalan'], $d['kalan'], 'ft-al-t-kalan', false]];
}

/** Hiç ödenmemiş fatura "Veresiye" rozeti alır (karşı ekranla aynı). */
function fao_veresiye(array $d, bool $iptal): bool
{
    return !$iptal && $d['toplam_odeme'] === 0 && (int)$d['kalan'] > 0;
}
