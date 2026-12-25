<?php
// =========================================================
// config/yukleme_stok_kopru.php — Yükleme / Palet Fişi → Stok Kartları Köprüsü (v717)
//
// Eski Malzeme Stok (material_stock_movements) yerine yeni Stok (muhasebe) defteriyle
// (stok_kartlar / stok_fisler / stok_hareketler) tam entegrasyon.
//
// İlkeler:
//   - stok_* tablolarına doğrudan INSERT/UPDATE/DELETE YAZMAZ; tüm yazmalar yalnız
//     stok_fis_kaydet(..., ['modul' => 'yukleme', 'id' => $rid]) ve
//     stok_fis_iptal(..., 'yukleme') üzerinden yapılır (INSERT-only defter değişmezi).
//   - Yalnız tip <> 'urun' (malzeme/ambalaj/sarf) kartlarından SARF çıkış fişi üretir;
//     ürün kartları Fatura/İrsaliye akışına aittir (çift düşüm koruması).
//   - İdempotent: aynı yükleme kaydında satır/depo/tarih değişmediyse yeni fiş üretmez,
//     mevcut geçerli fişi iptal etmez.
//   - Fail-soft: stok tabloları kurulu değilse ya da Depo Tanımları geçişi kapalıysa
//     yükleme/palet kaydını engellemez, sessizce atlar.
//   - Şema (pallet_materials.stok_kart_id + idx_pm_stok_kart) YALNIZ migrate.php
//     "Yükleme → Stok Sarf Bağı" kartından eklenir; kolon yokken kasa_stok_id ve
//     palet_stok_id ile tam çalışmaya devam eder.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/buyuk_harf.php';

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

// ── Şema (pallet_materials.stok_kart_id) — yalnız migrate.php çağırır ────────

/** pallet_materials.stok_kart_id kolonu var mı? (önbelleksiz; MySQL + SQLite) */
function yukleme_stok_sarf_kolon_var(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT `stok_kart_id` FROM `pallet_materials` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** pallet_materials üzerinde idx_pm_stok_kart indeksi var mı? */
function yukleme_stok_sarf_indeks_var(PDO $pdo): bool
{
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?");
        } else {
            $st = $pdo->prepare('SHOW INDEX FROM `pallet_materials` WHERE Key_name = ?');
        }
        $st->execute(['idx_pm_stok_kart']);
        return $st->fetchColumn() !== false;
    } catch (PDOException $e) {
        return false;
    }
}

/** Migrate kartının ✓ koşulu: kolon + indeks mevcut. */
function yukleme_stok_sarf_hazir(PDO $pdo): bool
{
    return yukleme_stok_sarf_kolon_var($pdo) && yukleme_stok_sarf_indeks_var($pdo);
}

