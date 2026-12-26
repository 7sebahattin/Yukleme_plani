<?php
// =========================================================
// scripts/kantar_kaynak_smoke.php — Mal Kabul veri kaynakları (v612): config/kantar_kaynak.php + kantar.php / kantar_create.php / kantar_edit.php / _kantar_form.php
//   php scripts/kantar_kaynak_smoke.php      → çıkış kodu 0 = hepsi geçti
// Geçici dosya SQLite + stub auth (scripts/_stok_test_lib.php; canlı DB'ye dokunmaz). Kapsam: öneriler cari / stok / operasyon tanımı / önceki fişten;
// eski Tanımlar (material_definitions) adı ARTIK önerilmez; eski tablo YOKKEN create/edit render + kayıt; eski tabloya INSERT yok; dara formülü eşitliği
// (10 kasa × 1,8 + 1 palet × 25 = 43); depo yalnız depot_options; stok ek şeması yoksa kasa/palet boş + not; hızlı ekle öznitelikleri/izin; statik.
// =========================================================
require_once __DIR__ . '/_stok_test_lib.php';
require_once __DIR__ . '/_kantar_test_lib.php';
$db = db();
$IS_ADMIN = true; $UID = 1;
function say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }

echo "=== 0. Kurulum (cari + stok + ek şema + operasyon tanımları + önceki fiş + eski Tanımlar satırları) ===\n";
$K0 = kk_kur($db);
ok('örnek veri: stok ek şeması hazır, cari ek şeması hazır', stok_ek_hazir($db) && cari_ek_hazir($db));
ok('müstahsil + pasif cari açıldı', $K0['mustahsil_ok']);
$fisEski = $K0['eski_fis'];
$mdSayi = say('material_definitions');

echo "\n=== 1. Öneri listeleri (kantar_oneri_listeleri) ===\n";
$L = kantar_oneri_listeleri($db);
$C = $L['combo'];
ok('firma: aktif cari unvanları (tüm tipler) + önceki fiş', in_array('Örnek Tarım Ltd.', $C['firma'], true) && in_array('DENEME GIDA A.Ş.', $C['firma'], true) && in_array('ÖRNEK MÜSTAHSİL KOOPERATİFİ', $C['firma'], true) && in_array('GEÇMİŞ FİRMA', $C['firma'], true), json_encode($C['firma'], JSON_UNESCAPED_UNICODE));
ok('firma: pasif cari ve eski Tanımlar adı ÖNERİLMEZ', !in_array('PASİF CARİ LTD.', $C['firma'], true) && !in_array('ESKİ TANIM FİRMA', $C['firma'], true) && !in_array('Firma Örnek', $C['firma'], true));
ok('ürün: aktif stok kartı tip=urun + önceki fiş', in_array('DOMATES (SALKIM)', $C['urun'], true) && in_array('Biber (Dolmalık)', $C['urun'], true) && in_array('GEÇMİŞ ÜRÜN', $C['urun'], true), json_encode($C['urun'], JSON_UNESCAPED_UNICODE));
ok('ürün: pasif kart, malzeme kartı ve eski Tanımlar ürünü ÖNERİLMEZ', !in_array('LİMON (YERLİ)', $C['urun'], true) && !in_array("KASA 6'LI PLASTİK", $C['urun'], true) && !in_array('ESKİ TANIM ÜRÜN', $C['urun'], true) && !in_array('Kayısı', $C['urun'], true));
ok('müstahsil: yalnız cari tip=mustahsil (kolon yokken geçmiş okunmaz)', $C['mustahsil'] === ['ÖRNEK MÜSTAHSİL KOOPERATİFİ'], json_encode($C['mustahsil'], JSON_UNESCAPED_UNICODE));
ok('malın sahibi: tüm aktif cari', in_array('ÖRNEK TARIM LTD.', $C['mal_sahibi'], true) && in_array('ÖRNEK MÜSTAHSİL KOOPERATİFİ', $C['mal_sahibi'], true) && !in_array('PASİF CARİ LTD.', $C['mal_sahibi'], true));
ok('lokasyon: operasyon tanımı (aktif) + önceki fiş; eski Tanımlar yeri yok', in_array('ANTALYA HAL', $C['lokasyon'], true) && in_array('GEÇMİŞ YER', $C['lokasyon'], true) && !in_array('PASİF LOKASYON', $C['lokasyon'], true) && !in_array('ESKİ TANIM YER', $C['lokasyon'], true), json_encode($C['lokasyon'], JSON_UNESCAPED_UNICODE));
ok('bölge: operasyon tanımı', $L['bolge'] === ['AKDENİZ'], json_encode($L['bolge'], JSON_UNESCAPED_UNICODE));
ok('şoför: operasyon tanımı normalize_suggest_value ile (TR-büyük, tek boşluk); eski Tanımlar şoförü yok', $C['sofor'] === ['ÖRNEK ŞOFÖR'], json_encode($C['sofor'], JSON_UNESCAPED_UNICODE));
ok('plaka: operasyon tanımı + önceki fiş', in_array('07 ÖRN 001', $L['plaka'], true) && in_array('34 GEÇ 99', $L['plaka'], true));
$__d = $C['depo']; sort($__d);
ok('depo: YALNIZ depot_options (eski Tanımlar deposu + en son fişteki serbest ad önerilmez; son 3 yalnız listeden)', $__d === ['Merkez Depo', 'Şube Depo'] && ($L['son']['depo'] ?? -1) === 2, json_encode([$C['depo'], $L['son']['depo'] ?? null], JSON_UNESCAPED_UNICODE));
ok('son 3: en son fişin firması en üstte, kalanı TR-duyarsız alfabetik', ($C['firma'][0] ?? '') === 'GEÇMİŞ FİRMA' && ($L['son']['firma'] ?? 0) === 3
    && ($__k = array_slice($C['firma'], 3)) === (function (array $x): array { usort($x, fn($a, $b) => strcmp(kantar_fold($a), kantar_fold($b))); return $x; })($__k), json_encode($C['firma'], JSON_UNESCAPED_UNICODE));
