<?php
// =========================================================
// scripts/stok_ihracat_smoke.php — Stok ihracat alanları (ingilizce_ad · gtip) davranış + fail-soft + UI smoke testi (v615)
//   php scripts/stok_ihracat_smoke.php      → çıkış kodu 0 = hepsi geçti
// Geçici SQLite + stub auth (_stok_test_lib.php); canlı DB'ye HİÇ dokunmaz.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_stok_test_lib.php';

ini_set('session.save_path', sys_get_temp_dir());
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
if (session_status() === PHP_SESSION_NONE) session_start();

$IS_ADMIN = true;
$UID = 1;

/** Yeni bir geçici SQLite PDO oluşturur ve çıkışta siler. */
function yeni_sqlite(string $ad): PDO
{
    $yol = sys_get_temp_dir() . '/stok_ihr_' . $ad . '_' . getmypid() . '_' . bin2hex(random_bytes(3)) . '.sqlite';
    register_shutdown_function(static function () use ($yol): void { @unlink($yol); });
    $p = new PDO('sqlite:' . $yol);
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    siparis_test_diger_tablolar($p);
    return $p;
}

echo "=== 1. Eski şema (ingilizce_ad / gtip YOK): fail-soft ===\n";
$bos = yeni_sqlite('bos');
$mb = stok_ihracat_migrate($bos);
ok('stok tabloları yokken stok_ihracat_migrate tek "hata" satırı döner',
    count($mb) === 1 && $mb[0]['durum'] === 'hata' && !stok_ihracat_hazir($bos),
    json_encode($mb, JSON_UNESCAPED_UNICODE));

$eski = yeni_sqlite('eski');
stok_t_sema_kur($eski);
$eski->exec('ALTER TABLE stok_kartlar DROP COLUMN ingilizce_ad');
$eski->exec('ALTER TABLE stok_kartlar DROP COLUMN gtip');
ok('eski şemada stok_ihracat_hazir() === false ve stok_ihracat_durum()[hazir] === false',
    !stok_ihracat_hazir($eski) && !stok_ihracat_durum($eski)['kolonlar'] && !stok_ihracat_durum($eski)['hazir']);

$rEski = stok_kart_kaydet($eski, [
    'ad' => 'Eski Şema Nar', 'tip' => 'urun', 'ana_birim' => 'kg',
    'ingilizce_ad' => 'Pomegranate Old', 'gtip' => 'GECERSIZ_HARF',
], 1);
$eskiId = (int)($rEski['id'] ?? 0);
$eskiKart = $eskiId > 0 ? stok_kart_oku($eski, $eskiId) : null;
ok('eski şemada kart kaydı fail-soft çalışır (geçersiz gtip bile hata vermez, kolon yazılmaz)',
    $rEski['ok'] && $eskiKart !== null && !array_key_exists('ingilizce_ad', $eskiKart) && !array_key_exists('gtip', $eskiKart),
    json_encode($rEski, JSON_UNESCAPED_UNICODE));

$lEski = stok_kart_listesi($eski, ['ara' => 'Nar']);
$sEski = stok_kart_secenekleri($eski);
ok('eski şemada stok_kart_listesi ve stok_kart_secenekleri SQL hatasız çalışır (boş string döner)',
    count($lEski['satirlar']) === 1 && count($sEski) === 1
    && $sEski[0]['ingilizce_ad'] === '' && $sEski[0]['gtip'] === '',
    json_encode($sEski, JSON_UNESCAPED_UNICODE));

$modalEski = stok_modal_kart([
    'geri' => 'stok_kartlari.php', 'gruplar' => [], 'kod_oneri' => 'STK-0002',
    'ek' => true, 'ihracat' => false, 'ambalajlar' => [], 'hks' => null, 'yonetici' => true,
]);
ok('eski şemada modalda ingilizce_ad/gtip girdileri YOK, yöneticiye migrate.php#stok-ihracat notu VAR',
    !str_contains($modalEski, 'name="ingilizce_ad"') && !str_contains($modalEski, 'name="gtip"')
    && str_contains($modalEski, 'migrate.php#stok-ihracat'));

