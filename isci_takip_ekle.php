<?php
// =========================================================
// isci_takip_ekle.php — 2. İşçi Ekle ve Düzenle
//
// Yeni işçi kartı oluşturur (create) veya ?id=N ile mevcut
// işçinin bilgilerini günceller (edit).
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

$base = base_url();
$sayfaBaslik = $duzenleModu ? 'İşçi Düzenle' : 'İşçi Ekle';
render_header($sayfaBaslik . ' · İşçi Takip');
echo '<link rel="stylesheet" href="' . h($base) . 'assets/isci_takip.css?v=' . (int)@filemtime(__DIR__ . '/assets/isci_takip.css') . '">';
render_flash();

if (!$hazir) {
    isci_takip_kurulum_uyari_ciz();
    render_footer();
    exit;
}

isci_takip_ust_bar('ekle', $sayfaBaslik, $ownerBilgi, $duzenleModu ? 'Kayıtlı işçi kartını güncelleyin' : 'Zorunlu alanları doldurup yeni işçi kartı oluşturun');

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

$medeniListe = it_medeni_durumlar();
$egitimListe = it_egitim_durumlari();

$valTc = (string)($isci['tc'] ?? '');
$valIsim = (string)($isci['ad_soyad'] ?? '');
$valTel = (string)($isci['telefon'] ?? '');
$valMedeni = (string)($isci['medeni_durum'] ?? '');
$valEgitim = (string)($isci['egitim_durum'] ?? '');
$valAciklama = (string)($isci['aciklama'] ?? '');
$valAktif = $isci !== null ? (int)$isci['aktif'] : 1;

$geriUrl = $duzenleModu ? ('isci_takip_ekle.php?id=' . $id) : 'isci_takip_ekle.php';
if (!empty($ownerBilgi['tum_yetki']) && $ownerUid > 0) {
    $geriUrl .= (str_contains($geriUrl, '?') ? '&' : '?') . 'cavus_uid=' . $ownerUid;
}
?>

<div class="it-kok" data-it-cavus-uid="<?= $ownerUid ?>">
    <div class="it-arac-bar">
        <div class="it-arac-eylem">
            <a href="isci_takip_liste.php" class="btn btn-sm btn-ghost">← İşçi Listesine Dön</a>
            <?php if ($duzenleModu && isci_takip_can('create')): ?>
            <a href="isci_takip_ekle.php" class="btn btn-sm btn-ghost">+ Yeni İşçi Ekle</a>
            <?php endif; ?>
            <?php if ($duzenleModu): ?>
            <a href="isci_takip_cari.php?isci_id=<?= $id ?>" class="btn btn-sm btn-ghost">Cari Döküm</a>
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
                    <label for="itIsciTc">TC Kimlik No <span class="it-zorunlu" aria-hidden="true">*</span></label>
                    <input type="text"
                           id="itIsciTc"
                           name="tc"
                           value="<?= h($valTc) ?>"
                           required
                           inputmode="numeric"
                           maxlength="11"
                           minlength="11"
                           pattern="[1-9][0-9]{10}"
                           data-buyuk-harf="hayir"
                           autocomplete="off"
                           placeholder="11 haneli TC Kimlik No">
                    <span class="it-alan-yardim">0 ile başlamayan 11 haneli geçerli TC Kimlik Numarası.</span>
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
                <a href="isci_takip_liste.php" class="btn btn-ghost">İptal</a>
                <button type="submit" class="btn btn-primary btn-lg"><?= $duzenleModu ? 'Değişiklikleri Kaydet' : 'İşçiyi Kaydet' ?></button>
            </div>
        </form>
    </div>
</div>

<?php render_footer(); ?>
