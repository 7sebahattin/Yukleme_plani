<?php
// =========================================================
// scripts/ihracat_maliyet_coklu_yukleme_smoke.php — Bir fatura taslağında birden çok araç yüklemesi (v745)
//   Kapsam: birlikte açma, sonradan ekleme / çıkarma, fire + fiyat + elle miktar korunur, uymayan yükleme reddi, kopuk yükleme,
//   yeniden hesapla, silme, liste (arama, durum, metin), seçim ucu (&ekle), ekran, yazdırma, kg başı maliyet, tablo yokken eski davranış.
//   php scripts/ihracat_maliyet_coklu_yukleme_smoke.php
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/ihracat_maliyet_core.php';
require_once $ROOT . '/config/sebo_fatura_yaz.php';

putenv('SEBO_KOPRU_ANAHTAR');
$db = db();
if (!$CARI_T_MEVCUT) {
    cari_t_sema_kur($db);
    $db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
    $db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
}
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);

$simdi = date('Y-m-d H:i:s');
$bugun = date('Y-m-d');
$tek = static function (string $q, array $p = []) use ($db): mixed { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$yakin = static fn(mixed $a, float $b, float $e = 0.0002): bool => $a !== null && abs((float)$a - $b) < $e;
$red = static function (callable $f): string { try { $f(); return ''; } catch (InvalidArgumentException $e) { return $e->getMessage(); } };

$kart = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ozet_hash, ilk_gorulme) VALUES (?, ?, ?, ?, ?, 'x', ?)");
foreach ([['cari', 90, 'M090', 'ALPHA MEYVE'], ['cari', 91, 'M091', 'BETA TARIM'], ['stok', 5, 'AYVA', 'AYVA İHRACAT'], ['stok', 6, 'ELMA', 'ELMA STARKING'], ['stok', 41, 'KASA', 'PLASTİK KASA'], ['stok', 42, 'PLT', 'PALET TAHTASI'],
          ['stok', 60, 'NAK', 'NAKLİYE'], ['stok', 61, 'GMR', 'GÜMRÜK'], ['ambalaj', 7, 'A7', 'KASA 10 KG'], ['palet', 2, 'P2', '100X120 PALET'], ['palet', 3, 'P3', '80X120 PALET']] as [$t, $r, $k, $a]) $kart->execute([$t, (string)$r, $r, $k, $a, $simdi]);
$rc = $db->prepare("INSERT INTO sebo_maliyet_receteleri (tur, sebo_ref, tanim_ref, stok_ref, miktar, guncelleme) VALUES (?, 1, ?, ?, 1, ?)");
$rc->execute(['ambalaj', 7, 41, $simdi]);
$rc->execute(['palet', 2, 42, $simdi]);
$ot = $db->prepare("INSERT INTO sebo_ortak_maliyet_tanimlari (sebo_ref, adi, stok_ref, miktar_yeri, pasif, grup_kodu, yabanci_adi, guncelleme) VALUES (?, ?, ?, ?, 0, '', '', ?)");
$ot->execute([1, 'NAKLİYE', 60, 1, $simdi]);
$ot->execute([2, 'GÜMRÜK', 61, 3, $simdi]);
$mf = $db->prepare("INSERT INTO sebo_maliyet_fiyatlari (stok_ref, maliyet_referansi, fiyat, hesap_tarihi, guncelleme) VALUES (?, 1, ?, ?, ?)");
foreach ([[5, 10], [6, 8], [41, 2], [42, 300], [60, 5000]] as [$s, $f]) $mf->execute([$s, $f, $bugun, $simdi]);
$db->prepare("INSERT INTO sebo_sync_state (kapsam, son_damga, kayit_say, ozet, guncelleme) VALUES ('maliyet', ?, 6, ?, ?)")
    ->execute([$simdi, json_encode(['recete' => 2, 'ortak' => 2, 'fiyat' => 5, 'fiyat_durum' => 'tamam', 'tarih' => $bugun]), $simdi]);