$kasaAd = array_column($L['kasa'], 'name'); $paletAd = array_column($L['palet'], 'name');
// v614: ambalaj tipi Kasa verilmiş ÜRÜN kartı (eski/yanlış veri) kasa listesine girmez
$__kt = (int)$db->query("SELECT id FROM stok_tanimlar WHERE tur = 'ambalaj_tip' AND kod = 'kasa'")->fetchColumn();
$__uk = (int)$db->query("SELECT id FROM stok_kartlar WHERE tip = 'urun' AND aktif = 1 ORDER BY id LIMIT 1")->fetchColumn();
$db->prepare('UPDATE stok_kartlar SET ambalaj_tip_id = ?, birim_dara_kg = 1 WHERE id = ?')->execute([$__kt, $__uk]);
ok('v614: ambalaj tipi Kasa olan ÜRÜN kartı kantar kasa listesine girmez', $__kt > 0 && $__uk > 0 && kantar_ambalaj_listesi($db, 'kasa') === [['name' => "KASA 6'LI PLASTİK", 'unit_dara_kg' => 1.8]], json_encode(kantar_ambalaj_listesi($db, 'kasa'), JSON_UNESCAPED_UNICODE));
$db->prepare('UPDATE stok_kartlar SET ambalaj_tip_id = NULL, birim_dara_kg = NULL WHERE id = ?')->execute([$__uk]);
ok('kasa: ambalaj tipi kasa olan aktif stok kartı + darası 1,8 (stok_kartlar.birim_dara_kg)', $L['kasa_list'] === [['name' => "KASA 6'LI PLASTİK", 'unit_dara_kg' => 1.8]], json_encode($L['kasa_list'], JSON_UNESCAPED_UNICODE));
ok('palet: ambalaj tipi palet olan aktif stok kartı + darası 25', $L['palet_list'] === [['name' => 'EURO PALET', 'unit_dara_kg' => 25.0]], json_encode($L['palet_list'], JSON_UNESCAPED_UNICODE));
ok('kasa açılır listesi: önceki fişin cinsi üstte (recent), eski Tanımlar kasası yok', ($L['kasa'][0]['name'] ?? '') === 'GEÇMİŞ KASA' && !empty($L['kasa'][0]['recent']) && in_array("KASA 6'LI PLASTİK", $kasaAd, true) && !in_array('ESKİ TANIM KASA', $kasaAd, true) && !in_array('ESKİ TANIM PALET', $paletAd, true));
ok('ambalaj_hazir = true; hızlı ekle (yönetici) cari + stok açık', $L['ambalaj_hazir'] === true && $L['hizli'] === ['cari' => true, 'stok' => true], json_encode($L['hizli']));
ok('okuma eski tabloya dokunmadı', say('material_definitions') === $mdSayi);

