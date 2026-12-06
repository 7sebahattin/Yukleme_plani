<?php
// =========================================================
// scripts/siparis_cari_smoke.php — "Sipariş Cari Dökümü" (v397): saf hesaplar, veri okuma/sınıflama, sayfa, kapı, audit
//   php scripts/siparis_cari_smoke.php
// Bellek içi SQLite + stub auth + SENTETİK veri (34TST…, TC8000…; kişisel veri YOK). Canlı DB'ye HİÇ dokunmaz.
// =========================================================
require_once __DIR__ . '/_siparis_test_lib.php';
require_once $ROOT . '/_siparis_ortak.php';
require_once $ROOT . '/config/print_helpers.php';
require_once $ROOT . '/config/siparis_cari.php';

ini_set('session.save_path', sys_get_temp_dir()); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();
$db = db();
siparis_test_diger_tablolar($db);
siparis_test_sema_kur($db);

class SipExit extends RuntimeException {}
$SIPT = ['h' => [], 'kod' => 200];
function sipt_header(string $h, bool $replace = true, int $code = 0): void
{
    global $SIPT;
    if (str_contains($h, ':')) { [$a, $b] = explode(':', $h, 2); $SIPT['h'][strtolower(trim($a))] = trim($b); }
    if ($code > 0) $SIPT['kod'] = $code;
}
function sipt_code(?int $c = null) { global $SIPT; if ($c !== null) $SIPT['kod'] = $c; return $SIPT['kod']; }
function sip_calistir(string $tmp): void { include $tmp; }
/** Uç dosyasını çalıştırır (header/exit yakalanır). @return array{govde:string,json:?array,kod:int,h:array,hata:?string} */
function uc(string $dosya, array $get = [], string $yontem = 'GET', array $post = []): array
{
    global $ROOT, $SIPT;
    $src = (string)file_get_contents($ROOT . '/' . $dosya);
    $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth)\.php';\s*$/m", '', $src);
    $src = str_replace('__DIR__', var_export($ROOT, true), $src);
    $src = preg_replace('/\bheader\(/', 'sipt_header(', $src);
    $src = preg_replace('/\bhttp_response_code\(/', 'sipt_code(', $src);
    $src = preg_replace('/\bexit;/', 'throw new SipExit();', $src);
    $tmp = sys_get_temp_dir() . '/sip_cari_' . getmypid() . '_' . basename($dosya);
    file_put_contents($tmp, $src);
    $SIPT = ['h' => [], 'kod' => 200];
    $_GET = $get; $_POST = $post; $_SERVER['REQUEST_METHOD'] = $yontem; $_SERVER['PHP_SELF'] = '/' . $dosya;
    ob_start();
    $hata = null;
    try { sip_calistir($tmp); }
    catch (SipExit $e) { /* normal çıkış */ }
    catch (Throwable $e) { $hata = $e->getMessage(); }
    $govde = (string)ob_get_clean();
    @unlink($tmp);
    $j = json_decode($govde, true);
    return ['govde' => $govde, 'json' => is_array($j) ? $j : null, 'kod' => $SIPT['kod'], 'h' => $SIPT['h'], 'hata' => $hata];
}
function rol(array $perms, bool $admin = false, int $uid = 1, ?array $depolar = null): void
{
    global $PERMS, $IS_ADMIN, $UID, $DEPOLAR;
    $PERMS = $perms; $IS_ADMIN = $admin; $UID = $uid; $DEPOLAR = $depolar;
}
function sev(PDO $db, array $a): int
{
    $v = $a + ['tedarikci_no' => '', 'durum' => 'yola_cikti', 'depo' => 'DEPO1', 'var_po' => 1];
    $db->prepare('INSERT INTO siparis_sevkiyatlar (' . implode(',', array_keys($v)) . ') VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')')->execute(array_values($v));
    return (int)$db->lastInsertId();
}
function kalem(PDO $db, int $sid, array $a): void
{
    $v = $a + ['sevkiyat_id' => $sid, 'ian' => '', 'sira' => 1];
    $db->prepare('INSERT INTO siparis_kalemler (' . implode(',', array_keys($v)) . ') VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')')->execute(array_values($v));
}
$dun = date('Y-m-d', strtotime('-1 day')); $bugun = date('Y-m-d'); $yarin = date('Y-m-d', strtotime('+1 day')); $cokEski = date('Y-m-d', strtotime('-200 day'));
$ADMIN = ['siparis.read', 'reports.export', 'beyan.read'];

