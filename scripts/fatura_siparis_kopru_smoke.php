<?php
// =========================================================
// scripts/fatura_siparis_kopru_smoke.php — OGL / Frugro Invoice → İhracat Faturası köprüsü davranış testleri (v615)
//   php scripts/fatura_siparis_kopru_smoke.php     → çıkış kodu 0 = hepsi geçti
// Geçici dosya SQLite + stub auth; canlı DB'ye HİÇ dokunmaz.
// Kapsam:
//   1. fatura_siparis_kopru_urun_eslestir(): tam İngilizce eşleşme, token kapsama, özgüllük (Hicaz > genel), tip önceliği, Türkçe yedek.
//   2. OGL Invoice → ön doldurma → fatura_kaydet(): kuruşu kuruşuna (%4 iskonto), gerçek IHR no (seri_id NULL),
//      cari borç dekontu, stok düşümü (eksiye_izin=1), otomatik GTİP + İngilizce ad ile kart çözme.
//   3. Mükerrer aktarım engeli → fatura_iptal() → bağ boşalır → yeniden aktarım başarılı.
//   4. Frugro Invoice (GBP) → birim güvenliği (kg kartında kartsız + uyarı, koli kartında otomatik bağ) → fatura_kaydet():
//      kuruşu kuruşuna GBP toplam, cari borç GBP, stok düşümü, köprü bağı.
//   5. Gerçek sayfa render'ı (satis_faturalari.php?yeni=1&kaynak_ogl=): başlık açık, kopru_* gizli alanlar, mevcut uyarısı.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/_fatura_test_lib.php';
require_once $ROOT . '/config/siparis_core.php';
require_once $ROOT . '/config/siparis_invoice.php';
require_once $ROOT . '/config/frugro_core.php';
require_once $ROOT . '/config/frugro_invoice.php';
require_once $ROOT . '/config/doviz_core.php';

$db = db();
$IS_ADMIN = true;
$UID = 1;

// Şemalar: Stok + Cari + Fatura + Döviz + Sipariş (OGL) + Frugro + hks_kv
fatura_t_sema_kur($db);
$GLOBALS['_doviz_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void {
    [$c, $ix] = siparis_ddl_sqlite($ddl);
    $p->exec($c);
    foreach ($ix as $x) $p->exec($x);
};
doviz_migrate($db);
foreach (siparis_tablolar() as $ddl) {
    [$c, $ix] = siparis_ddl_sqlite($ddl);
    $db->exec($c);
    foreach ($ix as $x) $db->exec($x);
}
foreach (frg_tablolar() as $ddl) {
    [$c, $ix] = siparis_ddl_sqlite($ddl);
    $db->exec($c);
    foreach ($ix as $x) $db->exec($x);
}
$db->exec('CREATE TABLE IF NOT EXISTS hks_kv (anahtar TEXT PRIMARY KEY, deger TEXT)');

// Kurlar: EUR ve GBP (doviz_alis)
$db->prepare('INSERT INTO doviz_kurlar (tarih, kod, birim, doviz_alis, doviz_satis, kaynak, created_at) VALUES (?, ?, 1, ?, ?, ?, ?)')
    ->execute(['2026-10-05', 'EUR', '38.450000', '38.520000', 'tcmb', date('Y-m-d H:i:s')]);
$db->prepare('INSERT INTO doviz_kurlar (tarih, kod, birim, doviz_alis, doviz_satis, kaynak, created_at) VALUES (?, ?, 1, ?, ?, ?, ?)')
    ->execute(['2026-10-10', 'GBP', '44.125000', '44.200000', 'tcmb', date('Y-m-d H:i:s')]);

