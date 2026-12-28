<?php
// =========================================================
// record_edit.php - Mevcut kayıt düzenle
// Strateji: paletleri sil-tekrar oluştur (basit ve güvenli)
// v691: SEBO'ya bağlı kayıtta (config/yp_sebo_form.php) paletler YERİNDE güncellenir, silinmez / yeniden yazılmaz.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/calc.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_yukleme_kayit.php';
require_once __DIR__ . '/config/yp_sebo_form.php';
$auth_user = require_login();
require_perm('records.edit');

$id = isset($_GET['id']) ? (int)$_GET['id'] : (int)($_POST['id'] ?? 0);
role_require_record_access($id, 'edit');
if ($id <= 0) {
    set_flash('error', 'Geçersiz kayıt.');
    header('Location: records.php'); exit;
}

// Depo sorumluluğu: aktif depo dışındaki kayıt düzenlenemez.
// Deposu boş (atanmamış) kayıtlar her depoda düzenlenebilir — taşıma öncesi kilitli kalmasın.
$_allowed_depots = function_exists('user_allowed_depots') ? user_allowed_depots() : null;
if ($_allowed_depots !== null) {
    [$_dpw, $_dpa] = syk_in(syk_palet_kayitlari(db(), $id), 'loading_record_id');   // v686: başlıkta bağlı palet fişleri
    $_dp = db()->prepare("SELECT DISTINCT depo FROM loading_pallets WHERE $_dpw");
    $_dp->execute($_dpa);
    $_rec_depots = array_values(array_filter(array_map(fn($d) => trim((string)$d), $_dp->fetchAll(PDO::FETCH_COLUMN)), fn($d) => $d !== ''));
    $_match = false;
    foreach ($_rec_depots as $_rd) { if (depo_in_allowed($_rd, $_allowed_depots)) { $_match = true; break; } }
    if (!empty($_rec_depots) && !$_match) {
        forbidden('Bu kayıt başka depoya ait (' . h(implode(', ', $_rec_depots))
            . '). Düzenlemek için üstteki depo rozetinden o depoya geçin.');
    }
}

require_once __DIR__ . '/config/sebo_kopru_core.php';
if (($_py_engel = sebo_py_engel(db(), $id)) !== null) {   // v706
    set_flash('error', $_py_engel);
    header('Location: palet_fisleri.php'); exit;
}
if (($_yn_engel = sebo_yn_engel(db(), $id)) !== null) {   // v708: SEBO'ya yazılmakta olan / az önce yazılmış araç yükleme fişi
    set_flash('error', $_yn_engel);
    header('Location: records.php'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['yerel_form'] ?? '') === '1' && !yy_baslik_mi(db(), $id)) {   // v708: form açıkken yükleme SEBO'ya yazıldı; alanlar artık başka
    set_flash('error', "Siz düzenlerken bu yükleme SEBO'ya yazıldı; değişiklikleriniz kaydedilmedi. Güncel hâli aşağıda, yeniden düzeltip kaydedin.");
    header('Location: record_edit.php?id=' . $id); exit;
}

$errors  = [];
$pallets = [];
// v686 / v701: SEBO araç yüklemesi başlık kaydı → başlık alanları SEBO'nundur: değişiklik SEBO'ya yazılmak üzere kuyruğa girer, DB'deki kopya SEBO verisinden tazelenir;
// paletler bağlı palet fişlerinden gelir, yerinde güncellenir (silinmez, yeniden yazılmaz).
$_syk_ref = syk_sebo_ref(db(), $id);
$form_syk = $_syk_ref !== null;
// v691: SEBO formu (başlık ya da SEBO palet fişi kaydı) → eski ekran, kutu içleri SEBO kartlarından, paletler yerinde güncellenir.
$form_syk_istek = null;   // v701: başlıkta yazılan [eski, yeni] SEBO alanları
$_syk_yazilan = [];
if ($form_syk) {
    require_once __DIR__ . '/config/yukleme_sebo_gorunum.php';
    require_once __DIR__ . '/config/yp_baslik_kart.php';
}
$form_sebo_tur = ypsf_tur(db(), $id);
$form_sebo = $form_sebo_tur !== null;
$_sf_satirlar = [];
// v693: bizde palet fişlerinden açılan araç yükleme fişi → paletler yalnız seçilen palet fişlerinden; fiş eklenip çıkarılabilir.
$form_yerel = $form_sebo_tur === 'yerel';
$_yy_fisler = [];
$_yy_sonuc = ['eklenen' => [], 'cikan' => [], 'hata' => []];

