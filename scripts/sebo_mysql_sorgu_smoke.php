<?php
// =========================================================
// scripts/sebo_mysql_sorgu_smoke.php — SEBO ayna ekranlarının liste/rapor sorguları GERÇEK MySQL/MariaDB'de (SQLite'ta ATLANIR)
//   ASYA_TEST_MYSQL_DSN='mysql:host=127.0.0.1;dbname=asya_test;charset=utf8mb4' ASYA_TEST_MYSQL_USER=… ASYA_TEST_MYSQL_PASS=… \
//     php scripts/sebo_mysql_sorgu_smoke.php
// Neden: SQLite testleri iki canlı hatayı göremedi (SEBO Cari Hareketleri "Beklenmeyen bir hata"):
//   1) ifadeyle gruplama (GROUP BY CASE …) — ONLY_FULL_GROUP_BY'da 1055;
//   2) CAST(ref AS CHAR) bağlantı harf düzeniyle (collation) gelir, tablonunkiyle karşılaşınca 1267 "Illegal mix of collations".
// Bağlantı bilerek tablolardan FARKLI harf düzeninde (utf8mb4_general_ci; tablolar utf8mb4_unicode_ci) ve katı sql_mode'da çalışır.
// =========================================================
declare(strict_types=1);
$dsn  = (string)(getenv('ASYA_TEST_MYSQL_DSN') ?: '');
$user = (string)(getenv('ASYA_TEST_MYSQL_USER') ?: 'root');
$pass = (string)(getenv('ASYA_TEST_MYSQL_PASS') ?: '');
if ($dsn === '' || !str_starts_with($dsn, 'mysql:')) { echo "ATLANDI (ASYA_TEST_MYSQL_DSN yok)\n"; exit(getenv('TEST_ATLAMA_HATA') === '1' ? 1 : 0); }

$ROOT = dirname(__DIR__);
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_general_ci");
chdir($ROOT);
require_once $ROOT . '/config/sebo_kopru_core.php';
foreach (glob($ROOT . '/config/sebo_*core.php') as $f) require_once $f;
require_once $ROOT . '/config/sebo_kopru_sema.php';

$gecti = 0; $kaldi = 0;
function ok(string $ad, bool $kosul = true, string $ek = ''): void { global $gecti, $kaldi; if ($kosul) { $gecti++; echo "  ✓ $ad\n"; } else { $kaldi++; echo "  ✗ $ad $ek\n"; } }

// Şema (CREATE IF NOT EXISTS; migrate_mysql_smoke kurduysa dokunmaz)
$semalar = ['sebo_kopru_tablolar', 'sebo_palet_tablolar', 'sebo_yukleme_tablolar', 'sebo_fatura_tablolar', 'sebo_alis_tablolar', 'sebo_stok_giris_tablolar',
    'sebo_satis_tablolar', 'sebo_ek_ayna_tablolar', 'sebo_kasa_tablolar', 'sebo_cari_hareket_tablolar', 'sebo_hazirlik_tablolar', 'sebo_taslak_ek_tablolar', 'sebo_taslak_yukleme_tablolar', 'sebo_fatura_ek_tablolar', 'sebo_taslak_ek2_tablolar', 'fatura_alis_kayit_tablolar'];
foreach ($semalar as $fn) foreach ($fn() as $ddl) $pdo->exec($ddl);
foreach (sebo_pe_tablolar() + sebo_ye_tablolar() as $ddl) $pdo->exec($ddl);   // Yükleme Planları (SEBO görünümü) sorguları palet bağını okur

