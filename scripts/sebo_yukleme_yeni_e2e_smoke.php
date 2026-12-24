<?php
// =========================================================
// scripts/sebo_yukleme_yeni_e2e_smoke.php — Yükleme Planları'nda açılan araç yükleme fişi → SEBO, uçtan uca (v708; config/sebo_yukleme_yeni.php)
//   GERÇEK record_create / record_edit / record_delete → kuyruk → GERÇEK ajan + SeboYuklemeYazici → sentetik Firebird → ayna → devir (tek satır).
//   1 kapılar · 2 aç · 3 devir · 4 yazılmadan düzenle / sil · 5 yazılamadı · 6 sınır · 7 statik. pdo_firebird / isql-fb yoksa ATLANIR (çıkış 0).
// =========================================================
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

echo "=== 1. Kapılar ===\n";
ok('kurulum: ayna 6 palet fişi, sentetik SEBO hatasız', trim($cikti) === '' && $say('sebo_palet_bag') === 6 && sebo_yn_hazir($db), $goster([$cikti, $say('sebo_palet_bag'), array_slice($loglar, -3)]));
ok('anahtar varsayılan kapalı; tek başına açılamaz', sebo_gonderim_ayar_varsayilan()['yukleme_oto'] === '0' && str_contains($hata(static fn() => sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'yukleme_oto' => '1'], 1)), 'önce'));
$n = $say('loading_records');
$g = $ac([101]);
$y0 = $sonYuk();
ok('kapalıyken fiş yalnız bizde açılır, iş yok', $say('loading_records') === $n + 1 && $kuyruk() === 0 && $say('sebo_yukleme_yeni') === 0, $metin($g));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'yukleme_acik' => '1', 'duzeltme_acik' => '1', 'yukleme_oto' => '1'], 1);
$n = $say('loading_records');
$g = $ac([104, 105]);
ok('depo eşlemesi yoksa anlaşılır mesaj', $say('loading_records') === $n && str_contains((string)$g['govde'], 'Depo SEBO'), $metin($g));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('depo', '61', 61, '', 'SEBO 61')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('depo', '61', 'depolar', ?, 1)", [$DEPO]);
$g = $ac([104, 105]);
ok('SEBO kullanıcısı eşlenmemişse fiş AÇILMAZ, paletler serbest', $say('loading_records') === $n && $durum(104) !== 'yuklendi' && str_contains($metin($g) . $g['govde'], 'SEBO karşılığı yok') && $say('sebo_yukleme_gonderimleri') === 0, $goster([$say('loading_records') - $n, $durum(104), $say('sebo_yukleme_gonderimleri'), str_contains((string)$g['govde'], 'SEBO karşılığı yok'), preg_match_all('/flash flash-error[^>]*>(.*?)<\/div>/s', (string)$g['govde'], $m) ? $m[1] : null]));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$g = $ac([104, 105], [], ['admin' => false]);
ok('gönderme izni olmayan rol açamaz', $say('loading_records') === $n && str_contains((string)$g['govde'], 'gönderme yetkiniz yok'), $metin($g));
$g = $ac([104, 105], ['on_plaka' => '']);
ok('plaka boşsa anlaşılır mesaj', $say('loading_records') === $n && str_contains((string)$g['govde'], 'Plaka boş'), $metin($g));
$g = $ac([104, 105], ['firma' => 'EŞLENMEMİŞ FİRMA']);
ok('eşlenmemiş firma: fiş açılmaz', $say('loading_records') === $n && str_contains((string)$g['govde'], 'Firma SEBO'), $metin($g));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'perms' => $perm]);
ok('form: Firma ve Nakliye Şirketi eşlenmiş cari kartlardan yazarak seçilir', preg_match('/<select name="firma" data-arama>.*?ÖRNEK İHRACAT LTD/s', $g['govde']) === 1 && preg_match('/<select name="nakliye_sirketi" data-arama>.*?ÖRNEK NAKLİYAT/s', $g['govde']) === 1, $metin($g));

