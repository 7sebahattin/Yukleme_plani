<?php
// =========================================================
// scripts/sebo_palet_duzelt_e2e_smoke.php — Palet Fişleri'nde Düzelt / Sil → SEBO, uçtan uca (v702, modül 'palet_duzelt')
//   GERÇEK palet_fisleri.php (alt süreç) → kuyruk → GERÇEK ajan + yazıcı → sentetik Firebird (SEBO tetikleyicileriyle) → ayna → eşleştirici.
//   1 kapılar (anahtar kapalı = eski davranış; yetki; SEBO kullanıcısı) · 2 düzeltme · 3 kart değişimi · 4 çakışma · 5 ekran izi · 6 bekleyen iş
//   · 7 karışık palet · 8 sil = SEBO'da İptal · 9 araca yüklenmiş · 10 yazıcı: geri alma. SEBO'ya bağlanmaz; veri uydurma.
//   · 11 canlı öncesi inceleme kusurları (yalnız değişen alan, kayıp sonuç, anahtar kapanması, elle kilit).
//   pdo_firebird / isql-fb yoksa ATLANIR (çıkış 0).
// =========================================================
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

// --- Sentetik SEBO ---
$GEC = sys_get_temp_dir() . '/sebo_pdz_fb_' . getmypid() . '_' . bin2hex(random_bytes(3));
mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });
$fdb = $GEC . '/SEBO_DENEME.FDB';
$pf = static fn(int $ref, string $yuk = 'NULL'): string => "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, ACIKLAMA2, YUKLEME_REF, SUBE_REF, USER_NAME, USER_ACT, USER_TIME)"
    . " VALUES ($ref, '2026-12-18', " . (1000 + $ref) . ", 'P-$ref', 11, 31, 25, '375-430', NULL, $yuk, 51, 'SEBOKUL2', 'Eklendi', '2026-12-18 10:00:00');\n";
$pd = static fn(int $ref, int $bel, int $stok = 21, int $adet = 60, int $brut = 900, int $dara = 133): string => "INSERT INTO IHRACATPALETDETAY VALUES ($ref, $bel, 12, $stok, 41, 1.8, $adet, $brut, $dara, " . ($brut - $dara) . ");\n";
file_put_contents($GEC . '/kur.sql', "CREATE DATABASE '$fdb' DEFAULT CHARACTER SET WIN1254;\nCREATE GENERATOR GEN_GUNCE_ID;\n"
    . "CREATE TABLE IHRACATPALET (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), PARTI_NO VARCHAR(20), CARI_REF INTEGER, PALET_REF INTEGER, PLT_DARA NUMERIC(12,4), ACIKLAMA VARCHAR(80),"
    . " YUKLEME_REF INTEGER, SUBE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP, TRN_SUBE_REF INTEGER, ACIKLAMA2 VARCHAR(80));\n"
    . "CREATE TABLE IHRACATPALETDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, CARI_REF INTEGER, STOK_REF INTEGER, AMBALAJ_REF INTEGER, AMB_DARA NUMERIC(10,2), ADET NUMERIC(6,0),"
    . " DARALI NUMERIC(12,4), DARA NUMERIC(12,4), SAFI NUMERIC(12,4));\n"
    . "CREATE TABLE IHRACATYUKLEMEDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, PALETFISI_REF INTEGER);\n"
    . "CREATE TABLE GUNCE (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\nSET TERM ^ ;\n"
    . "CREATE TRIGGER GUNCE_BI FOR GUNCE ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_GUNCE_ID, 1); END^\n"
    . "CREATE TRIGGER IHRACATPALET_AU0 FOR IHRACATPALET ACTIVE AFTER UPDATE POSITION 0 AS BEGIN IF (NEW.USER_ACT = 'İptal') THEN DELETE FROM IHRACATPALETDETAY WHERE BELGE_REF = OLD.REF;"
    . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('PF', OLD.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); END^\nSET TERM ; ^\n"
    . $pf(101) . $pd(1010, 101) . $pf(102) . $pd(1020, 102, 21, 30, 300, 61) . $pd(1021, 102, 22, 60, 600, 125) . $pf(103, '900') . $pd(1030, 103) . $pf(104) . $pd(1040, 104)
    . "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_ACT) VALUES ('PF', 104, 'Eklendi');\nCOMMIT;\n");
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

