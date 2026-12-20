<?php
// =========================================================
// scripts/_wa_dinleyici_sayfa_smoke.php — wa_dinleyici_smoke.php'nin B bölümü (ayrı süreç; doğrudan da çalışır).
// Gerçek whatsapp_beyan_aktar.php (v683 "WhatsApp Beyan": Mesajlar · Dinleyici · Ayarlar) alt süreç harness'ıyla
// (scripts/_cari_istek.php): kapılar + görünüm + POST. CARI_E2E_DB verilirse örnek veri kalıcı kalır (tasarim_render.php için).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!defined('HKS_CRED_KEY')) define('HKS_CRED_KEY', 'test-ana-anahtar-0123456789abcdef');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');   // alt süreçler (sayfa) aynı ana anahtarı görsün
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/wa_dinleyici_core.php';
require_once $ROOT . '/config/whatsapp_core.php';
require_once $ROOT . '/config/whatsapp_beyan_ui.php';

function okb(string $ad, bool $kosul, string $ek = ''): void { echo ($kosul ? 'PASS ' : 'FAIL ') . $ad . (!$kosul && $ek !== '' ? " :: $ek" : '') . "\n"; }
$ist = static fn(array $s): array => cari_t_istek($s + ['dosya' => 'whatsapp_beyan_aktar.php']);
$yasak = static fn(array $r): bool => $r['kod'] === 403 || str_contains((string)$r['hata'], 'forbidden');
$din = ['sekme' => 'dinleyici'];
$ayr = ['sekme' => 'ayarlar'];
$csrf = 'test-csrf-belirteci';

echo "\n=== B. Sayfa (whatsapp_beyan_aktar.php) ===\n";
$db = $PDO_TEST;
$tablolarVar = (function () use ($db): bool { try { $db->query('SELECT 1 FROM wa_dinleyici_ayar LIMIT 0'); return true; } catch (PDOException $e) { return false; } })();

if (!$tablolarVar) {
    $r = $ist(['admin' => true, 'get' => $din]);
    okb('kurulum yokken Dinleyici sekmesi "Kurulum gerekli" + şema kartı bağlantısı', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], 'Kurulum gerekli') && str_contains($r['govde'], 'migrate.php#wa-dinleyici'), (string)$r['hata']);
    wa_dinleyici_migrate($db);
}
cw_bridge_ensure_schema($db);

// Kapılar
$r = $ist(['admin' => true]);
okb('yönetici: sayfa açılır, 3 sekme, varsayılan Mesajlar', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], '<h1>WhatsApp Beyan</h1>')
    && str_contains($r['govde'], 'href="whatsapp_beyan_aktar.php?sekme=dinleyici"') && str_contains($r['govde'], 'href="whatsapp_beyan_aktar.php?sekme=ayarlar"')
    && str_contains($r['govde'], 'id="mesajlar"'), (string)$r['hata']);
okb('eklenti/eşleştirme izi yok', !preg_match('/eklenti|eşleştirme kodu|chrome_eklenti/iu', $r['govde']));
$r = $ist(['admin' => true, 'get' => $din]);
okb('yönetici Dinleyici sekmesi: durum, gruplar, kayıt + başlat düğmesi', $r['kod'] === 200 && str_contains($r['govde'], 'id="gruplar"') && str_contains($r['govde'], 'id="kayit"') && str_contains($r['govde'], 'İşlemeyi başlat'), (string)$r['hata']);
okb('tablolar telefonda kart olur (data-table tablo-kart)', substr_count($r['govde'], 'class="data-table tablo-kart"') === 2 && !str_contains($r['govde'], 'class="table"'));
okb('ilgisiz geniş izinli rol (users.admin, kayıt, rapor, HKS) KAPALI', $yasak($ist(['admin' => false, 'perms' => ['users.admin', 'records.read', 'records.write', 'reports.export', 'hks.read', 'beyan.yukleme_bildir']])));
okb('yalnız Düzenle kutusu (Gör yok) KAPALI', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.edit']])));
$r = $ist(['admin' => false, 'perms' => ['beyan.read'], 'get' => $din]);
okb('yalnız beyan okuma: Mesajlar açık, Dinleyici/Ayarlar sekmesi YOK', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], 'id="mesajlar"')
    && !str_contains($r['govde'], 'id="gruplar"') && !str_contains($r['govde'], 'sekme=ayarlar'), (string)$r['hata']);
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read']]);
okb('yalnız Dinleyici Gör: Dinleyici açılır, salt okunur (başlat/kaydet/ayarlar/mesajlar yok)', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], 'id="gruplar"')
    && !str_contains($r['govde'], 'İşlemeyi başlat') && !str_contains($r['govde'], 'sekme=ayarlar') && !str_contains($r['govde'], 'id="mesajlar"')
    && !str_contains($r['govde'], 'name="op" value="grup"') && !str_contains($r['govde'], 'href="beyanlar.php"'), (string)$r['hata']);
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read'], 'get' => $ayr]);
okb('Dinleyici Gör rolü Ayarlar\'ı isteyince Dinleyici\'ye düşer (anahtar/yapay zekâ görünmez)', $r['kod'] === 200 && !str_contains($r['govde'], 'id="yapay-zeka"') && !str_contains($r['govde'], 'id="baglanti"'));
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit']]);
okb('Gör + Düzenle: başlat düğmesi var, Ayarlar yok', $r['kod'] === 200 && str_contains($r['govde'], 'İşlemeyi başlat') && !str_contains($r['govde'], 'sekme=ayarlar'));

