<?php
// =========================================================
// scripts/sebo_kasa_fis_e2e_smoke.php — Kasa Fişleri ↔ SEBO kasa tahsil / tediye fişi, uçtan uca (v719; config/sebo_stok_giris.php motoru + config/sebo_kasa_fis.php)
//   GERÇEK kasa_kaydet / sebo_kasa_fis_kaydet / kasa_fisleri / kasa_tanimlari → kuyruk → GERÇEK ajan + SeboKasaYazici → sentetik Firebird → kasa aynası → bizim hareket.
//   1 kapılar ve ayarlar · 2 SEBO'dan bize · 3 SEBO'da düzeltme / iptal / silme · 4 bekleyenler · 5 bizden SEBO'ya · 6 iptal · 7 hata ve belirsizlik · 8 ekran · 9 yük. pdo_firebird / isql-fb yoksa ATLANIR.
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';
require_once $ROOT . '/config/kasa_core.php';

unset($oku, $kaynak, $ajan);
/** SEBO programının kasa kaydı (tetikleyiciler gerçek programdakiyle aynı işi yapar). */
$seboFis = static fn(int $ref, int $no, int $cari, float $giren, float $cikan, string $ac = 'SEBODAN', string $tarih = '2026-12-20', int $kasa = 71, string $bt = 'KF', string $ac2 = ''): string
    => sprintf("INSERT INTO KASAHAREKET (REF, TARIH, BELGE_NO, BELGE_TIPI, BELGE_REF, CARI_REF, GIREN, CIKAN, KASA_REF, HAREKET_TIPI_REF, SUBE_REF, ACIKLAMA, ACIKLAMA2, ILGI_BT, USER_NAME, USER_ACT, USER_TIME)"
        . " VALUES (%d, '%s', %d, '%s', %d, %d, %.2F, %.2F, %d, 1, 51, '%s', '%s', '%s', 'SEBOKUL2', 'Eklendi', CURRENT_TIMESTAMP);\n", $ref, $tarih, $no, $bt, $ref, $cari, $giren, $cikan, $kasa, $ac, $ac2, $bt);
$cariYaz = "IF (NEW.USER_ACT <> 'İptal' AND NEW.CARI_REF > 0 AND NEW.ETKISIZ = 0) THEN INSERT INTO CARIHAREKET (BELGE_TIPI, BELGE_REF, CARI_REF, TARIH, BORC, ALACAK) VALUES ('KF', NEW.REF, NEW.CARI_REF, NEW.TARIH, NEW.CIKAN, NEW.GIREN);";
$es = "IF (NEW.USER_ACT <> 'İptal' AND NEW.VIRMAN_KASA_REF > 0 AND NEW.ETKISIZ = 0) THEN INSERT INTO KASAHAREKET (REF, TARIH, BELGE_NO, BELGE_TIPI, BELGE_REF, GIREN, CIKAN, KASA_REF, VIRMAN_KASA_REF, ETKISIZ, ILGI_BT, ILGI_REF, ACIKLAMA, USER_NAME, USER_ACT, USER_TIME)"
    . " VALUES (GEN_ID(GEN_KASAHAREKET, 1), NEW.TARIH, NEW.BELGE_NO, NEW.BELGE_TIPI, NEW.REF, NEW.CIKAN, 0, NEW.VIRMAN_KASA_REF, NEW.KASA_REF, 1, NEW.BELGE_TIPI, NEW.REF, NEW.ACIKLAMA, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME);";
