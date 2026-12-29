<?php
// =========================================================
// scripts/sebo_transfer_e2e_smoke.php — Transfer Fişleri ↔ SEBO transfer fişi, uçtan uca (v714; config/sebo_stok_giris.php motoru + config/sebo_transfer.php)
//   GERÇEK stok_kaydet / sebo_stok_giris_kaydet / transfer_fisleri → kuyruk → GERÇEK ajan + SeboTransferYazici → sentetik Firebird → ek ayna → bizim fiş.
//   1 kapılar · 2 SEBO'dan bize · 3 SEBO'da düzeltme / iptal / silme · 4 yarım okuma · 5 bekleyenler · 6 bizden SEBO'ya · 7 iptal · 8 hata ve belirsizlik · 9 ekran · 10 yük. pdo_firebird / isql-fb yoksa ATLANIR.
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

unset($oku, $kaynak, $ajan);
$gun = "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ('TR', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME);";
/** SEBO programının transfer kaydı. satır: [stok, miktar] */
$seboFis = static function (int $ref, int $no, int $gonderen, int $alan, array $satirlar, string $tarih = '2026-12-20', string $ac = 'SEBODAN'): string {
    $o = '';
    foreach ($satirlar as $i => [$stok, $m]) $o .= sprintf("INSERT INTO TRANSFERFISIDETAY (BELGE_REF, SATIR_NO, STOK_REF, ADET, MIKTAR, ILK_FIYAT, FIYAT, NET_TUTAR) VALUES (%d, %d, %d, 0, %.2F, 0, 0, 0);\n", $ref, $i + 1, $stok, $m);
    return $o . "INSERT INTO TRANSFERFISI (REF, TARIH, BELGE_NO, BELGE_TOPLAMI, GONDEREN_SUBE_REF, GONDEREN_DEPO_REF, ALAN_SUBE_REF, ALAN_DEPO_REF, ACIKLAMA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME)"
        . " VALUES ($ref, '$tarih', $no, 0, 51, $gonderen, 51, $alan, '$ac', 51, 'SEBOKUL2', 'Eklendi', CURRENT_TIMESTAMP);\n";
};
file_put_contents($GEC . '/tr.sql', "CONNECT '$fdb';\nCREATE GENERATOR GEN_TRANSFERFISI;\nCREATE GENERATOR GEN_TRANSFERFISIDETAY;\n"
    . "CREATE TABLE TRANSFERFISI (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO INTEGER, BELGE_TOPLAMI NUMERIC(18,4), GONDEREN_SUBE_REF INTEGER, GONDEREN_DEPO_REF INTEGER, ALAN_SUBE_REF INTEGER, ALAN_DEPO_REF INTEGER,"
    . " ACIKLAMA CHAR(100), SUBE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\n"
    . "CREATE TABLE TRANSFERFISIDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, STOK_REF INTEGER, ADET NUMERIC(12,2), MIKTAR NUMERIC(12,2), ILK_FIYAT NUMERIC(18,4), FIYAT NUMERIC(18,4), NET_TUTAR NUMERIC(18,4), PARTI_NO VARCHAR(15), ACIKLAMA VARCHAR(60), SATIR_NO INTEGER);\nCOMMIT;\nSET TERM ^ ;\n"
    . "CREATE TRIGGER TRANSFERFISIDETAY_BI FOR TRANSFERFISIDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_TRANSFERFISIDETAY, 1); END^\n"
    . "CREATE TRIGGER TRANSFERFISI_AI0 FOR TRANSFERFISI ACTIVE AFTER INSERT POSITION 0 AS BEGIN $gun END^\n"
    . "CREATE TRIGGER TRANSFERFISI_AU0 FOR TRANSFERFISI ACTIVE AFTER UPDATE POSITION 0 AS BEGIN IF (NEW.USER_ACT = 'İptal') THEN DELETE FROM TRANSFERFISIDETAY WHERE BELGE_REF = OLD.REF; $gun END^\n"
    . "CREATE TRIGGER TRANSFERFISI_AD0 FOR TRANSFERFISI ACTIVE AFTER DELETE POSITION 0 AS BEGIN DELETE FROM TRANSFERFISIDETAY WHERE BELGE_REF = OLD.REF; END^\nSET TERM ; ^\n"
    . "INSERT INTO PARAMS VALUES (21, 'TRANSFER_FISI_NO', 51, '12');\n"
    . $seboFis(201, 5, 61, 62, [[21, 1000], [22, 333]])
    . $seboFis(202, 6, 62, 61, [[21, 250]])
    . $seboFis(203, 4, 61, 62, [[21, 10]], '2026-11-15')      // başlangıçtan önce
    . $seboFis(204, 3, 61, 69, [[21, 40]])                    // alan depo eşlenmemiş
    . $seboFis(205, 2, 61, 62, [[23, 40]])                    // birim farklı
    . $seboFis(206, 1, 61, 63, [[21, 40]])                    // iki SEBO deposu bizde aynı depo
    . $seboFis(207, 11, 61, 62, [[21, 10.5]])                 // kesirli kg
    . "SET GENERATOR GEN_TRANSFERFISI TO 300;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/tr.sql') . ' 2>&1');
$an = 0;   // art arda düzeltmeler aynı saniyeye düşmesin
$sebo = static function (string $s) use ($fb, &$an): void { $an++; $s = str_replace("'Degişti', USER_TIME = CURRENT_TIMESTAMP", "'Degişti', USER_TIME = DATEADD($an SECOND TO CURRENT_TIMESTAMP)", $s); foreach (array_filter(array_map('trim', explode(";\n", $s))) as $x) $fb(rtrim($x, ';')); };   // SEBO programında yapılan işlem
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboEkAynaKaynagi, SeboTransferKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    public function ekAynaImza(string $modul): string { return $modul === 'transfer' ? $this->o->ekAynaImza($modul) : sha1($modul); }
    public function ekAynaSatirlar(string $kume, int $sonra, int $limit): array { return str_starts_with($kume, 'transfer') ? $this->o->ekAynaSatirlar($kume, $sonra, $limit) : []; }
    public function transferOku(int $ref): ?array { return $this->o->transferOku($ref); }
};
$kesik = false;   // satır isteği yolda düşer: başlıklar yeni, satırlar eski
$tasimaTr = static function (string $govde, array $baslik) use ($tasima, &$kesik): array {
    if ($kesik && (json_decode($govde, true)['kume'] ?? '') === 'transfer_detay') return ['kod' => 0, 'govde' => ''];
    return $tasima($govde, $baslik);
};
$ajan = new KopruAjani($anahtar, $kaynak, $tasimaTr, new AjanDurum($GEC . '/durum4.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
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
$is = static fn(string $d = 'kuyrukta'): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = 'transfer' AND durum = ?", [$d]);
$bag = static fn(int $ref): array => $sql('SELECT * FROM sebo_transfer_bag WHERE sebo_ref = ?', [$ref])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$bagF = static fn(int $fid): array => $sql('SELECT * FROM sebo_transfer_bag WHERE fis_id = ?', [$fid])->fetchAll(PDO::FETCH_ASSOC)[0] ?? [];
$bfis = static fn(int $fid): array => stok_fis_oku($db, $fid) ?? [];
$sfis = static fn(int $ref): array => $fb("SELECT * FROM TRANSFERFISI WHERE REF = $ref")[0] ?? [];
$sdet = static fn(int $ref): array => $fb("SELECT * FROM TRANSFERFISIDETAY WHERE BELGE_REF = $ref ORDER BY SATIR_NO");
$say = static fn(): int => (int)$tek("SELECT COUNT(*) FROM stok_fisler WHERE tur = 'transfer'");
$mik = static fn(string $depo, int $k): int => (int)round(1000 * (float)$tek('SELECT COALESCE(SUM(miktar), 0) FROM stok_hareketler WHERE depo = ? AND kart_id = ?', [$depo, $k]));
$du = static fn(int $fid): array => sebo_sg_durumu($db, $bfis($fid)) ?? [];
$formu = static fn(array $ek = [], array $satir = []): array => $ek + ['islem' => 'fis_kaydet', 'tur' => 'transfer', 'tarih' => '2026-12-21', 'depo' => 'Merkez Depo', 'hedef_depo' => 'Şube Depo', 'evrak_no' => 'EV-9', 'aciklama' => 'BİZDEN',
    'eksiye_izin' => '1', 'istek_anahtari' => bin2hex(random_bytes(12))] + $satir + ['kart_id' => [(string)$URUN, (string)$URUN2], 'miktar' => ['1.250', '40'], 'birim' => ['kg', 'kg'], 'lot' => ['L-9', ''], 'satir_aciklama' => ['', 'NOT']];

ok('SEBO tabloları kuruldu', !str_contains($cikti, 'error') && !str_contains($cikti, 'Statement failed'), $cikti);

echo "\n=== 1. Kapılar ===\n";
$SUBE = (int)$tek("SELECT id FROM depolar WHERE ad = 'Şube Depo'");
if ($SUBE === 0) { $sql("INSERT INTO depolar (kod, ad, ad_anahtar, created_at) VALUES ('D2', 'Şube Depo', 'sube depo', '2026-12-01 00:00:00')"); $SUBE = (int)$db->lastInsertId(); }
foreach ([[61, $DEPO, 1], [62, $SUBE, 1], [63, $DEPO, 0]] as [$ref, $yid, $bir]) {
    $sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('depo', ?, ?, '', ?)", [(string)$ref, $ref, 'SEBO DEPO ' . $ref]);
    $sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('depo', ?, 'depolar', ?, ?)", [(string)$ref, $yid, $bir]);
}
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ek) VALUES ('stok', '23', 23, '', 'SEBO 23', '{\"birim_ref\":\"1\"}')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('stok', '23', 'stok_kartlar', ?, 0)", [$URUN]);
$sql("UPDATE sebo_kartlar SET ek = '{\"birim_ref\":\"2\"}' WHERE tur = 'stok' AND sebo_ref IN (21, 22)");
ok('tablo yokken eşitleme hazır değil, stok giriş tablosu ayrı', !sebo_sg_hazir($db, 'transfer'));
$rp = array_column(stok_giris_sebo_migrate($db), 'durum', 'adim');
ok('migrate: transfer bağ tablosu kuruldu, ikinci çalıştırma "var"', ($rp['sebo_transfer_bag'] ?? '') === 'eklendi' && sebo_sg_hazir($db, 'transfer') && array_unique(array_column(stok_giris_sebo_migrate($db), 'durum')) === ['var'], $goster($rp));
ok('izin varsayılan kapalı ve stok girişinden ayrı', (role_content_catalog()['muhasebe_sebo']['SEBO Gönderim']['ui.sebo.transfer']['since'] ?? null) === 0);
$once = $say();
$tur();
ok('anahtar kapalı: ayna okunur, fiş açılmaz', (int)$tek('SELECT COUNT(*) FROM sebo_transfer_fisleri') === 7 && $say() === $once && !$bag(201), $goster(array_slice($loglar, -4)));
ok('başlangıç tarihi olmadan açılamaz', str_contains($hata(static fn() => sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'transfer_oto' => '1'], 1)), 'Transfer fişi eşitlemesi'));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'transfer_oto' => '1', 'transfer_bas' => '2026-12-01'], 1);
ok('açıldı; stok giriş eşitlemesi kapalı kaldı', sebo_sg_acik($db, 'transfer') === '2026-12-01' && sebo_gonderim_ayar($db)['stok_giris_oto'] === '0');

