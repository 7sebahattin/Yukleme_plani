<?php
// =========================================================
// config/sebo_gonderim_ortak.php — SEBO Faz 3: site VE köprü ajanı ORTAK saf kuralları (Firebird'e/MySQL'e bağlanmaz)
//   sebo_gonderim_yuk_dogrula()  gönderim yükünü SEBO kolon tipleri/uzunluklarına göre denetler + normalleştirir
//                                (site kuyruğa koymadan ÖNCE, ajan yazmadan ÖNCE — aynı fonksiyon).
//   sebo_gonderim_db_ayni()      hedef veritabanı adı karşılaştırması (gönderim kilidi; ikisi de denetler).
//   sebo_gonderim_karsilastir()  commit sonrası SEBO'dan tekrar okunan fişi yükle karşılaştırır (fark listesi).
// Ajan paketinde lib/ altında, sitede config/ altında; ikisi de yalnız bu dosyayı paylaşır.
// =========================================================
declare(strict_types=1);

/** Hedef veritabanı karşılaştırması: yalnız dosya adı (yol değil), harf duyarsız; boş asla eşit değil. */
function sebo_gonderim_db_ayni(string $a, string $b): bool
{
    $a = strtolower(basename(str_replace('\\', '/', trim($a))));
    $b = strtolower(basename(str_replace('\\', '/', trim($b))));
    return $a !== '' && $a === $b;
}

/** USER_ACT için kabul edilen değerler (SEBO CHAR(10)); hangisinin "ekleme" olduğu test kopyasında teyit edilir (ayar). */
const SEBO_YAZMA_USER_ACT_IZINLI = ['Eklendi', 'Degişti', 'Değişti', 'Kayıt', 'Yeni'];

/** Belge no kapsamı: 'sube' = aynı SUBE_REF + TRN_SUBE_REF boş olanların en büyüğü + 1 · 'tum' = tüm fişlerin en büyüğü + 1. */
const SEBO_YAZMA_BELGE_KAPSAM = ['sube', 'tum'];

/** SEBO kolon sınırları (Faz 0 §9 şeması; IHRACATPALET / IHRACATPALETDETAY). */
const SEBO_YAZMA_SINIR = [
    'parti_no' => 20, 'aciklama' => 80, 'aciklama2' => 80, 'user_name' => 10, 'user_act' => 10,
    'belge_no_azami' => 999999,          // NUMERIC(6,0)
    'adet_azami' => 999999,              // NUMERIC(6,0)
    'kg_azami' => 99999999,              // NUMERIC(12,4) tam kısmı
    'amb_dara_azami' => 99999999,        // NUMERIC(10,2)
    'detay_azami' => 200,
];

/**
 * Sitenin gönderdiği yükü (ajan tarafında) denetler ve normalleştirir. Hata → InvalidArgumentException (kalıcı; yeniden denenmez).
 * Yük: ['baslik' => [tarih, parti_no, cari_ref, palet_ref, plt_dara, aciklama, aciklama2, sube_ref, user_name, user_act],
 *       'detay' => [[cari_ref, stok_ref, ambalaj_ref, amb_dara, adet, darali, dara, safi], ...], 'belge_kapsam' => 'sube'|'tum']
 * @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>,belge_kapsam:string}
 */