// ── tohum (sentetik) ──
$ID = [];
$ID['s1'] = sev($db, ['order_ref' => 'TC800001.10', 'durum' => 'mail_gonderildi', 'yukleme_tarihi' => $dun, 'alici_kodu' => '1038529', 'alici_adi' => 'LIDL RS', 'plakalar' => '34TST001', 'nakliyeci' => 'Test Lojistik A']);
kalem($db, $ID['s1'], ['kalibre' => '14', 'sira' => 1, 'aciklama' => 'Testfruit 14 PC', 'koli_icerik' => '3,5 KG', 'po_palet' => 23, 'etkin_palet' => 23, 'etkin_koli' => 3680, 'pc_koli' => 3680, 'fiyat' => 4.11, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR', 'fiyat_tarihi' => $dun]);
kalem($db, $ID['s1'], ['kalibre' => '10', 'sira' => 2, 'aciklama' => 'Testfruit 10 PC', 'koli_icerik' => '3.5kg', 'po_palet' => 1, 'etkin_palet' => 1, 'etkin_koli' => 160, 'pc_koli' => 160, 'fiyat' => 4.5, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR', 'fiyat_tarihi' => $bugun]);
$ID['s2'] = sev($db, ['order_ref' => 'TC800002.10', 'durum' => 'arac_atandi', 'yukleme_tarihi' => $yarin, 'alici_kodu' => '1038512', 'alici_adi' => 'LIDL GB']);
kalem($db, $ID['s2'], ['kalibre' => '12', 'aciklama' => 'Testfruit 12 PC', 'po_palet' => 1, 'etkin_palet' => 1, 'etkin_koli' => 100]);
$ID['s3'] = sev($db, ['order_ref' => 'TC800003.10', 'durum' => 'mail_gonderildi', 'yukleme_tarihi' => $dun, 'plakalar' => '34TST003']);
kalem($db, $ID['s3'], ['kalibre' => '16', 'aciklama' => 'Testfruit 16 PC', 'koli_icerik' => '4 KG', 'po_palet' => 1, 'etkin_palet' => 1, 'etkin_koli' => 200]);
$ID['s4'] = sev($db, ['order_ref' => 'TC800004.10', 'durum' => 'mail_gonderildi', 'var_pkl' => 1, 'yukleme_tarihi' => $yarin]);
kalem($db, $ID['s4'], ['kalibre' => '12', 'aciklama' => 'Testfruit 12 PC', 'koli_icerik' => '3,5 KG', 'po_palet' => 1, 'etkin_palet' => 1, 'etkin_koli' => 100, 'pc_koli' => 100, 'fiyat' => 1.2, 'para_birimi' => 'USD', 'fiyat_birim' => 'KG']);
$ID['iptal'] = sev($db, ['order_ref' => 'TC800005.10', 'durum' => 'iptal', 'yukleme_tarihi' => $dun]);
kalem($db, $ID['iptal'], ['kalibre' => '12', 'aciklama' => 'Testfruit 12 PC', 'po_palet' => 1, 'etkin_koli' => 50, 'fiyat' => 3.0, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR']);
$ID['silinmis'] = sev($db, ['order_ref' => 'TC800006.10', 'yukleme_tarihi' => $dun, 'deleted_at' => '2026-10-01 10:00:00']);
kalem($db, $ID['silinmis'], ['kalibre' => '12', 'aciklama' => 'Testfruit 12 PC', 'po_palet' => 1, 'etkin_koli' => 50, 'fiyat' => 3.0, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR']);
$ID['depo2'] = sev($db, ['order_ref' => 'TC800007.10', 'yukleme_tarihi' => $dun, 'depo' => 'DEPO2']);
kalem($db, $ID['depo2'], ['kalibre' => '12', 'aciklama' => 'Testfruit 12 PC', 'po_palet' => 1, 'etkin_koli' => 50, 'fiyat' => 3.0, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR']);
$ID['tarihsiz'] = sev($db, ['order_ref' => 'TC800008.10', 'durum' => 'siparis_alindi', 'depo' => '']);
kalem($db, $ID['tarihsiz'], ['kalibre' => '12', 'po_palet' => 2]);
$ID['eski'] = sev($db, ['order_ref' => 'TC800009.10', 'durum' => 'mail_gonderildi', 'yukleme_tarihi' => $cokEski]);
kalem($db, $ID['eski'], ['kalibre' => '12', 'po_palet' => 1, 'etkin_koli' => 10]);
$ID['xss'] = sev($db, ['order_ref' => '<script>alert(1)</script>', 'durum' => 'hazirlik', 'yukleme_tarihi' => $yarin, 'nakliyeci' => '<b>X</b>']);
kalem($db, $ID['xss'], ['kalibre' => '12', 'aciklama' => '<img src=x onerror=alert(2)>', 'po_palet' => 1, 'etkin_koli' => 5]);
$ID['s11'] = sev($db, ['order_ref' => 'TC800010.10', 'durum' => 'hazirlik', 'yukleme_tarihi' => $yarin]);
kalem($db, $ID['s11'], ['kalibre' => '12', 'aciklama' => 'Testfruit 12 PC', 'koli_icerik' => '5 KG', 'po_palet' => 1, 'etkin_palet' => 1, 'etkin_koli' => 10, 'fiyat' => 2.0, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR']);

$refs = static fn(array $liste): array => array_map(static fn(array $s): string => $s['order_ref'], $liste);
$bul = static function (array $liste, string $ref): ?array { foreach ($liste as $s) if ($s['order_ref'] === $ref) return $s; return null; };

echo "=== 1. Saf yardımcılar ===\n";
foreach ([['3,5 KG', 3.5], ['3.5kg', 3.5], [' 10 KG', 10.0], ['2,25 kg', 2.25], ['99,9', 99.9], [null, null], ['', null], ['KG', null], ['0 KG', null], ['150 KG', null]] as [$g, $b]) {
    ok('koli_kg(' . var_export($g, true) . ')', siparis_cari_koli_kg($g) === $b);
}
$B = '2026-10-20';
ok('yuklendi_mi: yalnız mail_gonderildi / evrak_gonderildi yüklenmiş', siparis_cari_yuklendi_mi(['durum' => 'mail_gonderildi'], $B) && siparis_cari_yuklendi_mi(['durum' => 'evrak_gonderildi'], $B) && !siparis_cari_yuklendi_mi(['durum' => 'yola_cikti'], $B) && !siparis_cari_yuklendi_mi(['durum' => 'pkl_hazir', 'var_pkl' => 1], $B));
ok('yuklendi_mi: iptal hiçbir koşulda yüklenmiş değil', !siparis_cari_yuklendi_mi(['durum' => 'iptal', 'var_pkl' => 1, 'yukleme_tarihi' => '2026-10-19'], $B));
ok('yuklendi_mi: tarih geçse de mail yoksa yüklenmemiş', !siparis_cari_yuklendi_mi(['durum' => 'hazirlik', 'yukleme_tarihi' => '2026-10-19'], $B));

ok('yuklendi_mi: tarihsiz mail yok → hayır', !siparis_cari_yuklendi_mi(['durum' => 'siparis_alindi'], $B));
ok('satir_tutar: koli bazlı (v638: 3680 koli × 4,11 = 15.124,80; fiyat_kg = 4,11 / 3,5 = 1,1743 yalnız gösterim)', siparis_cari_satir_tutar(3680, 4.11, 3500, 'CAR') === ['baz' => 'koli', 'fiyat_koli' => 41100, 'fiyat_kg' => 11743, 'tutar' => 1512480]);
ok('satir_tutar: birim null / car / BOX / KOLI → koli bazlı', array_reduce([null, 'car', 'BOX', 'KOLI'], static fn(bool $a, ?string $b): bool => $a && siparis_cari_satir_tutar(10, 1.0, 3500, $b)['baz'] === 'koli', true));
ok('satir_tutar: KG bazlı (100 koli × 3,5 kg × 1,2)', siparis_cari_satir_tutar(100, 1.2, 3500, 'KG') === ['baz' => 'kg', 'fiyat_koli' => 42000, 'fiyat_kg' => 12000, 'tutar' => 42000] && siparis_cari_satir_tutar(100, 1.2, 3500, 'kg')['baz'] === 'kg');
$t3 = 0; for ($i = 0; $i < 3; $i++) $t3 += siparis_cari_satir_tutar(1, 4.11, 3500, 'CAR')['tutar'];
ok('yuvarlama (v638): koli × koli fiyatı satır başına TEK yarım yukarı (1 × 4,11 = 4,11 → 3 satır 12,33); 0,0049 → 0, 0,005 → 0,01', $t3 === 1233 && siparis_cari_satir_tutar(1, 0.0049, 3500, 'CAR')['tutar'] === 0 && siparis_cari_satir_tutar(1, 0.005, 3500, 'CAR')['tutar'] === 1);
ok('v628 kalem_koli: etkin (elle > PC > LL > PO) öncelikli; etkin yoksa pc; ikisi de yoksa 0', siparis_cari_kalem_koli(['pc_koli' => 50, 'etkin_koli' => 60]) === 60 && siparis_cari_kalem_koli(['pc_koli' => 0, 'etkin_koli' => 60]) === 60
    && siparis_cari_kalem_koli(['pc_koli' => null, 'etkin_koli' => null]) === 0 && siparis_cari_kalem_koli(['pc_koli' => '', 'etkin_koli' => '7']) === 7
    && siparis_cari_kalem_koli(['pc_koli' => 40, 'etkin_koli' => null]) === 40 && siparis_cari_kalem_koli(['pc_koli' => 40, 'etkin_koli' => 0]) === 0);
ok('para biçimi', siparis_cari_para(1584480) === '15.844,80' && siparis_cari_para(5) === '0,05' && siparis_cari_para(0) === '0,00' && siparis_cari_para(-123456) === '-1.234,56');
ok('fiyat4 biçimi', siparis_cari_fiyat4(41100) === '4,1100' && siparis_cari_fiyat4(11743) === '1,1743' && siparis_cari_fiyat4(123456789) === '12.345,6789');
ok('kg biçimi (tam sayı) + koli kg metni', siparis_cari_kg(12880000) === '12.880' && siparis_cari_kg(1500) === '2' && siparis_cari_kg_metin(3.5) === '3,5' && siparis_cari_kg_metin(10.0) === '10' && siparis_cari_kg_metin(2.25) === '2,25');
ok('pb: büyük harf 3 harf, aksi \'?\'', siparis_cari_pb('eur ') === 'EUR' && siparis_cari_pb('') === '?' && siparis_cari_pb('EURO') === '?' && siparis_cari_pb(null) === '?');
$kal = static fn(array $kk): array => array_map(static fn(array $k): string => $k['kalibre'], siparis_cari_kalem_sirala(array_map(static fn(string $x): array => ['kalibre' => $x], $kk)));
ok('kalem sırası: sayısal artan, sayısal değilse doğal', $kal(['14', '10', '100', '9']) === ['9', '10', '14', '100'] && $kal(['A10', 'A2']) === ['A2', 'A10']);
$fa = siparis_cari_filtre([], '2026-10-20');
ok('filtre: varsayılan bas = 2 ay önceki ayın 1\'i, bit/alici boş', $fa['bas'] === '2026-08-01' && $fa['bit'] === '' && $fa['alici'] === '');
ok('filtre: varsayılan bas ay sonu/yıl geçişinde', siparis_cari_filtre([], '2026-03-31')['bas'] === '2026-01-01' && siparis_cari_filtre([], '2026-01-15')['bas'] === '2025-11-01');
ok('filtre: bas boş → sınırsız; geçersiz → varsayılan', siparis_cari_filtre(['bas' => ''], '2026-10-20')['bas'] === '' && siparis_cari_filtre(['bas' => 'xx'], '2026-10-20')['bas'] === '2026-08-01');
$fs = siparis_cari_filtre(['bas' => '2026-10-31', 'bit' => '2026-10-01'], '2026-10-20');
ok('filtre: bas > bit yer değiştirir', $fs['bas'] === '2026-10-01' && $fs['bit'] === '2026-10-31');
ok('filtre: bit gg.aa.yyyy kabul', siparis_cari_filtre(['bit' => '31.10.2026'], '2026-10-20')['bit'] === '2026-10-31');
ok('filtre: alıcı beyaz liste (enjeksiyon / dizi → boş)', siparis_cari_filtre(['alici' => "1038529' OR 1=1"], '2026-10-20')['alici'] === '' && siparis_cari_filtre(['alici' => ['x']], '2026-10-20')['alici'] === '' && siparis_cari_filtre(['alici' => '1038529'], '2026-10-20')['alici'] === '1038529');
ok('filtre: özet alıcı adını yazar', in_array('Alıcı: SIRBİSTAN (1038529)', siparis_cari_filtre(['alici' => '1038529'], '2026-10-20')['ozet'], true));
ok('tahsilat kancası: şimdilik []', siparis_cari_tahsilat_toplam($db, []) === []);

echo "\n=== 2. Veri: okuma + sınıflama + hesap ===\n";
rol($ADMIN, false, 1, ['DEPO1']);
$v = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => []]);
ok('yüklenmemiş listesi (tarih, tarihsiz sonda)', $refs($v['yuklenmemis']) === ['TC800002.10', '<script>alert(1)</script>', 'TC800010.10', 'TC800008.10'], json_encode($refs($v['yuklenmemis'])));
ok('yüklenen listesi', $refs($v['yuklenen']) === ['TC800001.10', 'TC800003.10', 'TC800004.10'], json_encode($refs($v['yuklenen'])));
ok('fiyatlı listesi (yüklenmemiş fiyatlı dahil)', $refs($v['fiyatli']) === ['TC800001.10', 'TC800004.10', 'TC800010.10'], json_encode($refs($v['fiyatli'])));
$tum = array_merge($refs($v['yuklenmemis']), $refs($v['yuklenen']), $refs($v['fiyatli']));
ok('iptal / silinmiş / başka depo / çok eski hiçbir bölümde yok', !array_intersect($tum, ['TC800005.10', 'TC800006.10', 'TC800007.10', 'TC800009.10']));
ok('cari: para birimleri ayrı, toplanmaz', $v['cari'] === ['EUR' => ['faturalanan' => 1586480, 'tahsilat' => 0, 'kesinti' => 0, 'bakiye' => 1586480, 'brut' => 1586480, 'iskonto' => 0, 'yuklenen_net' => 1584480, 'yuklenmemis_net' => 2000], 'USD' => ['faturalanan' => 42000, 'tahsilat' => 0, 'kesinti' => 0, 'bakiye' => 42000, 'brut' => 42000, 'iskonto' => 0, 'yuklenen_net' => 42000, 'yuklenmemis_net' => 0]], json_encode($v['cari']));
$s1 = $bul($v['yuklenen'], 'TC800001.10');
ok('s1: kalibre sırası 10, 14; pc_koli 160 esas; fiyat_tarihi = en yeni; tutar EUR 1584480 (v638 koli × koli fiyatı)', array_map(static fn(array $l): string => $l['kalibre'], $s1['satirlar']) === ['10', '14'] && $s1['satirlar'][0]['koli'] === 160
    && $s1['fiyat_tarihi'] === $bugun && $s1['tutar'] === ['EUR' => 1584480] && $s1['ulke'] === 'SIRBİSTAN' && $s1['fiyatli'] === true && $s1['yuklendi'] === true);
$s4 = $bul($v['yuklenen'], 'TC800004.10');
ok('s4: KG bazlı satır (fiyat_koli 42000, gram 350000)', $s4['satirlar'][0]['baz'] === 'kg' && $s4['satirlar'][0]['fiyat_koli'] === 42000 && $s4['satirlar'][0]['gram'] === 350000);
$s2 = $bul($v['yuklenmemis'], 'TC800002.10');
ok('s2: koli içeriği yok → 3,5 kg varsayılan + işaret', $s2['satirlar'][0]['kg_varsayilan'] === true && $s2['satirlar'][0]['koli_kg'] === 3.5 && $v['varsayilan_kg'] === true && $s2['ulke'] === 'İNGİLTERE');
ok('özet.bekleyen: fiyatsız yüklenen 1 sevkiyat, 200 koli, 800000 g', $v['ozet']['bekleyen'] === ['sevkiyat' => 1, 'koli' => 200, 'gram' => 800000], json_encode($v['ozet']['bekleyen']));
ok('özet.yüklenen', $v['ozet']['yuklenen'] === ['sevkiyat' => 3, 'koli' => 4140, 'gram' => 14590000], json_encode($v['ozet']['yuklenen']));
ok('özet.yüklenmemiş', $v['ozet']['yuklenmemis'] === ['sevkiyat' => 4, 'palet' => 5, 'koli' => 115, 'gram' => 417500], json_encode($v['ozet']['yuklenmemis']));
$s11 = $bul($v['fiyatli'], 'TC800010.10');
ok('s11: yüklenmemiş ama fiyatlı', $s11['yuklendi'] === false && $s11['fiyatli'] === true);
$vt = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => ['EUR' => 86480, 'TRY' => 1000]]);
ok('tahsilat: bakiye = faturalanan − tahsilat; yalnız tahsilatlı para birimi de listelenir', array_keys($vt['cari']) === ['EUR', 'TRY', 'USD'] && $vt['cari']['EUR']['bakiye'] === 1500000
    && $vt['cari']['TRY'] === ['faturalanan' => 0, 'tahsilat' => 1000, 'kesinti' => 0, 'bakiye' => -1000, 'brut' => 0, 'iskonto' => 0, 'yuklenen_net' => 0, 'yuklenmemis_net' => 0]);
$va = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre(['alici' => '1038529'], $bugun)), ['bugun' => $bugun, 'tahsilat' => []]);
ok('alıcı filtresi: yalnız 1038529', $refs($va['yuklenen']) === ['TC800001.10'] && $va['yuklenmemis'] === []);
$vd = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre(['bas' => $dun, 'bit' => $dun], $bugun)), ['bugun' => $bugun, 'tahsilat' => []]);
ok('v628 tarih aralığı: geçmiş dönem (bit < bugün) → yalnız o gün; tarihsiz DAHİL DEĞİL', $refs($vd['yuklenen']) === ['TC800001.10', 'TC800003.10'] && $refs($vd['yuklenmemis']) === [], json_encode([$refs($vd['yuklenen']), $refs($vd['yuklenmemis'])]));
$vdb = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre(['bas' => $dun, 'bit' => $bugun], $bugun)), ['bugun' => $bugun, 'tahsilat' => []]);
ok('v628 tarih aralığı: dönem bugünü kapsıyorsa tarihsiz dahil', in_array('TC800008.10', $refs($vdb['yuklenmemis']), true) && in_array('Tarihsiz siparişler dahil', siparis_cari_filtre(['bit' => $bugun], $bugun)['ozet'], true)
    && in_array('Tarihsiz siparişler hariç (geçmiş dönem)', siparis_cari_filtre(['bit' => $dun], $bugun)['ozet'], true) && siparis_cari_filtre([], $bugun)['tarihsiz'] === true);
$vb = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre(['bas' => ''], $bugun)), ['bugun' => $bugun, 'tahsilat' => []]);
ok('bas boş → sınırsız: çok eski sevkiyat da gelir (yüklenen)', in_array('TC800009.10', $refs($vb['yuklenen']), true));
rol($ADMIN, false, 1, ['DEPO2']);
$v2 = siparis_cari_oku($db, siparis_cari_filtre([], $bugun));
$r2 = array_map(static fn(array $r): string => $r['order_ref'], $v2['rows']);
ok('depo süzgeci: DEPO2 → TC800007 + atanmamış TC800008; DEPO1 verisi yok', in_array('TC800007.10', $r2, true) && in_array('TC800008.10', $r2, true) && !in_array('TC800001.10', $r2, true));
rol($ADMIN, false, 1, ['DEPOL']);
$db->beginTransaction();
$son = 0;
for ($i = 1; $i <= 1001; $i++) { $son = sev($db, ['order_ref' => sprintf('TC9300%03d.10', $i), 'durum' => 'hazirlik', 'yukleme_tarihi' => $yarin, 'depo' => 'DEPOL']); if ($i === 1000) { $id1000 = $son; kalem($db, $id1000, ['kalibre' => '12', 'po_palet' => 1, 'etkin_koli' => 5]); } }
$db->commit();
$vl = siparis_cari_oku($db, siparis_cari_filtre([], $bugun));
ok('limit: en çok 1000 sevkiyat, kesildi bayrağı, 1000. sevkiyatın kalemi geldi', SIPARIS_CARI_LIMIT === 1000 && count($vl['rows']) === 1000 && $vl['kesildi'] === true && isset($vl['kalem'][$id1000]));

