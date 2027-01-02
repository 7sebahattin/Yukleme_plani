<?php
// =========================================================
// config/kasa_fis_sema.php — v783: kasa fişinin SEBO'daki ek alanları (include-only)
//
// Yan tablo kasa_hareket_ek (anahtar hareket_id; virmanda KAYNAK satır). Defter tablosu kasa_hareketler'e dokunulmaz.
//   hareket_tipi_ref  SEBO hareket tipi (GENEL, ŞAHIS …)      ozel_kodu  10 karakter
//   aciklama2         Açıklama-2 (NULL = bilinmiyor → eski kaydın evrak_no'su gösterilir ve SEBO'ya o gider)
//   silindi_at / by   ikinci Sil: listeden kalkar, kayıt veritabanında DURUR
// Tablo YALNIZ migrate.php "Kasa Fişi Ek Alanları" kartından kurulur; kurulmadan sayfa çalışır, bu alanlar kapalı görünür.
// Ek alanlar sebo_kf_icerik özetine GİRMEZ: girerse eski fişlerin özeti değişir, eşitleme hepsini iptal edip yeniden açardı.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const KF_EK_OZEL_KODU_AZAMI = 10;
const KF_EK_ACIKLAMA_AZAMI = 100;

/** @return array<string,string> tablo → MySQL DDL */
function kf_ek_tablolar(): array
{
    return ['kasa_hareket_ek' => "CREATE TABLE IF NOT EXISTS `kasa_hareket_ek` (
  `hareket_id`       INT          NOT NULL PRIMARY KEY,
  `hareket_tipi_ref` INT          NULL DEFAULT NULL,
  `ozel_kodu`        VARCHAR(10)  NULL DEFAULT NULL,
  `aciklama2`        VARCHAR(100) NULL DEFAULT NULL,
  `silindi_at`       DATETIME     NULL DEFAULT NULL,
  `silindi_by`       INT          NULL DEFAULT NULL,
  `updated_at`       DATETIME     NULL DEFAULT NULL,
  `updated_by`       INT          NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
}

/** Ek tablo kurulu mu? (yalnız olumlu sonuç önbelleğe alınır) */
function kf_ek_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT hareket_id, silindi_at FROM kasa_hareket_ek LIMIT 0');
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Yalnız CREATE TABLE IF NOT EXISTS + SEBO'ya bağlı eski fişlerin boş ek satırlarının aynadan doldurulması (fiş iptal edilmez, yeni sürüm açılmaz).
 * Yalnız migrate.php kartından çağrılır; tekrar çalıştırılabilir.
 * @return list<array{adim:string,durum:string,mesaj:string}>
 */
function kf_ek_migrate(PDO $pdo): array
{
    if (!kasa_hazir($pdo)) return [['adim' => 'kasa tabloları', 'durum' => 'hata', 'mesaj' => 'Önce "Kasa" kartından temel tabloları oluşturun.']];
    $rapor = [];
    $vardi = kf_ek_hazir($pdo);
    try {
        foreach (kf_ek_tablolar() as $ddl) {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $ddl = preg_replace('/\)\s*ENGINE=.*$/s', ')', $ddl) ?? $ddl;
            $pdo->exec($ddl);
        }
        $rapor[] = ['adim' => 'kasa_hareket_ek', 'durum' => $vardi ? 'var' : 'olusturuldu', 'mesaj' => $vardi ? 'Tablo zaten mevcut.' : 'Tablo oluşturuldu.'];
        $n = kf_ek_eskileri_doldur($pdo);
        $rapor[] = ['adim' => 'eski fişler', 'durum' => $n > 0 ? 'olusturuldu' : 'var', 'mesaj' => $n > 0 ? "$n fişin Hareket Tipi, Özel Kodu ve Açıklama-2 alanı SEBO'dan dolduruldu." : 'Doldurulacak fiş yok.'];
    } catch (PDOException $e) {
        error_log('[kf_ek_migrate] ' . $e->getMessage());
        $rapor[] = ['adim' => 'kasa_hareket_ek', 'durum' => 'hata', 'mesaj' => 'Kurulamadı: ' . $e->getMessage()];
    }
    return $rapor;
}

/** SEBO'ya bağlı, ek satırı olmayan fişler ayna satırından yerinde doldurulur. @return int doldurulan fiş */
function kf_ek_eskileri_doldur(PDO $pdo): int
{
    try { $pdo->query('SELECT b.fis_id, h.aciklama2 FROM sebo_kasa_bag b JOIN sebo_kasa_hareketleri h ON h.sebo_ref = b.sebo_ref LIMIT 0'); }
    catch (PDOException $e) { return 0; }   // SEBO Köprüsü kurulu değil
    $st = $pdo->prepare("INSERT INTO kasa_hareket_ek (hareket_id, hareket_tipi_ref, ozel_kodu, aciklama2, updated_at)
        SELECT b.fis_id, MAX(h.hareket_tipi_ref), MAX(h.ozel_kodu), MAX(h.aciklama2), ? FROM sebo_kasa_bag b JOIN sebo_kasa_hareketleri h ON h.sebo_ref = b.sebo_ref
        WHERE b.fis_id IS NOT NULL AND b.durum = 'esit' AND h.silindi = 0 AND NOT EXISTS (SELECT 1 FROM kasa_hareket_ek e WHERE e.hareket_id = b.fis_id) GROUP BY b.fis_id");
    $st->execute([date('Y-m-d H:i:s')]);
    return $st->rowCount();
}

/** @param list<int> $ids @return array<int,array<string,mixed>> hareket_id → satır */
function kf_ek_toplu(PDO $pdo, array $ids): array
{
    $o = [];
    if (!$ids || !kf_ek_hazir($pdo)) return $o;
    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $p) {
        $st = $pdo->prepare('SELECT * FROM kasa_hareket_ek WHERE hareket_id IN (' . implode(',', array_fill(0, count($p), '?')) . ')');
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['hareket_id']] = $r;
    }
    return $o;
}

