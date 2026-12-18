<?php
// =========================================================
// isci_takip_ekle.php — 2. İşçi Ekle, Düzenle ve Toplu Ekle
//
// Yeni işçi kartı oluşturur (create), ?id=N ile mevcut
// işçinin bilgilerini günceller (edit), ?sablon=1 ile toplu
// yükleme Excel şablonunu indirir ve toplu (Excel / Tablo)
// işçi eklemeyi + İşçi Tipi yönetim modalını sunar.
// =========================================================
declare(strict_types=1);

if (!function_exists('db')) {
    require_once __DIR__ . '/config/db.php';
}
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/config/isci_takip_core.php';

$auth_user = require_isci_takip('read');

$id = max(0, (int)($_GET['id'] ?? 0));
$duzenleModu = $id > 0;
if ($duzenleModu && !isci_takip_can('edit')) {
    forbidden('İşçi bilgilerini düzenlemek için Düzenle yetkiniz yok.');
}
if (!$duzenleModu && !isci_takip_can('create')) {
    forbidden('Yeni işçi eklemek için Oluştur (Ekle) yetkiniz yok.');
}

$pdo = db();
$hazir = isci_takip_sayfa_hazir_mi($pdo);
$istekCavus = isset($_GET['cavus_uid']) && ctype_digit((string)$_GET['cavus_uid'])
    ? (int)$_GET['cavus_uid']
    : null;
$ownerBilgi = $hazir
    ? isci_takip_owner_coz($pdo, $istekCavus)
    : ['owner_uid' => 0, 'owner_ad' => '', 'tum_yetki' => false, 'cavuslar' => []];
$ownerUid = (int)$ownerBilgi['owner_uid'];

$medeniListe = it_medeni_durumlar();
$egitimListe = it_egitim_durumlari();

