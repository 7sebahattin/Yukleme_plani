<?php
// =========================================================
// config/cari_kart_pencere.php — SEBO ikizi Cari Kayıt Kartı penceresi (v781; include-only)
//
// 8 sekme (SEBO sırası + bizim Ek Bilgiler):
//   1. Genel Bilgiler   2. Müşteri   3. H.K.S. Bildirim   4. Üretici
//   5. Uyarı ve Notlar  6. Özel Gruplar  7. İhracat/İthalat  8. Ek Bilgiler (IBAN, yetkili, doğum tarihi, bakiyeler, ekstre, işlemler)
//
// Yalnız OKUR; tüm yazmalar cari_kaydet.php'ye gider.
// SEBO ek tabloları kurulmamışsa (cari_sebo_ek_hazir() false) sayfa hatasız açılır, yeni SEBO kutuları gizli kalır.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** Ondalık değeri TR virgüllü biçimde gösterir; null/boş ise '' (0 uydurmaz!). */
function ckp_dec_tr(mixed $v, int $d = 2): string
{
    if ($v === null || $v === '') return '';
    return number_format((float)$v, $d, ',', '.');
}

/** 4 haneli fiyat/tutar/risk değerlerinde küsuratı kesmeden (en az $minD, en çok $maxD hane) gösterir. */
function ckp_dec_tr_esnek(mixed $v, int $minD = 2, int $maxD = 4): string
{
    if ($v === null || $v === '') return '';
    $s = number_format((float)$v, $maxD, ',', '.');
    $p = strpos($s, ',');
    if ($p === false) return $s;
    $tam = substr($s, 0, $p);
    $ond = rtrim(substr($s, $p + 1), '0');
    if (strlen($ond) < $minD) $ond = str_pad($ond, $minD, '0');
    return $ond === '' ? $tam : ($tam . ',' . $ond);
}

/** <select> seçenekleri: bilinmeyen kayıtlı değer varsa kaybetmeden ekler, null/boş ise boş seçenek seçilir. */
function ckp_opt(array $liste, mixed $secili, bool $bosEkle = true): string
{
    $sStr = ($secili === null || $secili === '') ? '' : (string)$secili;
    $out = $bosEkle ? '<option value=""></option>' : '';
    $bulundu = ($sStr === '');
    foreach ($liste as $k => $ad) {
        $ks = (string)$k;
        $sel = ($sStr !== '' && $ks === $sStr);
        if ($sel) $bulundu = true;
        $out .= '<option value="' . h($ks) . '"' . ($sel ? ' selected' : '') . '>' . h((string)$ad) . '</option>';
    }
    if (!$bulundu && $sStr !== '') {
        $out .= '<option value="' . h($sStr) . '" selected>Kod #' . h($sStr) . '</option>';
    }
    return $out;
}

/**
 * Cari Kayıt Kartı pencere gövdesi (#ckPencereGovde içine basılır; ?parca=detay&id=N, ?yeni=1, ?kopya=N).
 * @param ?array $kart   Düzenlenecek mevcut kart (yeni kartta null)
 * @param ?array $kopya  Çoğalt kaynak kartı (varsa)
 * @param string $sekme  Açılış sekmesi: genel|musteri|hks|uretici|uyari|ozel|ihracat|ek|ekstre
 */