/** @return array<string,mixed>|null */
function kf_ek_oku(PDO $pdo, int $id): ?array { return kf_ek_toplu($pdo, [$id])[$id] ?? null; }

/** Formdan gelen ek alanlar (gönderilmeyen alan dönmez). @return array<string,mixed> */
function kf_ek_formdan(array $g): array
{
    $o = [];
    if ((int)($g['sebo_tip'] ?? 0) > 0) $o['hareket_tipi_ref'] = (int)$g['sebo_tip'];
    if (is_string($g['ozel_kodu'] ?? null)) $o['ozel_kodu'] = mb_substr(tr_buyuk(trim($g['ozel_kodu'])), 0, KF_EK_OZEL_KODU_AZAMI);
    if (is_string($g['aciklama2'] ?? null)) $o['aciklama2'] = mb_substr(trim($g['aciklama2']), 0, KF_EK_ACIKLAMA_AZAMI);
    return $o;
}

/** Verilen alanları yazar; satır yoksa açar. Tablo kurulu değilse hiçbir şey yapmaz. @param array<string,mixed> $alan */
function kf_ek_yaz(PDO $pdo, int $id, array $alan, int $uid): void
{
    $alan = array_intersect_key($alan, array_flip(['hareket_tipi_ref', 'ozel_kodu', 'aciklama2', 'silindi_at', 'silindi_by']));
    if ($id <= 0 || !$alan || !kf_ek_hazir($pdo)) return;
    $alan += ['updated_at' => date('Y-m-d H:i:s'), 'updated_by' => $uid > 0 ? $uid : null];
    if (kf_ek_oku($pdo, $id) === null) {
        $pdo->prepare('INSERT INTO kasa_hareket_ek (hareket_id, ' . implode(', ', array_keys($alan)) . ') VALUES (?' . str_repeat(', ?', count($alan)) . ')')->execute(array_merge([$id], array_values($alan)));
        return;
    }
    $pdo->prepare('UPDATE kasa_hareket_ek SET ' . implode(' = ?, ', array_keys($alan)) . ' = ? WHERE hareket_id = ?')->execute(array_merge(array_values($alan), [$id]));
}

/** Virmanda ek alanlar kaynak (çıkan) satırda durur. */
function kf_ek_sahibi(array $h): int
{
    return $h['tur'] === 'virman' && $h['yon'] === 'G' && !empty($h['bagli_id']) ? (int)$h['bagli_id'] : (int)$h['id'];
}

/** Düzeltmede eski sürümün ek alanlarını yeni sürüme taşır, formdan gelenleri üstüne yazar. */
function kf_ek_tasi(PDO $pdo, int $eski, int $yeni, array $g, int $uid): void
{
    $e = kf_ek_oku($pdo, $eski) ?? [];
    kf_ek_yaz($pdo, $yeni, kf_ek_formdan($g) + array_filter(array_intersect_key($e, array_flip(['hareket_tipi_ref', 'ozel_kodu', 'aciklama2'])), static fn($v): bool => $v !== null), $uid);
}

/**
 * Eşitlenen SEBO satırının ek alanlarını bizdeki fişe yerinde yazar. Özel Kodu'nu köprü henüz SEBO'ya yazmıyor:
 * SEBO'da boşsa bizde girilmiş olan silinmez. Fiş yeni sürümle açıldıysa eski alanlar önce kf_ek_tasi ile taşınmıştır.
 */
function kf_ek_aynadan(PDO $pdo, int $fisId, array $b): void
{
    if ($fisId <= 0 || !kf_ek_hazir($pdo)) return;
    $alan = ['aciklama2' => mb_substr(trim((string)($b['aciklama2'] ?? '')), 0, KF_EK_ACIKLAMA_AZAMI)];
    if ((int)($b['hareket_tipi_ref'] ?? 0) > 0) $alan['hareket_tipi_ref'] = (int)$b['hareket_tipi_ref'];
    if (trim((string)($b['ozel_kodu'] ?? '')) !== '') $alan['ozel_kodu'] = mb_substr(trim((string)$b['ozel_kodu']), 0, KF_EK_OZEL_KODU_AZAMI);
    kf_ek_yaz($pdo, $fisId, $alan, 0);
}
