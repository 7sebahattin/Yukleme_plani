<?php
// =========================================================
// scripts/ihracat_maliyet_taslak_ek_smoke.php — İhracat ve Maliyet Bölüm 7 / 5. adım (v738):
//   Taslağa eklenen 8 düzenlenebilir alan (sebo_fatura_taslak_ek) + göç yokken geriye dönük uyum.
//   Kapsam:
//     1. Tablo yokken tüm akışlar (liste, açma, kaydetme, yenileme, silme, düzeltme, yazdırma) + admin migrate ipucu
//     2. sebo_kopru_migrate() iki kez (idempotent) + migrate.php kartı
//     3. Kaydet ve yeniden aç, audit_log eski/yeni, Avans K/Z'yi değiştirmez, yazdırmada yalnız dolu alanlar
//     4. Sınırlar ve sınır+1 (kesme YOK, alan adıyla hata), Türkçe karakterler
//     5. Negatif & belirsiz Avans, Fatura No harf/ondalık, boş (NULL) vs 0 ayrımı, POST'ta gelmeyen korunur / boş gelen temizlenir
//     6. Yalnız ek alan değişince çakışma + hata sonrası form değerleri korunur
//     7. Düzeltme kopyası (0 → NULL), yenile korur, sil temizler, yetkisiz reddi
//     8. Gönderme yükü (sfy_yuk) birebir aynı + onay metni
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/ihracat_maliyet_core.php';
require_once $ROOT . '/config/sebo_fatura_yaz.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
if (!$CARI_T_MEVCUT) {
    cari_t_sema_kur($db);
    $db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
    $db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
}
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);

// İlk olarak tabloyu düşürerek "tablo yokken tüm akışlar"ı test et
$db->exec('DROP TABLE IF EXISTS sebo_fatura_taslak_ek');

$simdi = date('Y-m-d H:i:s');
$bugun = date('Y-m-d');
$kart = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ozet_hash, ilk_gorulme) VALUES (?, ?, ?, ?, ?, 'x', ?)");
foreach ([['cari', 90, 'M090', 'ALPHA MEYVE'], ['stok', 5, 'AYVA', 'AYVA İHRACAT'], ['stok', 41, 'KASA', 'PLASTİK KASA'], ['ambalaj', 7, 'A7', 'KASA 10 KG'], ['palet', 2, 'P2', 'PALET']] as [$t, $r, $k, $a]) {
    $kart->execute([$t, (string)$r, $r, $k, $a, $simdi]);
}
$db->prepare("INSERT INTO sebo_maliyet_fiyatlari (stok_ref, maliyet_referansi, fiyat, hesap_tarihi, guncelleme) VALUES (5, 1, 10, ?, ?), (41, 1, 2.5, ?, ?)")->execute([$bugun, $simdi, $bugun, $simdi]);
$db->prepare("INSERT INTO sebo_maliyet_receteleri (tur, sebo_ref, tanim_ref, stok_ref, miktar, guncelleme) VALUES ('ambalaj', 1, 7, 41, 1, ?)")->execute([$simdi]);
$db->prepare("INSERT INTO sebo_ortak_maliyet_tanimlari (sebo_ref, adi, stok_ref, miktar_yeri, pasif, grup_kodu, yabanci_adi, guncelleme) VALUES (1, 'NAKLİYE', 41, 1, 0, '', '', ?)")->execute([$simdi]);

$yk = $db->prepare("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, plaka, dov_ref, dov_kuru, ftr_ref, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, '', 90, 2, 100, 1050, 50, 1000, ?, 2, 40, ?, 0, 0, ?, '', ?, ?, ?)");
$ykd = $db->prepare("INSERT INTO sebo_yukleme_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet_ref, adet, darali, dara, safi) VALUES (?, ?, 1, 5, 7, 2, 100, 1050, 50, 1000)");
foreach ([[700, null], [701, 800], [702, 801], [703, null]] as [$yr, $fr]) {
    $yk->execute([$yr, $bugun, $yr * 10, '34 TST ' . $yr, $fr, 'h' . $yr, $simdi, $simdi, $simdi]);
    $ykd->execute([$yr * 10 + 1, $yr]);
}

