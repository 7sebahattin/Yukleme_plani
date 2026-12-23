<?php
// =========================================================
// scripts/mail_ui_smoke.php — Mail Merkezi RENDER testi (M1)
// mail.php + mail_hesaplar.php'yi bellek içi SQLite ile GERÇEKTEN çalıştırır
// (beyan_ui_smoke.php deseni). Kapı tutarlılığı: sidebar / alt çubuk /
// first_allowed_page / sayfa kapısı AYNI can_mail() kararını verir.
//   php scripts/mail_ui_smoke.php   → çıkış kodu 0 = tüm testler geçti
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
require_once $ROOT . '/config/mail_imap.php';
require_once $ROOT . '/config/mail_mime.php';
require_once $ROOT . '/config/mail_sync.php';
require_once $ROOT . '/config/mail_view.php';
require_once $ROOT . '/config/siparis_mail.php';
require_once $ROOT . '/config/mail_smtp.php';
require_once $ROOT . '/config/mail_outbox.php';
require_once $ROOT . '/config/mail_yaz.php';
require_once $ROOT . '/config/mail_webmail.php';

$db = db();
mail_test_diger_tablolar($db);
mail_test_anahtar_kur();
// Hesap ekranındaki "mail.read yok" rozeti için: kullanıcı 2 mail.read'e sahip, 3 hiçbir izne (admin rolü user_roles/roles ile 6. bölümde kurulur).
function user_permissions(int $uid): array { return $uid === 2 ? ['mail.read'] : []; }

function sayfa_render(string $dosya, array $get = [], array $post = []): string {
    global $ROOT;
    $src = (string)file_get_contents($ROOT . '/' . $dosya);
    $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth|mail_core|mail_imap|mail_mime|mail_sync|mail_view|siparis_mail|mail_smtp|mail_outbox|mail_yaz|mail_webmail)\.php';\s*$/m", '', $src);
    $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
    $tmp = sys_get_temp_dir() . '/mail_ui_' . getmypid() . '_' . basename($dosya);
    file_put_contents($tmp, $src);
    $_GET = $get; $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    $_SERVER['PHP_SELF'] = '/' . basename($dosya);
    ob_start();
    try { include $tmp; }
    catch (MailTestYonlendirme $e) { ob_end_clean(); return '__YONLENDIR__' . $e->url; }   // PRG: sayfa Location'a gitmek istedi (flash oturumda)
    catch (Throwable $e) { ob_end_clean(); return '__HATA__' . $e->getMessage(); }
    finally { @unlink($tmp); }
    return (string)ob_get_clean();
}

echo "=== 1. Tablolar yokken ===\n";
$IS_ADMIN = false; $PERMS = ['mail.read'];
$h = sayfa_render('mail.php');
ok('mail.php kurulu değil mesajı (admin değil: yöneticiye yönlendirir)', str_contains($h, 'henüz kurulmadı') && !str_contains($h, 'migrate.php">Şema'));
$IS_ADMIN = true;
$h = sayfa_render('mail.php');
ok('admin için migrate.php bağlantısı', str_contains($h, 'henüz kurulmadı') && str_contains($h, 'migrate.php'));
$h = sayfa_render('mail_hesaplar.php');
ok('mail_hesaplar tablo yokken kurulum uyarısı, form yok', str_contains($h, 'migrate.php') && !str_contains($h, 'name="imap_pass"'));

mail_test_sema_kur($db);

echo "\n=== 2. Kapı tutarlılığı (sidebar / alt çubuk / ilk sayfa / sayfa) ===\n";
$durumlar = [
    'yetkisiz'      => [[], false, false],
    'yalnız reply'  => [['mail.reply'], false, false],
    'mail.read'     => [['mail.read'], false, true],
    'mail.admin'    => [['mail.admin'], false, true],
    'is_admin'      => [[], true, true],
];
foreach ($durumlar as $ad => [$perms, $adm, $beklenen]) {
    $PERMS = $perms; $IS_ADMIN = $adm;
    $_SERVER['PHP_SELF'] = '/index.php';
    ob_start(); render_desktop_sidebar(''); $sb = ob_get_clean();
    $sidebarVar = str_contains($sb, 'href="mail.php"');
    $altVar = (nav_alt_izinler()['mail'] ?? null) === true;
    $sayfaAcik = true;
    try { $_SERVER['PHP_SELF'] = '/mail.php'; require_mail('read'); } catch (RuntimeException $e) { $sayfaAcik = false; }
    ok("[$ad] sidebar=alt çubuk=sayfa kapısı=" . ($beklenen ? 'AÇIK' : 'KAPALI'),
        $sidebarVar === $beklenen && $altVar === $beklenen && $sayfaAcik === $beklenen,
        "sidebar=$sidebarVar alt=$altVar sayfa=$sayfaAcik");
}
$PERMS = ['mail.read']; $IS_ADMIN = false;
ok('yalnız mail.read → first_allowed_page() = mail.php', first_allowed_page() === 'mail.php');
$PERMS = ['records.read', 'mail.read'];
ok('records.read varsa ilk sayfa değişmez (records.php)', first_allowed_page() === 'records.php');
$_SERVER['PHP_SELF'] = '/mail.php';
ok('nav_aktif_anahtar: mail.php → mail', nav_aktif_anahtar() === 'mail');
$_SERVER['PHP_SELF'] = '/mail_hesaplar.php';
ok('nav_aktif_anahtar: mail_hesaplar.php → mail', nav_aktif_anahtar() === 'mail');
ok('nav_alt_sayfalar kaydında mail var, ikon dosyası mevcut',
    isset(nav_alt_sayfalar()['mail']) && is_file($ROOT . '/' . nav_alt_sayfalar()['mail']['ikon']));
ok('sidebar ve alt çubuk aynı hedef (mail.php)', nav_alt_sayfalar()['mail']['href'] === 'mail.php');
$kat = array_keys(array_merge(...array_values(mail_test_katalog())));
ok('permission_catalog 4 mail yetkisini taşıyor', count(array_intersect($kat, ['mail.read','mail.reply','mail.send','mail.admin'])) === 4);
$PERMS = []; $IS_ADMIN = false;
$yetkisizHata = false;
try { require_mail('read'); } catch (RuntimeException $e) { $yetkisizHata = str_contains($e->getMessage(), 'mail.read'); }
ok('yetkisiz kullanıcı mail ekranına giremiyor (403)', $yetkisizHata);

echo "\n=== 3. mail.php içerik ===\n";
$IS_ADMIN = true; $PERMS = []; $UID = 9;
$h = sayfa_render('mail.php');
ok('hesap yokken yönetici "Hesap Ekle" görür', str_contains($h, 'Hesap Ekle'));
$IS_ADMIN = false; $PERMS = ['mail.read']; $UID = 2;
$h = sayfa_render('mail.php');
ok('yönetici olmayan, hesap yoksa "aktif şirket mail hesabı yok", Hesap Ekle YOK', str_contains($h, 'Henüz aktif bir şirket mail hesabı yok') && !str_contains($h, 'Hesap Ekle'));

// Hesapları yönetici ekler (gerçek sayfa akışı, gerçek CSRF)
$IS_ADMIN = true; $PERMS = []; $UID = 9;
$sifreI = 'ImapGizli-7731'; $sifreS = 'SmtpGizli-9942';
$tok = (function () { ob_start(); $t = csrf_token(); ob_end_clean(); return $t; })();
$post = ['csrf' => $tok, 'islem' => 'kaydet', 'kullanicilar_gonderildi' => '1', 'kullanicilar' => ['2'],   // eski form alanları yok sayılır
    'label' => '<script>alert(1)</script>Asya', 'email' => 'info@asya.com',
    'imap_host' => 'imap.asya.com', 'imap_port' => '993', 'imap_security' => 'ssl', 'imap_user' => 'info@asya.com', 'imap_pass' => $sifreI,
    'smtp_host' => 'smtp.asya.com', 'smtp_port' => '465', 'smtp_security' => 'ssl', 'smtp_user' => 'info@asya.com', 'smtp_pass' => $sifreS,
    'sync_folder' => 'INBOX', 'initial_days' => '30', 'target_lang' => 'tr'];
