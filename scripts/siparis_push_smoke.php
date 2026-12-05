<?php
// =========================================================
// scripts/siparis_push_smoke.php — v634 Chrome (Web Push) bildirimleri testleri
//   php scripts/siparis_push_smoke.php   → çıkış kodu 0 = tüm testler geçti
// Bellek içi SQLite (birleşik harness) + GERÇEK config/siparis_push.php; HTTP gönderimi test kancasıyla yakalanır (ağ YOK).
// A VAPID + JWT imzası · B uç beyaz listesi · C abonelik · D cron itmesi · E olay çekme · F kapı · G statik
// =========================================================
require_once __DIR__ . '/_siparis_mail_test_lib.php';
require_once $ROOT . '/config/role_content.php';
require_once $ROOT . '/config/siparis_push.php';

$db = db();
smt_kur($db);
$IS_ADMIN = true; $PERMS = []; $UID = 1; $AKTIF_DEPO = 'DEPO1';
$TS = strtotime('2026-11-20 12:00:00');
$FCM = 'https://fcm.googleapis.com/fcm/send/abcDEF123:xyz';
$FCM2 = 'https://fcm.googleapis.com/fcm/send/ikinci-tarayici';

echo "=== A. VAPID + JWT ===\n";
ok('anahtar yokken üretmeden okuma null', siparis_push_vapid($db) === null);
$v = siparis_push_vapid($db, true);
$pubHam = siparis_push_b64u_coz((string)($v['pub'] ?? ''));
ok('P-256 anahtar üretildi; açık anahtar 65 bayt sıkıştırılmamış nokta (0x04)', $v !== null && strlen($pubHam) === 65 && $pubHam[0] === "\x04");
ok('ikinci çağrı AYNI anahtarı döndürür (yeniden üretmez)', siparis_push_vapid($db, true)['pub'] === $v['pub']);
siparis_push_koken_yaz($db, 'https://asya.ornek.test');
siparis_push_koken_yaz($db, 'javascript:alert(1)');
ok('köken yalnız https://alan biçiminde yazılır', siparis_push_vapid($db)['koken'] === 'https://asya.ornek.test');
$v = siparis_push_vapid($db);
$jwt = (string)siparis_push_jwt($v, $FCM, $TS);
[$h, $p, $s] = array_pad(explode('.', $jwt), 3, '');
$hj = json_decode(siparis_push_b64u_coz($h), true); $pj = json_decode(siparis_push_b64u_coz($p), true);
ok('JWT başlığı ES256, aud = uç kökeni, sub = site kökeni, exp ≤ 24 sa', ($hj['alg'] ?? '') === 'ES256' && ($pj['aud'] ?? '') === 'https://fcm.googleapis.com'
    && ($pj['sub'] ?? '') === 'https://asya.ornek.test' && $pj['exp'] > $TS && $pj['exp'] - $TS <= 86400, json_encode([$hj, $pj]));
$ham = siparis_push_b64u_coz($s);
$der = static function (string $ham): string {   // R||S → DER (doğrulama için)
    $int = static function (string $b): string { $b = ltrim($b, "\0"); if ($b === '' || ord($b[0]) & 0x80) $b = "\0" . $b; return "\x02" . chr(strlen($b)) . $b; };
    $g = $int(substr($ham, 0, 32)) . $int(substr($ham, 32));
    return "\x30" . chr(strlen($g)) . $g;
};
$acik = openssl_pkey_get_details(openssl_pkey_get_private($v['pem']))['key'];
ok('imza 64 bayt ham R||S ve açık anahtarla DOĞRULANIR', strlen($ham) === 64 && openssl_verify($h . '.' . $p, $der($ham), $acik, OPENSSL_ALGO_SHA256) === 1);
$hepsi = true;
for ($i = 0; $i < 40; $i++) {   // DER'deki 0x00 dolgulu / kısa R-S değerleri de doğru çevrilmeli
    $j = (string)siparis_push_jwt($v, $FCM, $TS + $i);
    [$a, $b, $c] = explode('.', $j);
    if (openssl_verify($a . '.' . $b, $der(siparis_push_b64u_coz($c)), $acik, OPENSSL_ALGO_SHA256) !== 1) $hepsi = false;
}
ok('40 farklı imza da doğrulanır (DER → ham çevirisi dolgu durumlarında doğru)', $hepsi);

echo "\n=== B. Uç beyaz listesi (SSRF) ===\n";
ok('bilinen itme servisleri kabul', siparis_push_uc_gecerli($FCM) && siparis_push_uc_gecerli('https://updates.push.services.mozilla.com/wpush/v2/x')
    && siparis_push_uc_gecerli('https://wns2-par02p.notify.windows.com/w/?token=x') && siparis_push_uc_gecerli('https://web.push.apple.com/abc'));
