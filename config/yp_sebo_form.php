<?php
// =========================================================
// config/yp_sebo_form.php — v691: SEBO'ya bağlı kayıtlarda Kayıt Düzenle (eski ekran, kutu içleri SEBO kartlarından)
//
// SEBO formu = SEBO araç yüklemesi başlık kaydı (sebo_yukleme_kayit) ya da SEBO palet fişinden açılmış kayıt (sebo_palet_bag).
//   · Ekran eskisi gibi: palet kartları, Palet Düzenle penceresi, Toplu Düzenle, Toplu Raporla.
//   · Kutu içleri SEBO'ya eşlenmiş kartlardan: Kasa Cinsi / Palet Tipi = ambalaj stok kartları (birim darası ile),
//     Ürün = ürün stok kartları, Depo = SEBO şubesine eşlenmiş depolar, Palet No = SEBO palet fişi belge no.
//     Eski Tanımlar listeleri (material_definitions firma/ürün/depo/kasa/palet) bu kayıtlarda kullanılmaz.
//   · Kaydet = bağlı loading_pallets satırlarının YERİNDE güncellenmesi (sil-yeniden yaz yok; SEBO bağları korunur).
//     Yeni palet ekleme / palet silme SEBO'ya yazma açılınca gelir; şimdilik kabul edilmez.
//   · Hiçbir şey SEBO'ya yazılmaz (SEBO'ya gönderim ayrı modüldür ve kendi aç/kapa anahtarına bağlıdır).
// Kasa / palet sözde kimliği = -stok kartı id (syk_baslik_paletleri ile aynı kural); sunucu bunu kasa_stok_id / palet_stok_id'ye çevirir.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/sebo_yukleme_kayit.php';

/**
 * Kayıt SEBO formu mu? 'baslik' (SEBO araç yüklemesi başlığı) · 'yerel' (v693: bizde Palet Fişinden Yükle ile açılan
 * araç yükleme fişi; paletler bağlı palet fişlerinden, fiş eklenir / çıkarılır) · 'palet' (SEBO palet fişi kaydı) · null.
 */
function ypsf_tur(PDO $pdo, int $rid): ?string
{
    if ($rid <= 0) return null;
    if (syk_sebo_ref($pdo, $rid) !== null) return 'baslik';
    if (yy_baslik_mi($pdo, $rid)) return 'yerel';
    try {
        $st = $pdo->prepare('SELECT 1 FROM sebo_palet_bag WHERE loading_record_id = ? LIMIT 1');
        $st->execute([$rid]);
        return $st->fetchColumn() !== false ? 'palet' : null;
    } catch (PDOException $e) {
        return null;   // eşleme tabloları kurulu değil
    }
}

/** Formdaki paletlerin ait olduğu kayıtlar (başlıkta bağlı palet fişleri, palet fişinde kendisi). @return list<int> */
function ypsf_palet_kayitlari(PDO $pdo, int $rid, string $tur): array
{
    return ($tur === 'baslik' || $tur === 'yerel') ? syk_palet_kayitlari($pdo, $rid) : [$rid];
}

/** Stok çekirdeği + ambalaj şeması (liste ve ad okumaları ister). */
function ypsf_stok_yukle(): void
{
    if (!function_exists('palet_fisleri_ambalaj_listesi')) require_once __DIR__ . '/palet_fisleri_core.php';
    if (!function_exists('stok_hazir')) require_once __DIR__ . '/stok_core.php';
    if (!function_exists('stok_ek_hazir') && is_file(__DIR__ . '/stok_ek_sema.php')) require_once __DIR__ . '/stok_ek_sema.php';
}

/**
 * Formun paletleri: syk_kayit_paletleri() + sebo_pid (yerinde güncellenecek satır) + SEBO darası anahtarı + ek malzemeler.
 * Kasa / palet her zaman stok kartından (-id); Palet No = SEBO belge no.
 * @return list<array<string,mixed>>
 */
function ypsf_paletler(PDO $pdo, int $rid, string $tur): array
{
    return ypsf_fissiz_isaretle(ypsf_paletler_kayitlardan($pdo, ypsf_palet_kayitlari($pdo, $rid, $tur)), $tur === 'yerel' ? $rid : 0);
}

/**
 * v749: bizde açılan araç yüklemesinin KENDİ paletleri (palet fişsiz; SEBO'da paletfisi_ref = 0 satırı, ör. fason işlenen kabak, kapya biber)
 * palet fişine bağlı değildir: fis_id boşalır (kart "Palet Fişinden" sayılmaz, palet_fisleri[] ile gitmez), fissiz = 1.
 */
function ypsf_fissiz_isaretle(array $pallets, int $rid): array
{
    if ($rid <= 0) return $pallets;
    foreach ($pallets as &$p) {
        if ((int)($p['loading_record_id'] ?? 0) !== $rid) continue;
        $p['fis_id'] = 0;
        $p['fissiz'] = 1;
    }
    unset($p);
    return $pallets;
}

