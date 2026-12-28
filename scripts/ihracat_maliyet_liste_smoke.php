<?php
// =========================================================
// scripts/ihracat_maliyet_liste_smoke.php — İhracat ve Maliyet Aşama 2 (Liste) testleri (geçici SQLite)
//   1) Ara parametresi: belge_no (sayısal tam eşleşme), fatura_no, takip_no, cari ad/kod, açıklama,
//      bağlı araç yüklemesinin plaka ve parti_no'su; LIKE kaçışları (!, %, _)
//   2) Eski parametre adları (belge, fatura, cari, takip, doviz, maliyetsiz, silinen)
//   3) Yüklemeler ve Taslaklar süzgeçleri (bas, bit, ara, durum), satır tıklama, limit sabiti
//   3b) Ekle (F2) → Yükleme seç penceresi (?secim=1): sıra, sütunlar, yarım kalan, süzgeç, yetki kapısı
//   4) Maliyet yetkisi olmayan kullanıcı: HTML, data-*, CSV, XLSX ve ?canli= yanıtında Maliyet/K/Z SIZINTISI YOK
//   5) Excel (CSV + XLSX): reports.export kapısı, süzgecin TAMAMI (>100 satır, yalnız sayfa 1 değil),
//      sayı/tarih tipleri, maliyet yok / kur yok boş hücre + Durum sütunu, 3 sekmenin 3'ü
//   6) Canlı yenileme (?canli=): aynı iz → kısa yanıt; farklı iz → satır + özet verisi; sekme başına iz
//   7) ihracat_maliyet_tercih.php: GET reddi, yetkisiz reddi, CSRF reddi, yabancı anahtar reddi, geçerli kayıt
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/ihracat_maliyet_core.php';
require_once $ROOT . '/config/ihracat_maliyet_yukleme_sec.php';
require_once $ROOT . '/config/kullanici_tercih.php';
require_once $ROOT . '/config/kullanici_ayar.php';
require_once $ROOT . '/vendor/autoload.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
if (!$CARI_T_MEVCUT) {
    cari_t_sema_kur($db);
    $db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
    $db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
    $db->exec("CREATE TABLE kullanici_tercihleri (user_id INT NOT NULL, anahtar TEXT NOT NULL, deger TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (user_id, anahtar))");
}
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void {
    [$c, $ix] = siparis_ddl_sqlite($ddl);
    $p->exec($c);
    foreach ($ix as $x) $p->exec($x);
};
sebo_kopru_migrate($db);

$simdi = date('Y-m-d H:i:s');
$bugun = date('Y-m-d');
$dun = date('Y-m-d', strtotime('-1 day'));
$eski = date('Y-m-d', strtotime('-5 days'));
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;
$sayfa = static fn(array $s = []) => cari_t_istek($s + ['dosya' => 'ihracat_maliyet.php']);
$tercihUc = static fn(array $s = []) => cari_t_istek($s + ['dosya' => 'ihracat_maliyet_tercih.php']);

// Temel kartlar + yüklemeler + faturalar
$kart = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ozet_hash, ilk_gorulme) VALUES (?, ?, ?, ?, ?, 'x', ?)");
foreach ([
    ['cari', 91, 'C-ALPHA', 'ALPHA MEYVE LTD'],
    ['cari', 92, 'C-BETA',  'BETA TARIM AŞ'],
    ['stok', 5,  'ELMA',    'ELMA STARKING'],
    ['ambalaj', 7, 'KASA7', 'PLASTİK KASA'],
] as [$t, $r, $k, $a]) {
    $kart->execute([$t, (string)$r, $r, $k, $a, $simdi]);
}

$yk = $db->prepare("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, plaka, dov_ref, dov_kuru, ftr_ref, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, ?, ?, 10, 500, 5200, 200, 5000, ?, 2, 40, ?, 0, 0, ?, '', ?, ?, ?)");
// 901 (fatura 1001'e bağlı) · 902 (fatura 1002'ye bağlı) · 903 (faturasız, taslaksız) · 904 (faturasız, taslaklı)
$yk->execute([901, $bugun, 5501, 'PRT-ALPHA-1', 91, '34 ABC 901', 1001, 'h901', $simdi, $simdi, $simdi]);
$yk->execute([902, $dun,   5502, 'PRT-BETA-2',  92, '06 XYZ 902', 1002, 'h902', $simdi, $simdi, $simdi]);
$yk->execute([903, $bugun, 5503, 'PRT-ACIK-3',  91, '35 EGE 903', 0,    'h903', $simdi, $simdi, $simdi]);
$yk->execute([904, $eski,  5504, 'PRT-TAS-4',   92, '07 ANT 904', 0,    'h904', $simdi, $simdi, $simdi]);

$f = $db->prepare("INSERT INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, fatura_no, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, kdv_orani, kdv_tutari, palet, adet, safi, fire, net, takip_no, gonderici, cikis_yeri, teslim_yeri, avans, aciklama, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, ?, ?, 2, ?, ?, ?, ?, 0, 0, 10, 500, 5000, 0, 5000, ?, 'ASYA', 'ANTALYA', 'MOSKOVA', 0, ?, ?, ?, 'x', '', ?, ?, ?)");
$fd = $db->prepare("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, safi, net, fiyat, tutar, yukleme_ref) VALUES (?, ?, 1, 5, 7, 10, 500, 5000, 5000, 1, ?, ?)");