// ── A. Toplu Excel Şablonu İndir (?sablon=1) ─────────────────────────────
if (isset($_GET['sablon']) && (string)$_GET['sablon'] === '1') {
    if (!isci_takip_can('create')) {
        forbidden('Şablon indirmek için Oluştur (Ekle) yetkiniz yok.');
    }
    if (!$hazir) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'İşçi Takip tabloları henüz kurulmamış.';
        exit;
    }

    if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
        $autoload = __DIR__ . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Excel kütüphanesi bulunamadı.';
            exit;
        }
        require_once $autoload;
    }

    $aktifTipAdlari = [];
    if ($ownerUid > 0) {
        foreach (it_isci_tipi_listele($pdo, $ownerUid, true) as $t) {
            $aktifTipAdlari[] = (string)$t['ad'];
        }
    }

    $ss = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $ss->getProperties()
        ->setCreator('İşçi Takip')
        ->setTitle('İşçi Takip Toplu Yükleme Şablonu');

    $metinTip = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
    $textFmt = \PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT;

    // Sayfa 1: İŞÇİLER
    $ws1 = $ss->getActiveSheet();
    $ws1->setTitle('İŞÇİLER');
    $basliklar = [
        'YABANCI',
        'TC / PASAPORT NO',
        'AD SOYAD',
        'TELEFON',
        'İŞÇİ TİPİ',
        'MEDENİ DURUM',
        'EĞİTİM DURUMU',
        'AÇIKLAMA',
    ];
    $sutunGenislik = [14, 22, 28, 18, 20, 18, 20, 30];

    foreach ($basliklar as $idx => $baslik) {
        $harf = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
        $ws1->setCellValueExplicit($harf . '1', $baslik, $metinTip);
        $ws1->getColumnDimension($harf)->setWidth($sutunGenislik[$idx]);
    }

    $stBas1 = $ws1->getStyle('A1:H1');
    $stBas1->getFont()->setBold(true);
    $stBas1->getFill()
        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
        ->getStartColor()->setARGB('FFE8EEF4');
    $stBas1->getAlignment()
        ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER)
        ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
    $stBas1->getBorders()->getAllBorders()
        ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)
        ->getColor()->setARGB('FFB8C4CF');
    $ws1->getRowDimension(1)->setRowHeight(26);
    $ws1->freezePane('A2');

    // Tüm veri hücreleri metin biçiminde (11 haneli TC ve başındaki 0 telefon bozulmasın)
    $ws1->getStyle('A1:H205')->getNumberFormat()->setFormatCode($textFmt);

    // Veri doğrulama açılır listeleri
    $dvYab = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation();
    $dvYab->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST)
        ->setAllowBlank(true)
        ->setShowDropDown(true)
        ->setShowInputMessage(true)
        ->setPromptTitle('Yabancı (E/H)')
        ->setPrompt('Yabancı uyruklu işçi için E, T.C. vatandaşı için H yazın (boş bırakılırsa H).')
        ->setShowErrorMessage(false)
        ->setFormula1('"H,E"');
    $ws1->setDataValidation('A2:A205', $dvYab);

    if ($aktifTipAdlari !== []) {
        $sonTipSatir = 1 + count($aktifTipAdlari);
        $dvTip = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation();
        $dvTip->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(false)
            ->setFormula1("='SEÇENEKLER'!\$A\$2:\$A\${$sonTipSatir}");
        $ws1->setDataValidation('E2:E205', $dvTip);
    }

    $dvMed = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation();
    $dvMed->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST)
        ->setAllowBlank(true)
        ->setShowDropDown(true)
        ->setShowErrorMessage(false)
        ->setFormula1('"' . implode(',', $medeniListe) . '"');
    $ws1->setDataValidation('F2:F205', $dvMed);

    $dvEg = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation();
    $dvEg->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST)
        ->setAllowBlank(true)
        ->setShowDropDown(true)
        ->setShowErrorMessage(false)
        ->setFormula1('"' . implode(',', $egitimListe) . '"');
    $ws1->setDataValidation('G2:G205', $dvEg);

    // Sayfa 2: SEÇENEKLER
    $ws2 = $ss->createSheet();
    $ws2->setTitle('SEÇENEKLER');
    $ws2->setCellValueExplicit('A1', 'İŞÇİ TİPLERİ', $metinTip);
    $ws2->setCellValueExplicit('B1', 'MEDENİ DURUM', $metinTip);
    $ws2->setCellValueExplicit('C1', 'EĞİTİM DURUMU', $metinTip);
    $ws2->setCellValueExplicit('D1', 'YABANCI (E/H)', $metinTip);

    $stBas2 = $ws2->getStyle('A1:D1');
    $stBas2->getFont()->setBold(true);
    $stBas2->getFill()
        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
        ->getStartColor()->setARGB('FFE8EEF4');
    $ws2->getRowDimension(1)->setRowHeight(24);

    foreach ($aktifTipAdlari as $i => $tipAd) {
        $ws2->setCellValueExplicit('A' . ($i + 2), $tipAd, $metinTip);
    }
    foreach ($medeniListe as $i => $mAd) {
        $ws2->setCellValueExplicit('B' . ($i + 2), $mAd, $metinTip);
    }
    foreach ($egitimListe as $i => $eAd) {
        $ws2->setCellValueExplicit('C' . ($i + 2), $eAd, $metinTip);
    }
    $ws2->setCellValueExplicit('D2', 'H (T.C. VATANDAŞI)', $metinTip);
    $ws2->setCellValueExplicit('D3', 'E (YABANCI UYRUKLU)', $metinTip);

    $ws2->getColumnDimension('A')->setWidth(24);
    $ws2->getColumnDimension('B')->setWidth(18);
    $ws2->getColumnDimension('C')->setWidth(22);
    $ws2->getColumnDimension('D')->setWidth(24);

    $ss->setActiveSheetIndex(0);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_write_close();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="isci_takip_sablon.xlsx"');
    header('Cache-Control: max-age=0, no-cache');
    try {
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($ss, 'Xlsx')->save('php://output');
    } catch (Throwable $e) {
        error_log('[isci_takip_ekle:sablon] ' . $e->getMessage());
    }
    $ss->disconnectWorksheets();
    exit;
}

$base = base_url();
$sayfaBaslik = $duzenleModu ? 'İşçi Kartı Düzenle' : 'İşçi Ekle';
render_header($sayfaBaslik . ' · İşçi Takip');
echo '<link rel="stylesheet" href="' . h($base) . 'assets/isci_takip.css?v=' . (int)@filemtime(__DIR__ . '/assets/isci_takip.css') . '">';
render_flash();

if (!$hazir) {
    isci_takip_kurulum_uyari_ciz();
    render_footer();
    exit;
}

