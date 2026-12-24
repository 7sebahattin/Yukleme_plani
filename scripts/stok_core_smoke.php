<?php
// =========================================================
// scripts/stok_core_smoke.php — Stok (muhasebe) çekirdeği (config/stok_core.php) davranış testleri — Parça A
//   php scripts/stok_core_smoke.php      → çıkış kodu 0 = hepsi geçti
// Geçici dosya SQLite + stub auth; canlı DB'ye HİÇ dokunmaz. Kapsam: şema/tohum · kapı · miktar ayrıştırma/biçim · fiş no · geri ·
// kart CRUD (TR-duyarsız kod, ana birim kilidi, sil/hareketli) · liste/bakiye/depo filtresi · hareket listesi (yürüyen bakiye) ·
// maliyet motoru (ağırlıklı ortalama, eksi stok, ters satır) · tanımlar (sistem kilidi, kullanımda) · içe aktar (idempotent) · audit ·
// v611 (§20–24): ek şema fail-soft + migrate idempotent + md_id · dara ayrıştırma · ambalaj/HKS · hızlı ekleme/eksikler · Depo Tanımları kuralı.
// Parça B (§12–19): fiş doğrulama · giriş/çıkış/transfer defteri (v558: dönüşüm türü kaldırıldı) · yetersiz stok/eksiye izin · idempotent · iptal · cari bağı · kantar.
// =========================================================
require_once __DIR__ . '/_stok_test_lib.php';
$db = db();
$IS_ADMIN = true; $UID = 1;
function say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }
function audit_say(string $eylem): int { return say('audit_log', "module = 'stok' AND action = ?", [$eylem]); }

echo "=== 1. Şema / tohum ===\n";
ok('kurulum öncesi stok_hazir() = false', !stok_hazir($db));
ok('stok_tablolar: 5 tablo, hepsi CREATE TABLE IF NOT EXISTS, FK/ALTER yok', count(stok_tablolar()) === 5
    && !array_filter(stok_tablolar(), fn($d) => !str_starts_with($d, 'CREATE TABLE IF NOT EXISTS') || preg_match('/FOREIGN KEY|ALTER TABLE/i', $d)));
$rap = stok_t_sema_kur($db);
ok('stok_migrate: 5 tablo oluşturuldu', count($rap) === 5 && !array_filter($rap, fn($r) => $r['durum'] !== 'olusturuldu'), json_encode($rap, JSON_UNESCAPED_UNICODE));
ok('stok_hazir() = true', stok_hazir($db));
ok('tohum: 1 grup (Genel) + 4 giriş + 6 çıkış nedeni, hepsi sistem kodlu (grup hariç)', say('stok_tanimlar', "tur='grup'") === 1 && say('stok_tanimlar', "tur='giris_neden' AND kod IS NOT NULL") === 4
    && say('stok_tanimlar', "tur='cikis_neden' AND kod IS NOT NULL") === 6 && say('stok_tanimlar', "tur='grup' AND kod IS NULL") === 1);
$rap2 = stok_migrate($db);
ok('ikinci migrate: hepsi "var", tohum çoğalmaz', !array_filter($rap2, fn($r) => $r['durum'] !== 'var') && say('stok_tanimlar') === 11);

echo "\n=== 2. Kapı ===\n";
ok('stok_can(read|write|delete|admin) admin için true', stok_can('read') && stok_can('write') && stok_can('delete') && stok_can('admin'));
ok('stok_can bilinmeyen eylem false', !stok_can('sil') && !stok_can(''));
$IS_ADMIN = false;
ok('yönetici değilse hepsi false (stok.read/write izinleri olsa bile)', (function () { global $PERMS; $PERMS = ['stok.read', 'stok.write']; $r = !stok_can('read') && !stok_can('write'); $PERMS = []; return $r; })());
$IS_ADMIN = true;
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'fetch';
ok('stok_json_mi: X-Requested-With fetch', stok_json_mi());
unset($_SERVER['HTTP_X_REQUESTED_WITH']);
ok('stok_json_mi: düz istek false', !stok_json_mi());

echo "\n=== 3. Miktar ayrıştırma / biçim ===\n";
$durumlar = [
    ['1.250', 'kg', 1250000], ['1250', 'kg', 1250000], ['12.500.000', 'kg', 12500000000], ['1250,5', 'lt', 1250500], ['1.234,567', 'lt', 1234567], ['12.5', 'lt', 12500],
    [' 1 250 ', 'adet', 1250000], [5, 'kg', 5000], ['1250,5', 'kg', null], ['12.5', 'kg', null], ['0', 'kg', null], ['-5', 'kg', null], ['abc', 'kg', null],
    ['1,2345', 'lt', null], ['', 'kg', null], [[1], 'kg', null], [true, 'kg', null], ['9999999999999', 'kg', null], ['0,001', 'm', 1],
];
foreach ($durumlar as [$g, $b, $bek]) ok('stok_miktar_coz(' . json_encode($g) . ", $b) = " . json_encode($bek), stok_miktar_coz($g, $b) === $bek, json_encode(stok_miktar_coz($g, $b)));
foreach ([[18450000, 'kg', '18.450'], [1250500, 'lt', '1.250,5'], [-350000, 'kg', '-350'], [0, 'kg', '0'], [12500, 'lt', '12,5'], [1000, 'm', '1'], [999, 'kg', '1'], [1234567, 'lt', '1.234,567']] as [$m, $b, $bek]) {
    ok("stok_miktar_bicim($m, $b) = $bek", stok_miktar_bicim($m, $b) === $bek, stok_miktar_bicim($m, $b));
}
ok('stok_milli_db: 1250500 → "1250.500", -350000 → "-350.000", 5 → "0.005"', stok_milli_db(1250500) === '1250.500' && stok_milli_db(-350000) === '-350.000' && stok_milli_db(5) === '0.005');
ok('stok_milli: "1250.500" → 1250500; null → 0', stok_milli('1250.500') === 1250500 && stok_milli(null) === 0 && stok_milli(12.5) === 12500);
ok('stok_birim_tam_mi: kg/adet/kasa tam; lt/m kesirli', stok_birim_tam_mi('kg') && stok_birim_tam_mi('adet') && stok_birim_tam_mi('kasa') && !stok_birim_tam_mi('lt') && !stok_birim_tam_mi('m'));
ok('stok_birimler: 11 birim (v611: + rulo, top, set; hepsi tam sayı)', array_keys(stok_birimler()) === ['kg', 'adet', 'kasa', 'palet', 'paket', 'koli', 'lt', 'm', 'rulo', 'top', 'set']
    && stok_birim_tam_mi('rulo') && stok_birim_tam_mi('top') && stok_birim_tam_mi('set') && stok_miktar_coz('2,5', 'rulo') === null && stok_miktar_coz('3', 'set') === 3000);
ok('stok_kdv_oranlari = [0,1,10,20]', stok_kdv_oranlari() === [0, 1, 10, 20]);

echo "\n=== 4. Fiş no / geri / sabitler ===\n";
ok('stok_fis_no giris → GRS-2026-000123', stok_fis_no('giris', '2026-11-13', 123) === 'GRS-2026-000123');
ok('stok_fis_no cikis/transfer önekleri; bilinmeyen tür STK', stok_fis_no('cikis', '2026-01-01', 1) === 'CKS-2026-000001' && stok_fis_no('transfer', '2026-01-01', 2) === 'TRF-2026-000002'); 
ok('stok_fis_turleri: 3 tür (v558: dönüşüm yok), sayfalar', array_keys(stok_fis_turleri()) === ['giris', 'cikis', 'transfer'] && stok_fis_turleri()['transfer']['sayfa'] === 'transfer_fisleri.php'
    && stok_fis_turleri()['giris']['sayfa'] === 'stok_giris_fisleri.php' && !isset(stok_fis_turleri()['donusum']));
foreach (['stok_kartlari.php?id=3' => 'stok_kartlari.php?id=3', 'stok_tanimlari.php?sekme=grup' => 'stok_tanimlari.php?sekme=grup', 'transfer_fisleri.php' => 'transfer_fisleri.php',
    'cari_kartlari.php' => 'stok_kartlari.php', 'https://ornek.test/stok_kartlari.php' => 'stok_kartlari.php', "stok_kartlari.php\r\nX: 1" => 'stok_kartlari.php', 'stok.php' => 'stok_kartlari.php',
    '/stok_kartlari.php' => 'stok_kartlari.php', '../stok_kartlari.php' => 'stok_kartlari.php'] as $g => $bek) {
    ok('stok_geri_guvenli(' . json_encode($g) . ") = $bek", stok_geri_guvenli($g) === $bek);
}
ok('stok_geri_guvenli(dizi) = varsayılan', stok_geri_guvenli(['x']) === 'stok_kartlari.php');

echo "\n=== 5. Kart CRUD ===\n";
ok('stok_kod_oner: boş tabloda STK-0001', stok_kod_oner($db) === 'STK-0001');
$a0 = audit_say('create');
$r = stok_kart_kaydet($db, ['ad' => 'Deneme Ürün', 'tip' => 'urun', 'ana_birim' => 'kg'], 1);
ok('kart_kaydet: kod boş → STK-0001, aktif=1, kdv varsayılan 1', $r['ok'] && ($k1 = stok_kart_oku($db, (int)$r['id'])) && $k1['kod'] === 'STK-0001' && (int)$k1['aktif'] === 1 && (int)$k1['kdv_orani'] === 1, json_encode($r, JSON_UNESCAPED_UNICODE));
$id1 = (int)$r['id'];
ok('audit create +1', audit_say('create') === $a0 + 1);
$r = stok_kart_kaydet($db, ['ad' => 'İkinci Kart', 'kod' => 'kiraz-1', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'cevrim_birim' => 'koli', 'cevrim_katsayi' => '24', 'kdv_orani' => '20', 'barkod' => '8690 0000 0001 2', 'kritik_seviye' => '1.000'], 1);
$k2 = $r['ok'] ? stok_kart_oku($db, (int)$r['id']) : null;
ok('kart_kaydet: kod büyük harfe (TR: kiraz → KİRAZ-1), çevrim 24, kdv 20, barkod boşluksuz, kritik 1000', $k2 && $k2['kod'] === 'KİRAZ-1' && $k2['cevrim_birim'] === 'koli'
    && stok_milli($k2['cevrim_katsayi']) === 24000 && (int)$k2['kdv_orani'] === 20 && $k2['barkod'] === '8690000000012' && stok_milli($k2['kritik_seviye']) === 1000000, json_encode($k2, JSON_UNESCAPED_UNICODE));