$esSil = "IF (OLD.VIRMAN_KASA_REF > 0 AND OLD.ETKISIZ = 0) THEN DELETE FROM KASAHAREKET WHERE BELGE_REF = OLD.REF AND BELGE_TIPI = 'KV' AND VIRMAN_KASA_REF = OLD.KASA_REF AND ETKISIZ = 1;";
$gun = "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('KF', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME);";
file_put_contents($GEC . '/kf.sql', "CONNECT '$fdb';\nCREATE GENERATOR GEN_KASAHAREKET;\nCREATE GENERATOR GEN_CARIHAREKET;\n"
    . "CREATE TABLE KASATANIM (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(40));\nCREATE TABLE KASAHAREKETTIP (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(40), MF_OLUSTUR SMALLINT DEFAULT 1);\n"
    . "CREATE TABLE CARIHAREKET (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, CARI_REF INTEGER, TARIH DATE, BORC NUMERIC(18,4), ALACAK NUMERIC(18,4));\n"
    . "CREATE TABLE KASAHAREKET (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), BELGE_TIPI VARCHAR(2), BELGE_REF INTEGER NOT NULL, CARI_REF INTEGER, GIREN NUMERIC(14,4) DEFAULT 0, CIKAN NUMERIC(14,4) DEFAULT 0,"
    . " OZEL_KODU VARCHAR(10), KASA_REF INTEGER, HAREKET_TIPI_REF INTEGER, MH_FIS_REF INTEGER, SUBE_REF INTEGER, TERS_REF INTEGER, ACIKLAMA VARCHAR(100), ACIKLAMA2 VARCHAR(100), VIRMAN_KASA_REF INTEGER,"
    . " HAREKET_SINIFI NUMERIC(1,0) DEFAULT 0 NOT NULL, ETKISIZ NUMERIC(1,0) DEFAULT 0 NOT NULL, ILGI_BT VARCHAR(2), ILGI_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\nCOMMIT;\nSET TERM ^ ;\n"
    . "CREATE TRIGGER CARIHAREKET_BI FOR CARIHAREKET ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_CARIHAREKET, 1); END^\n"
    . "CREATE TRIGGER KASAHAREKET_AI0 FOR KASAHAREKET ACTIVE AFTER INSERT POSITION 0 AS BEGIN $cariYaz $es $gun END^\n"
    . "CREATE TRIGGER KASAHAREKET_AU0 FOR KASAHAREKET ACTIVE AFTER UPDATE POSITION 0 AS BEGIN DELETE FROM CARIHAREKET WHERE BELGE_TIPI = 'KF' AND BELGE_REF = OLD.REF; $cariYaz $esSil $es $gun END^\n"
    . "CREATE TRIGGER KASAHAREKET_AD0 FOR KASAHAREKET ACTIVE AFTER DELETE POSITION 0 AS BEGIN DELETE FROM CARIHAREKET WHERE BELGE_TIPI = 'KF' AND BELGE_REF = OLD.REF; $esSil"
    . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('KF', OLD.REF, OLD.USER_NAME, 'Silindi', CURRENT_TIMESTAMP); END^\nSET TERM ; ^\n"
    . "INSERT INTO KASATANIM VALUES (71, 'MERKEZ TL KASA');\nINSERT INTO KASATANIM VALUES (72, 'ESKİ KASA');\nINSERT INTO KASAHAREKETTIP VALUES (1, 'GENEL', 1);\nINSERT INTO KASAHAREKETTIP VALUES (2, 'ŞAHIS', 0);\nINSERT INTO KASAHAREKETTIP VALUES (5, 'VİRMAN', 1);\n"
    . "INSERT INTO PARAMS VALUES (31, 'KASA_TAHSIL_NO', 51, '134');\nINSERT INTO PARAMS VALUES (32, 'KASA_TEDIYE_NO', 51, '700');\nINSERT INTO PARAMS VALUES (33, 'KASA_VIRMAN_NO', 51, '5');\n"
    . $seboFis(301, 130, 11, 1500.25, 0, 'TAHSİLAT', '2026-12-20', 71, 'KF', 'MAKBUZ 7')
    . $seboFis(302, 690, 12, 0, 400)
    . $seboFis(303, 691, 14, 0, 85.5, 'YAKIT')              // gider kalemine bağlı cari
    . $seboFis(304, 129, 11, 10, 0, 'ESKİ', '2026-11-15')   // başlangıçtan önce
    . $seboFis(305, 692, 13, 0, 20)                         // cari eşlenmemiş
    . $seboFis(306, 693, 12, 0, 30, 'X', '2026-12-20', 72)  // kasa eşlenmemiş
    . $seboFis(307, 5, 12, 0, 40, 'VİRMAN', '2026-12-20', 71, 'KV')
    . $seboFis(308, 533, 11, 5, 0, 'TEDİYEDEN DÖNDÜ')       // tediyeden tahsile çevrilmiş: numarası tahsil sayacının üstünde
    . "UPDATE KASAHAREKET SET VIRMAN_KASA_REF = 72, CARI_REF = NULL WHERE REF = 307;\n"
    . "UPDATE KASAHAREKET SET HAREKET_TIPI_REF = 2 WHERE REF = 302;\nSET GENERATOR GEN_KASAHAREKET TO 400;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/kf.sql') . ' 2>&1');
$an = 0;   // art arda düzeltmeler aynı saniyeye düşmesin
$sebo = static function (string $s) use ($fb, &$an): void { $an++; $s = str_replace("USER_TIME = CURRENT_TIMESTAMP", "USER_TIME = DATEADD($an SECOND TO CURRENT_TIMESTAMP)", $s); foreach (array_filter(array_map('trim', explode(";\n", $s))) as $x) $fb(rtrim($x, ';')); };
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboKasaKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    public function kasaGunce(int $sonra, int $limit): array { return $this->o->kasaGunce($sonra, $limit); }
    public function kasaHareketleriAralik(int $sonra, int $limit): array { return $this->o->kasaHareketleriAralik($sonra, $limit); }
    public function kasaHareketleriRef(array $refler): array { return $this->o->kasaHareketleriRef($refler); }
};
$ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum5.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
    SeboPaletYazici::dbAdi($fbAyar), static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $fbAyar));
