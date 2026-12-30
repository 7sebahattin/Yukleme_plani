<?php
// =========================================================
// scripts/stok_giris_ikiz_smoke.php — Stok Giriş Fişleri SEBO ikizi kapsamlı davranış testi.
//   php scripts/stok_giris_ikiz_smoke.php    → çıkış kodu 0 = hepsi geçti
// Kapsam:
//   1. Fail-soft (stok_giris_kayitlari kurulmadan ekran hatasız açılır, ek alanlar kapalı, temel kayıt çalışır)
//   2. Birleşik tek liste (yerel + bağlı SEBO + eşitleme öncesi SEBO aynası — sıfır çift kayıt)
//   3. Eşitleme başlangıç tarihinden eski SEBO fişleri YALNIZ OKUNUR: stok_hareketler/cari_hareketler DEĞİŞMEZ, bakiyeler korunur, düzelt/sil reddedilir, pencerede nedeni yazar
//   4. SEBO'dan okunan Vade / İrsaliye Tarihi / Parça doğru görünür; okunmayan alanlar kesik çizgili (.sg-k--yok); Şoför TC yok
//   5. SEBO eşitlemesi açıkken bağsız alanlar kapalı ("Henüz bağlı değil") ve ham POST ile bile sessizce yazılmaz
//   6. Yerel kipte ek alanlar (Plaka, Vade, İrsaliye Tarihi, Teslim Yeri, Parça, Notlar) büyük harfle kaydedilir ve düzeltmede taşınır
//   7. İki adımlı Sil: 1. Sil iptal + kırmızı satır; 2. Sil listeden kaldırır, SEBO'da iptal duran fiş listeye geri gelmez, stok_fisler/stok_hareketler silinmez
//   8. Eşlemesi eksik bekleyen SEBO fişi nedeni ekranda görünür
//   9. Bul süzgeci, Başlangıç Tarihi, sütun tercihi (tercih_kaydet beyaz liste), Yazdır / CSV / XLSX çıktıları
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_stok_test_lib.php';
require_once dirname(__DIR__) . '/config/sebo_kopru_sema.php';
require_once dirname(__DIR__) . '/config/sebo_duzeltme_core.php';
require_once dirname(__DIR__) . '/config/sebo_stok_giris.php';
require_once dirname(__DIR__) . '/config/stok_giris_kayit.php';
require_once dirname(__DIR__) . '/config/kullanici_tercih.php';

$db = db();
function get(string $get_dosya, array $get = [], array $ek = []): array {
    return stok_t_istek(['dosya' => $get_dosya, 'get' => $get] + $ek);
}
function post(array $p, array $ek = []): array {
    return stok_t_istek(['dosya' => 'stok_kaydet.php', 'post' => $p + ['csrf' => 'test-csrf-belirteci'],
        'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json']] + $ek);
}
function js(array $r): array { $j = json_decode(trim($r['govde']), true); return is_array($j) ? $j : ['_ham' => $r['govde']]; }
function uyari_yok(array $r): bool { return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error):/', $r['govde']) && $r['hata'] === null; }

// SQLite DDL çeviricisi (test ortamı)
$sqliteDdl = static function (PDO $pdo, string $ad, string $ddl): void {
    $sql = preg_replace('/ENGINE=InnoDB.*$/is', '', $ddl);
    $sql = preg_replace('/(?:BIG|TINY|SMALL|MEDIUM)?INT(?:\(\d+\))?\s+(?:UNSIGNED\s+)?AUTO_INCREMENT\s+PRIMARY\s+KEY/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', (string)$sql);
    $sql = preg_replace('/,\s*(?:UNIQUE\s+)?KEY\s+`[^`]+`\s*\([^)]+\)/i', '', (string)$sql);
    $pdo->exec((string)$sql);
};
$GLOBALS['_sebo_ddl_calistir'] = $sqliteDdl;

// Temel kurulum (stok + cari + depolar + kullanıcı tercihleri + SEBO ayna tabloları; stok_giris_kayitlari HENÜZ YOK)
stok_t_depo_gecis($db, true);
stok_t_sema_kur($db);
$O = stok_t_ornek_veri($db);
$K = $O['kart'];
$C = $O['cari'];
$FB = stok_t_ornek_fisler($db, $O);
$nedenAlis = (string)array_column(stok_tanim_listesi($db, 'giris_neden'), 'id', 'kod')['alis'];
$sqliteDdl($db, 'kullanici_tercihleri', kt_ddl());
foreach (sebo_kopru_tablolar() + sebo_stok_giris_tablolar() + sebo_gonderim_tablolar() + sebo_duzeltme_tablolar() as $ad => $ddl) $sqliteDdl($db, $ad, $ddl);
// sebo_stok_giris_bag'i tek başına kur (stok_giris_kayitlari OLMADAN fail-soft testi için)
$bagDdl = stok_giris_sebo_tablolar()['sebo_stok_giris_bag'];
$sqliteDdl($db, 'sebo_stok_giris_bag', $bagDdl);
try { $db->exec('ALTER TABLE stok_fis_satirlar ADD COLUMN indirim_orani DECIMAL(5,2) NULL DEFAULT NULL'); } catch (Throwable) {}

