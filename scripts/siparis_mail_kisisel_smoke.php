<?php
// =========================================================
// scripts/siparis_mail_kisisel_smoke.php — Mail v2 KİŞİSEL hesap modelinde OGL / Frugro "Mailden al" + cron kapsamı (F1)
//   php scripts/siparis_mail_kisisel_smoke.php   → çıkış kodu 0 = tüm testler geçti
//
// Sahip kararı (2026-12-19): sipariş taraması YALNIZ sahibinin "Sipariş taramasına aç" işaretlediği AKTİF hesapları okur —
// taramayı KİMİN başlattığından bağımsız (sipariş kullanıcısının kendi posta kutusu olması gerekmez). Sonuç herkese görünür;
// "Maili aç" (mail.php?m=) YALNIZ mailin hesap sahibine çizilir, diğerine soluk "Mail size ait değil".
// Birleşik harness (_siparis_mail_test_lib.php) + v2 kolonları testte ALTER ile; config/mail_v2_sema.php yoksa mail_v2_kolon_var() yedeği.
// Eski model (kolonsuz) davranışı siparis_mail_smoke / siparis_mail_oto_smoke / frugro_mail_smoke'ta sabittir.
// =========================================================
require_once __DIR__ . '/_siparis_mail_test_lib.php';
require_once $ROOT . '/config/siparis_mail_oto.php';
require_once $ROOT . '/config/frugro_core.php';
require_once $ROOT . '/config/frugro_mail.php';

if (!function_exists('mail_v2_kolon_var')) {
    function mail_v2_kolon_var(PDO $pdo, string $tablo, string $kolon): bool
    {
        if (!preg_match('/^[a-z_]+$/', $tablo . $kolon)) return false;
        try { $pdo->query("SELECT `$kolon` FROM `$tablo` LIMIT 0"); return true; } catch (PDOException $e) { return false; }
    }
}

ini_set('session.save_path', sys_get_temp_dir()); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();
$db = db();
smt_kur($db);
smt_parse_kancasi_kur();
foreach (frg_tablolar() as $ddl) { [$t, $ix] = siparis_ddl_sqlite($ddl); $db->exec($t); foreach ($ix as $i) $db->exec($i); }
foreach (['owner_user_id INT NULL', 'siparis_tara TINYINT(1) NOT NULL DEFAULT 0', 'signature TEXT NULL'] as $k) $db->exec('ALTER TABLE mail_accounts ADD COLUMN ' . $k);
$IS_ADMIN = true; $PERMS = []; $UID = 1; $AKTIF_DEPO = 'DEPO1';
$SIMDI = '2026-10-18 12:00:00';

// A: sahibi 2, taramaya AÇIK · B: sahibi 3, taramaya KAPALI · D: sahibi 2, açık ama PASİF
$A = smt_hesap('export@ornek.test'); $B = smt_hesap('iletisim@ornek.test'); $D = smt_hesap('pasif@ornek.test', false);
$db->exec("UPDATE mail_accounts SET owner_user_id = 2, siparis_tara = 1 WHERE id = $A");
$db->exec("UPDATE mail_accounts SET owner_user_id = 3, siparis_tara = 0 WHERE id = $B");
$db->exec("UPDATE mail_accounts SET owner_user_id = 2, siparis_tara = 1 WHERE id = $D");
$MAIL = [$A => 'export@ornek.test', $B => 'iletisim@ornek.test'];

echo "=== A. Kapsam ===\n";
ok('v2 açık (mail_kisisel_mi)', mail_kisisel_mi($db));
ok('siparis_mail_hesaplar (ayar listesi + cron) = yalnız AKTİF + siparis_tara', array_column(siparis_mail_hesaplar($db), 'id') === [$A]);
ok('ayar: taramaya kapalı hesap seçilemez', !siparis_mail_ayar_kaydet($db, ['hesaplar' => [$B], 'gonderen' => []], 1)['ok'] && siparis_mail_ayar_kaydet($db, ['hesaplar' => [$A], 'gonderen' => []], 1)['ok']);
smt_ayar([$A, $B, $D], ['lojistik' => ['log@ornek.test']]);
ok('cron hesapları (siparis_mail_oto_hesaplar) = ayarlı ∩ siparis_tara', siparis_mail_oto_hesaplar($db, siparis_mail_ayar_oku($db)) === [$A]);
ok('tarama hesapları kullanıcıdan BAĞIMSIZ: posta kutusu olmayan (4) ve yönetici (1) aynı kapsamı alır',
    siparis_mail_tarama_hesaplari($db, siparis_mail_ayar_oku($db), 4) === [$A] && siparis_mail_tarama_hesaplari($db, siparis_mail_ayar_oku($db), 1) === [$A]
    && siparis_mail_tarama_hesaplari($db, siparis_mail_ayar_oku($db), 3) === [$A]);

