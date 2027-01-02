<?php
// =========================================================
// scripts/sebo_fatura_hazirla_smoke.php — SEBO FATURA HAZIRLAMA (adım 3) testi (Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (3 taslak tablosu, migrate kartı) · 2 saf kurallar (satır gruplama/sıra/palet, A/B/C/D miktarları, fiyat önerisi,
//   kg başı maliyet kuralı) · 3 akış (taslak hazırla → kaydet (fire, fiyat/tutar elle, D miktarı) → doğrulama hatası →
//   yükleme değişti → yeniden hesapla → fiyat öner → SEBO'da faturası kesildi karşılaştırması → sil) · 4 ekran (sekmeler,
//   adaylar, editör) · 5 yetki kapıları (yönetici açık · ilgisiz izinli rol kapalı · yalnız yeni anahtarlar açık · varsayılan kapalı)
//   · 6 statik (SEBO'ya/aynaya yazmaz, sitede Firebird yok, CSRF önce).
//   Gerçek SEBO kopyasıyla doğrulama (2026-12-14, 468 fatura): satır 468/468 · A 326/326 · B 323/326 · C 324/326 ·
//   D: 09.11.2026 sonrası tamamı (öncesi tanım geçmişi) · satır kg maliyeti 319/326 (docs/SEBO_FATURA_HAZIRLAMA.md).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/sebo_fatura_hazirla_core.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
if (!$CARI_T_MEVCUT) {
    cari_t_sema_kur($db);
    $db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
    $db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
}
$sql = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st; })();
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;
$yakin = static fn(mixed $a, float $b, float $e = 0.00011): bool => $a !== null && abs((float)$a - $b) < $e;

echo "=== 1. Şema ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
ok('kurulum öncesi sebo_hazirlik_hazir false', !sebo_hazirlik_hazir($db));
$r = sebo_kopru_migrate($db);
$yeni = array_column(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu'), 'tablo');
ok('migrate: 3 taslak tablosu oluşturuldu', !array_diff(['sebo_fatura_taslaklari', 'sebo_fatura_taslak_satirlari', 'sebo_fatura_taslak_maliyetleri'], $yeni), json_encode($yeni));
ok('sfh_hazir true; DDL ALTER / FOREIGN KEY / DROP yok', sfh_hazir($db) && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_hazirlik_tablolar())));
ok('migrate.php kartı taslak tablolarını gösterir', str_contains((string)file_get_contents($ROOT . '/migrate.php'), 'sebo_hazirlik_hazir($pdo)'));
ok('yükleme_ref tekil (bir yüklemeye tek taslak)', (bool)preg_match('/UNIQUE KEY `[a-z_]+` \(`yukleme_ref`\)/', sebo_hazirlik_tablolar()['sebo_fatura_taslaklari']));

// --- Ayna verisi (uydurma; kişisel veri yok) -----------------------------------------------------------------------
$simdi = date('Y-m-d H:i:s');
$bugun = date('Y-m-d');
$dun = date('Y-m-d', strtotime('-1 day'));
$kart = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ozet_hash, ilk_gorulme) VALUES (?, ?, ?, ?, ?, 'x', ?)");
foreach ([['cari', 90, 'M090', 'ÖRNEK İHRACAT MÜŞTERİSİ'], ['stok', 5, 'AYVA', 'AYVA K-7 İHRACAT'], ['stok', 6, 'ELMA', 'ELMA STARKING'], ['stok', 41, 'KASA', 'PLASTİK KASA 30X50'],
          ['stok', 42, 'PLT', 'PALET TAHTASI'], ['stok', 60, 'NAK', 'NAKLİYE'], ['stok', 61, 'GMR', 'GÜMRÜK MÜŞAVİRLİK'], ['stok', 62, 'ESK', 'ESKİ GİDER'],
          ['ambalaj', 7, 'A7', '11-12 AYAK PLASTİK KASA'], ['ambalaj', 8, 'A8', 'KARTON KOLİ 10 KG'], ['palet', 2, 'P2', '100X120 PALET']] as [$t, $ref, $kod, $ad]) {
    $kart->execute([$t, (string)$ref, $ref, $kod, $ad, $simdi]);
}
$yk = $db->prepare("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, plaka, dov_ref, dov_kuru, ftr_ref, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, '', 90, ?, ?, ?, ?, ?, ?, 2, ?, ?, ?, 0, ?, '', ?, ?, ?)");
$ykd = $db->prepare("INSERT INTO sebo_yukleme_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet_ref, adet, darali, dara, safi) VALUES (?, ?, ?, ?, ?, 2, ?, ?, ?, ?)");
// 508: faturası kesilmemiş; (5,7) iki palet + (6,8) bir palet → 2 satır, palet = 3
$yk->execute([508, $bugun, 'AY-508', 3, 230, 2400, 100, 2300, '06 TST 508', 36.5, null, 0, 'h508a', $simdi, $simdi, $simdi]);
$ykd->execute([5081, 508, 1, 6, 8, 50, 520, 20, 500]);
$ykd->execute([5082, 508, 2, 5, 7, 100, 1040, 40, 1000]);
$ykd->execute([5083, 508, 3, 5, 7, 80, 840, 40, 800]);
// 400: faturası kesilmiş (ftr_ref) · 509: iptal · 510: faturası satır bağıyla kesilmiş · 300: sezon başından (1 Ekim) eski
$yk->execute([400, $dun, 'AY-400', 1, 10, 110, 10, 100, '06 TST 400', 36.0, 600, 0, 'h400', $simdi, $simdi, $simdi]);
$ykd->execute([4001, 400, 1, 5, 7, 10, 110, 10, 100]);
$yk->execute([509, $bugun, 'AY-509', 1, 10, 110, 10, 100, '06 TST 509', 36.0, null, 1, 'h509', $simdi, $simdi, $simdi]);
$yk->execute([510, $bugun, 'AY-510', 1, 10, 110, 10, 100, '06 TST 510', 36.0, null, 0, 'h510', $simdi, $simdi, $simdi]);
$yk->execute([300, date('Y-m-d', strtotime('-450 days')), 'AY-300', 1, 10, 110, 10, 100, '06 TST 300', 36.0, null, 0, 'h300', $simdi, $simdi, $simdi]);
// Önceki SEBO faturası 600 (cari 90, USD): satış fiyatı ve "son fatura" maliyet fiyatı kaynağı; 601 yükleme 510'u satır bağıyla faturalar
$f = $db->prepare("INSERT INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, 90, 2, 'USD', 36, ?, ?, 0, 0, 'x', '', ?, ?, ?)");
$fd = $db->prepare("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, safi, net, fiyat, tutar, yukleme_ref) VALUES (?, ?, 1, ?, ?, 1, 10, 100, 100, ?, ?, ?)");
$fm = $db->prepare("INSERT INTO sebo_ihracat_fatura_maliyetleri (sebo_ref, belge_ref, grubu, tanim_ref, stok_ref, urun_ref, miktar, fiyat, tutar) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
$f->execute([600, $dun, 'IF-600', 110, 1200, $simdi, $simdi, $simdi]);
$fd->execute([6001, 600, 5, 7, 1.1, 110, 400]);
$fm->execute([6101, 600, 'A', 6, 6, 6, 100, 12, 1200]);
$fm->execute([6102, 600, 'C', 2, 42, 5, 1, 0, 0]);   // son fiyat 0 → yine "son fatura" (0) kaynağı
$f->execute([601, $bugun, 'IF-601', 50, 0, $simdi, $simdi, $simdi]);
$fd->execute([6011, 601, 5, 7, 1.1, 110, 510]);
// Maliyet tanımları (adım 2 aynası)
$rc = $db->prepare("INSERT INTO sebo_maliyet_receteleri (tur, sebo_ref, tanim_ref, stok_ref, miktar, guncelleme) VALUES (?, ?, ?, ?, ?, ?)");
$rc->execute(['ambalaj', 1, 7, 41, 1, $simdi]);
$rc->execute(['palet', 1, 2, 42, 1, $simdi]);
$ot = $db->prepare("INSERT INTO sebo_ortak_maliyet_tanimlari (sebo_ref, adi, stok_ref, miktar_yeri, pasif, grup_kodu, yabanci_adi, guncelleme) VALUES (?, ?, ?, ?, ?, '', '', ?)");
$ot->execute([1, 'NAKLİYE', 60, 1, 0, $simdi]);
$ot->execute([2, 'GÜMRÜK', 61, 3, 0, $simdi]);
$ot->execute([3, 'ESKİ GİDER', 62, 1, 1, $simdi]);
$mf = $db->prepare("INSERT INTO sebo_maliyet_fiyatlari (stok_ref, maliyet_referansi, fiyat, hesap_tarihi, guncelleme) VALUES (?, ?, ?, ?, ?)");
$mf->execute([5, 1, 10, $bugun, $simdi]);
$mf->execute([41, 2, 2.5, $bugun, $simdi]);
$mf->execute([60, 1, 15000, $bugun, $simdi]);
$mf->execute([61, 1, 2300, $bugun, $simdi]);   // miktar yeri 3 → 2300 ÷ 2300 kg = 1
$mf->execute([6, 0, 99, $bugun, $simdi]);       // maliyet referansı 0 = SEBO'da hesap yok → kullanılmaz

echo "\n=== 2. Saf kurallar ===\n";
$ykOku = sfh_yukleme_oku($db, 508);
$sat = sfh_satirlar_hesapla($ykOku['detay']);
ok('satırlar: (ürün, ambalaj) grubu, ürün REF → ambalaj REF sırası, satır Palet = yüklemenin TOPLAM paleti', count($sat) === 2
    && $sat[0]['stok_ref'] === 5 && $sat[0]['ambalaj_ref'] === 7 && $sat[1]['stok_ref'] === 6 && $sat[0]['palet'] === 3.0 && $sat[1]['palet'] === 3.0
    && $sat[0]['adet'] === 180.0 && $sat[0]['safi'] === 1800.0 && $sat[0]['darali'] === 1880.0 && $sat[0]['net'] === 1800.0, json_encode($sat));
$mal = sfh_maliyet_hesapla($sat, $ykOku['detay'], sfh_receteler($db), sfh_ortak_tanimlar($db));
$mk = [];
foreach ($mal as $m) $mk[$m['grubu'] . '|' . $m['urun_ref'] . '|' . $m['stok_ref']] = $m['miktar'];
ok('A: ürün başına safi (5 → 1800, 6 → 500)', ($mk['A|5|5'] ?? null) === 1800.0 && ($mk['A|6|6'] ?? null) === 500.0, json_encode($mk));
ok('B: adet × ambalaj reçetesi (5/7 → 180 kasa); reçetesiz ambalaj (8) satırsız', ($mk['B|5|41'] ?? null) === 180.0 && !isset($mk['B|6|41']));
ok('C: her yükleme satırı 1 palet × palet reçetesi (5 → 2, 6 → 1)', ($mk['C|5|42'] ?? null) === 2.0 && ($mk['C|6|42'] ?? null) === 1.0);
ok('D: pasif olmayan ortak tanımlar; miktar yeri 3 → toplam safi, diğer → 1; tanım/ürün −1', ($mk['D|-1|60'] ?? null) === 1.0 && ($mk['D|-1|61'] ?? null) === 2300.0
    && !isset($mk['D|-1|62']) && count($mal) === 7);
$sebo = sfh_sebo_fiyatlari($db, [5, 6, 41, 42, 60, 61]);
$son = sfh_son_maliyet_fiyatlari($db, [5, 6, 41, 42, 60, 61]);
$oner = static fn(string $g, int $stok, ?int $yer = null) => sfh_maliyet_fiyat_oner(['grubu' => $g, 'stok_ref' => $stok, 'miktar_yeri' => $yer], $sebo, 2300.0);
ok('fiyat önerisi: SEBO hesabı (> 0) önce; D miktar yeri 3 → ÷ toplam safi', $oner('A', 5) === ['fiyat' => 10.0, 'hesaplanan' => 10.0, 'kaynak' => 'sebo']
    && $oner('D', 61, 3)['fiyat'] === 1.0 && $oner('D', 61, 3)['kaynak'] === 'sebo');
ok('fiyat önerisi: hesaplanan yoksa kutu BOŞ kalır (SEBO gibi); son faturanın fiyatı kendiliğinden yazılmaz', $oner('A', 6) === ['fiyat' => 0.0, 'hesaplanan' => null, 'kaynak' => 'yok']
    && $oner('C', 42)['kaynak'] === 'yok' && $oner('B', 99) === ['fiyat' => 0.0, 'hesaplanan' => null, 'kaynak' => 'yok']);
ok('son fatura fiyatı yalnız öneri: 0\'dan büyük olan, tarihiyle', $son === ['A|6' => ['fiyat' => 12.0, 'tarih' => $dun]], json_encode($son));
$satis = sfh_son_satis_fiyatlari($db, 90, 2, [5, 6]);
ok('satış fiyatı önerisi: aynı cari + döviz + ürün (+ambalaj); başka döviz/cari yok', ($satis['5|7'] ?? null) === 1.1 && ($satis['5|*'] ?? null) === 1.1 && !isset($satis['6|*'])
    && sfh_son_satis_fiyatlari($db, 90, 3, [5]) === [] && sfh_son_satis_fiyatlari($db, 91, 2, [5]) === []);
// Kg başı maliyet (SEBO kuralı): A(ürün)/ürün safi + (B(ürün, satır ambalajı) + C(ürün TÜMÜ))/satır safi + D/toplam safi; ÷ kur
$oz = sfh_ozet(['dov_kuru' => 36.5],
    [['id' => 1, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'safi' => 1800, 'net' => 1700, 'fiyat' => 1.2, 'tutar' => 2040], ['id' => 2, 'stok_ref' => 6, 'ambalaj_ref' => 8, 'safi' => 500, 'net' => 500, 'fiyat' => null, 'tutar' => null]],
    [['grubu' => 'A', 'urun_ref' => 5, 'tanim_ref' => 5, 'tutar' => 18000], ['grubu' => 'A', 'urun_ref' => 6, 'tanim_ref' => 6, 'tutar' => 6000], ['grubu' => 'B', 'urun_ref' => 5, 'tanim_ref' => 7, 'tutar' => 450],
     ['grubu' => 'C', 'urun_ref' => 5, 'tanim_ref' => 2, 'tutar' => 36], ['grubu' => 'C', 'urun_ref' => 6, 'tanim_ref' => 2, 'tutar' => 18], ['grubu' => 'D', 'urun_ref' => -1, 'tanim_ref' => -1, 'tutar' => 17250, 'fiyat_kaynak' => 'yok']]);
$beklenen1 = 18000 / 1800 + (450 + 36) / 1800 + 17250 / 2300;
ok('kg başı maliyet: SEBO MALIYET_FIYAT kuralı (TL ve döviz)', $yakin($oz['satir_maliyet'][1]['tl'], round($beklenen1, 4)) && $yakin($oz['satir_maliyet'][1]['doviz'], round($beklenen1 / 36.5, 4))
    && $yakin($oz['satir_maliyet'][2]['tl'], round(6000 / 500 + 18 / 500 + 17250 / 2300, 4)), json_encode($oz['satir_maliyet']));
ok('özet: satış TL = tutar × kur, kâr = satış TL − maliyet, eksik satış/maliyet sayıları', $oz['satis_tl'] === round(2040 * 36.5, 2) && $oz['maliyet'] === 41754.0
    && $oz['kar'] === round(2040 * 36.5 - 41754, 2) && $oz['eksik_satis'] === 1 && $oz['eksik_maliyet'] === 1 && $oz['grup']['D'] === 17250.0);
ok('özet: kur yoksa satış TL / kâr / satır dövizi boş', sfh_ozet(['dov_kuru' => null], [['id' => 1, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'safi' => 10, 'net' => 10, 'fiyat' => 1, 'tutar' => 10]], [])['kar'] === null);
ok('sayı girişi: TR (1.234,5) ve EN (1234.5); eksi / harf reddedilir', sfh_sayi('1.234,5', 'x') === 1234.5 && sfh_sayi('1234.5', 'x') === 1234.5 && sfh_sayi('', 'x') === null
    && (function (): bool { try { sfh_sayi('-1', 'x'); return false; } catch (InvalidArgumentException) { try { sfh_sayi('1a', 'x'); return false; } catch (InvalidArgumentException) { return true; } } })());
ok('A1.4 sfh_belirsiz_sayi: 1.250 / 15.000 / 1.234.567 belirsiz; 12.5 / 1250.75 / 1.250,50 / 1250 değil',
    sfh_belirsiz_sayi('1.250') && sfh_belirsiz_sayi('15.000') && sfh_belirsiz_sayi('1.234.567')
    && !sfh_belirsiz_sayi('12.5') && !sfh_belirsiz_sayi('1250.75') && !sfh_belirsiz_sayi('1.250,50') && !sfh_belirsiz_sayi('1250'));

echo "\n=== 3. Akış (kaydet ucu) ===\n";
$uc = static fn(array $post, array $s = []) => cari_t_istek($s + ['dosya' => 'sebo_fatura_hazirla_kaydet.php', 'post' => $post + ['csrf' => 'test-csrf-belirteci']]);
$sayfa = static fn(array $s = []) => cari_t_istek($s + ['dosya' => 'ihracat_maliyet.php']);   // v711: taslaklar İhracat ve Maliyet sayfasında
$kaydetBos = $db->prepare("DELETE FROM sebo_sync_state WHERE kapsam = 'maliyet'");
$kaydetBos->execute();
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => '508']);
ok('maliyet tanımları gelmeden taslak hazırlanamaz (köprü 1.7.0 uyarısı)', ($r['flash']['type'] ?? '') === 'error' && str_contains((string)$r['flash']['msg'], '1.7.0')
    && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari') === 0, json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
$db->prepare("INSERT INTO sebo_sync_state (kapsam, son_damga, kayit_say, ozet, guncelleme) VALUES ('maliyet', ?, 6, ?, ?)")
    ->execute([$simdi, json_encode(['recete' => 2, 'ortak' => 3, 'fiyat' => 5, 'fiyat_durum' => 'tamam', 'tarih' => $bugun]), $simdi]);
ok('GET → 405', $uc([], ['server' => ['REQUEST_METHOD' => 'GET']])['kod'] === 405);
ok('CSRF yanlış → 403', cari_t_istek(['dosya' => 'sebo_fatura_hazirla_kaydet.php', 'post' => ['islem' => 'olustur', 'yukleme_ref' => '508', 'csrf' => 'yanlis']])['kod'] === 403);
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => '508']);
$tid = (int)$tek('SELECT id FROM sebo_fatura_taslaklari WHERE yukleme_ref = 508');
ok('taslak hazırla: 303 → editör; 2 satır + 7 maliyet satırı', $tid > 0 && ($r['flash']['type'] ?? '') === 'success' && in_array('Location: ihracat_maliyet.php?taslak=' . $tid, $r['basliklar'], true)
    && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslak_satirlari WHERE taslak_id = ?', [$tid]) === 2 && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslak_maliyetleri WHERE taslak_id = ?', [$tid]) === 7,
    json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