echo "=== 1. Fail-soft: stok_giris_kayitlari kurulmadan ===\n";
ok('stok_giris_kayitlari henüz kurulu değil', !stok_giris_kayit_hazir($db, false));
$r = get('stok_giris_fisleri.php');
ok('tablo yokken sayfa 200, uyarı yok, birleşik liste açılır', $r['kod'] === 200 && uyari_yok($r) && str_contains($r['govde'], 'id="sgListe"') && str_contains($r['govde'], 'data-kayit-hazir="0"'), (string)$r['hata']);
$r = get('stok_giris_fisleri.php', ['yeni' => '1']);
ok('tablo yokken yeni form açılır, kurulum notu görünür, ek alanlar kapalı', $r['kod'] === 200 && uyari_yok($r) && str_contains($r['govde'], 'data-ek-kurulum-not') && str_contains($r['govde'], 'placeholder="Kurulum bekliyor"'));
$r = post(['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-20', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'FS-1', 'aciklama' => 'Tablo yokken kayıt',
    'ek_plaka' => '07ABC01', 'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['100'], 'birim' => ['kg'], 'birim_fiyat' => ['10'], 'kdv_orani' => ['1'], 'yon' => ['G']]);
$j = js($r);
ok('tablo yokken temel fiş kaydı çalışır', $r['kod'] === 200 && !empty($j['ok']), $r['govde']);
$r2 = post(['islem' => 'fis_iptal', 'adim' => 'kaldir', 'id' => (string)($j['id'] ?? 1)]);
ok('tablo yokken ikinci Sil hata vermeden reddedilir', $r2['kod'] === 422 && str_contains((string)(js($r2)['hata'] ?? ''), 'kurulmamış'), $r2['govde']);

echo "\n=== 2. Tablo kurulumu + SEBO ayna verisi + birleşik liste ===\n";
$mig1 = stok_giris_sebo_migrate($db);
$mig2 = stok_giris_sebo_migrate($db);
$migMap1 = array_column($mig1, 'durum', 'adim');
$migMap2 = array_column($mig2, 'durum', 'adim');
ok('stok_giris_sebo_migrate stok_giris_kayitlari tablosunu kurar (idempotent)', ($migMap1['stok_giris_kayitlari'] ?? '') === 'eklendi' && ($migMap2['stok_giris_kayitlari'] ?? '') === 'var' && stok_giris_kayit_hazir($db, false));

// SEBO kartları + 3 ayna fişi:
//  - REF 5001 (2025-11-10, tarih öncesi, eşitleme dışı — SALT OKUNUR!)
//  - REF 5002 (2026-12-22, yerel $FB['cari_alis'] ile BAĞLI — listede TEK KEZ görünmeli, Vade & İrsaliye Tarihi aynadan gelmeli!)
//  - REF 5003 (2026-12-23, eşlemesi eksik BEKLEYEN fiş — bekleyenler kutusunda nedeni görünmeli!)
$now = date('Y-m-d H:i:s');
$db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, kod, ad, pasif, ilk_gorulme, son_gorulme) VALUES
    ('cari', '701', 'C-701', 'ESKİ TARIM A.Ş.', 0, ?, ?),
    ('sube', '1', 'MRK', 'MERKEZ', 0, ?, ?),
    ('stok', '801', 'ST-801', 'NAR HİCAZ', 0, ?, ?)")
    ->execute([$now, $now, $now, $now, $now, $now]);
$db->prepare("INSERT INTO sebo_stok_giris_fisleri (sebo_ref, tarih, belge_no, sayfa, fatura_tipi, irsaliye_no, irsaliye_tarihi, cari_ref,
    burut_toplam, indirim_toplami, ara_toplam, rusum_toplami, matrah_toplami, kdv_toplami, kdv_tev_toplami, net_toplam, fatura_toplami, belge_toplami, ilk_tahsilat,
    aciklama, sube_ref, iade, vade, user_name, user_act, user_time, iptal, silindi, ozet_hash)
    VALUES (5001, '2025-11-10', 88, 1, 1, 'ESKI-IRS-88', '2025-11-09', 701,
    10000.00, 500.00, 9500.00, 0, 9500.00, 95.00, 0, 9595.00, 9595.00, 9595.00, 0,
    'TARİH ÖNCESİ ESKİ FİŞ', 1, 0, '2025-12-10', 'SEBO_USER', 'Eklendi', '2025-11-10 14:30:00', 0, 0, 'h5001'),
    (5002, '2026-12-22', 412, 1, 1, 'IRS-1001', '2026-12-21', 701,
    360.00, 0, 360.00, 0, 360.00, 72.00, 0, 432.00, 432.00, 432.00, 0,
    'BAĞLI SEBO FİŞİ', 1, 0, '2027-01-22', 'SEBO_USER', 'Degişti', '2026-12-22 10:15:00', 0, 0, 'h5002'),
    (5003, '2026-12-23', 413, 1, 1, 'IRS-413', '2026-12-23', 701,
    500.00, 0, 500.00, 0, 500.00, 5.00, 0, 505.00, 505.00, 505.00, 0,
    'BEKLEYEN FİŞ', 1, 0, '2027-01-23', 'SEBO_USER', 'Eklendi', '2026-12-23 11:00:00', 0, 0, 'h5003')")
    ->execute();
$db->prepare("INSERT INTO sebo_stok_giris_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, adet, birim_ref, birim_kodu, miktar, fiyat,
    indirim_orani1, indirim_tutari1, kdv_orani, kdv_tutari, burut_tutar, net_tutar, parti_no, aciklama)
    VALUES (9001, 5001, 1, 801, 25, 1, 'KG', 1000, 10.0000, 5.00, 500.00, 1.00, 95.00, 10000.00, 9595.00, 'P-88', 'ESKİ SATIR'),
    (9002, 5002, 1, 801, 12, 1, 'KG', 200, 1.8000, 0, 0, 20.00, 72.00, 360.00, 432.00, 'L-1', 'BAĞLI SATIR')")
    ->execute();
$db->prepare("INSERT INTO sebo_stok_giris_bag (sebo_ref, fis_id, durum, belge_no, neden, created_at) VALUES
    (5002, ?, 'esit', 412, '', ?),
    (5003, NULL, 'bekliyor', 413, 'Stok kartı eşlemesi eksik: NAR HİCAZ', ?)")
    ->execute([$FB['cari_alis'], $now, $now]);

$r = get('stok_giris_fisleri.php');
$g = $r['govde'];
ok('birleşik liste: tarih öncesi SEBO fişi (REF 5001, Belge 88) listede görünür', str_contains($g, 'data-sebo-ref="5001"') && str_contains($g, 'ESKİ TARIM A.Ş.') && str_contains($g, '10.12.2025'));
ok('birleşik liste: bağlı SEBO fişi (REF 5002, Belge 412) YALNIZ BİR KEZ (yerel satır olarak) görünür, çift kayıt YOK',
    substr_count($g, 'data-id="' . $FB['cari_alis'] . '"') === 1 && !str_contains($g, 'data-sebo-ref="5002"') && str_contains($g, '>412</a>') && str_contains($g, '>5002<'));
ok('bağlı SEBO fişinde Vade (22.01.2027) aynadan doğru okunur', str_contains($g, '22.01.2027'));
ok('ekranda "SEBO kaydı / bizim kayıt" ayrımı ve "SEBO\'ya gönder" düğmesi YOK; sütun başlığı "Ref"', str_contains($g, '>Ref<') && !str_contains($g, 'SEBO Ref') && !str_contains($g, 'SEBO\'ya gönder'));

echo "\n=== 3. Tarih öncesi eski SEBO fişi: SALT OKUNUR + sıfır stok/cari yazımı ===\n";
$stokHarOnce = (int)$db->query('SELECT COUNT(*) FROM stok_hareketler')->fetchColumn();
$cariHarOnce = (int)$db->query('SELECT COUNT(*) FROM cari_hareketler')->fetchColumn();
$stokBakOnce = stok_bakiye($db, $K['Domates (Salkım)'])['toplam_milli'];
$cariBakOnce = cari_bakiye($db, $C['Örnek Tarım Ltd.']);

$rEski = get('stok_giris_fisleri.php', ['sebo' => '5001']);
$ge = $rEski['govde'];
ok('eski SEBO fişi penceresi açılır: Vade (10.12.2025), İrsaliye Tarihi (09.11.2025), Parça (25) doğru görünür',
    $rEski['kod'] === 200 && uyari_yok($rEski) && str_contains($ge, '10.12.2025') && str_contains($ge, '09.11.2025') && str_contains($ge, '>25<') && str_contains($ge, 'ESKI-IRS-88'));
ok('eski SEBO fişinde yalnız okunur nedeni açıkça yazar; Düzelt ve Sil kapalıdır',
    str_contains($ge, 'data-salt-okunur-neden') && str_contains($ge, 'Stok ve cari bakiyeleri değişmesin diye') && (bool)preg_match('/disabled[^>]*>✎ Düzelt/', $ge) && (bool)preg_match('/disabled[^>]*>🗑 F3 - Sil/', $ge));
ok('henüz okunmayan SEBO alanları kesik çizgili kutu (.sg-k--yok); Şoför TC YOK',
    str_contains($ge, 'sg-k--yok') && !preg_match('/sofor_tc|Şoför TC/i', $ge));

// Eski SEBO fişini sunucudan zorla düzeltme / silme / kaldırma girişimi → reddedilir, stok ve cari değişmez!
$rDuz = post(['islem' => 'fis_duzelt', 'tur' => 'giris', 'id' => '5001', 'tarih' => '2025-11-10', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['10'], 'birim' => ['kg'], 'yon' => ['G']]);
$rIpt = post(['islem' => 'fis_iptal', 'id' => '5001', 'neden' => 'Deneme iptal']);
$rKal = post(['islem' => 'fis_iptal', 'adim' => 'kaldir', 'id' => '5001']);
$rYaz = get('stok_giris_fisleri.php', ['cikti' => 'fis', 'sebo' => '5001']);
ok('eski SEBO fişine düzelt/iptal/kaldır girişimleri reddedilir; yazdırma çalışır',
    empty(js($rDuz)['ok']) && empty(js($rIpt)['ok']) && empty(js($rKal)['ok']) && $rYaz['kod'] === 200 && str_contains($rYaz['govde'], 'NAR HİCAZ'));
ok('KANIT: eski SEBO fişi görüntülendikten ve denendikten sonra stok_hareketler, cari_hareketler ve bakiyeler HİÇ DEĞİŞMEDİ',
    (int)$db->query('SELECT COUNT(*) FROM stok_hareketler')->fetchColumn() === $stokHarOnce
    && (int)$db->query('SELECT COUNT(*) FROM cari_hareketler')->fetchColumn() === $cariHarOnce
    && stok_bakiye($db, $K['Domates (Salkım)'])['toplam_milli'] === $stokBakOnce
    && cari_bakiye($db, $C['Örnek Tarım Ltd.']) === $cariBakOnce);

echo "\n=== 4. SEBO eşitlemesi açıkken bağsız alanlar kapalı (sessiz kayıt yok) + bekleyen fiş ===\n";
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'stok_giris_oto' => '1', 'stok_giris_bas' => '2026-12-01'], 1);
$rBek = get('stok_giris_fisleri.php');
ok('eşlemesi eksik bekleyen SEBO fişi (5003) nedeni ekranda görünür', str_contains($rBek['govde'], 'Stok kartı eşlemesi eksik: NAR HİCAZ'));
$rBagli = get('stok_giris_fisleri.php', ['duzelt' => (string)$FB['cari_alis']]);
$gb = $rBagli['govde'];
ok('SEBO eşitlenen fişte Plaka/Vade/İrsaliye Tarihi/Teslim Yeri/Parça/Döviz yazmaya kapalı + "Henüz bağlı değil" + Vade/İrsaliye Tarihi aynadan doğru',
    str_contains($gb, 'data-sebo-kilit-not') && str_contains($gb, 'Henüz bağlı değil')
    && str_contains($gb, 'name="ek_vade" value="22.01.2027"') && str_contains($gb, 'name="ek_irsaliye_tarihi" value="21.12.2026"')
    && (bool)preg_match('/name="ek_plaka"[^>]*disabled/', $gb) && (bool)preg_match('/name="ek_parca\[\]"[^>]*disabled/', $gb)
    && str_contains($gb, 'name="para_birimi" value="TRY"'));
