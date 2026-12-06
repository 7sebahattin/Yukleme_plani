<?php
// =========================================================
// scripts/siparis_faturalar_smoke.php — v635 Invoice › Faturalar (bir sevkiyat, birden çok e-fatura)
//   php scripts/siparis_faturalar_smoke.php   → çıkış kodu 0 = tüm testler geçti
// Bellek içi SQLite + SENTETİK veri. Kapsam: satır doğrulama + hesap, liste temizleme (yinelenen no, parti kapısı, sil, boş satır),
// kaydet (hks_kv + olay + audit; boş liste = kayıt silinir), toplu okuma, Cari Döküm özeti (toplam, ağırlıklı fiyat, karşılaştırma
// liste toplamını kullanır), fatura numaraları, ödeme avizosu eşlemesi (her numara kendi sevkiyatına, tk = o faturanın neti).
// =========================================================
require_once __DIR__ . '/_siparis_mail_test_lib.php';     // stub'lar + siparis_* + siparis_cari + siparis_odeme_aviz
require_once $ROOT . '/config/siparis_invoice.php';

$db = db();
siparis_test_diger_tablolar($db);
siparis_test_sema_kur($db);
$db->exec('CREATE TABLE hks_kv (anahtar VARCHAR(60) PRIMARY KEY, deger MEDIUMTEXT)');
$PERMS = ['siparis.read', 'siparis.write']; $IS_ADMIN = true; $UID = 1;

function fl_sev(PDO $db, string $ref): int
{
    $db->prepare("INSERT INTO siparis_sevkiyatlar (tedarikci_no, order_ref, durum, depo, var_po) VALUES ('', ?, 'mail_gonderildi', 'DEPO1', 1)")->execute([$ref]);
    return (int)$db->lastInsertId();
}

echo "=== 1. Statik ===\n";
$k = (string)file_get_contents($ROOT . '/config/siparis_invoice.php');
ok("olay türü 'invoice_faturalar' tanımlı + etiketi var", in_array('invoice_faturalar', SIPARIS_OLAY_TURLERI, true) && isset(sipui_olay_etiketleri()['invoice_faturalar']));
ok('kv anahtarı siparis_faturalar_ (≤ 60 karakter, şema YOK)', SIPARIS_INV_LISTE_KV_ON === 'siparis_faturalar_' && !preg_match('/\b(CREATE|ALTER)\s+TABLE\b/i', $k));
ok('fatura no tr_buyuk_ascii ile (ham strtoupper yok)', str_contains($k, 'tr_buyuk_ascii(siparis_inv_metin($s[\'no\']'));
$sayfa = (string)file_get_contents($ROOT . '/siparis_invoice.php');
ok("sayfa: 'faturalar' dalı kapılardan SONRA (CSRF + write + invoice_olustur + OGL edit)", ($p = strpos($sayfa, "\$islem === 'faturalar'")) !== false
    && strpos($sayfa, 'csrf_check(') < $p && strpos($sayfa, "require_siparis('write')") < $p && strpos($sayfa, "icerik_kapi('siparis.invoice_olustur')") < $p);
ok('sayfa: liste formu POST ile AYNI içerik kapısıyla çizilir ($yazL)', str_contains($sayfa, '$yazL = $yaz && icerik_can(\'siparis.invoice_olustur\')') && str_contains($sayfa, '<?php if ($yazL): ?><form method="post"'));
ok('sayfa: fatura no kutusu data-buyuk-harf="ascii", inline onclick yok', str_contains($sayfa, 'name="f[<?= $i ?>][<?= $k ?>]"') && str_contains($sayfa, "'no' => ['text', 'IHR…', ' maxlength=\"40\" autocomplete=\"off\" data-buyuk-harf=\"ascii\"']") && !preg_match('/\sonclick=/i', $sayfa));

