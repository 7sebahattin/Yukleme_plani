<?php
// =========================================================
// scripts/sebo_yukleme_yeni_e2e_smoke.php — Yükleme Planları'nda açılan araç yükleme fişi → SEBO, uçtan uca (v708; config/sebo_yukleme_yeni.php)
//   GERÇEK record_create / record_edit / record_delete → kuyruk → GERÇEK ajan + SeboYuklemeYazici → sentetik Firebird → ayna → devir (tek satır).
//   1 kapılar · 2 aç · 3 devir · 4 yazılmadan düzenle / sil · 5 yazılamadı · 6 sınır · 7 statik. pdo_firebird / isql-fb yoksa ATLANIR (çıkış 0).
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_yukleme_e2e_kur.php';

echo "=== 1. Kapılar ===\n";
ok('kurulum: ayna 6 palet fişi, sentetik SEBO hatasız', trim($cikti) === '' && $say('sebo_palet_bag') === 6 && sebo_yn_hazir($db), $goster([$cikti, $say('sebo_palet_bag'), array_slice($loglar, -3)]));
ok('anahtar varsayılan kapalı; tek başına açılamaz', sebo_gonderim_ayar_varsayilan()['yukleme_oto'] === '0' && str_contains($hata(static fn() => sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'yukleme_oto' => '1'], 1)), 'önce'));
$n = $say('loading_records');
$g = $ac([101]);
$y0 = $sonYuk();
ok('kapalıyken fiş yalnız bizde açılır, iş yok', $say('loading_records') === $n + 1 && $kuyruk() === 0 && $say('sebo_yukleme_yeni') === 0, $metin($g));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'yukleme_acik' => '1', 'duzeltme_acik' => '1', 'yukleme_oto' => '1'], 1);
$n = $say('loading_records');
$g = $ac([104, 105]);
ok('depo eşlemesi yoksa anlaşılır mesaj', $say('loading_records') === $n && str_contains((string)$g['govde'], 'Depo SEBO'), $metin($g));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('depo', '61', 61, '', 'SEBO 61')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('depo', '61', 'depolar', ?, 1)", [$DEPO]);
$g = $ac([104, 105]);
ok('SEBO kullanıcısı eşlenmemişse fiş AÇILMAZ, paletler serbest', $say('loading_records') === $n && $durum(104) !== 'yuklendi' && str_contains($metin($g) . $g['govde'], 'SEBO karşılığı yok') && $say('sebo_yukleme_gonderimleri') === 0, $goster([$say('loading_records') - $n, $durum(104), $say('sebo_yukleme_gonderimleri'), str_contains((string)$g['govde'], 'SEBO karşılığı yok'), preg_match_all('/flash flash-error[^>]*>(.*?)<\/div>/s', (string)$g['govde'], $m) ? $m[1] : null]));
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
$g = $ac([104, 105], [], ['admin' => false]);
ok('gönderme izni olmayan rol açamaz', $say('loading_records') === $n && str_contains((string)$g['govde'], 'gönderme yetkiniz yok'), $metin($g));
$g = $ac([104, 105], ['on_plaka' => '']);
ok('plaka boşsa anlaşılır mesaj', $say('loading_records') === $n && str_contains((string)$g['govde'], 'Plaka boş'), $metin($g));
$g = $ac([104, 105], ['firma' => 'EŞLENMEMİŞ FİRMA']);
ok('eşlenmemiş firma: fiş açılmaz', $say('loading_records') === $n && str_contains((string)$g['govde'], 'Firma SEBO'), $metin($g));
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_create.php', 'perms' => $perm]);
ok('form: Firma ve Nakliye Şirketi eşlenmiş cari kartlardan yazarak seçilir', preg_match('/<select name="firma" data-arama>.*?ÖRNEK İHRACAT LTD/s', $g['govde']) === 1 && preg_match('/<select name="nakliye_sirketi" data-arama>.*?ÖRNEK NAKLİYAT/s', $g['govde']) === 1, $metin($g));

