<?php
// =========================================================
// scripts/cari_hks_smoke.php — v629 Cari Kayıt Kartları › "HKS Bildirim" sekmesi (config/cari_hks.php)
//   php scripts/cari_hks_smoke.php        → çıkış kodu 0 = hepsi geçti
// Kapsam: kimlik süzgeci (yurt dışı ortak VKN / tekrar rakam HARİÇ) · kesin eşleşme (sayı içinde geçen kimlik, künye no tuzakları) ·
//   yalnız başarılı künyelerden kg/künye/rüsum · eski kayıt · tablo yok → hazir=false · kapı (yönetici açık, ilgisiz rol kapalı,
//   yalnız yeni kutulu rol açık) · ?parca=hks 403/200 · ?sekme=hks yetkisizde ekstreye düşer · SALT OKUNUR (yazma SQL'i yok) ·
//   Roller kataloğu (since = 0, tohum/türetme yok) · XSS kaçışı · HTML denge.
// Sayfa istekleri ALT SÜREÇTE (scripts/_cari_istek.php) gerçek exit/header ile; DB geçici dosya SQLite + uydurma veri.
// =========================================================
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/cari_ui.php';
require_once $ROOT . '/config/cari_hks.php';

function uyari_yok(array $r): bool { return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error):/', $r['govde']) && $r['hata'] === null; }

$db = db();

// ── 1) Saf yardımcılar ──
ok('kimlik: VKN 10 hane + TCKN 11 hane, rakam dışı atılır', cari_hks_kimlikler(['vergi_no' => '123 456 7890', 'tckn' => '10000000146']) === ['1234567890', '10000000146']);
ok('kimlik: yurt dışı ortak VKN (2222222222) ve tekrar rakam (1111111111) HARİÇ', cari_hks_kimlikler(['vergi_no' => '2222222222', 'tckn' => '11111111111']) === [] && cari_hks_kimlikler(['vergi_no' => '1111111111']) === []);
ok('kimlik: kısa/uzun numara ve boş HARİÇ; aynı numara tekil', cari_hks_kimlikler(['vergi_no' => '12345', 'tckn' => '']) === [] && cari_hks_kimlikler(['vergi_no' => '12345678901', 'tckn' => '12345678901']) === ['12345678901']);
$K = ['1234567890'];
ok('eşleşme: kopya ikinciTc metin', cari_hks_eslesir(['ulke_ad' => 'X'], ['kopya' => ['ortak' => ['ikinciTc' => '1234567890']]], $K));
ok('eşleşme: kopya ikinciTc sayı', cari_hks_eslesir(['ulke_ad' => 'X'], ['kopya' => ['ortak' => ['ikinciTc' => 1234567890]]], $K));
ok('eşleşme: eski kayıt ulke_ad numarası (ek adresli)', cari_hks_eslesir(['ulke_ad' => 'Yurt içi → 1234567890 (ANTALYA/KEPEZ)'], [], $K));
ok('eşleşmez: kimlik daha uzun sayının içinde (91234567890 / 12345678901)', !cari_hks_eslesir(['ulke_ad' => 'Yurt içi → 91234567890'], ['kopya' => ['ortak' => ['ikinciTc' => '12345678901']]], $K));
ok('eşleşmez: künye no içinde geçen kimlik', !cari_hks_eslesir(['ulke_ad' => 'ALMANYA'], ['yeniKunyeler' => ['1234567890000000001']], $K));
$s = cari_hks_satir(['id' => 'g1', 'zaman' => '2026-11-18 16:40:00', 'firma_ad' => 'F', 'ulke_ad' => 'Yurt içi → 1234567890', 'bildirim_turu' => 'SEVK_ETME', 'hata_sayisi' => 1, 'toplam_kg' => 12000, 'adet' => 3],
    ['sonuclar' => [['yeniKunyeNo' => '201', 'hataKodu' => 0, 'miktar' => 5000, 'rusum' => 10], ['yeniKunyeNo' => '202', 'hataKodu' => 0, 'miktar' => 4000, 'rusum' => 5], ['yeniKunyeNo' => '0', 'hataKodu' => 108, 'mesaj' => 'm', 'miktar' => 3000, 'rusum' => 99]]], $K, 'ÖRNEK TARIM LTD.');
