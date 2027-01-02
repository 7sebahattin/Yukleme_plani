<?php
// =========================================================
// scripts/kasa_fisleri_smoke.php — Kasa Fişleri SEBO düzeni (v783): liste, pencere kayıtları ve SEBO eşitlemesinin kurulu kalması.
//   Firebird GEREKMEZ: kasa aynası gerçek köprü eylemleriyle (sebo_kopru_kasa / sebo_kopru_kasa_sil) doldurulur, hareketi gerçek eşitleme açar.
//   1 SEBO'dan okuma · 2 ikinci eşitleme hiçbir şey açmaz/kapatmaz (migrate kartından önce ve sonra) · 3 virman toplamda bir kez · 4 kasa eşliyse tür kısıtı
//   5 yön değişince belge no kalır · 6 ek alanlar ve evrak no · 7 iki adımlı Sil. Tarayıcı karşılığı: scripts/kasa_ui_smoke.js.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_stok_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/kasa_core.php';
foreach (['kasa_fis_sema', 'kasa_ui', 'kasa_fis_liste', 'kasa_fis_pencere'] as $d) require_once $ROOT . "/config/$d.php";

putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
$sql = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st; };
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$ddl = function (PDO $p, string $ad, string $d): void { [$c, $ix] = siparis_ddl_sqlite($d); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$GLOBALS['_sebo_ddl_calistir'] = $GLOBALS['_kasa_ddl_calistir'] = $ddl;
stok_t_sema_kur($db);
stok_t_ornek_veri($db);
kasa_migrate($db);
sebo_kopru_migrate($db);
stok_giris_sebo_migrate($db);
$db->exec("CREATE TABLE IF NOT EXISTS depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, ad_anahtar TEXT, aktif INT DEFAULT 1, created_at TEXT)");
$cari = [];
foreach ([11 => 'musteri', 12 => 'tedarikci'] as $ref => $tip) {
    $cari[$ref] = (int)$tek('SELECT id FROM cari_kartlar WHERE tip = ? ORDER BY id LIMIT 1', [$tip]);
    $sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('cari', ?, ?, '', ?)", [(string)$ref, $ref, 'SEBO ' . $ref]);
    $sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('cari', ?, 'cari_kartlar', ?, 1)", [(string)$ref, $cari[$ref]]);
}
$kasa = static fn(string $ad): int => (int)kasa_kart_kaydet($db, ['ad' => $ad, 'tip' => 'nakit', 'para_birimi' => 'TRY', 'aktif' => '1'], 1)['id'];
[$K1, $K2, $KY] = [$kasa('MERKEZ KASA'), $kasa('İKİNCİ KASA'), $kasa('YEREL KASA')];
ok('kurulum: eşitleme hazır, ek alan kartı henüz çalışmadı', sebo_sg_hazir($db, 'kasa') && !kf_ek_hazir($db));

$gun = date('Y-m-d');
$kasalar = static fn(): array => kasa_kart_listesi($db)['satirlar'];
/** Kasa aynası satırı: köprünün gönderdiği biçim. Virmanın karşı satırında giren = çıkan kasanın tutarı, etkisiz = 1. */
$s = static fn(int $ref, int $no, float $giren, float $cikan, array $ek = []): array => $ek + ['ref' => $ref, 'tarih' => $gun, 'belge_no' => $no, 'belge_tipi' => 'KF', 'belge_ref' => $ref, 'kasa_ref' => 71,
    'kasa_adi' => 'MERKEZ TL KASA', 'cari_ref' => 11, 'hareket_tipi_ref' => 1, 'hareket_tipi_adi' => 'GENEL', 'giren' => $giren, 'cikan' => $cikan, 'virman_kasa_ref' => 0, 'ters_ref' => 0, 'ozel_kodu' => '',
    'aciklama' => 'ÖRNEK ' . $no, 'aciklama2' => '', 'sube_ref' => 51, 'etkisiz' => 0, 'user_name' => 'KUL1', 'user_act' => 'Eklendi', 'user_time' => $gun . ' 09:00:00'];
$uzun = str_repeat('UZUN METİN ', 8) . 'SON';   // 91 karakter: evrak no'ya (60) sığmaz
$SEBO = [
    1 => $s(1, 130, 1500.25, 0, ['aciklama2' => 'MAKBUZ 7', 'ozel_kodu' => 'OZL1', 'hareket_tipi_ref' => 2, 'hareket_tipi_adi' => 'ŞAHIS']),
    2 => $s(2, 690, 0, 400, ['cari_ref' => 12]),
    3 => $s(3, 5, 0, 250, ['belge_tipi' => 'KV', 'cari_ref' => 0, 'virman_kasa_ref' => 72, 'hareket_tipi_ref' => 5, 'hareket_tipi_adi' => 'VİRMAN']),
    4 => $s(4, 5, 250, 0, ['belge_tipi' => 'KV', 'belge_ref' => 3, 'cari_ref' => 0, 'kasa_ref' => 72, 'kasa_adi' => 'İKİNCİ', 'virman_kasa_ref' => 71, 'hareket_tipi_ref' => 5, 'hareket_tipi_adi' => 'VİRMAN', 'etkisiz' => 1]),
    5 => $s(5, 131, 80, 0, ['etkisiz' => 1]),   // KV dışı etkisiz satır: hiçbir toplama girmez
    6 => $s(6, 132, 60, 0, ['aciklama2' => $uzun]),
];
$yolla = static function () use ($db, &$SEBO): void { sebo_kopru_kasa($db, ['satirlar' => array_values($SEBO)]); };
$yolla();
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1', 'kasa_oto' => '1', 'kasa_bas' => date('Y-m-d', strtotime('-30 day')), 'kasa_esleme' => [71 => $K1, 72 => $K2]], 1);
/** Defterin bütün hâli: hangi fiş açık, hangisi kapalı, hangi sürümde. */
$resim = static fn(): string => (string)json_encode([$sql('SELECT id, belge_no, kasa_id, tur, yon, tutar, aciklama, evrak_no, durum FROM kasa_hareketler ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    $sql('SELECT sebo_ref, fis_id, durum, icerik, surum FROM sebo_kasa_bag ORDER BY sebo_ref')->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
$fis = static fn(int $ref): int => (int)$tek('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = ?', [$ref]);
$har = static fn(int $id): array => kasa_hareket_oku($db, $id) ?? [];
$liste = static fn(array $g = []): array => array_column(kfl_satirlar($db, kfl_suzgec($g + ['kasa' => '0', 'bas' => date('Y-m-d', strtotime('-60 day'))], $kasalar()))['satirlar'], null, 'id');

echo "\n=== 1. SEBO'dan okuma ===\n";
$n = sebo_sg_tetik($db, 'kasa');
$durum = $sql('SELECT sebo_ref, durum, neden FROM sebo_kasa_bag ORDER BY sebo_ref')->fetchAll(PDO::FETCH_ASSOC);
ok('tahsil, tediye, virman ve uzun açıklamalı fiş açıldı', $fis(1) > 0 && $fis(2) > 0 && $fis(3) > 0 && $fis(6) > 0, json_encode($durum, JSON_UNESCAPED_UNICODE));
ok('etkisiz satırlardan ayrı fiş açılmadı', $fis(4) === 0 && $fis(5) === 0, json_encode($durum, JSON_UNESCAPED_UNICODE));
ok('kart çalışmadan uzun Açıklama-2 açıklamanın sonunda durur', str_contains((string)$har($fis(6))['aciklama'], 'SON') && (string)$har($fis(1))['evrak_no'] === 'MAKBUZ 7');

echo "\n=== 2. İkinci eşitleme ===\n";
$once = $resim();
$tur = static function () use ($db, $yolla): void { $yolla(); $db->exec("UPDATE sebo_kasa_bag SET updated_at = '2020-01-01 00:00:00'"); sebo_sg_tetik($db, 'kasa'); };
$tur(); $tur();
ok('aynı veri iki kez gelince fiş açılmaz, kapanmaz, sürüm artmaz', $resim() === $once);
$r = kf_ek_migrate($db);
ok('migrate kartı tabloyu kurar', kf_ek_hazir($db) && !in_array('hata', array_column($r, 'durum'), true), json_encode($r, JSON_UNESCAPED_UNICODE));
ok('kart eski fişleri yerinde doldurur', $resim() === $once && (string)kf_ek_oku($db, $fis(1))['ozel_kodu'] === 'OZL1' && (int)kf_ek_oku($db, $fis(1))['hareket_tipi_ref'] === 2 && (string)kf_ek_oku($db, $fis(6))['aciklama2'] === $uzun);
$tur(); $tur();
ok('karttan sonra iki eşitleme de hiçbir şey değiştirmez', $resim() === $once);
ok('kart ikinci kez çalışınca yeni satır açmaz', array_unique(array_column(kf_ek_migrate($db), 'durum')) === ['var'] && $resim() === $once);
// Yalnız kullanıcı/saat değişen ve yalnız Özel Kodu değişen kayıt: özet değişir, içerik değişmez → fiş yeniden açılmaz, ek alan yerinde yenilenir
$SEBO[1] = ['user_act' => 'Düzeltildi', 'user_time' => $gun . ' 11:00:00', 'ozel_kodu' => 'OZL2'] + $SEBO[1];
$tur();
ok('içerik aynıyken yeniden kaydedilen fiş açılmaz, Özel Kodu yerinde yenilenir', $resim() === $once && (string)kf_ek_oku($db, $fis(1))['ozel_kodu'] === 'OZL2');

echo "\n=== 3. Virman toplamda bir kez ===\n";
$v = $har($fis(3)); $vh = $har((int)$v['bagli_id']);
ok('virman iki kasada birer satır', $v['yon'] === 'C' && (int)$v['kasa_id'] === $K1 && $vh['yon'] === 'G' && (int)$vh['kasa_id'] === $K2 && (int)$tek("SELECT COUNT(*) FROM kasa_hareketler WHERE tur = 'virman' AND durum = 'gecerli'") === 2);
ok('bakiyeler: çıkan kasa 1.500,25 + 60 − 400 − 250, giren kasa 250', kasa_bakiye($db, $K1) === 91025 && kasa_bakiye($db, $K2) === 25000, kasa_bakiye($db, $K1) . ' / ' . kasa_bakiye($db, $K2));
$oz = kfl_ozet($db, $kasalar())['TRY']['Ticari Kasa'];
ok('Kasa Özetleri: giren 1.810,25 çıkan 650,00', $oz['giren'] === 181025 && $oz['cikan'] === 65000, json_encode($oz, JSON_UNESCAPED_UNICODE));
$ayna = (float)$tek('SELECT SUM(giren) - SUM(cikan) FROM sebo_kasa_hareketleri h WHERE kasa_ref = 71 AND ' . SEBO_KASA_ETKIN_SQL);
$ayna2 = (float)$tek('SELECT SUM(giren) - SUM(cikan) FROM sebo_kasa_hareketleri h WHERE kasa_ref = 72 AND ' . SEBO_KASA_ETKIN_SQL);
ok('aynada etkisiz satır yalnız KV ise sayılır: iki kasanın toplamı bizimkiyle aynı', (int)round($ayna * 100) === 91025 && (int)round($ayna2 * 100) === 25000, "$ayna / $ayna2");

echo "\n=== 4. Tür kısıtı ===\n";
$istek = static function (array $post) use ($STOK_T_DB, $ROOT): array {
    $spec = ['dosya' => 'kasa_kaydet.php', 'get' => [], 'post' => $post + ['csrf' => 'test-csrf-belirteci', 'istek_anahtari' => 'kt-' . bin2hex(random_bytes(8))], 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'],
        'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('STOK_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_stok_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@STOK@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 9), true);
    return is_array($r) ? (json_decode(trim(substr($c, 0, $p) . $r['govde']), true) ?: ['ok' => false, 'hata' => 'JSON değil: ' . mb_substr((string)$r['govde'], 0, 300) . $r['hata']]) : ['ok' => false, 'hata' => mb_substr($c, 0, 400)];
};
$goster = static fn(mixed $x): string => mb_substr((string)json_encode($x, JSON_UNESCAPED_UNICODE), 0, 500);
$kalem = (int)$tek("SELECT id FROM kasa_tanimlar WHERE tur = 'gider' ORDER BY id LIMIT 1");
$yeni = static fn(int $k, string $tur, string $tutar, array $ek = []): array => $istek($ek + ['islem' => 'hareket_ekle', 'kasa_id' => (string)$k, 'tur' => $tur, 'tutar' => $tutar, 'tarih' => $gun, 'eksiye_izin' => '1']);
foreach (['gider' => ['kalem_id' => (string)$kalem], 'gelir' => ['kalem_id' => '1'], 'acilis' => []] as $t => $ek) {
    $r = $yeni($K1, $t, '10,00', $ek);
    ok("SEBO'da eşi olan kasada $t girilemez", empty($r['ok']) && str_contains($goster($r), 'yalnız Tahsilat, Tediye ve Virman'), $goster($r));
}
$r = $yeni($KY, 'gider', '10,00', ['kalem_id' => (string)$kalem]);
ok('eşi olmayan kasada gider girilir', !empty($r['ok']), $goster($r));

echo "\n=== 5. Yön değişikliği ===\n";
$r = $yeni($KY, 'cari_tahsilat', '90,00', ['cari_id' => (string)$cari[11], 'aciklama' => 'YÖN']);
$a = (int)($r['id'] ?? 0); $no = (string)($har($a)['belge_no'] ?? '');
$duz = static fn(int $id, array $ek): array => $istek($ek + ['islem' => 'hareket_duzelt', 'id' => (string)$id, 'kasa_id' => (string)$har($id)['kasa_id'], 'tur' => $har($id)['tur'], 'tutar' => number_format($har($id)['tutar'] / 100, 2, ',', ''),
    'tarih' => $gun, 'aciklama' => (string)$har($id)['aciklama'], 'cari_id' => (string)$har($id)['cari_id'], 'eksiye_izin' => '1', 'kf_pencere' => '1']);
$r = $duz($a, ['tur' => 'cari_odeme']);
$b = (int)($r['id'] ?? 0);
ok('Tahsilat → Tediye: belge no aynı kalır, yön döner', !empty($r['ok']) && $no !== '' && ($har($b)['belge_no'] ?? '') === $no && $har($b)['yon'] === 'C' && $har($b)['durum'] === 'gecerli' && $har($a)['durum'] !== 'gecerli', $goster($r));
ok('cari bakiyesi yeni yöne göre tek kayıttır', (int)$tek("SELECT COUNT(*) FROM cari_hareketler WHERE kaynak_modul = 'kasa' AND durum = 'gecerli' AND cari_id = ? AND aciklama LIKE '%YÖN%'", [$cari[11]]) === 1);
$r2 = $duz($b, ['tur' => 'cari_tahsilat']);
ok('geri dönüş de aynı belge no ile', !empty($r2['ok']) && $har((int)$r2['id'])['belge_no'] === $no && $har((int)$r2['id'])['yon'] === 'G', $goster($r2));
$satir = array_filter($liste(['kasa' => (string)$KY]), static fn(array $x): bool => $x['hucre']['belge_no'] === $no);
ok('listede fiş tek satır, önceki hâlleri pencerede', count($satir) === 1 && count(kfl_onceki_halleri($db, $har((int)$r2['id']))) === 2);

echo "\n=== 6. Ek alanlar ve evrak no ===\n";
$r = $yeni($KY, 'cari_tahsilat', '33,00', ['cari_id' => (string)$cari[11], 'ozel_kodu' => 'KOD9', 'aciklama2' => $uzun, 'sebo_tip' => '1', 'aciklama' => 'EK']);
$e = (int)($r['id'] ?? 0);
ok('Açıklama-2 kesilmeden kendi alanında, Özel Kodu yanında', !empty($r['ok']) && (string)kf_ek_oku($db, $e)['aciklama2'] === $uzun && (string)kf_ek_oku($db, $e)['ozel_kodu'] === 'KOD9', $goster($r));
$r = $duz($e, ['tutar' => '34,00', 'ozel_kodu' => 'KOD9', 'aciklama2' => $uzun]);
ok('düzeltmede ek alanlar yeni sürüme taşınır', !empty($r['ok']) && (string)(kf_ek_oku($db, (int)$r['id'])['aciklama2'] ?? '') === $uzun && (string)(kf_ek_oku($db, (int)$r['id'])['ozel_kodu'] ?? '') === 'KOD9', $goster($r));
$m = kasa_hareket_ekle($db, ['kasa_id' => (string)$KY, 'tur' => 'cari_tahsilat', 'tutar' => '12,00', 'tarih' => $gun, 'cari_id' => (string)$cari[11], 'evrak_no' => 'ESKİ-EVRAK-1', 'aciklama' => 'EVRAKLI', 'istek_anahtari' => 'kt-evrak-0001'], 1);
$r = $duz((int)$m['id'], ['tutar' => '13,00', 'aciklama2' => 'YENİ AÇIKLAMA']);
ok('elle girilmiş evrak no düzeltmede silinmez ve değişmez', !empty($r['ok']) && $har((int)$r['id'])['evrak_no'] === 'ESKİ-EVRAK-1' && (string)kf_ek_oku($db, (int)$r['id'])['aciklama2'] === 'YENİ AÇIKLAMA', $goster($r));

// SEBO'da içeriği değişen fiş yeni fis_id ile açılır: bizde girilip SEBO'da olmayan Özel Kodu yeni sürüme geçer, SEBO'dan gelen değer üstündür
$surumle = static function (array $yama) use (&$SEBO, $tur, $fis, $db): array {   // ref => değişen alanlar; ilk ref'in [eski, yeni] fiş kimliği
    $ref = (int)array_key_first($yama);
    $once = $fis($ref);
    foreach ($yama as $k => $v) $SEBO[$k] = $v + $SEBO[$k];
    $tur();
    return [$once, $fis($ref)];
};
kf_ek_yaz($db, $fis(6), ['ozel_kodu' => 'BİZİM'], 1);
[$x1, $x2] = $surumle([6 => ['aciklama' => 'DEĞİŞTİ', 'aciklama2' => 'SEBO YENİ']]);
$ek2 = kf_ek_oku($db, $x2) ?? [];
ok('SEBO\'da içerik değişince bizde girilen Özel Kodu yeni sürüme taşınır', $x2 > $x1 && (string)($ek2['ozel_kodu'] ?? '') === 'BİZİM', "$x1 → $x2 " . $goster($ek2));
ok('taşınırken Açıklama-2 SEBO\'daki yeni değerdir', (string)($ek2['aciklama2'] ?? '') === 'SEBO YENİ', $goster($ek2));
[$x1, $x2] = $surumle([6 => ['aciklama' => 'BİR DAHA', 'aciklama2' => '', 'ozel_kodu' => 'SEBO1', 'hareket_tipi_ref' => 2]]);
$ek2 = kf_ek_oku($db, $x2) ?? [];
ok('SEBO\'da dolu olan değer bizdekinin yerine geçer, boşaltılan Açıklama-2 boşalır', $x2 > $x1 && (string)$ek2['ozel_kodu'] === 'SEBO1' && (string)$ek2['aciklama2'] === '' && (int)$ek2['hareket_tipi_ref'] === 2, "$x1 → $x2 " . $goster($ek2));
kf_ek_yaz($db, $fis(3), ['ozel_kodu' => 'VKOD'], 1);
[$x1, $x2] = $surumle([3 => ['aciklama' => 'VİRMAN DEĞİŞTİ'], 4 => ['aciklama' => 'VİRMAN DEĞİŞTİ']]);
ok('virmanda da Özel Kodu yeni kaynak satıra taşınır', $x2 > $x1 && $har($x2)['yon'] === 'C' && (string)(kf_ek_oku($db, $x2)['ozel_kodu'] ?? '') === 'VKOD', "$x1 → $x2 " . $goster(kf_ek_oku($db, $x2)));
$once = $resim();
$tur(); $tur();
ok('taşımadan sonra iki eşitleme yeni sürüm açmaz', $resim() === $once);

echo "\n=== 7. İki adımlı Sil ===\n";
$sil = static fn(int $id, bool $iki = false): array => $istek(['islem' => 'hareket_iptal', 'id' => (string)$id, 'neden' => 'SİLİNDİ'] + ($iki ? ['ikinci' => '1'] : []));
$e = (int)$r['id'];
$r = $sil($e, true);
ok('geçerli fişte ikinci Sil çalışmaz', empty($r['ok']) && $har($e)['durum'] === 'gecerli', $goster($r));
$r = $sil($e);
ok('ilk Sil iptal eder, satır listede kırmızı kalır', !empty($r['ok']) && $har($e)['durum'] === 'iptal' && isset($liste(['kasa' => (string)$KY])[$e]), $goster($r));
$adet = (int)$tek('SELECT COUNT(*) FROM kasa_hareketler');
$r = $sil($e, true);
ok('ikinci Sil listeden kaldırır, kaydı veritabanında kalır', !empty($r['ok']) && !isset($liste(['kasa' => (string)$KY])[$e]) && $har($e)['durum'] === 'iptal' && (int)$tek('SELECT COUNT(*) FROM kasa_hareketler') === $adet, $goster($r));
// SEBO'da iptal edilen fiş: silme köprünün yeni sürümüne kalır, listede silinmiş gösterilmez
$SEBO[2] = ['user_act' => 'İptal', 'user_time' => $gun . ' 12:00:00'] + $SEBO[2];
$tur();
$x = $fis(2);
ok('SEBO\'da iptal edilen fiş bizde de iptal', $har($x)['durum'] === 'iptal');
$db->exec("UPDATE sebo_kopru SET ajan_surum = '1.35.0' WHERE id = 1");
$r = $sil($x, true);
ok('eski köprüde (1.35.0) ikinci Sil 1.36.0 ister; fiş listede kalır', empty($r['ok']) && str_contains($goster($r), '1.36.0') && isset($liste()[$x]), $goster($r));
$db->exec("UPDATE sebo_kopru SET ajan_surum = '1.36.0' WHERE id = 1");
$db->exec("INSERT OR IGNORE INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOADM', 'users', 1, 1)");
$r = $sil($x, true);
ok('1.36.0 köprüde ikinci Sil SEBO silme işini kuyruğa koyar; fiş henüz listede kalır', !empty($r['ok']) && (int)$tek("SELECT COUNT(*) FROM sebo_sync_jobs WHERE modul = 'kasa' AND durum = 'kuyrukta'") === 1 && isset($liste()[$x]), $goster($r));
sebo_kopru_kasa_sil($db, ['refler' => [2]]);
ok('SEBO\'da silinince fiş listeden kalkar, yerel kayıt veritabanında durur', !isset($liste()[$x]) && kasa_hareket_oku($db, $x) !== null);
$once = $resim();
unset($SEBO[2]);
$tur(); $tur();
ok('silmelerden sonra eşitleme hiçbir fişi geri açmaz', $resim() === $once);

echo "\n=== 8. v787 yeni ayna kolonları ve Özel Kodu SEBO silme kuralı ===\n";
$SEBO[1] = ['ilgi_bt' => 'KF', 'ilgi_ref' => 0, 'mh_fis_ref' => 456, 'hareket_sinifi' => 0, 'mf_olustur' => 1] + $SEBO[1];
$SEBO[1]['ozel_kodu'] = 'SEBOKOD';
$tur();
$b1 = (int)$tek('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = 1');
$h1 = $liste()[$b1]['hucre'] ?? [];
ok('ayna ek kolonları M!, İlgi, MuhFişNo doldurur; x gizli ve boş kalır', ($h1['m'] ?? '') === '+' && ($h1['ilgi'] ?? '') === 'KF' && ($h1['muh_fis'] ?? '') === '456' && ($h1['x'] ?? '') === '' && KFL_GIZLI === ['x'], $goster($h1));
$SEBO[1]['ozel_kodu'] = '';
$tur();
ok('SEBO ile eşli (ozel_kodu_sebo=1) Özel Kodu SEBO\'da silinince bizde de silinir', (string)(kf_ek_oku($db, $b1)['ozel_kodu'] ?? '') === '');
$db->prepare("UPDATE kasa_hareket_ek SET ozel_kodu = 'YEREL1', ozel_kodu_sebo = 0 WHERE hareket_id = ?")->execute([$b1]);
$SEBO[1]['aciklama'] = 'YEREL KORUNSUN';
$tur();
$b1Yeni = (int)$tek('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = 1');
ok('v787 öncesi yerelde girilmiş (ozel_kodu_sebo=0) Özel Kodu SEBO boş gönderince silinmez', (string)(kf_ek_oku($db, $b1Yeni)['ozel_kodu'] ?? '') === 'YEREL1', $goster(kf_ek_oku($db, $b1Yeni)));

siparis_test_bitir();
