<?php
// =========================================================
// whatsapp_beyan_aktar.php — WhatsApp Beyan (v683: eski "WhatsApp Veri Çek" + "WhatsApp Dinleyici" TEK sayfa)
//
// Şirket sunucusundaki dinleyici (SEBO Köprü › WhatsApp sekmesi; tools/wa_dinleyici) seçili gruplardaki beyan mesajlarını
// yakalar, yapay zekâ ile ayrıştırır ve cw_bridge_messages'a "inceleme bekliyor" olarak düşürür. İnsan burada inceler ve
// onaylarsa beyan taslağı açılır (HKS'ye bildirim gitmez). Chrome eklentisi ve eski Evolution "WhatsApp Senkron" kaldırıldı.
//
// Sekmeler (?sekme=):
//   mesajlar  — inceleme kuyruğu (?durum=, ?incele=ID)        kapı whatsapp_mesaj_can()  (= can_beyan('read'))
//   dinleyici — durum/QR, gruplar + tetik, dinleyici kaydı      kapı wa_dinleyici_can('read'); yazma wa_dinleyici_can('edit')
//   ayarlar   — dinleyici anahtarı, kime düşer, yapay zekâ      yalnız yönetici (wa_dinleyici_yonet_can)
// Sayfa kapısı whatsapp_sayfa_can() (menü ile AYNI). Taslak onayı ayrıca can_beyan('create').
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/config/wa_dinleyici_core.php';   // chrome_whatsapp_bridge.php'yi de yükler
require_once __DIR__ . '/config/whatsapp_core.php';
require_once __DIR__ . '/config/whatsapp_beyan_ui.php';

$auth_user = require_login();
if (!whatsapp_sayfa_can()) forbidden();

$pdo = db();
$uid = (int)($auth_user['id'] ?? 0);
$mesajCan = whatsapp_mesaj_can();
$dinCan = wa_dinleyici_can('read');
$dinEdit = wa_dinleyici_can('edit');
$yonet = wa_dinleyici_yonet_can();
$taslakCan = can_beyan('create');
$yonetici = function_exists('is_admin') && is_admin();

$sekmeler = array_filter([
    'mesajlar'  => $mesajCan ? 'Mesajlar' : null,
    'dinleyici' => $dinCan ? 'Dinleyici' : null,
    'ayarlar'   => $yonet ? 'Ayarlar' : null,
]);
$sekme = (string)($_GET['sekme'] ?? '');
if (isset($_GET['incele']) || isset($_POST['bridge_message_id'])) $sekme = 'mesajlar';
if (!isset($sekmeler[$sekme])) $sekme = (string)array_key_first($sekmeler);
if (!isset($sekmeler[$sekme])) forbidden();