$h = sayfa_render('mail_hesaplar.php', [], $post);
ok('hesap ekleme: PRG — başarıdan sonra yönlendirme (yenileme POST\'u tekrarlamaz)', $h === '__YONLENDIR__mail_hesaplar.php', substr($h, 0, 200));
$h = sayfa_render('mail_hesaplar.php');   // yönlendirmeden sonraki GET: flash gösterilir
ok('hesap ekleme başarılı (flash)', str_contains($h, 'Hesap eklendi.'), substr(strip_tags($h), 0, 200));
$h2 = sayfa_render('mail_hesaplar.php');
ok('flash TEK seferlik (ikinci GET\'te yok)', !str_contains($h2, 'Hesap eklendi.'));
ok('yanıt HTML\'inde HİÇBİR şifre yok', !str_contains($h, $sifreI) && !str_contains($h, $sifreS));
ok('etiketteki <script> kaçırılmış', !str_contains($h, '<script>alert(1)') && str_contains($h, '&lt;script&gt;'));
ok('DB\'de şifre şifreli', !str_contains(json_encode($db->query('SELECT * FROM mail_accounts')->fetchAll()), 'Gizli'));
$au = $db->query("SELECT action, new_values FROM audit_log WHERE module='mail_accounts'")->fetchAll();
ok('audit: mail_account_create yazıldı', count($au) === 1 && $au[0]['action'] === 'mail_account_create');
ok('audit: şifre/değer YOK, yalnız alan adları', !str_contains(json_encode($au), 'Gizli') && str_contains($au[0]['new_values'], 'sifre_degisti'));
ok('kullanıcı ataması YAZILMAZ (şirket içi model)', (int)$db->query('SELECT COUNT(*) FROM mail_account_users')->fetchColumn() === 0);

$h = sayfa_render('mail_hesaplar.php', ['duzenle' => '1']);
ok('düzenleme formu "kayıtlı" ipucu gösteriyor, şifre değeri YOK',
    substr_count($h, 'kayıtlı — değiştirmek için yazın') === 2 && !str_contains($h, $sifreI) && !str_contains($h, $sifreS)
    && preg_match('/name="imap_pass"[^>]*value=""/', $h) === 1);

$bozuk = $post; $bozuk['imap_host'] = 'http://evil'; $bozuk['label'] = 'Korunan Etiket'; $bozuk['email'] = 'x@asya.com';
$h = sayfa_render('mail_hesaplar.php', [], $bozuk);
ok('doğrulama hatası gösteriliyor, hesap eklenmedi', str_contains($h, 'sunucu adı geçersiz') && (int)$db->query('SELECT COUNT(*) FROM mail_accounts')->fetchColumn() === 1);
ok('hata sonrası formda yazılanlar korunuyor ama ŞİFRE geri basılmıyor', str_contains($h, 'Korunan Etiket') && !str_contains($h, $sifreI) && !str_contains($h, $sifreS));

// Yetkisiz kullanıcı hesap yönetemez
$IS_ADMIN = false; $PERMS = ['mail.read', 'mail.reply', 'mail.send']; $UID = 2;
$ret = sayfa_render('mail_hesaplar.php');
ok('mail.read/reply/send sahibi hesap yönetimine giremiyor', str_contains($ret, '__HATA__') && str_contains($ret, 'mail.admin'));

// Şirket içi model: mail.read olan HER kullanıcı aktif hesabı görür; izni olmayan giremez
$h = sayfa_render('mail.php');
ok('mail.read kullanıcı (2) hesabı görüyor (etiket kaçırılmış)', str_contains($h, 'info@asya.com') && str_contains($h, '&lt;script&gt;') && !str_contains($h, '<script>alert'));
$UID = 3;
$h = sayfa_render('mail.php');
ok('başka mail.read kullanıcı (3) de aynı hesabı görüyor (atama yok)', str_contains($h, 'info@asya.com'));
$PERMS = ['dashboard.read'];
$h = sayfa_render('mail.php');
ok('mail.read olmayan kullanıcı mail ekranına giremez', str_starts_with($h, '__HATA__') && str_contains($h, 'mail.read'));
$PERMS = ['mail.read', 'mail.reply', 'mail.send'];

