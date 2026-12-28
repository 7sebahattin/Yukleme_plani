<?php
// =========================================================
// scripts/sebo_yukleme_gonderim_smoke.php — SEBO araç yükleme gönderimi (yerel taslak → kontrollü IHRACATYUKLEME yazımı) testi
//   1 şema + ayar (yukleme_acik VARSAYILAN KAPALI, palet anahtarından ayrı, hedef veritabanı zorunlu) · 2 ortak yük doğrulaması
//   (SEBO dara kuralı .5 yukarı, toplamlar, sınırlar, karşılaştırma + palet YUKLEME_REF bağı) · 3 taslak (BÜYÜK HARF, plaka boşluksuz,
//   ekle/düzelt/sil, audit'te şoför adı yok) · 4 hazırlık (eşleme varsayımı YOK; palet fişi aynada yok / iptal / yüklemede / başka
//   taslakta / karışık ürün → gönderilemez) · 5 gönder + kuyruk + köprü ucu (modül bildirmeyen eski ajana yükleme işi VERİLMEZ)
//   · 6 yetki kapıları (yönetici açık · ilgisiz rol kapalı · palet "gönder" anahtarı yüklemeyi AÇMAZ · yalnız yeni anahtar açar)
//   · 7 ajan uçtan uca GERÇEK (sentetik) Firebird'e yazma (SEBO tetikleyicisi palet fişlerini işaretler; yarışta hiçbir şey yazılmaz;
//   pdo_firebird + isql-fb yoksa yalnız bu bölüm ATLANIR) · 8 statik değişmezler.
// SEBO'ya BAĞLANMAZ: 7. bölüm geçici klasörde SIFIRDAN kurulan sentetik veritabanını (gerçek SEBO şemasının/tetikleyicilerinin aynası) kullanır.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
cari_t_sema_kur($db);
$db->exec("CREATE TABLE stok_tanimlar (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");

$sql = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st; })();
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$hata = static function (callable $f): ?string { try { $f(); return null; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } };
const YK = SEBO_GONDERIM_MODUL_YUKLEME;

echo "=== 1. Şema + ayar ===\n";
ok('kurulum öncesi yükleme gönderim tabloları yok', !sebo_yukleme_gonderim_hazir($db));
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$r = sebo_kopru_migrate($db);
ok('migrate: sebo_yukleme_gonderimleri + sebo_yukleme_gonderim_paletleri', count(array_intersect(array_column($r, 'tablo'), ['sebo_yukleme_gonderimleri', 'sebo_yukleme_gonderim_paletleri'])) === 2, json_encode(array_column($r, 'tablo')));
ok('sebo_yukleme_gonderim_hazir true; DDL: ALTER / FOREIGN KEY / DROP / INSERT yok', sebo_yukleme_gonderim_hazir($db)
    && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP|INSERT)\b/i', implode("\n", sebo_yukleme_gonderim_tablolar())));
ok('ayar: yukleme_acik VARSAYILAN KAPALI', sebo_gonderim_ayar($db)['yukleme_acik'] === '0' && sebo_gonderim_ayar_varsayilan()['yukleme_acik'] === '0');
ok('yükleme gönderimini açmak için de hedef veritabanı zorunlu', $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['yukleme_acik' => '1'], 1)) !== null && sebo_gonderim_ayar($db)['yukleme_acik'] === '0');
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'ASYAFRESH_TEST.FDB', 'yukleme_acik' => '1'], 1);
$a = sebo_gonderim_ayar($db);
ok('anahtarlar bağımsız: yükleme açık, palet fişi KAPALI kalır', $a['yukleme_acik'] === '1' && $a['acik'] === '0' && !sebo_gonderim_acik($db));
ok('açık modüller: yalnız araç yükleme', sebo_gonderim_acik_moduller($a) === [YK]);
sebo_gonderim_ayar_kaydet($db, ['yukleme_acik' => '0'], 1);
ok('türler: depo eşleme türü (SEBO DEPOLAR) var; ajan depo kartlarını okur', isset(sebo_kart_turleri()['depo']) && in_array('depo', SEBO_AJAN_TURLER, true));

echo "\n=== 2. Ortak yük doğrulaması (site + ajan aynı kural) ===\n";
ok('dara = yuvarla(adet × ambalaj darası + palet darası), .5 YUKARI, kayan nokta yok', sebo_yukleme_dara(150, '0.45', '18') === 86 && sebo_yukleme_dara(144, '0.35', '18') === 68
    && sebo_yukleme_dara(1, '0.4999', '0') === 0 && sebo_yukleme_dara(1, '0.5', '0') === 1 && sebo_yukleme_dara(3, '0.1', '0') === 0 && sebo_yukleme_dara(5, '0.1', '0') === 1);
$yukOrnek = ['baslik' => ['tarih' => '2026-12-13', 'parti_no' => 'P-ŞĞİ', 'cari_ref' => 102, 'nakliyatci_ref' => '', 'plaka' => '07ABC123', 'dorse' => '', 'sofor' => 'ŞOFÖR',
    'aciklama' => '', 'aciklama2' => '', 'depo_ref' => 1, 'sube_ref' => 1, 'user_name' => 'SEBOKUL1', 'user_act' => 'Eklendi'],
    'detay' => [['paletfisi_ref' => 12101, 'stok_ref' => 17, 'ambalaj_ref' => 6, 'palet_ref' => 13, 'adet' => 150, 'darali' => '900', 'plt_dara' => '18', 'amb_dara' => '0.45'],
                ['paletfisi_ref' => 12102, 'stok_ref' => 17, 'ambalaj_ref' => 6, 'palet_ref' => 13, 'adet' => '144', 'darali' => 800, 'plt_dara' => '18.0000', 'amb_dara' => 0.35]],
    'belge_kapsam' => 'sube'];
$n = sebo_yukleme_yuk_dogrula($yukOrnek);
ok('geçerli yük: satır dara/safi + SATIR_NO + başlık toplamları hesaplanır, nakliyatçı boş = 0, daralar 4 haneli metin',
    $n['detay'][0]['dara'] === 86 && $n['detay'][0]['safi'] === 814 && $n['detay'][1]['dara'] === 68 && $n['detay'][1]['satir_no'] === 2 && $n['detay'][1]['amb_dara'] === '0.3500'
    && $n['toplam'] === ['palet' => 2, 'adet' => 294, 'darali' => 1700, 'dara' => 154, 'safi' => 1546] && $n['baslik']['nakliyatci_ref'] === 0, json_encode($n));
$bozuk = static function (callable $f) use ($yukOrnek): bool { $y = $yukOrnek; $f($y); try { sebo_yukleme_yuk_dogrula($y); return false; } catch (InvalidArgumentException) { return true; } };
ok('reddedilir: PARTI_NO > 15 · plaka boş · aynı palet fişi iki kez · daralı küsuratlı · yanlış dara · yanlış safi · satır yok · 3 ondalıklı değil 5 ondalıklı dara · izinsiz USER_ACT · REF 0 · depo yok',
    $bozuk(fn(&$y) => $y['baslik']['parti_no'] = str_repeat('A', 16)) && $bozuk(fn(&$y) => $y['baslik']['plaka'] = '')
    && $bozuk(fn(&$y) => $y['detay'][1]['paletfisi_ref'] = 12101) && $bozuk(fn(&$y) => $y['detay'][0]['darali'] = '900.5')
    && $bozuk(fn(&$y) => $y['detay'][0]['dara'] = 85) && $bozuk(fn(&$y) => $y['detay'][0]['safi'] = 815) && $bozuk(fn(&$y) => $y['detay'] = [])
    && $bozuk(fn(&$y) => $y['detay'][0]['amb_dara'] = '0.45001') && $bozuk(fn(&$y) => $y['baslik']['user_act'] = 'SİL')
    && $bozuk(fn(&$y) => $y['detay'][0]['stok_ref'] = 0) && $bozuk(fn(&$y) => $y['baslik']['depo_ref'] = null));
ok('yük dara/safi taşırsa hesaplananla AYNI olmalı (aynıysa geçer)', sebo_yukleme_yuk_dogrula(array_replace_recursive($yukOrnek, ['detay' => [['dara' => 86, 'safi' => 814]]]))['detay'][0]['safi'] === 814);
$sb = ['REF' => 749, 'TARIH' => '2026-12-13 00:00:00', 'BELGE_NO' => 511, 'PARTI_NO' => 'P-ŞĞİ          ', 'CARI_REF' => 102, 'PALET' => 2, 'ADET' => 294, 'DARALI' => 1700, 'DARA' => 154,
    'SAFI' => 1546, 'NAKLIYATCI_REF' => 0, 'PLAKA' => '07ABC123', 'DORSE' => null, 'SOFOR' => 'ŞOFÖR', 'ACIKLAMA' => null, 'ACIKLAMA2' => '', 'DEPO_REF' => 1, 'SUBE_REF' => 1, 'USER_NAME' => 'SEBOKUL1  '];