ok('satır: kg/künye/rüsum yalnız BAŞARILI sonuçlardan (9000 / 2 / 15), durum kısmi', $s['kg'] === 9000.0 && $s['adet'] === 2 && $s['rusum'] === 15.0 && $s['durum'] === 'kismi');
ok('satır: 3 künye satırı (hatalı no boş, ok=false), tür = Sevk etme', count($s['kunyeler']) === 3 && $s['kunyeler'][2]['no'] === '' && !$s['kunyeler'][2]['ok'] && $s['tur'] === 'sevk');
ok('satır: karşı taraf metninde numara → cari ünvanı', $s['karsi'] === 'Yurt içi → ÖRNEK TARIM LTD.');
$e = cari_hks_satir(['ulke_ad' => 'Satın Alım ← 1234567890', 'toplam_kg' => 4200, 'adet' => 1, 'rusum' => 0], ['yeniKunyeler' => ['301']], $K, 'X');
ok('eski kayıt (sonuç yok): kayıtlı kg + künye no, miktar bilinmiyor', $e['kg'] === 4200.0 && $e['adet'] === 1 && $e['kunyeler'][0]['no'] === '301' && $e['kunyeler'][0]['miktar'] === null && $e['tur'] === 'alim');
$b = cari_hks_satir(['ulke_ad' => 'Yurt içi → 1234567890', 'hata_sayisi' => 1, 'toplam_kg' => 500], ['sonuclar' => [['yeniKunyeNo' => '0', 'hataKodu' => 21, 'miktar' => 500, 'rusum' => 3]]], $K, 'X');
ok('tamamen başarısız: kg/künye/rüsum 0, durum basarisiz', $b['kg'] === 0.0 && $b['adet'] === 0 && $b['rusum'] === 0.0 && $b['durum'] === 'basarisiz');
ok('KG tam sayı, binlik nokta; null → —', cari_hks_kg(20500.4) === '20.500' && cari_hks_kg(null) === '—' && cari_hks_tl(1896.25) === '1.896,25');

