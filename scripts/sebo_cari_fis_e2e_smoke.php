<?php
// =========================================================
// scripts/sebo_cari_fis_e2e_smoke.php — Cari Fişler / Cari Dekontlar ↔ SEBO dövizli cari fişi ve cari dekontu, uçtan uca (config/sebo_stok_giris.php motoru + config/sebo_cari_fis.php)
//   GERÇEK cari_kaydet / sebo_cari_fis_kaydet / cari_fisler / cari_dekontlar → kuyruk → GERÇEK ajan + yazıcılar → sentetik Firebird → ek ayna → bizim hareket.
//   1 ayarlar · 2 SEBO'dan bize · 3 bizden SEBO'ya · 4 iptal · 5 ekran. pdo_firebird / isql-fb yoksa ATLANIR.
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

unset($oku, $kaynak, $ajan);
$dc = static fn(int $ref, int $no, int $cari, float $giren, float $cikan, int $dov, string $ac, ?float $dg = null, ?float $dk = null): string
    => sprintf("INSERT INTO DOVIZLIFISHAREKET (REF, TARIH, BELGE_NO, BELGE_TIPI, BELGE_REF, CARI_REF, GIREN, CIKAN, TANIM_REF, SUBE_REF, ACIKLAMA, ACIKLAMA2, HAREKET_SINIFI, ETKISIZ, USER_NAME, USER_ACT, USER_TIME, DOV_REF, DOV_KURU, DOV_GIREN, DOV_CIKAN)"
        . " VALUES (%d, '2026-12-20', %d, 'DC', %d, %d, %.2F, %.2F, 1, 51, '%s', '', 0, 0, 'SEBOKUL2', 'Eklendi', CURRENT_TIMESTAMP, %d, 1, %.2F, %.2F);\n", $ref, $no, $ref, $cari, $giren, $cikan, $ac, $dov, $dg ?? $giren, $dk ?? $cikan);