// Ayna fatura 800: tüm 8 ek alan dolu; ayna fatura 801: fatura_no=0, avans=0 (kopyada NULL olmalı)
$fIns = $db->prepare("INSERT INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, fatura_no, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, kdv_orani, kdv_tutari, palet, adet, safi, net, teslim_kodu, teslim_yeri, cikis_yeri, avans, gcb_no, gonderici, takip_no, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, ?, 90, 2, 'USD', 40, 1500, 10250, 0, 0, 2, 100, 1000, 1000, ?, ?, ?, ?, ?, ?, ?, 0, 0, 'x', '', ?, ?, ?)");
$fIns->execute([800, $bugun, 'IF-800', 123456, 'CIP', 'MÜNİH', 'ANTALYA', 250.5, 'GCB-2026-01', 'ASYA TARIM A.Ş.', 'TKP-9001', $simdi, $simdi, $simdi]);
$fIns->execute([801, $bugun, 'IF-801', 0, '', '', '', 0, '', '', '', $simdi, $simdi, $simdi]);
$fdIns = $db->prepare("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, safi, net, fiyat, tutar, yukleme_ref) VALUES (?, ?, 1, 5, 7, 2, 100, 1000, 1000, 1.5, 1500, ?)");
$fdIns->execute([8001, 800, 701]);
$fdIns->execute([8011, 801, 702]);
$fmIns = $db->prepare("INSERT INTO sebo_ihracat_fatura_maliyetleri (sebo_ref, belge_ref, grubu, tanim_ref, stok_ref, urun_ref, miktar, fiyat, tutar) VALUES (?, ?, 'A', 5, 5, 5, 1000, 10, 10000), (?, ?, 'B', 7, 41, 5, 100, 2.5, 250)");
$fmIns->execute([8001, 800, 8002, 800]);
$fmIns->execute([8011, 801, 8012, 801]);

$db->prepare("DELETE FROM sebo_sync_state WHERE kapsam = 'maliyet'")->execute();
$db->prepare("INSERT INTO sebo_sync_state (kapsam, son_damga, kayit_say, ozet, guncelleme) VALUES ('maliyet', ?, 6, ?, ?)")
    ->execute([$simdi, json_encode(['recete' => 2, 'ortak' => 3, 'fiyat' => 5, 'fiyat_durum' => 'tamam', 'tarih' => $bugun]), $simdi]);
$sayfa = static fn(array $ek = []): array => cari_t_istek($ek + ['dosya' => 'ihracat_maliyet.php']);
$yazdir = static fn(array $ek = []): array => cari_t_istek($ek + ['dosya' => 'ihracat_maliyet_yazdir.php']);
$uc = static fn(array $post, array $ek = []): array => cari_t_istek($ek + ['dosya' => 'sebo_fatura_hazirla_kaydet.php', 'post' => $post + ['csrf' => 'test-csrf-belirteci']]);

echo "=== 1. Tablo yokken tüm akışlar ===\n";
ok('sebo_fatura_taslak_ek yokken sebo_hazirlik_hazir=true, sebo_taslak_ek_hazir=false', sebo_hazirlik_hazir($db) && !sebo_taslak_ek_hazir($db));
ok('tablo yokken liste açılır', $sayfa(['get' => ['sekme' => 'taslaklar']])['kod'] === 200);
$tidYok = sfh_taslak_olustur($db, 700, 1);
$tYok = sfh_taslak_getir($db, $tidYok);
ok('tablo yokken taslak açılır ve ek alanlar boş varsayılanla gelir', $tYok !== null && $tYok['taslak']['fatura_no'] === null && $tYok['taslak']['gcb_no'] === '');
sfh_taslak_kaydet($db, $tidYok, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'TABLOSUZ'], 1, sfh_taslak_damga($tYok));
sfh_taslak_yenile($db, $tidYok, 1);
$rAdminYok = $sayfa(['get' => ['taslak' => (string)$tidYok]]);
$rKulYok = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_fatura_hazirla.read', 'muhasebe.sebo_fatura_hazirla.edit'], 'get' => ['taslak' => (string)$tidYok]]);
ok('tablo yokken alanlar gizli; yöneticiye migrate ipucu çıkar, kullanıcıya çıkmaz',
    !str_contains($rAdminYok['govde'], 'name="gcb_no"')
    && str_contains($rAdminYok['govde'], 'migrate.php#sebo-kopru')
    && !str_contains($rKulYok['govde'], 'name="gcb_no"')
    && !str_contains($rKulYok['govde'], 'migrate.php#sebo-kopru'));