$goster = static fn(mixed $v): string => mb_substr((string)json_encode($v, JSON_UNESCAPED_UNICODE), 0, 2500);
$tur = static fn(): array => $ajan->tur();
$istek = static function (string $dosya, array $post, array $ek = []) use ($STOK_T_DB, $ROOT): array {
    $spec = $ek + ['dosya' => $dosya, 'get' => [], 'post' => $post ? $post + ['csrf' => 'test-csrf-belirteci'] : [], 'server' => $post ? ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'] : [], 'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('STOK_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_stok_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@STOK@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 9), true);
    $r = is_array($r) ? ['govde' => substr($c, 0, $p) . $r['govde']] + $r : ['govde' => $c, 'kod' => 0, 'flash' => null, 'hata' => 'çözülemedi'];
    return $r + ['j' => json_decode(trim($r['govde']), true) ?: []];
};
$is = static fn(string $d = 'kuyrukta'): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = 'kasa' AND durum = ?", [$d]);
$bag = static fn(int $ref): array => $sql('SELECT * FROM sebo_kasa_bag WHERE sebo_ref = ?', [$ref])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$bagF = static fn(int $fid): array => $sql('SELECT * FROM sebo_kasa_bag WHERE fis_id = ?', [$fid])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$har = static fn(int $id): array => kasa_hareket_oku($db, $id) ?? [];
$sfis = static fn(int $ref): array => $fb("SELECT * FROM KASAHAREKET WHERE REF = $ref")[0] ?? [];
$say = static fn(): int => (int)$tek('SELECT COUNT(*) FROM kasa_hareketler');
$du = static fn(int $id): array => sebo_sg_durumu($db, $har($id)) ?? [];
$sayac = static fn(int $ref): string => (string)$fb("SELECT DEGER FROM PARAMS WHERE REF = $ref")[0]['DEGER'];
$adet = static fn(): int => (int)$fb('SELECT COUNT(*) AS N FROM KASAHAREKET')[0]['N'];
$seboBakiye = static fn(int $cari): int => (int)round(100 * (float)$fb("SELECT COALESCE(SUM(BORC - ALACAK), 0) AS A FROM CARIHAREKET WHERE CARI_REF = $cari AND TARIH >= '2026-12-01'")[0]['A']);
$bakiye = static fn(int $cari): int => (int)round(100 * (float)$tek("SELECT COALESCE(SUM(CASE WHEN yon = 'B' THEN tutar ELSE -tutar END), 0) FROM cari_hareketler WHERE cari_id = ? AND durum = 'gecerli' AND kaynak_modul = 'kasa'", [$cari]));

ok('SEBO tabloları kuruldu', !str_contains($cikti, 'error') && !str_contains($cikti, 'Statement failed'), $cikti);

echo "\n=== 1. Kapılar ve ayarlar ===\n";
$sql("INSERT INTO cari_kartlar (kod, unvan, tip, aktif, para_birimi, created_at) SELECT 'GDR01', 'MUHTELİF GİDERLER', 'diger', 1, para_birimi, created_at FROM cari_kartlar WHERE id = ?", [$MUS]);
$GDR = (int)$db->lastInsertId();
foreach ([[13, null], [14, $GDR]] as [$ref, $yid]) {
    $sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('cari', ?, ?, '', ?)", [(string)$ref, $ref, 'SEBO ' . $ref]);
    if ($yid) $sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('cari', ?, 'cari_kartlar', ?, 1)", [(string)$ref, $yid]);
}
$rp = array_column(stok_giris_sebo_migrate($db), 'durum', 'adim');
ok('kasa tabloları yokken kart hata vermez, eşitleme hazır değil', !in_array('hata', $rp, true) && !sebo_sg_hazir($db, 'kasa'), $goster($rp));
$GLOBALS['_kasa_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
kasa_migrate($db);
$rp = array_column(stok_giris_sebo_migrate($db), 'durum', 'adim');
ok('kart yeniden çalışınca kaleme cari kolonu eklenir; sonraki çalıştırma "var"', sebo_sg_hazir($db, 'kasa') && kasa_tanim_cari_hazir($db) && array_unique(array_column(stok_giris_sebo_migrate($db), 'durum')) === ['var'], $goster($rp));
ok('izin varsayılan kapalı', (role_content_catalog()['muhasebe_sebo']['SEBO Gönderim']['ui.sebo.kasa']['since'] ?? null) === 0);
$kasaAc = static fn(string $ad, string $pb = 'TRY'): int => (int)kasa_kart_kaydet($db, ['ad' => $ad, 'tip' => 'nakit', 'para_birimi' => $pb, 'aktif' => '1'], 1)['id'];
$KASA1 = $kasaAc('MERKEZ KASA'); $KASA9 = $kasaAc('EL KASASI'); $USD = $kasaAc('DOLAR KASASI', 'USD');
$tur(); $tur();
ok('anahtar kapalı: ayna okunur, hareket açılmaz', (int)$tek('SELECT COUNT(*) FROM sebo_kasa_hareketleri') === 9 && $say() === 0, $goster(array_slice($loglar, -4)));
$ayar = static fn(array $g): string => $hata(static fn() => sebo_gonderim_ayar_kaydet($db, $g, 1));
$ac = ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'kasa_oto' => '1'];
ok('başlangıç tarihi ve kasa karşılığı olmadan açılamaz', str_contains($ayar($ac), 'Kasa fişi eşitlemesi') && str_contains($ayar($ac + ['kasa_bas' => '2026-12-01']), 'karşılığı'));
ok('dövizli kasa ve aynı kasaya iki SEBO kasası seçilemez; bilinmeyen tip reddedilir', str_contains($ayar(['kasa_esleme' => [71 => $USD]]), 'TL') && str_contains($ayar(['kasa_esleme' => [71 => $KASA1, 72 => $KASA1]]), 'yalnız bir') && $ayar(['kasa_tip' => '5']) !== '' && $ayar(['kasa_tip' => '99']) !== '');
$r = $istek('sebo_gonderim.php', [], ['get' => ['sekme' => 'ayar']]);
ok('ayar ekranı: SEBO kasaları, yalnız TL kasalar, hareket tipleri', str_contains($r['govde'], 'SEBO kasası: MERKEZ TL KASA') && str_contains($r['govde'], 'name="kasa_esleme[72]"') && str_contains($r['govde'], 'EL KASASI') && !str_contains($r['govde'], 'DOLAR KASASI') && str_contains($r['govde'], '>ŞAHIS<') && !str_contains($r['govde'], '>VİRMAN<'), $r['hata'] ?? '');
$istek('sebo_gonderim_kaydet.php', ['islem' => 'ayar', 'hedef_db' => 'SEBO_DENEME.FDB', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'duzeltme_acik' => '1', 'kasa_oto' => '1', 'kasa_bas' => '2026-12-01', 'kasa_esleme' => ['71' => (string)$KASA1, '72' => ''], 'kasa_tip' => '1']);
ok('ayar formundan açıldı', sebo_sg_acik($db, 'kasa') === '2026-12-01' && sebo_kf_esleme($db) === [71 => $KASA1], $goster(sebo_gonderim_ayar($db)));

echo "\n=== 2. SEBO'dan bize ===\n";
$r = $istek('kasa_kaydet.php', ['islem' => 'tanim_kaydet', 'tur' => 'gider', 'ad' => 'YAKIT E2E', 'sira' => '5', 'cari_ara' => 'GDR01 — MUHTELİF GİDERLER']);
$YAKIT = (int)($r['j']['id'] ?? 0);
ok('kaleme cari bağlandı', $YAKIT > 0 && (int)kasa_tanim_bul($db, $YAKIT)['cari_id'] === $GDR, mb_substr($r['govde'], 0, 400));
$r = $istek('kasa_kaydet.php', ['islem' => 'tanim_kaydet', 'id' => (string)$YAKIT, 'tur' => 'gider', 'ad' => 'YAKIT E2E', 'sira' => '5', 'cari_ara' => 'YOK BÖYLE']);
ok('bulunamayan cari alan hatasıdır; bağ değişmez', empty($r['j']['ok']) && isset($r['j']['alanlar']['cari_ara']) && (int)kasa_tanim_bul($db, $YAKIT)['cari_id'] === $GDR, mb_substr($r['govde'], 0, 400));
$istek('kasa_kaydet.php', ['islem' => 'tanim_kaydet', 'id' => (string)$YAKIT, 'tur' => 'gider', 'ad' => 'YAKIT E2E', 'sira' => '6']);
ok('cari alanı gelmezse bağ korunur', (int)kasa_tanim_bul($db, $YAKIT)['cari_id'] === $GDR && (int)kasa_tanim_bul($db, $YAKIT)['sira'] === 6);
$r = $istek('kasa_tanimlari.php', [], ['get' => ['sekme' => 'gider']]);
ok('tanım ekranı: bağlı cari yazar, tek öneri listesi', str_contains($r['govde'], 'Cari: GDR01 — MUHTELİF GİDERLER') && substr_count($r['govde'], '<datalist id="ksKalemCari"') === 1, $r['hata'] ?? '');
$tur();
$h1 = $har((int)($bag(301)['fis_id'] ?? 0)); $h2 = $har((int)($bag(302)['fis_id'] ?? 0)); $h3 = $har((int)($bag(303)['fis_id'] ?? 0));
ok('tahsil → cari tahsilat: kasa, tarih, tutar, açıklama, evrak', $h1 && $h1['tur'] === 'cari_tahsilat' && (int)$h1['kasa_id'] === $KASA1 && (int)$h1['cari_id'] === $MUS && $h1['tarih'] === '2026-12-20' && (float)$h1['tutar'] === 1500.25 && $h1['aciklama'] === 'TAHSİLAT' && $h1['evrak_no'] === 'MAKBUZ 7', $goster([$bag(301), $h1]));
ok('tediye → cari ödeme; kaleme bağlı carinin tediyesi → gider', $h2 && $h2['tur'] === 'cari_odeme' && $h3 && $h3['tur'] === 'gider' && (int)$h3['kalem_id'] === $YAKIT && $h3['cari_id'] === null, $goster([$h2, $h3]));
ok('kasa eksiye düşse de gelir; cari bakiyeleri SEBO ile aynı', kasa_bakiye($db, $KASA1) === 150025 - 40000 - 8550 + 500 && $bakiye($MUS) === $seboBakiye(11), $goster([kasa_bakiye($db, $KASA1), $bakiye($MUS), $seboBakiye(11), $bakiye($URT), $seboBakiye(12)]));
ok('başlangıçtan önceki fiş alınmaz', !$bag(304));
$n = $say(); $tur(); $tur();
ok('yeniden okuma ikinci hareket açmaz', $say() === $n && $n === 4, (string)$n);

echo "\n=== 3. SEBO'da düzeltme, iptal, silme ===\n";
$eski = (int)$bag(301)['fis_id'];
$sebo("UPDATE KASAHAREKET SET HAREKET_TIPI_REF = 2, USER_ACT = 'Değişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 301;\n");
$tur();
ok('bizde karşılığı olmayan alan değişince yeni sürüm açılmaz', (int)$bag(301)['fis_id'] === $eski && $say() === $n);
$sebo("UPDATE KASAHAREKET SET GIREN = 1400, USER_ACT = 'Değişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 301;\n");
$tur(); $yeni = (int)$bag(301)['fis_id'];
ok('SEBO\'da düzeltilen fiş: yeni hâl geçerli, eskisi iptal', $yeni !== $eski && (float)$har($yeni)['tutar'] === 1400.0 && $har($eski)['durum'] === 'iptal' && $har($eski)['iptal_neden'] === STOK_FIS_ESKI_SURUM && $bakiye($MUS) === $seboBakiye(11), $goster([$bag(301), $har($eski)['iptal_neden'] ?? '']));
$sebo("UPDATE KASAHAREKET SET GIREN = 0, CIKAN = 60, USER_ACT = 'Değişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 308;\n");
$tur();
ok('tahsil tediyeye çevrilirse bizde de döner', $har((int)$bag(308)['fis_id'])['tur'] === 'cari_odeme' && $bakiye($MUS) === $seboBakiye(11));
$sebo("UPDATE KASAHAREKET SET USER_ACT = 'İptal', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 308;\n");
$tur();
ok('SEBO\'da iptal → bizde iptal', $har((int)$bag(308)['fis_id'])['durum'] === 'iptal' && $bag(308)['durum'] === 'iptal' && $bakiye($MUS) === $seboBakiye(11), $goster($bag(308)));
$sebo("DELETE FROM KASAHAREKET WHERE REF = 308;\n" . $seboFis(309, 131, 11, 7, 0));
$tur(); $sil = (int)($bag(309)['fis_id'] ?? 0); $n = $say();
$sebo("DELETE FROM KASAHAREKET WHERE REF = 309;\n");
$tur(); $tur();
ok('SEBO\'da silinen fiş bizde iptal olur (bir kez)', $sil > 0 && $har($sil)['durum'] === 'iptal' && $har($sil)['iptal_neden'] === 'SEBO\'DA SİLİNDİ' && $say() === $n, $goster([$bag(309), $har($sil)['iptal_neden'] ?? '']));

echo "\n=== 4. Buraya alınamayan fişler ===\n";
$bek = sebo_sg_bekleyenler($db, 'kasa'); $bn = array_column($bek, 'neden', 'belge_no');
ok('eşlenmemiş cari, eşlenmemiş kasa, virman nedeniyle bekler', count($bek) === 3 && str_contains($bn[692] ?? '', 'Cari eşlenmemiş') && str_contains($bn[693] ?? '', 'kasası eşlenmemiş: ESKİ KASA') && str_contains($bn[5] ?? '', 'eşlenmemiş'), $goster($bek));
sebo_ana_ac_kapat($db, true, 1);   // SEBO ana sistem: kart elle eşlenmeden
$sql("UPDATE sebo_kasa_bag SET updated_at = '2026-12-01 00:00:00'");
$tur();
$y13 = (int)$tek("SELECT yerel_id FROM sebo_esleme WHERE tur = 'cari' AND sebo_anahtar = '13'");
ok('eksik cari kendiliğinden açılır, fiş aynı turda gelir', $y13 > 0 && $tek('SELECT unvan FROM cari_kartlar WHERE id = ?', [$y13]) === 'SEBO 13' && ($bag(305)['durum'] ?? '') === 'esit' && (int)$har((int)$bag(305)['fis_id'])['cari_id'] === $y13, $goster($bag(305)));
sebo_ana_ac_kapat($db, false, 1);

echo "\n=== 5. Bizden SEBO'ya ===\n";
$form = static fn(array $ek = []): array => $ek + ['islem' => 'hareket_ekle', 'kasa_id' => (string)$KASA1, 'tur' => 'cari_tahsilat', 'tarih' => '2026-12-21', 'tutar' => '2.500,75', 'cari_id' => (string)$MUS, 'evrak_no' => 'EV-9', 'aciklama' => 'bizden', 'istek_anahtari' => bin2hex(random_bytes(12))];
$rol = ['admin' => false, 'perms' => ['muhasebe.kasa_fisleri.read', 'muhasebe.kasa.read', 'muhasebe.kasa.write', 'muhasebe.kasa.create', 'muhasebe.kasa.edit', 'ui.sebo.stok_giris', 'ui.sebo.transfer']];
$r = $istek('kasa_kaydet.php', $form(), $rol);
ok('izinsiz rol: hareket kaydedilir, SEBO\'ya yazılmadığı söylenir', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'kasa fişi yazma izniniz yok') && $is() === 0, mb_substr($r['govde'], 0, 500) . ($r['hata'] ?? ''));
$izinsiz = (int)($r['j']['id'] ?? 0);
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$r = $istek('kasa_kaydet.php', $form(['kasa_id' => (string)$KASA9]));
ok('eşlenmemiş kasanın hareketi sessizce yalnız bizde kalır', !empty($r['j']['ok']) && empty($r['j']['uyari']) && $is() === 0 && $du((int)$r['j']['id']) === [], mb_substr($r['govde'], 0, 400));
$r = $istek('kasa_kaydet.php', $form(['tur' => 'acilis', 'cari_id' => '']));
ok('açılış SEBO\'ya gitmez', !empty($r['j']['ok']) && empty($r['j']['uyari']) && $is() === 0, mb_substr($r['govde'], 0, 400));
$r = $istek('kasa_kaydet.php', $form(['sebo_tip' => '2']));
$fid = (int)($r['j']['id'] ?? 0);
ok('tahsilat kaydedildi, tek SEBO işi', $fid > 0 && empty($r['j']['uyari']) && $is() === 1 && str_contains($du($fid)['metin'] ?? '', 'kaydediliyor'), mb_substr($r['govde'], 0, 500));
$n = $say(); $tur();
$ref = (int)($bagF($fid)['sebo_ref'] ?? 0); $b = $sfis($ref);
ok('SEBO tahsil fişi: numara yalnız sayaçtan (533 varken 134), tutar girende, tip, kullanıcı', $ref === 401 && (int)$b['BELGE_NO'] === 134 && $sayac(31) === '135' && $sayac(32) === '700' && (float)$b['GIREN'] === 2500.75 && (float)$b['CIKAN'] === 0.0 && (int)$b['CARI_REF'] === 11
    && (int)$b['KASA_REF'] === 71 && (int)$b['HAREKET_TIPI_REF'] === 2 && (int)$b['SUBE_REF'] === 51 && $b['BELGE_TIPI'] === 'KF' && $b['ILGI_BT'] === 'KF' && (int)$b['BELGE_REF'] === $ref && $b['USER_NAME'] === 'SEBOKUL1' && $b['USER_ACT'] === 'Eklendi' && $b['ACIKLAMA'] === 'BİZDEN' && $b['ACIKLAMA2'] === 'EV-9', $goster([$b, $sayac(31), array_slice($loglar, -4)]));
$tur(); $tur();
ok('geri okununca ikinci hareket açılmaz; durum SEBO belge no; cari SEBO\'da bir kez işlendi', $say() === $n && $bag($ref)['durum'] === 'esit' && (int)$bag($ref)['fis_id'] === $fid && str_starts_with($du($fid)['metin'] ?? '', 'SEBO belge no: 134') && count($fb("SELECT REF FROM CARIHAREKET WHERE BELGE_REF = $ref")) === 1, $goster([$bag($ref), $du($fid)]));
$r = $istek('kasa_kaydet.php', $form(['tur' => 'gider', 'cari_id' => '', 'kalem_id' => (string)$YAKIT, 'tutar' => '90,10', 'eksiye_izin' => '1'])); $gid = (int)($r['j']['id'] ?? 0);
$tur(); $gref = (int)($bagF($gid)['sebo_ref'] ?? 0); $b = $sfis($gref);
ok('gider: kalemin carisiyle tediye, kendi sayacından, tip ayardaki', $b && (int)$b['CARI_REF'] === 14 && (float)$b['CIKAN'] === 90.1 && (int)$b['BELGE_NO'] === 700 && $sayac(32) === '701' && (int)$b['HAREKET_TIPI_REF'] === 1, $goster([$b, $r['govde']]));
$tur();
ok('gider geri okununca aynı kalemde kalır', (int)$bag($gref)['fis_id'] === $gid && $har($gid)['durum'] === 'gecerli' && (int)$har($gid)['kalem_id'] === $YAKIT);
$bos = (int)$istek('kasa_kaydet.php', ['islem' => 'tanim_kaydet', 'tur' => 'gider', 'ad' => 'CARİSİZ KALEM', 'sira' => '1'])['j']['id'];
$r = $istek('kasa_kaydet.php', $form(['tur' => 'gider', 'cari_id' => '', 'kalem_id' => (string)$bos, 'eksiye_izin' => '1'])); $cs = (int)$r['j']['id'];
ok('carisi seçilmemiş kalem: kaydedilir, neden SEBO\'ya gitmediği söylenir', $cs > 0 && str_contains((string)$r['j']['uyari'], 'carisi seçilmemiş') && $is() === 0, mb_substr($r['govde'], 0, 400));
$istek('kasa_kaydet.php', ['islem' => 'tanim_kaydet', 'id' => (string)$bos, 'tur' => 'gider', 'ad' => 'CARİSİZ KALEM', 'sira' => '1', 'cari_ara' => 'GDR01']);
$r = $istek('sebo_kasa_fis_kaydet.php', ['islem' => 'gonder', 'id' => (string)$cs], $rol);
ok('düğme ucu izinsiz role kapalı', str_contains((string)$r['hata'], 'forbidden') && $is() === 0, $goster([$r['kod'], $r['hata']]));
$istek('sebo_kasa_fis_kaydet.php', ['islem' => 'gonder', 'id' => (string)$cs]); $istek('sebo_kasa_fis_kaydet.php', ['islem' => 'gonder', 'id' => (string)$izinsiz]);
$tur(); $tur();
ok('cari seçilince "Yeniden dene" düğmesi yazar; ortak cari yine kendi kaleminde kalır', (int)($bagF($cs)['belge_no'] ?? 0) === 701 && (int)($bagF($izinsiz)['belge_no'] ?? 0) === 135 && $har($cs)['durum'] === 'gecerli', $goster([$bagF($cs), $bagF($izinsiz), array_slice($loglar, -2)]));

echo "\n=== 6. İptal ===\n";
$ipt = static fn(int $id, string $neden = 'yanlış kasa'): array => $istek('kasa_kaydet.php', ['islem' => 'hareket_iptal', 'id' => (string)$id, 'neden' => $neden]);
$r = $ipt($fid);
ok('iptal önce SEBO\'ya gider; bizde henüz geçerli', !empty($r['j']['ok']) && str_contains((string)($r['j']['mesaj'] ?? ''), 'iptal ediliyor') && $is() === 1 && $har($fid)['durum'] === 'gecerli', mb_substr($r['govde'], 0, 500));
$tur();
ok('SEBO\'da iptal, cari satırı kalktı; bizde de iptal, neden yazılı', $sfis($ref)['USER_ACT'] === 'İptal' && !$fb("SELECT REF FROM CARIHAREKET WHERE BELGE_REF = $ref") && $har($fid)['durum'] === 'iptal' && $har($fid)['iptal_neden'] === 'YANLIŞ KASA', $goster([$bag($ref), array_slice($loglar, -3)]));
$n = $say(); $tur();
ok('sonraki okuma bir şey değiştirmez', $bag($ref)['durum'] === 'iptal' && $say() === $n);
$x = (int)$istek('kasa_kaydet.php', $form())['j']['id']; $ipt($x, 'vazgeçildi');
ok('kuyruktaki fişin iptali işi geri çeker', $is() === 0 && $har($x)['durum'] === 'iptal');
$x = (int)$bag(302)['fis_id']; $ipt($x);
$sebo("UPDATE KASAHAREKET SET CIKAN = 410, USER_ACT = 'Değişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 302;\n");
$tur(); $y = (int)$bag(302)['fis_id'];
ok('iptal gidene kadar SEBO\'da değişen fiş iptal edilmez; yeni hâli gelir, neden söylenir', $sfis(302)['USER_ACT'] !== 'İptal' && $har($y)['durum'] === 'gecerli' && (float)$har($y)['tutar'] === 410.0 && str_contains($du($y)['neden'] ?? '', 'değişti'), $goster([$bag(302), $du($y)]));
$istek('sebo_kasa_fis_kaydet.php', ['islem' => 'tamam', 'id' => (string)$y, 'duzeltme' => (string)($du($y)['tamam'] ?? 0)]);
ok('"Tamam" uyarıyı kapatır', str_starts_with($du($y)['metin'] ?? '', 'SEBO belge no'), $goster($du($y)));
$fb('UPDATE KASAHAREKET SET MH_FIS_REF = 9 WHERE REF = 303'); $tur();
$x = (int)$bag(303)['fis_id']; $ipt($x); $tur();
ok('SEBO\'da muhasebeleşmiş fiş iptal edilmez', $sfis(303)['USER_ACT'] !== 'İptal' && $har((int)$bag(303)['fis_id'])['durum'] === 'gecerli' && str_contains($du((int)$bag(303)['fis_id'])['neden'] ?? '', 'muhasebe'), $goster([$du($x), array_slice($loglar, -2)]));

echo "\n=== 7. Hata ve belirsizlik ===\n";
$a0 = $adet();
$x = (int)$istek('kasa_kaydet.php', $form())['j']['id']; $kayipSonuc = true;
$tur(); $kayipSonuc = false;
$n = $say(); $rf = (int)($bagF($x)['sebo_ref'] ?? 0); $tur();
ok('sonuç yolda kaybolsa da hareket iki kez açılmaz', $rf > 0 && $sfis($rf) && $say() === $n && $bag($rf)['durum'] === 'esit' && (int)$bag($rf)['fis_id'] === $x, $goster([$rf, $bag($rf)]));
$sql("UPDATE sebo_sync_jobs SET kilit_zamani = '2026-12-01 00:00:00' WHERE modul = 'kasa' AND durum = 'calisiyor'");
$tur(); $tur();
ok('belirsiz iş SEBO\'da aranıp kapanır, yeniden yazılmaz', $is('calisiyor') === 0 && $is('belirsiz') === 0 && $adet() === $a0 + 1, $goster($sql("SELECT durum, hata_ozet FROM sebo_sync_jobs WHERE modul = 'kasa'")->fetchAll(PDO::FETCH_ASSOC)));
$sebo("ALTER SEQUENCE GEN_KASAHAREKET RESTART WITH 1;\n");
$y = (int)$istek('kasa_kaydet.php', $form())['j']['id']; $a0 = $adet(); $no = $sayac(31); $tur();
ok('SEBO sayacı gerideyse yazılmaz, belge no harcanmaz; "Yeniden dene"', ($du($y)['gonder'] ?? '') === 'Yeniden dene' && str_contains($du($y)['neden'], 'sayaç') && $adet() === $a0 && $sayac(31) === $no, $goster($du($y)));
$sebo("ALTER SEQUENCE GEN_KASAHAREKET RESTART WITH 900;\n");
$istek('sebo_kasa_fis_kaydet.php', ['islem' => 'gonder', 'id' => (string)$y]); $tur();
ok('yeniden denenince yazılır', (int)($bagF($y)['sebo_ref'] ?? 0) === 901, $goster([$du($y), array_slice($loglar, -2)]));

echo "\n=== 8. Ekran ===\n";
$tur();
$r = $istek('kasa_fisleri.php', [], ['get' => ['id' => (string)$y]]);
ok('liste ve ayrıntı: SEBO numarası, bekleyenler, canlı liste, hareket tipi seçimi', str_contains($r['govde'], 'ks-rozet--sebo">SEBO 136<') && str_contains($r['govde'], 'SEBO belge no: ') && str_contains($r['govde'], 'Buraya alınamayan SEBO fişi: 2') && str_contains($r['govde'], ' data-canli>') && str_contains($r['govde'], 'name="sebo_tip"') && !str_contains($r['govde'], 'st-rozet'), ($r['hata'] ?? '') . mb_substr(strip_tags($r['govde']), 0, 600));
$r = $istek('kasa_fisleri.php', [], ['get' => ['parca' => 'canli']]); $iz = '';
ok('canlı uç: yalnız yenilenen bölümler, form ve cari listesi yok', str_contains($r['govde'], 'id="ksListe"') && str_contains($r['govde'], 'id="ksOzet"') && str_contains($r['govde'], 'id="ksSeboBekleyen"') && !str_contains($r['govde'], 'ksModalForm') && !str_contains($r['govde'], '<html'), $r['hata'] ?? '');
$r = $istek('kasa_fisleri.php', [], ['get' => ['parca' => 'canli', 'iz' => md5($r['govde'])]]);
ok('değişmemiş liste yeniden gönderilmez (204)', $r['kod'] === 204 && trim($r['govde']) === '', $goster([$r['kod'], mb_substr($r['govde'], 0, 200)]));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);
ok('düzeltme kapatılınca eşitleme de kapanır; ekran sade', sebo_sg_acik($db, 'kasa') === null && !str_contains($istek('kasa_fisleri.php', [])['govde'], ' data-canli>'));
$r = $istek('kasa_kaydet.php', $form());
ok('kapalıyken kasa eskisi gibi çalışır', !empty($r['j']['ok']) && empty($r['j']['uyari']) && $is() === 0);