ok('düzenleme penceresinde tüm SEBO kutuları ve alt durum çubuğu bulunur (e-Profil, e-Belge Tipi, İşyeri ID/Sıfat, Muh. Fiş, K.O %, Tevkifat, İsk 2/3, Rüsum, Üretici, Kap, Belge 412 + Ref 5002)',
    str_contains($gb, 'e-Profil') && str_contains($gb, 'e-Belge Tipi') && str_contains($gb, 'İşyeri ID / Sıfat')
    && str_contains($gb, 'Muh. Fiş:') && str_contains($gb, 'K.O %') && str_contains($gb, 'Tevkifat Kodu/Toplamı')
    && str_contains($gb, '<th>İsk 2 %</th>') && str_contains($gb, '<th>İsk 3 %</th>') && str_contains($gb, '<th>Rüsum %</th>')
    && str_contains($gb, '<th>Üretici</th>') && str_contains($gb, '<th>Kap</th>')
    && str_contains($gb, 'class="sg-durum"') && str_contains($gb, '>412<') && str_contains($gb, '>5002<'));
$rYeniSebo = get('stok_giris_fisleri.php', ['yeni' => '1']);
$gys = $rYeniSebo['govde'];
ok('SEBO eşitlemesi açıkken YENİ fişte de SEBO\'ya gitmeyen kutular kapalı (Plaka/Vade/İrsaliye Tarihi/Teslim Yeri/Parça/Döviz)',
    $rYeniSebo['kod'] === 200 && uyari_yok($rYeniSebo)
    && str_contains($gys, 'data-sebo-kilit-not') && str_contains($gys, 'Henüz bağlı değil')
    && (bool)preg_match('/name="ek_plaka"[^>]*disabled/', $gys)
    && (bool)preg_match('/name="ek_vade"[^>]*disabled/', $gys)
    && (bool)preg_match('/name="ek_irsaliye_tarihi"[^>]*disabled/', $gys)
    && (bool)preg_match('/name="ek_teslim_yeri"[^>]*disabled/', $gys)
    && (bool)preg_match('/name="ek_parca\[\]"[^>]*disabled/', $gys)
    && str_contains($gys, 'name="para_birimi" value="TRY"'));
// Ham POST ile ek_plaka yollansa bile SEBO açıkken sessizce stok_giris_kayitlari'na YAZILMAZ!
$rHam = post(['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-24', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'SEBO-LOCK-1', 'aciklama' => 'Kilit testi',
    'ek_plaka' => '07KILIT99', 'ek_teslim_yeri' => 'ANTALYA', 'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['50'], 'birim' => ['kg'], 'birim_fiyat' => ['10'], 'kdv_orani' => ['1'], 'yon' => ['G']]);
$hamId = (int)(js($rHam)['id'] ?? 0);
ok('SEBO açıkken ham POST ile gelen bağsız alanlar sessizce kaydedilmez', $hamId > 0 && sgk_oku($db, $hamId) === null, json_encode(sgk_oku($db, $hamId)));
// Eşitlemeyi kapat → yerel kip + dövizli fiş + kapalı alan koruma testine geç
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '0', 'stok_giris_oto' => '0', 'stok_giris_bas' => '2026-12-01'], 1);

echo "\n=== 5. Yerel kipte ek alan kaydı, dövizli fiş ve kilitli eski bilgilerin düzeltmede korunması ===\n";
$rYerel = post(['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-25', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'YR-55', 'aciklama' => 'yerel ek alanlar',
    'ek_vade' => '2027-01-25', 'ek_irsaliye_tarihi' => '2026-12-24', 'ek_plaka' => '07 ist 45', 'ek_teslim_yeri' => 'kumluca hal', 'ek_notlar' => 'soğuk hava',
    'ek_iade' => '1', 'ek_navlun' => '500', 'ek_isk2' => ['5'], 'ek_rusum_oran' => ['2'],
    'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['200'], 'birim' => ['kg'], 'birim_fiyat' => ['15'], 'kdv_orani' => ['1'], 'yon' => ['G'],
    'ek_parca' => ['18'], 'ek_marka' => ['asya']]);
$yId = (int)(js($rYerel)['id'] ?? 0);
$yKay = sgk_oku($db, $yId);
ok('yerel kipte aktif ek alanlar Türkçe büyük harfle kaydedilir; kapalı hesap alanları (iade/navlun/isk2/rüsum) kaydedilmez',
    $yId > 0 && ($yKay['icerik']['b']['plaka'] ?? '') === '07 İST 45'
    && ($yKay['icerik']['b']['teslim_yeri'] ?? '') === 'KUMLUCA HAL'
    && ($yKay['icerik']['b']['vade'] ?? '') === '2027-01-25'
    && ($yKay['icerik']['b']['irsaliye_tarihi'] ?? '') === '2026-12-24'
    && ($yKay['icerik']['s'][0]['parca'] ?? '') === '18.000'
    && ($yKay['icerik']['s'][0]['marka'] ?? '') === 'ASYA'
    && !isset($yKay['icerik']['b']['iade'], $yKay['icerik']['b']['navlun'], $yKay['icerik']['s'][0]['isk2'], $yKay['icerik']['s'][0]['rusum_oran']),
    json_encode($yKay, JSON_UNESCAPED_UNICODE));

