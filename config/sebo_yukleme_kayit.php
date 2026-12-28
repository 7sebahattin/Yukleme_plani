<?php
// =========================================================
// config/sebo_yukleme_kayit.php — SEBO araç yüklemesinin bizdeki BAŞLIK kaydı (v686).
// Sahip isteği (2026-12-20): Yükleme Planı (record_view.php?sebo=REF) ekranına eski düğmeler geri gelsin
// (Düzenle · Yazdır · Özet Yazdır · Excel İndir · Malzeme Çıkışı · Kalan Palet Hesapla); düğmelerin çalışma ilkesi
// bozulmasın, yalnız alan uyuşmazlıkları giderilsin. Maliyet Oluştur bu kayıtlarda gizli.
//
// Yol: her SEBO araç yüklemesi için bizde TEK bir loading_records satırı (type='yukleme', paletsiz başlık) açılır,
// bağ tablosu sebo_yukleme_kayit (sebo_ref ↔ loading_record_id) tutar. Eski düğmeler bu kayıt numarasıyla çalışır.
// Paletler başlığa KOPYALANMAZ: bağlı palet fişlerinin (sebo_palet_bag) kendi paletleri okunur.
// Kasa/palet adı ve birim dara stok kartından (kasa_stok_id / palet_stok_id) gelir; Palet No = SEBO palet fişi no.
// SEBO'ya hiçbir şey yazılmaz; SEBO tablolarına dokunulmaz; hiçbir kayıt silinmez.
// Bağ tablosu yoksa (migrate.php › SEBO Palet Eşleme kartı çalışmadıysa) hiçbir şey açılmaz, ekran salt okunur kalır.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const SYK_TABLO = 'sebo_yukleme_kayit';

require_once __DIR__ . '/yerel_yukleme.php';   // v693: bizde açılan araç yükleme fişi (Palet Fişinden Yükle)

