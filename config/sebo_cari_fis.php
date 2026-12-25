<?php
// =========================================================
// config/sebo_cari_fis.php — Cari Fişler / Cari Dekontlar ↔ SEBO dövizli cari fişi ve cari dekontu: alan çevirileri (v720; include-only; yalnız fonksiyon bildirir)
//
// Akış (sıra, bağ, kuyruk, iptal, ekran) config/sebo_stok_giris.php motorundadır (modüller 'dovizli' ve 'dekont'); burada yalnız carinin farkı durur.
// dovizli: bizdeki tahsilat / ödeme fişi (her para birimi) ↔ DOVIZLIFISHAREKET. Fişin para birimi SEBO cari kartının dövizi olmalı.
// dekont : bizdeki borç / alacak dekontu (tek satır) ve cariler arası virman (iki satır: 1 = kaynak ALACAK, 2 = hedef BORÇ) ↔ CARIDEKONT + CARIDEKONTDETAY.
// Kaynak belgeye bağlı (stok, kasa, çek …) ve açılış satırları eşitlenmez. Bizde fişin düzeltilmesi iptal + yeni kayıttır; SEBO'da düzeltilen fiş bizde yeni sürüm açar.
// Test: php scripts/sebo_cari_fis_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** SEBO DOVIZTANIM.REF → bizdeki para birimi (3 = ECU, SEBO'da euro). */
const SEBO_CF_DOVIZ = [1 => 'TRY', 2 => 'USD', 3 => 'EUR', 4 => 'RUB', 5 => 'GBP'];

/** Cari hareket türünün eşitleme modülü (null = SEBO ile eşitlenmeyen tür). */
function sebo_cf_modul(string $tur): ?string
{
    return match ($tur) { 'tahsilat', 'odeme' => 'dovizli', 'borc_dekont', 'alacak_dekont', 'virman' => 'dekont', default => null };
}

function sebo_cf_hazir(PDO $pdo, string $m): bool
{
    return function_exists('cari_hazir') && cari_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, SEBO_STOK_FIS[$m]['bag'])
        && sebo_duzeltme_hazir($pdo) && sebo_ek_ayna_hazir($pdo, SEBO_STOK_FIS[$m]['ek']);
}

/**
 * Eşitlenebilir hareket; virmanın hangi satırı verilirse verilsin kaynak (alacak) satırı döner, hedef satır `hedef` alanındadır.
 * @return array<string,mixed>|null
 */
function sebo_cf_oku(PDO $pdo, int $id): ?array
{
    $f = cari_hareket_oku($pdo, $id);
    if ($f === null || sebo_cf_modul((string)$f['tur']) === null || !empty($f['kaynak_modul'])) return null;
    if ($f['tur'] === 'virman') {
        $d = cari_hareket_oku($pdo, (int)$f['bagli_id']);
        if ($d === null) return null;
        if ($f['yon'] === 'B') [$f, $d] = [$d, $f];
        $f['hedef'] = $d;
    }
    return $f + ['defter' => 'cari'];
}

