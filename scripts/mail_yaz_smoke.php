<?php
// =========================================================
// scripts/mail_yaz_smoke.php — Webmail YAZMA servisi (F4): yeni ileti · cevap · tümünü cevapla · ilet · ekler · taslak
// Sahte SMTP/IMAP + bellek içi SQLite. Doğrudan Gönder yine onay kapısından (mail_outbox_onayla → mail_outbox_gonder) geçer.
//   php scripts/mail_yaz_smoke.php   → çıkış kodu 0 = tüm testler geçti
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
$DEPO = sys_get_temp_dir() . '/mail_yaz_' . getmypid();
define('MAIL_STORAGE_DIR', $DEPO);
require_once $ROOT . '/config/mail_imap.php';
require_once $ROOT . '/config/mail_mime.php';
require_once $ROOT . '/config/mail_sync.php';
require_once $ROOT . '/config/mail_view.php';
require_once $ROOT . '/config/mail_smtp.php';
require_once $ROOT . '/config/mail_attach.php';
require_once $ROOT . '/config/mail_outbox.php';
require_once $ROOT . '/config/mail_yaz.php';
require_once __DIR__ . '/_mail_fake_smtp.php';
require_once __DIR__ . '/_mail_fake_imap.php';

$V2_DOSYA = is_file($ROOT . '/config/mail_v2_sema.php');
if (!$V2_DOSYA && !function_exists('mail_v2_kolon_var')) {
    // config/mail_v2_sema.php henüz yoksa: aynı sözleşmeli yerel yedek (kolon gerçekten var mı?).
    function mail_v2_kolon_var(PDO $pdo, string $tablo, string $kolon): bool
    {
        if (!preg_match('/^[a-z_]+$/', $tablo . $kolon)) return false;
        try { $pdo->query("SELECT `$kolon` FROM `$tablo` LIMIT 0"); return true; } catch (PDOException $e) { return false; }
    }
}
/** v2 şeması: gerçek mail_v2_migrate varsa onunla, yoksa sözleşmedeki DDL ile (yalnız test). */
function v2_kur(PDO $db): void
{
    global $V2_DOSYA;
    if ($V2_DOSYA) { mail_test_v2_kur($db); return; }
    foreach (['to_addrs TEXT NULL', 'cc_addrs TEXT NULL', 'bcc_addrs TEXT NULL', 'kind VARCHAR(10) NULL', 'fwd_msg_id INTEGER NULL'] as $k) $db->exec("ALTER TABLE mail_outbox ADD COLUMN $k");
    foreach (['signature TEXT NULL', 'drafts_folder VARCHAR(100) NULL'] as $k) $db->exec("ALTER TABLE mail_accounts ADD COLUMN $k");
    $db->exec('CREATE TABLE mail_outbox_ekler (id INTEGER PRIMARY KEY AUTOINCREMENT, outbox_id INTEGER NOT NULL, dosya_adi VARCHAR(255) NOT NULL, mime VARCHAR(150) NULL,
        boyut INTEGER NOT NULL DEFAULT 0, depo_yolu VARCHAR(255) NULL, kaynak_msg_id INTEGER NULL, kaynak_part VARCHAR(40) NULL, created_at DATETIME NULL)');
}

$db = db(); mail_test_diger_tablolar($db); mail_test_sema_kur($db); mail_test_anahtar_kur();
if (mail_test_mysql()) { echo "ATLANDI (yalnız SQLite kipi)\n"; exit(0); }
v2_kur($db);
$NOW = strtotime('2026-12-19 12:00:00');

function hesap(string $e, array $ek = []): int {
    global $db;
    return mail_hesap_kaydet(array_merge(['label' => $e, 'email' => $e, 'imap_host' => 'i.t.com', 'imap_user' => $e, 'imap_pass' => 'imap-SIR-1', 'smtp_host' => 's.t.com', 'smtp_user' => $e, 'smtp_pass' => 'smtp-SIR-2', 'display_name' => 'Asya Fresh'], $ek), null, 1, $db)['id'];
}
$SRV = [];   // e-posta → sahte IMAP
function srv(string $e): FakeMailStream { global $SRV; return $SRV[$e] ??= new FakeMailStream(['user' => $e, 'pass' => 'imap-SIR-1', 'uidvalidity' => 1, 'mesajlar' => []]); }
$EK_BAG = 0;
$ekIstemci = function (array $h) use (&$EK_BAG) { $EK_BAG++; $c = new MailImapClient(srv((string)$h['imap_user'])->yeniBaglanti()); $c->baslat(false); $c->girisYap($h['imap_user'], $h['imap_pass']); return $c; };
function gelen(int $acc, string $email, array $o = []): int {
    global $db; static $uid = 0; $uid++;
    $o += ['mid' => "p$uid@musteri.ru", 'refs' => 'root@musteri.ru', 'subject' => 'Order 4411', 'body' => 'Please see the offer.', 'from' => 'alici@musteri.ru', 'from_name' => 'Alici Firma',
        'reply_to' => '', 'to' => [['name' => 'Asya', 'email' => $email], ['name' => 'Yetkili', 'email' => 'yetkili@musteri.ru']], 'cc' => [['name' => '', 'email' => 'cfo@musteri.ru'], ['name' => '', 'email' => $email]],
        'ekler' => [], 'folder' => 'INBOX'];
    $json = array_map(static function (array $e): array { unset($e['_bytes']); return $e; }, $o['ekler']);
    $db->prepare("INSERT INTO mail_messages (account_id, folder, uidvalidity, uid, message_id, message_id_hash, references_hdr, subject, from_name, from_addr, reply_to_addr, received_at, body_text, lang, to_addrs, cc_addrs, attachments_json, has_attachments)
        VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, '2026-12-18 10:00:00', ?, 'en', ?, ?, ?, ?)")
        ->execute([$acc, $o['folder'], $uid, $o['mid'], sha1('id:' . $o['mid']), $o['refs'], $o['subject'], $o['from_name'], $o['from'], $o['reply_to'], $o['body'], json_encode($o['to']), json_encode($o['cc']), $json ? json_encode($json) : null, $json ? 1 : 0]);
    $parcalar = [];
    foreach ($o['ekler'] as $e) if (isset($e['_bytes'])) $parcalar[(string)$e['part']] = chunk_split(base64_encode($e['_bytes']));
    srv($email)->mesajlar[$uid] = ['raw' => "From: x\r\n\r\n", 'flags' => [], 'date' => '2026-12-18 10:00:00', 'parcalar' => $parcalar];
    return (int)$db->lastInsertId();
}
$SMTP = new FakeSmtpStream(['user' => 'satis@asya.com', 'pass' => 'smtp-SIR-2']);
$BAG = 0;
$smtpFab = function (array $h) use (&$SMTP, &$BAG) { $BAG++; $c = new MailSmtpClient($SMTP->yeniBaglanti()); $c->baslat('asya.com', false); $c->girisYap($h['smtp_user'], $h['smtp_pass']); return $c; };
function satir(int $id): array { global $db; return $db->query("SELECT * FROM mail_outbox WHERE id = $id")->fetch(); }
function ekler(int $id): array { global $db; return $db->query("SELECT * FROM mail_outbox_ekler WHERE outbox_id = $id ORDER BY id")->fetchAll(); }
function anahtar(): string { return bin2hex(random_bytes(16)); }
function tmpdosya(string $icerik): string { global $DEPO; @mkdir($DEPO . '/_tmp', 0700, true); $f = tempnam($DEPO . '/_tmp', 'up'); file_put_contents($f, $icerik); return $f; }
function dosya(string $ad, string $icerik): array { return ['name' => $ad, 'tmp_name' => tmpdosya($icerik), 'size' => strlen($icerik), 'error' => UPLOAD_ERR_OK]; }