function sebo_gonderim_yuk_dogrula(mixed $yuk): array
{
    if (!is_array($yuk) || !is_array($yuk['baslik'] ?? null) || !is_array($yuk['detay'] ?? null)) {
        throw new InvalidArgumentException('Gönderim yükü bozuk (başlık/detay yok).');
    }
    $b = $yuk['baslik'];
    $ref = static function (mixed $v, string $alan, bool $bos = false): ?int {
        if (($v === null || $v === '') && $bos) return null;
        if (is_int($v) || (is_string($v) && ctype_digit($v))) { $n = (int)$v; if ($n > 0 && $n <= 2147483647) return $n; }
        throw new InvalidArgumentException("Geçersiz SEBO REF ($alan).");
    };
    $sayi = static function (mixed $v, string $alan, float $azami, int $ondalik, bool $bos = false): ?string {
        if (($v === null || $v === '') && $bos) return null;
        if (!is_int($v) && !is_float($v) && !(is_string($v) && preg_match('/^-?\d{1,9}(\.\d{1,6})?$/', $v))) throw new InvalidArgumentException("Geçersiz sayı ($alan).");
        $f = (float)$v;
        if ($f < 0 || $f > $azami) throw new InvalidArgumentException("Sayı aralık dışında ($alan).");
        if (abs(round($f, $ondalik) - $f) > 1e-9) throw new InvalidArgumentException("Çok fazla ondalık hane ($alan; en çok $ondalik).");
        return number_format($f, $ondalik, '.', '');
    };
    $metin = static function (mixed $v, string $alan, int $uz): string {
        if ($v !== null && !is_string($v)) throw new InvalidArgumentException("Geçersiz metin ($alan).");
        $s = trim((string)$v);
        if (preg_match('/[\x00-\x1F\x7F]/u', $s) || !mb_check_encoding($s, 'UTF-8')) throw new InvalidArgumentException("Metinde geçersiz karakter ($alan).");
        if (mb_strlen($s) > $uz) throw new InvalidArgumentException("Metin çok uzun ($alan; en çok $uz).");
        return $s;
    };
    $tarih = (string)($b['tarih'] ?? '');
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $tarih);
    if (!$dt || $dt->format('Y-m-d') !== $tarih || (int)$dt->format('Y') < 2000) throw new InvalidArgumentException('Geçersiz tarih.');
    $userAct = $metin($b['user_act'] ?? '', 'user_act', SEBO_YAZMA_SINIR['user_act']);
    if (!in_array($userAct, SEBO_YAZMA_USER_ACT_IZINLI, true)) throw new InvalidArgumentException('USER_ACT değeri izinli listede değil.');
    $userName = $metin($b['user_name'] ?? '', 'user_name', SEBO_YAZMA_SINIR['user_name']);
    if ($userName === '') throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) boş.');
    $baslik = [
        'tarih'     => $tarih,
        'parti_no'  => $metin($b['parti_no'] ?? '', 'parti_no', SEBO_YAZMA_SINIR['parti_no']),
        'cari_ref'  => $ref($b['cari_ref'] ?? null, 'cari_ref'),
        'palet_ref' => $ref($b['palet_ref'] ?? null, 'palet_ref'),
        'plt_dara'  => $sayi($b['plt_dara'] ?? null, 'plt_dara', SEBO_YAZMA_SINIR['kg_azami'], 4),
        'aciklama'  => $metin($b['aciklama'] ?? '', 'aciklama', SEBO_YAZMA_SINIR['aciklama']),
        'aciklama2' => $metin($b['aciklama2'] ?? '', 'aciklama2', SEBO_YAZMA_SINIR['aciklama2']),
        'sube_ref'  => $ref($b['sube_ref'] ?? null, 'sube_ref'),
        'user_name' => $userName,
        'user_act'  => $userAct,
    ];
    $detay = [];
    if (!$yuk['detay'] || count($yuk['detay']) > SEBO_YAZMA_SINIR['detay_azami'] || !array_is_list($yuk['detay'])) {
        throw new InvalidArgumentException('Detay satırı yok ya da çok fazla.');
    }
    foreach ($yuk['detay'] as $i => $d) {
        if (!is_array($d)) throw new InvalidArgumentException('Detay satırı bozuk.');
        $n = $i + 1;
        $adet = $sayi($d['adet'] ?? null, "detay $n adet", SEBO_YAZMA_SINIR['adet_azami'], 0);
        $darali = $sayi($d['darali'] ?? null, "detay $n daralı", SEBO_YAZMA_SINIR['kg_azami'], 4);
        $dara = $sayi($d['dara'] ?? null, "detay $n dara", SEBO_YAZMA_SINIR['kg_azami'], 4);
        $safi = $sayi($d['safi'] ?? null, "detay $n safi", SEBO_YAZMA_SINIR['kg_azami'], 4);
        if ((int)$adet <= 0 || (float)$darali <= 0 || (float)$safi <= 0) throw new InvalidArgumentException("Detay $n: adet, daralı ve safi sıfırdan büyük olmalı.");
        if (abs((float)$darali - (float)$dara - (float)$safi) > 0.00005) throw new InvalidArgumentException("Detay $n: safi = daralı − dara tutmuyor.");
        $detay[] = [
            'cari_ref'    => $ref($d['cari_ref'] ?? null, "detay $n cari_ref"),
            'stok_ref'    => $ref($d['stok_ref'] ?? null, "detay $n stok_ref"),
            'ambalaj_ref' => $ref($d['ambalaj_ref'] ?? null, "detay $n ambalaj_ref"),
            'amb_dara'    => $sayi($d['amb_dara'] ?? null, "detay $n amb_dara", SEBO_YAZMA_SINIR['amb_dara_azami'], 2),
            'adet' => $adet, 'darali' => $darali, 'dara' => $dara, 'safi' => $safi,
        ];
    }
    $kapsam = (string)($yuk['belge_kapsam'] ?? 'sube');
    if (!in_array($kapsam, SEBO_YAZMA_BELGE_KAPSAM, true)) throw new InvalidArgumentException('Geçersiz belge no kapsamı.');
    return ['baslik' => $baslik, 'detay' => $detay, 'belge_kapsam' => $kapsam];
}