cw_bridge_ensure_schema($pdo);   // köprü tablolarını kendisi kurar (eski davranış)
$hazir = wa_dinleyici_hazir($pdo);
$yeniAnahtar = null;
$incHatalar = [];
$incId = $mesajCan ? (int)($_GET['incele'] ?? $_POST['bridge_message_id'] ?? 0) : 0;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check($_POST['csrf'] ?? null);
    $op = (string)($_POST['op'] ?? '');
    // Yetki try DIŞINDA (forbidden() yakalanmasın): işlem → kapı.
    $kapi = [
        'approve_draft' => $mesajCan && $taslakCan,
        'durum' => $hazir && $dinEdit, 'grup' => $hazir && $dinEdit, 'yeniden_dene' => $hazir && $dinEdit,
        'kullanici' => $hazir && $yonet, 'anahtar_uret' => $hazir && $yonet,
        'ai_ayar' => $yonet,
        'resim_ayar' => $yonet,   // v686: resimden araç bilgisi okuma (yalnız yönetici)
    ];
    if (!isset($kapi[$op])) { set_flash('error', 'Bilinmeyen işlem.'); header('Location: ' . WAB_URL); exit; }
    if (!$kapi[$op]) forbidden();

    if ($op === 'approve_draft') {
        $msgId = (int)($_POST['bridge_message_id'] ?? 0);
        $fields = is_array($_POST['f'] ?? null) ? $_POST['f'] : [];
        // Sahiplik: ekrandaki kapsamla AYNI kural — yönetici değilse yalnız kendi kuyruğundaki mesaj.
        if ($msgId > 0 && !$yonetici) {
            $sst = $pdo->prepare('SELECT 1 FROM cw_bridge_messages WHERE id = ? AND user_id = ? LIMIT 1');
            $sst->execute([$msgId, $uid]);
            if (!$sst->fetchColumn()) forbidden();
        }
        // v690: çok ürünlü mesajda inceleme ekranı ürünleri kalem kartı olarak gönderir (k[N][alan]); kullanıcı düzelttiği
        // kalemler sunucuda beyan_kalem_listesi_dogrula ile doğrulanır (BÜYÜK HARF, HKS eşleme, net ≤ brüt) — tablo kurulu
        // değilse ≥2 kalem 409 ile reddedilir (birleşik adla tek satır AÇILMAZ).
        // v644 (eski yol): kalem kartı gönderilmediyse kalemler sunucuda saklı AI sonucundan alınır.
        $kalemler = null;
        if (isset($_POST['kalemli'])) {
            $kalemler = beyan_kalem_ek_oku($_POST['k'] ?? []);   // boşsa [] → çekirdek "en az bir ürün" hatası verir
        } elseif ($msgId > 0 && function_exists('beyan_kalem_hazir') && beyan_kalem_hazir($pdo)) {
            $kst = $pdo->prepare('SELECT ai_result_json FROM cw_bridge_messages WHERE id = ? LIMIT 1');
            $kst->execute([$msgId]);
            $kai = json_decode((string)$kst->fetchColumn(), true);
            $kit = is_array($kai['items'] ?? null) ? $kai['items'] : (is_array($kai['form_fields']['items'] ?? null) ? $kai['form_fields']['items'] : []);
            if (count($kit) >= 2) $kalemler = array_values($kit);
        }
        $res = $kalemler === []
            ? ['ok' => false, 'errors' => ['En az bir ürün kalemi girilmelidir.']]
            : (isset($_POST['kalemli']) && is_array($_POST['k'] ?? null) && count($_POST['k']) > BEYAN_KALEM_MAX
                ? ['ok' => false, 'errors' => ['Bir beyanda en fazla ' . BEYAN_KALEM_MAX . ' ürün olabilir.']]   // fazlası sessizce düşmesin
            : cw_bridge_create_beyan_draft($pdo, $fields, $auth_user, $msgId > 0 ? $msgId : null, true, $kalemler));
        if ($res['ok']) {
            set_flash('success', 'Beyan taslağı #' . (int)$res['declaration_id'] . ' açıldı (WhatsApp kaynaklı).');
            header('Location: ' . (string)$res['view_url']);
            exit;
        }
        $incHatalar = $res['errors'] ?? ['Taslak açılamadı.'];
        $incId = $msgId;
    } else {
        $git = WAB_URL . '?sekme=dinleyici';
        try {
            if ($op === 'durum') {
                $d = (string)($_POST['durum'] ?? '');
                wa_dinleyici_durum_ayarla($pdo, $d, $uid);
                set_flash('success', $d === 'calis' ? 'İşleme başlatıldı: seçili gruplardaki beyan mesajları ayrıştırılacak.' : 'İşleme durduruldu: yeni mesaj işlenmez.');
            } elseif ($op === 'grup') {
                wa_dinleyici_grup_ayarla($pdo, (int)($_POST['grup_id'] ?? 0), !empty($_POST['aktif']), (string)($_POST['tetik'] ?? ''), $uid);
                set_flash('success', 'Grup ayarı kaydedildi.');
                $git .= '#gruplar';
            } elseif ($op === 'yeniden_dene') {
                $s = wa_dinleyici_yeniden_dene($pdo, (int)($_POST['kayit_id'] ?? 0), $uid);
                set_flash($s['durum'] === 'hata' ? 'error' : 'success', $s['durum'] === 'hata' ? 'Yeniden denendi, yine hata verdi.' : 'Mesaj yeniden ayrıştırıldı.');
                $git .= '#kayit';
            } elseif ($op === 'kullanici') {
                $git = WAB_URL . '?sekme=ayarlar#baglanti';
                wa_dinleyici_kullanici_ayarla($pdo, (int)($_POST['kullanici_id'] ?? 0), $uid);
                set_flash('success', 'Mesajların düşeceği kullanıcı kaydedildi.');
            } elseif ($op === 'anahtar_uret') {
                $git = WAB_URL . '?sekme=ayarlar#baglanti';
                $yeniAnahtar = wa_dinleyici_anahtar_uret($pdo, $uid);   // bir kez gösterilir; yönlendirme YOK
                $sekme = 'ayarlar';
            } elseif ($op === 'ai_ayar') {
                $git = WAB_URL . '?sekme=ayarlar#yapay-zeka';
                wa_ai_ayar_kaydet($pdo, (string)($_POST['ai_saglayici'] ?? ''), (string)($_POST['ai_api_key'] ?? ''), !empty($_POST['ai_sil']), $uid,
                    (string)($_POST['ai_yedek_api_key'] ?? ''), !empty($_POST['ai_yedek_sil']));
                set_flash('success', 'Yapay zekâ ayarı kaydedildi.');
            } elseif ($op === 'resim_ayar') {
                $git = WAB_URL . '?sekme=ayarlar#resim';
                $acik = !empty($_POST['resim_okuma']);
                wa_dinleyici_resim_ayarla($pdo, $acik, $uid);
                set_flash('success', $acik ? 'Resim okuma açıldı: dinlenen gruplardaki araç resimleri okunacak.' : 'Resim okuma kapatıldı.');
            }
        } catch (InvalidArgumentException | RuntimeException $e) {
            if ($e instanceof PDOException) throw $e;
            set_flash('error', $e->getMessage());
        }
        if ($yeniAnahtar === null) { header('Location: ' . $git); exit; }
    }
}

