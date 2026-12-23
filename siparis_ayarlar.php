<?php
// =========================================================
// siparis_ayarlar.php — PKL sayaçları (sezonluk), son PKL'ler, üretici/kalıntı profilleri
//
// Görüntüleme: siparis.read. Profil kaydet: siparis.write. Sayaç düzeltme + profil silme: siparis.delete.
// POST'lar bu sayfaya gelir (CSRF + kapı burada); mutasyon ve audit kütüphanededir.
// Audit'e profil DEĞERLERİ (üretici adı, GGN, laboratuvar) yazılmaz — kütüphane yalnız id + alan adları yazar.
// v378: "📧 Mail sorgu ayarları" (#mail) — posta kutuları + tür başına gönderen adresleri (hks_kv; adresler repoya GİRMEZ).
//        Kapı: siparis.delete + Mail Merkezi yönetimi (siparis_mail_ayar_yetkisi()); audit yalnız SAYILAR yazar.
// v422: "📄 PKL mail ayarları" (#pkl-mail) — PKL'ye ek Kime/Bilgi + PKL/evrak mail metni şablonları (hks_kv siparis_pkl_mail_ayar).
// v442: "🧾 Invoice ayarları" (#invoice-ayar) — OGL invoice REX no / banka / teslim şekli / varsayılan iskonto (hks_kv siparis_invoice_ayar).
//        Kaydetme siparis.delete; audit yalnız bayrak/sayı (REX ve IBAN değeri YAZILMAZ); salt okunur kullanıcı yalnız dolu/eksik durumunu görür.
// v411: "📦 Evrak takımı mail alıcıları" (#evrak-mail) — evrak taslağında Kime'nin ilk adresleri (hks_kv; adresler repoya GİRMEZ).
//        Görüntüleme siparis.read, kaydetme siparis.delete; audit yalnız adres SAYISI.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/siparis_core.php';
require_once __DIR__ . '/config/siparis_mail.php';
require_once __DIR__ . '/config/siparis_pkl.php';
require_once __DIR__ . '/config/siparis_invoice.php';
require_once __DIR__ . '/_siparis_ortak.php';
$auth_user = require_login();
require_siparis('read');
icerik_kapi('siparis.ayarlar');   // v507
$pdo   = db();
$hazir = siparis_sema_hazir($pdo);
$yaz = (can_siparis('write') && role_ogl_any('edit'));
$sil = (can_siparis('delete') && role_ogl_any('delete'));
// v506 — yalnız Gör yetkisi olan Ayarlar'ı görmez; Ekle/Düzenle/Sil gerekir (bağlantı da aynı koşulla gizlenir)
$ekle = (can_siparis('write') && role_ogl_any('create'));
if (!($ekle || $yaz || $sil)) forbidden('Sipariş ayarları için ekleme, düzenleme ya da silme yetkisi gerekir.');
$uid = (int)$auth_user['id'];