echo "=== 1. fatura_siparis_kopru_urun_eslestir() ===\n";
$ornekKartlar = [
    ['id' => 1, 'kod' => 'STK-1', 'ad' => 'Nar (Genel)',     'ingilizce_ad' => 'Pomegranate',       'tip' => 'urun',    'birim' => 'kg',   'gtip' => '081090750000'],
    ['id' => 2, 'kod' => 'STK-2', 'ad' => 'Nar (Hicaz)',     'ingilizce_ad' => 'Pomegranate Hicaz', 'tip' => 'urun',    'birim' => 'kg',   'gtip' => '081090750011'],
    ['id' => 3, 'kod' => 'STK-3', 'ad' => 'Nar Kartonu',     'ingilizce_ad' => 'Pomegranate',       'tip' => 'malzeme', 'birim' => 'adet', 'gtip' => ''],
    ['id' => 4, 'kod' => 'STK-4', 'ad' => 'Domates Salkım',  'ingilizce_ad' => 'Tomato Vine',       'tip' => 'urun',    'birim' => 'kg',   'gtip' => '070200000000'],
    ['id' => 5, 'kod' => 'STK-5', 'ad' => 'Üzüm Sultaniye',  'ingilizce_ad' => '',                  'tip' => 'urun',    'birim' => 'kg',   'gtip' => '080610100000'],
];
$m1 = fatura_siparis_kopru_urun_eslestir($ornekKartlar, ['Pomegranate']);
ok('tam İngilizce eşleşme: tip=urun (id=1) malzeme (id=3) önüne geçer', ($m1['id'] ?? 0) === 1, json_encode($m1));
$m2 = fatura_siparis_kopru_urun_eslestir($ornekKartlar, ['Pomegranate 10 PC LOSE (TR) - HICAZ - 3,5 KG']);
ok('token kapsama + özgüllük: "Pomegranate Hicaz" (id=2), "Pomegranate" (id=1) kartını geçer', ($m2['id'] ?? 0) === 2, json_encode($m2));
$m3 = fatura_siparis_kopru_urun_eslestir($ornekKartlar, ['FRESH POMEGRANATE 10 PC.', 'Pomegranate', 'Hicaz']);
ok('çoklu metin birleştirme: urun + cesit ayrı dizge iken "Pomegranate Hicaz" bulunur', ($m3['id'] ?? 0) === 2, json_encode($m3));
$m4 = fatura_siparis_kopru_urun_eslestir($ornekKartlar, ['Fresh Uzum Sultaniye 5 KG']);
ok('Türkçe yedek eşleşme (TR harf katlamalı): "Üzüm Sultaniye" (id=5) eşleşir', ($m4['id'] ?? 0) === 5, json_encode($m4));
$m5 = fatura_siparis_kopru_urun_eslestir($ornekKartlar, ['Bilinmeyen Egzotik Meyve']);
ok('eşleşmeyen ürün → null', $m5 === null);