$yk = $db->prepare("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, plaka, dov_ref, dov_kuru, ftr_ref, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, '', ?, ?, ?, ?, 50, ?, ?, ?, 40, ?, ?, 0, ?, '', ?, ?, ?)");
$ykd = $db->prepare("INSERT INTO sebo_yukleme_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet_ref, adet, darali, dara, safi) VALUES (?, ?, ?, ?, 7, ?, ?, ?, 50, ?)");
$ekle = static function (int $ref, array $satirlar, array $o = []) use ($yk, $ykd, $bugun, $simdi): void {
    $say = static fn(int $i): float => (float)array_sum(array_column($satirlar, $i));
    $yk->execute([$ref, $o['tarih'] ?? $bugun, $ref * 10, $o['cari'] ?? 90, count($satirlar), $say(2), $say(3) + 50, $say(3), '34 TST ' . $ref, $o['dov'] ?? 2, $o['ftr'] ?? null, $o['iptal'] ?? 0, 'h' . $ref, $simdi, $simdi, $simdi]);
    foreach ($satirlar as $i => [$stok, $palet, $adet, $safi]) $ykd->execute([$ref * 10 + $i, $ref, $i + 1, $stok, $palet, $adet, $safi + 50, $safi]);
};
$ekle(700, [[5, 2, 100, 1000], [6, 2, 50, 500]]);   // ayva 1000 + elma 500, 2 palet
$ekle(701, [[5, 2, 300, 3000]]);                    // aynı ürün + ambalaj + palet: B ve C kalemleri 700 ile ortak
$ekle(702, [[5, 3, 40, 400]]);
$ekle(703, [[5, 2, 10, 100]], ['cari' => 91]);      // başka müşteri
$ekle(704, [[5, 2, 10, 100]], ['dov' => 3]);        // başka döviz
$ekle(705, [[5, 2, 10, 100]], ['iptal' => 1]);
$ekle(706, [[5, 2, 10, 100]], ['ftr' => 900]);      // faturası kesilmiş
$ekle(707, [[5, 2, 20, 200]]);                      // ileride başka taslakta

$istek = static function (array $s): array { $r = cari_t_istek($s); $r['hata'] = (string)$r['hata']; return $r; };
$uc = static fn(array $post, array $s = []) => $istek($s + ['dosya' => 'sebo_fatura_hazirla_kaydet.php', 'post' => $post + ['csrf' => 'test-csrf-belirteci']]);
$sayfa = static fn(array $get, array $s = []) => $istek($s + ['dosya' => 'ihracat_maliyet.php', 'get' => $get]);
$yazdir = static fn(array $get) => $istek(['dosya' => 'ihracat_maliyet_yazdir.php', 'get' => $get]);
$msg = static fn(array $r): string => ($r['flash']['type'] ?? '') . ': ' . ($r['flash']['msg'] ?? '') . $r['hata'];