$A = hesap('satis@asya.com', ['reply_to' => 'satis@asya.com']); $B = hesap('baska@asya.com');
$db->prepare('UPDATE mail_accounts SET signature = ? WHERE id = ?')->execute(["Saygılarımızla,\nAsya Fresh", $A]);
$UID = 5; $H = [$A];
$ctx = ['uid' => $UID, 'hesapIds' => $H, 'sendYetki' => true];
$opt = ['smtp' => $smtpFab, 'ek_istemci' => $ekIstemci, 'simdi' => $NOW, '_test_yerel_dosya' => true];
$gonder = fn(array $in, array $dosyalar = [], array $o = [], ?array $c = null) => mail_yaz_gonder($db, $c ?? $ctx, $in + ['idem' => anahtar()], $dosyalar, $o + $opt);

echo "=== 0. Şema kipi ===\n";
ok('v2 şeması (çoklu alıcı + ekler) hazır görünüyor', mail_outbox_v2($db));

echo "\n=== 1. Ön dolgu (mail_yaz_hazirla) ===\n";
$m1 = gelen($A, 'satis@asya.com');
$y = mail_yaz_hazirla($db, 0, 'new', $H, $UID);
ok('yeni: hesap seçili, gövde şablonu imzayı içerir, form anahtarı üretildi', $y['ok'] && $y['account_id'] === $A && str_contains($y['govde'], "Saygılarımızla,\nAsya Fresh") && strlen($y['idem']) === 32 && $y['v2'] === true && count($y['hesaplar']) === 1);
$y = mail_yaz_hazirla($db, $m1, 'reply', $H, $UID);
ok('cevap: alıcı = gönderen (adıyla), "Re: " konu, alıntı', $y['ok'] && $y['to'] === [['name' => 'Alici Firma', 'email' => 'alici@musteri.ru']] && $y['cc'] === [] && $y['konu'] === 'Re: Order 4411' && str_contains((string)$y['alinti'], '> Please see the offer.'));
$y = mail_yaz_hazirla($db, $m1, 'replyall', $H, $UID);
ok('tümünü cevapla: gönderen + diğer alıcılar To\'da, Cc korunur; KENDİ adresimiz ve tekrarlar çıkarıldı', array_column($y['to'], 'email') === ['alici@musteri.ru', 'yetkili@musteri.ru'] && array_column($y['cc'], 'email') === ['cfo@musteri.ru'], json_encode([$y['to'], $y['cc']]));
$y = mail_yaz_hazirla($db, $m1, 'forward', $H, $UID);
ok('ilet: "Fwd: " konu, boş alıcı, iletilen ileti bloğu (Kimden/Konu/Kime + metin)', $y['ok'] && $y['to'] === [] && $y['konu'] === 'Fwd: Order 4411' && str_contains((string)$y['alinti'], '---------- İletilen ileti ----------') && str_contains((string)$y['alinti'], 'Kimden: Alici Firma <alici@musteri.ru>') && str_contains((string)$y['alinti'], 'Please see the offer.'));
ok('yabancı hesabın mesajı açılamaz (ACL)', !mail_yaz_hazirla($db, gelen($B, 'baska@asya.com'), 'reply', $H, $UID)['ok']);
ok('geçersiz tür reddedilir', !mail_yaz_hazirla($db, $m1, 'sil', $H, $UID)['ok']);
$mSent = gelen($A, 'satis@asya.com', ['from' => 'satis@asya.com', 'to' => [['name' => 'Alici', 'email' => 'alici@musteri.ru']], 'cc' => []]);
$db->exec("UPDATE mail_accounts SET sent_folder = 'Sent' WHERE id = $A"); $db->exec("UPDATE mail_messages SET folder = 'Sent' WHERE id = $mSent");
$y = mail_yaz_hazirla($db, $mSent, 'reply', $H, $UID);
ok('kendi gönderdiğimiz maile cevap: alıcı = asıl alıcı (kendimiz değil)', array_column($y['to'], 'email') === ['alici@musteri.ru'], json_encode($y['to']));
ok('ön dolguda SMTP/IMAP bağlantısı YOK', $BAG === 0 && $EK_BAG === 0);

