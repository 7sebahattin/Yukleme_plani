<?php
// =========================================================
// scripts/mail_ui_render.php — Mail Merkezi sayfalarını TARAYICI testi için HTML dosyalarına basar.
//   MAIL_UI_OUT=/tmp/mail-ui php scripts/mail_ui_render.php
//   MAIL_UI_OUT=/tmp/mail-ui node scripts/mail_ui_smoke.js
// Bellek içi SQLite + stub auth; üretim style.css + mail.css satır içi (file:// altında ölçülebilsin).
// Canlı DB'ye dokunmaz. (bottomnav_render.php deseni.)
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
require_once $ROOT . '/config/mail_imap.php';
require_once $ROOT . '/config/mail_mime.php';
require_once $ROOT . '/config/mail_sync.php';
require_once $ROOT . '/config/mail_view.php';
require_once $ROOT . '/config/siparis_mail.php';
require_once $ROOT . '/config/mail_smtp.php';
require_once $ROOT . '/config/mail_outbox.php';
require_once $ROOT . '/config/mail_beyan.php';
require_once $ROOT . '/config/mail_yaz.php';
require_once $ROOT . '/config/mail_webmail.php';

$OUT = getenv('MAIL_UI_OUT') ?: (sys_get_temp_dir() . '/mail-ui-test');
@mkdir($OUT, 0777, true);
$OUT = realpath($OUT);
ini_set('session.save_path', sys_get_temp_dir());
ini_set('session.use_cookies', '0');
session_start();

$db = db();
mail_test_diger_tablolar($db); mail_test_sema_kur($db); mail_test_anahtar_kur();
$db->exec("CREATE TABLE material_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, type TEXT, is_active INT DEFAULT 1, color TEXT)");
$db->exec("INSERT INTO material_definitions (name, type, color) VALUES ('MERKEZ DEPO', 'depo', '#16a34a')");

foreach (['info@asya.com' => 'Asya Info', 'satis@asya.com' => 'Asya Satış'] as $e => $l) {
    mail_hesap_kaydet(['label' => $l, 'email' => $e, 'imap_host' => 'i.test.com', 'imap_user' => $e, 'imap_pass' => 'p-imap-1', 'smtp_host' => 's.test.com', 'smtp_user' => $e, 'smtp_pass' => 'p-smtp-1'], null, 1, $db);
}
// Şirket içi model (2026-12-20): mail.read olan herkes iki AKTİF hesabı da görür. Webmail şeması (v2): klasör ağacı (roller + özel klasörler)
mail_test_v2_kur($db);
foreach ([1 => ['OGL', 'OGL DE', 'OGL DE/2026'], 2 => ['Frugro 2026-2027']] as $hid => $ozel) {
    $hesap = $db->query("SELECT * FROM mail_accounts WHERE id = $hid")->fetch(PDO::FETCH_ASSOC);
    $liste = [];
    foreach (['INBOX' => null, 'Drafts' => '\\Drafts', 'Sent' => '\\Sent', 'Junk' => '\\Junk', 'Trash' => '\\Trash', 'Archive' => '\\Archive'] as $ad => $su) $liste[] = ['ad' => $ad, 'ayirac' => '/', 'ozel' => $su, 'secilebilir' => true];
    foreach ($ozel as $ad) $liste[] = ['ad' => $ad, 'ayirac' => '/', 'ozel' => null, 'secilebilir' => true];
    mail_klasor_kaydet($db, $hesap, $liste, '2026-12-01 09:00:00');
}

