<?php
// =========================================================
// scripts/sebo_stok_giris_e2e_smoke.php — Stok Giriş Fişleri ↔ SEBO stok giriş fişi, uçtan uca (v712; config/sebo_stok_giris.php)
//   GERÇEK stok_kaydet / sebo_stok_giris_kaydet / stok_giris_fisleri → kuyruk → GERÇEK ajan + SeboStokGirisYazici → sentetik Firebird → ayna → bizim fiş.
//   1 kapılar · 2 SEBO'dan bize · 3 SEBO'da düzeltme / iptal · 4 bekleyen fişler · 5 bizden SEBO'ya · 6 iptal · 7 hata ve belirsizlik · 8 ekran · 9 yük. pdo_firebird / isql-fb yoksa ATLANIR.
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

unset($oku, $kaynak, $ajan);
$bas = 'IRSALIYE_NO VARCHAR(50), IRSALIYE_TARIHI DATE, ' . implode(', ', array_map(static fn(string $k): string => "$k NUMERIC(18,4)", ['BURUT_TOPLAM', 'INDIRIM_TOPLAMI', 'ARA_TOPLAM', 'RUSUM_TOPLAMI', 'MATRAH_TOPLAMI', 'KDV_TOPLAMI', 'KDV_TEV_TOPLAMI',
    'NET_TOPLAM', 'FATURA_TOPLAMI', 'BELGE_TOPLAMI', 'ILK_TAHSILAT', 'DOVIZ_KURU', 'NAVLUN', 'SIGORTA'])) . ', ' . implode(', ', array_map(static fn(string $k): string => "$k INTEGER", ['CARI_SUBE_REF', 'FATURA_TIPI', 'E_FATURA_REF', 'FTR_REF',
    'TAHSIL_KASA_REF', 'TAHSIL_POS_REF', 'PLASIYER_REF', 'DEPO_REF', 'SUBE_REF', 'HKS_BILDIRIM_TURU', 'HKS_ISYERI_ID', 'SAYFA', 'IADE', 'HKS_IHRACAT', 'GONDERIM_SEKLI', 'HKS_SIFAT']))
    . ', ACIKLAMA VARCHAR(100), TESLIM_KODU VARCHAR(3), E_PROFIL VARCHAR(30), E_BELGETIPI VARCHAR(30), IADE_BELGE_NO VARCHAR(16), IADE_BELGE_TARIHI DATE, VADE DATE, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP';
$dty = 'MUSTAHSIL_REF INTEGER, STOK_REF INTEGER, KAP_REF INTEGER, BIRIM_REF INTEGER, KDV_TEV_REF INTEGER, RUSUM_ORANI SMALLINT, KDV_ORANI SMALLINT, SATIR_NO INTEGER, BILDIRIM INTEGER, MARKA VARCHAR(30), PARTI_NO VARCHAR(15), ACIKLAMA VARCHAR(60), GTN VARCHAR(20), '
    . implode(', ', array_map(static fn(string $k): string => "$k NUMERIC(12,2)", ['ADET', 'MIKTAR', 'BRM_CARPAN', 'INDIRIM_ORANI1', 'INDIRIM_ORANI2', 'INDIRIM_ORANI3', 'KAR_ORANI', 'KDV_TEV_ORANI'])) . ', '
    . implode(', ', array_map(static fn(string $k): string => "$k NUMERIC(18,4)", ['ILK_FIYAT', 'FIYAT', 'INDIRIM_TUTARI1', 'INDIRIM_TUTARI2', 'INDIRIM_TUTARI3', 'RUSUM_TUTARI', 'KDV_TUTARI', 'KDV_TEV_TUTARI', 'BURUT_TUTAR', 'NET_TUTAR']));
