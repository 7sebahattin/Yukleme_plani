<?php
// =========================================================
// scripts/sebo_gonderim_kopya_testi.php — SEBO gönderim kabul testi: GERÇEK SEBO veritabanı KOPYASINDA uçtan uca yazma
//
//   SEBO_TEST_FDB=/yol/asya_kopya.fdb php scripts/sebo_gonderim_kopya_testi.php
//
// Verilen dosyaya ASLA yazmaz: önce geçici klasöre KOPYALAR (SEBO_GONDERIM_KOPYA.FDB), bütün yazmalar o kopyaya gider, sonunda silinir.
// Canlı SEBO'ya bağlanmaz (yalnız gömülü Firebird, sunucu/host kullanılmaz). Yol, şifre, sır repoya girmez: hepsi ortam değişkeninden.
// Kaynak dosya çalışan bir SEBO sunucusunun açık tuttuğu dosya OLMAMALI (yedekten geri yüklenmiş kopya kullanın; gbak -c).
//
// Ne sınar (SEBO'nun KENDİ şeması, üreteçleri, tetikleyicileri ve yordamlarıyla; sentetik ayna değil):
//   1 ajan ilk tur: kartlar + aynalar gerçek veriden okunur · 2 kopyadaki son boştaki palet fişinden ŞABLON (müşteri, palet, ürün,
//   ambalaj, müstahsil, şube, kullanıcı) → yalnız bu geçici test veritabanında eşlenir (gerçek eşleme kararı DEĞİL)
//   · 3 palet fişi: hedef ≠ bağlı db → yazılmaz; pilot günlük sınırı; geri al; gönder → SEBO'da başlık + detay, belge no = son + 1,
//   GUNCE 'PF' (SEBO tetikleyicisi), Türkçe metin WIN1254 baytlarıyla, aynaya geri okuma, Faz 4 fark raporu = eşit
//   · 4 ağ kesintisi: rezerv ulaşmaz → hiçbir şey yazılmaz, sonra yazılır; sonuç ulaşmaz → kontrolde bulunur, ÇİFT KAYIT YOK
//   · 5 araç yükleme: yeni palet fişi + kopyadaki boştaki fiş → IHRACATYUKLEME + satırlar, SEBO tetikleyicisi palet fişlerine
//   YUKLEME_REF koyar, GUNCE 'AY', ayna + SEBO'nun kendi tutarlılık denetimleri temiz · 6 yarış: SEBO kullanıcısı aynı palet fişini
//   başka yüklemeye koyar → ajan yazmaz (kalıcı hata) · 7 yan etki: yalnız beklenen 5 tablo değişti.
// Ayrıntı ve son çalıştırma sonuçları: docs/SEBO_GONDERIM_TEST.md
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';
require_once $ROOT . '/config/sebo_izleme_core.php';

$kaynakFdb = (string)(getenv('SEBO_TEST_FDB') ?: '');
if ($kaynakFdb === '' || !is_file($kaynakFdb) || !is_readable($kaynakFdb)) {
    fwrite(STDERR, "SEBO_TEST_FDB ortam değişkeni okunabilir bir SEBO veritabanı KOPYASINI göstermeli (dosyaya yazılmaz; geçici kopyası kullanılır).\n");
    exit(2);
}
if (!SeboPdoOkuyucu::surucuVar()) { fwrite(STDERR, "pdo_firebird yüklü değil.\n"); exit(2); }

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$GEC = sys_get_temp_dir() . '/sebo_kopya_testi_' . getmypid() . '_' . bin2hex(random_bytes(3));
mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });
$fdb = $GEC . '/SEBO_GONDERIM_KOPYA.FDB';
$kaynakOz = hash_file('sha256', $kaynakFdb);
if (!copy($kaynakFdb, $fdb)) { fwrite(STDERR, "Kopya alınamadı.\n"); exit(2); }
chmod($fdb, 0600);
$fbKul = (string)(getenv('SEBO_TEST_USER') ?: 'SYSDBA');
$fbSif = (string)(getenv('SEBO_TEST_PASS') ?: 'x');   // gömülü Firebird şifreye bakmaz
// Kaynak salt okunur işaretliyse (önerilen: gfix -mode read_only) yalnız GEÇİCİ kopya yazılabilir yapılır.
$salt = (int)(new PDO('firebird:dbname=' . $fdb . ';charset=UTF8', $fbKul, $fbSif))->query('SELECT MON$READ_ONLY FROM MON$DATABASE')->fetchColumn();
if ($salt === 1) {
    $gfix = trim((string)shell_exec('command -v gfix 2>/dev/null'));
    if ($gfix === '') { fwrite(STDERR, "Kopya salt okunur; geçici kopyayı yazılabilir yapmak için gfix gerekli.\n"); exit(2); }
    putenv('ISC_USER=' . $fbKul); putenv('ISC_PASSWORD=' . $fbSif);   // şifre komut satırına (süreç listesine) girmez
    shell_exec(escapeshellarg($gfix) . ' -mode read_write ' . escapeshellarg($fdb) . ' 2>&1');
    putenv('ISC_PASSWORD');
}
$fbAyar = sebo_ayar_yukle(['SEBO_FB_HOST' => '', 'SEBO_FB_DB' => $fdb, 'SEBO_FB_USER' => $fbKul, 'SEBO_FB_PASS' => $fbSif, 'SEBO_FB_GOMULU_IZIN' => '1']);
$dbAdi = SeboPaletYazici::dbAdi($fbAyar);

/** Test içi doğrudan Firebird erişimi (YALNIZ geçici kopya): denetim okumaları + yarış benzetimi (SEBO kullanıcısının kendi programı). */
$fb = static function (array $komutlar, string $cs = 'UTF8') use ($fdb, $fbKul, $fbSif): array {
    $p = new PDO('firebird:dbname=' . $fdb . ';charset=' . $cs, $fbKul, $fbSif, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $son = [];
    foreach ($komutlar as $q) { $st = $p->query($q); $son = $st->columnCount() > 0 ? $st->fetchAll(PDO::FETCH_ASSOC) : []; }
    $p = null;
    return $son;
};
$fbTek = static fn(string $q) => array_values($fb([$q])[0] ?? [null])[0];
/** Kullanıcı tablolarının satır sayıları (yan etki denetimi). */
$tabloSay = static function () use ($fb): array {
    $o = [];
    foreach ($fb(["SELECT TRIM(RDB\$RELATION_NAME) AS T FROM RDB\$RELATIONS WHERE RDB\$SYSTEM_FLAG = 0 AND RDB\$VIEW_BLR IS NULL ORDER BY 1"]) as $r) {
        $o[$r['T']] = (int)$fb(['SELECT COUNT(*) AS N FROM "' . str_replace('"', '', $r['T']) . '"'])[0]['N'];
    }
    return $o;
};

$db = db();
cari_t_sema_kur($db);
$db->exec("CREATE TABLE stok_tanimlar (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
sebo_pe_migrate($db);
$anahtar = sebo_kopru_anahtar_uret($db, 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
$sql = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st; })();
$hata = static function (callable $f): ?string { try { $f(); return null; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } };
const YK = SEBO_GONDERIM_MODUL_YUKLEME;

$engel = '';   // 'gonderim_rezerv' / 'gonderim_sonuc' → o istek siteye ULAŞMAZ (ağ kesintisi benzetimi)
$tasima = static function (string $govde, array $baslik) use ($db, &$engel): array {
    $v = json_decode($govde, true);
    if ($engel !== '' && ($v['islem'] ?? '') === $engel) return ['kod' => 0, 'govde' => ''];
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, time(), '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$loglar = [];
$oku = new SeboPdoOkuyucu($fbAyar);
// Üretimdeki ajanla AYNI kurulum (tools/sebo_kopru/ajan.php): gerçek okuyucu + modül başına yazıcı.
$ajan = new KopruAjani($anahtar, $oku, $tasima, new AjanDurum($GEC . '/durum.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
    $dbAdi, static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $fbAyar));

echo "=== 0. Kopya ===\n";
ok('geçici kopya bağlı ve yazılabilir (kaynak ' . ($salt === 1 ? 'salt okunur' : 'yazılabilir') . '); db adı yalnız dosya adı', $dbAdi === 'SEBO_GONDERIM_KOPYA.FDB' && $kaynakOz !== ''
    && (int)$fbTek('SELECT MON$READ_ONLY FROM MON$DATABASE') === 0);
$sayIlk = $tabloSay();
$genIlk = $fb(['SELECT GEN_ID(GEN_IHRACATPALET, 0) AS P, GEN_ID(GEN_IHRACATYUKLEME, 0) AS Y FROM RDB$DATABASE'])[0];
echo '  kopya: ' . count($sayIlk) . ' tablo · IHRACATPALET ' . ($sayIlk['IHRACATPALET'] ?? 0) . ' · IHRACATYUKLEME ' . ($sayIlk['IHRACATYUKLEME'] ?? 0)
    . ' · GUNCE ' . ($sayIlk['GUNCE'] ?? 0) . "\n";

echo "\n=== 1. Ajan ilk tur (gönderim KAPALI) ===\n";
$t0 = microtime(true);
$t = $ajan->tur();
echo '  ilk tur ' . round(microtime(true) - $t0, 1) . " sn\n";
ok('ilk tur: palet + yükleme aynası tam okundu, gönderim kapalı', str_starts_with((string)($t['ozet']['palet'] ?? ''), 'tam ') && str_starts_with((string)($t['ozet']['yukleme'] ?? ''), 'tam ')
    && in_array((string)($t['ozet']['gonderim'] ?? ''), ['kapali', ''], true), json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
ok('kopyada hiçbir satır değişmedi (yalnız okuma)', $tabloSay() === $sayIlk);

echo "\n=== 2. Şablon (kopyadaki son boştaki tek satırlı palet fişi) + test eşlemeleri ===\n";
$sablonlar = $fb(["SELECT FIRST 3 P.REF, P.CARI_REF, P.PALET_REF, P.PLT_DARA, P.SUBE_REF, P.USER_NAME, MIN(D.CARI_REF) AS M_CARI, MIN(D.STOK_REF) AS STOK,"
    . " MIN(D.AMBALAJ_REF) AS AMB, MIN(D.AMB_DARA) AS AMB_DARA, MIN(D.ADET) AS ADET, MIN(D.DARALI) AS DARALI, MIN(D.DARA) AS DARA"
    . " FROM IHRACATPALET P JOIN IHRACATPALETDETAY D ON D.BELGE_REF = P.REF"
    . " WHERE P.YUKLEME_REF IS NULL AND P.TRN_SUBE_REF IS NULL AND P.USER_ACT <> 'İptal'"
    . " AND NOT EXISTS (SELECT 1 FROM IHRACATYUKLEMEDETAY Y WHERE Y.PALETFISI_REF = P.REF)"
    . " GROUP BY P.REF, P.CARI_REF, P.PALET_REF, P.PLT_DARA, P.SUBE_REF, P.USER_NAME HAVING COUNT(*) = 1 AND MIN(D.DARALI) = CAST(MIN(D.DARALI) AS INTEGER)"
    . " ORDER BY P.REF DESC"]);
ok('kopyada en az 2 boştaki, tek satırlı, tam sayı daralılı palet fişi var', count($sablonlar) >= 2, (string)count($sablonlar));
if (count($sablonlar) < 2) exit(1);
$s = $sablonlar[0];
$ykSablon = $fb(['SELECT FIRST 1 CARI_REF, DEPO_REF FROM IHRACATYUKLEME WHERE CARI_REF > 0 AND DEPO_REF > 0 ORDER BY REF DESC'])[0] ?? null;
ok('kopyada müşterisi + deposu dolu bir araç yüklemesi var (yükleme şablonu)', $ykSablon !== null);
if ($ykSablon === null) exit(1);
$kul = trim((string)$s['USER_NAME']);
// Yerel kartlar (YALNIZ bu geçici test veritabanında) — SEBO REF başına bir kart; gerçek eşleme kararı DEĞİL.
$db->exec("INSERT INTO stok_tanimlar (tur, kod, ad) VALUES ('ambalaj_tip', 'kasa', 'KASA'), ('ambalaj_tip', 'palet', 'PALET')");
$yerelCari = [];
$cariKart = static function (int $ref, string $tip) use ($db, $sql, &$yerelCari): int {
    if (!isset($yerelCari[$ref])) {
        $sql("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES (?, ?, ?, 1)", ['TST' . $ref, 'TEST CARİ ' . $ref, $tip]);
        $yerelCari[$ref] = (int)$db->lastInsertId();
        sebo_esleme_kaydet($db, 'cari', (string)$ref, $yerelCari[$ref], true, 'kopya testi', 1);
    }
    return $yerelCari[$ref];
};
$stokKart = static function (string $tur, int $ref, ?int $ambTip) use ($db, $sql): int {
    $sql("INSERT INTO stok_kartlar (kod, ad, tip, aktif, ambalaj_tip_id) VALUES (?, ?, ?, 1, ?)", ['TST' . $tur . $ref, 'TEST ' . tr_buyuk($tur) . ' ' . $ref, $tur === 'stok' ? 'urun' : 'ambalaj', $ambTip]);
    $id = (int)$db->lastInsertId();
    sebo_esleme_kaydet($db, $tur, (string)$ref, $id, true, 'kopya testi', 1);
    return $id;
};
$musteri = $cariKart((int)$s['CARI_REF'], 'musteri');
$mustahsil = $cariKart((int)$s['M_CARI'], 'tedarikci');
$urun = $stokKart('stok', (int)$s['STOK'], null);
$kasa = $stokKart('ambalaj', (int)$s['AMB'], 1);
$palet = $stokKart('palet', (int)$s['PALET_REF'], 2);
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('TST', 'TEST DEPO')");
$depo = (int)$db->lastInsertId();
sebo_esleme_kaydet($db, 'sube', (string)(int)$s['SUBE_REF'], $depo, true, 'kopya testi', 1);
sebo_esleme_kaydet($db, 'depo', (string)(int)$ykSablon['DEPO_REF'], $depo, true, 'kopya testi', 1);
sebo_esleme_kaydet($db, 'kullanici', $kul, 1, true, 'kopya testi', 1);
$ykMusteri = $cariKart((int)$ykSablon['CARI_REF'], 'musteri');
ok('eşlemeler kuruldu (kartlar ajanın okuduğu gerçek SEBO kartları)', (int)$sql("SELECT COUNT(*) FROM sebo_esleme WHERE birincil = 1")->fetchColumn() >= 7);

echo "\n=== 3. Palet fişi gönderimi ===\n";
$adet = (int)$s['ADET']; $darali = (int)$s['DARALI']; $dara = (string)(float)$s['DARA'];
$form = static fn(array $ek = []): array => $ek + ['tarih' => date('Y-m-d'), 'parti_no' => 'gönderim testi', 'cari_id' => (string)$musteri, 'palet_id' => (string)$palet,
    'plt_dara' => (string)(float)$s['PLT_DARA'], 'sube_id' => (string)$depo, 'aciklama' => 'şğüiöç ıi kopya testi', 'aciklama2' => '',
    'satir' => [['mustahsil_id' => (string)$mustahsil, 'stok_id' => (string)$urun, 'ambalaj_id' => (string)$kasa, 'amb_dara' => (string)(float)$s['AMB_DARA'],
        'adet' => (string)$adet, 'darali' => (string)$darali, 'dara' => $dara]]];
$f1 = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form()), 1);
$hz = sebo_gonderim_hazirla($db, sebo_gonderim_fis_getir($db, $f1), 1, sebo_gonderim_ayar($db));
ok('hazırlık: eşlemeler tam, yük kuruldu', $hz['hatalar'] === [] && $hz['yuk'] !== null, implode(' | ', $hz['hatalar']));
ok('gönderim KAPALI: gönder reddedilir', str_contains((string)$hata(fn() => sebo_gonderim_gonder($db, $f1, 1)), 'kapalı'));
sebo_gonderim_ayar_kaydet($db, ['acik' => '1', 'hedef_db' => 'ASYAFRESH.FDB', 'gunluk_sinir' => '1'], 1);   // yanlış hedef: canlı adı
$is1 = sebo_gonderim_gonder($db, $f1, 1);
$t = $ajan->tur();
ok('KİLİT: hedef (canlı adı) ≠ bağlı kopya → YAZILMADI, iş kuyrukta, kopyada satır değişmedi', ($t['ozet']['gonderim'] ?? '') === 'hedef_db_farkli'
    && sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::KUYRUKTA && $tabloSay() === $sayIlk, json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
$f2 = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'SINIR'])), 1);
ok('pilot günlük sınırı (1): ikinci gönderim reddedilir', str_contains(mb_strtolower((string)$hata(fn() => sebo_gonderim_gonder($db, $f2, 1))), 'sınır'));
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '0'], 1);
$is2 = sebo_gonderim_gonder($db, $f2, 1);
sebo_gonderim_geri_al($db, $f2, 1);
ok('geri al: iş iptal, fiş taslakta', sebo_gonderim_is($db, $is2)['durum'] === SeboIsDurumu::IPTAL && sebo_gonderim_fis_getir($db, $f2)['fis']['durum'] === SeboKayitDurumu::YEREL_TASLAK);
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => strtolower($dbAdi)], 1);
$maxBelge = (int)$fbTek('SELECT MAX(BELGE_NO) FROM IHRACATPALET WHERE SUBE_REF = ' . (int)$s['SUBE_REF'] . ' AND TRN_SUBE_REF IS NULL');
$t = $ajan->tur();
$fis = sebo_gonderim_fis_getir($db, $f1)['fis'];
$ref1 = (int)$fis['sebo_ref'];
ok('hedef = bağlı kopya → yazıldı; tekrar okuma eşit → esitlendi, iş basarili (iptal edilen ikinci iş YAZILMADI)', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1'
    && $fis['durum'] === SeboKayitDurumu::ESITLENDI && sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::BASARILI, json_encode([$t['ozet'], $fis['son_mesaj'], array_slice($loglar, -3)], JSON_UNESCAPED_UNICODE));