$cd = static function (int $ref, int $no, array $satirlar, string $ac): string {
    $b = array_sum(array_column($satirlar, 1)); $a = array_sum(array_column($satirlar, 2));
    $s = sprintf("INSERT INTO CARIDEKONT (REF, TARIH, BELGE_NO, TIP_REF, ACIKLAMA, BORC, ALACAK, SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (%d, '2026-12-20', %d, 1, '%s', %.2F, %.2F, 51, 'SEBOKUL2', 'Eklendi', CURRENT_TIMESTAMP);\n", $ref, $no, $ac, $b, $a);
    foreach ($satirlar as $i => [$cari, $borc, $alacak]) $s .= sprintf("INSERT INTO CARIDEKONTDETAY (REF, BELGE_REF, TARIH, CARI_REF, BORC, ALACAK, SUBE_REF, ACIKLAMA, SATIR_NO) VALUES (%d, %d, '2026-12-20', %d, %.2F, %.2F, 51, '%s', %d);\n", $ref * 10 + $i, $ref, $cari, $borc, $alacak, $ac, $i + 1);
    return $s;
};
$gun = static fn(string $t): string => "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('$t', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME);";
file_put_contents($GEC . '/cf.sql', "CONNECT '$fdb';\nCREATE GENERATOR GEN_DOVIZLIFISHAREKET;\nCREATE GENERATOR GEN_CARIDEKONT;\nCREATE GENERATOR GEN_CARIDEKONTDETAY;\nCREATE GENERATOR GEN_CARIHAREKET;\n"
    . "CREATE TABLE CARIKART (REF INTEGER NOT NULL PRIMARY KEY, DOVIZ_REF INTEGER);\nCREATE TABLE DOVIZTANIM (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(10));\n"
    . "CREATE TABLE CARIHAREKET (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, CARI_REF INTEGER, TARIH DATE, BORC NUMERIC(18,4), ALACAK NUMERIC(18,4));\n"
    . "CREATE TABLE DOVIZLIFISHAREKET (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), BELGE_TIPI VARCHAR(2), BELGE_REF INTEGER, CARI_REF INTEGER, GIREN NUMERIC(14,4), CIKAN NUMERIC(14,4), OZEL_KODU VARCHAR(10), TANIM_REF INTEGER,"
    . " SUBE_REF INTEGER, ACIKLAMA VARCHAR(100), ACIKLAMA2 VARCHAR(100), HAREKET_SINIFI NUMERIC(1,0), ETKISIZ NUMERIC(1,0), ILGI_BT VARCHAR(2), ILGI_REF INTEGER, MH_FIS_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP,"
    . " DOV_REF INTEGER, DOV_KURU NUMERIC(14,6), DOV_GIREN NUMERIC(14,4), DOV_CIKAN NUMERIC(14,4));\n"
    . "CREATE TABLE CARIDEKONT (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), TIP_REF INTEGER, OZEL_KODU VARCHAR(10), ACIKLAMA VARCHAR(100), BORC NUMERIC(14,4), ALACAK NUMERIC(14,4), TERS_REF INTEGER, SUBE_REF INTEGER, MH_FIS_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\n"
    . "CREATE TABLE CARIDEKONTDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, TARIH DATE, CARI_REF INTEGER, BELGE_TIPI_REF INTEGER, EVRAK_NO VARCHAR(20), EVRAK_TARIHI DATE, BORC NUMERIC(14,4), ALACAK NUMERIC(14,4), MIKTAR NUMERIC(14,4), SUBE_REF INTEGER, ACIKLAMA VARCHAR(60), HAREKET_SINIFI NUMERIC(1,0), ILGI_BT VARCHAR(2), ILGI_REF INTEGER, SATIR_NO INTEGER, KREDI NUMERIC(1,0));\nCOMMIT;\nSET TERM ^ ;\n"
    . "CREATE TRIGGER CARIHAREKET_BI FOR CARIHAREKET ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_CARIHAREKET, 1); END^\n"
    . "CREATE TRIGGER DC_AI FOR DOVIZLIFISHAREKET ACTIVE AFTER INSERT AS BEGIN " . $gun('DC') . " END^\nCREATE TRIGGER DC_AU FOR DOVIZLIFISHAREKET ACTIVE AFTER UPDATE AS BEGIN " . $gun('DC') . " END^\n"
    . "CREATE TRIGGER CD_AI FOR CARIDEKONT ACTIVE AFTER INSERT AS BEGIN " . $gun('CD') . " END^\n"
    . "CREATE TRIGGER CD_AU FOR CARIDEKONT ACTIVE AFTER UPDATE AS BEGIN IF (NEW.USER_ACT = 'İptal') THEN DELETE FROM CARIDEKONTDETAY WHERE BELGE_REF = OLD.REF; " . $gun('CD') . " END^\nSET TERM ; ^\n"
    . "INSERT INTO DOVIZTANIM VALUES (1, 'TL');\nINSERT INTO DOVIZTANIM VALUES (2, 'USD');\nINSERT INTO CARIKART VALUES (11, 1);\nINSERT INTO CARIKART VALUES (12, 1);\nINSERT INTO CARIKART VALUES (14, 2);\n"
    . "INSERT INTO PARAMS VALUES (41, 'DOVIZLI_FIS_NO', 51, '20');\nINSERT INTO PARAMS VALUES (42, 'CARI_FIS_NO', 51, '8');\n"
    . $dc(101, 18, 14, 250.5, 0, 2, 'SEBODAN USD')
    . $dc(102, 19, 11, 0, 300, 1, 'SEBODAN TL')
    . $dc(103, 17, 14, 40, 0, 2, 'KURLU', 999.0)          // cari dövizinden farklı: açılamaz
    . $cd(201, 6, [[11, 0, 75.25], [12, 75.25, 0]], 'MAHSUP')
    . $cd(202, 7, [[11, 30, 0]], 'TEK SATIR')
    . "SET GENERATOR GEN_DOVIZLIFISHAREKET TO 150;\nSET GENERATOR GEN_CARIDEKONT TO 250;\nSET GENERATOR GEN_CARIDEKONTDETAY TO 3000;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/cf.sql') . ' 2>&1');
$an = 0;
$sebo = static function (string $s) use ($fb, &$an): void { $an++; $s = str_replace("USER_TIME = CURRENT_TIMESTAMP", "USER_TIME = DATEADD($an SECOND TO CURRENT_TIMESTAMP)", $s); foreach (array_filter(array_map('trim', explode(";\n", $s))) as $x) $fb(rtrim($x, ';')); };
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboCariFisKaynagi, SeboEkAynaKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    public function dovizliOku(int $ref): ?array { return $this->o->dovizliOku($ref); }
    public function cariDekontOku(int $ref): ?array { return $this->o->cariDekontOku($ref); }
    private function bizim(string $k): bool { return str_starts_with($k, 'cari_dekont') || $k === 'dovizli_fis'; }
    public function ekAynaImza(string $modul): string { return $this->bizim($modul) ? $this->o->ekAynaImza($modul) : sha1('bos'); }
    public function ekAynaSatirlar(string $kume, int $sonra, int $limit): array { return $this->bizim($kume) ? $this->o->ekAynaSatirlar($kume, $sonra, $limit) : []; }
};
$ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum6.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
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
$bag = static fn(string $m, int $ref): array => $sql("SELECT * FROM sebo_{$m}_bag WHERE sebo_ref = ?", [$ref])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$bagF = static fn(string $m, int $fid): array => $sql("SELECT * FROM sebo_{$m}_bag WHERE fis_id = ?", [$fid])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$har = static fn(int $id): array => cari_hareket_oku($db, $id) ?? [];
$say = static fn(): int => (int)$tek('SELECT COUNT(*) FROM cari_hareketler');
$sayac = static fn(int $ref): string => (string)$fb("SELECT DEGER FROM PARAMS WHERE REF = $ref")[0]['DEGER'];
$ek = static fn(): array => array_slice($loglar, -5);