// POST kapıları
okb('Gör rolü başlatamaz (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read'], 'post' => ['csrf' => $csrf, 'op' => 'durum', 'durum' => 'calis']])));
okb('Düzenle rolü anahtar üretemez (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => $csrf, 'op' => 'anahtar_uret']])));
okb('Düzenle rolü kullanıcı seçemez (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => $csrf, 'op' => 'kullanici', 'kullanici_id' => '1']])));
okb('Düzenle rolü yapay zekâ ayarını değiştiremez (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit', 'beyan.read', 'beyan.create'], 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq']])));
okb('beyan okuma (Ekle yok) taslak açamaz (403)', $yasak($ist(['admin' => false, 'perms' => ['beyan.read'], 'post' => ['csrf' => $csrf, 'op' => 'approve_draft', 'bridge_message_id' => '1']])));
okb('Dinleyici rolü (beyan izni yok) taslak açamaz (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => $csrf, 'op' => 'approve_draft', 'bridge_message_id' => '1']])));
okb('CSRF olmadan POST reddedilir', ($rc = $ist(['admin' => true, 'post' => ['op' => 'durum', 'durum' => 'calis']]))['kod'] === 403 || $rc['hata'] !== null);
okb('durum hâlâ dur (reddedilen istekler yazmadı)', wa_dinleyici_ayar($db)['durum_istek'] === 'dur');

$r = $ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'anahtar_uret']]);
okb('yönetici anahtar üretir; anahtar yalnız bu yanıtta, Ayarlar sekmesinde gösterilir', $r['kod'] === 200 && preg_match('/class="wad-anahtar">[0-9a-f]{64}</', $r['govde']) === 1 && str_contains($r['govde'], 'id="yapay-zeka"'), (string)$r['hata']);
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => $csrf, 'op' => 'durum', 'durum' => 'calis']]);
okb('Düzenle rolü başlatır (Dinleyici sekmesine yönlenir + durum calis)', in_array('Location: whatsapp_beyan_aktar.php?sekme=dinleyici', $r['basliklar'], true) && wa_dinleyici_ayar($db)['durum_istek'] === 'calis', json_encode($r['basliklar']));