if ($hazir && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $islem = (string)($_POST['islem'] ?? '');
    $git = function (string $a = ''): void { header('Location: siparis_ayarlar.php' . $a); exit; };
    if ($islem === 'sayac') {
        require_siparis('delete');
        $ad = (string)($_POST['ad'] ?? '');
        $deger = trim((string)($_POST['deger'] ?? ''));
        if (!preg_match('/^(palet|belge_no)_\d{4}$/', $ad) || !preg_match('/^\d{1,7}$/', $deger)) { set_flash('error', 'Sayaç adı ya da değeri geçersiz.'); $git(); }
        if (($_POST['anladim'] ?? '') !== '1') { set_flash('error', 'Sayacı değiştirmenin yeni PKL numaralarını etkilediğini onaylayın.'); $git(); }
        try {
            siparis_sayac_ayarla($pdo, $ad, (int)$deger, $uid);
            set_flash('success', 'Sayaç güncellendi: ' . $ad . ' = ' . (int)$deger . ' (sıradaki numara ' . ((int)$deger + 1) . ').');
        } catch (Throwable $e) {
            error_log('[siparis_ayarlar] sayac: ' . $e->getMessage());
            set_flash('error', 'Sayaç güncellenemedi.');
        }
        $git();
    }
    if ($islem === 'profil_kaydet') {
        require_siparis('write');
    if (!role_ogl_any('edit')) forbidden('Bu işlem için yetkiniz yok.');
        $pid = (int)($_POST['profil_id'] ?? 0);
        $r = siparis_profil_kaydet($pdo, $pid > 0 ? $pid : null, [
            'ad' => (string)($_POST['ad'] ?? ''), 'uretici_adi' => (string)($_POST['uretici_adi'] ?? ''), 'ggn' => (string)($_POST['ggn'] ?? ''),
            'tarla_kodu' => (string)($_POST['tarla_kodu'] ?? ''), 'izlenebilirlik_kodu' => (string)($_POST['izlenebilirlik_kodu'] ?? ''),
            'kalinti_rapor_no' => (string)($_POST['kalinti_rapor_no'] ?? ''), 'kalinti_tarihi' => (string)($_POST['kalinti_tarihi'] ?? ''),
            'lab_adi' => (string)($_POST['lab_adi'] ?? ''), 'aktif' => ($_POST['aktif'] ?? '') === '1' ? 1 : 0,
        ], $uid);
        set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Profil kaydedildi.' : (string)($r['hata'] ?? 'Profil kaydedilemedi.'));
        $git('#profiller');
    }
    if ($islem === 'mail_ayar') {
        require_siparis('delete');
        if (!siparis_mail_ayar_yetkisi() || !siparis_mail_hazir($pdo)) { set_flash('error', 'Mail sorgu ayarları için Mail Merkezi yönetim yetkisi gerekir (ya da özellik kurulu değil).'); $git('#mail'); }
        $r = siparis_mail_ayar_kaydet($pdo, [
            'hesaplar' => (array)($_POST['hesaplar'] ?? []),
            'gonderen' => ['siparis' => (string)($_POST['g_siparis'] ?? ''), 'lojistik' => (string)($_POST['g_lojistik'] ?? ''), 'odeme' => (string)($_POST['g_odeme'] ?? '')],
        ], $uid);
        set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Mail sorgu ayarları kaydedildi.' : (string)($r['hata'] ?? 'Ayarlar kaydedilemedi.'));
        $git('#mail');
    }
    if ($islem === 'mail_kesif_ekle') {   // v634: keşfedilen adresi tek tıkla o türün listesine ekle
        require_siparis('delete');
        if (!siparis_mail_ayar_yetkisi() || !siparis_mail_hazir($pdo)) { set_flash('error', 'Mail sorgu ayarları için Mail Merkezi yönetim yetkisi gerekir (ya da özellik kurulu değil).'); $git('#mail-kesif'); }
        $r = siparis_mail_kesif_ekle($pdo, (string)($_POST['adres'] ?? ''), (string)($_POST['tur'] ?? ''), $uid);
        set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Adres gönderen listesine eklendi.' : (string)($r['hata'] ?? 'Adres eklenemedi.'));
        $git('#mail-kesif');
    }
    if ($islem === 'evrak_mail_ayar') {
        require_siparis('delete');
        $r = siparis_evrak_mail_ayar_kaydet($pdo, (string)($_POST['evrak_kime'] ?? ''), $uid);
        set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Evrak takımı mail alıcıları kaydedildi.' : (string)($r['hata'] ?? 'Ayar kaydedilemedi.'));
        $git('#evrak-mail');
    }
    if ($islem === 'pkl_mail_ayar') {
        require_siparis('delete');
        $r = siparis_pkl_mail_ayar_kaydet($pdo, [
            'kime' => (string)($_POST['pkl_kime'] ?? ''), 'bilgi' => (string)($_POST['pkl_bilgi'] ?? ''),
            'govde' => (string)($_POST['pkl_govde'] ?? ''), 'evrak_govde' => (string)($_POST['evrak_govde'] ?? ''),
        ], $uid);
        set_flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'PKL mail ayarları kaydedildi.' : (string)($r['hata'] ?? 'Ayar kaydedilemedi.'));
        $git('#pkl-mail');
    }
    if ($islem === 'invoice_ayar') {
        require_siparis('delete');
        $r = siparis_inv_ayar_kaydet($pdo, [
            'rex_no' => (string)($_POST['inv_rex_no'] ?? ''), 'banka_ad' => (string)($_POST['inv_banka_ad'] ?? ''), 'banka_adres' => (string)($_POST['inv_banka_adres'] ?? ''),
            'sube' => (string)($_POST['inv_sube'] ?? ''), 'swift' => (string)($_POST['inv_swift'] ?? ''), 'iban_eur' => (string)($_POST['inv_iban_eur'] ?? ''),
            'teslim' => (string)($_POST['inv_teslim'] ?? ''), 'iskonto_varsayilan' => (string)($_POST['inv_iskonto'] ?? ''),
        ], $uid);
        set_flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? 'Invoice ayarları kaydedildi.' : (string)($r['hata'] ?? 'Ayar kaydedilemedi.'));
        $git('#invoice-ayar');
    }
    if ($islem === 'cari_eslestir') {
        require_siparis('delete');
        $cariId = (int)($_POST['cari_id'] ?? 0);
        $r = siparis_cari_bag_kaydet($pdo, $cariId, $uid);
        set_flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok'])
            ? ($cariId > 0 ? 'Cari kart eşleştirmesi kaydedildi.' : 'Cari kart eşleştirmesi kaldırıldı.')
            : (string)($r['hata'] ?? 'Cari kart eşleştirmesi kaydedilemedi.'));
        $git('#cari-eslestir');
    }
    if ($islem === 'profil_sil') {
        require_siparis('delete');
        $ok = siparis_profil_sil($pdo, (int)($_POST['profil_id'] ?? 0), $uid);
        set_flash($ok ? 'success' : 'error', $ok ? 'Profil silindi.' : 'Profil silinemedi.');
        $git('#profiller');
    }
    set_flash('error', 'Geçersiz işlem.');
    $git();
}

render_header('Sipariş ayarları');
siparis_assets();
render_flash();
if (!$hazir) {
    echo '<div class="sip-mod">' . siparis_kurulmadi_html() . '</div>';
    render_footer();
    exit;
}

