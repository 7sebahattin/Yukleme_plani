<?php
// =========================================================
// config/palet_fisleri_core.php — Palet Fişleri şema yardımcıları (v535)
//
// loading_pallets'e EK kolonlar. YALNIZ migrate.php "Palet Fişleri" kartından çağrılır
// (açık GO ile); sayfa (palet_fisleri.php) kolon yoksa ilgili alanı pasif gösterir, ALTER ATMAZ.
//   aciklama1 / aciklama2  — açıklama alanları (v530)
//   mustahsil_id / mustahsil_ad — palet başına müstahsil (cari kartı + ünvan kopyası; v535)
//   palet_stok_id / kasa_stok_id — palet / kasa ambalajı = stok kartı (stok_kartlar.id; ambalaj tipi kodu palet / kasa; v612)
// Yalnız ekleyici: mevcut veriye dokunmaz, yabancı anahtar YOK. Eski palet_tipi_id / kasa_cinsi_id kolonlarının anlamı DEĞİŞMEZ
// (Yükleme Planı / raporlar ortak kullanır); Palet Fişleri v612'den beri onlara YAZMAZ (yalnız Çoğalt birebir kopyalar).
// v612 veri kaynakları (bu dosyanın ikinci yarısı; yalnız OKUR): müşteri = cari_kartlar, ürün / palet / kasa = stok_kartlar.
// Eski material_definitions'a YAZMA YOK; eski satırların palet/kasa adı yalnız palet_fisleri_eski_tanimlar() ile okunur (ESKİ-TANIM).
// =========================================================
declare(strict_types=1);

/** @return array<string,string> kolon adı → ALTER parçası */
function palet_fisleri_kolonlar(): array
{
    return [
        'aciklama1'    => 'ADD COLUMN `aciklama1` TEXT NULL',
        'aciklama2'    => 'ADD COLUMN `aciklama2` TEXT NULL',
        'mustahsil_id' => 'ADD COLUMN `mustahsil_id` INT NULL DEFAULT NULL',
        'mustahsil_ad' => 'ADD COLUMN `mustahsil_ad` VARCHAR(200) NULL DEFAULT NULL',
        'palet_stok_id' => 'ADD COLUMN `palet_stok_id` INT NULL DEFAULT NULL',
        'kasa_stok_id'  => 'ADD COLUMN `kasa_stok_id` INT NULL DEFAULT NULL',
    ];
}

/** @return array<string,string> indeks adı → kolon (kolon varsa eklenir) */
function palet_fisleri_indeksler(): array
{
    return ['idx_lp_mustahsil' => 'mustahsil_id', 'idx_lp_palet_stok' => 'palet_stok_id', 'idx_lp_kasa_stok' => 'kasa_stok_id'];
}

/** Önbelleksiz kolon denetimi (migrasyondan hemen sonra doğru durumu göstersin). */
function palet_fisleri_kolon_var(PDO $pdo, string $kolon): bool
{
    if (preg_match('/^[a-z0-9_]+$/', $kolon) !== 1) return false;
    try {
        $pdo->query("SELECT `$kolon` FROM `loading_pallets` LIMIT 0");   // MySQL + SQLite (testler) aynı yol
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

function palet_fisleri_indeks_var(PDO $pdo, string $ad): bool
{
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?");
        } else {
            $st = $pdo->prepare('SHOW INDEX FROM `loading_pallets` WHERE Key_name = ?');
        }
        $st->execute([$ad]);
        return $st->fetchColumn() !== false;
    } catch (PDOException $e) {
        return false;
    }
}

/** Kartın ✓ koşulu: tüm kolonlar + (kolonu olan) indeksler. */
function palet_fisleri_hazir(PDO $pdo): bool
{
    foreach (array_keys(palet_fisleri_kolonlar()) as $k) {
        if (!palet_fisleri_kolon_var($pdo, $k)) return false;
    }
    foreach (array_keys(palet_fisleri_indeksler()) as $ix) {
        if (!palet_fisleri_indeks_var($pdo, $ix)) return false;
    }
    return true;
}

