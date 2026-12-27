<?php
// =========================================================
// scripts/sebo_palet_duzelt_e2e_smoke.php — Palet Fişleri'nde Düzelt / Sil → SEBO, uçtan uca (v705, modül 'palet_duzelt')
//   GERÇEK palet_fisleri.php (alt süreç) → kuyruk → GERÇEK ajan + yazıcı → sentetik Firebird (SEBO tetikleyicileriyle) → ayna → eşleştirici.
//   1 kapılar (anahtar kapalı = eski davranış; yetki; SEBO kullanıcısı) · 2 düzeltme · 3 kart değişimi · 4 çakışma · 5 ekran izi · 6 bekleyen iş
//   · 7 karışık palet · 8 sil = SEBO'da İptal · 9 araca yüklenmiş · 10 yazıcı: geri alma. SEBO'ya bağlanmaz; veri uydurma.
//   · 11 canlı öncesi inceleme kusurları (yalnız değişen alan, kayıp sonuç, anahtar kapanması, elle kilit).
//   pdo_firebird / isql-fb yoksa ATLANIR (çıkış 0).
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

echo "=== 1. Kapılar ===\n";
ok('4 fiş SEBO\'dan geldi ve eşleşti', $bag(101) === 'eslesti' && $bag(102) === 'eslesti' && $bag(104) === 'eslesti', $cikti . json_encode([$t['ozet'], array_slice($loglar, -3), $sql('SELECT sebo_ref, durum, hata_mesaji FROM sebo_palet_bag')->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE));
$j = pdz_post($form(1040, ['aciklama2' => 'YALNIZ BİZDE']));
ok('anahtar KAPALI: düzeltme eskisi gibi yalnız bizde, iş açılmaz', ($j['ok'] ?? false) && $isSay() === 0 && $bag(104) === 'eslesti', json_encode($j, JSON_UNESCAPED_UNICODE));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1'], 1);
$j = pdz_post($form(1010, ['aciklama2' => 'X']));
ok('SEBO kullanıcısı eşlenmemişse kaydetmez, bizde de değişmez', !$j['ok'] && str_contains($j['error'], 'SEBO karşılığı yok') && (string)$pal(1010)['aciklama2'] === '', json_encode($j, JSON_UNESCAPED_UNICODE));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$rol = ['muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.edit', 'muhasebe.palet_fisleri.delete', 'muhasebe.palet_fisleri.create'];
$j = pdz_post($form(1010, ['aciklama2' => 'X']), ['admin' => false, 'perms' => $rol]);
ok('SEBO düzeltme izni olmayan rol kaydedemez', !$j['ok'] && str_contains($j['error'], 'yetkiniz yok') && $isSay() === 0, json_encode($j, JSON_UNESCAPED_UNICODE));
$oge = role_content_flat()['ui.sebo.palet_duzelt'] ?? null;
ok('içerik izni katalogda, varsayılan kapalı, eski rollere açılmaz', $oge !== null && (int)$oge['since'] === 0 && !in_array('ui.sebo.palet_duzelt', role_content_expand($rol, 0), true));
$j = pdz_post($form(1010));
ok('değişiklik yoksa iş açılmaz', ($j['ok'] ?? false) && $isSay() === 0 && $bag(101) === 'eslesti', json_encode($j, JSON_UNESCAPED_UNICODE));

echo "\n=== 2. Düzeltme ===\n";
$gunce = (int)$fb("SELECT COUNT(*) AS N FROM GUNCE")[0]['N'];
$j = pdz_post($form(1010, ['parti_no' => 'YENİ-ŞĞ', 'kasa_adeti' => 70, 'brut_kg' => 1000, 'dara_kg' => 99, 'aciklama2' => 'NOT']), ['admin' => false, 'perms' => [...$rol, 'ui.sebo.palet_duzelt']]);
ok('izinli rol kaydeder: tek iş, bağ «gönderimde», dara SEBO kuralıyla (70 × 1,8 + 25 = 151)', ($j['ok'] ?? false) && $isSay() === 1 && $bag(101) === 'gonderimde' && (float)$j['row']['dara_kg'] === 151.0 && (float)$j['row']['net_kg'] === 849.0,
    json_encode($j, JSON_UNESCAPED_UNICODE));
ok('listede «SEBO\'ya yazılıyor»', str_contains($j['row']['islem'], "SEBO'ya yazılıyor"));
sebo_pe_isle($db, [101], 1, true);
ok('beklerken eşleştirici eski SEBO değerini geri yazmaz', $pal(1010)['parti_no'] === 'YENİ-ŞĞ');
$sql("UPDATE sebo_kopru SET ajan_surum = '1.16.0' WHERE id = 1");
ok('eski köprü programında ekranda uyarı', str_contains(pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], 'köprü programı eski'));
$t = $ajan->tur();
$f = $fis(101); $d = $det(101)[0];
ok('SEBO başlığı + satırı yazıldı; USER_ACT SEBO yazımıyla', ($t['ozet']['gonderim'] ?? '') === 'yazildi 1' && $f['PARTI_NO'] === 'YENİ-ŞĞ' && $f['ACIKLAMA2'] === 'NOT' && $f['USER_NAME'] === 'SEBOKUL1' && $f['USER_ACT'] === 'Degişti'
    && (int)$d['ADET'] === 70 && (float)$d['DARALI'] === 1000.0 && (float)$d['DARA'] === 151.0 && (float)$d['SAFI'] === 849.0, json_encode([$t['ozet'], $f, $d, array_slice($loglar, -3)], JSON_UNESCAPED_UNICODE));