function ekle(array $o): int {
    global $db;
    $o += ['acc' => 1, 'uid' => random_int(1000, 999999), 'subject' => 'Konu', 'from' => 'Ivan Petrov', 'addr' => 'ivan@musteri.ru', 'tarih' => date('Y-m-d H:i:s'),
        'body' => 'Gövde', 'html' => null, 'okundu' => 0, 'ek' => null, 'trunc' => 0, 'folder' => 'INBOX', 'yildiz' => 0];
    $db->prepare("INSERT INTO mail_messages (account_id, folder, uidvalidity, uid, message_id_hash, subject, from_name, from_addr, received_at, body_text, body_html_safe, is_read, attachments_json, has_attachments, to_addrs, cc_addrs, body_truncated, flagged)
        VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '[]', ?, ?)")
        ->execute([$o['acc'], $o['folder'], $o['uid'], sha1(uniqid('', true)), $o['subject'], $o['from'], $o['addr'], $o['tarih'], $o['body'], $o['html'], $o['okundu'],
            $o['ek'] ? json_encode($o['ek']) : null, $o['ek'] ? 1 : 0, json_encode([['name' => 'Asya', 'email' => 'info@asya.com']]), $o['trunc'], $o['yildiz']]);
    return (int)$db->lastInsertId();
}
$kimler = ['Ivan Petrov', 'Hans Müller', 'Çağlar Şahin', 'Maria Gonzalez-Fernandez-De-La-Cruz', 'Ahmed Al-Rashid'];
for ($i = 0; $i < 14; $i++) {
    ekle(['subject' => ['Order 4411 — payment confirmation and loading schedule for next week', 'Re: Offer', 'Fatura', 'Reklamation Nr. 7', 'Заказ №12 — подтверждение'][$i % 5],
        'from' => $kimler[$i % 5], 'okundu' => $i % 3 === 0 ? 1 : 0, 'tarih' => date('Y-m-d H:i:s', time() - $i * 7200), 'yildiz' => $i === 2 ? 1 : 0,
        'body' => str_repeat('Lorem ipsum dolor sit amet, consectetur adipiscing elit. ', 4), 'acc' => $i % 2 ? 2 : 1,
        'ek' => $i === 1 ? [['part' => '2', 'filename' => 'invoice.pdf', 'mime' => 'application/pdf', 'size' => 123456, 'inline' => false, 'cid' => null, 'cte' => 'base64']] : null]);
}
for ($i = 0; $i < 3; $i++) ekle(['subject' => 'OGL DE haftalık sipariş ' . ($i + 1), 'from' => 'OGL Einkauf', 'folder' => 'OGL DE', 'okundu' => $i > 0 ? 1 : 0]);
ekle(['subject' => 'Çöpe atılmış eski teklif', 'folder' => 'Trash', 'okundu' => 1]);
ekle(['subject' => 'Gönderilen: Proforma', 'folder' => 'Sent', 'okundu' => 1, 'from' => 'Asya', 'addr' => 'info@asya.com']);
$guvenliHtml = mail_html_sanitize('<p style="color:#1a1a1a">Dear <b>partner</b>,</p><p>Please see the <a href="https://example.com/x">details</a>.</p><table style="width:100%"><tr><td>Item</td><td>12 pallets</td></tr></table><img src="https://track.example.net/p.gif" alt="logo" width="200"><blockquote>On Monday you wrote: thanks.</blockquote>');
$ID_HTML = ekle(['subject' => 'HTML mail — remote image blocked', 'html' => $guvenliHtml, 'body' => 'Dear partner, Please see the details.',
    'ek' => [['part' => '2', 'filename' => 'packing-list.xlsx', 'mime' => 'application/vnd.ms-excel', 'size' => 54321, 'inline' => false, 'cid' => null, 'cte' => 'base64'],
             ['part' => '3', 'filename' => 'setup.exe', 'mime' => 'application/octet-stream', 'size' => 999, 'inline' => false, 'cid' => null, 'cte' => 'base64']]]);
