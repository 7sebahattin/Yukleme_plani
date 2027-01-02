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

// ---------------------------------------------------------------------------
// Araç yükleme gönderimi (IHRACATYUKLEME + IHRACATYUKLEMEDETAY) — site ve ajan ORTAK kuralları
// ---------------------------------------------------------------------------

/** SEBO kolon sınırları (IHRACATYUKLEME / IHRACATYUKLEMEDETAY; kg alanları NUMERIC(12,0) = TAM sayı, daralar NUMERIC(6,4)). */
const SEBO_YUKLEME_SINIR = [
    'parti_no' => 15, 'plaka' => 20, 'dorse' => 20, 'sofor' => 20, 'aciklama' => 100, 'aciklama2' => 100,
    'kg_azami' => 99999999,              // satır daralı (tam kg)
    'dara_azami' => 99.9999,             // PLT_DARA / AMB_DARA NUMERIC(6,4)
    'adet_azami' => 999999,              // NUMERIC(6,0)
    'detay_azami' => 200,                // SEBO'da en çok 26 satır görüldü; SATIR_NO SMALLINT
    'toplam_azami' => 999999,            // başlık PALET / ADET NUMERIC(6,0)
];

/**
 * Yükleme satırı darası — SEBO kuralı (gerçek kopyada palet fişine bağlı 6007 satırın tamamı): yuvarla(adet × ambalaj darası + palet darası),
 * .5 YUKARI (48 / 48 örnek). Kayan nokta YOK: daralar 4 haneli ondalık metinden on-binde birlik tam sayıya çevrilir.
 */
function sebo_yukleme_dara(int $adet, string $ambDara, string $pltDara): int
{
    $on4 = static function (string $s): int {
        if (!preg_match('/^(\d{1,2})(?:\.(\d{1,4}))?$/', $s, $m)) throw new InvalidArgumentException('Dara biçimi geçersiz.');
        return (int)$m[1] * 10000 + (int)str_pad($m[2] ?? '', 4, '0');
    };
    $t = $adet * $on4($ambDara) + $on4($pltDara);
    return intdiv($t + 5000, 10000);
}

/** PLT_DARA / AMB_DARA (NUMERIC(6,4)) → '12.3400' biçimi. */
function sebo_yukleme_dara_metni(mixed $v, string $alan): string
{
    if (!is_int($v) && !is_float($v) && !(is_string($v) && preg_match('/^\d{1,2}(\.\d{1,6})?$/', $v))) throw new InvalidArgumentException("Geçersiz dara ($alan).");
    $s = is_string($v) ? $v : number_format((float)$v, 6, '.', '');
    if ((float)$s < 0 || (float)$s > SEBO_YUKLEME_SINIR['dara_azami']) throw new InvalidArgumentException("Dara aralık dışında ($alan; en çok 99,9999).");
    [$t, $o] = array_pad(explode('.', $s), 2, '');
    if (strlen(rtrim($o, '0')) > 4) throw new InvalidArgumentException("Dara en çok 4 ondalık hane ($alan).");
    return (int)$t . '.' . str_pad(substr(rtrim($o, '0'), 0, 4), 4, '0');
}

/** Palet fişsiz yükleme satırı (PALETFISI_REF = 0): yükteki alan → SEBO kolonu. */
const SEBO_FISSIZ_ALANLAR = ['satir_no' => 'SATIR_NO', 'stok_ref' => 'STOK_REF', 'ambalaj_ref' => 'AMBALAJ_REF', 'palet_ref' => 'PALET_REF', 'adet' => 'ADET', 'darali' => 'DARALI',
    'dara' => 'DARA', 'plt_dara' => 'PLT_DARA', 'amb_dara' => 'AMB_DARA', 'safi' => 'SAFI', 'aciklama' => 'ACIKLAMA'];
const SEBO_FISSIZ_ACIKLAMA = 60;

/**
 * Palet fişsiz satırın yazılacak değerleri. SEBO kuralı: ürün şart, adet > 0, safi ≥ 0; ambalaj / palet boş olabilir; DARA serbesttir (elle yazılır,
 * formülle tutması beklenmez); SAFI = DARALI − DARA. satir_no 0 = yazıcı sıradakini verir. @return array<string,int|string>
 */