ok('başka adresler RED (http, iç ağ, benzer alan adı, @ hilesi)', !siparis_push_uc_gecerli('http://fcm.googleapis.com/x') && !siparis_push_uc_gecerli('https://127.0.0.1/x')
    && !siparis_push_uc_gecerli('https://fcm.googleapis.com.kotu.test/x') && !siparis_push_uc_gecerli('https://kotu.test/@fcm.googleapis.com')
    && !siparis_push_uc_gecerli('https://evilnotify.windows.com.kotu/x') && !siparis_push_uc_gecerli('https://fcm.googleapis.com/' . str_repeat('a', 1001)));

echo "\n=== C. Abonelik ===\n";
ok('geçersiz uç reddedilir', !siparis_push_abone_ekle($db, 1, 'https://kotu.test/x', true, 'DEPO1', $TS)['ok']);
$e1 = siparis_push_abone_ekle($db, 1, $FCM, true, 'DEPO1', $TS);
siparis_push_abone_ekle($db, 2, $FCM2, false, 'DEPO2', $TS);
$e2 = siparis_push_abone_ekle($db, 1, $FCM, true, 'DEPO1', $TS + 5);   // aynı uç → tek kayıt
$e3 = siparis_push_abone_ekle($db, 1, $FCM, false, 'DEPO1', $TS + 6);
siparis_push_abone_ekle($db, 1, $FCM, true, 'DEPO1', $TS + 5);
ok('degisti: yeni kayıt evet · aynı bayraklarla günlük yenileme HAYIR (audit yazılmaz) · bayrak değişince evet', $e1['degisti'] === true && $e2['degisti'] === false && $e3['degisti'] === true, json_encode([$e1, $e2, $e3]));
$ab = siparis_push_aboneler($db);
ok('aynı uç tek kayıt; iki tarayıcı', count($ab) === 2 && $ab[1]['uc'] === $FCM && $ab[1]['t'] === $TS + 5, json_encode($ab));
ok('başka kullanıcı kendi olmayan aboneliği silemez', !siparis_push_abone_sil($db, $FCM, 2) && count(siparis_push_aboneler($db)) === 2);
$kv = (string)$db->query("SELECT deger FROM hks_kv WHERE anahtar = 'siparis_push_abonelik'")->fetchColumn();
ok('abonelik kaydında e-posta / ad yok (yalnız uç + uid + bayrak)', !str_contains($kv, '@') && !str_contains($kv, 'Kullanıcı'));

echo "\n=== D. Cron itmesi ===\n";
$gelen = [];
$http = function (string $url, array $b) use (&$gelen): int { $gelen[] = [$url, $b]; return str_contains($url, 'ikinci') ? 410 : 201; };
siparis_bildirim_ekle($db, [['tur' => 'siparis', 'ikon' => '🆕', 'metin' => 'Eski olay', 'link' => 'siparisler.php', 'sid' => 0]], 'DEPO1', $TS - 3600);
$r = siparis_push_cron($db, ['simdi' => $TS, 'http' => $http]);
ok('ilk çalıştırma: geçmiş olay için itme YOK', $gelen === [] && $r === [], json_encode($r));
$r = siparis_push_cron($db, ['simdi' => $TS, 'http' => $http]);
ok('yeni olay yoksa itme yok', $gelen === []);
siparis_bildirim_ekle($db, [['tur' => 'odeme', 'ikon' => '💶', 'metin' => 'Ödeme avizosu', 'link' => 'siparis_odemeler.php', 'sid' => 0]], 'DEPO1', $TS);
$r = siparis_push_cron($db, ['simdi' => $TS, 'http' => $http]);
ok('ödeme olayı yalnız ödeme görebilen aboneye gider', count($gelen) === 1 && $gelen[0][0] === $FCM, json_encode(array_column($gelen, 0)));
$bas = implode("\n", $gelen[0][1]);
ok('itme YÜKSÜZ + VAPID başlığı + TTL', str_contains($bas, 'Content-Length: 0') && str_contains($bas, 'Authorization: vapid t=') && str_contains($bas, 'k=' . $v['pub']) && str_contains($bas, 'TTL: 86400'));
ok('cron satırı', ($r[0] ?? '') !== '' && str_starts_with($r[0], 'OK siparis-push: 1 yeni olay · 1 tarayıcıya bildirim'), json_encode($r));
$gelen = [];
siparis_bildirim_ekle($db, [['tur' => 'siparis', 'ikon' => '🆕', 'metin' => 'Yeni sevkiyat DEPO2', 'link' => 'siparisler.php', 'sid' => 0]], 'DEPO2', $TS);
$r = siparis_push_cron($db, ['simdi' => $TS, 'http' => $http]);
ok('sevkiyat olayı yalnız o depodaki aboneye; 410 dönen abonelik silinir', count($gelen) === 1 && $gelen[0][0] === $FCM2 && count(siparis_push_aboneler($db)) === 1 && str_contains($r[0], 'geçersiz abonelik silindi'), json_encode([$gelen, $r]));
$gelen = [];
siparis_bildirim_ekle($db, [['tur' => 'siparis', 'ikon' => '🆕', 'metin' => 'Depo boş olay', 'link' => 'siparisler.php', 'sid' => 0]], '', $TS);
siparis_push_cron($db, ['simdi' => $TS, 'http' => static fn(): int => 500]);
ok('hata kodunda abonelik silinmez (geçici)', count(siparis_push_aboneler($db)) === 1);