// 1001: normal USD, belge 500, fatura 7001, maliyetli
$f->execute([1001, $bugun, 500,  7001, 91, 'USD', 40, 2000, 30000, 'TKP-ALPHA', 'ACIKLAMA OZEL 100%', 0, 0, $simdi, $simdi, $simdi]);
$fd->execute([10011, 1001, 2000, 901]);
// 1002: maliyeti yok EUR, belge 5001 (500 aranınca gelmemeli!), fatura 7002
$f->execute([1002, $dun,   5001, 7002, 92, 'EUR', 45, 1000, 0,     'TKP-BETA',  'SEVK NOTU BETA',     0, 0, $simdi, $simdi, $simdi]);
$fd->execute([10021, 1002, 1000, 902]);
// 1003: kuru yok RUB, belge 5002, maliyet 12345
$f->execute([1003, $eski,  5002, 7003, 91, 'RUB', 1,  80000, 12345, 'TKP-RUB',  'KURSUZ FATURA',      0, 0, $simdi, $simdi, $simdi]);
// 1004: silindi
$f->execute([1004, $bugun, 5003, 7004, 92, 'USD', 40, 500,   5000,  'TKP-SIL',  'SILINEN KAYIT',      0, 1, $simdi, $simdi, $simdi]);

// Taslaklar: 1) normal taslak (yk 904), 2) düzeltme taslağı (yk 901, sebo_ref 1001), 3) yükleme değişti (yk 903'e farklı hash)
$db->prepare("INSERT INTO sebo_fatura_taslaklari (yukleme_ref, yukleme_hash, tarih, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, net, aciklama, durum, sebo_ref, created_at)
    VALUES (?, ?, ?, ?, 2, 'USD', 40, 1500, 20000, 3000, '', 'taslak', ?, ?)")
    ->execute([904, 'h904', $eski, 92, null, $simdi]);
$tidNormal = (int)$db->lastInsertId();
$db->prepare("INSERT INTO sebo_fatura_taslaklari (yukleme_ref, yukleme_hash, tarih, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, net, aciklama, durum, sebo_ref, created_at)
    VALUES (?, ?, ?, ?, 2, 'USD', 40, 2000, 30000, 5000, '', 'taslak', ?, ?)")
    ->execute([901, 'h901', $bugun, 91, 1001, $simdi]);
$tidDuz = (int)$db->lastInsertId();

echo "=== 1. Ara parametresi (her alan + sayısal tam eşleşme + LIKE kaçış) ===\n";
$refs = static fn(array $l): array => array_map('intval', array_column($l['satirlar'], 'sebo_ref'));
ok('ara sayısal belge_no tam eşleşir (500 → 1001, 5001 GELMEZ)', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => '500']))) === [1001]);
ok('ara sayısal fatura_no tam eşleşir (7002 → 1002)', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => '7002']))) === [1002]);
ok('ara takip_no bulur', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => 'TKP-RUB']))) === [1003]);
ok('ara cari adı bulur', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => 'BETA TARIM']))) === [1002]);
ok('ara cari kodu bulur', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => 'C-ALPHA']))) === [1001, 1003]);
ok('ara açıklama + % LIKE kaçışı yalnız gerçek % içeren kaydı bulur', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => '100%']))) === [1001]);
ok('ara bağlı yükleme plakası bulur (06 XYZ 902 → 1002)', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => '06 XYZ 902']))) === [1002]);
ok('ara bağlı yükleme parti_no bulur (PRT-ALPHA-1 → 1001)', $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => 'PRT-ALPHA-1']))) === [1001]);

// Ek 2: Ara kutusuna yalnız sayı yazılırsa belge_no / fatura_no tam eşleşmesi tarih aralığı dışında da bulunur; öteki aramalarda tarih aralığı geçerli
$cokEski = date('Y-m-d', strtotime('-180 days'));
$f->execute([1005, $cokEski, 88500, 99700, 91, 'USD', 40, 1200, 10000, 'TKP-ESKI', 'COK ESKI FATURA', 0, 0, $simdi, $simdi, $simdi]);
ok('Ek 2 sayısal ara belge_no tarih aralığı dışında da bulunur (88500 → 1005)',
    $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => '88500']))) === [1005]);
ok('Ek 2 sayısal ara fatura_no tarih aralığı dışında da bulunur (99700 → 1005)',
    $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => '99700']))) === [1005]);
ok('Ek 2 sayısal olmayan ara tarih aralığına uyar (TKP-ESKI son 30 günde GELMEZ)',
    $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['ara' => 'TKP-ESKI']))) === []);
$rEk2Sayfa = $sayfa(['get' => ['ara' => '88500']]);
ok('Ek 2 sayısal ara ekranında tarih aralığı bilgi notu ve eski kayıt görünür',
    str_contains($rEk2Sayfa['govde'], 'Sayısal arama: Belge No / Fatura No tam eşleşmesinde tarih aralığı uygulanmadı.')
    && str_contains($rEk2Sayfa['govde'], 'data-href="ihracat_maliyet.php?ref=1005"'));
$db->exec('DELETE FROM sebo_ihracat_faturalari WHERE sebo_ref = 1005');

echo "\n=== 2. Eski süzgeç parametreleri + etkin etiketler ===\n";
$rMalSiz = $sayfa(['get' => ['maliyetsiz' => '1']]);
ok('eski belge + fatura + cari + takip + doviz + maliyetsiz + silinen çalışır',
    $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['belge' => '500']))) === [1001]
    && $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['fatura' => '7002']))) === [1002]
    && $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['cari' => 'BETA']))) === [1002]
    && $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['takip' => 'TKP-ALPHA']))) === [1001]
    && $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['doviz' => 'EUR']))) === [1002]
    && str_contains($rMalSiz['govde'], 'data-href="ihracat_maliyet.php?ref=1002"') && !str_contains($rMalSiz['govde'], 'data-href="ihracat_maliyet.php?ref=1001"')
    && in_array(1004, $refs(sebo_fatura_liste($db, sebo_fatura_suzgec(['silinen' => '1']))), true));