echo "\n=== 2. Aç → SEBO ===\n";
$g = $ac([104, 105], [], ['admin' => false, 'perms' => [...$perm, 'ui.sebo.yukleme_gonder']]);
$y1 = $sonYuk();
ok('izinli rol açar: tek iş, paletler kilitli, rozet «yazılıyor»', $kuyruk() === 1 && $durum(104) === 'yuklendi' && (sebo_yn_rozetler($db, [$y1])[$y1][0] ?? '') === "SEBO'ya yazılıyor", $metin($g));
$t = $ajan->tur();
$yk = $fb('SELECT * FROM IHRACATYUKLEME');
$yd = $fb('SELECT * FROM IHRACATYUKLEMEDETAY ORDER BY SATIR_NO');
$b = $yk[0] ?? [];
ok('SEBO\'da tek yükleme: başlık, satırlar, numara sayaçtan, sayaç ilerledi', count($yk) === 1 && (int)$b['BELGE_NO'] === 700 && $b['PARTI_NO'] === 'YÜK-1' && (int)$b['CARI_REF'] === 11 && (int)$b['NAKLIYATCI_REF'] === 12 && $b['PLAKA'] === '34ABC123' && $b['DORSE'] === '34DRS12'
    && $b['SOFOR'] === 'ÖRNEK ŞOFÖR' && $b['ACIKLAMA'] === 'GÜMRÜK NOTU' && (int)$b['DEPO_REF'] === 61 && (int)$b['SUBE_REF'] === 51 && (int)$b['PALET'] === 2 && (int)$b['ADET'] === 120 && (int)$b['SAFI'] === 1534 && $b['USER_NAME'] === 'SEBOKUL1'
    && array_map(static fn(array $d): int => (int)$d['PALETFISI_REF'], $yd) === [104, 105] && (int)$fis(104)['YUKLEME_REF'] === (int)$b['REF'] && $fb('SELECT DEGER FROM PARAMS WHERE REF = 2')[0]['DEGER'] === '701', $goster([$t['ozet'], $yk, $yd, array_slice($loglar, -4)]));

echo "\n=== 3. Devir ===\n";
$ref = (int)($b['REF'] ?? 0);
if (syk_sebo_ref($db, $y1) === null) $ajan->tur();
ok('aynı kayıt SEBO yüklemesinin başlığı oldu; yerel bağ kalktı, kilitler SEBO kilidinde', syk_sebo_ref($db, $y1) === $ref && !yy_baslik_mi($db, $y1) && $say('yerel_yukleme_palet', 'yukleme_record_id = ?', [$y1]) === 0
    && $say('sebo_yukleme_kilit', 'yukleme_sebo_ref = ?', [$ref]) === 2 && $durum(104) === 'yuklendi' && count(syk_palet_kayitlari($db, $y1)) === 2, $goster([syk_sebo_ref($db, $y1), $ref, array_slice($loglar, -3)]));
$pl = sebo_ye_plan_anahtarlari($db, 50, 0, static fn(): array => ['', []], '2026-12-01');
ok('listede tek satır (SEBO), iki kez görünmez', in_array(['k' => 'S', 'id' => $ref], $pl['anahtarlar'], true) && !in_array(['k' => 'R', 'id' => $y1], $pl['anahtarlar'], true), $goster($pl));
$ajan->tur();
ok('telefon SEBO\'ya ayrıca yazıldı', $fb("SELECT SOFOR_TEL FROM IHRACATYUKLEME WHERE REF = $ref")[0]['SOFOR_TEL'] === '0500 000 00 00' && $say('sebo_duzeltmeler') === 1, $goster(array_slice($loglar, -4)));
$ajan->tur();
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => (string)$ref], 'perms' => $perm]);
ok('Kayıt Görünümü aynı kayıtla açılır; yerel alan (Alıcı) korunur, ikinci başlık açılmaz', $say('sebo_yukleme_kayit') === 1 && $tek('SELECT alici FROM loading_records WHERE id = ?', [$y1]) === 'ALICI A' && $tek('SELECT telefon FROM loading_records WHERE id = ?', [$y1]) === '0500 000 00 00', $metin($g));
$fb("UPDATE IHRACATYUKLEME SET USER_ACT = 'İptal' WHERE REF = $ref");
$ajan->tur(); $ajan->tur();
ok('SEBO\'da iptal edilince paletler yüklemeden ÖNCEKİ hâline döner', $durum(104) !== 'yuklendi' && $durum(105) !== 'yuklendi' && $say('sebo_yukleme_kilit') === 0, $goster([$durum(104), $durum(105), array_slice($loglar, -3)]));