/**
 * Ek sarf malzemeleri için pallet_materials.stok_kart_id kolonu + indeksini ekler (idempotent).
 * YALNIZ migrate.php kartından çağrılır.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function yukleme_stok_sarf_migrate(PDO $pdo): array
{
    $rapor = [];
    try {
        $pdo->query('SELECT 1 FROM `pallet_materials` LIMIT 0');
    } catch (PDOException $e) {
        return [['tablo' => 'pallet_materials', 'durum' => 'hata', 'mesaj' => 'pallet_materials tablosu yok.']];
    }

    if (yukleme_stok_sarf_kolon_var($pdo)) {
        $rapor[] = ['tablo' => 'pallet_materials.stok_kart_id', 'durum' => 'var', 'mesaj' => 'Kolon zaten mevcut.'];
    } else {
        try {
            $pdo->exec('ALTER TABLE `pallet_materials` ADD COLUMN `stok_kart_id` INT NULL DEFAULT NULL');
            $rapor[] = ['tablo' => 'pallet_materials.stok_kart_id', 'durum' => 'olusturuldu', 'mesaj' => 'Kolon eklendi.'];
        } catch (PDOException $e) {
            error_log('[yukleme_stok_sarf_migrate] stok_kart_id: ' . $e->getMessage());
            $rapor[] = ['tablo' => 'pallet_materials.stok_kart_id', 'durum' => 'hata', 'mesaj' => 'Kolon eklenemedi (ayrıntı sunucu günlüğünde).'];
        }
    }

    if (yukleme_stok_sarf_kolon_var($pdo)) {
        if (yukleme_stok_sarf_indeks_var($pdo)) {
            $rapor[] = ['tablo' => 'pallet_materials.idx_pm_stok_kart', 'durum' => 'var', 'mesaj' => 'İndeks zaten mevcut.'];
        } else {
            try {
                $pdo->exec('CREATE INDEX `idx_pm_stok_kart` ON `pallet_materials` (`stok_kart_id`)');
                $rapor[] = ['tablo' => 'pallet_materials.idx_pm_stok_kart', 'durum' => 'olusturuldu', 'mesaj' => 'İndeks eklendi.'];
            } catch (PDOException $e) {
                error_log('[yukleme_stok_sarf_migrate] idx_pm_stok_kart: ' . $e->getMessage());
                $rapor[] = ['tablo' => 'pallet_materials.idx_pm_stok_kart', 'durum' => 'hata', 'mesaj' => 'İndeks eklenemedi (ayrıntı sunucu günlüğünde).'];
            }
        }
    }

    return $rapor;
}

// ── İç yardımcılar ──────────────────────────────────────────────────────────

/** stok_core + depo_core yüklü değilse yükler (sebo_kopru.php auth.php yüklemez). */
function yukleme_stok_core_yukle(): bool
{
    if (!function_exists('depo_gecis_aktif')) {
        $dyol = __DIR__ . '/depo_core.php';
        if (is_file($dyol)) require_once $dyol;
    }
    if (!function_exists('stok_hazir')) {
        $yol = __DIR__ . '/stok_core.php';
        if (!is_file($yol)) return false;
        require_once $yol;
    }
    return function_exists('stok_hazir') && function_exists('stok_fis_kaydet') && function_exists('stok_fis_iptal');
}

/** loading_pallets.kasa_stok_id ve palet_stok_id kolonları var mı? */
function yukleme_stok_lp_kolon_var(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT `kasa_stok_id`, `palet_stok_id` FROM `loading_pallets` LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Çıkış nedeni id'si: önce sistem SARF (kod='sarf'), yoksa ilk aktif çıkış nedeni. */
function yukleme_stok_sarf_neden_id(PDO $pdo): ?int
{
    try {
        $st = $pdo->query("SELECT id FROM stok_tanimlar WHERE tur = 'cikis_neden' AND kod = 'sarf' AND aktif = 1 ORDER BY id LIMIT 1");
        $id = $st->fetchColumn();
        if ($id !== false) return (int)$id;
        $st2 = $pdo->query("SELECT id FROM stok_tanimlar WHERE tur = 'cikis_neden' AND aktif = 1 ORDER BY sira, id LIMIT 1");
        $id2 = $st2->fetchColumn();
        return $id2 === false ? null : (int)$id2;
    } catch (PDOException $e) {
        return null;
    }
}

/** Aktif malzeme stok kartları (tip = 'malzeme') — ad→id eşleme veya seçici listesi için. */
function yukleme_stok_malzeme_kartlari(PDO $pdo): array
{
    if (!yukleme_stok_core_yukle() || !stok_hazir($pdo)) return [];
    try {
        return $pdo->query("SELECT id, kod, ad, tip, ana_birim FROM stok_kartlar WHERE aktif = 1 AND tip = 'malzeme' ORDER BY ad, id")
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/** Malzeme adını aktif malzeme stok kartı id'siyle (TR büyük harf) eşler; yoksa null. */
function yukleme_stok_kart_esle_ad(PDO $pdo, string $ad): ?int
{
    $hedef = tr_buyuk($ad);
    if ($hedef === '') return null;
    foreach (yukleme_stok_malzeme_kartlari($pdo) as $k) {
        if (tr_buyuk((string)$k['ad']) === $hedef) return (int)$k['id'];
    }
    return null;
}

/**
 * Bir grup material_definitions.id için aktif malzeme stok kartı (tip='malzeme') eşlemesi döndürür.
 * @param list<int> $materialIds
 * @return array<int,int> material_id => stok_kart_id (yalnız eşleşenler)
 */
function yukleme_stok_material_id_esle(PDO $pdo, array $materialIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $materialIds), static fn(int $x): bool => $x > 0)));
    if (!$ids) return [];
    $kartlar = yukleme_stok_malzeme_kartlari($pdo);
    if (!$kartlar) return [];
    $adHarita = [];
    foreach ($kartlar as $k) {
        $anahtar = tr_buyuk((string)($k['ad'] ?? ''));
        if ($anahtar !== '' && !isset($adHarita[$anahtar])) $adHarita[$anahtar] = (int)$k['id'];
    }
    if (!$adHarita) return [];
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id, name FROM material_definitions WHERE id IN ($ph)");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $anahtar = tr_buyuk((string)($r['name'] ?? ''));
            if ($anahtar !== '' && isset($adHarita[$anahtar])) {
                $out[(int)$r['id']] = $adHarita[$anahtar];
            }
        }
        return $out;
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Bir yükleme kaydına ait aktif ('gecerli') stok çıkış fişlerini ve satır imzalarını okur.
 * @return list<array{id:int,fis_no:string,depo:string,tarih:string,imza:string}>
 */
