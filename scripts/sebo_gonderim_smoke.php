<?php
// =========================================================
// scripts/sebo_gonderim_smoke.php — SEBO köprüsü Faz 3 (MySQL → SEBO gönderimi) testi
//   1 şema + ayar (gönderim VARSAYILAN KAPALI, hedef veritabanı zorunlu, yalnız dosya adı) · 2 ortak yük doğrulaması
//   (SEBO kolon sınırları, safi = daralı − dara, db adı karşılaştırması) · 3 taslak (girdi, BÜYÜK HARF, ekle/düzelt/sil + audit)
//   · 4 hazırlık (eşlemesiz kart / kullanıcı = gönderilemez, VARSAYIM YOK) · 5 gönder / geri al / kuyruk · 6 köprü ucu
//   (gonderim_al kilitleri, rezerv, sonuç yazildi / fark / hata / tekrar_dene / belirsiz → kontrol, bayat iş, düzeltince eski iş iptal)
//   · 7 yetki kapıları (gerçek sayfa/uç alt süreçte: yönetici açık · ilgisiz izinli rol kapalı · yalnız yeni anahtarlı rol açık;
//   "gönder" ayrı içerik anahtarı; ayar yalnız yönetici) · 8 ajan uçtan uca GERÇEK (sentetik) Firebird'e yazma
//   (pdo_firebird + isql-fb yoksa yalnız bu bölüm ATLANIR) · 9 statik değişmezler.
// SEBO'ya BAĞLANMAZ: 8. bölüm geçici klasörde SIFIRDAN kurulan sentetik veritabanını (gerçek SEBO şemasının aynası) kullanır.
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

echo "=== 1. Şema + ayar ===\n";
ok('kurulum öncesi sebo_gonderim_hazir false; ayar varsayılan (kapalı)', !sebo_gonderim_hazir($db) && sebo_gonderim_ayar($db) === sebo_gonderim_ayar_varsayilan() && !sebo_gonderim_acik($db));
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$r = sebo_kopru_migrate($db);
$gonTablo = array_values(array_intersect(array_column($r, 'tablo'), ['sebo_gonderim_fisleri', 'sebo_gonderim_satirlari', 'sebo_gonderim_ayar']));
ok('migrate: Faz 3 tabloları (fiş, satır, ayar) oluşturuldu', count($gonTablo) === 3, json_encode(array_column($r, 'tablo')));
ok('sebo_gonderim_hazir true; tablolar boş, ayar satırı YOK (tohum yok → kapalı)', sebo_gonderim_hazir($db) && (int)$tek('SELECT COUNT(*) FROM sebo_gonderim_ayar') === 0 && !sebo_gonderim_acik($db));
ok('DDL: ALTER / FOREIGN KEY / DROP / INSERT yok', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP|INSERT)\b/i', implode("\n", sebo_gonderim_tablolar())));
ok('açmak için hedef veritabanı zorunlu', $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['acik' => '1'], 1)) !== null && !sebo_gonderim_acik($db));
ok('hedef: yol verilse de yalnız dosya adı saklanır; geçersiz ad reddedilir',
    sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'C:\\SEBO\\DATA\\ASYAFRESH_TEST.FDB'], 1)['hedef_db'] === 'ASYAFRESH_TEST.FDB'
    && $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'X;DROP TABLE'], 1)) !== null);
ok('USER_ACT yalnız izinli listeden; belge kapsamı sube|tum', $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['user_act' => 'SİL'], 1)) !== null
    && $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['belge_kapsam' => 'hepsi'], 1)) !== null && sebo_gonderim_ayar($db)['user_act'] === 'Eklendi');
ok('hedef yazıldı ama anahtar hâlâ KAPALI', !sebo_gonderim_acik($db) && sebo_gonderim_ayar($db)['acik'] === '0');
ok('audit: ayar değişikliği (module sebo_gonderim, action ayar)', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_gonderim' AND action='ayar'") === 1);

echo "\n=== 2. Ortak yük doğrulaması (site + ajan aynı kural) ===\n";
$yukOrnek = ['baslik' => ['tarih' => '2026-12-13', 'parti_no' => 'P-ŞĞİ', 'cari_ref' => 102, 'palet_ref' => '13', 'plt_dara' => '15', 'aciklama' => 'AÇIKLAMA',
    'aciklama2' => '', 'sube_ref' => 1, 'user_name' => 'SEBOKUL1', 'user_act' => 'Eklendi'],
    'detay' => [['cari_ref' => 19, 'stok_ref' => 17, 'ambalaj_ref' => 6, 'amb_dara' => '0.34', 'adet' => 160, 'darali' => '643', 'dara' => '69', 'safi' => '574']], 'belge_kapsam' => 'sube'];
$n = sebo_gonderim_yuk_dogrula($yukOrnek);
ok('geçerli yük normalleşir (REF int, sayı sabit ondalık metin)', $n['baslik']['palet_ref'] === 13 && $n['baslik']['plt_dara'] === '15.0000' && $n['detay'][0]['amb_dara'] === '0.34' && $n['detay'][0]['adet'] === '160');
$bozuk = static function (callable $deg) use ($yukOrnek): bool { $y = $yukOrnek; $deg($y); try { sebo_gonderim_yuk_dogrula($y); return false; } catch (InvalidArgumentException) { return true; } };
ok('reddedilir: PARTI_NO > 20 · ACIKLAMA > 80 · USER_NAME > 10 · izinsiz USER_ACT · REF 0 · safi tutmuyor · adet 0 · 3 ondalık amb_dara · tarih bozuk · kapsam bozuk · detay yok · kontrol karakteri', $bozuk(fn(&$y) => $y['baslik']['parti_no'] = str_repeat('A', 21))
    && $bozuk(fn(&$y) => $y['baslik']['aciklama'] = str_repeat('A', 81)) && $bozuk(fn(&$y) => $y['baslik']['user_name'] = 'KULLANICI11')
    && $bozuk(fn(&$y) => $y['baslik']['user_act'] = 'Silindi') && $bozuk(fn(&$y) => $y['baslik']['cari_ref'] = 0)
    && $bozuk(fn(&$y) => $y['detay'][0]['safi'] = '575') && $bozuk(fn(&$y) => $y['detay'][0]['adet'] = 0)
    && $bozuk(fn(&$y) => $y['detay'][0]['amb_dara'] = '0.345') && $bozuk(fn(&$y) => $y['baslik']['tarih'] = '2026-02-30')
    && $bozuk(fn(&$y) => $y['belge_kapsam'] = 'x') && $bozuk(fn(&$y) => $y['detay'] = []) && $bozuk(fn(&$y) => $y['baslik']['aciklama'] = "A\nB"));
ok('Türkçe karakter sayımı bayt değil karakter (20 Türkçe harf geçer)', sebo_gonderim_yuk_dogrula(array_replace_recursive($yukOrnek, ['baslik' => ['parti_no' => str_repeat('Ş', 20)]]))['baslik']['parti_no'] === str_repeat('Ş', 20));
ok('db adı karşılaştırması: yol/harf duyarsız, boş asla eşit değil', sebo_gonderim_db_ayni('C:\\X\\asyafresh_test.fdb', 'ASYAFRESH_TEST.FDB')
    && !sebo_gonderim_db_ayni('ASYAFRESH.FDB', 'ASYAFRESH_TEST.FDB') && !sebo_gonderim_db_ayni('', '') && !sebo_gonderim_db_ayni('', 'A.FDB'));
$sebo = ['REF' => 5, 'TARIH' => '2026-12-13', 'BELGE_NO' => '11727', 'PARTI_NO' => 'P-ŞĞİ               ', 'CARI_REF' => '102', 'PALET_REF' => 13, 'PLT_DARA' => '15.0000',
         'ACIKLAMA' => 'AÇIKLAMA', 'ACIKLAMA2' => null, 'SUBE_REF' => 1, 'USER_NAME' => 'SEBOKUL1  '];
$sd = [['REF' => 9, 'CARI_REF' => 19, 'STOK_REF' => 17, 'AMBALAJ_REF' => 6, 'AMB_DARA' => '0.34', 'ADET' => '160', 'DARALI' => '643.0000', 'DARA' => '69.0000', 'SAFI' => '574.0000']];
ok('karşılaştırma: CHAR dolgusu / NULL-boş / sayı biçimi fark sayılmaz', sebo_gonderim_karsilastir($n, $sebo, $sd, 11727) === []);
ok('karşılaştırma: gerçek fark raporlanır (safi, belge no, detay sayısı, başlık yok)', count(sebo_gonderim_karsilastir($n, $sebo, [array_replace($sd[0], ['SAFI' => '573'])], 11728)) === 2
    && sebo_gonderim_karsilastir($n, $sebo, [], null) === ['detay sayısı: beklenen 1, SEBO 0'] && sebo_gonderim_karsilastir($n, null, [], null) === ['SEBO\'da başlık bulunamadı']);

echo "\n=== 3. Taslak ===\n";
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('C00001', 'ÖRNEK MÜŞTERİ A.Ş.', 'musteri', 1), ('C00002', 'ÜRETİCİ BİR', 'tedarikci', 1), ('C00003', 'EŞLENMEMİŞ ÜRETİCİ', 'tedarikci', 1)");
$cari = array_column($sql("SELECT id, kod FROM cari_kartlar")->fetchAll(), 'id', 'kod');
$db->exec("INSERT INTO stok_tanimlar (tur, kod, ad) VALUES ('ambalaj_tip', 'kasa', 'KASA'), ('ambalaj_tip', 'palet', 'PALET')");
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip, aktif, ambalaj_tip_id) VALUES ('S1', 'NAR', 'urun', 1, NULL), ('S2', 'PLASTİK KASA', 'ambalaj', 1, 1), ('S3', 'İHRACAT PALETİ', 'ambalaj', 1, 2)");
$stok = array_column($sql("SELECT id, kod FROM stok_kartlar")->fetchAll(), 'id', 'kod');
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('D1', 'MERKEZ')");
$depo = (int)$tek("SELECT id FROM depolar WHERE kod = 'D1'");
$form = static fn(array $ek = [], ?array $satir = null): array => $ek + ['tarih' => '2026-12-13', 'parti_no' => 'test-parti-şi', 'cari_id' => (string)$cari['C00001'],
    'palet_id' => (string)$stok['S3'], 'plt_dara' => '15', 'sube_id' => (string)$depo, 'aciklama' => 'ilk deneme', 'aciklama2' => '',
    'satir' => $satir ?? [['mustahsil_id' => (string)$cari['C00002'], 'stok_id' => (string)$stok['S1'], 'ambalaj_id' => (string)$stok['S2'], 'amb_dara' => '0,34', 'adet' => '160', 'darali' => '643', 'dara' => '69'],
                          ['mustahsil_id' => '', 'stok_id' => '', 'ambalaj_id' => '', 'amb_dara' => '', 'adet' => '', 'darali' => '', 'dara' => '']]];
