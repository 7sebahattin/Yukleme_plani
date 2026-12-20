<?php
// =========================================================
// scripts/wa_dinleyici_smoke.php — WhatsApp Otomatik Dinleyici (v677, Faz 1) site tarafı testi. Ağsız, canlı DB YOK.
//   A) Çekirdek + imzalı uç (bellek içi SQLite, gerçek cw_bridge_process_message + sahte AI):
//      şema/idempotent · anahtar · imza/zaman/yeniden oynatma · nabız/QR · gruplar · durdurulmuşken/kapalı grupta HİÇ kayıt yok ·
//      aday değilse METİNSİZ kayıt · aday → inceleme bekliyor (beyan TASLAĞI AÇILMAZ) · mükerrer · AI hatası + yeniden deneme sınırı ·
//      tetik sözcüğü · düzenleme/silme işareti · kullanıcısız hata · saklama süresi · kişisel sohbet reddi.
//   B) Gerçek sayfa (whatsapp_beyan_aktar.php = WhatsApp Beyan, v683; alt süreç harness'ı): yönetici açık · ilgisiz izinli rol kapalı · yalnız yeni kutulu rol açık ·
//      read/edit/yönet ayrımı · POST kapıları · kurulumsuz durum.
//   C) Statik: tohum/türetme yok, taslak/HKS çağrısı yok, menü kapısı = sayfa kapısı.
// Kullanım: php scripts/wa_dinleyici_smoke.php   (CARI_E2E_DB=/tmp/x.sqlite ile B bölümü verisi kalıcı olur → tasarim_render)
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

$gecen = 0; $kalan = 0;
function ok(string $ad, bool $kosul, string $ek = ''): void
{
    global $gecen, $kalan;
    if ($kosul) { $gecen++; echo "PASS $ad\n"; } else { $kalan++; echo "FAIL $ad" . ($ek !== '' ? " :: $ek" : '') . "\n"; }
}

$ROOT_WA = dirname(__DIR__);

// ── B bölümü önce ve AYRI süreçte çalışır (harness kendi db()/can() taklitlerini yükler; A ile çakışmasın) ──
if (($argv[1] ?? '') !== '--sadece-a') {
    $cikti = (string)shell_exec('php ' . escapeshellarg(__DIR__ . '/_wa_dinleyici_sayfa_smoke.php') . ' 2>&1');
    echo $cikti;
    $gecen += preg_match_all('/^PASS /m', $cikti);
    $kalan += preg_match_all('/^FAIL /m', $cikti);
    if (!preg_match('/^@@B-BITTI@@/m', $cikti)) { $kalan++; echo "FAIL B bölümü tamamlanmadı (alt süreç çöktü)\n"; }
}

echo "\n=== A. Çekirdek + imzalı uç ===\n";
define('HKS_CRED_KEY', 'test-ana-anahtar-0123456789abcdef');
require_once __DIR__ . '/_chrome_whatsapp_bridge_boot.php';
require_once $ROOT_WA . '/config/wa_dinleyici_core.php';
/** @var PDO $pdo */

cw_bridge_ensure_schema($pdo);
$pdo->exec("INSERT INTO users VALUES (5, 'servis', 's@example.test', 'Servis Kullanıcı', 1)");

// Sahte AI: çağrı sayar; $AI_MOD = 'beyan' | 'degil' | 'kota'
$AI_SAYAC = 0; $AI_MOD = 'beyan';
$ai = new AIParserService('groq', 'test-key', 'openai/gpt-oss-120b', static function () use (&$AI_SAYAC, &$AI_MOD): array {
    $AI_SAYAC++;
    if ($AI_MOD === 'kota') return ['status' => 429, 'body' => '{"error":{"message":"rate limit"}}'];
    $p = kalem_payload(['party_no' => '61-285'], $GLOBALS['ornekKalemler']);
    if ($AI_MOD === 'degil') { $p['is_beyan'] = false; $p['confidence'] = 20; }
    return ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['content' => json_encode($p, JSON_UNESCAPED_UNICODE)]]]])];
});

