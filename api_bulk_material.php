<?php
// =========================================================
// api_bulk_material.php
// Seçili paletlere toplu malzeme ekler, dara/net yeniden hesaplar.
// POST: { csrf, record_id, pallet_ids[], materials:[{material_id,quantity}] }
//   ya da eski format: { ..., material_id, quantity }
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/calc.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';
$auth_user = require_login();
require_perm('records.edit');

// v686: SEBO araç yüklemesi başlık kaydında paletler bağlı palet fişlerindedir (syk_palet_kayitlari);
// normal kayıtta liste yalnız kaydın kendisidir. Başlıkta dara/net yeniden hesaplanmaz (SEBO darası korunur),
// stok hareketleri her bağlı palet fişi kaydı için yenilenir.
function bm_kapsam(int $rid, string $kolon): array { return syk_in(syk_palet_kayitlari(db(), $rid), $kolon); }
function bm_baslik(int $rid): bool { return syk_baslik_mi(db(), $rid); }   // v693: yerel araç yükleme fişi de başlık
function bm_sync(int $rid): void
{
    if (!bm_baslik($rid)) { sync_malzeme_kullanim($rid); return; }
    foreach (syk_palet_kayitlari(db(), $rid) as $r) sync_malzeme_kullanim($r);
}

header('Content-Type: application/json; charset=utf-8');