$g = sebo_gonderim_girdi($form());
ok('girdi: metin Türkçe BÜYÜK HARF, virgüllü ondalık, safi hesaplanır, boş satır atlanır', $g['fis']['parti_no'] === 'TEST-PARTİ-Şİ' && $g['fis']['aciklama'] === 'İLK DENEME'
    && count($g['satirlar']) === 1 && $g['satirlar'][0]['amb_dara'] === '0.34' && $g['satirlar'][0]['safi'] === '574.0000' && $g['fis']['plt_dara'] === '15.0000');
ok('girdi reddeder: binlik+ondalık birlikte · dara > daralı · tarih bozuk · PARTI_NO 21 karakter', $hata(fn() => sebo_gonderim_girdi($form(['plt_dara' => '1.234,5']))) !== null
    && $hata(fn() => sebo_gonderim_girdi($form([], [['mustahsil_id' => '1', 'adet' => '1', 'darali' => '10', 'dara' => '11']]))) !== null
    && $hata(fn() => sebo_gonderim_girdi($form(['tarih' => '13.12.2026']))) !== null && $hata(fn() => sebo_gonderim_girdi($form(['parti_no' => str_repeat('a', 21)]))) !== null);
$f1 = sebo_gonderim_fis_kaydet($db, 0, $g, 1);
$k1 = sebo_gonderim_fis_getir($db, $f1);
ok('taslak eklendi: durum yerel_taslak, SEBO REF yok, 1 satır; audit create', $k1['fis']['durum'] === SeboKayitDurumu::YEREL_TASLAK && $k1['fis']['sebo_ref'] === null && count($k1['satirlar']) === 1
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_gonderim' AND action='create' AND record_id=?", [$f1]) === 1);
sebo_gonderim_fis_kaydet($db, $f1, sebo_gonderim_girdi($form(['aciklama' => 'düzeltildi'])), 1);
ok('düzelt: içerik değişir, satırlar yeniden yazılır; audit update', sebo_gonderim_fis_getir($db, $f1)['fis']['aciklama'] === 'DÜZELTİLDİ' && (int)$tek('SELECT COUNT(*) FROM sebo_gonderim_satirlari WHERE fis_id=?', [$f1]) === 1
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_gonderim' AND action='update'") === 1);
$fSil = sebo_gonderim_fis_kaydet($db, 0, $g, 1);
sebo_gonderim_fis_sil($db, $fSil, 1);
ok('sil: fiş + satırları kalkar; audit delete', sebo_gonderim_fis_getir($db, $fSil) === null && (int)$tek('SELECT COUNT(*) FROM sebo_gonderim_satirlari WHERE fis_id=?', [$fSil]) === 0
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_gonderim' AND action='delete'") === 1);

echo "\n=== 4. Gönderime hazırlık (eşleme varsayımı YOK) ===\n";
$ayarA = sebo_gonderim_ayar($db);
$hz = sebo_gonderim_hazirla($db, sebo_gonderim_fis_getir($db, $f1), 1, $ayarA);
$hm = implode("\n", $hz['hatalar']);
ok('eşleme yokken gönderilemez: müşteri/palet/şube/müstahsil/ürün/ambalaj + kullanıcı ayrı ayrı yazılır', $hz['yuk'] === null && substr_count($hm, 'birincil SEBO eşlemesi yok') === 6 && str_contains($hm, 'Kullanıcınızın SEBO karşılığı yok'), $hm);
// SEBO kartları (köprü ucunun kart alımıyla) + eşlemeler
$seboKart = [
    'cari' => [['REF' => 102, 'KODU' => 'M102', 'ADI' => 'ÖRNEK MÜŞTERİ A.Ş.', 'TIP_REF' => 1, 'PASIF' => 0], ['REF' => 19, 'KODU' => 'U019', 'ADI' => 'ÜRETİCİ BİR', 'TIP_REF' => 2, 'PASIF' => 0],
               ['REF' => 20, 'KODU' => 'U020', 'ADI' => 'ESKİ ÜRETİCİ', 'TIP_REF' => 2, 'PASIF' => 0]],
    'stok' => [['REF' => 17, 'KODU' => 'NAR', 'ADI' => 'NAR', 'TIP_REF' => 1, 'PASIF' => 0]],
    'ambalaj' => [['REF' => 6, 'ADI' => 'PLASTİK KASA', 'AGIRLIK' => '0.34', 'PASIF' => 0]],
    'palet' => [['REF' => 13, 'ADI' => 'İHRACAT PALETİ', 'AGIRLIK' => '15.00', 'PASIF' => 0]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']],
    'kullanici' => [['USER_NAME' => 'SEBOKUL1  '], ['USER_NAME' => 'UZUNKULLANICI']],
];
foreach ($seboKart as $tur => $ham) sebo_kopru_kartlar($db, ['tur' => $tur, 'tam' => true, 'satirlar' => ajan_kart_satirlari($tur, $ham)]);
sebo_esleme_kaydet($db, 'cari', '102', (int)$cari['C00001'], true, '', 1);
sebo_esleme_kaydet($db, 'cari', '20', (int)$cari['C00002'], true, '', 1);
sebo_esleme_kaydet($db, 'cari', '19', (int)$cari['C00002'], false, '', 1);   // birincil DEĞİL → gönderimde kullanılmaz
sebo_esleme_kaydet($db, 'stok', '17', (int)$stok['S1'], true, '', 1);
sebo_esleme_kaydet($db, 'ambalaj', '6', (int)$stok['S2'], true, '', 1);
sebo_esleme_kaydet($db, 'palet', '13', (int)$stok['S3'], true, '', 1);
$hz = sebo_gonderim_hazirla($db, sebo_gonderim_fis_getir($db, $f1), 1, $ayarA);
ok('şube + kullanıcı eşlenmeden hâlâ gönderilemez (yalnız o iki eksik)', $hz['yuk'] === null && count($hz['hatalar']) === 2, implode(' | ', $hz['hatalar']));
sebo_esleme_kaydet($db, 'sube', '1', $depo, true, '', 1);
sebo_esleme_kaydet($db, 'kullanici', 'SEBOKUL1', 1, true, '', 1);
sebo_esleme_kaydet($db, 'kullanici', 'UZUNKULLANICI', 2, true, '', 1);
$hz = sebo_gonderim_hazirla($db, sebo_gonderim_fis_getir($db, $f1), 1, $ayarA);
ok('tam eşlemede yük: yalnız BİRİNCİL eşleme kullanılır (müstahsil 20, 19 değil); USER_NAME = eşlenen SEBO kullanıcısı', $hz['hatalar'] === [] && $hz['yuk']['detay'][0]['cari_ref'] === 20
    && $hz['yuk']['baslik']['cari_ref'] === 102 && $hz['yuk']['baslik']['user_name'] === 'SEBOKUL1' && $hz['yuk']['baslik']['user_act'] === 'Eklendi' && $hz['yuk']['detay'][0]['ambalaj_ref'] === 6, implode(' | ', $hz['hatalar']));
sebo_esleme_kaydet($db, 'cari', '19', (int)$cari['C00002'], true, '', 1);
ok('SEBO kullanıcı adı 10 karakteri aşarsa gönderilemez', in_array('SEBO kullanıcı adı 10 karakterden uzun.', sebo_gonderim_hazirla($db, sebo_gonderim_fis_getir($db, $f1), 2, $ayarA)['hatalar'], true));
$db->exec("UPDATE sebo_kartlar SET silindi = 1 WHERE tur = 'stok' AND sebo_anahtar = '17'");
ok('SEBO\'da silinmiş karta eşleme gönderimde kullanılmaz', str_contains(implode("\n", sebo_gonderim_hazirla($db, sebo_gonderim_fis_getir($db, $f1), 1, $ayarA)['hatalar']), 'ürün için birincil SEBO eşlemesi yok'));
$db->exec("UPDATE sebo_kartlar SET silindi = 0 WHERE tur = 'stok' AND sebo_anahtar = '17'");
$f3 = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form([], [['mustahsil_id' => (string)$cari['C00003'], 'stok_id' => (string)$stok['S1'], 'ambalaj_id' => (string)$stok['S2'], 'amb_dara' => '0.34', 'adet' => '1', 'darali' => '10', 'dara' => '1']])), 1);
ok('eşlenmemiş müstahsil tek satırda bile gönderimi durdurur', str_contains(implode("\n", sebo_gonderim_hazirla($db, sebo_gonderim_fis_getir($db, $f3), 1, $ayarA)['hatalar']), 'Satır 1 müstahsil için birincil SEBO eşlemesi yok'));

echo "\n=== 5. Gönder / geri al ===\n";
ok('gönderim KAPALI iken gönder reddedilir; kuyruğa iş girmez', str_contains((string)$hata(fn() => sebo_gonderim_gonder($db, $f1, 1)), 'kapalı') && (int)$tek('SELECT COUNT(*) FROM sebo_sync_jobs') === 0);
sebo_gonderim_ayar_kaydet($db, ['acik' => '1'], 1);
ok('eşlemesi eksik fiş açıkken de gönderilemez', str_contains((string)$hata(fn() => sebo_gonderim_gonder($db, $f3, 1)), 'Gönderilemez') && (int)$tek('SELECT COUNT(*) FROM sebo_sync_jobs') === 0);
$is1 = sebo_gonderim_gonder($db, $f1, 1);
$fis = sebo_gonderim_fis_getir($db, $f1)['fis'];
$job = sebo_gonderim_is($db, $is1);
ok('gönder: iş kuyrukta (mysql_to_sebo / palet_fisi), fiş gonderim_bekliyor, yük donduruldu, gonderim_no 1', $job['durum'] === SeboIsDurumu::KUYRUKTA && $job['yon'] === SeboYon::GONDERIM
    && $fis['durum'] === SeboKayitDurumu::GONDERIM_BEKLIYOR && (int)$fis['gonderim_no'] === 1 && (int)$fis['son_is_id'] === $is1 && json_decode((string)$fis['gonderim_yuku'], true)['baslik']['parti_no'] === 'TEST-PARTİ-Şİ');
ok('idempotency = modül:fiş:yük+gönderim no özeti', (bool)preg_match('/^palet_fisi:' . $f1 . ':[0-9a-f]{32}$/', (string)$job['idempotency']), (string)$job['idempotency']);
ok('audit: sebo_gonder (hedef db ile)', str_contains((string)$tek("SELECT new_values FROM audit_log WHERE action='sebo_gonder'"), 'ASYAFRESH_TEST.FDB'));
ok('kuyruktaki fiş düzeltilemez / silinemez / yeniden gönderilemez', $hata(fn() => sebo_gonderim_fis_kaydet($db, $f1, $g, 1)) !== null && $hata(fn() => sebo_gonderim_fis_sil($db, $f1, 1)) !== null
    && $hata(fn() => sebo_gonderim_gonder($db, $f1, 1)) !== null);
sebo_gonderim_geri_al($db, $f1, 1);
ok('geri al: iş iptal, fiş taslakta', sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::IPTAL && sebo_gonderim_fis_getir($db, $f1)['fis']['durum'] === SeboKayitDurumu::YEREL_TASLAK);
$is1 = sebo_gonderim_gonder($db, $f1, 1);
ok('yeniden gönder: yeni iş, gonderim_no 2, farklı idempotency', (int)sebo_gonderim_fis_getir($db, $f1)['fis']['gonderim_no'] === 2 && sebo_gonderim_is($db, $is1)['idempotency'] !== $job['idempotency']);

echo "\n=== 6. Köprü ucu (ajan istekleri) ===\n";
$anahtar = sebo_kopru_anahtar_uret($db, 1);
$istek = static function (array $veri) use ($db, $anahtar): array {
    $sayac = (int)$db->query('SELECT son_sayac FROM sebo_kopru WHERE id = 1')->fetchColumn() + 1;
    $z = time();
    $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    return sebo_kopru_istek($db, ['x-sebo-zaman' => (string)$z, 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => sebo_kopru_imza($anahtar, $z, $sayac, $govde)], $govde, $z, '127.0.0.1');
};
sebo_kopru_durum_ayarla($db, 'calis', false, 1);
$nb = $istek(['islem' => 'nabiz', 'surum' => '1.24.0', 'durum' => ['fb' => 'tamam', 'db' => 'ASYAFRESH.FDB']]);
ok('nabız: gönderim bilgisi (açık, hedef, 1 bekleyen); ajanın bağlı db adı saklanır', $nb['kod'] === 200 && $nb['yanit']['gonderim']['acik'] === true && $nb['yanit']['gonderim']['hedef_db'] === 'ASYAFRESH_TEST.FDB'
    && $nb['yanit']['gonderim']['bekleyen'] === 1 && sebo_gonderim_ajan_db($db) === 'ASYAFRESH.FDB', json_encode($nb['yanit']['gonderim'] ?? null));
$al = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH.FDB']);
ok('KİLİT: ajan CANLI SEBO\'ya bağlıyken (db ≠ hedef) iş verilmez', $al['kod'] === 200 && $al['yanit']['isler'] === [] && $al['yanit']['neden'] === 'hedef_db' && sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::KUYRUKTA);
$al = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB']);
ok('KİLİT: istek db\'si hedefle aynı ama nabızdaki db farklı → yine verilmez', $al['yanit']['isler'] === [] && $al['yanit']['neden'] === 'hedef_db');
$istek(['islem' => 'nabiz', 'surum' => '1.24.0', 'durum' => ['fb' => 'tamam', 'db' => 'asyafresh_test.fdb']]);
sebo_gonderim_ayar_kaydet($db, ['acik' => '0'], 1);
$al = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB']);
ok('KİLİT: anahtar kapalıyken iş verilmez (neden kapali)', $al['yanit']['isler'] === [] && $al['yanit']['neden'] === 'kapali');
sebo_gonderim_ayar_kaydet($db, ['acik' => '1'], 1);
$al = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB']);
$isA = $al['yanit']['isler'][0] ?? [];
ok('db eşleşince iş verilir: kip yaz, dondurulmuş yük; iş calisiyor (deneme 1), fiş gonderiliyor', count($al['yanit']['isler']) === 1 && ($isA['mod'] ?? '') === 'yaz' && ($isA['yuk']['baslik']['cari_ref'] ?? 0) === 102
    && sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::CALISIYOR && (int)sebo_gonderim_is($db, $is1)['deneme'] === 1 && sebo_gonderim_fis_getir($db, $f1)['fis']['durum'] === SeboKayitDurumu::GONDERILIYOR);
ok('aynı iş ikinci kez verilmez', $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB'])['yanit']['isler'] === []);
ok('ajan işi aldıktan sonra geri alınamaz', $hata(fn() => sebo_gonderim_geri_al($db, $f1, 1)) !== null);
$taban = ['is_id' => $isA['is_id'], 'idempotency' => $isA['idempotency']];
ok('rezerv: yanlış idempotency → 422', $istek(['islem' => 'gonderim_rezerv', 'is_id' => $isA['is_id'], 'idempotency' => str_repeat('0', 64), 'sebo_ref' => 5000, 'belge_no' => 11727])['kod'] === 422);
ok('rezerv: belge no sınır dışı → 422', $istek($taban + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5000, 'belge_no' => 1_000_000])['kod'] === 422);
$r = $istek($taban + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5000, 'belge_no' => 11727]);
ok('rezerv: REF + belge no INSERT\'ten önce işe ve fişe yazılır', $r['kod'] === 200 && sebo_gonderim_is($db, $is1)['sebo_ref'] == 5000 && (int)sebo_gonderim_fis_getir($db, $f1)['fis']['sebo_belge_no'] === 11727);
ok('ikinci rezerv reddedilir', $istek($taban + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5001, 'belge_no' => 11728])['kod'] === 422);
ok('sonuç: rezervle uyuşmayan REF reddedilir', $istek($taban + ['islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 5001, 'belge_no' => 11727, 'farklar' => []])['kod'] === 422);
$r = $istek($taban + ['islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 5000, 'belge_no' => 11727, 'farklar' => []]);
$fis = sebo_gonderim_fis_getir($db, $f1)['fis'];
ok('yazildi + fark yok → iş basarili, fiş esitlendi (SEBO REF 5000, belge 11727)', $r['kod'] === 200 && sebo_gonderim_is($db, $is1)['durum'] === SeboIsDurumu::BASARILI
    && $fis['durum'] === SeboKayitDurumu::ESITLENDI && (int)$fis['sebo_ref'] === 5000 && (int)$fis['sebo_belge_no'] === 11727 && $fis['esitlenme_zamani'] !== null);
ok('eşitlenmiş fiş düzeltilemez / silinemez / yeniden gönderilemez', $hata(fn() => sebo_gonderim_fis_kaydet($db, $f1, $g, 1)) !== null && $hata(fn() => sebo_gonderim_fis_sil($db, $f1, 1)) !== null && $hata(fn() => sebo_gonderim_gonder($db, $f1, 1)) !== null);
ok('aynı sonuç ikinci kez gelirse reddedilir (iş kapandı)', $istek($taban + ['islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 5000, 'belge_no' => 11727])['kod'] === 422);

// Fark → inceleme
$yeniFis = static fn(): int => sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form()), 1);
$alTek = static function () use ($istek): array { $a = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB'])['yanit']['isler']; return [$a[0] ?? [], count($a)]; };
$fF = $yeniFis(); sebo_gonderim_gonder($db, $fF, 1); [$j] = $alTek(); $tb = ['is_id' => $j['is_id'], 'idempotency' => $j['idempotency']];
$istek($tb + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5002, 'belge_no' => 11728]);
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 5002, 'belge_no' => 11728, 'farklar' => ['detay 1 SAFI: beklenen 574, SEBO 573']]);
ok('yazildi + fark → fiş inceleme_gerekli, fark mesajda', sebo_gonderim_fis_getir($db, $fF)['fis']['durum'] === SeboKayitDurumu::INCELEME_GEREKLI && str_contains((string)sebo_gonderim_fis_getir($db, $fF)['fis']['son_mesaj'], 'SAFI'));
ok('incelendi (REF var) → esitlendi; audit sebo_incelendi', sebo_gonderim_incelendi($db, $fF, 1) === SeboKayitDurumu::ESITLENDI && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE action='sebo_incelendi'") === 1);

// Hata → tekrar_dene → yeniden verilir
$fH = $yeniFis(); $isH = sebo_gonderim_gonder($db, $fH, 1); [$j] = $alTek(); $tb = ['is_id' => $j['is_id'], 'idempotency' => $j['idempotency']];
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'hata', 'kategori' => 'kilit', 'mesaj' => 'deadlock', 'yeniden' => true]);
ok('hata (yeniden denenebilir) → iş tekrar_dene, fiş gonderim_hatasi, REF temiz', sebo_gonderim_is($db, $isH)['durum'] === SeboIsDurumu::TEKRAR_DENE && sebo_gonderim_fis_getir($db, $fH)['fis']['durum'] === SeboKayitDurumu::GONDERIM_HATASI
    && sebo_gonderim_fis_getir($db, $fH)['fis']['sebo_ref'] === null);
ok('tekrar_dene bekleme süresi dolmadan verilmez', $alTek()[1] === 0);
$sql('UPDATE sebo_sync_jobs SET guncelleme = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 3600), $isH]);
[$j] = $alTek();
ok('süre dolunca aynı iş yeniden verilir (deneme 2); fiş hatası → bekliyor → gönderiliyor', ($j['is_id'] ?? 0) === $isH && (int)sebo_gonderim_is($db, $isH)['deneme'] === 2 && sebo_gonderim_fis_getir($db, $fH)['fis']['durum'] === SeboKayitDurumu::GONDERILIYOR);
$tb = ['is_id' => $j['is_id'], 'idempotency' => $j['idempotency']];
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'hata', 'kategori' => 'veri', 'mesaj' => 'kolon taştı', 'yeniden' => false]);
ok('kalıcı hata → iş kalici_hata; fiş gonderim_hatasi (düzeltilip yeniden gönderilebilir)', sebo_gonderim_is($db, $isH)['durum'] === SeboIsDurumu::KALICI_HATA && sebo_gonderim_duzenlenebilir(sebo_gonderim_fis_getir($db, $fH)['fis']));

// Hatalı fiş + bekleyen yeniden deneme: düzeltince eski iş iptal (eski yük gönderilmesin)
$fE = $yeniFis(); $isE = sebo_gonderim_gonder($db, $fE, 1); [$j] = $alTek();
$istek(['is_id' => $j['is_id'], 'idempotency' => $j['idempotency'], 'islem' => 'gonderim_sonuc', 'sonuc' => 'hata', 'kategori' => 'ag', 'mesaj' => 'x', 'yeniden' => true]);
sebo_gonderim_fis_kaydet($db, $fE, sebo_gonderim_girdi($form(['aciklama' => 'yeni içerik'])), 1);
ok('tekrar_dene bekleyen hatalı fiş düzeltilince: eski iş iptal, fiş taslağa döner', sebo_gonderim_is($db, $isE)['durum'] === SeboIsDurumu::IPTAL && sebo_gonderim_fis_getir($db, $fE)['fis']['durum'] === SeboKayitDurumu::YEREL_TASLAK);
$isE2 = sebo_gonderim_gonder($db, $fE, 1);
ok('kuyruktaki fiş silinemez (fiş duruyor, iş kuyrukta)', $hata(fn() => sebo_gonderim_fis_sil($db, $fE, 1)) !== null && sebo_gonderim_fis_getir($db, $fE) !== null && sebo_gonderim_is($db, $isE2)['durum'] === SeboIsDurumu::KUYRUKTA);
sebo_gonderim_geri_al($db, $fE, 1);
sebo_gonderim_fis_sil($db, $fE, 1);
ok('geri alınıp silinen fişin işi iptal kalır, ajan almaz', sebo_gonderim_is($db, $isE2)['durum'] === SeboIsDurumu::IPTAL && $alTek()[1] === 0);

// Belirsiz → kontrol
$fB = $yeniFis(); $isB = sebo_gonderim_gonder($db, $fB, 1); [$j] = $alTek(); $tb = ['is_id' => $j['is_id'], 'idempotency' => $j['idempotency']];
ok('REF ayrılmadan belirsiz bildirilemez', $istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'belirsiz', 'mesaj' => 'x'])['kod'] === 422);
$istek($tb + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5010, 'belge_no' => 11730]);
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'belirsiz', 'mesaj' => 'bağlantı koptu']);
ok('belirsiz: iş belirsiz, fiş gonderiliyor kalır (yeniden YAZILMAZ)', sebo_gonderim_is($db, $isB)['durum'] === SeboIsDurumu::BELIRSIZ && sebo_gonderim_fis_getir($db, $fB)['fis']['durum'] === SeboKayitDurumu::GONDERILIYOR);
[$j, $say] = $alTek();
ok('belirsiz iş yalnız KONTROL kipinde verilir (REF 5010 ile aranır)', $say === 1 && $j['mod'] === 'kontrol' && $j['sebo_ref'] === 5010 && $j['sebo_belge_no'] === 11730);
ok('kontrol işi için hata/belirsiz bildirilemez (yalnız yazildi/yok)', $istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'hata', 'mesaj' => 'x'])['kod'] === 422);
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'yok']);
ok('kontrol: REF SEBO\'da yok → iş kalici_hata, fiş gonderim_hatasi (REF temizlendi, yeniden gönderilebilir)', sebo_gonderim_is($db, $isB)['durum'] === SeboIsDurumu::KALICI_HATA
    && sebo_gonderim_fis_getir($db, $fB)['fis']['durum'] === SeboKayitDurumu::GONDERIM_HATASI && sebo_gonderim_fis_getir($db, $fB)['fis']['sebo_ref'] === null);