$ID_DUZ = ekle(['subject' => 'Order confirmation', 'body' => "Hello,\nthe order is confirmed.\n<b>satır</b>"]);
// Savunma derinliği: temizleyicinin atlandığı VARSAYIMIYLA ham zararlı HTML doğrudan saklı → iframe sandbox + CSP yine korumalı olmalı.
$ID_XSS = ekle(['subject' => 'SAKLI XSS DENEMESİ', 'html' => '<p>zararlı</p><script>window.__pwned=1</script><img src=x onerror="window.__pwned=2"><a id="jslink" href="javascript:window.__pwned=3">tıkla</a><iframe srcdoc="<script>parent.__pwned=4</script>"></iframe><form action="https://evil.example/" method="post"><button id="f">gönder</button></form>', 'body' => 'x']);
$ID_UZUN = ekle(['subject' => str_repeat('Çok uzun konu satırı ', 12), 'from' => 'Maria Gonzalez-Fernandez-De-La-Cruz-Y-Fernandez', 'body' => str_repeat('uzunkelime', 30) . "\n" . str_repeat('Satır satır metin. ', 80), 'trunc' => 1]);
$ID_COP = (int)$db->query("SELECT id FROM mail_messages WHERE folder = 'Trash' LIMIT 1")->fetchColumn();
$K_OGL = (int)$db->query("SELECT id FROM mail_folders WHERE account_id = 1 AND name = 'OGL DE'")->fetchColumn();

// Giden kutusu kayıtları: taslak / belirsiz / hatalı / gönderilen — uzun adres + zararlı görünümlü metin.
function giden(string $durum, array $o = []): int {
    global $db, $ID_HTML;
    static $n = 0; $n++;
    $o += ['to' => 'ivan.petrov@musteri-firma-with-a-very-long-domain-name.example.ru', 'subject' => 'Re: HTML mail — remote image blocked',
        'body_out' => "Merhaba Ivan,\n\nSiparişiniz 12 palet olarak pazartesi günü yola çıkıyor.\n<img src=x onerror=\"window.__p=3\"> <script>window.__p=2</script> " . str_repeat('UzunUzunUzunUzunKelime ', 15)];
    $db->prepare("INSERT INTO mail_outbox (account_id, in_reply_to_msg_id, idempotency_key, status, to_addr, to_addrs, subject, body_tr, body_out, quote_text, quote_original, content_hash, out_message_id, approved_by, last_error, kind, created_at, updated_at, sent_at)
        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, 'reply', '2026-10-06 10:00:00', '2026-10-06 10:05:00', ?)")
        ->execute([$ID_HTML, 'k' . str_pad((string)$n, 20, '0'), $durum, $o['to'], json_encode([['name' => '', 'email' => $o['to']]]), $o['subject'], $o['body_out'], $o['body_out'], "On Mon, 05 Oct 2026 10:00, Ivan <ivan@musteri.ru> wrote:\n> Where is my order?", hash('sha256', "h$n"),
            in_array($durum, ['approved', 'sending', 'sent', 'unknown', 'failed'], true) ? "<abc.$n@asya.com>" : null, in_array($durum, ['approved', 'sending', 'sent', 'unknown', 'failed'], true) ? 2 : null,
            $durum === 'failed' ? 'SMTP kimlik doğrulama başarısız' : ($durum === 'unknown' ? 'Mesaj gönderildi ancak sunucunun son yanıtı alınamadı' : null), $durum === 'sent' ? '2026-10-06 10:04:00' : null]);
    return (int)$db->lastInsertId();
}
$G_UNK = giden('unknown'); $G_FAIL = giden('failed'); $G_SENT = giden('sent'); $G_DRAFT = giden('draft', ['subject' => 'Taslak: fiyat teklifi']);
$db->prepare('UPDATE mail_outbox SET created_by = 2 WHERE id = ?')->execute([$G_DRAFT]);   // taslak yalnız yazanına: sayfalar uid 2 ile çizilir

$PERMS = ['mail.read', 'mail.reply']; $UID = 2;
$cssBase = file_get_contents($ROOT . '/assets/style.css');
$cssMail = file_get_contents($ROOT . '/assets/mail.css');
$fileRoot = 'file://' . $ROOT . '/';