echo "\n=== 4. Yazılmadan düzenle / sil ===\n";
$g = $ac([104, 105], ['parti_no' => 'YÜK-2', 'telefon' => '']);
$y2 = $sonYuk();
$duz = static fn(int $id, array $refler, array $ek = []): array => $istek('record_edit.php', $ek + ['id' => (string)$id, 'tarih' => '2026-12-22', 'firma' => 'ÖRNEK İHRACAT LTD', 'urun' => '', 'parti_no' => 'YÜK-2B', 'on_plaka' => '34 ABC 123', 'palet_fisleri' => $fisler(...$refler)], ['get' => ['id' => (string)$id]]);
$g = $duz($y2, [105, 106]);
ok('kuyruktayken düzenlenir: tek iş, çıkan palet serbest', $kuyruk() === 1 && $durum(104) !== 'yuklendi' && $durum(106) === 'yuklendi', $metin($g));
$ajan->tur(); $ajan->tur();
$yk = $fb("SELECT * FROM IHRACATYUKLEME WHERE PARTI_NO STARTING WITH 'YÜK-2'");
ok('SEBO\'ya yalnız son hâli yazılır', count($yk) === 1 && $yk[0]['PARTI_NO'] === 'YÜK-2B' && $yk[0]['TARIH'] === '2026-12-22' && (int)$fis(104)['YUKLEME_REF'] === 0 && (int)$fis(106)['YUKLEME_REF'] === (int)$yk[0]['REF'], $goster([$yk, array_slice($loglar, -3)]));
$g = $ac([104], ['parti_no' => 'YÜK-3', 'telefon' => '']);
$y3 = $sonYuk();
$g = $istek('record_delete.php', ['id' => (string)$y3]);
ok('silinince iş iptal, paletler serbest, SEBO\'ya yazılmaz', $say('loading_records', 'id = ?', [$y3]) === 0 && $kuyruk() === 0 && $durum(104) !== 'yuklendi' && $say('sebo_yukleme_yeni', 'loading_record_id = ?', [$y3]) === 0, $metin($g));

echo "\n=== 5. Yazılamadı ===\n";
$g = $ac([104], ['parti_no' => 'YÜK-4', 'telefon' => '']);
$y4 = $sonYuk();
$fb('UPDATE IHRACATPALETDETAY SET ADET = 61 WHERE BELGE_REF = 104');   // SEBO'da palet fişi o arada değişti
$ajan->tur();
$h = implode(' ', sebo_yn_hatalar($db, 1));
ok('fiş bizde kalır, neden söylenir, rozet «yazılamadı»', yy_baslik_mi($db, $y4) && str_contains($h, 'YÜK-4') && str_contains($h, 'değişmiş') && (sebo_yn_rozetler($db, [$y4])[$y4][0] ?? '') === "SEBO'ya yazılamadı"
    && $tek('SELECT sebo_ref FROM yerel_yukleme_kayit WHERE loading_record_id = ?', [$y4]) === null && $fb("SELECT COUNT(*) AS N FROM IHRACATYUKLEME WHERE PARTI_NO = 'YÜK-4'")[0]['N'] == 0, $goster([$h, array_slice($loglar, -3)]));
