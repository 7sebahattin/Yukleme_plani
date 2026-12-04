<?php
// =========================================================
// config/buyuk_harf.php — Türkçe BÜYÜK HARF çekirdek kütüphanesi (v624)
// config/helpers.php tarafından yüklenir (include-only; doğrudan erişim 404).
//
// KURAL (sahip kararı, 2026-12):
// Sisteme girilen HER metin karakteri Türkçe BÜYÜK HARF (i→İ, ı→I, ş→Ş,
// ğ→Ğ, ü→Ü, ö→Ö, ç→Ç) ile işlenir ve veritabanına BÜYÜK HARF kaydedilir.
// İngilizce ihracat belgeleri / ASCII kod alanları İngilizce ASCII BÜYÜK HARF
// (`tr_buyuk_ascii`) kullanır (i→I, İ→I, ı→I).
// İstisnalar: şifre/PIN, e-posta adresi, giriş kullanıcı adı (username),
// URL/API/SMTP/IMAP/HKS servis ayarları, Mail Merkezi giden e-posta metinleri
// ve teknik makine/enum anahtarları.
// =========================================================

declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

/**
 * Türkçe BÜYÜK HARF normalizasyonu.
 * - `i → İ`, `ı → I` ve tüm Türkçe harfler doğru büyütülür.
 * - Birleşik nokta (U+0307) kaynaklı bozulmalar önlenir.
 * - `$cokSatir = false` (varsayılan): tüm boşluklar tek boşluğa indirilir (`tr_upper` uyumlu).
 * - `$cokSatir = true`: `<textarea>` satır sonları (`\n`) korunur, yatay çoklu boşluk sadeleşir.
 */
function tr_buyuk(?string $deger, bool $cokSatir = false): string
{
    if ($deger === null) return '';
    if ($cokSatir) {
        $v = str_replace(["\r\n", "\r"], "\n", $deger);
        $v = trim($v);
        if ($v === '') return '';
        $v = (string)preg_replace('/[ \t]+/u', ' ', $v);
        $v = (string)preg_replace('/ *\n */u', "\n", $v);
    } else {
        $v = trim($deger);
        if ($v === '') return '';
        $v = (string)preg_replace('/\s+/u', ' ', $v);
    }
    // Ayrışmış (NFD) noktalı i/I + U+0307 birleşimini tek İ yap
    $v = str_replace(["i\xCC\x87", "I\xCC\x87"], 'İ', $v);
    $v = str_replace(['i', 'ı'], ['İ', 'I'], $v);
    return mb_strtoupper($v, 'UTF-8');
}

/**
 * İngilizce ihracat / ASCII kod alanları için büyük harf dönüşümü.
 * İngilizce `i → I` olur (`İ` üretmez); yanlışlıkla girilen `ı`/`İ` de `I` olur.
 */
function tr_buyuk_ascii(?string $deger, bool $cokSatir = false): string
{
    if ($deger === null) return '';
    if ($cokSatir) {
        $v = str_replace(["\r\n", "\r"], "\n", $deger);
        $v = trim($v);
        if ($v === '') return '';
        $v = (string)preg_replace('/[ \t]+/u', ' ', $v);
        $v = (string)preg_replace('/ *\n */u', "\n", $v);
    } else {
        $v = trim($deger);
        if ($v === '') return '';
        $v = (string)preg_replace('/\s+/u', ' ', $v);
    }
    $v = str_replace(["i\xCC\x87", "I\xCC\x87", 'İ', 'ı'], 'I', $v);
    return mb_strtoupper($v, 'UTF-8');
}

/**
 * Bir girdi dizisindeki belirtilen anahtarları toplu olarak büyütür.
 * Anahtar yoksa veya null ise dokunmaz (isteğe bağlı alanların null anlamını korur).
 *
 * @param array<string,mixed> $veri
 * @param list<string> $tekSatir  Tek satır Türkçe BÜYÜK HARF alanları
 * @param list<string> $cokSatir  Çok satır (`\n` koruyan) Türkçe BÜYÜK HARF alanları
 * @param list<string> $ascii     İngilizce / ASCII BÜYÜK HARF alanları
 * @return array<string,mixed>
 */
function tr_buyuk_alanlar(array $veri, array $tekSatir = [], array $cokSatir = [], array $ascii = []): array
{
    foreach ($tekSatir as $k) {
        if (array_key_exists($k, $veri) && is_string($veri[$k])) {
            $veri[$k] = tr_buyuk($veri[$k], false);
        }
    }
    foreach ($cokSatir as $k) {
        if (array_key_exists($k, $veri) && is_string($veri[$k])) {
            $veri[$k] = tr_buyuk($veri[$k], true);
        }
    }
    foreach ($ascii as $k) {
        if (array_key_exists($k, $veri) && is_string($veri[$k])) {
            $veri[$k] = tr_buyuk_ascii($veri[$k], false);
        }
    }
    return $veri;
}