echo "=== 1. Kapılar ===\n";
ok('4 fiş SEBO\'dan geldi ve eşleşti', $bag(101) === 'eslesti' && $bag(102) === 'eslesti' && $bag(104) === 'eslesti', $cikti . json_encode([$t['ozet'], array_slice($loglar, -3), $sql('SELECT sebo_ref, durum, hata_mesaji FROM sebo_palet_bag')->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE));
$j = pdz_post($form(1040, ['aciklama2' => 'YALNIZ BİZDE']));
ok('anahtar KAPALI: düzeltme eskisi gibi yalnız bizde, iş açılmaz', ($j['ok'] ?? false) && $isSay() === 0 && $bag(104) === 'eslesti', json_encode($j, JSON_UNESCAPED_UNICODE));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1'], 1);
$j = pdz_post($form(1010, ['aciklama2' => 'X']));
ok('SEBO kullanıcısı eşlenmemişse kaydetmez, bizde de değişmez', !$j['ok'] && str_contains($j['error'], 'SEBO karşılığı yok') && (string)$pal(1010)['aciklama2'] === '', json_encode($j, JSON_UNESCAPED_UNICODE));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$rol = ['muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.edit', 'muhasebe.palet_fisleri.delete', 'muhasebe.palet_fisleri.create'];
$j = pdz_post($form(1010, ['aciklama2' => 'X']), ['admin' => false, 'perms' => $rol]);
ok('SEBO düzeltme izni olmayan rol kaydedemez', !$j['ok'] && str_contains($j['error'], 'yetkiniz yok') && $isSay() === 0, json_encode($j, JSON_UNESCAPED_UNICODE));
$oge = role_content_flat()['ui.sebo.palet_duzelt'] ?? null;
ok('içerik izni katalogda, varsayılan kapalı, eski rollere açılmaz', $oge !== null && (int)$oge['since'] === 0 && !in_array('ui.sebo.palet_duzelt', role_content_expand($rol, 0), true));
$j = pdz_post($form(1010));
ok('değişiklik yoksa iş açılmaz', ($j['ok'] ?? false) && $isSay() === 0 && $bag(101) === 'eslesti', json_encode($j, JSON_UNESCAPED_UNICODE));

echo "\n=== 2. Düzeltme ===\n";
$gunce = (int)$fb("SELECT COUNT(*) AS N FROM GUNCE")[0]['N'];
$j = pdz_post($form(1010, ['parti_no' => 'YENİ-ŞĞ', 'kasa_adeti' => 70, 'brut_kg' => 1000, 'dara_kg' => 99, 'aciklama2' => 'NOT']), ['admin' => false, 'perms' => [...$rol, 'ui.sebo.palet_duzelt']]);
ok('izinli rol kaydeder: tek iş, bağ «gönderimde», dara SEBO kuralıyla (70 × 1,8 + 25 = 151)', ($j['ok'] ?? false) && $isSay() === 1 && $bag(101) === 'gonderimde' && (float)$j['row']['dara_kg'] === 151.0 && (float)$j['row']['net_kg'] === 849.0,
    json_encode($j, JSON_UNESCAPED_UNICODE));
ok('listede «SEBO\'ya yazılıyor»', str_contains($j['row']['islem'], "SEBO'ya yazılıyor"));
sebo_pe_isle($db, [101], 1, true);
ok('beklerken eşleştirici eski SEBO değerini geri yazmaz', $pal(1010)['parti_no'] === 'YENİ-ŞĞ');
$sql("UPDATE sebo_kopru SET ajan_surum = '1.16.0' WHERE id = 1");
ok('eski köprü programında ekranda uyarı', str_contains(pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], 'köprü programı eski'));
$t = $ajan->tur();
$f = $fis(101); $d = $det(101)[0];
ok('SEBO başlığı + satırı yazıldı; USER_ACT SEBO yazımıyla', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1' && $f['PARTI_NO'] === 'YENİ-ŞĞ' && $f['ACIKLAMA2'] === 'NOT' && $f['USER_NAME'] === 'SEBOKUL1' && $f['USER_ACT'] === 'Degişti'
    && (int)$d['ADET'] === 70 && (float)$d['DARALI'] === 1000.0 && (float)$d['DARA'] === 151.0 && (float)$d['SAFI'] === 849.0, json_encode([$t['ozet'], $f, $d, array_slice($loglar, -3)], JSON_UNESCAPED_UNICODE));
