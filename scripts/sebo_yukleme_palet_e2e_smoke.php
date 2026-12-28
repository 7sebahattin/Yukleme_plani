<?php
// =========================================================
// scripts/sebo_yukleme_palet_e2e_smoke.php — SEBO araç yüklemesine palet ekle / çıkar / iptal, uçtan uca (v709; config/sebo_yukleme_palet.php)
//   GERÇEK sebo_yukleme_palet.php → kuyruk → GERÇEK ajan + SeboYuklemePaletYazici → sentetik Firebird → ayna.
//   1 kapılar · 2 ekle + çıkar · 3 SEBO bu arada değişmiş · 4 geri al, faturalı · 5 iptal · 6 yük doğrulaması. pdo_firebird / isql-fb yoksa ATLANIR.
// =========================================================
declare(strict_types=1);
require __DIR__ . '/_sebo_yukleme_e2e_kur.php';
require_once $ROOT . '/config/sebo_yukleme_palet.php';

$yukle = static function (int $ref, int $bn, array $paletler, string $ftr = 'NULL') use ($fb): void {
    foreach ($paletler as $i => $p) $fb("INSERT INTO IHRACATYUKLEMEDETAY (REF, BELGE_REF, SATIR_NO, STOK_REF, AMBALAJ_REF, PALET_REF, PALETFISI_REF, ADET, DARALI, DARA, PLT_DARA, AMB_DARA, SAFI) VALUES (0, $ref, " . ($i * 2 + 1) . ", 21, 41, 31, $p, 60, 900, 133, 25, 1.8, 767)");
    $n = count($paletler);
    $fb("INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET, ADET, DARALI, DARA, SAFI, PLAKA, DEPO_REF, SUBE_REF, FTR_REF, USER_NAME, USER_ACT, USER_TIME) VALUES ($ref, '2026-12-20', $bn, 'YP-$bn', 11, $n, " . (60 * $n) . ', ' . (900 * $n) . ', ' . (133 * $n) . ', ' . (767 * $n) . ", '34ABC123', 61, 51, $ftr, 'SEBOKUL2', 'Eklendi', '2026-12-20 10:00:00')");
};
$fb("INSERT INTO IHRACATYUKLEME (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PLAKA, DEPO_REF, SUBE_REF, USER_NAME, USER_ACT) SELECT 0, '2026-12-01', 1, 'X', 11, 'X', 61, 51, 'X', 'Eklendi' FROM IHRACATYUKLEME WHERE 1 = 0");
$yukle(801, 601, [101, 104]);
$yukle(802, 602, [105], '55');
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('depo', '61', 61, '', 'SEBO 61')");
$ajan->tur(); $ajan->tur();
$rol = [...$perm, 'muhasebe.sebo_yukleme_fisleri.read'];
$sayfa = static fn(int $ref, array $ek = []): array => cari_t_istek($ek + ['on_yukle' => ['role_data_scope.php'], 'dosya' => 'sebo_yukleme_palet.php', 'get' => ['ref' => (string)$ref], 'perms' => $rol]);
$gonder = static fn(int $ref, string $islem, array $p = [], array $ek = []): array => $istek('sebo_yukleme_palet.php', $p + ['ref' => (string)$ref, 'islem' => $islem], $ek);
$yk = static fn(int $ref): array => $fb("SELECT * FROM IHRACATYUKLEME WHERE REF = $ref")[0] ?? [];
$yd = static fn(int $ref): array => array_map(static fn(array $d): int => (int)$d['PALETFISI_REF'], $fb("SELECT PALETFISI_REF FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = $ref ORDER BY SATIR_NO"));
$is = static fn(string $d = 'kuyrukta'): int => $say('sebo_sync_jobs', "modul = 'yukleme_palet' AND durum = ?", [$d]);
$ayna = static fn(int $ref): array => array_map('intval', $sql('SELECT paletfisi_ref FROM sebo_yukleme_detaylari WHERE belge_ref = ? ORDER BY satir_no', [$ref])->fetchAll(PDO::FETCH_COLUMN));