function sebo_fissiz_satir_dogrula(mixed $d, string $ad): array
{
    if (!is_array($d)) throw new InvalidArgumentException("$ad: palet fişsiz satır bozuk.");
    $tam = static function (string $k, int $enAz, int $azami, string $etiket) use ($d, $ad): int {
        $v = $d[$k] ?? null;
        if (!is_int($v) || $v < $enAz || $v > $azami) throw new InvalidArgumentException("$ad: $etiket geçersiz (tam sayı, en az $enAz).");
        return $v;
    };
    $a = $d['aciklama'] ?? '';
    if (!is_string($a) || !mb_check_encoding($a, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/u', $a)) throw new InvalidArgumentException("$ad: açıklama geçersiz.");
    if (mb_strlen($a = trim($a)) > SEBO_FISSIZ_ACIKLAMA) throw new InvalidArgumentException("$ad: açıklama en çok " . SEBO_FISSIZ_ACIKLAMA . ' karakter olabilir.');
    $o = [
        'satir_no' => $tam('satir_no', 0, 32767, 'palet no'), 'stok_ref' => $tam('stok_ref', 1, 2147483647, 'ürün'),
        'ambalaj_ref' => $tam('ambalaj_ref', 0, 2147483647, 'kasa cinsi'), 'palet_ref' => $tam('palet_ref', 0, 2147483647, 'palet tipi'),
        'adet' => $tam('adet', 1, SEBO_YUKLEME_SINIR['adet_azami'], 'kasa adeti'), 'darali' => $tam('darali', 1, SEBO_YUKLEME_SINIR['kg_azami'], 'brüt kg'),
        'dara' => $tam('dara', 0, SEBO_YUKLEME_SINIR['kg_azami'], 'dara kg'),
        'plt_dara' => sebo_yukleme_dara_metni($d['plt_dara'] ?? null, "$ad palet darası"), 'amb_dara' => sebo_yukleme_dara_metni($d['amb_dara'] ?? null, "$ad kasa darası"),
    ];
    $o['safi'] = $o['darali'] - $o['dara'];
    if ($o['safi'] < 0) throw new InvalidArgumentException("$ad: dara brüt ağırlıktan büyük olamaz.");
    return $o + ['aciklama' => $a];
}

/** İki satır SEBO'da aynı mı? (NULL = 0 = boş; sayılar 4 haneye kadar) */
function sebo_fissiz_ayni(array $a, array $b, bool $satirNo = true): bool
{
    foreach (SEBO_FISSIZ_ALANLAR as $k => $_) {
        if ($k === 'satir_no' && !$satirNo) continue;
        $x = trim((string)($a[$k] ?? '')); $y = trim((string)($b[$k] ?? ''));
        if ($k === 'aciklama' ? $x !== $y : abs((float)$x - (float)$y) > 0.00005) return false;
    }
    return true;
}

/** SEBO satırı (BÜYÜK harfli kolonlar) → yük alanları. @return array<string,mixed> */
function sebo_fissiz_oku(array $s): array
{
    return array_map(static fn(string $kol): mixed => $s[$kol] ?? null, SEBO_FISSIZ_ALANLAR);
}

/** Yükte palet fişsiz satır var mı? (yalnız ajan 1.35.0 ve üstü yazabilir) */
function sebo_yuk_fissiz_mi(mixed $yuk): bool
{
    return is_array($yuk) && (!empty($yuk['fissiz']) || array_filter((array)($yuk['detay'] ?? []), static fn(mixed $d): bool => is_array($d) && !empty($d['fissiz'])) !== []);
}

/**
 * Araç yükleme yükünü denetler + normalleştirir; satır dara/safi ve başlık toplamlarını SEBO kuralıyla HESAPLAR (yük bunları
 * taşıyorsa hesaplananla aynı olmalı). Hata → InvalidArgumentException (kalıcı).
 * Yük: ['baslik' => [tarih, parti_no, cari_ref, nakliyatci_ref (boş = 0), plaka, dorse, sofor, aciklama, aciklama2, depo_ref, sube_ref, user_name, user_act],
 *       'detay' => [[paletfisi_ref, stok_ref, ambalaj_ref, palet_ref, adet, darali, plt_dara, amb_dara], ...], 'belge_kapsam' => 'sube'|'tum']
 * @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>,toplam:array<string,int>,belge_kapsam:string}
 */
function sebo_yukleme_yuk_dogrula(mixed $yuk): array
{
    if (!is_array($yuk) || !is_array($yuk['baslik'] ?? null) || !is_array($yuk['detay'] ?? null)) {
        throw new InvalidArgumentException('Yükleme yükü bozuk (başlık/detay yok).');
    }
    $b = $yuk['baslik'];
    $ref = static function (mixed $v, string $alan, bool $sifirOlur = false): int {
        if ($sifirOlur && ($v === null || $v === '' || $v === 0 || $v === '0')) return 0;
        if (is_int($v) || (is_string($v) && ctype_digit($v))) { $n = (int)$v; if ($n > 0 && $n <= 2147483647) return $n; }
        throw new InvalidArgumentException("Geçersiz SEBO REF ($alan).");
    };
    $tam = static function (mixed $v, string $alan, int $azami): int {
        if (is_string($v) && preg_match('/^\d{1,9}(\.0{1,6})?$/', $v)) $v = (int)$v;
        if (is_float($v) && floor($v) === $v) $v = (int)$v;
        if (!is_int($v) || $v < 0 || $v > $azami) throw new InvalidArgumentException("Geçersiz tam sayı ($alan; 0–$azami).");
        return $v;
    };
    $dara = sebo_yukleme_dara_metni(...);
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
        'tarih' => $tarih,
        'parti_no' => $metin($b['parti_no'] ?? '', 'parti_no', SEBO_YUKLEME_SINIR['parti_no']),
        'cari_ref' => $ref($b['cari_ref'] ?? null, 'cari_ref'),
        'nakliyatci_ref' => $ref($b['nakliyatci_ref'] ?? null, 'nakliyatci_ref', true),
        'plaka' => $metin($b['plaka'] ?? '', 'plaka', SEBO_YUKLEME_SINIR['plaka']),
        'dorse' => $metin($b['dorse'] ?? '', 'dorse', SEBO_YUKLEME_SINIR['dorse']),
        'sofor' => $metin($b['sofor'] ?? '', 'sofor', SEBO_YUKLEME_SINIR['sofor']),
        'aciklama' => $metin($b['aciklama'] ?? '', 'aciklama', SEBO_YUKLEME_SINIR['aciklama']),
        'aciklama2' => $metin($b['aciklama2'] ?? '', 'aciklama2', SEBO_YUKLEME_SINIR['aciklama2']),
        'depo_ref' => $ref($b['depo_ref'] ?? null, 'depo_ref'),
        'sube_ref' => $ref($b['sube_ref'] ?? null, 'sube_ref'),
        'user_name' => $userName,
        'user_act' => $userAct,
    ];
    if ($baslik['parti_no'] === '') throw new InvalidArgumentException('Parti no boş.');
    if ($baslik['plaka'] === '') throw new InvalidArgumentException('Plaka boş.');
    if (!$yuk['detay'] || !array_is_list($yuk['detay']) || count($yuk['detay']) > SEBO_YUKLEME_SINIR['detay_azami']) {
        throw new InvalidArgumentException('Yükleme satırı (palet fişi) yok ya da çok fazla.');
    }
    $detay = []; $gorulen = [];
    $top = ['palet' => 0, 'adet' => 0, 'darali' => 0, 'dara' => 0, 'safi' => 0];
    foreach ($yuk['detay'] as $i => $d) {
        if (!is_array($d)) throw new InvalidArgumentException('Yükleme satırı bozuk.');
        $n = $i + 1;
        if (!empty($d['fissiz'])) {   // v762 / ajan 1.35.0: palet fişsiz satır (SEBO'da PALETFISI_REF = 0)
            $d = ['fissiz' => 1, 'paletfisi_ref' => 0] + sebo_fissiz_satir_dogrula(['satir_no' => $n] + $d, "satır $n");
            $detay[] = $d;
            $top['palet']++;
            foreach (['adet', 'darali', 'dara', 'safi'] as $k) $top[$k] += $d[$k];
            continue;
        }
        $pf = $ref($d['paletfisi_ref'] ?? null, "satır $n palet fişi");
        if (isset($gorulen[$pf])) throw new InvalidArgumentException("Satır $n: aynı palet fişi (REF $pf) iki kez.");
        $gorulen[$pf] = true;
        $adet = $tam($d['adet'] ?? null, "satır $n adet", SEBO_YUKLEME_SINIR['adet_azami']);
        $darali = $tam($d['darali'] ?? null, "satır $n daralı (tam kg)", SEBO_YUKLEME_SINIR['kg_azami']);
        $plt = $dara($d['plt_dara'] ?? null, "satır $n palet darası");
        $amb = $dara($d['amb_dara'] ?? null, "satır $n ambalaj darası");
        $satDara = sebo_yukleme_dara($adet, $amb, $plt);
        $safi = $darali - $satDara;
        if ($adet <= 0 || $darali <= 0 || $safi <= 0) throw new InvalidArgumentException("Satır $n: adet, daralı ve safi sıfırdan büyük olmalı.");
        if (array_key_exists('dara', $d) && $d['dara'] !== null && (int)$d['dara'] !== $satDara) throw new InvalidArgumentException("Satır $n: dara SEBO kuralıyla ($satDara) tutmuyor.");
        if (array_key_exists('safi', $d) && $d['safi'] !== null && (int)$d['safi'] !== $safi) throw new InvalidArgumentException("Satır $n: safi SEBO kuralıyla ($safi) tutmuyor.");
        $detay[] = [
            'satir_no' => $n, 'paletfisi_ref' => $pf,
            'stok_ref' => $ref($d['stok_ref'] ?? null, "satır $n stok_ref"), 'ambalaj_ref' => $ref($d['ambalaj_ref'] ?? null, "satır $n ambalaj_ref"),
            'palet_ref' => $ref($d['palet_ref'] ?? null, "satır $n palet_ref"),
            'adet' => $adet, 'darali' => $darali, 'dara' => $satDara, 'plt_dara' => $plt, 'amb_dara' => $amb, 'safi' => $safi,
        ];
        $top['palet']++; $top['adet'] += $adet; $top['darali'] += $darali; $top['dara'] += $satDara; $top['safi'] += $safi;
    }
    if ($top['adet'] > SEBO_YUKLEME_SINIR['toplam_azami']) throw new InvalidArgumentException('Toplam adet SEBO sınırını (999999) aşıyor.');
    $kapsam = (string)($yuk['belge_kapsam'] ?? 'sube');
    if (!in_array($kapsam, SEBO_YAZMA_BELGE_KAPSAM, true)) throw new InvalidArgumentException('Geçersiz belge no kapsamı.');
    return ['baslik' => $baslik, 'detay' => $detay, 'toplam' => $top, 'belge_kapsam' => $kapsam];
}

/**
 * Commit sonrası SEBO'dan tekrar okunan yüklemeyi (SeboYuklemeKaynagi biçimi, BÜYÜK harfli kolonlar) yükle karşılaştırır.
 * $paletlar verilirse (SeboPaletKaynagi::paletBasliklarRef) her palet fişinin YUKLEME_REF'i bu yüklemeyi göstermeli
 * (SEBO tetikleyicisi yuklemedenpaletisaretle işaretler). @return list<string> farklar (boş = eşit)
 */
function sebo_yukleme_karsilastir(array $yuk, ?array $baslik, array $detaylar, ?int $belgeNo = null, ?array $paletlar = null): array
{
    if ($baslik === null) return ['SEBO\'da yükleme başlığı bulunamadı'];
    $f = [];
    $esit = static function (mixed $g, mixed $b): bool {
        $g = trim((string)($g ?? '')); $b = trim((string)($b ?? ''));
        if ($g === '' && $b === '0' || $g === '0' && $b === '') return true;   // boş REF: SEBO 0 ya da NULL yazar
        if (is_numeric($g) && is_numeric($b)) return abs((float)$g - (float)$b) < 0.00005;
        return trim((string)$g) === trim((string)$b);
    };
    $yb = $yuk['baslik'] + $yuk['toplam'];
    $harita = ['tarih' => 'TARIH', 'parti_no' => 'PARTI_NO', 'cari_ref' => 'CARI_REF', 'palet' => 'PALET', 'adet' => 'ADET', 'darali' => 'DARALI',
               'dara' => 'DARA', 'safi' => 'SAFI', 'nakliyatci_ref' => 'NAKLIYATCI_REF', 'plaka' => 'PLAKA', 'dorse' => 'DORSE', 'sofor' => 'SOFOR',
               'aciklama' => 'ACIKLAMA', 'aciklama2' => 'ACIKLAMA2', 'depo_ref' => 'DEPO_REF', 'sube_ref' => 'SUBE_REF', 'user_name' => 'USER_NAME'];
    foreach ($harita as $k => $kol) {
        $g = $baslik[$kol] ?? null;
        if ($k === 'tarih' && is_string($g)) $g = substr($g, 0, 10);
        if (!$esit($g, $yb[$k] ?? null)) $f[] = "başlık $kol: beklenen «" . (string)($yb[$k] ?? '') . '», SEBO «' . (string)$g . '»';
    }
    if ($belgeNo !== null && !$esit($baslik['BELGE_NO'] ?? null, $belgeNo)) $f[] = 'başlık BELGE_NO: beklenen ' . $belgeNo . ', SEBO ' . (string)($baslik['BELGE_NO'] ?? '');
    usort($detaylar, static fn(array $a, array $b): int => [(int)($a['SATIR_NO'] ?? 0), (int)($a['REF'] ?? 0)] <=> [(int)($b['SATIR_NO'] ?? 0), (int)($b['REF'] ?? 0)]);
    if (count($detaylar) !== count($yuk['detay'])) $f[] = 'satır sayısı: beklenen ' . count($yuk['detay']) . ', SEBO ' . count($detaylar);
    $dh = ['satir_no' => 'SATIR_NO', 'paletfisi_ref' => 'PALETFISI_REF', 'stok_ref' => 'STOK_REF', 'ambalaj_ref' => 'AMBALAJ_REF', 'palet_ref' => 'PALET_REF',
           'adet' => 'ADET', 'darali' => 'DARALI', 'dara' => 'DARA', 'plt_dara' => 'PLT_DARA', 'amb_dara' => 'AMB_DARA', 'safi' => 'SAFI'];
    foreach ($yuk['detay'] as $i => $d) {
        $s = $detaylar[$i] ?? null;
        if ($s === null) break;
        foreach ($dh as $k => $kol) {
            if (!$esit($s[$kol] ?? null, $d[$k] ?? null)) $f[] = 'satır ' . ($i + 1) . " $kol: beklenen " . (string)($d[$k] ?? '') . ', SEBO ' . (string)($s[$kol] ?? '');
        }
    }
    if ($paletlar !== null) {
        $ref = (int)($baslik['REF'] ?? 0);
        $bag = [];
        foreach ($paletlar as $p) $bag[(int)($p['REF'] ?? 0)] = (int)($p['YUKLEME_REF'] ?? 0);
        foreach ($yuk['detay'] as $d) {
            $pf = (int)$d['paletfisi_ref'];
            if ($pf === 0) continue;   // palet fişsiz satır
            if (!array_key_exists($pf, $bag)) $f[] = "palet fişi REF $pf SEBO'da bulunamadı";
            elseif ($bag[$pf] !== $ref) $f[] = "palet fişi REF $pf: YUKLEME_REF beklenen $ref, SEBO " . $bag[$pf];
        }
    }
    return array_slice($f, 0, 20);
}

// ---------------------------------------------------------------------------
// Kayıt DÜZELTME (SEBO'da var olan kaydın izinli alanları) — site ve ajan ORTAK kuralları
// ---------------------------------------------------------------------------

const SEBO_KART_TANIM_ALANLAR = [   // AMBALAJTANIM ve PALETTANIM aynı yapıdadır
    'adi'         => ['metin', 60, 'ADI'],
    'agirlik'     => ['sayi', 2, 'AGIRLIK'],
    'yabanci_adi' => ['metin', 60, 'YABANCI_ADI'],
    'pasif'       => ['sayi', 0, 'PASIF'],
];

/**
 * Düzeltilebilen kayıt türleri: modül → SEBO alanları [tip, uzunluk, KOLON]. Tip: tarih · metin · ref (kart REF'i) · ref0 (boş = 0 olabilir).
 * Uzunluklar gerçek SEBO şemasından (2026-12-24 kopyası; SOFOR_NOT 20 karakterdir). Listede olmayan alan SEBO'ya yazılamaz.
 * Bilerek YOK: Belge No, Şube, Fatura / Bekleyen REF, döviz, toplamlar, şoför TC, NOTLAR (biçimli BLOB).
 * Yeni tür eklerken: buraya alanlar, SEBO_YAZMA_SQL'e `<tür>` deyimleri (kilitle · guncelle), SeboDuzeltYazici::DEYIMLER'e satır.
 */
const SEBO_DUZELTME_TANIM = [
    'yukleme_duzelt' => [
        'cari_ref'       => ['ref', 0, 'CARI_REF'],
        'tarih'          => ['tarih', 0, 'TARIH'],
        'parti_no'       => ['metin', 15, 'PARTI_NO'],
        'depo_ref'       => ['ref0', 0, 'DEPO_REF'],
        'aciklama'       => ['metin', 100, 'ACIKLAMA'],
        'aciklama2'      => ['metin', 100, 'ACIKLAMA2'],
        'nakliyatci_ref' => ['ref0', 0, 'NAKLIYATCI_REF'],
        'sofor'          => ['metin', 20, 'SOFOR'],
        'sofor_tel'      => ['metin', 20, 'SOFOR_TEL'],
        'plaka'          => ['metin', 20, 'PLAKA'],
        'dorse'          => ['metin', 20, 'DORSE'],
        'sofor_not'      => ['metin', 20, 'SOFOR_NOT'],
    ],
    // Palet fişi (v705 / ajan 1.17.0): başlık alanları; ürün satırları SEBO_PALET_DUZELT_DETAY. Yükü ve yazıcısı ayrıdır (aşağıda).
    'palet_duzelt' => [
        'tarih'     => ['tarih', 0, 'TARIH'],
        'parti_no'  => ['metin', 20, 'PARTI_NO'],
        'cari_ref'  => ['ref', 0, 'CARI_REF'],
        'palet_ref' => ['ref', 0, 'PALET_REF'],
        'plt_dara'  => ['sayi', 4, 'PLT_DARA'],
        'aciklama'  => ['metin', 80, 'ACIKLAMA'],
        'aciklama2' => ['metin', 80, 'ACIKLAMA2'],
    ],
    // Araç yüklemesine palet ekleme / çıkarma ve yükleme iptali (v709 / ajan 1.18.0): alan listesi yok; yükü sebo_yukleme_palet_yuk_dogrula.
    'yukleme_palet' => [],
    // Stok giriş fişi (v712 / ajan 1.20.0): yeni fiş (islem 'ekle', hedef_ref = −bizdeki fiş id) ve iptal; yükü sebo_stok_giris_yuk_dogrula.
    'stok_giris' => [],
    'transfer' => [],   // v714: transfer fişi (sebo_transfer_yuk_dogrula)
    'kasa' => [],       // v719 / ajan 1.23.0: kasa tahsil / tediye fişi (sebo_kasa_yuk_dogrula)
    'dovizli' => [],    // v720 / ajan 1.24.0: dövizli cari fişi (sebo_dovizli_yuk_dogrula)
    'dekont' => [],     // v720 / ajan 1.24.0: cari dekontu (sebo_dekont_yuk_dogrula)
    'alis_fatura' => [],      // ajan 1.28.0: alış / satış faturası — yük stok giriş fişiyle aynı biçimde (sebo_stok_giris_yuk_dogrula)
    'satis_fatura' => [],
    'ihracat_fatura' => [],   // ajan 1.26.0: ihracat faturası — yeni fatura, iptal (sebo_ihracat_fatura_yuk_dogrula)
    'cek' => [],        // v725 / ajan 1.25.0: çek dekontu — yeni çek, ciro, iptal (sebo_cek_yuk_dogrula)
    // Kartlar (v710 / ajan 1.19.0): var olan kartın düzeltilmesi + yeni kart (islem = 'ekle'). Yazıcı SeboKartYazici.
    'kart_cari' => [
        'unvan'         => ['metin', 60, 'UNVANI'],
        'vtck'          => ['metin', 11, 'VTCK_NO'],
        'vergi_dairesi' => ['metin', 30, 'VERGI_DAIRESI'],
        'gsm'           => ['metin', 15, 'GSM'],
        'e_posta'       => ['metin', 100, 'E_POSTA'],
        'adres1'        => ['metin', 80, 'ADRES1'],
        'adres2'        => ['metin', 80, 'ADRES2'],
        'pasif'         => ['sayi', 0, 'PASIF'],
    ],
    'kart_stok' => [
        'adi'         => ['metin', 60, 'ADI'],
        'yabanci_adi' => ['metin', 60, 'YABANCI_ADI'],
        'gtip'        => ['metin', 30, 'GTIP_NO'],
        'kdv'         => ['sayi', 0, 'KDV_ORANI'],
        'birim_ref'   => ['ref', 0, 'BIRIM_REF'],
        'pasif'       => ['sayi', 0, 'PASIF'],
    ],
    'kart_ambalaj' => SEBO_KART_TANIM_ALANLAR,
    'kart_palet'   => SEBO_KART_TANIM_ALANLAR,
];

/** Kart alanlarının kullanıcıya gösterilen adları (bizim kart ekranlarındaki adlar). */
const SEBO_KART_ETIKET = [
    'unvan' => 'Ünvan', 'vtck' => 'Vergi no / TCKN', 'vergi_dairesi' => 'Vergi dairesi', 'gsm' => 'Telefon', 'e_posta' => 'E-posta', 'adres1' => 'Adres', 'adres2' => 'Adres',
    'adi' => 'Ad', 'yabanci_adi' => 'İngilizce ad', 'gtip' => 'GTİP', 'kdv' => 'KDV oranı', 'birim_ref' => 'Ana birim', 'agirlik' => 'Birim dara', 'pasif' => 'Aktif / pasif',
];

/** SEBO'nun kartlara yazdığı USER_ACT: yeni kart · düzeltilen kart (belgelerdekinden farklı yazılır). */
const SEBO_KART_USER_ACT = ['ekle' => 'Eklendi', 'duzelt' => 'Değişti'];

/** Yeni cari kartın açılabileceği SEBO tipleri (CARITIP). */
const SEBO_KART_CARI_TIPLER = [1, 2, 3, 4, 7];

/** Palet fişinin düzeltilebilen ürün satırı alanları (IHRACATPALETDETAY). Satır ekleme / silme YOK. */
const SEBO_PALET_DUZELT_DETAY = [
    'cari_ref'    => ['ref', 0, 'CARI_REF'],
    'stok_ref'    => ['ref', 0, 'STOK_REF'],
    'ambalaj_ref' => ['ref', 0, 'AMBALAJ_REF'],
    'amb_dara'    => ['sayi', 2, 'AMB_DARA'],
    'adet'        => ['sayi', 0, 'ADET'],
    'darali'      => ['sayi', 4, 'DARALI'],
    'dara'        => ['sayi', 4, 'DARA'],
    'safi'        => ['sayi', 4, 'SAFI'],
];

/** Kullanıcıya gösterilen alan adları (Palet Fişleri ekranındaki adlar). */
const SEBO_PALET_DUZELT_ETIKET = [
    'baslik' => ['tarih' => 'Tarih', 'parti_no' => 'Parti No', 'cari_ref' => 'Firma', 'palet_ref' => 'Palet Tipi', 'plt_dara' => 'Palet Darası', 'aciklama' => 'Açıklama-1', 'aciklama2' => 'Açıklama-2'],
    'detay'  => ['cari_ref' => 'Müstahsil', 'stok_ref' => 'Ürün', 'ambalaj_ref' => 'Kasa Cinsi', 'amb_dara' => 'Kasa Darası', 'adet' => 'Kasa Adeti', 'darali' => 'Brüt KG', 'dara' => 'Dara KG', 'safi' => 'Net KG'],
];

/** SEBO'nun düzeltilen kayda yazdığı USER_ACT (gerçek veritabanındaki yazımı; ğ yerine g). */
const SEBO_DUZELTME_USER_ACT = 'Degişti';

/** Tek alan değerini tipine göre denetler + normalleştirir (metin: kırpılmış; ref0: boş → 0). Hata → InvalidArgumentException. */
function sebo_duzeltme_deger(string $alan, array $tanim, mixed $v, bool $uzunlukBak = true): string|int
{
    [$tip, $uz] = $tanim;
    if ($tip === 'ref' || $tip === 'ref0') {
        if ($v === null || $v === '' || $v === 0 || $v === '0') {
            if ($tip === 'ref0' || !$uzunlukBak) return 0;
            throw new InvalidArgumentException("Boş bırakılamaz ($alan).");
        }
        if ((is_int($v) || (is_string($v) && ctype_digit($v))) && (int)$v > 0 && (int)$v <= 2147483647) return (int)$v;
        throw new InvalidArgumentException("Geçersiz SEBO REF ($alan).");
    }
    if ($tip === 'sayi') {   // $uz = ondalık basamak (SEBO kolonunun ölçeği); sonuç sabit biçimli metin → karşılaştırma birebir
        if (($v === null || $v === '') && !$uzunlukBak) $v = '0';
        if (!(is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v))))) throw new InvalidArgumentException("Geçersiz sayı ($alan).");
        $n = round((float)$v, $uz);
        if ($uzunlukBak && ($n < 0 || $n > SEBO_YAZMA_SINIR['kg_azami'])) throw new InvalidArgumentException("Sayı sınır dışında ($alan).");
        return number_format($n == 0.0 ? 0.0 : $n, $uz, '.', '');
    }
    if ($v !== null && !is_string($v)) throw new InvalidArgumentException("Geçersiz metin ($alan).");
    $s = trim((string)$v);
    if ($tip === 'tarih') {
        $s = substr($s, 0, 10);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        if (!$dt || $dt->format('Y-m-d') !== $s || (int)$dt->format('Y') < 2000) throw new InvalidArgumentException('Geçersiz tarih.');
        return $s;
    }
    if (!mb_check_encoding($s, 'UTF-8')) throw new InvalidArgumentException("Metinde geçersiz karakter ($alan).");
    if ($uzunlukBak) {   // yeni değer; eski değer yalnız karşılaştırılır
        if (preg_match('/[\x00-\x1F\x7F]/u', $s)) throw new InvalidArgumentException("Metinde geçersiz karakter ($alan).");
        if (mb_strlen($s) > $uz) throw new InvalidArgumentException("Metin çok uzun ($alan; en çok $uz).");
    }
    return $s;
}