echo "\n=== 2. Aç → SEBO ===\n";
$g = $ac([104, 105], [], ['admin' => false, 'perms' => [...$perm, 'ui.sebo.yukleme_gonder']]);
$y1 = $sonYuk();
ok('izinli rol açar: tek iş, paletler kilitli, rozet «yazılıyor»', $kuyruk() === 1 && $durum(104) === 'yuklendi' && (sebo_yn_rozetler($db, [$y1])[$y1][0] ?? '') === "SEBO'ya yazılıyor", $metin($g));
$t = $ajan->tur();
$yk = $fb('SELECT * FROM IHRACATYUKLEME');
$yd = $fb('SELECT * FROM IHRACATYUKLEMEDETAY ORDER BY SATIR_NO');
$b = $yk[0] ?? [];
ok('SEBO\'da tek yükleme: başlık, satırlar, numara sayaçtan, sayaç ilerledi', count($yk) === 1 && (int)$b['BELGE_NO'] === 700 && $b['PARTI_NO'] === 'YÜK-1' && (int)$b['CARI_REF'] === 11 && (int)$b['NAKLIYATCI_REF'] === 12 && $b['PLAKA'] === '34ABC123' && $b['DORSE'] === '34DRS12'
    && $b['SOFOR'] === 'ÖRNEK ŞOFÖR' && $b['ACIKLAMA'] === 'GÜMRÜK NOTU' && (int)$b['DEPO_REF'] === 61 && (int)$b['SUBE_REF'] === 51 && (int)$b['PALET'] === 2 && (int)$b['ADET'] === 120 && (int)$b['SAFI'] === 1534 && $b['USER_NAME'] === 'SEBOKUL1'
    && array_map(static fn(array $d): int => (int)$d['PALETFISI_REF'], $yd) === [104, 105] && (int)$fis(104)['YUKLEME_REF'] === (int)$b['REF'] && $fb('SELECT DEGER FROM PARAMS WHERE REF = 2')[0]['DEGER'] === '701', $goster([$t['ozet'], $yk, $yd, array_slice($loglar, -4)]));

echo "\n=== 3. Devir ===\n";
$ref = (int)($b['REF'] ?? 0);
if (syk_sebo_ref($db, $y1) === null) $ajan->tur();
ok('aynı kayıt SEBO yüklemesinin başlığı oldu; yerel bağ kalktı, kilitler SEBO kilidinde', syk_sebo_ref($db, $y1) === $ref && !yy_baslik_mi($db, $y1) && $say('yerel_yukleme_palet', 'yukleme_record_id = ?', [$y1]) === 0
    && $say('sebo_yukleme_kilit', 'yukleme_sebo_ref = ?', [$ref]) === 2 && $durum(104) === 'yuklendi' && count(syk_palet_kayitlari($db, $y1)) === 2, $goster([syk_sebo_ref($db, $y1), $ref, array_slice($loglar, -3)]));
$pl = sebo_ye_plan_anahtarlari($db, 50, 0, static fn(): array => ['', []], '2026-12-01');
ok('listede tek satır (SEBO), iki kez görünmez', in_array(['k' => 'S', 'id' => $ref], $pl['anahtarlar'], true) && !in_array(['k' => 'R', 'id' => $y1], $pl['anahtarlar'], true), $goster($pl));
$ajan->tur();
ok('telefon SEBO\'ya ayrıca yazıldı', $fb("SELECT SOFOR_TEL FROM IHRACATYUKLEME WHERE REF = $ref")[0]['SOFOR_TEL'] === '0500 000 00 00' && $say('sebo_duzeltmeler') === 1, $goster(array_slice($loglar, -4)));
$ajan->tur();
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => (string)$ref], 'perms' => $perm]);
ok('Kayıt Görünümü aynı kayıtla açılır; yerel alan (Alıcı) korunur, ikinci başlık açılmaz', $say('sebo_yukleme_kayit') === 1 && $tek('SELECT alici FROM loading_records WHERE id = ?', [$y1]) === 'ALICI A' && $tek('SELECT telefon FROM loading_records WHERE id = ?', [$y1]) === '0500 000 00 00', $metin($g));
$fb("UPDATE IHRACATYUKLEME SET USER_ACT = 'İptal' WHERE REF = $ref");
$ajan->tur(); $ajan->tur();
ok('SEBO\'da iptal edilince paletler yüklemeden ÖNCEKİ hâline döner', $durum(104) !== 'yuklendi' && $durum(105) !== 'yuklendi' && $say('sebo_yukleme_kilit') === 0, $goster([$durum(104), $durum(105), array_slice($loglar, -3)]));

