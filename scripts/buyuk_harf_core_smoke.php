<?php
// =========================================================
// scripts/buyuk_harf_core_smoke.php — Türkçe BÜYÜK HARF çekirdek + sabit + migrasyon testi
// Bellek içi SQLite kullanır; canlı DB'ye dokunmaz.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/../config/buyuk_harf.php';
require_once __DIR__ . '/../config/cari_ek_sema.php';
require_once __DIR__ . '/../config/stok_ek_sema.php';

// Sabit tohum fonksiyonlarını tek tek yükle (db() gerektirmeden saf fonksiyonlar)
require_once __DIR__ . '/../config/fatura_core.php';
require_once __DIR__ . '/../config/kasa_core.php';
require_once __DIR__ . '/../config/ceksenet_core.php';
require_once __DIR__ . '/../config/doviz_core.php';
require_once __DIR__ . '/../config/muhasebe_core.php';
require_once __DIR__ . '/../config/stok_core.php';
require_once __DIR__ . '/../config/quick_cost_v2.php';
require_once __DIR__ . '/../config/frugro_invoice.php';
require_once __DIR__ . '/../hesap_config.php';
require_once __DIR__ . '/../config/pdks_gunluk.php';

$pass = 0; $fail = 0;
function bh_ok(string $ad, bool $kosul, string $detay = ''): void {
    global $pass, $fail;
    if ($kosul) { $pass++; echo "PASS $ad\n"; }
    else { $fail++; echo "FAIL $ad" . ($detay !== '' ? " :: $detay" : '') . "\n"; }
}

echo "=== 1. tr_buyuk / tr_buyuk_ascii / tr_buyuk_alanlar ===\n";
bh_ok('Türkçe i→İ, ı→I ve şğüöç dönüşümü', tr_buyuk('istanbul ığdır şğüöç') === 'İSTANBUL IĞDIR ŞĞÜÖÇ', tr_buyuk('istanbul ığdır şğüöç'));
bh_ok('Ayrışmış NFD İ (I+U+0307) korunur', tr_buyuk("i\xCC\x87zmir") === 'İZMİR', tr_buyuk("i\xCC\x87zmir"));
bh_ok('Tek satırda çoklu boşluk teklenir', tr_buyuk("  elma   armut\t\nkiraz  ") === 'ELMA ARMUT KİRAZ');
bh_ok('Çok satırda (textarea) satır sonları korunur', tr_buyuk("satır bir  \r\n  ikinci   satır\nüç", true) === "SATIR BİR\nİKİNCİ SATIR\nÜÇ", json_encode(tr_buyuk("satır bir  \r\n  ikinci   satır\nüç", true), JSON_UNESCAPED_UNICODE));
bh_ok('null ve boş dizge güvenli', tr_buyuk(null) === '' && tr_buyuk('   ') === '');
bh_ok('tr_buyuk_ascii İngilizce i→I (İ üretmez)', tr_buyuk_ascii('Pomegranate Hicaz') === 'POMEGRANATE HICAZ', tr_buyuk_ascii('Pomegranate Hicaz'));
bh_ok('tr_buyuk_ascii Türkçe İ/ı → I', tr_buyuk_ascii('İstanbul ığdır') === 'ISTANBUL IĞDIR', tr_buyuk_ascii('İstanbul ığdır'));

$girdi = [
    'ad' => 'çilek bahçesi',
    'adres' => "mahalle 1\nsokak 2",
    'ingilizce_ad' => 'Strawberry',
    'eposta' => 'test@ornek.test',
    'tip' => 'musteri',
    'bos_null' => null,
];
$son = tr_buyuk_alanlar($girdi, ['ad'], ['adres'], ['ingilizce_ad']);
bh_ok('tr_buyuk_alanlar tek/çok/ascii dönüştürür, istisna ve null korunur',
    $son['ad'] === 'ÇİLEK BAHÇESİ'
    && $son['adres'] === "MAHALLE 1\nSOKAK 2"
    && $son['ingilizce_ad'] === 'STRAWBERRY'
    && $son['eposta'] === 'test@ornek.test'
    && $son['tip'] === 'musteri'
    && $son['bos_null'] === null
);

echo "\n=== 2. Tüm sistem sabitleri ve tohumları %100 BÜYÜK HARF ===\n";
$eksikSabit = [];
$kontrol = static function (string $kaynak, string $deger, bool $cokSatir = false) use (&$eksikSabit): void {
    if ($deger !== '' && $deger !== tr_buyuk($deger, $cokSatir)) {
        $eksikSabit[] = "$kaynak: $deger";
    }
};