/** Bağ tablosu DDL (yalnız ekleyici; ALTER / yabancı anahtar yok). sebo_ye_tablolar() bunu da kurar. */
function syk_ddl(): string
{
    return "CREATE TABLE IF NOT EXISTS `sebo_yukleme_kayit` (
  `sebo_ref`            BIGINT         NOT NULL PRIMARY KEY,
  `loading_record_id`   INT            NOT NULL,
  `olusturma`           DATETIME       NOT NULL,
  UNIQUE KEY `uq_syk_kayit_rec` (`loading_record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC";
}

/** Bağ tablosu var mı? (yalnız "var" sonucu önbelleklenir) */
function syk_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT 1 FROM `' . SYK_TABLO . '` LIMIT 0');
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * SEBO araç yüklemesi görünümünü bu kullanıcı açabilir mi (eşleştirici açık + SEBO araç yüklemeleri yetkisi, depo kısıtı yok)?
 * Başlık kayıtları SEBO verisidir; role_require_record_access her sayfada bu kapıyı uygular.
 */
function syk_gorebilir(PDO $pdo): bool
{
    if (!function_exists('sebo_ye_gorebilir') || !function_exists('sebo_pe_acik')) require_once __DIR__ . '/yukleme_sebo_gorunum.php';
    return sebo_ye_ekran_modu($pdo) && sebo_ye_gorebilir();
}

/** v708: Bu başlık Yükleme Planları'nda (bizde) açılıp SEBO'ya yazılmış yükleme mi? */
function syk_bizde_acilan(PDO $pdo, int $rid): bool
{
    try {
        $st = $pdo->prepare('SELECT 1 FROM sebo_yukleme_yeni WHERE loading_record_id = ?');
        $st->execute([$rid]);
        return $st->fetchColumn() !== false;
    } catch (PDOException) {
        return false;   // tablo kurulmamış
    }
}

/**
 * Bu başlık açılabilir mi? SEBO yüklemelerini görme yetkisi ya da (v708) bizde açılmış yükleme: SEBO'ya yazılınca açan kullanıcıya
 * kapanmasın. Depo denetimini role_require_record_access bağlı palet fişlerinden ayrıca yapar.
 */
function syk_kayit_gorebilir(PDO $pdo, int $rid): bool
{
    return syk_gorebilir($pdo) || (sebo_ye_ekran_modu($pdo) && syk_bizde_acilan($pdo, $rid));
}

/**
 * Başlığa bağlı palet fişlerinden biri kullanıcı tarafından kilitlenmiş mi? (SEBO yükleme kilidi — locked_by boş — sayılmaz:
 * araçtaki her palet fişi o kilittedir; başlığın kendi kilidi ayrıca bakılır.)
 */
function syk_bagli_kilitli(PDO $pdo, int $rid): bool
{
    if (!syk_baslik_mi($pdo, $rid)) return false;
    [$w, $par] = syk_in(syk_palet_kayitlari($pdo, $rid), 'id');
    $st = $pdo->prepare("SELECT COUNT(*) FROM loading_records WHERE $w AND locked_at IS NOT NULL AND locked_by IS NOT NULL");
    $st->execute($par);
    return (int)$st->fetchColumn() > 0;
}

/** Bu kayıt bir SEBO araç yüklemesinin başlığı mı? → SEBO REF; değilse null. */
function syk_sebo_ref(PDO $pdo, int $rid): ?int
{
    if ($rid <= 0 || !syk_hazir($pdo)) return null;
    try {
        $st = $pdo->prepare('SELECT sebo_ref FROM `' . SYK_TABLO . '` WHERE loading_record_id = ?');
        $st->execute([$rid]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int)$v;
    } catch (PDOException $e) {
        return null;
    }
}

/** SEBO REF'in başlık kaydı (yoksa null). */
function syk_kayit_id(PDO $pdo, int $ref): ?int
{
    if ($ref <= 0 || !syk_hazir($pdo)) return null;
    try {
        $st = $pdo->prepare('SELECT loading_record_id FROM `' . SYK_TABLO . '` WHERE sebo_ref = ?');
        $st->execute([$ref]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int)$v;
    } catch (PDOException $e) {
        return null;
    }
}

/** SEBO'dan gelen başlık alanları: Düzenle'de kilitli, her açılışta SEBO'dan tazelenir. */
function syk_kilitli_alanlar(): array
{
    return ['tarih', 'firma', 'parti_no', 'urun', 'nakliye_sirketi', 'sofor_adi', 'telefon', 'on_plaka', 'arka_plaka', 'etiket'];
}

/**
 * ysg_veri() sonucu → loading_records alanları.
 * Firma←cari · Nakliye Şirketi←Nakliyatçı · Şoför · Telefon←Tel · Ön Plaka←Plaka · Arka Plaka←Dorse · Not←Notlar.
 * @return array<string,?string>
 */
function syk_baslik_degerleri(array $b): array
{
    $t = trim((string)($b['tarih'] ?? ''));
    $tarih = preg_match('/^\d{4}-\d{2}-\d{2}/', $t) ? substr($t, 0, 10) : null;
    $s = static fn(string $k): string => trim((string)($b[$k] ?? ''));
    $parti = $b['parti_no'] ?? '';
    if (is_float($parti) || (is_string($parti) && preg_match('/^\d+\.0+$/', $parti))) $parti = (string)(int)$parti;
    $d = [
        'tarih'           => $tarih,
        'firma'           => $s('cari_ad'),
        'parti_no'        => trim((string)$parti),
        'urun'            => $s('urun_ad'),
        'nakliye_sirketi' => $s('nakliyatci_ad'),
        'sofor_adi'       => $s('sofor'),
        'telefon'         => $s('sofor_tel'),
        'on_plaka'        => $s('plaka'),
        'arka_plaka'      => $s('dorse'),
        'etiket'          => $s('notlar'),
    ];
    return function_exists('clamp_loading_record_fields') ? clamp_loading_record_fields($d) : $d;
}

/** Bu yüklemenin telefonu SEBO'ya düzeltme olarak yazıldı mı? */
function syk_telefon_yazildi(PDO $pdo, int $ref): bool
{
    try {
        $st = $pdo->prepare("SELECT 1 FROM sebo_duzeltmeler WHERE modul = 'yukleme_duzelt' AND hedef_ref = ? AND durum = 'esitlendi' AND gonderim_yuku LIKE '%\"sofor_tel\"%' LIMIT 1");
        $st->execute([$ref]);
        return $st->fetchColumn() !== false;
    } catch (PDOException) {
        return false;
    }
}

/**
 * SEBO araç yüklemesinin başlık kaydını bul ya da aç; SEBO alanlarını tazele (yerel alanlara dokunmaz).
 * $b = ysg_veri() sonucu. Bağ tablosu yoksa null (hiçbir şey yazılmaz).
 */
function syk_kayit_hazirla(PDO $pdo, array $b): ?int
{
    $ref = (int)($b['sebo_ref'] ?? 0);
    if ($ref <= 0 || !syk_hazir($pdo)) return null;
    if ((int)($b['silindi'] ?? 0) === 1 || (int)($b['iptal'] ?? 0) === 1) return null;   // SEBO'da silinmiş/iptal → yalnız salt okunur görünüm
    $deg = syk_baslik_degerleri($b);
    $alanlar = array_keys($deg);
    $rid = syk_kayit_id($pdo, $ref);
    if ($rid === null && function_exists('sebo_yn_devret') && !$pdo->inTransaction()) {   // v708: bizde açılmış yükleme henüz devredilmediyse ikinci başlık açılmasın
        try { sebo_yn_devret($pdo); } catch (Throwable $e) { error_log('[sebo_yn_devret] ' . $e->getMessage()); }
        $rid = syk_kayit_id($pdo, $ref);
    }
    if ($rid !== null) {
        try {
            $st = $pdo->prepare('SELECT locked_at, ' . implode(', ', $alanlar) . ' FROM loading_records WHERE id = ?');
            $st->execute([$rid]);
            $mev = $st->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[syk_kayit_hazirla] ' . $e->getMessage());
            return $rid;                                   // tazelenemese de mevcut başlık açılır
        }
        if ($mev !== false) {
            if (!empty($mev['locked_at'])) return $rid;   // kilitli başlık tazelenmez (kilit anındaki değerler kalır)
            $fark = [];
            // v708: bizde açılan yüklemenin telefonu SEBO'ya ayrı düzeltmeyle gider; o yazılana kadar SEBO'daki boş değer bizdeki numarayı silmez.
            if ((string)($deg['telefon'] ?? '') === '' && syk_bizde_acilan($pdo, $rid) && !syk_telefon_yazildi($pdo, $ref)) unset($deg['telefon']);
            foreach ($deg as $k => $v) if ((string)($mev[$k] ?? '') !== (string)($v ?? '')) $fark[$k] = $v;
            if ($fark) {
                $set = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($fark)));
                try { $pdo->prepare("UPDATE loading_records SET $set WHERE id = ?")->execute(array_merge(array_values($fark), [$rid])); }
                catch (PDOException $e) { error_log('[syk_kayit_hazirla] ' . $e->getMessage()); }
            }
            return $rid;
        }
        // Başlık kaydı bizde yok olmuş (elle silinmiş) → yenisini açıp bağı ona çevir (bağ satırı silinmez, güncellenir).
    }
    $pdo->beginTransaction();
    try {
        $ph = implode(', ', array_fill(0, count($alanlar), '?'));
        $pdo->prepare("INSERT INTO loading_records (type, " . implode(', ', $alanlar) . ") VALUES ('yukleme', $ph)")
            ->execute(array_values($deg));
        $yeni = (int)$pdo->lastInsertId();
        if ($rid !== null) {
            // Yalnız bağ hâlâ silinmiş kaydı gösteriyorsa çevrilir; aynı anda açan başka biri çevirmişse geri alınır, onunki kullanılır.
            $up = $pdo->prepare('UPDATE `' . SYK_TABLO . '` SET loading_record_id = ? WHERE sebo_ref = ? AND loading_record_id = ?');
            $up->execute([$yeni, $ref, $rid]);
            if ($up->rowCount() !== 1) throw new PDOException('bağ başka açılışta çevrildi');
        } else {
            $pdo->prepare('INSERT INTO `' . SYK_TABLO . '` (sebo_ref, loading_record_id, olusturma) VALUES (?, ?, ?)')
                ->execute([$ref, $yeni, date('Y-m-d H:i:s')]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // Aynı anda iki açılış: diğeri bağı kurmuş olabilir.
        $baska = syk_kayit_id($pdo, $ref);
        if ($baska !== null && $baska !== $rid) return $baska;
        error_log('[syk_kayit_hazirla] ' . $e->getMessage());
        return null;
    }
    if (function_exists('audit_log_event')) {
        try { audit_log_event('sebo_yukleme_baslik', 'records', $yeni, null, ['sebo_ref' => $ref, 'firma' => $deg['firma']]); } catch (Throwable $e) { /* günlük yazılamasa da sayfa açılır */ }
    }
    return $yeni;
}

/**
 * Kaydın paletlerinin bulunduğu kayıtlar. SEBO başlığında: araç yüklemesindeki palet fişlerinin bizdeki kayıtları
 * (SEBO satır sırasıyla); diğer kayıtlarda kaydın kendisi.
 * @return list<int>
 */
function syk_palet_kayitlari(PDO $pdo, int $rid): array
{
    $ref = syk_sebo_ref($pdo, $rid);
    // v693: bizdeki araç yükleme fişi · v749: + yüklemenin kendi (palet fişsiz) paletleri, en sonda (SEBO'da paletfisi_ref = 0 satırları)
    if ($ref === null) return yy_baslik_mi($pdo, $rid) ? [...yy_palet_kayitlari($pdo, $rid), $rid] : [$rid];
    try {
        $st = $pdo->prepare("SELECT b.loading_record_id FROM sebo_yukleme_detaylari d
            JOIN sebo_palet_bag b ON b.sebo_ref = d.paletfisi_ref
            JOIN sebo_yukleme_fisleri y ON y.sebo_ref = d.belge_ref AND y.silindi = 0 AND y.iptal = 0
            WHERE d.belge_ref = ? AND d.paletfisi_ref > 0 AND b.loading_record_id IS NOT NULL AND b.loading_record_id <> ?
              AND (b.durum IS NULL OR b.durum NOT IN ('silindi', 'iptal'))
            GROUP BY b.loading_record_id ORDER BY MIN(d.satir_no), MIN(d.sebo_ref)");
        $st->execute([$ref, $rid]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return [];
    }
}

/** Araç yüklemesi → palet fişi bağının okunduğu SEBO tabloları kurulu mu? (yalnız "var" sonucu önbelleklenir) */
function syk_bag_hazir(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    if (!syk_hazir($pdo)) return false;
    try {
        foreach (['sebo_yukleme_detaylari', 'sebo_yukleme_fisleri', 'sebo_palet_bag'] as $t) $pdo->query("SELECT 1 FROM `$t` LIMIT 0");
        return $var[$k] = true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * v727: Depo süzgeci (config/auth.php depo_sql_records / depo_sql_records_in) bir kaydın paletlerini nereden okur?
 * syk_palet_kayitlari() ile aynı bağlar, SQL parçası olarak: kaydın kendi paletleri · bizde açılan araç yüklemesinin palet fişleri ·
 * SEBO araç yüklemesi başlığının palet fişleri. Başlığın kendi paleti olmadığı için yalnız ilkine bakmak onu "deposuz" sayıyordu.
 * @return list<string> "tablo {$p} … WHERE koşul" parçaları ({$p}: loading_pallets takma adı; $ref: loading_records takma adı)
 */
function syk_depo_kaynaklari(PDO $pdo, string $ref, string $p): array
{
    $k = ["loading_pallets $p WHERE $p.loading_record_id = $ref.id"];
    if (yy_hazir($pdo)) {
        $k[] = '`' . YY_PALET . "` {$p}_yy JOIN loading_pallets $p ON $p.loading_record_id = {$p}_yy.palet_record_id WHERE {$p}_yy.yukleme_record_id = $ref.id";
    }
    if (syk_bag_hazir($pdo)) {
        $k[] = '`' . SYK_TABLO . "` {$p}_sk
            JOIN sebo_yukleme_fisleri {$p}_sy ON {$p}_sy.sebo_ref = {$p}_sk.sebo_ref AND {$p}_sy.silindi = 0 AND {$p}_sy.iptal = 0
            JOIN sebo_yukleme_detaylari {$p}_sd ON {$p}_sd.belge_ref = {$p}_sk.sebo_ref AND {$p}_sd.paletfisi_ref > 0
            JOIN sebo_palet_bag {$p}_sb ON {$p}_sb.sebo_ref = {$p}_sd.paletfisi_ref AND ({$p}_sb.durum IS NULL OR {$p}_sb.durum NOT IN ('silindi', 'iptal'))
            JOIN loading_pallets $p ON $p.loading_record_id = {$p}_sb.loading_record_id
            WHERE {$p}_sk.loading_record_id = $ref.id";
    }
    return $k;
}