echo "\n=== 4. Webmail: liste, okuyucu, ACL, GET yan etkisiz ===\n";
mail_test_anahtar_kur();
$IS_ADMIN = false; $PERMS = ['mail.read', 'mail.reply']; $UID = 2;
$db->exec("UPDATE mail_accounts SET is_active = 1");
$yeni = mail_hesap_kaydet(['label' => 'Gizli Hesap', 'email' => 'gizli@asya.com', 'imap_host' => 'i.t.com', 'imap_user' => 'g', 'imap_pass' => 'p-g-1', 'smtp_host' => 's.t.com', 'smtp_user' => 'g', 'smtp_pass' => 'p-g-2'], null, 1, $db);
$gizliHesap = $yeni['id'];
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $gizliHesap");   // PASİF hesap: yönetici olmayana görünmez (IDOR testleri)
$ins = $db->prepare("INSERT INTO mail_messages (account_id, folder, uidvalidity, uid, message_id_hash, subject, from_name, from_addr, received_at, body_text, is_read, to_addrs, cc_addrs, body_html_safe)
    VALUES (?, 'INBOX', 1, ?, ?, ?, ?, 'x@y.com', '2026-10-05 10:00:00', ?, 0, '[]', '[]', ?)");
$ins->execute([1, 1, sha1('m1'), '<b>Kalın</b> konu & "tırnak"', '<i>Gönderen</i>', 'Merhaba gövde', null]);
$mid = (int)$db->lastInsertId();
$ins->execute([$gizliHesap, 2, sha1('m2'), 'GİZLİ HESAP MAİLİ', 'Başkası', 'gizli', null]);
$gizliMid = (int)$db->lastInsertId();
$ins->execute([1, 3, sha1('m3'), 'HTML mail', 'H', 'h', mail_html_sanitize('<p>güvenli</p><img src="https://t.example/p.gif">')]);
$htmlMid = (int)$db->lastInsertId();

$h = sayfa_render('mail.php');
ok('liste: görünür hesabın maili var, konu KAÇIRILMIŞ', str_contains($h, '&lt;b&gt;Kalın&lt;/b&gt; konu &amp; &quot;tırnak&quot;') && !str_contains($h, '<b>Kalın</b>'));
ok('liste: başka hesabın maili GÖRÜNMÜYOR', !str_contains($h, 'GİZLİ HESAP MAİLİ') && !str_contains($h, 'Gizli Hesap'));
ok('üstte hesap sekmeleri: "Tümü" + hesap sekmesi (okunmamış rozeti), aktif sekme aria-current', str_contains($h, 'class="mail-sekmeler-hesap"') && (bool)preg_match('/class="mail-hsekme aktif" data-hesap="0"[^>]*aria-current="page">Tümü/', $h) && str_contains($h, 'data-hesap="1"'));
ok('sol klasör listesi: Gelen · Okunmamış · Cevap Bekleyen · Gönderilmiş · Giden Kutusu (şema öncesi)', str_contains($h, 'data-filtre="gelen"') && str_contains($h, 'data-filtre="okunmamis"') && str_contains($h, 'data-filtre="cevap"') && str_contains($h, 'data-filtre="rol:sent"') && str_contains($h, 'data-filtre="giden"'));
ok('şema öncesi: taşı / sil / yıldız düğmeleri YOK (sunucu yazma katmanı kapalı)', !str_contains($h, 'value="tasi"') && !str_contains($h, 'value="sil"') && !str_contains($h, 'value="yildiz"'));
ok('liste toplu işlem formu: seçim kutuları + Okundu/Okunmadı', str_contains($h, 'id="mail-toplu-form"') && str_contains($h, 'name="ids[]" value="' . $mid . '"') && str_contains($h, 'value="okundu"') && str_contains($h, 'value="okunmadi"'));
ok('"Yeni mail" düğmesi (mail.reply yetkisiyle)', str_contains($h, '✏ Yeni mail') && str_contains($h, 'yaz=new'));
$h = sayfa_render('mail.php', ['a' => (string)$gizliHesap]);
ok('?a=<yabancı hesap> sessizce yok sayılır (kendi hesaplarına döner)', !str_contains($h, 'GİZLİ HESAP MAİLİ') && str_contains($h, 'Kalın'));
$h = sayfa_render('mail.php', ['m' => (string)$gizliMid]);
ok('?m=<yabancı mesaj> (IDOR): içerik YOK, boş okuyucu', !str_contains($h, 'GİZLİ HESAP MAİLİ') && !str_contains($h, 'gizli</') && str_contains($h, 'Okumak için bir mail seçin'));
$once = (int)$db->query("SELECT is_read FROM mail_messages WHERE id = $mid")->fetchColumn();
$h = sayfa_render('mail.php', ['m' => (string)$mid]);
ok('mesaj açılır, gövde görünür', str_contains($h, 'Merhaba gövde') && str_contains($h, 'mail--detay'));
ok('GET mesajı OKUNDU İŞARETLEMEZ (yan etki yok; okundu işareti POST)', (int)$db->query("SELECT is_read FROM mail_messages WHERE id = $mid")->fetchColumn() === $once && $once === 0);
ok('okunmamış mesajda JS işaret kancası var', str_contains($h, 'data-okundu-gonder="' . $mid . '"'));
ok('okuyucu: Yanıtla · Tümünü yanıtla · İlet bağlantıları (yaz=reply/replyall/forward)', str_contains($h, 'yaz=reply') && str_contains($h, 'yaz=replyall') && str_contains($h, 'yaz=forward') && str_contains($h, '↩ Yanıtla'));
ok('okuyucu: Beyan Taslağı formu yetkisizken YOK', !str_contains($h, 'mailBeyanTaslak'));
$h = sayfa_render('mail.php', ['m' => (string)$htmlMid]);
ok('HTML mail sandbox iframe + srcdoc, uzak görsel engeli', str_contains($h, 'sandbox="allow-popups allow-popups-to-escape-sandbox"') && str_contains($h, 'srcdoc="') && str_contains($h, 'Uzak görseller engellendi'));
ok('iframe sandbox allow-scripts / allow-same-origin İÇERMİYOR', !preg_match('/sandbox="[^"]*allow-(scripts|same-origin|forms|top-navigation)/', $h));
ok('çeviri arayüzü YOK (Türkçe sekmesi / çevir düğmesi / hedef dil)', !str_contains($h, 'ceviri_simdi') && !str_contains($h, 'class="mail-sekmeler"') && !str_contains($h, 'target_lang') && !str_contains($h, 'Türkçeye çevir'));
$h = sayfa_render('mail.php', ['f' => 'giden']);
ok('Giden Kutusu boş durumu yön verir', str_contains($h, 'Giden kutusu boş'));
$h = sayfa_render('mail.php', ['f' => "okunmamis' OR 1=1 --"]);
ok('geçersiz görünüm → gelen (enjeksiyon etkisiz)', str_contains($h, 'Kalın'));
$h = sayfa_render('mail.php', ['k' => '1']);
ok('şema öncesi ?k= (klasör) yok sayılır → gelen', str_contains($h, 'Kalın'));
$IS_ADMIN = true; $PERMS = [];
$hhC = sayfa_render('mail_hesaplar.php');
ok('hesap ekranında çeviri bölümü YOK (sağlayıcı özeti, translate_enabled, hedef dil, DeepSeek testi)', !str_contains($hhC, 'Çeviri') && !str_contains($hhC, 'name="translate_enabled"')
    && !str_contains($hhC, 'name="target_lang"') && !str_contains($hhC, 'deepseek_test') && !str_contains($hhC, 'DeepSeek'));
ok('M8: kurulu sistemde senkron durumu/günlüğü paneli GÖRÜNÜR (hesap formuyla birlikte)', str_contains($hhC, 'id="mail-sync-gunluk"') && str_contains($hhC, 'name="islem" value="kaydet"'));
// Gönderilenler klasöründen okunmuş satır gelen listesinde görünmez, Gönderilmiş görünümünde görünür
$db->exec("UPDATE mail_accounts SET sent_folder = 'Sent' WHERE id = 1");
$db->exec("INSERT INTO mail_messages (account_id, folder, uidvalidity, uid, message_id_hash, subject, from_name, from_addr, received_at, body_text, is_read, needs_reply, tr_status, to_addrs, cc_addrs)
    VALUES (1, 'Sent', 1, 1, '" . sha1('sent-ui') . "', 'GÖNDERİLEN-SATIRI-UI', 'Biz', 'info@asya.com', '2026-10-05 11:00:00', 'giden', 1, 0, 'skipped', '[{\"name\":\"Alıcı Firma\",\"email\":\"alici@firma.test\"}]', '[]')");
$IS_ADMIN = false; $PERMS = ['mail.read', 'mail.reply'];
$hListe = sayfa_render('mail.php', []);
ok('Gönderilmiş satırı "Gelen" listesinde YOK', !str_contains($hListe, 'GÖNDERİLEN-SATIRI-UI') && str_contains($hListe, 'Kalın'));
$hS = sayfa_render('mail.php', ['f' => 'rol:sent']);
ok('"Gönderilmiş" görünümü gönderilen satırı alıcıyla (→ Alıcı Firma) listeler', str_contains($hS, 'GÖNDERİLEN-SATIRI-UI') && str_contains($hS, '→ Alıcı Firma') && !str_contains($hS, 'Kalın'));
$PERMS = ['mail.read'];
$h = sayfa_render('mail.php', ['m' => (string)$mid]);
ok('yalnız mail.read: Yanıtla/İlet/Yeni mail/Cevaplandı say YOK', !str_contains($h, 'yaz=reply') && !str_contains($h, 'yaz=forward') && !str_contains($h, 'Yeni mail') && !str_contains($h, 'Cevaplandı say'));
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'yaz' => 'reply']);
ok('yalnız mail.read: ?yaz=reply yazma penceresini AÇMAZ', !str_contains($h, 'name="govde"') && str_contains($h, 'Merhaba gövde'));
$PERMS = ['mail.read', 'mail.reply']; $hesapIds = [1];
$ctx = fn(array $ek = []) => $ek + ['uid' => 2, 'hesapIds' => $hesapIds, 'yonetici' => false, 'cevap' => true, 'send' => false, 'a' => 0, 'm' => $mid, 'o' => 0];
$r = mail_web_post_isle($db, $ctx(), 'oku');
ok('POST oku (JS kancası): işaretlendi (şema öncesi yerel)', $r['ok'] && (int)$db->query("SELECT is_read FROM mail_messages WHERE id = $mid")->fetchColumn() === 1);
$r = mail_web_post_isle($db, $ctx(), 'okunmadi', ['ids' => [(string)$mid, (string)$gizliMid]]);
ok('POST toplu okunmadı: yalnız görünür hesaptaki mail değişir', $r['ok'] && (int)$db->query("SELECT is_read FROM mail_messages WHERE id = $mid")->fetchColumn() === 0);
$r = mail_web_post_isle($db, $ctx(['m' => $gizliMid]), 'oku');
ok('POST oku: yabancı hesabın mesajı İŞARETLENEMEZ', !$r['ok'] && (int)$db->query("SELECT is_read FROM mail_messages WHERE id = $gizliMid")->fetchColumn() === 0);
$r = mail_web_post_isle($db, $ctx(), 'sil', ['ids' => [(string)$mid]]);
ok('POST sil: şema öncesi yapılmaz, mail yerinde (veritabanı güncellemesi mesajı)', !$r['ok'] && str_contains($r['mesaj'], 'migrate.php') && (int)$db->query("SELECT COUNT(*) FROM mail_messages WHERE id = $mid")->fetchColumn() === 1);
$r = mail_web_post_isle($db, $ctx(['cevap' => false]), 'cevaplandi');
ok('POST cevaplandi: mail.reply yoksa YASAK', $r['yasak'] !== null && str_contains($r['yasak'], 'mail.reply'));
$r = mail_web_post_isle($db, $ctx(), 'cevaplandi');
ok('POST cevaplandi: reply yetkisiyle çalışır', $r['ok'] && $db->query("SELECT replied_at FROM mail_messages WHERE id = $mid")->fetchColumn() !== null);
$r = mail_web_post_isle($db, $ctx(['a' => $gizliHesap]), 'senkron');
ok('POST senkron: görünür olmayan hesap seçilemez', !$r['ok'] && $r['yasak'] === null && str_contains($r['mesaj'], 'Önce bir hesap seçin'));
$r = mail_web_post_isle($db, $ctx(), 'bilinmeyen');
ok('bilinmeyen işlem etkisiz', !$r['ok'] && $r['yasak'] === null);
$r = mail_web_post_isle($db, $ctx(['cevap' => false, 'send' => false]), 'yaz_taslak', ['tur' => 'new']);
ok('yazma: reply + send yetkisi yoksa YASAK', $r['yasak'] !== null);
$src = file_get_contents($ROOT . '/mail.php');
ok('mail.php: POST\'ta csrf_check, yasak → forbidden(), GET yan etkisiz', str_contains($src, "csrf_check(\$_POST['csrf'] ?? null);") && str_contains($src, "forbidden(\$sn['yasak'])") && !preg_match('/\$_GET\[[^\]]*\][^;]*(UPDATE|INSERT|DELETE)/i', $src));
ok('mail.php: çift container YOK (render_header zaten <main class="container"> açar)', !str_contains($src, '<div class="container') );
ok('mail_hesaplar.php: çift container YOK', !str_contains(file_get_contents($ROOT . '/mail_hesaplar.php'), '<div class="container'));