echo "=== 1. Kapılar ===\n";
ok('kurulum: iki yükleme aynada', $ayna(801) === [101, 104] && $ayna(802) === [105], $goster([$ayna(801), $ayna(802), array_slice($loglar, -4)]));
$oge = role_content_flat()['ui.sebo.yukleme_palet'] ?? null;
ok('içerik izni katalogda, varsayılan kapalı, eski rollere açılmaz', $oge !== null && (int)$oge['since'] === 0 && !in_array('ui.sebo.yukleme_palet', role_content_expand($rol, 0), true));
$g = $sayfa(801);
ok('anahtar kapalıyken: açıklama var, seçim ve kaydet yok', $g['kod'] === 200 && str_contains($g['govde'], 'yazma kapalı') && !str_contains($g['govde'], 'name="cikan[]"') && !str_contains($g['govde'], 'value="degistir"'), $metin($g));
$g = $gonder(801, 'degistir', ['cikan' => ['101']]);
ok('anahtar kapalıyken POST iş açmaz', $is() === 0 && str_contains($metin($g), 'yazma kapalı'), $metin($g));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'yukleme_acik' => '1', 'duzeltme_acik' => '1'], 1);
$g = $gonder(801, 'degistir', ['cikan' => ['101']]);
ok('SEBO kullanıcısı eşlenmemişse iş açılmaz', $is() === 0 && str_contains($metin($g), 'SEBO karşılığı yok'), $metin($g));
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
ok('izinsiz rol: ekran kapalı, POST iş açmaz', str_contains($sayfa(801, ['admin' => false])['hata'], 'forbidden') && str_contains($gonder(801, 'degistir', ['cikan' => ['101']], ['admin' => false, 'perms' => $rol])['hata'], 'forbidden') && $is() === 0);
$g = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '801'], 'perms' => $rol, 'admin' => false]);
$g2 = cari_t_istek(['on_yukle' => ['role_data_scope.php'], 'dosya' => 'record_view.php', 'get' => ['sebo' => '801'], 'perms' => [...$rol, 'ui.sebo.yukleme_palet'], 'admin' => false]);
ok('Kayıt Görünümü düğmesi yalnız izinli rolde', !str_contains($g['govde'], 'sebo_yukleme_palet.php') && str_contains($g2['govde'], 'sebo_yukleme_palet.php?ref=801'), $metin($g) . $metin($g2));
$g = $sayfa(801, ['admin' => false, 'perms' => [...$rol, 'ui.sebo.yukleme_palet']]);
ok('izinli rol: mevcut paletler + boştaki paletler; yüklü olan aday değil', preg_match_all('/name="cikan\[\]" value="(\d+)"/', $g['govde'], $m) === 2 && preg_match_all('/name="eklenen\[\]" value="(\d+)"/', $g['govde'], $m2) >= 2
    && in_array('106', $m2[1], true) && !array_intersect(['101', '104', '105'], $m2[1]), $goster([$m, $m2 ?? null]) . $metin($g));
$g = $gonder(801, 'degistir', ['cikan' => ['101', '104']]);
ok('hepsi çıkarılamaz', $is() === 0 && str_contains($metin($g), 'en az bir palet'), $metin($g));
$g = $gonder(801, 'degistir', ['eklenen' => ['105']]);
ok('başka yüklemedeki palet eklenemez', $is() === 0 && str_contains($metin($g), 'zaten bir araç yüklemesinde'), $metin($g));
$g = $gonder(801, 'degistir', ['cikan' => ['106']]);
ok('yüklemede olmayan palet çıkarılamaz', $is() === 0 && str_contains($metin($g), 'artık bu yüklemede değil'), $metin($g));

$ac([102]);
$g = $gonder(801, 'degistir', ['eklenen' => ['102']]);
$g2 = $sayfa(801);
ok('bizde açılmış, SEBO\'ya gitmemiş yüklemenin paleti aday değil ve eklenemez', $say('yerel_yukleme_palet') === 1 && $is() === 0 && str_contains($metin($g), 'bizde açılmış başka') && !str_contains($g2['govde'], 'name="eklenen[]" value="102"') && str_contains($g2['govde'], 'value="106"'), $metin($g) . $say('yerel_yukleme_palet'));