// ── Veri ──────────────────────────────────────────────
$ayar = $hazir ? (wa_dinleyici_ayar($pdo) ?? []) : [];
$c = ['hazir' => $hazir, 'ayar' => $ayar];

if ($sekme === 'mesajlar') {
    // Kapsam: yönetici tümünü, diğerleri yalnız kendi kuyruğunu görür (dinleyici mesajları "kime düşer" kullanıcısına yazılır).
    $kapsam = $yonetici ? '' : ' WHERE m.user_id = ?';
    $kp = $yonetici ? [] : [$uid];
    $sayilar = [];
    $sst = $pdo->prepare('SELECT m.status, COUNT(*) AS n FROM cw_bridge_messages m' . $kapsam . ' GROUP BY m.status');
    $sst->execute($kp);
    foreach ($sst->fetchAll(PDO::FETCH_ASSOC) as $r) $sayilar[(string)$r['status']] = (int)$r['n'];
    $suzgec = (string)($_GET['durum'] ?? 'parsed');
    if ($suzgec !== 'hepsi' && !isset(wab_mesaj_durumlari()[$suzgec])) $suzgec = 'parsed';
    $limit = 100;
    $kosul = $kapsam;
    $p = $kp;
    if ($suzgec !== 'hepsi') { $kosul .= ($kosul === '' ? ' WHERE ' : ' AND ') . 'm.status = ?'; $p[] = $suzgec; }
    $mst = $pdo->prepare('SELECT m.id, m.chat_name, m.sender_name, m.message_timestamp, m.created_at, m.raw_text, m.error_message,
            m.reference_key, m.ai_confidence, m.status, m.declaration_id
        FROM cw_bridge_messages m' . $kosul . ' ORDER BY m.id DESC LIMIT ' . $limit);
    $mst->execute($p);
    $c += ['sayilar' => $sayilar, 'suzgec' => $suzgec, 'limit' => $limit, 'mesajlar' => $mst->fetchAll(PDO::FETCH_ASSOC)];

    $inc = null;
    if ($incId > 0) {
        $rst = $pdo->prepare('SELECT * FROM cw_bridge_messages WHERE id = ?' . ($yonetici ? '' : ' AND user_id = ?') . ' LIMIT 1');
        $rst->execute($yonetici ? [$incId] : [$incId, $uid]);
        $satir = $rst->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($satir) {
            $ai = json_decode((string)($satir['ai_result_json'] ?? ''), true);
            if (!is_array($ai)) $ai = [];
            $aiAlan = is_array($ai['form_fields'] ?? null) ? $ai['form_fields'] : [];
            $deg = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && is_array($_POST['f'] ?? null) ? array_merge($aiAlan, $_POST['f']) : $aiAlan;
            if (empty($deg['raw_text'])) $deg['raw_text'] = (string)$satir['raw_text'];
            if (empty($deg['status'])) $deg['status'] = 'taslak';
            // v690: çok ürünlü mesaj → kalem kartları. Hata sonrası (POST) kullanıcının düzelttiği kalemler korunur.
            $kalemListe = null;
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['kalemli'])) {
                $kalemListe = beyan_kalem_ek_oku($_POST['k'] ?? []) ?: [[]];
            } else {
                $aiKalem = is_array($ai['items'] ?? null) ? $ai['items'] : (is_array($aiAlan['items'] ?? null) ? $aiAlan['items'] : []);
                if (count($aiKalem) >= 2) $kalemListe = array_values(array_filter($aiKalem, 'is_array'));
            }
            $inc = [
                'kalemler' => $kalemListe, 'kalem_hazir' => function_exists('beyan_kalem_hazir') && beyan_kalem_hazir($pdo),
                'satir' => $satir, 'ai' => $ai, 'degerler' => $deg, 'hatalar' => $incHatalar, 'taslak_can' => $taslakCan,
                'schema' => cw_bridge_beyan_schema($pdo, true),
                'ref_uyari' => cw_bridge_find_reference_warnings($pdo, (string)($deg['party_no'] ?? $satir['reference_key'] ?? ''), (int)$satir['id']),
            ];
        } else {
            set_flash('error', 'Mesaj bulunamadı ya da size ait değil.');
        }
    }
    $c['inceleme'] = $inc;
} elseif ($sekme === 'dinleyici') {
    $istemci = (string)($ayar['istemci_durum'] ?? '');
    $baglanti = $hazir ? wa_dinleyici_baglanti($ayar) : 'yok';
    $kd = wa_dinleyici_mesaj_durumlari();
    $kSuz = (string)($_GET['kayit'] ?? '');
    if ($kSuz !== '' && !isset($kd[$kSuz])) $kSuz = '';
    $servisId = (int)($ayar['kullanici_id'] ?? 0);
    $c += [
        'edit' => $dinEdit,
        'baglanti' => $baglanti,
        'qr' => $hazir ? wa_dinleyici_qr($ayar) : '',
        'calisiyor' => ($ayar['durum_istek'] ?? 'dur') === 'calis',
        'gruplar' => $hazir ? wa_dinleyici_gruplar($pdo) : [],
        'sayilar' => $hazir ? wa_dinleyici_sayilar($pdo) : [],
        'suzgec' => $kSuz,
        'kayitlar' => $hazir ? wa_dinleyici_mesajlar($pdo, $kSuz, 100) : [],
        // İncele: Mesajlar sekmesi açık VE kayıt bu kullanıcının kuyruğunda (yönetici hepsini görür).
        'inceleyebilir' => $mesajCan && ($yonetici || ($servisId > 0 && $servisId === $uid)),
        'yenile' => $hazir && $baglanti === 'canli' && in_array($istemci, ['QR_BEKLIYOR', 'BASLIYOR', 'DOGRULANDI'], true),
    ];
} else {   // ayarlar (yalnız yönetici)
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $yol = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    require_once __DIR__ . '/config/sebo_kopru_core.php';
    $c += [
        'yeni_anahtar' => $yeniAnahtar,
        'anahtar_kaynak' => $hazir ? wa_dinleyici_anahtar_kaynak($pdo) : 'yok',
        'uc_adres' => ($host !== '' ? 'https://' . $host . $yol : 'https://asya.scai.tr') . '/api_whatsapp_dinleyici.php',
        'servis_id' => (int)($ayar['kullanici_id'] ?? 0),
        'kullanicilar' => $hazir ? $pdo->query('SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name, username')->fetchAll(PDO::FETCH_ASSOC) : [],
        'ai' => wa_ai_ayar_oku($pdo),
        'resim' => [
            'kolon' => $hazir && wa_dinleyici_resim_kolon_var($pdo),
            'acik' => (int)($ayar['resim_okuma'] ?? 0) === 1,
            'gemini' => cw_bridge_gemini_servisi($pdo) !== null,
        ],
        'kopru_paket' => sebo_kopru_hazir($pdo) && sebo_kopru_yonet_can(),   // paket indirme sebo_esleme.php'nin kendi kapısıyla aynı
    ];
}