echo "\n=== 2. Dara formülü (eski Tanımlar ile AYNI sonuç) ===\n";
$eskiKasa = $db->query("SELECT name, unit_dara_kg FROM material_definitions WHERE type = 'kasa_cinsi' AND name = 'Kasa 6''lı Plastik'")->fetch();
$eskiPalet = $db->query("SELECT name, unit_dara_kg FROM material_definitions WHERE type = 'palet_tipi' AND name = 'Euro Palet'")->fetch();
$yeniKasa = (float)$L['kasa_list'][0]['unit_dara_kg']; $yeniPalet = (float)$L['palet_list'][0]['unit_dara_kg'];
$eski = 10 * (float)$eskiKasa['unit_dara_kg'] + 1 * (float)$eskiPalet['unit_dara_kg'];
$yeni = 10 * $yeniKasa + 1 * $yeniPalet;
ok('10 kasa × 1,8 + 1 palet × 25 = 43 (yeni kaynak) == eski formül', abs($yeni - 43.0) < 1e-9 && abs($yeni - $eski) < 1e-9, "$yeni / $eski");

echo "\n=== 3. Depo denetimi (kantar_depo_hatasi) ===\n";
ok('listedeki depo geçer (TR-duyarsız)', kantar_depo_hatasi('Merkez Depo') === null && kantar_depo_hatasi('MERKEZ DEPO') === null && kantar_depo_hatasi('şube depo') === null);
ok('serbest depo adı reddedilir', is_string(kantar_depo_hatasi('Serbest Depo')) && str_contains((string)kantar_depo_hatasi('Serbest Depo'), 'Depo listeden'));
ok('düzenlemede kayıtlı eski ad DEĞİŞMEDİYSE korunur, başka serbest ad yine red', kantar_depo_hatasi('ESKİ SERBEST DEPO', 'ESKİ SERBEST DEPO') === null && kantar_depo_hatasi('Başka Depo', 'ESKİ SERBEST DEPO') !== null);

echo "\n=== 4. Kayıt (kantar_create.php gerçek alt süreç) — eski tabloya INSERT yok ===\n";
$JSON = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
$post = ['csrf' => 'test-csrf-belirteci', 'giris_tarih' => '2026-11-20', 'firma_adi' => 'Yeni Serbest Firma', 'malin_cinsi' => 'Domates (Salkım)', 'depo' => 'Merkez Depo',
    'geldigi_yer' => 'Yeni Yer', 'sofor' => 'Yeni Şoför', 'tartim1' => '1000', 'tartim2' => '100',
    'kp_rows' => [['tip' => 'kasa', 'cinsi' => "Kasa 6'lı Plastik", 'sayisi' => '10'], ['tip' => 'palet', 'cinsi' => 'Euro Palet', 'sayisi' => '1'], ['tip' => 'kasa', 'cinsi' => 'Listede Olmayan Kasa', 'sayisi' => '2', 'birim_dara_kg' => '1,5']],
    'gruplar' => [['grup_adi' => 'Yeni Grup Firma', 'palet_sayisi' => '1', 'kasa_adedi' => '10', 'brut_kg' => '900']]];