function basla_sayfa(array $get, string $ad, bool $yonetici = false, array $perms = ['mail.read', 'mail.reply', 'mail.send'], int $uid = 2, string $dosya = 'mail.php'): string {
    global $ROOT, $cssBase, $cssMail, $fileRoot, $PERMS, $IS_ADMIN, $UID;
    $PERMS = $perms; $IS_ADMIN = $yonetici; $UID = $uid;
    nav_mail_okunmamis(true);   // okunmamış rozeti istek başına önbelleklenir; sayfalar arası yetki/kullanıcı değişir
    $src = (string)file_get_contents($ROOT . '/' . $dosya);
    $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth|mail_core|mail_imap|mail_mime|mail_sync|mail_view|siparis_mail|mail_smtp|mail_outbox|mail_yaz|mail_webmail|mail_klasor|mail_beyan)\.php';\s*$/m", '', $src);
    $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
    $tmp = sys_get_temp_dir() . '/mail_ui_render_' . getmypid() . '.php';
    file_put_contents($tmp, $src);
    $_GET = $get; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['PHP_SELF'] = '/' . $dosya;
    ob_start();
    try { include $tmp; } catch (Throwable $e) { ob_end_clean(); throw $e; } finally { @unlink($tmp); }
    $html = (string)ob_get_clean();
    $html = preg_replace_callback('#<link rel="stylesheet" href="[^"]*assets/style\.css\?v=\d+">#', fn() => "<style data-kaynak=\"style.css\">\n$cssBase\n</style>", $html, 1, $n1);
    $html = preg_replace_callback('#<link rel="stylesheet" href="assets/mail\.css\?v=\d+">#', fn() => "<style data-kaynak=\"mail.css\">\n$cssMail\n</style>", $html, 1, $n2);
    if ($n1 !== 1 || $n2 !== 1) throw new RuntimeException("CSS bağlantısı bulunamadı ($ad): style=$n1 mail=$n2");
    // base_url() CLI'de '../' döner → app.js (alt çubuk "Diğer" sayfası vb.) da gerçek tarayıcıda yüklensin
    $html = str_replace(['src="assets/', 'href="assets/', '"/assets/', '"../assets/', 'href="manifest.json"'], ['src="' . $fileRoot . 'assets/', 'href="' . $fileRoot . 'assets/', '"' . $fileRoot . 'assets/', '"' . $fileRoot . 'assets/', 'href="' . $fileRoot . 'manifest.json"'], $html);
    return $html;
}