/**
 * "kolon IN (?,…)" parçası, parametreleri ve aynı sırayı koruyan ORDER BY parçası. Boş listede hiçbir satır gelmez.
 * @param list<int> $ids @return array{0:string,1:list<int>,2:string}
 */
function syk_in(array $ids, string $kolon): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return ['1 = 0', [], '1'];
    $sira = 'CASE ' . $kolon;
    foreach ($ids as $i => $id) $sira .= ' WHEN ' . $id . ' THEN ' . $i;   // kimlikler intval'lı; FIELD() yerine taşınabilir CASE
    return [$kolon . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids, $sira . ' END'];
}

/**
 * v763: Malzeme Çıkışı'nın çalıştığı kayıtlar: syk_palet_kayitlari() + SEBO'ya devredilmiş, bizde açılmış yüklemenin kendi (palet fişsiz) paletleri.
 * @return list<int>
 */
function syk_malzeme_kayitlari(PDO $pdo, int $rid): array
{
    $ids = syk_palet_kayitlari($pdo, $rid);
    if (in_array($rid, $ids, true) || syk_sebo_ref($pdo, $rid) === null) return $ids;
    $st = $pdo->prepare('SELECT 1 FROM loading_pallets WHERE loading_record_id = ? LIMIT 1');
    $st->execute([$rid]);
    return $st->fetchColumn() === false ? $ids : [...$ids, $rid];
}

