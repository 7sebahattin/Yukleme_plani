<?php
// =========================================================
// scripts/sebo_duzeltme_smoke.php — v701: SEBO'daki VAR OLAN araç yükleme başlığını siteden düzeltme (yukleme_duzelt) testi
//   1 şema + ayar (VARSAYILAN KAPALI) · 2 kapılar · 3 kaydet: yalnız değişen alan, birleştirme, geri alma, doğrulama, bekleyen değer
//   ekranda · 4 ajan uçtan uca GERÇEK (sentetik) Firebird: yazma, çakışma, faturalı firma, iptal, geri alma, hızlı bakış
//   (pdo_firebird + isql-fb yoksa yalnız bu bölüm ATLANIR) · 5 statik değişmezler.
// SEBO'ya BAĞLANMAZ: 4. bölüm geçici klasörde sıfırdan kurulan, uydurma verili veritabanını kullanır.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
cari_t_sema_kur($db);
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$sql = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st; })();
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$hata = static function (callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } };
const YD = SEBO_DUZELTME_YUKLEME;

echo "=== 1. Şema + ayar ===\n";
ok('kurulum öncesi: tablo yok, düzeltme kapalı', !sebo_duzeltme_hazir($db) && sebo_duzeltme_engel($db, 1) !== '');
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$r = sebo_kopru_migrate($db);
sebo_pe_migrate($db);
ok('migrate: sebo_duzeltmeler; yalnız ekleyici DDL', sebo_duzeltme_hazir($db) && in_array('sebo_duzeltmeler', array_column($r, 'tablo'), true)
    && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP|INSERT)\b/i', implode("\n", sebo_duzeltme_tablolar())));
ok('anahtar VARSAYILAN KAPALI; açmak için hedef veritabanı zorunlu', sebo_gonderim_ayar($db)['duzeltme_acik'] === '0'
    && $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '1'], 1)) !== '' && sebo_gonderim_ayar($db)['duzeltme_acik'] === '0');
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1'], 1);
ok('diğer anahtarlardan bağımsız: yalnız düzeltme modülleri açık', sebo_gonderim_acik_moduller(sebo_gonderim_ayar($db)) === array_keys(SEBO_DUZELTME_TANIM));

echo "\n=== 2. Kapılar ===\n";
ok('yetkisiz kullanıcı düzeltemez (yönetici / izinli rol: yukleme_dugme_v686_smoke)', str_contains(sebo_duzeltme_engel($db, 1), 'yetkiniz yok'));
ok('SEBO kullanıcı eşlemesi yokken kaydet reddedilir', str_contains($hata(fn() => sebo_duzeltme_kaydet($db, YD, 1, 1, ['plaka' => 'A'], ['plaka' => 'B'], 1)), 'SEBO karşılığı yok'));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$oge = role_content_flat()['ui.sebo.duzelt'] ?? null;
ok('içerik izni: katalogda, since = 0, eski rollere AÇILMAZ, tohumda yok', $oge !== null && (int)$oge['since'] === 0 && $oge['gerek'] === ['muhasebe.sebo_yukleme_fisleri.read']
    && !in_array('ui.sebo.duzelt', role_content_expand(['muhasebe.sebo_yukleme_fisleri.read', 'records.edit'], 0), true)
    && !in_array('ui.sebo.duzelt', role_matrix_expand_permissions(['records.read', 'records.write', 'users.admin', 'ui.sebo.gonder', 'ui.sebo.yukleme_gonder']), true)
    && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), 'ui.sebo.duzelt'));