$fB2 = $yeniFis(); $isB2 = sebo_gonderim_gonder($db, $fB2, 1); [$j] = $alTek(); $tb = ['is_id' => $j['is_id'], 'idempotency' => $j['idempotency']];
$istek($tb + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5011, 'belge_no' => 11731]);
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'belirsiz', 'mesaj' => 'x']);
$alTek();
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 5011, 'belge_no' => 11731, 'farklar' => []]);
ok('kontrol: REF SEBO\'da bulundu → basarili + esitlendi', sebo_gonderim_is($db, $isB2)['durum'] === SeboIsDurumu::BASARILI && sebo_gonderim_fis_getir($db, $fB2)['fis']['durum'] === SeboKayitDurumu::ESITLENDI);

// Bayat (yanıtı kaybolmuş) işler
$fS1 = $yeniFis(); $isS1 = sebo_gonderim_gonder($db, $fS1, 1); $alTek();
$fS2 = $yeniFis(); $isS2 = sebo_gonderim_gonder($db, $fS2, 1); [$j] = $alTek();
$istek(['is_id' => $j['is_id'], 'idempotency' => $j['idempotency'], 'islem' => 'gonderim_rezerv', 'sebo_ref' => 5020, 'belge_no' => 11740]);
$sql('UPDATE sebo_sync_jobs SET kilit_zamani = ? WHERE id IN (?, ?)', [date('Y-m-d H:i:s', time() - SEBO_GONDERIM_KILIT_SN - 60), $isS1, $isS2]);
[$j, $say] = $alTek();
ok('bayat iş, REF ayrılmamış → tekrar_dene (fiş gonderim_hatasi; hiçbir şey yazılmamıştır)', sebo_gonderim_is($db, $isS1)['durum'] === SeboIsDurumu::TEKRAR_DENE && sebo_gonderim_fis_getir($db, $fS1)['fis']['durum'] === SeboKayitDurumu::GONDERIM_HATASI);
ok('bayat iş, REF ayrılmış → belirsiz → aynı turda kontrol kipinde verilir (yeniden yazılmaz)', sebo_gonderim_is($db, $isS2)['durum'] === SeboIsDurumu::BELIRSIZ && $say === 1 && $j['mod'] === 'kontrol' && $j['sebo_ref'] === 5020);
$istek(['is_id' => $j['is_id'], 'idempotency' => $j['idempotency'], 'islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 5020, 'belge_no' => 11740, 'farklar' => []]);
sebo_gonderim_geri_al($db, $fS1, 1);
ok('bekleyen yeniden deneme geri alınabilir (gonderim_hatasi → taslak, iş iptal)', sebo_gonderim_is($db, $isS1)['durum'] === SeboIsDurumu::IPTAL && sebo_gonderim_fis_getir($db, $fS1)['fis']['durum'] === SeboKayitDurumu::YEREL_TASLAK);
ok('başka modülün / yönün işi gönderim ucunda bulunmaz', (function () use ($db, $sql, $istek): bool {
    $sql("INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, olusturma, guncelleme) VALUES ('mysql_to_sebo', 'cari', 1, ?, 'calisiyor', 1, ?, ?)", [str_repeat('a', 64), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
    $id = (int)$db->lastInsertId();
    return $istek(['islem' => 'gonderim_rezerv', 'is_id' => $id, 'idempotency' => str_repeat('a', 64), 'sebo_ref' => 1, 'belge_no' => 1])['kod'] === 422;
})());
ok('nabız: bekleyen sayısı (kuyrukta/tekrar_dene/belirsiz/calisiyor) — şu an 0', sebo_gonderim_nabiz($db)['bekleyen'] === 0, json_encode(sebo_gonderim_nabiz($db)));
// Anahtar KAPATILINCA belirsiz iş askıda kalmaz: nabız 'kontrol' sayar, ajan yalnız kontrol kipinde alır (yeni yazma YOK).
$fK = $yeniFis(); $isK = sebo_gonderim_gonder($db, $fK, 1); [$j] = $alTek(); $tb = ['is_id' => $j['is_id'], 'idempotency' => $j['idempotency']];
$istek($tb + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5030, 'belge_no' => 11750]);
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'belirsiz', 'mesaj' => 'koptu']);
$fY = $yeniFis(); $isY = sebo_gonderim_gonder($db, $fY, 1);   // kuyrukta bekleyen yeni yazma
sebo_gonderim_ayar_kaydet($db, ['acik' => '0'], 1);
$nb = sebo_gonderim_nabiz($db);
ok('anahtar kapalı: nabız acik=false ama kontrol=1 ve hedef_db verilir (belirsiz iş çözülsün)', $nb['acik'] === false && $nb['kontrol'] === 1 && $nb['hedef_db'] === 'ASYAFRESH_TEST.FDB', json_encode($nb));
[$j, $say] = $alTek();
ok('anahtar kapalı: belirsiz iş KONTROL kipinde verilir; kuyruktaki yeni yazma VERİLMEZ', $say === 1 && ($j['mod'] ?? '') === 'kontrol' && ($j['sebo_ref'] ?? 0) === 5030
    && sebo_gonderim_is($db, $isY)['durum'] === SeboIsDurumu::KUYRUKTA);
$istek(['is_id' => $j['is_id'], 'idempotency' => $j['idempotency'], 'islem' => 'gonderim_sonuc', 'sonuc' => 'yazildi', 'sebo_ref' => 5030, 'belge_no' => 11750, 'farklar' => []]);
ok('anahtar kapalı: kontrol sonucu işlenir (basarili + esitlendi); sonra iş kalmaz → neden kapali', sebo_gonderim_is($db, $isK)['durum'] === SeboIsDurumu::BASARILI
    && sebo_gonderim_fis_getir($db, $fK)['fis']['durum'] === SeboKayitDurumu::ESITLENDI
    && ($a = $istek(['islem' => 'gonderim_al', 'db' => 'ASYAFRESH_TEST.FDB'])['yanit'])['isler'] === [] && $a['neden'] === 'kapali');
ok('anahtar kapalı: kontrol yokken nabız hedef_db vermez', sebo_gonderim_nabiz($db)['kontrol'] === 0 && sebo_gonderim_nabiz($db)['hedef_db'] === '');
sebo_gonderim_ayar_kaydet($db, ['acik' => '1'], 1);
sebo_gonderim_geri_al($db, $fY, 1);
// Yükü bulunamayan belirsiz iş her turda yeniden verilmez: kalıcı hata + fiş incelemeye.
$fN = $yeniFis(); $isN = sebo_gonderim_gonder($db, $fN, 1); [$j] = $alTek(); $tb = ['is_id' => $j['is_id'], 'idempotency' => $j['idempotency']];
$istek($tb + ['islem' => 'gonderim_rezerv', 'sebo_ref' => 5031, 'belge_no' => 11751]);
$istek($tb + ['islem' => 'gonderim_sonuc', 'sonuc' => 'belirsiz', 'mesaj' => 'koptu']);
$sql('UPDATE sebo_gonderim_fisleri SET gonderim_yuku = NULL WHERE id = ?', [$fN]);
[, $say] = $alTek();
ok('yükü olmayan belirsiz iş: verilmez, iş kalici_hata, fiş inceleme_gerekli (REF mesajda)', $say === 0 && sebo_gonderim_is($db, $isN)['durum'] === SeboIsDurumu::KALICI_HATA
    && sebo_gonderim_fis_getir($db, $fN)['fis']['durum'] === SeboKayitDurumu::INCELEME_GEREKLI && str_contains((string)sebo_gonderim_fis_getir($db, $fN)['fis']['son_mesaj'], '5031'));
ok('köprü ucu: InvalidArgumentException yarım işlemi geri alır (dispatcher rollBack)', str_contains((string)file_get_contents(__DIR__ . '/../config/sebo_kopru_core.php'),
    "catch (InvalidArgumentException \$e) {\n        if (\$pdo->inTransaction()) \$pdo->rollBack();"));
ok('ajan durumu beyaz listesi: db adı yalnız dosya adı (yol atılır, geçersiz karakterli ad saklanmaz)', (sebo_kopru_ajan_durum_temizle(['db' => 'C:\\SEBO\\../X.FDB'])['db'] ?? '') === 'X.FDB'
    && !isset(sebo_kopru_ajan_durum_temizle(['db' => 'A B;.FDB'])['db'])
    && (sebo_kopru_ajan_durum_temizle(['db' => 'A_B-1.FDB'])['db'] ?? '') === 'A_B-1.FDB');

echo "\n=== 7. Yetki kapıları ===\n";
$CSRF = 'test-csrf-belirteci';
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;
$sayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'sebo_gonderim.php']);
$uc = static fn(array $post, array $s = []) => cari_t_istek($s + ['dosya' => 'sebo_gonderim_kaydet.php', 'post' => $post + ['csrf' => $CSRF]]);
$r = $sayfa(['admin' => true]);
ok('yönetici: liste açılır (durum şeridi, Ayarlar sekmesi, hedef db)', $r['hata'] === null && str_contains($r['govde'], 'SEBO Gönderim') && str_contains($r['govde'], 'ASYAFRESH_TEST.FDB') && str_contains($r['govde'], 'Ayarlar'), (string)$r['hata']);
$r = $sayfa(['admin' => true, 'get' => ['sekme' => 'form', 'id' => (string)$f1]]);
ok('yönetici: eşitlenmiş fiş salt okunur açılır (SEBO REF + belge no görünür)', $r['hata'] === null && str_contains($r['govde'], '11727') && str_contains($r['govde'], '5000'), (string)$r['hata']);
$r = $sayfa(['admin' => true, 'get' => ['sekme' => 'form']]);
ok('yönetici: yeni taslak formu yalnız eşlenmiş kartları sunar (eşlenmemiş müstahsil yok)', $r['hata'] === null && str_contains($r['govde'], 'ÜRETİCİ BİR') && !str_contains($r['govde'], 'EŞLENMEMİŞ ÜRETİCİ'), (string)$r['hata']);
$r = $sayfa(['admin' => true, 'get' => ['sekme' => 'ayar']]);
ok('yönetici: ayar sekmesi', $r['hata'] === null && str_contains($r['govde'], 'name="hedef_db"'), (string)$r['hata']);
$ilgisiz = ['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit',
            'muhasebe.sebo_palet_fisleri.read', 'muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.create', 'muhasebe.cari.read', 'muhasebe.stok_kartlari.read'];