// 1. Şema
ok('kurulum öncesi hazır değil', !wa_dinleyici_hazir($pdo));
$r1 = wa_dinleyici_migrate($pdo);
ok('migrate: 3 tablo + durum satırı oluşturulur', count(array_filter($r1, fn($x) => $x['durum'] === 'olusturuldu')) === 4, json_encode($r1, JSON_UNESCAPED_UNICODE));
ok('migrate sonrası hazır; dinleyici DURDURULMUŞ başlar', wa_dinleyici_hazir($pdo) && wa_dinleyici_ayar($pdo)['durum_istek'] === 'dur');
$r2 = wa_dinleyici_migrate($pdo);
ok('migrate idempotent (ikinci çalıştırmada hiçbir şey oluşturulmaz)', count(array_filter($r2, fn($x) => $x['durum'] === 'olusturuldu')) === 0);
ok('istek: anahtar yokken 503 anahtar_yok', wa_dinleyici_istek($pdo, [], '{}')['yanit']['hata'] === 'anahtar_yok');

// 2. Anahtar
ok('anahtar kaynağı: üretilmedi', wa_dinleyici_anahtar_kaynak($pdo) === 'uretilmedi');
$ANAHTAR = wa_dinleyici_anahtar_uret($pdo, 5);
ok('anahtar üretilir (64 hex), DB\'de yalnız tuz', preg_match('/^[0-9a-f]{64}$/', $ANAHTAR) === 1
    && !str_contains((string)json_encode(wa_dinleyici_ayar($pdo)), $ANAHTAR));
ok('ilk anahtarda mesajların düşeceği kullanıcı = üreten yönetici', (int)wa_dinleyici_ayar($pdo)['kullanici_id'] === 5);
ok('anahtar üretimi audit\'e yazılır', in_array('anahtar_uret', array_column($GLOBALS['_test_audit_events'], 'action'), true));

$SAYAC = 1000;
function wa_ist(array $veri, ?int $sayac = null, ?int $zaman = null, ?string $anahtar = null): array
{
    global $pdo, $SAYAC, $ANAHTAR, $ai;
    $sayac ??= ++$SAYAC;
    $zaman ??= time();
    $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    return wa_dinleyici_istek($pdo, [
        'x-wa-zaman' => (string)$zaman, 'x-wa-sayac' => (string)$sayac,
        'x-wa-imza' => wa_dinleyici_imza($anahtar ?? $ANAHTAR, $zaman, $sayac, $govde),
    ], $govde, time(), '10.0.0.1', $ai);
}

// 3. İmza
ok('imza başlıkları yoksa 401', wa_dinleyici_istek($pdo, [], '{"islem":"nabiz"}')['kod'] === 401);
ok('yanlış anahtarla 401', wa_ist(['islem' => 'nabiz'], null, null, str_repeat('a', 64))['kod'] === 401);
ok('zaman penceresi dışı 401 (zaman)', wa_ist(['islem' => 'nabiz'], null, time() - 3600)['yanit']['hata'] === 'zaman');
$n = wa_ist(['islem' => 'nabiz', 'durum' => 'BASLIYOR', 'surum' => '1.0.0', 'kutuphane' => '1.34.7']);
ok('geçerli nabız 200: komut dur, grup yok', $n['kod'] === 200 && $n['yanit']['komut'] === 'dur' && $n['yanit']['gruplar'] === [] && $n['yanit']['telafi_saat'] === 24);
ok('aynı sayaçla yeniden oynatma 409', wa_ist(['islem' => 'nabiz'], $SAYAC)['kod'] === 409);
ok('bilinmeyen işlem 400', wa_ist(['islem' => 'yok'])['kod'] === 400);
ok('nabız sürüm ve IP\'yi yazar', wa_dinleyici_ayar($pdo)['kutuphane_surum'] === '1.34.7' && wa_dinleyici_ayar($pdo)['son_ip'] === '10.0.0.1');