$sayac = static fn(string $ad): int => (int)trim((string)$fbTek("SELECT DEGER FROM PARAMS WHERE ADI = '$ad' AND SUBE = " . (int)$s['SUBE_REF']));
ok('SEBO\'nun belge no sayacı ilerledi (sıradaki fiş aynı numarayı almaz)', $sayac('PALET_FISI_NO') === (int)$fis['sebo_belge_no'] + 1, (string)$sayac('PALET_FISI_NO'));
ok('BELGE_NO = şubedeki son belge + 1; REF = SEBO üreteci (GEN_IHRACATPALET + 1)', (int)$fis['sebo_belge_no'] === $maxBelge + 1 && $ref1 === (int)$genIlk['P'] + 1,
    json_encode([$fis['sebo_belge_no'], $maxBelge, $ref1, $genIlk]));
$b = $fb(["SELECT * FROM IHRACATPALET WHERE REF = $ref1"])[0] ?? [];
$d = $fb(["SELECT * FROM IHRACATPALETDETAY WHERE BELGE_REF = $ref1"]);
ok('SEBO başlığı: müşteri/palet/şube REF\'leri, palet darası, USER_NAME/USER_ACT, YUKLEME_REF + TRN_SUBE_REF boş, USER_TIME dolu',
    (int)$b['CARI_REF'] === (int)$s['CARI_REF'] && (int)$b['PALET_REF'] === (int)$s['PALET_REF'] && (int)$b['SUBE_REF'] === (int)$s['SUBE_REF']
    && abs((float)$b['PLT_DARA'] - (float)$s['PLT_DARA']) < 0.0001 && trim((string)$b['USER_NAME']) === $kul && trim((string)$b['USER_ACT']) === 'Eklendi'
    && $b['YUKLEME_REF'] === null && $b['TRN_SUBE_REF'] === null && (string)$b['USER_TIME'] !== '', json_encode($b, JSON_UNESCAPED_UNICODE));
ok('SEBO detayı: tek satır, REF SEBO üretecinden, müstahsil/ürün/ambalaj, safi = daralı − dara', count($d) === 1 && (int)$d[0]['REF'] > 0 && (int)$d[0]['CARI_REF'] === (int)$s['M_CARI']
    && (int)$d[0]['STOK_REF'] === (int)$s['STOK'] && (int)$d[0]['AMBALAJ_REF'] === (int)$s['AMB'] && (int)$d[0]['ADET'] === $adet
    && abs((float)$d[0]['SAFI'] - ($darali - (float)$dara)) < 0.0001, json_encode($d, JSON_UNESCAPED_UNICODE));
ok('Türkçe metin: UTF8 okumada BÜYÜK HARF (i→İ, ı→I)', trim((string)$b['PARTI_NO']) === 'GÖNDERİM TESTİ' && trim((string)$b['ACIKLAMA']) === 'ŞĞÜİÖÇ Iİ KOPYA TESTİ', json_encode([$b['PARTI_NO'], $b['ACIKLAMA']], JSON_UNESCAPED_UNICODE));
$ham = (string)($fb(["SELECT PARTI_NO FROM IHRACATPALET WHERE REF = $ref1"], 'NONE')[0]['PARTI_NO'] ?? '');
ok('Türkçe metin WIN1254 baytlarıyla saklandı (İ = DD, Ö = D6) — SEBO programı aynı baytları okur', str_starts_with(bin2hex(rtrim($ham)), bin2hex(iconv('UTF-8', 'WINDOWS-1254', 'GÖNDERİM TESTİ'))),
    bin2hex($ham));
$gunce = $fb(["SELECT TRIM(BELGE_TIPI) AS T, TRIM(USER_NAME) AS U, TRIM(USER_ACT) AS A FROM GUNCE WHERE BELGE_REF = $ref1 AND BELGE_TIPI = 'PF'"]);
ok('GUNCE: SEBO\'nun KENDİ tetikleyicisi \'PF ' . $ref1 . ' Eklendi\' yazdı', count($gunce) === 1 && $gunce[0]['A'] === 'Eklendi' && $gunce[0]['U'] === $kul, json_encode($gunce, JSON_UNESCAPED_UNICODE));
$t = $ajan->tur();
$ayna = $sql('SELECT * FROM sebo_palet_fisleri WHERE sebo_ref = ?', [$ref1])->fetch(PDO::FETCH_ASSOC);
ok('ajan GUNCE ile yeni fişi aynaya okudu (artımlı)', is_array($ayna) && (int)$ayna['belge_no'] === (int)$fis['sebo_belge_no'] && (int)$ayna['silindi'] === 0, json_encode([$t['ozet']['palet'] ?? null, $ayna], JSON_UNESCAPED_UNICODE));
$fr = array_values(array_filter(sebo_izleme_farklar($db, true), static fn(array $r): bool => (int)$r['fis_id'] === $f1));
ok('Faz 4 fark raporu: gönderilen yük ↔ SEBO aynası EŞİT', count($fr) === 1 && $fr[0]['tur'] === 'esit', json_encode($fr, JSON_UNESCAPED_UNICODE));

echo "\n=== 4. Ağ kesintisi (idempotency) ===\n";
$fR = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'REZERV YOK'])), 1);
$isR = sebo_gonderim_gonder($db, $fR, 1);
$pfOnce = (int)$fbTek('SELECT COUNT(*) FROM IHRACATPALET');
$engel = 'gonderim_rezerv';
$t = $ajan->tur();
$engel = '';
ok('rezerv siteye ulaşmadı → Firebird transaction geri alındı, HİÇBİR ŞEY yazılmadı', ($t['ozet']['gonderim'] ?? '') === 'rezerv_yok 1' && (int)$fbTek('SELECT COUNT(*) FROM IHRACATPALET') === $pfOnce
    && sebo_gonderim_is($db, $isR)['sebo_ref'] === null, json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
$sql('UPDATE sebo_sync_jobs SET kilit_zamani = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - SEBO_GONDERIM_KILIT_SN - 60), $isR]);
$ajan->tur();
$sql('UPDATE sebo_sync_jobs SET guncelleme = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 3600), $isR]);
$ajan->tur();
ok('zaman aşımı → tekrar_dene → sonraki turda yazıldı (tek kayıt)', sebo_gonderim_fis_getir($db, $fR)['fis']['durum'] === SeboKayitDurumu::ESITLENDI
    && (int)$fbTek('SELECT COUNT(*) FROM IHRACATPALET') === $pfOnce + 1 && (int)sebo_gonderim_is($db, $isR)['deneme'] === 2);
$fK = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'SONUC KAYIP'])), 1);
$isK = sebo_gonderim_gonder($db, $fK, 1);
$engel = 'gonderim_sonuc';
try { $ajan->tur(); } catch (AjanSiteHatasi) { /* sonuç ulaşmadı */ }
$engel = '';
$jK = sebo_gonderim_is($db, $isK);
ok('sonuç ulaşmadı: SEBO\'ya yazıldı, iş calisiyor + REF kayıtlı', (int)$fbTek('SELECT COUNT(*) FROM IHRACATPALET') === $pfOnce + 2 && $jK['durum'] === SeboIsDurumu::CALISIYOR && (int)$jK['sebo_ref'] > 0);
$sql('UPDATE sebo_sync_jobs SET kilit_zamani = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - SEBO_GONDERIM_KILIT_SN - 60), $isK]);
$t = $ajan->tur();
ok('bayat + REF → kontrol: SEBO\'da bulundu → esitlendi; ÇİFT KAYIT YOK', ($t['ozet']['gonderim'] ?? '') === 'kontrol_bulundu 1' && sebo_gonderim_fis_getir($db, $fK)['fis']['durum'] === SeboKayitDurumu::ESITLENDI
    && (int)$fbTek('SELECT COUNT(*) FROM IHRACATPALET') === $pfOnce + 2, json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));

echo "\n=== 5. Araç yükleme gönderimi ===\n";
$ajan->tur();   // yeni palet fişleri aynaya
$p2 = (int)$sablonlar[1]['REF'];
$ykForm = static fn(array $ek, array $paletler): array => $ek + ['tarih' => date('Y-m-d'), 'parti_no' => 'yük testi', 'cari_id' => (string)$ykMusteri, 'nakliyatci_id' => '',
    'plaka' => '07 tst 07', 'dorse' => '', 'sofor' => 'test şoför', 'aciklama' => 'kopya testi ığü', 'aciklama2' => '', 'depo_id' => (string)$depo, 'sube_id' => (string)$depo,
    'palet' => array_map('strval', $paletler)];
