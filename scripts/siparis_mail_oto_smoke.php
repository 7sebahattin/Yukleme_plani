<?php
// =========================================================
// scripts/siparis_mail_oto_smoke.php — v634 OTOMATİK (cron) mail taraması testleri
//   php scripts/siparis_mail_oto_smoke.php   → çıkış kodu 0 = tüm testler geçti
//
// Birleşik harness (_siparis_mail_test_lib.php): bellek içi SQLite + sahte IMAP + GERÇEK config/siparis_mail_oto.php.
// Hepsi SENTETİK (@ornek.test). Oturum YOK gibi davranılır: $UID = 0, yetki yok, izinli depo listesi BOŞ — içe aktarma
// yalnız siparis_sistem_baglami() ile geçebilir.
// A göndericiden bağımsız alım · B ödeme belgesi adres onayı · C yük sınırı / yeni önce · D geçici hata sınırı ·
// E sistem bağlamı sızmaz · F aday seçimi (en yeniler) · G meşgul / kurulmadı · H bildirim metinleri · I keşfedilen adresler + durum satırı
// =========================================================
require_once __DIR__ . '/_siparis_mail_test_lib.php';
require_once $ROOT . '/config/siparis_mail_oto.php';

$db = db();
smt_kur($db);
smt_parse_kancasi_kur();
$SIMDI = '2026-11-20 12:00:00';
$IS_ADMIN = false; $PERMS = []; $UID = 0; $AKTIF_DEPO = null; $DEPOLAR = [];   // oturumsuz cron gibi
$say = static fn(string $s): int => (int)$db->query($s)->fetchColumn();
$oto = static fn(array $o = []): array => siparis_mail_oto_calistir($db, $o + ['simdi' => $SIMDI, 'istemci' => smt_fabrika()]);

$A = smt_hesap('export@ornek.test');
$P = smt_hesap('pasif@ornek.test', false);
$MA = 'export@ornek.test';

echo "=== G. Kurulmadı / ayarsız ===\n";
$r = $oto();
ok('ayarsız (posta kutusu seçilmemiş) → SKIP ayarsiz, hata değil', $r['ok'] && $r['durum'] === 'ayarsiz', json_encode($r));
smt_ayar([$A, $P], ['siparis' => ['po@ornek.test'], 'odeme' => ['odeme@ornek.test']]);
ok('pasif posta kutusu otomatik taramaya girmez', siparis_mail_oto_hesaplar($db, siparis_mail_ayar_oku($db)) === [$A]);

