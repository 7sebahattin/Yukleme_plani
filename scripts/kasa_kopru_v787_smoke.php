<?php
// =========================================================
// scripts/kasa_kopru_v787_smoke.php — Kasa Fişleri köprü (v787 / ajan 1.36.0) testleri (Firebird GEREKMEZ; SQLite)
//   1 eski köprü / migrate öncesi uyum · 2 iki yönlü yalnız Hareket Tipi / yalnız Özel Kodu · 3 Özel Kodu SEBO'da silme vs yerel koruma ·
//   4 eski köprü sürüm kapısı (1.36.0) · 5 yük doğrulama & farklar (ozel_kodu, sil, çoğalt BELGE_REF) · 6 dokunulmayan bakiyeler.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/stok_core.php';
require_once $ROOT . '/config/kasa_core.php';
require_once $ROOT . '/config/kasa_ui.php';
require_once $ROOT . '/config/kasa_fis_liste.php';
require_once $ROOT . '/config/kasa_fis_pencere.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/sebo_stok_giris.php';
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';

$_SESSION['user'] = ['id' => 1, 'role' => 'admin', 'username' => 'admin'];
$db = db();
cari_t_sema_kur($db);
$GLOBALS['_kasa_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$GLOBALS['_sebo_ddl_calistir'] = $GLOBALS['_kasa_ddl_calistir'];
$GLOBALS['_stok_ddl_calistir'] = $GLOBALS['_kasa_ddl_calistir'];
stok_migrate($db);
kasa_migrate($db);
sebo_kopru_migrate($db);
stok_giris_sebo_migrate($db);
kf_ek_migrate($db);

$tek = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $s = $db->prepare($q); $s->execute($p); return $s->fetchColumn(); })();
$goster = static fn(mixed $v): string => mb_substr((string)json_encode($v, JSON_UNESCAPED_UNICODE), 0, 500);

$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif, para_birimi, created_at) VALUES ('C01', 'ÖRNEK CARİ 1', 'musteri', 1, 'TRY', '2026-01-01'), ('C02', 'DOKUNULMAYAN CARİ', 'musteri', 1, 'TRY', '2026-01-01')");
$C1 = (int)$tek("SELECT id FROM cari_kartlar WHERE kod = 'C01'");
$C2 = (int)$tek("SELECT id FROM cari_kartlar WHERE kod = 'C02'");
foreach ([[11, $C1, 'ÖRNEK CARİ 1'], [12, $C2, 'DOKUNULMAYAN CARİ']] as [$ref, $yid, $ad]) {
    $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('cari', ?, ?, '', ?)")->execute([(string)$ref, $ref, $ad]);
    $db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('cari', ?, 'cari_kartlar', ?, 1)")->execute([(string)$ref, $yid]);
}
$db->exec("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL', 'users', 1, 1)");
$K1 = (int)kasa_kart_kaydet($db, ['ad' => 'MERKEZ KASA', 'tip' => 'nakit', 'para_birimi' => 'TRY', 'aktif' => '1', 'eksi_izin' => '1'], 1)['id'];
$K2 = (int)kasa_kart_kaydet($db, ['ad' => 'DOKUNULMAYAN KASA', 'tip' => 'nakit', 'para_birimi' => 'TRY', 'aktif' => '1', 'eksi_izin' => '1'], 1)['id'];

// Dokunulmayan kasa ve cariye başlangıç hareketi
kasa_hareket_ekle($db, ['kasa_id' => (string)$K2, 'tur' => 'cari_tahsilat', 'cari_id' => (string)$C2, 'tarih' => '2026-12-10', 'tutar' => '1234,56', 'aciklama' => 'SABİT'], 1);
$sabitKasaBakiye = kasa_bakiye($db, $K2);
$sabitCariBakiye = cari_bakiye($db, $C2, 'TRY');

sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'DENEME.FDB', 'duzeltme_acik' => '1', 'kasa_oto' => '1', 'kasa_bas' => '2026-12-01', 'kasa_esleme' => [71 => $K1]], 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
sebo_kopru_nabiz($db, ['surum' => '1.36.0', 'durum' => ['db' => 'DENEME.FDB']], '127.0.0.1');