/**
 * v693: verilen palet fişi kayıtlarının form paletleri (ypsf_paletler ile aynı biçim + fis_id = paletin palet fişi kaydı).
 * "Palet Fişinden Yükle" penceresinde seçilen fişlerin kartları da bu biçimle gelir.
 * @param list<int> $ids
 * @return list<array<string,mixed>>
 */
function ypsf_paletler_kayitlardan(PDO $pdo, array $ids): array
{
    if (!$ids) return [];
    $rows = syk_kayit_paletleri($pdo, $ids);
    try {
        $malzemeler = syk_palet_malzemeleri($pdo, array_column($rows, 'id'), false);
    } catch (PDOException $e) {
        $malzemeler = [];
    }
    foreach ($rows as &$p) {
        $ks = (int)($p['kasa_stok_id'] ?? 0);
        $ps = (int)($p['palet_stok_id'] ?? 0);
        if ($ks > 0) $p['kasa_cinsi_id'] = -$ks;
        if ($ps > 0) $p['palet_tipi_id'] = -$ps;
        if ($ks <= 0 && (int)($p['kasa_cinsi_id'] ?? 0) > 0) $p['kasa_cinsi_id'] = '';   // eski tanım kimliği listede yok
        if ($ps <= 0 && (int)($p['palet_tipi_id'] ?? 0) > 0) $p['palet_tipi_id'] = '';
        $p['sebo_pid'] = (int)$p['id'];
        $p['fis_id'] = (int)$p['loading_record_id'];
        $p['sebo_dara'] = (float)($p['dara_kg'] ?? 0);
        $p['sebo_anahtar'] = ypsf_dara_anahtari($p['kasa_adeti'] ?? 0, $p['kasa_cinsi_id'] ?? '', $p['palet_tipi_id'] ?? '');
        $p['materials'] = $malzemeler[(int)$p['id']] ?? [];
    }
    unset($p);
    return $rows;
}

/** Dara bu üç değer değişmedikçe SEBO'daki (kayıttaki) haliyle kalır. JS'deki seboDaraAnahtari() ile aynı biçim. */
function ypsf_dara_anahtari(mixed $kasaAdeti, mixed $kasaId, mixed $paletId): string
{
    return (int)$kasaAdeti . '|' . (int)$kasaId . '|' . (int)$paletId;
}

/**
 * Pencere / Toplu Düzenle listeleri.
 * kasa / palet: [{id:-stok id, name, unit}] · urun: [ad] · depo: [ad] (SEBO şubesine eşlenmiş depolar; eşleme yoksa aktif depolar).
 * Formdaki paletlerin mevcut kartı listede yoksa (pasif kart) eklenir ki seçim boş görünmesin.
 * @return array{kasa:list<array>,palet:list<array>,urun:list<string>,depo:list<string>}
 */
function ypsf_listeler(PDO $pdo, array $pallets = []): array
{
    ypsf_stok_yukle();
    $eksi = static fn(array $l): array => array_map(static fn(array $k): array => ['id' => -(int)$k['id'], 'name' => (string)$k['name'], 'unit' => (float)$k['unit']], $l);
    $o = [
        'kasa'  => $eksi(palet_fisleri_ambalaj_listesi($pdo, 'kasa')),
        'palet' => $eksi(palet_fisleri_ambalaj_listesi($pdo, 'palet')),
        'urun'  => array_values(array_unique(array_map(static fn(array $u): string => (string)$u['name'], palet_fisleri_urun_listesi($pdo)))),
        'depo'  => ypsf_depolar($pdo),
    ];
    foreach ([['kasa', 'kasa_cinsi_id', 'kasa_cinsi_adi', 'kasa_cinsi_kg'], ['palet', 'palet_tipi_id', 'palet_tipi_adi', 'palet_tipi_kg']] as [$l, $kol, $ad, $kg]) {
        $var = array_flip(array_map(static fn(array $k): int => (int)$k['id'], $o[$l]));
        foreach ($pallets as $p) {
            $id = (int)($p[$kol] ?? 0);
            if ($id >= 0 || isset($var[$id])) continue;
            $o[$l][] = ['id' => $id, 'name' => (string)($p[$ad] ?? ''), 'unit' => (float)($p[$kg] ?? 0)];
            $var[$id] = true;
        }
    }
    return $o;
}