// Yapay zekâ ayarı (yalnız yönetici; anahtar değeri ekrana/audit'e yazılmaz)
$sahte = 'gsk_ORNEKanahtar0123456789abcdefXYZ';
$whatsappHazir = whatsapp_sema_hazir($db);
if (!$whatsappHazir) {
    $r = $ist(['admin' => true, 'get' => $ayr]);
    okb('ayar tablosu yokken Yapay zekâ kartı şema kartını gösterir', $r['kod'] === 200 && str_contains($r['govde'], 'migrate.php#whatsapp'), (string)$r['hata']);
    whatsapp_migrate($db);
}
$r = $ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_api_key' => 'kisa']]);
okb('geçersiz anahtar reddedilir (kaydedilmez)', in_array('Location: whatsapp_beyan_aktar.php?sekme=ayarlar#yapay-zeka', $r['basliklar'], true) && wa_ai_ayar_oku($db)['kaynak'] !== 'panel', json_encode($r['basliklar']));
$r = $ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'gemini', 'ai_api_key' => $sahte]]);
$ai = wa_ai_ayar_oku($db);
okb('yönetici sağlayıcı + anahtarı kaydeder', $ai['kaynak'] === 'panel' && $ai['saglayici'] === 'gemini', json_encode($ai));
$r = $ist(['admin' => true, 'get' => $ayr]);
okb('Ayarlar: anahtar tanımlı görünür, DEĞERİ sayfada yok; parola kutusu büyük harfe çevrilmez', $r['kod'] === 200 && str_contains($r['govde'], 'Anahtar tanımlı') && !str_contains($r['govde'], $sahte)
    && str_contains($r['govde'], 'type="password" id="wabAiAnahtar"') && str_contains($r['govde'], 'data-buyuk-harf="hayir"'), (string)$r['hata']);
$aud = (string)$db->query("SELECT GROUP_CONCAT(COALESCE(new_values,'') || COALESCE(old_values,''), ' ') FROM audit_log WHERE module = 'whatsapp_ai'")->fetchColumn();
okb('audit: whatsapp_ai kaydı var, anahtar değeri YOK', $aud !== '' && !str_contains($aud, $sahte) && str_contains($aud, 'anahtar_degisti'), $aud);
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_api_key' => '']]);
okb('boş anahtar = mevcut anahtar KALIR (yalnız sağlayıcı değişir)', ($ai = wa_ai_ayar_oku($db))['kaynak'] === 'panel' && $ai['saglayici'] === 'groq');
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_sil' => '1']]);
okb('"anahtarı sil" paneldeki anahtarı siler', wa_ai_ayar_oku($db)['kaynak'] !== 'panel');

// v686: yedek yapay zekâ anahtarı + resimden araç bilgisi (yalnız yönetici)
$sahteYedek = 'AIzaORNEKyedekAnahtar0123456789abcdef';
okb('Düzenle rolü resim okumayı açamaz (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => $csrf, 'op' => 'resim_ayar', 'resim_okuma' => '1']])));
okb('resim okuma varsayılan KAPALI', (int)(wa_dinleyici_ayar($db)['resim_okuma'] ?? 0) === 0);
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_api_key' => $sahte]]);
$r = $ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'resim_ayar', 'resim_okuma' => '1']]);
okb('Gemini anahtarı yokken resim okuma açılmaz (#resim\'e döner)', in_array('Location: whatsapp_beyan_aktar.php?sekme=ayarlar#resim', $r['basliklar'], true) && (int)(wa_dinleyici_ayar($db)['resim_okuma'] ?? 0) === 0, json_encode($r['basliklar']));
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_yedek_api_key' => 'kisa']]);
okb('geçersiz yedek anahtar reddedilir', !wa_ai_ayar_oku($db)['yedek_var']);
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_yedek_api_key' => $sahteYedek]]);
$ai = wa_ai_ayar_oku($db);
okb('yönetici yedek anahtarı kaydeder; yedek sağlayıcı birincilin tersi (Gemini)', $ai['yedek_var'] && $ai['yedek_kaynak'] === 'panel' && $ai['yedek_saglayici'] === 'gemini' && $ai['kaynak'] === 'panel', json_encode($ai));
$aud = (string)$db->query("SELECT GROUP_CONCAT(COALESCE(new_values,'') || COALESCE(old_values,''), ' ') FROM audit_log WHERE module = 'whatsapp_ai'")->fetchColumn();
okb('audit: yedek anahtar DEĞERİ yazılmaz, yalnız işaret', !str_contains($aud, $sahteYedek) && str_contains($aud, 'yedek_degisti'), $aud);
$r = $ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'resim_ayar', 'resim_okuma' => '1']]);
okb('Gemini yedekte tanımlıyken yönetici resim okumayı açar', in_array('Location: whatsapp_beyan_aktar.php?sekme=ayarlar#resim', $r['basliklar'], true) && (int)(wa_dinleyici_ayar($db)['resim_okuma'] ?? 0) === 1, json_encode($r['basliklar']));
$aud = (string)$db->query("SELECT COUNT(*) FROM audit_log WHERE module = 'wa_dinleyici' AND action = 'resim_okuma'")->fetchColumn();
okb('audit: resim_okuma kaydı', (int)$aud >= 1, $aud);
$r = $ist(['admin' => true, 'get' => $ayr]);
okb('Ayarlar: Yedek satırı + resim kartı (Açık, Gemini tanımlı); yedek değeri sayfada yok, kutu büyük harfe çevrilmez', $r['kod'] === 200 && str_contains($r['govde'], 'id="resim"') && str_contains($r['govde'], 'Resimden araç bilgisi')
    && str_contains($r['govde'], 'Tanımlı (birincil ya da yedek)') && str_contains($r['govde'], 'id="wabAiYedek"') && !str_contains($r['govde'], $sahteYedek)
    && preg_match('/id="wabAiYedek"[^>]*data-buyuk-harf="hayir"/', $r['govde']) === 1 && str_contains($r['govde'], 'Yedek anahtarı sil'), (string)$r['hata']);
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'get' => $ayr]);
okb('Düzenle rolü Ayarlar\'da resim düğmesi görmez', $r['kod'] !== 200 || !str_contains($r['govde'], 'name="op" value="resim_ayar"'), (string)$r['hata']);
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'resim_ayar']]);
okb('yönetici resim okumayı kapatır', (int)(wa_dinleyici_ayar($db)['resim_okuma'] ?? 0) === 0);
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_yedek_sil' => '1']]);
okb('"Yedek anahtarı sil" yedeği siler, birincil kalır', !($ai = wa_ai_ayar_oku($db))['yedek_var'] && $ai['kaynak'] === 'panel', json_encode($ai));
$ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'ai_ayar', 'ai_saglayici' => 'groq', 'ai_sil' => '1']]);

