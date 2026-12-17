<?php
// =========================================================
// isci_takip_liste.php — 3. İşçi Listesi
//
// Çavuşa ait işçileri arama ve durum filtresiyle listeler,
// aktif/pasif geçişini ve CSV/XLSX dışa aktarımını sunar.
// =========================================================
declare(strict_types=1);

if (!function_exists('db')) {
    require_once __DIR__ . '/config/db.php';
}
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/config/isci_takip_core.php';
require_once __DIR__ . '/config/xlsx_export.php';

$auth_user = require_isci_takip('read');

$pdo = db();
$hazir = isci_takip_sayfa_hazir_mi($pdo);

$csvIst = isset($_GET['csv']) && (string)$_GET['csv'] !== '';
$xlsxIst = isset($_GET['xlsx']) && (string)$_GET['xlsx'] !== '';
if ($csvIst || $xlsxIst) {
    if (function_exists('require_perm')) {
        require_perm('reports.export');
    } elseif (!function_exists('can') || !can('reports.export')) {
        forbidden('Dışa aktarma yetkiniz yok.');
    }
}

$istekCavus = isset($_GET['cavus_uid']) && ctype_digit((string)$_GET['cavus_uid'])
    ? (int)$_GET['cavus_uid']
    : null;
$ownerBilgi = $hazir
    ? isci_takip_owner_coz($pdo, $istekCavus)
    : ['owner_uid' => 0, 'owner_ad' => '', 'tum_yetki' => false, 'cavuslar' => []];
$ownerUid = (int)$ownerBilgi['owner_uid'];

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$aktif = (string)($_GET['aktif'] ?? 'tumu');
if (!in_array($aktif, ['1', '0', 'tumu'], true)) {
    $aktif = 'tumu';
}
$tipFiltre = trim((string)($_GET['isci_tipi_id'] ?? 'tumu'));
if (
    $tipFiltre !== 'tumu'
    && $tipFiltre !== 'tipsiz'
    && $tipFiltre !== 'yok'
    && !(ctype_digit($tipFiltre) && (int)$tipFiltre > 0)
) {
    $tipFiltre = 'tumu';
}

$tumTipler = [];
$tumIsciler = [];
$isciler = [];
$toplamSay = 0;
$aktifSay = 0;
$pasifSay = 0;

if ($hazir && $ownerUid > 0) {
    $tumTipler = it_isci_tipi_listele($pdo, $ownerUid, false);
    $tumIsciler = it_isci_listele($pdo, $ownerUid, ['aktif' => 'tumu']);
    $toplamSay = count($tumIsciler);
    foreach ($tumIsciler as $w) {
        if ((int)$w['aktif'] === 1) {
            $aktifSay++;
        } else {
            $pasifSay++;
        }
    }
    $isciler = ($q === '' && $aktif === 'tumu' && $tipFiltre === 'tumu')
        ? $tumIsciler
        : it_isci_listele($pdo, $ownerUid, [
            'q'            => $q,
            'aktif'        => $aktif,
            'isci_tipi_id' => $tipFiltre,
        ]);
}

$filtreParam = array_filter([
    'q'            => $q !== '' ? $q : null,
    'aktif'        => $aktif !== 'tumu' ? $aktif : null,
    'isci_tipi_id' => $tipFiltre !== 'tumu' ? $tipFiltre : null,
    'cavus_uid'    => !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? $ownerUid : null,
], static fn($v): bool => $v !== null);

$csvUrl = 'isci_takip_liste.php?' . http_build_query($filtreParam + ['csv' => '1']);
$xlsxUrl = 'isci_takip_liste.php?' . http_build_query($filtreParam + ['xlsx' => '1']);