function ckp_pencere_html(PDO $pdo, ?array $kart, ?array $kopya = null, string $sekme = 'genel', array $getParams = []): string
{
    $yeni = ($kart === null);
    $id = $yeni ? 0 : (int)$kart['id'];
    $seboEkHazir = cari_sebo_ek_hazir($pdo);
    $ekSemaHazir = cari_ek_hazir($pdo);
    $entegreCanli = cari_sebo_entegre_canli($pdo);

    // Kayıt verisi (mevcut kart / çoğalt / yeni kart SEBO varsayılanları)
    $kaynak = $kart ?? $kopya;
    $ek = [];
    $bahceler = [];
    $seboRef = 0;
    if ($kart !== null) {
        $ek = $seboEkHazir ? cari_sebo_ek_oku($pdo, $id) : [];
        $bahceler = $seboEkHazir ? cari_bahce_sera_oku($pdo, $id) : [];
        $esMap = cari_sebo_esleme_toplu($pdo, [$id]);
        $seboRef = (int)($esMap[$id]['sebo_ref'] ?? 0);
    } elseif ($kopya !== null) {
        $ek = $seboEkHazir ? cari_sebo_ek_oku($pdo, (int)$kopya['id']) : [];
        unset($ek['cari_id'], $ek['kisa_kod'], $ek['sebo_son_islem'], $ek['sebo_son_kullanici'], $ek['sebo_son_zaman'], $ek['sebo_hisse_cari_ref']);
    } else {
        $ek = cari_sebo_yeni_varsayilanlar();
    }

    $canSave = $yeni ? cari_can('create') : cari_can('edit');
    $canCreate = cari_can('create');
    $canDel = cari_can('delete');
    $canXlsx = function_exists('can') ? can('reports.export') : true;

    $tipler = ckl_tip_secenekleri($pdo);
    $tip = (string)($kaynak['tip'] ?? 'musteri');
    $kodOnerileri = $yeni ? cari_sebo_kod_onerileri($pdo, array_keys($tipler)) : [];
    $kod = $yeni ? ($kodOnerileri[$tip] ?? cari_sebo_kod_oner($pdo, $tip)) : (string)$kart['kod'];
    $unvan = (string)($kaynak['unvan'] ?? '');
    $vd = (string)($kaynak['vergi_dairesi'] ?? '');
    $vno = $kopya !== null ? '' : (string)($kaynak['vergi_no'] ?? '');
    $tckn = $kopya !== null ? '' : (string)($kaynak['tckn'] ?? '');
    $vtck = $vno !== '' ? $vno : $tckn;
    $grupId = isset($kaynak['grup_id']) && $kaynak['grup_id'] !== null && $kaynak['grup_id'] !== '' ? (int)$kaynak['grup_id'] : 0;
    $adres1 = (string)($kaynak['adres'] ?? '');
    $il = (string)($kaynak['il'] ?? '');
    $ulke = (string)($kaynak['ulke'] ?? '');
    $gsm = (string)($kaynak['telefon'] ?? '');
    $eposta = (string)($kaynak['eposta'] ?? '');
    $pb = (string)($kaynak['para_birimi'] ?? 'TRY');
    $vadeGun = ($kaynak !== null)
        ? (($kaynak['vade_gun'] !== null && $kaynak['vade_gun'] !== '') ? (string)(int)$kaynak['vade_gun'] : '')
        : '0';
    $notlar = (string)($kaynak['notlar'] ?? '');
    $yetkili = (string)($kaynak['yetkili'] ?? '');
    $iban = (string)($kaynak['iban'] ?? '');
    $dogum = (string)($kaynak['dogum_tarihi'] ?? '');
    $pasif = $kart !== null ? ((int)$kart['aktif'] !== 1) : false;

    $gruplar = cari_tanim_listesi($pdo, 'grup', true);
    $ozelGruplar = cari_tanim_listesi($pdo, 'ozel_grup', true);
    $hissedarlar = [];
    try {
        $stH = $pdo->query('SELECT id, kod, unvan FROM cari_kartlar WHERE aktif = 1 ORDER BY unvan LIMIT 1000');
        $hissedarlar = $stH->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $hissedarlar = []; }

    $edon = $kart !== null ? cari_edonusum_oku($pdo, $id) : null;
    $edonFark = $kart !== null ? cari_sebo_edonusum_farklari($edon, $ek) : [];
    $krediLim = $kart !== null ? cari_kredi_limiti_oku($pdo, $id) : null;
    $logoKod = $kart !== null ? (cari_logo_kodlari($pdo, [$id])[$id] ?? []) : [];
    $eksikler = $kart !== null ? array_values(cari_kart_vurgu_eksik($kart)) : [];

    // Sekme açılma kuralları (Müşteri / Üretici tipe göre; dolu bilgi varsa yine açılır!)
    $sekmeDurum = cari_sebo_sekme_durumu($tip, $ek, $bahceler);
    $hksYetki = function_exists('cari_hks_can') && cari_hks_can();
    if ($sekme === 'ekstre' || $sekme === 'bilgiler') $sekme = 'ek';
    if ($sekme === 'hks' && (!$hksYetki || $yeni)) $sekme = 'genel';
    if ($sekme === 'musteri' && !$sekmeDurum['musteri']) $sekme = 'genel';
    if ($sekme === 'uretici' && !$sekmeDurum['uretici']) $sekme = 'genel';

    // Alt durum çubuğu bilgisi
    $sonIslemMetin = $yeni ? 'Yeni kayıt' : 'Eklendi';
    $sonKulMetin = '';
    $sonZamMetin = '';
    $subeMetin = (string)($ek['sube_adi'] ?? '');
    if ($kart !== null) {
        $isl = cari_son_islem_toplu($pdo, [$id])[$id] ?? null;
        $sonIslemMetin = (string)($ek['sebo_son_islem'] ?? ($isl['islem'] ?? ($kart['updated_at'] ? 'Değişti' : 'Eklendi')));
        $sonKulMetin   = (string)($ek['sebo_son_kullanici'] ?? ($isl['kullanici'] ?? ''));
        $sonZamMetin   = ckl_zaman_bicim((string)($ek['sebo_son_zaman'] ?? ($isl['zaman'] ?? ($kart['updated_at'] ?: $kart['created_at'] ?? ''))));
    }

    // Seçenek listeleri
    $tipOpt = '';
    foreach ($tipler as $tk => $tad) {
        $tipOpt .= '<option value="' . h($tk) . '"' . ($tk === $tip ? ' selected' : '') . '>' . h($tad) . '</option>';
    }
    $grpOpt = '<option value=""></option>';
    $grpBulundu = ($grupId <= 0);
    foreach ($gruplar as $g) {
        $secG = ((int)$g['id'] === $grupId);
        if ($secG) $grpBulundu = true;
        $grpOpt .= '<option value="' . (int)$g['id'] . '"' . ($secG ? ' selected' : '') . '>' . h((string)$g['ad']) . '</option>';
    }
    if (!$grpBulundu && $grupId > 0) {
        try {
            $stG = $pdo->prepare("SELECT id, ad, aktif FROM cari_tanimlar WHERE id = ? AND tur = 'grup'");
            $stG->execute([$grupId]);
            $gr = $stG->fetch(PDO::FETCH_ASSOC);
            if ($gr) {
                $gEt = (string)$gr['ad'] . ((int)($gr['aktif'] ?? 1) !== 1 ? ' (Pasif)' : '');
                $grpOpt .= '<option value="' . $grupId . '" selected>' . h($gEt) . '</option>';
            }
        } catch (Throwable $e) {}
    }
    $pbOpt = '';
    foreach (cari_para_birimleri() as $pKod) {
        $pbOpt .= '<option value="' . h($pKod) . '"' . ($pKod === $pb ? ' selected' : '') . '>' . h(cari_sebo_pb_gor($pKod)) . '</option>';
    }
    $hissSec = (int)($ek['hissedar_cari_id'] ?? 0);
    $hissOpt = '<option value=""></option>';
    $hissBulundu = ($hissSec <= 0);
    foreach ($hissedarlar as $hr) {
        if ((int)$hr['id'] === $id) continue;
        $secH = ((int)$hr['id'] === $hissSec);
        if ($secH) $hissBulundu = true;
        $hissOpt .= '<option value="' . (int)$hr['id'] . '"' . ($secH ? ' selected' : '') . '>' . h($hr['kod'] . ' — ' . $hr['unvan']) . '</option>';
    }
    if (!$hissBulundu && $hissSec > 0 && $hissSec !== $id) {
        try {
            $stH0 = $pdo->prepare('SELECT id, kod, unvan, aktif FROM cari_kartlar WHERE id = ?');
            $stH0->execute([$hissSec]);
            $hr0 = $stH0->fetch(PDO::FETCH_ASSOC);
            if ($hr0) {
                $hEt = $hr0['kod'] . ' — ' . $hr0['unvan'] . ((int)($hr0['aktif'] ?? 1) !== 1 ? ' (Pasif)' : '');
                $hissOpt .= '<option value="' . $hissSec . '" selected>' . h($hEt) . '</option>';
            }
        } catch (Throwable $e) {}
    }

    // Özel Grup seçili listeleri (satır ayrılmış)
    $og1Sec = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($ek['ozel_grup1'] ?? '')) ?: [])));
    $og2Sec = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($ek['ozel_grup2'] ?? '')) ?: [])));
    $ogTumu = array_values(array_unique(array_merge(
        array_map(static fn(array $t): string => (string)$t['ad'], $ozelGruplar),
        $og1Sec,
        $og2Sec
    )));

    // Bakiyeler + Ekstre (Ek Bilgiler sekmesi için)
    $bakHtml = '';
    $ekstreHtml = '';
    $hksHtml = '';
    if ($kart !== null) {
        $bak = cari_pb_sirala(cari_bakiye($pdo, $id));
        foreach ($bak as $bpb => $b) {
            $x = cari_yon_h((int)$b['bakiye']);
            $e = cari_bakiye_etiketi((int)$b['bakiye']);
            $bakHtml .= '<div class="cari-bk-kutu cari-bk-kutu--' . $x . ' cari-bakiye" data-kurus="' . (int)$b['bakiye'] . '" data-pb="' . h($bpb) . '">'
                . '<div class="cari-bk-pb">' . h($bpb . ' · ' . cari_pb_ad($bpb)) . '</div>'
                . '<div class="cari-bk-tutar">' . h(cari_tutar_bicim(abs((int)$b['bakiye']), $bpb)) . '</div>'
                . '<div class="cari-bk-yontxt">' . h($e['metin']) . '</div></div>';
        }
        if ($bakHtml === '') {
            $bakHtml = '<div class="cari-bk-kutu cari-bk-kutu--d cari-bakiye" data-kurus="0" data-pb="' . h($pb) . '">'
                . '<div class="cari-bk-pb">' . h($pb . ' · ' . cari_pb_ad($pb)) . '</div>'
                . '<div class="cari-bk-tutar">' . h(cari_tutar_bicim(0, $pb)) . '</div>'
                . '<div class="cari-bk-yontxt">Denk</div></div>';
        }
        $E = cari_ekstre_durum($pdo, $kart, $getParams);
        $ekstreHtml = cari_ekstre_panel_html($pdo, $kart, $E);
        if ($sekme !== 'ek') {
            $ekstreHtml = (string)preg_replace('/^<div class="cari-panel" id="crPanelEkstre"/', '<div class="cari-panel" id="crPanelEkstre" hidden', $ekstreHtml, 1);
        }
        if ($hksYetki && function_exists('cari_hks_panel_html')) {
            $hksHtml = cari_hks_panel_html($pdo, $kart, false, $sekme === 'hks');
        }
    }

    $disAttr = $canSave ? '' : ' disabled';
    $seboGizli = $seboEkHazir ? '' : ' hidden';
    $seboDurumHtml = ($kart !== null && function_exists('sebo_kart_durum_html')) ? sebo_kart_durum_html($pdo, 'cari', $kart) : '';

    // Checkbox yardımcısı: mevcut kartta NULL ise işaretsiz, 1 ise işaretli
    $chk = static fn(string $k): string => (!empty($ek[$k]) && (int)$ek[$k] === 1) ? ' checked' : '';
    $eVal = static fn(string $k): string => ($ek[$k] ?? null) === null ? '' : (string)$ek[$k];
    $eInt = static fn(string $k): string => ($ek[$k] ?? null) === null || $ek[$k] === '' ? '' : (string)(int)$ek[$k];

    // Müşteri / Üretici sekmesi dolu bilgi bayrakları (JS'te tip değişince dolu sekme kapanmasın)
    $mDolu = cari_sebo_sekme_durumu('mustahsil', $ek, $bahceler)['musteri'] ? '1' : '0';
    $uDolu = cari_sebo_sekme_durumu('musteri', $ek, $bahceler)['uretici'] ? '1' : '0';

    ob_start(); ?>