echo "\n=== 3. Sayfa (siparis_cari.php) ===\n";
rol(['siparis.read', 'reports.export'], false, 3, ['DEPO1']);
$r = uc('siparis_cari.php');
$g = $r['govde'];
if (($out = getenv('SIPARIS_CARI_OUT')) !== false && $out !== '') file_put_contents($out, $g);   // tarayıcı/görsel kontrol için isteğe bağlı döküm
ok('muhasebe benzeri rol açar: 200, hata yok', $r['hata'] === null && $r['kod'] === 200, (string)$r['hata']);
// v627: rapor önizleme — uygulama kabuğunda SEKMELİ sayfa (Özet · Yüklenmemiş · Yüklenen · Fiyat farkı · Fiyatlandırılmış · Ödemeler · OGL kesintileri)
foreach (['<title>Sipariş Cari Dökümü', 'Yüklenmemiş siparişler', 'Yüklenen sevkiyatlar', 'Fiyatlandırılmış sevkiyatlar', '15.864,80 EUR', '420,00 USD',
    '4,11 EUR / koli', '1,1743 EUR / kg', '15.124,80 EUR', '4,20 USD / koli', '1,20 USD / kg', 'Fiyat bekleniyor', 'Yüklenmedi',
    'Kapanış bakiyesi = Devir + Dönem satışı (net) − Tahsilat (dönem)', 'Gelen fiyat tutarı (net)', 'Kesilen fatura tutarı', 'üretilmiş invoice yok', '3,5 kg varsayıldı', 'tutara dahil değil',
    'assets/siparis_cari.css', 'assets/siparis_cari.js', 'data-sc-yazdir="sekme"', 'data-sc-yazdir="tumu"', 'role="tablist"', 'aria-label="Rapor bölümleri"'] as $parca) {
    ok('sayfa içerir: ' . $parca, str_contains($g, $parca));
}
$scSekme = ['ozet', 'yuklenmemis', 'yuklenen', 'fiyat-farki', 'fiyatli', 'odemeler', 'kesintiler'];
$scOk = true;
foreach ($scSekme as $i => $id) {
    $scOk = $scOk && str_contains($g, 'id="sc-t-' . $id . '" aria-controls="sc-p-' . $id . '" data-sc-hash="' . $id . '" aria-selected="' . ($i === 0 ? 'true' : 'false') . '" tabindex="' . ($i === 0 ? '0' : '-1') . '"')
        && str_contains($g, '<section class="sc-panel" id="sc-p-' . $id . '" role="tabpanel" aria-labelledby="sc-t-' . $id . '" tabindex="0">');
}
ok('v627 sayfa: 7 sekme + 7 panel (ARIA: ilk sekme seçili/tabindex 0, diğerleri -1; panel aria-labelledby)', $scOk && substr_count($g, 'role="tab"') === 7 && substr_count($g, 'role="tabpanel"') === 7);
ok('v627 sayfa: sunucu hiçbir paneli gizlemez (JS yoksa alt alta okunur)', !preg_match('/<section class="sc-panel"[^>]*hidden/', $g));
ok('v627 sayfa: Cari özet tek tablo; tfoot yok; onclick yok; print_pdks.css YOK (uygulama kabuğu)', substr_count($g, 'Cari özet (para birimi başına)') === 1 && !str_contains($g, '<tfoot') && !str_contains(substr($g, (int)strpos($g, 'data-sc-rapor')), 'onclick=') && !str_contains($g, 'print_pdks.css'));   // kabuğun tema düğmesi hariç
ok('v627 sayfa: devir sütunu + kapanış bakiyesi + yüklenen/yüklenmemiş ayrımı', str_contains($g, '<th class="num">Devir') && str_contains($g, 'Kapanış bakiyesi') && str_contains($g, 'Yüklenmemiş fiyatlı (net)'));
ok('sayfa: iptal / silinmiş / başka depo sevkiyatı yok', !str_contains($g, 'TC800005.10') && !str_contains($g, 'TC800006.10') && !str_contains($g, 'TC800007.10'));
ok('sayfa: kullanıcı verisi kaçırılır (XSS)', !str_contains($g, '<script>alert(1)') && str_contains($g, '&lt;script&gt;alert(1)&lt;/script&gt;') && str_contains($g, '&lt;img src=x onerror=alert(2)&gt;'));
$au = $db->query("SELECT new_values FROM audit_log WHERE action = 'siparis_cari_goruntule' ORDER BY id DESC LIMIT 1")->fetchColumn();
$auJ = is_string($au) ? json_decode($au, true) : null;
ok('audit: siparis_cari_goruntule yalnız sayılar', is_array($auJ) && array_keys($auJ) === ['yuklenmemis', 'yuklenen', 'fiyatli', 'kesildi'], (string)$au);
ok('audit: sevkiyat no / plaka / nakliyeci YAZILMAZ', is_string($au) && !str_contains($au, 'TC8000') && !str_contains($au, '34TST') && !str_contains($au, 'Lojistik'));
$audSay = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'siparis_cari_goruntule'")->fetchColumn();
rol(['dashboard.read', 'records.read', 'kantar.read', 'stok.read', 'defs.read', 'reports.read', 'beyan.read', 'hesap.read', 'siparis.read'], false, 5, ['DEPO1']);
$r = uc('siparis_cari.php');
ok('izleyici (reports.read var, reports.export yok): 403, gövde boş, audit yok', $r['hata'] !== null && str_contains($r['hata'], 'forbidden') && str_contains($r['hata'], 'reports.export') && $r['govde'] === ''
    && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'siparis_cari_goruntule'")->fetchColumn() === $audSay, (string)$r['hata']);
rol(['reports.export'], false, 6, ['DEPO1']);
$r = uc('siparis_cari.php');
ok('siparis.read yoksa 403', $r['hata'] !== null && str_contains($r['hata'], 'siparis.read') && $r['govde'] === '', (string)$r['hata']);
rol(['siparis.read', 'reports.export'], false, 3, ['DEPO1']);
$r = uc('siparis_cari.php', ['alici' => '1038529']);
ok('sayfa alıcı filtresi: TC800001 var, TC800003 yok, seçenek seçili', str_contains($r['govde'], 'TC800001.10') && !str_contains($r['govde'], 'TC800003.10') && str_contains($r['govde'], '<option value="1038529" selected>'));

echo "\n=== 4. Doğrudan istek koruması (ayrı süreç) ===\n";
$__kos = function (string $script) use ($ROOT): string {
    $kod = '$_SERVER["SCRIPT_FILENAME"] = ' . var_export($script, true) . '; function h($s){return htmlspecialchars((string)$s);}'
         . ' require ' . var_export($ROOT . '/config/siparis_core.php', true) . '; require ' . var_export($ROOT . '/_siparis_ortak.php', true) . ';'
         . ' require ' . var_export($ROOT . '/config/siparis_cari.php', true) . '; echo "YUKLENDI";';
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($kod) . ' 2>&1');
};
ok('sayfa (kök siparis_cari.php) çalışırken config/siparis_cari.php YÜKLENİR', str_contains($__kos($ROOT . '/siparis_cari.php'), 'YUKLENDI'));
ok('config/siparis_cari.php doğrudan istenirse durur', !str_contains($__kos($ROOT . '/config/siparis_cari.php'), 'YUKLENDI'));