echo "\n=== 5. Yazma penceresi (yeni / yanıt / ilet) + giden kutusu ===\n";
$IS_ADMIN = false; $PERMS = ['mail.read', 'mail.reply', 'mail.send']; $UID = 2;
$db->exec("UPDATE mail_messages SET reply_to_addr = 'satinalma@musteri.test' WHERE id = $mid");
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'yaz' => 'reply']);
ok('yanıt: form alanları (Kimden · Kime · Konu · Mesaj), tek kullanımlık anahtar, CSRF, Gönder', str_contains($h, 'name="account_id"') && str_contains($h, 'name="to"') && str_contains($h, 'name="konu"') && str_contains($h, 'name="govde"')
    && (bool)preg_match('/name="idem" value="[0-9a-f]{32}"/', $h) && str_contains($h, 'name="csrf"') && str_contains($h, 'value="yaz_gonder"') && str_contains($h, 'value="yaz_taslak"'));
ok('yanıt: alıcı Reply-To adresi, konu "Re:", Reply-To farklı uyarısı', str_contains($h, 'value="satinalma@musteri.test"') && str_contains($h, 'Reply-To farklı') && (bool)preg_match('/name="konu" type="text" value="Re: /', $h));
ok('yanıt: Türkçe büyük harf istisnası (data-buyuk-harf="hayir") form + alanlarda', str_contains($h, 'class="mail-yaz" enctype="multipart/form-data" data-buyuk-harf="hayir"') && substr_count($h, 'data-buyuk-harf="hayir"') >= 4);
ok('yanıt: tek-gönderim korumalı + gövde sınırı', str_contains($h, 'data-tek-gonderim') && str_contains($h, 'maxlength="' . MAIL_CEVAP_MAX . '"'));
ok('şema öncesi: Cc/Bcc ve dosya ekleme alanı YOK (tek alıcılı kip)', !str_contains($h, 'name="cc"') && !str_contains($h, 'name="ekler[]"'));
$h = sayfa_render('mail.php', ['yaz' => 'new']);
ok('yeni mail: boş alıcı, Kimden seçilebilir, liste yanında (mail--detay)', (bool)preg_match('/name="to" type="text" value=""/', $h) && !preg_match('/id="mail-kimden" name="account_id" disabled/', $h) && str_contains($h, 'mail--detay'));
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'yaz' => 'forward']);
ok('ilet: konu "Fwd:", alıcı boş, iletilen mail önizlemesi', (bool)preg_match('/name="konu" type="text" value="Fwd: /', $h) && (bool)preg_match('/name="to" type="text" value=""/', $h) && str_contains($h, 'İletilen mail'));
$PERMS = ['mail.read', 'mail.reply'];
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'yaz' => 'reply']);
ok('mail.send yoksa Gönder YOK, taslak kaydedilebilir', !str_contains($h, 'value="yaz_gonder"') && str_contains($h, 'value="yaz_taslak"') && str_contains($h, 'mail.send yetkisi gerekir'));
$PERMS = ['mail.read', 'mail.reply', 'mail.send'];
// Başarısız gönderim (geçersiz alıcı): yazma penceresine dönülür, yazılan metin kaybolmaz
$tok = (function () { ob_start(); $t = csrf_token(); ob_end_clean(); return $t; })();
$idem = bin2hex(random_bytes(16));
$yazPost = ['csrf' => $tok, 'islem' => 'yaz_gonder', 'tur' => 'reply', 'msg_id' => (string)$mid, 'm' => (string)$mid, 'account_id' => '1', 'idem' => $idem,
    'to' => 'gecersiz-adres', 'konu' => 'Re: test', 'govde' => "Önemli cevap <b>metni</b>\nikinci satır", 'alinti' => '1'];