// 4. QR
wa_ist(['islem' => 'nabiz', 'durum' => 'QR_BEKLIYOR', 'qr' => '2@abcDEF+/=,xyz']);
$ay = wa_dinleyici_ayar($pdo);
ok('QR_BEKLIYOR iken QR saklanır ve gösterilir', wa_dinleyici_qr($ay) === '2@abcDEF+/=,xyz');
ok('QR süresi geçince gösterilmez', wa_dinleyici_qr($ay, time() + WA_DINLEYICI_QR_TTL_SN + 5) === '');
wa_ist(['islem' => 'nabiz', 'durum' => 'HAZIR', 'qr' => 'sizinti', 'numara' => '905550000000']);
$ay = wa_dinleyici_ayar($pdo);
ok('HAZIR olunca QR silinir, numara yazılır', $ay['qr_metin'] === null && wa_dinleyici_qr($ay) === '' && $ay['wa_numara'] === '905550000000');
wa_ist(['islem' => 'nabiz', 'durum' => 'BILINMEYEN', 'numara' => 'abc']);
ok('bilinmeyen durum → HATA, bozuk numara yazılmaz', wa_dinleyici_ayar($pdo)['istemci_durum'] === 'HATA' && wa_dinleyici_ayar($pdo)['wa_numara'] === null);
ok('bağlantı: canlı / kopuk', wa_dinleyici_baglanti(wa_dinleyici_ayar($pdo)) === 'canli' && wa_dinleyici_baglanti(wa_dinleyici_ayar($pdo), time() + WA_DINLEYICI_KOPUK_SN + 1) === 'kopuk' && wa_dinleyici_baglanti([]) === 'yok');

// 5. Gruplar
$G1 = '905550000001-1600000000@g.us'; $G2 = '120363000000000001@g.us';
$g = wa_ist(['islem' => 'gruplar', 'gruplar' => [
    ['jid' => $G1, 'ad' => 'BEYAN GRUBU', 'uye' => 12],
    ['jid' => $G2, 'ad' => 'SOHBET', 'uye' => 40],
    ['jid' => '905551112233@c.us', 'ad' => 'KİŞİSEL'],
    ['jid' => 'bozuk', 'ad' => 'X'],
]]);
ok('gruplar: yalnız @g.us kaydedilir, yeni grup KAPALI', $g['kod'] === 200 && $g['yanit']['kaydedilen'] === 2 && $g['yanit']['gruplar'] === []
    && (int)$pdo->query('SELECT COUNT(*) FROM wa_dinleyici_gruplar')->fetchColumn() === 2);
$g1id = (int)$pdo->query("SELECT id FROM wa_dinleyici_gruplar WHERE grup_jid = '$G1'")->fetchColumn();
wa_dinleyici_grup_ayarla($pdo, $g1id, true, 'yeni beyan', 5);
ok('grup açılır; tetik TÜRKÇE BÜYÜK HARF saklanır', (string)$pdo->query("SELECT tetik FROM wa_dinleyici_gruplar WHERE id = $g1id")->fetchColumn() === 'YENİ BEYAN');
wa_dinleyici_grup_ayarla($pdo, $g1id, true, '', 5);
wa_ist(['islem' => 'gruplar', 'gruplar' => [['jid' => $G1, 'ad' => 'BEYAN GRUBU 2', 'uye' => 13]]]);
ok('grup yeniden bildirilince ad güncellenir, açık kalır', (string)$pdo->query("SELECT grup_adi || '|' || aktif FROM wa_dinleyici_gruplar WHERE id = $g1id")->fetchColumn() === 'BEYAN GRUBU 2|1');
ok('nabız yanıtı aktif grubu döner', wa_ist(['islem' => 'nabiz', 'durum' => 'HAZIR'])['yanit']['gruplar'] === [$G1]);

// 6. Mesajlar
$beyanMetni = $GLOBALS['ornekMesaj'];
$mesaj = fn(string $id, string $metin, string $jid = '') => ['islem' => 'mesaj', 'mesaj' => [
    'id' => $id, 'grup_jid' => $jid ?: $G1, 'grup_adi' => 'BEYAN GRUBU 2', 'gonderen' => 'OPERASYON', 'zaman' => time() - 60, 'metin' => $metin,
]];
$cwSay = fn() => (int)$pdo->query('SELECT COUNT(*) FROM cw_bridge_messages')->fetchColumn();
$waSay = fn() => (int)$pdo->query('SELECT COUNT(*) FROM wa_dinleyici_mesajlar')->fetchColumn();
$beyanSay = fn() => (int)$pdo->query('SELECT COUNT(*) FROM customs_declarations')->fetchColumn();

