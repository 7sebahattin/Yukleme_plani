<?php
// =========================================================
// scripts/_wa_dinleyici_sayfa_smoke.php — wa_dinleyici_smoke.php'nin B bölümü (ayrı süreç; doğrudan da çalışır).
// Gerçek whatsapp_dinleyici.php sayfası alt süreç harness'ıyla (scripts/_cari_istek.php): kapılar + görünüm + POST.
// CARI_E2E_DB verilirse örnek veri kalıcı kalır (tasarim_render.php için).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!defined('HKS_CRED_KEY')) define('HKS_CRED_KEY', 'test-ana-anahtar-0123456789abcdef');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');   // alt süreçler (sayfa) aynı ana anahtarı görsün
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/wa_dinleyici_core.php';

function okb(string $ad, bool $kosul, string $ek = ''): void { echo ($kosul ? 'PASS ' : 'FAIL ') . $ad . (!$kosul && $ek !== '' ? " :: $ek" : '') . "\n"; }
$ist = static fn(array $s): array => cari_t_istek($s + ['dosya' => 'whatsapp_dinleyici.php']);
$yasak = static fn(array $r): bool => $r['kod'] === 403 || str_contains((string)$r['hata'], 'forbidden');

echo "\n=== B. Sayfa (whatsapp_dinleyici.php) ===\n";
$db = $PDO_TEST;
$tablolarVar = (function () use ($db): bool { try { $db->query('SELECT 1 FROM wa_dinleyici_ayar LIMIT 0'); return true; } catch (PDOException $e) { return false; } })();

if (!$tablolarVar) {
    $r = $ist(['admin' => true]);
    okb('kurulum yokken yönetici "Kurulum gerekli" + şema kartı bağlantısı görür', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], 'Kurulum gerekli') && str_contains($r['govde'], 'migrate.php#wa-dinleyici'), (string)$r['hata']);
    wa_dinleyici_migrate($db);
}
cw_bridge_ensure_schema($db);

// Kapılar
$r = $ist(['admin' => true]);
okb('yönetici: sayfa açılır (durum, gruplar, mesajlar, kurulum)', $r['kod'] === 200 && $r['hata'] === null && str_contains($r['govde'], '<h1>WhatsApp Dinleyici</h1>')
    && str_contains($r['govde'], 'id="gruplar"') && str_contains($r['govde'], 'id="mesajlar"') && str_contains($r['govde'], 'Kurulum (yalnız yönetici)'), (string)$r['hata']);
okb('yönetici: başlat düğmesi (dinleyici durdurulmuş başlar)', str_contains($r['govde'], 'Dinleyiciyi başlat'));
okb('tablolar telefonda kart olur (data-table tablo-kart)', substr_count($r['govde'], 'class="data-table tablo-kart"') === 2 && !str_contains($r['govde'], 'class="table"'));
okb('ilgisiz geniş izinli rol (users.admin, beyan, kayıt, rapor) KAPALI', $yasak($ist(['admin' => false, 'perms' => ['users.admin', 'beyan.read', 'beyan.create', 'records.read', 'records.write', 'reports.export', 'hks.read']])));
okb('yalnız Düzenle kutusu (Gör yok) KAPALI', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.edit']])));
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read']]);
okb('yalnız Gör kutulu rol: açık, salt okunur (başlat/kaydet/kurulum yok)', $r['kod'] === 200 && $r['hata'] === null && !str_contains($r['govde'], 'Dinleyiciyi başlat')
    && !str_contains($r['govde'], 'Kurulum (yalnız yönetici)') && !str_contains($r['govde'], 'name="op" value="grup"'), (string)$r['hata']);
okb('Gör rolü beyan izni yoksa "WhatsApp Veri Çek" bağlantısı çizilmez', !str_contains($r['govde'], 'class="btn" href="whatsapp_beyan_aktar.php"'));
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit']]);
okb('Gör + Düzenle: başlat düğmesi var, kurulum (anahtar) yok', $r['kod'] === 200 && str_contains($r['govde'], 'Dinleyiciyi başlat') && !str_contains($r['govde'], 'Kurulum (yalnız yönetici)'));

// POST kapıları
okb('Gör rolü başlatamaz (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read'], 'post' => ['csrf' => 'test-csrf-belirteci', 'op' => 'durum', 'durum' => 'calis']])));
okb('Düzenle rolü anahtar üretemez (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => 'test-csrf-belirteci', 'op' => 'anahtar_uret']])));
okb('Düzenle rolü kullanıcı seçemez (403)', $yasak($ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => 'test-csrf-belirteci', 'op' => 'kullanici', 'kullanici_id' => '1']])));
okb('CSRF olmadan POST reddedilir', ($rc = $ist(['admin' => true, 'post' => ['op' => 'durum', 'durum' => 'calis']]))['kod'] === 403 || $rc['hata'] !== null);
okb('durum hâlâ dur (reddedilen istekler yazmadı)', wa_dinleyici_ayar($db)['durum_istek'] === 'dur');

