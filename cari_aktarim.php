<?php
// =========================================================
// cari_aktarim.php — Cari Aktarım: Hal Bildirimi kişi havuzu (Alıcı/Kişi Seç listesi) → Cari kartlar. YALNIZ GET.
//   Tek seferlik toplu aktarım ekranı: firmalar (VKN) ve müstahsiller (TC) listelenir, seçilir, "Aktar" ile cari kart açılır.
//   Yazma cari_kaydet.php `islem=hks_aktar` (TEK yazma ucu) → config/cari_aktarim.php → cari_kart_kaydet.
//   Zaten caride olan kimlik atlanır (iki kez çalıştırmak çift kart açmaz); HKS tablolarına hiçbir şey yazılmaz.
// Kapı: cari_aktarim_kapi() — yönetici + Roller › "Hal Bildirimi kişilerini Cari'ye aktar" (`cari_aktarim.create`; VARSAYILAN KAPALI).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';
require_once __DIR__ . '/config/cari_aktarim.php';
require_once __DIR__ . '/config/cari_ui.php';
$auth_user = require_login();
cari_aktarim_kapi();   // TEK kapı: yönetici + Roller `cari_aktarim.create` (varsayılan kapalı)
cari_no_store();
$pdo = db();
cari_sayfa_kapisi($pdo);

$ekHazir = cari_ek_hazir($pdo);
$hksVar  = cari_aktarim_hks_var($pdo);
$adaylar = ($ekHazir && $hksVar) ? cari_aktarim_adaylar($pdo) : [];
$ozet    = cari_aktarim_ozet($adaylar);
$tipler  = cari_tipler($pdo);

$tipSecim = static function (string $ad, string $varsayilan) use ($tipler): string {
    $o = '';
    foreach ($tipler as $kod => $etiket) $o .= '<option value="' . h($kod) . '"' . ($kod === $varsayilan ? ' selected' : '') . '>' . h($etiket) . '</option>';
    return '<select name="' . h($ad) . '" id="cak_' . h($ad) . '">' . $o . '</select>';
};
$kartGor = muhasebe_sayfa_can('cari_kartlari');
$durumMetin = static function (array $a) use ($kartGor): string {
    if ($a['durum'] === 'mevcut') {
        $m = $a['mevcut'];
        $t = 'Zaten caride · ' . h($m['kod']);
        return $kartGor ? '<a href="' . h('cari_kartlari.php?id=' . (int)$m['id']) . '">' . $t . '</a>' : $t;
    }
    return h($a['neden'] !== '' ? $a['neden'] : 'Aktarılabilir');
};

render_header('Cari Aktarım — Hal Bildirimi');
cari_assets();
echo '<link rel="stylesheet" href="assets/cari_aktarim.css?v=' . (int)@filemtime(__DIR__ . '/assets/cari_aktarim.css') . '">' . "\n";
render_flash();
?>
<div class="cari cak" id="cak" data-parti="<?= CARI_AKTARIM_PARTI ?>" data-kart-bag="<?= $kartGor ? '1' : '0' ?>">
  <?= $kartGor ? cari_ust_menu('') : '' ?>
  <header class="cak-bas">
    <h1>Hal Bildirimi kişilerini Cari'ye aktar</h1>
    <p>Hal Bildirimi'ndeki alıcı/satıcı listesi (Kişi Havuzu). Firmalar (VKN) ve müstahsiller (TC) seçilip tek seferde cari kart olarak açılır.
       Zaten caride olan kimlik atlanır; Hal Bildirimi verisi değişmez.</p>
  </header>

<?php if (!$ekHazir): ?>
  <div class="cari-uyari" role="alert"><span class="cari-uyari-ikon" aria-hidden="true">&#9888;</span><div>
    <h2>Cari ek şeması kurulmamış</h2>
    <p>TCKN / doğum tarihi alanları ve müstahsil tipi için Şema Migrasyon'daki <b>Cari — Tipler · TCKN/Doğum tarihi · Hızlı ekleme</b> kartı çalıştırılmalı.</p>
    <a class="btn btn-primary" href="migrate.php#cari-ek">Şema Migrasyon › Cari ek şema</a></div></div>
<?php elseif (!$hksVar || !$adaylar): ?>
  <?= cari_bos('Aktarılacak kişi yok', 'Hal Bildirimi kişi havuzu boş ya da henüz oluşmamış. Hal Bildirimi ekranında Kişi Seç penceresini bir kez açmak havuzu kurar.') ?>