echo "\n=== A. Göndericiden bağımsız alım ===\n";
$mPo   = smt_mail($A, $MA, 'po@ornek.test',     [smt_ek('2', 'po.pdf', smt_pdf('po-a'))], '2026-11-19 08:00:00');
$mLl   = smt_mail($A, $MA, 'yeni@ornek.test',   [smt_ek('2', 'yukleme.pdf', smt_pdf('ll-a'))], '2026-11-19 09:00:00');   // listede YOK
$mBil  = smt_mail($A, $MA, 'reklam@ornek.test', [smt_ek('2', 'brosur.pdf', smt_pdf('bilinmiyor-a'))], '2026-11-19 10:00:00');
$mEski = smt_mail($A, $MA, 'yeni@ornek.test',   [smt_ek('2', 'eski.pdf', smt_pdf('pc-eski'))], '2026-08-01 10:00:00');  // 90 gün dışı
$mSent = smt_mail($A, $MA, 'yeni@ornek.test',   [smt_ek('2', 'giden.pdf', smt_pdf('pc-giden'))], '2026-11-19 11:00:00', ['folder' => 'Sent']);
$mPdfs = smt_mail($A, $MA, 'yeni@ornek.test',   [smt_ek('2', 'tablo.xlsx', 'x', 'application/vnd.ms-excel')], '2026-11-19 11:30:00');
$r = $oto();
ok('çalıştırma bitti (kalan 0)', $r['ok'] && $r['durum'] === 'bitti' && $r['kalan'] === 0, json_encode($r));
ok('listedeki adresten PO + listede OLMAYAN adresten LL alındı; tanınmayan PDF atlandı', $r['sayac']['alindi'] === 2 && $r['sayac']['atlandi'] === 1, json_encode($r['sayac']));
$def = $db->query("SELECT record_id, user_id, new_values FROM audit_log WHERE action = 'siparis_mail_ek' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$sonuc = []; foreach ($def as $d) $sonuc[(int)$d['record_id']] = json_decode($d['new_values'], true)['sonuc'];
ok('defter: PO alindi · LL alindi · broşür taninmadi', ($sonuc[$mPo] ?? '') === 'alindi' && ($sonuc[$mLl] ?? '') === 'alindi' && ($sonuc[$mBil] ?? '') === 'taninmadi', json_encode($sonuc));
ok('90 gün dışı, Gönderilenler ve PDF eki olmayan mail hiç denenmedi', !isset($sonuc[$mEski]) && !isset($sonuc[$mSent]) && !isset($sonuc[$mPdfs]));
ok('defter kullanıcısı 0 (otomatik); adres/dosya adı deftere YAZILMAZ', count(array_filter($def, fn($d) => (int)$d['user_id'] !== 0)) === 0 && !str_contains(json_encode($def), 'ornek.test') && !str_contains(json_encode($def), 'yukleme.pdf'));
ok('belgeler kaynak=mail, depo = son çare boş (tek depo tanımı yok, düğme taraması yok)', $say("SELECT COUNT(*) FROM siparis_belgeler WHERE kaynak = 'mail' AND depo = ''") === 2, json_encode($db->query('SELECT kaynak, depo FROM siparis_belgeler')->fetchAll(PDO::FETCH_ASSOC)));
ok('sevkiyatlar açıldı (PO 2 sevkiyat + LL)', $say('SELECT COUNT(*) FROM siparis_sevkiyatlar') >= 2);
$akis = siparis_bildirim_liste($db, '', true, 100);
$metinler = implode("\n", array_column($akis, 'metin'));
ok('🔔 akışı: yeni sevkiyat olayları yazıldı', str_contains($metinler, 'Yeni sevkiyat') || str_contains($metinler, 'Güncellendi'), $metinler);
ok('🔔 listede olmayan adresten gelen belge işaretli; listedeki adres işaretsiz',
    substr_count($metinler, 'listede olmayan adresten') >= 1 && count(array_filter($akis, fn($b) => str_contains($b['metin'], 'Sipariş (PO)') && str_contains($b['metin'], 'listede olmayan'))) === 0, $metinler);
$durum = siparis_mail_oto_durum($db);
ok('durum kaydı: bitti, sayılar, son_alindi; adres YOK', ($durum['durum'] ?? '') === 'bitti' && (int)$durum['son_alindi'] === strtotime($SIMDI) && !str_contains(json_encode($durum), '@'), json_encode($durum));
ok('audit siparis_mail_oto yalnız sayılar', ($a = (string)$db->query("SELECT new_values FROM audit_log WHERE action = 'siparis_mail_oto'")->fetchColumn()) !== '' && !str_contains($a, '@'), $a);
smt_sayac_sifirla();
$r = $oto();
ok('ikinci çalıştırma: hepsi defterde son karar → IMAP bağlantısı 0, yeni kayıt yok', $r['sayac']['pdf'] === 0 && $GLOBALS['SMT_BAGLANTI'] === 0 && $say('SELECT COUNT(*) FROM siparis_belgeler') === 2, json_encode($r));
$IS_ADMIN = true; $UID = 1; $AKTIF_DEPO = 'DEPO1'; $DEPOLAR = null;
$rb = smt_tara('siparis', 1, 'DEPO1', ['simdi' => $SIMDI]);
ok('düğme taraması otomatik taramanın aldığını "daha önce alınmış" görür (iki yol aynı defter)', $rb['ok'] && in_array('onceden', smt_durumlar($rb), true) && !in_array('alindi', smt_durumlar($rb), true), json_encode(smt_durumlar($rb)));
$IS_ADMIN = false; $UID = 0; $AKTIF_DEPO = null; $DEPOLAR = [];

echo "\n=== B. Ödeme belgesi: yalnız onaylı adresten ===\n";
$mOd = smt_mail($A, $MA, 'muhasebe-yeni@ornek.test', [smt_ek('2', 'avizo.pdf', smt_pdf('odeme-a'))], '2026-11-19 12:00:00');
$r = $oto();
$od = $say('SELECT COUNT(*) FROM siparis_odemeler');
$d = siparis_mail_defter($db, [$mOd])[$mOd]['2'] ?? [];
ok('listede olmayan adresten avizo ÖDEMEYE YAZILMADI (adres_onay)', $od === 0 && ($d['sonuc'] ?? '') === 'adres_onay', json_encode([$od, $d]));
$akis = siparis_bildirim_liste($db, '', true, 100);
ok('❓ onay bildirimi (ödeme görünürlüğünde, bağlantı ayarlar#mail-kesif)', ($akis[0]['ikon'] ?? '') === '❓' && $akis[0]['link'] === 'siparis_ayarlar.php#mail-kesif', json_encode($akis[0] ?? null));
ok('❓ bildirimi ödeme yetkisi olmayana görünmez', !in_array('❓', array_column(siparis_bildirim_liste($db, '', false, 100), 'ikon'), true));
smt_sayac_sifirla();
$r = $oto();
ok('onay beklerken yeniden indirilmez (adres hâlâ listede değil)', $r['sayac']['pdf'] === 0 && $GLOBALS['SMT_BAGLANTI'] === 0, json_encode($r));
smt_ayar([$A], ['siparis' => ['po@ornek.test'], 'odeme' => ['odeme@ornek.test', 'muhasebe-yeni@ornek.test']]);
$r = $oto();
$d = siparis_mail_defter($db, [$mOd])[$mOd]['2'] ?? [];
ok('adres onaylanınca sonraki çalıştırmada avizo ödemeye yazıldı', $say('SELECT COUNT(*) FROM siparis_odemeler') === 1 && ($d['sonuc'] ?? '') === 'alindi', json_encode([$r, $d]));
ok('💶 ödeme bildirimi akışta', in_array('💶', array_column(siparis_bildirim_liste($db, '', true, 100), 'ikon'), true));
ok('defter: adres_onay ödeme ALMAYAN tarama için son karar, ödeme alan için onaysızken son, onaylıyken değil',
    siparis_mail_defter_son_mu(['sonuc' => 'adres_onay'], ['po', 'pc']) && siparis_mail_defter_son_mu(['sonuc' => 'adres_onay'], ['po', 'odeme'], false) && !siparis_mail_defter_son_mu(['sonuc' => 'adres_onay'], ['odeme'], true));

echo "\n=== B2. v635: elle yüklenip «Tanınmayan» kalmış avizo otomatik taramada ödemeye yazılır ===\n";
$elleBayt = smt_pdf('odeme-elle');
$db->prepare('INSERT INTO siparis_belgeler (tur, kaynak, durum, sha256, disk_adi, orijinal_ad, mime, boyut, depo, yukleyen, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute(['bilinmiyor', 'yukleme', 'islendi', hash('sha256', $elleBayt), 'x.pdf', 'avizo-elle.pdf', 'application/pdf', strlen($elleBayt), 'DEPO1', 1, $SIMDI]);
$odOnce = $say('SELECT COUNT(*) FROM siparis_odemeler');
$mEl = smt_mail($A, $MA, 'odeme@ornek.test', [smt_ek('2', 'avizo-elle.pdf', $elleBayt)], '2026-11-19 12:30:00');
$r = $oto();
$d = siparis_mail_defter($db, [$mEl])[$mEl]['2'] ?? [];
ok('aynı içerik siparis_belgeler\'de olsa da avizo ödemeye yazıldı (eskiden «zaten» ile yutuluyordu)', $say('SELECT COUNT(*) FROM siparis_odemeler') === $odOnce + 1 && ($d['sonuc'] ?? '') === 'alindi', json_encode([$d, $r['sayac'] ?? null]));
$db->exec("UPDATE siparis_belgeler SET deleted_at = '2026-11-19 12:40:00' WHERE orijinal_ad = 'avizo-elle.pdf'");
$mEl2 = smt_mail($A, $MA, 'odeme@ornek.test', [smt_ek('2', 'avizo-elle.pdf', $elleBayt)], '2026-11-19 12:45:00');
$r = $oto();
$d = siparis_mail_defter($db, [$mEl2])[$mEl2]['2'] ?? [];
ok('«Tanınmayan» satırı silinmiş olsa da avizo «silinmis» sayılmaz → ödeme zaten kayıtlı (zaten)', ($d['sonuc'] ?? '') === 'zaten' && $say('SELECT COUNT(*) FROM siparis_odemeler') === $odOnce + 1, json_encode($d));

echo "\n=== C. Yük sınırı + yeni mail önce ===\n";
$eskiler = [];
for ($i = 1; $i <= 3; $i++) $eskiler[] = smt_mail($A, $MA, 'x' . $i . '@ornek.test', [smt_ek('2', "e$i.pdf", smt_pdf('bilinmiyor-e' . $i))], '2026-10-0' . $i . ' 10:00:00');
$yeni = smt_mail($A, $MA, 'z@ornek.test', [smt_ek('2', 'z.pdf', smt_pdf('bilinmiyor-z'))], '2026-11-20 11:00:00');
$r = $oto(['toplam_ek' => 1]);
$d = siparis_mail_defter($db, array_merge($eskiler, [$yeni]));
ok('toplam_ek=1: tek ek işlendi, kalan 3, durum devam', $r['sayac']['pdf'] === 1 && $r['kalan'] === 3 && $r['durum'] === 'devam', json_encode($r));
ok('birikmiş geçmiş varken önce YENİ (≤ 2 gün) mail işlendi', isset($d[$yeni]) && count($d) === 1, json_encode(array_keys($d)));
$r = $oto(['toplam_ek' => 2]);
$d = siparis_mail_defter($db, $eskiler);
ok('geçmiş eskiden yeniye işlenir', isset($d[$eskiler[0]], $d[$eskiler[1]]) && !isset($d[$eskiler[2]]) && $r['kalan'] === 1, json_encode([array_keys($d), $r['kalan']]));
$r = $oto();
ok('sonraki çalıştırma kalanı bitirir', $r['durum'] === 'bitti' && $r['kalan'] === 0, json_encode($r));

echo "\n=== D. Geçici hata sınırı ===\n";
$mHata = smt_mail($A, $MA, 'k@ornek.test', [smt_ek('3', 'yok.pdf', null)], '2026-11-20 11:30:00');   // sunucuda baytı yok
$bozukIstemci = static function (array $h): MailImapClient { throw new RuntimeException('bağlantı yok'); };
for ($i = 0; $i < 4; $i++) $r = siparis_mail_oto_calistir($db, ['simdi' => $SIMDI, 'istemci' => $bozukIstemci]);
$durum = siparis_mail_oto_durum($db);
ok('bağlantı hatası deftere yazılmaz; 3 denemeden sonra otomatik tarama eki bırakır', !isset(siparis_mail_defter($db, [$mHata])[$mHata]) && (int)($durum['deneme'][$mHata . '|3'] ?? 0) === 3 && (int)$durum['birakilan'] === 1 && $r['sayac']['pdf'] === 0, json_encode([$durum, $r]));

echo "\n=== E. Sistem bağlamı sızmaz ===\n";
ok('çalıştırma sonrası sistem bağlamı kapalı', !siparis_sistem_baglami() && !isset($GLOBALS['_siparis_sistem_baglami']));
$GLOBALS['_siparis_sistem_baglami'] = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
$web = siparis_sistem_baglami();
unset($_SERVER['REQUEST_METHOD']);
$cli = siparis_sistem_baglami();
unset($GLOBALS['_siparis_sistem_baglami']);
ok('web isteğinde (REQUEST_METHOD var) bayrak açık olsa bile sistem bağlamı YOK; CLI\'de var', !$web && $cli);
ok('oturumsuz bağlamda depo görünürlüğü kapalı (bayrak yokken)', !siparis_gorunur(['depo' => 'DEPO1']));
$src = (string)file_get_contents($ROOT . '/config/siparis_core.php') . file_get_contents($ROOT . '/config/siparis_eslestir.php');
ok('sistem bağlamı yalnız siparis_mail_oto.php\'de açılır', substr_count((string)file_get_contents($ROOT . '/config/siparis_mail_oto.php'), "\$GLOBALS['_siparis_sistem_baglami'] = true") === 1
    && !preg_match("/_siparis_sistem_baglami'\]\s*=\s*true/", $src));
$cron = (string)file_get_contents($ROOT . '/scripts/mail_sync_cron.php');
ok('mail_sync_cron: otomatik tarama senkrondan SONRA, try/catch içinde, $bitti zaten true', strpos($cron, '$bitti = true;') < strpos($cron, 'siparis_mail_oto_cron(') && str_contains($cron, 'catch (Throwable $e)'));

echo "\n=== F. Aday seçimi: sınır aşılınca EN YENİLER ===\n";
$ad = siparis_mail_adaylar($db, [$A], null, '2026-08-22 00:00:00', 2);
ok('limit 2 → en yeni iki mail, eskiden yeniye sıralı', count($ad) === 2 && strcmp((string)$ad[0]['received_at'], (string)$ad[1]['received_at']) <= 0 && (string)$ad[1]['received_at'] === '2026-11-20 11:30:00', json_encode(array_column($ad, 'received_at')));
ok('göndericisiz aday: PDF izi olmayan mail (xlsx) gelmez', !in_array($mPdfs, array_map('intval', array_column(siparis_mail_adaylar($db, [$A], null, '2026-08-22 00:00:00', 100), 'id')), true));
ok('gönderen listeli aday (düğme) aynı kalır', array_map('intval', array_column(siparis_mail_adaylar($db, [$A], ['po@ornek.test'], '2026-08-22 00:00:00', 100), 'id')) === [$mPo]);
ok('pencere 90 gün (düğme + otomatik)', SIPARIS_MAIL_GUN === 90);

echo "\n=== G2. Meşgul ===\n";
siparis_mail_kv_yaz($db, SIPARIS_MAIL_KV_TARAMA, ['id' => 'abcdabcdabcdabcd', 'uid' => 1, 'guncel' => strtotime($SIMDI) - 30, 'tur' => 'siparis', 'oge' => [], 'i' => 0]);
$r = $oto();
ok('kullanıcının düğme taraması sürerken çalıştırma atlanır (SKIP mesgul)', $r['ok'] && $r['durum'] === 'mesgul');
siparis_mail_kv_sil($db, SIPARIS_MAIL_KV_TARAMA);
$sat = siparis_mail_oto_cron($db);
ok('cron satırı OK/SKIP biçiminde, adres içermez', (bool)preg_match('/^(OK|SKIP) siparis-oto: /', $sat[0]) && !str_contains(implode('', $sat), '@'), json_encode($sat));

echo "\n=== H. Bildirim öğeleri (saf) ===\n";
$og = siparis_bildirim_ogeleri('oto', [
    ['durum' => 'alindi', 'tur' => 'll', 'sevkiyatlar' => [['id' => 5, 'order_ref' => 'TC1.10', 'yeni' => false]], 'catisma' => 0, 'yeni_adres' => true],
    ['durum' => 'adres_onay', 'tur' => 'odeme'],
    ['durum' => 'taninmadi'],
]);
ok('oto: LL olayı lojistik türünde, yeni adres işaretli; adres_onay → ❓ ödeme olayı; taninmadi olay üretmez',
    count($og) === 2 && $og[0]['tur'] === 'lojistik' && str_contains($og[0]['metin'], 'listede olmayan adresten') && $og[1]['tur'] === 'odeme' && $og[1]['ikon'] === '❓', json_encode($og));

echo "\n=== I. Keşfedilen adresler + durum satırı ===\n";
$TSIM = strtotime($SIMDI);
$mOd2 = smt_mail($A, $MA, 'kesin@ornek.test', [smt_ek('2', 'avizo2.pdf', smt_pdf('odeme-b'))], '2026-11-19 13:00:00');
$oto();
$kes = siparis_mail_kesif($db, null, $TSIM);
$kesA = array_column($kes, null, 'adres');
ok('keşif: listede olmayan LL göndericisi (lojistik) görünür', isset($kesA['yeni@ornek.test']['turler']['lojistik']), json_encode($kes));
ok('keşif: onay bekleyen ödeme göndericisi en üstte, onay işaretli', ($kes[0]['adres'] ?? '') === 'kesin@ornek.test' && $kes[0]['onay'] === true && isset($kes[0]['turler']['odeme']), json_encode($kes[0] ?? null));
ok('keşif: listedeki adres, kendi posta kutusu ve tanınmayan belge göndericisi YOK',
    !isset($kesA['po@ornek.test']) && !isset($kesA['muhasebe-yeni@ornek.test']) && !isset($kesA['export@ornek.test']) && !isset($kesA['reklam@ornek.test']), json_encode(array_keys($kesA)));
ok('keşif: 90 gün dışı mail sayılmaz', count(siparis_mail_kesif($db, null, $TSIM + 200 * 86400)) === 0);
ok('ekleme yetkisiz → reddedilir, ayar değişmez', !siparis_mail_kesif_ekle($db, 'kesin@ornek.test', 'odeme', 0)['ok'] && !in_array('kesin@ornek.test', siparis_mail_ayar_oku($db)['gonderen']['odeme'], true));
$IS_ADMIN = true;
ok('ekleme: keşifte olmayan adres reddedilir', !siparis_mail_kesif_ekle($db, 'baska@ornek.test', 'odeme', 1)['ok']);
ok('ekleme: adresin GELMEDİĞİ tür reddedilir', !siparis_mail_kesif_ekle($db, 'kesin@ornek.test', 'siparis', 1)['ok']);
ok('ekleme: geçersiz tür reddedilir', !siparis_mail_kesif_ekle($db, 'kesin@ornek.test', 'x', 1)['ok']);
$aud0 = $say("SELECT COUNT(*) FROM audit_log WHERE action = 'siparis_mail_ayar'");
$ek = siparis_mail_kesif_ekle($db, 'KESIN@ornek.test', 'odeme', 1);
$ay = siparis_mail_ayar_oku($db);
ok('ekleme: adres Ödeme listesine eklendi, diğer listeler/hesaplar korundu', $ek['ok'] && in_array('kesin@ornek.test', $ay['gonderen']['odeme'], true)
    && in_array('muhasebe-yeni@ornek.test', $ay['gonderen']['odeme'], true) && $ay['gonderen']['siparis'] === ['po@ornek.test'] && $ay['hesaplar'] === [$A], json_encode([$ek, $ay]));
$audE = (string)$db->query("SELECT new_values FROM audit_log WHERE action = 'siparis_mail_ayar' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('ekleme audit\'i yalnız sayılar (adres yok)', $say("SELECT COUNT(*) FROM audit_log WHERE action = 'siparis_mail_ayar'") === $aud0 + 1 && !str_contains($audE, '@'), $audE);
ok('eklenen adres keşiften düşer', !in_array('kesin@ornek.test', array_column(siparis_mail_kesif($db, null, $TSIM), 'adres'), true));
$IS_ADMIN = false;
$r = $oto();
ok('onaylanan adresin bekleyen avizosu sonraki çalıştırmada ödeme yoluna girdi (aynı ödeme → zaten; adres_onay kalmadı)', $r['sayac']['pdf'] === 1 && in_array(siparis_mail_defter($db, [$mOd2])[$mOd2]['2']['sonuc'] ?? '', ['alindi', 'zaten'], true), json_encode($r));
ok('gönderen sınırı 25 (keşif eklemesine yer)', SIPARIS_MAIL_GONDEREN_MAX === 25);

$s0 = sipui_mail_oto_satir(null, $TSIM, true);
ok('durum satırı: hiç çalışmadı (yöneticiye cron ipucu, title)', str_contains($s0, 'henüz çalışmadı') && str_contains($s0, 'mail_sync_cron') && !str_contains(sipui_mail_oto_satir(null, $TSIM, false), 'mail_sync_cron'));
$s1 = sipui_mail_oto_satir(['zaman' => $TSIM - 600, 'durum' => 'devam', 'sayac' => ['alindi' => 3], 'kalan' => 7], $TSIM);
ok('durum satırı: zaman · alınan · sıradaki, uyarısız', str_contains($s1, '3 yeni belge') && str_contains($s1, '7 ek sırada') && !str_contains($s1, 'sip-mail-oto-uyari'), $s1);
ok('durum satırı: hata ve 3 saatten eski çalışma uyarı verir',
    str_contains(sipui_mail_oto_satir(['zaman' => $TSIM, 'durum' => 'hata'], $TSIM), '⚠ son çalışmada hata') && str_contains(sipui_mail_oto_satir(['zaman' => $TSIM - 5 * 3600, 'durum' => 'bitti'], $TSIM), '5 saattir çalışmadı'));
ok('durum satırı gerçek durum kaydıyla çizilir, adres içermez', !str_contains(sipui_mail_oto_satir(siparis_mail_oto_durum($db), $TSIM), '@'));
$blok = sipui_mail_blok_html(['hazir' => true, 'ayarli' => ['siparis' => true], 'oto_durum' => siparis_mail_oto_durum($db)]);
ok('Mailden al bloğu durum satırını içerir (oto_durum verilince)', str_contains($blok, 'data-sip-oto-durum=') && !str_contains(sipui_mail_blok_html(['hazir' => true, 'ayarli' => ['siparis' => true]]), 'data-sip-oto-durum='));

siparis_test_bitir();
