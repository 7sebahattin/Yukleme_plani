<?php
// =========================================================
// scripts/sebo_palet_yeni_e2e_smoke.php — Palet Fişleri'nde Ekle / Çoğalt → SEBO'da yeni fiş, uçtan uca (v706; config/sebo_palet_yeni.php)
//   GERÇEK palet_fisleri.php → kuyruk → GERÇEK ajan + SeboPaletYazici → sentetik Firebird → ayna → eşleştirici (çift kayıt açılmaz).
//   1 kapılar · 2 ekle · 3 çoğalt · 4 yazılmadan düzelt / sil · 5 yazılamadı · 6 kayıp sonuç · 7 yazıldıktan sonra düzelt / sil · 8 SEBO Gönderim ekranı.
//   pdo_firebird / isql-fb yoksa ATLANIR (çıkış 0).
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_palet_e2e_kur.php';

$depoAd = (string)$tek('SELECT ad FROM depolar WHERE id = ?', [$DEPO]);
$ekle = static fn(array $yeni = [], array $ek = []): array => pdz_post($yeni + ['pf_action' => 'create', 'tarih' => '2026-12-20', 'parti_no' => 'YENİ-1', 'firma' => $MUSAD, 'urun' => $kartAd($URUN), 'urun_stok_id' => $URUN,
    'palet_stok_id' => $PALET, 'kasa_stok_id' => $KASA, 'mustahsil_id' => $URT, 'kasa_adeti' => 60, 'brut_kg' => 900, 'dara_kg' => 10, 'aciklama1' => '375-430', 'aciklama2' => 'NOT'], $ek + ['aktif_depo' => $depoAd]);
$form2 = static function (int $id, array $yeni = []) use ($sql): array {
    $p = $sql('SELECT p.*, r.firma, r.parti_no, r.urun, r.tarih FROM loading_pallets p JOIN loading_records r ON r.id = p.loading_record_id WHERE p.id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
    return $yeni + ['pf_action' => 'save', 'id' => $id, 'tam' => 1, 'tarih' => $p['tarih'], 'parti_no' => $p['parti_no'], 'firma' => $p['firma'], 'urun' => $p['urun'], 'palet_stok_id' => (int)$p['palet_stok_id'],
        'kasa_stok_id' => (int)$p['kasa_stok_id'], 'mustahsil_id' => (int)$p['mustahsil_id'], 'mustahsil_duzenle' => 1, 'kasa_adeti' => $p['kasa_adeti'], 'brut_kg' => $p['brut_kg'], 'dara_kg' => $p['dara_kg'],
        'aciklama1' => $p['aciklama1'], 'aciklama2' => $p['aciklama2']];
};
$say = static fn(string $t): int => (int)$tek("SELECT COUNT(*) FROM $t");
$fbSay = static fn(): int => (int)$fb('SELECT COUNT(*) AS N FROM IHRACATPALET')[0]['N'];
$kuyruk = static fn(): int => (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = 'palet_fisi' AND durum = 'kuyrukta'");
$ridOf = static fn(int $id): int => (int)$tek('SELECT loading_record_id FROM loading_pallets WHERE id = ?', [$id]);
$goster = static fn($x): string => (string)json_encode($x, JSON_UNESCAPED_UNICODE);

echo "=== 1. Kapılar ===\n";
$j = $ekle();
ok('anahtar KAPALI: fiş yalnız bizde, elle girilen dara aynen, iş açılmaz', ($j['ok'] ?? false) && $kuyruk() === 0 && $say('sebo_palet_yeni') === 0 && (float)$j['row']['dara_kg'] === 10.0, $goster($j));
$yalniz = (int)($j['id'] ?? 0);
ok('gönderim kapalıyken yalnız kendiliğinden gönderim açılamaz', str_contains($hata(static fn() => sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'palet_oto' => '1'], 1)), 'önce'));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'acik' => '1'], 1);
$ekle(['parti_no' => 'YALNIZ-2']);
ok('gönderim açık ama «kendiliğinden» kapalı: eski davranış', $kuyruk() === 0);
sebo_gonderim_ayar_kaydet($db, ['palet_oto' => '1', 'duzeltme_acik' => '1'], 1);
$n = $say('loading_records');
$j = $ekle();
ok('SEBO kullanıcısı eşlenmemişse kayıt AÇILMAZ', !$j['ok'] && str_contains($j['error'], 'SEBO karşılığı yok') && $say('loading_records') === $n && $say('sebo_gonderim_fisleri') === 0, $goster($j));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$rol = ['muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.edit', 'muhasebe.palet_fisleri.delete', 'muhasebe.palet_fisleri.create'];
$j = $ekle([], ['admin' => false, 'perms' => $rol]);
ok('gönderme izni olmayan rol yeni fiş açamaz', !$j['ok'] && str_contains($j['error'], 'yetkiniz yok') && $say('loading_records') === $n, $goster($j));
$j = $ekle(['mustahsil_id' => 0]);
ok('müstahsil boşsa anlaşılır mesaj, kayıt açılmaz', !$j['ok'] && str_contains($j['error'], 'Müstahsil') && $say('loading_records') === $n, $goster($j));
$j = $ekle(['kasa_adeti' => 0]);
ok('kasa adedi sıfırsa kayıt açılmaz', !$j['ok'] && $say('loading_records') === $n, $goster($j));