function yukleme_stok_mevcut_fisler(PDO $pdo, int $loadingRecordId): array
{
    $st = $pdo->prepare("SELECT id, fis_no, depo, tarih FROM stok_fisler WHERE kaynak_modul = 'yukleme' AND kaynak_id = ? AND durum = 'gecerli' ORDER BY id");
    $st->execute([$loadingRecordId]);
    $fisler = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$fisler) return [];

    $satSt = $pdo->prepare('SELECT kart_id, miktar FROM stok_fis_satirlar WHERE fis_id = ? ORDER BY kart_id, id');
    $out = [];
    foreach ($fisler as $f) {
        $fid = (int)$f['id'];
        $satSt->execute([$fid]);
        $parca = [];
        foreach ($satSt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $parca[] = (int)$s['kart_id'] . ':' . stok_milli($s['miktar']);
        }
        sort($parca);
        $out[] = [
            'id'     => $fid,
            'fis_no' => (string)$f['fis_no'],
            'depo'   => (string)$f['depo'],
            'tarih'  => (string)$f['tarih'],
            'imza'   => (string)$f['tarih'] . '|' . implode(',', $parca),
        ];
    }
    return $out;
}

/**
 * Bir yükleme kaydına bağlı geçerli stok çıkış fişlerini iptal eder (silme veya çıkma dönüşümü).
 * @return array{ok:bool,iptal:list<int>,uyari:list<string>}
 */
function yukleme_stok_iptal(PDO $pdo, int $loadingRecordId, ?int $uid = null, string $neden = 'YÜKLEME KAYDI SİLİNDİ'): array
{
    $res = ['ok' => true, 'iptal' => [], 'uyari' => []];
    if ($loadingRecordId <= 0 || !yukleme_stok_core_yukle() || !stok_hazir($pdo)) return $res;
    $uid = $uid ?? (function_exists('current_user') ? (int)(current_user()['id'] ?? 0) : 0);
    $neden = tr_buyuk($neden);
    if (mb_strlen($neden) < 3) $neden = 'YÜKLEME KAYDI GÜNCELLENDİ';

    try {
        $mevcut = yukleme_stok_mevcut_fisler($pdo, $loadingRecordId);
    } catch (PDOException $e) {
        error_log('[yukleme_stok_iptal] ' . $e->getMessage());
        return $res;
    }
    $icIptal = !function_exists('depot_visible_to_user');
    foreach ($mevcut as $f) {
        $r = stok_fis_iptal($pdo, $f['id'], $neden, $uid, 'yukleme', $icIptal);
        if (!empty($r['ok'])) {
            $res['iptal'][] = $f['id'];
        } else {
            $res['uyari'][] = 'Fiş #' . $f['id'] . ' iptal edilemedi: ' . (string)($r['hata'] ?? '');
        }
    }
    return $res;
}

