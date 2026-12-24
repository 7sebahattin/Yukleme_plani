<?php
// =========================================================
// scripts/hks_belirsiz_onay_smoke.php — Hal Kayıt "Gönderildi say" (v699)
//
// SADECE CLI. Canlı DB'ye DOKUNMAZ, ağ çağrısı YAPMAZ: bellek içi SQLite + GERÇEK fonksiyonlar.
// taslak_lib.php MySQL istediği için kullanılan fonksiyonları kaynaktan ayıklanır; api.php'nin
// belirsiz_kunyeler / belirsiz_gonderildi_say / belirsiz_isaret_kapat case gövdeleri kaynaktan
// ayıklanıp GERÇEKTEN çalıştırılır. HKS sorguları taklittir. Örnekler sentetiktir.
//
//   php scripts/hks_belirsiz_onay_smoke.php   → çıkış kodu 0 = tüm testler geçti
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('log_errors', '1');
ini_set('error_log', sys_get_temp_dir() . '/hks_belirsiz_onay_smoke.log');
$KOK = dirname(__DIR__);

$PDO_TEST = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$PDO_TEST->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);
function db(): PDO { global $PDO_TEST; return $PDO_TEST; }
function current_user(): ?array { return ['id' => 7, 'username' => 'ornek', 'display_name' => 'ÖRNEK ONAYLAYAN']; }
function hks_tablo($ad) { return 'hks_' . $ad; }
function hks_kv_oku($a, $v = null) {
    $st = db()->prepare('SELECT deger FROM hks_kv WHERE anahtar = ?'); $st->execute([$a]);
    $r = $st->fetchColumn(); return $r === false ? $v : json_decode($r, true);
}
function hks_kv_yaz($a, $d) { db()->prepare('REPLACE INTO hks_kv (anahtar, deger) VALUES (?, ?)')->execute([$a, json_encode($d, JSON_UNESCAPED_UNICODE)]); }
function hks_kv_sil($a) { db()->prepare('DELETE FROM hks_kv WHERE anahtar = ?')->execute([$a]); }
function hks_kv_onekli($o) {
    $out = [];
    foreach (db()->query('SELECT anahtar, deger FROM hks_kv') as $r) if (strncmp($r['anahtar'], (string)$o, strlen((string)$o)) === 0) $out[$r['anahtar']] = json_decode($r['deger'], true);
    return $out;
}
function hks_firma_bul($id) { return $id === 'f1' ? ['id' => 'f1', 'vergiNo' => '1111111111'] : null; }
// HKS taklidi: $GLOBALS['HKS'] = ['toplu' => satırlar|Exception, 1 => ..., 2 => ...]
$GLOBALS['HKS'] = []; $GLOBALS['CAGRI'] = [];
function hks_sahte($k) { $GLOBALS['CAGRI'][] = $k; $x = $GLOBALS['HKS'][$k] ?? []; if ($x instanceof Throwable) throw $x; return $x; }
// Ağ yerine geçen iki kaynak (hks_belirsiz_hks_sorgula'nın enjekte noktaları).
function sahte_toplu($gun, $pl, $bel) { return $gun === date('Y-m-d') ? hks_sahte('toplu') : []; }
function sahte_yaptigim(string $gun, int $tur) { return $gun === date('Y-m-d') ? hks_sahte($tur) : []; }

$fail = 0;
function ok(string $ad, bool $c, string $ipucu = ''): void {
    global $fail; if (!$c) $fail++;
    printf("%-96s %s%s\n", $ad, $c ? 'OK' : '*** FAIL', $c ? '' : "\n    → $ipucu");
}

require_once "$KOK/config/helpers.php";
$src = (string)file_get_contents("$KOK/halkayit/taslak_lib.php");
$ayik = '';
foreach (['hks_tr_normalize', 'hks_uret_sevk_mi', 'hks_bildirim_turu_kodu'] as $fn) {
    if (!preg_match('/^function ' . $fn . '\(.*?^\}/ms', $src, $m)) { fwrite(STDERR, "$fn bulunamadı\n"); exit(1); }
    $ayik .= $m[0] . "\n";
}
$tmp = tempnam(sys_get_temp_dir(), 'hksbo'); file_put_contents($tmp, "<?php\n" . $ayik); require $tmp; unlink($tmp);
require_once "$KOK/config/buyuk_harf.php";
require_once "$KOK/halkayit/tekrar_gonder_lib.php";
require_once "$KOK/halkayit/belirsiz_gonderim_lib.php";
require_once "$KOK/halkayit/belirsiz_onay_lib.php";
require_once "$KOK/config/beyansiz_yukleme.php";