// POST işlem
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);

    // Kilitli kayıt kontrolü (POST)
    $_lck = db()->prepare("SELECT durum, locked_at FROM loading_records WHERE id=:id");
    $_lck->execute([':id' => $id]);
    $_lck_row = $_lck->fetch();
    if ($_lck_row && (!empty($_lck_row['locked_at']) || $_lck_row['durum'] === 'yuklendi')) {
        if (!can('records.unlock')) {
            forbidden('Bu kayıt kilitlidir. Düzenlemek için kilit açma yetkisi gereklidir. (records.unlock)');
        }
    }

    // v761: faturalı SEBO yüklemesinde bütün fiş kapalıdır (başlık + paletler); form açıkken fatura kesildiyse de hiçbir şey kaydedilmez
    if ($form_syk && ($_ftr_kilit = ypsf_fatura_kilidi(ysg_veri(db(), (int)$_syk_ref))) !== '') {
        set_flash('error', 'Kaydedilmedi. ' . $_ftr_kilit);
        header('Location: record_view.php?sebo=' . (int)$_syk_ref); exit;
    }

    // Kayıt tipini önceden öğren (UPDATE SQL'i buna göre seçmek için)
    $type_row = db()->prepare("SELECT type FROM loading_records WHERE id=:id");
    $type_row->execute([':id' => $id]);
    $edit_type     = $type_row->fetchColumn() ?: 'yukleme';
    $edit_is_cikma = $edit_type === 'cikma';

    $record = [
        'firma'           => trim((string)($_POST['firma'] ?? '')),
        'bolge'           => trim((string)($_POST['bolge'] ?? '')),
        'tarih'           => trim((string)($_POST['tarih'] ?? '')) ?: null,
        'urun'            => trim((string)($_POST['urun'] ?? '')),
        'urun_cesidi'     => trim((string)($_POST['urun_cesidi'] ?? '')),
    ];
    if ($edit_is_cikma) {
        $record['cikis_nedeni'] = trim((string)($_POST['cikis_nedeni'] ?? ''));
    }
    if (!$edit_is_cikma) {
        $record += [
            'parti_no'        => trim((string)($_POST['parti_no'] ?? '')),
            'gumruk'          => trim((string)($_POST['gumruk'] ?? '')),
            'nakliye_bedeli'  => num($_POST['nakliye_bedeli'] ?? 0),
            'avans'           => num($_POST['avans'] ?? 0),
            'sofor_adi'       => trim((string)($_POST['sofor_adi'] ?? '')),
            'fatura_no'       => trim((string)($_POST['fatura_no'] ?? '')),
            'casus_no'        => trim((string)($_POST['casus_no'] ?? '')),
            'on_plaka'        => trim((string)($_POST['on_plaka'] ?? '')),
            'arka_plaka'      => trim((string)($_POST['arka_plaka'] ?? '')),
            'nakliye_sirketi' => trim((string)($_POST['nakliye_sirketi'] ?? '')),
            'telefon'         => trim((string)($_POST['telefon'] ?? '')),
            'ulasim'          => trim((string)($_POST['ulasim'] ?? '')),
            'gidecek_ulke'    => trim((string)($_POST['gidecek_ulke'] ?? '')),
            'alici'           => trim((string)($_POST['alici'] ?? '')),
            'etiket'          => trim((string)($_POST['etiket'] ?? '')),
            'brand'           => trim((string)($_POST['brand'] ?? '')),
            'urun_sahibi_id'  => !empty($_POST['urun_sahibi_id']) ? (int)$_POST['urun_sahibi_id'] : null,
        ];
    }

    // v742: bizde açılan araç yükleme formunda SEBO'da olmayan 10 alan yok. Formdan GELMEYEN alan kayıttaki değeriyle kalır
    // (beyan eşleştirmenin yazdığı Alıcı/Ulaşım/Gümrük vb. silinmesin); gelen alan (boş gönderilse de) her zamanki gibi yazılır.
    if ($form_yerel && !$edit_is_cikma) {
        $_yk_eksik = array_values(array_filter(YY_FORMDA_OLMAYAN_ALANLAR, static fn(string $k): bool => !array_key_exists($k, $_POST)));
        if ($_yk_eksik) {
            $_yk = db()->prepare('SELECT * FROM loading_records WHERE id = ?');
            $_yk->execute([$id]);
            $_yk_row = $_yk->fetch() ?: [];
            foreach ($_yk_eksik as $_k) {
                if (!array_key_exists($_k, $_yk_row)) continue;   // kolon yoksa (eski şema) formun boş değeri kalır
                $record[$_k] = $_k === 'urun_sahibi_id'
                    ? ($_yk_row[$_k] !== null && (int)$_yk_row[$_k] > 0 ? (int)$_yk_row[$_k] : null)
                    : (string)($_yk_row[$_k] ?? '');
            }
        }
    }

    $raw = $form_sebo ? [] : ($_POST['pallets'] ?? []);   // v691: SEBO formunda paletler ypsf_hazirla() ile ayrıca işlenir
    if (!is_array($raw)) $raw = [];
    $computed = [];
    foreach ($raw as $rp) {
        if (!is_array($rp)) continue;
        $is_empty = (
            trim((string)($rp['palet_no'] ?? '')) === ''
            && intval_safe($rp['kasa_adeti'] ?? 0) === 0
            && num($rp['brut_kg'] ?? 0) == 0
            && empty($rp['kasa_cinsi_id'])
            && empty($rp['palet_tipi_id'])
            && trim((string)($rp['urun_cinsi'] ?? '')) === ''
            && trim((string)($rp['urun_cesidi'] ?? '')) === ''
        );
        if ($is_empty) continue;
        $computed[] = compute_pallet_row($rp);
    }

    // Normalize
    $record['firma']       = normalize_firma($record['firma']);
    $record['urun']        = normalize_urun($record['urun']);
    $record['urun_cesidi'] = tr_upper($record['urun_cesidi']);
    foreach (['bolge', 'parti_no', 'gumruk', 'alici', 'sofor_adi', 'fatura_no', 'casus_no', 'on_plaka', 'arka_plaka', 'nakliye_sirketi'] as $_tf) {
        if (isset($record[$_tf]) && $record[$_tf] !== '') $record[$_tf] = tr_upper($record[$_tf]);
    }
    if (!$edit_is_cikma) {
        // Marka artık serbest metin kutusu — tanımda yoksa sessizce NULL'lama, uyar.
        // AMA: eski kayıtlarda tanımlardan silinmiş/değişmiş marka olabilir
        // (ör. eskiden 'ASYA' kodu, bugün tanım 'ASYA FRESH'). Kullanıcı
        // markaya DOKUNMADIYSA eski değer aynen korunur — yoksa tarihi
        // düzeltmek isteyen kişi marka yüzünden kaydedemezdi.
        $_old_brand = '';
        try {
            $_ob = db()->prepare("SELECT brand FROM loading_records WHERE id=:id");
            $_ob->execute([':id' => $id]);
            $_old_brand = (string)($_ob->fetchColumn() ?: '');
        } catch (Throwable $e) { /* brand kolonu yoksa boş kalsın */ }

        if ($_old_brand !== '' && tr_upper((string)$record['brand']) === tr_upper($_old_brand)) {
            $record['brand'] = $_old_brand;              // değişmemiş → olduğu gibi bırak
        } else {
            [$_brand_ok_val, $_brand_valid] = resolve_brand_value((string)$record['brand']);
            if (!$_brand_valid) {
                $errors[] = 'Marka tanımlarda yok: "' . $record['brand'] . '". Listeden seçin veya kutudaki "+ ekle" ile tanımlara ekleyin.';
            }
            $record['brand'] = $_brand_ok_val;
        }
        // Geçersiz firma ID → NULL yap (form akışını bozma)
        if (!empty($record['urun_sahibi_id'])) {
            $_us_check = db()->prepare("SELECT id FROM material_definitions WHERE id=:id AND type='firma' AND is_active=1");
            $_us_check->execute([':id' => $record['urun_sahibi_id']]);
            if (!$_us_check->fetchColumn()) {
                $record['urun_sahibi_id'] = null;
            }
        }
    }

    // Palet ürün ve cinsi alanları: boşsa kayıt değerinden doldur, doluysa normalize et
    foreach ($computed as &$p) {
        if ($p['urun_cinsi'] === '') {
            $p['urun_cinsi'] = $record['urun'];
        } else {
            $p['urun_cinsi'] = normalize_urun($p['urun_cinsi']);
        }
        if ($p['urun_cesidi'] === '' && $record['urun_cesidi'] !== '') {
            $p['urun_cesidi'] = $record['urun_cesidi'];
        } elseif ($p['urun_cesidi'] !== '') {
            $p['urun_cesidi'] = mb_substr(tr_upper($p['urun_cesidi']), 0, 150, 'UTF-8');
        }
    }
    unset($p);

    // Kolon uzunluğuna kırp — strict mode'da UPDATE hatası, değilse sessiz
    // kırpma olurdu; ikisi de olmasın (Sprint Öneri-01).
    $record = clamp_loading_record_fields($record);

    // v686: SEBO'dan gelen alanlar formdan alınmaz; DB'deki (SEBO'dan yazılmış) değer aynen kalır.
    if ($form_sebo && ypsf_kilitli_alanlar($form_sebo_tur)) {   // v693: yerel yüklemede kilitli alan yok
        // v701: SEBO araç yüklemesi başlığında başlığın HİÇBİR alanı bu tabloya formdan alınmaz; SEBO alanları aşağıda sebo_duzeltme_kaydet ile gider
        // (ekrandan kalkan Bölge, Alıcı, Gümrük, Marka, Casus No, Fatura No… kayıtlı eski değerleriyle kalır).
        $_kst = db()->prepare('SELECT * FROM loading_records WHERE id = ?');
        $_kst->execute([$id]);
        $_krow = $_kst->fetch() ?: [];
        $_kil = $form_syk ? array_keys($record) : array_values(array_intersect(ypsf_kilitli_alanlar($form_sebo_tur), array_keys($record)));
        foreach ($_kil as $_k) $record[$_k] = $_krow[$_k] ?? (in_array($_k, ['tarih', 'brand', 'urun_sahibi_id'], true) ? null : '');
    }

    // Validate (v686: SEBO alanları doğrulanmaz — kullanıcı değiştiremez; v691: SEBO paletleri ypsf_hazirla doğrular)
    if ($form_yerel) {
        // Seçili palet fişleri (formdaki kartlardan). v749: palet fişsiz palet de olur (SEBO: fason işlenen kabak, kapya biber gibi ürünler);
        // yüklemede en az bir palet şart (kullanıcı kararı: paletsiz yükleme olmasın).
        $_yy_fisler = array_values(array_unique(array_filter(array_map('intval', is_array($_POST['palet_fisleri'] ?? null) ? $_POST['palet_fisleri'] : []), static fn(int $x): bool => $x > 0 && $x !== $id)));
        $_yy_raw = array_values(array_filter(is_array($_POST['pallets'] ?? null) ? $_POST['pallets'] : [], 'is_array'));
        if (!$_yy_fisler && !$_yy_raw) $errors[] = YY_PALETSIZ_HATA;
        if (count($_yy_fisler) > YY_SECIM_AZAMI) $errors[] = 'Bir yüklemeye en çok ' . YY_SECIM_AZAMI . ' palet fişi bağlanabilir.';
        $_yy_mevcut = yy_palet_kayitlari(db(), $id);
        $_yy_yeni = array_values(array_diff($_yy_fisler, $_yy_mevcut));
        $_yy_red = yy_uygun_olmayanlar(db(), $_yy_yeni, $id);
        if ($_yy_red) $errors[] = 'Şu palet fişleri yüklemeye alınamaz (başka yüklemede, kilitli ya da iptal): ' . implode(', ', array_slice($_yy_red, 0, 20)) . (count($_yy_red) > 20 ? '…' : '') . '.';
        // Eklenen ve çıkarılan fişlerin depoları kullanıcının depolarında olmalı (çıkarılan fişin kilidi açılır).
        $_yy_dokunan = array_values(array_unique(array_merge($_yy_yeni, array_diff($_yy_mevcut, $_yy_fisler))));
        if ($_yy_dokunan && !$_yy_red) {
            [$_yw, $_ya] = syk_in($_yy_dokunan, 'loading_record_id');
            $_yd = db()->prepare("SELECT DISTINCT depo FROM loading_pallets WHERE $_yw");
            $_yd->execute($_ya);
            role_require_pallet_depots(array_map(static fn($d) => ['depo' => (string)$d], $_yd->fetchAll(PDO::FETCH_COLUMN)));
        }
        // v744: Ürün araç yükleme formunda yok (v742) → her kayıtta yüklü ilk palet fişinden yeniden alınır; fişler başka ürünle
        // değişince başlıkta eski ürün kalmaz. Fişte ürün boşsa kayıttaki değer kalır. (Formdan Ürün gelirse eski davranış: boşsa doldur.)
        if ($_yy_fisler && ($record['urun'] === '' || !array_key_exists('urun', $_POST))) {
            $_yu = db()->prepare('SELECT urun FROM loading_records WHERE id = ?');
            $_yu->execute([$_yy_fisler[0]]);
            $_yu_urun = normalize_urun((string)($_yu->fetchColumn() ?: ''));
            if ($_yu_urun !== '') $record['urun'] = $_yu_urun;
        }
        if (!$_yy_fisler && ($record['urun'] === '' || !array_key_exists('urun', $_POST))) {
            // v749: palet fişi yoksa Ürün ilk (palet fişsiz) paletin ürünüdür
            $_yu_urun = normalize_urun(trim((string)($_yy_raw[0]['urun_cinsi'] ?? '')));
            if ($_yu_urun !== '') $record['urun'] = $_yu_urun;
        }
        if (empty($record['tarih'])) $errors[] = 'Tarih zorunludur.';
        if ($record['firma'] === '')  $errors[] = 'Firma zorunludur.';
    }
    if (!$form_sebo) {
    if (empty($record['tarih'])) $errors[] = 'Tarih zorunludur.';
    if ($record['firma'] === '')  $errors[] = 'Firma zorunludur.';
    if ($record['urun']  === '')  $errors[] = 'Ürün zorunludur.';
    }
    if ($edit_is_cikma) {
        $_cn_izin = cikis_nedeni_listesi();
        if (($record['cikis_nedeni'] ?? '') === '' || !in_array($record['cikis_nedeni'], $_cn_izin, true)) {
            $errors[] = 'Çıkış nedeni seçilmelidir.';
        }
    }
    if (!$form_sebo) {
        $errors = array_merge($errors, validate_pallet_rows($computed));
        role_require_pallet_depots($computed);
    } else {
        [$_sf_satirlar, $_sf_hata] = ypsf_hazirla(db(), $id, $form_sebo_tur, is_array($_POST['pallets'] ?? null) ? $_POST['pallets'] : [], $record, $form_yerel ? $_yy_fisler : null);
        $errors = array_merge($errors, $_sf_hata);
        // Depo yetkisi ve kullanıcı kilidi yalnız DEĞİŞEN paletler için (yalnız başlık alanı düzenleyen depo kısıtlı kullanıcı engellenmez).
        $_sf_degisen = array_values(array_filter($_sf_satirlar, static fn($x) => !empty($x['degisti'])));
        if ($_sf_degisen) {
            $_sf_depo = [];
            foreach ($_sf_degisen as $x) { $_sf_depo[] = ['depo' => $x['depo']]; if ($x['eski_depo'] !== $x['depo']) $_sf_depo[] = ['depo' => $x['eski_depo']]; }
            role_require_pallet_depots($_sf_depo);
            $_sf_kilit = ypsf_kilit_hatasi(db(), array_values(array_unique(array_map(static fn($x) => (int)$x['loading_record_id'], $_sf_degisen))));
            if ($_sf_kilit !== null) $errors[] = $_sf_kilit;
            if ($form_yerel && sebo_yn_acik(db()) && array_filter($_sf_degisen, static fn($x) => !empty($x['sebo_degisti']) && empty($x['kendi']))) $errors[] = 'Yükleme SEBO\'ya yazılırken palet değerleri buradan değiştirilemez; Palet Fişleri\'nden düzeltin.';
        }
    }

    if (empty($errors) && $form_yerel) {
        ensure_definition('firma', $record['firma']);
        if ($record['urun'] !== '') ensure_definition('urun', $record['urun']);
    }
    if (empty($errors) && !$form_sebo) {
        ensure_definition('firma', $record['firma']);
        ensure_definition('urun',  $record['urun']);
        if ($record['urun_cesidi'] !== '') ensure_definition('urun_cesidi', $record['urun_cesidi']);
        foreach ($computed as $p) {
            if (!empty($p['depo']))        ensure_definition('depo', $p['depo']);
            if (!empty($p['urun_cinsi']))  ensure_definition('urun', $p['urun_cinsi']);
            if (!empty($p['urun_cesidi'])) ensure_definition('urun_cesidi', $p['urun_cesidi']);
        }
    }

    // v701: başlıktaki değişiklik SEBO'ya yazılmak üzere kuyruğa girer (ajan yazar). Son doğrulama adımıdır: geçersizse hiçbir şey kaydedilmez.
    if ($form_syk) {
        $form_syk_istek = ypsf_baslik_istek($_POST);
        if (empty($errors) && $form_syk_istek[1]) {
            $_duz_ysg = ysg_veri(db(), (int)$_syk_ref);
            $_duz_engel = ypsf_baslik_engel(db(), $_lck_row ?: [], $_duz_ysg, (int)($auth_user['id'] ?? 0));
            if ($_duz_engel === '') {
                try {
                    $_syk_yazilan = sebo_duzeltme_kaydet(db(), SEBO_DUZELTME_YUKLEME, (int)$_syk_ref, (int)$_duz_ysg['belge_no'], $form_syk_istek[0], $form_syk_istek[1], (int)($auth_user['id'] ?? 0));
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                }
            } elseif ($form_syk_istek[0] !== $form_syk_istek[1]) {
                $errors[] = 'Genel Bilgiler / Nakliye Bilgileri kaydedilmedi: ' . $_duz_engel;
            }
        }
    }

    if (empty($errors)) {
        try {
            $pdo = db();

            // Audit için eski değerleri kaydet
            $_old_row = $pdo->prepare("SELECT firma, bolge, tarih, urun, alici, parti_no FROM loading_records WHERE id=:id");
            $_old_row->execute([':id' => $id]);
            $_audit_old = $_old_row->fetch() ?: null;

            // brand / urun_sahibi_id / ulasim / gidecek_ulke / urun_cesidi kolonları yoksa (migration çalışmadıysa) çıkar — defansif
            $has_brand        = !$edit_is_cikma && db_has_column('loading_records', 'brand');
            $has_urun_sahibi  = !$edit_is_cikma && db_has_column('loading_records', 'urun_sahibi_id');
            $has_ulasim       = !$edit_is_cikma && db_has_column('loading_records', 'ulasim');
            $has_gidecek_ulke = !$edit_is_cikma && ensure_column('loading_records', 'gidecek_ulke',
                "ALTER TABLE `loading_records` ADD COLUMN `gidecek_ulke` VARCHAR(100) NOT NULL DEFAULT ''");
            $has_rec_cesit    = ensure_column('loading_records', 'urun_cesidi',
                "ALTER TABLE `loading_records` ADD COLUMN `urun_cesidi` VARCHAR(150) NOT NULL DEFAULT ''");
            $has_pal_cesit    = ensure_column('loading_pallets', 'urun_cesidi',
                "ALTER TABLE `loading_pallets` ADD COLUMN `urun_cesidi` VARCHAR(150) NOT NULL DEFAULT ''");
            if (!$has_brand)       { unset($record['brand']); }
            if (!$has_urun_sahibi) { unset($record['urun_sahibi_id']); }

            $pdo->beginTransaction();
            if ($form_yerel && sebo_yn_acik($pdo)) sebo_yn_sirala($pdo);

            if ($edit_is_cikma) {
                $st = $pdo->prepare(
                    "UPDATE loading_records SET firma=:firma, bolge=:bolge, tarih=:tarih, urun=:urun,
                        cikis_nedeni=:cikis_nedeni"
                        . ($has_rec_cesit ? ", urun_cesidi=:urun_cesidi" : "") . "
                     WHERE id=:id"
                );
                $cikma_params = [
                    ':firma'        => $record['firma'],
                    ':bolge'        => $record['bolge'],
                    ':tarih'        => $record['tarih'],
                    ':urun'         => $record['urun'],
                    ':cikis_nedeni' => $record['cikis_nedeni'],
                    ':id'           => $id,
                ];
                if ($has_rec_cesit) {
                    $cikma_params[':urun_cesidi'] = $record['urun_cesidi'] ?? '';
                }
                $st->execute($cikma_params);
            } else {
                $st = $pdo->prepare(
                    "UPDATE loading_records SET
                        firma=:firma, bolge=:bolge, parti_no=:parti_no, gumruk=:gumruk,
                        nakliye_bedeli=:nakliye_bedeli, avans=:avans, sofor_adi=:sofor_adi,
                        fatura_no=:fatura_no, casus_no=:casus_no,
                        on_plaka=:on_plaka, arka_plaka=:arka_plaka,
                        nakliye_sirketi=:nakliye_sirketi, telefon=:telefon,
                        tarih=:tarih, alici=:alici, urun=:urun, etiket=:etiket"
                        . ($has_rec_cesit    ? ", urun_cesidi=:urun_cesidi"       : "")
                        . ($has_ulasim       ? ", ulasim=:ulasim"                 : "")
                        . ($has_gidecek_ulke ? ", gidecek_ulke=:gidecek_ulke"     : "")
                        . ($has_brand        ? ", brand=:brand"                   : "")
                        . ($has_urun_sahibi  ? ", urun_sahibi_id=:urun_sahibi_id" : "") . "
                     WHERE id=:id"
                );
                $upd_params = [
                    ':firma'           => $record['firma'],
                    ':bolge'           => $record['bolge'],
                    ':parti_no'        => $record['parti_no'],
                    ':gumruk'          => $record['gumruk'],
                    ':nakliye_bedeli'  => $record['nakliye_bedeli'],
                    ':avans'           => $record['avans'],
                    ':sofor_adi'       => $record['sofor_adi'],
                    ':fatura_no'       => $record['fatura_no'],
                    ':casus_no'        => $record['casus_no'],
                    ':on_plaka'        => $record['on_plaka'],
                    ':arka_plaka'      => $record['arka_plaka'],
                    ':nakliye_sirketi' => $record['nakliye_sirketi'],
                    ':telefon'         => $record['telefon'],
                    ':tarih'           => $record['tarih'],
                    ':alici'           => $record['alici'],
                    ':urun'            => $record['urun'],
                    ':etiket'          => $record['etiket'],
                    ':id'              => $id,
                ];
                if ($has_rec_cesit) {
                    $upd_params[':urun_cesidi'] = $record['urun_cesidi'] ?? '';
                }
                if ($has_ulasim) {
                    $upd_params[':ulasim'] = $record['ulasim'] ?? '';
                }
                if ($has_gidecek_ulke) {
                    $upd_params[':gidecek_ulke'] = $record['gidecek_ulke'] ?? '';
                }
                if ($has_brand) {
                    $upd_params[':brand'] = $record['brand'];
                }
                if ($has_urun_sahibi) {
                    $upd_params[':urun_sahibi_id'] = $record['urun_sahibi_id'] ?: null;
                }
                $st->execute($upd_params);
            }

            // v691: SEBO formu → bağlı satırlar yerinde güncellenir (silme / yeniden yazma yok)
            if ($form_yerel) {
                // v693: eklenen fişler bağlanır + kilitlenir, çıkarılanlar önceki durumuna döner (veri silinmez, yalnız bağ satırı).
                $_yy_sonuc = yy_esitle($pdo, $id, $_yy_fisler, (int)($auth_user['id'] ?? 0) ?: null);
                if ($_yy_sonuc['hata']) throw new RuntimeException(implode(' ', $_yy_sonuc['hata']));
            }
            $_sf_kayitlar = $form_sebo ? ypsf_yaz($pdo, $_sf_satirlar) : [];
            if ($form_yerel) {   // v708: son hâli SEBO kuyruğuna girer; kendiliğinden gönderim kapatıldıysa bekleyen iş kalkar
                if (sebo_yn_acik($pdo)) sebo_yn_gonder($pdo, $id, (int)($auth_user['id'] ?? 0)); else sebo_yn_vazgec($pdo, $id, (int)($auth_user['id'] ?? 0));
            }
            // Paletleri sıfırdan yaz (v686/v691: SEBO formunda atlanır — paletler SEBO palet fişlerinindir)
            if (!$form_sebo) {
            $pdo->prepare("DELETE FROM loading_pallets WHERE loading_record_id=:r")
                ->execute([':r' => $id]); // pallet_materials cascade ile silinir

            $st_p = $pdo->prepare(
                "INSERT INTO loading_pallets
                 (loading_record_id, palet_no, kasa_adeti, size, brut_kg, dara_kg, net_kg,
                  kasa_cinsi_id, palet_tipi_id, urun_cinsi"
                  . ($has_pal_cesit ? ", urun_cesidi" : "")
                  . ", depo, sira_no, islendi)
                 VALUES
                 (:r, :pno, :ka, :sz, :br, :da, :nt, :kc, :pt, :uc"
                  . ($has_pal_cesit ? ", :ucs" : "")
                  . ", :dp, :sn, :is)"
            );
            require_once __DIR__ . '/config/yukleme_stok_kopru.php';
            $_pm_stok_var = yukleme_stok_sarf_kolon_var($pdo);
            $_pm_stok_map = [];
            if ($_pm_stok_var) {
                $_pm_mids = [];
                foreach ($computed as $p) foreach ($p['materials'] as $m) $_pm_mids[] = (int)$m['material_id'];
                $_pm_stok_map = yukleme_stok_material_id_esle($pdo, $_pm_mids);
            }
            $st_m = $_pm_stok_var
                ? $pdo->prepare(
                    "INSERT INTO pallet_materials
                     (loading_pallet_id, material_id, stok_kart_id, quantity, total_dara_kg)
                     VALUES (:p, :m, :sk, :q, :t)"
                )
                : $pdo->prepare(
                    "INSERT INTO pallet_materials
                     (loading_pallet_id, material_id, quantity, total_dara_kg)
                     VALUES (:p, :m, :q, :t)"
                );
            foreach ($computed as $i => $p) {
                $p_params = [
                    ':r'  => $id,
                    ':pno'=> $p['palet_no'],
                    ':ka' => $p['kasa_adeti'],
                    ':sz' => $p['size'],
                    ':br' => $p['brut_kg'],
                    ':da' => $p['dara_kg'],
                    ':nt' => $p['net_kg'],
                    ':kc' => $p['kasa_cinsi_id'],
                    ':pt' => $p['palet_tipi_id'],
                    ':uc' => $p['urun_cinsi'],
                    ':dp' => $p['depo'],
                    ':sn' => $i,
                    ':is' => $p['islendi'] ?? 0,
                ];
                if ($has_pal_cesit) {
                    $p_params[':ucs'] = $p['urun_cesidi'] ?? '';
                }
                $st_p->execute($p_params);
                $pid = (int)$pdo->lastInsertId();
                foreach ($p['materials'] as $m) {
                    $mp = [
                        ':p' => $pid,
                        ':m' => $m['material_id'],
                        ':q' => $m['quantity'],
                        ':t' => $m['total_dara_kg'],
                    ];
                    if ($_pm_stok_var) $mp[':sk'] = $_pm_stok_map[(int)$m['material_id']] ?? null;
                    $st_m->execute($mp);
                }
            }
            }

            $pdo->commit();
            if (!$form_sebo) sync_malzeme_kullanim($id);
            foreach ($_sf_kayitlar as $_sfk) sync_malzeme_kullanim($_sfk);
            audit_log_event('update', 'records', $id,
                $_audit_old ?: null,
                ['firma' => $record['firma'], 'tarih' => $record['tarih'], 'urun' => $record['urun']]
                + ($form_sebo ? ['sebo_palet_guncellenen' => count(array_filter($_sf_satirlar, static fn($x) => !empty($x['degisti'])))] : [])
                + ($form_yerel ? ['palet_fisi_eklenen' => $_yy_sonuc['eklenen'], 'palet_fisi_cikan' => $_yy_sonuc['cikan']] : [])
            );
            if ($form_syk) sebo_duzeltme_goruldu(db(), SEBO_DUZELTME_YUKLEME, (int)$_syk_ref, (int)($_POST['sebo_goruldu'] ?? 0));
            set_flash('success', 'Kayıt güncellendi.' . ($_syk_yazilan ? ' Değişiklik SEBO\'ya yazılıyor (' . implode(', ', array_map(static fn(string $a): string => SEBO_DUZELTME_ETIKET[$a], $_syk_yazilan)) . ').' : '')
                . ((!$edit_is_cikma && !$has_gidecek_ulke) ? ' ⚠️ "Gideceği Ülke" kaydedilemedi — veritabanında "gidecek_ulke" kolonu eksik ve otomatik eklenemedi. migrate.php sayfasından elle ekleyin.' : ''));
            header('Location: record_view.php?id=' . $id);
            exit;
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $errors[] = 'Güncelleme hatası: ' . $e->getMessage() . ($_syk_yazilan ? ' (Genel ve Nakliye Bilgileri kaydedildi; yalnız paletler kaydedilemedi.)' : '');
        }
    }

    // POST hata durumu: gönderilen değerleri form için hazırla
    $record['id']   = $id;
    $record['type'] = $edit_type;
    $pallets = $form_yerel ? ypsf_yerel_form_paletleri(db(), $id, array_values(array_diff($_yy_fisler, $_yy_red ?? [])), is_array($_POST['pallets'] ?? null) ? $_POST['pallets'] : [])
        : ($form_sebo ? ypsf_gonderileni_uygula(ypsf_paletler(db(), $id, $form_sebo_tur), is_array($_POST['pallets'] ?? null) ? $_POST['pallets'] : []) : $computed);
}

// v701: Genel / Nakliye kartlarının SEBO verisi; açılışta başlık kaydı da görünümdeki gibi tazelenir (kilitli başlık tazelenmez).
$form_ysg = null;
if ($form_syk) {
    $form_ysg = ysg_veri(db(), (int)$_syk_ref);
    if ($form_ysg !== null && $_SERVER['REQUEST_METHOD'] !== 'POST') syk_kayit_hazirla(db(), $form_ysg);
}

// GET — kayıt yükle (POST hata durumunda atlanır)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $st = db()->prepare("SELECT * FROM loading_records WHERE id=:id");
    $st->execute([':id' => $id]);
    $record = $st->fetch();
    if (!$record) {
        set_flash('error', 'Kayıt bulunamadı.');
        header('Location: records.php'); exit;
    }

    // Kilitli kayıt kontrolü (GET)
    if (!empty($record['locked_at']) || ($record['durum'] ?? '') === 'yuklendi') {
        if (!can('records.unlock')) {
            forbidden('Bu kayıt kilitlidir. Düzenlemek için kilit açma yetkisi gereklidir. (records.unlock)');
        }
    }

    if ($form_sebo) {
        $pallets = ypsf_paletler(db(), $id, $form_sebo_tur);
    } else {
    $st = db()->prepare("SELECT * FROM loading_pallets WHERE loading_record_id=:r ORDER BY sira_no, id");
    $st->execute([':r' => $id]);
    $pallets = $st->fetchAll();
    }

    if (!$form_sebo) {   // ypsf_paletler() malzemeleri zaten getirir
        $_malzemeler = syk_palet_malzemeleri(db(), array_column($pallets, 'id'), false);
        foreach ($pallets as &$p) $p['materials'] = $_malzemeler[(int)$p['id']] ?? [];
        unset($p);
    }
}

if ($form_syk) {
    $form_syk_engel = ypsf_baslik_engel(db(), $_lck_row ?? $record, $form_ysg, (int)($auth_user['id'] ?? 0));
    $form_syk_durum = sebo_duzeltme_durumu(db(), SEBO_DUZELTME_YUKLEME, (int)$_syk_ref);
    if (empty($errors) || $_syk_yazilan) $form_syk_istek = null;   // kuyruğa girdiyse form güncel değerlerle çizilir; aynı düzeltme ikinci kez gitmesin
}

$form_action  = 'record_edit.php';
$title        = 'Kayıt Düzenle';
$submit_label = 'Güncelle';
$cancel_url    = ($record['type'] ?? 'yukleme') === 'cikma' ? 'cikmalar.php' : 'records.php';
$form_is_cikma = ($record['type'] ?? 'yukleme') === 'cikma';

render_header($title);
render_flash();
foreach ($errors as $errMsg) {
    echo '<div class="flash flash-error">' . h($errMsg) . '</div>';
}
include __DIR__ . '/_form.php';
render_footer();