$r = kk_istek(['dosya' => 'kantar_create.php', 'post' => $post, 'server' => ['REQUEST_METHOD' => 'POST'] + $JSON]);
$j = json_decode((string)preg_replace('/^.*?(\{"ok".*)$/s', '$1', $r['govde']), true);
ok('kantar_create: 200 JSON ok', $r['hata'] === null && is_array($j) && !empty($j['ok']), $r['kod'] . ' ' . (string)$r['hata'] . ' ' . mb_substr($r['govde'], -400));
$yid = (int)($j['id'] ?? 0);
$f = $yid ? $db->query("SELECT * FROM kantar_fisleri WHERE id = $yid")->fetch() : [];
ok('fiş yazıldı: kasa darası 10×1,8 + 2×1,5 = 21, palet 1×25 = 25 (birim dara stok kartından; elle girilen korunur)', $f && abs((float)$f['kasa_dara_total'] - 21.0) < 1e-6 && abs((float)$f['palet_dara_total'] - 25.0) < 1e-6 && (int)$f['kasa_sayisi'] === 12, json_encode($f, JSON_UNESCAPED_UNICODE));
$kp = $yid ? $db->query("SELECT cinsi, birim_dara_kg FROM kantar_kasa_palet_satir WHERE fis_id = $yid ORDER BY id")->fetchAll() : [];
ok('kasa/palet satırları birim daralarıyla', count($kp) === 3 && (float)$kp[0]['birim_dara_kg'] === 1.8 && (float)$kp[1]['birim_dara_kg'] === 25.0 && (float)$kp[2]['birim_dara_kg'] === 1.5, json_encode($kp, JSON_UNESCAPED_UNICODE));
ok('serbest firma/ürün/yer/şoför/kasa/grup adı eski Tanımlar\'a YAZILMADI (INSERT yok)', say('material_definitions') === $mdSayi, say('material_definitions') . ' / ' . $mdSayi);
ok('firma metin olarak saklandı (TR-büyük), cari/stok kartı AÇILMADI', $f && $f['firma_adi'] === 'YENİ SERBEST FİRMA' && say('cari_kartlar', "unvan LIKE '%Serbest%'") === 0 && say('stok_kartlar', "ad LIKE '%Listede Olmayan%'") === 0);
$r2 = kk_istek(['dosya' => 'kantar_create.php', 'post' => ['depo' => 'Serbest Depo'] + $post, 'server' => ['REQUEST_METHOD' => 'POST'] + $JSON]);
ok('serbest depo adı → 422, kayıt yok', $r2['kod'] === 422 && str_contains($r2['govde'], 'Depo listeden') && say('kantar_fisleri', "depo = 'SERBEST DEPO'") === 0, $r2['kod'] . ' ' . mb_substr($r2['govde'], -300));

echo "\n=== 5. Render (kantar.php penceresi + kantar_edit.php) ===\n";
$g = kk_istek(['dosya' => 'kantar.php']);
$cd = kk_json($g['govde'], 'mkComboData');
ok('kantar.php render: 200, mkComboData yeni kaynaklardan', $g['hata'] === null && is_array($cd) && in_array('Örnek Tarım Ltd.', $cd['firma'] ?? [], true) && !in_array('ESKİ TANIM FİRMA', $cd['firma'] ?? [], true) && ($cd['depo'] ?? null) === ['Merkez Depo', 'Şube Depo'], (string)$g['hata'] . ' ' . mb_substr($g['govde'], 0, 300));
$__kl = array_values(array_filter(kk_json($g['govde'], 'kasaListData') ?? [], fn($x) => ($x['name'] ?? '') === "KASA 6'LI PLASTİK"));
ok('kantar.php: kasaListData stok kartından (1,8)', count($__kl) === 1 && (float)$__kl[0]['dara'] === 1.8, json_encode(kk_json($g['govde'], 'kasaListData'), JSON_UNESCAPED_UNICODE));
ok('kantar.php: hızlı ekle öznitelikleri (firma cari · ürün stok/urun · müstahsil cari/mustahsil) + _hizli bayrağı', str_contains($g['govde'], 'data-mkcb="firma" data-uppercase="tr" data-mkcb-hizli="cari"')
    && str_contains($g['govde'], 'data-mkcb="urun" data-uppercase="tr" data-mkcb-hizli="stok" data-mkcb-hizli-kart-tip="urun"')
    && str_contains($g['govde'], 'data-mkcb-hizli="cari" data-mkcb-hizli-tip="mustahsil"') && ($cd['_hizli'] ?? null) === ['cari' => true, 'stok' => true]);
$pFormSon = strpos($g['govde'], '</form>', (int)strpos($g['govde'], 'id="kantarForm"'));
$pHk = strpos($g['govde'], 'id="hkModal"');
ok('ortak Hızlı ekle penceresi BİR KEZ ve kantarForm DIŞINDA (iç içe form yok)', $pHk !== false && substr_count($g['govde'], 'id="hkModal"') === 1 && $pFormSon !== false && $pHk > $pFormSon && str_contains($g['govde'], 'assets/hizli_kart.js'));
ok('stok ek şeması hazırken ambalaj notu YOK', !str_contains($g['govde'], 'migrate.php#stok-ek'));
$gy = kk_istek(['dosya' => 'kantar.php', 'admin' => false, 'perms' => ['kantar.read', 'kantar.create']]);
ok('cari/stok/hızlı kart izni yoksa: hızlı ekle özniteliği ve pencere ÇİZİLMEZ (form yine çalışır)', $gy['hata'] === null && str_contains($gy['govde'], 'id="kantarForm"') && !str_contains($gy['govde'], 'data-mkcb-hizli') && !str_contains($gy['govde'], 'id="hkModal"') && (kk_json($gy['govde'], 'mkComboData')['_hizli'] ?? null) === ['cari' => false, 'stok' => false], (string)$gy['hata']);
$gh = kk_istek(['dosya' => 'kantar.php', 'admin' => false, 'perms' => ['kantar.read', 'kantar.create', 'hizli_kart.create']]);
ok('yalnız hizli_kart.create (Roller) ile hızlı ekle açılır', $gh['hata'] === null && str_contains($gh['govde'], 'data-mkcb-hizli="cari"') && str_contains($gh['govde'], 'id="hkModal"'), (string)$gh['hata']);
$ge = kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$yid]]);
ok('kantar_edit.php render: form + yeni kaynak + pencere form dışında', $ge['hata'] === null && $ge['kod'] === 200 && str_contains($ge['govde'], 'id="kantarForm"') && in_array(kantar_fold('Domates (Salkım)'), array_map('kantar_fold', kk_json($ge['govde'], 'mkComboData')['urun'] ?? []), true)
    && strpos($ge['govde'], 'id="hkModal"') > strpos($ge['govde'], '</form>', (int)strpos($ge['govde'], 'id="kantarForm"')), (string)$ge['hata'] . ' ' . mb_substr($ge['govde'], -300));

