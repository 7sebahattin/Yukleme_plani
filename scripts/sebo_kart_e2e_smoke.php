<?php
// =========================================================
// scripts/sebo_kart_e2e_smoke.php — Cari ve stok kartlarının SEBO ile iki yönlü eşitlenmesi, uçtan uca (v710; config/sebo_kart_yaz.php)
//   GERÇEK cari_kaydet / stok_kaydet / api_hizli_kart / sebo_kart_kaydet → kuyruk → GERÇEK ajan + SeboKartYazici → sentetik Firebird → ayna → bizim kart.
//   1 kapılar · 2 düzeltme · 3 yeni kart · 4 SEBO'dan bize · 5 çakışma · 6 durum satırı · 7 yük doğrulaması. pdo_firebird / isql-fb yoksa ATLANIR.
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

// --- Sentetik SEBO kartları (gerçek şemadaki kolonların yazılan kısmı) ---
$cn = 'FATURA_TIPI INTEGER, ODEME_SEKLI INTEGER, BELGE_SEKLI INTEGER, SATIS_TIPI INTEGER, VERGI_TIPI INTEGER, IRSALIYE_TIPI INTEGER, SATIS_FIYATI INTEGER, DOVIZ_REF INTEGER, STOK_ARTIKEL INTEGER, VCARD INTEGER, VADE INTEGER,'
    . ' MUTABAKAT INTEGER, TOPLAMA_MAL INTEGER, HKS_KAYITLI INTEGER, HKS_STOK_YASI INTEGER, URUN_SON_FIYAT INTEGER, RISK_LIMITI NUMERIC(15,2), DIGER_KESINTI_ORANI1 NUMERIC(6,2), DIGER_KESINTI_ORANI2 NUMERIC(6,2), GIZLI INTEGER, KILITLI INTEGER, UYARI VARCHAR(100)';
$sn = 'SF_KDV CHAR(1), AF_KDV CHAR(1), SF_DOVIZ INTEGER, AF_DOVIZ INTEGER, BIRIM2_CARPAN NUMERIC(10,2), HKS_BIRIMI_HANGISI INTEGER, HAL_KDV_OTO INTEGER, ADETKILOORAN NUMERIC(10,2), FATURA_BIRIMI_HANGISI INTEGER, PBDARAYOK INTEGER,'
    . ' FIRE_ORANI NUMERIC(6,2), PBDARA NUMERIC(10,2), MALIYET_REFERANSI INTEGER, S_FIYATI2 NUMERIC(15,2), S_FIYATI3 NUMERIC(15,2), TERAZI INTEGER';