echo "\n=== 2. SEBO'dan bize ===\n";
$m0 = [$mik('Merkez Depo', $URUN), $mik('Şube Depo', $URUN)];
$tur();
$f = $bfis((int)($bag(201)['fis_id'] ?? 0));
ok('SEBO transferi bizde açıldı: depolar, tarih, satırlar, parti; cari yok', $f && $f['tur'] === 'transfer' && $f['depo'] === 'Merkez Depo' && $f['hedef_depo'] === 'Şube Depo' && $f['tarih'] === '2026-12-20' && count($f['satirlar']) === 2
    && $f['satirlar'][0]['milli'] === 1000000 && $f['aciklama'] === 'SEBODAN' && $f['cari_id'] === null, $goster([$bag(201), $f]));
ok('iki yönde taşıma stoğa işlendi (-1000 +250 / +1000 -250)', $mik('Merkez Depo', $URUN) - $m0[0] === -750000 && $mik('Şube Depo', $URUN) - $m0[1] === 750000, $goster([$mik('Merkez Depo', $URUN), $mik('Şube Depo', $URUN), $m0]));
ok('başlangıçtan önceki fiş alınmaz', !$bag(203));
$n = $say(); $tur(); $tur();
ok('yeniden okuma ikinci fiş açmaz', $say() === $n && $n === $once + 2, $goster([$n, $once]));

