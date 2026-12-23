<?php
// =========================================================
// scripts/fatura_sebo_alis_smoke.php — v695: Alış Faturaları içinde SEBO alış faturası ikizi (config/fatura_sebo_alis.php)
//   php scripts/fatura_sebo_alis_smoke.php   → çıkış kodu 0 = hepsi geçti. Dosya tabanlı geçici SQLite; canlı DB'ye ve SEBO'ya dokunmaz.
//   1 liste süzgeci (silinen yok, tür alış / iade / müstahsil, durum, arama, cari eşlemesi, dönem, joker güvenliği) ·
//   2 sayfa (tarihe göre karışık liste, Alış / İade çip sayıları, detay: bizim etiketler, tutarlılık, kısmi detay, HTML dengesi) ·
//   3 yetki (SEBO Alış izni yok → görünmez; izinli → görünür) · 4 statik (hiçbir tabloya yazma yok).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_fatura_test_lib.php';
require_once $ROOT . '/config/fatura_sebo_alis.php';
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
$ref = static fn(array $L): array => array_map('intval', array_column($L['satirlar'], 'sebo_ref'));
$F0 = ['ara' => '', 'tur' => '', 'durum' => 'tumu', 'donem' => 'tumu', 'bas' => '', 'bit' => '', 'sd' => '', 'cari_id' => 0];
$L = fsa_liste($db, $F0);
ok('varsayılan: SEBO\'da silinen (603) yok; tarih yeniden eskiye; tür sayısı alış 2 · iade 1', $ref($L) === [601, 602, 604] && $L['toplam_satir'] === 3 && $L['tur_say'] === ['alis' => 2, 'alis_iade' => 1], json_encode([$ref($L), $L['tur_say']]));
ok('tür: alis → iade olmayanlar; alis_iade → yalnız iade; müstahsil → SEBO satırı yok', $ref(fsa_liste($db, ['tur' => 'alis'] + $F0)) === [601, 602] && $ref(fsa_liste($db, ['tur' => 'alis_iade'] + $F0)) === [604]
    && fsa_liste($db, ['tur' => 'alis_mustahsil'] + $F0)['toplam_satir'] === 0 && fsa_liste($db, ['tur' => 'alis_iade'] + $F0)['toplam_satir'] === 1);
ok('durum: geçerli → iptal yok; iptal → yalnız iptal', $ref(fsa_liste($db, ['durum' => 'gecerli'] + $F0)) === [601, 604] && $ref(fsa_liste($db, ['durum' => 'iptal'] + $F0)) === [602]);
ok('ara: belge no 4101 · irsaliye IRS-88 · cari adı', $ref(fsa_liste($db, ['ara' => '4101'] + $F0)) === [601] && $ref(fsa_liste($db, ['ara' => 'IRS-88'] + $F0)) === [601]
    && $ref(fsa_liste($db, ['ara' => 'BAŞKA'] + $F0)) === [604]);
ok('ara: ürün adı (satırdaki stok) · rakamla cari kodu', $ref(fsa_liste($db, ['ara' => 'PLASTİK'] + $F0)) === [601] && $ref(fsa_liste($db, ['ara' => 'DÖKME'] + $F0)) === [601, 604]
    && fsa_liste($db, ['ara' => '051'] + $F0)['satirlar'] !== [] && $ref(fsa_liste($db, ['ara' => '051'] + $F0)) === [604]);
ok('ara: % ve _ joker DEĞİL', fsa_liste($db, ['ara' => '%'] + $F0)['toplam_satir'] === 0 && fsa_liste($db, ['ara' => '_'] + $F0)['toplam_satir'] === 0);
ok('cari süzgeci: bizim cari kartı → SEBO eşlemesi (cari 50); eşlenmemiş cari → boş', $ref(fsa_liste($db, ['cari_id' => $yerelCari] + $F0)) === [601, 602]
    && fsa_liste($db, ['cari_id' => $digerCari] + $F0)['toplam_satir'] === 0);
ok('dönem: son 30 gün → 40 gün önceki fatura (604) yok; özel aralık', $ref(fsa_liste($db, ['donem' => '30g'] + $F0)) === [601, 602]
    && $ref(fsa_liste($db, ['donem' => 'ozel', 'bas' => $eski, 'bit' => $eski] + $F0)) === [604]);

