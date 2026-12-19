<?php
// =========================================================
// scripts/mail_kisisel_smoke.php — Mail v2 KİŞİSEL hesap modeli (F1; sahip kararı 2026-12-19)
//   php scripts/mail_kisisel_smoke.php   → çıkış kodu 0 = tüm testler geçti
//
// Bellek içi SQLite (_mail_test_lib.php) + v2 kolonları (owner_user_id, siparis_tara, signature …) testte ALTER ile eklenir.
// config/mail_v2_sema.php henüz yoksa mail_v2_kolon_var() burada SADE bir yedekle tanımlanır (kolon gerçekten var mı?).
// Kapsam: sahip yalnız kendi hesabını görür · yönetici başkasınınkini GÖRMEZ · rozet sayıları yalnız kendi AKTİF hesapları ·
// mail_siparis_hesap_idleri = aktif + siparis_tara · sahip olmayan düzenleyemez · atamalar yazılmaz · mail_hesaplar.php
// herkese (mail.read) açık, yalnız kendi hesapları, başkasının hesabında 403, siparis_tara + imza alanları, çeviri bölümü yok.
// Eski model (kolonlar yokken) davranışı mail_core_smoke / mail_ui_smoke / mail_wave3a_smoke'ta sabittir.
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
require_once $ROOT . '/config/mail_imap.php';
require_once $ROOT . '/config/mail_mime.php';
require_once $ROOT . '/config/mail_sync.php';
require_once $ROOT . '/config/mail_view.php';

if (!function_exists('mail_v2_kolon_var')) {
    function mail_v2_kolon_var(PDO $pdo, string $tablo, string $kolon): bool
    {
        if (!preg_match('/^[a-z_]+$/', $tablo . $kolon)) return false;
        try { $pdo->query("SELECT `$kolon` FROM `$tablo` LIMIT 0"); return true; } catch (PDOException $e) { return false; }
    }
}
function user_permissions(int $uid): array { return in_array($uid, [2, 3], true) ? ['mail.read'] : []; }

function sayfa_render(string $dosya, array $get = [], array $post = []): string {
    global $ROOT;
    $src = (string)file_get_contents($ROOT . '/' . $dosya);
    $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth|mail_core|mail_imap|mail_mime|mail_sync|mail_view|mail_translate|mail_smtp|mail_outbox)\.php';\s*$/m", '', $src);
    $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
    $tmp = sys_get_temp_dir() . '/mail_kisisel_' . getmypid() . '_' . basename($dosya);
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

echo "=== 0. Kolonlar yokken ESKİ model ===\n";
ok('v2 kolonları yokken mail_kisisel_mi() false (eski davranış)', mail_kisisel_mi($db) === false);
$eski = mail_hesap_kaydet(['label' => 'Eski', 'email' => 'eski@asya.com', 'imap_host' => 'i.t.com', 'imap_user' => 'e', 'imap_pass' => 'p-e-1', 'smtp_host' => 's.t.com', 'smtp_user' => 'e', 'smtp_pass' => 'p-e-2', 'siparis_tara' => '1', 'signature' => 'X'], null, 1, $db);
ok('eski modelde hesap kaydı v2 alanlarını yazmaya çalışmaz (kolon yok, kayıt başarılı)', $eski['ok'], json_encode($eski));
ok('eski modelde mail_siparis_hesap_idleri = tüm aktif hesaplar', mail_siparis_hesap_idleri($db) === [$eski['id']]);
ok('eski modelde yönetici tüm hesapları görür', mail_gorunur_hesap_idleri(9, $db, true) === [$eski['id']]);
$db->exec('DELETE FROM mail_accounts');

// v2 şeması (config/mail_v2_sema.php'nin kurduğu kolonlar; testte elle)
foreach (['owner_user_id INT NULL', 'siparis_tara TINYINT(1) NOT NULL DEFAULT 0', 'signature TEXT NULL', 'trash_folder VARCHAR(100) NULL',
          'drafts_folder VARCHAR(100) NULL', 'junk_folder VARCHAR(100) NULL', 'archive_folder VARCHAR(100) NULL'] as $k) {
    $db->exec('ALTER TABLE mail_accounts ADD COLUMN ' . $k);
}

