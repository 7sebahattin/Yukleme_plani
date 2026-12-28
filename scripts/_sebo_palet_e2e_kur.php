<?php
// scripts/_sebo_palet_e2e_kur.php — sebo_palet_duzelt_e2e_smoke + sebo_palet_yeni_e2e_smoke ORTAK kurulumu:
// site veritabanı (SQLite), sentetik Firebird, gerçek ajan. pdo_firebird / isql-fb yoksa ATLANDI basıp çıkar.
declare(strict_types=1);
require_once __DIR__ . '/_stok_test_lib.php';
require_once $ROOT . '/config/palet_fisleri_core.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';

$isql = trim((string)shell_exec('command -v isql-fb 2>/dev/null'));
if (!SeboPdoOkuyucu::surucuVar() || $isql === '') { echo "ATLANDI: pdo_firebird / isql-fb yok.\n"; exit(0); }
putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();

function pdz_istek(array $spec): array
{
    global $STOK_T_DB, $ROOT;
    $spec += ['dosya' => 'palet_fisleri.php', 'get' => [], 'post' => [], 'server' => [], 'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('PF_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_palet_fisleri_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@STOK@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 9), true);
    return is_array($r) ? ['govde' => substr($c, 0, $p) . $r['govde']] + $r : ['govde' => $c, 'kod' => 0, 'hata' => 'çözülemedi'];
}
function pdz_post(array $p, array $ek = []): array
{
    $r = pdz_istek(['post' => $p + ['csrf' => 'test-csrf-belirteci'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json']] + $ek);
    $j = json_decode(trim($r['govde']), true);
    return is_array($j) ? $j : ['ok' => false, 'error' => 'çözülemedi: ' . mb_substr($r['govde'], 0, 500) . ' ' . $r['hata']];
}
$sql = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st; };
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$hata = static function (callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } };

// --- Site veritabanı ---
$db->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'yukleme', tarih TEXT, firma TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '', urun TEXT NOT NULL DEFAULT '', durum TEXT NOT NULL DEFAULT '', locked_at TEXT NULL, locked_by INTEGER NULL)");
$db->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_record_id INTEGER NOT NULL, palet_no TEXT DEFAULT '', kasa_adeti INTEGER DEFAULT 0, size TEXT DEFAULT '',
    brut_kg REAL DEFAULT 0, dara_kg REAL DEFAULT 0, net_kg REAL DEFAULT 0, kasa_cinsi_id INTEGER NULL, palet_tipi_id INTEGER NULL, urun_cinsi TEXT DEFAULT '', depo TEXT DEFAULT '', sira_no INTEGER DEFAULT 0,
    islendi INTEGER DEFAULT 0, aciklama1 TEXT NULL, aciklama2 TEXT NULL, mustahsil_id INT NULL, mustahsil_ad TEXT NULL)");