// ── 2) Veri okuma ──
cari_t_sema_kur($db);
$O = cari_t_ornek_veri($db);
$id1 = $O['kart']['Örnek Tarım Ltd.'];
$kart1 = cari_kart_oku($db, $id1);
$yok = cari_hks_bildirimler($db, $kart1);
ok('tablo yok → hazir=false (sayfa çökmez)', $yok['hazir'] === false && $yok['satirlar'] === []);
$G = cari_t_hks_veri($db);
$B = cari_hks_bildirimler($db, $kart1);
ok('4 gönderim eşleşir, 2 tuzak dışarıda, yeni → eski', array_column($B['satirlar'], 'id') === [$G['a1'], $G['b1'], $G['a0'], $G['eski']], implode(',', array_column($B['satirlar'], 'id')));
ok('toplam: 4 bildirim · 35.200 kg · 6 künye · rüsum 1896,25', $B['toplam']['adet'] === 4 && (int)$B['toplam']['kg'] === 35200 && $B['toplam']['kunye'] === 6 && abs($B['toplam']['rusum'] - 1896.25) < 0.001);
ok('firmalar: A=3, B=1', $B['firmalar'] === ['ÖRNEK HKS FİRMA A' => 3, 'ÖRNEK HKS FİRMA B' => 1]);
ok('limit: 2 → ilk 2 + kesildi', ($L = cari_hks_bildirimler($db, $kart1, 2)) && count($L['satirlar']) === 2 && $L['kesildi'] === true);
$kimliksiz = cari_hks_bildirimler($db, array_merge(cari_kart_oku($db, $O['kart']['Deneme Ambalaj A.Ş.']), ['vergi_no' => null, 'tckn' => null]));   // v631: örnek kartlar artık VKN'li
ok('kimliksiz kart: kimlik=false, satır yok', $kimliksiz['kimlik'] === false && $kimliksiz['satirlar'] === []);
// XSS: firma/ürün adı kaçışlı
$db->prepare('INSERT INTO hks_gonderilenler (id, zaman, firma_id, firma_ad, plaka, belge_no, ulke_ad, urun_ad, adet, toplam_kg, fiyat, rusum, hata_sayisi, genel_hata, bildirim_turu, veri) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['g_xss', date('Y') . '-11-21 10:00:00', 'fX', '<img src=x onerror=alert(1)>', '"><b>', '', 'Yurt içi → 1234567890', '<script>x</script>', 1, 10, 0, 0, 0, '<i>h</i>', 'SATIS', json_encode(['yeniKunyeler' => ['999'], 'sonuclar' => [['yeniKunyeNo' => '999', 'hataKodu' => 0, 'miktar' => 10, 'rusum' => 0]]])]);
$html = cari_hks_panel_html($db, $kart1);
ok('XSS: firma/ürün/plaka/hata metni kaçışlı', !str_contains($html, '<img src=x') && !str_contains($html, '<script>x') && !str_contains($html, '"><b>') && str_contains($html, '&lt;img src=x'));
ok('panel: firma seçimi + başlık satırı + details/summary', str_contains($html, '<select data-hks-firma-sec>') && str_contains($html, 'class="cari-hks-bas"') && substr_count($html, '<details class="cari-hks-satir') === 5);
$db->exec("DELETE FROM hks_gonderilenler WHERE id = 'g_xss'");
// Süzgeç + canlı toplam: satırda ham değerler, süzgeç çubuğu, rüsum kartı işaretli
$hp = cari_hks_panel_html($db, $kart1);
$yil = date('Y');
ok('satır verisi: tarih (YYYY-AA-GG) · ürün · plaka anahtarı · kg · künye · rüsum', str_contains($hp, 'data-id="g_a1" data-tarih="' . $yil . '-11-20" data-urun="DOMATES" data-plaka="07ABC101" data-parti="P202677" data-kg="20500" data-kunye="2" data-rusum="1896.25"'));
ok('satıra taşındı: parti no · birim fiyat · rüsum özet satırında, açılan detayda YOK', (bool)preg_match('~data-id="g_a1".*?<summary.*?cari-hks-h--parti" title="Parti no">P-2026-77</span>.*?cari-hks-h--fiyat" title="Birim fiyat">18,50 <small>₺/kg</small></span>.*?cari-hks-h--rusum" title="Rüsum">1.896,25 <small>₺</small></span>.*?</summary>(.*?)</details>~s', $hp, $dm)
    && !str_contains($dm[1], 'Parti no') && !str_contains($dm[1], 'Birim fiyat') && !str_contains($dm[1], '<dt>Rüsum') && str_contains($dm[1], 'HKS firması'));
ok('başlık satırı 10 sütun (… Plaka · Parti no · Fiyat · Kg · Rüsum · Künye)', str_contains($hp, '<span>Plaka</span><span>Parti no</span><span title="Birim fiyat (₺/kg)">Fiyat</span><span>Kg</span><span title="Rüsum (₺)">Rüsum</span><span>Künye</span></div>'));
ok('hatalı/kısmi satırda toplam yalnız başarılı künyelerden (B: 9000 kg · 2 künye)', str_contains($hp, 'data-id="g_b1" data-tarih="' . $yil . '-11-18" data-urun="BİBER" data-plaka="07DEF202" data-parti="" data-kg="9000" data-kunye="2"'));
ok('süzgeç çubuğu: başlangıç + bitiş tarihi (veri aralığıyla sınırlı) + firma + ürün + plaka + parti no + Temizle', str_contains($hp, 'class="cari-hks-suzgec"') && str_contains($hp, '<input type="date" data-hks-bas min="' . $yil . '-09-12" max="' . $yil . '-11-20">')
    && str_contains($hp, '<input type="date" data-hks-bit') && str_contains($hp, '<select data-hks-urun>') && str_contains($hp, 'data-hks-plaka data-buyuk-harf="ascii"') && str_contains($hp, 'data-hks-parti data-buyuk-harf="ascii"')
    && str_contains($hp, '<select data-hks-firma-sec><option value="">Tüm firmalar</option><option value="ÖRNEK HKS FİRMA A">ÖRNEK HKS FİRMA A (3)</option>') && str_contains($hp, 'data-hks-temizle hidden'));
$u0 = (int)strpos($hp, '<select data-hks-urun>');
ok('ürün listesi: Tüm ürünler + 4 ürün (adetli, alfabetik)', substr_count(substr($hp, $u0, (int)strpos($hp, '</select>', $u0) - $u0), '<option') === 5
    && str_contains($hp, '<option value="BİBER">BİBER (1)</option>') && strpos($hp, 'value="BİBER"') < strpos($hp, 'value="DOMATES"'));
ok('rüsum kartı da canlı (data-hks-rusum) + süzgeç bilgisi yeri', str_contains($hp, '<strong data-hks-rusum>1.896,25</strong>') && str_contains($hp, 'data-hks-suz-bilgi hidden'));
ok('arama anahtarı (plaka/parti): boşluk/tire yok, Türkçe harf ASCII', cari_hks_ara_anahtar('07 abc-12') === '07ABC12' && cari_hks_ara_anahtar('34 İŞÇ 9') === '34ISC9' && cari_hks_ara_anahtar('P-2026-77') === 'P202677' && cari_hks_ara_anahtar('') === '');
// Yalnız kopyadan eşleşen kayıt (karşı taraf metninde numara YOK — kayıtsız kişi adıyla): kimlik listesi METİN olmalı (int anahtar tuzağı)
$db->prepare('INSERT INTO hks_gonderilenler (id, zaman, firma_id, firma_ad, plaka, belge_no, ulke_ad, urun_ad, adet, toplam_kg, fiyat, rusum, hata_sayisi, genel_hata, bildirim_turu, veri) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['g_kopya', date('Y') . '-11-22 10:00:00', 'fA', 'ÖRNEK HKS FİRMA A', '07 AB 1', '', 'Satın Alım ← ÖRNEK KİŞİ (ANTALYA/KEPEZ)', 'DOMATES', 1, 700, 0, 0, 0, '', 'SATIN_ALIM',
        json_encode(['yeniKunyeler' => ['777'], 'sonuclar' => [['yeniKunyeNo' => '777', 'hataKodu' => 0, 'miktar' => 700, 'rusum' => 0]], 'kopya' => ['surum' => 1, 'ortak' => ['ikinciTc' => '1234567890']]])]);