ok('tablo yokken yazdırma çalışır', $yazdir(['get' => ['taslak' => (string)$tidYok]])['kod'] === 200);
$tidDuzYok = im_duzeltme_olustur($db, 800, 1);
ok('tablo yokken düzeltme taslağı açılır ve silme çalışır', $tidDuzYok > 0 && sfh_taslak_getir($db, $tidDuzYok) !== null);
sfh_taslak_sil($db, $tidDuzYok, 1);
sfh_taslak_sil($db, $tidYok, 1);
ok('tablo yokken silme temizler', sfh_taslak_getir($db, $tidYok) === null && sfh_taslak_getir($db, $tidDuzYok) === null);

echo "\n=== 2. Migrate iki kez (idempotent) + migrate.php ===\n";
$m1 = sebo_kopru_migrate($db);
$m1Ek = array_values(array_filter($m1, static fn(array $r): bool => $r['tablo'] === 'sebo_fatura_taslak_ek'));
$m2 = sebo_kopru_migrate($db);
$m2Ek = array_values(array_filter($m2, static fn(array $r): bool => $r['tablo'] === 'sebo_fatura_taslak_ek'));
ok('sebo_kopru_migrate: ilk koşuda olusturuldu, ikinci koşuda var, sebo_taslak_ek_hazir=true',
    sebo_taslak_ek_hazir($db) && ($m1Ek[0]['durum'] ?? '') === 'olusturuldu' && ($m2Ek[0]['durum'] ?? '') === 'var');
ok('migrate.php SEBO Köprüsü kartı sebo_fatura_taslak_ek satırını içerir',
    str_contains((string)file_get_contents($ROOT . '/migrate.php'), 'sebo_taslak_ek_hazir($pdo)'));

echo "\n=== 3. Kaydet, yeniden aç, audit_log, Avans K/Z etkilemez, yazdırma ===\n";
$tid = sfh_taslak_olustur($db, 700, 1);
$t0 = sfh_taslak_getir($db, $tid);
$sid = (int)$t0['satirlar'][0]['id'];
$ozOnce = im_taslak_toplam($t0['taslak'], sfh_ozet($t0['taslak'], $t0['satirlar'], $t0['maliyet']), 0.0);
$ekVeri = [
    'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'DENEME',
    'fiyat' => [$sid => '2'],
    'fatura_no' => '987654', 'gcb_no' => 'gçb-2026-ğüşıöç', 'takip_no' => 'tkp-42',
    'gonderici' => 'Asya Fresh Tarım İhracat', 'avans' => '1500,75',
    'teslim_kodu' => 'cif', 'teslim_yeri' => 'İstanbul / Münih', 'cikis_yeri' => 'Antalya Havalimanı',
];
sfh_taslak_kaydet($db, $tid, $ekVeri, 1, sfh_taslak_damga($t0));
$t1 = sfh_taslak_getir($db, $tid);
$b1 = $t1['taslak'];
ok('8 alan kaydedilip yeniden okunur (Türkçe büyük harf + ondalık Avans)',
    $b1['fatura_no'] === 987654 && $b1['gcb_no'] === 'GÇB-2026-ĞÜŞIÖÇ' && $b1['takip_no'] === 'TKP-42'
    && $b1['gonderici'] === 'ASYA FRESH TARIM İHRACAT' && abs((float)$b1['avans'] - 1500.75) < 0.0001
    && $b1['teslim_kodu'] === 'CİF' && $b1['teslim_yeri'] === 'İSTANBUL / MÜNİH' && $b1['cikis_yeri'] === 'ANTALYA HAVALİMANI',
    json_encode($b1, JSON_UNESCAPED_UNICODE));

// Avans değişince Tutar, Maliyet ve K/Z değişmez
$oz1 = im_taslak_toplam($b1, sfh_ozet($b1, $t1['satirlar'], $t1['maliyet']), 0.0);
sfh_taslak_kaydet($db, $tid, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'DENEME', 'avans' => '99999,99'], 1, sfh_taslak_damga($t1));
$t1b = sfh_taslak_getir($db, $tid);
$oz2 = im_taslak_toplam($t1b['taslak'], sfh_ozet($t1b['taslak'], $t1b['satirlar'], $t1b['maliyet']), 0.0);
ok('Avans: Tutar, Maliyet ve K/Z hesabını DEĞİŞTİRMEZ',
    $oz1['tl_tutar'] === $oz2['tl_tutar'] && $oz1['maliyet'] === $oz2['maliyet'] && $oz1['kz'] === $oz2['kz']);