$db->exec('CREATE TABLE pallet_materials (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_pallet_id INTEGER NOT NULL, material_id INTEGER NOT NULL, quantity REAL NOT NULL DEFAULT 0, total_dara_kg REAL NOT NULL DEFAULT 0)');
stok_t_sema_kur($db);
$O = stok_t_ornek_veri($db);
palet_fisleri_migrate($db);
try { $db->exec('ALTER TABLE customs_declarations ADD COLUMN loading_record_id INT NULL'); } catch (PDOException) {}
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
sebo_pe_migrate($db);
$KASA = (int)$O['kart']["Kasa 6'lı Plastik"]; $PALET = (int)$O['kart']['Euro Palet'];
$kartAd = static fn(int $id): string => (string)$tek('SELECT ad FROM stok_kartlar WHERE id = ?', [$id]);
$URUN = (int)$tek("SELECT id FROM stok_kartlar WHERE tip = 'urun' ORDER BY id LIMIT 1"); $URUN2 = (int)$tek("SELECT id FROM stok_kartlar WHERE tip = 'urun' ORDER BY id LIMIT 1 OFFSET 1");
$sql("INSERT INTO stok_kartlar (kod, ad, tip, aktif, ambalaj_tip_id, birim_dara_kg) SELECT 'KASA-HAFIF', 'HAFİF KASA', tip, 1, ambalaj_tip_id, 0.5 FROM stok_kartlar WHERE id = ?", [$KASA]);
$KASA2 = (int)$db->lastInsertId();
$MUS = (int)$tek("SELECT id FROM cari_kartlar WHERE tip = 'musteri' ORDER BY id LIMIT 1"); $MUSAD = (string)$tek('SELECT unvan FROM cari_kartlar WHERE id = ?', [$MUS]);
$URT = (int)$tek("SELECT id FROM cari_kartlar WHERE tip = 'tedarikci' ORDER BY id LIMIT 1");
$db->exec("CREATE TABLE IF NOT EXISTS depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, ad_anahtar TEXT, aktif INT DEFAULT 1, created_at TEXT)");
$DEPO = (int)$tek("SELECT id FROM depolar ORDER BY id LIMIT 1");
if ($DEPO === 0) { $db->exec("INSERT INTO depolar (kod, ad, ad_anahtar, created_at) VALUES ('D1', 'Merkez Depo', 'merkez depo', '2026-12-01 00:00:00')"); $DEPO = (int)$db->lastInsertId(); }
foreach ([['cari', 11, $MUS, null], ['cari', 12, $URT, null], ['stok', 21, $URUN, null], ['stok', 22, $URUN2, null], ['palet', 31, $PALET, 25], ['ambalaj', 41, $KASA, 1.8], ['ambalaj', 42, $KASA2, 0.5], ['sube', 51, $DEPO, null]] as [$t, $ref, $yid, $ag]) {
    $sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, agirlik) VALUES (?, ?, ?, '', ?, ?)", [$t, (string)$ref, $ref, 'SEBO ' . $ref, $ag]);
    $sql('INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES (?, ?, ?, ?, 1)', [$t, (string)$ref, ['cari' => 'cari_kartlar', 'sube' => 'depolar'][$t] ?? 'stok_kartlar', $yid]);
}
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
require_once $ROOT . '/config/sebo_ana_esleme.php';
sebo_ana_ac_kapat($db, false, 1);   // belge testleri kartları elle eşler; kendiliğinden açma ilgili testte ayrıca başlatılır

// --- Sentetik SEBO ---
$GEC = sys_get_temp_dir() . '/sebo_pdz_fb_' . getmypid() . '_' . bin2hex(random_bytes(3));
mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });
$fdb = $GEC . '/SEBO_DENEME.FDB';
$pf = static fn(int $ref, string $yuk = 'NULL'): string => "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, ACIKLAMA2, YUKLEME_REF, SUBE_REF, USER_NAME, USER_ACT, USER_TIME)"
    . " VALUES ($ref, '2026-12-18', " . (1000 + $ref) . ", 'P-$ref', 11, 31, 25, '375-430', NULL, $yuk, 51, 'SEBOKUL2', 'Eklendi', '2026-12-18 10:00:00');\n";