$Y = ['mail.read', 'mail.reply', 'mail.send'];
$sayfalar = [
    'liste'          => [[], false, $Y],                                   // Tümü: üst sekmeler + klasör ağacı + liste + boş okuyucu
    'liste_hesap'    => [['a' => '1'], false, $Y],                         // tek hesap: o hesabın klasörleri
    'liste_klasor'   => [['k' => (string)$K_OGL], false, $Y],              // özel klasör (OGL DE)
    'liste_cop'      => [['f' => 'rol:trash'], false, $Y],                 // Çöp: "Kalıcı sil"
    'liste_arama'    => [['q' => 'zzz-yok'], false, $Y],
    'detay_html'     => [['m' => (string)$ID_HTML], false, $Y],
    'detay_html_img' => [['m' => (string)$ID_HTML, 'img' => '1'], false, $Y],
    'detay_duz'      => [['m' => (string)$ID_DUZ], false, $Y],
    'detay_xss'      => [['m' => (string)$ID_XSS], false, $Y],
    'detay_uzun'     => [['m' => (string)$ID_UZUN], false, $Y],
    'detay_cop'      => [['m' => (string)$ID_COP, 'f' => 'rol:trash'], false, $Y],
    'yaz_yeni'       => [['yaz' => 'new'], false, $Y],
    'yaz_yanit'      => [['m' => (string)$ID_HTML, 'yaz' => 'reply'], false, $Y],
    'yaz_ilet'       => [['m' => (string)$ID_HTML, 'yaz' => 'forward'], false, $Y],
    'yaz_taslak'     => [['taslak' => (string)$G_DRAFT], false, $Y],
    'giden'          => [['f' => 'giden'], false, $Y],
    'giden_unknown'  => [['f' => 'giden', 'o' => (string)$G_UNK], false, $Y],
    'giden_failed'   => [['f' => 'giden', 'o' => (string)$G_FAIL], false, $Y],
    'giden_sent'     => [['f' => 'giden', 'o' => (string)$G_SENT], false, $Y],
    'cevap_bekleyen' => [['f' => 'cevap'], false, ['mail.read', 'mail.reply']],   // toplu "cevaplandı say"
    'detay_noreply'  => [['m' => (string)$ID_DUZ], false, ['mail.read']],          // yalnız okuma: Yanıtla/İlet yok
    'liste_hesapsiz' => [[], false, ['mail.read'], 3],                              // aktif şirket hesabı yokken (render sırasında hepsi pasif)
    // Dalga 3A: okunmamış rozeti (kenar çubuğu / üst menü / alt çubuk / "Diğer") + beyan yetkili okuyucu (v679: "Beyan Taslağı Oluştur" düğmesi YOK olmalı)
    'rozet_mail'     => [[], false, ['dashboard.read', 'mail.read', 'mail.reply']],
    'rozet_diger'    => [[], false, ['dashboard.read', 'records.read', 'reports.read', 'beyan.read', 'kantar.read', 'stok.read', 'hesap.read', 'mail.read']],
    'detay_beyan'    => [['m' => (string)$ID_DUZ], false, ['mail.read', 'mail.reply', 'mail.send', 'beyan.read', 'beyan.write']],
    'hesaplar'       => [[], false, ['mail.admin'], 5, 'mail_hesaplar.php'],     // mail.admin: uzun etiketli hesap satırı (mobil kart) + cron komutu
    'hesaplar_yonetici' => [[], true, [], 1, 'mail_hesaplar.php'],             // yönetici: tüm hesaplar + cron komutu
];
$manifest = ['sayfalar' => [], 'id' => ['html' => $ID_HTML, 'duz' => $ID_DUZ, 'xss' => $ID_XSS, 'cop' => $ID_COP, 'ogl' => $K_OGL]];
foreach ($sayfalar as $ad => $s) {
    if ($ad === 'hesaplar') {   // canlıdaki gibi uzun etiket + adres: dar ekranda tablo genişler, düğmeler kesiliyordu
        $yh = mail_hesap_kaydet(['label' => 'Asya EXPORT Uluslararası', 'email' => 'export.department@asyafresh-international.com', 'imap_host' => 'i.test.com',
            'imap_user' => 'export.department@asyafresh-international.com', 'imap_pass' => 'p-imap-1', 'smtp_host' => 's.test.com',
            'smtp_user' => 'export.department@asyafresh-international.com', 'smtp_pass' => 'p-smtp-1'], null, 1, $db);
    }
    $aktifler = $ad === 'liste_hesapsiz' ? $db->query('SELECT id FROM mail_accounts WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN) : [];
    if ($aktifler) $db->exec('UPDATE mail_accounts SET is_active = 0');
    $html = basla_sayfa($s[0], $ad, $s[1] ?? false, $s[2] ?? $Y, $s[3] ?? 2, $s[4] ?? 'mail.php');
    if ($aktifler) $db->exec('UPDATE mail_accounts SET is_active = 1 WHERE id IN (' . implode(',', array_map('intval', $aktifler)) . ')');
    file_put_contents("$OUT/$ad.html", $html);
    $manifest['sayfalar'][] = $ad;
}
file_put_contents("$OUT/manifest.json", json_encode($manifest));
echo count($sayfalar) . " sayfa yazıldı → $OUT\n";
