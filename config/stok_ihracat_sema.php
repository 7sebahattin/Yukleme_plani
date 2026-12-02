<?php
// =========================================================
// config/stok_ihracat_sema.php — Stok kartı ihracat alanları şeması (v615; include-only; yalnız fonksiyon bildirir)
//
// stok_kartlar'a 2 isteğe bağlı (NULL) kolon:
//   ingilizce_ad VARCHAR(200) NULL DEFAULT NULL  (ürün ve malzeme kartları için İngilizce ad)
//   gtip         VARCHAR(12)  NULL DEFAULT NULL  (yalnız ürün kartı için en çok 12 rakamlı GTİP No)
// Şema YALNIZ migrate.php › "Stok — İngilizce ad · GTİP No" kartından kurulur (stok_ihracat_migrate; açık GO ile).
// Sayfalar/çekirdek ALTER ATMAZ: kolonlar yokken stok_ihracat_hazir() false → alanlar gizli, kayıt onları yazmaz (fail-soft).
// stok_tablolar() yeni kurulum DDL'i bu kolonları zaten içerir; ALTER'lar yalnız burada.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** v615: İngilizce ad · GTİP No alanları eksik olduğunda yöneticiye gösterilen kurulum notu. */
const STOK_IHRACAT_SEMA_MESAJ = 'İngilizce ad ve GTİP No alanları için yönetici: migrate.php › "Stok — İngilizce ad · GTİP No" kartını basın.';

/** @return list<array{0:string,1:string}> [kolon, tanım] — sıra = ALTER sırası */
function stok_ihracat_kolonlari(): array
{
    return [
        ['ingilizce_ad', 'VARCHAR(200) NULL DEFAULT NULL'],
        ['gtip', 'VARCHAR(12) NULL DEFAULT NULL'],
    ];
}

function stok_ihracat_kolon_var(PDO $pdo, string $kolon): bool
{
    try { $pdo->query("SELECT `$kolon` FROM `stok_kartlar` LIMIT 0"); return true; } catch (PDOException $e) { return false; }
}

/** İki ihracat kolonu da var mı? İstek içi önbellek (yalnız olumlu sonuç; PDO başına → migrasyondan sonra sayfa hemen görür). */
function stok_ihracat_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT ingilizce_ad, gtip FROM `stok_kartlar` LIMIT 0');
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Kart durumu (önbelleksiz; migrate kartı için). @return array{kolonlar:bool,hazir:bool} */
function stok_ihracat_durum(PDO $pdo): array
{
    $kol = true;
    foreach (stok_ihracat_kolonlari() as [$k]) {
        if (!stok_ihracat_kolon_var($pdo, $k)) { $kol = false; break; }
    }
    return ['kolonlar' => $kol, 'hazir' => $kol];
}

/**
 * İdempotent ihracat şeması (yalnız migrate.php kartı). Adımlar: stok_kartlar'a 2 kolon (ingilizce_ad, gtip).
 * Her adım bir sonuç satırı: durum var|eklendi|hata. Stok tabloları yoksa tek "hata" satırı (önce Stok kartı).
 * @return list<array{adim:string,durum:string,mesaj:string}>
 */
function stok_ihracat_migrate(PDO $pdo): array
{
    if (!stok_hazir($pdo)) return [['adim' => 'stok_kartlar', 'durum' => 'hata', 'mesaj' => 'Önce Stok (muhasebe) tablolarını oluşturun.']];
    $rapor = [];
    foreach (stok_ihracat_kolonlari() as [$kolon, $tanim]) {
        if (stok_ihracat_kolon_var($pdo, $kolon)) {
            $rapor[] = ['adim' => "stok_kartlar.$kolon", 'durum' => 'var', 'mesaj' => 'Kolon zaten mevcut.'];
            continue;
        }
        try {
            $pdo->exec("ALTER TABLE `stok_kartlar` ADD COLUMN `$kolon` $tanim");
            $rapor[] = ['adim' => "stok_kartlar.$kolon", 'durum' => 'eklendi', 'mesaj' => 'Kolon eklendi.'];
        } catch (PDOException $e) {
            error_log('[stok_ihracat_migrate] ' . $kolon . ': ' . $e->getMessage());
            $rapor[] = ['adim' => "stok_kartlar.$kolon", 'durum' => 'hata', 'mesaj' => 'Kolon eklenemedi (ayrıntı sunucu günlüğünde).'];
        }
    }
    return $rapor;
}