echo "\n=== 2. Ekle ===\n";
$j = $ekle(['parti_no' => 'YENİ-ŞĞ'], ['admin' => false, 'perms' => [...$rol, 'ui.sebo.gonder']]);
$id = (int)($j['id'] ?? 0); $rid = $ridOf($id);
ok('izinli rol açar: tek iş, dara SEBO kuralıyla (60 × 1,8 + 25 = 133), «yazılıyor»', ($j['ok'] ?? false) && $kuyruk() === 1 && (float)$j['row']['dara_kg'] === 133.0 && (float)$j['row']['net_kg'] === 767.0
    && str_contains($j['row']['islem'], "SEBO'ya yazılıyor") && $j['row']['belge_no'] === '', $goster($j));
$f0 = $fbSay(); $n = $say('loading_records');
$t = $ajan->tur();
$ref = (int)$tek('SELECT sebo_ref FROM sebo_palet_bag WHERE loading_record_id = ?', [$rid]);
$f = $ref ? $fis($ref) : []; $d = $ref ? $det($ref) : [];
ok('SEBO\'da tek fiş: başlık + satır doğru, numara SEBO sayacından, sayaç ilerledi', $fbSay() === $f0 + 1 && (int)$f['BELGE_NO'] === 1105 && $f['PARTI_NO'] === 'YENİ-ŞĞ' && $f['TARIH'] === '2026-12-20' && (int)$f['CARI_REF'] === 11 && (int)$f['PALET_REF'] === 31
    && (float)$f['PLT_DARA'] === 25.0 && $f['ACIKLAMA'] === '375-430' && $f['ACIKLAMA2'] === 'NOT' && (int)$f['SUBE_REF'] === 51 && $f['USER_NAME'] === 'SEBOKUL1' && $f['USER_ACT'] === 'Eklendi' && count($d) === 1 && (int)$d[0]['CARI_REF'] === 12
    && (int)$d[0]['STOK_REF'] === 21 && (int)$d[0]['AMBALAJ_REF'] === 41 && (float)$d[0]['AMB_DARA'] === 1.8 && (int)$d[0]['ADET'] === 60 && (float)$d[0]['DARALI'] === 900.0 && (float)$d[0]['DARA'] === 133.0 && (float)$d[0]['SAFI'] === 767.0
    && $fb('SELECT DEGER FROM PARAMS WHERE REF = 1')[0]['DEGER'] === '1106', $goster([$t['ozet'], $f, $d, array_slice($loglar, -3)]));
$ajan->tur();
ok('SEBO\'dan geri okununca İKİNCİ kayıt açılmaz; aynı satır bağlandı', $say('loading_records') === $n && $bag($ref) === 'eslesti' && $pid((int)$d[0]['REF']) === $id && (int)$tek('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?', [$rid]) === 1);
$g = pdz_istek(['get' => ['baslangic' => '2026-12-01'], 'aktif_depo' => $depoAd])['govde'];
ok('listede SEBO belge no ve REF görünür, «yazılıyor» kalktı', str_contains($g, 'data-value="1105"') && str_contains($g, 'data-value="' . $ref . '"') && !str_contains($g, "SEBO&#039;ya yazılıyor"));