$rChip = $sayfa(['get' => ['doviz' => 'EUR', 'ara' => 'BETA']]);
ok('etkin süzgeç etiketleri tek tek kaldırılabilir', str_contains($rChip['govde'], 'Döviz: EUR') && str_contains($rChip['govde'], 'Ara: BETA') && str_contains($rChip['govde'], 'im-aktif-suzgecler'));

echo "\n=== 2b. Üst taraf SEBO'daki gibi iki sıra: düğmeler + mavi çubuk (Ara, Bitiş ve başlık yok) ===\n";
$cubuk = static function (string $g): string { return preg_match('/<form method="get"[^>]*id="imFiltre">(.*?)<\/form>/s', $g, $m) ? $m[1] : ''; };
$arac = static function (string $g): string { return preg_match('/<div class="pf-toolbar im-pf-araclar"[^>]*>(.*?)<form method="get"/s', $g, $m) ? $m[1] : ''; };
$dugme = static fn(string $a): array => preg_match_all('/data-im="(\w+)"/', $a, $m) ? $m[1] : [];
$cb = $ar = [];
foreach (['faturalar', 'yuklemeler', 'taslaklar'] as $s2) { $g2 = $sayfa(['get' => ['sekme' => $s2]])['govde']; $cb[$s2] = $cubuk($g2); $ar[$s2] = $arac($g2); }
ok('üst sıra: F2 - Ekle · Çoğalt · F3 - Sil · Bul · Düzelt, sağda Yazdır (sekmeye uymayan düğme yok)',
    $dugme($ar['faturalar']) === ['cogalt', 'sil', 'bul', 'duzelt', 'yazdir'] && $dugme($ar['taslaklar']) === ['sil', 'bul', 'duzelt', 'yazdir'] && $dugme($ar['yuklemeler']) === ['bul', 'duzelt', 'yazdir']
    && strpos($ar['faturalar'], 'F2 - Ekle') < strpos($ar['faturalar'], '>Çoğalt<') && str_contains($ar['faturalar'], '>F3 - Sil<') && str_contains($ar['faturalar'], '>Düzelt<') && str_contains($ar['yuklemeler'], '>Fatura aç<'),
    json_encode(array_map($dugme, $ar)));
ok('mavi çubuk: üç sekmede Belge No kutusu + Getir', !array_filter($cb, static fn(string $c): bool => !str_contains($c, 'name="belge"') || !str_contains($c, 'class="pf-getir">Getir<')));
ok('üç sekmede de Ara kutusu, Bitiş ve başlık yok; düğmeler mavi çubukta değil', !array_filter($cb, static fn(string $c): bool => $c === '' || str_contains($c, 'type="search"')
    || str_contains($c, 'Bitiş') || str_contains($c, '<h1') || str_contains($c, 'data-im="')));
ok('Faturalar: "Başlangıç Tarihi" + "Silinenleri Göster"; Yüklemeler: yalnız "Başlangıç Tarihi"; Taslaklar: tarih yok',
    str_contains($cb['faturalar'], 'Başlangıç Tarihi <input type="date" name="bas"') && str_contains($cb['faturalar'], 'Silinenleri Göster')
    && str_contains($cb['yuklemeler'], 'Başlangıç Tarihi <input type="date" name="bas"') && !str_contains($cb['yuklemeler'], 'Silinenleri')
    && !str_contains($cb['taslaklar'], 'type="date"'));
$suz2 = sebo_fatura_suzgec([]);
ok('Faturalar bitiş tarihi olmadan son 30 günü açar', $suz2['bit'] === '' && $suz2['bas'] === date('Y-m-d', strtotime('-29 days')), json_encode($suz2));
foreach (['faturalar', 'yuklemeler'] as $s2) {
    $g2 = $sayfa(['get' => ['sekme' => $s2, 'bas' => $eski, 'bit' => $dun, 'ara' => 'BETA']])['govde'];
    ok("$s2: eski bağlantıdaki bit / ara etikette görünür, tarih değişince düşmez", str_contains($g2, 'Bitiş: ' . date('d.m.Y', strtotime($dun))) && str_contains($g2, 'Ara: BETA')
        && str_contains($cubuk($g2), '<input type="hidden" name="bit" value="' . $dun . '">') && str_contains($cubuk($g2), '<input type="hidden" name="ara" value="BETA">'));
}
$satirlar2 = static fn(string $g): array => preg_match_all('/<tr[^>]*data-record-id="(\w+)"/', $g, $m) ? $m[1] : [];
$gBel = $sayfa(['get' => ['bas' => $bugun, 'belge' => '500']])['govde'];
ok('Belge No kutusu faturayı numarasıyla bulur, kutuda yazılı kalır', $satirlar2($gBel) === ['f1001'] && str_contains($cubuk($gBel), 'name="belge"') && str_contains($cubuk($gBel), 'value="500"')
    && !str_contains($cubuk($gBel), '<input type="hidden" name="belge"'), json_encode($satirlar2($gBel)));
$gP = $sayfa(['get' => ['bas' => $eski]])['govde'];
ok('Plaka / Dorse ve Parti No sütunu bağlı yüklemeden gelir', str_contains($gP, 'data-col="plaka" data-value="34 ABC 901"') && str_contains($gP, 'data-col="parti_no" data-value="PRT-ALPHA-1"'));
$gB = $sayfa(['get' => ['bas' => $eski, 'k' => ['plaka' => 'icinde:06 XYZ']]])['govde'];
ok('Bul plakada arar', str_contains($gB, '?ref=1002"') && !str_contains($gB, '?ref=1001"'), (string)preg_match_all('/\?ref=\d+/', $gB));
$csvP = $sayfa(['get' => ['bas' => $eski, 'export' => 'csv']])['govde'];
ok('Excel dosyasında plaka ve parti var', str_contains($csvP, 'Plaka / Dorse') && str_contains($csvP, '06 XYZ 902') && str_contains($csvP, 'PRT-BETA-2'));