echo "\n=== 2. Ekle + çıkar ===\n";
$g = $gonder(801, 'degistir', ['cikan' => ['101'], 'eklenen' => ['106']], ['admin' => false, 'perms' => [...$rol, 'ui.sebo.yukleme_palet']]);
ok('izinli rol kaydeder: tek iş, SEBO henüz değişmedi', $is() === 1 && $yd(801) === [101, 104], $metin($g));
$g = $sayfa(801);
ok('ekran kaydediliyor der, ikinci değişiklik kapalı', str_contains($g['govde'], 'kaydediliyor, birkaç saniye') && !str_contains($g['govde'], 'value="degistir"') && $gonder(801, 'degistir', ['cikan' => ['104']])['kod'] !== 0 && $is() === 1);
$t = $ajan->tur();
$b = $yk(801);
$ek = $fb('SELECT * FROM IHRACATYUKLEMEDETAY WHERE PALETFISI_REF = 106')[0] ?? [];
ok('SEBO: satırlar, başlık toplamı, Degişti; numara ve diğer satır aynı', $yd(801) === [104, 106] && (int)$b['PALET'] === 2 && (int)$b['ADET'] === 120 && (int)$b['DARALI'] === 1800 && (int)$b['SAFI'] === 1534 && $b['USER_ACT'] === SEBO_DUZELTME_USER_ACT && $b['USER_NAME'] === 'SEBOKUL1' && (int)$b['BELGE_NO'] === 601,
    $goster([$t['ozet'], $yd(801), $b, array_slice($loglar, -4)]));
ok('yeni satır: sıra no sonda, palet açıklaması kopyalandı', (int)($ek['SATIR_NO'] ?? 0) === 4 && ($ek['ACIKLAMA'] ?? '') === '375-430' && (int)$ek['STOK_REF'] === 21, $goster($ek));
ok('palet işaretleri: çıkan boş, kalan ve eklenen dolu', $fis(101)['YUKLEME_REF'] === null && (int)$fis(104)['YUKLEME_REF'] === 801 && (int)$fis(106)['YUKLEME_REF'] === 801, $goster([$fis(101), $fis(106)]));
$ajan->tur(); $ajan->tur();
ok('ayna ve kilitler güncellendi; ekranda söylenecek bir şey kalmadı', $ayna(801) === [104, 106] && $durum(101) !== 'yuklendi' && $durum(106) === 'yuklendi' && sebo_ypl_durumu($db, 801) === null, $goster([$ayna(801), $durum(101), $durum(106), sebo_ypl_durumu($db, 801)]));

echo "\n=== 3. SEBO'da bu arada değişmiş ===\n";
$gonder(801, 'degistir', ['eklenen' => ['101']]);
$fb('UPDATE IHRACATPALET SET YUKLEME_REF = 802 WHERE REF = 101');
$ajan->tur();
$d = sebo_ypl_durumu($db, 801);
ok('eklenecek palet başka yüklemeye alınmış: hiçbir şey yazılmaz, neden görünür', $yd(801) === [104, 106] && ($d['tur'] ?? '') === 'error' && str_contains($d['metin'], 'işlenmedi'), $goster([$d, array_slice($loglar, -3)]));
$gonder(801, 'goruldu', ['id' => (string)($d['id'] ?? 0)]);
ok('Tamam uyarıyı kapatır', sebo_ypl_durumu($db, 801) === null);
$fb('UPDATE IHRACATPALET SET YUKLEME_REF = NULL WHERE REF = 101');
$gonder(801, 'degistir', ['cikan' => ['106'], 'eklenen' => []]);
$fb('DELETE FROM IHRACATYUKLEMEDETAY WHERE PALETFISI_REF = 106');
$ajan->tur();
ok('çıkarılacak palet SEBO\'da zaten çıkmış: yazılmaz', $yd(801) === [104] && $is('kalici_hata') === 2, $goster([$yd(801), array_slice($loglar, -3)]));
$fb("UPDATE IHRACATYUKLEME SET PALET = 1, ADET = 60, DARALI = 900, DARA = 133, SAFI = 767 WHERE REF = 801");
$ajan->tur(); $ajan->tur();

