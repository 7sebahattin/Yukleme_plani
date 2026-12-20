<?php
// =========================================================
// whatsapp_dinleyici.php — WhatsApp Otomatik Dinleyici paneli (v677, Faz 1 = yalnız kayıt)
//
// Şirket sunucusundaki dinleyicinin (tools/wa_dinleyici) durumu, QR, dinlenen gruplar ve gelen beyan adayları.
// Faz 1: beyan TASLAĞI AÇILMAZ; ayrıştırılan mesajlar WhatsApp Veri Çek › İncele ekranından elle onaylanır.
// Kapı: wa_dinleyici_can('read'|'edit') (yönetici + Roller › WhatsApp Dinleyici, varsayılan kapalı);
// anahtar üretme ve mesajların düşeceği kullanıcı: wa_dinleyici_yonet_can() (yalnız yönetici).
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/config/wa_dinleyici_core.php';

$auth_user = require_login();
if (!wa_dinleyici_can('read')) forbidden();

$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);
$hazir = wa_dinleyici_hazir($pdo);
if ($hazir) cw_bridge_ensure_schema($pdo);   // mesaj önizlemesi cw_bridge_messages'tan (köprü tablolarını kendisi kurar)
$canEdit = wa_dinleyici_can('edit');
$canYonet = wa_dinleyici_yonet_can();
$yeniAnahtar = null;