echo "\n=== 5. Statik ===\n";
$cfgHam = (string)file_get_contents($ROOT . '/config/siparis_cari.php');
$sayfa = (string)file_get_contents($ROOT . '/siparis_cari.php');
ok('config: yalnız SELECT (yazan SQL yok)', !preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|CREATE|DROP)\s/', $cfgHam));
ok('sayfa: fonksiyon tanımlamaz, csrf_check yok', !preg_match('/^\s*function\s/m', $sayfa) && !str_contains($sayfa, 'csrf_check('));

echo "\n=== 6. OGL ödemeleri (v399) ===\n";
ok('tutar_coz biçimleri', siparis_odeme_tutar_coz('1.234,56') === 123456 && siparis_odeme_tutar_coz('1234.5') === 123450 && siparis_odeme_tutar_coz('1.234.567') === 123456700 && siparis_odeme_tutar_coz('0') === null && siparis_odeme_tutar_coz('abc') === null && siparis_odeme_tutar_coz('-5') === null);
rol(['siparis.read', 'reports.export', 'hesap.pay'], false, 3, ['DEPO1']);
ok('tablo yokken hazır değil; ekleme reddedilir', !siparis_odeme_hazir($db) && siparis_odeme_ekle($db, ['tutar' => '10', 'tarih' => $bugun, 'para_birimi' => 'EUR'], 3)['ok'] === false);
$r = uc('siparis_odemeler.php');
ok('v401 ödemeler: tablo yokken 200 + kurulum notu, pencere yok', $r['hata'] === null && str_contains($r['govde'], 'Ödeme tablosu kurulmadı') && !str_contains($r['govde'], 'id="odEkleDlg"'), (string)$r['hata']);
foreach (siparis_odeme_tablolar() as $ddl) { [$cr, $ix] = siparis_ddl_sqlite($ddl); $db->exec($cr); foreach ($ix as $x) $db->exec($x); }
ok('tablo kurulunca hazır', siparis_odeme_hazir($db));
$r1 = siparis_odeme_ekle($db, ['tutar' => '10.000,50', 'tarih' => $dun, 'para_birimi' => 'eur', 'aciklama' => 'Test <b>', 'dekont_no' => 'D1', 'istek_id' => 'abcdefgh12345'], 3);
$r2 = siparis_odeme_ekle($db, ['tutar' => '10.000,50', 'tarih' => $dun, 'para_birimi' => 'EUR', 'istek_id' => 'abcdefgh12345'], 3);
ok('ekle + tekrar gönderim çift kayıt açmaz', $r1['ok'] && $r2['ok'] && $r2['id'] === null && (int)$db->query('SELECT COUNT(*) FROM siparis_odemeler')->fetchColumn() === 1);
ok('geçersiz: gelecek tarih / para birimi / tutar', !siparis_odeme_ekle($db, ['tutar' => '5', 'tarih' => $yarin, 'para_birimi' => 'EUR'], 3)['ok'] && !siparis_odeme_ekle($db, ['tutar' => '5', 'tarih' => $dun, 'para_birimi' => 'XXX'], 3)['ok'] && !siparis_odeme_ekle($db, ['tutar' => '', 'tarih' => $dun, 'para_birimi' => 'EUR'], 3)['ok']);
siparis_odeme_ekle($db, ['tutar' => '100', 'tarih' => $dun, 'para_birimi' => 'USD'], 3);
$f6 = siparis_cari_filtre([], $bugun);
ok('tahsilat para birimi başına toplanır', siparis_cari_tahsilat_toplam($db, $f6) === ['EUR' => 1000050, 'USD' => 10000]);
$v6 = siparis_cari_veri(siparis_cari_oku($db, $f6), ['bugun' => $bugun, 'tahsilat' => siparis_cari_tahsilat_toplam($db, $f6)]);
ok('cari bakiye = faturalanan − tahsilat', $v6['cari']['EUR']['tahsilat'] === 1000050 && $v6['cari']['EUR']['bakiye'] === $v6['cari']['EUR']['faturalanan'] - 1000050);
$r = uc('siparis_cari.php');
ok('Cari: ödeme listesi + XSS kaçışı; form/iptal/POST YOK (v401)', $r['hata'] === null && str_contains($r['govde'], '10.000,50 EUR') && str_contains($r['govde'], 'Test &lt;b&gt;')
    && !str_contains($r['govde'], 'siparis_odeme.php') && !str_contains($r['govde'], 'method="post"') && !str_contains($r['govde'], 'name="islem"'), (string)$r['hata']);
$r = uc('siparis_odemeler.php'); $g = $r['govde'];
ok('ödemeler (yetkili): liste + toplam + 2 pencere', $r['hata'] === null && str_contains($g, 'D1') && str_contains($g, '10.000,50 EUR') && str_contains($g, '100,00 USD')
    && str_contains($g, '<dialog id="odEkleDlg"') && str_contains($g, '<dialog id="odIptalDlg"') && str_contains($g, 'name="islem" value="ekle"') && str_contains($g, 'name="islem" value="iptal"')
    && substr_count($g, 'action="siparis_odeme.php"') === 2 && str_contains($g, 'data-od-iptal="' . (int)$r1['id'] . '"'), (string)$r['hata']);
ok('ödemeler: XSS kaçışlı, satır içi olay yok, yazdırma alanı/tablo kimliği', str_contains($g, 'Test &lt;b&gt;') && !str_contains($g, 'Test <b>') && !preg_match('/\son(click|submit|change)=/i', substr($g, (int)strpos($g, 'class="sip-mod')))
    && str_contains($g, 'id="odYazdirAlan"') && str_contains($g, 'id="odTablo"') && str_contains($g, 'data-od-yazdir') && str_contains($g, 'assets/siparis.js'));