echo "\n=== 3. Yüklemeler ve Taslaklar sekmeleri ===\n";
$db->prepare("INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, ozet, guncelleme) VALUES ('maliyet', 1, ?, '{}', ?)")->execute([$simdi, $simdi]);
ok('yüklemeler ara: belge_no / cari / parti / plaka + bit tarih süzgeci',
    count(sfh_yukleme_adaylari($db, ['bas' => $eski, 'ara' => '5503'])) === 1
    && count(sfh_yukleme_adaylari($db, ['bas' => $eski, 'ara' => 'BETA TARIM'])) === 1
    && count(sfh_yukleme_adaylari($db, ['bas' => $eski, 'ara' => 'PRT-ACIK-3'])) === 1
    && count(sfh_yukleme_adaylari($db, ['bas' => $eski, 'ara' => '07 ANT 904'])) === 1
    && count(sfh_yukleme_adaylari($db, ['bas' => $eski, 'bit' => $eski])) === 1);
$rYuk = $sayfa(['get' => ['sekme' => 'yuklemeler', 'bas' => $eski]]);
ok('yüklemeler ekranı: taslaklı satır taslağa gider, taslaksız satır faturayı açar, Belge No araç yüklemesine gider; Fatura aç düğmesi ve alt kartlar var',
    str_contains($rYuk['govde'], 'data-href="ihracat_maliyet.php?taslak=' . $tidNormal . '"')
    && str_contains($rYuk['govde'], 'data-fatura-ac="903"')
    && !str_contains($rYuk['govde'], 'data-href="record_view.php?sebo=903"')
    && str_contains($rYuk['govde'], 'href="record_view.php?sebo=903"')
    && str_contains($rYuk['govde'], '>Fatura aç<')
    && str_contains($rYuk['govde'], 'data-sum="yukleme">2</strong>')
    && str_contains($rYuk['govde'], 'data-sum="palet">20</strong>')
    && str_contains($rYuk['govde'], 'data-sum="safi">10000</strong>'));
ok('taslaklar ara (belge_no, plaka, cari) ve durum süzgeci (taslak / duzeltme)',
    count(sfh_taslak_liste($db, ['ara' => '5504'])) === 1
    && count(sfh_taslak_liste($db, ['ara' => '34 ABC 901'])) === 1
    && count(sfh_taslak_liste($db, ['ara' => 'ALPHA'])) === 1
    && count(sfh_taslak_liste($db, ['durum' => 'taslak'])) === 1
    && count(sfh_taslak_liste($db, ['durum' => 'duzeltme'])) === 1);
$gBY = $sayfa(['get' => ['sekme' => 'yuklemeler', 'bas' => $bugun, 'belge' => '5503']])['govde'];
$gBT = $sayfa(['get' => ['sekme' => 'taslaklar', 'belge' => '5504']])['govde'];
ok('Belge No kutusu yüklemede (tarihe bakmadan) ve taslakta da çalışır', $satirlar2($gBY) === ['y903'] && $satirlar2($gBT) === ['t' . $tidNormal]
    && $satirlar2($sayfa(['get' => ['sekme' => 'taslaklar', 'belge' => '550']])['govde']) === [], json_encode([$satirlar2($gBY), $satirlar2($gBT)]));
$rTas = $sayfa(['get' => ['sekme' => 'taslaklar']]);
ok('taslaklar ekranı: belge_no · plaka ana metin + #id küçük yanında + alt kartlar',
    str_contains($rTas['govde'], '<b>5504 · 07 ANT 904</b></a> <small class="im-taslak-no">#' . $tidNormal . '</small>')
    && str_contains($rTas['govde'], 'data-sum="taslak">2</strong>')
    && str_contains($rTas['govde'], 'data-sum="maliyet">50.000,00</strong>'));

echo "\n=== 3b. Ekle (F2) → Yükleme seç penceresi ===\n";
ok('varsayılan başlangıç: sezon başı 1 Ekim; sezonun ilk haftalarında en az 60 gün; 1 Ekim öncesinde geçen sezon',
    sfh_yukleme_bas('2026-12-26') === '2026-10-01' && sfh_yukleme_bas('2026-10-05') === '2026-08-06'
    && sfh_yukleme_bas('2026-09-30') === '2025-10-01' && sfh_yukleme_bas('2027-03-10') === '2026-10-01',
    json_encode(array_map('sfh_yukleme_bas', ['2026-12-26', '2026-10-05', '2026-09-30', '2027-03-10'])));
$sekmeler = ['faturalar', 'yuklemeler', 'taslaklar'];
$ekleVar = $rozet = true;
foreach ($sekmeler as $s3) {
    $g3 = $sayfa(['get' => ['sekme' => $s3]])['govde'];
    $ekleVar = $ekleVar && preg_match('/<a href="[^"]*sekme=yuklemeler" id="imAddBtn"[^>]*data-yukleme-sec/', $g3) === 1
        && str_contains($g3, 'F2 - Ekle') && str_contains($g3, 'id="imysDialog"') && str_contains($g3, 'ihracat-maliyet-yukleme-sec.js');
    $rozet = $rozet && preg_match('/Faturası kesilmemiş yüklemeler\s*<[^>]*>\s*2\s*</u', $g3) === 1;
}
ok('üç sekmede de "F2 - Ekle" düğmesi ve Yükleme seç penceresi var', $ekleVar);
ok('sekme sayacı faturası kesilmemiş yüklemeleri sayar (2)', $rozet && sfh_yukleme_say($db) === 2);
$sec = static fn(array $g = [], array $s = []) => $sayfa($s + ['get' => ['secim' => '1'] + $g]);
$rSec = $sec();
$jSec = json_decode($rSec['govde'], true) ?: [];
$hSec = (string)($jSec['html'] ?? '');
ok('pencere: yalnız faturası kesilmemişler, SEBO sırası (eski üstte, en yeni altta)', ($jSec['ok'] ?? false) === true && $jSec['say'] === 2
    && !str_contains($hSec, '5501') && strpos($hSec, 'data-ref="904"') !== false && strpos($hSec, 'data-ref="904"') < strpos($hSec, 'data-ref="903"'), $rSec['govde']);