$sd = [['REF' => 2, 'SATIR_NO' => 2, 'PALETFISI_REF' => 12102, 'STOK_REF' => 17, 'AMBALAJ_REF' => 6, 'PALET_REF' => 13, 'ADET' => '144', 'DARALI' => '800', 'DARA' => '68', 'PLT_DARA' => '18.0000', 'AMB_DARA' => '0.3500', 'SAFI' => '732'],
       ['REF' => 1, 'SATIR_NO' => 1, 'PALETFISI_REF' => 12101, 'STOK_REF' => 17, 'AMBALAJ_REF' => 6, 'PALET_REF' => 13, 'ADET' => '150', 'DARALI' => '900', 'DARA' => '86', 'PLT_DARA' => '18', 'AMB_DARA' => '0.45', 'SAFI' => '814']];
$pf = [['REF' => 12101, 'YUKLEME_REF' => 749], ['REF' => 12102, 'YUKLEME_REF' => 749]];
ok('karşılaştırma: CHAR dolgusu / NULL-boş / 0-boş / satır sırası (SATIR_NO) / sayı biçimi fark sayılmaz', sebo_yukleme_karsilastir($n, $sb, $sd, 511, $pf) === [], json_encode(sebo_yukleme_karsilastir($n, $sb, $sd, 511, $pf), JSON_UNESCAPED_UNICODE));
$f = sebo_yukleme_karsilastir($n, array_replace($sb, ['SAFI' => 1545]), [array_replace($sd[0], ['DARA' => '69'])], 512, [['REF' => 12101, 'YUKLEME_REF' => 749], ['REF' => 12102, 'YUKLEME_REF' => null]]);
ok('karşılaştırma: gerçek fark raporlanır (başlık SAFI, BELGE_NO, satır sayısı, palet fişi işaretlenmemiş) · başlık yok', count($f) >= 4
    && (bool)array_filter($f, fn($m) => str_contains($m, 'YUKLEME_REF beklenen 749')) && sebo_yukleme_karsilastir($n, null, [], null) !== [], json_encode($f, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Taslak ===\n";
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('C00001', 'ÖRNEK MÜŞTERİ A.Ş.', 'musteri', 1), ('C00002', 'NAKLİYE LTD.', 'tedarikci', 1), ('C00003', 'EŞLENMEMİŞ MÜŞTERİ', 'musteri', 1)");
$cari = array_column($sql("SELECT id, kod FROM cari_kartlar")->fetchAll(), 'id', 'kod');
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('D1', 'MERKEZ')");
$depo = (int)$tek("SELECT id FROM depolar WHERE kod = 'D1'");
$form = static fn(array $ek = [], array $palet = ['9001', '9002']): array => $ek + ['tarih' => '2026-12-13', 'parti_no' => 'yk-parti-şi', 'cari_id' => (string)$cari['C00001'],
    'nakliyatci_id' => (string)$cari['C00002'], 'plaka' => '07 abc 123', 'dorse' => '07 d 99', 'sofor' => 'ali şoför', 'aciklama' => 'ilk yükleme', 'aciklama2' => '',
    'depo_id' => (string)$depo, 'sube_id' => (string)$depo, 'palet' => $palet];
$g = sebo_yukleme_gonderim_girdi($form());
ok('girdi: metin Türkçe BÜYÜK HARF, plaka/dorse boşluksuz, palet sırası korunur', $g['kayit']['parti_no'] === 'YK-PARTİ-Şİ' && $g['kayit']['plaka'] === '07ABC123' && $g['kayit']['dorse'] === '07D99'
    && $g['kayit']['sofor'] === 'ALİ ŞOFÖR' && $g['paletler'] === [9001, 9002], json_encode($g, JSON_UNESCAPED_UNICODE));
ok('girdi reddeder: PARTI_NO 16 karakter · tarih bozuk · palet seçimi sayı değil · aynı palet iki kez sayılmaz', $hata(fn() => sebo_yukleme_gonderim_girdi($form(['parti_no' => str_repeat('Ş', 16)]))) !== null
    && $hata(fn() => sebo_yukleme_gonderim_girdi($form(['tarih' => '2026-13-01']))) !== null && $hata(fn() => sebo_yukleme_gonderim_girdi($form([], ['9001', 'x']))) !== null
    && sebo_yukleme_gonderim_girdi($form([], ['9001', '9001']))['paletler'] === [9001]);
$y1 = sebo_yukleme_gonderim_kaydet($db, 0, $g, 1);
$t1 = sebo_yukleme_gonderim_getir($db, $y1);
$aud = (string)$tek("SELECT new_values FROM audit_log WHERE module = 'sebo_yukleme_gonderim' AND action = 'create'");
ok('taslak eklendi: yerel_taslak, SEBO REF yok, 2 palet; audit create (şoför ADI yazılmaz)', $t1['kayit']['durum'] === SeboKayitDurumu::YEREL_TASLAK && $t1['kayit']['sebo_ref'] === null
    && $t1['paletler'] === [9001, 9002] && $aud !== '' && !str_contains($aud, 'ŞOFÖR') && str_contains($aud, '(var)'), $aud);
sebo_yukleme_gonderim_kaydet($db, $y1, sebo_yukleme_gonderim_girdi($form(['aciklama' => 'düzeltildi'], ['9002', '9001'])), 1);
ok('düzelt: içerik + palet sırası yeniden yazılır; audit update', sebo_yukleme_gonderim_getir($db, $y1)['kayit']['aciklama'] === 'DÜZELTİLDİ' && sebo_yukleme_gonderim_getir($db, $y1)['paletler'] === [9002, 9001]
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_yukleme_gonderim' AND action = 'update'") === 1);
$ySil = sebo_yukleme_gonderim_kaydet($db, 0, $g, 1);
sebo_yukleme_gonderim_sil($db, $ySil, 1);
ok('sil: taslak + palet seçimi kalkar; audit delete', sebo_yukleme_gonderim_getir($db, $ySil) === null && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_gonderim_paletleri WHERE gonderim_id = ?', [$ySil]) === 0
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_yukleme_gonderim' AND action = 'delete'") === 1);

echo "\n=== 4. Gönderime hazırlık (eşleme varsayımı YOK) ===\n";
// SEBO palet aynası (köprünün yazacağı biçimde; uydurma REF'ler 9001–9006)
$pfEkle = static function (int $ref, array $b = [], array $detay = [[17, 6, 0.45, 150, 900]]) use ($sql): void {
    $b += ['tarih' => '2026-12-12', 'belge_no' => $ref - 8000, 'parti_no' => 'P' . $ref, 'cari_ref' => 102, 'palet_ref' => 13, 'plt_dara' => 18, 'yukleme_ref' => null, 'iptal' => 0, 'silindi' => 0];
    $sql('INSERT INTO sebo_palet_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet_ref, plt_dara, yukleme_ref, iptal, silindi) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$ref, $b['tarih'], $b['belge_no'], $b['parti_no'], $b['cari_ref'], $b['palet_ref'], $b['plt_dara'], $b['yukleme_ref'], $b['iptal'], $b['silindi']]);
    foreach ($detay as $i => [$stok, $amb, $ambDara, $adet, $darali]) {
        $sql('INSERT INTO sebo_palet_detaylari (sebo_ref, belge_ref, cari_ref, stok_ref, ambalaj_ref, amb_dara, adet, darali) VALUES (?, ?, 19, ?, ?, ?, ?, ?)', [$ref * 10 + $i, $ref, $stok, $amb, $ambDara, $adet, $darali]);
    }
};
$pfEkle(9001);
$pfEkle(9002, [], [[17, 6, 0.35, 144, 800]]);
$pfEkle(9003, ['iptal' => 1]);
$pfEkle(9004, ['yukleme_ref' => 700]);
$pfEkle(9005, [], [[17, 6, 0.45, 100, 500], [18, 6, 0.45, 50, 250]]);   // karışık ürün
$pfEkle(9006, [], [[17, 6, 0.45, 100, 500.5]]);                          // küsuratlı daralı
$ayarA = sebo_gonderim_ayar($db);
$hz = sebo_yukleme_gonderim_hazirla($db, sebo_yukleme_gonderim_getir($db, $y1), 1, $ayarA);
$hm = implode("\n", $hz['hatalar']);
ok('eşleme yokken gönderilemez: müşteri / nakliyatçı / depo / şube + kullanıcı ayrı ayrı yazılır', $hz['yuk'] === null && substr_count($hm, 'birincil SEBO eşlemesi yok') === 4 && str_contains($hm, 'Kullanıcınızın SEBO karşılığı yok'), $hm);
$seboKart = [
    'cari' => [['REF' => 102, 'KODU' => 'M102', 'ADI' => 'ÖRNEK MÜŞTERİ A.Ş.', 'TIP_REF' => 1, 'PASIF' => 0], ['REF' => 50, 'KODU' => 'N050', 'ADI' => 'NAKLİYE LTD.', 'TIP_REF' => 3, 'PASIF' => 0]],
    'stok' => [['REF' => 17, 'KODU' => 'NAR', 'ADI' => 'NAR', 'TIP_REF' => 1, 'PASIF' => 0]],
    'ambalaj' => [['REF' => 6, 'ADI' => 'PLASTİK KASA', 'AGIRLIK' => '0.45', 'PASIF' => 0]],
    'palet' => [['REF' => 13, 'ADI' => 'İHRACAT PALETİ', 'AGIRLIK' => '18.00', 'PASIF' => 0]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']],
    'depo' => [['REF' => 1, 'ADI' => 'MERKEZ'], ['REF' => 6, 'ADI' => 'TURUNÇOVA']],
    'kullanici' => [['USER_NAME' => 'SEBOKUL1  ']],
];
foreach ($seboKart as $tur => $ham) sebo_kopru_kartlar($db, ['tur' => $tur, 'tam' => true, 'satirlar' => ajan_kart_satirlari($tur, $ham)]);
sebo_esleme_kaydet($db, 'cari', '102', (int)$cari['C00001'], true, '', 1);
sebo_esleme_kaydet($db, 'cari', '50', (int)$cari['C00002'], true, '', 1);
sebo_esleme_kaydet($db, 'sube', '1', $depo, true, '', 1);
sebo_esleme_kaydet($db, 'kullanici', 'SEBOKUL1', 1, true, '', 1);
$hz = sebo_yukleme_gonderim_hazirla($db, sebo_yukleme_gonderim_getir($db, $y1), 1, $ayarA);
ok('depo eşlenmeden hâlâ gönderilemez (şube eşlemesi depo yerine GEÇMEZ)', $hz['yuk'] === null && $hz['hatalar'] === ['Depo için birincil SEBO eşlemesi yok (SEBO Eşleme ekranından eşleyin).'], implode(' | ', $hz['hatalar']));
sebo_esleme_kaydet($db, 'depo', '1', $depo, true, '', 1);
$hz = sebo_yukleme_gonderim_hazirla($db, sebo_yukleme_gonderim_getir($db, $y1), 1, $ayarA);
ok('tam eşlemede yük: SEBO REF\'leri, satırlar aynadan (seçim sırası), dara SEBO kuralıyla', $hz['hatalar'] === [] && $hz['yuk']['baslik']['cari_ref'] === 102 && $hz['yuk']['baslik']['nakliyatci_ref'] === 50
    && $hz['yuk']['baslik']['depo_ref'] === 1 && $hz['yuk']['baslik']['user_name'] === 'SEBOKUL1' && $hz['yuk']['detay'][0]['paletfisi_ref'] === 9002 && $hz['yuk']['detay'][0]['dara'] === 68
    && $hz['yuk']['detay'][1]['dara'] === 86 && $hz['yuk']['toplam']['safi'] === 1546, implode(' | ', $hz['hatalar']));
$tk = static fn(array $p): array => ['kayit' => sebo_yukleme_gonderim_getir($db, $y1)['kayit'], 'paletler' => $p];
$hm = static fn(array $p): string => implode("\n", sebo_yukleme_gonderim_hazirla($db, $tk($p), 1, $ayarA)['hatalar']);
ok('palet fişi: aynada yok · iptal · SEBO\'da yüklemede · karışık ürün · küsuratlı daralı · hiç seçilmemiş → gönderilemez', str_contains($hm([8999]), 'aynasında yok')
    && str_contains($hm([9003]), 'iptal') && str_contains($hm([9004]), 'zaten bir araç yüklemesinde') && str_contains($hm([9005]), 'birden çok ürün')
    && str_contains($hm([9006]), 'tam sayı değil') && str_contains($hm([]), 'En az bir palet fişi'));
ok('nakliyatçı boş bırakılabilir (SEBO 0 yazar)', sebo_yukleme_gonderim_hazirla($db, ['kayit' => ['nakliyatci_id' => null] + $tk([9001])['kayit'], 'paletler' => [9001]], 1, $ayarA)['yuk']['baslik']['nakliyatci_ref'] === 0);
$ad = sebo_yukleme_palet_adaylari($db, ['baslangic' => '2026-01-01']);
ok('adaylar: yalnız boştaki fişler (iptal / yüklemedeki yok), en yeniden', !array_filter($ad, fn($r) => in_array((int)$r['sebo_ref'], [9003, 9004], true)) && count($ad) === 4, json_encode(array_column($ad, 'sebo_ref')));

echo "\n=== 5. Gönder / kuyruk / köprü ucu ===\n";
ok('yükleme gönderimi KAPALI iken gönder reddedilir; kuyruğa iş girmez', str_contains((string)$hata(fn() => sebo_yukleme_gonderim_gonder($db, $y1, 1)), 'kapalı') && (int)$tek('SELECT COUNT(*) FROM sebo_sync_jobs') === 0);
sebo_gonderim_ayar_kaydet($db, ['acik' => '1', 'yukleme_acik' => '0'], 1);
ok('palet fişi anahtarı yüklemeyi AÇMAZ', $hata(fn() => sebo_yukleme_gonderim_gonder($db, $y1, 1)) !== null);
sebo_gonderim_ayar_kaydet($db, ['acik' => '0', 'yukleme_acik' => '1'], 1);
$is1 = sebo_yukleme_gonderim_gonder($db, $y1, 1);
$job = sebo_gonderim_is($db, $is1);
$k1 = sebo_yukleme_gonderim_getir($db, $y1)['kayit'];
ok('gönder: iş kuyrukta (modul arac_yukleme), taslak gonderim_bekliyor, yük donduruldu, gonderim_no 1', $job['durum'] === SeboIsDurumu::KUYRUKTA && $job['modul'] === YK
    && $k1['durum'] === SeboKayitDurumu::GONDERIM_BEKLIYOR && (int)$k1['gonderim_no'] === 1 && (json_decode((string)$k1['gonderim_yuku'], true)['toplam']['palet'] ?? 0) === 2
    && (bool)preg_match('/^arac_yukleme:' . $y1 . ':[0-9a-f]{32}$/', (string)$job['idempotency']), json_encode($job));
ok('audit: sebo_gonder (module sebo_yukleme_gonderim, hedef db)', str_contains((string)$tek("SELECT new_values FROM audit_log WHERE module = 'sebo_yukleme_gonderim' AND action = 'sebo_gonder'"), 'ASYAFRESH_TEST.FDB'));
ok('kuyruktaki yükleme düzeltilemez / silinemez / yeniden gönderilemez', $hata(fn() => sebo_yukleme_gonderim_kaydet($db, $y1, $g, 1)) !== null && $hata(fn() => sebo_yukleme_gonderim_sil($db, $y1, 1)) !== null
    && $hata(fn() => sebo_yukleme_gonderim_gonder($db, $y1, 1)) !== null);
$y2 = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form([], ['9001'])), 1);
ok('gönderimdeki palet fişi başka taslakta gönderilemez; adaylarda kilitli görünür', str_contains((string)$hata(fn() => sebo_yukleme_gonderim_gonder($db, $y2, 1)), 'başka bir yükleme gönderiminde')
    && (int)(array_column(sebo_yukleme_palet_adaylari($db, ['baslangic' => '2026-01-01'], $y2), 'kilitli_gonderim', 'sebo_ref')[9001] ?? 0) === $y1);
ok('bugün sayısı modül başına (yükleme 1, palet 0)', sebo_gonderim_bugun_sayisi($db, YK) === 1 && sebo_gonderim_bugun_sayisi($db) === 0);
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '1'], 1);
sebo_yukleme_gonderim_sil($db, $y2, 1);
$y3 = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form([], ['9006'])), 1);
ok('pilot günlük sınırı yüklemede de uygulanır (önce denetim, sonra sınır)', $hata(fn() => sebo_yukleme_gonderim_gonder($db, $y3, 1)) !== null);
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '0'], 1);
sebo_gonderim_geri_al($db, $y1, 1, YK);
ok('geri al (modül yükleme): iş iptal, taslak yerel_taslak', sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::IPTAL && sebo_yukleme_gonderim_getir($db, $y1)['kayit']['durum'] === SeboKayitDurumu::YEREL_TASLAK);
$is1 = sebo_yukleme_gonderim_gonder($db, $y1, 1);