$fb('UPDATE IHRACATPALETDETAY SET ADET = 60 WHERE BELGE_REF = 104');
$g = $duz($y4, [104], ['parti_no' => 'YÜK-4']);
$kayipSonuc = true; $ajan->tur(); $kayipSonuc = false;
ok('sonuç yanıtı kaybolsa da yükleme SEBO aynasından gelince devredilir', syk_sebo_ref($db, $y4) !== null, $goster([sebo_yn_engel($db, $y4), $metin($g)]));
$ajan->tur(); $ajan->tur(); $ajan->tur();
ok('yeniden gönderildi, kayıp yanıt çift yükleme açmaz, devredildi', $fb("SELECT COUNT(*) AS N FROM IHRACATYUKLEME WHERE PARTI_NO = 'YÜK-4'")[0]['N'] == 1 && syk_sebo_ref($db, $y4) !== null && sebo_yn_hatalar($db, 1) === [], $goster([sebo_yn_fis($db, $y4)['durum'] ?? null, array_slice($loglar, -5)]));

$g = $ac([103], ['parti_no' => 'YÜK-6', 'telefon' => '']);
$y6 = $sonYuk();
$db->exec("CREATE TRIGGER t_devir_engel BEFORE INSERT ON sebo_yukleme_kayit BEGIN SELECT RAISE(ABORT, 'deneme'); END");
$ajan->tur(); $ajan->tur();
ok('devir hatası köprüyü ve kilit eşitlemeyi durdurmaz; fiş beklerken düzenlenemez', yy_baslik_mi($db, $y6) && sebo_yn_engel($db, $y6) !== null && $durum(103) === 'yuklendi', $goster(array_slice($loglar, -4)));
$fb("UPDATE IHRACATYUKLEME SET USER_ACT = 'İptal' WHERE PARTI_NO = 'YÜK-6'");
$db->exec('DROP TRIGGER t_devir_engel');
$ajan->tur(); $ajan->tur();
ok('devredilmeden SEBO\'da iptal edilen yükleme bizde kilitli kalmaz', !yy_baslik_mi($db, $y6) && $durum(103) !== 'yuklendi', $goster([$durum(103), array_slice($loglar, -4)]));

echo "\n=== 5a. Palet fişsiz paletli yükleme (v762) ===\n";
$depoAd = (string)$tek('SELECT ad FROM depolar WHERE id = ?', [$DEPO]);
$fzp = ['palet_no' => 'FZ-1', 'kasa_adeti' => '40', 'brut_kg' => '600', 'kasa_cinsi_id' => (string)-$KASA, 'palet_tipi_id' => (string)-$PALET, 'urun_cinsi' => $kartAd($URUN), 'depo' => $depoAd];
$n = $say('loading_records');
$g = $ac([], ['parti_no' => 'YÜK-FZ', 'telefon' => '', 'pallets' => [['brut_kg' => '600,5'] + $fzp]]);
ok('ondalık brüt SEBO satırına yazılamaz: fiş açılmaz, nedeni söylenir', $say('loading_records') === $n && str_contains((string)$g['govde'], 'tam sayı olmalı'), $metin($g));
$g = $ac([], ['parti_no' => 'YÜK-FZ', 'telefon' => '', 'pallets' => [$fzp, ['palet_no' => 'FZ-2', 'kasa_adeti' => '10', 'brut_kg' => '200'] + $fzp]]);
$yf = $sonYuk();
$dy = array_map('floatval', $sql('SELECT dara_kg FROM loading_pallets WHERE loading_record_id = ? ORDER BY id', [$yf])->fetchAll(PDO::FETCH_COLUMN));
ok('yalnız fişsiz paletlerle açılır ve kuyruğa girer', $say('loading_records') === $n + 1 && $kuyruk() === 1, $metin($g));
$ajan->tur(); $ajan->tur(); $ajan->tur();
$yk = $fb("SELECT * FROM IHRACATYUKLEME WHERE PARTI_NO = 'YÜK-FZ'");
$yd = $yk ? $fb('SELECT * FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = ' . (int)$yk[0]['REF'] . ' ORDER BY SATIR_NO') : [];
ok('SEBO: iki satır PALETFISI_REF 0, dara bizdeki, toplam doğru; devredildi', count($yd) === 2 && (int)$yd[0]['PALETFISI_REF'] === 0 && (int)$yd[0]['ADET'] === 40 && (int)$yd[0]['DARALI'] === 600 && (int)$yd[0]['DARA'] === (int)round($dy[0]) && (int)$yk[0]['PALET'] === 2 && (int)$yk[0]['DARALI'] === 800
    && (int)$yk[0]['SAFI'] === 800 - (int)round($dy[0]) - (int)round($dy[1]) && syk_sebo_ref($db, $yf) === (int)$yk[0]['REF'], $goster([$yk, $yd, $dy, array_slice($loglar, -4)]));