preg_match_all('/data-col="([a-z_]+)"/', substr($hSec, 0, (int)strpos($hSec, '</tr>')), $mKol);
ok('pencere sütunları tanımla aynı sırada', $mKol[1] === array_merge(['isaret'], array_keys(im_yukleme_kolonlar())), implode(',', $mKol[1]));
ok('yarım kalan fatura işaretli ve kendi taslağına gider; ötekinde taslak bağı yok',
    preg_match('/data-ref="904" data-taslak="ihracat_maliyet\.php\?taslak=' . $tidNormal . '"/', $hSec) === 1 && substr_count($hSec, 'yarım kaldı') === 1
    && preg_match('/data-ref="903" data-grup="\d+\|\d+">/', $hSec) === 1 && substr_count($hSec, 'type="checkbox"') === 1);
$ref3 = static function (array $g) use ($sec): array { preg_match_all('/data-ref="(\d+)"/', (string)(json_decode($sec($g)['govde'], true)['html'] ?? ''), $m); return $m[1]; };
ok('pencere süzgeci: belge no, ara, başlangıç', $ref3(['belge' => '5503']) === ['903'] && $ref3(['ara' => 'BETA TARIM']) === ['904'] && $ref3(['bas' => $bugun]) === ['903']
    && $ref3(['belge' => '%']) === [] && $ref3(['bas' => 'bozuk']) !== []);
$secGor = ['admin' => false, 'perms' => ['muhasebe.sebo_fatura_hazirla.read', 'muhasebe.sebo_yukleme_fisleri.read']];
$rSecGor = $sec([], $secGor);
ok('Ekle yetkisi yoksa pencere ucu 403 ve satır vermez', $rSecGor['kod'] === 403 && !str_contains($rSecGor['govde'], '5503'));
$gGor = $sayfa($secGor + ['get' => ['sekme' => 'yuklemeler', 'bas' => $eski]])['govde'];
ok('Ekle yetkisi yoksa Ekle düğmesi ve pencere yok; satır araç yüklemesine gider', !str_contains($gGor, 'imAddBtn') && !str_contains($gGor, 'imysDialog')
    && !str_contains($gGor, 'data-fatura-ac') && str_contains($gGor, 'data-href="record_view.php?sebo=903"'));

echo "\n=== 4. Yetkisiz kullanıcıda Maliyet ve K/Z SIZINTISI YOK (HTML, data-*, CSV, XLSX, ?canli=) ===\n";
$yetkisizPerms = ['muhasebe.sebo_ihracat_faturalari.read', 'reports.export'];
$rHtmlNo = $sayfa(['admin' => false, 'perms' => $yetkisizPerms]);
preg_match('/data-canli-depo="([^"]*)"/', $rHtmlNo['govde'], $mDepoNo);
$depoNo = html_entity_decode($mDepoNo[1] ?? '', ENT_QUOTES, 'UTF-8');
$rCsvNo = $sayfa(['admin' => false, 'perms' => $yetkisizPerms, 'get' => ['export' => 'csv']]);
$rXlsxNo = $sayfa(['admin' => false, 'perms' => $yetkisizPerms, 'get' => ['export' => 'xlsx']]);
$rCanliNo = $sayfa(['admin' => false, 'perms' => $yetkisizPerms, 'get' => ['canli' => 'eski', 'canli_depo' => $depoNo]]);
ok('yetkisiz HTML: Maliyet/K/Z sütunları, kartları, rozetleri ve değerleri YOK',
    !str_contains($rHtmlNo['govde'], 'Maliyet (TL)') && !str_contains($rHtmlNo['govde'], 'K/Z (TL)')
    && !str_contains($rHtmlNo['govde'], 'data-col="maliyet"') && !str_contains($rHtmlNo['govde'], 'data-col="kz"')
    && !str_contains($rHtmlNo['govde'], 'data-sum="maliyet"') && !str_contains($rHtmlNo['govde'], 'data-sum="kz"')
    && !str_contains($rHtmlNo['govde'], '30.000,00') && !str_contains($rHtmlNo['govde'], '50.000,00')
    && !str_contains($rHtmlNo['govde'], '12.345') && !str_contains($rHtmlNo['govde'], 'maliyet yok'));
ok('yetkisiz data-*: data-mal / data-kz / data-mal-yok / data-kz-durum YOK',
    !str_contains($rHtmlNo['govde'], 'data-mal') && !str_contains($rHtmlNo['govde'], 'data-kz'));
ok('yetkisiz CSV: Maliyet/K/Z başlığı ve tutarı YOK',
    str_starts_with($rCsvNo['govde'], "\xEF\xBB\xBF")
    && !str_contains($rCsvNo['govde'], 'Maliyet') && !str_contains($rCsvNo['govde'], 'K/Z')
    && !str_contains($rCsvNo['govde'], '30000') && !str_contains($rCsvNo['govde'], '12345')
    && !str_contains($rCsvNo['govde'], 'maliyet yok'));
$tmpXNo = tempnam(sys_get_temp_dir(), 'im_xno_') . '.xlsx';
file_put_contents($tmpXNo, $rXlsxNo['govde']);
$ssNo = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpXNo);
$arrNo = $ssNo->getActiveSheet()->toArray(null, false, false, false);
$flatNo = json_encode($arrNo, JSON_UNESCAPED_UNICODE);
@unlink($tmpXNo);
ok('yetkisiz XLSX: geçerli çalışma kitabı ve Maliyet/K/Z sütunu/değeri YOK',
    count($arrNo) >= 5 && !str_contains($flatNo, 'Maliyet') && !str_contains($flatNo, 'K/Z')
    && !str_contains($flatNo, '30000') && !str_contains($flatNo, '12345') && !str_contains($flatNo, 'maliyet yok'));