$db = db();
foreach ([
    "CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, action TEXT, module TEXT, record_id INT, old_values TEXT, new_values TEXT, ip TEXT, user_agent TEXT)",
    "CREATE TABLE hks_kv (anahtar VARCHAR(60) PRIMARY KEY, deger TEXT)",
    "CREATE TABLE hks_gonderilenler (id VARCHAR(40) PRIMARY KEY, zaman DATETIME, firma_id TEXT, firma_ad TEXT, plaka TEXT, belge_no TEXT, ulke_ad TEXT, urun_ad TEXT,
       adet INT, toplam_kg REAL, fiyat REAL, rusum REAL, hata_sayisi INT, genel_hata TEXT, bildirim_turu TEXT, veri TEXT)",
    "CREATE TABLE hks_taslaklar (id VARCHAR(40) PRIMARY KEY, zaman DATETIME, firma_id TEXT, firma_ad TEXT, veri TEXT)",
    "CREATE TABLE customs_declarations (id INTEGER PRIMARY KEY AUTOINCREMENT, party_no TEXT, status TEXT, hks_durum TEXT, vehicle_plate TEXT, updated_at DATETIME, updated_by INT, deleted_at DATETIME, hks_urun_id TEXT)",
    "CREATE TABLE beyan_hks_bildirim (id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT NOT NULL, hks_firma_id TEXT, hks_firma_ad TEXT, taslak_id TEXT, gonderim_id TEXT,
       durum TEXT NOT NULL DEFAULT 'taslak', urun_id TEXT, urun_ad TEXT, ulke_id TEXT, ulke_ad TEXT, plaka TEXT, kg REAL, fiyat REAL, hata_metni TEXT, created_by INT, created_at DATETIME, updated_at DATETIME)",
] as $ddl) $db->exec($ddl);

// ── api.php case gövdeleri ──
class HksYanit extends Exception { public $kod; public $veri; }
function hks_json_cikti($v, $k = 200) { $y = new HksYanit('y'); $y->kod = $k; $y->veri = $v; throw $y; }
$api = (string)file_get_contents("$KOK/halkayit/api.php");
$govde = function (string $bas) use ($api): string {
    $p = strpos($api, $bas); if ($p === false) { fwrite(STDERR, "$bas yok\n"); exit(1); }
    $p += strlen($bas); $son = strpos($api, "\n    case '", $p);
    $s = substr($api, $p, $son - $p);
    return substr($s, 0, strrpos($s, '}'));
};
$SAY = $govde("    case 'belirsiz_gonderildi_say': {");
// Case gövdesi olduğu gibi çalışır; yalnız ağ çağrısı taklide yönlendirilir.
$SAY = str_replace('hks_belirsiz_hks_sorgula($cfg, $gun, $pl, $bel)', "hks_belirsiz_hks_sorgula(\$cfg, \$gun, \$pl, \$bel, 'sahte_toplu', 'sahte_yaptigim')", $SAY, $__n);
if ($__n !== 1) { fwrite(STDERR, "sorgu çağrısı bulunamadı\n"); exit(1); }
$KAPAT = $govde("    case 'belirsiz_isaret_kapat': {");
function calistir(string $kod, string $action, array $g): array {
    $db = db(); $__hks_user = current_user();
    try { eval($kod); } catch (HksYanit $y) { return [$y->kod, $y->veri]; }
    return [0, null];
}
$kunyeler = fn(array $g) => calistir($SAY, 'belirsiz_kunyeler', $g);
$say = fn(array $g) => calistir($SAY, 'belirsiz_gonderildi_say', $g);