foreach (cari_ek_sistem_tipleri() as $k => $v) $kontrol("cari_ek_sistem_tipleri[$k]", (string)$v[0]);
foreach (stok_tanim_tohumu() as $r) $kontrol("stok_tanim_tohumu[{$r[0]}]", (string)$r[1]);
foreach (stok_ambalaj_tohumu() as $r) $kontrol("stok_ambalaj_tohumu", (string)$r[0]);
foreach (fatura_tanim_tohumu() as $r) {
    $kontrol("fatura_tanim_tohumu.ad", (string)$r['ad']);
    if (!empty($r['metin'])) $kontrol("fatura_tanim_tohumu.metin", (string)$r['metin'], true);
}
foreach (kasa_tanim_tohumu() as $r) $kontrol("kasa_tanim_tohumu", (string)$r['ad']);
foreach (ceksenet_tanim_tohumu() as $r) $kontrol("ceksenet_tanim_tohumu", (string)$r['ad']);
foreach (doviz_tanim_tohumu() as $r) $kontrol("doviz_tanim_tohumu[{$r['kod']}]", (string)$r['ad']);
foreach (muh_tdhp_tohum() as $r) $kontrol("muh_tdhp_tohum[{$r[0]}]", (string)$r[1]);
foreach (hesap_kategoriler() as $tur => $liste) foreach ($liste as $ad) $kontrol("hesap_kategoriler[$tur]", (string)$ad);
foreach (quick_cost_v2_catalog() as $k => $v) $kontrol("quick_cost_v2_catalog[$k]", (string)$v['label']);
foreach (pdks_gunluk_tip_kayit() as $k => $v) {
    $kontrol("pdks_gunluk_tip_kayit[$k].ad", (string)$v['ad']);
    $kontrol("pdks_gunluk_tip_kayit[$k].sayac", (string)$v['sayac']);
}
bh_ok('Kod içi tüm Türkçe tohum/sabit listeleri %100 BÜYÜK HARF', $eksikSabit === [], implode(' | ', array_slice($eksikSabit, 0, 8)));
bh_ok('İngilizce ihracat sabitleri (FRGI_MENSE_NOTU / FRGI_ALICI_ADRES) BÜYÜK HARF',
    FRGI_MENSE_NOTU === tr_buyuk(FRGI_MENSE_NOTU) && FRGI_ALICI_ADRES === tr_buyuk_ascii(FRGI_ALICI_ADRES),
    FRGI_MENSE_NOTU . ' | ' . FRGI_ALICI_ADRES
);

echo "\n=== 3. Canlı DB Sabitleri Büyüt (migrate.php kartı — SQLite) ===\n";
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE worker_types (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT)");
$pdo->exec("INSERT INTO worker_types (code, name) VALUES ('KADIN', 'Kadın'), ('SERITCI', 'Şeritçi')");
$pdo->exec("CREATE TABLE cari_tanimlar (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT, ad TEXT)");
$pdo->exec("INSERT INTO cari_tanimlar (tur, ad) VALUES ('odeme_sekli', 'Nakit'), ('tip', 'Müşteri')");
$pdo->exec("CREATE TABLE material_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT, name TEXT)");
$pdo->exec("INSERT INTO material_definitions (type, name) VALUES ('cikis_nedeni', 'Fire'), ('cikis_nedeni', 'İç Kullanım'), ('urun', 'eski_kullanici_kaydi')");

$durum1 = buyuk_harf_sabit_durum($pdo);
bh_ok('Önce bekleyen sabit sayısı doğru (6)', !$durum1['hazir'] && $durum1['toplam_bekleyen'] === 6, json_encode($durum1['toplam_bekleyen']));

$rapor1 = buyuk_harf_sabit_guncelle($pdo);
$durum2 = buyuk_harf_sabit_durum($pdo);
bh_ok('Güncelleme sonrası tüm sistem sabitleri hazır (0 bekleyen)', $durum2['hazir'] && $durum2['toplam_bekleyen'] === 0);

$wt = $pdo->query("SELECT code, name FROM worker_types ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
bh_ok('worker_types Türkçe büyütüldü (KADIN, ŞERİTÇİ)', ($wt['KADIN'] ?? '') === 'KADIN' && ($wt['SERITCI'] ?? '') === 'ŞERİTÇİ', json_encode($wt, JSON_UNESCAPED_UNICODE));

$eskiUrun = (string)$pdo->query("SELECT name FROM material_definitions WHERE type = 'urun'")->fetchColumn();
bh_ok('Geçmiş kullanıcı/ürün kaydına DOKUNULMADI', $eskiUrun === 'eski_kullanici_kaydi', $eskiUrun);

// 2. kez çalıştırma tamamen idempotent
$rapor2 = buyuk_harf_sabit_guncelle($pdo);
$gunc2 = array_filter($rapor2, static fn(array $r): bool => $r['durum'] === 'guncellendi');
bh_ok('İkinci çalıştırma idempotent (0 yeni güncelleme)', count($gunc2) === 0);

echo "\n$pass geçti, $fail kaldı\n";
exit($fail > 0 ? 1 : 0);