echo "\n=== 2. Satır doğrulama + hesap ===\n";
$sat = fn(array $p): array => $p + ['no' => 'ihr2026000009101', 'tarih' => '05.10.2026', 'parti' => '', 'net_kg' => '9100', 'fiyat' => '1,37', 'iskonto' => '4', 'efatura_toplam' => ''];
$t = siparis_inv_liste_satir_temizle($sat([]));
ok('geçerli satır: no BÜYÜK, tarih ISO, net_kg int, fiyat kanonik', $t['ok'] && $t['veri']['no'] === 'IHR2026000009101' && $t['veri']['tarih'] === '2026-10-05' && $t['veri']['net_kg'] === 9100 && $t['veri']['fiyat'] === '1.37', json_encode($t));
$h = siparis_inv_liste_hesap($t['veri']);
ok('hesap: 9.100 kg × 1,37 = 12.467,00; %4 = 498,68; net 11.968,32', $h['net_gram'] === 9100000 && $h['fiyat_1e4'] === 13700 && $h['brut_kurus'] === 1246700 && $h['iskonto_kurus'] === 49868 && $h['net_kurus'] === 1196832, json_encode($h));
ok('hesap = siparis_inv_hesapla (TEK formül)', $h['net_kurus'] === siparis_inv_hesapla(['fiyat' => '1.37', 'iskonto' => 4.0], ['net_kg' => 9100])['toplam_kurus']);
ok('net kg ZORUNLU', !siparis_inv_liste_satir_temizle($sat(['net_kg' => '']))['ok'] && isset(siparis_inv_liste_satir_temizle($sat(['net_kg' => '']))['hata']['net_kg']));
ok('net kg ondalıklı → hata', isset(siparis_inv_liste_satir_temizle($sat(['net_kg' => '9100,5']))['hata']['net_kg']));
ok('tarih bozuk → hata', isset(siparis_inv_liste_satir_temizle($sat(['tarih' => '31.02.2026']))['hata']['tarih']));
ok('fiyat yok → hata', isset(siparis_inv_liste_satir_temizle($sat(['fiyat' => '']))['hata']['fiyat']));
ok('dizi değerli alan istisna atmaz', !siparis_inv_liste_satir_temizle($sat(['no' => ['x']]))['ok']);

echo "\n=== 3. Liste temizleme ===\n";
$r = siparis_inv_liste_temizle([$sat(['parti' => 'P-1']), $sat(['no' => 'IHR2026000009102', 'net_kg' => '8900', 'parti' => 'P-2']), ['no' => '', 'tarih' => '', 'net_kg' => '', 'fiyat' => '', 'iskonto' => ''],
    $sat(['no' => 'IHR2026000009103', 'sil' => '1'])], ['P-1', 'P-2']);
ok('2 geçerli satır; boş yuva ve sil işaretli atlanır', $r['ok'] && count($r['satirlar']) === 2 && $r['satirlar'][1]['no'] === 'IHR2026000009102' && $r['satirlar'][1]['parti'] === 'P-2', json_encode($r['hata']));
$r = siparis_inv_liste_temizle([$sat([]), $sat(['no' => 'IHR2026000009101'])], null);
ok('aynı fatura no iki kez → 2. satırda hata', !$r['ok'] && isset($r['hata'][1]['no']) && !isset($r['hata'][0]));
$r = siparis_inv_liste_temizle([$sat(['parti' => 'BASKA'])], ['P-1']);
ok('bağlı beyanda olmayan parti → hata', !$r['ok'] && isset($r['hata'][0]['parti']));
ok('parti kontrolü null → serbest (kayıtlı değer korunur)', siparis_inv_liste_temizle([$sat(['parti' => 'BASKA'])], null)['ok']);
$cok = []; for ($i = 0; $i < SIPARIS_INV_LISTE_MAX + 1; $i++) $cok[] = $sat(['no' => 'IHR20260000092' . str_pad((string)$i, 2, '0', STR_PAD_LEFT)]);
ok('en çok ' . SIPARIS_INV_LISTE_MAX . ' fatura', !siparis_inv_liste_temizle($cok, null)['ok'] && siparis_inv_liste_temizle($cok, null)['genel'] !== []);
ok('hiç satır yok → ok + boş liste (kaldırma)', siparis_inv_liste_temizle([], null) === ['ok' => true, 'satirlar' => [], 'hata' => [], 'genel' => []]);