$r = uc('siparis_odemeler.php', ['bas' => $bugun]);
ok('ödemeler: bas filtresi + qs gizli alanı', $r['hata'] === null && !str_contains($r['govde'], '10.000,50 EUR') && str_contains($r['govde'], 'Bu aralıkta ödeme yok') && str_contains($r['govde'], 'name="qs" value="bas=' . $bugun . '"'));
rol(['siparis.read', 'reports.export'], false, 4, ['DEPO1']);
$r = uc('siparis_odemeler.php');
ok('ödemeler (hesap.pay yok): liste var; dialog/POST/düğme yok', $r['hata'] === null && str_contains($r['govde'], '10.000,50 EUR') && !str_contains($r['govde'], '<dialog')
    && !str_contains($r['govde'], 'siparis_odeme.php') && !str_contains($r['govde'], 'data-od-iptal=') && !str_contains($r['govde'], 'data-od-ac='));
rol(['dashboard.read', 'reports.read', 'siparis.read'], false, 5, ['DEPO1']);
$r = uc('siparis_odemeler.php');
ok('ödemeler: izleyici (reports.export yok) 403, gövde boş', $r['hata'] !== null && str_contains($r['hata'], 'forbidden') && $r['govde'] === '', (string)$r['hata']);
rol(['reports.export'], false, 6, ['DEPO1']);
$r = uc('siparis_odemeler.php');
ok('ödemeler: siparis.read yoksa 403', $r['hata'] !== null && str_contains($r['hata'], 'siparis.read'), (string)$r['hata']);
$od = (string)file_get_contents($ROOT . '/siparis_odeme.php');
ok('uç: POST + csrf_check + yetki kapısı yazmadan önce', str_contains($od, 'csrf_check(') && str_contains($od, "REQUEST_METHOD'] !== 'POST'") && strpos($od, 'siparis_odeme_yetkili()') < strpos($od, 'siparis_odeme_ekle('));
ok('uç: PRG → siparis_odemeler.php (qs korunur), Cari\'ye dönmez', substr_count($od, 'Location: siparis_odemeler.php') === 2 && !str_contains($od, 'Location: siparis_cari.php') && str_contains($od, "'?' . \$_POST['qs']"));
$id1 = (int)$r1['id'];
ok('iptal: gerekçesiz reddedilir', !siparis_odeme_iptal($db, $id1, ' ', 3)['ok']);
ok('iptal: gerekçeyle soft iptal; tahsilattan düşer; tekrar iptal reddedilir', siparis_odeme_iptal($db, $id1, 'yanlış giriş', 3)['ok'] && !siparis_odeme_iptal($db, $id1, 'x', 3)['ok'] && siparis_cari_tahsilat_toplam($db, $f6) === ['USD' => 10000] && (int)$db->query('SELECT COUNT(*) FROM siparis_odemeler')->fetchColumn() === 2);

echo "\n=== 7. Fatura fiyatı alanları (v448) ===\n";
ok('fark_metin: işaretli, 2–4 ondalık, sıfır işaretsiz', siparis_cari_fark_metin(800) === '+0,08' && siparis_cari_fark_metin(-1250) === '-0,125' && siparis_cari_fark_metin(-13725) === '-1,3725' && siparis_cari_fark_metin(0) === '0,00');
ok('fiyat_kisa: en az 2, en çok 4 ondalık', siparis_cari_fiyat_kisa(13700) === '1,37' && siparis_cari_fiyat_kisa(13725) === '1,3725' && siparis_cari_fiyat_kisa(14000) === '1,40');
ok('fatura haritası: hks_kv yokken [] (fail soft, sayfa kırılmaz)', siparis_cari_fatura_fiyatlari($db, [1, 2, 3]) === []);
$v7 = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => [], 'fatura' => [$ID['s1'] => ['fiyat' => 11000, 'no' => 'IHR2026000000001', 'tarih' => '2026-10-20', 'iskonto' => 0.0]]]);
$a7 = $bul($v7['yuklenen'], 'TC800001.10');
ok('s1 (EUR; v638 kalibre 10 → 1,2857 €/kg, 14 → 1,1743 €/kg): fatura 1,10 her satırda; fark_kg +1857 / +743 (gelen − kesilen); karşılaştırma = Σ EUR satırı',
    $a7['fatura']['fiyat'] === 11000 && $a7['satirlar'][0]['fatura_kg'] === 11000 && $a7['satirlar'][1]['fatura_kg'] === 11000 && $a7['satirlar'][0]['fark_kg'] === 1857 && $a7['satirlar'][1]['fark_kg'] === 743
    && $a7['karsilastirma']['gram'] === 3840 * 3500 && $a7['karsilastirma']['pc_kurus'] === 1584480 && $a7['karsilastirma']['fatura_kurus'] === intdiv(13440000 * 11000 + 50000, 100000)
    && $a7['karsilastirma']['fark_kurus'] === 1584480 - $a7['karsilastirma']['fatura_kurus'] && $a7['karsilastirma']['fark_kurus'] === 106080, json_encode($a7['karsilastirma']));
ok('fatura olmayan sevkiyatta fatura/karsilastirma null, satırda fatura_kg/fark_kg null', $bul($v7['yuklenen'], 'TC800003.10')['fatura'] === null && $bul($v7['yuklenen'], 'TC800003.10')['karsilastirma'] === null && $a7['satirlar'][0]['fiyat_kg'] !== null);
ok('v488 kesilen: yalnız invoice\'lu EUR sevkiyatlar (s1) toplanır; bakiye alanları değişmez',
    $v7['kesilen'] === ['sevkiyat' => 1, 'gram' => 13440000, 'gelen_kurus' => 1584480, 'kesilen_kurus' => 1478400, 'fark_kurus' => 106080, 'debit_kurus' => 0, 'kalan_fark_kurus' => 106080,
        'gelen_net_kurus' => 1584480, 'kesilen_net_kurus' => 1478400, 'fark_net_kurus' => 106080, 'kalan_fark_net_kurus' => 106080, 'pc_yok' => 0, 'kismi_fiyat' => 0, 'kg_sapma' => 0], json_encode($v7['kesilen']));
ok('v488 kesilen: fatura haritasız hepsi 0', $v['kesilen'] === ['sevkiyat' => 0, 'gram' => 0, 'gelen_kurus' => 0, 'kesilen_kurus' => 0, 'fark_kurus' => 0, 'debit_kurus' => 0, 'kalan_fark_kurus' => 0,
    'gelen_net_kurus' => 0, 'kesilen_net_kurus' => 0, 'fark_net_kurus' => 0, 'kalan_fark_net_kurus' => 0, 'pc_yok' => 0, 'kismi_fiyat' => 0, 'kg_sapma' => 0]);
ok('v488 para_isaretli: + / - / sıfır', siparis_cari_para_isaretli(194600) === '+1.946,00' && siparis_cari_para_isaretli(-49000) === '-490,00' && siparis_cari_para_isaretli(0) === '0,00');
ok('USD satırı (s4) karşılaştırılmaz, özet/cari haritasız ile aynı', $bul($v7['yuklenen'], 'TC800004.10')['karsilastirma'] === null && $v7['cari'] === $v['cari'] && $v7['ozet'] === $v['ozet']);
// v492: OGL debit note — kesilen fazlayı kapatır (kalan = fark + debit); yalnız fiyat farkı debit'i hesaba girer
$dbtL = [['no' => '2029-100001', 'tarih' => '2026-11-02', 'invoice_no' => 'IHR2026000000001DI', 'kurus' => 50000, 'fiyat_farki' => true, 'neden' => 'WRONG PRICE', 'anlasilan' => 45800, 'kesilen' => 46000]];
$v8 = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => [], 'fatura' => [$ID['s1'] => ['fiyat' => 11000, 'no' => 'IHR2026000000001', 'tarih' => '2026-10-20', 'iskonto' => 0.0]],
    'debit' => [$ID['s1'] => ['kurus' => 50000, 'diger_kurus' => 1000, 'liste' => $dbtL], $ID['s3'] => ['kurus' => 0, 'diger_kurus' => 500, 'liste' => []]]]);
$a8 = $bul($v8['yuklenen'], 'TC800001.10');
ok('v492 s1: karsilastirma debit_kurus 50.000, kalan_fark = fark(106.080) + debit; fark_kurus DEĞİŞMEDİ', $a8['karsilastirma']['fark_kurus'] === 106080 && $a8['karsilastirma']['debit_kurus'] === 50000 && $a8['karsilastirma']['kalan_fark_kurus'] === 156080, json_encode($a8['karsilastirma']));
ok('v492 s1: sevkiyat.debit = {kurus 50.000, diger_kurus 1.000, liste}', $a8['debit']['kurus'] === 50000 && $a8['debit']['diger_kurus'] === 1000 && $a8['debit']['liste'] === $dbtL);
ok('v492 s3 (invoice yok): debit gösterilir ama karsilastirma null (kalan fark üretilmez)', $bul($v8['yuklenen'], 'TC800003.10')['debit']['diger_kurus'] === 500 && $bul($v8['yuklenen'], 'TC800003.10')['karsilastirma'] === null);
ok('v492 kesilen/debit toplamları: kesilen.debit_kurus 50.000, kalan 156.080; debit {sevkiyat 1 (v627: yalnız fiyat farkı debiti olan), kurus 50.000, diger 1.500 / 2 sevkiyat}', $v8['kesilen']['debit_kurus'] === 50000 && $v8['kesilen']['kalan_fark_kurus'] === 156080 && $v8['debit'] === ['sevkiyat' => 1, 'kurus' => 50000, 'diger_kurus' => 1500, 'diger_sevkiyat' => 2], json_encode([$v8['kesilen'], $v8['debit']]));
ok('v492: debit bakiyeyi / özeti DEĞİŞTİRMEZ (debit ödemeden zaten düşülmüştür)', $v8['cari'] === $v7['cari'] && $v8['ozet'] === $v7['ozet']);
ok('v492: debit bağlamı yoksa sevkiyat.debit null, toplamlar 0, kalan = fark', $a7['debit'] === null && $v7['debit'] === ['sevkiyat' => 0, 'kurus' => 0, 'diger_kurus' => 0, 'diger_sevkiyat' => 0] && $a7['karsilastirma']['kalan_fark_kurus'] === $a7['karsilastirma']['fark_kurus'] && $a7['karsilastirma']['debit_kurus'] === 0);
$v9 = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => [], 'fatura' => [$ID['s1'] => ['fiyat' => 11000, 'no' => 'IHR2026000000001', 'tarih' => '2026-10-20', 'iskonto' => 0.0]], 'debit' => [$ID['s1'] => ['kurus' => -5, 'diger_kurus' => -1, 'liste' => []]]]);
ok('v492: negatif/bozuk debit değeri 0 sayılır (kalan farkı artırmaz)', $bul($v9['yuklenen'], 'TC800001.10')['karsilastirma']['debit_kurus'] === 0 && $bul($v9['yuklenen'], 'TC800001.10')['debit'] === null);