echo "\n=== 3. SEBO'da düzeltme, iptal, silme ===\n";
$eskiId = (int)$bag(201)['fis_id'];
$db->exec("UPDATE stok_fisler SET evrak_no = 'EVRAK-1' WHERE id = $eskiId");
$sebo("UPDATE TRANSFERFISI SET USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 201;\n");
$tur();
ok('içerik değişmeden kaydedilen fiş yeni sürüm açmaz', (int)$bag(201)['fis_id'] === $eskiId && $say() === $n);
$sebo("UPDATE TRANSFERFISIDETAY SET MIKTAR = 900 WHERE BELGE_REF = 201 AND SATIR_NO = 1;\nUPDATE TRANSFERFISI SET USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 201;\n");
$tur();
$yeniId = (int)$bag(201)['fis_id']; $f = $bfis($yeniId); $e = $bfis($eskiId);
ok('SEBO\'da düzeltilen fiş: yeni hâl geçerli, eski sürüm iptal, evrak no korunur', $yeniId !== $eskiId && $f['satirlar'][0]['milli'] === 900000 && $e['durum'] === 'iptal' && $e['iptal_neden'] === STOK_FIS_ESKI_SURUM && $f['evrak_no'] === 'EVRAK-1', $goster([$bag(201), $e['iptal_neden'] ?? '', $f['evrak_no'] ?? '']));
ok('stok yeni hâle eşit', $mik('Merkez Depo', $URUN) - $m0[0] === -650000 && $mik('Şube Depo', $URUN) - $m0[1] === 650000);
ok('eski sürüm güncel fişe bağlanır', stok_fis_guncel_id($db, $bfis($eskiId)) === $yeniId);
$sebo("UPDATE TRANSFERFISI SET USER_ACT = 'İptal', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 202;\n");
$tur();
ok('SEBO\'da iptal → bizde iptal, stok geri', $bfis((int)$bag(202)['fis_id'])['durum'] === 'iptal' && $bag(202)['durum'] === 'iptal' && $mik('Merkez Depo', $URUN) - $m0[0] === -900000);
$sebo($seboFis(210, 8, 61, 62, [[21, 5]]));
$tur(); $sil = (int)($bag(210)['fis_id'] ?? 0);
$sebo("DELETE FROM TRANSFERFISI WHERE REF = 210;\n");
$tur(); $n = $say(); $tur();
ok('SEBO\'da silinen fiş bizde iptal olur (bir kez)', $sil > 0 && $bfis($sil)['durum'] === 'iptal' && $bfis($sil)['iptal_neden'] === 'SEBO\'DA SİLİNDİ' && $bag(210)['durum'] === 'iptal' && $say() === $n, $goster([$bag(210), $bfis($sil)['iptal_neden'] ?? '']));