echo "\n=== 4. Kaydet / oku / sil ===\n";
$S1 = fl_sev($db, 'TC910001.10');
$liste = siparis_inv_liste_temizle([$sat(['parti' => 'P-1']), $sat(['no' => 'IHR2026000009102', 'net_kg' => '8900', 'fiyat' => '1,40', 'parti' => 'P-2'])], null)['satirlar'];
ok('kaydet → true', siparis_inv_liste_kaydet($db, $S1, $liste, 1));
$kv = json_decode((string)$db->query("SELECT deger FROM hks_kv WHERE anahtar = 'siparis_faturalar_$S1'")->fetchColumn(), true);
ok('hks_kv: 2 satır + guncelleyen', is_array($kv) && count($kv['satirlar']) === 2 && (int)$kv['guncelleyen'] === 1);
$o = siparis_inv_liste_oku($db, $S1);
ok('oku: 2 fatura, hesaplı (net_kurus)', count($o) === 2 && $o[0]['net_kurus'] === 1196832 && $o[1]['net_kurus'] === siparis_inv_hesapla(['fiyat' => '1.40', 'iskonto' => 4.0], ['net_kg' => 8900])['toplam_kurus']);
$ol = $db->query("SELECT * FROM siparis_olaylar WHERE sevkiyat_id = $S1 AND tur = 'invoice_faturalar'")->fetchAll(PDO::FETCH_ASSOC);
ok('olay: invoice_faturalar, yeni = iki numara', count($ol) === 1 && $ol[0]['yeni'] === 'IHR2026000009101, IHR2026000009102' && str_contains((string)$ol[0]['aciklama'], '2 fatura'));
$au = array_values(array_filter(siparis_test_audit($db), static fn(array $a): bool => $a['action'] === 'siparis_invoice_faturalar'));
$aj = json_decode((string)($au[0]['new_values'] ?? ''), true);
ok('audit: adet 2 + numaralar + toplam kuruş', count($au) === 1 && (int)$aj['adet'] === 2 && $aj['fatura_nolar'] === ['IHR2026000009101', 'IHR2026000009102'] && (int)$aj['toplam_kurus'] === $o[0]['net_kurus'] + $o[1]['net_kurus']);
$S2 = fl_sev($db, 'TC910002.10');
ok('toplu: yalnız listesi olan sevkiyat', array_keys(siparis_inv_liste_toplu($db, [$S1, $S2, 0, -3])) === [$S1]);
$db->prepare('REPLACE INTO hks_kv (anahtar, deger) VALUES (?, ?)')->execute(['siparis_faturalar_' . $S2, '{bozuk']);
ok('bozuk kv → boş (istisna yok)', siparis_inv_liste_oku($db, $S2) === [] && !isset(siparis_inv_liste_toplu($db, [$S2])[$S2]));
ok('boş liste kaydı → kv SİLİNİR', siparis_inv_liste_kaydet($db, $S2, [], 1) && (int)$db->query("SELECT COUNT(*) FROM hks_kv WHERE anahtar = 'siparis_faturalar_$S2'")->fetchColumn() === 0);

echo "\n=== 5. Cari Döküm özeti ===\n";
$oz = siparis_cari_fatura_liste_ozet($o);
$br = $o[0]['brut_kurus'] + $o[1]['brut_kurus'];
ok('Σ kg / Σ brüt / Σ net', $oz !== null && $oz['net_gram'] === 18000000 && $oz['brut_kurus'] === $br && $oz['toplam_kurus'] === $o[0]['net_kurus'] + $o[1]['net_kurus'] && $oz['kaynak'] === 'liste');
ok('fiyat = kg ağırlıklı ortalama (1,37 × 9.100 + 1,40 × 8.900) / 18.000 ≈ 1,3848', $oz['fiyat'] === intdiv($br * 100000 + 9000000, 18000000), (string)$oz['fiyat']);
ok('iskonto = %4 (tutar ağırlıklı)', abs($oz['iskonto'] - 4.0) < 0.011, (string)$oz['iskonto']);
ok('faturalar ayrı ayrı (no + parti)', count($oz['faturalar']) === 2 && $oz['faturalar'][1]['no'] === 'IHR2026000009102' && $oz['faturalar'][1]['parti'] === 'P-2' && $oz['faturalar'][0]['net_gram'] === 9100000);
ok('boş / kg\'sız liste → null', siparis_cari_fatura_liste_ozet([]) === null && siparis_cari_fatura_liste_ozet([['net_gram' => 0, 'fiyat_1e4' => 1]]) === null);
ok('fatura_nolar: liste → hepsi; tek invoice → ana no; yok → []', siparis_cari_fatura_nolar($oz) === ['IHR2026000009101', 'IHR2026000009102']
    && siparis_cari_fatura_nolar(['no' => 'IHR2026000009999']) === ['IHR2026000009999'] && siparis_cari_fatura_nolar(null) === [] && siparis_cari_fatura_nolar(['no' => '']) === []);
$ff = siparis_cari_fatura_fiyatlari($db, [$S1, $S2]);
ok('fatura_fiyatlari: liste, PDF üretilmemiş olsa da sevkiyata yazılır', isset($ff[$S1]) && $ff[$S1]['kaynak'] === 'liste' && !isset($ff[$S2]));