/**
 * Düzeltme yükü: ['hedef_ref' => int, 'belge_no' => int, 'degisen' => [alan => ['eski' => …, 'yeni' => …]], 'user_name' => …].
 * @return array{hedef_ref:int,belge_no:int,degisen:array<string,array{eski:string|int,yeni:string|int}>,user_name:string}
 */
function sebo_duzeltme_yuk_dogrula(string $modul, mixed $yuk): array
{
    $t = SEBO_DUZELTME_TANIM[$modul] ?? null;
    if ($t === null) throw new InvalidArgumentException('Bilinmeyen düzeltme türü.');
    if ($modul === 'palet_duzelt') return sebo_palet_duzelt_yuk_dogrula($yuk);
    if ($modul === 'yukleme_palet') return sebo_yukleme_palet_yuk_dogrula($yuk);
    if (in_array($modul, ['stok_giris', 'alis_fatura', 'satis_fatura'], true)) return sebo_stok_giris_yuk_dogrula($yuk);
    if ($modul === 'transfer') return sebo_transfer_yuk_dogrula($yuk);
    if ($modul === 'kasa') return sebo_kasa_yuk_dogrula($yuk);
    if ($modul === 'dovizli') return sebo_dovizli_yuk_dogrula($yuk);
    if ($modul === 'dekont') return sebo_dekont_yuk_dogrula($yuk);
    if ($modul === 'cek') return sebo_cek_yuk_dogrula($yuk);
    if ($modul === 'ihracat_fatura') return sebo_ihracat_fatura_yuk_dogrula($yuk) + (is_int($yuk['hedef_ref'] ?? null) ? ['hedef_ref' => $yuk['hedef_ref']] : []);
    if (is_array($yuk) && ($yuk['islem'] ?? '') === 'ekle') return sebo_kart_ekle_yuk_dogrula($modul, $yuk);
    if (!is_array($yuk) || !is_array($yuk['degisen'] ?? null) || !$yuk['degisen']) throw new InvalidArgumentException('Düzeltme yükü boş ya da bozuk.');
    $ref = $yuk['hedef_ref'] ?? null; $bn = $yuk['belge_no'] ?? null;
    if (!is_int($ref) || $ref <= 0 || $ref > 2147483647) throw new InvalidArgumentException('Geçersiz SEBO REF (hedef).');
    if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
    $kul = trim((string)($yuk['user_name'] ?? ''));
    if ($kul === '' || mb_strlen($kul) > SEBO_YAZMA_SINIR['user_name'] || preg_match('/[\x00-\x1F\x7F]/u', $kul)) throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) geçersiz.');
    $d = [];
    foreach ($yuk['degisen'] as $alan => $v) {
        if (!is_string($alan) || !isset($t[$alan]) || !is_array($v)) throw new InvalidArgumentException('Bu alan SEBO\'da düzeltilemez: ' . mb_substr((string)$alan, 0, 40) . '.');
        $e = sebo_duzeltme_deger($alan, $t[$alan], $v['eski'] ?? null, false);
        $y = sebo_duzeltme_deger($alan, $t[$alan], $v['yeni'] ?? null);
        if ($e !== $y) $d[$alan] = ['eski' => $e, 'yeni' => $y];
    }
    if (!$d) throw new InvalidArgumentException('Değişen alan yok.');
    return ['hedef_ref' => $ref, 'belge_no' => $bn, 'degisen' => $d, 'user_name' => $kul];
}

/**
 * SEBO satırındaki alanlar yükün 'eski' ya da 'yeni' değerleriyle aynı mı? @param array<string,mixed> $satir BÜYÜK harfli kolonlar
 * @return list<string> farklı alanlar (boş = hepsi aynı)
 */
function sebo_duzeltme_farklar(string $modul, array $yuk, array $satir, string $yan): array
{
    $f = [];
    foreach ($yuk['degisen'] as $alan => $v) {
        $t = SEBO_DUZELTME_TANIM[$modul][$alan];
        try { $g = sebo_duzeltme_deger($alan, $t, $satir[$t[2]] ?? null, false); } catch (InvalidArgumentException) { $g = null; }
        if ($g !== $v[$yan]) $f[] = $alan;
    }
    return $f;
}

/** SEBO kart türü (kart_cari → cari) ya da null. */
function sebo_kart_modul_tur(string $modul): ?string
{
    return str_starts_with($modul, 'kart_') && isset(SEBO_DUZELTME_TANIM[$modul]) ? substr($modul, 5) : null;
}

/**
 * Yeni kart yükü. hedef_ref = -(bizdeki kart id): SEBO REF'i henüz yoktur, yazıcı ayırır. degisen = kartın TÜM alanları (eski boş).
 * tip yalnız caride kullanılır (CARITIP).
 * @return array{islem:string,hedef_ref:int,yerel_id:int,belge_no:int,tip:int,user_name:string,degisen:array<string,array{eski:string|int,yeni:string|int}>}
 */
function sebo_kart_ekle_yuk_dogrula(string $modul, array $yuk): array
{
    $tur = sebo_kart_modul_tur($modul);
    if ($tur === null) throw new InvalidArgumentException('Bu türde yeni kart açılamaz.');
    $yid = $yuk['yerel_id'] ?? null;
    if (!is_int($yid) || $yid <= 0 || ($yuk['hedef_ref'] ?? null) !== -$yid) throw new InvalidArgumentException('Yeni kartın kimliği geçersiz.');
    $tip = $yuk['tip'] ?? 0;
    if ($tur === 'cari' ? !in_array($tip, SEBO_KART_CARI_TIPLER, true) : $tip !== 0) throw new InvalidArgumentException('Cari tipinin SEBO karşılığı yok.');
    $kul = trim((string)($yuk['user_name'] ?? ''));
    if ($kul === '' || mb_strlen($kul) > SEBO_YAZMA_SINIR['user_name'] || preg_match('/[\x00-\x1F\x7F]/u', $kul)) throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) geçersiz.');
    $g = is_array($yuk['degisen'] ?? null) ? $yuk['degisen'] : [];
    if (array_diff_key($g, SEBO_DUZELTME_TANIM[$modul])) throw new InvalidArgumentException('Kartta bilinmeyen alan var.');
    $d = [];
    foreach (SEBO_DUZELTME_TANIM[$modul] as $alan => $t) {
        $d[$alan] = ['eski' => sebo_duzeltme_deger($alan, $t, null, false), 'yeni' => sebo_duzeltme_deger($alan, $t, $g[$alan]['yeni'] ?? null)];
    }
    if ($d[$tur === 'cari' ? 'unvan' : 'adi']['yeni'] === '') throw new InvalidArgumentException('Kart adı boş olamaz.');
    return ['islem' => 'ekle', 'hedef_ref' => -$yid, 'yerel_id' => $yid, 'belge_no' => 1, 'tip' => $tip, 'user_name' => $kul, 'degisen' => $d];
}

/** Kişi / firma ayırt etmeyen numaralar (aynı numara çok kartta olabilir): 11111111111, yurt dışı 2222222222 … */
function sebo_kart_vtck_ortak(string $no): bool
{
    return $no === '' || preg_match('/^(\d)\1+$/', $no) === 1;
}

/**
 * Araç yüklemesinin palet değişikliği / iptali. cikan = yüklemeden çıkan palet fişi REF'leri; eklenen = yeni yükleme satırları
 * (sebo_yukleme_yuk_dogrula ile AYNI satır kuralı; satir_no'yu yazıcı verir). degisen yalnız ortak kuyruk kodu için boş durur.
 * @return array{islem:string,hedef_ref:int,belge_no:int,user_name:string,cikan:list<int>,eklenen:list<array<string,mixed>>,degisen:array<never>}
 */
function sebo_yukleme_palet_yuk_dogrula(mixed $yuk): array
{
    $islem = is_array($yuk) ? ($yuk['islem'] ?? '') : '';
    if (!in_array($islem, ['degistir', 'iptal'], true)) throw new InvalidArgumentException('Yükleme değişikliği yükü boş ya da bozuk.');
    $ref = $yuk['hedef_ref'] ?? null; $bn = $yuk['belge_no'] ?? null;
    if (!is_int($ref) || $ref <= 0 || $ref > 2147483647) throw new InvalidArgumentException('Geçersiz SEBO REF (yükleme).');
    if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
    $kul = trim((string)($yuk['user_name'] ?? ''));
    if ($kul === '' || mb_strlen($kul) > SEBO_YAZMA_SINIR['user_name'] || preg_match('/[\x00-\x1F\x7F]/u', $kul)) throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) geçersiz.');
    $cikan = $yuk['cikan'] ?? []; $eklenen = $yuk['eklenen'] ?? [];
    if (!is_array($cikan) || !array_is_list($cikan) || !is_array($eklenen)) throw new InvalidArgumentException('Palet listesi bozuk.');
    foreach ($cikan as $c) if (!is_int($c) || $c <= 0 || $c > 2147483647) throw new InvalidArgumentException('Geçersiz palet fişi REF\'i.');
    if (count($cikan) !== count(array_unique($cikan)) || count($cikan) > SEBO_YUKLEME_SINIR['detay_azami']) throw new InvalidArgumentException('Çıkan palet listesi bozuk.');
    $fissiz = $yuk['fissiz'] ?? []; $once = $yuk['fissiz_once'] ?? 0;
    if (!is_array($fissiz) || !array_is_list($fissiz) || count($fissiz) > SEBO_YUKLEME_SINIR['detay_azami'] || !is_int($once) || $once < 0) throw new InvalidArgumentException('Palet fişsiz satır listesi bozuk.');
    $gorulen = [];
    foreach ($fissiz as $i => $f) {
        $ad = 'Palet fişsiz satır ' . ($i + 1);
        $fi = is_array($f) ? ($f['islem'] ?? '') : ''; $fr = $f['ref'] ?? 0;
        if (!in_array($fi, ['ekle', 'duzelt', 'sil'], true) || !is_int($fr) || $fr < 0 || $fr > 2147483647 || ($fi === 'ekle') !== ($fr === 0) || isset($gorulen[$fr])) throw new InvalidArgumentException("$ad bozuk.");
        if ($fr > 0) $gorulen[$fr] = true;
        if ($fi !== 'ekle' && !is_array($f['eski'] ?? null)) throw new InvalidArgumentException("$ad: önceki değerleri yok.");
        $fissiz[$i] = ['islem' => $fi, 'ref' => $fr, 'eski' => $fi === 'ekle' ? null : array_map(static fn(mixed $v): mixed => is_scalar($v) ? $v : null, array_intersect_key($f['eski'], SEBO_FISSIZ_ALANLAR)),
            'yeni' => $fi === 'sil' ? null : sebo_fissiz_satir_dogrula($f['yeni'] ?? null, $ad)];
        if ($fi === 'duzelt' && $fissiz[$i]['yeni']['satir_no'] === 0) throw new InvalidArgumentException("$ad: palet no boş.");
    }
    if ($islem === 'iptal') {
        if ($cikan || $eklenen || $fissiz) throw new InvalidArgumentException('İptalde palet listesi olmaz.');
    } else {
        if (!$cikan && !$eklenen && !$fissiz) throw new InvalidArgumentException('Eklenen, çıkan ya da değişen palet yok.');
        foreach ($eklenen as $e) if (!is_array($e) || !empty($e['fissiz'])) throw new InvalidArgumentException('Eklenen palet listesi bozuk.');
        if ($eklenen) $eklenen = sebo_yukleme_yuk_dogrula(['baslik' => ['tarih' => '2026-01-01', 'parti_no' => '-', 'plaka' => '-', 'cari_ref' => 1, 'depo_ref' => 1, 'sube_ref' => 1,
            'user_name' => $kul, 'user_act' => SEBO_YAZMA_USER_ACT_IZINLI[0]], 'detay' => $eklenen])['detay'];   // başlık yalnız satır kuralını çalıştırmak için
        if (array_intersect($cikan, array_column($eklenen, 'paletfisi_ref'))) throw new InvalidArgumentException('Aynı palet fişi hem ekleniyor hem çıkıyor.');
    }
    return ['islem' => $islem, 'hedef_ref' => $ref, 'belge_no' => $bn, 'user_name' => $kul, 'cikan' => $cikan, 'eklenen' => $eklenen, 'degisen' => []] + ($fissiz ? ['fissiz' => $fissiz, 'fissiz_once' => $once] : []);
}

