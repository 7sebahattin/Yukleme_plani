<?php
// =========================================================
// scripts/sebo_firebird_sentetik_smoke.php — SEBO adaptörünün GERÇEK pdo_firebird yolu, SENTETİK Firebird veritabanıyla
//   php scripts/sebo_firebird_sentetik_smoke.php    → 0 = geçti · pdo_firebird / isql-fb yoksa "ATLANDI" ile 0
//
// UYARI: Bu test SEBO'ya BAĞLANMAZ. Geçici klasörde (sys_get_temp_dir) gömülü (embedded) Firebird ile SIFIRDAN bir test
// veritabanı kurar. "ayna" DB, gerçek SEBO şemasının (ASYAFRESH.FDB kopyası, 2026-12-12) IHRACATPALET/IHRACATPALETDETAY
// kolonları + tetikleyicilerinin birebir aynasıdır (veri uydurma); "fk"/"fksiz" DB'lerindeki FIS_REF bağ kolonu UYDURMADIR.
// DDL/DML yalnız bu geçici test dosyasına isql-fb ile uygulanır; adaptör (config/sebo_firebird.php) yalnız okur.
// Kapsam: CLI --dogrula (11726 = REF 12073/12110, 160/643/69/574) · şemadaki FK'den bağ kolonu · FK'siz şemada tahmin yok +
//         --kesif + SEBO_PALET_DETAY_BAG · WIN1254 DB + NONE setli kolon (SEBO_FB_KAYNAK_CHARSET) · ikili BLOB atlanır ·
//         --sema (kolon + tetikleyici) · gfix ile salt-okunur KOPYA: okuma çalışır, yazma reddedilir (yazma kategorisi) ·
//         bağlantı hatasında parola sızmaz · ortam eksik → çıkış 2.
// Linux önkoşulu: apt-get install php8.3-interbase firebird3.0-server firebird3.0-utils (gömülü motor için)
// =========================================================
declare(strict_types=1);

$ROOT = dirname(__DIR__);
require_once $ROOT . '/config/sebo_firebird.php';

$isql = trim((string)shell_exec('command -v isql-fb || command -v isql 2>/dev/null'));
$gfix = trim((string)shell_exec('command -v gfix 2>/dev/null'));
if (!SeboPdoOkuyucu::surucuVar() || $isql === '' || $gfix === '') {
    echo "ATLANDI: pdo_firebird / isql-fb / gfix yok (sentetik Firebird testi bu makinede çalıştırılamaz).\n";
    exit(0);
}

$gecen = 0; $kalan = 0;
function ok(bool $kosul, string $ad, string $ek = ''): void
{
    global $gecen, $kalan;
    if ($kosul) { $gecen++; echo "  ✓ $ad\n"; } else { $kalan++; echo "  ✗ $ad" . ($ek !== '' ? "\n      $ek" : '') . "\n"; }
}

$GEC = sys_get_temp_dir() . '/sebo_sentetik_' . getmypid() . '_' . bin2hex(random_bytes(3));
mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });

/**
 * Sentetik veritabanı kurar (yalnız geçici dosya).
 *  $tur='ayna'  : IHRACATPALET/IHRACATPALETDETAY gerçek SEBO şemasının birebir aynası (15 + 10 kolon, tipler, FK YOK,
 *                 bağ BELGE_REF, tetikleyici gövdeleri SEBO'daki gibi; doğrulama 2026-12-12 ASYAFRESH.FDB kopyası).
 *  $tur='fksiz' : UYDURMA bağ kolonu FIS_REF, FK yok (tahmin yok / --kesif / ayar yolu); NONE setli kolon + BLOB'lar.
 *  $tur='fk'    : UYDURMA bağ kolonu FIS_REF, FOREIGN KEY tanımlı (şemadan FK keşfi); NONE setli kolon + BLOB'lar.
 */