ok('ilgisiz izinli rol (SEBO Eşleme/Palet Fişleri/users.admin …): sayfa KAPALI', $yasak($sayfa(['admin' => false, 'perms' => $ilgisiz])));
ok('ilgisiz izinli rol: kaydet ucu KAPALI', $yasak($uc(['islem' => 'kaydet'] + $form(), ['admin' => false, 'perms' => $ilgisiz])));
$okur = ['muhasebe.sebo_gonderim.read'];
$r = $sayfa(['admin' => false, 'perms' => $okur, 'get' => ['sekme' => 'form', 'id' => (string)$fS1]]);
ok('yalnız read: sayfa açılır; Ayarlar sekmesi YOK, gönder/kaydet düğmesi YOK', $r['hata'] === null && !str_contains($r['govde'], 'sekme=ayar') && !str_contains($r['govde'], 'value="gonder"') && !str_contains($r['govde'], 'value="kaydet"'),
    (string)$r['hata'] . ' ' . json_encode([str_contains($r['govde'], 'sekme=ayar'), str_contains($r['govde'], 'value="gonder"'), str_contains($r['govde'], 'value="kaydet"')]));
ok('yalnız read: ayar sekmesi istenince liste döner (ayar formu yok)', !str_contains($sayfa(['admin' => false, 'perms' => $okur, 'get' => ['sekme' => 'ayar']])['govde'], 'name="hedef_db"'));
ok('yalnız read: kaydet / sil / gönder / ayar uçları 403', $yasak($uc(['islem' => 'kaydet'] + $form(), ['admin' => false, 'perms' => $okur])) && $yasak($uc(['islem' => 'sil', 'id' => (string)$fS1], ['admin' => false, 'perms' => $okur]))
    && $yasak($uc(['islem' => 'gonder', 'id' => (string)$fS1], ['admin' => false, 'perms' => $okur])) && $yasak($uc(['islem' => 'ayar', 'acik' => '0'], ['admin' => false, 'perms' => $okur])));