// Örnek veri (kişisel veri YOK): gruplar + mesajlar + nabız
$simdi = date('Y-m-d H:i:s');
$db->exec("DELETE FROM wa_dinleyici_gruplar");
$db->exec("DELETE FROM wa_dinleyici_mesajlar");
$gr = [['905550000001-1600000000@g.us', 'İHRACAT BEYAN GRUBU', 14, 1, ''], ['120363000000000002@g.us', 'DEPO OPERASYON', 38, 1, 'YENİ BEYAN'], ['120363000000000003@g.us', 'GENEL SOHBET', 120, 0, '']];
$st = $db->prepare('INSERT INTO wa_dinleyici_gruplar (grup_jid, grup_adi, aktif, tetik, uye_sayisi, son_gorulme, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
foreach ($gr as [$j, $a, $u, $ak, $t]) $st->execute([$j, $a, $ak, $t, $u, $simdi, $simdi, $simdi]);
$cw = $db->prepare("INSERT INTO cw_bridge_messages (user_id, chat_name, chat_type, source_message_id, sender_name, message_timestamp, raw_text, normalized_hash, text_hash, status, ai_confidence, created_at, updated_at) VALUES (1, ?, 'group', ?, ?, '', ?, ?, ?, ?, ?, ?, ?)");
$wm = $db->prepare('INSERT INTO wa_dinleyici_mesajlar (wa_mesaj_id, grup_jid, mesaj_zamani, durum, aday_puan, bridge_message_id, duzenlendi, silindi, hata, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$ornek = [
    ['ayristirildi', "YENİ BEYAN\nLTD ÖRNEK\nGÜRCİSTAN/KARAYOLU\n61-285 PARTİ\n4 PALET NAR HİCAZ\nBRÜT 3.716 NET 3.328", 'OPERASYON 1', 88, 0, 0, null],
    ['ayristirildi', "YENİ BEYAN\nPARTİ 61-290\n20 PALET KAPYA BİBER\nBRÜT 11.630", 'OPERASYON 2', 92, 1, 0, null],
    ['mukerrer', "YENİ BEYAN\nPARTİ 61-285 (TEKRAR)", 'OPERASYON 1', 85, 0, 0, null],
    ['hata', "YENİ BEYAN\nPARTİ 61-300\n6 PALET NAR", 'OPERASYON 3', null, 0, 1, 'Yapay zekâ kotası doldu; daha sonra yeniden deneyin.'],
    ['beyan_degil', "YENİ BEYAN YARIN GELECEK\nARAÇ 12 PALET", 'DEPO', 30, 0, 0, null],
];
foreach ($ornek as $i => [$d, $metin, $gon, $guv, $duz, $sil, $hata]) {
    $sid = 'false_120363000000000002@g.us_ORNEK' . $i;
    $h = hash('sha256', $sid);
    $cw->execute(['DEPO OPERASYON', $sid, $gon, $metin, $h, $h, $d === 'hata' ? 'error' : 'parsed', $guv, $simdi, $simdi]);
    $bid = (int)$db->lastInsertId();
    $wm->execute([$sid, '120363000000000002@g.us', date('Y-m-d H:i:s', time() - 600 * ($i + 1)), $d, 70, $bid, $duz, $sil, $hata, $simdi, $simdi]);
}
$wm->execute(['false_120363000000000002@g.us_SOHBET', '120363000000000002@g.us', $simdi, 'aday_degil', 0, null, 0, 0, null, $simdi, $simdi]);
$db->prepare("UPDATE wa_dinleyici_ayar SET son_nabiz = ?, istemci_durum = 'HAZIR', wa_numara = '905550000000', istemci_surum = '1.0.0', kutuphane_surum = '1.34.7', waweb_surum = '2.3000.1023204200', son_mesaj = ? WHERE id = 1")->execute([$simdi, $simdi]);

$r = $ist(['admin' => true, 'get' => $din]);
okb('örnek veriyle: 3 grup, aday listesi (aday olmayan gizli), rozetler', $r['kod'] === 200 && $r['hata'] === null && substr_count($r['govde'], 'class="btn btn-sm">Kaydet</button>') >= 3
    && str_contains($r['govde'], 'İnceleme bekliyor') && str_contains($r['govde'], 'Düzenlendi') && str_contains($r['govde'], 'Silindi')
    && str_contains($r['govde'], 'Yeniden dene') && !str_contains($r['govde'], 'ORNEK') && str_contains($r['govde'], 'Bağlı'), (string)$r['hata']);
okb('yönetici "İncele" ile Mesajlar sekmesindeki inceleme kartına gider', preg_match('/href="whatsapp_beyan_aktar\.php\?incele=\d+#inceleme"/', $r['govde']) === 1);
$r = $ist(['admin' => true, 'get' => $din + ['kayit' => 'aday_degil']]);
okb('"Beyan adayı değil" süzgeci metinsiz kaydı gösterir', $r['kod'] === 200 && str_contains($r['govde'], 'Beyan adayı değil') && substr_count($r['govde'], '<tr>') >= 2);
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'beyan.read'], 'uid' => 7]);
okb('servis kullanıcısı olmayan rol "İncele" görmez (kuyruk onun değil)', $r['kod'] === 200 && !str_contains($r['govde'], 'whatsapp_beyan_aktar.php?incele='));