function sentetik_db(string $isql, string $yol, string $tur): void
{
    $ddl = "CREATE DATABASE '$yol' DEFAULT CHARACTER SET WIN1254;\n"
        . "CREATE GENERATOR GEN_IHRACATPALET;\nCREATE GENERATOR GEN_IHRACATPALETDETAY;\n";
    if ($tur === 'ayna') {
        $ddl .= "CREATE TABLE IHRACATPALET (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), PARTI_NO VARCHAR(20),"
            . " CARI_REF INTEGER, PALET_REF INTEGER, PLT_DARA NUMERIC(12,4), ACIKLAMA VARCHAR(80), YUKLEME_REF INTEGER, SUBE_REF INTEGER,"
            . " USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP, TRN_SUBE_REF INTEGER, ACIKLAMA2 VARCHAR(80));\n"
            . "CREATE TABLE IHRACATPALETDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, CARI_REF INTEGER, STOK_REF INTEGER,"
            . " AMBALAJ_REF INTEGER, AMB_DARA NUMERIC(10,2), ADET NUMERIC(6,0), DARALI NUMERIC(12,4), DARA NUMERIC(12,4), SAFI NUMERIC(12,4));\n"
            . "SET TERM ^ ;\n"
            . "CREATE TRIGGER IHRACATPALET_BI FOR IHRACATPALET ACTIVE BEFORE INSERT POSITION 0 AS BEGIN"
            . " IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_IHRACATPALET, 1); END^\n"
            . "CREATE TRIGGER IHRACATPALET_AD0 FOR IHRACATPALET ACTIVE AFTER DELETE POSITION 0 AS BEGIN"
            . " DELETE FROM IHRACATPALETDETAY WHERE BELGE_REF = OLD.REF; END^\n"
            . "CREATE TRIGGER IHRACATPALETDETAY_BI FOR IHRACATPALETDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN"
            . " IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_IHRACATPALETDETAY, 1); END^\n"
            . "SET TERM ; ^\n"
            . "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME, ACIKLAMA2)"
            . " VALUES (12073, '2026-12-11', 11726, 'TEST-PARTİ-ŞĞ', 102, 13, 15, '', 1, 'KULLANICI1', 'Degişti', '2026-12-11 21:12:36', '');\n"
            // Gerçek veride aynı BELGE_NO iki başlıkta görülebiliyor (TRN_SUBE_REF farklı): adaptör bunu fark olarak raporlamalı.
            . "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, SUBE_REF) VALUES (100, '2026-10-01', 52, 1);\n"
            . "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, SUBE_REF, TRN_SUBE_REF) VALUES (200, '2026-10-07', 52, 1, 3);\n"
            . "INSERT INTO IHRACATPALETDETAY VALUES (12110, 12073, 19, 17, 6, 0.34, 160, 643, 69, 574);\n"
            . "INSERT INTO IHRACATPALETDETAY VALUES (12109, 100, 19, 17, 6, 0.34, 10, 50, 5, 45);\n";
    } else {
        $ddl .= "CREATE TABLE IHRACATPALET (REF INTEGER NOT NULL PRIMARY KEY, BELGE_NO INTEGER, TARIH DATE, PARTI_NO VARCHAR(20),"
            . " CARI_REF INTEGER, PALET_REF INTEGER, PLT_DARA NUMERIC(15,2), ACIKLAMA VARCHAR(60), ACIKLAMA2 VARCHAR(60) CHARACTER SET NONE,"
            . " RESIM BLOB SUB_TYPE 0, NOTLAR BLOB SUB_TYPE TEXT, USER_NAME VARCHAR(31));\n"
            . "CREATE TABLE IHRACATPALETDETAY (REF INTEGER NOT NULL PRIMARY KEY, FIS_REF INTEGER NOT NULL"
            . ($tur === 'fk' ? ' REFERENCES IHRACATPALET(REF)' : '')
            . ", CARI_REF INTEGER, STOK_REF INTEGER, AMBALAJ_REF INTEGER, ADET INTEGER, DARALI NUMERIC(15,2), DARA NUMERIC(15,2), SAFI NUMERIC(15,2));\n"
            . "SET TERM ^ ;\nCREATE TRIGGER IHRACATPALET_BI FOR IHRACATPALET ACTIVE BEFORE INSERT POSITION 0 AS BEGIN"
            . " IF (NEW.USER_NAME IS NULL) THEN NEW.USER_NAME = CURRENT_USER; END^\nSET TERM ; ^\n"
            . "INSERT INTO IHRACATPALET (REF, BELGE_NO, TARIH, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, ACIKLAMA2, NOTLAR)"
            . " VALUES (12073, 11726, '2026-11-20', 'P-0001', 501, 7, 25.00, 'ŞİĞ ÜRÜN AÇIKLAMA', 'ANALİZ GÜZEL', 'İKİNCİ SATIR NOTU');\n"
            . "INSERT INTO IHRACATPALET (REF, BELGE_NO, TARIH, PARTI_NO) VALUES (12072, 11725, '2026-11-19', 'P-0000');\n"
            . "INSERT INTO IHRACATPALETDETAY VALUES (12110, 12073, 900, 3001, 41, 160, 643.00, 69.00, 574.00);\n"
            . "INSERT INTO IHRACATPALETDETAY VALUES (12109, 12072, 900, 3001, 41, 10, 50.00, 5.00, 45.00);\n";
    }
    $ddl .= "COMMIT;\n";
    $sql = $yol . '.sql';
    // Betik WIN1254 baytlarıyla yazılır; NONE setli kolon bu baytları ham saklar (eski veritabanı tarzı).
    file_put_contents($sql, iconv('UTF-8', 'CP1254', $ddl));
    $cikti = shell_exec('ISC_USER=SYSDBA ' . escapeshellarg($isql) . ' -q -ch WIN1254 -i ' . escapeshellarg($sql) . ' 2>&1');
    if (!is_file($yol) || trim((string)$cikti) !== '') { fwrite(STDERR, "Sentetik DB kurulamadı:\n$cikti\n"); exit(1); }
}