ok('değişmeyen alanlar aynı; diğer fişlere dokunulmadı; GUNCE\'ye tek satır', (int)$f['BELGE_NO'] === 1101 && $f['ACIKLAMA'] === '375-430' && (int)$f['CARI_REF'] === 11 && (int)$d['STOK_REF'] === 21 && $fis(104)['USER_ACT'] === 'Eklendi'
    && (int)$fb('SELECT COUNT(*) AS N FROM GUNCE')[0]['N'] === $gunce + 1);
ok('sitede eşitlendi, bağ serbest', $tek('SELECT durum FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1') === SeboKayitDurumu::ESITLENDI && $bag(101) === 'eslesti');
$j = pdz_post($form(1010, ['aciklama2' => 'NOT-2']));
ok('ayna yenilenmeden ikinci düzeltme de kabul edilir (yalnız o alan)', ($j['ok'] ?? false) && array_keys(json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true)['degisen']) === ['aciklama2'], json_encode($j, JSON_UNESCAPED_UNICODE));
$ajan->tur(); $ajan->tur();
ok('SEBO → site dönüşünde değerler aynı', $fis(101)['ACIKLAMA2'] === 'NOT-2' && $pal(1010)['aciklama2'] === 'NOT-2' && $pal(1010)['parti_no'] === 'YENİ-ŞĞ' && (float)$pal(1010)['dara_kg'] === 151.0 && $bag(101) === 'eslesti');

echo "\n=== 3. Kart değişimi ===\n";
$j = pdz_post($form(1010, ['kasa_stok_id' => $KASA2, 'urun' => $kartAd($URUN2), 'urun_stok_id' => $URUN2]));
$ajan->tur();
$d = $det(101)[0];
ok('ürün + kasa SEBO kartına çevrildi, dara SEBO kartından (70 × 0,5 + 25 = 60)', (int)$d['STOK_REF'] === 22 && (int)$d['AMBALAJ_REF'] === 42 && (float)$d['AMB_DARA'] === 0.5 && (float)$d['DARA'] === 60.0 && (float)$d['SAFI'] === 940.0, json_encode([$j, $d], JSON_UNESCAPED_UNICODE));

echo "\n=== 4. Çakışma ===\n";
$ajan->tur();
pdz_post($form(1010, ['parti_no' => 'SİTE']));
$fb("UPDATE IHRACATPALET SET PARTI_NO = 'SEBO', USER_NAME = 'SEBOKUL2' WHERE REF = 101");
$ajan->tur(); $ajan->tur();
$g = pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'];
ok('aynı alan SEBO\'da da değiştiyse üstüne YAZILMAZ; bizde SEBO değeri + anlaşılır mesaj', $fis(101)['PARTI_NO'] === 'SEBO' && $pal(1010)['parti_no'] === 'SEBO' && $bag(101) === 'eslesti' && str_contains($g, '1101 numaralı palet fişi') && str_contains($g, 'Parti No'),
    json_encode([$fis(101)['PARTI_NO'], $pal(1010)['parti_no'], sebo_pdz_hatalar($db, 1)], JSON_UNESCAPED_UNICODE));
pdz_post($form(1010, ['aciklama2' => 'SİTE']));
$fb("UPDATE IHRACATPALET SET ACIKLAMA = 'SEBO-A', USER_NAME = 'SEBOKUL2' WHERE REF = 101");
$ajan->tur(); $ajan->tur();
ok('FARKLI alanlar değiştiyse iki değişiklik de kalır; eski hata mesajı kalkar', $fis(101)['ACIKLAMA'] === 'SEBO-A' && $fis(101)['ACIKLAMA2'] === 'SİTE' && $pal(1010)['aciklama1'] === 'SEBO-A' && $pal(1010)['aciklama2'] === 'SİTE' && sebo_pdz_hatalar($db, 1) === []);