if ($hazir && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $op = (string)($_POST['op'] ?? '');
    $git = 'whatsapp_dinleyici.php';
    // Yetki try DIŞINDA (forbidden() yakalanmasın): işlem → kapı.
    $kapi = ['durum' => $canEdit, 'grup' => $canEdit, 'yeniden_dene' => $canEdit, 'kullanici' => $canYonet, 'anahtar_uret' => $canYonet];
    if (isset($kapi[$op]) && !$kapi[$op]) forbidden();
    try {
        if ($op === 'durum') {
            $d = (string)($_POST['durum'] ?? '');
            wa_dinleyici_durum_ayarla($pdo, $d, $uid);
            set_flash('success', $d === 'calis' ? 'Dinleyici başlatıldı: seçili gruplardaki beyan mesajları ayrıştırılacak.' : 'Dinleyici durduruldu: yeni mesaj işlenmez.');
        } elseif ($op === 'grup') {
            wa_dinleyici_grup_ayarla($pdo, (int)($_POST['grup_id'] ?? 0), !empty($_POST['aktif']), (string)($_POST['tetik'] ?? ''), $uid);
            set_flash('success', 'Grup ayarı kaydedildi.');
            $git .= '#gruplar';
        } elseif ($op === 'yeniden_dene') {
            $s = wa_dinleyici_yeniden_dene($pdo, (int)($_POST['kayit_id'] ?? 0), $uid);
            set_flash($s['durum'] === 'hata' ? 'error' : 'success', $s['durum'] === 'hata' ? 'Yeniden denendi, yine hata verdi.' : 'Mesaj yeniden ayrıştırıldı.');
            $git .= '#mesajlar';
        } elseif ($op === 'kullanici') {
            wa_dinleyici_kullanici_ayarla($pdo, (int)($_POST['kullanici_id'] ?? 0), $uid);
            set_flash('success', 'Mesajların düşeceği kullanıcı kaydedildi.');
            $git .= '#kurulum';
        } elseif ($op === 'anahtar_uret') {
            $yeniAnahtar = wa_dinleyici_anahtar_uret($pdo, $uid);   // bir kez gösterilir; yönlendirme YOK
        } else {
            set_flash('error', 'Bilinmeyen işlem.');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        if ($e instanceof PDOException) throw $e;
        set_flash('error', $e->getMessage());
    }
    if ($yeniAnahtar === null) { header('Location: ' . $git); exit; }
}

$ayar = $hazir ? (wa_dinleyici_ayar($pdo) ?? []) : [];
$baglanti = $hazir ? wa_dinleyici_baglanti($ayar) : 'yok';
$qr = $hazir ? wa_dinleyici_qr($ayar) : '';
$calisiyor = ($ayar['durum_istek'] ?? 'dur') === 'calis';
$gruplar = $hazir ? wa_dinleyici_gruplar($pdo) : [];
$aktifGrup = count(array_filter($gruplar, static fn(array $g): bool => (int)$g['aktif'] === 1));
$sayilar = $hazir ? wa_dinleyici_sayilar($pdo) : [];
$durumlar = wa_dinleyici_mesaj_durumlari();
$suzgec = (string)($_GET['durum'] ?? '');
if ($suzgec !== '' && !isset($durumlar[$suzgec])) $suzgec = '';
$mesajlar = $hazir ? wa_dinleyici_mesajlar($pdo, $suzgec, 100) : [];
$servisId = (int)($ayar['kullanici_id'] ?? 0);
$inceleyebilir = $canYonet || ($servisId > 0 && $servisId === $uid);   // whatsapp_beyan_aktar.php?incele: yönetici ya da kaydın sahibi
$istemciDurum = (string)($ayar['istemci_durum'] ?? '');
$istemciEtiket = wa_dinleyici_istemci_durumlari()[$istemciDurum] ?? 'Bilinmiyor';
$yenile = $hazir && $baglanti === 'canli' && in_array($istemciDurum, ['QR_BEKLIYOR', 'BASLIYOR', 'DOGRULANDI'], true);

$tarih = static function (?string $t): string {
    $z = strtotime((string)$t);
    return $z ? date('d.m.Y H:i', $z) : '—';
};

render_header('WhatsApp Dinleyici');
echo '<link rel="stylesheet" href="assets/wa_dinleyici.css?v=' . h(APP_SURUM) . '">';
?>
<div class="page-head">
  <div>
    <h1>WhatsApp Dinleyici</h1>
    <p class="muted">Şirket sunucusundaki dinleyici, seçtiğiniz gruplarda paylaşılan beyan mesajlarını yakalar ve yapay zekâ ile ayrıştırır.
      Şu an <strong>yalnız kayıt</strong> yapar: beyan taslağı açılmaz, ayrıştırılan mesajı WhatsApp Veri Çek ekranından inceleyip onaylarsınız.</p>
  </div>
  <div class="page-head-actions">
    <?php if (can_beyan('read') || can_beyan('create')): ?><a class="btn" href="whatsapp_beyan_aktar.php">WhatsApp Veri Çek</a><?php endif; ?>
    <?php if ($hazir && $canEdit): ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="op" value="durum">
        <?php if ($calisiyor): ?>
          <input type="hidden" name="durum" value="dur">
          <button type="submit" class="btn">Dinleyiciyi durdur</button>
        <?php else: ?>
          <input type="hidden" name="durum" value="calis">
          <button type="submit" class="btn btn-primary">Dinleyiciyi başlat</button>
        <?php endif; ?>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php render_flash(); ?>

<?php if (!$hazir): ?>
  <div class="card">
    <h2>Kurulum gerekli</h2>
    <p class="empty">Dinleyici tabloları henüz kurulmadı.
      <?php if (is_admin()): ?>Şema panelinde <a href="migrate.php#wa-dinleyici">WhatsApp Dinleyici</a> kartını çalıştırın.<?php else: ?>Sistem yöneticisinden kurulum isteyin.<?php endif; ?></p>
  </div>
<?php render_footer(); return; endif; ?>

<?php if ($yeniAnahtar !== null): ?>
  <div class="card" id="kurulum-anahtar">
    <h2>Yeni dinleyici anahtarı</h2>
    <p class="wad-uyari-kutu">Bu anahtar <strong>yalnız şimdi</strong> gösterilir. Şirket sunucusundaki dinleyicinin ayar dosyasına yazın; eski anahtar artık çalışmaz.</p>
    <div class="wad-anahtar"><?= h($yeniAnahtar) ?></div>
  </div>
<?php endif; ?>

<div class="card" <?= $yenile ? 'data-wad-yenile="15"' : '' ?>>
  <h2>Durum</h2>
  <div class="wad-durum">
    <dl class="wad-dl">
      <dt>Dinleyici</dt>
      <dd>
        <?php if ($baglanti === 'canli'): ?><span class="wad-rozet wad-iyi">Bağlı</span>
        <?php elseif ($baglanti === 'kopuk'): ?><span class="wad-rozet wad-kotu">Bağlantı yok</span> <span class="muted">(<?= (int)(WA_DINLEYICI_KOPUK_SN / 60) ?> dakikadır haber yok)</span>
        <?php else: ?><span class="wad-rozet">Hiç bağlanmadı</span><?php endif; ?>
      </dd>
      <dt>WhatsApp</dt>
      <dd>
        <?php if ($istemciDurum === ''): ?>—
        <?php else: ?><span class="wad-rozet <?= $istemciDurum === 'HAZIR' ? 'wad-iyi' : (in_array($istemciDurum, ['KOPUK', 'HATA'], true) ? 'wad-kotu' : 'wad-uyari') ?>"><?= h($istemciEtiket) ?></span><?php endif; ?>
      </dd>
      <dt>İşleme</dt>
      <dd><?= $calisiyor ? '<span class="wad-rozet wad-iyi">Çalışıyor</span>' : '<span class="wad-rozet wad-uyari">Durduruldu</span> <span class="muted">yeni mesaj işlenmez</span>' ?></dd>
      <dt>Dinlenen grup</dt>
      <dd><?= (int)$aktifGrup ?> / <?= count($gruplar) ?></dd>
      <dt>Numara</dt>
      <dd><?= ($ayar['wa_numara'] ?? '') !== '' && $ayar['wa_numara'] !== null ? '+' . h((string)$ayar['wa_numara']) : '—' ?></dd>
      <dt>Son haber</dt>
      <dd><?= h($tarih($ayar['son_nabiz'] ?? null)) ?></dd>
      <dt>Son işlenen mesaj</dt>
      <dd><?= h($tarih($ayar['son_mesaj'] ?? null)) ?></dd>
      <dt>Sürüm</dt>
      <dd><?= h(implode(' · ', array_filter([
          ($ayar['istemci_surum'] ?? '') ? 'Dinleyici ' . $ayar['istemci_surum'] : '',
          ($ayar['kutuphane_surum'] ?? '') ? 'whatsapp-web.js ' . $ayar['kutuphane_surum'] : '',
          ($ayar['waweb_surum'] ?? '') ? 'WhatsApp Web ' . $ayar['waweb_surum'] : '',
      ])) ?: '—') ?></dd>
      <?php if (($ayar['son_hata'] ?? '') !== '' && $ayar['son_hata'] !== null): ?>
        <dt>Son hata</dt>
        <dd><?= h((string)$ayar['son_hata']) ?> <span class="muted">(<?= h($tarih($ayar['son_hata_zamani'] ?? null)) ?>)</span></dd>
      <?php endif; ?>
    </dl>
    <?php if ($qr !== ''): ?>
      <div class="wad-qr" data-wad-qr="<?= h($qr) ?>">
        <noscript>QR için JavaScript gerekli.</noscript>
        <p>Telefonda WhatsApp › <strong>Bağlı cihazlar</strong> › <strong>Cihaz bağla</strong> ile okutun.</p>
      </div>
    <?php elseif ($hazir && $istemciDurum === 'QR_BEKLIYOR'): ?>
      <p class="wad-uyari-kutu">QR kodunun süresi doldu ya da henüz gelmedi. Dinleyici birkaç saniye içinde yenisini gönderir; sayfa kendiliğinden yenilenir.</p>
    <?php endif; ?>
  </div>
  <div class="wad-sayilar" aria-label="Son 24 saat">
    <div class="wad-sayi"><b><?= (int)($sayilar['ayristirildi'] ?? 0) ?></b><span>İnceleme bekliyor</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['mukerrer'] ?? 0) ?></b><span>Mükerrer</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['beyan_degil'] ?? 0) ?></b><span>AI: beyan değil</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['hata'] ?? 0) ?></b><span>Hata</span></div>
    <div class="wad-sayi"><b><?= (int)($sayilar['aday_degil'] ?? 0) ?></b><span>Beyan adayı değil</span></div>
  </div>
  <p class="muted" style="margin:10px 0 0;">Sayılar son 24 saattir.</p>