echo "\n=== 2. Sayfa ===\n";
$r = $istek(['admin' => true]);
$h = $bolge($r['govde']);
ok('liste (yönetici): SEBO satırları yerel belgelerle aynı listede (#ftListe), SEBO rozeti, silinen yok', $uyariYok($r) && preg_match('#<ul class="ft-liste" id="ftListe"[^>]*>.*data-sebo-ref="601".*</ul>#s', $h)
    && str_contains($h, 'ft-rozet--sebo') && !str_contains($h, 'data-sebo-ref="603"') && str_contains($h, 'href="alis_faturalari.php?sebo=601"'), substr($r['govde'], 0, 400) . $r['hata']);
$yerelIlk = strpos($h, 'data-id="'); $s601 = strpos($h, 'data-sebo-ref="601"'); $s604 = strpos($h, 'data-sebo-ref="604"');
ok('tarihe göre karışık: bugünkü SEBO faturası en üstte, 40 gün önceki en altta', $s601 !== false && $yerelIlk !== false && $s601 < $yerelIlk && $s604 > $yerelIlk);
ok('iade satırı İade rozetiyle (data-tur=alis_iade)', (bool)preg_match('#data-sebo-ref="604" data-tur="alis_iade"#', $h));
$cip = static function (string $h, string $t): ?int { return preg_match('#tur=' . $t . '"[^>]*>[^<]*<span class="ft-cip-say">(\d+)</span>#', $h, $m) ? (int)$m[1] : null; };
ok('Alış çipi 2 + yerel, İade çipi 1 + yerel', $cip($h, 'alis') === 2 + (int)$tek("SELECT COUNT(*) FROM fatura_belgeler WHERE tur = 'alis'") && $cip($h, 'alis_iade') === 1 + (int)$tek("SELECT COUNT(*) FROM fatura_belgeler WHERE tur = 'alis_iade'"),
    json_encode([$cip($h, 'alis'), $cip($h, 'alis_iade')]));
$r = $istek(['admin' => true, 'get' => ['tur' => 'alis_iade']]);
ok('İade süzgecinde yalnız SEBO iadesi', $uyariYok($r) && str_contains($r['govde'], 'data-sebo-ref="604"') && !str_contains($r['govde'], 'data-sebo-ref="601"'));
$r = $istek(['admin' => true, 'get' => ['tur' => 'alis_mustahsil']]);
ok('Müstahsil süzgecinde SEBO satırı yok', $uyariYok($r) && !str_contains($r['govde'], 'data-sebo-ref='));

$r = $istek(['admin' => true, 'get' => ['sebo' => '601']]);
$h = $bolge($r['govde']);
ok('detay: data-sayfa=detay, SEBO rozeti, belge no, cari adı, açık satır işaretli', $uyariYok($r) && str_contains($h, 'data-sayfa="detay"') && str_contains($h, 'id="ftDetay" data-sebo-ref="601"')
    && str_contains($h, '<h2 class="ft-unvan">4101</h2>') && str_contains($h, 'ÖRNEK TEDARİKÇİ') && (bool)preg_match('#data-sebo-ref="601"[^>]*aria-current="true"#', $h), substr($r['govde'], 0, 600) . $r['hata']);
ok('detay: bizim satır başlıkları (Kod · Ürün / hizmet · B.fiyat · İsk %); ürün, birim, üretici', str_contains($h, '>Ürün / hizmet<') && str_contains($h, '>B.fiyat (TL)<') && str_contains($h, '>İsk %<')
    && str_contains($h, 'AYVA DÖKME') && str_contains($h, '>100 <small>KG</small>') && str_contains($h, 'Üretici: ÖRNEK ÜRETİCİ') && str_contains($h, '>2+1,33<'));
ok('detay: satır Tutar KDV hariç (Brüt − İskonto): 760,00 ve 290,00', str_contains($h, '>760,00<') && str_contains($h, '>290,00<'));
ok('detay: toplamlar bizim adlarla (Ara toplam · İskonto · KDV matrahı · Genel toplam), SEBO adları yok', str_contains($h, '<dt>Ara toplam</dt><dd>1.100,00 TL</dd>') && str_contains($h, '<dt>İskonto</dt><dd>50,00 TL</dd>')
    && str_contains($h, '<dt>KDV matrahı</dt><dd>1.050,00 TL</dd>') && str_contains($h, '1.060,50 TL') && str_contains($h, '<dt>Belge ödemesi</dt><dd>500,00 TL</dd>')
    && !str_contains($h, '>Brüt<') && !str_contains($h, '>Matrah<') && !str_contains($h, '<dt>Rüsum</dt>') && !str_contains($h, '<dt>Tevkifat</dt>') && !str_contains($h, '<dt>Ödenecek</dt>'));