/**
 * SEBO başlığının paletleri, record_view / print_loading / record_excel_template'in beklediği şekilde
 * (p.* + kasa_cinsi_adi/_kg + palet_tipi_adi/_kg + kasa_unit_dara/palet_unit_dara). Başlık değilse null.
 * Stok kartlı paletlerde kasa_cinsi_id / palet_tipi_id = -stok kartı id (yalnız ekran/çıktı içindir, hiçbir yere yazılmaz);
 * syk_tanimlar() bu sahte kimliklerin tanımlarını verir. Palet No = SEBO palet fişi belge no.
 * @return list<array<string,mixed>>|null
 */
function syk_baslik_paletleri(PDO $pdo, int $rid): ?array
{
    if (!syk_baslik_mi($pdo, $rid)) return null;
    $pallets = syk_kayit_paletleri($pdo, syk_palet_kayitlari($pdo, $rid));
    $ref = syk_sebo_ref($pdo, $rid);
    return $ref === null ? $pallets : syk_kayitsiz_ekle($pdo, $ref, $pallets);
}

/**
 * v761: SEBO araç yüklemesinin bizde paleti olmayan satırları: palet fişsiz satır (paletfisi_ref = 0, müşteri / fason malı) ve bizde
 * kaydı açılmamış palet fişi satırı. Yazdır, Özet, Excel, Kalan Palet ve Malzeme Çıkışı ekrandaki tabloyla aynı paletleri göstersin diye
 * syk_kayit_paletleri() biçiminde döner. Yalnız okunur: id = -SEBO satır ref'i (loading_pallets'ta karşılığı yok), kayitsiz = 1.
 * Dara SEBO'daki haliyle kalır (elle yazılmış olabilir, yeniden hesaplanmaz); Palet No = palet fişi no, fişsizde satır no.
 * v763: bizde açılıp SEBO'ya yazılmış yüklemenin fişsiz satırı kendi paletimizle eşlenir (kasa adeti + brüt aynı): id = o palet, kayitsiz = 0; malzemesi görünür ve seçilebilir kalır.
 * @param list<int> $kayitli bizde paleti okunan kayıtlar @return list<array<string,mixed>> satır sırasıyla
 */