echo "\n=== 3. Kaydet (kuyruk) ===\n";
$sql("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, nakliyatci_ref, plaka, dorse, sofor, aciklama, aciklama2, depo_ref, sube_ref, iptal, silindi, ozet_hash)
    VALUES (700, '2026-12-12', 510, 'Eski Parti', 102, 0, '07X1', '', 'ESKİ ŞOFÖR', '', '', 1, 1, 0, 0, 'h')");
$mev = ['cari_ref' => '102', 'tarih' => '2026-12-12', 'parti_no' => 'Eski Parti', 'depo_ref' => '1', 'aciklama' => '', 'aciklama2' => '', 'nakliyatci_ref' => '0', 'sofor' => 'ESKİ ŞOFÖR',
    'sofor_tel' => '', 'plaka' => '07X1', 'dorse' => '', 'sofor_not' => ''];
$isSay = static fn(): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = 'yukleme_duzelt' AND durum = 'kuyrukta'");
$satir = static function () use ($db): array { return sebo_ye_plan_satirlari($db, [700])[700]; };
$kaydet = static fn(array $yeni, ?array $eski = null): array => sebo_duzeltme_kaydet($db, YD, 700, 510, $eski ?? $mev, $yeni + ($eski ?? $mev), 1);
ok('değişiklik yoksa iş açılmaz', $kaydet([]) === [] && $isSay() === 0);
ok('geçersiz değer reddedilir: firma boş · tarih bozuk · plaka 21 karakter · şoför notu 21 karakter', str_contains($hata(fn() => $kaydet(['cari_ref' => ''])), 'Firma')
    && str_contains($hata(fn() => $kaydet(['tarih' => '2026-13-01'])), 'Tarih') && str_contains($hata(fn() => $kaydet(['plaka' => str_repeat('A', 21)])), 'en çok 20')
    && str_contains($hata(fn() => $kaydet(['sofor_not' => str_repeat('Ş', 21)])), 'en çok 20') && $isSay() === 0);
ok('yalnız değişen alanlar kuyruğa girer', $kaydet(['sofor' => 'YENİ ŞOFÖR', 'plaka' => '34ABC1']) === ['sofor', 'plaka'] && $isSay() === 1
    && array_keys(json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true)['degisen']) === ['sofor', 'plaka']);
$s = $satir();
ok('bekleyen değer ekranda hemen görünür; ayna tablosu değişmez; durum mesajı "kaydediliyor"', $s['sofor'] === 'YENİ ŞOFÖR' && $s['plaka'] === '34ABC1' && $tek('SELECT sofor FROM sebo_yukleme_fisleri WHERE sebo_ref = 700') === 'ESKİ ŞOFÖR'
    && str_contains((string)(sebo_duzeltme_durumu($db, YD, 700)['metin'] ?? ''), 'kaydediliyor'));
$eski2 = ['sofor' => 'YENİ ŞOFÖR', 'plaka' => '34ABC1'] + $mev;
$kaydet(['sofor' => 'ÜÇÜNCÜ', 'aciklama' => 'NOT'], $eski2);
$y = json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true)['degisen'];
ok('ajan almadan ikinci kaydetme birleşir: tek iş, SEBO\'daki ilk eski değer korunur', $isSay() === 1 && $y['sofor'] === ['eski' => 'ESKİ ŞOFÖR', 'yeni' => 'ÜÇÜNCÜ'] && $y['plaka'] === ['eski' => '07X1', 'yeni' => '34ABC1']
    && $y['aciklama']['yeni'] === 'NOT', json_encode($y, JSON_UNESCAPED_UNICODE));
ok('bekleyen düzeltmeden önce açılmış form başkasının değerini ezemez', str_contains($hata(fn() => $kaydet(['sofor' => 'DÖRDÜNCÜ'], $eski2)), 'başkası tarafından') && $isSay() === 1 && $satir()['sofor'] === 'ÜÇÜNCÜ');
$kaydet($mev, ['sofor' => 'ÜÇÜNCÜ', 'plaka' => '34ABC1', 'aciklama' => 'NOT'] + $mev);
ok('eski değerlere dönülürse bekleyen iş kalkar', $isSay() === 0 && $satir()['sofor'] === 'ESKİ ŞOFÖR' && sebo_duzeltme_durumu($db, YD, 700) === null);
$aud = (string)$tek("SELECT GROUP_CONCAT(new_values) FROM audit_log WHERE module = 'sebo_duzeltme'");
ok('audit: alan adları var, kişisel değer yok', str_contains($aud, 'sofor') && !str_contains($aud, 'ŞOFÖR') && !str_contains($aud, 'ÜÇÜNCÜ'), $aud);
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);
ok('anahtar kapalı → kaydet reddedilir', $hata(fn() => $kaydet(['sofor' => 'X'])) !== '' && $isSay() === 0);
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '1'], 1);

