<?php
// =========================================================
// scripts/mail_klasor_smoke.php — Webmail (v2) klasör kaydı + ek klasör senkronu + sunucu uzlaşması + kullanıcı
// işlemleri (okundu, yıldız, taşı, sil) — config/mail_klasor.php. SAHTE çok klasörlü IMAP + bellek içi SQLite.
//   php scripts/mail_klasor_smoke.php   → çıkış kodu 0 = tüm testler geçti
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
require_once $ROOT . '/config/mail_imap.php';
require_once $ROOT . '/config/mail_mime.php';
require_once $ROOT . '/config/mail_sync.php';
require_once $ROOT . '/config/mail_klasor.php';
require_once __DIR__ . '/_mail_fake_imap.php';

$db = db();
mail_test_diger_tablolar($db);
mail_test_sema_kur($db);
mail_test_anahtar_kur();
$KILIT = sys_get_temp_dir() . '/mail_klasor_kilit_' . getmypid();
@mkdir($KILIT, 0700, true);
$T = strtotime('2026-12-19 12:00:00');

function hesapEkle(string $email): int {
    global $db;
    $r = mail_hesap_kaydet(['label' => $email, 'email' => $email, 'imap_host' => 'imap.test.com', 'imap_user' => $email, 'imap_pass' => 'imap-parola',
        'smtp_host' => 'smtp.test.com', 'smtp_user' => $email, 'smtp_pass' => 'smtp-parola', 'initial_days' => 30], null, 1, $db);
    if (!$r['ok']) throw new RuntimeException(json_encode($r));
    return $r['id'];
}
function msg(string $id, string $subj, string $date, array $f = []): array {
    return ['raw' => mail_test_raw(['msgid' => "<$id@musteri.com>", 'subject' => $subj, 'date' => $date]), 'flags' => $f, 'date' => $date];
}
$SRV = [];
function okuyucu(): callable {
    return function (array $h) { global $SRV; $c = new MailImapClient($SRV[(int)$h['id']]->yeniBaglanti()); $c->baslat(false); $c->girisYap($h['imap_user'], $h['imap_pass']); return $c; };
}
function yazici(): callable {
    return function (array $h) { global $SRV; $c = new MailImapYazici($SRV[(int)$h['id']]->yeniBaglanti()); $c->baslat(false); $c->girisYap($h['imap_user'], $h['imap_pass']); return $c; };
}
function opt(array $ek = []): array { global $KILIT, $T; return array_merge(['istemci' => okuyucu(), 'yazici' => yazici(), 'kilit_dizin' => $KILIT, 'simdi' => $T, 'zorla' => true], $ek); }
function senk(int $hid, array $ek = []): array { global $db; return mail_sync_hesap($db, $hid, opt($ek)); }
function satir(string $msgid): ?array { global $db; $st = $db->prepare('SELECT * FROM mail_messages WHERE message_id = ?'); $st->execute([$msgid . '@musteri.com']); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
function kutu(int $hid, string $ad): array { global $SRV; return $SRV[$hid]->cfg['klasorler'][$ad]['mesajlar'] ?? []; }

$GON = mail_imap_utf7_encode('Gönderilmiş');
$COP = mail_imap_utf7_encode('Çöp');
$OGL = 'INBOX.OGL DE';

echo "=== 0. Şema yokken hiçbir şey yapılmaz ===\n";
$a = hesapEkle('info@asya.com');
$b = hesapEkle('export@asya.com');
ok('şema yok → mail_klasor_hazir false', !mail_klasor_hazir($db));
$r = mail_islem_okundu($db, [1], [$a], 7, true, opt());
ok('şema yok → işlem reddedilir (sunucuya gitmez)', !$r['ok'] && str_contains($r['mesaj'], 'şema'), json_encode($r, JSON_UNESCAPED_UNICODE));

mail_test_v2_kur($db);
ok('şema kuruldu', mail_klasor_hazir($db));

$SRV[$a] = new FakeMailStream(['user' => 'info@asya.com', 'pass' => 'imap-parola', 'caps' => ['IMAP4rev1', 'AUTH=PLAIN', 'UIDPLUS', 'MOVE', 'SPECIAL-USE'], 'klasorler' => [
    'INBOX' => ['mesajlar' => [10 => msg('i1', 'Sipariş KW52', '2026-12-18 09:00:00'), 11 => msg('i2', 'Fiyat', '2026-12-18 10:00:00'), 12 => msg('i3', 'Kalacak', '2026-12-18 11:00:00')], 'uidvalidity' => 900],
    $GON => ['mesajlar' => [], 'nitelik' => ['\Sent'], 'uidvalidity' => 901],
    $COP => ['mesajlar' => [], 'nitelik' => ['\Trash'], 'uidvalidity' => 902, 'uidnext' => 30],
    $OGL => ['mesajlar' => [5 => msg('o1', 'OGL DE onay', '2026-12-17 09:00:00', ['\Seen'])], 'uidvalidity' => 903, 'uidnext' => 6],
    'Spam' => ['mesajlar' => [3 => msg('s1', 'Reklam', '2026-12-17 08:00:00')], 'uidvalidity' => 904],
    '[Ust]' => ['mesajlar' => [], 'nitelik' => ['\Noselect']],
]]);
$db->prepare('UPDATE mail_accounts SET sent_folder = ? WHERE id = ?')->execute(['Gönderilmiş', $a]);

echo "\n=== 1. Senkron: klasör listesi + ek klasörler ===\n";
$s = senk($a);
ok('senkron başarılı', $s['ok'], json_encode($s, JSON_UNESCAPED_UNICODE));
$kl = mail_klasorler($db, $a);
$adlar = array_column($kl, 'name');
ok('tüm klasörler kaydedildi (6)', count($kl) === 6, json_encode($adlar, JSON_UNESCAPED_UNICODE));
$rol = array_column($kl, 'role', 'name');
ok('roller: INBOX=inbox, Gönderilmiş=sent, Çöp=trash, Spam=junk, OGL=custom', $rol['INBOX'] === 'inbox' && $rol['Gönderilmiş'] === 'sent' && $rol['Çöp'] === 'trash' && $rol['Spam'] === 'junk' && $rol[$OGL] === 'custom', json_encode($rol, JSON_UNESCAPED_UNICODE));
ok('sıra: Gelen önce, özel klasör sonda', $kl[0]['name'] === 'INBOX' && end($kl)['role'] === 'custom');
ok('hesabın Çöp / İstenmeyen kolonu dolduruldu', $db->query("SELECT trash_folder || '|' || junk_folder FROM mail_accounts WHERE id = $a")->fetchColumn() === 'Çöp|Spam');
ok('Noselect klasörü seçilemez', (int)array_column($kl, 'selectable', 'name')['[Ust]'] === 0);
ok('görünen ad: "INBOX." öneki atılır, rol adı Türkçe', mail_klasor_gorunen_ad(['name' => $OGL, 'delimiter' => '.', 'role' => 'custom']) === 'OGL DE' && mail_klasor_gorunen_ad(['name' => 'Spam', 'role' => 'junk']) === 'İstenmeyen');
$o1 = satir('o1');
ok('özel klasörün maili içe alındı (cevap beklemez, okundu = sunucu \Seen)', $o1 !== null && $o1['folder'] === $OGL && (int)$o1['needs_reply'] === 0 && (int)$o1['is_read'] === 1);
$s1 = satir('s1');
ok('İstenmeyen maili de alındı ama cevap beklemez', $s1 !== null && (int)$s1['needs_reply'] === 0 && (int)$s1['is_read'] === 0);
ok('gelen kutusu 3 mail (ilk tarama = geri dolum, cevap beklemez — eski kural)', (int)$db->query("SELECT COUNT(*) FROM mail_messages WHERE account_id = $a AND folder = 'INBOX'")->fetchColumn() === 3);
ok('ikinci senkron çift kayıt üretmez', senk($a)['ok'] && (int)$db->query("SELECT COUNT(*) FROM mail_messages WHERE account_id = $a")->fetchColumn() === 5);

echo "\n=== 2. Okundu / yıldız (sunucuya yazar) ===\n";
$i1 = satir('i1');
$r = mail_islem_okundu($db, [(int)$i1['id']], [$a], 7, true, opt());
ok('okundu: başarılı', $r['ok'] && $r['sayi'] === 1, json_encode($r, JSON_UNESCAPED_UNICODE));
ok('okundu: sunucuda \Seen', in_array('\Seen', kutu($a, 'INBOX')[10]['flags'] ?? [], true), json_encode(kutu($a, 'INBOX')[10]['flags'] ?? null));
ok('okundu: DB is_read=1, imap_seen=1, read_by', ($x = satir('i1')) && (int)$x['is_read'] === 1 && (int)$x['imap_seen'] === 1 && (int)$x['read_by'] === 7);
$r = mail_islem_okundu($db, [(int)$i1['id']], [$a], 7, false, opt());
ok('okunmadı: sunucudan \Seen kalktı + DB', $r['ok'] && !in_array('\Seen', kutu($a, 'INBOX')[10]['flags'] ?? [], true) && (int)satir('i1')['is_read'] === 0);
$r = mail_islem_yildiz($db, [(int)$i1['id']], [$a], 7, true, opt());
ok('yıldız: sunucuda \Flagged + DB flagged=1', $r['ok'] && in_array('\Flagged', kutu($a, 'INBOX')[10]['flags'] ?? [], true) && (int)satir('i1')['flagged'] === 1);
$r = mail_islem_okundu($db, [(int)$i1['id']], [$b], 7, true, opt());
ok('ACL: başka hesabın mail id\'si → bulunamadı (sunucuya gitmez)', !$r['ok'] && $r['sayi'] === 0);

echo "\n=== 3. Taşı (id korunur) ===\n";
$r = mail_islem_tasi($db, [(int)$i1['id']], [$a], 7, $OGL, opt());
ok('taşı: başarılı', $r['ok'] && $r['sayi'] === 1, json_encode($r, JSON_UNESCAPED_UNICODE));
$x = satir('i1');
ok('taşı: AYNI satır (id korunur), klasör/uidvalidity/uid yeni', (int)$x['id'] === (int)$i1['id'] && $x['folder'] === $OGL && (int)$x['uidvalidity'] === 903 && (int)$x['uid'] >= 6 && $x['deleted_at'] === null, json_encode($x));
ok('taşı: sunucuda gelen kutusundan çıktı, OGL klasöründe', !isset(kutu($a, 'INBOX')[10]) && isset(kutu($a, $OGL)[(int)$x['uid']]));
ok('taşı: taşınan mail artık cevap beklemez', (int)$x['needs_reply'] === 0);
ok('taşınan maili senkron çiftlemez', senk($a)['ok'] && (int)$db->query("SELECT COUNT(*) FROM mail_messages WHERE message_id = 'i1@musteri.com'")->fetchColumn() === 1);
$r = mail_islem_tasi($db, [(int)satir('i2')['id']], [$a], 7, 'Yok Böyle', opt());
ok('olmayan hedef klasör reddedilir', !$r['ok'] && isset(kutu($a, 'INBOX')[11]));

echo "\n=== 4. Sil: Çöp'e taşı, Çöp'te kalıcı ===\n";
$i2 = satir('i2');
$r = mail_islem_sil($db, [(int)$i2['id']], [$a], 7, false, opt());
ok('sil: Çöp\'e taşındı', $r['ok'] && str_contains($r['mesaj'], 'Çöp'), json_encode($r, JSON_UNESCAPED_UNICODE));
$x = satir('i2');
ok('sil: satır korunur, klasör = Çöp', (int)$x['id'] === (int)$i2['id'] && $x['folder'] === 'Çöp' && $x['deleted_at'] === null);
$r = mail_islem_sil($db, [(int)$i2['id']], [$a], 7, false, opt());
ok('Çöp\'te onaysız sil → onay istenir, hiçbir şey silinmez', !$r['ok'] && !empty($r['onay']) && satir('i2')['deleted_at'] === null);
$r = mail_islem_sil($db, [(int)$i2['id']], [$a], 7, true, opt());
ok('Çöp\'te onaylı sil → kalıcı (sunucudan EXPUNGE, satır deleted_at)', $r['ok'] && satir('i2')['deleted_at'] !== null && !isset(kutu($a, $COP)[(int)$x['uid']]), json_encode($r, JSON_UNESCAPED_UNICODE));
ok('silinen satır DB\'de durur (audit/sipariş bağları kopmaz)', satir('i2') !== null);
ok('audit: mail_delete + mail_move yazıldı', (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action IN ('mail_delete','mail_move')")->fetchColumn() >= 3);

echo "\n=== 5. Uzlaşma: Roundcube'da yapılan değişiklik buraya gelir ===\n";
// Roundcube'da: i3 okundu + yıldızlandı, s1 silindi (sunucu tarafında doğrudan)
$SRV[$a]->cfg['klasorler']['INBOX']['mesajlar'][12]['flags'] = ['\Seen', '\Flagged'];
unset($SRV[$a]->cfg['klasorler']['Spam']['mesajlar'][3]);
$s = senk($a, ['uzlas_zorla' => true]);
ok('senkron başarılı', $s['ok'], json_encode($s['notlar'] ?? [], JSON_UNESCAPED_UNICODE));
ok('Roundcube\'da okunan mail burada da okundu + yıldızlı', ($x = satir('i3')) && (int)$x['is_read'] === 1 && (int)$x['flagged'] === 1);
ok('sunucuda silinen mail gizlendi (deleted_at), satır durur', ($x = satir('s1')) && $x['deleted_at'] !== null);

echo "\n=== 6. MOVE/UIDPLUS olmayan sunucu ===\n";
$SRV[$b] = new FakeMailStream(['user' => 'export@asya.com', 'pass' => 'imap-parola', 'caps' => ['IMAP4rev1', 'AUTH=PLAIN'], 'klasorler' => [
    'INBOX' => ['mesajlar' => [1 => msg('b1', 'Teklif', '2026-12-18 09:00:00')], 'uidvalidity' => 70],
    'Trash' => ['mesajlar' => [], 'uidvalidity' => 71],
]]);
ok('B senkron', senk($b)['ok']);
$b1 = satir('b1');
$r = mail_islem_sil($db, [(int)$b1['id']], [$b], 7, false, opt());
ok('UIDPLUS yok: COPY + \Deleted ile Çöp\'e kopyalandı, gelen kutusundan EXPUNGE edilmedi', $r['ok'] && isset(kutu($b, 'INBOX')[1]) && in_array('\Deleted', kutu($b, 'INBOX')[1]['flags'] ?? [], true), json_encode($r, JSON_UNESCAPED_UNICODE));
ok('COPYUID yoksa satır gizlenir (hedef senkronu yeniden alır)', satir('b1')['deleted_at'] !== null || satir('b1')['folder'] === 'Trash');
$sonra = senk($b, ['uzlas_zorla' => true]);
ok('sonraki senkron Çöp\'teki kopyayı içe alır', $sonra['ok'] && (int)$db->query("SELECT COUNT(*) FROM mail_messages WHERE account_id = $b AND folder = 'Trash' AND deleted_at IS NULL")->fetchColumn() === 1);

$copB = (int)$db->query("SELECT id FROM mail_messages WHERE account_id = $b AND folder = 'Trash' AND deleted_at IS NULL")->fetchColumn();
$r = mail_islem_sil($db, [$copB], [$b], 7, true, opt());
ok('UIDPLUS yok + Çöp\'te kalıcı sil: sunucuda silinmez, satır İŞARETLENMEZ (ekrandan kaybolmaz), açık hata', !$r['ok'] && $r['sayi'] === 0 && str_contains($r['mesaj'], 'SİLİNMEDİ')
    && $db->query("SELECT deleted_at FROM mail_messages WHERE id = $copB")->fetchColumn() === null && count(kutu($b, 'Trash')) === 1, json_encode($r, JSON_UNESCAPED_UNICODE));

echo "\n=== 7. Kaynak değişmezleri ===\n";
$src = (string)file_get_contents($ROOT . '/config/mail_klasor.php');
ok('mail_klasor.php DELETE FROM mail_messages içermez (satır silinmez)', !preg_match('/DELETE\s+FROM\s+mail_messages/i', $src));
ok('mail_sync.php yazma katmanını yüklemez', !str_contains((string)file_get_contents($ROOT . '/config/mail_sync.php'), 'mail_imap_yaz'));

mail_test_bitir();
