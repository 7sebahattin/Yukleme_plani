<?php
// =========================================================
// config/sebo_maliyet_core.php — SEBO MALİYET TANIMLARI aynası (adım 2; salt okunur ikiz, SEBO'ya YAZMAZ)
//
// Kaynak: docs/SEBO_MALIYET_COZUMLEME.md. Köprü ajanı (1.7.0+) 15 dakikada bir şu paketi TAM olarak gönderir (eylem 'maliyet'):
//   receteler — AMBALAJSTOK ('ambalaj') + PALETSTOK ('palet'): tanım → malzeme kartı × miktar (B/C maliyet grupları)
//   ortak     — ORTAKMALIYETTANIM: D grubu kalemleri (MIKTAR_YERI 1/6 = sevkiyat başı 1, 3 = toplam SAFİ kg)
//   fiyatlar  — STOKKART.MALIYET_REFERANSI + SEBO yordamı MALIYETFIYATIGETIR(stok, 0, bugün, 0) (ajan salt okunur çağırır;
//               yordam güvenlik denetimini geçmezse fiyat_durum = 'yordam_guvensiz' ve eski fiyat anlık görüntüsü KORUNUR)
// Tablolar her pakette tamamen yenilenir (küçük listeler; tek transaction). SEBO verisi SEBO'daki gibi saklanır (büyük harf dönüşümü yok).
// Durum: sebo_sync_state['maliyet'] (ozet = JSON sayılar + fiyat durumu + tarih).
// Test: php scripts/sebo_maliyet_smoke.php
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/sebo_kopru_sema.php';

const SEBO_MALIYET_RECETE_AZAMI = 5000;
const SEBO_MALIYET_ORTAK_AZAMI  = 500;
const SEBO_MALIYET_FIYAT_AZAMI  = 5000;
const SEBO_MALIYET_RECETE_TURLERI = ['ambalaj', 'palet'];
/** ORTAKMALIYETTANIM.MIKTAR_YERI → miktar kuralı (2026-12-14 gerçek kopyada doğrulandı). */
const SEBO_MALIYET_MIKTAR_YERLERI = [1 => 'sevkiyat', 3 => 'kg', 6 => 'sevkiyat'];

/** Pozitif tam sayı (SEBO REF) ya da null. */
function sebo_maliyet_ref(mixed $v): ?int
{
    if (is_int($v)) return $v > 0 ? $v : null;
    if (is_string($v) && preg_match('/^\d{1,18}$/', trim($v))) { $n = (int)trim($v); return $n > 0 ? $n : null; }
    if (is_float($v) && floor($v) === $v && $v > 0 && $v < 1e15) return (int)$v;
    return null;
}

/** Sınırlı ondalık sayı ya da null (|v| < 1e12). */
function sebo_maliyet_sayi(mixed $v): ?float
{
    if ($v === null || $v === '') return null;
    if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric(trim($v)))) return null;
    $f = (float)$v;
    return is_finite($f) && abs($f) < 1e12 ? round($f, 4) : null;
}

/**
 * Köprü eylemi 'maliyet': paketi doğrular ve ayna tablolarını tek transaction'da yeniler.
 * @return array{recete:int,ortak:int,fiyat:int,fiyat_durum:string}
 * @throws InvalidArgumentException geçersiz paket (köprü ucu 422 döner; hiçbir şey yazılmaz)
 */