$id2 = (int)$r['id'];
ok('stok_kod_oner: STK-0002 (yalnız STK-\\d+ sayılır)', stok_kod_oner($db) === 'STK-0002');
$hatali = [
    'kod çakışması (büyük/küçük)' => [['ad' => 'X Kart', 'kod' => 'stk-0001'], 'kod'],
    'kod çakışması TR-duyarsız (KIRAZ-1 == KİRAZ-1)' => [['ad' => 'X Kart', 'kod' => 'KIRAZ-1'], 'kod'],
    'kod geçersiz karakter' => [['ad' => 'X Kart', 'kod' => 'A B'], 'kod'],
    'ad kısa' => [['ad' => 'X'], 'ad'],
    'tip geçersiz' => [['ad' => 'X Kart', 'tip' => 'hizmet'], 'tip'],
    'ana birim geçersiz' => [['ad' => 'X Kart', 'ana_birim' => 'ton'], 'ana_birim'],
    'çevrim = ana birim' => [['ad' => 'X Kart', 'ana_birim' => 'kg', 'cevrim_birim' => 'kg', 'cevrim_katsayi' => '1'], 'cevrim_birim'],
    'katsayı var, çevrim birimi yok' => [['ad' => 'X Kart', 'cevrim_katsayi' => '8'], 'cevrim_birim'],
    'çevrim katsayısı geçersiz' => [['ad' => 'X Kart', 'cevrim_birim' => 'kasa', 'cevrim_katsayi' => '0'], 'cevrim_katsayi'],
    'KDV 18 geçersiz' => [['ad' => 'X Kart', 'kdv_orani' => '18'], 'kdv_orani'],
    'kg kritik seviye kesirli' => [['ad' => 'X Kart', 'ana_birim' => 'kg', 'kritik_seviye' => '12,5'], 'kritik_seviye'],
    'barkod geçersiz' => [['ad' => 'X Kart', 'barkod' => '<script>'], 'barkod'],
    'grup yok' => [['ad' => 'X Kart', 'grup_id' => '999'], 'grup_id'],
];
foreach ($hatali as $ad => [$g, $alan]) {
    $r = stok_kart_kaydet($db, $g, 1);
    ok("kart_kaydet reddi: $ad → alanlar.$alan", !$r['ok'] && isset($r['alanlar'][$alan]), json_encode($r, JSON_UNESCAPED_UNICODE));
}
ok('reddedilen kayıtlar yazılmadı (2 kart)', say('stok_kartlar') === 2);
$r = stok_kart_kaydet($db, ['ad' => 'Sıvı Ürün', 'ana_birim' => 'lt', 'kritik_seviye' => '12,5'], 1);
ok('lt kartta kesirli kritik seviye kabul (12,5 → 12.500)', $r['ok'] && stok_milli(stok_kart_oku($db, (int)$r['id'])['kritik_seviye']) === 12500);
$id3 = (int)$r['id'];
$au = audit_say('update');
$r = stok_kart_kaydet($db, ['ad' => 'Deneme Ürün (güncel)', 'kod' => 'STK-0001', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1'], 1, $id1);
ok('güncelle: ad değişti, audit update +1', $r['ok'] && stok_kart_oku($db, $id1)['ad'] === 'DENEME ÜRÜN (GÜNCEL)' && audit_say('update') === $au + 1);
$r = stok_kart_kaydet($db, ['ad' => 'Deneme Ürün (güncel)', 'kod' => 'STK-0001', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1'], 1, $id1);
ok('değişiklik yoksa UPDATE/audit yok', $r['ok'] && audit_say('update') === $au + 1);
$r = stok_kart_kaydet($db, ['ad' => 'Deneme Ürün (güncel)', 'kod' => 'STK-0001', 'ana_birim' => 'adet'], 1, $id1);
ok('hareketsiz kartta ana birim değişebilir', $r['ok'] && stok_kart_oku($db, $id1)['ana_birim'] === 'adet');
stok_kart_kaydet($db, ['ad' => 'Deneme Ürün (güncel)', 'kod' => 'STK-0001', 'ana_birim' => 'kg'], 1, $id1);
ok('olmayan kart güncellenemez', !stok_kart_kaydet($db, ['ad' => 'Yok'], 1, 9999)['ok']);

$fid = stok_t_fis($db, 'giris', '2026-11-01', 'Merkez Depo', [[$id1, 'Merkez Depo', 1000000, 1400000]], 'Alış');
ok('stok_kart_hareket_say: fiş satırı + defter satırı = 2', stok_kart_hareket_say($db, $id1) === 2);
$r = stok_kart_kaydet($db, ['ad' => 'Deneme Ürün (güncel)', 'kod' => 'STK-0001', 'ana_birim' => 'adet'], 1, $id1);
ok('hareketli kartta ana birim DEĞİŞMEZ (alanlar.ana_birim)', !$r['ok'] && isset($r['alanlar']['ana_birim']) && stok_kart_oku($db, $id1)['ana_birim'] === 'kg');
$r = stok_kart_kaydet($db, ['ad' => 'Deneme Ürün (güncel)', 'kod' => 'STK-0001', 'ana_birim' => 'kg', 'cevrim_birim' => 'kasa', 'cevrim_katsayi' => '8'], 1, $id1);
ok('hareketli kartta çevrim birimi eklenebilir', $r['ok'] && stok_kart_oku($db, $id1)['cevrim_birim'] === 'kasa');

$ad0 = audit_say('deactivate');
$r = stok_kart_durum($db, $id1, false, 1);
ok('pasifleştir: bakiye 1000 kg → uyarı döner, aktif=0, audit deactivate', $r['ok'] && $r['uyari'] !== null && (int)stok_kart_oku($db, $id1)['aktif'] === 0 && audit_say('deactivate') === $ad0 + 1);
$r = stok_kart_durum($db, $id1, true, 1);
ok('aktifleştir: uyarı yok, audit activate', $r['ok'] && $r['uyari'] === null && (int)stok_kart_oku($db, $id1)['aktif'] === 1 && audit_say('activate') >= 1);
$r = stok_kart_durum($db, $id2, false, 1);
ok('hareketsiz kart pasifleştirilirken uyarı yok', $r['ok'] && $r['uyari'] === null);
stok_kart_durum($db, $id2, true, 1);
$r = stok_kart_sil($db, $id1, 1);
ok('hareketli kart silinemez (kod hareketli)', !$r['ok'] && ($r['kod'] ?? '') === 'hareketli' && stok_kart_oku($db, $id1) !== null);
$adl = audit_say('delete');
$r = stok_kart_sil($db, $id3, 1);
ok('hareketsiz kart silinir, audit delete', $r['ok'] && stok_kart_oku($db, $id3) === null && audit_say('delete') === $adl + 1);
ok('olmayan kart silinemez', !stok_kart_sil($db, 9999, 1)['ok']);

echo "\n=== 6. Liste / bakiye / depo filtresi ===\n";
stok_t_fis($db, 'giris', '2026-11-02', 'Şube Depo', [[$id1, 'Şube Depo', 500000, 750000]], 'Alış');
stok_t_fis($db, 'cikis', '2026-11-03', 'Merkez Depo', [[$id1, 'Merkez Depo', -200000, null]], 'Fire');
stok_t_fis($db, 'giris', '2026-11-03', '', [[$id2, '', 30000, 30000]], 'Alış');   // depo atanmamış satır (tüm depolarda görünür)
$B = stok_bakiye($db, $id1);
ok('stok_bakiye: toplam 1300 kg, 2 depo (Merkez 800, Şube 500)', $B['toplam_milli'] === 1300000 && count($B['depolar']) === 2
    && $B['depolar'][0]['depo'] === 'Merkez Depo' && $B['depolar'][0]['milli'] === 800000 && $B['depolar'][1]['milli'] === 500000, json_encode($B, JSON_UNESCAPED_UNICODE));
ok('stok_bakiye: ort = (14.000 + 7.500) / 1500 = 14,3333 ₺/kg (1433,33 kuruş), değer = 1300 × ort', abs($B['ort'] - 1433.3333) < 0.01 && $B['deger_kurus'] === (int)round(1300 * $B['ort']), json_encode($B));
$M = stok_maliyet_durumu($db, $id1);
ok('stok_maliyet_durumu: q=1300 kg, v = 18.633,33 ₺ (çıkış ortalamadan)', $M['q'] === 1300000 && abs($M['v'] - 1863333) <= 1, json_encode($M));
ok('stok_maliyet_durumu: hareketsiz kart sıfır', stok_maliyet_durumu($db, 9999) === ['q' => 0, 'v' => 0, 'ort' => 0.0]);
$L = stok_kart_listesi($db);
$byId = []; foreach ($L['satirlar'] as $s) $byId[(int)$s['id']] = $s;
ok('stok_kart_listesi: 2 kart, bakiye_milli (1300 kg / 30 adet), kesildi=false', count($L['satirlar']) === 2 && $byId[$id1]['bakiye_milli'] === 1300000 && $byId[$id2]['bakiye_milli'] === 30000 && !$L['kesildi']);
ok('kritik: KİRAZ-1 kritik 1000 ≥ bakiye 30 → kritik=true; STK-0001 kritik tanımsız → false', $byId[$id2]['kritik'] === true && $byId[$id1]['kritik'] === false && $byId[$id1]['kritik_milli'] === null);
ok('filtre ara (kod/ad/barkod)', count(stok_kart_listesi($db, ['ara' => 'KİRAZ'])['satirlar']) === 1 && count(stok_kart_listesi($db, ['ara' => '86900000'])['satirlar']) === 1 && count(stok_kart_listesi($db, ['ara' => 'yok-yok'])['satirlar']) === 0);
ok('filtre tip / aktif / kritik', count(stok_kart_listesi($db, ['tip' => 'malzeme'])['satirlar']) === 1 && count(stok_kart_listesi($db, ['aktif' => 0])['satirlar']) === 0
    && array_column(stok_kart_listesi($db, ['kritik' => 1])['satirlar'], 'id') === [$id2]);
$gid = (int)stok_tanim_listesi($db, 'grup')[0]['id'];
stok_kart_kaydet($db, ['ad' => 'İkinci Kart', 'kod' => 'KİRAZ-1', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'grup_id' => (string)$gid, 'kdv_orani' => '20', 'kritik_seviye' => '1.000', 'cevrim_birim' => 'koli', 'cevrim_katsayi' => '24', 'barkod' => '8690000000012'], 1, $id2);
ok('filtre grup_id', array_column(stok_kart_listesi($db, ['grup_id' => $gid])['satirlar'], 'id') === [$id2]);
$DEPOLAR = ['Merkez Depo'];
$B2 = stok_bakiye($db, $id1);
ok('depo filtresi (yalnız Merkez Depo): bakiye 800 kg, 1 depo; ort depo filtresiz aynı', $B2['toplam_milli'] === 800000 && count($B2['depolar']) === 1 && abs($B2['ort'] - $B['ort']) < 0.0001, json_encode($B2, JSON_UNESCAPED_UNICODE));
ok('depo filtresi: depo boş satır tüm depolarda görünür (KİRAZ-1 = 30)', stok_bakiyeler_toplu($db, [$id1, $id2]) === [$id1 => 800000, $id2 => 30000]);
ok('depo filtresi: hareket listesi Şube satırını göstermez', !array_filter(stok_kart_hareketleri($db, $id1), fn($h) => $h['depo'] === 'Şube Depo'));
$DEPOLAR = ['Başka Depo'];
ok('depo filtresi: hiç izinli depo satırı yoksa bakiye 0', stok_bakiye($db, $id1)['toplam_milli'] === 0 && stok_kart_listesi($db)['satirlar'][0]['bakiye_milli'] === 0);
$DEPOLAR = null;
ok('stok_bakiyeler_toplu: boş dizi → []', stok_bakiyeler_toplu($db, []) === []);

echo "\n=== 7. Hareket listesi (yürüyen bakiye) ===\n";
$fIptal = stok_t_fis($db, 'giris', '2026-11-04', 'Merkez Depo', [[$id1, 'Merkez Depo', 100000, 160000]], 'Alış');
stok_t_iptal($db, $fIptal, 'Yanlış giriş');
$H = stok_kart_hareketleri($db, $id1);
ok('5 defter satırı, EN YENİ ÖNCE', count($H) === 5 && $H[0]['id'] > $H[4]['id']);
ok('yürüyen bakiye: en eskiden 1000 → 1500 → 1300 → 1400 → 1300', array_column(array_reverse($H), 'yuruyen_milli') === [1000000, 1500000, 1300000, 1400000, 1300000], json_encode(array_column($H, 'yuruyen_milli')));
ok('iptal fişinin iki satırı iptal=true; ters satır ters=true', $H[0]['iptal'] && $H[0]['ters'] && $H[1]['iptal'] && !$H[1]['ters'] && !$H[2]['iptal']);
ok('fiş no / tür / neden alanları dolu', $H[2]['fis_no'] !== '' && str_starts_with($H[2]['fis_no'], 'CKS-') && $H[2]['fis_tur'] === 'cikis' && $H[2]['neden_ad'] === 'Fire' && $H[2]['miktar_milli'] === -200000);
$H2 = stok_kart_hareketleri($db, $id1, [], 2);
ok('limit=2: pencere öncesi toplam eklenir (en yeni yürüyen = 1300)', count($H2) === 2 && $H2[0]['yuruyen_milli'] === 1300000 && $H2[1]['yuruyen_milli'] === 1400000);
ok('depo süzgeci (f.depo=Şube Depo): 1 satır', count(stok_kart_hareketleri($db, $id1, ['depo' => 'Şube Depo'])) === 1);
ok('iptal sonrası maliyet ortalaması iptal öncesine döner', abs(stok_maliyet_durumu($db, $id1)['ort'] - $B['ort']) < 0.01, json_encode(stok_maliyet_durumu($db, $id1)));
ok('stok_kart_secenekleri: yalnız aktif kartlar, birim/çevrim/kdv', ($sec = stok_kart_secenekleri($db)) && count($sec) === 2 && $sec[0]['birim'] !== '' && array_key_exists('cevrim_katsayi', $sec[0]));

echo "\n=== 8. Maliyet motoru (saf) ===\n";
$bos = ['q' => 0, 'v' => 0, 'ort' => 0.0];
$r1 = stok_maliyet_uygula($bos, 100000, 100000);
ok('boş → giriş 100 kg / 1.000 ₺: q=100, v=1.000 ₺, ort=10 ₺/kg', $r1['d'] === ['q' => 100000, 'v' => 100000, 'ort' => 1000.0] && $r1['deger'] === 100000, json_encode($r1));
$r2 = stok_maliyet_uygula($r1['d'], 100000, 120000);
ok('giriş 100 kg / 1.200 ₺: v=2.200, ort=11', $r2['d'] === ['q' => 200000, 'v' => 220000, 'ort' => 1100.0], json_encode($r2));
$r3 = stok_maliyet_uygula($r2['d'], -50000, null);
ok('çıkış 50 kg (ortalamadan): deger=-550 ₺, v=1.650, ort DEĞİŞMEZ', $r3['deger'] === -55000 && $r3['d'] === ['q' => 150000, 'v' => 165000, 'ort' => 1100.0], json_encode($r3));
$r4 = stok_maliyet_uygula($r3['d'], -200000, null);
ok('eksiye çıkış 200 kg: Q=-50, V = Q·ort = -550 ₺, ort 11', $r4['deger'] === -220000 && $r4['d'] === ['q' => -50000, 'v' => -55000, 'ort' => 1100.0], json_encode($r4));
$r5 = stok_maliyet_uygula($r4['d'], 100000, 100000);
ok('Q≤0 iken giriş 100 kg / 1.000 ₺: ort = 10 (yeni fiyat), Q=50, V=500', $r5['d'] === ['q' => 50000, 'v' => 50000, 'ort' => 1000.0], json_encode($r5));
$r6 = stok_maliyet_uygula($r2['d'], -100000, -120000);
ok('ters satır (girişin tersi: -100 kg, -1.200 ₺) önceki duruma döner', $r6['d'] === $r1['d'] && $r6['deger'] === -120000, json_encode($r6));
$r7 = stok_maliyet_uygula($r3['d'], 50000, 55000);
ok('ters satır (çıkışın tersi: +50 kg, +550 ₺) önceki duruma döner', $r7['d'] === $r2['d'], json_encode($r7));
$r8 = stok_maliyet_uygula($r2['d'], -200000, null);
ok('tamamı çıkış: Q=0 → V=0', $r8['d']['q'] === 0 && $r8['d']['v'] === 0 && $r8['d']['ort'] === 1100.0);
ok('q=0: durum değişmez, deger 0', stok_maliyet_uygula($r2['d'], 0, null) === ['d' => $r2['d'], 'deger' => 0]);
$r9 = stok_maliyet_uygula($r2['d'], 10000, null);
ok('fiyatsız giriş (deger=null): deger = q·ort = 110 ₺, ort değişmez', $r9['deger'] === 11000 && $r9['d'] === ['q' => 210000, 'v' => 231000, 'ort' => 1100.0]);
$r10 = stok_maliyet_uygula(['q' => 10000, 'v' => 1000, 'ort' => 10.0], -5000, -5000);
ok('V\'<0 ve Q\'>0 → V\'=0, ort ≥ 0', $r10['d']['v'] === 0 && $r10['d']['ort'] >= 0.0 && $r10['d']['q'] === 5000);
$r11 = stok_maliyet_uygula($bos, 3, 1);
ok('kesirli küçük miktar (0,003 birim / 0,01 ₺): ort = 333,3333 kuruş', abs($r11['d']['ort'] - 333.3333) < 0.001);

echo "\n=== 9. Tanımlar ===\n";
$gir = stok_tanim_listesi($db, 'giris_neden');
ok('giriş nedenleri sıralı: Alış, Açılış/Devir, Sayım Fazlası, Diğer Giriş', array_column($gir, 'ad') === ['ALIŞ', 'AÇILIŞ/DEVİR', 'SAYIM FAZLASI', 'DİĞER GİRİŞ']);
ok('geçersiz tür → []', stok_tanim_listesi($db, 'odeme') === []);
$r = stok_tanim_kaydet($db, 'grup', 'Ambalaj', 20, 1);
ok('tanım ekle (grup Ambalaj)', $r['ok'] && say('stok_tanimlar', "tur='grup'") === 2);
$tamb = (int)$r['id'];
ok('aynı ad TR-duyarsız reddedilir (AMBALAJ)', !stok_tanim_kaydet($db, 'grup', 'AMBALAJ', 30, 1)['ok']);
ok('farklı türde aynı ad serbest', stok_tanim_kaydet($db, 'giris_neden', 'Ambalaj', 90, 1)['ok']);
ok('ad boş / sıra eksi reddedilir', !stok_tanim_kaydet($db, 'grup', '  ', 1, 1)['ok'] && !stok_tanim_kaydet($db, 'grup', 'Yeni', -1, 1)['ok']);
ok('geçersiz tür reddedilir', !stok_tanim_kaydet($db, 'odeme', 'X', 1, 1)['ok']);
$alis = (int)$gir[0]['id'];
$r = stok_tanim_kaydet($db, 'giris_neden', 'Satın Alma', 10, 1, $alis);
ok('sistem nedeninin adı değişmez', !$r['ok'] && isset($r['alanlar']['ad']));
$r = stok_tanim_kaydet($db, 'giris_neden', 'Alış', 15, 1, $alis);
ok('sistem nedeninin sırası değişir', $r['ok'] && (int)stok_tanim_bul($db, $alis)['sira'] === 15);
$r = stok_tanim_sil($db, $alis, 1);
ok('sistem nedeni silinmez (kod kullanimda)', !$r['ok'] && ($r['kod'] ?? '') === 'kullanimda');
$r = stok_tanim_durum($db, $alis, false, 1);
ok('sistem nedeni pasifleşir', $r['ok'] && (int)stok_tanim_bul($db, $alis)['aktif'] === 0 && count(stok_tanim_listesi($db, 'giris_neden', true)) === 4);
stok_tanim_durum($db, $alis, true, 1);
ok('kullanımdaki grup silinmez (KİRAZ-1 Genel grubunda)', !stok_tanim_sil($db, $gid, 1)['ok'] && (stok_tanim_sil($db, $gid, 1)['kod'] ?? '') === 'kullanimda');
ok('grup kullanım sayısı listede (Genel: 1 kart)', (int)stok_tanim_listesi($db, 'grup')[0]['kullanim'] === 1);
$ad0 = audit_say('delete');
ok('kullanılmayan tanım silinir + audit', stok_tanim_sil($db, $tamb, 1)['ok'] && say('stok_tanimlar', 'id = ?', [$tamb]) === 0 && audit_say('delete') === $ad0 + 1);
ok('olmayan tanım: sil/durum reddedilir', !stok_tanim_sil($db, 9999, 1)['ok'] && !stok_tanim_durum($db, 9999, true, 1)['ok']);
$tu = stok_tanim_kaydet($db, 'cikis_neden', 'Bağış', 70, 1);
ok('kullanıcı nedeni yeniden adlandırılır', $tu['ok'] && stok_tanim_kaydet($db, 'cikis_neden', 'Bağış/Hibe', 70, 1, (int)$tu['id'])['ok'] && stok_tanim_bul($db, (int)$tu['id'])['ad'] === 'BAĞIŞ/HİBE');
$db->prepare("UPDATE stok_fisler SET neden_id = ? WHERE id = ?")->execute([(int)$tu['id'], $fid]);   // YALNIZ TEST: nedeni kullanımda yap
ok('fişte kullanılan neden silinmez', !stok_tanim_sil($db, (int)$tu['id'], 1)['ok']);

echo "\n=== 10. Eski içe aktar kaldırıldı (v611: yeni kurulumda md_id YOK) ===\n";
ok('stok_ice_aktar / stok_ice_aktar_onizle kaldırıldı', !function_exists('stok_ice_aktar') && !function_exists('stok_ice_aktar_onizle'));
$stCols = array_column($db->query('PRAGMA table_info(stok_kartlar)')->fetchAll(PDO::FETCH_ASSOC), 'name');
ok('v611: yeni kurulum stok_kartlar\'da md_id YOK; 5 ek kolon VAR', !in_array('md_id', $stCols, true) && !array_diff(['ambalaj_tip_id', 'birim_dara_kg', 'hks_urun_id', 'hks_urun_ad', 'hizli'], $stCols));

echo "\n=== 11. Audit ===\n";
$son = $db->query("SELECT * FROM audit_log WHERE module = 'stok' ORDER BY id DESC LIMIT 1")->fetch();
ok('audit satırları module=stok', $son !== false && $son['module'] === 'stok');
ok('audit eylemleri yalnız create|update|activate|deactivate|delete', !$db->query("SELECT COUNT(*) FROM audit_log WHERE module = 'stok' AND action NOT IN ('create','update','activate','deactivate','delete')")->fetchColumn());

// ═════════════════════════ PARÇA B — FİŞLER ═════════════════════════
$bugun = date('Y-m-d');
$nd = function (string $tur, string $ad) use ($db): int { foreach (stok_tanim_listesi($db, $tur) as $t) if ($t['ad'] === tr_buyuk($ad)) return (int)$t['id']; return 0; };
$ALIS = $nd('giris_neden', 'Alış'); $SATIS = $nd('cikis_neden', 'Satış/Sevk');
$fis = fn(string $tur, string $depo, array $sat, array $ek = []) => stok_fis_kaydet($db, stok_t_fis_istek($tur, $depo, $sat, $ek + ['tarih' => $bugun]), 1);
$bak = fn(int $k, ?string $depo = null): int => $depo === null ? stok_milli($db->query("SELECT COALESCE(SUM(miktar),0) FROM stok_hareketler WHERE kart_id = $k")->fetchColumn())
    : (function () use ($db, $k, $depo) { $st = $db->prepare('SELECT COALESCE(SUM(miktar),0) FROM stok_hareketler WHERE kart_id = ? AND depo = ?'); $st->execute([$k, $depo]); return stok_milli($st->fetchColumn()); })();
$A = (int)stok_kart_kaydet($db, ['ad' => 'Fiş Test Ürün A', 'ana_birim' => 'kg', 'kdv_orani' => '1'], 1)['id'];
$Bk = (int)stok_kart_kaydet($db, ['ad' => 'Fiş Test Ürün B', 'ana_birim' => 'kg', 'cevrim_birim' => 'kasa', 'cevrim_katsayi' => '8'], 1)['id'];
$Ck = (int)stok_kart_kaydet($db, ['ad' => 'Fiş Test Ürün C', 'ana_birim' => 'kg'], 1)['id'];
$Pas = (int)stok_kart_kaydet($db, ['ad' => 'Fiş Test Pasif', 'ana_birim' => 'kg'], 1)['id'];
stok_kart_durum($db, $Pas, false, 1);

echo "\n=== 12. Fiş doğrulama ===\n";
$hata = fn(array $g): array => stok_fis_dogrula($db, $g + ['tarih' => $bugun]);
$d = $hata(['tur' => 'yok']);
ok('geçersiz tür → alanlar.tur', !$d['ok'] && isset($d['alanlar']['tur']));
$d = $hata(stok_t_fis_istek('giris', 'Olmayan Depo', [[$A, '10']], ['neden_id' => (string)$ALIS]));
ok('depo seçeneklerde değil → alanlar.depo', !$d['ok'] && isset($d['alanlar']['depo']));
$d = $hata(stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '10']]));
ok('giriş: neden zorunlu', !$d['ok'] && isset($d['alanlar']['neden_id']));
$d = $hata(stok_t_fis_istek('cikis', 'Merkez Depo', [[$A, '10']], ['neden_id' => (string)$ALIS]));
ok('çıkışta giriş nedeni reddedilir', !$d['ok'] && isset($d['alanlar']['neden_id']));
$d = $hata(['tur' => 'giris', 'depo' => 'Merkez Depo', 'neden_id' => (string)$ALIS]);
ok('satırsız fiş reddedilir', !$d['ok'] && isset($d['alanlar']['satir']));
$d = $hata(stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '12,5'], [$Pas, '5'], [9999, '1'], [$A, '0']], ['neden_id' => (string)$ALIS]));
ok('satır hataları: kg kesirli (0) · pasif kart (1) · olmayan kart (2) · sıfır miktar (3)', !$d['ok'] && isset($d['satir_hatalari'][0]['miktar'], $d['satir_hatalari'][1]['kart_id'], $d['satir_hatalari'][2]['kart_id'], $d['satir_hatalari'][3]['miktar']), json_encode($d, JSON_UNESCAPED_UNICODE));
$d = $hata(stok_t_fis_istek('transfer', 'Merkez Depo', [[$A, '10']], ['hedef_depo' => 'merkez depo']));
ok('transfer: hedef = kaynak (TR-duyarsız) reddedilir', !$d['ok'] && isset($d['alanlar']['hedef_depo']));
$d = $hata(stok_t_fis_istek('transfer', 'Merkez Depo', [[$A, '10', '5,00']], ['hedef_depo' => 'Şube Depo']));
ok('transfer: fiyat yasak', !$d['ok'] && isset($d['satir_hatalari'][0]['birim_fiyat']));
$d = $hata(stok_t_fis_istek('donusum', 'Merkez Depo', [[$A, '10', '', 'C'], [$A, '5', '', 'G']]));
ok('v558: dönüşüm türü artık yok → "Geçersiz fiş türü" (doğrulama reddeder)', !$d['ok'] && isset($d['alanlar']['tur']) && $d['hata'] === 'Geçersiz fiş türü.');
$d = $hata(stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '10', '5']], ['neden_id' => (string)$ALIS, 'cari_id' => '1']));
ok('cari tabloları yokken cari seçimi reddedilir', !$d['ok'] && isset($d['alanlar']['cari_id']));
$d = $hata(stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '10', '5']], ['neden_id' => (string)$ALIS, 'para_birimi' => 'USD']));
ok('USD fiyatlı girişte kur zorunlu', !$d['ok'] && isset($d['alanlar']['kur']));
$d = $hata(stok_t_fis_istek('giris', 'Merkez Depo', [[$Bk, '3', '', '', 'kasa']], ['neden_id' => (string)$ALIS]));
ok('çevrim birimi: 3 kasa × 8 = 24 kg ana birime çevrilir', $d['ok'] && $d['veri']['satirlar'][0]['milli'] === 24000, json_encode($d, JSON_UNESCAPED_UNICODE));
$d = $hata(stok_t_fis_istek('giris', 'Merkez Depo', [[$Bk, '3', '', '', 'koli']], ['neden_id' => (string)$ALIS]));
ok('kartta olmayan birim reddedilir', !$d['ok'] && isset($d['satir_hatalari'][0]['birim']));
$g = stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '10']], ['neden_id' => (string)$ALIS]); $g['kart_id'] = ['']; $g['kart_ara'] = [stok_kart_oku($db, $A)['kod'] . ' — x'];
ok('kart metinle çözülür ("KOD — Ad"; JS kapalı form)', ($d = $hata($g))['ok'] && $d['veri']['satirlar'][0]['kart_id'] === $A);
$g['kart_id'] = ['', '', '']; $g['kart_ara'] = [stok_kart_oku($db, $A)['kod'], '', '']; $g['miktar'] = ['10', '', ''];
ok('tamamen boş satırlar atılır', ($d = $hata($g))['ok'] && count($d['veri']['satirlar']) === 1);

