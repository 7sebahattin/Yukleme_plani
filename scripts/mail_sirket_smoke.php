<?php
// =========================================================
// scripts/mail_sirket_smoke.php — Mail Merkezi ŞİRKET İÇİ hesap modeli (sahip kararı 2026-12-20; 2026-12-19 kişisel modelin yerine)
//   php scripts/mail_sirket_smoke.php   → çıkış kodu 0 = tüm testler geçti
//
// Bellek içi SQLite (_mail_test_lib.php) + v2 kolonları (siparis_tara, signature …) testte ALTER ile eklenir.
// Kapsam: hesapları YALNIZ yönetici ekler/düzenler (mail_hesaplar.php require_mail('admin')) · Roller'de mail.read olan HERKES
// tüm AKTİF hesapları görür (atama yok) · yönetici pasif dahil hepsini görür · rozet yalnız aktif hesaplar ·
// mail_siparis_hesap_idleri = aktif + siparis_tara · owner_user_id okunmaz/yazılmaz · siparis_tara + imza alanları, çeviri bölümü yok.
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
require_once $ROOT . '/config/mail_imap.php';
require_once $ROOT . '/config/mail_mime.php';
require_once $ROOT . '/config/mail_sync.php';
require_once $ROOT . '/config/mail_view.php';
require_once $ROOT . '/config/siparis_mail.php';

if (!function_exists('mail_v2_kolon_var')) {
    function mail_v2_kolon_var(PDO $pdo, string $tablo, string $kolon): bool
    {
        if (!preg_match('/^[a-z_]+$/', $tablo . $kolon)) return false;
        try { $pdo->query("SELECT `$kolon` FROM `$tablo` LIMIT 0"); return true; } catch (PDOException $e) { return false; }
    }
}

function sayfa_render(string $dosya, array $get = [], array $post = []): string {
    global $ROOT;
    $src = (string)file_get_contents($ROOT . '/' . $dosya);
    $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth|mail_core|mail_imap|mail_mime|mail_sync|mail_view|siparis_mail|mail_translate|mail_smtp|mail_outbox)\.php';\s*$/m", '', $src);
    $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
    $tmp = sys_get_temp_dir() . '/mail_sirket_' . getmypid() . '_' . basename($dosya);
    file_put_contents($tmp, $src);
    $_GET = $get; $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    $_SERVER['PHP_SELF'] = '/' . basename($dosya);
    ob_start();
    try { include $tmp; }
    catch (MailTestYonlendirme $e) { ob_end_clean(); return '__YONLENDIR__' . $e->url; }
    catch (Throwable $e) { ob_end_clean(); return '__HATA__' . $e->getMessage(); }
    finally { @unlink($tmp); }
    return (string)ob_get_clean();
}

$db = db();
mail_test_diger_tablolar($db);
mail_test_anahtar_kur();
mail_test_sema_kur($db);
$IS_ADMIN = false; $PERMS = ['mail.read']; $UID = 2;

echo "=== 0. v2 kolonları yokken ===\n";
ok('v2 kolonları yokken mail_hesap_v2_mi() false', mail_hesap_v2_mi($db) === false);
ok('kişisel model fonksiyonları KALDIRILDI', !function_exists('mail_kisisel_mi') && !function_exists('mail_hesap_sahibi_mi'));
$eski = mail_hesap_kaydet(['label' => 'Eski', 'email' => 'eski@ornek.test', 'imap_host' => 'i.t.com', 'imap_user' => 'e', 'imap_pass' => 'p-e-1', 'smtp_host' => 's.t.com', 'smtp_user' => 'e', 'smtp_pass' => 'p-e-2', 'siparis_tara' => '1', 'signature' => 'X'], null, 1, $db);
ok('v2 öncesi hesap kaydı v2 alanlarını yazmaya çalışmaz (kolon yok, kayıt başarılı)', $eski['ok'], json_encode($eski));
ok('v2 öncesi mail_siparis_hesap_idleri = tüm aktif hesaplar', mail_siparis_hesap_idleri($db) === [$eski['id']]);
ok('v2 öncesi de mail.read tüm aktif hesapları görür (model şemadan bağımsız)', mail_gorunur_hesap_idleri(2, $db, false) === [$eski['id']]);
$db->exec('DELETE FROM mail_accounts');

