<?php
// =========================================================
// scripts/sebo_cek_e2e_smoke.php — Çek Dekontu ↔ SEBO CEKDEKONT, uçtan uca (config/sebo_cek.php)
//   GERÇEK cek_kaydet → kuyruk → GERÇEK ajan + SeboCekYazici → sentetik Firebird → ek ayna → bizim evrak.
//   1 ayarlar · 2 SEBO'dan bize · 3 bizden SEBO'ya (çek, ciro) · 4 iptal. pdo_firebird / isql-fb yoksa ATLANIR.
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

unset($oku, $kaynak, $ajan);
$gun = static fn(string $t): string => "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('$t', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME);";
file_put_contents($GEC . '/ck.sql', "CONNECT '$fdb';\nCREATE GENERATOR GEN_CEKDEKONT;\nCREATE GENERATOR GEN_CEKDEKONTDETAY;\nCREATE GENERATOR GEN_CARIHAREKET;\n"
    . "CREATE TABLE CARIKART (REF INTEGER NOT NULL PRIMARY KEY, DOVIZ_REF INTEGER);\nCREATE TABLE CARIHAREKET (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, CARI_REF INTEGER, TARIH DATE, BORC NUMERIC(18,4), ALACAK NUMERIC(18,4));\n"
    . "CREATE TABLE CEKDEKONT (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), BELGE_TIPI VARCHAR(2), CARI_REF INTEGER, GIREN NUMERIC(14,4), CIKAN NUMERIC(14,4), BANKA_REF INTEGER, VADE DATE, EVRAK_NO VARCHAR(15), SUBE_REF INTEGER, ACIKLAMA VARCHAR(100), USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP, DEVIR NUMERIC(1,0) DEFAULT 0 NOT NULL, ACIKLAMA2 VARCHAR(100));\n"
    . "CREATE TABLE CEKDEKONTDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER NOT NULL, TARIH DATE, ISLEM_TIPI SMALLINT NOT NULL, CARI_REF INTEGER, KASA_REF INTEGER, MH_FIS_REF INTEGER, TANIM_MH_REF INTEGER, ILKDEKONT SMALLINT DEFAULT 0, ACIKLAMA VARCHAR(100), SUBE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\nCOMMIT;\nSET TERM ^ ;\n"
    . "CREATE TRIGGER CEKDEKONTDETAY_BI FOR CEKDEKONTDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (COALESCE(NEW.REF, 0) <= 0) THEN NEW.REF = GEN_ID(GEN_CEKDEKONTDETAY, 1); END^\n"
    . "CREATE TRIGGER CEKDEKONT_AI0 FOR CEKDEKONT ACTIVE AFTER INSERT AS BEGIN IF (NEW.USER_ACT <> 'İptal') THEN INSERT INTO CEKDEKONTDETAY (REF, ILKDEKONT, BELGE_REF, TARIH, ISLEM_TIPI, CARI_REF, ACIKLAMA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (0, 1, NEW.REF, NEW.TARIH, 1, NEW.CARI_REF, NEW.ACIKLAMA, NEW.SUBE_REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); " . $gun('CK') . " END^\n"
    . "CREATE TRIGGER CEKDEKONT_AU0 FOR CEKDEKONT ACTIVE AFTER UPDATE AS BEGIN IF (NEW.USER_ACT = 'İptal') THEN DELETE FROM CEKDEKONTDETAY WHERE BELGE_REF = OLD.REF AND ILKDEKONT = 1; " . $gun('CK') . " END^\nSET TERM ; ^\n"
    . "INSERT INTO CARIKART VALUES (11, 1);\nINSERT INTO CARIKART VALUES (12, 1);\n"
    . "INSERT INTO PARAMS VALUES (43, 'CEK_FIS_NO', 51, '30');\n"
    . "INSERT INTO CEKDEKONT (REF, TARIH, BELGE_NO, BELGE_TIPI, CARI_REF, GIREN, CIKAN, BANKA_REF, VADE, EVRAK_NO, SUBE_REF, ACIKLAMA, USER_NAME, USER_ACT, USER_TIME) VALUES (101, '2026-12-20', 12, 'CK', 11, 500, 0, 0, '2027-02-01', 'SB-1', 51, 'SEBODAN', 'SEBOKUL2', 'Eklendi', CURRENT_TIMESTAMP);\n"
    . "SET GENERATOR GEN_CEKDEKONT TO 150;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/ck.sql') . ' 2>&1');
$an = 0;
$sebo = static function (string $s) use ($fb, &$an): void { $an++; $s = str_replace("USER_TIME = CURRENT_TIMESTAMP", "USER_TIME = DATEADD($an SECOND TO CURRENT_TIMESTAMP)", $s); foreach (array_filter(array_map('trim', explode(";\n", $s))) as $x) $fb(rtrim($x, ';')); };
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboCekKaynagi, SeboEkAynaKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    public function cekDekontOku(int $ref): ?array { return $this->o->cekDekontOku($ref); }
    public function ekAynaImza(string $modul): string { return str_starts_with($modul, 'cek') ? $this->o->ekAynaImza($modul) : sha1('bos'); }
    public function ekAynaSatirlar(string $kume, int $sonra, int $limit): array { return str_starts_with($kume, 'cek') ? $this->o->ekAynaSatirlar($kume, $sonra, $limit) : []; }
};
$ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum7.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
    SeboPaletYazici::dbAdi($fbAyar), static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $fbAyar));