echo "\n=== 4. Yarım kalan okuma ===\n";
$sebo("UPDATE TRANSFERFISIDETAY SET MIKTAR = 800 WHERE BELGE_REF = 201 AND SATIR_NO = 1;\nUPDATE TRANSFERFISI SET USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 201;\n" . $seboFis(211, 7, 61, 62, [[21, 7]]));
$kesik = true; $hata($tur);
sebo_sg_tetik($db, 'transfer');
ok('başlıklar geldi, satırlar gelmedi: hiçbir fiş işlenmez', (int)$tek('SELECT COUNT(*) FROM sebo_transfer_fisleri WHERE sebo_ref = 211') === 1 && !$bag(211) && (int)$bag(201)['fis_id'] === $yeniId, $goster([$bag(211), $bag(201)]));
$kesik = false; $tur();
ok('okuma tamamlanınca ikisi de işlenir', ($bag(211)['durum'] ?? '') === 'esit' && $bfis((int)$bag(201)['fis_id'])['satirlar'][0]['milli'] === 800000, $goster([$bag(211), $bag(201)]));
$yeniId = (int)$bag(201)['fis_id'];

$sebo("UPDATE TRANSFERFISIDETAY SET MIKTAR = 790 WHERE BELGE_REF = 201 AND SATIR_NO = 1;\n");   // başlığa dokunmadan (USER_TIME aynı)
$tur();
ok('yalnız satırı değişen fiş de yenilenir', (int)$bag(201)['fis_id'] !== $yeniId && $bfis((int)$bag(201)['fis_id'])['satirlar'][0]['milli'] === 790000, $goster($bag(201)));
$yeniId = (int)$bag(201)['fis_id']; $n = $say(); $tur();
ok('sonraki okuma yeni sürüm açmaz', $say() === $n && (int)$bag(201)['fis_id'] === $yeniId);