ok('yetkisiz ?canli=: JSON yanıtta Maliyet/K/Z ve data-mal/data-kz YOK',
    str_contains($rCanliNo['govde'], '"ok":true') && str_contains($rCanliNo['govde'], '"html":')
    && !str_contains($rCanliNo['govde'], 'kz_maliyet') && !str_contains($rCanliNo['govde'], 'maliyetsiz')
    && !str_contains($rCanliNo['govde'], 'data-mal') && !str_contains($rCanliNo['govde'], 'data-kz')
    && !str_contains($rCanliNo['govde'], '30.000,00') && !str_contains($rCanliNo['govde'], '12345'));

echo "\n=== 5. Excel: reports.export reddi, tüm süzgeç (>100 satır), tipler ve Durum sütunu ===\n";
$exportsuz = ['muhasebe.sebo_ihracat_faturalari.read', 'ui.sebo.fatura_maliyet', 'muhasebe.sebo_fatura_hazirla.read'];
ok('reports.export olmadan CSV/XLSX indirme 3 sekmede de reddedilir',
    $yasak($sayfa(['admin' => false, 'perms' => $exportsuz, 'get' => ['export' => 'csv']]))
    && $yasak($sayfa(['admin' => false, 'perms' => $exportsuz, 'get' => ['export' => 'xlsx']]))
    && $yasak($sayfa(['admin' => false, 'perms' => $exportsuz, 'get' => ['sekme' => 'taslaklar', 'export' => 'xlsx']]))
    && $yasak($sayfa(['admin' => false, 'perms' => $exportsuz, 'get' => ['sekme' => 'yuklemeler', 'export' => 'csv']])));

// Yetkili XLSX: tarih/sayı tipleri, maliyet yok / kur yok boş hücre + Durum sütunu
$rXlsxOk = $sayfa(['get' => ['export' => 'xlsx']]);
$tmpXOk = tempnam(sys_get_temp_dir(), 'im_xok_') . '.xlsx';
file_put_contents($tmpXOk, $rXlsxOk['govde']);
$ssOk = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpXOk);
$shOk = $ssOk->getActiveSheet();
$rowsOk = $shOk->toArray(null, false, false, false);
@unlink($tmpXOk);
$hdrIdx = null;
foreach ($rowsOk as $ri => $rw) { if (($rw[0] ?? '') === 'Tarih') { $hdrIdx = $ri; break; } }
$hdr = $hdrIdx !== null ? $rowsOk[$hdrIdx] : [];
$iBelge = array_search('Belge No', $hdr, true);
$iTl = array_search('Tutar (TL)', $hdr, true);
$iMal = array_search('Maliyet (TL)', $hdr, true);
$iKz = array_search('K/Z (TL)', $hdr, true);
$iDur = array_search('Durum', $hdr, true);
$satirByBelge = [];
if ($hdrIdx !== null) {
    for ($ri = $hdrIdx + 1; $ri < count($rowsOk); $ri++) {
        $bn = (string)($rowsOk[$ri][$iBelge] ?? '');
        if (in_array($bn, ['500', '5001', '5002'], true)) $satirByBelge[$bn] = ['r' => $ri + 1, 'v' => $rowsOk[$ri]];
    }
}
$tarihTip = isset($satirByBelge['500']) ? $shOk->getCell('A' . $satirByBelge['500']['r'])->getDataType() : '';
ok('yetkili XLSX: tarih/tutar sayısal, maliyet yok ve kur yok hücreleri BOŞ ve Durum sütununda yazar',
    $hdrIdx !== null && $iDur !== false && isset($satirByBelge['500'], $satirByBelge['5001'], $satirByBelge['5002'])
    && $tarihTip === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC
    && (float)$satirByBelge['500']['v'][$iKz] === 50000.0
    && $satirByBelge['5001']['v'][$iMal] === null && $satirByBelge['5001']['v'][$iKz] === null && str_contains((string)$satirByBelge['5001']['v'][$iDur], 'maliyet yok')
    && $satirByBelge['5002']['v'][$iTl] === null && $satirByBelge['5002']['v'][$iKz] === null && str_contains((string)$satirByBelge['5002']['v'][$iDur], 'kur yok'),
    json_encode($satirByBelge, JSON_UNESCAPED_UNICODE));

// Taslaklar + Yüklemeler CSV/XLSX
ok('taslaklar ve yüklemeler CSV/XLSX iner',
    str_contains($sayfa(['get' => ['sekme' => 'taslaklar', 'export' => 'csv']])['govde'], '5504')
    && str_contains($sayfa(['get' => ['sekme' => 'yuklemeler', 'bas' => $eski, 'export' => 'csv']])['govde'], '35 EGE 903')
    && str_starts_with($sayfa(['get' => ['sekme' => 'taslaklar', 'export' => 'xlsx']])['govde'], 'PK')
    && str_starts_with($sayfa(['get' => ['sekme' => 'yuklemeler', 'bas' => $eski, 'export' => 'xlsx']])['govde'], 'PK'));