echo "\n=== 9. Yük doğrulaması ===\n";
$Y = json_decode((string)$tek("SELECT gonderim_yuku FROM sebo_duzeltmeler WHERE modul = 'kasa' AND hedef_ref < 0 ORDER BY id DESC LIMIT 1"), true);
$red = static fn(array $y): string => $hata(static fn() => sebo_duzeltme_yuk_dogrula('kasa', $y));
$fisle = static fn(array $f): array => ['fis' => $f + $Y['fis']] + $Y;
ok('geçerli yük kabul', $red($Y) === '');
ok('iki yönlü / sıfır / negatif tutar, eksik kimlik, bilinmeyen işlem reddedilir', $red($fisle(['cikan' => '5.0000'])) !== '' && $red($fisle(['giren' => '0.0000'])) !== '' && $red($fisle(['giren' => '-3.0000'])) !== '' && $red($fisle(['cari_ref' => 0])) !== '' && $red($fisle(['kasa_ref' => 0])) !== '' && $red(['hedef_ref' => 5] + $Y) !== '' && $red(['islem' => 'sil'] + $Y) !== '');

echo "\n=== 10. Kasa virmanı ve Düzelt ===\n";
$KASA2 = $kasaAc('ŞUBE KASASI');
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'kasa_oto' => '1', 'kasa_bas' => '2026-12-01', 'kasa_esleme' => [71 => $KASA1, 72 => $KASA2]], 1);
$sql("UPDATE sebo_kasa_bag SET updated_at = '2026-12-01 00:00:00'");
$tur(); $tur();
$esler = static fn(int $ref): array => $fb("SELECT KASA_REF, GIREN FROM KASAHAREKET WHERE BELGE_REF = $ref AND BELGE_TIPI = 'KV' AND ETKISIZ = 1");
$v = $har((int)($bag(307)['fis_id'] ?? 0)); $vh = $v ? $har((int)$v['bagli_id']) : [];
ok('SEBO virmanı: kasalar eşlenince kaynak + hedef iki satır olarak gelir', ($v['tur'] ?? '') === 'virman' && $v['yon'] === 'C' && (int)$v['kasa_id'] === $KASA1 && (int)$vh['kasa_id'] === $KASA2 && (float)$v['tutar'] === 40.0 && count($esler(307)) === 1, $goster([$bag(307), $v]));
$sebo("UPDATE KASAHAREKET SET CIKAN = 45, USER_ACT = 'Değişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 307;\n");
$tur(); $v2 = $har((int)$bag(307)['fis_id']);
ok('SEBO\'da düzeltilen virman bizde aynı belge no ile yeni sürüm', (int)$v2['id'] !== (int)$v['id'] && $v2['belge_no'] === $v['belge_no'] && (float)$v2['tutar'] === 45.0 && $har((int)$v['id'])['durum'] === 'iptal', $goster([$v2, $bag(307)]));