$prg = sayfa_render('mail.php', [], $yazPost);
ok('başarısız gönderim → yazma penceresine PRG (yaz=reply&m=)', (bool)preg_match('#^__YONLENDIR__mail\.php\?[^ ]*m=' . $mid . '[^ ]*yaz=reply|^__YONLENDIR__mail\.php\?[^ ]*yaz=reply[^ ]*m=' . $mid . '#', $prg), $prg);
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'yaz' => 'reply']);
ok('yazılan metin geri doldu (kaçırılmış), aynı form anahtarı', str_contains($h, 'Önemli cevap &lt;b&gt;metni&lt;/b&gt;') && str_contains($h, 'value="gecersiz-adres"') && str_contains($h, 'name="idem" value="' . $idem . '"'));
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'yaz' => 'reply']);
ok('geri doldurma TEK seferlik', !str_contains($h, 'Önemli cevap'));
$prg = sayfa_render('mail.php', [], ['islem' => 'yaz_taslak', 'to' => 'musteri@firma.test', 'govde' => 'Taslak metni'] + $yazPost);
$tid = (int)$db->query("SELECT id FROM mail_outbox WHERE idempotency_key = " . $db->quote($idem))->fetchColumn();
ok('Taslak kaydet → Giden Kutusu\'na PRG, kayıt draft', str_contains($prg, 'f=giden') && $tid > 0 && $db->query("SELECT status FROM mail_outbox WHERE id = $tid")->fetchColumn() === 'draft', $prg);
$h = sayfa_render('mail.php', ['f' => 'giden']);
ok('Giden Kutusu: taslak satırı "Taslak" rozetiyle, düzenleme bağlantısı (taslak=)', str_contains($h, 'taslak=' . $tid) && str_contains($h, '>Taslak</span>'));
$h = sayfa_render('mail.php', ['taslak' => (string)$tid]);
ok('taslak açılır: metin + alıcı dolu, "Taslağı sil" var', str_contains($h, 'Taslak metni') && str_contains($h, 'value="musteri@firma.test"') && str_contains($h, 'value="taslak_sil"'));
$h = sayfa_render('mail.php', ['o' => (string)$tid]);
ok('?o=<taslak> düzenleme penceresine yönlenir', str_contains($h, 'Taslak metni') && str_contains($h, 'name="govde"'));
foreach (['unknown' => ['Belirsiz durum', 'Gönderildi (doğruladım)', 'cevap_belirsiz_gonderilmedi', 'OTOMATİK TEKRAR GÖNDERMEZ'], 'failed' => ['Tekrar dene', 'cevap_tekrar', 'kabul EDİLMEDİ'], 'sent' => ['Gönderildi'], 'cancelled' => ['İptal edildi'], 'approved' => ['cevap_gonder_onayli']] as $durum => $beklenen) {
    $db->exec("UPDATE mail_outbox SET status = '$durum', out_message_id = '<x@asya.com>', last_error = 'örnek hata' WHERE id = $tid");
    $h = sayfa_render('mail.php', ['o' => (string)$tid]);
    $eksik = array_filter($beklenen, fn($b) => !str_contains($h, $b));
    ok("giden durumu $durum: beklenen eylemler görünür", !$eksik, implode(' | ', $eksik));
}
$db->exec("UPDATE mail_outbox SET status = 'unknown' WHERE id = $tid");
$h = sayfa_render('mail.php', ['o' => (string)$tid]);
ok('unknown: Message-ID tanı için görünür, Gönderildi/Gönderilmedi data-onay taşır (inline onclick yok)', str_contains($h, '&lt;x@asya.com&gt;') && substr_count($h, 'data-onay=') >= 2 && !str_contains(substr($h, (int)strpos($h, '<section class="mail-okuyucu')), 'onclick='));
$yabanci = mail_hesap_kaydet(['label' => 'Yabancı', 'email' => 'yabanci@asya.com', 'imap_host' => 'i.t.com', 'imap_user' => 'g', 'imap_pass' => 'p-g-1', 'smtp_host' => 's.t.com', 'smtp_user' => 'g', 'smtp_pass' => 'p-g-2'], null, 1, $db)['id'];
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $yabanci");   // pasif: yönetici olmayana görünmez
$db->prepare("INSERT INTO mail_outbox (account_id, idempotency_key, status, to_addr, subject, body_tr, body_out, created_at) VALUES (?, ?, 'failed', 'z@z.com', 'YABANCI HESAP CEVABI', 'gizli', 'gizli', '2026-10-06 10:00:00')")->execute([$yabanci, bin2hex(random_bytes(16))]);
$yo = (int)$db->lastInsertId();
$h = sayfa_render('mail.php', ['o' => (string)$yo]);
ok('?o=<yabancı hesabın iletisi> (IDOR): içerik YOK', !str_contains($h, 'YABANCI HESAP CEVABI') && str_contains($h, 'Okumak için bir mail seçin'));
$h = sayfa_render('mail.php', ['f' => 'giden']);
ok('yabancı hesabın iletisi Giden Kutusu\'nda GÖRÜNMEZ', !str_contains($h, 'YABANCI HESAP CEVABI') && !str_contains($h, 'z@z.com'));