ok('SEBO tabloları kuruldu', !str_contains($cikti, 'error') && !str_contains($cikti, 'Statement failed'), $cikti);

echo "\n=== 1. Ayarlar ===\n";
$sql("INSERT INTO cari_kartlar (kod, unvan, tip, aktif, para_birimi, created_at) SELECT 'USD01', 'DOLAR CARİSİ', 'musteri', 1, 'USD', created_at FROM cari_kartlar WHERE id = ?", [$MUS]);
$DOL = (int)$db->lastInsertId();
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('cari', '14', 14, '', 'SEBO 14')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('cari', '14', 'cari_kartlar', ?, 1)", [$DOL]);
$rp = array_column(stok_giris_sebo_migrate($db), 'durum', 'adim');
ok('bağ tabloları kuruldu, iki modül hazır', !in_array('hata', $rp, true) && sebo_sg_hazir($db, 'dovizli') && sebo_sg_hazir($db, 'dekont'), $goster($rp));
ok('izinler varsayılan kapalı', (role_content_catalog()['muhasebe_sebo']['SEBO Gönderim']['ui.sebo.dovizli']['since'] ?? null) === 0 && (role_content_catalog()['muhasebe_sebo']['SEBO Gönderim']['ui.sebo.dekont']['since'] ?? null) === 0);
$tur(); $tur();
ok('anahtar kapalı: ayna okunur, hareket açılmaz', (int)$tek('SELECT COUNT(*) FROM sebo_dovizli_fisler') === 3 && (int)$tek('SELECT COUNT(*) FROM sebo_cari_dekontlari') === 2 && $say() === 0, $goster($ek()));
$r = $istek('sebo_gonderim_kaydet.php', ['islem' => 'ayar', 'hedef_db' => 'SEBO_DENEME.FDB', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'duzeltme_acik' => '1', 'dovizli_oto' => '1', 'dovizli_bas' => '2026-12-01', 'dekont_oto' => '1', 'dekont_bas' => '2026-12-01']);
ok('ayar formundan açıldı', sebo_sg_acik($db, 'dovizli') === '2026-12-01' && sebo_sg_acik($db, 'dekont') === '2026-12-01', $goster([$r['flash'], $r['hata'] ?? '']));
$r = $istek('sebo_gonderim.php', [], ['get' => ['sekme' => 'ayar']]);
ok('ayar ekranında iki seçenek', str_contains($r['govde'], 'name="dovizli_oto"') && str_contains($r['govde'], 'name="dekont_bas"'), $r['hata'] ?? '');