// ── GET: Bu kayda eklenmiş malzemeleri malzeme bazlı grupla ────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $record_id = (int)($_GET['record_id'] ?? 0);
role_require_record_access($record_id, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? 'edit' : 'read');
    if ($record_id <= 0) { echo json_encode(['ok' => false, 'error' => 'Geçersiz kayıt']); exit; }
    $ck = db()->prepare("SELECT id FROM loading_records WHERE id=?");
    $ck->execute([$record_id]);
    if (!$ck->fetch()) { echo json_encode(['ok' => false, 'error' => 'Kayıt bulunamadı']); exit; }
    require_once __DIR__ . '/config/helpers.php';
    [$_kIn, $_kArg] = bm_kapsam($record_id, 'lp.loading_record_id');
    $st = db()->prepare("
        SELECT pm.id AS pm_id, pm.loading_pallet_id, pm.material_id, pm.quantity,
               m.name AS material_name, m.type AS material_type,
               lp.palet_no, lp.kasa_adeti, lp.size, lp.brut_kg,
               kc.name AS kasa_cinsi_adi
        FROM pallet_materials pm
        JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
        JOIN material_definitions m ON m.id = pm.material_id
        LEFT JOIN material_definitions kc ON kc.id = lp.kasa_cinsi_id
        WHERE {$_kIn}
        ORDER BY m.name, CAST(lp.palet_no AS UNSIGNED), lp.id
    ");
    $st->execute($_kArg);
    $rows = $st->fetchAll();
    $groups = [];
    foreach ($rows as $row) {
        $mid  = (int)$row['material_id'];
        $basis = material_calc_basis((string)$row['material_type'], (string)$row['material_name']);
        $eff   = $basis === 'kasa'
            ? round((float)$row['quantity'] * (int)$row['kasa_adeti'], 3)
            : (float)$row['quantity'];
        if (!isset($groups[$mid])) {
            $groups[$mid] = ['material_id' => $mid, 'material_name' => $row['material_name'],
                             'pallet_count' => 0, 'total_quantity' => 0, 'pallets' => []];
        }
        $groups[$mid]['pallet_count']++;
        $groups[$mid]['total_quantity'] = round($groups[$mid]['total_quantity'] + $eff, 3);
        $groups[$mid]['pallets'][] = [
            'pm_id' => (int)$row['pm_id'], 'pallet_id' => (int)$row['loading_pallet_id'],
            'pallet_no' => $row['palet_no'], 'quantity' => $eff,
            'kasa_cinsi_adi' => $row['kasa_cinsi_adi'], 'size' => $row['size'],
            'kasa_adeti' => (int)$row['kasa_adeti'], 'brut_kg' => (float)$row['brut_kg'],
        ];
    }
    echo json_encode(['ok' => true, 'groups' => array_values($groups)]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$body       = json_decode(file_get_contents('php://input'), true) ?? [];
csrf_check($body['csrf'] ?? null);

$record_id  = (int)($body['record_id'] ?? 0);
role_require_record_access($record_id, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? 'edit' : 'read');
$pallet_ids = array_values(array_unique(array_map('intval', (array)($body['pallet_ids'] ?? []))));
// v693: ihracat faturası kesilmiş araç yüklemesinde malzeme değiştirilmez (kullanıcı kararı).
if ($record_id > 0 && syk_fatura_kilidi(db(), $record_id)) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'Bu araç yüklemesine ihracat faturası kesildi; malzeme değiştirilemez.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$_bm_baslik = $record_id > 0 && bm_baslik($record_id);
[$_kIn, $_kArg, $_kSira] = $record_id > 0 ? bm_kapsam($record_id, 'lp.loading_record_id') : ['1 = 0', [], '1'];

// Bir paletin dara/net değerlerini mevcut malzemelere göre yeniden hesaplar (dara = kasa+palet).
function ms_recompute_pallet(PDO $pdo, int $pid): void {
    if (!empty($GLOBALS['_bm_baslik'])) return;   // v686: SEBO başlığı → SEBO darası korunur
    $st_p = $pdo->prepare("SELECT * FROM loading_pallets WHERE id=?");
    $st_p->execute([$pid]);
    $pallet = $st_p->fetch();
    if (!$pallet) return;
    $st_m = $pdo->prepare("SELECT material_id, quantity FROM pallet_materials WHERE loading_pallet_id=?");
    $st_m->execute([$pid]);
    $mats = array_map(fn($mi) => ['material_id' => $mi['material_id'], 'quantity' => $mi['quantity']], $st_m->fetchAll());
    $c = compute_pallet_row([
        'palet_no' => $pallet['palet_no'], 'kasa_adeti' => $pallet['kasa_adeti'], 'size' => $pallet['size'],
        'brut_kg' => $pallet['brut_kg'], 'kasa_cinsi_id' => $pallet['kasa_cinsi_id'],
        'palet_tipi_id' => $pallet['palet_tipi_id'], 'urun_cinsi' => $pallet['urun_cinsi'],
        'urun_cesidi' => $pallet['urun_cesidi'] ?? '',
        'depo' => $pallet['depo'], 'materials' => $mats,
    ]);
    $pdo->prepare("UPDATE loading_pallets SET dara_kg=?, net_kg=? WHERE id=?")
        ->execute([$c['dara_kg'], $c['net_kg'], $pid]);
}

// ── Toplu giydirme/sarf malzeme silme (seçili veya tümü) ─────────
if (in_array($body['action'] ?? '', ['delete_selected_materials', 'delete_all_extra_materials'], true)) {
    if ($record_id <= 0) { echo json_encode(['ok' => false, 'error' => 'Geçersiz kayıt']); exit; }

    // Kilit kontrolü — yüklendi/kilitli kayıtta yalnız records.unlock olanlar değiştirebilir
    $lr = db()->prepare("SELECT locked_at, durum FROM loading_records WHERE id=?");
    $lr->execute([$record_id]);
    $lrow = $lr->fetch();
    if (!$lrow) { echo json_encode(['ok' => false, 'error' => 'Kayıt bulunamadı']); exit; }
    $locked = !empty($lrow['locked_at']) || (($lrow['durum'] ?? '') === 'yuklendi') || syk_bagli_kilitli(db(), $record_id);   // v686
    if ($locked && !can('records.unlock')) {
        echo json_encode(['ok' => false, 'error' => 'Kayıt kilitli; malzeme değişikliği yapılamaz.']); exit;
    }

    $pdo = db();
    // Yalnızca BU kayda ait paletlerin pallet_materials satırları (kasa/palet asla burada değil)
    if (($body['action']) === 'delete_selected_materials') {
        $pm_ids = array_values(array_unique(array_map('intval', (array)($body['pm_ids'] ?? []))));
        if (empty($pm_ids)) { echo json_encode(['ok' => false, 'error' => 'Silinecek malzeme seçilmedi']); exit; }
        $ph  = implode(',', array_fill(0, count($pm_ids), '?'));
        $sel = $pdo->prepare(
            "SELECT pm.id, pm.loading_pallet_id, pm.material_id, m.name AS material_name
             FROM pallet_materials pm
             JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
             LEFT JOIN material_definitions m ON m.id = pm.material_id
             WHERE {$_kIn} AND pm.id IN ($ph)"
        );
        $sel->execute(array_merge($_kArg, $pm_ids));
    } else {
        $sel = $pdo->prepare(
            "SELECT pm.id, pm.loading_pallet_id, pm.material_id, m.name AS material_name
             FROM pallet_materials pm
             JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
             LEFT JOIN material_definitions m ON m.id = pm.material_id
             WHERE {$_kIn}"
        );
        $sel->execute($_kArg);
    }
    $rows = $sel->fetchAll();
    if (empty($rows)) { echo json_encode(['ok' => true, 'deleted' => 0]); exit; }

    $del_ids   = array_map('intval', array_column($rows, 'id'));
    $pallets_a = array_values(array_unique(array_map('intval', array_column($rows, 'loading_pallet_id'))));
    $names     = array_values(array_unique(array_filter(array_column($rows, 'material_name'))));

    $pdo->beginTransaction();
    try {
        $ph2 = implode(',', array_fill(0, count($del_ids), '?'));
        $pdo->prepare("DELETE FROM pallet_materials WHERE id IN ($ph2)")->execute($del_ids);
        foreach ($pallets_a as $pid) { ms_recompute_pallet($pdo, $pid); }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]); exit;
    }

    bm_sync($record_id);   // stok hareketlerini güncelle
    audit_log_event('bulk_delete_materials', 'records', $record_id, null, [
        'silinen_satir' => count($del_ids),
        'malzemeler'    => implode(', ', array_slice($names, 0, 15)),
    ]);
    echo json_encode(['ok' => true, 'deleted' => count($del_ids)]);
    exit;
}

