<?php
// =========================================================
// config/sebo_palet_esleme.php — SEBO palet fişi → Palet Fişleri (loading_records + loading_pallets) EŞLEŞTİRİCİSİ
// (include-only; yalnız fonksiyon bildirir)
//
// Sahip kararları (2026-12-19, yol haritası "Operasyon palet fişi – SEBO eşleme"):
//   - Tek iş tek veri: SEBO ana veritabanı. Çakışmada SEBO geçerli; bizdeki eski değer bağ tablosunda saklanır (onceki_yerel).
//   - Bağ anahtarı SEBO REF (belge no tekrar edebilir). Kapsam: 1 Ekim 2026'dan itibaren (ayar: palet_esleme_baslangic).
//   - SEBO'da iptal (USER_ACT 'İptal', detaylar SEBO'da silinir) → bizde kayıt satırı kalır (ekranda üstü çizili), paletleri kalkar; bağ "iptal".
//   - 'yuklendi' (kilitli) kayda eşleştirici dokunmaz: bağ "hatali" + kilit notu (CLAUDE.md: yalnız records.unlock açar).
//   - SEBO'da silme → bizdeki kayıt çöp kutusuna (sebo_palet_cop) taşınır, 30 gün sonra kendiliğinden silinir.
//   - Karışık palet: SEBO'daki her detay satırı bizde bir loading_pallets satırı; palet kartı yalnız ilk satıra yazılır (fiş tek palet).
//   - Kart eşlemesi eksikse kayıt AÇILMAZ, bağ "eslesmedi" olur ve eksik kartlar yazılır (Tekrar eşle / Toplu eşle).
//
// 3 tablo (YALNIZ migrate.php › "SEBO Palet Eşleme" kartından, açık GO ile kurulur; ALTER ve FK YOK):
//   sebo_palet_bag       — SEBO fişi (sebo_ref, tekil) ↔ bizim loading_records satırı + durum / hata / önceki değerler.
//   sebo_palet_bag_satir — SEBO detay satırı (sebo_detay_ref, tekil) ↔ bizim loading_pallets satırı.
//   sebo_palet_cop       — SEBO'da silinen fişlerin bizdeki son hâli (JSON); 30 gün sonra silinir.
//
// Eşleştirici YALNIZ iki koşulda çalışır: tablolar kurulu VE sebo_gonderim_ayar.palet_esleme_acik = '1'.
// Bu anahtarı temiz geçişten sonra ilk yükleme aracı açar (sahibin açık onayıyla). Kapalıyken köprü aynası eskisi gibi çalışır,
// loading_records / loading_pallets tablolarına HİÇBİR ŞEY yazılmaz.
// SEBO'ya (Firebird) hiçbir şey yazmaz; bu dosya yalnız sitedeki MySQL tablolarını günceller.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_sema.php';
require_once __DIR__ . '/sebo_yukleme_esleme.php';   // Yükleme Planları = SEBO araç yüklemeleri + yüklenen palet fişi kilidi
require_once __DIR__ . '/sebo_palet_yeni.php';         // v706: bizde açılan yeni fiş ↔ SEBO

const SEBO_PE_VARSAYILAN_BASLANGIC = '2026-10-01';
const SEBO_PE_COP_GUN = 30;
const SEBO_PE_TUR_AZAMI = 300;          // Toplu eşle'de bir turda işlenecek en çok fiş
const SEBO_PE_TETIK_AZAMI = 40;         // köprü isteği içindeki tetiklemede en çok fiş (köprü ajanı beklemesin)
const SEBO_PE_TETIK_SN = 4.0;           // köprü isteği içindeki tetiklemede en çok süre (sn); kalanı sonraki tur işler
const SEBO_PE_KILIT = 'sebo_palet_esleme';
const SEBO_PE_ESLESMEDI_TEKRAR_SN = 600; // eşleşmeyen fiş en erken 10 dk sonra kendiliğinden tekrar denenir

/** Bağ durumları → [etiket, renk sınıfı]. Sıra = ekrandaki süzgeç sırası. */
function sebo_pe_durumlar(): array
{
    return [
        'eslesti'      => ['Eşleşti', 'yesil'],
        'eslesmedi'    => ['Eşleşmedi', 'sari'],
        'hatali'       => ['Hatalı', 'kirmizi'],
        'yalniz_bizde' => ['Yalnız bizde', 'mavi'],
        'gonderimde'   => ['Gönderimde', 'mor'],
        'iptal'        => ["SEBO'da iptal", 'gri'],
        'silindi'      => ["SEBO'da silindi", 'gri'],
    ];
}