// Dövizli fiş oluştur (USD, kur 36,45) → sonra SEBO eşitlemesi açıkken açıp düzelt → para_birimi, kur ve tutar KAYBOLMAMALI!
$rDov = post(['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-25', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'USD', 'kur' => '36,45', 'evrak_no' => 'USD-1', 'aciklama' => 'Dövizli alım',
    'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['1000'], 'birim' => ['kg'], 'birim_fiyat' => ['2,50'], 'kdv_orani' => ['0'], 'yon' => ['G']]);
$dovId = (int)(js($rDov)['id'] ?? 0);
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'stok_giris_oto' => '1', 'stok_giris_bas' => '2026-12-01'], 1);

$rDovAc = get('stok_giris_fisleri.php', ['duzelt' => (string)$dovId]);
$gd = $rDovAc['govde'];
ok('önceden girilmiş dövizli fiş açılır, USD ve kur (36,45) değişmeden korunur',
    $dovId > 0 && $rDovAc['kod'] === 200 && uyari_yok($rDovAc)
    && str_contains($gd, 'name="para_birimi" value="USD"') && str_contains($gd, 'name="kur" value="36,45"'), $rDovAc['hata'] ?? '');
$rDovDuz = post(['islem' => 'fis_duzelt', 'tur' => 'giris', 'id' => (string)$dovId, 'tarih' => '2026-12-25', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'USD', 'kur' => '36,45', 'evrak_no' => 'USD-1', 'aciklama' => 'Dövizli alım düzeltildi',
    'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['1000'], 'birim' => ['kg'], 'birim_fiyat' => ['2,50'], 'kdv_orani' => ['0'], 'yon' => ['G']]);
$dovYeniId = (int)(js($rDovDuz)['id'] ?? 0);
$dovSonra = $dovYeniId > 0 ? stok_fis_oku($db, $dovYeniId) : null;
ok('dövizli fiş düzeltilip kaydedilince para birimi (USD), kur (36.45), cari hareket ve TL maliyet (91.125 TL) kaybolmaz',
    $dovSonra !== null && $dovSonra['para_birimi'] === 'USD'
    && abs((float)$dovSonra['kur'] - 36.45) < 0.0001
    && abs((float)$dovSonra['toplam_tutar'] - 2500.0) < 0.01
    && (int)($dovSonra['satirlar'][0]['maliyet_kurus'] ?? 0) === 9112500
    && ($dovSonra['cari_hareket']['para_birimi'] ?? '') === 'USD'
    && abs((float)($dovSonra['cari_hareket']['kur'] ?? 0) - 36.45) < 0.0001, json_encode($dovSonra));

// Kapalı kutuda eskiden yazılmış bilgi (plaka, vade, irsaliye_tarihi, teslim_yeri, parca, marka) — SEBO eşitlemesi açıkken düzeltilip kaydedilince SİLİNMEMELİ!
$rEkAc = get('stok_giris_fisleri.php', ['duzelt' => (string)$yId]);
ok('eskiden yazılmış plaka/vade kilitli pencerede görünür',
    str_contains($rEkAc['govde'], '07 İST 45') && str_contains($rEkAc['govde'], '25.01.2027') && str_contains($rEkAc['govde'], '24.12.2026'));
// Tarayıcı disabled kutuları POST'a eklemez; ek_* göndermeden düzelt → önceki değerler yeni fis_id'ye taşınmalı!
$rEkDuz = post(['islem' => 'fis_duzelt', 'tur' => 'giris', 'id' => (string)$yId, 'tarih' => '2026-12-25', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'YR-55', 'aciklama' => 'kapalı alan koruma düzeltmesi',
    'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['200'], 'birim' => ['kg'], 'birim_fiyat' => ['15'], 'kdv_orani' => ['1'], 'yon' => ['G']]);
$yYeniId = (int)(js($rEkDuz)['id'] ?? 0);
$yYeniKay = sgk_oku($db, $yYeniId);
ok('kapalı kutudaki eski bilgiler (plaka, vade, irsaliye tarihi, teslim yeri, parça, marka) fiş düzeltilip kaydedilince SİLİNMEZ',
    $yYeniId > 0 && ($yYeniKay['icerik']['b']['plaka'] ?? '') === '07 İST 45'
    && ($yYeniKay['icerik']['b']['vade'] ?? '') === '2027-01-25'
    && ($yYeniKay['icerik']['b']['irsaliye_tarihi'] ?? '') === '2026-12-24'
    && ($yYeniKay['icerik']['b']['teslim_yeri'] ?? '') === 'KUMLUCA HAL'
    && ($yYeniKay['icerik']['s'][0]['parca'] ?? '') === '18.000'
    && ($yYeniKay['icerik']['s'][0]['marka'] ?? '') === 'ASYA',
    json_encode($yYeniKay, JSON_UNESCAPED_UNICODE));
$yId = $yYeniId;
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '0', 'stok_giris_oto' => '0', 'stok_giris_bas' => '2026-12-01'], 1);

echo "\n=== 6. İki adımlı Sil (1. Sil iptal + kırmızı, 2. Sil listeden kaldır + SEBO'da iptal geri gelmez) ===\n";
$rKalErken = post(['islem' => 'fis_iptal', 'adim' => 'kaldir', 'id' => (string)$yId]);
ok('geçerli fişte doğrudan ikinci Sil reddedilir (önce iptal şart)', $rKalErken['kod'] === 422 && str_contains((string)(js($rKalErken)['hata'] ?? ''), 'Önce fişi iptal'), $rKalErken['govde']);
// 1. Sil → iptal
$rSil1 = post(['islem' => 'fis_iptal', 'id' => (string)$yId, 'neden' => 'Yanlış giriş iptal']);
$rListe1 = get('stok_giris_fisleri.php');
ok('1. Sil iptal eder, satır listede kırmızı (sg-iptal) kalır ve İPTAL rozeti YOK',
    !empty(js($rSil1)['ok']) && str_contains($rListe1['govde'], 'data-id="' . $yId . '"')
    && (bool)preg_match('/data-id="' . $yId . '"[^>]*class="sg-iptal"/', $rListe1['govde'])
    && !str_contains($rListe1['govde'], 'sg-rozet--iptal'));
// Bağlı SEBO kaydı da simüle edelim (SEBO'da iptal=1 duruyor): 2. Sil sonrası listeye GERİ GELMEMELİ!
$db->prepare("INSERT INTO sebo_stok_giris_fisleri (sebo_ref, tarih, belge_no, cari_ref, fatura_toplami, iptal, silindi, ozet_hash) VALUES (5099, '2026-12-25', 999, 701, 3030, 1, 0, 'h5099')")->execute();
$db->prepare("INSERT INTO sebo_stok_giris_bag (sebo_ref, fis_id, durum, belge_no, created_at) VALUES (5099, ?, 'iptal', 999, ?)")->execute([$yId, $now]);
$fisSayOnce = (int)$db->query('SELECT COUNT(*) FROM stok_fisler')->fetchColumn();
$harSayOnce = (int)$db->query('SELECT COUNT(*) FROM stok_hareketler')->fetchColumn();
$rSil2 = post(['islem' => 'fis_iptal', 'adim' => 'kaldir', 'id' => (string)$yId]);
$rListe2 = get('stok_giris_fisleri.php');
ok('2. Sil iptal fişi listeden kaldırır; stok_fisler ve stok_hareketler SİLİNMEZ; SEBO\'da iptal duran REF 5099 listeye geri gelmez',
    !empty(js($rSil2)['ok']) && !str_contains($rListe2['govde'], 'data-id="' . $yId . '"') && !str_contains($rListe2['govde'], 'data-sebo-ref="5099"')
    && (int)$db->query('SELECT COUNT(*) FROM stok_fisler')->fetchColumn() === $fisSayOnce
    && (int)$db->query('SELECT COUNT(*) FROM stok_hareketler')->fetchColumn() === $harSayOnce, $rSil2['govde']);

echo "\n=== 7. Süzgeçler, sütun tercihi ve çıktılar ===\n";
$rBas = get('stok_giris_fisleri.php', ['bas' => '2026-01-01']);
ok('Başlangıç Tarihi (2026-01-01) eski 2025 fişini (5001) gizler, 2026 fişlerini gösterir', !str_contains($rBas['govde'], 'data-sebo-ref="5001"') && str_contains($rBas['govde'], 'data-id="' . $FB['cari_alis'] . '"'));
$rBul = get('stok_giris_fisleri.php', ['k' => ['cari_unvan' => 'icerir:ESKİ TARIM']]);
ok('Bul sütun süzgeci (cari_unvan içerir) doğru eşler ve süzgeç çipi çıkar', str_contains($rBul['govde'], 'data-sebo-ref="5001"') && str_contains($rBul['govde'], 'pf-filtre-chip'));
$rTer1 = post(['islem' => 'tercih_kaydet', 'anahtar' => 'stok_giris_fisleri.tablo', 'deger' => json_encode(['genislik' => ['plaka' => 140], 'sira' => ['belge_no', 'tarih'], 'gizli' => ['seri']])]);
$rTer2 = post(['islem' => 'tercih_kaydet', 'anahtar' => 'palet_fisleri.tablo', 'deger' => '{}']);
ok('tercih_kaydet: stok_giris_fisleri.tablo kaydeder, yabancı anahtarı (palet_fisleri.tablo) reddeder', !empty(js($rTer1)['ok']) && empty(js($rTer2)['ok']));
$rYazL = get('stok_giris_fisleri.php', ['cikti' => 'liste']);
$rCsv = get('stok_giris_fisleri.php', ['cikti' => 'csv']);
$rXlsx = get('stok_giris_fisleri.php', ['cikti' => 'xlsx']);
ok('çıktılar: Yazdır (HTML), CSV ve XLSX (PK zip) hatasız üretilir',
    $rYazL['kod'] === 200 && str_contains($rYazL['govde'], 'window.print()')
    && $rCsv['kod'] === 200 && str_contains($rCsv['govde'], 'Belge No')
    && $rXlsx['kod'] === 200 && str_starts_with($rXlsx['govde'], 'PK'));

echo "\n=== 8. PR #1174 Madde 2: SEBO durum şeridi, düğmeler (form dışında) ve liste durum rozeti ===\n";
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'stok_giris_oto' => '1', 'stok_giris_bas' => '2026-12-01'], 1);
$rGid = post(['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-26', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'SEBO-ERR-1', 'aciklama' => 'SEBO hata testi',
    'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['100'], 'birim' => ['kg'], 'birim_fiyat' => ['10'], 'kdv_orani' => ['1'], 'yon' => ['G']]);
$gidId = (int)(js($rGid)['id'] ?? 0);
// 8a: durum='gidiyor' + GONDERIM_HATASI → "SEBO'ya yazılamadı" + "Yeniden dene" + listede rozet
$db->prepare('DELETE FROM sebo_stok_giris_bag WHERE fis_id = ?')->execute([$gidId]);
$db->prepare("INSERT INTO sebo_stok_giris_bag (sebo_ref, fis_id, durum, belge_no, neden, created_at) VALUES (NULL, ?, 'gidiyor', NULL, '', ?)")
    ->execute([$gidId, $now]);
$db->prepare("INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, son_mesaj, gonderen_id, gonderim_zamani, created_at) VALUES ('stok_giris', ?, ?, 1, ?, ?, 1, ?, ?)")
    ->execute([-$gidId, SeboKayitDurumu::GONDERIM_HATASI, json_encode(['islem' => 'yeni']), 'Bağlantı zaman aşımı', $now, $now]);

$rListErr = get('stok_giris_fisleri.php');
ok('sorunlu fişin satırında listede SEBO durum rozeti ("SEBO\'ya yazılamadı") görünür',
    str_contains($rListErr['govde'], 'data-id="' . $gidId . '"')
    && (bool)preg_match('/data-id="' . $gidId . '"[\s\S]{0,600}sg-rozet--sebo-uyari">SEBO&#039;ya yazılamadı<\/span>/', $rListErr['govde']));

$rDuzErr = get('stok_giris_fisleri.php', ['duzelt' => (string)$gidId]);
$gErr = $rDuzErr['govde'];
preg_match('/<form\b[^>]*id="sgFisForm"[^>]*>([\s\S]*?)<\/form>/', $gErr, $mForm);
$icForm = $mForm[1] ?? '';
ok('düzeltme penceresinde SEBO\'ya yazılamadı uyarısı, neden ve "Yeniden dene" düğmesi görünür; form içi form YOK',
    $rDuzErr['kod'] === 200 && uyari_yok($rDuzErr)
    && str_contains($gErr, 'sebo-kart-durum--hata') && str_contains($gErr, 'SEBO&#039;ya yazılamadı')
    && str_contains($gErr, 'Bağlantı zaman aşımı') && str_contains($gErr, 'action="sebo_stok_giris_kaydet.php"')
    && str_contains($gErr, '>Yeniden dene</button>')
    && $icForm !== '' && !str_contains($icForm, '<form'));

$rOkuErr = get('stok_giris_fisleri.php', ['id' => (string)$gidId]);
ok('okuma penceresinde de SEBO\'ya yazılamadı uyarısı ve "Yeniden dene" düğmesi görünür',
    str_contains($rOkuErr['govde'], 'sebo-kart-durum--hata') && str_contains($rOkuErr['govde'], '>Yeniden dene</button>'));

// 8b: durum='duzelt' → "SEBO'daki hâline dön" + "Yeniden dene" (ikisi de fiş formunun DIŞINDA)
$db->prepare("UPDATE sebo_stok_giris_bag SET sebo_ref = 5088, durum = 'duzelt', belge_no = 888 WHERE fis_id = ?")->execute([$gidId]);
$rDuzGeri = get('stok_giris_fisleri.php', ['duzelt' => (string)$gidId]);
$gGeri = $rDuzGeri['govde'];
preg_match('/<form\b[^>]*id="sgFisForm"[^>]*>([\s\S]*?)<\/form>/', $gGeri, $mForm2);
ok('durum=duzelt iken "SEBO\'daki hâline dön" ve "Yeniden dene" düğmeleri görünür, fiş formunun dışındadır',
    str_contains($gGeri, '>SEBO&#039;daki hâline dön</button>') && str_contains($gGeri, '>Yeniden dene</button>')
    && ($mForm2[1] ?? '') !== '' && !str_contains($mForm2[1], '<form'));

// 8c: durum='esit' + iptal hatası → "Tamam" düğmesi (fiş formunun DIŞINDA)
$db->prepare("UPDATE sebo_stok_giris_bag SET durum = 'esit' WHERE fis_id = ?")->execute([$gidId]);
$db->prepare("INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, son_mesaj, gonderen_id, gonderim_zamani, created_at) VALUES ('stok_giris', 5088, ?, 1, ?, ?, 1, ?, ?)")
    ->execute([SeboKayitDurumu::GONDERIM_HATASI, json_encode(['islem' => 'iptal']), 'İptal reddedildi', $now, $now]);
$rTamam = get('stok_giris_fisleri.php', ['duzelt' => (string)$gidId]);
$gTamam = $rTamam['govde'];
preg_match('/<form\b[^>]*id="sgFisForm"[^>]*>([\s\S]*?)<\/form>/', $gTamam, $mForm3);
ok('iptal hatasında "Tamam" düğmesi görünür ve fiş formunun dışındadır',
    str_contains($gTamam, '>Tamam</button>') && str_contains($gTamam, 'İptal reddedildi')
    && ($mForm3[1] ?? '') !== '' && !str_contains($mForm3[1], '<form'));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '0', 'stok_giris_oto' => '0', 'stok_giris_bas' => '2026-12-01'], 1);