$d = wa_ist($mesaj('false_' . $G1 . '_AAA111', $beyanMetni));
ok('dinleyici DURDURULMUŞKEN mesaj işlenmez ve HİÇ saklanmaz', $d['yanit']['durum'] === 'durduruldu' && $waSay() === 0 && $AI_SAYAC === 0);
wa_dinleyici_durum_ayarla($pdo, 'calis', 5);
ok('başlat: durum_istek calis + audit', wa_dinleyici_ayar($pdo)['durum_istek'] === 'calis' && in_array('durum', array_column($GLOBALS['_test_audit_events'], 'action'), true));
ok('nabız yanıtı komut calis', wa_ist(['islem' => 'nabiz', 'durum' => 'HAZIR'])['yanit']['komut'] === 'calis');

$d = wa_ist($mesaj('false_' . $G2 . '_BBB222', $beyanMetni, $G2));
ok('kapalı gruptaki mesaj işlenmez ve HİÇ saklanmaz', $d['yanit']['durum'] === 'grup_kapali' && $waSay() === 0 && $AI_SAYAC === 0);
ok('kişisel sohbet (@c.us) 422 ile reddedilir', wa_ist($mesaj('false_905551112233@c.us_CCC', $beyanMetni, '905551112233@c.us'))['kod'] === 422 && $waSay() === 0);

$d = wa_ist($mesaj('false_' . $G1 . '_SOHBET1', 'Günaydın, araç kaçta çıkıyor?'));
ok('aday olmayan mesaj: AI\'a gitmez, METİNSİZ kayıt', $d['yanit']['durum'] === 'aday_degil' && $AI_SAYAC === 0 && $cwSay() === 0 && $waSay() === 1);
$kolonlar = array_column($pdo->query('PRAGMA table_info(wa_dinleyici_mesajlar)')->fetchAll(), 'name');
ok('mesaj kayıt tablosunda metin/gönderen kolonu YOK (KVKK)', !array_intersect($kolonlar, ['metin', 'raw_text', 'gonderen', 'sender_name']));

$beyanOnce = $beyanSay();
$d = wa_ist($mesaj('false_' . $G1 . '_BEYAN1', $beyanMetni));
$bid = (int)($d['yanit']['bridge_message_id'] ?? 0);
$cw = $pdo->query("SELECT * FROM cw_bridge_messages WHERE id = $bid")->fetch();
ok('beyan adayı: ayrıştırılır → "inceleme bekliyor"', $d['yanit']['durum'] === 'ayristirildi' && $AI_SAYAC === 1 && $cw && $cw['status'] === 'parsed');
ok('kayıt servis kullanıcısına, grup sohbeti olarak düşer', $cw && (int)$cw['user_id'] === 5 && $cw['chat_type'] === 'group' && $cw['source_message_id'] === 'false_' . $G1 . '_BEYAN1' && $cw['chat_name'] === 'BEYAN GRUBU 2');
ok('FAZ 1: beyan TASLAĞI AÇILMAZ', $beyanSay() === $beyanOnce && $cw['declaration_id'] === null);
$d = wa_ist($mesaj('false_' . $G1 . '_BEYAN1', $beyanMetni));
ok('aynı mesaj ikinci kez gelirse "zaten" (AI yeniden çağrılmaz)', $d['yanit']['durum'] === 'zaten' && $d['yanit']['kayit_durum'] === 'ayristirildi' && $AI_SAYAC === 1);
$d = wa_ist($mesaj('false_' . $G1 . '_BEYAN2', $beyanMetni));
ok('aynı metin başka kimlikle: mükerrer (eklentinin aktardığıyla da çakışır)', $d['yanit']['durum'] === 'mukerrer' && (int)$d['yanit']['bridge_message_id'] === $bid && $AI_SAYAC === 1);

$AI_MOD = 'degil';
$d = wa_ist($mesaj('false_' . $G1 . '_DEGIL1', "Yeni beyan\nyarın konuşalım\n12 palet sonra"));
ok('AI "beyan değil" derse durum beyan_degil', $d['yanit']['durum'] === 'beyan_degil');