echo "\n=== 6. Eski Tanımlar tablosu YOKKEN ===\n";
$db->exec('DROP TABLE material_definitions');
$g0 = kk_istek(['dosya' => 'kantar.php']);
ok('kantar.php render hatasız', $g0['hata'] === null && $g0['kod'] === 200 && str_contains($g0['govde'], 'id="kantarForm"'), (string)$g0['hata'] . ' ' . mb_substr($g0['govde'], -300));
$r0 = kk_istek(['dosya' => 'kantar_create.php', 'post' => ['firma_adi' => 'Tanımsız Firma'] + $post, 'server' => ['REQUEST_METHOD' => 'POST'] + $JSON]);
$j0 = json_decode((string)preg_replace('/^.*?(\{"ok".*)$/s', '$1', $r0['govde']), true);
ok('kantar_create kayıt çalışır', $r0['hata'] === null && !empty($j0['ok']), $r0['kod'] . ' ' . (string)$r0['hata'] . ' ' . mb_substr($r0['govde'], -300));
$id0 = (int)($j0['id'] ?? 0);
$ge0 = kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id0]]);
ok('kantar_edit render hatasız', $ge0['hata'] === null && $ge0['kod'] === 200 && str_contains($ge0['govde'], 'id="kantarForm"'), (string)$ge0['hata']);
$pe = kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id0], 'post' => ['id' => (string)$id0, 'firma_adi' => 'Düzeltilmiş Firma', 'tartim1' => '2000'] + $post, 'server' => ['REQUEST_METHOD' => 'POST']]);
$fe = $db->query("SELECT firma_adi, tartim1, kasa_dara_total, palet_dara_total FROM kantar_fisleri WHERE id = $id0")->fetch();
ok('kantar_edit kayıt çalışır (kantar_view\'e yönlenir, dara yine 21 + 25)', $pe['hata'] === null && in_array('Location: kantar_view.php?id=' . $id0, $pe['basliklar'], true) && $fe['firma_adi'] === 'DÜZELTİLMİŞ FİRMA' && (float)$fe['tartim1'] === 2000.0 && abs((float)$fe['kasa_dara_total'] - 21.0) < 1e-6 && abs((float)$fe['palet_dara_total'] - 25.0) < 1e-6, (string)$pe['hata'] . ' ' . json_encode([$pe['basliklar'], $fe], JSON_UNESCAPED_UNICODE));
ok('eski tablo yeniden OLUŞTURULMADI (hiçbir yazım yok)', !in_array('material_definitions', $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN), true));
$db->prepare("UPDATE kantar_fisleri SET depo = 'ESKİ SERBEST DEPO' WHERE id = ?")->execute([$id0]);
$pe2 = kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id0], 'post' => ['id' => (string)$id0, 'depo' => 'ESKİ SERBEST DEPO', 'aciklama' => 'eski depo korunur'] + $post, 'server' => ['REQUEST_METHOD' => 'POST']]);
$pe3 = kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id0], 'post' => ['id' => (string)$id0, 'depo' => 'Başka Serbest Depo'] + $post, 'server' => ['REQUEST_METHOD' => 'POST']]);
ok('düzenleme: kayıtlı eski depo korunur; yeni serbest depo reddedilir', in_array('Location: kantar_view.php?id=' . $id0, $pe2['basliklar'], true) && str_contains($pe3['govde'], 'Depo listeden') && say('kantar_fisleri', "id = ? AND depo = 'ESKİ SERBEST DEPO'", [$id0]) === 1, json_encode([$pe2['basliklar'], $pe2['hata'], $pe3['hata']], JSON_UNESCAPED_UNICODE));