$r = $ist(['admin' => true, 'post' => ['csrf' => 'test-csrf-belirteci', 'op' => 'anahtar_uret']]);
okb('yönetici anahtar üretir; anahtar yalnız bu yanıtta gösterilir', $r['kod'] === 200 && preg_match('/class="wad-anahtar">[0-9a-f]{64}</', $r['govde']) === 1, (string)$r['hata']);
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read', 'wa_dinleyici.edit'], 'post' => ['csrf' => 'test-csrf-belirteci', 'op' => 'durum', 'durum' => 'calis']]);
okb('Düzenle rolü başlatır (yönlendirme + durum calis)', in_array('Location: whatsapp_dinleyici.php', $r['basliklar'], true) && wa_dinleyici_ayar($db)['durum_istek'] === 'calis', json_encode($r['basliklar']));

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

$r = $ist(['admin' => true]);
okb('örnek veriyle: 3 grup, aday listesi (aday olmayan gizli), rozetler', $r['kod'] === 200 && $r['hata'] === null && substr_count($r['govde'], 'class="btn btn-sm">Kaydet</button>') >= 3
    && str_contains($r['govde'], 'İnceleme bekliyor') && str_contains($r['govde'], 'Düzenlendi') && str_contains($r['govde'], 'Silindi')
    && str_contains($r['govde'], 'Yeniden dene') && !str_contains($r['govde'], 'ORNEK') && str_contains($r['govde'], 'Bağlı'), (string)$r['hata']);
okb('yönetici "İncele" ile WhatsApp Veri Çek inceleme ekranına gider', preg_match('/href="whatsapp_beyan_aktar\.php\?incele=\d+"/', $r['govde']) === 1);
$r = $ist(['admin' => true, 'get' => ['durum' => 'aday_degil']]);
okb('"Beyan adayı değil" süzgeci metinsiz kaydı gösterir', $r['kod'] === 200 && str_contains($r['govde'], 'Beyan adayı değil') && substr_count($r['govde'], '<tr>') >= 2);
$r = $ist(['admin' => false, 'perms' => ['wa_dinleyici.read'], 'uid' => 7]);
okb('servis kullanıcısı olmayan Gör rolü "İncele" görmez (inceleme ekranı açmazdı)', $r['kod'] === 200 && !str_contains($r['govde'], 'whatsapp_beyan_aktar.php?incele='));

$gid = (int)$db->query("SELECT id FROM wa_dinleyici_gruplar WHERE grup_adi = 'GENEL SOHBET'")->fetchColumn();
$r = $ist(['admin' => true, 'post' => ['csrf' => 'test-csrf-belirteci', 'op' => 'grup', 'grup_id' => (string)$gid, 'aktif' => '1', 'tetik' => 'acil beyan']]);
$g = $db->query("SELECT aktif, tetik FROM wa_dinleyici_gruplar WHERE id = $gid")->fetch();
okb('grup kaydet: dinlemeye açılır, tetik BÜYÜK HARF', (int)$g['aktif'] === 1 && $g['tetik'] === 'ACİL BEYAN', json_encode($g, JSON_UNESCAPED_UNICODE));
$db->prepare('UPDATE wa_dinleyici_gruplar SET aktif = 0, tetik = ? WHERE id = ?')->execute(['', $gid]);

// QR görünümü
$db->prepare("UPDATE wa_dinleyici_ayar SET istemci_durum = 'QR_BEKLIYOR', qr_metin = '2@ORNEKQR0123456789abcdef,ORNEK==,ORNEK=', qr_zamani = ? WHERE id = 1")->execute([date('Y-m-d H:i:s')]);
$r = $ist(['admin' => true]);
okb('QR beklerken QR kutusu + qrcode.js + otomatik yenileme', str_contains($r['govde'], 'data-wad-qr="2@ORNEKQR') && str_contains($r['govde'], 'halkayit/qrcode.js') && str_contains($r['govde'], 'data-wad-yenile'));
$db->prepare('UPDATE wa_dinleyici_ayar SET qr_zamani = ? WHERE id = 1')->execute([date('Y-m-d H:i:s', time() - 600)]);
$r = $ist(['admin' => true]);
okb('süresi dolmuş QR gösterilmez, yerine "süresi doldu" notu', !str_contains($r['govde'], 'data-wad-qr=') && str_contains($r['govde'], 'QR kodunun süresi doldu'));
if (getenv('CARI_E2E_DB')) {
    // tasarım kontrolü bağlı durumu çizsin
    $db->prepare("UPDATE wa_dinleyici_ayar SET istemci_durum = 'HAZIR', qr_metin = NULL WHERE id = 1")->execute();
}
echo "@@B-BITTI@@\n";