/** Palet fişsiz satır değişikliği SEBO'daki satırlarda duruyor mu? @param list<array<string,mixed>> $satirlar yüklemenin TÜM satırları (REF, PALETFISI_REF + SEBO_FISSIZ_ALANLAR kolonları) @return list<string> */
function sebo_fissiz_farklar(array $yuk, array $satirlar): array
{
    if (empty($yuk['fissiz'])) return [];
    $var = [];
    foreach ($satirlar as $s) if ((int)($s['PALETFISI_REF'] ?? 0) === 0) $var[(int)$s['REF']] = sebo_fissiz_oku($s);
    $f = []; $n = $yuk['fissiz_once'];
    foreach ($yuk['fissiz'] as $x) $n += ['ekle' => 1, 'sil' => -1, 'duzelt' => 0][$x['islem']];
    if (count($var) !== $n) $f[] = 'palet fişsiz satır sayısı ' . count($var) . ", beklenen $n";
    foreach ($yuk['fissiz'] as $x) {
        if ($x['islem'] === 'ekle') continue;
        $s = $var[$x['ref']] ?? null;
        if ($x['islem'] === 'sil' ? $s !== null : ($s === null || !sebo_fissiz_ayni($x['yeni'], $s))) $f[] = "palet fişsiz satır {$x['ref']} " . ($x['islem'] === 'sil' ? 'silinmemiş' : 'farklı');
        unset($var[$x['ref']]);
    }
    foreach ($yuk['fissiz'] as $x) {
        if ($x['islem'] !== 'ekle') continue;
        foreach ($var as $r => $s) if (sebo_fissiz_ayni($x['yeni'], $s, $x['yeni']['satir_no'] > 0)) { unset($var[$r]); continue 2; }
        $f[] = 'eklenen palet fişsiz satır yok ya da farklı';
    }
    return $f;
}

/**
 * Değişiklik SEBO'da var mı? @param array<string,mixed> $baslik @param list<array<string,mixed>> $satirlar BÜYÜK harfli kolonlar
 * @return list<string> farklar (boş = istenen hâl)
 */
function sebo_yukleme_palet_farklar(array $yuk, array $baslik, array $satirlar): array
{
    $iptal = trim((string)($baslik['USER_ACT'] ?? '')) === 'İptal';
    if ($yuk['islem'] === 'iptal') return array_merge($iptal ? [] : ['yükleme iptal edilmemiş'], $satirlar ? ['iptal edilen yüklemenin satırları kaldı'] : []);
    if ($iptal) return ['yükleme SEBO\'da iptal'];
    $var = [];
    foreach ($satirlar as $s) if ((int)($s['PALETFISI_REF'] ?? 0) > 0) $var[(int)$s['PALETFISI_REF']] = $s;
    $f = [];
    foreach ($yuk['cikan'] as $c) if (isset($var[$c])) $f[] = "palet fişi $c yüklemede kaldı";
    foreach ($yuk['eklenen'] as $d) {
        $s = $var[$d['paletfisi_ref']] ?? null;
        if ($s === null) { $f[] = "palet fişi {$d['paletfisi_ref']} yüklemede yok"; continue; }
        foreach (['adet' => 'ADET', 'darali' => 'DARALI', 'dara' => 'DARA', 'safi' => 'SAFI'] as $k => $kol) if (abs((float)($s[$kol] ?? 0) - (float)$d[$k]) > 0.00005) $f[] = "palet fişi {$d['paletfisi_ref']} $kol";
    }
    return [...$f, ...sebo_fissiz_farklar($yuk, $satirlar)];
}

/** Stok giriş fişi (STOKGIRISFISI + STOKGIRISFISIDETAY) sınırları. */
const SEBO_STOK_GIRIS_SINIR = [
    'irsaliye_no' => 50, 'aciklama' => 100, 'satir_parti_no' => 15, 'satir_aciklama' => 60, 'neden' => 500,
    'miktar_azami' => 9999999999,        // NUMERIC(12,2)
    'tutar_azami' => 99999999999,        // NUMERIC(18,4); iş sınırı
    'detay_azami' => 200,
];

/** Fiş alanı → [SEBO kolonu, ondalık | null = metin / REF]. Yazma sırası ve tekrar okuma karşılaştırması bu iki listeden gelir. */
const SEBO_STOK_GIRIS_BASLIK = [
    'tarih' => ['TARIH', null], 'cari_ref' => ['CARI_REF', null], 'depo_ref' => ['DEPO_REF', null], 'sube_ref' => ['SUBE_REF', null],
    'irsaliye_no' => ['IRSALIYE_NO', null], 'aciklama' => ['ACIKLAMA', null],
    'burut_toplam' => ['BURUT_TOPLAM', 4], 'indirim_toplami' => ['INDIRIM_TOPLAMI', 4], 'ara_toplam' => ['ARA_TOPLAM', 4],
    'kdv_toplami' => ['KDV_TOPLAMI', 4], 'fatura_toplami' => ['FATURA_TOPLAMI', 4],
];
const SEBO_STOK_GIRIS_SATIR = [
    'satir_no' => ['SATIR_NO', null], 'stok_ref' => ['STOK_REF', null], 'birim_ref' => ['BIRIM_REF', null], 'miktar' => ['MIKTAR', 2], 'fiyat' => ['FIYAT', 4],
    'indirim_orani1' => ['INDIRIM_ORANI1', 2], 'indirim_tutari1' => ['INDIRIM_TUTARI1', 4], 'kdv_orani' => ['KDV_ORANI', null], 'kdv_tutari' => ['KDV_TUTARI', 4],
    'burut_tutar' => ['BURUT_TUTAR', 4], 'net_tutar' => ['NET_TUTAR', 4], 'parti_no' => ['PARTI_NO', null], 'aciklama' => ['ACIKLAMA', null],
];

/** Fişin SEBO'dan okunan hâli → karşılaştırılacak alanlar (düzeltme yükündeki `eski`). @return array{fis:array<string,string|int>,satirlar:list<array<string,string|int>>} */
function sebo_stok_fis_eski(array $baslikTanim, array $satirTanim, mixed $eski): array
{
    if (!is_array($eski) || !is_array($eski['fis'] ?? null) || !is_array($eski['satirlar'] ?? null) || !array_is_list($eski['satirlar']) || count($eski['satirlar']) > 1000) throw new InvalidArgumentException('Düzeltilecek fişin eski hâli yok.');
    $al = static function (array $tanim, mixed $r): array {
        if (!is_array($r)) throw new InvalidArgumentException('Düzeltilecek fişin eski hâli bozuk.');
        $o = [];
        foreach ($tanim as $k => [, $ond]) {
            $v = $r[$k] ?? null;
            if ($v !== null && !is_scalar($v)) throw new InvalidArgumentException('Düzeltilecek fişin eski hâli bozuk.');
            $o[$k] = $ond !== null ? number_format((float)$v, $ond, '.', '')
                : (str_ends_with($k, '_ref') || $k === 'satir_no' || $k === 'kdv_orani' ? (int)$v : ($k === 'tarih' ? substr((string)$v, 0, 10) : trim((string)$v)));
        }
        return $o;
    };
    return ['fis' => $al($baslikTanim, $eski['fis']), 'satirlar' => array_map(static fn(mixed $r): array => $al($satirTanim, $r), $eski['satirlar'])];
}

/** Yükün hedefi: yeni fişte −bizdeki fiş id + sayaç bilgisi, düzeltmede SEBO REF + belge no + `eski`. @return array<string,mixed> */
function sebo_stok_fis_kimlik_dogrula(array $yuk, array $baslikTanim, array $satirTanim): array
{
    $hedef = $yuk['hedef_ref'] ?? null;
    if ($yuk['islem'] === 'duzelt') {
        $bn = $yuk['belge_no'] ?? null;
        if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
        return ['hedef_ref' => (int)sebo_duzeltme_deger('hedef_ref', ['ref', 0], $hedef), 'belge_no' => $bn, 'eski' => sebo_stok_fis_eski($baslikTanim, $satirTanim, $yuk['eski'] ?? null)];
    }
    if (!is_int($hedef) || $hedef >= 0 || $hedef < -2147483647) throw new InvalidArgumentException('Geçersiz fiş kimliği.');
    $act = (string)($yuk['user_act'] ?? ''); $kapsam = (string)($yuk['belge_kapsam'] ?? 'sube');
    if (!in_array($act, SEBO_YAZMA_USER_ACT_IZINLI, true)) throw new InvalidArgumentException('SEBO işlem adı (USER_ACT) izinli değil.');
    if (!in_array($kapsam, SEBO_YAZMA_BELGE_KAPSAM, true)) throw new InvalidArgumentException('Geçersiz belge no kapsamı.');
    return ['hedef_ref' => $hedef, 'user_act' => $act, 'belge_kapsam' => $kapsam];
}

/**
 * Stok giriş fişi yükü.
 *  ekle : ['islem' => 'ekle', 'hedef_ref' => −bizdeki fiş id, 'user_name', 'user_act', 'belge_kapsam', 'fis' => [SEBO_STOK_GIRIS_BASLIK], 'satirlar' => [[SEBO_STOK_GIRIS_SATIR], …]]
 *  duzelt: ['islem' => 'duzelt', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'eski' => ['fis', 'satirlar'], 'fis', 'satirlar'] — `eski` = düzeltmenin dayandığı SEBO hâli
 *  iptal: ['islem' => 'iptal', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'cari_ref', 'fatura_toplami', 'satir_say', 'neden']
 * Tutarlar 4 ondalıklı metindir; satır ve başlık toplamları birbirini tutmazsa yük reddedilir. degisen yalnız ortak kuyruk kodu için boş durur.
 * @return array<string,mixed>
 */