echo "\n=== 6. Bağlantılar, ön koşullar, toplu işlem, sayfalama, erişilebilirlik ===\n";
$href = static function (string $h, string $desen): array { preg_match_all($desen, $h, $m); return $m[1] ?? []; };
$db->exec("UPDATE mail_outbox SET status = 'failed' WHERE id = $tid");
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'o' => (string)$tid]);
$klasor = $href($h, '/<a class="mail-k[^"]*" data-filtre="[^"]*" href="([^"]*)"/');
$mailOge = $href($h, '/<a class="mail-oge"[^>]*?href="([^"]*)"/s');
ok('[o] klasör bağlantıları o= TAŞIMAZ', count($klasor) >= 5 && !array_filter($klasor, fn($u) => str_contains($u, 'o=')), json_encode($klasor));
ok('[o] liste bağlantıları o= / yaz= TAŞIMAZ', count($mailOge) > 0 && !array_filter($mailOge, fn($u) => str_contains($u, 'o=') || str_contains($u, 'yaz=')), json_encode($mailOge));
$IS_ADMIN = true; $PERMS = []; $UID = 9;
$db->exec('UPDATE mail_accounts SET is_active = 0 WHERE id = 1');
$h = sayfa_render('mail.php', ['m' => (string)$mid]);
ok('[ön koşul] pasif hesapta Yanıtla YOK, neden yazılı', !str_contains($h, 'yaz=reply') && str_contains($h, 'Hesap pasif'));
$db->exec('UPDATE mail_accounts SET is_active = 1 WHERE id = 1');
$smtpYedek = (string)$db->query('SELECT smtp_pass_enc FROM mail_accounts WHERE id = 1')->fetchColumn();
$db->exec("UPDATE mail_accounts SET smtp_pass_enc = '' WHERE id = 1");
$h = sayfa_render('mail.php', ['m' => (string)$mid]);
ok('[ön koşul] SMTP şifresi yoksa Yanıtla yerine neden', !str_contains($h, 'yaz=reply') && str_contains($h, 'SMTP şifresi tanımlı değil'));
$db->prepare('UPDATE mail_accounts SET smtp_pass_enc = ? WHERE id = 1')->execute([$smtpYedek]);
$h = sayfa_render('mail.php', ['m' => (string)$mid]);
ok('[ön koşul] koşullar sağlanınca Yanıtla geri gelir', str_contains($h, 'yaz=reply'));
$IS_ADMIN = false; $PERMS = ['mail.read', 'mail.reply', 'mail.send']; $UID = 2;
$mjs = (string)file_get_contents($ROOT . '/assets/mail.js');
ok('[yedek] mail.js: localStorage yedeği try/catch içinde, başarılı gönderimde (pencere kapandı) ve Vazgeç\'te silinir', str_contains($mjs, "window.localStorage || null; } catch") && str_contains($mjs, 'mail_yaz_gonderilen') && str_contains($mjs, 'data-yaz-vazgec'));
$h = sayfa_render('mail.php', ['m' => (string)$mid, 'img' => '1']);
ok('[a11y] okunmamış noktası aria-hidden + görünmez "Okunmamış:" metni', str_contains(sayfa_render('mail.php', ['f' => 'okunmamis']), '<i class="mail-nokta" aria-hidden="true"></i><span class="mail-gizli">Okunmamış: </span>') || (int)$db->query("SELECT COUNT(*) FROM mail_messages WHERE account_id = 1 AND is_read = 0")->fetchColumn() === 0);
ok('[a11y] .mail-gizli görsel gizleme kuralı mail.css\'te', (bool)preg_match('/\.mail-gizli\s*\{[^}]*clip/', file_get_contents($ROOT . '/assets/mail.css')));
$db->exec("DELETE FROM mail_sync_state WHERE account_id = 1");
$db->exec("INSERT INTO mail_sync_state (account_id, folder, last_error) VALUES (1, 'INBOX', 'bağlantı reddedildi')");
$h = sayfa_render('mail.php');
ok('[a11y] senkron hata noktası (hesap sahibine): "!" aria-hidden + metin karşılığı', str_contains($h, 'aria-hidden="true">!</span><span class="mail-gizli">Son senkron hatası: bağlantı reddedildi</span>'));
$css = (string)file_get_contents($ROOT . '/assets/mail.css');
preg_match('/^\.mail-bilgi \{([^}]*)\}/m', $css, $mb);
ok('[bilgi] .mail-bilgi flex DEĞİL (cümle parçaları kırılmaz)', !empty($mb[1]) && !str_contains($mb[1], 'display: flex') && !str_contains($mb[1], 'display:flex'), $mb[1] ?? 'kural yok');
ok('[css] telefonda (<768) okuyucu açıkken liste/klasör/sekme gizli; ≥1180 üç sütun', (bool)preg_match('/\.mail--detay \.mail-liste, \.mail--detay \.mail-klasorler/', $css) && (bool)preg_match('/@media \(min-width: 1180px\)[^@]*grid-template-columns: 196px minmax\(300px, 380px\) minmax\(0, 1fr\)/s', $css));
// Cevap Bekleyen: toplu "cevaplandı say"
$ekleBekleyen = function (int $acc, string $konu) use ($db, $ins): int {
    $ins->execute([$acc, random_int(100, 99999), sha1($konu . random_int(1, 1e9)), $konu, 'Bekleyen', 'bekleyen gövde', null]);
    $i = (int)$db->lastInsertId();
    $db->exec("UPDATE mail_messages SET needs_reply = 1, replied_at = NULL WHERE id = $i");
    return $i;
};
$b1 = $ekleBekleyen(1, 'Bekleyen 1'); $b2 = $ekleBekleyen(1, 'Bekleyen 2'); $b3 = $ekleBekleyen(1, 'Bekleyen 3'); $bYab = $ekleBekleyen($gizliHesap, 'YABANCI BEKLEYEN');
$h = sayfa_render('mail.php', ['f' => 'cevap']);
ok('[toplu] Cevap Bekleyen\'de satır kutuları + "Cevaplandı say" toplu düğmesi', str_contains($h, 'name="ids[]" value="' . $b1 . '"') && str_contains($h, 'value="cevaplandi_toplu"') && str_contains($h, 'data-toplu-tumu'));
ok('[toplu] yabancı hesabın bekleyeni listede/formda YOK', !str_contains($h, 'YABANCI BEKLEYEN') && !str_contains($h, 'value="' . $bYab . '"'));
ok('[toplu] Gelen\'de "Cevaplandı say" toplu düğmesi YOK', !str_contains(sayfa_render('mail.php', ['f' => 'gelen']), 'value="cevaplandi_toplu"'));
$ctxT = ['uid' => 2, 'hesapIds' => [1], 'yonetici' => false, 'cevap' => true, 'send' => false, 'a' => 0, 'm' => 0, 'o' => 0];
$r = mail_web_post_isle($db, ['cevap' => false] + $ctxT, 'cevaplandi_toplu', ['ids' => [$b1]]);
ok('[toplu] mail.reply yoksa YASAK', $r['yasak'] !== null && str_contains($r['yasak'], 'mail.reply'));
$r = mail_web_post_isle($db, $ctxT, 'cevaplandi_toplu', ['ids' => [(string)$b1, (string)$b2, (string)$bYab, 'abc', '0', (string)$b1]]);
$rep = fn(int $i) => $db->query("SELECT replied_at FROM mail_messages WHERE id = $i")->fetchColumn();
ok('[toplu] seçilenler işaretlendi (b1,b2), seçilmeyen b3 ve yabancı DEĞİL', $r['ok'] && $rep($b1) !== null && $rep($b2) !== null && $rep($b3) === null && $rep($bYab) === null && str_contains($r['mesaj'], '2 mail'), json_encode($r));
// Sayfalama kıstırma
for ($i = 0; $i < 35; $i++) $ins->execute([1, 500 + $i, sha1('sayfa' . $i), 'Sayfa maili ' . $i, 'S', 'x', null]);
$h = sayfa_render('mail.php');
ok('[sayfa] "1 / 2" ve "Eski ›"', str_contains($h, '1 / 2') && str_contains($h, 'Eski ›'));
$h = sayfa_render('mail.php', ['p' => '9999']);
ok('[sayfa] aşırı ?p= SON sayfaya kıstırılır, liste dolu', str_contains($h, '2 / 2') && str_contains($h, 'mail-oge') && !str_contains($h, 'Bu klasörde mail yok'));
$h = sayfa_render('mail.php', ['f' => 'gelen']);

// — 7/18. Tablet üst menüsü Mail bağlantısı; kaldırılmış mail_api.php —
ok('[topnav] mail.read olan kullanıcıda üst menüde Mail bağlantısı', (bool)preg_match('#<nav class="topnav">.*?<a href="[^"]*mail\.php"[^>]*>Mail</a>.*?</nav>#s', $h), 'topnav=' . substr_count($h, 'topnav') . ' mailLink=' . substr_count($h, '>Mail<'));
$PERMS = []; $IS_ADMIN = false;
$ust = sayfa_render('mail.php');
ok('[topnav] yetkisiz kullanıcıda üst menüde Mail YOK (sayfa 403)', str_contains($ust, '__HATA__'));
$hs = (string)file_get_contents($ROOT . '/config/helpers.php');
ok('[nav] nav_aktif_anahtar yok olan mail_api.php\'yi listelemiyor', !str_contains($hs, 'mail_api.php'));

// — 2/19/12/13/11/14. Hesap ekranı: PRG, idempotent durum, audit farkı, POST'tan geri doldurma, mail.read rozeti —
$db->exec("CREATE TABLE IF NOT EXISTS roles (id INTEGER PRIMARY KEY, slug TEXT)");
$db->exec("CREATE TABLE IF NOT EXISTS user_roles (user_id INT, role_id INT)");
$db->exec("INSERT INTO roles (id, slug) VALUES (1, 'admin')"); $db->exec("INSERT INTO user_roles (user_id, role_id) VALUES (1, 1)");
$IS_ADMIN = true; $PERMS = []; $UID = 9;
$durum = fn(int $i) => (int)$db->query("SELECT is_active FROM mail_accounts WHERE id = $i")->fetchColumn();
$d0 = $durum(1);
$pas = ['csrf' => $tok, 'islem' => 'durum', 'id' => '1', 'hedef' => '0'];
$r1 = sayfa_render('mail_hesaplar.php', [], $pas); $s1 = $durum(1);
$r2 = sayfa_render('mail_hesaplar.php', [], $pas); $s2 = $durum(1);
ok('[durum] Pasifleştir PRG ile yönlendirir; POST YENİLENİRSE hesap yeniden AKTİF OLMAZ (idempotent)', $d0 === 1 && $s1 === 0 && $s2 === 0 && $r1 === '__YONLENDIR__mail_hesaplar.php' && $r2 === '__YONLENDIR__mail_hesaplar.php', json_encode([$d0, $s1, $s2]));
$gf = sayfa_render('mail_hesaplar.php');
ok('[durum] flash: ikinci istek "zaten pasif" der', str_contains($gf, 'Hesap zaten pasif'));
$tg = $db->query("SELECT old_values, new_values FROM audit_log WHERE action = 'mail_account_toggle' ORDER BY id DESC")->fetchAll();
ok('[audit] toggle: yalnız GERÇEK değişimde ve yeni durumla yazılır (1 kayıt, 1→0)', count($tg) === 1 && str_contains($tg[0]['old_values'], '"is_active":1') && str_contains($tg[0]['new_values'], '"is_active":0'), json_encode($tg));
sayfa_render('mail_hesaplar.php', [], ['hedef' => '1'] + $pas);
ok('[durum] Aktifleştir hedef=1 ile', $durum(1) === 1);
sayfa_render('mail_hesaplar.php', [], ['hedef' => 'x'] + $pas);
ok('[durum] geçersiz hedef etkisiz', $durum(1) === 1);
$h = sayfa_render('mail_hesaplar.php');
ok('[durum] "Pasifleştir" data-onay taşır, "Aktifleştir" taşımaz (aktif hesap)', (bool)preg_match('/value="0">\s*<button class="btn" type="submit" data-onay="Hesap pasifleştirilsin mi/', $h));
// kaydet: PRG + audit farkı (yalnız şifresiz alanlar, değer eski→yeni); eski 'kullanicilar' alanları yok sayılır
$once = $db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'mail_account_update'")->fetchColumn();
$duz = ['csrf' => $tok, 'islem' => 'kaydet', 'id' => '1', 'kullanicilar_gonderildi' => '1', 'kullanicilar' => ['3'],
    'label' => 'Asya Yeni Etiket', 'email' => 'info@asya.com', 'imap_host' => 'imap.asya.com', 'imap_port' => '993', 'imap_security' => 'ssl', 'imap_user' => 'info@asya.com',
    'imap_pass' => 'YeniImapSir-5521', 'smtp_host' => 'smtp.asya.com', 'smtp_port' => '465', 'smtp_security' => 'ssl', 'smtp_user' => 'info@asya.com', 'smtp_pass' => '',
    'sync_folder' => 'INBOX', 'initial_days' => '45', 'reply_to' => 'cevap@asya.com', 'target_lang' => 'tr', 'append_sent' => '1'];