echo "\n=== 5. Buraya alınamayan fişler ===\n";
$bek = sebo_sg_bekleyenler($db, 'transfer'); $bn = array_column($bek, 'neden', 'belge_no');
ok('eşlenmemiş depo, farklı birim, aynı depoya eşleme, kesirli kg nedeniyle bekler', count($bek) === 4 && str_contains($bn[11] ?? '', 'tam sayı') && str_contains($bn[3] ?? '', 'Alan depo eşlenmemiş') && str_contains($bn[2] ?? '', 'birimi') && str_contains($bn[1] ?? '', 'aynı depoya'), $goster($bek));
ok('özet: gönderen → alan', in_array('SEBO DEPO 61 → ?', array_column($bek, 'ozet'), true), $goster($bek));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('depo', '69', 69, '', 'SEBO DEPO 69')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('depo', '69', 'depolar', ?, 0)", [$SUBE]);
$sql("UPDATE sebo_transfer_bag SET updated_at = '2026-12-01 00:00:00'");
$tur();
ok('depo eşlenince fiş kendiliğinden gelir', ($bag(204)['durum'] ?? '') === 'esit' && $bfis((int)$bag(204)['fis_id'])['hedef_depo'] === 'Şube Depo', $goster($bag(204)));

echo "\n=== 6. Bizden SEBO'ya ===\n";
$rol = ['admin' => false, 'perms' => ['muhasebe.transfer_fisleri.read', 'muhasebe.stok.read', 'muhasebe.stok.write', 'muhasebe.stok.create', 'muhasebe.stok.edit', 'ui.sebo.stok_giris']];
$r = $istek('stok_kaydet.php', $formu(), $rol);
ok('izinsiz rol (stok giriş izni yetmez): fiş kaydedilir, SEBO\'ya yazılmadığı söylenir', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'transfer fişi yazma izniniz yok') && $is() === 0, mb_substr($r['govde'], 0, 500));
$izinsiz = (int)($r['j']['id'] ?? 0);
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$r = $istek('stok_kaydet.php', $formu());
$fid = (int)($r['j']['id'] ?? 0);
ok('fiş kaydedildi, tek SEBO işi', $fid > 0 && !str_contains((string)($r['j']['uyari'] ?? ''), 'SEBO') && $is() === 1 && str_contains($du($fid)['metin'] ?? '', 'kaydediliyor'), mb_substr($r['govde'], 0, 500));
$n = $say();
$tur();
$ref = (int)($bagF($fid)['sebo_ref'] ?? 0); $b = $sfis($ref); $d = $sdet($ref);
ok('SEBO fişi: numara sayaçtan, sayaç ilerledi, depolar / şubeler / kullanıcı', $ref === 301 && (int)$b['BELGE_NO'] === 12 && $fb('SELECT DEGER FROM PARAMS WHERE REF = 21')[0]['DEGER'] === '13' && (int)$b['GONDEREN_DEPO_REF'] === 61 && (int)$b['ALAN_DEPO_REF'] === 62
    && (int)$b['GONDEREN_SUBE_REF'] === 51 && (int)$b['ALAN_SUBE_REF'] === 51 && (int)$b['SUBE_REF'] === 51 && $b['USER_NAME'] === 'SEBOKUL1' && $b['USER_ACT'] === 'Eklendi' && $b['ACIKLAMA'] === 'BİZDEN', $goster([$b, array_slice($loglar, -4)]));