function sebo_stok_giris_yuk_dogrula(mixed $yuk): array
{
    $islem = is_array($yuk) ? ($yuk['islem'] ?? '') : '';
    if (!in_array($islem, ['ekle', 'duzelt', 'iptal'], true)) throw new InvalidArgumentException('Stok giriş yükü boş ya da bozuk.');
    $S = SEBO_STOK_GIRIS_SINIR;
    $ref = static fn(mixed $v, string $ad): int => (int)sebo_duzeltme_deger($ad, ['ref', 0], $v);
    $metin = static fn(mixed $v, string $ad, int $uz): string => (string)sebo_duzeltme_deger($ad, ['metin', $uz], $v);
    $sayi = static function (mixed $v, string $ad, int $ond, float $azami): string {
        if (!(is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) || !is_finite((float)$v)) throw new InvalidArgumentException("Geçersiz sayı ($ad).");
        $n = round((float)$v, $ond);
        if ($n < 0 || $n > $azami) throw new InvalidArgumentException("Sayı sınır dışında ($ad).");
        return number_format($n, $ond, '.', '');
    };
    $kul = $metin($yuk['user_name'] ?? '', 'user_name', SEBO_YAZMA_SINIR['user_name']);
    if ($kul === '') throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) boş.');
    $hedef = $yuk['hedef_ref'] ?? null;

    if ($islem === 'iptal') {
        $bn = $yuk['belge_no'] ?? null; $say = $yuk['satir_say'] ?? null;
        if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
        if (!is_int($say) || $say < 0) throw new InvalidArgumentException('Geçersiz satır sayısı.');
        return ['islem' => 'iptal', 'hedef_ref' => $ref($hedef, 'hedef_ref'), 'belge_no' => $bn, 'user_name' => $kul, 'cari_ref' => $ref($yuk['cari_ref'] ?? null, 'cari_ref'),
            'fatura_toplami' => $sayi($yuk['fatura_toplami'] ?? null, 'fatura_toplami', 4, $S['tutar_azami']), 'satir_say' => $say, 'neden' => $metin($yuk['neden'] ?? '', 'neden', $S['neden']), 'degisen' => []];
    }

    $kimlik = sebo_stok_fis_kimlik_dogrula($yuk, SEBO_STOK_GIRIS_BASLIK, SEBO_STOK_GIRIS_SATIR);
    $f = $yuk['fis'] ?? null; $satirlar = $yuk['satirlar'] ?? null;
    if (!is_array($f) || !is_array($satirlar) || !$satirlar || !array_is_list($satirlar) || count($satirlar) > $S['detay_azami']) throw new InvalidArgumentException('Fişin satırı yok ya da çok fazla.');
    $fis = ['tarih' => sebo_duzeltme_deger('tarih', ['tarih', 0], $f['tarih'] ?? null)];
    foreach (['cari_ref', 'depo_ref', 'sube_ref'] as $k) $fis[$k] = $ref($f[$k] ?? null, $k);
    foreach (['irsaliye_no', 'aciklama'] as $k) $fis[$k] = $metin($f[$k] ?? '', $k, $S[$k]);
    foreach (['burut_toplam', 'indirim_toplami', 'ara_toplam', 'kdv_toplami', 'fatura_toplami'] as $k) $fis[$k] = $sayi($f[$k] ?? null, $k, 4, $S['tutar_azami']);
    $tut = static fn(float $a, float $b): bool => abs($a - $b) < 0.011;   // kuruş yuvarlaması
    $o = []; $T = ['burut_tutar' => 0.0, 'indirim_tutari1' => 0.0, 'kdv_tutari' => 0.0, 'net_tutar' => 0.0];
    foreach ($satirlar as $i => $s) {
        $n = $i + 1;
        if (!is_array($s) || ($s['satir_no'] ?? null) !== $n) throw new InvalidArgumentException("Satır $n bozuk.");
        $kdv = $s['kdv_orani'] ?? null;
        if (!is_int($kdv) || $kdv < 0 || $kdv > 100) throw new InvalidArgumentException("Satır $n: geçersiz KDV oranı.");
        $x = ['satir_no' => $n, 'stok_ref' => $ref($s['stok_ref'] ?? null, "satır $n stok_ref"), 'birim_ref' => $ref($s['birim_ref'] ?? null, "satır $n birim_ref"),
            'miktar' => $sayi($s['miktar'] ?? null, "satır $n miktar", 2, $S['miktar_azami']), 'fiyat' => $sayi($s['fiyat'] ?? null, "satır $n fiyat", 4, $S['tutar_azami']),
            'indirim_orani1' => $sayi($s['indirim_orani1'] ?? 0, "satır $n indirim", 2, 100), 'indirim_tutari1' => $sayi($s['indirim_tutari1'] ?? 0, "satır $n indirim tutarı", 4, $S['tutar_azami']),
            'kdv_orani' => $kdv, 'kdv_tutari' => $sayi($s['kdv_tutari'] ?? 0, "satır $n KDV", 4, $S['tutar_azami']), 'burut_tutar' => $sayi($s['burut_tutar'] ?? null, "satır $n brüt", 4, $S['tutar_azami']),
            'net_tutar' => $sayi($s['net_tutar'] ?? null, "satır $n net", 4, $S['tutar_azami']),
            'parti_no' => $metin($s['parti_no'] ?? '', "satır $n parti no", $S['satir_parti_no']), 'aciklama' => $metin($s['aciklama'] ?? '', "satır $n açıklama", $S['satir_aciklama'])];
        if ((float)$x['miktar'] <= 0) throw new InvalidArgumentException("Satır $n: miktar 0 olamaz.");
        if (!$tut((float)$x['miktar'] * (float)$x['fiyat'], (float)$x['burut_tutar'])) throw new InvalidArgumentException("Satır $n: miktar x fiyat brüt tutarı tutmuyor.");
        if (!$tut((float)$x['burut_tutar'] - (float)$x['indirim_tutari1'] + (float)$x['kdv_tutari'], (float)$x['net_tutar'])) throw new InvalidArgumentException("Satır $n: net tutar tutmuyor.");
        foreach ($T as $k => $_) $T[$k] += (float)$x[$k];
        $o[] = $x;
    }
    if (!$tut($T['burut_tutar'], (float)$fis['burut_toplam']) || !$tut($T['indirim_tutari1'], (float)$fis['indirim_toplami']) || !$tut($T['kdv_tutari'], (float)$fis['kdv_toplami'])
        || !$tut($T['net_tutar'], (float)$fis['fatura_toplami']) || !$tut((float)$fis['ara_toplam'] + (float)$fis['kdv_toplami'], (float)$fis['fatura_toplami'])) {
        throw new InvalidArgumentException('Fiş toplamı satırlarla tutmuyor.');
    }
    if ($islem === 'duzelt' && $fis['sube_ref'] !== $kimlik['eski']['fis']['sube_ref']) throw new InvalidArgumentException('Var olan fişin şubesi değiştirilemez.');
    return ['islem' => $islem, 'user_name' => $kul, 'fis' => $fis, 'satirlar' => $o, 'degisen' => []] + $kimlik;
}

/**
 * Yazılan fiş / iptal SEBO'da istenen hâlde mi? @param array<string,mixed> $baslik @param list<array<string,mixed>> $satirlar BÜYÜK harfli kolonlar
 * @return list<string> farklar (boş = eşit)
 */
function sebo_stok_giris_farklar(array $yuk, array $baslik, array $satirlar): array
{
    return sebo_stok_fis_farklar(SEBO_STOK_GIRIS_BASLIK, SEBO_STOK_GIRIS_SATIR, $yuk, $baslik, $satirlar);
}

/** Kasa fişi (KASAHAREKET) alanı → [SEBO kolonu, ondalık]; fişin satırı yoktur. GIREN = tahsil, CIKAN = tediye. */
const SEBO_KASA_ALANLAR = [
    'tarih' => ['TARIH', null], 'cari_ref' => ['CARI_REF', null], 'kasa_ref' => ['KASA_REF', null], 'virman_kasa_ref' => ['VIRMAN_KASA_REF', null], 'hareket_tipi_ref' => ['HAREKET_TIPI_REF', null], 'sube_ref' => ['SUBE_REF', null],
    'giren' => ['GIREN', 4], 'cikan' => ['CIKAN', 4], 'ozel_kodu' => ['OZEL_KODU', null], 'aciklama' => ['ACIKLAMA', null], 'aciklama2' => ['ACIKLAMA2', null],
];

/**
 * Kasa fişi yükü.
 *  ekle : ['islem' => 'ekle', 'hedef_ref' => −bizdeki hareket id, 'user_name', 'user_act', 'belge_kapsam', 'fis' => [SEBO_KASA_ALANLAR, +isteğe bağlı belge_ref]]
 *  duzelt: ['islem' => 'duzelt', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'eski' => ['fis'], 'fis'] — `eski` = düzeltmenin dayandığı SEBO hâli
 *  iptal: ['islem' => 'iptal', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'cari_ref', 'giren', 'cikan', 'virman_kasa_ref', 'neden']
 *  sil  : ['islem' => 'sil', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name'] — ikinci Sil (ajan 1.36.0; yalnız USER_ACT='İptal' satırı)
 *  virman fişi: 'virman_kasa_ref' > 0, 'cari_ref' = 0, yalnız 'cikan'; tahsil / tediye: 'virman_kasa_ref' = 0, cari zorunlu.
 * @return array<string,mixed>
 */
function sebo_kasa_yuk_dogrula(mixed $yuk): array
{
    $islem = is_array($yuk) ? ($yuk['islem'] ?? '') : '';
    if (!in_array($islem, ['ekle', 'duzelt', 'iptal', 'sil'], true)) throw new InvalidArgumentException('Kasa fişi yükü boş ya da bozuk.');
    $ref = static fn(mixed $v, string $ad): int => (int)sebo_duzeltme_deger($ad, ['ref', 0], $v);
    $metin = static fn(mixed $v, string $ad, int $uz): string => (string)sebo_duzeltme_deger($ad, ['metin', $uz], $v);
    $tutar = static function (mixed $v, string $ad): string {
        if (!(is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) || !is_finite((float)$v)) throw new InvalidArgumentException("Geçersiz tutar ($ad).");
        if ((float)$v < 0 || (float)$v > 9999999999) throw new InvalidArgumentException("Tutar sınır dışında ($ad).");   // NUMERIC(14,4)
        return number_format((float)$v, 4, '.', '');
    };
    $kul = $metin($yuk['user_name'] ?? '', 'user_name', SEBO_YAZMA_SINIR['user_name']);
    if ($kul === '') throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) boş.');
    if ($islem === 'sil') {
        $bn = $yuk['belge_no'] ?? null;
        if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
        return ['islem' => 'sil', 'hedef_ref' => $ref($yuk['hedef_ref'] ?? null, 'hedef_ref'), 'belge_no' => $bn, 'user_name' => $kul, 'degisen' => []];
    }
    if ($islem === 'iptal') {
        $bn = $yuk['belge_no'] ?? null;
        if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
        $virman = (int)sebo_duzeltme_deger('virman_kasa_ref', ['ref0', 0], $yuk['virman_kasa_ref'] ?? null);
        return ['islem' => 'iptal', 'hedef_ref' => $ref($yuk['hedef_ref'] ?? null, 'hedef_ref'), 'belge_no' => $bn, 'user_name' => $kul,
            'cari_ref' => $virman > 0 ? 0 : $ref($yuk['cari_ref'] ?? null, 'cari_ref'), 'virman_kasa_ref' => $virman,
            'giren' => $tutar($yuk['giren'] ?? null, 'giren'), 'cikan' => $tutar($yuk['cikan'] ?? null, 'cikan'), 'neden' => $metin($yuk['neden'] ?? '', 'neden', 500), 'degisen' => []];
    }
    $kimlik = sebo_stok_fis_kimlik_dogrula($yuk, SEBO_KASA_ALANLAR, []);
    $f = $yuk['fis'] ?? null;
    if (!is_array($f)) throw new InvalidArgumentException('Kasa fişi yükü boş ya da bozuk.');
    $fis = ['tarih' => sebo_duzeltme_deger('tarih', ['tarih', 0], $f['tarih'] ?? null)];
    foreach (['kasa_ref', 'hareket_tipi_ref', 'sube_ref'] as $k) $fis[$k] = $ref($f[$k] ?? null, $k);
    foreach (['cari_ref', 'virman_kasa_ref'] as $k) $fis[$k] = (int)sebo_duzeltme_deger($k, ['ref0', 0], $f[$k] ?? null);
    foreach (['giren', 'cikan'] as $k) $fis[$k] = $tutar($f[$k] ?? null, $k);
    $fis['ozel_kodu'] = $metin($f['ozel_kodu'] ?? '', 'ozel_kodu', 10);
    foreach (['aciklama', 'aciklama2'] as $k) $fis[$k] = $metin($f[$k] ?? '', $k, 100);
    if ($islem === 'ekle' && $fis['virman_kasa_ref'] === 0 && isset($f['belge_ref']) && $f['belge_ref'] !== null && (int)$f['belge_ref'] > 0) {
        $fis['belge_ref'] = $ref($f['belge_ref'], 'belge_ref');
    }
    if (((float)$fis['giren'] > 0) === ((float)$fis['cikan'] > 0)) throw new InvalidArgumentException('Kasa fişinde ya giren ya çıkan tutar olmalı.');
    if ($fis['virman_kasa_ref'] > 0) {
        if ($fis['cari_ref'] !== 0 || (float)$fis['cikan'] <= 0 || $fis['virman_kasa_ref'] === $fis['kasa_ref']) throw new InvalidArgumentException('Virman fişi carisiz, çıkan tutarlı ve iki ayrı kasalı olmalı.');
    } elseif ($fis['cari_ref'] <= 0) throw new InvalidArgumentException('Kasa fişinin carisi yok.');
    return ['islem' => $islem, 'user_name' => $kul, 'fis' => $fis, 'satirlar' => [], 'degisen' => []] + $kimlik;
}

/** Kasa fişi SEBO'da istenen hâlde mi? @param array<string,mixed> $r KASAHAREKET satırı (BÜYÜK harfli kolonlar) @return list<string> */
function sebo_kasa_farklar(array $yuk, array $r): array
{
    if (($yuk['islem'] ?? '') === 'sil') return $r === [] ? [] : ['fiş SEBO\'da duruyor'];
    if (isset($yuk['fis']) && is_array($yuk['fis']) && !array_key_exists('ozel_kodu', $yuk['fis'])) $yuk['fis']['ozel_kodu'] = '';
    $f = sebo_stok_fis_farklar(SEBO_KASA_ALANLAR, [], $yuk, $r, []);
    if (($yuk['islem'] ?? '') === 'ekle' && !empty($yuk['fis']['belge_ref']) && (int)($r['BELGE_REF'] ?? 0) !== (int)$yuk['fis']['belge_ref']) {
        $f[] = 'BELGE_REF';
    }
    return $f;
}

/** Transfer fişi için aynı karşılaştırma. @return list<string> */
function sebo_transfer_farklar(array $yuk, array $baslik, array $satirlar): array
{
    return sebo_stok_fis_farklar(SEBO_TRANSFER_BASLIK, SEBO_TRANSFER_SATIR, $yuk, $baslik, $satirlar);
}

/** @return list<string> */
function sebo_stok_fis_farklar(array $baslikTanim, array $satirTanim, array $yuk, array $baslik, array $satirlar): array
{
    $iptal = trim((string)($baslik['USER_ACT'] ?? '')) === 'İptal';
    if ($yuk['islem'] === 'iptal') return array_merge($iptal ? [] : ['fiş iptal edilmemiş'], $satirlar ? ['iptal edilen fişin satırları kaldı'] : []);
    if ($iptal) return ['fiş SEBO\'da iptal'];
    $f = [];
    $duz = static fn(mixed $v): string => trim((string)preg_replace('/\s+/u', ' ', (string)$v));
    $bak = static function (array $tanim, array $istenen, array $okunan, string $on) use (&$f, $duz): void {
        foreach ($tanim as $k => [$kol, $ond]) {
            $v = $okunan[$kol] ?? null;
            $esit = $ond !== null ? abs((float)$v - (float)$istenen[$k]) < 0.00005
                : (is_int($istenen[$k]) ? (int)$v === $istenen[$k] : ($k === 'tarih' ? substr((string)$v, 0, 10) === $istenen[$k] : $duz($v) === $duz($istenen[$k])));
            if (!$esit) $f[] = $on . $kol;
        }
    };
    $bak($baslikTanim, $yuk['fis'], $baslik, '');
    if (count($satirlar) !== count($yuk['satirlar'])) return [...$f, 'satır sayısı'];
    usort($satirlar, static fn(array $a, array $b): int => (int)$a['SATIR_NO'] <=> (int)$b['SATIR_NO']);
    foreach ($yuk['satirlar'] as $i => $s) $bak($satirTanim, $s, $satirlar[$i], 'satır ' . ($i + 1) . ' ');
    return $f;
}