echo "\n=== 2. Yeni ileti: çoklu To + Cc + Bcc (Bcc başlıkta YOK, zarfta VAR) ===\n";
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'alici@musteri.ru, "Satis, Yetkili" <yetkili@musteri.ru>', 'cc' => 'Muhasebe <muh@musteri.ru>', 'bcc' => 'gizli@asya.com; alici@musteri.ru', 'konu' => 'Yeni teklif — Şubat', 'govde' => "Merhaba,\nfiyat listesi aşağıda.\n\nSaygılarımızla"]);
$o = satir($r['id']);
ok('gönderildi (tek çağrı: kaydet → hash → onay → SMTP)', $r['ok'] && $r['durum'] === 'sent' && $o['status'] === 'sent' && (int)$o['approved_by'] === $UID && $o['kind'] === 'new', json_encode($r));
ok('SMTP: tek mesaj, RCPT = To + Cc + Bcc (tekilleştirilmiş, 4 adres)', count($SMTP->mesajlar) === 1 && array_values(preg_grep('/^RCPT TO:/', $SMTP->komutlar)) === ['RCPT TO:<alici@musteri.ru>', 'RCPT TO:<yetkili@musteri.ru>', 'RCPT TO:<muh@musteri.ru>', 'RCPT TO:<gizli@asya.com>'], json_encode(array_values(preg_grep('/^RCPT/', $SMTP->komutlar))));
$ham = $SMTP->mesajlar[0]; $bas = explode("\r\n\r\n", $ham, 2)[0]; $pm = mail_mime_mesaj($ham);
ok('Bcc adresi HİÇBİR başlıkta yok', !str_contains($ham, 'gizli@asya.com') && !preg_match('/^Bcc:/mi', $bas));
ok('To + Cc başlıkları doğru (virgüllü ad tırnaklı)', array_column($pm['to'], 'email') === ['alici@musteri.ru', 'yetkili@musteri.ru'] && $pm['to'][1]['name'] === 'Satis, Yetkili' && array_column($pm['cc'], 'email') === ['muh@musteri.ru']);
ok('konu/gövde BÜYÜK HARFE ÇEVRİLMEDİ (giden mail istisnası)', $pm['subject'] === 'Yeni teklif — Şubat' && str_contains($pm['body_text'], 'fiyat listesi aşağıda'));
ok('yeni ilette In-Reply-To yok', $pm['in_reply_to'] === null && $o['in_reply_to_msg_id'] === null);
ok('satır: to_addrs/cc_addrs/bcc_addrs JSON, to_addr = ilk alıcı, v3 hash', $o['to_addr'] === 'alici@musteri.ru' && count(json_decode($o['bcc_addrs'], true)) === 1 && $o['content_hash'] === $o['approved_hash'] && $o['content_hash'] === mail_outbox_satir_hash($db, $o, mail_outbox_hesap_kimligi($db, $A)));

echo "\n=== 3. Çift gönderim: aynı form iki kez = TEK SMTP ===\n";
$SMTP = new FakeSmtpStream(['user' => 'satis@asya.com', 'pass' => 'smtp-SIR-2']); $BAG = 0;
$idem = anahtar();
$in = ['idem' => $idem, 'tur' => 'new', 'account_id' => $A, 'to' => 'alici@musteri.ru', 'konu' => 'Çift', 'govde' => 'Tek gitmeli'];
$r1 = mail_yaz_gonder($db, $ctx, $in, [], $opt);
$r2 = mail_yaz_gonder($db, $ctx, $in, [], $opt);
ok('ikinci gönderim mevcut satırı döner, YENİDEN GÖNDERMEZ', $r1['ok'] && !empty($r2['mevcut']) && $r2['id'] === $r1['id'] && count($SMTP->mesajlar) === 1 && $BAG === 1 && str_contains($r2['mesaj'], 'Tekrar gönderilmedi'), json_encode($r2));
ok('tek satır (aynı form anahtarı)', (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE idempotency_key = '$idem'")->fetchColumn() === 1);
$r3 = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'alici@musteri.ru', 'konu' => 'Çift', 'govde' => 'Tek gitmeli']);
ok('aynı içerik YENİ formdan bilerek yeniden gönderilebilir (ebeveynsiz ileti: dedupe form anahtarına bağlı)', $r3['ok'] && count($SMTP->mesajlar) === 2);

echo "\n=== 4. Cevap ===\n";
$r = $gonder(['tur' => 'reply', 'msg_id' => $m1, 'to' => 'alici@musteri.ru', 'konu' => 'Re: Order 4411', 'govde' => 'Teşekkürler, yarın yükleniyor.']);
$o = satir($r['id']); $pm = mail_mime_mesaj(end($SMTP->mesajlar));
ok('cevap gönderildi; In-Reply-To/References ebeveynden, alıntı ekli', $r['ok'] && $pm['in_reply_to'] === 'p1@musteri.ru' && $pm['references'] === ['root@musteri.ru', 'p1@musteri.ru'] && str_contains($pm['body_text'], '> Please see the offer.') && $o['kind'] === 'reply' && (int)$o['in_reply_to_msg_id'] === $m1);
ok('ebeveyn "cevaplandı" (needs_reply=0, replied_at dolu)', (int)$db->query("SELECT needs_reply FROM mail_messages WHERE id = $m1")->fetchColumn() === 0 && $db->query("SELECT replied_at FROM mail_messages WHERE id = $m1")->fetchColumn() !== null);
$r = $gonder(['tur' => 'reply', 'msg_id' => $m1, 'to' => 'alici@musteri.ru', 'konu' => 'Re: x', 'govde' => 'Alıntısız', 'alinti' => 0]);
ok('alıntı kapatılabilir', $r['ok'] && !str_contains(mail_mime_mesaj(end($SMTP->mesajlar))['body_text'], '> Please'));
$y = mail_yaz_hazirla($db, $m1, 'replyall', $H, $UID);
$r = $gonder(['tur' => 'replyall', 'msg_id' => $m1, 'to' => $y['to_metin'], 'cc' => $y['cc_metin'], 'konu' => $y['konu'], 'govde' => 'Herkese cevap']);
ok('tümünü cevapla: kendi adresimize RCPT YOK', $r['ok'] && !preg_grep('/^RCPT TO:<satis@asya\.com>/', $SMTP->komutlar) && satir($r['id'])['kind'] === 'replyall');