$anahtar = sebo_kopru_anahtar_uret($db, 1);
$istek = static function (array $veri) use ($db, $anahtar): array {
    $sayac = (int)$db->query('SELECT son_sayac FROM sebo_kopru WHERE id = 1')->fetchColumn() + 1;
    $z = time();
    $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    return sebo_kopru_istek($db, ['x-sebo-zaman' => (string)$z, 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => sebo_kopru_imza($anahtar, $z, $sayac, $govde)], $govde, $z, '127.0.0.1');
};
sebo_kopru_durum_ayarla($db, 'calis', false, 1);
$nb = $istek(['islem' => 'nabiz', 'surum' => '1.28.0', 'durum' => ['fb' => 'tamam', 'db' => 'ASYAFRESH_TEST.FDB']]);
ok('nabız: yalnız yükleme açıkken de gönderim "açık" ve 1 bekleyen; modüller listesi', $nb['kod'] === 200 && $nb['yanit']['gonderim']['acik'] === true && (int)$nb['yanit']['gonderim']['bekleyen'] === 1
    && ($nb['yanit']['gonderim']['moduller'] ?? null) === [YK], json_encode($nb['yanit']['gonderim'] ?? null));
$al = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB']);
ok('ESKİ ajan (modül bildirmez = yalnız palet fişi) yükleme işi ALMAZ (neden modul), iş kuyrukta', $al['kod'] === 200 && $al['yanit']['isler'] === [] && ($al['yanit']['neden'] ?? '') === 'modul'
    && sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::KUYRUKTA, json_encode($al['yanit']));