$r = sayfa_render('mail_hesaplar.php', ['duzenle' => '1'], $duz);
ok('[kaydet] başarıdan sonra PRG (yenileme "zaten var" vermez); düzenleme bağlamı korunur', $r === '__YONLENDIR__mail_hesaplar.php?duzenle=1', $r);
$au = $db->query("SELECT old_values, new_values FROM audit_log WHERE action = 'mail_account_update' ORDER BY id DESC LIMIT 1")->fetch();
ok('[audit] update: değişen alanlar eski→yeni (initial_days 30→45, reply_to ""→cevap@…, label)', (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'mail_account_update'")->fetchColumn() === (int)$once + 1
    && str_contains($au['old_values'], '"initial_days":"30"') && str_contains($au['new_values'], '"initial_days":"45"') && str_contains($au['old_values'], '"reply_to":""')
    && str_contains($au['new_values'], '"reply_to":"cevap@asya.com"') && str_contains($au['new_values'], '"label":"Asya Yeni Etiket"'), json_encode($au));
ok('[audit] update: değişmeyen alan YOK (imap_host aynı), ŞİFRE değeri YOK, yalnız sifre_degisti', !str_contains($au['new_values'], 'imap_host') && !str_contains($au['old_values'] . $au['new_values'], 'YeniImapSir') && str_contains($au['new_values'], '"sifre_degisti":["imap_pass"]'));
ok('[audit] update: erişim (atama) alanı YOK; atama tablosuna yazılmadı', !str_contains($au['new_values'], 'erisim') && (int)$db->query('SELECT COUNT(*) FROM mail_account_users')->fetchColumn() === 0, $au['new_values']);
$h = sayfa_render('mail_hesaplar.php', ['duzenle' => '1']);
ok('[kaydet] append_sent işaretli kaydedildi', (bool)preg_match('/name="append_sent" value="1" checked/', $h));
// Doğrulama hatası: işaretlenmeyen kutu POST\'tan dolar (DB\'den değil)
$bozuk = $duz; $bozuk['imap_host'] = 'http://evil'; unset($bozuk['append_sent']); $bozuk['kullanicilar'] = ['2'];
$h = sayfa_render('mail_hesaplar.php', ['duzenle' => '1'], $bozuk);
ok('[form] hata sonrası işareti KALDIRILAN append_sent işaretsiz kalır (DB\'deki 1 geri basılmaz)', str_contains($h, 'sunucu adı geçersiz') && !preg_match('/name="append_sent" value="1" checked/', $h));
ok('[form] kullanıcı ataması listesi YOK (şirket içi model)', !str_contains($h, 'kullanicilar[]') && !str_contains($h, 'Erişebilecek kullanıcılar'));
ok('[form] hata sonrası düzenleme modu korunur (gizli id)', str_contains($h, 'name="id" value="1"'));
ok('[form] hata sonrası şifre geri basılmaz', !str_contains($h, 'YeniImapSir'));
ok('[form] #666 sabit renk yok, muted değişkeni', !str_contains((string)file_get_contents($ROOT . '/mail_hesaplar.php'), '#666') && str_contains((string)file_get_contents($ROOT . '/assets/mail.css'), '.mail-ince { color: var(--muted)'));
$tek = $db->prepare("SELECT COUNT(*) FROM mail_accounts WHERE email = ?");
$ya = $duz; unset($ya['id']); $ya['email'] = 'yeni-hesap@asya.com'; $ya['imap_pass'] = 'P1'; $ya['smtp_pass'] = 'P2'; $ya['kullanicilar'] = [];
$r = sayfa_render('mail_hesaplar.php', [], $ya);
$tek->execute(['yeni-hesap@asya.com']);
ok('[kaydet] yeni hesap PRG; refresh simülasyonu "zaten var" hatası verirdi, artık yönlendirme', $r === '__YONLENDIR__mail_hesaplar.php' && (int)$tek->fetchColumn() === 1);
$ca = $db->query("SELECT new_values FROM audit_log WHERE action = 'mail_account_create' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('[audit] create: alanlar yeni değerlerle, şifre değeri YOK', str_contains((string)$ca, '"email":"yeni-hesap@asya.com"') && !str_contains((string)$ca, '"P1"') && !str_contains((string)$ca, '"P2"') && str_contains((string)$ca, 'sifre_degisti'));
// Atama tablosu yok olsa da hesap kaydı ÇALIŞIR (mail_account_users okunmaz/yazılmaz)
$db->exec('ALTER TABLE mail_account_users RENAME TO mail_account_users_x');
$ya2 = $ya; $ya2['email'] = 'atama-yok@asya.com'; $ya2['kullanicilar'] = ['2'];
$r = sayfa_render('mail_hesaplar.php', [], $ya2);
$db->exec('ALTER TABLE mail_account_users_x RENAME TO mail_account_users');
$tek->execute(['atama-yok@asya.com']);
ok('[kaydet] atama tablosu olmasa da hesap yazılır', (int)$tek->fetchColumn() === 1 && $r === '__YONLENDIR__mail_hesaplar.php', substr($r, 0, 120));
ok('[kaydet] hata sonrası PDO transaction açık kalmadı', !$db->inTransaction());

echo "\n=== 7. Webmail şeması kurulu: klasörler, taşı/sil, şirket içi görünürlük ===\n";
mail_test_v2_kur($db);
ok("v2 şeması owner_user_id eklemez (sahip kavramı yok)", !mail_v2_kolon_var($db, "mail_accounts", "owner_user_id"));
$db->exec("UPDATE mail_accounts SET sync_folder = 'INBOX', sent_folder = 'Sent' WHERE id = 1");
mail_klasor_kaydet($db, $db->query('SELECT * FROM mail_accounts WHERE id = 1')->fetch(PDO::FETCH_ASSOC), [
    ['ad' => 'INBOX', 'ham' => 'INBOX', 'ayirac' => '/', 'nitelik' => [], 'ozel' => null, 'secilebilir' => true, 'rol' => 'inbox'],
    ['ad' => 'Sent', 'ham' => 'Sent', 'ayirac' => '/', 'nitelik' => ['\\Sent'], 'ozel' => '\\Sent', 'secilebilir' => true, 'rol' => 'sent'],
    ['ad' => 'Trash', 'ham' => 'Trash', 'ayirac' => '/', 'nitelik' => ['\\Trash'], 'ozel' => '\\Trash', 'secilebilir' => true, 'rol' => 'trash'],
    ['ad' => 'Archive', 'ham' => 'Archive', 'ayirac' => '/', 'nitelik' => ['\\Archive'], 'ozel' => '\\Archive', 'secilebilir' => true, 'rol' => 'archive'],
    ['ad' => 'OGL DE', 'ham' => 'OGL DE', 'ayirac' => '/', 'nitelik' => [], 'ozel' => null, 'secilebilir' => true, 'rol' => 'custom'],
], '2026-12-01 09:00:00');
$ins->execute([1, 900, sha1('ogl1'), 'OGL KLASÖR MAİLİ', 'OGL', 'o', null]);
$oglMid = (int)$db->lastInsertId();
$db->exec("UPDATE mail_messages SET folder = 'OGL DE' WHERE id = $oglMid");
$ins->execute([1, 901, sha1('cop1'), 'ÇÖPTEKİ MAİL', 'C', 'c', null]);
$copMid = (int)$db->lastInsertId();
$db->exec("UPDATE mail_messages SET folder = 'Trash' WHERE id = $copMid");
$ins->execute([1, 902, sha1('sil1'), 'SİLİNMİŞ MAİL', 'S', 's', null]);
$db->exec("UPDATE mail_messages SET deleted_at = '2026-12-01 10:00:00' WHERE id = " . (int)$db->lastInsertId());
$db->exec("UPDATE mail_messages SET deleted_at = '2026-12-01 10:00:00' WHERE subject LIKE 'Sayfa maili%'"); // sayfa kıstırma örnekleri: silinmiş sayılır
$IS_ADMIN = false; $PERMS = ['mail.read', 'mail.reply', 'mail.send']; $UID = 2;
$h = sayfa_render('mail.php');
$oglK = (int)$db->query("SELECT id FROM mail_folders WHERE account_id = 1 AND name = 'OGL DE'")->fetchColumn();
ok('v2: mail.read tüm AKTİF hesapları görür ; PASİF hesap görünmez', str_contains($h, 'data-hesap="1"') && !str_contains($h, 'data-hesap="' . $gizliHesap . '"') && !str_contains($h, 'GİZLİ HESAP MAİLİ'));
ok('v2: rol klasörleri (Arşiv · Çöp · Gönderilmiş) + Yıldızlı + özel klasör (OGL DE)', str_contains($h, 'data-filtre="rol:archive"') && str_contains($h, 'data-filtre="rol:trash"') && str_contains($h, 'data-filtre="rol:sent"') && str_contains($h, 'data-filtre="yildiz"') && str_contains($h, 'data-filtre="k' . $oglK . '"') && str_contains($h, '>OGL DE<'));
ok('v2: Gelen yalnız gelen kutusu klasörü (özel klasör / Çöp / silinmiş YOK)', str_contains($h, 'Kalın') && !str_contains($h, 'OGL KLASÖR MAİLİ') && !str_contains($h, 'ÇÖPTEKİ MAİL') && !str_contains($h, 'SİLİNMİŞ MAİL'));
ok('v2: toplu işlem çubuğunda Yıldız · Taşı (klasör listesi) · Sil', str_contains($h, 'value="yildiz"') && str_contains($h, 'name="hedef"') && str_contains($h, 'value="tasi"') && str_contains($h, 'value="sil"') && str_contains($h, '>OGL DE</option>'));
ok('"Hesaplar" bağlantısı yönetici OLMAYANA görünmez (hesapları yalnız yönetici yönetir)', !str_contains($h, 'href="mail_hesaplar.php"'));
$h = sayfa_render('mail.php', ['k' => (string)$oglK]);
ok('v2: ?k=<klasör> o klasörün maillerini listeler, başlık klasör adı', str_contains($h, 'OGL KLASÖR MAİLİ') && !str_contains($h, 'Kalın') && (bool)preg_match('/class="mail-liste-baslik">OGL DE/', $h));
$h = sayfa_render('mail.php', ['f' => 'rol:trash']);
ok('v2: Çöp görünümünde "Kalıcı sil" (onaylı), normal "Sil" yok', str_contains($h, 'ÇÖPTEKİ MAİL') && str_contains($h, 'value="sil_kalici"') && !str_contains($h, 'value="sil" '));
$h = sayfa_render('mail.php', ['m' => (string)$copMid]);
ok('v2: Çöp\'teki mailin okuyucusunda "Kalıcı sil"', str_contains($h, 'value="sil_kalici"') && str_contains($h, 'aria-label="Kalıcı sil"'));
$h = sayfa_render('mail.php', ['m' => (string)$mid]);
$arac = preg_match('#<form method="post" class="mail-satir-form mail-arac-form">.*?</form>#s', $h, $mm) ? $mm[0] : '';
ok('v2: okuyucu araç çubuğu: Yıldız · Taşı (mevcut klasör ve Çöp hariç) · Sil', str_contains($arac, 'value="yildiz"') && str_contains($arac, '>OGL DE</option>') && !str_contains($arac, 'h1:INBOX"') && !str_contains($arac, 'h1:Trash') && str_contains($arac, 'value="sil"'));
$k2 = (int)$db->query("SELECT id FROM mail_folders WHERE account_id = $gizliHesap LIMIT 1")->fetchColumn();
$h = sayfa_render('mail.php', ['k' => (string)($k2 ?: 999999)]);
ok('v2: yabancı hesabın klasör id\'si yok sayılır → Gelen', str_contains($h, 'Kalın'));
$plan = mail_web_tasima_plani($db, [$mid, $gizliMid], [1], 'rol:archive');
ok('v2: taşıma planı yalnız görünür hesaptaki maili kapsar, rol → hesabın klasör adı', count($plan) === 1 && $plan[0]['klasor'] === 'Archive' && $plan[0]['ids'] === [$mid]);
ok('v2: "h<id>:ad" hedefi başka hesabın klasörüne taşıyamaz', mail_web_tasima_plani($db, [$mid], [1], 'h' . $gizliHesap . ':INBOX') === [] && mail_web_tasima_plani($db, [$mid], [1], 'h1:YOK') === []);
$IS_ADMIN = true; $PERMS = []; $UID = 9;
$h = sayfa_render('mail.php');
ok('yönetici tüm hesapları görür (pasif dahil) + "Hesaplar" bağlantısı', str_contains($h, 'data-hesap="1"') && str_contains($h, 'data-hesap="' . $gizliHesap . '"') && str_contains($h, 'Kalın') && str_contains($h, 'href="mail_hesaplar.php"'));
$h = sayfa_render('mail.php', ['m' => (string)$mid]);
ok('yönetici her hesabın mailini açar', str_contains($h, 'Merhaba gövde'));

// Anahtar yokken yönetici uyarısı
putenv('MAIL_MASTER_KEY');
$IS_ADMIN = true; $PERMS = []; $UID = 9;
$h = sayfa_render('mail.php');
ok('anahtar yoksa yönetici uyarı görüyor', str_contains($h, 'Şifreleme anahtarı tanımlı değil'));
$hesapOnce = (int)$db->query('SELECT COUNT(*) FROM mail_accounts')->fetchColumn();
$h = sayfa_render('mail_hesaplar.php', [], array_merge($post, ['email' => 'yeni@asya.com']));
ok('anahtar yokken hesap kaydı reddediliyor', str_contains($h, 'MAIL_MASTER_KEY') && (int)$db->query('SELECT COUNT(*) FROM mail_accounts')->fetchColumn() === $hesapOnce);

mail_test_bitir();