ok('değişmeyen alanlar aynı; diğer fişlere dokunulmadı; GUNCE\'ye tek satır', (int)$f['BELGE_NO'] === 1101 && $f['ACIKLAMA'] === '375-430' && (int)$f['CARI_REF'] === 11 && (int)$d['STOK_REF'] === 21 && $fis(104)['USER_ACT'] === 'Eklendi'
    && (int)$fb('SELECT COUNT(*) AS N FROM GUNCE')[0]['N'] === $gunce + 1);
ok('sitede eşitlendi, bağ serbest', $tek('SELECT durum FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1') === SeboKayitDurumu::ESITLENDI && $bag(101) === 'eslesti');
$j = pdz_post($form(1010, ['aciklama2' => 'NOT-2']));
ok('ayna yenilenmeden ikinci düzeltme de kabul edilir (yalnız o alan)', ($j['ok'] ?? false) && array_keys(json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true)['degisen']) === ['aciklama2'], json_encode($j, JSON_UNESCAPED_UNICODE));
$ajan->tur(); $ajan->tur();
ok('SEBO → site dönüşünde değerler aynı', $fis(101)['ACIKLAMA2'] === 'NOT-2' && $pal(1010)['aciklama2'] === 'NOT-2' && $pal(1010)['parti_no'] === 'YENİ-ŞĞ' && (float)$pal(1010)['dara_kg'] === 151.0 && $bag(101) === 'eslesti');

echo "\n=== 3. Kart değişimi ===\n";
$j = pdz_post($form(1010, ['kasa_stok_id' => $KASA2, 'urun' => $kartAd($URUN2), 'urun_stok_id' => $URUN2]));
$ajan->tur();
$d = $det(101)[0];
ok('ürün + kasa SEBO kartına çevrildi, dara SEBO kartından (70 × 0,5 + 25 = 60)', (int)$d['STOK_REF'] === 22 && (int)$d['AMBALAJ_REF'] === 42 && (float)$d['AMB_DARA'] === 0.5 && (float)$d['DARA'] === 60.0 && (float)$d['SAFI'] === 940.0, json_encode([$j, $d], JSON_UNESCAPED_UNICODE));