echo "\n=== B. Tarama (posta kutusu OLMAYAN sipariş kullanıcısı) ===\n";
$mA = smt_mail($A, $MAIL[$A], 'log@ornek.test', [smt_ek('2', 'LL.pdf', smt_pdf('ll-k1'))], '2026-10-16 08:00:00', ['subject' => 'KONU-A', 'from_name' => 'Gonderen A']);
$mB = smt_mail($B, $MAIL[$B], 'log@ornek.test', [smt_ek('2', 'LL2.pdf', smt_pdf('ll-k2'))], '2026-10-16 08:10:00', ['subject' => 'KONU-B', 'from_name' => 'Gonderen B']);
$IS_ADMIN = false; $PERMS = ['siparis.read', 'siparis.write', 'mail.read']; $UID = 4;
$r = smt_tara('lojistik', 4, 'DEPO1', ['simdi' => $SIMDI]);
$st = array_column((array)($r['son']['satirlar'] ?? []), 'durum', 'm');
ok('kendi posta kutusu olmayan kullanıcı taramayı çalıştırır; taramaya açık hesabın PDF\'i alındı', $r['ok'] && ($st[$mA] ?? '') === 'alindi', json_encode($r));
ok('taramaya KAPALI hesabın maili planda YOK', !isset($st[$mB]));
ok('uyarı: ayarlı 2 kutu taramaya kapalı/pasif (atama metni yok)', (bool)preg_grep('/2 posta kutusu sipariş taramasına kapalı ya da pasif/', (array)$r['son']['uyarilar']) && !preg_grep('/size atanmamış/', (array)$r['son']['uyarilar']), json_encode($r['son']['uyarilar'] ?? []));
smt_ayar([$B], ['lojistik' => ['log@ornek.test']]);
$r = siparis_mail_baslat($db, 'lojistik', 4, 'DEPO1', ['simdi' => $SIMDI]);
ok('ayarlı hiçbir kutu taramaya açık değilse → 400 hesap + yönlendiren metin', !$r['ok'] && $r['kod'] === 'hesap' && str_contains($r['mesaj'], 'Sipariş taramasına aç'), json_encode($r));
// tarama sürerken sahip kutuyu kapatırsa kalan ekler işlenmez
smt_ayar([$A], ['lojistik' => ['log@ornek.test']]);
$mA2 = smt_mail($A, $MAIL[$A], 'log@ornek.test', [smt_ek('2', 'LL3.pdf', smt_pdf('ll-k3'))], '2026-10-16 09:00:00');
$r = siparis_mail_baslat($db, 'lojistik', 4, 'DEPO1', ['simdi' => $SIMDI]);
$db->exec("UPDATE mail_accounts SET siparis_tara = 0 WHERE id = $A");
$r2 = siparis_mail_adim($db, (string)($r['tarama_id'] ?? ''), 4, 'DEPO1', ['simdi' => $SIMDI, 'istemci' => smt_fabrika()]);
$st2 = array_column((array)($r2['son']['satirlar'] ?? []), 'hata', 'm');
ok('tarama sürerken kutu taramaya kapatılırsa ek işlenmez ("artık sipariş taramasına açık değil")', $r['ok'] && !empty($r2['bitti']) && str_contains((string)($st2[$mA2] ?? ''), 'artık sipariş taramasına açık değil'), json_encode($r2));
$db->exec("UPDATE mail_accounts SET siparis_tara = 1 WHERE id = $A");