echo "\n=== 2. SEBO'dan bize ===\n";
$sql("UPDATE sebo_dovizli_bag SET updated_at = '2026-12-01 00:00:00'");
$tur(); $tur();
$d1 = $har((int)($bag('dovizli', 101)['fis_id'] ?? 0)); $d2 = $har((int)($bag('dovizli', 102)['fis_id'] ?? 0));
ok('dövizli tahsil → USD tahsilat; TL tediye → ödeme', ($d1['tur'] ?? '') === 'tahsilat' && $d1['para_birimi'] === 'USD' && (float)$d1['tutar'] === 250.5 && (int)$d1['cari_id'] === $DOL && ($d2['tur'] ?? '') === 'odeme' && $d2['para_birimi'] === 'TRY', $goster([$bag('dovizli', 101), $d1, $ek()]));
$v = $har((int)($bag('dekont', 201)['fis_id'] ?? 0)); $t = $har((int)($bag('dekont', 202)['fis_id'] ?? 0));
ok('iki satırlı dekont → virman (kaynak alacak); tek satır → borç dekontu', ($v['tur'] ?? '') === 'virman' && (int)$v['cari_id'] === $MUS && $v['yon'] === 'A' && (int)$har((int)$v['bagli_id'])['cari_id'] === $URT && ($t['tur'] ?? '') === 'borc_dekont' && (float)$t['tutar'] === 30.0, $goster([$bag('dekont', 201), $v, $t]));
$bek = sebo_sg_bekleyenler($db, 'dovizli');
ok('kurla çevrilmiş fiş açılmaz, nedeni yazar', count($bek) === 1 && (int)$bek[0]['belge_no'] === 17 && str_contains($bek[0]['neden'], 'döviz'), $goster($bek));
$n = $say(); $tur(); $tur();
ok('yeniden okuma ikinci hareket açmaz', $say() === $n && $n === 5, (string)$n);
$eski = (int)$bag('dovizli', 102)['fis_id'];
$sebo("UPDATE DOVIZLIFISHAREKET SET CIKAN = 310, DOV_CIKAN = 310, USER_ACT = 'Değişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 102;\n");
$tur(); $yeni = (int)$bag('dovizli', 102)['fis_id'];
ok('SEBO\'da düzeltilen fiş yeni sürüm açar, eskisi iptal', $yeni !== $eski && (float)$har($yeni)['tutar'] === 310.0 && $har($eski)['durum'] === 'iptal', $goster([$bag('dovizli', 102), $ek()]));
$sebo("UPDATE CARIDEKONT SET USER_ACT = 'İptal', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 202;\n");
$tur();
ok('SEBO\'da iptal → bizde iptal', $har((int)$bag('dekont', 202)['fis_id'])['durum'] === 'iptal' && $bag('dekont', 202)['durum'] === 'iptal', $goster([$bag('dekont', 202), $ek()]));