/**
 * Türkçe küçük harf dönüşümü (`İ → i`, `I → ı`) — arama sorgularında
 * geçmiş küçük/karma kayıtlarla yeni BÜYÜK HARF kayıtları birlikte bulmak için.
 */
function tr_kucuk(?string $deger): string
{
    if ($deger === null) return '';
    $v = trim($deger);
    if ($v === '') return '';
    $v = str_replace(["i\xCC\x87", "I\xCC\x87", 'İ', 'I'], ['i', 'i', 'i', 'ı'], $v);
    return mb_strtolower($v, 'UTF-8');
}

/**
 * Çoklu sütunda Türkçe harf-duyarsız SQL LIKE koşulu üretir.
 * Hem yeni BÜYÜK HARF (İ/I) hem geçmiş karma/küçük harf kayıtları
 * MySQL (`utf8mb4_unicode_ci`) ve SQLite'ta birlikte eşleştirir.
 *
 * @param list<string> $kolonlar
 * @param list<mixed>  $params
 */
function tr_arama_like(array $kolonlar, string $arama, array &$params): string
{
    $ham = trim($arama);
    $varyant = array_values(array_unique(array_filter([
        $ham,
        tr_buyuk($ham),
        tr_kucuk($ham),
    ], static fn(string $s): bool => $s !== '')));
    if (!$varyant || !$kolonlar) return '1=1';
    $parcalar = [];
    foreach ($kolonlar as $kol) {
        foreach ($varyant as $v) {
            $parcalar[] = "$kol LIKE ?";
            $params[] = '%' . $v . '%';
        }
    }
    return '(' . implode(' OR ', $parcalar) . ')';
}

/**
 * Verilen dizgede henüz büyütülmemiş küçük harf var mı? (Türkçe `tr_buyuk` ile kıyaslar)
 */
function tr_buyuk_mu(string $deger, bool $cokSatir = false): bool
{
    if ($deger === '') return true;
    return $deger === tr_buyuk($deger, $cokSatir);
}

/**
 * Canlı DB'de daha önce tohumlanmış SİSTEM SABİTLERİNİN tanım listesi.
 * YALNIZ sabit/tohum satırları hedeflenir — geçmiş kullanıcı işlem verilerine dokunulmaz!
 *
 * @return list<array{ad:string,tablo:string,kolon:string,kosul:string,cok_satir?:bool,benzersiz_grup?:list<string>}>
 */
function buyuk_harf_sabit_hedefleri(): array
{
    return [
        ['ad' => 'Çıkış Nedenleri (material_definitions)', 'tablo' => 'material_definitions', 'kolon' => 'name', 'kosul' => "type = 'cikis_nedeni'"],
        ['ad' => 'İşçi Tipleri (worker_types)',            'tablo' => 'worker_types',         'kolon' => 'name', 'kosul' => '1=1'],
        ['ad' => 'Cari Tanımları (cari_tanimlar)',         'tablo' => 'cari_tanimlar',        'kolon' => 'ad',   'kosul' => '1=1', 'benzersiz_grup' => ['tur']],
        ['ad' => 'Stok Tanımları (stok_tanimlar)',         'tablo' => 'stok_tanimlar',        'kolon' => 'ad',   'kosul' => '1=1', 'benzersiz_grup' => ['tur']],
        ['ad' => 'Fatura Tanımları — Ad',                  'tablo' => 'fatura_tanimlar',      'kolon' => 'ad',   'kosul' => '1=1', 'benzersiz_grup' => ['tur']],
        ['ad' => 'Fatura Tanımları — Şablon Metni',        'tablo' => 'fatura_tanimlar',      'kolon' => 'metin','kosul' => "metin IS NOT NULL AND metin <> ''", 'cok_satir' => true],
        ['ad' => 'Kasa Tanımları (kasa_tanimlar)',         'tablo' => 'kasa_tanimlar',        'kolon' => 'ad',   'kosul' => '1=1', 'benzersiz_grup' => ['tur']],
        ['ad' => 'Çek-Senet Tanımları (ceksenet_tanimlar)','tablo' => 'ceksenet_tanimlar',    'kolon' => 'ad',   'kosul' => '1=1', 'benzersiz_grup' => ['tur']],
        ['ad' => 'Döviz Tanımları (doviz_tanimlar)',       'tablo' => 'doviz_tanimlar',       'kolon' => 'ad',   'kosul' => '1=1'],
        ['ad' => 'Tek Düzen Hesap Planı (sistem=1)',       'tablo' => 'muh_hesap_plani',      'kolon' => 'ad',   'kosul' => 'sistem = 1'],
        ['ad' => 'Maliyet Varsayılan Şablonu — Ad',        'tablo' => 'cost_templates',       'kolon' => 'name', 'kosul' => 'is_default = 1'],
        ['ad' => 'Maliyet Varsayılan Şablonu — Açıklama',  'tablo' => 'cost_templates',       'kolon' => 'description', 'kosul' => "is_default = 1 AND description <> ''"],
    ];
}