// Audit log eski/yeni değerleri kaydeder
$aud = $db->query("SELECT old_values, new_values FROM audit_log WHERE module = 'sebo_fatura_hazirla' AND action = 'update' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$audOld = json_decode((string)($aud['old_values'] ?? ''), true);
$audNew = json_decode((string)($aud['new_values'] ?? ''), true);
ok('audit_log ek alan değişikliğini eski/yeni değerle yazar',
    abs((float)($audOld['avans'] ?? 0) - 1500.75) < 0.001 && abs((float)($audNew['avans'] ?? 0) - 99999.99) < 0.001,
    json_encode($aud));

// Yazdırmada yalnız dolu ek alanlar görünür
sfh_taslak_kaydet($db, $tid, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'DENEME', 'takip_no' => '', 'teslim_yeri' => ''], 1, sfh_taslak_damga($t1b));
$rPr = $yazdir(['get' => ['taslak' => (string)$tid]]);
ok('taslak yazdırma: dolu ek alanlar görünür, boş alanlar (Takip No, Teslim yeri) çıkmaz',
    $rPr['kod'] === 200 && str_contains($rPr['govde'], 'Fatura No (Logo)') && str_contains($rPr['govde'], '987654')
    && str_contains($rPr['govde'], 'GÇB-2026-ĞÜŞIÖÇ') && str_contains($rPr['govde'], '99.999,99')
    && !str_contains($rPr['govde'], '<dt>Takip No</dt>') && !str_contains($rPr['govde'], '<dt>Teslim yeri</dt>'));

echo "\n=== 4. Sınırlar, sınır + 1, Türkçe karakter, Avans ve Fatura No doğrulama ===\n";
$tSinir = sfh_taslak_getir($db, $tid);
$hataVer = static function (array $p) use ($tSinir): ?string {
    try { sfh_girdi($tSinir, ['tarih' => $tSinir['taslak']['tarih'], 'dov_kuru' => '40', 'aciklama' => ''] + $p); return null; }
    catch (InvalidArgumentException $e) { return $e->getMessage(); }
};
$sinirOk = true;
foreach (['gcb_no' => 20, 'takip_no' => 20, 'gonderici' => 80, 'teslim_kodu' => 10, 'teslim_yeri' => 60, 'cikis_yeri' => 60] as $alan => $uz) {
    $tam = str_repeat('Ğ', $uz);
    $fazla = str_repeat('Ş', $uz + 1);
    $hTam = $hataVer([$alan => $tam]);
    $hFazla = $hataVer([$alan => $fazla]);
    if ($hTam !== null || $hFazla === null || !str_contains($hFazla, SFH_EK_ALANLAR[$alan]['etiket'])) {
        $sinirOk = false;
        echo "  detay $alan($uz): tam=" . var_export($hTam, true) . " fazla=" . var_export($hFazla, true) . "\n";
    }
}
ok('her metin alanı tam sınırda (Türkçe karakter) geçer, sınır+1 alan adıyla reddedilir (kesme yok)', $sinirOk);
ok('Avans: negatif (-5) ve belirsiz (1.250) reddedilir',
    $hataVer(['avans' => '-5']) !== null && str_contains((string)$hataVer(['avans' => '1.250']), 'iki türlü okunabilir'));
ok('Fatura No: harf (ABC), ondalık (12.5 / 12,5) ve negatif (-1) reddedilir',
    $hataVer(['fatura_no' => 'ABC']) !== null && $hataVer(['fatura_no' => '12.5']) !== null
    && $hataVer(['fatura_no' => '12,5']) !== null && $hataVer(['fatura_no' => '-1']) !== null);