$cariYaz = "INSERT INTO CARIHAREKET (BELGE_TIPI, BELGE_REF, CARI_REF, TARIH, BORC, ALACAK) VALUES ('SG', NEW.REF, NEW.CARI_REF, NEW.TARIH, 0, ROUND(NEW.FATURA_TOPLAMI, 2));";
$gun = "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('SG', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME);";
/** SEBO programının fiş kaydı. satır: [stok, birim, miktar, fiyat, indirim %, kdv %] */
$seboFis = static function (int $ref, int $no, int $cari, array $satirlar, array $a = []): string {
    $o = ''; $T = [0, 0, 0];
    foreach ($satirlar as $i => $s) {
        [$stok, $birim, $m, $f, $ind, $kdv] = $s;
        $b = $m * $f; $in = $b * $ind / 100; $k = ($b - $in) * $kdv / 100;
        $T[0] += $b; $T[1] += $in; $T[2] += $k;
        $o .= "INSERT INTO STOKGIRISFISIDETAY (BELGE_REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI, BURUT_TUTAR, NET_TUTAR, INDIRIM_TUTARI2, INDIRIM_TUTARI3, ADET)"
            . sprintf(" VALUES (%d, %d, %d, %d, %.2F, %.4F, %.2F, %.4F, %d, %.4F, %.4F, %.4F, 0, 0, 0);\n", $ref, $i + 1, $stok, $birim, $m, $f, $ind, $in, $kdv, $k, $b, $b - $in + $k);
    }
    $a += ['tarih' => '2026-12-20', 'sube' => 51, 'act' => 'Eklendi', 'irs' => '', 'iade' => 0, 'rusum' => 0];
    return $o . "INSERT INTO STOKGIRISFISI (REF, BELGE_NO, TARIH, VADE, CARI_REF, DEPO_REF, SUBE_REF, IRSALIYE_NO, BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, KDV_TOPLAMI, FATURA_TOPLAMI, RUSUM_TOPLAMI, ILK_TAHSILAT, KDV_TEV_TOPLAMI, IADE, SAYFA, USER_NAME, USER_ACT, USER_TIME)"
        . sprintf(" VALUES (%d, %d, '%s', '%s', %d, 1, %d, '%s', %.4F, %.4F, %.4F, %.4F, %.4F, %.4F, 0, 0, %d, 1, 'SEBOKUL2', '%s', CURRENT_TIMESTAMP);\n", $ref, $no, $a['tarih'], $a['tarih'], $cari, $a['sube'], $a['irs'], $T[0], $T[1], $T[0] - $T[1], $T[2], $T[0] - $T[1] + $T[2], $a['rusum'], $a['iade'], $a['act']);
};
file_put_contents($GEC . '/sg.sql', "CONNECT '$fdb';\nCREATE GENERATOR GEN_STOKGIRISFISI;\nCREATE GENERATOR GEN_STOKGIRISFISIDETAY;\nCREATE GENERATOR GEN_CARIHAREKET;\n"
    . "CREATE TABLE BIRIMLER (REF INTEGER NOT NULL PRIMARY KEY, KODU VARCHAR(10));\n"
    . "CREATE TABLE CARIHAREKET (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, CARI_REF INTEGER, TARIH DATE, BORC NUMERIC(18,4), ALACAK NUMERIC(18,4));\n"
    . "CREATE TABLE STOKGIRISFISI (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE NOT NULL, BELGE_NO INTEGER NOT NULL, CARI_REF INTEGER NOT NULL, $bas);\n"
    . "CREATE TABLE STOKGIRISFISIDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, $dty);\nCOMMIT;\nSET TERM ^ ;\n"
    . "CREATE TRIGGER CARIHAREKET_BI FOR CARIHAREKET ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_CARIHAREKET, 1); END^\n"
    . "CREATE TRIGGER STOKGIRISFISIDETAY_BI FOR STOKGIRISFISIDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_STOKGIRISFISIDETAY, 1); END^\n"
    . "CREATE TRIGGER STOKGIRISFISI_AI0 FOR STOKGIRISFISI ACTIVE AFTER INSERT POSITION 0 AS BEGIN IF (NEW.USER_ACT <> 'İptal') THEN BEGIN $cariYaz $gun END END^\n"
    . "CREATE TRIGGER STOKGIRISFISI_BU0 FOR STOKGIRISFISI ACTIVE BEFORE UPDATE POSITION 0 AS BEGIN DELETE FROM CARIHAREKET WHERE BELGE_TIPI = 'SG' AND BELGE_REF = OLD.REF; END^\n"
    . "CREATE TRIGGER STOKGIRISFISI_AU0 FOR STOKGIRISFISI ACTIVE AFTER UPDATE POSITION 0 AS BEGIN IF (NEW.USER_ACT <> 'İptal') THEN BEGIN $cariYaz END ELSE DELETE FROM STOKGIRISFISIDETAY WHERE BELGE_REF = OLD.REF; $gun END^\nSET TERM ; ^\n"
    . "INSERT INTO BIRIMLER VALUES (1, 'ADET');\nINSERT INTO BIRIMLER VALUES (2, 'KG');\nINSERT INTO PARAMS VALUES (20, 'STOK_GIRIS_FISI_NO', 51, '7');\n"
    . $seboFis(201, 5, 12, [[21, 2, 1000, 12.3456, 0, 1], [22, 2, 333, 7.77, 10, 1]], ['irs' => 'İRS-77'])   // iki satır, indirim, kuruş yuvarlaması
    . $seboFis(202, 6, 12, [[21, 2, 500, 0, 0, 0]])                                                         // fiyatsız
    . $seboFis(203, 4, 12, [[21, 2, 100, 5, 0, 0]], ['tarih' => '2026-11-15'])                              // başlangıçtan önce
    . $seboFis(204, 3, 99, [[21, 2, 100, 5, 0, 0]])                                                         // eşli olmayan cari
    . $seboFis(205, 2, 12, [[21, 1, 100, 5, 0, 0]])                                                         // birim farklı
    . $seboFis(206, 1, 12, [[21, 2, 100, 5, 0, 0]], ['iade' => 1])
    . "SET GENERATOR GEN_STOKGIRISFISI TO 300;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/sg.sql') . ' 2>&1');
$sebo = static function (string $s) use ($fb): void { foreach (array_filter(array_map('trim', explode(";\n", $s))) as $x) $fb(rtrim($x, ';')); };   // SEBO programında yapılan işlem
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboStokGirisKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    public function stokGirisGunce(int $sonra, int $limit): array { return $this->o->stokGirisGunce($sonra, $limit); }
    public function stokGirisBasliklarAralik(int $sonra, int $limit): array { return $this->o->stokGirisBasliklarAralik($sonra, $limit); }
    public function stokGirisBasliklarRef(array $refler): array { return $this->o->stokGirisBasliklarRef($refler); }
    public function stokGirisDetaylar(array $belgeRefler): array { return $this->o->stokGirisDetaylar($belgeRefler); }
};
$ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum3.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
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
$is = static fn(string $d = 'kuyrukta'): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = 'stok_giris' AND durum = ?", [$d]);
$bag = static fn(int $ref): array => $sql('SELECT * FROM sebo_stok_giris_bag WHERE sebo_ref = ?', [$ref])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$bfis = static fn(int $fid): array => stok_fis_oku($db, $fid) ?? [];
$sfis = static fn(int $ref): array => $fb("SELECT * FROM STOKGIRISFISI WHERE REF = $ref")[0] ?? [];
$sdet = static fn(int $ref): array => $fb("SELECT * FROM STOKGIRISFISIDETAY WHERE BELGE_REF = $ref ORDER BY SATIR_NO");
$say = static fn(): int => (int)$tek("SELECT COUNT(*) FROM stok_fisler WHERE tur = 'giris'");
$bakiye = static fn(): int => (int)round(100 * (float)$tek("SELECT COALESCE(SUM(CASE WHEN yon = 'A' THEN tutar ELSE -tutar END), 0) FROM cari_hareketler WHERE durum <> 'iptal' AND cari_id = ?", [$URT]));
$seboBakiye = static fn(string $ek = ''): int => (int)round(100 * (float)$fb("SELECT COALESCE(SUM(ALACAK), 0) AS A FROM CARIHAREKET WHERE CARI_REF = 12 AND TARIH >= '2026-12-01' $ek")[0]['A']);
$stokMik = static fn(int $k): int => (int)round(1000 * (float)$tek('SELECT COALESCE(SUM(miktar), 0) FROM stok_hareketler WHERE kart_id = ?', [$k]));
$NEDEN = (string)$tek("SELECT id FROM stok_tanimlar WHERE tur = 'giris_neden' AND kod = 'alis'");
$formu = static fn(array $ek = [], array $satir = []): array => $ek + ['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-21', 'depo' => 'Merkez Depo', 'neden_id' => $NEDEN, 'cari_id' => (string)$URT, 'para_birimi' => 'TRY',
    'evrak_no' => 'EV-1', 'aciklama' => 'BİZDEN', 'istek_anahtari' => bin2hex(random_bytes(12))] + $satir + ['kart_id' => [(string)$URUN, (string)$URUN2], 'miktar' => ['1.250', '40'], 'birim_fiyat' => ['12,5', '8'], 'indirim_orani' => ['', '12,5'], 'kdv_orani' => ['1', '1'], 'lot' => ['L-9', ''], 'satir_aciklama' => ['', '']];