echo "\n=== 1. Kişisel görünürlük ===\n";
ok('v2 kolonları kurulunca mail_kisisel_mi() true', mail_kisisel_mi($db) === true);
$h = static fn(string $e, int $sahip, array $ek = []) => mail_hesap_kaydet(array_merge(['label' => 'Kutu ' . $e, 'email' => $e, 'imap_host' => 'i.t.com', 'imap_user' => $e,
    'imap_pass' => 'p-i-1', 'smtp_host' => 's.t.com', 'smtp_user' => $e, 'smtp_pass' => 'p-s-1'], $ek), null, $sahip, $db);
$rA = $h('a2@asya.com', 2, ['siparis_tara' => '1', 'signature' => "Saygılarımla,\r\nAhmet"]);
$rB = $h('b3@asya.com', 3);
$rC = $h('c1@asya.com', 1, ['siparis_tara' => '1']);
$A = $rA['id']; $B = $rB['id']; $C = $rC['id'];
ok('hesaplar kaydedildi', $rA['ok'] && $rB['ok'] && $rC['ok'], json_encode([$rA, $rB, $rC]));
$sahip = $db->query('SELECT id, owner_user_id FROM mail_accounts ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
ok('yeni hesabın sahibi = ekleyen kullanıcı (owner_user_id)', (int)$sahip[$A] === 2 && (int)$sahip[$B] === 3 && (int)$sahip[$C] === 1, json_encode($sahip));
$sA = mail_hesap_goster($A, $db);
ok('siparis_tara + imza kaydedildi (imza satır sonu \\n, büyütülmedi)', (int)$sA['siparis_tara'] === 1 && $sA['signature'] === "Saygılarımla,\nAhmet" && (int)mail_hesap_goster($B, $db)['siparis_tara'] === 0);
ok('sahip yalnız KENDİ hesabını görür', mail_gorunur_hesap_idleri(2, $db, false) === [$A] && mail_gorunur_hesap_idleri(3, $db, false) === [$B]);
ok('YÖNETİCİ başkasının hesabını GÖRMEZ (yalnız kendi)', mail_gorunur_hesap_idleri(1, $db, true) === [$C] && !mail_hesap_gorunur_mu($A, 1, $db, true));
ok('hesabı olmayan kullanıcı hiçbir hesabı görmez', mail_gorunur_hesap_idleri(4, $db, false) === [] && mail_gorunur_hesap_idleri(4, $db, true) === []);
ok('mail_hesap_sahibi_mi: sahip true, yönetici/başkası false', mail_hesap_sahibi_mi($db, $A, 2) && !mail_hesap_sahibi_mi($db, $A, 1) && !mail_hesap_sahibi_mi($db, $A, 3) && !mail_hesap_sahibi_mi($db, 999, 2));
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $A");
ok('PASİF kendi hesabı sahibine görünür kalır (yeniden açabilsin)', mail_gorunur_hesap_idleri(2, $db, false) === [$A]);
$db->exec("UPDATE mail_accounts SET is_active = 1 WHERE id = $A");
// eski atama satırları v2'de etkisiz
$db->exec("INSERT INTO mail_account_users (account_id, user_id) VALUES ($B, 2)");
ok('eski mail_account_users ataması v2\'de görünürlük VERMEZ', mail_gorunur_hesap_idleri(2, $db, false) === [$A]);
mail_hesap_kullanici_ata($C, [2, 3], $db);
ok('mail_hesap_kullanici_ata v2\'de hiçbir şey yazmaz (atama kullanılmaz)', (int)$db->query("SELECT COUNT(*) FROM mail_account_users WHERE account_id = $C")->fetchColumn() === 0);

echo "\n=== 2. Rozet sayıları (yalnız kendi aktif hesapları) ===\n";
$ins = $db->prepare("INSERT INTO mail_messages (account_id, folder, uidvalidity, uid, message_id_hash, subject, from_addr, received_at, body_text, is_read, needs_reply, to_addrs, cc_addrs)
    VALUES (?, 'INBOX', 1, ?, ?, 'K', 'x@y.com', ?, 'g', 0, 1, '[]', '[]')");
$u = 0;
foreach ([[$A, 3], [$B, 5], [$C, 7]] as [$hid, $n]) for ($i = 0; $i < $n; $i++) $ins->execute([$hid, ++$u, sha1('m' . $u), '2026-10-01 10:00:00']);
ok('okunmamış toplam: sahip yalnız kendi (2→3, 3→5)', mail_okunmamis_toplam(2, $db, false) === 3 && mail_okunmamis_toplam(3, $db, false) === 5);
ok('YÖNETİCİ rozeti başkalarının okunmamışını SAYMAZ (yalnız kendi 7)', mail_okunmamis_toplam(1, $db, true) === 7);
ok('hesabı olmayanın rozeti 0', mail_okunmamis_toplam(4, $db, true) === 0);
ok('hesap başı sayılar toplamla birebir (sahip)', mail_okunmamis_sayilari(2, $db, false) === [$A => 3] && array_sum(mail_okunmamis_sayilari(1, $db, true)) === mail_okunmamis_toplam(1, $db, true));
ok('cevapsız-eski sayacı da yalnız kendi hesapları', mail_cevapsiz_eski_sayisi(2, 24, $db, false) === 3 && mail_cevapsiz_eski_sayisi(1, 24, $db, true) === 7);
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $A");
ok('PASİF kendi hesabı rozete girmez; hesap başı 0 (toplamla tutarlı)', mail_okunmamis_toplam(2, $db, false) === 0 && mail_okunmamis_sayilari(2, $db, false) === [$A => 0]);
$db->exec("UPDATE mail_accounts SET is_active = 1 WHERE id = $A");
$IS_ADMIN = true; $PERMS = []; $UID = 1; nav_mail_okunmamis(true);
ok('nav_mail_okunmamis (kenar çubuğu rozeti): yönetici yalnız kendi hesabını sayar', nav_mail_okunmamis(true) === 7);
$IS_ADMIN = false; $PERMS = ['mail.read']; $UID = 2;
ok('nav_mail_okunmamis: kullanıcı 2 yalnız kendi hesabı', nav_mail_okunmamis(true) === 3);

echo "\n=== 3. Sipariş taraması kapsamı ===\n";
ok('mail_siparis_hesap_idleri = AKTİF + siparis_tara (kimin sorduğundan bağımsız)', mail_siparis_hesap_idleri($db) === [$A, $C]);
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $C");
ok('pasif hesap siparis_tara açık olsa da taranmaz', mail_siparis_hesap_idleri($db) === [$A]);
$db->exec("UPDATE mail_accounts SET is_active = 1 WHERE id = $C");

echo "\n=== 4. Düzenleme yalnız sahibine ===\n";
$duz = ['label' => 'Değişti', 'email' => 'b3@asya.com', 'imap_host' => 'i.t.com', 'imap_user' => 'b3@asya.com', 'smtp_host' => 's.t.com', 'smtp_user' => 'b3@asya.com'];
$r = mail_hesap_kaydet($duz, $B, 1, $db);
ok('YÖNETİCİ başkasının hesabını DÜZENLEYEMEZ ("bulunamadı", varlık sızmaz)', !$r['ok'] && $r['hatalar'] === ['Hesap bulunamadı.'] && mail_hesap_goster($B, $db)['label'] === 'Kutu b3@asya.com');
$r = mail_hesap_kaydet($duz, $B, 2, $db);
ok('başka kullanıcı düzenleyemez', !$r['ok'] && mail_hesap_goster($B, $db)['label'] === 'Kutu b3@asya.com');
$r = mail_hesap_kaydet($duz, $B, null, $db);
ok('sahipsiz (userId yok) düzenleme reddedilir', !$r['ok']);
$r = mail_hesap_kaydet($duz + ['siparis_tara' => '1'], $B, 3, $db);
ok('sahip düzenler (siparis_tara açıldı, sahip değişmedi)', $r['ok'] && mail_hesap_goster($B, $db)['label'] === 'Değişti' && (int)mail_hesap_goster($B, $db)['siparis_tara'] === 1 && (int)mail_hesap_goster($B, $db)['owner_user_id'] === 3);
$r = mail_hesap_kaydet($duz, $B, 3, $db);
ok('işaretsiz kutu siparis_tara\'yı kapatır', $r['ok'] && (int)mail_hesap_goster($B, $db)['siparis_tara'] === 0);
ok('yeni hesap sahipsiz açılamaz (userId null)', !mail_hesap_kaydet(['label' => 'x', 'email' => 'x@asya.com', 'imap_host' => 'i.t.com', 'imap_user' => 'x', 'imap_pass' => 'p1', 'smtp_host' => 's.t.com', 'smtp_user' => 'x', 'smtp_pass' => 'p2'], null, null, $db)['ok']);
ok('imza en çok MAIL_IMZA_MAX karakter', mb_strlen(mail_hesap_dogrula(['signature' => str_repeat('ş', MAIL_IMZA_MAX + 50)], false)['veri']['signature']) === MAIL_IMZA_MAX);
$fk = mail_hesap_audit_fark(['siparis_tara' => 0, 'owner_user_id' => 3], ['siparis_tara' => 1, 'owner_user_id' => 3, 'signature' => 'gizli imza']);
ok('audit farkı siparis_tara\'yı yazar, imza METNİNİ yazmaz', ($fk['yeni']['siparis_tara'] ?? null) === '1' && !str_contains(json_encode($fk), 'gizli imza'));

echo "\n=== 5. mail_hesaplar.php (herkese açık, yalnız kendi hesapları) ===\n";
$tok = (function () { ob_start(); $t = csrf_token(); ob_end_clean(); return $t; })();
$IS_ADMIN = false; $PERMS = ['mail.read']; $UID = 2;
$hp = sayfa_render('mail_hesaplar.php');
ok('mail.read olan kullanıcı sayfayı açar (yönetici şart değil)', !str_contains($hp, '__HATA__') && str_contains($hp, 'Mail Hesapları'), substr($hp, 0, 200));
ok('liste yalnız KENDİ hesapları (başkasının adresi yok)', str_contains($hp, 'a2@asya.com') && !str_contains($hp, 'b3@asya.com') && !str_contains($hp, 'c1@asya.com'));
ok('form: "Sipariş taramasına aç" + açıklama + İmza (data-buyuk-harf="hayir")', str_contains($hp, 'name="siparis_tara"') && str_contains($hp, 'OGL / Frugro siparişleri')
    && (bool)preg_match('/<textarea name="signature"[^>]*data-buyuk-harf="hayir"/', $hp));
ok('kullanıcı ataması (kullanicilar[]) ve çeviri bölümü YOK', !str_contains($hp, 'kullanicilar[]') && !str_contains($hp, 'kullanicilar_gonderildi') && !str_contains($hp, 'translate_enabled') && !str_contains($hp, 'DeepSeek'));
ok('yönetici olmayana sunucu anahtarı/cron komutu gösterilmez', !str_contains($hp, 'base64_encode(random_bytes'));
ok('senkron günlüğünde yalnız kendi hesapları', str_contains($hp, '<td>Kutu a2@asya.com</td>') && !str_contains($hp, 'Kutu c1@asya.com') && !str_contains($hp, '<td>Değişti</td>'));
$r = sayfa_render('mail_hesaplar.php', ['duzenle' => (string)$B]);
ok('başkasının hesabını düzenleme ekranı → 403', str_starts_with($r, '__HATA__forbidden') && str_contains($r, 'size ait değil'), substr($r, 0, 120));
$r = sayfa_render('mail_hesaplar.php', [], ['csrf' => $tok, 'islem' => 'durum', 'id' => (string)$B, 'hedef' => '0']);
ok('başkasının hesabını pasifleştirme → 403, hesap aktif kalır', str_starts_with($r, '__HATA__forbidden') && (int)mail_hesap_goster($B, $db)['is_active'] === 1);
$r = sayfa_render('mail_hesaplar.php', [], ['csrf' => $tok, 'islem' => 'test', 'id' => (string)$B]);
ok('başkasının hesabında bağlantı testi → 403 (parola başkasına kullandırılmaz)', str_starts_with($r, '__HATA__forbidden'));
$r = sayfa_render('mail_hesaplar.php', [], $duz + ['csrf' => $tok, 'islem' => 'kaydet', 'id' => (string)$B, 'label' => 'Ele Geçirme']);
ok('başkasının hesabını kaydetme → 403, değişmedi', str_starts_with($r, '__HATA__forbidden') && mail_hesap_goster($B, $db)['label'] === 'Değişti');
$r = sayfa_render('mail_hesaplar.php', [], ['csrf' => $tok, 'islem' => 'durum', 'id' => (string)$A, 'hedef' => '0']);
ok('kendi hesabını pasifleştirir (PRG)', $r === '__YONLENDIR__mail_hesaplar.php' && (int)mail_hesap_goster($A, $db)['is_active'] === 0);
sayfa_render('mail_hesaplar.php', [], ['csrf' => $tok, 'islem' => 'durum', 'id' => (string)$A, 'hedef' => '1']);
$yeniPost = ['csrf' => $tok, 'islem' => 'kaydet', 'label' => 'İkinci', 'email' => 'ikinci2@asya.com', 'imap_host' => 'i.t.com', 'imap_port' => '993', 'imap_security' => 'ssl',
    'imap_user' => 'ikinci2@asya.com', 'imap_pass' => 'p-yeni-1', 'smtp_host' => 's.t.com', 'smtp_port' => '465', 'smtp_security' => 'ssl', 'smtp_user' => 'ikinci2@asya.com',
    'smtp_pass' => 'p-yeni-2', 'sync_folder' => 'INBOX', 'initial_days' => '30', 'siparis_tara' => '1', 'signature' => 'İmza satırı', 'kullanicilar_gonderildi' => '1', 'kullanicilar' => ['3']];
$r = sayfa_render('mail_hesaplar.php', [], $yeniPost);
$yid = (int)$db->query("SELECT id FROM mail_accounts WHERE email = 'ikinci2@asya.com'")->fetchColumn();
ok('sayfadan yeni hesap: sahibi ekleyen (2), siparis_tara + imza yazıldı, atama YAZILMADI', $r === '__YONLENDIR__mail_hesaplar.php' && $yid > 0
    && (int)mail_hesap_goster($yid, $db)['owner_user_id'] === 2 && (int)mail_hesap_goster($yid, $db)['siparis_tara'] === 1 && mail_hesap_goster($yid, $db)['signature'] === 'İmza satırı'
    && (int)$db->query("SELECT COUNT(*) FROM mail_account_users WHERE account_id = $yid")->fetchColumn() === 0);
$au = $db->query("SELECT new_values FROM audit_log WHERE action = 'mail_account_create' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('audit: imza METNİ ve parola yok; imza_degisti bayrağı var', is_string($au) && !str_contains($au, 'İmza satırı') && !str_contains($au, 'p-yeni') && str_contains($au, 'imza_degisti'), (string)$au);
$UID = 3;
$hp3 = sayfa_render('mail_hesaplar.php');
ok('kullanıcı 3 yalnız kendi hesabını görür', str_contains($hp3, 'b3@asya.com') && !str_contains($hp3, 'a2@asya.com') && !str_contains($hp3, 'ikinci2@asya.com'));
$IS_ADMIN = true; $PERMS = []; $UID = 1;
$hpA = sayfa_render('mail_hesaplar.php');
ok('YÖNETİCİ hesap ekranında yalnız KENDİ hesabı (başkalarının adresleri yok)', str_contains($hpA, 'c1@asya.com') && !str_contains($hpA, 'a2@asya.com') && !str_contains($hpA, 'b3@asya.com') && !str_contains($hpA, 'ikinci2@asya.com'));
$r = sayfa_render('mail_hesaplar.php', ['duzenle' => (string)$A]);
ok('YÖNETİCİ başkasının hesabını açamaz → 403', str_starts_with($r, '__HATA__forbidden'));
$IS_ADMIN = false; $PERMS = []; $UID = 4;
$r = sayfa_render('mail_hesaplar.php');
ok('mail.read olmayan kullanıcı sayfaya giremez (403 mail.read)', str_starts_with($r, '__HATA__') && str_contains($r, 'mail.read'));

mail_test_bitir();
