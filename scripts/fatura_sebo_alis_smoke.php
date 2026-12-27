<?php
// =========================================================
// scripts/fatura_sebo_alis_smoke.php — v695 / v750 / v751: Alış Faturaları ikiz listesi + fatura penceresi (config/fatura_sebo_alis.php + fatura_alis_liste.php)
//   php scripts/fatura_sebo_alis_smoke.php   → çıkış kodu 0 = hepsi geçti. Dosya tabanlı geçici SQLite; canlı DB'ye ve SEBO'ya dokunmaz.
//   1 liste süzgeci (silinen yok, tür alış / iade / müstahsil, durum, arama, Belge No, cari eşlemesi, dönem, joker güvenliği, toplamlar) ·
//   2 sayfa (tarihe göre karışık tek liste, 38 sütun, çip sayıları, pencere: kutular / satırlar / toplamlar, kısmi detay, "SEBO" yazısı yok, HTML dengesi) · 2b çıktılar ·
//   3 yetki (SEBO Alış izni yok → görünmez; izinli → görünür) · 4 statik (hiçbir tabloya yazma yok).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_fatura_test_lib.php';
require_once $ROOT . '/config/fatura_ui.php';
require_once $ROOT . '/config/fatura_alis_liste.php';
$db = db();
fatura_t_sema_kur($db);
$O = fatura_t_ornek_veri($db);
$C = $O['fatura_cari'] + $O['cari'];
$sql = static function (string $q, array $p = []) use ($db): PDOStatement { $st = $db->prepare($q); $st->execute($p); return $st; };
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
// Yerel alış faturası (10 gün önce) — SEBO satırlarıyla tarihe göre karışık liste için (gerçek fatura_kaydet)
$tedarikci = null;
foreach ($C as $ad => $id) { $tedarikci = (int)$id; break; }
$yerel = fatura_kaydet($db, fatura_t_istek('alis', [['kart_id' => $O['kart']['Domates (Salkım)'], 'miktar' => '10', 'birim_fiyat' => '5', 'kdv_orani' => '1']],
    ['cari_id' => (string)$tedarikci, 'tarih' => date('Y-m-d', strtotime('-10 days')), 'fatura_no' => 'ALS' . date('Y') . '000000001']), 1);
if (empty($yerel['ok'])) { fwrite(STDERR, 'yerel alış faturası: ' . json_encode($yerel, JSON_UNESCAPED_UNICODE) . "\n"); exit(1); }
$istek = static fn(array $s): array => fatura_t_istek_cagri($s + ['dosya' => 'alis_faturalari.php']);
$uyariYok = static fn(array $r): bool => !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error|Uncaught)\b/', $r['govde']) && $r['hata'] === null;
$denge = static function (string $h): array {
    $h = preg_replace('#<script\b[^>]*>.*?</script>#si', '<script></script>', $h) ?? $h;
    $h = preg_replace('#<template\b[^>]*>.*?</template>#si', '', $h) ?? $h;
    $void = ['br', 'hr', 'img', 'input', 'meta', 'link', 'source', 'wbr', 'col'];
    $st = []; $hata = [];
    preg_match_all('#<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*?)(/?)>#s', $h, $m, PREG_SET_ORDER);
    foreach ($m as $t) {
        $ad = strtolower($t[2]);
        if (in_array($ad, $void, true) || $t[4] === '/') continue;
        if ($t[1] === '/') { $son = array_pop($st); if ($son !== $ad) { $hata[] = "kapanış </$ad> beklenen <" . ($son ?? 'yok') . '>'; if (count($hata) > 3) break; } }
        else $st[] = $ad;
    }
    if ($st) $hata[] = 'kapanmamış: ' . implode(',', array_slice($st, -4));
    preg_match_all('/\sid="([^"]+)"/', $h, $ids);
    foreach (array_count_values($ids[1]) as $id => $n) if ($n > 1) $hata[] = "yinelenen id=$id";
    return $hata;
};
$bolge = static function (string $h): string { $a = strpos($h, '<div class="fatura'); if ($a === false) return $h; $b = strpos($h, '<script src=', $a); return $b === false ? substr($h, $a) : substr($h, $a, $b - $a); };

$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
ok('kurulum öncesi: SEBO alış satırı yok (ayna yok)', !fsa_kullanilir($db));
sebo_kopru_migrate($db);
ok('ayna kuruldu: SEBO alış aynası + köprü hazır', sebo_kopru_hazir($db) && sebo_alis_hazir($db));

// SEBO alış aynası (köprü ajanının yazdığı biçimde; uydurma veri)
$simdi = date('Y-m-d H:i:s'); $bugun = date('Y-m-d'); $dun = date('Y-m-d', strtotime('-1 day')); $eski = date('Y-m-d', strtotime('-40 days'));
$ekleF = static function (array $v) use ($sql, $simdi): void {
    $v += ['tarih' => date('Y-m-d'), 'cari_ref' => 50, 'fatura_tipi' => 1, 'burut_toplam' => 0, 'indirim_toplami' => 0, 'ara_toplam' => 0, 'rusum_toplami' => 0, 'matrah_toplami' => 0,
        'kdv_toplami' => 0, 'kdv_tev_toplami' => 0, 'net_toplam' => 0, 'fatura_toplami' => 0, 'belge_toplami' => 0, 'ilk_tahsilat' => 0, 'iade' => 0, 'iptal' => 0, 'silindi' => 0];
    $k = array_keys($v);
    $sql('INSERT INTO sebo_alis_faturalari (' . implode(',', $k) . ', son_gorulme, degisme) VALUES (' . implode(',', array_fill(0, count($k), '?')) . ', ?, ?)', [...array_values($v), $simdi, $simdi]);
};
// 601: 2 satır, toplamlar SEBO kuralına uygun (Brüt 1.100, İndirim 50, Matrah 1.050, KDV %1 10,50, Net 1.060,50)
$ekleF(['sebo_ref' => 601, 'belge_no' => 4101, 'tarih' => $bugun, 'irsaliye_no' => 'IRS-88', 'burut_toplam' => 1100, 'indirim_toplami' => 50, 'ara_toplam' => 1050, 'matrah_toplami' => 1050,
    'kdv_toplami' => 10.5, 'net_toplam' => 1060.5, 'fatura_toplami' => 1060.5, 'belge_toplami' => 1060.5, 'ilk_tahsilat' => 500, 'vade' => $bugun, 'sube_ref' => 3, 'aciklama' => 'ÖRNEK <b>NOT</b>']);