$buSezon = siparis_sezon(null);
$oncekiSezon = (string)((int)$buSezon - 1);
$sayaclar = [];
foreach ([$buSezon, $oncekiSezon] as $sz) {
    $sayaclar[] = ['sezon' => $sz, 'palet' => siparis_sayac_oku($pdo, 'palet_' . $sz), 'belge' => siparis_sayac_oku($pdo, 'belge_no_' . $sz)];
}
[$ds, $dp] = depo_sql_column('s.depo', ':udm');
$ps = $pdo->prepare('SELECT p.id, p.sevkiyat_id, p.durum, p.sezon, p.belge_no, p.palet_bas, p.palet_bit, p.uretildi_at, s.order_ref FROM siparis_pkl p
    JOIN siparis_sevkiyatlar s ON s.id = p.sevkiyat_id WHERE s.deleted_at IS NULL AND p.belge_no IS NOT NULL' . $ds . ' ORDER BY p.id DESC LIMIT 20');
$ps->execute($dp);
$pkller = $ps->fetchAll(PDO::FETCH_ASSOC);
$profiller = siparis_profiller($pdo, false);
// v378 mail sorgu ayarları (yalnız ayar yetkisi olana çizilir; adresler ekranda görünür, repoda yok)
$mailAyarYetki = siparis_mail_ayar_yetkisi();
$mailHazir = $mailAyarYetki && siparis_mail_hazir($pdo);
$mailAyar = $mailHazir ? siparis_mail_ayar_oku($pdo) : [];
$mailHesaplar = $mailHazir ? siparis_mail_hesaplar($pdo) : [];
$mailKesif = $mailHazir ? siparis_mail_kesif($pdo, $mailAyar) : [];   // v634 keşfedilen adresler (listede olmayan OGL göndericileri)
// v411 evrak takımı mail alıcıları (hks_kv yoksa kart çizilmez)
$evrakKvHazir = siparis_evrak_mail_kv_hazir($pdo);
$evrakKime = $evrakKvHazir ? siparis_evrak_mail_ayar_oku($pdo)['kime'] : [];
// v422 PKL mail ayarları + mail metni şablonları (aynı hks_kv)
$pklMail = $evrakKvHazir ? siparis_pkl_mail_ayar_oku($pdo) : ['kime' => [], 'bilgi' => [], 'govde' => '', 'evrak_govde' => ''];
// v442 Invoice ayarları (aynı hks_kv)
$invAyar = $evrakKvHazir ? siparis_inv_ayar_oku($pdo) : [];
$invDeger = function (string $k) use ($invAyar): string { return trim((string)($invAyar[$k] ?? '')); };
$invIskonto = '';
if (($invAyar['iskonto_varsayilan'] ?? '') !== '' && is_numeric($invAyar['iskonto_varsayilan'])) $invIskonto = rtrim(rtrim(number_format((float)$invAyar['iskonto_varsayilan'], 2, ',', ''), '0'), ',');
elseif (($invAyar['iskonto_varsayilan'] ?? '') !== '') $invIskonto = trim((string)$invAyar['iskonto_varsayilan']);
// Cari kartı eşleştirme (aynı hks_kv; cari_kartlar yoksa fail-soft)
$cariTabloHazir = $evrakKvHazir && siparis_cari_tablo_hazir($pdo);
$cariBagId = $evrakKvHazir ? siparis_cari_bag_oku($pdo) : 0;
$cariBagKart = ($cariTabloHazir && $cariBagId > 0) ? siparis_cari_bag_kart($pdo, $cariBagId) : null;
$cariSecenekler = $cariTabloHazir ? siparis_cari_bag_secenekleri($pdo) : [];
$cariKartLinkYetki = function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('cari_kartlari');
$profilVeri = function (array $p): array {
    $v = ['profil_id' => (int)$p['id'], '_yazi:profil_baslik' => 'Profili düzenle'];
    foreach (array_keys(siparis_profil_alanlari()) as $k) $v[$k] = (string)($p[$k] ?? '');
    $v['aktif'] = (int)$p['aktif'] === 1;
    return $v;
};
?>
<div class="sip-mod">
  <div class="page-head">
    <div><a class="btn btn-geri" href="siparisler.php">← Siparişler</a><h1 class="sip-h1">Sipariş ayarları</h1><p class="muted">PKL numaralandırma sayaçları ve üretici profilleri</p></div>
  </div>

  <section class="card" id="sayaclar" aria-labelledby="sipSayacBas">
    <div class="card-head"><h2 id="sipSayacBas">PKL sayaçları (sezonluk)</h2><span class="sip-soluk">Sezon Temmuz'da döner.</span></div>
    <?php foreach ($sayaclar as $s): ?>
      <div class="sip-sayac-satir">
        <div class="sip-sayac-sezon"><strong>Sezon <?= h($s['sezon']) ?></strong><?= $s['sezon'] === $buSezon ? ' <span class="sip-say">güncel</span>' : '' ?></div>
        <?php foreach ([['palet', 'Son palet ID', $s['palet']], ['belge_no', 'Son belge no', $s['belge']]] as [$tip, $et, $deger]): ?>
          <div class="sip-sayac-kutu">
            <span class="sip-soluk"><?= h($et) ?></span>
            <strong class="sip-sayac-deger"><?= $tip === 'belge_no' ? h($deger > 0 ? siparis_belge_no_bicim($deger) : '—') : h($deger > 0 ? (string)$deger : '—') ?></strong>
            <?php if ($sil): ?>
              <details class="sip-sayac-duzelt"><summary class="btn btn-sm">✎ Düzelt</summary>
                <form method="post" action="siparis_ayarlar.php" data-sip-tek data-sip-onay="Sayaç değişikliği yeni PKL numaralarını etkiler. Devam edilsin mi?"><?= sipui_csrf() ?><input type="hidden" name="islem" value="sayac"><input type="hidden" name="ad" value="<?= h($tip . '_' . $s['sezon']) ?>">
                  <label>Yeni son değer<input type="text" inputmode="numeric" name="deger" required pattern="[0-9]{1,7}" value="<?= (int)$deger ?>"></label>
                  <label class="sip-onay-satir"><input type="checkbox" name="anladim" value="1" required> Neden değiştirdiğimi biliyorum; yeni PKL numaraları bu değerden devam eder</label>
                  <button type="submit" class="btn btn-sm btn-primary">Kaydet</button></form></details>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    <?php if (!$sil): ?><p class="sip-bilgi" role="note">Sayaç düzeltmek için siparis.delete yetkisi gerekir.</p><?php endif; ?>
  </section>

  <?php if ($mailAyarYetki): ?>
  <section class="card" id="mail" aria-labelledby="sipMailAyarBas">
    <div class="card-head"><h2 id="sipMailAyarBas">📧 Mail sorgu ayarları</h2><span class="sip-soluk">Son <?= (int)SIPARIS_MAIL_GUN ?> gün</span></div>
    <?php if (!$mailHazir): ?>
      <p class="sip-bilgi" role="note">Mail sorgusu kurulu değil: Mail Merkezi tabloları, MAIL_MASTER_KEY ve Hal Kayıt ayar tablosu (hks_kv) gerekir.</p>
    <?php else: ?>
      <p class="muted">Siparişler sayfasındaki <strong>Sipariş sorgula</strong> (sipariş PO + fiyat onayı PC) ve <strong>Lojistik sorgula</strong> ve <strong>Ödeme sorgula</strong> (OGL ödeme avizosu ve debit note PDF'leri) düğmeleri yalnız taranacak posta kutularını ve yalnız aşağıdaki gönderen adreslerinden gelen mailleri tarar. Belge türü PDF içeriğinden anlaşılır; adres alan adına göre değil, <strong>tam adrese</strong> göre eşleşir.</p>
      <p class="sip-bilgi" role="note">Mailde 'X adına Y' görünüyorsa iki adresi de ekleyin.</p>
      <p class="sip-bilgi" role="note">Ödeme sorgusu ödemeyi <strong>onay sormadan</strong> Ödemeler'e kaydeder; adresleri yalnız OGL muhasebe adresiyle sınırlayın. Düğme yalnız Cari Döküm (reports.export) ve ödeme yazma (yönetici / hesap.pay) yetkisi olana görünür.</p>
      <form method="post" action="siparis_ayarlar.php#mail" class="sip-form sip-mail-ayar" data-sip-tek>
        <?= sipui_csrf() ?><input type="hidden" name="islem" value="mail_ayar">
        <fieldset class="sip-mail-hesaplar"><legend>Taranacak posta kutuları</legend>
          <?php if (mail_hesap_v2_mi($pdo)): /* v2: işaretli kutular OTOMATİK taranır, seçim yok (sahip kararı 2026-12-20) */ ?>
            <p class="sip-soluk">Mail Merkezi › Hesaplar'da <strong>"Sipariş taramasına aç"</strong> işaretli aktif kutuların hepsi otomatik taranır<?= can_mail('admin') ? ' (<a href="mail_hesaplar.php">Hesaplar</a>)' : '' ?>.</p>
            <?php if (siparis_mail_eski_secim_mi($pdo)): ?><p class="sip-bilgi" role="note">Hiçbir kutu işaretlenmemiş; şimdilik önceki ayarda seçili kutular taranıyor. Kalıcı olması için bu kutularda "Sipariş taramasına aç" işaretlenmeli.</p><?php endif; ?>
            <?php if (!$mailHesaplar): ?><p class="sip-soluk">Sipariş taramasına açık posta kutusu yok — yönetici Mail Merkezi › Hesaplar'da "Sipariş taramasına aç" kutusunu işaretlemeli.</p><?php endif; ?>
            <?php foreach ($mailHesaplar as $mh): ?>
              <div class="sip-onay-satir">✓ <?= h($mh['label']) ?> <span class="sip-soluk">(<?= h($mh['email']) ?>)</span></div>
            <?php endforeach; ?>
          <?php else: ?>
            <?php if (!$mailHesaplar): ?><p class="sip-soluk">Aktif posta kutusu yok (Mail Merkezi › Hesaplar).</p><?php endif; ?>
            <?php foreach ($mailHesaplar as $mh): ?>
              <label class="sip-onay-satir"><input type="checkbox" name="hesaplar[]" value="<?= (int)$mh['id'] ?>"<?= in_array((int)$mh['id'], $mailAyar['hesaplar'], true) ? ' checked' : '' ?>> <?= h($mh['label']) ?> <span class="sip-soluk">(<?= h($mh['email']) ?>)</span></label>
            <?php endforeach; ?>
          <?php endif; ?>
        </fieldset>
        <div class="sip-mail-gonderenler">
          <?php foreach (['siparis' => ['g_siparis', 'Sipariş + fiyat onayı (PO / Price Confirmation) gönderenleri'], 'lojistik' => ['g_lojistik', 'Lojistik (Loading List) gönderenleri'], 'odeme' => ['g_odeme', 'Ödeme avizosu (Payment advice) gönderenleri']] as $t => [$ad, $et]): ?>
            <label><?= h($et) ?>
              <textarea name="<?= h($ad) ?>" data-buyuk-harf="hayir" rows="3" maxlength="4000" autocomplete="off" spellcheck="false"><?= h(implode("\n", $mailAyar['gonderen'][$t] ?? [])) ?></textarea>
            </label>
          <?php endforeach; ?>
        </div>
        <p class="sip-soluk">Satır başına bir adres; her tür için en çok <?= (int)SIPARIS_MAIL_GONDEREN_MAX ?>. Eski Fiyat listesindeki adresler Sipariş listesine otomatik katıldı. Boş bırakılan türün düğmesi pasif kalır.</p>
        <div class="sip-yukle-alt"><button type="submit" class="btn btn-primary">Kaydet</button></div>
      </form>
      <div class="sip-mail-kesif" id="mail-kesif">
        <h3>🔎 Keşfedilen adresler</h3>
        <p class="muted">Arka plandaki otomatik tarama tüm gelen mailleri (gönderen fark etmeksizin) OGL belgesi için okur. Aşağıdakiler son <?= (int)SIPARIS_MAIL_GUN ?> günde OGL belgesi gönderen ama listede <strong>olmayan</strong> adreslerdir. Sipariş ve lojistik belgeleri listede olmasa da içe aktarılır; <strong>ödeme / kesinti</strong> belgeleri ise adres Ödeme listesine eklenene kadar Ödemeler'e yazılmaz (❓ onay bekliyor).</p>
        <?php if (!$mailKesif): ?>
          <p class="sip-soluk">Listede olmayan bir göndericiden OGL belgesi gelmedi.</p>
        <?php else: ?>
          <ul class="sip-kesif-liste">
            <?php foreach ($mailKesif as $mk): ?>
              <li<?= $mk['onay'] ? ' class="sip-kesif-onay"' : '' ?>>
                <div class="sip-kesif-adres"><code><?= h($mk['adres']) ?></code><?= $mk['onay'] ? ' <span class="sip-kesif-rozet">❓ ödeme onay bekliyor</span>' : '' ?>
                  <span class="sip-soluk"><?php $__p = []; foreach ($mk['turler'] as $__t => $__n) $__p[] = h(siparis_mail_turleri()[$__t]['etiket']) . ' ×' . (int)$__n; echo implode(' · ', $__p); ?> · son <?= h(($__z = strtotime($mk['son'])) ? date('d.m.Y', $__z) : '') ?></span></div>
                <div class="sip-kesif-dugmeler">
                  <?php foreach (array_keys($mk['turler']) as $__t): ?>
                    <form method="post" action="siparis_ayarlar.php#mail-kesif" data-sip-tek>
                      <?= sipui_csrf() ?><input type="hidden" name="islem" value="mail_kesif_ekle"><input type="hidden" name="tur" value="<?= h($__t) ?>"><input type="hidden" name="adres" value="<?= h($mk['adres']) ?>" data-buyuk-harf="hayir">
                      <button type="submit" class="btn btn-sm">+ <?= h(siparis_mail_turleri()[$__t]['etiket']) ?> listesine ekle</button>
                    </form>
                  <?php endforeach; ?>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($evrakKvHazir): ?>
  <section class="card" id="evrak-mail" aria-labelledby="sipEvrakMailBas">
    <div class="card-head"><h2 id="sipEvrakMailBas">📦 Evrak takımı mail alıcıları</h2><span class="sip-soluk">En çok <?= (int)SIPARIS_EVRAK_MAIL_MAX ?></span></div>
    <p class="muted">Evrak takımı mail taslağında Kime'ye ilk sırada eklenir (ör. gümrük/customs adresi). PO'daki Packing List adresi (packinglist… hariç) ayrıca eklenir. En çok <?= (int)SIPARIS_EVRAK_MAIL_MAX ?>.</p>
    <?php if ($sil): ?>
      <form method="post" action="siparis_ayarlar.php#evrak-mail" class="sip-form" data-sip-tek data-buyuk-harf="hayir">
        <?= sipui_csrf() ?><input type="hidden" name="islem" value="evrak_mail_ayar">
        <label>Kime adresleri (satır başına bir adres)
          <textarea name="evrak_kime" rows="3" maxlength="2600" autocomplete="off" spellcheck="false"><?= h(implode("\n", $evrakKime)) ?></textarea>
        </label>
        <div class="sip-yukle-alt"><button type="submit" class="btn btn-primary">Kaydet</button></div>
      </form>
    <?php elseif ($evrakKime): ?>
      <ul class="sip-evrak-mail-liste"><?php foreach ($evrakKime as $em): ?><li><code><?= h($em) ?></code></li><?php endforeach; ?></ul>
    <?php else: ?>
      <p class="sip-soluk">Tanımlı adres yok.</p>
    <?php endif; ?>
    <?php if (!$sil): ?><p class="sip-bilgi" role="note">Adresleri değiştirmek için siparis.delete yetkisi gerekir.</p><?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($evrakKvHazir): ?>
  <section class="card" id="pkl-mail" aria-labelledby="sipPklMailBas">
    <div class="card-head"><h2 id="sipPklMailBas">📄 PKL mail ayarları</h2><span class="sip-soluk">Alıcılar ve mail metinleri</span></div>
    <p class="muted">PKL mail taslağında PO'daki Packing List adresine EK olarak her zaman Kime / Bilgi (CC)'ye eklenir; her listede en çok <?= (int)SIPARIS_EVRAK_MAIL_MAX ?> adres. Mail metinleri sevkiyat penceresinde açılan taslağın başlangıç metnidir (orada her seferinde ayrıca düzenlenebilir). Boş bırakırsanız varsayılan metin kullanılır; <code>{ad}</code> yerine gönderenin adı yazılır.</p>
    <?php if ($sil): ?>
      <form method="post" action="siparis_ayarlar.php#pkl-mail" class="sip-form" data-sip-tek data-buyuk-harf="hayir">
        <?= sipui_csrf() ?><input type="hidden" name="islem" value="pkl_mail_ayar">
        <label>PKL — ek Kime adresleri (satır başına bir adres)
          <textarea name="pkl_kime" rows="3" maxlength="2600" autocomplete="off" spellcheck="false"><?= h(implode("\n", $pklMail['kime'])) ?></textarea>
        </label>
        <label>PKL — ek Bilgi (CC) adresleri (satır başına bir adres)
          <textarea name="pkl_bilgi" rows="3" maxlength="2600" autocomplete="off" spellcheck="false"><?= h(implode("\n", $pklMail['bilgi'])) ?></textarea>
        </label>
        <label>PKL mail metni
          <textarea name="pkl_govde" rows="7" maxlength="<?= (int)SIPARIS_MAIL_GOVDE_MAX ?>" placeholder="<?= h(SIPARIS_PKL_GOVDE_VARSAYILAN) ?>" spellcheck="false"><?= h($pklMail['govde']) ?></textarea>
        </label>
        <label>Evrak takımı mail metni
          <textarea name="evrak_govde" rows="7" maxlength="<?= (int)SIPARIS_MAIL_GOVDE_MAX ?>" placeholder="<?= h(SIPARIS_EVRAK_GOVDE_VARSAYILAN) ?>" spellcheck="false"><?= h($pklMail['evrak_govde']) ?></textarea>
        </label>
        <div class="sip-yukle-alt"><button type="submit" class="btn btn-primary">Kaydet</button></div>
      </form>
    <?php else: ?>
      <p class="sip-soluk">Ek Kime: <?= $pklMail['kime'] ? h(implode(', ', $pklMail['kime'])) : '—' ?> · ek Bilgi: <?= $pklMail['bilgi'] ? h(implode(', ', $pklMail['bilgi'])) : '—' ?></p>
      <p class="sip-bilgi" role="note">Ayarları değiştirmek için siparis.delete yetkisi gerekir.</p>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($evrakKvHazir): ?>
  <section class="card" id="invoice-ayar" aria-labelledby="sipInvAyarBas">
    <div class="card-head"><h2 id="sipInvAyarBas">🧾 Invoice ayarları</h2><span class="sip-soluk">OGL invoice</span></div>
    <p class="muted">OGL (İngiltere) invoice PDF’inde kullanılan sabit bilgiler. <strong>Menşe beyanı (REX numarası)</strong> her invoice’ta zorunludur; REX numarası boşsa PDF’te “Customs Authorisation No. ______” boş basılır ve oluştururken ayrıca onay istenir. Değerler denetim kaydına yazılmaz.</p>
    <?php if ($sil): ?>
      <form method="post" action="siparis_ayarlar.php#invoice-ayar" class="sip-form" data-sip-tek>
        <?= sipui_csrf() ?><input type="hidden" name="islem" value="invoice_ayar">
        <div class="sip-iki-kolon">
          <label>REX numarası (Customs Authorisation No.)<input type="text" name="inv_rex_no" value="<?= h($invDeger('rex_no')) ?>" maxlength="60" autocomplete="off" spellcheck="false"></label>
          <label>Varsayılan iskonto (%)<input type="text" name="inv_iskonto" value="<?= h($invIskonto) ?>" inputmode="decimal" maxlength="8" autocomplete="off" placeholder="4"></label>
        </div>
        <label>Banka adı<input type="text" name="inv_banka_ad" value="<?= h($invDeger('banka_ad')) ?>" maxlength="150" autocomplete="off"></label>
        <label>Banka adresi<input type="text" name="inv_banka_adres" value="<?= h($invDeger('banka_adres')) ?>" maxlength="250" autocomplete="off"></label>
        <div class="sip-iki-kolon">
          <label>Şube<input type="text" name="inv_sube" value="<?= h($invDeger('sube')) ?>" maxlength="150" autocomplete="off"></label>
          <label>SWIFT<input type="text" name="inv_swift" value="<?= h($invDeger('swift')) ?>" maxlength="20" autocomplete="off" spellcheck="false" autocapitalize="characters"></label>
        </div>
        <label>IBAN (EUR hesabı)<input type="text" name="inv_iban_eur" value="<?= h($invDeger('iban_eur')) ?>" maxlength="45" autocomplete="off" spellcheck="false" autocapitalize="characters"></label>
        <label>Varsayılan teslim şekli<input type="text" name="inv_teslim" value="<?= h($invDeger('teslim')) ?>" maxlength="100" autocomplete="off" placeholder="INCOTERMS 2020 DAP"></label>
        <div class="sip-yukle-alt"><button type="submit" class="btn btn-primary">Kaydet</button></div>
      </form>
    <?php else: ?>
      <ul class="sip-inv-ayar-durum">
        <?php foreach (['rex_no' => 'REX numarası', 'banka_ad' => 'Banka adı', 'iban_eur' => 'IBAN (EUR)', 'swift' => 'SWIFT', 'teslim' => 'Teslim şekli'] as $k => $et): ?>
          <li><?= $invDeger($k) !== '' ? '✓' : '✗' ?> <?= h($et) ?> <span class="sip-soluk"><?= $invDeger($k) !== '' ? 'tanımlı' : 'eksik' ?></span></li>
        <?php endforeach; ?>
      </ul>
      <p class="sip-bilgi" role="note">Ayarları görmek ve değiştirmek için siparis.delete yetkisi gerekir.</p>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($evrakKvHazir): ?>
  <section class="card" id="cari-eslestir" aria-labelledby="sipCariBagBas">
    <div class="card-head"><h2 id="sipCariBagBas">🔗 Cari kartı eşleştir</h2><span class="sip-soluk">OGL → Cari İşlemler</span></div>
    <p class="muted">OGL sipariş, fatura ve ödemelerinin Cari İşlemler modülünde bağlanacağı cari kartı seçin.</p>
    <?php if (!$cariTabloHazir): ?>
      <p class="sip-soluk" role="note">Cari İşlemler tablosu (cari_kartlar) henüz kurulu değil; tablo kurulduktan sonra cari kartı eşleştirebilirsiniz.</p>
    <?php else: ?>
      <?php if ($cariBagKart !== null): ?>
        <p class="muted">Bağlı cari: <?php if ($cariKartLinkYetki): ?><a href="cari_kartlari.php?id=<?= (int)$cariBagKart['id'] ?>"><strong><?= h($cariBagKart['kod']) ?></strong> — <?= h($cariBagKart['unvan']) ?> (<?= h($cariBagKart['para_birimi']) ?>)</a><?php else: ?><strong><?= h($cariBagKart['kod']) ?></strong> — <?= h($cariBagKart['unvan']) ?> (<?= h($cariBagKart['para_birimi']) ?>)<?php endif; ?><?= (int)$cariBagKart['aktif'] !== 1 ? ' <span class="sip-soluk">(Pasif)</span>' : '' ?></p>
      <?php elseif ($cariBagId > 0): ?>
        <p class="sip-bilgi" role="note">Kayıtlı cari kart (#<?= (int)$cariBagId ?>) bulunamadı; yeni bir kart seçin veya eşleştirmeyi kaldırın.</p>
      <?php else: ?>
        <p class="sip-soluk">Henüz cari kartı eşleştirilmedi.</p>
      <?php endif; ?>
      <?php if ($sil): ?>
        <form method="post" action="siparis_ayarlar.php#cari-eslestir" class="sip-form" data-sip-tek>
          <?= sipui_csrf() ?><input type="hidden" name="islem" value="cari_eslestir">
          <label>Cari kart
            <select name="cari_id">
              <option value="0">— Eşleştirme yok —</option>
              <?php foreach ($cariSecenekler as $ck): ?>
                <option value="<?= (int)$ck['id'] ?>"<?= (int)$ck['id'] === $cariBagId ? ' selected' : '' ?>><?= h($ck['kod'] . ' — ' . $ck['unvan'] . ' (' . $ck['para_birimi'] . ')') ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <div class="sip-yukle-alt"><button type="submit" class="btn btn-primary">Eşleştir</button></div>
        </form>
      <?php else: ?>
        <p class="sip-bilgi" role="note">Cari kartı eşleştirmek için siparis.delete yetkisi gerekir.</p>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="card" id="pkller" aria-labelledby="sipPklListBas">
    <div class="card-head"><h2 id="sipPklListBas">Son PKL'ler</h2></div>
    <?php if (!$pkller): ?><div class="empty sip-bos-kutu"><p>Henüz numaralanmış PKL yok.</p></div><?php else: ?>
      <div class="table-wrap pc-only"><table class="data-table sip-table"><thead><tr><th>Belge no</th><th>Palet aralığı</th><th>Sevkiyat</th><th>Durum</th><th>Son üretim</th></tr></thead><tbody>
        <?php foreach ($pkller as $p): ?><tr><td><strong><?= h((string)$p['belge_no']) ?></strong></td><td><?= $p['palet_bas'] !== null ? (int)$p['palet_bas'] . ' – ' . (int)$p['palet_bit'] : '—' ?></td>
          <td><a href="siparis_view.php?id=<?= (int)$p['sevkiyat_id'] ?>#pkl"><?= h((string)$p['order_ref']) ?></a></td><td><?= h(['taslak' => 'Taslak', 'uretildi' => 'Üretildi', 'yuklendi' => 'Yüklendi'][$p['durum']] ?? (string)$p['durum']) ?></td><td><?= h(sipui_zaman((string)$p['uretildi_at'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <div class="card-list mobile-only"><?php foreach ($pkller as $p): ?>
        <div class="sip-mini-kart"><div class="sip-mini-ust"><strong><?= h((string)$p['belge_no']) ?></strong><a href="siparis_view.php?id=<?= (int)$p['sevkiyat_id'] ?>#pkl"><?= h((string)$p['order_ref']) ?></a></div>
          <div class="sip-soluk">Palet <?= $p['palet_bas'] !== null ? (int)$p['palet_bas'] . '–' . (int)$p['palet_bit'] : '—' ?> · <?= h(['taslak' => 'Taslak', 'uretildi' => 'Üretildi', 'yuklendi' => 'Yüklendi'][$p['durum']] ?? (string)$p['durum']) ?> · <?= h(sipui_zaman((string)$p['uretildi_at'])) ?></div></div>
      <?php endforeach; ?></div>
    <?php endif; ?>
  </section>

  <section class="card" id="profiller" aria-labelledby="sipProfBas">
    <div class="card-head"><h2 id="sipProfBas">Üretici / kalıntı profilleri</h2>
      <?php if ($yaz): ?><button type="button" class="btn btn-primary btn-sm" data-sip-ac="sipProfilDuzenle" data-sip-doldur="<?= sipui_json_attr(['profil_id' => '', '_yazi:profil_baslik' => 'Yeni profil', 'aktif' => true, 'ad' => '', 'uretici_adi' => '', 'ggn' => '', 'tarla_kodu' => '', 'izlenebilirlik_kodu' => '', 'kalinti_rapor_no' => '', 'kalinti_tarihi' => '', 'lab_adi' => '']) ?>">+ Yeni profil</button><?php endif; ?></div>
    <p class="muted">PKL'de V–AB alanlarını tek seçimle doldurur. Profil değerleri denetim kaydına yazılmaz.</p>
    <?php if (!$profiller): ?><div class="empty sip-bos-kutu"><p>Henüz profil yok.</p></div><?php else: ?>
      <div class="table-wrap pc-only"><table class="data-table sip-table"><thead><tr><th>Ad</th><th>Üretici</th><th>GGN</th><th>Kalıntı rapor</th><th>Laboratuvar</th><th>Durum</th><th class="actions-col"></th></tr></thead><tbody>
        <?php foreach ($profiller as $p): ?><tr>
          <td><strong><?= h((string)$p['ad']) ?></strong></td><td><?= h((string)$p['uretici_adi']) ?></td><td><?= h((string)$p['ggn']) ?></td>
          <td><?= h((string)$p['kalinti_rapor_no']) ?> <span class="sip-soluk"><?= h(sipui_tarih($p['kalinti_tarihi'])) ?></span></td><td><?= h((string)$p['lab_adi']) ?></td>
          <td><?= (int)$p['aktif'] === 1 ? 'Aktif' : '<span class="sip-soluk">Pasif</span>' ?></td>
          <td class="actions-col"><?php if ($yaz): ?><button type="button" class="btn btn-sm" data-sip-ac="sipProfilDuzenle" data-sip-doldur="<?= sipui_json_attr($profilVeri($p)) ?>">✎ Düzenle</button><?php endif; ?>
            <?php if ($sil): ?><form method="post" action="siparis_ayarlar.php" class="sip-satir-form" data-sip-onay="Profil silinsin mi?"><?= sipui_csrf() ?><input type="hidden" name="islem" value="profil_sil"><input type="hidden" name="profil_id" value="<?= (int)$p['id'] ?>"><button type="submit" class="btn btn-sm btn-danger">Sil</button></form><?php endif; ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <div class="card-list mobile-only"><?php foreach ($profiller as $p): ?>
        <div class="sip-mini-kart"><div class="sip-mini-ust"><strong><?= h((string)$p['ad']) ?></strong><span class="sip-soluk"><?= (int)$p['aktif'] === 1 ? 'Aktif' : 'Pasif' ?></span></div>
          <div class="sip-soluk"><?= h((string)$p['uretici_adi']) ?> · GGN <?= h((string)$p['ggn']) ?></div>
          <div class="sip-mini-eylem"><?php if ($yaz): ?><button type="button" class="btn btn-sm" data-sip-ac="sipProfilDuzenle" data-sip-doldur="<?= sipui_json_attr($profilVeri($p)) ?>">✎ Düzenle</button><?php endif; ?>
            <?php if ($sil): ?><form method="post" action="siparis_ayarlar.php" class="sip-satir-form" data-sip-onay="Profil silinsin mi?"><?= sipui_csrf() ?><input type="hidden" name="islem" value="profil_sil"><input type="hidden" name="profil_id" value="<?= (int)$p['id'] ?>"><button type="submit" class="btn btn-sm btn-danger">Sil</button></form><?php endif; ?></div></div>
      <?php endforeach; ?></div>
    <?php endif; ?>
  </section>

  <?php if ($yaz): ?>
  <div class="pm-overlay" id="sipProfilDuzenle" hidden role="dialog" aria-modal="true" aria-labelledby="sipProfilDBas">
    <div class="pm-dialog">
      <form method="post" action="siparis_ayarlar.php" data-sip-tek>
        <div class="pm-header"><h2 class="pm-title" id="sipProfilDBas" data-sip-yazi="profil_baslik">Profil</h2><button type="button" class="pm-close" data-sip-kapat aria-label="Kapat">✕</button></div>
        <div class="pm-body sip-form">
          <?= sipui_csrf() ?><input type="hidden" name="islem" value="profil_kaydet"><input type="hidden" name="profil_id" value="">
          <label>Profil adı<input type="text" name="ad" required maxlength="100" autocomplete="off"></label>
          <label>Üretici (V)<input type="text" name="uretici_adi" maxlength="150" autocomplete="off"></label>
          <div class="sip-iki-kolon">
            <label>GGN (W)<input type="text" name="ggn" inputmode="numeric" maxlength="20" autocomplete="off"></label>
            <label>Tarla kodu (X)<input type="text" name="tarla_kodu" maxlength="50" autocomplete="off"></label>
          </div>
          <label>İzlenebilirlik kodu (Y)<input type="text" name="izlenebilirlik_kodu" maxlength="60" autocomplete="off"></label>
          <div class="sip-iki-kolon">
            <label>Kalıntı rapor no (Z)<input type="text" name="kalinti_rapor_no" maxlength="60" autocomplete="off"></label>
            <label>Rapor tarihi (AA)<input type="date" name="kalinti_tarihi"></label>
          </div>
          <label>Laboratuvar (AB)<input type="text" name="lab_adi" maxlength="150" autocomplete="off"></label>
          <label class="sip-onay-satir"><input type="checkbox" name="aktif" value="1" checked> Aktif (PKL listesinde görünür)</label>
        </div>
        <div class="pm-footer"><button type="button" class="btn" data-sip-kapat>Vazgeç</button><button type="submit" class="btn btn-primary">Kaydet</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php
siparis_scripts();
render_footer();