$gid = (int)$db->query("SELECT id FROM wa_dinleyici_gruplar WHERE grup_adi = 'GENEL SOHBET'")->fetchColumn();
$r = $ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'grup', 'grup_id' => (string)$gid, 'aktif' => '1', 'tetik' => 'acil beyan']]);
$g = $db->query("SELECT aktif, tetik FROM wa_dinleyici_gruplar WHERE id = $gid")->fetch();
okb('grup kaydet: dinlemeye açılır, tetik BÜYÜK HARF', (int)$g['aktif'] === 1 && $g['tetik'] === 'ACİL BEYAN', json_encode($g, JSON_UNESCAPED_UNICODE));
$db->prepare('UPDATE wa_dinleyici_gruplar SET aktif = 0, tetik = ? WHERE id = ?')->execute(['', $gid]);


$r = $ist(['admin' => true, 'get' => $din]);
okb('v684: dinleyici haber verirken WhatsApp durumu olduğu gibi ("Bağlı ve dinliyor")', str_contains($r['govde'], 'Bağlı ve dinliyor') && !str_contains($r['govde'], 'dinleyici haber vermiyor'));
// v684: dinleyici 3 saattir haber vermiyor → son bildirilen "HAZIR" bayat; WhatsApp "Bilinmiyor" görünür
$db->prepare("UPDATE wa_dinleyici_ayar SET son_nabiz = ? WHERE id = 1")->execute([date('Y-m-d H:i:s', time() - 3 * 3600 - 60)]);
$r = $ist(['admin' => true, 'get' => $din]);
okb('v684: dinleyici sessizken WhatsApp "Bilinmiyor" (son bildirilen ayrıca), "Bağlı ve dinliyor" rozeti yok, gerçek süre yazılır', $r['kod'] === 200 && $r['hata'] === null
    && str_contains($r['govde'], 'Bağlantı yok') && str_contains($r['govde'], '3 saattir haber yok') && str_contains($r['govde'], '>Bilinmiyor</span>')
    && str_contains($r['govde'], 'son bildirdiği: Bağlı ve dinliyor') && !str_contains($r['govde'], 'wad-iyi">Bağlı ve dinliyor'), (string)$r['hata']);