/**
 * Eksik kolonları ekler (idempotent). Yalnız migrate.php kartından çağrılır.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function palet_fisleri_migrate(PDO $pdo): array
{
    $rapor = [];
    try {
        $pdo->query('SELECT 1 FROM `loading_pallets` LIMIT 0');
    } catch (PDOException $e) {
        return [['tablo' => 'loading_pallets', 'durum' => 'hata', 'mesaj' => 'loading_pallets tablosu yok.']];
    }
    foreach (palet_fisleri_kolonlar() as $kolon => $parca) {
        if (palet_fisleri_kolon_var($pdo, $kolon)) { $rapor[] = ['tablo' => "loading_pallets.$kolon", 'durum' => 'var', 'mesaj' => 'Kolon zaten mevcut.']; continue; }
        try {
            $pdo->exec("ALTER TABLE `loading_pallets` $parca");
            $rapor[] = ['tablo' => "loading_pallets.$kolon", 'durum' => 'olusturuldu', 'mesaj' => 'Kolon eklendi.'];
        } catch (PDOException $e) {
            error_log('[palet_fisleri_migrate] ' . $kolon . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => "loading_pallets.$kolon", 'durum' => 'hata', 'mesaj' => 'Kolon eklenemedi (DB kullanıcısında ALTER yetkisi olmayabilir; ayrıntı sunucu günlüğünde).'];
        }
    }
    foreach (palet_fisleri_indeksler() as $ix => $kolon) {
        if (!palet_fisleri_kolon_var($pdo, $kolon) || palet_fisleri_indeks_var($pdo, $ix)) continue;
        try {
            $pdo->exec("CREATE INDEX `$ix` ON `loading_pallets` (`$kolon`)");   // MySQL + SQLite aynı söz dizimi
            $rapor[] = ['tablo' => "loading_pallets.$ix", 'durum' => 'olusturuldu', 'mesaj' => 'İndeks eklendi.'];
        } catch (PDOException $e) {
            error_log('[palet_fisleri_migrate] ' . $ix . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => "loading_pallets.$ix", 'durum' => 'hata', 'mesaj' => 'İndeks eklenemedi (ayrıntı sunucu günlüğünde).'];
        }
    }
    return $rapor;
}

// =========================================================
// v612 — veri kaynakları (yalnız OKUR; sayfa palet_fisleri.php kullanır). Eski material_definitions'a YAZMA YOK.
//   Müşteri  = aktif cari_kartlar, tip musteri/ikisi (cari ek şema yoksa tüm aktif cari)   → loading_records.firma (metin)
//   Ürün     = aktif stok_kartlar, tip urun                                                → loading_records.urun (metin)
//   Palet    = aktif stok_kartlar, ambalaj tipi kodu 'palet' (birim dara birim_dara_kg)    → loading_pallets.palet_stok_id
//   Kasa     = aktif stok_kartlar, ambalaj tipi kodu 'kasa'                                → loading_pallets.kasa_stok_id
// Modül çekirdekleri (cari_core / stok_core) çağıran tarafından yüklenir; yüklenmemişse liste boş döner (function_exists).
// =========================================================

/** Palet/kasa alanları kullanılabilir mi: stok şeması + v611 ek şema (ambalaj tipi, birim dara) + v612 loading_pallets kolonları. */
function palet_fisleri_ambalaj_hazir(PDO $pdo): bool
{
    if (!function_exists('stok_hazir') || !function_exists('stok_ek_hazir')) return false;
    try {
        if (!stok_hazir($pdo) || !stok_ek_hazir($pdo)) return false;
    } catch (Throwable $e) {
        return false;
    }
    return palet_fisleri_kolon_var($pdo, 'palet_stok_id') && palet_fisleri_kolon_var($pdo, 'kasa_stok_id');
}