echo "\n=== 6b. Sayı yazımı: ekranda görünen net = kaydedilen net (v727) ===\n";
foreach ([['13960.5', 13960.5], ['13960,5', 13960.5], ['13.960,5', 13960.5], ['13.960', 13960.0], ['1.234.567', 1234567.0], ['13960', 13960.0], ['0.480', 0.48], ['0,48', 0.48], ['1.8', 1.8], ['1.25', 1.25],
          [' 13 960.5 ', 13960.5], ["13\u{00A0}960,5", 13960.5], ['', 0.0], [null, 0.0], ['abc', 0.0], ['12,5 kg', 12.5], [13960.125, 13960.125], [5, 5.0], [[], 0.0], ['1e999', 0.0]] as [$_g, $_b]) {
    ok('kantar_num(' . json_encode($_g, JSON_PARTIAL_OUTPUT_ON_ERROR) . ") = $_b", kantar_num($_g) === $_b, var_export(kantar_num($_g), true));
}
$noktali = ['tartim1' => '13960.5', 'tartim2' => '4960.25',
    'kp_rows' => [['tip' => 'kasa', 'cinsi' => 'Noktalı Kasa', 'sayisi' => '10', 'birim_dara_kg' => '1.8'], ['tip' => 'palet', 'cinsi' => 'Noktalı Palet', 'sayisi' => '1', 'birim_dara_kg' => '24.5']],
    'gruplar' => [['grup_adi' => 'Noktalı Grup', 'palet_sayisi' => '1', 'kasa_adedi' => '1.200', 'kasa_dara_kg' => '0.480', 'palet_dara_kg' => '24.5', 'brut_kg' => '900.5']]];
$oku = static function (int $id) use ($db): array {
    $f = $db->query("SELECT tartim1, tartim2, net_kg, kasa_dara_total, palet_dara_total FROM kantar_fisleri WHERE id = $id")->fetch() ?: [];
    $g = $db->query("SELECT kasa_adedi, kasa_dara_kg, palet_dara_kg, brut_kg FROM kantar_gruplar WHERE fis_id = $id")->fetch() ?: [];
    return array_map('floatval', array_values($f + $g));
};
$bekle = [13960.5, 4960.25, 9000.25, 18.0, 24.5, 1200.0, 0.48, 24.5, 900.5];
$rn = kk_istek(['dosya' => 'kantar_create.php', 'post' => $noktali + $post, 'server' => ['REQUEST_METHOD' => 'POST'] + $JSON]);
$idN = (int)(json_decode((string)preg_replace('/^.*?(\{"ok".*)$/s', '$1', $rn['govde']), true)['id'] ?? 0);
ok('kantar_create: noktalı ondalık 10 kat büyümez (13960.5 → 13960,5; dara 1.8; grup 0.480 / 1.200 kasa)', $idN > 0 && $oku($idN) === $bekle, json_encode($oku($idN)) . (string)$rn['hata']);
$pn = kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id0], 'post' => ['id' => (string)$id0, 'depo' => 'ESKİ SERBEST DEPO'] + $noktali + $post, 'server' => ['REQUEST_METHOD' => 'POST']]);
ok('kantar_edit: aynı kural', in_array('Location: kantar_view.php?id=' . $id0, $pn['basliklar'], true) && $oku($id0) === $bekle, json_encode($oku($id0)) . (string)$pn['hata']);
$ph = kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id0], 'post' => ['id' => (string)$id0, 'firma_adi' => '', 'tartim1' => '13.960', 'tartim2' => '100.5', 'depo' => 'ESKİ SERBEST DEPO'] + $post, 'server' => ['REQUEST_METHOD' => 'POST']]);
ok('kantar_edit: başka alan hatalıysa form tartımı aynı değerle geri çizer (13.960 → 13960, 13,96 değil)', str_contains($ph['govde'], 'Firma adı zorunludur') && preg_match('/name="tartim1"[^>]*value="13960"/s', $ph['govde']) === 1 && preg_match('/name="tartim2"[^>]*value="100,5"/s', $ph['govde']) === 1, (string)$ph['hata']);