/** CLI'yi verilen ortamla çalıştırır. @return array{0:int,1:string} */
function cli(array $ortam, string $arg): array
{
    $env = ['PATH' => (string)getenv('PATH'), 'ISC_USER' => 'SYSDBA', 'TMPDIR' => sys_get_temp_dir()] + $ortam;
    $p = proc_open(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/sebo_palet_oku.php') . ' ' . $arg,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out];
}

$DB1 = "$GEC/sentetik_fk.fdb";
$DB2 = "$GEC/sentetik_fksiz.fdb";
$DB0 = "$GEC/sentetik_ayna.fdb";
sentetik_db($isql, $DB0, 'ayna');
sentetik_db($isql, $DB1, 'fk');
sentetik_db($isql, $DB2, 'fksiz');
$PAROLA = 'Sentetik-Gizli-987';
$ORT = ['SEBO_FB_DB' => $DB1, 'SEBO_FB_USER' => 'SYSDBA', 'SEBO_FB_PASS' => $PAROLA, 'SEBO_FB_KAYNAK_CHARSET' => 'WIN1254'];

echo "Gerçek SEBO şemasının aynası (BELGE_REF, FK yok, WIN1254)\n";
$OA = ['SEBO_FB_DB' => $DB0, 'SEBO_FB_USER' => 'SYSDBA', 'SEBO_FB_PASS' => $PAROLA];
[$kod, $out] = cli($OA, '--belge=11726 --dogrula');
ok($kod === 0 && str_contains($out, 'detay bağı: BELGE_REF (dogrulanmis_sozlesme)') && str_contains($out, 'bire bir doğrulandı'),
    'ayar vermeden 11726 doğrulanır (doğrulanmış sözleşme BELGE_REF)', $out);
ok(str_contains($out, 'TEST-PARTİ-ŞĞ') && str_contains($out, '"AMB_DARA":"0.34"'), 'WIN1254 metin + NUMERIC(10,2) doğru; kaynak karakter seti gerekmez');
[$kod, $out] = cli($OA, '--sema');
ok($kod === 0 && str_contains($out, '== IHRACATPALET (15 kolon)') && str_contains($out, '== IHRACATPALETDETAY (10 kolon)')
    && str_contains($out, 'yabancı anahtar: şemada YOK'), 'şema: 15 + 10 kolon, FK yok', $out);
ok(str_contains($out, 'IHRACATPALET_AD0') && str_contains($out, 'AFTER DELETE'), 'silme tetikleyicisi görünür');
[$kod, $out] = cli($OA, '--kesif --belge=11726');
ok($kod === 0 && str_contains($out, 'BELGE_REF → 1 satır'), '--kesif tek aday: BELGE_REF', $out);
[$kod, $out] = cli($OA, '--belge=52');
ok($kod === 0 && str_contains($out, '· 2 başlık'), 'aynı BELGE_NO iki başlık → ikisi de listelenir (BELGE_NO tekil değil)', $out);

echo "11726 doğrulaması (FK tanımlı UYDURMA şema)\n";
[$kod, $out] = cli($ORT, '--belge=11726 --dogrula');
ok($kod === 0 && str_contains($out, 'SONUÇ: 11726 bire bir doğrulandı ✓'), 'CLI --dogrula çıkış 0', $out);
ok(str_contains($out, 'detay bağı: FIS_REF (sema_fk)'), 'bağ kolonu şemadaki FK\'den bulundu');
ok(str_contains($out, 'ŞİĞ ÜRÜN AÇIKLAMA') && str_contains($out, 'ANALİZ GÜZEL') && str_contains($out, 'İKİNCİ SATIR NOTU'),
    'WIN1254 kolon + NONE kolon + metin BLOB doğru UTF-8');
ok(!str_contains($out, '"RESIM"'), 'ikili BLOB kolon okunmaz (atlanır)');
ok(!str_contains($out, $PAROLA), 'çıktıda parola yok');

[$kod, $out] = cli($ORT, '--belge=11726 --dogrula --json');
$j = json_decode($out, true);
ok(is_array($j) && $j['durum'] === 'gecti' && count($j['dogrulama']) === 7, 'JSON çıktı: durum=gecti, 7 kontrol', substr($out, 0, 300));
ok(is_array($j) && (string)$j['fis']['basliklar'][0]['REF'] === '12073' && (string)$j['fis']['detaylar']['12073'][0]['REF'] === '12110', 'JSON: REF 12073 / 12110');
ok(is_array($j) && $j['fis']['basliklar'][0]['TARIH'] === '2026-11-20', 'tarih biçimi Y-m-d');
ok(is_array($j) && $j['ayar']['pass'] === '(tanımlı)' && !str_contains($out, $PAROLA), 'JSON ayar özeti parolayı yazmaz');

[$kod, $out] = cli($ORT, '--belge=11725 --dogrula');
ok($kod === 2, '--dogrula yalnız 11726 bilir (başka belge → 2)');

echo "Karakter seti\n";
$o2 = $ORT; unset($o2['SEBO_FB_KAYNAK_CHARSET']);
[$kod, $out] = cli($o2, '--belge=11726');
ok($kod === 3 && str_contains($out, '[karakter]') && str_contains($out, 'ACIKLAMA2'), 'NONE kolon + kaynak set yok → karakter hatası (tahmin yok)', $out);

echo "Şema keşfi\n";
[$kod, $out] = cli($ORT, '--sema');
ok($kod === 0 && str_contains($out, '== IHRACATPALETDETAY (9 kolon)') && str_contains($out, 'NUMERIC(15,2)'), '--sema kolonlar + tipler', $out);
ok(str_contains($out, 'IHRACATPALET_BI') && str_contains($out, 'BEFORE INSERT'), '--sema tetikleyicileri listeler');
ok(str_contains($out, '== CARIKART — YOK') && str_contains($out, 'yabancı anahtar: FIS_REF'), 'olmayan tablo "YOK", FK raporu');
ok(str_contains($out, 'ACIKLAMA2') && preg_match('/ACIKLAMA2\s+VARCHAR\(60\)\s+NONE/', $out) === 1, 'NONE karakter setli kolon görünür');

echo "FK tanımsız şema (tahmin yok)\n";
$O3 = ['SEBO_FB_DB' => $DB2] + $ORT;
[$kod, $out] = cli($O3, '--belge=11726 --dogrula');
ok($kod === 3 && str_contains($out, '[sema]') && str_contains($out, '--kesif'), 'FK yok + ayar yok → sema hatası, --kesif önerir', $out);
[$kod, $out] = cli($O3, '--kesif --belge=11726');
ok($kod === 0 && str_contains($out, 'FIS_REF → 1 satır') && str_contains($out, 'ONAY GEREKİR'), '--kesif adayı sayar, onay ister', $out);
[$kod, $out] = cli(['SEBO_PALET_DETAY_BAG' => 'FIS_REF'] + $O3, '--belge=11726 --dogrula');
ok($kod === 0 && str_contains($out, 'detay bağı: FIS_REF (ayar)'), 'SEBO_PALET_DETAY_BAG ile doğrulama geçer', $out);

echo "Salt-okunur kopya (gfix -mode read_only)\n";
$RO = "$GEC/sentetik_ro.fdb";
copy($DB1, $RO);
shell_exec('ISC_USER=SYSDBA ' . escapeshellarg($gfix) . ' -mode read_only ' . escapeshellarg($RO) . ' 2>&1');
[$kod, $out] = cli(['SEBO_FB_DB' => $RO] + $ORT, '--belge=11726 --dogrula');
ok($kod === 0 && str_contains($out, 'bire bir doğrulandı'), 'salt-okunur kopyadan 11726 okunur', $out);
// Yazmanın Firebird tarafından reddedildiğini kanıtla (adaptör DIŞINDA, ham PDO ile; yalnız geçici kopyada).
$kat = null;
try {
    $p = new PDO('firebird:dbname=' . $RO . ';charset=UTF8', 'SYSDBA', 'x', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $p->prepare('UPDATE IHRACATPALETDETAY SET ADET = 1')->execute();
} catch (PDOException $e) {
    $kat = sebo_pdo_hatasi($e, [], 'sorgu');
}
ok($kat !== null && $kat->kategori === SeboHata::YAZMA && $kat->sqlKodu === -817, 'salt-okunur kopyada UPDATE reddedildi → yazma (SQLCODE -817)',
    $kat ? "{$kat->kategori} / {$kat->getMessage()}" : 'reddedilmedi');
$p = new PDO('firebird:dbname=' . $RO . ';charset=UTF8', 'SYSDBA', 'x', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
ok((int)$p->query('SELECT ADET FROM IHRACATPALETDETAY WHERE REF = 12110')->fetchColumn() === 160, 'veri değişmedi (ADET 160)');

echo "Bekçi gerçek bağlantıda\n";
$a = new SeboPdoOkuyucu(sebo_ayar_yukle($ORT));
$red = null;
try { $a->satirSay('USERS', 'ID', '1'); } catch (SeboHata $e) { $red = $e->kategori; }
ok($red === SeboHata::BEKCI, 'sözleşme dışı tablo okunamaz');
ok($a->yabanciAnahtarKolonu('IHRACATPALETDETAY', 'IHRACATPALET') === 'FIS_REF', 'FK keşfi doğrudan adaptörde');
$bilgi = $a->baglantiBilgisi();
ok($bilgi['db_karakter_seti'] === 'WIN1254' && $bilgi['motor_surumu'] !== '', 'bağlantı bilgisi: DB WIN1254 + motor sürümü ' . $bilgi['motor_surumu']);
ok($bilgi['surucu_salt_okunur'] === defined('Pdo\\Firebird::WRITABLE_TRANSACTION'), 'sürücü düzeyi salt-okunur tx bayrağı PHP sürümüyle tutarlı');

echo "Hata yönetimi\n";
$sk = null;
try { (new SeboPdoOkuyucu(sebo_ayar_yukle(['SEBO_PALET_DETAY_BAG' => 'CARI_REF'] + $O3)))->paletFisiDetaylari('CARI_REF', 'ABC'); } catch (SeboHata $e) { $sk = $e; }
ok($sk !== null && $sk->sqlKodu !== null && $sk->kategori === SeboHata::SORGU, 'deyim hatası SQLCODE ile sınıflanır (INTEGER = \'ABC\' → sorgu)',
    $sk ? "{$sk->kategori} / {$sk->sqlKodu} / {$sk->getMessage()}" : 'hata yok');
[$kod, $out] = cli(['SEBO_FB_HOST' => '127.0.0.1', 'SEBO_FB_PORT' => '1', 'SEBO_FB_DB' => '/yok/sebo.fdb'] + $ORT, '--belge=11726');
ok($kod === 3 && str_contains($out, '[baglanti') && !str_contains($out, $PAROLA), 'ulaşılamayan sunucu → bağlantı hatası, çıkış 3, parola yok', $out);
[$kod, $out] = cli(['SEBO_FB_DB' => "$GEC/olmayan.fdb"] + $ORT, '--belge=11726');
ok($kod === 3 && str_contains($out, 'ISC 335544344') && !str_contains($out, $GEC), 'olmayan dosya → ISC 335544344, tam yol gizli', $out);
[$kod, $out] = cli([], '--belge=11726');
ok($kod === 2 && str_contains($out, 'ORTAM EKSİK'), 'ortam tanımsız → çıkış 2');

echo "\nSonuç: $gecen geçti, $kalan kaldı\n";
exit($kalan === 0 ? 0 : 1);