// v569: OGL iskontosu — tüm tutarlar iskonto SONRASI (net); debit (net kesilir) kapanan farkı tam sıfırlar
echo "\n=== v569: OGL iskontosu (%4) — net tutarlar ===\n";
ok('iskonto: invoice formülü (18.200 kg × 1,37 = 24.934,00 → %4 = 997,36; net 23.936,64); işaretli simetrik; brüt karşılığı yarım yukarı',
    siparis_cari_iskonto(2493400, 400) === 99736 && siparis_cari_net(2493400, 400) === 2393664 && siparis_cari_iskonto(-12880, 400) === -515
    && siparis_cari_brute(12365, 400) === 12880 && siparis_cari_brute(12365, 0) === 12365 && siparis_cari_isk100(4.0) === 400 && siparis_cari_isk100(150.0) === 10000);
$v10 = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => ['EUR' => 100000],
    'fatura' => [$ID['s1'] => ['fiyat' => 11000, 'no' => 'IHR2026000000001', 'tarih' => '2026-10-20', 'iskonto' => 4.0]], 'iskonto_varsayilan' => 3.0]);
$a10 = $bul($v10['yuklenen'], 'TC800001.10'); $b10 = $bul($v10['fiyatli'], 'TC800010.10');
ok('s1: invoice iskontosu %4 → iskonto 63.379, net 1.521.101 (kaynak fatura)', $a10['iskonto_100'] === 400 && $a10['iskonto_kaynak'] === 'fatura' && $a10['iskonto'] === ['EUR' => 63379] && $a10['net'] === ['EUR' => 1521101], json_encode([$a10['iskonto'], $a10['net']]));
ok('invoice\'u olmayan fiyatlı sevkiyat varsayılan %3 alır', $b10['iskonto_100'] === 300 && $b10['iskonto_kaynak'] === 'varsayilan' && $b10['net']['EUR'] === $b10['tutar']['EUR'] - siparis_cari_iskonto($b10['tutar']['EUR'], 300));
$eurBrut = 1586480; $eurNet = 1521101 + $b10['net']['EUR'];
ok('cari EUR: faturalanan = NET toplam, brut/iskonto ayrı, bakiye = net − tahsilat', array_diff_key($v10['cari']['EUR'], ['yuklenen_net' => 1, 'yuklenmemis_net' => 1]) === ['faturalanan' => $eurNet, 'tahsilat' => 100000, 'kesinti' => 0, 'bakiye' => $eurNet - 100000, 'brut' => $eurBrut, 'iskonto' => $eurBrut - $eurNet]
    && $v10['cari']['EUR']['yuklenen_net'] + $v10['cari']['EUR']['yuklenmemis_net'] === $eurNet, json_encode($v10['cari']['EUR']));
ok('karşılaştırma: brüt alanlar aynı; net alanlar iskontolu (gelen 1.521.101 / kesilen 1.419.264 / fark +101.837)', $a10['karsilastirma']['pc_kurus'] === 1584480 && $a10['karsilastirma']['fatura_kurus'] === 1478400
    && $a10['karsilastirma']['pc_net_kurus'] === 1521101 && $a10['karsilastirma']['fatura_net_kurus'] === 1419264 && $a10['karsilastirma']['fark_net_kurus'] === 101837, json_encode($a10['karsilastirma']));
ok('iskonto özeti: oran 400 → 1 sevkiyat, 300 → 2 (EUR s10 + USD s4); varsayılan kullanan 2', $v10['iskonto']['oranlar'] == [400 => 1, 300 => 2] && $v10['iskonto']['varsayilan_sevkiyat'] === 2 && $v10['iskonto']['varsayilan_100'] === 300, json_encode($v10['iskonto']));
// gerçek vaka (PDF): gelen 1,36 / kesilen 1,37, 12.880 kg, %4 → fark −128,80 brüt; OGL debit 123,65 → kalan fark NET 0 (eskiden −5,15 kalıyordu)
$db->prepare("UPDATE siparis_kalemler SET fiyat = ?, fiyat_birim = 'KG', pc_koli = 3680, etkin_koli = 3680, koli_icerik = '3,5 KG', para_birimi = 'EUR' WHERE sevkiyat_id = ? AND kalibre = '10'")->execute([1.36, $ID['s1']]);
$db->prepare("DELETE FROM siparis_kalemler WHERE sevkiyat_id = ? AND kalibre <> '10'")->execute([$ID['s1']]);
$v11 = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => [],
    'fatura' => [$ID['s1'] => ['fiyat' => 13700, 'no' => 'IHR2026000000001', 'tarih' => '2026-10-20', 'iskonto' => 4.0]], 'debit' => [$ID['s1'] => ['kurus' => 12365, 'diger_kurus' => 0, 'liste' => []]]]);
$k11 = $bul($v11['yuklenen'], 'TC800001.10')['karsilastirma'];
ok('vaka: brüt fark −12.880, net fark −12.365, debit 12.365 → kalan NET 0 ve brüt (debit brüt karşılığı 12.880) 0', $k11['fark_kurus'] === -12880 && $k11['fark_net_kurus'] === -12365
    && $k11['debit_brut_kurus'] === 12880 && $k11['kalan_fark_net_kurus'] === 0 && $k11['kalan_fark_kurus'] === 0, json_encode($k11));


// v628: denetim raporu düzeltmeleri
echo "\n=== v628: denetim düzeltmeleri ===\n";
foreach ([['12 PCS 3,5 KG', 3.5], ['10x500g', 5.0], ['10 X 500 GR', 5.0], ['500 G', 0.5], ['12 PCS', null], ['3,5', 3.5], ['ca. 3 kg', 3.0]] as [$g, $b]) {
    ok('v628 koli_kg(' . var_export($g, true) . ')', siparis_cari_koli_kg($g) === $b, var_export(siparis_cari_koli_kg($g), true));
}
$tk = siparis_cari_satir_tutar(5200, 1.375, 3500, 'KG');
ok('v628 KG fiyatı tam hassasiyet: 18.200 kg × 1,375 = 25.025,00 (eskiden 1,38 ile 25.116,00); fiyat_kg 4 ondalık', $tk['tutar'] === 2502500 && $tk['fiyat_kg'] === 13750 && $tk['baz'] === 'kg', json_encode($tk));
$notK = [
    ['no' => 'K1', 'tarih' => $dun, 'pb' => 'EUR', 'amount_kurus' => 1500, 'fiyat_farki' => false],
    ['no' => 'K2', 'tarih' => $dun, 'pb' => 'EUR', 'amount_kurus' => 9999, 'fiyat_farki' => true],
    ['no' => 'K3', 'tarih' => $dun, 'pb' => 'EUR', 'amount_kurus' => 7777, 'fiyat_farki' => false, 'iptal_at' => '2026-11-01 10:00:00'],
    ['no' => 'K4', 'tarih' => $cokEski, 'pb' => 'EUR', 'amount_kurus' => 300, 'fiyat_farki' => false],
    ['no' => 'K5', 'tarih' => $dun, 'pb' => 'usd', 'amount_kurus' => 200],
    ['no' => 'K6', 'tarih' => $dun, 'pb' => 'EUR', 'amount_kurus' => 0],
];
ok('v628 diğer kesinti: fiyat farkı / iptal / 0 / dönem dışı hariç, PB ayrı', siparis_cari_diger_kesinti($notK, $dun, $bugun) === ['EUR' => 1500, 'USD' => 200]
    && siparis_cari_diger_kesinti($notK, '', '') === ['EUR' => 1800, 'USD' => 200], json_encode(siparis_cari_diger_kesinti($notK, $dun, $bugun)));
rol($ADMIN, false, 1, ['DEPO1']);
$vk = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => ['EUR' => 1000], 'kesinti' => ['EUR' => 1500, 'GBP' => 50]]);
ok('v628 bakiye = net − tahsilat − diğer kesinti; yalnız kesintili PB de listelenir', $vk['cari']['EUR']['kesinti'] === 1500 && $vk['cari']['EUR']['bakiye'] === $vk['cari']['EUR']['faturalanan'] - 1000 - 1500
    && $vk['cari']['GBP']['bakiye'] === -50 && $vk['cari']['GBP']['faturalanan'] === 0, json_encode($vk['cari']));
$dv = siparis_cari_devir($db, ['bas' => $bugun], ['bugun' => $bugun, 'kesinti_notlar' => $notK]);
$dvE = $dv['cari']['EUR'] ?? [];
ok('v628 devir: dönem öncesi diğer kesintiler (iptal/fiyat farkı hariç) devirden düşer', $dv !== null && $dv['tarih'] === $dun && ($dvE['kesinti'] ?? null) === 1800
    && $dvE['bakiye'] === $dvE['faturalanan'] - $dvE['tahsilat'] - 1800, json_encode($dv));
