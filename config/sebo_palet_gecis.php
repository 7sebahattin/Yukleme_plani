<?php
// =========================================================
// config/sebo_palet_gecis.php — SEBO palet eşlemesi öncesi TEMİZ GEÇİŞ (bizdeki test verisini silme aracı)
// (include-only; yalnız fonksiyon bildirir)
//
// Sahip kararları (2026-12-19): bizdeki palet fişi, yükleme planı, mal kabul, stok giriş, malzeme stok ve beyanname verisi test verisi;
// tam yedek alınıp silinir. Kartlar (cari, stok, ambalaj, palet, depo), OGL, FruGro, HKS verisi ve gönderim raporları DURUR.
//
// Güvenlik kuralları (kod içinde zorlanır):
//   - Önce ÖNİZLEME: hangi tablodan kaç satır silinecek, neler korunacak; hiçbir şey yazılmaz.
//   - Çalıştırma: yönetici + son SEBO_GECIS_YEDEK_SAAT saat içinde başarılı tam veritabanı yedeği (database_backups) + "TEMİZ GEÇİŞ" yazılı onayı.
//   - SEBO'dan ilk yükleme başladıysa (sebo_palet_bag'de bağlı kayıt varsa) ya da eşleştirici açıksa ÇALIŞMAZ; SEBO'dan gelen veri asla silinmez.
//   - Korunanlar: HKS'ye gönderilmiş ya da OGL sevkiyatına aktif bağlı beyannameler ve bunların yükleme kayıtları (paletleriyle birlikte).
//   - Stok giriş fişleri SİLİNMEZ: muhasebe defteri değiştirilemez, cari bağı vardır; stok modülünün kendi iptal yoluyla (stok_fis_iptal) iptal edilir.
//   - SEBO'ya (Firebird) hiçbir şey yazmaz; şema değiştirmez (yalnız DELETE / UPDATE).
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/sebo_palet_esleme.php';

const SEBO_GECIS_YEDEK_SAAT = 12;
const SEBO_GECIS_ONAY = 'TEMİZ GEÇİŞ';
/** Sahip kuralı (2026-12-19): personel takibi verisi SİLİNMEZ. Bu önekli tablolara araç hiçbir koşulda yazmaz (ek emniyet; listede zaten yoklar). */
const SEBO_GECIS_KORUNAN_DESEN = '/^(pdks|puantaj|isci|worker|foreman|foremen|daily_work|daily_worker|employee|ters_|hks|frugro|siparis|ogl|daily_report|cari|stok_kart|depolar)/i';

/** Ekranda gösterilen, aracın hiç dokunmadığı veri. */
function sebo_gecis_korunan_veri(): array
{
    return ['Personel takibi (PDKS, puantaj, işçi takip)', 'Kartlar (cari, stok, ambalaj, palet, depo)', 'OGL siparişleri ve sevkiyatları', 'FruGro', 'HKS gönderimleri ve gönderim raporları', 'Muhasebe (cari hareketleri, faturalar)'];
}

/** Gruplar (sıra: ekran ve çalıştırma sırası). */
function sebo_gecis_gruplar(): array
{
    return [
        'beyanname'    => ['ad' => 'Beyannameler',                     'aciklama' => 'HKS\'ye gönderilmemiş ve OGL sevkiyatına bağlı olmayan beyannameler ile kalemleri.'],
        'palet'        => ['ad' => 'Palet fişleri ve yükleme planı',   'aciklama' => 'Yükleme kayıtları, paletleri, palet malzemeleri ve bunlardan doğan malzeme hareketleri.'],
        'mal_kabul'    => ['ad' => 'Mal kabul (kantar) fişleri',       'aciklama' => 'Kantar fişleri, grupları ve kasa/palet satırları.'],
        'malzeme_stok' => ['ad' => 'Malzeme stok hareketleri',         'aciklama' => 'Elle girilen malzeme giriş, sevk ve düzeltme hareketleri.'],
        'stok_giris'   => ['ad' => 'Stok giriş fişleri (iptal edilir)', 'aciklama' => 'Silinmez; stok modülünün kendi iptaliyle iptal edilir, bağlı cari hareketi de iptal olur.'],
    ];
}