echo "\n=== 9. PR #1174 Madde 3: SEBO ayna fişlerinde depo yetkisi (liste + ?sebo= + ?cikti=fis&sebo=) ===\n";
foreach ([['MRK', 'Merkez Depo'], ['SUB', 'Şube Depo']] as [$dKod, $dAd]) {
    $stD = $db->prepare('SELECT id FROM depolar WHERE ad = ?');
    $stD->execute([$dAd]);
    if (!$stD->fetchColumn()) $db->prepare('INSERT INTO depolar (kod, ad, ad_anahtar, created_at) VALUES (?, ?, ?, ?)')->execute([$dKod, $dAd, cari_fold($dAd), $now]);
}
$depIdMap = [];
foreach ($db->query('SELECT id, ad FROM depolar')->fetchAll(PDO::FETCH_ASSOC) as $dr) $depIdMap[(string)$dr['ad']] = (int)$dr['id'];
$db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, kod, ad, pasif, ilk_gorulme, son_gorulme) VALUES ('sube', '2', 'SUB', 'ŞUBE', 0, ?, ?)")
    ->execute([$now, $now]);
$db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, created_at) VALUES ('sube', '1', 'depolar', ?, ?), ('sube', '2', 'depolar', ?, ?)")
    ->execute([$depIdMap['Merkez Depo'], $now, $depIdMap['Şube Depo'], $now]);