$u = 'USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP';
$h = static fn(string $tur, int $id): array => sebo_kart_hedef($tur, sebo_kart_yerel($db, $tur === 'cari' ? 'cari' : 'stok', $id));
$q = static fn(mixed $v): string => "'" . str_replace("'", "''", (string)$v) . "'";
$cari = static function (int $ref, string $kod, int $tip, array $a) use ($q): string {
    return "INSERT INTO CARIKART (REF, TIP_REF, KODU, UNVANI, VTCK_NO, VERGI_DAIRESI, GSM, E_POSTA, ADRES1, ADRES2, PASIF, USER_ACT) VALUES ($ref, $tip, '$kod', " . implode(', ', array_map($q, array_slice(array_values($a), 0, 7))) . ", {$a['pasif']}, 'Eklendi');\n";
};
$stok = static fn(int $ref, array $a): string => "INSERT INTO STOKKART (REF, TIP_REF, KODU, ADI, YABANCI_ADI, GTIP_NO, KDV_ORANI, BIRIM_REF, PASIF) VALUES ($ref, 1, '0000$ref', {$q($a['adi'])}, {$q($a['yabanci_adi'])}, {$q($a['gtip'])}, {$a['kdv']}, " . (int)$a['birim_ref'] . ", {$a['pasif']});\n";
$tnm = static fn(string $t, int $ref, array $a): string => "INSERT INTO $t (REF, ADI, AGIRLIK, YABANCI_ADI, PASIF) VALUES ($ref, {$q($a['adi'])}, {$a['agirlik']}, {$q($a['yabanci_adi'])}, {$a['pasif']});\n";
unset($oku, $kaynak, $ajan);
file_put_contents($GEC . '/kart.sql', "CONNECT '$fdb';\n" . implode('', array_map(static fn(string $g): string => "CREATE GENERATOR GEN_$g;\n", ['CARIKART', 'STOKKART', 'AMBALAJTANIM', 'PALETTANIM']))
    . "CREATE TABLE CARIKART (REF INTEGER NOT NULL PRIMARY KEY, TIP_REF INTEGER, KODU VARCHAR(15), KISAKOD INTEGER, SUBE_REF INTEGER, KOMISYON_ORANI NUMERIC(6,2), UNVANI VARCHAR(60), VTCK_NO VARCHAR(11), VERGI_DAIRESI VARCHAR(30),"
    . " GSM VARCHAR(15), E_POSTA VARCHAR(100), ADRES1 VARCHAR(80), ADRES2 VARCHAR(80), PASIF SMALLINT, GRUP_KODU VARCHAR(30), OZEL_KODU VARCHAR(15), $u, $cn);\n"
    . "CREATE TABLE STOKKART (REF INTEGER NOT NULL PRIMARY KEY, TIP_REF INTEGER, KODU VARCHAR(15), KISAKOD INTEGER, ADI VARCHAR(60), YABANCI_ADI VARCHAR(60), GTIP_NO VARCHAR(30), KDV_ORANI NUMERIC(6,2), BIRIM_REF INTEGER, PASIF SMALLINT, GRUP_KODU VARCHAR(30), $u, $sn);\n"
    . implode('', array_map(static fn(string $t): string => "CREATE TABLE $t (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(60), AGIRLIK NUMERIC(10,2), STOK_REF INTEGER, PASIF SMALLINT, GRUP_KODU VARCHAR(30), YABANCI_ADI VARCHAR(60));\n", ['AMBALAJTANIM', 'PALETTANIM']))
    . "CREATE TABLE SUBELER (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(40));\nCREATE TABLE DEPOLAR (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(40));\nCREATE TABLE CARITIP (REF INTEGER NOT NULL PRIMARY KEY, ON_KOD CHAR(3), SAYAC CHAR(10));\n"
    . "CREATE TABLE HALKESINTITANIM (REF INTEGER NOT NULL PRIMARY KEY, KOMISYON NUMERIC(6,2));\nCOMMIT;\n"
    . "INSERT INTO SUBELER VALUES (51, 'MERKEZ');\nINSERT INTO CARITIP VALUES (1, 'M', '000100');\nINSERT INTO CARITIP VALUES (2, 'Ü', '000130');\nINSERT INTO CARITIP VALUES (4, 'S', '000004');\nINSERT INTO HALKESINTITANIM VALUES (1, 8);\n"
    . "INSERT INTO PARAMS VALUES (9, 'STOK_KAYIT', -1, '60');\n"
    . $cari(11, 'M000011', 1, $h('cari', $MUS)) . $cari(12, 'S000001', 4, $h('cari', $URT)) . $stok(21, $h('stok', $URUN)) . $stok(22, $h('stok', $URUN2))
    . $tnm('AMBALAJTANIM', 41, $h('ambalaj', $KASA)) . $tnm('AMBALAJTANIM', 42, $h('ambalaj', $KASA2)) . $tnm('PALETTANIM', 31, $h('palet', $PALET))
    . "SET GENERATOR GEN_CARIKART TO 300;\nSET GENERATOR GEN_STOKKART TO 300;\nSET GENERATOR GEN_AMBALAJTANIM TO 300;\nSET GENERATOR GEN_PALETTANIM TO 300;\nCOMMIT;\n");
$cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/kart.sql') . ' 2>&1');
$oku = new SeboPdoOkuyucu($fbAyar);
$kaynak = new class($oku) implements SeboKartKaynagi, SeboPaletKaynagi, SeboTazelenebilir {
    public function __construct(private SeboPdoOkuyucu $o) {}
    public function tazele(): void { $this->o->tazele(); }
    public function kartHam(string $tur): array { return $this->o->kartHam($tur); }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->o->gunceSonRef(); }
    public function paletGunce(int $sonra, int $limit): array { return $this->o->paletGunce($sonra, $limit); }
    public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
    public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
    public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
};
$araya = null;   // ajan işi aldıktan SONRA, sonuç gelmeden bizde yapılan kayıt
$tasima = static function (string $govde, array $baslik) use ($db, &$araya): array {
    if ($araya !== null && (json_decode($govde, true)['islem'] ?? '') === 'gonderim_rezerv') { $f = $araya; $araya = null; $f(); }
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, time(), '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($GEC . '/durum2.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
    SeboPaletYazici::dbAdi($fbAyar), static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $fbAyar));
$goster = static fn(mixed $v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE);
$tur = static fn(): array => $ajan->tur();
$istek = static function (string $dosya, array $post, array $ek = []) use ($STOK_T_DB, $ROOT): array {
    $spec = $ek + ['dosya' => $dosya, 'get' => [], 'post' => $post + ['csrf' => 'test-csrf-belirteci'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'], 'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('CARI_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_cari_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@CARI@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 9), true);
    $r = is_array($r) ? ['govde' => substr($c, 0, $p) . $r['govde']] + $r : ['govde' => $c, 'kod' => 0, 'flash' => null, 'hata' => 'çözülemedi'];
    return $r + ['j' => json_decode(trim($r['govde']), true) ?: []];
};
$kart = static fn(string $t, int $id): array => sebo_kart_yerel($db, $t, $id) ?? [];
$formu = static function (string $t, int $id, array $yeni) use ($kart): array {   // kart penceresinin gönderdiği form
    $k = $kart($t, $id);
    foreach (['birim_dara_kg', 'cevrim_katsayi', 'kritik_seviye'] as $x) if (isset($k[$x])) $k[$x] = str_replace('.', ',', (string)$k[$x]);
    return $yeni + ['islem' => 'kart_kaydet', 'id' => (string)$id] + array_map(static fn($v): string => (string)$v, array_diff_key($k, array_flip(['id', 'hizli', 'created_at', 'updated_at'])));
};
$is = static fn(string $d = 'kuyrukta'): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul LIKE 'kart_%' AND durum = ?", [$d]);
$ck = static fn(int $ref): array => $fb("SELECT * FROM CARIKART WHERE REF = $ref")[0] ?? [];
$sk = static fn(int $ref): array => $fb("SELECT * FROM STOKKART WHERE REF = $ref")[0] ?? [];
$es = static fn(string $t, int $yid): int => (int)$tek('SELECT sebo_anahtar FROM sebo_esleme WHERE tur = ? AND yerel_id = ? AND birincil = 1', [$t, $yid]);
$VKN = static function (string $ilk9): string { for ($i = 0; $i < 10; $i++) if (cari_vkn_gecerli($ilk9 . $i)) return $ilk9 . $i; return ''; };

echo "=== 1. Kapılar ===\n";
$t = $tur();
ok('kurulum: kartlar aynada, ek alanlar tam', $tek("SELECT ad FROM sebo_kartlar WHERE tur = 'cari' AND sebo_ref = 11") === $kart('cari', $MUS)['unvan'] && str_contains((string)$tek("SELECT ek FROM sebo_kartlar WHERE tur = 'cari' AND sebo_ref = 11"), '"tam":"1"'), $goster([$cikti, $t, array_slice($loglar, -3)]));
$oge = role_content_flat()['ui.sebo.kart'] ?? null;
ok('içerik izni katalogda, varsayılan kapalı, eski rollere açılmaz', $oge !== null && (int)$oge['since'] === 0 && !in_array('ui.sebo.kart', role_content_expand(['muhasebe.sebo_esleme.read'], 0), true));
$r = $istek('cari_kaydet.php', $formu('cari', $MUS, ['telefon' => '05320000001']));
ok('anahtar kapalı: kart kaydedilir, SEBO işi ve uyarısı yok', !empty($r['j']['ok']) && empty($r['j']['uyari']) && $is() === 0, mb_substr($r['govde'], 0, 600));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'kart_oto' => '1'], 1);
$r = $istek('cari_kaydet.php', $formu('cari', $MUS, ['telefon' => '05320000002']), ['admin' => false, 'perms' => ['muhasebe.cari_kartlari.read', 'muhasebe.cari_kartlari.edit', 'muhasebe.cari.read', 'muhasebe.cari.edit']]);
ok('izinsiz rol: kart kaydedilir, SEBO\'ya yazılmadığı söylenir', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'izniniz yok') && $is() === 0, mb_substr($r['govde'], 0, 600));
$r = $istek('cari_kaydet.php', $formu('cari', $MUS, ['telefon' => '05320000003']));
ok('SEBO kullanıcısı eşli değil: söylenir, iş açılmaz', !empty($r['j']['ok']) && str_contains((string)($r['j']['uyari'] ?? ''), 'SEBO karşılığı yok') && $is() === 0, mb_substr($r['govde'], 0, 600));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");