echo "=== 1. Kapılar ===\n";
$once = $say(); $bak0 = $bakiye(); $stk0 = $stokMik($URUN);
$tur();
ok('SEBO fişleri aynada; tablo kurulmadan stok fişleri eskisi gibi', (int)$tek('SELECT COUNT(*) FROM sebo_stok_giris_fisleri') === 6 && $say() === $once && !sebo_sg_hazir($db, 'stok_giris'), $goster([$cikti, array_slice($loglar, -4)]));
$db->exec('ALTER TABLE stok_fis_satirlar DROP COLUMN indirim_orani');   // v712 öncesi kurulum
$r1 = stok_giris_sebo_migrate($db); $r2 = stok_giris_sebo_migrate($db);
ok('kurulum: kolon + tablo, ikinci çalıştırma değişiklik yapmaz', array_column($r1, 'durum') === array_fill(0, 10, 'eklendi') && array_column($r2, 'durum') === array_fill(0, 10, 'var') && sebo_sg_hazir($db, 'stok_giris'), $goster([$r1, $r2]));
$tur();
ok('anahtar kapalıyken fiş açılmaz', $say() === $once && sebo_sg_acik($db, 'stok_giris') === null);
$oge = role_content_flat()['ui.sebo.stok_giris'] ?? null;
ok('içerik izni katalogda, varsayılan kapalı, eski rollere açılmaz', $oge !== null && (int)$oge['since'] === 0 && !in_array('ui.sebo.stok_giris', role_content_expand(['muhasebe.stok_giris_fisleri.read'], 0), true));
ok('başlangıç tarihi olmadan açılmaz', str_contains($hata(static fn() => sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'stok_giris_oto' => '1'], 1)), 'başlangıç tarihi'));
ok('düzeltme kapalıyken açılmaz', str_contains($hata(static fn() => sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'stok_giris_oto' => '1', 'stok_giris_bas' => '2026-12-01'], 1)), 'düzeltme açık'));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'stok_giris_oto' => '1', 'stok_giris_bas' => '2026-12-01'], 1);

echo "\n=== 2. SEBO'dan bize ===\n";
$tur();
$b = $bag(201); $f = $bfis((int)($b['fis_id'] ?? 0));
ok('SEBO fişi bizim Stok Giriş Fişleri\'nde: tarih, cari, depo, irsaliye, belge no', $f && $f['tur'] === 'giris' && $f['tarih'] === '2026-12-20' && (int)$f['cari_id'] === $URT && $f['depo'] === 'Merkez Depo' && $f['evrak_no'] === 'İRS-77' && (int)$b['belge_no'] === 5 && $b['durum'] === 'esit', $goster([$b, $f, array_slice($loglar, -4)]));
$s = $f['satirlar'] ?? [];
ok('satırlar: miktar, fiyat, indirim, KDV', count($s) === 2 && $s[0]['milli'] === 1000000 && (float)$s[0]['birim_fiyat'] === 12.3456 && (float)$s[1]['indirim_orani'] === 10.0 && (int)$s[1]['kdv_orani'] === 1 && (float)$s[0]['tutar'] === 12345.6, $goster($s));
$ft = (float)$sfis(201)['FATURA_TOPLAMI'];
ok('fiş toplamı ve cari alacağı SEBO ile kuruşu kuruşuna aynı', cari_kurus($f['cari_hareket']['tutar'] ?? 0) === (int)round(round($ft, 2) * 100) && cari_kurus($f['toplam_tutar']) + cari_kurus($f['toplam_kdv']) === (int)round(round($ft, 2) * 100), $goster([$ft, $f['cari_hareket'] ?? null]));
$f2 = $bfis((int)($bag(202)['fis_id'] ?? 0));
ok('fiyatsız SEBO fişi: stok girer, cari hareketi yok', $f2 && empty($f2['cari_hareket_id']) && (int)$f2['cari_id'] === $URT && $stokMik($URUN) - $stk0 === 1500000, $goster($f2));
ok('toplam cari bakiyesi iki tarafta aynı (açılan fişler)', $bakiye() - $bak0 === $seboBakiye('AND BELGE_REF IN (201, 202)'), $goster([$bakiye() - $bak0, $seboBakiye()]));
ok('başlangıçtan önceki fiş alınmaz', !$bag(203));
$n = $say(); $tur(); $tur();
ok('yeniden okuma ikinci fiş açmaz', $say() === $n && $n === $once + 2);