$al = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB', 'moduller' => ['palet_fisi', 'bilinmeyen']]);
ok('bilinmeyen modül adı bir şey açmaz', $al['yanit']['isler'] === []);
$al = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB', 'moduller' => ['palet_fisi', YK]]);
$isA = $al['yanit']['isler'][0] ?? [];
ok('1.5.0 ajan: iş verilir (modul arac_yukleme, kip yaz, dondurulmuş yük); taslak gonderiliyor', count($al['yanit']['isler']) === 1 && ($isA['modul'] ?? '') === YK && ($isA['mod'] ?? '') === 'yaz'
    && ($isA['yuk']['toplam']['safi'] ?? 0) === 1546 && sebo_yukleme_gonderim_getir($db, $y1)['kayit']['durum'] === SeboKayitDurumu::GONDERILIYOR, json_encode($al['yanit'], JSON_UNESCAPED_UNICODE));
$taban = ['is_id' => $isA['is_id'], 'idempotency' => $isA['idempotency']];
$r = $istek($taban + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 749, 'belge_no' => 511]);
ok('rezerv: REF + belge no yükleme taslağına yazılır', $r['kod'] === 200 && (int)sebo_yukleme_gonderim_getir($db, $y1)['kayit']['sebo_belge_no'] === 511);
$r = $istek($taban + ['islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 749, 'belge_no' => 511, 'farklar' => []]);
$k1 = sebo_yukleme_gonderim_getir($db, $y1)['kayit'];
ok('sonuç yazildi → iş basarili, yükleme esitlendi (REF 749, belge 511); audit modül yükleme', $r['kod'] === 200 && sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::BASARILI
    && $k1['durum'] === SeboKayitDurumu::ESITLENDI && (int)$k1['sebo_ref'] === 749
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_yukleme_gonderim' AND action = 'sebo_sonuc'") >= 1, json_encode([$r, $k1['son_mesaj']]));
ok('palet fişi gönderim tablosuna dokunulmadı', (int)$tek('SELECT COUNT(*) FROM sebo_gonderim_fisleri') === 0);
// fark → inceleme → incelendi (modül yükleme)
$yF = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form([], ['9002'])), 1);
// 9002 eşitlenen yüklemede → aynada henüz yok ama yerelde kilitli: önce o yüklemeyi aynaya düşmüş gibi sayma, farklı bir fişle dene
$pfEkle(9007);
sebo_yukleme_gonderim_kaydet($db, $yF, sebo_yukleme_gonderim_girdi($form([], ['9007'])), 1);
$isF = sebo_yukleme_gonderim_gonder($db, $yF, 1);
$jF = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB', 'moduller' => [YK]])['yanit']['isler'][0];
$istek(['is_id' => $jF['is_id'], 'idempotency' => $jF['idempotency'], 'islem' => 'gonderim_rezerv', 'sebo_ref' => 750, 'belge_no' => 512]);
$istek(['is_id' => $jF['is_id'], 'idempotency' => $jF['idempotency'], 'islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 750, 'belge_no' => 512, 'farklar' => ['başlık SAFI: beklenen 814, SEBO 813']]);
ok('yazildi + fark → inceleme_gerekli; incelendi → esitlendi', sebo_yukleme_gonderim_getir($db, $yF)['kayit']['durum'] === SeboKayitDurumu::INCELEME_GEREKLI
    && sebo_gonderim_incelendi($db, $yF, 1, YK) === SeboKayitDurumu::ESITLENDI);
ok('palet modülüyle incelendi çağrısı bu kaydı BULMAZ (modül ayrımı)', $hata(fn() => sebo_gonderim_incelendi($db, $yF, 1)) !== null);

// Kod incelemesi (v653): gonderim_hatasi + CANLI iş (köprü kendiliğinden yeniden gönderecek) paletini KİLİTLER; iş bitince (kalıcı hata) serbest.
$pfEkle(9009);
$yH = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form([], ['9009'])), 1);
$sql("INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, olusturma, guncelleme) VALUES ('gonderim', ?, ?, ?, 'tekrar_dene', 1, ?, ?)", [YK, $yH, 'arac_yukleme:' . $yH . ':' . str_repeat('e', 32), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$isH = (int)$db->lastInsertId();
$sql('UPDATE sebo_yukleme_gonderimleri SET durum = ?, son_is_id = ? WHERE id = ?', [SeboKayitDurumu::GONDERIM_HATASI, $isH, $yH]);
$yZ = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form([], ['9009'])), 1);
$adayKilit = static fn() => (int)(array_column(sebo_yukleme_palet_adaylari($db, ['baslangic' => '2026-01-01'], $yZ), 'kilitli_gonderim', 'sebo_ref')[9009] ?? 0);
ok('gonderim_hatasi + iş tekrar_dene: palet KİLİTLİ (aday listesi + gönder reddi)', $adayKilit() === $yH
    && str_contains((string)$hata(fn() => sebo_yukleme_gonderim_gonder($db, $yZ, 1)), 'başka bir yükleme gönderiminde'));
foreach (['kuyrukta', 'calisiyor', 'belirsiz'] as $d) { $sql('UPDATE sebo_sync_jobs SET durum = ? WHERE id = ?', [$d, $isH]); $kilit[$d] = $adayKilit() === $yH; }
ok('gonderim_hatasi + iş kuyrukta / calisiyor / belirsiz: palet kilitli', $kilit === ['kuyrukta' => true, 'calisiyor' => true, 'belirsiz' => true], json_encode($kilit));
$sql('UPDATE sebo_sync_jobs SET durum = ? WHERE id = ?', ['kalici_hata', $isH]);
ok('gonderim_hatasi + iş kalici_hata (köprü artık dokunmaz): palet SERBEST', $adayKilit() === 0 && !sebo_yukleme_yerelde_kullanilan($db, [9009], $yZ));
ok('gönder: yükleme gönderimleri ortak ayar satırı kilidiyle sıraya girer (yarış)', str_contains((string)file_get_contents($ROOT . '/config/sebo_yukleme_gonderim_core.php'), "UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?"));
sebo_yukleme_gonderim_sil($db, $yZ, 1);
$sql('UPDATE sebo_yukleme_gonderimleri SET durum = ? WHERE id = ?', [SeboKayitDurumu::YEREL_TASLAK, $yH]);
sebo_yukleme_gonderim_sil($db, $yH, 1);

echo "\n=== 6. Yetki kapıları ===\n";
$CSRF = 'test-csrf-belirteci';
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;
$sayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'sebo_gonderim.php']);
$uc = static fn(array $post, array $s = []) => cari_t_istek($s + ['dosya' => 'sebo_gonderim_kaydet.php', 'post' => $post + ['csrf' => $CSRF]]);
$r = $sayfa(['admin' => true, 'get' => ['sekme' => 'yukleme']]);
ok('yönetici: Araç yüklemeleri sekmesi + liste (eşitlenen yükleme belge 511)', $r['hata'] === null && str_contains($r['govde'], 'Araç yüklemeleri') && str_contains($r['govde'], '511'), (string)$r['hata']);
$pfEkle(9008);   // 9001 eşitlenen yüklemede (yerelde kilitli) — yeni boştaki fiş
$y4 = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form([], ['9008'])), 1);
$r = $sayfa(['admin' => true, 'get' => ['sekme' => 'yukleme_form', 'id' => (string)$y4, 'bas' => '2026-01-01']]);
ok('yönetici: taslak formu — boştaki palet fişleri seçilebilir, iptal/yüklemedeki yok, hazırlık özeti, gönder düğmesi', $r['hata'] === null && str_contains($r['govde'], 'name="palet[]" value="9008"')
    && !str_contains($r['govde'], 'value="9003"') && !str_contains($r['govde'], 'value="9004"') && str_contains($r['govde'], 'value="yk_gonder"') && str_contains($r['govde'], 'Denetim tamam'), (string)$r['hata']);
$r = $sayfa(['admin' => true, 'get' => ['sekme' => 'ayar']]);
ok('yönetici: Ayarlar\'da ayrı "Araç yükleme gönderimi açık" kutusu', $r['hata'] === null && str_contains($r['govde'], 'name="yukleme_acik"'));
$ilgisiz = ['records.read', 'records.write', 'users.admin', 'muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit', 'muhasebe.sebo_palet_fisleri.read', 'muhasebe.sebo_yukleme_fisleri.read', 'ui.sebo.yukleme_gonder'];
ok('ilgisiz izinli rol (içerik anahtarı dahil, sayfa izni yok): sayfa ve yk_kaydet / yk_gonder KAPALI', $yasak($sayfa(['admin' => false, 'perms' => $ilgisiz, 'get' => ['sekme' => 'yukleme']]))
    && $yasak($uc(['islem' => 'yk_kaydet'] + $form(), ['admin' => false, 'perms' => $ilgisiz])) && $yasak($uc(['islem' => 'yk_gonder', 'id' => (string)$y4], ['admin' => false, 'perms' => $ilgisiz])));