$y1 = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($ykForm([], [$ref1, $p2])), 1);
$hz = sebo_yukleme_gonderim_hazirla($db, sebo_yukleme_gonderim_getir($db, $y1), 1, sebo_gonderim_ayar($db));
ok('hazırlık: yeni gönderilen palet fişi + kopyadaki boştaki fiş, SEBO dara kuralı', $hz['hatalar'] === [] && ($hz['yuk']['toplam']['palet'] ?? 0) === 2, implode(' | ', $hz['hatalar']));
ok('yükleme anahtarı KAPALI iken gönder reddedilir', str_contains((string)$hata(fn() => sebo_yukleme_gonderim_gonder($db, $y1, 1)), 'kapalı'));
sebo_gonderim_ayar_kaydet($db, ['yukleme_acik' => '1'], 1);
$isY = sebo_yukleme_gonderim_gonder($db, $y1, 1);
$genY = (int)$fbTek('SELECT GEN_ID(GEN_IHRACATYUKLEME, 0) FROM RDB$DATABASE');
$t = $ajan->tur();
$k = sebo_yukleme_gonderim_getir($db, $y1)['kayit'];
$yRef = (int)$k['sebo_ref'];
ok('ajan yazdı; tekrar okuma eşit → yükleme esitlendi, iş basarili', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1' && $k['durum'] === SeboKayitDurumu::ESITLENDI
    && sebo_gonderim_is($db, $isY)['durum'] === SeboIsDurumu::BASARILI && $yRef === $genY + 1, json_encode([$t['ozet'], $k['son_mesaj'], array_slice($loglar, -3)], JSON_UNESCAPED_UNICODE));
$yb = $fb(["SELECT * FROM IHRACATYUKLEME WHERE REF = $yRef"])[0] ?? [];
$yd = $fb(["SELECT * FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = $yRef ORDER BY SATIR_NO"]);
ok('SEBO yükleme başlığı: müşteri, depo, şube, toplamlar = yük; plaka boşluksuz; şoför BÜYÜK HARF', (int)$yb['CARI_REF'] === (int)$ykSablon['CARI_REF'] && (int)$yb['DEPO_REF'] === (int)$ykSablon['DEPO_REF']
    && (int)$yb['PALET'] === 2 && (int)$yb['SAFI'] === (int)$hz['yuk']['toplam']['safi'] && trim((string)$yb['PLAKA']) === '07TST07' && trim((string)$yb['SOFOR']) === 'TEST ŞOFÖR',
    json_encode($yb, JSON_UNESCAPED_UNICODE));
ok('SEBO yükleme satırları: SATIR_NO sırası, palet fişi REF\'leri', count($yd) === 2 && (int)$yd[0]['PALETFISI_REF'] === $ref1 && (int)$yd[1]['PALETFISI_REF'] === $p2);
$isaret = array_map('intval', array_column($fb(["SELECT REF FROM IHRACATPALET WHERE YUKLEME_REF = $yRef ORDER BY REF"]), 'REF'));
ok('SEBO\'nun KENDİ tetikleyicisi (yuklemedenpaletisaretle) iki palet fişine YUKLEME_REF koydu', $isaret === array_values(array_unique([min($ref1, $p2), max($ref1, $p2)])), json_encode($isaret));
$gunceY = $fb(["SELECT TRIM(USER_ACT) AS A FROM GUNCE WHERE BELGE_TIPI = 'AY' AND BELGE_REF = $yRef"]);
ok('GUNCE: \'AY ' . $yRef . ' Eklendi\' (SEBO tetikleyicisi)', count($gunceY) === 1 && $gunceY[0]['A'] === 'Eklendi', json_encode($gunceY));
$t = $ajan->tur();
$ydt = sebo_yukleme_detay($db, $yRef);
ok('ajan yüklemeyi aynaya okudu; SEBO\'nun kendi tutarlılık denetimleri temiz', $ydt !== null && !array_filter($ydt['denetim'], static fn(array $x): bool => !$x['ok']),
    json_encode([$t['ozet']['yukleme'] ?? null, array_values(array_filter($ydt['denetim'] ?? [], static fn(array $x): bool => !$x['ok']))], JSON_UNESCAPED_UNICODE));
ok('palet aynası da güncellendi (GUNCE PF): iki fiş yükleme ' . $yRef . '\'e bağlı', (int)$sql('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE yukleme_ref = ?', [$yRef])->fetchColumn() === 2);
$ayYuk = json_decode((string)$k['gonderim_yuku'], true);
$yfark = sebo_yukleme_karsilastir($ayYuk, $yb, $yd, (int)$k['sebo_belge_no']);
ok('yük ↔ SEBO satırı karşılaştırması: fark yok', $yfark === [], json_encode($yfark, JSON_UNESCAPED_UNICODE));

echo "\n=== 6. Yarış: SEBO kullanıcısı aynı palet fişini başka yüklemeye koyar ===\n";
$p3 = (int)($sablonlar[2]['REF'] ?? 0);
if ($p3 > 0) {
    $y2 = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($ykForm(['parti_no' => 'YARIS'], [$p3])), 1);
    $isY2 = sebo_yukleme_gonderim_gonder($db, $y2, 1);
    $r3 = $fb(["SELECT P.PALET_REF, P.PLT_DARA, D.STOK_REF, D.AMBALAJ_REF, D.AMB_DARA, D.ADET, D.DARALI FROM IHRACATPALET P JOIN IHRACATPALETDETAY D ON D.BELGE_REF = P.REF WHERE P.REF = $p3"])[0];
    // SEBO programının yapacağı gibi: satır önce, başlık sonra (tetikleyici palet fişini işaretler). YALNIZ geçici kopyada.
    $yRefX = (int)$fbTek('SELECT GEN_ID(GEN_IHRACATYUKLEME, 1) FROM RDB$DATABASE');
    $fb(["INSERT INTO IHRACATYUKLEMEDETAY (BELGE_REF, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, PALETFISI_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI) VALUES ($yRefX, 1, "
        . (int)$r3['STOK_REF'] . ', ' . (int)$r3['AMBALAJ_REF'] . ', ' . (int)$r3['PALET_REF'] . ", $p3, " . (int)$r3['ADET'] . ', ' . (int)$r3['DARALI'] . ', 0, ' . (float)$r3['PLT_DARA'] . ', ' . (float)$r3['AMB_DARA'] . ', 0)',
        "INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, CARI_REF, PALET, SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ($yRefX, CURRENT_DATE, 999999, " . (int)$ykSablon['CARI_REF'] . ", 1, "
        . (int)$s['SUBE_REF'] . ", 'YARIS', 'Eklendi', CURRENT_TIMESTAMP)"]);
    $once = (int)$fbTek('SELECT COUNT(*) FROM IHRACATYUKLEME');
    $t = $ajan->tur();
    $k2 = sebo_yukleme_gonderim_getir($db, $y2)['kayit'];
    ok('ajan yazmadan önce SEBO\'yu yeniden okudu → YAZMADI, iş kalıcı hata, açıklayıcı mesaj', (int)$fbTek('SELECT COUNT(*) FROM IHRACATYUKLEME') === $once
        && sebo_gonderim_is($db, $isY2)['durum'] === SeboIsDurumu::KALICI_HATA && str_contains((string)$k2['son_mesaj'], 'zaten bir araç yüklemesinde'),
        json_encode([$t['ozet'], $k2['son_mesaj']], JSON_UNESCAPED_UNICODE));
} else {
    echo "  ATLANDI: kopyada üçüncü boştaki palet fişi yok.\n";
}

echo "\n=== 7. Yan etki ===\n";
$saySon = $tabloSay();
$degisen = [];
foreach ($saySon as $tb => $n) if (($sayIlk[$tb] ?? -1) !== $n) $degisen[$tb] = $n - ($sayIlk[$tb] ?? 0);
ksort($degisen);
echo '  değişen tablolar: ' . json_encode($degisen) . "\n";
ok('yalnız beklenen tablolar değişti (palet fişi, palet detayı, yükleme, yükleme satırı, GUNCE)',
    array_keys($degisen) === array_values(array_intersect(['GUNCE', 'IHRACATPALET', 'IHRACATPALETDETAY', 'IHRACATYUKLEME', 'IHRACATYUKLEMEDETAY'], array_keys($degisen))),
    json_encode($degisen));
ok('palet: 3 fiş + 3 detay (rezerv kaybı ve sonuç kaybı çift kayıt üretmedi)', ($degisen['IHRACATPALET'] ?? 0) === 3 && ($degisen['IHRACATPALETDETAY'] ?? 0) === 3);
ok('yükleme: bizim 1 + yarış benzetimi 1 (ajanın reddettiği iş yazılmadı)', ($degisen['IHRACATYUKLEME'] ?? 0) === ($p3 > 0 ? 2 : 1));
ok('GUNCE: 3 palet ekleme + 1 yükleme + 2 palet işareti' . ($p3 > 0 ? ' + yarış (1 yükleme + 1 işaret)' : '') . ' — hepsi SEBO tetikleyicilerinden',
    ($degisen['GUNCE'] ?? 0) === 6 + ($p3 > 0 ? 2 : 0));
ok('ajan günlüğünde anahtar yok', !array_filter($loglar, static fn(string $m): bool => str_contains($m, $anahtar)));

echo "\n=== 8. Var olan yüklemenin başlığını düzeltme (v701) ===\n";
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '1'], 1);
$yo = static fn(): array => $fb(["SELECT * FROM IHRACATYUKLEME WHERE REF = $yRef"])[0];
$bag = static fn(): array => $fb(["SELECT REF, YUKLEME_REF FROM IHRACATPALET WHERE YUKLEME_REF = $yRef ORDER BY REF"]);
$once = $yo(); $bagOnce = $bag(); $cariOnce = (int)$fbTek('SELECT COUNT(*) FROM CARIHAREKET');
$ajan->tur(); $ajan->hizliBak();
$say1 = $tabloSay();
$e = [];
foreach (SEBO_DUZELTME_TANIM[SEBO_DUZELTME_YUKLEME] as $a => $t) $e[$a] = (string)sebo_duzeltme_normal(SEBO_DUZELTME_YUKLEME, $a, sebo_ye_plan_satirlari($db, [$yRef])[$yRef][$a] ?? null);
sebo_duzeltme_kaydet($db, SEBO_DUZELTME_YUKLEME, $yRef, (int)$once['BELGE_NO'], $e, ['sofor' => 'DÜZELTİLEN ŞOFÖR', 'plaka' => '34İĞŞ1', 'sofor_not' => 'ÇÖÜ'] + $e, 1);
ok('kaydedilince hızlı bakış tur ister', $ajan->hizliBak());
$t0 = microtime(true); $t = $ajan->tur(); echo '  tur ' . round(microtime(true) - $t0, 2) . " sn\n";
$son = $yo();
ok('gerçek şemada yazıldı; Türkçe metin doğru; USER_ACT SEBO yazımıyla', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1' && trim((string)$son['SOFOR']) === 'DÜZELTİLEN ŞOFÖR' && trim((string)$son['PLAKA']) === '34İĞŞ1'
    && trim((string)$son['SOFOR_NOT']) === 'ÇÖÜ' && trim((string)$son['USER_ACT']) === 'Degişti', json_encode([$t['ozet'], $loglar ? end($loglar) : null], JSON_UNESCAPED_UNICODE));
$dz = array_flip(['SOFOR', 'PLAKA', 'SOFOR_NOT', 'USER_NAME', 'USER_ACT', 'USER_TIME']);
$bosNull = static fn(array $r): array => array_map(static fn($v): string => trim((string)$v), array_diff_key($r, $dz));
ok('diğer alanlar aynı; palet bağları korundu; cari hareket ve satır sayıları değişmedi (yalnız GUNCE)', $bosNull($once) === $bosNull($son) && $bag() === $bagOnce && (int)$fbTek('SELECT COUNT(*) FROM CARIHAREKET') === $cariOnce
    && array_keys(array_diff_assoc($tabloSay(), $say1)) === ['GUNCE'], json_encode([array_diff_assoc($bosNull($once), $bosNull($son)), array_diff_assoc($tabloSay(), $say1)], JSON_UNESCAPED_UNICODE));
ok('site eşitlendi', sebo_ye_plan_satirlari($db, [$yRef])[$yRef]['sofor'] === 'DÜZELTİLEN ŞOFÖR' && sebo_duzeltme_durumu($db, SEBO_DUZELTME_YUKLEME, $yRef) === null);

