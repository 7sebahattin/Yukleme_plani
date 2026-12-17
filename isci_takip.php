<?php
// =========================================================
// isci_takip.php — İşçi Takip Modülü Hub Sayfası
//
// Çavuşun kendi işçilerini, günlük mesailerini, ücretlerini,
// hakedişlerini, ödemelerini, cari ekstresini, aylık puantajını
// ve raporlarını tek merkezden yönettiği mobil-öncelikli giriş.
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
    : ['owner_uid' => (int)($auth_user['id'] ?? 0), 'owner_ad' => (string)($auth_user['display_name'] ?: ($auth_user['username'] ?? '')), 'tum_yetki' => isci_takip_tum_cavuslar_can(), 'cavuslar' => []];
$ownerUid = (int)$ownerBilgi['owner_uid'];

$canCreate = isci_takip_can('create');
$canEdit = isci_takip_can('edit');

$aktifIsciSay = 0;
$bugunMesaiSay = 0;
$toplamKalanAlacak = 0.0;

if ($hazir && $ownerUid > 0) {
    $aktifIsciler = it_isci_listele($pdo, $ownerUid, ['aktif' => '1']);
    $aktifIsciSay = count($aktifIsciler);

    $bugunHarita = it_mesai_gun_haritasi($pdo, $ownerUid, date('Y-m-d'));
    foreach ($bugunHarita as $m) {
        if ((string)($m['gun_tipi'] ?? '') !== '' || (int)($m['fazla_saat'] ?? 0) > 0) {
            $bugunMesaiSay++;
        }
    }

    $hakedis = it_hakedis_ozet($pdo, $ownerUid);
    $toplamKalanAlacak = (float)($hakedis['toplamlar']['genel_kalan_alacak'] ?? 0.0);
}

$base = base_url();
render_header('İşçi Takip');
echo '<link rel="stylesheet" href="' . h($base) . 'assets/isci_takip.css?v=' . (int)@filemtime(__DIR__ . '/assets/isci_takip.css') . '">';
render_flash();

if (!$hazir) {
    isci_takip_kurulum_uyari_ciz();
    render_footer();
    exit;
}
?>

<div class="it-hub-shell">
    <div class="it-hub-hero">
        <div class="it-hub-hero-baslik">
            <h1>İşçi Takip</h1>
            <p class="it-hub-hero-alt">Günlük mesai, puantaj, ücret, hakediş ve cari ödeme yönetimi</p>
        </div>

        <div>
            <?php if (!empty($ownerBilgi['tum_yetki'])): ?>
            <form method="get" action="isci_takip.php" class="it-hub-cavus-form">
                <label for="itHubCavusSec" class="it-hub-cavus-etiket">Çavuş:</label>
                <select id="itHubCavusSec" name="cavus_uid" class="it-hub-cavus-sec" onchange="this.form.submit()">
                    <?php foreach ($ownerBilgi['cavuslar'] as $c): ?>
                    <?php
                        $cid = (int)($c['id'] ?? 0);
                        $cad = (string)($c['ad'] ?? ('ÇAVUŞ #' . $cid));
                        $csay = (int)($c['aktif_isci_say'] ?? 0);
                    ?>
                    <option value="<?= $cid ?>"<?= $cid === $ownerUid ? ' selected' : '' ?>><?= h($cad) ?> (<?= $csay ?> aktif)</option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm btn-ghost">Seç</button></noscript>
            </form>
            <?php elseif ($ownerBilgi['owner_ad'] !== ''): ?>
            <span class="it-hub-cavus-rozet">Çavuş: <?= h($ownerBilgi['owner_ad']) ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="it-hub-kpi" aria-label="Özet göstergeler">
        <div class="it-hub-kpi-kutu">
            <span class="it-hub-kpi-etiket">Aktif İşçi</span>
            <strong class="it-hub-kpi-deger"><?= (int)$aktifIsciSay ?></strong>
        </div>
        <div class="it-hub-kpi-kutu">
            <span class="it-hub-kpi-etiket">Bugün Mesai Giren</span>
            <strong class="it-hub-kpi-deger"><?= (int)$bugunMesaiSay ?></strong>
        </div>
        <div class="it-hub-kpi-kutu is-alacak">
            <span class="it-hub-kpi-etiket">Toplam Kalan Alacak</span>
            <strong class="it-hub-kpi-deger"><?= h(it_para_fmt($toplamKalanAlacak)) ?></strong>
        </div>
    </div>

    <div class="it-hub-grid">
        <div class="it-hub-bolum">GÜNLÜK İŞLEMLER</div>

        <a href="isci_takip_mesai.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-mesai" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">Mesai Girişi</div>
            <div class="it-hub-card-alt"><?= $canCreate ? 'Günlük tam, yarım, çift ve fazla mesai' : 'Salt okunur · günlük mesai listesi' ?></div>
        </a>

        <a href="isci_takip_puantaj.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-puantaj" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">Aylık Puantaj</div>
            <div class="it-hub-card-alt"><?= $canEdit ? 'Aylık çizelge ve toplu gün işareti' : 'Salt okunur · aylık puantaj çizelgesi' ?></div>
        </a>

        <?php if ($canCreate): ?>
        <a href="isci_takip_ekle.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-ekle" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">İşçi Ekle</div>
            <div class="it-hub-card-alt">Yeni işçi kartı oluştur</div>
        </a>
        <?php endif; ?>

        <a href="isci_takip_liste.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-liste" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">İşçi Listesi</div>
            <div class="it-hub-card-alt">Aktif ve pasif işçiler, düzenleme</div>
        </a>

        <div class="it-hub-bolum">ÜCRET &amp; ÖDEME</div>

        <a href="isci_takip_ucret.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-ucret" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">Ücret Girişi</div>
            <div class="it-hub-card-alt"><?= $canCreate ? 'Tarihli genel ve işçiye özel ücretler' : 'Salt okunur · tanımlı ücretler' ?></div>
        </a>

        <a href="isci_takip_hakedis.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-hakedis" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">Hakedişler</div>
            <div class="it-hub-card-alt">Dönemsel kazanç ve alacak özeti</div>
        </a>

        <a href="isci_takip_odeme.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-odeme" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">İşçi Ödeme Girişi</div>
            <div class="it-hub-card-alt"><?= $canCreate ? 'Ödeme kaydı, geçmiş ve iptal' : 'Salt okunur · ödeme kayıtları' ?></div>
        </a>

        <a href="isci_takip_cari.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-cari" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">İşçi Cari Döküm</div>
            <div class="it-hub-card-alt">Kronolojik ekstre ve WhatsApp paylaşımı</div>
        </a>

        <div class="it-hub-bolum">ANALİZ</div>

        <a href="isci_takip_rapor.php" class="it-hub-card">
            <div class="it-hub-icon it-ico-rapor" aria-hidden="true"></div>
            <div class="it-hub-card-baslik">Raporlar</div>
            <div class="it-hub-card-alt">Günlük, haftalık, aylık ve eksik ücret</div>
        </a>
    </div>
</div>

<?php render_footer(); ?>
