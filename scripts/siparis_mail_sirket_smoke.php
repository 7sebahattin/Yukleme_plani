<?php
// =========================================================
// scripts/siparis_mail_sirket_smoke.php — ŞİRKET İÇİ mail modelinde OGL / Frugro "Mailden al" + cron kapsamı
//   php scripts/siparis_mail_sirket_smoke.php   → çıkış kodu 0 = tüm testler geçti
//
// Sahip kararı (2026-12-20): hesapları yönetici ekler; "Sipariş taramasına aç" işaretli AKTİF kutular OTOMATİK taranır (sipariş
// ayarlarında kutu seçimi yok; kayıttaki seçim okunmaz). Tarama kimin başlattığından bağımsızdır. Sonuç herkese görünür;
// "Maili aç" (mail.php?m=) Mail Merkezi'nde o hesabı görebilene (mail.read → tüm aktif hesaplar) çizilir, diğerine "Mail Merkezi izniniz yok".
// v2 kolonları testte ALTER ile. v2 öncesi davranış siparis_mail_smoke / siparis_mail_oto_smoke / frugro_mail_smoke'ta sabittir.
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

// A: taramaya AÇIK · B: taramaya KAPALI · D: açık ama PASİF (hepsini yönetici ekledi)
$A = smt_hesap('export@ornek.test'); $B = smt_hesap('iletisim@ornek.test'); $D = smt_hesap('pasif@ornek.test', false);
$db->exec("UPDATE mail_accounts SET siparis_tara = 1 WHERE id IN ($A, $D)");
$MAIL = [$A => 'export@ornek.test', $B => 'iletisim@ornek.test'];

echo "=== A. Kapsam: işaretli kutular OTOMATİK ===\n";
ok('v2 açık (mail_hesap_v2_mi)', mail_hesap_v2_mi($db));
ok('siparis_mail_hesaplar (ayar listesi + cron) = yalnız AKTİF + siparis_tara', array_column(siparis_mail_hesaplar($db), 'id') === [$A]);
ok('ayar kaydı kutu seçimini YOK SAYAR (kapalı kutu verilse de hata yok)', siparis_mail_ayar_kaydet($db, ['hesaplar' => [$B], 'gonderen' => []], 1)['ok']);
smt_ayar([$B], ['lojistik' => ['log@ornek.test']]);   // eski kayıt: yalnız kapalı kutu seçili
ok('ayar_oku: hesaplar = işaretli kutular (kayıttaki eski seçim okunmaz)', siparis_mail_ayar_oku($db)['hesaplar'] === [$A]);
ok('ayarli_mi: işaretli kutu + gönderen yeter', siparis_mail_ayarli_mi(siparis_mail_ayar_oku($db), 'lojistik'));
ok('cron hesapları (siparis_mail_oto_hesaplar) = işaretli aktif kutular', siparis_mail_oto_hesaplar($db, siparis_mail_ayar_oku($db)) === [$A]);
ok('tarama hesapları kullanıcıdan BAĞIMSIZ (4, 1, 3 aynı)',
    siparis_mail_tarama_hesaplari($db, siparis_mail_ayar_oku($db), 4) === [$A] && siparis_mail_tarama_hesaplari($db, siparis_mail_ayar_oku($db), 1) === [$A]
    && siparis_mail_tarama_hesaplari($db, siparis_mail_ayar_oku($db), 3) === [$A]);
$db->exec("UPDATE mail_accounts SET siparis_tara = 1 WHERE id = $B");
ok('yeni işaretlenen kutu ayarda seçim gerekmeden kapsama girer', siparis_mail_ayar_oku($db)['hesaplar'] === [$A, $B]);
$db->exec("UPDATE mail_accounts SET siparis_tara = 0 WHERE id = $B");