$r = $istek('kasa_kaydet.php', ['islem' => 'virman_ekle', 'kaynak_kasa_id' => (string)$KASA1, 'hedef_kasa_id' => (string)$KASA2, 'tarih' => '2026-12-22', 'tutar' => '150,50', 'aciklama' => 'şubeye', 'eksiye_izin' => '1', 'istek_anahtari' => bin2hex(random_bytes(12))]);
$vid = (int)($r['j']['id'] ?? 0); $vg = (int)($r['j']['id2'] ?? 0);
ok('virman kaydedildi, tek SEBO işi', $vid > 0 && empty($r['j']['uyari']) && $is() === 1, mb_substr($r['govde'], 0, 500) . ($r['hata'] ?? ''));
$tur(); $tur();
$vref = (int)($bagF($vid)['sebo_ref'] ?? 0); $b = $sfis($vref); $e = $esler($vref);
ok('SEBO virman fişi: KV, virman sayacı, carisiz, karşı satır hedef kasada', $b && $b['BELGE_TIPI'] === 'KV' && $b['ILGI_BT'] === 'KV' && (int)$b['BELGE_NO'] === 5 && $sayac(33) === '6' && $b['CARI_REF'] === null && (float)$b['CIKAN'] === 150.5 && (int)$b['KASA_REF'] === 71 && (int)$b['VIRMAN_KASA_REF'] === 72
    && (int)$b['HAREKET_TIPI_REF'] === 5 && count($e) === 1 && (int)$e[0]['KASA_REF'] === 72 && (float)$e[0]['GIREN'] === 150.5 && $bag($vref)['durum'] === 'esit', $goster([$b, $e, $du($vid), array_slice($loglar, -3)]));