ok('SEBO satırları: miktar, parti, açıklama; fiyat 0', count($d) === 2 && (float)$d[0]['MIKTAR'] === 1250.0 && $d[0]['PARTI_NO'] === 'L-9' && $d[1]['ACIKLAMA'] === 'NOT' && (float)$d[0]['FIYAT'] === 0.0, $goster($d));
$tur(); $tur();
ok('SEBO\'dan geri okununca ikinci fiş açılmaz; durum SEBO belge no', $say() === $n && $bag($ref)['durum'] === 'esit' && (int)$bag($ref)['fis_id'] === $fid && str_starts_with($du($fid)['metin'] ?? '', 'SEBO belge no: 12'), $goster([$bag($ref), $du($fid)]));
$r = $istek('sebo_stok_giris_kaydet.php', ['islem' => 'gonder', 'id' => (string)$izinsiz], $rol);
ok('düğme ucu izinsiz role kapalı', str_contains((string)$r['hata'], 'forbidden') && $is() === 0, $goster([$r['kod'], $r['hata'], $r['flash']]));
$istek('sebo_stok_giris_kaydet.php', ['islem' => 'gonder', 'id' => (string)$izinsiz]);
$tur();
ok('"Yeniden dene" düğmesi eski fişi yazar', (int)($bagF($izinsiz)['belge_no'] ?? 0) === 13, $goster(array_slice($loglar, -2)));
$sql("UPDATE sebo_esleme SET birincil = 0 WHERE tur = 'depo' AND sebo_anahtar = '62'");
$r = $istek('stok_kaydet.php', $formu());
ok('hedef depo SEBO\'da eşli değilse söylenir', str_contains((string)($r['j']['uyari'] ?? ''), 'hedef depo') && $is() === 0, mb_substr($r['govde'], 0, 400));
$sql("UPDATE sebo_esleme SET birincil = 1 WHERE tur = 'depo' AND sebo_anahtar = '62'");

echo "\n=== 7. İptal ===\n";
$r = $istek('stok_kaydet.php', ['islem' => 'fis_iptal', 'id' => (string)$fid, 'neden' => 'yanlış depo']);
ok('iptal önce SEBO\'ya gider; bizde henüz geçerli', !empty($r['j']['ok']) && $is() === 1 && $bfis($fid)['durum'] === 'gecerli', mb_substr($r['govde'], 0, 500));
$tur();
ok('SEBO\'da iptal, satırlar kalktı; bizde de iptal, neden yazılı', $sfis($ref)['USER_ACT'] === 'İptal' && !$sdet($ref) && $bfis($fid)['durum'] === 'iptal' && $bfis($fid)['iptal_neden'] === 'YANLIŞ DEPO' && $bag($ref)['durum'] === 'iptal', $goster([$bag($ref), array_slice($loglar, -3)]));
$n = $say(); $tur();
ok('sonraki okuma bir şey değiştirmez', $bag($ref)['durum'] === 'iptal' && $say() === $n);
$r = $istek('stok_kaydet.php', $formu()); $x = (int)$r['j']['id'];
$istek('stok_kaydet.php', ['islem' => 'fis_iptal', 'id' => (string)$x, 'neden' => 'vazgeçildi']);
ok('kuyruktaki fişin iptali işi geri çeker', $is() === 0 && $bfis($x)['durum'] === 'iptal');
$x = (int)$bag(204)['fis_id'];
$istek('stok_kaydet.php', ['islem' => 'fis_iptal', 'id' => (string)$x, 'neden' => 'deneme']);
$sebo("INSERT INTO TRANSFERFISIDETAY (BELGE_REF, SATIR_NO, STOK_REF, MIKTAR) VALUES (204, 2, 22, 5);\nUPDATE TRANSFERFISI SET USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 204;\n");
$tur();
$y = (int)$bag(204)['fis_id'];
ok('iptal gidene kadar SEBO\'da değişen fiş iptal edilmez; değişiklik bize gelir, neden söylenir', $sfis(204)['USER_ACT'] !== 'İptal' && $bfis($y)['durum'] === 'gecerli' && count($bfis($y)['satirlar']) === 2 && str_contains($du($y)['neden'] ?? '', 'değişti'), $goster([$bag(204), $du($y)]));