$okur = ['muhasebe.sebo_gonderim.read'];
$r = $sayfa(['admin' => false, 'perms' => $okur, 'get' => ['sekme' => 'yukleme_form', 'id' => (string)$y4]]);
ok('yalnız read: taslak salt okunur (kaydet/gönder/sil yok), uçlar 403', $r['hata'] === null && !str_contains($r['govde'], 'value="yk_kaydet"') && !str_contains($r['govde'], 'value="yk_gonder"')
    && !str_contains($r['govde'], 'value="yk_sil"') && $yasak($uc(['islem' => 'yk_sil', 'id' => (string)$y4], ['admin' => false, 'perms' => $okur])), (string)$r['hata']);
$paletGonderen = ['muhasebe.sebo_gonderim.read', 'ui.sebo.gonder'];
ok('palet "gönder" anahtarı (ui.sebo.gonder) araç yükleme gönderimini AÇMAZ', $yasak($uc(['islem' => 'yk_gonder', 'id' => (string)$y4], ['admin' => false, 'perms' => $paletGonderen])));
$ykGonderen = ['muhasebe.sebo_gonderim.read', 'ui.sebo.yukleme_gonder'];
ok('ui.sebo.yukleme_gonder palet fişi gönderimini AÇMAZ', $yasak($uc(['islem' => 'gonder', 'id' => '1'], ['admin' => false, 'perms' => $ykGonderen])));
$r = $uc(['islem' => 'yk_gonder', 'id' => (string)$y4], ['admin' => false, 'perms' => $ykGonderen]);
ok('read + ui.sebo.yukleme_gonder: yükleme gönderilir (303 + başarı)', $r['hata'] === null && ($r['flash']['type'] ?? '') === 'success'
    && sebo_yukleme_gonderim_getir($db, $y4)['kayit']['durum'] === SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode([$r['hata'], $r['flash']], JSON_UNESCAPED_UNICODE));
