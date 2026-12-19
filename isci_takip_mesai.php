<?php
// =========================================================
// isci_takip_mesai.php — 1. Günlük Mesai Girişi
//
// Tarih + Mesai Tipi (Tam / Yarım / Çift Yevmiye / Fazla Mesai)
// seçimiyle aktif işçilerin kural uygunluğunu gösterir, toplu
// seçimle kaydetmeyi ve mevcut gün kayıtlarını düzeltmeyi sağlar.
// =========================================================
declare(strict_types=1);

if (!function_exists('db')) {
    require_once __DIR__ . '/config/db.php';
}
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/config/isci_takip_core.php';

$auth_user = require_isci_takip('read');

$pdo = db();
$hazir = isci_takip_sayfa_hazir_mi($pdo);
$istekCavus = isset($_GET['cavus_uid']) && ctype_digit((string)$_GET['cavus_uid'])
    ? (int)$_GET['cavus_uid']
    : null;
$ownerBilgi = $hazir
    ? isci_takip_owner_coz($pdo, $istekCavus)
    : ['owner_uid' => 0, 'owner_ad' => '', 'tum_yetki' => false, 'cavuslar' => []];
$ownerUid = (int)$ownerBilgi['owner_uid'];

$canCreate = isci_takip_can('create');
$canDelete = isci_takip_can('delete');

$bugun = date('Y-m-d');
$tarih = trim((string)($_GET['tarih'] ?? $bugun));
if (!it_tarih_gecerli($tarih)) {
    $tarih = $bugun;
}
$tip = trim((string)($_GET['tip'] ?? 'tam'));
if (!in_array($tip, ['tam', 'yarim', 'cift', 'fazla'], true)) {
    $tip = 'tam';
}
$saat = (int)($_GET['saat'] ?? 1);
if ($saat < 1 || $saat > 7) {
    $saat = 1;
}

// Fazla mesai: işaretliyse yalnız fazla saat girilir; işaretli değilse günlük kaydı olmayan işçiye Tam Mesai da eklenir.
$sadeceFazla = $tip === 'fazla' && (string)($_GET['sadece'] ?? '') === '1';
$otoTam = $tip === 'fazla' && !$sadeceFazla;

$tipTanimlari = [
    'tam'   => ['kod' => 'X', 'baslik' => 'Tam Mesai',       'alt' => '1 tam yevmiye'],
    'yarim' => ['kod' => 'Y', 'baslik' => 'Yarım Mesai',     'alt' => 'Yarım gün yevmiye'],
    'cift'  => ['kod' => 'Ç', 'baslik' => 'Çift Yevmiye',    'alt' => '2x Tam (önce Tam gerekir)'],
    'fazla' => ['kod' => 'F', 'baslik' => 'Fazla Mesai',     'alt' => '1–7 saat ek mesai'],
];
$seciliTipBaslik = $tipTanimlari[$tip]['baslik'] . ($tip === 'fazla' ? (' (' . $saat . ' Saat)') : '');

$base = base_url();
render_header('Mesai Girişi · İşçi Takip');
echo '<link rel="stylesheet" href="' . h($base) . 'assets/isci_takip.css?v=' . (int)@filemtime(__DIR__ . '/assets/isci_takip.css') . '">';
render_flash();

if (!$hazir) {
    isci_takip_kurulum_uyari_ciz();
    render_footer();
    exit;
}

isci_takip_ust_bar('mesai', 'Mesai Girişi', $ownerBilgi, 'Günlük mesai seçimi ve toplu kayıt');

$isciler = it_isci_listele($pdo, $ownerUid, ['aktif' => '1']);
$gunHaritasi = it_mesai_gun_haritasi($pdo, $ownerUid, $tarih);

$uygunSay = 0;
$engelliSay = 0;
$kayitliSay = 0;
foreach ($isciler as $w) {
    $iid = (int)$w['id'];
    $m = $gunHaritasi[$iid] ?? null;
    if ($m !== null && ((string)$m['gun_tipi'] !== '' || (int)$m['fazla_saat'] > 0)) {
        $kayitliSay++;
    }
    if (it_mesai_kural_denetle($m, $tip, $saat) === null) {
        $uygunSay++;
    } else {
        $engelliSay++;
    }
}
?>

