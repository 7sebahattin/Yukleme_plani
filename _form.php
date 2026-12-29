<?php
// =========================================================
// _form.php (v2)
// Kayıt formu (create ve edit ortak kullanır)
//   $record / $pallets / $form_action / $title / $submit_label
//   $form_is_cikma — true ise nakliye + bazı genel alanlar gizlenir
//   $form_syk      — v686: SEBO araç yüklemesi başlık kaydı; SEBO alanları kilitli
//   $form_syk_engel / _durum / _istek — v701: başlık neden yazılamıyor ('' = yazılır) · son düzeltmenin durumu · kaydedilemeyen girdiler
//   $form_ysg      — v701: başlık kaydında ysg_veri() sonucu (Genel / Nakliye kartları SEBO alanlarıyla çizilir)
//   $form_sebo_tur — v691: 'baslik' | 'palet' | null — SEBO'ya bağlı kayıt: eski palet kartları / pencere aynen,
//                    kutu içleri SEBO kartlarından (config/yp_sebo_form.php), eski Tanımlar listeleri kapalı
// =========================================================

$kasa_cinsi_list = get_definitions_by_type('kasa_cinsi');
$palet_tipi_list = get_definitions_by_type('palet_tipi');
$all_materials   = get_all_active_materials();
$firma_list      = get_definitions_by_type('firma');
$urun_list       = get_definitions_by_type('urun');
$depo_list       = get_definitions_by_type('depo');
$bolge_list      = get_definitions_by_type('bolge');
$type_labels     = definition_types();

// Stored values for selects (may not be in definitions list)
$_firma_names  = array_column($firma_list,  'name');
$_urun_names   = function_exists('mevcut_urun_listesi') ? mevcut_urun_listesi() : array_column($urun_list, 'name');
$_depo_names   = array_column($depo_list,   'name');
$_bolge_names  = array_column($bolge_list,  'name');
$_cur_firma    = $record['firma']         ?? '';
$_cur_urun     = $record['urun']          ?? '';
// Yeni kayıtta depo varsayılanı = aktif depo (depo döngüsü: OLUŞTUR adımı)
$_cur_depo     = ($pallets[0]['depo'] ?? '') !== ''
    ? $pallets[0]['depo']
    : ((function_exists('active_depot') ? active_depot() : null) ?? '');
$_cur_bolge    = $record['bolge']         ?? '';

// Helper: render select options with optional legacy value fallback
if (!function_exists('sel_opt')) {
    function sel_opt(string $name, string $stored, array $names): string {
        $out = '<option value="">-- seçiniz --</option>';
        if ($stored !== '' && !in_array($stored, $names, true)) {
            $out .= '<option value="'.htmlspecialchars($stored, ENT_QUOTES).'" selected>'.htmlspecialchars($stored, ENT_QUOTES).'</option>';
        }
        foreach ($names as $n) {
            $sel = $stored === $n ? ' selected' : '';
            $out .= '<option value="'.htmlspecialchars($n, ENT_QUOTES).'"'.$sel.'>'.htmlspecialchars($n, ENT_QUOTES).'</option>';
        }
        return $out;
    }
}

// Input'a data-suggest + maxlength ekler. Kolon uzunluğu maxlength olarak
// verilir; sunucu tarafı da clamp_loading_record_fields() ile kırpar.
if (!function_exists('suggest_attrs')) {
    function suggest_attrs(string $field): string {
        $m = record_suggest_fields()[$field] ?? null;
        if ($m === null) return '';
        return 'data-suggest="' . htmlspecialchars($field, ENT_QUOTES) . '"'
             . ' data-suggest-label="' . htmlspecialchars($m['label'], ENT_QUOTES) . '"'
             . ' maxlength="' . (int)$m['max'] . '"'
             . ' autocomplete="off"';
    }
}

$mat_js = [];
foreach (malzeme_listesi_kullanilanla($pallets ?? []) as $m) {
    $mat_js[(int)$m['id']] = [
        'type' => $m['type'],
        'name' => $m['name'],
        'unit' => (float)$m['unit_dara_kg'],
    ];
}

// Düzenleme modunda kartları başlangıçta kapalı aç (özet daha önemli)
$is_edit_mode  = !empty($record['id']);
$collapsed_class = $is_edit_mode ? ' collapsed' : '';
$form_is_cikma = $form_is_cikma ?? false;
$form_syk      = !$form_is_cikma && !empty($form_syk);
$form_sebo_tur = !$form_is_cikma ? ($form_sebo_tur ?? ($form_syk ? 'baslik' : null)) : null;
$form_sebo     = $form_sebo_tur !== null && function_exists('ypsf_listeler');
if ($form_syk) $collapsed_class = '';   // v686: başlık kartları açık gelir
$_syk_kilit    = $form_sebo ? ypsf_kilitli_alanlar($form_sebo_tur) : [];
$_form_yerel   = $form_sebo && $form_sebo_tur === 'yerel';   // v693: palet fişlerinden açılan araç yükleme fişi
// v742: araç yükleme fişi (bizde açılan ya da SEBO'dan gelen) — Toplu Düzenle SEBO fiş satırı gibi, Toplu Raporla yok.
$_form_arac    = $_form_yerel || $form_syk;
// v691: SEBO formunda kutu içleri SEBO'ya eşlenmiş kartlardan; eski Tanımlar listeleri (firma/ürün/depo/kasa/palet) kullanılmaz.
$_yn_cari = $_form_yerel && sebo_yn_acik(db()) ? sebo_yn_kart_adlari(db()) : [];
$_sf_l = $form_sebo ? ypsf_listeler(db(), $pallets ?? []) : null;
if ($_sf_l !== null) {
    $_urun_names  = $_sf_l['urun'];
    $_depo_names  = $_sf_l['depo'];
    if (!$_form_yerel) $_firma_names = [];   // firma kilitli: yalnız kayıttaki değer görünür
    elseif ($_yn_cari) $_firma_names = $_yn_cari;   // v708: SEBO'ya da yazılır → yalnız SEBO'ya eşlenmiş cari kartlar
    else $_firma_names = array_values(array_unique([...array_column(array_filter(sebo_yerel_secenekler(db(), 'cari'), static fn(array $k): bool => $k['aktif']), 'ad'), ...$_firma_names]));
}
// SEBO'dan gelen alan: kutu devre dışı (gönderilmez), sunucu DB değerini korur.
$_kat = static fn(string $alan): string => in_array($alan, $_syk_kilit, true)
    ? ' disabled title="SEBO\'dan gelir" data-syk-kilit="1"' : '';