// Boş (NULL) vs 0 ayrımı + damga farkı + POST'ta gelmeyen korunur, boş gelen temizlenir
$gBos = sfh_girdi($tSinir, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'fatura_no' => '', 'avans' => '']);
$gSifir = sfh_girdi($tSinir, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'fatura_no' => '0', 'avans' => '0']);
$tNull = $tSinir; $tNull['taslak']['fatura_no'] = null; $tNull['taslak']['avans'] = null;
$tZeroF = $tNull; $tZeroF['taslak']['fatura_no'] = 0;
$tZeroA = $tNull; $tZeroA['taslak']['avans'] = 0.0;
ok('boş Fatura No / Avans NULL saklanır, 0 ise 0 saklanır; damga NULL ile 0\'ı ayırır',
    $gBos['ek']['fatura_no'] === null && $gBos['ek']['avans'] === null
    && $gSifir['ek']['fatura_no'] === 0 && $gSifir['ek']['avans'] === 0.0
    && sfh_taslak_damga($tNull) !== sfh_taslak_damga($tZeroF)
    && sfh_taslak_damga($tNull) !== sfh_taslak_damga($tZeroA));

$gGelmeyen = sfh_girdi($tSinir, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'gcb_no' => '']);
ok('POST\'ta gelmeyen alan (gonderici) eski değerini korur, boş gelen (gcb_no) temizlenir',
    $gGelmeyen['ek']['gonderici'] === 'ASYA FRESH TARIM İHRACAT' && $gGelmeyen['ek']['gcb_no'] === '');

echo "\n=== 5. Yalnız ek alan değişince çakışma + hata sonrası form değeri korunur ===\n";
$tCak = sfh_taslak_getir($db, $tid);
$eskiDamga = sfh_taslak_damga($tCak);
sfh_taslak_kaydet($db, $tid, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'DENEME', 'gcb_no' => 'YENI-GCB-99'], 1, $eskiDamga);
$cakismaOldu = false;
try {
    sfh_taslak_kaydet($db, $tid, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'DENEME', 'gcb_no' => 'ESKI-YAZIM'], 1, $eskiDamga);
} catch (SfhTaslakDegistiException $e) { $cakismaOldu = true; }
ok('yalnız GÇB No değişince eski damga ile çakışma yakalanır', $cakismaOldu);