echo "\n=== 13. Giriş / çıkış / idempotent ===\n";
$f0 = say('stok_fisler'); $h0 = say('stok_hareketler'); $ac0 = audit_say('create');
$r = $fis('giris', 'Merkez Depo', [[$A, '100', '10,00']], ['neden_id' => (string)$ALIS, 'istek_anahtari' => 'grs-1', 'evrak_no' => 'IRS-1']);
$F1 = (int)($r['id'] ?? 0); $fr = $F1 ? stok_fis_ham($db, $F1) : [];
ok('giriş: ok, fiş no GRS-YYYY-<id>, 1 defter satırı, audit create', $r['ok'] && $r['fis_no'] === stok_fis_no('giris', $bugun, $F1) && say('stok_hareketler') === $h0 + 1 && audit_say('create') === $ac0 + 1, json_encode($r, JSON_UNESCAPED_UNICODE));
ok('giriş: toplam 1.000,00 ₺ + KDV %1 (kart) 10,00; neden adı saklanır', cari_kurus($fr['toplam_tutar']) === 100000 && cari_kurus($fr['toplam_kdv']) === 1000 && $fr['neden_ad'] === 'ALIŞ' && $fr['durum'] === 'gecerli');
ok('giriş: maliyet ort = 10 ₺/kg, bakiye 100 kg (Merkez)', abs(stok_maliyet_durumu($db, $A)['ort'] - 1000.0) < 0.001 && $bak($A, 'Merkez Depo') === 100000);
$r2 = $fis('giris', 'Merkez Depo', [[$A, '100', '10,00']], ['neden_id' => (string)$ALIS, 'istek_anahtari' => 'grs-1']);
ok('aynı istek_anahtari → tekrar=true, aynı fiş, yeni satır yok', $r2['ok'] && !empty($r2['tekrar']) && (int)$r2['id'] === $F1 && say('stok_fisler') === $f0 + 1);
$r = $fis('cikis', 'Merkez Depo', [[$A, '30']], ['neden_id' => (string)$SATIS]);
$F2 = (int)$r['id'];
ok('çıkış 30 kg: deger −300 ₺ (ortalamadan), ort DEĞİŞMEZ, bakiye 70', $r['ok'] && cari_kurus($db->query("SELECT deger FROM stok_hareketler WHERE fis_id = $F2")->fetchColumn()) === -30000
    && abs(stok_maliyet_durumu($db, $A)['ort'] - 1000.0) < 0.001 && $bak($A) === 70000 && str_starts_with($r['fis_no'], 'CKS-'));