// ── Önerili serbest metin alanları (Sprint Öneri-01) ──────
// $form_is_cikma NORMALİZE EDİLDİKTEN SONRA hesaplanmalı. Çıkma formunda
// bu alanlar hiç render edilmiyor → boşuna sorgu atma.
$_suggest_lists = $form_is_cikma ? [] : record_suggest_lists();
// Şoför seçilince telefonu otomatik dolsun diye ad → son telefon eşlemesi
$_sofor_tel = $form_is_cikma ? [] : record_sofor_phone_map();
?>
<?php $_ftr_kilitli = $form_syk && ypsf_fatura_kilidi($form_ysg ?? null) !== '';   // v761: SEBO'daki gibi bütün fiş kilitli ?>
<?php if (!$form_is_cikma) require __DIR__ . '/config/yukleme_pencere_css.php';   // v769: pencere tasarımı (çıkma formu eski görünümünde kalır) ?>
<form method="post" action="<?= h($form_action) ?>" id="recordForm" class="record-form pt pt-sayfa" novalidate<?= $form_syk ? ' data-syk-baslik="1"' : '' ?><?= $form_sebo ? ' data-sebo-form="1"' : '' ?><?= $_form_yerel ? ' data-yerel-yukleme="1" data-yukleme-id="' . (int)($record['id'] ?? 0) . '"' : '' ?><?= $_form_arac ? ' data-arac-yukleme="1"' : '' ?>>
<input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
<?php if ($is_edit_mode): ?>
    <input type="hidden" name="id" value="<?= (int)$record['id'] ?>">
<?php endif; ?>

<div class="page-head">
    <h1><?= h($title) ?></h1>
    <div class="page-head-actions">
        <?php
        $_cu     = $cancel_url ?? 'records.php';
        $_flpage = (strpos($_cu, 'cikmalar') !== false) ? 'cikmalar' : 'records';
        ?>
        <a href="<?= h($_cu) ?>" class="btn btn-ghost"
           data-list-back="<?= $_flpage ?>"
           data-record-id="<?= (int)($record['id'] ?? 0) ?>">İptal</a>
        <?php if (!$_ftr_kilitli): ?><button class="btn btn-primary btn-lg" type="submit"><?= h($submit_label) ?></button><?php endif; ?>
    </div>
</div>

<?php /* v749: formun üstündeki SEBO bilgi kutuları kaldırıldı (kullanıcı: sistem SEBO'nun ikizi, ayrıca uyarıya gerek yok).
   Yalnız işlevsel parçalar kalır: SEBO'ya yazma sonucu (form_syk_durum) ve yerel_form işareti. */ ?>
<?php if ($form_syk): ?>
<?php $_syk_engel = (string)($form_syk_engel ?? 'SEBO\'ya yazma kapalı.'); ?>
<?php if (!empty($form_syk_durum)): ?><div class="flash flash-<?= h($form_syk_durum['tur']) ?>" data-sebo-durum><?= h($form_syk_durum['metin']) ?></div><?php if (!empty($form_syk_durum['id'])): ?><input type="hidden" form="recordForm" name="sebo_goruldu" value="<?= (int)$form_syk_durum['id'] ?>"><?php endif; endif; ?>
<?php elseif ($form_sebo && $form_sebo_tur === 'yerel'): ?>
<input type="hidden" form="recordForm" name="yerel_form" value="1">
<?php endif; ?>
<?php if ($_ftr_kilitli) echo ypsf_fatura_kilidi_kutusu($form_ysg); ?>
<?php if ($form_syk): ypsf_baslik_kartlari($record, $form_ysg ?? null, $_syk_engel === '', $form_syk_istek ?? null); else: ?>
<!-- ============== GENEL BİLGİLER (açılır) ============== -->
<?php if ($_form_yerel): /* v749: araç yüklemede Genel + Nakliye tek kartta yan yana (arası çizgi + ton farkı) */ ?>
<section class="card collapsible-card ikili-kart<?= $collapsed_class ?>">
    <div class="card-head card-head-toggle">
        <h2>Genel ve Nakliye Bilgileri</h2>
        <button type="button" class="toggle-arrow" aria-label="Aç/Kapat">▾</button>
    </div>
    <div class="card-body ikili">
      <div class="ikili-yari">
        <h3 class="ikili-baslik">Genel Bilgiler</h3>
        <div class="grid">