isci_takip_ust_bar('ekle', $sayfaBaslik, $ownerBilgi, $duzenleModu ? 'Kayıtlı işçi kartını güncelleyin' : 'Tekli form, Excel veya tablo üzerinden yeni işçi ekleyin');

$isci = null;
if ($duzenleModu) {
    $isci = it_isci_getir($pdo, $ownerUid, $id);
    if ($isci === null) {
        echo '<div class="it-kok">';
        echo '<div class="it-uyari-kutu it-uyari-kutu--hata"><strong>İşçi bulunamadı.</strong> Seçili çavuşa ait böyle bir işçi kaydı yok.</div>';
        echo '<p class="it-arac-eylem">';
        echo '<a href="isci_takip_liste.php" class="btn btn-primary">← İşçi Listesine Dön</a>';
        if (isci_takip_can('create')) {
            echo '<a href="isci_takip_ekle.php" class="btn btn-ghost">+ Yeni İşçi Ekle</a>';
        }
        echo '</p>';
        echo '</div>';
        render_footer();
        exit;
    }
}

$tumTipler = $ownerUid > 0 ? it_isci_tipi_listele($pdo, $ownerUid, false) : [];
$aktifTipler = array_values(array_filter(
    $tumTipler,
    static fn(array $t): bool => (int)$t['aktif'] === 1
));

$valYabanci = (int)($isci['yabanci'] ?? 0) === 1 ? 1 : 0;
$valTc = (string)($isci['tc'] ?? '');
$valPasaport = (string)($isci['pasaport_no'] ?? '');
$valKimlik = $valYabanci === 1 ? $valPasaport : $valTc;
$valTipId = $isci !== null && $isci['isci_tipi_id'] !== null ? (int)$isci['isci_tipi_id'] : 0;
$valIsim = (string)($isci['ad_soyad'] ?? '');
$valTel = (string)($isci['telefon'] ?? '');
$valMedeni = (string)($isci['medeni_durum'] ?? '');
$valEgitim = (string)($isci['egitim_durum'] ?? '');
$valAciklama = (string)($isci['aciklama'] ?? '');
$valAktif = $isci !== null ? (int)$isci['aktif'] : 1;

$seciliPasifTip = null;
if ($valTipId > 0) {
    $aktifSet = [];
    foreach ($aktifTipler as $at) {
        $aktifSet[(int)$at['id']] = true;
    }
    if (!isset($aktifSet[$valTipId])) {
        foreach ($tumTipler as $tt) {
            if ((int)$tt['id'] === $valTipId) {
                $seciliPasifTip = $tt;
                break;
            }
        }
    }
}

$cavusSorgu = !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('cavus_uid=' . $ownerUid) : '';
$geriUrl = $duzenleModu ? ('isci_takip_ekle.php?id=' . $id) : 'isci_takip_ekle.php';
if ($cavusSorgu !== '') {
    $geriUrl .= (str_contains($geriUrl, '?') ? '&' : '?') . $cavusSorgu;
}
$listeUrl = 'isci_takip_liste.php' . ($cavusSorgu !== '' ? ('?' . $cavusSorgu) : '');
$yeniUrl = 'isci_takip_ekle.php' . ($cavusSorgu !== '' ? ('?' . $cavusSorgu) : '');
$cariUrl = 'isci_takip_cari.php?isci_id=' . $id . ($cavusSorgu !== '' ? ('&' . $cavusSorgu) : '');
$sablonUrl = 'isci_takip_ekle.php?sablon=1' . ($cavusSorgu !== '' ? ('&' . $cavusSorgu) : '');

$canCreate = isci_takip_can('create');
$canEdit = isci_takip_can('edit');
$canDelete = isci_takip_can('delete');
$tipYonetimAcik = $canCreate || $canEdit || $canDelete;
?>