<div id="itMesaiKok"
     class="it-kok"
     data-it-cavus-uid="<?= $ownerUid ?>"
     data-it-can-create="<?= $canCreate ? '1' : '0' ?>"
     data-it-listelenen-tip="<?= h($tip) ?>"
     data-it-listelenen-tarih="<?= h($tarih) ?>">

    <div class="card">
        <form id="itMesaiForm" method="get" action="isci_takip_mesai.php">
            <?php if (!empty($ownerBilgi['tum_yetki'])): ?>
            <input type="hidden" name="cavus_uid" value="<?= $ownerUid ?>">
            <?php endif; ?>
            <input type="hidden" name="listele" value="1">
            <input type="hidden" id="itMesaiTip" name="tip" value="<?= h($tip) ?>">

            <div class="it-form-grid">
                <div class="it-alan">
                    <label for="itMesaiTarih">Tarih</label>
                    <input type="date" id="itMesaiTarih" name="tarih" value="<?= h($tarih) ?>" required>
                </div>

                <div class="it-alan" style="justify-content: flex-end;">
                    <label class="it-alan-etiket">Seçili Gün Özeti</label>
                    <div class="it-sayac-serit" style="margin-bottom: 0;">
                        <span class="it-sayac-cip">Aktif İşçi: <strong><?= count($isciler) ?></strong></span>
                        <span class="it-sayac-cip is-aktif">Uygun: <strong><?= $uygunSay ?></strong></span>
                        <span class="it-sayac-cip">Kayıtlı: <strong><?= $kayitliSay ?></strong></span>
                    </div>
                </div>

                <div class="it-alan it-form-tam">
                    <span class="it-alan-etiket">Mesai Tipi</span>
                    <div class="it-tip-grup" role="group" aria-label="Mesai tipi seçimi">
                        <?php foreach ($tipTanimlari as $tKey => $tInfo): ?>
                        <?php $aktifBtn = ($tKey === $tip); ?>
                        <button type="button"
                                class="it-tip-btn<?= $aktifBtn ? ' is-aktif' : '' ?>"
                                data-it-tip-btn
                                data-tip="<?= h($tKey) ?>"
                                aria-pressed="<?= $aktifBtn ? 'true' : 'false' ?>">
                            <span class="it-tip-ust">
                                <span class="it-tip-kod"><?= h($tInfo['kod']) ?></span>
                                <span class="it-tip-yazi"><?= h($tInfo['baslik']) ?></span>
                            </span>
                            <span class="it-tip-alt"><?= h($tInfo['alt']) ?></span>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div id="itFazlaSaatKutu" class="it-fazla-saat-kutu"<?= $tip === 'fazla' ? '' : ' hidden' ?>>
                <label for="itFazlaSaat">Fazla Mesai Saati:</label>
                <select id="itFazlaSaat" name="saat">
                    <?php for ($s = 1; $s <= 7; $s++): ?>
                    <option value="<?= $s ?>"<?= $s === $saat ? ' selected' : '' ?>><?= $s ?> Saat</option>
                    <?php endfor; ?>
                </select>
                <span class="muted">En fazla 7 saat girilebilir.</span>
                <label class="it-sadece-fazla" for="itSadeceFazla">
                    <input type="checkbox" id="itSadeceFazla" name="sadece" value="1"<?= $sadeceFazla ? ' checked' : '' ?>>
                    <span>Sadece fazla mesai gir</span>
                </label>
                <span class="muted it-sadece-fazla-not" id="itSadeceFazlaNot">
                    <?= $sadeceFazla
                        ? 'Tam mesai eklenmez; yalnız fazla saat yazılır.'
                        : 'Günlük mesaisi olmayan işçiye Tam Mesai (X) de otomatik eklenir.' ?>
                </span>
            </div>

            <div class="it-form-eylem">
                <button type="submit" class="btn btn-primary">Listele</button>
            </div>
        </form>
    </div>

    <div id="itMesaiMesaj" class="it-uyari-kutu" hidden role="status" aria-live="polite"></div>

    <?php if (!$canCreate): ?>
    <div class="it-uyari-kutu it-uyari-kutu--bilgi">
        Salt okunur moddasınız. Yeni mesai girişi için "İşçi Takip Oluştur (Ekle)" yetkisi gerekir.
    </div>
    <?php endif; ?>

    <div class="card">
        <div class="it-kart-baslik">
            <h2><?= h(fmt_date($tarih)) ?> · <?= h($seciliTipBaslik) ?></h2>
            <span class="muted"><?= count($isciler) ?> aktif işçi</span>
        </div>

        <?php if ($isciler === []): ?>
        <div class="empty">
            <p>Kayıtlı aktif işçi bulunamadı.</p>
            <?php if ($canCreate): ?>
            <p><a href="isci_takip_ekle.php" class="btn btn-primary">+ Yeni İşçi Ekle</a></p>
            <?php else: ?>
            <p class="muted">İşçi listesine dönüp kayıtları kontrol edebilirsiniz.</p>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="it-mesai-ara-satir">
            <input type="search" id="itMesaiAra" placeholder="İşçi ara (ad soyad veya TC)..." autocomplete="off" aria-label="İşçi ara">
            <?php if ($canCreate): ?>
            <button type="button" id="itMesaiTumSec" class="btn btn-sm btn-ghost">Tüm Uygunları Seç</button>
            <?php endif; ?>
        </div>

        <div class="table-wrap">
            <table class="data-table tablo-kart it-tablo" id="itMesaiTablo">
                <thead>
                    <tr>
                        <th>Seç · İşçi</th>
                        <th><?= h(fmt_date($tarih)) ?> Mevcut Kayıt</th>
                        <th>Kural Durumu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($isciler as $w): ?>
                    <?php
                        $iid = (int)$w['id'];
                        $isim = (string)$w['ad_soyad'];
                        $tc = (string)$w['tc'];
                        $tel = (string)$w['telefon'];
                        $mevcut = $gunHaritasi[$iid] ?? null;
                        $mevcutG = (string)($mevcut['gun_tipi'] ?? '');
                        $mevcutF = (int)($mevcut['fazla_saat'] ?? 0);
                        $engel = it_mesai_kural_denetle($mevcut, $tip, $saat);
                        $uygun = $engel === null;
                        $cbDisabled = !$uygun || !$canCreate;
                    ?>
                    <tr class="it-mesai-satir<?= $uygun ? '' : ' it-engelli' ?>"
                        data-isci-id="<?= $iid ?>"
                        data-isim="<?= h($isim . ' ' . $tc) ?>"
                        data-uygun="<?= $uygun ? '1' : '0' ?>"
                        data-gun-tipi="<?= h($mevcutG) ?>"
                        data-fazla-saat="<?= $mevcutF ?>"
                        <?= $engel !== null ? 'data-engel-neden="' . h($engel) . '"' : '' ?>>
                        <td data-label="">
                            <label class="it-mesai-secim">
                                <input type="checkbox"
                                       class="it-mesai-cb"
                                       data-it-mesai-sec
                                       value="<?= $iid ?>"
                                       aria-label="<?= h($isim) ?>"
                                       <?= $cbDisabled ? 'disabled' : '' ?>>
                                <span class="it-secim-isaret" aria-hidden="true">✓</span>
                                <span class="it-mesai-kisi">
                                    <span class="it-mesai-isim"><?= h($isim) ?></span>
                                    <span class="it-mesai-alt"><?= h($tel) ?></span>
                                </span>
                            </label>
                        </td>
                        <td>
                            <div class="it-kod-liste">
                                <?php if ($mevcutG !== ''): ?>
                                <?php
                                    $kodSinif = match ($mevcutG) {
                                        'tam'   => 'it-kod-tam',
                                        'yarim' => 'it-kod-yarim',
                                        'cift'  => 'it-kod-cift',
                                        default => 'it-kod-tam',
                                    };
                                    $kodMetin = match ($mevcutG) {
                                        'tam'   => 'X · Tam',
                                        'yarim' => 'Y · Yarım',
                                        'cift'  => 'Ç · Çift',
                                        default => $mevcutG,
                                    };
                                ?>
                                <span class="it-kod-hap <?= $kodSinif ?>">
                                    <span><?= h($kodMetin) ?></span>
                                    <?php if ($canDelete): ?>
                                    <button type="button"
                                            class="it-kod-sil"
                                            data-it-mesai-sil
                                            data-isci-id="<?= $iid ?>"
                                            data-tarih="<?= h($tarih) ?>"
                                            data-parca="gun"
                                            data-etiket="<?= h($isim . ' - ' . $kodMetin) ?>"
                                            title="Gün mesai kaydını sil"
                                            aria-label="<?= h($isim) ?> gün kaydını sil">×</button>
                                    <?php endif; ?>
                                </span>
                                <?php endif; ?>

                                <?php if ($mevcutF > 0): ?>
                                <span class="it-kod-hap it-kod-fazla">
                                    <span>F<?= $mevcutF ?> · Fazla <?= $mevcutF ?>s</span>
                                    <?php if ($canDelete): ?>
                                    <button type="button"
                                            class="it-kod-sil"
                                            data-it-mesai-sil
                                            data-isci-id="<?= $iid ?>"
                                            data-tarih="<?= h($tarih) ?>"
                                            data-parca="fazla"
                                            data-etiket="<?= h($isim . ' - F' . $mevcutF) ?>"
                                            title="Fazla mesaiyi sil"
                                            aria-label="<?= h($isim) ?> fazla mesaiyi sil">×</button>
                                    <?php endif; ?>
                                </span>
                                <?php endif; ?>

                                <?php if ($mevcutG === '' && $mevcutF <= 0): ?>
                                <span class="muted">Kayıt yok</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td data-it-durum-hucre>
                            <?php if ($uygun): ?>
                            <span class="it-rozet it-rozet-aktif"><?= ($otoTam && $mevcutG === '') ? 'Uygun · Tam Mesai da eklenir' : 'Uygun' ?></span>
                            <?php else: ?>
                            <span class="it-rozet it-rozet-uyari"><?= h($engel) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($isciler !== [] && $canCreate): ?>
    <div class="it-kaydet-bar">
        <div class="it-kaydet-bilgi">
            <div class="it-kaydet-say"><span id="itMesaiSeciliSay">0</span> işçi seçili</div>
            <div class="muted"><?= h(fmt_date($tarih)) ?> · <?= h($seciliTipBaslik) ?></div>
        </div>
        <button type="button" id="itMesaiKaydetBtn" class="btn btn-primary btn-lg">Kaydet</button>
    </div>
    <?php endif; ?>
</div>

<script src="<?= h($base) ?>assets/isci_takip.js?v=<?= (int)@filemtime(__DIR__ . '/assets/isci_takip.js') ?>" defer></script>
<?php render_footer(); ?>