$db->prepare("INSERT INTO sebo_stok_giris_fisleri (sebo_ref, tarih, belge_no, sayfa, fatura_tipi, cari_ref, fatura_toplami, belge_toplami, aciklama, sube_ref, iptal, silindi, ozet_hash) VALUES
    (5011, '2025-11-11', 89, 1, 1, 701, 1500.00, 1500.00, 'ŞUBE DEPO SEBO FİŞİ', 2, 0, 0, 'h5011'),
    (5012, '2025-11-12', 90, 1, 1, 701, 2500.00, 2500.00, 'EŞLENMEMİŞ ŞUBE FİŞİ', 99, 0, 0, 'h5012')")
    ->execute();

$depoOturum = ['depolar' => ['Merkez Depo'], 'aktif_depo' => 'Merkez Depo'];
$rDepListe = get('stok_giris_fisleri.php', [], $depoOturum);
ok('depo kısıtlı kullanıcı listede yalnız kendi şubesinin SEBO fişini (5001) görür; başka depo (5011) ve eşlenmemiş şube (5012) GİZLİ',
    str_contains($rDepListe['govde'], 'data-sebo-ref="5001"')
    && !str_contains($rDepListe['govde'], 'data-sebo-ref="5011"')
    && !str_contains($rDepListe['govde'], 'data-sebo-ref="5012"'));

$rDepIzin = get('stok_giris_fisleri.php', ['sebo' => '5001'], $depoOturum);
$rDepYasak1 = get('stok_giris_fisleri.php', ['sebo' => '5011'], $depoOturum);
$rDepYasak2 = get('stok_giris_fisleri.php', ['sebo' => '5012'], $depoOturum);
$rDepYaz1 = get('stok_giris_fisleri.php', ['cikti' => 'fis', 'sebo' => '5011'], $depoOturum);
$rDepYaz2 = get('stok_giris_fisleri.php', ['cikti' => 'fis', 'sebo' => '5012'], $depoOturum);
ok('?sebo= ve ?cikti=fis&sebo= depo yetkisini denetler: kendi deposu açılır, başka depo ve eşlenmemiş şube engellenir',
    str_contains($rDepIzin['govde'], 'ESKI-IRS-88')
    && str_contains($rDepYasak1['govde'], 'Bu SEBO fişi bulunamadı.') && !str_contains($rDepYasak1['govde'], 'ŞUBE DEPO SEBO FİŞİ')
    && str_contains($rDepYasak2['govde'], 'Bu SEBO fişi bulunamadı.') && !str_contains($rDepYasak2['govde'], 'EŞLENMEMİŞ ŞUBE FİŞİ')
    && $rDepYaz1['kod'] === 404 && !str_contains($rDepYaz1['govde'], 'ŞUBE DEPO SEBO FİŞİ')
    && $rDepYaz2['kod'] === 404 && !str_contains($rDepYaz2['govde'], 'EŞLENMEMİŞ ŞUBE FİŞİ'));

echo "\n=== 10. PR #1174 Madde 4 ve 5: Ortada boş satır hizası + SEBO açıkken satır kimliğiyle taşıma ===\n";
// Madde 4: 3 satır gönder, 1. satır (indis 1) tamamen boş → Parça/Marka kaymadan satır 0 ve 1'e oturmalı!
$rBos = post(['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-26', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'BOS-1', 'aciklama' => 'Ortada boş satır',
    'kart_id' => [(string)$K['Domates (Salkım)'], '', (string)$K['Biber (Dolmalık)']],
    'kart_ara' => ['', '', ''],
    'miktar' => ['100', '', '200'],
    'birim' => ['kg', '', 'kg'],
    'birim_fiyat' => ['10', '', '15'],
    'kdv_orani' => ['1', '0', '1'],
    'yon' => ['G', 'G', 'G'],
    'ek_parca' => ['10', '', '45'],
    'ek_marka' => ['ilk', '', 'ikinci']]);
$bosId = (int)(js($rBos)['id'] ?? 0);
$bosFis = $bosId > 0 ? stok_fis_oku($db, $bosId) : null;
$bosKay = $bosId > 0 ? sgk_oku($db, $bosId) : null;
ok('Madde 4: ortada boş satır varken Parça/Marka kaymaz (indis 0 = 10/İLK, indis 1 = 45/İKİNCİ, satir_id eşli)',
    $bosFis !== null && count($bosFis['satirlar']) === 2 && $bosKay !== null && count($bosKay['icerik']['s']) === 2
    && ($bosKay['icerik']['s'][0]['parca'] ?? '') === '10.000' && ($bosKay['icerik']['s'][0]['marka'] ?? '') === 'İLK'
    && (int)($bosKay['icerik']['s'][0]['satir_id'] ?? 0) === (int)$bosFis['satirlar'][0]['id']
    && ($bosKay['icerik']['s'][1]['parca'] ?? '') === '45.000' && ($bosKay['icerik']['s'][1]['marka'] ?? '') === 'İKİNCİ'
    && (int)($bosKay['icerik']['s'][1]['satir_id'] ?? 0) === (int)$bosFis['satirlar'][1]['id'],
    json_encode($bosKay['icerik']['s'] ?? null, JSON_UNESCAPED_UNICODE));

// Madde 5: SEBO eşitlemesi açıkken satır silinirse ya da sırası değişirse Parça/Marka SATIR KİMLİĞİYLE taşınır!
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'stok_giris_oto' => '1', 'stok_giris_bas' => '2026-12-01'], 1);
$s0Id = (int)$bosFis['satirlar'][0]['id'];
$s1Id = (int)$bosFis['satirlar'][1]['id'];
// 5a: Sırayı ters çevir: [Biber ($s1Id), Domates ($s0Id)] → Biber 45/İKİNCİ, Domates 10/İLK kalmalı
$rTers = post(['islem' => 'fis_duzelt', 'tur' => 'giris', 'id' => (string)$bosId, 'tarih' => '2026-12-26', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'BOS-1', 'aciklama' => 'Sıra değişti',
    'ek_satir_id' => [(string)$s1Id, (string)$s0Id],
    'kart_id' => [(string)$K['Biber (Dolmalık)'], (string)$K['Domates (Salkım)']],
    'miktar' => ['200', '100'], 'birim' => ['kg', 'kg'], 'birim_fiyat' => ['15', '10'], 'kdv_orani' => ['1', '1'], 'yon' => ['G', 'G']]);
