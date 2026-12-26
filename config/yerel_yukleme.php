<?php
// =========================================================
// config/yerel_yukleme.php — v693: bizde açılan ARAÇ YÜKLEME FİŞİ (SEBO "Palet Fişinden Yükle" mantığı)
//
// Sahip isteği (2026-12-21): Yükleme Planı'na palet fişi olmadan ürün eklenemesin. Paletler yalnız "Palet Fişinden Yükle"
// penceresinde seçilen palet fişlerinden gelir; yüklemeye alınan palet fişi Palet Fişleri'nde gri/pasif olur ve
// yalnız "Yüklenen Paletleri Göster" ile görünür. Yüklemeden çıkarılan fiş eski hâline döner.
//   · Başlık = bir loading_records satırı (type='yukleme', kendi paleti yok) + yerel_yukleme_kayit satırı.
//   · Bağ = yerel_yukleme_palet (yükleme kaydı ↔ palet fişi kaydı). Paletler kopyalanmaz; fişin kendi paletleri okunur
//     (SEBO araç yüklemesi başlığıyla aynı yol: syk_palet_kayitlari / syk_kayit_paletleri).
//   · Kilit: fiş durum='yuklendi', locked_at=şimdi, locked_by=NULL (bizim kilidimiz; kullanıcı kilidi locked_by doludur).
//     SEBO eşleyicisi bu kilidi geçer (sebo_ye_kilit_bizim), SEBO'daki değişiklik fişe yine akar.
//   · SEBO'ya yazma kapalıyken de açılır; SEBO'ya gönderim ayrı modüldür ve kendi anahtarına bağlıdır (sonra eşitlenir).
// Hiçbir veri silinmez (yalnız bağ satırı kalkar); SEBO tablolarına dokunulmaz.
// Tablolar yalnız migrate.php › "SEBO Palet Eşleme Tablolarını Oluştur" kartıyla kurulur (sebo_ye_tablolar()).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const YY_KAYIT = 'yerel_yukleme_kayit';
const YY_PALET = 'yerel_yukleme_palet';
const YY_SECIM_AZAMI = 300;   // bir kayıtta en çok seçilebilecek palet fişi
/** v748: yükleme ne palet fişi ne palet fişsiz palet taşıyorsa (record_create / record_edit). */
const YY_PALETSIZ_HATA = 'Yüklemede en az bir palet olmalıdır: Palet Fişinden Yükle ile palet fişi seçin ya da + Yeni Palet Ekle ile palet fişsiz palet ekleyin.';
/** v742: SEBO araç yükleme fişinde olmayan, bizim formdan kaldırılan alanlar. Kayıttaki değerleri korunur (beyan, yazdırma, raporlar okur). */
const YY_FORMDA_OLMAYAN_ALANLAR = ['bolge', 'alici', 'urun', 'urun_cesidi', 'urun_sahibi_id', 'brand', 'gumruk', 'casus_no', 'ulasim', 'gidecek_ulke'];

