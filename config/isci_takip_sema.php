<?php
// =========================================================
// config/isci_takip_sema.php — İşçi Takip modülü veritabanı şeması (v664)
//
// 5 tablo:
//   it_isci_tipleri — Çavuşa (owner_user_id) ait işçi tipleri (AYAKÇI, ŞERİTÇİ vb.)
//   it_isciler      — Çavuşa (owner_user_id) ait işçi kartları (TC veya yabancı/pasaport + tip)
//   it_mesailer     — Günlük mesai kayıtları (gun_tipi + fazla_saat)
//   it_ucretler     — Geçerlilik tarihli genel, işçi tipine özel veya işçiye özel ücret tanımları
//   it_odemeler     — İşçiye yapılan ödemeler (iptal edilebilir; silinmez)
//
// Kurallar:
//   - Çalışma zamanında DDL çalıştırılmaz; şema yalnız isci_takip_migrate() ile kurulur/güncellenir.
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
    return ['it_isci_tipleri', 'it_isciler', 'it_mesailer', 'it_ucretler', 'it_odemeler'];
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
 * Verilen İşçi Takip tablosunun sütun meta bilgisini döndürür.
 *
 * @return array<string,array{name:string,nullable:bool}>
 */
function isci_takip_tablo_kolonlar(PDO $pdo, string $tablo): array
{
    if (!in_array($tablo, isci_takip_tablolar(), true)) {
        return [];
    }
    try {
        $out = [];
        if (db_is_sqlite($pdo)) {
            $st = $pdo->query("PRAGMA table_info(`$tablo`)");
            if (!$st) {
                return [];
            }
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ad = (string)($r['name'] ?? '');
                if ($ad === '') {
                    continue;
                }
                $out[strtolower($ad)] = [
                    'name'     => $ad,
                    'nullable' => ((int)($r['notnull'] ?? 0)) === 0,
                ];
            }
            return $out;
        }
        $st = $pdo->query("SHOW COLUMNS FROM `$tablo`");
        if (!$st) {
            return [];
        }
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ad = (string)($r['Field'] ?? '');
            if ($ad === '') {
                continue;
            }
            $out[strtolower($ad)] = [
                'name'     => $ad,
                'nullable' => strtoupper((string)($r['Null'] ?? '')) === 'YES',
            ];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

function _it_mysql_indeks_var(PDO $pdo, string $tablo, string $indeksAd): bool
{
    if (!in_array($tablo, isci_takip_tablolar(), true)) {
        return false;
    }
    try {
        $st = $pdo->query("SHOW INDEX FROM `$tablo`");
        if (!$st) {
            return false;
        }
        $hedef = strtolower($indeksAd);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (strtolower((string)($r['Key_name'] ?? '')) === $hedef) {
                return true;
            }
        }
        return false;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * 5 tablonun tamamı ve v664 sütunları (it_isciler.yabanci/pasaport_no/isci_tipi_id + tc nullable,
 * it_ucretler.isci_tipi_id) veritabanında mevcut mu?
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
            if (count($bulunan) !== count($tablolar)) {
                return false;
            }
        } else {
            $mevcut = array_map(
                static fn($t): string => strtolower((string)$t),
                $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)
            );
            foreach ($tablolar as $t) {
                if (!in_array(strtolower($t), $mevcut, true)) {
                    return false;
                }
            }
        }

        $isciKol = isci_takip_tablo_kolonlar($pdo, 'it_isciler');
        if (
            !isset($isciKol['yabanci'], $isciKol['pasaport_no'], $isciKol['isci_tipi_id'], $isciKol['tc'])
            || !$isciKol['tc']['nullable']
        ) {
            return false;
        }

        $ucretKol = isci_takip_tablo_kolonlar($pdo, 'it_ucretler');
        if (!isset($ucretKol['isci_tipi_id'])) {
            return false;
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
            'it_isci_tipleri' => [
                'sql' => "CREATE TABLE IF NOT EXISTS `it_isci_tipleri` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `ad` VARCHAR(80) NOT NULL,
  `aktif` INTEGER NOT NULL DEFAULT 1,
  `sira` INTEGER NOT NULL DEFAULT 0,
  `created_by` INTEGER NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE(`owner_user_id`, `ad`)
)",
                'indeksler' => [
                    "CREATE INDEX IF NOT EXISTS `idx_it_isci_tipleri_owner_aktif_sira` ON `it_isci_tipleri` (`owner_user_id`, `aktif`, `sira`, `ad`)",
                ],
            ],
            'it_isciler' => [
                'sql' => "CREATE TABLE IF NOT EXISTS `it_isciler` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `owner_user_id` INTEGER NOT NULL,
  `tc` VARCHAR(11) NULL DEFAULT NULL,
  `yabanci` INTEGER NOT NULL DEFAULT 0,
  `pasaport_no` VARCHAR(40) NULL DEFAULT NULL,
  `isci_tipi_id` INTEGER NULL DEFAULT NULL,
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
                    "CREATE INDEX IF NOT EXISTS `idx_it_isciler_owner_tip` ON `it_isciler` (`owner_user_id`, `isci_tipi_id`)",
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
  `isci_tipi_id` INTEGER NULL DEFAULT NULL,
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
                    "CREATE INDEX IF NOT EXISTS `idx_it_ucretler_owner_tip_tarih` ON `it_ucretler` (`owner_user_id`, `isci_tipi_id`, `gecerlilik_tarihi`)",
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
        'it_isci_tipleri' => [
            'sql' => "CREATE TABLE IF NOT EXISTS `it_isci_tipleri` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `owner_user_id` INT NOT NULL,
  `ad` VARCHAR(80) NOT NULL,
  `aktif` TINYINT(1) NOT NULL DEFAULT 1,
  `sira` INT NOT NULL DEFAULT 0,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  UNIQUE KEY `uq_it_isci_tipleri_owner_ad` (`owner_user_id`, `ad`),
  KEY `idx_it_isci_tipleri_owner_aktif_sira` (`owner_user_id`, `aktif`, `sira`, `ad`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'indeksler' => [],
        ],
        'it_isciler' => [
            'sql' => "CREATE TABLE IF NOT EXISTS `it_isciler` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `owner_user_id` INT NOT NULL,
  `tc` VARCHAR(11) NULL DEFAULT NULL,
  `yabanci` TINYINT(1) NOT NULL DEFAULT 0,
  `pasaport_no` VARCHAR(40) NULL DEFAULT NULL,
  `isci_tipi_id` INT NULL DEFAULT NULL,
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
  KEY `idx_it_isciler_owner_aktif_ad` (`owner_user_id`, `aktif`, `ad_soyad`),
  KEY `idx_it_isciler_owner_tip` (`owner_user_id`, `isci_tipi_id`)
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
  `isci_tipi_id` INT NULL DEFAULT NULL,
  `gecerlilik_tarihi` DATE NOT NULL,
  `tam_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `yarim_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `fazla_saat_ucret` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `aciklama` VARCHAR(200) NULL DEFAULT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  KEY `idx_it_ucretler_owner_isci_tarih` (`owner_user_id`, `isci_id`, `gecerlilik_tarihi`),
  KEY `idx_it_ucretler_owner_tip_tarih` (`owner_user_id`, `isci_tipi_id`, `gecerlilik_tarihi`)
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
 * Mevcut it_isciler tablosunu v664 şemasına idempotent yükseltir.
 *
 * @return list<string> Yapılan değişikliklerin kısa adları
 */
function _it_migrate_it_isciler(PDO $pdo, bool $sqlite, array $sema): array
{
    $kolonlar = isci_takip_tablo_kolonlar($pdo, 'it_isciler');
    $degisen = [];

    if ($sqlite) {
        $tcNullable = $kolonlar['tc']['nullable'] ?? false;
        if (!$tcNullable) {
            if (!isset($kolonlar['yabanci'])) {
                $degisen[] = 'yabanci';
            }
            if (!isset($kolonlar['pasaport_no'])) {
                $degisen[] = 'pasaport_no';
            }
            if (!isset($kolonlar['isci_tipi_id'])) {
                $degisen[] = 'isci_tipi_id';
            }
            $degisen[] = 'tc (NULL)';

            $yabanciExpr = isset($kolonlar['yabanci']) ? '`yabanci`' : '0';
            $pasaportExpr = isset($kolonlar['pasaport_no']) ? '`pasaport_no`' : 'NULL';
            $tipExpr = isset($kolonlar['isci_tipi_id']) ? '`isci_tipi_id`' : 'NULL';

            $tx = !$pdo->inTransaction();
            if ($tx) {
                $pdo->beginTransaction();
            }
            try {
                $pdo->exec('DROP TABLE IF EXISTS `it_isciler__v664_mig`');
                $tmpSql = str_replace(
                    'CREATE TABLE IF NOT EXISTS `it_isciler`',
                    'CREATE TABLE `it_isciler__v664_mig`',
                    $sema['it_isciler']['sql']
                );
                $pdo->exec($tmpSql);
                $pdo->exec(
                    'INSERT INTO `it_isciler__v664_mig` '
                    . '(`id`, `owner_user_id`, `tc`, `yabanci`, `pasaport_no`, `isci_tipi_id`, `ad_soyad`, `telefon`, `medeni_durum`, `egitim_durum`, `aciklama`, `depo`, `aktif`, `created_by`, `updated_by`, `created_at`, `updated_at`) '
                    . "SELECT `id`, `owner_user_id`, `tc`, $yabanciExpr, $pasaportExpr, $tipExpr, `ad_soyad`, `telefon`, `medeni_durum`, `egitim_durum`, `aciklama`, `depo`, `aktif`, `created_by`, `updated_by`, `created_at`, `updated_at` FROM `it_isciler`"
                );
                $pdo->exec('DROP TABLE `it_isciler`');
                $pdo->exec('ALTER TABLE `it_isciler__v664_mig` RENAME TO `it_isciler`');
                foreach ($sema['it_isciler']['indeksler'] as $idxSql) {
                    $pdo->exec($idxSql);
                }
                if ($tx && $pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (Throwable $e) {
                if ($tx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            return $degisen;
        }

        if (!isset($kolonlar['yabanci'])) {
            $pdo->exec('ALTER TABLE `it_isciler` ADD COLUMN `yabanci` INTEGER NOT NULL DEFAULT 0');
            $degisen[] = 'yabanci';
        }
        if (!isset($kolonlar['pasaport_no'])) {
            $pdo->exec('ALTER TABLE `it_isciler` ADD COLUMN `pasaport_no` VARCHAR(40) NULL DEFAULT NULL');
            $degisen[] = 'pasaport_no';
        }
        if (!isset($kolonlar['isci_tipi_id'])) {
            $pdo->exec('ALTER TABLE `it_isciler` ADD COLUMN `isci_tipi_id` INTEGER NULL DEFAULT NULL');
            $degisen[] = 'isci_tipi_id';
        }
        foreach ($sema['it_isciler']['indeksler'] as $idxSql) {
            $pdo->exec($idxSql);
        }
        return $degisen;
    }

    // MySQL / MariaDB
    if (!isset($kolonlar['yabanci'])) {
        $pdo->exec('ALTER TABLE `it_isciler` ADD COLUMN `yabanci` TINYINT(1) NOT NULL DEFAULT 0');
        $degisen[] = 'yabanci';
    }
    if (!isset($kolonlar['pasaport_no'])) {
        $pdo->exec('ALTER TABLE `it_isciler` ADD COLUMN `pasaport_no` VARCHAR(40) NULL DEFAULT NULL');
        $degisen[] = 'pasaport_no';
    }
    if (!isset($kolonlar['isci_tipi_id'])) {
        $pdo->exec('ALTER TABLE `it_isciler` ADD COLUMN `isci_tipi_id` INT NULL DEFAULT NULL');
        $degisen[] = 'isci_tipi_id';
    }
    if (!($kolonlar['tc']['nullable'] ?? false)) {
        $pdo->exec('ALTER TABLE `it_isciler` MODIFY COLUMN `tc` VARCHAR(11) NULL DEFAULT NULL');
        $degisen[] = 'tc (NULL)';
    }
    if (!_it_mysql_indeks_var($pdo, 'it_isciler', 'idx_it_isciler_owner_tip')) {
        $pdo->exec('ALTER TABLE `it_isciler` ADD INDEX `idx_it_isciler_owner_tip` (`owner_user_id`, `isci_tipi_id`)');
        $degisen[] = 'idx_it_isciler_owner_tip';
    }

    return $degisen;
}

/**
 * Mevcut it_ucretler tablosunu v664 şemasına idempotent yükseltir.
 *
 * @return list<string> Yapılan değişikliklerin kısa adları
 */
function _it_migrate_it_ucretler(PDO $pdo, bool $sqlite, array $sema): array
{
    $kolonlar = isci_takip_tablo_kolonlar($pdo, 'it_ucretler');
    $degisen = [];

    if ($sqlite) {
        if (!isset($kolonlar['isci_tipi_id'])) {
            $pdo->exec('ALTER TABLE `it_ucretler` ADD COLUMN `isci_tipi_id` INTEGER NULL DEFAULT NULL');
            $degisen[] = 'isci_tipi_id';
        }
        foreach ($sema['it_ucretler']['indeksler'] as $idxSql) {
            $pdo->exec($idxSql);
        }
        return $degisen;
    }

    if (!isset($kolonlar['isci_tipi_id'])) {
        $pdo->exec('ALTER TABLE `it_ucretler` ADD COLUMN `isci_tipi_id` INT NULL DEFAULT NULL');
        $degisen[] = 'isci_tipi_id';
    }
    if (!_it_mysql_indeks_var($pdo, 'it_ucretler', 'idx_it_ucretler_owner_tip_tarih')) {
        $pdo->exec('ALTER TABLE `it_ucretler` ADD INDEX `idx_it_ucretler_owner_tip_tarih` (`owner_user_id`, `isci_tipi_id`, `gecerlilik_tarihi`)');
        $degisen[] = 'idx_it_ucretler_owner_tip_tarih';
    }

    return $degisen;
}

/**
 * İdempotent tablo kurulumu ve v664 yükseltmesi — yalnız migrate.php › İşçi Takip kartından çağrılır.
 *
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function isci_takip_migrate(PDO $pdo): array
{
    $sqlite = db_is_sqlite($pdo);
    $sema = isci_takip_semasi($sqlite);
    $rapor = [];

    foreach (isci_takip_tablolar() as $ad) {
        if (!isci_takip_tablo_var($pdo, $ad)) {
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
            continue;
        }

        try {
            $degisen = match ($ad) {
                'it_isciler'  => _it_migrate_it_isciler($pdo, $sqlite, $sema),
                'it_ucretler' => _it_migrate_it_ucretler($pdo, $sqlite, $sema),
                default       => [],
            };
            if ($degisen !== []) {
                $rapor[] = [
                    'tablo' => $ad,
                    'durum' => 'guncellendi',
                    'mesaj' => 'Tablo güncellendi (' . implode(', ', $degisen) . ').',
                ];
            } else {
                $rapor[] = [
                    'tablo' => $ad,
                    'durum' => 'mevcut',
                    'mesaj' => 'Tablo zaten mevcut.',
                ];
            }
        } catch (Throwable $e) {
            error_log('[isci_takip_migrate] upgrade ' . $ad . ': ' . $e->getMessage());
            $rapor[] = [
                'tablo' => $ad,
                'durum' => 'hata',
                'mesaj' => 'Tablo güncellenemedi (ayrıntı sunucu günlüğünde).',
            ];
        }
    }

    return $rapor;
}
