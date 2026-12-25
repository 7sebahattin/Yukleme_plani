<?php
// =========================================================
// config/sebo_yukleme_esleme.php — SEBO araç yüklemeleri ↔ Yükleme Planları + yüklenen palet fişi kilidi
// (include-only; yalnız fonksiyon bildirir)
//
// Sahip kararı (2026-12-19, "Yükleme Planları SEBO araç yüklemelerine bağlansın" — 5 adımlı plan, "Evet, başla"):
//   1. Yükleme Planları = SEBO araç yüklemeleri (IHRACATYUKLEME + DETAY aynası), başlık + palet satırları. Anahtar SEBO REF,
//      kapsam palet eşlemesiyle aynı başlangıç (1 Ekim), çakışmada SEBO geçerli. Yalnız SEBO'dan okunur.
//   2. Her yükleme satırı (PALETFISI_REF) bizdeki palet fişine sebo_palet_bag üzerinden bağlanır.
//   3. Canlı (silinmemiş, iptal olmamış) bir SEBO yüklemesindeki palet fişi bizde 'yuklendi' (kilitli) olur — SEBO'nun
//      "araç yükleme paleti pasif yapar" kuralı. Yüklemeden çıkınca kilit, bizim koyduğumuz kilitse eski hâline döner.
//   4. Eski yükleme planı alanları (Alıcı, Bölge, Ürün Sahibi, Casus No …) SİLİNMEZ; SEBO dışı kayıtlar ayrı listede kalır.
//   5. Hiçbir veri silinmez, SEBO'ya (Firebird) hiçbir şey yazılmaz.
//
// Tablo (YALNIZ migrate.php › "SEBO Palet Eşleme" kartından; ALTER ve FK YOK):
//   sebo_yukleme_kilit — bizim koyduğumuz yüklendi kilidinin kaydı (kayıt, palet fişi REF, yükleme REF, önceki durum).
// Kilit eşitleyici YALNIZ şu koşulda çalışır: tablo kurulu + palet eşleştiricisi açık + araç yükleme aynası kurulu.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const SEBO_YE_KILIT_TABLO = 'sebo_yukleme_kilit';

require_once __DIR__ . '/sebo_yukleme_yeni.php';    // v708: bizde açılan araç yükleme fişi → SEBO
require_once __DIR__ . '/sebo_yukleme_kayit.php';   // v686: SEBO araç yüklemesinin bizdeki başlık kaydı (sebo_yukleme_kayit)