echo "\n=== 9. Var olan palet fişini düzeltme + iptal (v705) ===\n";
$rR = (int)sebo_gonderim_fis_getir($db, $fR)['fis']['sebo_ref'];
$rK = (int)sebo_gonderim_fis_getir($db, $fK)['fis']['sebo_ref'];
$pfB = static fn(int $r): array => $fb(["SELECT * FROM IHRACATPALET WHERE REF = $r"])[0] ?? [];
$pfD = static fn(int $r): array => $fb(["SELECT * FROM IHRACATPALETDETAY WHERE BELGE_REF = $r ORDER BY REF"]);
$say4 = static fn($v): string => number_format((float)$v, 4, '.', '');
$pdYaz = ajan_yazici(SEBO_PDZ_MODUL, $fbAyar);
$pdYuk = static fn(int $r, array $ek): array => $ek + ['islem' => 'duzelt', 'hedef_ref' => $r, 'belge_no' => (int)$pfB($r)['BELGE_NO'], 'user_name' => $kul, 'degisen' => [], 'satirlar' => array_map('intval', array_column($pfD($r), 'REF')), 'detay' => []];
$b0 = $pfB($rR); $d0 = $pfD($rR)[0]; $say2 = $tabloSay();
$yeniDarali = (string)((int)$d0['DARALI'] + 10);
$pdYaz->yaz($pdYuk($rR, ['degisen' => ['parti_no' => ['eski' => trim((string)$b0['PARTI_NO']), 'yeni' => 'DÜZELTİLDİ ŞĞ']],
    'detay' => [(int)$d0['REF'] => ['darali' => ['eski' => $say4($d0['DARALI']), 'yeni' => $say4($yeniDarali)], 'safi' => ['eski' => $say4($d0['SAFI']), 'yeni' => $say4((string)((float)$d0['SAFI'] + 10))]]]]), static function (): void {});
$b1 = $pfB($rR); $d1 = $pfD($rR)[0]; $fark = array_diff_assoc($tabloSay(), $say2);
$sil = static fn(array $r, array $k): array => array_map(static fn($v): string => trim((string)$v), array_diff_key($r, array_flip($k)));
ok('gerçek şemada düzeltildi: başlık + satır, Türkçe metin, USER_ACT; diğer alanlar aynı', trim((string)$b1['PARTI_NO']) === 'DÜZELTİLDİ ŞĞ' && (float)$d1['DARALI'] === (float)$yeniDarali && trim((string)$b1['USER_ACT']) === 'Degişti'
    && $sil($b0, ['PARTI_NO', 'USER_NAME', 'USER_ACT', 'USER_TIME']) === $sil($b1, ['PARTI_NO', 'USER_NAME', 'USER_ACT', 'USER_TIME']) && $sil($d0, ['DARALI', 'SAFI']) === $sil($d1, ['DARALI', 'SAFI']), json_encode([$b1, $d1], JSON_UNESCAPED_UNICODE));
ok('yalnız GUNCE\'ye satır eklendi (SEBO tetikleyicisi)', array_keys($fark) === ['GUNCE'], json_encode($fark));
$pdYaz->yaz($pdYuk($rK, ['islem' => 'iptal']), static function (): void {});
$g = $fb(["SELECT FIRST 1 TRIM(USER_ACT) AS A FROM GUNCE WHERE BELGE_TIPI = 'PF' AND BELGE_REF = $rK ORDER BY REF DESC"])[0]['A'] ?? '';
ok('iptal: fiş durur, USER_ACT = İptal, satırlarını SEBO\'nun KENDİ tetikleyicisi siler, GUNCE\'ye İptal düşer', trim((string)$pfB($rK)['USER_ACT']) === 'İptal' && $pfD($rK) === [] && $g === 'İptal', json_encode([$pfB($rK)['USER_ACT'] ?? null, $pfD($rK), $g], JSON_UNESCAPED_UNICODE));
ok('araca yüklenmiş gerçek fişe düzeltme de iptal de yazılmaz', $hata(fn() => $pdYaz->yaz($pdYuk($ref1, ['islem' => 'iptal']), static function (): void {})) !== null && $pfD($ref1) !== [] && trim((string)$pfB($ref1)['USER_ACT']) !== 'İptal');
$ajan->tur();
$ip = $sql('SELECT iptal FROM sebo_palet_fisleri WHERE sebo_ref = ?', [$rK])->fetchColumn();
ok('ikisi de aynaya döndü', (int)$ip === 1 && $sql('SELECT parti_no FROM sebo_palet_fisleri WHERE sebo_ref = ?', [$rR])->fetchColumn() === 'DÜZELTİLDİ ŞĞ', json_encode($ip));

echo "\n=== 10. Var olan yüklemeye palet ekleme / çıkarma + iptal (v709) ===\n";
require_once $ROOT . '/config/sebo_yukleme_palet.php';
$ajan->tur();
$say3 = $tabloSay(); $b0 = $yo(); $yaz = static fn(array $b): array => array_map('intval', array_intersect_key($b, array_flip(['PALET', 'ADET', 'DARALI', 'DARA', 'SAFI'])));
$satir = static fn(): array => $fb(["SELECT * FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = $yRef ORDER BY SATIR_NO"]);
sebo_ypl_kaydet($db, $yRef, 'degistir', [$p2], [$rR], 1);
$t = $ajan->tur();
$b1 = $yo(); $sn = $satir();
$tp = static fn(string $k): int => (int)round(array_sum(array_map(static fn(array $x): float => (float)$x[$k], $sn)));
ok('gerçek şemada: çıkan satır gitti, yeni satır sonda; başlık toplamı = satırlar', array_map('intval', array_column($sn, 'PALETFISI_REF')) === [$ref1, $rR] && (int)$sn[1]['SATIR_NO'] === 3
    && $yaz($b1) === ['PALET' => 2, 'ADET' => $tp('ADET'), 'DARALI' => $tp('DARALI'), 'DARA' => $tp('DARA'), 'SAFI' => $tp('SAFI')] && trim((string)$b1['USER_ACT']) === 'Degişti', json_encode([$t['ozet'], $yaz($b1), $sn, end($loglar)], JSON_UNESCAPED_UNICODE));
ok('satır açıklaması palet fişinden (SEBO gibi)', trim((string)$sn[1]['ACIKLAMA']) === trim(mb_substr((string)$pfB($rR)['ACIKLAMA'], 0, 60)));
ok('SEBO tetikleyicileri: çıkan palet boşta, kalan + eklenen yüklemeye bağlı', (int)$pfB($p2)['YUKLEME_REF'] === 0 && (int)$pfB($ref1)['YUKLEME_REF'] === $yRef && (int)$pfB($rR)['YUKLEME_REF'] === $yRef);
$kor = ['PALET', 'ADET', 'DARALI', 'DARA', 'SAFI', 'USER_NAME', 'USER_ACT', 'USER_TIME'];
ok('başlığın diğer alanları ve satır sayıları aynı (yalnız GUNCE büyür)', $sil($b0, $kor) === $sil($b1, $kor) && array_keys(array_diff_assoc($tabloSay(), $say3)) === ['GUNCE'], json_encode(array_diff_assoc($tabloSay(), $say3)));
$ajan->tur();
$ydt = sebo_yukleme_detay($db, $yRef);
ok('aynaya döndü; tutarlılık denetimleri temiz; ekranda bekleyen yok', !array_filter($ydt['denetim'], static fn(array $x): bool => !$x['ok']) && sebo_ypl_durumu($db, $yRef) === null,
    json_encode([array_values(array_filter($ydt['denetim'], static fn(array $x): bool => !$x['ok'])), sebo_ypl_durumu($db, $yRef)], JSON_UNESCAPED_UNICODE));
$ftrli = $fb(['SELECT FIRST 1 REF, BELGE_NO FROM IHRACATYUKLEME WHERE FTR_REF > 0 ORDER BY REF DESC'])[0] ?? null;
$ypYaz = ajan_yazici(SEBO_YPL_MODUL, $fbAyar);
if ($ftrli !== null) ok('faturalı gerçek yükleme reddedilir', str_contains((string)$hata(fn() => $ypYaz->yaz(['islem' => 'iptal', 'hedef_ref' => (int)$ftrli['REF'], 'belge_no' => (int)$ftrli['BELGE_NO'], 'user_name' => $kul], static function (): void {})), 'faturası var'));
sebo_ypl_kaydet($db, $yRef, 'iptal', [], [], 1);
$ajan->tur();
ok('yükleme iptali: başlık İptal, satırları SEBO siler, paletler boşta', trim((string)$yo()['USER_ACT']) === 'İptal' && $satir() === [] && $bag() === [], json_encode([$satir(), $bag(), end($loglar)], JSON_UNESCAPED_UNICODE));
$ajan->tur();
ok('iptal aynaya döndü', (int)$sql('SELECT iptal FROM sebo_yukleme_fisleri WHERE sebo_ref = ?', [$yRef])->fetchColumn() === 1);
$ypYaz = null;