$BUGUN = date('Y-m-d');
$sira = 0;
$kur = function (string $plaka = '33TST01', array $ekOrtak = [], bool $isaret = true, float $kg = 21000) use ($db, &$sira, $BUGUN): string {
    $id = 't' . (1766580000000 + ++$sira);   // gerçek id uzunluğu
    $db->prepare('INSERT INTO hks_taslaklar VALUES (?,?,?,?,?)')->execute([$id, "$BUGUN 09:00:00", 'f1', 'ÖRNEK FİRMA', json_encode([
        'satirlar' => [['kunyeNo' => '1', 'miktar' => $kg]],
        'ortak' => $ekOrtak + ['plaka' => $plaka, 'belgeNo' => '', 'urunAd' => 'Nar', 'ulkeAd' => 'Rusya', 'fiyat' => 25, 'ikinciTc' => '10000000146'],
    ], JSON_UNESCAPED_UNICODE)]);
    if ($isaret) hks_belirsiz_isaretle('f1', $id, $plaka, '', $kg, 'x', 'istisna', $BUGUN, "$BUGUN 10:00:00", ['id' => 3, 'ad' => 'ÖRNEK GÖNDEREN']);
    return $id;
};
$k = fn(string $no, float $kg, string $urun = 'NAR', ?float $rusum = null, string $pl = '33 TST 01') =>
    ['kunyeNo' => $no, 'urun' => $urun, 'miktar' => $kg, 'birim' => 'Kg', 'tarih' => $BUGUN, 'bildirimci' => 'ÖRNEK', 'plaka' => $pl, 'belgeNo' => '', 'rusum' => $rusum];
$hks = function ($toplu, $bir = [], $iki = []) { $GLOBALS['HKS'] = ['toplu' => $toplu, 1 => $bir, 2 => $iki]; $GLOBALS['CAGRI'] = []; };
$taslakVar = fn(string $id) => (bool)$db->query("SELECT COUNT(*) FROM hks_taslaklar WHERE id='$id'")->fetchColumn();
$gonSay = fn() => (int)$db->query('SELECT COUNT(*) FROM hks_gonderilenler')->fetchColumn();

echo "── iki kaynak ──\n";
$hks([$k('100', 1)], [$k('100', 1, 'NAR', 5.5), $k('999', 1, 'NAR', 1, '07BSK07')], [$k('101', 2, 'NAR', 0.0)]);
$r = hks_belirsiz_hks_sorgula([], $BUGUN, '33TST01', '', 'sahte_toplu', 'sahte_yaptigim');
ok('kaynaklar birleşir; başka plakanın künyesi girmez; KunyeTuru 1 ve 2 sorulur',
    array_column($r['satirlar'], 'kunyeNo') === ['100', '101'] && $r['eksik'] === false && $GLOBALS['CAGRI'] === ['toplu', 1, 2], json_encode($r));
ok('rüsum ikinci kaynaktan gelir; 0 TL bilinen değerdir', $r['satirlar'][0]['rusum'] === 5.5 && $r['satirlar'][1]['rusum'] === 0.0);
$hks([$k('100', 1)], new Exception('zaman aşımı'));
$r = hks_belirsiz_hks_sorgula([], $BUGUN, '33TST01', '', 'sahte_toplu', 'sahte_yaptigim');
ok('ikinci kaynak okunamadı → eksik, sahiplik bilinmiyor (null)', $r['eksik'] === true && $r['satirlar'][0]['benim'] === null);
$hks([$k('100', 1)]);
$r = hks_belirsiz_hks_sorgula([], $BUGUN, '33TST01', '', 'sahte_toplu', 'sahte_yaptigim');
ok('kendi bildirimlerimizde olmayan künye işaretlenir (benim=false)', $r['satirlar'][0]['benim'] === false);
$hks(new Exception('ağ'));
$firladi = false; try { hks_belirsiz_hks_sorgula([], $BUGUN, '33TST01', '', 'sahte_toplu', 'sahte_yaptigim'); } catch (Throwable $e) { $firladi = true; }
ok('ilk kaynak hata verirse FIRLATIR (fail-closed)', $firladi);