</div>

<div class="card" id="gruplar">
  <h2>Gruplar</h2>
  <p class="muted">Dinleyicinin üye olduğu gruplar burada listelenir; yalnız <strong>dinlenen</strong> işaretli grupların mesajları işlenir, diğerleri siteye hiç gönderilmez.
    Tetik sözcüğü boşsa beyan mesajı otomatik tanınır; doluysa yalnız o sözcüğü içeren mesajlar işlenir (ör. <code>YENİ BEYAN</code>).</p>
  <div class="table-wrap"><table class="data-table tablo-kart">
    <thead><tr><th>Grup</th><th>Üye</th><th>Son görülme</th><th>Dinlenen</th><th>Tetik sözcüğü</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php if (!$gruplar): ?>
      <tr><td colspan="<?= $canEdit ? 6 : 5 ?>" class="empty">Henüz grup yok. Dinleyici WhatsApp'a bağlandığında üye olduğu gruplar burada görünür.</td></tr>
    <?php endif; ?>
    <?php foreach ($gruplar as $g): $fid = 'wadg' . (int)$g['id']; ?>
      <tr>
        <td><strong><?= h((string)$g['grup_adi'] !== '' ? (string)$g['grup_adi'] : 'Adsız grup') ?></strong></td>
        <td class="sayi"><?= $g['uye_sayisi'] !== null ? (int)$g['uye_sayisi'] : '—' ?></td>
        <td><?= h($tarih($g['son_gorulme'] ?? null)) ?></td>
        <td>
          <?php if ($canEdit): ?>
            <label class="wad-satir"><input type="checkbox" name="aktif" value="1" form="<?= $fid ?>" <?= (int)$g['aktif'] === 1 ? 'checked' : '' ?>> Dinle</label>
          <?php else: ?>
            <?= (int)$g['aktif'] === 1 ? '<span class="wad-rozet wad-iyi">Dinleniyor</span>' : '<span class="wad-rozet">Kapalı</span>' ?>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($canEdit): ?>
            <input type="text" class="wad-tetik" name="tetik" maxlength="100" form="<?= $fid ?>" value="<?= h((string)$g['tetik']) ?>" placeholder="Otomatik" aria-label="Tetik sözcüğü">
          <?php else: ?>
            <?= (string)$g['tetik'] !== '' ? h((string)$g['tetik']) : '<span class="muted">Otomatik</span>' ?>
          <?php endif; ?>
        </td>
        <?php if ($canEdit): ?>
          <td>
            <form method="post" id="<?= $fid ?>">
              <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="op" value="grup">
              <input type="hidden" name="grup_id" value="<?= (int)$g['id'] ?>">
              <button type="submit" class="btn btn-sm">Kaydet</button>
            </form>
          </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="card" id="mesajlar">
  <h2>Gelen mesajlar</h2>
  <div class="wad-suzgec" role="navigation" aria-label="Durum süzgeci">
    <a class="pill <?= $suzgec === '' ? 'active' : '' ?>" href="whatsapp_dinleyici.php#mesajlar">Beyan adayları</a>
    <?php foreach (['ayristirildi', 'hata', 'mukerrer', 'beyan_degil', 'aday_degil'] as $d): ?>
      <a class="pill <?= $suzgec === $d ? 'active' : '' ?>" href="whatsapp_dinleyici.php?durum=<?= h($d) ?>#mesajlar"><?= h($durumlar[$d][0]) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap"><table class="data-table tablo-kart">
    <thead><tr><th>Zaman</th><th>Grup</th><th>Gönderen</th><th>Durum</th><th>Güven</th><th>Mesaj</th><th></th></tr></thead>
    <tbody>
    <?php if (!$mesajlar): ?>
      <tr><td colspan="7" class="empty"><?= $suzgec === '' ? 'Henüz beyan adayı mesaj yok. Grupları seçip dinleyiciyi başlattığınızda burada görünür.' : 'Bu durumda mesaj yok.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($mesajlar as $m): [$dEt, $dSinif] = $durumlar[(string)$m['durum']] ?? [(string)$m['durum'], 'badge-muted']; ?>
      <tr>
        <td><?= h($tarih($m['mesaj_zamani'] ?? null)) ?></td>
        <td><?= h((string)($m['grup_adi'] ?? '') !== '' ? (string)$m['grup_adi'] : (string)$m['grup_jid']) ?></td>
        <td><?= h((string)($m['sender_name'] ?? '')) ?></td>
        <td>
          <span class="wad-rozet <?= ['badge-info' => 'wad-bilgi', 'badge-danger' => 'wad-kotu', 'badge-warning' => 'wad-uyari'][$dSinif] ?? '' ?>"><?= h($dEt) ?></span>
          <?php if ((int)$m['declaration_id'] > 0): ?><span class="wad-rozet wad-iyi">Taslak #<?= (int)$m['declaration_id'] ?></span><?php endif; ?>
          <?php if ((int)$m['duzenlendi'] === 1): ?><span class="wad-rozet wad-uyari">Düzenlendi</span><?php endif; ?>
          <?php if ((int)$m['silindi'] === 1): ?><span class="wad-rozet wad-kotu">Silindi</span><?php endif; ?>
          <?php if ((string)($m['hata'] ?? '') !== ''): ?><div class="muted"><?= h((string)$m['hata']) ?></div><?php endif; ?>
        </td>
        <td class="sayi"><?= $m['ai_confidence'] !== null ? '%' . (int)$m['ai_confidence'] : '' ?></td>
        <td><?php if ((string)($m['onizleme'] ?? '') !== ''): ?><div class="wad-onizleme"><?= h((string)$m['onizleme']) ?>…</div><?php endif; ?></td>
        <td>
          <div class="wad-satir">
            <?php if ($inceleyebilir && (int)$m['bridge_message_id'] > 0 && in_array($m['durum'], ['ayristirildi', 'mukerrer', 'beyan_degil'], true)): ?>
              <a class="btn btn-sm" href="whatsapp_beyan_aktar.php?incele=<?= (int)$m['bridge_message_id'] ?>">İncele</a>
            <?php endif; ?>
            <?php if ($canEdit && $m['durum'] === 'hata'): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="op" value="yeniden_dene">
                <input type="hidden" name="kayit_id" value="<?= (int)$m['id'] ?>">
                <button type="submit" class="btn btn-sm">Yeniden dene</button>
              </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<?php if ($canYonet):
    $kaynak = wa_dinleyici_anahtar_kaynak($pdo);
    $kullanicilar = $pdo->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name, username')->fetchAll(PDO::FETCH_ASSOC);
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $yol = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    $ucAdres = ($host !== '' ? 'https://' . $host . $yol : 'https://asya.scai.tr') . '/api_whatsapp_dinleyici.php';
?>
<div class="card" id="kurulum">
  <h2>Kurulum (yalnız yönetici)</h2>
  <dl class="wad-dl">
    <dt>Site adresi</dt>
    <dd><code><?= h($ucAdres) ?></code></dd>
    <dt>Anahtar</dt>
    <dd>
      <?= h(match ($kaynak) {
          'sabit' => 'Sunucu yapılandırmasında sabit (buradan değişmez).',
          'turetilmis' => 'Tanımlı (' . $tarih($ayar['anahtar_tarih'] ?? null) . ').',
          'uretilmedi' => 'Henüz üretilmedi.',
          default => 'Sunucu ana anahtarı tanımlı değil; anahtar üretilemez.',
      }) ?>
    </dd>
    <dt>Mesajlar kime düşer</dt>
    <dd>
      <form method="post" class="wad-satir">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="op" value="kullanici">
        <select name="kullanici_id" aria-label="Mesajların düşeceği kullanıcı" required>
          <option value="">Seçin…</option>
          <?php foreach ($kullanicilar as $k): ?>
            <option value="<?= (int)$k['id'] ?>" <?= (int)$k['id'] === $servisId ? 'selected' : '' ?>><?= h((string)($k['display_name'] ?: $k['username'])) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-sm">Kaydet</button>
      </form>
      <div class="muted">Ayrıştırılan mesajlar bu kullanıcının WhatsApp Veri Çek listesinde görünür; yönetici hepsini görür.</div>
    </dd>
  </dl>
  <?php if (in_array($kaynak, ['uretilmedi', 'turetilmis'], true)): ?>
    <form method="post" style="margin-top:12px;" onsubmit="return confirm('Yeni anahtar üretilsin mi? Dinleyici eski anahtarla bağlanamaz hale gelir.');">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="op" value="anahtar_uret">
      <button type="submit" class="btn"><?= $kaynak === 'uretilmedi' ? 'Anahtar üret' : 'Yeni anahtar üret' ?></button>
    </form>
  <?php endif; ?>
  <p class="muted" style="margin:12px 0 0;">Dinleyici programı ve kurulum adımları: depodaki <code>tools/wa_dinleyici/BENIOKU.md</code>.</p>
</div>
<?php endif; ?>

<?php if ($qr !== ''): ?><script src="halkayit/qrcode.js?v=<?= h(APP_SURUM) ?>"></script><?php endif; ?>
<script>
(function () {
  var kutu = document.querySelector('[data-wad-qr]');
  if (kutu && typeof qrcode === 'function') {
    try {
      var q = qrcode(0, 'M');
      q.addData(kutu.getAttribute('data-wad-qr'));
      q.make();
      kutu.insertAdjacentHTML('afterbegin', q.createSvgTag(4, 2, 'WhatsApp QR', 'WhatsApp QR'));
    } catch (e) { kutu.insertAdjacentHTML('afterbegin', '<p>QR çizilemedi.</p>'); }
  }
  var yen = document.querySelector('[data-wad-yenile]');
  if (yen) setTimeout(function () { if (!document.hidden) location.reload(); }, (parseInt(yen.getAttribute('data-wad-yenile'), 10) || 15) * 1000);
})();
</script>
<?php render_footer();