echo "\n=== 5. İlet (orijinal ek IMAP'tan gönderim anında) ===\n";
$pdf = "%PDF-1.4 fatura " . random_bytes(200);
$mF = gelen($A, 'satis@asya.com', ['subject' => 'Invoice 77', 'ekler' => [
    ['part' => '2', 'filename' => 'Fatura 77 — Şubat.pdf', 'mime' => 'application/pdf', 'cte' => 'base64', 'size' => strlen($pdf), 'inline' => false, 'cid' => null, '_bytes' => $pdf],
    ['part' => '3', 'filename' => 'virus.exe', 'mime' => 'application/octet-stream', 'cte' => 'base64', 'size' => 10, 'inline' => false, 'cid' => null]]]);
$y = mail_yaz_hazirla($db, $mF, 'forward', $H, $UID);
ok('iletilebilir ekler: PDF seçili, .exe engelli/seçisiz', count($y['ilet_ekler']) === 2 && $y['ilet_ekler'][0]['secili'] && $y['ilet_ekler'][1]['engelli'] && !$y['ilet_ekler'][1]['secili']);
$EK_BAG = 0;
$r = $gonder(['tur' => 'forward', 'msg_id' => $mF, 'to' => 'muh@baska.com', 'konu' => $y['konu'], 'govde' => 'Bilginize.', 'ilet_ekler' => ['2']]);
$o = satir($r['id']); $hamF = end($SMTP->mesajlar); $pm = mail_mime_mesaj($hamF);
ok('iletildi; orijinal ek baytları IMAP\'tan (1 bağlantı) alınıp eklendi', $r['ok'] && $EK_BAG === 1 && count($pm['attachments']) === 1 && $pm['attachments'][0]['filename'] === 'Fatura 77 — Şubat.pdf', json_encode($r));
preg_match('/boundary="([^"]+)"/', $hamF, $sn); $pr = explode('--' . $sn[1], $hamF);
ok('ek içeriği birebir (base64)', base64_decode(preg_replace('/\s+/', '', explode("\r\n\r\n", $pr[2], 2)[1])) === $pdf);
ok('ilet: in_reply_to_msg_id NULL, fwd_msg_id = orijinal, In-Reply-To başlığı YOK, iletilen blok gövdede', $o['in_reply_to_msg_id'] === null && (int)$o['fwd_msg_id'] === $mF && $pm['in_reply_to'] === null && str_contains($pm['body_text'], '---------- İletilen ileti ----------') && $o['kind'] === 'forward');
ok('ek satırı referans olarak (depo_yolu yok, kaynak msg+parça)', ($e = ekler($r['id'])[0] ?? null) && $e['depo_yolu'] === null && (int)$e['kaynak_msg_id'] === $mF && $e['kaynak_part'] === '2');
ok('orijinal "cevaplandı" DEĞİL (ilet cevap sayılmaz)', (int)$db->query("SELECT needs_reply FROM mail_messages WHERE id = $mF")->fetchColumn() === 1);
$r = $gonder(['tur' => 'forward', 'msg_id' => $mF, 'to' => 'muh@baska.com', 'konu' => 'Fwd', 'govde' => 'x', 'ilet_ekler' => ['3']]);
ok('engelli uzantılı ek iletilemez', !$r['ok'] && str_contains($r['mesaj'], 'güvenlik'));
$r = $gonder(['tur' => 'forward', 'msg_id' => $mF, 'to' => 'muh@baska.com', 'konu' => 'Fwd', 'govde' => 'x', 'ilet_ekler' => ['9']]);
ok('listede olmayan parça reddedilir', !$r['ok']);
$EK_BAG = 0; $say = count($SMTP->mesajlar);
$r = $gonder(['tur' => 'forward', 'msg_id' => $mF, 'to' => 'muh@baska.com', 'konu' => 'Fwd', 'govde' => 'x']);
ok('ilet_ekler verilmezse seçili (iletilebilir) ekler varsayılan', $r['ok'] && $EK_BAG === 1 && count(mail_mime_mesaj(end($SMTP->mesajlar))['attachments']) === 1);
srv('satis@asya.com')->mesajlar = [];   // sunucuda mesaj yok → ek alınamaz
$say = count($SMTP->mesajlar); $bag0 = $BAG;
$r = $gonder(['tur' => 'forward', 'msg_id' => $mF, 'to' => 'muh@baska.com', 'konu' => 'Fwd', 'govde' => 'y', 'ilet_ekler' => ['2']]);
ok('iletilen ek alınamazsa: failed (SMTP\'ye HİÇ gidilmedi)', !$r['ok'] && $r['durum'] === 'failed' && count($SMTP->mesajlar) === $say && $BAG === $bag0 && satir($r['id'])['dedupe_key'] === null, json_encode($r));

echo "\n=== 6. Yüklenen ek: multipart + dosya adı + depolama + temizlik ===\n";
$icerik = "%PDF-1.7\n" . random_bytes(5000);
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'alici@musteri.ru', 'konu' => 'Ekli', 'govde' => 'Ekte fatura.'], [dosya('Çeki Listesi — Ğüşİöç.pdf', $icerik), dosya('notlar.txt', "satır 1\n")]);
$o = satir($r['id']); $e = ekler($r['id']); $hamU = end($SMTP->mesajlar); $pm = mail_mime_mesaj($hamU);
ok('gönderildi, 2 ek', $r['ok'] && count($pm['attachments']) === 2 && count($e) === 2, json_encode($r));
ok('Türkçe dosya adı gidiş-dönüş (RFC 2231 + RFC 2047)', $pm['attachments'][0]['filename'] === 'Çeki Listesi — Ğüşİöç.pdf' && str_contains($hamU, "filename*0*=UTF-8''") && str_contains($hamU, 'name="=?UTF-8?B?'));
ok('ilk parça text/plain gövde', str_contains($pm['body_text'], 'Ekte fatura.'));
ok('MIME türü finfo\'dan (istemci beyanı değil): application/pdf + text/plain', $e[0]['mime'] === 'application/pdf' && $e[1]['mime'] === 'text/plain', json_encode(array_column($e, 'mime')));
ok('depo yolu rastgele adlı ve storage altında (outbox/<id>/<32hex>), gerçek ad yolda YOK', (bool)preg_match('#^outbox/' . $r['id'] . '/[a-f0-9]{32}$#', (string)$e[0]['depo_yolu']));
ok('KESİN gönderim sonrası yüklenen dosyalar SİLİNDİ, DB satırları KALDI', !is_file($DEPO . '/' . $e[0]['depo_yolu']) && !is_file($DEPO . '/' . $e[1]['depo_yolu']) && count(ekler($r['id'])) === 2);
ok('storage kökünde web erişimi kapalı (.htaccess)', is_file($DEPO . '/.htaccess') && str_contains((string)file_get_contents($DEPO . '/.htaccess'), 'deny'));