// Excel satır sayısı = süzgecin TAMAMI (>100 satır, sayfa=1 olsa bile 105 satır iner)
$db->beginTransaction();
for ($i = 0; $i < 105; $i++) {
    $f->execute([2000 + $i, $bugun, 9000 + $i, 19000 + $i, 91, 'USD', 40, 100, 1000, 'TKP-BULK', 'TOPLU', 0, 0, $simdi, $simdi, $simdi]);
}
$db->commit();
$csvBulk = $sayfa(['get' => ['takip' => 'TKP-BULK', 'export' => 'csv']])['govde'];
$csvLines = array_values(array_filter(explode("\n", trim($csvBulk)), static fn(string $s): bool => $s !== ''));
ok('Excel satır sayısı süzgecin TAMAMI (ekranda sayfa başı 100, CSV\'de 105 satır + 1 başlık = 106)', count($csvLines) === 106, 'satır=' . count($csvLines));

echo "\n=== 5b. Bul (?k[sütun]=biçim:metin): Palet Fişleri kuralı, süzgecin TÜM sayfaları ===\n";
$nitelik = static fn(string $html, string $ad): string => preg_match('/data-sum="' . $ad . '">([^<]*)</', $html, $m) ? $m[1] : '?';
$kayitlar = static function (string $html): array { preg_match_all('/data-record-id="([^"]+)"/', $html, $m); return $m[1]; };
$dolu = $sayfa(['get' => ['takip' => 'TKP-BULK']]);
$sayfaVar = str_contains($dolu['govde'], 'Sayfa 1 / 2');
$sonBelge = '';
$ikinci = $sayfa(['get' => ['takip' => 'TKP-BULK', 'sayfa' => '2']]);
if (preg_match('/data-col="belge_no" data-value="(\d+)"/', $ikinci['govde'], $m)) $sonBelge = $m[1];
$bul = $sayfa(['get' => ['takip' => 'TKP-BULK', 'k' => ['belge_no' => 'esit:' . $sonBelge]]]);
ok('ikinci sayfadaki kayıt Bul ile birinci sayfada bulunur; Fatura kartı ve sayfalama süzülmüş kümeye uyar',
    $sayfaVar && $sonBelge !== '' && count($kayitlar($bul['govde'])) === 1 && $nitelik($bul['govde'], 'fatura') === '1' && !str_contains($bul['govde'], 'Sayfa 1 /'), $sonBelge);
$bulCsv = $sayfa(['get' => ['takip' => 'TKP-BULK', 'k' => ['belge_no' => 'esit:' . $sonBelge], 'export' => 'csv']]);
ok('Excel Bul süzgecine uyar (1 başlık + 1 satır) ve indirme bağlantısı süzgeci taşır',
    count(array_filter(explode("\n", trim($bulCsv['govde'])))) === 2 && str_contains($bul['govde'], 'k%5Bbelge_no%5D=esit%3A' . $sonBelge));
$bulYok = $sayfa(['get' => ['k' => ['cari' => 'icinde:HİÇBÖYLEYOK']]]);
ok('hiçbir satır uymazsa liste boş, kart 0 ve kaldırma yolu yazar', $kayitlar($bulYok['govde']) === [] && $nitelik($bulYok['govde'], 'fatura') === '0' && str_contains($bulYok['govde'], 'alttaki × işaretine basın'));
$bulBeta = $sayfa(['get' => ['k' => ['cari' => 'akilli:beta tarım']]]);
ok('akıllı arama büyük/küçük harf ayırmaz; süzgeç sayfaya (IM_LISTE.suz) ve tarih formuna taşınır',
    $kayitlar($bulBeta['govde']) === ['f1002'] && str_contains($bulBeta['govde'], '"suz":{"cari":{"mod":"akilli","metin":"beta tarım"}}')
    && str_contains($bulBeta['govde'], '<input type="hidden" name="k[cari]" value="akilli:beta tarım">'));
$ayirt = $sayfa(['get' => ['ara' => '500']]);
preg_match('/data-col="tutar" data-value="([^"]*)"/', $ayirt['govde'], $mT);
$tam = preg_replace('/[.]|,00$/', '', $mT[1] ?? '');
ok('sayı sütununda ayraçsız yazılan tutar bulunur (data-value = ekranda görünen metin)',
    str_contains($mT[1] ?? '', ',') && in_array('f1001', $kayitlar($sayfa(['get' => ['k' => ['tutar' => 'esit:' . $tam]]])['govde']), true), ($mT[1] ?? '') . ' / ' . $tam);
$bulMalYok = $sayfa(['get' => ['k' => ['maliyet' => 'icinde:maliyet yok']]]);
$izinsiz = ['admin' => false, 'perms' => ['muhasebe.sebo_ihracat_faturalari.read']];
$bulMalNo = $sayfa($izinsiz + ['get' => ['k' => ['maliyet' => 'icinde:maliyet yok']]]);
ok('maliyeti olmayan faturalar Maliyet sütununda aranır; maliyet yetkisi yoksa aynı süzgeç yok sayılır ve sızmaz',
    count($kayitlar($bulMalYok['govde'])) > 0 && substr_count($bulMalYok['govde'], 'data-mal-yok="0"') === 0
    && $kayitlar($bulMalNo['govde']) === $kayitlar($sayfa($izinsiz + ['get' => []])['govde']) && !str_contains($bulMalNo['govde'], 'maliyet yok'));
$tumHtml = $sayfa(['get' => ['takip' => 'TKP-BULK', 'tum' => '1']]);
ok('Yazdır için ?tum=1 bütün sayfaları tek listede verir', count($kayitlar($tumHtml['govde'])) === 105, (string)count($kayitlar($tumHtml['govde'])));
$yk = $sayfa(['get' => ['sekme' => 'yuklemeler']]);
$ykId = $kayitlar($yk['govde']);
preg_match('/data-record-id="' . ($ykId[0] ?? '-') . '".*?data-col="belge_no" data-value="([^"]*)"/s', $yk['govde'], $mY);
$ykBul = $sayfa(['get' => ['sekme' => 'yuklemeler', 'k' => ['belge_no' => 'esit:' . ($mY[1] ?? '')]]]);
ok('yüklemeler ve taslaklar sekmesinde de Bul listeyi ve kartları birlikte süzer',
    $kayitlar($ykBul['govde']) === [$ykId[0] ?? '-'] && $nitelik($ykBul['govde'], 'yukleme') === '1'
    && $kayitlar($sayfa(['get' => ['sekme' => 'taslaklar', 'k' => ['cari' => 'icinde:HİÇBÖYLEYOK']]])['govde']) === []);
