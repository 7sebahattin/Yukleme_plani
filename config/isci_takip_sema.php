<?php
// =========================================================
// config/isci_takip_sema.php — İşçi Takip modülü veritabanı şeması
//
// 4 tablo:
//   it_isciler  — Çavuşa (owner_user_id) ait işçi kartları
//   it_mesailer — Günlük mesai kayıtları (gun_tipi + fazla_saat)
//   it_ucretler — Geçerlilik tarihli genel veya işçiye özel ücret tanımları
//   it_odemeler — İşçiye yapılan ödemeler (iptal edilebilir; silinmez)
//
// Kurallar:
//   - Çalışma zamanında DDL çalıştırılmaz; şema yalnız isci_takip_migrate() ile kurulur.
//   - Hem MySQL/MariaDB hem SQLite (smoke test) ile tam uyumludur.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/db_tx_helpers.php';

/**
 * İşçi Takip modülünün tablo adları (kurulum sırasıyla).
 *
 * @return list<string>
 */
function isci_takip_tablolar(): array
{
    return ['it_isciler', 'it_mesailer', 'it_ucretler', 'it_odemeler'];
}

/**
 * Tek bir tablonun mevcut olup olmadığını sürücü-bağımsız kontrol eder.
 * MySQL/MariaDB'de SHOW TABLES, SQLite'ta sqlite_master kullanır.
 */