echo "\n=== E. Service Worker olay çekme ===\n";
$o = siparis_push_olaylar($db, 'DEPO1', false, 0, $TS);
ok('son=0: yalnız son 30 dk; ödeme görmeyene ödeme olayı yok; en yeni önce', array_column($o['olaylar'], 'metin') === ['Depo boş olay'] && $o['en_son'] > 0, json_encode($o));
$o2 = siparis_push_olaylar($db, 'DEPO1', true, 1, $TS);
ok('son=1: id > 1 olanlar (ödeme görene ödeme dahil), başka depo olayı yok', array_column($o2['olaylar'], 'metin') === ['Depo boş olay', 'Ödeme avizosu'], json_encode($o2));
ok('en çok 5 olay', count(siparis_push_olaylar($db, 'DEPO1', true, 0, $TS + 99999)['olaylar']) <= 5);

echo "\n=== F. Kapı (varsayılan kapalı) ===\n";
$IS_ADMIN = true; $PERMS = [];
$k1 = siparis_push_kapi();
$IS_ADMIN = false; $PERMS = ['siparis.read', 'siparis.write', 'siparis.delete', 'mail.read', 'mail.admin', 'users.admin', 'reports.export'];
$k2 = siparis_push_kapi();
$PERMS = ['siparis.ogl.read', 'ui.siparis.push_bildirim'];
$k3 = siparis_push_kapi();
$PERMS = ['ui.siparis.push_bildirim'];
$k4 = siparis_push_kapi();
ok('yönetici açık · ilgisiz geniş izinli rol KAPALI · OGL okuma + yeni anahtar açık · anahtar tek başına (OGL yok) kapalı', $k1 && !$k2 && $k3 && !$k4, json_encode([$k1, $k2, $k3, $k4]));
$IS_ADMIN = true; $PERMS = [];
$oge = role_content_flat()['ui.siparis.push_bildirim'] ?? null;
ok('içerik anahtarı katalogda, since = 0 (eski rollere kendiliğinden AÇILMAZ)', is_array($oge) && (int)$oge['since'] === 0);
$helpers = (string)file_get_contents($ROOT . '/config/helpers.php');
ok('kurulum tohumunda yok', !str_contains($helpers, 'ui.siparis.push_bildirim'));

echo "\n=== G. Statik ===\n";
$uc = (string)file_get_contents($ROOT . '/siparis_push.php');
ok('uç: require_login + require_siparis(read) + kapı + POST\'ta CSRF', str_contains($uc, 'require_login()') && str_contains($uc, "require_siparis('read')") && str_contains($uc, 'siparis_push_kapi()') && str_contains($uc, 'csrf_check('));
$getDal = (string)substr($uc, (int)strpos($uc, "=== 'GET'"), (int)strpos($uc, "!== 'POST'") - (int)strpos($uc, "=== 'GET'"));
ok('uç: GET dalı salt okunur (anahtar ÜRETMEZ: siparis_push_vapid(…, true) / abone / kv_yaz YOK); üretim POST islem=anahtar', $getDal !== '' && !preg_match('/siparis_push_vapid\(\$pdo, true\)|abone_ekle|kv_yaz|audit_log_event/', $getDal) && str_contains($uc, "\$islem === 'anahtar'"));
ok('uç: abonelik audit\'i yalnız değişince (günlük yenileme yazmaz)', str_contains($uc, "if (!empty(\$r['degisti'])) audit_log_event('siparis_push_abone'"));
ok('uç adı sw bypass regex\'ine uyar (önbelleğe alınmaz)', (bool)preg_match('/siparis(ler|_[a-z]+)?\.php/', 'siparis_push.php'));
$sw = (string)file_get_contents($ROOT . '/sw.js');
ok('sw.js: push + notificationclick; içerik oturumla çekilir; meta önbellek sürümde silinmez', str_contains($sw, "addEventListener('push'") && str_contains($sw, "addEventListener('notificationclick'")
    && str_contains($sw, "siparis_push.php?olaylar=1") && str_contains($sw, "k !== PUSH_META"));
ok('sw.js: bildirime tıklama yalnız aynı kökene gider', str_contains($sw, 'hedef.origin !== self.location.origin'));
$cfg = (string)file_get_contents($ROOT . '/config/siparis_push.php');
ok('gönderim: yönlendirme izlenmez, yalnız https', str_contains($cfg, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($cfg, 'CURLPROTO_HTTPS'));

siparis_test_bitir();