// kısmen fiyatlı + invoice net kg → ölçekleme YOK; invoice'lu ama PC'siz → pc_yok; koli 0 fiyatlı kalem tutar yazmaz
$ID['k1'] = sev($db, ['order_ref' => 'TC800021.10', 'durum' => 'mail_gonderildi', 'yukleme_tarihi' => $dun]);
kalem($db, $ID['k1'], ['kalibre' => '10', 'sira' => 1, 'koli_icerik' => '5 KG', 'po_palet' => 1, 'etkin_koli' => 100, 'fiyat' => 1.0, 'para_birimi' => 'EUR', 'fiyat_birim' => 'KG']);
kalem($db, $ID['k1'], ['kalibre' => '12', 'sira' => 2, 'koli_icerik' => '5 KG', 'po_palet' => 1, 'etkin_koli' => 100]);
$ID['k2'] = sev($db, ['order_ref' => 'TC800022.10', 'durum' => 'mail_gonderildi', 'yukleme_tarihi' => $dun]);
kalem($db, $ID['k2'], ['kalibre' => '10', 'koli_icerik' => '5 KG', 'po_palet' => 1, 'etkin_koli' => 0, 'fiyat' => 2.0, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR']);
$vq = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => [], 'fatura' => [
    $ID['k1'] => ['fiyat' => 9000, 'no' => 'IHR2026000000021', 'tarih' => $dun, 'iskonto' => 0.0, 'net_gram' => 1000000],
    $ID['s3'] => ['fiyat' => 9000, 'no' => 'IHR2026000000003', 'tarih' => $dun, 'iskonto' => 0.0]]]);
$kq = $bul($vq['yuklenen'], 'TC800021.10')['karsilastirma'];
ok('v628 kısmen fiyatlı: invoice kg\'ına ÖLÇEKLENMEZ (fiyatlı 500 kg × 1,00 vs × 0,90), işaretli, sapma %100', $kq['kg_kaynak'] === 'siparis' && $kq['kismi_fiyat'] === true && $kq['gram'] === 500000
    && $kq['pc_kurus'] === 50000 && $kq['fatura_kurus'] === 45000 && $kq['kg_sapma_yuzde'] === 100, json_encode($kq));
ok('v628 kesilen: kısmi 1 · invoice\'lu PC\'siz (s3) pc_yok 1 · sapma 1', $vq['kesilen']['kismi_fiyat'] === 1 && $vq['kesilen']['pc_yok'] === 1 && $vq['kesilen']['kg_sapma'] === 1, json_encode($vq['kesilen']));
$k2 = $bul($vq['yuklenen'], 'TC800022.10') ?? $bul($vq['fiyatli'], 'TC800022.10');
ok('v628 koli 0 kalem: fiyatı olsa da sevkiyat 0,00 tutarla "fiyatlı" sayılmaz', $k2 !== null && $k2['tutar'] === [] && $k2['fiyatli'] === false && $bul($vq['fiyatli'], 'TC800022.10') === null);
ok('v628 depo dışı OGL sevkiyatı: DEPO1 → var (DEPO2/DEPOL), kısıtsız → yok', siparis_cari_depo_disi_var($db) === true);
rol($ADMIN, true, 1, null);
ok('v628 depo kısıtı yoksa depo_disi_var false', siparis_cari_depo_disi_var($db) === false);
rol(['siparis.read', 'reports.export'], false, 3, ['DEPO1']);
$rv = uc('siparis_cari.php');
$gv = $rv['govde'];
ok('v628 sayfa (başka depoda OGL sevkiyatı var): tahsilat/bakiye hesaplanmaz uyarısı, 200', $rv['hata'] === null && str_contains($gv, 'OGL ödemeleri ve kesintileri depoya göre ayrılmadığı için bu depoda tahsilat ve bakiye hesaplanmaz'), (string)$rv['hata']);
ok('v628 sayfa: Diğer OGL kesintisi sütunu; Fiyat farkı tablosu 16 sütun; geçmiş dönem değil → tarihsiz dahil', str_contains($gv, 'Diğer OGL kesintisi (dönem)') && str_contains($gv, 'Tarihsiz siparişler dahil'));
ok('v628 sayfa: ödeme/kesinti yazma bağlantıları yetkisiz rolde yok', !str_contains($gv, 'Kesinti ekle / bağla') && !str_contains($gv, 'href="siparis_kesinti.php'));
$db->exec("UPDATE siparis_sevkiyatlar SET deleted_at = '2026-11-01 00:00:00' WHERE depo = 'DEPOL'");   // limit testinin 1001 sevkiyatı (kesildi → bakiye yok) bu kontrolü bozmasın
rol($ADMIN, true, 1, null);
$ra = uc('siparis_cari.php');
ok('v628 sayfa (yönetici, depo kısıtı yok): bakiye hesaplanır (devirli), uyarı yok, yazma bağlantıları var', $ra['hata'] === null && !str_contains($ra['govde'], 'bu depoda tahsilat ve bakiye hesaplanmaz')
    && str_contains($ra['govde'], 'sonu) + dönem satışı (net) − dönem tahsilatı − diğer OGL kesintileri') && str_contains($ra['govde'], 'siparis_odemeler.php'), (string)$ra['hata']);
rol(['siparis.read', 'reports.export'], false, 3, ['DEPO1']);
$rh = uc('siparis_cari.php', ['bas' => $cokEski, 'bit' => $dun]);
ok('v628 sayfa: geçmiş dönem → "Tarihsiz siparişler hariç"', $rh['hata'] === null && str_contains($rh['govde'], 'Tarihsiz siparişler hariç (geçmiş dönem)') && !str_contains($rh['govde'], 'TC800008.10'));

echo "\n=== v635: bir sevkiyat, birden çok e-fatura (Invoice › Faturalar) ===\n";
$lst = siparis_inv_liste_coz(['satirlar' => [
    ['no' => 'IHR2026000000071', 'tarih' => '2026-10-20', 'parti' => 'P-A', 'net_kg' => '7000', 'fiyat' => '1.10', 'iskonto' => '4', 'efatura_toplam' => ''],
    ['no' => 'IHR2026000000072', 'tarih' => '2026-10-21', 'parti' => 'P-B', 'net_kg' => '6440', 'fiyat' => '1.20', 'iskonto' => '4', 'efatura_toplam' => '']]]);
$fo = siparis_cari_fatura_liste_ozet($lst);
$vl = siparis_cari_veri(siparis_cari_oku($db, siparis_cari_filtre([], $bugun)), ['bugun' => $bugun, 'tahsilat' => [], 'fatura' => [$ID['s1'] => $fo]]);
$al = $bul($vl['yuklenen'], 'TC800001.10'); $kl = $al['karsilastirma'];
$brL = $lst[0]['brut_kurus'] + $lst[1]['brut_kurus']; $netL = $lst[0]['net_kurus'] + $lst[1]['net_kurus'];
ok('v635 karşılaştırma: kesilen = faturaların brüt TOPLAMI, kesilen net = faturaların net TOPLAMI (ağırlıklı fiyattan yeniden hesap YOK)',
    $kl !== null && $kl['kg_kaynak'] === 'invoice' && $kl['gram'] === 13440000 && $kl['fatura_kurus'] === $brL && $kl['fatura_net_kurus'] === $netL && $brL === 770000 + 772800, json_encode($kl));
ok('v635 sevkiyat fatura: iki numara + brut_kurus; tek invoice\'ta faturalar [] / brut_kurus null', siparis_cari_fatura_nolar($al['fatura']) === ['IHR2026000000071', 'IHR2026000000072'] && $al['fatura']['brut_kurus'] === $brL
    && $v7 !== null && ($bul($v7['yuklenen'], 'TC800001.10')['fatura']['faturalar'] ?? null) === [] && array_key_exists('brut_kurus', (array)$bul($v7['yuklenen'], 'TC800001.10')['fatura']) && $bul($v7['yuklenen'], 'TC800001.10')['fatura']['brut_kurus'] === null);
ok('v635 kesilen özeti liste neti ile', $vl['kesilen']['kesilen_net_kurus'] === $netL && $vl['kesilen']['kesilen_kurus'] === $brL);
$db->exec('CREATE TABLE IF NOT EXISTS hks_kv (anahtar VARCHAR(60) PRIMARY KEY, deger MEDIUMTEXT)');
$db->prepare('REPLACE INTO hks_kv (anahtar, deger) VALUES (?, ?)')->execute(['siparis_faturalar_' . $ID['s1'], json_encode(['satirlar' => [
    ['no' => 'IHR2026000000071', 'tarih' => '2026-10-20', 'parti' => 'P-A', 'net_kg' => 7000, 'fiyat' => '1.10', 'iskonto' => 4.0, 'efatura_toplam' => ''],
    ['no' => 'IHR2026000000072', 'tarih' => '2026-10-21', 'parti' => 'P-B', 'net_kg' => 6440, 'fiyat' => '1.20', 'iskonto' => 4.0, 'efatura_toplam' => '']]])]);