$t = sfh_taslak_getir($db, $tid);
$b = $t['taslak'];
ok('başlık: cari, döviz kodu (son SEBO faturasından), kur (yüklemeden), yükleme özeti, toplamlar', (int)$b['cari_ref'] === 90 && $b['dov_kodu'] === 'USD' && (float)$b['dov_kuru'] === 36.5
    && $b['yukleme_hash'] === 'h508a' && (float)$b['palet'] === 3.0 && (float)$b['safi'] === 2300.0 && (float)$b['net'] === 2300.0 && $b['durum'] === 'taslak');
$s1 = $t['satirlar'][0];
$s2 = $t['satirlar'][1];
ok('satış: (5,7) son faturadan 1,1 → tutar 1800 × 1,1; (6,8) fiyatsız', (float)$s1['fiyat'] === 1.1 && (float)$s1['tutar'] === 1980.0 && $s1['fiyat_kaynak'] === 'son'
    && $s2['fiyat'] === null && $s2['tutar'] === null && $s2['fiyat_kaynak'] === 'yok' && (float)$b['tutar'] === 1980.0);
$mx = [];
foreach ($t['maliyet'] as $m) $mx[$m['grubu'] . '|' . $m['urun_ref'] . '|' . $m['stok_ref']] = $m;
ok('maliyet fiyatları: A5 SEBO 10 · A6 boş (hesaplanan yok) · B 2,5 · C boş · D 15000 + kg başı 1', (float)$mx['A|5|5']['fiyat'] === 10.0 && $mx['A|5|5']['fiyat_kaynak'] === 'sebo'
    && (float)$mx['A|6|6']['fiyat'] === 0.0 && $mx['A|6|6']['fiyat_kaynak'] === 'yok' && (float)$mx['B|5|41']['tutar'] === 450.0 && $mx['C|5|42']['fiyat_kaynak'] === 'yok'
    && (float)$mx['D|-1|60']['tutar'] === 15000.0 && (float)$mx['D|-1|61']['fiyat'] === 1.0 && (float)$mx['D|-1|61']['hesaplanan_fiyat'] === 1.0
    && (float)$b['maliyet_tutar'] === 18000.0 + 450 + 15000 + 2300, json_encode(array_map(fn($m) => [$m['fiyat'], $m['fiyat_kaynak']], $mx)));
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => '508']);
ok('aynı yükleme yeniden seçilince ikinci taslak yapılmaz, yarım kalan fatura açılır (SEBO gibi)', ($r['flash']['type'] ?? '') === 'success' && str_contains((string)$r['flash']['msg'], 'yarım kalan')
    && in_array('Location: ihracat_maliyet.php?taslak=' . $tid, $r['basliklar'], true) && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE yukleme_ref = 508') === 1,
    json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
foreach (['400' => 'kesilmiş', '510' => 'kesilmiş', '509' => 'iptal', '999' => 'aynada yok'] as $ref => $parca) {
    $r = $uc(['islem' => 'olustur', 'yukleme_ref' => $ref]);
    ok("yükleme $ref reddedilir ($parca)", ($r['flash']['type'] ?? '') === 'error' && str_contains((string)$r['flash']['msg'], $parca), (string)($r['flash']['msg'] ?? ''));
}
$i1 = (int)$s1['id'];
$i2 = (int)$s2['id'];
$mA6 = (int)$mx['A|6|6']['id'];
$mC5 = (int)$mx['C|5|42']['id'];
$mD60 = (int)$mx['D|-1|60']['id'];
$mA5 = (int)$mx['A|5|5']['id'];
$damga = static fn(): string => sfh_taslak_damga(sfh_taslak_getir($db, $tid));
$post = ['islem' => 'kaydet', 'id' => (string)$tid, 'tarih' => $bugun, 'dov_kuru' => '36,8', 'aciklama' => 'ilk sevkiyat',
    'fire' => [$i1 => '100', $i2 => '0'], 'fiyat' => [$i1 => '1,1', $i2 => '1,25'], 'tutar' => [$i1 => '2.000,00', $i2 => ''], 'tutar_elle' => [$i1 => '1', $i2 => '0'],
    'mfiyat' => [$mC5 => '3'], 'mtutar' => [$mA6 => '6500'], 'mtutar_elle' => [$mA6 => '1'], 'mmiktar' => [$mD60 => '2', $mA5 => '999', $mC5 => '77']];
$r = $uc($post + ['damga' => $damga()]);
$t = sfh_taslak_getir($db, $tid);
$mx = [];
foreach ($t['maliyet'] as $m) $mx[$m['grubu'] . '|' . $m['urun_ref'] . '|' . $m['stok_ref']] = $m;
ok('kaydet: fire → net; tutar elle → fiyat = tutar ÷ net (4 hane); fiyat elle → tutar', ($r['flash']['type'] ?? '') === 'success'
    && (float)$t['satirlar'][0]['net'] === 1700.0 && (float)$t['satirlar'][0]['tutar'] === 2000.0 && $yakin($t['satirlar'][0]['fiyat'], round(2000 / 1700, 4))
    && $t['satirlar'][0]['fiyat_kaynak'] === 'elle' && (float)$t['satirlar'][1]['tutar'] === 625.0 && $t['satirlar'][1]['fiyat_kaynak'] === 'elle', json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
ok('kaydet: maliyet fiyatı/tutarı elle; A ve D miktarı değişir (SEBO gibi), B/C miktarı DEĞİŞMEZ; yalnız fiyatı değişen "elle"', (float)$mx['A|6|6']['fiyat'] === 13.0 && $mx['A|6|6']['fiyat_kaynak'] === 'elle'
    && (float)$mx['C|5|42']['tutar'] === 6.0 && (float)$mx['D|-1|60']['miktar'] === 2.0 && (float)$mx['D|-1|60']['tutar'] === 30000.0 && $mx['D|-1|60']['fiyat_kaynak'] === 'sebo'
    && (float)$mx['A|5|5']['miktar'] === 999.0 && (float)$mx['A|5|5']['tutar'] === 9990.0 && (float)$mx['C|5|42']['miktar'] === 2.0);
ok('kaydet: başlık (kur, açıklama BÜYÜK HARF) + toplamlar güncellendi', (float)$t['taslak']['dov_kuru'] === 36.8 && $t['taslak']['aciklama'] === 'İLK SEVKİYAT'
    && (float)$t['taslak']['tutar'] === 2625.0 && (float)$t['taslak']['fire'] === 100.0 && (float)$t['taslak']['net'] === 2200.0
    && (float)$t['taslak']['maliyet_tutar'] === 9990.0 + 6500 + 450 + 6 + 30000 + 2300);
ok('audit: oluştur + güncelle kaydı', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_fatura_hazirla' AND record_id = ?", [$tid]) >= 2);
// v741: boş kutu "girilmemiş", yazılan 0 "bilerek sıfır"; hiç gelmeyen kutu kayıtlı hâlini korur
$mSatir = static fn(int $mid): array => $db->query("SELECT fiyat, tutar, fiyat_kaynak FROM sebo_fatura_taslak_maliyetleri WHERE id = $mid")->fetch(PDO::FETCH_ASSOC);
$mC6 = (int)$mx['C|6|42']['id'];
$ilkC6 = $mSatir($mC6);
$uc(array_replace($post, ['mfiyat' => [$mC5 => '3', $mC6 => '0']]) + ['damga' => $damga()]);
$sifir = $mSatir($mC6);
$uc(array_replace($post, ['mfiyat' => [$mC5 => '', $mC6 => '']]) + ['damga' => $damga()]);
$bosC5 = $mSatir($mC5);
$bosC6 = $mSatir($mC6);
$uc(array_replace($post, ['mfiyat' => [$mA5 => '10']]) + ['damga' => $damga()]);
$gelmeyen = $mSatir($mC5);
$uc(array_replace($post, ['mtutar' => [$mA6 => ''], 'mtutar_elle' => [$mA6 => '1']]) + ['damga' => $damga()]);
$bosTutar = $mSatir($mA6);
$uc($post + ['damga' => $damga()]);
ok('boş maliyet kutusu "girilmemiş" kalır, yazılan 0 geçerli fiyattır, gelmeyen kutu değişmez, boş tutar da boş sayılır',
    $ilkC6['fiyat_kaynak'] === 'yok' && $sifir['fiyat_kaynak'] === 'elle' && (float)$sifir['fiyat'] === 0.0
    && $bosC5['fiyat_kaynak'] === 'yok' && (float)$bosC5['tutar'] === 0.0 && $bosC6['fiyat_kaynak'] === 'yok' && $gelmeyen['fiyat_kaynak'] === 'yok'
    && $bosTutar['fiyat_kaynak'] === 'yok' && (float)$bosTutar['tutar'] === 0.0 && $mSatir($mC5)['fiyat_kaynak'] === 'elle' && (float)$mSatir($mA6)['fiyat'] === 13.0,
    json_encode([$ilkC6, $sifir, $bosC5, $bosC6, $gelmeyen, $bosTutar]));
$oncekiTutar = (float)$tek('SELECT tutar FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]);
$sid = 'sfh' . getmypid();
foreach (['fire' => [$i1 => '5000'], 'fiyat' => [$i2 => '-1'], 'dov_kuru' => '0', 'tarih' => '2026-02-30'] as $alan => $deger) {
    $r = $uc(array_replace($post, [$alan => $deger]) + ['damga' => $damga()], ['sid' => $sid]);
    ok("doğrulama: geçersiz $alan reddedilir, hiçbir şey değişmez", ($r['flash']['type'] ?? '') === 'error' && (float)$tek('SELECT tutar FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === $oncekiTutar,
        (string)($r['flash']['msg'] ?? ''));
}
// A1.4: belirsiz yazım ("1.250") reddedilir, hiçbir şey yazılmaz; kayıtlı fiyatı 1.125 olan taslak dokunulmadan kaydedilebilir
$rBel = $uc(array_replace($post, ['fiyat' => [$i1 => '1,1', $i2 => '1.250']]) + ['damga' => $damga()], ['sid' => $sid]);
ok('A1.4 belirsiz sayı ("1.250"): reddedilir, hiçbir şey yazılmaz', ($rBel['flash']['type'] ?? '') === 'error'
    && str_contains((string)($rBel['flash']['msg'] ?? ''), 'iki türlü okunabilir')
    && str_contains((string)($rBel['flash']['msg'] ?? ''), '1250 ya da 1,25')
    && (float)$tek('SELECT tutar FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === $oncekiTutar, (string)($rBel['flash']['msg'] ?? ''));
$db->prepare('UPDATE sebo_fatura_taslak_satirlari SET fiyat = 1.125 WHERE id = ?')->execute([$i2]);
$postDokunmadan = array_replace($post, ['fiyat' => [$i1 => '1,1']]);   // $i2 gönderilmedi → DB yedek değeri 1.125 kullanılır
$rDok = $uc($postDokunmadan + ['damga' => $damga()]);
ok('A1.4 kayıtlı fiyatı 1.125 olan taslak dokunulmadan kaydedilebilir (DB yedek değerine belirsiz denetimi çalışmaz)',
    ($rDok['flash']['type'] ?? '') === 'success' && abs((float)$tek('SELECT fiyat FROM sebo_fatura_taslak_satirlari WHERE id = ?', [$i2]) - 1.125) < 0.0001,
    json_encode($rDok['flash'], JSON_UNESCAPED_UNICODE));
// $post ile eski değerlere geri döndür ki aşağıdaki testler aynı beklentiyle sürsün
$uc($post + ['damga' => $damga()]);

// A3.1: Eşzamanlı düzenleme koruması (damga)
$d1 = $damga();
ok('A3.1 damga kararlı: aynı içerik aynı damgayı üretir', strlen($d1) === 32 && $d1 === $damga());
$rBosDamga = $uc($post);   // damga hiç gönderilmedi
ok('A3.1 damgasız kayıt reddedilir', ($rBosDamga['flash']['type'] ?? '') === 'error' && str_contains((string)($rBosDamga['flash']['msg'] ?? ''), 'değişti'));
$rA = $uc(array_replace($post, ['aciklama' => 'BASKA KISI']) + ['damga' => $d1]);
ok('A3.1 kullanıcı A güncel damgayla kaydeder', ($rA['flash']['type'] ?? '') === 'success' && $tek('SELECT aciklama FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'BASKA KISI');
$sidCak = 'sfhcak' . getmypid();
$rB = $uc(array_replace($post, ['aciklama' => 'BENIM NOTUM']) + ['damga' => $d1], ['sid' => $sidCak]);
ok('A3.1 kullanıcı B eski damgayla reddedilir, DB değişmez', ($rB['flash']['type'] ?? '') === 'error'
    && str_contains((string)($rB['flash']['msg'] ?? ''), 'değişti')
    && $tek('SELECT aciklama FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'BASKA KISI', (string)($rB['flash']['msg'] ?? ''));
$rCakSayfa = $sayfa(['get' => ['taslak' => (string)$tid], 'sid' => $sidCak]);
ok('A3.1 çakışma sonrası form: yazılan korunur, "kayıtlı:" ipucu + "Son hâli yükle" + data-sfh-kirli="1" görünür',
    str_contains($rCakSayfa['govde'], 'Taslak başka biri tarafından değiştirildi')
    && str_contains($rCakSayfa['govde'], 'Son hâli yükle')
    && str_contains($rCakSayfa['govde'], 'value="BENIM NOTUM"')
    && str_contains($rCakSayfa['govde'], 'kayıtlı: BASKA KISI')
    && str_contains($rCakSayfa['govde'], 'data-sfh-kirli="1"'));
$rB2 = $uc(array_replace($post, ['aciklama' => 'ilk sevkiyat']) + ['damga' => $damga()]);
ok('A3.1 ikinci Kaydet (yeni damgayla) bilerek üzerine yazar (K7)', ($rB2['flash']['type'] ?? '') === 'success' && $tek('SELECT aciklama FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'İLK SEVKİYAT');

// A3.6: Açıklama 100 karakter sınırı (mevcut uzun açıklama dokunulmazsa korunur; değiştirilip >100 yazılırsa reddedilir)
$uzunAciklama = str_repeat('A', 120);
$db->prepare('UPDATE sebo_fatura_taslaklari SET aciklama = ? WHERE id = ?')->execute([$uzunAciklama, $tid]);
$rUzunKoru = $uc(array_replace($post, ['aciklama' => $uzunAciklama]) + ['damga' => $damga()]);
ok('A3.6 mevcut >100 karakter açıklama dokunulmadan kaydedilebilir, sessizce kesilmez', ($rUzunKoru['flash']['type'] ?? '') === 'success'
    && $tek('SELECT aciklama FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === $uzunAciklama, (string)($rUzunKoru['flash']['msg'] ?? ''));
$rUzunRed = $uc(array_replace($post, ['aciklama' => str_repeat('B', 105)]) + ['damga' => $damga()]);
ok('A3.6 değiştirilip >100 karakter yazılan açıklama reddedilir', ($rUzunRed['flash']['type'] ?? '') === 'error'
    && str_contains((string)($rUzunRed['flash']['msg'] ?? ''), 'en fazla 100 karakter')
    && $tek('SELECT aciklama FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === $uzunAciklama, (string)($rUzunRed['flash']['msg'] ?? ''));
$uc($post + ['damga' => $damga()]);

$r = $uc(array_replace($post, ['fire' => [$i1 => '5000', $i2 => '0']]) + ['damga' => $damga()], ['sid' => $sid]);
$r = $sayfa(['get' => ['taslak' => (string)$tid], 'sid' => $sid]);
ok('doğrulama hatasından sonra form yazılanlarla bir kez yeniden dolar', str_contains($r['govde'], 'name="fire[' . $i1 . ']" data-sfh="fire" aria-label="Fire" value="5000"'), (string)$r['hata']);
// Yükleme SEBO'da değişti: (6,8) satırına bir palet daha
$ykd->execute([5084, 508, 4, 6, 8, 10, 104, 4, 100]);
$db->exec("UPDATE sebo_yukleme_fisleri SET ozet_hash = 'h508b' WHERE sebo_ref = 508");
$r = $uc($post + ['damga' => $damga()]);
ok('kaydet: kimlikler sabit kalır (ikinci kayıt aynı formla çalışır)', ($r['flash']['type'] ?? '') === 'success', (string)($r['flash']['msg'] ?? ''));
ok('yükleme değişti algılanır', sfh_taslak_yukleme_durumu($db, sfh_taslak_getir($db, $tid)['taslak'])['degisti'] === true);
$r = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('editör: "Araç yüklemesi değişti" uyarısı + A3.3–A3.6 ekran elemanları',
    str_contains($r['govde'], 'Araç yüklemesi değişti')
    && str_contains($r['govde'], 'id="imTaslakBar"')
    && !str_contains($r['govde'], 'class="im-kaydet"')
    && str_contains($r['govde'], 'araç yüklemesinden gelir')
    && str_contains($r['govde'], '<th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Net KG</th>')
    && str_contains($r['govde'], '<th class="sayi">Satır K/Z</th>') && str_contains($r['govde'], '<dt>Brüt KG</dt>') === false && str_contains($r['govde'], '<span>Brüt KG</span>')
    && str_contains($r['govde'], 'im-kaynak-alt')
    && str_contains($r['govde'], 'data-sfh-aciklama-sayac'), (string)$r['hata']);
$r = $uc(['islem' => 'yenile', 'id' => (string)$tid]);
$t = sfh_taslak_getir($db, $tid);
$mx = [];
foreach ($t['maliyet'] as $m) $mx[$m['grubu'] . '|' . $m['urun_ref'] . '|' . $m['stok_ref']] = $m;
ok('yeniden hesapla: miktarlar güncel (palet 4, (6,8) safi 600, C6 = 2); fire + elle fiyatlar KORUNDU', ($r['flash']['type'] ?? '') === 'success'
    && (float)$t['taslak']['palet'] === 4.0 && (float)$t['satirlar'][1]['safi'] === 600.0 && (float)$t['satirlar'][0]['fire'] === 100.0
    && $yakin($t['satirlar'][0]['fiyat'], round(2000 / 1700, 4)) && (float)$t['satirlar'][1]['fiyat'] === 1.25 && (float)$t['satirlar'][1]['tutar'] === 750.0
    && (float)$mx['C|6|42']['miktar'] === 2.0 && (float)$mx['A|6|6']['fiyat'] === 13.0 && (float)$mx['D|-1|61']['miktar'] === 2400.0
    && $t['taslak']['yukleme_hash'] === 'h508b' && !sfh_taslak_yukleme_durumu($db, $t['taslak'])['degisti'], json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
$r = $uc(['islem' => 'fiyat_oner', 'id' => (string)$tid]);
$t = sfh_taslak_getir($db, $tid);
$mx = [];
foreach ($t['maliyet'] as $m) $mx[$m['grubu'] . '|' . $m['urun_ref'] . '|' . $m['stok_ref']] = $m;
$r2 = $uc($post + ['damga' => $damga()]);
ok('yeniden hesaplamadan önce açılmış ESKİ form reddedilir (sessizce yok sayılmaz)', ($r2['flash']['type'] ?? '') === 'error' && str_contains((string)$r2['flash']['msg'], 'yeniden hesaplandı'), (string)($r2['flash']['msg'] ?? ''));
ok('maliyet fiyatlarını yeniden öner: elle maliyet fiyatları öneriye döner; satış fiyatı + fire korunur', ($r['flash']['type'] ?? '') === 'success'
    && (float)$mx['A|6|6']['fiyat'] === 0.0 && $mx['A|6|6']['fiyat_kaynak'] === 'yok' && $mx['C|5|42']['fiyat_kaynak'] === 'yok'
    && (float)$t['satirlar'][1]['fiyat'] === 1.25 && (float)$t['satirlar'][0]['fire'] === 100.0);

echo "\n=== 3b. Kaydet SEBO'ya da yazar / iptal (kuyruk) ===\n";
require_once $ROOT . '/config/sebo_fatura_yaz.php';
require_once $ROOT . '/config/ihracat_maliyet_core.php';
$db->exec('UPDATE sebo_yukleme_fisleri SET sube_ref = 1 WHERE sebo_ref = 508');
// Ekrandaki form gibi kaydet: taslağın kayıtlı değerleri + $ustune
$kaydet = static function (int $id, array $ustune = []) use ($uc, $db): array {
    $x = sfh_taslak_getir($db, $id);
    $g = ['islem' => 'kaydet', 'id' => (string)$id, 'damga' => sfh_taslak_damga($x), 'tarih' => (string)$x['taslak']['tarih'], 'dov_kuru' => (string)$x['taslak']['dov_kuru'], 'aciklama' => (string)$x['taslak']['aciklama']];
    foreach ($x['satirlar'] as $s) $g['fiyat'][(int)$s['id']] = $s['fiyat'] === null ? '' : str_replace('.', ',', (string)$s['fiyat']);
    return $uc($ustune + $g);
};
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil, created_at) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1, ?)", [$simdi]);
$r = $kaydet($tid);
ok('ayar kapalıyken kaydet yalnız bizde kaydeder (varsayılan kapalı)', ($r['flash']['type'] ?? '') === 'success' && str_contains((string)$r['flash']['msg'], 'kapalı') && (int)$tek('SELECT COUNT(*) FROM sebo_duzeltmeler') === 0, json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
foreach (['ihracat_fatura_oto' => '1', 'duzeltme_acik' => '1', 'hedef_db' => 'DENEME.FDB'] as $k => $v) $sql('INSERT OR REPLACE INTO sebo_gonderim_ayar (anahtar, deger) VALUES (?, ?)', [$k, $v]);
$r = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('ayrı "SEBO\'ya gönder" düğmesi ve "SEBO\'ya yazılır" notu yok', !str_contains($r['govde'], 'value="sebo_gonder"') && !str_contains($r['govde'], 'Kaydedince SEBO') && !str_contains($r['govde'], 'SEBO\'ya yazılır'), (string)$r['hata']);
ok('eski gönder işlemi uçta da yok', ($uc(['islem' => 'sebo_gonder', 'id' => (string)$tid])['flash']['msg'] ?? '') === 'Bilinmeyen işlem.' && (int)$tek('SELECT COUNT(*) FROM sebo_duzeltmeler') === 0);
// Fix 4: fiyatı boş, tutarı dolu satır SEBO'ya gönderilemez (sfh_ozet()['eksik_satis'] gevşemez)
$eskiFiyat0 = $t['satirlar'][0]['fiyat'];
$db->prepare('UPDATE sebo_fatura_taslak_satirlari SET fiyat = NULL, tutar = 500 WHERE id = ?')->execute([(int)$t['satirlar'][0]['id']]);
$tFiyatBos = sfh_taslak_getir($db, $tid);
$ozFiyatBos = sfh_ozet($tFiyatBos['taslak'], $tFiyatBos['satirlar'], $tFiyatBos['maliyet']);
$rFiyatBos = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('Fix 4: fiyatı boş, tutarı dolu satır SEBO\'ya gönderilemez (eksik_satis=1, fiyatsiz_satir=0); nedeni kaydın üstünde durur',
    $ozFiyatBos['eksik_satis'] === 1 && $ozFiyatBos['fiyatsiz_satir'] === 0
    && str_contains($rFiyatBos['govde'], 'Satış fiyatı girilmemiş satır var.') && !str_contains($rFiyatBos['govde'], 'Kaydedince SEBO')
    && (int)$tek('SELECT COUNT(*) FROM sebo_duzeltmeler') === 0,
    (string)$rFiyatBos['hata']);
$db->prepare('UPDATE sebo_fatura_taslak_satirlari SET fiyat = ?, tutar = ? WHERE id = ?')->execute([$eskiFiyat0, $t['satirlar'][0]['tutar'], (int)$t['satirlar'][0]['id']]);
$r = $kaydet($tid, ['notlar' => 'DENEME NOTU']);
ok('SEBO\'ya gitmeyen dolu alan adıyla söylenir', !sebo_taslak_ek2_hazir($db) || str_contains((string)($r['flash']['msg'] ?? ''), 'Notlar SEBO\'ya gitmez'), json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
$q = $sql("SELECT * FROM sebo_duzeltmeler WHERE modul = 'ihracat_fatura'")->fetchAll(PDO::FETCH_ASSOC);
$y = json_decode((string)($q[0]['gonderim_yuku'] ?? ''), true) ?: [];
ok('kaydet: kuyrukta tek iş, taslak "gidiyor"', ($r['flash']['type'] ?? '') === 'success' && count($q) === 1 && (int)$q[0]['hedef_ref'] === -$tid && $tek('SELECT durum FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'gidiyor',
    json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
ok('yük: iki satır, palet listesi "tanım;palet", maliyet satırları, şube ve yükleme', count($y['satirlar'] ?? []) === 2 && $y['satirlar'][0]['palet_refleri'] === '2;4' && count($y['maliyet']) === 7
    && $y['fis']['sube_ref'] === 1 && $y['fis']['yukleme_ref'] === 508 && $y['user_name'] === 'SEBOKUL1', json_encode($y['satirlar'] ?? null));
$r = $uc(['islem' => 'sil', 'id' => (string)$tid]);
ok('gönderilen taslak silinemez / yeniden gönderilemez', ($r['flash']['type'] ?? '') === 'error' && ($kaydet($tid)['flash']['type'] ?? '') === 'error');
$sql("UPDATE sebo_duzeltmeler SET durum = 'gonderim_hatasi', son_mesaj = 'deneme' WHERE id = ?", [$q[0]['id']]);
$sql('UPDATE sebo_sync_jobs SET durum = ? WHERE id = ?', [SeboIsDurumu::IPTAL, $q[0]['son_is_id']]);
sfy_sonuc($db, (int)$q[0]['id']);
ok('yazılamazsa taslak yeniden düzenlenebilir', $tek('SELECT durum FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'taslak');
$kaydet($tid);
$g = $sql("SELECT * FROM sebo_duzeltmeler WHERE modul = 'ihracat_fatura' ORDER BY id DESC LIMIT 1")->fetchAll(PDO::FETCH_ASSOC)[0];
$sql("UPDATE sebo_duzeltmeler SET durum = 'gonderim_hatasi' WHERE id = ?", [$g['id']]);
$sql("UPDATE sebo_sync_jobs SET durum = ? WHERE id = ?", [SeboIsDurumu::TEKRAR_DENE, $g['son_is_id']]);
sfy_sonuc($db, (int)$g['id']);
ok('yeniden denenecek hata: taslak "gidiyor" kalır (düzenlenemez)', $tek('SELECT durum FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'gidiyor');
$sql("UPDATE sebo_duzeltmeler SET durum = 'esitlendi', sebo_ref = 600 WHERE id = ?", [$g['id']]);
sfy_sonuc($db, (int)$g['id']);
ok('yazıldı: taslak "gonderildi"; düzeltme taslağı sanılmaz (sebo_ref boş)', $tek('SELECT durum FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'gonderildi' && !(int)$tek('SELECT sebo_ref FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]));
$g = $sayfa(['get' => ['ref' => '600']])['govde'];
$yer = array_map(static fn(string $x) => strpos($g, $x), ['im-yazdir-menu', 'class="sebo-satir-form im-iptal"', '>Düzenle</button>']);
ok('v774: "Faturayı iptal et" solda, Yazdır ile Düzenle arasında (✕ altında yıkıcı düğme yok)', !in_array(false, $yer, true) && $yer[0] < $yer[1] && $yer[1] < $yer[2]
    && str_contains($g, '>Faturayı iptal et</button>') && !str_contains($g, 'im-sagda im-iptal'), json_encode($yer));
$onceIs = (int)$tek("SELECT COUNT(*) FROM sebo_duzeltmeler WHERE modul = 'ihracat_fatura'");
$r = $uc(['islem' => 'sebo_iptal', 'fatura_ref' => '600']);
ok('v774: onaysız iptal reddedilir, kuyruğa iş girmez', ($r['flash']['type'] ?? '') === 'error' && str_contains((string)($r['flash']['message'] ?? $r['flash']['msg'] ?? json_encode($r['flash'], JSON_UNESCAPED_UNICODE)), 'onayla')
    && (int)$tek("SELECT COUNT(*) FROM sebo_duzeltmeler WHERE modul = 'ihracat_fatura'") === $onceIs, json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
ok('v774: iptal formu sorusunu ve faturanın numarasını taşır; soran betik fatura sayfasında yüklü', str_contains($g, 'data-onay-baslik="Fatura IF-600 iptal edilsin mi?"') && str_contains($g, 'assets/ihracat_maliyet.js')
    && str_contains((string)file_get_contents(__DIR__ . '/../assets/ihracat_maliyet.js'), "form[data-onay]"));
$r = $uc(['islem' => 'sebo_iptal', 'fatura_ref' => '600', 'onay' => '1']);
$q = $sql("SELECT * FROM sebo_duzeltmeler WHERE modul = 'ihracat_fatura' AND hedef_ref = 600")->fetchAll(PDO::FETCH_ASSOC);
ok('iptal: kuyrukta iptal işi', ($r['flash']['type'] ?? '') === 'success' && count($q) === 1 && (json_decode((string)$q[0]['gonderim_yuku'], true)['islem'] ?? '') === 'iptal', json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
ok('bekleyen iptal varken ikinci iptal kuyruğa girmez', ($uc(['islem' => 'sebo_iptal', 'fatura_ref' => '600', 'onay' => '1'])['flash']['type'] ?? '') === 'error');
$sql("UPDATE sebo_duzeltmeler SET durum = 'esitlendi' WHERE hedef_ref = 600", []);
sfy_sonuc($db, (int)$q[0]['id']);
ok('iptal yazılınca gönderilen taslak yeniden düzenlenebilir', $tek('SELECT durum FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) === 'taslak');

echo "\n=== 3c. Geri al (v779): iptal edilen fatura yeni numarayla yeniden kesilir ===\n";
$isler = static fn(): int => (int)$tek('SELECT COUNT(*) FROM sebo_duzeltmeler');
$yazildi = static function (int $yeniRef) use ($sql, $tek, $db): void {   // köprü son işi SEBO'ya yazdı
    $son = (int)$tek('SELECT MAX(id) FROM sebo_duzeltmeler');
    $sql("UPDATE sebo_duzeltmeler SET durum = 'esitlendi', sebo_ref = ? WHERE id = ?", [$yeniRef, $son]);
    $sql('UPDATE sebo_sync_jobs SET durum = ?', [SeboIsDurumu::BASARILI]);
    sfy_sonuc($db, $son);
};
$mesaj = static fn(array $r): string => (string)($r['flash']['msg'] ?? '');
$n0 = $isler();
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '600', 'onay' => '1']);
ok('iptal olmayan fatura geri alınamaz', str_contains($mesaj($r), 'iptal değil') && $isler() === $n0, $mesaj($r));
$sql('UPDATE sebo_ihracat_faturalari SET iptal = 1 WHERE sebo_ref = 600');
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '600', 'onay' => '1']);
ok('iptali hâlâ süren fatura beklenir', str_contains($mesaj($r), 'iptali henüz') && $isler() === $n0, $mesaj($r));
$sql('UPDATE sebo_sync_jobs SET durum = ?', [SeboIsDurumu::BASARILI]);
$g = $sayfa(['get' => ['ref' => '600']])['govde'];
ok('iptal faturada "Geri al" düğmesi sorusuyla durur; Faturayı iptal et ve Düzenle yok', str_contains($g, 'value="geri_al"') && str_contains($g, 'data-onay-baslik="Fatura IF-600 geri alınsın mı?"')
    && !str_contains($g, 'value="sebo_iptal"') && !str_contains($g, 'value="duzelt"'));
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '600']);
ok('onaysız geri alma reddedilir', str_contains($mesaj($r), 'onayla') && $isler() === $n0, $mesaj($r));
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '600', 'onay' => '1']);
ok('taslak iptal edilenle aynı değilse kesilmez: taslak açılır, fark söylenir', in_array('Location: ihracat_maliyet.php?taslak=' . $tid, $r['basliklar'], true) && str_contains($mesaj($r), 'satış tutarı 110,00 yerine') && $isler() === $n0, $mesaj($r) . json_encode($r['basliklar']));
// Fatura bu taslaktan kesilmiş gibi: başlık taslakla aynı, yüklemenin özeti iptalle değişmiş
$esit = static function (int $ref, int $id) use ($db, $sql): void {
    $x = sfh_taslak_getir($db, $id);
    $c = static fn(array $l, string $k): float => array_sum(array_map(static fn(array $q): float => (float)$q[$k], $l));
    $sql('UPDATE sebo_ihracat_faturalari SET tarih = ?, cari_ref = ?, dov_ref = ?, dov_kuru = ?, adet = ?, safi = ?, fire = ?, net = ?, tutar = ?, maliyet_tutar = ?, kdv_orani = ? WHERE sebo_ref = ?',
        [$x['taslak']['tarih'], $x['taslak']['cari_ref'], $x['taslak']['dov_ref'], $x['taslak']['dov_kuru'], $c($x['satirlar'], 'adet'), $c($x['satirlar'], 'safi'), $c($x['satirlar'], 'fire'), $c($x['satirlar'], 'net'), $c($x['satirlar'], 'tutar'), $c($x['maliyet'], 'tutar'), im_taslak_kdv_orani($db, $x['taslak']) ?? 0, $ref]);
};
$f600 = $sql('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = 600')->fetchAll(PDO::FETCH_ASSOC)[0];
$h508 = (string)$tek('SELECT ozet_hash FROM sebo_yukleme_fisleri WHERE sebo_ref = 508');
$esit(600, $tid);
$sql("UPDATE sebo_yukleme_fisleri SET ozet_hash = 'iptalsonrasi', ftr_ref = 600 WHERE sebo_ref = 508");
$onceki = sfh_taslak_getir($db, $tid);
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '600', 'onay' => '1']);
$q = $sql('SELECT * FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1')->fetchAll(PDO::FETCH_ASSOC)[0];
$yk2 = json_decode((string)$q['gonderim_yuku'], true);
$x = sfh_taslak_getir($db, $tid);
ok('birebir aynıysa doğrudan yeniden kesilir: "ekle" işi, aynı yükleme, fiyatlar değişmez', $isler() === $n0 + 1 && $yk2['islem'] === 'ekle' && (int)$q['hedef_ref'] === -$tid && $yk2['fis']['yukleme_ref'] === 508
    && $x['taslak']['durum'] === 'gidiyor' && array_column($x['maliyet'], 'fiyat') === array_column($onceki['maliyet'], 'fiyat') && str_contains($mesaj($r), 'geri alınıyor'), $mesaj($r) . $r['hata']);
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '600', 'onay' => '1']);
$g = $sayfa(['get' => ['ref' => '600']])['govde'];
ok('sürerken ikinci kez geri alınmaz; faturada "geri alınıyor" yazar', $isler() === $n0 + 1 && str_contains($mesaj($r), 'zaten geri alınıyor') && str_contains($g, 'Fatura geri alınıyor') && !str_contains($g, 'value="geri_al"'), $mesaj($r));
$yazildi(690);
$g = $sayfa(['get' => ['ref' => '600']])['govde'];
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '600', 'onay' => '1']);
ok('yazılınca eski kayıt "geri alındı" der, yeniden geri alınamaz', str_contains($g, 'Bu fatura geri alındı') && !str_contains($g, 'value="geri_al"') && str_contains($mesaj($r), 'zaten geri alınmış') && $isler() === $n0 + 1, $mesaj($r));
$sql("UPDATE sebo_fatura_taslaklari SET durum = 'taslak', yukleme_hash = ? WHERE id = ?", [$onceki['taslak']['yukleme_hash'], $tid]);
sfh_taslak_yuklemeleri_yaz($db, $tid, [508 => (string)$onceki['taslak']['yukleme_hash']], sfh_satirlara_yukleme($onceki['satirlar'], [['yukleme_ref' => 508, 'ilk' => null, 'son' => null]]));
$sql('UPDATE sebo_yukleme_fisleri SET ozet_hash = ?, ftr_ref = NULL WHERE sebo_ref = 508', [$h508]);

// SEBO'da kesilmiş fatura: satırları aynada duruyorsa onlardan, silinmişse aynı miktarlı yüklemeden kurulur
$yk->execute([520, $dun, 'AY-520', 1, 100, 1040, 40, 1000, '06 TST 520', 36.0, null, 0, 'h520', $simdi, $simdi, $simdi]);
$ykd->execute([5201, 520, 1, 5, 7, 100, 1040, 40, 1000]);
$sql('UPDATE sebo_yukleme_fisleri SET sube_ref = 1 WHERE sebo_ref = 520');
$f->execute([620, $dun, 'IF-620', 1500, 12000, $simdi, $simdi, $simdi]);
$sql('UPDATE sebo_ihracat_faturalari SET iptal = 1, palet = 1, adet = 100, safi = 1000, fire = 0, net = 1000, kdv_orani = 1 WHERE sebo_ref = 620');
$db->exec("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, darali, dara, safi, fire, net, fiyat, tutar, yukleme_ref) VALUES (6201, 620, 1, 5, 7, 1, 100, 1040, 40, 1000, 0, 1000, 1.5, 1500, 520)");
$fm->execute([6201, 620, 'A', 5, 5, 5, 1000, 12, 12000]);
$n1 = $isler();
$g = $sayfa(['get' => ['ref' => '620']])['govde'];
ok('iptal faturanın saklanan satırları "iptalden önceki hâli" diye görünür', str_contains($g, 'iptalden önceki hâli') && str_contains($g, 'value="geri_al"'));
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '620', 'onay' => '1']);
$q = $sql('SELECT * FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1')->fetchAll(PDO::FETCH_ASSOC)[0];
$yk2 = json_decode((string)$q['gonderim_yuku'], true);
ok('saklanan satırlardan: aynı satış, maliyet ve KDV ile yeni fatura işi', $isler() === $n1 + 1 && $yk2['islem'] === 'ekle' && (float)$yk2['satirlar'][0]['tutar'] === 1500.0 && (float)$yk2['maliyet'][0]['tutar'] === 12000.0 && $yk2['fis']['kdv_orani'] === 1 && $yk2['fis']['yukleme_ref'] === 520,
    $mesaj($r) . $r['hata'] . json_encode($yk2, JSON_UNESCAPED_UNICODE));
$t620 = -(int)$q['hedef_ref'];
ok('kurulan taslak düzeltme değil, yeni fatura taslağı', $tek('SELECT sebo_ref FROM sebo_fatura_taslaklari WHERE id = ?', [$t620]) === null);
$sil620 = static function (int $id) use ($sql, $db): void {
    foreach (array_merge(['sebo_fatura_taslak_satirlari', 'sebo_fatura_taslak_maliyetleri'], sfh_taslak_ek_tablolari($db)) as $tb) $sql("DELETE FROM $tb WHERE taslak_id = ?", [$id]);
    $sql('DELETE FROM sebo_fatura_taslaklari WHERE id = ?', [$id]);
    $sql('DELETE FROM sebo_duzeltmeler WHERE hedef_ref = ?', [-$id]);
};
$sil620($t620);
// Satırları iptalde silinmiş (v779'dan önceki iptaller): yükleme miktarlardan bulunur
$sql('DELETE FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = 620');
$sql('DELETE FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = 620');
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '620', 'onay' => '1']);
$t620 = (int)$tek('SELECT id FROM sebo_fatura_taslaklari WHERE yukleme_ref = 520');
$x = $t620 > 0 ? sfh_taslak_getir($db, $t620) : null;
ok('satırları silinmiş fatura aynı miktarlı yüklemeden kurulur: satış tutarı, fiyat, tarih, kur ve KDV faturadan', $x !== null && (float)$x['satirlar'][0]['tutar'] === 1500.0 && (float)$x['satirlar'][0]['fiyat'] === 1.5
    && $x['taslak']['tarih'] === $dun && (float)$x['taslak']['dov_kuru'] === 36.0 && (int)im_taslak_kdv_orani($db, $x['taslak']) === 1, $mesaj($r) . $r['hata']);
ok('maliyeti iptal edilenle tutmuyorsa kesilmez, kontrol için açılır', str_contains($mesaj($r), 'maliyet 12.000,00 yerine') && in_array('Location: ihracat_maliyet.php?taslak=' . $t620, $r['basliklar'], true) && $isler() === $n1, $mesaj($r));
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '620', 'onay' => '1']);
ok('yeniden basınca aynı taslak açılır', in_array('Location: ihracat_maliyet.php?taslak=' . $t620, $r['basliklar'], true), $mesaj($r));
$sil620($t620);
$sql('UPDATE sebo_yukleme_fisleri SET adet = 99 WHERE sebo_ref = 520');
ok('yüklemesi bulunamayan fatura için ne yapılacağı söylenir', str_contains($mesaj($uc(['islem' => 'geri_al', 'fatura_ref' => '620', 'onay' => '1'])), 'bulunamadı'));
$sql('UPDATE sebo_yukleme_fisleri SET adet = 100, ftr_ref = 601 WHERE sebo_ref = 520');
ok('yüklemesi yeniden faturalanmışsa ikinci fatura kesilmez', str_contains($mesaj($uc(['islem' => 'geri_al', 'fatura_ref' => '620', 'onay' => '1'])), 'zaten kesilmiş') && $isler() === $n1);
foreach (['sebo_yukleme_fisleri' => 'sebo_ref = 520', 'sebo_yukleme_detaylari' => 'belge_ref = 520', 'sebo_ihracat_faturalari' => 'sebo_ref = 620'] as $tb => $k) $db->exec("DELETE FROM $tb WHERE $k");

echo "\n=== 3d. Geri al döviz ve maliyet kopyası / fark koruması ===\n";
// Bilinen dövizler: 1=TL, 2=USD (mevcut 600'den), 3=EUR
$f->execute([631, $dun, 'IF-631', 5000, 3000, $simdi, $simdi, $simdi]);
$sql("UPDATE sebo_ihracat_faturalari SET dov_ref = 1, dov_kodu = 'TL', dov_kuru = 1, iptal = 1, palet = 1, adet = 50, safi = 500, fire = 0, net = 500, kdv_orani = 0, kdv_tutari = 0 WHERE sebo_ref = 631");
$yk->execute([531, $dun, 'AY-531', 1, 50, 520, 20, 500, '34 TST 531', null, null, 0, 'h531', $simdi, $simdi, $simdi]);
$ykd->execute([5311, 531, 1, 5, 7, 50, 520, 20, 500]);
$sql('UPDATE sebo_yukleme_fisleri SET dov_ref = NULL, sube_ref = 1 WHERE sebo_ref = 531');

// Test 1: Yüklemede döviz boş, iptal faturada TL → Geri al TL ile açılır, kilitli, kaydedilebilir
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '631', 'onay' => '1']);
$t631 = (int)$tek('SELECT id FROM sebo_fatura_taslaklari WHERE yukleme_ref = 531');
$x631 = $t631 > 0 ? sfh_taslak_getir($db, $t631) : null;
$g631 = $t631 > 0 ? $sayfa(['get' => ['taslak' => (string)$t631]])['govde'] : '';
ok('T1: yüklemede döviz boş + iptal faturada TL → Geri al TL ve kur 1 ile açılır, kilitli', $x631 !== null && (int)$x631['taslak']['dov_ref'] === 1 && $x631['taslak']['dov_kodu'] === 'TL' && (float)$x631['taslak']['dov_kuru'] === 1.0 && !str_contains($g631, 'name="dov_ref"'), $mesaj($r) . json_encode($x631['taslak'] ?? null));

// Test 5: Kopya yokken üstte uyarı çıkar, sayfa yenilenince durur, onaysız SEBO'ya yazılmaz, onaylı yazılır ve denetim kaydına geçer
$m631Yeni = array_sum(array_column($x631['maliyet'], 'tutar'));
$bekUyari = 'Maliyet silinen faturadakiyle aynı değil: ' . sebo_fatura_para(3000) . ' yerine ' . sebo_fatura_para($m631Yeni);
ok('T5: kopya yokken üstte maliyet farkı uyarısı ve "Bu maliyetle kes" onayı çıkar', str_contains($g631, $bekUyari) && str_contains($g631, 'name="maliyet_fark_onay"') && str_contains($g631, 'Bu maliyetle kes'), $bekUyari);
$n5 = $isler();
$r = $kaydet($t631, []);
$g631Yenile = $sayfa(['get' => ['taslak' => (string)$t631]])['govde'];
ok('T5: onaysız Kaydet SEBO\'ya yazmaz, sayfa yenilenince uyarı durmaya devam eder', $isler() === $n5 && str_contains($g631Yenile, $bekUyari), $mesaj($r));
$r = $kaydet($t631, ['maliyet_fark_onay' => '0']);
$mf631 = sfy_taslak_iptal_maliyet_farki($db, sfh_taslak_getir($db, $t631));
ok('T5: sunucuda onay=0 ile de SEBO\'ya yazılmaz (maliyet farkı korunur)', $isler() === $n5 && $mf631 !== null && abs($mf631['eski'] - 3000.0) < 0.01, $mesaj($r));
$auditOnce = (int)$tek('SELECT COUNT(*) FROM audit_log');
$r = $kaydet($t631, ['maliyet_fark_onay' => '1']);
$auditSon = (string)$tek('SELECT new_values FROM audit_log ORDER BY id DESC LIMIT 1');
ok('T5: "Bu maliyetle kes" onayı ile SEBO\'ya yazılır ve denetim kaydına geçer', $isler() === $n5 + 1 && (int)$tek('SELECT COUNT(*) FROM audit_log') > $auditOnce && str_contains($auditSon, 'maliyet_fark_onay'), $mesaj($r) . ' ' . $auditSon);
$sil620($t631);

// Test 2 + İnceleme #1 ve #2: İkisinde de döviz boş → seçme kutusu gelir, geçersiz REF reddedilir, elle seçilen döviz SEBO'ya gidene dek değiştirilebilir
$f->execute([630, $dun, 'IF-630', 1000, 500, $simdi, $simdi, $simdi]);
$sql("UPDATE sebo_ihracat_faturalari SET dov_ref = 1, dov_kodu = 'TL', dov_kuru = 1, cari_ref = 91 WHERE sebo_ref = 630");
$sql("UPDATE sebo_ihracat_faturalari SET dov_ref = NULL, dov_kodu = '', dov_kuru = NULL, maliyet_tutar = 0 WHERE sebo_ref = 631");
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '631', 'onay' => '1']);
$t632 = (int)$tek('SELECT id FROM sebo_fatura_taslaklari WHERE yukleme_ref = 531');
$g632 = $t632 > 0 ? $sayfa(['get' => ['taslak' => (string)$t632]])['govde'] : '';
ok('T2: ikisinde de döviz boş → seçme kutusu açılır (bilinen SEBO dövizleri)', $t632 > 0 && str_contains($g632, 'name="dov_ref"') && str_contains($g632, 'data-kod="USD"') && str_contains($g632, 'Fiyat (<span data-sfh-doviz-etiket></span>)'), $mesaj($r));
$r = $kaydet($t632, ['dov_ref' => '999', 'dov_kuru' => '1']);
ok('T2: listede olmayan geçersiz döviz REF reddedilir', str_contains($mesaj($r), 'geçersiz') && (int)$tek('SELECT COALESCE(dov_ref,0) FROM sebo_fatura_taslaklari WHERE id = ?', [$t632]) === 0, $mesaj($r));

// İnceleme #1: Açık taslakta kur 1 iken USD seçilip kaydedilince kur boş kalır, SEBO kuyruğuna girmez
$nR1 = $isler();
$r = $kaydet($t632, ['dov_ref' => '2', 'dov_kuru' => '1']);
$x632Kur = sfh_taslak_getir($db, $t632);
ok('R1: kur 1 iken USD seçilince kur temizlenir ve SEBO kuyruğuna girmez', $isler() === $nR1 && (int)$x632Kur['taslak']['dov_ref'] === 2 && $x632Kur['taslak']['dov_kuru'] === null, $mesaj($r));
// Sunucuda dövizli (USD) taslakta kur 1 doğrudan yazılsa bile sfy_yuk() SEBO'ya yazmaz
$sql('UPDATE sebo_fatura_taslaklari SET dov_kuru = 1 WHERE id = ?', [$t632]);
$r = $kaydet($t632, ['dov_kuru' => '1']);
$g632Kur1 = $sayfa(['get' => ['taslak' => (string)$t632]])['govde'];
ok('R1: TL dışı dövizde kur 1 ise sunucu SEBO\'ya yazmaz ve nedenini söyler', $isler() === $nR1 && str_contains($g632Kur1, 'kur 1 olamaz'), $mesaj($r));

// İnceleme #2: Elle seçilen döviz ilk kayıttan sonra kilitlenmez; USD → TL değiştirilebilir; satış önerileri yeni dövize göre tazelenir, elle fiyat korunur
ok('R2: elle seçilen USD ilk kayıttan sonra kilitlenmez (seçme kutusu açık kalır)', str_contains($g632Kur1, 'name="dov_ref"') && str_contains($g632Kur1, 'Fiyat (<span data-sfh-doviz-etiket>USD</span>)'));
$sat632Id = (int)$x632Kur['satirlar'][0]['id'];
$sql("UPDATE sebo_fatura_taslak_satirlari SET fiyat = 9.5, tutar = 4750, fiyat_kaynak = 'son' WHERE id = ?", [$sat632Id]);
$r = $kaydet($t632, ['dov_ref' => '1', 'dov_kuru' => '1']);
$x632Tl = sfh_taslak_getir($db, $t632);
ok('R2: elle seçilen USD kayıttan sonra TL\'ye değiştirilebilir ve eski dövizin "son" önerisi silinir', (int)$x632Tl['taslak']['dov_ref'] === 1 && $x632Tl['taslak']['dov_kodu'] === 'TL' && $x632Tl['satirlar'][0]['fiyat'] === null && $x632Tl['satirlar'][0]['fiyat_kaynak'] === 'yok', $mesaj($r) . json_encode($x632Tl['satirlar'][0]));
// Elle yazılan fiyat döviz değişince silinmez
$sql("UPDATE sebo_fatura_taslaklari SET durum = 'taslak' WHERE id = ?", [$t632]);
$sql('DELETE FROM sebo_duzeltmeler WHERE hedef_ref = ?', [-$t632]);
$r = $kaydet($t632, ['dov_ref' => '2', 'dov_kuru' => '38', 'fiyat' => [$sat632Id => '4,25']]);
$x632Elle = sfh_taslak_getir($db, $t632);
ok('R2: döviz değişirken elle yazılan fiyat korunur ve dov_ref + dov_kodu birlikte kaydolur', (int)$x632Elle['taslak']['dov_ref'] === 2 && $x632Elle['taslak']['dov_kodu'] === 'USD' && abs((float)$x632Elle['satirlar'][0]['fiyat'] - 4.25) < 0.001 && $x632Elle['satirlar'][0]['fiyat_kaynak'] === 'elle', $mesaj($r));
$sql("UPDATE sebo_fatura_taslaklari SET durum = 'taslak' WHERE id = ?", [$t632]);
$sql('DELETE FROM sebo_duzeltmeler WHERE hedef_ref = ?', [-$t632]);
sfh_taslak_yenile($db, $t632, 1);
$x632Y = sfh_taslak_getir($db, $t632);
ok('T2: "Yüklemeden yeniden hesapla" seçilen dövizi silmez', (int)$x632Y['taslak']['dov_ref'] === 2 && $x632Y['taslak']['dov_kodu'] === 'USD');
$sil620($t632);

// İnceleme #1b + #2: Yüklemede döviz boş, kur 1, cari SEBO dövizi USD → USD + kur BOŞ açılır ve döviz kutusu açık kalır
$sql('UPDATE sebo_yukleme_fisleri SET dov_kuru = 1 WHERE sebo_ref = 531');
$sql("UPDATE sebo_kartlar SET ek = '{\"dov_ref\":2}' WHERE tur = 'cari' AND sebo_anahtar = '90'");
$tCari = sfh_taslak_olustur($db, 531, 1);
$xCari = sfh_taslak_getir($db, $tCari);
ok('T2b + R1: yükleme dövizi boş + kur 1 + cari USD → USD ve kur BOŞ açılır, kilitli değil', (int)$xCari['taslak']['dov_ref'] === 2 && $xCari['taslak']['dov_kodu'] === 'USD' && $xCari['taslak']['dov_kuru'] === null && !sfh_taslak_doviz_kilitli($db, $xCari), json_encode($xCari['taslak']));
$sil620($tCari);
$sql("UPDATE sebo_kartlar SET ek = NULL WHERE tur = 'cari' AND sebo_anahtar = '90'");
$sql('UPDATE sebo_yukleme_fisleri SET dov_kuru = NULL WHERE sebo_ref = 531');

// Test 4: Kopya varken Geri al sonrası maliyet ve K/Z iptal edilenle kuruşu kuruşuna aynı
$f->execute([634, $dun, 'IF-634', 10000, 7250.40, $simdi, $simdi, $simdi]);
$sql("UPDATE sebo_ihracat_faturalari SET dov_ref = 1, dov_kodu = 'TL', dov_kuru = 1, iptal = 1, palet = 1, adet = 50, safi = 500, fire = 0, net = 500, kdv_orani = 1, kdv_tutari = 100 WHERE sebo_ref = 634");
$db->exec("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, darali, dara, safi, fire, net, fiyat, tutar, yukleme_ref) VALUES (6341, 634, 1, 5, 7, 1, 50, 520, 20, 500, 0, 500, 20, 10000, 531)");
$fm->execute([6341, 634, 'A', 5, 5, 5, 500, 14.5008, 7250.40]);
$b634 = sebo_fatura_detay($db, 634)['baslik'];
$t634 = im_duzeltme_olustur($db, 634, 1, true);
$x634 = sfh_taslak_getir($db, $t634);
$oz634 = sfh_ozet($x634['taslak'], $x634['satirlar'], $x634['maliyet']);
$top634 = im_taslak_toplam($x634['taslak'], $oz634, im_taslak_kdv($db, $x634['taslak'])['oran']);
ok('T4: kopya varken Geri al sonrası maliyet ve K/Z iptal edilenle kuruşu kuruşuna aynı', abs((float)$top634['maliyet'] - 7250.40) < 0.001 && $top634['kz'] === im_kz($b634) && sfy_taslak_iptal_maliyet_farki($db, $x634) === null, json_encode([$top634['maliyet'], $top634['kz'], im_kz($b634)]));
$sil620($t634);

// İnceleme #3: Başka aracın iptal faturası (saklı satırı 531'e bağlı 634) aynı cari/miktarlı 533'te uyarı ÜRETMEZ
$yk->execute([533, $dun, 'AY-533', 1, 50, 520, 20, 500, '34 TST 533', null, null, 0, 'h533', $simdi, $simdi, $simdi]);
$ykd->execute([5331, 533, 1, 5, 7, 50, 520, 20, 500]);
$sql('UPDATE sebo_yukleme_fisleri SET dov_ref = NULL, sube_ref = 1 WHERE sebo_ref = 533');
$t533 = sfh_taslak_olustur($db, 533, 1);
ok('R3: saklı satırı başka yüklemeye (531) bağlı iptal fatura 533\'te maliyet farkı uyarısı üretmez', sfy_taslak_iptal_maliyet_farki($db, sfh_taslak_getir($db, $t533)) === null);
// Satırsız eski iptalde iki aday yükleme (531 ve 533) varsa da uyarı üretmez; tek aday kalınca üretir
$db->exec('DELETE FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = 634');
$db->exec('DELETE FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = 634');
ok('R3: satırsız iptal faturada iki aday yükleme (531, 533) varsa uyarı üretmez', sfy_taslak_iptal_maliyet_farki($db, sfh_taslak_getir($db, $t533)) === null);
$sil620($t533);
$db->exec('DELETE FROM sebo_yukleme_detaylari WHERE belge_ref = 533');
$db->exec('DELETE FROM sebo_yukleme_fisleri WHERE sebo_ref = 533');
$t531Tek = sfh_taslak_olustur($db, 531, 1);
ok('R3: iki satırsız iptal fatura (631, 634) adayken belirsiz sayılır ve uyarı üretmez', sfy_taslak_iptal_maliyet_farki($db, sfh_taslak_getir($db, $t531Tek)) === null);
$db->exec('DELETE FROM sebo_ihracat_faturalari WHERE sebo_ref = 631');
ok('R3: satırsız iptal faturada tek aday fatura ve tek aday yükleme varsa uyarı çıkar', sfy_taslak_iptal_maliyet_farki($db, sfh_taslak_getir($db, $t531Tek)) !== null);
$sil620($t531Tek);
$db->exec('DELETE FROM sebo_ihracat_faturalari WHERE sebo_ref = 634');

// İnceleme #4: sfh_doviz_secenekleri aynı REF'te en yeni kodu alır
$dovSec = sfh_doviz_secenekleri($db);
ok('R4: sfh_doviz_secenekleri farklı dov_ref\'leri veritabanından döndürür', isset($dovSec[2]) && $dovSec[2] === 'USD', json_encode($dovSec));

// Test 6 + İnceleme #1c + #5: Dövizli (EUR) fatura Geri al + iki yükleme kur/döviz kuralları
$f->execute([636, $dun, 'IF-636', 2000, 45000, $simdi, $simdi, $simdi]);
$sql("UPDATE sebo_ihracat_faturalari SET dov_ref = 3, dov_kodu = 'EUR', dov_kuru = 39.5, iptal = 1, palet = 1, adet = 50, safi = 500, fire = 0, net = 500, kdv_orani = 0, kdv_tutari = 0 WHERE sebo_ref = 636");
$db->exec("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, darali, dara, safi, fire, net, fiyat, tutar, yukleme_ref) VALUES (6361, 636, 1, 5, 7, 1, 50, 520, 20, 500, 0, 500, 4, 2000, 531)");
$fm->execute([6361, 636, 'A', 5, 5, 5, 500, 90, 45000]);
$n6 = $isler();
$r = $uc(['islem' => 'geri_al', 'fatura_ref' => '636', 'onay' => '1']);
$q6 = $sql('SELECT * FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1')->fetchAll(PDO::FETCH_ASSOC)[0];
$yk6 = json_decode((string)$q6['gonderim_yuku'], true);
ok('T6: dövizli (EUR) fatura Geri al sorunsuz çalışır', $isler() === $n6 + 1 && (int)$yk6['fis']['dov_ref'] === 3 && (float)$yk6['fis']['dov_kuru'] === 39.5 && (float)$yk6['satirlar'][0]['tutar'] === 2000.0, $mesaj($r));
$sil620(-(int)$q6['hedef_ref']);
$db->exec('DELETE FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = 636');
$db->exec('DELETE FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = 636');

// İki yükleme: ilki dövizsiz (kur 1), ikincisi USD (kur 38) → taslak USD + kur 38
$yk->execute([532, $dun, 'AY-532', 1, 40, 420, 20, 400, '34 TST 532', 38.0, null, 0, 'h532', $simdi, $simdi, $simdi]);
$ykd->execute([5321, 532, 1, 5, 7, 40, 420, 20, 400]);
$sql('UPDATE sebo_yukleme_fisleri SET dov_ref = NULL, dov_kuru = 1, sube_ref = 1 WHERE sebo_ref = 531');
$sql('UPDATE sebo_yukleme_fisleri SET dov_ref = 2, dov_kuru = 38, sube_ref = 1 WHERE sebo_ref = 532');
$tIki = sfh_taslak_olustur($db, [531, 532], 1);
$xIki = sfh_taslak_getir($db, $tIki);
ok('R1: iki yüklemede ilki dövizsiz (kur 1), ikincisi USD (kur 38) → taslak USD + kur 38', (int)$xIki['taslak']['dov_ref'] === 2 && (float)$xIki['taslak']['dov_kuru'] === 38.0, json_encode($xIki['taslak']));
$sil620($tIki);

// İnceleme #5: Dövizi elle seçilmiş (EUR) taslağa farklı dövizli (USD) yükleme eklenemez; boş taslağa USD yükleme eklenince döviz+kur ondan gelir
$tBos = sfh_taslak_olustur($db, 531, 1);
sfh_taslak_kaydet($db, $tBos, ['tarih' => $dun, 'dov_ref' => '3', 'dov_kuru' => '39.5', 'aciklama' => ''], 1);
$farkliRed = false;
try { sfh_taslak_yukleme_ekle($db, $tBos, [532], 1); } catch (InvalidArgumentException $e) { $farkliRed = str_contains($e->getMessage(), 'döviz'); }
ok('R5: dövizi elle EUR seçilmiş taslağa USD yükleme eklenmesi reddedilir', $farkliRed);
$sil620($tBos);
$tBos2 = sfh_taslak_olustur($db, 531, 1);
sfh_taslak_yukleme_ekle($db, $tBos2, [532], 1);
$xBos2 = sfh_taslak_getir($db, $tBos2);
ok('R5: dövizi boş taslağa USD (kur 38) yükleme eklenince döviz ve kur ondan gelir', (int)$xBos2['taslak']['dov_ref'] === 2 && $xBos2['taslak']['dov_kodu'] === 'USD' && (float)$xBos2['taslak']['dov_kuru'] === 38.0 && sfh_taslak_doviz_kilitli($db, $xBos2), json_encode($xBos2['taslak']));
$sil620($tBos2);

// İki yüklemeli fatura: yükleme ekle / çıkar seçilen dövizi silmez
$sql('UPDATE sebo_yukleme_fisleri SET dov_ref = NULL, dov_kuru = NULL, sube_ref = 1 WHERE sebo_ref IN (531, 532)');
$tCok = sfh_taslak_olustur($db, 531, 1);
sfh_taslak_kaydet($db, $tCok, ['tarih' => $dun, 'dov_ref' => '3', 'dov_kuru' => '39.5', 'aciklama' => ''], 1);
sfh_taslak_yukleme_ekle($db, $tCok, [532], 1);
$xCok1 = sfh_taslak_getir($db, $tCok);
sfh_taslak_yukleme_cikar($db, $tCok, 532, 1);
$xCok2 = sfh_taslak_getir($db, $tCok);
ok('T6: iki yüklemeli faturada yükleme ekleme ve çıkarma seçilen dövizi silmez', count($xCok1['yuklemeler']) === 2 && (int)$xCok1['taslak']['dov_ref'] === 3 && $xCok1['taslak']['dov_kodu'] === 'EUR' && count($xCok2['yuklemeler']) === 1 && (int)$xCok2['taslak']['dov_ref'] === 3 && $xCok2['taslak']['dov_kodu'] === 'EUR');
$sil620($tCok);
foreach (['sebo_yukleme_fisleri' => 'sebo_ref IN (531, 532)', 'sebo_yukleme_detaylari' => 'belge_ref IN (531, 532)', 'sebo_ihracat_faturalari' => 'sebo_ref IN (630, 631, 636)'] as $tb => $k) $db->exec("DELETE FROM $tb WHERE $k");

echo "\n=== 3e. Döviz değişince fiyat yenilenirse ikinci Kaydet onayı ===\n";
// Test verisi: dövizsiz yükleme 535 (ürün 5, ambalaj 7), cari 90 için TL (dov_ref=1) son satış fiyatı 42.5, EUR (dov_ref=3) son satış fiyatı yok
$yk->execute([535, $dun, 'AY-535', 1, 50, 520, 20, 500, '34 TST 535', null, null, 0, 'h535', $simdi, $simdi, $simdi]);
$ykd->execute([5351, 535, 1, 5, 7, 50, 520, 20, 500]);
$sql('UPDATE sebo_yukleme_fisleri SET dov_ref = NULL, dov_kuru = NULL, sube_ref = 1 WHERE sebo_ref = 535');
$f->execute([638, $dun, 'IF-638', 21250, 10000, $simdi, $simdi, $simdi]);
$sql("UPDATE sebo_ihracat_faturalari SET dov_ref = 1, dov_kodu = 'TL', dov_kuru = 1, cari_ref = 90 WHERE sebo_ref = 638");
$db->exec("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, darali, dara, safi, fire, net, fiyat, tutar, yukleme_ref) VALUES (6381, 638, 1, 5, 7, 1, 50, 520, 20, 500, 0, 500, 42.5, 21250, 501)");
$f->execute([639, $dun, 'IF-639', 1000, 500, $simdi, $simdi, $simdi]);
$sql("UPDATE sebo_ihracat_faturalari SET dov_ref = 3, dov_kodu = 'EUR', dov_kuru = 39.5, cari_ref = 91 WHERE sebo_ref = 639");

// 1) "son" fiyatlı taslakta döviz USD -> TL değişti: fiyat 42.5'e yenilenir, kuyrukta iş yok, durum "taslak", mesaj + vurgu görünür
$tYen = sfh_taslak_olustur($db, 535, 1);
$xYen0 = sfh_taslak_getir($db, $tYen);
$sYenId = (int)$xYen0['satirlar'][0]['id'];
$sql("UPDATE sebo_fatura_taslaklari SET dov_ref = 2, dov_kodu = 'USD', dov_kuru = 38 WHERE id = ?", [$tYen]);
$sql("UPDATE sebo_fatura_taslak_satirlari SET fiyat = 1.1, tutar = 550, fiyat_kaynak = 'son' WHERE id = ?", [$sYenId]);
$nYen1 = $isler();
$sidYen = 'sfhyen' . getmypid();
$rYen1 = $uc(['islem' => 'kaydet', 'id' => (string)$tYen, 'tarih' => $dun, 'dov_ref' => '1', 'dov_kuru' => '1', 'aciklama' => '', 'damga' => sfh_taslak_damga(sfh_taslak_getir($db, $tYen))], ['sid' => $sidYen]);
$xYen1 = sfh_taslak_getir($db, $tYen);
$gYen1 = $sayfa(['get' => ['taslak' => (string)$tYen], 'sid' => $sidYen])['govde'];
$gYen1Sonra = $sayfa(['get' => ['taslak' => (string)$tYen], 'sid' => $sidYen])['govde'];
ok('3e.1: "son" fiyatlı taslakta döviz değişince fiyat yenilenir, kuyrukta iş yok ve durum "taslak" kalır',
    $isler() === $nYen1
    && $xYen1['taslak']['durum'] === 'taslak'
    && abs((float)$xYen1['satirlar'][0]['fiyat'] - 42.5) < 0.0001
    && $xYen1['satirlar'][0]['fiyat_kaynak'] === 'son'
    && $mesaj($rYen1) === 'Kaydedildi. Döviz değiştiği için satış fiyatı yenilendi. Fiyatı kontrol edip yeniden Kaydet\'e basın; fatura o zaman SEBO\'ya yazılır.'
    && str_contains($gYen1, 'im-fiyat-yenilendi')
    && str_contains($gYen1, 'data-sfh-yenilendi="1"')
    && !str_contains($gYen1Sonra, 'im-fiyat-yenilendi'),
    $mesaj($rYen1) . ' | durum=' . $xYen1['taslak']['durum'] . ' | fiyat=' . var_export($xYen1['satirlar'][0]['fiyat'], true));

// 2) Aynı taslakta ikinci Kaydet (döviz değişmeden): kuyrukta tam 1 iş var, fiyat ekranda görünen 42.5
$rYen2 = $kaydet($tYen, []);
$xYen2 = sfh_taslak_getir($db, $tYen);
$qYen2 = $sql('SELECT * FROM sebo_duzeltmeler WHERE hedef_ref = ? ORDER BY id DESC LIMIT 1', [-$tYen])->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
$ykYen2 = $qYen2 ? json_decode((string)$qYen2['gonderim_yuku'], true) : null;
ok('3e.2: aynı taslakta ikinci Kaydet kuyruğa tam 1 iş koyar ve ekrandaki yeni fiyatı gönderir',
    $isler() === $nYen1 + 1
    && $xYen2['taslak']['durum'] === 'gidiyor'
    && $ykYen2 !== null && abs((float)$ykYen2['satirlar'][0]['fiyat'] - 42.5) < 0.0001,
    $mesaj($rYen2) . ' | yuk=' . json_encode($ykYen2['satirlar'][0] ?? null));
$sil620($tYen);

// 3) Yeni dövizde (EUR) son satış fiyatı yok: fiyat boşalır, iş gitmez, durum "taslak"
$tBosYen = sfh_taslak_olustur($db, 535, 1);
$xBosYen0 = sfh_taslak_getir($db, $tBosYen);
$sBosYenId = (int)$xBosYen0['satirlar'][0]['id'];
$sql("UPDATE sebo_fatura_taslaklari SET dov_ref = 1, dov_kodu = 'TL', dov_kuru = 1 WHERE id = ?", [$tBosYen]);
$sql("UPDATE sebo_fatura_taslak_satirlari SET fiyat = 42.5, tutar = 21250, fiyat_kaynak = 'son' WHERE id = ?", [$sBosYenId]);
$nYen3 = $isler();
$rYen3 = $kaydet($tBosYen, ['dov_ref' => '3', 'dov_kuru' => '39,5']);
$xBosYen1 = sfh_taslak_getir($db, $tBosYen);
ok('3e.3: yeni dövizde son fiyat yoksa fiyat boşalır, kuyruğa iş gitmez ve uyarı mesajı çıkar',
    $isler() === $nYen3
    && $xBosYen1['taslak']['durum'] === 'taslak'
    && $xBosYen1['satirlar'][0]['fiyat'] === null
    && $xBosYen1['satirlar'][0]['fiyat_kaynak'] === 'yok'
    && str_contains($mesaj($rYen3), 'Döviz değiştiği için satış fiyatı yenilendi.'),
    $mesaj($rYen3));
$sil620($tBosYen);

// 4) Bütün fiyatlar elle: döviz değişse de ilk Kaydet'te gider, elle fiyat korunur
$tElleYen = sfh_taslak_olustur($db, 535, 1);
$xElleYen0 = sfh_taslak_getir($db, $tElleYen);
$sElleYenId = (int)$xElleYen0['satirlar'][0]['id'];
$sql("UPDATE sebo_fatura_taslaklari SET dov_ref = 2, dov_kodu = 'USD', dov_kuru = 38 WHERE id = ?", [$tElleYen]);
$sql("UPDATE sebo_fatura_taslak_satirlari SET fiyat = 55.0, tutar = 27500, fiyat_kaynak = 'elle' WHERE id = ?", [$sElleYenId]);
$nYen4 = $isler();
$rYen4 = $kaydet($tElleYen, ['dov_ref' => '1', 'dov_kuru' => '1']);
$xElleYen1 = sfh_taslak_getir($db, $tElleYen);
$qYen4 = $sql('SELECT * FROM sebo_duzeltmeler WHERE hedef_ref = ? ORDER BY id DESC LIMIT 1', [-$tElleYen])->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
$ykYen4 = $qYen4 ? json_decode((string)$qYen4['gonderim_yuku'], true) : null;
ok('3e.4: bütün fiyatlar elle ise döviz değişse de ilk Kaydet\'te gider ve fiyatlar korunur',
    $isler() === $nYen4 + 1
    && $xElleYen1['taslak']['durum'] === 'gidiyor'
    && abs((float)$xElleYen1['satirlar'][0]['fiyat'] - 55.0) < 0.0001
    && $ykYen4 !== null && abs((float)$ykYen4['satirlar'][0]['fiyat'] - 55.0) < 0.0001,
    $mesaj($rYen4));
$sil620($tElleYen);

// 5) Döviz değişmeden Kaydet ("son" fiyatlı): bugünkü gibi ilk Kaydet'te gider
$tAyniDov = sfh_taslak_olustur($db, 535, 1);
$xAyni0 = sfh_taslak_getir($db, $tAyniDov);
$sAyniId = (int)$xAyni0['satirlar'][0]['id'];
$sql("UPDATE sebo_fatura_taslaklari SET dov_ref = 1, dov_kodu = 'TL', dov_kuru = 1 WHERE id = ?", [$tAyniDov]);
$sql("UPDATE sebo_fatura_taslak_satirlari SET fiyat = 42.5, tutar = 21250, fiyat_kaynak = 'son' WHERE id = ?", [$sAyniId]);
$nYen5 = $isler();
$rYen5 = $kaydet($tAyniDov, []);
$xAyni1 = sfh_taslak_getir($db, $tAyniDov);
ok('3e.5: döviz değişmeden Kaydet bugünkü gibi ilk Kaydet\'te gider',
    $isler() === $nYen5 + 1 && $xAyni1['taslak']['durum'] === 'gidiyor',
    $mesaj($rYen5));
$sil620($tAyniDov);

// 6) SEBO'ya yazma kapalıyken döviz değişip fiyat yenilenirse mesajın son cümlesi çıkmaz
$tKapali = sfh_taslak_olustur($db, 535, 1);
$xKap0 = sfh_taslak_getir($db, $tKapali);
$sKapId = (int)$xKap0['satirlar'][0]['id'];
$sql("UPDATE sebo_fatura_taslaklari SET dov_ref = 2, dov_kodu = 'USD', dov_kuru = 38 WHERE id = ?", [$tKapali]);
$sql("UPDATE sebo_fatura_taslak_satirlari SET fiyat = 1.1, tutar = 550, fiyat_kaynak = 'son' WHERE id = ?", [$sKapId]);
$sql("UPDATE sebo_gonderim_ayar SET deger = '0' WHERE anahtar = 'ihracat_fatura_oto'");
$rKap = $kaydet($tKapali, ['dov_ref' => '1', 'dov_kuru' => '1']);
$sql("UPDATE sebo_gonderim_ayar SET deger = '1' WHERE anahtar = 'ihracat_fatura_oto'");
ok('3e.6: SEBO\'ya yazma kapalıysa yenilenme mesajında SEBO cümlesi çıkmaz',
    $mesaj($rKap) === 'Kaydedildi. Döviz değiştiği için satış fiyatı yenilendi.',
    $mesaj($rKap));
$sil620($tKapali);

foreach (['sebo_yukleme_fisleri' => 'sebo_ref = 535', 'sebo_yukleme_detaylari' => 'belge_ref = 535', 'sebo_ihracat_fatura_detaylari' => 'belge_ref = 638', 'sebo_ihracat_faturalari' => 'sebo_ref IN (638, 639)'] as $tb => $k) $db->exec("DELETE FROM $tb WHERE $k");

$sql('UPDATE sebo_ihracat_faturalari SET ' . implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($f600))) . ' WHERE sebo_ref = 600', array_values($f600));
$sql('UPDATE sebo_ihracat_faturalari SET iptal = 0 WHERE sebo_ref = 600');
// Bölüm iz bırakmaz: ihracat_maliyet_pencere_smoke.js bu veritabanındaki 3 numaralı taslağı açar
$sql("UPDATE sqlite_sequence SET seq = (SELECT MAX(id) FROM sebo_fatura_taslaklari) WHERE name = 'sebo_fatura_taslaklari'");

$sql("DELETE FROM sebo_duzeltmeler", []);
$sql("DELETE FROM sebo_sync_jobs", []);
$r = $uc(['islem' => 'duzelt', 'fatura_ref' => '600']);
$did = (int)$tek('SELECT id FROM sebo_fatura_taslaklari WHERE sebo_ref = 600');
if ($did > 0) {
    $sql("UPDATE sebo_fatura_taslaklari SET created_at = '2999-01-01 00:00:00' WHERE id = ?", [$did]);
    $db->exec('UPDATE sebo_yukleme_fisleri SET sube_ref = 1');
    if (sebo_taslak_ek2_hazir($db)) {
        $r = $kaydet($did, ['notlar' => 'YALNIZ BURADA']);
        ok('düzeltmede SEBO\'ya gitmeyen alan değiştiyse yazılmaz; değişiklik ve nedeni taslakta kalır', str_contains((string)$r['flash']['msg'], 'henüz yazılmadı') && str_contains($sayfa(['get' => ['taslak' => (string)$did]])['govde'], 'Notlar buradan SEBO')
            && (int)$tek('SELECT COUNT(*) FROM sebo_duzeltmeler') === 0 && sfh_taslak_getir($db, $did)['taslak']['notlar'] === 'YALNIZ BURADA', json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
    }
    // SEBO'da karışık harfli alan taslakta BÜYÜK HARF durur: değişiklik sayılıp yazmayı durdurmaz
    $sql("UPDATE sebo_ihracat_faturalari SET teslim_yeri = 'Mersin Port' WHERE sebo_ref = 600");
    $r = $kaydet($did, ['notlar' => '', 'teslim_yeri' => 'Mersin Port']);
    $q = $sql("SELECT * FROM sebo_duzeltmeler WHERE modul = 'ihracat_fatura'")->fetchAll(PDO::FETCH_ASSOC);
    $y = json_decode((string)($q[0]['gonderim_yuku'] ?? ''), true) ?: [];
    ok('düzeltme gönderimi: kuyrukta "duzelt" işi, hedef = fatura', ($y['islem'] ?? '') === 'duzelt' && (int)($q[0]['hedef_ref'] ?? 0) === 600, json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
    $sql("UPDATE sebo_kopru SET ajan_surum = '1.26.0'", []);
    ok('eski köprüde düzeltmenin neden beklediği söylenir', str_contains((string)(sfy_durumu($db, 600)['metin'] ?? ''), 'köprü programı eski'));
    $r = $kaydet($did);
    ok('bekleyen düzeltme varken ikinci gönderim yok', (int)$tek("SELECT COUNT(*) FROM sebo_duzeltmeler WHERE modul = 'ihracat_fatura'") === 1);
    $sql("UPDATE sebo_duzeltmeler SET durum = 'esitlendi', sebo_ref = 600", []);
    sfy_sonuc($db, (int)($q[0]['id'] ?? 0));
    ok('düzeltme yazılınca taslak kalkar', (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE id = ?', [$did]) === 0);
    $sql("DELETE FROM sebo_duzeltmeler", []);
    $sql("DELETE FROM sebo_sync_jobs", []);
} else {
    ok('düzeltme taslağı açılır', false, json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
}
$sql("UPDATE sebo_gonderim_ayar SET deger = '0' WHERE anahtar = 'ihracat_fatura_oto'", []);

echo "\n=== 4. Ekran ===\n";
$r = $sayfa(['get' => ['sekme' => 'taslaklar']]);
ok('Taslaklar sekmesi: taslak satırı, net kg tam sayı, döviz + maliyet + kâr', $r['hata'] === null && str_contains($r['govde'], 'ihracat_maliyet.php?taslak=' . $tid) && str_contains($r['govde'], 'AY-508')
    && str_contains($r['govde'], '>2300<') && str_contains($r['govde'], ' USD') && str_contains($r['govde'], 'ÖRNEK İHRACAT MÜŞTERİSİ') && str_contains($r['govde'], 'class="pf-table im-pf-table"'), (string)$r['hata']);
$r = $sayfa(['get' => ['sekme' => 'yuklemeler']]);
ok('Yüklemeler sekmesi: yalnız faturası kesilmemiş, iptal olmayan, tarih süzgecine giren; taslağı olan "Taslağı aç"', $r['hata'] === null && str_contains($r['govde'], 'AY-508')
    && str_contains($r['govde'], 'Taslağı aç') && !str_contains($r['govde'], 'AY-400') && !str_contains($r['govde'], 'AY-509') && !str_contains($r['govde'], 'AY-510') && !str_contains($r['govde'], 'AY-300'), (string)$r['hata']);
$ykd->execute([5111, 511, 1, 5, 7, 10, 110, 10, 100]);
$yk->execute([511, $bugun, 'AY-511', 1, 10, 110, 10, 100, '06 TST 511', null, null, 0, 'h511', $simdi, $simdi, $simdi]);
$r = $sayfa(['get' => ['sekme' => 'yuklemeler', 'bas' => date('Y-m-d', strtotime('-480 days'))]]);
ok('Yüklemeler: başlangıç tarihi geriye alınınca eski yükleme de görünür; taslaksız satırda "Fatura aç" formu', str_contains($r['govde'], 'AY-300')
    && str_contains($r['govde'], 'name="yukleme_ref" value="511"') && str_contains($r['govde'], 'Fatura aç<'));
$r = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('editör: özet, satırlar, Maliyetler penceresi (A/B/C/D, son fatura önerisi, kart adları), düğmeler', $r['hata'] === null && str_contains($r['govde'], 'id="sfhOzet"') && str_contains($r['govde'], '>Satırlar ')
    && str_contains($r['govde'], 'Ürün Maliyetleri') && str_contains($r['govde'], 'Ortak (Diğer) Maliyetler') && str_contains($r['govde'], 'data-oz="grupo_A"') && str_contains($r['govde'], 'GÜMRÜK') && str_contains($r['govde'], 'kg başı (toplam net KG)')
    && str_contains($r['govde'], 'id="immDialog"') && str_contains($r['govde'], 'data-sfh-son="12"') && str_contains($r['govde'], 'PLASTİK KASA 30X50') && str_contains($r['govde'], '100X120 PALET')
    && str_contains($r['govde'], 'Yüklemeden yeniden hesapla') && str_contains($r['govde'], 'Taslağı sil') && str_contains($r['govde'], 'data-onay=')
    && str_contains($r['govde'], 'assets/sebo_fatura_hazirla.js') && !str_contains($r['govde'], 'SEBO\'da kesildi'), (string)$r['hata']);
// Faturası kesildi → karşılaştırma
$f->execute([602, $bugun, 'IF-602', 2625, 99999, $simdi, $simdi, $simdi]);
$fd->execute([6021, 602, 5, 7, 1.1, 2625, 508]);
$fm->execute([6201, 602, 'A', 5, 5, 5, 1800, 10, 18000]);
$r = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('Faturası kesildi: karşılaştırma kartı (satış aynı, grup farkları), fatura bağlantısı', str_contains($r['govde'], 'Bu yüklemenin faturası kesildi')
    && str_contains($r['govde'], 'IF-602') && str_contains($r['govde'], '>aynı<') && str_contains($r['govde'], 'ihracat_maliyet.php?ref=602'), (string)$r['hata']);
$r = $uc(['islem' => 'sil', 'id' => (string)$tid]);
ok('sil: taslak + satırlar + maliyet satırları silinir; audit', ($r['flash']['type'] ?? '') === 'success' && $tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE id = ?', [$tid]) == 0
    && $tek('SELECT COUNT(*) FROM sebo_fatura_taslak_satirlari WHERE taslak_id = ?', [$tid]) == 0 && $tek('SELECT COUNT(*) FROM sebo_fatura_taslak_maliyetleri WHERE taslak_id = ?', [$tid]) == 0
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_fatura_hazirla' AND action = 'delete'") === 1);
ok('silinmiş taslak: "bulunamadı"', str_contains($sayfa(['get' => ['taslak' => (string)$tid]])['govde'], 'Taslak bulunamadı'));
ok('ayna tablolarına dokunulmadı (yükleme 5 + fatura 3 + reçete 2)', (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_fisleri') === 6 && (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_faturalari') === 3
    && (int)$tek('SELECT COUNT(*) FROM sebo_maliyet_receteleri') === 2);

echo "\n=== 5. Yetki kapıları ===\n";
$db->exec('DELETE FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = 602');   // SEBO faturası geri alındı varsay: 508 yeniden aday
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => '508']);
$tid = (int)$tek('SELECT id FROM sebo_fatura_taslaklari WHERE yukleme_ref = 508');
$ilgisiz = ['records.read', 'records.write', 'users.admin', 'reports.export', 'muhasebe.cari.read', 'muhasebe.fatura.read', 'muhasebe.fatura.create', 'muhasebe.fatura.edit', 'muhasebe.satis_faturalari.read',
    'muhasebe.sebo_esleme.read', 'muhasebe.sebo_yukleme_fisleri.read', 'muhasebe.sebo_ihracat_faturalari.read', 'ui.sebo.fatura_maliyet', 'muhasebe.sebo_gonderim.read', 'muhasebe.sebo_gonderim.create',
    'muhasebe.sebo_gonderim.edit', 'muhasebe.invoice_hazirla.read', 'muhasebe.invoice_hazirla.create', 'maliyet.read', 'maliyet.write'];
$__r = $sayfa(['admin' => false, 'perms' => $ilgisiz]);
ok('ilgisiz izinli rol (v711: SEBO İhracat Faturaları Gör ile ortak sayfa açılır): taslak sekmeleri yok, taslak editörü KAPALI', $__r['hata'] === null && !str_contains($__r['govde'], 'sekme=taslaklar')
    && !str_contains($__r['govde'], 'imAddBtn') && $yasak($sayfa(['admin' => false, 'perms' => $ilgisiz, 'get' => ['taslak' => (string)$tid]])), (string)$__r['hata']);
$__dar = array_values(array_diff($ilgisiz, ['muhasebe.sebo_ihracat_faturalari.read', 'ui.sebo.fatura_maliyet']));
ok('SEBO fatura / taslak izni olmayan rol: sayfa tamamen KAPALI', $yasak($sayfa(['admin' => false, 'perms' => $__dar])));
ok('ilgisiz izinli rol: kaydet ucu KAPALI (yazmaz)', $yasak($uc(['islem' => 'olustur', 'yukleme_ref' => '511'], ['admin' => false, 'perms' => $ilgisiz]))
    && $tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE yukleme_ref = 511') == 0);
$okur = ['muhasebe.sebo_fatura_hazirla.read'];
$r = $sayfa(['admin' => false, 'perms' => $okur, 'get' => ['taslak' => (string)$tid]]);
ok('yalnız Gör: editör açılır, girişler kilitli, Kaydet / Diğer işlemler yok', $r['hata'] === null && str_contains($r['govde'], '>Satırlar ') && str_contains($r['govde'], ' disabled')
    && !str_contains($r['govde'], '>Kaydet<') && !str_contains($r['govde'], 'Taslağı sil') && !str_contains($r['govde'], 'Yüklemeden yeniden hesapla'), (string)$r['hata']);
ok('yalnız Gör: yüklemeler sekmesinde "Fatura aç" yok', !str_contains($sayfa(['admin' => false, 'perms' => $okur, 'get' => ['sekme' => 'yuklemeler']])['govde'], 'Fatura aç<'));
ok('yalnız Gör: kaydet / sil / oluştur KAPALI', $yasak($uc(['islem' => 'kaydet', 'id' => (string)$tid], ['admin' => false, 'perms' => $okur]))
    && $yasak($uc(['islem' => 'sil', 'id' => (string)$tid], ['admin' => false, 'perms' => $okur])) && $yasak($uc(['islem' => 'olustur', 'yukleme_ref' => '511'], ['admin' => false, 'perms' => $okur])));
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => '511'], ['admin' => false, 'perms' => [...$okur, 'muhasebe.sebo_fatura_hazirla.create']]);
ok('Gör + Ekle: taslak hazırlar; düzenleyemez / silemez', ($r['flash']['type'] ?? '') === 'success' && $tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE yukleme_ref = 511') == 1
    && $yasak($uc(['islem' => 'yenile', 'id' => (string)$tid], ['admin' => false, 'perms' => [...$okur, 'muhasebe.sebo_fatura_hazirla.create']])), json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
$r = $uc(['islem' => 'yenile', 'id' => (string)$tid], ['admin' => false, 'perms' => [...$okur, 'muhasebe.sebo_fatura_hazirla.edit']]);
ok('Gör + Düzenle: yeniden hesaplar', ($r['flash']['type'] ?? '') === 'success');
ok('Ekle/Düzenle/Sil anahtarı Gör olmadan sayfayı açmaz', $yasak($sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_fatura_hazirla.create', 'muhasebe.sebo_fatura_hazirla.edit', 'muhasebe.sebo_fatura_hazirla.delete']])));
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.sebo_ihracat_faturalari.read', 'muhasebe.sebo_gonderim.read', 'muhasebe.fatura.read', 'maliyet.read']);
$katalog = muhasebe_rol_katalog();
ok('varsayılan KAPALI: eski izinlerden türetilmez, tohumda yok; katalogda Gör + Ekle + Düzenle + Sil', !array_filter($genis, fn($p) => str_contains($p, 'sebo_fatura_hazirla'))
    && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), "'muhasebe.sebo_fatura_hazirla") && isset($katalog['muhasebe.sebo_fatura_hazirla.read'], $katalog['muhasebe.sebo_fatura_hazirla.create'],
    $katalog['muhasebe.sebo_fatura_hazirla.edit'], $katalog['muhasebe.sebo_fatura_hazirla.delete']));
ok('katalog: izin anahtarı SEBO grubunda duruyor (v711: menüde İhracat ve Maliyet\'e katıldı); eski adres yeni sayfaya 302', (function () use ($ROOT): bool {
    $s = array_keys(nav_muhasebe_gruplari()['sebo'][2]);
    $i = array_search('sebo_ihracat_faturalari.php', $s, true);
    return $i !== false && ($s[$i + 1] ?? '') === 'sebo_fatura_hazirla.php' && is_file($ROOT . '/assets/nav-icons/3d/ihracat_maliyet.png');
})());
$r = cari_t_istek(['dosya' => 'sebo_fatura_hazirla.php', 'get' => ['id' => '7']]);
ok('eski Fatura Hazırlama adresi → ihracat_maliyet.php?taslak=7 (302)', $r['kod'] === 302 && in_array('Location: ihracat_maliyet.php?taslak=7', $r['basliklar'], true), json_encode($r['basliklar']));

echo "\n=== 6. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['ihracat_maliyet.php', 'config/ihracat_maliyet_core.php', 'sebo_fatura_hazirla_kaydet.php', 'config/sebo_fatura_hazirla_core.php'] as $dosya) {
    ok("$dosya: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($dosya)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($dosya)));
}
$cekirdek = $kod('config/sebo_fatura_hazirla_core.php');
preg_match_all('~\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?([a-z_]+)~i', $cekirdek, $yz);
ok('çekirdek yalnız taslak tablolarına (3 + v738 ek + v747 yüklemeleri) yazar (ayna / SEBO / kuyruk YOK)', $yz[1] && !array_diff(array_unique($yz[1]), ['sebo_fatura_taslaklari', 'sebo_fatura_taslak_satirlari', 'sebo_fatura_taslak_maliyetleri', 'sebo_fatura_taslak_ek', 'sebo_fatura_taslak_yuklemeleri']), json_encode(array_unique($yz[1])));
ok('çekirdek gönderim kuyruğuna iş koymaz', !str_contains($cekirdek, 'sebo_sync_jobs') && !str_contains($cekirdek, 'sebo_gonderim'));
$uKod = $kod('sebo_fatura_hazirla_kaydet.php');
ok('kaydet ucu: POST zorunlu, CSRF yazmadan önce, sayfa kapısı + işlem kapısı', strpos($uKod, "!== 'POST'") < strpos($uKod, 'csrf_check(') && strpos($uKod, 'csrf_check(') < strpos($uKod, 'sfh_taslak_')
    && str_contains($uKod, 'sfh_can()') && str_contains($uKod, 'sfh_islem_can($kapi[$islem])'));
ok('sayfa: detay tabloları tablo-kart, listeler pf-table; class="table" yok; sw.js /sebo_*.php önbelleğe almaz', !str_contains($kod('ihracat_maliyet.php'), 'class="table"')
    && !str_contains($kod('config/ihracat_maliyet_liste.php'), 'class="table"')
    && substr_count($kod('ihracat_maliyet.php') . $kod('config/ihracat_maliyet_ekran.php') . $kod('config/ihracat_maliyet_pencere.php'), 'tablo-kart') >= 4 && str_contains($kod('config/ihracat_maliyet_liste.php'), 'pf-table')
    && (bool)preg_match('~sebo_~', (string)file_get_contents($ROOT . '/sw.js')));
ok('JS: sunucu kuralının aynası (fire/net, tutar_elle, kg başı maliyet formülü)', (function () use ($ROOT): bool {
    $js = (string)file_get_contents($ROOT . '/assets/sebo_fatura_hazirla.js');
    return str_contains($js, "elle.value = '1'") && str_contains($js, "B[u + '|' + amb] || 0) / (sf + ortakSafi(tr,") && str_contains($js, 'grup.D / safiT') && str_contains($js, 'data-onay');
})());

siparis_test_bitir();