echo "\n=== 5. Ekran izi ===\n";
$g = pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'];
$iz = preg_match('/data-id="' . $pid(1010) . '" data-iz="([0-9a-f]{12})"/', $g, $m) ? $m[1] : '';
$eskiForm = $form(1010, ['iz' => $iz, 'aciklama1' => 'ESKİ EKRAN']);
$fb("UPDATE IHRACATPALET SET PARTI_NO = 'SEBO-2', USER_NAME = 'SEBOKUL2' WHERE REF = 101");
$ajan->tur();
$j = pdz_post($eskiForm);
ok('pencere açıkken SEBO\'da değişen fişin üstüne eski değerler yazılmaz', $iz !== '' && !$j['ok'] && str_contains($j['error'], 'yenileyip') && $isSay() === 0, json_encode([$iz, $j], JSON_UNESCAPED_UNICODE));
$iz2 = preg_match('/data-id="' . $pid(1010) . '" data-iz="([0-9a-f]{12})"/', pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], $m) ? $m[1] : '';
$j = pdz_post($form(1010, ['iz' => $iz2, 'aciklama1' => 'YENİ EKRAN']));
$j2 = pdz_post($form(1010, ['iz' => (string)($j['row']['iz'] ?? ''), 'aciklama1' => 'YENİ EKRAN 2']));
ok('yenilenen satırla kaydedilir; dönen iz ile art arda düzeltilir', ($j['ok'] ?? false) && ($j2['ok'] ?? false) && $isSay() === 1, json_encode([$j, $j2], JSON_UNESCAPED_UNICODE));

echo "\n=== 6. Bekleyen iş ===\n";
$y = json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true);
ok('ajan almadan ikinci kaydetme tek işte birleşir (eski = SEBO değeri)', $y['degisen'] === ['aciklama' => ['eski' => 'SEBO-A', 'yeni' => 'YENİ EKRAN 2']], json_encode($y, JSON_UNESCAPED_UNICODE));
$j = pdz_post($form(1010, ['aciklama1' => 'SEBO-A']));
ok('SEBO\'daki değere dönülürse iş kalkar, bağ serbest', ($j['ok'] ?? false) && $isSay() === 0 && $bag(101) === 'eslesti');

echo "\n=== 7. Karışık palet ===\n";
$j = pdz_post($form(1021, ['brut_kg' => 700, 'aciklama1' => 'KARIŞIK']));
$ajan->tur();
$d = $det(102);
ok('ikinci satırdan düzeltme: satırın ürünü korunur, palet darası yeniden dağılır (300/1000 × 25 = 8)', ($j['ok'] ?? false) && (int)$d[1]['STOK_REF'] === 22 && (int)$d[0]['STOK_REF'] === 21 && (float)$d[1]['DARALI'] === 700.0
    && (float)$d[0]['DARA'] === 62.0 && (float)$d[1]['DARA'] === 126.0 && $fis(102)['ACIKLAMA'] === 'KARIŞIK', json_encode([$j, $d], JSON_UNESCAPED_UNICODE));
$j = pdz_post(['pf_action' => 'delete', 'id' => $pid(1021)]);
ok('karışık palette tek satır silinemez', !$j['ok'] && str_contains($j['error'], 'tek satır silinemez'));

echo "\n=== 8. Sil = SEBO'da İptal ===\n";
$ajan->tur();
$sil = $pid(1010); $rid = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 101');
$j = pdz_post(['pf_action' => 'delete', 'id' => $sil], ['admin' => false, 'perms' => $rol]);
ok('izinsiz rol silemez', !$j['ok'] && str_contains($j['error'], 'yetkiniz yok'));
$j = pdz_post(['pf_action' => 'delete', 'id' => $sil]);
ok('silinen fiş listeden hemen kalkar, SEBO\'ya yazılana dek satırı saklanır', ($j['sebo_iptal'] ?? false) && !str_contains(pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], 'data-id="' . $sil . '"') && $pal(1010) !== [], json_encode($j, JSON_UNESCAPED_UNICODE));
ok('iptal beklerken düzeltilemez', str_contains((string)(pdz_post($form(1010, ['aciklama1' => 'Z']))['error'] ?? ''), 'iptal ediliyor'));
$ajan->tur();
ok('SEBO\'da USER_ACT = İptal, satırları SEBO tetikleyicisi sildi, kayıt durur', $fis(101)['USER_ACT'] === 'İptal' && $det(101) === [] && !str_contains(pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], 'data-id="' . $sil . '"'));
$ajan->tur();
ok('iptal aynadan gelince bizdeki palet kalkar; önceki hâli saklanır', $bag(101) === 'iptal' && (int)$tek('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?', [$rid]) === 0
    && str_contains((string)$tek('SELECT onceki_yerel FROM sebo_palet_bag WHERE sebo_ref = 101'), '"kasa_adeti"'), $bag(101));