function syk_kayitsiz_paletler(PDO $pdo, int $ref, array $kayitli): array
{
    try {
        $st = $pdo->prepare('SELECT d.*, f.belge_no AS pf_belge_no, b.loading_record_id AS pf_kayit FROM sebo_yukleme_detaylari d
            JOIN sebo_yukleme_fisleri y ON y.sebo_ref = d.belge_ref AND y.silindi = 0 AND y.iptal = 0
            LEFT JOIN sebo_palet_fisleri f ON f.sebo_ref = d.paletfisi_ref
            LEFT JOIN sebo_palet_bag b ON b.sebo_ref = d.paletfisi_ref
            WHERE d.belge_ref = ? ORDER BY d.satir_no, d.sebo_ref');
        $st->execute([$ref]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
    $var = array_flip($kayitli);
    $rows = array_values(array_filter($rows, static fn(array $r): bool => (int)$r['paletfisi_ref'] <= 0 || !isset($var[(int)$r['pf_kayit']])));
    if (!$rows) return [];
    if (!function_exists('sebo_palet_kart_cozum')) require_once __DIR__ . '/sebo_yukleme_core.php';
    $kart = sebo_palet_kart_cozum($pdo, $rows, [['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['palet', 'palet_ref']]);
    $ad = static function (string $tur, mixed $r) use ($kart): string {
        $k = (int)$r > 0 ? ($kart[$tur][(string)(int)$r] ?? null) : null;
        if ($k === null) return (int)$r > 0 ? '#' . (int)$r : '';
        return (string)($k['eslesen'] ?? '') !== '' ? (string)$k['eslesen'] : ((string)$k['ad'] !== '' ? (string)$k['ad'] : (string)$k['kod']);
    };
    // Sözde tanım kimliği: eşlenmiş stok kartında -kart id (fişli paletlerle aynı satırda toplanır), eşlenmemişte çakışmayan ayrı bir numara
    $kimlik = static function (string $tur, mixed $r, int $taban) use ($kart): ?int {
        if ((int)$r <= 0) return null;
        $k = $kart[$tur][(string)(int)$r] ?? null;
        return $k !== null && $k['yerel_tablo'] === 'stok_kartlar' && (int)$k['yerel_id'] > 0 ? -(int)$k['yerel_id'] : -($taban + (int)$r);
    };
    $st = $pdo->prepare('SELECT p.id, p.loading_record_id, p.kasa_adeti, p.brut_kg, p.depo FROM loading_pallets p JOIN `' . SYK_TABLO . '` s ON s.loading_record_id = p.loading_record_id WHERE s.sebo_ref = ? ORDER BY p.sira_no, p.id');
    $st->execute([$ref]);
    $kendi = $st->fetchAll(PDO::FETCH_ASSOC);
    $o = [];
    $sayilan = [];
    foreach ($rows as $r) {
        $pf = (int)$r['paletfisi_ref'];
        $no = (int)$r['satir_no'];
        // Aynı satır no = aynı palet (karma palet): palet tipi bir kez sayılır
        $ilk = !isset($sayilan[$no]);
        $sayilan[$no] = true;
        $es = null;
        if ($pf <= 0) foreach ($kendi as $i => $k) {
            if ((int)$k['kasa_adeti'] === (int)round((float)$r['adet']) && abs((float)$k['brut_kg'] - (float)$r['darali']) < 0.005) { $es = $k; unset($kendi[$i]); break; }
        }
        $o[] = [
            'id' => $es ? (int)$es['id'] : -(int)$r['sebo_ref'], 'loading_record_id' => $es ? (int)$es['loading_record_id'] : 0, 'kayitsiz' => $es ? 0 : 1, 'sebo_satir' => 1, 'fissiz' => $pf > 0 ? 0 : 1, 'satir_no' => $no,
            'palet_no' => $pf > 0 && (int)$r['pf_belge_no'] > 0 ? (string)(int)$r['pf_belge_no'] : (string)$no, 'sira_no' => $no,
            'kasa_adeti' => (int)round((float)$r['adet']), 'size' => '', 'depo' => $es ? (string)$es['depo'] : '', 'islendi' => 0,
            'brut_kg' => (float)$r['darali'], 'dara_kg' => (float)$r['dara'], 'net_kg' => (float)$r['safi'],
            'urun_cinsi' => $ad('stok', $r['stok_ref']), 'urun_cesidi' => '', 'kasa_stok_id' => null, 'palet_stok_id' => null,
            'kasa_cinsi_id' => $kimlik('ambalaj', $r['ambalaj_ref'], 1000000000), 'kasa_cinsi_adi' => $ad('ambalaj', $r['ambalaj_ref']),
            'kasa_cinsi_kg' => (float)$r['amb_dara'], 'kasa_unit_dara' => (float)$r['amb_dara'],
            'palet_tipi_id' => $ilk ? $kimlik('palet', $r['palet_ref'], 1500000000) : null, 'palet_tipi_adi' => $ad('palet', $r['palet_ref']),
            'palet_tipi_kg' => (float)$r['plt_dara'], 'palet_unit_dara' => $ilk ? (float)$r['plt_dara'] : 0.0,
        ];
    }
    return $o;
}

/**
 * v761: Kalan Palet Hesapla için yüklemedeki palet sayısı ve brüt toplam (ekrandaki tabloyla aynı; bizde paleti olmayan SEBO satırları dahil).
 * $kasa verilirse yalnız kasa adedi bu olan, brütü girilmiş paletler.
 * @return array{cnt:int,total_kg:float}
 */
function syk_palet_brut(PDO $pdo, int $rid, ?int $kasa = null): array
{
    $ids = syk_palet_kayitlari($pdo, $rid);
    [$w, $par] = syk_in($ids, 'loading_record_id');
    if ($kasa !== null) { $w .= ' AND kasa_adeti = ? AND brut_kg > 0'; $par[] = $kasa; }
    $st = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(brut_kg), 0) AS total_kg FROM loading_pallets WHERE $w");
    $st->execute($par);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $ref = syk_sebo_ref($pdo, $rid);
    $ek = $ref === null ? [] : array_filter(syk_kayitsiz_paletler($pdo, $ref, $ids),
        static fn(array $p): bool => $kasa === null || ((int)$p['kasa_adeti'] === $kasa && (float)$p['brut_kg'] > 0));
    return ['cnt' => (int)$r['cnt'] + count($ek), 'total_kg' => (float)$r['total_kg'] + (float)array_sum(array_column($ek, 'brut_kg'))];
}

/** v761: syk_kayitsiz_paletler() satırlarını fişli paletlerin arasına SEBO satır sırasıyla koyar. */
function syk_kayitsiz_ekle(PDO $pdo, int $ref, array $pallets): array
{
    $ek = syk_kayitsiz_paletler($pdo, $ref, array_map(static fn(array $p): int => (int)$p['loading_record_id'], $pallets));
    if (!$ek) return $pallets;
    $sira = [];   // kayıt → SEBO'daki ilk satır no
    $st = $pdo->prepare('SELECT b.loading_record_id AS k, MIN(d.satir_no) AS n FROM sebo_yukleme_detaylari d JOIN sebo_palet_bag b ON b.sebo_ref = d.paletfisi_ref
        WHERE d.belge_ref = ? AND d.paletfisi_ref > 0 GROUP BY b.loading_record_id');
    $st->execute([$ref]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $sira[(int)$x['k']] = (int)$x['n'];
    $no = static fn(array $p): int => !empty($p['sebo_satir']) ? (int)$p['satir_no'] : ($sira[(int)$p['loading_record_id']] ?? 0);
    $hepsi = [...$pallets, ...$ek];
    usort($hepsi, static fn(array $x, array $y): int => $no($x) <=> $no($y));   // kararlı sıralama: aynı kaydın paletleri yan yana kalır
    return $hepsi;
}

/**
 * v691: Görünüm / yazdır / Excel için SEBO paletleri — başlıkta bağlı palet fişlerinin, SEBO palet fişi kaydında kendisinin
 * (kasa / palet adı ve birim darası stok kartından, Palet No = belge no). SEBO'ya bağlı değilse null (eski okuma).
 * @return list<array<string,mixed>>|null
 */
function syk_form_paletleri(PDO $pdo, int $rid): ?array
{
    $b = syk_baslik_paletleri($pdo, $rid);
    if ($b !== null) return $b;
    try {
        $st = $pdo->prepare('SELECT 1 FROM sebo_palet_bag WHERE loading_record_id = ? LIMIT 1');
        $st->execute([$rid]);
        if ($st->fetchColumn() === false) return null;
    } catch (PDOException $e) {
        return null;
    }
    return syk_kayit_paletleri($pdo, [$rid]);
}

/**
 * Paletlerin ek malzemeleri, tek sorguda (palet başına ayrı sorgu yerine). Her palet kimliği için liste döner; malzemesi yoksa [].
 * $adli: malzeme tanımının adı/türü/birimi de gelir ve tanımı silinmiş satır listelenmez (Kayıt Görünümü); yoksa ham satırlar (form).
 * @param list<int> $paletIdler @return array<int,list<array<string,mixed>>>
 */
function syk_palet_malzemeleri(PDO $pdo, array $paletIdler, bool $adli): array
{
    $paletIdler = array_values(array_unique(array_map('intval', $paletIdler)));
    $o = array_fill_keys($paletIdler, []);
    $sec = $adli
        ? 'pm.*, m.id AS def_id, m.name AS material_name, m.type AS material_type, m.unit_dara_kg AS material_unit
            FROM pallet_materials pm JOIN material_definitions m ON m.id = pm.material_id'
        : 'pm.* FROM pallet_materials pm';
    foreach (array_chunk($paletIdler, 500) as $parca) {
        $st = $pdo->prepare("SELECT $sec WHERE pm.loading_pallet_id IN (" . implode(',', array_fill(0, count($parca), '?')) . ') ORDER BY pm.loading_pallet_id, pm.id');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) $o[(int)$m['loading_pallet_id']][] = $m;
    }
    return $o;
}

/**
 * v691: verilen kayıtların (sırası korunur) paletleri, syk_baslik_paletleri() ile aynı biçimde.
 * Başlıkta bağlı palet fişleri, SEBO palet fişi kaydında kaydın kendisi (config/yp_sebo_form.php).
 * @param list<int> $ids @return list<array<string,mixed>>
 */
function syk_kayit_paletleri(PDO $pdo, array $ids): array
{
    [$w, $par, $sira] = syk_in($ids, 'p.loading_record_id');
    $st = $pdo->prepare("SELECT p.*, kc.name AS kasa_cinsi_adi, kc.unit_dara_kg AS kasa_cinsi_kg,
            pt.name AS palet_tipi_adi, pt.unit_dara_kg AS palet_tipi_kg
        FROM loading_pallets p
        LEFT JOIN material_definitions kc ON kc.id = p.kasa_cinsi_id
        LEFT JOIN material_definitions pt ON pt.id = p.palet_tipi_id
        WHERE $w ORDER BY $sira, p.sira_no, p.id");
    $st->execute($par);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];

    // Palet No = SEBO palet fişi belge no
    $no = [];
    try {
        [$w2, $par2] = syk_in($ids, 'b.loading_record_id');
        $st = $pdo->prepare("SELECT b.loading_record_id, f.belge_no FROM sebo_palet_bag b LEFT JOIN sebo_palet_fisleri f ON f.sebo_ref = b.sebo_ref WHERE $w2");
        $st->execute($par2);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
            if ($x['belge_no'] !== null && $x['belge_no'] !== '') $no[(int)$x['loading_record_id']] = (string)(int)$x['belge_no'];
        }
    } catch (PDOException $e) { /* belge no okunamazsa bizdeki palet no kalır */ }

    // Kasa / palet adı ve birim darası stok kartından (eski tanım varsa o kalır)
    $adli = $rows;
    if (!function_exists('palet_fisleri_satir_adlari')) require_once __DIR__ . '/palet_fisleri_core.php';
    if (!function_exists('stok_hazir')) require_once __DIR__ . '/stok_core.php';            // ad/dara okuması stok çekirdeğini ister
    if (!function_exists('stok_ek_hazir') && is_file(__DIR__ . '/stok_ek_sema.php')) require_once __DIR__ . '/stok_ek_sema.php';
    try { $adli = palet_fisleri_satir_adlari($pdo, $rows); } catch (Throwable $e) { /* ad çözülemezse boş kalır */ }

    foreach ($rows as $i => &$p) {
        $a = $adli[$i] ?? $p;
        if (isset($no[(int)$p['loading_record_id']])) $p['palet_no'] = $no[(int)$p['loading_record_id']];
        $ks = (int)($p['kasa_stok_id'] ?? 0);
        if (empty($p['kasa_cinsi_id']) && $ks > 0) {
            $p['kasa_cinsi_id'] = -$ks;
            $p['kasa_cinsi_adi'] = (string)($a['kasa_adi'] ?? '');
            $p['kasa_cinsi_kg'] = (float)($a['kasa_birim'] ?? 0);
        }
        $ps = (int)($p['palet_stok_id'] ?? 0);
        if (empty($p['palet_tipi_id']) && $ps > 0) {
            $p['palet_tipi_id'] = -$ps;
            $p['palet_tipi_adi'] = (string)($a['palet_adi'] ?? '');
            $p['palet_tipi_kg'] = (float)($a['palet_birim'] ?? 0);
        }
        $p['kasa_unit_dara'] = $p['kasa_cinsi_kg'];
        $p['palet_unit_dara'] = $p['palet_tipi_kg'];
    }
    unset($p);
    return $rows;
}

/**
 * Yükleme satırı ↔ bizdeki palet karşılaştırması (ysg_yerel_paletler) için paletler: syk_kayit_paletleri() ile AYNI değerler,
 * yalnız gereken alanlar (id, kasa_adeti, brut/dara/net_kg, urun_cinsi, kasa_cinsi_adi, palet_tipi_adi). Sırasızdır.
 * Liste binlerce palet okur; tüm kolonlar, belge no, birim dara ve kayıt sırası burada kullanılmaz.
 * @param list<int> $ids @return list<array<string,mixed>>
 */
function syk_karsilastirma_paletleri(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    try {
        $st = $pdo->prepare('SELECT id, kasa_adeti, brut_kg, dara_kg, net_kg, urun_cinsi, kasa_cinsi_id, palet_tipi_id, kasa_stok_id, palet_stok_id
            FROM loading_pallets WHERE loading_record_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return syk_kayit_paletleri($pdo, $ids);   // stok kartı kolonları henüz eklenmemiş kurulum: eski okuma
    }
    if (!function_exists('palet_fisleri_stok_adlari')) require_once __DIR__ . '/palet_fisleri_core.php';
    if (!function_exists('stok_hazir')) require_once __DIR__ . '/stok_core.php';
    if (!function_exists('stok_ek_hazir') && is_file(__DIR__ . '/stok_ek_sema.php')) require_once __DIR__ . '/stok_ek_sema.php';
    // Eski tanım varsa adı tanımdan, yoksa stok kartından (syk_kayit_paletleri ile aynı öncelik)
    $stokId = $tanimId = [];
    foreach ($rows as $p) foreach ([['kasa_cinsi_id', 'kasa_stok_id'], ['palet_tipi_id', 'palet_stok_id']] as [$t, $s]) {
        if (!empty($p[$t])) $tanimId[(int)$p[$t]] = true;
        elseif ((int)($p[$s] ?? 0) > 0) $stokId[(int)$p[$s]] = true;
    }
    $tanim = [];
    foreach (array_chunk(array_keys($tanimId), 500) as $parca) {
        $st = $pdo->prepare('SELECT id, name FROM material_definitions WHERE id IN (' . implode(',', array_fill(0, count($parca), '?')) . ')');
        $st->execute($parca);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) $tanim[(int)$m['id']] = $m['name'];
    }
    $stok = palet_fisleri_stok_adlari($pdo, array_keys($stokId));
    foreach ($rows as &$p) foreach ([['kasa_cinsi_adi', 'kasa_cinsi_id', 'kasa_stok_id'], ['palet_tipi_adi', 'palet_tipi_id', 'palet_stok_id']] as [$ad, $t, $s]) {
        if (!empty($p[$t])) $p[$ad] = $tanim[(int)$p[$t]] ?? null;
        else $p[$ad] = (int)($p[$s] ?? 0) > 0 ? ($stok[(int)$p[$s]]['name'] ?? '') : null;
    }
    unset($p);
    return $rows;
}

/**
 * syk_baslik_paletleri()'nin sahte (eksi) kasa/palet kimlikleri için tanımlar — $defs_by_id'ye += ile eklenir,
 * böylece stok çıkışları / dara dağılımı eski hesapla aynen çıkar.
 * @return array<int,array{id:int,type:string,name:string,unit_dara_kg:float}>
 */
function syk_tanimlar(array $pallets): array
{
    $o = [];
    foreach ($pallets as $p) {
        foreach ([['kasa_cinsi_id', 'kasa_cinsi', 'kasa_cinsi_adi', 'kasa_cinsi_kg'], ['palet_tipi_id', 'palet_tipi', 'palet_tipi_adi', 'palet_tipi_kg']] as [$kol, $tip, $ad, $kg]) {
            $id = (int)($p[$kol] ?? 0);
            if ($id >= 0 || isset($o[$id])) continue;
            $o[$id] = ['id' => $id, 'type' => $tip, 'name' => (string)($p[$ad] ?? ''), 'unit_dara_kg' => (float)($p[$kg] ?? 0)];
        }
    }
    return $o;
}

/** record_totals() ile aynı anahtarlar, palet listesinden. */
function syk_toplamlar(array $pallets): array
{
    $t = ['palet_count' => count($pallets), 'toplam_kasa' => 0, 'toplam_brut' => 0.0, 'toplam_dara' => 0.0, 'toplam_net' => 0.0];
    foreach ($pallets as $p) {
        $t['toplam_kasa'] += (int)($p['kasa_adeti'] ?? 0);
        $t['toplam_brut'] += (float)($p['brut_kg'] ?? 0);
        $t['toplam_dara'] += (float)($p['dara_kg'] ?? 0);
        $t['toplam_net']  += (float)($p['net_kg'] ?? 0);
    }
    return $t;
}

/** Liste/sayım sorgularından başlık kayıtlarını çıkaran parça (bağ tablosu yoksa boş). */
function syk_haric_sql(PDO $pdo, string $alias): string
{
    // v693: bizde açılan araç yükleme fişi başlıkları da (kendi paleti yok, fişleri bağlıdır) aynı nedenle dışarıda kalır.
    return (syk_hazir($pdo) ? " AND NOT EXISTS (SELECT 1 FROM `" . SYK_TABLO . "` _syk WHERE _syk.loading_record_id = $alias.id)" : '')
        . yy_haric_sql($pdo, $alias);
}

/** v693: Kayıt paletleri bağlı palet fişlerinden okunan bir başlık mı? (SEBO araç yüklemesi ya da bizde açılan araç yükleme fişi) */
function syk_baslik_mi(PDO $pdo, int $rid): bool
{
    return syk_sebo_ref($pdo, $rid) !== null || yy_baslik_mi($pdo, $rid);
}