echo "\n=== 3. SEBO'da düzeltme ve iptal ===\n";
$eskiId = (int)$bag(201)['fis_id'];
$sebo("UPDATE STOKGIRISFISI SET USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 201;\n");
$tur();
ok('içerik değişmeden kaydedilen fiş yeni sürüm açmaz', (int)$bag(201)['fis_id'] === $eskiId && $say() === $n);
$sebo("UPDATE STOKGIRISFISIDETAY SET MIKTAR = 900, BURUT_TUTAR = 11111.04, KDV_TUTARI = 111.1104, NET_TUTAR = 11222.1504 WHERE BELGE_REF = 201 AND SATIR_NO = 1;\n"
    . "UPDATE STOKGIRISFISI SET BURUT_TOPLAM = 11111.04 + 2587.41, INDIRIM_TOPLAMI = 258.741, ARA_TOPLAM = 13439.709, KDV_TOPLAMI = 134.3971, FATURA_TOPLAMI = 13574.1061, USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 201;\n");
$tur();
$yeniId = (int)$bag(201)['fis_id']; $f = $bfis($yeniId); $e = $bfis($eskiId);
ok('SEBO\'da düzeltilen fiş: yeni hâl geçerli, eski sürüm iptal', $yeniId !== $eskiId && $f['satirlar'][0]['milli'] === 900000 && $f['durum'] === 'gecerli' && $e['durum'] === 'iptal' && $e['iptal_neden'] === STOK_FIS_ESKI_SURUM, $goster([$bag(201), $e['iptal_neden'] ?? '']));
ok('stok ve cari yeni hâle eşit', $stokMik($URUN) - $stk0 === 1400000 && $bakiye() - $bak0 === $seboBakiye('AND BELGE_REF IN (201, 202)'), $goster([$stokMik($URUN) - $stk0, $bakiye() - $bak0, $seboBakiye()]));
$idler = array_map('intval', array_column(stok_fis_listesi($db, 'giris', ['durum' => 'tumu'], 100)['satirlar'], 'id'));
ok('eski sürüm listede görünmez, "İptal" süzgecinde görünür', in_array($yeniId, $idler, true) && !in_array($eskiId, $idler, true) && in_array($eskiId, array_map('intval', array_column(stok_fis_listesi($db, 'giris', ['durum' => 'iptal'], 100)['satirlar'], 'id')), true));
ok('eski sürüm güncel fişe bağlanır', stok_fis_guncel_id($db, $e) === $yeniId);
$sebo("UPDATE STOKGIRISFISI SET USER_ACT = 'İptal', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 202;\n");
$tur();
ok('SEBO\'da iptal → bizde iptal, stok geri', $bfis((int)$bag(202)['fis_id'])['durum'] === 'iptal' && $bag(202)['durum'] === 'iptal' && $stokMik($URUN) - $stk0 === 900000);

echo "\n=== 4. Buraya alınamayan fişler ===\n";
$bek = array_column(sebo_sg_bekleyenler($db, 'stok_giris'), 'neden', 'belge_no');
ok('eşli olmayan cari, farklı birim ve iade nedeniyle bekler', count($bek) === 3 && str_contains($bek[3] ?? '', 'Cari eşlenmemiş') && str_contains($bek[2] ?? '', 'birimi') && str_contains($bek[1] ?? '', 'İade'), $goster($bek));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('cari', '99', 99, '', 'SEBO 99')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('cari', '99', 'cari_kartlar', ?, 1)", [$MUS]);
$sql("UPDATE sebo_stok_giris_bag SET updated_at = '2026-12-01 00:00:00'");
$tur();
ok('cari eşlenince fiş kendiliğinden gelir', ($bag(204)['durum'] ?? '') === 'esit' && (int)$bfis((int)$bag(204)['fis_id'])['cari_id'] === $MUS, $goster($bag(204)));