echo "\n=== 3. Çoğalt ===\n";
$j = pdz_post(['pf_action' => 'duplicate', 'id' => $id]);
$kid2 = (int)($j['id'] ?? 0);
ok('kopya hemen açılır ama değiştirilmemiş hâliyle kuyruğa GİRMEZ', ($j['ok'] ?? false) && $kuyruk() === 0 && $kid2 !== $id && $j['row']['sebo_taslak'] === 1 && str_contains($j['row']['islem'], "SEBO'ya gönderilmedi"), $goster($j));
ok('yenilenen listede de taslak işareti durur', str_contains(pdz_istek(['get' => ['baslangic' => '2026-12-01'], 'aktif_depo' => $depoAd])['govde'], 'data-sebo-taslak="1"'));
$sql('UPDATE sebo_gonderim_fisleri SET created_by = 2 WHERE id = (SELECT gonderim_id FROM sebo_palet_yeni WHERE loading_record_id = ?)', [$ridOf($kid2)]);
$j = pdz_post(['pf_action' => 'sebo_gonder', 'id' => $kid2]);
ok('başka kullanıcının düzelttiği kopya bu ekrandan gönderilmez', ($j['ok'] ?? false) && $j['row']['sebo_taslak'] === 0 && $kuyruk() === 0, $goster($j));
$sql('UPDATE sebo_gonderim_fisleri SET created_by = 1 WHERE created_by = 2');
$j = pdz_post(['pf_action' => 'sebo_gonder', 'id' => $kid2]);
ok('pencere değiştirilmeden kapatılınca kopya kuyruğa girer; ikinci istek iş çoğaltmaz', ($j['ok'] ?? false) && $j['row']['sebo_taslak'] === 0 && $kuyruk() === 1 && (pdz_post(['pf_action' => 'sebo_gonder', 'id' => $kid2])['ok'] ?? false) && $kuyruk() === 1, $goster($j));
$ajan->tur(); $ajan->tur();
$ref2 = (int)$tek('SELECT sebo_ref FROM sebo_palet_bag WHERE loading_record_id = ?', [$ridOf($kid2)]);
ok('SEBO\'da ayrı fiş, sıradaki numara; bizde çift yok', $ref2 > 0 && $ref2 !== $ref && (int)$fis($ref2)['BELGE_NO'] === 1106 && $say('loading_records') === $n + 1 && $bag($ref2) === 'eslesti');

echo "\n=== 4. Yazılmadan düzelt / sil ===\n";
$j = $ekle(['parti_no' => 'BEKLEYEN']); $b1 = (int)$j['id'];
$j = pdz_post($form2($b1, ['kasa_adeti' => 70, 'brut_kg' => 1000, 'parti_no' => 'BEKLEYEN-2']));
ok('beklerken düzeltme: tek iş, son hâl, dara yeniden', ($j['ok'] ?? false) && $kuyruk() === 1 && (float)$j['row']['dara_kg'] === 151.0, $goster($j));
$j = $ekle(['parti_no' => 'VAZGEÇ']); $b2 = (int)$j['id'];
$j = pdz_post(['pf_action' => 'delete', 'id' => $b2]);
ok('beklerken silme: iş, taslak ve kayıt kalkar', ($j['ok'] ?? false) && $kuyruk() === 1 && (int)$tek("SELECT COUNT(*) FROM sebo_gonderim_fisleri WHERE parti_no = 'VAZGEÇ'") === 0 && $say('sebo_palet_yeni') === 3, $goster($j));
$f0 = $fbSay(); $ajan->tur(); $ajan->tur();
$rb = (int)$tek('SELECT sebo_ref FROM sebo_palet_bag WHERE loading_record_id = ?', [$ridOf($b1)]);
ok('SEBO\'ya yalnız düzeltilmiş hâl gitti', $fbSay() === $f0 + 1 && $fis($rb)['PARTI_NO'] === 'BEKLEYEN-2' && (int)$det($rb)[0]['ADET'] === 70 && $bag($rb) === 'eslesti');