/** @return array<string,string> */
function sebo_pe_tablolar(): array
{
    return [
        'sebo_palet_bag' => "CREATE TABLE IF NOT EXISTS `sebo_palet_bag` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`            BIGINT         NOT NULL,
  `loading_record_id`   INT            NULL DEFAULT NULL,
  `sebo_belge_no`       BIGINT         NULL DEFAULT NULL,
  `plt_dara`            DECIMAL(14,4)  NULL DEFAULT NULL,
  `yukleme_ref`         BIGINT         NULL DEFAULT NULL,
  `durum`               VARCHAR(20)    NOT NULL DEFAULT 'eslesmedi',
  `hata_alanlari`       TEXT           NULL,
  `hata_mesaji`         VARCHAR(500)   NOT NULL DEFAULT '',
  `onceki_yerel`        MEDIUMTEXT     NULL,
  `kaynak_ozet`         CHAR(40)       NOT NULL DEFAULT '',
  `son_senkron`         DATETIME       NULL DEFAULT NULL,
  `deneme_sayisi`       INT            NOT NULL DEFAULT 0,
  `bekleyen_degisiklik` MEDIUMTEXT     NULL,
  `created_at`          DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          DATETIME       NULL DEFAULT NULL,
  UNIQUE KEY `uq_spb_ref` (`sebo_ref`),
  UNIQUE KEY `uq_spb_kayit` (`loading_record_id`),
  KEY `idx_spb_durum` (`durum`, `son_senkron`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_palet_bag_satir' => "CREATE TABLE IF NOT EXISTS `sebo_palet_bag_satir` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_detay_ref`      BIGINT         NOT NULL,
  `sebo_ref`            BIGINT         NOT NULL,
  `loading_pallet_id`   INT            NOT NULL,
  `amb_dara`            DECIMAL(12,2)  NULL DEFAULT NULL,
  `sira`                INT            NOT NULL DEFAULT 0,
  UNIQUE KEY `uq_spbs_detay` (`sebo_detay_ref`),
  UNIQUE KEY `uq_spbs_palet` (`loading_pallet_id`),
  KEY `idx_spbs_ref` (`sebo_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",

        'sebo_palet_cop' => "CREATE TABLE IF NOT EXISTS `sebo_palet_cop` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `sebo_ref`            BIGINT         NULL DEFAULT NULL,
  `loading_record_id`   INT            NULL DEFAULT NULL,
  `neden`               VARCHAR(20)    NOT NULL DEFAULT 'sebo_silindi',
  `veri`                MEDIUMTEXT     NOT NULL,
  `silinme`             DATETIME       NOT NULL,
  KEY `idx_spc_silinme` (`silinme`),
  KEY `idx_spc_ref` (`sebo_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

function sebo_pe_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        foreach (array_keys(sebo_pe_tablolar()) as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Yalnız migrate.php kartından. Yalnız CREATE TABLE IF NOT EXISTS; mevcut veriye dokunmaz, anahtarları AÇMAZ.
 * TEST KANCASI: $GLOBALS['_sebo_ddl_calistir'] (sebo_kopru_migrate ile aynı).
 * @return list<array{tablo:string,durum:string,mesaj:string}>
 */
function sebo_pe_migrate(PDO $pdo): array
{
    $rapor = [];
    $kanca = $GLOBALS['_sebo_ddl_calistir'] ?? null;
    // sebo_ye_tablolar() ayrı listede: sebo_pe_hazir onu beklemez (yeni tablo kurulmadan eşleştirici kapanmasın).
    foreach (sebo_pe_tablolar() + sebo_ye_tablolar() as $ad => $ddl) {
        $var = false;
        try { $pdo->query("SELECT 1 FROM `$ad` LIMIT 0"); $var = true; } catch (PDOException $e) { $var = false; }
        if ($var) { $rapor[] = ['tablo' => $ad, 'durum' => 'var', 'mesaj' => 'Tablo zaten mevcut.']; continue; }
        try {
            if (is_callable($kanca)) $kanca($pdo, $ad, $ddl); else $pdo->exec($ddl);
            $rapor[] = ['tablo' => $ad, 'durum' => 'olusturuldu', 'mesaj' => 'Tablo oluşturuldu.'];
        } catch (PDOException $e) {
            error_log('[sebo_pe_migrate] ' . $ad . ': ' . $e->getMessage());
            $rapor[] = ['tablo' => $ad, 'durum' => 'hata', 'mesaj' => 'Tablo oluşturulamadı (ayrıntı sunucu günlüğünde).'];
        }
    }
    return $rapor;
}

// ---------------------------------------------------------------------------
// Anahtarlar (sebo_gonderim_ayar; satır yoksa KAPALI)
// ---------------------------------------------------------------------------

function sebo_pe_ayar_oku(PDO $pdo, string $anahtar, string $varsayilan = ''): string
{
    try {
        $st = $pdo->prepare('SELECT deger FROM sebo_gonderim_ayar WHERE anahtar = ?');
        $st->execute([$anahtar]);
        $v = $st->fetchColumn();
        return $v === false ? $varsayilan : (string)$v;
    } catch (PDOException $e) {
        return $varsayilan;
    }
}

function sebo_pe_ayar_yaz(PDO $pdo, string $anahtar, string $deger, int $uid): void
{
    $simdi = date('Y-m-d H:i:s');
    $st = $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = ?, updated_at = ?, updated_by = ? WHERE anahtar = ?');
    $st->execute([$deger, $simdi, $uid ?: null, $anahtar]);
    if ($st->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_gonderim_ayar (anahtar, deger, updated_at, updated_by) VALUES (?, ?, ?, ?)')
            ->execute([$anahtar, $deger, $simdi, $uid ?: null]);
    }
}

/** Eşleştirici açık mı? (tablolar kurulu + palet_esleme_acik = 1). Varsayılan KAPALI. */
function sebo_pe_acik(PDO $pdo): bool
{
    return sebo_pe_hazir($pdo) && sebo_palet_hazir($pdo) && sebo_pe_yerel_kolonlar_var($pdo) && sebo_pe_ayar_oku($pdo, 'palet_esleme_acik') === '1';
}

/** Palet Fişleri kartının kolonları (açıklama, müstahsil, palet/kasa stok kartı) kurulu mu? */
function sebo_pe_yerel_kolonlar_var(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT aciklama1, aciklama2, mustahsil_id, mustahsil_ad, palet_stok_id, kasa_stok_id FROM loading_pallets LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Bizden SEBO'ya düzeltme / silme anahtarı (palet_yazma_acik). Varsayılan KAPALI; kapalıyken SEBO'ya bağlı satırlar salt okunur. */
function sebo_pe_yazma_acik(PDO $pdo): bool
{
    return sebo_pe_hazir($pdo) && sebo_pe_ayar_oku($pdo, 'palet_yazma_acik') === '1';
}

function sebo_pe_baslangic(PDO $pdo): string
{
    $v = sebo_pe_ayar_oku($pdo, 'palet_esleme_baslangic', SEBO_PE_VARSAYILAN_BASLANGIC);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return ($d !== false && $d->format('Y-m-d') === $v) ? $v : SEBO_PE_VARSAYILAN_BASLANGIC;
}

// ---------------------------------------------------------------------------
// Kart çözümü (SEBO REF → bizim kart id + ad)
// ---------------------------------------------------------------------------

/**
 * @param array<string,array<string,true>> $istek tür → [sebo_anahtar => true]
 * @return array<string,array<string,array{id:?int,ad:string,sebo_ad:string}>>
 */
function sebo_pe_kartlar(PDO $pdo, array $istek): array
{
    $adKolon = ['cari_kartlar' => 'unvan', 'stok_kartlar' => 'ad', 'depolar' => 'ad'];
    $o = [];
    foreach ($istek as $tur => $anahtarlar) {
        if (!$anahtarlar) continue;
        $a = array_map('strval', array_keys($anahtarlar));
        $ph = implode(',', array_fill(0, count($a), '?'));
        $st = $pdo->prepare("SELECT k.sebo_anahtar, k.ad AS sebo_ad, e.yerel_tablo, e.yerel_id FROM sebo_kartlar k
            LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar
            WHERE k.tur = ? AND k.sebo_anahtar IN ($ph)");
        $st->execute(array_merge([$tur], $a));
        $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
        // SEBO kartı henüz okunmamış (sebo_kartlar'da yok) ama eşleme var olabilir
        $eksik = array_diff($a, array_map(static fn($r) => (string)$r['sebo_anahtar'], $satirlar));
        if ($eksik) {
            $st2 = $pdo->prepare('SELECT sebo_anahtar, \'\' AS sebo_ad, yerel_tablo, yerel_id FROM sebo_esleme WHERE tur = ? AND sebo_anahtar IN (' . implode(',', array_fill(0, count($eksik), '?')) . ')');
            $st2->execute(array_merge([$tur], array_values($eksik)));
            $satirlar = array_merge($satirlar, $st2->fetchAll(PDO::FETCH_ASSOC));
        }
        $idler = [];
        foreach ($satirlar as $r) if ($r['yerel_id'] !== null && isset($adKolon[(string)$r['yerel_tablo']])) $idler[(string)$r['yerel_tablo']][(int)$r['yerel_id']] = (int)$r['yerel_id'];
        $adlar = [];
        foreach ($idler as $tb => $ids) {
            $kol = $adKolon[$tb];
            $st3 = $pdo->prepare("SELECT id, $kol AS ad FROM $tb WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st3->execute(array_values($ids));
            foreach ($st3->fetchAll(PDO::FETCH_ASSOC) as $x) $adlar[$tb][(int)$x['id']] = (string)$x['ad'];
        }
        foreach ($satirlar as $r) {
            $yid = $r['yerel_id'] === null ? null : (int)$r['yerel_id'];
            $tb = (string)$r['yerel_tablo'];
            $ad = $yid !== null ? ($adlar[$tb][$yid] ?? null) : null;
            $o[$tur][(string)$r['sebo_anahtar']] = ['id' => $ad === null ? null : $yid, 'ad' => (string)$ad, 'sebo_ad' => (string)$r['sebo_ad']];
        }
    }
    return $o;
}

// ---------------------------------------------------------------------------
// Bizdeki kayıt: anlık görüntü, çöpe taşıma
// ---------------------------------------------------------------------------

/** @return array{kayit:?array,paletler:list<array>,malzemeler:list<array>} */
function sebo_pe_yerel_goruntu(PDO $pdo, int $rid): array
{
    $st = $pdo->prepare('SELECT * FROM loading_records WHERE id = ?');
    $st->execute([$rid]);
    $kayit = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st = $pdo->prepare('SELECT * FROM loading_pallets WHERE loading_record_id = ? ORDER BY sira_no, id');
    $st->execute([$rid]);
    $paletler = $st->fetchAll(PDO::FETCH_ASSOC);
    $malz = [];
    if ($paletler) {
        try {
            $ids = array_map(static fn($p) => (int)$p['id'], $paletler);
            $st = $pdo->prepare('SELECT * FROM pallet_materials WHERE loading_pallet_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $malz = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $malz = [];
        }
    }
    return ['kayit' => $kayit, 'paletler' => $paletler, 'malzemeler' => $malz];
}

/**
 * Kayıt 'yuklendi' (kilitli) mi? CLAUDE.md: yalnız records.unlock açar; eşleştirici dokunmaz.
 * İstisna: kilidi SEBO araç yüklemesi koyduysa (sebo_yukleme_kilit) kilitli sayılmaz — SEBO ana veritabanıdır,
 * SEBO'daki değişiklik bizdeki palet fişine yine işlenir.
 */
function sebo_pe_kayit_kilitli(PDO $pdo, int $rid): bool
{
    try {
        $st = $pdo->prepare('SELECT durum FROM loading_records WHERE id = ?');
        $st->execute([$rid]);
        if ((string)$st->fetchColumn() !== 'yuklendi') return false;
        return !sebo_ye_kilit_bizim($pdo, $rid);
    } catch (PDOException $e) {
        return false;
    }
}

/** loading_records satırına başka modül (HKS beyannamesi) bağlı mı? Bağlıysa kayıt satırı silinmez, yalnız paletleri kalkar. */
function sebo_pe_kayit_bagli(PDO $pdo, int $rid): bool
{
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM customs_declarations WHERE loading_record_id = ?');
        $st->execute([$rid]);
        return (int)$st->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Bizdeki fişi kaldırır (paletler + malzemeler + otomatik malzeme hareketleri; $kayitDa ve bağlı değilse kayıt satırı da).
 * Çağıran işlem (transaction) içinde çağırır. @return bool kayıt satırı silindi mi
 */
function sebo_pe_yerel_kaldir(PDO $pdo, int $rid, bool $kayitDa = true): bool
{
    $st = $pdo->prepare('SELECT id FROM loading_pallets WHERE loading_record_id = ?');
    $st->execute([$rid]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try { $pdo->prepare("DELETE FROM pallet_materials WHERE loading_pallet_id IN ($ph)")->execute($ids); } catch (PDOException $e) { /* tablo yoksa */ }
        $pdo->prepare("DELETE FROM sebo_palet_bag_satir WHERE loading_pallet_id IN ($ph)")->execute($ids);
        $pdo->prepare("DELETE FROM loading_pallets WHERE id IN ($ph)")->execute($ids);
    }
    if (!function_exists('yukleme_stok_iptal') && is_file(__DIR__ . '/yukleme_stok_kopru.php')) {
        require_once __DIR__ . '/yukleme_stok_kopru.php';
    }
    if (function_exists('yukleme_stok_iptal')) {
        try { yukleme_stok_iptal($pdo, $rid, null, 'SEBO PALET FİŞİ KALDIRILDI'); } catch (Throwable $e) { /* stok kurulu değilse */ }
    }
    if (!$kayitDa || sebo_pe_kayit_bagli($pdo, $rid)) return false;
    $pdo->prepare('DELETE FROM loading_records WHERE id = ?')->execute([$rid]);
    return true;
}

/** 30 günü dolan çöp kayıtlarını siler. @return int silinen */
function sebo_pe_cop_temizle(PDO $pdo, ?int $simdi = null): int
{
    $sinir = date('Y-m-d H:i:s', ($simdi ?? time()) - SEBO_PE_COP_GUN * 86400);
    $st = $pdo->prepare('DELETE FROM sebo_palet_cop WHERE silinme < ?');
    $st->execute([$sinir]);
    return $st->rowCount();
}

// ---------------------------------------------------------------------------
// Tek çalışma kilidi: köprü tetiklemesi ile Toplu eşle aynı anda çalışırsa aynı fiş iki kez açılabilir.
// MySQL'de GET_LOCK (bağlantıya bağlı, süreç ölünce kendiliğinden düşer); başka sürücüde (test SQLite) kilit gerekmez.
// ---------------------------------------------------------------------------

function sebo_pe_kilit_al(PDO $pdo, int $bekle = 0): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return true;
    $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $st->execute([SEBO_PE_KILIT, max(0, $bekle)]);
    return (int)$st->fetchColumn() === 1;
}

function sebo_pe_kilit_birak(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
    try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([SEBO_PE_KILIT]); } catch (Throwable $e) { /* bağlantı kapanınca düşer */ }
}

// ---------------------------------------------------------------------------
// Eşleştirici
// ---------------------------------------------------------------------------

function sebo_pe_json(mixed $v): string
{
    return (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

/** Bağ satırını yazar (yoksa ekler). */
function sebo_pe_bag_yaz(PDO $pdo, int $ref, array $alan): void
{
    $alan['updated_at'] = date('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT id FROM sebo_palet_bag WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $id = $st->fetchColumn();
    if ($id === false) {
        $k = array_keys($alan);
        $pdo->prepare('INSERT INTO sebo_palet_bag (sebo_ref, ' . implode(', ', $k) . ') VALUES (?, ' . implode(', ', array_fill(0, count($k), '?')) . ')')
            ->execute(array_merge([$ref], array_values($alan)));
        return;
    }
    $set = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($alan)));
    $pdo->prepare("UPDATE sebo_palet_bag SET $set WHERE id = ?")->execute(array_merge(array_values($alan), [(int)$id]));
}

/**
 * Tek SEBO fişini bizdeki Palet Fişleri kaydına işler (SEBO geçerli).
 * $zorla: kaynak özeti değişmemiş olsa da yeniden işler (Tekrar eşle).
 * @return array{durum:string,mesaj:string,loading_record_id:?int}
 */
function sebo_pe_esle_ref(PDO $pdo, int $ref, bool $zorla = false): array
{
    $st = $pdo->prepare('SELECT * FROM sebo_palet_fisleri WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) return ['durum' => 'yok', 'mesaj' => "SEBO aynasında $ref numaralı fiş yok.", 'loading_record_id' => null];
    $st = $pdo->prepare('SELECT * FROM sebo_palet_bag WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $rid = $b !== null && $b['loading_record_id'] !== null ? (int)$b['loading_record_id'] : null;
    if ($b !== null && $b['durum'] === 'gonderimde') {   // bizdeki düzeltme SEBO'ya yazılıyor: sonuç gelince sebo_pdz_birak bırakır
        return ['durum' => 'gonderimde', 'mesaj' => "Bizdeki değişiklik SEBO'ya yazılıyor.", 'loading_record_id' => $rid];
    }
    if ($rid !== null) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM loading_records WHERE id = ?');
        $st->execute([$rid]);
        if ((int)$st->fetchColumn() === 0) $rid = null;   // elle silinmiş: yeniden açılır
    }
    $simdi = date('Y-m-d H:i:s');
    $ozet = (string)$f['ozet_hash'];
    $ortak = ['sebo_belge_no' => $f['belge_no'], 'plt_dara' => $f['plt_dara'], 'yukleme_ref' => $f['yukleme_ref'] ?: null, 'kaynak_ozet' => $ozet, 'son_senkron' => $simdi];

    if ((string)($f['tarih'] ?? '') !== '' && (string)$f['tarih'] < sebo_pe_baslangic($pdo) && $rid === null) {
        // Kayıt açılmamış ve fiş kapsam dışına çıkmış: bağ satırı varsa kalkar ki fiş bekleyenler listesinde sonsuza dek dönmesin.
        if ($b !== null) $pdo->prepare('DELETE FROM sebo_palet_bag WHERE sebo_ref = ? AND loading_record_id IS NULL')->execute([$ref]);
        return ['durum' => 'kapsam_disi', 'mesaj' => 'Fiş tarihi eşleme başlangıcından önce.', 'loading_record_id' => null];
    }

    // --- SEBO'da silindi ya da iptal: bizdeki satırlar kalkar (kayıt kilitli değilse) ---
    if (((int)$f['silindi'] === 1 || (int)$f['iptal'] === 1) && $rid !== null && sebo_pe_kayit_kilitli($pdo, $rid)) {
        sebo_pe_bag_yaz($pdo, $ref, $ortak + ['loading_record_id' => $rid, 'durum' => 'hatali', 'hata_alanlari' => sebo_pe_json(['kilit']),
            'hata_mesaji' => "SEBO'da " . ((int)$f['silindi'] === 1 ? 'silindi' : 'iptal edildi') . ' ama bizdeki kayıt yüklendi durumunda (kilitli); dokunulmadı.']);
        return ['durum' => 'hatali', 'mesaj' => 'Kayıt kilitli; SEBO silmesi/iptali uygulanmadı.', 'loading_record_id' => $rid];
    }
    if ((int)$f['silindi'] === 1 || (int)$f['iptal'] === 1) {
        $silindi = (int)$f['silindi'] === 1;
        $durum = $silindi ? 'silindi' : 'iptal';
        $pdo->beginTransaction();
        try {
            $onceki = null;
            if ($rid !== null) {
                $gor = sebo_pe_yerel_goruntu($pdo, $rid);
                $onceki = sebo_pe_json($gor);
                // v755: paletleri iptalde zaten kalkmışsa iptalden önceki hâl korunur (listede kırmızı İptal satırı ve çöp kutusu onu gösterir).
                if (!$gor['paletler'] && $b !== null && trim((string)($b['onceki_yerel'] ?? '')) !== '') $onceki = (string)$b['onceki_yerel'];
                if ($silindi) {
                    $pdo->prepare('INSERT INTO sebo_palet_cop (sebo_ref, loading_record_id, neden, veri, silinme) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$ref, $rid, 'sebo_silindi', $onceki, $simdi]);
                }
                // İptal (1. adım): kayıt satırı kalır (ekranda üstü çizili), yalnız paletleri kalkar.
                // Silme (2. adım): kayıt çöp kutusuna yazıldı, satır da kalkar (HKS beyannamesi bağlıysa satır korunur).
                $kayitSilindi = sebo_pe_yerel_kaldir($pdo, $rid, $silindi);
                $kalanRid = $kayitSilindi ? null : $rid;
            } else {
                $kalanRid = null;
            }
            sebo_pe_bag_yaz($pdo, $ref, $ortak + ['loading_record_id' => $kalanRid, 'durum' => $durum, 'hata_alanlari' => null,
                'hata_mesaji' => ($silindi && $kalanRid !== null) ? 'Kayda HKS beyannamesi bağlı olduğu için kayıt satırı korundu, paletleri kaldırıldı.' : '']
                + ($onceki !== null ? ['onceki_yerel' => $onceki] : []));
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if ($rid !== null) audit_log_event($silindi ? 'sebo_sil' : 'sebo_iptal', 'palet_fisleri', $rid, null, ['sebo_ref' => $ref, 'belge_no' => $f['belge_no']]);
        return ['durum' => $durum, 'mesaj' => $silindi ? "SEBO'da silindi; bizdeki kayıt çöp kutusuna taşındı." : "SEBO'da iptal edildi; kayıt üstü çizili kalır.", 'loading_record_id' => $kalanRid];
    }

    if (!$zorla && $b !== null && (string)$b['kaynak_ozet'] === $ozet && $b['durum'] === 'eslesti' && $rid !== null) {
        return ['durum' => 'eslesti', 'mesaj' => 'Değişiklik yok.', 'loading_record_id' => $rid];
    }

    $st = $pdo->prepare('SELECT * FROM sebo_palet_detaylari WHERE belge_ref = ? ORDER BY sebo_ref');
    $st->execute([$ref]);
    $detay = $st->fetchAll(PDO::FETCH_ASSOC);
    $kilitli = $rid !== null && sebo_pe_kayit_kilitli($pdo, $rid);
    $hata = static function (string $durum, array $alanlar, string $mesaj) use ($pdo, $ref, $ortak, $b, $rid): array {
        // Bu arada başka bir çalışma bağı yazdıysa onu ezme (kayıt sahipsiz kalıp ikinci kez açılmasın).
        $st = $pdo->prepare('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = ?');
        $st->execute([$ref]);
        $simdiki = $st->fetchColumn();
        if ($simdiki !== false && $simdiki !== null) $rid = (int)$simdiki;
        sebo_pe_bag_yaz($pdo, $ref, $ortak + ['loading_record_id' => $rid, 'durum' => $durum, 'hata_alanlari' => sebo_pe_json($alanlar),
            'hata_mesaji' => mb_substr($mesaj, 0, 500, 'UTF-8'), 'deneme_sayisi' => (int)($b['deneme_sayisi'] ?? 0) + 1]);
        return ['durum' => $durum, 'mesaj' => $mesaj, 'loading_record_id' => $rid];
    };
    if (!$detay) return $hata('hatali', ['detay'], "SEBO fişinde ürün satırı yok.");
    // CLAUDE.md: 'yuklendi' = kilitli, yalnız records.unlock açar. Eşleştirici kilidi açmaz; fiş hatalı işaretlenir, SEBO farkı bekler.
    if ($kilitli) return $hata('hatali', ['kilit'], "Kayıt yüklendi durumunda (kilitli). SEBO'daki değişiklik uygulanmadı; kilit açılınca Tekrar eşle.");

    // --- Kartlar ---
    $istek = ['cari' => [], 'palet' => [], 'sube' => [], 'stok' => [], 'ambalaj' => []];
    $ekle = static function (string $tur, mixed $v) use (&$istek): void { if ($v !== null && $v !== '' && (int)$v !== 0) $istek[$tur][(string)(int)$v] = true; };
    $ekle('cari', $f['cari_ref']); $ekle('palet', $f['palet_ref']); $ekle('sube', $f['sube_ref']);
    foreach ($detay as $d) { $ekle('cari', $d['cari_ref']); $ekle('stok', $d['stok_ref']); $ekle('ambalaj', $d['ambalaj_ref']); }
    $kart = sebo_pe_kartlar($pdo, $istek);
    $etiket = ['cari' => 'Cari', 'palet' => 'Palet', 'sube' => 'Şube', 'stok' => 'Ürün', 'ambalaj' => 'Ambalaj'];
    $eksik = [];
    foreach ($istek as $tur => $anahtarlar) {
        foreach (array_keys($anahtarlar) as $a) {
            $k = $kart[$tur][(string)$a] ?? null;
            if ($k === null || $k['id'] === null) $eksik[] = ['tur' => $tur, 'sebo_ref' => (int)$a, 'ad' => (string)($k['sebo_ad'] ?? ''), 'etiket' => $etiket[$tur]];
        }
    }
    if ((int)($f['cari_ref'] ?? 0) === 0) $eksik[] = ['tur' => 'cari', 'sebo_ref' => 0, 'ad' => '', 'etiket' => 'Müşteri (SEBO fişinde boş)'];
    if ($eksik) {
        $m = 'Eşlenmemiş kart: ' . implode(', ', array_map(static fn($x) => $x['etiket'] . ($x['ad'] !== '' ? ' ' . $x['ad'] : '') . ($x['sebo_ref'] ? ' (SEBO ' . $x['sebo_ref'] . ')' : ''), $eksik));
        return $hata('eslesmedi', $eksik, $m);
    }
    $kid = static fn(string $tur, mixed $v): ?int => ($v === null || (int)$v === 0) ? null : $kart[$tur][(string)(int)$v]['id'];
    $kad = static fn(string $tur, mixed $v): string => ($v === null || (int)$v === 0) ? '' : $kart[$tur][(string)(int)$v]['ad'];

    $firma = mb_substr($kad('cari', $f['cari_ref']), 0, 150, 'UTF-8');
    $urun = mb_substr($kad('stok', $detay[0]['stok_ref']), 0, 150, 'UTF-8');
    $depo = $kad('sube', $f['sube_ref']);
    $tarih = (string)($f['tarih'] ?? '') !== '' ? (string)$f['tarih'] : date('Y-m-d');
    $parti = mb_substr((string)$f['parti_no'], 0, 100, 'UTF-8');
    $ac1 = mb_substr((string)$f['aciklama'], 0, 80, 'UTF-8');
    $ac2 = mb_substr((string)$f['aciklama2'], 0, 80, 'UTF-8');
    $paletId = $kid('palet', $f['palet_ref']);
    $sayi = static fn(mixed $v): float => round((float)($v ?? 0), 3);

    $pdo->beginTransaction();
    try {
        $onceki = $rid !== null ? sebo_pe_yerel_goruntu($pdo, $rid) : null;
        if ($rid === null) {
            $pdo->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', ?, ?, ?, ?)")
                ->execute([$tarih, $firma, $parti, $urun]);
            $rid = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE loading_records SET tarih = ?, firma = ?, parti_no = ?, urun = ? WHERE id = ?')
                ->execute([$tarih, $firma, $parti, $urun, $rid]);
        }
        // Mevcut satır bağları
        $st = $pdo->prepare('SELECT s.sebo_detay_ref, s.loading_pallet_id FROM sebo_palet_bag_satir s JOIN loading_pallets p ON p.id = s.loading_pallet_id WHERE s.sebo_ref = ? AND p.loading_record_id = ?');
        $st->execute([$ref, $rid]);
        $bagli = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $bagli[(int)$x['sebo_detay_ref']] = (int)$x['loading_pallet_id'];
        if (!$bagli && $onceki !== null) $bagli = sebo_py_sahiplen($pdo, $rid, $ref, $detay);   // v706: bizde açılıp SEBO'ya yazılmış fiş
        $kalan = [];
        $upd = $pdo->prepare('UPDATE loading_pallets SET kasa_adeti = ?, brut_kg = ?, dara_kg = ?, net_kg = ?, urun_cinsi = ?, depo = ?, sira_no = ?,
            aciklama1 = ?, aciklama2 = ?, mustahsil_id = ?, mustahsil_ad = ?, palet_stok_id = ?, kasa_stok_id = ? WHERE id = ?');
        $ins = $pdo->prepare("INSERT INTO loading_pallets (loading_record_id, palet_no, kasa_adeti, size, brut_kg, dara_kg, net_kg, urun_cinsi, depo, sira_no, islendi,
            aciklama1, aciklama2, mustahsil_id, mustahsil_ad, palet_stok_id, kasa_stok_id) VALUES (?, '', ?, '', ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)");
        $bagIns = $pdo->prepare('INSERT INTO sebo_palet_bag_satir (sebo_detay_ref, sebo_ref, loading_pallet_id, amb_dara, sira) VALUES (?, ?, ?, ?, ?)');
        $bagUpd = $pdo->prepare('UPDATE sebo_palet_bag_satir SET sebo_ref = ?, amb_dara = ?, sira = ? WHERE sebo_detay_ref = ?');
        foreach ($detay as $i => $d) {
            $dref = (int)$d['sebo_ref'];
            $mid = $kid('cari', $d['cari_ref']);
            $deg = [
                (int)round((float)($d['adet'] ?? 0)), $sayi($d['darali']), $sayi($d['dara']), $sayi($d['safi']),
                mb_substr($kad('stok', $d['stok_ref']), 0, 150, 'UTF-8'), $depo, $i, $ac1, $ac2,
                $mid, $mid !== null ? $kad('cari', $d['cari_ref']) : null,
                $i === 0 ? $paletId : null,   // karışık palette palet kartı yalnız ilk satırda (fiş tek palet)
                $kid('ambalaj', $d['ambalaj_ref']),
            ];
            if (isset($bagli[$dref])) {
                $upd->execute(array_merge($deg, [$bagli[$dref]]));
                $bagUpd->execute([$ref, $d['amb_dara'], $i, $dref]);
                $kalan[$bagli[$dref]] = true;
            } else {
                $ins->execute(array_merge([$rid], $deg));
                $pid = (int)$pdo->lastInsertId();
                $pdo->prepare('DELETE FROM sebo_palet_bag_satir WHERE sebo_detay_ref = ?')->execute([$dref]);   // detay başka fişe taşınmışsa eski bağ kalkar
                $bagIns->execute([$dref, $ref, $pid, $d['amb_dara'], $i]);
                $kalan[$pid] = true;
            }
        }
        // SEBO'da artık olmayan satırlar (ve bu kayıttaki bağsız eski satırlar) kalkar
        $st = $pdo->prepare('SELECT id FROM loading_pallets WHERE loading_record_id = ?');
        $st->execute([$rid]);
        $fazla = array_values(array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), static fn($id) => !isset($kalan[$id])));
        if ($fazla) {
            $ph = implode(',', array_fill(0, count($fazla), '?'));
            try { $pdo->prepare("DELETE FROM pallet_materials WHERE loading_pallet_id IN ($ph)")->execute($fazla); } catch (PDOException $e) { /* tablo yoksa */ }
            $pdo->prepare("DELETE FROM sebo_palet_bag_satir WHERE loading_pallet_id IN ($ph)")->execute($fazla);
            $pdo->prepare("DELETE FROM loading_pallets WHERE id IN ($ph)")->execute($fazla);
        }
        $alan = $ortak + ['loading_record_id' => $rid, 'durum' => 'eslesti', 'hata_alanlari' => null, 'hata_mesaji' => '', 'deneme_sayisi' => 0];
        if ($onceki !== null && $onceki['kayit'] !== null) $alan['onceki_yerel'] = sebo_pe_json($onceki);
        sebo_pe_bag_yaz($pdo, $ref, $alan);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[sebo_pe_esle_ref] ' . $ref . ': ' . $e->getMessage());
        return $hata('hatali', ['yazma'], 'Kayıt yazılamadı: ' . mb_substr($e->getMessage(), 0, 300, 'UTF-8'));
    }
    if (function_exists('sync_malzeme_kullanim')) sync_malzeme_kullanim($rid);
    audit_log_event($onceki === null ? 'sebo_ekle' : 'sebo_guncelle', 'palet_fisleri', $rid, null, ['sebo_ref' => $ref, 'belge_no' => $f['belge_no'], 'satir' => count($detay)]);
    return ['durum' => 'eslesti', 'mesaj' => $onceki === null ? 'Kayıt açıldı.' : 'Kayıt SEBO\'ya göre güncellendi.', 'loading_record_id' => $rid];
}

/**
 * İşlenmeyi bekleyen fişler: bağı olmayan (kapsam içi), kaynak özeti değişen, SEBO'da silinip bizde silinmeyen,
 * ve en az 10 dk önce eşleşemeyen. v759: önce yeni/değişen fişler, sonra tekrar denenecekler (en uzun süredir denenmeyen önce);
 * eskiden küçük ref'li eşleşmeyenler köprü turunun sınırını doldurup yeni fişleri sırada bekletebiliyordu. @return list<int> sebo_ref
 */
function sebo_pe_bekleyenler(PDO $pdo, int $limit = SEBO_PE_TUR_AZAMI, ?int $simdi = null): array
{
    $bas = sebo_pe_baslangic($pdo);
    $tekrar = date('Y-m-d H:i:s', ($simdi ?? time()) - SEBO_PE_ESLESMEDI_TEKRAR_SN);
    $st = $pdo->prepare("SELECT f.sebo_ref FROM sebo_palet_fisleri f
        LEFT JOIN sebo_palet_bag b ON b.sebo_ref = f.sebo_ref
        WHERE (b.id IS NULL AND f.silindi = 0 AND f.tarih >= ?)
           OR (b.id IS NOT NULL AND b.kaynak_ozet <> f.ozet_hash AND b.durum <> 'gonderimde')
           OR (b.id IS NOT NULL AND f.silindi = 1 AND b.durum <> 'silindi')
           OR (b.id IS NOT NULL AND f.silindi = 0 AND b.durum = 'silindi')
           OR (b.id IS NOT NULL AND b.durum = 'eslesmedi' AND (b.son_senkron IS NULL OR b.son_senkron < ?))
        ORDER BY CASE WHEN b.durum = 'eslesmedi' AND b.kaynak_ozet = f.ozet_hash THEN 1 ELSE 0 END,
                 CASE WHEN b.durum = 'eslesmedi' AND b.kaynak_ozet = f.ozet_hash THEN b.son_senkron END, f.sebo_ref
        LIMIT " . max(1, $limit));
    $st->execute([$bas, $tekrar]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Bekleyen fişleri işler. Aynı anda tek çalışma (kilit alınamazsa hiçbir şey yapmaz, kalan=true döner).
 * $sure > 0 ise o kadar saniye dolunca durur (kalan=true).
 * @return array{islenen:int,eslesti:int,eslesmedi:int,hatali:int,iptal:int,silindi:int,diger:int,kalan:bool,kilitli:bool}
 */
function sebo_pe_esle_bekleyen(PDO $pdo, int $limit = SEBO_PE_TUR_AZAMI, float $sure = 0.0): array
{
    return sebo_pe_isle($pdo, sebo_pe_bekleyenler($pdo, $limit + 1), $limit, false, $sure);
}

/**
 * Toplu eşle / tekrar dene: eşleşmeyen ve hatalı TÜM bağları, kaynak özeti değişmemiş ve 10 dk dolmamış olsa da zorla yeniden dener.
 * (Kart eşlemesini yeni düzelten yöneticinin beklemesi gerekmez.)
 * @return list<int> sebo_ref
 */
function sebo_pe_tekrar_denenecekler(PDO $pdo, int $limit = SEBO_PE_TUR_AZAMI, int $sonra = 0): array
{
    $st = $pdo->prepare("SELECT b.sebo_ref FROM sebo_palet_bag b JOIN sebo_palet_fisleri f ON f.sebo_ref = b.sebo_ref
        WHERE b.durum IN ('eslesmedi', 'hatali') AND b.sebo_ref > ? ORDER BY b.sebo_ref LIMIT " . max(1, $limit));
    $st->execute([$sonra]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * v759: Kayıt Görünümü açılınca o araç yüklemesinin bizde kaydı açılmamış palet fişlerini hemen dener (köprünün sırasını beklemez).
 * Yalnız kaydı hiç açılmamış, SEBO'da canlı ve kapsam içi fişler; eşleşmeyen/hatalı olan 10 dk dolmadan ya da fiş değişmeden tekrar denenmez.
 * Mevcut kayda dokunmaz. Hata fırlatmaz. @return bool en az bir fiş eşleşti mi (görünüm verisi yeniden okunmalı)
 */
function sebo_pe_yukleme_esle(PDO $pdo, int $yuklemeRef): bool
{
    try {
        if ($yuklemeRef <= 0 || !sebo_pe_acik($pdo)) return false;
        $st = $pdo->prepare("SELECT DISTINCT f.sebo_ref FROM sebo_yukleme_detaylari d
            JOIN sebo_palet_fisleri f ON f.sebo_ref = d.paletfisi_ref
            LEFT JOIN sebo_palet_bag b ON b.sebo_ref = f.sebo_ref
            WHERE d.belge_ref = ? AND d.paletfisi_ref > 0 AND f.silindi = 0 AND f.iptal = 0 AND f.tarih >= ?
              AND (b.id IS NULL OR (b.loading_record_id IS NULL AND b.durum IN ('eslesmedi', 'hatali')
                   AND (b.kaynak_ozet <> f.ozet_hash OR b.son_senkron IS NULL OR b.son_senkron < ?)))
            ORDER BY f.sebo_ref LIMIT " . SEBO_PE_TETIK_AZAMI);
        $st->execute([$yuklemeRef, sebo_pe_baslangic($pdo), date('Y-m-d H:i:s', time() - SEBO_PE_ESLESMEDI_TEKRAR_SN)]);
        $refler = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        return $refler && sebo_pe_isle($pdo, $refler, SEBO_PE_TETIK_AZAMI, false, SEBO_PE_TETIK_SN)['eslesti'] > 0;
    } catch (Throwable $e) {
        error_log('[sebo_pe_yukleme_esle] ' . $e->getMessage());
        return false;
    }
}

/** @param list<int> $refler @return array{islenen:int,eslesti:int,eslesmedi:int,hatali:int,iptal:int,silindi:int,diger:int,kalan:bool,kilitli:bool,son_ref:int} */
function sebo_pe_isle(PDO $pdo, array $refler, int $limit, bool $zorla, float $sure = 0.0): array
{
    $say = ['islenen' => 0, 'eslesti' => 0, 'eslesmedi' => 0, 'hatali' => 0, 'iptal' => 0, 'silindi' => 0, 'diger' => 0, 'kalan' => false, 'kilitli' => false, 'son_ref' => 0];
    if (count($refler) > $limit) { $say['kalan'] = true; $refler = array_slice($refler, 0, $limit); }
    if (!$refler) return $say;
    if (!sebo_pe_kilit_al($pdo)) { $say['kalan'] = true; $say['kilitli'] = true; return $say; }
    $bas = microtime(true);
    try {
        foreach ($refler as $i => $ref) {
            if ($sure > 0 && $i > 0 && microtime(true) - $bas >= $sure) { $say['kalan'] = true; break; }
            try {
                $r = sebo_pe_esle_ref($pdo, $ref, $zorla);
            } catch (Throwable $e) {
                error_log('[sebo_pe_isle] ' . $ref . ': ' . $e->getMessage());
                $r = ['durum' => 'hatali'];
            }
            $say['islenen']++;
            $say['son_ref'] = $ref;
            $k = in_array($r['durum'], ['eslesti', 'eslesmedi', 'hatali', 'iptal', 'silindi'], true) ? $r['durum'] : 'diger';
            $say[$k]++;
        }
    } finally {
        sebo_pe_kilit_birak($pdo);
    }
    // Yeni eşleşen (ya da iptal/silinen) palet fişi bir araç yüklemesindeyse kilit eşitlensin — köprü, elle ve toplu
    // eşlemenin hepsi buradan geçer. Kendi hatasını yutar; kapalıysa hiçbir şey yapmaz.
    if ($say['eslesti'] + $say['iptal'] + $say['silindi'] > 0) sebo_ye_tetik($pdo);
    return $say;
}

/**
 * Köprü aynası her güncellendiğinde çağrılır (sebo_palet_core). Eşleştirici kapalıysa HİÇBİR ŞEY yapmaz.
 * Hiçbir koşulda hata fırlatmaz: ayna yazımı eşleştiriciye bağlı değildir.
 */
function sebo_pe_tetik(PDO $pdo): ?array
{
    try {
        if (!sebo_pe_acik($pdo)) return null;
        $r = sebo_pe_esle_bekleyen($pdo, SEBO_PE_TETIK_AZAMI, SEBO_PE_TETIK_SN);   // köprü isteği kısa kalsın; kalanı sonraki tur
        if (mt_rand(1, 50) === 1) sebo_pe_cop_temizle($pdo);
        return $r;
    } catch (Throwable $e) {
        error_log('[sebo_pe_tetik] ' . $e->getMessage());
        return null;
    }
}

/**
 * Eşleşmeyen fişlerin eksik kartları (hata_alanlari JSON'undan) — Palet geçişi › Eşleşmeyen fişler. Yalnız okur.
 * Kartlar, beklettikleri fiş sayısına göre sıralanır; her kartta SEBO adı/kodu, şimdi eşli mi ve ad benzerliği önerisi bulunur.
 * SEBO fişinde müşteri boşsa (cari_ref 0) kart eşlemesiyle çözülmez: ayrı sayılır.
 * @return array{fis_say:int,bos_musteri:int,fisler:list<array<string,mixed>>,kartlar:list<array<string,mixed>>}
 */
function sebo_pe_eslesmeyenler(PDO $pdo, int $fisSinir = 300): array
{
    $st = $pdo->query("SELECT b.sebo_ref, b.hata_alanlari, b.hata_mesaji, f.belge_no, f.tarih, f.parti_no
        FROM sebo_palet_bag b LEFT JOIN sebo_palet_fisleri f ON f.sebo_ref = b.sebo_ref
        WHERE b.durum = 'eslesmedi' ORDER BY f.tarih DESC, b.sebo_ref DESC");
    $o = ['fis_say' => 0, 'bos_musteri' => 0, 'fisler' => [], 'kartlar' => []];
    $kart = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $o['fis_say']++;
        $alan = json_decode((string)($r['hata_alanlari'] ?? ''), true);
        $eksik = [];
        $bos = false;
        foreach (is_array($alan) ? $alan : [] as $x) {
            if (!is_array($x) || !isset($x['tur'])) continue;
            $tur = (string)$x['tur'];
            $ref = (int)($x['sebo_ref'] ?? 0);
            if ($ref === 0) {   // eşleştirici 0 ref'i yalnız boş müşteri için yazar; başka türde gelirse ayrı eksik alan
                if ($tur === 'cari') $bos = true;
                $eksik[] = (string)($x['etiket'] ?? $tur);
                continue;
            }
            $k = $tur . '|' . $ref;
            $kart[$k] ??= ['tur' => $tur, 'sebo_ref' => $ref, 'etiket' => (string)($x['etiket'] ?? $tur), 'ad' => (string)($x['ad'] ?? ''), 'kod' => '',
                'fis_say' => 0, 'esli' => false, 'oneri' => null, 'partiler' => []];
            $kart[$k]['fis_say']++;
            $pNo = trim((string)($r['parti_no'] ?? ''));
            if ($pNo !== '' && count($kart[$k]['partiler']) < 2 && !in_array($pNo, $kart[$k]['partiler'], true)) {
                $kart[$k]['partiler'][] = $pNo;
            }
            $eksik[] = (string)($x['etiket'] ?? $tur) . ' ' . ((string)($x['ad'] ?? '') !== '' ? (string)$x['ad'] : 'SEBO ' . $ref);
        }
        if ($bos) $o['bos_musteri']++;
        if (count($o['fisler']) < $fisSinir) {
            $o['fisler'][] = ['sebo_ref' => (int)$r['sebo_ref'], 'belge_no' => $r['belge_no'] === null ? null : (int)$r['belge_no'], 'tarih' => $r['tarih'],
                'parti_no' => (string)($r['parti_no'] ?? ''), 'eksik' => $eksik ? implode(', ', $eksik) : (string)$r['hata_mesaji']];
        }
    }
    // SEBO kart adı / kodu, şimdiki eşleme ve öneri (sebo_esleme_liste: türdeki kartları tek seferde okur)
    if ($kart && function_exists('sebo_esleme_liste')) {
        $turler = array_unique(array_map(static fn(array $k): string => $k['tur'], $kart));
        foreach ($turler as $tur) {
            if (!sebo_kart_tur_gecerli($tur)) continue;
            $dizin = [];
            foreach (sebo_esleme_liste($pdo, $tur) as $r) $dizin[(string)$r['sebo_anahtar']] = $r;
            foreach ($kart as &$k) {
                if ($k['tur'] !== $tur || !isset($dizin[(string)$k['sebo_ref']])) continue;
                $d = $dizin[(string)$k['sebo_ref']];
                if ((string)$d['ad'] !== '') $k['ad'] = (string)$d['ad'];
                $k['kod'] = (string)$d['kod'];
                $k['esli'] = $d['yerel_id'] !== null;
                $k['oneri'] = $d['oneri'] !== null ? (int)$d['oneri'] : null;
            }
            unset($k);
        }
    }
    $o['kartlar'] = array_values($kart);
    usort($o['kartlar'], static fn(array $a, array $b): int => [$b['fis_say'], $a['tur'], $a['ad']] <=> [$a['fis_say'], $b['tur'], $b['ad']]);
    return $o;
}

/**
 * Eşleşmeyen fişleri zorla yeniden dener. $kartlar verilirse yalnız o kartları (tür + SEBO ref) bekleyen fişler.
 * Eşleme kapalıysa hiçbir şey yapmaz. Süre bütçesiyle; kalan olursa 'kalan' true (Toplu eşle ya da köprünün sonraki turu).
 * @param list<array{0:string,1:int|string}>|null $kartlar
 * @return array{islenen:int,eslesti:int,eslesmedi:int,hatali:int,iptal:int,silindi:int,diger:int,kalan:bool,kilitli:bool,son_ref:int,aday:int}
 */
function sebo_pe_eslesmeyen_tekrar(PDO $pdo, ?array $kartlar, float $sure = 8.0): array
{
    $bos = ['islenen' => 0, 'eslesti' => 0, 'eslesmedi' => 0, 'hatali' => 0, 'iptal' => 0, 'silindi' => 0, 'diger' => 0, 'kalan' => false, 'kilitli' => false, 'son_ref' => 0, 'aday' => 0];
    try {
        if (!sebo_pe_hazir($pdo) || !sebo_pe_acik($pdo)) return $bos;
        $ara = null;
        if ($kartlar !== null) {
            $ara = [];
            foreach ($kartlar as [$tur, $ref]) $ara[(string)$tur . '|' . (int)$ref] = true;
            if (!$ara) return $bos;
        }
        $refler = [];
        foreach ($pdo->query("SELECT sebo_ref, hata_alanlari FROM sebo_palet_bag WHERE durum = 'eslesmedi' ORDER BY sebo_ref")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($ara !== null) {
                $alan = json_decode((string)($r['hata_alanlari'] ?? ''), true);
                $uyar = false;
                foreach (is_array($alan) ? $alan : [] as $x) {
                    if (is_array($x) && isset($ara[(string)($x['tur'] ?? '') . '|' . (int)($x['sebo_ref'] ?? 0)])) { $uyar = true; break; }
                }
                if (!$uyar) continue;
            }
            $refler[] = (int)$r['sebo_ref'];
        }
        if (!$refler) return $bos;
        return ['aday' => count($refler)] + sebo_pe_isle($pdo, $refler, count($refler), true, $sure);
    } catch (Throwable $e) {   // kart eşlemesi kaydedilmiş olur; deneme hatası onu geri almaz, Toplu eşle kalır
        error_log('[sebo_pe_eslesmeyen_tekrar] ' . $e->getMessage());
        return $bos;
    }
}

/** Kart eşlemesinden sonraki yeniden denemenin bildirim cümlesi (aday yoksa boş). @param array<string,mixed> $t */
function sebo_pe_tekrar_metni(array $t): string
{
    $aday = (int)($t['aday'] ?? 0);
    if ($aday === 0) return '';
    if (!empty($t['kilitli'])) return ' Bekleyen ' . $aday . ' palet fişi şu an denenemedi (eşleme çalışıyor); Toplu eşle ile tekrar deneyin.';
    return ' Bekleyen ' . $aday . ' palet fişi yeniden denendi: ' . (int)$t['eslesti'] . ' eşleşti'
        . ((int)$t['eslesmedi'] > 0 ? ', ' . (int)$t['eslesmedi'] . ' hâlâ başka kart bekliyor' : '')
        . ((int)$t['hatali'] > 0 ? ', ' . (int)$t['hatali'] . ' hatalı' : '')
        . (!empty($t['kalan']) ? '; kalanlar için Toplu eşle' : '') . '.';
}