function sebo_gecis_tablo_var(PDO $pdo, string $t): bool
{
    try { $pdo->query("SELECT 1 FROM `$t` LIMIT 0"); return true; } catch (PDOException $e) { return false; }
}

function sebo_gecis_kolon_var(PDO $pdo, string $t, string $k): bool
{
    try { $pdo->query("SELECT `$k` FROM `$t` LIMIT 0"); return true; } catch (PDOException $e) { return false; }
}

/** @param list<int> $ids */
function sebo_gecis_parca(array $ids): array
{
    return array_chunk(array_values(array_unique(array_map('intval', $ids))), 500);
}

/** @return list<int> */
function sebo_gecis_kolon(PDO $pdo, string $sql, array $p = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Son başarılı tam yedek (database_backups), yoksa null. */
function sebo_gecis_son_yedek(PDO $pdo): ?array
{
    if (!sebo_gecis_tablo_var($pdo, 'database_backups')) return null;
    $r = $pdo->query("SELECT id, filename, created_at FROM database_backups WHERE status = 'success' ORDER BY created_at DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function sebo_gecis_yedek_taze(PDO $pdo, ?int $simdi = null): bool
{
    $y = sebo_gecis_son_yedek($pdo);
    if ($y === null) return false;
    $t = strtotime((string)$y['created_at']);
    return $t !== false && $t >= ($simdi ?? time()) - SEBO_GECIS_YEDEK_SAAT * 3600;
}

/** SEBO'dan yüklenmiş kayıt var mı (varsa temiz geçiş artık çalışmaz). */
function sebo_gecis_sebo_verisi_var(PDO $pdo): bool
{
    if (!sebo_pe_hazir($pdo)) return false;
    return (int)$pdo->query('SELECT COUNT(*) FROM sebo_palet_bag WHERE loading_record_id IS NOT NULL')->fetchColumn() > 0;
}

/**
 * Silinecek / korunacak kimlikler. Hiçbir şey yazmaz.
 * @param list<string> $secili
 */
/** Kapsamın imzası: önizlemede gösterilen satırlarla çalıştırmada silinecek satırların aynı olduğunu doğrular. */
function sebo_gecis_imza(array $k): string
{
    $o = [];
    foreach (['beyan_sil', 'kayit_sil', 'palet_sil', 'kantar_sil', 'msm_sil', 'stok_iptal'] as $a) {
        $v = array_map('intval', $k[$a] ?? []);
        sort($v);
        $o[$a] = $v;
    }
    return hash('sha256', (string)json_encode($o));
}

function sebo_gecis_kapsam(PDO $pdo, array $secili): array
{
    $k = ['beyan_sil' => [], 'beyan_koru' => [], 'kayit_sil' => [], 'kayit_koru' => [], 'palet_sil' => [], 'kantar_sil' => [], 'msm_sil' => [], 'stok_iptal' => [], 'koru_neden' => []];

    // Beyannameler: HKS'ye gönderilmiş ya da OGL sevkiyatına aktif bağlı olanlar korunur.
    $tumBeyan = sebo_gecis_tablo_var($pdo, 'customs_declarations') ? sebo_gecis_kolon($pdo, 'SELECT id FROM customs_declarations') : [];
    $koru = [];
    if (sebo_gecis_tablo_var($pdo, 'beyan_hks_bildirim')) {
        foreach (sebo_gecis_kolon($pdo, "SELECT DISTINCT beyan_id FROM beyan_hks_bildirim WHERE durum = 'gonderildi'") as $b) { $koru[$b] = true; $k['koru_neden']['hks'][$b] = true; }
    }
    if (sebo_gecis_tablo_var($pdo, 'siparis_beyan')) {
        foreach (sebo_gecis_kolon($pdo, "SELECT DISTINCT beyan_id FROM siparis_beyan WHERE durum = 'aktif'") as $b) { $koru[$b] = true; $k['koru_neden']['ogl'][$b] = true; }
    }
    foreach ($tumBeyan as $b) {
        if (in_array('beyanname', $secili, true) && !isset($koru[$b])) $k['beyan_sil'][] = $b; else $k['beyan_koru'][] = $b;
    }

    // Korunan beyannamelerin yükleme kayıtları paletleriyle birlikte korunur.
    $kayitKoru = [];
    if ($k['beyan_koru'] && sebo_gecis_kolon_var($pdo, 'customs_declarations', 'loading_record_id')) {
        foreach (sebo_gecis_parca($k['beyan_koru']) as $p) {
            foreach (sebo_gecis_kolon($pdo, 'SELECT loading_record_id FROM customs_declarations WHERE loading_record_id IS NOT NULL AND id IN (' . implode(',', $p) . ')') as $r) $kayitKoru[$r] = true;
        }
    }
    if (in_array('palet', $secili, true) && sebo_gecis_tablo_var($pdo, 'loading_records')) {
        foreach (sebo_gecis_kolon($pdo, 'SELECT id FROM loading_records') as $r) {
            if (isset($kayitKoru[$r])) $k['kayit_koru'][] = $r; else $k['kayit_sil'][] = $r;
        }
        foreach (sebo_gecis_parca($k['kayit_sil']) as $p) {
            $k['palet_sil'] = array_merge($k['palet_sil'], sebo_gecis_kolon($pdo, 'SELECT id FROM loading_pallets WHERE loading_record_id IN (' . implode(',', $p) . ')'));
        }
    } else {
        $k['kayit_koru'] = array_keys($kayitKoru);
    }

    if (in_array('mal_kabul', $secili, true) && sebo_gecis_tablo_var($pdo, 'kantar_fisleri')) {
        $k['kantar_sil'] = sebo_gecis_kolon($pdo, 'SELECT id FROM kantar_fisleri');
    }

    if (sebo_gecis_tablo_var($pdo, 'material_stock_movements')) {
        $silKayit = array_flip($k['kayit_sil']);
        $st = $pdo->query('SELECT id, source_type, source_id FROM material_stock_movements');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $yukleme = (string)$m['source_type'] === 'loading';
            if ($yukleme && isset($silKayit[(int)$m['source_id']])) $k['msm_sil'][] = (int)$m['id'];           // silinen yükleme kaydının hareketi
            elseif (!$yukleme && in_array('malzeme_stok', $secili, true)) $k['msm_sil'][] = (int)$m['id'];     // elle girilen hareket
        }
    }

    if (in_array('stok_giris', $secili, true) && sebo_gecis_tablo_var($pdo, 'stok_fisler')) {
        $k['stok_iptal'] = sebo_gecis_kolon($pdo, "SELECT id FROM stok_fisler WHERE tur = 'giris' AND durum = 'gecerli' AND (kaynak_modul IS NULL OR kaynak_modul = '' OR kaynak_modul = 'kantar') ORDER BY id");
    }
    // Silinecek kantar fişlerine bağlı geçerli stok giriş fişleri (Stok giriş grubu seçilmeden kalırsa yok olmuş fişi gösterir → engel).
    $k['kantar_stok'] = [];
    if ($k['kantar_sil'] && sebo_gecis_tablo_var($pdo, 'stok_fisler')) {
        foreach (sebo_gecis_parca($k['kantar_sil']) as $p) {
            $k['kantar_stok'] = array_merge($k['kantar_stok'], sebo_gecis_kolon($pdo, "SELECT id FROM stok_fisler WHERE kaynak_modul = 'kantar' AND durum = 'gecerli' AND kaynak_id IN (" . implode(',', $p) . ')'));
        }
    }
    return $k;
}

/** @param list<int> $ids */
function sebo_gecis_say_in(PDO $pdo, string $tablo, string $kolon, array $ids): int
{
    if (!$ids || !sebo_gecis_tablo_var($pdo, $tablo)) return 0;
    $n = 0;
    foreach (sebo_gecis_parca($ids) as $p) $n += (int)$pdo->query("SELECT COUNT(*) FROM `$tablo` WHERE `$kolon` IN (" . implode(',', $p) . ')')->fetchColumn();
    return $n;
}

/**
 * ÖNİZLEME: hiçbir şey yazmaz.
 * @param list<string> $secili
 * @return array{imza: string, silinecek: array<string,int>, iptal: array<string,int>, korunacak: array<string,int>, engel: list<string>}
 */
function sebo_gecis_onizle(PDO $pdo, array $secili): array
{
    $secili = array_values(array_intersect($secili, array_keys(sebo_gecis_gruplar())));
    $k = sebo_gecis_kapsam($pdo, $secili);
    $sil = [
        'customs_declarations'      => count($k['beyan_sil']),
        'customs_declaration_items' => sebo_gecis_say_in($pdo, 'customs_declaration_items', sebo_gecis_kolon_var($pdo, 'customs_declaration_items', 'declaration_id') ? 'declaration_id' : 'beyan_id', $k['beyan_sil']),
        'beyan_hks_bildirim'        => sebo_gecis_say_in($pdo, 'beyan_hks_bildirim', 'beyan_id', $k['beyan_sil']),
        'loading_records'           => count($k['kayit_sil']),
        'loading_pallets'           => count($k['palet_sil']),
        'pallet_materials'          => sebo_gecis_say_in($pdo, 'pallet_materials', 'loading_pallet_id', $k['palet_sil']),
        'kantar_fisleri'            => count($k['kantar_sil']),
        'kantar_gruplar'            => sebo_gecis_say_in($pdo, 'kantar_gruplar', 'fis_id', $k['kantar_sil']),
        'kantar_kasa_palet_satir'   => sebo_gecis_say_in($pdo, 'kantar_kasa_palet_satir', 'fis_id', $k['kantar_sil']),
        'material_stock_movements'  => count($k['msm_sil']),
    ];
    $engel = [];
    if (!$secili) $engel[] = 'Hiçbir grup seçilmedi.';
    if (sebo_pe_acik($pdo)) $engel[] = 'SEBO palet eşleştiricisi açık; temiz geçiş eşleştirici açılmadan önce yapılır.';
    if (sebo_gecis_sebo_verisi_var($pdo)) $engel[] = 'SEBO\'dan yüklenmiş palet fişleri var; temiz geçiş artık çalıştırılamaz.';
    if (!sebo_gecis_yedek_taze($pdo)) $engel[] = 'Son ' . SEBO_GECIS_YEDEK_SAAT . ' saatte başarılı tam veritabanı yedeği yok (Yönetim › Veritabanı Yedekleri).';
    if ($k['kantar_stok'] && !in_array('stok_giris', $secili, true)) {
        $engel[] = 'Silinecek mal kabul fişlerine bağlı ' . count($k['kantar_stok']) . ' geçerli stok giriş fişi var; "Stok giriş fişleri" grubunu da seçin ya da "Mal kabul" grubunu çıkarın.';
    }
    return [
        'imza'      => sebo_gecis_imza($k),
        'silinecek' => array_filter($sil),
        'iptal'     => array_filter(['stok_fisler (giriş)' => count($k['stok_iptal'])]),
        'korunacak' => array_filter([
            'HKS\'ye gönderilmiş beyanname'        => count($k['koru_neden']['hks'] ?? []),
            'OGL sevkiyatına bağlı beyanname'      => count($k['koru_neden']['ogl'] ?? []),
            'Korunan beyannamelerin yükleme kaydı' => count($k['kayit_koru']),
        ]),
        'engel'     => $engel,
    ];
}

/**
 * ÇALIŞTIRMA (yalnız sahibin açık onayıyla, ekrandan). Engel varsa hiçbir şey yapmaz.
 * @param list<string> $secili
 */
function sebo_gecis_calistir(PDO $pdo, array $secili, string $onay, int $uid, string $imza = ''): array
{
    $on = sebo_gecis_onizle($pdo, $secili);
    if (tr_buyuk(trim($onay)) !== SEBO_GECIS_ONAY) $on['engel'][] = 'Onay için "' . SEBO_GECIS_ONAY . '" yazılmalı.';
    if (!hash_equals($on['imza'], $imza)) $on['engel'][] = 'Önizlemeden sonra silinecek veri değişti; yeniden Önizle ve sayıları kontrol et.';
    if ($on['engel']) return ['ok' => false, 'hata' => implode(' ', $on['engel']), 'onizleme' => $on];
    $secili = array_values(array_intersect($secili, array_keys(sebo_gecis_gruplar())));
    $k = sebo_gecis_kapsam($pdo, $secili);
    if (!hash_equals($on['imza'], sebo_gecis_imza($k))) return ['ok' => false, 'hata' => 'Silinecek veri çalıştırma sırasında değişti; yeniden Önizle.', 'onizleme' => $on];

    $silinen = [];
    $sil = static function (string $tablo, string $kolon, array $ids) use ($pdo, &$silinen): void {
        if (!$ids || !sebo_gecis_tablo_var($pdo, $tablo)) return;
        if (preg_match(SEBO_GECIS_KORUNAN_DESEN, $tablo)) throw new LogicException('Korunan tabloya silme denendi: ' . $tablo);
        foreach (sebo_gecis_parca($ids) as $p) {
            $silinen[$tablo] = ($silinen[$tablo] ?? 0) + $pdo->exec("DELETE FROM `$tablo` WHERE `$kolon` IN (" . implode(',', $p) . ')');
        }
    };
    $pdo->beginTransaction();
    try {
        $sil('customs_declaration_items', sebo_gecis_kolon_var($pdo, 'customs_declaration_items', 'declaration_id') ? 'declaration_id' : 'beyan_id', $k['beyan_sil']);
        $sil('beyan_hks_bildirim', 'beyan_id', $k['beyan_sil']);
        $sil('customs_declarations', 'id', $k['beyan_sil']);
        $sil('pallet_materials', 'loading_pallet_id', $k['palet_sil']);
        $sil('loading_pallets', 'id', $k['palet_sil']);
        $sil('loading_records', 'id', $k['kayit_sil']);
        $sil('material_stock_movements', 'id', $k['msm_sil']);
        $sil('kantar_gruplar', 'fis_id', $k['kantar_sil']);
        $sil('kantar_kasa_palet_satir', 'fis_id', $k['kantar_sil']);
        $sil('kantar_fisleri', 'id', $k['kantar_sil']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[sebo_gecis_calistir] ' . $e->getMessage());
        return ['ok' => false, 'hata' => 'Silme sırasında hata oldu, hiçbir şey silinmedi (ayrıntı sunucu günlüğünde).', 'onizleme' => $on];
    }

    // Stok giriş fişleri: stok modülünün kendi iptali (her fiş kendi işleminde; ters defter + bağlı cari iptali).
    if ($k['stok_iptal'] && !function_exists('stok_fis_iptal')) require_once __DIR__ . '/stok_core.php';
    $iptal = 0; $iptalHata = [];
    foreach ($k['stok_iptal'] as $fid) {
        $r = stok_fis_iptal($pdo, $fid, 'SEBO TEMİZ GEÇİŞ (TEST VERİSİ)', $uid, null);
        if (!empty($r['ok'])) $iptal++; else $iptalHata[$fid] = (string)($r['hata'] ?? '');
    }

    $yedek = sebo_gecis_son_yedek($pdo);
    audit_log_event('sebo_temiz_gecis', 'palet_fisleri', null, null, [
        'gruplar' => $secili, 'silinen' => $silinen, 'stok_iptal' => $iptal, 'stok_iptal_hata' => count($iptalHata),
        'korunan' => $on['korunacak'], 'yedek' => $yedek['filename'] ?? null,
    ]);
    return ['ok' => true, 'hata' => null, 'silinen' => $silinen, 'stok_iptal' => $iptal, 'stok_iptal_hata' => $iptalHata, 'korunan' => $on['korunacak']];
}