/** İçerik özeti (ayna satırları ve gönderdiğimiz yük AYNI alanlardan). */
function sebo_cf_icerik(string $m, array $b, array $satirlar): string
{
    $n = static fn(mixed $v): string => number_format((float)($v ?? 0), 2, '.', '');
    $h = [substr((string)$b['tarih'], 0, 10), trim((string)$b['aciklama'])];
    if ($m === 'dovizli') array_push($h, (int)$b['cari_ref'], (int)$b['dov_ref'], $n($b['dov_giren']), $n($b['dov_cikan']), trim((string)$b['aciklama2']));
    foreach ($satirlar as $s) $h[] = [(int)$s['cari_ref'], $n($s['borc']), $n($s['alacak']), trim((string)$s['aciklama']), trim((string)$s['evrak_no'])];
    return sha1((string)json_encode($h, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** SEBO döviz REF'i bizde kullanılabilen para birimi olmalı. @throws InvalidArgumentException */
function sebo_cf_pb(PDO $pdo, int $dovRef): string
{
    $pb = SEBO_CF_DOVIZ[$dovRef] ?? null;
    if ($pb === null) throw new InvalidArgumentException('SEBO para birimi tanınmıyor (döviz ' . $dovRef . ').');
    if (!in_array($pb, cari_para_birimleri($pdo), true)) throw new InvalidArgumentException("$pb para birimi bizde tanımlı değil (Döviz Tanımları).");
    return $pb;
}

/** @throws InvalidArgumentException */
function sebo_cf_tutar(float $v): string
{
    if ($v <= 0 || abs($v * 100 - round($v * 100)) > 0.005) throw new InvalidArgumentException('Fişin tutarı yok, eksi ya da kuruştan küçük basamak taşıyor.');
    return number_format($v, 2, ',', '');
}

/** SEBO dövizli cari fişi → cari_hareket_ekle girdisi. @return array<string,mixed> @throws InvalidArgumentException fişin neden açılamadığı */
function sebo_cf_dovizli_cevir(PDO $pdo, array $b): array
{
    $giren = (float)$b['dov_giren']; $cikan = (float)$b['dov_cikan'];
    if (($giren > 0) === ($cikan > 0)) throw new InvalidArgumentException('Fişin tutarı yok ya da hem giren hem çıkan tutarı var.');
    if (abs((float)$b['giren'] - $giren) > 0.005 || abs((float)$b['cikan'] - $cikan) > 0.005) throw new InvalidArgumentException('Fiş cari kartın dövizinden farklı bir dövizle (kurla çevrilerek) girilmiş; bizdeki fişte karşılığı yok.');
    $pb = sebo_cf_pb($pdo, (int)$b['dov_ref']);
    $cari = (int)sebo_sg_kart_bul($pdo, ['cari' => [(string)(int)$b['cari_ref'] => true]])('cari', (int)$b['cari_ref'], 'Cari')['id'];
    $aciklama = trim((string)$b['aciklama']); $evrak = trim((string)$b['aciklama2']);
    if (mb_strlen($evrak) > 60) { $aciklama = trim("$aciklama $evrak"); $evrak = ''; }   // bizde evrak no 60 karakter
    $kur = (float)$b['dov_kuru'];
    return ['tur' => $giren > 0 ? 'tahsilat' : 'odeme', 'cari_id' => $cari, 'tarih' => substr((string)$b['tarih'], 0, 10), 'tutar' => sebo_cf_tutar(max($giren, $cikan)),
        'para_birimi' => $pb, 'kur' => $pb !== 'TRY' && $kur > 0 && abs($kur - 1) > 0.00001 ? number_format($kur, 4, '.', '') : '', 'aciklama' => $aciklama, 'evrak_no' => $evrak];
}

/**
 * SEBO cari dekontu → virman (iki satır) ya da borç / alacak dekontu (tek satır).
 * @return array<string,mixed> @throws InvalidArgumentException fişin neden açılamadığı
 */
function sebo_cf_dekont_cevir(PDO $pdo, array $b, array $satirlar): array
{
    $satirlar = array_values($satirlar);
    if (count($satirlar) < 1 || count($satirlar) > 2) throw new InvalidArgumentException('Dekontun ' . count($satirlar) . ' satırı var; bizde dekont tek satır, virman iki satırdır.');
    $refler = [];
    foreach ($satirlar as $s) {
        if (((float)$s['borc'] > 0) === ((float)$s['alacak'] > 0)) throw new InvalidArgumentException('Dekont satırının tutarı yok ya da hem borç hem alacak.');
        $refler[(string)(int)$s['cari_ref']] = true;
    }
    $bul = sebo_sg_kart_bul($pdo, ['cari' => $refler]);
    $cari = static fn(array $s): int => (int)$bul('cari', (int)$s['cari_ref'], 'Cari')['id'];
    $metin = [];
    foreach ([$b, ...$satirlar] as $x) {   // başlık + satır açıklamaları; aynısı (ya da kısaltılmışı) bir kez
        $t = trim((string)$x['aciklama']);
        if ($t === '') continue;
        foreach ($metin as $var) if (str_starts_with($var, $t)) continue 2;
        $metin[] = $t;
    }
    $aciklama = mb_substr(implode(' · ', $metin), 0, 500);
    if (mb_strlen($aciklama) < 3) $aciklama = 'SEBO CARİ DEKONT ' . (int)$b['belge_no'];
    $ortak = ['tarih' => substr((string)$b['tarih'], 0, 10), 'aciklama' => $aciklama, 'kur' => ''];
    if (count($satirlar) === 1) {
        $s = $satirlar[0]; $borc = (float)$s['borc'];
        return ['tur' => $borc > 0 ? 'borc_dekont' : 'alacak_dekont', 'cari_id' => $cari($s), 'tutar' => sebo_cf_tutar($borc > 0 ? $borc : (float)$s['alacak']),
            'para_birimi' => sebo_cf_pb($pdo, (int)$s['cari_dov_ref']), 'evrak_no' => trim((string)$s['evrak_no'])] + $ortak;
    }
    usort($satirlar, static fn(array $x, array $y): int => (float)$y['alacak'] <=> (float)$x['alacak']);   // kaynak = alacak satırı
    [$k, $h] = $satirlar;
    if (!((float)$k['alacak'] > 0 && (float)$h['borc'] > 0) || abs((float)$k['alacak'] - (float)$h['borc']) > 0.005) {
        throw new InvalidArgumentException('Dekontun iki satırı birbirini dengelemiyor (biri alacak, diğeri aynı tutarda borç olmalı).');
    }
    if ((int)$k['cari_dov_ref'] !== (int)$h['cari_dov_ref']) throw new InvalidArgumentException('Dekontun iki carisi farklı dövizde; bizde virman tek para birimindedir.');
    return ['tur' => 'virman', 'kaynak_id' => $cari($k), 'hedef_id' => $cari($h), 'tutar' => sebo_cf_tutar((float)$k['alacak']), 'para_birimi' => sebo_cf_pb($pdo, (int)$k['cari_dov_ref'])] + $ortak;
}

/** Bizdeki para biriminin SEBO döviz REF'i. @throws InvalidArgumentException */
function sebo_cf_dov_ref(string $pb): int
{
    $r = array_search($pb, SEBO_CF_DOVIZ, true);
    if ($r === false) throw new InvalidArgumentException("$pb SEBO'da tanımlı bir döviz değil.");
    return (int)$r;
}

/** Yazılacak fişin SEBO şubesi bizde yok: SEBO'daki son fişin şubesi (numara o şubenin sayacından gelir). @return array<string,mixed> */
function sebo_cf_son_fis(PDO $pdo, string $m): array
{
    $r = $pdo->query('SELECT * FROM ' . SEBO_STOK_FIS[$m]['ayna'] . ' WHERE sube_ref > 0 ORDER BY sebo_ref DESC LIMIT 1')->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    if ($r === null) throw new InvalidArgumentException('SEBO şubesi bilinmiyor; SEBO\'da en az bir ' . SEBO_STOK_FIS[$m]['ad'] . ' olmalı.');
    return $r;
}

/** Yükün ortak alanları. */
function sebo_cf_yuk_bas(PDO $pdo, array $f, string $kul): array
{
    $a = sebo_gonderim_ayar($pdo);
    return ['islem' => 'ekle', 'hedef_ref' => -(int)$f['id'], 'user_name' => $kul, 'user_act' => $a['user_act'], 'belge_kapsam' => $a['belge_kapsam']];
}

/** Bizdeki tahsilat / ödeme fişinden SEBO dövizli cari fişi yükü. @throws InvalidArgumentException */
function sebo_cf_dovizli_yuk(PDO $pdo, array $f, string $kul): array
{
    $son = sebo_cf_son_fis($pdo, 'dovizli');
    $tutar = number_format((float)$f['tutar'], 4, '.', '');
    $giren = $f['tur'] === 'tahsilat';
    return sebo_cf_yuk_bas($pdo, $f, $kul) + ['fis' => [
        'tarih' => substr((string)$f['tarih'], 0, 10), 'cari_ref' => sebo_sg_sebo_ref($pdo, 'cari', (int)$f['cari_id'], 'cari (' . $f['unvan'] . ')'),
        'dov_ref' => sebo_cf_dov_ref((string)$f['para_birimi']), 'tanim_ref' => max(1, (int)$son['tanim_ref']), 'sube_ref' => (int)$son['sube_ref'],
        'dov_giren' => $giren ? $tutar : '0.0000', 'dov_cikan' => $giren ? '0.0000' : $tutar,
        'aciklama' => sebo_sg_kes($f['aciklama'] ?? '', 100), 'aciklama2' => sebo_sg_kes($f['evrak_no'] ?? '', 100)],
        'satirlar' => []];
}

/** Bizdeki dekont / virmandan SEBO cari dekontu yükü. @throws InvalidArgumentException */
function sebo_cf_dekont_yuk(PDO $pdo, array $f, string $kul): array
{
    $son = sebo_cf_son_fis($pdo, 'dekont');
    $t = number_format((float)$f['tutar'], 2, '.', '');
    $satir = static fn(array $h, int $no, bool $borc): array => ['satir_no' => $no, 'cari_ref' => sebo_sg_sebo_ref($pdo, 'cari', (int)$h['cari_id'], 'cari (' . $h['unvan'] . ')'),
        'borc' => $borc ? $t : '0.00', 'alacak' => $borc ? '0.00' : $t, 'aciklama' => sebo_sg_kes($h['aciklama'] ?? '', 60), 'evrak_no' => sebo_sg_kes($h['evrak_no'] ?? '', 20)];
    $satirlar = $f['tur'] === 'virman' ? [$satir($f, 1, false), $satir($f['hedef'], 2, true)] : [$satir($f, 1, $f['tur'] === 'borc_dekont')];
    if (count($satirlar) === 2 && $satirlar[0]['cari_ref'] === $satirlar[1]['cari_ref']) throw new InvalidArgumentException('iki cari SEBO\'da aynı karta eşlenmiş.');
    $toplam = static fn(string $k): string => number_format(array_sum(array_map(static fn(array $s): float => (float)$s[$k], $satirlar)), 2, '.', '');
    return sebo_cf_yuk_bas($pdo, $f, $kul) + ['fis' => [
        'tarih' => substr((string)$f['tarih'], 0, 10), 'dov_ref' => sebo_cf_dov_ref((string)$f['para_birimi']), 'sube_ref' => (int)$son['sube_ref'],
        'borc' => $toplam('borc'), 'alacak' => $toplam('alacak'), 'aciklama' => sebo_sg_kes($f['aciklama'] ?? '', 100)],
        'satirlar' => $satirlar];
}