echo "\n=== 5. Bizden SEBO'ya ===\n";
$rol = ['admin' => false, 'perms' => ['muhasebe.stok_giris_fisleri.read', 'muhasebe.stok.read', 'muhasebe.stok.write', 'muhasebe.stok.create', 'muhasebe.stok.edit']];
$r = $istek('stok_kaydet.php', $formu(), $rol);
ok('izinsiz rol: fiş kaydedilir, SEBO\'ya yazılmadığı söylenir', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'izniniz yok') && $is() === 0, mb_substr($r['govde'], 0, 500));
$izinsiz = (int)($r['j']['id'] ?? 0);
$r = $istek('stok_kaydet.php', $formu());
ok('SEBO kullanıcısı eşli değil: söylenir, iş açılmaz', str_contains((string)($r['j']['uyari'] ?? ''), 'SEBO karşılığı yok') && $is() === 0, mb_substr($r['govde'], 0, 500));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$r = $istek('stok_kaydet.php', $formu(['tarih' => '2026-11-20']));
ok('başlangıçtan önceki tarih SEBO\'ya gitmez', str_contains((string)($r['j']['uyari'] ?? ''), 'başlangıcından') && $is() === 0, mb_substr($r['govde'], 0, 500));
$r = $istek('stok_kaydet.php', $formu(['cari_id' => '']));
ok('carisiz fiş SEBO\'ya gitmez', str_contains((string)($r['j']['uyari'] ?? ''), 'cari') && $is() === 0, mb_substr($r['govde'], 0, 500));
$r = $istek('stok_kaydet.php', $formu());
$fid = (int)($r['j']['id'] ?? 0);
ok('fiş kaydedildi, tek SEBO işi, uyarı yok', $fid > 0 && empty($r['j']['uyari']) && $is() === 1 && str_contains(sebo_sg_durumu($db, $bfis($fid))['metin'] ?? '', 'kaydediliyor'), mb_substr($r['govde'], 0, 500));
$n = $say(); $bak1 = $bakiye(); $sb1 = $seboBakiye();
$tur();
$ref = (int)$tek('SELECT sebo_ref FROM sebo_stok_giris_bag WHERE fis_id = ?', [$fid]); $b = $sfis($ref); $d = $sdet($ref); $bf = $bfis($fid);
ok('SEBO fişi: numara sayaçtan, sayaç ilerledi, cari / şube / kullanıcı / irsaliye', $ref === 301 && (int)$b['BELGE_NO'] === 7 && $fb('SELECT DEGER FROM PARAMS WHERE REF = 20')[0]['DEGER'] === '8' && (int)$b['CARI_REF'] === 12 && (int)$b['SUBE_REF'] === 51
    && $b['USER_NAME'] === 'SEBOKUL1' && $b['USER_ACT'] === 'Eklendi' && $b['IRSALIYE_NO'] === 'EV-1' && $b['TARIH'] === '2026-12-21', $goster([$b, array_slice($loglar, -4)]));
ok('SEBO satırları: miktar, fiyat, indirim, parti', count($d) === 2 && (float)$d[0]['MIKTAR'] === 1250.0 && (float)$d[0]['FIYAT'] === 12.5 && $d[0]['PARTI_NO'] === 'L-9' && (float)$d[1]['INDIRIM_ORANI1'] === 12.5 && (float)$d[1]['INDIRIM_TUTARI1'] === 40.0 && (float)$d[1]['BURUT_TUTAR'] === 320.0, $goster($d));
ok('SEBO cari alacağı = bizdeki dekont', $seboBakiye() - $sb1 === cari_kurus($bf['cari_hareket']['tutar']) && $bakiye() === $bak1, $goster([$seboBakiye() - $sb1, $bf['cari_hareket']]));
$tur(); $tur();
ok('SEBO\'dan geri okununca ikinci fiş açılmaz; durum SEBO belge no', $say() === $n && $bag($ref)['durum'] === 'esit' && (int)$bag($ref)['fis_id'] === $fid && str_starts_with(sebo_sg_durumu($db, $bfis($fid))['metin'] ?? '', 'SEBO belge no: 7'), $goster([$bag($ref), sebo_sg_durumu($db, $bfis($fid))]));
$r = $istek('sebo_stok_giris_kaydet.php', ['islem' => 'gonder', 'id' => (string)$izinsiz], $rol);
ok('düğme ucu izinsiz role kapalı', str_contains((string)$r['hata'], 'forbidden') && $is() === 0, $goster([$r['kod'], $r['hata'], $r['flash']]));
$r = $istek('sebo_stok_giris_kaydet.php', ['islem' => 'gonder', 'id' => (string)$izinsiz]);
$tur();
ok('"Yeniden dene" düğmesi eski fişi yazar', ($r['flash']['type'] ?? $r['flash'][0]['type'] ?? '') !== 'error' && (int)$tek('SELECT belge_no FROM sebo_stok_giris_bag WHERE fis_id = ?', [$izinsiz]) === 8, $goster([$r['flash'], array_slice($loglar, -2)]));
$r = $istek('sebo_stok_giris_kaydet.php', ['islem' => 'gonder', 'id' => (string)$izinsiz]);
ok('ikinci kez yazılamaz', $is() === 0 && str_contains($goster($r['flash']), 'zaten SEBO'), $goster($r['flash']));

echo "\n=== 6. İptal ===\n";
$r = $istek('stok_kaydet.php', ['islem' => 'fis_iptal', 'id' => (string)$fid, 'neden' => 'yanlış miktar']);
ok('iptal önce SEBO\'ya gider; bizde henüz geçerli', !empty($r['j']['ok']) && $is() === 1 && $bfis($fid)['durum'] === 'gecerli' && str_contains((string)$r['j']['mesaj'], 'iptal ediliyor'), mb_substr($r['govde'], 0, 500));
$r = $istek('stok_kaydet.php', ['islem' => 'fis_iptal', 'id' => (string)$fid, 'neden' => 'yanlış miktar']);
ok('ikinci iptal isteği beklemede olduğunu söyler', empty($r['j']['ok']) && str_contains((string)($r['j']['hata'] ?? ''), 'zaten iptal ediliyor') && $is() === 1);
$tur();
ok('SEBO\'da iptal: satırlar ve cari hareketi kalktı', $sfis($ref)['USER_ACT'] === 'İptal' && !$sdet($ref) && !$fb("SELECT REF FROM CARIHAREKET WHERE BELGE_REF = $ref"), $goster([$sfis($ref)['USER_ACT'], array_slice($loglar, -3)]));
ok('onay gelince bizde de iptal, neden yazılı', $bfis($fid)['durum'] === 'iptal' && $bfis($fid)['iptal_neden'] === 'YANLIŞ MİKTAR' && $bag($ref)['durum'] === 'iptal', $goster([$bfis($fid)['iptal_neden'], $bag($ref)]));
$tur();
ok('sonraki okuma bir şey değiştirmez', $bag($ref)['durum'] === 'iptal' && $say() === $n);
$r = $istek('stok_kaydet.php', $formu()); $x = (int)$r['j']['id'];
$r = $istek('stok_kaydet.php', ['islem' => 'fis_iptal', 'id' => (string)$x, 'neden' => 'vazgeçildi']);
ok('kuyruktaki fişin iptali işi geri çeker, SEBO\'ya hiç yazılmaz', !empty($r['j']['ok']) && $is() === 0 && $bfis($x)['durum'] === 'iptal', mb_substr($r['govde'], 0, 400));
$tur();
ok('SEBO\'da fiş açılmadı', (int)$fb('SELECT COUNT(*) AS N FROM STOKGIRISFISI WHERE BELGE_NO = 9')[0]['N'] === 0);