ok('detay: tutarlılık — SEBO kurallarının hepsi tutuyor', str_contains($h, 'toplam kuralının hepsi tutuyor'));
ok('detay: diğer bilgiler (irsaliye, şube, vade, SEBO Ref)', str_contains($h, 'IRS-88') && str_contains($h, 'MERKEZ ŞUBE') && str_contains($h, '<dt>Vade</dt>') && str_contains($h, '<dt>SEBO Ref</dt><dd>601</dd>'));
$dt = substr($h, (int)strpos($h, '<section class="ft-detay"'));
$dt = substr($dt, 0, (int)strpos($dt, '</section>'));
ok('detay: SEBO bilgisi (cari alacağını ve stok girişini SEBO yazar); yazdır / düzenle / iptal / form yok', str_contains($dt, 'Cari alacağını ve stok girişini SEBO yazar')
    && !str_contains($dt, 'fatura_cikti.php?id=') && !str_contains($dt, 'duzenle=') && !str_contains($dt, 'data-modal-iptal') && !str_contains($dt, '<form'));
ok('detay: açıklama kaçışlı (XSS yok)', str_contains($h, 'ÖRNEK &lt;b&gt;NOT&lt;/b&gt;'));
ok('detay: HTML dengeli, yinelenen id yok', $denge($h) === [], implode(' | ', $denge($h)));
$sql('UPDATE sebo_alis_faturalari SET kdv_toplami = 11 WHERE sebo_ref = 601');
$r = $istek(['admin' => true, 'get' => ['sebo' => '601']]);
ok('detay: bozuk toplam tutarlılık uyarısı verir', $uyariYok($r) && str_contains($r['govde'], 'kural tutmuyor') && str_contains($r['govde'], 'KDV = satır toplamı'));
$sql('UPDATE sebo_alis_faturalari SET kdv_toplami = 10.5 WHERE sebo_ref = 601');
$r = $istek(['admin' => true, 'get' => ['sebo' => '604']]);
ok('iade detayı: İade rozeti, iade edilen belge', $uyariYok($r) && str_contains($r['govde'], 'data-tur="alis_iade"') && str_contains($r['govde'], '<dt>İade edilen belge</dt><dd>4090</dd>'));
$r = $istek(['admin' => true, 'get' => ['sebo' => '602']]);
ok('iptal fatura: İPTAL şeridi, satır yok notu', $uyariYok($r) && str_contains($r['govde'], "SEBO'da iptal edildi") && str_contains($r['govde'], 'satırları SEBO\'da silinir'));
$r = $istek(['admin' => true, 'get' => ['sebo' => '601', 'parca' => 'detay']]);
ok('kısmi detay (?sebo=&parca=detay): yalnız #ftDetay, sayfa başlığı yok', $uyariYok($r) && str_starts_with(trim($r['govde']), '<section class="ft-detay" id="ftDetay" data-sebo-ref="601"') && !str_contains($r['govde'], '<html'), substr($r['govde'], 0, 200));
$r = $istek(['admin' => true, 'get' => ['sebo' => '88888']]);
ok('olmayan SEBO ref: "aynada yok" mesajı, hata yok', $uyariYok($r) && str_contains($r['govde'], 'Bu SEBO alış faturası aynada yok'));
$r = $istek(['admin' => true, 'get' => ['id' => (string)$yerel['id']]]);
ok('yerel belge detayı (?id=) eskisi gibi açılır', $uyariYok($r) && str_contains($r['govde'], 'data-sayfa="detay"') && !str_contains($r['govde'], 'id="ftDetay" data-sebo-ref'));
$r = fatura_t_istek_cagri(['dosya' => 'satis_faturalari.php', 'admin' => true, 'get' => ['sebo' => '601']]);
ok('Satış Faturaları ?sebo= alış REF\'ini açmaz (ihracat aynasında yok)', $uyariYok($r) && !str_contains($r['govde'], 'ÖRNEK TEDARİKÇİ'));