echo "\n=== 4. Çakışma ===\n";
$ajan->tur();
pdz_post($form(1010, ['parti_no' => 'SİTE']));
$fb("UPDATE IHRACATPALET SET PARTI_NO = 'SEBO', USER_NAME = 'SEBOKUL2' WHERE REF = 101");
$ajan->tur(); $ajan->tur();
$g = pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'];
ok('aynı alan SEBO\'da da değiştiyse üstüne YAZILMAZ; bizde SEBO değeri + anlaşılır mesaj', $fis(101)['PARTI_NO'] === 'SEBO' && $pal(1010)['parti_no'] === 'SEBO' && $bag(101) === 'eslesti' && str_contains($g, '1101 numaralı palet fişi') && str_contains($g, 'Parti No'),
    json_encode([$fis(101)['PARTI_NO'], $pal(1010)['parti_no'], sebo_pdz_hatalar($db, 1)], JSON_UNESCAPED_UNICODE));
pdz_post($form(1010, ['aciklama2' => 'SİTE']));
$fb("UPDATE IHRACATPALET SET ACIKLAMA = 'SEBO-A', USER_NAME = 'SEBOKUL2' WHERE REF = 101");
$ajan->tur(); $ajan->tur();
ok('FARKLI alanlar değiştiyse iki değişiklik de kalır; eski hata mesajı kalkar', $fis(101)['ACIKLAMA'] === 'SEBO-A' && $fis(101)['ACIKLAMA2'] === 'SİTE' && $pal(1010)['aciklama1'] === 'SEBO-A' && $pal(1010)['aciklama2'] === 'SİTE' && sebo_pdz_hatalar($db, 1) === []);

echo "\n=== 5. Ekran izi ===\n";
$g = pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'];
$iz = preg_match('/data-id="' . $pid(1010) . '" data-iz="([0-9a-f]{12})"/', $g, $m) ? $m[1] : '';
$eskiForm = $form(1010, ['iz' => $iz, 'aciklama1' => 'ESKİ EKRAN']);
$fb("UPDATE IHRACATPALET SET PARTI_NO = 'SEBO-2', USER_NAME = 'SEBOKUL2' WHERE REF = 101");
$ajan->tur();
$j = pdz_post($eskiForm);
ok('pencere açıkken SEBO\'da değişen fişin üstüne eski değerler yazılmaz', $iz !== '' && !$j['ok'] && str_contains($j['error'], 'yenileyip') && $isSay() === 0, json_encode([$iz, $j], JSON_UNESCAPED_UNICODE));
$iz2 = preg_match('/data-id="' . $pid(1010) . '" data-iz="([0-9a-f]{12})"/', pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], $m) ? $m[1] : '';
$j = pdz_post($form(1010, ['iz' => $iz2, 'aciklama1' => 'YENİ EKRAN']));
$j2 = pdz_post($form(1010, ['iz' => (string)($j['row']['iz'] ?? ''), 'aciklama1' => 'YENİ EKRAN 2']));
ok('yenilenen satırla kaydedilir; dönen iz ile art arda düzeltilir', ($j['ok'] ?? false) && ($j2['ok'] ?? false) && $isSay() === 1, json_encode([$j, $j2], JSON_UNESCAPED_UNICODE));

echo "\n=== 6. Bekleyen iş ===\n";
$y = json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true);
ok('ajan almadan ikinci kaydetme tek işte birleşir (eski = SEBO değeri)', $y['degisen'] === ['aciklama' => ['eski' => 'SEBO-A', 'yeni' => 'YENİ EKRAN 2']], json_encode($y, JSON_UNESCAPED_UNICODE));
$j = pdz_post($form(1010, ['aciklama1' => 'SEBO-A']));
ok('SEBO\'daki değere dönülürse iş kalkar, bağ serbest', ($j['ok'] ?? false) && $isSay() === 0 && $bag(101) === 'eslesti');