$fzId = array_map('intval', $sql('SELECT id FROM loading_pallets WHERE loading_record_id = ? ORDER BY id', [$yf])->fetchAll(PDO::FETCH_COLUMN));
$fzS = syk_baslik_paletleri($db, $yf);
ok('devirden sonra fişsiz satır kendi paletimizle eşlenir: malzemesi görünür, seçilebilir (v763)', array_map('intval', array_column($fzS, 'id')) === $fzId && array_sum(array_column($fzS, 'kayitsiz')) === 0 && syk_malzeme_kayitlari($db, $yf) === [$yf], $goster($fzS));
$sql('UPDATE sebo_yukleme_detaylari SET darali = 601 WHERE belge_ref = ? AND adet = 40', [syk_sebo_ref($db, $yf)]);
ok('SEBO\'da değişen satır eşlenmez, malzeme yine silinebilir kapsamda', (int)array_sum(array_column(syk_baslik_paletleri($db, $yf), 'kayitsiz')) === 1 && syk_malzeme_kayitlari($db, $yf) === [$yf]);
$sql('UPDATE sebo_yukleme_detaylari SET darali = 600 WHERE belge_ref = ? AND adet = 40', [syk_sebo_ref($db, $yf)]);
ok('devirden sonra paletler iki kez sayılmaz', count(syk_baslik_paletleri($db, $yf)) === 2, $goster(syk_baslik_paletleri($db, $yf)));
$g = $ac([103], ['parti_no' => 'YÜK-FM', 'telefon' => '', 'pallets' => [$fzp]]);
$ajan->tur(); $ajan->tur();
$yk = $fb("SELECT * FROM IHRACATYUKLEME WHERE PARTI_NO = 'YÜK-FM'");
ok('fişli + fişsiz karışık yükleme: fiş işaretli, tekrar okuma tutar', count($yk) === 1 && (int)$yk[0]['PALET'] === 2 && (int)$fis(103)['YUKLEME_REF'] === (int)$yk[0]['REF'] && sebo_yn_hatalar($db, 1) === [], $goster([$yk, $metin($g), array_slice($loglar, -4)]));

$fb("UPDATE IHRACATYUKLEME SET USER_ACT = 'İptal' WHERE PARTI_NO = 'YÜK-FM'");   // 103 sonraki adımlar için serbest
$ajan->tur(); $ajan->tur();

