<?php
// =========================================================
// config/logo_aktarim_sema.php — Logo Go Wings aktarımı: şema + hafif okuyucular (include-only; yalnız fonksiyon bildirir)
//
// 4 tablo (YALNIZ migrate.php › "Logo Aktarım" kartından kurulur; ALTER ve FK YOK, GO kuralı):
//   logo_partiler  — her yüklenen dosya bir parti (aktarım günlüğü): firma/dönem, tür, sha256, sayılar, özet.
//   logo_ham       — hazırlık alanı: Logo kaydı olduğu gibi (JSON). Anahtar (firma, dönem, tür, Logo iç referansı) TEKİL
//                    → aynı dosya iki kez yüklense de kayıt iki kez oluşmaz.
//   logo_eslesme   — eşleme defteri: Logo kaydı → bizim tablo/kimlik (aktarildi | baglandi | birlesti | atlandi | hata),
//                    temizlik notları (kontrol). Birden çok Logo kodu tek cariye bağlanabilir (aynı kimlik = tek cari kart).
//   cari_edonusum  — carinin e-Dönüşüm bilgileri (e-fatura mükellefi, senaryo, etiketler, e-irsaliye, e-arşiv gönderim).
// Bu dosya cari_core tarafından da yüklenir (Logo kodunun cari kodunun yanında gösterimi) — yan etkisizdir.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const LOGO_FIRMA_VARSAYILAN = 3;
const LOGO_DONEM_VARSAYILAN = 2026;

