<?php
// Palet Fişleri — yönetim tablosu. Sayfa: muhasebe.palet_fisleri.read; işlemler: .create (ekle + çoğalt) / .edit (düzelt) / .delete (sil) — varsayılan kapalı, yönetici her zaman.
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/calc.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';
require_once __DIR__ . '/config/stok_core.php';        // v612: ürün / palet / kasa önerileri stok kartlarından (yalnız OKUR)
require_once __DIR__ . '/config/palet_fisleri_core.php';
require_once __DIR__ . '/config/hizli_kart.php';       // v612: Ekle/Düzelt penceresinde "⚡ Hızlı ekle" (cari + stok)
require_once __DIR__ . '/config/hizli_kart_ui.php';
require_once __DIR__ . '/config/xlsx_export.php';
require_once __DIR__ . '/config/kullanici_tercih.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';    // v705: SEBO'ya bağlı fişte Düzelt / Sil SEBO'ya da yazılır (sebo_palet_duzelt_kuyruk.php)
require_once __DIR__ . '/config/yerel_yukleme.php';     // v693: araç yüklemesine alınmış fiş silinmez
$auth_user = require_login();
if (!muhasebe_sayfa_can('palet_fisleri')) { forbidden(); }

$pdo = db();
// Şema yalnız migrate.php › "Palet Fişleri" kartından kurulur; sayfa kolon EKLEMEZ, yalnız var mı diye bakar.
$has_aciklama1 = palet_fisleri_kolon_var($pdo, 'aciklama1');
$has_aciklama2 = palet_fisleri_kolon_var($pdo, 'aciklama2');
$has_mustahsil = palet_fisleri_kolon_var($pdo, 'mustahsil_id') && palet_fisleri_kolon_var($pdo, 'mustahsil_ad');
$cari_var = cari_hazir($pdo);
$mustahsil_aktif = $has_mustahsil && $cari_var;
// v612: palet / kasa = stok kartı (ambalaj tipi kodu palet / kasa). Stok ek şeması ya da loading_pallets.palet_stok_id/kasa_stok_id yoksa alanlar pasif.
$ambalaj_aktif = palet_fisleri_ambalaj_hazir($pdo);

/** v550: yazma işlemi kapısı (yönetici her zaman; aksi halde sayfa Gör + TÜM istenen işlem izinleri). Reddedilince 422 JSON (çağıran catch). */
function pf_yetki(string ...$eylemler): void {
    foreach ($eylemler as $e) if (!muhasebe_palet_can($e)) throw new RuntimeException('Bu işlem için yetkiniz yok.');
}