$r = $uc(['islem' => 'yk_geri_al', 'id' => (string)$y4], ['admin' => false, 'perms' => $ykGonderen]);
ok('yk_geri_al aynı anahtarla', ($r['flash']['type'] ?? '') === 'success' && sebo_yukleme_gonderim_getir($db, $y4)['kayit']['durum'] === SeboKayitDurumu::YEREL_TASLAK);
$yazar = ['muhasebe.sebo_gonderim.read', 'muhasebe.sebo_gonderim.create', 'muhasebe.sebo_gonderim.edit', 'muhasebe.sebo_gonderim.delete'];
$once = (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_gonderimleri');
$r = $uc(['islem' => 'yk_kaydet'] + $form([], ['9001']), ['admin' => false, 'perms' => $yazar]);
ok('read+create: yükleme taslağı eklenir; taslak yetkisi gönderme yetkisi DEĞİL', ($r['flash']['type'] ?? '') === 'success' && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_gonderimleri') === $once + 1
    && $yasak($uc(['islem' => 'yk_gonder', 'id' => (string)$y4], ['admin' => false, 'perms' => $yazar])), json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
$r = $uc(['islem' => 'yk_kaydet'] + $form(['parti_no' => str_repeat('X', 16), 'plaka' => '34 zz 1']), ['admin' => true]);
ok('doğrulama hatası (PARTI_NO 16 karakter): kaydedilmez, hata mesajı döner', ($r['flash']['type'] ?? '') === 'error' && str_contains((string)($r['flash']['msg'] ?? ''), 'Parti no')
    && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_gonderimleri') === $once + 1, json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
$r = $uc(['islem' => 'ayar', 'acik' => '0', 'yukleme_acik' => '0', 'hedef_db' => 'ASYAFRESH_TEST.FDB', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube'], ['admin' => true]);
ok('ayar ucu: yükleme anahtarı kapatılır (mesajda ikisi ayrı)', ($r['flash']['type'] ?? '') === 'success' && sebo_gonderim_ayar($db)['yukleme_acik'] === '0'
    && str_contains((string)($r['flash']['msg'] ?? ''), 'araç yükleme gönderimi KAPALI'), json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
$oge = role_content_flat()['ui.sebo.yukleme_gonder'] ?? null;
ok('içerik anahtarı: since = 0, ön koşul sayfa read; eski role kendiliğinden AÇILMAZ', $oge !== null && (int)$oge['since'] === 0 && $oge['gerek'] === ['muhasebe.sebo_gonderim.read']
    && !in_array('ui.sebo.yukleme_gonder', role_content_expand(['muhasebe.sebo_gonderim.read', 'ui.sebo.gonder'], 0), true));
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'users.admin', 'muhasebe.sebo_gonderim.read', 'ui.sebo.gonder']);
ok('VARSAYILAN KAPALI: eski izinlerden türetilmez, kurulum tohumunda yok', !in_array('ui.sebo.yukleme_gonder', $genis, true) && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), 'ui.sebo.yukleme_gonder'));

echo "\n=== 7. Ajan uçtan uca — GERÇEK (sentetik) Firebird'e araç yükleme yazma ===\n";
$isql = trim((string)shell_exec('command -v isql-fb || command -v isql 2>/dev/null'));
if (!SeboPdoOkuyucu::surucuVar() || $isql === '') {
    echo "  ATLANDI: pdo_firebird / isql-fb yok (yalnız bu bölüm).\n";
} else {
    $GEC = sys_get_temp_dir() . '/sebo_yukleme_fb_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($GEC, 0700, true);
    register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });
    $fdb = $GEC . '/SEBO_DENEME.FDB';
    // Gerçek SEBO şemasının aynası: kolonlar, üreteçler ve tetikleyiciler (IHRACATYUKLEME_AI0 → yuklemedenpaletisaretle + gunce_kayit; detay
    // BI/BD0/BU0) gerçek kopyadaki kaynaklarla aynı mantıkta; veri uydurma.
    $ddl = "CREATE DATABASE '$fdb' DEFAULT CHARACTER SET WIN1254;\n"
        . "CREATE GENERATOR GEN_IHRACATPALET;\nCREATE GENERATOR GEN_IHRACATPALETDETAY;\nCREATE GENERATOR GEN_IHRACATYUKLEME;\nCREATE GENERATOR GEN_IHRACATYUKLEMEDETAY;\nCREATE GENERATOR GEN_GUNCE_ID;\n"
        . "SET GENERATOR GEN_IHRACATYUKLEME TO 748;\nSET GENERATOR GEN_IHRACATYUKLEMEDETAY TO 5000;\n"
        . "CREATE TABLE PARAMS (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(40), SUBE SMALLINT, DEGER VARCHAR(100));\n"
        . "INSERT INTO PARAMS VALUES (1, 'ARAC_YUKLEME_NO', 1, '511');\nINSERT INTO PARAMS VALUES (2, 'ARAC_YUKLEME_NO', 3, '9001');\nCOMMIT;\n"
        . "CREATE TABLE IHRACATPALET (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), PARTI_NO VARCHAR(20),"
        . " CARI_REF INTEGER, PALET_REF INTEGER, PLT_DARA NUMERIC(12,4), ACIKLAMA VARCHAR(80), YUKLEME_REF INTEGER, SUBE_REF INTEGER,"
        . " USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP, TRN_SUBE_REF INTEGER, ACIKLAMA2 VARCHAR(80));\n"
        . "CREATE TABLE IHRACATPALETDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, CARI_REF INTEGER, STOK_REF INTEGER,"
        . " AMBALAJ_REF INTEGER, AMB_DARA NUMERIC(10,2), ADET NUMERIC(6,0), DARALI NUMERIC(12,4), DARA NUMERIC(12,4), SAFI NUMERIC(12,4));\n"
        . "CREATE TABLE IHRACATYUKLEME (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE NOT NULL, BELGE_NO NUMERIC(6,0) NOT NULL, PARTI_NO VARCHAR(15), CARI_REF INTEGER NOT NULL,"
        . " PALET NUMERIC(6,0), ADET NUMERIC(6,0), DARALI NUMERIC(12,0), DARA NUMERIC(12,0), SAFI NUMERIC(12,0), NAKLIYATCI_REF INTEGER, PLAKA VARCHAR(20), DORSE VARCHAR(20),"
        . " SOFOR VARCHAR(20), SOFOR_TC VARCHAR(11), SOFOR_TEL VARCHAR(20), SOFOR_NOT VARCHAR(100), ACIKLAMA VARCHAR(100), ACIKLAMA2 VARCHAR(100), DEPO_REF INTEGER,"
        . " DOV_REF INTEGER, DOV_KURU NUMERIC(12,4), FTR_REF INTEGER, SUBE_REF INTEGER, BEK_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\n"
        . "CREATE TABLE IHRACATYUKLEMEDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, SATIR_NO SMALLINT, STOK_REF INTEGER, AMBALAJ_REF INTEGER, PALET_REF INTEGER,"
        . " PALETFISI_REF INTEGER, ADET NUMERIC(6,0), DARALI NUMERIC(12,0), DARA NUMERIC(12,0), PLT_DARA NUMERIC(6,4), AMB_DARA NUMERIC(6,4), SAFI NUMERIC(12,0), ACIKLAMA VARCHAR(60));\n"
        . "CREATE TABLE GUNCE (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\n"
        . "SET TERM ^ ;\n"
        . "CREATE PROCEDURE GUNCE_KAYIT (TIP VARCHAR(4), BREF INTEGER, UN CHAR(10), UA CHAR(10), UT TIMESTAMP) AS BEGIN"
        . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (:TIP, :BREF, :UN, :UA, :UT); END^\n"
        . "CREATE TRIGGER GUNCE_BI FOR GUNCE ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_GUNCE_ID, 1); END^\n"
        . "CREATE PROCEDURE YUKLEMEDENPALETISARETLE (YUKLEME_REF INTEGER) AS DECLARE VARIABLE PF_REF INTEGER; BEGIN"
        . " FOR SELECT YD.PALETFISI_REF FROM IHRACATYUKLEMEDETAY YD WHERE YD.BELGE_REF = :YUKLEME_REF INTO :PF_REF DO BEGIN"
        . " IF (COALESCE(PF_REF, 0) > 0) THEN UPDATE IHRACATPALET P SET P.YUKLEME_REF = :YUKLEME_REF WHERE P.REF = :PF_REF; END END^\n"
        . "CREATE TRIGGER IHRACATYUKLEME_BI FOR IHRACATYUKLEME ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_IHRACATYUKLEME, 1); END^\n"
        . "CREATE TRIGGER IHRACATYUKLEME_AI0 FOR IHRACATYUKLEME ACTIVE AFTER INSERT POSITION 0 AS BEGIN"
        . " EXECUTE PROCEDURE YUKLEMEDENPALETISARETLE(NEW.REF); EXECUTE PROCEDURE GUNCE_KAYIT('AY', NEW.REF, NEW.USER_NAME, NEW.USER_ACT, NEW.USER_TIME); END^\n"
        . "CREATE TRIGGER IHRACATYUKLEMEDETAY_BI FOR IHRACATYUKLEMEDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (COALESCE(NEW.REF, 0) <= 0) THEN NEW.REF = GEN_ID(GEN_IHRACATYUKLEMEDETAY, 1); END^\n"
        . "CREATE TRIGGER IHRACATYUKLEMEDETAY_BD0 FOR IHRACATYUKLEMEDETAY ACTIVE BEFORE DELETE POSITION 0 AS BEGIN UPDATE IHRACATPALET P SET P.YUKLEME_REF = NULL WHERE P.REF = OLD.PALETFISI_REF; END^\n"
        . "SET TERM ; ^\n";
    // Palet fişleri 12100–12104 (12100 mevcut yüklemede; 12104 karışık ürün)
    $pal = [12100 => [100, 700, '0.45'], 12101 => [150, 900, '0.45'], 12102 => [144, 800, '0.35'], 12103 => [120, 760, '0.35']];
    foreach ($pal as $ref => [$adet, $darali, $amb]) {
        $ddl .= "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ($ref, '2026-12-12', " . ($ref - 500)
            . ", 'P$ref', 102, 13, 18, 1, 'SEBOKUL1', 'Eklendi', '2026-12-12 10:00:00');\n"
            . "INSERT INTO IHRACATPALETDETAY VALUES (" . ($ref * 10) . ", $ref, 19, 17, 6, $amb, $adet, $darali, 0, 0);\n";
    }
    $ddl .= "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (12104, '2026-12-12', 11604, 'P12104', 102, 13, 18, 1, 'SEBOKUL1', 'Eklendi', '2026-12-12 10:00:00');\n"
        . "INSERT INTO IHRACATPALETDETAY VALUES (121040, 12104, 19, 17, 6, 0.45, 50, 300, 0, 0);\nINSERT INTO IHRACATPALETDETAY VALUES (121041, 12104, 19, 18, 6, 0.45, 50, 300, 0, 0);\n"
        // Mevcut yükleme 700 (belge 510, şube 1) palet 12100'ü taşır; başka şubede daha büyük belge no (şube kapsamında sayılmaz).
        . "INSERT INTO IHRACATYUKLEMEDETAY (REF, BELGE_REF, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, PALETFISI_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI) VALUES (4000, 700, 1, 17, 6, 13, 12100, 100, 700, 63, 18, 0.45, 637);\n"
        . "INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET, ADET, DARALI, DARA, SAFI, NAKLIYATCI_REF, PLAKA, DEPO_REF, SUBE_REF, USER_NAME, USER_ACT, USER_TIME)"
        . " VALUES (700, '2026-12-12', 510, 'ESKİ', 102, 1, 100, 700, 63, 637, 0, '07X1', 1, 1, 'SEBOKUL1', 'Eklendi', '2026-12-12 11:00:00');\n"
        . "INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, CARI_REF, PALET, SUBE_REF, USER_NAME, USER_ACT) VALUES (701, '2026-12-12', 9000, 102, 0, 3, 'SEBOKUL1', 'Eklendi');\nCOMMIT;\n";
    file_put_contents($GEC . '/kur.sql', $ddl);
    $cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/kur.sql') . ' 2>&1');
    // Test içi doğrudan SQL (SEBO kullanıcısının kendi programından yaptığı işlem benzetimi): aynı süreçte isql açılamaz (gömülü motor
    // dosyayı tutar), bu yüzden ayrı bir PDO bağlantısı; her çağrı kendi transaction'ında commit edilir. YALNIZ test veritabanı.
    $fbSorgu = static function (array $komutlar) use ($fdb): array {
        $p = new PDO('firebird:dbname=' . $fdb . ';charset=UTF8', 'SYSDBA', 'x', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $son = [];
        foreach ($komutlar as $q) { $st = $p->query($q); $son = $st->columnCount() > 0 ? $st->fetchAll(PDO::FETCH_ASSOC) : []; }
        $p = null;
        return $son;
    };
    $fbAyar = ['host' => '', 'port' => '3050', 'db' => $fdb, 'user' => 'SYSDBA', 'pass' => 'x', 'role' => '', 'charset' => 'UTF8', 'kaynak_charset' => '', 'palet_detay_bag' => ''];
    $oku = new SeboPdoOkuyucu($fbAyar);
    $ykSay = static function () use ($oku): int { $oku->tazele(); return count($oku->yuklemeBasliklarAralik(0, 1000)); };
    $pfBag = static function (int $ref) use ($oku): int { $oku->tazele(); return (int)($oku->paletBasliklarRef([$ref])[0]['YUKLEME_REF'] ?? 0); };
    ok('sentetik veritabanı kuruldu (2 yükleme; SEBO tetikleyicisi 12100\'ü yükleme 700\'e bağladı)', is_file($fdb) && $ykSay() === 2 && $pfBag(12100) === 700, $cikti);

    $kartlar = $seboKart;
    $kaynakSinif = static fn(SeboPdoOkuyucu $o, array $kart) => new class($o, $kart) implements SeboKartKaynagi, SeboPaletKaynagi, SeboYuklemeKaynagi, SeboTazelenebilir {
        public function __construct(private SeboPdoOkuyucu $o, private array $kart) {}
        public function tazele(): void { $this->o->tazele(); }
        public function kartHam(string $tur): array { return $this->kart[$tur] ?? []; }
        public function kullanimHam(): array { return []; }
        public function gunceSonRef(): int { return 0; }
        public function paletGunce(int $sonra, int $limit): array { return []; }
        public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
        public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
        public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
        public function yuklemeGunce(int $sonra, int $limit): array { return []; }
        public function yuklemeBasliklarAralik(int $sonra, int $limit): array { return $this->o->yuklemeBasliklarAralik($sonra, $limit); }
        public function yuklemeBasliklarRef(array $refler): array { return $this->o->yuklemeBasliklarRef($refler); }
        public function yuklemeDetaylar(array $belgeRefler): array { return $this->o->yuklemeDetaylar($belgeRefler); }
    };
    // ESKİ ajan benzeri: yalnız palet fişi okuyabilen kaynak (SeboYuklemeKaynagi DEĞİL) → yükleme modülünü bildirmez.
    $eskiKaynak = new class($oku, $kartlar) implements SeboKartKaynagi, SeboPaletKaynagi, SeboTazelenebilir {
        public function __construct(private SeboPdoOkuyucu $o, private array $kart) {}
        public function tazele(): void { $this->o->tazele(); }
        public function kartHam(string $tur): array { return $this->kart[$tur] ?? []; }
        public function kullanimHam(): array { return []; }
        public function gunceSonRef(): int { return 0; }
        public function paletGunce(int $sonra, int $limit): array { return []; }
        public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
        public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
        public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    };
    $tasima = static function (string $govde, array $baslik) use ($db): array {
        $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, time(), '10.0.0.5');
        return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
    };
    $loglar = [];
    $fabrika = static fn(string $modul = 'palet_fisi'): SeboYazici => $modul === YK ? new SeboYuklemeYazici($fbAyar) : new SeboPaletYazici($fbAyar);
    $ajan = new KopruAjani($anahtar, $kaynakSinif($oku, $kartlar), $tasima, new AjanDurum($GEC . '/durum.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
        SeboPaletYazici::dbAdi($fbAyar), $fabrika);
    $eskiAjan = new KopruAjani($anahtar, $eskiKaynak, $tasima, new AjanDurum($GEC . '/durum_eski.json'), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
        SeboPaletYazici::dbAdi($fbAyar), $fabrika);
    ok('ajan sürümü 1.35.0', SEBO_AJAN_SURUM === '1.35.0');

    // Önceki bölümlerin bekleyen işleri temizlenir; ilk tur: aynalar (palet + yükleme) SEBO'dan okunur.
    $sql("UPDATE sebo_sync_jobs SET durum = 'iptal' WHERE durum IN ('kuyrukta', 'tekrar_dene', 'calisiyor', 'belirsiz')");
    sebo_gonderim_ayar_kaydet($db, ['acik' => '0', 'yukleme_acik' => '0', 'hedef_db' => 'SEBO_DENEME.FDB'], 1);
    $t = $ajan->tur();
    ok('ilk tur: palet aynası tam okundu (5 fiş), yükleme aynası tam okundu (2 yükleme)', str_starts_with((string)($t['ozet']['palet'] ?? ''), 'tam 5') && str_starts_with((string)($t['ozet']['yukleme'] ?? ''), 'tam 2'),
        json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
    $ad = array_map('intval', array_column(sebo_yukleme_palet_adaylari($db, ['baslangic' => '2026-12-01']), 'sebo_ref'));
    ok('adaylar: SEBO\'da yüklemedeki 12100 yok; 12101–12104 var', !in_array(12100, $ad, true) && !array_diff([12101, 12102, 12103, 12104], $ad), json_encode($ad));

    $yG = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form(['parti_no' => 'iı-şğ 2026', 'aciklama' => 'ilk gerçek yükleme'], ['12101', '12102'])), 1);
    $hz = sebo_yukleme_gonderim_hazirla($db, sebo_yukleme_gonderim_getir($db, $yG), 1, sebo_gonderim_ayar($db));
    ok('hazırlık (gerçek aynadan): 2 palet · 294 adet · daralı 1700 · dara 154 · safi 1546', $hz['hatalar'] === [] && $hz['yuk']['toplam'] === ['palet' => 2, 'adet' => 294, 'darali' => 1700, 'dara' => 154, 'safi' => 1546],
        json_encode($hz, JSON_UNESCAPED_UNICODE));
    ok('karışık ürünlü 12104 hazırlıkta reddedilir', str_contains(implode("\n", sebo_yukleme_gonderim_hazirla($db, ['kayit' => sebo_yukleme_gonderim_getir($db, $yG)['kayit'], 'paletler' => [12104]], 1, sebo_gonderim_ayar($db))['hatalar']), 'birden çok ürün'));
    sebo_gonderim_ayar_kaydet($db, ['yukleme_acik' => '1'], 1);
    $isG = sebo_yukleme_gonderim_gonder($db, $yG, 1);

    $t = $eskiAjan->tur();
    ok('ESKİ ajan (yalnız palet okuyabilen) yükleme işini ALMAZ, YAZMAZ (iş kuyrukta, Firebird\'de 2 yükleme)', str_starts_with((string)($t['ozet']['gonderim'] ?? ''), 'bos')
        && sebo_gonderim_is($db, $isG)['durum'] === SeboIsDurumu::KUYRUKTA && $ykSay() === 2, json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
    $t = $ajan->tur();
    $k = sebo_yukleme_gonderim_getir($db, $yG)['kayit'];
    ok('1.5.0 ajan yazdı; tekrar okuma eşit → yükleme esitlendi, iş basarili', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1' && $k['durum'] === SeboKayitDurumu::ESITLENDI
        && sebo_gonderim_is($db, $isG)['durum'] === SeboIsDurumu::BASARILI, json_encode([$t['ozet'], $k['son_mesaj'], array_slice($loglar, -4)], JSON_UNESCAPED_UNICODE));
    ok('BELGE_NO = şubedeki son yükleme + 1 (başka şubenin 9000\'i sayılmaz) = 511; REF üreteçten = 749', (int)$k['sebo_belge_no'] === 511 && (int)$k['sebo_ref'] === 749);
    $oku->tazele();
    $b = $oku->yuklemeBasliklarRef([749])[0] ?? [];
    $d = $oku->yuklemeDetaylar([749]);
    ok('1.12.0: NOTLAR kolonu olmayan veritabanında üçlü sorgu düşer, dar sorguyla şoför telefonu / notu gelir; NOTLAR anahtarı konmaz (site eskisini korur)', $b !== [] && !array_key_exists('NOTLAR', $b)
        && array_key_exists('SOFOR_TEL', $b) && array_key_exists('SOFOR_NOT', $b) && !array_key_exists('SOFOR_TC', $b), json_encode(array_keys($b)));
    ok('Firebird\'de başlık: Türkçe metin (BÜYÜK HARF), SEBO REF\'leri, toplamlar, plaka boşluksuz, USER_NAME/USER_ACT', trim((string)($b['PARTI_NO'] ?? '')) === 'İI-ŞĞ 2026'
        && trim((string)($b['ACIKLAMA'] ?? '')) === 'İLK GERÇEK YÜKLEME' && (int)($b['CARI_REF'] ?? 0) === 102 && (int)($b['NAKLIYATCI_REF'] ?? 0) === 50 && (int)($b['DEPO_REF'] ?? 0) === 1
        && (int)($b['SUBE_REF'] ?? 0) === 1 && (int)($b['PALET'] ?? 0) === 2 && (int)($b['ADET'] ?? 0) === 294 && (int)($b['DARALI'] ?? 0) === 1700 && (int)($b['DARA'] ?? 0) === 154
        && (int)($b['SAFI'] ?? 0) === 1546 && trim((string)($b['PLAKA'] ?? '')) === '07ABC123' && trim((string)($b['SOFOR'] ?? '')) === 'ALİ ŞOFÖR'
        && trim((string)($b['USER_NAME'] ?? '')) === 'SEBOKUL1' && trim((string)($b['USER_ACT'] ?? '')) === 'Eklendi', json_encode($b, JSON_UNESCAPED_UNICODE));
    usort($d, fn($x, $y) => (int)$x['SATIR_NO'] <=> (int)$y['SATIR_NO']);
    ok('Firebird\'de 2 satır: SATIR_NO sırası, palet fişi REF\'i, dara (86 / 68) ve safi (814 / 732), PLT/AMB_DARA', count($d) === 2 && (int)$d[0]['PALETFISI_REF'] === 12101
        && (int)$d[0]['DARA'] === 86 && (int)$d[0]['SAFI'] === 814 && (int)$d[1]['PALETFISI_REF'] === 12102 && (int)$d[1]['DARA'] === 68 && (int)$d[1]['SAFI'] === 732
        && abs((float)$d[1]['AMB_DARA'] - 0.35) < 0.00001 && abs((float)$d[0]['PLT_DARA'] - 18) < 0.00001 && (int)$d[0]['BAG'] === 749, json_encode($d));
    ok('SEBO\'nun KENDİ tetikleyicisi palet fişlerini işaretledi (YUKLEME_REF = 749); işaretlenmeyen fişe dokunulmadı', $pfBag(12101) === 749 && $pfBag(12102) === 749 && $pfBag(12103) === 0 && $pfBag(12100) === 700);
    $gc = array_map(static fn(array $r): string => trim((string)$r['BELGE_TIPI']) . ' ' . (int)$r['BELGE_REF'] . ' ' . trim((string)$r['USER_NAME']) . ' ' . trim((string)$r['USER_ACT']),
        $fbSorgu(["SELECT BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT FROM GUNCE WHERE BELGE_TIPI = 'AY' ORDER BY REF"]));
    ok('GUNCE\'ye SEBO tetikleyicisiyle \'AY 749 SEBOKUL1 Eklendi\' kaydı düştü', in_array('AY 749 SEBOKUL1 Eklendi', $gc, true), json_encode($gc, JSON_UNESCAPED_UNICODE));
    ok('ajan günlüğünde belge no + REF, sır yok', (bool)array_filter($loglar, fn($m) => str_contains($m, 'Araç yükleme iş #') && str_contains($m, 'belge no 511, REF 749')) && !array_filter($loglar, fn($m) => str_contains($m, $anahtar)));

    ok('SEBO belge no sayacı da ilerledi (512): SEBO\'nun kendi sıradaki yüklemesi aynı numarayı almaz; başka şubeninki aynı',
        array_map('trim', array_column($fbSorgu(["SELECT DEGER FROM PARAMS WHERE ADI = 'ARAC_YUKLEME_NO' ORDER BY SUBE"]), 'DEGER')) === ['512', '9001']);

    // Yarış: taslak hazırlandıktan sonra SEBO'da biri 12103'ü başka yüklemeye koyar → ajan yazmadan önce SEBO'yu yeniden okur, YAZMAZ.
    $yR = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form(['parti_no' => 'YARIS'], ['12103'])), 1);
    $isR = sebo_yukleme_gonderim_gonder($db, $yR, 1);
    // SEBO kendi kaydını üreteçten alır: üreteç de 800'e gelir (yoksa yazıcının sayaç denetimi haklı olarak durdurur).
    $fbSorgu(['SET GENERATOR GEN_IHRACATYUKLEME TO 800', "INSERT INTO IHRACATYUKLEMEDETAY (BELGE_REF, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, PALETFISI_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI) VALUES (800, 1, 17, 6, 13, 12103, 120, 760, 60, 18, 0.35, 700)",
        "INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, CARI_REF, PALET, SUBE_REF, USER_NAME, USER_ACT) VALUES (800, '2026-12-13', 512, 102, 1, 1, 'SEBOKUL2', 'Eklendi')"]);
    $once = $ykSay();
    $t = $ajan->tur();
    $k = sebo_yukleme_gonderim_getir($db, $yR)['kayit'];
    ok('yarış: SEBO\'da 12103 başka yüklemede → ajan YAZMADI (yükleme sayısı aynı), iş kalıcı hata, taslak gonderim_hatasi + açıklayıcı mesaj', $ykSay() === $once
        && sebo_gonderim_is($db, $isR)['durum'] === SeboIsDurumu::KALICI_HATA && $k['durum'] === SeboKayitDurumu::GONDERIM_HATASI && str_contains((string)$k['son_mesaj'], 'zaten bir araç yüklemesinde')
        && $pfBag(12103) === 800, json_encode([$t['ozet'], $k['son_mesaj']], JSON_UNESCAPED_UNICODE));

    // Yazıcı doğrudan: SEBO'da palet fişi değiştiyse (daralı farklı) yük reddedilir; rezerv atarsa geri alınır — Firebird değişmez.
    $yazici = new SeboYuklemeYazici($fbAyar);
    $once = $ykSay();
    $yukX = sebo_yukleme_yuk_dogrula(array_replace_recursive($yukOrnek, ['detay' => [['paletfisi_ref' => 12104]], 'baslik' => ['parti_no' => 'X']]) + []);
    $yukX['detay'] = [$yukX['detay'][0]];
    $yukX['toplam'] = ['palet' => 1, 'adet' => 150, 'darali' => 900, 'dara' => 86, 'safi' => 814];
    $e1 = $hata(fn() => $yazici->yaz($yukX, static function (): void {}));
    $yukY = sebo_yukleme_yuk_dogrula(['baslik' => $yukOrnek['baslik'] + [], 'detay' => [['paletfisi_ref' => 12103, 'stok_ref' => 17, 'ambalaj_ref' => 6, 'palet_ref' => 13, 'adet' => 120, 'darali' => 760, 'plt_dara' => '18', 'amb_dara' => '0.35']], 'belge_kapsam' => 'sube']);
    $e2 = $hata(fn() => $yazici->yaz(sebo_yukleme_yuk_dogrula(['baslik' => $yukOrnek['baslik'], 'detay' => [['paletfisi_ref' => 99999, 'stok_ref' => 17, 'ambalaj_ref' => 6, 'palet_ref' => 13, 'adet' => 1, 'darali' => 10, 'plt_dara' => '1', 'amb_dara' => '1']], 'belge_kapsam' => 'sube']), static function (): void {}));
    $e3 = $hata(fn() => $yazici->yaz($yukY, static function (): void { throw new RuntimeException('site yok'); }));
    $yazici->kapat();
    ok('yazıcı: karışık ürün / SEBO\'da olmayan fiş / yüklemedeki fiş reddedilir — Firebird değişmedi', str_contains((string)$e1, 'birden çok') && str_contains((string)$e2, 'SEBO\'da yok')
        && str_contains((string)$e3, 'zaten bir araç yüklemesinde') && $ykSay() === $once, json_encode([$e1, $e2, $e3], JSON_UNESCAPED_UNICODE));
    // Rezerv hatası: geçerli bir fişle (12103'ü serbest bırak) → rezerv atar → geri alınır.
    $fbSorgu(['DELETE FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = 800', 'DELETE FROM IHRACATYUKLEME WHERE REF = 800']);
    $yazici = new SeboYuklemeYazici($fbAyar);
    $once = $ykSay();
    $e4 = $hata(fn() => $yazici->yaz($yukY, static function (): void { throw new RuntimeException('site yok'); }));
    $yazici->kapat();
    ok('rezerv siteye ulaşmazsa: geri alınır, palet fişi bağlanmaz (detay sırasında işaretleme olmadı)', str_contains((string)$e4, 'site yok') && $ykSay() === $once && $pfBag(12103) === 0, (string)$e4);

    // Anahtar kapalıyken yükleme işi verilmez.
    $yZ = sebo_yukleme_gonderim_kaydet($db, 0, sebo_yukleme_gonderim_girdi($form(['parti_no' => 'KAPALI'], ['12103'])), 1);
    $isZ = sebo_yukleme_gonderim_gonder($db, $yZ, 1);
    sebo_gonderim_ayar_kaydet($db, ['yukleme_acik' => '0'], 1);
    $once = $ykSay();
    $t = $ajan->tur();
    ok('yükleme anahtarı kapatılınca ajan yazmaz (ozet kapali), iş kuyrukta kalır', ($t['ozet']['gonderim'] ?? '') === 'kapali' && $ykSay() === $once && sebo_gonderim_is($db, $isZ)['durum'] === SeboIsDurumu::KUYRUKTA,
        json_encode($t['ozet']));
}