$ekleF(['sebo_ref' => 602, 'belge_no' => 4102, 'tarih' => $dun, 'iptal' => 1]);
$ekleF(['sebo_ref' => 603, 'belge_no' => 4103, 'tarih' => $bugun, 'silindi' => 1, 'fatura_toplami' => 10]);
$ekleF(['sebo_ref' => 604, 'belge_no' => 4104, 'tarih' => $eski, 'cari_ref' => 51, 'iade' => 1, 'iade_belge_no' => '4090', 'burut_toplam' => 200, 'ara_toplam' => 200, 'matrah_toplami' => 200,
    'kdv_toplami' => 2, 'net_toplam' => 202, 'fatura_toplami' => 202, 'belge_toplami' => 202]);
$ekleD = static fn(array $v) => $sql('INSERT INTO sebo_alis_fatura_detaylari (' . implode(',', array_keys($v)) . ') VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')', array_values($v));
$ekleD(['sebo_ref' => 6011, 'belge_ref' => 601, 'satir_no' => 1, 'stok_ref' => 5, 'mustahsil_ref' => 52, 'birim_ref' => 2, 'birim_kodu' => 'KG', 'miktar' => 100, 'fiyat' => 8, 'burut_tutar' => 800,
    'indirim_orani1' => 5, 'indirim_tutari1' => 40, 'kdv_orani' => 1, 'kdv_tutari' => 7.6, 'net_tutar' => 767.6]);
$ekleD(['sebo_ref' => 6012, 'belge_ref' => 601, 'satir_no' => 2, 'stok_ref' => 41, 'birim_ref' => 1, 'birim_kodu' => 'ADET', 'miktar' => 100, 'fiyat' => 3, 'burut_tutar' => 300,
    'indirim_orani1' => 2, 'indirim_orani2' => 1.33, 'indirim_tutari1' => 6, 'indirim_tutari2' => 4, 'kdv_orani' => 1, 'kdv_tutari' => 2.9, 'net_tutar' => 292.9]);
$ekleD(['sebo_ref' => 6041, 'belge_ref' => 604, 'satir_no' => 1, 'stok_ref' => 5, 'birim_ref' => 2, 'birim_kodu' => 'KG', 'miktar' => 25, 'fiyat' => 8, 'burut_tutar' => 200, 'kdv_orani' => 1, 'kdv_tutari' => 2, 'net_tutar' => 202]);
$kart = static fn(string $tur, string $anahtar, string $kod, string $ad) => $sql('INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES (?, ?, ?, ?, ?)', [$tur, $anahtar, (int)$anahtar, $kod, $ad]);
$kart('cari', '50', 'T050', 'ÖRNEK TEDARİKÇİ'); $kart('cari', '51', '32051', 'BAŞKA SATICI'); $kart('cari', '52', 'U052', 'ÖRNEK ÜRETİCİ');
$kart('stok', '5', 'AYVA', 'AYVA DÖKME'); $kart('stok', '41', 'KASA', 'PLASTİK KASA 30X50'); $kart('sube', '3', 'MRK', 'MERKEZ ŞUBE');
$yerelCari = (int)array_values($C)[1];
$digerCari = (int)array_values($C)[2];
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('cari', '50', 'cari_kartlar', ?, 1)", [$yerelCari]);

echo "=== 1. Liste süzgeci ===\n";
$ref = static fn(array $L): array => array_values(array_map(static fn(array $r): int => $r['id'], array_filter($L['satirlar'], static fn(array $r): bool => $r['kaynak'] === 'ayna')));
$F0 = ['ara' => '', 'tur' => '', 'durum' => 'tumu', 'donem' => 'tumu', 'bas' => '', 'bit' => '', 'sd' => '', 'cari_id' => 0, 'belge' => ''];
$li = static fn(array $f = []): array => fal_liste($db, $f + $F0);
$L = $li();
ok('varsayılan: silinen (603) yok; tarih yeniden eskiye; yerel belge araya karışır', $ref($L) === [601, 602, 604] && $L['toplam_satir'] === 4 && array_column($L['satirlar'], 'kaynak') === ['ayna', 'ayna', 'yerel', 'ayna'], json_encode($ref($L)));
ok('eski ?tur= süzgeci: alış 3 (1 yerel) · iade 1; sütun süzgeciyle birlikte de daraltır', $li(['tur' => 'alis'])['toplam_satir'] === 3 && $li(['tur' => 'alis_iade'])['toplam_satir'] === 1
    && $ref($li(['tur' => 'alis_iade', 'kol' => fal_kol_coz(['belge_no' => 'icinde:410'])])) === [604] && $ref($li(['tur' => 'alis', 'kol' => fal_kol_coz(['belge_no' => 'esit:4104'])])) === []);
ok('toplamlar: iptal girmez; alış ile iade ayrı (kuruş)', $L['toplamlar']['TRY']['alis']['adet'] === 2 && $L['toplamlar']['TRY']['alis']['fatura'] === 106050 + 5050 && $L['toplamlar']['TRY']['iade']['fatura'] === 20200, json_encode($L['toplamlar']));
ok('tür: alis → iade olmayanlar; alis_iade → yalnız iade; müstahsil → boş', $ref($li(['tur' => 'alis'])) === [601, 602] && $ref($li(['tur' => 'alis_iade'])) === [604] && $li(['tur' => 'alis_mustahsil'])['toplam_satir'] === 0);
ok('durum: geçerli → iptal yok; iptal → yalnız iptal', $ref($li(['durum' => 'gecerli'])) === [601, 604] && $ref($li(['durum' => 'iptal'])) === [602]);
ok('ara: belge no 4101 · irsaliye IRS-88 · cari adı', $ref($li(['ara' => '4101'])) === [601] && $ref($li(['ara' => 'IRS-88'])) === [601] && $ref($li(['ara' => 'BAŞKA'])) === [604]);
ok('ara: ürün adı (satırdaki stok) · rakamla cari kodu', $ref($li(['ara' => 'PLASTİK'])) === [601] && $ref($li(['ara' => 'DÖKME'])) === [601, 604] && $ref($li(['ara' => '051'])) === [604]);
ok('ara: % ve _ joker DEĞİL', $ref($li(['ara' => '%'])) === [] && $ref($li(['ara' => '_'])) === []);
ok('cari süzgeci: bizim cari kartı → eşleme (cari 50); eşlenmemiş cari → ayna satırı yok', $ref($li(['cari_id' => $yerelCari])) === [601, 602] && $ref($li(['cari_id' => $digerCari])) === []);
ok('dönem: son 30 gün → 40 gün önceki (604) yok; özel aralık', $ref($li(['donem' => '30g'])) === [601, 602] && $ref($li(['donem' => 'ozel', 'bas' => $eski, 'bit' => $eski])) === [604]);
ok('Belge No: tam eşleşir, tarihten bağımsız (4104, son 30 gün süzgecinde de)', $ref($li(['belge' => '4104', 'donem' => '30g'])) === [604] && $ref($li(['belge' => '410'])) === [] && $li(['belge' => '4104'])['toplam_satir'] === 1);
ok('Belge No: yerel belge numarası da bulunur', array_column($li(['belge' => (string)$yerel['belge_no']])['satirlar'], 'id') === [(int)$yerel['id']]);
/* Sütun süzgeci (palet fişindeki Bul): ?k[sütun]=mod:metin; biçimler ve Türkçe harf */
$ks = static fn(array $k, array $f = []): array => $ref($li($f + ['kol' => fal_kol_coz($k)]));
ok('sütun süzgeci: içinde geçen / başlayan / eşit / başlamayan / geçmeyen (Belge No)', $ks(['belge_no' => 'icinde:10']) === [601, 602, 604] && $ks(['belge_no' => 'basla:4101']) === [601] && $ks(['belge_no' => 'esit:410']) === []
    && !in_array(601, $ks(['belge_no' => 'basla_degil:4101']), true) && !in_array(601, $ks(['belge_no' => 'icinde_degil:4101']), true), json_encode($ks(['belge_no' => 'icinde:10'])));
