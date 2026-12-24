<?php
// scripts/_sebo_yukleme_e2e_kur.php — sebo_yukleme_yeni_e2e_smoke + sebo_yukleme_palet_e2e_smoke ORTAK kurulumu:
// _sebo_palet_e2e_kur.php + sentetik SEBO'da araç yükleme tabloları (gerçek tetikleyici mantığı) + kayıt ekranı yardımcıları.
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

// --- Sentetik SEBO'ya araç yükleme tabloları (gerçek şemadaki kolonlar + tetikleyiciler) ---
file_put_contents($GEC . '/yuk.sql', "CONNECT '$fdb';\nDROP TABLE IHRACATYUKLEMEDETAY;\nCOMMIT;\nCREATE GENERATOR GEN_IHRACATYUKLEME;\nCREATE GENERATOR GEN_IHRACATYUKLEMEDETAY;\n"
    . "CREATE TABLE IHRACATYUKLEME (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE NOT NULL, BELGE_NO NUMERIC(6,0) NOT NULL, PARTI_NO VARCHAR(15), CARI_REF INTEGER NOT NULL, PALET NUMERIC(6,0), ADET NUMERIC(6,0), DARALI NUMERIC(12,4),"
    . " DARA NUMERIC(12,4), SAFI NUMERIC(12,4), NAKLIYATCI_REF INTEGER, PLAKA VARCHAR(20), DORSE VARCHAR(20), SOFOR VARCHAR(20), SOFOR_TEL VARCHAR(20), SOFOR_NOT VARCHAR(100), NOTLAR BLOB SUB_TYPE 1, ACIKLAMA VARCHAR(100), ACIKLAMA2 VARCHAR(100),"
    . " DEPO_REF INTEGER, DOV_REF INTEGER, DOV_KURU NUMERIC(12,6), FTR_REF INTEGER, SUBE_REF INTEGER, BEK_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\n"
    . "CREATE TABLE IHRACATYUKLEMEDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, SATIR_NO SMALLINT, STOK_REF INTEGER, AMBALAJ_REF INTEGER, PALET_REF INTEGER, PALETFISI_REF INTEGER, ADET NUMERIC(6,0), DARALI NUMERIC(12,0),"
    . " DARA NUMERIC(12,0), PLT_DARA NUMERIC(6,4), AMB_DARA NUMERIC(6,4), SAFI NUMERIC(12,0), ACIKLAMA VARCHAR(100));\nCOMMIT;\nSET TERM ^ ;\n"
    . "CREATE TRIGGER YUK_AI0 FOR IHRACATYUKLEME ACTIVE AFTER INSERT POSITION 0 AS BEGIN"
    . " UPDATE IHRACATPALET P SET P.YUKLEME_REF = NEW.REF WHERE P.REF IN (SELECT PALETFISI_REF FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = NEW.REF);"
    . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('AY', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); END^\n"
    . "CREATE TRIGGER YUK_AU0 FOR IHRACATYUKLEME ACTIVE AFTER UPDATE POSITION 0 AS BEGIN IF (NEW.USER_ACT = 'İptal') THEN DELETE FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = OLD.REF;"
    . " UPDATE IHRACATPALET P SET P.YUKLEME_REF = NEW.REF WHERE P.REF IN (SELECT PALETFISI_REF FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = NEW.REF);"
    . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('AY', OLD.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); END^\n"
    . "CREATE TRIGGER YUKD_BI FOR IHRACATYUKLEMEDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (COALESCE(NEW.REF, 0) <= 0) THEN NEW.REF = GEN_ID(GEN_IHRACATYUKLEMEDETAY, 1); END^\n"
    . "CREATE TRIGGER YUKD_BD0 FOR IHRACATYUKLEMEDETAY ACTIVE BEFORE DELETE POSITION 0 AS BEGIN UPDATE IHRACATPALET P SET P.YUKLEME_REF = NULL WHERE P.REF = OLD.PALETFISI_REF; END^\nSET TERM ; ^\n"
    . $pf(105) . $pd(1050, 105) . $pf(106) . $pd(1060, 106)
    . "UPDATE IHRACATPALET SET YUKLEME_REF = NULL WHERE REF = 103;\nINSERT INTO PARAMS VALUES (2, 'ARAC_YUKLEME_NO', 51, '700');\nSET GENERATOR GEN_IHRACATYUKLEME TO 900;\nSET GENERATOR GEN_IHRACATYUKLEMEDETAY TO 9000;\nCOMMIT;\n");
unset($oku, $kaynak, $ajan);
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/yuk.sql') . ' 2>&1');
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboYuklemeKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    public function yuklemeGunce(int $sonra, int $limit): array { return $this->o->yuklemeGunce($sonra, $limit); }
    public function yuklemeBasliklarAralik(int $sonra, int $limit): array { return $this->o->yuklemeBasliklarAralik($sonra, $limit); }
    public function yuklemeBasliklarRef(array $refler): array { return $this->o->yuklemeBasliklarRef($refler); }
    public function yuklemeDetaylar(array $belgeRefler): array { return $this->o->yuklemeDetaylar($belgeRefler); }
};
$ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum2.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
    SeboPaletYazici::dbAdi($fbAyar), static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $fbAyar));