if ($csvIst || $xlsxIst) {
    if (!$hazir) {
        set_flash('error', 'İşçi Takip tabloları henüz kurulmamış.');
        header('Location: isci_takip_liste.php', true, 303);
        exit;
    }

    $durumEtiket = match ($aktif) {
        '1'     => 'Aktif',
        '0'     => 'Pasif',
        default => 'Tümü',
    };
    $tipEtiket = '';
    if ($tipFiltre === 'tipsiz' || $tipFiltre === 'yok') {
        $tipEtiket = 'Tip: Tipsiz';
    } elseif (ctype_digit($tipFiltre) && (int)$tipFiltre > 0) {
        foreach ($tumTipler as $t) {
            if ((int)$t['id'] === (int)$tipFiltre) {
                $tipEtiket = 'Tip: ' . (string)$t['ad'];
                break;
            }
        }
    }

    $acikParca = array_filter([
        'Çavuş: ' . (string)$ownerBilgi['owner_ad'],
        'Durum: ' . $durumEtiket,
        $tipEtiket,
        $q !== '' ? ('Arama: ' . $q) : '',
    ]);

    $satirlar = [];
    foreach ($isciler as $w) {
        $satirlar[] = [
            (string)$w['ad_soyad'],
            !empty($w['yabanci']) ? 'EVET' : 'HAYIR',
            it_kimlik_goster($w, false),
            (string)($w['isci_tipi_ad'] ?? ''),
            (string)$w['telefon'],
            (string)$w['medeni_durum'],
            (string)$w['egitim_durum'],
            (int)$w['aktif'] === 1 ? 'AKTİF' : 'PASİF',
            (string)($w['aciklama'] ?? ''),
        ];
    }

    $dosyaTaban = 'isci_listesi_' . date('Y-m-d');
    if ($xlsxIst) {
        export_audit('isci_takip', 'isci_listesi', 'xlsx', count($satirlar), $filtreParam);
        xlsx_indir($dosyaTaban . '.xlsx', [[
            'ad'       => 'İşçi Listesi',
            'baslik'   => 'İşçi Listesi',
            'aciklama' => implode(' · ', $acikParca),
            'sutunlar' => [
                ['baslik' => 'Ad Soyad',         'tip' => 'metin'],
                ['baslik' => 'Yabancı',          'tip' => 'metin'],
                ['baslik' => 'TC / Pasaport No', 'tip' => 'metin'],
                ['baslik' => 'İşçi Tipi',        'tip' => 'metin'],
                ['baslik' => 'Telefon',          'tip' => 'metin'],
                ['baslik' => 'Medeni Durum',     'tip' => 'metin'],
                ['baslik' => 'Eğitim Durumu',    'tip' => 'metin'],
                ['baslik' => 'Durum',            'tip' => 'metin'],
                ['baslik' => 'Açıklama',         'tip' => 'metin'],
            ],
            'satirlar' => $satirlar,
            'toplam'   => false,
        ]], $csvUrl, ['yazar' => 'İşçi Takip', 'baslik' => 'İşçi Listesi']);
    }

    export_audit('isci_takip', 'isci_listesi', 'csv', count($satirlar), $filtreParam);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $dosyaTaban . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Ad Soyad', 'Yabancı', 'TC / Pasaport No', 'İşçi Tipi', 'Telefon', 'Medeni Durum', 'Eğitim Durumu', 'Durum', 'Açıklama'], ';', '"', '\\');
    foreach ($satirlar as $r) {
        foreach ($r as $i => $v) {
            if (is_string($v) && $v !== '' && strpos("=+-@\t\r", $v[0]) !== false) {
                $r[$i] = "'" . $v;
            }
        }
        fputcsv($out, $r, ';', '"', '\\');
    }
    fclose($out);
    exit;
}

$canCreate = isci_takip_can('create');
$canEdit = isci_takip_can('edit');
$cavusSorgu = !empty($ownerBilgi['tum_yetki']) && $ownerUid > 0 ? ('cavus_uid=' . $ownerUid) : '';
$ekleUrl = 'isci_takip_ekle.php' . ($cavusSorgu !== '' ? ('?' . $cavusSorgu) : '');
$temizleUrl = 'isci_takip_liste.php' . ($cavusSorgu !== '' ? ('?' . $cavusSorgu) : '');
$filtreVarMi = $q !== '' || $aktif !== 'tumu' || $tipFiltre !== 'tumu';

