<?php
// =========================================================
// config/stok_giris_sebo_sema.php — Stok giriş fişi: indirim oranı + SEBO bağı şeması (v712; include-only; yalnız fonksiyon bildirir)
//
//   stok_fis_satirlar.indirim_orani DECIMAL(5,2) NULL   (satır indirimi %; `tutar` indirimden SONRAKİ KDV hariç tutardır)
//   sebo_transfer_bag                                    (v714: SEBO transfer fişi ↔ bizdeki transfer fişi; aynı kolonlar)
//   sebo_kasa_bag · kasa_tanimlar.cari_id                (SEBO kasa fişi ↔ bizdeki kasa hareketi; gelir / gider kaleminin carisi; mantık config/sebo_kasa_fis.php)
//   sebo_dovizli_bag · sebo_dekont_bag                   (v720: SEBO dövizli cari fişi / cari dekontu ↔ bizdeki cari hareketi; mantık config/sebo_cari_fis.php)
//   sebo_alis_fatura_bag · sebo_satis_fatura_bag         (SEBO alış / satış faturası ↔ bizdeki fatura; mantık config/sebo_fatura_belge.php)
//   sebo_stok_giris_bag                                  (SEBO stok giriş fişi ↔ bizdeki stok fişi; mantık config/sebo_stok_giris.php)
// Şema YALNIZ migrate.php › "Stok Giriş, Transfer ve Kasa Fişleri — SEBO eşitleme · indirim" kartından kurulur (stok_giris_sebo_migrate; açık GO ile).
// Kolon / tablo yokken indirim alanı ve SEBO eşitleme gizlidir; stok fişleri eskisi gibi çalışır (fail-soft).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** @return array<string,string> tablo → CREATE */
function stok_giris_sebo_tablolar(): array
{
    $ddl = static fn(string $ad, string $on): string => "CREATE TABLE IF NOT EXISTS `$ad` (
  `id`           INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`     BIGINT        NULL DEFAULT NULL,
  `fis_id`       INT           NULL DEFAULT NULL,
  `durum`        VARCHAR(12)   NOT NULL DEFAULT 'bekliyor',
  `surum`        INT           NOT NULL DEFAULT 0,
  `icerik`       CHAR(40)      NOT NULL DEFAULT '',
  `ayna_hash`    CHAR(40)      NOT NULL DEFAULT '',
  `ayna_silindi` TINYINT(1)    NOT NULL DEFAULT 0,
  `belge_no`     BIGINT        NULL DEFAULT NULL,
  `neden`        VARCHAR(300)  NOT NULL DEFAULT '',
  `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME      NULL DEFAULT NULL,
  UNIQUE KEY `uq_{$on}_ref` (`sebo_ref`),
  KEY `idx_{$on}_fis` (`fis_id`),
  KEY `idx_{$on}_durum` (`durum`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC";
    $sgk = "CREATE TABLE IF NOT EXISTS `stok_giris_kayitlari` (
  `id`         INT AUTO_INCREMENT PRIMARY KEY,
  `fis_id`     INT          NULL DEFAULT NULL,
  `sebo_ref`   BIGINT       NULL DEFAULT NULL,
  `onceki_id`  INT          NULL DEFAULT NULL,
  `durum`      VARCHAR(16)  NOT NULL DEFAULT 'aktif',
  `icerik`     MEDIUMTEXT   NOT NULL,
  `created_by` INT          NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL,
  `updated_by` INT          NOT NULL DEFAULT 0,
  `updated_at` DATETIME     NOT NULL,
  UNIQUE KEY `uq_sgk_fis` (`fis_id`),
  UNIQUE KEY `uq_sgk_ref` (`sebo_ref`),
  KEY `idx_sgk_durum` (`durum`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC";
    return ['sebo_stok_giris_bag' => $ddl('sebo_stok_giris_bag', 'sebosgb'), 'sebo_transfer_bag' => $ddl('sebo_transfer_bag', 'sebotrb'),
        'sebo_kasa_bag' => $ddl('sebo_kasa_bag', 'sebokab'),
        'sebo_dovizli_bag' => $ddl('sebo_dovizli_bag', 'sebodcb'), 'sebo_dekont_bag' => $ddl('sebo_dekont_bag', 'sebocdb'),
        'sebo_cek_bag' => $ddl('sebo_cek_bag', 'sebockb'),
        'sebo_alis_fatura_bag' => $ddl('sebo_alis_fatura_bag', 'sebofab'), 'sebo_satis_fatura_bag' => $ddl('sebo_satis_fatura_bag', 'sebofsb'),
        'stok_giris_kayitlari' => $sgk];
}

/** Sorgu çalışıyor mu? (olumlu sonuç PDO başına önbellekte → migrasyondan sonra sayfa hemen görür) */
function stok_giris_sebo_var(PDO $pdo, string $sorgu, bool $onbellek = true): bool
{
    static $var = [];
    $k = spl_object_id($pdo) . $sorgu;
    if ($onbellek && isset($var[$k])) return true;
    try { $pdo->query($sorgu); return $var[$k] = true; } catch (PDOException $e) { return false; }
}

/** stok_fis_satirlar.indirim_orani kolonu kurulu mu? */
function stok_indirim_hazir(PDO $pdo, bool $onbellek = true): bool
{
    return stok_giris_sebo_var($pdo, 'SELECT indirim_orani FROM stok_fis_satirlar LIMIT 0', $onbellek);
}

/** SEBO bağ tablosu kurulu mu? */
function stok_giris_sebo_bag_hazir(PDO $pdo, bool $onbellek = true, string $tablo = 'sebo_stok_giris_bag'): bool
{
    return stok_giris_sebo_var($pdo, "SELECT 1 FROM $tablo LIMIT 0", $onbellek);
}

/** Stok Giriş Fişleri ek bilgi / ikinci silme tablosu (stok_giris_kayitlari) kurulu mu? */
function stok_giris_kayit_hazir(PDO $pdo, bool $onbellek = true): bool
{
    return stok_giris_sebo_var($pdo, 'SELECT id, fis_id, sebo_ref, durum, icerik FROM stok_giris_kayitlari LIMIT 0', $onbellek);
}

/** Gelir / gider kalemine cari bağlanabiliyor mu? (kasa_tanimlar.cari_id) */
function stok_giris_sebo_kalem_hazir(PDO $pdo, bool $onbellek = true): bool
{
    return stok_giris_sebo_var($pdo, 'SELECT cari_id FROM kasa_tanimlar LIMIT 0', $onbellek);
}

/**
 * İdempotent kurulum (yalnız migrate.php kartı). Stok tabloları yoksa tek "hata" satırı.
 * @return list<array{adim:string,durum:string,mesaj:string}>
 */
function stok_giris_sebo_migrate(PDO $pdo): array
{
    if (!stok_hazir($pdo)) return [['adim' => 'stok_fis_satirlar', 'durum' => 'hata', 'mesaj' => 'Önce Stok (muhasebe) tablolarını oluşturun.']];
    $rapor = [];
    $adim = static function (string $ad, bool $var, callable $kur) use (&$rapor): void {
        if ($var) { $rapor[] = ['adim' => $ad, 'durum' => 'var', 'mesaj' => 'Zaten mevcut.']; return; }
        try {
            $kur();
            $rapor[] = ['adim' => $ad, 'durum' => 'eklendi', 'mesaj' => 'Eklendi.'];
        } catch (PDOException $e) {
            error_log('[stok_giris_sebo_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['adim' => $ad, 'durum' => 'hata', 'mesaj' => 'Eklenemedi (ayrıntı sunucu günlüğünde).'];
        }
    };
    $adim('stok_fis_satirlar.indirim_orani', stok_indirim_hazir($pdo, false), static fn() => $pdo->exec('ALTER TABLE `stok_fis_satirlar` ADD COLUMN `indirim_orani` DECIMAL(5,2) NULL DEFAULT NULL'));
    if (stok_giris_sebo_var($pdo, 'SELECT 1 FROM kasa_tanimlar LIMIT 0', false)) {   // Kasa kurulu değilse atlanır; kurulunca kart yeniden "eksik" görünür
        $adim('kasa_tanimlar.cari_id', stok_giris_sebo_kalem_hazir($pdo, false), static fn() => $pdo->exec('ALTER TABLE `kasa_tanimlar` ADD COLUMN `cari_id` INT NULL DEFAULT NULL'));
    }
    $kanca = $GLOBALS['_sebo_ddl_calistir'] ?? null;   // test: SQLite çevirisi
    foreach (stok_giris_sebo_tablolar() as $ad => $ddl) {
        $adim($ad, stok_giris_sebo_bag_hazir($pdo, false, $ad), static fn() => is_callable($kanca) ? $kanca($pdo, $ad, $ddl) : $pdo->exec($ddl));
    }
    return $rapor;
}