echo "\n=== 7. Hata ve belirsizlik ===\n";
$r = $istek('stok_kaydet.php', $formu()); $x = (int)$r['j']['id']; $kayipSonuc = true;
$tur(); $kayipSonuc = false;
$n = $say(); $rf = (int)$tek('SELECT sebo_ref FROM sebo_stok_giris_bag WHERE fis_id = ?', [$x]);
$tur();
ok('sonuç yolda kaybolsa da fiş iki kez açılmaz', $rf > 0 && $sfis($rf) && $say() === $n && $bag($rf)['durum'] === 'esit' && (int)$bag($rf)['fis_id'] === $x, $goster([$rf, $bag($rf)]));
$sql("UPDATE sebo_sync_jobs SET kilit_zamani = '2026-12-01 00:00:00' WHERE modul = 'stok_giris' AND durum = 'calisiyor'");
$tur(); $tur();
ok('belirsiz iş SEBO\'da aranıp kapanır, yeniden yazılmaz', $is('calisiyor') === 0 && $is('belirsiz') === 0 && (int)$fb('SELECT COUNT(*) AS N FROM STOKGIRISFISI')[0]['N'] === 9, $goster([$sql("SELECT durum, hata_ozet FROM sebo_sync_jobs WHERE modul = 'stok_giris'")->fetchAll(PDO::FETCH_ASSOC), $fb('SELECT REF FROM STOKGIRISFISI')]));
$sebo("UPDATE STOKGIRISFISI SET FTR_REF = 55 WHERE REF = $rf;\n");
$istek('stok_kaydet.php', ['islem' => 'fis_iptal', 'id' => (string)$x, 'neden' => 'deneme']);
$tur();
$du = sebo_sg_durumu($db, $bfis($x));
ok('SEBO\'da faturalanan fiş iptal edilemez: iki tarafta geçerli, neden söylenir', $bfis($x)['durum'] === 'gecerli' && $sfis($rf)['USER_ACT'] === 'Eklendi' && str_contains($du['neden'] ?? '', 'faturaya') && isset($du['tamam']), $goster([$du, $sfis($rf)['USER_ACT']]));
$istek('sebo_stok_giris_kaydet.php', ['islem' => 'tamam', 'id' => (string)$x, 'duzeltme' => (string)($du['tamam'] ?? 0)]);
ok('"Tamam" uyarıyı kapatır', (sebo_sg_durumu($db, $bfis($x))['tur'] ?? '') === 'ok', $goster(sebo_sg_durumu($db, $bfis($x))));
$sebo("ALTER SEQUENCE GEN_STOKGIRISFISI RESTART WITH 1;\n");
$r = $istek('stok_kaydet.php', $formu()); $y = (int)$r['j']['id']; $adet = (int)$fb('SELECT COUNT(*) AS N FROM STOKGIRISFISI')[0]['N'];
$tur();
$du = sebo_sg_durumu($db, $bfis($y));
ok('SEBO sayacı gerideyse yazılmaz; fişte neden ve "Yeniden dene"', ($du['gonder'] ?? '') === 'Yeniden dene' && str_contains($du['neden'], 'sayaç') && (int)$fb('SELECT COUNT(*) AS N FROM STOKGIRISFISI')[0]['N'] === $adet, $goster($du));
$sebo("ALTER SEQUENCE GEN_STOKGIRISFISI RESTART WITH 900;\n");
$istek('sebo_stok_giris_kaydet.php', ['islem' => 'gonder', 'id' => (string)$y]); $tur();
ok('yeniden denenince yazılır', (int)$tek('SELECT sebo_ref FROM sebo_stok_giris_bag WHERE fis_id = ?', [$y]) === 901, $goster([sebo_sg_durumu($db, $bfis($y)), array_slice($loglar, -2)]));