echo "\n=== 7. Karışık palet ===\n";
$j = pdz_post($form(1021, ['brut_kg' => 700, 'aciklama1' => 'KARIŞIK']));
$ajan->tur();
$d = $det(102);
ok('ikinci satırdan düzeltme: satırın ürünü korunur, palet darası yeniden dağılır (300/1000 × 25 = 8)', ($j['ok'] ?? false) && (int)$d[1]['STOK_REF'] === 22 && (int)$d[0]['STOK_REF'] === 21 && (float)$d[1]['DARALI'] === 700.0
    && (float)$d[0]['DARA'] === 62.0 && (float)$d[1]['DARA'] === 126.0 && $fis(102)['ACIKLAMA'] === 'KARIŞIK', json_encode([$j, $d], JSON_UNESCAPED_UNICODE));
$j = pdz_post(['pf_action' => 'delete', 'id' => $pid(1021)]);
ok('karışık palette tek satır silinemez', !$j['ok'] && str_contains($j['error'], 'tek satır silinemez'));

echo "\n=== 8. Sil = SEBO'da İptal ===\n";
$ajan->tur();
$sil = $pid(1010); $rid = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 101');
$j = pdz_post(['pf_action' => 'delete', 'id' => $sil], ['admin' => false, 'perms' => $rol]);
ok('izinsiz rol silemez', !$j['ok'] && str_contains($j['error'], 'yetkiniz yok'));
$j = pdz_post(['pf_action' => 'delete', 'id' => $sil]);
ok('silinen fiş listede KIRMIZI kalır (yenilense de), SEBO\'ya yazılana dek satırı saklanır', ($j['sebo_iptal'] ?? false) && str_contains(pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], 'data-id="' . $sil . '" class="pf-row-silinecek" data-silme="iptal_bekliyor"') && $pal(1010) !== [], json_encode($j, JSON_UNESCAPED_UNICODE));
ok('iptal beklerken düzeltilemez', str_contains((string)(pdz_post($form(1010, ['aciklama1' => 'Z']))['error'] ?? ''), 'iptal ediliyor'));
$ajan->tur();
ok('SEBO\'da USER_ACT = İptal, satırları SEBO tetikleyicisi sildi, kayıt durur', $fis(101)['USER_ACT'] === 'İptal' && $det(101) === []);
$ajan->tur();
ok('iptal aynadan gelince bizdeki palet kalkar; önceki hâli saklanır', $bag(101) === 'iptal' && (int)$tek('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?', [$rid]) === 0
    && str_contains((string)$tek('SELECT onceki_yerel FROM sebo_palet_bag WHERE sebo_ref = 101'), '"kasa_adeti"'), $bag(101));
ok('iptal edilen fiş listede kırmızı «İptal» satırı olarak durur', str_contains(pdz_istek(['get' => ['baslangic' => '2026-12-01']])['govde'], 'data-id="i' . $rid . '-' . $sil . '" class="pf-row-silinecek" data-silme="iptal"'));
$j = pdz_post(['pf_action' => 'kalici_sil', 'rid' => $rid]);
$ajan->tur(); $ajan->tur();
ok('ikinci Sil = SEBO\'dan da silinir (gerçek Firebird), kayıt çöp kutusunda', ($j['ok'] ?? false) && $bag(101) === 'silindi' && (int)$tek('SELECT COUNT(*) FROM sebo_palet_cop WHERE sebo_ref = 101') === 1
    && (int)$tek('SELECT COUNT(*) FROM loading_records WHERE id = ?', [$rid]) === 0, json_encode([$j, $bag(101)], JSON_UNESCAPED_UNICODE));
pdz_post(['pf_action' => 'delete', 'id' => $pid(1040)]);
$fb('UPDATE IHRACATPALET SET YUKLEME_REF = 901 WHERE REF = 104');
$ajan->tur(); $ajan->tur();
ok('silinirken SEBO\'da araca yüklendiyse iptal edilmez, fiş listeye geri gelir + mesaj', $fis(104)['USER_ACT'] !== 'İptal' && count($det(104)) === 1 && sebo_pdz_gizli_kayitlar($db) === [] && str_contains(implode(' ', sebo_pdz_hatalar($db, 1)), 'araca yüklenmiş'),
    json_encode(sebo_pdz_hatalar($db, 1), JSON_UNESCAPED_UNICODE));