$B2 = cari_hks_bildirimler($db, $kart1);
ok('yalnız kopyadaki ikinciTc ile eşleşen kayıt da gelir (numara metinde yok)', ($B2['satirlar'][0]['id'] ?? '') === 'g_kopya' && count($B2['satirlar']) === 5);
$db->exec("DELETE FROM hks_gonderilenler WHERE id = 'g_kopya'");
ok('panel: yer tutucu kipi veri OKUMAZ (yalnız data-cr-hks-yukle)', str_contains($ph = cari_hks_panel_html($db, $kart1, true, false), 'data-cr-hks-yukle="cari_kartlari.php?id=' . $id1 . '&amp;parca=hks"') && !str_contains($ph, 'cari-hks-satir') && str_contains($ph, ' hidden'));

// ── 3) Sayfa + kapı (gerçek cari_kartlari.php alt süreçte) ──
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1]]);
ok('yönetici: sekme var, panel yer tutucu (tembel)', uyari_yok($r) && str_contains($r['govde'], 'id="crSekmeHks" aria-selected="false"') && str_contains($r['govde'], 'data-cr-hks-yukle=') && !str_contains($r['govde'], 'class="cari-hks-satir'));
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1, 'sekme' => 'hks']]);
ok('yönetici ?sekme=hks: HKS seçili, panel DOLU, Ekstre gizli', uyari_yok($r) && str_contains($r['govde'], 'id="crSekmeHks" aria-selected="true"') && substr_count($r['govde'], '<details class="cari-hks-satir') === 4 && str_contains($r['govde'], 'id="crPanelEkstre" hidden'));
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1, 'parca' => 'hks'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch']]);
ok('yönetici ?parca=hks: yalnız panel (kabuk yok), 200', $r['kod'] === 200 && uyari_yok($r) && str_starts_with(trim($r['govde']), '<div class="cari-panel cari-hks" id="crPanelHks"') && !str_contains($r['govde'], 'class="sidebar'));
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => 999, 'parca' => 'hks'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch']]);
ok('olmayan kart ?parca=hks → 404', $r['kod'] === 404);
$ilgisiz = ['admin' => false, 'perms' => ['muhasebe.cari_kartlari.read', 'hks.read', 'hks.create', 'reports.export']];
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1, 'sekme' => 'hks']] + $ilgisiz);
ok('ilgisiz izinli rol (Cari + Hal Bildirimi açık): sekme YOK, sekme=hks Genel Bilgiler\'e düşer', $r['kod'] === 200 && !str_contains($r['govde'], 'crSekmeHks') && !str_contains($r['govde'], 'crPanelHks') && str_contains($r['govde'], 'data-ck-tab="genel" aria-selected="true"'));
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1, 'parca' => 'hks'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch']] + $ilgisiz);
ok('ilgisiz izinli rol ?parca=hks → 403, veri yok', $r['kod'] === 403 && !str_contains($r['govde'], 'cari-hks-satir'));
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1, 'sekme' => 'hks'], 'admin' => false, 'perms' => ['muhasebe.cari_kartlari.read', 'ui.cari.hks_bildirim']]);
ok('yalnız yeni kutulu rol (ui.cari.hks_bildirim): sekme açık ve dolu', $r['kod'] === 200 && str_contains($r['govde'], 'id="crSekmeHks" aria-selected="true"') && substr_count($r['govde'], '<details class="cari-hks-satir') === 4);
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1, 'parca' => 'detay'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch']]);
ok('?parca=detay da sekmeyi taşır (yer tutucu)', str_contains($r['govde'], 'id="crSekmeHks"') && str_contains($r['govde'], 'data-cr-hks-yukle='));
// HTML dengesi (ilk details açık-kapalı)
$r = cari_t_istek(['dosya' => 'cari_kartlari.php', 'get' => ['id' => $id1, 'parca' => 'hks'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch']]);
$h = preg_replace('#<!--.*?-->#s', '', $r['govde']);
$denge = true; foreach (['div', 'details', 'summary', 'table', 'tr', 'dl', 'span', 'p'] as $t) if (preg_match_all('#<' . $t . '[\s>]#', $h) !== substr_count($h, '</' . $t . '>')) { $denge = false; echo "  denge: $t\n"; }
ok('panel HTML etiket dengesi', $denge);

// ── 4) Statik: salt okunur, kapı tek, katalog ──
$kaynak = (string)file_get_contents($ROOT . '/config/cari_hks.php');
$kod = preg_replace('#//[^\n]*|/\*.*?\*/#s', '', $kaynak);
ok('cari_hks.php yazma SQL’i/HKS çağrısı içermez (INSERT/UPDATE/DELETE/REPLACE/ALTER/CREATE, hks_bildirim_kaydet, SoapClient)', !preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP)\b/', $kod) && !str_contains($kod, 'hks_bildirim_kaydet') && !str_contains($kod, 'SoapClient') && !str_contains($kod, 'audit_log_event'));
ok('kapı TEK fonksiyon: cari_hks_can() = icerik_can(\'cari.hks_bildirim\')', str_contains($kod, "icerik_can('cari.hks_bildirim')") && substr_count($kod, 'icerik_can(') === 1);
$sayfa = (string)file_get_contents($ROOT . '/cari_kartlari.php');
ok('cari_kartlari: ?parca=hks cari_hks_can() ile kapılı, GET-only kalır', str_contains($sayfa, "if (\$parca === 'hks') {\n        if (!cari_hks_can())") && !str_contains($sayfa, '$_POST'));
$ui = (string)file_get_contents($ROOT . '/config/cari_ui.php');
ok('cari_ui: sekme ve panel aynı kapıdan (cari_hks_can)', str_contains($ui, "\$hksVar = function_exists('cari_hks_can') && cari_hks_can();") && str_contains($ui, '$hksVar ? cari_hks_panel_html('));
$oge = role_content_flat()['ui.cari.hks_bildirim'] ?? null;
ok('Roller: ui.cari.hks_bildirim katalogda, Cari İşlemler satırında, since = 0', is_array($oge) && $oge['sayfa'] === 'muhasebe_cari' && (int)$oge['since'] === 0 && $oge['gerek'] === ['muhasebe.cari_kartlari.read']);
ok('Roller: eski/yeni hiçbir rol genişletmesi anahtarı kendiliğinden VERMEZ', !in_array('ui.cari.hks_bildirim', role_content_expand(['muhasebe.cari_kartlari.read']), true)
    && !in_array('ui.cari.hks_bildirim', role_matrix_expand_permissions(['muhasebe.cari_kartlari.read', 'hks.read', 'records.write']), true));
$seed = (string)file_get_contents($ROOT . '/config/helpers.php') . (string)file_get_contents($ROOT . '/config/db.php') . (string)file_get_contents($ROOT . '/config/auth.php');
ok('Roller: tohum/legacy listelerinde anahtar YOK', !str_contains($seed, 'ui.cari.hks_bildirim') && !str_contains($seed, 'cari.hks_bildirim'));
ok('Roller kataloğu etiketi (permission_catalog) var', isset(role_matrix_catalog_additions()['ui.cari.hks_bildirim']));
$js = (string)file_get_contents($ROOT . '/assets/cari.js');
ok('cari.js: tembel yükleme + sekme=hks + firma süzgeci', str_contains($js, 'function hksYukle()') && str_contains($js, "u.searchParams.set(SOZLESME.p.sekme, 'hks')") && str_contains($js, 'data-hks-firma-sec'));
ok('cari.css: HKS bölümü + kapsayıcı sorgusu', str_contains((string)file_get_contents($ROOT . '/assets/cari.css'), '@container (min-width: 680px)'));

siparis_test_bitir();