/**
 * Mevcut DB'deki sabit tablolarda kaç satırın henüz küçük harf içerdiğini salt okunur sayar.
 *
 * @return array{hazir:bool,toplam_bekleyen:int,kalemler:list<array{ad:string,tablo:string,var:bool,bekleyen:int}>}
 */
function buyuk_harf_sabit_durum(PDO $pdo): array
{
    $kalemler = [];
    $toplam = 0;
    foreach (buyuk_harf_sabit_hedefleri() as $h) {
        $tablo = $h['tablo'];
        $kolon = $h['kolon'];
        $cokSatir = !empty($h['cok_satir']);
        try {
            $st = $pdo->query("SELECT id, `$kolon` AS val FROM `$tablo` WHERE {$h['kosul']}");
            $bek = 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $val = (string)($r['val'] ?? '');
                if ($val !== '' && $val !== tr_buyuk($val, $cokSatir)) {
                    $bek++;
                }
            }
            $toplam += $bek;
            $kalemler[] = ['ad' => $h['ad'], 'tablo' => $tablo, 'var' => true, 'bekleyen' => $bek];
        } catch (PDOException $e) {
            $kalemler[] = ['ad' => $h['ad'], 'tablo' => $tablo, 'var' => false, 'bekleyen' => 0];
        }
    }
    return ['hazir' => $toplam === 0, 'toplam_bekleyen' => $toplam, 'kalemler' => $kalemler];
}

/**
 * Canlı DB'deki sistem sabitlerini tek seferlik idempotent olarak Türkçe BÜYÜK HARFE çeker.
 * YALNIZ migrate.php › "Sabitleri Büyüt" kartından (admin, açık GO) çağrılır.
 * Benzersizlik (UNIQUE) çakışması varsa o satırı atlayıp raporlar; hata fırlatmaz.
 *
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function buyuk_harf_sabit_guncelle(PDO $pdo): array
{
    $rapor = [];
    foreach (buyuk_harf_sabit_hedefleri() as $h) {
        $tablo = $h['tablo'];
        $kolon = $h['kolon'];
        $cokSatir = !empty($h['cok_satir']);
        $grupKolonlar = $h['benzersiz_grup'] ?? [];
        $ekSec = $grupKolonlar !== [] ? (', ' . implode(', ', array_map(static fn($c) => "`$c`", $grupKolonlar))) : '';
        try {
            $satirlar = $pdo->query("SELECT id, `$kolon` AS val{$ekSec} FROM `$tablo` WHERE {$h['kosul']}")->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $rapor[] = ['tablo' => $h['ad'], 'durum' => 'atlandi', 'mesaj' => 'Tablo henüz kurulu değil (atlandı).'];
            continue;
        }
        $guncellenen = 0;
        $cakisan = 0;
        $upd = $pdo->prepare("UPDATE `$tablo` SET `$kolon` = ? WHERE id = ?");
        foreach ($satirlar as $r) {
            $eski = (string)($r['val'] ?? '');
            if ($eski === '') continue;
            $yeni = tr_buyuk($eski, $cokSatir);
            if ($yeni === $eski) continue;
            try {
                $upd->execute([$yeni, (int)$r['id']]);
                $guncellenen++;
            } catch (PDOException $e) {
                $cakisan++;
            }
        }
        if ($guncellenen === 0 && $cakisan === 0) {
            $rapor[] = ['tablo' => $h['ad'], 'durum' => 'var', 'mesaj' => 'Tüm sabitler zaten büyük harf.'];
        } else {
            $ek = $cakisan > 0 ? " ($cakisan çakışan satır korundu)" : '';
            $rapor[] = ['tablo' => $h['ad'], 'durum' => 'guncellendi', 'mesaj' => $guncellenen . ' sabit büyütüldü' . $ek . '.'];
        }
    }
    return $rapor;
}