/** @return array<string,string> */
function sebo_ye_tablolar(): array
{
    return [
        'sebo_yukleme_kilit' => "CREATE TABLE IF NOT EXISTS `sebo_yukleme_kilit` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `loading_record_id`   INT            NOT NULL,
  `palet_sebo_ref`      BIGINT         NOT NULL,
  `yukleme_sebo_ref`    BIGINT         NOT NULL,
  `onceki_durum`        VARCHAR(20)    NOT NULL DEFAULT '',
  `onceki_locked_at`    DATETIME       NULL DEFAULT NULL,
  `kilit_zamani`        DATETIME       NOT NULL,
  UNIQUE KEY `uq_syk_kayit` (`loading_record_id`),
  KEY `idx_syk_yukleme` (`yukleme_sebo_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC",
        'sebo_yukleme_kayit' => syk_ddl(),   // v686: Yükleme Planı düğmeleri (başlık kaydı ↔ SEBO REF)
    ] + sebo_py_tablolar() + sebo_yn_tablolar() + yy_tablolar();   // v693: bizde açılan araç yükleme fişi + bağlı palet fişleri
}

function sebo_ye_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT 1 FROM `' . SEBO_YE_KILIT_TABLO . '` LIMIT 0');
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Yükleme Planları SEBO görünümünde mi? (palet eşleştiricisi açık + araç yükleme aynası kurulu) */
function sebo_ye_ekran_modu(PDO $pdo): bool
{
    return function_exists('sebo_pe_acik') && function_exists('sebo_yukleme_hazir') && sebo_pe_acik($pdo) && sebo_yukleme_hazir($pdo);
}

/**
 * Bu kullanıcı SEBO görünümünü görebilir mi? Yeni ekran varsayılan kapalı (CLAUDE.md): yönetici ya da Roller › SEBO araç
 * yüklemeleri okuma yetkisi. Depo kısıtlı kullanıcı, SEBO yüklemeleri depo süzgeci olmadan görünmesin diye eski listede kalır.
 */
function sebo_ye_gorebilir(): bool
{
    if (!function_exists('muhasebe_sayfa_can') || !muhasebe_sayfa_can('sebo_yukleme_fisleri')) return false;
    if (function_exists('is_admin') && is_admin()) return true;   // yönetici her zaman (seçili depo olsa da)
    return !function_exists('user_allowed_depots') || user_allowed_depots() === null;
}

/**
 * Kayıt kilidi bizim (SEBO araç yüklemesinden) mi? Eşleştirici bu kilide takılmaz: SEBO ana veritabanıdır.
 * Bizim sayılmaz: kayıt zaten kullanıcı tarafından kilitliyken yüklemeye girdiyse (onceki_durum='yuklendi') ya da
 * kullanıcı kilidi açıp kendisi yeniden kilitlediyse (locked_by dolu). Kullanıcının kilidine yalnız records.unlock dokunur.
 */
function sebo_ye_kilit_bizim(PDO $pdo, int $rid): bool
{
    if (yy_kilit_bizim($pdo, $rid)) return true;   // v693: bizdeki araç yükleme fişinin kilidi de bizimdir (SEBO değişikliği akar)
    if (!sebo_ye_hazir($pdo)) return false;
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM sebo_yukleme_kilit k JOIN loading_records r ON r.id = k.loading_record_id
            WHERE k.loading_record_id = ? AND k.onceki_durum <> 'yuklendi' AND r.durum = 'yuklendi' AND r.locked_by IS NULL");
        $st->execute([$rid]);
        return (int)$st->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Olması gereken kilitler: canlı SEBO yüklemesinin satırında geçen ve bizde kaydı olan palet fişleri.
 * Ölçüt yükleme aynasıdır (palet fişinin YUKLEME_REF'i değil): yükleme silinince/iptal olunca satırları da kalkar.
 * @return array<int,array{palet:int,yukleme:int}> loading_record_id → refler
 */
function sebo_ye_olmasi_gereken(PDO $pdo): array
{
    $bas = function_exists('sebo_pe_baslangic') ? sebo_pe_baslangic($pdo) : '2026-10-01';
    $st = $pdo->prepare('SELECT b.loading_record_id AS rid, b.sebo_ref AS palet, MIN(y.sebo_ref) AS yukleme
        FROM sebo_palet_bag b
        JOIN sebo_yukleme_detaylari d ON d.paletfisi_ref = b.sebo_ref
        JOIN sebo_yukleme_fisleri y ON y.sebo_ref = d.belge_ref AND y.silindi = 0 AND y.iptal = 0
        WHERE b.loading_record_id IS NOT NULL AND (y.tarih IS NULL OR y.tarih >= ?)
        GROUP BY b.loading_record_id, b.sebo_ref');
    $st->execute([$bas]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['rid']] = ['palet' => (int)$r['palet'], 'yukleme' => (int)$r['yukleme']];
    return $o;
}

/**
 * Kilitleri SEBO araç yüklemeleriyle eşitler. Yalnız bizim koyduğumuz kilidi açar; kullanıcının "Yüklendi" yaptığı kayıt
 * yüklemeden çıksa da kilitli kalır (önceki durum 'yuklendi' saklanır). Malzeme stok hareketi üretmez.
 * @return array{kilitlenen:int,acilan:int,guncellenen:int,toplam:int}|null null = koşullar yok (kapalı)
 */
function sebo_ye_kilit_esitle(PDO $pdo): ?array
{
    if (!sebo_ye_hazir($pdo) || !sebo_ye_ekran_modu($pdo)) return null;
    sebo_yn_devret($pdo);   // v708: bizde açılıp SEBO'ya yazılmış yükleme aynaya geldiyse kilitleri buradan yönetilir
    $olmali = sebo_ye_olmasi_gereken($pdo);
    $mevcut = [];
    foreach ($pdo->query('SELECT loading_record_id, palet_sebo_ref, yukleme_sebo_ref, onceki_durum, onceki_locked_at FROM sebo_yukleme_kilit')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $mevcut[(int)$r['loading_record_id']] = $r;
    }
    $yeni = array_diff_key($olmali, $mevcut);
    $kalkan = array_diff_key($mevcut, $olmali);
    $degisen = [];
    foreach (array_intersect_key($olmali, $mevcut) as $rid => $o) {
        if ((int)$mevcut[$rid]['yukleme_sebo_ref'] !== $o['yukleme'] || (int)$mevcut[$rid]['palet_sebo_ref'] !== $o['palet']) $degisen[$rid] = $o;
    }
    $say = ['kilitlenen' => 0, 'acilan' => 0, 'guncellenen' => 0, 'toplam' => count($olmali)];
    if (!$yeni && !$kalkan && !$degisen) return $say;

    $simdi = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        // --- Yeni kilitler (önceki durum saklanır; zaten 'yuklendi' olana dokunulmaz) ---
        $ins = $pdo->prepare('INSERT INTO sebo_yukleme_kilit (loading_record_id, palet_sebo_ref, yukleme_sebo_ref, onceki_durum, onceki_locked_at, kilit_zamani) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (array_chunk(array_keys($yeni), 500) as $parca) {
            $ph = implode(',', array_fill(0, count($parca), '?'));
            $st = $pdo->prepare("SELECT id, durum, locked_at FROM loading_records WHERE id IN ($ph)");
            $st->execute($parca);
            $kilitle = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rid = (int)$r['id'];
                $ins->execute([$rid, $yeni[$rid]['palet'], $yeni[$rid]['yukleme'], (string)($r['durum'] ?? ''), $r['locked_at'] ?: null, $simdi]);
                if ((string)($r['durum'] ?? '') !== 'yuklendi') $kilitle[] = $rid;
                $say['kilitlenen']++;
            }
            if ($kilitle) {
                // locked_by NULL kalır: bizim kilidimizin işareti (kullanıcı kilitlerse record_durum.php locked_by'ı doldurur).
                $pdo->prepare("UPDATE loading_records SET durum = 'yuklendi', locked_at = ?, locked_by = NULL WHERE id IN (" . implode(',', array_fill(0, count($kilitle), '?')) . ')')
                    ->execute(array_merge([$simdi], $kilitle));
            }
        }
        // --- Yükleme ya da palet REF'i değişen kilitler ---
        $upd = $pdo->prepare('UPDATE sebo_yukleme_kilit SET palet_sebo_ref = ?, yukleme_sebo_ref = ? WHERE loading_record_id = ?');
        foreach ($degisen as $rid => $o) { $upd->execute([$o['palet'], $o['yukleme'], $rid]); $say['guncellenen']++; }
        // --- Yüklemeden çıkan kayıtlar: kilit hâlâ bizimse eski hâline döner; kullanıcı arada açıp kendisi kilitlediyse
        //     (locked_by dolu) ya da açık bıraktıysa (durum yuklendi değil) kayda dokunulmaz, yalnız kilit kaydı silinir. ---
        $geri = $pdo->prepare("UPDATE loading_records SET durum = ?, locked_at = ? WHERE id = ? AND durum = 'yuklendi' AND locked_by IS NULL");
        $sil = $pdo->prepare('DELETE FROM sebo_yukleme_kilit WHERE loading_record_id = ?');
        foreach ($kalkan as $rid => $m) {
            if ((string)$m['onceki_durum'] !== 'yuklendi') $geri->execute([(string)$m['onceki_durum'], $m['onceki_locked_at'] ?: null, $rid]);
            $sil->execute([$rid]);
            $say['acilan']++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) {
        audit_log_event('sebo_yukleme_kilit', 'palet_fisleri', null, null, ['kilitlenen' => $say['kilitlenen'], 'acilan' => $say['acilan'], 'guncellenen' => $say['guncellenen']]);
    }
    return $say;
}

/** Köprü aynası (palet ya da yükleme) yazıldıktan sonra çağrılır. Kapalıysa hiçbir şey yapmaz, hiç hata fırlatmaz. */
function sebo_ye_tetik(PDO $pdo): ?array
{
    try {
        return sebo_ye_kilit_esitle($pdo);
    } catch (Throwable $e) {
        error_log('[sebo_ye_tetik] ' . $e->getMessage());
        return null;
    }
}

// ---------------------------------------------------------------------------
// Yükleme Planları (SEBO görünümü) sorguları — yalnız okur
// ---------------------------------------------------------------------------

const SEBO_YE_SAYFA = 100;

/** @return array{bas:string,bit:string,belge:string,parti:string,cari:string,plaka:string,sayfa:int} */
function sebo_ye_suzgec(PDO $pdo, array $get): array
{
    $tarih = static fn($v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    $metin = static fn($v, int $uz): string => is_string($v) ? mb_substr(trim($v), 0, $uz, 'UTF-8') : '';
    $bas = $tarih($get['bas'] ?? null);
    $bit = $tarih($get['bit'] ?? null);
    $kapsam = function_exists('sebo_pe_baslangic') ? sebo_pe_baslangic($pdo) : '2026-10-01';
    if ($bas === '' || $bas < $kapsam) $bas = $kapsam;
    return [
        'bas' => $bas, 'bit' => $bit, 'belge' => preg_replace('/\D+/', '', $metin($get['belge'] ?? null, 12)) ?? '',
        'parti' => $metin($get['parti'] ?? null, 40), 'cari' => $metin($get['cari'] ?? null, 60), 'plaka' => $metin($get['plaka'] ?? null, 20),
        'sayfa' => min(max(1, (int)($get['sayfa'] ?? 1)), 100000),
    ];
}

/**
 * Liste: kapsam içindeki SEBO araç yüklemeleri (silinenler hariç; iptaller üstü çizili gösterilir) + bizdeki palet fişi bağı sayısı.
 * @return array{satirlar:list<array<string,mixed>>,toplam:array<string,float|int>,adet:int,canli:int} adet iptaller dahil (sayfalama), canli iptalsiz
 */
function sebo_ye_liste(PDO $pdo, array $f): array
{
    $w = ['h.silindi = 0', 'h.tarih >= ?']; $p = [$f['bas']];
    if ($f['bit'] !== '') { $w[] = 'h.tarih <= ?'; $p[] = $f['bit']; }
    if ($f['belge'] !== '') { $w[] = 'h.belge_no = ?'; $p[] = (int)$f['belge']; }
    if ($f['parti'] !== '') { $w[] = 'h.parti_no LIKE ?'; $p[] = '%' . $f['parti'] . '%'; }
    if ($f['plaka'] !== '') { $w[] = '(h.plaka LIKE ? OR h.dorse LIKE ?)'; array_push($p, '%' . $f['plaka'] . '%', '%' . $f['plaka'] . '%'); }
    if ($f['cari'] !== '') {
        // Cari ya da nakliyatçı adı/kodu: önce SEBO kart aynasında aranır, bulunan REF'lerle süzülür.
        $st = $pdo->prepare("SELECT sebo_anahtar FROM sebo_kartlar WHERE tur = 'cari' AND (ad LIKE ? OR kod LIKE ?) LIMIT 500");
        $st->execute(['%' . $f['cari'] . '%', '%' . $f['cari'] . '%']);
        $refler = array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
        if (!$refler) $refler = [-1];
        $ph = implode(',', array_fill(0, count($refler), '?'));
        $w[] = "(h.cari_ref IN ($ph) OR h.nakliyatci_ref IN ($ph))";
        array_push($p, ...$refler, ...$refler);
    }
    $where = 'WHERE ' . implode(' AND ', $w);
    $st = $pdo->prepare("SELECT COUNT(*) AS adet, COALESCE(SUM(CASE WHEN h.iptal = 0 THEN 1 ELSE 0 END),0) AS canli, COALESCE(SUM(CASE WHEN h.iptal = 0 THEN h.palet ELSE 0 END),0) AS palet,
        COALESCE(SUM(CASE WHEN h.iptal = 0 THEN h.adet ELSE 0 END),0) AS kasa, COALESCE(SUM(CASE WHEN h.iptal = 0 THEN h.darali ELSE 0 END),0) AS darali,
        COALESCE(SUM(CASE WHEN h.iptal = 0 THEN h.dara ELSE 0 END),0) AS dara, COALESCE(SUM(CASE WHEN h.iptal = 0 THEN h.safi ELSE 0 END),0) AS safi
        FROM sebo_yukleme_fisleri h $where");
    $st->execute($p);
    $t = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $ofs = ($f['sayfa'] - 1) * SEBO_YE_SAYFA;
    $st = $pdo->prepare("SELECT h.*,
        (SELECT COUNT(*) FROM sebo_yukleme_detaylari d WHERE d.belge_ref = h.sebo_ref) AS satir_say,
        (SELECT COUNT(*) FROM sebo_yukleme_detaylari d JOIN sebo_palet_bag b ON b.sebo_ref = d.paletfisi_ref AND b.loading_record_id IS NOT NULL
            WHERE d.belge_ref = h.sebo_ref AND d.paletfisi_ref > 0) AS bizde_say
        FROM sebo_yukleme_fisleri h $where ORDER BY h.tarih DESC, h.belge_no DESC, h.sebo_ref DESC LIMIT " . SEBO_YE_SAYFA . " OFFSET $ofs");
    $st->execute($p);
    return [
        'satirlar' => $st->fetchAll(PDO::FETCH_ASSOC),
        'toplam' => ['palet' => (float)($t['palet'] ?? 0), 'adet' => (float)($t['kasa'] ?? 0), 'darali' => (float)($t['darali'] ?? 0),
                     'dara' => (float)($t['dara'] ?? 0), 'safi' => (float)($t['safi'] ?? 0)],
        'adet' => (int)($t['adet'] ?? 0),
        'canli' => (int)($t['canli'] ?? 0),
    ];
}

/**
 * Tek yüklemenin palet satırları + bizdeki palet fişi (Belge No = loading_records.id) + ürün/ambalaj özeti.
 * @return array{baslik:array<string,mixed>,satirlar:list<array<string,mixed>>,ozet:list<array<string,mixed>>}|null
 */
function sebo_ye_satirlar(PDO $pdo, int $ref): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE sebo_ref = ? AND silindi = 0');
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    $st = $pdo->prepare('SELECT d.*, p.belge_no AS pf_belge_no, bg.loading_record_id AS pf_bizde, bg.durum AS pf_bag_durum
        FROM sebo_yukleme_detaylari d
        LEFT JOIN sebo_palet_fisleri p ON p.sebo_ref = d.paletfisi_ref AND d.paletfisi_ref > 0
        LEFT JOIN sebo_palet_bag bg ON bg.sebo_ref = d.paletfisi_ref AND d.paletfisi_ref > 0
        WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref');
    $st->execute([$ref]);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    $ozet = [];
    foreach ($satirlar as $s) {
        $k = (int)($s['stok_ref'] ?? 0) . '|' . (int)($s['ambalaj_ref'] ?? 0);
        $ozet[$k] ??= ['stok_ref' => $s['stok_ref'], 'ambalaj_ref' => $s['ambalaj_ref'], 'palet' => 0, 'adet' => 0.0, 'darali' => 0.0, 'dara' => 0.0, 'safi' => 0.0];
        $ozet[$k]['palet']++;
        foreach (['adet', 'darali', 'dara', 'safi'] as $a) $ozet[$k][$a] += (float)($s[$a] ?? 0);
    }
    return ['baslik' => $b, 'satirlar' => $satirlar, 'ozet' => array_values($ozet)];
}

/** Bizdeki palet fişlerine bağlı olmayan (SEBO dışı) eski yükleme kaydı sayısı — "SEBO dışı kayıtlar" bağlantısı için. */
function sebo_ye_eski_sayi(PDO $pdo): int
{
    try {
        return (int)$pdo->query("SELECT COUNT(*) FROM loading_records r WHERE r.type = 'yukleme'
            AND NOT EXISTS (SELECT 1 FROM sebo_palet_bag b WHERE b.loading_record_id = r.id)" . syk_haric_sql($pdo, 'r'))->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

/** Kilit tablosunda kaç palet fişi var (ekrandaki bilgi satırı). */
function sebo_ye_kilit_sayi(PDO $pdo): ?int
{
    if (!sebo_ye_hazir($pdo)) return null;
    try {
        return (int)$pdo->query('SELECT COUNT(*) FROM sebo_yukleme_kilit')->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }
}

// ---------------------------------------------------------------------------
// v676 — Yükleme Planları (records.php) eski ekranında SEBO araç yüklemesi satırları (sahip kararı: "Araç yüklemesi başına").
// Ekran, sütunlar ve akış aynı kalır; eşleme açıkken her canlı SEBO araç yüklemesi tek satırdır, paletleri ▸ detayındadır.
// Palet fişine bağlı (her palet fişi için açılmış) kayıtlar burada ayrı satır olmaz (Palet Fişleri'nde görünür).
// Yalnız okur; hiçbir kayıt silinmez, SEBO'ya yazılmaz.
// ---------------------------------------------------------------------------

/**
 * v693: Yükleme Planları'nda "bizdeki" satır koşulu. Araç yükleme fişi tablosu kuruluysa YALNIZ bizde açılan araç yükleme
 * fişleri (Palet Fişinden Yükle) listelenir; palet fişi olmadan açılmış eski planlar ve tek tek palet fişi kayıtları GİZLENİR
 * (sahip kararı "Gizle": hiçbiri silinmez, Palet Fişleri ve raporlarda kalır). Tablo yoksa eski kural (SEBO dışı kayıtlar).
 */
function yy_plan_kosul(PDO $pdo, string $a): string
{
    if (yy_hazir($pdo)) return "EXISTS (SELECT 1 FROM `" . YY_KAYIT . "` _yp WHERE _yp.loading_record_id = $a.id)";
    return "NOT EXISTS (SELECT 1 FROM sebo_palet_bag sb WHERE sb.loading_record_id = $a.id)" . syk_haric_sql($pdo, $a);
}

/**
 * Yükleme Planları satır anahtarları: SEBO araç yüklemeleri ('S', sebo_ref) + SEBO dışı yükleme kayıtları ('R', id), tarihe göre.
 * $depoSql: depo_sql_records() parçası ' AND (… {alias}.id …) ' — alias yerine 'r' / 'r2' konur; NAMED parametreler.
 * @return array{anahtarlar:list<array{k:string,id:int}>,toplam:int}
 */
function sebo_ye_plan_anahtarlari(PDO $pdo, int $limit, int $offset, callable $depoSql, ?string $baslangic = null): array
{
    $bas = function_exists('sebo_pe_baslangic') ? sebo_pe_baslangic($pdo) : '2026-10-01';
    // v680: ekrandaki Başlangıç Tarihi süzgeci (Palet Fişleri gibi). SEBO satırları eşleme kapsamından önceye gitmez; bizdeki kayıtlar tarihe göre süzülür.
    $rBas = '';
    if ($baslangic !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $baslangic)) {
        if ($baslangic > $bas) $bas = $baslangic;
        $rBas = $baslangic;
    }
    [$dR, $pR] = $depoSql('r', ':udr');
    [$dS, $pS] = $depoSql('r2', ':uds');
    // SEBO satırı depo süzgeci: satırlarındaki palet fişlerinden en az biri kullanıcının deposunda olmalı.
    // records.php bugün SEBO satırlarını yalnız sebo_ye_gorebilir() (depo kısıtsız) kullanıcıya açar; bu süzgeç ek güvencedir.
    $sDepo = $dS === '' ? '' : " AND EXISTS (SELECT 1 FROM sebo_yukleme_detaylari d2 JOIN sebo_palet_bag b2 ON b2.sebo_ref = d2.paletfisi_ref
        JOIN loading_records r2 ON r2.id = b2.loading_record_id WHERE d2.belge_ref = h.sebo_ref $dS)";
    $birlesik = "SELECT 'S' AS k, h.sebo_ref AS id, h.tarih AS t FROM sebo_yukleme_fisleri h
            WHERE h.silindi = 0 AND h.iptal = 0 AND h.tarih >= :sbas $sDepo
        UNION ALL
        SELECT 'R' AS k, r.id AS id, r.tarih AS t FROM loading_records r
            WHERE r.type = 'yukleme'" . ($rBas !== '' ? ' AND (r.tarih >= :rbas OR r.tarih IS NULL)' : '') . ' AND ' . yy_plan_kosul($pdo, 'r') . " $dR";
    $p = array_merge([':sbas' => $bas], $rBas !== '' ? [':rbas' => $rBas] : [], $pS, $pR);
    $st = $pdo->prepare("SELECT k, id FROM ($birlesik) u ORDER BY COALESCE(t, '0000-00-00') DESC, k ASC, id DESC LIMIT :lim OFFSET :off");
    foreach ($p as $k => $v) $st->bindValue($k, $v);
    $st->bindValue(':lim', $limit, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[] = ['k' => (string)$r['k'], 'id' => (int)$r['id']];
    // Son sayfa dolmadıysa toplam bellidir; aynı birleşik sorgu yalnız sayım için ikinci kez çalıştırılmaz.
    if (count($o) < $limit && ($o || $offset === 0)) return ['anahtarlar' => $o, 'toplam' => $offset + count($o)];
    $st = $pdo->prepare("SELECT COUNT(*) FROM ($birlesik) u");
    foreach ($p as $k => $v) $st->bindValue($k, $v);
    $st->execute();
    $toplam = (int)$st->fetchColumn();
    return ['anahtarlar' => $o, 'toplam' => $toplam];
}

/**
 * SEBO araç yüklemesi satırları (başlık + palet satırları + bizdeki palet fişi + kart adları + eşleme özeti).
 * @param list<int> $refler
 * @return array<int,array<string,mixed>> sebo_ref → satır
 */
function sebo_ye_plan_satirlari(PDO $pdo, array $refler): array
{
    $refler = array_values(array_unique(array_map('intval', $refler)));
    if (!$refler) return [];
    $ph = implode(',', array_fill(0, count($refler), '?'));
    $st = $pdo->prepare("SELECT sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, nakliyatci_ref, plaka, dorse, sofor,
            aciklama, aciklama2, depo_ref, dov_ref, dov_kuru, ftr_ref, sube_ref, bek_ref, user_name, user_act, user_time, iptal, silindi
        FROM sebo_yukleme_fisleri WHERE sebo_ref IN ($ph)");
    $st->execute($refler);
    $bas = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) $bas[(int)$b['sebo_ref']] = $b + ['satirlar' => [], 'sofor_tel' => '', 'sofor_not' => '', 'notlar' => ''];
    if ($bas && function_exists('sebo_yukleme_ek_hazir') && sebo_yukleme_ek_hazir($pdo)) {   // ajan 1.12.0 ek alanları (tablo yoksa boş kalır)
        $st = $pdo->prepare("SELECT sebo_ref, sofor_tel, sofor_not, notlar FROM sebo_yukleme_ek WHERE sebo_ref IN ($ph)");
        $st->execute($refler);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) if (isset($bas[(int)$e['sebo_ref']])) {
            foreach (['sofor_tel', 'sofor_not', 'notlar'] as $k) $bas[(int)$e['sebo_ref']][$k] = (string)($e[$k] ?? '');
        }
    }
    // v701: siteden kaydedilip henüz SEBO'ya yazılmamış başlık düzeltmesi hemen görünür.
    require_once __DIR__ . '/sebo_duzeltme_core.php';
    if ($bas) sebo_duzeltme_bekleyen_uygula($pdo, SEBO_DUZELTME_YUKLEME, $bas);
    $st = $pdo->prepare("SELECT d.sebo_ref, d.belge_ref, d.satir_no, d.stok_ref, d.ambalaj_ref, d.palet_ref, d.paletfisi_ref, d.adet, d.darali, d.dara, d.safi, d.aciklama,
            p.belge_no AS pf_belge_no, bg.loading_record_id AS pf_bizde, bg.durum AS pf_bag_durum
        FROM sebo_yukleme_detaylari d
        LEFT JOIN sebo_palet_fisleri p ON p.sebo_ref = d.paletfisi_ref AND d.paletfisi_ref > 0
        LEFT JOIN sebo_palet_bag bg ON bg.sebo_ref = d.paletfisi_ref AND d.paletfisi_ref > 0
        WHERE d.belge_ref IN ($ph) ORDER BY d.belge_ref, d.satir_no, d.sebo_ref");
    $st->execute($refler);
    $tum = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($tum as $s) if (isset($bas[(int)$s['belge_ref']])) $bas[(int)$s['belge_ref']]['satirlar'][] = $s;
    $alanlar = array_merge(function_exists('sebo_yukleme_kart_alanlari') ? sebo_yukleme_kart_alanlari() : [['cari', 'cari_ref'], ['cari', 'nakliyatci_ref']],
        [['depo', 'depo_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref']]);
    $kart = sebo_palet_kart_cozum($pdo, array_merge(array_map(static fn($b) => array_diff_key($b, ['satirlar' => 1]), array_values($bas)), $tum), $alanlar);
    $ad = static function (string $tur, mixed $ref) use ($kart): string {
        if ($ref === null || $ref === '' || (int)$ref === 0) return '';
        $k = $kart[$tur][(string)(int)$ref] ?? null;
        if ($k === null) return '#' . (int)$ref;
        return (string)($k['eslesen'] ?? '') !== '' ? (string)$k['eslesen'] : ((string)$k['ad'] !== '' ? (string)$k['ad'] : (string)$k['kod']);
    };
    foreach ($bas as $ref => &$b) {
        $n = 0; $m = 0; $urun = [];
        foreach ($b['satirlar'] as &$s) {
            $s['stok_ad'] = $ad('stok', $s['stok_ref'] ?? null);
            $s['ambalaj_ad'] = $ad('ambalaj', $s['ambalaj_ref'] ?? null);
            if ($s['stok_ad'] !== '') $urun[$s['stok_ad']] = true;
            if ((int)($s['paletfisi_ref'] ?? 0) > 0) {
                $n++;
                if ($s['pf_bizde'] !== null && (string)($s['pf_bag_durum'] ?? '') === 'eslesti') $m++;
            }
        }
        unset($s);
        $b['cari_ad'] = $ad('cari', $b['cari_ref'] ?? null);
        $b['nakliyatci_ad'] = $ad('cari', $b['nakliyatci_ref'] ?? null);
        $b['depo_ad'] = $ad('depo', $b['depo_ref'] ?? null);
        $b['sube_ad'] = $ad('sube', $b['sube_ref'] ?? null);
        $b['urun_ad'] = implode(', ', array_keys($urun));
        $b['pf_say'] = $n;
        $b['pf_bizde_say'] = $m;
    }
    unset($b);
    return $bas;
}