// Örnek veri: bir cari kartı + TL ve EUR hareket (iki para birimi ayrı bakiye)
$pdo->exec("DELETE FROM sebo_cari_hareketleri WHERE sebo_ref IN (990001, 990002, 990003)");
$pdo->exec("DELETE FROM sebo_kartlar WHERE tur = 'cari' AND sebo_anahtar = '99005'");
$pdo->exec("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('cari', '99005', 99005, 'MYS-01', 'MYSQL DENEME CARİ')");
$pdo->exec("INSERT INTO sebo_cari_hareketleri (sebo_ref, belge_tipi, cari_ref, tarih, borc, alacak, dov_kodu) VALUES
    (990001, 'AF', 99005, '2026-01-05', 100, 0, ''), (990002, 'KF', 99005, '2026-02-05', 0, 40, 'TL'), (990003, 'İF', 99005, '2026-02-10', 0, 25, 'EUR')");

$cagir = static function (string $ad, callable $c) { try { $r = $c(); ok($ad); return $r; } catch (Throwable $e) { ok($ad, false, '→ ' . $e->getMessage()); return null; } };
$getler = ['boş süzgeç' => [], 'arama' => ['ara' => 'DENEME'], 'tüm süzgeçler' => ['ara' => 'MYS', 'pb' => 'EUR', 'sifir' => '1', 'bas' => '2026-01-01', 'bit' => '2026-12-31', 'durum' => 'EUR']];
foreach ($getler as $ad => $g) {
    echo "— $ad\n";
    $cagir("cari bakiyeleri ($ad)", fn() => sebo_cari_bakiyeler($pdo, sebo_cari_bakiye_suzgec($g)));
    $cagir("cari ekstre ($ad)", fn() => sebo_cari_ekstre($pdo, ['cari' => 99005] + sebo_cari_ekstre_suzgec($g)));
    foreach (['alis', 'stok_giris', 'satis'] as $t) $cagir("$t listesi ($ad)", fn() => sebo_alis_liste($pdo, sebo_alis_suzgec($g), $t));
    $cagir("ihracat faturaları ($ad)", fn() => sebo_fatura_liste($pdo, sebo_fatura_suzgec($g)));
    $cagir("kasa fişleri ($ad)", fn() => sebo_kasa_liste($pdo, sebo_kasa_suzgec($g)));
    $cagir("palet fişleri ($ad)", fn() => sebo_palet_liste($pdo, sebo_palet_suzgec($g)));
    $cagir("araç yüklemeleri ($ad)", fn() => sebo_yukleme_liste($pdo, sebo_yukleme_suzgec($g)));
    $cagir("Yükleme Planları SEBO listesi ($ad)", fn() => sebo_ye_liste($pdo, sebo_ye_suzgec($pdo, $g + ['cari' => 'DENEME', 'belge' => '12', 'parti' => 'X', 'plaka' => '34'])));
    $cagir("Yükleme Planları SEBO listesi, süzgeçsiz ($ad)", fn() => sebo_ye_liste($pdo, sebo_ye_suzgec($pdo, $g)));
    $cagir("çek dekontu ($ad)", fn() => sebo_cek_liste($pdo, sebo_ek_suzgec($g)));
    $cagir("dövizli cari fişleri ($ad)", fn() => sebo_dovizli_liste($pdo, sebo_ek_suzgec($g)));
    foreach (['stok_donusum', 'transfer'] as $m) $cagir("$m ($ad)", fn() => sebo_ek_belge_liste($pdo, $m, sebo_ek_suzgec($g)));
}

foreach (stok_giris_sebo_tablolar() as $ddl) $pdo->exec($ddl);
$cagir('stok giriş fişi eşitleme sırası (v712)', fn() => sebo_sg_sira($pdo, 'stok_giris', '2026-01-01'));
$cagir('transfer fişi eşitleme sırası (v714)', fn() => sebo_sg_sira($pdo, 'transfer', '2026-01-01'));
$cagir('kasa fişi eşitleme sırası (v719)', fn() => sebo_sg_sira($pdo, 'kasa', '2026-01-01'));
// v751: alış faturası ek kolonları (ALTER) + köprüden ek alan kaydı; MySQL'de katı kipte
$r = $cagir('alış faturası ek kolonları eklenir', fn() => sebo_alis_ek_migrate($pdo));
ok('ek kolon eklemesi hatasız; ikinci çalıştırma "var"', !in_array('hata', array_column($r ?? [['durum' => 'hata']], 'durum'), true) && array_column(sebo_alis_ek_migrate($pdo), 'durum') === array_fill(0, 5, 'var') && sebo_alis_ek_hazir($pdo) && sebo_satis_ek_hazir($pdo) && sebo_cari_ilgi_hazir($pdo), json_encode($r, JSON_UNESCAPED_UNICODE));
$pdo->exec('DELETE FROM sebo_alis_faturalari WHERE sebo_ref = 990751'); $pdo->exec('DELETE FROM sebo_alis_fatura_detaylari WHERE belge_ref = 990751');
// v753: bağlı ödemeler (katı kip + ONLY_FULL_GROUP_BY)
foreach (['fatura_core', 'fatura_sebo_alis', 'fatura_alis_liste'] as $f) require_once $ROOT . "/config/$f.php";
$pdo->exec('DELETE FROM sebo_kasa_hareketleri WHERE sebo_ref = 990753'); $pdo->exec('DELETE FROM sebo_cari_hareketleri WHERE sebo_ref = 990753');
$pdo->exec("INSERT INTO sebo_kasa_hareketleri (sebo_ref, belge_tipi, kasa_ref, kasa_adi) VALUES (990753, 'KF', 9, 'DENEME BANKASI')");
$pdo->exec("INSERT INTO sebo_cari_hareketleri (sebo_ref, belge_tipi, belge_ref, borc, alacak, dov_kodu, ilgi_bt, ilgi_ref) VALUES (990753, 'KF', 990753, 40, 0, '', 'AF', 990751)");
$cagir('ek alanlı alış faturası kaydedilir', fn() => sebo_kopru_alis($pdo, ['satirlar' => [['ref' => 990751, 'tarih' => '2026-02-01', 'belge_no' => 751, 'cari_ref' => 99005, 'plaka' => '34 AB 751', 'navlun' => '1250.5000', 'sigorta' => 0, 'notlar' => 'ŞOFÖR NOTU ğüşiöç',
    'detay' => [['ref' => 9907511, 'satir_no' => 1, 'kar_orani' => '12.5', 'a_kunye' => '111']]]]]));
$o = $cagir('bağlı ödeme sorgusu', fn() => fal_satirlar($pdo, [['kaynak' => 'ayna', 'id' => 990751]]));
ok('bağlı ödeme bankaya yazılır', ($o[0]['d']['banka'] ?? null) === 4000 && $o[0]['d']['toplam_odeme'] === 4000, json_encode($o[0]['d'] ?? null, JSON_UNESCAPED_UNICODE));
ok('ek alanlar yazıldı', $pdo->query("SELECT CONCAT(f.plaka, '|', f.navlun, '|', f.sigorta, '|', f.notlar, '|', d.kar_orani, '|', d.a_kunye) FROM sebo_alis_faturalari f JOIN sebo_alis_fatura_detaylari d ON d.belge_ref = f.sebo_ref WHERE f.sebo_ref = 990751")->fetchColumn() === '34 AB 751|1250.5000|0.0000|ŞOFÖR NOTU ğüşiöç|12.5000|111');
// v750: Fatura › Alış Faturaları tek listesinin köprü aynası sorguları (süzgeç, satırlar)
require_once $ROOT . '/config/fatura_core.php';
require_once $ROOT . '/config/fatura_sebo_alis.php';
foreach (['boş' => [], 'arama' => ['ara' => 'DENEME'], 'rakam' => ['ara' => '99'], 'belge no' => ['belge' => '4101'], 'dolu' => ['tur' => 'alis_iade', 'durum' => 'gecerli', 'donem' => 'ozel', 'bas' => '2026-01-01', 'bit' => '2026-12-31', 'cari_id' => 1]] as $ad => $g) {
    $f = $g + ['ara' => '', 'tur' => '', 'durum' => 'tumu', 'donem' => 'tumu', 'bas' => '', 'bit' => '', 'sd' => '', 'cari_id' => 0, 'belge' => ''];
    $cagir("Alış Faturaları tek liste ($ad)", fn() => fsa_satirlar($pdo, array_map('intval', array_column(fsa_anahtarlar($pdo, $f), 'sebo_ref')) ?: [1]));
}
// v752: Alış Faturaları pencere kayıtları — yaz, aynı sürümle bir kez güncelle, oku, liste koşulu; geri alınır
require_once $ROOT . '/config/fatura_alis_liste.php';   // sayfadaki gibi: fatura_alis_kayit.php + fal_kullanicilar
$cagir('Alış Faturaları pencere kaydı yaz / güncelle / oku', function () use ($pdo) {
    $pdo->beginTransaction();
    try {
        $ic = ['b' => ['BELGE_NO' => 'ĞÜŞİ'], 's' => []];
        if (!fak_ayna_yaz($pdo, 990001, null, 'gecerli', $ic, 'x', 1)) throw new RuntimeException('yazılmadı');
        $k = fak_ayna_kayitlari($pdo, [990001])[990001];
        if (!fak_ayna_yaz($pdo, 990001, $k, 'gecerli', $ic, 'x', 1)) throw new RuntimeException('güncellenmedi');
        if (fak_ayna_yaz($pdo, 990001, $k, 'gecerli', $ic, 'x', 1)) throw new RuntimeException('eski sürüm yazıldı');
        fak_liste_ek($pdo, ['ara' => 'DENEME', 'cari_id' => 1]);
        fak_belge_kayitlari($pdo, [1]); fak_yeni_surum($pdo, 1);
        [$w, $prm] = fak_belge_kosul($pdo);
        $st = $pdo->prepare("SELECT COUNT(*) FROM fatura_belgeler b WHERE $w"); $st->execute($prm);
    } finally { $pdo->rollBack(); }
});
$cagir('Yükleme Planları ayrıntı', fn() => sebo_ye_satirlar($pdo, 1));
$cagir('yüklenen palet fişi kilidinin olması gereken kümesi', fn() => sebo_ye_olmasi_gereken($pdo));
$cagir('SEBO dışı eski kayıt sayısı', fn() => sebo_ye_eski_sayi($pdo));
// v676: eski Yükleme Planları ekranında araç yüklemesi başına SEBO satırı (birleşik sıralı sayfalama + depo süzgeci)
$cagir('Yükleme Planları SEBO + SEBO dışı satır anahtarları', fn() => sebo_ye_plan_anahtarlari($pdo, 50, 0, static fn(string $a, string $pfx): array => ['', []]));
$cagir('Yükleme Planları satır anahtarları, depo kısıtlı', fn() => sebo_ye_plan_anahtarlari($pdo, 50, 50, static fn(string $a, string $pfx): array => [
    " AND EXISTS (SELECT 1 FROM loading_pallets _udp WHERE _udp.loading_record_id = {$a}.id AND _udp.depo IN ({$pfx}0)) ", [$pfx . '0' => 'DENEME DEPO']]));
$cagir('Yükleme Planları SEBO satır ayrıntıları', fn() => sebo_ye_plan_satirlari($pdo, [1, 2]));

// v727: depo süzgeci (depo_sql_records / depo_sql_records_in) araç yüklemesi başlığında bağlı palet fişlerini okur; gerçek auth.php işlevleri MariaDB'de çalışır
require_once $ROOT . '/config/sebo_yukleme_kayit.php';
$GLOBALS['pdo_depo'] = $pdo; $GLOBALS['depo_izin'] = ['DEPO A', 'DEPO C']; $GLOBALS['depo_kati'] = false;
if (!function_exists('db')) { function db(): PDO { return $GLOBALS['pdo_depo']; } }
if (!function_exists('user_allowed_depots')) { function user_allowed_depots(?int $u = null): ?array { return $GLOBALS['depo_izin']; } }
if (!function_exists('role_current_depot_scope_restricted')) { function role_current_depot_scope_restricted(): bool { return $GLOBALS['depo_kati']; } }
$auth = str_replace("\r\n", "\n", (string)file_get_contents($ROOT . '/config/auth.php'));
foreach (['depo_sql_records', 'depo_sql_records_in'] as $ad) {
    $a = strpos($auth, 'function ' . $ad . '('); $z = strpos($auth, "\n}\n", (int)$a);
    if ($a !== false && $z !== false && !function_exists($ad)) eval(substr($auth, $a, $z - $a + 3));
}
$pdo->exec('CREATE TABLE IF NOT EXISTS loading_records (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(20) NOT NULL DEFAULT \'yukleme\') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$pdo->exec('CREATE TABLE IF NOT EXISTS loading_pallets (id INT AUTO_INCREMENT PRIMARY KEY, loading_record_id INT NOT NULL, depo VARCHAR(150) DEFAULT \'\') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$temizle = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM `' . YY_PALET . '` WHERE yukleme_record_id BETWEEN 990001 AND 990009');
    $pdo->exec('DELETE FROM `' . SYK_TABLO . '` WHERE sebo_ref BETWEEN 990001 AND 990009');
    $pdo->exec('DELETE FROM sebo_yukleme_detaylari WHERE sebo_ref BETWEEN 990001 AND 990009');
    $pdo->exec('DELETE FROM sebo_yukleme_fisleri WHERE sebo_ref BETWEEN 990001 AND 990009');
    $pdo->exec('DELETE FROM sebo_palet_bag WHERE sebo_ref BETWEEN 990001 AND 990009');
    $pdo->exec('DELETE FROM loading_pallets WHERE loading_record_id BETWEEN 990001 AND 990009');
    $pdo->exec('DELETE FROM loading_records WHERE id BETWEEN 990001 AND 990009');
};
$cagir('depo süzgeci: bizde açılan ve SEBO araç yüklemesi başlıkları (MariaDB)', function () use ($pdo, $temizle) {
    foreach (yy_tablolar() as $ddl) $pdo->exec($ddl);
    $temizle();
    // 1/2: palet fişi A · B — 3/4: bizde açılan başlık A · B — 5/6: SEBO başlığı A · B — 7: paletsiz kayıt
    foreach ([1 => 'cikma', 2 => 'cikma', 3 => 'yukleme', 4 => 'yukleme', 5 => 'yukleme', 6 => 'yukleme', 7 => 'yukleme'] as $n => $tip) $pdo->exec('INSERT INTO loading_records (id, type) VALUES (' . (990000 + $n) . ", '$tip')");
    $pdo->exec("INSERT INTO loading_pallets (loading_record_id, depo) VALUES (990001, 'DEPO A'), (990002, 'DEPO B')");
    foreach ([[3, 1], [4, 2]] as [$y, $p]) $pdo->exec('INSERT INTO `' . YY_PALET . '` (yukleme_record_id, palet_record_id, eklendi) VALUES (' . (990000 + $y) . ', ' . (990000 + $p) . ', NOW())');
    foreach ([[5, 1], [6, 2]] as [$y, $p]) {
        $ref = 990000 + $y; $pr = 990000 + $p;
        $pdo->exec('INSERT INTO `' . SYK_TABLO . "` (sebo_ref, loading_record_id, olusturma) VALUES ($ref, $ref, NOW())");
        $pdo->exec("INSERT INTO sebo_yukleme_fisleri (sebo_ref) VALUES ($ref)");
        $pdo->exec("INSERT INTO sebo_yukleme_detaylari (sebo_ref, belge_ref, paletfisi_ref) VALUES ($ref, $ref, $pr)");
        $pdo->exec("INSERT INTO sebo_palet_bag (sebo_ref, loading_record_id, durum) VALUES ($pr, $pr, 'eslesti')");
    }
    foreach ([[false, '990001,990003,990005,990007'], [true, '990001,990003,990005']] as [$kati, $bekle]) {
        $GLOBALS['depo_kati'] = $kati;
        foreach (['adlı' => depo_sql_records('r'), 'sıralı' => depo_sql_records_in('r')] as $tur => [$w, $prm]) {
            $st = $pdo->prepare('SELECT r.id FROM loading_records r WHERE r.id BETWEEN 990001 AND 990009 ' . ($tur === 'sıralı' ? 'AND ' : '') . $w . ' ORDER BY r.id');
            $st->execute($prm);
            $c = implode(',', $st->fetchAll(PDO::FETCH_COLUMN));
            if ($c !== $bekle) throw new RuntimeException("$tur, " . ($kati ? 'rol kapsamı' : 'depo ataması') . ": $c ≠ $bekle");
        }
    }
});
$temizle();

$cagir('palet eşleştirici sırası (v759)', fn() => sebo_pe_bekleyenler($pdo, 5));
// Köprü eşleştirirken (ayrı bağlantı kilidi tutarken) plan açılırsa ikinci eşleştirme başlamaz; kilit kalkınca fişin tek bağı olur
$temizle759 = static function () use ($pdo): void { foreach (['sebo_palet_bag', 'sebo_palet_fisleri'] as $t) $pdo->exec("DELETE FROM $t WHERE sebo_ref = 990759"); };
$temizle759();
$pdo->exec("INSERT INTO sebo_palet_fisleri (sebo_ref, tarih, ozet_hash, silindi) VALUES (990759, '2030-01-01', 'x', 1)");
$pdo2 = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$bag759 = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM sebo_palet_bag WHERE sebo_ref = 990759')->fetchColumn();
$kilit759 = sebo_pe_kilit_al($pdo2);
$r1 = $cagir('eşleştirme kilitliyken deneme', fn() => sebo_pe_isle($pdo, [990759], 40, false, 4.0));
ok('kilit başka bağlantıdayken fişe dokunulmaz', $kilit759 && ($r1['kilitli'] ?? false) === true && ($r1['islenen'] ?? -1) === 0 && $bag759() === 0, json_encode($r1));
sebo_pe_kilit_birak($pdo2);
$r2 = $cagir('kilit kalkınca deneme', fn() => [sebo_pe_isle($pdo, [990759], 40, false, 4.0), sebo_pe_isle($pdo2, [990759], 40, false, 4.0)]);
ok('kilit kalkınca işlenir; iki bağlantıdan da denense tek bağ var', ($r2[0]['islenen'] ?? 0) === 1 && ($r2[1]['islenen'] ?? 0) === 1 && $bag759() === 1, json_encode($r2));
$temizle759();

echo "— sonuçlar\n";
$b = sebo_cari_bakiyeler($pdo, sebo_cari_bakiye_suzgec(['ara' => 'DENEME']));
$tl = array_values(array_filter($b['satirlar'], static fn($r) => $r['pb'] === 'TL'));
$eur = array_values(array_filter($b['satirlar'], static fn($r) => $r['pb'] === 'EUR'));
ok('bakiyeler: TL ve EUR ayrı satır, ad karttan geldi', count($tl) === 1 && count($eur) === 1 && $tl[0]['ad'] === 'MYSQL DENEME CARİ', json_encode($b['satirlar'], JSON_UNESCAPED_UNICODE));
ok('bakiyeler: TL borç 100 / alacak 40 (boş ve "TL" döviz kodu birlikte)', $tl && abs((float)$tl[0]['borc'] - 100) < 0.001 && abs((float)$tl[0]['alacak'] - 40) < 0.001);
$e = sebo_cari_ekstre($pdo, ['cari' => 99005, 'bas' => '2026-02-01', 'bit' => '']);
ok('ekstre: TL devri 100 (başlangıçtan önceki), EUR bölümü ayrı', isset($e['TL'], $e['EUR']) && abs($e['TL']['devir'] - 100) < 0.001 && count($e['EUR']['satirlar']) === 1);

$pdo->exec("DELETE FROM sebo_cari_hareketleri WHERE sebo_ref IN (990001, 990002, 990003)");
$pdo->exec("DELETE FROM sebo_kartlar WHERE tur = 'cari' AND sebo_anahtar = '99005'");

echo "— taslak ek alanları (sebo_fatura_taslak_ek) + damga MySQL uyumu\n";
require_once $ROOT . '/config/sebo_fatura_hazirla_core.php';
ok('sebo_taslak_ek_hazir MariaDB', sebo_taslak_ek_hazir($pdo));
foreach (['süzgeçsiz' => [], 'belge no' => ['belge' => '12'], 'sayı arama' => ['ara' => '5503'], 'tüm süzgeçler' => ['bas' => '2026-10-01', 'bit' => '2026-12-31', 'belge' => '5', 'ara' => 'DENEME']] as $ad => $f) {
    $l = $cagir("faturası kesilmemiş yüklemeler ($ad)", fn() => sfh_yukleme_adaylari($pdo, $f));
    $s = $cagir("faturası kesilmemiş yükleme sayısı ($ad)", fn() => sfh_yukleme_say($pdo, $f));
    ok("sayı ile liste tutar ($ad)", is_array($l) && min((int)$s, SFH_YUKLEME_LIMIT) === count($l), $s . ' / ' . count((array)$l));
}
$cagir('yüklemenin yarım kalan taslağı', fn() => sfh_yukleme_taslak_id($pdo, 1));
$pdo->exec("DELETE FROM sebo_fatura_taslak_ek WHERE taslak_id = 990738");
sfh_ek_yaz($pdo, 990738, [
    'fatura_no' => 12345, 'gcb_no' => 'GCB-MYSQL', 'takip_no' => 'TKP-1', 'gonderici' => 'ASYA TARIM',
    'avans' => 150.25, 'teslim_kodu' => 'CIF', 'teslim_yeri' => 'MÜNİH', 'cikis_yeri' => 'ANTALYA',
]);
$ekMy = sfh_ek_oku($pdo, 990738);
$tMy = ['taslak' => ['tarih' => '2026-12-26', 'dov_kuru' => '40.0000', 'aciklama' => 'A', 'durum' => 'taslak', 'yukleme_hash' => 'h'] + $ekMy, 'satirlar' => [], 'maliyet' => []];
$tRef = ['taslak' => ['tarih' => '2026-12-26', 'dov_kuru' => 40.0, 'aciklama' => 'A', 'durum' => 'taslak', 'yukleme_hash' => 'h',
    'fatura_no' => 12345, 'gcb_no' => 'GCB-MYSQL', 'takip_no' => 'TKP-1', 'gonderici' => 'ASYA TARIM',
    'avans' => 150.25, 'teslim_kodu' => 'CIF', 'teslim_yeri' => 'MÜNİH', 'cikis_yeri' => 'ANTALYA'], 'satirlar' => [], 'maliyet' => []];
$tBosMy = $tRef; $tBosMy['taslak']['fatura_no'] = null; $tBosMy['taslak']['avans'] = null;
$tSifirMy = $tRef; $tSifirMy['taslak']['fatura_no'] = 0; $tSifirMy['taslak']['avans'] = 0.0;
ok('MariaDB sebo_fatura_taslak_ek okuma ve damga SQLite ile birebir aynı (NULL ≠ 0)',
    $ekMy['fatura_no'] === 12345 && abs((float)$ekMy['avans'] - 150.25) < 0.0001
    && sfh_taslak_damga($tMy) === sfh_taslak_damga($tRef)
    && sfh_taslak_damga($tBosMy) !== sfh_taslak_damga($tSifirMy));
$pdo->exec("DELETE FROM sebo_fatura_taslak_ek WHERE taslak_id = 990738");

echo "— v743 ek alanlar (sebo_fatura_ek + sebo_fatura_taslak_ek2)\n";
ok('yeni iki tablo hazır', sebo_fatura_ek_hazir($pdo) && sebo_taslak_ek2_hazir($pdo));
$pdo->exec('DELETE FROM sebo_fatura_taslak_ek2 WHERE taslak_id = 990743');
$e2v = ['kdv_orani' => 20.0, 'gonderim_sekli' => 2, 'masraf_tutar' => 150.5, 'notlar' => "Kantar fişi\nİki satır"];
$cagir('taslak ek2 yaz', fn() => sfh_ek2_yaz($pdo, 990743, $e2v) ?? true);
$cagir('taslak ek2 ikinci yazış (aynı satır)', fn() => sfh_ek2_yaz($pdo, 990743, $e2v) ?? true);
$e2o = sfh_ek2_oku($pdo, 990743);
ok('MariaDB ek2 gidiş dönüş ve damga SQLite ile aynı', $e2o['kdv_orani'] === 20.0 && $e2o['gonderim_sekli'] === 2 && abs((float)$e2o['masraf_tutar'] - 150.5) < 0.0001 && $e2o['notlar'] === $e2v['notlar']
    && sfh_taslak_damga(['taslak' => $e2o + $tRef['taslak']] + $tRef) === sfh_taslak_damga(['taslak' => $e2v + $tRef['taslak']] + $tRef), json_encode($e2o, JSON_UNESCAPED_UNICODE));
$pdo->exec('DELETE FROM sebo_fatura_taslak_ek2 WHERE taslak_id = 990743');
require_once $ROOT . '/config/ihracat_maliyet_core.php';
$cagir('yüklemenin palet tanımları', fn() => sfh_yukleme_paletleri($pdo, 1) ?? []);
$cagir('gönderim şekli seçenekleri', fn() => im_gonderim_secenekleri($pdo, 0));
$cagir('cari şehir / ülke', fn() => im_cari_sehir_ulke($pdo, 99005));

echo "— v747 bir faturada birden çok araç yüklemesi (sebo_fatura_taslak_yuklemeleri)\n";
ok('yeni tablo hazır', sebo_taslak_yukleme_hazir($pdo));
$temizle745 = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM sebo_fatura_taslak_yuklemeleri WHERE yukleme_ref IN (990745, 990746, 990747)');
    $pdo->exec('DELETE FROM sebo_fatura_taslaklari WHERE yukleme_ref IN (990745, 990746, 990747)');
    $pdo->exec('DELETE FROM sebo_yukleme_fisleri WHERE sebo_ref IN (990745, 990746, 990747)');
};
$temizle745();
$yk745 = $pdo->prepare("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, plaka, dov_ref, dov_kuru, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, '', 990090, 1, 10, 110, 10, 100, ?, 2, 40, 0, 0, ?, '', NOW(), NOW(), NOW())");
foreach ([990745, 990746, 990747] as $r745) $yk745->execute([$r745, date('Y-m-d'), $r745, 'MY ' . $r745, 'h' . $r745]);
$pdo->prepare("INSERT INTO sebo_fatura_taslaklari (yukleme_ref, yukleme_hash, tarih, cari_ref, dov_ref, dov_kodu, dov_kuru, aciklama, durum, created_at) VALUES (990745, 'h990745', ?, 990090, 2, 'USD', 40, '', 'taslak', NOW())")->execute([date('Y-m-d')]);
$t745 = (int)$pdo->lastInsertId();
$cagir('yüklemeleri yaz (iki kez)', function () use ($pdo, $t745) {
    for ($i = 0; $i < 2; $i++) sfh_taslak_yuklemeleri_yaz($pdo, $t745, [990745 => 'h990745', 990746 => 'h990746'], [['satir_no' => 1, 'yukleme_ref' => 990745], ['satir_no' => 2, 'yukleme_ref' => 990746]]);
    return true;
});
$g745 = sfh_taslak_getir($pdo, $t745);
ok('taslak iki yüklemeyi sırasıyla okur', array_column($g745['yuklemeler'], 'yukleme_ref') === [990745, 990746], json_encode($g745['yuklemeler']));
ok('yükleme → taslak haritası', sfh_yukleme_taslaklari($pdo, [990745, 990746, 990747]) === [990745 => $t745, 990746 => $t745]);
$l745 = static fn(array $f): bool => in_array($t745, array_map('intval', array_column(sfh_taslak_liste($pdo, $f), 'id')), true);
ok('liste araması ikinci yüklemeyi bulur; durum süzgeçleri çalışır', $l745(['ara' => '990746']) && $l745(['ara' => 'MY 990746']) && $l745(['durum' => 'taslak']) && !$l745(['durum' => 'yok']) && !$l745(['durum' => 'kesildi']) && !$l745(['durum' => 'duzeltme']));
$pdo->exec("UPDATE sebo_yukleme_fisleri SET ozet_hash = 'yeni' WHERE sebo_ref = 990746");
ok('ikinci yüklemenin değişmesi listede görünür', $l745(['durum' => 'degisti']) && !$l745(['durum' => 'taslak']));
ok('eklenebilecek yüklemeler: aynı müşteri + döviz, taslakta olmayan', array_map('intval', array_column(sfh_yukleme_adaylari($pdo, ['cari_ref' => 990090, 'dov_ref' => 2, 'taslaksiz' => true]), 'sebo_ref')) === [990747]);
$temizle745();