ok('sütun süzgeci: büyük küçük harf ve sözcük sırası önemsiz (tedarikçi örnek → ÖRNEK TEDARİKÇİ); iki sütun birlikte daraltır', $ks(['cari_unvan' => 'akilli:tedarikçi örnek']) === [601, 602] && $ks(['cari_unvan' => 'akilli:tedarikçi', 'belge_no' => 'esit:4101']) === [601], json_encode($ks(['cari_unvan' => 'akilli:tedarikçi örnek'])));
ok('sütun süzgeci: tutar yazıldığı gibi ya da noktasız (1.060,50 · 1060,50)', $ks(['fatura_toplami' => 'esit:1.060,50']) === [601] && $ks(['fatura_toplami' => 'esit:1060,50']) === [601]);
ok('sütun süzgeci: boş / dolu olan birbirini tamamlar', count($ks(['vade' => 'bos:'])) + count($ks(['vade' => 'dolu:'])) === 3);
ok('sütun süzgeci: tanınmayan sütun, biçim ve boş metin yok sayılır', fal_kol_coz(['olmayan' => 'icinde:1', 'belge_no' => 'xx:1', 'tarih' => 'icinde:', 'sube' => ['a']]) === [] && fal_kol_coz('x') === []);
$sz = $li(['kol' => fal_kol_coz(['belge_no' => 'esit:4101'])]);
ok('sütun süzgeci: toplam ve satır sayısı süzülen listeye göre', $sz['toplam_satir'] === 1 && $sz['toplamlar']['TRY']['alis']['fatura'] === 106050, json_encode($sz['toplamlar']));
$s2 = fal_liste($db, $F0, 2, 3);
ok('sayfalama: 3 satırlık 2. sayfada kalan 1; toplam satır ve toplamlar değişmez', count($s2['satirlar']) === 1 && $s2['sayfa_say'] === 2 && $s2['toplam_satir'] === 4 && $s2['toplamlar'] === $L['toplamlar']);
ok('38 sütun; anahtarlar tekil', count(fal_kolonlar()) === 38);

echo "\n=== 2. Sayfa ===\n";
$yazi = static fn(string $h): string => html_entity_decode((string)preg_replace('/\s+/u', ' ', strip_tags((string)preg_replace(['#<script\b.*?</script>#si', '#<template\b.*?</template>#si', '#(</(td|th|dt|dd|span|div|a|button|small)>)#i'], ['', '', ' $1'], $h))));
$cift = static fn(string $h, string $dt): ?string => preg_match('#<dt>' . preg_quote($dt, '#') . '</dt><dd[^>]*>(.*?)</dd>#su', $h, $m) ? trim(strip_tags($m[1])) : null;
$r = $istek(['admin' => true]);
$h = $bolge($r['govde']);
ok('liste (yönetici): ayna satırları ile yerel belge tek tabloda (#ftAlListe); silinen yok; satır gerçek bağ taşır', $uyariYok($r) && substr_count($h, '<tr data-al-satir') === 4 && !str_contains($h, 'data-sebo-ref="603"')
    && str_contains($h, '<a href="alis_faturalari.php?sebo=601">4101</a>') && str_contains($h, '<a href="alis_faturalari.php?id=' . $yerel['id'] . '">'), substr($r['govde'], 0, 400) . $r['hata']);
$yerelIlk = strpos($h, ' data-id="'); $s601 = strpos($h, 'data-sebo-ref="601"'); $s604 = strpos($h, 'data-sebo-ref="604"');
ok('tarihe göre karışık: bugünkü en üstte, 40 gün önceki en altta', $s601 !== false && $yerelIlk !== false && $s601 < $yerelIlk && $s604 > $yerelIlk);
preg_match_all('#<th scope="col"[^>]*>([^<]*)</th>#', substr($h, (int)strpos($h, 'id="ftAlListe"')), $thm);
ok('sütunlar SEBO listesi sırasında: Tarih · Seri · Belge No · Sayfa · F.Tipi … Fatura Toplamı · Ödenecek Toplam …', array_slice($thm[1], 0, 11) === ['Tarih', 'Seri', 'Belge No', 'Sayfa', 'F.Tipi', 'e-Durum', 'İade', 'Kodu', 'Ünvanı', 'Fatura Toplamı', 'Ödenecek Toplam'], json_encode(array_slice($thm[1], 0, 33), JSON_UNESCAPED_UNICODE));
ok('ekranda "SEBO" yazısı yok: liste, süzgeç, alt çubuk', !preg_match('/SEBO/iu', $yazi($h)));
ok('T.Kayıt 4 ve para birimi bazında toplam (alış 1.111,00 · iade 202,00)', (bool)preg_match('#T\.Kayıt: 4\b#u', $yazi($h)) && str_contains($h, '1.111,00') && str_contains($h, '202,00'));
ok('iptal satırı üstü çizili sınıfta ve İPTAL yazar', (bool)preg_match('#data-sebo-ref="602"[^>]*class="ft-al-iptal".*?İPTAL#su', $h));
ok('alt şerit verisi: açıklama kaçışlı, belge ödemesi', str_contains($h, 'data-aciklama="ÖRNEK &lt;b&gt;NOT&lt;/b&gt;" data-odeme="500,00|||"'));
ok('belge türü düğmeleri yok (kullanıcı kaldırttı)', !str_contains($h, 'ft-cip') && !str_contains($h, 'Belge türü'));
ok('pencere kapalı başlar; HTML dengeli, yinelenen id yok', (bool)preg_match('#id="ftAlPencere"[^>]* hidden#', $h) && $denge($h) === [], implode(' | ', $denge($h)));
$r = $istek(['admin' => true, 'get' => ['tur' => 'alis_iade']]);
ok('eski ?tur=alis_iade bağı: yalnız iade, etkin süzgeçte yazar (× ile kalkar)', $uyariYok($r) && (bool)preg_match('#pf-filtre-chip">Tür: [^<]+ <a href="alis_faturalari\.php"#', $r['govde']) && str_contains($r['govde'], 'data-sebo-ref="604"') && !str_contains($r['govde'], 'data-sebo-ref="601"'));
$r = $istek(['admin' => true, 'get' => ['bas' => $eski, 'bit' => $eski]]);
ok('Başlangıç / Bitiş Tarihi yazılınca dönem seçmeden süzer', $uyariYok($r) && str_contains($r['govde'], 'data-sebo-ref="604"') && !str_contains($r['govde'], 'data-sebo-ref="601"'));
$r = $istek(['admin' => true, 'get' => ['belge' => '4102']]);
ok('Belge No 4102 → tek satır; süzgeç çipinde yazar (× ile kalkar), bağ süzgeci taşır', $uyariYok($r) && substr_count($r['govde'], '<tr data-al-satir') === 1 && (bool)preg_match('#pf-filtre-chip">Belge No: 4102 <a href="alis_faturalari\.php"#', $r['govde']) && str_contains($r['govde'], 'belge=4102'));