$db->prepare("UPDATE wa_dinleyici_ayar SET son_nabiz = ? WHERE id = 1")->execute([$simdi]);
okb('v684: haber süresi metni (dakika/saat/gün)', wab_haber_yok_metni(date('Y-m-d H:i:s', 1000000 - 600), 1000000) === '10 dakikadır haber yok'
    && wab_haber_yok_metni(date('Y-m-d H:i:s', 1000000 - 7200), 1000000) === '2 saattir haber yok' && wab_haber_yok_metni(date('Y-m-d H:i:s', 1000000 - 3 * 86400), 1000000) === '3 gündür haber yok' && wab_haber_yok_metni(null) === 'haber yok');
okb('v684: önizleme boş satırları atar, satırları " · " ile dizer, uzunu keser', wab_onizleme("Yeni beyan\r\n\r\nLTD  PROGRESI\n\n\n  GÜRCİSTAN  \n") === 'Yeni beyan · LTD PROGRESI · GÜRCİSTAN'
    && mb_strlen(wab_onizleme(str_repeat("satır\n\n", 80)), 'UTF-8') <= 141 && str_ends_with(wab_onizleme(str_repeat("satır\n\n", 80)), '…') && wab_onizleme('') === '');
okb('v684: önizleme en çok 3 satır (CSS line-clamp), pre-line yok', (function () use ($ROOT): bool { $css = (string)file_get_contents($ROOT . '/assets/wa_dinleyici.css'); return (bool)preg_match('/\.wad-onizleme \{[^}]*-webkit-line-clamp: 3/', $css) && !preg_match('/\.wad-onizleme \{[^}]*pre-line/', $css); })());

// Mesajlar sekmesi (inceleme kuyruğu)
$r = $ist(['admin' => true]);
okb('Mesajlar: varsayılan süzgeç "İnceleme bekliyor", sayılar, İncele düğmesi', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], 'class="pill active" href="whatsapp_beyan_aktar.php?durum=parsed"')
    && preg_match('/İnceleme bekliyor <span class="wab-sayi">4</', $r['govde']) === 1 && str_contains($r['govde'], '>İncele</a>') && !str_contains($r['govde'], '61-300'), (string)$r['hata']);
okb('Mesajlar tablosu telefonda kart', substr_count($r['govde'], 'class="data-table tablo-kart"') === 1);
$r = $ist(['admin' => true, 'get' => ['durum' => 'error']]);
okb('Hata süzgeci hatalı mesajı gösterir', $r['kod'] === 200 && str_contains($r['govde'], '61-300') && !str_contains($r['govde'], '61-290'));
$bid = (int)$db->query("SELECT id FROM cw_bridge_messages WHERE raw_text LIKE '%61-290%'")->fetchColumn();
$r = $ist(['admin' => true, 'get' => ['incele' => (string)$bid]]);
okb('İncele: kaynak mesaj + gerçek Yeni Beyan alanları + onay düğmesi', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], 'id="inceleme"')
    && str_contains($r['govde'], 'KAPYA BİBER') && str_contains($r['govde'], 'name="f[sender_company_name]"') && str_contains($r['govde'], 'Onayla ve taslak aç'), (string)$r['hata']);