$AI_MOD = 'kota';
$hataMetin = "Yeni beyan\nPARTİ 77-001\n10 PALET NAR\nBRÜT 5000\nNET 4500";
$d = wa_ist($mesaj('false_' . $G1 . '_KOTA1', $hataMetin));
$k = $pdo->query("SELECT * FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = 'false_{$G1}_KOTA1'")->fetch();
ok('AI hatası: durum hata, deneme 1, açıklama yazılır', $d['yanit']['durum'] === 'hata' && (int)$k['deneme'] === 1 && (string)$k['hata'] !== '');
$AI_MOD = 'beyan';
$d = wa_ist($mesaj('false_' . $G1 . '_KOTA1', $hataMetin));
ok('hatalı mesaj yeniden gelince yeniden ayrıştırılır', $d['yanit']['durum'] === 'ayristirildi');
$AI_MOD = 'kota';
$d1 = wa_ist($mesaj('false_' . $G1 . '_KOTA2', $hataMetin . "\nEK"));
wa_ist($mesaj('false_' . $G1 . '_KOTA2', $hataMetin . "\nEK"));
wa_ist($mesaj('false_' . $G1 . '_KOTA2', $hataMetin . "\nEK"));
$sayacOnce = $AI_SAYAC;
$d4 = wa_ist($mesaj('false_' . $G1 . '_KOTA2', $hataMetin . "\nEK"));
ok('deneme sınırı (3) dolunca yeniden denenmez', $d4['yanit']['durum'] === 'zaten' && $AI_SAYAC === $sayacOnce);
$AI_MOD = 'beyan';
$kid = (int)$pdo->query("SELECT id FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = 'false_{$G1}_KOTA2'")->fetchColumn();
$yd = wa_dinleyici_yeniden_dene($pdo, $kid, 5, $ai);
ok('panelden "Yeniden dene" sınırı sıfırlar ve ayrıştırır (+ audit)', $yd['durum'] === 'ayristirildi' && in_array('yeniden_dene', array_column($GLOBALS['_test_audit_events'], 'action'), true));
try { wa_dinleyici_yeniden_dene($pdo, $kid, 5, $ai); ok('hatasız kayıt yeniden denenemez', false); } catch (InvalidArgumentException $e) { ok('hatasız kayıt yeniden denenemez', true); }

// 7. Tetik
wa_dinleyici_grup_ayarla($pdo, $g1id, true, 'ACİL BEYAN', 5);
$d = wa_ist($mesaj('false_' . $G1 . '_TETIK1', $beyanMetni . "\nFARKLI"));
ok('tetik doluyken tetiksiz beyan metni aday sayılmaz', $d['yanit']['durum'] === 'aday_degil');
$d = wa_ist($mesaj('false_' . $G1 . '_TETIK2', "acil beyan\nPARTİ 88-002\n4 PALET BİBER"));
ok('tetik harf duyarsız eşleşir (acil beyan = ACİL BEYAN)', $d['yanit']['durum'] === 'ayristirildi');
wa_dinleyici_grup_ayarla($pdo, $g1id, true, '', 5);

// 8. Düzenleme / silme
$sayacOnce = $AI_SAYAC;
$d = wa_ist(['islem' => 'duzenleme', 'mesaj' => $mesaj('false_' . $G1 . '_BEYAN1', $beyanMetni . "\nDÜZELTME")['mesaj']]);
ok('işlenmiş mesaj düzenlenince yalnız işaretlenir (AI yok, taslağa dokunulmaz)', $d['yanit']['durum'] === 'isaretlendi' && $AI_SAYAC === $sayacOnce
    && (int)$pdo->query("SELECT duzenlendi FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = 'false_{$G1}_BEYAN1'")->fetchColumn() === 1);
$d = wa_ist(['islem' => 'duzenleme', 'mesaj' => $mesaj('false_' . $G1 . '_SOHBET1', "Yeni beyan\nPARTİ 99-003\n6 PALET NAR\nBRÜT 3000")['mesaj']]);
ok('aday olmayan mesaj beyana düzenlenirse işlenir', $d['yanit']['durum'] === 'ayristirildi');
$d = wa_ist(['islem' => 'silme', 'id' => 'false_' . $G1 . '_BEYAN1']);
ok('silinen mesaj işaretlenir (kayıt silinmez)', $d['yanit']['durum'] === 'isaretlendi'
    && (int)$pdo->query("SELECT silindi FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = 'false_{$G1}_BEYAN1'")->fetchColumn() === 1);