echo "\n=== 7. failed → dosyalar korunur → açık 'Tekrar dene' ===\n";
$SMTP = new FakeSmtpStream(['user' => 'satis@asya.com', 'pass' => 'smtp-SIR-2', 'reject_rcpt' => ['red@musteri.ru']]);
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'red@musteri.ru', 'konu' => 'Ret', 'govde' => 'x'], [dosya('a.pdf', "%PDF-1.4 a")]);
$e = ekler($r['id']);
ok('RCPT reddi → failed, mesaj gitmedi, dosya SAKLI', !$r['ok'] && $r['durum'] === 'failed' && $SMTP->mesajlar === [] && is_file($DEPO . '/' . $e[0]['depo_yolu']));
$SMTP->cfg['reject_rcpt'] = [];
$t = mail_outbox_tekrar($db, $r['id'], $H, $UID, true, $opt);
ok('Tekrar dene: aynı içerik + ek gönderildi, sonra dosya silindi', $t['ok'] && satir($r['id'])['status'] === 'sent' && count($SMTP->mesajlar) === 1 && count(mail_mime_mesaj($SMTP->mesajlar[0])['attachments']) === 1 && !is_file($DEPO . '/' . $e[0]['depo_yolu']));
$r2 = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'red@musteri.ru', 'konu' => 'Ret', 'govde' => 'x'], [], ['smtp' => function () { throw new MailImapException('connect', 'kapalı'); }]);
$idemK = satir($r2['id'])['idempotency_key'];
$r3 = mail_yaz_gonder($db, $ctx, ['idem' => $idemK, 'tur' => 'new', 'account_id' => $A, 'to' => 'red@musteri.ru', 'konu' => 'Ret', 'govde' => 'x'], [], $opt);
ok('failed satırın formu yeniden gönderilirse OTOMATİK denenmez (Tekrar dene gerekir)', $r2['durum'] === 'failed' && !$r3['ok'] && !empty($r3['mevcut']) && satir($r2['id'])['status'] === 'failed' && count($SMTP->mesajlar) === 1);

echo "\n=== 8. unknown: ASLA otomatik yeniden gönderilmez ===\n";
$SMTP = new FakeSmtpStream(['user' => 'satis@asya.com', 'pass' => 'smtp-SIR-2', 'final' => 'DROP']);
$idemU = anahtar();
$inU = ['idem' => $idemU, 'tur' => 'new', 'account_id' => $A, 'to' => 'alici@musteri.ru', 'konu' => 'Belirsiz', 'govde' => 'x'];
$r = mail_yaz_gonder($db, $ctx, $inU, [dosya('b.pdf', '%PDF-1.4 b')], $opt);
ok('son "." sonrası kopma → unknown; dosya SAKLI (insan "gönderilmedi" derse tekrar için)', $r['durum'] === 'unknown' && is_file($DEPO . '/' . ekler($r['id'])[0]['depo_yolu']));
$SMTP = new FakeSmtpStream(['user' => 'satis@asya.com', 'pass' => 'smtp-SIR-2']); $bag0 = $BAG;
$r2 = mail_yaz_gonder($db, $ctx, $inU, [], $opt);
ok('aynı form yeniden: gönderilmez', !$r2['ok'] && $r2['durum'] === 'unknown' && $BAG === $bag0);
ok('Tekrar dene / gonder() unknown\'ı göndermez', !mail_outbox_tekrar($db, $r['id'], $H, $UID, true, $opt)['ok'] && !mail_outbox_gonder($db, $r['id'], $opt)['ok'] && $BAG === $bag0);
mail_outbox_belirsiz_coz($db, $r['id'], $H, $UID, true, 'gonderildi');
ok('insan "gönderildi" deyince sent + dosyalar silinir', satir($r['id'])['status'] === 'sent' && !is_file($DEPO . '/' . ekler($r['id'])[0]['depo_yolu']));

echo "\n=== 9. Bütünlük: ek dosyası onaydan sonra değişirse GÖNDERİLMEZ ===\n";
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'alici@musteri.ru', 'konu' => 'Kurcalama', 'govde' => 'x'], [dosya('c.pdf', '%PDF-1.4 c')], ['_kanca_talep_sonrasi' => function () use ($db, $DEPO) {
    $e = $db->query("SELECT depo_yolu FROM mail_outbox_ekler ORDER BY id DESC LIMIT 1")->fetchColumn(); file_put_contents($DEPO . '/' . $e, 'KURCALANMIŞ'); }]);
ok('kurcalanan ek → failed (bütünlük), SMTP yok', !$r['ok'] && $r['durum'] === 'failed' && str_contains($r['mesaj'], 'bütünlük') && $SMTP->mesajlar === [], json_encode($r));