echo "\n── tam eşleşme ──\n";
$id = $kur();
$tam = [$k('3601000000000000111', 20000, 'NAR', 100.5), $k('3601000000000000121', 1000, 'NAR', 10.0)];
$hks($tam, $tam);
[$kod, $v] = $kunyeler(['id' => $id, 'firmaId' => 'f1']);
ok('aday listesi: 2 künye, taslak özeti, deneme zamanı', $kod === 200 && count($v['kunyeler']) === 2 && $v['taslak']['kg'] == 21000 && $v['denemeZamani'] === "$BUGUN 10:00:00", json_encode($v));
ok('aday listesi hiçbir şey yazmaz', $taslakVar($id) && $gonSay() === 0);
[$kod, $v] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000111', '3601000000000000121']]);
ok('gönderildi sayıldı', $kod === 200 && !empty($v['tamam']) && $v['uyari'] === '', json_encode($v, JSON_UNESCAPED_UNICODE));
$g = $db->query('SELECT * FROM hks_gonderilenler')->fetch(); $gv = json_decode($g['veri'], true);
ok('Gönderilenler: zaman = deneme zamanı, kg/adet/rüsum HKS\'ten', $g['zaman'] === "$BUGUN 10:00:00" && (float)$g['toplam_kg'] === 21000.0 && (int)$g['adet'] === 2 && (float)$g['rusum'] === 110.5 && (int)$g['hata_sayisi'] === 0);
ok('Gönderilenler: künyeler + tür + ülke + gönderen (denemeyi yapan)', $gv['yeniKunyeler'] === ['3601000000000000111', '3601000000000000121'] && $g['bildirim_turu'] === 'SATIS' && $g['ulke_ad'] === 'Rusya' && $gv['gonderen']['ad'] === 'ÖRNEK GÖNDEREN');
ok('onay izi: onaylayan ayrı, kilolar, zamanlar', $gv['belirsizOnay']['kullanici']['ad'] === 'ÖRNEK ONAYLAYAN' && $gv['belirsizOnay']['taslakKg'] == 21000 && $gv['belirsizOnay']['hksKg'] == 21000 && $gv['belirsizOnay']['denemeZamani'] === "$BUGUN 10:00:00");
ok('"Tekrar gönder" kopyası var, kişisel alan taşımaz', !empty($gv['kopya']) && strpos(json_encode($gv['kopya']), 'ikinciDogum') === false);
ok('taslak ve işaret kalktı', !$taslakVar($id) && hks_belirsiz_liste_firma('f1', $BUGUN) === []);
$a = $db->query("SELECT * FROM audit_log WHERE action='hks_gonderildi_say'")->fetch(); $av = json_decode($a['new_values'] ?? '', true);
ok('audit: modül, taslak/gönderim id, künyeler, kilolar', $a && $a['module'] === 'hks_belirsiz' && $av['taslak_id'] === $id && $av['gonderim_id'] === $g['id'] && count($av['kunyeler']) === 2 && $av['hks_kg'] == 21000, (string)($a['new_values'] ?? ''));
ok('audit: TC yok', strpos((string)$a['new_values'], '10000000146') === false);
[$kod] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000111']]);
ok('ikinci basış → 404, kayıt tek', $kod === 404 && $gonSay() === 1);