ok('Süzgeç paneli yok; Silinenleri Göster kutusu ve Düzelt / Bul düğmeleri yerinde',
    !str_contains($dolu['govde'], 'imSuzgec') && !str_contains($dolu['govde'], 'imBulKolon') && preg_match('/pf-f-chk">Silinenleri Göster <input type="checkbox" name="silinen"/', $dolu['govde']) === 1
    && str_contains($dolu['govde'], 'data-im="duzelt"') && str_contains($dolu['govde'], 'data-im="bul"'));
$eski = $sayfa(['get' => ['doviz' => 'EUR', 'maliyetsiz' => '1']]);
ok('eski bağlantı süzgeçleri tarih değişince düşmez (gizli alan)', str_contains($eski['govde'], '<input type="hidden" name="doviz" value="EUR">') && str_contains($eski['govde'], '<input type="hidden" name="maliyetsiz" value="1">'));

$db->exec('DELETE FROM sebo_ihracat_faturalari WHERE sebo_ref >= 2000');

echo "\n=== 6. Canlı yenileme (?canli=) ===\n";
$rPageF = $sayfa([]);
preg_match('/data-canli-iz="([0-9a-f]{32})"/', $rPageF['govde'], $mF);
preg_match('/data-canli-depo="([^"]*)"/', $rPageF['govde'], $mDF);
$izF = $mF[1] ?? '';
$depoF = html_entity_decode($mDF[1] ?? '', ENT_QUOTES, 'UTF-8');
$rSame = $sayfa(['get' => ['canli' => $izF, 'canli_depo' => $depoF]]);
$rDiff = $sayfa(['get' => ['canli' => '00000000000000000000000000000000', 'canli_depo' => $depoF]]);
$rPageT = $sayfa(['get' => ['sekme' => 'taslaklar']]);
preg_match('/data-canli-iz="([0-9a-f]{32})"/', $rPageT['govde'], $mT);
$izT = $mT[1] ?? '';
$jDiff = json_decode($rDiff['govde'], true);
ok('canlı: aynı ize kısa yanıt ({"ok":true,"ayni":true})', $izF !== '' && $rSame['govde'] === '{"ok":true,"ayni":true}', $rSame['govde']);
ok('canlı: farklı ize satır HTML + alt içinde özet verisi, sekmeler ayrı iz taşır',
    ($jDiff['ok'] ?? false) === true && ($jDiff['iz'] ?? '') === $izF
    && str_contains((string)($jDiff['html'] ?? ''), 'data-href="ihracat_maliyet.php?ref=1001"')
    && str_contains((string)($jDiff['alt'] ?? ''), 'data-im-canli-ozet=')
    && $izT !== '' && $izT !== $izF);

echo "\n=== 7. ihracat_maliyet_tercih.php (GET / yetki / CSRF / yabancı anahtar / geçerli kayıt) ===\n";
$rGet = $tercihUc([]);
ok('tercih ucu GET reddeder (405)', $rGet['kod'] === 405, 'kod=' . $rGet['kod']);
$rUnauth = $tercihUc(['admin' => false, 'perms' => ['records.read'], 'post' => ['csrf' => 'test-csrf-belirteci', 'anahtar' => 'ihracat_maliyet.tablo', 'deger' => '{}']]);
ok('tercih ucu im_can() olmadan reddeder (403)', $yasak($rUnauth));
$rBadCsrf = $tercihUc(['post' => ['csrf' => 'yanlis-csrf', 'anahtar' => 'ihracat_maliyet.tablo', 'deger' => '{}']]);
ok('tercih ucu geçersiz CSRF reddeder', $rBadCsrf['kod'] === 403 || str_contains((string)$rBadCsrf['hata'], 'csrf') || str_contains($rBadCsrf['govde'], 'CSRF'), 'kod=' . $rBadCsrf['kod'] . ' hata=' . (string)$rBadCsrf['hata']);
$rForeign = $tercihUc(['post' => ['csrf' => 'test-csrf-belirteci', 'anahtar' => 'records.tablo.v3', 'deger' => json_encode(['gizli' => ['firma']])]]);
ok('tercih ucu yabancı anahtarı (records.tablo.v3) reddeder (400)', $rForeign['kod'] === 400 && str_contains($rForeign['govde'], '"ok":false'), $rForeign['govde']);
$rSave = $tercihUc(['post' => ['csrf' => 'test-csrf-belirteci', 'anahtar' => 'ihracat_maliyet.tablo', 'deger' => json_encode(['genislik' => ['cari' => 240], 'sira' => ['belge_no', 'tarih'], 'gizli' => ['aciklama']])]]);
$okunan = kt_oku($db, 1, 'ihracat_maliyet.tablo');
ok('tercih ucu geçerli ihracat_maliyet.tablo düzenini kaydeder',
    $rSave['kod'] === 200 && str_contains($rSave['govde'], '"ok":true')
    && ($okunan['genislik']['cari'] ?? 0) === 240 && ($okunan['gizli'] ?? []) === ['aciklama'],
    $rSave['govde'] . ' / ' . json_encode($okunan));
ok('ka_tablo_tercihleri üç anahtarı da listeler', isset(ka_tablo_tercihleri()['ihracat_maliyet.tablo'], ka_tablo_tercihleri()['ihracat_maliyet.taslak'], ka_tablo_tercihleri()['ihracat_maliyet.yukleme']));

siparis_test_bitir();