$pd = static fn(int $ref, int $bel, int $stok = 21, int $adet = 60, int $brut = 900, int $dara = 133): string => "INSERT INTO IHRACATPALETDETAY VALUES ($ref, $bel, 12, $stok, 41, 1.8, $adet, $brut, $dara, " . ($brut - $dara) . ");\n";
file_put_contents($GEC . '/kur.sql', "CREATE DATABASE '$fdb' DEFAULT CHARACTER SET WIN1254;\nCREATE GENERATOR GEN_GUNCE_ID;\nCREATE GENERATOR GEN_IHRACATPALET;\nCREATE GENERATOR GEN_IHRACATPALETDETAY;\n"
    . "CREATE TABLE PARAMS (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(40), SUBE SMALLINT, DEGER VARCHAR(100));\n"
    . "CREATE TABLE IHRACATPALET (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), PARTI_NO VARCHAR(20), CARI_REF INTEGER, PALET_REF INTEGER, PLT_DARA NUMERIC(12,4), ACIKLAMA VARCHAR(80),"
    . " YUKLEME_REF INTEGER, SUBE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP, TRN_SUBE_REF INTEGER, ACIKLAMA2 VARCHAR(80));\n"
    . "CREATE TABLE IHRACATPALETDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, CARI_REF INTEGER, STOK_REF INTEGER, AMBALAJ_REF INTEGER, AMB_DARA NUMERIC(10,2), ADET NUMERIC(6,0),"
    . " DARALI NUMERIC(12,4), DARA NUMERIC(12,4), SAFI NUMERIC(12,4));\n"
    . "CREATE TABLE IHRACATYUKLEMEDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, PALETFISI_REF INTEGER);\n"
    . "CREATE TABLE GUNCE (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\nSET TERM ^ ;\n"
    . "CREATE TRIGGER GUNCE_BI FOR GUNCE ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_GUNCE_ID, 1); END^\n"
    . "CREATE TRIGGER IHRACATPALETDETAY_BI FOR IHRACATPALETDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_IHRACATPALETDETAY, 1); END^\n"
    . "CREATE TRIGGER IHRACATPALET_AI0 FOR IHRACATPALET ACTIVE AFTER INSERT POSITION 0 AS BEGIN"
    . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('PF', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); END^\n"
    . "CREATE TRIGGER IHRACATPALET_AU0 FOR IHRACATPALET ACTIVE AFTER UPDATE POSITION 0 AS BEGIN IF (NEW.USER_ACT = 'İptal') THEN DELETE FROM IHRACATPALETDETAY WHERE BELGE_REF = OLD.REF;"
    . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('PF', OLD.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); END^\nSET TERM ; ^\n"
    . $pf(101) . $pd(1010, 101) . $pf(102) . $pd(1020, 102, 21, 30, 300, 61) . $pd(1021, 102, 22, 60, 600, 125) . $pf(103, '900') . $pd(1030, 103) . $pf(104) . $pd(1040, 104)
    . "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_ACT) VALUES ('PF', 104, 'Eklendi');\nINSERT INTO PARAMS VALUES (1, 'PALET_FISI_NO', 51, '1105');\n"
    . "SET GENERATOR GEN_IHRACATPALET TO 500;\nSET GENERATOR GEN_IHRACATPALETDETAY TO 5000;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/kur.sql') . ' 2>&1');
$fb = static function (string $q) use ($fdb): array {
    $p = new PDO('firebird:dbname=' . $fdb . ';charset=UTF8', 'SYSDBA', 'x', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $st = $p->query($q);
    return $st->columnCount() > 0 ? array_map(static fn(array $r): array => array_map(static fn($v) => is_string($v) ? trim($v) : $v, $r), $st->fetchAll()) : [];
};
$fis = static fn(int $ref): array => $fb("SELECT * FROM IHRACATPALET WHERE REF = $ref")[0];
$det = static fn(int $ref): array => $fb("SELECT * FROM IHRACATPALETDETAY WHERE BELGE_REF = $ref ORDER BY REF");
$fbAyar = ['host' => '', 'port' => '3050', 'db' => $fdb, 'user' => 'SYSDBA', 'pass' => 'x', 'role' => '', 'charset' => 'UTF8', 'kaynak_charset' => '', 'palet_detay_bag' => 'BELGE_REF'];
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
};
$anahtar = sebo_kopru_anahtar_uret($db, 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
$kayipSonuc = false;
$tasima = static function (string $govde, array $baslik) use ($db, &$kayipSonuc): array {
    if ($kayipSonuc && (json_decode($govde, true)['islem'] ?? '') === 'gonderim_sonuc') return ['kod' => 0, 'govde' => ''];   // ağ kesintisi
    if ((json_decode($govde, true)['islem'] ?? '') === 'kartlar') return ['kod' => 200, 'govde' => '{"ok":true}'];   // kartlar elle kuruldu; boş okuma onları silmesin
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, time(), '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$loglar = [];
$ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
    SeboPaletYazici::dbAdi($fbAyar), static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $fbAyar));
$t = $ajan->tur();
$pid = static fn(int $dref): int => (int)$tek('SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_detay_ref = ?', [$dref]);
$bag = static fn(int $ref): string => (string)$tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = ?', [$ref]);
$pal = static fn(int $dref): array => $sql('SELECT p.*, r.firma, r.parti_no, r.urun, r.tarih FROM loading_pallets p JOIN loading_records r ON r.id = p.loading_record_id WHERE p.id = ?', [$pid($dref)])->fetch(PDO::FETCH_ASSOC) ?: [];
/** Düzelt penceresinin gönderdiği form (kayıttaki değerler + değişenler). */
$form = static function (int $dref, array $yeni = []) use ($pal, $pid): array {
    $p = $pal($dref);
    return $yeni + ['pf_action' => 'save', 'id' => $pid($dref), 'tam' => 1, 'tarih' => $p['tarih'], 'parti_no' => $p['parti_no'], 'firma' => $p['firma'], 'urun' => $p['urun'], 'palet_stok_id' => (int)$p['palet_stok_id'],
        'kasa_stok_id' => (int)$p['kasa_stok_id'], 'mustahsil_id' => (int)$p['mustahsil_id'], 'mustahsil_duzenle' => 1, 'kasa_adeti' => $p['kasa_adeti'], 'brut_kg' => $p['brut_kg'], 'dara_kg' => $p['dara_kg'],
        'aciklama1' => $p['aciklama1'], 'aciklama2' => $p['aciklama2']];
};
$isSay = static fn(): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = 'palet_duzelt' AND durum = 'kuyrukta'");