$yazar = ['muhasebe.sebo_gonderim.read', 'muhasebe.sebo_gonderim.create', 'muhasebe.sebo_gonderim.edit', 'muhasebe.sebo_gonderim.delete'];
$once = (int)$tek('SELECT COUNT(*) FROM sebo_gonderim_fisleri');
$r = $uc(['islem' => 'kaydet'] + $form(), ['admin' => false, 'perms' => $yazar]);
ok('read+create: taslak eklenir (303)', $r['hata'] === null && (int)$tek('SELECT COUNT(*) FROM sebo_gonderim_fisleri') === $once + 1 && ($r['flash']['type'] ?? '') === 'success', json_encode([$r['hata'], $r['flash']]));
ok('taslak yetkisi gönderme yetkisi DEĞİL (gonder 403)', $yasak($uc(['islem' => 'gonder', 'id' => (string)$fS1], ['admin' => false, 'perms' => $yazar])));
$gonderen = ['muhasebe.sebo_gonderim.read', 'ui.sebo.gonder'];
$r = $uc(['islem' => 'gonder', 'id' => (string)$fS1], ['admin' => false, 'perms' => $gonderen]);
ok('read + ui.sebo.gonder: gönder çalışır', $r['hata'] === null && ($r['flash']['type'] ?? '') === 'success' && sebo_gonderim_fis_getir($db, $fS1)['fis']['durum'] === SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode([$r['hata'], $r['flash']]));
ok('içerik anahtarı tek başına (sayfa read yok) gönderemez', $yasak($uc(['islem' => 'geri_al', 'id' => (string)$fS1], ['admin' => false, 'perms' => ['ui.sebo.gonder']])));
ok('ayar: yetkili gönderen de olsa yalnız YÖNETİCİ', $yasak($uc(['islem' => 'ayar', 'acik' => '0'], ['admin' => false, 'perms' => array_merge($gonderen, $yazar, ['users.admin'])])) && sebo_gonderim_acik($db));
$r = $uc(['islem' => 'ayar', 'acik' => '0', 'hedef_db' => 'ASYAFRESH_TEST.FDB', 'user_act' => 'Eklendi', 'belge_kapsam' => 'sube'], ['admin' => true]);
ok('yönetici: ayar kaydedilir (kapattı)', ($r['flash']['type'] ?? '') === 'success' && !sebo_gonderim_acik($db), json_encode($r['flash']));
sebo_gonderim_ayar_kaydet($db, ['acik' => '1'], 1);
ok('kaydet ucuna GET → 405', cari_t_istek(['dosya' => 'sebo_gonderim_kaydet.php', 'admin' => true])['kod'] === 405);
$r = cari_t_istek(['dosya' => 'sebo_gonderim_kaydet.php', 'admin' => true, 'post' => ['islem' => 'ayar', 'acik' => '0']]);
ok('CSRF belirteci yoksa reddedilir (ayar değişmez)', $r['kod'] === 403 || str_contains((string)$r['hata'], 'csrf') || str_contains((string)$r['govde'], 'CSRF'));
ok('CSRF reddinde ayar açık kaldı', sebo_gonderim_acik($db));
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'records.delete', 'reports.read', 'reports.export', 'users.admin', 'stok.read', 'stok.write', 'siparis.read', 'siparis.write', 'muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit']);
$helpers = (string)file_get_contents($ROOT . '/config/helpers.php');
ok('VARSAYILAN KAPALI: eski izinlerden türetilmez, kurulum tohumunda yok', !array_filter($genis, fn($p) => str_contains($p, 'sebo_gonderim')) && !str_contains($helpers, "'muhasebe.sebo_gonderim") && !str_contains($helpers, "'ui.sebo_gonderim"));
$oge = role_content_flat()['ui.sebo.gonder'] ?? null;
ok('içerik anahtarı katalogda: since = 0 (eski rollere açılmaz), ön koşul sayfa read', $oge !== null && (int)$oge['since'] === 0 && $oge['gerek'] === ['muhasebe.sebo_gonderim.read']);
ok('role_content_expand eski role (sayfa read\'li, sürüm 0) gönder anahtarını AÇMAZ', !in_array('ui.sebo.gonder', role_content_expand(['muhasebe.sebo_gonderim.read'], 0), true));
ok('Roller kataloğu: sayfa Gör + Ekle/Düzenle/Sil', isset(muhasebe_rol_katalog()['muhasebe.sebo_gonderim.read'], muhasebe_rol_katalog()['muhasebe.sebo_gonderim.create'], muhasebe_rol_katalog()['muhasebe.sebo_gonderim.delete']));
ok('menü: SEBO grubunda SEBO Gönderim (v654: Operasyon\'dan ayrıldı)', isset(nav_muhasebe_gruplari()['sebo'][2]['sebo_gonderim.php']) && !isset(nav_muhasebe_gruplari()['operasyon_fis'][2]['sebo_gonderim.php']));