function pf_json(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function pf_require_note_columns(): void {
    global $has_aciklama1, $has_aciklama2;
    if (!$has_aciklama1 || !$has_aciklama2) throw new RuntimeException('Açıklama alanları için veritabanı güncellemesi gerekli: migrate.php › Palet Fişleri kartını çalıştırın.');
}

function pf_input_text(string $key, int $limit = 500): string {
    return mb_substr(tr_buyuk((string)($_POST[$key] ?? '')), 0, $limit, 'UTF-8');
}

/**
 * v612: palet / kasa stok kartı seçimi ($kod: palet | kasa). POST `<kod>_stok_id`.
 * @return array{dokun:bool,id:?int} dokun=false → kolon değişmez (alan pasif ya da eski/boş seçim aynen kaldı).
 * Kayıtlı yeni değer boşaltılırsa NULL yazılır. Eski palet_tipi_id / kasa_cinsi_id kolonlarına bu sayfa YAZMAZ.
 */
function pf_ambalaj_coz(PDO $pdo, string $kod, ?array $eski = null): array
{
    global $ambalaj_aktif;
    $id = (int)($_POST[$kod . '_stok_id'] ?? 0);
    $mevcut = $eski !== null ? (int)($eski[$kod . '_stok_id'] ?? 0) : 0;
    if (!$ambalaj_aktif) {
        if ($id > 0) throw new RuntimeException('Palet / kasa alanları için veritabanı güncellemesi gerekli: migrate.php › Palet Fişleri ve Stok — Ambalaj tipi kartlarını çalıştırın.');
        return ['dokun' => false, 'id' => null];
    }
    if ($id <= 0) return ['dokun' => $mevcut > 0, 'id' => null];
    $kart = palet_fisleri_ambalaj_kart($pdo, $id, $kod, $mevcut > 0 ? $mevcut : null);
    if ($kart === null) throw new RuntimeException($kod === 'palet' ? 'Palet stok kartı bulunamadı, pasif ya da ambalaj tipi Palet değil.' : 'Kasa ambalaj stok kartı bulunamadı, pasif ya da ambalaj tipi Kasa değil.');
    return ['dokun' => true, 'id' => $kart['id']];
}

/**
 * v613 (sahip kararı): ürün = stok kartı (aktif, tip urun) — listeden seçim ZORUNLU; kayda kartın adı (kanonik yazım) yazılır.
 * POST `urun` (ad) + `urun_stok_id` (varsa). Düzelt'te ürün değişmediyse ($eski) eski metin aynen kabul edilir (eski satırlar).
 */
function pf_urun_coz(PDO $pdo, ?string $eski = null): string
{
    $ad = pf_input_text('urun', 150);
    if ($ad === '') throw new RuntimeException('Ürün zorunludur.');
    if ($eski !== null && palet_fisleri_fold($eski) === palet_fisleri_fold($ad) && (int)($_POST['urun_stok_id'] ?? 0) <= 0) return $eski;
    if (!stok_hazir($pdo)) throw new RuntimeException('Ürün listesi stok kartlarından gelir; Stok şeması kurulu değil (yönetici: migrate.php › Stok kartı).');
    $kart = palet_fisleri_urun_kart($pdo, (int)($_POST['urun_stok_id'] ?? 0), $ad);
    if ($kart === null) throw new RuntimeException('Ürün: “' . $ad . '” stok kartlarında tanımlı (aktif, tipi Ürün) değil. Listeden seçin ya da “⚡ Hızlı ekle” ile stok kartı açın.');
    return mb_substr($kart['name'], 0, 150, 'UTF-8');
}

/** Müstahsil (cari kartı) doğrula: [id, ünvan] ya da [null, null]. */
function pf_mustahsil_coz(PDO $pdo): array
{
    global $has_mustahsil, $cari_var;
    $id = (int)($_POST['mustahsil_id'] ?? 0);
    if ($id <= 0) return [null, null];
    if (!$has_mustahsil) throw new RuntimeException('Müstahsil alanı için veritabanı güncellemesi gerekli: migrate.php › Palet Fişleri kartını çalıştırın.');
    if (!$cari_var) throw new RuntimeException('Cari İşlemler şeması kurulu değil; müstahsil seçilemez.');
    $st = $pdo->prepare('SELECT unvan FROM cari_kartlar WHERE id = ? AND aktif = 1');
    $st->execute([$id]);
    $unvan = $st->fetchColumn();
    if ($unvan === false) throw new RuntimeException('Müstahsil cari kartı bulunamadı ya da pasif.');
    return [$id, (string)$unvan];
}

function pf_valid_date(string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

/**
 * Son işlem bilgisi (Eklendi / Çoğaltıldı / Düzeltildi + zaman + kullanıcı) audit_log'tan okunur; şema değişmez.
 * Bu sayfadan hiç işlem görmemiş paletlerde (ör. Yükleme Planı'ndan gelenler) boş kalır; SEBO'dan gelenleri pf_islem_sebo doldurur.
 * audit_log / users okunamazsa sütunlar boş döner, liste yine çalışır.
 * @return array{0:string,1:string} [SELECT parçası, JOIN parçası]
 */
function pf_islem_sql(PDO $pdo): array {
    static $hazir = null;
    if ($hazir === null) {
        try { $pdo->query('SELECT 1 FROM audit_log LIMIT 0'); $pdo->query('SELECT 1 FROM users LIMIT 0'); $hazir = true; }
        catch (Throwable $e) { $hazir = false; }
    }
    if (!$hazir) return ["NULL AS islem_kod, 0 AS islem_kopya, NULL AS islem_zaman, '' AS islem_kullanici", ''];
    return [
        "al.action AS islem_kod, (al.new_values LIKE '%\"duplicate_of\"%') AS islem_kopya, al.created_at AS islem_zaman, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS islem_kullanici",
        "LEFT JOIN audit_log al ON al.id = (SELECT MAX(a2.id) FROM audit_log a2 WHERE a2.module = 'palet_fisleri' AND a2.record_id = p.id AND a2.action IN ('create', 'update'))
         LEFT JOIN users u ON u.id = al.user_id",
    ];
}

/**
 * B-28: Liste satırları için son işlem bilgisini tek batch sorguyla doldurur (satır başı correlated subquery yerine).
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
function pf_islem_batch(PDO $pdo, array $rows): array {
    if ($rows === []) return $rows;
    $ids = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['id'], $rows)));
    $map = [];
    try {
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare(
                "SELECT al.record_id, al.action AS islem_kod,
                        (al.new_values LIKE '%\"duplicate_of\"%') AS islem_kopya,
                        al.created_at AS islem_zaman,
                        COALESCE(NULLIF(u.display_name, ''), u.username, '') AS islem_kullanici
                 FROM audit_log al
                 INNER JOIN (
                     SELECT record_id, MAX(id) AS max_id
                     FROM audit_log
                     WHERE module = 'palet_fisleri' AND action IN ('create', 'update') AND record_id IN ($ph)
                     GROUP BY record_id
                 ) mx ON mx.max_id = al.id
                 LEFT JOIN users u ON u.id = al.user_id"
            );
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $map[(int)$a['record_id']] = $a;
            }
        }
    } catch (Throwable $e) {
        // audit_log / users okunamazsa sütunlar boş döner, liste yine çalışır
    }
    foreach ($rows as &$r) {
        $a = $map[(int)$r['id']] ?? null;
        $r['islem_kod']       = $a['islem_kod'] ?? null;
        $r['islem_kopya']     = (int)($a['islem_kopya'] ?? 0);
        $r['islem_zaman']     = $a['islem_zaman'] ?? null;
        $r['islem_kullanici'] = (string)($a['islem_kullanici'] ?? '');
    }
    unset($r);
    return pf_islem_sebo($pdo, $rows);
}

/**
 * SEBO'dan gelen paletlerde son işlem bilgisi SEBO'nun kendi kaydından okunur (IHRACATPALET USER_ACT / USER_TIME / USER_NAME,
 * aynası sebo_palet_fisleri). Eşleyici bu satırları kullanıcı oturumu olmadan yazdığı için audit_log'ta sayfanın aradığı
 * create/update kaydı yoktur. Bizde daha yeni bir Ekle/Düzelt kaydı varsa o gösterilir. SEBO kullanıcısı bizde bir
 * kullanıcıya eşlenmişse onun adı, eşlenmemişse SEBO'daki kullanıcı adı yazılır. Tablolar yoksa satırlar değişmez.
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
function pf_islem_sebo(PDO $pdo, array $rows): array {
    if ($rows === []) return $rows;
    $ids = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['id'], $rows)));
    $map = [];
    try {
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare(
                "SELECT bs.loading_pallet_id, bs.amb_dara, f.sebo_ref, f.belge_no, f.plt_dara, f.yukleme_ref, f.trn_sube_ref,
                        f.user_act, f.user_time, f.user_name
                 FROM sebo_palet_bag_satir bs
                 INNER JOIN sebo_palet_fisleri f ON f.sebo_ref = bs.sebo_ref
                 WHERE bs.loading_pallet_id IN ($ph)"
            );
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) $map[(int)$a['loading_pallet_id']] = $a;
        }
    } catch (Throwable $e) {
        return $rows; // SEBO tabloları yok / okunamıyor: audit_log bilgisi kalır
    }
    foreach (sebo_py_durumlar($pdo, array_map(static fn(array $r): int => (int)$r['loading_record_id'], array_filter($rows, static fn(array $r): bool => !isset($map[(int)$r['id']])))) as $_rid => $_d) {   // v706
        foreach ($rows as &$r) {
            if ((int)$r['loading_record_id'] !== $_rid) continue;
            $r['sebo_belge_no'] = $_d['belge_no'];
            if ($_d['belge_no'] === null) $r['sebo_ek'] = $_d['ek'];
            $r['sebo_taslak'] = $_d['taslak'] && $_d['acan'] === (int)($GLOBALS['auth_user']['id'] ?? 0);   // başkasının henüz düzelttiği kopya bu ekrandan gönderilmez
        }
        unset($r);
    }
    if ($map === []) return $rows;
    $bekleyen = [];   // v705: SEBO'ya yazılmayı bekleyen düzeltmeler
    $silme = sebo_pdz_silme_durumlari($pdo, array_map(static fn(array $a): int => (int)$a['sebo_ref'], $map));   // v755: iptali beklenen fiş kırmızı kalır
    if (sebo_duzeltme_hazir($pdo)) {
        foreach (array_chunk(array_values(array_unique(array_map(static fn(array $a): int => (int)$a['sebo_ref'], $map))), 500) as $p) {
            foreach (sebo_duzeltme_acik_satirlar($pdo, SEBO_PDZ_MODUL, $p) as $x) $bekleyen[(int)$x['hedef_ref']] = true;
        }
    }
    $adlar = [];
    $kullanicilar = array_values(array_unique(array_filter(array_map(static fn(array $a): string => trim((string)$a['user_name']), $map), static fn(string $k): bool => $k !== '')));
    if ($kullanicilar) {
        try {
            $ph = implode(',', array_fill(0, count($kullanicilar), '?'));
            $st = $pdo->prepare(
                "SELECT e.sebo_anahtar, COALESCE(NULLIF(u.display_name, ''), u.username, '') AS ad
                 FROM sebo_esleme e INNER JOIN users u ON u.id = e.yerel_id
                 WHERE e.tur = 'kullanici' AND e.yerel_tablo = 'users' AND e.sebo_anahtar IN ($ph)"
            );
            $st->execute($kullanicilar);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) if ((string)$a['ad'] !== '') $adlar[(string)$a['sebo_anahtar']] = (string)$a['ad'];
        } catch (Throwable $e) {
            // eşleme okunamazsa SEBO'daki kullanıcı adı yazılır
        }
    }
    // v674: T.Şube = SEBO şube kartının adı (eşleme gerekmez; kart yoksa SEBO numarası)
    $subeAd = [];
    $subeRefler = array_values(array_unique(array_filter(array_map(static fn(array $a): string => (string)(int)($a['trn_sube_ref'] ?? 0), $map), static fn(string $k): bool => $k !== '0')));
    if ($subeRefler) {
        try {
            $ph = implode(',', array_fill(0, count($subeRefler), '?'));
            $st = $pdo->prepare("SELECT sebo_anahtar, ad FROM sebo_kartlar WHERE tur = 'sube' AND sebo_anahtar IN ($ph)");
            $st->execute($subeRefler);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) if (trim((string)$a['ad']) !== '') $subeAd[(string)$a['sebo_anahtar']] = trim((string)$a['ad']);
        } catch (Throwable $e) {
            // kart tablosu okunamazsa SEBO numarası yazılır
        }
    }
    foreach ($rows as &$r) {
        $a = $map[(int)$r['id']] ?? null;
        if ($a === null) continue;
        $trn = (int)($a['trn_sube_ref'] ?? 0);
        $r['sebo_ref']      = (int)$a['sebo_ref'];
        $r['sebo_bekliyor'] = isset($bekleyen[(int)$a['sebo_ref']]);
        $r['silme']         = isset($silme[(int)$a['sebo_ref']]) ? 'iptal_bekliyor' : '';
        $r['sebo_belge_no'] = $a['belge_no'] === null ? null : (int)$a['belge_no'];
        $r['plt_dara']      = $a['plt_dara'] === null ? null : (float)$a['plt_dara'];
        $r['amb_dara']      = $a['amb_dara'] === null ? null : (float)$a['amb_dara'];
        $r['yukleme_ref']   = (int)($a['yukleme_ref'] ?? 0) ?: null;
        $r['trn_sube']      = $trn ? ($subeAd[(string)$trn] ?? (string)$trn) : '';
        $seboZaman = $a['user_time'] ?? null;
        $yerelZaman = $r['islem_zaman'] ?? null;
        // Bizde SEBO'dakinden yeni bir Ekle/Düzelt kaydı varsa o kalır
        if (!empty($r['islem_kod']) && $yerelZaman && (!$seboZaman || strtotime((string)$yerelZaman) > strtotime((string)$seboZaman))) continue;
        $act = trim((string)($a['user_act'] ?? ''));
        $kul = trim((string)($a['user_name'] ?? ''));
        $r['islem_kod']       = 'sebo';
        $r['islem_sebo']      = $act !== '' ? $act : 'SEBO';
        $r['islem_kopya']     = 0;
        $r['islem_zaman']     = $seboZaman;
        $r['islem_kullanici'] = $adlar[$kul] ?? $kul;
    }
    unset($r);
    return $rows;
}

function pf_get_row(int $id): array {
    [$islem_sel, $islem_join] = pf_islem_sql(db());
    // v612: palet/kasa adı SQL'de eski tanım tablosuyla birleştirilmez; palet_fisleri_satir_adlari() doldurur (yeni kolon → stok kartı, eski satır → ESKİ-TANIM okuması).
    $st = db()->prepare("SELECT p.*, r.id AS belge_no, r.parti_no, r.firma, r.urun, r.tarih, r.durum, r.locked_at, $islem_sel
                         FROM loading_pallets p
                         JOIN loading_records r ON r.id = p.loading_record_id
                         $islem_join
                         WHERE p.id = ? AND r.type = 'yukleme'");
    $st->execute([$id]);
    $row = $st->fetch();
    // v550: aktif depo kapsamı — başka depoya ait palet "bulunamadı" (save/delete/duplicate buna dayanır). Deposu boş kayıt görünür.
    if (!$row || !depot_visible_to_user((string)($row['depo'] ?? ''))) throw new RuntimeException('Palet fişi bulunamadı.');
    return pf_islem_sebo(db(), palet_fisleri_satir_adlari(db(), [$row]))[0];
}

/** Satırın bir sütunda GÖRÜNEN metni (aşağıdaki tablo hücreleriyle aynı; Bul bunun içinde arar). */
function pf_hucre_metni(array $r, string $kol): string {
    return match ($kol) {
        'belge_no' => pf_tam($r['sebo_belge_no'] ?? null) ?: 'bekliyor',
        'sebo_ref', 'yukleme_ref' => pf_tam($r[$kol] ?? null),
        'tarih' => pf_tr_tarih($r['tarih']),
        'plt_dara', 'amb_dara' => pf_sayi2($r[$kol] ?? null),
        'kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg' => number_format((float)$r[$kol], 0, ',', '.'),
        'islem' => pf_islem_adi($r),
        'islem_zaman' => pf_tr_tarih($r['islem_zaman'] ?? null, true),
        'kullanici' => (string)($r['islem_kullanici'] ?? ''),
        'sube' => (string)($r['depo'] ?? ''),
        default => (string)($r[$kol] ?? ''),
    };
}

/** İstemciye giden tek satır (liste hücreleri + Düzelt penceresi için ek alanlar). */
function pf_tr_tarih(?string $iso, bool $saat = false): string {
    $t = $iso ? strtotime($iso) : false;
    return $t ? date($saat ? 'd.m.Y H:i' : 'd.m.Y', $t) : '';
}
/** v674: SEBO alanlarının görünen değeri (bağsız satırda boş). */
function pf_sayi2(mixed $v): string { return $v === null || $v === '' ? '' : number_format((float)$v, 2, ',', '.'); }
function pf_tam(mixed $v): string { return $v === null || $v === '' || (int)$v === 0 ? '' : (string)(int)$v; }
/**
 * v685: Belge No = SEBO belge no. SEBO numarayı fiş yazılırken şube bazında verir (aynı şubede, transfer olmayan fişlerin
 * en büyük BELGE_NO'su + 1). Bizde yeni açılan fiş için bu numara yalnız TAHMİNDİR ve kayda yazılmaz; kesin numara
 * SEBO'dan ayna/eşleme ile geri gelir. Şube: aktif deponun birincil SEBO şube eşlemesi; hiç şube eşlemesi yoksa aynada
 * tek şube varsa o. SEBO Gönderim ayarı "tüm fişler" ise şubesiz en büyük numara. Bilinemiyorsa null (pencerede "bekliyor").
 */
function pf_belge_tahmini(PDO $pdo): ?int {
    try {
        // SEBO yazıcısıyla aynı kapsam (sebo_firebird_yazici: belge_max_sube / belge_max_tum; ayar SEBO Gönderim › belge_kapsam)
        $kapsam = 'sube';
        try {
            $k = $pdo->query("SELECT deger FROM sebo_gonderim_ayar WHERE anahtar = 'belge_kapsam'")->fetchColumn();
            if ($k === 'tum') $kapsam = 'tum';
        } catch (Throwable $e) {
            // ayar tablosu yok: varsayılan şube
        }
        if ($kapsam === 'tum') {
            $m = $pdo->query('SELECT MAX(belge_no) FROM sebo_palet_fisleri WHERE silindi = 0')->fetchColumn();
            return ($m === false || $m === null) ? null : (int)$m + 1;
        }
        $subeRef = null;
        $eslemeVar = false;
        try {
            $eslemeVar = (int)$pdo->query("SELECT COUNT(*) FROM sebo_esleme WHERE tur = 'sube' AND yerel_tablo = 'depolar' AND birincil = 1")->fetchColumn() > 0;
            $depo = trim((string)(active_depot() ?? ''));
            if ($eslemeVar && $depo !== '') {
                $st = $pdo->prepare("SELECT k.sebo_ref FROM depolar d
                                     JOIN sebo_esleme e ON e.tur = 'sube' AND e.yerel_tablo = 'depolar' AND e.birincil = 1 AND e.yerel_id = d.id
                                     JOIN sebo_kartlar k ON k.tur = e.tur AND k.sebo_anahtar = e.sebo_anahtar AND k.silindi = 0
                                     WHERE d.ad = ? AND k.sebo_ref IS NOT NULL ORDER BY k.sebo_ref LIMIT 1");
                $st->execute([$depo]);
                $v = $st->fetchColumn();
                if ($v !== false && $v !== null) $subeRef = (int)$v;
            }
        } catch (Throwable $e) {
            $eslemeVar = false;   // eşleme okunamadı: aynadaki tek şubeye düşülür
        }
        if ($subeRef === null) {
            if ($eslemeVar) return null;   // şube eşlemesi kurulu ama bu depo eşlenmemiş: tahmin yok
            $subeler = $pdo->query('SELECT DISTINCT sube_ref FROM sebo_palet_fisleri WHERE trn_sube_ref IS NULL AND silindi = 0 AND sube_ref IS NOT NULL LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
            if (count($subeler) !== 1) return null;
            $subeRef = (int)$subeler[0];
        }
        $st = $pdo->prepare('SELECT MAX(belge_no) FROM sebo_palet_fisleri WHERE sube_ref = ? AND trn_sube_ref IS NULL AND silindi = 0');
        $st->execute([$subeRef]);
        $m = $st->fetchColumn();
        return ($m === false || $m === null) ? null : (int)$m + 1;
    } catch (Throwable $e) {
        return null;   // SEBO tabloları yok / okunamıyor
    }
}
/** v685: pencerede yeni fişin Belge No yazısı. */
function pf_belge_etiket(PDO $pdo): string {
    $n = pf_belge_tahmini($pdo);
    return $n === null ? 'bekliyor' : 'tahmini ' . $n;
}
function pf_islem_adi(array $y): string {
    $silme = (string)($y['silme'] ?? '');   // v755
    if ($silme === 'iptal') return 'İptal';
    if ($silme === 'sil_bekliyor') return "İptal · Siliniyor";
    if ($silme === 'iptal_bekliyor') return trim(pf_islem_kisa($y) . " · İptal ediliyor", ' ·');
    return pf_islem_kisa($y) . (!empty($y['sebo_ek']) ? ' · ' . $y['sebo_ek'] : (!empty($y['sebo_bekliyor']) ? " · Kaydediliyor" : ''));
}
function pf_islem_kisa(array $y): string {
    $kod = (string)($y['islem_kod'] ?? '');
    if ($kod === 'update') return 'Düzeltildi';
    if ($kod === 'create') return !empty($y['islem_kopya']) ? 'Çoğaltıldı' : 'Eklendi';
    if ($kod === 'sebo') return (string)($y['islem_sebo'] ?? 'SEBO');
    return '';
}
/**
 * v705: SEBO'ya bağlı fişte satırın içerik izi. Düzelt penceresi açıkken SEBO'da (ya da başka kullanıcıda) değişen fişin üstüne eski
 * değerler yazılmasın diye kaydederken karşılaştırılır. Bağsız fişte boş.
 */
function pf_iz(array $y): string {
    if (empty($y['sebo_ref'])) return '';
    return substr(sha1(json_encode([(string)$y['firma'], (string)$y['parti_no'], (string)$y['tarih'], (string)($y['urun_cinsi'] ?? $y['urun']), (int)$y['kasa_adeti'], round((float)$y['brut_kg'], 3),
        (int)($y['palet_stok_id'] ?? 0), (int)($y['kasa_stok_id'] ?? 0), (int)($y['mustahsil_id'] ?? 0), (string)($y['aciklama1'] ?? ''), (string)($y['aciklama2'] ?? '')], JSON_UNESCAPED_UNICODE)), 0, 12);
}
function pf_iz_denetle(array $old): void {
    $iz = (string)($_POST['iz'] ?? '');
    if ($iz !== '' && $iz !== pf_iz($old)) throw new RuntimeException('Bu fiş siz ekrandayken değişti (SEBO ya da başka kullanıcı). Sayfayı yenileyip yeniden deneyin.');
}
/** SEBO'ya bağlı fişte eşleştirici kilidi: kaydetme ile SEBO'dan gelen güncelleme aynı fişte üst üste binmesin. */
function pf_sebo_kilitle(PDO $pdo): void {
    if (!sebo_pe_kilit_al($pdo, 6)) throw new RuntimeException("SEBO verisi şu an işleniyor; birkaç saniye sonra yeniden deneyin.");
    register_shutdown_function(static fn() => sebo_pe_kilit_birak($pdo));
}
function pf_satir_json(array $y): array {
    return [
        'iz' => pf_iz($y), 'sebo_taslak' => !empty($y['sebo_taslak']) ? 1 : 0, 'silme' => (string)($y['silme'] ?? ''),
        'sube' => (string)($y['depo'] ?? ''), 'islem' => pf_islem_adi($y), 'islem_zaman' => pf_tr_tarih($y['islem_zaman'] ?? null, true), 'kullanici' => (string)($y['islem_kullanici'] ?? ''),
        'id' => (int)$y['id'], 'loading_record_id' => (int)$y['loading_record_id'], 'belge_no' => pf_tam($y['sebo_belge_no'] ?? null), 'parti_no' => (string)$y['parti_no'],
        'palet_stok_id' => (int)($y['palet_stok_id'] ?? 0), 'palet_adi' => (string)($y['palet_adi'] ?? ''), 'palet_birim' => (float)($y['palet_birim'] ?? 0), 'palet_eski' => (int)($y['palet_eski'] ?? 0),
        'firma' => (string)$y['firma'], 'urun' => (string)$y['urun'],
        'tarih' => (string)($y['tarih'] ?? ''), 'kasa_stok_id' => (int)($y['kasa_stok_id'] ?? 0), 'kasa_birim' => (float)($y['kasa_birim'] ?? 0), 'kasa_eski' => (int)($y['kasa_eski'] ?? 0), 'mustahsil_id' => (int)($y['mustahsil_id'] ?? 0),
        'kasa_adeti' => (int)$y['kasa_adeti'], 'brut_kg' => (float)$y['brut_kg'], 'dara_kg' => (float)$y['dara_kg'], 'net_kg' => (float)$y['net_kg'],
        'aciklama1' => (string)($y['aciklama1'] ?? ''), 'aciklama2' => (string)($y['aciklama2'] ?? ''), 'mustahsil_ad' => (string)($y['mustahsil_ad'] ?? ''), 'kasa_adi' => (string)($y['kasa_adi'] ?? ''),
        'kilit' => (!empty($y['locked_at']) || ($y['durum'] ?? '') === 'yuklendi') ? 1 : 0,
        'sebo_belge_no' => pf_tam($y['sebo_belge_no'] ?? null), 'sebo_ref' => pf_tam($y['sebo_ref'] ?? null), 'yukleme_ref' => pf_tam($y['yukleme_ref'] ?? null),
        'plt_dara' => $y['plt_dara'] ?? null, 'amb_dara' => $y['amb_dara'] ?? null, 'trn_sube' => (string)($y['trn_sube'] ?? ''),
    ];
}

/** Palet, SEBO'ya henüz yazılmamış yeni fişe mi ait? (aynı kullanıcının bu fişteki işlemleri sırayla çalışmalı) */
function pf_sebo_yazilmamis(PDO $pdo, int $id): bool {
    if ($id <= 0 || !sebo_py_hazir($pdo)) return false;
    $st = $pdo->prepare('SELECT loading_record_id FROM loading_pallets WHERE id = ?');
    $st->execute([$id]);
    return sebo_py_bekliyor(sebo_py_fis($pdo, (int)$st->fetchColumn()));
}

function pf_save_fields(int $id): void {
    pf_require_note_columns();
    $old = pf_get_row($id);
    if ((!empty($old['locked_at']) || ($old['durum'] ?? '') === 'yuklendi') && !can('records.unlock')) {
        throw new RuntimeException('Bu palet fişi kilitli. Değişiklik için records.unlock yetkisi gereklidir.');
    }
    $pdo = db();
    $firma = pf_input_text('firma', 150);
    $parti = pf_input_text('parti_no', 100);
    $adet = max(0, min(1000000, intval_safe($_POST['kasa_adeti'] ?? 0)));
    $brut = max(0, min(999999999, parse_decimal($_POST['brut_kg'] ?? 0)));
    $dara = max(0, min(999999999, parse_decimal($_POST['dara_kg'] ?? 0)));
    $net = round(max(0, $brut - $dara), 3);
    $aciklama1 = pf_input_text('aciklama1', 2000);
    $aciklama2 = pf_input_text('aciklama2', 2000);
    if ($firma === '') throw new RuntimeException('Firma boş bırakılamaz.');
    if ($dara > $brut) throw new RuntimeException('Dara, brüt ağırlıktan büyük olamaz.');
    // Düzelt penceresi (tam=1): tarih, ürün, palet, kasa ve müstahsil da güncellenir.
    $tam = !empty($_POST['tam']);
    $urun = $old['urun']; $tarih = $old['tarih']; $must_id = null; $must_ad = null; $must_dokun = false;
    $palet = ['dokun' => false, 'id' => null]; $kasa = ['dokun' => false, 'id' => null];
    if ($tam) {
        global $has_mustahsil;
        $tarih = pf_input_text('tarih', 10);
        if (!pf_valid_date($tarih)) throw new RuntimeException('Ürün ve geçerli tarih zorunludur.');
        $urun = pf_urun_coz($pdo, (string)$old['urun']);   // v613: stok kartı (tip urun); değişmeyen eski metin korunur
        // v612: palet / kasa = stok kartı (yeni kolonlar); eski palet_tipi_id / kasa_cinsi_id DEĞİŞMEZ.
        $palet = pf_ambalaj_coz($pdo, 'palet', $old);
        $kasa = pf_ambalaj_coz($pdo, 'kasa', $old);
        // Müstahsil yalnız alan etkinse (kolon + Cari kurulu) ve istemci bayrak gönderdiyse değişir — aksi halde mevcut değer KORUNUR.
        $must_dokun = $has_mustahsil && !empty($_POST['mustahsil_duzenle']);
        if ($must_dokun) [$must_id, $must_ad] = pf_mustahsil_coz($pdo);
    }
    $sebo = sebo_pdz_hedef($pdo, (int)$old['loading_record_id'], (int)($GLOBALS['auth_user']['id'] ?? 0));   // v705: null = yalnız bizde
    if ($sebo !== null) {
        pf_sebo_kilitle($pdo);
        $old = pf_get_row($id);
        pf_iz_denetle($old);
    }
    $sebo_once = $sebo !== null ? sebo_pd_yerel($pdo, $sebo) : null;   // SEBO'ya yalnız bu kaydetmede değişen alanlar gider
    $pdo->beginTransaction();
    try {
        if ($tam) {
            $pdo->prepare('UPDATE loading_records SET firma = ?, parti_no = ?, urun = ?, tarih = ? WHERE id = ?')
                ->execute([$firma, $parti, $urun, $tarih, (int)$old['loading_record_id']]);
            $ek_set = ''; $ek_par = [];
            if ($palet['dokun']) { $ek_set .= ', palet_stok_id = ?'; $ek_par[] = $palet['id']; }
            if ($kasa['dokun']) { $ek_set .= ', kasa_stok_id = ?'; $ek_par[] = $kasa['id']; }
            if ($must_dokun) { $ek_set .= ', mustahsil_id = ?, mustahsil_ad = ?'; array_push($ek_par, $must_id, $must_ad); }
            $pdo->prepare("UPDATE loading_pallets SET urun_cinsi = ?, kasa_adeti = ?, brut_kg = ?, dara_kg = ?, net_kg = ?, aciklama1 = ?, aciklama2 = ?$ek_set WHERE id = ?")
                ->execute([$urun, $adet, $brut, $dara, $net, $aciklama1, $aciklama2, ...$ek_par, $id]);
        } else {
            $pdo->prepare('UPDATE loading_records SET firma = ?, parti_no = ? WHERE id = ?')
                ->execute([$firma, $parti, (int)$old['loading_record_id']]);
            $sql = 'UPDATE loading_pallets SET kasa_adeti = ?, brut_kg = ?, dara_kg = ?, net_kg = ?, aciklama1 = ?, aciklama2 = ? WHERE id = ?';
            $pdo->prepare($sql)->execute([$adet, $brut, $dara, $net, $aciklama1, $aciklama2, $id]);
        }
        if ($sebo !== null) {
            // Karışık palette açıklama ve palet tipi fişindir (SEBO başlığı): hangi satırdan düzeltilirse düzeltilsin fişin tamamına yazılır.
            $rid = (int)$old['loading_record_id'];
            $pdo->prepare('UPDATE loading_pallets SET aciklama1 = ?, aciklama2 = ? WHERE loading_record_id = ?')->execute([$aciklama1, $aciklama2, $rid]);
            $stIlk = $pdo->prepare('SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_ref = ? ORDER BY sebo_detay_ref LIMIT 1');
            $stIlk->execute([$sebo]);
            $ilk = (int)$stIlk->fetchColumn();
            if ($ilk !== $id && $palet['dokun'] && $palet['id'] !== null) {
                $pdo->prepare('UPDATE loading_pallets SET palet_stok_id = CASE WHEN id = ? THEN ? ELSE NULL END WHERE id IN (?, ?)')->execute([$ilk, $palet['id'], $ilk, $id]);
            }
            // Karışık palette ürün satırındır; listede/pencerede fişin ilk ürünü yazar → ürün değişmediyse satırın kendi ürünü korunur.
            if (palet_fisleri_fold($urun) === palet_fisleri_fold((string)$old['urun'])) $pdo->prepare('UPDATE loading_pallets SET urun_cinsi = ? WHERE id = ?')->execute([$old['urun_cinsi'], $id]);
            elseif ($ilk !== $id) $pdo->prepare('UPDATE loading_records SET urun = ? WHERE id = ?')->execute([$old['urun'], $rid]);
            sebo_pdz_kaydet($pdo, $sebo, 'duzelt', (int)($GLOBALS['auth_user']['id'] ?? 0), $sebo_once);
        } elseif (sebo_py_bekliyor(sebo_py_fis($pdo, (int)$old['loading_record_id']))) {   // v706: SEBO'ya henüz yazılmamış yeni fiş, son hâliyle gider
            $_uid = (int)($GLOBALS['auth_user']['id'] ?? 0);
            if (sebo_py_acik($pdo)) sebo_py_gonder($pdo, (int)$old['loading_record_id'], $_uid); else sebo_py_vazgec($pdo, (int)$old['loading_record_id'], $_uid);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    sync_malzeme_kullanim((int)$old['loading_record_id']);
    audit_log_event('update', 'palet_fisleri', $id, $old, ['firma' => $firma, 'parti_no' => $parti, 'urun' => $urun, 'tarih' => $tarih, 'kasa_adeti' => $adet, 'brut_kg' => $brut, 'dara_kg' => $dara, 'net_kg' => $net, 'mustahsil_id' => $must_id]
        + ($palet['dokun'] ? ['palet_stok_id' => $palet['id']] : []) + ($kasa['dokun'] ? ['kasa_stok_id' => $kasa['id']] : []));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pf_action'])) {
    csrf_check($_POST['csrf'] ?? null);
    // Oturum kilidi kayıt bitene kadar tutulmaz; aynı kullanıcının diğer istekleri beklemez. İstisna: SEBO'ya henüz yazılmamış yeni fiş (v706) —
    // Güncelle sürerken pencere kapatılırsa gelen 'sebo_gonder' kaydın bitmesini beklemeli, yoksa kopyanın eski hâli SEBO'ya gider.
    if (!pf_sebo_yazilmamis($pdo, (int)($_POST['id'] ?? 0))) session_write_close();
    try {
        $action = (string)$_POST['pf_action'];
        if ($action === 'create') {
            pf_yetki('create');
            pf_require_note_columns();
            $firma = pf_input_text('firma', 150);
            $parti = pf_input_text('parti_no', 100);
            $urun = pf_input_text('urun', 150);
            $tarih = pf_input_text('tarih', 10);
            $adet = max(0, min(1000000, intval_safe($_POST['kasa_adeti'] ?? 0)));
            $brut = max(0, min(999999999, parse_decimal($_POST['brut_kg'] ?? 0)));
            $dara = max(0, min(999999999, parse_decimal($_POST['dara_kg'] ?? 0)));
            if ($dara > $brut) throw new RuntimeException('Dara, brüt ağırlıktan büyük olamaz.');
            $net = round(max(0, $brut - $dara), 3);
            $aciklama1 = pf_input_text('aciklama1', 2000);
            $aciklama2 = pf_input_text('aciklama2', 2000);
            [$must_id, $must_ad] = pf_mustahsil_coz($pdo);
            if ($firma === '' || $urun === '' || !pf_valid_date($tarih)) throw new RuntimeException('Müşteri, ürün ve geçerli tarih zorunludur.');
            $urun = pf_urun_coz($pdo);   // v613: ürün = stok kartı (tip urun), listeden seçim zorunlu
            // v612: palet / kasa = stok kartı (palet_stok_id / kasa_stok_id). Eski palet_tipi_id / kasa_cinsi_id YAZILMAZ (NULL kalır).
            $palet = pf_ambalaj_coz($pdo, 'palet');
            $kasa = pf_ambalaj_coz($pdo, 'kasa');
            $pdo->beginTransaction();
            try {
                $pdo->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', ?, ?, ?, ?)")
                    ->execute([$tarih, $firma, $parti, $urun]);
                $record_id = (int)$pdo->lastInsertId();
                $ek_kol = $has_mustahsil ? ', mustahsil_id, mustahsil_ad' : '';
                $ek_val = $has_mustahsil ? ', ?, ?' : '';
                $ek_par = $has_mustahsil ? [$must_id, $must_ad] : [];
                if ($ambalaj_aktif) { $ek_kol .= ', palet_stok_id, kasa_stok_id'; $ek_val .= ', ?, ?'; array_push($ek_par, $palet['id'], $kasa['id']); }
                $pdo->prepare("INSERT INTO loading_pallets
                    (loading_record_id, palet_no, kasa_adeti, size, brut_kg, dara_kg, net_kg, urun_cinsi, depo, sira_no, islendi, aciklama1, aciklama2$ek_kol)
                    VALUES (?, '', ?, '', ?, ?, ?, ?, ?, 0, 0, ?, ?$ek_val)")
                    ->execute([$record_id, $adet, $brut, $dara, $net, $urun, active_depot() ?? '', $aciklama1, $aciklama2, ...$ek_par]);
                $pallet_id = (int)$pdo->lastInsertId();
                if (sebo_py_acik($pdo)) sebo_py_gonder($pdo, $record_id, (int)($auth_user['id'] ?? 0));   // v706
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            sync_malzeme_kullanim($record_id);
            audit_log_event('create', 'palet_fisleri', $pallet_id, null, ['belge_no' => $record_id, 'firma' => $firma, 'parti_no' => $parti, 'brut_kg' => $brut, 'net_kg' => $net, 'mustahsil_id' => $must_id, 'palet_stok_id' => $palet['id'], 'kasa_stok_id' => $kasa['id']]);
            pf_json(['ok' => true, 'id' => $pallet_id, 'next_belge' => pf_belge_etiket($pdo), 'row' => pf_satir_json(pf_get_row($pallet_id))]);
        }
        if ($action === 'tercih_kaydet') {
            // Sütun genişliği/sırası: KULLANICI BAZINDA (kullanici_tercihleri). Tablo kurulu değilse istemci tarayıcıya düşer.
            $anahtar = (string)($_POST['anahtar'] ?? '');
            $deger = json_decode((string)($_POST['deger'] ?? ''), true);
            if (!kt_hazir($pdo)) pf_json(['ok' => true, 'sunucu' => false]);
            if (!kt_yaz($pdo, (int)($auth_user['id'] ?? 0), $anahtar, $deger)) throw new RuntimeException('Tercih kaydedilemedi.');
            pf_json(['ok' => true, 'sunucu' => true]);
        }

        if ($action === 'kalici_sil') {   // v755: ikinci Sil — SEBO'da iptal edilmiş fiş SEBO'dan da silinir
            pf_yetki('delete');
            $_rid = max(0, (int)($_POST['rid'] ?? 0));
            $_iptal = $_rid > 0 ? pf_iptal_satirlari($pdo, null, true, $_rid) : [];
            if (!$_iptal) throw new RuntimeException('İptal edilmiş palet fişi bulunamadı. Sayfayı yenileyin.');
            if ((!empty($_iptal[0]['locked_at']) || ($_iptal[0]['durum'] ?? '') === 'yuklendi') && !can('records.unlock')) throw new RuntimeException('Kilitli kayıtlar silinemez. Silmek için records.unlock yetkisi gereklidir.');
            $_seboUid = (int)($auth_user['id'] ?? 0);
            $_sebo = sebo_pdz_sil_hedef($pdo, $_rid, $_seboUid);
            if ($_sebo === null) throw new RuntimeException('Bu fişin iptali henüz tamamlanmadı. Sayfayı yenileyin.');
            pf_sebo_kilitle($pdo);
            $pdo->beginTransaction();
            try {
                sebo_pdz_sil_kaydet($pdo, $_sebo, $_seboUid);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            audit_log_event('delete', 'palet_fisleri', $_rid, ['loading_record_id' => $_rid, 'sebo_ref' => $_sebo], ['sebo_ref' => $_sebo, 'sebo_sil' => 1]);
            pf_json(['ok' => true, 'sebo_sil' => true]);
        }

        $id = max(0, (int)($_POST['id'] ?? 0));
        if ($id <= 0) throw new RuntimeException('Geçersiz palet fişi.');
        if ($action === 'save') {
            pf_yetki('edit');
            pf_save_fields($id);
            pf_json(['ok' => true, 'row' => pf_satir_json(pf_get_row($id))]);
        }
        if ($action === 'sebo_gonder') {   // v706: Çoğalt'ın açtığı pencere değiştirilmeden kapatıldı
            pf_yetki('create');
            $_rid = (int)pf_get_row($id)['loading_record_id'];
            $pdo->beginTransaction();
            try {
                $_pf = sebo_py_fis($pdo, $_rid);
                if (($_pf['durum'] ?? '') === SeboKayitDurumu::YEREL_TASLAK && (int)$_pf['created_by'] === (int)($auth_user['id'] ?? 0) && sebo_py_acik($pdo)) sebo_py_gonder($pdo, $_rid, (int)($auth_user['id'] ?? 0));
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            pf_json(['ok' => true, 'row' => pf_satir_json(pf_get_row($id))]);
        }
        if ($action === 'delete') {
            pf_yetki('delete');
            $old = pf_get_row($id);
            if ((!empty($old['locked_at']) || ($old['durum'] ?? '') === 'yuklendi') && !can('records.unlock')) throw new RuntimeException('Kilitli kayıtlar silinemez. Silmek için records.unlock yetkisi gereklidir.');
            $_yyu = yy_fis_yuklemesi($pdo, (int)$old['loading_record_id']);
            if ($_yyu !== null) throw new RuntimeException('Bu palet fişi #' . $_yyu . ' numaralı araç yükleme fişine alınmış. Silmeden önce o yüklemeden çıkarın.');
            $_seboUid = (int)($auth_user['id'] ?? 0);
            $_sebo = sebo_pdz_hedef($pdo, (int)$old['loading_record_id'], $_seboUid);
            if ($_sebo !== null) {   // v705: SEBO'ya bağlı fişte Sil = SEBO'da İptal; satırlar iptal SEBO'dan gelince kalkar, o ana dek listede gizlidir
                $stSay = $pdo->prepare('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?');
                $stSay->execute([(int)$old['loading_record_id']]);
                if ((int)$stSay->fetchColumn() !== 1) throw new RuntimeException('Bu fişte birden çok ürün satırı var; tek satır silinemez. Fişin tamamı SEBO programından iptal edilmeli.');
                pf_sebo_kilitle($pdo);
                pf_iz_denetle(pf_get_row($id));
                $pdo->beginTransaction();
                try {
                    sebo_pdz_kaydet($pdo, $_sebo, 'iptal', $_seboUid);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                audit_log_event('delete', 'palet_fisleri', $id, $old, ['sebo_ref' => $_sebo, 'sebo_iptal' => 1]);
                pf_json(['ok' => true, 'sebo_iptal' => true, 'islem' => pf_islem_adi(pf_get_row($id))]);
            }
            $pdo->beginTransaction();
            try {
                sebo_py_vazgec($pdo, (int)$old['loading_record_id'], $_seboUid);   // v706: SEBO'ya henüz yazılmamış yeni fiş
                $pdo->prepare('DELETE FROM pallet_materials WHERE loading_pallet_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM loading_pallets WHERE id = ?')->execute([$id]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            sync_malzeme_kullanim((int)$old['loading_record_id']);
            audit_log_event('delete', 'palet_fisleri', $id, $old, null);
            pf_json(['ok' => true]);
        }
        if ($action === 'duplicate') {
            pf_yetki('create');   // çoğaltma = yeni fiş
            pf_require_note_columns();
            $old = pf_get_row($id);
            if ((!empty($old['locked_at']) || ($old['durum'] ?? '') === 'yuklendi') && !can('records.unlock')) throw new RuntimeException('Kilitli kayıtlar kopyalanamaz. Kopyalamak için records.unlock yetkisi gereklidir.');
            $pdo->beginTransaction();
            try {
                $pdo->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', ?, ?, ?, ?)")
                    ->execute([$old['tarih'], $old['firma'], $old['parti_no'], $old['urun']]);
                $new_record_id = (int)$pdo->lastInsertId();
                $ek_kol = $has_mustahsil ? ', mustahsil_id, mustahsil_ad' : '';
                $ek_val = $has_mustahsil ? ', ?, ?' : '';
                $ek_par = $has_mustahsil ? [$old['mustahsil_id'] ?? null, $old['mustahsil_ad'] ?? null] : [];
                // Çoğalt = birebir kopya: kaynak satırın palet_tipi_id / kasa_cinsi_id değerleri aynen taşınır (yeni seçim yazılmaz); v612 kolonları da.
                if (palet_fisleri_kolon_var($pdo, 'palet_stok_id') && palet_fisleri_kolon_var($pdo, 'kasa_stok_id')) { $ek_kol .= ', palet_stok_id, kasa_stok_id'; $ek_val .= ', ?, ?'; array_push($ek_par, $old['palet_stok_id'] ?? null, $old['kasa_stok_id'] ?? null); }
                $pdo->prepare("INSERT INTO loading_pallets
                    (loading_record_id, palet_no, kasa_adeti, size, brut_kg, dara_kg, net_kg, kasa_cinsi_id, palet_tipi_id, urun_cinsi, depo, sira_no, islendi, aciklama1, aciklama2$ek_kol)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?$ek_val)")
                    ->execute([$new_record_id, $old['palet_no'], $old['kasa_adeti'], $old['size'], $old['brut_kg'], $old['dara_kg'], $old['net_kg'], $old['kasa_cinsi_id'], $old['palet_tipi_id'], $old['urun_cinsi'], $old['depo'], $old['aciklama1'] ?? '', $old['aciklama2'] ?? '', ...$ek_par]);
                $new_id = (int)$pdo->lastInsertId();
                require_once __DIR__ . '/config/yukleme_stok_kopru.php';
                if (yukleme_stok_sarf_kolon_var($pdo)) {
                    $pdo->prepare("INSERT INTO pallet_materials (loading_pallet_id, material_id, stok_kart_id, quantity, total_dara_kg)
                                   SELECT ?, material_id, stok_kart_id, quantity, total_dara_kg FROM pallet_materials WHERE loading_pallet_id = ?")
                        ->execute([$new_id, $id]);
                } else {
                    $pdo->prepare("INSERT INTO pallet_materials (loading_pallet_id, material_id, quantity, total_dara_kg)
                                   SELECT ?, material_id, quantity, total_dara_kg FROM pallet_materials WHERE loading_pallet_id = ?")
                        ->execute([$new_id, $id]);
                }
                if (sebo_py_acik($pdo)) sebo_py_gonder($pdo, $new_record_id, (int)($auth_user['id'] ?? 0), true);   // v706: açılan pencere kaydedilince / kapatılınca gider
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            sync_malzeme_kullanim($new_record_id);
            audit_log_event('create', 'palet_fisleri', $new_id, null, ['duplicate_of' => $id, 'belge_no' => $new_record_id]);
            pf_json(['ok' => true, 'id' => $new_id, 'next_belge' => pf_belge_etiket($pdo), 'row' => pf_satir_json(pf_get_row($new_id))]);
        }
        throw new RuntimeException('Geçersiz işlem.');
    } catch (Throwable $e) {
        pf_json(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

// B-28: Müstahsil (cari_kartlar) AJAX araması — 5000 satırlık başlangıç yükü yerine anlık LIMIT 25 arama
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['mustahsil_ara'])) {
    if (!$mustahsil_aktif) pf_json(['ok' => true, 'items' => []]);
    $q = mb_substr(trim((string)$_GET['mustahsil_ara']), 0, 100, 'UTF-8');
    if ($q === '') pf_json(['ok' => true, 'items' => []]);
    $qEsc = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $mp = [];
    $mLike = function_exists('tr_arama_like') ? tr_arama_like(['unvan'], $qEsc, $mp) : 'unvan LIKE ?';
    if (!function_exists('tr_arama_like')) $mp[] = '%' . $qEsc . '%';
    $st = $pdo->prepare("SELECT id, unvan FROM cari_kartlar WHERE aktif = 1 AND $mLike ORDER BY unvan LIMIT 25");
    $st->execute($mp);
    $items = array_map(static fn(array $x): array => ['id' => (int)$x['id'], 'name' => (string)$x['unvan']], $st->fetchAll(PDO::FETCH_ASSOC));
    pf_json(['ok' => true, 'items' => $items]);
}
// v612: Müşteri (cari, tip musteri/ikisi) AJAX araması — peşin liste sınırı (1000) aşıldığında istemci yazdıkça çeker.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['musteri_ara'])) {
    $q = mb_substr(trim((string)$_GET['musteri_ara']), 0, 100, 'UTF-8');
    pf_json(['ok' => true, 'items' => $q === '' ? [] : palet_fisleri_musteri_listesi($pdo, 25, $q)]);
}

// Canlı yenileme (?canli=<iz>, 5 sn'de bir) yalnız satırları ister ve pf_canli_yanit() içinde biter: form listeleri, "son 3" önerileri ve
// belge no tahmini ekranın ilk açılışında üretilir, bu istekte üretilmez. Satır sorgusu ve değişiklik izi aynıdır.
$pf_canli_istek = $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['canli']);
// ?tum=1 → listenin BÜTÜN sayfalardaki satırları (Yazdır); &parti=X → o partinin bütün satırları (alt toplamlar, parti penceresi). Yalnız okur.
$pf_tum = $_SERVER['REQUEST_METHOD'] === 'GET' && !$pf_canli_istek && isset($_GET['tum']);
$pf_parti = $pf_tum && is_string($_GET['parti'] ?? null) ? $_GET['parti'] : null;
if ($pf_tum && is_string($_GET['canli_depo'] ?? null) && $_GET['canli_depo'] !== (function_exists('active_depot') ? (string)active_depot() : '')) {
    pf_json(['ok' => false, 'error' => 'Depo başka sekmede değiştirildi; güncel listeyi görmek için sayfayı yenileyin.']);
}
if (!$pf_canli_istek && !$pf_tum) {
// v685 (sahip isteği): Parti No'da geçmiş parti listesi önerilmez (yeni fiş benzersiz açılır, kopya eskisini taşır).
$pf_fold = static function (string $s): string {
    static $map = ['İ'=>'i','I'=>'i','Ş'=>'s','Ğ'=>'g','Ü'=>'u','Ö'=>'o','Ç'=>'c','ı'=>'i','ş'=>'s','ğ'=>'g','ü'=>'u','ö'=>'o','ç'=>'c'];
    return strtolower(trim(strtr($s, $map)));
};
$pf_son3_sirala = static function (array $items, array $son3Names) use ($pf_fold): array {
    $byFold = [];
    foreach ($items as $it) {
        $n = trim((string)($it['name'] ?? ''));
        if ($n === '') continue;
        $byFold[$pf_fold($n)] = $it;
    }
    $seen = [];
    $ust = [];
    foreach ($son3Names as $v) {
        $v = trim((string)$v);
        if ($v === '') continue;
        $k = $pf_fold($v);
        if (isset($seen[$k]) || !isset($byFold[$k])) continue;
        $seen[$k] = true;
        $row = $byFold[$k];
        $row['recent'] = true;
        $ust[] = $row;
        if (count($ust) >= 3) break;
    }
    $kalan = [];
    foreach ($byFold as $k => $row) {
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $kalan[] = $row;
    }
    usort($kalan, static fn($a, $b) => strcmp($pf_fold((string)$a['name']), $pf_fold((string)$b['name'])));
    return array_merge($ust, $kalan);
};
$pf_son3_cek = static function (string $sql) use ($pdo): array {
    try {
        return array_values(array_filter(array_map('trim', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN)), static fn($x) => $x !== ''));
    } catch (Throwable $e) {
        return [];
    }
};
// Müşteri / ürün "son 3": önce en yeni 500 kayda bakılır. Orada 3 farklı değer varsa sonuç kesindir (daha eski kayıtta kalan bir değerin
// son id'si bu 500'den küçüktür); yoksa tüm geçmişi tarayan sorguya dönülür. Gruplama ikisinde de veritabanının harf düzeniyle yapılır.
$pf_son3_metin = static function (string $kolon) use ($pf_son3_cek): array {
    $kosul = "FROM loading_records WHERE type = 'yukleme' AND $kolon <> ''";
    $son = $pf_son3_cek("SELECT $kolon FROM (SELECT id, $kolon $kosul ORDER BY id DESC LIMIT 500) s GROUP BY $kolon ORDER BY MAX(id) DESC LIMIT 3");
    return count($son) >= 3 ? $son : $pf_son3_cek("SELECT $kolon $kosul GROUP BY $kolon ORDER BY MAX(id) DESC LIMIT 3");
};
// v612: öneriler yeni kayıt sisteminden — müşteri = cari kartları, ürün / palet / kasa = stok kartları (eski tanım tablosu OKUNMAZ).
$PF_MUSTERI_LIMIT = 1000;
$pf_palet_ham = palet_fisleri_ambalaj_listesi($pdo, 'palet');   // [id, name, unit=birim_dara_kg]
$pf_kasa_ham  = palet_fisleri_ambalaj_listesi($pdo, 'kasa');
$pf_firma_ham = palet_fisleri_musteri_listesi($pdo, $PF_MUSTERI_LIMIT);
$pf_firma_uzak = count($pf_firma_ham) >= $PF_MUSTERI_LIMIT;     // sınır doldu → istemci ?musteri_ara= ile de arar
$pf_urun_ham  = palet_fisleri_urun_listesi($pdo);

// "Son 3": palet/kasa yeni kolonlardan (stok kartı id → listedeki ad), müşteri/ürün yükleme kaydındaki metinden.
$pf_id_ad = static function (array $idler, array $liste): array {
    $ad = []; foreach ($liste as $x) $ad[(int)$x['id']] = (string)$x['name'];
    return array_values(array_filter(array_map(static fn($i) => $ad[(int)$i] ?? '', $idler), static fn($x) => $x !== ''));
};
$pf_palet_son3 = $ambalaj_aktif ? $pf_id_ad($pf_son3_cek("SELECT palet_stok_id FROM loading_pallets WHERE palet_stok_id > 0 GROUP BY palet_stok_id ORDER BY MAX(id) DESC LIMIT 3"), $pf_palet_ham) : [];
$pf_kasa_son3  = $ambalaj_aktif ? $pf_id_ad($pf_son3_cek("SELECT kasa_stok_id FROM loading_pallets WHERE kasa_stok_id > 0 GROUP BY kasa_stok_id ORDER BY MAX(id) DESC LIMIT 3"), $pf_kasa_ham) : [];
$pf_firma_son3 = $pf_son3_metin('firma');
$pf_urun_son3  = $pf_son3_metin('urun');
// B-28: 5000 satır peşin yüklenmez; yalnız en son kullanılan 3 müstahsil ön-öneri olarak gelir, istemci yazdıkça ?mustahsil_ara=... ile çeker.
$pf_must_son3 = [];
if ($mustahsil_aktif) {
    try {
        $stM3 = $pdo->query("SELECT mustahsil_id AS id, mustahsil_ad AS name FROM loading_pallets WHERE mustahsil_id > 0 AND mustahsil_ad <> '' GROUP BY mustahsil_id, mustahsil_ad ORDER BY MAX(id) DESC LIMIT 3");
        foreach ($stM3->fetchAll() as $rm) {
            $pf_must_son3[] = ['id' => (int)$rm['id'], 'name' => (string)$rm['name'], 'recent' => true];
        }
    } catch (Throwable $e) {
        $pf_must_son3 = [];
    }
}

$pf_listeler = [
    'palet'     => $pf_son3_sirala($pf_palet_ham, $pf_palet_son3),
    'firma'     => $pf_son3_sirala($pf_firma_ham, $pf_firma_son3),
    'urun'      => $pf_son3_sirala($pf_urun_ham,  $pf_urun_son3),
    'kasa'      => $pf_son3_sirala($pf_kasa_ham,  $pf_kasa_son3),
    'mustahsil' => $pf_must_son3,
];
$pf_sonraki_belge = pf_belge_etiket($pdo);   // v685: SEBO belge no tahmini (bizim kayıt sayacı yalnız arkada, bağlantılar için)
}   // !$pf_canli_istek && !$pf_tum
$desc1_sql = $has_aciklama1 ? 'p.aciklama1' : "'' AS aciklama1";
$desc2_sql = $has_aciklama2 ? 'p.aciklama2' : "'' AS aciklama2";
$must_sql = $has_mustahsil ? 'p.mustahsil_ad' : "'' AS mustahsil_ad";
$must_id_sql = $has_mustahsil ? 'p.mustahsil_id' : 'NULL AS mustahsil_id';
$amb_sql = (palet_fisleri_kolon_var($pdo, 'palet_stok_id') && palet_fisleri_kolon_var($pdo, 'kasa_stok_id')) ? 'p.palet_stok_id, p.kasa_stok_id' : 'NULL AS palet_stok_id, NULL AS kasa_stok_id';

// Filtre (Getir): başlangıç tarihi + "Yüklenen paletleri göster". Varsayılan: son 90 gün, yüklenenler gizli.
$f_baslangic = (string)($_GET['baslangic'] ?? '');
if (!pf_valid_date($f_baslangic)) $f_baslangic = date('Y-m-d', strtotime('-90 days'));
$f_yuklenen = !empty($_GET['yuklenen']);
$export = (string)($_GET['export'] ?? '');
$pf_suz = pf_bul_coz($_GET['k'] ?? null);   // Bul: ?k[sütun]=mod:metin — liste birden çok sayfaysa süzme sunucuda, bütün sayfalarda yapılır
$pf_per_page = 250;
$pf_page = max(1, (int)($_GET['sayfa'] ?? 1));

/**
 * v755: Sil SEBO'daki gibi iki adımdır. SEBO'da iptal edilen fiş (bağ durumu 'iptal'; paletleri iptalle kalkmıştır) listede KIRMIZI
 * "İptal" satırı olarak kalır; değerler iptalden önceki hâlden (bağın onceki_yerel görüntüsü) gelir. İkinci Sil (kalici_sil) onu
 * SEBO'dan da siler; SEBO onaylayınca eşleştirici kaydı çöp kutusuna taşır ve satır listeden kalkar.
 * $rid verilirse yalnız o kayıt (tarih/yüklenen süzgeci olmadan). Depo kapsamı uygulanır. SEBO tabloları yoksa boş.
 * @return list<array<string,mixed>>
 */
function pf_iptal_satirlari(PDO $pdo, ?string $baslangic, bool $yuklenen, ?int $rid = null): array {
    $w = "r.type = 'yukleme' AND b.durum = 'iptal' AND NOT EXISTS (SELECT 1 FROM loading_pallets lp WHERE lp.loading_record_id = r.id)";
    $par = [];
    if ($rid !== null) { $w .= ' AND r.id = ?'; $par[] = $rid; }
    else {
        $w .= ' AND r.tarih >= ?'; $par[] = (string)$baslangic;
        if (!$yuklenen) $w .= " AND COALESCE(r.durum, '') <> 'yuklendi'";
    }
    try {
        $st = $pdo->prepare("SELECT r.id AS rid, r.tarih, r.parti_no, r.firma, r.urun, r.durum, r.locked_at, b.onceki_yerel,
                                    f.sebo_ref, f.belge_no AS sebo_belge_no, f.plt_dara, f.yukleme_ref, f.trn_sube_ref, f.user_time, f.user_name
                             FROM sebo_palet_bag b
                             INNER JOIN loading_records r ON r.id = b.loading_record_id
                             INNER JOIN sebo_palet_fisleri f ON f.sebo_ref = b.sebo_ref
                             WHERE $w ORDER BY r.id DESC");
        $st->execute($par);
        $kayitlar = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];   // SEBO tabloları yok
    }
    if (!$kayitlar) return [];
    $silme = sebo_pdz_silme_durumlari($pdo, array_map(static fn(array $k): int => (int)$k['sebo_ref'], $kayitlar));
    $rows = [];
    foreach ($kayitlar as $k) {
        $goruntu = json_decode((string)($k['onceki_yerel'] ?? ''), true);
        $paletler = is_array($goruntu['paletler'] ?? null) ? $goruntu['paletler'] : [];
        if (!$paletler) {   // görüntüde palet yok: deposu bilinmez → depo kısıtlı kullanıcı görmez
            if (user_allowed_depots() !== null) continue;
            $paletler = [['id' => 0, 'depo' => '']];
        }
        foreach ($paletler as $p) {
            $depo = (string)($p['depo'] ?? '');
            if (!depot_visible_to_user($depo)) continue;
            $rows[] = [
                'id' => (int)($p['id'] ?? 0), 'pf_key' => 'i' . (int)$k['rid'] . '-' . (int)($p['id'] ?? 0), 'loading_record_id' => (int)$k['rid'],
                'palet_no' => $p['palet_no'] ?? null, 'kasa_adeti' => (int)($p['kasa_adeti'] ?? 0), 'size' => $p['size'] ?? null,
                'brut_kg' => (float)($p['brut_kg'] ?? 0), 'dara_kg' => (float)($p['dara_kg'] ?? 0), 'net_kg' => (float)($p['net_kg'] ?? 0),
                'palet_tipi_id' => $p['palet_tipi_id'] ?? null, 'kasa_cinsi_id' => $p['kasa_cinsi_id'] ?? null, 'urun_cinsi' => $p['urun_cinsi'] ?? null,
                'palet_stok_id' => $p['palet_stok_id'] ?? null, 'kasa_stok_id' => $p['kasa_stok_id'] ?? null,
                'aciklama1' => (string)($p['aciklama1'] ?? ''), 'aciklama2' => (string)($p['aciklama2'] ?? ''),
                'mustahsil_ad' => (string)($p['mustahsil_ad'] ?? ''), 'mustahsil_id' => $p['mustahsil_id'] ?? null,
                'belge_no' => (int)$k['rid'], 'tarih' => $k['tarih'], 'parti_no' => (string)$k['parti_no'], 'firma' => (string)$k['firma'], 'urun' => (string)$k['urun'],
                'durum' => $k['durum'], 'locked_at' => $k['locked_at'], 'depo' => $depo,
                'sebo_ref' => (int)$k['sebo_ref'], 'sebo_belge_no' => $k['sebo_belge_no'] === null ? null : (int)$k['sebo_belge_no'],
                'plt_dara' => $k['plt_dara'] === null ? null : (float)$k['plt_dara'], 'amb_dara' => null,
                'yukleme_ref' => (int)($k['yukleme_ref'] ?? 0) ?: null, 'trn_sube' => (int)($k['trn_sube_ref'] ?? 0) ? (string)(int)$k['trn_sube_ref'] : '',
                'islem_kod' => 'sebo', 'islem_sebo' => 'İptal', 'islem_kopya' => 0, 'islem_zaman' => $k['user_time'], 'islem_kullanici' => trim((string)$k['user_name']),
                'silme' => ($silme[(int)$k['sebo_ref']] ?? '') === 'sil_bekliyor' ? 'sil_bekliyor' : 'iptal',
            ];
        }
    }
    return palet_fisleri_satir_adlari($pdo, $rows);
}
/**
 * v755: sayfanın satırlarına İptal satırları kayıt no sırasıyla eklenir. Sayfa k, bir önceki sayfanın son kaydından küçük ve bu sayfanın son
 * kaydından büyük ya da eşit kayıt nolu İptal satırlarını alır (ilk sayfada üst sınır, son sayfada alt sınır yoktur).
 * @param list<array<string,mixed>> $rows @param list<array<string,mixed>> $iptal
 * @return list<array<string,mixed>>
 */
function pf_iptal_birlestir(array $rows, array $iptal, ?int $ust, bool $sonSayfa): array {
    if (!$iptal) return $rows;
    $alt = ($rows && !$sonSayfa) ? (int)$rows[count($rows) - 1]['loading_record_id'] : null;
    foreach ($iptal as $x) {
        $rid = (int)$x['loading_record_id'];
        if ($ust !== null && $rid >= $ust) continue;
        if ($alt !== null && $rid < $alt) continue;
        $rows[] = $x;
    }
    usort($rows, static fn(array $a, array $b): int => (int)$b['loading_record_id'] <=> (int)$a['loading_record_id']);
    return $rows;
}

function pf_liste_getir(PDO $pdo, string $baslangic, bool $yuklenen, string $desc1_sql, string $desc2_sql, string $must_sql, string $must_id_sql, ?int $limit = null, int $offset = 0, ?string $parti = null): array {
    global $amb_sql;
    $w = "r.type = 'yukleme' AND r.tarih >= ?";
    if (!$yuklenen) $w .= " AND COALESCE(r.durum, '') <> 'yuklendi'";
    [$depoSql, $depoPar] = depo_sql_in('p.depo');   // v550: aktif depo (boş depo her yerde görünür kuralı depo_sql_in'de)
    if ($depoSql !== '') $w .= " AND $depoSql";
    if ($parti !== null) { $w .= " AND COALESCE(r.parti_no, '') = ?"; $depoPar[] = $parti; }
    $limSql = $limit !== null ? ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset) : '';
    $st = $pdo->prepare("SELECT p.id, p.loading_record_id, p.palet_no, p.kasa_adeti, p.size, p.brut_kg, p.dara_kg, p.net_kg,
                          p.palet_tipi_id, p.kasa_cinsi_id, p.urun_cinsi, $amb_sql, $desc1_sql, $desc2_sql, $must_sql, $must_id_sql,
                          r.id AS belge_no, r.tarih, r.parti_no, r.firma, r.urun, r.durum, r.locked_at, p.depo
                   FROM loading_pallets p
                   JOIN loading_records r ON r.id = p.loading_record_id
                   WHERE $w
                   ORDER BY r.id DESC, p.sira_no ASC, p.id DESC$limSql");
    $st->execute([$baslangic, ...$depoPar]);
    // v612: palet/kasa adı + birim dara: yeni kolon → stok kartı, eski satır → ESKİ-TANIM okuması (palet_fisleri_satir_adlari).
    return pf_islem_batch($pdo, palet_fisleri_satir_adlari($pdo, $st->fetchAll()));
}

$pf_total = 0;
$pf_ozet = '';   // ekranda görünmeyen satırların özeti: öbür sayfada değişen fiş de canlı yenileme izini değiştirir (alt toplamlar bütün sayfaları sayar)
$pf_total_pages = 1;
if ($export === 'csv' || $export === 'xlsx') {
    $rows = pf_liste_getir($pdo, $f_baslangic, $f_yuklenen, $desc1_sql, $desc2_sql, $must_sql, $must_id_sql);   // v755: iptal edilmiş fişler dışa aktarılmaz (stokta yok)
} elseif ($pf_tum || $pf_suz) {
    $rows = pf_liste_getir($pdo, $f_baslangic, $f_yuklenen, $desc1_sql, $desc2_sql, $must_sql, $must_id_sql, null, 0, $pf_parti);
    $rows = pf_iptal_birlestir($rows, pf_iptal_satirlari($pdo, $f_baslangic, $f_yuklenen), null, true);
    if (!$pf_tum) $pf_ozet = implode('|', [count($rows), ...array_map(static fn(string $k): float => round((float)array_sum(array_column($rows, $k)), 2), ['kasa_adeti', 'brut_kg', 'dara_kg', 'net_kg'])]);
    $rows = array_values(array_filter($rows, $pf_parti !== null
        ? static fn(array $r): bool => (string)$r['parti_no'] === $pf_parti
        : static fn(array $r): bool => pf_bul_uyar(static fn(string $k): string => pf_hucre_metni($r, $k), $pf_suz)));
    $pf_total = count($rows);
    if (!$pf_tum) {
        $pf_total_pages = max(1, (int)ceil($pf_total / $pf_per_page));
        $pf_page = min($pf_page, $pf_total_pages);
        $rows = array_slice($rows, ($pf_page - 1) * $pf_per_page, $pf_per_page);
    }
} else {
    $wCnt = "r.type = 'yukleme' AND r.tarih >= ?" . ($f_yuklenen ? '' : " AND COALESCE(r.durum, '') <> 'yuklendi'");
    [$depoCntSql, $depoCntPar] = depo_sql_in('p.depo');
    if ($depoCntSql !== '') $wCnt .= " AND $depoCntSql";
    $stCnt = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(p.kasa_adeti), 0), COALESCE(SUM(p.brut_kg), 0), COALESCE(SUM(p.dara_kg), 0), COALESCE(SUM(p.net_kg), 0) FROM loading_pallets p JOIN loading_records r ON r.id = p.loading_record_id WHERE $wCnt");
    $stCnt->execute([$f_baslangic, ...$depoCntPar]);
    $pf_say = $stCnt->fetch(PDO::FETCH_NUM) ?: [0];
    $pf_total = (int)$pf_say[0];
    $pf_total_pages = max(1, (int)ceil($pf_total / $pf_per_page));
    if ($pf_total_pages > 1) $pf_ozet = implode('|', array_map(static fn($v): float => round((float)$v, 2), $pf_say));
    $pf_page = min($pf_page, $pf_total_pages);
    $pf_iptal = pf_iptal_satirlari($pdo, $f_baslangic, $f_yuklenen);   // v755: SEBO'da iptal edilmiş fişler kırmızı kalır (sayılır, sayfa sayısını değiştirmez)
    $pf_total += count($pf_iptal);
    $rows = pf_liste_getir($pdo, $f_baslangic, $f_yuklenen, $desc1_sql, $desc2_sql, $must_sql, $must_id_sql, $pf_per_page, ($pf_page - 1) * $pf_per_page);
    if ($pf_iptal) {
        $pf_ust = null;
        if ($pf_page > 1) {   // bir önceki sayfanın son satırının kayıt nosu
            $stUst = $pdo->prepare("SELECT r.id FROM loading_pallets p JOIN loading_records r ON r.id = p.loading_record_id WHERE $wCnt ORDER BY r.id DESC, p.sira_no ASC, p.id DESC LIMIT 1 OFFSET " . (($pf_page - 1) * $pf_per_page - 1));
            $stUst->execute([$f_baslangic, ...$depoCntPar]);
            $pf_ust = (int)$stUst->fetchColumn() ?: null;
        }
        $rows = pf_iptal_birlestir($rows, $pf_iptal, $pf_ust, $pf_page >= $pf_total_pages);
    }
}

// Excel / CSV (aynı filtre). Ortak kapı: reports.export; her iki kolda export_audit.
if ($export === 'csv' || $export === 'xlsx') {
    require_perm('reports.export');
    $bas = ['Belge No', 'Tarih', 'Parti No', 'Palet Tipi', 'Firma', 'Ürün', 'Kasa Cinsi', 'Kasa Adeti', 'Brüt KG', 'Dara KG', 'Net KG'];   // v691: bizim alan adlarımız
    if ($has_mustahsil) $bas[] = 'Müstahsil';
    array_push($bas, 'Açıklama-1', 'Açıklama-2', 'İşlem', 'İşlem Tarihi', 'Kullanıcı', 'Depo', 'Ref', 'Palet Darası', 'Kasa Darası', 'Transfer Deposu', 'Yükleme Ref');
    $satirlar = [];
    foreach ($rows as $r) {
        $sbn = pf_tam($r['sebo_belge_no'] ?? null);   // v685: Belge No = SEBO belge no; yoksa "bekliyor"
        $x = [$sbn !== '' ? (int)$sbn : 'bekliyor', (string)$r['tarih'], (string)$r['parti_no'], (string)$r['palet_adi'], (string)$r['firma'], (string)$r['urun'], (string)$r['kasa_adi'],
              (int)$r['kasa_adeti'], (float)$r['brut_kg'], (float)$r['dara_kg'], (float)$r['net_kg']];
        if ($has_mustahsil) $x[] = (string)$r['mustahsil_ad'];
        array_push($x, (string)$r['aciklama1'], (string)$r['aciklama2'], pf_islem_adi($r), pf_tr_tarih($r['islem_zaman'] ?? null, true), (string)($r['islem_kullanici'] ?? ''), (string)($r['depo'] ?? ''),
            pf_tam($r['sebo_ref'] ?? null), pf_sayi2($r['plt_dara'] ?? null), pf_sayi2($r['amb_dara'] ?? null), (string)($r['trn_sube'] ?? ''), pf_tam($r['yukleme_ref'] ?? null));
        $satirlar[] = $x;
    }
    export_audit('palet_fisleri', 'liste', $export, count($satirlar), ['baslangic' => $f_baslangic, 'yuklenen' => $f_yuklenen ? '1' : '0']);
    $dosya = 'palet_fisleri_' . date('Y-m-d');
    if ($export === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $dosya . '.csv"');
        header('Cache-Control: no-cache');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $bas, ';', '"', '\\');
        foreach ($satirlar as $x) {
            $x[1] = $x[1] !== '' ? date('d.m.Y', strtotime($x[1])) : '';
            foreach ([8, 9, 10] as $i) $x[$i] = number_format((float)$x[$i], 3, ',', '');   // binlik ayraçsız — aktarımda güvenli
            fputcsv($out, $x, ';', '"', '\\');
        }
        fclose($out);
        exit;
    }
    $tip = ['Belge No' => 'sayi', 'Tarih' => 'tarih', 'Kasa Adeti' => 'tamsayi', 'Brüt KG' => 'kg', 'Dara KG' => 'kg', 'Net KG' => 'kg'];
    $topla = ['Kasa Adeti' => true, 'Brüt KG' => true, 'Dara KG' => true, 'Net KG' => true];
    xlsx_indir($dosya . '.xlsx', [
        ['ad' => 'Palet Fişleri', 'baslik' => 'Asya Fresh — Palet Fişleri',
         'aciklama' => 'Başlangıç: ' . date('d.m.Y', strtotime($f_baslangic)) . ' · ' . ($f_yuklenen ? 'yüklenen paletler dahil' : 'yüklenen paletler hariç') . ' · ' . count($satirlar) . ' kayıt',
         'sutunlar' => array_map(fn($b) => ['baslik' => $b, 'tip' => $tip[$b] ?? 'metin'] + (isset($topla[$b]) ? ['topla' => true] : []), $bas),
         'satirlar' => $satirlar, 'toplam' => true],
    ], 'palet_fisleri.php?' . http_build_query(['baslangic' => $f_baslangic, 'yuklenen' => $f_yuklenen ? '1' : '', 'export' => 'csv']));
}

// v707: satırlar önce üretilir; ?canli=<iz> isteği burada yanıtlanıp biter (assets/canli-liste.js)
ob_start(); ?>
            <?php foreach ($rows as $r): ?>
                <?php $pf_silme = (string)($r['silme'] ?? ''); ?>
                <tr data-id="<?= h((string)($r['pf_key'] ?? (int)$r['id'])) ?>"<?= $pf_silme !== '' ? ' class="pf-row-silinecek" data-silme="' . h($pf_silme) . '"' : '' ?> data-iz="<?= h(pf_iz($r)) ?>"<?= !empty($r['sebo_taslak']) ? ' data-sebo-taslak="1"' : '' ?> data-record-id="<?= (int)$r['loading_record_id'] ?>" data-urun="<?= h($r['urun']) ?>" data-tarih="<?= h($r['tarih']) ?>" data-palet-id="<?= (int)($r['palet_stok_id'] ?? 0) ?>" data-palet-birim="<?= h((string)($r['palet_birim'] ?? 0)) ?>" data-palet-eski="<?= (int)($r['palet_eski'] ?? 0) ?>" data-kasa-id="<?= (int)($r['kasa_stok_id'] ?? 0) ?>" data-kasa-birim="<?= h((string)($r['kasa_birim'] ?? 0)) ?>" data-kasa-eski="<?= (int)($r['kasa_eski'] ?? 0) ?>" data-must-id="<?= (int)($r['mustahsil_id'] ?? 0) ?>" data-kilit="<?= (!empty($r['locked_at']) || ($r['durum'] ?? '') === 'yuklendi') ? 1 : 0 ?>" <?= (!empty($r['locked_at']) || ($r['durum'] ?? '') === 'yuklendi') ? 'title="Araç yüklemesine alındı; kilitli"' : '' ?> data-search="<?= h(mb_strtolower(implode(' ', [pf_tam($r['sebo_belge_no'] ?? null) ?: 'bekliyor', (string)$r['parti_no'], (string)$r['palet_adi'], (string)$r['firma'], (string)$r['urun']]), 'UTF-8')) ?>">
                    <?php $pf_bn = pf_tam($r['sebo_belge_no'] ?? null); ?>
                    <td class="pf-cell<?= $pf_bn === '' ? ' pf-bekliyor' : '' ?>" data-col="belge_no" data-value="<?= h($pf_bn) ?>" title="İç kayıt no: <?= (int)$r['loading_record_id'] ?>"><?= $pf_bn === '' ? 'bekliyor' : h($pf_bn) ?></td>
                    <td class="pf-cell" data-col="sebo_ref" data-value="<?= h(pf_tam($r['sebo_ref'] ?? null)) ?>"><?= h(pf_tam($r['sebo_ref'] ?? null)) ?></td>
                    <td class="pf-cell" data-col="tarih" data-value="<?= h(pf_tr_tarih($r['tarih'])) ?>"><?= h(pf_tr_tarih($r['tarih'])) ?></td>
                    <td class="pf-cell" data-col="parti_no" data-value="<?= h($r['parti_no']) ?>"><?= h($r['parti_no']) ?></td>
                    <td class="pf-cell" data-col="palet_adi" data-value="<?= h($r['palet_adi']) ?>"><?= h($r['palet_adi']) ?></td>
                    <td class="pf-cell pf-num" data-col="plt_dara" data-value="<?= h((string)($r['plt_dara'] ?? '')) ?>"><?= h(pf_sayi2($r['plt_dara'] ?? null)) ?></td>
                    <td class="pf-cell" data-col="firma" data-value="<?= h($r['firma']) ?>"><?= h($r['firma']) ?></td>
                    <td class="pf-cell" data-col="urun" data-value="<?= h($r['urun']) ?>"><?= h($r['urun']) ?></td>
                    <td class="pf-cell" data-col="kasa_adi" data-value="<?= h($r['kasa_adi']) ?>"><?= h($r['kasa_adi']) ?></td>
                    <td class="pf-cell pf-num" data-col="amb_dara" data-value="<?= h((string)($r['amb_dara'] ?? '')) ?>"><?= h(pf_sayi2($r['amb_dara'] ?? null)) ?></td>
                    <td class="pf-cell pf-num" data-col="kasa_adeti" data-value="<?= (int)$r['kasa_adeti'] ?>"><?= number_format((int)$r['kasa_adeti'], 0, ',', '.') ?></td>
                    <td class="pf-cell pf-num" data-col="brut_kg" data-value="<?= h($r['brut_kg']) ?>"><?= number_format((float)$r['brut_kg'], 0, ',', '.') ?></td>
                    <td class="pf-cell pf-num" data-col="dara_kg" data-value="<?= h($r['dara_kg']) ?>"><?= number_format((float)$r['dara_kg'], 0, ',', '.') ?></td>
                    <td class="pf-cell pf-num" data-col="net_kg" data-value="<?= h($r['net_kg']) ?>"><?= number_format((float)$r['net_kg'], 0, ',', '.') ?></td>
                    <?php if ($has_mustahsil): ?><td class="pf-cell" data-col="mustahsil_ad" data-value="<?= h($r['mustahsil_ad']) ?>"><?= h($r['mustahsil_ad']) ?></td><?php endif; ?>
                    <td class="pf-cell" data-col="aciklama1" data-value="<?= h($r['aciklama1']) ?>"><?= h($r['aciklama1']) ?></td>
                    <td class="pf-cell" data-col="aciklama2" data-value="<?= h($r['aciklama2']) ?>"><?= h($r['aciklama2']) ?></td>
                    <td class="pf-cell" data-col="islem" data-value="<?= h(pf_islem_adi($r)) ?>"><?= h(pf_islem_adi($r)) ?></td>
                    <td class="pf-cell" data-col="islem_zaman" data-value="<?= h(pf_tr_tarih($r['islem_zaman'] ?? null, true)) ?>"><?= h(pf_tr_tarih($r['islem_zaman'] ?? null, true)) ?></td>
                    <td class="pf-cell" data-col="kullanici" data-value="<?= h($r['islem_kullanici'] ?? '') ?>"><?= h($r['islem_kullanici'] ?? '') ?></td>
                    <td class="pf-cell" data-col="sube" data-value="<?= h($r['depo'] ?? '') ?>"><?= h($r['depo'] ?? '') ?></td>
                    <td class="pf-cell" data-col="trn_sube" data-value="<?= h($r['trn_sube'] ?? '') ?>"><?= h($r['trn_sube'] ?? '') ?></td>
                    <td class="pf-cell" data-col="yukleme_ref" data-value="<?= h(pf_tam($r['yukleme_ref'] ?? null)) ?>"><?= h(pf_tam($r['yukleme_ref'] ?? null)) ?></td>
                </tr>
            <?php endforeach; ?>
<?php
$pf_satirlar = (string)ob_get_clean();
if ($pf_tum) pf_json(['ok' => true, 'html' => $pf_satirlar]);
$pf_suz_adres = array_map(static fn(array $f): string => $f['mod'] . ':' . $f['metin'], $pf_suz);
ob_start(); ?><?php if ($pf_ozet !== ''): ?><span hidden data-ozet="<?= h($pf_ozet) ?>"></span><?php endif; ?><?= $pf_total > count($rows) ? ' / ' . $pf_total : '' ?><?php if ($pf_total_pages > 1): ?><span class="pf-sayfalama" style="display:inline-flex;align-items:center;gap:6px;margin-left:8px"><?php
        $pf_pg_url = static fn(int $p): string => 'palet_fisleri.php?' . http_build_query(array_filter(['baslangic' => $f_baslangic, 'yuklenen' => $f_yuklenen ? '1' : '', 'k' => $pf_suz_adres, 'sayfa' => $p > 1 ? (string)$p : ''], static fn($v) => $v !== '' && $v !== []));
        if ($pf_page > 1): ?><a class="btn btn-sm btn-ghost" href="<?= h($pf_pg_url($pf_page - 1)) ?>" aria-label="Önceki sayfa">‹ Önceki</a><?php endif; ?>
        <span>Sayfa <?= $pf_page ?> / <?= $pf_total_pages ?></span>
        <?php if ($pf_page < $pf_total_pages): ?><a class="btn btn-sm btn-ghost" href="<?= h($pf_pg_url($pf_page + 1)) ?>" aria-label="Sonraki sayfa">Sonraki ›</a><?php endif; ?></span><?php endif; ?><?php
$pf_satirlar_alt = (string)ob_get_clean();
$pf_satirlar_canli = pf_canli_yanit($pf_satirlar, $pf_satirlar_alt);

// v722: sayfa kullanıcının KAYITLI sütun düzeniyle gelir (sıra, genişlik, gizli); önce varsayılan görünüp sonra kaymaz.
// Canlı yanıt ve izi yukarıda varsayılan sırayla üretildi, değişmez (istemci hücreleri data-col ile eşler).
ob_start(); ?><tr>
                <th data-col="belge_no" title="Belge numarası. Henüz numara almamış fişte “bekliyor”.">Belge No</th><th data-col="sebo_ref">Ref</th><th data-col="tarih">Tarih</th><th data-col="parti_no">Parti No</th><th data-col="palet_adi">Palet Tipi</th><th data-col="plt_dara">Palet Darası</th><th data-col="firma">Firma</th><th data-col="urun">Ürün</th>
                <th data-col="kasa_adi">Kasa Cinsi</th><th data-col="amb_dara">Kasa Darası</th><th data-col="kasa_adeti">Kasa Adeti</th><th data-col="brut_kg">Brüt KG</th><th data-col="dara_kg">Dara KG</th><th data-col="net_kg">Net KG</th>
                <?php if ($has_mustahsil): ?><th data-col="mustahsil_ad">Müstahsil</th><?php endif; ?>
                <th data-col="aciklama1">Açıklama-1</th><th data-col="aciklama2">Açıklama-2</th>
                <th data-col="islem">İşlem</th><th data-col="islem_zaman">İşlem Tarihi</th><th data-col="kullanici">Kullanıcı</th><th data-col="sube">Depo</th><th data-col="trn_sube">Transfer Deposu</th><th data-col="yukleme_ref">Yükleme Ref</th>
            </tr><?php
$pf_baslik = (string)ob_get_clean();
$pf_varsayilan_gen = ['sebo_ref' => 80, 'plt_dara' => 70, 'urun' => 160, 'amb_dara' => 70, 'trn_sube' => 120, 'yukleme_ref' => 80, 'belge_no' => 80, 'tarih' => 90, 'islem' => 100, 'islem_zaman' => 130, 'kullanici' => 130, 'sube' => 130, 'parti_no' => 130, 'palet_adi' => 150,
    'firma' => 200, 'kasa_adi' => 130, 'kasa_adeti' => 70, 'brut_kg' => 80, 'dara_kg' => 70, 'net_kg' => 80, 'mustahsil_ad' => 150, 'aciklama1' => 150, 'aciklama2' => 150];
$pf_tercih_sunucu = kt_hazir($pdo);
$pf_tercih = $pf_tercih_sunucu ? kt_oku($pdo, (int)($auth_user['id'] ?? 0), 'palet_fisleri.tablo') : null;
$pf_sutunlar = preg_match_all('/<th data-col="([a-z0-9_]+)"/', $pf_baslik, $pf_m) ? $pf_m[1] : [];
$pf_duzen = kt_tablo_duzen($pf_sutunlar, $pf_tercih);
$pf_baslik_sirali = kt_satir_sirala($pf_baslik, 'th', $pf_sutunlar, $pf_duzen['sira']);
$pf_satirlar_sirali = kt_satir_sirala($pf_satirlar, 'td', $pf_sutunlar, $pf_duzen['sira']);
if ($pf_baslik_sirali !== null && $pf_satirlar_sirali !== null) { $pf_baslik = $pf_baslik_sirali; $pf_satirlar = $pf_satirlar_sirali; }   // uymazsa sırayı eskisi gibi JS uygular

render_header('Palet Fişleri');
?>
<link rel="stylesheet" href="assets/palet-fisleri.css?v=<?= (int)@filemtime(__DIR__ . '/assets/palet-fisleri.css') ?>">
<section class="pf-page" id="pfPage" <?= $pf_satirlar_canli ?> data-csrf="<?= h(csrf_token()) ?>" data-izin-ekle="<?= muhasebe_palet_can('create') ? '1' : '0' ?>" data-izin-duzelt="<?= muhasebe_palet_can('edit') ? '1' : '0' ?>" data-izin-sil="<?= muhasebe_palet_can('delete') ? '1' : '0' ?>" data-izin-mus="<?= muhasebe_grup_can('cari', 'create') ? '1' : '0' ?>">
<?= pf_sayfa_ilk_boy('pfPage') ?>
    <div class="pf-top">
        <form class="pf-filtre" id="pfFiltre" method="get" action="palet_fisleri.php">
            <label class="pf-f-alan">Başlangıç Tarihi <input type="date" name="baslangic" value="<?= h($f_baslangic) ?>" required></label>
            <label class="pf-f-alan pf-f-chk">Yüklenen Paletleri Göster <input type="checkbox" name="yuklenen" value="1" <?= $f_yuklenen ? 'checked' : '' ?>></label>
            <?php foreach ($pf_suz_adres as $_k => $_v): ?><input type="hidden" name="k[<?= h($_k) ?>]" value="<?= h($_v) ?>"><?php endforeach; ?>
            <div class="pf-tb-grup" role="toolbar" aria-label="Palet fişi araçları">
                <button type="button" class="pf-tb" data-pf="yazdir" title="Listeyi yazdırır">⎙ Yazdır</button>
                <?php if (can('reports.export')): ?><?= export_menu('palet_fisleri.php?' . http_build_query(['baslangic' => $f_baslangic, 'yuklenen' => $f_yuklenen ? '1' : '', 'export' => 'csv']), 'palet_fisleri.php?' . http_build_query(['baslangic' => $f_baslangic, 'yuklenen' => $f_yuklenen ? '1' : '', 'export' => 'xlsx']), 'Excel', 'pf-tb pf-tb-xl') ?><?php endif; ?>
                <button type="button" class="pf-tb" data-pf="duzelt" <?= muhasebe_palet_can('edit') ? '' : 'disabled' ?> title="Seçili palet fişini düzenler (F4 / çift tık)">✎ Düzelt</button>
                <button type="button" class="pf-tb" data-pf="bul" title="Listede ara">⌕ Bul</button>
                <button type="button" class="pf-tb pf-tb-sil" data-pf="sil" <?= muhasebe_palet_can('delete') ? '' : 'disabled' ?> title="Seçili palet fişini siler: ilk basış satırı kırmızı yapar, ikinci basış siler (F3 / Delete)">🗑 F3 - Sil</button>
                <button type="button" class="pf-tb" data-pf="coglat" <?= muhasebe_palet_can('create') ? '' : 'disabled' ?> title="Seçili palet fişini kopyalar ve kopyayı düzeltme penceresinde açar (Ctrl+Shift+D)">⧉ Çoğalt</button>
                <button type="button" class="pf-tb pf-tb-ekle" id="pfAdd" <?= (!$has_aciklama1 || !$has_aciklama2 || !muhasebe_palet_can('create')) ? 'disabled' : '' ?> title="Yeni palet fişi (F2)">＋ F2 - Ekle</button>
            </div>
        </form>
    </div>
    <?php if (!$has_aciklama1 || !$has_aciklama2): ?><div class="flash flash-error">Açıklama alanları için veritabanı güncellemesi gerekli: migrate.php › Palet Fişleri kartını çalıştırın.</div><?php endif; ?>
    <?php foreach ([...sebo_pdz_hatalar($pdo, (int)($auth_user['id'] ?? 0)), ...sebo_py_hatalar($pdo, (int)($auth_user['id'] ?? 0))] as $_m): ?><div class="flash flash-error"><?= h($_m) ?></div><?php endforeach; ?>
    <?php if (sebo_pdz_ajan_eski($pdo)): ?><div class="flash flash-error">Palet fişi değişiklikleri SEBO'ya yazılamıyor: köprü programı eski. Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi (<?= h(SEBO_PDZ_ASGARI_AJAN) ?>) kurunca kendiliğinden yazılır.</div><?php endif; ?>
    <?php /* v681: özet kartları ve alt satır tablodan ÖNCE yazılır (CSS order ile altta görünür); büyük tablo akarken kartlar baştan yerinde durur, sayfa zıplamaz */ ?>
    <div class="pf-bottom">
        <div class="pf-kart pf-kart-parti" role="button" tabindex="0" data-pf-liste title="Partinin palet listesini aç"><i aria-hidden="true">▤</i><div><span><em class="pf-u">PARTİ</em><em class="pf-k">PARTİ</em></span><strong data-sum="parti">—</strong></div></div>
        <div class="pf-kart" role="button" tabindex="0" data-pf-liste title="Partinin palet listesini aç"><i aria-hidden="true">▥</i><div><span><em class="pf-u">PALET TOPLAMI</em><em class="pf-k">PALET</em></span><strong data-sum="palet">0</strong></div></div>
        <div class="pf-kart" role="button" tabindex="0" data-pf-liste title="Partinin palet listesini aç"><i aria-hidden="true">▢</i><div><span><em class="pf-u">KASA TOPLAMI</em><em class="pf-k">KASA</em></span><strong data-sum="adet">0</strong></div></div>
        <div class="pf-kart" role="button" tabindex="0" data-pf-liste title="Partinin palet listesini aç"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">BRÜT</em><em class="pf-k">BRÜT</em></span><strong data-sum="brut">0</strong></div></div>
        <div class="pf-kart" role="button" tabindex="0" data-pf-liste title="Partinin palet listesini aç"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">DARA</em><em class="pf-k">DARA</em></span><strong data-sum="dara">0</strong></div></div>
        <div class="pf-kart" role="button" tabindex="0" data-pf-liste title="Partinin palet listesini aç"><i aria-hidden="true">⚖</i><div><span><em class="pf-u">NET</em><em class="pf-k">NET</em></span><strong data-sum="net">0</strong></div></div>
        <div class="pf-kart" role="button" tabindex="0" data-pf-liste title="Partinin palet listesini aç"><i aria-hidden="true">▮</i><div><span><em class="pf-u">KASA ORTALAMA</em><em class="pf-k">ORT.</em></span><strong data-sum="ort">0</strong></div></div>
    </div>
    <div class="pf-foot"><span>T.Kayıt: <strong id="pfCount"><?= count($rows) ?></strong><span id="pfAlt"><?= $pf_satirlar_alt ?></span></span><span class="pf-filtreler" id="pfFiltreler" hidden></span><span class="pf-status" id="pfStatus" role="status" aria-live="polite"></span></div>
    <div class="pf-table-wrap" id="pfTableWrap" tabindex="0" aria-label="Palet fişleri tablosu"<?php try { if (sebo_pdz_acik($pdo)) echo ' data-sebo-iptal="1"' . (($_e = sebo_pdz_sil_ajan_engel($pdo)) !== null ? ' data-sil-engel="' . h($_e) . '"' : ''); } catch (Throwable) {} ?>>
        <?php if ($pf_duzen['gizli']): ?><style id="pfGizliStil"><?= implode('', array_map(fn($c) => '#pfTable [data-col="' . $c . '"]{display:none}', $pf_duzen['gizli'])) ?></style><?php endif; ?>
        <table class="pf-table" id="pfTable">
            <thead><?= $pf_baslik ?></thead><?= $pf_tercih_sunucu ? kt_genislik_betigi('pfTable', $pf_duzen, $pf_varsayilan_gen) : '' ?>
            <tbody id="pfBody">
            <?= $pf_satirlar ?>
            </tbody>
        </table>
        <div class="pf-empty" id="pfEmpty" <?= $rows ? 'hidden' : '' ?>><?= $rows ? 'Aramanızla eşleşen kayıt yok.' : ($pf_suz ? 'Filtreye uyan kayıt yok. Filtreyi kaldırmak için alttaki × işaretine basın.' : 'Seçilen filtreye uyan palet fişi yok. Başlangıç tarihini geri alın ya da “Yüklenen Paletleri Göster”i işaretleyin; ya da F2 - Ekle ile başlayın.') ?></div>
    </div>
</section>

<?php require __DIR__ . '/config/yuzen_pencere_css.php'; ?>
<div class="mk-win pf-win pt" id="pfDialog" hidden role="dialog" aria-modal="false" aria-labelledby="pfWinTitle">
    <div class="mk-win-bar" id="pfWinBar">
        <div class="mk-win-bar-left">
            <span class="mk-win-bar-ico" aria-hidden="true">📦</span>
            <h2 class="mk-win-bar-title" id="pfWinTitle">Palet Fişi Ekle</h2>
        </div>
        <div class="mk-win-ctrl">
            <button type="button" class="mk-win-btn" data-pf-win-min title="Küçült" aria-label="Küçült">—</button>
            <button type="button" class="mk-win-btn" data-pf-win-max title="Büyüt / Küçült" aria-label="Büyüt / Küçült">□</button>
            <button type="button" class="mk-win-btn mk-win-btn--close" id="pfClose" title="Kapat" aria-label="Kapat">✕</button>
        </div>
    </div>
    <div class="mk-win-body">
        <form id="pfForm" class="mk-form mk-form-win pf-form-win" autocomplete="off" novalidate>
            <div class="mk-form-scroll pf-win-scroll">
                <!-- Genel Bilgiler kartı -->
                <section class="card mk-card pf-card-genel">
                    <h3 class="mk-sec-title"><span aria-hidden="true">📋</span> Genel Bilgiler</h3>
                    <div class="mk-g pf-g-top">
                        <label class="mk-lbl pf-w3 pf-d2">Tarih <span class="req">*</span>
                            <input name="tarih" type="date" value="<?= date('Y-m-d') ?>" required>
                        </label>
                        <label class="mk-lbl pf-w3 pf-d2">Belge No
                            <input name="belge_no" id="pfBelgeNo" value="<?= h($pf_sonraki_belge) ?>" readonly tabindex="-1" class="pf-readonly" title="SEBO belge numarası. Yeni fişte numarayı SEBO verir; burada görünen yalnız tahmindir.">
                        </label>
                        <label class="mk-lbl pf-w6 pf-d2">Parti No
                            <input name="parti_no" maxlength="100" autocomplete="off">
                        </label>
                        <label class="mk-lbl pf-cb pf-w6 pf-d3">Müşteri <span class="req">*</span>
                            <input name="firma" data-cb="firma" maxlength="150" required autocomplete="off">
                        </label>
                    </div>
                </section>

                <!-- v685 (sahip isteği): kartlar alt alta — Palet Tipi + Kasa Cinsi tek satır, Ürün, Tartım (v704: Kasa Adeti · Brüt · Dara · Net), Analiz -->
                <section class="card mk-card pf-card-ambalaj">
                    <h3 class="mk-sec-title"><span aria-hidden="true">📦</span> Palet ve Kasa</h3>
                    <div class="mk-g pf-g-amb">
                        <label class="mk-lbl pf-cb pf-w6 pf-d3">Palet Tipi
                            <input name="palet" data-cb="palet" class="pf-birimli" autocomplete="off"<?= $ambalaj_aktif ? '' : ' disabled placeholder="Kurulu değil"' ?>>
                            <span class="pf-birim" data-birim="palet" hidden></span>
                        </label>
                        <label class="mk-lbl pf-cb pf-w6 pf-d3">Kasa Cinsi
                            <input name="kasa" data-cb="kasa" class="pf-birimli" autocomplete="off"<?= $ambalaj_aktif ? '' : ' disabled placeholder="Kurulu değil"' ?>>
                            <span class="pf-birim" data-birim="kasa" hidden></span>
                        </label>
                    </div>
                    <?php if (!$ambalaj_aktif && is_admin()): ?><p class="pf-sema-not" id="pfSemaNot">Palet / kasa alanları için yönetici: migrate.php › <b>Palet Fişleri</b> ve <b>Stok — Ambalaj tipi</b> kartlarını basın.</p><?php endif; ?>
                </section>

                <section class="card mk-card pf-card-urun">
                    <h3 class="mk-sec-title"><span aria-hidden="true">🍎</span> Ürün</h3>
                    <div class="mk-g pf-g-urun">
                        <label class="mk-lbl pf-cb pf-w4 pf-d3">Ürün <span class="req">*</span>
                            <input name="urun" data-cb="urun" maxlength="150" required autocomplete="off">
                        </label>
                        <label class="mk-lbl pf-cb pf-must pf-w6 pf-d3">Müstahsil
                            <input name="mustahsil" data-cb="mustahsil" maxlength="200" autocomplete="off" placeholder="<?= $mustahsil_aktif ? '' : ($has_mustahsil ? 'Cari İşlemler kurulu değil' : 'Kurulu değil: migrate.php › Palet Fişleri') ?>" <?= $mustahsil_aktif ? '' : 'disabled' ?>>
                        </label>
                    </div>
                </section>

                <section class="card mk-card pf-card-tartim">
                    <h3 class="mk-sec-title mk-sec-title--tartim"><span aria-hidden="true">⚖️</span> Tartım Bilgileri</h3>
                    <div class="pf-kg-grid">
                        <label class="mk-lbl pf-kg pf-kg-adet pf-w2">Kasa Adeti
                            <input name="kasa_adeti" inputmode="numeric" type="number" min="0" value="0" autocomplete="off">
                        </label>
                        <label class="mk-lbl pf-kg pf-w2">Brüt KG
                            <span class="pf-kg-satir">
                                <input name="brut_kg" inputmode="decimal" value="0" autocomplete="off" autocorrect="off" spellcheck="false">
                                <button type="button" class="btn btn-ghost pf-kantar" hidden disabled title="Kantar entegrasyonu sonra bağlanacak">Kantardan al</button>
                            </span>
                        </label>
                        <label class="mk-lbl pf-kg pf-w2">Dara KG
                            <input name="dara_kg" id="pfDara" readonly tabindex="-1" class="pf-readonly" value="0" title="Palet + kasa adedi × kasa darasından otomatik hesaplanır">
                        </label>
                        <label class="mk-lbl pf-kg pf-kg-net pf-w2">Net KG
                            <input name="net_kg" id="pfNet" readonly tabindex="-1" class="pf-readonly" value="0">
                        </label>
                    </div>
                    <div class="pf-uyari" id="pfUyari" role="status" aria-live="polite"></div>
                </section>

                <!-- Analiz & Açıklama kartı -->
                <section class="card mk-card pf-card-not">
                    <h3 class="mk-sec-title"><span aria-hidden="true">📝</span> Analiz ve Açıklama</h3>
                    <div class="mk-g pf-g-not">
                        <label class="mk-lbl pf-w6 pf-d3">Açıklama-1 <input name="aciklama1" maxlength="2000" autocomplete="off"></label>
                        <label class="mk-lbl pf-w6 pf-d3">Açıklama-2 <input name="aciklama2" maxlength="2000" autocomplete="off"></label>
                    </div>
                </section>
            </div>
            <div class="form-foot mk-foot pf-dialog-foot">
                <span id="pfFormError" class="pf-error" role="alert"></span>
                <div class="mk-foot-right">
                    <button type="button" class="btn btn-ghost" id="pfCancel">✕ Kapat</button>
                    <button type="submit" class="btn btn-primary" id="pfSave">✓ Kaydet <span class="pf-shortcut">F10</span></button>
                </div>
            </div>
        </form>
    </div>
    <div class="mk-win-rh" data-dir="n"></div>
    <div class="mk-win-rh" data-dir="s"></div>
    <div class="mk-win-rh" data-dir="e"></div>
    <div class="mk-win-rh" data-dir="w"></div>
    <div class="mk-win-rh" data-dir="ne"></div>
    <div class="mk-win-rh" data-dir="nw"></div>
    <div class="mk-win-rh" data-dir="se"></div>
    <div class="mk-win-rh" data-dir="sw"></div>
</div>
<div class="mk-win-dock" id="pfWinDock" hidden>
    <button type="button" class="mk-win-dock-restore" data-pf-win-restore title="Pencereyi geri yükle">
        <span aria-hidden="true">📦</span>
        <span id="pfWinDockTitle">Palet Fişi Ekle</span>
    </button>
    <button type="button" class="mk-win-dock-close" data-pf-win-close title="Kapat" aria-label="Kapat">✕</button>
</div>
<dialog class="pf-dialog pf-bul-dialog" id="pfBulDialog">
    <form id="pfBulForm" method="dialog" autocomplete="off">
        <div class="pf-bul-baslik" id="pfBulBaslik">Parti No</div>
        <select id="pfBulMod" aria-label="Arama biçimi">
            <option value="basla">Başlayan</option><option value="icinde">İçinde geçen</option><option value="esit">Eşit Olan</option>
            <option value="basla_degil">İle Başlamayan</option><option value="icinde_degil">İçinde Geçmeyen</option><option value="akilli" selected>Akıllı arama</option>
            <option value="bos">Boş Olan</option><option value="dolu">Dolu Olan</option><option value="esit_degil">Eşit Olmayan</option>
        </select>
        <input id="pfBulMetin" type="text" aria-label="Aranacak değer" placeholder="Aranacak değer">
        <div class="pf-bul-dugme"><button type="submit" class="pf-bul-tamam" id="pfBulTamam" title="Uygula (Enter)" aria-label="Uygula">✔</button><button type="button" class="pf-bul-iptal" id="pfBulIptal" title="Vazgeç (Esc)" aria-label="Vazgeç">✖</button></div>
    </form>
</dialog>
<dialog class="pf-dialog pf-sil-dialog" id="pfSilDialog">
    <div class="pf-dialog-head"><div><h2>Palet fişi silinsin mi?</h2></div></div>
    <p class="pf-sil-metin" id="pfSilMetin"></p>
    <p class="pf-error pf-sil-hata" id="pfSilHata" role="alert"></p>
    <div class="pf-dialog-foot pf-sil-dugme"><button type="button" class="btn btn-ghost" id="pfSilIptal">İptal</button><button type="button" class="btn btn-ghost" id="pfSilGeriAl">Geri Al</button><button type="button" class="btn pf-sil-onay" id="pfSilOnay">Sil</button></div>
</dialog>
<dialog class="pf-dialog pf-sutun-dialog" id="pfSutunDialog">
    <div class="pf-dialog-head"><div><h2>Sütunlar</h2></div><button type="button" class="pf-close" id="pfSutunKapat" aria-label="Kapat">×</button></div>
    <div class="pf-sutun-liste" id="pfSutunListe"></div>
    <div class="pf-dialog-foot"><button type="button" class="btn btn-ghost" id="pfSutunHepsi" style="margin-right:auto">Tümünü göster</button><button type="button" class="btn btn-primary" id="pfSutunTamam">Tamam</button></div>
</dialog>
<dialog class="pf-dialog pf-ozet-dialog" id="pfOzetDialog">
    <div class="pf-dialog-head"><div><h2 id="pfOzetBaslik">Parti</h2><p id="pfOzetAlt">Partinin paletleri. Bir satıra tıklarsanız listede o palete gidilir.</p></div><button type="button" class="pf-close" id="pfOzetKapat" aria-label="Kapat">×</button></div>
    <div class="pf-ozet-gov"><table class="pf-ozet-tablo" id="pfOzetTablo"><thead><tr></tr></thead><tbody></tbody><tfoot></tfoot></table></div>
</dialog>
<script>window.PALET_FISLERI = <?= json_encode(['listeler' => $pf_listeler, 'sonrakiBelge' => $pf_sonraki_belge, 'mustahsilAktif' => $mustahsil_aktif, 'tercihSunucu' => $pf_tercih_sunucu, 'tercih' => $pf_tercih, 'varsayilanGen' => $pf_varsayilan_gen, 'baslangic' => $f_baslangic, 'yuklenen' => $f_yuklenen, 'suz' => (object)$pf_suz, 'sayfaBoy' => $pf_per_page, 'ambalajAktif' => $ambalaj_aktif, 'ambalajTip' => ['palet' => palet_fisleri_ambalaj_tip_id($pdo, 'palet'), 'kasa' => palet_fisleri_ambalaj_tip_id($pdo, 'kasa')], 'firmaUzak' => $pf_firma_uzak, 'mustahsilTip' => palet_fisleri_mustahsil_tipi($pdo)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="assets/canli-liste.js?v=<?= (int)@filemtime(__DIR__ . '/assets/canli-liste.js') ?>" defer></script>
<script src="assets/palet-fisleri.js?v=<?= (int)@filemtime(__DIR__ . '/assets/palet-fisleri.js') ?>" defer></script>
<?php
// v612: ortak "⚡ Hızlı ekle" penceresi (sayfa betiğinden SONRA, bir kez). İzin (cari/stok create) ya da şema yoksa '' — öğe hiç çizilmez.
try { echo hizli_kart_bilesen_html(hizli_kart_secenekler($pdo, ['cari', 'stok'])); } catch (Throwable $e) { error_log('[palet_fisleri] hizli_kart: ' . $e->getMessage()); }
?>
<?php render_footer();