pdz_post(['pf_action' => 'delete', 'id' => $pid(1040)]);
$fb('UPDATE IHRACATPALET SET YUKLEME_REF = 901 WHERE REF = 104');
$ajan->tur(); $ajan->tur();
ok('silinirken SEBO\'da araca yüklendiyse iptal edilmez, fiş listeye geri gelir + mesaj', $fis(104)['USER_ACT'] !== 'İptal' && count($det(104)) === 1 && sebo_pdz_gizli_kayitlar($db) === [] && str_contains(implode(' ', sebo_pdz_hatalar($db, 1)), 'araca yüklenmiş'),
    json_encode(sebo_pdz_hatalar($db, 1), JSON_UNESCAPED_UNICODE));

echo "\n=== 9. Araca yüklenmiş ===\n";
$j = pdz_post($form(1030, ['aciklama1' => 'Z']));
ok('araca yüklenmiş fiş düzeltilemez', !$j['ok'] && str_contains($j['error'], 'araca yüklenmiş'), json_encode($j, JSON_UNESCAPED_UNICODE));

echo "\n=== 10. Yazıcı ===\n";
$yz = ajan_yazici('palet_duzelt', $fbAyar);
$yuk = static fn(array $ek): array => $ek + ['islem' => 'duzelt', 'hedef_ref' => 102, 'belge_no' => 1102, 'user_name' => 'SEBOKUL1', 'degisen' => [], 'satirlar' => [1020, 1021], 'detay' => []];
$once = [$fis(102), $det(102)];
$e = $hata(fn() => $yz->yaz($yuk(['degisen' => ['aciklama' => ['eski' => 'KARIŞIK', 'yeni' => 'YARIM']], 'detay' => [1020 => ['adet' => ['eski' => '30', 'yeni' => '31']]]]), static function (): void { throw new RuntimeException('ağ koptu'); }));
ok('site rezervi almazsa hiçbir şey yazılmaz', $e === 'ağ koptu' && [$fis(102), $det(102)] === $once, $e);
ok('satır kümesi SEBO\'da değiştiyse yazılmaz', str_contains($hata(fn() => $yz->yaz($yuk(['satirlar' => [1020], 'degisen' => ['aciklama' => ['eski' => 'KARIŞIK', 'yeni' => 'X']]]), static function (): void {})), 'Ürün satırları'));
ok('listede olmayan alan (belge no, şube) reddedilir', str_contains($hata(fn() => $yz->yaz($yuk(['degisen' => ['belge_no' => ['eski' => '1', 'yeni' => '2']]]), static function (): void {})), 'düzeltilemez') && [$fis(102), $det(102)] === $once);

echo "\n=== 11. Canlı öncesi inceleme kusurları ===\n";
foreach (range(105, 110) as $r) foreach ([$pf($r), $pd($r * 10, $r), "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_ACT) VALUES ('PF', $r, 'Eklendi')"] as $q) $fb(rtrim($q, ";\n"));
$ajan->tur();
ok('ek fişler geldi', $bag(105) === 'eslesti' && $bag(110) === 'eslesti');
$sonYuk = static fn(): array => json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true);

// a) yalnız bizde kalan eski düzeltme + adı değişen kart, ilgisiz bir düzeltmeyle SEBO'ya gitmez
$sql('UPDATE loading_pallets SET brut_kg = 750 WHERE id = ?', [$pid(1050)]);
$sql('UPDATE cari_kartlar SET unvan = ? WHERE id = ?', ['YENİ ÜNVAN', $MUS]);
$j = pdz_post($form(1050, ['aciklama2' => 'TEK ALAN']));
ok('yalnız değiştirilen alan yüke girer (yerel kilo farkı ve kart adı değişikliği gitmez)', ($j['ok'] ?? false) && $sonYuk()['degisen'] === ['aciklama2' => ['eski' => '', 'yeni' => 'TEK ALAN']] && $sonYuk()['detay'] === [], json_encode([$j, $sonYuk()], JSON_UNESCAPED_UNICODE));
$ajan->tur();
ok("yazıldıktan sonra kayıt SEBO'nun değerlerine döner; SEBO kilosu değişmedi", (float)$det(105)[0]['DARALI'] === 900.0 && (float)$pal(1050)['brut_kg'] === 900.0 && $pal(1050)['firma'] === 'YENİ ÜNVAN' && $fis(105)['ACIKLAMA2'] === 'TEK ALAN', json_encode($pal(1050), JSON_UNESCAPED_UNICODE));
$sql('UPDATE cari_kartlar SET unvan = ? WHERE id = ?', [$MUSAD, $MUS]);
$db->exec("UPDATE sebo_palet_bag SET kaynak_ozet = 'x' WHERE sebo_ref = 105"); sebo_pe_isle($db, [105], 1, true);