echo "\n=== 2. Eşli kartın düzeltilmesi ===\n";
$uzun = 'ÖRNEK MAHALLESİ ATATÜRK BULVARI NO 125 KAT 3 DAİRE 7 ORGANİZE SANAYİ BÖLGESİ YANI TOPTANCI HALİ KARŞISI MERKEZ ANTALYA';
$r = $istek('cari_kaydet.php', $formu('cari', $MUS, ['telefon' => '05321112233', 'adres' => $uzun]));
ok('kart kaydı tek SEBO işi açar', str_contains((string)($r['j']['uyari'] ?? ''), 'SEBO\'ya da yazılıyor') && $is() === 1 && $ck(11)['GSM'] !== '05321112233', mb_substr($r['govde'], 0, 600));
$r = $istek('cari_kaydet.php', $formu('cari', $MUS, ['vergi_dairesi' => 'KUMLUCA']));
ok('bekleyen işin üstüne ikinci değişiklik tek işte birleşir', $is() === 1 && $is('iptal') === 1, $goster($r['j']));
$tur();
$b = $ck(11);
ok('SEBO kartı: telefon, vergi dairesi, iki satır adres; kullanıcı ve Değişti', $b['GSM'] === '05321112233' && $b['VERGI_DAIRESI'] === 'KUMLUCA' && trim($b['ADRES1'] . ' ' . $b['ADRES2']) === $uzun && $b['ADRES2'] !== '' && $b['USER_NAME'] === 'SEBOKUL1' && $b['USER_ACT'] === 'Değişti'
    && $b['KODU'] === 'M000011' && $b['UNVANI'] === $kart('cari', $MUS)['unvan'], $goster([$b, array_slice($loglar, -4)]));
$tur();
ok('ayna güncel, bizim kart aynı, durum "SEBO kartı: kod"', $kart('cari', $MUS)['telefon'] === '05321112233' && (sebo_kart_durumu($db, 'cari', $kart('cari', $MUS))['metin'] ?? '') === 'SEBO kartı: M000011' && $is() === 0, $goster(sebo_kart_durumu($db, 'cari', $kart('cari', $MUS))));
$ru = $istek('stok_kaydet.php', $formu('stok', $URUN, ['kdv_orani' => '10']));
$istek('stok_kaydet.php', $formu('stok', $KASA, ['birim_dara_kg' => '2,15']));
$istek('stok_kaydet.php', ['islem' => 'kart_durum', 'id' => (string)$PALET, 'aktif' => '0']);
ok('ürün, kasa ve palet kartı: üç iş', $is() === 3, $goster([$ru['j'], $sql("SELECT modul, durum FROM sebo_sync_jobs")->fetchAll()]));
$tur();
$a = $fb('SELECT AGIRLIK FROM AMBALAJTANIM WHERE REF = 41')[0]; $p = $fb('SELECT PASIF, AGIRLIK FROM PALETTANIM WHERE REF = 31')[0];
ok('SEBO: ürün KDV, kasa darası, palet pasif', (float)$sk(21)['KDV_ORANI'] === 10.0 && (float)$a['AGIRLIK'] === 2.15 && (int)$p['PASIF'] === 1 && (float)$p['AGIRLIK'] === 25.0, $goster([$sk(21), $a, $p, array_slice($loglar, -4)]));
$istek('stok_kaydet.php', ['islem' => 'kart_durum', 'id' => (string)$PALET, 'aktif' => '1']);
$tur();
ok('palet yeniden aktif', (int)$fb('SELECT PASIF FROM PALETTANIM WHERE REF = 31')[0]['PASIF'] === 0);
$istek('cari_kaydet.php', $formu('cari', $MUS, ['notlar' => 'YALNIZ BİZDE']));
ok('SEBO\'yu ilgilendirmeyen alan iş açmaz', $is() === 0);