/** Transfer fişi (TRANSFERFISI + TRANSFERFISIDETAY): fiş alanı → [SEBO kolonu, ondalık | null]. SEBO'da birim ve fiyat satırda tutulmaz / boş bırakılabilir. */
const SEBO_TRANSFER_BASLIK = [
    'tarih' => ['TARIH', null], 'gonderen_sube_ref' => ['GONDEREN_SUBE_REF', null], 'gonderen_depo_ref' => ['GONDEREN_DEPO_REF', null],
    'alan_sube_ref' => ['ALAN_SUBE_REF', null], 'alan_depo_ref' => ['ALAN_DEPO_REF', null], 'sube_ref' => ['SUBE_REF', null], 'aciklama' => ['ACIKLAMA', null],
];
const SEBO_TRANSFER_SATIR = ['satir_no' => ['SATIR_NO', null], 'stok_ref' => ['STOK_REF', null], 'miktar' => ['MIKTAR', 2], 'parti_no' => ['PARTI_NO', null], 'aciklama' => ['ACIKLAMA', null]];

/**
 * Transfer fişi yükü (sınırlar SEBO_STOK_GIRIS_SINIR ile aynı kolon boylarıdır).
 *  ekle : ['islem' => 'ekle', 'hedef_ref' => −bizdeki fiş id, 'user_name', 'user_act', 'belge_kapsam', 'fis' => [SEBO_TRANSFER_BASLIK], 'satirlar' => [[SEBO_TRANSFER_SATIR], …]]
 *  duzelt: ['islem' => 'duzelt', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'eski' => ['fis', 'satirlar'], 'fis', 'satirlar'] — `eski` = düzeltmenin dayandığı SEBO hâli
 *  iptal: ['islem' => 'iptal', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'gonderen_depo_ref', 'alan_depo_ref', 'satir_say', 'neden']
 * @return array<string,mixed>
 */
function sebo_transfer_yuk_dogrula(mixed $yuk): array
{
    $islem = is_array($yuk) ? ($yuk['islem'] ?? '') : '';
    if (!in_array($islem, ['ekle', 'duzelt', 'iptal'], true)) throw new InvalidArgumentException('Transfer yükü boş ya da bozuk.');
    $S = SEBO_STOK_GIRIS_SINIR;
    $ref = static fn(mixed $v, string $ad): int => (int)sebo_duzeltme_deger($ad, ['ref', 0], $v);
    $metin = static fn(mixed $v, string $ad, int $uz): string => (string)sebo_duzeltme_deger($ad, ['metin', $uz], $v);
    $kul = $metin($yuk['user_name'] ?? '', 'user_name', SEBO_YAZMA_SINIR['user_name']);
    if ($kul === '') throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) boş.');
    $hedef = $yuk['hedef_ref'] ?? null;

    if ($islem === 'iptal') {
        $bn = $yuk['belge_no'] ?? null; $say = $yuk['satir_say'] ?? null;
        if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
        if (!is_int($say) || $say < 0) throw new InvalidArgumentException('Geçersiz satır sayısı.');
        return ['islem' => 'iptal', 'hedef_ref' => $ref($hedef, 'hedef_ref'), 'belge_no' => $bn, 'user_name' => $kul, 'gonderen_depo_ref' => $ref($yuk['gonderen_depo_ref'] ?? null, 'gonderen_depo_ref'),
            'alan_depo_ref' => $ref($yuk['alan_depo_ref'] ?? null, 'alan_depo_ref'), 'satir_say' => $say, 'neden' => $metin($yuk['neden'] ?? '', 'neden', $S['neden']), 'degisen' => []];
    }

    $kimlik = sebo_stok_fis_kimlik_dogrula($yuk, SEBO_TRANSFER_BASLIK, SEBO_TRANSFER_SATIR);
    $f = $yuk['fis'] ?? null; $satirlar = $yuk['satirlar'] ?? null;
    if (!is_array($f) || !is_array($satirlar) || !$satirlar || !array_is_list($satirlar) || count($satirlar) > $S['detay_azami']) throw new InvalidArgumentException('Fişin satırı yok ya da çok fazla.');
    $fis = ['tarih' => sebo_duzeltme_deger('tarih', ['tarih', 0], $f['tarih'] ?? null)];
    foreach (['gonderen_sube_ref', 'gonderen_depo_ref', 'alan_sube_ref', 'alan_depo_ref', 'sube_ref'] as $k) $fis[$k] = $ref($f[$k] ?? null, $k);
    if ($fis['gonderen_depo_ref'] === $fis['alan_depo_ref']) throw new InvalidArgumentException('Gönderen ve alan depo aynı olamaz.');
    $fis['aciklama'] = $metin($f['aciklama'] ?? '', 'aciklama', $S['aciklama']);
    $o = [];
    foreach ($satirlar as $i => $s) {
        $n = $i + 1;
        if (!is_array($s) || ($s['satir_no'] ?? null) !== $n) throw new InvalidArgumentException("Satır $n bozuk.");
        $mik = $s['miktar'] ?? null;
        if (!is_numeric($mik) || !is_finite((float)$mik) || round((float)$mik, 2) <= 0 || (float)$mik > $S['miktar_azami']) throw new InvalidArgumentException("Satır $n: geçersiz miktar.");
        $o[] = ['satir_no' => $n, 'stok_ref' => $ref($s['stok_ref'] ?? null, "satır $n stok_ref"), 'miktar' => number_format(round((float)$mik, 2), 2, '.', ''),
            'parti_no' => $metin($s['parti_no'] ?? '', "satır $n parti no", $S['satir_parti_no']), 'aciklama' => $metin($s['aciklama'] ?? '', "satır $n açıklama", $S['satir_aciklama'])];
    }
    if ($islem === 'duzelt' && $fis['sube_ref'] !== $kimlik['eski']['fis']['sube_ref']) throw new InvalidArgumentException('Var olan fişin şubesi değiştirilemez.');
    return ['islem' => $islem, 'user_name' => $kul, 'fis' => $fis, 'satirlar' => $o, 'degisen' => []] + $kimlik;
}

/**
 * Palet fişi düzeltme / iptal yükü. degisen = başlık alanları, detay = [SEBO satır REF => alanlar]; ikisi de alan => ['eski', 'yeni'].
 * satirlar = düzeltmenin dayandığı TÜM SEBO satır REF'leri (palet darası satırlara dağıtıldığı için satır kümesi değişmişse yazılmaz).
 * @return array{islem:string,hedef_ref:int,belge_no:int,user_name:string,degisen:array<string,array{eski:string|int,yeni:string|int}>,satirlar:list<int>,detay:array<int,array<string,array{eski:string|int,yeni:string|int}>>}
 */
function sebo_palet_duzelt_yuk_dogrula(mixed $yuk): array
{
    // v755 (ajan 1.33.0): 'sil' = SEBO'daki silmenin 2. adımı; yalnız İptal edilmiş fişin kayıt satırı kalkar (satırlarını SEBO zaten sildi).
    if (!is_array($yuk) || !in_array($yuk['islem'] ?? null, ['duzelt', 'iptal', 'sil'], true)) throw new InvalidArgumentException('Palet düzeltme yükü bozuk.');
    $ref = $yuk['hedef_ref'] ?? null; $bn = $yuk['belge_no'] ?? null;
    if (!is_int($ref) || $ref <= 0 || $ref > 2147483647) throw new InvalidArgumentException('Geçersiz SEBO REF (hedef).');
    if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
    $kul = trim((string)($yuk['user_name'] ?? ''));
    if ($kul === '' || mb_strlen($kul) > SEBO_YAZMA_SINIR['user_name'] || preg_match('/[\x00-\x1F\x7F]/u', $kul)) throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) geçersiz.');
    $alanlar = static function (mixed $d, array $tanim): array {
        if (!is_array($d)) throw new InvalidArgumentException('Palet düzeltme yükü bozuk.');
        $o = [];
        foreach ($d as $alan => $v) {
            if (!is_string($alan) || !isset($tanim[$alan]) || !is_array($v)) throw new InvalidArgumentException('Bu alan SEBO\'da düzeltilemez: ' . mb_substr((string)$alan, 0, 40) . '.');
            $e = sebo_duzeltme_deger($alan, $tanim[$alan], $v['eski'] ?? null, false);
            $y = sebo_duzeltme_deger($alan, $tanim[$alan], $v['yeni'] ?? null);
            if ($e !== $y) $o[$alan] = ['eski' => $e, 'yeni' => $y];
        }
        return $o;
    };
    $b = $alanlar($yuk['degisen'] ?? [], SEBO_DUZELTME_TANIM['palet_duzelt']);
    $satirlar = $yuk['satirlar'] ?? null;
    if (!is_array($satirlar) || !array_is_list($satirlar) || count($satirlar) > 200 || array_filter($satirlar, static fn(mixed $r): bool => !is_int($r) || $r <= 0)) throw new InvalidArgumentException('Satır listesi geçersiz.');
    sort($satirlar);
    $detay = [];
    if (!is_array($yuk['detay'] ?? [])) throw new InvalidArgumentException('Palet düzeltme yükü bozuk.');
    foreach ($yuk['detay'] ?? [] as $dref => $d) {
        if (!in_array($dref, $satirlar, true)) throw new InvalidArgumentException('Düzeltilen satır fişin satırı değil.');
        $x = $alanlar($d, SEBO_PALET_DUZELT_DETAY);
        if (isset($x['adet']) && (int)$x['adet']['yeni'] <= 0) throw new InvalidArgumentException('Kasa adedi sıfırdan büyük olmalı.');
        if ($x) $detay[$dref] = $x;
    }
    if ($yuk['islem'] === 'sil') {
        if ($b || $detay || $satirlar) throw new InvalidArgumentException('Silme yükünde alan ya da satır olamaz.');
    } elseif ($yuk['islem'] === 'iptal') {
        if ($b || $detay) throw new InvalidArgumentException('İptal yükünde alan olamaz.');
    } elseif (!$b && !$detay) throw new InvalidArgumentException('Değişen alan yok.');
    elseif (!$satirlar) throw new InvalidArgumentException('Fişin ürün satırı yok.');
    return ['islem' => $yuk['islem'], 'hedef_ref' => $ref, 'belge_no' => $bn, 'user_name' => $kul, 'degisen' => $b, 'satirlar' => $satirlar, 'detay' => $detay];
}

/**
 * SEBO'daki fiş yükün 'eski' ya da 'yeni' tarafıyla aynı mı? Yük doğrulanmış olmalı.
 * @param array<string,mixed> $baslik @param list<array<string,mixed>> $detaylar BÜYÜK harfli kolonlar
 * @return list<string> farklı olanların ekrandaki adları (boş = aynı)
 */
function sebo_palet_duzelt_farklar(array $yuk, array $baslik, array $detaylar, string $yan): array
{
    $iptal = trim((string)($baslik['USER_ACT'] ?? '')) === 'İptal';
    if ($yuk['islem'] === 'iptal') return $iptal === ($yan === 'yeni') ? [] : ['İptal'];
    if ($yuk['islem'] === 'sil') return $yan === 'eski' ? ($iptal ? [] : ['İptal']) : ['fiş SEBO\'da duruyor'];   // 'yeni': fiş hâlâ okunabiliyorsa silinmemiştir
    $bak = static function (array $degisen, array $tanim, array $satir, array $etiket) use ($yan): array {
        $f = [];
        foreach ($degisen as $alan => $v) {
            try { $g = sebo_duzeltme_deger($alan, $tanim[$alan], $satir[$tanim[$alan][2]] ?? null, false); } catch (InvalidArgumentException) { $g = null; }
            if ($g !== $v[$yan]) $f[] = $etiket[$alan];
        }
        return $f;
    };
    $f = $iptal ? ['İptal'] : [];
    array_push($f, ...$bak($yuk['degisen'], SEBO_DUZELTME_TANIM['palet_duzelt'], $baslik, SEBO_PALET_DUZELT_ETIKET['baslik']));
    $sebo = [];
    foreach ($detaylar as $d) $sebo[(int)$d['REF']] = $d;
    ksort($sebo);
    if (array_keys($sebo) !== $yuk['satirlar']) $f[] = 'Ürün satırları';
    foreach ($yuk['detay'] as $dref => $d) if (isset($sebo[$dref])) array_push($f, ...$bak($d, SEBO_PALET_DUZELT_DETAY, $sebo[$dref], SEBO_PALET_DUZELT_ETIKET['detay']));
    return array_values(array_unique($f));
}

/** Dövizli cari fişi (DOVIZLIFISHAREKET, tek satır) ve cari dekontu (CARIDEKONT + CARIDEKONTDETAY): fiş alanı → [SEBO kolonu, ondalık | null]. */
const SEBO_DOVIZLI_ALANLAR = [
    'tarih' => ['TARIH', null], 'cari_ref' => ['CARI_REF', null], 'dov_ref' => ['DOV_REF', null], 'tanim_ref' => ['TANIM_REF', null], 'sube_ref' => ['SUBE_REF', null],
    'dov_giren' => ['DOV_GIREN', 4], 'dov_cikan' => ['DOV_CIKAN', 4], 'aciklama' => ['ACIKLAMA', null], 'aciklama2' => ['ACIKLAMA2', null],
];
const SEBO_DEKONT_BASLIK = ['tarih' => ['TARIH', null], 'sube_ref' => ['SUBE_REF', null], 'borc' => ['BORC', 2], 'alacak' => ['ALACAK', 2], 'aciklama' => ['ACIKLAMA', null]];
const SEBO_DEKONT_SATIR = ['satir_no' => ['SATIR_NO', null], 'cari_ref' => ['CARI_REF', null], 'borc' => ['BORC', 2], 'alacak' => ['ALACAK', 2], 'aciklama' => ['ACIKLAMA', null], 'evrak_no' => ['EVRAK_NO', null]];