echo "\n=== B. Tarama ===\n";
$mA = smt_mail($A, $MAIL[$A], 'log@ornek.test', [smt_ek('2', 'LL.pdf', smt_pdf('ll-k1'))], '2026-10-16 08:00:00', ['subject' => 'KONU-A', 'from_name' => 'Gonderen A']);
$mB = smt_mail($B, $MAIL[$B], 'log@ornek.test', [smt_ek('2', 'LL2.pdf', smt_pdf('ll-k2'))], '2026-10-16 08:10:00', ['subject' => 'KONU-B', 'from_name' => 'Gonderen B']);
$IS_ADMIN = false; $PERMS = ['siparis.read', 'siparis.write', 'mail.read']; $UID = 4;
$r = smt_tara('lojistik', 4, 'DEPO1', ['simdi' => $SIMDI]);
$st = array_column((array)($r['son']['satirlar'] ?? []), 'durum', 'm');
ok('yönetici olmayan kullanıcı taramayı çalıştırır; işaretli kutunun PDF\'i alındı', $r['ok'] && ($st[$mA] ?? '') === 'alindi', json_encode($r));
ok('işaretsiz kutunun maili planda YOK', !isset($st[$mB]));
ok('"taranmadı / atanmamış" uyarısı YOK (seçim = işaretli kutular)', !preg_grep('/taranmadı|atanmamış/', (array)$r['son']['uyarilar']), json_encode($r['son']['uyarilar'] ?? []));
$db->exec("UPDATE mail_accounts SET siparis_tara = 0 WHERE id IN ($A, $D)");
// v696: v2 kartı tüm kutuları işaretsiz bırakır → yönetici işareti hiç kullanmadıysa eski seçim (kayıtta $B) taranır
ok('işaret HİÇ kullanılmadı → eski OGL seçimi sürer (ayar + kapsam + cron + ekran aynı kutu)', siparis_mail_eski_secim_mi($db)
    && siparis_mail_ayar_oku($db)['hesaplar'] === [$B] && siparis_mail_tarama_kapsami($db, 4) === [$B]
    && siparis_mail_oto_hesaplar($db, siparis_mail_ayar_oku($db)) === [$B] && array_column(siparis_mail_hesaplar($db), 'id') === [$B]);
$IS_ADMIN = true;
siparis_mail_ayar_kaydet($db, ['gonderen' => ['lojistik' => 'log@ornek.test']], 1);
$IS_ADMIN = false;
ok('v2 ekranından ayar kaydı eski seçimi SİLMEZ', siparis_mail_ayar_oku($db)['hesaplar'] === [$B]);
$r = smt_tara('lojistik', 4, 'DEPO1', ['simdi' => $SIMDI]);
$st = array_column((array)($r['son']['satirlar'] ?? []), 'durum', 'm');
ok('eski seçimdeki kutunun Loading List maili alınır', $r['ok'] && ($st[$mB] ?? '') === 'alindi', json_encode($r));
$db->exec('UPDATE mail_accounts SET is_active = 0 WHERE id = ' . $B);
ok('eski seçimdeki PASİF kutu taranmaz', siparis_mail_kutu_idleri($db) === []);
$db->exec('UPDATE mail_accounts SET is_active = 1 WHERE id = ' . $B);
smt_ayar([], ['lojistik' => ['log@ornek.test']]);
ok('kayıtlı seçim boşaltılmışsa daha önce eki taranmış kutular (defter)', siparis_mail_kutu_idleri($db) === [$A, $B], json_encode(siparis_mail_kutu_idleri($db)));
audit_log_event('mail_account_update', 'mail_accounts', $A, ['siparis_tara' => '1'], ['siparis_tara' => '0']);
ok('yönetici işareti kullanıp kaldırdıysa eski seçime DÖNÜLMEZ', siparis_mail_kutu_idleri($db) === [] && !siparis_mail_eski_secim_mi($db));
$r = siparis_mail_baslat($db, 'lojistik', 4, 'DEPO1', ['simdi' => $SIMDI]);
ok('işaretli kutu yoksa → 400 hesap + "Sipariş taramasına aç" yönlendirmesi', !$r['ok'] && $r['kod'] === 'hesap' && str_contains($r['mesaj'], 'Sipariş taramasına aç'), json_encode($r));
$db->exec("UPDATE mail_accounts SET siparis_tara = 1 WHERE id = $A");
// tarama sürerken yönetici kutunun işaretini kaldırırsa kalan ekler işlenmez
$mA2 = smt_mail($A, $MAIL[$A], 'log@ornek.test', [smt_ek('2', 'LL3.pdf', smt_pdf('ll-k3'))], '2026-10-16 09:00:00');
$r = siparis_mail_baslat($db, 'lojistik', 4, 'DEPO1', ['simdi' => $SIMDI]);
$db->exec("UPDATE mail_accounts SET siparis_tara = 0 WHERE id = $A");
$r2 = siparis_mail_adim($db, (string)($r['tarama_id'] ?? ''), 4, 'DEPO1', ['simdi' => $SIMDI, 'istemci' => smt_fabrika()]);
$st2 = array_column((array)($r2['son']['satirlar'] ?? []), 'hata', 'm');
ok('tarama sürerken işaret kaldırılırsa ek işlenmez ("artık sipariş taramasına açık değil")', $r['ok'] && !empty($r2['bitti']) && str_contains((string)($st2[$mA2] ?? ''), 'artık sipariş taramasına açık değil'), json_encode($r2));
$db->exec("UPDATE mail_accounts SET siparis_tara = 1 WHERE id = $A");