echo "\n=== 2. stok_ihracat_migrate() idempotent ===\n";
$m1 = stok_ihracat_migrate($eski);
ok('1. stok_ihracat_migrate: 2 kolon eklendi, hata yok',
    count($m1) === 2
    && $m1[0]['adim'] === 'stok_kartlar.ingilizce_ad' && $m1[0]['durum'] === 'eklendi'
    && $m1[1]['adim'] === 'stok_kartlar.gtip' && $m1[1]['durum'] === 'eklendi',
    json_encode($m1, JSON_UNESCAPED_UNICODE));
ok('migrasyon sonrası stok_ihracat_hazir() === true ve stok_ihracat_durum()[hazir] === true',
    stok_ihracat_hazir($eski) && stok_ihracat_durum($eski)['kolonlar'] && stok_ihracat_durum($eski)['hazir']);

$m2 = stok_ihracat_migrate($eski);
ok('2. stok_ihracat_migrate: idempotent (ikisi de "var", hata yok)',
    count($m2) === 2 && $m2[0]['durum'] === 'var' && $m2[1]['durum'] === 'var',
    json_encode($m2, JSON_UNESCAPED_UNICODE));

$mevcut = stok_kart_oku($eski, $eskiId);
ok('migrasyon sonrası eski kart korunur ve yeni kolonlar NULL başlar',
    $mevcut !== null && $mevcut['ad'] === 'Eski Şema Nar' && $mevcut['ingilizce_ad'] === null && $mevcut['gtip'] === null);

echo "\n=== 3. Ürün kartı: ingilizce_ad + gtip doğrulama ===\n";
$rUrun = stok_kart_kaydet($eski, [
    'ad' => 'Hicaz Nar', 'tip' => 'urun', 'ana_birim' => 'kg',
    'ingilizce_ad' => '  Pomegranate Hicaz  ', 'gtip' => '0810 9075 0000',
], 1);
$urunId = (int)($rUrun['id'] ?? 0);
$urun = $urunId > 0 ? stok_kart_oku($eski, $urunId) : null;
ok('ürün kartı: ingilizce_ad kırpılır, gtip boşluksuz 12 rakam kaydedilir (başındaki 0 korunur)',
    $rUrun['ok'] && $urun !== null && $urun['ingilizce_ad'] === 'Pomegranate Hicaz' && $urun['gtip'] === '081090750000',
    json_encode([$rUrun, $urun], JSON_UNESCAPED_UNICODE));

$rGtipUzun = stok_kart_kaydet($eski, [
    'ad' => 'Uzun GTİP Ürün', 'tip' => 'urun', 'ana_birim' => 'kg', 'gtip' => '0810907500001',
], 1);
ok('gtip > 12 rakam reddedilir (beklenen hata mesajı)',
    !$rGtipUzun['ok'] && ($rGtipUzun['alanlar']['gtip'] ?? '') === 'GTİP kodu en çok 12 rakam olmalıdır.',
    json_encode($rGtipUzun, JSON_UNESCAPED_UNICODE));

$rGtipHarf = stok_kart_kaydet($eski, [
    'ad' => 'Harfli GTİP Ürün', 'tip' => 'urun', 'ana_birim' => 'kg', 'gtip' => '0810AB75',
], 1);
ok('gtip içinde harf reddedilir',
    !$rGtipHarf['ok'] && ($rGtipHarf['alanlar']['gtip'] ?? '') === 'GTİP kodu en çok 12 rakam olmalıdır.',
    json_encode($rGtipHarf, JSON_UNESCAPED_UNICODE));

$rGtipNokta = stok_kart_kaydet($eski, [
    'ad' => 'Noktalı GTİP Ürün', 'tip' => 'urun', 'ana_birim' => 'kg', 'gtip' => '0810.90.75',
], 1);
ok('gtip içinde nokta/işaret reddedilir',
    !$rGtipNokta['ok'] && ($rGtipNokta['alanlar']['gtip'] ?? '') === 'GTİP kodu en çok 12 rakam olmalıdır.',
    json_encode($rGtipNokta, JSON_UNESCAPED_UNICODE));