/** Cari fişlerinin ortak yük parçaları. @return array{0:string,1:Closure,2:Closure,3:Closure,4:string} [islem, ref, metin, tutar, user_name] */
function sebo_cari_yuk_araclari(mixed $yuk, string $ad): array
{
    $islem = is_array($yuk) ? ($yuk['islem'] ?? '') : '';
    if (!in_array($islem, ['ekle', 'iptal'], true)) throw new InvalidArgumentException("$ad yükü boş ya da bozuk.");
    $ref = static fn(mixed $v, string $alan): int => (int)sebo_duzeltme_deger($alan, ['ref', 0], $v);
    $metin = static fn(mixed $v, string $alan, int $uz): string => (string)sebo_duzeltme_deger($alan, ['metin', $uz], $v);
    $tutar = static function (mixed $v, string $alan): string {
        if (!(is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) || !is_finite((float)$v)) throw new InvalidArgumentException("Geçersiz tutar ($alan).");
        if ((float)$v < 0 || (float)$v > 9999999999) throw new InvalidArgumentException("Tutar sınır dışında ($alan).");
        return number_format((float)$v, 4, '.', '');
    };
    $kul = $metin($yuk['user_name'] ?? '', 'user_name', SEBO_YAZMA_SINIR['user_name']);
    if ($kul === '') throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) boş.');
    return [$islem, $ref, $metin, $tutar, $kul];
}

/** İptal yükünün ortak alanları. */
function sebo_cari_iptal_yuk(array $yuk, Closure $ref, Closure $metin, string $kul): array
{
    $bn = $yuk['belge_no'] ?? null;
    if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
    return ['islem' => 'iptal', 'hedef_ref' => $ref($yuk['hedef_ref'] ?? null, 'hedef_ref'), 'belge_no' => $bn, 'user_name' => $kul, 'neden' => $metin($yuk['neden'] ?? '', 'neden', 500), 'degisen' => []];
}

/**
 * Dövizli cari fişi yükü.
 *  ekle : ['islem' => 'ekle', 'hedef_ref' => −bizdeki hareket id, 'user_name', 'user_act', 'belge_kapsam', 'fis' => [SEBO_DOVIZLI_ALANLAR]]
 *  iptal: ['islem' => 'iptal', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'cari_ref', 'dov_ref', 'dov_giren', 'dov_cikan', 'neden']
 */
function sebo_dovizli_yuk_dogrula(mixed $yuk): array
{
    [$islem, $ref, $metin, $tutar, $kul] = sebo_cari_yuk_araclari($yuk, 'Dövizli cari fişi');
    if ($islem === 'iptal') {
        return sebo_cari_iptal_yuk($yuk, $ref, $metin, $kul) + ['cari_ref' => $ref($yuk['cari_ref'] ?? null, 'cari_ref'), 'dov_ref' => $ref($yuk['dov_ref'] ?? null, 'dov_ref'),
            'dov_giren' => $tutar($yuk['dov_giren'] ?? null, 'dov_giren'), 'dov_cikan' => $tutar($yuk['dov_cikan'] ?? null, 'dov_cikan')];
    }
    $kimlik = sebo_stok_fis_kimlik_dogrula($yuk, SEBO_DOVIZLI_ALANLAR, []);
    $f = $yuk['fis'] ?? null;
    if (!is_array($f)) throw new InvalidArgumentException('Dövizli cari fişi yükü boş ya da bozuk.');
    $fis = ['tarih' => sebo_duzeltme_deger('tarih', ['tarih', 0], $f['tarih'] ?? null)];
    foreach (['cari_ref', 'dov_ref', 'tanim_ref', 'sube_ref'] as $k) $fis[$k] = $ref($f[$k] ?? null, $k);
    foreach (['dov_giren', 'dov_cikan'] as $k) $fis[$k] = $tutar($f[$k] ?? null, $k);
    foreach (['aciklama', 'aciklama2'] as $k) $fis[$k] = $metin($f[$k] ?? '', $k, 100);
    if (((float)$fis['dov_giren'] > 0) === ((float)$fis['dov_cikan'] > 0)) throw new InvalidArgumentException('Fişte ya giren ya çıkan tutar olmalı.');
    return ['islem' => 'ekle', 'user_name' => $kul, 'fis' => $fis, 'satirlar' => [], 'degisen' => []] + $kimlik;
}

/**
 * Cari dekontu yükü: tek satır (borç / alacak dekontu) ya da iki satır (virman; 1 = alacak, 2 = borç, tutarlar eşit).
 *  ekle : ['islem' => 'ekle', …, 'fis' => ['tarih','dov_ref','sube_ref','borc','alacak','aciklama'], 'satirlar' => [[SEBO_DEKONT_SATIR], …]]
 *  iptal: ['islem' => 'iptal', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'borc', 'alacak', 'satir_say', 'neden']
 */
function sebo_dekont_yuk_dogrula(mixed $yuk): array
{
    [$islem, $ref, $metin, $tutar, $kul] = sebo_cari_yuk_araclari($yuk, 'Cari dekontu');
    if ($islem === 'iptal') {
        $say = $yuk['satir_say'] ?? null;
        if (!is_int($say) || $say < 0) throw new InvalidArgumentException('Geçersiz satır sayısı.');
        return sebo_cari_iptal_yuk($yuk, $ref, $metin, $kul) + ['borc' => $tutar($yuk['borc'] ?? null, 'borc'), 'alacak' => $tutar($yuk['alacak'] ?? null, 'alacak'), 'satir_say' => $say];
    }
    $kimlik = sebo_stok_fis_kimlik_dogrula($yuk, SEBO_DEKONT_BASLIK, SEBO_DEKONT_SATIR);
    $f = $yuk['fis'] ?? null; $satirlar = $yuk['satirlar'] ?? null;
    if (!is_array($f) || !is_array($satirlar) || !array_is_list($satirlar) || count($satirlar) < 1 || count($satirlar) > 2) throw new InvalidArgumentException('Dekontun satırı yok ya da çok fazla.');
    $fis = ['tarih' => sebo_duzeltme_deger('tarih', ['tarih', 0], $f['tarih'] ?? null), 'dov_ref' => $ref($f['dov_ref'] ?? null, 'dov_ref'), 'sube_ref' => $ref($f['sube_ref'] ?? null, 'sube_ref'),
        'borc' => $tutar($f['borc'] ?? null, 'borc'), 'alacak' => $tutar($f['alacak'] ?? null, 'alacak'), 'aciklama' => $metin($f['aciklama'] ?? '', 'aciklama', 100)];
    $o = []; $T = ['borc' => 0.0, 'alacak' => 0.0];
    foreach ($satirlar as $i => $s) {
        $n = $i + 1;
        if (!is_array($s) || ($s['satir_no'] ?? null) !== $n) throw new InvalidArgumentException("Satır $n bozuk.");
        $x = ['satir_no' => $n, 'cari_ref' => $ref($s['cari_ref'] ?? null, 'cari_ref'), 'borc' => $tutar($s['borc'] ?? null, 'borc'), 'alacak' => $tutar($s['alacak'] ?? null, 'alacak'),
            'aciklama' => $metin($s['aciklama'] ?? '', 'aciklama', 60), 'evrak_no' => $metin($s['evrak_no'] ?? '', 'evrak_no', 20)];
        if (((float)$x['borc'] > 0) === ((float)$x['alacak'] > 0)) throw new InvalidArgumentException("Satır $n: ya borç ya alacak olmalı.");
        $T['borc'] += (float)$x['borc']; $T['alacak'] += (float)$x['alacak'];
        $o[] = $x;
    }
    if (abs($T['borc'] - (float)$fis['borc']) > 0.005 || abs($T['alacak'] - (float)$fis['alacak']) > 0.005) throw new InvalidArgumentException('Dekont toplamı satırları tutmuyor.');
    if (count($o) === 2 && (abs($T['borc'] - $T['alacak']) > 0.005 || (float)$o[0]['alacak'] <= 0 || $o[0]['cari_ref'] === $o[1]['cari_ref'])) throw new InvalidArgumentException('Virman satırları birbirini dengelemiyor.');
    return ['islem' => 'ekle', 'user_name' => $kul, 'fis' => $fis, 'satirlar' => $o, 'degisen' => []] + $kimlik;
}

/** Dövizli cari fişi SEBO'da istenen hâlde mi? @param array<string,mixed> $r @return list<string> */
function sebo_dovizli_farklar(array $yuk, array $r): array
{
    return sebo_stok_fis_farklar(SEBO_DOVIZLI_ALANLAR, [], $yuk, $r, []);
}

/** @return list<string> */
function sebo_dekont_farklar(array $yuk, array $baslik, array $satirlar): array
{
    return sebo_stok_fis_farklar(SEBO_DEKONT_BASLIK, SEBO_DEKONT_SATIR, $yuk, $baslik, $satirlar);
}

/** Çek dekontu (CEKDEKONT) fiş alanı → [SEBO kolonu, ondalık | null]. İlk hareket satırını SEBO tetikleyicisi açar. */
const SEBO_CEK_ALANLAR = [
    'tarih' => ['TARIH', null], 'cari_ref' => ['CARI_REF', null], 'sube_ref' => ['SUBE_REF', null], 'giren' => ['GIREN', 4], 'cikan' => ['CIKAN', 4],
    'vade' => ['VADE', null], 'evrak_no' => ['EVRAK_NO', null], 'aciklama' => ['ACIKLAMA', null],
];

/**
 * Çek dekontu yükü.
 *  ekle : ['islem' => 'ekle', 'hedef_ref' => −bizdeki evrak id, 'user_name', 'user_act', 'belge_kapsam', 'fis' => [SEBO_CEK_ALANLAR]]
 *  ciro : ['islem' => 'ciro', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'user_act', 'giren', 'cari_ref' (ciro edilen), 'tarih', 'sube_ref']
 *  iptal: ['islem' => 'iptal', 'hedef_ref' => SEBO REF, 'belge_no', 'user_name', 'cari_ref', 'giren', 'cikan', 'neden']
 */
function sebo_cek_yuk_dogrula(mixed $yuk): array
{
    $islemHam = is_array($yuk) ? ($yuk['islem'] ?? '') : '';
    [$islem, $ref, $metin, $tutar, $kul] = sebo_cari_yuk_araclari($islemHam === 'ciro' ? ['islem' => 'ekle'] + $yuk : $yuk, 'Çek dekontu');
    if ($islemHam === 'iptal') {
        return sebo_cari_iptal_yuk($yuk, $ref, $metin, $kul) + ['cari_ref' => $ref($yuk['cari_ref'] ?? null, 'cari_ref'),
            'giren' => $tutar($yuk['giren'] ?? null, 'giren'), 'cikan' => $tutar($yuk['cikan'] ?? null, 'cikan')];
    }
    $tarih = static fn(mixed $v, string $alan): string => (string)sebo_duzeltme_deger($alan, ['tarih', 0], $v);
    if ($islemHam === 'ciro') {
        $bn = $yuk['belge_no'] ?? null;
        if (!is_int($bn) || $bn <= 0 || $bn > SEBO_YAZMA_SINIR['belge_no_azami']) throw new InvalidArgumentException('Geçersiz belge no.');
        $act = (string)($yuk['user_act'] ?? '');
        if (!in_array($act, SEBO_YAZMA_USER_ACT_IZINLI, true)) throw new InvalidArgumentException('SEBO işlem adı (USER_ACT) izinli değil.');
        return ['islem' => 'ciro', 'hedef_ref' => $ref($yuk['hedef_ref'] ?? null, 'hedef_ref'), 'belge_no' => $bn, 'user_name' => $kul, 'user_act' => $act,
            'giren' => $tutar($yuk['giren'] ?? null, 'giren'), 'cari_ref' => $ref($yuk['cari_ref'] ?? null, 'cari_ref'),
            'tarih' => $tarih($yuk['tarih'] ?? null, 'tarih'), 'sube_ref' => $ref($yuk['sube_ref'] ?? null, 'sube_ref'), 'degisen' => []];
    }
    $kimlik = sebo_stok_fis_kimlik_dogrula($yuk, SEBO_CEK_ALANLAR, []);
    $f = $yuk['fis'] ?? null;
    if (!is_array($f)) throw new InvalidArgumentException('Çek dekontu yükü boş ya da bozuk.');
    $fis = ['tarih' => $tarih($f['tarih'] ?? null, 'tarih'), 'vade' => $tarih($f['vade'] ?? null, 'vade')];
    foreach (['cari_ref', 'sube_ref'] as $k) $fis[$k] = $ref($f[$k] ?? null, $k);
    foreach (['giren', 'cikan'] as $k) $fis[$k] = $tutar($f[$k] ?? null, $k);
    $fis['evrak_no'] = $metin($f['evrak_no'] ?? '', 'evrak_no', 15);
    $fis['aciklama'] = $metin($f['aciklama'] ?? '', 'aciklama', 100);
    if (((float)$fis['giren'] > 0) === ((float)$fis['cikan'] > 0)) throw new InvalidArgumentException('Çekte ya giren ya çıkan tutar olmalı.');
    return ['islem' => 'ekle', 'user_name' => $kul, 'fis' => $fis, 'satirlar' => [], 'degisen' => []] + $kimlik;
}