foreach (['owner_user_id INT NULL', 'siparis_tara TINYINT(1) NOT NULL DEFAULT 0', 'signature TEXT NULL', 'trash_folder VARCHAR(100) NULL',
          'drafts_folder VARCHAR(100) NULL', 'junk_folder VARCHAR(100) NULL', 'archive_folder VARCHAR(100) NULL'] as $k) {
    $db->exec('ALTER TABLE mail_accounts ADD COLUMN ' . $k);
}

echo "\n=== 1. Görünürlük: mail.read = tüm aktif hesaplar ===\n";
ok('v2 kolonları kurulunca mail_hesap_v2_mi() true', mail_hesap_v2_mi($db) === true);
$h = static fn(string $e, array $ek = []) => mail_hesap_kaydet(array_merge(['label' => 'Kutu ' . $e, 'email' => $e, 'imap_host' => 'i.t.com', 'imap_user' => $e,
    'imap_pass' => 'p-i-1', 'smtp_host' => 's.t.com', 'smtp_user' => $e, 'smtp_pass' => 'p-s-1'], $ek), null, 1, $db);
$rA = $h('ogl@ornek.test', ['siparis_tara' => '1', 'signature' => "Saygılarımla,\r\nSatış"]);
$rB = $h('muhasebe@ornek.test');
$rC = $h('frugro@ornek.test', ['siparis_tara' => '1']);
$A = $rA['id']; $B = $rB['id']; $C = $rC['id'];
ok('hesaplar kaydedildi', $rA['ok'] && $rB['ok'] && $rC['ok'], json_encode([$rA, $rB, $rC]));
ok('owner_user_id YAZILMAZ (sahip kavramı yok)', (int)$db->query('SELECT COUNT(*) FROM mail_accounts WHERE owner_user_id IS NOT NULL')->fetchColumn() === 0);
$sA = mail_hesap_goster($A, $db);
ok('siparis_tara + imza kaydedildi (imza satır sonu \\n, büyütülmedi)', (int)$sA['siparis_tara'] === 1 && $sA['signature'] === "Saygılarımla,\nSatış" && (int)mail_hesap_goster($B, $db)['siparis_tara'] === 0);
ok('mail.read: kullanıcı 2 ve 3 AYNI tüm aktif hesapları görür', mail_gorunur_hesap_idleri(2, $db, false) === [$A, $B, $C] && mail_gorunur_hesap_idleri(3, $db, false) === [$A, $B, $C]);
$PERMS = [];
ok('mail.read yok → hiçbir hesap', mail_gorunur_hesap_idleri(4, $db, false) === []);
$PERMS = ['mail.read'];
$db->exec("INSERT INTO mail_account_users (account_id, user_id) VALUES ($B, 2)");
ok('eski mail_account_users satırları görünürlüğü ETKİLEMEZ', mail_gorunur_hesap_idleri(3, $db, false) === [$A, $B, $C]);
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $B");
ok('PASİF hesap mail.read\'e görünmez, yönetici görür', mail_gorunur_hesap_idleri(2, $db, false) === [$A, $C] && mail_gorunur_hesap_idleri(1, $db, true) === [$A, $B, $C]);
$db->exec("UPDATE mail_accounts SET is_active = 1 WHERE id = $B");