// --- Kayıt ekranlarının istediği site kolonları + eşlemeler ---
foreach (['bolge', 'gumruk', 'sofor_adi', 'fatura_no', 'casus_no', 'on_plaka', 'arka_plaka', 'nakliye_sirketi', 'telefon', 'alici', 'etiket', 'urun_cesidi', 'ulasim', 'gidecek_ulke', 'cikis_nedeni', 'revision_reason'] as $k) $db->exec("ALTER TABLE loading_records ADD COLUMN $k TEXT NOT NULL DEFAULT ''");
foreach (['brand TEXT NULL', 'nakliye_bedeli REAL NOT NULL DEFAULT 0', 'avans REAL NOT NULL DEFAULT 0', 'urun_sahibi_id INT NULL', 'created_by INT NULL', 'created_at TEXT NULL', 'updated_at TEXT NULL'] as $k) $db->exec("ALTER TABLE loading_records ADD COLUMN $k");
$db->exec("ALTER TABLE loading_pallets ADD COLUMN urun_cesidi TEXT NOT NULL DEFAULT ''");
foreach (['ALTER TABLE material_definitions ADD COLUMN unit_dara_kg REAL NOT NULL DEFAULT 0', 'ALTER TABLE material_definitions ADD COLUMN max_pallet_count INT NULL',
    'CREATE TABLE material_stock_movements (id INTEGER PRIMARY KEY AUTOINCREMENT, source_type TEXT, source_id INT)'] as $q) { try { $db->exec($q); } catch (PDOException) {} }
$sql("UPDATE cari_kartlar SET unvan = 'ÖRNEK İHRACAT LTD' WHERE id = ?", [$MUS]);
$sql("UPDATE cari_kartlar SET unvan = 'ÖRNEK NAKLİYAT' WHERE id = ?", [$URT]);
/** Kayıt ekranları için tek istek (scripts/_cari_istek.php; Palet Fişleri çalıştırıcısı bu sayfaları yükleyemez). */
function cari_t_istek(array $spec): array
{
    global $STOK_T_DB, $ROOT;
    $spec += ['get' => [], 'post' => [], 'server' => [], 'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('CARI_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_cari_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@CARI@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 9), true);
    return is_array($r) ? ['govde' => substr($c, 0, $p) . $r['govde']] + $r : ['govde' => $c, 'kod' => 0, 'flash' => null, 'hata' => 'çözülemedi'];
}
$perm = ['records.read', 'records.edit', 'records.delete', 'records.unlock', 'records.loading.read', 'records.loading.edit', 'records.loading.create', 'records.loading.delete'];
$istek = static fn(string $dosya, array $post, array $ek = []): array => cari_t_istek($ek + ['on_yukle' => ['role_data_scope.php'], 'dosya' => $dosya, 'post' => $post + ['csrf' => 'test-csrf-belirteci'], 'perms' => $perm]);
$fisler = static fn(int ...$refler): array => array_map(static fn(int $r): string => (string)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = ?', [$r]), $refler);
$ac = static fn(array $refler, array $ek = [], array $spec = []): array => $istek('record_create.php', $ek + ['tarih' => '2026-12-21', 'firma' => 'ÖRNEK İHRACAT LTD', 'urun' => '', 'parti_no' => 'YÜK-1', 'on_plaka' => '34 ABC 123', 'arka_plaka' => '34 DRS 12',
    'sofor_adi' => 'ÖRNEK ŞOFÖR', 'telefon' => '0500 000 00 00', 'nakliye_sirketi' => 'ÖRNEK NAKLİYAT', 'etiket' => 'GÜMRÜK NOTU', 'alici' => 'ALICI A', 'palet_fisleri' => $fisler(...$refler)], $spec);
$say = static fn(string $t, string $w = '1 = 1', array $p = []): int => (int)$tek("SELECT COUNT(*) FROM $t WHERE $w", $p);
$sonYuk = static fn(): int => (int)$tek('SELECT MAX(loading_record_id) FROM yerel_yukleme_kayit');
$kuyruk = static fn(): int => $say('sebo_sync_jobs', "modul = 'arac_yukleme' AND durum = 'kuyrukta'");
$durum = static fn(int $ref): string => (string)$tek('SELECT durum FROM loading_records WHERE id = ?', [(int)$fisler($ref)[0]]);
$goster = static fn($x): string => mb_substr((string)json_encode($x, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 1500);
$metin = static fn(array $g): string => $g['hata'] . ' ' . json_encode($g['flash'], JSON_UNESCAPED_UNICODE) . ' ' . (preg_match_all('/flash flash-error[^>]*>(.*?)<\/div>/s', (string)$g['govde'], $m) ? trim(strip_tags(implode(' ', $m[1]))) : '');
$ajan->tur();