// ── Malzeme sil ──────────────────────────────────────────────────
if (($body['action'] ?? '') === 'delete') {
    $pm_id = (int)($body['pm_id'] ?? 0);
    if ($pm_id <= 0 || $record_id <= 0) {
        echo json_encode(['ok' => false, 'error' => 'Geçersiz parametre']); exit;
    }
    $st = db()->prepare(
        "SELECT pm.id, pm.loading_pallet_id FROM pallet_materials pm
         JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
         WHERE pm.id = ? AND {$_kIn}"
    );
    $st->execute(array_merge([$pm_id], $_kArg));
    $pm_row = $st->fetch();
    if (!$pm_row) {
        echo json_encode(['ok' => false, 'error' => 'Malzeme bulunamadı']); exit;
    }
    $pid = (int)$pm_row['loading_pallet_id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM pallet_materials WHERE id = ?")->execute([$pm_id]);
        if (!$_bm_baslik) {   // v686: SEBO başlığında dara/net yeniden hesaplanmaz
        $st_p = $pdo->prepare("SELECT * FROM loading_pallets WHERE id=?");
        $st_p->execute([$pid]);
        $pallet = $st_p->fetch();
        $st_m = $pdo->prepare("SELECT material_id, quantity FROM pallet_materials WHERE loading_pallet_id=?");
        $st_m->execute([$pid]);
        $mats = array_map(
            fn($mi) => ['material_id' => $mi['material_id'], 'quantity' => $mi['quantity']],
            $st_m->fetchAll()
        );
        $computed = compute_pallet_row([
            'palet_no'      => $pallet['palet_no'],
            'kasa_adeti'    => $pallet['kasa_adeti'],
            'size'          => $pallet['size'],
            'brut_kg'       => $pallet['brut_kg'],
            'kasa_cinsi_id' => $pallet['kasa_cinsi_id'],
            'palet_tipi_id' => $pallet['palet_tipi_id'],
            'urun_cinsi'    => $pallet['urun_cinsi'],
            'urun_cesidi'   => $pallet['urun_cesidi'] ?? '',
            'depo'          => $pallet['depo'],
            'materials'     => $mats,
        ]);
        $pdo->prepare("UPDATE loading_pallets SET dara_kg=?, net_kg=? WHERE id=?")
            ->execute([$computed['dara_kg'], $computed['net_kg'], $pid]);
        }
        $pdo->commit();
        bm_sync($record_id);   // palet malzemesi silindi → stok hareketlerini güncelle
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Malzeme bazlı tüm paletlerden sil ──────────────────────────────
if (($body['action'] ?? '') === 'delete_material_all_pallets') {
    $material_id = (int)($body['material_id'] ?? 0);
    if ($material_id <= 0 || $record_id <= 0) {
        echo json_encode(['ok' => false, 'error' => 'Geçersiz parametre']); exit;
    }
    $lr = db()->prepare("SELECT locked_at, durum FROM loading_records WHERE id=?");
    $lr->execute([$record_id]);
    $lrow = $lr->fetch();
    if (!$lrow) { echo json_encode(['ok' => false, 'error' => 'Kayıt bulunamadı']); exit; }
    $locked = !empty($lrow['locked_at']) || (($lrow['durum'] ?? '') === 'yuklendi') || syk_bagli_kilitli(db(), $record_id);   // v686
    if ($locked && !can('records.unlock')) {
        echo json_encode(['ok' => false, 'error' => 'Kayıt kilitli; malzeme değişikliği yapılamaz.']); exit;
    }
    $pdo = db();
    $sel = $pdo->prepare("
        SELECT pm.id, pm.loading_pallet_id, m.name AS material_name
        FROM pallet_materials pm
        JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
        LEFT JOIN material_definitions m ON m.id = pm.material_id
        WHERE {$_kIn} AND pm.material_id = ?
    ");
    $sel->execute(array_merge($_kArg, [$material_id]));
    $rows = $sel->fetchAll();
    if (empty($rows)) { echo json_encode(['ok' => true, 'deleted' => 0]); exit; }
    $del_ids   = array_map('intval', array_column($rows, 'id'));
    $pallets_a = array_values(array_unique(array_map('intval', array_column($rows, 'loading_pallet_id'))));
    $mat_name  = $rows[0]['material_name'] ?? '';
    $pdo->beginTransaction();
    try {
        $ph3 = implode(',', array_fill(0, count($del_ids), '?'));
        $pdo->prepare("DELETE FROM pallet_materials WHERE id IN ($ph3)")->execute($del_ids);
        foreach ($pallets_a as $pid) { ms_recompute_pallet($pdo, $pid); }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]); exit;
    }
    bm_sync($record_id);
    audit_log_event('delete_material_all_pallets', 'records', $record_id, null, [
        'material_id' => $material_id, 'material_name' => $mat_name, 'silinen_satir' => count($del_ids),
    ]);
    echo json_encode(['ok' => true, 'deleted' => count($del_ids)]);
    exit;
}

// Eski (tekli) format → yeni array formatına çevir
if (!empty($body['material_id'])) {
    $mid = (int)$body['material_id'];
    $qty = array_key_exists('quantity', $body) ? parse_decimal($body['quantity']) : 1.0;
    $materials_input = ($mid > 0 && $qty > 0) ? [['material_id' => $mid, 'quantity' => $qty]] : [];
} else {
    $materials_input = [];
    foreach ((array)($body['materials'] ?? []) as $m) {
        if (!is_array($m)) continue;
        $mid = (int)($m['material_id'] ?? 0);
        $qty = array_key_exists('quantity', $m) ? parse_decimal($m['quantity']) : 1.0;
        if ($mid > 0 && $qty > 0) $materials_input[] = ['material_id' => $mid, 'quantity' => $qty];
    }
}

if ($record_id <= 0 || empty($materials_input) || empty($pallet_ids)) {
    echo json_encode(['error' => 'Eksik veya geçersiz parametre']);
    exit;
}

// Tüm malzemelerin aktif olduğunu doğrula
$mat_ids   = array_values(array_unique(array_column($materials_input, 'material_id')));
$place     = implode(',', array_fill(0, count($mat_ids), '?'));
$has_maxpc = db_has_column('material_definitions', 'max_pallet_count');
$mat_cols  = 'id, name, unit_dara_kg, type' . ($has_maxpc ? ', max_pallet_count' : '');
$st        = db()->prepare("SELECT $mat_cols FROM material_definitions WHERE id IN ($place) AND is_active=1");
$st->execute($mat_ids);
$mats_db = array_column($st->fetchAll(), null, 'id');

foreach ($materials_input as $m) {
    if (!isset($mats_db[$m['material_id']])) {
        echo json_encode(['error' => 'Malzeme bulunamadı: #' . $m['material_id']]);
        exit;
    }
    // TÜR DOĞRULAMASI — asıl koruma burada. Önceden yalnız "var mı, aktif mi"
    // kontrol ediliyordu; bu yüzden lookup tanımları (telefon, alıcı, şoför,
    // plaka, firma…) palete MALZEME olarak kaydedilebiliyordu. Böyle bir satır
    // dara/stok hesaplarına ve malzeme raporlarına karışır.
    $_mtype = (string)($mats_db[$m['material_id']]['type'] ?? '');
    if (!is_pallet_material_type($_mtype)) {
        echo json_encode([
            'error' => 'Bu tanım palete malzeme olarak eklenemez: '
                     . ($mats_db[$m['material_id']]['name'] ?? ('#' . $m['material_id']))
                     . ' (tür: ' . ($_mtype !== '' ? $_mtype : '?') . ')',
        ]);
        exit;
    }
}

// Sadece bu kayda ait geçerli paletleri al
$place2    = implode(',', array_fill(0, count($pallet_ids), '?'));
$st        = db()->prepare("SELECT lp.id FROM loading_pallets lp WHERE lp.id IN ($place2) AND {$_kIn}");
$st->execute(array_merge($pallet_ids, $_kArg));
$valid_ids = array_column($st->fetchAll(), 'id');

if (empty($valid_ids)) {
    echo json_encode(['error' => 'Bu kayda ait geçerli palet bulunamadı']);
    exit;
}

$pdo = db();

// Malzeme başına maks. palet sayısı sınırı (material_definitions.max_pallet_count).
// Kayıttaki paletler sira_no/id sırasına göre ilk N tanesi seçilir — böylece "Casus"
// gibi sınırlı malzemeler, kaç palet seçilirse seçilsin her zaman aynı ilk paletlere
// eklenir. NULL/0 = sınırsız → seçilen tüm paletlere eklenir.
$st_ord = $pdo->prepare("SELECT lp.id FROM loading_pallets lp WHERE {$_kIn} ORDER BY {$_kSira}, lp.sira_no, lp.id");
$st_ord->execute($_kArg);
$ordered_record_pallets = array_column($st_ord->fetchAll(), 'id');
$ordered_valid_pallets  = array_values(array_intersect($ordered_record_pallets, $valid_ids));

$mat_allowed = []; // material_id => null (sınırsız) | [pallet_id => true]
foreach ($materials_input as $m) {
    $mid = $m['material_id'];
    if (array_key_exists($mid, $mat_allowed)) continue;
    $limit = (int)($mats_db[$mid]['max_pallet_count'] ?? 0);
    $mat_allowed[$mid] = $limit > 0 ? array_flip(array_slice($ordered_valid_pallets, 0, $limit)) : null;
}

require_once __DIR__ . '/config/yukleme_stok_kopru.php';
$_bm_sarf_kolon = yukleme_stok_sarf_kolon_var($pdo);
$_bm_stok_esle  = [];
if ($_bm_sarf_kolon) {
    foreach ($materials_input as $m) {
        $mid = $m['material_id'];
        if (array_key_exists($mid, $_bm_stok_esle)) continue;
        $verilen = (int)($m['stok_kart_id'] ?? 0);
        $_bm_stok_esle[$mid] = $verilen > 0
            ? $verilen
            : yukleme_stok_kart_esle_ad($pdo, (string)($mats_db[$mid]['name'] ?? ''));
    }
}

$pdo->beginTransaction();

try {
    foreach ($valid_ids as $pid) {
        foreach ($materials_input as $m) {
            $mid     = $m['material_id'];

            // Palet sayısı sınırlı malzeme (ör. Casus) → yalnız izinli paletlere eklenir
            if ($mat_allowed[$mid] !== null && !isset($mat_allowed[$mid][$pid])) {
                continue;
            }

            // Tek-çarpım kuralı: malzeme DB'ye HAM (girilen) adet olarak yazılır.
            // Kasa-bazlı çarpım (kasa_etiketi/şale/kenar kartonu vb.) görüntü/stok
            // hesabında material_calc_basis ile bir kez yapılır → ekle/düzenle balon yapmaz.
            $qty = $m['quantity'];
            $skId = $_bm_sarf_kolon ? ($_bm_stok_esle[$mid] ?? null) : null;

            $st_chk = $pdo->prepare(
                "SELECT id, quantity FROM pallet_materials WHERE loading_pallet_id=? AND material_id=?"
            );
            $st_chk->execute([$pid, $mid]);
            $existing = $st_chk->fetch();

            // Sarf/giydirme malzeme darası HİÇBİR yere girmez → total_dara_kg her zaman 0
            if ($existing) {
                $new_qty = round(parse_decimal($existing['quantity']) + $qty, 3);   // DB "90.000" → 90
                if ($_bm_sarf_kolon && $skId !== null) {
                    $pdo->prepare("UPDATE pallet_materials SET quantity=?, total_dara_kg=0, stok_kart_id=COALESCE(stok_kart_id, ?) WHERE id=?")
                        ->execute([$new_qty, $skId, (int)$existing['id']]);
                } else {
                    $pdo->prepare("UPDATE pallet_materials SET quantity=?, total_dara_kg=0 WHERE id=?")
                        ->execute([$new_qty, (int)$existing['id']]);
                }
            } else {
                if ($_bm_sarf_kolon) {
                    $pdo->prepare(
                        "INSERT INTO pallet_materials (loading_pallet_id, material_id, stok_kart_id, quantity, total_dara_kg)
                         VALUES (?,?,?,?,0)"
                    )->execute([$pid, $mid, $skId, $qty]);
                } else {
                    $pdo->prepare(
                        "INSERT INTO pallet_materials (loading_pallet_id, material_id, quantity, total_dara_kg)
                         VALUES (?,?,?,0)"
                    )->execute([$pid, $mid, $qty]);
                }
            }
        }

        // Dara/net yeniden hesapla (v686: SEBO başlığında atlanır — SEBO darası korunur)
        if ($_bm_baslik) continue;
        $st_p = $pdo->prepare("SELECT * FROM loading_pallets WHERE id=?");
        $st_p->execute([$pid]);
        $pallet = $st_p->fetch();

        $st_m = $pdo->prepare("SELECT material_id, quantity FROM pallet_materials WHERE loading_pallet_id=?");
        $st_m->execute([$pid]);
        $mats = array_map(
            fn($mi) => ['material_id' => $mi['material_id'], 'quantity' => $mi['quantity']],
            $st_m->fetchAll()
        );

        $computed = compute_pallet_row([
            'palet_no'      => $pallet['palet_no'],
            'kasa_adeti'    => $pallet['kasa_adeti'],
            'size'          => $pallet['size'],
            'brut_kg'       => $pallet['brut_kg'],
            'kasa_cinsi_id' => $pallet['kasa_cinsi_id'],
            'palet_tipi_id' => $pallet['palet_tipi_id'],
            'urun_cinsi'    => $pallet['urun_cinsi'],
            'urun_cesidi'   => $pallet['urun_cesidi'] ?? '',
            'depo'          => $pallet['depo'],
            'materials'     => $mats,
        ]);

        $pdo->prepare("UPDATE loading_pallets SET dara_kg=?, net_kg=? WHERE id=?")
            ->execute([$computed['dara_kg'], $computed['net_kg'], $pid]);
    }

    $pdo->commit();
    bm_sync($record_id);   // palet malzemesi eklendi → stok hareketlerini güncelle
    $added_summary = [];
    foreach ($materials_input as $m) {
        $mname = (string)($mats_db[$m['material_id']]['name'] ?? ('#' . $m['material_id']));
        $added_summary[] = $mname . ' x' . $m['quantity'];
    }
    audit_log_event('bulk_add_materials', 'records', $record_id, null, [
        'malzemeler'   => implode(', ', array_slice($added_summary, 0, 15)),
        'palet_sayisi' => count($valid_ids),
    ]);
    echo json_encode(['ok' => true, 'updated' => count($valid_ids)]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['error' => $e->getMessage()]);
}