$r = $istek(['admin' => true, 'get' => ['k' => ['cari_unvan' => 'icinde:<b>', 'belge_no' => 'icinde:41']]]);
ok('?k[sütun]=mod:metin: çip kaçışlı yazılır, Bul penceresi süzgeci taşır, yazdır / Excel bağları süzgeçli', $uyariYok($r) && str_contains($r['govde'], '“&lt;b&gt;”') && !str_contains($r['govde'], '“<b>”') && str_contains($r['govde'], 'belge_no&quot;:&quot;icinde:41')
    && (bool)preg_match('#href="fatura_cikti\.php\?[^"]*k%5Bbelge_no%5D=icinde%3A41[^"]*bicim=xlsx"#', $r['govde']) && $denge($bolge($r['govde'])) === [], $r['hata'] . implode(' | ', $denge($bolge($r['govde']))));
$r = $istek(['admin' => true, 'get' => ['sebo' => '601']]);
$h = $bolge($r['govde']);
ok('pencere: açık gelir, başlık belge no, satır seçili, adres bağı listeye döner', $uyariYok($r) && str_contains($h, 'data-sayfa="detay"') && str_contains($h, 'id="ftDetay" data-sebo-ref="601"') && !preg_match('#id="ftAlPencere"[^>]* hidden#', $h)
    && (bool)preg_match('#<h2 class="ft-unvan"[^>]*>4101</h2>#', $h) && (bool)preg_match('#data-sebo-ref="601"[^>]*aria-selected="true"#', $h), substr($r['govde'], 0, 600) . $r['hata']);
ok('pencere: üç sütunlu kutulu form (cari · belge · diğer)', substr_count($h, '<section class="ft-al-sutun"') === 3 && str_contains($h, '<dt>Kodu</dt><dd><span class="ft-al-k">T050</span>') && $cift($h, 'Cari Ünvanı') === 'ÖRNEK TEDARİKÇİ' && str_starts_with((string)$cift($h, 'İrsaliye'), 'IRS-88')
    && str_contains($h, 'ft-al-durum--sube">MERKEZ ŞUBE<') && str_contains($h, 'ft-al-durum--ref">Ref 601<') && str_ends_with((string)$cift($h, 'Tarih / Vade'), date('d.m.Y')));
ok('pencere satırları: İsk 1-2 ayrı, KDV, Brüt, Net, Tutar (KDV hariç) 760,00 / 290,00, üretici', str_contains($h, 'AYVA DÖKME') && str_contains($h, 'Üretici: ÖRNEK ÜRETİCİ') && (bool)preg_match('#ft-al-h-isk1 ft-sayi"[^>]*>2</td>.*?ft-al-h-isk2 ft-sayi"[^>]*>1,33<#', $h)
    && (bool)preg_match('#ft-al-h-tutar ft-sayi"[^>]*>760,00<#', $h) && (bool)preg_match('#ft-al-h-tutar ft-sayi"[^>]*>290,00<#', $h) && (bool)preg_match('#ft-al-h-net ft-sayi"[^>]*>767,60<#', $h));
ok('pencere toplamları: Brüt 1.100 · İskonto 50 · Matrah 1.050 · KDV 10,50 · Fatura 1.060,50 · Ödenecek 1.060,50 · Belge Ödemesi 500', $cift($h, 'Brüt Toplam') === '1.100,00' && $cift($h, 'İskonto') === '50,00' && $cift($h, 'Matrah') === '1.050,00'
    && $cift($h, 'KDV') === '10,50' && $cift($h, 'Fatura Toplamı') === '1.060,50' && $cift($h, 'Ödenecek Toplam') === '1.060,50' && $cift($h, 'Belge Ödemesi') === '500,00');
ok('pencere: KDV kırılımı (%1 → 10,50 · matrah 1.050,00), miktar toplamı birim bazında', (bool)preg_match('#data-kdv-grup="1"><dt>KDV %1</dt><dd>10,50</dd><dd class="ft-al-matrah">matrah 1\.050,00<#u', $h) && $cift($h, 'Miktar') === '100 KG · 100 ADET');
ok('pencere: okunmayan alan boş ve işaretli gelir, uydurma değer yazmaz (Plaka · Şoför · Künye)', substr_count($h, 'title="Bu bilgi henüz okunmuyor"') >= 8 && $cift($h, 'Plaka') === '' && $cift($h, 'Alış Künye') === '');
ok('pencere karşı programla aynı kutular: Kodu yanında cari ref, Şubesi carinin şubesi (belgenin şubesi yazılmaz), İlçe / İl, künye sütunları, Tevkifat Kodu / Toplamı, K.O %, Şoför TC, Not; Rüsum sıfırken de görünür', $cift($h, 'Şubesi') === '' && (bool)preg_match('#<dt>Kodu</dt><dd><span class="ft-al-k">T050</span><span class="ft-al-k ft-al-k--sayi">\d+</span>#', $h)
    && str_contains($h, '<dt>İlçe / İl</dt>') && (bool)preg_match('#>Net Tutar</th><th[^>]*>A\.Künye</th><th[^>]*>S\.Künye</th><th[^>]*>Ürün Kodu</th>#', $h) && str_contains($h, '<dt>Tevkifat Kodu</dt><dd data-al-s-tev-kod class="ft-al-k--yok"') && $cift($h, 'Tevkifat Toplamı') === '0,00' && str_contains($h, '<dt>K.O %</dt><dd data-al-s-kar-orani class="ft-al-k--yok"')
    && str_contains($h, '<dt>Şoför TC</dt>') && str_contains($h, '<dt>Not</dt>') && $cift($h, 'Rüsum') === '0,00');