$rIngUzun = stok_kart_kaydet($eski, [
    'ad' => 'Uzun İngilizce Ad', 'tip' => 'urun', 'ana_birim' => 'kg', 'ingilizce_ad' => str_repeat('A', 201),
], 1);
ok('ingilizce_ad > 200 karakter reddedilir',
    !$rIngUzun['ok'] && isset($rIngUzun['alanlar']['ingilizce_ad']),
    json_encode($rIngUzun, JSON_UNESCAPED_UNICODE));

echo "\n=== 4. Malzeme kartı: ingilizce_ad kaydedilir, gtip NULL zorlanır ===\n";
$rMalz = stok_kart_kaydet($eski, [
    'ad' => 'Plastik Kasa 30x40', 'tip' => 'malzeme', 'ana_birim' => 'adet',
    'ingilizce_ad' => 'Plastic Crate 30x40', 'gtip' => '392310900000',
], 1);
$malzId = (int)($rMalz['id'] ?? 0);
$malz = $malzId > 0 ? stok_kart_oku($eski, $malzId) : null;
ok('malzeme kartı: ingilizce_ad kaydedilir, gtip NULL zorlanır',
    $rMalz['ok'] && $malz !== null && $malz['ingilizce_ad'] === 'Plastic Crate 30x40' && $malz['gtip'] === null,
    json_encode([$rMalz, $malz], JSON_UNESCAPED_UNICODE));

echo "\n=== 5. Diğer kartı: hem ingilizce_ad hem gtip NULL zorlanır ===\n";
$rDiger = stok_kart_kaydet($eski, [
    'ad' => 'Genel Sarf', 'tip' => 'diger', 'ana_birim' => 'adet',
    'ingilizce_ad' => 'General Consumable', 'gtip' => '999999999999',
], 1);
$digerId = (int)($rDiger['id'] ?? 0);
$diger = $digerId > 0 ? stok_kart_oku($eski, $digerId) : null;
ok('diğer kartı: ingilizce_ad = null ve gtip = null',
    $rDiger['ok'] && $diger !== null && $diger['ingilizce_ad'] === null && $diger['gtip'] === null,
    json_encode([$rDiger, $diger], JSON_UNESCAPED_UNICODE));

echo "\n=== 6. Arama (stok_kart_listesi) ve seçenekler (stok_kart_secenekleri) ===\n";
$ara1 = stok_kart_listesi($eski, ['ara' => 'Pomegranate']);
$ara2 = stok_kart_listesi($eski, ['q' => 'Plastic Crate']);
ok('stok_kart_listesi: ingilizce_ad ile arama (ara ve q) kartı bulur',
    count($ara1['satirlar']) === 1 && (int)$ara1['satirlar'][0]['id'] === $urunId
    && count($ara2['satirlar']) === 1 && (int)$ara2['satirlar'][0]['id'] === $malzId,
    json_encode([array_column($ara1['satirlar'], 'id'), array_column($ara2['satirlar'], 'id')]));

$sec = stok_kart_secenekleri($eski);
$secMap = [];
foreach ($sec as $s) $secMap[$s['id']] = $s;
ok('stok_kart_secenekleri: ingilizce_ad ve gtip doğru döner (boşlar "")',
    isset($secMap[$urunId], $secMap[$malzId], $secMap[$digerId])
    && $secMap[$urunId]['ingilizce_ad'] === 'Pomegranate Hicaz' && $secMap[$urunId]['gtip'] === '081090750000'
    && $secMap[$malzId]['ingilizce_ad'] === 'Plastic Crate 30x40' && $secMap[$malzId]['gtip'] === ''
    && $secMap[$digerId]['ingilizce_ad'] === '' && $secMap[$digerId]['gtip'] === '',
    json_encode($secMap, JSON_UNESCAPED_UNICODE));