echo "=== 1. Tablo kurulmadan ===\n";
$db->exec('ALTER TABLE sebo_fatura_taslak_yuklemeleri RENAME TO sakli');
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => ['700', '701']]);
ok('iki yükleme birlikte reddedilir, taslak açılmaz', str_starts_with($msg($r), 'error') && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari') === 0, $msg($r));
$h = (string)(json_decode($sayfa(['secim' => '1'])['govde'], true)['html'] ?? '');
ok('seçim penceresinde kutu yok, tek yükleme seçilir', str_contains($h, 'data-ref="700"') && !str_contains($h, 'checkbox'));
$uc(['islem' => 'olustur', 'yukleme_ref' => '700']);
$eskiId = (int)$tek('SELECT id FROM sebo_fatura_taslaklari');
$g = $sayfa(['taslak' => (string)$eskiId]);
ok('tek yüklemeli taslak açılır; "Yükleme ekle" düğmesi ve penceresi yok', $eskiId > 0 && $g['hata'] === '' && !str_contains($g['govde'], 'data-yukleme-sec') && !str_contains($g['govde'], 'imysDialog'), $g['hata']);
$damgaEski = sfh_taslak_damga(sfh_taslak_getir($db, $eskiId));
$db->exec('ALTER TABLE sakli RENAME TO sebo_fatura_taslak_yuklemeleri');
ok('tablo kurulunca tek yüklemeli taslağın damgası aynı (açık ekran bozulmaz)', $damgaEski === sfh_taslak_damga(sfh_taslak_getir($db, $eskiId)));
sfh_taslak_sil($db, $eskiId, 1);

echo "\n=== 2. İki yüklemeyi birlikte açma ===\n";
$h = (string)(json_decode($sayfa(['secim' => '1'])['govde'], true)['html'] ?? '');
ok('seçim penceresi: her taslaksız satırda kutu ve müşteri|döviz grubu', str_contains($h, 'data-ref="700" data-grup="90|2"') && str_contains($h, 'data-ref="703" data-grup="91|2"') && str_contains($h, 'data-ref="704" data-grup="90|3"')
    && substr_count($h, 'type="checkbox"') === substr_count($h, '<tr '), $h);
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => ['700', '701']]);
$id = (int)$tek('SELECT id FROM sebo_fatura_taslaklari');
$t = sfh_taslak_getir($db, $id);
ok('tek taslak açılır, iki yüklemesi vardır', str_starts_with($msg($r), 'success') && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari') === 1 && array_column($t['yuklemeler'], 'yukleme_ref') === [700, 701], $msg($r));
ok('satırlar yükleme yükleme, satır no aralıksız', array_map(static fn(array $s): array => [(int)$s['satir_no'], $s['yukleme_ref'], (int)$s['stok_ref'], (float)$s['safi']], $t['satirlar']) === [[1, 700, 5, 1000.0], [2, 700, 6, 500.0], [3, 701, 5, 3000.0]],
    json_encode($t['satirlar']));
ok('başlık toplamları iki yüklemenin toplamı (palet 2 + 1)', (float)$t['taslak']['palet'] === 3.0 && (float)$t['taslak']['adet'] === 450.0 && (float)$t['taslak']['safi'] === 4500.0, json_encode($t['taslak']));
$mk = [];
foreach ($t['maliyet'] as $m) $mk[$m['grubu'] . '|' . $m['urun_ref'] . '|' . $m['stok_ref']] = (float)$m['miktar'];
ok('maliyet miktarları birleşir: ürün 4000 kg, kasa 400, palet 2 + 1, gümrük toplam 4500 kg', ($mk['A|5|5'] ?? 0) === 4000.0 && ($mk['A|6|6'] ?? 0) === 500.0 && ($mk['B|5|41'] ?? 0) === 400.0 && ($mk['C|5|42'] ?? 0) === 2.0 && ($mk['D|-1|61'] ?? 0) === 4500.0
    && ($mk['D|-1|60'] ?? 0) === 1.0, json_encode($mk));
$oz = sfh_ozet($t['taslak'], $t['satirlar'], $t['maliyet']);
$kgA = static fn(int $i): float => (float)$oz['satir_maliyet'][(int)$t['satirlar'][$i]['id']]['tl'];
ok('ortak kasa ve palet kalemi iki yüklemenin kilosuna bölünür: aynı ürünün kg maliyeti iki satırda aynı', $yakin($kgA(0), 10 + 400 * 2 / 4000 + 600 / 4000 + 5000 / 4500) && $yakin($kgA(2), $kgA(0)), json_encode($oz['satir_maliyet']));
$dagit = 0.0;
foreach ($t['satirlar'] as $s) $dagit += (float)$oz['satir_maliyet'][(int)$s['id']]['tl'] * (float)$s['safi'];
ok('satırlara dağılan maliyet toplam maliyete eşit', abs($dagit - (float)$oz['maliyet']) < 1.0, $dagit . ' / ' . $oz['maliyet']);

echo "\n=== 3. Sonradan ekleme ve çıkarma ===\n";
$s1 = (int)$t['satirlar'][0]['id'];
$nak = (int)array_values(array_filter($t['maliyet'], static fn(array $m): bool => (int)$m['stok_ref'] === 60))[0]['id'];
$gum = (int)array_values(array_filter($t['maliyet'], static fn(array $m): bool => (int)$m['stok_ref'] === 61))[0]['id'];
$r = $uc(['islem' => 'kaydet', 'id' => (string)$id, 'damga' => sfh_taslak_damga($t), 'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'fire' => [$s1 => '10'], 'fiyat' => [$s1 => '1,5'], 'mmiktar' => [$nak => '2'], 'mfiyat' => [$nak => '4000', $gum => '0,5']]);
ok('kaydet çalışır', str_starts_with($msg($r), 'success'), $msg($r));
$ref = static fn(array $g): array => (static function (string $h): array { preg_match_all('/data-ref="(\d+)"/', $h, $m); return $m[1]; })((string)(json_decode($sayfa($g)['govde'], true)['html'] ?? ''));
$aday = $ref(['secim' => '1', 'ekle' => (string)$id]);
sort($aday);
ok('Yükleme ekle listesi: aynı müşteri + döviz, taslaksız, faturasız, iptal olmayan', $aday === ['702', '707'], implode(',', $aday) . $sayfa(['secim' => '1', 'ekle' => (string)$id])['govde']);
$j = json_decode($sayfa(['secim' => '1', 'ekle' => (string)$id], ['admin' => false, 'perms' => ['sebo_faturalari.view', 'sebo_faturalari.create', 'records.read']])['govde'], true);
ok('düzenleme yetkisi olmayana liste gelmez', !is_array($j) || ($j['ok'] ?? true) === false, json_encode($j));
$r = $uc(['islem' => 'yukleme_ekle', 'id' => (string)$id, 'yukleme_ref' => '702']);
$t = sfh_taslak_getir($db, $id);
$nakS = array_values(array_filter($t['maliyet'], static fn(array $m): bool => (int)$m['stok_ref'] === 60))[0];
$gumS = array_values(array_filter($t['maliyet'], static fn(array $m): bool => (int)$m['stok_ref'] === 61))[0];
ok('eklenir; yazılan fire, satış fiyatı, maliyet fiyatı ve nakliye miktarı durur, gümrük kg\'si büyür', str_starts_with($msg($r), 'success') && count($t['satirlar']) === 4 && (float)$t['satirlar'][0]['fire'] === 10.0 && (float)$t['satirlar'][0]['fiyat'] === 1.5
    && (float)$nakS['miktar'] === 2.0 && (float)$nakS['fiyat'] === 4000.0 && (float)$nakS['tutar'] === 8000.0 && (float)$gumS['miktar'] === 4900.0 && (float)$gumS['tutar'] === 2450.0 && (float)$t['taslak']['safi'] === 4900.0, $msg($r) . json_encode([$nakS, $gumS]));
foreach ([[703, 'başka müşteri'], [704, 'başka döviz'], [705, 'iptal'], [706, 'faturası kesilmiş'], [999, 'olmayan']] as [$y, $ad]) {
    $m = $red(fn() => sfh_taslak_yukleme_ekle($db, $id, [$y], 1));
    ok("$ad yükleme eklenmez", $m !== '' && count(sfh_taslak_getir($db, $id)['yuklemeler']) === 3, $m);
}
$id2 = sfh_taslak_olustur($db, 707, 1);
ok('başka taslaktaki yükleme eklenmez; bu faturadaki yüklemeyle ikinci taslak açılmaz', $red(fn() => sfh_taslak_yukleme_ekle($db, $id, [707], 1)) !== '' && $red(fn() => sfh_taslak_olustur($db, 701, 1)) !== ''
    && sfh_yukleme_taslak_id($db, 701) === $id && sfh_yukleme_taslak_id($db, 707) === $id2);
$r = $uc(['islem' => 'yukleme_cikar', 'id' => (string)$id, 'yukleme_ref' => '700']);
$t = sfh_taslak_getir($db, $id);
ok('ilk yükleme çıkarılınca sıradaki başa geçer', str_starts_with($msg($r), 'success') && (int)$t['taslak']['yukleme_ref'] === 701 && array_column($t['yuklemeler'], 'yukleme_ref') === [701, 702] && (float)$t['taslak']['safi'] === 3400.0, $msg($r));
$r = $uc(['islem' => 'yukleme_ekle', 'id' => (string)$id, 'yukleme_ref' => ['700']]);
ok('çıkarılan yükleme yeniden eklenir', str_starts_with($msg($r), 'success') && count(sfh_taslak_getir($db, $id)['yuklemeler']) === 3, $msg($r));
$r = $uc(['islem' => 'yukleme_ekle', 'id' => (string)$id, 'yukleme_ref' => '707'], ['admin' => false, 'perms' => ['sebo_faturalari.view', 'sebo_faturalari.create', 'records.read']]);
ok('yetkisiz ekleyemez', !str_starts_with($msg($r), 'success'), $msg($r));

echo "\n=== 4. Ekran, liste, yazdırma ===\n";
$g = $sayfa(['taslak' => (string)$id]);
ok('ekran: üç yükleme Çıkar düğmesiyle, satırda yüklemesi, Partiler\'de Yükleme sütunu', $g['hata'] === '' && substr_count($g['govde'], 'value="yukleme_cikar"') === 3 && substr_count($g['govde'], 'class="im-satir-yk"') === 4 && substr_count($g['govde'], ' data-yk="') === 4
    && str_contains($g['govde'], '3 araç yüklemesi') && str_contains($g['govde'], '<th>Yükleme</th>'), $g['hata']);
ok('ekran: Yükleme ekle penceresi bu taslağa bağlı', str_contains($g['govde'], 'data-ekle="' . $id . '"') && str_contains($g['govde'], 'name="islem" value="yukleme_ekle"') && str_contains($g['govde'], 'palet-fisleri.css'));
$g1 = $sayfa(['taslak' => (string)$id2]);
ok('tek yüklemeli taslağın ekranı eskisi gibi; yalnız "Yükleme ekle" gelir', !str_contains($g1['govde'], 'im-satir-yk') && !str_contains($g1['govde'], 'yukleme_cikar') && !str_contains($g1['govde'], ' data-yk="') && str_contains($g1['govde'], 'data-yukleme-sec'));
$l = $sayfa(['sekme' => 'taslaklar']);
ok('liste: üç yüklemenin plakası tek satırda', str_contains($l['govde'], '7010 · 34 TST 701 + 7020 · 34 TST 702 + 7000 · 34 TST 700'), $l['hata']);
$ara = static fn(array $f): array => array_map('intval', array_column(sfh_taslak_liste($db, $f), 'id'));
ok('arama sonradan eklenen yüklemeyi de bulur (belge no, plaka)', $ara(['ara' => '7020']) === [$id] && $ara(['ara' => 'TST 700']) === [$id] && $ara(['ara' => '7070']) === [$id2]);
$p = $yazdir(['taslak' => (string)$id, 'maliyet' => '1']);
ok('yazdırma: üç araç yüklemesi ve Yükleme sütunu', $p['hata'] === '' && str_contains($p['govde'], '34 TST 700') && str_contains($p['govde'], '34 TST 702') && str_contains($p['govde'], '<th>Yükleme</th>'), $p['hata']);
$so = $db->query("SELECT * FROM sebo_fatura_taslaklari WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
$go = $red(fn() => sfy_yuk($db, $id, 'test'));
ok('SEBO\'ya gönderme bu taslakta kapalı, sebebi yazılı', str_contains($go, 'Birden çok yüklemeli') && !str_contains($g['govde'], 'value="sebo_gonder"'), $go);

echo "\n=== 5. Yükleme sonradan değişir, silinir ===\n";
$db->exec("UPDATE sebo_yukleme_fisleri SET ozet_hash = 'h702b' WHERE sebo_ref = 702");
$db->exec("UPDATE sebo_yukleme_detaylari SET safi = 500, darali = 550, adet = 50 WHERE belge_ref = 702");
ok('ikinci sıradaki yüklemenin değişmesi algılanır (ekran ve liste)', sfh_taslak_yukleme_durumu($db, $so)['degisti'] && $ara(['durum' => 'degisti']) === [$id] && $ara(['durum' => 'taslak']) === [$id2]);
$r = $uc(['islem' => 'yenile', 'id' => (string)$id]);
$t = sfh_taslak_getir($db, $id);
ok('yeniden hesapla üç yüklemeyi de günceller', str_starts_with($msg($r), 'success') && (float)$t['taslak']['safi'] === 5000.0 && count($t['yuklemeler']) === 3 && !sfh_taslak_yukleme_durumu($db, $t['taslak'])['degisti'], $msg($r));
$db->exec("UPDATE sebo_yukleme_fisleri SET silindi = 1 WHERE sebo_ref = 702");
$yd = sfh_taslak_yukleme_durumu($db, $t['taslak']);
$g = $sayfa(['taslak' => (string)$id]);
ok('silinen yükleme işaretlenir ve çıkarılması önerilir', $yd['yok'] && $yd['yoklar'] === [702] && str_contains($g['govde'], 'im-yk-kopuk') && str_contains($g['govde'], 'Araç yüklemelerinden biri silinmiş') && $ara(['durum' => 'yok']) === [$id], $g['hata']);
$r = $uc(['islem' => 'yukleme_cikar', 'id' => (string)$id, 'yukleme_ref' => '702']);
$t = sfh_taslak_getir($db, $id);
ok('silinen yükleme çıkarılınca fatura kalanlarla sürer', str_starts_with($msg($r), 'success') && !sfh_taslak_yukleme_durumu($db, $t['taslak'])['yok'] && (float)$t['taslak']['safi'] === 4500.0, $msg($r));
sfh_taslak_yukleme_cikar($db, $id, 701, 1);
ok('son yükleme çıkarılamaz', $red(fn() => sfh_taslak_yukleme_cikar($db, $id, 700, 1)) !== '');
sfh_taslak_yukleme_ekle($db, $id, [701], 1);
$r = $uc(['islem' => 'sil', 'id' => (string)$id]);
ok('taslak silinince yüklemeleri serbest kalır', str_starts_with($msg($r), 'success') && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslak_yuklemeleri WHERE taslak_id = ?', [$id]) === 0 && sfh_yukleme_taslak_id($db, 700) === null && sfh_yukleme_taslak_id($db, 701) === null, $msg($r));

echo "\n=== 6. SEBO'da kesilmiş çok yüklemeli faturayı düzenleme ===\n";
$db->prepare("INSERT INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme) VALUES (900, ?, 'IF-900', 90, 2, 'USD', 40, 200, 0, 0, 0, 'x', '', ?, ?, ?)")->execute([$bugun, $simdi, $simdi, $simdi]);
$fd = $db->prepare("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, safi, net, fiyat, tutar, yukleme_ref) VALUES (?, 900, ?, 5, 7, 1, 10, 100, 100, 1, 100, ?)");
$fd->execute([9001, 1, 706]);
$fd->execute([9002, 2, 701]);
$did = im_duzeltme_olustur($db, 900, 1);
$t = sfh_taslak_getir($db, $did);
ok('düzeltme taslağı iki yüklemeyi de taşır', array_column($t['yuklemeler'], 'yukleme_ref') === [701, 706] && array_column($t['satirlar'], 'yukleme_ref') === [701, 706], json_encode($t['yuklemeler']));
ok('düzeltme taslağına buradan yükleme eklenmez / çıkarılmaz', str_contains($red(fn() => sfh_taslak_yukleme_cikar($db, $did, 701, 1)), 'faturadan açıldı') && !str_contains($sayfa(['taslak' => (string)$did])['govde'], 'yukleme_cikar'));

siparis_test_bitir();