$r = $ist(['admin' => false, 'perms' => ['beyan.read'], 'uid' => 1, 'get' => ['incele' => (string)$bid]]);
okb('beyan okuma (Ekle yok): inceler ama onay düğmesi yok', $r['kod'] === 200 && str_contains($r['govde'], 'id="inceleme"') && !str_contains($r['govde'], 'Onayla ve taslak aç') && str_contains($r['govde'], 'Ekle izni gerekir'), (string)$r['hata']);
$r = $ist(['admin' => false, 'perms' => ['beyan.read'], 'uid' => 7, 'get' => ['incele' => (string)$bid]]);
okb('başka kullanıcının kuyruğundaki mesaj açılmaz', $r['kod'] === 200 && !str_contains($r['govde'], 'id="inceleme"') && !str_contains($r['govde'], 'KAPYA BİBER'));
okb('başka kullanıcının mesajıyla taslak açılamaz (403, sahiplik)', $yasak($ist(['admin' => false, 'perms' => ['beyan.read', 'beyan.create'], 'uid' => 7, 'post' => ['csrf' => $csrf, 'op' => 'approve_draft', 'bridge_message_id' => (string)$bid, 'f' => ['sender_company_name' => '']]]))
    && (int)$db->query("SELECT COUNT(*) FROM cw_bridge_messages WHERE id = $bid AND declaration_id IS NOT NULL")->fetchColumn() === 0);
$r = $ist(['admin' => false, 'perms' => ['beyan.read', 'beyan.create'], 'uid' => 1, 'post' => ['csrf' => $csrf, 'op' => 'approve_draft', 'bridge_message_id' => (string)$bid, 'f' => ['sender_company_name' => '']]]);
okb('kendi kuyruğundaki mesaj sahiplik kapısını geçer (eksik alan hatası döner, 403 değil)', $r['kod'] === 200 && str_contains($r['govde'], 'flash flash-error'), (string)$r['hata']);
$r = $ist(['admin' => true, 'post' => ['csrf' => $csrf, 'op' => 'approve_draft', 'bridge_message_id' => (string)$bid, 'f' => ['sender_company_name' => '']]]);
okb('eksik alanla onay: taslak açılmaz, hata inceleme kartında görünür', $r['kod'] === 200 && str_contains($r['govde'], 'id="inceleme"') && str_contains($r['govde'], 'flash flash-error')
    && (int)$db->query("SELECT COUNT(*) FROM cw_bridge_messages WHERE id = $bid AND declaration_id IS NOT NULL")->fetchColumn() === 0, (string)$r['hata']);

// QR görünümü
$db->prepare("UPDATE wa_dinleyici_ayar SET istemci_durum = 'QR_BEKLIYOR', qr_metin = '2@ORNEKQR0123456789abcdef,ORNEK==,ORNEK=', qr_zamani = ? WHERE id = 1")->execute([date('Y-m-d H:i:s')]);
$r = $ist(['admin' => true, 'get' => $din]);
okb('QR beklerken QR kutusu + qrcode.js + otomatik yenileme', str_contains($r['govde'], 'data-wad-qr="2@ORNEKQR') && str_contains($r['govde'], 'halkayit/qrcode.js') && str_contains($r['govde'], 'data-wad-yenile'));
$db->prepare('UPDATE wa_dinleyici_ayar SET qr_zamani = ? WHERE id = 1')->execute([date('Y-m-d H:i:s', time() - 600)]);
$r = $ist(['admin' => true, 'get' => $din]);
okb('süresi dolmuş QR gösterilmez, yerine "süresi doldu" notu', !str_contains($r['govde'], 'data-wad-qr=') && str_contains($r['govde'], 'QR kodunun süresi doldu'));

$r = cari_t_istek(['dosya' => 'whatsapp_dinleyici.php', 'admin' => true]);
okb('eski whatsapp_dinleyici.php adresi Dinleyici sekmesine yönlenir', in_array('Location: whatsapp_beyan_aktar.php?sekme=dinleyici', $r['basliklar'], true), json_encode($r['basliklar']));
if (getenv('CARI_E2E_DB')) {
    // tasarım kontrolü bağlı durumu çizsin
    $db->prepare("UPDATE wa_dinleyici_ayar SET istemci_durum = 'HAZIR', qr_metin = NULL WHERE id = 1")->execute();
}
echo "@@B-BITTI@@\n";