echo "=== 1. Eski köprü + iki kez eşitleme ===\n";
$ham = static fn(int $ref, array $ek = []): array => $ek + [
    'ref' => $ref, 'tarih' => '2026-12-20', 'belge_no' => 100 + $ref, 'belge_tipi' => 'KF', 'belge_ref' => $ref,
    'kasa_ref' => 71, 'kasa_adi' => 'MERKEZ', 'cari_ref' => 11, 'hareket_tipi_ref' => 1, 'hareket_tipi_adi' => 'GENEL',
    'giren' => 500, 'cikan' => 0, 'virman_kasa_ref' => 0, 'ters_ref' => 0, 'ozel_kodu' => '', 'aciklama' => 'TEST', 'aciklama2' => 'A2',
    'sube_ref' => 1, 'etkisiz' => 0, 'user_name' => 'SEBOKUL', 'user_act' => 'Eklendi', 'user_time' => '2026-12-20 10:00:00',
];
// Eski köprü 5 yeni kolonu göndermeden yazar
sebo_kopru_kasa($db, ['satirlar' => [$ham(1)]]);
$fid1 = (int)$tek('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = 1');
$say1 = (int)$tek('SELECT COUNT(*) FROM kasa_hareketler');
// Yeni köprü 5 yeni kolonu ekleyip 2 kez gönderir -> eski fiş iptal OLMAZ, yenisi AÇILMAZ
$yeni1 = $ham(1, ['ilgi_bt' => 'KF', 'ilgi_ref' => 0, 'mh_fis_ref' => 77, 'hareket_sinifi' => 0, 'mf_olustur' => 1]);
sebo_kopru_kasa($db, ['satirlar' => [$yeni1]]);
sebo_kopru_kasa($db, ['satirlar' => [$yeni1]]);
ok('yeni kolonlar gelince ve 2 kez eşitlenince eski fiş iptal olmaz, yeni fiş açılmaz', (int)$tek('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = 1') === $fid1 && (int)$tek('SELECT COUNT(*) FROM kasa_hareketler') === $say1);
$h1 = kfl_hucreler($db, [kasa_hareket_oku($db, $fid1)])[0]['hucre'];
ok('M!, İlgi, MuhFişNo dolar; x gizli ve boş kalır', $h1['m'] === '+' && $h1['ilgi'] === 'KF' && $h1['muh_fis'] === '77' && $h1['x'] === '', $goster($h1));

echo "\n=== 2. İki yönlü yalnız Hareket Tipi ve yalnız Özel Kodu ===\n";
// SEBO -> bizde: yalnız Hareket Tipi
sebo_kopru_kasa($db, ['satirlar' => [$ham(1, ['hareket_tipi_ref' => 2, 'hareket_tipi_adi' => 'ŞAHIS', 'mf_olustur' => 0, 'ilgi_bt' => 'KF', 'ilgi_ref' => 0, 'mh_fis_ref' => 0, 'hareket_sinifi' => 0])]]);
ok('SEBO -> bizde yalnız Hareket Tipi değişimi: yerinde güncellenir, yeni sürüm açılmaz', (int)$tek('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = 1') === $fid1 && (int)$tek('SELECT COUNT(*) FROM kasa_hareketler') === $say1 && (int)(kf_ek_oku($db, $fid1)['hareket_tipi_ref'] ?? 0) === 2);

// SEBO -> bizde: yalnız Özel Kodu
sebo_kopru_kasa($db, ['satirlar' => [$ham(1, ['hareket_tipi_ref' => 2, 'hareket_tipi_adi' => 'ŞAHIS', 'ozel_kodu' => 'KOD99', 'mf_olustur' => 0, 'ilgi_bt' => 'KF', 'ilgi_ref' => 0, 'mh_fis_ref' => 0, 'hareket_sinifi' => 0])]]);
ok('SEBO -> bizde yalnız Özel Kodu değişimi: yerinde güncellenir, ozel_kodu_sebo=1', (int)$tek('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = 1') === $fid1 && (string)(kf_ek_oku($db, $fid1)['ozel_kodu'] ?? '') === 'KOD99' && (int)(kf_ek_oku($db, $fid1)['ozel_kodu_sebo'] ?? 0) === 1);