ok('pencere: kalem satırı oranlarını taşır (alttaki "seçili satır" kutuları)', substr_count($h, '<tr data-al-kalem') === 2 && (bool)preg_match('#data-al-s-isk1>5<#', $h) && (bool)preg_match('#data-al-s-kdv-oran>1<#', $h));
ok('pencerede "SEBO" yazısı yok; açıklama kaçışlı (XSS yok)', !preg_match('/SEBO/iu', $yazi($h)) && str_contains($h, 'ÖRNEK &lt;b&gt;NOT&lt;/b&gt;') && !str_contains($h, 'ÖRNEK <b>NOT'));
$dt = substr($h, (int)strpos($h, 'id="ftDetay"')); $dt = substr($dt, 0, (int)strpos($dt, '<footer class="ft-al-durum">'));
ok('ayna faturası: F2 - Ekle · Düzelt · Sil · Yazdır var; iptal penceresi / form yok (v752)', str_contains($dt, 'fatura_cikti.php?sebo=601') && (bool)preg_match('#href="alis_faturalari\.php\?sebo=601&amp;duzenle=1[^"]*" data-dz-ac>Düzelt<#', $dt) && (bool)preg_match('#data-dz-sil data-sebo="601"[^>]*data-adim="iptal">Sil<#', $dt) && !str_contains($dt, 'data-ft-modal') && !str_contains($dt, '<form'));
ok('pencere: tutarlı faturada uyarı yok', !str_contains($dt, 'ft-belge-uyari'));
ok('pencere açık sayfa: HTML dengeli, yinelenen id yok', $denge($h) === [], implode(' | ', $denge($h)));
$sql('UPDATE sebo_alis_faturalari SET kdv_toplami = 11 WHERE sebo_ref = 601');
$r = $istek(['admin' => true, 'get' => ['sebo' => '601']]);
ok('bozuk toplam uyarı verir (yine "SEBO" yazmadan)', $uyariYok($r) && str_contains($bolge($r['govde']), 'ft-belge-uyari') && !preg_match('/SEBO/iu', $yazi($bolge($r['govde']))));
$sql('UPDATE sebo_alis_faturalari SET kdv_toplami = 10.5 WHERE sebo_ref = 601');
$r = $istek(['admin' => true, 'get' => ['sebo' => '604']]);
ok('iade: İade rozeti ve iade edilen belge no', $uyariYok($r) && $cift($r['govde'], 'İade Belge No') === '4090');
$r = $istek(['admin' => true, 'get' => ['sebo' => '602']]);
ok('iptal fatura: "İptal edildi", satırlar tutulmuyor notu', $uyariYok($r) && str_contains($r['govde'], 'İptal edildi.') && str_contains($r['govde'], 'satırları tutulmuyor'));
$r = $istek(['admin' => true, 'get' => ['sebo' => '601', 'parca' => 'detay']]);
ok('kısmi detay (?sebo=&parca=detay): yalnız #ftDetay, sayfa başlığı yok', $uyariYok($r) && str_starts_with(trim($r['govde']), '<section class="ft-detay" id="ftDetay" data-sebo-ref="601"') && !str_contains($r['govde'], '<html'), substr($r['govde'], 0, 200));
$r = $istek(['admin' => true, 'get' => ['sebo' => '603']]);
ok('silinen fatura penceresi açılmaz', $uyariYok($r) && !str_contains($r['govde'], 'id="ftDetay" data-sebo-ref'));
$r = $istek(['admin' => true, 'get' => ['sebo' => '88888']]);
ok('olmayan ref: hata yok, liste açılır, pencere kapalı', $uyariYok($r) && !str_contains($r['govde'], 'id="ftDetay" data-sebo-ref') && str_contains($r['govde'], 'id="ftAlListe"'));
$r = $istek(['admin' => true, 'get' => ['id' => (string)$yerel['id']]]);
$h = $bolge($r['govde']);
ok('yerel belge aynı pencerede: kutular, satırlar, toplam 50,50, Yazdır + İptal et', $uyariYok($r) && str_contains($h, 'data-sayfa="detay"') && $cift($h, 'Fatura Toplamı') === '50,50' && $cift($h, 'Fatura No') === 'ALS' . date('Y') . '000000001'
    && str_contains($h, 'fatura_cikti.php?id=' . $yerel['id']) && str_contains($h, 'data-ft-modal="iptal"') && $denge($h) === [], implode(' | ', $denge($h)));
$r = $istek(['admin' => true, 'get' => ['yeni' => '1']]);
ok('yeni fatura formu eskisi gibi açılır', $uyariYok($r) && str_contains($r['govde'], 'id="ftForm"') && $denge($bolge($r['govde'])) === [], implode(' | ', $denge($bolge($r['govde']))));
$r = fatura_t_istek_cagri(['dosya' => 'satis_faturalari.php', 'admin' => true, 'get' => ['sebo' => '601']]);
ok('Satış Faturaları ?sebo= alış REF\'ini açmaz (ihracat aynasında yok) ve ikiz listeyi basmaz', $uyariYok($r) && !str_contains($r['govde'], 'ÖRNEK TEDARİKÇİ') && !str_contains($r['govde'], 'ftAlListe'));