/** SEBO şubesine eşlenmiş depoların adları (eşleme kurulu değilse aktif depolar). @return list<string> */
function ypsf_depolar(PDO $pdo): array
{
    try {
        $st = $pdo->query("SELECT DISTINCT d.ad FROM depolar d
            JOIN sebo_esleme e ON e.tur = 'sube' AND e.yerel_tablo = 'depolar' AND e.yerel_id = d.id
            ORDER BY d.ad");
        $l = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($l) return $l;
    } catch (PDOException $e) { /* eşleme tablosu yok */ }
    try {
        return array_map('strval', $pdo->query('SELECT ad FROM depolar WHERE aktif = 1 ORDER BY ad')->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return [];
    }
}

/** Stok kartını adı ve birim darasıyla okur (değişmeyen eşlenmiş kasa/palet kartı için). */
function ypsf_stok_kart(PDO $pdo, int $id): ?array
{
    if ($id <= 0) return null;
    try {
        $st = $pdo->prepare('SELECT id, ad, birim_dara_kg FROM stok_kartlar WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return null;
    }
    return $r ? ['id' => (int)$r['id'], 'name' => (string)$r['ad'], 'unit' => palet_fisleri_birim($r['birim_dara_kg'])] : null;
}

/**
 * Gönderilen paletleri bağlı satırlara eşler ve doğrular (yazmaz).
 * Her gönderilen palet formdaki bir SEBO satırına (sebo_pid) karşılık gelmeli; yeni palet ya da başka kayda ait satır reddedilir.
 * Formdan düşen satır silinmez (aynen kalır).
 * @param array<mixed> $raw  $_POST['pallets']
 * @param array<string,mixed> $record  normalize edilmiş başlık alanları (urun / urun_cesidi boş paletleri doldurmak için)
 * @return array{0:list<array<string,mixed>>,1:list<string>} [güncellenecek satırlar, hatalar]
 */
function ypsf_hazirla(PDO $pdo, int $rid, string $tur, array $raw, array $record, ?array $kayitlar = null): array
{
    ypsf_stok_yukle();
    // Yerel yüklemede formda seçilen palet fişleri (henüz bağlanmamış olabilir) geçerli kümedir.
    $ids = $kayitlar !== null ? array_values(array_unique(array_map('intval', $kayitlar))) : ypsf_palet_kayitlari($pdo, $rid, $tur);
    // v749: yerel yüklemenin kendi (palet fişsiz) paletleri de formdadır: yerinde güncellenir, formdan düşen silinir, sebo_pid'siz satır yeni palettir.
    $yerel = $tur === 'yerel';
    if ($yerel && $rid > 0 && !in_array($rid, $ids, true)) $ids[] = $rid;
    [$w, $par] = syk_in($ids, 'loading_record_id');
    $st = $pdo->prepare("SELECT * FROM loading_pallets WHERE $w");
    $st->execute($par);
    $mevcut = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(int)$r['id']] = $r;
    $eskiMat = [];   // değişiklik tespiti için: palet id → "malzeme:miktar|…"
    if ($mevcut) {
        try {
            [$wm, $pm] = syk_in(array_keys($mevcut), 'loading_pallet_id');
            $sm = $pdo->prepare("SELECT loading_pallet_id, material_id, quantity FROM pallet_materials WHERE $wm ORDER BY material_id");
            $sm->execute($pm);
            foreach ($sm->fetchAll(PDO::FETCH_ASSOC) as $r) $eskiMat[(int)$r['loading_pallet_id']][] = (int)$r['material_id'] . ':' . round((float)$r['quantity'], 3);
        } catch (PDOException $e) { /* malzeme tablosu yok */ }
    }

    $urunler = [];
    foreach (palet_fisleri_urun_listesi($pdo) as $u) $urunler[palet_fisleri_fold((string)$u['name'])] = (string)$u['name'];
    $depolar = array_flip(ypsf_depolar($pdo));

    $hata = [];
    $out = [];
    $gorulen = [];
    $n = 0;
    foreach ($raw as $rp) {
        if (!is_array($rp)) continue;
        $n++;
        $pid = (int)($rp['sebo_pid'] ?? 0);
        $yeni = $yerel && $pid <= 0;   // v749: palet fişsiz yeni palet (yalnız bizde açılan araç yüklemesinde)
        if (!$yeni && ($pid <= 0 || !isset($mevcut[$pid]))) {
            $hata[] = $yerel
                ? "Palet $n: bu palet yüklemede bulunamadı (sayfayı yenileyip yeniden deneyin)."
                : "Palet $n: bu kayıtta yeni palet eklenemez (paletler SEBO palet fişlerinden gelir; ekleme SEBO'ya yazma açılınca gelir).";
            continue;
        }
        if (!$yeni && isset($gorulen[$pid])) { $hata[] = "Palet $n: aynı palet iki kez gönderildi (Toplu Düzenle'de palet sayısı 1 olmalı)."; continue; }
        if (!$yeni) $gorulen[$pid] = true;
        $m = $yeni ? YPSF_BOS_PALET + ['loading_record_id' => $rid] : $mevcut[$pid];
        $kendi = $yerel && (int)$m['loading_record_id'] === $rid;   // yüklemenin kendi paleti (yeni ya da kayıtlı)
        $ka = max(0, min(1000000, intval_safe($rp['kasa_adeti'] ?? 0)));
        $br = max(0.0, min(999999999.0, parse_decimal($rp['brut_kg'] ?? 0)));

        // Kasa / palet: -stok id → stok kartı (değişmeyen pasif kart da kabul)
        $kart = static function (string $kod, mixed $v, int $mevcutId) use ($pdo, $n, &$hata): ?array {
            $id = -(int)$v;
            if ($id <= 0) return null;
            // Değişmeyen kart (SEBO eşlemesinden gelen) ambalaj tipi tanımlı olmasa da kabul edilir.
            $k = $id === $mevcutId ? ypsf_stok_kart($pdo, $id) : palet_fisleri_ambalaj_kart($pdo, $id, $kod, $mevcutId > 0 ? $mevcutId : null);
            if ($k === null) $hata[] = "Palet $n: " . ($kod === 'kasa' ? 'kasa cinsi' : 'palet tipi') . ' stok kartı bulunamadı ya da pasif.';
            return $k;
        };
        $kasa = $kart('kasa', $rp['kasa_cinsi_id'] ?? '', (int)($m['kasa_stok_id'] ?? 0));
        $palet = $kart('palet', $rp['palet_tipi_id'] ?? '', (int)($m['palet_stok_id'] ?? 0));
        if ($kasa === null && ((int)($m['kasa_stok_id'] ?? 0) > 0 || ($kendi && -(int)($rp['kasa_cinsi_id'] ?? 0) <= 0))) $hata[] = "Palet $n: kasa cinsi seçilmeli.";
        if ($kendi && $ka <= 0) $hata[] = "Palet $n: kasa adeti zorunludur.";

        // Dara: kasa adeti / kasa / palet değişmediyse kayıttaki (SEBO'daki) dara kalır; değiştiyse stok kartı birim daralarıyla.
        $eskiAnahtar = ypsf_dara_anahtari($m['kasa_adeti'] ?? 0, -(int)($m['kasa_stok_id'] ?? 0), -(int)($m['palet_stok_id'] ?? 0));
        $yeniAnahtar = ypsf_dara_anahtari($ka, $kasa !== null ? -$kasa['id'] : 0, $palet !== null ? -$palet['id'] : 0);
        if ($eskiAnahtar !== $yeniAnahtar) {
            // Eski (stok kartı olmayan) kasa / palet tanımlı satırda dara yeniden hesaplanacaksa kart seçilmeli; yoksa o pay sessizce düşerdi.
            if ($kasa === null && $ka > 0 && (int)($m['kasa_cinsi_id'] ?? 0) > 0) $hata[] = "Palet $n: dara yeniden hesaplanacak; kasa cinsi stok kartı seçilmeli.";
            if ($palet === null && (int)($m['palet_tipi_id'] ?? 0) > 0) $hata[] = "Palet $n: dara yeniden hesaplanacak; palet tipi stok kartı seçilmeli.";
        }
        $dara = $eskiAnahtar === $yeniAnahtar
            ? (float)$m['dara_kg']
            : round($ka * (float)($kasa['unit'] ?? 0) + (float)($palet['unit'] ?? 0), 3);
        if ($br > 0 && $dara > $br) $hata[] = "Palet $n: dara (" . fmt_kg($dara) . ') brüt ağırlıktan büyük olamaz.';
        if ($br <= 0) $hata[] = "Palet $n: Brüt KG zorunludur.";

        // Ürün: ürün stok kartı adı (değişmeyen eski yazım korunur)
        $uc = trim((string)($rp['urun_cinsi'] ?? ''));
        // v693: yerel araç yüklemesinde fişler farklı ürünlerden olabilir; başlığın ürünü/çeşidi palet fişine yazılmaz.
        if ($uc === '') $uc = (string)($m['urun_cinsi'] ?? '') !== '' ? (string)$m['urun_cinsi'] : ($tur === 'yerel' ? '' : (string)($record['urun'] ?? ''));
        if (palet_fisleri_fold($uc) !== palet_fisleri_fold((string)($m['urun_cinsi'] ?? ''))) {
            if (!isset($urunler[palet_fisleri_fold($uc)])) $hata[] = "Palet $n: ürün “" . $uc . '” ürün stok kartlarında yok.';
            else $uc = $urunler[palet_fisleri_fold($uc)];
        } else {
            $uc = (string)$m['urun_cinsi'];
        }

        // Depo: SEBO şubesine eşlenmiş depo (değişmeyen eski değer korunur)
        $dp = trim((string)($rp['depo'] ?? ''));
        if ($dp !== (string)($m['depo'] ?? '') && $dp !== '' && !isset($depolar[$dp])) $hata[] = "Palet $n: depo “" . $dp . '” SEBO depoları arasında yok.';
        if ($kendi) {
            if ($uc === '') $hata[] = "Palet $n: ürün seçilmeli.";
            if ($dp === '' && (string)($m['depo'] ?? '') === '') $hata[] = "Palet $n: depo seçilmeli (Genel Bilgiler › Depo).";
        }
        $pno = $kendi ? mb_substr(trim((string)($rp['palet_no'] ?? '')), 0, 50, 'UTF-8') : (string)($m['palet_no'] ?? '');
        if ($kendi && $pno === '') $pno = (string)$n;

        $cs = trim((string)($rp['urun_cesidi'] ?? ''));
        $cs = $cs !== '' ? mb_substr(tr_upper($cs), 0, 150, 'UTF-8') : ($tur === 'yerel' ? (string)($m['urun_cesidi'] ?? '') : (string)($record['urun_cesidi'] ?? ''));

        // Ek malzemeler (yerel stok takibi; SEBO'da karşılığı yok)
        $mats = [];
        if (!empty($rp['materials']) && is_array($rp['materials'])) {
            foreach ($rp['materials'] as $mt) {
                $mid = (int)($mt['material_id'] ?? 0);
                $q = parse_decimal($mt['quantity'] ?? 1);
                if ($mid > 0 && $q > 0) $mats[] = ['material_id' => $mid, 'quantity' => $q, 'total_dara_kg' => 0.0];
            }
        }

        $yeniMat = array_map(static fn(array $x): string => $x['material_id'] . ':' . round((float)$x['quantity'], 3), $mats);
        sort($yeniMat);
        $eski = $eskiMat[$pid] ?? [];
        sort($eski);
        $depoYeni = $dp !== '' ? $dp : (string)($m['depo'] ?? '');
        $sizeYeni = mb_substr(trim((string)($rp['size'] ?? '')), 0, 50, 'UTF-8');
        // SEBO palet fişinde karşılığı olan değerler; kalanlar (çeşit, size, işlendi, ek malzeme) yalnız bizdedir.
        $seboDegisti = (int)$m['kasa_adeti'] !== $ka || abs((float)$m['brut_kg'] - $br) > 0.0005 || abs((float)$m['dara_kg'] - $dara) > 0.0005
            || (int)($m['kasa_stok_id'] ?? 0) !== (int)($kasa['id'] ?? 0) || (int)($m['palet_stok_id'] ?? 0) !== (int)($palet['id'] ?? 0)
            || (string)$m['urun_cinsi'] !== mb_substr($uc, 0, 150, 'UTF-8') || (string)($m['depo'] ?? '') !== $depoYeni;
        $seboDegisti = $seboDegisti || $yeni || ($kendi && (string)($m['palet_no'] ?? '') !== $pno);
        $degisti = $seboDegisti || (string)($m['urun_cesidi'] ?? '') !== $cs || (string)($m['size'] ?? '') !== $sizeYeni || (int)!empty($m['islendi']) !== (int)!empty($rp['islendi']) || $eski !== $yeniMat;
        $out[] = [
            'yeni' => $yeni, 'kendi' => $kendi, 'palet_no' => $pno, 'sira_no' => $n,
            'degisti' => $degisti, 'sebo_degisti' => $seboDegisti, 'eski_depo' => $yeni ? $depoYeni : (string)($m['depo'] ?? ''),
            'id' => $pid, 'kasa_adeti' => $ka, 'brut_kg' => $br, 'dara_kg' => $dara, 'net_kg' => round(max(0, $br - $dara), 3),
            'kasa_stok_id' => $kasa['id'] ?? null, 'palet_stok_id' => $palet['id'] ?? null,
            'urun_cinsi' => mb_substr($uc, 0, 150, 'UTF-8'), 'urun_cesidi' => $cs, 'size' => $sizeYeni,
            'depo' => $depoYeni, 'islendi' => !empty($rp['islendi']) ? 1 : 0, 'materials' => $mats,
            'loading_record_id' => (int)$m['loading_record_id'],
        ];
    }
    // v749: yüklemenin kendi paletlerinden formdan düşenler silinir (SEBO'da da palet fişsiz satır silinir). Palet fişlerinin paletleri silinmez.
    if ($yerel && $rid > 0) {
        foreach ($mevcut as $pid => $m) {
            if ((int)$m['loading_record_id'] !== $rid || isset($gorulen[$pid])) continue;
            $out[] = ['sil' => true, 'yeni' => false, 'kendi' => true, 'id' => $pid, 'degisti' => true, 'sebo_degisti' => true,
                'depo' => (string)($m['depo'] ?? ''), 'eski_depo' => (string)($m['depo'] ?? ''), 'loading_record_id' => $rid, 'materials' => []];
        }
    }
    return [$out, $hata];
}

/** v749: yeni (palet fişsiz) paletin karşılaştırma tabanı: kayıtlı hiçbir değeri yok. */
const YPSF_BOS_PALET = ['id' => 0, 'palet_no' => '', 'kasa_adeti' => 0, 'brut_kg' => 0, 'dara_kg' => 0, 'net_kg' => 0, 'kasa_stok_id' => 0, 'palet_stok_id' => 0,
    'kasa_cinsi_id' => 0, 'palet_tipi_id' => 0, 'urun_cinsi' => '', 'urun_cesidi' => '', 'size' => '', 'depo' => '', 'islendi' => 0];

/**
 * Hazırlanan satırlardan değişenleri yerinde günceller (çağıranın transaction'ı içinde). Kilit denetimi yapmaz:
 * çağıran önce ypsf_kilit_hatasi() ile bakmalıdır. Stok kartı yazılan sütunda eski tanım kimliği (kasa_cinsi_id / palet_tipi_id) boşaltılır.
 * @param list<array<string,mixed>> $satirlar
 * @return list<int> değişen kayıt kimlikleri (sync_malzeme_kullanim için)
 */
function ypsf_yaz(PDO $pdo, array $satirlar, int $yeniKayit = 0): array
{
    require_once __DIR__ . '/yukleme_stok_kopru.php';
    $stokKolonVar = yukleme_stok_sarf_kolon_var($pdo);
    $adEsle = [];
    if ($stokKolonVar) {
        $tumMid = [];
        foreach ($satirlar as $s) {
            if (empty($s['degisti'])) continue;
            foreach ($s['materials'] as $m) $tumMid[] = (int)($m['material_id'] ?? 0);
        }
        $adEsle = yukleme_stok_material_id_esle($pdo, $tumMid);
    }

    $upd = $pdo->prepare('UPDATE loading_pallets SET kasa_adeti = ?, brut_kg = ?, dara_kg = ?, net_kg = ?, kasa_stok_id = ?, palet_stok_id = ?,
        kasa_cinsi_id = CASE WHEN ? IS NULL THEN kasa_cinsi_id ELSE NULL END, palet_tipi_id = CASE WHEN ? IS NULL THEN palet_tipi_id ELSE NULL END,
        urun_cinsi = ?, urun_cesidi = ?, size = ?, depo = ?, islendi = ? WHERE id = ?');
    $mevcutSt = $stokKolonVar
        ? $pdo->prepare('SELECT material_id, stok_kart_id FROM pallet_materials WHERE loading_pallet_id = ? AND stok_kart_id IS NOT NULL')
        : null;
    $del = $pdo->prepare('DELETE FROM pallet_materials WHERE loading_pallet_id = ?');
    $ins = $stokKolonVar
        ? $pdo->prepare('INSERT INTO pallet_materials (loading_pallet_id, material_id, stok_kart_id, quantity, total_dara_kg) VALUES (?, ?, ?, ?, ?)')
        : $pdo->prepare('INSERT INTO pallet_materials (loading_pallet_id, material_id, quantity, total_dara_kg) VALUES (?, ?, ?, ?)');
    $kayitlar = [];
    // v749: palet fişsiz paletler (yerel yüklemenin kendi satırları) — eklenir, silinir, palet no'su değişir
    $pIns = $pdo->prepare('INSERT INTO loading_pallets (loading_record_id, palet_no, kasa_adeti, size, brut_kg, dara_kg, net_kg, kasa_stok_id, palet_stok_id,
        urun_cinsi, urun_cesidi, depo, sira_no, islendi) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $pSil = $pdo->prepare('DELETE FROM loading_pallets WHERE id = ? AND loading_record_id = ?');
    $pNo = $pdo->prepare('UPDATE loading_pallets SET palet_no = ?, sira_no = ? WHERE id = ?');
    foreach ($satirlar as $i => $s) {
        if (!empty($s['sil'])) {
            $del->execute([$s['id']]);
            $pSil->execute([$s['id'], $s['loading_record_id']]);
            $kayitlar[$s['loading_record_id']] = true;
            unset($satirlar[$i]);
        } elseif (!empty($s['yeni'])) {
            $rid = $yeniKayit > 0 ? $yeniKayit : (int)$s['loading_record_id'];
            if ($rid <= 0) throw new RuntimeException('Yeni palet hangi yüklemeye ekleneceği bilinmeden yazılamaz.');
            $pIns->execute([$rid, $s['palet_no'], $s['kasa_adeti'], $s['size'], $s['brut_kg'], $s['dara_kg'], $s['net_kg'], $s['kasa_stok_id'], $s['palet_stok_id'],
                $s['urun_cinsi'], $s['urun_cesidi'], $s['depo'], $s['sira_no'], $s['islendi']]);
            $satirlar[$i]['id'] = (int)$pdo->lastInsertId();
            $satirlar[$i]['loading_record_id'] = $rid;
        } elseif (!empty($s['kendi']) && !empty($s['degisti'])) {
            $pNo->execute([$s['palet_no'], $s['sira_no'], $s['id']]);
        }
    }
    foreach ($satirlar as $s) {
        if (empty($s['degisti'])) continue;
        $upd->execute([$s['kasa_adeti'], $s['brut_kg'], $s['dara_kg'], $s['net_kg'], $s['kasa_stok_id'], $s['palet_stok_id'], $s['kasa_stok_id'], $s['palet_stok_id'],
            $s['urun_cinsi'], $s['urun_cesidi'], $s['size'], $s['depo'], $s['islendi'], $s['id']]);
        $eskiStok = [];
        if ($mevcutSt !== null) {
            $mevcutSt->execute([$s['id']]);
            foreach ($mevcutSt->fetchAll(PDO::FETCH_ASSOC) as $em) {
                $eskiStok[(int)$em['material_id']] = (int)$em['stok_kart_id'];
            }
        }
        $del->execute([$s['id']]);
        foreach ($s['materials'] as $m) {
            if ($stokKolonVar) {
                $mid = (int)$m['material_id'];
                $skId = $eskiStok[$mid] ?? ($adEsle[$mid] ?? null);
                $ins->execute([$s['id'], $mid, $skId, $m['quantity'], $m['total_dara_kg']]);
            } else {
                $ins->execute([$s['id'], $m['material_id'], $m['quantity'], $m['total_dara_kg']]);
            }
        }
        $kayitlar[$s['loading_record_id']] = true;
    }
    return array_map('intval', array_keys($kayitlar));
}

/**
 * Değişen paletlerin palet fişlerinden biri KULLANICI kilidinde ise (records.unlock gerekir) hata metni; değilse null.
 * SEBO yükleme kilidi (locked_by NULL) bilerek sayılmaz: yüklenmiş paletler araç yüklemesinin (başlığın) Kayıt Düzenle'sinden
 * düzenlenir (kullanıcı isteği v691: eski Palet Düzenle çalışsın). SEBO'ya yazılmaz; SEBO fişi değişirse SEBO kazanır.
 */
function ypsf_kilit_hatasi(PDO $pdo, array $kayitlar): ?string
{
    if (!$kayitlar || can('records.unlock')) return null;
    [$w, $par] = syk_in($kayitlar, 'id');
    $st = $pdo->prepare("SELECT COUNT(*) FROM loading_records WHERE $w AND locked_at IS NOT NULL AND locked_by IS NOT NULL");
    $st->execute($par);
    return (int)$st->fetchColumn() > 0 ? 'Paletlerden biri kilitli bir palet fişine ait (yüklendi). Değiştirmek için kilit açma yetkisi gerekir.' : null;
}

/** Formda kilitli (SEBO'dan okunan) başlık alanları. */
function ypsf_kilitli_alanlar(string $tur): array
{
    if ($tur === 'yerel') return [];   // v693: bizdeki araç yükleme fişinin başlığı bizde yazılır
    return $tur === 'baslik' ? syk_kilitli_alanlar() : ['tarih', 'firma', 'parti_no', 'urun'];
}

/**
 * Kaydet hata verince formu gönderilen değerlerle yeniden doldurur: DB'den okunan satırların üstüne sebo_pid'e göre gönderilenler.
 * @param list<array<string,mixed>> $pallets ypsf_paletler() çıktısı
 * @param array<mixed> $raw $_POST['pallets']
 */
function ypsf_gonderileni_uygula(array $pallets, array $raw): array
{
    $gelen = [];
    foreach ($raw as $rp) if (is_array($rp) && (int)($rp['sebo_pid'] ?? 0) > 0) $gelen[(int)$rp['sebo_pid']] = $rp;
    foreach ($pallets as &$p) {
        $rp = $gelen[(int)($p['sebo_pid'] ?? 0)] ?? null;
        if ($rp === null) continue;
        foreach (['kasa_adeti', 'brut_kg', 'kasa_cinsi_id', 'palet_tipi_id', 'urun_cinsi', 'urun_cesidi', 'size', 'depo'] as $k)
            if (array_key_exists($k, $rp) && !is_array($rp[$k])) $p[$k] = (string)$rp[$k];
        if (isset($p['kasa_adeti'])) $p['kasa_adeti'] = intval_safe($p['kasa_adeti']);
        if (isset($p['brut_kg'])) $p['brut_kg'] = parse_decimal($p['brut_kg']);
        $p['islendi'] = !empty($rp['islendi']) ? 1 : 0;
    }
    unset($p);
    return $pallets;
}

/**
 * v749: yerel araç yüklemesi kaydedilemeyince formun paletleri: seçili fişlerin + yüklemenin kendi paletleri, gönderilen değerlerle;
 * formdan çıkarılan kendi paleti görünmez, gönderilen yeni (palet fişsiz) paletler sona eklenir — yazılanlar kaybolmasın.
 * @param list<int> $fisler @param array<mixed> $raw $_POST['pallets']
 */
function ypsf_yerel_form_paletleri(PDO $pdo, int $rid, array $fisler, array $raw): array
{
    $ids = $rid > 0 ? [...$fisler, $rid] : $fisler;
    $pallets = ypsf_fissiz_isaretle(ypsf_paletler_kayitlardan($pdo, $ids), $rid);
    $gelen = [];
    foreach ($raw as $rp) if (is_array($rp) && (int)($rp['sebo_pid'] ?? 0) > 0) $gelen[(int)$rp['sebo_pid']] = true;
    $pallets = array_values(array_filter($pallets, static fn(array $p): bool => empty($p['fissiz']) || isset($gelen[(int)$p['sebo_pid']])));
    $pallets = ypsf_gonderileni_uygula($pallets, $raw);
    foreach ($raw as $rp) {
        if (!is_array($rp) || (int)($rp['sebo_pid'] ?? 0) > 0) continue;
        $y = ['fis_id' => 0, 'fissiz' => 1, 'materials' => []];
        foreach (['palet_no', 'kasa_adeti', 'brut_kg', 'kasa_cinsi_id', 'palet_tipi_id', 'urun_cinsi', 'urun_cesidi', 'size', 'depo'] as $k) $y[$k] = is_array($rp[$k] ?? null) ? '' : (string)($rp[$k] ?? '');
        $y['kasa_adeti'] = intval_safe($y['kasa_adeti']);
        $y['brut_kg'] = parse_decimal($y['brut_kg']);
        $y['dara_kg'] = 0;
        $y['islendi'] = !empty($rp['islendi']) ? 1 : 0;
        if (is_array($rp['materials'] ?? null)) foreach ($rp['materials'] as $mt) {
            if (is_array($mt) && (int)($mt['material_id'] ?? 0) > 0) $y['materials'][] = ['material_id' => (int)$mt['material_id'], 'quantity' => parse_decimal($mt['quantity'] ?? 1)];
        }
        $pallets[] = $y;
    }
    return $pallets;
}

/**
 * v700: Kayıt Görünümü'nde (record_view.php?sebo=REF) palet fişi satırına tıklayınca açılan düzenleme penceresi:
 * gizli form + app.js'in beklediği listeler + ortak pencere (_palet_pencere.php). Kaydet → yukleme_palet_kaydet.php (tek palet).
 * Çağıran düzenleme yetkisini ve başlık kilidini denetlemiş olmalıdır (uç yeniden denetler).
 * v767: $palet verilirse (yukleme_palet_pencere.php) form yalnız o paleti taşır, pencere sayfa açılır açılmaz görünür ve sonucu
 * sayfayı yenilemek yerine listeye bildirir (data-cerceve).
 */
function ypsf_pencere_formu(PDO $pdo, int $rid, string $tur = 'baslik', int $palet = 0): void
{
    $pallets = ypsf_paletler($pdo, $rid, $tur);
    if ($palet > 0) $pallets = array_values(array_filter($pallets, static fn(array $p): bool => (int)$p['sebo_pid'] === $palet));
    $l = ypsf_listeler($pdo, $pallets);
    $mat = [];
    foreach (malzeme_listesi_kullanilanla($pallets) as $m) $mat[(int)$m['id']] = ['type' => $m['type'], 'name' => $m['name'], 'unit' => (float)$m['unit_dara_kg']];
    $init = array_map(static fn(array $p): array => [
        'sebo_pid' => (int)$p['sebo_pid'], 'sebo_anahtar' => $p['sebo_anahtar'], 'palet_no' => (string)$p['palet_no'],
        'kasa_adeti' => (int)$p['kasa_adeti'], 'brut_kg' => (float)$p['brut_kg'], 'dara_kg' => (float)$p['dara_kg'],
        'size' => (string)($p['size'] ?? ''), 'urun_cinsi' => (string)$p['urun_cinsi'], 'urun_cesidi' => (string)($p['urun_cesidi'] ?? ''),
        'kasa_cinsi_id' => $p['kasa_cinsi_id'] ?? '', 'palet_tipi_id' => $p['palet_tipi_id'] ?? '', 'depo' => (string)$p['depo'], 'islendi' => !empty($p['islendi']),
        'materials' => array_map(static fn(array $m): array => ['material_id' => (int)$m['material_id'], 'quantity' => (float)$m['quantity']], $p['materials']),
    ], $pallets);
    $js = static fn(string $id, mixed $v): string => '<script id="' . $id . '" type="application/json">' . json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . "</script>\n";
    echo '<form id="recordForm" method="post" action="yukleme_palet_kaydet.php" data-sebo-form="1" data-tek-palet="1"' . ($palet > 0 ? ' data-cerceve="1"' : '') . ' hidden>'
        . ($palet > 0 ? '<input type="hidden" name="cerceve" value="1">' : '')
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="id" value="' . $rid . '"></form>' . "\n";
    echo $js('materialsData', (object)$mat), $js('kasaCinsiData', $l['kasa']), $js('paletTipiData', $l['palet']), $js('materialTypesData', definition_types()),
        $js('palletMaterialTypesData', pallet_material_types()), $js('palletsInit', $init), $js('depoListData', $l['depo']), $js('urunListData', $l['urun']);
    require dirname(__DIR__) . '/_palet_pencere.php';
}