<div class="it-kok" data-it-cavus-uid="<?= $ownerUid ?>">
    <div class="it-arac-bar">
        <div class="it-arac-eylem">
            <a href="<?= h($listeUrl) ?>" class="btn btn-sm btn-ghost">← İşçi Listesine Dön</a>
            <?php if ($duzenleModu && $canCreate): ?>
            <a href="<?= h($yeniUrl) ?>" class="btn btn-sm btn-ghost">+ Yeni İşçi Ekle</a>
            <?php endif; ?>
            <?php if ($duzenleModu): ?>
            <a href="<?= h($cariUrl) ?>" class="btn btn-sm btn-ghost">Cari Döküm</a>
            <?php endif; ?>
        </div>
        <span class="muted"><span class="it-zorunlu">*</span> Zorunlu alan</span>
    </div>

    <div class="card">
        <div class="it-kart-baslik">
            <h2><?= $duzenleModu ? ('İşçi Kartı #' . $id) : 'Yeni İşçi Bilgileri' ?></h2>
            <?php if ($duzenleModu): ?>
            <span class="it-rozet <?= $valAktif === 1 ? 'it-rozet-aktif' : 'it-rozet-pasif' ?>"><?= $valAktif === 1 ? 'Aktif' : 'Pasif' ?></span>
            <?php endif; ?>
        </div>

        <form method="post" action="isci_takip_kaydet.php" id="itIsciForm">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="isci_kaydet">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="geri" value="<?= h($geriUrl) ?>">
            <?php if (!empty($ownerBilgi['tum_yetki'])): ?>
            <input type="hidden" name="cavus_uid" value="<?= $ownerUid ?>">
            <?php endif; ?>

            <div class="it-form-grid">
                <div class="it-alan">
                    <div class="it-kimlik-ust">
                        <label for="itIsciTc" id="itKimlikEtiket">
                            <?php if ($valYabanci === 1): ?>
                            Pasaport No <span class="muted">(İsteğe Bağlı)</span>
                            <?php else: ?>
                            TC Kimlik No <span class="it-zorunlu" aria-hidden="true">*</span>
                            <?php endif; ?>
                        </label>
                        <label class="it-yabanci-sec" for="itIsciYabanci">
                            <input type="checkbox"
                                   id="itIsciYabanci"
                                   name="yabanci"
                                   value="1"<?= $valYabanci === 1 ? ' checked' : '' ?>>
                            <span>Yabancı</span>
                        </label>
                    </div>
                    <input type="text"
                           id="itIsciTc"
                           name="tc"
                           value="<?= h($valKimlik) ?>"
                           <?= $valYabanci === 1 ? 'maxlength="40" inputmode="text" data-buyuk-harf="ascii" placeholder="Pasaport no (isteğe bağlı)"' : 'required minlength="11" maxlength="11" pattern="[1-9][0-9]{10}" inputmode="numeric" data-buyuk-harf="hayir" placeholder="11 haneli TC Kimlik No"' ?>
                           autocomplete="off">
                    <span class="it-alan-yardim" id="itKimlikYardim">
                        <?= $valYabanci === 1
                            ? 'Yabancı uyruklu işçi için pasaport no isteğe bağlıdır (4–40 harf/rakam).'
                            : '0 ile başlamayan 11 haneli geçerli TC Kimlik Numarası.' ?>
                    </span>
                </div>

                <div class="it-alan">
                    <label for="itIsciTipiSec">İşçi Tipi <span class="muted">(İsteğe bağlı)</span></label>
                    <div class="it-tip-satir">
                        <select id="itIsciTipiSec" name="isci_tipi_id" data-it-tip-select data-it-pasif-koru="1">
                            <option value="">— Seçilmedi —</option>
                            <?php foreach ($aktifTipler as $t): ?>
                            <option value="<?= (int)$t['id'] ?>"<?= $valTipId === (int)$t['id'] ? ' selected' : '' ?>><?= h((string)$t['ad']) ?></option>
                            <?php endforeach; ?>
                            <?php if ($seciliPasifTip !== null): ?>
                            <option value="<?= (int)$seciliPasifTip['id'] ?>" selected><?= h((string)$seciliPasifTip['ad']) ?> (Pasif)</option>
                            <?php endif; ?>
                        </select>
                        <?php if ($tipYonetimAcik): ?>
                        <button type="button" class="btn btn-sm" id="itTipAyarAcBtn" data-it-tip-ayar-ac>⚙ İşçi Tipleri</button>
                        <?php endif; ?>
                    </div>
                    <span class="it-alan-yardim">Ücret grubu ve toplu filtreleme için kullanılır.</span>
                </div>

                <div class="it-alan">
                    <label for="itIsciIsim">Ad Soyad <span class="it-zorunlu" aria-hidden="true">*</span></label>
                    <input type="text"
                           id="itIsciIsim"
                           name="ad_soyad"
                           value="<?= h($valIsim) ?>"
                           required
                           maxlength="150"
                           autocomplete="off"
                           placeholder="AD SOYAD">
                    <span class="it-alan-yardim">Otomatik Türkçe BÜYÜK HARF ile kaydedilir.</span>
                </div>

                <div class="it-alan">
                    <label for="itIsciTel">Telefon <span class="it-zorunlu" aria-hidden="true">*</span></label>
                    <input type="tel"
                           id="itIsciTel"
                           name="telefon"
                           value="<?= h($valTel) ?>"
                           required
                           inputmode="tel"
                           maxlength="20"
                           data-buyuk-harf="hayir"
                           autocomplete="off"
                           placeholder="05XX XXX XX XX">
                    <span class="it-alan-yardim">En az 10 haneli telefon numarası.</span>
                </div>

                <div class="it-alan">
                    <label for="itIsciMedeni">Medeni Durumu <span class="it-zorunlu" aria-hidden="true">*</span></label>
                    <select id="itIsciMedeni" name="medeni_durum" required>
                        <option value="">— Seçiniz —</option>
                        <?php foreach ($medeniListe as $mOpt): ?>
                        <option value="<?= h($mOpt) ?>"<?= $valMedeni === $mOpt ? ' selected' : '' ?>><?= h($mOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="it-alan">
                    <label for="itIsciEgitim">Eğitim Durumu <span class="it-zorunlu" aria-hidden="true">*</span></label>
                    <select id="itIsciEgitim" name="egitim_durum" required>
                        <option value="">— Seçiniz —</option>
                        <?php foreach ($egitimListe as $eOpt): ?>
                        <option value="<?= h($eOpt) ?>"<?= $valEgitim === $eOpt ? ' selected' : '' ?>><?= h($eOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($duzenleModu): ?>
                <div class="it-alan">
                    <label for="itIsciAktif">Çalışma Durumu</label>
                    <select id="itIsciAktif" name="aktif">
                        <option value="1"<?= $valAktif === 1 ? ' selected' : '' ?>>Aktif</option>
                        <option value="0"<?= $valAktif === 0 ? ' selected' : '' ?>>Pasif</option>
                    </select>
                </div>
                <?php endif; ?>

                <div class="it-alan it-form-tam">
                    <label for="itIsciAciklama">Açıklama <span class="muted">(İsteğe bağlı)</span></label>
                    <textarea id="itIsciAciklama"
                              name="aciklama"
                              rows="3"
                              maxlength="2000"
                              placeholder="Not veya ek bilgi..."><?= h($valAciklama) ?></textarea>
                </div>
            </div>

            <div class="it-form-eylem">
                <a href="<?= h($listeUrl) ?>" class="btn btn-ghost">İptal</a>
                <button type="submit" class="btn btn-primary btn-lg"><?= $duzenleModu ? 'Değişiklikleri Kaydet' : 'İşçiyi Kaydet' ?></button>
            </div>
        </form>
    </div>

    <?php if (!$duzenleModu && $canCreate): ?>
    <script type="application/json" id="itTopluMeta"><?= json_html([
        'tipler' => array_map(
            static fn(array $t): array => ['id' => (int)$t['id'], 'ad' => (string)$t['ad'], 'aktif' => (int)$t['aktif']],
            $aktifTipler
        ),
        'medeni' => array_values($medeniListe),
        'egitim' => array_values($egitimListe),
    ]) ?></script>

    <section class="card it-toplu-kart" id="itTopluKok" data-it-cavus-uid="<?= $ownerUid ?>">
        <div class="it-kart-baslik">
            <h2>Toplu İşçi Ekle</h2>
        </div>
        <p class="muted it-toplu-alt">
            Her işçi için TC (yabancı ise isteğe bağlı pasaport), ad soyad, telefon, medeni durum ve eğitim durumu gereklidir. İşçi tipini seçerek ücret grubunu belirleyebilirsiniz.
        </p>

        <div class="it-toplu-bolum">
            <h3>1. Excel ile</h3>
            <p class="muted it-toplu-not">
                Şablonu indirin, doldurun ve yükleyin. Dosya önce kontrol edilir; «Kaydet»e basmadan kimse eklenmez. En fazla 200 satır.
            </p>
            <div class="it-excel-bar">
                <a href="<?= h($sablonUrl) ?>" class="btn btn-sm">Şablonu indir (.xlsx)</a>
                <input type="file" id="itExcelDosya" class="it-excel-dosya" accept=".xlsx,.xls,.csv" aria-label="Excel dosyası seç">
                <button type="button" class="btn btn-primary btn-sm" id="itExcelYukleBtn">Yükle ve kontrol et</button>
            </div>
            <div id="itExcelSonuc" class="it-uyari-kutu" role="status" aria-live="polite" hidden></div>
        </div>

        <div class="it-toplu-bolum">
            <h3>2. Tabloya yazarak</h3>
            <div id="itTopluSonuc" class="it-uyari-kutu" role="status" aria-live="polite" hidden></div>
            <div class="table-wrap">
                <table class="data-table tablo-kart it-toplu-tablo" id="itTopluTablo">
                    <thead>
                        <tr>
                            <th style="width:28px">#</th>
                            <th style="width:56px">Yabancı</th>
                            <th>TC / Pasaport No</th>
                            <th>Ad Soyad</th>
                            <th>Telefon</th>
                            <th>İşçi Tipi</th>
                            <th>Medeni Durum</th>
                            <th>Eğitim Durumu</th>
                            <th>Açıklama</th>
                            <th class="actions-col" style="width:36px"></th>
                        </tr>
                    </thead>
                    <tbody id="itTopluTbody">
                        <?php for ($sNo = 1; $sNo <= 3; $sNo++): ?>
                        <tr class="it-toplu-satir">
                            <td class="it-toplu-sira-hucre"><strong data-toplu-sira><?= $sNo ?></strong></td>
                            <td class="it-toplu-yab-hucre">
                                <input type="checkbox" data-toplu-alan="yabanci" value="1" aria-label="Satır <?= $sNo ?> Yabancı">
                            </td>
                            <td class="tk-dikey">
                                <input type="text" data-toplu-alan="kimlik" maxlength="11" inputmode="numeric" data-buyuk-harf="hayir" autocomplete="off" placeholder="11 haneli TC" aria-label="Satır <?= $sNo ?> TC veya Pasaport No">
                            </td>
                            <td class="tk-dikey">
                                <input type="text" data-toplu-alan="isim" maxlength="150" autocomplete="off" placeholder="AD SOYAD" aria-label="Satır <?= $sNo ?> Ad Soyad">
                            </td>
                            <td class="tk-dikey">
                                <input type="tel" data-toplu-alan="telefon" maxlength="20" inputmode="tel" data-buyuk-harf="hayir" autocomplete="off" placeholder="05XX XXX XX XX" aria-label="Satır <?= $sNo ?> Telefon">
                            </td>
                            <td>
                                <select data-toplu-alan="isci_tipi_id" data-it-tip-select aria-label="Satır <?= $sNo ?> İşçi Tipi">
                                    <option value="">— Seçilmedi —</option>
                                    <?php foreach ($aktifTipler as $t): ?>
                                    <option value="<?= (int)$t['id'] ?>"><?= h((string)$t['ad']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <select data-toplu-alan="medeni_durum" aria-label="Satır <?= $sNo ?> Medeni Durum">
                                    <option value="">— Seçiniz —</option>
                                    <?php foreach ($medeniListe as $mOpt): ?>
                                    <option value="<?= h($mOpt) ?>"><?= h($mOpt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <select data-toplu-alan="egitim_durum" aria-label="Satır <?= $sNo ?> Eğitim Durumu">
                                    <option value="">— Seçiniz —</option>
                                    <?php foreach ($egitimListe as $eOpt): ?>
                                    <option value="<?= h($eOpt) ?>"><?= h($eOpt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td class="tk-dikey">
                                <input type="text" data-toplu-alan="aciklama" maxlength="2000" autocomplete="off" placeholder="Not..." aria-label="Satır <?= $sNo ?> Açıklama">
                            </td>
                            <td class="actions-col">
                                <button type="button" class="it-toplu-sil" data-toplu-sil title="Satırı kaldır" aria-label="Satır <?= $sNo ?> kaldır">×</button>
                            </td>
                        </tr>
                        <tr class="it-toplu-durum-satir" hidden>
                            <td colspan="10" class="tk-tek" data-toplu-durum></td>
                        </tr>
                        <?php endfor; ?>
                    </tbody>
                </table>
            </div>
            <div class="it-toplu-altbar">
                <button type="button" class="btn btn-sm" id="itTopluSatirEkleBtn">+ Satır ekle</button>
                <div class="it-toplu-sag-btnler">
                    <button type="button" class="btn btn-sm" id="itTopluKontrolBtn">Kontrol et</button>
                    <button type="button" class="btn btn-primary btn-sm" id="itTopluKaydetBtn">Kaydet</button>
                </div>
            </div>
            <p class="muted it-toplu-dipnot">«Kaydet» hatasız satırları ekler; hatalı satırlar nedenleriyle bu tabloda kalır.</p>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($tipYonetimAcik): ?>
    <script type="application/json" id="itTipAyarVeri"><?= json_html($tumTipler) ?></script>
    <div id="itTipAyarModal"
         class="pm-overlay"
         role="dialog"
         aria-modal="true"
         aria-labelledby="itTipAyarBaslik"
         data-it-can-create="<?= $canCreate ? '1' : '0' ?>"
         data-it-can-edit="<?= $canEdit ? '1' : '0' ?>"
         data-it-can-delete="<?= $canDelete ? '1' : '0' ?>"
         hidden>
        <div class="pm-dialog">
            <form method="post" action="isci_takip_kaydet.php" id="itTipAyarForm">
                <div class="pm-header">
                    <h2 class="pm-title" id="itTipAyarBaslik">İşçi Tipleri</h2>
                    <button type="button" class="pm-close" data-it-modal-kapat aria-label="Kapat">×</button>
                </div>
                <div class="pm-body">
                    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="isci_tipi_kaydet">
                    <input type="hidden" name="id" id="itTipAyarId" value="0">
                    <input type="hidden" name="geri" value="<?= h($geriUrl) ?>">
                    <input type="hidden" name="cavus_uid" value="<?= $ownerUid ?>">

                    <div id="itTipAyarHata" class="it-modal-hata" role="alert" hidden></div>

                    <?php if ($canCreate || $canEdit): ?>
                    <div class="it-tip-form-satir">
                        <input type="text"
                               id="itTipAyarIsim"
                               name="ad"
                               maxlength="80"
                               autocomplete="off"
                               placeholder="Tip adı (ör. AYAKÇI, ŞERİTÇİ, RAMPACI)">
                        <button type="submit" class="btn btn-primary btn-sm" id="itTipAyarKaydetBtn">Kaydet</button>
                        <button type="button" class="btn btn-ghost btn-sm" id="itTipAyarVazgecBtn" hidden>Vazgeç</button>
                    </div>
                    <?php endif; ?>

                    <div id="itTipAyarListe" class="it-tip-liste">
                        <?php if ($tumTipler === []): ?>
                        <p class="muted">Henüz işçi tipi tanımlanmamış.</p>
                        <?php else: ?>
                        <?php foreach ($tumTipler as $t): ?>
                        <?php $tAktif = (int)$t['aktif'] === 1; ?>
                        <div class="it-tip-oge" data-tip-id="<?= (int)$t['id'] ?>">
                            <div class="it-tip-oge-bilgi">
                                <span class="it-tip-oge-isim"><?= h((string)$t['ad']) ?></span>
                                <span class="it-rozet <?= $tAktif ? 'it-rozet-aktif' : 'it-rozet-pasif' ?>"><?= $tAktif ? 'Aktif' : 'Pasif' ?></span>
                                <span class="it-tip-oge-say"><?= (int)($t['aktif_isci_say'] ?? 0) ?> işçi</span>
                            </div>
                            <div class="it-tip-oge-islem">
                                <?php if ($canEdit): ?>
                                <button type="button" class="btn btn-sm btn-ghost" data-tip-duzenle="<?= (int)$t['id'] ?>">Düzenle</button>
                                <button type="button" class="btn btn-sm btn-ghost" data-tip-durum="<?= (int)$t['id'] ?>"><?= $tAktif ? 'Pasif Yap' : 'Aktif Yap' ?></button>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                <button type="button" class="btn btn-sm btn-danger" data-tip-sil="<?= (int)$t['id'] ?>">Sil</button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="pm-footer">
                    <button type="button" class="btn btn-ghost" data-it-modal-kapat>Kapat</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>

<script src="<?= h($base) ?>assets/isci_takip.js?v=<?= (int)@filemtime(__DIR__ . '/assets/isci_takip.js') ?>" defer></script>
<?php render_footer(); ?>