echo "\n=== 7b. Bizde Düzelt ===\n";
$duz = static fn(int $id, array $ek = [], array $satir = []): array => $istek('stok_kaydet.php', $formu($ek + ['islem' => 'fis_duzelt', 'id' => (string)$id], $satir));
$fbSay = static fn(): int => (int)$fb('SELECT COUNT(*) AS N FROM STOKGIRISFISI')[0]['N'];
$adet = $fbSay();
$sebo("UPDATE STOKGIRISFISIDETAY SET ADET = 77 WHERE BELGE_REF = 901 AND SATIR_NO = 1;\nUPDATE STOKGIRISFISI SET VADE = '2027-01-15', IRSALIYE_TARIHI = TARIH, USER_TIME = CURRENT_TIMESTAMP WHERE REF = 901;\n");
$tur();
$no0 = $bfis($y)['fis_no']; $satirRef = (int)$sdet(901)[0]['REF']; $silRef = (int)$sdet(901)[1]['REF']; $stk1 = $stokMik($URUN); $bak1 = $bakiye(); $sb1 = $seboBakiye();
$r = $duz($y, ['tarih' => '2026-12-22', 'aciklama' => 'DÜZELDİ'], ['kart_id' => [(string)$URUN, (string)$URUN], 'miktar' => ['1.300', '50'], 'birim_fiyat' => ['12,5', '10'], 'indirim_orani' => ['', ''], 'lot' => ['L-9', 'L-10']]);
$y2 = (int)($r['j']['id'] ?? 0);
ok('düzeltilen fiş: yeni sürüm aynı numarayla, eski sürüm iptal, tek SEBO işi', !empty($r['j']['ok']) && $y2 > $y && $bfis($y2)['fis_no'] === $no0 && $bfis($y)['iptal_neden'] === STOK_FIS_DUZELTILDI && $is() === 1 && str_contains(sebo_sg_durumu($db, $bfis($y2))['metin'] ?? '', 'Düzeltme SEBO'), mb_substr($r['govde'], 0, 600));
$tur(); $b = $sfis(901); $d = $sdet(901);
ok('SEBO\'da aynı fiş düzeldi: belge no aynı, yeni fiş açılmadı', $fbSay() === $adet && $b['TARIH'] === '2026-12-22' && $b['ACIKLAMA'] === 'DÜZELDİ' && $b['USER_ACT'] === SEBO_DUZELTME_USER_ACT && $b['USER_NAME'] === 'SEBOKUL1', $goster([$b, array_slice($loglar, -4)]));
ok('irsaliye tarihi fiş tarihini izler, farklı vade korunur', $b['IRSALIYE_TARIHI'] === '2026-12-22' && $b['VADE'] === '2027-01-15', $goster([$b['IRSALIYE_TARIHI'], $b['VADE']]));
ok('satırlar: eşleşen yerinde (adedi durur), çıkan silindi, yeni eklendi', count($d) === 2 && (int)$d[0]['REF'] === $satirRef && (float)$d[0]['MIKTAR'] === 1300.0 && (float)$d[0]['ADET'] === 77.0 && $d[1]['PARTI_NO'] === 'L-10' && !$fb("SELECT REF FROM STOKGIRISFISIDETAY WHERE REF = $silRef"), $goster($d));
ok('cari iki tarafta aynı kadar değişti', $bakiye() - $bak1 === $seboBakiye() - $sb1 && $bakiye() !== $bak1 && count($fb('SELECT REF FROM CARIHAREKET WHERE BELGE_REF = 901')) === 1, $goster([$bakiye() - $bak1, $seboBakiye() - $sb1]));
ok('stok yeni miktara eşit', $stokMik($URUN) - $stk1 === 100000, $goster($stokMik($URUN) - $stk1));
$n = $say(); $tur(); $tur();
ok('geri okununca yeni sürüm açılmaz, durum eşit', $say() === $n && (int)$bag(901)['fis_id'] === $y2 && $bag(901)['durum'] === 'esit' && (sebo_sg_durumu($db, $bfis($y2))['tur'] ?? '') === 'ok', $goster([$bag(901), sebo_sg_durumu($db, $bfis($y2))]));
$r = $duz($y);
ok('eski sürüm düzeltilemez', empty($r['j']['ok']) && $say() === $n && $is() === 0, mb_substr($r['govde'], 0, 300));
$ayni = ['tarih' => '2026-12-22', 'aciklama' => 'DÜZELDİ']; $aS = ['kart_id' => [(string)$URUN, (string)$URUN], 'miktar' => ['1.300', '50'], 'birim_fiyat' => ['12,5', '10'], 'indirim_orani' => ['', ''], 'lot' => ['L-9', 'L-10']];
$y3 = (int)($duz($y2, $ayni, $aS)['j']['id'] ?? 0);
ok('SEBO\'yu ilgilendirmeyen düzeltme iş açmaz', $y3 > $y2 && $is() === 0 && (int)$bag(901)['fis_id'] === $y3 && $bag(901)['durum'] === 'esit', $goster($bag(901)));
$y4 = (int)$duz($y3, $ayni, ['miktar' => ['1.400', '50']] + $aS)['j']['id']; $y5 = (int)$duz($y4, $ayni, ['miktar' => ['1.500', '50']] + $aS)['j']['id'];
ok('kuyruktayken yeniden düzeltme: tek iş, son hâl', $is() === 1 && (int)$bag(901)['fis_id'] === $y5);
$tur();
ok('SEBO\'ya yalnız son hâl yazıldı', (float)$sdet(901)[0]['MIKTAR'] === 1500.0 && $bag(901)['durum'] === 'esit', $goster([$bag(901), $sdet(901)]));
$tur();
$y6 = (int)$duz($y5, $ayni, ['miktar' => ['1.600', '50']] + $aS)['j']['id'];
$sebo("UPDATE STOKGIRISFISI SET ACIKLAMA = 'SEBODA DEĞİŞTİ', USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 901;\n");
$tur(); $tur();
$g = (int)$bag(901)['fis_id']; $du = sebo_sg_durumu($db, $bfis($g)) ?? [];
ok('aynı anda SEBO\'da da değişen fiş: SEBO\'daki hâl kalır, kullanıcıya söylenir', $sfis(901)['ACIKLAMA'] === 'SEBODA DEĞİŞTİ' && (float)$sdet(901)[0]['MIKTAR'] === 1500.0 && $g !== $y6 && $bfis($g)['aciklama'] === 'SEBODA DEĞİŞTİ' && $bfis($g)['satirlar'][0]['milli'] === 1500000
    && str_contains($du['metin'] ?? '', 'SEBO\'daki hâli') && str_contains($du['neden'] ?? '', 'değişti') && isset($du['tamam']), $goster([$bag(901), $du, array_slice($loglar, -4)]));