echo "\n=== 2. OGL Invoice → Ön Doldurma → fatura_kaydet() ===\n";
$kGenel = (int)stok_kart_kaydet($db, ['ad' => 'Nar (Genel)', 'ingilizce_ad' => 'Pomegranate', 'gtip' => '081090750000', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1', 'aktif' => '1'], 1)['id'];
$kHicaz = (int)stok_kart_kaydet($db, ['ad' => 'Nar (Hicaz)', 'ingilizce_ad' => 'Pomegranate Hicaz', 'gtip' => '081090750011', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1', 'aktif' => '1'], 1)['id'];
$oglCari = (int)cari_kart_kaydet($db, ['unvan' => 'OGL Food Trade GmbH', 'tip' => 'musteri', 'para_birimi' => 'EUR', 'aktif' => '1'], 1)['id'];
ok('stok kartları (ingilizce_ad + gtip) + OGL cari oluşturuldu', $kGenel > 0 && $kHicaz > 0 && $oglCari > 0);

// Cari bağını hks_kv'ye yaz
siparis_inv_kv_yaz($db, SIPARIS_CARI_BAG_KV, ['cari_id' => $oglCari]);
siparis_inv_kv_yaz($db, SIPARIS_INV_AYAR_KV, ['teslim' => 'INCOTERMS 2020 DAP', 'iskonto_varsayilan' => 4.0]);

// OGL sevkiyat + kalem + invoice girdisi
$db->prepare("INSERT INTO siparis_sevkiyatlar (tedarikci_no, order_ref, alici_adi, plakalar, incoterm, durum, depo, created_at) VALUES ('1102720', 'PO-OGL-2026-01', 'OGL UK', '33 OGL 99', 'DAP', 'invoice_hazir', 'Merkez Depo', ?)")
    ->execute([date('Y-m-d H:i:s')]);
$oglSid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO siparis_kalemler (sevkiyat_id, ian, kalibre, sira, urun, aciklama, cesit, koli_icerik, etkin_palet, etkin_koli) VALUES (?, 'IAN1', '10', 1, 'Pomegranate', 'Pomegranate 10 PC LOSE (TR) - HICAZ - 3,5 KG', 'Hicaz', '3,5 KG', 26, 5200)")
    ->execute([$oglSid]);
$oglGirdi = ['no' => 'IHR2026000000340', 'tarih' => '2026-10-05', 'fiyat' => '1.37', 'iskonto' => 4.0, 'efatura_toplam' => '23936.64', 'net_kg' => 18200, 'brut_kg' => 20500];
siparis_inv_kv_yaz($db, SIPARIS_INV_GIRDI_KV_ON . $oglSid, $oglGirdi);

// Düğme (henüz aktarılmamış)
$btnOnce = fatura_siparis_kopru_buton_html($db, 'ogl', $oglSid);
ok('aktarım öncesi düğme: İhracat Faturasına Aktar (kaynak_ogl)', str_contains($btnOnce, 'kaynak_ogl=' . $oglSid) && str_contains($btnOnce, 'İhracat Faturasına Aktar'), $btnOnce);

$pre = fatura_siparis_kopru_on_doldur($db, 'ogl', $oglSid);
$v = $pre['veri'] ?? [];
$s0 = $v['satirlar'][0] ?? [];
ok('OGL ön doldurma: ok, tur=satis_ihracat, fatura_no, EUR, TCMB alış kuru 38,45, cari bağlı, stok_etkisi=1',
    !empty($pre['ok']) && ($v['tur'] ?? '') === 'satis_ihracat' && ($v['fatura_no'] ?? '') === 'IHR2026000000340'
    && ($v['tarih'] ?? '') === '2026-10-05' && ($v['para_birimi'] ?? '') === 'EUR' && ($v['kur'] ?? '') === '38,45'
    && (int)($v['cari_id'] ?? 0) === $oglCari && (int)($v['stok_etkisi'] ?? 0) === 1
    && ($v['kopru_kanal'] ?? '') === 'ogl' && (int)($v['kopru_id'] ?? 0) === $oglSid,
    json_encode($pre, JSON_UNESCAPED_UNICODE));
ok('OGL ön doldurma satırı: Nar (Hicaz) eşleşti, GTİP 081090750011, 18.200 kg × 1,37 · %4 iskonto · KDV %0',
    (int)($s0['kart_id'] ?? 0) === $kHicaz && ($s0['gtip'] ?? '') === '081090750011'
    && ($s0['miktar'] ?? '') === '18.200' && ($s0['birim_fiyat'] ?? '') === '1,37'
    && ($s0['iskonto'] ?? '') === '4' && ($s0['kdv_orani'] ?? '') === '0'
    && ($v['brut_kg'] ?? '') === '20.500' && ($v['net_kg'] ?? '') === '18.200' && ($v['kap_adedi'] ?? '') === '5200'
    && ($v['plaka'] ?? '') === '33 OGL 99',
    json_encode($v, JSON_UNESCAPED_UNICODE));

// fatura_dogrula: İngilizce ad ile kart çözme + boş gtip'i karttan otomatik doldurma
$dgOto = fatura_dogrula($db, fatura_t_istek('satis_ihracat', [
    ['kart_ara' => 'Pomegranate Hicaz', 'miktar' => '100', 'birim_fiyat' => '1,37', 'kdv_orani' => '0', 'gtip' => ''],
], [
    'cari_id' => (string)$oglCari, 'fatura_no' => 'IHR2026000000999', 'tarih' => '2026-10-05',
    'para_birimi' => 'EUR', 'kur' => '38,45', 'istisna_id' => (string)$v['istisna_id'],
]));
ok('fatura_dogrula: ingilizce_ad ile kart çözülür + boş GTİP stok kartından otomatik dolar',
    !empty($dgOto['ok']) && (int)($dgOto['veri']['satirlar'][0]['kart_id'] ?? 0) === $kHicaz
    && ($dgOto['veri']['satirlar'][0]['gtip'] ?? '') === '081090750011',
    json_encode($dgOto, JSON_UNESCAPED_UNICODE));

// Ön-doldurulmuş veriyi gerçek fatura_kaydet()'e gönder (stok 0 olduğundan eksiye_izin=1 ile)
$postOgl = fatura_t_istek('satis_ihracat', [[
    'kart_id' => (string)$s0['kart_id'], 'miktar' => $s0['miktar'], 'birim' => $s0['birim'],
    'birim_fiyat' => $s0['birim_fiyat'], 'iskonto' => $s0['iskonto'], 'kdv_orani' => '0',
    'gtip' => '', // kasıtlı boş: çekirdek stok kartından otomatik doldurmalı!
    'satir_brut_kg' => $s0['satir_brut_kg'], 'satir_net_kg' => $s0['satir_net_kg'], 'satir_kap' => $s0['satir_kap'],
]], [
    'tarih' => $v['tarih'], 'depo' => $v['depo'] ?? 'Merkez Depo', 'cari_id' => (string)$v['cari_id'],
    'fatura_no' => $v['fatura_no'], 'para_birimi' => $v['para_birimi'], 'kur' => $v['kur'],
    'stok_etkisi' => '1', 'eksiye_izin' => '1', 'istisna_id' => (string)$v['istisna_id'],
    'teslim_id' => (string)$v['teslim_id'], 'plaka' => $v['plaka'], 'brut_kg' => $v['brut_kg'],
    'net_kg' => $v['net_kg'], 'kap_adedi' => $v['kap_adedi'], 'aciklama' => $v['aciklama'],
    'kopru_kanal' => $v['kopru_kanal'], 'kopru_id' => (string)$v['kopru_id'],
]);
$kayOgl = fatura_kaydet($db, $postOgl, 1);
$fidOgl = (int)($kayOgl['id'] ?? 0);
$bOgl = $fidOgl > 0 ? fatura_oku($db, $fidOgl) : null;
$oglHes = siparis_inv_hesapla($oglGirdi, ['net_kg' => 18200]);
ok('OGL fatura_kaydet: ok, kuruşu kuruşuna eşit (23.936,64 EUR), IHR no, seri_id NULL, GTİP otomatik',
    !empty($kayOgl['ok']) && $bOgl !== null
    && cari_kurus($bOgl['genel_toplam']) === $oglHes['toplam_kurus'] && $oglHes['toplam_kurus'] === 2393664
    && cari_kurus($bOgl['iskonto_toplam']) === $oglHes['iskonto_kurus'] && $oglHes['iskonto_kurus'] === 99736
    && $bOgl['fatura_no'] === 'IHR2026000000340' && $bOgl['seri_id'] === null
    && ($bOgl['satirlar'][0]['gtip'] ?? '') === '081090750011',
    json_encode($kayOgl, JSON_UNESCAPED_UNICODE));

$chOgl = $bOgl ? cari_hareket_oku($db, (int)$bOgl['cari_hareket_id']) : null;
$bakHicaz = stok_milli($db->query('SELECT COALESCE(SUM(miktar),0) FROM stok_hareketler WHERE kart_id = ' . $kHicaz)->fetchColumn());
ok('OGL cari borç dekontu 23.936,64 EUR + stok çıkışı −18.200 kg (eksiye izinle)',
    $chOgl !== null && $chOgl['tur'] === 'borc_dekont' && $chOgl['para_birimi'] === 'EUR'
    && cari_kurus($chOgl['tutar']) === 2393664 && $bakHicaz === -18200000,
    json_encode([$chOgl, $bakHicaz], JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Mükerrer aktarım engeli · iptal · yeniden aktarım ===\n";
$bag1 = fatura_siparis_kopru_bag_oku($db, 'ogl', $oglSid);
ok('köprü bağı kayıtlı (fatura_id, belge_no, fatura_no)', $bag1 !== null && $bag1['fatura_id'] === $fidOgl && $bag1['fatura_no'] === 'IHR2026000000340', json_encode($bag1));
$preTekrar = fatura_siparis_kopru_on_doldur($db, 'ogl', $oglSid);
ok('mükerrer aktarım engellendi (ok=false + mevcut fatura bilgisi)', empty($preTekrar['ok']) && (int)($preTekrar['mevcut']['fatura_id'] ?? 0) === $fidOgl, json_encode($preTekrar, JSON_UNESCAPED_UNICODE));
$btnSonra = fatura_siparis_kopru_buton_html($db, 'ogl', $oglSid);
ok('aktarım sonrası düğme mevcut faturaya yönlendirir', str_contains($btnSonra, 'satis_faturalari.php?id=' . $fidOgl) && str_contains($btnSonra, 'IHR2026000000340'), $btnSonra);

// Gerçek sayfa render: mevcut aktarımda uyarı + link
$sayfaMev = fatura_t_istek_cagri(['dosya' => 'satis_faturalari.php', 'get' => ['yeni' => '1', 'tur' => 'satis_ihracat', 'kaynak_ogl' => (string)$oglSid]]);
ok('satis_faturalari.php?kaynak_ogl (zaten aktarılmış): mevcut faturaya bağlantı basar, yeni form açmaz',
    $sayfaMev['kod'] === 200 && str_contains($sayfaMev['govde'], 'satis_faturalari.php?id=' . $fidOgl) && !str_contains($sayfaMev['govde'], 'id="ftForm"'),
    substr($sayfaMev['govde'], 0, 300));

// İptal et → bağ serbest kalır → yeniden aktarım + gerçek sayfa render'ı çalışır
$ipt = fatura_iptal($db, $fidOgl, 'Test iptali — yeniden aktarım', 1);
ok('fatura_iptal başarılı → köprü bağı null olur', !empty($ipt['ok']) && fatura_siparis_kopru_bag_oku($db, 'ogl', $oglSid) === null);
$btnIpt = fatura_siparis_kopru_buton_html($db, 'ogl', $oglSid);
ok('iptal sonrası düğme yeniden "İhracat Faturasına Aktar" gösterir', str_contains($btnIpt, 'kaynak_ogl=' . $oglSid));

$sayfaYeni = fatura_t_istek_cagri(['dosya' => 'satis_faturalari.php', 'get' => ['yeni' => '1', 'tur' => 'satis_ihracat', 'kaynak_ogl' => (string)$oglSid]]);
ok('satis_faturalari.php?kaynak_ogl: başlık AÇIK (ft-bas--ozet YOK), kopru_kanal/kopru_id gizli girdileri, fatura_no dolu',
    $sayfaYeni['kod'] === 200 && str_contains($sayfaYeni['govde'], 'name="kopru_kanal" value="ogl"')
    && str_contains($sayfaYeni['govde'], 'name="kopru_id" value="' . $oglSid . '"')
    && str_contains($sayfaYeni['govde'], 'value="IHR2026000000340"')
    && !str_contains($sayfaYeni['govde'], 'ft-bas ft-bas--ozet'),
    substr($sayfaYeni['govde'], 0, 400));

$kayOgl2 = fatura_kaydet($db, $postOgl, 1);
ok('iptal sonrası aynı fatura numarasıyla yeniden aktarım başarılı + yeni bağ güncellendi',
    !empty($kayOgl2['ok']) && (int)$kayOgl2['id'] !== $fidOgl
    && (fatura_siparis_kopru_bag_oku($db, 'ogl', $oglSid)['fatura_id'] ?? 0) === (int)$kayOgl2['id'],
    json_encode($kayOgl2, JSON_UNESCAPED_UNICODE));

echo "\n=== 4. Frugro Invoice (GBP) → Birim Güvenliği → fatura_kaydet() ===\n";
$frgCari = (int)cari_kart_kaydet($db, ['unvan' => 'Frugro Ltd.', 'tip' => 'musteri', 'para_birimi' => 'GBP', 'aktif' => '1'], 1)['id'];
frgi_cari_bag_kaydet($db, $frgCari, 1);

// Önce yalnız kg kartı varken birim güvenliği testi
$db->prepare("INSERT INTO frugro_siparisler (po_no, urun, cesit, kutu, palet, incoterm, giris_limani, parti_no, plaka, sofor_adi, fiyat_kutu_birim, para_birimi, fatura_no, durum, depo, created_at)
    VALUES ('25-2026-00101', 'Pomegranate', 'Hicaz', 5280, 33, 'DAP', 'Dover Port', 'PRT-42', '33 FRG 01', 'Örnek Şoför', 59000, 'GBP', 'IHR2026000000450', 'invoice_hazir', 'Merkez Depo', ?)")
    ->execute([date('Y-m-d H:i:s')]);
$frgKgId = (int)$db->lastInsertId();
siparis_inv_kv_yaz($db, FRGI_GIRDI_KV_ON . $frgKgId, [
    'no' => 'IHR2026000000450', 'tarih' => '2026-10-10', 'para_birimi' => 'GBP', 'fiyat' => '5.90',
    'uretildi_at' => date('Y-m-d H:i:s'),
    'snap' => ['no' => 'IHR2026000000450', 'tarih' => '2026-10-10', 'para_birimi' => 'GBP', 'fiyat' => '5.90', 'kutu' => 5280, 'palet' => 33, 'net_kg' => 18520, 'brut_kg' => 20995, 'aciklama' => 'FRESH POMEGRANATE 10 PC.', 'plaka' => '33 FRG 01', 'incoterm' => 'DAP', 'po_no' => '25-2026-00101'],
]);
$preFrgKg = fatura_siparis_kopru_on_doldur($db, 'frugro', $frgKgId);
ok('Frugro birim güvenliği: eşleşen kart kg birimindeyse kart_id NULL + birim koli + uyarı notu (kuruş bozulmaz)',
    !empty($preFrgKg['ok']) && array_key_exists('kart_id', $preFrgKg['veri']['satirlar'][0] ?? []) && $preFrgKg['veri']['satirlar'][0]['kart_id'] === null
    && ($preFrgKg['veri']['satirlar'][0]['birim'] ?? '') === 'koli'
    && ($preFrgKg['veri']['satirlar'][0]['miktar'] ?? '') === '5.280'
    && ($preFrgKg['veri']['satirlar'][0]['birim_fiyat'] ?? '') === '5,90'
    && str_contains((string)($preFrgKg['veri']['kaynak_bilgi'] ?? ''), 'kg biriminde'),
    json_encode($preFrgKg, JSON_UNESCAPED_UNICODE));

// Şimdi koli biriminde stok kartı + Frugro siparişi
$kKoli = (int)stok_kart_kaydet($db, ['ad' => 'Nar Koli (Frugro)', 'ingilizce_ad' => 'Pomegranate Box', 'gtip' => '081090750099', 'tip' => 'urun', 'ana_birim' => 'koli', 'kdv_orani' => '1', 'aktif' => '1'], 1)['id'];
$db->prepare("INSERT INTO frugro_siparisler (po_no, urun, cesit, kutu, palet, incoterm, giris_limani, parti_no, plaka, sofor_adi, fiyat_kutu_birim, para_birimi, fatura_no, durum, depo, created_at)
    VALUES ('25-2026-00123', 'Pomegranate Box', '', 5280, 33, 'DAP', 'Dover Port', 'PRT-42', '33 FRG 02', 'Örnek Şoför', 59000, 'GBP', 'IHR2026000000451', 'invoice_hazir', 'Merkez Depo', ?)")
    ->execute([date('Y-m-d H:i:s')]);
$frgId = (int)$db->lastInsertId();
siparis_inv_kv_yaz($db, FRGI_GIRDI_KV_ON . $frgId, [
    'no' => 'IHR2026000000451', 'tarih' => '2026-10-10', 'para_birimi' => 'GBP', 'fiyat' => '5.90',
    'uretildi_at' => date('Y-m-d H:i:s'),
    'snap' => ['no' => 'IHR2026000000451', 'tarih' => '2026-10-10', 'para_birimi' => 'GBP', 'fiyat' => '5.90', 'kutu' => 5280, 'palet' => 33, 'net_kg' => 18520, 'brut_kg' => 20995, 'aciklama' => 'FRESH POMEGRANATE BOX 10 PC.', 'plaka' => '33 FRG 02', 'incoterm' => 'DAP', 'po_no' => '25-2026-00123'],
]);

$preFrg = fatura_siparis_kopru_on_doldur($db, 'frugro', $frgId);
$vf = $preFrg['veri'] ?? [];
$sf0 = $vf['satirlar'][0] ?? [];
ok('Frugro ön doldurma (koli kartı): GBP, kur 44,125, kart_id bağlı, teslim_yeri Dover Port, beyanname PRT-42',
    !empty($preFrg['ok']) && ($vf['para_birimi'] ?? '') === 'GBP' && ($vf['kur'] ?? '') === '44,125'
    && (int)($vf['cari_id'] ?? 0) === $frgCari && (int)($sf0['kart_id'] ?? 0) === $kKoli
    && ($sf0['birim'] ?? '') === 'koli' && ($sf0['miktar'] ?? '') === '5.280' && ($sf0['birim_fiyat'] ?? '') === '5,90'
    && ($sf0['gtip'] ?? '') === '081090750099' && ($vf['teslim_yeri'] ?? '') === 'Dover Port'
    && ($vf['beyanname_no'] ?? '') === 'PRT-42' && ($vf['sofor_adi'] ?? '') === 'Örnek Şoför',
    json_encode($preFrg, JSON_UNESCAPED_UNICODE));

$postFrg = fatura_t_istek('satis_ihracat', [[
    'kart_id' => (string)$sf0['kart_id'], 'miktar' => $sf0['miktar'], 'birim' => $sf0['birim'],
    'birim_fiyat' => $sf0['birim_fiyat'], 'iskonto' => '', 'kdv_orani' => '0', 'gtip' => $sf0['gtip'],
    'satir_brut_kg' => $sf0['satir_brut_kg'], 'satir_net_kg' => $sf0['satir_net_kg'], 'satir_kap' => $sf0['satir_kap'],
]], [
    'tarih' => $vf['tarih'], 'depo' => $vf['depo'] ?? 'Merkez Depo', 'cari_id' => (string)$vf['cari_id'],
    'fatura_no' => $vf['fatura_no'], 'para_birimi' => $vf['para_birimi'], 'kur' => $vf['kur'],
    'stok_etkisi' => '1', 'eksiye_izin' => '1', 'istisna_id' => (string)$vf['istisna_id'],
    'teslim_id' => (string)$vf['teslim_id'], 'teslim_yeri' => $vf['teslim_yeri'],
    'plaka' => $vf['plaka'], 'sofor_adi' => $vf['sofor_adi'], 'beyanname_no' => $vf['beyanname_no'],
    'brut_kg' => $vf['brut_kg'], 'net_kg' => $vf['net_kg'], 'kap_adedi' => $vf['kap_adedi'],
    'aciklama' => $vf['aciklama'], 'kopru_kanal' => 'frugro', 'kopru_id' => (string)$frgId,
]);
$kayFrg = fatura_kaydet($db, $postFrg, 1);
$fidFrg = (int)($kayFrg['id'] ?? 0);
$bFrg = $fidFrg > 0 ? fatura_oku($db, $fidFrg) : null;
$frgHes = frgi_hesapla(['fiyat' => '5.90', 'kutu' => 5280], ['kutu' => 5280]);
$chFrg = $bFrg ? cari_hareket_oku($db, (int)$bFrg['cari_hareket_id']) : null;
$bakKoli = stok_milli($db->query('SELECT COALESCE(SUM(miktar),0) FROM stok_hareketler WHERE kart_id = ' . $kKoli)->fetchColumn());
ok('Frugro fatura_kaydet: kuruşu kuruşuna GBP 31.152,00, cari borç GBP, stok −5.280 koli, köprü bağı kayıtlı',
    !empty($kayFrg['ok']) && $bFrg !== null
    && cari_kurus($bFrg['genel_toplam']) === $frgHes['toplam_kurus'] && $frgHes['toplam_kurus'] === 3115200
    && $bFrg['para_birimi'] === 'GBP' && $bFrg['fatura_no'] === 'IHR2026000000451' && $bFrg['seri_id'] === null
    && $chFrg !== null && $chFrg['para_birimi'] === 'GBP' && cari_kurus($chFrg['tutar']) === 3115200
    && $bakKoli === -5280000
    && (fatura_siparis_kopru_bag_oku($db, 'frugro', $frgId)['fatura_id'] ?? 0) === $fidFrg,
    json_encode([$kayFrg, $chFrg, $bakKoli], JSON_UNESCAPED_UNICODE));

// Yetki kapalıyken düğme boş döner
$IS_ADMIN = false;
ok('yetkisiz kullanıcıda düğme basılmaz (fail-soft)', fatura_siparis_kopru_buton_html($db, 'frugro', $frgId) === '');
$IS_ADMIN = true;

siparis_test_bitir();