echo "\n=== 2. Rozet sayıları (aktif hesaplar, herkese aynı) ===\n";
$ins = $db->prepare("INSERT INTO mail_messages (account_id, folder, uidvalidity, uid, message_id_hash, subject, from_addr, received_at, body_text, is_read, needs_reply, to_addrs, cc_addrs)
    VALUES (?, 'INBOX', 1, ?, ?, 'K', 'x@y.com', ?, 'g', 0, 1, '[]', '[]')");
$u = 0;
foreach ([[$A, 3], [$B, 5], [$C, 7]] as [$hid, $n]) for ($i = 0; $i < $n; $i++) $ins->execute([$hid, ++$u, sha1('m' . $u), '2026-10-01 10:00:00']);
ok('okunmamış toplam: mail.read 15 (kullanıcıdan bağımsız)', mail_okunmamis_toplam(2, $db, false) === 15 && mail_okunmamis_toplam(3, $db, false) === 15);
ok('yönetici rozeti 15', mail_okunmamis_toplam(1, $db, true) === 15);
ok('hesap başı sayılar toplamla birebir', mail_okunmamis_sayilari(2, $db, false) === [$A => 3, $B => 5, $C => 7]);
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $B");
ok('PASİF hesap rozete girmez (yönetici sekmesinde 0)', mail_okunmamis_toplam(1, $db, true) === 10 && mail_okunmamis_sayilari(1, $db, true) === [$A => 3, $B => 0, $C => 7]);
$db->exec("UPDATE mail_accounts SET is_active = 1 WHERE id = $B");
$IS_ADMIN = true; $PERMS = []; $UID = 1;
ok('nav_mail_okunmamis (kenar çubuğu): yönetici 15', nav_mail_okunmamis(true) === 15);
$IS_ADMIN = false; $PERMS = ['mail.read']; $UID = 2;
ok('nav_mail_okunmamis: mail.read 15', nav_mail_okunmamis(true) === 15);

echo "\n=== 3. Sipariş taraması kapsamı ===\n";
ok('mail_siparis_hesap_idleri = AKTİF + siparis_tara (kimin sorduğundan bağımsız)', mail_siparis_hesap_idleri($db) === [$A, $C]);
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $C");
ok('pasif hesap siparis_tara açık olsa da taranmaz', mail_siparis_hesap_idleri($db) === [$A]);
$db->exec("UPDATE mail_accounts SET is_active = 1 WHERE id = $C");

echo "\n=== 4. Hesap kaydı ===\n";
$duz = ['label' => 'Değişti', 'email' => 'muhasebe@ornek.test', 'imap_host' => 'i.t.com', 'imap_user' => 'muhasebe@ornek.test', 'smtp_host' => 's.t.com', 'smtp_user' => 'muhasebe@ornek.test'];
$r = mail_hesap_kaydet($duz + ['siparis_tara' => '1'], $B, 1, $db);
ok('düzenleme: siparis_tara açıldı', $r['ok'] && mail_hesap_goster($B, $db)['label'] === 'Değişti' && (int)mail_hesap_goster($B, $db)['siparis_tara'] === 1);
$r = mail_hesap_kaydet($duz, $B, 1, $db);
ok('işaretsiz kutu siparis_tara\'yı kapatır', $r['ok'] && (int)mail_hesap_goster($B, $db)['siparis_tara'] === 0);
ok('olmayan hesap düzenlenemez', !mail_hesap_kaydet($duz, 9999, 1, $db)['ok']);
ok('imza en çok MAIL_IMZA_MAX karakter', mb_strlen(mail_hesap_dogrula(['signature' => str_repeat('ş', MAIL_IMZA_MAX + 50)], false)['veri']['signature']) === MAIL_IMZA_MAX);
$fk = mail_hesap_audit_fark(['siparis_tara' => 0], ['siparis_tara' => 1, 'signature' => 'gizli imza']);
ok('audit farkı siparis_tara\'yı yazar, imza METNİNİ yazmaz', ($fk['yeni']['siparis_tara'] ?? null) === '1' && !str_contains(json_encode($fk), 'gizli imza'));

echo "\n=== 5. mail_hesaplar.php (yalnız yönetici, tüm hesaplar) ===\n";
$tok = (function () { ob_start(); $t = csrf_token(); ob_end_clean(); return $t; })();
$IS_ADMIN = false; $PERMS = ['mail.read', 'mail.reply', 'mail.send']; $UID = 2;
$r = sayfa_render('mail_hesaplar.php');
ok('mail.read/send olan ama yönetici OLMAYAN kullanıcı sayfaya giremez (403)', str_starts_with($r, '__HATA__forbidden'), substr($r, 0, 120));
$r = sayfa_render('mail_hesaplar.php', [], ['csrf' => $tok, 'islem' => 'durum', 'id' => (string)$A, 'hedef' => '0']);
ok('yönetici olmayan pasifleştiremez (403, hesap aktif kalır)', str_starts_with($r, '__HATA__forbidden') && (int)mail_hesap_goster($A, $db)['is_active'] === 1);
$IS_ADMIN = false; $PERMS = ['mail.admin']; $UID = 5;
$hp = sayfa_render('mail_hesaplar.php');
ok('mail.admin sayfayı açar; TÜM hesaplar listelenir', !str_contains($hp, '__HATA__') && str_contains($hp, 'ogl@ornek.test') && str_contains($hp, 'muhasebe@ornek.test') && str_contains($hp, 'frugro@ornek.test'), substr($hp, 0, 200));
$IS_ADMIN = true; $PERMS = []; $UID = 1;
$hp = sayfa_render('mail_hesaplar.php');
ok('yönetici: tüm hesaplar + "Sipariş taraması" sütunu', str_contains($hp, 'ogl@ornek.test') && str_contains($hp, 'muhasebe@ornek.test') && str_contains($hp, '<th>Sipariş taraması</th>') && str_contains($hp, 'Sipariş taramasına açık'));
ok('bilgi metni: aktif kutuları Mail Merkezi izni olan tüm kullanıcılar görür', str_contains($hp, 'Mail Merkezi izni olan tüm kullanıcılar görür'));
ok('form: "Sipariş taramasına aç" + otomatik tarama açıklaması + İmza (data-buyuk-harf="hayir")', str_contains($hp, 'name="siparis_tara"') && str_contains($hp, 'otomatik okur')
    && (bool)preg_match('/<textarea name="signature"[^>]*data-buyuk-harf="hayir"/', $hp));
ok('kullanıcı ataması (kullanicilar[]) ve çeviri bölümü YOK', !str_contains($hp, 'kullanicilar[]') && !str_contains($hp, 'kullanicilar_gonderildi') && !str_contains($hp, 'translate_enabled') && !str_contains($hp, 'DeepSeek'));
$r = sayfa_render('mail_hesaplar.php', ['duzenle' => (string)$B]);
ok('yönetici herhangi bir hesabı düzenleme ekranında açar', !str_contains($r, '__HATA__') && str_contains($r, 'Hesabı Düzenle') && str_contains($r, 'muhasebe@ornek.test'));
$r = sayfa_render('mail_hesaplar.php', [], ['csrf' => $tok, 'islem' => 'durum', 'id' => (string)$B, 'hedef' => '0']);
ok('yönetici pasifleştirir (PRG)', $r === '__YONLENDIR__mail_hesaplar.php' && (int)mail_hesap_goster($B, $db)['is_active'] === 0);
sayfa_render('mail_hesaplar.php', [], ['csrf' => $tok, 'islem' => 'durum', 'id' => (string)$B, 'hedef' => '1']);
$yeniPost = ['csrf' => $tok, 'islem' => 'kaydet', 'label' => 'İkinci', 'email' => 'ikinci@ornek.test', 'imap_host' => 'i.t.com', 'imap_port' => '993', 'imap_security' => 'ssl',
    'imap_user' => 'ikinci@ornek.test', 'imap_pass' => 'p-yeni-1', 'smtp_host' => 's.t.com', 'smtp_port' => '465', 'smtp_security' => 'ssl', 'smtp_user' => 'ikinci@ornek.test',
    'smtp_pass' => 'p-yeni-2', 'sync_folder' => 'INBOX', 'initial_days' => '30', 'siparis_tara' => '1', 'signature' => 'İmza satırı', 'kullanicilar_gonderildi' => '1', 'kullanicilar' => ['3']];
$r = sayfa_render('mail_hesaplar.php', [], $yeniPost);
$yid = (int)$db->query("SELECT id FROM mail_accounts WHERE email = 'ikinci@ornek.test'")->fetchColumn();
ok('sayfadan yeni hesap: siparis_tara + imza yazıldı, atama YAZILMADI', $r === '__YONLENDIR__mail_hesaplar.php' && $yid > 0
    && (int)mail_hesap_goster($yid, $db)['siparis_tara'] === 1 && mail_hesap_goster($yid, $db)['signature'] === 'İmza satırı'
    && (int)$db->query("SELECT COUNT(*) FROM mail_account_users WHERE account_id = $yid")->fetchColumn() === 0);
$au = $db->query("SELECT new_values FROM audit_log WHERE action = 'mail_account_create' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('audit: imza METNİ ve parola yok; imza_degisti bayrağı var', is_string($au) && !str_contains($au, 'İmza satırı') && !str_contains($au, 'p-yeni') && str_contains($au, 'imza_degisti'), (string)$au);
$IS_ADMIN = false; $PERMS = ['mail.read']; $UID = 3;
ok('yeni hesabı mail.read olan herkes hemen görür', in_array($yid, mail_gorunur_hesap_idleri(3, $db, false), true));

mail_test_bitir();