echo "\n=== 5. Yazılamadı ===\n";
$j = $ekle(['parti_no' => 'SAYAÇSIZ']); $h1 = (int)$j['id'];
$fb("UPDATE PARAMS SET DEGER = 'X' WHERE REF = 1");
$f0 = $fbSay(); $ajan->tur();
$g = pdz_istek(['get' => ['baslangic' => '2026-12-01'], 'aktif_depo' => $depoAd])['govde'];
$dr = sebo_py_durumlar($db, [$ridOf($h1)])[$ridOf($h1)];
ok('SEBO\'ya yazılmadı, bağ kalmadı, kayıt bizde duruyor ve kullanıcı uyarılır', $fbSay() === $f0 && (int)$tek('SELECT COUNT(*) FROM sebo_palet_bag WHERE loading_record_id = ?', [$ridOf($h1)]) === 0 && str_contains($g, 'data-id="' . $h1 . '"')
    && $dr['ek'] === "SEBO'ya yazılamadı" && str_contains($g, 'SAYAÇSIZ partili yeni palet fişiniz'), $goster([$dr, array_slice($loglar, -2)]));
$fb("UPDATE PARAMS SET DEGER = '1200' WHERE REF = 1");
$j = pdz_post($form2($h1));
$ajan->tur(); $ajan->tur();
$rh = (int)$tek('SELECT sebo_ref FROM sebo_palet_bag WHERE loading_record_id = ?', [$ridOf($h1)]);
ok('Düzelt\'ten kaydedince yeniden gönderildi; uyarı kalktı', ($j['ok'] ?? false) && $rh > 0 && (int)$fis($rh)['BELGE_NO'] === 1200 && sebo_py_hatalar($db, 1) === [], $goster($j));

echo "\n=== 6. Kayıp sonuç ===\n";
$n = $say('loading_records') + 1; $f0 = $fbSay();
$j = $ekle(['parti_no' => 'KAYIP']); $k1 = (int)$j['id'];
$kayipSonuc = true; $ajan->tur(); $kayipSonuc = false;
$rk = (int)$tek('SELECT sebo_ref FROM sebo_palet_bag WHERE loading_record_id = ?', [$ridOf($k1)]);
ok('sonuç kayıpken bağ «gönderimde»; aynadan okunan fiş ikinci kayıt açmaz', $fbSay() === $f0 + 1 && $bag($rk) === 'gonderimde' && $say('loading_records') === $n);
$j = pdz_post($form2($k1, ['aciklama2' => 'ARADA']));
ok('sonuç belirsizken düzeltilemez, silinemez', !$j['ok'] && !(pdz_post(['pf_action' => 'delete', 'id' => $k1])['ok'] ?? true), $goster($j));
$sql("UPDATE sebo_sync_jobs SET kilit_zamani = '2026-01-01 00:00:00' WHERE durum = 'calisiyor'");
$ajan->tur(); $ajan->tur();
ok('kontrol: SEBO\'da bulundu, yeniden YAZILMADI, kayıt bağlandı', $fbSay() === $f0 + 1 && $bag($rk) === 'eslesti' && $say('loading_records') === $n && $tek('SELECT f.durum FROM sebo_gonderim_fisleri f JOIN sebo_palet_yeni y ON y.gonderim_id = f.id WHERE y.loading_record_id = ?', [$ridOf($k1)]) === SeboKayitDurumu::ESITLENDI);

echo "\n=== 7. Yazıldıktan sonra ===\n";
$j = pdz_post($form2($id, ['aciklama2' => 'SONRA']));
$ajan->tur(); $ajan->tur();
ok('yazılmış yeni fişin düzeltmesi SEBO\'daki aynı fişe gider', ($j['ok'] ?? false) && $fis($ref)['ACIKLAMA2'] === 'SONRA' && $fis($ref)['USER_ACT'] === 'Degişti' && $fbSay() === $f0 + 1, $goster($j));
$j = pdz_post(['pf_action' => 'delete', 'id' => $kid2]);
$ajan->tur(); $ajan->tur();
ok('silinince SEBO\'da İptal, bizden kalkar', ($j['sebo_iptal'] ?? false) && $fis($ref2)['USER_ACT'] === 'İptal' && (int)$tek('SELECT COUNT(*) FROM loading_pallets WHERE id = ?', [$kid2]) === 0, $goster($j));
$j = pdz_post($form2($yalniz, ['aciklama2' => 'ESKİ']));
ok('anahtar açılmadan önce açılmış yerel fiş kendiliğinden SEBO\'ya gitmez', ($j['ok'] ?? false) && $kuyruk() === 0);
$j = pdz_post(['pf_action' => 'duplicate', 'id' => $id]); $k3 = (int)($j['id'] ?? 0);
$j = pdz_post($form2($k3, ['parti_no' => 'KOPYA-DÜZELT']));
ok('kopya pencerede değiştirilip kaydedilince yalnız son hâli kuyrukta', ($j['ok'] ?? false) && $kuyruk() === 1 && $tek("SELECT parti_no FROM sebo_gonderim_fisleri WHERE durum = 'gonderim_bekliyor'") === 'KOPYA-DÜZELT', $goster($j));
$ajan->tur(); $ajan->tur();