echo "\n=== 4. Geri al, fatura ===\n";
$gonder(801, 'degistir', ['eklenen' => ['106']]);
$g = $gonder(801, 'geri_al');
ok('köprü almadan geri alınır', $is() === 0 && $is('iptal') === 1 && sebo_ypl_durumu($db, 801) === null, $metin($g));
$g = $gonder(802, 'degistir', ['eklenen' => ['106']]);
ok('faturalı yükleme değişmez', $is() === 0 && str_contains($metin($g), 'faturası var'), $metin($g));
$gonder(801, 'degistir', ['eklenen' => ['106']]);
$fb('UPDATE IHRACATYUKLEME SET FTR_REF = 77 WHERE REF = 801');
$ajan->tur();
ok('kuyruktayken fatura kesilmişse yazıcı reddeder', $yd(801) === [104] && str_contains((string)(sebo_ypl_durumu($db, 801)['metin'] ?? ''), 'faturası var'), $goster([sebo_ypl_durumu($db, 801), array_slice($loglar, -3)]));
$fb('UPDATE IHRACATYUKLEME SET FTR_REF = NULL WHERE REF = 801');
$ajan->tur(); $ajan->tur();

echo "\n=== 4b. Palet fişsiz satırlar (v762) ===\n";
foreach ([['stok', 21, 'NAR', 1, null], ['stok', 22, 'KAPYA BİBER', 1, null], ['stok', 23, 'NAYLON', 3, null], ['ambalaj', 41, 'KASA A', null, 1.8], ['ambalaj', 42, 'KASA B', null, 2], ['palet', 31, 'PALET A', null, 25]] as [$t1, $r1, $a1, $tip1, $kg1]) {
    if ((int)$tek('SELECT COUNT(*) FROM sebo_kartlar WHERE tur = ? AND sebo_ref = ?', [$t1, $r1]) === 0) $sql('INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, tip, agirlik) VALUES (?, ?, ?, ?, ?, ?, ?)', [$t1, (string)$r1, $r1, '', $a1, $tip1, $kg1]);
    else $sql('UPDATE sebo_kartlar SET tip = ?, agirlik = ? WHERE tur = ? AND sebo_ref = ?', [$tip1, $kg1, $t1, $r1]);
}
$fz = static fn(): array => $fb('SELECT * FROM IHRACATYUKLEMEDETAY WHERE BELGE_REF = 801 AND PALETFISI_REF = 0 ORDER BY SATIR_NO, REF');
$fj = static fn(array ...$x): array => ['fissiz' => (string)json_encode($x, JSON_UNESCAPED_UNICODE)];
$yeni = ['islem' => 'ekle', 'ref' => 0, 'satir_no' => 9, 'stok_ref' => 22, 'ambalaj_ref' => 41, 'palet_ref' => 31, 'adet' => 50, 'darali' => 700, 'dara' => 120, 'aciklama' => 'fason biber'];
foreach (['ürünsüz' => ['stok_ref' => 0], 'ürün olmayan kart' => ['stok_ref' => 23], 'kasa adeti yok' => ['adet' => ''], 'dara brütten büyük' => ['dara' => 701], 'ondalık kg' => ['darali' => '700,5'], 'yabancı satır' => ['islem' => 'duzelt', 'ref' => 5]] as $ne => $ek) $gonder(801, 'degistir', $fj($ek + $yeni));
ok('eksik / bozuk fişsiz satır kuyruğa girmez', $is() === 0);
$sql("UPDATE sebo_kopru SET ajan_surum = '1.34.0' WHERE id = 1");
$g = $gonder(801, 'degistir', $fj($yeni));
ok('eski köprüde açık mesajla durur', $is() === 0 && str_contains($metin($g), '1.35.0'), $metin($g));
$sql('UPDATE sebo_kopru SET ajan_surum = ? WHERE id = 1', [SEBO_AJAN_SURUM]);
$g = $gonder(801, 'degistir', $fj($yeni, ['satir_no' => 9, 'stok_ref' => 21, 'adet' => 10, 'darali' => 100, 'dara' => 18] + $yeni));
$sql("UPDATE sebo_kopru SET ajan_surum = '1.34.0' WHERE id = 1");
ok('kuyruktaki fişsiz iş eski köprüye verilmez', $is() === 1 && !(array_filter(sebo_kopru_gonderim_al($db, ['db' => 'SEBO_DENEME.FDB', 'moduller' => ['yukleme_palet']])['isler'], static fn(array $x): bool => ($x['modul'] ?? '') === 'yukleme_palet')), $metin($g));
$ajan->tur();
$r = $fz(); $b = $yk(801);
ok('eklendi: PALETFISI_REF 0, elle dara aynen, safi hesaplandı, açıklama büyük harf', count($r) === 2 && (int)$r[0]['DARA'] === 120 && (int)$r[0]['SAFI'] === 580 && $r[0]['ACIKLAMA'] === 'FASON BİBER' && abs((float)$r[0]['PLT_DARA'] - 25) < 0.001 && abs((float)$r[0]['AMB_DARA'] - 1.8) < 0.001, $goster([$r, array_slice($loglar, -4)]));
ok('başlık: aynı palet no tek palet sayılır (SEBO), toplamlar satırlardan; fişli palet işareti durur', (int)$b['PALET'] === 2 && (int)$b['ADET'] === 120 && (int)$b['DARALI'] === 1700 && (int)$b['SAFI'] === 767 + 580 + 82 && (int)$fis(104)['YUKLEME_REF'] === 801, $goster($b));
$ajan->tur(); $ajan->tur();
$satir = static fn(array $s, array $ek = []): array => $ek + ['islem' => 'duzelt', 'ref' => (int)$s['REF'], 'satir_no' => (int)$s['SATIR_NO'], 'stok_ref' => (int)$s['STOK_REF'], 'ambalaj_ref' => (int)$s['AMBALAJ_REF'], 'palet_ref' => (int)$s['PALET_REF'],
    'adet' => (int)$s['ADET'], 'darali' => (int)$s['DARALI'], 'dara' => (int)$s['DARA'], 'aciklama' => $s['ACIKLAMA']];