/**
 * SEBO'dan tekrar okunan fişi (başlık satırı + detay satırları; SeboPdoOkuyucu::paletBasliklarRef / paletDetaylar biçimi,
 * BÜYÜK harfli kolonlar) normalleştirilmiş yükle karşılaştırır. Sayılar sayısal, metinler kırpılarak karşılaştırılır;
 * detay sırası REF sırasıdır (ekleme sırası). @return list<string> farklar (boş = eşit)
 */
function sebo_gonderim_karsilastir(array $yuk, ?array $baslik, array $detaylar, ?int $belgeNo = null): array
{
    if ($baslik === null) return ['SEBO\'da başlık bulunamadı'];
    $f = [];
    $esit = static function (mixed $g, mixed $b): bool {
        if ($g === null || $b === null) return $g === $b || (trim((string)$g) === '' && trim((string)$b) === '');
        if (is_numeric($g) && is_numeric($b)) return abs((float)$g - (float)$b) < 0.00005;
        return trim((string)$g) === trim((string)$b);
    };
    $harita = ['tarih' => 'TARIH', 'parti_no' => 'PARTI_NO', 'cari_ref' => 'CARI_REF', 'palet_ref' => 'PALET_REF', 'plt_dara' => 'PLT_DARA',
               'aciklama' => 'ACIKLAMA', 'aciklama2' => 'ACIKLAMA2', 'sube_ref' => 'SUBE_REF', 'user_name' => 'USER_NAME'];
    foreach ($harita as $k => $kol) {
        $g = $baslik[$kol] ?? null;
        if ($k === 'tarih' && is_string($g)) $g = substr($g, 0, 10);
        if (!$esit($g, $yuk['baslik'][$k] ?? null)) $f[] = "başlık $kol: beklenen «" . (string)($yuk['baslik'][$k] ?? '') . '», SEBO «' . (string)$g . '»';
    }
    if ($belgeNo !== null && !$esit($baslik['BELGE_NO'] ?? null, $belgeNo)) $f[] = 'başlık BELGE_NO: beklenen ' . $belgeNo . ', SEBO ' . (string)($baslik['BELGE_NO'] ?? '');
    usort($detaylar, static fn(array $a, array $b): int => (int)($a['REF'] ?? 0) <=> (int)($b['REF'] ?? 0));
    if (count($detaylar) !== count($yuk['detay'])) $f[] = 'detay sayısı: beklenen ' . count($yuk['detay']) . ', SEBO ' . count($detaylar);
    $dh = ['cari_ref' => 'CARI_REF', 'stok_ref' => 'STOK_REF', 'ambalaj_ref' => 'AMBALAJ_REF', 'amb_dara' => 'AMB_DARA',
           'adet' => 'ADET', 'darali' => 'DARALI', 'dara' => 'DARA', 'safi' => 'SAFI'];
    foreach ($yuk['detay'] as $i => $d) {
        $s = $detaylar[$i] ?? null;
        if ($s === null) break;
        foreach ($dh as $k => $kol) {
            if (!$esit($s[$kol] ?? null, $d[$k] ?? null)) $f[] = 'detay ' . ($i + 1) . " $kol: beklenen " . (string)($d[$k] ?? '') . ', SEBO ' . (string)($s[$kol] ?? '');
        }
    }
    return array_slice($f, 0, 20);
}