echo "\n=== 9. Araca yüklenmiş ===\n";
$j = pdz_post($form(1030, ['aciklama1' => 'Z']));
ok('araca yüklenmiş fiş düzeltilemez', !$j['ok'] && str_contains($j['error'], 'araca yüklenmiş'), json_encode($j, JSON_UNESCAPED_UNICODE));

echo "\n=== 10. Yazıcı ===\n";
$yz = ajan_yazici('palet_duzelt', $fbAyar);
$yuk = static fn(array $ek): array => $ek + ['islem' => 'duzelt', 'hedef_ref' => 102, 'belge_no' => 1102, 'user_name' => 'SEBOKUL1', 'degisen' => [], 'satirlar' => [1020, 1021], 'detay' => []];
$once = [$fis(102), $det(102)];
$e = $hata(fn() => $yz->yaz($yuk(['degisen' => ['aciklama' => ['eski' => 'KARIŞIK', 'yeni' => 'YARIM']], 'detay' => [1020 => ['adet' => ['eski' => '30', 'yeni' => '31']]]]), static function (): void { throw new RuntimeException('ağ koptu'); }));
ok('site rezervi almazsa hiçbir şey yazılmaz', $e === 'ağ koptu' && [$fis(102), $det(102)] === $once, $e);
ok('satır kümesi SEBO\'da değiştiyse yazılmaz', str_contains($hata(fn() => $yz->yaz($yuk(['satirlar' => [1020], 'degisen' => ['aciklama' => ['eski' => 'KARIŞIK', 'yeni' => 'X']]]), static function (): void {})), 'Ürün satırları'));
ok('listede olmayan alan (belge no, şube) reddedilir', str_contains($hata(fn() => $yz->yaz($yuk(['degisen' => ['belge_no' => ['eski' => '1', 'yeni' => '2']]]), static function (): void {})), 'düzeltilemez') && [$fis(102), $det(102)] === $once);

echo "\n=== 11. Canlı öncesi inceleme kusurları ===\n";
foreach (range(105, 110) as $r) foreach ([$pf($r), $pd($r * 10, $r), "INSERT INTO GUNCE (BELGE_TIPI, BELGE_REF, USER_ACT) VALUES ('PF', $r, 'Eklendi')"] as $q) $fb(rtrim($q, ";\n"));
$ajan->tur();
ok('ek fişler geldi', $bag(105) === 'eslesti' && $bag(110) === 'eslesti');
$sonYuk = static fn(): array => json_decode((string)$tek('SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1'), true);

// a) yalnız bizde kalan eski düzeltme + adı değişen kart, ilgisiz bir düzeltmeyle SEBO'ya gitmez
$sql('UPDATE loading_pallets SET brut_kg = 750 WHERE id = ?', [$pid(1050)]);
$sql('UPDATE cari_kartlar SET unvan = ? WHERE id = ?', ['YENİ ÜNVAN', $MUS]);
$j = pdz_post($form(1050, ['aciklama2' => 'TEK ALAN']));
ok('yalnız değiştirilen alan yüke girer (yerel kilo farkı ve kart adı değişikliği gitmez)', ($j['ok'] ?? false) && $sonYuk()['degisen'] === ['aciklama2' => ['eski' => '', 'yeni' => 'TEK ALAN']] && $sonYuk()['detay'] === [], json_encode([$j, $sonYuk()], JSON_UNESCAPED_UNICODE));
$ajan->tur();
ok("yazıldıktan sonra kayıt SEBO'nun değerlerine döner; SEBO kilosu değişmedi", (float)$det(105)[0]['DARALI'] === 900.0 && (float)$pal(1050)['brut_kg'] === 900.0 && $pal(1050)['firma'] === 'YENİ ÜNVAN' && $fis(105)['ACIKLAMA2'] === 'TEK ALAN', json_encode($pal(1050), JSON_UNESCAPED_UNICODE));
$sql('UPDATE cari_kartlar SET unvan = ? WHERE id = ?', [$MUSAD, $MUS]);
$db->exec("UPDATE sebo_palet_bag SET kaynak_ozet = 'x' WHERE sebo_ref = 105"); sebo_pe_isle($db, [105], 1, true);