echo "\n=== 7. Düzenlemede anahtar yoksa mevcut değer korunur + tip değişimi + UI ===\n";
$rEdit = stok_kart_kaydet($eski, [
    'ad' => 'Hicaz Nar (Güncel)', 'kod' => $urun['kod'], 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1',
], 1, $urunId);
$urun2 = stok_kart_oku($eski, $urunId);
ok('düzenlemede ingilizce_ad/gtip gönderilmezse mevcut DB değerleri korunur',
    $rEdit['ok'] && $urun2['ad'] === 'Hicaz Nar (Güncel)'
    && $urun2['ingilizce_ad'] === 'Pomegranate Hicaz' && $urun2['gtip'] === '081090750000',
    json_encode($urun2, JSON_UNESCAPED_UNICODE));

$rTipDeg = stok_kart_kaydet($eski, [
    'ad' => 'Hicaz Nar (Güncel)', 'kod' => $urun['kod'], 'tip' => 'malzeme', 'ana_birim' => 'kg', 'kdv_orani' => '1',
], 1, $urunId);
$urun3 = stok_kart_oku($eski, $urunId);
ok('tip urun → malzeme olunca gtip NULL olur, ingilizce_ad korunur',
    $rTipDeg['ok'] && $urun3['ingilizce_ad'] === 'Pomegranate Hicaz' && $urun3['gtip'] === null,
    json_encode($urun3, JSON_UNESCAPED_UNICODE));

// Geri ürün yapıp gtip + ingilizce_ad koy ve UI yardımcılarını doğrula
stok_kart_kaydet($eski, [
    'ad' => 'Hicaz Nar', 'kod' => $urun['kod'], 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1',
    'ingilizce_ad' => 'Pomegranate <Hicaz>', 'gtip' => '081090750000',
], 1, $urunId);
$urunUi = stok_kart_oku($eski, $urunId);
$urunUi['bakiye_milli'] = 0; $urunUi['kritik'] = false;

$jsonUi = stok_kart_json($urunUi);
ok('stok_kart_json: ingilizce_ad ve gtip içerir',
    ($jsonUi['ingilizce_ad'] ?? null) === 'Pomegranate <Hicaz>' && ($jsonUi['gtip'] ?? null) === '081090750000');

$satirHtml = stok_kart_satiri($urunUi, true, false);
ok('stok_kart_satiri: .st-ing-isim kaçışlı basılır ve data-ara ingilizce_ad içerir',
    str_contains($satirHtml, '<span class="st-ing-isim">(Pomegranate &lt;Hicaz&gt;)</span>')
    && str_contains($satirHtml, 'pomegranate')
    && stok_kart_eslesir($urunUi, ['ara' => 'pomegranate', 'tip' => '', 'grup' => 0, 'durum' => 'aktif']));

$detayHtml = stok_detay_html($eski, $urunUi);
ok('stok_detay_html: başlık altında .st-ing-isim ve meta içinde GTİP: 081090750000 basılır',
    str_contains($detayHtml, '<div class="st-ing-isim">Pomegranate &lt;Hicaz&gt;</div>')
    && str_contains($detayHtml, '<span>GTİP: 081090750000</span>'));

$modalYeni = stok_modal_kart([
    'geri' => 'stok_kartlari.php', 'gruplar' => [], 'kod_oneri' => 'STK-0010',
    'ek' => true, 'ihracat' => true, 'ambalajlar' => [], 'hks' => null, 'yonetici' => true,
]);
ok('stok_modal_kart (hazır): data-st-ing-alan + name="ingilizce_ad" ve data-st-gtip-alan + name="gtip" var, migrate notu yok',
    str_contains($modalYeni, 'data-st-ing-alan') && str_contains($modalYeni, 'name="ingilizce_ad"')
    && str_contains($modalYeni, 'data-st-gtip-alan') && str_contains($modalYeni, 'name="gtip"')
    && !str_contains($modalYeni, 'migrate.php#stok-ihracat'));

siparis_test_bitir();