echo "\n=== 3. Yetki ===\n";
$faturaGor = ['muhasebe.alis_faturalari.read', 'muhasebe.fatura.edit', 'records.read'];
$r = $istek(['admin' => false, 'perms' => $faturaGor]);
ok('SEBO Alış izni olmayan fatura kullanıcısı: liste açılır, SEBO satırı YOK', $uyariYok($r) && str_contains($r['govde'], 'id="ftListe"') && !str_contains($r['govde'], 'data-sebo-ref='), substr($r['govde'], 0, 300) . $r['hata']);
$r = $istek(['admin' => false, 'perms' => $faturaGor, 'get' => ['sebo' => '601']]);
ok('SEBO Alış izni yok: ?sebo= detay açmaz', $uyariYok($r) && !str_contains($r['govde'], 'data-sebo-ref="601"') && !str_contains($r['govde'], 'ÖRNEK TEDARİKÇİ'));
$r = $istek(['admin' => false, 'perms' => $faturaGor, 'get' => ['sebo' => '601', 'parca' => 'detay']]);
ok('SEBO Alış izni yok: kısmi detay 404', $r['kod'] === 404 && !str_contains($r['govde'], 'ft-detay-kart'));
$r = $istek(['admin' => false, 'perms' => ['muhasebe.alis_faturalari.read', 'muhasebe.sebo_alis_faturalari.read'], 'get' => ['sebo' => '601']]);
ok('Alış Faturaları + SEBO Alış Faturaları Gör: liste ve detay açılır', $uyariYok($r) && str_contains($r['govde'], 'id="ftDetay" data-sebo-ref="601"') && str_contains($r['govde'], 'data-sebo-ref="604"'), $r['hata'] ?? '');
$r = $istek(['admin' => false, 'perms' => ['muhasebe.alis_faturalari.read', 'muhasebe.sebo_alis_faturalari.read'], 'aktif_depo' => 'Merkez Depo', 'depolar' => ['Merkez Depo']]);
ok('depo kısıtlı kullanıcı: SEBO satırı YOK (SEBO belgeleri depoya göre süzülmez)', $uyariYok($r) && str_contains($r['govde'], 'id="ftListe"') && !str_contains($r['govde'], 'data-sebo-ref='), $r['hata'] ?? '');
$r = $istek(['admin' => false, 'perms' => ['muhasebe.alis_faturalari.read', 'muhasebe.sebo_alis_faturalari.read'], 'aktif_depo' => 'Merkez Depo', 'depolar' => ['Merkez Depo'], 'get' => ['sebo' => '601', 'parca' => 'detay']]);
ok('depo kısıtlı kullanıcı: ?sebo= kısmi detay 404', $r['kod'] === 404);
$r = $istek(['admin' => false, 'perms' => ['muhasebe.sebo_alis_faturalari.read'], 'get' => ['sebo' => '601']]);
ok('Alış Faturaları sayfa izni yok: sayfa açılmaz (SEBO izni tek başına yetmez)', $r['kod'] === 403 || !str_contains($r['govde'], 'ÖRNEK TEDARİKÇİ'), (string)$r['kod']);

echo "\n=== 4. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
$k = $kod('config/fatura_sebo_alis.php');
ok('hiçbir tabloya yazma yok (SEBO aynası, cari, stok, fatura)', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+`?[a-z_]+`?\s+SET|DELETE\s+FROM|REPLACE\s+INTO)\b/i', $k));
ok('cari / stok çekirdeği çağrılmaz', !preg_match('/\b(cari_dekont|cari_hareket_ekle|stok_fis_kaydet|fatura_kaydet|fatura_iptal)\s*\(/', $k));
ok('Firebird adaptörü yüklenmez', !preg_match('~sebo_firebird|SeboPdoOkuyucu~', $k));
preg_match("/define\('APP_SURUM', 'v(\d+)'\)/", (string)file_get_contents($ROOT . '/config/helpers.php'), $sa);
preg_match("/'yukleme-plani-v(\d+)'/", (string)file_get_contents($ROOT . '/sw.js'), $sb);
ok('sürüm ≥ v695 (APP_SURUM = sw.js önbelleği)', (int)($sa[1] ?? 0) >= 695 && ($sa[1] ?? '') === ($sb[1] ?? null), json_encode([$sa[1] ?? null, $sb[1] ?? null]));

siparis_test_bitir();