echo "\n=== 6. Ödeme avizosu eşlemesi ===\n";
$S3 = fl_sev($db, 'TC910003.10');
$db->prepare("INSERT INTO siparis_belgeler (id, tur, kaynak, durum, sha256, disk_adi, orijinal_ad, mime, parse_json) VALUES (901, 'invoice', 'uretim', 'islendi', ?, 'd901.pdf', 'INV.pdf', 'application/pdf', ?)")
    ->execute([str_repeat('9', 64), json_encode(['invoice_no' => 'IHR2026000009301', 'toplam_kurus' => 500000])]);
$db->prepare('INSERT INTO siparis_belge_bag (belge_id, sevkiyat_id, gecerli) VALUES (901, ?, 1)')->execute([$S3]);
$db->prepare('REPLACE INTO hks_kv (anahtar, deger) VALUES (?, ?)')->execute(['siparis_invoice_' . $S3, json_encode(['no' => 'IHR2026000009301', 'tarih' => '2026-10-02', 'fiyat' => '1.37', 'iskonto' => '0', 'uretildi_at' => '2026-10-03 10:00:00', 'belge_id' => 901])]);
$e = siparis_odeme_aviz_eslesmeler($db, ['IHR2026000009101', 'IHR2026000009102', 'IHR2026000009301', 'IHR2026000009999']);
ok('liste numaraları kendi sevkiyatına (tk = o faturanın neti)', ($e['IHR2026000009101']['durum'] ?? '') === 'eslesti' && $e['IHR2026000009101']['v'][0]['id'] === $S1 && $e['IHR2026000009101']['v'][0]['tk'] === $o[0]['net_kurus']
    && $e['IHR2026000009102']['v'][0]['id'] === $S1 && $e['IHR2026000009102']['v'][0]['tk'] === $o[1]['net_kurus'], json_encode($e));
ok('listesiz sevkiyat: ana invoice eskisi gibi (tk = belge toplamı)', ($e['IHR2026000009301']['v'][0]['id'] ?? 0) === $S3 && $e['IHR2026000009301']['v'][0]['tk'] === 500000);
ok('bilinmeyen numara eşleşmez', !isset($e['IHR2026000009999']));
// S3'e liste: ana no listede de var → tek kayıt, tutar listeden
siparis_inv_liste_kaydet($db, $S3, siparis_inv_liste_temizle([$sat(['no' => 'IHR2026000009301', 'net_kg' => '1000', 'iskonto' => '0']), $sat(['no' => 'IHR2026000009302', 'net_kg' => '2000', 'iskonto' => '0'])], null)['satirlar'], 1);
$e = siparis_odeme_aviz_eslesmeler($db, ['IHR2026000009301', 'IHR2026000009302']);
ok('ana no listede de varsa çift sayılmaz (eslesti, tk listeden 1.370,00)', ($e['IHR2026000009301']['durum'] ?? '') === 'eslesti' && count($e['IHR2026000009301']['v']) === 1 && $e['IHR2026000009301']['v'][0]['tk'] === 137000);
ok('ikinci fatura da aynı sevkiyata', ($e['IHR2026000009302']['v'][0]['id'] ?? 0) === $S3 && $e['IHR2026000009302']['v'][0]['tk'] === 274000);
$S4 = fl_sev($db, 'TC910004.10');
siparis_inv_liste_kaydet($db, $S4, siparis_inv_liste_temizle([$sat(['no' => 'IHR2026000009302', 'net_kg' => '10'])], null)['satirlar'], 1);
ok('aynı numara iki sevkiyatın listesinde → belirsiz (v570 kuralı)', (siparis_odeme_aviz_eslesmeler($db, ['IHR2026000009302'])['IHR2026000009302']['durum'] ?? '') === 'belirsiz');
$db->exec("UPDATE siparis_sevkiyatlar SET deleted_at = '2026-10-10 10:00:00' WHERE id = $S4");
ok('silinmiş sevkiyatın listesi eşleşmez', (siparis_odeme_aviz_eslesmeler($db, ['IHR2026000009302'])['IHR2026000009302']['durum'] ?? '') === 'eslesti');

echo "\n=== 7. Cari Döküm karşılaştırması liste toplamını kullanır ===\n";
$fat = $ff[$S1];
ok('liste özeti cari girdisinde brut_kurus + faturalar taşır', $fat['brut_kurus'] === $br && count($fat['faturalar']) === 2);

siparis_test_bitir();