$n = $say(); $tur();
ok('virman geri okununca ikinci kayıt açılmaz', $say() === $n && (int)$bag($vref)['fis_id'] === $vid);

$dz = static fn(int $id, array $g): array => $istek('kasa_kaydet.php', $g + ['islem' => 'hareket_duzelt', 'id' => (string)$id, 'eksiye_izin' => '1', 'istek_anahtari' => bin2hex(random_bytes(12))]);
$vn = $har($vid)['belge_no'];
$r = $dz($vg, ['kaynak_kasa_id' => (string)$KASA1, 'hedef_kasa_id' => (string)$KASA2, 'tarih' => '2026-12-22', 'tutar' => '175', 'aciklama' => 'şubeye 2']);
$vid2 = (int)($r['j']['id'] ?? 0);
ok('virman hedef satırından da düzeltilir: aynı belge no, eski iptal, SEBO işi', $vid2 > 0 && $har($vid2)['belge_no'] === $vn && $har($vid)['durum'] === 'iptal' && $har($vg)['durum'] === 'iptal' && $is() === 1, mb_substr($r['govde'], 0, 500) . ($r['hata'] ?? ''));
$tur(); $tur(); $b = $sfis($vref); $e = $esler($vref);
ok('SEBO\'da AYNI virman güncellenir, numara değişmez, karşı satır tek', (float)$b['CIKAN'] === 175.0 && (int)$b['BELGE_NO'] === 5 && $sayac(33) === '6' && $b['USER_ACT'] === 'Değişti' && count($e) === 1 && (float)$e[0]['GIREN'] === 175.0 && $bag($vref)['durum'] === 'esit' && (int)$bag($vref)['fis_id'] === $vid2, $goster([$b, $e, $du($vid2), array_slice($loglar, -3)]));