function sebo_kopru_maliyet(PDO $pdo, array $veri): array
{
    if (!sebo_maliyet_hazir($pdo)) throw new InvalidArgumentException('Maliyet tanımları aynası kurulu değil (migrate.php › SEBO Köprüsü).');
    $rec = $veri['receteler'] ?? null;
    $ort = $veri['ortak'] ?? null;
    $fiy = $veri['fiyatlar'] ?? [];
    if (!is_array($rec) || !array_is_list($rec) || count($rec) > SEBO_MALIYET_RECETE_AZAMI) throw new InvalidArgumentException('receteler listesi geçersiz.');
    if (!is_array($ort) || !array_is_list($ort) || count($ort) > SEBO_MALIYET_ORTAK_AZAMI) throw new InvalidArgumentException('ortak listesi geçersiz.');
    if (!is_array($fiy) || !array_is_list($fiy) || count($fiy) > SEBO_MALIYET_FIYAT_AZAMI) throw new InvalidArgumentException('fiyatlar listesi geçersiz.');
    $durum = (string)($veri['fiyat_durum'] ?? '');
    if (!in_array($durum, ['tamam', 'yordam_guvensiz'], true)) throw new InvalidArgumentException('fiyat_durum geçersiz.');
    $tarih = (string)($veri['tarih'] ?? '');
    $p = explode('-', $tarih);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih) || !checkdate((int)$p[1], (int)$p[2], (int)$p[0])) throw new InvalidArgumentException('tarih geçersiz.');
    $neden = mb_substr(trim((string)($veri['fiyat_neden'] ?? '')), 0, 120);

    $receteler = [];
    foreach ($rec as $i => $r) {
        if (!is_array($r)) throw new InvalidArgumentException("receteler[$i] geçersiz.");
        $tur = (string)($r['tur'] ?? '');
        $ref = sebo_maliyet_ref($r['ref'] ?? null);
        $tanim = sebo_maliyet_ref($r['tanim_ref'] ?? null);
        $stok = sebo_maliyet_ref($r['stok_ref'] ?? null);
        $miktar = sebo_maliyet_sayi($r['miktar'] ?? null);
        if (!in_array($tur, SEBO_MALIYET_RECETE_TURLERI, true) || !$ref || !$tanim || !$stok || $miktar === null || $miktar < 0) {
            throw new InvalidArgumentException("receteler[$i] alanları geçersiz.");
        }
        if (isset($receteler["$tur|$ref"])) throw new InvalidArgumentException("receteler[$i] tekrar eden REF.");
        $receteler["$tur|$ref"] = [$tur, $ref, $tanim, $stok, $miktar];
    }
    $ortak = [];
    foreach ($ort as $i => $r) {
        if (!is_array($r)) throw new InvalidArgumentException("ortak[$i] geçersiz.");
        $ref = sebo_maliyet_ref($r['ref'] ?? null);
        $stokHam = $r['stok_ref'] ?? null;
        $stok = $stokHam === null ? null : (is_numeric($stokHam) ? (int)$stokHam : false);
        $yer = $r['miktar_yeri'] ?? null;
        $yer = $yer === null ? null : (is_numeric($yer) && (int)$yer >= -9 && (int)$yer <= 99 ? (int)$yer : false);
        if (!$ref || $stok === false || $yer === false || isset($ortak[$ref])) throw new InvalidArgumentException("ortak[$i] alanları geçersiz.");
        $ortak[$ref] = [$ref, mb_substr(trim((string)($r['adi'] ?? '')), 0, 100), $stok, $yer, !empty($r['pasif']) ? 1 : 0,
                        mb_substr(trim((string)($r['grup_kodu'] ?? '')), 0, 40), mb_substr(trim((string)($r['yabanci_adi'] ?? '')), 0, 100)];
    }
    $fiyatlar = [];
    foreach ($fiy as $i => $r) {
        if (!is_array($r)) throw new InvalidArgumentException("fiyatlar[$i] geçersiz.");
        $stok = sebo_maliyet_ref($r['stok_ref'] ?? null);
        $mr = $r['maliyet_referansi'] ?? null;
        $mr = $mr === null ? null : (is_numeric($mr) && (int)$mr >= -9 && (int)$mr <= 99 ? (int)$mr : false);
        $f = $r['fiyat'] ?? null;
        $fv = $f === null ? null : sebo_maliyet_sayi($f);
        if (!$stok || $mr === false || ($f !== null && $fv === null) || isset($fiyatlar[$stok])) throw new InvalidArgumentException("fiyatlar[$i] alanları geçersiz.");
        $fiyatlar[$stok] = [$stok, $mr, $fv];
    }
    if ($durum !== 'tamam' && $fiyatlar) throw new InvalidArgumentException('Yordam güvensizken fiyat gönderilemez.');

    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM sebo_maliyet_receteleri');
    $st = $pdo->prepare('INSERT INTO sebo_maliyet_receteleri (tur, sebo_ref, tanim_ref, stok_ref, miktar, guncelleme) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($receteler as $x) $st->execute([...$x, $simdi]);
    $pdo->exec('DELETE FROM sebo_ortak_maliyet_tanimlari');
    $st = $pdo->prepare('INSERT INTO sebo_ortak_maliyet_tanimlari (sebo_ref, adi, stok_ref, miktar_yeri, pasif, grup_kodu, yabanci_adi, guncelleme) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($ortak as $x) $st->execute([...$x, $simdi]);
    // Yordam güvensizse fiyatlar GELMEZ: önceki anlık görüntü korunur (tarihi eski kalır, ekran bunu gösterir).
    if ($durum === 'tamam') {
        $pdo->exec('DELETE FROM sebo_maliyet_fiyatlari');
        $st = $pdo->prepare('INSERT INTO sebo_maliyet_fiyatlari (stok_ref, maliyet_referansi, fiyat, hesap_tarihi, guncelleme) VALUES (?, ?, ?, ?, ?)');
        foreach ($fiyatlar as $x) $st->execute([...$x, $tarih, $simdi]);
    }
    $ozet = json_encode(['recete' => count($receteler), 'ortak' => count($ortak), 'fiyat' => count($fiyatlar), 'fiyat_durum' => $durum,
                         'fiyat_neden' => $neden, 'tarih' => $tarih], JSON_UNESCAPED_UNICODE);
    sebo_kopru_state_yaz($pdo, 'maliyet', count($receteler) + count($ortak) + count($fiyatlar), true, mb_substr((string)$ozet, 0, 255));
    $pdo->commit();
    return ['recete' => count($receteler), 'ortak' => count($ortak), 'fiyat' => count($fiyatlar), 'fiyat_durum' => $durum];
}

/**
 * Ekran/izleme için son paket durumu. @return array{var:bool,son:?string,recete:int,ortak:int,fiyat:int,fiyat_durum:string,fiyat_neden:string,tarih:string}
 */
function sebo_maliyet_durum(PDO $pdo): array
{
    $o = ['var' => false, 'son' => null, 'recete' => 0, 'ortak' => 0, 'fiyat' => 0, 'fiyat_durum' => '', 'fiyat_neden' => '', 'tarih' => ''];
    try {
        $st = $pdo->prepare('SELECT son_damga, ozet FROM sebo_sync_state WHERE kapsam = ?');
        $st->execute(['maliyet']);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $o;
    }
    if (!$r) return $o;
    $z = json_decode((string)$r['ozet'], true);
    $z = is_array($z) ? $z : [];
    return ['var' => true, 'son' => $r['son_damga'] !== null ? (string)$r['son_damga'] : null, 'recete' => (int)($z['recete'] ?? 0), 'ortak' => (int)($z['ortak'] ?? 0),
            'fiyat' => (int)($z['fiyat'] ?? 0), 'fiyat_durum' => (string)($z['fiyat_durum'] ?? ''), 'fiyat_neden' => (string)($z['fiyat_neden'] ?? ''), 'tarih' => (string)($z['tarih'] ?? '')];
}