// b) sonuç kaybolur, iptal önce aynadan gelir → fiş yine de kalkar
$j = pdz_post(['pf_action' => 'delete', 'id' => $pid(1060)]);
$rid6 = (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = 106');
$is6 = (int)$tek("SELECT son_is_id FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1");
ok('silinmesi beklenen fiş yeni araç yüklemesine seçilemez', str_contains((static function () use ($db): string { require_once $GLOBALS['ROOT'] . '/config/yerel_yukleme.php'; return yy_uygun_kosul($db)[0]; })(), 'r.id NOT IN (' . $rid6 . ')'));
$kayipSonuc = true;
try { $ajan->tur(); } catch (AjanSiteHatasi) { }
$kayipSonuc = false;
$ajan->tur();   // iptal aynaya düşer, bağ hâlâ gönderimde
ok('sonuç kayıp: SEBO iptal etti, bağ «gönderimde» bekliyor', $fis(106)['USER_ACT'] === 'İptal' && $bag(106) === 'gonderimde', $bag(106));
$sql('UPDATE sebo_sync_jobs SET kilit_zamani = ? WHERE id = ?', ['2026-01-01 00:00:00', $is6]);
$ajan->tur(); $ajan->tur();
ok('kontrol sonucu gelince iptal uygulanır, paletler kalkar', $bag(106) === 'iptal' && (int)$tek('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?', [$rid6]) === 0,
    json_encode([$bag(106), $sql('SELECT durum, hata_ozet FROM sebo_sync_jobs WHERE id = ?', [$is6])->fetch(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE));

// c) anahtar kapatılınca bekleyen işler bırakılır
pdz_post(['pf_action' => 'delete', 'id' => $pid(1070)]);
pdz_post($form(1080, ['parti_no' => 'BEKLEYEN']));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);
ok("anahtar kapanınca bekleyen işler iptal, fiş geri görünür, değerler SEBO'daki, kullanıcı uyarılır", $isSay() === 0 && sebo_pdz_gizli_kayitlar($db) === [] && $bag(107) === 'eslesti' && $bag(108) === 'eslesti'
    && $pal(1080)['parti_no'] === 'P-108' && str_contains(implode(' ', sebo_pdz_hatalar($db, 1)), 'yazmayı kapattı'), json_encode([$isSay(), $bag(107), $bag(108), sebo_pdz_hatalar($db, 1)], JSON_UNESCAPED_UNICODE));
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '1'], 1);
$ajan->tur();
ok("yeniden açılınca unutulmuş iş SEBO'ya gitmez", $fis(107)['USER_ACT'] === 'Eklendi' && $fis(108)['PARTI_NO'] === 'P-108');

// d) eşleştirici kapalı → SEBO'ya yazılmaz (sonucu işleyecek kimse yok)
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '0', 1);
ok('eşleştirici kapalıyken yazma da kapalıdır', !sebo_pdz_acik($db));
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);

// e) kullanıcının elle kilitlediği fiş
$sql("UPDATE loading_records SET durum = 'yuklendi', locked_by = 1, locked_at = '2026-12-20 10:00:00' WHERE id = ?", [(int)$pal(1090)['loading_record_id']]);
$j = pdz_post($form(1090, ['parti_no' => 'KİLİTLİ']), ['perms' => ['records.unlock']]); $j2 = pdz_post(['pf_action' => 'delete', 'id' => $pid(1090)], ['perms' => ['records.unlock']]);
ok('elle kilitlenmiş fiş kilidi açılmadan düzeltilemez / silinemez', !$j['ok'] && !$j2['ok'] && str_contains($j['error'], 'elle kilitlenmiş') && str_contains($j2['error'], 'elle kilitlenmiş'), json_encode([$j, $j2], JSON_UNESCAPED_UNICODE));

siparis_test_bitir();