$t = (int)$istek('kasa_kaydet.php', $form())['j']['id']; $tur(); $tur();
$tref = (int)($bagF($t)['sebo_ref'] ?? 0); $tn = $har($t)['belge_no']; $sno = $sayac(31);
$r = $dz($t, ['kasa_id' => (string)$KASA1, 'tarih' => '2026-12-23', 'tutar' => '3.000', 'cari_id' => (string)$MUS, 'aciklama' => 'düzeldi', 'evrak_no' => 'EV-10']);
$t2 = (int)($r['j']['id'] ?? 0);
ok('tahsilat düzeltilir: aynı belge no, tek SEBO işi', $t2 > 0 && $har($t2)['belge_no'] === $tn && $har($t)['durum'] === 'iptal' && $har($t)['iptal_neden'] === KASA_DUZELTILDI && $is() === 1, mb_substr($r['govde'], 0, 500) . ($r['hata'] ?? ''));
$tur(); $tur(); $b = $sfis($tref);
ok('SEBO\'da aynı fiş güncellenir; cari satırı tek ve yeni tutarla', (float)$b['GIREN'] === 3000.0 && $b['ACIKLAMA'] === 'DÜZELDİ' && $sayac(31) === $sno && count($fb("SELECT REF FROM CARIHAREKET WHERE BELGE_REF = $tref")) === 1 && $bag($tref)['durum'] === 'esit' && (int)$bag($tref)['fis_id'] === $t2 && $bakiye($MUS) !== 0, $goster([$b, $du($t2), array_slice($loglar, -3)]));
$fb("UPDATE KASAHAREKET SET MH_FIS_REF = 9 WHERE REF = $tref"); $tur();
$r = $dz($t2, ['kasa_id' => (string)$KASA1, 'tarih' => '2026-12-23', 'tutar' => '1', 'cari_id' => (string)$MUS]);
$tur(); $tur();
ok('muhasebeleşmiş fişin düzeltmesi SEBO\'ya yazılmaz, neden söylenir', (float)$sfis($tref)['GIREN'] === 3000.0 && str_contains($du((int)($r['j']['id'] ?? $t2))['neden'] ?? '', 'muhasebe'), $goster([$r['govde'], $du((int)($r['j']['id'] ?? $t2))]));