echo "\n=== 2a. Sonradan okunan alanlar (v751) ===\n";
$ekYaz = static fn(string $t, int $ref, array $v) => $sql("UPDATE $t SET " . implode(' = ?, ', array_keys($v)) . ' = ? WHERE sebo_ref = ?', [...array_values($v), $ref]);
$satirH = static fn(string $h, int $ref): string => preg_match('#<tr data-al-satir[^>]*data-sebo-ref="' . $ref . '".*?</tr>#su', $h, $m) ? $m[0] : '';
$hucre = static fn(string $tr, string $k): ?string => preg_match('#<td[^>]*data-col="' . $k . '"[^>]*>(.*?)</td>#su', $tr, $m) ? trim(strip_tags($m[1])) : null;
$ekler = ['seri', 'navlun', 'sigorta', 'cari_sube', 'plasiyer', 'muh_fis', 'ihracat'];
$tr = $satirH($bolge($istek(['admin' => true])['govde']), 604);
ok('okunmadan önce: yeni yedi sütun boş ve "henüz okunmuyor" ipuçlu', array_filter($ekler, static fn(string $k): bool => $hucre($tr, $k) !== '') === [] && substr_count($tr, 'title="Bu bilgi henüz okunmuyor"') >= 7, $tr);
// v753: ödemeler. 601 = 1.060,50; 500 belge ödemesi (kasa 1) + 200 nakit + 100 banka + 60 dekont. Faturanın kendi hareketi ve başka belgeye bağlı satır sayılmaz.
$ch = static fn(int $r, string $tip, int $belge, float $borc, float $alacak, string $bt, int $ilgi, string $dov = '') => $sql('INSERT INTO sebo_cari_hareketleri (sebo_ref, belge_tipi, belge_ref, borc, alacak, dov_kodu, ilgi_bt, ilgi_ref) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$r, $tip, $belge, $borc, $alacak, $dov, $bt, $ilgi]);
$kh = static fn(int $r, int $kasa, string $ad, string $tip, string $bt = 'KF') => $sql('INSERT INTO sebo_kasa_hareketleri (sebo_ref, belge_tipi, kasa_ref, kasa_adi, hareket_tipi_adi) VALUES (?, ?, ?, ?, ?)', [$r, $bt, $kasa, $ad, $tip]);
$od = static fn(int $ref): array => array_map(static fn(string $k): mixed => array_column(array_filter(fal_satirlar($db, [['kaynak' => 'ayna', 'id' => $ref]])), 'd')[0][$k], ['toplam_odeme', 'nakit', 'pos', 'banka', 'diger_odeme', 'kalan']);
$sql('INSERT INTO sebo_cari_hareketleri (sebo_ref, belge_tipi, belge_ref, borc) VALUES (7000, ?, 1, 10)', ['KF']);
ok('ödeme bağı okunmadan: Toplam Ödeme ve Kalan bilinmiyor (0 diye uydurulmaz)', $od(601) === [null, null, null, null, null, null] && !fao_okundu($db));
$sql('UPDATE sebo_alis_faturalari SET tahsil_kasa_ref = 1 WHERE sebo_ref = 601');
$kh(900, 1, 'MERKEZ TL KASA', 'ÖDEME'); $kh(901, 2, 'ÖRNEK BANKASI TL', 'ÖDEME'); $kh(902, 1, 'MERKEZ TL KASA', 'FATURA', 'AF');
$ch(7001, 'KF', 900, 200, 0, 'AF', 601); $ch(7002, 'KF', 901, 100, 0, 'AF', 601); $ch(7003, 'CD', 5, 60, 0, 'AF', 601); $ch(7004, 'AF', 601, 500, 1060.5, 'AF', 601); $ch(7005, 'KF', 900, 999, 0, 'İF', 601); $ch(7006, 'KF', 902, 500, 0, 'AF', 601);
ok('601: Toplam 860 · Nakit 700 · Pos 0 · Banka 100 · Diğer 360 · Kalan 200,50; kendi hareketi iki kez sayılmaz', $od(601) === [86000, 70000, 0, 10000, 36000, 20050], json_encode($od(601)));
$ch(7007, 'KF', 903, 0, 50, 'AF', 604);
ok('iade: ödeme alacak yönünde; kasa fişi aynada yoksa tür boş, toplama girer; Kalan 152,00', $od(604) === [5000, 0, 0, 0, 5000, 15200], json_encode($od(604)));
$ch(7008, 'DC', 9, 10, 0, 'AF', 604, 'USD');
ok('TL olmayan bağlı ödeme: tutarlar karışmaz, Kalan bilinmiyor', $od(604) === [null, null, null, null, null, null]);
$sql('DELETE FROM sebo_cari_hareketleri WHERE sebo_ref IN (7007, 7008)');
ok('iptal faturanın Kalan\'ı 0; ödemesiz iade Kalan 202,00', $od(602)[5] === 0 && $od(604) === [0, 0, 0, 0, 0, 20200]);
ok('ödeme türü: ad POS / kredi kartı → Pos, banka / havale / EFT → Banka, diğeri Nakit', array_map(static fn(array $x): string => fao_tur(...$x), [['ZİRAAT POS', ''], ['', 'Kredi Kartı'], ['X BANKASI', ''], ['', 'havale'], ['', 'EFT'], ['MERKEZ TL KASA', 'GENEL'], ['DEPOSİT', '']]) === ['pos', 'pos', 'banka', 'banka', 'banka', 'nakit', 'nakit']);
$h = $bolge($istek(['admin' => true, 'get' => ['sebo' => '601']])['govde']); $tr = $satirH($h, 601);
ok('liste ve alt şerit: beş yeni sütun dolu, şeritte dört tutar; ödemesi olan Veresiye değil, ödenmemiş iade Veresiye', array_map(static fn(string $k): ?string => $hucre($tr, $k), ['toplam_odeme', 'nakit', 'pos', 'banka', 'kalan']) === ['860,00', '700,00', '0,00', '100,00', '200,50']
    && str_contains($tr, 'data-odeme="500,00|360,00|860,00|200,50"') && !str_contains($tr, 'data-veresiye') && str_contains($satirH($h, 604), ' data-veresiye'), $tr);
ok('pencere: Belge Ödemesi 500 · Diğer 360 · Toplam 860 · Kalan 200,50', [$cift($h, 'Belge Ödemesi'), $cift($h, 'Diğer Ödemeler'), $cift($h, 'Toplam Ödeme'), $cift($h, 'Kalan')] === ['500,00', '360,00', '860,00', '200,50']);
ok('sütun süzgeci: Kalan Tutar ve Banka', $ks(['kalan' => 'esit:200,50']) === [601] && $ks(['banka' => 'esit:100']) === [601]);
$h = $bolge($istek(['admin' => true, 'get' => ['sebo' => '601', 'duzenle' => '1']])['govde']);
ok('düzeltme penceresi: ödeme yazılmaz, Kalan yeni toplamdan', str_contains($h, 'ft-dz-t-kalan') && $cift($h, 'Toplam Ödeme') === '860,00' && $cift($h, 'Kalan') === '200,50');
$L2 = fal_satirlar($db, [['kaynak' => 'yerel', 'id' => (int)$yerel['id']]])[0]['d'];
ok('yalnız bizde olan fatura: ödeme 0, Kalan = ödenecek', $L2['toplam_odeme'] === 0 && $L2['kalan'] === 5050);
$ekYaz('sebo_alis_faturalari', 604, ['cari_sube_ref' => 9, 'plasiyer_ref' => 4, 'mh_fis_ref' => 77, 'hks_bildirim_turu' => 195, 'hks_isyeri_id' => 1234, 'hks_sifat' => 5, 'hks_ihracat' => 1, 'gonderim_sekli' => 0, 'teslim_kodu' => 'FCA',
    'navlun' => 1250.5, 'sigorta' => 40, 'plaka' => '34 AB 123', 'sofor' => 'ÖRNEK ŞOFÖR', 'sofor_tel' => '000 000', 'sofor_not' => 'KAPI 2', 'nakliyatci' => '52', 'seri' => 'AB', 'cikis_yeri' => 'DENEME İLÇE', 'teslim_yeri' => 'ANA DEPO', 'notlar' => "BİR <i>NOT</i>\nİKİ"]);
$ekYaz('sebo_alis_fatura_detaylari', 6041, ['kar_orani' => 12.5, 'kdv_tev_ref' => 3, 'a_kunye' => '1111', 's_kunye' => '2222']);
$sql("UPDATE sebo_kartlar SET ek = ? WHERE tur = 'cari' AND sebo_anahtar = '51'", [json_encode(['ilce' => 'ÖRNEKLİ', 'sehir' => 'DENEME'], JSON_UNESCAPED_UNICODE)]);
$tr = $satirH($bolge($istek(['admin' => true])['govde']), 604);
ok('liste: Seri, Navlun, Sigorta, Cari Şube, Plasiyer, Muh. Fiş, İhracat dolar', array_map(static fn(string $k): ?string => $hucre($tr, $k), $ekler) === ['AB', '1.250,50', '40,00', '#9', '#4', '#77', 'İhracat'] && !str_contains($tr, 'henüz okunmuyor'), $tr);
ok('sütun süzgeci yeni sütunda çalışır (Seri, Navlun)', $ks(['seri' => 'esit:AB']) === [604] && $ks(['navlun' => 'esit:1250,50']) === [604]);
$r = $istek(['admin' => true, 'get' => ['sebo' => '604']]); $h = $bolge($r['govde']);
ok('pencere: belge alanları dolar (seri, teslim, gönderim Yok, bildirim ALIŞ, işyeri / sıfat, plaka, cari şube, ilçe / il)', $uyariYok($r) && str_starts_with((string)$cift($h, 'Belge No'), 'AB') && $cift($h, 'Teslim Kodu') === 'FCA' && $cift($h, 'Gönderim Şekli') === 'Yok'
    && $cift($h, 'Bildirim') === 'ALIŞ' && $cift($h, 'İşyeri ID / Sıfat') === '12345' && $cift($h, 'Plaka') === '34 AB 123' && $cift($h, 'Şubesi') === '#9' && (bool)preg_match('#<dt>İlçe / İl</dt><dd>.*?ÖRNEKLİ.*?DENEME#su', $h), $r['hata'] . implode(' ¦ ', array_map(static fn(string $e): string => $e . '=' . $cift($h, $e), ['Belge No', 'Teslim Kodu', 'Gönderim Şekli', 'Bildirim', 'İşyeri ID / Sıfat', 'Plaka', 'Şubesi', 'İlçe / İl'])));
ok('pencere: nakliye ve notlar dolar; nakliyeci numarası cari adına döner; not kaçışlı', $cift($h, 'Navlun') === '1.250,50' && $cift($h, 'Sigorta') === '40,00' && $cift($h, 'Çıkış Yeri') === 'DENEME İLÇE' && $cift($h, 'Teslim Yeri') === 'ANA DEPO'
    && $cift($h, 'Nak. Firması') === 'ÖRNEK ÜRETİCİ' && $cift($h, 'Şoför') === 'ÖRNEK ŞOFÖR' && $cift($h, 'Tel') === '000 000' && $cift($h, 'Not') === 'KAPI 2' && str_contains($h, 'BİR &lt;i&gt;NOT&lt;/i&gt;') && !str_contains($h, 'BİR <i>'));
ok('pencere: satırın künyeleri, kâr oranı ve tevkifat kodu; satır seçilince değişecek değerler satırda', $cift($h, 'Alış Künye') === '1111' && $cift($h, 'Satış Künye') === '2222' && (bool)preg_match('#data-al-s-kar-orani>12,5<#', $h) && (bool)preg_match('#data-al-s-tev-kod>\#3<#', $h)
    && (bool)preg_match('#data-al-kalem[^>]*data-kar-orani="12,5"[^>]*data-tev-kod="\#3"[^>]*data-a-kunye="1111"[^>]*data-s-kunye="2222"#', $h));
ok('şoförün TC\'si hiç okunmaz: kutusu boş kalır; pencerede başka okunmayan kutu yok', (bool)preg_match('#<dt>Şoför TC</dt><dd><span class="[^"]*ft-al-k--yok[^"]*"[^>]*></span></dd>#u', $h) && substr_count(substr($h, (int)strpos($h, 'id="ftDetay"')), 'title="Bu bilgi henüz okunmuyor"') === 1, (string)substr_count(substr($h, (int)strpos($h, 'id="ftDetay"')), 'title="Bu bilgi henüz okunmuyor"'));
ok('pencere HTML dengeli; "SEBO" yazısı yok', $denge($h) === [] && !preg_match('/SEBO/iu', $yazi($h)), implode(' | ', $denge($h)));
$ekYaz('sebo_alis_faturalari', 604, ['cari_sube_ref' => 0, 'plasiyer_ref' => 0, 'mh_fis_ref' => 0, 'hks_bildirim_turu' => 197, 'hks_isyeri_id' => 0, 'hks_sifat' => 0, 'hks_ihracat' => 0, 'teslim_kodu' => '', 'navlun' => 0, 'sigorta' => 0, 'plaka' => '', 'nakliyatci' => '0', 'seri' => '', 'notlar' => '']);
$h = $bolge($istek(['admin' => true, 'get' => ['sebo' => '604']])['govde']); $tr = $satirH($h, 604);
ok('okundu ama boş (0 / boş metin): kutu düz boştur, "henüz okunmuyor" demez; Navlun 0,00', !str_contains($tr, 'henüz okunmuyor') && $hucre($tr, 'cari_sube') === '' && $hucre($tr, 'ihracat') === '' && $cift($h, 'Navlun') === '0,00' && $cift($h, 'Bildirim') === 'SATIŞ'
    && $cift($h, 'Nak. Firması') === '' && $cift($h, 'Plaka') === '' && substr_count(substr($h, (int)strpos($h, 'id="ftDetay"')), 'title="Bu bilgi henüz okunmuyor"') === 1);
$r = $istek(['admin' => true, 'get' => ['id' => (string)$yerel['id']]]);
ok('yalnız bizde olan belge: bu alanlar boş yazılır, okunmuyor denmez (TC dışında)', $uyariYok($r) && substr_count(substr($r['govde'], (int)strpos($r['govde'], 'id="ftDetay"')), 'title="Bu bilgi henüz okunmuyor"') === 1);

echo "\n=== 2b. Çıktılar ===\n";
$ck = static fn(array $g, array $s = []): array => fatura_t_istek_cagri($s + ['dosya' => 'fatura_cikti.php', 'admin' => true, 'get' => $g]);
$r = $ck(['sinif' => 'alis', 'bicim' => 'csv']); $sat = explode("\n", trim($r['govde']));
ok('CSV: 40 sütun, 4 satır + alış / iade toplamı; iptal satırda yazar', $uyariYok($r) && count(str_getcsv($sat[0], ';', '"', '\\')) === 40 && count($sat) === 7 && str_contains($sat[2], 'İptal') && str_contains($sat[5], '1111,00') && str_contains($sat[6], '202,00'), $r['govde']);
$sql("UPDATE sebo_alis_faturalari SET aciklama = aciklama, irsaliye_no = 'IRS-88' WHERE sebo_ref = 601");
$sql("UPDATE sebo_kartlar SET ad = '=1+1' WHERE tur = 'cari' AND sebo_anahtar = '51'");
ok('CSV: "=" ile başlayan metin formül olmaz', str_contains($ck(['sinif' => 'alis', 'bicim' => 'csv'])['govde'], ";'=1+1;"));
$sql("UPDATE sebo_kartlar SET ad = 'BAŞKA SATICI' WHERE tur = 'cari' AND sebo_anahtar = '51'");
$r = $ck(['sinif' => 'alis', 'bicim' => 'xlsx']);
ok('XLSX: geçerli zip', $uyariYok($r) && $r['kod'] === 200 && strlen($r['govde']) > 2000, (string)strlen($r['govde']));
$r = $ck(['sinif' => 'alis', 'bicim' => 'liste', 'belge' => '4101']);
ok('Yazdır (liste): yatay A4, süzgeç uygulanır, "SEBO" yok', $uyariYok($r) && str_contains($r['govde'], 'T.Kayıt: 1') && str_contains($r['govde'], 'Belge No 4101') && !preg_match('/SEBO/iu', $yazi($r['govde'])));
$r = $ck(['sebo' => '601']);
ok('Yazdır (tek fatura): satırlar, toplamlar, "SEBO" yok', $uyariYok($r) && str_contains($r['govde'], 'AYVA DÖKME') && str_contains($r['govde'], '1.060,50') && !preg_match('/SEBO/iu', $yazi($r['govde'])));
$rr = [$ck(['sebo' => '603']), $ck(['sebo' => '88888'])]; ok('Yazdır: silinen / olmayan ref → 404', $rr[0]['kod'] === 404 && $rr[1]['kod'] === 404, json_encode([$rr[0]['kod'], $rr[0]['hata'], substr($rr[0]['govde'], 0, 200), $rr[1]['kod']], JSON_UNESCAPED_UNICODE));
$r = $ck(['sebo' => '601'], ['admin' => false, 'perms' => ['muhasebe.satis_faturalari.read', 'records.read', 'reports.export']]);
ok('Alış sayfası izni olmayan ayna faturasını yazdıramaz', $r['kod'] === 403 || str_contains((string)$r['hata'], 'forbidden'), (string)$r['kod']);
$r = $ck(['sebo' => '601'], ['admin' => false, 'perms' => ['muhasebe.alis_faturalari.read', 'records.read', 'reports.export']]);
ok('Ayna okuma izni olmayan ayna faturasını yazdıramaz', !str_contains($r['govde'], 'ÖRNEK TEDARİKÇİ'), (string)$r['kod']);

echo "\n=== 3. Yetki ===\n";
$faturaGor = ['muhasebe.alis_faturalari.read', 'muhasebe.fatura.edit', 'records.read'];
$r = $istek(['admin' => false, 'perms' => $faturaGor]);
ok('SEBO Alış izni olmayan fatura kullanıcısı: liste açılır, SEBO satırı YOK', $uyariYok($r) && str_contains($r['govde'], 'id="ftAlListe"') && !str_contains($r['govde'], 'data-sebo-ref='), substr($r['govde'], 0, 300) . $r['hata']);
$r = $istek(['admin' => false, 'perms' => $faturaGor, 'get' => ['sebo' => '601']]);
ok('SEBO Alış izni yok: ?sebo= detay açmaz', $uyariYok($r) && !str_contains($r['govde'], 'data-sebo-ref="601"') && !str_contains($r['govde'], 'ÖRNEK TEDARİKÇİ'));
$r = $istek(['admin' => false, 'perms' => $faturaGor, 'get' => ['sebo' => '601', 'parca' => 'detay']]);
ok('SEBO Alış izni yok: kısmi detay 404', $r['kod'] === 404 && !str_contains($r['govde'], 'ft-detay-kart'));
$r = $istek(['admin' => false, 'perms' => ['muhasebe.alis_faturalari.read', 'muhasebe.sebo_alis_faturalari.read'], 'get' => ['sebo' => '601']]);
ok('Alış Faturaları + SEBO Alış Faturaları Gör: liste ve detay açılır', $uyariYok($r) && str_contains($r['govde'], 'id="ftDetay" data-sebo-ref="601"') && str_contains($r['govde'], 'data-sebo-ref="604"'), $r['hata'] ?? '');
$r = $istek(['admin' => false, 'perms' => ['muhasebe.alis_faturalari.read', 'muhasebe.sebo_alis_faturalari.read'], 'aktif_depo' => 'Merkez Depo', 'depolar' => ['Merkez Depo']]);
ok('depo kısıtlı kullanıcı: SEBO satırı YOK (SEBO belgeleri depoya göre süzülmez)', $uyariYok($r) && str_contains($r['govde'], 'id="ftAlListe"') && !str_contains($r['govde'], 'data-sebo-ref='), $r['hata'] ?? '');
$r = $istek(['admin' => false, 'perms' => ['muhasebe.alis_faturalari.read', 'muhasebe.sebo_alis_faturalari.read'], 'aktif_depo' => 'Merkez Depo', 'depolar' => ['Merkez Depo'], 'get' => ['sebo' => '601', 'parca' => 'detay']]);
ok('depo kısıtlı kullanıcı: ?sebo= kısmi detay 404', $r['kod'] === 404);
$r = $istek(['admin' => false, 'perms' => ['muhasebe.sebo_alis_faturalari.read'], 'get' => ['sebo' => '601']]);
ok('Alış Faturaları sayfa izni yok: sayfa açılmaz (SEBO izni tek başına yetmez)', $r['kod'] === 403 || !str_contains($r['govde'], 'ÖRNEK TEDARİKÇİ'), (string)$r['kod']);

echo "\n=== 4. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
$k = $kod('config/fatura_sebo_alis.php') . $kod('config/fatura_alis_liste.php');
ok('hiçbir tabloya yazma yok (SEBO aynası, cari, stok, fatura)', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+`?[a-z_]+`?\s+SET|DELETE\s+FROM|REPLACE\s+INTO)\b/i', $k));
ok('cari / stok çekirdeği çağrılmaz', !preg_match('/\b(cari_dekont|cari_hareket_ekle|stok_fis_kaydet|fatura_kaydet|fatura_iptal)\s*\(/', $k));
ok('Firebird adaptörü yüklenmez', !preg_match('~sebo_firebird|SeboPdoOkuyucu~', $k));
preg_match("/define\('APP_SURUM', 'v(\d+)'\)/", (string)file_get_contents($ROOT . '/config/helpers.php'), $sa);
preg_match("/'yukleme-plani-v(\d+)'/", (string)file_get_contents($ROOT . '/sw.js'), $sb);
ok('sürüm ≥ v750 (APP_SURUM = sw.js önbelleği)', (int)($sa[1] ?? 0) >= 750 && ($sa[1] ?? '') === ($sb[1] ?? null), json_encode([$sa[1] ?? null, $sb[1] ?? null]));

siparis_test_bitir();
