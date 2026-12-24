<?php
// =========================================================
// config/sebo_palet_duzelt_core.php — Palet Fişleri'nde yapılan DÜZELTME / SİLME'nin SEBO karşılığı (include-only; yalnız OKUR ve yük üretir)
//
// SEBO'ya bağlı bir palet fişi (sebo_palet_bag) bizde değişince SEBO'ya gidecek FARKI çıkarır:
//   bizdeki kayıt (loading_records + loading_pallets) ↔ SEBO aynası (sebo_palet_fisleri + sebo_palet_detaylari).
// Yük yalnız değişen alanları taşır: alan → ['eski' => SEBO'daki değer, 'yeni' => yazılacak değer]. Ajan 'eski'yi SEBO'da yeniden
// doğrular; arada SEBO'da değişmişse yazmaz (çakışma). Kuyruğa koymak ve yazmak bu dosyanın işi DEĞİLDİR.
//
// Kurallar gerçek SEBO programının palet fişi ekranından (2026-12-24 doğrulandı; docs/SEBO_GERCEK_PROGRAM.md):
//   - Araca yüklenmiş (YUKLEME_REF > 0) fiş düzeltilemez / iptal edilemez. İptal edilmiş fiş düzeltilemez.
//   - Müşteri, palet, tarih zorunlu · adet > 0 · safi < 0 olamaz.
//   - Satır darası = yuvarla(adet × ambalaj darası + yuvarla(palet darası ÷ toplam daralı × satır daralısı)); safi = daralı − dara.
//     Kilo, adet, ambalaj ya da palet değişince fişin TÜM satırları yeniden hesaplanır.
//   - Kart değişince dara SEBO kartının ağırlığından alınır; kart değişmediyse fişteki dara anlık görüntüsü korunur.
//   - Silme SEBO'da iki adımdır; bizdeki "Sil" SEBO'da İPTAL'dir (kayıt satırı durur, detayları SEBO tetikleyicisi siler).
// Eşleme varsayımı YOK: yeni seçilen kartın birincil SEBO eşlemesi yoksa hata. Değişmeyen kart kendi SEBO REF'inde kalır.
// Test: php scripts/sebo_palet_duzelt_smoke.php · php scripts/sebo_palet_duzelt_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_palet_esleme.php';
require_once __DIR__ . '/sebo_gonderim_core.php';
require_once __DIR__ . '/buyuk_harf.php';