echo "\n=== 4. Yazılmadan düzenle / sil ===\n";
$g = $ac([104, 105], ['parti_no' => 'YÜK-2', 'telefon' => '']);
$y2 = $sonYuk();
$duz = static fn(int $id, array $refler, array $ek = []): array => $istek('record_edit.php', $ek + ['id' => (string)$id, 'tarih' => '2026-12-22', 'firma' => 'ÖRNEK İHRACAT LTD', 'urun' => '', 'parti_no' => 'YÜK-2B', 'on_plaka' => '34 ABC 123', 'palet_fisleri' => $fisler(...$refler)], ['get' => ['id' => (string)$id]]);
$g = $duz($y2, [105, 106]);
ok('kuyruktayken düzenlenir: tek iş, çıkan palet serbest', $kuyruk() === 1 && $durum(104) !== 'yuklendi' && $durum(106) === 'yuklendi', $metin($g));
$ajan->tur(); $ajan->tur();
$yk = $fb("SELECT * FROM IHRACATYUKLEME WHERE PARTI_NO STARTING WITH 'YÜK-2'");
ok('SEBO\'ya yalnız son hâli yazılır', count($yk) === 1 && $yk[0]['PARTI_NO'] === 'YÜK-2B' && $yk[0]['TARIH'] === '2026-12-22' && (int)$fis(104)['YUKLEME_REF'] === 0 && (int)$fis(106)['YUKLEME_REF'] === (int)$yk[0]['REF'], $goster([$yk, array_slice($loglar, -3)]));
$g = $ac([104], ['parti_no' => 'YÜK-3', 'telefon' => '']);
$y3 = $sonYuk();
$g = $istek('record_delete.php', ['id' => (string)$y3]);
ok('silinince iş iptal, paletler serbest, SEBO\'ya yazılmaz', $say('loading_records', 'id = ?', [$y3]) === 0 && $kuyruk() === 0 && $durum(104) !== 'yuklendi' && $say('sebo_yukleme_yeni', 'loading_record_id = ?', [$y3]) === 0, $metin($g));

echo "\n=== 5. Yazılamadı ===\n";
$g = $ac([104], ['parti_no' => 'YÜK-4', 'telefon' => '']);
$y4 = $sonYuk();
$fb('UPDATE IHRACATPALETDETAY SET ADET = 61 WHERE BELGE_REF = 104');   // SEBO'da palet fişi o arada değişti
$ajan->tur();
$h = implode(' ', sebo_yn_hatalar($db, 1));
ok('fiş bizde kalır, neden söylenir, rozet «yazılamadı»', yy_baslik_mi($db, $y4) && str_contains($h, 'YÜK-4') && str_contains($h, 'değişmiş') && (sebo_yn_rozetler($db, [$y4])[$y4][0] ?? '') === "SEBO'ya yazılamadı"
    && $tek('SELECT sebo_ref FROM yerel_yukleme_kayit WHERE loading_record_id = ?', [$y4]) === null && $fb("SELECT COUNT(*) AS N FROM IHRACATYUKLEME WHERE PARTI_NO = 'YÜK-4'")[0]['N'] == 0, $goster([$h, array_slice($loglar, -3)]));
$fb('UPDATE IHRACATPALETDETAY SET ADET = 60 WHERE BELGE_REF = 104');
$g = $duz($y4, [104], ['parti_no' => 'YÜK-4']);
$kayipSonuc = true; $ajan->tur(); $kayipSonuc = false;
ok('sonuç yanıtı kaybolsa da yükleme SEBO aynasından gelince devredilir', syk_sebo_ref($db, $y4) !== null, $goster([sebo_yn_engel($db, $y4), $metin($g)]));
$ajan->tur(); $ajan->tur(); $ajan->tur();
ok('yeniden gönderildi, kayıp yanıt çift yükleme açmaz, devredildi', $fb("SELECT COUNT(*) AS N FROM IHRACATYUKLEME WHERE PARTI_NO = 'YÜK-4'")[0]['N'] == 1 && syk_sebo_ref($db, $y4) !== null && sebo_yn_hatalar($db, 1) === [], $goster([sebo_yn_fis($db, $y4)['durum'] ?? null, array_slice($loglar, -5)]));

$g = $ac([103], ['parti_no' => 'YÜK-6', 'telefon' => '']);
$y6 = $sonYuk();
$db->exec("CREATE TRIGGER t_devir_engel BEFORE INSERT ON sebo_yukleme_kayit BEGIN SELECT RAISE(ABORT, 'deneme'); END");
$ajan->tur(); $ajan->tur();
ok('devir hatası köprüyü ve kilit eşitlemeyi durdurmaz; fiş beklerken düzenlenemez', yy_baslik_mi($db, $y6) && sebo_yn_engel($db, $y6) !== null && $durum(103) === 'yuklendi', $goster(array_slice($loglar, -4)));
$fb("UPDATE IHRACATYUKLEME SET USER_ACT = 'İptal' WHERE PARTI_NO = 'YÜK-6'");
$db->exec('DROP TRIGGER t_devir_engel');
$ajan->tur(); $ajan->tur();
ok('devredilmeden SEBO\'da iptal edilen yükleme bizde kilitli kalmaz', !yy_baslik_mi($db, $y6) && $durum(103) !== 'yuklendi', $goster([$durum(103), array_slice($loglar, -4)]));