echo "\n=== 7b. Sınır, başka ekranlar, durdurma ===\n";
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '1'], 1);
$n = $say('loading_records');
$j = $ekle(['parti_no' => 'SINIR']); $s1 = (int)($j['id'] ?? 0);
ok('günlük sınır dolunca palet girişi DURMAZ: fiş bizde, gönderilmedi, neden söylenir', ($j['ok'] ?? false) && $say('loading_records') === $n + 1 && $kuyruk() === 0 && str_contains($j['row']['islem'], "SEBO'ya gönderilmedi")
    && str_contains(implode(' ', sebo_py_hatalar($db, 1)), 'sınırı doldu'), $goster([$j, sebo_py_hatalar($db, 1)]));
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '0'], 1);
$j = pdz_post($form2($s1));
ok('sınır kalkınca Düzelt gönderir; beklerken başka ekrandan değiştirilemez, araç yüklemesine seçilemez', ($j['ok'] ?? false) && $kuyruk() === 1 && sebo_py_engel($db, $ridOf($s1)) !== null && sebo_py_engel($db, $rid) === null
    && in_array($ridOf($s1), sebo_py_bekleyen_kayitlar($db), true) && !in_array($rid, sebo_py_bekleyen_kayitlar($db), true), $goster($j));
$f0 = $fbSay();
$sql('DELETE FROM loading_records WHERE id = ?', [$ridOf($s1)]);
$ajan->tur();
ok('kaydı bizde silinmiş fiş SEBO\'ya yazılmaz', $fbSay() === $f0, $goster(array_slice($loglar, -2)));
$j = $ekle(['parti_no' => 'KAPANDI']);
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '0'], 1);
ok('üst anahtar kapatılınca kendiliğinden gönderim de kapanır (yönetici engellenmez)', sebo_gonderim_ayar($db)['palet_oto'] === '0' && sebo_gonderim_ayar($db)['duzeltme_acik'] === '0');
sebo_gonderim_ayar_kaydet($db, ['duzeltme_acik' => '1'], 1);
$j = pdz_post($form2((int)$j['id'], ['aciklama2' => 'YALNIZ']));
ok('kendiliğinden gönderim kapatılınca düzeltilen bekleyen fiş yalnız bizde kalır', ($j['ok'] ?? false) && $kuyruk() === 0 && !str_contains($j['row']['islem'], 'SEBO'), $goster($j));

echo "\n=== 8. Statik ===\n";
$rd = (string)file_get_contents($ROOT . '/record_delete.php');
ok('Kayıt Sil kuyruktaki işi silmeden ÖNCE kaldırır; Kayıt Düzenle bekleyen fişi açmaz', strpos($rd, 'sebo_py_vazgec(db()') !== false && strpos($rd, 'sebo_py_vazgec(db()') < strpos($rd, 'DELETE FROM loading_records') && str_contains((string)file_get_contents($ROOT . '/record_edit.php'), 'sebo_py_engel(db(), $id)'));
$k = (string)file_get_contents($ROOT . '/sebo_gonderim_kaydet.php');
ok('SEBO Gönderim ekranı bu fişleri düzenleyemez / silemez', substr_count($k, 'sebo_py_kayit($pdo, $id) !== null') === 2);
ok('anahtar varsayılan kapalı; tablo yalnız ekleyici', sebo_gonderim_ayar_varsayilan()['palet_oto'] === '0' && !preg_match('/\b(ALTER|DROP|FOREIGN)\b/', implode('', sebo_py_tablolar())));
siparis_test_bitir();