$istek('sebo_stok_giris_kaydet.php', ['islem' => 'tamam', 'id' => (string)$g, 'duzeltme' => (string)($du['tamam'] ?? 0)]);
$sebo("UPDATE STOKGIRISFISI SET FTR_REF = 55 WHERE REF = 901;\n");
$n = $say(); $r = $duz($g, $ayni, $aS); $tur(); $tur();
$g2 = (int)$bag(901)['fis_id']; $du = sebo_sg_durumu($db, $bfis($g2)) ?? [];
ok('faturalanmış fiş SEBO\'da düzeltilmez, neden görünür', (float)$sdet(901)[0]['MIKTAR'] === 1500.0 && str_contains($du['neden'] ?? '', 'faturaya'), $goster([$bag(901), $du]));
if (isset($du['geri'])) { $istek('sebo_stok_giris_kaydet.php', ['islem' => 'sebo_hali', 'id' => (string)$g2]); $g2 = (int)$bag(901)['fis_id']; }
ok('"SEBO\'daki hâline dön": iki taraf aynı', $bfis($g2)['satirlar'][0]['milli'] === 1500000 && $bfis($g2)['durum'] === 'gecerli' && $bag(901)['durum'] === 'esit' && $bfis($g2)['fis_no'] === $no0, $goster([$bag(901), $du]));
$sebo("UPDATE STOKGIRISFISI SET FTR_REF = 0 WHERE REF = 901;\n");
$r = $istek('stok_giris_fisleri.php', [], ['get' => ['duzelt' => (string)$g2]]);
ok('Düzelt formu dolu açılır', $r['kod'] === 200 && str_contains($r['govde'], 'value="fis_duzelt"') && str_contains($r['govde'], 'Güncelle') && str_contains($r['govde'], $no0), mb_substr(strip_tags($r['govde']), 0, 500));
$sql("UPDATE sebo_kopru SET ajan_surum = '1.21.0' WHERE id = 1");
$g3 = (int)$duz($g2, $ayni, ['miktar' => ['1.700', '50']] + $aS)['j']['id'];
ok('eski köprü programında düzeltme bekler ve söylenir', str_contains(sebo_sg_durumu($db, $bfis($g3))['metin'] ?? '', '1.22.0') && $is() === 1);
$tur(); $tur();
ok('yeni köprü bağlanınca yazılır', (float)$sdet(901)[0]['MIKTAR'] === 1700.0 && $bag(901)['durum'] === 'esit', $goster([$bag(901), array_slice($loglar, -3)]));

echo "\n=== 8. Ekran ===\n";
$r = $istek('stok_giris_fisleri.php', [], ['get' => ['id' => (string)$yeniId]]);
ok('liste ve ayrıntı: SEBO numarası, indirim sütunu, bekleyenler, canlı liste', $r['kod'] === 200 && str_contains($r['govde'], 'st-rozet--sebo">SEBO 5<') && str_contains($r['govde'], '>İnd.</th>') && str_contains($r['govde'], 'Buraya alınamayan SEBO fişi: 2') && str_contains($r['govde'], ' data-canli>'), mb_substr(strip_tags($r['govde']), 0, 600));
$r = $istek('stok_giris_fisleri.php', [], ['get' => ['yeni' => '1']]);
ok('form: indirim alanı', substr_count($r['govde'], 'name="indirim_orani[]"') === 2);
$r = $istek('stok_giris_fisleri.php', [], ['get' => ['parca' => 'canli', 'id' => (string)$yeniId]]);
ok('canlı uç: liste + ayrıntı, sayfa kabuğu yok', $r['kod'] === 200 && str_contains($r['govde'], 'id="stListe"') && str_contains($r['govde'], 'id="stDetay"') && !str_contains($r['govde'], '<html'));
$r2 = $istek('stok_giris_fisleri.php', [], ['get' => ['parca' => 'canli', 'id' => (string)$yeniId, 'iz' => md5($r['govde'])]]);
ok('değişiklik yoksa boş yanıt (204)', $r2['kod'] === 204 && trim($r2['govde']) === '', $goster([$r2['kod'], mb_substr($r2['govde'], 0, 200)]));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);
ok('düzeltme kapatılınca eşitleme de kapanır', sebo_gonderim_ayar($db)['stok_giris_oto'] === '0' && sebo_sg_acik($db, 'stok_giris') === null);
$r = $istek('stok_giris_fisleri.php', []);
ok('kapalıyken sayfa eskisi gibi, canlı sorgu yok', $r['kod'] === 200 && !str_contains($r['govde'], ' data-canli>') && !str_contains($r['govde'], 'Buraya alınamayan'));

echo "\n=== 9. Yük doğrulaması ===\n";
$Y = json_decode((string)$tek("SELECT gonderim_yuku FROM sebo_duzeltmeler WHERE modul = 'stok_giris' AND hedef_ref < 0 ORDER BY id DESC LIMIT 1"), true);
$red = static fn(array $y): string => $hata(static fn() => sebo_duzeltme_yuk_dogrula('stok_giris', $y));
ok('geçerli yük kabul', $red($Y) === '');
ok('toplam / satır tutarı tutmayan, miktarı 0, negatif, eksik kimlikli yük reddedilir', str_contains($red(['fis' => ['fatura_toplami' => '1.0000'] + $Y['fis']] + $Y), 'toplam')
    && str_contains($red(['satirlar' => [['burut_tutar' => '1.0000'] + $Y['satirlar'][0], $Y['satirlar'][1]]] + $Y), 'brüt') && $red(['satirlar' => [['miktar' => '0'] + $Y['satirlar'][0]]] + $Y) !== ''
    && $red(['satirlar' => [['fiyat' => '-1'] + $Y['satirlar'][0]]] + $Y) !== '' && $red(['hedef_ref' => 5] + $Y) !== '' && $red(['fis' => ['cari_ref' => 0] + $Y['fis']] + $Y) !== '' && $red(['islem' => 'sil'] + $Y) !== '');

siparis_test_bitir();
