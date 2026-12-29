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

siparis_test_bitir();