// b) sonuç kaybolur, iptal önce aynadan gelir → fiş yine de kalkar
$j = pdz_post(['pf_action' => 'delete', 'id' => $pid(1060)]);
$rid6 = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 106');
$is6 = (int)$tek("SELECT son_is_id FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1");
ok('silinmesi beklenen fiş yeni araç yüklemesine seçilemez', str_contains((static function () use ($db): string { require_once $GLOBALS['ROOT'] . '/config/yerel_yukleme.php'; return yy_uygun_kosul($db)[0]; })(), 'r.id NOT IN (' . $rid6 . ')'));
$kayipSonuc = true;
try { $ajan->tur(); } catch (AjanSiteHatasi) { }
$kayipSonuc = false;
$ajan->tur();   // iptal aynaya düşer, bağ hâlâ gönderimde
ok('sonuç kayıp: SEBO iptal etti, bağ «gönderimde» bekliyor', $fis(106)['USER_ACT'] === 'İptal' && $bag(106) === 'gonderimde', $bag(106));
$sql('UPDATE sebo_sync_jobs SET kilit_zamani = ? WHERE id = ?', ['2026-01-01 00:00:00', $is6]);
$ajan->tur(); $ajan->tur();
ok('kontrol sonucu gelince iptal uygulanır, paletler kalkar', $bag(106) === 'iptal' && (int)$tek('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?', [$rid6]) === 0,
    json_encode([$bag(106), $sql('SELECT durum, hata_ozet FROM sebo_sync_jobs WHERE id = ?', [$is6])->fetch(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE));

// c) anahtar kapatılınca bekleyen işler bırakılır
pdz_post(['pf_action' => 'delete', 'id' => $pid(1070)]);
pdz_post($form(1080, ['parti_no' => 'BEKLEYEN']));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);
ok("anahtar kapanınca bekleyen işler iptal, fiş geri görünür, değerler SEBO'daki, kullanıcı uyarılır", $isSay() === 0 && sebo_pdz_gizli_kayitlar($db) === [] && $bag(107) === 'eslesti' && $bag(108) === 'eslesti'
    && $pal(1080)['parti_no'] === 'P-108' && str_contains(implode(' ', sebo_pdz_hatalar($db, 1)), 'yazmayı kapattı'), json_encode([$isSay(), $bag(107), $bag(108), sebo_pdz_hatalar($db, 1)], JSON_UNESCAPED_UNICODE));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '1'], 1);
$ajan->tur();
ok("yeniden açılınca unutulmuş iş SEBO'ya gitmez", $fis(107)['USER_ACT'] === 'Eklendi' && $fis(108)['PARTI_NO'] === 'P-108');

// d) eşleştirici kapalı → SEBO'ya yazılmaz (sonucu işleyecek kimse yok)
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
ok('eşleştirici kapalıyken yazma da kapalıdır', !sebo_pdz_acik($db));
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);

// e) kullanıcının elle kilitlediği fiş
$sql("UPDATE loading_records SET durum = 'yuklendi', locked_by = 1, locked_at = '2026-12-20 10:00:00' WHERE id = ?", [(int)$pal(1090)['loading_record_id']]);
$j = pdz_post($form(1090, ['parti_no' => 'KİLİTLİ']), ['perms' => ['records.unlock']]); $j2 = pdz_post(['pf_action' => 'delete', 'id' => $pid(1090)], ['perms' => ['records.unlock']]);
ok('elle kilitlenmiş fiş kilidi açılmadan düzeltilemez / silinemez', !$j['ok'] && !$j2['ok'] && str_contains($j['error'], 'elle kilitlenmiş') && str_contains($j2['error'], 'elle kilitlenmiş'), json_encode([$j, $j2], JSON_UNESCAPED_UNICODE));

siparis_test_bitir();
