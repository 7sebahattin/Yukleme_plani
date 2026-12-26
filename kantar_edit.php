<?php
// =========================================================
// kantar_edit.php - Mal kabul fişi düzenle
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/kantar_alanlari_core.php';
// v612: kasa/palet birim darası stok kartlarından, depo yalnız depot_options (eski Tanımlar yok)
require_once __DIR__ . '/config/kantar_kaynak.php';
$auth_user = require_login();
require_perm('kantar.edit');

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

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
role_require_kantar_scope($id);
if ($id <= 0) {
    set_flash('error', 'Geçersiz fiş.');
    header('Location: kantar.php'); exit;
}

$st = db()->prepare("SELECT * FROM kantar_fisleri WHERE id = ?");
$st->execute([$id]);
$fis = $st->fetch();
if (!$fis) {
    set_flash('error', 'Fiş bulunamadı.');
    header('Location: kantar.php'); exit;
}

// Kasa/palet birim darası: ambalaj tipi kasa/palet olan aktif stok kartları (stok_kartlar.birim_dara_kg); şema yoksa [] → formdaki dara kullanılır
$kasa_list  = kantar_ambalaj_listesi(db(), 'kasa');
$palet_list = kantar_ambalaj_listesi(db(), 'palet');

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);

    $eski_tarih = (string)($fis['giris_tarih'] ?? '');
    $eski_depo  = (string)($fis['depo'] ?? '');   // kayıtlı (listede olmayan eski) depo değişmediyse korunur
    $fields = [
        'fis_no', 'plaka', 'firma_adi', 'giris_tarih', 'cikis_tarih', 'operator_adi',
        'malin_cinsi', 'geldigi_yer', 'gittigi_yer',
        'aciklama', 'depo', 'parti_no',
        'sofor', 'mal_sahibi', 'mustahsil', 'bahce', 'urun_fiyati',   // ek alanlar (kolonlar migrate.php kartından)
        'tartim1', 'alibi1', 'tartim2', 'alibi2',
    ];
    foreach ($fields as $k) {
        $fis[$k] = trim((string)($_POST[$k] ?? ''));
    }

    if (isset($_POST['grup_dagitim'])) $fis['grup_dagitim'] = kantar_dagitim($_POST);   // gelmediyse (kolon yok) kayıtlı seçim kalır

    // Tarih yalnız gün olarak gelir; saat kayıtta korunur
    $fis['giris_tarih'] = kantar_tarih_birlestir($fis['giris_tarih'], $eski_tarih);

    // ── Normalleştir ──────────────────────────────────────
    $fis['firma_adi']   = normalize_firma($fis['firma_adi']);
    $fis['malin_cinsi'] = normalize_urun($fis['malin_cinsi']);
    $fis['depo']        = normalize_depo($fis['depo']);
    role_require_depot_value($fis['depo']);
    foreach (['operator_adi', 'geldigi_yer', 'gittigi_yer', 'parti_no', 'sofor', 'mal_sahibi', 'mustahsil', 'bahce'] as $_tf) {
        if (isset($fis[$_tf]) && $fis[$_tf] !== '') $fis[$_tf] = tr_buyuk($fis[$_tf]);
    }
    if (isset($fis['plaka']) && $fis['plaka'] !== '') $fis['plaka'] = tr_buyuk_ascii($fis['plaka']);
    if (isset($fis['aciklama']) && $fis['aciklama'] !== '') $fis['aciklama'] = tr_buyuk($fis['aciklama'], true);

    // ── Zorunlu alan kontrolü ─────────────────────────────
    if ($fis['giris_tarih'] === '') $errors[] = 'Geçerli bir tarih girin.';
    if ($fis['firma_adi']   === '') $errors[] = 'Firma adı zorunludur.';
    if ($fis['malin_cinsi'] === '') $errors[] = 'Ürün zorunludur.';
    if ($fis['depo']        === '') $errors[] = 'Depo zorunludur.';
    elseif (($_depoHata = kantar_depo_hatasi($fis['depo'], $eski_depo)) !== null) $errors[] = $_depoHata;   // serbest depo adı yazılamaz
    // Sayıya çevrilmiş hâli saklanır: hata olup form yeniden çizilince de aynı değer görünür
    $t1 = $fis['tartim1'] = kantar_num($fis['tartim1']);
    $t2 = $fis['tartim2'] = kantar_num($fis['tartim2']);
    if (max(0.0, $t1 - $t2) <= 0) {
        $errors[] = 'Net KG sıfırdan büyük olmalıdır (1. tartım > 2. tartım).';
    }

    $foto_raw = trim((string)($_POST['foto_data'] ?? ''));
    $foto_sql = '';
    $foto_val = null;
    if ($foto_raw === '__clear__') {
        $foto_sql = ', foto_data=NULL';
    } elseif ($foto_raw !== '') {
        $foto_parsed = kantar_foto_dogrula($foto_raw);
        if ($foto_parsed === null) {
            $errors[] = 'Geçersiz veya desteklenmeyen fotoğraf biçimi (yalnızca JPEG, PNG, WebP).';
        } else {
            $foto_sql = ', foto_data=?';
            $foto_val = $foto_parsed['data'];
        }
    }

    // v612: eski Tanımlar'a otomatik tanım YAZILMAZ — adlar fişte metin olarak saklanır.

    if (empty($errors)) try {
        $net = max(0, $t1 - $t2);

        [$kp_rows, $kasa_tot_dara, $palet_tot_dara, $first_kasa, $first_palet, $tot_kasa_say, $tot_palet_say, $kasa_dara_val, $palet_dara_val] = _parse_kp_rows($_POST['kp_rows'] ?? [], $kasa_list, $palet_list);

        $params = [
            $fis['fis_no'],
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
        ];
        if ($foto_val !== null) $params[] = $foto_val;
        $params[] = $id;

        // Fiş, kasa/palet satırları ve gruplar birlikte yazılır: biri hata verirse hiçbiri değişmez (satırlar silinmiş kalmaz)
        $pdo = db();
        $txAcildi = !$pdo->inTransaction();
        if ($txAcildi) $pdo->beginTransaction();

        $pdo->prepare(
            "UPDATE kantar_fisleri SET
             fis_no=?, plaka=?, firma_adi=?, giris_tarih=?, cikis_tarih=?, operator_adi=?,
             malin_cinsi=?, geldigi_yer=?, gittigi_yer=?,
             palet_sayisi=?, palet_cinsi=?, kasa_cinsi=?, kasa_sayisi=?,
             aciklama=?, depo=?, parti_no=?,
             tartim1=?, alibi1=?, tartim2=?, alibi2=?, net_kg=?,
             kasa_dara=?, palet_dara=?, kasa_dara_total=?, palet_dara_total=?
             {$foto_sql}
             WHERE id=?"
        )->execute($params);

        // Kasa/palet satırları: sil + yeniden ekle
        $pdo->prepare("DELETE FROM kantar_kasa_palet_satir WHERE fis_id=?")->execute([$id]);
        if (!empty($kp_rows)) {
            $kp_st = $pdo->prepare("INSERT INTO kantar_kasa_palet_satir (fis_id, tip, cinsi, sayisi, birim_dara_kg) VALUES (?,?,?,?,?)");
            foreach ($kp_rows as $row) {
                $kp_st->execute([$id, $row['tip'], $row['cinsi'], $row['sayisi'], $row['birim_dara_kg']]);
            }
        }

        // Grupları güncelle (mevcut sil → yeniden ekle)
        $pdo->prepare("DELETE FROM kantar_gruplar WHERE fis_id = ?")->execute([$id]);
        if (!empty($_POST['gruplar']) && is_array($_POST['gruplar'])) {
            $gst = $pdo->prepare("INSERT INTO kantar_gruplar (fis_id, sira, grup_adi, palet_sayisi, kasa_adedi, kasa_dara_kg, palet_dara_kg, brut_kg) VALUES (?,?,?,?,?,?,?,?)");
            $sira = 0;
            foreach ($_POST['gruplar'] as $g) {
                $ga = normalize_firma(trim((string)($g['grup_adi'] ?? '')));
                if ($ga === '') continue;
                $gst->execute([$id, ++$sira, $ga, (int)kantar_num($g['palet_sayisi'] ?? 0), (int)kantar_num($g['kasa_adedi'] ?? 0), kantar_num($g['kasa_dara_kg'] ?? 0), kantar_num($g['palet_dara_kg'] ?? 0), kantar_num($g['brut_kg'] ?? 0)]);
            }
        }
        // Ek alanlar: yalnız kolonlar kuruluysa yazılır
        kantar_alanlari_yaz($pdo, $id, $_POST);
        if ($txAcildi && $pdo->inTransaction()) $pdo->commit();
        audit_log_event('update', 'kantar', $id, null, ['firma' => $fis['firma_adi'], 'tarih' => $fis['giris_tarih'], 'net_kg' => $net]);
        set_flash('success', 'Fiş güncellendi.');
        header('Location: kantar_view.php?id=' . $id);
        exit;

    } catch (Throwable $e) {
        if (!empty($txAcildi) && isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        error_log('[kantar_edit] ' . $e->getMessage());
        $_ayniNo = false;
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            $_st = db()->prepare('SELECT 1 FROM kantar_fisleri WHERE fis_no = ? AND id <> ?');
            $_st->execute([$fis['fis_no'], $id]);
            $_ayniNo = $_st->fetchColumn() !== false;
        }
        if ($_ayniNo) $errors[] = $fis['fis_no'] === '' ? 'Fiş numarası boş bırakılamaz.' : 'Bu fiş numarası zaten kayıtlı: ' . $fis['fis_no'];
        else          $errors[] = 'Fiş güncellenemedi; kayıtlı bilgiler değişmedi. Kasa/palet ve grup satırlarındaki değişiklikleri yeniden girip tekrar deneyin.';
    }
}

$form_action  = 'kantar_edit.php?id=' . $id;
$title        = 'Mal Kabul Fişi Düzenle';
$submit_label = 'Güncelle';
$is_edit      = true;

render_header($title);
render_flash();

foreach ($errors as $e) {
    echo '<div class="flash flash-error">' . h($e) . '</div>';
}

include __DIR__ . '/_kantar_form.php';
echo kantar_hizli_bilesen(db());   // v612: ortak "Hızlı ekle" penceresi — kantarForm DIŞINDA, bir kez; izin/şema yoksa boş
render_footer();