echo "\n=== C. Sonuç kartı: \"Maili aç\" Mail Merkezi'nde görebilene ===\n";
$son = ['tarama_id' => 'x', 'uid' => 4, 'depo' => 'DEPO1', 'tur' => 'lojistik', 'basla' => strtotime($SIMDI), 'bitis' => strtotime($SIMDI), 'durum' => 'bitti',
    'sayac' => ['mail' => 2, 'pdf' => 2, 'alindi' => 1, 'zaten' => 0, 'onceden' => 0, 'atlandi' => 0, 'hata' => 1], 'pdfsiz' => 0, 'uyarilar' => [],
    'satirlar' => [siparis_mail_satir(['m' => $mA, 'p' => '2', 'dosya' => 'LL.pdf'], 'alindi', ['tur' => 'll']),
                   siparis_mail_satir(['m' => $mB, 'p' => '2', 'dosya' => 'LL2.pdf'], 'hata', ['hata' => 'x'])]];
$PERMS = ['siparis.read', 'mail.read'];
$hOkur = sipui_mail_sonuc_html($db, $son, mail_gorunur_hesap_idleri(2, $db));
$PERMS = ['siparis.read'];
$hYok = sipui_mail_sonuc_html($db, $son, mail_gorunur_hesap_idleri(4, $db));
$h1 = sipui_mail_sonuc_html($db, $son, mail_gorunur_hesap_idleri(1, $db, true));
ok('mail.read olan kullanıcı her iki mailde de "Maili aç" görür (tüm aktif hesaplar)', str_contains($hOkur, 'href="mail.php?m=' . $mA . '"') && str_contains($hOkur, 'href="mail.php?m=' . $mB . '"') && str_contains($hOkur, 'KONU-A'));
ok('mail.read OLMAYAN: işaretli kutunun gönderen/konusu görünür, bağlantı YOK, "Mail Merkezi izniniz yok"', str_contains($hYok, 'KONU-A') && str_contains($hYok, 'Gonderen A') && !str_contains($hYok, 'mail.php?m=') && str_contains($hYok, 'Mail Merkezi izniniz yok'));
ok('mail.read OLMAYAN: işaretsiz kutunun konusu SIZMAZ', !str_contains($hYok, 'KONU-B'));
ok('YÖNETİCİ her mailde "Maili aç"', str_contains($h1, 'href="mail.php?m=' . $mA . '"') && str_contains($h1, 'href="mail.php?m=' . $mB . '"'));

echo "\n=== D. Frugro ===\n";
$IS_ADMIN = true; $PERMS = []; $UID = 1;
ok('Frugro ayar kaydı kutu seçimini yok sayar', frgm_ayar_kaydet($db, ['hesaplar' => [$B], 'gonderen' => 'frugro@ornek.test'], 1)['ok']);
ok('Frugro ayar_oku: hesaplar = işaretli kutular', frgm_ayar_oku($db)['hesaplar'] === [$A]);
$PERMS = ['siparis.read', 'siparis.write', 'mail.read', 'siparis.frugro.read', 'siparis.frugro.create']; $IS_ADMIN = false; $UID = 4;
$db->exec("UPDATE mail_accounts SET siparis_tara = 0 WHERE id = $A");
$r = frgm_baslat($db, 4, 'DEPO1', ['simdi' => $SIMDI]);
ok('Frugro: işaretli kutu yok → 400 hesap', !$r['ok'] && ($r['kod'] ?? '') === 'hesap' && str_contains((string)$r['mesaj'], 'taramasına açık posta kutusu yok'), json_encode($r));
$db->exec("UPDATE mail_accounts SET siparis_tara = 1 WHERE id = $A");
$r = frgm_baslat($db, 4, 'DEPO1', ['simdi' => $SIMDI]);
ok('Frugro: yönetici olmayan kullanıcı işaretli kutuyu tarar, uyarı yok', $r['ok'] && !preg_grep('/taranmadı|kapalı/', (array)($r['uyarilar'] ?? $r['son']['uyarilar'] ?? [])), json_encode($r));
$fs = ['uid' => 4, 'bitis' => strtotime($SIMDI), 'sayac' => ['mail' => 2], 'uyarilar' => [], 'eksiz' => 0,
       'satirlar' => [['m' => $mA, 'dosya' => 'ol.xlsx', 'durum' => 'alindi', 'po' => []], ['m' => $mB, 'dosya' => 'ol2.xlsx', 'durum' => 'hata', 'po' => []]]];
$PERMS = ['mail.read'];
$fOkur = frgm_sonuc_html($db, $fs, mail_gorunur_hesap_idleri(2, $db));
$PERMS = [];
$fYok = frgm_sonuc_html($db, $fs, mail_gorunur_hesap_idleri(4, $db));
ok('Frugro sonuç: mail.read "Maili aç" görür', str_contains($fOkur, 'href="mail.php?m=' . $mA . '"'));
ok('Frugro sonuç: mail.read olmayan konu görür ama bağlantı yok; işaretsiz kutu konusu sızmaz',
    str_contains($fYok, 'KONU-A') && !str_contains($fYok, 'mail.php?m=') && str_contains($fYok, 'Mail Merkezi izniniz yok') && !str_contains($fYok, 'KONU-B'));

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