/** loading_records satırının bağlı olduğu SEBO palet fişi REF'i ya da null (bağsız / eşlenmemiş). */
function sebo_pd_ref(PDO $pdo, int $rid): ?int
{
    if (!sebo_pe_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT sebo_ref FROM sebo_palet_bag WHERE loading_record_id = ?');
    $st->execute([$rid]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/**
 * SEBO programının satır hesabı. Satırlar: adet, daralı (tam sayı kg), ambalaj darası. Palet darası daralıya oranla dağıtılır.
 * @param list<array{adet:int,darali:float,amb_dara:float}> $satirlar
 * @return list<array{dara:int,safi:int}>
 */
function sebo_pd_hesapla(array $satirlar, float $pltDara): array
{
    $top = array_sum(array_column($satirlar, 'darali'));
    $oran = ($pltDara > 0 && $top > 0) ? round($pltDara / $top, 10) : 0.0;
    $o = [];
    foreach ($satirlar as $s) {
        $dara = (int)round($s['amb_dara'] * $s['adet'] + round($oran * $s['darali']));
        $o[] = ['dara' => $dara, 'safi' => (int)round($s['darali'] - $dara)];
    }
    return $o;
}

/** SEBO fişi (ayna) şu an değiştirilebilir mi? Değilse kullanıcıya gösterilecek neden. */
function sebo_pd_engel(?array $fis): ?string
{
    if ($fis === null) return "Bu fiş SEBO'dan henüz okunmadı; birkaç saniye sonra yeniden deneyin.";
    if ((int)$fis['silindi'] === 1) return "Bu fiş SEBO'da silinmiş.";
    if ((int)$fis['iptal'] === 1) return "Bu fiş SEBO'da iptal edilmiş; değiştirilemez.";
    if ((int)($fis['yukleme_ref'] ?? 0) > 0) return "Bu fiş SEBO'da araca yüklenmiş; önce araç yüklemesinden çıkarılmalı.";
    return null;
}

/** @return array{fis:?array<string,mixed>,detay:list<array<string,mixed>>} SEBO aynasındaki fiş */
function sebo_pd_ayna(PDO $pdo, int $seboRef): array
{
    $st = $pdo->prepare('SELECT * FROM sebo_palet_fisleri WHERE sebo_ref = ?');
    $st->execute([$seboRef]);
    $f = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st = $pdo->prepare('SELECT * FROM sebo_palet_detaylari WHERE belge_ref = ? ORDER BY sebo_ref');
    $st->execute([$seboRef]);
    return ['fis' => $f, 'detay' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

/** Gönderen kullanıcının SEBO adı; yoksa InvalidArgumentException. */
function sebo_pd_kullanici(PDO $pdo, int $uid): string
{
    $k = sebo_gonderim_kullanici($pdo, $uid);
    if ($k === null) throw new InvalidArgumentException('Kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    if (mb_strlen($k) > SEBO_YAZMA_SINIR['user_name']) throw new InvalidArgumentException('SEBO kullanıcı adı 10 karakterden uzun.');
    return $k;
}

/** SEBO fişinin bizdeki kaydı ve satırları (satır anahtarı = SEBO detay REF'i). @return array{kayit:array<string,mixed>,satir:array<int,array<string,mixed>>} */
function sebo_pd_yerel(PDO $pdo, int $seboRef): array
{
    $st = $pdo->prepare('SELECT r.* FROM sebo_palet_bag b JOIN loading_records r ON r.id = b.loading_record_id WHERE b.sebo_ref = ?');
    $st->execute([$seboRef]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new InvalidArgumentException('Bu SEBO fişinin bizde kaydı yok.');
    $st = $pdo->prepare('SELECT p.*, s.sebo_detay_ref FROM loading_pallets p LEFT JOIN sebo_palet_bag_satir s ON s.loading_pallet_id = p.id AND s.sebo_ref = ?
        WHERE p.loading_record_id = ?');
    $st->execute([$seboRef, (int)$r['id']]);
    $yerel = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if ($p['sebo_detay_ref'] === null) throw new InvalidArgumentException("Fişte SEBO'da olmayan bir satır var; satır ekleme SEBO'ya henüz yazılamıyor.");
        $yerel[(int)$p['sebo_detay_ref']] = $p;
    }
    return ['kayit' => $r, 'satir' => $yerel];
}

/**
 * Bizdeki kaydın (kaydedilmiş hâli) SEBO'dan farkı. Fark yoksa null.
 * $once = kaydetmeden ÖNCEKİ hâl (sebo_pd_yerel): verilirse yalnız bu kaydetmede değişen alanlar yüke girer. Kartın adı ya da eşlemesi
 * sonradan değişmiş, yazma kapalıyken yalnız bizde düzeltilmiş alanlar kullanıcının haberi olmadan SEBO'ya gitmez.
 * $bekleyen = köprünün henüz almadığı önceki yük: alanları korunur.
 * @return array<string,mixed>|null yük (sebo_palet_duzelt_yuk_dogrula biçimi)
 * @throws InvalidArgumentException SEBO'ya yazılamaz (mesaj kullanıcıya gösterilir)
 */
function sebo_pd_fark(PDO $pdo, int $seboRef, int $uid, ?array $once = null, ?array $bekleyen = null): ?array
{
    ['fis' => $f, 'detay' => $detay] = sebo_pd_ayna($pdo, $seboRef);
    if (($e = sebo_pd_engel($f)) !== null) throw new InvalidArgumentException($e);
    if (!$detay) throw new InvalidArgumentException("SEBO fişinde ürün satırı yok.");

    ['kayit' => $r, 'satir' => $yerel] = sebo_pd_yerel($pdo, $seboRef);
    foreach ($detay as $d) if (!isset($yerel[(int)$d['sebo_ref']])) throw new InvalidArgumentException("SEBO fişindeki bir satır bizde yok; satır silme SEBO'ya henüz yazılamıyor.");

    // --- Kartlar: şu anki SEBO REF'inin bizdeki karşılığı aynıysa kart DEĞİŞMEMİŞTİR (birden çok SEBO kartı aynı karta bağlı olabilir) ---
    $istek = ['cari' => [], 'palet' => [], 'stok' => [], 'ambalaj' => []];
    $ekle = static function (string $t, mixed $v) use (&$istek): void { if ((int)($v ?? 0) !== 0) $istek[$t][(string)(int)$v] = true; };
    $ekle('cari', $f['cari_ref']); $ekle('palet', $f['palet_ref']);
    foreach ($detay as $d) { $ekle('cari', $d['cari_ref']); $ekle('stok', $d['stok_ref']); $ekle('ambalaj', $d['ambalaj_ref']); }
    $kart = sebo_pe_kartlar($pdo, $istek);
    $su = static fn(string $t, mixed $v): array => $kart[$t][(string)(int)($v ?? 0)] ?? ['id' => null, 'ad' => ''];
    $sec = [];
    $yeniKart = static function (string $t, ?int $id, string $etiket) use ($pdo, &$sec): array {
        if ($id === null || $id <= 0) throw new InvalidArgumentException("$etiket boş bırakılamaz (SEBO'da zorunlu).");
        $sec[$t] ??= sebo_gonderim_secenekler($pdo, $t);
        $k = $sec[$t][$id] ?? null;
        if ($k === null || $k['sebo_ref'] === null) throw new InvalidArgumentException("$etiket için birincil SEBO eşlemesi yok (SEBO Eşleme ekranından eşleyin).");
        return $k;
    };
    $adla = static function (string $tablo, string $kolon, string $ad, string $etiket, string $ek = '') use ($pdo): int {
        $st = $pdo->prepare("SELECT id FROM $tablo WHERE $kolon = ? AND aktif = 1$ek LIMIT 2");
        $st->execute([$ad]);
        $id = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($id) !== 1) throw new InvalidArgumentException($id ? "$etiket adıyla birden çok kart var: $ad" : "$etiket kartı bulunamadı: $ad");
        return (int)$id[0];
    };
    $ayni = static fn(mixed $a, mixed $b): bool => tr_buyuk(trim((string)$a)) === tr_buyuk(trim((string)$b));

    /** Alan bu kaydetmede değişti mi (ya da bekleyen işte var mı)? $dref 0 = başlık */
    $dokundu = static function (string $alan, mixed $simdi, mixed $onceki, int $dref = 0) use ($once, $bekleyen): bool {
        if ($once === null) return true;
        $bek = $dref === 0 ? ($bekleyen['degisen'] ?? []) : ($bekleyen['detay'][$dref] ?? []);
        if (isset($bek[$alan])) return true;
        return is_numeric($simdi) && is_numeric($onceki) ? abs((float)$simdi - (float)$onceki) > 0.0005 : trim((string)$simdi) !== trim((string)$onceki);
    };
    $rOnce = $once['kayit'] ?? [];

    $b = [];
    $koy = static function (array &$hedef, string $alan, mixed $eski, mixed $yeni): void { $hedef[$alan] = ['eski' => $eski, 'yeni' => $yeni]; };
    if ((string)$r['tarih'] !== (string)$f['tarih'] && $dokundu('tarih', $r['tarih'], $rOnce['tarih'] ?? null)) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$r['tarih']);
        if (!$dt || $dt->format('Y-m-d') !== (string)$r['tarih'] || (int)$dt->format('Y') < 2000) throw new InvalidArgumentException('Geçersiz tarih.');
        $koy($b, 'tarih', $f['tarih'], $r['tarih']);
    }
    $ilk = $yerel[(int)$detay[0]['sebo_ref']];
    $ilkOnce = $once['satir'][(int)$detay[0]['sebo_ref']] ?? [];
    foreach ([['parti_no', $r['parti_no'], 'Parti no', $rOnce['parti_no'] ?? ''], ['aciklama', $ilk['aciklama1'] ?? '', 'Açıklama-1', $ilkOnce['aciklama1'] ?? ''],
        ['aciklama2', $ilk['aciklama2'] ?? '', 'Açıklama-2', $ilkOnce['aciklama2'] ?? '']] as [$alan, $yeni, $etiket, $onceki]) {
        if ($ayni($f[$alan], $yeni) || !$dokundu($alan, $yeni, $onceki)) continue;
        $y = trim((string)$yeni);
        if (mb_strlen($y) > SEBO_YAZMA_SINIR[$alan]) throw new InvalidArgumentException("$etiket SEBO'da en çok " . SEBO_YAZMA_SINIR[$alan] . ' karakter olabilir.');
        if (preg_match('/[\x00-\x1F\x7F]/u', $y)) throw new InvalidArgumentException("$etiket tek satır olmalı (SEBO).");
        $koy($b, $alan, (string)$f[$alan], $y);
    }
    if (!$ayni($su('cari', $f['cari_ref'])['ad'], $r['firma']) && $dokundu('cari_ref', $r['firma'], $rOnce['firma'] ?? '')) {
        $koy($b, 'cari_ref', (int)$f['cari_ref'], $yeniKart('cari', $adla('cari_kartlar', 'unvan', (string)$r['firma'], 'Müşteri'), 'Müşteri')['sebo_ref']);
    }
    $agirlik = static function (array $k, string $etiket, int $ondalik): string {
        if ($k['agirlik'] === null) throw new InvalidArgumentException("$etiket kartının SEBO'da ağırlığı yok; darası hesaplanamıyor.");
        return number_format((float)$k['agirlik'], $ondalik, '.', '');
    };
    $pltDara = (float)($f['plt_dara'] ?? 0);
    $hesap = false;
    $pid = $ilk['palet_stok_id'] !== null ? (int)$ilk['palet_stok_id'] : null;
    if ($su('palet', $f['palet_ref'])['id'] !== $pid && $dokundu('palet_ref', $pid, $ilkOnce['palet_stok_id'] ?? null)) {
        $k = $yeniKart('palet', $pid, 'Palet');
        $koy($b, 'palet_ref', (int)$f['palet_ref'], $k['sebo_ref']);
        $yd = $agirlik($k, 'Palet', 4);
        if (abs((float)$yd - $pltDara) > 0.00005) $koy($b, 'plt_dara', $f['plt_dara'], $yd);
        $pltDara = (float)$yd;
        $hesap = true;
    }

    $fark = []; $satir = [];
    foreach ($detay as $i => $d) {
        $dref = (int)$d['sebo_ref']; $p = $yerel[$dref]; $po = $once['satir'][$dref] ?? []; $n = count($detay) > 1 ? 'Satır ' . ($i + 1) . ': ' : '';
        $x = [];
        $mid = $p['mustahsil_id'] !== null ? (int)$p['mustahsil_id'] : null;
        if ($su('cari', $d['cari_ref'])['id'] !== $mid && $dokundu('cari_ref', $mid, $po['mustahsil_id'] ?? null, $dref)) $koy($x, 'cari_ref', $d['cari_ref'] === null ? null : (int)$d['cari_ref'], $yeniKart('cari', $mid, $n . 'Müstahsil')['sebo_ref']);
        if (!$ayni($su('stok', $d['stok_ref'])['ad'], $p['urun_cinsi']) && $dokundu('stok_ref', $p['urun_cinsi'], $po['urun_cinsi'] ?? '', $dref)) {
            $koy($x, 'stok_ref', (int)$d['stok_ref'], $yeniKart('stok', $adla('stok_kartlar', 'ad', (string)$p['urun_cinsi'], $n . 'Ürün', " AND tip = 'urun'"), $n . 'Ürün')['sebo_ref']);
        }
        $ambDara = (float)($d['amb_dara'] ?? 0);
        $kid = $p['kasa_stok_id'] !== null ? (int)$p['kasa_stok_id'] : null;
        if ($su('ambalaj', $d['ambalaj_ref'])['id'] !== $kid && $dokundu('ambalaj_ref', $kid, $po['kasa_stok_id'] ?? null, $dref)) {
            $k = $yeniKart('ambalaj', $kid, $n . 'Ambalaj');
            $koy($x, 'ambalaj_ref', (int)$d['ambalaj_ref'], $k['sebo_ref']);
            $yd = $agirlik($k, $n . 'Ambalaj', 2);
            if (abs((float)$yd - $ambDara) > 0.005) $koy($x, 'amb_dara', $d['amb_dara'], $yd);
            $ambDara = (float)$yd;
            $hesap = true;
        }
        // Dokunulmayan kilo / adet SEBO'daki değerdir: dara onun üzerinden hesaplanır.
        $adet = $dokundu('adet', $p['kasa_adeti'], $po['kasa_adeti'] ?? null, $dref) ? (int)$p['kasa_adeti'] : (int)round((float)$d['adet']);
        $darali = round((float)($dokundu('darali', $p['brut_kg'], $po['brut_kg'] ?? null, $dref) ? $p['brut_kg'] : $d['darali']), 3);
        if ($adet <= 0 || $adet > SEBO_YAZMA_SINIR['adet_azami']) throw new InvalidArgumentException($n . 'Kasa adedi sıfırdan büyük olmalı.');
        if ($darali <= 0 || $darali > SEBO_YAZMA_SINIR['kg_azami']) throw new InvalidArgumentException($n . 'Brüt kilo sıfırdan büyük olmalı.');
        if ($adet !== (int)round((float)$d['adet'])) { $koy($x, 'adet', (int)round((float)$d['adet']), $adet); $hesap = true; }
        if (abs($darali - (float)$d['darali']) > 0.0005) { $koy($x, 'darali', $d['darali'], number_format($darali, 4, '.', '')); $hesap = true; }
        $fark[$dref] = $x;
        $satir[] = ['adet' => $adet, 'darali' => $darali, 'amb_dara' => $ambDara];
    }
    if ($hesap) {
        foreach (sebo_pd_hesapla($satir, $pltDara) as $i => $s) {
            $d = $detay[$i];
            if ($s['safi'] < 0) throw new InvalidArgumentException('Dara, brüt kilodan büyük olamaz.');
            foreach (['dara', 'safi'] as $k) {
                if (abs($s[$k] - (float)$d[$k]) > 0.00005) $koy($fark[(int)$d['sebo_ref']], $k, $d[$k], number_format($s[$k], 4, '.', ''));
            }
        }
    }
    $fark = array_filter($fark);
    if (!$b && !$fark) return null;
    return sebo_palet_duzelt_yuk_dogrula(['islem' => 'duzelt', 'hedef_ref' => $seboRef, 'belge_no' => (int)$f['belge_no'], 'user_name' => sebo_pd_kullanici($pdo, $uid),
        'degisen' => $b, 'satirlar' => array_map(static fn(array $d): int => (int)$d['sebo_ref'], $detay), 'detay' => $fark]);
}

/**
 * Bizde silinen fişin SEBO karşılığı: İPTAL. Satırlar da taşınır: SEBO'da satır eklenmiş / çıkarılmışsa ajan iptal etmez.
 * @throws InvalidArgumentException
 */
function sebo_pd_iptal(PDO $pdo, int $seboRef, int $uid): array
{
    ['fis' => $f, 'detay' => $detay] = sebo_pd_ayna($pdo, $seboRef);
    if (($e = sebo_pd_engel($f)) !== null) throw new InvalidArgumentException($e);
    return sebo_palet_duzelt_yuk_dogrula(['islem' => 'iptal', 'hedef_ref' => $seboRef, 'belge_no' => (int)$f['belge_no'], 'user_name' => sebo_pd_kullanici($pdo, $uid),
        'degisen' => [], 'satirlar' => array_map(static fn(array $d): int => (int)$d['sebo_ref'], $detay), 'detay' => []]);
}
