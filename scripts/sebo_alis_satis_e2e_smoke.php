<?php
// =========================================================
// scripts/sebo_alis_satis_e2e_smoke.php — Alış / Satış Faturaları ↔ SEBO, uçtan uca (v728; config/sebo_fatura_belge.php)
//   GERÇEK fatura_kaydet → kuyruk → GERÇEK ajan + SeboAlisYazici / SeboSatisYazici → sentetik Firebird → ayna → bizim fatura.
//   pdo_firebird / isql-fb yoksa ATLANIR.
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
$gen = ''; $sebo0 = '';
foreach (['ALISFATURASI' => ['AF', 'ALISFATURADETAY', 0, 'NEW.NET_TOPLAM', 'ALIS_FATURASI_NO', 30], 'SATISFATURASI' => ['SF', 'SATISFATURADETAY', 'NEW.BELGE_TOPLAMI', 0, 'SATIS_FATURASI_NO', 31]] as $t => [$tip, $dt, $borc, $alacak, $sayac, $pref]) {
    $cy = "INSERT INTO CARIHAREKET (BELGE_TIPI, BELGE_REF, CARI_REF, TARIH, BORC, ALACAK) VALUES ('$tip', NEW.REF, NEW.CARI_REF, NEW.TARIH, " . ($borc === 0 ? '0' : "ROUND($borc, 2)") . ', ' . ($alacak === 0 ? '0' : "ROUND($alacak, 2)") . ');';
    $gun = "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('$tip', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME);";
    $gen .= "CREATE GENERATOR GEN_$t;\nCREATE GENERATOR GEN_$dt;\n"
        . "CREATE TABLE $t (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE NOT NULL, BELGE_NO INTEGER NOT NULL, CARI_REF INTEGER NOT NULL, MH_FIS_REF INTEGER, $bas);\n"
        . "CREATE TABLE $dt (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, $dty);\n";
    $sebo0 .= "SET TERM ^ ;\n"
        . "CREATE TRIGGER {$dt}_BI FOR $dt ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_$dt, 1); END^\n"
        . "CREATE TRIGGER {$t}_AI0 FOR $t ACTIVE AFTER INSERT POSITION 0 AS BEGIN IF (NEW.USER_ACT <> 'İptal') THEN BEGIN $cy $gun END END^\n"
        . "CREATE TRIGGER {$t}_BU0 FOR $t ACTIVE BEFORE UPDATE POSITION 0 AS BEGIN DELETE FROM CARIHAREKET WHERE BELGE_TIPI = '$tip' AND BELGE_REF = OLD.REF; END^\n"
        . "CREATE TRIGGER {$t}_AU0 FOR $t ACTIVE AFTER UPDATE POSITION 0 AS BEGIN IF (NEW.USER_ACT <> 'İptal') THEN BEGIN $cy END ELSE DELETE FROM $dt WHERE BELGE_REF = OLD.REF; $gun END^\nSET TERM ; ^\n"
        . "INSERT INTO PARAMS VALUES ($pref, '$sayac', 51, '7');\n";
}
/** SEBO programının fatura kaydı. satır: [stok, birim, miktar, fiyat, indirim %, kdv %] */
$seboFat = static function (string $t, int $ref, int $no, int $cari, array $satirlar, array $a = []): string {
    $a += ['tarih' => '2026-12-20', 'sube' => 51, 'act' => 'Eklendi', 'iade' => 0, 'tip' => 1];
    $dt = $t === 'ALISFATURASI' ? 'ALISFATURADETAY' : 'SATISFATURADETAY';
    $o = ''; $T = [0, 0, 0];
    foreach ($satirlar as $i => [$stok, $birim, $m, $f, $ind, $kdv]) {
        $b = $m * $f; $in = $b * $ind / 100; $k = ($b - $in) * $kdv / 100;
        $T[0] += $b; $T[1] += $in; $T[2] += $k;
        $o .= "INSERT INTO $dt (BELGE_REF, SATIR_NO, STOK_REF, BIRIM_REF, MIKTAR, FIYAT, INDIRIM_ORANI1, INDIRIM_TUTARI1, KDV_ORANI, KDV_TUTARI, BURUT_TUTAR, NET_TUTAR, INDIRIM_TUTARI2, INDIRIM_TUTARI3, ADET)"
            . sprintf(" VALUES (%d, %d, %d, %d, %.2F, %.4F, %.2F, %.4F, %d, %.4F, %.4F, %.4F, 0, 0, 0);\n", $ref, $i + 1, $stok, $birim, $m, $f, $ind, $in, $kdv, $k, $b, $b - $in + $k);
    }
    $top = $T[0] - $T[1] + $T[2];
    return $o . "INSERT INTO $t (REF, BELGE_NO, TARIH, VADE, CARI_REF, DEPO_REF, SUBE_REF, BURUT_TOPLAM, INDIRIM_TOPLAMI, ARA_TOPLAM, KDV_TOPLAMI, MATRAH_TOPLAMI, NET_TOPLAM, FATURA_TOPLAMI, BELGE_TOPLAMI, RUSUM_TOPLAMI, ILK_TAHSILAT, KDV_TEV_TOPLAMI, FATURA_TIPI, IADE, SAYFA, USER_NAME, USER_ACT, USER_TIME)"
        . sprintf(" VALUES (%d, %d, '%s', '%s', %d, 1, %d, %.4F, %.4F, %.4F, %.4F, %.4F, %.4F, %.4F, %.4F, 0, 0, 0, %d, %d, 1, 'SEBOKUL2', '%s', CURRENT_TIMESTAMP);\n",
            $ref, $no, $a['tarih'], $a['tarih'], $cari, $a['sube'], $T[0], $T[1], $T[0] - $T[1], $T[2], $T[0] - $T[1], $top, $top, $top, $a['tip'], $a['iade'], $a['act']);
};
file_put_contents($GEC . '/sg.sql', "CONNECT '$fdb';\nCREATE GENERATOR GEN_CARIHAREKET;\nCREATE TABLE BIRIMLER (REF INTEGER NOT NULL PRIMARY KEY, KODU VARCHAR(10));\n"
    . "CREATE TABLE CARIHAREKET (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, CARI_REF INTEGER, TARIH DATE, BORC NUMERIC(18,4), ALACAK NUMERIC(18,4));\n"
    . $gen . "COMMIT;\nSET TERM ^ ;\nCREATE TRIGGER CARIHAREKET_BI FOR CARIHAREKET ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_CARIHAREKET, 1); END^\nSET TERM ; ^\n"
    . $sebo0 . "INSERT INTO BIRIMLER VALUES (1, 'ADET');\nINSERT INTO BIRIMLER VALUES (2, 'KG');\n"
    . $seboFat('ALISFATURASI', 201, 5, 12, [[21, 2, 1000, 12.3456, 0, 1], [22, 2, 333, 7.77, 10, 1]])
    . $seboFat('ALISFATURASI', 203, 4, 12, [[21, 2, 100, 5, 0, 0]], ['tarih' => '2026-11-15'])
    . $seboFat('ALISFATURASI', 204, 3, 99, [[21, 2, 100, 5, 0, 0]])
    . $seboFat('ALISFATURASI', 206, 1, 12, [[21, 2, 100, 5, 0, 0]], ['iade' => 1])
    . $seboFat('SATISFATURASI', 401, 5, 12, [[21, 2, 200, 20, 0, 1]])
    . "SET GENERATOR GEN_ALISFATURASI TO 300;\nSET GENERATOR GEN_SATISFATURASI TO 500;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/sg.sql') . ' 2>&1');
$sebo = static function (string $s) use ($fb): void { foreach (array_filter(array_map('trim', explode(";\n", $s))) as $x) $fb(rtrim($x, ';')); };   // SEBO programında yapılan işlem
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboAlisKaynagi, SeboSatisKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    public function alisGunce(int $sonra, int $limit): array { return $this->o->alisGunce($sonra, $limit); }
    public function alisBasliklarAralik(int $sonra, int $limit): array { return $this->o->alisBasliklarAralik($sonra, $limit); }
    public function alisBasliklarRef(array $refler): array { return $this->o->alisBasliklarRef($refler); }
    public function alisDetaylar(array $belgeRefler): array { return $this->o->alisDetaylar($belgeRefler); }
    public function satisGunce(int $sonra, int $limit): array { return $this->o->satisGunce($sonra, $limit); }
    public function satisBasliklarAralik(int $sonra, int $limit): array { return $this->o->satisBasliklarAralik($sonra, $limit); }
    public function satisBasliklarRef(array $refler): array { return $this->o->satisBasliklarRef($refler); }
    public function satisDetaylar(array $belgeRefler): array { return $this->o->satisDetaylar($belgeRefler); }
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
$is = static fn(string $m): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = ? AND durum = 'kuyrukta'", [$m]);
$bag = static fn(string $m, int $ref): array => $sql("SELECT * FROM sebo_{$m}_bag WHERE sebo_ref = ?", [$ref])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$bfat = static fn(int $id): array => fatura_oku($db, $id) ?? [];
$sbas = static fn(string $t, int $ref): array => $fb("SELECT * FROM $t WHERE REF = $ref")[0] ?? [];
$say = static fn(string $tur): int => (int)$tek('SELECT COUNT(*) FROM fatura_belgeler WHERE tur = ?', [$tur]);
$bakiye = static fn(): int => (int)round(100 * (float)$tek("SELECT COALESCE(SUM(CASE WHEN yon = 'A' THEN tutar ELSE -tutar END), 0) FROM cari_hareketler WHERE durum <> 'iptal' AND cari_id = ?", [$URT]));
$seboBakiye = static fn(string $ek = ''): int => (int)round(100 * (float)$fb("SELECT COALESCE(SUM(ALACAK - BORC), 0) AS A FROM CARIHAREKET WHERE CARI_REF = 12 AND TARIH >= '2026-12-01' $ek")[0]['A']);
$stokMik = static fn(int $k): int => (int)round(1000 * (float)$tek('SELECT COALESCE(SUM(miktar), 0) FROM stok_hareketler WHERE kart_id = ?', [$k]));

require_once $ROOT . '/config/fatura_core.php';
$GLOBALS['_fatura_ddl_calistir'] = $GLOBALS['_sebo_ddl_calistir'];
if (!fatura_hazir($db)) fatura_migrate($db);
$r1 = stok_giris_sebo_migrate($db);
ok('bağ tabloları kuruldu', !in_array('hata', array_column($r1, 'durum'), true) && sebo_sg_hazir($db, 'alis_fatura') && sebo_sg_hazir($db, 'satis_fatura'), $goster($r1));
foreach (['alis_fatura' => 'ui.sebo.alis_fatura', 'satis_fatura' => 'ui.sebo.satis_fatura'] as $m => $k) ok("$m izni varsayılan kapalı", (int)(role_content_flat()[$k]['since'] ?? -1) === 0);
$tur();
ok('anahtar kapalı: ayna okunur, fatura açılmaz', (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari') === 4 && $say('alis') === 0 && $say('satis') === 0, $goster([$cikti, array_slice($loglar, -5)]));
$r = $istek('sebo_gonderim_kaydet.php', ['islem' => 'ayar', 'hedef_db' => 'SEBO_DENEME.FDB', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'duzeltme_acik' => '1', 'alis_fatura_oto' => '1', 'alis_fatura_bas' => '2026-12-01', 'satis_fatura_oto' => '1', 'satis_fatura_bas' => '2026-12-01']);
ok('ayar formundan açıldı', sebo_sg_acik($db, 'alis_fatura') === '2026-12-01' && sebo_sg_acik($db, 'satis_fatura') === '2026-12-01', $goster([$r['flash'], $r['hata'], mb_substr($r['govde'], 0, 500)]));

echo "\n=== SEBO'dan bize ===\n";
$bak0 = $bakiye(); $stk0 = $stokMik($URUN);
$tur();
$b = $bag('alis_fatura', 201); $f = $bfat((int)($b['fis_id'] ?? 0));
ok('SEBO alış faturası bizim Alış Faturaları\'nda', $f && $f['tur'] === 'alis' && $f['tarih'] === '2026-12-20' && (int)$f['cari_id'] === $URT && str_starts_with((string)$f['fatura_no'], 'SEBO 5'), $goster([$b, $f, array_slice($loglar, -5)]));
$s = $bag('satis_fatura', 401); $sf = $bfat((int)($s['fis_id'] ?? 0));
ok('SEBO satış faturası bizim Satış Faturaları\'nda', $sf && $sf['tur'] === 'satis' && (int)$sf['cari_id'] === $URT, $goster([$s, $sf]));
ok('cari iki tarafta aynı', $bakiye() - $bak0 === $seboBakiye('AND BELGE_REF IN (201, 401)'), $goster([$bakiye() - $bak0, $seboBakiye('AND BELGE_REF IN (201, 401)')]));
ok('stok faturadan işlendi', $stokMik($URUN) - $stk0 === 800000, $goster($stokMik($URUN) - $stk0));
ok('eski tarihli alınmaz', !$bag('alis_fatura', 203));
$bek = array_column(sebo_sg_bekleyenler($db, 'alis_fatura'), 'neden', 'belge_no');
ok('eşsiz cari ve iade bekler', str_contains($bek[3] ?? '', 'Cari eşlenmemiş'), $goster($bek));
$n = $say('alis'); $tur(); $tur();
ok('yeniden okuma ikinci fatura açmaz', $say('alis') === $n && $say('satis') === 1);
$eski = (int)$b['fis_id'];
$sebo("UPDATE ALISFATURADETAY SET MIKTAR = 900, BURUT_TUTAR = 11111.04, KDV_TUTARI = 111.1104, NET_TUTAR = 11222.1504 WHERE BELGE_REF = 201 AND SATIR_NO = 1;\n"
    . "UPDATE ALISFATURASI SET FATURA_TOPLAMI = 13574.1061, NET_TOPLAM = 13574.1061, BELGE_TOPLAMI = 13574.1061, USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 201;\n");
$tur();
$yeni = (int)$bag('alis_fatura', 201)['fis_id'];
ok('SEBO\'da düzeltme → yeni sürüm aynı numarayla, eskisi iptal, cari eşit', $yeni !== $eski && $bfat($yeni)['fatura_no'] === 'SEBO 5' && $bfat($eski)['durum'] === 'iptal' && $bfat($yeni)['durum'] !== 'iptal' && $bakiye() - $bak0 === $seboBakiye('AND BELGE_REF IN (201, 401)'), $goster([$bag('alis_fatura', 201), $bakiye() - $bak0, array_slice($loglar, -4)]));
$sebo("UPDATE SATISFATURASI SET USER_ACT = 'İptal', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 401;\n");
$tur();
ok('SEBO\'da iptal → bizde iptal', $bfat((int)$bag('satis_fatura', 401)['fis_id'])['durum'] === 'iptal' && $bakiye() - $bak0 === $seboBakiye('AND BELGE_REF IN (201, 401)'), $goster($bag('satis_fatura', 401)));

echo "\n=== Bizden SEBO'ya ===\n";
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
foreach (['alis_fatura' => ['alis', 'ALISFATURASI', 'alış'], 'satis_fatura' => ['satis', 'SATISFATURASI', 'satış']] as $m => [$tur0, $t, $ad]) {
    $form = static fn(array $ek = []): array => $ek + ['islem' => 'belge_kaydet', 'tur' => $tur0, 'tarih' => '2026-12-21', 'depo' => 'Merkez Depo', 'cari_id' => (string)$URT, 'para_birimi' => 'TRY', 'stok_etkisi' => '1', 'eksiye_izin' => '1',
        'aciklama' => 'BİZDEN', 'istek_anahtari' => bin2hex(random_bytes(12)), 'kart_id' => [(string)$URUN], 'miktar' => ['10'], 'birim_fiyat' => ['12,5'], 'kdv_orani' => ['1'], 'iskonto' => [''], 'lot' => ['L-1'], 'satir_aciklama' => ['']] + ($tur0 === 'alis' ? ['fatura_no' => 'TDK-' . bin2hex(random_bytes(3))] : []);
    $r = $istek('fatura_kaydet.php', $form());
    $id = (int)($r['j']['id'] ?? 0);
    ok("$ad: bizde kaydedildi, tek SEBO işi, uyarı yok", $id > 0 && empty($r['j']['uyari']) && $is($m) === 1, mb_substr($r['govde'], 0, 600));
    $sb = $seboBakiye(); $gir = (int)$fb('SELECT COUNT(*) AS N FROM ' . $t)[0]['N'];
    $tur();
    $ref = (int)$tek("SELECT sebo_ref FROM sebo_{$m}_bag WHERE fis_id = ?", [$id]); $h = $sbas($t, $ref);
    ok("$ad: SEBO'da fatura açıldı (kağıt, sayaçtan)", $ref > 0 && (int)$h['BELGE_NO'] === 7 && (int)$h['FATURA_TIPI'] === 1 && (int)$h['CARI_REF'] === 12 && $h['USER_NAME'] === 'SEBOKUL1' && (float)$h['FATURA_TOPLAMI'] === 126.25, $goster([$h, array_slice($loglar, -5)]));
    ok("$ad: SEBO carisi değişti", abs($seboBakiye() - $sb) === 12625, $goster($seboBakiye() - $sb));
    ok("$ad: stok giriş fişi olarak ayrıca gitmez", (int)$tek("SELECT COUNT(*) FROM sebo_duzeltmeler WHERE modul = 'stok_giris'") === 0);
    $k = $say($tur0); $tur(); $tur();
    ok("$ad: geri okununca ikinci fatura açılmaz", $say($tur0) === $k && $bag($m, $ref)['durum'] === 'esit' && (int)$bag($m, $ref)['fis_id'] === $id, $goster([$bag($m, $ref), array_slice($loglar, -3)]));
    $r = $istek('fatura_kaydet.php', ['islem' => 'belge_iptal', 'id' => (string)$id, 'neden' => 'deneme iptali']);
    ok("$ad: iptal önce SEBO'ya gider", !empty($r['j']['ok']) && $is($m) === 1 && $bfat($id)['durum'] !== 'iptal', mb_substr($r['govde'], 0, 600));
    $tur();
    ok("$ad: iki tarafta iptal", $sbas($t, $ref)['USER_ACT'] === 'İptal' && $bfat($id)['durum'] === 'iptal' && $bag($m, $ref)['durum'] === 'iptal', $goster([$sbas($t, $ref)['USER_ACT'], $bfat($id)['durum'], array_slice($loglar, -5)]));
    $r = $istek($tur0 . '_faturalari.php', [], ['get' => ['id' => (string)$id]]);
    ok("$ad ekranı açılır", $r['kod'] === 200 && !str_contains($r['govde'], 'Fatal error'), mb_substr(strip_tags($r['govde']), 0, 400));
}

echo "\n=== SEBO ana sistem: eksik kart ve yanlış birim faturayı durdurmaz ===\n";
$kartEk = static fn(string $t, int $ref, string $ad, int $birim = 0, int $sil = 0) => $sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ek, silindi, kullanim_say, ilk_gorulme) VALUES (?, ?, ?, '', ?, ?, ?, 1, '2026-12-01 00:00:00')", [$t, (string)$ref, $ref, $ad, $birim ? json_encode(['birim_ref' => $birim]) : null, $sil]);
$kartEk('cari', 97, 'YENİ MÜSTAHSİL E2E'); $kartEk('cari', 98, 'SEBODA SİLİNMİŞ CARİ', 0, 1);
$kartEk('stok', 24, 'DEPO İŞÇİLİK E2E', 1); $kartEk('stok', 25, 'NAKLİYE E2E', 1);
$NAK = (int)stok_kart_kaydet($db, ['ad' => 'NAKLİYE E2E', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '20'], 1)['id'];   // eskiden varsayılan kg ile açılmış kart
sebo_esleme_kaydet($db, 'stok', '25', $NAK, false, 'ELLE', 1);
$sebo($seboFat('ALISFATURASI', 251, 251, 97, [[24, 1, 12, 100, 0, 20]]) . $seboFat('ALISFATURASI', 252, 252, 12, [[25, 1, 3, 50, 0, 20]]) . $seboFat('ALISFATURASI', 253, 253, 98, [[21, 2, 10, 5, 0, 1]]));
$tur();
$bek = array_column(sebo_sg_bekleyenler($db, 'alis_fatura'), 'neden', 'belge_no');
ok('durdurulmuşken üçü de bekler; ekrandaki birim farkı nedeni aynen', str_contains($bek[251] ?? '', 'eşlenmemiş') && str_contains($bek[252] ?? '', 'aynı değil') && isset($bek[253]) && sebo_sg_bekleyen_say($db, 'alis_fatura') === count($bek), $goster($bek));
sebo_ana_ac_kapat($db, true, 1);
$sql("UPDATE sebo_alis_fatura_bag SET updated_at = '2026-12-01 00:00:00'");
$tur();
$f = array_map(static fn(int $r): array => $bfat((int)($bag('alis_fatura', $r)['fis_id'] ?? 0)), [251, 252, 253]);
$yerel = static fn(string $t, int $ref): int => (int)$tek('SELECT yerel_id FROM sebo_esleme WHERE tur = ? AND sebo_anahtar = ?', [$t, (string)$ref]);
ok('tek turda üç fatura da bizde', ($f[0]['fatura_no'] ?? '') === 'SEBO 251' && ($f[1]['fatura_no'] ?? '') === 'SEBO 252' && ($f[2]['fatura_no'] ?? '') === 'SEBO 253', $goster([sebo_sg_bekleyenler($db, 'alis_fatura'), array_slice($loglar, -4)]));
ok('yeni stok kartı SEBO birimiyle (adet), eski kg kart adede çevrildi', $tek('SELECT ana_birim FROM stok_kartlar WHERE id = ?', [$yerel('stok', 24)]) === 'adet' && $tek('SELECT ana_birim FROM stok_kartlar WHERE id = ?', [$NAK]) === 'adet' && $stokMik($NAK) === 3000);
ok('SEBO\'da silinmiş cari pasif açıldı, faturası yine geldi', (int)$f[2]['cari_id'] === $yerel('cari', 98) && (int)$tek('SELECT aktif FROM cari_kartlar WHERE id = ?', [$yerel('cari', 98)]) === 0);
$k = $say('alis'); $kk = (int)$tek('SELECT COUNT(*) FROM cari_kartlar'); $tur(); $tur();
ok('sonraki turlar ikinci fatura ya da kart açmaz', $say('alis') === $k && (int)$tek('SELECT COUNT(*) FROM cari_kartlar') === $kk);
ok('SEBO\'ya kart işi gitmez', (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul LIKE 'kart%'") === 0);

siparis_test_bitir();