ok('bilinmeyen mesaj silme: yok', wa_ist(['islem' => 'silme', 'id' => 'false_yok_123456'])['yanit']['durum'] === 'yok');
ok('bozuk kimlikle silme 422', wa_ist(['islem' => 'silme', 'id' => 'x'])['kod'] === 422);

// 9. Kullanıcısız
$pdo->exec('UPDATE wa_dinleyici_ayar SET kullanici_id = NULL WHERE id = 1');
$sayacOnce = $AI_SAYAC;
$d = wa_ist($mesaj('false_' . $G1 . '_KULLANICISIZ', "Yeni beyan\nPARTİ 11-111\n2 PALET NAR\nBRÜT 900"));
ok('kullanıcı seçilmemişken beyan adayı 503 bekle (kuyrukta kalsın), AI çağrılmaz, kayıt AÇILMAZ', $d['kod'] === 503 && $d['yanit']['hata'] === 'bekle' && $AI_SAYAC === $sayacOnce
    && !$pdo->query("SELECT COUNT(*) FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = 'false_{$G1}_KULLANICISIZ'")->fetchColumn());
try { wa_dinleyici_kullanici_ayarla($pdo, 2, 5); ok('pasif kullanıcı seçilemez', false); } catch (InvalidArgumentException $e) { ok('pasif kullanıcı seçilemez', true); }
wa_dinleyici_kullanici_ayarla($pdo, 5, 5);
ok('aktif kullanıcı seçilir', (int)wa_dinleyici_ayar($pdo)['kullanici_id'] === 5);
$d = wa_ist($mesaj('false_' . $G1 . '_KULLANICISIZ', "Yeni beyan\nPARTİ 11-111\n2 PALET NAR\nBRÜT 900"));
ok('kullanıcı seçilince aynı mesaj yeniden gelir ve işlenir', $d['kod'] === 200 && $d['yanit']['durum'] === 'ayristirildi');