/** @return array<string,string> */
function yy_tablolar(): array
{
    return [
        YY_KAYIT => "CREATE TABLE IF NOT EXISTS `yerel_yukleme_kayit` (
  `loading_record_id`   INT            NOT NULL PRIMARY KEY,
  `olusturma`           DATETIME       NOT NULL,
  `olusturan`           INT            NULL DEFAULT NULL,
  `sebo_ref`            BIGINT         NULL DEFAULT NULL,
  KEY `idx_yyk_sebo` (`sebo_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
        YY_PALET => "CREATE TABLE IF NOT EXISTS `yerel_yukleme_palet` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `yukleme_record_id`   INT            NOT NULL,
  `palet_record_id`     INT            NOT NULL,
  `sira`                INT            NOT NULL DEFAULT 0,
  `onceki_durum`        VARCHAR(20)    NOT NULL DEFAULT '',
  `onceki_locked_at`    DATETIME       NULL DEFAULT NULL,
  `eklendi`             DATETIME       NOT NULL,
  `ekleyen`             INT            NULL DEFAULT NULL,
  UNIQUE KEY `uq_yyp_palet` (`palet_record_id`),
  KEY `idx_yyp_yukleme` (`yukleme_record_id`, `sira`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
    ];
}

/** Tablolar kurulu mu? (yalnız "var" sonucu önbelleklenir) */
function yy_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT 1 FROM `' . YY_KAYIT . '` LIMIT 0');
        $pdo->query('SELECT 1 FROM `' . YY_PALET . '` LIMIT 0');
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Bu kayıt bizde açılmış bir araç yükleme fişi (başlık) mı? */
function yy_baslik_mi(PDO $pdo, int $rid): bool
{
    if ($rid <= 0 || !yy_hazir($pdo)) return false;
    try {
        $st = $pdo->prepare('SELECT 1 FROM `' . YY_KAYIT . '` WHERE loading_record_id = ?');
        $st->execute([$rid]);
        return $st->fetchColumn() !== false;
    } catch (PDOException $e) {
        return false;
    }
}

/** Yüklemeye bağlı palet fişi kayıtları (ekleniş sırasıyla). @return list<int> */
function yy_palet_kayitlari(PDO $pdo, int $rid): array
{
    if ($rid <= 0 || !yy_hazir($pdo)) return [];
    try {
        // SEBO'da silinip bizde de kaldırılan fişin artık bağı sayılmaz (kayıt yoksa listeye girmez).
        $st = $pdo->prepare('SELECT b.palet_record_id FROM `' . YY_PALET . '` b JOIN loading_records r ON r.id = b.palet_record_id
            WHERE b.yukleme_record_id = ? ORDER BY b.sira, b.id');
        $st->execute([$rid]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return [];
    }
}

/** Palet fişinin bağlı olduğu bizdeki yükleme kaydı; yoksa null. */
function yy_fis_yuklemesi(PDO $pdo, int $paletRid): ?int
{
    if ($paletRid <= 0 || !yy_hazir($pdo)) return null;
    try {
        $st = $pdo->prepare('SELECT yukleme_record_id FROM `' . YY_PALET . '` WHERE palet_record_id = ?');
        $st->execute([$paletRid]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int)$v;
    } catch (PDOException $e) {
        return null;
    }
}

/** Başlık kayıtlarını (bizdeki araç yükleme fişleri) dışarıda bırakan SQL parçası. */
function yy_haric_sql(PDO $pdo, string $alias): string
{
    return yy_hazir($pdo) ? " AND NOT EXISTS (SELECT 1 FROM `" . YY_KAYIT . "` _yyk WHERE _yyk.loading_record_id = $alias.id)" : '';
}

/**
 * Bu kilit bizim araç yüklemesi kilidimiz mi? (fiş bir yerel yüklemede, kilidi biz koyduk, kullanıcı ayrıca kilitlemedi.)
 * SEBO eşleyicisi bu kilidi geçer; kullanıcı kilidi (locked_by dolu) geçilmez.
 */
function yy_kilit_bizim(PDO $pdo, int $rid): bool
{
    if ($rid <= 0 || !yy_hazir($pdo)) return false;
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM `" . YY_PALET . "` b JOIN loading_records r ON r.id = b.palet_record_id
            WHERE b.palet_record_id = ? AND r.durum = 'yuklendi' AND r.locked_by IS NULL");
        $st->execute([$rid]);
        return (int)$st->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Seçilebilir palet fişi koşulu (r = loading_records). Yüklenmemiş, kilitsiz, başlık olmayan, başka yüklemede olmayan,
 * SEBO'da bir araç yüklemesine alınmamış, SEBO'da silinmemiş / iptal edilmemiş ve en az bir paleti olan kayıt.
 * $haricYukleme: bu yükleme kaydının kendi fişleri de seçilebilir sayılır (düzenlemede yeniden doğrulama için).
 * @return array{0:string,1:list<mixed>}
 */
function yy_uygun_kosul(PDO $pdo, int $haricYukleme = 0): array
{
    $w = "r.type = 'yukleme' AND EXISTS (SELECT 1 FROM loading_pallets _p WHERE _p.loading_record_id = r.id)";
    $par = [];
    $kendi = $haricYukleme > 0 ? " AND _yb.yukleme_record_id <> ?" : '';
    // Kendi fişleri (düzenlemede) zaten 'yuklendi' + bizim kilidimizde: onlar için durum/kilit şartı aranmaz.
    $kendiFis = $haricYukleme > 0 ? "EXISTS (SELECT 1 FROM `" . YY_PALET . "` _yk WHERE _yk.palet_record_id = r.id AND _yk.yukleme_record_id = ?)" : '0';
    $w .= " AND ($kendiFis OR (COALESCE(r.durum, '') <> 'yuklendi' AND r.locked_at IS NULL))";
    if ($haricYukleme > 0) $par[] = $haricYukleme;
    $w .= " AND NOT EXISTS (SELECT 1 FROM `" . YY_PALET . "` _yb WHERE _yb.palet_record_id = r.id$kendi)";
    if ($haricYukleme > 0) $par[] = $haricYukleme;
    $w .= yy_haric_sql($pdo, 'r');
    if (function_exists('syk_haric_sql')) $w .= syk_haric_sql($pdo, 'r');
    try {
        $pdo->query('SELECT 1 FROM sebo_yukleme_kilit LIMIT 0');
        $w .= ' AND NOT EXISTS (SELECT 1 FROM sebo_yukleme_kilit _sk WHERE _sk.loading_record_id = r.id)';
    } catch (PDOException $e) { /* eşleme tabloları yok */ }
    try {
        $pdo->query('SELECT 1 FROM sebo_palet_bag LIMIT 0');
        $w .= " AND NOT EXISTS (SELECT 1 FROM sebo_palet_bag _sb WHERE _sb.loading_record_id = r.id
            AND (_sb.durum IN ('silindi', 'iptal') OR COALESCE(_sb.yukleme_ref, 0) > 0))";
        require_once __DIR__ . '/sebo_kopru_core.php';
        $gizli = [...sebo_pdz_gizli_kayitlar($pdo), ...sebo_py_bekleyen_kayitlar($pdo)];   // v705: silinmiş, iptali beklenen · v706: SEBO'ya henüz yazılmamış yeni fişler
        if ($gizli) $w .= ' AND r.id NOT IN (' . implode(',', $gizli) . ')';
    } catch (PDOException $e) { /* eşleme tabloları yok */ }
    return [$w, $par];
}

/**
 * "Palet Fişinden Yükle" penceresinin listesi: seçilebilir palet fişleri (fiş başına tek satır, Palet Fişleri sütunları).
 * @return list<array<string,mixed>>
 */
function yy_adaylar(PDO $pdo, string $baslangic, string $ara = '', int $haricYukleme = 0, int $limit = 500): array
{
    if (!yy_hazir($pdo)) return [];
    [$w, $par] = yy_uygun_kosul($pdo, 0);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $baslangic)) { $w .= ' AND r.tarih >= ?'; $par[] = $baslangic; }
    // Düzenlenen yüklemenin kendi fişleri pencerede çıkmaz (zaten kartlarda).
    if ($haricYukleme > 0) { $w .= " AND NOT EXISTS (SELECT 1 FROM `" . YY_PALET . "` _yh WHERE _yh.palet_record_id = r.id AND _yh.yukleme_record_id = ?)"; $par[] = $haricYukleme; }
    $ara = trim($ara);
    $bag = false;
    try { $pdo->query('SELECT 1 FROM sebo_palet_bag LIMIT 0'); $bag = true; } catch (PDOException $e) { /* yok */ }
    if ($ara !== '') {
        $l = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($ara, 'UTF-8')) . '%';
        $w .= ' AND (LOWER(r.parti_no) LIKE ? OR LOWER(r.firma) LIKE ? OR LOWER(r.urun) LIKE ?'
            . ($bag ? ' OR EXISTS (SELECT 1 FROM sebo_palet_bag _ba WHERE _ba.loading_record_id = r.id AND CAST(_ba.sebo_belge_no AS CHAR) LIKE ?)' : '') . ')';
        array_push($par, $l, $l, $l);
        if ($bag) $par[] = $l;
    }
    [$depoSql, $depoPar] = function_exists('depo_sql_in') ? depo_sql_in('p.depo') : ['', []];
    if ($depoSql !== '') { $w .= " AND $depoSql"; $par = array_merge($par, $depoPar); }
    // Bağ sütunları alt sorguyla (ONLY_FULL_GROUP_BY uyumlu; birden çok bağ satırı palet toplamlarını katlamaz).
    $bagSel = $bag ? '(SELECT MAX(b.sebo_belge_no) FROM sebo_palet_bag b WHERE b.loading_record_id = r.id) AS sebo_belge_no,
            (SELECT MAX(b.sebo_ref) FROM sebo_palet_bag b WHERE b.loading_record_id = r.id) AS sebo_ref' : 'NULL AS sebo_belge_no, NULL AS sebo_ref';
    $st = $pdo->prepare("SELECT r.id, r.tarih, r.parti_no, r.firma, r.urun, $bagSel,
            COUNT(p.id) AS palet, COALESCE(SUM(p.kasa_adeti), 0) AS kasa, COALESCE(SUM(p.brut_kg), 0) AS brut,
            COALESCE(SUM(p.dara_kg), 0) AS dara, COALESCE(SUM(p.net_kg), 0) AS net, MIN(p.depo) AS depo,
            MIN(p.kasa_stok_id) AS kasa_stok_id, MIN(p.palet_stok_id) AS palet_stok_id
        FROM loading_records r
        JOIN loading_pallets p ON p.loading_record_id = r.id
        WHERE $w
        GROUP BY r.id, r.tarih, r.parti_no, r.firma, r.urun
        ORDER BY r.tarih DESC, r.id DESC
        LIMIT " . max(1, min(2000, $limit)));
    $st->execute($par);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    // Kasa / palet adları stok kartından
    $kart = [];
    $ids = [];
    foreach ($rows as $r) foreach (['kasa_stok_id', 'palet_stok_id'] as $k) if ((int)$r[$k] > 0) $ids[(int)$r[$k]] = true;
    if ($ids) {
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sk = $pdo->prepare("SELECT id, ad FROM stok_kartlar WHERE id IN ($ph)");
            $sk->execute(array_keys($ids));
            foreach ($sk->fetchAll(PDO::FETCH_ASSOC) as $k) $kart[(int)$k['id']] = (string)$k['ad'];
        } catch (PDOException $e) { /* stok kartları yok */ }
    }
    $o = [];
    foreach ($rows as $r) {
        $bn = $r['sebo_belge_no'];
        $o[] = [
            'id' => (int)$r['id'],
            'belge_no' => ($bn !== null && (int)$bn > 0) ? (string)(int)$bn : '',
            'sebo_ref' => ($r['sebo_ref'] !== null && (int)$r['sebo_ref'] > 0) ? (string)(int)$r['sebo_ref'] : '',
            'tarih' => (string)($r['tarih'] ?? ''),
            'parti_no' => (string)$r['parti_no'], 'firma' => (string)$r['firma'], 'urun' => (string)$r['urun'],
            'kasa_adi' => $kart[(int)$r['kasa_stok_id']] ?? '', 'palet_adi' => $kart[(int)$r['palet_stok_id']] ?? '',
            'palet' => (int)$r['palet'], 'kasa' => (int)$r['kasa'],
            'brut' => round((float)$r['brut'], 3), 'dara' => round((float)$r['dara'], 3), 'net' => round((float)$r['net'], 3),
            'depo' => (string)($r['depo'] ?? ''),
        ];
    }
    return $o;
}

/**
 * Seçilen fişlerin hangileri bu yüklemeye alınamaz? (sunucu yeniden doğrulaması; pencere listesine güvenilmez)
 * @param list<int> $ids
 * @return list<int> uygun olmayanlar
 */
function yy_uygun_olmayanlar(PDO $pdo, array $ids, int $yukleme = 0): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $x): bool => $x > 0)));
    if (!$ids) return [];
    [$w, $par] = yy_uygun_kosul($pdo, $yukleme);
    $uygun = [];
    foreach (array_chunk($ids, 500) as $parca) {
        $ph = implode(',', array_fill(0, count($parca), '?'));
        $st = $pdo->prepare("SELECT r.id FROM loading_records r WHERE r.id IN ($ph) AND $w");
        $st->execute(array_merge($parca, $par));
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $uygun[(int)$x] = true;
    }
    return array_values(array_filter($ids, static fn(int $x): bool => !isset($uygun[$x])));
}

/** Yeni başlığı işaretler (çağıranın transaction'ı içinde). */
function yy_baslik_ac(PDO $pdo, int $rid, ?int $kullanici): void
{
    $pdo->prepare('INSERT INTO `' . YY_KAYIT . '` (loading_record_id, olusturma, olusturan) VALUES (?, ?, ?)')
        ->execute([$rid, date('Y-m-d H:i:s'), $kullanici]);
}

/**
 * Palet fişlerini yüklemeye bağlar ve kilitler (çağıranın transaction'ı içinde; önce yy_uygun_olmayanlar() bakılmalı).
 * @param list<int> $ids
 */
function yy_bagla(PDO $pdo, int $rid, array $ids, ?int $kullanici): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $x): bool => $x > 0 && $x !== $rid)));
    if (!$ids) return 0;
    $st = $pdo->prepare('SELECT COALESCE(MAX(sira), 0) FROM `' . YY_PALET . '` WHERE yukleme_record_id = ?');
    $st->execute([$rid]);
    $sira = (int)$st->fetchColumn();
    $simdi = date('Y-m-d H:i:s');
    // Aynı fişin iki yüklemeye girmesini UNIQUE(palet_record_id) engeller (eşzamanlı kayıtta ikinci INSERT düşer, işlem geri alınır).
    $oku = $pdo->prepare('SELECT durum, locked_at FROM loading_records WHERE id = ?');
    $ins = $pdo->prepare('INSERT INTO `' . YY_PALET . '` (yukleme_record_id, palet_record_id, sira, onceki_durum, onceki_locked_at, eklendi, ekleyen) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $kilit = $pdo->prepare("UPDATE loading_records SET durum = 'yuklendi', locked_at = ?, locked_by = NULL WHERE id = ?");
    $n = 0;
    foreach ($ids as $pid) {
        $oku->execute([$pid]);
        $r = $oku->fetch(PDO::FETCH_ASSOC);
        if (!$r) continue;
        $ins->execute([$rid, $pid, ++$sira, (string)($r['durum'] ?? ''), $r['locked_at'] ?: null, $simdi, $kullanici]);
        $kilit->execute([$simdi, $pid]);
        $n++;
    }
    return $n;
}

/**
 * Palet fişlerini yüklemeden çıkarır (çağıranın transaction'ı içinde). Kilit hâlâ bizimse fiş eski hâline döner;
 * kullanıcı arada kendisi kilitlediyse (locked_by dolu) ya da fiş SEBO'da bir araç yüklemesine girdiyse kayda dokunulmaz.
 * @param list<int> $ids
 */
function yy_cikar(PDO $pdo, int $rid, array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $x): bool => $x > 0)));
    if (!$ids) return 0;
    $sebo = false;
    try { $pdo->query('SELECT 1 FROM sebo_yukleme_kilit LIMIT 0'); $sebo = true; } catch (PDOException $e) { /* yok */ }
    $oku = $pdo->prepare('SELECT onceki_durum, onceki_locked_at FROM `' . YY_PALET . '` WHERE yukleme_record_id = ? AND palet_record_id = ?');
    $geri = $pdo->prepare("UPDATE loading_records SET durum = ?, locked_at = ? WHERE id = ? AND durum = 'yuklendi' AND locked_by IS NULL"
        . ($sebo ? ' AND NOT EXISTS (SELECT 1 FROM sebo_yukleme_kilit k WHERE k.loading_record_id = loading_records.id)' : ''));
    $sil = $pdo->prepare('DELETE FROM `' . YY_PALET . '` WHERE yukleme_record_id = ? AND palet_record_id = ?');
    $n = 0;
    foreach ($ids as $pid) {
        $oku->execute([$rid, $pid]);
        $b = $oku->fetch(PDO::FETCH_ASSOC);
        if (!$b) continue;
        if ((string)$b['onceki_durum'] !== 'yuklendi') $geri->execute([(string)$b['onceki_durum'], $b['onceki_locked_at'] ?: null, $pid]);
        $sil->execute([$rid, $pid]);
        $n++;
    }
    return $n;
}

/**
 * Formdan gelen fiş listesine göre bağları eşitler: eklenen fişleri doğrular + bağlar, düşenleri çıkarır.
 * Çağıranın transaction'ı içinde çalışır; uygun olmayan fiş varsa hiçbir şey yapmadan hata listesi döner.
 * @param array<mixed> $gelen  $_POST['palet_fisleri']
 * @return array{eklenen:list<int>,cikan:list<int>,hata:list<string>}
 */
function yy_esitle(PDO $pdo, int $rid, array $gelen, ?int $kullanici): array
{
    $yeni = [];
    foreach ($gelen as $x) { if (!is_scalar($x)) continue; $v = (int)$x; if ($v > 0 && $v !== $rid) $yeni[$v] = true; }
    $mevcut = array_flip(yy_palet_kayitlari($pdo, $rid));
    $eklenen = array_keys(array_diff_key($yeni, $mevcut));
    $cikan = array_keys(array_diff_key($mevcut, $yeni));
    $o = ['eklenen' => $eklenen, 'cikan' => $cikan, 'hata' => []];
    if (count($yeni) > YY_SECIM_AZAMI) { $o['hata'][] = 'Bir araç yüklemesine en çok ' . YY_SECIM_AZAMI . ' palet fişi alınabilir.'; return $o; }
    $olmayan = yy_uygun_olmayanlar($pdo, $eklenen, $rid);
    if ($olmayan) {
        $o['hata'][] = count($olmayan) . ' palet fişi bu arada başka bir yüklemeye alınmış, kilitlenmiş ya da silinmiş; yüklemeye eklenmedi. Listeyi yenileyip yeniden seçin.';
        return $o;
    }
    yy_cikar($pdo, $rid, $cikan);
    yy_bagla($pdo, $rid, $eklenen, $kullanici);
    return $o;
}