echo "\n=== C. Sonuç kartı: \"Maili aç\" yalnız sahibine ===\n";
$son = ['tarama_id' => 'x', 'uid' => 4, 'depo' => 'DEPO1', 'tur' => 'lojistik', 'basla' => strtotime($SIMDI), 'bitis' => strtotime($SIMDI), 'durum' => 'bitti',
    'sayac' => ['mail' => 2, 'pdf' => 2, 'alindi' => 1, 'zaten' => 0, 'onceden' => 0, 'atlandi' => 0, 'hata' => 1], 'pdfsiz' => 0, 'uyarilar' => [],
    'satirlar' => [siparis_mail_satir(['m' => $mA, 'p' => '2', 'dosya' => 'LL.pdf'], 'alindi', ['tur' => 'll']),
                   siparis_mail_satir(['m' => $mB, 'p' => '2', 'dosya' => 'LL2.pdf'], 'hata', ['hata' => 'x'])]];
$h2 = sipui_mail_sonuc_html($db, $son, mail_gorunur_hesap_idleri(2, $db));
$h4 = sipui_mail_sonuc_html($db, $son, mail_gorunur_hesap_idleri(4, $db));
$h1 = sipui_mail_sonuc_html($db, $son, mail_gorunur_hesap_idleri(1, $db, true));
$h3 = sipui_mail_sonuc_html($db, $son, mail_gorunur_hesap_idleri(3, $db));
ok('hesap sahibi (2) taramaya açık kutunun mailinde "Maili aç" bağlantısını görür', str_contains($h2, 'href="mail.php?m=' . $mA . '"') && str_contains($h2, 'KONU-A'));
ok('sahip olmayan (4): gönderen/konu görünür, bağlantı YOK, "Mail size ait değil"', str_contains($h4, 'KONU-A') && str_contains($h4, 'Gonderen A') && !str_contains($h4, 'mail.php?m=') && str_contains($h4, 'Mail size ait değil'));
ok('YÖNETİCİ (1) de sahip değil → bağlantı YOK', !str_contains($h1, 'mail.php?m=' . $mA) && str_contains($h1, 'Mail size ait değil'));
ok('taramaya kapalı kutunun maili: sahibi olmayana gönderen/konu SIZMAZ', !str_contains($h4, 'KONU-B') && !str_contains($h2, 'KONU-B'));
ok('taramaya kapalı kutunun sahibi (3) kendi mailini açabilir', str_contains($h3, 'href="mail.php?m=' . $mB . '"') && !str_contains($h3, 'href="mail.php?m=' . $mA . '"'));

echo "\n=== D. Frugro ===\n";
ok('Frugro ayar: taramaya kapalı hesap seçilemez', !frgm_ayar_kaydet($db, ['hesaplar' => [$B], 'gonderen' => 'frugro@ornek.test'], 1)['ok']);
siparis_mail_kv_yaz($db, FRGM_KV_AYAR, ['hesaplar' => [$B], 'gonderen' => ['frugro@ornek.test']]);
$PERMS = ['siparis.read', 'siparis.write', 'mail.read', 'siparis.frugro.read', 'siparis.frugro.create']; $UID = 4;
$r = frgm_baslat($db, 4, 'DEPO1', ['simdi' => $SIMDI]);
ok('Frugro: ayarlı kutu taramaya kapalı → 400 hesap', !$r['ok'] && ($r['kod'] ?? '') === 'hesap' && str_contains((string)$r['mesaj'], 'taramasına açık değil'), json_encode($r));
siparis_mail_kv_yaz($db, FRGM_KV_AYAR, ['hesaplar' => [$A, $B], 'gonderen' => ['frugro@ornek.test']]);
$r = frgm_baslat($db, 4, 'DEPO1', ['simdi' => $SIMDI]);
ok('Frugro: posta kutusu olmayan kullanıcı taramaya açık kutuyu tarar; kapalı kutu için uyarı', $r['ok'] && (bool)preg_grep('/1 posta kutusu sipariş taramasına kapalı/', (array)($r['uyarilar'] ?? $r['son']['uyarilar'] ?? [])), json_encode($r));
$fs = ['uid' => 4, 'bitis' => strtotime($SIMDI), 'sayac' => ['mail' => 2], 'uyarilar' => [], 'eksiz' => 0,
       'satirlar' => [['m' => $mA, 'dosya' => 'ol.xlsx', 'durum' => 'alindi', 'po' => []], ['m' => $mB, 'dosya' => 'ol2.xlsx', 'durum' => 'hata', 'po' => []]]];