/** @return array<string,string> tablo → CREATE TABLE IF NOT EXISTS (SQLite çeviricisiyle uyumlu yazım) */
function logo_aktarim_tablolar(): array
{
    return [
        'logo_partiler' => "CREATE TABLE IF NOT EXISTS `logo_partiler` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `firma_no`    INT           NOT NULL,
  `donem_no`    INT           NOT NULL,
  `tur`         VARCHAR(30)   NOT NULL,
  `dosya_adi`   VARCHAR(200)  NOT NULL DEFAULT '',
  `sha256`      CHAR(64)      NOT NULL,
  `boyut`       BIGINT        NOT NULL DEFAULT 0,
  `kodlama`     VARCHAR(20)   NOT NULL DEFAULT '',
  `kayit_say`   INT           NOT NULL DEFAULT 0,
  `yeni_say`    INT           NOT NULL DEFAULT 0,
  `degisen_say` INT           NOT NULL DEFAULT 0,
  `ayni_say`    INT           NOT NULL DEFAULT 0,
  `durum`       VARCHAR(20)   NOT NULL DEFAULT 'tamam',
  `ozet`        TEXT          NULL,
  `created_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by`  INT           NULL DEFAULT NULL,
  KEY `idx_logop_sha` (`sha256`),
  KEY `idx_logop_tur` (`firma_no`, `donem_no`, `tur`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'logo_ham' => "CREATE TABLE IF NOT EXISTS `logo_ham` (
  `id`           INT AUTO_INCREMENT PRIMARY KEY,
  `firma_no`     INT           NOT NULL,
  `donem_no`     INT           NOT NULL,
  `tur`          VARCHAR(30)   NOT NULL,
  `logo_ref`     BIGINT        NOT NULL,
  `guid`         VARCHAR(64)   NULL DEFAULT NULL,
  `kod`          VARCHAR(80)   NULL DEFAULT NULL,
  `alt_tur`      VARCHAR(20)   NULL DEFAULT NULL,
  `tarih`        DATE          NULL DEFAULT NULL,
  `veri`         LONGTEXT      NOT NULL,
  `ozet_hash`    CHAR(40)      NOT NULL,
  `parti_id`     INT           NOT NULL,
  `ilk_parti_id` INT           NOT NULL,
  `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME      NULL DEFAULT NULL,
  UNIQUE KEY `uq_logoh` (`firma_no`, `donem_no`, `tur`, `logo_ref`),
  KEY `idx_logoh_kod` (`firma_no`, `tur`, `kod`),
  KEY `idx_logoh_alt` (`firma_no`, `donem_no`, `tur`, `alt_tur`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'logo_eslesme' => "CREATE TABLE IF NOT EXISTS `logo_eslesme` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `firma_no`    INT           NOT NULL,
  `tur`         VARCHAR(30)   NOT NULL,
  `logo_ref`    BIGINT        NOT NULL,
  `logo_kod`    VARCHAR(80)   NOT NULL DEFAULT '',
  `logo_guid`   VARCHAR(64)   NULL DEFAULT NULL,
  `hedef_tablo` VARCHAR(40)   NOT NULL DEFAULT '',
  `hedef_id`    INT           NULL DEFAULT NULL,
  `durum`       VARCHAR(20)   NOT NULL,
  `birincil`    TINYINT(1)    NOT NULL DEFAULT 0,
  `neden`       VARCHAR(255)  NULL DEFAULT NULL,
  `kontrol`     TEXT          NULL,
  `kontrol_say` INT           NOT NULL DEFAULT 0,
  `parti_id`    INT           NULL DEFAULT NULL,
  `created_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by`  INT           NULL DEFAULT NULL,
  `updated_at`  DATETIME      NULL DEFAULT NULL,
  UNIQUE KEY `uq_logoe` (`firma_no`, `tur`, `logo_ref`),
  KEY `idx_logoe_hedef` (`hedef_tablo`, `hedef_id`),
  KEY `idx_logoe_kod` (`firma_no`, `tur`, `logo_kod`),
  KEY `idx_logoe_kontrol` (`firma_no`, `tur`, `kontrol_say`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'cari_edonusum' => "CREATE TABLE IF NOT EXISTS `cari_edonusum` (
  `cari_id`         INT           NOT NULL PRIMARY KEY,
  `efatura`         TINYINT(1)    NOT NULL DEFAULT 0,
  `efatura_senaryo` VARCHAR(30)   NULL DEFAULT NULL,
  `efatura_pk`      VARCHAR(160)  NULL DEFAULT NULL,
  `efatura_gb`      VARCHAR(160)  NULL DEFAULT NULL,
  `eirsaliye`       TINYINT(1)    NOT NULL DEFAULT 0,
  `eirsaliye_pk`    VARCHAR(160)  NULL DEFAULT NULL,
  `eirsaliye_gb`    VARCHAR(160)  NULL DEFAULT NULL,
  `earsiv_gonderim` VARCHAR(20)   NULL DEFAULT NULL,
  `kaynak`          VARCHAR(20)   NOT NULL DEFAULT 'logo',
  `son_sorgu`       DATETIME      NULL DEFAULT NULL,
  `updated_at`      DATETIME      NULL DEFAULT NULL,
  `updated_by`      INT           NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Dört tablo da var mı? İstek içi önbellek (yalnız olumlu sonuç; PDO başına). */
function logo_aktarim_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(logo_aktarim_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Yalnız CREATE TABLE IF NOT EXISTS (ALTER yok). Yalnız migrate.php kartından çağrılır.
 * TEST KANCASI: $GLOBALS['_logo_ddl_calistir'] = fn(PDO,string $ad,string $ddl): void.
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function logo_aktarim_migrate(PDO $pdo): array
{
    $rapor = [];
    $kanca = $GLOBALS['_logo_ddl_calistir'] ?? null;   // YALNIZ TEST KANCASI
    foreach (logo_aktarim_tablolar() as $ad => $ddl) {
        $var = false;
        try { $pdo->query("SELECT 1 FROM `$ad` LIMIT 0"); $var = true; } catch (PDOException $e) { $var = false; }
        if ($var) { $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.']; continue; }
        try {
            if (is_callable($kanca)) $kanca($pdo, $ad, $ddl); else $pdo->exec($ddl);
            $rapor[] = ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (PDOException $e) {
            error_log('[logo_aktarim_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }
    return $rapor;
}

// ── Cari ekranları için hafif okuyucular (yalnız SELECT) ───────────────────────

/**
 * Cari kart → bağlı Logo kodları (birincil önce). Tablo yoksa []. Firma süzgeci yok: bugün tek firma (firma seçimi ileride).
 * @param list<int>|null $cariIds null = hepsi
 * @return array<int,list<string>>
 */
function cari_logo_kodlari(PDO $pdo, ?array $cariIds = null): array
{
    if (!logo_aktarim_hazir($pdo)) return [];
    $w = "hedef_tablo = 'cari_kartlar' AND hedef_id IS NOT NULL AND durum IN ('aktarildi','baglandi','birlesti')";
    $p = [];
    if ($cariIds !== null) {
        $cariIds = array_values(array_unique(array_filter(array_map('intval', $cariIds), static fn(int $x): bool => $x > 0)));
        if (!$cariIds) return [];
        $w .= ' AND hedef_id IN (' . implode(',', array_fill(0, count($cariIds), '?')) . ')';
        $p = $cariIds;
    }
    try {
        $st = $pdo->prepare("SELECT hedef_id, logo_kod FROM logo_eslesme WHERE $w ORDER BY hedef_id, birincil DESC, logo_kod");
        $st->execute($p);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = trim((string)$r['logo_kod']);
            if ($k !== '' && !in_array($k, $out[(int)$r['hedef_id']] ?? [], true)) $out[(int)$r['hedef_id']][] = $k;
        }
        return $out;
    } catch (PDOException $e) {
        return [];
    }
}

/** Gösterim: "C00001 - 320.KONK.00049" (Logo kodu bizim kod alanına YAZILMAZ; yalnız yan yana basılır). */
function cari_logo_kod_metni(string $kod, array $logoKodlari): string
{
    $ilk = trim((string)($logoKodlari[0] ?? ''));
    return $ilk === '' ? $kod : $kod . ' - ' . $ilk;
}

/** Logo koduyla aramada eşleşen cari kimlikleri (cari_kart_listesi sunucu araması). Tablo yoksa []. @return list<int> */
function cari_logo_kod_ara(PDO $pdo, string $q): array
{
    $q = trim($q);
    if ($q === '' || !logo_aktarim_hazir($pdo)) return [];
    try {
        $st = $pdo->prepare("SELECT DISTINCT hedef_id FROM logo_eslesme WHERE hedef_tablo = 'cari_kartlar' AND hedef_id IS NOT NULL AND logo_kod LIKE ?");
        $st->execute(['%' . $q . '%']);   // MySQL utf8mb4_unicode_ci: harf duyarsız
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return [];
    }
}

/** Carinin e-Dönüşüm satırı (yoksa null). */
function cari_edonusum_oku(PDO $pdo, int $cariId): ?array
{
    if (!logo_aktarim_hazir($pdo)) return null;
    $st = $pdo->prepare('SELECT * FROM cari_edonusum WHERE cari_id = ?');
    $st->execute([$cariId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

/** v626: e-Dönüşüm satırının düz metni (cari detayı "e-Dönüşüm" bilgisi). Satır yoksa ''. Değer kişisel veri değildir. */
function cari_edonusum_metni(?array $e): string
{
    if ($e === null) return '';
    $p = [];
    if ((int)($e['efatura'] ?? 0) === 1) {
        $p[] = 'E-fatura mükellefi' . (!empty($e['efatura_senaryo']) ? ' · ' . $e['efatura_senaryo'] : ' · senaryo seçilmeli');
        if (!empty($e['efatura_pk'])) $p[] = 'PK: ' . $e['efatura_pk'];
    } else {
        $p[] = 'E-arşiv' . (!empty($e['earsiv_gonderim']) ? ' (' . ($e['earsiv_gonderim'] === 'kagit' ? 'kağıt' : 'elektronik') . ')' : '');
    }
    if ((int)($e['eirsaliye'] ?? 0) === 1) $p[] = 'E-irsaliye mükellefi';
    return implode(' · ', $p);
}