// Bizden -> SEBO: yalnız Hareket Tipi
$istek = static fn(array $p): array => json_decode(trim(cari_t_istek(['dosya' => 'kasa_kaydet.php', 'post' => $p + ['csrf' => 'test-csrf-belirteci'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json']])['govde']), true) ?: [];
$s = $istek(['islem' => 'hareket_duzelt', 'id' => (string)$fid1, 'kasa_id' => (string)$K1, 'tur' => 'cari_tahsilat', 'cari_id' => (string)$C1, 'tarih' => '2026-12-20', 'tutar' => '500', 'aciklama' => 'TEST', 'aciklama2' => 'A2', 'ozel_kodu' => 'KOD99', 'sebo_tip' => '3', 'eksiye_izin' => '1']);
$fid2 = (int)($s['id'] ?? 0);
$sonYuk = json_decode((string)$tek("SELECT gonderim_yuku FROM sebo_duzeltmeler WHERE modul = 'kasa' ORDER BY id DESC LIMIT 1"), true);
ok('bizden -> SEBO yalnız Hareket Tipi değişimi kuyruğa duzelt işi koyar', !empty($s['ok']) && ($sonYuk['islem'] ?? '') === 'duzelt' && (int)($sonYuk['fis']['hareket_tipi_ref'] ?? 0) === 3, $goster([$s, $sonYuk]));
$db->exec("UPDATE sebo_sync_jobs SET durum = 'basarili' WHERE modul = 'kasa'");
$db->exec("UPDATE sebo_duzeltmeler SET durum = 'esitlendi' WHERE modul = 'kasa'");
$db->exec("UPDATE sebo_kasa_bag SET durum = 'esit' WHERE sebo_ref = 1");
sebo_kopru_kasa($db, ['satirlar' => [$ham(1, ['hareket_tipi_ref' => 3, 'hareket_tipi_adi' => 'AGRONATURAL', 'ozel_kodu' => 'KOD99', 'mf_olustur' => 1, 'ilgi_bt' => 'KF', 'ilgi_ref' => 0, 'mh_fis_ref' => 0, 'hareket_sinifi' => 0])]]);

// Bizden -> SEBO: yalnız Özel Kodu
$s = $istek(['islem' => 'hareket_duzelt', 'id' => (string)$fid2, 'kasa_id' => (string)$K1, 'tur' => 'cari_tahsilat', 'cari_id' => (string)$C1, 'tarih' => '2026-12-20', 'tutar' => '500', 'aciklama' => 'TEST', 'aciklama2' => 'A2', 'ozel_kodu' => 'YENI7', 'sebo_tip' => '3', 'eksiye_izin' => '1']);
$fid3 = (int)($s['id'] ?? 0);
$sonYuk = json_decode((string)$tek("SELECT gonderim_yuku FROM sebo_duzeltmeler WHERE modul = 'kasa' ORDER BY id DESC LIMIT 1"), true);
ok('bizden -> SEBO yalnız Özel Kodu değişimi kuyruğa duzelt işi koyar', !empty($s['ok']) && ($sonYuk['islem'] ?? '') === 'duzelt' && ($sonYuk['fis']['ozel_kodu'] ?? '') === 'YENI7', $goster([$s, $sonYuk]));

echo "\n=== 3. Eski köprü sürüm kapısı (1.36.0) ===\n";
$db->exec("UPDATE sebo_kopru SET ajan_surum = '1.35.0' WHERE id = 1");
$alinan = sebo_kopru_gonderim_al($db, ['db' => 'DENEME.FDB', 'moduller' => ['kasa']]);
$durum = sebo_sg_durumu($db, kasa_hareket_oku($db, $fid3));
ok('eski köprüye (1.35.0) Özel Kodu içeren iş verilmez; kullanıcıya 1.36.0 mesajı gösterilir', $alinan['isler'] === [] && str_contains((string)($durum['metin'] ?? ''), '1.36.0'), $goster([$alinan, $durum]));
$db->exec("UPDATE sebo_kopru SET ajan_surum = '1.36.0' WHERE id = 1");
$alinan2 = sebo_kopru_gonderim_al($db, ['db' => 'DENEME.FDB', 'moduller' => ['kasa']]);
ok('1.36.0 köprüye Özel Kodu içeren iş verilir', count($alinan2['isler']) === 1 && ($alinan2['isler'][0]['yuk']['fis']['ozel_kodu'] ?? '') === 'YENI7', $goster($alinan2));

echo "\n=== 4. Yük doğrulama ve farklar (ozel_kodu, sil, çoğalt BELGE_REF) ===\n";
$ySil = sebo_kasa_yuk_dogrula(['islem' => 'sil', 'hedef_ref' => 55, 'belge_no' => 101, 'user_name' => 'SEBOKUL']);
ok('sil yükü doğrulanır ve sebo_kasa_farklar boş satırda eşit, dolu satırda farklı döner', $ySil['islem'] === 'sil' && sebo_kasa_farklar($ySil, []) === [] && sebo_kasa_farklar($ySil, ['REF' => 55]) !== []);
$yKopya = sebo_kasa_yuk_dogrula(['islem' => 'ekle', 'hedef_ref' => -9, 'user_name' => 'SEBOKUL', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube',
    'fis' => ['tarih' => '2026-12-20', 'cari_ref' => 11, 'kasa_ref' => 71, 'virman_kasa_ref' => 0, 'hareket_tipi_ref' => 1, 'sube_ref' => 1, 'giren' => '100.0000', 'cikan' => '0.0000', 'ozel_kodu' => 'OZ1', 'aciklama' => 'K', 'aciklama2' => '', 'belge_ref' => 500]]);
ok('KF çoğaltma yükü belge_ref taşır ve sebo_kasa_farklar OZEL_KODU + BELGE_REF denetler', ($yKopya['fis']['belge_ref'] ?? 0) === 500
    && sebo_kasa_farklar($yKopya, ['TARIH' => '2026-12-20', 'CARI_REF' => 11, 'KASA_REF' => 71, 'VIRMAN_KASA_REF' => 0, 'HAREKET_TIPI_REF' => 1, 'SUBE_REF' => 1, 'GIREN' => 100, 'CIKAN' => 0, 'OZEL_KODU' => 'OZ1', 'ACIKLAMA' => 'K', 'ACIKLAMA2' => '', 'BELGE_REF' => 500, 'USER_ACT' => 'Eklendi']) === []
    && in_array('OZEL_KODU', sebo_kasa_farklar($yKopya, ['TARIH' => '2026-12-20', 'CARI_REF' => 11, 'KASA_REF' => 71, 'VIRMAN_KASA_REF' => 0, 'HAREKET_TIPI_REF' => 1, 'SUBE_REF' => 1, 'GIREN' => 100, 'CIKAN' => 0, 'OZEL_KODU' => '', 'ACIKLAMA' => 'K', 'ACIKLAMA2' => '', 'BELGE_REF' => 500, 'USER_ACT' => 'Eklendi']), true)
    && in_array('BELGE_REF', sebo_kasa_farklar($yKopya, ['TARIH' => '2026-12-20', 'CARI_REF' => 11, 'KASA_REF' => 71, 'VIRMAN_KASA_REF' => 0, 'HAREKET_TIPI_REF' => 1, 'SUBE_REF' => 1, 'GIREN' => 100, 'CIKAN' => 0, 'OZEL_KODU' => 'OZ1', 'ACIKLAMA' => 'K', 'ACIKLAMA2' => '', 'BELGE_REF' => 501, 'USER_ACT' => 'Eklendi']), true));
ok('sebo_kasa_gereken_ajan: sil / ozel_kodu / kopya belge_ref -> 1.36.0', sebo_kasa_gereken_ajan($ySil) === '1.36.0' && sebo_kasa_gereken_ajan($yKopya) === '1.36.0');

echo "\n=== 5. Dokunulmayan kasa ve cari bakiyeleri ===\n";
ok('dokunulmayan kasa ve cari bakiyesi kuruşu kuruşuna aynı', kasa_bakiye($db, $K2) === $sabitKasaBakiye && cari_bakiye($db, $C2, 'TRY') === $sabitCariBakiye);

siparis_test_bitir();