$tersId = (int)(js($rTers)['id'] ?? 0);
$tersFis = $tersId > 0 ? stok_fis_oku($db, $tersId) : null;
$tersKay = $tersId > 0 ? sgk_oku($db, $tersId) : null;
ok('Madde 5a: SEBO açıkken satır sırası değişince Parça/Marka kendi satırıyla taşınır (Biber=45/İKİNCİ, Domates=10/İLK)',
    $tersKay !== null && ($tersKay['icerik']['s'][0]['parca'] ?? '') === '45.000' && ($tersKay['icerik']['s'][0]['marka'] ?? '') === 'İKİNCİ'
    && ($tersKay['icerik']['s'][1]['parca'] ?? '') === '10.000' && ($tersKay['icerik']['s'][1]['marka'] ?? '') === 'İLK',
    json_encode($tersKay['icerik']['s'] ?? null, JSON_UNESCAPED_UNICODE));

// 5b: İlk satırı (Biber) sil, yalnız Domates'i tut + yeni 3. kart satırı ekle → Domates 10/İLK korur, yeni satır BOŞ kalır!
$domSatId = (int)$tersFis['satirlar'][1]['id'];
$ucuncuKart = (int)array_values(array_diff($K, [$K['Domates (Salkım)'], $K['Biber (Dolmalık)']]))[0];
$rSilSat = post(['islem' => 'fis_duzelt', 'tur' => 'giris', 'id' => (string)$tersId, 'tarih' => '2026-12-26', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'BOS-1', 'aciklama' => 'Satır silindi ve yeni eklendi',
    'ek_satir_id' => [(string)$domSatId, ''],
    'kart_id' => [(string)$K['Domates (Salkım)'], (string)$ucuncuKart],
    'miktar' => ['100', '50'], 'birim' => ['kg', 'kg'], 'birim_fiyat' => ['10', '12'], 'kdv_orani' => ['1', '1'], 'yon' => ['G', 'G']]);
$silSatId = (int)(js($rSilSat)['id'] ?? 0);
$silSatKay = $silSatId > 0 ? sgk_oku($db, $silSatId) : null;
ok('Madde 5b: SEBO açıkken satır silinip yeni satır eklenince Domates 10/İLK korur, yeni satır silinen satırın Parça/Marka değerini ALMAZ',
    $silSatKay !== null && ($silSatKay['icerik']['s'][0]['parca'] ?? '') === '10.000' && ($silSatKay['icerik']['s'][0]['marka'] ?? '') === 'İLK'
    && ($silSatKay['icerik']['s'][1] ?? []) === [],
    json_encode($silSatKay['icerik']['s'] ?? null, JSON_UNESCAPED_UNICODE));
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '0', 'stok_giris_oto' => '0', 'stok_giris_bas' => '2026-12-01'], 1);

echo "\n=== 11. PR #1174 Madde 6: Ek bilgi kaydı hata verirse fiş kaydedildi uyarısı ===\n";
$db->exec("CREATE TRIGGER test_sgk_ek_hata BEFORE INSERT ON stok_giris_kayitlari BEGIN SELECT RAISE(ABORT, 'simule_ek_hata'); END;");
$rEkFail = post(['islem' => 'fis_kaydet', 'tur' => 'giris', 'tarih' => '2026-12-26', 'depo' => 'Merkez Depo', 'neden_id' => $nedenAlis,
    'cari_id' => (string)$C['Örnek Tarım Ltd.'], 'para_birimi' => 'TRY', 'evrak_no' => 'EK-FAIL-1', 'aciklama' => 'Ek hata testi',
    'ek_plaka' => '07ERR99',
    'kart_id' => [(string)$K['Domates (Salkım)']], 'miktar' => ['100'], 'birim' => ['kg'], 'birim_fiyat' => ['10'], 'kdv_orani' => ['1'], 'yon' => ['G']]);
$db->exec('DROP TRIGGER IF EXISTS test_sgk_ek_hata');
$jEkFail = js($rEkFail);
ok('Madde 6: ek bilgi kaydı hata verirse fiş kaydedilir (ok=true) ve "Fiş kaydedildi, ek bilgiler kaydedilemedi" mesajı döner',
    $rEkFail['kod'] === 200 && !empty($jEkFail['ok']) && (int)($jEkFail['id'] ?? 0) > 0
    && stok_fis_oku($db, (int)$jEkFail['id']) !== null
    && ($jEkFail['mesaj'] ?? '') === 'Fiş kaydedildi, ek bilgiler kaydedilemedi',
    $rEkFail['govde']);

echo "\n=== 12. PR #1174 Madde 1: assets/stok-giris.js kartCoz() — kayıtlı KDV korunur, ürün değişince birim+KDV güncellenir ===\n";
$jsTest = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const kod = fs.readFileSync(process.argv[2], 'utf8');
let focusedName = '';
let requestSubmitCount = 0;
function mkEl(tag, attrs = {}) {
  const listeners = {};
  const el = {
    tagName: tag.toUpperCase(),
    attrs: { ...attrs },
    value: attrs.value ?? '',
    name: attrs.name ?? '',
    id: attrs.id ?? '',
    type: attrs.type ?? (tag.toLowerCase() === 'input' ? 'text' : ''),
    hidden: false,
    disabled: false,
    textContent: '',
    style: {},
    classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
    children: [],
    parentNode: null,
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; },
    setAttribute(k, v) { this.attrs[k] = String(v); },
    removeAttribute(k) { delete this.attrs[k]; },
    hasAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k); },
    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
    dispatch(ev, target, extra = {}) {
      const e = { type: ev, target: target || this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra };
      (listeners[ev] || []).forEach(fn => fn(e));
      return e;
    },
    focus() { focusedName = this.name || this.id; },
    select() {},
    requestSubmit() { requestSubmitCount++; },
    matches(sel) {
      if (sel.includes('select') && this.tagName === 'SELECT') return true;
      if (sel.includes('input') && this.tagName === 'INPUT' && this.type !== 'hidden' && this.type !== 'submit' && this.type !== 'button' && this.type !== 'checkbox' && this.type !== 'radio') return true;
      return false;
    },
    getBoundingClientRect() { return { top: 0 }; },
    contains() { return false; },
    closest(sel) {
      let cur = this;
      while (cur) {
        if ((sel === 'tr' || sel === '#sgSatirGovde tr') && cur.tagName === 'TR') return cur;
        if (sel === '#sgSatirGovde' && cur.id === 'sgSatirGovde') return cur;
        if (sel.startsWith('[') && sel.endsWith(']') && cur.hasAttribute(sel.slice(1, -1))) return cur;
        cur = cur.parentNode;
      }
      return null;
    },
    querySelector(sel) { return this.querySelectorAll(sel)[0] || null; },
    querySelectorAll(sel) {
      const out = [];
      const walk = node => {
        for (const c of (node.children || [])) {
          let m = false;
          if (sel === '#sgDetay') m = c.id === 'sgDetay';
          else if (sel === 'form.sg-form-kok') m = c.tagName === 'FORM' && c.attrs.class && c.attrs.class.includes('sg-form-kok');
          else if (sel === '#sgFormVeri') m = c.id === 'sgFormVeri';
          else if (sel === '#sgSatirGovde') m = c.id === 'sgSatirGovde';
          else if (sel.includes('input:not([type=hidden])')) m = (c.tagName === 'INPUT' && c.type !== 'hidden' && c.type !== 'radio' && c.type !== 'checkbox') || c.tagName === 'SELECT';
          else if (sel === 'input[name="kart_ara[]"]') m = c.tagName === 'INPUT' && c.name === 'kart_ara[]';
          else if (sel === 'input[name="kart_id[]"]') m = c.tagName === 'INPUT' && c.name === 'kart_id[]';
          else if (sel === 'input[name="birim[]"]') m = c.tagName === 'INPUT' && c.name === 'birim[]';
          else if (sel === 'select[name="kdv_orani[]"]') m = c.tagName === 'SELECT' && c.name === 'kdv_orani[]';
          else if (sel === 'input[name="miktar[]"]') m = c.tagName === 'INPUT' && c.name === 'miktar[]';
          else if (sel === 'input[name="birim_fiyat[]"]') m = c.tagName === 'INPUT' && c.name === 'birim_fiyat[]';
          else if (sel === '[data-sg-govde]') m = c.hasAttribute('data-sg-govde');
          else if (sel === '.sg-pencere') m = (c.attrs.class || '').includes('sg-pencere');
          else if (sel === '.pm-close') m = (c.attrs.class || '').includes('pm-close');
          if (m) out.push(c);
          walk(c);
        }
      };
      walk(this);
      return out;
    },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; },
  };
  return el;
}