echo "\n=== 4. Ajan uçtan uca (sentetik Firebird) ===\n";
$isql = trim((string)shell_exec('command -v isql-fb 2>/dev/null'));
if (!SeboPdoOkuyucu::surucuVar() || $isql === '') {
    echo "  ATLANDI: pdo_firebird / isql-fb yok (yalnız bu bölüm).\n";
} else {
    $GEC = sys_get_temp_dir() . '/sebo_duzelt_fb_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($GEC, 0700, true);
    register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });
    $fdb = $GEC . '/SEBO_DENEME.FDB';
    $ek = static fn(int $ref, int $bn, string $act, int $ftr): string => "INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET, ADET, DARALI, DARA, SAFI, NAKLIYATCI_REF, PLAKA, SOFOR, DEPO_REF, FTR_REF, SUBE_REF, USER_NAME, USER_ACT, USER_TIME)"
        . " VALUES ($ref, '2026-12-12', $bn, 'Eski Parti', 102, 1, 100, 700, 63, 637, 0, '07X1', 'ESKİ ŞOFÖR', 1, $ftr, 1, 'SEBOKUL2', '$act', '2026-12-12 11:00:00');\n";
    file_put_contents($GEC . '/kur.sql', "CREATE DATABASE '$fdb' DEFAULT CHARACTER SET WIN1254;\nCREATE GENERATOR GEN_GUNCE_ID;\n"
        . "CREATE TABLE IHRACATYUKLEME (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE NOT NULL, BELGE_NO NUMERIC(6,0) NOT NULL, PARTI_NO VARCHAR(15), CARI_REF INTEGER NOT NULL,"
        . " PALET NUMERIC(6,0), ADET NUMERIC(6,0), DARALI NUMERIC(12,0), DARA NUMERIC(12,0), SAFI NUMERIC(12,0), NAKLIYATCI_REF INTEGER, PLAKA VARCHAR(20), DORSE VARCHAR(20),"
        . " SOFOR VARCHAR(20), SOFOR_TC VARCHAR(11), SOFOR_TEL VARCHAR(20), SOFOR_NOT VARCHAR(20), ACIKLAMA VARCHAR(100), ACIKLAMA2 VARCHAR(100), DEPO_REF INTEGER,"
        . " DOV_REF INTEGER, DOV_KURU NUMERIC(12,4), FTR_REF INTEGER, SUBE_REF INTEGER, BEK_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\n"
        . "CREATE TABLE IHRACATYUKLEMEDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, SATIR_NO SMALLINT, STOK_REF INTEGER, AMBALAJ_REF INTEGER, PALET_REF INTEGER,"
        . " PALETFISI_REF INTEGER, ADET NUMERIC(6,0), DARALI NUMERIC(12,0), DARA NUMERIC(12,0), PLT_DARA NUMERIC(6,4), AMB_DARA NUMERIC(6,4), SAFI NUMERIC(12,0), ACIKLAMA VARCHAR(60));\n"
        . "CREATE TABLE GUNCE (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\nSET TERM ^ ;\n"
        . "CREATE TRIGGER GUNCE_BI FOR GUNCE ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_GUNCE_ID, 1); END^\n"
        . "CREATE TRIGGER IHRACATYUKLEME_AU0 FOR IHRACATYUKLEME ACTIVE AFTER UPDATE POSITION 0 AS BEGIN"
        . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('AY', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); END^\nSET TERM ; ^\n"
        . $ek(700, 510, 'Eklendi', 0) . $ek(701, 511, 'Eklendi', 9) . $ek(702, 512, 'İptal', 0)
        . "INSERT INTO IHRACATYUKLEMEDETAY VALUES (1, 700, 1, 17, 6, 13, 0, 100, 700, 63, 18, 0.45, 637, NULL);\nINSERT INTO GUNCE (BELGE_TIPI, BELGE_REF) VALUES ('AY', 702);\nCOMMIT;\n");
    $cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/kur.sql') . ' 2>&1');
    $fb = static function (string $q) use ($fdb): array {
        $p = new PDO('firebird:dbname=' . $fdb . ';charset=UTF8', 'SYSDBA', 'x', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $st = $p->query($q);
        return $st->columnCount() > 0 ? array_map(static fn(array $r): array => array_map(static fn($v) => is_string($v) ? trim($v) : $v, $r), $st->fetchAll()) : [];
    };
    $fbAyar = ['host' => '', 'port' => '3050', 'db' => $fdb, 'user' => 'SYSDBA', 'pass' => 'x', 'role' => '', 'charset' => 'UTF8', 'kaynak_charset' => '', 'palet_detay_bag' => ''];
    $oku = new SeboPdoOkuyucu($fbAyar);
    $kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboYuklemeKaynagi, SeboTazelenebilir {
        public function __construct(private SeboPdoOkuyucu $o) {}
        public function tazele(): void { $this->o->tazele(); }
        public function kartHam(string $tur): array { return []; }
        public function kullanimHam(): array { return []; }
        public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
        public function paletGunce(int $sonra, int $limit): array { return []; }
        public function paletBasliklarAralik(int $sonra, int $limit): array { return []; }
        public function paletBasliklarRef(array $refler): array { return []; }
        public function paletDetaylar(array $belgeRefler): array { return []; }
        public function yuklemeGunce(int $sonra, int $limit): array { return $this->o->yuklemeGunce($sonra, $limit); }
        public function yuklemeBasliklarAralik(int $sonra, int $limit): array { return $this->o->yuklemeBasliklarAralik($sonra, $limit); }
        public function yuklemeBasliklarRef(array $refler): array { return $this->o->yuklemeBasliklarRef($refler); }
        public function yuklemeDetaylar(array $belgeRefler): array { return $this->o->yuklemeDetaylar($belgeRefler); }
    };
    $anahtar = sebo_kopru_anahtar_uret($db, 1);
    sebo_kopru_durum_ayarla($db, 'calis', null, 1);
    $tasima = static function (string $govde, array $baslik) use ($db): array {
        $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, time(), '10.0.0.5');
        return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
    };
    $loglar = [];
    $ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
        SeboPaletYazici::dbAdi($fbAyar), static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $fbAyar));
    $t = $ajan->tur();
    ok('ilk tur: 3 yükleme aynaya okundu', str_starts_with((string)($t['ozet']['yukleme'] ?? ''), 'tam 3') && $tek('SELECT sofor FROM sebo_yukleme_fisleri WHERE sebo_ref = 700') === 'ESKİ ŞOFÖR', $cikti . json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
    ok('hızlı bakış: 5 sn; değişiklik yokken tur istemez', $ajan->hizliAralik() === 5 && !$ajan->hizliBak());
    $sql("UPDATE sebo_kopru SET ajan_surum = '1.15.0' WHERE id = 1");
    ok('eski köprüye (1.15.0) yazma işi verilmez', sebo_kopru_gonderim_al($db, ['db' => 'SEBO_DENEME.FDB', 'moduller' => [YD]])['neden'] === 'ajan_eski');
    $sql("UPDATE sebo_kopru SET ajan_surum = '1.16.0' WHERE id = 1");
    $kaydet(['sofor' => 'AYŞE IĞDIR', 'plaka' => '34ABC1', 'sofor_tel' => '0555 000 00 00', 'aciklama' => 'ŞĞÜİÖÇ']);
    ok('sitede kaydedilince hızlı bakış hemen tur ister', $ajan->hizliBak());
    $once = $fb('SELECT * FROM IHRACATYUKLEME WHERE REF = 700')[0];
    $t = $ajan->tur();
    $son = $fb('SELECT * FROM IHRACATYUKLEME WHERE REF = 700')[0];
    ok('SEBO\'ya yazıldı: değişen alanlar + USER_NAME / USER_ACT', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1' && $son['SOFOR'] === 'AYŞE IĞDIR' && $son['PLAKA'] === '34ABC1' && $son['SOFOR_TEL'] === '0555 000 00 00'
        && $son['ACIKLAMA'] === 'ŞĞÜİÖÇ' && $son['USER_NAME'] === 'SEBOKUL1' && $son['USER_ACT'] === 'Degişti', json_encode([$t['ozet'], $son, array_slice($loglar, -3)], JSON_UNESCAPED_UNICODE));
    $dz = ['SOFOR', 'PLAKA', 'SOFOR_TEL', 'ACIKLAMA', 'USER_NAME', 'USER_ACT', 'USER_TIME', 'DORSE', 'SOFOR_NOT', 'ACIKLAMA2'];
    ok('diğer alanlar (belge no, toplamlar, parti no, şube, fatura) aynı; satırlara dokunulmadı', array_diff_key($once, array_flip($dz)) === array_diff_key($son, array_flip($dz)) && count($fb('SELECT * FROM IHRACATYUKLEMEDETAY')) === 1,
        json_encode(array_diff_assoc($once, $son), JSON_UNESCAPED_UNICODE));
    ok('sitede eşitlendi, ayna güncel, mesaj kalktı', $tek('SELECT durum FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1') === SeboKayitDurumu::ESITLENDI && $satir()['sofor'] === 'AYŞE IĞDIR'
        && $tek('SELECT sofor FROM sebo_yukleme_fisleri WHERE sebo_ref = 700') === 'AYŞE IĞDIR' && $satir()['sofor_tel'] === '0555 000 00 00' && sebo_duzeltme_durumu($db, YD, 700) === null);
    $ajan->tur();

    // SEBO programında yapılan değişiklik bize birkaç saniyede gelir
    $fb("UPDATE IHRACATYUKLEME SET DORSE = '34DRS9', USER_NAME = 'SEBOKUL2' WHERE REF = 700");
    ok('SEBO\'da değişince hızlı bakış tur ister; değer sitede görünür', $ajan->hizliBak() && $ajan->tur() && $satir()['dorse'] === '34DRS9');

    // Çakışma: iki taraf aynı alanı değiştirirse SEBO'daki kalır, kullanıcıya söylenir
    $mevc = static function () use ($satir): array { $s = $satir(); $o = []; foreach (SEBO_DUZELTME_TANIM[YD] as $a => $_) $o[$a] = (string)sebo_duzeltme_normal(YD, $a, $s[$a] ?? null); return $o; };
    $m = $mevc();
    $kaydet(['plaka' => '06SITE1'], $m);
    $fb("UPDATE IHRACATYUKLEME SET PLAKA = '06SEBO1', USER_NAME = 'SEBOKUL2' WHERE REF = 700");
    $ajan->tur(); $ajan->tur();
    ok('aynı alan SEBO\'da da değiştiyse ÜSTÜNE YAZILMAZ; ekranda SEBO değeri + anlaşılır mesaj', $fb('SELECT PLAKA FROM IHRACATYUKLEME WHERE REF = 700')[0]['PLAKA'] === '06SEBO1' && $satir()['plaka'] === '06SEBO1'
        && str_contains((string)(sebo_duzeltme_durumu($db, YD, 700)['metin'] ?? ''), 'Ön Plaka No'), json_encode(sebo_duzeltme_durumu($db, YD, 700), JSON_UNESCAPED_UNICODE));
    $uy = sebo_duzeltme_durumu($db, YD, 700);
    $db->exec("UPDATE sebo_yukleme_fisleri SET plaka = '06SITE1' WHERE sebo_ref = 700");
    ok('SEBO\'da istenen değer varsa uyarı kendiliğinden kalkar', sebo_duzeltme_durumu($db, YD, 700) === null);
    $db->exec("UPDATE sebo_yukleme_fisleri SET plaka = '06SEBO1' WHERE sebo_ref = 700");
    sebo_duzeltme_goruldu($db, YD, 700, 0);
    $kaldi = sebo_duzeltme_durumu($db, YD, 700) !== null;
    sebo_duzeltme_goruldu($db, YD, 700, (int)$uy['id']);
    ok('uyarı yalnız görülüp kaydedilince kapanır', $kaldi && sebo_duzeltme_durumu($db, YD, 700) === null);
    $m = $mevc();
    $kaydet(['aciklama2' => 'SİTE'], $m);
    $fb("UPDATE IHRACATYUKLEME SET PARTI_NO = 'SEBO-P', USER_NAME = 'SEBOKUL2' WHERE REF = 700");
    $ajan->tur();
    $x = $fb('SELECT PARTI_NO, ACIKLAMA2 FROM IHRACATYUKLEME WHERE REF = 700')[0];
    ok('FARKLI alanlar değiştiyse ikisi de kalır; yeni düzeltme eski hata mesajını kaldırır', $x === ['PARTI_NO' => 'SEBO-P', 'ACIKLAMA2' => 'SİTE'] && sebo_duzeltme_durumu($db, YD, 700) === null, json_encode($x, JSON_UNESCAPED_UNICODE));

    // Yazıcı doğrudan
    $yz = ajan_yazici(YD, $fbAyar);
    $yuk = static fn(int $ref, array $d): array => ['hedef_ref' => $ref, 'belge_no' => 510, 'degisen' => $d, 'user_name' => 'SEBOKUL1'];
    $bos = static function (): void {};
    ok('faturalı yüklemede hiçbir başlık alanı değişmez (SEBO bütün fişi kilitler, v762)', str_contains($hata(fn() => $yz->yaz($yuk(701, ['cari_ref' => ['eski' => 102, 'yeni' => 103]]), $bos)), 'ihracat faturası')
        && str_contains($hata(fn() => $yz->yaz($yuk(701, ['dorse' => ['eski' => '', 'yeni' => 'D1']]), $bos)), 'ihracat faturası') && (string)$fb('SELECT DORSE FROM IHRACATYUKLEME WHERE REF = 701')[0]['DORSE'] === '' && (int)$fb('SELECT CARI_REF FROM IHRACATYUKLEME WHERE REF = 701')[0]['CARI_REF'] === 102);
    ok('iptal / olmayan kayıt reddedilir', str_contains($hata(fn() => $yz->yaz($yuk(702, ['dorse' => ['eski' => '', 'yeni' => 'D1']]), $bos)), 'iptal')
        && str_contains($hata(fn() => $yz->yaz($yuk(999, ['dorse' => ['eski' => '', 'yeni' => 'D1']]), $bos)), 'bulunamadı'));
    // Geri alma + kilit: yazıcı transaction'ı gerçek olmalı (pdo_firebird otomatik kayıt tuzağı)
    $yoklama = new class($fbAyar) extends SeboYaziciTaban {
        public function yaz(array $yuk, callable $rezerv): array {
            $this->txBaslat();
            $this->calistir('yukleme_duzelt_kilitle', [701]);
            $this->calistir('yukleme_duzelt_guncelle', [102, '2026-12-12', 'YARIM', 1, '', '', 0, '', '', 'YARIM', '', '', 'X', 'X', 701]);
            $rezerv(0, 0);
            throw $this->geriAl(new RuntimeException('dur'));
        }
    };
    $ara = '';
    $hata(function () use ($yoklama, $fb, &$ara): void { $yoklama->yaz([], function () use ($fb, &$ara): void { $ara = (string)$fb('SELECT PLAKA FROM IHRACATYUKLEME WHERE REF = 701')[0]['PLAKA']; }); });
    ok('yarım kalan yazma GERİ ALINIR; kesinleşmeden başkası görmez', $ara === '07X1' && $fb('SELECT PLAKA FROM IHRACATYUKLEME WHERE REF = 701')[0]['PLAKA'] === '07X1', $ara);
    ok('ajan günlüğünde anahtar ve şoför bilgisi yok', !array_filter($loglar, static fn(string $l): bool => str_contains($l, $anahtar) || str_contains($l, 'AYŞE') || str_contains($l, '0555')));
}