<?php else: ?>
  <form class="cak-form" id="cakForm" action="cari_kaydet.php" method="post" novalidate>
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="islem" value="hks_aktar">
    <input type="hidden" name="secim" value="">

    <div class="cak-ozet" aria-label="Özet">
      <div><b><?= $ozet['toplam'] ?></b><span>Kişi</span></div>
      <div><b><?= $ozet['firma'] ?></b><span>Firma</span></div>
      <div><b><?= $ozet['mustahsil'] ?></b><span>Müstahsil</span></div>
      <div class="cak-ozet--hazir"><b data-cak-say="hazir"><?= $ozet['hazir'] ?></b><span>Aktarılabilir</span></div>
      <div><b data-cak-say="mevcut"><?= $ozet['mevcut'] ?></b><span>Zaten caride</span></div>
    </div>

    <div class="cak-arac">
      <label class="cak-ara"><span class="cari-sr">Ara: ünvan, VKN/TC, sıfat</span>
        <input type="search" id="cakAra" placeholder="Ünvan, VKN/TC veya sıfat ara" autocomplete="off"></label>
      <div class="cari-cipler" role="group" aria-label="Süzgeç">
        <?php foreach (['' => 'Tümü', 'firma' => 'Firma', 'mustahsil' => 'Müstahsil', 'hazir' => 'Aktarılabilir', 'mevcut' => 'Zaten caride', 'gecersiz' => 'Geçersiz'] as $d => $e): ?>
          <button type="button" class="cari-cip" data-cak-suz="<?= h($d) ?>" aria-pressed="<?= $d === 'hazir' ? 'true' : 'false' ?>"><?= h($e) ?></button>
        <?php endforeach; ?>
      </div>
      <div class="cak-tipler">
        <label>Firma → cari tipi <?= $tipSecim('tip_firma', isset($tipler['musteri']) ? 'musteri' : (string)array_key_first($tipler)) ?></label>
        <label>Müstahsil → cari tipi <?= $tipSecim('tip_mustahsil', isset($tipler['mustahsil']) ? 'mustahsil' : (string)array_key_first($tipler)) ?></label>
      </div>
    </div>

    <ul class="cak-liste" id="cakListe" aria-label="Hal Bildirimi kişileri">
      <li class="cak-satir cak-satir--baslik" aria-hidden="true">
        <span></span><span>Ünvan</span><span>Kimlik</span><span>HKS sıfatı · Cep</span><span>Aktarılacak tür</span><span>Durum</span>
      </li>
<?php foreach ($adaylar as $a):
    $secilebilir = $a['durum'] === 'hazir';
    $kimlikEt = $a['kimlik'] === 'vkn' ? 'VKN' : ($a['kimlik'] === 'tc' ? 'TC' : '?');
    $ara = mb_strtolower($a['ad'] . ' ' . $a['no'] . ' ' . $a['sifat'], 'UTF-8');
?>
      <li class="cak-satir" data-cak-id="<?= (int)$a['hks_id'] ?>" data-durum="<?= h($a['durum']) ?>" data-tur="<?= h($a['tur']) ?>" data-ara="<?= h($ara) ?>">
        <label class="cak-sec"><input type="checkbox" class="cak-kutu" aria-label="Seç"<?= $secilebilir ? '' : ' disabled' ?>></label>
        <input type="text" class="cak-unvan" maxlength="200" value="<?= h($a['ad']) ?>" placeholder="Ünvan yazın" aria-label="Ünvan"<?= $secilebilir ? '' : ' disabled' ?>>
        <span class="cak-kimlik"><span class="cak-rozet cak-rozet--<?= h($a['kimlik'] ?: 'yok') ?>"><?= $kimlikEt ?></span> <?= h($a['no']) ?></span>
        <span class="cak-ek"><?= h($a['sifat'] !== '' ? $a['sifat'] : '—') ?><?= $a['cep'] !== '' ? ' · ' . h($a['cep']) : '' ?></span>
        <select class="cak-tur" aria-label="Aktarılacak tür"<?= $secilebilir ? '' : ' disabled' ?>>
          <option value="firma"<?= $a['tur'] === 'firma' ? ' selected' : '' ?>>Firma</option>
          <option value="mustahsil"<?= $a['tur'] === 'mustahsil' ? ' selected' : '' ?>>Müstahsil</option>
        </select>
        <span class="cak-durum cak-durum--<?= h($a['durum']) ?>" aria-live="polite"><?= $durumMetin($a) ?></span>
      </li>
<?php endforeach; ?>
    </ul>
    <p class="cari-liste-bos" id="cakBos" hidden>Süzgece uyan kişi yok.</p>

    <div class="cak-bar" id="cakBar">
      <span class="cak-bar-bilgi" id="cakBilgi" aria-live="polite">0 kişi seçili</span>
      <button type="button" class="btn" data-cak-eylem="gorunen">Görünenleri seç</button>
      <button type="button" class="btn" data-cak-eylem="temizle">Seçimi kaldır</button>
      <button type="button" class="btn btn-primary" data-cak-eylem="aktar" disabled>Seçilenleri aktar</button>
    </div>
    <noscript><p class="cari-uyari">Bu ekran JavaScript gerektirir.</p></noscript>
  </form>
<?php endif; ?>
</div>
<script src="assets/cari_aktarim.js?v=<?= (int)@filemtime(__DIR__ . '/assets/cari_aktarim.js') ?>"></script>
<?php
render_footer();