rol(['siparis.read', 'reports.export'], true, 1, null);
$rl = uc('siparis_cari.php');
$yk = (string)(preg_match('~id="sc-p-yuklenen".*?</section>~s', $rl['govde'], $m) ? $m[0] : '');
$ff = (string)(preg_match('~id="sc-p-fiyat-farki".*?</section>~s', $rl['govde'], $m) ? $m[0] : '');
ok('v635 sayfa Yüklenen: "Fatura no" sütunu + iki numara alt alta', $rl['hata'] === null && str_contains($yk, '<th>Fatura no</th>') && str_contains($yk, 'IHR2026000000071<br>IHR2026000000072'), (string)$rl['hata']);
ok('v635 sayfa Fiyat farkı: her faturanın kg × fiyat · net · parti satırı', str_contains($ff, 'IHR2026000000071<span class="sc-alt">7.000 kg × 1,10') && str_contains($ff, 'parti P-B'));
ok('v635 sayfa Fiyatlandırılmış: başlık bandında "Fatura no: … / …"', str_contains($rl['govde'], '<strong>Fatura no:</strong> IHR2026000000071 / IHR2026000000072'));
rol(['siparis.read', 'reports.export'], false, 3, null);   // beyan okuma YOK
$rp = uc('siparis_cari.php');
$ffp = (string)(preg_match('~id="sc-p-fiyat-farki".*?</section>~s', $rp['govde'], $m) ? $m[0] : '');
ok('v635 sayfa: beyan okuyamayan rol fatura numaralarını görür ama parti no GÖRMEZ', $rp['hata'] === null && str_contains($ffp, 'IHR2026000000071<span class="sc-alt">7.000 kg × 1,10') && !str_contains($rp['govde'], 'parti P-A') && !str_contains($rp['govde'], 'P-B'), (string)$rp['hata']);

// v638: KOLİ bazlı tutar = koli × koli fiyatı (v398 kg-yuvarlama kuralı tutar için kalktı). Gerçek vaka (OGL debit 339DI / 340DI "WRONG PRICE"):
// 5200 koli × 4,78 €/koli (3,5 kg), %4 iskonto, e-fatura 18.200 kg × 1,37. Eski hesap gelen = 18.200 × 1,37 = 24.934,00 → fark 0, debit 74,88 kalan fark +74,88 bırakıyordu.
echo "\n=== v638: KOLİ bazlı tutar = koli × koli fiyatı ===\n";
require_once $ROOT . '/config/siparis_denge.php';
$t638 = siparis_cari_satir_tutar(5200, 4.78, 3500, 'CAR');
ok('v638 satır: 5200 × 4,78 = 24.856,00 (eski 1,37 €/kg × 18.200 = 24.934,00); fiyat_koli 47800; fiyat_kg 1,3657 (on-binde, tek yuvarlama)',
    $t638 === ['baz' => 'koli', 'fiyat_koli' => 47800, 'fiyat_kg' => 13657, 'tutar' => 2485600] && siparis_cari_para($t638['tutar']) === '24.856,00' && siparis_cari_fiyat_kisa($t638['fiyat_kg']) === '1,3657', json_encode($t638));
$t508 = siparis_cari_satir_tutar(3840, 5.08, 3500, 'KOLI');
ok('v638 satır: 3840 × 5,08 = 19.507,20 (eski 1,45 €/kg × 13.440 = 19.488,00 → −19,20); fiyat_kg 1,4514',
    $t508['tutar'] === 1950720 && $t508['fiyat_kg'] === 14514 && $t508['tutar'] - intdiv(13440000 * 14500 + 50000, 100000) === 1920, json_encode($t508));
ok('v638 satır: 4,80 €/koli → fiyat_kg 1,3714 (eski 1,37); tutar 100 × 4,80 = 480,00', siparis_cari_satir_tutar(100, 4.80, 3500, null) === ['baz' => 'koli', 'fiyat_koli' => 48000, 'fiyat_kg' => 13714, 'tutar' => 48000]);
$ID['v638a'] = sev($db, ['order_ref' => 'TC800638.10', 'durum' => 'mail_gonderildi', 'yukleme_tarihi' => $dun, 'alici_kodu' => '1099638', 'alici_adi' => 'LIDL TST', 'plakalar' => '34TST638']);
kalem($db, $ID['v638a'], ['kalibre' => '14', 'aciklama' => 'Testfruit 14 PC', 'koli_icerik' => '3,5 KG', 'po_palet' => 26, 'etkin_palet' => 26, 'etkin_koli' => 5200, 'pc_koli' => 5200, 'fiyat' => 4.78, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR', 'fiyat_tarihi' => $dun]);
$ID['v638b'] = sev($db, ['order_ref' => 'TC800639.10', 'durum' => 'mail_gonderildi', 'yukleme_tarihi' => $dun, 'alici_kodu' => '1099638', 'alici_adi' => 'LIDL TST', 'plakalar' => '34TST639']);
kalem($db, $ID['v638b'], ['kalibre' => '12', 'aciklama' => 'Testfruit 12 PC', 'koli_icerik' => '3,5 KG', 'po_palet' => 24, 'etkin_palet' => 24, 'etkin_koli' => 3840, 'pc_koli' => 3840, 'fiyat' => 5.08, 'para_birimi' => 'EUR', 'fiyat_birim' => 'CAR', 'fiyat_tarihi' => $dun]);
$fat638 = [$ID['v638a'] => ['fiyat' => 13700, 'no' => 'IHR2026000000638', 'tarih' => '2026-10-20', 'iskonto' => 4.0, 'net_gram' => 18200000],
           $ID['v638b'] => ['fiyat' => 14500, 'no' => 'IHR2026000000639', 'tarih' => '2026-10-21', 'iskonto' => 4.0, 'net_gram' => 13440000]];
$f638 = siparis_cari_filtre(['alici' => '1099638'], $bugun);
$v638 = siparis_cari_veri(siparis_cari_oku($db, $f638), ['bugun' => $bugun, 'tahsilat' => [], 'fatura' => $fat638]);
$a638 = $bul($v638['yuklenen'], 'TC800638.10'); $k638 = $a638['karsilastirma'];
ok('v638 sevkiyat: gelen brüt 24.856,00, iskonto 994,24, net 23.861,76 (kaynak fatura %4)', $a638['tutar'] === ['EUR' => 2485600] && $a638['iskonto'] === ['EUR' => 99424] && $a638['net'] === ['EUR' => 2386176] && $a638['iskonto_kaynak'] === 'fatura', json_encode([$a638['tutar'], $a638['iskonto'], $a638['net']]));
ok('v638 karşılaştırma (debit yok): gelen net 23.861,76 · kesilen net 23.936,64 · fark net −74,88 (brüt 24.856,00 − 24.934,00 = −78,00)',
    $k638['kg_kaynak'] === 'invoice' && $k638['gram'] === 18200000 && $k638['pc_kurus'] === 2485600 && $k638['fatura_kurus'] === 2493400 && $k638['fark_kurus'] === -7800
    && $k638['pc_net_kurus'] === 2386176 && $k638['fatura_net_kurus'] === 2393664 && $k638['fark_net_kurus'] === -7488 && $k638['kalan_fark_net_kurus'] === -7488, json_encode($k638));
ok('v638 satır fark / kg: gelen 1,3657 − kesilen 1,37 = −0,0043', $a638['satirlar'][0]['fiyat_kg'] === 13657 && $a638['satirlar'][0]['fark_kg'] === -43 && siparis_cari_fark_metin($a638['satirlar'][0]['fark_kg']) === '-0,0043');
$v638d = siparis_cari_veri(siparis_cari_oku($db, $f638), ['bugun' => $bugun, 'tahsilat' => [], 'fatura' => $fat638, 'debit' => [$ID['v638a'] => ['kurus' => 7488, 'diger_kurus' => 0, 'liste' => []]]]);
$k638d = $bul($v638d['yuklenen'], 'TC800638.10')['karsilastirma'];
ok('v638 OGL debit 74,88 (WRONG PRICE 4,58 / 4,60) → kalan fark NET 0, brüt 0 (debit brüt karşılığı 78,00)',
    $k638d['debit_kurus'] === 7488 && $k638d['debit_brut_kurus'] === 7800 && $k638d['kalan_fark_net_kurus'] === 0 && $k638d['kalan_fark_kurus'] === 0, json_encode($k638d));
ok('v638 OGL\'nin kendi hesabı: 4,78 × 0,96 = 4,5888 / koli (anlaşılan) vs eski 1,37 × 3,5 × 0,96 = 4,6032 → 5200 koli farkı 74,88',
    intdiv(5200 * (46032 - 45888) + 50, 100) === 7488);
$b638 = $bul($v638d['yuklenen'], 'TC800639.10')['karsilastirma'];
ok('v638 5,08 €/koli: gelen brüt 19.507,20, kesilen 13.440 kg × 1,45 = 19.488,00 → fark +19,20 (eski hesapta 0 görünüyordu)',
    $b638['pc_kurus'] === 1950720 && $b638['fatura_kurus'] === 1948800 && $b638['fark_kurus'] === 1920, json_encode($b638));
ok('v638 cari: yüklenen net = Σ (koli × koli fiyatı) − %4; bakiye debit\'ten etkilenmez',
    $v638d['cari']['EUR']['brut'] === 2485600 + 1950720 && $v638d['cari']['EUR']['faturalanan'] === 2386176 + (1950720 - siparis_cari_iskonto(1950720, 400)) && $v638d['cari']['EUR'] === $v638['cari']['EUR'], json_encode($v638d['cari']['EUR']));
$dz638 = siparis_denge_satirlar($v638d);
$dzA = null; foreach ($dz638 as $r) if ($r['order_ref'] === 'TC800638.10') $dzA = $r;
ok('v638 Fiyat Dengeleme: düzeltilmiş tutarlar — TC800638.10 fark −78,00 brüt, debit 74,88 → kalan 0 (brüt ve net); pc_fiyat 1,3657',
    $dzA !== null && $dzA['pc_kurus'] === 2485600 && $dzA['fark_kurus'] === -7800 && $dzA['kalan_fark_kurus'] === 0 && $dzA['kalan_fark_net_kurus'] === 0 && $dzA['pc_fiyat'] === 13657, json_encode($dzA));

siparis_test_bitir();