echo "\n=== 5b. SEBO görünümü olmayan kullanıcı ===\n";
$rol = ['admin' => false, 'perms' => [...$perm, 'ui.sebo.yukleme_gonder', 'records.loading.read', 'records.loading.edit', 'records.loading.delete', 'records.delete']];
$sebo2 = (int)syk_sebo_ref($db, $y2);
$bak = static fn(string $dosya, array $get): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => $dosya, 'get' => $get] + $rol);
$g = $bak('record_view.php', ['sebo' => (string)$sebo2]);
ok('kendi yüklemesi SEBO\'ya yazılınca da açılır', $sebo2 > 0 && (string)$g['hata'] === '' && str_contains((string)$g['govde'], 'YÜK-2B'), $metin($g));
$db->exec("INSERT INTO sebo_yukleme_kayit (sebo_ref, loading_record_id, olusturma) VALUES (555001, 555001, '2026-12-01')");
$g = $bak('record_view.php', ['sebo' => '555001']);
ok('SEBO\'da açılmış yükleme ona kapalı kalır', str_contains($g['hata'] . $g['govde'], 'görme yetkiniz yok'), $metin($g));
$db->exec('DELETE FROM sebo_yukleme_kayit WHERE sebo_ref = 555001');
$g = $bak('records.php', ['baslangic' => '2026-12-01']);
ok('listesinde görünür, SEBO sütunu yazıldığını söyler', str_contains((string)$g['govde'], 'YÜK-2B') && str_contains((string)$g['govde'], "SEBO&#039;da · "), $metin($g));
$g = $duz($y2, [105, 106], ['yerel_form' => '1', 'alici' => 'KAYBOLMASIN']);
ok('yükleme form açıkken SEBO\'ya yazıldıysa kaydetme sessizce kaybolmaz', str_contains($metin($g), 'Siz düzenlerken'), $metin($g));
$n = $say('loading_records');
$g = $ac([103], ['parti_no' => 'YÜK-7', 'tarih' => '2026-09-01']);
ok('eşleme başlangıcından önceki tarih reddedilir', $say('loading_records') === $n && str_contains((string)$g['govde'], 'başlangıcından'), $metin($g));
$g = $ac([103], ['parti_no' => 'YÜK-7', 'telefon' => '']);
$y7 = $sonYuk();
$g = $bak('record_view.php', ['id' => (string)$y7]);
ok('yazılmamış yüklemede Sil düğmesi var', str_contains((string)$g['govde'], 'record_delete.php?id=' . $y7), $metin($g));
$g = $istek('record_delete.php', ['id' => (string)$y7]);
ok('silinir, palet serbest', $say('loading_records', 'id = ?', [$y7]) === 0 && $durum(103) !== 'yuklendi' && $kuyruk() === 0, $metin($g));

echo "\n=== 6. Sınır ve kapatma ===\n";
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '1'], 1);
$g = $ac([103], ['parti_no' => 'YÜK-5', 'telefon' => '']);
$y5 = $sonYuk();
ok('günlük sınır dolunca fiş bizde açılır, gönderilmez', yy_baslik_mi($db, $y5) && $kuyruk() === 0 && str_contains(implode(' ', sebo_yn_hatalar($db, 1)), 'sınırı doldu'), $metin($g));
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '0', 'yukleme_acik' => '0'], 1);
ok('araç yükleme gönderimi kapanınca kendiliğinden gönderim de kapanır', sebo_gonderim_ayar($db)['yukleme_oto'] === '0');
$g = $duz($y5, [103], ['parti_no' => 'YÜK-5']);
ok('kapalıyken kaydetmek bekleyen taslağı kaldırır, fiş bizde kalır', yy_baslik_mi($db, $y5) && sebo_yn_fis($db, $y5) === null && $say('sebo_yukleme_yeni', 'loading_record_id = ?', [$y5]) === 0, $metin($g));

echo "\n=== 7. Statik ===\n";
$k = (string)file_get_contents($ROOT . '/sebo_gonderim_kaydet.php');
ok('SEBO Gönderim ekranı bu yüklemeleri düzenleyemez / silemez', substr_count($k, 'sebo_yn_kayit($pdo, $id) !== null') === 2);
ok('tablo yalnız ekleyici', !preg_match('/\b(ALTER|DROP|FOREIGN)\b/', implode('', sebo_yn_tablolar())));
siparis_test_bitir();