echo "\n=== 10. Doğrulama: engelli uzantı / boyut / adres / sınırlar ===\n";
foreach (['program.exe', 'fatura.pdf.exe', 'fatura.exe.', 'betik.JS', "fatura\u{202E}fdp.exe"] as $ad) {
    $r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [dosya($ad, 'MZ')]);
    ok("engelli uzantı reddedilir: " . json_encode($ad), !$r['ok'] && str_contains($r['mesaj'], 'güvenlik'), $r['mesaj']);
}
$pe = "MZ" . str_repeat("\0", 58) . pack('V', 64) . "PE\0\0" . pack('v', 0x14c) . str_repeat("\0", 300);
$fi = (new finfo(FILEINFO_MIME_TYPE))->buffer($pe);
if (mail_yaz_engelli_mime($fi)) {
    $r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [dosya('rapor.pdf', $pe)]);
    ok('uzantısı .pdf yapılmış çalıştırılabilir (finfo) reddedilir', !$r['ok'] && str_contains($r['mesaj'], 'çalıştırılabilir'), $r['mesaj']);
} else ok('finfo PE türünü tanımadı (' . $fi . ') — içerik denetimi bu ortamda atlandı', true);
$buyuk = dosya('buyuk.bin', ''); $fh = fopen($buyuk['tmp_name'], 'r+'); ftruncate($fh, MAIL_YAZ_EK_DOSYA_MAX + 1); fclose($fh);
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [$buyuk]);
ok('dosya başına 15 MB sınırı (gerçek boyut; istemci beyanı değil)', !$r['ok'] && str_contains($r['mesaj'], 'çok büyük'));
$d1 = dosya('d1.bin', ''); $d2 = dosya('d2.bin', '');
foreach ([$d1, $d2] as $d) { $fh = fopen($d['tmp_name'], 'r+'); ftruncate($fh, 11 * 1048576); fclose($fh); }
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [$d1, $d2]);
ok('toplam 20 MB sınırı', !$r['ok'] && str_contains($r['mesaj'], 'toplamı'));
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], array_map(fn($i) => dosya("k$i.txt", 'x'), range(1, 21)));
ok('en çok 20 ek', !$r['ok'] && str_contains($r['mesaj'], '20 ek'));
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [['name' => 'x.pdf', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_INI_SIZE]]);
ok('PHP yükleme sınırı hatası anlaşılır mesajla', !$r['ok'] && str_contains($r['mesaj'], 'çok büyük'));
$r = mail_yaz_gonder($db, $ctx, ['idem' => anahtar(), 'tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [dosya('e.pdf', '%PDF')], ['_test_yerel_dosya' => false] + $opt);
ok('yüklenmemiş (is_uploaded_file değil) yerel dosya kabul edilmez', !$r['ok']);
foreach (['geçersiz adres' => ['to' => 'alici@musteri'], 'başlık enjeksiyonu' => ['to' => "a@b.com\r\nBcc: z@z.com"], 'Bcc enjeksiyonu' => ['bcc' => 'x@y.com>, <z@z.com'],
    'alıcı yok' => ['to' => ''], '51 alıcı' => ['to' => implode(',', array_map(fn($i) => "a$i@b.com", range(1, 51)))],
    'konu 501' => ['konu' => str_repeat('k', 501)], 'gövde sınırı' => ['govde' => str_repeat('g', MAIL_CEVAP_MAX + 1)], 'boş ileti' => ['govde' => "  \n "],
    'kısa form anahtarı' => ['idem' => 'abc'], 'geçersiz tür' => ['tur' => 'spam']] as $ad => $ek) {
    $bag0 = $BAG;
    $r = mail_yaz_gonder($db, $ctx, $ek + ['idem' => anahtar(), 'tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [], $opt);
    ok("reddedilir: $ad", !$r['ok'] && $BAG === $bag0, $r['mesaj']);
}
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => "Alici Bir <bir@x.com>\nikinci@y.com", 'konu' => "Satır\r\nkırık konu", 'govde' => 'g']);
ok('satır sonuyla ayrılmış alıcılar çözülür; konudaki CR/LF boşluğa döner (başlık enjeksiyonu yok)', $r['ok'] && satir($r['id'])['subject'] === 'Satır kırık konu' && count(json_decode(satir($r['id'])['to_addrs'], true)) === 2);

echo "\n=== 11. ACL + yetki ===\n";
$bag0 = $BAG;
$r = $gonder(['tur' => 'new', 'account_id' => $B, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g']);
ok('yabancı hesaptan gönderim reddedilir', !$r['ok'] && str_contains($r['mesaj'], 'bulunamadı') && $BAG === $bag0);
$r = $gonder(['tur' => 'reply', 'msg_id' => gelen($B, 'baska@asya.com'), 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g']);
ok('yabancı hesabın mesajına cevap reddedilir', !$r['ok'] && $BAG === $bag0);
$r = $gonder(['tur' => 'forward', 'msg_id' => $mF, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [], [], ['uid' => 9, 'hesapIds' => [$B], 'sendYetki' => true]);
ok('başkasının mesajı iletilemez (ACL)', !$r['ok'] && $BAG === $bag0);
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [], [], ['uid' => $UID, 'hesapIds' => $H, 'sendYetki' => false]);
ok('mail.send yetkisi yoksa gönderilmez', !$r['ok'] && str_contains($r['mesaj'], 'mail.send') && $BAG === $bag0);
$db->exec("UPDATE mail_accounts SET is_active = 0 WHERE id = $A");
$r = $gonder(['tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g']);
ok('pasif hesaptan gönderilmez', !$r['ok'] && str_contains($r['mesaj'], 'pasif'));
$db->exec("UPDATE mail_accounts SET is_active = 1 WHERE id = $A");
// Aynı cevabın (ebeveyn + içerik) ikinci kez gönderimi engellenir; reddedilen satır taslağa döner (Hazır'da sahipsiz kalmaz)
$inD = ['tur' => 'reply', 'msg_id' => $m1, 'to' => 'alici@musteri.ru', 'konu' => 'Re: Order 4411', 'govde' => 'Teşekkürler, yarın yükleniyor.'];
$bag0 = $BAG;
$rd = $gonder($inD);
ok('aynı cevap (aynı ebeveyn + içerik) yeni formdan da GİTMEZ; satır taslağa döner', !$rd['ok'] && str_contains($rd['mesaj'], 'Çift gönderim') && $BAG === $bag0 && satir($rd['id'])['status'] === 'draft' && satir($rd['id'])['content_hash'] === null, json_encode($rd));
ok('başka kullanıcının giden kaydı görünmez', mail_outbox_getir($db, $r3['id'], [$B]) === null);

echo "\n=== 12. Taslak: kaydet → aç → güncelle → gönder / sil ===\n";
$SMTP = new FakeSmtpStream(['user' => 'satis@asya.com', 'pass' => 'smtp-SIR-2']); $bag0 = $BAG;
$idemT = anahtar();
$t = mail_yaz_taslak_kaydet($db, $ctx, ['idem' => $idemT, 'tur' => 'reply', 'msg_id' => $m1, 'to' => 'alici@musteri.ru', 'cc' => 'cfo@musteri.ru', 'konu' => 'Re: Order 4411', 'govde' => 'Yarım taslak'], [dosya('taslak.pdf', '%PDF-1.4 t')], $opt);
ok('taslak kaydedildi (status draft), SMTP YOK', $t['ok'] && satir($t['id'])['status'] === 'draft' && $BAG === $bag0 && count(ekler($t['id'])) === 1);
$ac = mail_yaz_taslak_ac($db, $t['id'], $H);
ok('taslak açılır: alıcılar, konu, gövde, ek listesi, aynı form anahtarı', $ac['ok'] && $ac['to_metin'] === 'alici@musteri.ru' && $ac['cc_metin'] === 'cfo@musteri.ru' && $ac['govde'] === 'Yarım taslak' && $ac['idem'] === $idemT && $ac['tur'] === 'reply' && $ac['msg_id'] === $m1 && count($ac['mevcut_ekler']) === 1);
ok('yabancı kullanıcı taslağı açamaz', !mail_yaz_taslak_ac($db, $t['id'], [$B])['ok']);
// şirket içi model: aynı kutuyu gören BAŞKA kullanıcı (uid 6) taslağı açamaz, güncelleyemez, gönderemez, silemez
$UID = 6; $ctx6 = ['uid' => 6, 'hesapIds' => $H, 'sendYetki' => true];
ok('başka kullanıcı (aynı kutu) taslağı AÇAMAZ', !mail_yaz_taslak_ac($db, $t['id'], $H)['ok']);
ok('başka kullanıcı taslağı aynı form anahtarıyla GÜNCELLEYEMEZ / GÖNDEREMEZ', !mail_yaz_taslak_kaydet($db, $ctx6, ['idem' => $idemT, 'taslak_id' => $t['id'], 'tur' => 'new', 'account_id' => $A, 'to' => 'x@ornek.test', 'konu' => 'ele geçir', 'govde' => 'x'], [], $opt)['ok']
    && !mail_yaz_gonder($db, $ctx6, ['idem' => $idemT, 'taslak_id' => $t['id'], 'tur' => 'new', 'account_id' => $A, 'to' => 'x@ornek.test', 'konu' => 'ele geçir', 'govde' => 'x'], [], $opt)['ok']
    && satir($t['id'])['status'] === 'draft' && satir($t['id'])['body_out'] === 'Yarım taslak');
ok('başka kullanıcı taslağı SİLEMEZ', !mail_yaz_taslak_sil($db, $t['id'], $H, 6)['ok'] && satir($t['id'])['status'] === 'draft');
$UID = 5;
$t2 = mail_yaz_taslak_kaydet($db, $ctx, ['idem' => $idemT, 'taslak_id' => $t['id'], 'tur' => 'reply', 'msg_id' => $m1, 'to' => 'alici@musteri.ru', 'konu' => 'Re: Order 4411', 'govde' => 'Tamamlanmış taslak', 'ek_sil' => [$ac['mevcut_ekler'][0]['id']]], [dosya('yeni.pdf', '%PDF-1.4 y')], $opt);
ok('aynı form anahtarıyla güncelleme: aynı satır, eski ek silindi (dosyası da), yeni ek eklendi', $t2['ok'] && $t2['id'] === $t['id'] && satir($t['id'])['body_out'] === 'Tamamlanmış taslak' && count(ekler($t['id'])) === 1 && ekler($t['id'])[0]['dosya_adi'] === 'yeni.pdf');
$g = mail_yaz_gonder($db, $ctx, ['idem' => $idemT, 'taslak_id' => $t['id'], 'tur' => 'reply', 'msg_id' => $m1, 'to' => 'alici@musteri.ru', 'konu' => 'Re: Order 4411', 'govde' => 'Tamamlanmış taslak'], [], $opt);
ok('taslaktan gönder: aynı satır sent, ek ile', $g['ok'] && $g['id'] === $t['id'] && satir($t['id'])['status'] === 'sent' && count(mail_mime_mesaj($SMTP->mesajlar[0])['attachments']) === 1);
ok('gönderilmiş taslak artık açılamaz / güncellenemez', !mail_yaz_taslak_ac($db, $t['id'], $H)['ok'] && !empty(mail_yaz_taslak_kaydet($db, $ctx, ['idem' => $idemT, 'tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'x', 'govde' => 'x'], [], $opt)['mevcut']));
$t3 = mail_yaz_taslak_kaydet($db, $ctx, ['idem' => anahtar(), 'tur' => 'new', 'account_id' => $A, 'to' => '', 'konu' => 'Boş alıcılı taslak', 'govde' => ''], [dosya('s.pdf', '%PDF-1.4 s')], $opt);
$yol = $DEPO . '/' . ekler($t3['id'])[0]['depo_yolu'];
ok('alıcısız/boş taslak kaydedilebilir', $t3['ok']);
$sl = mail_yaz_taslak_sil($db, $t3['id'], $H, $UID);
ok('taslak sil: satır cancelled kalır, yüklenen dosya silinir', $sl['ok'] && satir($t3['id'])['status'] === 'cancelled' && !is_file($yol));
ok('yanlış taslak_id + form anahtarı eşleşmezse reddedilir', !mail_yaz_taslak_kaydet($db, $ctx, ['idem' => anahtar(), 'taslak_id' => $t['id'], 'tur' => 'new', 'account_id' => $A, 'to' => 'a@b.com', 'konu' => 'x', 'govde' => 'x'], [], $opt)['ok']);

echo "\n=== 13. Audit: adres / konu / gövde / dosya adı YOK ===\n";
$aud = json_encode($db->query("SELECT action, new_values FROM audit_log WHERE module = 'mail_outbox'")->fetchAll(), JSON_UNESCAPED_UNICODE);
ok('audit kayıtları var (compose + approve + send)', str_contains($aud, 'mail_compose_create') && str_contains($aud, 'mail_send'));
foreach (['alici@musteri.ru', 'gizli@asya.com', 'Yeni teklif', 'fiyat listesi', 'Çeki Listesi', 'Fatura 77'] as $x) ok("audit '$x' içermiyor", !str_contains($aud, $x));

echo "\n=== 14. v2 şeması YOK: tek alıcılı kip (yeni + cevap + eksiz ilet çalışır) ===\n";
$eski = $GLOBALS['PDO_TEST'];
$d2 = new PDO('sqlite::memory:'); $d2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $d2->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$GLOBALS['PDO_TEST'] = $d2; $db = $d2;
mail_test_diger_tablolar($d2); mail_test_sema_kur($d2);
$A2 = hesap('tek@asya.com'); $H2 = [$A2]; $ctx2 = ['uid' => $UID, 'hesapIds' => $H2, 'sendYetki' => true];
$SMTP = new FakeSmtpStream(['user' => 'tek@asya.com', 'pass' => 'smtp-SIR-2']);
ok('v2 yok algılandı', !mail_outbox_v2($d2));
$y = mail_yaz_hazirla($d2, 0, 'new', $H2, $UID);
ok('ön dolgu: v2=false, imza yok', $y['ok'] && $y['v2'] === false && $y['govde'] === '');
$r = mail_yaz_gonder($d2, $ctx2, ['idem' => anahtar(), 'tur' => 'new', 'account_id' => $A2, 'to' => 'alici@musteri.ru', 'konu' => 'Tek', 'govde' => 'Tek alıcı'], [], $opt);
$o = satir($r['id']);
ok('tek alıcılı yeni ileti gönderilir (v2 hash — eski formül)', $r['ok'] && count($SMTP->mesajlar) === 1 && $o['content_hash'] === mail_outbox_hash($o, mail_outbox_hesap_kimligi($d2, $A2)), json_encode($r));
foreach (['Cc' => ['cc' => 'x@y.com'], 'Bcc' => ['bcc' => 'x@y.com'], 'iki alıcı' => ['to' => 'a@b.com, c@d.com']] as $ad => $ek) {
    $r = mail_yaz_gonder($d2, $ctx2, $ek + ['idem' => anahtar(), 'tur' => 'new', 'account_id' => $A2, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [], $opt);
    ok("v2 yokken $ad reddedilir (sessizce düşürülmez)", !$r['ok'] && str_contains($r['mesaj'], 'migrate.php'));
}
$r = mail_yaz_gonder($d2, $ctx2, ['idem' => anahtar(), 'tur' => 'new', 'account_id' => $A2, 'to' => 'a@b.com', 'konu' => 'k', 'govde' => 'g'], [dosya('a.pdf', '%PDF')], $opt);
ok('v2 yokken dosya eki reddedilir', !$r['ok'] && str_contains($r['mesaj'], 'migrate.php'));
$mm = gelen($A2, 'tek@asya.com', ['ekler' => [['part' => '2', 'filename' => 'f.pdf', 'mime' => 'application/pdf', 'cte' => 'base64', 'size' => 5, 'inline' => false, 'cid' => null]]]);
$y = mail_yaz_hazirla($d2, $mm, 'replyall', $H2, $UID);
ok('tümünü cevapla ön dolgusu tek alıcıya iner + uyarı', count($y['to']) === 1 && $y['cc'] === [] && $y['uyari'] !== '');
$r = mail_yaz_gonder($d2, $ctx2, ['idem' => anahtar(), 'tur' => 'reply', 'msg_id' => $mm, 'to' => 'alici@musteri.ru', 'konu' => 'Re: Order 4411', 'govde' => 'Cevap'], [], $opt);
ok('cevap çalışır (In-Reply-To + ebeveyn cevaplandı)', $r['ok'] && mail_mime_mesaj(end($SMTP->mesajlar))['in_reply_to'] !== null && (int)$d2->query("SELECT needs_reply FROM mail_messages WHERE id = $mm")->fetchColumn() === 0);
$y = mail_yaz_hazirla($d2, $mm, 'forward', $H2, $UID);
ok('ilet ön dolgusu: ek listesi boş + uyarı', $y['ilet_ekler'] === [] && str_contains($y['uyari'], 'Ekler iletilemiyor'));
$r = mail_yaz_gonder($d2, $ctx2, ['idem' => anahtar(), 'tur' => 'forward', 'msg_id' => $mm, 'to' => 'muh@x.com', 'konu' => $y['konu'], 'govde' => 'Bilginize'], [], $opt);
$pm = mail_mime_mesaj(end($SMTP->mesajlar));
ok('eksiz ilet çalışır (Fwd: konu + iletilen blok, ek yok, In-Reply-To yok)', $r['ok'] && $pm['subject'] === 'Fwd: Order 4411' && str_contains($pm['body_text'], 'İletilen ileti') && $pm['attachments'] === [] && $pm['in_reply_to'] === null, json_encode($r));
$r = mail_yaz_gonder($d2, $ctx2, ['idem' => anahtar(), 'tur' => 'forward', 'msg_id' => $mm, 'to' => 'muh@x.com', 'konu' => 'x', 'govde' => 'x', 'ilet_ekler' => ['2']], [], $opt);
ok('v2 yokken açıkça seçilen ek iletimi reddedilir', !$r['ok'] && str_contains($r['mesaj'], 'migrate.php'));
$t = mail_yaz_taslak_kaydet($d2, $ctx2, ['idem' => anahtar(), 'tur' => 'new', 'account_id' => $A2, 'to' => 'a@b.com', 'konu' => 'Taslak', 'govde' => 'g'], [], $opt);
ok('v2 yokken taslak kaydedilip açılır', $t['ok'] && mail_yaz_taslak_ac($d2, $t['id'], $H2)['to_metin'] === 'a@b.com');
$GLOBALS['PDO_TEST'] = $eski; $db = $eski;

// temizlik
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($DEPO, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? @rmdir((string)$f) : @unlink((string)$f);
@rmdir($DEPO);
mail_test_bitir();