// HTTP uç: hata ve çakışma sonrası ek alan değerleri $_SESSION['sfh_girdi'] ile ekrana geri gelir
$rCakUc = $uc(['islem' => 'kaydet', 'id' => (string)$tid, 'damga' => $eskiDamga, 'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'DENEME', 'gcb_no' => 'BENIM-GCB'], ['sid' => 'ekcak1']);
$rCakSayfa = $sayfa(['get' => ['taslak' => (string)$tid], 'sid' => 'ekcak1']);
ok('çakışma sonrası ekranda yazılan GÇB No korunur ve kayıtlı değer notu görünür',
    str_contains($rCakSayfa['govde'], 'value="BENIM-GCB"') && str_contains($rCakSayfa['govde'], 'kayıtlı: YENI-GCB-99'));

$tGuncel = sfh_taslak_getir($db, $tid);
$rHataUc = $uc(['islem' => 'kaydet', 'id' => (string)$tid, 'damga' => sfh_taslak_damga($tGuncel), 'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'gcb_no' => str_repeat('X', 21), 'teslim_yeri' => 'BERLİN'], ['sid' => 'ekhata1']);
$rHataSayfa = $sayfa(['get' => ['taslak' => (string)$tid], 'sid' => 'ekhata1']);
ok('doğrulama hatası sonrası yazılan ek alanlar formda kaybolmaz',
    str_contains($rHataSayfa['govde'], 'value="BERLİN"') && str_contains($rHataSayfa['govde'], str_repeat('X', 21)));

echo "\n=== 6. Düzeltme kopyası, yenile korur, sil temizler, yetkisiz reddi ===\n";
$tid800 = im_duzeltme_olustur($db, 800, 1);
$d800 = sfh_taslak_getir($db, $tid800)['taslak'];
$tid801 = im_duzeltme_olustur($db, 801, 1);
$d801 = sfh_taslak_getir($db, $tid801)['taslak'];
ok('im_duzeltme_olustur: 8 alanı faturadan kopyalar; 0 olan Fatura No ve Avans NULL gelir',
    $d800['fatura_no'] === 123456 && $d800['gcb_no'] === 'GCB-2026-01' && $d800['takip_no'] === 'TKP-9001'
    && $d800['gonderici'] === 'ASYA TARIM A.Ş.' && abs((float)$d800['avans'] - 250.5) < 0.0001
    && $d800['teslim_kodu'] === 'CIP' && $d800['teslim_yeri'] === 'MÜNİH' && $d800['cikis_yeri'] === 'ANTALYA'
    && $d801['fatura_no'] === null && $d801['avans'] === null);

sfh_taslak_yenile($db, $tid, 1);
$tYen = sfh_taslak_getir($db, $tid)['taslak'];
ok('sfh_taslak_yenile ek alanlara dokunmaz (fatura_no ve gcb_no korunur)',
    $tYen['fatura_no'] === 987654 && $tYen['gcb_no'] === 'YENI-GCB-99');

$rYetkisiz = $uc(['islem' => 'kaydet', 'id' => (string)$tid, 'damga' => sfh_taslak_damga(sfh_taslak_getir($db, $tid)), 'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'gcb_no' => 'KACAK'],
    ['admin' => false, 'perms' => ['muhasebe.sebo_fatura_hazirla.read']]);
ok('yetkisiz kullanıcı (edit yok) ek alan kaydında 403 ile reddedilir',
    ($rYetkisiz['kod'] === 403 || str_contains((string)$rYetkisiz['hata'], 'forbidden'))
    && sfh_taslak_getir($db, $tid)['taslak']['gcb_no'] === 'YENI-GCB-99');

echo "\n=== 7. Gönderme yükü birebir aynı + onay metni + silme temizler ===\n";
$db->exec('UPDATE sebo_yukleme_fisleri SET sube_ref = 1');
$tidYuk = sfh_taslak_olustur($db, 703, 1);
$tYuk0 = sfh_taslak_getir($db, $tidYuk);
$sidYuk = (int)$tYuk0['satirlar'][0]['id'];
sfh_taslak_kaydet($db, $tidYuk, ['tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'YUK TEST', 'fiyat' => [$sidYuk => '2']], 1, sfh_taslak_damga($tYuk0));
$yukOnce = sfy_yuk($db, $tidYuk, 'ADMIN');
$tYuk1 = sfh_taslak_getir($db, $tidYuk);
sfh_taslak_kaydet($db, $tidYuk, [
    'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'YUK TEST', 'fiyat' => [$sidYuk => '2'],
    'fatura_no' => '555', 'gcb_no' => 'GCB-555', 'takip_no' => 'TKP-555', 'gonderici' => 'GONDERICI',
    'avans' => '100', 'teslim_kodu' => 'FOB', 'teslim_yeri' => 'BERLIN', 'cikis_yeri' => 'MERSIN',
], 1, sfh_taslak_damga($tYuk1));
$yukSonra = sfy_yuk($db, $tidYuk, 'ADMIN');
ok('sfy_yuk gönderme yükü 8 ek alan doluyken de önceki ile BİREBİR aynı',
    json_encode($yukOnce, JSON_UNESCAPED_UNICODE) === json_encode($yukSonra, JSON_UNESCAPED_UNICODE));

// Gönderme onay metni (ihracat_fatura_oto açıkken)
$db->exec("UPDATE sebo_gonderim_ayar SET deger = '1' WHERE anahtar = 'ihracat_fatura_oto'");
$db->exec("INSERT OR IGNORE INTO sebo_gonderim_ayar (anahtar, deger) VALUES ('ihracat_fatura_oto', '1'), ('duzeltme_acik', '1'), ('hedef_db', 'C:/TEST.FDB')");
$db->exec("UPDATE sebo_gonderim_ayar SET deger = 'C:/TEST.FDB' WHERE anahtar = 'hedef_db'");
sebo_oto_cekirdekleri_yukle();
if (function_exists('sebo_duzeltme_tablolar')) sebo_duzeltme_tablolar();
$rGonderSayfa = $sayfa(['get' => ['taslak' => (string)$tidYuk]]);
ok('gönderme onay metni ek alanların şimdilik SEBO\'ya gitmediğini yazar',
    str_contains($rGonderSayfa['govde'], 'Fatura No, GÇB No, Takip No, Gönderici, Avans, teslim bilgileri, Gönderim şekli, Masraf ve Notlar şimdilik SEBO&#039;ya gitmez.')
    || str_contains($rGonderSayfa['govde'], "Fatura No, GÇB No, Takip No, Gönderici, Avans, teslim bilgileri, Gönderim şekli, Masraf ve Notlar şimdilik SEBO'ya gitmez."));

sfh_taslak_sil($db, $tidYuk, 1);
$ekKalan = (int)$db->query("SELECT COUNT(*) FROM sebo_fatura_taslak_ek WHERE taslak_id = $tidYuk")->fetchColumn();
ok('sfh_taslak_sil ek satırı da aynı işlem içinde siler', $ekKalan === 0 && sfh_taslak_getir($db, $tidYuk) === null);

echo "\n=== 8. SEBO alanları: KDV %, Gönderim şekli, Masraf, Notlar, Şehir / Ülke (v743) ===\n";
$db->exec("UPDATE sebo_kartlar SET ek = '{\"sehir\":\"RİGA\",\"ulke\":\"LETONYA\"}' WHERE tur = 'cari' AND sebo_anahtar = '90'");
$db->exec('UPDATE sebo_ihracat_faturalari SET gonderim_sekli = 2, kdv_orani = 1, kdv_tutari = 15 WHERE sebo_ref = 800');
$db->exec('DELETE FROM sebo_fatura_ek');
$db->prepare("INSERT INTO sebo_fatura_ek (sebo_ref, net_tutar, masraf_tutar, notlar, palet_refleri, guncelleme) VALUES (800, 1400, 100, 'KANTAR <FİŞİ> EKTE', '{\"8001\":\"2;1\"}', ?)")->execute([$simdi]);
$t8 = sfh_taslak_olustur($db, 703, 1);
$g8 = sfh_taslak_getir($db, $t8);
ok('yeni taslak: KDV yazılmamış (0 sayılır), masraf ve not boş', $g8['taslak']['kdv_orani'] === null && $g8['taslak']['masraf_tutar'] === null && $g8['taslak']['notlar'] === '' && im_taslak_kdv($db, $g8['taslak'])['oran'] === 0.0);
$s8 = $sayfa(['get' => ['taslak' => (string)$t8]]);
ok('taslak ekranı: KDV % 0 ile açılır; Masraf, Net tutar, Gönderim şekli, Notlar penceresi ve Şehir / Ülke var; seçenekler faturalardan',
    (bool)preg_match('~name="kdv_orani" data-sfh="kdv" value="0"~', $s8['govde']) && str_contains($s8['govde'], 'name="masraf_tutar"') && str_contains($s8['govde'], 'data-oz="net_tutar"')
    && str_contains($s8['govde'], '<option value="0" selected>') && str_contains($s8['govde'], '<option value="2">') && str_contains($s8['govde'], 'id="imnDialog"')
    && str_contains($s8['govde'], 'name="notlar"') && str_contains($s8['govde'], 'RİGA / LETONYA'), (string)$s8['hata']);
$i8 = (int)$g8['satirlar'][0]['id'];
$r8 = $uc(['islem' => 'kaydet', 'id' => (string)$t8, 'damga' => sfh_taslak_damga($g8), 'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'fiyat' => [$i8 => '2'],
    'kdv_orani' => '20', 'gonderim_sekli' => '2', 'masraf_tutar' => '150,50', 'notlar' => "Not 1\r\n<b>iki</b>"]);
$k8 = sfh_taslak_getir($db, $t8);
$o8 = sfh_ozet($k8['taslak'], $k8['satirlar'], $k8['maliyet']);
ok('kaydet: dört alan saklanır; Net tutar = 2.000 − 150,50', ($r8['flash']['type'] ?? '') === 'success' && $k8['taslak']['kdv_orani'] === 20.0 && $k8['taslak']['gonderim_sekli'] === 2
    && abs((float)$k8['taslak']['masraf_tutar'] - 150.5) < 0.0001 && str_contains($k8['taslak']['notlar'], '<b>iki</b>') && abs($o8['net_tutar'] - 1849.5) < 0.001, json_encode([$r8['flash'] ?? null, $k8['taslak']], JSON_UNESCAPED_UNICODE));
$tt8 = im_taslak_toplam($k8['taslak'], $o8, 20.0);
$ttM = im_taslak_toplam(['masraf_tutar' => 0] + $k8['taslak'], $o8, 20.0);
ok('Masraf yalnız Net tutarı değiştirir: Tutar (TL) ve K/Z aynı kalır', $tt8['net_tutar'] === 1849.5 && $tt8['tl_tutar'] === $ttM['tl_tutar'] && $tt8['kz'] === $ttM['kz']);
ok('gönderimin KDV oranı ekrandaki oranla aynı', sfy_kdv_orani($db, $k8['taslak']) === 20);
$s8b = $sayfa(['get' => ['taslak' => (string)$t8]]);
ok('yeniden açılınca değerler görünür, not HTML olarak çalışmaz, düğme işaretli', str_contains($s8b['govde'], 'value="20"') && str_contains($s8b['govde'], '1.849,50') && str_contains($s8b['govde'], '&lt;b&gt;iki&lt;/b&gt;')
    && !str_contains($s8b['govde'], '<b>iki</b>') && str_contains($s8b['govde'], 'data-dolu="1"') && str_contains($s8b['govde'], 'data-palet="2"'));
$h8 = $uc(['islem' => 'kaydet', 'id' => (string)$t8, 'damga' => sfh_taslak_damga($k8), 'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => '', 'fiyat' => [$i8 => '2'], 'kdv_orani' => '120', 'masraf_tutar' => '9,99'], ['sid' => 'ek2h']);
$h8s = $sayfa(['get' => ['taslak' => (string)$t8], 'sid' => 'ek2h']);
ok('KDV 100\'den büyükse reddedilir, yazılanlar formda kalır', ($h8['flash']['type'] ?? '') !== 'success' && sfh_taslak_getir($db, $t8)['taslak']['kdv_orani'] === 20.0 && str_contains($h8s['govde'], 'value="120"') && str_contains($h8s['govde'], 'value="9,99"'));
ok('liste: taslağın K/Z\'si ekrandakiyle aynı', str_contains($sayfa(['get' => ['sekme' => 'taslaklar']])['govde'], number_format((float)$tt8['kz'], 2, ',', '.')));
$f8 = $sayfa(['get' => ['ref' => '800']]);
ok('fatura ekranı: Masraf, Net tutar, Notlar penceresi (kaçışlı) ve Şehir / Ülke; "eksik" yazısı kalmadı', str_contains($f8['govde'], '100,00 USD') && str_contains($f8['govde'], '1.400,00 USD')
    && str_contains($f8['govde'], 'KANTAR &lt;FİŞİ&gt; EKTE') && str_contains($f8['govde'], 'RİGA / LETONYA') && !str_contains($f8['govde'], 'im-eksik"'), (string)$f8['hata']);
sfh_taslak_sil($db, $tid800, 1);   // 6. bölümde açılan eski düzeltme
$d8 = im_duzeltme_olustur($db, 800, 1);
$e8 = sfh_taslak_getir($db, $d8)['taslak'];
ok('düzeltme taslağı: KDV %, Gönderim şekli, Masraf ve Notlar faturadan gelir', $e8['kdv_orani'] === 1.0 && $e8['gonderim_sekli'] === 2 && abs((float)$e8['masraf_tutar'] - 100) < 0.0001 && $e8['notlar'] === 'KANTAR <FİŞİ> EKTE', json_encode($e8, JSON_UNESCAPED_UNICODE));
$y8 = $yazdir(['get' => ['taslak' => (string)$t8]]);
ok('yazdırma: Masraf ve Net tutar basılır, Notlar basılmaz', str_contains($y8['govde'], 'Net tutar') && str_contains($y8['govde'], '1.849,50') && !str_contains($y8['govde'], 'iki') , (string)$y8['hata']);
sfh_taslak_sil($db, $t8, 1);
ok('taslak silinince ek satır da silinir', (int)$db->query("SELECT COUNT(*) FROM sebo_fatura_taslak_ek2 WHERE taslak_id = $t8")->fetchColumn() === 0);
$db->exec('DROP TABLE sebo_fatura_taslak_ek2');
$db->exec('DROP TABLE sebo_fatura_ek');
$t9 = sfh_taslak_olustur($db, 703, 1);
$s9 = $sayfa(['get' => ['taslak' => (string)$t9]]);
$u9 = $uc(['islem' => 'kaydet', 'id' => (string)$t9, 'damga' => sfh_taslak_damga(sfh_taslak_getir($db, $t9)), 'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'TABLOSUZ']);
ok('yeni tablolar kurulmadan taslak, fatura, liste ve kaydet çalışır; kutular gizli', $s9['kod'] === 200 && !str_contains($s9['govde'], 'name="kdv_orani"') && str_contains($s9['govde'], 'KDV %0')
    && str_contains($s9['govde'], 'migrate.php#sebo-kopru') && ($u9['flash']['type'] ?? '') === 'success' && $sayfa(['get' => ['ref' => '800']])['kod'] === 200 && $sayfa(['get' => []])['kod'] === 200, (string)$s9['hata']);

siparis_test_bitir();