/** Ambalaj tipi sistem tanımı id'si (kod: palet | kasa; aktif) ya da null. */
function palet_fisleri_ambalaj_tip_id(PDO $pdo, string $kod): ?int
{
    if (!in_array($kod, ['palet', 'kasa'], true) || !palet_fisleri_ambalaj_hazir($pdo)) return null;
    try {
        $st = $pdo->prepare("SELECT id FROM stok_tanimlar WHERE tur = 'ambalaj_tip' AND kod = ? AND aktif = 1 ORDER BY id LIMIT 1");
        $st->execute([$kod]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    } catch (PDOException $e) {
        return null;
    }
}

/** kg (DECIMAL metni) → float; boş/null → 0. */
function palet_fisleri_birim(mixed $v): float
{
    return ($v === null || $v === '') ? 0.0 : round((float)$v, 3);
}

/**
 * Aktif palet / kasa stok kartları (ad sırasıyla). @return list<array{id:int,name:string,unit:float}>
 * Ambalaj alanları hazır değilse [].
 */
function palet_fisleri_ambalaj_listesi(PDO $pdo, string $kod): array
{
    if (!in_array($kod, ['palet', 'kasa'], true) || !palet_fisleri_ambalaj_hazir($pdo)) return [];
    try {
        $st = $pdo->prepare("SELECT k.id, k.ad, k.birim_dara_kg FROM stok_kartlar k
                             JOIN stok_tanimlar t ON t.id = k.ambalaj_tip_id AND t.tur = 'ambalaj_tip'
                             WHERE k.aktif = 1 AND t.kod = ? AND k.tip <> 'urun' ORDER BY k.ad, k.id LIMIT 2000");   // v614: ürün kartı ambalaj olamaz
        $st->execute([$kod]);
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['ad'], 'unit' => palet_fisleri_birim($r['birim_dara_kg'])], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Kayıtta seçilen palet/kasa kartını doğrular: ambalaj tipi kodu tutar, kart tipi Ürün değil (v614) ve kart aktif (ya da $mevcutId ise pasif de kabul — Düzelt'te değişmeyen seçim).
 * @return array{id:int,name:string,unit:float}|null
 */
function palet_fisleri_ambalaj_kart(PDO $pdo, int $id, string $kod, ?int $mevcutId = null): ?array
{
    if ($id <= 0 || !in_array($kod, ['palet', 'kasa'], true) || !palet_fisleri_ambalaj_hazir($pdo)) return null;
    try {
        $st = $pdo->prepare("SELECT k.id, k.ad, k.birim_dara_kg, k.aktif, k.tip FROM stok_kartlar k
                             JOIN stok_tanimlar t ON t.id = k.ambalaj_tip_id AND t.tur = 'ambalaj_tip'
                             WHERE k.id = ? AND t.kod = ?");
        $st->execute([$id, $kod]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return null;
    }
    if (!$r || ((int)$r['aktif'] !== 1 && $id !== $mevcutId)) return null;
    if ((string)$r['tip'] === 'urun' && $id !== $mevcutId) return null;   // v614: ürün kartı palet/kasa olarak seçilemez (Düzelt'te değişmeyen eski seçim hariç)
    return ['id' => (int)$r['id'], 'name' => (string)$r['ad'], 'unit' => palet_fisleri_birim($r['birim_dara_kg'])];
}

/** Ürün önerileri: aktif stok kartları (tip urun). @return list<array{id:int,name:string}> */
function palet_fisleri_urun_listesi(PDO $pdo): array
{
    if (!function_exists('stok_hazir')) return [];
    try {
        if (!stok_hazir($pdo)) return [];
        $st = $pdo->query("SELECT id, ad FROM stok_kartlar WHERE aktif = 1 AND tip = 'urun' ORDER BY ad, id LIMIT 2000");
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['ad']], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        return [];
    }
}

/** TR harf-duyarsız karşılaştırma anahtarı (İ/I/ı → i, Ş → s …). */
function palet_fisleri_fold(string $s): string
{
    static $map = ['İ'=>'i','I'=>'i','Ş'=>'s','Ğ'=>'g','Ü'=>'u','Ö'=>'o','Ç'=>'c','ı'=>'i','ş'=>'s','ğ'=>'g','ü'=>'u','ö'=>'o','ç'=>'c'];
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', strtr($s, $map)) ?? ''), 'UTF-8');
}

/**
 * v613 (sahip kararı): ürün LİSTEDEN seçilir — aktif stok kartı, tip urun. $id > 0 ise id ile, değilse ada göre (TR harf-duyarsız tam eşleşme).
 * Kart adı (kanonik yazım) döner; bulunamazsa null. Stok şeması yoksa null.
 * @return array{id:int,name:string}|null
 */
function palet_fisleri_urun_kart(PDO $pdo, int $id, string $ad): ?array
{
    if (!function_exists('stok_hazir')) return null;
    try {
        if (!stok_hazir($pdo)) return null;
        if ($id > 0) {
            $st = $pdo->prepare("SELECT id, ad FROM stok_kartlar WHERE id = ? AND aktif = 1 AND tip = 'urun'");
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            return $r ? ['id' => (int)$r['id'], 'name' => (string)$r['ad']] : null;
        }
    } catch (Throwable $e) {
        return null;
    }
    $k = palet_fisleri_fold($ad);
    if ($k === '') return null;
    foreach (palet_fisleri_urun_listesi($pdo) as $u) if (palet_fisleri_fold($u['name']) === $k) return $u;
    return null;
}

/** Müşteri süzgeci: [SQL parçası, parametreler] — cari ek şema hazırsa tip musteri/ikisi, değilse tüm aktif cari. */
function palet_fisleri_musteri_kosul(PDO $pdo): array
{
    $ek = function_exists('cari_ek_hazir') && cari_ek_hazir($pdo);
    return $ek ? ['aktif = 1 AND tip IN (?, ?)', ['musteri', 'ikisi']] : ['aktif = 1', []];
}

/**
 * Müşteri önerileri: cari kartlarının ünvanı. $q verilirse ünvanda geçen (en çok $limit). @return list<array{id:int,name:string}>
 * Cari şeması yoksa [].
 */
function palet_fisleri_musteri_listesi(PDO $pdo, int $limit = 1000, string $q = ''): array
{
    if (!function_exists('cari_hazir')) return [];
    try {
        if (!cari_hazir($pdo)) return [];
        [$w, $p] = palet_fisleri_musteri_kosul($pdo);
        if ($q !== '') {
            $qEsc = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $w .= ' AND ' . (function_exists('tr_arama_like') ? tr_arama_like(['unvan'], $qEsc, $p) : 'unvan LIKE ?');
            if (!function_exists('tr_arama_like')) $p[] = '%' . $qEsc . '%';
        }
        $st = $pdo->prepare("SELECT id, unvan FROM cari_kartlar WHERE $w ORDER BY unvan, id LIMIT " . max(1, min(5000, $limit)));
        $st->execute($p);
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'name' => (string)$r['unvan']], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        return [];
    }
}

/** Yeni müstahsil cari kartının tipi: cari ek şema hazır ve 'mustahsil' tipi (aktif) varsa 'mustahsil', değilse 'tedarikci'. */
function palet_fisleri_mustahsil_tipi(PDO $pdo): string
{
    try {
        if (function_exists('cari_ek_hazir') && function_exists('cari_tipler') && cari_ek_hazir($pdo) && isset(cari_tipler($pdo)['mustahsil'])) return 'mustahsil';
    } catch (Throwable $e) {
        // cari tanımları okunamazsa bugünkü davranış
    }
    return 'tedarikci';
}

/**
 * Stok kartı adları + birim darası (pasifler dahil; gösterim için). @param list<int> $idler @return array<int,array{name:string,unit:float}>
 */
function palet_fisleri_stok_adlari(PDO $pdo, array $idler): array
{
    $idler = array_values(array_unique(array_filter(array_map('intval', $idler), static fn(int $i): bool => $i > 0)));
    if (!$idler || !function_exists('stok_hazir')) return [];
    $o = [];
    try {
        if (!stok_hazir($pdo)) return [];
        $dara = function_exists('stok_ek_hazir') && stok_ek_hazir($pdo) ? 'birim_dara_kg' : 'NULL AS birim_dara_kg';
        foreach (array_chunk($idler, 500) as $parca) {
            $st = $pdo->prepare("SELECT id, ad, $dara FROM stok_kartlar WHERE id IN (" . implode(',', array_fill(0, count($parca), '?')) . ')');
            $st->execute($parca);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['id']] = ['name' => (string)$r['ad'], 'unit' => palet_fisleri_birim($r['birim_dara_kg'])];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $o;
}

/**
 * ESKİ-TANIM: karantina turunda kaldırılacak.
 * Eski satırların (palet_tipi_id / kasa_cinsi_id dolu, yeni kolon boş) palet/kasa adını + birim darasını göstermek için
 * material_definitions'tan YALNIZ OKUR. Tablo yoksa (karantina sonrası) sorgu kırılmaz: boş döner (tablo varlığı istek içi önbellekli).
 * Palet Fişleri'nde eski tabloya dokunan TEK yer burasıdır (yazma yok).
 * @param list<int> $paletIdler @param list<int> $kasaIdler
 * @return array{palet:array<int,array{name:string,unit:float}>,kasa:array<int,array{name:string,unit:float}>}
 */
function palet_fisleri_eski_tanimlar(PDO $pdo, array $paletIdler, array $kasaIdler): array   // ESKİ-TANIM: karantina turunda kaldırılacak
{
    static $tabloVar = [];
    $o = ['palet' => [], 'kasa' => []];
    $k = spl_object_id($pdo);
    if (!isset($tabloVar[$k])) {
        try { $pdo->query('SELECT id, type, name, unit_dara_kg FROM material_definitions LIMIT 0'); $tabloVar[$k] = true; }
        catch (PDOException $e) { $tabloVar[$k] = false; }
    }
    if (!$tabloVar[$k]) return $o;
    foreach (['palet' => [$paletIdler, 'palet_tipi'], 'kasa' => [$kasaIdler, 'kasa_cinsi']] as $tur => [$idler, $tip]) {
        $idler = array_values(array_unique(array_filter(array_map('intval', $idler), static fn(int $i): bool => $i > 0)));
        if (!$idler) continue;
        try {
            foreach (array_chunk($idler, 500) as $parca) {
                $st = $pdo->prepare('SELECT id, name, unit_dara_kg FROM material_definitions WHERE type = ? AND id IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
                $st->execute([$tip, ...$parca]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$tur][(int)$r['id']] = ['name' => (string)$r['name'], 'unit' => palet_fisleri_birim($r['unit_dara_kg'])];
            }
        } catch (PDOException $e) {
            // okunamazsa ad boş kalır; liste yine çalışır
        }
    }
    return $o;
}

/**
 * Liste/tekil satırlarına palet_adi · kasa_adi · palet_birim · kasa_birim · palet_eski · kasa_eski ekler.
 * Yeni kolon (palet_stok_id / kasa_stok_id) doluysa stok kartı adı; değilse eski tanım adı (ESKİ-TANIM, salt okunur), o da yoksa palet_no.
 * @param list<array<string,mixed>> $rows @return list<array<string,mixed>>
 */
function palet_fisleri_satir_adlari(PDO $pdo, array $rows): array
{
    if (!$rows) return $rows;
    $stokIdler = []; $eskiP = []; $eskiK = [];
    foreach ($rows as $r) {
        $ps = (int)($r['palet_stok_id'] ?? 0); $ks = (int)($r['kasa_stok_id'] ?? 0);
        if ($ps > 0) $stokIdler[] = $ps; elseif ((int)($r['palet_tipi_id'] ?? 0) > 0) $eskiP[] = (int)$r['palet_tipi_id'];
        if ($ks > 0) $stokIdler[] = $ks; elseif ((int)($r['kasa_cinsi_id'] ?? 0) > 0) $eskiK[] = (int)$r['kasa_cinsi_id'];
    }
    $stok = palet_fisleri_stok_adlari($pdo, $stokIdler);
    $eski = ($eskiP || $eskiK) ? palet_fisleri_eski_tanimlar($pdo, $eskiP, $eskiK) : ['palet' => [], 'kasa' => []];   // ESKİ-TANIM: karantina turunda kaldırılacak
    foreach ($rows as &$r) {
        foreach (['palet' => ['palet_stok_id', 'palet_tipi_id'], 'kasa' => ['kasa_stok_id', 'kasa_cinsi_id']] as $tur => [$yeni, $eskiKol]) {
            $yid = (int)($r[$yeni] ?? 0); $eid = (int)($r[$eskiKol] ?? 0);
            $ad = ''; $birim = 0.0; $eskiMi = 0;
            if ($yid > 0) { $ad = $stok[$yid]['name'] ?? ''; $birim = $stok[$yid]['unit'] ?? 0.0; }
            elseif ($eid > 0 && isset($eski[$tur][$eid])) { $ad = $eski[$tur][$eid]['name']; $birim = $eski[$tur][$eid]['unit']; $eskiMi = 1; }
            if ($tur === 'palet' && $ad === '' && $yid <= 0) $ad = (string)($r['palet_no'] ?? '');
            $r[$tur . '_adi'] = $ad; $r[$tur . '_birim'] = $birim; $r[$tur . '_eski'] = $eskiMi;
        }
    }
    unset($r);
    return $rows;
}

// ── Bul (sütun süzgeci): ?k[sütun]=mod:metin. Liste birden çok sayfaysa süzme sunucuda yapılır ve bütün sayfaları kapsar;
//    tek sayfada tarayıcı süzer (assets/palet-fisleri.js filtreEslesir). İki eşleştirici AYNI kuralı uygular. ──
const PF_BUL_MOD = ['basla', 'icinde', 'esit', 'basla_degil', 'icinde_degil', 'akilli', 'bos', 'dolu', 'esit_degil'];
const PF_BUL_KOLON = ['belge_no', 'sebo_ref', 'tarih', 'parti_no', 'palet_adi', 'plt_dara', 'firma', 'urun', 'kasa_adi', 'amb_dara', 'kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg',
    'mustahsil_ad', 'aciklama1', 'aciklama2', 'islem', 'islem_zaman', 'kullanici', 'sube', 'trn_sube', 'yukleme_ref'];
const PF_BUL_SAYI = ['kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg', 'plt_dara', 'amb_dara'];

/** @return array<string,array{mod:string,metin:string}> doğrulanmış süzgeçler */
function pf_bul_coz(mixed $k, array $kolonlar = PF_BUL_KOLON): array
{
    $o = [];
    foreach (is_array($k) ? $k : [] as $kol => $v) {
        if (!is_string($v) || !in_array($kol, $kolonlar, true) || !str_contains($v, ':')) continue;
        [$mod, $metin] = explode(':', $v, 2);
        $metin = mb_substr(trim($metin), 0, 100);
        if (!in_array($mod, PF_BUL_MOD, true)) continue;
        if ($mod === 'bos' || $mod === 'dolu') $metin = ''; elseif ($metin === '') continue;
        $o[$kol] = ['mod' => $mod, 'metin' => $metin];
    }
    return $o;
}

/** Sayı sütununda ayraçsız hâl: "1.050" → "1050"; tam eşitlikte "25,00" → "25" (yazılan "1050" / "25" de bulsun). */
function pf_bul_sayi(string $s, bool $esit): string
{
    return preg_replace($esit ? ['/\.(?=\d{3}(?!\d))/', '/,0+$/'] : '/\.(?=\d{3}(?!\d))/', '', $s) ?? $s;
}

/** Satır bütün süzgeçlere uyuyor mu? $hucre: sütun → görünen metin. @param array<string,array{mod:string,metin:string}> $suz */
function pf_bul_uyar(callable $hucre, array $suz, array $sayi = PF_BUL_SAYI): bool
{
    $bak = static fn(string $mod, string $d, string $m): bool => match ($mod) {
        'basla' => str_starts_with($d, $m), 'icinde' => str_contains($d, $m), 'esit' => $d === $m,
        'akilli' => array_filter(preg_split('/\s+/u', $m) ?: [], static fn(string $w): bool => $w !== '' && !str_contains($d, $w)) === [],
        'bos' => $d === '', 'dolu' => $d !== '', default => true,
    };
    foreach ($suz as $kol => $f) {
        $ters = str_ends_with($f['mod'], '_degil');
        $mod = $ters ? substr($f['mod'], 0, -6) : $f['mod'];
        $d = tr_kucuk($hucre($kol)); $m = tr_kucuk($f['metin']);
        $uyar = $bak($mod, $d, $m) || (in_array($kol, $sayi, true) && $bak($mod, pf_bul_sayi($d, $mod === 'esit'), pf_bul_sayi($m, $mod === 'esit')));
        if ($uyar === $ters) return false;
    }
    return true;
}