<div class="ck-detay" id="ckDetay" data-id="<?= $id ?>" data-musteri-dolu="<?= $mDolu ?>" data-uretici-dolu="<?= $uDolu ?>">
  <div class="ck-detay-ic">
  <?php if (!$seboEkHazir): ?>
  <div class="ck-uyari ck-uyari--bilgi" role="status">
    SEBO ek alan tabloları henüz kurulmamış — temel cari alanları açık, SEBO ek kutuları gizli. Yönetici:
    <a href="migrate.php#cari-sebo-ek">Şema Migrasyon › Cari Kartları — SEBO Ek Alanları</a>
  </div>
  <?php endif; ?>

  <?php if ($kopya !== null): ?>
  <div class="ck-uyari ck-uyari--bilgi" role="status">
    <b><?= h((string)$kopya['kod'] . ' — ' . (string)$kopya['unvan']) ?></b> kartından çoğaltıldı. Yeni kod ve kimlik bilgilerini kontrol edip kaydedin.
  </div>
  <?php endif; ?>

  <?php if ($eksikler !== []): ?>
  <div class="ck-uyari ck-uyari--uyari" role="status">
    <b><?= (int)($kart['hizli'] ?? 0) === 1 ? 'Hızlı eklendi — eksikleri tamamlayın:' : 'Eksik bilgi:' ?></b>
    <?= h(implode(', ', $eksikler)) ?>
  </div>
  <?php endif; ?>

  <?php if ($edonFark !== []): ?>
  <div class="ck-uyari ck-uyari--uyari" role="status">
    <b>e-Dönüşüm ile SEBO arasında fark var (mevcut e-Dönüşüm kaydı korunuyor):</b>
    <?= h(implode(' · ', $edonFark)) ?>
  </div>
  <?php endif; ?>

  <?php if ($seboDurumHtml !== ''): ?>
  <div class="ck-sebo-durum-sar"><?= $seboDurumHtml ?></div>
  <?php endif; ?>

  <form method="post" action="cari_kaydet.php" id="ckKartForm" class="ck-kart-form" novalidate>
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="islem" value="kart_kaydet">
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="geri" value="cari_kartlari.php<?= $id > 0 ? '?id=' . $id : '' ?>">
    <input type="hidden" name="pasif_form" value="1">
    <input type="hidden" name="kod_oto" value="<?= $yeni ? '1' : '0' ?>">
    <input type="hidden" name="vtck_kaynak" value="<?= $vno !== '' ? 'vkn' : ($tckn !== '' ? 'tckn' : 'bos') ?>">
    <?php if ($seboEkHazir): ?>
    <input type="hidden" name="sebo_ek_form" value="1">
    <input type="hidden" name="sebo_ek_yeni" value="<?= ($yeni && $kopya === null) ? '1' : '0' ?>">
    <input type="hidden" name="bahce_gonder" value="1">
    <input type="hidden" name="sebo_mh_ref" value="<?= h($eInt('sebo_mh_ref')) ?>">
    <input type="hidden" name="sebo_il_id" value="<?= h($eInt('sebo_il_id')) ?>">
    <input type="hidden" name="sebo_ilce_id" value="<?= h($eInt('sebo_ilce_id')) ?>">
    <input type="hidden" name="sebo_belde_id" value="<?= h($eInt('sebo_belde_id')) ?>">
    <input type="hidden" name="sebo_ulke_ref" value="<?= h($eInt('sebo_ulke_ref')) ?>">
    <input type="hidden" name="sebo_doviz_ref" value="<?= h($eInt('sebo_doviz_ref')) ?>">
    <input type="hidden" name="sebo_plasiyer_ref" value="<?= h($eInt('sebo_plasiyer_ref')) ?>">
    <input type="hidden" name="sebo_e_profil_ref" value="<?= h($eInt('sebo_e_profil_ref')) ?>">
    <input type="hidden" name="sebo_e_belge_tipi_ref" value="<?= h($eInt('sebo_e_belge_tipi_ref')) ?>">
    <input type="hidden" name="sebo_hisse_cari_ref" value="<?= h($eInt('sebo_hisse_cari_ref')) ?>">
    <input type="hidden" name="sebo_sinif_ref" value="<?= h($eInt('sebo_sinif_ref')) ?>">
    <input type="hidden" name="sebo_sube_ref" value="<?= h($eInt('sebo_sube_ref')) ?>">
    <input type="hidden" name="sinif_adi" value="<?= h($eVal('sinif_adi')) ?>">
    <input type="hidden" name="sube_adi" value="<?= h($eVal('sube_adi')) ?>">
    <?php endif; ?>

    <div class="flash flash-error ck-form-hata" role="alert" hidden></div>

    <!-- Üst şerit: Cari Tipi (ortada SEBO rozeti gibi) + Ref (sağda) -->
    <div class="ck-kart-ust-serit">
      <div class="ck-tip-sar">
        <label class="sr-only" for="ckFormTip">Cari Tipi</label>
        <select name="tip" id="ckFormTip" class="ck-girdi ck-tip-sec"<?= $kodOnerileri ? ' data-ck-kodlar="' . h((string)json_encode($kodOnerileri, JSON_UNESCAPED_UNICODE)) . '"' : '' ?><?= $disAttr ?>><?= $tipOpt ?></select>
      </div>
      <div class="ck-ref-sar">
        <span>Ref.</span>
        <input type="text" class="ck-girdi ck-ref-kutu" value="<?= $seboRef > 0 ? $seboRef : '' ?>" readonly tabindex="-1" aria-label="Ref">
      </div>
    </div>

    <!-- Üst Kutulu Başlık Alanları (SEBO image_2.png birebir düzen) -->
    <div class="ck-ust-panel">
      <!-- Satır 1: Kodu / Kısa Kodu | Muh.Kodu (Kodu ve Muh.Kodu SEBO'daki gibi gri / elle yazılmaz) -->
      <div class="ck-satir-grid ck-sg-2">
        <div class="ck-al">
          <label for="ckKod">Kodu / Kısa Kodu</label>
          <div class="ck-cift">
            <input type="text" name="kod" id="ckKod" class="ck-girdi ck-kod-kutu ck-salt-girdi" value="<?= h($kod) ?>" maxlength="30" readonly tabindex="-1" title="Kod sistem tarafından otomatik verilir"<?= $disAttr ?>>
            <input type="text" name="kisa_kod" class="ck-girdi ck-kisakod-kutu ck-sayi" value="<?= h($eInt('kisa_kod')) ?>" inputmode="numeric" placeholder="" aria-label="Kısa Kodu"<?= $seboGizli . $disAttr ?>>
          </div>
        </div>
        <div class="ck-al"<?= $seboGizli ?>>
          <label for="ckMuhKod">Muh.Kodu</label>
          <div class="ck-cift ck-muh-cift">
            <input type="text" name="muh_kodu" id="ckMuhKod" class="ck-girdi ck-muh-kod ck-salt-girdi" value="<?= h($eVal('muh_kodu')) ?>" maxlength="40" readonly tabindex="-1" title="Muhasebe kodu elle yazılmaz"<?= $disAttr ?>>
            <input type="text" name="muh_adi" class="ck-girdi ck-muh-ad ck-salt-girdi" value="<?= h($eVal('muh_adi')) ?>" maxlength="120" readonly tabindex="-1" aria-label="Muhasebe Adı"<?= $disAttr ?>>
          </div>
        </div>
      </div>

      <!-- Satır 2: Ünvanı -->
      <div class="ck-al">
        <label for="ckUnvan">Ünvanı</label>
        <input type="text" name="unvan" id="ckUnvan" class="ck-girdi ck-unvan-girdi" value="<?= h($unvan) ?>" maxlength="200" required<?= $disAttr ?>>
      </div>

      <!-- Satır 3: Vergi Dairesi | Vergi No/TC Kimlik No -->
      <div class="ck-satir-grid ck-sg-2">
        <div class="ck-al">
          <label for="ckVd">Vergi Dairesi</label>
          <input type="text" name="vergi_dairesi" id="ckVd" class="ck-girdi" value="<?= h($vd) ?>" maxlength="100"<?= $disAttr ?>>
        </div>
        <div class="ck-al">
          <label for="ckVtck" class="ck-etiket-link">Vergi No/TC Kimlik No</label>
          <input type="text" name="vtck_no" id="ckVtck" class="ck-girdi" value="<?= h($vtck) ?>" maxlength="11" inputmode="numeric"<?= $disAttr ?>>
        </div>
      </div>

      <!-- Satır 4: Adı Soyadı -->
      <div class="ck-al"<?= $seboGizli ?>>
        <label for="ckAdiSoyadi" class="ck-etiket-link">Adı Soyadı</label>
        <input type="text" name="adi_soyadi" id="ckAdiSoyadi" class="ck-girdi" value="<?= h($eVal('adi_soyadi')) ?>" maxlength="60"<?= $disAttr ?>>
      </div>

      <!-- Satır 5: E-Fatura Sorgula / Ftr Tipi | İrsaliye Tipi / E-İrsaliye Sorgula -->
      <div class="ck-satir-grid ck-sg-2"<?= $seboGizli ?>>
        <div class="ck-al">
          <button type="button" class="ck-link-btn"<?= $entegreCanli ? ' data-ck-sorgu="efatura"' : ' disabled title="Entegratör bağlı değil"' ?>>E-Fatura Sorgula</button>
          <select name="fatura_tipi" id="ckFaturaTipi" class="ck-girdi" aria-label="E-Fatura Tipi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_fatura_tipleri(), $ek['fatura_tipi'] ?? null) ?></select>
        </div>
        <div class="ck-al ck-al--sag-btn">
          <label for="ckIrsaliyeTipi">İrsaliye Tipi</label>
          <div class="ck-cift">
            <select name="irsaliye_tipi" id="ckIrsaliyeTipi" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_irsaliye_tipleri(), $ek['irsaliye_tipi'] ?? null) ?></select>
            <button type="button" class="ck-link-btn"<?= $entegreCanli ? ' data-ck-sorgu="eirsaliye"' : ' disabled title="Entegratör bağlı değil"' ?>>E-İrsaliye Sorgula</button>
          </div>
        </div>
      </div>

      <!-- Satır 6: Grubu Kodu | Özel Kodu (2 kutu) -->
      <div class="ck-satir-grid ck-sg-2">
        <div class="ck-al">
          <label for="ckGrup">Grubu Kodu</label>
          <select name="grup_id" id="ckGrup" class="ck-girdi"<?= $disAttr ?>><?= $grpOpt ?></select>
        </div>
        <div class="ck-al"<?= $seboGizli ?>>
          <label for="ckOzel1">Özel Kodu</label>
          <div class="ck-cift">
            <input type="text" name="ozel_kod1" id="ckOzel1" class="ck-girdi" value="<?= h($eVal('ozel_kod1')) ?>" maxlength="30"<?= $disAttr ?>>
            <input type="text" name="ozel_kod2" class="ck-girdi" value="<?= h($eVal('ozel_kod2')) ?>" maxlength="30" aria-label="Özel Kodu 2"<?= $disAttr ?>>
          </div>
        </div>
      </div>

      <!-- Satır 7-8: Adres (eski çok satırlı adres varsa textarea ile satır sonları korunur) -->
      <div class="ck-al">
        <label for="ckAdres1">Adres</label>
        <?php if (preg_match('/[\r\n]/', $adres1)): ?>
        <textarea name="adres" id="ckAdres1" class="ck-girdi ck-adres-cok" rows="2" maxlength="500"<?= $disAttr ?>><?= h($adres1) ?></textarea>
        <?php else: ?>
        <input type="text" name="adres" id="ckAdres1" class="ck-girdi" value="<?= h($adres1) ?>" maxlength="500"<?= $disAttr ?>>
        <?php endif; ?>
      </div>
      <div class="ck-al"<?= $seboGizli ?>>
        <label for="ckAdres2" aria-label="Adres satır 2">&nbsp;</label>
        <input type="text" name="adres2" id="ckAdres2" class="ck-girdi" value="<?= h($eVal('adres2')) ?>" maxlength="200"<?= $disAttr ?>>
      </div>

      <!-- Satır 9: İl / İlçe / Belde (SEBO gibi kademeli açılır liste; eski metin listede yoksa korunur) -->
      <div class="ck-al">
        <label for="ckIl">İl / İlçe / Belde</label>
        <div class="ck-uclu">
          <select name="il" id="ckIl" class="ck-girdi" data-secili="<?= h($il) ?>" data-secili-id="<?= h($eInt('sebo_il_id')) ?>" aria-label="İl"<?= $disAttr ?>>
            <option value=""></option>
            <?php if ($il !== ''): ?><option value="<?= h($il) ?>" selected><?= h($il) ?></option><?php endif; ?>
          </select>
          <select name="ilce" id="ckIlce" class="ck-girdi" data-secili="<?= h($eVal('ilce')) ?>" data-secili-id="<?= h($eInt('sebo_ilce_id')) ?>" aria-label="İlçe"<?= $seboGizli . $disAttr ?>>
            <option value=""></option>
            <?php if ($eVal('ilce') !== ''): ?><option value="<?= h($eVal('ilce')) ?>" selected><?= h($eVal('ilce')) ?></option><?php endif; ?>
          </select>
          <select name="belde" id="ckBelde" class="ck-girdi" data-secili="<?= h($eVal('belde')) ?>" data-secili-id="<?= h($eInt('sebo_belde_id')) ?>" aria-label="Belde"<?= $seboGizli . $disAttr ?>>
            <option value=""></option>
            <?php if ($eVal('belde') !== ''): ?><option value="<?= h($eVal('belde')) ?>" selected><?= h($eVal('belde')) ?></option><?php endif; ?>
          </select>
        </div>
      </div>

      <!-- Satır 10: GSM / Tel 1 / 2 -->
      <div class="ck-al">
        <label for="ckGsm">GSM / Tel 1 / 2</label>
        <div class="ck-uclu">
          <input type="text" name="telefon" id="ckGsm" class="ck-girdi" value="<?= h($gsm) ?>" maxlength="40" placeholder="GSM"<?= $disAttr ?>>
          <input type="text" name="tel1" class="ck-girdi" value="<?= h($eVal('tel1')) ?>" maxlength="30" placeholder="Tel 1" aria-label="Tel 1"<?= $seboGizli . $disAttr ?>>
          <input type="text" name="tel2" class="ck-girdi" value="<?= h($eVal('tel2')) ?>" maxlength="30" placeholder="Tel 2" aria-label="Tel 2"<?= $seboGizli . $disAttr ?>>
        </div>
      </div>

      <!-- Satır 11: WhatsApp Tel | Posta Kodu | Mut.Dövizi -->
      <div class="ck-satir-grid ck-sg-3">
        <div class="ck-al"<?= $seboGizli ?>>
          <label for="ckWp" class="ck-etiket-link">WhatsApp Tel</label>
          <input type="text" name="whatsapp_tel" id="ckWp" class="ck-girdi" value="<?= h($eVal('whatsapp_tel')) ?>" maxlength="30"<?= $disAttr ?>>
        </div>
        <div class="ck-al"<?= $seboGizli ?>>
          <label for="ckPosta" class="ck-etiket-link">Posta Kodu</label>
          <input type="text" name="posta_kodu" id="ckPosta" class="ck-girdi" value="<?= h($eVal('posta_kodu')) ?>" maxlength="10"<?= $disAttr ?>>
        </div>
        <div class="ck-al">
          <label for="ckDoviz" class="ck-etiket-link">Mut.Dövizi</label>
          <select name="para_birimi" id="ckDoviz" class="ck-girdi"<?= $disAttr ?>><?= $pbOpt ?></select>
        </div>
      </div>
    </div>

    <!-- 8 Sekme Şeridi (SEBO sırası + Ek Bilgiler) -->
    <div class="ck-sekmeler" role="tablist" aria-label="Cari Kart Sekmeleri">
      <button type="button" class="ck-sekme-btn" role="tab" data-ck-tab="genel" aria-selected="<?= $sekme === 'genel' ? 'true' : 'false' ?>">Genel Bilgiler</button>
      <button type="button" class="ck-sekme-btn" role="tab" data-ck-tab="musteri" aria-selected="<?= $sekme === 'musteri' ? 'true' : 'false' ?>"<?= !$sekmeDurum['musteri'] ? ' disabled' : '' ?><?= $seboGizli ?>>Müşteri</button>
      <button type="button" class="ck-sekme-btn" role="tab" data-ck-tab="hks"<?= ($hksYetki && !$yeni) ? ' id="crSekmeHks"' : '' ?> aria-selected="<?= $sekme === 'hks' ? 'true' : 'false' ?>"<?= (!$hksYetki || $yeni) ? ' disabled' : '' ?>>H.K.S. Bildirim</button>
      <button type="button" class="ck-sekme-btn" role="tab" data-ck-tab="uretici" aria-selected="<?= $sekme === 'uretici' ? 'true' : 'false' ?>"<?= !$sekmeDurum['uretici'] ? ' disabled' : '' ?><?= $seboGizli ?>>Üretici</button>
      <button type="button" class="ck-sekme-btn" role="tab" data-ck-tab="uyari" aria-selected="<?= $sekme === 'uyari' ? 'true' : 'false' ?>">Uyarı ve Notlar</button>
      <button type="button" class="ck-sekme-btn" role="tab" data-ck-tab="ozel" aria-selected="<?= $sekme === 'ozel' ? 'true' : 'false' ?>"<?= $seboGizli ?>>Özel Gruplar</button>
      <button type="button" class="ck-sekme-btn" role="tab" data-ck-tab="ihracat" aria-selected="<?= $sekme === 'ihracat' ? 'true' : 'false' ?>">İhracat/İthalat</button>
      <button type="button" class="ck-sekme-btn ck-sekme-btn--ek" role="tab" data-ck-tab="ek" aria-selected="<?= $sekme === 'ek' ? 'true' : 'false' ?>">Ek Bilgiler</button>
    </div>

    <!-- 1. GENEL BİLGİLER -->
    <section class="ck-tab-panel" data-ck-panel="genel"<?= $sekme === 'genel' ? '' : ' hidden' ?>>
      <div class="ck-kutu-cerceve ck-chk-serit">
        <label class="ck-chk"<?= $seboGizli ?>><span>Gizli Ekstre</span><input type="checkbox" name="gizli_ekstre" value="1"<?= $chk('gizli_ekstre') . $disAttr ?>></label>
        <label class="ck-chk"<?= $seboGizli ?>><span>Kilitli Kayıt</span><input type="checkbox" name="kilitli" value="1"<?= $chk('kilitli') . $disAttr ?>></label>
        <label class="ck-chk"><span>Pasif Kayıt</span><input type="checkbox" name="pasif" value="1"<?= ($pasif ? ' checked' : '') . $disAttr ?>></label>
        <label class="ck-chk"<?= $seboGizli ?>><span>Mutabakat</span><input type="checkbox" name="mutabakat" value="1"<?= $chk('mutabakat') . $disAttr ?>></label>
        <label class="ck-chk"<?= $seboGizli ?>><span>Ürün Fiyatları Son Fiyat</span><input type="checkbox" name="urun_son_fiyat" value="1"<?= $chk('urun_son_fiyat') . $disAttr ?>></label>
      </div>
      <div class="ck-kutu-cerceve ck-satir-grid ck-sg-3"<?= $seboGizli ?>>
        <div class="ck-al">
          <label for="ckOdemeSekli">Ödeme Şekli</label>
          <select name="odeme_sekli" id="ckOdemeSekli" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_odeme_sekilleri(), $ek['odeme_sekli'] ?? null) ?></select>
        </div>
        <div class="ck-al">
          <label for="ckArtikel" class="ck-etiket-link">Artikel</label>
          <select name="stok_artikel" id="ckArtikel" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_artikel_tipleri(), $ek['stok_artikel'] ?? null) ?></select>
        </div>
        <div class="ck-al">
          <label for="ckSatisFiyati" class="ck-etiket-link">Satış Fiyatı</label>
          <select name="satis_fiyati" id="ckSatisFiyati" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_satis_fiyatlari(), $ek['satis_fiyati'] ?? null) ?></select>
        </div>
      </div>
      <div class="ck-kutu-cerceve ck-genel-alt">
        <div class="ck-al"<?= $seboGizli ?>>
          <label for="ckAciklama">Açıklama</label>
          <input type="text" name="aciklama" id="ckAciklama" class="ck-girdi" value="<?= h($eVal('aciklama')) ?>" maxlength="200"<?= $disAttr ?>>
        </div>
        <div class="ck-satir-grid ck-sg-etiket"<?= $seboGizli ?>>
          <div class="ck-al">
            <label for="ckEfEtiket">e-Fatura Etiket</label>
            <input type="text" name="efatura_etiket" id="ckEfEtiket" class="ck-girdi" value="<?= h($eVal('efatura_etiket')) ?>" maxlength="160"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--dar">
            <label for="ckEfOnek" class="ck-etiket-link">e-Ftr Ön Ek</label>
            <input type="text" name="efatura_onek" id="ckEfOnek" class="ck-girdi" value="<?= h($eVal('efatura_onek')) ?>" maxlength="10"<?= $disAttr ?>>
          </div>
        </div>
        <div class="ck-satir-grid ck-sg-etiket"<?= $seboGizli ?>>
          <div class="ck-al">
            <label for="ckEiEtiket">e-İrsaliye Etiket</label>
            <input type="text" name="eirsaliye_etiket" id="ckEiEtiket" class="ck-girdi" value="<?= h($eVal('eirsaliye_etiket')) ?>" maxlength="160"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--dar">
            <label for="ckEiOnek" class="ck-etiket-link">e-İrs Ön Ek</label>
            <input type="text" name="eirsaliye_onek" id="ckEiOnek" class="ck-girdi" value="<?= h($eVal('eirsaliye_onek')) ?>" maxlength="10"<?= $disAttr ?>>
          </div>
        </div>
        <div class="ck-satir-grid ck-sg-etiket">
          <div class="ck-al">
            <label for="ckEposta">e-Posta</label>
            <input type="email" name="eposta" id="ckEposta" class="ck-girdi" value="<?= h($eposta) ?>" maxlength="150"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--dar"<?= $seboGizli ?>>
            <label for="ckFaks">Faks</label>
            <input type="text" name="faks" id="ckFaks" class="ck-girdi" value="<?= h($eVal('faks')) ?>" maxlength="30"<?= $disAttr ?>>
          </div>
        </div>
        <div class="ck-satir-grid ck-sg-etiket"<?= $seboGizli ?>>
          <div class="ck-al">
            <label for="ckIlgili">İlgili / Kefili</label>
            <div class="ck-cift">
              <input type="text" name="ilgili" id="ckIlgili" class="ck-girdi" value="<?= h($eVal('ilgili')) ?>" maxlength="60" placeholder="İlgili"<?= $disAttr ?>>
              <input type="text" name="kefili" class="ck-girdi" value="<?= h($eVal('kefili')) ?>" maxlength="60" placeholder="Kefili" aria-label="Kefili"<?= $disAttr ?>>
            </div>
          </div>
          <div class="ck-al ck-al--dar">
            <button type="button" class="ck-link-btn" disabled title="Servis bağlı değil">GLN Sor</button>
            <input type="text" name="gln" class="ck-girdi" value="<?= h($eVal('gln')) ?>" maxlength="20" aria-label="GLN"<?= $disAttr ?>>
          </div>
        </div>
      </div>
    </section>

    <!-- 2. MÜŞTERİ (SEBO yeni screenshot 1 birebir düzen) -->
    <section class="ck-tab-panel" data-ck-panel="musteri"<?= $sekme === 'musteri' ? '' : ' hidden' ?>>
      <div class="ck-iki-kolon">
        <div class="ck-sol-blok">
          <div class="ck-kutu-cerceve">
            <div class="ck-blok-baslik">Oranlar</div>
            <div class="ck-al ck-al--oran">
              <label for="ckMIsk">İskonto %</label>
              <input type="text" name="iskonto_orani" id="ckMIsk" data-ck-es="iskonto_orani" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['iskonto_orani'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
            </div>
            <div class="ck-al ck-al--oran">
              <label for="ckMKes">Kesinti %</label>
              <input type="text" name="kesinti_orani" id="ckMKes" data-ck-es="kesinti_orani" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['kesinti_orani'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
            </div>
            <div class="ck-al ck-al--oran">
              <label for="ckMKar">Kar Oranı %</label>
              <input type="text" name="kar_orani" id="ckMKar" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['kar_orani'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
            </div>
          </div>
          <div class="ck-kutu-cerceve">
            <div class="ck-blok-baslik ck-etiket-link">Risk Limiti</div>
            <input type="text" name="sebo_risk_limiti" id="ckRisk" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr_esnek($ek['sebo_risk_limiti'] ?? null, 2, 4)) ?>" inputmode="decimal" aria-label="Risk Limiti"<?= $disAttr ?>>
            <?php if ($krediLim !== null && (float)$krediLim['risk_limiti'] > 0): ?>
            <div class="ck-mini-not">ERP limiti: <?= h(number_format((float)$krediLim['risk_limiti'], 2, ',', '.') . ' ' . (string)$krediLim['para_birimi']) ?></div>
            <?php endif; ?>
          </div>
        </div>
        <div class="ck-sag-blok ck-kutu-cerceve">
          <div class="ck-satir-grid ck-sg-2">
            <div class="ck-al">
              <label for="ckMVergi">Vergi Tipi</label>
              <select name="vergi_tipi" id="ckMVergi" data-ck-es="vergi_tipi" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_vergi_tipleri_musteri(), $ek['vergi_tipi'] ?? null) ?></select>
            </div>
            <label class="ck-chk ck-chk--sag"><span>Rüsum Kesintisi Yok</span><input type="checkbox" name="rusum_kesintisi_yok" value="1"<?= $chk('rusum_kesintisi_yok') . $disAttr ?>></label>
          </div>
          <div class="ck-satir-grid ck-sg-2">
            <div class="ck-al">
              <label for="ckMVade">Vade</label>
              <input type="text" name="vade_gun" id="ckMVade" data-ck-es="vade_gun" class="ck-girdi ck-sayi" value="<?= h($vadeGun) ?>" inputmode="numeric"<?= $disAttr ?>>
            </div>
            <div class="ck-al">
              <label for="ckStokYasi">Stok Yaşı</label>
              <input type="text" name="hks_stok_yasi" id="ckStokYasi" class="ck-girdi ck-sayi" value="<?= h($eInt('hks_stok_yasi')) ?>" inputmode="numeric"<?= $disAttr ?>>
            </div>
          </div>
          <div class="ck-al">
            <label for="ckTedKod">Tedarikçi Kodu</label>
            <input type="text" name="tedarikci_kodu" id="ckTedKod" class="ck-girdi" value="<?= h($eVal('tedarikci_kodu')) ?>" maxlength="40"<?= $disAttr ?>>
          </div>
          <div class="ck-al">
            <label for="ckPlasiyer">Plasiyer</label>
            <input type="text" name="plasiyer_adi" id="ckPlasiyer" class="ck-girdi" value="<?= h($eVal('plasiyer_adi')) ?>" maxlength="80"<?= $disAttr ?>>
          </div>
          <div class="ck-al">
            <label for="ckEProfil">e-Profil</label>
            <select name="e_profil" id="ckEProfil" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_eprofil_listesi(), $ek['e_profil'] ?? null) ?></select>
          </div>
          <div class="ck-al">
            <label for="ckEBelge">e Belge Tip Kodu</label>
            <select name="e_belge_tipi" id="ckEBelge" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_ebelge_tip_listesi(), $ek['e_belge_tipi'] ?? null) ?></select>
          </div>
          <div class="ck-al">
            <label for="ckKamuVkn" class="ck-etiket-link">Kamu Harcama VKN</label>
            <input type="text" name="kamu_harcama_vkn" id="ckKamuVkn" class="ck-girdi" value="<?= h($eVal('kamu_harcama_vkn')) ?>" maxlength="15" inputmode="numeric"<?= $disAttr ?>>
          </div>
        </div>
      </div>
    </section>

    <!-- 3. H.K.S. BİLDİRİM (mevcut salt okunur HKS gönderimleri korunur) -->
    <section class="ck-tab-panel" data-ck-panel="hks" id="ckPanelHks"<?= $sekme === 'hks' ? '' : ' hidden' ?>>
      <?= $hksHtml !== '' ? $hksHtml : '<p class="ck-bos-not">H.K.S. Bildirim geçmişi kayıtlı carilerde görüntülenir.</p>' ?>
    </section>

    <!-- 4. ÜRETİCİ (SEBO image_3.png / image_4.png birebir düzen) -->
    <section class="ck-tab-panel" data-ck-panel="uretici"<?= $sekme === 'uretici' ? '' : ' hidden' ?>>
      <div class="ck-iki-kolon">
        <div class="ck-sol-blok ck-kutu-cerceve">
          <div class="ck-blok-baslik">Oranlar</div>
          <div class="ck-al ck-al--oran">
            <label for="ckUKom">Komisyon %</label>
            <input type="text" name="komisyon_orani" id="ckUKom" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['komisyon_orani'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--oran">
            <label for="ckUFisKom">Fiş Komisyon %</label>
            <input type="text" name="fis_komisyon_orani" id="ckUFisKom" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['fis_komisyon_orani'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--oran">
            <label for="ckUKes">Kesinti %</label>
            <input type="text" id="ckUKes" data-ck-es="kesinti_orani" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['kesinti_orani'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--oran">
            <label for="ckUIsk">İskonto %</label>
            <input type="text" id="ckUIsk" data-ck-es="iskonto_orani" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['iskonto_orani'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--oran">
            <label for="ckUDK1">Diğer Kes.1 %</label>
            <input type="text" name="diger_kesinti1" id="ckUDK1" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['diger_kesinti1'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
          </div>
          <div class="ck-al ck-al--oran">
            <label for="ckUDK2">Diğer Kes.2 %</label>
            <input type="text" name="diger_kesinti2" id="ckUDK2" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($ek['diger_kesinti2'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>>
          </div>
          <label class="ck-chk ck-chk--stopaj"><span>Stopaj Kesintisi Yok</span><input type="checkbox" name="stopaj_kesintisi_yok" value="1"<?= $chk('stopaj_kesintisi_yok') . $disAttr ?>></label>
        </div>

        <div class="ck-sag-blok">
          <div class="ck-kutu-cerceve">
            <div class="ck-satir-grid ck-sg-2">
              <div class="ck-al">
                <label for="ckUVergi">Vergi Tipi</label>
                <select id="ckUVergi" data-ck-es="vergi_tipi" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_vergi_tipleri_uretici(), $ek['vergi_tipi'] ?? null) ?></select>
              </div>
              <div class="ck-al">
                <label for="ckSatisTipi">Satış Tipi</label>
                <select name="satis_tipi" id="ckSatisTipi" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_satis_tipleri(), $ek['satis_tipi'] ?? null) ?></select>
              </div>
            </div>
            <div class="ck-satir-grid ck-sg-2">
              <div class="ck-al">
                <label for="ckUVade">Vade</label>
                <input type="text" id="ckUVade" data-ck-es="vade_gun" class="ck-girdi ck-sayi" value="<?= h($vadeGun) ?>" inputmode="numeric"<?= $disAttr ?>>
              </div>
              <label class="ck-chk ck-chk--sag"><span>Bağkur Kesintisi Var</span><input type="checkbox" name="bagkur_kesintisi_var" value="1"<?= $chk('bagkur_kesintisi_var') . $disAttr ?>></label>
            </div>
            <div class="ck-satir-grid ck-sg-2">
              <div class="ck-al">
                <label for="ckBelgeSekli">Belge Şekli</label>
                <select name="belge_sekli" id="ckBelgeSekli" class="ck-girdi"<?= $disAttr ?>><?= ckp_opt(cari_sebo_belge_sekilleri(), $ek['belge_sekli'] ?? null) ?></select>
              </div>
              <div class="ck-bahce-btn-sar">
                <button type="button" class="btn btn-sm ck-bahce-ac" data-ck-bahce-ac>
                  Bahçe / Sera Tanımları (<span id="ckBahceSay"><?= count($bahceler) ?></span>)
                </button>
              </div>
            </div>
          </div>

          <div class="ck-kutu-cerceve">
            <div class="ck-blok-baslik">Hissedar Üretici</div>
            <div class="ck-al">
              <label for="ckHissedar">Ünvanı</label>
              <select name="hissedar_cari_id" id="ckHissedar" class="ck-girdi"<?= $disAttr ?>><?= $hissOpt ?></select>
            </div>
            <div class="ck-al">
              <label for="ckHissePay">Oran</label>
              <div class="ck-cift ck-oran-cift">
                <input type="text" name="hisse_pay" id="ckHissePay" class="ck-girdi ck-sayi" value="<?= h($eInt('hisse_pay')) ?>" inputmode="numeric" aria-label="Hissedar Oran 1"<?= $disAttr ?>>
                <input type="text" name="hisse_payda" class="ck-girdi ck-sayi" value="<?= h($eInt('hisse_payda')) ?>" inputmode="numeric" aria-label="Hissedar Oran 2"<?= $disAttr ?>>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Bahçe / Sera Tanımları tam genişlik tablosu (sütunlar kesilmeden görünür) -->
      <div class="ck-kutu-cerceve ck-bahce-panel" id="ckBahcePanel"<?= count($bahceler) > 0 ? '' : ' hidden' ?>>
        <div class="ck-bahce-bas">
          <strong>Bahçe / Sera Tanımları</strong>
          <?php if ($canSave): ?><button type="button" class="btn btn-sm" data-ck-bahce-ekle>＋ Bahçe / Sera Ekle</button><?php endif; ?>
        </div>
        <div class="ck-bahce-sar">
          <table class="ck-bahce-tablo" id="ckBahceTablo">
            <colgroup>
              <col class="ck-bs-col-adi"><col class="ck-bs-col-ack"><col class="ck-bs-col-adet">
              <col class="ck-bs-col-kilo"><col class="ck-bs-col-fiy"><col class="ck-bs-col-tut">
              <col class="ck-bs-col-tar"><col class="ck-bs-col-sil">
            </colgroup>
            <thead><tr><th>Adı</th><th>Açıklama</th><th>Adet</th><th>Kilo</th><th>Fiyat</th><th>Tutar</th><th>Tarih</th><th></th></tr></thead>
            <tbody id="ckBahceGovde">
              <?php foreach ($bahceler as $bs): ?>
              <tr>
                <td><input type="hidden" name="bs_sebo_ref[]" value="<?= h((string)($bs['sebo_ref'] ?? '')) ?>"><input type="text" name="bs_adi[]" class="ck-girdi" value="<?= h((string)$bs['adi']) ?>" title="<?= h((string)$bs['adi']) ?>"<?= $disAttr ?>></td>
                <td><input type="text" name="bs_aciklama[]" class="ck-girdi" value="<?= h((string)($bs['aciklama'] ?? '')) ?>" title="<?= h((string)($bs['aciklama'] ?? '')) ?>"<?= $disAttr ?>></td>
                <td><input type="text" name="bs_adet[]" class="ck-girdi ck-sayi" value="<?= h($bs['adet'] !== null ? (string)(int)$bs['adet'] : '') ?>" inputmode="numeric"<?= $disAttr ?>></td>
                <td><input type="text" name="bs_kilo[]" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr($bs['kilo'] ?? null, 2)) ?>" inputmode="decimal"<?= $disAttr ?>></td>
                <td><input type="text" name="bs_fiyat[]" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr_esnek($bs['fiyat'] ?? null, 2, 4)) ?>" inputmode="decimal"<?= $disAttr ?>></td>
                <td><input type="text" name="bs_tutar[]" class="ck-girdi ck-sayi" value="<?= h(ckp_dec_tr_esnek($bs['tutar'] ?? null, 2, 4)) ?>" inputmode="decimal"<?= $disAttr ?>></td>
                <td><input type="date" name="bs_tarih[]" class="ck-girdi" value="<?= h((string)($bs['tarih'] ?? '')) ?>"<?= $disAttr ?>></td>
                <td><?php if ($canSave): ?><button type="button" class="ck-satir-sil" data-ck-bahce-sil title="Satırı sil">✕</button><?php endif; ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- 5. UYARI VE NOTLAR (SEBO yeni screenshot 2 birebir düzen) -->
    <section class="ck-tab-panel" data-ck-panel="uyari"<?= $sekme === 'uyari' ? '' : ' hidden' ?>>
      <div class="ck-al"<?= $seboGizli ?>>
        <label for="ckUyari" class="ck-etiket-link">Uyarı</label>
        <input type="text" name="uyari" id="ckUyari" class="ck-girdi" value="<?= h($eVal('uyari')) ?>" maxlength="120"<?= $disAttr ?>>
      </div>
      <div class="ck-notlar-sar">
        <label for="ckNotlar" class="ck-notlar-baslik">N o t l a r</label>
        <textarea name="notlar" id="ckNotlar" class="ck-girdi ck-notlar-alan" rows="8" maxlength="5000"<?= $disAttr ?>><?= h($notlar) ?></textarea>
      </div>
    </section>

    <!-- 6. ÖZEL GRUPLAR (SEBO yeni screenshot 3 birebir düzen) -->
    <section class="ck-tab-panel" data-ck-panel="ozel"<?= $sekme === 'ozel' ? '' : ' hidden' ?>>
      <div class="ck-og-ust">
        <button type="button" class="ck-link-btn" data-ck-og-tanim-ac>Özel Grup Tanımları</button>
        <div class="ck-og-ekle" id="ckOgEkleKutu" hidden>
          <input type="text" id="ckOgYeniAd" class="ck-girdi" placeholder="Yeni özel grup adı…" maxlength="100">
          <button type="button" class="btn btn-sm btn-primary" data-ck-og-ekle-kaydet>Ekle</button>
        </div>
      </div>
      <div class="ck-og-grid">
        <div class="ck-og-kutu">
          <div class="ck-og-baslik">Özel Grup 1</div>
          <div class="ck-og-liste" data-ck-og-liste="1">
            <?php foreach ($ogTumu as $ogAd): $sel = in_array($ogAd, $og1Sec, true); ?>
            <label class="ck-og-satir"><input type="checkbox" value="<?= h($ogAd) ?>"<?= ($sel ? ' checked' : '') . $disAttr ?>><span><?= h($ogAd) ?></span></label>
            <?php endforeach; ?>
            <?php if (!$ogTumu): ?><p class="ck-bos-not">Tanımlı özel grup yok.</p><?php endif; ?>
          </div>
          <textarea name="ozel_grup1" id="ckOg1Val" hidden><?= h(implode("\n", $og1Sec)) ?></textarea>
        </div>
        <div class="ck-og-kutu">
          <div class="ck-og-baslik">Özel Grup 2</div>
          <div class="ck-og-liste" data-ck-og-liste="2">
            <?php foreach ($ogTumu as $ogAd): $sel = in_array($ogAd, $og2Sec, true); ?>
            <label class="ck-og-satir"><input type="checkbox" value="<?= h($ogAd) ?>"<?= ($sel ? ' checked' : '') . $disAttr ?>><span><?= h($ogAd) ?></span></label>
            <?php endforeach; ?>
            <?php if (!$ogTumu): ?><p class="ck-bos-not">Tanımlı özel grup yok.</p><?php endif; ?>
          </div>
          <textarea name="ozel_grup2" id="ckOg2Val" hidden><?= h(implode("\n", $og2Sec)) ?></textarea>
        </div>
      </div>
    </section>

    <!-- 7. İHRACAT/İTHALAT (SEBO image_5.png birebir düzen) -->
    <section class="ck-tab-panel" data-ck-panel="ihracat"<?= $sekme === 'ihracat' ? '' : ' hidden' ?>>
      <div class="ck-ihr-panel">
        <div class="ck-al ck-al--ihr">
          <label for="ckUlke" class="ck-etiket-link">Ülke / Country</label>
          <input type="text" name="ulke" id="ckUlke" class="ck-girdi" value="<?= h($ulke) ?>" maxlength="60"<?= $disAttr ?>>
        </div>
        <div class="ck-al ck-al--ihr"<?= $seboGizli ?>>
          <label for="ckVatId" class="ck-etiket-link">Vergi No / Vat-Id</label>
          <input type="text" name="ihr_vat_id" id="ckVatId" class="ck-girdi" value="<?= h($eVal('ihr_vat_id')) ?>" maxlength="50"<?= $disAttr ?>>
        </div>
        <div class="ck-al ck-al--ihr"<?= $seboGizli ?>>
          <label for="ckIhrSehir" class="ck-etiket-link">Şehir / City</label>
          <input type="text" name="ihr_sehir" id="ckIhrSehir" class="ck-girdi" value="<?= h($eVal('ihr_sehir')) ?>" maxlength="60"<?= $disAttr ?>>
        </div>
        <div class="ck-al ck-al--ihr"<?= $seboGizli ?>>
          <label for="ckIhrIlce" class="ck-etiket-link">İlçe / Subdivision</label>
          <input type="text" name="ihr_ilce" id="ckIhrIlce" class="ck-girdi" value="<?= h($eVal('ihr_ilce')) ?>" maxlength="60"<?= $disAttr ?>>
        </div>
        <div class="ck-al ck-al--ihr"<?= $seboGizli ?>>
          <label for="ckIhrPb" class="ck-etiket-link">Para Birimi / Currency Code</label>
          <input type="text" name="ihr_para_birimi" id="ckIhrPb" class="ck-girdi ck-pb-kutu" value="<?= h($eVal('ihr_para_birimi')) ?>" maxlength="5" placeholder="USD / EUR"<?= $disAttr ?>>
        </div>
        <div class="ck-ihr-uyari">e-İhracat Fatura için yukarıdaki alanların tamamı doğru olarak belirtilmelidir.</div>
      </div>
    </section>

    <!-- 8. EK BİLGİLER (bizde olup SEBO'da olmayan HER ŞEY burada korunur) -->
    <section class="ck-tab-panel" data-ck-panel="ek"<?= $sekme === 'ek' ? '' : ' hidden' ?>>
      <div class="ck-kutu-cerceve ck-ek-grid">
        <div class="ck-al">
          <label for="ckYetkili">Yetkili</label>
          <input type="text" name="yetkili" id="ckYetkili" class="ck-girdi" value="<?= h($yetkili) ?>" maxlength="150"<?= $disAttr ?>>
        </div>
        <div class="ck-al">
          <label for="ckIban">IBAN</label>
          <div class="ck-iban-sar">
            <input type="text" name="iban" id="ckIban" class="ck-girdi" value="<?= h($iban) ?>" maxlength="40" placeholder="TR00 ..."<?= $disAttr ?>>
            <?php if ($iban !== ''): ?>
            <button type="button" class="btn btn-sm" data-kopyala="<?= h($iban) ?>">Kopyala</button>
            <?php endif; ?>
          </div>
        </div>
        <?php if ($ekSemaHazir): ?>
        <div class="ck-al">
          <label for="ckTcknEk">T.C. Kimlik No</label>
          <input type="text" name="tckn_ek" id="ckTcknEk" class="ck-girdi" value="<?= h($vno !== '' ? $tckn : '') ?>" maxlength="11" inputmode="numeric" placeholder="<?= ($vno === '' && $tckn !== '') ? 'Üst kutuda gösteriliyor' : 'İsteğe bağlı ek TCKN' ?>"<?= $disAttr ?>>
        </div>
        <div class="ck-al" data-ck-dogum-sar<?= $tip === 'mustahsil' ? '' : ' hidden' ?>>
          <label for="ckDogum">Doğum Tarihi</label>
          <input type="date" name="dogum_tarihi" id="ckDogum" class="ck-girdi" value="<?= h($dogum) ?>"<?= $disAttr ?>>
        </div>
        <?php endif; ?>
        <?php if ($logoKod !== []): ?>
        <div class="ck-al">
          <label>Logo Kodları</label>
          <div class="ck-salt-kutu"><?= h(implode(', ', $logoKod)) ?></div>
        </div>
        <?php endif; ?>
        <?php if ($edon !== null): ?>
        <div class="ck-al ck-span-full">
          <label>e-Dönüşüm (Kayıtlı)</label>
          <div class="ck-salt-kutu"><?= h(cari_edonusum_metni($edon)) ?></div>
        </div>
        <?php endif; ?>
        <?php if ($krediLim !== null): ?>
        <div class="ck-al ck-span-full">
          <label>ERP Kredi / Risk Limiti</label>
          <div class="ck-salt-kutu">
            <?= h(number_format((float)$krediLim['risk_limiti'], 2, ',', '.') . ' ' . (string)$krediLim['para_birimi']) ?>
            · Uyarı %<?= (int)$krediLim['uyari_yuzde'] ?>
            · Blokaj: <?= !empty($krediLim['blokaj_aktif']) ? 'Aktif' : 'Kapalı' ?>
          </div>
        </div>
        <?php endif; ?>
      </div>
    </section>
  </form>

  <?php if ($kart !== null): ?>
  <!-- Bakiyeler, Hızlı İşlemler ve Ekstre (iç içe <form> olmaması için kart formunun dışında; Ek Bilgiler sekmesinde açılır) -->
  <div class="ck-ek-dis" id="ckPanelEkDis"<?= $sekme === 'ek' ? '' : ' hidden' ?>>
    <div class="ck-kutu-cerceve">
      <div class="ck-blok-baslik">Bakiyeler ve Hızlı İşlemler</div>
      <div class="cari-bakiyeler" role="group" aria-label="Para birimi başına bakiye"><?= $bakHtml ?></div>
      <div class="ck-islem-cubuk">
        <?php if ($canCreate): ?>
        <button type="button" class="btn btn-primary btn-sm" data-cr-modal="hareket" data-tur="tahsilat" data-cari="<?= $id ?>"<?= $pasif ? ' disabled' : '' ?>>Tahsilat</button>
        <button type="button" class="btn btn-sm" data-cr-modal="hareket" data-tur="odeme" data-cari="<?= $id ?>"<?= $pasif ? ' disabled' : '' ?>>Ödeme</button>
        <button type="button" class="btn btn-sm" data-cr-modal="hareket" data-tur="borc_dekont" data-cari="<?= $id ?>"<?= $pasif ? ' disabled' : '' ?>>Borç Dekontu</button>
        <button type="button" class="btn btn-sm" data-cr-modal="hareket" data-tur="alacak_dekont" data-cari="<?= $id ?>"<?= $pasif ? ' disabled' : '' ?>>Alacak Dekontu</button>
        <button type="button" class="btn btn-sm" data-cr-modal="hareket" data-tur="virman" data-cari="<?= $id ?>"<?= $pasif ? ' disabled' : '' ?>>Virman</button>
        <button type="button" class="btn btn-sm" data-cr-modal="hareket" data-tur="acilis" data-cari="<?= $id ?>"<?= $pasif ? ' disabled' : '' ?>>Açılış / Devir</button>
        <?php endif; ?>
        <a class="btn btn-sm" href="cari_ekstre.php?id=<?= $id ?>&amp;bicim=yazdir" target="_blank" rel="noopener">Ekstre Yazdır</a>
        <?php if ($canXlsx): ?><a class="btn btn-sm" href="cari_ekstre.php?id=<?= $id ?>&amp;bicim=xlsx">Excel</a><?php endif; ?>
      </div>
    </div>

    <div class="ck-kutu-cerceve ck-ekstre-kutu">
      <div class="ck-blok-baslik">Ekstre</div>
      <?= $ekstreHtml ?>
    </div>
  </div>
  <?php endif; ?>
  </div><!-- /.ck-detay-ic -->

  <!-- Pencere Alt Düğmeler + SEBO Durum Çubuğu (en altta sabit, hiçbir ekranda kesilmez) -->
  <div class="ck-detay-alt">
    <div class="ck-pencere-alt-dugme">
      <?php if ($kart !== null && $canDel): ?>
      <button type="button" class="btn btn-danger btn-sm ck-sol-sil" data-ck-kart-sil="<?= $id ?>">F3 - Sil</button>
      <?php endif; ?>
      <button type="submit" form="ckKartForm" class="btn btn-primary" data-ck-kaydet<?= $disAttr ?>>F9 - Kaydet</button>
      <button type="button" class="btn" data-pencere="kapat">Esc - Kapat</button>
    </div>

    <div class="ck-durum-cubuk">
      <span class="ck-durum-unlem">!</span>
      <span class="ck-durum-kim">
        <?= $sonKulMetin !== '' ? '(' . h($sonKulMetin) . ') ' : '' ?><?= h($sonZamMetin) ?> <?= h($sonIslemMetin) ?>
      </span>
      <span class="ck-durum-sube"><?= h($subeMetin) ?></span>
    </div>
  </div>
</div>
<?php
    return (string)ob_get_clean();
}