$g = $sayfa(801);
ok('ayna okudu, söylenecek uyarı yok; ekranda fişsiz satırlar', count($ayna(801)) === 3 && sebo_ypl_durumu($db, 801) === null && str_contains($g['govde'], 'Palet fişsiz paletler') && str_contains($g['govde'], 'FASON BİBER'), $goster([$ayna(801), sebo_ypl_durumu($db, 801)]) . $metin($g));
$sql("UPDATE sebo_kartlar SET silindi = 1 WHERE tur = 'ambalaj' AND sebo_ref = 41");
ok('satırda kullanılan silinmiş kart pencerede kalır, kullanılmayan gelmez', isset(sebo_ypl_kartlar($db, [['ambalaj_ref' => 41]])['ambalaj'][41]) && !isset(sebo_ypl_kartlar($db, [])['ambalaj'][41]));
$sql("UPDATE sebo_kartlar SET silindi = 0 WHERE tur = 'ambalaj' AND sebo_ref = 41");
$gonder(801, 'degistir', $fj($satir($r[0])));
ok('değişmeyen satır iş açmaz', $is() === 0);
$gonder(801, 'degistir', $fj($satir($r[0], ['satir_no' => 10, 'ambalaj_ref' => 42, 'darali' => 750]), $satir($r[1], ['islem' => 'sil'])));
$ajan->tur();
$r2 = $fz(); $b = $yk(801);
ok('aynı satır düzeldi (REF aynı), öteki silindi, kart darası yeni karttan, fişli satıra dokunulmadı', count($r2) === 1 && $r2[0]['REF'] == $r[0]['REF'] && (int)$r2[0]['SATIR_NO'] === 10 && (int)$r2[0]['SAFI'] === 630 && abs((float)$r2[0]['AMB_DARA'] - 2) < 0.001 && (int)$b['PALET'] === 2 && (int)$b['DARALI'] === 1650
    && (int)$fis(104)['YUKLEME_REF'] === 801, $goster([$r2, $b, array_slice($loglar, -4)]));
