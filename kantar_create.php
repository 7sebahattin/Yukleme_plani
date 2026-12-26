<?php
// =========================================================
// kantar_create.php - Yeni mal kabul fişi oluştur
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kantar_alanlari_core.php';
// v612: kasa/palet birim darası stok kartlarından, depo yalnız depot_options (eski Tanımlar yok)
require_once __DIR__ . '/config/kantar_kaynak.php';
$auth_user = require_login();
require_perm('kantar.create');

if (!function_exists('_parse_kp_rows')) {
    function _parse_kp_rows(mixed $raw, array $kasa_list, array $palet_list): array {
        $rows = []; $kasa_tot = 0.0; $palet_tot = 0.0;
        $first_kasa = ''; $first_palet = '';
        $tot_kasa_say = 0; $tot_palet_say = 0;
        if (is_array($raw)) {
            foreach ($raw as $row) {
                $tip   = in_array($row['tip'] ?? '', ['kasa','palet']) ? $row['tip'] : 'kasa';
                $cinsi = function_exists('tr_buyuk') ? tr_buyuk((string)($row['cinsi'] ?? '')) : trim((string)($row['cinsi'] ?? ''));
                $sayisi = max(0, (int)($row['sayisi'] ?? 0));
                if ($cinsi === '' || $sayisi <= 0) continue;
                $birim = 0.0;
                $list  = $tip === 'kasa' ? $kasa_list : $palet_list;
                foreach ($list as $kd) {
                    $esl = function_exists('kantar_fold') ? (kantar_fold((string)$kd['name']) === kantar_fold($cinsi)) : ($kd['name'] === $cinsi);
                    if ($esl) { $cinsi = (string)$kd['name']; $birim = (float)$kd['unit_dara_kg']; break; }
                }
                // Birim dara formda düzenlenebilir: dolu gelirse o kullanılır, boşsa tanımdaki değer
                if (isset($row['birim_dara_kg']) && trim((string)$row['birim_dara_kg']) !== '') $birim = max(0.0, round(kantar_num($row['birim_dara_kg']), 3));
                $rows[] = ['tip' => $tip, 'cinsi' => $cinsi, 'sayisi' => $sayisi, 'birim_dara_kg' => $birim];
                if ($tip === 'kasa') { $kasa_tot += $sayisi * $birim; $tot_kasa_say += $sayisi; if ($first_kasa === '') $first_kasa = $cinsi; }
                else                 { $palet_tot += $sayisi * $birim; $tot_palet_say += $sayisi; if ($first_palet === '') $first_palet = $cinsi; }
            }
        }
        $kasa_unit  = $tot_kasa_say  > 0 ? round($kasa_tot  / $tot_kasa_say,  3) : 0.0;
        $palet_unit = $tot_palet_say > 0 ? round($palet_tot / $tot_palet_say, 3) : 0.0;
        return [$rows, $kasa_tot, $palet_tot, $first_kasa, $first_palet, $tot_kasa_say, $tot_palet_say, $kasa_unit, $palet_unit];
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: kantar.php?yeni=1', true, 302);
    exit;
}

$is_ajax = (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest')
    || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

// Kasa/palet birim darası: ambalaj tipi kasa/palet olan aktif stok kartları (stok_kartlar.birim_dara_kg); şema yoksa [] → formdaki dara kullanılır
$kasa_list  = kantar_ambalaj_listesi(db(), 'kasa');
$palet_list = kantar_ambalaj_listesi(db(), 'palet');

$fis = [
    'fis_no' => '', 'plaka' => '', 'firma_adi' => '',
    'giris_tarih' => date('Y-m-d\TH:i'), 'cikis_tarih' => '', 'operator_adi' => '',
    'malin_cinsi' => '', 'geldigi_yer' => '', 'gittigi_yer' => '',
    'aciklama' => '',
    'sofor' => '', 'mal_sahibi' => '', 'mustahsil' => '', 'bahce' => '', 'urun_fiyati' => '',   // ek alanlar (kolonlar migrate.php kartından)
    // Yeni fişte depo varsayılanı = aktif depo
    'depo' => (function_exists('active_depot') ? active_depot() : null) ?? '',
    'parti_no' => '',
    'tartim1' => '', 'alibi1' => '',
    'tartim2' => '', 'alibi2' => '',
];
$errors = [];
$is_server_error = false;

csrf_check($_POST['csrf'] ?? null);

foreach (array_keys($fis) as $k) {
    $fis[$k] = trim((string)($_POST[$k] ?? ''));
}

// Tarih yalnız gün olarak gelir; saat kayıtta korunur
$fis['giris_tarih'] = kantar_tarih_birlestir($fis['giris_tarih'], '');

// ── Normalleştir ──────────────────────────────────────
$fis['firma_adi']   = normalize_firma($fis['firma_adi']);
$fis['malin_cinsi'] = normalize_urun($fis['malin_cinsi']);
$fis['depo']        = normalize_depo($fis['depo']);
role_require_depot_value($fis['depo']);
foreach (['operator_adi', 'geldigi_yer', 'gittigi_yer', 'parti_no', 'sofor', 'mal_sahibi', 'mustahsil', 'bahce'] as $_tf) {
    if ($fis[$_tf] !== '') $fis[$_tf] = tr_buyuk($fis[$_tf]);
}
if ($fis['plaka'] !== '') $fis['plaka'] = tr_buyuk_ascii($fis['plaka']);
if ($fis['aciklama'] !== '') $fis['aciklama'] = tr_buyuk($fis['aciklama'], true);

// ── Zorunlu alan kontrolü ─────────────────────────────
if ($fis['giris_tarih'] === '') $errors[] = 'Geçerli bir tarih girin.';
if ($fis['firma_adi']   === '') $errors[] = 'Firma adı zorunludur.';
if ($fis['malin_cinsi'] === '') $errors[] = 'Ürün zorunludur.';
if ($fis['depo']        === '') $errors[] = 'Depo zorunludur.';
elseif (($_depoHata = kantar_depo_hatasi($fis['depo'])) !== null) $errors[] = $_depoHata;   // serbest depo adı yazılamaz
$_t1c = kantar_num($fis['tartim1']);
$_t2c = kantar_num($fis['tartim2']);
if (max(0.0, $_t1c - $_t2c) <= 0) {
    $errors[] = 'Net KG sıfırdan büyük olmalıdır (1. tartım > 2. tartım).';
}

$foto_raw = trim((string)($_POST['foto_data'] ?? ''));
$foto_val = null;
if ($foto_raw !== '') {
    $foto_parsed = kantar_foto_dogrula($foto_raw);
    if ($foto_parsed === null) {
        $errors[] = 'Geçersiz veya desteklenmeyen fotoğraf biçimi (yalnızca JPEG, PNG, WebP).';
    } else {
        $foto_val = $foto_parsed['data'];
    }
}

// v612: eski Tanımlar'a otomatik tanım YAZILMAZ — adlar fişte metin olarak saklanır;
// yeni cari / stok kartı formdaki "⚡ Hızlı ekle" (ortak pencere) ya da ilgili modülden açılır.

if (empty($errors)) try {
    $t1  = kantar_num($fis['tartim1']);
    $t2  = kantar_num($fis['tartim2']);
    $net = max(0, $t1 - $t2);

    // Kasa/palet satırlarını işle
    [$kp_rows, $kasa_tot_dara, $palet_tot_dara, $first_kasa, $first_palet, $tot_kasa_say, $tot_palet_say, $kasa_dara_val, $palet_dara_val] = _parse_kp_rows($_POST['kp_rows'] ?? [], $kasa_list, $palet_list);

    $pdo = db();
    $txAcildi = !$pdo->inTransaction();
    if ($txAcildi) $pdo->beginTransaction();

    // Boş fis_no ile eşzamanlı INSERT'ler UNIQUE(fis_no) üzerinde çakışmasın diye geçici benzersiz yer tutucu
    $elleFisNo    = $fis['fis_no'] !== '';
    $ilkFisNo     = $elleFisNo ? $fis['fis_no'] : ('__TMP_' . bin2hex(random_bytes(8)));
    $final_fis_no = $ilkFisNo;

    if ($elleFisNo) {
        $dupSt = $pdo->prepare('SELECT id FROM kantar_fisleri WHERE fis_no = ? LIMIT 1');
        $dupSt->execute([$ilkFisNo]);
        if ($dupSt->fetchColumn()) {
            if ($txAcildi && $pdo->inTransaction()) $pdo->rollBack();
            $errors[] = 'Bu fiş numarası zaten kayıtlı: ' . $fis['fis_no'];
        }
    }

    if (empty($errors)) {
        $pdo->prepare(
            "INSERT INTO kantar_fisleri
             (fis_no, plaka, firma_adi, giris_tarih, cikis_tarih, operator_adi,
              malin_cinsi, geldigi_yer, gittigi_yer,
              palet_sayisi, palet_cinsi, kasa_cinsi, kasa_sayisi,
              aciklama, depo, parti_no,
              tartim1, alibi1, tartim2, alibi2, net_kg,
              kasa_dara, palet_dara, kasa_dara_total, palet_dara_total, foto_data)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $ilkFisNo,
            strtoupper($fis['plaka']),
            $fis['firma_adi'],
            $fis['giris_tarih'],
            $fis['cikis_tarih'],
            $fis['operator_adi'],
            $fis['malin_cinsi'],
            $fis['geldigi_yer'],
            $fis['gittigi_yer'],
            $tot_palet_say,
            $first_palet,
            $first_kasa,
            $tot_kasa_say,
            $fis['aciklama'],
            $fis['depo'],
            $fis['parti_no'],
            $t1,
            $fis['alibi1'],
            $t2,
            $fis['alibi2'],
            $net,
            $kasa_dara_val,
            $palet_dara_val,
            $kasa_tot_dara,
            $palet_tot_dara,
            $foto_val,
        ]);
        $fis_id = (int)$pdo->lastInsertId();

        // Fiş no boşsa ID'yi kullan; çakışma (UNIQUE 23000 dahil) varsa "-2", "-3" şeklinde yeniden dene (B-23)
        if (!$elleFisNo) {
            $base   = (string)$fis_id;
            $try    = $base;
            $suffix = 1;
            $chk    = $pdo->prepare("SELECT COUNT(*) FROM kantar_fisleri WHERE fis_no = ? AND id != ?");
            $updNo  = $pdo->prepare("UPDATE kantar_fisleri SET fis_no = ? WHERE id = ?");
            $atandi = false;
            for ($deneme = 0; $deneme < 50; $deneme++) {
                $chk->execute([$try, $fis_id]);
                if ((int)$chk->fetchColumn() > 0) {
                    $try = $base . '-' . (++$suffix);
                    continue;
                }
                try {
                    $updNo->execute([$try, $fis_id]);
                    $atandi = true;
                    break;
                } catch (PDOException $ue) {
                    if ((string)$ue->getCode() !== '23000') throw $ue;
                    $try = $base . '-' . (++$suffix);
                }
            }
            if (!$atandi) throw new RuntimeException('Benzersiz fiş numarası üretilemedi.');
            $final_fis_no = $try;
        }

        // Kasa/palet satırlarını kaydet
        if (!empty($kp_rows)) {
            $kp_st = $pdo->prepare("INSERT INTO kantar_kasa_palet_satir (fis_id, tip, cinsi, sayisi, birim_dara_kg) VALUES (?,?,?,?,?)");
            foreach ($kp_rows as $row) {
                $kp_st->execute([$fis_id, $row['tip'], $row['cinsi'], $row['sayisi'], $row['birim_dara_kg']]);
            }
        }

        // Grupları kaydet
        if (!empty($_POST['gruplar']) && is_array($_POST['gruplar'])) {
            $gst = $pdo->prepare("INSERT INTO kantar_gruplar (fis_id, sira, grup_adi, palet_sayisi, kasa_adedi, kasa_dara_kg, palet_dara_kg, brut_kg) VALUES (?,?,?,?,?,?,?,?)");
            $sira = 0;
            foreach ($_POST['gruplar'] as $g) {
                $ga = normalize_firma(trim((string)($g['grup_adi'] ?? '')));
                if ($ga === '') continue;
                $gst->execute([$fis_id, ++$sira, $ga, (int)kantar_num($g['palet_sayisi'] ?? 0), (int)kantar_num($g['kasa_adedi'] ?? 0), kantar_num($g['kasa_dara_kg'] ?? 0), kantar_num($g['palet_dara_kg'] ?? 0), kantar_num($g['brut_kg'] ?? 0)]);
            }
        }
        // Ek alanlar (şoför, malın sahibi, müstahsil, bahçe, ürün fiyatı): yalnız kolonlar kuruluysa yazılır
        kantar_alanlari_yaz($pdo, $fis_id, $_POST);
        if ($txAcildi && $pdo->inTransaction()) $pdo->commit();
        audit_log_event('create', 'kantar', $fis_id, null, ['firma' => $fis['firma_adi'], 'tarih' => $fis['giris_tarih'], 'net_kg' => $net]);
        set_flash('success', 'Mal kabul fişi oluşturuldu (#' . $fis_id . ').');
        if ($is_ajax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'       => true,
                'id'       => $fis_id,
                'fis_no'   => $final_fis_no,
                'redirect' => 'kantar.php',
                'view_url' => 'kantar_view.php?id=' . $fis_id,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: kantar_view.php?id=' . $fis_id);
        exit;
    }

} catch (PDOException $e) {
    if (isset($txAcildi) && $txAcildi && isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    if ((string)$e->getCode() === '23000' && $fis['fis_no'] !== '') {
        $errors[] = 'Bu fiş numarası zaten kayıtlı: ' . $fis['fis_no'];
    } else {
        error_log('[kantar_create] ' . $e->getMessage());
        $errors[] = 'Kayıt sırasında hata oluştu.';
        $is_server_error = true;
    }
} catch (Throwable $e) {
    if (isset($txAcildi) && $txAcildi && isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[kantar_create] ' . $e->getMessage());
    $errors[] = 'Kayıt sırasında hata oluştu.';
    $is_server_error = true;
} // end if empty($errors) try

if ($is_ajax) {
    http_response_code($is_server_error ? 500 : 422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'errors' => $errors], JSON_UNESCAPED_UNICODE);
    exit;
}

set_flash('error', implode(' ', $errors));
header('Location: kantar.php?yeni=1', true, 302);
exit;