echo "\n── reddedilenler (hiçbir şey değişmez) ──\n";
$n0 = $gonSay();
$degismedi = fn(string $id) => $taslakVar($id) && $gonSay() === $n0 && !$db->inTransaction();
$id = $kur('33TST01');
$hks($tam, $tam);
[$kod, $v] = $kunyeler(['id' => $id, 'firmaId' => 'f1']);
ok('Gönderilenler\'de olan künye aday değildir', $kod === 200 && $v['kunyeler'] === []);
[$kod] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000111']]);
ok('aynı künye ikinci taslağa yazılamaz → 409', $kod === 409 && $degismedi($id));
$yeni = [$k('3601000000000000300', 21000, 'NAR', 1.0)]; $hks($yeni, $yeni);
[$kod] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000300', '3601000000000000301']]);
ok('HKS\'te olmayan künye seçilmişse → 409', $kod === 409 && $degismedi($id));
[$kod] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => []]);
ok('künye seçilmemişse → 400', $kod === 400 && $degismedi($id));
[$kod] = $say(['id' => $id, 'firmaId' => 'f2', 'kunyeler' => ['3601000000000000300']]);
ok('başka firma → 404', $kod === 404 && $degismedi($id));
$hks(new Exception('zaman aşımı'));
[$kod, $v] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000300']]);
ok('HKS sorgu hatası → 409, hiçbir şey değişmez', $kod === 409 && strpos($v['hata'], 'doğrulanamadı') !== false && $degismedi($id));
[$kod] = $kunyeler(['id' => $id, 'firmaId' => 'f1']);
ok('aday listesinde HKS sorgu hatası → 409', $kod === 409);
$idIsaretsiz = $kur('07TST07', [], false);
$bs = [$k('3601000000000000400', 21000, 'NAR', 1.0, '07TST07')]; $hks($bs, $bs);
[$kod] = $say(['id' => $idIsaretsiz, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000400']]);
ok('belirsiz işareti olmayan taslak → 409', $kod === 409 && $taslakVar($idIsaretsiz) && $gonSay() === $n0);
$idKomsu = $kur('33TST01', [], false);
$hks($yeni, $yeni);
[$kod] = $say(['id' => $idKomsu, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000300']]);
ok('aynı plakalı BAŞKA taslağın işaretiyle kapatılamaz → 409', $kod === 409 && $taslakVar($idKomsu) && $gonSay() === $n0);
// sorgu sürerken taslak gönderim için sahiplenildi
$t = $db->query("SELECT * FROM hks_taslaklar WHERE id='$id'")->fetch();
$tablolar = ['taslaklar' => 'hks_taslaklar', 'gonderilenler' => 'hks_gonderilenler', 'kv' => 'hks_kv'];
$r = hks_belirsiz_gonderildi_say($db, $t, $tablolar, ['3601000000000000300'], '', function () use ($db, $id, $yeni) {
    $db->exec("UPDATE hks_taslaklar SET veri = veri || ' ' WHERE id='$id'");
    return ['satirlar' => $yeni, 'eksik' => false];
}, ['id' => 7, 'ad' => 'X'], 'SATIS');
ok('sorgu sürerken taslak değiştiyse → 409, geri alınır', ($r['kod'] ?? 0) === 409 && $degismedi($id));
// eşzamanlı: künye kv'de başka işlemce tutulmuş
hks_kv_yaz(HKS_BELIRSIZ_KUNYE_ONEK . md5('f1|3601000000000000300'), ['gonderimId' => 'gX']);
$hks($yeni, $yeni);
[$kod, $v] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000300']]);
ok('künye eşzamanlı başka kayda yazılmışsa → 409, taslak geri gelir', $kod === 409 && $degismedi($id), json_encode($v));
hks_kv_sil(HKS_BELIRSIZ_KUNYE_ONEK . md5('f1|3601000000000000300'));

echo "\n── fark ve açıklama ──\n";
$fark = [$k('3601000000000000500', 15000, 'NAR', null)]; $hks($fark, $fark);
[$kod, $v] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000500'], 'aciklama' => ' x ']);
ok('kilo farkı + açıklama yok/kısa → 422', $kod === 422 && strpos($v['hata'], 'Kilo') !== false && $degismedi($id));
[$kod, $v] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000500'], 'aciklama' => 'bir satır eksik işlendi']);
$g = $db->query('SELECT * FROM hks_gonderilenler ORDER BY rowid DESC LIMIT 1')->fetch(); $gv = json_decode($g['veri'], true);
ok('açıklamayla geçer; kg HKS\'ten; açıklama BÜYÜK HARF', $kod === 200 && (float)$g['toplam_kg'] === 15000.0 && $gv['belirsizOnay']['aciklama'] === 'BİR SATIR EKSİK İŞLENDİ', json_encode($gv['belirsizOnay'], JSON_UNESCAPED_UNICODE));
ok('rüsum okunamadıysa NULL + bilinmiyor bayrağı (0 yazılmaz)', $g['rusum'] === null && $gv['belirsizOnay']['rusumBilinmiyor'] === true && $v['rusum'] === null);
$oz = ['urun' => 'Nar', 'kg' => 100, 'plaka' => '', 'belgeNo' => ''];
ok('farklar: tam uyum boş; 1 kg tolerans', hks_belirsiz_farklar($oz, [$k('1', 100.6)]) === []);
ok('farklar: ürün / birim / başkasının bildirimi ayrı ayrı söylenir', count(hks_belirsiz_farklar($oz, [['birim' => 'Adet', 'benim' => false] + $k('1', 100, 'ELMA')])) === 3);

echo "\n── beyan bağı ──\n";
$db->exec("INSERT INTO customs_declarations (id, party_no, status, hks_durum) VALUES (5, 'P-5', 'beyan_acildi', 'taslak')");
$id = $kur('34BYN34', ['kaynak' => ['tip' => 'beyan', 'beyanId' => 5, 'partiNo' => 'P-5']]);
$db->prepare("INSERT INTO beyan_hks_bildirim (beyan_id, taslak_id, durum) VALUES (5, ?, 'taslak')")->execute([$id]);
$by = [$k('3601000000000000600', 21000, 'NAR', 1.0, '34BYN34')]; $hks($by, $by);
[$kod, $v] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000600']]);
$b = $db->query('SELECT * FROM beyan_hks_bildirim WHERE beyan_id = 5')->fetch();
ok('beyan bağı "gonderildi" + gönderim id\'si, uyarı yok', $kod === 200 && $b['durum'] === 'gonderildi' && $b['gonderim_id'] === $v['id'] && $v['uyari'] === '', json_encode([$v, $b], JSON_UNESCAPED_UNICODE));
$id = $kur('35BYN35', ['kaynak' => ['tip' => 'beyan', 'beyanId' => 77, 'partiNo' => 'P-7']]);
$by = [$k('3601000000000000601', 21000, 'NAR', 1.0, '35BYN35')]; $hks($by, $by);
[$kod, $v] = $say(['id' => $id, 'firmaId' => 'f1', 'kunyeler' => ['3601000000000000601']]);
ok('beyan bağı kurulamadıysa kayıt yine yazılır ama UYARI döner', $kod === 200 && !empty($v['tamam']) && $v['uyari'] !== '');

echo "\n── \"HKS'te kontrol ettim\" ──\n";
$id = $kur('36KPT36'); $komsu = $kur('36KPT36');
$is = hks_belirsiz_taslak_isaretleri(hks_belirsiz_liste_firma('f1', $BUGUN), $id, '36KPT36', '', $BUGUN, [$id => true, $komsu => true])[0];
[$kod] = calistir($KAPAT, 'belirsiz_isaret_kapat', ['firmaId' => 'f1', 'isaretId' => $is['id']]);
$kalan = array_column(array_filter(hks_belirsiz_liste_firma('f1', $BUGUN), fn($m) => $m['pk'] === '36KPT36'), 'taslakId');
ok('yalnız o taslağın işareti kapanır; aynı plakalı başka taslağınki kalır', $kod === 200 && $kalan === [$komsu], json_encode($kalan));

echo "\n── yetki ve kaynak denetimi ──\n";
foreach (['hks_csrf_muaf_eylemler\(\): array', 'hks_eylem_sinifi\(string \$action, array \$g\): string', 'hks_eylem_icerigi\(string \$action[^)]*\): \?string'] as $f) {
    if (preg_match('/^function ' . $f . ' \{.*?^\}/ms', $api, $m)) eval($m[0]); else ok("bulundu: $f", false);
}
foreach (['belirsiz_kunyeler', 'belirsiz_gonderildi_say'] as $e) {
    ok("$e: Düzenle izni + içerik anahtarı + CSRF", hks_eylem_sinifi($e, []) === 'edit' && hks_eylem_icerigi($e, []) === 'belirsiz_gonderildi' && !in_array($e, hks_csrf_muaf_eylemler(), true));
}
$kat = (string)file_get_contents("$KOK/config/role_content.php");
ok("Roller kutusu varsayılan KAPALI (since = 0)", (bool)preg_match("/'ui\.hks\.belirsiz_gonderildi' => \\\$i\(.*, 'dugme', 'hks\.edit', false, .*, 0\),/", $kat));
ok('eski role kendiliğinden açılmaz', !in_array('ui.hks.belirsiz_gonderildi', role_content_expand(['hks.access', 'hks.read', 'hks.edit', 'hks.create']), true));
$lib = preg_replace('#//.*#', '', (string)file_get_contents("$KOK/halkayit/belirsiz_onay_lib.php"));
ok('lib bildirim göndermez, çıktı basmaz', !preg_match('/hks_bildirim_kaydet|hks_soap_cagir|curl_|\b(echo|exit|die)\b/', $lib));
ok('case gövdesi bildirim göndermez', strpos($SAY, 'hks_bildirim_kaydet') === false);
ok('.htaccess lib\'i iki sözdiziminde kapatır', substr_count((string)file_get_contents("$KOK/halkayit/.htaccess"), 'belirsiz_onay_lib') >= 2);

echo $fail === 0 ? "\nTÜM TESTLER GEÇTİ\n" : "\n$fail TEST BAŞARISIZ\n";
exit($fail === 0 ? 0 : 1);