$f2 = frgm_sonuc_html($db, $fs, mail_gorunur_hesap_idleri(2, $db));
$f4 = frgm_sonuc_html($db, $fs, mail_gorunur_hesap_idleri(4, $db));
ok('Frugro sonuç: sahip "Maili aç" görür', str_contains($f2, 'href="mail.php?m=' . $mA . '"'));
ok('Frugro sonuç: sahip olmayan konu görür ama bağlantı yok ("Mail size ait değil"); kapalı kutu konusu sızmaz',
    str_contains($f4, 'KONU-A') && !str_contains($f4, 'mail.php?m=') && str_contains($f4, 'Mail size ait değil') && !str_contains($f4, 'KONU-B'));

echo "\n=== E. Klasör süzgeci (v2: Çöp / İstenmeyen / Taslak / silinmiş dışlanır, özel klasör taranır) ===\n";
foreach (['trash_folder VARCHAR(100) NULL', 'junk_folder VARCHAR(100) NULL', 'drafts_folder VARCHAR(100) NULL'] as $k) $db->exec('ALTER TABLE mail_accounts ADD COLUMN ' . $k);
$db->exec('ALTER TABLE mail_messages ADD COLUMN deleted_at DATETIME NULL');
$db->exec("CREATE TABLE mail_folders (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INT NOT NULL, name VARCHAR(190) NOT NULL, role VARCHAR(10) NOT NULL DEFAULT 'custom')");
$db->exec("UPDATE mail_accounts SET trash_folder = 'Trash', junk_folder = NULL, drafts_folder = NULL WHERE id = $A");
$db->exec("INSERT INTO mail_folders (account_id, name, role) VALUES ($A, 'Spam', 'junk'), ($A, 'Taslaklar', 'drafts'), ($A, 'OGL DE', 'custom')");
$E = [];
foreach (['INBOX' => 'E-GELEN', 'OGL DE' => 'E-OZEL', 'Trash' => 'E-COP', 'Spam' => 'E-SPAM', 'Taslaklar' => 'E-TASLAK', 'INBOX#sil' => 'E-SILINMIS'] as $kl => $konu) {
    $E[$konu] = smt_mail($A, $MAIL[$A], 'log@ornek.test', [smt_ek('2', $konu . '.pdf', smt_pdf($konu))], '2026-10-17 08:00:00',
        ['subject' => $konu, 'folder' => explode('#', $kl)[0], 'mid' => 'e-' . $konu]);
}
$db->exec('UPDATE mail_messages SET deleted_at = ' . $db->quote('2026-10-17 09:00:00') . ' WHERE id = ' . (int)$E['E-SILINMIS']);
$ad = array_column(siparis_mail_adaylar($db, [$A], null, '2026-10-17 00:00:00', 100), 'subject');
sort($ad);
ok('adaylar: Gelen + ÖZEL klasör (OGL DE) taranır', in_array('E-GELEN', $ad, true) && in_array('E-OZEL', $ad, true), json_encode($ad));
ok('adaylar: Çöp (hesap trash_folder) · İstenmeyen / Taslak (mail_folders.role) · silinmiş mail DIŞLANIR',
    !array_intersect(['E-COP', 'E-SPAM', 'E-TASLAK', 'E-SILINMIS'], $ad), json_encode($ad));
ok('gönderici listesiyle de aynı süzgeç', array_column(siparis_mail_adaylar($db, [$A], ['log@ornek.test'], '2026-10-17 00:00:00', 100), 'subject') !== []
    && !array_intersect(['E-COP', 'E-SPAM', 'E-TASLAK', 'E-SILINMIS'], array_column(siparis_mail_adaylar($db, [$A], ['log@ornek.test'], '2026-10-17 00:00:00', 100), 'subject')));
$gk = mail_gelen_kutusu_sql($db, 'mm');
$n = (int)$db->query("SELECT COUNT(*) FROM mail_messages mm WHERE mm.account_id = $A AND mm.subject LIKE 'E-%'" . $gk)->fetchColumn();
ok('rozet süzgeci (mail_gelen_kutusu_sql): yalnız gelen kutusundaki silinmemiş mail sayılır', $n === 1, (string)$n);

siparis_test_bitir();