$ajan->tur(); $ajan->tur();
$gonder(801, 'degistir', $fj($satir($r2[0], ['adet' => 55])));
$fb('UPDATE IHRACATYUKLEMEDETAY SET ADET = 51 WHERE REF = ' . (int)$r2[0]['REF']);
$ajan->tur();
$d = sebo_ypl_durumu($db, 801);
ok('satır bu arada SEBO\'da değiştiyse SEBO kazanır, neden söylenir', (int)$fz()[0]['ADET'] === 51 && str_contains((string)($d['metin'] ?? ''), 'bu arada SEBO'), $goster($d));
$gonder(801, 'goruldu', ['id' => (string)($d['id'] ?? 0)]);
$fb("UPDATE IHRACATYUKLEME SET ADET = 111, USER_ACT = 'Degişti' WHERE REF = 801");
$ajan->tur(); $ajan->tur();
$gonder(801, 'degistir', $fj($satir($fz()[0], ['islem' => 'sil'])) + ['cikan' => ['104']]);
ok('yüklemede hiç palet kalmayacaksa kaydedilmez', $is() === 0);
$g = $sayfa(802);
ok('faturalı yüklemede fişsiz satır eklenemez', !str_contains($g['govde'], 'yplFzEkle'));
$kr = ['modul' => 'yukleme_palet']; $fb('UPDATE IHRACATYUKLEME SET FTR_REF = 77 WHERE REF = 801');
$red2 = $hata(static fn() => (new SeboDuzeltYazici($fbAyar, 'yukleme_duzelt'))->yaz(['hedef_ref' => 801, 'belge_no' => 601, 'user_name' => 'SEBOKUL1', 'degisen' => ['plaka' => ['eski' => '34ABC123', 'yeni' => '34XYZ1']]], static fn() => null));
ok('faturalı yüklemenin başlığında hiçbir alan yazılmaz', str_contains($red2, 'faturası var') && $yk(801)['PLAKA'] === '34ABC123', $red2);
$fb('UPDATE IHRACATYUKLEME SET FTR_REF = NULL WHERE REF = 801');
$ajan->tur(); $ajan->tur();

echo "\n=== 5. İptal ===\n";
$g = $gonder(801, 'iptal');
ok('onaysız iptal edilmez', $is() === 0 && str_contains($metin($g), 'onay kutusunu'), $metin($g));
$gonder(801, 'iptal', ['onay' => '1']);
$ajan->tur();
ok('SEBO\'da İptal, satırlar silindi, palet boşta', $yk(801)['USER_ACT'] === 'İptal' && $yd(801) === [] && $fis(104)['YUKLEME_REF'] === null, $goster([$yk(801), $fis(104), array_slice($loglar, -3)]));
$ajan->tur(); $ajan->tur();
$g = $sayfa(801);
ok('ayna iptal, palet kilidi kalktı, ekran değişikliğe kapalı', $durum(104) !== 'yuklendi' && str_contains($g['govde'], 'iptal edilmiş') && !str_contains($g['govde'], 'value="degistir"'), $goster([$durum(104), array_slice($loglar, -3)]) . $metin($g));

echo "\n=== 6. Yük ===\n";
$y = ['islem' => 'degistir', 'hedef_ref' => 5, 'belge_no' => 6, 'user_name' => 'A', 'cikan' => [1], 'eklenen' => []];
$red = static fn(array $ek): bool => $hata(static fn() => sebo_duzeltme_yuk_dogrula('yukleme_palet', $ek + $y)) !== '';
ok('bozuk yük reddedilir', !$red([]) && $red(['cikan' => []]) && $red(['cikan' => ['1']]) && $red(['cikan' => [1, 1]]) && $red(['islem' => 'iptal']) && $red(['islem' => 'sil']) && $red(['hedef_ref' => 0]) && $red(['user_name' => '']) && $red(['eklenen' => [['paletfisi_ref' => 9]]]));
ok('site ucu yazıcıyı yüklemez', !str_contains((string)file_get_contents($ROOT . '/config/sebo_yukleme_palet.php') . file_get_contents($ROOT . '/sebo_yukleme_palet.php'), 'sebo_firebird'));

siparis_test_bitir();