echo "\n=== 8. Ajan uçtan uca — GERÇEK (sentetik) Firebird'e yazma ===\n";
$isql = trim((string)shell_exec('command -v isql-fb || command -v isql 2>/dev/null'));
if (!SeboPdoOkuyucu::surucuVar() || $isql === '') {
    echo "  ATLANDI: pdo_firebird / isql-fb yok (yalnız bu bölüm).\n";
} else {
    $GEC = sys_get_temp_dir() . '/sebo_gonderim_fb_' . getmypid() . '_' . bin2hex(random_bytes(3));
    mkdir($GEC, 0700, true);
    register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });
    $fdb = $GEC . '/SEBO_DENEME.FDB';
    // Gerçek SEBO şemasının aynası (sebo_firebird_sentetik_smoke 'ayna' ile aynı kolonlar/tetikleyiciler; veri uydurma).
    $ddl = "CREATE DATABASE '$fdb' DEFAULT CHARACTER SET WIN1254;\nCREATE GENERATOR GEN_IHRACATPALET;\nCREATE GENERATOR GEN_IHRACATPALETDETAY;\nCREATE GENERATOR GEN_GUNCE_ID;\n"
        . "SET GENERATOR GEN_IHRACATPALET TO 12073;\nSET GENERATOR GEN_IHRACATPALETDETAY TO 12110;\nSET GENERATOR GEN_GUNCE_ID TO 500;\n"
        . "CREATE TABLE GUNCE (REF INTEGER NOT NULL PRIMARY KEY, BELGE_TIPI VARCHAR(4), BELGE_REF INTEGER, USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP);\n"
        . "CREATE TABLE PARAMS (REF INTEGER NOT NULL PRIMARY KEY, ADI VARCHAR(40), SUBE SMALLINT, DEGER VARCHAR(100));\n"
        . "INSERT INTO PARAMS VALUES (1, 'PALET_FISI_NO', 1, '11727');\nINSERT INTO PARAMS VALUES (2, 'PALET_FISI_NO', 7, '1');\nCOMMIT;\n"
        . "CREATE TABLE IHRACATPALET (REF INTEGER NOT NULL PRIMARY KEY, TARIH DATE, BELGE_NO NUMERIC(6,0), PARTI_NO VARCHAR(20),"
        . " CARI_REF INTEGER, PALET_REF INTEGER, PLT_DARA NUMERIC(12,4), ACIKLAMA VARCHAR(80), YUKLEME_REF INTEGER, SUBE_REF INTEGER,"
        . " USER_NAME CHAR(10), USER_ACT CHAR(10), USER_TIME TIMESTAMP, TRN_SUBE_REF INTEGER, ACIKLAMA2 VARCHAR(80));\n"
        . "CREATE TABLE IHRACATPALETDETAY (REF INTEGER NOT NULL PRIMARY KEY, BELGE_REF INTEGER, CARI_REF INTEGER, STOK_REF INTEGER,"
        . " AMBALAJ_REF INTEGER, AMB_DARA NUMERIC(10,2), ADET NUMERIC(6,0), DARALI NUMERIC(12,4), DARA NUMERIC(12,4), SAFI NUMERIC(12,4));\n"
        . "SET TERM ^ ;\n"
        . "CREATE TRIGGER IHRACATPALET_BI FOR IHRACATPALET ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_IHRACATPALET, 1); END^\n"
        . "CREATE TRIGGER IHRACATPALETDETAY_BI FOR IHRACATPALETDETAY ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_IHRACATPALETDETAY, 1); END^\n"
        // SEBO'daki gibi: GUNCE_BI üreteçten REF verir, IHRACATPALET_AI0 → GUNCE_KAYIT 'PF' satırı yazar.
        . "CREATE TRIGGER GUNCE_BI FOR GUNCE ACTIVE BEFORE INSERT POSITION 0 AS BEGIN IF (NEW.REF IS NULL) THEN NEW.REF = GEN_ID(GEN_GUNCE_ID, 1); END^\n"
        . "CREATE PROCEDURE GUNCE_KAYIT (TIP VARCHAR(4), BREF INTEGER, UN CHAR(10), UA CHAR(10), UT TIMESTAMP) AS BEGIN"
        . " INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (:TIP, :BREF, :UN, :UA, :UT); END^\n"
        . "CREATE TRIGGER IHRACATPALET_AI0 FOR IHRACATPALET ACTIVE AFTER INSERT POSITION 0 AS BEGIN"
        . " EXECUTE PROCEDURE GUNCE_KAYIT('PF', NEW.REF, NEW.USER_NAME, 'Eklendi', NEW.USER_TIME); END^\n"
        . "SET TERM ; ^\n"
        . "INSERT INTO GUNCE (REF, BELGE_TIPI, BELGE_REF) VALUES (500, 'PF', 12073);\n"
        . "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, SUBE_REF, USER_NAME, USER_ACT, USER_TIME, ACIKLAMA2)"
        . " VALUES (12073, '2026-12-11', 11726, 'MEVCUT', 102, 13, 15, '', 1, 'SEBOKUL1', 'Degişti', '2026-12-11 21:12:36', '');\n"
        // Aynı şubede başka şubeden aktarılmış (TRN_SUBE_REF dolu) daha büyük belge no: şube kapsamında sayılmaz.
        . "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, SUBE_REF, TRN_SUBE_REF) VALUES (200, '2026-10-07', 90000, 1, 3);\n"
        . "INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, SUBE_REF) VALUES (300, '2026-10-07', 50000, 2);\n"
        . "INSERT INTO IHRACATPALETDETAY VALUES (12110, 12073, 19, 17, 6, 0.34, 160, 643, 69, 574);\nCOMMIT;\n";
    file_put_contents($GEC . '/kur.sql', $ddl);
    $cikti = (string)shell_exec(escapeshellarg($isql) . ' -q -ch UTF8 -i ' . escapeshellarg($GEC . '/kur.sql') . ' 2>&1');
    $fbAyar = ['host' => '', 'port' => '3050', 'db' => $fdb, 'user' => 'SYSDBA', 'pass' => 'x', 'role' => '', 'charset' => 'UTF8', 'kaynak_charset' => '', 'palet_detay_bag' => ''];
    $oku = new SeboPdoOkuyucu($fbAyar);
    $basSay = static function () use ($oku): int { $oku->tazele(); return count($oku->paletBasliklarAralik(0, 1000)); };
    ok('sentetik veritabanı kuruldu (3 başlık)', is_file($fdb) && $basSay() === 3, $cikti);

    /** Test kaynağı: kartlar/kullanım sitedeki eşlemelerle tutarlı sabit liste; palet fişleri GERÇEK Firebird okuyucusundan (GUNCE yok → 0). */
    $kaynak = new class($oku, $seboKart) implements SeboKartKaynagi, SeboPaletKaynagi, SeboTazelenebilir {
        public int $tazeleSay = 0;
        public function __construct(private SeboPdoOkuyucu $o, private array $kart) {}
        public function tazele(): void { $this->tazeleSay++; $this->o->tazele(); }
        public function kartHam(string $tur): array { return $this->kart[$tur] ?? []; }
        public function kullanimHam(): array { return []; }
        public function gunceSonRef(): int { return 0; }
        public function paletGunce(int $sonra, int $limit): array { return []; }
        public function paletBasliklarAralik(int $sonra, int $limit): array { return $this->o->paletBasliklarAralik($sonra, $limit); }
        public function paletBasliklarRef(array $refler): array { return $this->o->paletBasliklarRef($refler); }
        public function paletDetaylar(array $belgeRefler): array { return $this->o->paletDetaylar($belgeRefler); }
    };
    $durumDosyasi = $GEC . '/durum.json';
    $engel = '';   // 'gonderim_rezerv' / 'gonderim_sonuc' → o istek siteye ULAŞMAZ (ağ kesintisi benzetimi)
    $tasima = static function (string $govde, array $baslik) use ($db, &$engel): array {
        $v = json_decode($govde, true);
        if ($engel !== '' && ($v['islem'] ?? '') === $engel) return ['kod' => 0, 'govde' => ''];
        $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, time(), '10.0.0.5');
        return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
    };
    $loglar = [];
    $ajan = new KopruAjani($anahtar, $kaynak, $tasima, new AjanDurum($durumDosyasi), null, static function (string $m) use (&$loglar): void { $loglar[] = $m; },
        SeboPaletYazici::dbAdi($fbAyar), static fn(): SeboPaletYazici => new SeboPaletYazici($fbAyar));
    ok('ajan sürümü 1.24.0, bağlı db adı yalnız dosya adı', SEBO_AJAN_SURUM === '1.24.0' && SeboPaletYazici::dbAdi($fbAyar) === 'SEBO_DENEME.FDB');

    // Önceki bölümlerden kalan bekleyen işleri temizle; yeni, gerçek içerikli fiş.
    $sql("UPDATE sebo_sync_jobs SET durum = 'iptal' WHERE durum IN ('kuyrukta', 'tekrar_dene')");
    $fG = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'ŞĞÜİÖÇ-ıi 2026', 'aciklama' => 'ilk gerçek yazım'], [
        ['mustahsil_id' => (string)$cari['C00002'], 'stok_id' => (string)$stok['S1'], 'ambalaj_id' => (string)$stok['S2'], 'amb_dara' => '0,34', 'adet' => '160', 'darali' => '643', 'dara' => '69,4'],
        ['mustahsil_id' => (string)$cari['C00002'], 'stok_id' => (string)$stok['S1'], 'ambalaj_id' => (string)$stok['S2'], 'amb_dara' => '0.34', 'adet' => '10', 'darali' => '50.5', 'dara' => '3.4'],
    ])), 1);
    $isG = sebo_gonderim_gonder($db, $fG, 1);
    sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'ASYAFRESH.FDB'], 1);   // yanlış hedef: canlı veritabanı adı
    $t = $ajan->tur();
    ok('KİLİT (ajan): hedef ≠ bağlı veritabanı → YAZILMAZ (Firebird\'de başlık sayısı aynı, iş kuyrukta)', ($t['ozet']['gonderim'] ?? '') === 'hedef_db_farkli' && $basSay() === 3
        && sebo_gonderim_is($db, $isG)['durum'] === SeboIsDurumu::KUYRUKTA, json_encode($t['ozet']));
    ok('palet aynası aynı turda okundu (3 başlık)', str_starts_with((string)($t['ozet']['palet'] ?? ''), 'tam 3'), (string)($t['ozet']['palet'] ?? ''));
    sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'sebo_deneme.fdb'], 1);
    $t = $ajan->tur();
    $fis = sebo_gonderim_fis_getir($db, $fG)['fis'];
    ok('hedef = bağlı veritabanı → ajan yazdı; tekrar okuma eşit → fiş esitlendi, iş basarili', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1' && $fis['durum'] === SeboKayitDurumu::ESITLENDI
        && sebo_gonderim_is($db, $isG)['durum'] === SeboIsDurumu::BASARILI, json_encode([$t['ozet'], $fis['son_mesaj'], $loglar], JSON_UNESCAPED_UNICODE));
    ok('BELGE_NO = şubedeki son belge + 1 (TRN_SUBE_REF dolu ve başka şube sayılmaz) = 11727; REF üreteçten (12074)', (int)$fis['sebo_belge_no'] === 11727 && (int)$fis['sebo_ref'] === 12074);
    $b = $oku->paletBasliklarRef([12074])[0] ?? [];
    $d = $oku->paletDetaylar([12074]);
    ok('Firebird\'de başlık: Türkçe metin bozulmadan (tr BÜYÜK HARF: ı→I, i→İ), müşteri/palet/şube SEBO REF\'leri, USER_NAME/USER_ACT, YUKLEME_REF/TRN_SUBE_REF boş',
        trim((string)($b['PARTI_NO'] ?? '')) === 'ŞĞÜİÖÇ-Iİ 2026' && trim((string)($b['ACIKLAMA'] ?? '')) === 'İLK GERÇEK YAZIM' && (int)($b['CARI_REF'] ?? 0) === 102 && (int)($b['PALET_REF'] ?? 0) === 13
        && (int)($b['SUBE_REF'] ?? 0) === 1 && trim((string)($b['USER_NAME'] ?? '')) === 'SEBOKUL1' && trim((string)($b['USER_ACT'] ?? '')) === 'Eklendi'
        && ($b['YUKLEME_REF'] ?? null) === null && ($b['TRN_SUBE_REF'] ?? null) === null && ($b['USER_TIME'] ?? '') !== '', json_encode($b, JSON_UNESCAPED_UNICODE));
    ok('Firebird\'de 2 detay: müstahsil = BİRİNCİL eşleme (19), safi = daralı − dara (573.6 / 47.1)', count($d) === 2 && (int)$d[0]['CARI_REF'] === 19 && abs((float)$d[0]['SAFI'] - 573.6) < 0.0001
        && abs((float)$d[1]['SAFI'] - 47.1) < 0.0001 && (int)$d[0]['BAG'] === 12074, json_encode($d));
    ok('ajan her turda ve tekrar okumadan önce okuyucuyu tazeler (PHP 8.3 pdo_firebird eski anlık görüntüde kalır)', $kaynak->tazeleSay >= 3, (string)$kaynak->tazeleSay);
    ok('ajan günlüğünde belge no + REF, sır yok', (bool)array_filter($loglar, fn($m) => str_contains($m, 'belge no 11727, REF 12074')) && !array_filter($loglar, fn($m) => str_contains($m, $anahtar)));

    // Rezerv siteye ulaşmazsa: Firebird transaction geri alınır (hiçbir şey yazılmaz), iş zaman aşımında yeniden denenir.
    $fR = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'REZERV-YOK'])), 1);
    $isR = sebo_gonderim_gonder($db, $fR, 1);
    $engel = 'gonderim_rezerv';
    $t = $ajan->tur();
    $engel = '';
    ok('rezerv ulaşmadı → YAZILMADI (Firebird\'de 4 başlık kaldı), iş calisiyor + REF yok', ($t['ozet']['gonderim'] ?? '') === 'rezerv_yok 1' && $basSay() === 4
        && sebo_gonderim_is($db, $isR)['durum'] === SeboIsDurumu::CALISIYOR && sebo_gonderim_is($db, $isR)['sebo_ref'] === null, json_encode($t['ozet']));
    $sql('UPDATE sebo_sync_jobs SET kilit_zamani = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - SEBO_GONDERIM_KILIT_SN - 60), $isR]);
    $t = $ajan->tur();   // bayat → tekrar_dene (bekleme süresi dolmadı → bu tur verilmez)
    $sql('UPDATE sebo_sync_jobs SET guncelleme = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 3600), $isR]);
    $t = $ajan->tur();
    $fis = sebo_gonderim_fis_getir($db, $fR)['fis'];
    ok('zaman aşımı → tekrar_dene → sonraki turda yazıldı: belge 11728, iş deneme 2', $fis['durum'] === SeboKayitDurumu::ESITLENDI && (int)$fis['sebo_belge_no'] === 11728
        && (int)sebo_gonderim_is($db, $isR)['deneme'] === 2 && $basSay() === 5, json_encode([$t['ozet'], $fis['son_mesaj']], JSON_UNESCAPED_UNICODE));

    // Sonuç siteye ulaşmazsa (commit OLDU): iş calisiyor + REF var → bayat → belirsiz → kontrol: SEBO'da bulunur, YENİDEN YAZILMAZ.
    $fK = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'SONUC-KAYIP'])), 1);
    $isK = sebo_gonderim_gonder($db, $fK, 1);
    $engel = 'gonderim_sonuc';
    $hataK = null;
    try { $ajan->tur(); } catch (AjanSiteHatasi $e) { $hataK = $e; }
    $engel = '';
    $jK = sebo_gonderim_is($db, $isK);
    ok('sonuç ulaşmadı: SEBO\'ya yazıldı (6 başlık), iş calisiyor + REF kayıtlı', $basSay() === 6 && $jK['durum'] === SeboIsDurumu::CALISIYOR && (int)$jK['sebo_ref'] > 0, json_encode([$jK, $hataK?->getMessage()]));
    $sql('UPDATE sebo_sync_jobs SET kilit_zamani = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - SEBO_GONDERIM_KILIT_SN - 60), $isK]);
    $t = $ajan->tur();
    $fis = sebo_gonderim_fis_getir($db, $fK)['fis'];
    ok('bayat + REF → belirsiz → kontrol: SEBO\'da bulundu → esitlendi; ÇİFT KAYIT YOK (hâlâ 6 başlık)', ($t['ozet']['gonderim'] ?? '') === 'kontrol_bulundu 1' && $fis['durum'] === SeboKayitDurumu::ESITLENDI
        && $basSay() === 6 && (int)$fis['sebo_ref'] === (int)$jK['sebo_ref'], json_encode([$t['ozet'], $fis['son_mesaj']], JSON_UNESCAPED_UNICODE));

    // Belirsiz iş, REF SEBO'da yok → kontrol "yok" (yazılmamış) → yeniden gönderilebilir.
    $fY = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'YOK-KONTROL'])), 1);
    $isY = sebo_gonderim_gonder($db, $fY, 1);
    $j = $istek(['islem' => 'gonderim_al', 'db' => 'SEBO_DENEME.FDB'])['yanit']['isler'][0] ?? [];
    $istek(['is_id' => $j['is_id'], 'idempotency' => $j['idempotency'], 'islem' => 'gonderim_rezerv', 'sebo_ref' => 99999, 'belge_no' => 11999]);
    $istek(['is_id' => $j['is_id'], 'idempotency' => $j['idempotency'], 'islem' => 'gonderim_sonuc', 'sonuc' => 'belirsiz', 'mesaj' => 'x']);
    $t = $ajan->tur();
    ok('belirsiz + REF SEBO\'da yok → kontrol_yok: fiş gonderim_hatasi, hiçbir şey yazılmadı', ($t['ozet']['gonderim'] ?? '') === 'kontrol_yok 1' && sebo_gonderim_fis_getir($db, $fY)['fis']['durum'] === SeboKayitDurumu::GONDERIM_HATASI
        && $basSay() === 6, json_encode($t['ozet']));

    // Belge no kapsamı 'tum': tüm şubeler + aktarılmış kayıtlar arasında en büyük + 1.
    sebo_gonderim_ayar_kaydet($db, ['belge_kapsam' => 'tum'], 1);
    $fT = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'KAPSAM-TUM'])), 1);
    sebo_gonderim_gonder($db, $fT, 1);
    $ajan->tur();
    ok('belge kapsamı "tum": tüm tablodaki en büyük (90000) + 1', (int)sebo_gonderim_fis_getir($db, $fT)['fis']['sebo_belge_no'] === 90001);
    sebo_gonderim_ayar_kaydet($db, ['belge_kapsam' => 'sube'], 1);

    // Anahtar kapalıyken ajan gönderim istemez bile.
    $fZ = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form(['parti_no' => 'KAPALI'])), 1);
    $isZ = sebo_gonderim_gonder($db, $fZ, 1);
    sebo_gonderim_ayar_kaydet($db, ['acik' => '0'], 1);
    $once = $basSay();
    $t = $ajan->tur();
    ok('anahtar kapatılınca ajan yazmaz (ozet kapali), iş kuyrukta kalır', ($t['ozet']['gonderim'] ?? '') === 'kapali' && $basSay() === $once && sebo_gonderim_is($db, $isZ)['durum'] === SeboIsDurumu::KUYRUKTA);

    ok('okuyucu: başka bağlantının commit\'i tazele() sonrası görünür', (function () use ($fbAyar): bool {
        $o = new SeboPdoOkuyucu($fbAyar);
        $once = count($o->paletBasliklarAralik(0, 1000));
        $w = new SeboPaletYazici($fbAyar);
        $w->yaz(sebo_gonderim_yuk_dogrula(array_replace_recursive($GLOBALS['yukOrnek'], ['baslik' => ['parti_no' => 'GORUNURLUK', 'sube_ref' => 7]])), static function (): void {});
        $w->kapat();
        $o->tazele();
        return count($o->paletBasliklarAralik(0, 1000)) === $once + 1;
    })());
    // Yazıcı doğrudan: geçersiz yük → hiçbir şey yazılmaz; rezerv atarsa geri alınır.
    $yazici = new SeboPaletYazici($fbAyar);
    $once = $basSay();
    $e1 = $hata(fn() => $yazici->yaz(['baslik' => [], 'detay' => []], static function (): void {}));
    $e2 = $hata(fn() => $yazici->yaz(sebo_gonderim_yuk_dogrula($yukOrnek), static function (): void { throw new RuntimeException('site yok'); }));
    $yazici->kapat();
    ok('yazıcı: geçersiz yük reddedilir, rezerv hatası geri alınır — Firebird değişmedi', $e1 !== null && str_contains((string)$e2, 'site yok') && $basSay() === $once);
    // Test bağlantısı (PDO; isql gömülü motorla açık veritabanına giremez). Yalnız test kurgusu için: üreteç oku/ayarla.
    $fbTest = new PDO(sebo_dsn($fbAyar), 'SYSDBA', 'x', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER]);
    $fbDeger = static function (string $q) use ($fbTest): int { $st = $fbTest->query($q); $v = (int)$st->fetchColumn(); $st->closeCursor(); return $v; };
    $gen = $fbDeger('SELECT GEN_ID(GEN_IHRACATPALET, 0) FROM RDB$DATABASE');
    ok('üreteç ilerlemiş olabilir ama boşluk zararsız (REF tekil kalır)', $gen >= 12074, (string)$gen);

    // Canlı test bulgusu (v660): veritabanı SEBO açıkken kopyalanınca GEN_GUNCE_ID geride kalır → SEBO'nun kendi tetikleyicisi
    // var olan GUNCE REF'ini yeniden verir (-803 PK_GUNCE). Yazıcı bunu yazmadan ÖNCE yakalar, açık mesaj verir, hiçbir şey yazmaz.
    $fbKomut = static function (string $q) use ($fbTest): void { $fbTest->exec($q); };
    $gunceMax = $fbDeger('SELECT MAX(REF) FROM GUNCE');
    ok('GUNCE: başarılı gönderimler SEBO tetikleyicisiyle \'PF\' satırı yazdı', $gunceMax > 500, (string)$gunceMax);
    $fbKomut('SET GENERATOR GEN_GUNCE_ID TO ' . ($gunceMax - 3));
    $once = $basSay();
    $yz = new SeboPaletYazici($fbAyar);
    $rezervCagrildi = false;
    $e3 = $hata(function () use ($yz, $yukOrnek, &$rezervCagrildi) { $yz->yaz(sebo_gonderim_yuk_dogrula($yukOrnek), function () use (&$rezervCagrildi): void { $rezervCagrildi = true; }); });
    $yz->kapat();
    ok('sayaç geride: yazılmaz, rezerv çağrılmaz, açık mesaj (üreteç + tablo + en büyük REF)', $e3 !== null && !$rezervCagrildi && $basSay() === $once
        && str_contains($e3, 'sayaç geride') && str_contains($e3, 'GEN_GUNCE_ID = ' . ($gunceMax - 3)) && str_contains($e3, 'GUNCE en büyük REF = ' . $gunceMax), (string)$e3);
    ok('sayaç denetimi üreteci İLERLETMEZ (GEN_ID(..., 0))', $fbDeger('SELECT GEN_ID(GEN_GUNCE_ID, 0) FROM RDB$DATABASE') === $gunceMax - 3);
    $fbKomut('SET GENERATOR GEN_GUNCE_ID TO ' . $gunceMax);
    $yz = new SeboPaletYazici($fbAyar);
    $r = $yz->yaz(sebo_gonderim_yuk_dogrula(array_replace_recursive($yukOrnek, ['baslik' => ['parti_no' => 'SAYAC_SONRA']])), static function (): void {});
    $yz->kapat();
    ok('sayaç düzeltilince aynı yük yazılır; GUNCE\'ye yeni satır düşer', ($r['ref'] ?? 0) > 0 && $basSay() === $once + 1
        && (function () use ($fbAyar, $gunceMax): bool {   // yeni bağlantı: pdo_firebird ilk anlık görüntüde kalır
            $p = new PDO(sebo_dsn($fbAyar), 'SYSDBA', 'x', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            return (int)$p->query('SELECT MAX(REF) FROM GUNCE')->fetchColumn() === $gunceMax + 1;
        })());
    $fbTest = null;
}