echo "\n=== 8. Hata ve belirsizlik ===\n";
$adet = static fn(): int => (int)$fb('SELECT COUNT(*) AS N FROM TRANSFERFISI')[0]['N'];
$a0 = $adet();
$r = $istek('stok_kaydet.php', $formu()); $x = (int)$r['j']['id']; $kayipSonuc = true;
$tur(); $kayipSonuc = false;
$n = $say(); $rf = (int)($bagF($x)['sebo_ref'] ?? 0);
$tur();
ok('sonuç yolda kaybolsa da fiş iki kez açılmaz', $rf > 0 && $sfis($rf) && $say() === $n && $bag($rf)['durum'] === 'esit' && (int)$bag($rf)['fis_id'] === $x, $goster([$rf, $bag($rf)]));
$sql("UPDATE sebo_sync_jobs SET kilit_zamani = '2026-12-01 00:00:00' WHERE modul = 'transfer' AND durum = 'calisiyor'");
$tur(); $tur();
ok('belirsiz iş SEBO\'da aranıp kapanır, yeniden yazılmaz', $is('calisiyor') === 0 && $is('belirsiz') === 0 && $adet() === $a0 + 1, $goster($sql("SELECT durum, hata_ozet FROM sebo_sync_jobs WHERE modul = 'transfer'")->fetchAll(PDO::FETCH_ASSOC)));
$sebo("ALTER SEQUENCE GEN_TRANSFERFISI RESTART WITH 1;\n");
$r = $istek('stok_kaydet.php', $formu()); $y = (int)$r['j']['id']; $a0 = $adet();
$tur();
ok('SEBO sayacı gerideyse yazılmaz; fişte neden ve "Yeniden dene"', ($du($y)['gonder'] ?? '') === 'Yeniden dene' && str_contains($du($y)['neden'], 'sayaç') && $adet() === $a0, $goster($du($y)));
$sebo("ALTER SEQUENCE GEN_TRANSFERFISI RESTART WITH 900;\n");
$istek('sebo_stok_giris_kaydet.php', ['islem' => 'gonder', 'id' => (string)$y]); $tur();
ok('yeniden denenince yazılır', (int)($bagF($y)['sebo_ref'] ?? 0) === 901, $goster([$du($y), array_slice($loglar, -2)]));

echo "\n=== 8b. Bizde Düzelt ===\n";
$duz = static fn(int $id, array $ek = [], array $satir = []): array => $istek('stok_kaydet.php', $formu($ek + ['islem' => 'fis_duzelt', 'id' => (string)$id], $satir));
$tur(); $a0 = $adet(); $no0 = $bfis($y)['fis_no']; $sr = (int)$sdet(901)[0]['REF']; $m1 = [$mik('Merkez Depo', $URUN), $mik('Şube Depo', $URUN)];
$r = $duz($y, ['aciklama' => 'DÜZELDİ'], ['kart_id' => [(string)$URUN], 'miktar' => ['1.300'], 'birim' => ['kg'], 'lot' => ['L-9'], 'satir_aciklama' => ['']]);
$y2 = (int)($r['j']['id'] ?? 0);
ok('düzeltilen transfer: aynı numara, tek SEBO işi', $y2 > $y && $bfis($y2)['fis_no'] === $no0 && $bfis($y)['iptal_neden'] === STOK_FIS_DUZELTILDI && $is() === 1, mb_substr($r['govde'], 0, 500));
$tur(); $b = $sfis(901); $d = $sdet(901);
ok('SEBO\'da aynı fiş düzeldi: satır yerinde, çıkan satır silindi', $adet() === $a0 && $b['ACIKLAMA'] === 'DÜZELDİ' && $b['USER_ACT'] === SEBO_DUZELTME_USER_ACT && count($d) === 1 && (int)$d[0]['REF'] === $sr && (float)$d[0]['MIKTAR'] === 1300.0, $goster([$b, $d, array_slice($loglar, -4)]));
ok('stok iki depoda yeni miktara göre', $mik('Merkez Depo', $URUN) - $m1[0] === -50000 && $mik('Şube Depo', $URUN) - $m1[1] === 50000);
$n = $say(); $tur(); $tur();
ok('geri okununca yeni sürüm açılmaz', $say() === $n && $bag(901)['durum'] === 'esit' && (int)$bag(901)['fis_id'] === $y2, $goster($bag(901)));
$r = $duz($y2, ['depo' => 'Şube Depo', 'hedef_depo' => 'Merkez Depo']);
ok('SEBO\'da karşılığı olmayan şubeyle düzeltilemez; iki tarafta da değişmez', empty($r['j']['ok']) && str_contains((string)($r['j']['hata'] ?? ''), 'burada da değişmedi') && (int)$bag(901)['fis_id'] === $y2 && $bfis($y2)['durum'] === 'gecerli' && $is() === 0, mb_substr($r['govde'], 0, 400));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('sube', '52', 52, '', 'SEBO ŞUBE 52')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('sube', '52', 'depolar', ?, 1)", [$SUBE]);
$r = $duz($y2, ['depo' => 'Şube Depo', 'hedef_depo' => 'Merkez Depo']); $y3 = (int)($r['j']['id'] ?? 0);
$sebo("UPDATE TRANSFERFISI SET ACIKLAMA = 'SEBODA', USER_ACT = 'Degişti', USER_TIME = CURRENT_TIMESTAMP WHERE REF = 901;\n");
$tur(); $tur(); $g = (int)$bag(901)['fis_id'];
ok('SEBO\'da da değişen fişte SEBO\'daki hâl kalır, kullanıcıya söylenir', $g !== $y3 && $bfis($g)['aciklama'] === 'SEBODA' && $bfis($g)['depo'] === 'Merkez Depo' && str_contains($du($g)['neden'] ?? '', 'değişti'), $goster([$bag(901), $du($g)]));
$istek('sebo_stok_giris_kaydet.php', ['islem' => 'tamam', 'id' => (string)$g, 'duzeltme' => (string)($du($g)['tamam'] ?? 0)]);
$duz($g, ['depo' => 'Şube Depo', 'hedef_depo' => 'Merkez Depo']); $tur();
ok('depolar ters çevrildi: SEBO\'da da', (int)$sfis(901)['GONDEREN_DEPO_REF'] === 62 && (int)$sfis(901)['ALAN_DEPO_REF'] === 61 && (int)$sfis(901)['GONDEREN_SUBE_REF'] === 52 && (int)$sfis(901)['SUBE_REF'] === 51 && count($sdet(901)) === 2 && $bag(901)['durum'] === 'esit', $goster([$sfis(901), $bag(901)]));