echo "\n=== 11. Kartlar: yeni + düzeltme (v710) ===\n";
$kYaz = static fn(string $m): SeboYazici => ajan_yazici($m, $fbAyar);
$deg = static fn(array $yeni, array $eski = []): array => array_map(static fn($v, $a): array => ['eski' => $eski[$a] ?? '', 'yeni' => $v], $yeni, array_keys($yeni));
$kYuk = static fn(string $m, int $id, int $tip, array $a): array => ['islem' => 'ekle', 'hedef_ref' => -$id, 'yerel_id' => $id, 'tip' => $tip, 'user_name' => $kul, 'degisen' => array_combine(array_keys($a), $deg($a))];
$kTablo = ['kart_cari' => 'CARIKART', 'kart_stok' => 'STOKKART', 'kart_ambalaj' => 'AMBALAJTANIM', 'kart_palet' => 'PALETTANIM'];
$say5 = $tabloSay();
$bosAd = ['yabanci_adi' => 'KOPYA TEST', 'pasif' => '0'];
$yeniK = [
    ['kart_cari', 1, $cM = ['unvan' => 'KOPYA TESTİ MÜŞTERİ ŞĞIİ', 'vtck' => '', 'vergi_dairesi' => 'KUMLUCA', 'gsm' => '05320000000', 'e_posta' => 'ornek@example.com', 'adres1' => 'ADRES BİR', 'adres2' => '', 'pasif' => '0']],
    ['kart_cari', 2, ['unvan' => 'KOPYA TESTİ ÜRETİCİ'] + $cM],
    ['kart_stok', 0, ['adi' => 'KOPYA TESTİ ÜRÜN', 'gtip' => '070960', 'kdv' => '1', 'birim_ref' => 2] + $bosAd],
    ['kart_ambalaj', 0, ['adi' => 'KOPYA TESTİ KASA', 'agirlik' => '1.35'] + $bosAd],
    ['kart_palet', 0, ['adi' => 'KOPYA TESTİ PALET', 'agirlik' => '22.50'] + $bosAd],
];
foreach ($yeniK as $i => [$m, $tip, $a]) {
    $T = $kTablo[$m];
    $sr = $fb(["SELECT FIRST 1 * FROM $T" . ($m === 'kart_cari' ? " WHERE TIP_REF = $tip AND USER_ACT = 'Eklendi'" : ($m === 'kart_stok' ? ' WHERE TIP_REF = 1' : '')) . ' ORDER BY REF DESC'])[0] ?? [];
    $rz = 0;
    $h1 = $hata(function () use ($kYaz, $kYuk, $m, $i, $tip, $a, &$rz): void { $kYaz($m)->yaz($kYuk($m, 7000 + $i, $tip, $a), static function (int $r) use (&$rz): void { $rz = $r; }); });
    $y = $fb(["SELECT * FROM $T WHERE REF = $rz"])[0] ?? [];
    // Program kendi açtığı kartta hangi kolonu dolduruyorsa bizimki de dolu olmalı (boş kalan kolon program ekranında hata verebilir).
    $bosKalan = array_keys(array_filter($sr, static fn($v, string $k): bool => $v !== null && trim((string)$v) !== '' && ($y[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
    ok("$m (tip $tip): gerçek şemada açıldı", $h1 === null && $rz > 0 && trim((string)($y['UNVANI'] ?? $y['ADI'] ?? '')) === ($a['unvan'] ?? $a['adi']), json_encode([$h1, $y], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    echo '       kod ' . trim((string)($y['KODU'] ?? '-')) . ' (önceki ' . trim((string)($sr['KODU'] ?? '-')) . ') · önceki kartta dolu, bizde NULL: ' . (implode(', ', $bosKalan) ?: 'yok') . "\n";
    $isimA = isset($a['unvan']) ? 'unvan' : 'adi';
    $h2 = $hata(fn() => $kYaz($m)->yaz(['hedef_ref' => $rz, 'belge_no' => min($rz, 999999), 'user_name' => $kul, 'degisen' => [$isimA => ['eski' => $a[$isimA], 'yeni' => $a[$isimA] . ' 2']]], static function (): void {}));
    $y2 = $fb(["SELECT * FROM $T WHERE REF = $rz"])[0] ?? [];
    $kor2 = ['UNVANI', 'ADI', 'USER_NAME', 'USER_ACT', 'USER_TIME'];
    ok("$m: düzeltildi; diğer kolonlar aynı", $h2 === null && trim((string)($y2['UNVANI'] ?? $y2['ADI'])) === $a[$isimA] . ' 2' && $sil($y, $kor2) === $sil($y2, $kor2), json_encode([$h2, $y2], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
$ayniIsim = trim((string)$fbTek('SELECT FIRST 1 UNVANI FROM CARIKART WHERE UNVANI IS NOT NULL ORDER BY REF'));
ok('gerçek karttaki ünvanla ikinci kart açılmaz', str_contains((string)$hata(fn() => $kYaz('kart_cari')->yaz($kYuk('kart_cari', 7100, 1, ['unvan' => $ayniIsim] + $cM), static function (): void {})), 'aynı adlı'));
$fark = array_diff_assoc($tabloSay(), $say5);
ok('yalnız kart tabloları büyüdü (UYEDETAY satırını SEBO\'nun kendi tetikleyicisi açar)', array_diff(array_keys($fark), [...array_values($kTablo), 'UYEDETAY']) === [], json_encode($fark));
$t = $ajan->tur();
ok('yeni kartlar aynaya okundu (ek alanlarla)', str_contains((string)$sql("SELECT ek FROM sebo_kartlar WHERE tur = 'cari' AND ad = 'KOPYA TESTİ MÜŞTERİ ŞĞIİ 2'")->fetchColumn(), 'KUMLUCA'), json_encode($t['ozet']['kart'] ?? null));

echo "\n=== 12. Stok giriş fişi: yeni + düzeltme + iptal (v715) ===\n";
$sgYaz = static fn(): SeboYazici => ajan_yazici('stok_giris', $fbAyar);
$sgS = $fb(["SELECT FIRST 1 F.*, D.STOK_REF AS S_STOK, D.BIRIM_REF AS S_BIRIM FROM STOKGIRISFISI F JOIN STOKGIRISFISIDETAY D ON D.BELGE_REF = F.REF WHERE F.USER_ACT = 'Eklendi' AND F.DEPO_REF > 0 ORDER BY F.REF DESC"])[0];
$sgF = ['tarih' => date('Y-m-d'), 'cari_ref' => (int)$sgS['CARI_REF'], 'depo_ref' => (int)$sgS['DEPO_REF'], 'sube_ref' => (int)$sgS['SUBE_REF'], 'irsaliye_no' => 'İRS-ŞĞ', 'aciklama' => 'KOPYA TESTİ', 'burut_toplam' => '1050.0000', 'indirim_toplami' => '50.0000',
    'ara_toplam' => '1000.0000', 'kdv_toplami' => '10.0000', 'fatura_toplami' => '1010.0000'];
$sgSat = ['satir_no' => 1, 'stok_ref' => (int)$sgS['S_STOK'], 'birim_ref' => (int)$sgS['S_BIRIM'], 'miktar' => '105.00', 'fiyat' => '10.0000', 'indirim_orani1' => '4.76', 'indirim_tutari1' => '50.0000', 'kdv_orani' => 1, 'kdv_tutari' => '10.0000',
    'burut_tutar' => '1050.0000', 'net_tutar' => '1010.0000', 'parti_no' => 'P1', 'aciklama' => 'ŞĞ'];
$say6 = $tabloSay(); $sgR = 0;
$h1 = $hata(function () use ($sgYaz, $sgF, $sgSat, $kul, &$sgR): void { $sgYaz()->yaz(['islem' => 'ekle', 'hedef_ref' => -9001, 'user_name' => $kul, 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'fis' => $sgF, 'satirlar' => [$sgSat]], static function (int $r) use (&$sgR): void { $sgR = $r; }); });
$sgB = $fb(["SELECT * FROM STOKGIRISFISI WHERE REF = $sgR"])[0] ?? [];
$sgBos = array_keys(array_filter($sgS, static fn($v, string $k): bool => !str_starts_with($k, 'S_') && $v !== null && trim((string)$v) !== '' && ($sgB[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
ok('gerçek şemada açıldı; numara şubenin sayacından, sayaç ilerledi', $h1 === null && $sgR > 0 && (int)$fbTek("SELECT DEGER FROM PARAMS WHERE ADI = 'STOK_GIRIS_FISI_NO' AND SUBE = " . (int)$sgS['SUBE_REF']) === (int)$sgB['BELGE_NO'] + 1, json_encode([$h1, $sgB], JSON_UNESCAPED_UNICODE));
echo '       belge no ' . ($sgB['BELGE_NO'] ?? '-') . ' · programın kendi fişinde dolu, bizde NULL: ' . (implode(', ', $sgBos) ?: 'yok') . "\n";
ok('cari alacağını SEBO\'nun kendi tetikleyicisi yazdı (tek satır, 1010)', array_map('floatval', array_column($fb(["SELECT ALACAK FROM CARIHAREKET WHERE BELGE_TIPI = 'SG' AND BELGE_REF = $sgR"]), 'ALACAK')) === [1010.0]);
$fark = array_diff_assoc($tabloSay(), $say6);
ok('yalnız fiş, satır, cari hareket ve GUNCE büyüdü', array_diff(array_keys($fark), ['STOKGIRISFISI', 'STOKGIRISFISIDETAY', 'CARIHAREKET', 'GUNCE']) === [], json_encode($fark));
$sgTemel = ['islem' => 'duzelt', 'hedef_ref' => $sgR, 'belge_no' => (int)($sgB['BELGE_NO'] ?? 0), 'user_name' => $kul, 'eski' => ['fis' => $sgF, 'satirlar' => [$sgSat]], 'degisen' => []];
$sgF2 = ['aciklama' => 'KOPYA TESTİ DÜZELTME', 'burut_toplam' => '2050.0000', 'ara_toplam' => '2000.0000', 'kdv_toplami' => '20.0000', 'fatura_toplami' => '2020.0000'] + $sgF;
$sgSat2 = ['satir_no' => 2, 'miktar' => '100.00', 'indirim_orani1' => '0.00', 'indirim_tutari1' => '0.0000', 'burut_tutar' => '1000.0000', 'parti_no' => 'P2'] + $sgSat;
$sgDet = static fn(): array => $fb(["SELECT REF, PARTI_NO, MIKTAR FROM STOKGIRISFISIDETAY WHERE BELGE_REF = $sgR ORDER BY SATIR_NO"]);
$sgCari = static fn(): array => array_map('floatval', array_column($fb(["SELECT ALACAK FROM CARIHAREKET WHERE BELGE_TIPI = 'SG' AND BELGE_REF = $sgR"]), 'ALACAK'));
$d1 = $sgDet(); $say6 = $tabloSay();
$h1 = $hata(fn() => $sgYaz()->yaz(['fis' => $sgF2, 'satirlar' => [$sgSat, $sgSat2]] + $sgTemel, static function (): void {}));
$d2 = $sgDet(); $fark = array_diff_assoc($tabloSay(), $say6);
ok('düzeltme: aynı fişe satır eklendi, ilk satır yerinde, cari alacağı 2020 (tek satır), belge no aynı', $h1 === null && count($d2) === 2 && $d2[0]['REF'] === $d1[0]['REF'] && $sgCari() === [2020.0]
    && (int)$fbTek("SELECT BELGE_NO FROM STOKGIRISFISI WHERE REF = $sgR") === (int)$sgB['BELGE_NO'] && array_diff(array_keys($fark), ['STOKGIRISFISIDETAY', 'GUNCE']) === [], json_encode([$h1, $d2, $sgCari(), $fark], JSON_UNESCAPED_UNICODE));
ok('eski hâli tutmayan düzeltme yazılmaz', str_contains((string)$hata(fn() => $sgYaz()->yaz(['fis' => $sgF, 'satirlar' => [$sgSat]] + $sgTemel, static function (): void {})), 'değişti') && count($sgDet()) === 2);
$h1 = $hata(fn() => $sgYaz()->yaz(['fis' => $sgF, 'satirlar' => [$sgSat], 'eski' => ['fis' => $sgF2, 'satirlar' => [$sgSat, $sgSat2]]] + $sgTemel, static function (): void {}));
ok('düzeltmeyle satır silindi, cari alacağı 1010', $h1 === null && array_column($sgDet(), 'REF') === array_column($d1, 'REF') && $sgCari() === [1010.0], (string)$h1);
$sgI = ['islem' => 'iptal', 'hedef_ref' => $sgR, 'belge_no' => (int)($sgB['BELGE_NO'] ?? 0), 'user_name' => $kul, 'cari_ref' => (int)$sgS['CARI_REF'], 'fatura_toplami' => '1010.0000', 'satir_say' => 1, 'neden' => 'DENEME'];
ok('satır sayısı tutmayan iptal yazılmaz', $hata(fn() => $sgYaz()->yaz(['satir_say' => 2] + $sgI, static function (): void {})) !== null && trim((string)$fbTek("SELECT USER_ACT FROM STOKGIRISFISI WHERE REF = $sgR")) === SEBO_DUZELTME_USER_ACT);
$h1 = $hata(fn() => $sgYaz()->yaz($sgI, static function (): void {}));
ok('iptal: satırlar ve cari hareketi SEBO tetikleyicisiyle kalktı', $h1 === null && trim((string)$fbTek("SELECT USER_ACT FROM STOKGIRISFISI WHERE REF = $sgR")) === 'İptal' && (int)$fbTek("SELECT COUNT(*) FROM STOKGIRISFISIDETAY WHERE BELGE_REF = $sgR") === 0
    && (int)$fbTek("SELECT COUNT(*) FROM CARIHAREKET WHERE BELGE_TIPI = 'SG' AND BELGE_REF = $sgR") === 0, (string)$h1);

echo "\n=== 13. Transfer fişi: yeni + düzeltme + iptal (v715) ===\n";
$trYaz = static fn(): SeboYazici => ajan_yazici('transfer', $fbAyar);
$trS = $fb(["SELECT FIRST 1 F.*, D.STOK_REF AS S_STOK FROM TRANSFERFISI F JOIN TRANSFERFISIDETAY D ON D.BELGE_REF = F.REF WHERE F.USER_ACT <> 'İptal' ORDER BY F.REF"])[0];
$trY = ['islem' => 'ekle', 'hedef_ref' => -9002, 'user_name' => $kul, 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'fis' => ['tarih' => date('Y-m-d'), 'gonderen_sube_ref' => (int)$trS['GONDEREN_SUBE_REF'], 'gonderen_depo_ref' => (int)$trS['GONDEREN_DEPO_REF'],
    'alan_sube_ref' => (int)$trS['ALAN_SUBE_REF'], 'alan_depo_ref' => (int)$trS['ALAN_DEPO_REF'], 'sube_ref' => (int)$trS['SUBE_REF'], 'aciklama' => 'KOPYA TESTİ ŞĞ'],
    'satirlar' => [['satir_no' => 1, 'stok_ref' => (int)$trS['S_STOK'], 'miktar' => '105.00', 'parti_no' => 'P1', 'aciklama' => 'ŞĞ']]];
$say7 = $tabloSay(); $trR = 0;
$h1 = $hata(function () use ($trYaz, $trY, &$trR): void { $trYaz()->yaz($trY, static function (int $r) use (&$trR): void { $trR = $r; }); });
$trB = $fb(["SELECT * FROM TRANSFERFISI WHERE REF = $trR"])[0] ?? [];
$trBos = array_keys(array_filter($trS, static fn($v, string $k): bool => $k !== 'S_STOK' && $v !== null && trim((string)$v) !== '' && ($trB[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
ok('gerçek şemada açıldı; numara şubenin sayacından, sayaç ilerledi', $h1 === null && $trR > 0 && (int)$fbTek("SELECT DEGER FROM PARAMS WHERE ADI = 'TRANSFER_FISI_NO' AND SUBE = " . (int)$trS['SUBE_REF']) === (int)$trB['BELGE_NO'] + 1, json_encode([$h1, $trB], JSON_UNESCAPED_UNICODE));
echo '       belge no ' . ($trB['BELGE_NO'] ?? '-') . ' · programın kendi fişinde dolu, bizde NULL: ' . (implode(', ', $trBos) ?: 'yok') . "\n";
$fark = array_diff_assoc($tabloSay(), $say7);
ok('yalnız fiş, satır ve GUNCE büyüdü (cari / kasa hareketi yok)', array_diff(array_keys($fark), ['TRANSFERFISI', 'TRANSFERFISIDETAY', 'GUNCE']) === [], json_encode($fark));
$trDet = static fn(): array => $fb(["SELECT REF, MIKTAR FROM TRANSFERFISIDETAY WHERE BELGE_REF = $trR ORDER BY SATIR_NO"]);
$d1 = $trDet(); $trT = ['islem' => 'duzelt', 'hedef_ref' => $trR, 'belge_no' => (int)($trB['BELGE_NO'] ?? 0), 'user_name' => $kul, 'eski' => ['fis' => $trY['fis'], 'satirlar' => $trY['satirlar']], 'degisen' => []];
$trS2 = [['miktar' => '90.00'] + $trY['satirlar'][0], ['satir_no' => 2, 'miktar' => '15.00', 'parti_no' => 'P2'] + $trY['satirlar'][0]];
$h1 = $hata(fn() => $trYaz()->yaz(['fis' => ['aciklama' => 'KOPYA TESTİ DÜZELTME'] + $trY['fis'], 'satirlar' => $trS2] + $trT, static function (): void {}));
$d2 = $trDet();
ok('düzeltme: ilk satır yerinde güncellendi, ikinci eklendi, belge no aynı', $h1 === null && count($d2) === 2 && $d2[0]['REF'] === $d1[0]['REF'] && (float)$d2[0]['MIKTAR'] === 90.0 && (int)$fbTek("SELECT BELGE_NO FROM TRANSFERFISI WHERE REF = $trR") === (int)$trB['BELGE_NO'], json_encode([$h1, $d2], JSON_UNESCAPED_UNICODE));
ok('eski hâli tutmayan düzeltme yazılmaz', str_contains((string)$hata(fn() => $trYaz()->yaz(['fis' => $trY['fis'], 'satirlar' => $trY['satirlar']] + $trT, static function (): void {})), 'değişti') && count($trDet()) === 2);
$h1 = $hata(fn() => $trYaz()->yaz(['fis' => $trY['fis'], 'satirlar' => $trY['satirlar'], 'eski' => ['fis' => ['aciklama' => 'KOPYA TESTİ DÜZELTME'] + $trY['fis'], 'satirlar' => $trS2]] + $trT, static function (): void {}));
ok('düzeltmeyle fazla satır silindi', $h1 === null && array_column($trDet(), 'REF') === array_column($d1, 'REF'), (string)$h1);
$trI = ['islem' => 'iptal', 'hedef_ref' => $trR, 'belge_no' => (int)($trB['BELGE_NO'] ?? 0), 'user_name' => $kul, 'gonderen_depo_ref' => (int)$trS['GONDEREN_DEPO_REF'], 'alan_depo_ref' => (int)$trS['ALAN_DEPO_REF'], 'satir_say' => 1, 'neden' => 'DENEME'];
ok('satır sayısı tutmayan iptal yazılmaz', $hata(fn() => $trYaz()->yaz(['satir_say' => 2] + $trI, static function (): void {})) !== null && trim((string)$fbTek("SELECT USER_ACT FROM TRANSFERFISI WHERE REF = $trR")) === SEBO_DUZELTME_USER_ACT);
$h1 = $hata(fn() => $trYaz()->yaz($trI, static function (): void {}));
ok('iptal: satırlar SEBO tetikleyicisiyle kalktı', $h1 === null && trim((string)$fbTek("SELECT USER_ACT FROM TRANSFERFISI WHERE REF = $trR")) === 'İptal' && (int)$fbTek("SELECT COUNT(*) FROM TRANSFERFISIDETAY WHERE BELGE_REF = $trR") === 0, (string)$h1);

echo "\n=== 14. Kasa fişi: tahsil + tediye + iptal (v719) ===\n";
$kfYaz = static fn(): SeboYazici => ajan_yazici('kasa', $fbAyar);
$kfOku = static fn(int $r): array => $fb(["SELECT * FROM KASAHAREKET WHERE REF = $r"])[0] ?? [];
$kfCari = static fn(int $r): array => $fb(["SELECT CARI_REF, BORC, ALACAK FROM CARIHAREKET WHERE BELGE_TIPI = 'KF' AND BELGE_REF = $r"]);
foreach ([['TAHSIL', 'giren', 'cikan', 'ALACAK'], ['TEDIYE', 'cikan', 'giren', 'BORC']] as $i => [$ad, $dolu, $bos, $yon]) {
    $kfS = $fb(["SELECT FIRST 1 * FROM KASAHAREKET WHERE BELGE_TIPI = 'KF' AND USER_ACT <> 'İptal' AND " . ($dolu === 'giren' ? 'GIREN' : 'CIKAN') . ' > 0 ORDER BY REF DESC'])[0];
    $sube = (int)$kfS['SUBE_REF']; $sayacSql = "SELECT DEGER FROM PARAMS WHERE ADI = 'KASA_{$ad}_NO' AND SUBE = $sube"; $no0 = (int)$fbTek($sayacSql);
    $kfY = ['islem' => 'ekle', 'hedef_ref' => -9010 - $i, 'user_name' => $kul, 'user_act' => 'Eklendi', 'fis' => ['tarih' => date('Y-m-d'), 'cari_ref' => (int)$kfS['CARI_REF'], $dolu => '1234.5600', $bos => '0.0000', 'kasa_ref' => (int)$kfS['KASA_REF'],
        'hareket_tipi_ref' => (int)$kfS['HAREKET_TIPI_REF'], 'sube_ref' => $sube, 'aciklama' => 'KOPYA TESTİ ŞĞ', 'aciklama2' => 'EVRAK-1']];
    $say8 = $tabloSay(); $kfR = 0;
    $h1 = $hata(function () use ($kfYaz, $kfY, &$kfR): void { $kfYaz()->yaz($kfY, static function (int $r) use (&$kfR): void { $kfR = $r; }); });
    $kfB = $kfOku($kfR);
    $kfBos = array_keys(array_filter($kfS, static fn($v, string $k): bool => $v !== null && trim((string)$v) !== '' && ($kfB[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
    ok("$ad: gerçek şemada açıldı; numara şubenin sayacından ($no0), sayaç ilerledi", $h1 === null && (int)($kfB['BELGE_NO'] ?? 0) === $no0 && (int)$fbTek($sayacSql) === $no0 + 1, json_encode([$h1, $kfB], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    echo '       programın kendi fişinde dolu, bizde NULL: ' . (implode(', ', $kfBos) ?: 'yok') . "\n";
    $c = $kfCari($kfR);
    ok("$ad: cari hareketini SEBO'nun kendi tetikleyicisi yazdı (tek satır, doğru yön)", count($c) === 1 && (int)$c[0]['CARI_REF'] === (int)$kfS['CARI_REF'] && (float)$c[0][$yon] === 1234.56, json_encode($c));
    $fark = array_diff_assoc($tabloSay(), $say8);
    ok("$ad: yalnız kasa, cari hareket ve GUNCE büyüdü", array_diff(array_keys($fark), ['KASAHAREKET', 'CARIHAREKET', 'GUNCE']) === [], json_encode($fark));
    $kfI = ['islem' => 'iptal', 'hedef_ref' => $kfR, 'belge_no' => (int)($kfB['BELGE_NO'] ?? 0), 'user_name' => $kul, 'cari_ref' => (int)$kfS['CARI_REF'], $dolu => '1234.5600', $bos => '0.0000', 'neden' => 'DENEME'];
    ok("$ad: tutarı tutmayan iptal yazılmaz", $hata(fn() => $kfYaz()->yaz([$dolu => '99.0000'] + $kfI, static function (): void {})) !== null && trim((string)$kfOku($kfR)['USER_ACT']) === 'Eklendi');
    $h1 = $hata(fn() => $kfYaz()->yaz($kfI, static function (): void {}));
    ok("$ad: iptal; cari hareketi SEBO tetikleyicisiyle kalktı, kasa satırı duruyor", $h1 === null && trim((string)$kfOku($kfR)['USER_ACT']) === 'İptal' && $kfCari($kfR) === [], (string)$h1);
}

echo "\n=== 14b. Kasa fişi düzeltme + virman: yeni + düzeltme + iptal ===\n";
$kfS = $fb(["SELECT FIRST 1 * FROM KASAHAREKET WHERE BELGE_TIPI = 'KF' AND USER_ACT <> 'İptal' AND GIREN > 0 ORDER BY REF DESC"])[0];
$sube = (int)$kfS['SUBE_REF']; $yap = static function (array $y) use ($kfYaz, $hata, &$son): ?string { return $hata(function () use ($kfYaz, $y, &$son): void { $kfYaz()->yaz($y, static function (int $r) use (&$son): void { $son = $r; }); }); };
$son = 0; $fis = ['tarih' => date('Y-m-d'), 'cari_ref' => (int)$kfS['CARI_REF'], 'giren' => '100.0000', 'cikan' => '0.0000', 'kasa_ref' => (int)$kfS['KASA_REF'], 'virman_kasa_ref' => 0, 'hareket_tipi_ref' => (int)$kfS['HAREKET_TIPI_REF'], 'sube_ref' => $sube, 'aciklama' => 'DÜZELT DENEMESİ', 'aciklama2' => ''];
$h1 = $yap(['islem' => 'ekle', 'hedef_ref' => -9020, 'user_name' => $kul, 'user_act' => 'Eklendi', 'fis' => $fis]); $r = $son; $no = (int)($kfOku($r)['BELGE_NO'] ?? 0);
$duz = static fn(array $yeni, array $eski, int $ref, int $no): array => ['islem' => 'duzelt', 'hedef_ref' => $ref, 'belge_no' => $no, 'user_name' => $kul, 'fis' => $yeni, 'eski' => ['fis' => $eski, 'satirlar' => []]];
$yeni = ['giren' => '250.0000', 'aciklama' => 'DÜZELDİ'] + $fis;
$h2 = $yap($duz($yeni, $fis, $r, $no)); $b = $kfOku($r); $c = $kfCari($r);
ok('tahsil düzeltme: aynı fiş, aynı numara; cari satırı tek ve yeni tutarla', $h1 === null && $h2 === null && (float)$b['GIREN'] === 250.0 && (int)$b['BELGE_NO'] === $no && count($c) === 1 && (float)$c[0]['ALACAK'] === 250.0, json_encode([$h1, $h2, $b, $c], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

$kasa2 = (int)$fbTek("SELECT FIRST 1 REF FROM KASATANIM WHERE REF <> " . (int)$kfS['KASA_REF'] . " ORDER BY REF");
echo "       ikinci kasa: $kasa2\n";
$esSat = static fn(int $ref): array => $fb(["SELECT KASA_REF, GIREN, CIKAN, ETKISIZ FROM KASAHAREKET WHERE BELGE_REF = $ref AND BELGE_TIPI = 'KV' AND REF <> $ref"]);
$sayacV = "SELECT DEGER FROM PARAMS WHERE ADI = 'KASA_VIRMAN_NO' AND SUBE = $sube"; $vno = $fbTek($sayacV);
$say8 = $tabloSay(); $son = 0;
$v = ['cari_ref' => 0, 'giren' => '0.0000', 'cikan' => '75.5000', 'virman_kasa_ref' => $kasa2, 'hareket_tipi_ref' => 5, 'aciklama' => 'VİRMAN DENEMESİ'] + $fis;
$h1 = $yap(['islem' => 'ekle', 'hedef_ref' => -9021, 'user_name' => $kul, 'user_act' => 'Eklendi', 'fis' => $v]); $vr = $son; $b = $vr ? $kfOku($vr) : []; $e = $vr ? $esSat($vr) : [];
ok("virman: KV açıldı, numara virman sayacından ($vno), karşı satırı SEBO yazdı", $h1 === null && ($b['BELGE_TIPI'] ?? '') === 'KV' && (int)$b['BELGE_NO'] === (int)$vno && count($e) === 1 && (int)$e[0]['KASA_REF'] === $kasa2 && (float)$e[0]['GIREN'] === 75.5 && $b['CARI_REF'] === null, json_encode([$h1, $b, $e], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
$v2 = ['cikan' => '90.0000'] + $v;
$h2 = $yap($duz($v2, $v, $vr, (int)($b['BELGE_NO'] ?? 0))); $b2 = $vr ? $kfOku($vr) : []; $e = $vr ? $esSat($vr) : [];
ok('virman düzeltme: aynı fiş, karşı satır yine tek ve yeni tutarla', $h2 === null && (float)($b2['CIKAN'] ?? 0) === 90.0 && count($e) === 1 && (float)$e[0]['GIREN'] === 90.0, json_encode([$h2, $b2, $e], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
$h3 = $yap(['islem' => 'iptal', 'hedef_ref' => $vr, 'belge_no' => (int)($b['BELGE_NO'] ?? 0), 'user_name' => $kul, 'cari_ref' => 0, 'giren' => '0.0000', 'cikan' => '90.0000', 'virman_kasa_ref' => $kasa2, 'neden' => 'DENEME']);
ok('virman iptal: fiş İptal, karşı satır SEBO tetikleyicisiyle kalktı', $h3 === null && trim((string)$kfOku($vr)['USER_ACT']) === 'İptal' && $esSat($vr) === [], json_encode([$h3, $esSat($vr)], JSON_UNESCAPED_UNICODE));
ok('virman: yalnız kasa ve GUNCE büyüdü', array_diff(array_keys(array_diff_assoc($tabloSay(), $say8)), ['KASAHAREKET', 'GUNCE']) === [], json_encode(array_diff_assoc($tabloSay(), $say8)));

echo "\n=== 15. Dövizli cari fişi: tahsil + tediye + iptal ===\n";
$cfY = static fn(string $m): SeboYazici => ajan_yazici($m, $fbAyar);
$dcOku = static fn(int $r): array => $fb(["SELECT * FROM DOVIZLIFISHAREKET WHERE REF = $r"])[0] ?? [];
$chCari = static fn(string $t, int $r): array => $fb(["SELECT CARI_REF, BORC, ALACAK FROM CARIHAREKET WHERE BELGE_TIPI = '$t' AND BELGE_REF = $r ORDER BY ALACAK DESC"]);
$yazRef = static function (string $m, array $y) use ($cfY, $hata): array { $r = 0; $h = $hata(function () use ($cfY, $m, $y, &$r): void { $cfY($m)->yaz($y, static function (int $x) use (&$r): void { $r = $x; }); }); return [$h, $r]; };
$dcS = $fb(["SELECT FIRST 1 H.*, C.DOVIZ_REF AS KART_DOV FROM DOVIZLIFISHAREKET H JOIN CARIKART C ON C.REF = H.CARI_REF WHERE H.USER_ACT <> 'İptal' AND H.DOV_REF = C.DOVIZ_REF ORDER BY H.REF DESC"])[0];
$sube = (int)$dcS['SUBE_REF']; $sayacSql = "SELECT DEGER FROM PARAMS WHERE ADI = 'DOVIZLI_FIS_NO' AND SUBE = $sube";
foreach ([['TAHSIL', 'dov_giren', 'dov_cikan', 'ALACAK'], ['TEDIYE', 'dov_cikan', 'dov_giren', 'BORC']] as $i => [$ad, $dolu, $bos, $yon]) {
    $no0 = (int)$fbTek($sayacSql);
    $y = ['islem' => 'ekle', 'hedef_ref' => -9110 - $i, 'user_name' => $kul, 'user_act' => 'Eklendi', 'fis' => ['tarih' => date('Y-m-d'), 'cari_ref' => (int)$dcS['CARI_REF'], 'dov_ref' => (int)$dcS['DOV_REF'], 'tanim_ref' => (int)$dcS['TANIM_REF'], 'sube_ref' => $sube,
        $dolu => '321.4500', $bos => '0.0000', 'aciklama' => 'KOPYA TESTİ ŞĞ', 'aciklama2' => 'EVRAK-1']];
    $say9 = $tabloSay(); [$h1, $dcR] = $yazRef('dovizli', $y);
    $b = $dcOku($dcR);
    $bosK = array_keys(array_filter($dcS, static fn($v, string $k): bool => $k !== 'KART_DOV' && $v !== null && trim((string)$v) !== '' && ($b[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
    ok("$ad: gerçek şemada açıldı; numara sayaçtan ($no0)", $h1 === null && (int)($b['BELGE_NO'] ?? 0) === $no0 && (int)$fbTek($sayacSql) === $no0 + 1, json_encode([$h1, $b], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    echo '       programın kendi fişinde dolu, bizde NULL: ' . (implode(', ', $bosK) ?: 'yok') . "\n";
    $c = $chCari('DC', $dcR);
    ok("$ad: cari hareketini SEBO tetikleyicisi yazdı", count($c) === 1 && (float)$c[0][$yon] === 321.45, json_encode($c));
    $fark = array_diff_assoc($tabloSay(), $say9);
    ok("$ad: yalnız fiş, cari hareket ve GUNCE büyüdü", array_diff(array_keys($fark), ['DOVIZLIFISHAREKET', 'CARIHAREKET', 'GUNCE']) === [], json_encode($fark));
    $ip = ['islem' => 'iptal', 'hedef_ref' => $dcR, 'belge_no' => (int)($b['BELGE_NO'] ?? 0), 'user_name' => $kul, 'cari_ref' => (int)$dcS['CARI_REF'], 'dov_ref' => (int)$dcS['DOV_REF'], $dolu => '321.4500', $bos => '0.0000', 'neden' => 'DENEME'];
    [$h1] = $yazRef('dovizli', $ip);
    ok("$ad: iptal; cari hareketi kalktı", $h1 === null && trim((string)$dcOku($dcR)['USER_ACT']) === 'İptal' && $chCari('DC', $dcR) === [], (string)$h1);
}

echo "\n=== 16. Cari dekontu: virman (iki satır) + iptal ===\n";
$cdS = $fb(["SELECT FIRST 1 * FROM CARIDEKONT WHERE USER_ACT <> 'İptal' ORDER BY REF DESC"])[0];
$cdD = $fb(['SELECT CARI_REF FROM CARIDEKONTDETAY WHERE BELGE_REF = ' . (int)$cdS['REF'] . ' ORDER BY SATIR_NO']);
$dov = (int)$fbTek('SELECT DOVIZ_REF FROM CARIKART WHERE REF = ' . (int)$cdD[0]['CARI_REF']);
$sube = (int)$cdS['SUBE_REF']; $sayacSql = "SELECT DEGER FROM PARAMS WHERE ADI = 'CARI_FIS_NO' AND SUBE = $sube"; $no0 = (int)$fbTek($sayacSql);
$sat = static fn(int $no, int $cari, bool $borc): array => ['satir_no' => $no, 'cari_ref' => $cari, 'borc' => $borc ? '75.25' : '0.00', 'alacak' => $borc ? '0.00' : '75.25', 'aciklama' => 'KOPYA ŞĞ', 'evrak_no' => 'EV-1'];
$y = ['islem' => 'ekle', 'hedef_ref' => -9120, 'user_name' => $kul, 'user_act' => 'Eklendi', 'fis' => ['tarih' => date('Y-m-d'), 'dov_ref' => $dov, 'sube_ref' => $sube, 'borc' => '75.25', 'alacak' => '75.25', 'aciklama' => 'KOPYA TESTİ ŞĞ'],
    'satirlar' => [$sat(1, (int)$cdD[0]['CARI_REF'], false), $sat(2, (int)$cdD[1]['CARI_REF'], true)]];
$say9 = $tabloSay(); [$h1, $cdR] = $yazRef('dekont', $y);
$b = $fb(["SELECT * FROM CARIDEKONT WHERE REF = $cdR"])[0] ?? [];
$bosK = array_keys(array_filter($cdS, static fn($v, string $k): bool => $v !== null && trim((string)$v) !== '' && ($b[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
ok("virman: gerçek şemada açıldı; numara sayaçtan ($no0)", $h1 === null && (int)($b['BELGE_NO'] ?? 0) === $no0 && (int)$fbTek($sayacSql) === $no0 + 1, json_encode([$h1, $b], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
echo '       programın kendi fişinde dolu, bizde NULL: ' . (implode(', ', $bosK) ?: 'yok') . "\n";
$c = $chCari('CD', $cdR);
ok('virman: iki cari hareketi SEBO tetikleyicisiyle', count($c) === 2 && (float)$c[0]['ALACAK'] === 75.25 && (float)$c[1]['BORC'] === 75.25, json_encode($c));
$fark = array_diff_assoc($tabloSay(), $say9);
ok('virman: yalnız dekont, satır, cari hareket ve GUNCE büyüdü', array_diff(array_keys($fark), ['CARIDEKONT', 'CARIDEKONTDETAY', 'CARIHAREKET', 'GUNCE']) === [], json_encode($fark));
[$h1] = $yazRef('dekont', ['islem' => 'iptal', 'hedef_ref' => $cdR, 'belge_no' => (int)($b['BELGE_NO'] ?? 0), 'user_name' => $kul, 'borc' => '75.25', 'alacak' => '75.25', 'satir_say' => 2, 'neden' => 'DENEME']);
ok('virman: iptal; satırlar ve cari hareketleri SEBO tetikleyicisiyle kalktı', $h1 === null && trim((string)$fb(["SELECT USER_ACT FROM CARIDEKONT WHERE REF = $cdR"])[0]['USER_ACT']) === 'İptal' && $chCari('CD', $cdR) === [] && $fb(["SELECT REF FROM CARIDEKONTDETAY WHERE BELGE_REF = $cdR"]) === [], (string)$h1);

echo "\n=== 17. Çek dekontu: yeni (alınan) + ciro + yeni (verilen) + iptal ===\n";
$ckS = $fb(["SELECT FIRST 1 * FROM CEKDEKONT WHERE USER_ACT <> 'İptal' AND CIKAN > 0 ORDER BY REF DESC"])[0];
$cariler = array_column($fb(['SELECT FIRST 2 REF FROM CARIKART WHERE DOVIZ_REF = 1 ORDER BY REF DESC']), 'REF');
$sube = (int)$ckS['SUBE_REF']; $sayacSql = "SELECT DEGER FROM PARAMS WHERE ADI = 'CEK_FIS_NO' AND SUBE = $sube"; $no0 = (int)$fbTek($sayacSql);
$ekle = static fn(int $hedef, bool $alinan): array => ['islem' => 'ekle', 'hedef_ref' => $hedef, 'user_name' => $kul, 'user_act' => 'Eklendi', 'fis' => ['tarih' => date('Y-m-d'), 'cari_ref' => (int)$cariler[0], 'sube_ref' => $sube,
    'giren' => $alinan ? '1234.5000' : '0.0000', 'cikan' => $alinan ? '0.0000' : '1234.5000', 'vade' => date('Y-m-d', time() + 86400 * 30), 'evrak_no' => 'KOPYA-1', 'aciklama' => 'KOPYA TESTİ ŞĞ']];
$say9 = $tabloSay(); [$h1, $ckR] = $yazRef('cek', $ekle(-9130, true));
$b = $fb(["SELECT * FROM CEKDEKONT WHERE REF = $ckR"])[0] ?? [];
$bosK = array_keys(array_filter($ckS, static fn($v, string $k): bool => $v !== null && trim((string)$v) !== '' && ($b[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
ok("alınan çek: gerçek şemada açıldı; numara sayaçtan ($no0)", $h1 === null && (int)($b['BELGE_NO'] ?? 0) === $no0 && (int)$fbTek($sayacSql) === $no0 + 1, json_encode([$h1, $b], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
echo '       programın kendi fişinde dolu, bizde NULL: ' . (implode(', ', $bosK) ?: 'yok') . "\n";
$c = $chCari('CK', $ckR);
ok('alınan çek: ilk hareket + cari alacağı SEBO tetikleyicisiyle', count($c) === 1 && (float)$c[0]['ALACAK'] === 1234.5 && count($fb(["SELECT REF FROM CEKDEKONTDETAY WHERE BELGE_REF = $ckR"])) === 1, json_encode($c));
[$h1] = $yazRef('cek', ['islem' => 'ciro', 'hedef_ref' => $ckR, 'belge_no' => $no0, 'user_name' => $kul, 'user_act' => 'Eklendi', 'giren' => '1234.5000', 'cari_ref' => (int)$cariler[1], 'tarih' => date('Y-m-d'), 'sube_ref' => $sube]);
$c = $chCari('CK', $ckR);
ok('ciro: ikinci hareket + ciro edilen cariye borç', $h1 === null && count($c) === 2 && (float)$c[1]['BORC'] === 1234.5, (string)$h1 . json_encode($c));
[$h1] = $yazRef('cek', ['islem' => 'iptal', 'hedef_ref' => $ckR, 'belge_no' => $no0, 'user_name' => $kul, 'cari_ref' => (int)$cariler[0], 'giren' => '1234.5000', 'cikan' => '0.0000', 'neden' => 'DENEME']);
ok('cirolu çek iptal edilemez, hiçbir şey değişmez', $h1 !== null && count($chCari('CK', $ckR)) === 2, (string)$h1);
[$h1, $vR] = $yazRef('cek', $ekle(-9131, false));
$c = $chCari('CK', $vR);
ok('verilen çek: cari borcu yazıldı', $h1 === null && count($c) === 1 && (float)$c[0]['BORC'] === 1234.5, (string)$h1 . json_encode($c));
$vn = (int)$fbTek("SELECT BELGE_NO FROM CEKDEKONT WHERE REF = $vR");
[$h1] = $yazRef('cek', ['islem' => 'iptal', 'hedef_ref' => $vR, 'belge_no' => $vn, 'user_name' => $kul, 'cari_ref' => (int)$cariler[0], 'giren' => '0.0000', 'cikan' => '1234.5000', 'neden' => 'DENEME']);
ok('verilen çek: iptal; hareket ve cari satırı kalktı', $h1 === null && trim((string)$fb(["SELECT USER_ACT FROM CEKDEKONT WHERE REF = $vR"])[0]['USER_ACT']) === 'İptal' && $chCari('CD', $vR) === [] && $chCari('CK', $vR) === [] && $fb(["SELECT REF FROM CEKDEKONTDETAY WHERE BELGE_REF = $vR"]) === [], (string)$h1);
$fark = array_diff_assoc($tabloSay(), $say9);
ok('çek: yalnız çek, hareket, cari hareket ve GUNCE büyüdü', array_diff(array_keys($fark), ['CEKDEKONT', 'CEKDEKONTDETAY', 'CARIHAREKET', 'GUNCE']) === [], json_encode($fark));

echo "\n=== 18. İhracat faturası: yeni (programın son faturasının yüklemesi boşaltılıp yeniden) + iptal ===\n";
$fbQ = static fn(string $q): array => $fb([$q]);
$fatura = static function (array $y) use ($fbAyar): array {
    $yz = new SeboFaturaYazici($fbAyar); $ref = 0;
    try { $s = $yz->yaz($y, static function (int $r) use (&$ref): void { $ref = $r; }); return [null, $s['ref']]; }
    catch (Throwable $e) { return [$e->getMessage(), $ref]; } finally { $yz->kapat(); }
};
$o = $fbQ("SELECT FIRST 1 F.* FROM IHRACATFATURASI F WHERE F.USER_ACT <> 'İptal' AND (SELECT COUNT(DISTINCT D.YUKLEME_REF) FROM IHRACATFATURADETAY D WHERE D.BELGE_REF = F.REF) = 1 ORDER BY F.REF DESC")[0];
$od = $fbQ("SELECT * FROM IHRACATFATURADETAY WHERE BELGE_REF = {$o['REF']} ORDER BY REF");
$om = $fbQ("SELECT * FROM IHRACATFATURAMALIYET WHERE BELGE_REF = {$o['REF']} ORDER BY REF");
$yr = (int)$od[0]['YUKLEME_REF'];
$yy = ['islem' => 'ekle', 'user_name' => $kul, 'user_act' => 'Eklendi', 'fis' => ['tarih' => substr((string)$o['TARIH'], 0, 10), 'cari_ref' => (int)$o['CARI_REF'], 'sube_ref' => (int)$o['SUBE_REF'], 'yukleme_ref' => $yr,
    'dov_ref' => (int)$o['DOV_REF'], 'dov_kuru' => $o['DOV_KURU'], 'kdv_orani' => (int)$o['KDV_ORANI'], 'aciklama' => 'KOPYA TESTİ ŞĞ'],
    'satirlar' => array_map(static fn(array $d): array => ['stok_ref' => (int)$d['STOK_REF'], 'ambalaj_ref' => (int)$d['AMBALAJ_REF'], 'palet' => $d['PALET'], 'adet' => $d['ADET'], 'darali' => $d['DARALI'], 'dara' => $d['DARA'], 'safi' => $d['SAFI'], 'fire' => $d['FIRE'], 'net' => $d['NET'], 'fiyat' => $d['FIYAT'], 'tutar' => $d['TUTAR'], 'maliyet_fiyat' => $d['MALIYET_FIYAT'], 'palet_refleri' => trim((string)$d['PALET_REFLERI'])], $od),
    'maliyet' => array_map(static fn(array $m): array => ['grubu' => trim((string)$m['GRUBU']), 'tanim_ref' => (int)$m['TANIM_REF'], 'stok_ref' => (int)$m['STOK_REF'], 'urun_ref' => (int)$m['URUN_REF'], 'miktar' => $m['MIKTAR'], 'fiyat' => $m['FIYAT'], 'tutar' => $m['TUTAR'], 'hesaplanan_fiyat' => $m['HESAPLANAN_FIYAT']], $om)];
[$h] = $fatura($yy);
ok('faturası kesilmiş yüklemeye ikinci fatura yazılmaz', $h !== null && str_contains($h, 'zaten kesilmiş'), (string)$h);
[$h] = $fatura(['islem' => 'iptal', 'hedef_ref' => (int)$o['REF'], 'user_name' => $kul, 'cari_ref' => (int)$o['CARI_REF'], 'tutar' => $o['TUTAR']]);
ok('iptal: programın faturası iptal; satır, maliyet, cari satırı kalktı; yükleme boşa çıktı', $h === null && $chCari('İF', (int)$o['REF']) === []
    && $fbQ("SELECT REF FROM IHRACATFATURADETAY WHERE BELGE_REF = {$o['REF']}") === [] && (int)($fbQ("SELECT FTR_REF FROM IHRACATYUKLEME WHERE REF = $yr")[0]['FTR_REF'] ?? 0) === 0, (string)$h);
$say10 = $tabloSay(); $no1 = (int)$fbTek("SELECT DEGER FROM PARAMS WHERE ADI = 'IHRACAT_FATURA_NO' AND SUBE = " . (int)$o['SUBE_REF']);
[$h, $fr] = $fatura($yy);
$b = $fbQ("SELECT * FROM IHRACATFATURASI WHERE REF = $fr")[0] ?? [];
ok("yeni fatura: numara sayaçtan ($no1), yüklemeye bağlandı", $h === null && (int)($b['BELGE_NO'] ?? 0) === $no1 && (int)$fbTek("SELECT FTR_REF FROM IHRACATYUKLEME WHERE REF = $yr") === $fr, (string)$h);
$farkli = [];
foreach (['CARI_REF', 'PALET', 'ADET', 'DARALI', 'DARA', 'SAFI', 'FIRE', 'NET', 'TUTAR', 'MALIYET_TUTAR', 'KDV_ORANI', 'KDV_TUTARI', 'NET_TUTAR'] as $k) if (abs((float)($b[$k] ?? -1) - (float)$o[$k]) >= 0.01) $farkli[] = "$k: " . ($b[$k] ?? 'yok') . " ≠ {$o[$k]}";
ok('başlık toplamları programın faturasıyla aynı', $farkli === [], implode(' · ', $farkli));
$bosK = array_keys(array_filter($o, static fn($v, string $k): bool => $v !== null && trim((string)$v) !== '' && ($b[$k] ?? null) === null, ARRAY_FILTER_USE_BOTH));
echo '       programın faturasında dolu, bizde NULL: ' . (implode(', ', $bosK) ?: 'yok') . "\n";
$c = $chCari('İF', $fr);
ok('cari satırını SEBO tetikleyicisi yazdı', count($c) === 1 && abs((float)$c[0]['BORC'] - ((int)$o['DOV_REF'] === 1 && (int)$o['KDV_ORANI'] > 0 ? (float)$o['TUTAR'] + (float)$o['KDV_TUTARI'] : (float)$o['TUTAR'])) < 0.01, json_encode($c));
$fark = array_diff_assoc($tabloSay(), $say10);
ok('fatura: yalnız fatura tabloları, cari hareket ve GUNCE büyüdü', array_diff(array_keys($fark), ['IHRACATFATURASI', 'IHRACATFATURADETAY', 'IHRACATFATURAMALIYET', 'CARIHAREKET', 'GUNCE']) === [], json_encode($fark));

$dsat = $fbQ("SELECT * FROM IHRACATFATURADETAY WHERE BELGE_REF = $fr ORDER BY REF");
$dmal = $fbQ("SELECT * FROM IHRACATFATURAMALIYET WHERE BELGE_REF = $fr ORDER BY REF");
$h0 = $fbQ("SELECT * FROM IHRACATFATURASI WHERE REF = $fr")[0];
$seboHal = static function () use (&$fr, $fb): array {
    $k = static fn(array $r): array => array_change_key_case($r);
    $h = $k($fb(["SELECT TARIH, DOV_KURU, ACIKLAMA FROM IHRACATFATURASI WHERE REF = $fr"])[0]);
    return ['fis' => ['tarih' => substr((string)$h['tarih'], 0, 10), 'dov_kuru' => $h['dov_kuru'] ?? 0, 'aciklama' => trim((string)$h['aciklama'])],
        'satirlar' => array_map($k, $fb(["SELECT STOK_REF, AMBALAJ_REF, FIRE, NET, FIYAT, TUTAR, MALIYET_FIYAT FROM IHRACATFATURADETAY WHERE BELGE_REF = $fr"])),
        'maliyet' => array_map(static fn(array $r): array => ['grubu' => trim((string)$r['GRUBU'])] + $k($r), $fb(["SELECT GRUBU, TANIM_REF, STOK_REF, URUN_REF, MIKTAR, FIYAT, TUTAR FROM IHRACATFATURAMALIYET WHERE BELGE_REF = $fr"]))];
};
$dy = ['islem' => 'duzelt', 'hedef_ref' => $fr, 'user_name' => $kul, 'user_act' => 'Degişti', 'cari_ref' => (int)$h0['CARI_REF'], 'eski' => $seboHal(),
    'fis' => ['tarih' => substr((string)$h0['TARIH'], 0, 10), 'dov_kuru' => $h0['DOV_KURU'], 'aciklama' => 'DÜZELTİLDİ'],
    'satirlar' => array_map(static fn(array $d): array => ['stok_ref' => (int)$d['STOK_REF'], 'ambalaj_ref' => (int)$d['AMBALAJ_REF'], 'fire' => $d['FIRE'], 'net' => $d['NET'], 'fiyat' => number_format((float)$d['FIYAT'] + 1, 4, '.', ''), 'tutar' => number_format(((float)$d['FIYAT'] + 1) * (float)$d['NET'], 4, '.', ''), 'maliyet_fiyat' => $d['MALIYET_FIYAT']], $dsat),
    'maliyet' => array_map(static fn(array $m): array => ['grubu' => trim((string)$m['GRUBU']), 'tanim_ref' => (int)$m['TANIM_REF'], 'stok_ref' => (int)$m['STOK_REF'], 'urun_ref' => (int)$m['URUN_REF'], 'miktar' => $m['MIKTAR'], 'fiyat' => $m['FIYAT'], 'tutar' => $m['TUTAR']], $dmal)];
$once = $tabloSay();
[$h] = $fatura($dy);
$h1 = $fbQ("SELECT * FROM IHRACATFATURASI WHERE REF = $fr")[0];
ok('düzeltme: tutar ve açıklama değişti, USER_ACT Degişti, satır REF\'leri aynı', $h === null && abs((float)$h1['TUTAR'] - array_sum(array_column($dy['satirlar'], 'tutar'))) < 0.01 && trim((string)$h1['USER_ACT']) === 'Degişti'
    && array_column($fbQ("SELECT REF FROM IHRACATFATURADETAY WHERE BELGE_REF = $fr ORDER BY REF"), 'REF') === array_column($dsat, 'REF'), (string)$h);
$c = $chCari('İF', $fr);
ok('düzeltme: cari satırı yeni tutarla tek satır', count($c) === 1 && (float)$c[0]['BORC'] >= (float)$h1['TUTAR'] - 0.01, json_encode($c));
ok('düzeltme: satır sayıları değişmedi (GUNCE dışında)', array_diff(array_keys(array_diff_assoc($tabloSay(), $once)), ['GUNCE']) === [], json_encode(array_diff_assoc($tabloSay(), $once)));
[$h] = $fatura($dy);
ok('düzeltme: SEBO\'da değişmiş faturaya eski değerle yazılmaz', $h !== null && str_contains($h, 'değişti'), (string)$h);

echo "\n=== 19. Alış ve satış faturası: yeni + düzeltme + iptal ===\n";
foreach ([['alis_fatura', 'ALISFATURASI', 'ALISFATURADETAY', 'ALIS_FATURASI_NO', 'AF', 'ALACAK'], ['satis_fatura', 'SATISFATURASI', 'SATISFATURADETAY', 'SATIS_FATURASI_NO', 'SF', 'BORC']] as [$mod, $tb, $dt, $prm, $bt, $yon]) {
    $yz = static fn(): SeboYazici => ajan_yazici($mod, $fbAyar);
    $y = ['islem' => 'ekle', 'hedef_ref' => -9100, 'user_name' => $kul, 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube', 'fis' => $sgF, 'satirlar' => [$sgSat]];
    $say = $tabloSay(); $r = 0;
    $h = $hata(function () use ($yz, $y, &$r): void { $yz()->yaz($y, static function (int $x) use (&$r): void { $r = $x; }); });
    $b = $fb(["SELECT * FROM $tb WHERE REF = $r"])[0] ?? [];
    $cari = static fn(): array => array_map('floatval', array_column($fb(["SELECT $yon FROM CARIHAREKET WHERE BELGE_TIPI = '$bt' AND BELGE_REF = $r"]), $yon));
    ok("$mod açıldı; numara sayaçtan, sayaç ilerledi, kağıt fatura", $h === null && $r > 0 && (int)$b['FATURA_TIPI'] === 1 && (int)$fbTek("SELECT DEGER FROM PARAMS WHERE ADI = '$prm' AND SUBE = " . (int)$sgF['sube_ref']) === (int)$b['BELGE_NO'] + 1, (string)$h);
    ok("$mod cari satırını SEBO yazdı (1010)", $cari() === [1010.0], json_encode($cari()));
    $fark = array_diff_assoc($tabloSay(), $say);
    ok("$mod yalnız fatura, satır, cari, GUNCE büyüdü", array_diff(array_keys($fark), [$tb, $dt, 'CARIHAREKET', 'GUNCE']) === [], json_encode($fark));
    $t = ['islem' => 'duzelt', 'hedef_ref' => $r, 'belge_no' => (int)$b['BELGE_NO'], 'user_name' => $kul, 'eski' => ['fis' => $sgF, 'satirlar' => [$sgSat]], 'degisen' => []];
    $det = static fn(): array => $fb(["SELECT REF FROM $dt WHERE BELGE_REF = $r ORDER BY SATIR_NO"]);
    $d1 = $det();
    $h = $hata(fn() => $yz()->yaz(['fis' => $sgF2, 'satirlar' => [$sgSat, $sgSat2]] + $t, static function (): void {}));
    ok("$mod düzeltme: satır eklendi, ilk satır yerinde, cari 2020 tek satır", $h === null && count($det()) === 2 && $det()[0] === $d1[0] && $cari() === [2020.0], (string)$h);
    ok("$mod eski hâli tutmayan düzeltme yazılmaz", str_contains((string)$hata(fn() => $yz()->yaz(['fis' => $sgF, 'satirlar' => [$sgSat]] + $t, static function (): void {})), 'değişti'));
    $i = ['islem' => 'iptal', 'hedef_ref' => $r, 'belge_no' => (int)$b['BELGE_NO'], 'user_name' => $kul, 'cari_ref' => (int)$sgF['cari_ref'], 'fatura_toplami' => '2020.0000', 'satir_say' => 2, 'neden' => 'DENEME'];
    $h = $hata(fn() => $yz()->yaz($i, static function (): void {}));
    ok("$mod iptal: satır ve cari kalktı", $h === null && $det() === [] && $cari() === [], (string)$h);
}

ok('kaynak dosya DEĞİŞMEDİ (hash aynı)', hash_file('sha256', $kaynakFdb) === $kaynakOz);
$oku = null; $ajan = null;

siparis_test_bitir();