echo "\n=== 3. Bizden SEBO'ya ===\n";
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$form = static fn(array $e = []): array => $e + ['islem' => 'hareket_ekle', 'tur' => 'tahsilat', 'cari_id' => (string)$DOL, 'tarih' => '2026-12-21', 'tutar' => '1.200,50', 'para_birimi' => 'USD', 'evrak_no' => 'EV-9', 'aciklama' => 'bizden', 'istek_anahtari' => bin2hex(random_bytes(12))];
$r = $istek('cari_kaydet.php', $form(), ['admin' => false, 'perms' => ['muhasebe.cari_fisler.read', 'muhasebe.cari.read', 'muhasebe.cari.write', 'muhasebe.cari.create']]);
ok('izinsiz rol: kaydedilir, SEBO\'ya yazılmadığı söylenir', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'yazma izniniz yok'), mb_substr($r['govde'], 0, 500) . ($r['hata'] ?? ''));
$r = $istek('cari_kaydet.php', $form()); $x = (int)($r['j']['id'] ?? 0); $tur();
$ref = (int)($bagF('dovizli', $x)['sebo_ref'] ?? 0); $b = $fb("SELECT * FROM DOVIZLIFISHAREKET WHERE REF = $ref")[0] ?? [];
ok('döviz tahsilatı SEBO\'ya yazıldı: sayaçtan numara, döviz alanları', $b && (int)$b['BELGE_NO'] === 20 && $sayac(41) === '21' && (int)$b['DOV_REF'] === 2 && (float)$b['DOV_GIREN'] === 1200.5 && (float)$b['GIREN'] === 1200.5 && (int)$b['CARI_REF'] === 14 && (int)$b['SUBE_REF'] === 51, $goster([$b, $r['govde'], $ek()]));
$n = $say(); $tur(); $tur();
ok('geri okununca ikinci hareket açılmaz', $say() === $n && $bag('dovizli', $ref)['durum'] === 'esit', $goster([$bag('dovizli', $ref)]));
$r = $istek('cari_kaydet.php', $form(['para_birimi' => 'TRY', 'aciklama' => 'yanlış döviz'])); $yd = (int)($r['j']['id'] ?? 0); $tur(); $tur();
ok('cari dövizinden farklı para birimi SEBO\'ya yazılmaz, sayaç harcanmaz', $sayac(41) === '21' && (int)($bagF('dovizli', $yd)['sebo_ref'] ?? 0) === 0, $goster([$bagF('dovizli', $yd), $r['j'], $ek()]));
$r = $istek('cari_kaydet.php', ['islem' => 'virman_ekle', 'kaynak_id' => (string)$MUS, 'hedef_id' => (string)$URT, 'tarih' => '2026-12-21', 'tutar' => '45,10', 'para_birimi' => 'TRY', 'aciklama' => 'mahsup bizden', 'istek_anahtari' => bin2hex(random_bytes(12))]);
$vid = (int)($r['j']['id'] ?? 0); $tur();
$vb = $bagF('dekont', $vid); $vr = (int)($vb['sebo_ref'] ?? 0); $st = $fb("SELECT CARI_REF, BORC, ALACAK, SATIR_NO FROM CARIDEKONTDETAY WHERE BELGE_REF = $vr ORDER BY SATIR_NO");
ok('virman → iki satırlı SEBO dekontu', $vr > 0 && $sayac(42) === '9' && count($st) === 2 && (int)$st[0]['CARI_REF'] === 11 && (float)$st[0]['ALACAK'] === 45.1 && (int)$st[1]['CARI_REF'] === 12 && (float)$st[1]['BORC'] === 45.1, $goster([$r['govde'], $vb, $st, $ek()]));
$n = $say(); $tur(); $tur();
ok('virman geri okununca ikinci kayıt açılmaz', $say() === $n && $bag('dekont', $vr)['durum'] === 'esit', $goster($bag('dekont', $vr)));

echo "\n=== 4. İptal ===\n";
foreach ([['dovizli', $x, $ref, 'DOVIZLIFISHAREKET'], ['dekont', $vid, $vr, 'CARIDEKONT']] as [$m, $id, $sref, $tablo]) {
    $r = $istek('cari_kaydet.php', ['islem' => 'hareket_iptal', 'id' => (string)$id, 'neden' => 'yanlış girildi']);
    ok("$m: iptal önce SEBO'ya gider", !empty($r['j']['ok']) && str_contains((string)($r['j']['mesaj'] ?? ''), 'iptal ediliyor') && $har($id)['durum'] === 'gecerli', mb_substr($r['govde'], 0, 500));
    $tur(); $tur();
    ok("$m: SEBO'da ve bizde iptal", trim((string)$fb("SELECT USER_ACT FROM $tablo WHERE REF = $sref")[0]['USER_ACT']) === 'İptal' && $har($id)['durum'] === 'iptal', $goster([$bag($m, $sref), $ek()]));
}

echo "\n=== 5. Ekran ===\n";
$r = $istek('cari_fisler.php', [], ['get' => ['bas' => '', 'bit' => '']]);
ok('Fişler: SEBO belge no rozeti, bekleyen fiş, yazılamayan fiş kutusu', str_contains($r['govde'], 'SEBO 18') && str_contains($r['govde'], 'Buraya alınamayan SEBO fişi: 1') && str_contains($r['govde'], 'action="sebo_cari_fis_kaydet.php"'), $r['hata'] ?? '');
$r = $istek('cari_dekontlar.php', [], ['get' => ['bas' => '', 'bit' => '']]);
ok('Dekontlar: SEBO belge no rozeti', str_contains($r['govde'], 'SEBO 6'), $r['hata'] ?? '');

siparis_test_bitir();