echo "\n=== 9. Ekran ===\n";
$r = $istek('transfer_fisleri.php', [], ['get' => ['id' => (string)$yeniId]]);
ok('liste ve ayrıntı: SEBO numarası, bekleyenler, canlı liste', $r['kod'] === 200 && str_contains($r['govde'], 'st-rozet--sebo">SEBO 5<') && str_contains($r['govde'], 'SEBO belge no: 5') && str_contains($r['govde'], 'Buraya alınamayan SEBO fişi: 3') && str_contains($r['govde'], ' data-canli>'), mb_substr(strip_tags($r['govde']), 0, 600));
$r = $istek('transfer_fisleri.php', [], ['get' => ['parca' => 'canli', 'id' => (string)$yeniId]]);
ok('canlı uç: liste + ayrıntı, sayfa kabuğu yok', $r['kod'] === 200 && str_contains($r['govde'], 'id="stListe"') && !str_contains($r['govde'], '<html'));
$r = $istek('stok_giris_fisleri.php', []);
ok('stok giriş ekranı etkilenmez', $r['kod'] === 200 && !str_contains($r['govde'], ' data-canli>') && !str_contains($r['govde'], 'Buraya alınamayan'));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);
ok('düzeltme kapatılınca eşitleme de kapanır', sebo_gonderim_ayar($db)['transfer_oto'] === '0' && sebo_sg_acik($db, 'transfer') === null);

echo "\n=== 10. Yük doğrulaması ===\n";
$Y = json_decode((string)$tek("SELECT gonderim_yuku FROM sebo_duzeltmeler WHERE modul = 'transfer' AND hedef_ref < 0 ORDER BY id DESC LIMIT 1"), true);
$red = static fn(array $y): string => $hata(static fn() => sebo_duzeltme_yuk_dogrula('transfer', $y));
ok('geçerli yük kabul', $red($Y) === '');
ok('aynı depo, 0 / negatif miktar, eksik kimlik, bilinmeyen işlem reddedilir', str_contains($red(['fis' => ['alan_depo_ref' => 61] + $Y['fis']] + $Y), 'aynı') && $red(['satirlar' => [['miktar' => '0'] + $Y['satirlar'][0]]] + $Y) !== ''
    && $red(['satirlar' => [['miktar' => '-3'] + $Y['satirlar'][0]]] + $Y) !== '' && $red(['satirlar' => [['stok_ref' => 0] + $Y['satirlar'][0]]] + $Y) !== '' && $red(['hedef_ref' => 5] + $Y) !== '' && $red(['islem' => 'sil'] + $Y) !== '');

siparis_test_bitir();