ok('çıkış toplamı: fiyatsız → toplam_tutar NULL', stok_fis_ham($db, $F2)['toplam_tutar'] === null);

echo "\n=== 14. Yetersiz stok / eksiye izin ===\n";
$f0 = say('stok_fisler'); $h0 = say('stok_hareketler');
$r = $fis('cikis', 'Merkez Depo', [[$A, '200']], ['neden_id' => (string)$SATIS, 'istek_anahtari' => 'cks-eksi']);
$e = $r['eksikler'][0] ?? [];
ok('çıkış 200 > 70: kod yetersiz_stok, eksik listesi (mevcut 70, istenen 200, eksik 130), HİÇBİR ŞEY yazılmadı', !$r['ok'] && ($r['kod'] ?? '') === 'yetersiz_stok' && ($e['mevcut_milli'] ?? 0) === 70000
    && ($e['istenen_milli'] ?? 0) === 200000 && ($e['eksik_milli'] ?? 0) === 130000 && $e['depo'] === 'Merkez Depo' && say('stok_fisler') === $f0 && say('stok_hareketler') === $h0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $fis('cikis', 'Şube Depo', [[$A, '1']], ['neden_id' => (string)$SATIS]);
ok('depo bazında: Şube\'de A yok → yetersiz (Merkez bakiyesi saymaz)', !$r['ok'] && ($r['kod'] ?? '') === 'yetersiz_stok');
$r = $fis('cikis', 'Merkez Depo', [[$A, '200']], ['neden_id' => (string)$SATIS, 'istek_anahtari' => 'cks-eksi', 'eksiye_izin' => '1']);
$FE = (int)$r['id'];
ok('eksiye_izin=1 (aynı istek anahtarı): kaydedildi + uyarı "Eksiye düşürüldü", bakiye −130', $r['ok'] && str_contains((string)$r['uyari'], 'Eksiye düşürüldü') && str_contains((string)stok_fis_ham($db, $FE)['uyari'], 'Eksiye') && $bak($A) === -130000);

echo "\n=== 15. İptal ===\n";
$h0 = say('stok_hareketler'); $c0 = audit_say('cancel');
ok('iptal nedeni < 3 reddedilir', !stok_fis_iptal($db, $FE, 'ab', 1)['ok'] && stok_fis_ham($db, $FE)['durum'] === 'gecerli');
$r = stok_fis_iptal($db, $FE, 'Yanlış miktar', 1);
ok('iptal: durum iptal + neden/kim; 1 ters satır (ters_id); bakiye 70\'e döner; audit cancel', $r['ok'] && ($x = stok_fis_ham($db, $FE))['durum'] === 'iptal' && $x['iptal_neden'] === 'YANLIŞ MİKTAR' && (int)$x['iptal_by'] === 1
    && say('stok_hareketler') === $h0 + 1 && say('stok_hareketler', 'fis_id = ? AND ters_id IS NOT NULL', [$FE]) === 1 && $bak($A) === 70000 && audit_say('cancel') === $c0 + 1, json_encode($r, JSON_UNESCAPED_UNICODE));
ok('iptal sonrası ortalama 10 ₺/kg (ters satır değeriyle)', abs(stok_maliyet_durumu($db, $A)['ort'] - 1000.0) < 0.01, json_encode(stok_maliyet_durumu($db, $A)));
$r = stok_fis_iptal($db, $FE, 'Tekrar iptal', 1);
ok('ikinci iptal → kod zaten_iptal; yeni ters satır yok', !$r['ok'] && ($r['kod'] ?? '') === 'zaten_iptal' && say('stok_hareketler') === $h0 + 1);
ok('olmayan fiş iptal edilemez', !stok_fis_iptal($db, 99999, 'Neden yok', 1)['ok']);
$r = $fis('giris', 'Merkez Depo', [[$Ck, '10', '4']], ['neden_id' => (string)$ALIS]);
$FC = (int)$r['id'];
$fis('cikis', 'Merkez Depo', [[$Ck, '8']], ['neden_id' => (string)$SATIS]);
$r = stok_fis_iptal($db, $FC, 'Giriş hatalı', 1);
ok('tüketilmiş girişin iptali: izin verilir, uyarı "İptal sonrası eksi bakiye" (C = −8)', $r['ok'] && str_contains((string)$r['uyari'], 'İptal sonrası eksi bakiye') && $bak($Ck) === -8000, json_encode($r, JSON_UNESCAPED_UNICODE));

echo "\n=== 16. Transfer (dönüşüm: v558'de kaldırıldı) ===\n";
$ort0 = stok_maliyet_durumu($db, $A)['ort'];
$r = $fis('transfer', 'Merkez Depo', [[$A, '50']], ['hedef_depo' => 'Şube Depo']);
$FT = (int)$r['id'];
$th = $db->query("SELECT depo, miktar, deger, satir_id FROM stok_hareketler WHERE fis_id = $FT ORDER BY id")->fetchAll();
ok('transfer: 2 defter satırı (Merkez −50, Şube +50), değerler eşit/ters, aynı satır', $r['ok'] && count($th) === 2 && $th[0]['depo'] === 'Merkez Depo' && stok_milli($th[0]['miktar']) === -50000 && $th[1]['depo'] === 'Şube Depo'
    && stok_milli($th[1]['miktar']) === 50000 && cari_kurus($th[0]['deger']) === -cari_kurus($th[1]['deger']) && $th[0]['satir_id'] === $th[1]['satir_id'], json_encode($th));
ok('transfer ürün ortalamasını DEĞİŞTİRMEZ; toplam bakiye aynı; depo bakiyeleri 20 / 50', abs(stok_maliyet_durumu($db, $A)['ort'] - $ort0) < 0.001 && $bak($A) === 70000 && $bak($A, 'Merkez Depo') === 20000 && $bak($A, 'Şube Depo') === 50000);
ok('transfer fiş no TRF-, toplam_miktar 50, hedef_depo saklanır', str_starts_with($r['fis_no'], 'TRF-') && stok_milli(stok_fis_ham($db, $FT)['toplam_miktar']) === 50000 && stok_fis_ham($db, $FT)['hedef_depo'] === 'Şube Depo');
$DEPOLAR = ['Şube Depo'];
$LT = stok_fis_listesi($db, 'transfer', ['bas' => '']); $LC = stok_fis_listesi($db, 'cikis', ['bas' => '']);
ok('depo filtresi: aktif Şube → transfer (hedef) listede; Merkez çıkışları görünmez', count($LT['satirlar']) === 1 && $LC['toplam_satir'] === 0);
ok('stok_fis_gorunur: hedef depoda görünür', stok_fis_gorunur(stok_fis_ham($db, $FT)) && !stok_fis_gorunur(stok_fis_ham($db, $F1)));
$DEPOLAR = null;
$r = $fis('donusum', 'Merkez Depo', [[$A, '20', '', 'C'], [$Bk, '15', '', 'G']]);
ok('v558: dönüşüm fişi kaydedilemez (reddedilir, defter satırı yazılmaz)', !$r['ok'] && $bak($A) === 70000 && (int)$db->query("SELECT COUNT(*) FROM stok_fisler WHERE tur = 'donusum'")->fetchColumn() === 0);
$O = stok_fis_oku($db, $FT);
ok('stok_fis_oku: transfer 1 satır (kod/ad/birim), 2 defter satırı', count($O['satirlar']) === 1 && $O['satirlar'][0]['kod'] !== '' && count($O['hareketler']) === 2);
$K = stok_fis_kopya(stok_fis_oku($db, $F1));
ok('stok_fis_kopya: tarih bugün, evrak boş, miktar "100", fiyat "10,00", neden aynı', $K['tarih'] === $bugun && $K['evrak_no'] === '' && $K['satirlar'][0]['miktar'] === '100' && $K['satirlar'][0]['birim_fiyat'] === '10,00' && $K['neden_id'] === $ALIS);
$LG = stok_fis_listesi($db, 'giris', ['bas' => '', 'durum' => 'iptal']);
ok('liste: durum=iptal süzgeci (Ck girişi), ara=evrak no, ara=ürün adı', $LG['toplam_satir'] >= 1 && !array_filter($LG['satirlar'], fn($x) => $x['durum'] !== 'iptal')
    && stok_fis_listesi($db, 'giris', ['bas' => '', 'ara' => 'IRS-1'])['toplam_satir'] === 1 && stok_fis_listesi($db, 'giris', ['bas' => '', 'ara' => 'Ürün C'])['toplam_satir'] === 1);
ok('liste: bas anahtarı verilmezse son 30 gün (eski tarihli fiş hariç)', !in_array('2026-11-01', array_column(stok_fis_listesi($db, 'giris', [])['satirlar'], 'tarih'), true) || date('Y-m-d', strtotime('-30 days')) <= '2026-11-01');

echo "\n=== 17. Kantar (salt okunur ön-doldurma) ===\n";
ok('kantar tablosu yokken adaylar = []', stok_kantar_adaylari($db) === []);
stok_t_kantar_kur($db);
$KN = stok_t_kantar($db, '501', date('d.m.Y') . ' 08:30', 'Bilinmeyen Firma', 'Fiş Test Ürün A', 'Merkez Depo', 6480.0, 60, 2.0, 2, 120.0);
$KS = stok_t_kantar($db, '502', $bugun . ' 09:00', 'X', 'Y', 'Şube Depo', 100.0);
$ad = stok_kantar_adaylari($db);
ok('adaylar: 2 kantar fişi; net = 6480 − 60×2 − 2×120 = 6.120 kg; tarih d.m.Y → Y-m-d; kart adı eşleşti', count($ad) === 2 && $ad[1]['miktar_milli'] === 6120000 && $ad[1]['tarih'] === $bugun && $ad[1]['kart_id'] === $A && $ad[1]['aktarildi'] === null, json_encode($ad, JSON_UNESCAPED_UNICODE));
$DEPOLAR = ['Merkez Depo'];
ok('depo filtresi: Şube kantarı görünmez; öneri null', count(stok_kantar_adaylari($db)) === 1 && stok_kantar_oneri($db, $KS) === null);
$DEPOLAR = null;
$kanG = fn(array $ek = []) => $fis('giris', 'Merkez Depo', [[$A, '6.120', '9']], ['neden_id' => (string)$ALIS, 'kaynak_modul' => 'kantar', 'kaynak_id' => (string)$KN] + $ek);
$r = $kanG();
$FK = (int)$r['id'];
ok('kantardan giriş: kaynak_modul=kantar, kaynak_id saklanır', $r['ok'] && ($x = stok_fis_ham($db, $FK))['kaynak_modul'] === 'kantar' && (int)$x['kaynak_id'] === $KN);
$r = $kanG();
ok('aynı kantar fişine ikinci giriş → kod kantar_aktarilmis', !$r['ok'] && ($r['kod'] ?? '') === 'kantar_aktarilmis', json_encode($r, JSON_UNESCAPED_UNICODE));
ok('adaylarda "aktarildi" işaretli (fiş no)', (stok_kantar_adaylari($db)[1]['aktarildi']['fis_no'] ?? '') === stok_fis_ham($db, $FK)['fis_no']);
ok('kaynak yalnız giriş + kantar: çıkışta kaynak reddedilir', !$fis('cikis', 'Merkez Depo', [[$A, '1']], ['neden_id' => (string)$SATIS, 'kaynak_modul' => 'kantar', 'kaynak_id' => (string)$KN])['ok']);
stok_fis_iptal($db, $FK, 'Yanlış kart', 1);
ok('iptal edilen kantar fişi yeniden aktarılabilir', $kanG()['ok']);
ok('kantar_fisleri DEĞİŞMEDİ (2 satır, net aynı)', say('kantar_fisleri') === 2 && (float)$db->query("SELECT net_kg FROM kantar_fisleri WHERE id = $KN")->fetchColumn() === 6480.0);

echo "\n=== 18. Cari bağı ===\n";
stok_t_cari_kur($db);
$cr = cari_kart_kaydet($db, ['unvan' => 'Örnek Tedarik Ltd.', 'tip' => 'tedarikci', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
$CR = (int)$cr['id'];
$r = $fis('giris', 'Merkez Depo', [[$A, '100']], ['neden_id' => (string)$ALIS, 'cari_id' => (string)$CR]);
ok('cari seçiliyken birim fiyat zorunlu', !$r['ok'] && isset($r['satir_hatalari'][0]['birim_fiyat']));
$ch0 = say('cari_hareketler');
$r = $fis('giris', 'Merkez Depo', [[$A, '100', '2,50', '', '', '1'], [$Bk, '2', '1,00', '', 'kasa', '10']], ['neden_id' => (string)$ALIS, 'cari_id' => (string)$CR, 'evrak_no' => 'FTR-9']);
$FCR = (int)$r['id']; $fh = stok_fis_ham($db, $FCR);
$ch = cari_hareket_oku($db, (int)$fh['cari_hareket_id']);
ok('cari alış: alacak_dekont (yön A), tutar = (250 + 16) + KDV (2,50 + 1,60) = 270,10 ₺, kaynak stok/fiş id, evrak no', $r['ok'] && $ch && $ch['tur'] === 'alacak_dekont' && $ch['yon'] === 'A'
    && cari_kurus($ch['tutar']) === 27010 && $ch['kaynak_modul'] === 'stok' && (int)$ch['kaynak_id'] === $FCR && $ch['evrak_no'] === 'FTR-9' && str_contains($ch['aciklama'], $fh['fis_no']) && say('cari_hareketler') === $ch0 + 1, json_encode([$r, $ch], JSON_UNESCAPED_UNICODE));
ok('cari bakiyesi −270,10 (tedarikçi alacaklı)', cari_bakiye($db, $CR)['TRY']['bakiye'] === -27010);
$r = $fis('cikis', 'Merkez Depo', [[$A, '10', '20']], ['neden_id' => (string)$SATIS, 'cari_id' => (string)$CR]);
$chc = cari_hareket_oku($db, (int)stok_fis_ham($db, (int)$r['id'])['cari_hareket_id']);
ok('cari satış: borc_dekont (yön B) 200 + KDV %1 = 202,00; defter değeri ORTALAMADAN (satış fiyatı değil)', $r['ok'] && $chc['tur'] === 'borc_dekont' && $chc['yon'] === 'B' && cari_kurus($chc['tutar']) === 20200
    && cari_kurus($db->query('SELECT deger FROM stok_hareketler WHERE fis_id = ' . (int)$r['id'])->fetchColumn()) !== -20000);
$r = cari_hareket_iptal($db, (int)$ch['id'], 'Cariden iptal', 1);
ok('cari_hareket_iptal kaynaklı satırı reddeder (kaynakli; "stok fişinden" ipucu)', !$r['ok'] && ($r['kod'] ?? '') === 'kaynakli' && str_contains($r['hata'], 'stok fişinden'));
$dz = static fn(int $id, array $s, array $ek = []): array => stok_fis_duzelt($db, $id, stok_t_fis_istek('giris', 'Merkez Depo', $s, $ek + ['neden_id' => (string)$ALIS, 'cari_id' => (string)$CR, 'evrak_no' => 'FTR-9', 'istek_anahtari' => bin2hex(random_bytes(12))]), 1);
$bk0 = cari_bakiye($db, $CR)['TRY']['bakiye']; $stokA = stok_fis_bakiyeler($db, [[$A, 'Merkez Depo']]);
$n0 = say('stok_fisler'); $h0 = say('stok_hareketler');
$r = $dz($FCR, [[$A, '80', '2,50']]);
$eskiF = stok_fis_ham($db, $FCR); $yeniF = stok_fis_ham($db, (int)($r['id'] ?? 0));
ok('v714 düzelt: yeni sürüm aynı numarayla, eski sürüm iptal + günceline bağlı', $r['ok'] && $r['eski_id'] === $FCR && $yeniF['fis_no'] === $fh['fis_no'] && $yeniF['durum'] === 'gecerli' && $eskiF['durum'] === 'iptal'
    && $eskiF['iptal_neden'] === STOK_FIS_DUZELTILDI && stok_fis_guncel_id($db, $eskiF) === (int)$r['id'] && say('stok_fisler') === $n0 + 1, json_encode($r, JSON_UNESCAPED_UNICODE));
ok('v714 düzelt: cari ve stok yeni hâle göre; defter yalnız eklendi', cari_bakiye($db, $CR)['TRY']['bakiye'] - $bk0 === 27010 - 20200 && array_values(stok_fis_bakiyeler($db, [[$A, 'Merkez Depo']]))[0] - array_values($stokA)[0] === -20000 && say('stok_hareketler') === $h0 + 3
    && cari_hareket_oku($db, (int)$ch['id'])['durum'] === 'iptal', json_encode([$bk0, cari_bakiye($db, $CR)], JSON_UNESCAPED_UNICODE));
$n1 = say('stok_fisler'); $h1 = say('stok_hareketler');
ok('v714 düzelt: hatalı form hiçbir şey yazmaz (eski fiş geçerli kalır)', !$dz((int)$r['id'], [[$A, '0', '2,50']])['ok'] && stok_fis_ham($db, (int)$r['id'])['durum'] === 'gecerli' && say('stok_fisler') === $n1);
ok('v714 düzelt: iptal sürüm yeniden düzeltilemez', ($dz($FCR, [[$A, '80', '2,50']])['kod'] ?? '') === 'zaten_iptal' && say('stok_fisler') === $n1);
$g1 = $fis('giris', 'Merkez Depo', [[$Bk, '50', '1,00']], ['neden_id' => (string)$ALIS]);
$once = array_values(stok_fis_bakiyeler($db, [[$Bk, 'Merkez Depo']]))[0];
$cik = $fis('cikis', 'Merkez Depo', [[$Bk, (string)intdiv($once, 1000)]], ['neden_id' => (string)$SATIS]);
$az = $dz((int)$g1['id'], [[$Bk, '10', '1,00']], ['cari_id' => '']);
ok('v714 düzelt: çıkışı yapılmış malı azaltmak eksiye düşürecekse sorulur, hiçbir şey yazılmaz', $g1['ok'] && $cik['ok'] && !$az['ok'] && $az['kod'] === 'yetersiz_stok' && $az['eksikler'][0]['eksik_milli'] === 40000 && stok_fis_ham($db, (int)$g1['id'])['durum'] === 'gecerli', json_encode([$once, $cik, $az], JSON_UNESCAPED_UNICODE));
$az = $dz((int)$g1['id'], [[$Bk, '10', '1,00']], ['cari_id' => '', 'eksiye_izin' => '1']);
ok('v714 düzelt: "yine de kaydet" ile yazılır, uyarı döner', $az['ok'] && !empty($az['uyari']), json_encode($az, JSON_UNESCAPED_UNICODE));
stok_fis_iptal($db, (int)$cik['id'], 'deneme bitti', 1); stok_fis_iptal($db, (int)$az['id'], 'deneme bitti', 1);
$geri = $dz((int)$r['id'], [[$A, '100', '2,50'], [$Bk, '20', '1,00']]);
$FCR = (int)$geri['id']; $ch = cari_hareket_oku($db, (int)stok_fis_ham($db, $FCR)['cari_hareket_id']);
$r = stok_fis_iptal($db, $FCR, 'Fatura hatalı', 1);
ok('stok fişi iptali bağlı cari hareketini iptal eder (cari_kaynakli_iptal), bakiye geri döner', $r['ok'] && cari_hareket_oku($db, (int)$ch['id'])['durum'] === 'iptal' && $r['cari_iptal'] === [(int)$ch['id']]
    && cari_bakiye($db, $CR)['TRY']['bakiye'] === 20200);
$r = $fis('giris', 'Merkez Depo', [[$A, '10', '1,50']], ['neden_id' => (string)$ALIS, 'cari_id' => (string)$CR, 'para_birimi' => 'USD', 'kur' => '32,5']);
$fu = stok_fis_ham($db, (int)$r['id']); $chu = cari_hareket_oku($db, (int)$fu['cari_hareket_id']);
ok('USD alış: cari hareketi USD 15,15 (kur bilgi); defter değeri TRY = 15 × 32,5 = 487,50 ₺', $r['ok'] && $chu['para_birimi'] === 'USD' && cari_kurus($chu['tutar']) === 1515 && (float)$chu['kur'] === 32.5
    && cari_kurus($db->query('SELECT deger FROM stok_hareketler WHERE fis_id = ' . (int)$r['id'])->fetchColumn()) === 48750 && $fu['para_birimi'] === 'USD');
$f0 = say('stok_fisler'); $h0 = say('stok_hareketler'); $ch0 = say('cari_hareketler');
$db->exec('ALTER TABLE cari_hareketler RENAME TO cari_hareketler_gecici');
$r = $fis('giris', 'Merkez Depo', [[$A, '5', '1']], ['neden_id' => (string)$ALIS, 'cari_id' => (string)$CR]);
$db->exec('ALTER TABLE cari_hareketler_gecici RENAME TO cari_hareketler');
ok('cari hareketi yazılamazsa HEPSİ geri alınır (fiş/defter yok)', !$r['ok'] && str_contains((string)$r['hata'], 'Cari hareketi yazılamadı') && say('stok_fisler') === $f0 && say('stok_hareketler') === $h0 && say('cari_hareketler') === $ch0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $fis('transfer', 'Merkez Depo', [[$A, '1']], ['hedef_depo' => 'Şube Depo', 'cari_id' => (string)$CR]);
ok('transferde cari yasak', !$r['ok'] && isset($r['alanlar']['cari_id']));
ok('stok_cari_secenekleri: aktif cariler (id/kod/unvan/pb)', ($cs = stok_cari_secenekleri($db)) && $cs[0]['unvan'] === 'ÖRNEK TEDARİK LTD.' && $cs[0]['pb'] === 'TRY');

echo "\n=== 19. Defter değişmezliği (B) ===\n";
ok('her fişin defter satırı fiş satırıyla bağlı (satir_id dolu, ters satırlar dahil)', say('stok_hareketler', 'fis_id IN (SELECT id FROM stok_fisler WHERE istek_anahtari IS NULL OR istek_anahtari IS NOT NULL) AND satir_id IS NULL AND fis_id > ?', [$F1 - 1]) === 0);
ok('iptal fişlerinde her orijinal satırın TEK tersi var', !$db->query('SELECT ters_id FROM stok_hareketler WHERE ters_id IS NOT NULL GROUP BY ters_id HAVING COUNT(*) > 1')->fetchAll());
ok('stok_bakiye_haritasi + stok_ortlar_toplu', ($bh = stok_bakiye_haritasi($db)) && isset($bh[$A]['Merkez Depo']) && ($ot = stok_ortlar_toplu($db)) && isset($ot[$A]));
ok('audit eylemleri: create|update|activate|deactivate|delete|cancel', !$db->query("SELECT COUNT(*) FROM audit_log WHERE module = 'stok' AND action NOT IN ('create','update','activate','deactivate','delete','cancel')")->fetchColumn());

echo "\n=== 20. Kaynak bağı (başka modülün çekirdeği: \$kaynak parametresi) ===\n";
$f0 = say('stok_fisler'); $c0 = say('cari_hareketler');
$r = stok_fis_kaydet($db, stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '40', '5,00']], ['neden_id' => (string)$ALIS, 'tarih' => $bugun]), 1, ['modul' => 'fatura', 'id' => 77]);
$KF1 = (int)($r['id'] ?? 0); $kf = $KF1 ? stok_fis_ham($db, $KF1) : [];
ok('kaynaklı giriş: kaynak_modul/kaynak_id saklanır, cari_id NULL, cari satırı YAZILMAZ', $r['ok'] && $kf['kaynak_modul'] === 'fatura' && (int)$kf['kaynak_id'] === 77 && $kf['cari_id'] === null
    && $kf['cari_hareket_id'] === null && say('cari_hareketler') === $c0 && say('stok_fisler') === $f0 + 1, json_encode($r, JSON_UNESCAPED_UNICODE));
ok('kaynaklı giriş: audit create kaynak = fatura:77', say('audit_log', "module = 'stok' AND action = 'create' AND record_id = ? AND new_values LIKE ?", [$KF1, '%fatura:77%']) === 1);
$r = stok_fis_kaydet($db, stok_t_fis_istek('cikis', 'Merkez Depo', [[$A, '10']], ['neden_id' => (string)$SATIS, 'tarih' => $bugun, 'eksiye_izin' => '1']), 1, ['modul' => 'fatura', 'id' => 78]);
$KF2 = (int)($r['id'] ?? 0);
ok('kaynaklı çıkış: defter −10 kg (ortalamadan), kaynak fatura:78, cari satırı yok', $r['ok'] && stok_fis_ham($db, $KF2)['kaynak_modul'] === 'fatura' && (int)stok_fis_ham($db, $KF2)['kaynak_id'] === 78
    && stok_milli($db->query("SELECT miktar FROM stok_hareketler WHERE fis_id = $KF2")->fetchColumn()) === -10000 && say('cari_hareketler') === $c0);
$f1 = say('stok_fisler');
$r = stok_fis_kaydet($db, stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '5', '1']], ['neden_id' => (string)$ALIS, 'tarih' => $bugun, 'cari_id' => (string)$CR]), 1, ['modul' => 'fatura', 'id' => 79]);
ok('kaynak + cari → red (dekontu kaynak belge yazar), hiçbir şey yazılmaz', !$r['ok'] && str_contains((string)$r['hata'], 'cari seçilmez') && say('stok_fisler') === $f1 && say('cari_hareketler') === $c0);
foreach ([['modul' => 'kantar', 'id' => 5], ['modul' => 'Fatura-1', 'id' => 5], ['modul' => 'fatura', 'id' => 0], []] as $kb) {
    $r = stok_fis_kaydet($db, stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '5', '1']], ['neden_id' => (string)$ALIS, 'tarih' => $bugun]), 1, $kb);
    ok('geçersiz kaynak bağı ' . json_encode($kb) . ' → red, yazılmaz', !$r['ok'] && $r['hata'] === 'Geçersiz kaynak bağı.' && say('stok_fisler') === $f1);
}
$r = stok_fis_kaydet($db, stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '5', '1']], ['neden_id' => (string)$ALIS, 'tarih' => $bugun, 'kaynak_modul' => 'fatura', 'kaynak_id' => '77']), 1);
ok('POST yolu DEĞİŞMEDİ: $g[kaynak_modul]=fatura → "Geçersiz kaynak." (yalnız kantar)', !$r['ok'] && ($r['alanlar']['kaynak_modul'] ?? '') === 'Geçersiz kaynak.' && say('stok_fisler') === $f1);
$r = stok_fis_kaydet($db, stok_t_fis_istek('giris', 'Merkez Depo', [[$A, '5', '1']], ['neden_id' => (string)$ALIS, 'tarih' => $bugun, 'kaynak_modul' => 'kantar', 'kaynak_id' => '1']), 1, ['modul' => 'fatura', 'id' => 80]);
ok('POST kaynağı + çekirdek kaynağı birlikte → red', !$r['ok'] && say('stok_fisler') === $f1);
$h0 = say('stok_hareketler');
$r = stok_fis_iptal($db, $KF1, 'Stok ekranından iptal', 1);
ok('kaynaklı fiş parametresiz iptal → kod kaynakli (409), fiş geçerli kalır, ters satır yok', !$r['ok'] && ($r['kod'] ?? '') === 'kaynakli' && stok_fis_ham($db, $KF1)['durum'] === 'gecerli' && say('stok_hareketler') === $h0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = stok_fis_iptal($db, $KF1, 'Başka modül', 1, 'baska_modul');
ok('kaynaklı fiş başka modül adıyla iptal → kaynakli', !$r['ok'] && ($r['kod'] ?? '') === 'kaynakli');
$r = stok_fis_iptal($db, $KF1, 'Kaynak belge iptali', 1, 'fatura');
ok('kaynaklı fiş kendi modülünden iptal → ok + ters satır (1), durum iptal', $r['ok'] && $r['ters'] === 1 && stok_fis_ham($db, $KF1)['durum'] === 'iptal' && say('stok_hareketler') === $h0 + 1);
$r = stok_fis_iptal($db, $KF1, 'Tekrar', 1, 'fatura');
ok('kaynaklı fiş ikinci iptal → zaten_iptal', !$r['ok'] && ($r['kod'] ?? '') === 'zaten_iptal');
$KF3 = (int)$fis('giris', 'Merkez Depo', [[$A, '2', '1']], ['neden_id' => (string)$ALIS])['id'];
$r = stok_fis_iptal($db, $KF3, 'Kaynaksız fiş', 1, 'fatura');
ok('kaynaksız fiş modül parametresiyle de iptal edilir (geriye uyumlu)', $r['ok'] && stok_fis_ham($db, $KF3)['durum'] === 'iptal');

// ═════════════════════════════════════════════════════════════════════════════
// v611 — ek kart alanları (ambalaj tipi · birim dara · HKS ürün · hızlı bayrağı) + Depo Tanımları kuralı
// ═════════════════════════════════════════════════════════════════════════════
echo "\n=== 20. v611 — ek şema: fail-soft (eski şema) + stok_ek_migrate idempotent + md_id düşer ===\n";
$eskiYol = sys_get_temp_dir() . '/stok_t_eski_' . getmypid() . '_' . bin2hex(random_bytes(3)) . '.sqlite';
register_shutdown_function(static function () use ($eskiYol): void { @unlink($eskiYol); });
$e = new PDO('sqlite:' . $eskiYol);
$e->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$e->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
stok_t_sema_kur($e);
stok_t_eski_kart_semasi($e);   // canlıdaki v611 öncesi şema
$eKol = fn(): array => array_column($e->query('PRAGMA table_info(stok_kartlar)')->fetchAll(), 'name');
$eIx = fn(): array => array_column($e->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'stok_kartlar'")->fetchAll(), 'name');
ok('eski şema: stok_ek_hazir() = false; stok_ek_durum: kolon yok, md_id var, tohum yok', !stok_ek_hazir($e) && ($ed = stok_ek_durum($e)) && !$ed['kolonlar'] && !$ed['md_id_yok'] && !$ed['tohum'] && !$ed['hazir'] && in_array('md_id', $eKol(), true));
$r = stok_kart_kaydet($e, ['ad' => 'Eski Şema Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'ambalaj_tip_id' => 'xx', 'birim_dara_kg' => 'abc', 'hks_urun_id' => 'yok'], 1);
$ek1 = $r['ok'] ? stok_kart_oku($e, (int)$r['id']) : null;
ok('eski şema: kart kaydı YAPILIR, ek alan girdileri yok sayılır (geçersiz değer hata vermez), satırda hizli/ambalaj_adi anahtarı yok', $ek1 !== null && !array_key_exists('hizli', $ek1) && !array_key_exists('ambalaj_adi', $ek1) && !array_key_exists('birim_dara_kg', $ek1), json_encode($r, JSON_UNESCAPED_UNICODE));
$eid = (int)$r['id'];
ok('eski şema: stok_kart_listesi çalışır', count(stok_kart_listesi($e)['satirlar']) === 1);
ok('eski şema: ambalaj_tip tanım listesi boş; ambalaj_tip kaydı kurulum mesajıyla reddedilir', stok_tanim_listesi($e, 'ambalaj_tip') === [] && ($tr = stok_tanim_kaydet($e, 'ambalaj_tip', 'Çuval', 10, 1)) && !$tr['ok'] && str_contains((string)$tr['hata'], 'migrate.php'));
$hr = stok_kart_hizli_ekle($e, ['ad' => 'Eski Hızlı', 'tip' => 'urun', 'ana_birim' => 'kg', 'ambalaj_tip_id' => '1'], 1);
ok('eski şema: stok_kart_hizli_ekle normal kart açar (hizli=false, eksik listesi boş, bayrak yazılmaz)', $hr['ok'] && $hr['hizli'] === false && $hr['eksik_alanlar'] === [] && stok_kart_oku($e, (int)$hr['id']) !== null, json_encode($hr, JSON_UNESCAPED_UNICODE));
$m1 = stok_ek_migrate($e);
$durumSay = static function (array $rap, string $d): int { return count(array_filter($rap, static fn($x) => $x['durum'] === $d)); };
ok('stok_ek_migrate (1.): 5 kolon + 3 indeks + 2 tohum eklendi, md_id kaldırıldı, hata yok', $durumSay($m1, 'eklendi') === 10 && $durumSay($m1, 'kaldirildi') === 1 && $durumSay($m1, 'hata') === 0, json_encode($m1, JSON_UNESCAPED_UNICODE));
ok('migrate sonrası: md_id + idx_stk_md YOK; 5 kolon + idx_stk_ambalaj/hks/hizli VAR', !in_array('md_id', $eKol(), true) && !in_array('idx_stk_md', $eIx(), true)
    && !array_diff(['ambalaj_tip_id', 'birim_dara_kg', 'hks_urun_id', 'hks_urun_ad', 'hizli'], $eKol()) && !array_diff(['idx_stk_ambalaj', 'idx_stk_hks', 'idx_stk_hizli'], $eIx()));
ok('migrate sonrası: stok_ek_hazir + stok_ek_durum hazır; mevcut kart korunur (hizli=0 varsayılan)', stok_ek_hazir($e) && stok_ek_durum($e)['hazir'] && ($k = stok_kart_oku($e, $eid)) && $k['ad'] === 'ESKİ ŞEMA KARTI' && (int)$k['hizli'] === 0);
ok('Ambalaj Tipi sistem tohumu: Kasa (kasa) + Palet (palet), kod dolu', array_column(stok_tanim_listesi($e, 'ambalaj_tip'), 'kod', 'ad') === ['KASA' => 'kasa', 'PALET' => 'palet']);
$m2 = stok_ek_migrate($e);
ok('stok_ek_migrate (2.): idempotent — hepsi "var", hata yok, tohum çoğalmaz', $durumSay($m2, 'var') === count($m2) && count($m2) === 11 && count(stok_tanim_listesi($e, 'ambalaj_tip')) === 2, json_encode($m2, JSON_UNESCAPED_UNICODE));
$bos = new PDO('sqlite::memory:'); $bos->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
ok('stok tabloları yokken stok_ek_migrate tek "hata" satırı (önce Stok kartı)', ($mb = stok_ek_migrate($bos)) && count($mb) === 1 && $mb[0]['durum'] === 'hata' && !stok_ek_hazir($bos));
$eKasa = (int)array_column(stok_tanim_listesi($e, 'ambalaj_tip'), 'id', 'kod')['kasa'];
ok('sistem ambalaj tipi SİLİNEMEZ', !($sr = stok_tanim_sil($e, $eKasa, 1))['ok'] && ($sr['kod'] ?? '') === 'kullanimda' && stok_tanim_bul($e, $eKasa) !== null);
ok('sistem ambalaj tipinin adı değişmez (kod sistem), sırası değişir', !($sr = stok_tanim_kaydet($e, 'ambalaj_tip', 'Kasa Plastik', 10, 1, $eKasa))['ok'] && ($sr['kod'] ?? '') === 'sistem'
    && stok_tanim_kaydet($e, 'ambalaj_tip', 'Kasa', 5, 1, $eKasa)['ok'] && (int)stok_tanim_bul($e, $eKasa)['sira'] === 5);
ok('sistem ambalaj tipi pasifleştirilir / yeniden aktifleşir', stok_tanim_durum($e, $eKasa, false, 1)['ok'] && (int)stok_tanim_bul($e, $eKasa)['aktif'] === 0 && stok_tanim_durum($e, $eKasa, true, 1)['ok']);
$tc = stok_tanim_kaydet($e, 'ambalaj_tip', 'Çuval', 30, 1);
ok('kullanıcı ambalaj tipi eklenir (kodsuz) ve kullanılmıyorsa silinir', $tc['ok'] && stok_tanim_sil($e, (int)$tc['id'], 1)['ok']);
$r = stok_kart_kaydet($e, ['ad' => 'Kasalı Kart', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$eKasa, 'birim_dara_kg' => '1,8'], 1);
ok('ambalaj tipi kullanım sayısı = onu kullanan stok kartı sayısı (Kasa: 1)', $r['ok'] && (int)array_column(stok_tanim_listesi($e, 'ambalaj_tip'), 'kullanim', 'kod')['kasa'] === 1);
$tc2 = stok_tanim_kaydet($e, 'ambalaj_tip', 'Sandık', 40, 1);
stok_kart_kaydet($e, ['ad' => 'Sandıklı Kart', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$tc2['id'], 'birim_dara_kg' => '12'], 1);
ok('kullanılan KULLANICI ambalaj tipi silinemez (kullanimda)', !($sr = stok_tanim_sil($e, (int)$tc2['id'], 1))['ok'] && ($sr['kod'] ?? '') === 'kullanimda');

echo "\n=== 21. v611 — birim dara ayrıştırma / biçim (100× hata koruması) ===\n";
foreach ([['1,8', 1800], ['1.8', 1800], ['0,250', 250], ['0.500', 500], ['25', 25000], ['1000', 1000000], ['1.000,000', 1000000], ['0', 0], [' 2,5 ', 2500], [1.8, 1800], [2, 2000],
    ['1.234,5', null], ['1.000,5', null], ['1000,001', null], ['1001', null], ['-1', null], ['1,2345', null], ['abc', null], ['1.2.3', null], ['1,8,1', null], ['12.500.000', null], ['', null], [[], null], [true, null], [null, null], ['1.23,4', null]] as [$g, $bek]) {
    ok('stok_dara_coz(' . json_encode($g) . ') = ' . json_encode($bek), stok_dara_coz($g) === $bek, json_encode(stok_dara_coz($g)));
}
foreach ([[1800, '1,8'], [250, '0,25'], [25000, '25'], [1000000, '1.000'], [0, '0'], [1234, '1,234']] as [$g, $bek]) ok("stok_dara_bicim($g) = $bek", stok_dara_bicim($g) === $bek, stok_dara_bicim($g));

echo "\n=== 22. v611 — kart ek alanları: ambalaj · dara zorunluluğu · HKS ürün ===\n";
stok_ek_migrate($db);   // ana test DB'si yeni kurulum DDL'iyle zaten hazır → yalnız tohum
$AMB = array_column(stok_tanim_listesi($db, 'ambalaj_tip'), 'id', 'kod');
$KASA = (int)$AMB['kasa']; $PALET = (int)$AMB['palet'];
$GRUP = (int)stok_tanim_listesi($db, 'grup')[0]['id'];
stok_t_hks_katalog($db, null);
ok('HKS kataloğu yokken stok_hks_urunler() = null', stok_hks_urunler(true) === null);
$r = stok_kart_kaydet($db, ['ad' => 'Ambalajlı Malzeme', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => '1,8', 'hks_urun_id' => '999'], 1);
$K1 = (int)($r['id'] ?? 0); $k = $K1 ? stok_kart_oku($db, $K1) : [];
ok('katalog yokken kayıt ENGELLENMEZ: ambalaj Kasa, dara 1.800 (DECIMAL), HKS boş; ambalaj_adi okunur', $r['ok'] && (int)$k['ambalaj_tip_id'] === $KASA && stok_milli($k['birim_dara_kg']) === 1800 && $k['hks_urun_id'] === null && $k['ambalaj_adi'] === 'KASA', json_encode($r, JSON_UNESCAPED_UNICODE));
$r = stok_kart_kaydet($db, ['ad' => 'Ambalajlı Ürün', 'tip' => 'urun', 'ana_birim' => 'kg', 'ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => '1,8', 'hks_urun_id' => '999'], 1);
$k = !empty($r['id']) ? stok_kart_oku($db, (int)$r['id']) : [];
ok('v614: ürün kartına ambalaj + dara gönderilse de BOŞ kaydedilir (katalog yokken HKS de boş, kayıt engellenmez)', $r['ok'] && $k['ambalaj_tip_id'] === null && $k['birim_dara_kg'] === null && $k['hks_urun_id'] === null, json_encode([$r, $k['ambalaj_tip_id'] ?? '?', $k['birim_dara_kg'] ?? '?'], JSON_UNESCAPED_UNICODE));
$r = stok_kart_kaydet($db, ['ad' => 'Ambalajlı Ürün 2', 'tip' => 'urun', 'ana_birim' => 'kg', 'ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => ''], 1);
ok('v614: ürün kartında ambalaj seçili + dara boş → hata DEĞİL (alanlar yok sayılır)', $r['ok'] && stok_kart_oku($db, (int)$r['id'])['ambalaj_tip_id'] === null, json_encode($r, JSON_UNESCAPED_UNICODE));
$hata = [
    'ambalaj seçili + dara boş → zorunlu' => [['ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => ''], 'birim_dara_kg'],
    'ambalaj seçili + dara 0 → zorunlu' => [['ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => '0'], 'birim_dara_kg'],
    'dara 1.234,5 (aralık dışı)' => [['birim_dara_kg' => '1.234,5'], 'birim_dara_kg'],
    'dara harf' => [['birim_dara_kg' => '1,8kg'], 'birim_dara_kg'],
    'ambalaj = grup tanımı id\'si' => [['ambalaj_tip_id' => (string)$GRUP, 'birim_dara_kg' => '1'], 'ambalaj_tip_id'],
    'ambalaj harf' => [['ambalaj_tip_id' => 'kasa', 'birim_dara_kg' => '1'], 'ambalaj_tip_id'],
];
foreach ($hata as $ad => [$g, $alan]) {
    $r = stok_kart_kaydet($db, ['ad' => 'Hatalı Ek Kart', 'tip' => 'malzeme', 'ana_birim' => 'adet'] + $g, 1);
    ok("ek alan reddi: $ad → alanlar.$alan", !$r['ok'] && isset($r['alanlar'][$alan]), json_encode($r, JSON_UNESCAPED_UNICODE));
}
$r = stok_kart_kaydet($db, ['ad' => 'Darasız Kart', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'birim_dara_kg' => '0'], 1);
ok('ambalaj yokken dara 0 kabul (0–1.000 aralığı)', $r['ok'] && stok_milli(stok_kart_oku($db, (int)$r['id'])['birim_dara_kg']) === 0);
$r = stok_kart_kaydet($db, ['ad' => 'Paletli Kart', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$PALET, 'birim_dara_kg' => '25'], 1);
$KP = (int)$r['id'];
stok_tanim_durum($db, $PALET, false, 1);
$r = stok_kart_kaydet($db, ['ad' => 'Yeni Paletli', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$PALET, 'birim_dara_kg' => '25'], 1);
ok('PASİF ambalaj tipi yeni kartta seçilemez', !$r['ok'] && str_contains((string)($r['alanlar']['ambalaj_tip_id'] ?? ''), 'Pasif'));
$r = stok_kart_kaydet($db, ['ad' => 'Paletli Kart (güncel)', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$PALET, 'birim_dara_kg' => '25'], 1, $KP);
ok('pasif tip kartın MEVCUT değeriyse düzenlemede kalır', $r['ok'] && (int)stok_kart_oku($db, $KP)['ambalaj_tip_id'] === $PALET);
stok_tanim_durum($db, $PALET, true, 1);
$au = audit_say('update');
$r = stok_kart_kaydet($db, ['ad' => 'Paletli Kart (güncel)', 'kod' => stok_kart_oku($db, $KP)['kod'], 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$PALET, 'birim_dara_kg' => '25,000'], 1, $KP);
ok('dara sayısal karşılaştırma: "25,000" = 25 → değişiklik yok, audit yok', $r['ok'] && audit_say('update') === $au);
$r = stok_kart_kaydet($db, ['ad' => 'Paletli Kart (güncel)', 'tip' => 'malzeme', 'ana_birim' => 'adet'], 1, $KP);
ok('girdide ek alan anahtarı YOKSA düzenleme ek alanlara dokunmaz', $r['ok'] && (int)stok_kart_oku($db, $KP)['ambalaj_tip_id'] === $PALET && stok_milli(stok_kart_oku($db, $KP)['birim_dara_kg']) === 25000);

stok_t_hks_katalog($db, [['201', 'Domates'], ['202', 'Biber'], ['203', 'Biber'], ['204', 'Kayısı']]);
ok('katalog varken stok_hks_urunler() 4 ürün', count(stok_hks_urunler() ?? []) === 4);
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_id' => '201', 'hks_urun_ad' => 'Sahte Ad'], 1);
$KH = (int)($r['id'] ?? 0);
ok('HKS id 201 → kaydedilen ad KATALOGDAN ("Domates"; istemcinin adı yok sayılır)', $r['ok'] && stok_kart_oku($db, $KH)['hks_urun_id'] === '201' && stok_kart_oku($db, $KH)['hks_urun_ad'] === 'Domates');
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_id' => '', 'hks_urun_ara' => 'kayısı'], 1, $KH);
ok('JS kapalı yolu: hks_urun_ara metni TR-duyarsız tam adla çözülür (kayısı → 204 Kayısı)', $r['ok'] && stok_kart_oku($db, $KH)['hks_urun_id'] === '204' && stok_kart_oku($db, $KH)['hks_urun_ad'] === 'Kayısı');
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_ara' => 'Biber'], 1, $KH);
ok('aynı adlı iki katalog ürünü ("Biber") → belirsiz, alan hatası (hks_urun_ara), kayıt değişmez', !$r['ok'] && isset($r['alanlar']['hks_urun_ara']) && stok_kart_oku($db, $KH)['hks_urun_id'] === '204');
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_ara' => 'Biber (#203)'], 1, $KH);
ok('"Ad (#id)" datalist yazımı → 203', $r['ok'] && stok_kart_oku($db, $KH)['hks_urun_id'] === '203');
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_id' => '999'], 1, $KH);
ok('katalogda olmayan HKS id → alan hatası', !$r['ok'] && isset($r['alanlar']['hks_urun_ara']));
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_id' => '', 'hks_urun_ara' => ''], 1, $KH);
ok('HKS alanı boşaltılır → id/ad NULL', $r['ok'] && stok_kart_oku($db, $KH)['hks_urun_id'] === null && stok_kart_oku($db, $KH)['hks_urun_ad'] === null);
stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_id' => '201'], 1, $KH);
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'malzeme', 'ana_birim' => 'kg', 'hks_urun_id' => '201'], 1, $KH);
ok('tip ürün DEĞİLSE HKS id/ad boşalır', $r['ok'] && stok_kart_oku($db, $KH)['hks_urun_id'] === null);
stok_kart_kaydet($db, ['ad' => 'HKS Kartı', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_id' => '201'], 1, $KH);
stok_t_hks_katalog($db, null);
$r = stok_kart_kaydet($db, ['ad' => 'HKS Kartı (katalogsuz)', 'tip' => 'urun', 'ana_birim' => 'kg', 'hks_urun_id' => '', 'hks_urun_ara' => ''], 1, $KH);
ok('katalog okunamıyorsa kayıt yapılır ve mevcut HKS seçimine DOKUNULMAZ', $r['ok'] && stok_kart_oku($db, $KH)['ad'] === 'HKS KARTI (KATALOGSUZ)' && stok_kart_oku($db, $KH)['hks_urun_id'] === '201');
ok('halkayit/HKS tablolarına yazma yok: stok_core/ui/ek_sema\'da hks_ tablosuna INSERT/UPDATE/DELETE yok', !preg_match('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?(hks_|\{\$on\})/i',
    (string)file_get_contents($ROOT . '/config/stok_core.php') . file_get_contents($ROOT . '/config/stok_ui.php') . file_get_contents($ROOT . '/config/stok_ek_sema.php')));

echo "\n=== 23. v611 — hızlı ekleme + TEK eksik kuralı ===\n";
foreach ([
    'eksiksiz ürün' => [['grup_id' => 3, 'ana_birim' => 'kg', 'tip' => 'urun', 'hks_urun_id' => '201'], []],
    'grup yok' => [['grup_id' => null, 'ana_birim' => 'kg', 'tip' => 'malzeme'], ['grup_id']],
    'ana birim boş' => [['grup_id' => 1, 'ana_birim' => '', 'tip' => 'malzeme'], ['ana_birim']],
    'ürün + HKS yok' => [['grup_id' => 1, 'ana_birim' => 'kg', 'tip' => 'urun', 'hks_urun_id' => ''], ['hks_urun_id']],
    'malzeme HKS istemez' => [['grup_id' => 1, 'ana_birim' => 'adet', 'tip' => 'malzeme'], []],
    'ambalaj + dara 0' => [['grup_id' => 1, 'ana_birim' => 'adet', 'tip' => 'malzeme', 'ambalaj_tip_id' => 2, 'birim_dara_kg' => '0.000'], ['birim_dara_kg']],
    'ambalaj + dara boş' => [['grup_id' => 1, 'ana_birim' => 'adet', 'tip' => 'malzeme', 'ambalaj_tip_id' => '2', 'birim_dara_kg' => null], ['birim_dara_kg']],
    'ambalaj yok + dara yok' => [['grup_id' => 1, 'ana_birim' => 'adet', 'tip' => 'malzeme', 'ambalaj_tip_id' => null], []],
    'hepsi eksik (malzeme)' => [['tip' => 'malzeme', 'ambalaj_tip_id' => 1], ['grup_id', 'ana_birim', 'birim_dara_kg']],
    'v614: ürün kartında ambalaj dara eksiği SAYILMAZ' => [['tip' => 'urun', 'ambalaj_tip_id' => 1], ['grup_id', 'ana_birim', 'hks_urun_id']],
] as $ad => [$kart, $bek]) ok("stok_kart_eksikler: $ad → " . json_encode($bek), stok_kart_eksikler($kart) === $bek, json_encode(stok_kart_eksikler($kart)));
foreach (['ad', 'tip', 'ana_birim'] as $z) {
    $g = ['ad' => 'Hızlı X', 'tip' => 'urun', 'ana_birim' => 'kg']; unset($g[$z]);
    $r = stok_kart_hizli_ekle($db, $g, 1);
    ok("hızlı ekle: $z zorunlu → alanlar.$z", !$r['ok'] && isset($r['alanlar'][$z]));
}
stok_t_hks_katalog($db, [['201', 'Domates'], ['204', 'Kayısı']]);
$ac = audit_say('create'); $oner = stok_kod_oner($db);
$r = stok_kart_hizli_ekle($db, ['ad' => 'Hızlı Kasa', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'ambalaj_tip_id' => (string)$KASA], 1);
$KZ = (int)($r['id'] ?? 0); $kz = $KZ ? stok_kart_oku($db, $KZ) : [];
ok('hızlı ekle: hizli=1, aktif, kod otomatik (' . $oner . '), ambalaj var dara yok (esnek) → eksik grup + dara', $r['ok'] && $r['hizli'] === true && (int)$kz['hizli'] === 1 && (int)$kz['aktif'] === 1 && $r['stok_kod'] === $oner && $kz['kod'] === $oner
    && $r['eksik_alanlar'] === ['grup_id', 'birim_dara_kg'], json_encode($r, JSON_UNESCAPED_UNICODE));
$r = stok_kart_hizli_ekle($db, ['ad' => 'Hızlı Ürün Ambalajlı', 'tip' => 'urun', 'ana_birim' => 'kg', 'ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => '2'], 1);
ok('v614: hızlı ekle ürün + ambalaj → ambalaj/dara boş kaydedilir, eksik grup + HKS (dara değil)', $r['ok'] && stok_kart_oku($db, (int)$r['id'])['ambalaj_tip_id'] === null && stok_kart_oku($db, (int)$r['id'])['birim_dara_kg'] === null && $r['eksik_alanlar'] === ['grup_id', 'hks_urun_id'], json_encode($r, JSON_UNESCAPED_UNICODE));
ok('hızlı ekle: audit create + "hizli":1 (iki hızlı kart: kasa + v614 ürün)', audit_say('create') === $ac + 2 && say('audit_log', "module = 'stok' AND action = 'create' AND record_id = ? AND new_values LIKE ?", [$KZ, '%"hizli":1%']) === 1);
$r = stok_kart_hizli_ekle($db, ['ad' => 'Hızlı Kayısı', 'tip' => 'urun', 'ana_birim' => 'kg', 'grup_id' => (string)$GRUP, 'hks_urun_ad' => 'Kayısı'], 1);
ok('hızlı ekle: hks_urun_ad katalogdan ADLA çözülür (204); eksik yok ama bayrak yine 1 (gözden geçirilecek)', $r['ok'] && stok_kart_oku($db, (int)$r['id'])['hks_urun_id'] === '204' && $r['eksik_alanlar'] === [] && (int)stok_kart_oku($db, (int)$r['id'])['hizli'] === 1);
$r = stok_kart_hizli_ekle($db, ['ad' => 'Hızlı Hatalı', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'birim_dara_kg' => '5000'], 1);
ok('hızlı ekle: geçersiz dara yine REDDEDİLİR (yalnız zorunluluk esner)', !$r['ok'] && isset($r['alanlar']['birim_dara_kg']));
$L = stok_kart_listesi($db); $lz = null; foreach ($L['satirlar'] as $x) if ((int)$x['id'] === $KZ) $lz = $x;
ok('liste satırı hizli=1 + ambalaj_adi Kasa taşır', $lz !== null && (int)$lz['hizli'] === 1 && $lz['ambalaj_adi'] === 'KASA');
$r = stok_kart_kaydet($db, ['ad' => 'Hızlı Kasa', 'kod' => $kz['kod'], 'tip' => 'malzeme', 'ana_birim' => 'adet', 'grup_id' => (string)$GRUP, 'ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => ''], 1, $KZ);
ok('normal formdan kayıt, eksik VAR (dara) → kayıt YAPILIR (dara esnek), hizli=1 KALIR, uyarı + eksik_alanlar döner', $r['ok'] && (int)stok_kart_oku($db, $KZ)['hizli'] === 1 && (int)stok_kart_oku($db, $KZ)['grup_id'] === $GRUP
    && ($r['eksik_alanlar'] ?? null) === ['birim_dara_kg'] && str_contains((string)($r['uyari'] ?? ''), 'Birim dara'), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = stok_kart_kaydet($db, ['ad' => 'Hızlı Kasa', 'kod' => $kz['kod'], 'tip' => 'malzeme', 'ana_birim' => 'adet', 'grup_id' => (string)$GRUP, 'ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => '1,5'], 1, $KZ);
ok('eksikler tamamlanınca hizli=0 (renk normale döner), uyarı yok', $r['ok'] && (int)stok_kart_oku($db, $KZ)['hizli'] === 0 && !isset($r['uyari']) && !isset($r['hizli']), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = stok_kart_kaydet($db, ['ad' => 'Hızlı Kasa', 'kod' => $kz['kod'], 'tip' => 'malzeme', 'ana_birim' => 'adet', 'grup_id' => (string)$GRUP, 'ambalaj_tip_id' => (string)$KASA, 'birim_dara_kg' => ''], 1, $KZ);
ok('bayrak indikten sonra kart NORMAL: ambalaj seçiliyken dara boş artık hata', !$r['ok'] && isset($r['alanlar']['birim_dara_kg']));
$r = stok_kart_kaydet($db, ['ad' => 'Normal Eksik', 'tip' => 'urun', 'ana_birim' => 'kg'], 1);
ok('normal formdan YENİ kart eksikli olsa da hizli=0 (bayrak yalnız hızlı eklemede)', $r['ok'] && (int)stok_kart_oku($db, (int)$r['id'])['hizli'] === 0 && !isset($r['uyari']));
stok_t_hks_katalog($db, null);

echo "\n=== 24. v611 — depo kuralı: fiş depoları yalnız Depo Tanımları (geçiş) ===\n";
ok('geçiş açık: stok_depo_gecis_acik + seçenekler = depot_options (Merkez + Şube)', stok_depo_gecis_acik($db) && stok_depo_secenekleri($db) === ['Merkez Depo', 'Şube Depo']);
ok('stok_depo_gecerli: TR-duyarsız yazım listeden döner; listede olmayan null', stok_depo_gecerli($db, 'MERKEZ DEPO') === 'Merkez Depo' && stok_depo_gecerli($db, 'Eski Depo') === null && stok_depo_gecerli($db, '') === null);
$f0 = say('stok_fisler'); $h0 = say('stok_hareketler');
$r = $fis('giris', 'Eski Depo', [[$A, '5', '1']], ['neden_id' => (string)$ALIS]);
ok('geçiş açık + Depo Tanımları\'nda olmayan depo → alanlar.depo (aktif değil), yazılmaz', !$r['ok'] && str_contains((string)($r['alanlar']['depo'] ?? ''), 'Depo Tanımları') && say('stok_fisler') === $f0);
$r = $fis('transfer', 'Merkez Depo', [[$A, '1']], ['hedef_depo' => 'Eski Depo']);
ok('transfer hedefi Depo Tanımları dışında → alanlar.hedef_depo', !$r['ok'] && str_contains((string)($r['alanlar']['hedef_depo'] ?? ''), 'Depo Tanımları') && say('stok_fisler') === $f0);
stok_t_depo_gecis($db, false);
ok('geçiş KAPALI: stok_depo_secenekleri = [] (eski depolar seçilemez)', !stok_depo_gecis_acik($db) && stok_depo_secenekleri($db) === []);
foreach ([['giris', ['neden_id' => (string)$ALIS]], ['cikis', ['neden_id' => (string)$SATIS, 'eksiye_izin' => '1']], ['transfer', ['hedef_depo' => 'Şube Depo']]] as [$tr, $ek]) {
    $r = $fis($tr, 'Merkez Depo', [[$A, '1', $tr === 'transfer' ? '' : '1']], $ek);
    ok("geçiş KAPALI: $tr fişi REDDEDİLİR (kod depo_gecis, mesaj), hiçbir şey yazılmaz", !$r['ok'] && ($r['kod'] ?? '') === 'depo_gecis' && $r['hata'] === STOK_DEPO_GECIS_MESAJ && say('stok_fisler') === $f0 && say('stok_hareketler') === $h0, json_encode($r, JSON_UNESCAPED_UNICODE));
}
ok('geçiş KAPALI: Kantardan doldur önerisi depo boş gelir (Depo Tanımları dışı depo önerilmez)', stok_kantar_satir_oneri(['id' => 1, 'fis_no' => '1', 'giris_tarih' => $bugun, 'firma_adi' => '', 'malin_cinsi' => '', 'depo' => 'Merkez Depo', 'net_kg' => 10], [], [], stok_depo_secenekleri($db))['depo'] === '');
ok('geçiş KAPALI: mevcut fiş listesi/okuma etkilenmez', count(stok_fis_listesi($db, 'giris')['satirlar']) > 0 && stok_fis_oku($db, $KF1) !== null);
stok_t_depo_gecis($db, true);
ok('geçiş yeniden açık: fiş kaydı çalışır', $fis('giris', 'Merkez Depo', [[$A, '1', '1']], ['neden_id' => (string)$ALIS])['ok']);

siparis_test_bitir();