echo "\n=== 6c. Düzenleme yarıda kalırsa hiçbir şey değişmez (v727) ===\n";
$resim = static fn(int $id): string => (string)json_encode([$db->query("SELECT * FROM kantar_fisleri WHERE id = $id")->fetchAll(), $db->query("SELECT * FROM kantar_kasa_palet_satir WHERE fis_id = $id ORDER BY id")->fetchAll(), $db->query("SELECT * FROM kantar_gruplar WHERE fis_id = $id ORDER BY id")->fetchAll()]);
$duzenle = static fn(array $ek): array => kk_istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id0], 'post' => $ek + ['id' => (string)$id0, 'depo' => 'ESKİ SERBEST DEPO', 'firma_adi' => 'Yarım Firma', 'tartim1' => '7777'] + $post, 'server' => ['REQUEST_METHOD' => 'POST']]);
foreach (['kantar_kasa_palet_satir' => 'kasa/palet satırı', 'kantar_gruplar' => 'grup satırı'] as $_t => $_ad) {
    $once = $resim($id0);
    $db->exec("CREATE TRIGGER t_hata BEFORE INSERT ON $_t BEGIN SELECT RAISE(ABORT, 'GIZLI_DB_HATASI'); END");
    $py = $duzenle([]);
    $db->exec('DROP TRIGGER t_hata');
    ok("$_ad yazılamazsa: fiş, satırlar ve gruplar eskisi gibi", $resim($id0) === $once && $once !== '[[],[],[]]' && substr_count($once, 'NOKTALI') >= 3, $resim($id0));
    ok("$_ad yazılamazsa: anlaşılır mesaj, ham veritabanı hatası ekranda yok", str_contains($py['govde'], 'kayıtlı bilgiler değişmedi') && !str_contains($py['govde'], 'GIZLI_DB_HATASI</div>') && !str_contains($py['govde'], 'Güncelleme hatası') && !str_contains($py['govde'], 'zaten kayıtlı'), (string)$py['hata']);
}
$db->exec('CREATE UNIQUE INDEX uq_t_fis_no ON kantar_fisleri (fis_no)');
$once = $resim($id0);
$pd = $duzenle(['fis_no' => '900']);
ok('başka fişin numarası yazılırsa: "zaten kayıtlı" denir, hiçbir şey değişmez', str_contains($pd['govde'], 'Bu fiş numarası zaten kayıtlı: 900') && $resim($id0) === $once, (string)$pd['hata']);
$db->exec('DROP INDEX uq_t_fis_no');
ok('hata sonrası normal kayıt yine çalışır', in_array('Location: kantar_view.php?id=' . $id0, $duzenle([])['basliklar'], true) && say('kantar_fisleri', "id = ? AND firma_adi = 'YARIM FİRMA' AND tartim1 = 7777", [$id0]) === 1);

echo "\n=== 7. Stok ek şeması YOKKEN (kasa/palet boş + yönetici notu; dara elle) ===\n";
$ESKI_DB = sys_get_temp_dir() . '/kantar_kaynak_eski_' . getmypid() . '.sqlite';
@unlink($ESKI_DB);
register_shutdown_function(static function () use ($ESKI_DB): void { @unlink($ESKI_DB); });
$e = new PDO('sqlite:' . $ESKI_DB);
$e->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$e->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$e->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);
siparis_test_diger_tablolar($e);
kk_fis_tablolari($e);
stok_t_depo_gecis($e, true);
stok_t_sema_kur($e);
stok_t_eski_kart_semasi($e);
ok('eski stok şeması: stok_ek_hazir false', !stok_ek_hazir($e));
ok('kantar_ambalaj_listesi [] + ambalaj_hazir false (sessiz)', kantar_ambalaj_listesi($e, 'kasa') === [] && kantar_ambalaj_listesi($e, 'palet') === [] && !kantar_ambalaj_hazir($e));
$ga = kk_istek(['dosya' => 'kantar.php', 'db' => $ESKI_DB]);
ok('yönetici: "migrate.php › Stok — Ambalaj tipi" notu; kasa/palet listesi boş', $ga['hata'] === null && str_contains($ga['govde'], 'migrate.php#stok-ek') && kk_json($ga['govde'], 'kasaListData') === [] && kk_json($ga['govde'], 'paletListData') === [], (string)$ga['hata'] . ' ' . mb_substr($ga['govde'], -300));
$gan = kk_istek(['dosya' => 'kantar.php', 'db' => $ESKI_DB, 'admin' => false, 'perms' => ['kantar.read', 'kantar.create']]);
ok('yönetici değil: migrate bağlantısı yok, "yöneticiye bildirin"', $gan['hata'] === null && !str_contains($gan['govde'], 'migrate.php#stok-ek') && str_contains($gan['govde'], 'mk-ambalaj-uyari'));
$ra = kk_istek(['dosya' => 'kantar_create.php', 'db' => $ESKI_DB, 'post' => ['kp_rows' => [['tip' => 'kasa', 'cinsi' => 'Elle Kasa', 'sayisi' => '10', 'birim_dara_kg' => '1,8'], ['tip' => 'palet', 'cinsi' => 'Elle Palet', 'sayisi' => '1', 'birim_dara_kg' => '25']]] + $post, 'server' => ['REQUEST_METHOD' => 'POST'] + $JSON]);
$ja = json_decode((string)preg_replace('/^.*?(\{"ok".*)$/s', '$1', $ra['govde']), true);
$fa = !empty($ja['id']) ? $e->query('SELECT kasa_dara_total, palet_dara_total FROM kantar_fisleri WHERE id = ' . (int)$ja['id'])->fetch() : null;
ok('elle dara ile kayıt: 10 × 1,8 + 1 × 25 = 43', $fa && abs((float)$fa['kasa_dara_total'] + (float)$fa['palet_dara_total'] - 43.0) < 1e-6, (string)$ra['hata'] . ' ' . mb_substr($ra['govde'], -300));