/**
 * Yükleme kaydının kasa, palet ve ek sarf malzeme tüketimini yeni Stok (muhasebe) defteriyle
 * (stok_fisler / stok_hareketler) idempotent olarak senkronize eder.
 *
 * Kaynaklar:
 *   A) loading_pallets.kasa_stok_id     (miktar = kasa_adeti)
 *   B) loading_pallets.palet_stok_id    (miktar = 1)
 *   C) pallet_materials.stok_kart_id    (kolon varsa; kasa/palet bazlı etkin miktar)
 *
 * Yalnız aktif ve tip <> 'urun' kartlar dahil edilir (ürün düşümü Fatura modülüne aittir).
 * @return array{ok:bool,islem:string,olusan:list<int>,iptal:list<int>,uyari:list<string>}
 */
function yukleme_stok_senkronize(PDO $pdo, int $loadingRecordId, ?int $uid = null): array
{
    $res = ['ok' => true, 'islem' => 'atlandi', 'olusan' => [], 'iptal' => [], 'uyari' => []];
    if ($loadingRecordId <= 0 || !yukleme_stok_core_yukle()) return $res;
    if (!stok_hazir($pdo) || !stok_depo_gecis_acik($pdo)) return $res;

    $uid = $uid ?? (function_exists('current_user') ? (int)(current_user()['id'] ?? 0) : 0);

    try {
        $lrSt = $pdo->prepare('SELECT id, type, tarih, firma, parti_no FROM loading_records WHERE id = ? LIMIT 1');
        $lrSt->execute([$loadingRecordId]);
        $lr = $lrSt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[yukleme_stok_senkronize] record: ' . $e->getMessage());
        return $res;
    }

    // Kayıt yok veya çıkma kaydıysa: varsa önceki geçerli fişleri iptal et ve çık.
    if ($lr === false || (string)($lr['type'] ?? 'yukleme') !== 'yukleme') {
        $ip = yukleme_stok_iptal($pdo, $loadingRecordId, $uid, 'YÜKLEME KAYDI ÇIKMA VEYA SİLİNDİ');
        $res['iptal'] = $ip['iptal'];
        $res['uyari'] = $ip['uyari'];
        $res['islem'] = $ip['iptal'] ? 'iptal' : 'degismedi';
        return $res;
    }

    $tarih = trim((string)($lr['tarih'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih) !== 1) $tarih = date('Y-m-d');
    $firma = trim((string)($lr['firma'] ?? ''));
    $parti = trim((string)($lr['parti_no'] ?? ''));

    $oturumsuz = !function_exists('depot_options') || !function_exists('depot_visible_to_user');
    $depolar = $oturumsuz
        ? (function_exists('depo_aktif_adlar') ? depo_aktif_adlar($pdo) : [])
        : stok_depo_secenekleri($pdo);
    $aktifDepo = function_exists('active_depot') ? (string)(active_depot() ?? '') : '';
    $depoCoz = static function (string $ham) use ($depolar, $aktifDepo, $oturumsuz): ?string {
        $d = trim($ham);
        if ($d === '' && $aktifDepo !== '') $d = $aktifDepo;
        $sec = stok_depo_listede($depolar, $d);
        if ($sec === null) return null;
        if (!$oturumsuz && !depot_visible_to_user($sec)) return null;
        return $sec;
    };

    // 1) Tüketimleri (depo, kart_id) bazında topla
    $toplam = [];   // [depo => [kart_id => float]]
    $adayKartIds = [];
    $ekle = static function (string $depo, int $kartId, float $qty) use (&$toplam, &$adayKartIds): void {
        if ($kartId <= 0 || $qty <= 0) return;
        $toplam[$depo][$kartId] = ($toplam[$depo][$kartId] ?? 0.0) + $qty;
        $adayKartIds[$kartId] = true;
    };

    if (yukleme_stok_lp_kolon_var($pdo)) {
        try {
            $pSt = $pdo->prepare('SELECT id, depo, kasa_adeti, kasa_stok_id, palet_stok_id FROM loading_pallets WHERE loading_record_id = ? ORDER BY id');
            $pSt->execute([$loadingRecordId]);
            foreach ($pSt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $d = $depoCoz((string)($p['depo'] ?? ''));
                if ($d === null) continue;
                $kasaId = (int)($p['kasa_stok_id'] ?? 0);
                $kasaAdet = (float)($p['kasa_adeti'] ?? 0);
                if ($kasaId > 0 && $kasaAdet > 0) $ekle($d, $kasaId, $kasaAdet);
                $paletId = (int)($p['palet_stok_id'] ?? 0);
                if ($paletId > 0) $ekle($d, $paletId, 1.0);
            }
        } catch (PDOException $e) {
            error_log('[yukleme_stok_senkronize] pallets: ' . $e->getMessage());
        }
    }

    if (yukleme_stok_sarf_kolon_var($pdo)) {
        try {
            $mSt = $pdo->prepare('
                SELECT pm.stok_kart_id, pm.quantity, lp.depo, lp.kasa_adeti,
                       COALESCE(md.type, \'\') AS mat_type, COALESCE(md.name, \'\') AS mat_name
                FROM pallet_materials pm
                JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
                LEFT JOIN material_definitions md ON md.id = pm.material_id
                WHERE lp.loading_record_id = ? AND pm.stok_kart_id IS NOT NULL AND pm.stok_kart_id > 0 AND pm.quantity > 0
                ORDER BY pm.loading_pallet_id, pm.id
            ');
            $mSt->execute([$loadingRecordId]);
            foreach ($mSt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $d = $depoCoz((string)($m['depo'] ?? ''));
                if ($d === null) continue;
                $sid = (int)$m['stok_kart_id'];
                $hamQty = (float)$m['quantity'];
                $basis = function_exists('material_calc_basis')
                    ? material_calc_basis((string)$m['mat_type'], (string)$m['mat_name'])
                    : 'palet';
                $eff = $basis === 'kasa' ? round($hamQty * max(0, (int)$m['kasa_adeti']), 3) : $hamQty;
                if ($eff > 0) $ekle($d, $sid, $eff);
            }
        } catch (PDOException $e) {
            error_log('[yukleme_stok_senkronize] sarf: ' . $e->getMessage());
        }
    }

    // 2) Kartları stok_kartlar'dan doğrula (yalnız aktif ve tip <> 'urun' — çift düşüm koruması)
    $gecerliKart = [];
    if ($adayKartIds) {
        $ids = array_keys($adayKartIds);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $kSt = $pdo->prepare("SELECT id, tip, ana_birim, aktif FROM stok_kartlar WHERE id IN ($ph)");
        $kSt->execute($ids);
        foreach ($kSt->fetchAll(PDO::FETCH_ASSOC) as $k) {
            if ((int)$k['aktif'] !== 1 || (string)$k['tip'] === 'urun') continue;
            $gecerliKart[(int)$k['id']] = (string)$k['ana_birim'];
        }
    }

    // 3) Hedef fiş haritası (depo → tarih + sıralı satırlar + imza)
    $hedef = [];
    foreach ($toplam as $depo => $kartMap) {
        ksort($kartMap);
        $satirlar = [];
        $imzaParca = [];
        foreach ($kartMap as $kid => $qty) {
            if (!isset($gecerliKart[$kid])) continue;
            $birim = $gecerliKart[$kid];
            if (stok_birim_tam_mi($birim)) {
                $tam = (int)round($qty);
                if ($tam <= 0) continue;
                $milli = $tam * 1000;
                $miktarStr = (string)$tam;
            } else {
                $yuvar = round($qty, 3);
                if ($yuvar <= 0) continue;
                $milli = (int)round($yuvar * 1000);
                $miktarStr = number_format($yuvar, 3, '.', '');
            }
            $satirlar[] = ['kart_id' => (string)$kid, 'miktar' => $miktarStr, 'birim' => $birim];
            $imzaParca[] = $kid . ':' . $milli;
        }
        if ($satirlar) {
            sort($imzaParca);
            $hedef[$depo] = [
                'satirlar' => $satirlar,
                'imza'     => $tarih . '|' . implode(',', $imzaParca),
            ];
        }
    }

    // 4) Mevcut geçerli fişlerle karşılaştır (idempotent)
    $mevcut = yukleme_stok_mevcut_fisler($pdo, $loadingRecordId);
    $korunanDepolar = [];
    $iptalEdilecek = [];
    foreach ($mevcut as $f) {
        $d = $f['depo'];
        if (isset($hedef[$d]) && !isset($korunanDepolar[$d]) && $f['imza'] === $hedef[$d]['imza']) {
            $korunanDepolar[$d] = $f['id'];
        } else {
            $iptalEdilecek[] = $f;
        }
    }

    $olusturulacak = [];
    foreach ($hedef as $d => $veri) {
        if (!isset($korunanDepolar[$d])) $olusturulacak[$d] = $veri;
    }

    if (!$iptalEdilecek && !$olusturulacak) {
        $res['islem'] = 'degismedi';
        return $res;
    }

    foreach ($iptalEdilecek as $f) {
        $ir = stok_fis_iptal($pdo, $f['id'], 'YÜKLEME KAYDI GÜNCELLENDİ', $uid, 'yukleme', $oturumsuz);
        if (!empty($ir['ok'])) {
            $res['iptal'][] = $f['id'];
        } else {
            $res['uyari'][] = 'Önceki fiş #' . $f['id'] . ' iptal edilemedi: ' . (string)($ir['hata'] ?? '');
        }
    }

    if ($olusturulacak) {
        $nedenId = yukleme_stok_sarf_neden_id($pdo);
        if ($nedenId === null) {
            $res['uyari'][] = 'Aktif stok çıkış nedeni (SARF) bulunamadı.';
        } else {
            $evrakNo = tr_buyuk($parti !== '' ? mb_substr($parti, 0, 60) : ('YUK-' . $loadingRecordId));
            $aciklama = tr_buyuk('YÜKLEME #' . $loadingRecordId . ($firma !== '' ? ' · ' . $firma : ''));
            if (mb_strlen($aciklama) > 500) $aciklama = mb_substr($aciklama, 0, 500);
            $icKaydet = $oturumsuz ? ['depolar' => $depolar] : null;
            foreach ($olusturulacak as $depo => $veri) {
                $kr = stok_fis_kaydet($pdo, [
                    'tur'         => 'cikis',
                    'tarih'       => $tarih,
                    'depo'        => $depo,
                    'neden_id'    => (string)$nedenId,
                    'cari_id'     => '',
                    'para_birimi' => 'TRY',
                    'evrak_no'    => $evrakNo,
                    'aciklama'    => $aciklama,
                    'eksiye_izin' => '1',
                    'satir'       => $veri['satirlar'],
                ], $uid, ['modul' => 'yukleme', 'id' => $loadingRecordId], $icKaydet);
                if (!empty($kr['ok'])) {
                    $res['olusan'][] = (int)$kr['id'];
                } else {
                    $res['uyari'][] = 'Stok çıkış fişi oluşturulamadı (' . $depo . '): ' . (string)($kr['hata'] ?? '');
                    error_log('[yukleme_stok_senkronize] kayit #' . $loadingRecordId . ' (' . $depo . '): ' . (string)($kr['hata'] ?? ''));
                }
            }
        }
    }

    $res['islem'] = $res['olusan'] ? 'guncellendi' : ($res['iptal'] ? 'iptal' : 'degismedi');
    return $res;
}

// ── Raporlama: yeni stok defterinden malzeme stok özeti ─────────────────────

/**
 * Yeni Stok (muhasebe) defterinden tip='malzeme' kartların depo bazlı giriş/çıkış/kalan özeti.
 * İptal edilen fişler (f.durum <> 'gecerli') hariç tutulduğu için giriş/çıkış toplamları şişmez,
 * kalan stok bakiyesiyle birebir tutarlıdır.
 * @return list<array{kart_id:int,kod:string,category:string,material_type:string,material_name:string,depo:string,total_giris:float,total_cikis:float,kalan:float,unit:string,is_active:int}>
 */
function yukleme_stok_malzeme_ozeti(PDO $pdo, string $depoFiltre = '', bool $hareketsizDahil = false): array
{
    if (!yukleme_stok_core_yukle() || !stok_hazir($pdo)) return [];

    $ekHazir = function_exists('stok_ek_hazir') && stok_ek_hazir($pdo);
    $ambSelect = $ekHazir ? 'k.ambalaj_tip_id, COALESCE(at.ad, \'\') AS ambalaj_ad, COALESCE(at.kod, \'\') AS ambalaj_kod' : 'NULL AS ambalaj_tip_id, \'\' AS ambalaj_ad, \'\' AS ambalaj_kod';
    $ambJoin   = $ekHazir ? "LEFT JOIN stok_tanimlar at ON at.id = k.ambalaj_tip_id AND at.tur = 'ambalaj_tip'" : '';

    [$dSql, $dPar] = stok_depo_filtre('h.depo');
    $hWhere = ["f.durum = 'gecerli'"];
    $hPar   = [];
    if ($dSql !== '') { $hWhere[] = $dSql; $hPar = array_merge($hPar, $dPar); }
    $depoFiltre = trim($depoFiltre);
    if ($depoFiltre !== '') { $hWhere[] = 'h.depo = ?'; $hPar[] = $depoFiltre; }
    $hWhereSql = 'WHERE ' . implode(' AND ', $hWhere);

    try {
        $aggSt = $pdo->prepare("
            SELECT h.kart_id, h.depo,
                   SUM(CASE WHEN h.miktar > 0 THEN h.miktar ELSE 0 END) AS total_giris,
                   SUM(CASE WHEN h.miktar < 0 THEN -h.miktar ELSE 0 END) AS total_cikis,
                   SUM(h.miktar) AS kalan
            FROM stok_hareketler h
            JOIN stok_fisler f ON f.id = h.fis_id
            $hWhereSql
            GROUP BY h.kart_id, h.depo
        ");
        $aggSt->execute($hPar);
        $aggByKart = [];
        foreach ($aggSt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $aggByKart[(int)$a['kart_id']][] = $a;
        }

        $kartlar = $pdo->query("
            SELECT k.id, k.kod, k.ad, k.ana_birim, k.aktif,
                   COALESCE(g.ad, 'GENEL') AS grup_ad,
                   $ambSelect
            FROM stok_kartlar k
            LEFT JOIN stok_tanimlar g ON g.id = k.grup_id AND g.tur = 'grup'
            $ambJoin
            WHERE k.tip = 'malzeme'
            ORDER BY k.ad, k.id
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[yukleme_stok_malzeme_ozeti] ' . $e->getMessage());
        return [];
    }

    $out = [];
    foreach ($kartlar as $k) {
        $kid = (int)$k['id'];
        $ambKod = (string)$k['ambalaj_kod'];
        $cat = $ambKod === 'kasa' ? 'Kasa' : ($ambKod === 'palet' ? 'Palet' : 'Sarf / Malzeme');
        $turAd = (string)$k['ambalaj_ad'] !== '' ? (string)$k['ambalaj_ad'] : (string)$k['grup_ad'];
        $birim = (string)$k['ana_birim'] ?: 'adet';
        $aktif = (int)$k['aktif'];

        if (!empty($aggByKart[$kid])) {
            foreach ($aggByKart[$kid] as $a) {
                $giris = round((float)$a['total_giris'], 3);
                $cikis = round((float)$a['total_cikis'], 3);
                $kalan = round((float)$a['kalan'], 3);
                if (!$hareketsizDahil && $giris <= 0 && $cikis <= 0 && $kalan == 0.0) continue;
                $out[] = [
                    'kart_id'       => $kid,
                    'kod'           => (string)$k['kod'],
                    'category'      => $cat,
                    'material_type' => $turAd,
                    'material_name' => (string)$k['ad'],
                    'depo'          => (string)$a['depo'],
                    'total_giris'   => $giris,
                    'total_cikis'   => $cikis,
                    'kalan'         => $kalan,
                    'unit'          => $birim,
                    'is_active'     => $aktif,
                ];
            }
        } elseif ($hareketsizDahil && $aktif === 1 && $depoFiltre === '') {
            $out[] = [
                'kart_id'       => $kid,
                'kod'           => (string)$k['kod'],
                'category'      => $cat,
                'material_type' => $turAd,
                'material_name' => (string)$k['ad'],
                'depo'          => '',
                'total_giris'   => 0.0,
                'total_cikis'   => 0.0,
                'kalan'         => 0.0,
                'unit'          => $birim,
                'is_active'     => $aktif,
            ];
        }
    }

    usort($out, static fn(array $x, array $y): int =>
        [$x['category'], $x['material_type'], $x['material_name'], $x['depo']]
        <=> [$y['category'], $y['material_type'], $y['material_name'], $y['depo']]
    );
    return $out;
}