$base = base_url();
render_header('İşçi Listesi · İşçi Takip');
echo '<link rel="stylesheet" href="' . h($base) . 'assets/isci_takip.css?v=' . (int)@filemtime(__DIR__ . '/assets/isci_takip.css') . '">';
render_flash();

if (!$hazir) {
    isci_takip_kurulum_uyari_ciz();
    render_footer();
    exit;
}

isci_takip_ust_bar('liste', 'İşçi Listesi', $ownerBilgi, 'Kayıtlı işçiler, durum yönetimi ve cari geçişleri');
?>

<div id="itListeKok" class="it-kok" data-it-cavus-uid="<?= $ownerUid ?>">
    <div class="it-arac-bar">
        <div class="it-sayac-serit" style="margin-bottom: 0;">
            <span class="it-sayac-cip">Toplam: <strong><?= $toplamSay ?></strong></span>
            <span class="it-sayac-cip is-aktif">Aktif: <strong><?= $aktifSay ?></strong></span>
            <span class="it-sayac-cip is-pasif">Pasif: <strong><?= $pasifSay ?></strong></span>
        </div>

        <div class="it-arac-eylem">
            <?php if ($canCreate): ?>
            <a href="<?= h($ekleUrl) ?>" class="btn btn-primary">+ İşçi Ekle</a>
            <?php endif; ?>
            <?= export_menu($csvUrl, $xlsxUrl) ?>
        </div>
    </div>

    <div class="card">
        <form method="get" action="isci_takip_liste.php" class="it-filtre-bar">
            <?php if (!empty($ownerBilgi['tum_yetki'])): ?>
            <input type="hidden" name="cavus_uid" value="<?= $ownerUid ?>">
            <?php endif; ?>

            <div class="it-filtre-alan">
                <label for="itListeAra">Arama</label>
                <input type="search"
                       id="itListeAra"
                       name="q"
                       value="<?= h($q) ?>"
                       placeholder="Ad soyad, TC, pasaport, tip veya telefon ara..."
                       autocomplete="off">
            </div>

            <div class="it-filtre-alan it-filtre-alan--dar">
                <label for="itListeTip">İşçi Tipi</label>
                <select id="itListeTip" name="isci_tipi_id">
                    <option value="tumu"<?= $tipFiltre === 'tumu' ? ' selected' : '' ?>>Tüm Tipler</option>
                    <option value="tipsiz"<?= ($tipFiltre === 'tipsiz' || $tipFiltre === 'yok') ? ' selected' : '' ?>>Tipsiz</option>
                    <?php foreach ($tumTipler as $t): ?>
                    <option value="<?= (int)$t['id'] ?>"<?= $tipFiltre === (string)(int)$t['id'] ? ' selected' : '' ?>><?= h((string)$t['ad']) ?><?= (int)$t['aktif'] === 0 ? ' (Pasif)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="it-filtre-alan it-filtre-alan--dar">
                <label for="itListeAktif">Durum</label>
                <select id="itListeAktif" name="aktif">
                    <option value="tumu"<?= $aktif === 'tumu' ? ' selected' : '' ?>>Tümü</option>
                    <option value="1"<?= $aktif === '1' ? ' selected' : '' ?>>Aktif</option>
                    <option value="0"<?= $aktif === '0' ? ' selected' : '' ?>>Pasif</option>
                </select>
            </div>

            <div class="it-filtre-eylem">
                <button type="submit" class="btn btn-primary">Filtrele</button>
                <?php if ($filtreVarMi): ?>
                <a href="<?= h($temizleUrl) ?>" class="btn btn-ghost">Temizle</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="it-kart-baslik">
            <h2>Kayıtlı İşçiler</h2>
            <span class="muted"><?= count($isciler) ?> kayıt gösteriliyor</span>
        </div>

        <div class="table-wrap">
            <table class="data-table tablo-kart it-tablo">
                <thead>
                    <tr>
                        <th>Ad Soyad</th>
                        <th>TC / Pasaport No</th>
                        <th>İşçi Tipi</th>
                        <th>Telefon</th>
                        <th>Medeni Durum</th>
                        <th>Eğitim Durumu</th>
                        <th>Açıklama</th>
                        <th>Durum</th>
                        <th class="actions-col">İşlemler</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($isciler === []): ?>
                    <tr>
                        <td colspan="9">
                            <?php if ($filtreVarMi): ?>
                            Filtreye uygun işçi bulunamadı. Aramayı temizleyip tekrar deneyin.
                            <?php else: ?>
                            Henüz kayıtlı işçi yok.<?php if ($canCreate): ?> Yeni kayıt oluşturmak için <strong>+ İşçi Ekle</strong> butonuna dokunun.<?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($isciler as $w): ?>
                    <?php
                        $iid = (int)$w['id'];
                        $aktifMi = (int)$w['aktif'] === 1;
                        $yabanciMi = !empty($w['yabanci']);
                        $kimlikMetin = it_kimlik_goster($w, false);
                        $tipAd = trim((string)($w['isci_tipi_ad'] ?? ''));
                        $aciklama = trim((string)($w['aciklama'] ?? ''));
                        $duzenleUrl = 'isci_takip_ekle.php?id=' . $iid . ($cavusSorgu !== '' ? ('&' . $cavusSorgu) : '');
                        $cariUrl = 'isci_takip_cari.php?isci_id=' . $iid . ($cavusSorgu !== '' ? ('&' . $cavusSorgu) : '');
                    ?>
                    <tr>
                        <td data-label=""><?= h($w['ad_soyad']) ?></td>
                        <td style="font-variant-numeric: tabular-nums;">
                            <?php if ($yabanciMi): ?>
                            <span class="it-kaynak-bilgi">
                                <span class="it-rozet it-rozet-yabanci">YABANCI</span>
                                <?php if (!empty($w['pasaport_no'])): ?>
                                <span><?= h($kimlikMetin) ?></span>
                                <?php endif; ?>
                            </span>
                            <?php else: ?>
                            <?= h($kimlikMetin) ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($tipAd !== ''): ?>
                            <span class="it-rozet it-rozet-tip"><?= h($tipAd) ?></span>
                            <?php else: ?>
                            <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-variant-numeric: tabular-nums;"><a href="tel:<?= h($w['telefon']) ?>"><?= h($w['telefon']) ?></a></td>
                        <td><?= h($w['medeni_durum']) ?></td>
                        <td><?= h($w['egitim_durum']) ?></td>
                        <td><?= $aciklama !== '' ? h($aciklama) : '' ?></td>
                        <td>
                            <span class="it-rozet <?= $aktifMi ? 'it-rozet-aktif' : 'it-rozet-pasif' ?>">
                                <?= $aktifMi ? 'Aktif' : 'Pasif' ?>
                            </span>
                        </td>
                        <td class="actions-col">
                            <div class="it-islem-grup">
                                <?php if ($canEdit): ?>
                                <a href="<?= h($duzenleUrl) ?>" class="btn btn-sm btn-ghost">Düzenle</a>
                                <?php endif; ?>
                                <a href="<?= h($cariUrl) ?>" class="btn btn-sm btn-ghost">Cari</a>
                                <?php if ($canEdit): ?>
                                <button type="button"
                                        class="btn btn-sm <?= $aktifMi ? 'btn-ghost' : 'btn-secondary' ?>"
                                        data-it-durum-btn
                                        data-isci-id="<?= $iid ?>"
                                        data-aktif="<?= $aktifMi ? '0' : '1' ?>"
                                        data-isim="<?= h($w['ad_soyad']) ?>">
                                    <?= $aktifMi ? 'Pasif Yap' : 'Aktif Yap' ?>
                                </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="<?= h($base) ?>assets/isci_takip.js?v=<?= (int)@filemtime(__DIR__ . '/assets/isci_takip.js') ?>" defer></script>
<?php render_footer(); ?>