echo "\n=== 8. Statik ===\n";
$kaynaklar = ['kantar.php', 'kantar_create.php', 'kantar_edit.php', '_kantar_form.php', 'config/kantar_kaynak.php'];
foreach ($kaynaklar as $fd) {
    $k = (string)file_get_contents($ROOT . '/' . $fd);
    ok("$fd: material_definitions / get_definitions_by_type / ensure_definition GEÇMEZ", !preg_match('/material_definitions|get_definitions_by_type|ensure_definition/', $k));
}
$form = (string)file_get_contents($ROOT . '/_kantar_form.php');
ok('_kantar_form.php: listeler TEK yardımcıdan (kantar_oneri_listeleri), kendi SQL\'i ile öneri okumaz; pencereyi BASMAZ', str_contains($form, 'kantar_oneri_listeleri(db())') && !preg_match('/SELECT DISTINCT|kf_son3_kolon|kf_son3_kp|hizli_kart_bilesen_html\(|(<\?=|echo)\s*kantar_hizli_bilesen/', $form));
foreach (['kantar.php', 'kantar_create.php', 'kantar_edit.php'] as $fd) {
    $k = (string)file_get_contents($ROOT . '/' . $fd);
    ok("$fd: config/kantar_kaynak.php'yi yükler", str_contains($k, "require_once __DIR__ . '/config/kantar_kaynak.php';"));
}
foreach (['kantar_create.php', 'kantar_edit.php'] as $fd) {
    $k = (string)file_get_contents($ROOT . '/' . $fd);
    ok("$fd: sayılar kantar_num ile okunur (genel num() noktalı ondalığı 10 kat büyütür)", str_contains($k, 'kantar_num(') && !preg_match('/(?<![\w])num\(/', $k));
    ok("$fd: kasa/palet listesi kantar_ambalaj_listesi + depo kantar_depo_hatasi", str_contains($k, "kantar_ambalaj_listesi(db(), 'kasa')") && str_contains($k, "kantar_ambalaj_listesi(db(), 'palet')") && str_contains($k, 'kantar_depo_hatasi('));
}
$kk = (string)file_get_contents($ROOT . '/config/kantar_kaynak.php');
ok('kantar_kaynak.php: yazma SQL\'i YOK (yalnız SELECT); depo yalnız depot_options', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+`?\w+`?\s+SET|DELETE\s+FROM|ALTER\s+TABLE|CREATE\s+TABLE)\b/i', $kk) && str_contains($kk, 'depot_options()'));
$js = (string)file_get_contents($ROOT . '/assets/kantar-combo.js');
ok('kantar-combo.js: "⚡ Hızlı ekle: " öğesi yalnız HizliKart.kullanilabilir(tur) iken; metin textContent', str_contains($js, "'⚡ Hızlı ekle: ' + it.ad") && str_contains($js, 'hk.kullanilabilir(opt.hizli.tur)') && str_contains($js, 'li.textContent') && !str_contains($js, 'innerHTML = it'));

siparis_test_bitir();