// 9b. Takılı 'isleniyor' (istek ayrıştırma ortasında öldü)
$pdo->prepare("INSERT INTO wa_dinleyici_mesajlar (wa_mesaj_id, grup_jid, mesaj_zamani, durum, aday_puan, created_at, updated_at) VALUES (?, ?, ?, 'isleniyor', 70, ?, ?)")
    ->execute(['false_' . $G1 . '_TAKILI', $G1, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$takiliMetin = "Yeni beyan\nPARTİ 22-222\n3 PALET NAR\nBRÜT 1500";
ok('yeni "isleniyor" kaydı ikinci istekte beklenir (zaten)', wa_ist($mesaj('false_' . $G1 . '_TAKILI', $takiliMetin))['yanit']['durum'] === 'zaten');
$pdo->prepare("UPDATE wa_dinleyici_mesajlar SET updated_at = ? WHERE wa_mesaj_id = ?")->execute([date('Y-m-d H:i:s', time() - 600), 'false_' . $G1 . '_TAKILI']);
ok('5 dakikadan uzun "isleniyor" kalan kayıt yeniden işlenir', wa_ist($mesaj('false_' . $G1 . '_TAKILI', $takiliMetin))['yanit']['durum'] === 'ayristirildi');

// 10. Hata bildirimi, saklama süresi, sayılar, liste
wa_ist(['islem' => 'hata', 'mesaj' => "Bağlantı koptu\x01"]);
ok('dinleyici hatası yazılır (kontrol karakteri temizlenir)', wa_dinleyici_ayar($pdo)['son_hata'] === 'Bağlantı koptu');
$pdo->exec("INSERT INTO wa_dinleyici_mesajlar (wa_mesaj_id, grup_jid, durum, created_at, updated_at) VALUES ('false_eski_aday_degil', '$G1', 'aday_degil', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
$pdo->exec("INSERT INTO wa_dinleyici_mesajlar (wa_mesaj_id, grup_jid, durum, created_at, updated_at) VALUES ('false_eski_ayristirildi', '$G1', 'ayristirildi', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
wa_ist(['islem' => 'nabiz', 'durum' => 'HAZIR']);
ok('nabızda süresi geçen "aday değil" kayıtları silinir, diğerleri kalır',
    (int)$pdo->query("SELECT COUNT(*) FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = 'false_eski_aday_degil'")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM wa_dinleyici_mesajlar WHERE wa_mesaj_id = 'false_eski_ayristirildi'")->fetchColumn() === 1);
$say = wa_dinleyici_sayilar($pdo);
ok('son 24 saat sayıları', ($say['ayristirildi'] ?? 0) >= 4 && ($say['mukerrer'] ?? 0) === 1 && ($say['beyan_degil'] ?? 0) === 1);
$liste = wa_dinleyici_mesajlar($pdo);
ok('varsayılan liste aday olmayanları göstermez; önizleme ve grup adı gelir',
    !in_array('aday_degil', array_column($liste, 'durum'), true) && (string)($liste[0]['grup_adi'] ?? '') === 'BEYAN GRUBU 2'
    && count(array_filter($liste, fn($x) => (string)$x['onizleme'] !== '')) >= 3);
ok('durum süzgeci çalışır', array_unique(array_column(wa_dinleyici_mesajlar($pdo, 'mukerrer'), 'durum')) === ['mukerrer']);
ok('durdur: yeni mesaj yine saklanmaz', (function () use ($pdo, $mesaj, $waSay, $beyanMetni, $G1): bool {
    wa_dinleyici_durum_ayarla($pdo, 'dur', 5);
    $once = $waSay();
    $d = wa_ist($mesaj('false_' . $G1 . '_DUR2', $beyanMetni . "\nYENİ"));
    wa_dinleyici_durum_ayarla($pdo, 'calis', 5);
    return $d['yanit']['durum'] === 'durduruldu' && $waSay() === $once;
})());

// 11. Aday puanı (eklentideki scoreBeyanCandidate aynası)
ok('aday: kısa sohbet değil', !wa_dinleyici_aday_puan('Tamam abi')['aday']);
ok('aday: "Yeni beyan" + alan', wa_dinleyici_aday_puan("Yeni beyan\n4 palet nar")['aday']);
ok('aday: "beyan" sözcüğü olmadan 3+ alan sinyali', wa_dinleyici_aday_puan("PARTİ 12-345\n20 PALET BİBER\nBRÜT 11630\nNET 9960\nALICI LTD")['aday']);
ok('aday: Türkçe harfli sınır (BÜRÜT / ŞOFÖR) tanınır', wa_dinleyici_aday_puan("BÜRÜT 1000\nŞOFÖR ALİ\nPLAKA 34AB123\nKASA 200")['aday']);
ok('aday: Türkçe klavyesiz büyük harf ("YENI BEYAN", "PARTI") tanınır', wa_dinleyici_aday_puan("YENI BEYAN\nPARTI 61-285\n4 PALET NAR")['aday']);
ok('tetik: "ACİL BEYAN" ↔ "ACIL BEYAN" / "acil beyan" eşleşir', wa_dinleyici_aday_mi("ACIL BEYAN\n4 palet", 'ACİL BEYAN')['aday'] && wa_dinleyici_aday_mi("acil beyan", 'ACİL BEYAN')['aday']);
ok('aday: "netice" net sayılmaz (sözcük sınırı)', wa_dinleyici_aday_puan("netice palet kasa")['puan'] === wa_dinleyici_aday_puan("palet kasa")['puan']);

// ── C. Statik ──
echo "\n=== C. Statik ===\n";
$core = (string)file_get_contents($ROOT_WA . '/config/wa_dinleyici_core.php');
$uc = (string)file_get_contents($ROOT_WA . '/api_whatsapp_dinleyici.php');
$sayfa = (string)file_get_contents($ROOT_WA . '/whatsapp_beyan_aktar.php') . (string)file_get_contents($ROOT_WA . '/config/whatsapp_beyan_ui.php');
$yonlendir = (string)file_get_contents($ROOT_WA . '/whatsapp_dinleyici.php');
$helpers = (string)file_get_contents($ROOT_WA . '/config/helpers.php');
$matris = (string)file_get_contents($ROOT_WA . '/config/role_permission_matrix.php');
ok('Faz 1: çekirdek/uç beyan taslağı AÇMAZ (cw_bridge_create_beyan_draft yok)', !preg_match('/cw_bridge_create_beyan_draft\s*\(/', $core . $uc));
ok('taslak yalnız sayfada, insan onayıyla ve Beyan Ekle izniyle açılır', substr_count($sayfa, 'cw_bridge_create_beyan_draft(') === 1 && str_contains($sayfa, "'approve_draft' => \$mesajCan && \$taslakCan"));
ok('Faz 1: HKS bildirimi yok', !preg_match('/\b(hks_soap|hks_taslak|taslak_gonder|beyan_hks_|bb_bildir)/i', preg_replace('/\/\/[^\n]*|\/\*.*?\*\//s', '', $core . $uc)));
ok('uç: oturum/CSRF yok, yalnız imzalı istek', !str_contains($uc, 'require_login') && str_contains($uc, 'wa_dinleyici_istek('));
ok('sayfa ALTER/CREATE atmaz (şema yalnız migrate kartı)', !preg_match('/\b(ALTER|CREATE)\s+TABLE\b/i', $sayfa . $uc) && str_contains((string)file_get_contents($ROOT_WA . '/migrate.php'), "wa_dinleyici_migrate(\$pdo)"));
ok('menü girişi sayfayla AYNI kapı (whatsapp_sayfa_can())', str_contains($helpers, "whatsapp_sayfa_can()) \$o[] = \$ge('whatsapp_beyan_aktar.php'") && str_contains($sayfa, "if (!whatsapp_sayfa_can()) forbidden();")
    && !str_contains($helpers, "\$ge('whatsapp_dinleyici.php'"));
ok('kapı: Mesajlar = beyan okuma, Dinleyici = wa_dinleyici_can(read)', str_contains($helpers, "return whatsapp_mesaj_can() || (function_exists('wa_dinleyici_can') && wa_dinleyici_can('read'));"));
ok('eski whatsapp_dinleyici.php yalnız yönlendirir (DB/oturum yok)', str_contains($yonlendir, "Location: whatsapp_beyan_aktar.php?sekme=dinleyici") && !preg_match('/require|db\(|session_/', $yonlendir));
ok('Chrome eklentisi kaldırıldı (klasör yok, uç 410, eşleştirme fonksiyonları yok)', !is_dir($ROOT_WA . '/chrome-extension')
    && str_contains((string)file_get_contents($ROOT_WA . '/api_chrome_whatsapp.php'), 'http_response_code(410)')
    && !preg_match('/function cw_bridge_(create_pairing_code|exchange_pairing_code|authenticate_token|extension_zip)\b/', (string)file_get_contents($ROOT_WA . '/config/chrome_whatsapp_bridge.php')));
ok('eski WhatsApp Senkron kaldırıldı (panel + webhook 410, servis dosyaları yok)', str_contains((string)file_get_contents($ROOT_WA . '/whatsapp_yonetim.php'), 'http_response_code(410)')
    && str_contains((string)file_get_contents($ROOT_WA . '/api_whatsapp_webhook.php'), 'http_response_code(410)')
    && !is_file($ROOT_WA . '/config/WhatsAppService.php') && !is_dir($ROOT_WA . '/whatsapp-service'));
ok('varsayılan kapalı: wa_dinleyici.* kurulum tohumunda yok', !preg_match('/\$(all_p|pdks_p)\s*=[^;]*wa_dinleyici/s', $helpers));
ok('Roller satırı + katalog etiketi var', str_contains($matris, "\$row('wa_dinleyici','WhatsApp Beyan › Dinleyici'") && str_contains($matris, "'wa_dinleyici.read'=>") && str_contains($matris, "'wa_dinleyici.edit'=>"));
require_once $ROOT_WA . '/config/role_permission_matrix.php';
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'beyan.read', 'beyan.create', 'users.admin', 'reports.export', 'hks.read', 'siparis.read', 'siparis.write']);
ok('eski izinlerden wa_dinleyici.* TÜRETİLMEZ', !array_filter($genis, fn($p) => str_starts_with($p, 'wa_dinleyici.')));
ok('sınıf adlarında reklam süzgeci parçası yok (ad/ads/banner/sponsor)', !preg_match('/class="[^"]*\b(ad|ads|advert|banner|sponsor)[-_ "]/i', $sayfa));

echo "\n$gecen geçti, $kalan kaldı\n";
exit($kalan === 0 ? 0 : 1);