echo "— v760 SEBO ana sistem: eşleşmeyenin karşılığı (config/sebo_ana_esleme.php)\n";
function db(): PDO { return $GLOBALS['pdo']; }
require_once $ROOT . '/config/helpers.php';   // sebo_kopru.php ile aynı ortam: helpers var, auth.php (oturum) yok
require_once $ROOT . '/config/sebo_ana_esleme.php';
sebo_oto_cekirdekleri_yukle();
require_once $ROOT . '/config/sebo_palet_esleme.php';
require_once $ROOT . '/config/sebo_stok_giris.php';
$cagir('bekleyen belge sayısı', fn() => array_map(fn(string $m): int => sebo_sg_bekleyen_say($pdo, $m), array_keys(SEBO_STOK_FIS)));
if (!cari_hazir($pdo) || !stok_hazir($pdo) || !depo_hazir($pdo)) {
    ok('cari / stok / depo şeması yok (migrate_mysql_smoke önce çalışmalı)', getenv('TEST_ATLAMA_HATA') !== '1');
} else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(50) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, display_name VARCHAR(100) NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Tabloyu önceki yarış testi eksik kolonla kurmuş olabilir; canlıdaki kolonlar tamamlanır (users.php ile aynı INSERT).
    $uk = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['username' => "VARCHAR(50) NOT NULL DEFAULT ''", 'email' => 'VARCHAR(190) NOT NULL', 'display_name' => "VARCHAR(100) NOT NULL DEFAULT ''", 'password_hash' => "VARCHAR(255) NOT NULL DEFAULT ''", 'is_active' => 'TINYINT(1) NOT NULL DEFAULT 1'] as $k => $d) if (!in_array($k, $uk, true)) $pdo->exec("ALTER TABLE users ADD COLUMN $k $d");
    $pdo->exec("CREATE TABLE IF NOT EXISTS roles (id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(60) NOT NULL, name VARCHAR(100) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_roles (user_id INT NOT NULL, role_id INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $son = strtoupper(bin2hex(random_bytes(3)));
    $yk760 = $pdo->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ek, silindi, kullanim_say, ilk_gorulme) VALUES (?, ?, ?, '', ?, ?, ?, 1, '2026-01-01 00:00:00')");
    $t760 = ['cari' => 'CARİ', 'stok' => 'ISLAK MENDİL', 'ambalaj' => 'KASA', 'palet' => 'PALET', 'sube' => 'ŞUBE', 'depo' => 'DEPO', 'kullanici' => 'T-MALKABUL'];
    $a760 = array_combine(array_keys($t760), array_map(static fn(int $i): string => (string)(760000 + $i), range(1, 7)));
    $temizle760 = static function () use ($pdo, $a760): void { foreach (['sebo_kartlar', 'sebo_esleme'] as $t) foreach ($a760 as $tur => $a) $pdo->prepare("DELETE FROM $t WHERE tur = ? AND sebo_anahtar = ?")->execute([$tur, $a]); $pdo->exec("DELETE FROM sebo_sync_state WHERE kapsam LIKE 'oto:hata:%'"); };
    $temizle760();
    foreach ($t760 as $tur => $ad) $yk760->execute([$tur, $a760[$tur], (int)$a760[$tur], "$ad $son", $tur === 'stok' ? '{"birim_ref":1}' : null, $tur === 'cari' ? 1 : 0]);
    $r760 = $cagir('sebo_ana_isle', fn() => sebo_ana_isle($pdo, 20.0));
    $y760 = [];
    foreach ($a760 as $tur => $a) { $st = $pdo->prepare('SELECT yerel_id FROM sebo_esleme WHERE tur = ? AND sebo_anahtar = ?'); $st->execute([$tur, $a]); $y760[$tur] = (int)$st->fetchColumn(); }
    ok('yedi türün de karşılığı açıldı', count(array_filter($y760)) === 7, json_encode([$r760, $y760, sebo_ana_satirlar($pdo, 'hata:')], JSON_UNESCAPED_UNICODE));
    ok('birim SEBO\'dan; silinmiş cari pasif; kullanıcı girişsiz', $pdo->query("SELECT ana_birim FROM stok_kartlar WHERE id = {$y760['stok']}")->fetchColumn() === 'adet'
        && (int)$pdo->query("SELECT aktif FROM cari_kartlar WHERE id = {$y760['cari']}")->fetchColumn() === 0 && (int)$pdo->query("SELECT is_active FROM users WHERE id = {$y760['kullanici']}")->fetchColumn() === 0);
    ok('ikinci çalıştırma yeni kart açmaz', sebo_ana_isle($pdo, 20.0)['acilan'] === 0);
    $cagir('tetik + durum (kilitli)', function () use ($pdo) { sebo_ana_tetik($pdo); return sebo_ana_durum($pdo); });
    $cagir('kendiliğinden süzgeci', fn() => sebo_esleme_liste($pdo, 'cari', 'kendiliginden'));
    $temizle760();
    foreach (['cari' => 'cari_kartlar', 'stok' => 'stok_kartlar', 'ambalaj' => 'stok_kartlar', 'palet' => 'stok_kartlar', 'sube' => 'depolar', 'depo' => 'depolar', 'kullanici' => 'users'] as $tur => $t) $pdo->prepare("DELETE FROM $t WHERE id = ?")->execute([$y760[$tur]]);
}

echo "\n$gecti geçti, $kaldi kaldı\n";
exit($kaldi > 0 ? 1 : 0);