render_header('WhatsApp Beyan');
echo '<link rel="stylesheet" href="assets/wa_dinleyici.css?v=' . h(APP_SURUM) . '">';
?>
<div class="page-head">
  <div>
    <h1>WhatsApp Beyan</h1>
    <p class="muted">Şirket sunucusundaki dinleyici seçili WhatsApp gruplarındaki beyan mesajlarını yakalar ve yapay zekâ ile ayrıştırır; siz inceleyip onaylayınca beyan taslağı açılır.</p>
  </div>
  <?php if ($mesajCan): ?><div class="page-head-actions"><a class="btn" href="beyanlar.php">Beyanlar</a></div><?php endif; ?>
</div>
<?php if (count($sekmeler) > 1): ?>
<nav class="wad-suzgec wab-sekmeler" aria-label="Sekmeler">
  <?php foreach ($sekmeler as $k => $et): ?>
    <a class="pill <?= $k === $sekme ? 'active' : '' ?>" href="<?= WAB_URL ?>?sekme=<?= h($k) ?>"<?= $k === $sekme ? ' aria-current="page"' : '' ?>><?= h($et) ?></a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php render_flash();

if ($sekme === 'mesajlar') {
    if ($c['inceleme'] !== null) wab_inceleme_karti($c['inceleme']);
    wab_mesajlar_sekme($c);
} elseif ($sekme === 'dinleyici') {
    wab_dinleyici_sekme($c);
} else {
    wab_ayarlar_sekme($c);
}

if (($c['qr'] ?? '') !== ''): ?><script src="halkayit/qrcode.js?v=<?= h(APP_SURUM) ?>"></script><?php endif; ?>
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