echo "\n=== 8. Statik değişmezler ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['config/sebo_yukleme_gonderim_core.php', 'config/sebo_yukleme_gonderim_ui.php', 'sebo_gonderim.php', 'sebo_gonderim_kaydet.php'] as $f) {
    ok("$f: Firebird adaptörü/yazıcısı yüklenmez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|SeboPaletYazici|SeboYuklemeYazici|sebo_dsn\s*\(~', $kod($f)));
}
$ui = $kod('config/sebo_yukleme_gonderim_ui.php');
ok('UI dosyası yazmaz (INSERT / UPDATE / DELETE yok); formlar kaydet ucuna gider', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM)\b/i', $ui) && str_contains($ui, 'sebo_gonderim_kaydet.php'));
$uc = $kod('sebo_gonderim_kaydet.php');
ok('kaydet ucu: yk_gonder / yk_geri_al / yk_incelendi yalnız sebo_yukleme_gonder_can; yk_kaydet / yk_sil taslak kapısı', substr_count($uc, 'if (!sebo_yukleme_gonder_can()) forbidden(') === 3
    && (bool)preg_match("/case 'yk_kaydet':\s*if \(!sebo_gonderim_islem_can\(/", $uc) && (bool)preg_match("/case 'yk_sil':\s*if \(!sebo_gonderim_islem_can\('delete'\)\)/", $uc));