function isci_takip_tablo_var(PDO $pdo, string $tablo): bool
{
    if (!in_array($tablo, isci_takip_tablolar(), true)) {
        return false;
    }
    try {
        if (db_is_sqlite($pdo)) {
            $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1");
            $st->execute([$tablo]);
            return (bool)$st->fetchColumn();
        }
        $mevcut = array_map(
            static fn($t): string => strtolower((string)$t),
            $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)
        );
        return in_array(strtolower($tablo), $mevcut, true);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * 4 tablonun tamamı veritabanında mevcut mu?
 */
function isci_takip_hazir(PDO $pdo): bool
{
    $tablolar = isci_takip_tablolar();
    try {
        if (db_is_sqlite($pdo)) {
            $yer = implode(',', array_fill(0, count($tablolar), '?'));
            $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ($yer)");
            $st->execute($tablolar);
            $bulunan = array_unique(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
            return count($bulunan) === count($tablolar);
        }
        $mevcut = array_map(
            static fn($t): string => strtolower((string)$t),
            $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)
        );
        foreach ($tablolar as $t) {
            if (!in_array(strtolower($t), $mevcut, true)) {
                return false;
            }
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Sürücüye göre tablo DDL ifadelerini döndürür.
 *
 * @return array<string,array{sql:string,indeksler:list<string>}>
 */
function isci_takip_semasi(bool $sqlite = false): array
{
    if ($sqlite) {
        return [
            'it_isciler' => [
                'sql' => "CREATE TABLE IF NOT EXISTS `it_isciler` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `tc` VARCHAR(11) NOT NULL,
  `ad_soyad` VARCHAR(150) NOT NULL,
  `telefon` VARCHAR(30) NOT NULL,
  `medeni_durum` VARCHAR(20) NOT NULL,
  `egitim_durum` VARCHAR(30) NOT NULL,
  `aciklama` TEXT NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `aktif` INTEGER NOT NULL DEFAULT 1,
  `created_by` INTEGER NULL DEFAULT NULL,
  `updated_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE(`owner_user_id`, `tc`)
)",
                'indeksler' => [
                    "CREATE INDEX IF NOT EXISTS `idx_it_isciler_owner_aktif_ad` ON `it_isciler` (`owner_user_id`, `aktif`, `ad_soyad`)",
                ],
            ],
            'it_mesailer' => [
                'sql' => "CREATE TABLE IF NOT EXISTS `it_mesailer` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `isci_id` INTEGER NOT NULL,
  `tarih` DATE NOT NULL,
  `gun_tipi` VARCHAR(10) NOT NULL DEFAULT '',
  `fazla_saat` INTEGER NOT NULL DEFAULT 0,
  `notlar` VARCHAR(255) NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `created_by` INTEGER NULL DEFAULT NULL,
  `updated_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE(`owner_user_id`, `isci_id`, `tarih`)
)",
                'indeksler' => [
                    "CREATE INDEX IF NOT EXISTS `idx_it_mesailer_owner_tarih` ON `it_mesailer` (`owner_user_id`, `tarih`)",
                ],
            ],
            'it_ucretler' => [
                'sql' => "CREATE TABLE IF NOT EXISTS `it_ucretler` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `isci_id` INTEGER NULL DEFAULT NULL,
  `gecerlilik_tarihi` DATE NOT NULL,
  `tam_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `yarim_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `fazla_saat_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `aciklama` VARCHAR(200) NULL DEFAULT NULL,
  `created_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL
)",
                'indeksler' => [
                    "CREATE INDEX IF NOT EXISTS `idx_it_ucretler_owner_isci_tarih` ON `it_ucretler` (`owner_user_id`, `isci_id`, `gecerlilik_tarihi`)",
                ],
            ],
            'it_odemeler' => [
                'sql' => "CREATE TABLE IF NOT EXISTS `it_odemeler` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `isci_id` INTEGER NOT NULL,
  `odeme_tarihi` DATE NOT NULL,
  `tutar` DECIMAL(12,2) NOT NULL,
  `odeme_tipi` VARCHAR(20) NOT NULL DEFAULT 'NAKIT',
  `aciklama` VARCHAR(255) NULL DEFAULT NULL,
  `durum` VARCHAR(15) NOT NULL DEFAULT 'gecerli',
  `iptal_nedeni` VARCHAR(200) NULL DEFAULT NULL,
  `iptal_by` INTEGER NULL DEFAULT NULL,
  `iptal_at` DATETIME NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `created_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL
)",
                'indeksler' => [
                    "CREATE INDEX IF NOT EXISTS `idx_it_odemeler_owner_isci_tarih` ON `it_odemeler` (`owner_user_id`, `isci_id`, `odeme_tarihi`)",
                ],
            ],
        ];
    }

    return [
        'it_isciler' => [
            'sql' => "CREATE TABLE IF NOT EXISTS `it_isciler` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `owner_user_id` INT NOT NULL,
  `tc` VARCHAR(11) NOT NULL,
  `ad_soyad` VARCHAR(150) NOT NULL,
  `telefon` VARCHAR(30) NOT NULL,
  `medeni_durum` VARCHAR(20) NOT NULL,
  `egitim_durum` VARCHAR(30) NOT NULL,
  `aciklama` TEXT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `aktif` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` INT NULL DEFAULT NULL,
  `updated_by` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE KEY `uq_it_isciler_owner_tc` (`owner_user_id`, `tc`),
  KEY `idx_it_isciler_owner_aktif_ad` (`owner_user_id`, `aktif`, `ad_soyad`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'indeksler' => [],
        ],
        'it_mesailer' => [
            'sql' => "CREATE TABLE IF NOT EXISTS `it_mesailer` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `owner_user_id` INT NOT NULL,
  `isci_id` INT NOT NULL,
  `tarih` DATE NOT NULL,
  `gun_tipi` VARCHAR(10) NOT NULL DEFAULT '',
  `fazla_saat` TINYINT NOT NULL DEFAULT 0,
  `notlar` VARCHAR(255) NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `created_by` INT NULL DEFAULT NULL,
  `updated_by` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE KEY `uq_it_mesailer_owner_isci_tarih` (`owner_user_id`, `isci_id`, `tarih`),
  KEY `idx_it_mesailer_owner_tarih` (`owner_user_id`, `tarih`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'indeksler' => [],
        ],
        'it_ucretler' => [
            'sql' => "CREATE TABLE IF NOT EXISTS `it_ucretler` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `owner_user_id` INT NOT NULL,
  `isci_id` INT NULL DEFAULT NULL,
  `gecerlilik_tarihi` DATE NOT NULL,
  `tam_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `yarim_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `fazla_saat_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `aciklama` VARCHAR(200) NULL DEFAULT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  KEY `idx_it_ucretler_owner_isci_tarih` (`owner_user_id`, `isci_id`, `gecerlilik_tarihi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'indeksler' => [],
        ],
        'it_odemeler' => [
            'sql' => "CREATE TABLE IF NOT EXISTS `it_odemeler` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `owner_user_id` INT NOT NULL,
  `isci_id` INT NOT NULL,
  `odeme_tarihi` DATE NOT NULL,
  `tutar` DECIMAL(12,2) NOT NULL,
  `odeme_tipi` VARCHAR(20) NOT NULL DEFAULT 'NAKIT',
  `aciklama` VARCHAR(255) NULL DEFAULT NULL,
  `durum` VARCHAR(15) NOT NULL DEFAULT 'gecerli',
  `iptal_nedeni` VARCHAR(200) NULL DEFAULT NULL,
  `iptal_by` INT NULL DEFAULT NULL,
  `iptal_at` DATETIME NULL DEFAULT NULL,
  `depo` VARCHAR(120) NOT NULL DEFAULT '',
  `created_by` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  KEY `idx_it_odemeler_owner_isci_tarih` (`owner_user_id`, `isci_id`, `odeme_tarihi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'indeksler' => [],
        ],
    ];
}

/**
 * İdempotent tablo kurulumu — yalnız migrate.php › İşçi Takip kartından çağrılır.
 *
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function isci_takip_migrate(PDO $pdo): array
{
    $sqlite = db_is_sqlite($pdo);
    $sema = isci_takip_semasi($sqlite);
    $rapor = [];

    foreach (isci_takip_tablolar() as $ad) {
        if (isci_takip_tablo_var($pdo, $ad)) {
            $rapor[] = [
                'tablo' => $ad,
                'durum' => 'mevcut',
                'mesaj' => 'Tablo zaten mevcut.',
            ];
            continue;
        }
        try {
            $pdo->exec($sema[$ad]['sql']);
            foreach ($sema[$ad]['indeksler'] as $idxSql) {
                $pdo->exec($idxSql);
            }
            $rapor[] = [
                'tablo' => $ad,
                'durum' => 'olusturuldu',
                'mesaj' => 'Tablo oluşturuldu.',
            ];
        } catch (Throwable $e) {
            error_log('[isci_takip_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = [
                'tablo' => $ad,
                'durum' => 'hata',
                'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).',
            ];
        }
    }

    return $rapor;
}