$goster = static fn(mixed $v): string => mb_substr((string)json_encode($v, JSON_UNESCAPED_UNICODE), 0, 2000);
$tur = static function () use ($ajan): void { $ajan->tur(); };
$istek = static function (string $dosya, array $post, array $ek = []) use ($STOK_T_DB, $ROOT): array {
    $spec = $ek + ['dosya' => $dosya, 'get' => [], 'post' => $post ? $post + ['csrf' => 'test-csrf-belirteci'] : [], 'server' => $post ? ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'] : [], 'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('STOK_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_stok_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@STOK@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 9), true);
    $r = is_array($r) ? ['govde' => substr($c, 0, $p) . $r['govde']] + $r : ['govde' => $c, 'kod' => 0, 'flash' => null, 'hata' => 'çözülemedi'];
    return $r + ['j' => json_decode(trim($r['govde']), true) ?: []];
};
require_once $ROOT . '/config/sebo_cek.php';
$cek = static function (array $post, array $ek = []) use ($STOK_T_DB, $ROOT): array {
    $spec = $ek + ['dosya' => 'cek_kaydet.php', 'get' => [], 'post' => $post + ['csrf' => 'test-csrf-belirteci'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'], 'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('CEKSENET_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_ceksenet_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@CEKSENET@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 13), true);
    $r = is_array($r) ? ['govde' => substr($c, 0, $p) . $r['govde']] + $r : ['govde' => $c, 'kod' => 0, 'hata' => 'çözülemedi'];
    return $r + ['j' => json_decode(trim($r['govde']), true) ?: []];
};
$bag = static fn(int $ref): array => $sql('SELECT * FROM sebo_cek_bag WHERE sebo_ref = ?', [$ref])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$bagF = static fn(int $fid): array => $sql('SELECT * FROM sebo_cek_bag WHERE fis_id = ?', [$fid])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$durum = static fn(int $id): string => (string)$tek('SELECT durum FROM ceksenet_kayitlar WHERE id = ' . $id);
$say = static fn(): int => (int)$tek('SELECT COUNT(*) FROM ceksenet_kayitlar');
$sayac = static fn(): string => (string)$fb('SELECT DEGER FROM PARAMS WHERE REF = 43')[0]['DEGER'];
$ek = static fn(): array => array_slice($loglar, -5);
$har = static fn(int $id, string $i): int => (int)$tek("SELECT id FROM ceksenet_hareketler WHERE kayit_id = $id AND islem = '$i' AND durum = 'gecerli'");

ok('SEBO tabloları kuruldu', !str_contains($cikti, 'error') && !str_contains($cikti, 'Statement failed'), $cikti);

echo "\n=== 1. Ayarlar ===\n";
require_once $ROOT . '/config/ceksenet_core.php';
$GLOBALS['_ceksenet_ddl_calistir'] = $GLOBALS['_kasa_ddl_calistir'] = $GLOBALS['_sebo_ddl_calistir'];
if (!kasa_hazir($db)) kasa_migrate($db);
ceksenet_migrate($db);
$rp = array_column(stok_giris_sebo_migrate($db), 'durum', 'adim');
ok('bağ tablosu kuruldu', !in_array('hata', $rp, true) && sebo_ck_hazir($db), $goster($rp));
ok('izin varsayılan kapalı', (role_content_catalog()['muhasebe_sebo']['SEBO Gönderim']['ui.sebo.cek']['since'] ?? null) === 0);
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$tur(); $tur();
ok('anahtar kapalı: ayna okunur, evrak açılmaz', (int)$tek('SELECT COUNT(*) FROM sebo_cek_dekontlari') === 1 && $say() === 0, $goster($ek()));
$r = $istek('sebo_gonderim_kaydet.php', ['islem' => 'ayar', 'hedef_db' => 'SEBO_DENEME.FDB', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'duzeltme_acik' => '1', 'cek_oto' => '1', 'cek_bas' => '2026-12-01']);
ok('ayar formundan açıldı', sebo_ck_acik($db) === '2026-12-01', $goster([$r['flash'], $r['hata'] ?? '']));

echo "\n=== 2. SEBO'dan bize ===\n";
$tur(); $tur();
$x = (int)($bag(101)['fis_id'] ?? 0);
ok('SEBO çeki portföye gelir', $x > 0 && $durum($x) === 'portfoy' && $bag(101)['durum'] === 'esit', $goster([$bag(101), $ek()]));

echo "\n=== 3. Bizden SEBO'ya ===\n";
$form = static fn(array $e = []): array => $e + ['islem' => 'bordro_kaydet', 'sinif' => 'cek', 'yon' => 'alinan', 'cari_id' => (string)$MUS, 'tarih' => '2026-12-21', 'aciklama' => 'bizden',
    'seri_no' => ['BZ-77'], 'banka_ad' => ['ZİRAAT'], 'vade' => ['2027-03-01'], 'tutar' => ['1.250,75'], 'para_birimi' => ['TRY'], 'istek_anahtari' => bin2hex(random_bytes(12))];
$r = $cek( $form(), ['admin' => false, 'perms' => ['muhasebe.cek_dekontu.read', 'muhasebe.cek_senet.read', 'muhasebe.cek_senet.create']]);
ok('izinsiz rol: kaydedilir, SEBO\'ya yazılmadığı söylenir', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'yazma izniniz yok') && $sayac() === '30', mb_substr($r['govde'], 0, 500) . ($r['hata'] ?? ''));
$r = $cek( $form(['seri_no' => ['BZ-78']])); $y = (int)($r['j']['id'] ?? 0); $n = $say(); $tur();
$ref = (int)($bagF($y)['sebo_ref'] ?? 0); $b = $fb("SELECT * FROM CEKDEKONT WHERE REF = $ref")[0] ?? [];
ok('çek SEBO\'ya yazıldı: sayaçtan numara', $b && (int)$b['BELGE_NO'] === 30 && $sayac() === '31' && (float)$b['GIREN'] === 1250.75 && trim((string)$b['EVRAK_NO']) === 'BZ-78' && (int)$b['CARI_REF'] === 11 && (int)$b['SUBE_REF'] === 51, $goster([$b, $r['govde'], $ek()]));
ok('ilk hareket satırını SEBO açtı', count($fb("SELECT REF FROM CEKDEKONTDETAY WHERE BELGE_REF = $ref")) === 1);
$tur(); $tur();
ok('geri okununca ikinci evrak açılmaz, bağ eşit', $say() === $n && ($bag($ref)['durum'] ?? '') === 'esit' && $durum($y) === 'portfoy', $goster([$bag($ref), $ek()]));

$r = $cek( ['islem' => 'islem_uygula', 'ids' => [$y], 'gecis' => 'ciro', 'tarih' => '2026-12-22', 'cari_id' => (string)$URT, 'istek_anahtari' => bin2hex(random_bytes(12))]);
ok('ciro bizde yapılır', !empty($r['j']['ok']) && $durum($y) === 'ciro', mb_substr($r['govde'], 0, 500));
$tur(); $tur(); $tur();
$c = $fb("SELECT CARI_REF FROM CEKDEKONTDETAY WHERE BELGE_REF = $ref AND ISLEM_TIPI = 8");
ok('ciro SEBO\'ya yazıldı, geri okununca evrak bozulmaz', count($c) === 1 && (int)$c[0]['CARI_REF'] === 12 && $say() === $n && $durum($y) === 'ciro' && $bag($ref)['durum'] === 'esit', $goster([$c, $bag($ref), $ek(), $r['j']]));
$r = $cek( ['islem' => 'hareket_iptal', 'id' => (string)$har($y, 'ciro'), 'neden' => 'yanlış ciro']);
ok('ciro geri alma SEBO\'dan yapılır (bizde reddedilir)', empty($r['j']['ok']) && str_contains((string)($r['j']['hata'] ?? ''), 'SEBO') && $durum($y) === 'ciro', mb_substr($r['govde'], 0, 500));

echo "\n=== 4. İptal ===\n";
$r = $cek( $form(['seri_no' => ['BZ-79']])); $z = (int)($r['j']['id'] ?? 0); $tur(); $tur(); $tur();
$zr = (int)($bagF($z)['sebo_ref'] ?? 0);
$r = $cek( ['islem' => 'hareket_iptal', 'id' => (string)$har($z, 'giris'), 'neden' => 'yanlış girildi']);
ok('iptal önce SEBO\'ya gider', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'iptal ediliyor') && $durum($z) === 'portfoy', mb_substr($r['govde'], 0, 500));
$tur(); $tur(); $tur();
ok('SEBO iptal edildi, bizde de iptal', trim((string)($fb("SELECT USER_ACT FROM CEKDEKONT WHERE REF = $zr")[0]['USER_ACT'] ?? '')) === 'İptal' && $durum($z) === 'iptal' && ($bag($zr)['durum'] ?? '') === 'iptal', $goster([$bag($zr), $ek()]));
$n = $say(); $tur(); $tur();
ok('iptalden sonra yeniden açılmaz', $say() === $n);

echo "\n=== 5. Sınır durumları ===\n";
$ciro = static fn(int $id): array => $cek(['islem' => 'islem_uygula', 'ids' => [$id], 'gecis' => 'ciro', 'tarih' => '2026-12-22', 'cari_id' => (string)$URT, 'istek_anahtari' => bin2hex(random_bytes(12))]);
$r = $cek($form(['seri_no' => ['BZ-80'], 'borclu' => ['KEŞİDECİ A']])); $w = (int)($r['j']['id'] ?? 0);
$r = $ciro($w);
ok('SEBO\'ya yazılırken ciro bekletilir', empty($r['j']['ok']) && str_contains((string)($r['j']['hata'] ?? ''), 'birkaç saniye') && $durum($w) === 'portfoy', mb_substr($r['govde'], 0, 300));
$tur(); $tur(); $tur();
$wr = (int)($bagF($w)['sebo_ref'] ?? 0); $n = $say();
$sebo("INSERT INTO CEKDEKONTDETAY (REF, BELGE_REF, TARIH, ISLEM_TIPI, CARI_REF, KASA_REF, ILKDEKONT, SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (0, $wr, '2026-12-23', 8, 12, 0, 0, 51, 'SEBOKUL2', 'Eklendi', CURRENT_TIMESTAMP)");
$tur(); $tur();
$satir = static fn(int $id): array => $sql('SELECT * FROM ceksenet_kayitlar WHERE id = ?', [$id])->fetchAll(PDO::FETCH_ASSOC)[0];
ok('SEBO\'daki ciro aynı evraka uygulanır: banka ve borçlu durur', $say() === $n && $durum($w) === 'ciro' && $satir($w)['borclu'] === 'KEŞİDECİ A' && $satir($w)['banka_ad'] !== '' && $bagF($w)['durum'] === 'esit', $goster([$bagF($w), $satir($w), $ek()]));
$sebo("UPDATE CEKDEKONT SET GIREN = 999, USER_ACT = 'Degisti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = $wr");
$tur(); $tur();
$w2 = (int)($bagF($w)['fis_id'] ?? 0); $w2 = (int)($bag($wr)['fis_id'] ?? 0);
ok('tutar değişince yeniden açılır: banka ve borçlu taşınır', $w2 !== $w && $durum($w2) === 'ciro' && (float)$satir($w2)['tutar'] === 999.0 && $satir($w2)['borclu'] === 'KEŞİDECİ A' && $durum($w) === 'iptal', $goster([$bag($wr), $ek()]));
$r = $cek(['islem' => 'hareket_iptal', 'id' => (string)$har($w2, 'giris'), 'neden' => 'son değil']);
ok('son hareket değilse SEBO\'ya iptal gitmez', empty($r['j']['ok']) && (int)$tek("SELECT COUNT(*) FROM sebo_duzeltmeler WHERE modul = 'cek' AND hedef_ref = $wr") === 0, mb_substr($r['govde'], 0, 300));

siparis_test_bitir();