const sayfa = mkEl('section', { id: 'sgPage' });
const liste = mkEl('table', { id: 'sgListe' });
const listeKol = mkEl('div', { id: 'sgListeKol' });
const tabloKap = mkEl('div', { id: 'sgTabloKap' });
const pencere = mkEl('div', { id: 'sgPencere' });
const kutu = mkEl('div', { class: 'sg-pencere' });
const govde = mkEl('div', { 'data-sg-govde': '' });
const carpi = mkEl('a', { class: 'pm-close' });
const detay = mkEl('div', { id: 'sgDetay', 'data-baslik': 'Düzelt' });
const form = mkEl('form', { id: 'sgFisForm', class: 'sg-detay sg-form-kok' });
const veriEl = mkEl('script', { id: 'sgFormVeri' });
veriEl.textContent = JSON.stringify({
  cariler: [],
  kartlar: [
    { id: 1, etiket: 'STK-0001 — DOMATES', kod: 'STK-0001', ad: 'DOMATES', birim: 'kg', kdv: 20 },
    { id: 2, etiket: 'STK-0002 — KOLİ', kod: 'STK-0002', ad: 'KOLİ', birim: 'adet', kdv: 1 },
  ],
  pb: 'TRY',
});
const tbody = mkEl('tbody', { id: 'sgSatirGovde' });
const tr = mkEl('tr', { 'aria-selected': 'true' });
const hid = mkEl('input', { name: 'kart_id[]', value: '1', type: 'hidden' });
const ara = mkEl('input', { name: 'kart_ara[]', value: 'STK-0001 — DOMATES' });
const mik = mkEl('input', { name: 'miktar[]', value: '100' });
const bir = mkEl('input', { name: 'birim[]', value: 'kg' });
const fiy = mkEl('input', { name: 'birim_fiyat[]', value: '10' });
const kdv = mkEl('select', { name: 'kdv_orani[]', value: '0' }); // kayıtlı KDV %0 (kart %20!)
[hid, ara, mik, bir, fiy, kdv].forEach(c => tr.appendChild(c));
tbody.appendChild(tr);
tbody.rows = [tr];
form.appendChild(veriEl);
form.appendChild(tbody);
detay.appendChild(form);
govde.appendChild(detay);
pencere.appendChild(kutu);
pencere.appendChild(govde);
pencere.appendChild(carpi);

const byId = { sgPage: sayfa, sgListe: liste, sgListeKol: listeKol, sgTabloKap: tabloKap, sgPencere: pencere, sgDetay: detay };
let fetchCalled = 0;
const ctx = {
  document: {
    getElementById: id => byId[id] || null,
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener() {},
    body: { classList: { add() {}, remove() {} } },
    hidden: false,
  },
  window: { innerHeight: 800, addEventListener() {}, confirm: () => true, alert() {} },
  matchMedia: () => ({ matches: true }),
  sessionStorage: { getItem: () => null, setItem() {} },
  FormData: function () {},
  fetch: () => { fetchCalled++; return Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, hata: 'stop' }) }); },
  setTimeout, clearTimeout,
};
ctx.window.document = ctx.document;
vm.runInNewContext(kod, ctx);

// 1) Düzelt/Çoğalt: ürünü değiştirmeden submit → kayıtlı KDV (%0) kart KDV'si (%20) ile EZİLMEMELİ!
form.dispatch('submit', form);
const kdvSubmitSonra = kdv.value;
const birimSubmitSonra = bir.value;

// 2) Kullanıcı satırın ürününü değiştirir (DOMATES kg %20 → KOLİ adet %1) → HEM birim HEM KDV yeni karttan gelmeli!
ara.value = 'STK-0002 — KOLİ';
form.dispatch('change', ara);
const birimDegisSonra = bir.value;
const kdvDegisSonra = kdv.value;
const idDegisSonra = hid.value;

// 3) Kullanıcı KDV'yi elle %0 yapıp tekrar submit ederse %0 korunmalı!
kdv.value = '0';
form.dispatch('submit', form);
const kdvElleSonra = kdv.value;

// 4) Miktar kutusunda Enter → form gönderilmez (defaultPrevented=true, fetchCalled artmaz), odak sonraki kutuya (birim[]) geçer!
const evEnter = form.dispatch('keydown', mik, { key: 'Enter' });
const enterEngellendi = evEnter.defaultPrevented;
const enterSonrakiOdak = focusedName;
const enterSonraFetch = fetchCalled;

// 5) Ctrl+S → requestSubmit çağrılır!
const evCtrlS = form.dispatch('keydown', mik, { key: 's', ctrlKey: true });
const ctrlSSubmit = evCtrlS.defaultPrevented && requestSubmitCount === 1;

console.log(JSON.stringify({ fetchCalled, kdvSubmitSonra, birimSubmitSonra, birimDegisSonra, kdvDegisSonra, idDegisSonra, kdvElleSonra, enterEngellendi, enterSonrakiOdak, enterSonraFetch, ctrlSSubmit }));
JS;
$tmpJs = tempnam(sys_get_temp_dir(), 'sg_kartcoz_') . '.js';
file_put_contents($tmpJs, $jsTest);
$jsOut = shell_exec('node ' . escapeshellarg($tmpJs) . ' ' . escapeshellarg(dirname(__DIR__) . '/assets/stok-giris.js') . ' 2>&1');
@unlink($tmpJs);
$jr = json_decode(trim((string)$jsOut), true);
ok('Madde 1 (JS kartCoz): submitte kayıtlı KDV (%0) kart oranı (%20) ile ezilmez; ürün değişince birim (kg→adet) ve KDV (%0→%1) birlikte güncellenir',
    is_array($jr) && ($jr['fetchCalled'] ?? 0) === 2
    && ($jr['kdvSubmitSonra'] ?? '') === '0' && ($jr['birimSubmitSonra'] ?? '') === 'kg'
    && ($jr['idDegisSonra'] ?? '') === '2' && ($jr['birimDegisSonra'] ?? '') === 'adet' && ($jr['kdvDegisSonra'] ?? '') === '1'
    && ($jr['kdvElleSonra'] ?? '') === '0',
    (string)$jsOut);
ok('Enter / Ctrl+S (JS): Miktar kutusunda Enter formu göndermez ve odağı Birimi kutusuna taşır; Ctrl+S kaydeder',
    is_array($jr) && !empty($jr['enterEngellendi']) && ($jr['enterSonrakiOdak'] ?? '') === 'birim[]'
    && ($jr['enterSonraFetch'] ?? -1) === 2 && !empty($jr['ctrlSSubmit']),
    (string)$jsOut);

siparis_test_bitir();