echo "\n=== 9. Statik değişmezler ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['sebo_gonderim.php', 'sebo_gonderim_kaydet.php', 'config/sebo_gonderim_core.php', 'config/sebo_gonderim_ortak.php'] as $f) {
    ok("$f: Firebird adaptörü/yazıcısı yüklenmez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|SeboPaletYazici|sebo_dsn\s*\(~', $kod($f)));
}
$sayfaKod = $kod('sebo_gonderim.php');
ok('sebo_gonderim.php: yazma yok (POST işleyici / INSERT / UPDATE / DELETE yok); formlar kaydet ucuna gider', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM)\b/i', $sayfaKod)
    && !str_contains($sayfaKod, "=== 'POST'") && str_contains($sayfaKod, 'sebo_gonderim_kaydet.php'));
$ucKod = $kod('sebo_gonderim_kaydet.php');
ok('kaydet ucu: POST zorunlu → require_login → csrf_check (yazmadan önce) → sayfa kapısı', strpos($ucKod, "!== 'POST'") < strpos($ucKod, 'require_login()') && strpos($ucKod, 'require_login()') < strpos($ucKod, 'csrf_check(')
    && strpos($ucKod, 'csrf_check(') < strpos($ucKod, "muhasebe_sayfa_can('sebo_gonderim')") && strpos($ucKod, "muhasebe_sayfa_can('sebo_gonderim')") < strpos($ucKod, 'switch ($islem)'));