echo "\n=== 5b. SEBO görünümü olmayan kullanıcı ===\n";
$rol = ['admin' => false, 'perms' => [...$perm, 'ui.sebo.yukleme_gonder', 'records.loading.read', 'records.loading.edit', 'records.loading.delete', 'records.delete']];
$sebo2 = (int)syk_sebo_ref($db, $y2);
$bak = static fn(string $dosya, array $get): array => cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => $dosya, 'get' => $get] + $rol);
$g = $bak('record_view.php', ['sebo' => (string)$sebo2]);
ok('kendi yüklemesi SEBO\'ya yazılınca da açılır', $sebo2 > 0 && (string)$g['hata'] === '' && str_contains((string)$g['govde'], 'YÜK-2B'), $metin($g));
$db->exec("INSERT INTO sebo_yukleme_kayit (sebo_ref, loading_record_id, olusturma) VALUES (555001, 555001, '2026-12-01')");
$g = $bak('record_view.php', ['sebo' => '555001']);
ok('SEBO\'da açılmış yükleme ona kapalı kalır', str_contains($g['hata'] . $g['govde'], 'görme yetkiniz yok'), $metin($g));
$db->exec('DELETE FROM sebo_yukleme_kayit WHERE sebo_ref = 555001');
$g = $bak('records.php', ['baslangic' => '2026-12-01']);
ok('listesinde görünür, SEBO sütunu yazıldığını söyler', str_contains((string)$g['govde'], 'YÜK-2B') && str_contains((string)$g['govde'], "SEBO&#039;da · "), $metin($g));
$g = $duz($y2, [105, 106], ['yerel_form' => '1', 'alici' => 'KAYBOLMASIN']);
ok('yükleme form açıkken SEBO\'ya yazıldıysa kaydetme sessizce kaybolmaz', str_contains($metin($g), 'Siz düzenlerken'), $metin($g));
$n = $say('loading_records');
$g = $ac([103], ['parti_no' => 'YÜK-7', 'tarih' => '2026-09-01']);
ok('eşleme başlangıcından önceki tarih reddedilir', $say('loading_records') === $n && str_contains((string)$g['govde'], 'başlangıcından'), $metin($g));
$g = $ac([103], ['parti_no' => 'YÜK-7', 'telefon' => '']);
$y7 = $sonYuk();
$g = $bak('record_view.php', ['id' => (string)$y7]);
ok('yazılmamış yüklemede Sil düğmesi var', str_contains((string)$g['govde'], 'record_delete.php?id=' . $y7), $metin($g));
$g = $istek('record_delete.php', ['id' => (string)$y7]);
ok('silinir, palet serbest', $say('loading_records', 'id = ?', [$y7]) === 0 && $durum(103) !== 'yuklendi' && $kuyruk() === 0, $metin($g));

echo "\n=== 6. Sınır ve kapatma ===\n";
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '1'], 1);
$g = $ac([103], ['parti_no' => 'YÜK-5', 'telefon' => '']);
$y5 = $sonYuk();
ok('günlük sınır dolunca fiş bizde açılır, gönderilmez', yy_baslik_mi($db, $y5) && $kuyruk() === 0 && str_contains(implode(' ', sebo_yn_hatalar($db, 1)), 'sınırı doldu'), $metin($g));
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '0', 'yukleme_acik' => '0'], 1);
ok('araç yükleme gönderimi kapanınca kendiliğinden gönderim de kapanır', sebo_gonderim_ayar($db)['yukleme_oto'] === '0');
$g = $duz($y5, [103], ['parti_no' => 'YÜK-5']);
ok('kapalıyken kaydetmek bekleyen taslağı kaldırır, fiş bizde kalır', yy_baslik_mi($db, $y5) && sebo_yn_fis($db, $y5) === null && $say('sebo_yukleme_yeni', 'loading_record_id = ?', [$y5]) === 0, $metin($g));

echo "\n=== 7. Statik ===\n";
$k = (string)file_get_contents($ROOT . '/sebo_gonderim_kaydet.php');
ok('SEBO Gönderim ekranı bu yüklemeleri düzenleyemez / silemez', substr_count($k, 'sebo_yn_kayit($pdo, $id) !== null') === 2);
ok('tablo yalnız ekleyici', !preg_match('/\b(ALTER|DROP|FOREIGN)\b/', implode('', sebo_yn_tablolar())));
siparis_test_bitir();