/** Yazılan çek SEBO'da istenen hâlde mi? @param array<string,mixed> $b başlık @param list<array<string,mixed>> $hareketler @return list<string> */
function sebo_cek_farklar(array $yuk, array $b, array $hareketler): array
{
    if (!$b) return ['çek bulunamadı'];
    if ($yuk['islem'] === 'ekle') {
        $f = sebo_stok_fis_farklar(SEBO_CEK_ALANLAR, [], $yuk, $b, []);
        if (count($hareketler) !== 1) $f[] = 'hareket sayısı';
        return $f;
    }
    $iptal = trim((string)($b['USER_ACT'] ?? '')) === 'İptal';
    if ($yuk['islem'] === 'iptal') return $iptal ? [] : ['çek iptal edilmemiş'];
    foreach ($hareketler as $h) {
        if ((int)$h['ISLEM_TIPI'] === 8 && (int)$h['CARI_REF'] === $yuk['cari_ref'] && substr((string)$h['TARIH'], 0, 10) === $yuk['tarih']) return $iptal ? ['çek SEBO\'da iptal'] : [];
    }
    return ['ciro hareketi yok'];
}

/** İhracat faturası yükü (ekle / iptal). Başlık toplamları yükte taşınmaz; satırlardan hesaplanır. @throws InvalidArgumentException */
function sebo_ihracat_fatura_yuk_dogrula(mixed $yuk): array
{
    if (!is_array($yuk)) throw new InvalidArgumentException('İhracat faturası yükü boş ya da bozuk.');
    $islem = $yuk['islem'] ?? '';
    $tam = static function (mixed $v, string $alan, int $enAz = 1): int {
        if (!is_int($v) || $v < $enAz || $v > 2147483647) throw new InvalidArgumentException("Geçersiz alan: $alan.");
        return $v;
    };
    $sayi = static function (mixed $v, string $alan, float $enCok = 9999999999.0): string {
        if (!is_numeric($v) || (float)$v < 0 || (float)$v > $enCok) throw new InvalidArgumentException("Geçersiz sayı: $alan.");
        return number_format((float)$v, 4, '.', '');
    };
    $kul = trim((string)($yuk['user_name'] ?? ''));
    if ($kul === '' || mb_strlen($kul) > SEBO_YAZMA_SINIR['user_name'] || preg_match('/[\x00-\x1F\x7F]/u', $kul)) throw new InvalidArgumentException('SEBO kullanıcı adı (USER_NAME) geçersiz.');
    if ($islem === 'iptal') {
        return ['islem' => 'iptal', 'user_name' => $kul, 'hedef_ref' => $tam($yuk['hedef_ref'] ?? null, 'hedef_ref'), 'cari_ref' => $tam($yuk['cari_ref'] ?? null, 'cari_ref'), 'tutar' => $sayi($yuk['tutar'] ?? null, 'tutar')];
    }
    if ($islem === 'duzelt') {
        $act = (string)($yuk['user_act'] ?? '');
        if (!in_array($act, SEBO_YAZMA_USER_ACT_IZINLI, true)) throw new InvalidArgumentException('SEBO işlem adı (USER_ACT) izinli değil.');
        $f = $yuk['fis'] ?? null;
        if (!is_array($f) || !is_array($yuk['satirlar'] ?? null) || !$yuk['satirlar'] || !is_array($yuk['maliyet'] ?? null)) throw new InvalidArgumentException('Fatura düzeltme yükü boş ya da bozuk.');
        $aciklama = trim((string)($f['aciklama'] ?? ''));
        if (mb_strlen($aciklama) > 100) throw new InvalidArgumentException('Açıklama SEBO\'da en çok 100 karakter.');
        $fis = ['tarih' => (string)sebo_duzeltme_deger('tarih', ['tarih', 0], $f['tarih'] ?? null), 'dov_kuru' => $sayi($f['dov_kuru'] ?? null, 'dov_kuru', 99999999.0), 'aciklama' => $aciklama];
        if ((float)$fis['dov_kuru'] <= 0) throw new InvalidArgumentException('Kur geçersiz.');
        $satirlar = [];
        foreach ($yuk['satirlar'] as $s) {
            $r = ['stok_ref' => $tam($s['stok_ref'] ?? null, 'stok_ref'), 'ambalaj_ref' => $tam($s['ambalaj_ref'] ?? null, 'ambalaj_ref', 0)];
            foreach (['fire', 'net', 'fiyat', 'tutar', 'maliyet_fiyat'] as $k) $r[$k] = $sayi($s[$k] ?? null, $k);
            $satirlar[] = $r;
        }
        $maliyet = [];
        foreach ($yuk['maliyet'] as $m) {
            $r = ['grubu' => (string)($m['grubu'] ?? '')];
            if (!in_array($r['grubu'], ['A', 'B', 'C', 'D', 'E'], true)) throw new InvalidArgumentException('Maliyet grubu geçersiz.');
            foreach (['tanim_ref', 'stok_ref', 'urun_ref'] as $k) $r[$k] = $tam($m[$k] ?? null, $k, -1);
            foreach (['miktar', 'fiyat', 'tutar'] as $k) $r[$k] = $sayi($m[$k] ?? null, $k);
            $maliyet[] = $r;
        }
        return ['islem' => 'duzelt', 'user_name' => $kul, 'user_act' => $act, 'hedef_ref' => $tam($yuk['hedef_ref'] ?? null, 'hedef_ref'), 'cari_ref' => $tam($yuk['cari_ref'] ?? null, 'cari_ref'),
            'eski' => sebo_ihracat_fatura_eski($yuk['eski'] ?? null, $sayi), 'fis' => $fis, 'satirlar' => $satirlar, 'maliyet' => $maliyet];
    }
    if ($islem !== 'ekle') throw new InvalidArgumentException('Bilinmeyen fatura işlemi.');
    $act = (string)($yuk['user_act'] ?? '');
    if (!in_array($act, SEBO_YAZMA_USER_ACT_IZINLI, true)) throw new InvalidArgumentException('SEBO işlem adı (USER_ACT) izinli değil.');
    $f = $yuk['fis'] ?? null; $sat = $yuk['satirlar'] ?? null; $mal = $yuk['maliyet'] ?? null;
    if (!is_array($f) || !is_array($sat) || !$sat || count($sat) > 200 || !is_array($mal) || count($mal) > 2000) throw new InvalidArgumentException('Fatura başlığı, satırları ya da maliyet listesi geçersiz.');
    $aciklama = trim((string)($f['aciklama'] ?? ''));
    if (mb_strlen($aciklama) > 100) throw new InvalidArgumentException('Açıklama SEBO\'da en çok 100 karakter.');
    $fis = ['tarih' => (string)sebo_duzeltme_deger('tarih', ['tarih', 0], $f['tarih'] ?? null), 'cari_ref' => $tam($f['cari_ref'] ?? null, 'cari_ref'), 'sube_ref' => $tam($f['sube_ref'] ?? null, 'sube_ref'),
        'yukleme_ref' => $tam($f['yukleme_ref'] ?? null, 'yukleme_ref'), 'dov_ref' => $tam($f['dov_ref'] ?? null, 'dov_ref'), 'dov_kuru' => $sayi($f['dov_kuru'] ?? null, 'dov_kuru', 99999999.0),
        'kdv_orani' => $tam($f['kdv_orani'] ?? null, 'kdv_orani', 0), 'aciklama' => $aciklama];
    if ((float)$fis['dov_kuru'] <= 0 || $fis['kdv_orani'] > 99) throw new InvalidArgumentException('Kur ya da KDV oranı geçersiz.');
    $satirlar = [];
    foreach ($sat as $s) {
        $r = ['stok_ref' => $tam($s['stok_ref'] ?? null, 'stok_ref'), 'ambalaj_ref' => $tam($s['ambalaj_ref'] ?? null, 'ambalaj_ref', 0), 'palet_refleri' => (string)($s['palet_refleri'] ?? '')];
        if ($r['palet_refleri'] !== '' && !preg_match('/^\d+;\d+(\|\d+;\d+)*$/', $r['palet_refleri'])) throw new InvalidArgumentException('Palet listesi geçersiz.');
        foreach (['palet', 'adet', 'darali', 'dara', 'safi', 'fire', 'net', 'fiyat', 'tutar', 'maliyet_fiyat'] as $k) $r[$k] = $sayi($s[$k] ?? null, $k);
        if (abs((float)$r['safi'] - (float)$r['fire'] - (float)$r['net']) >= 0.5) throw new InvalidArgumentException('Satırda net = safi − fire değil.');
        $satirlar[] = $r;
    }
    $maliyet = [];
    foreach ($mal as $m) {
        $grubu = (string)($m['grubu'] ?? '');
        if (!in_array($grubu, ['A', 'B', 'C', 'D', 'E'], true)) throw new InvalidArgumentException('Maliyet grubu geçersiz.');
        $r = ['grubu' => $grubu];
        foreach (['tanim_ref', 'stok_ref', 'urun_ref'] as $k) $r[$k] = $tam($m[$k] ?? null, $k, -1);
        foreach (['miktar', 'fiyat', 'tutar', 'hesaplanan_fiyat'] as $k) $r[$k] = $sayi($m[$k] ?? null, $k);
        $maliyet[] = $r;
    }
    return ['islem' => 'ekle', 'user_name' => $kul, 'user_act' => $act, 'fis' => $fis, 'satirlar' => $satirlar, 'maliyet' => $maliyet];
}

/** Düzeltmenin dayandığı SEBO hâli (aynadaki değerler): yazmadan önce SEBO ile satır satır karşılaştırılır. @return array<string,mixed> */
function sebo_ihracat_fatura_eski(mixed $e, callable $sayi): array
{
    if (!is_array($e) || !is_array($e['fis'] ?? null) || !is_array($e['satirlar'] ?? null) || !is_array($e['maliyet'] ?? null)) throw new InvalidArgumentException('Fatura düzeltme yükünde SEBO\'daki eski hâl yok.');
    $satir = static function (mixed $s, array $alanlar, array $anahtar) use ($sayi): array {
        $r = [];
        foreach ($anahtar as $k) $r[$k] = $k === 'grubu' ? (string)($s[$k] ?? '') : (int)($s[$k] ?? 0);
        foreach ($alanlar as $k) $r[$k] = $sayi($s[$k] ?? null, "eski $k");
        return $r;
    };
    return ['fis' => ['tarih' => substr((string)($e['fis']['tarih'] ?? ''), 0, 10), 'dov_kuru' => $sayi($e['fis']['dov_kuru'] ?? null, 'eski kur'), 'aciklama' => trim((string)($e['fis']['aciklama'] ?? ''))],
        'satirlar' => array_map(static fn($s) => $satir($s, ['fire', 'net', 'fiyat', 'tutar', 'maliyet_fiyat'], ['stok_ref', 'ambalaj_ref']), array_values($e['satirlar'])),
        'maliyet' => array_map(static fn($m) => $satir($m, ['miktar', 'fiyat', 'tutar'], ['grubu', 'tanim_ref', 'stok_ref', 'urun_ref']), array_values($e['maliyet']))];
}

/**
 * SEBO'daki fatura ($b başlık, $sat satırlar, $mal maliyet; büyük harfli kolonlar) beklenen $v (fis, satirlar, maliyet) ile aynı mı?
 * Köprünün yazmadan önceki çakışma denetimi, yazdıktan sonraki doğrulaması ve "yazıldı mı" kontrolü ORTAK. @return list<string> farklar
 */
function sebo_ihracat_fatura_farklar(array $v, array $b, array $sat, array $mal): array
{
    $f = [];
    if (substr(trim((string)($b['TARIH'] ?? '')), 0, 10) !== $v['fis']['tarih']) $f[] = 'tarih';
    if (abs((float)($b['DOV_KURU'] ?? 0) - (float)$v['fis']['dov_kuru']) >= 0.0001) $f[] = 'kur';
    if (trim((string)($b['ACIKLAMA'] ?? '')) !== $v['fis']['aciklama']) $f[] = 'açıklama';
    $esit = static function (array $sebo, array $bizde, array $anahtar, array $alanlar): bool {
        if (count($sebo) !== count($bizde)) return false;
        foreach ($bizde as $s) {
            foreach ($sebo as $i => $r) {
                foreach ($anahtar as $k) if ($k === 'grubu' ? trim((string)($r['GRUBU'] ?? '')) !== $s[$k] : (int)($r[strtoupper($k)] ?? 0) !== (int)$s[$k]) continue 2;
                foreach ($alanlar as $k) if (abs((float)($r[strtoupper($k)] ?? 0) - (float)$s[$k]) >= 0.001) continue 2;
                unset($sebo[$i]);
                continue 2;
            }
            return false;
        }
        return true;
    };
    if (!$esit($sat, $v['satirlar'], ['stok_ref', 'ambalaj_ref'], ['fire', 'net', 'fiyat', 'tutar', 'maliyet_fiyat'])) $f[] = 'satırlar';
    if (!$esit($mal, $v['maliyet'], ['grubu', 'tanim_ref', 'stok_ref', 'urun_ref'], ['miktar', 'fiyat', 'tutar'])) $f[] = 'maliyet';
    return $f;
}

/** Başlık toplamları (SEBO kuralı): satır toplamları, palet = yüklemenin paleti, KDV = tutar × oran, maliyet = satır tutarları. */
function sebo_ihracat_fatura_toplam(array $y): array
{
    $t = [];
    foreach (['adet', 'darali', 'dara', 'safi', 'fire', 'net', 'tutar'] as $k) $t[$k] = number_format(array_sum(array_map('floatval', array_column($y['satirlar'], $k))), 4, '.', '');
    $t['palet'] = number_format(max(array_map('floatval', array_column($y['satirlar'], 'palet'))), 4, '.', '');
    $t['maliyet'] = number_format(array_sum(array_map('floatval', array_column($y['maliyet'], 'tutar'))), 4, '.', '');
    $t['kdv'] = number_format((float)$t['tutar'] * $y['fis']['kdv_orani'] / 100, 4, '.', '');
    return $t;
}