<?php else: ?>
<section class="card collapsible-card<?= $collapsed_class ?>">
    <div class="card-head card-head-toggle">
        <h2>Genel Bilgiler</h2>
        <button type="button" class="toggle-arrow" aria-label="Aç/Kapat">▾</button>
    </div>
    <div class="card-body">
        <div class="grid">
<?php endif; ?>
            <label class="yk-genis"><span class="pt-et">Firma <span class="req">*</span></span>
                <select name="firma"<?= $_form_yerel ? ' data-arama' : '' ?><?= $_kat('firma') ?>><?= sel_opt('firma', $_cur_firma, $_firma_names) ?></select>
                <?php if (empty($_firma_names)): ?><small class="muted">Tanımlar → Firmalar'dan ekleyin</small><?php endif; ?>
            </label>
            <?php if (!$_form_yerel): /* v742: SEBO fişinde olmayan alanlar araç yükleme formunda yok; kayıttaki değerleri korunur (record_edit) */ ?>
            <label><span class="pt-et">Bölge</span>
                <select name="bolge"><?= sel_opt('bolge', $_cur_bolge, $_bolge_names) ?></select>
                <?php if (empty($_bolge_names)): ?><small class="muted">Tanımlar → Bölgeler'den ekleyin</small><?php endif; ?>
            </label>
            <?php endif; ?>
            <?php if (!$form_is_cikma): ?>
            <label><span class="pt-et">Parti No</span>
                <input type="text" name="parti_no" value="<?= h($record['parti_no'] ?? '') ?>" data-uppercase="tr"<?= $_kat('parti_no') ?>>
            </label>
            <?php endif; ?>
            <label><span class="pt-et">Tarih <span class="req">*</span></span>
                <input type="date" name="tarih" value="<?= h($record['tarih'] ?? '') ?>"<?= $_kat('tarih') ?>>
            </label>
            <?php if ($form_is_cikma): ?>
            <label><span class="pt-et">Çıkış Nedeni <span class="req">*</span></span>
                <select name="cikis_nedeni">
                    <option value="">-- seçiniz --</option>
                    <?php foreach (cikis_nedeni_listesi() as $_cn): ?>
                    <option value="<?= h($_cn) ?>"
                        <?= ($record['cikis_nedeni'] ?? '') === $_cn ? 'selected' : '' ?>>
                        <?= h($_cn) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <?php if (!$form_is_cikma && !$_form_yerel): ?>
            <label><span class="pt-et">Alıcı</span>
                <input type="text" name="alici" value="<?= h($record['alici'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('alici') ?>>
            </label>
            <?php endif; ?>
            <?php if (!$_form_yerel): ?>
            <label><span class="pt-et">Ürün <span class="req">*</span></span>
                <select name="urun" id="genelUrun"<?= $_kat('urun') ?>><?= sel_opt('urun', $_cur_urun, $_urun_names) ?></select>
                <?php if (empty($_urun_names)): ?><small class="muted">Tanımlar → Ürünler'den ekleyin</small><?php endif; ?>
            </label>
            <label><span class="pt-et">Cinsi</span>
                <input type="text" name="urun_cesidi" id="genelUrunCesidi" value="<?= h($record['urun_cesidi'] ?? '') ?>" data-uppercase="tr" placeholder="Ör: Big Top, Sultani…" <?= suggest_attrs('urun_cesidi') ?>>
            </label>
            <?php endif; ?>
            <label><span class="pt-et">Depo</span>
                <select name="depo_varsayilan" id="genelDepo"><?= sel_opt('depo', $_cur_depo, $_depo_names) ?></select>
                <?php if (empty($_depo_names)): ?><small class="muted">Tanımlar → Depolar'dan ekleyin</small><?php endif; ?>
            </label>
            <?php if (!$form_is_cikma && !$_form_yerel): ?>
            <?php $_cur_urun_sahibi = (int)($record['urun_sahibi_id'] ?? 0); ?>
            <label><span class="pt-et">Ürün Sahibi</span>
                <select name="urun_sahibi_id" id="urunSahibiSel"
                        class="<?= $_cur_urun_sahibi > 0 ? 'urun-sahibi-selected' : '' ?>">
                    <option value="">Seçilmedi</option>
                    <?php foreach ($firma_list as $_us): ?>
                    <option value="<?= (int)$_us['id'] ?>"<?= $_cur_urun_sahibi === (int)$_us['id'] ? ' selected' : '' ?>>
                        <?= h($_us['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php $_brand_col_ok = !function_exists('db_has_column') || db_has_column('loading_records', 'brand'); ?>
            <?php if (!$_brand_col_ok): ?>
            <div class="span-2" style="background:#fee2e2;border:1px solid #fca5a5;border-radius:8px;padding:10px 12px;color:#991b1b;font-size:.83rem;line-height:1.5">
                ⚠ <strong>Marka kaydedilemiyor:</strong> veritabanında <code>loading_records.brand</code> kolonu yok.<br>
                <?php if (function_exists('is_admin') && is_admin()): ?>
                <a href="migrate.php" class="btn btn-sm btn-primary" style="margin-top:6px" target="_blank">🔧 Şema Migrasyon</a>
                <span style="margin-left:6px">veya phpMyAdmin → SQL:
                <code style="background:#fff;padding:2px 6px;border-radius:4px;user-select:all">ALTER TABLE `loading_records` ADD COLUMN `brand` VARCHAR(20) NULL;</code></span>
                <?php else: ?>
                Lütfen bir yönetici ile iletişime geçin.
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <label><span class="pt-et">Marka</span>
                <input type="text" name="brand" value="<?= h($record['brand'] ?? '') ?>" data-uppercase="tr"
                       placeholder="yazın veya listeden seçin" <?= suggest_attrs('brand') ?>>
            </label>
            <?php endif; ?>
            <?php if (!$form_is_cikma): ?>
            <label class="yk-genis"><span class="pt-et">Not</span>
                <input type="text" name="etiket" value="<?= h($record['etiket'] ?? '') ?>" placeholder="Yazdırmada görünecek not" style="border:2px solid #c00000;"<?= $_kat('etiket') ?>>
            </label>
            <?php endif; ?>
            <?php if (!$form_is_cikma && !$_form_yerel): ?>
            <label><span class="pt-et">Gümrük</span>
                <input type="text" name="gumruk" value="<?= h($record['gumruk'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('gumruk') ?>>
            </label>
            <label><span class="pt-et">Casus No</span>
                <input type="text" name="casus_no" value="<?= h($record['casus_no'] ?? '') ?>" data-uppercase="tr">
            </label>
            <?php endif; ?>
        </div>
<?php if ($_form_yerel): ?>
      </div>
      <div class="ikili-yari ikili-nakliye">
        <h3 class="ikili-baslik">Nakliye Bilgileri</h3>
        <div class="grid grid-nakliye">
<?php else: ?>
    </div>
</section>
<?php endif; ?>

<!-- ============== NAKLİYE BİLGİLERİ (açılır) — yükleme'de göster ============== -->
<?php if (!$form_is_cikma && !$_form_yerel): ?>
<section class="card collapsible-card<?= $collapsed_class ?>">
    <div class="card-head card-head-toggle">
        <h2>Nakliye Bilgileri</h2>
        <button type="button" class="toggle-arrow" aria-label="Aç/Kapat">▾</button>
    </div>
    <div class="card-body">
        <div class="grid grid-nakliye">
<?php endif; ?>
<?php if (!$form_is_cikma): ?>
            <label class="yk-genis"><span class="pt-et">Nakliye Şirketi</span>
                <?php if ($_yn_cari): ?><select name="nakliye_sirketi" data-arama><?= sel_opt('nakliye_sirketi', (string)($record['nakliye_sirketi'] ?? ''), $_yn_cari) ?></select><?php else: ?>
                <input type="text" name="nakliye_sirketi" value="<?= h($record['nakliye_sirketi'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('nakliye_sirketi') ?><?= $_kat('nakliye_sirketi') ?>>
                <?php endif; ?>
            </label>
            <label><span class="pt-et">Şoför Adı</span>
                <input type="text" name="sofor_adi" value="<?= h($record['sofor_adi'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('sofor_adi') ?><?= $_kat('sofor_adi') ?>>
            </label>
            <label><span class="pt-et">Telefon</span>
                <input type="tel" name="telefon" value="<?= h($record['telefon'] ?? '') ?>" inputmode="tel"
                       <?= suggest_attrs('telefon') ?><?= $_kat('telefon') ?>>
            </label>
            <label><span class="pt-et">Ön Plaka No</span>
                <input type="text" name="on_plaka" value="<?= h($record['on_plaka'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('on_plaka') ?><?= $_kat('on_plaka') ?>>
            </label>
            <label><span class="pt-et">Arka Plaka No</span>
                <input type="text" name="arka_plaka" value="<?= h($record['arka_plaka'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('arka_plaka') ?><?= $_kat('arka_plaka') ?>>
            </label>
            <?php if (!$_form_yerel): ?>
            <label><span class="pt-et">Ulaşım</span>
                <input type="text" name="ulasim" value="<?= h($record['ulasim'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('ulasim') ?>>
            </label>
            <label><span class="pt-et">Gideceği Ülke</span>
                <input type="text" name="gidecek_ulke" value="<?= h($record['gidecek_ulke'] ?? '') ?>" data-uppercase="tr"
                       <?= suggest_attrs('gidecek_ulke') ?>>
            </label>
            <?php endif; ?>
        </div>
<?php if ($_form_yerel): ?>
      </div>
<?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php endif; /* $form_syk */ ?>
<!-- ============== YÜKLEME PLANI / PALETLER ============== -->
<section class="card<?= $_ftr_kilitli ? ' fatura-kilitli' : '' ?>"<?= $_ftr_kilitli ? ' inert' : '' ?>>
    <div class="card-head pallet-card-head">
        <h2>Yükleme Planı (Paletler)</h2>
        <div class="pallet-actions">
            <div class="pallet-sec-btns">
                <button type="button" class="btn btn-ghost btn-sm" id="topluAcBtn">⊞ Toplu Düzenle</button>
                <?php if (!$form_sebo): ?><button type="button" class="btn btn-ghost btn-sm" id="yapistirAcBtn">📋 Yapıştır</button><?php endif; ?>
                <?php if (!$_form_arac): ?><button type="button" class="btn btn-ghost btn-sm" id="topluIsleBtn">✓ Toplu Raporla</button><?php endif; ?>
                <?php if ($_form_yerel): /* v742: yüklemeden seçerek ya da hepsini birden çıkar (Kaydet'e basınca fişler boşa düşer) */ ?>
                <button type="button" class="btn btn-ghost btn-sm" id="seciliCikarBtn" disabled>✕ Seçilenleri Çıkar</button>
                <button type="button" class="btn btn-ghost btn-sm" id="tumunuCikarBtn">✕ Tümünü Çıkar</button>
                <?php endif; ?>
            </div>
            <?php if (!$form_sebo || $_form_yerel): ?><button type="button" class="btn <?= $_form_yerel ? 'btn-ghost' : 'btn-primary' ?> pallet-add-main" id="addPalletBtn"<?= $_form_yerel ? ' title="Palet fişi olmayan palet (ör. fason işlenen ürün)"' : '' ?>>+ Yeni Palet Ekle</button><?php endif; ?>
            <?php if ($_form_yerel): ?><button type="button" class="btn btn-primary pallet-add-main" id="pfYukleBtn">＋ Palet Fişinden Yükle</button><?php endif; ?>
        </div>
    </div>
    <?php if ($form_syk && !$_ftr_kilitli && ($_fz_say = count(array_filter($form_ysg['satirlar'] ?? [], static fn(array $s): bool => (int)($s['paletfisi_ref'] ?? 0) === 0))) > 0): /* v762 */ ?>
    <p class="muted" data-fissiz-say="<?= $_fz_say ?>">Bu yüklemede palet fişi olmayan <?= $_fz_say ?> palet daha var.<?php if (function_exists('sebo_ypl_can') && sebo_ypl_can() && sebo_ypl_acik(db())): ?> <a href="sebo_yukleme_palet.php?ref=<?= (int)$form_ysg['sebo_ref'] ?>#fissiz">Fişsiz paletleri düzenle</a><?php endif; ?></p>
    <?php endif; ?>

    <!-- Toplu Giriş — Excel Tablo -->
    <div id="topluPanel" class="toplu-panel" style="display:none">
        <div class="toplu-panel-head">
            <strong>Toplu Palet Düzenleme</strong>
            <span class="muted" id="topluCount" style="font-size:.82rem"></span>
            <div style="margin-left:auto;display:flex;gap:8px">
                <?php if (!$form_sebo || $_form_yerel): ?><button type="button" id="topluSatirEkle" class="btn btn-sm btn-ghost">+ Satır</button><?php endif; ?>
                <button type="button" id="topluListeyeEkle" class="btn btn-sm btn-primary">✓ Kaydet</button>
                <button type="button" id="topluKapat" class="btn btn-sm btn-ghost">✕</button>
            </div>
        </div>
        <div class="toplu-tablo-wrap">
            <table class="toplu-tablo">
                <thead>
                    <?php if ($_form_arac): /* v742: SEBO araç yükleme satırı gibi (app.js addRow ile aynı sıra) */ ?>
                    <tr>
                        <th>#</th>
                        <th>Palet Fişi</th>
                        <th>Ürün</th>
                        <th>Kasa Cinsi</th>
                        <th>Palet Tipi</th>
                        <th>Kasa Adeti</th>
                        <th>Brüt KG</th>
                        <th class="tp-num">Dara</th>
                        <th class="tp-num">Net</th>
                        <th></th>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <th>#</th>
                        <th>Palet</th>
                        <th>Kasa Adeti</th>
                        <th>Brüt KG</th>
                        <th>Size</th>
                        <th>Kasa Cinsi</th>
                        <th>Palet Tipi</th>
                        <th>Depo</th>
                        <th>Ürün</th>
                        <th>Cinsi</th>
                        <th class="tp-num">Dara</th>
                        <th class="tp-num">Net</th>
                        <th></th>
                    </tr>
                    <?php endif; ?>
                </thead>
                <tbody id="topluTbody"></tbody>
            </table>
        </div>
        <p class="muted" style="font-size:.78rem;margin:6px 0 0">
            Enter → aynı sütunda alt satıra geç &nbsp;·&nbsp; Tab → sağ hücre &nbsp;·&nbsp;
            <strong>Bir hücreye çok satırlı veri yapıştırırsanız aşağıya doğru dolar.</strong>
        </p>
    </div>

    <!-- Yapıştır — Excel sütunu kopyala/yapıştır -->
    <div id="yapistirPanel" class="toplu-panel" style="display:none">
        <div class="toplu-panel-head">
            <strong>📋 Excel'den Yapıştır</strong>
            <span class="muted" id="ypCount" style="font-size:.82rem"></span>
            <div style="margin-left:auto;display:flex;gap:8px">
                <button type="button" id="ypTemizle" class="btn btn-sm btn-ghost">Temizle</button>
                <button type="button" id="ypKapat" class="btn btn-sm btn-ghost">✕</button>
            </div>
        </div>

        <div class="yp-cols yp-cols-4">
            <div class="yp-col">
                <label class="yp-col-head" for="ypPaletNo">Palet No sütunu <span class="yp-ops">opsiyonel</span></label>
                <textarea id="ypPaletNo" class="yp-ta" rows="6" spellcheck="false" autocomplete="off"
                          placeholder="1&#10;2&#10;3&#10;…"></textarea>
                <small class="yp-col-info" id="ypPaletNoInfo">otomatik</small>
            </div>
            <div class="yp-col">
                <label class="yp-col-head" for="ypKasa">Kasa Adeti sütunu</label>
                <textarea id="ypKasa" class="yp-ta" rows="6" spellcheck="false" autocomplete="off"
                          inputmode="numeric" placeholder="150&#10;150&#10;380&#10;…"></textarea>
                <small class="yp-col-info" id="ypKasaInfo">0 satır</small>
            </div>
            <div class="yp-col">
                <label class="yp-col-head" for="ypBrut">Brüt KG sütunu</label>
                <textarea id="ypBrut" class="yp-ta" rows="6" spellcheck="false" autocomplete="off"
                          inputmode="decimal" placeholder="828&#10;823&#10;830&#10;…"></textarea>
                <small class="yp-col-info" id="ypBrutInfo">0 satır</small>
            </div>
            <div class="yp-col">
                <label class="yp-col-head" for="ypSize">Size sütunu <span class="yp-ops">opsiyonel</span></label>
                <textarea id="ypSize" class="yp-ta" rows="6" spellcheck="false" autocomplete="off"
                          placeholder="60/70&#10;60/70&#10;70/80&#10;…"></textarea>
                <small class="yp-col-info" id="ypSizeInfo">0 satır</small>
            </div>
        </div>
        <p class="yp-hint">
            Excel'de sütunu seçip kopyalayın, ilgili kutuya yapıştırın — satır sırası korunur.
            Birden fazla sütunu birlikte kopyalarsanız soldan sağa otomatik dağıtılır.
            Palet No boş bırakılırsa otomatik numaralanır; Size tek bir değer yazılırsa tüm satırlara uygulanır.
        </p>

        <div class="excel-bulk-section">
            <strong style="font-size:.85rem">Tüm Satırlara Uygulanacak (1. satır değerleri):</strong>
            <div class="excel-bulk-grid">
                <label><span>Kasa Cinsi <span class="req">*</span></span><select id="ypKasaCinsi"></select></label>
                <label><span>Palet Tipi <span class="req">*</span></span><select id="ypPaletTipi"></select></label>
                <label><span>Depo <span class="req">*</span></span><select id="ypDepo"></select></label>
                <label><span>Ürün</span><select id="ypUrun"></select></label>
                <label><span>Cinsi</span><input type="text" id="ypUrunCesidi" data-uppercase="tr" placeholder="Ör: Big Top, Sultani…"></label>
            </div>
        </div>

        <div class="yp-mat-section">
            <div class="materials-block-head">
                <span>Ek Malzemeler (tüm satırlara uygulanır)</span>
                <button type="button" class="btn btn-sm btn-ghost" id="ypMatToggle">+ Malzeme Ekle</button>
            </div>
            <div id="ypMatSelectedList" class="mat-selected-list"></div>
            <div id="ypMatTableWrap" class="mat-table-wrap table-wrap" style="display:none">
                <table class="mat-pick-table">
                    <thead>
                        <tr>
                            <th>Malzeme Cinsi</th>
                            <th>Malzeme Adı</th>
                            <th>Adet</th>
                            <th class="mat-col-act"></th>
                        </tr>
                    </thead>
                    <tbody id="ypMatTbody"></tbody>
                </table>
                <div class="mat-table-foot">
                    <button type="button" class="btn btn-sm btn-ghost mat-add-extra-row" id="ypAddMatRow">+ Satır Ekle</button>
                </div>
            </div>
        </div>

        <div id="ypUyari" class="yp-uyari" style="display:none"></div>

        <div id="ypOnizlemeWrap" style="display:none">
            <div class="toplu-tablo-wrap" style="margin-top:10px">
                <table class="toplu-tablo yp-onizleme">
                    <thead><tr>
                        <th>Palet No</th><th>Kasa Adeti</th><th>Brüt KG</th><th>Size</th><th>Ürün</th><th>Cinsi</th>
                        <th class="tp-num">Dara</th><th class="tp-num">Net</th>
                    </tr></thead>
                    <tbody id="ypTbody"></tbody>
                </table>
            </div>
            <div class="yp-ozet" id="ypOzet"></div>
        </div>

        <div class="yp-mode-row">
            <label class="yp-mode"><input type="radio" name="ypMode" value="ekle" checked> Mevcut listeye ekle</label>
            <label class="yp-mode"><input type="radio" name="ypMode" value="degistir"> Listenin yerine geçsin</label>
        </div>

        <div class="toplu-actions">
            <button type="button" id="ypUygula" class="btn btn-primary yp-uygula" disabled>
                ✓ Paletleri Oluştur (<span id="ypRowCount">0</span>)
            </button>
        </div>
    </div>

    <div id="palletList" class="pallet-cards"></div>

    <!-- Toplamlar (mavi alan) -->
    <div class="totals">
        <div><span>Toplam Kasa</span><strong id="totKasa">0</strong></div>
        <div><span>Toplam Brüt</span><strong id="totBrut">0,000</strong></div>
        <div class="tot-orange"><span>Toplam Dara</span><strong id="totDara">0,000</strong></div>
        <div class="tot-orange"><span>Toplam Net</span><strong class="strong" id="totNet">0,000</strong></div>
    </div>

    <?php if ($is_edit_mode && !$_form_arac): /* v742: araç yükleme fişinde Raporlandı ayrımı yok (işaret Günlük Rapor'da kendiliğinden konur) */ ?>
    <!-- İşaretli / İşaretsiz ayrım özeti (sadece düzenleme modunda) -->
    <div id="islendiOzetWrap">
        <button type="button" id="islendiOzetToggle" class="islendi-ozet-toggle">▸ Raporlandı / Raporlanmadı Ayrım</button>
        <div id="islendiOzetPanel" class="islendi-ozet-panel" style="display:none">
            <div class="islendi-ozet-grid">
                <div class="islendi-ozet-section islendi-ozet-done">
                    <div class="islendi-ozet-head">✓ Raporlandı Paletler</div>
                    <div class="islendi-ozet-row"><span>Palet</span><strong id="isAdet">0</strong></div>
                    <div class="islendi-ozet-row"><span>Kasa</span><strong id="isKasa">0</strong></div>
                    <div class="islendi-ozet-row"><span>Brüt KG</span><strong id="isBrut">0,000</strong></div>
                    <div class="islendi-ozet-row"><span>Dara KG</span><strong id="isDara">0,000</strong></div>
                    <div class="islendi-ozet-row"><span>Net KG</span><strong id="isNet">0,000</strong></div>
                </div>
                <div class="islendi-ozet-section islendi-ozet-pending">
                    <div class="islendi-ozet-head">○ Raporlanmadı Paletler</div>
                    <div class="islendi-ozet-row"><span>Palet</span><strong id="nisAdet">0</strong></div>
                    <div class="islendi-ozet-row"><span>Kasa</span><strong id="nisKasa">0</strong></div>
                    <div class="islendi-ozet-row"><span>Brüt KG</span><strong id="nisBrut">0,000</strong></div>
                    <div class="islendi-ozet-row"><span>Dara KG</span><strong id="nisDara">0,000</strong></div>
                    <div class="islendi-ozet-row"><span>Net KG</span><strong id="nisNet">0,000</strong></div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</section>

<div class="form-foot">
    <a href="<?= h($cancel_url ?? 'records.php') ?>" class="btn btn-ghost">İptal</a>
    <?php if (!$_ftr_kilitli): ?><button class="btn btn-primary btn-lg" type="submit"><?= h($submit_label) ?></button><?php endif; ?>
</div>

<script id="materialsData" type="application/json"><?= json_encode($mat_js, JSON_UNESCAPED_UNICODE) ?></script>
<script id="kasaCinsiData" type="application/json"><?= json_encode($_sf_l !== null ? $_sf_l['kasa'] : array_map(fn($r)=>['id'=>(int)$r['id'],'name'=>$r['name'],'unit'=>(float)$r['unit_dara_kg']], $kasa_cinsi_list), JSON_UNESCAPED_UNICODE) ?></script>
<script id="paletTipiData" type="application/json"><?= json_encode($_sf_l !== null ? $_sf_l['palet'] : array_map(fn($r)=>['id'=>(int)$r['id'],'name'=>$r['name'],'unit'=>(float)$r['unit_dara_kg']], $palet_tipi_list), JSON_UNESCAPED_UNICODE) ?></script>
<script id="materialTypesData" type="application/json"><?= json_encode($type_labels, JSON_UNESCAPED_UNICODE) ?></script>
<script id="palletMaterialTypesData" type="application/json"><?= json_encode(pallet_material_types(), JSON_UNESCAPED_UNICODE) ?></script>
<script id="palletsInit" type="application/json"><?= json_encode(
    array_map(fn($p) => array_merge($p, [
        'brut_kg'    => isset($p['brut_kg'])    ? (float)$p['brut_kg']    : null,
        'dara_kg'    => isset($p['dara_kg'])    ? (float)$p['dara_kg']    : null,
        'net_kg'     => isset($p['net_kg'])     ? (float)$p['net_kg']     : null,
        'kasa_adeti'  => isset($p['kasa_adeti']) ? (int)  $p['kasa_adeti'] : null,
        'urun_cesidi' => (string)($p['urun_cesidi'] ?? ''),
        'islendi'     => !empty($p['islendi'])   ? true                    : false,
        // Malzeme miktarlarını TEMİZ sayı olarak ver: DB "90.000" → 90.
        // (Aksi halde num() '.'yi binlik ayırıcı sanıp 90→90000 yapıyordu.)
        'materials'  => array_map(fn($m) => [
            'material_id' => (int)($m['material_id'] ?? 0),
            'quantity'    => (float)($m['quantity'] ?? 0),
        ], $p['materials'] ?? []),
    ]), $pallets),   // v691: SEBO formunda da paletler kartlarda (sebo_pid / sebo_dara / sebo_anahtar ile)
    JSON_UNESCAPED_UNICODE) ?></script>
<script id="suggestData" type="application/json"><?= json_encode($_suggest_lists, JSON_UNESCAPED_UNICODE) ?></script>
<script id="soforTelefonData" type="application/json"><?= json_encode($_sofor_tel, JSON_UNESCAPED_UNICODE) ?></script>
<script id="depoListData" type="application/json"><?= json_encode($_depo_names, JSON_UNESCAPED_UNICODE) ?></script>
<script id="urunListData" type="application/json"><?= json_encode($_urun_names, JSON_UNESCAPED_UNICODE) ?></script>

</form>

<?php if ($_form_yerel): ?>
<!-- ── v693: PALET FİŞİNDEN YÜKLE (SEBO'daki gibi: fişleri işaretle, sağ üstteki Seç ile yüklemeye al) ── -->
<div id="pfsOverlay" class="pm-overlay" style="display:none" role="dialog" aria-modal="true" aria-labelledby="pfsTitle">
  <div class="pm-dialog pfs-dialog pt">
    <div class="pm-header pfs-header">
      <h2 class="pm-title" id="pfsTitle">Palet Fişleri</h2>
      <div class="pfs-head-btns">
        <button type="button" class="btn btn-primary btn-sm" id="pfsSec" disabled>Seç</button>
        <button type="button" class="pm-close" id="pfsClose" aria-label="Kapat">✕</button>
      </div>
    </div>
    <div class="pfs-suzgec">
      <label>Başlangıç
        <input type="date" id="pfsBaslangic" value="<?= h(date('Y-m-d', strtotime('-30 days'))) ?>">
      </label>
      <label class="pfs-ara">Ara
        <input type="search" id="pfsAra" placeholder="Parti no, firma, ürün, belge no" data-uppercase="tr" autocomplete="off">
      </label>
      <button type="button" class="btn btn-ghost btn-sm" id="pfsListele">Listele</button>
    </div>
    <p class="muted pfs-bilgi" id="pfsBilgi">Yüklemeye alınabilecek palet fişleri listelenir; başka yüklemeye alınmış ya da kilitli fişler çıkmaz.</p>
    <div class="table-wrap pfs-tablo-wrap">
      <table class="data-table tablo-kart pfs-tablo">
        <thead><tr>
          <th class="pfs-sec-th"><input type="checkbox" id="pfsHepsi" aria-label="Tümünü seç"></th>
          <th>Belge No</th><th>Tarih</th><th>Parti No</th><th>Firma</th><th>Ürün</th>
          <th>Kasa Cinsi</th><th>Palet Tipi</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Brüt</th><th class="sayi">Net</th><th>Depo</th>
        </tr>
        <tr class="pfs-suz-satir" id="pfsSuzSatir">
          <th class="pfs-sec-th" data-label=""><button type="button" class="pfs-suz-temizle" id="pfsSuzTemizle" title="Süzgeçleri temizle" aria-label="Süzgeçleri temizle" hidden>✕</button></th>
          <th data-label="Belge No"><input type="search" data-pfs-suz="1" placeholder="süz" aria-label="Belge No süz" autocomplete="off"></th>
          <th data-label="Tarih"><input type="search" data-pfs-suz="2" placeholder="süz" aria-label="Tarih süz" autocomplete="off"></th>
          <th data-label="Parti No"><input type="search" data-pfs-suz="3" placeholder="süz" aria-label="Parti No süz" autocomplete="off"></th>
          <th data-label="Firma"><input type="search" data-pfs-suz="4" placeholder="süz" aria-label="Firma süz" autocomplete="off"></th>
          <th data-label="Ürün"><input type="search" data-pfs-suz="5" placeholder="süz" aria-label="Ürün süz" autocomplete="off"></th>
          <th data-label="Kasa Cinsi"><input type="search" data-pfs-suz="6" placeholder="süz" aria-label="Kasa Cinsi süz" autocomplete="off"></th>
          <th data-label="Palet Tipi"><input type="search" data-pfs-suz="7" placeholder="süz" aria-label="Palet Tipi süz" autocomplete="off"></th>
          <th data-label="Palet"><input type="search" data-pfs-suz="8" placeholder="süz" aria-label="Palet süz" autocomplete="off"></th>
          <th data-label="Adet"><input type="search" data-pfs-suz="9" placeholder="süz" aria-label="Adet süz" autocomplete="off"></th>
          <th data-label="Brüt"><input type="search" data-pfs-suz="10" placeholder="süz" aria-label="Brüt süz" autocomplete="off"></th>
          <th data-label="Net"><input type="search" data-pfs-suz="11" placeholder="süz" aria-label="Net süz" autocomplete="off"></th>
          <th data-label="Depo"><input type="search" data-pfs-suz="12" placeholder="süz" aria-label="Depo süz" autocomplete="off"></th>
        </tr></thead>
        <tbody id="pfsGovde"><tr><td colspan="13" class="empty">Listele'ye basın.</td></tr></tbody>
      </table>
    </div>
    <div class="pfs-alt muted" id="pfsSecili">0 fiş seçili</div>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/_palet_pencere.php';   // palet ekleme / düzenleme penceresi ?>

<script>
(function () {
    var dirty = false;
    var form = document.querySelector('form[method="post"]');
    if (!form) return;

    form.addEventListener('input',  function () { dirty = true; });
    form.addEventListener('change', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });

    document.addEventListener('click', function (e) {
        if (e.target.closest('#pmSave') ||
            e.target.closest('#pmDelete') ||
            e.target.closest('#addPalletBtn') ||
            e.target.closest('[data-del]')) {
            dirty = true;
        }
    });

    window.addEventListener('beforeunload', function (e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
    });
})();
</script>
<script>
(function () {
    var btn   = document.getElementById('islendiOzetToggle');
    var panel = document.getElementById('islendiOzetPanel');
    if (!btn || !panel) return;
    btn.addEventListener('click', function () {
        var open = panel.style.display !== 'none';
        panel.style.display = open ? 'none' : 'block';
        btn.textContent = (open ? '▸' : '▾') + ' Raporlandı / Raporlanmadı Ayrım';
    });
})();
(function () {
    var sel = document.getElementById('urunSahibiSel');
    if (!sel) return;
    sel.addEventListener('change', function () {
        this.classList.toggle('urun-sahibi-selected', this.value !== '');
    });
})();
</script>