$cekirdek = $kod('config/sebo_gonderim_core.php');
ok('çekirdek: gönder / ayar / taslak yazımlarının hepsi audit_log_event çağırır', substr_count($cekirdek, "audit_log_event(") >= 7);
ok('çekirdek: SEBO\'ya giden metin tr_buyuk ile', str_contains($cekirdek, 'tr_buyuk($s)'));
ok('kapılar: sayfa + uç aynı sayfa kapısı (muhasebe_sayfa_can = sebo_gonderim_can), gönder TEK fonksiyon sebo_gonderim_gonder_can', str_contains($sayfaKod, "if (!muhasebe_sayfa_can('sebo_gonderim')) { forbidden(); }") && str_contains($ucKod, "if (!muhasebe_sayfa_can('sebo_gonderim')) { forbidden(); }")
    && str_contains($sayfaKod, 'sebo_gonderim_gonder_can()') && str_contains($ucKod, 'sebo_gonderim_gonder_can()') && !preg_match("/can\\('ui\\.sebo/", $sayfaKod . $ucKod)
    && str_contains($cekirdek, "muhasebe_sayfa_can('sebo_gonderim')"));
ok('sw.js: sebo_gonderim*.php önbelleğe alınmaz (sebo_ deseni)', str_contains((string)file_get_contents($ROOT . '/sw.js'), '/\/sebo_[a-z_]*\.php(\/|$)/'));
ok('paket: yazıcı + ortak dosya ajan paketinde', isset(sebo_ajan_paket_dosyalari()['SeboKopru/program/lib/sebo_firebird_yazici.php'], sebo_ajan_paket_dosyalari()['SeboKopru/program/lib/sebo_gonderim_ortak.php']));

siparis_test_bitir();