$cekirdek = $kod('config/sebo_yukleme_gonderim_core.php');
ok('çekirdek: kapı TEK fonksiyon (sayfa izni + içerik anahtarı), taslak/gönder/sil audit yazar, metin tr_buyuk ile', str_contains($cekirdek, "sebo_gonderim_can() && function_exists('icerik_can') && icerik_can('sebo.yukleme_gonder')")
    && substr_count($cekirdek, 'audit_log_event(') >= 3 && str_contains($cekirdek, 'tr_buyuk($s)'));
$yz = (string)file_get_contents($ROOT . '/config/sebo_firebird_yazici.php');
$ykSql = implode("\n", array_filter(SEBO_YAZMA_SQL, static fn(string $ad): bool => str_starts_with($ad, 'yk_') || str_starts_with($ad, 'yukleme_'), ARRAY_FILTER_USE_KEY));
ok('yükleme yazıcısı: SEBO palet fişine UPDATE YOK (işareti SEBO tetikleyicisi koyar); satır ekleme yalnız fişli + fişsiz (v762)', $ykSql !== '' && !preg_match('/UPDATE\s+IHRACATPALET/i', $ykSql)
    && preg_match_all("/'yk_[a-z_]+'\s*=>\s*'INSERT INTO (IHRACATYUKLEMEDETAY|IHRACATYUKLEME) /", $yz) === 3
    && (bool)preg_match('/^UPDATE IHRACATYUKLEMEDETAY .*PALETFISI_REF/s', SEBO_YAZMA_SQL['yk_fissiz_guncelle']));
ok('paket: ajan + yazıcı + ortak dosya ajan paketinde; UI dosyası pakette YOK', isset(sebo_ajan_paket_dosyalari()['SeboKopru/program/lib/sebo_firebird_yazici.php'])
    && !array_filter(array_keys(sebo_ajan_paket_dosyalari()), fn($k) => str_contains($k, 'yukleme_gonderim')));

siparis_test_bitir();