echo "\n=== 5. Statik ===\n";
$kod = static fn(string $f): string => (string)file_get_contents($ROOT . '/' . $f);
ok('silme yalnız satır tablolarında (yüklemeden çıkan palet, stok girişi / transferden çıkan satır) ve iptal edilmiş, yüklenmemiş palet fişinin kaydında (2. Sil, v755); güncelleme yalnız kayıt / kart / fiş düzeltme, iptal + sayaçlar', array_keys(preg_grep('/\bDELETE\b/i', SEBO_YAZMA_SQL)) === ['palet_sil', 'yk_satir_sil', 'sg_satir_sil', 'af_satir_sil', 'sf_satir_sil', 'tr_satir_sil']
    && array_keys(array_filter(SEBO_YAZMA_SQL, static fn(string $q): bool => str_starts_with($q, 'UPDATE'))) === ['belge_sayac_yaz', 'yk_fissiz_guncelle', 'yukleme_duzelt_guncelle', 'palet_duzelt_satir', 'palet_duzelt_guncelle', 'palet_duzelt_iptal', 'yk_toplam_guncelle', 'yk_iptal',
        'kart_cari_guncelle', 'kart_cari_sayac_yaz', 'kart_stok_guncelle', 'kart_ambalaj_guncelle', 'kart_palet_guncelle', 'sg_iptal', 'sg_satir_guncelle', 'sg_guncelle', 'af_iptal', 'af_satir_guncelle', 'af_guncelle', 'sf_iptal', 'sf_satir_guncelle', 'sf_guncelle', 'tr_iptal', 'tr_satir_guncelle', 'tr_guncelle', 'kf_guncelle', 'kf_iptal', 'dc_iptal', 'cd_iptal', 'ck_iptal', 'fa_yk_bagla', 'fa_iptal', 'fa_duzelt', 'fa_satir_guncelle', 'fa_maliyet_guncelle']);
ok('site tarafı Firebird yazıcısını yüklemez', !str_contains($kod('config/sebo_duzeltme_core.php'), 'sebo_firebird') && !str_contains($kod('config/yp_baslik_kart.php'), 'sebo_firebird'));
ok('düzeltme alan listesi ekrandaki kutularla aynı', (static function () use ($ROOT): bool { require_once $ROOT . '/config/yp_baslik_kart.php'; $a = array_values(YPSF_BASLIK_ALAN); $b = array_keys(SEBO_DUZELTME_TANIM[YD]); sort($a); sort($b); $c = array_keys(SEBO_DUZELTME_ETIKET); sort($c); return $a === $b && $b === $c; })());

siparis_test_bitir();