echo "\n=== 3. Yeni kart ===\n";
$v1 = $VKN('123456789');
$r = $istek('cari_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'unvan' => 'YENİ MÜŞTERİ GIDA LTD', 'tip' => 'musteri', 'vergi_no' => $v1, 'telefon' => '05551112233', 'para_birimi' => 'TRY']);
$n = (int)($r['j']['id'] ?? 0);
ok('yeni cari: kuyrukta, bizde kayıtlı', $n > 0 && $is() === 1 && str_contains((string)($r['j']['uyari'] ?? ''), 'SEBO\'da da açılıyor'), mb_substr($r['govde'], 0, 600));
$r = $istek('cari_kaydet.php', $formu('cari', $n, ['vergi_dairesi' => 'FİNİKE']));
ok('SEBO açmadan düzeltilirse iş yeni hâliyle değişir', $is() === 1 && !empty($r['j']['ok']), $goster($r['j']));
$tur();
$ref = $es('cari', $n); $b = $ck($ref);
ok('SEBO kartı açıldı ve eşlendi: kod sayaçtan, alanlar, Eklendi', $ref === 301 && $b['KODU'] === 'M000100' && $b['VTCK_NO'] === $v1 && $b['VERGI_DAIRESI'] === 'FİNİKE' && (int)$b['TIP_REF'] === 1 && (int)$b['SUBE_REF'] === 51 && $b['USER_ACT'] === 'Eklendi' && (int)$b['BELGE_SEKLI'] === 2,
    $goster([$ref, $b, array_slice($loglar, -4)]));
ok('SEBO sayacı ilerledi', trim((string)$fb('SELECT SAYAC FROM CARITIP WHERE REF = 1')[0]['SAYAC']) === '000101');
$tur();
ok('SEBO kodu sonraki okumada gelir; ikinci kart açılmaz', (sebo_kart_durumu($db, 'cari', $kart('cari', $n))['metin'] ?? '') === 'SEBO kartı: M000100' && (int)$fb('SELECT COUNT(*) AS N FROM CARIKART')[0]['N'] === 3, $goster(sebo_kart_durumu($db, 'cari', $kart('cari', $n))));
$r = $istek('cari_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'unvan' => 'YENİ ÜRETİCİ', 'tip' => 'mustahsil', 'para_birimi' => 'TRY']);
$r2 = $istek('stok_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'ad' => 'YENİ BİBER', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1']);
$ktip = (string)$kart('stok', $KASA)['ambalaj_tip_id']; $ptip = (string)$kart('stok', $PALET)['ambalaj_tip_id'];
$r3 = $istek('stok_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'ad' => 'YENİ KASA', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '20', 'ambalaj_tip_id' => $ktip, 'birim_dara_kg' => '1,35']);
$r4 = $istek('stok_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'ad' => 'YENİ PALET', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '20', 'ambalaj_tip_id' => $ptip, 'birim_dara_kg' => '22']);
$r5 = $istek('stok_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'ad' => 'KOLİ BANDI', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '20']);
ok('üretici, ürün, kasa, palet kuyrukta; SEBO karşılığı olmayan malzeme sessizce bizde kalır', $is() === 4 && !empty($r5['j']['ok']) && empty($r5['j']['uyari']), $goster([$r['j'], $r2['j'], $r3['j'], $r4['j'], $r5['j']]));
$tur();
$b = $ck($es('cari', (int)($r['j']['id'] ?? 0))); $s = $sk($es('stok', (int)($r2['j']['id'] ?? 0)));
ok('üretici: Ü ön kodu ve komisyon; ürün: sıradaki stok kodu, kg birimi', ($b['KODU'] ?? '') === 'Ü000130' && (float)$b['KOMISYON_ORANI'] === 8.0 && ($s['KODU'] ?? '') === '000060' && (int)$s['BIRIM_REF'] === 2 && (int)$s['TIP_REF'] === 1 && $s['SF_KDV'] === 'H', $goster([$b, $s, array_slice($loglar, -5)]));
$a = $fb('SELECT * FROM AMBALAJTANIM WHERE REF = ' . $es('ambalaj', (int)($r3['j']['id'] ?? 0)))[0] ?? []; $p = $fb('SELECT * FROM PALETTANIM WHERE REF = ' . $es('palet', (int)($r4['j']['id'] ?? 0)))[0] ?? [];
ok('kasa ve palet: ad + dara', ($a['ADI'] ?? '') === 'YENİ KASA' && (float)$a['AGIRLIK'] === 1.35 && ($p['ADI'] ?? '') === 'YENİ PALET' && (float)$p['AGIRLIK'] === 22.0, $goster([$a, $p]));
$v2 = $VKN('987654321');
$fb("INSERT INTO CARIKART (REF, TIP_REF, KODU, UNVANI, VTCK_NO, PASIF) VALUES (250, 1, 'M000900', 'SEBODA VAR OLAN', '$v2', 0)");
$tur();
$say = (int)$fb('SELECT COUNT(*) AS N FROM CARIKART')[0]['N'];
ok('eşi olmayan SEBO kartı bizde kendiliğinden açılmaz', (int)$tek("SELECT COUNT(*) FROM cari_kartlar WHERE unvan = 'SEBODA VAR OLAN'") === 0);
$r = $istek('cari_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'unvan' => 'SEBODA VAR OLAN TİC', 'tip' => 'musteri', 'vergi_no' => $v2, 'para_birimi' => 'TRY']);
ok('aynı vergi no SEBO\'da varsa ona eşlenir, yenisi açılmaz', str_contains((string)($r['j']['uyari'] ?? ''), 'ona eşlendi') && $es('cari', (int)$r['j']['id']) === 250 && $is() === 0, $goster($r['j']));
$tur();
ok('SEBO\'daki kart sayısı aynı', (int)$fb('SELECT COUNT(*) AS N FROM CARIKART')[0]['N'] === $say);

echo "\n=== 4. SEBO'dan bize ===\n";
$fb("UPDATE CARIKART SET UNVANI = 'YENİ MÜŞTERİ GIDA A.Ş.', GSM = '05559998877', ADRES1 = 'KUMLUCA HALİ NO 4' WHERE REF = 301");
$fb("UPDATE AMBALAJTANIM SET AGIRLIK = 2.40 WHERE REF = 41");
$fb('UPDATE STOKKART SET PASIF = 1 WHERE REF = 22');
$onceki = $kart('cari', $n);
$tur();
$k = $kart('cari', $n);
ok('cari: ünvan, telefon, adres bizde değişti; öbür alanlar aynı', $k['unvan'] === 'YENİ MÜŞTERİ GIDA A.Ş.' && str_ends_with(preg_replace('/\D/', '', (string)$k['telefon']), '5559998877') && $k['adres'] === 'KUMLUCA HALİ NO 4' && $k['vergi_no'] === $onceki['vergi_no'] && $k['vergi_dairesi'] === 'FİNİKE' && $k['kod'] === $onceki['kod'] && $k['tip'] === $onceki['tip'], $goster($k));
ok('kasa darası ve ürün pasifliği bizde değişti', (float)$kart('stok', $KASA)['birim_dara_kg'] === 2.4 && (int)$kart('stok', $URUN2)['aktif'] === 0, $goster([$kart('stok', $KASA), $kart('stok', $URUN2)['aktif']]));
ok('SEBO\'dan gelen değişiklik geri SEBO\'ya yazılmaz', $is() === 0);
$tur();
ok('sonraki tur hiçbir şeyi değiştirmez', $kart('cari', $n)['unvan'] === 'YENİ MÜŞTERİ GIDA A.Ş.' && $is() === 0);

echo "\n=== 5. İki tarafta birden değişiklik ===\n";
$istek('cari_kaydet.php', $formu('cari', $n, ['vergi_dairesi' => 'KAŞ']));
$fb("UPDATE CARIKART SET VERGI_DAIRESI = 'DEMRE' WHERE REF = 301");
$tur();
$d = sebo_kart_durumu($db, 'cari', $kart('cari', $n));
ok('SEBO\'nun değeri kalır, bizim kart ezilmez, neden kartta görünür', $ck(301)['VERGI_DAIRESI'] === 'DEMRE' && $kart('cari', $n)['vergi_dairesi'] === 'KAŞ' && ($d['tur'] ?? '') === 'error' && !empty($d['al']) && str_contains($d['metin'], 'Vergi dairesi'), $goster([$d, array_slice($loglar, -3)]));
$g = $istek('cari_kartlari.php', [], ['get' => ['id' => (string)$n], 'server' => []]);
ok('kart ekranında uyarı ve "SEBO\'daki bilgiyi al"', str_contains($g['govde'], 'SEBO&#039;ya yazılmadı; SEBO&#039;daki bilgi farklı') && str_contains($g['govde'], 'action="sebo_kart_kaydet.php"') && str_contains($g['govde'], 'value="al"'), mb_substr(strip_tags($g['govde']), 0, 400) . $g['hata']);
$g = $istek('sebo_kart_kaydet.php', ['islem' => 'al', 'modul' => 'cari', 'id' => (string)$n, 'duzeltme' => (string)$d['id']], ['admin' => false, 'perms' => ['muhasebe.cari.read', 'muhasebe.cari.edit']]);
ok('izinsiz rol düğmeyi çalıştıramaz', $kart('cari', $n)['vergi_dairesi'] === 'KAŞ' && str_contains($g['hata'] . $g['govde'], 'forbidden'), $g['hata']);
$g = $istek('sebo_kart_kaydet.php', ['islem' => 'al', 'modul' => 'cari', 'id' => (string)$n, 'duzeltme' => (string)$d['id']]);
ok('SEBO\'daki bilgi alınır, uyarı kapanır, SEBO\'ya iş açılmaz', $kart('cari', $n)['vergi_dairesi'] === 'DEMRE' && (sebo_kart_durumu($db, 'cari', $kart('cari', $n))['tur'] ?? '') === 'ok' && $is() === 0, $goster([$g['flash'], $g['hata'], sebo_kart_durumu($db, 'cari', $kart('cari', $n))]));

echo "\n=== 6. Açılamayan kart ===\n";
$r = $istek('cari_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'unvan' => 'SONRADAN ÇAKIŞAN', 'tip' => 'musteri', 'para_birimi' => 'TRY']);
$m = (int)$r['j']['id'];
$fb("INSERT INTO CARIKART (REF, TIP_REF, KODU, UNVANI, PASIF) VALUES (251, 1, 'M000901', 'SONRADAN ÇAKIŞAN', 0)");
$tur();
$d = sebo_kart_durumu($db, 'cari', $kart('cari', $m));
$dal = $es('cari', $m);
ok('bu arada SEBO\'da açılmışsa ikinci kart açılmaz, neden görünür', (int)$fb("SELECT COUNT(*) AS N FROM CARIKART WHERE UNVANI = 'SONRADAN ÇAKIŞAN'")[0]['N'] === 1 && $dal === 0 && ($d['tur'] ?? '') === 'error' && !empty($d['ac']), $goster([$d, array_slice($loglar, -3)]));
$tur();
$g = $istek('sebo_kart_kaydet.php', ['islem' => 'ac', 'modul' => 'cari', 'id' => (string)$m]);
ok('"Yeniden dene" SEBO\'daki karta eşler', $es('cari', $m) === 251, $goster([$g['flash'], $g['hata']]));
$r = $istek('api_hizli_kart.php', ['tur' => 'cari', 'unvan' => 'HIZLI MÜŞTERİ', 'tip' => 'musteri']);
$tur();
ok('Hızlı ekle ile açılan kart da SEBO\'da açılır', $es('cari', (int)($r['j']['id'] ?? 0)) > 0, mb_substr($r['govde'], 0, 300) . $goster(array_slice($loglar, -2)));
$istek('cari_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'unvan' => str_repeat('UZUN ÜNVAN ', 7), 'tip' => 'musteri', 'para_birimi' => 'TRY']);
ok('SEBO sınırını aşan ünvan: bizde kayıtlı, SEBO işi yok', (int)$tek("SELECT COUNT(*) FROM cari_kartlar WHERE unvan LIKE 'UZUN ÜNVAN%'") === 1 && (int)$tek("SELECT COUNT(*) FROM sebo_duzeltmeler WHERE gonderim_yuku LIKE '%UZUN%'") === 0);

$r = $istek('cari_kaydet.php', ['islem' => 'kart_kaydet', 'aktif' => '1', 'unvan' => 'ARADA DEĞİŞEN', 'tip' => 'musteri', 'para_birimi' => 'TRY']);
$m = (int)$r['j']['id']; $ara = null;
$araya = static function () use ($istek, $formu, $m, &$ara): void { $ara = $istek('cari_kaydet.php', $formu('cari', $m, ['telefon' => '05330001122'])); };
$tur();
ok('kart SEBO\'da açılırken yapılan değişiklik kaybolmaz', str_contains((string)($ara['j']['uyari'] ?? ''), 'kart açılınca yazılacak') && $is() === 1, $goster([$ara['j'] ?? null, $is()]));
$tur();
$sr = $es('cari', $m);
ok('… açılınca yazılır', $ck($sr)['GSM'] === '05330001122', $goster($ck($sr)));
$istek('cari_kaydet.php', $formu('cari', $m, ['vergi_dairesi' => 'BİR']));
$araya = static function () use ($istek, $formu, $m, &$ara): void { $ara = $istek('cari_kaydet.php', $formu('cari', $m, ['vergi_dairesi' => 'İKİ'])); };
$tur(); $tur();
ok('düzeltme yazılırken yapılan ikinci düzeltme sıraya girer', $ck($sr)['VERGI_DAIRESI'] === 'İKİ' && $kart('cari', $m)['vergi_dairesi'] === 'İKİ' && $is() === 0, $goster([$ara['j'], $ck($sr)['VERGI_DAIRESI'], array_slice($loglar, -3)]));

echo "\n=== 7. Yük doğrulaması ===\n";
$iyi = ['islem' => 'ekle', 'hedef_ref' => -5, 'yerel_id' => 5, 'tip' => 0, 'user_name' => 'X', 'degisen' => array_map(static fn($v) => ['yeni' => $v], ['adi' => 'A', 'agirlik' => '1.00', 'yabanci_adi' => '', 'pasif' => '0'])];
ok('geçerli yük kabul', $hata(static fn() => sebo_duzeltme_yuk_dogrula('kart_palet', $iyi)) === '');
ok('kimlik uyuşmazlığı, bilinmeyen alan, boş ad, tip reddedilir', $hata(static fn() => sebo_duzeltme_yuk_dogrula('kart_palet', ['yerel_id' => 6] + $iyi)) !== '' && $hata(static fn() => sebo_duzeltme_yuk_dogrula('kart_palet', ['degisen' => $iyi['degisen'] + ['x' => ['yeni' => 1]]] + $iyi)) !== ''
    && $hata(static fn() => sebo_duzeltme_yuk_dogrula('kart_palet', ['degisen' => ['adi' => ['yeni' => '']] + $iyi['degisen']] + $iyi)) !== '' && $hata(static fn() => sebo_duzeltme_yuk_dogrula('kart_palet', ['tip' => 1] + $iyi)) !== '');
$db->exec('CREATE TABLE IF NOT EXISTS audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, action TEXT, module TEXT, record_id INT, old_values TEXT, new_values TEXT, ip TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$once = $kart('cari', $n);
$s = sebo_kart_sonra($db, 'cari', cari_kart_kaydet($db, ['telefon' => '05447776655'] + $formu('cari', $n, []), 1, $n), $once, 1);
$tur();
$aud = $goster($sql("SELECT action, module, old_values, new_values FROM audit_log WHERE action LIKE 'sebo_%'")->fetchAll());
ok('SEBO audit\'i var, kart değeri yok', $ck(301)['GSM'] === '05447776655' && str_contains($aud, 'sebo_duzelt') && str_contains($aud, 'sebo_sonuc') && !str_contains($aud, '05447776655') && !str_contains($aud, $v1), $aud . $goster($s));

siparis_test_bitir();