$r = $istek('kasa_kaydet.php', ['islem' => 'hareket_iptal', 'id' => (string)$vid2, 'neden' => 'vazgeçildi']);
$tur(); $tur();
ok('virman iptali: SEBO\'da iptal, karşı satır kalkar; bizde iki satır iptal', !empty($r['j']['ok']) && $sfis($vref)['USER_ACT'] === 'İptal' && !$esler($vref) && $har($vid2)['durum'] === 'iptal' && $har((int)$har($vid2)['bagli_id'])['durum'] === 'iptal', $goster([$r['govde'], $sfis($vref), $du($vid2), array_slice($loglar, -3)]));
$r = $istek('kasa_fisleri.php', [], ['get' => ['kasa' => (string)$KASA2, 'durum' => 'tumu']]);
ok('virmanın hedef satırında da SEBO rozeti', str_contains($r['govde'], 'SEBO 5<'), $r['hata'] ?? '');
$sebo_once = $istek('kasa_kaydet.php', ['islem' => 'virman_ekle', 'kaynak_kasa_id' => (string)$KASA1, 'hedef_kasa_id' => (string)$KASA2, 'tarih' => '2026-11-30', 'tutar' => '33', 'evrak_no' => 'ELLE', 'eksiye_izin' => '1', 'istek_anahtari' => bin2hex(random_bytes(12))]);
$n = $say();
$sebo("INSERT INTO KASAHAREKET (REF, TARIH, BELGE_NO, BELGE_TIPI, BELGE_REF, CARI_REF, GIREN, CIKAN, KASA_REF, HAREKET_TIPI_REF, SUBE_REF, VIRMAN_KASA_REF, ETKISIZ, ILGI_BT, ACIKLAMA, ACIKLAMA2, USER_NAME, USER_ACT, USER_TIME) VALUES (990, '2026-11-30', 90, 'KV', 990, NULL, 0, 33, 71, 5, 51, 72, 0, 'KV', '', '', 'SEBOKUL1', 'Eklendi', CURRENT_TIMESTAMP);\n");
sebo_gonderim_ayar_kaydet($db, ['kasa_bas' => '2026-11-01'], 1); $tur(); $tur();
ok('önceden elle girilmiş virman SEBO\'dan ikinci kez açılmaz, ona bağlanır', (int)$tek("SELECT COUNT(*) FROM kasa_hareketler WHERE tarih = '2026-11-30'") === 2 && (int)($bag(990)['fis_id'] ?? 0) === (int)($sebo_once['j']['id'] ?? -1), $goster($bag(990)));
$r = $istek('kasa_fisleri.php', [], ['get' => ['id' => (string)($har($t2)['durum'] === 'iptal' ? $bag($tref)['fis_id'] : $t2)]]);
ok('ayrıntıda Düzelt düğmesi ve dolu form verisi', str_contains($r['govde'], 'data-ks-duzelt-ac>') && str_contains($r['govde'], ' data-duzelt="'), $r['hata'] ?? '');

siparis_test_bitir();
