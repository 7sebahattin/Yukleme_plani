<?php
// =========================================================
// scripts/beyan_kalem_ui_smoke.php — KALEMLİ BEYAN formu / kayıt uçları (v644, UI katmanı)
//
// SADECE CLI. Canlı DB'ye HİÇ dokunmaz: bellek içi SQLite + stub auth; sayfalar GERÇEKTEN çalıştırılır
// (beyan_create.php / beyan_edit.php / beyan_parse.php / beyan_kopyala.php / beyan_bulk_save.php).
// beyan_kalem_migrate() YALNIZ bu test veritabanında çalışır (migrate.php kartı gerçek DB'de açık GO ister).
//
//   php scripts/beyan_kalem_ui_smoke.php   → çıkış 0 = hepsi geçti
//
// Kapsam: tablo YOKKEN form/POST eskisi gibi · "Ürün ekle" arayüzü (blok, şablon, toplam şeridi, hata sonrası
// form) · oluştur 3 kalem (örnek WhatsApp mesajı: palet 26 / kasa 2800 / brüt 17212 / net 15018) · hatalı kalemde
// beyan satırı YAZILMAZ · düzenleme (1. blok = kalem#1, toplamlar gösterilmez; kaldır; tek ürüne indir; tek→kalemli;
// eski token) · Metni Ayrıştır `kalemler` · Kopyala · toplu kayıt · yetki.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__);
require_once $ROOT . '/config/role_permission_matrix.php';
$LOG = sys_get_temp_dir() . '/beyan_kalem_ui_smoke.log';
ini_set('log_errors', '1');
ini_set('error_log', $LOG);

// ── SQLite + auth stub'ları (helpers.php'den ÖNCE) ────────────────────────
$PDO_TEST = new PDO('sqlite::memory:');
$PDO_TEST->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$PDO_TEST->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$PDO_TEST->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);
function db(): PDO { global $PDO_TEST; return $PDO_TEST; }

$PERMS = ['beyan.read', 'beyan.write', 'beyan.delete', 'records.write', 'maliyet.read', 'ui.beyan.metin_ayristir', 'ui.beyan.taslak_olustur'];
function current_user(): ?array { return ['id' => 1, 'username' => 'test', 'display_name' => 'Test']; }
function can(string $p): bool { global $PERMS; return in_array($p, role_matrix_expand_permissions(beyan_expand_role_permissions($PERMS)), true); }
function is_admin(): bool { return false; }
function require_login(): array { return current_user(); }
function forbidden($m = ''): void { throw new RuntimeException('forbidden: ' . $m); }
function active_depot(): ?string { return 'DEPO'; }
function enforce_active_depot(): void {}
function depot_options(): array { return ['DEPO']; }
function depot_visible_to_user(?string $d): bool { return true; }
function user_allowed_depots(): array { return ['DEPO']; }
function depo_sql_records(string $a = 'r'): array { return ['', []]; }
function depo_sql_records_in(string $a = 'r'): array { return ['', []]; }
function depo_sql_column(string $c): array { return ['', []]; }
function depo_sql_in(string $c): array { return ['', []]; }
function user_primary_role(): ?array { return ['slug' => 'operator', 'label' => 'Operatör']; }

require_once $ROOT . '/config/helpers.php';
// Oturum, ilk çıktıdan ÖNCE başlatılmalı (CLI'da sonradan session_start uyarı verir)
app_session_start();
csrf_token();

// ── Şema (beyan_ui_smoke ile aynı) ────────────────────────────────────────
db()->exec("CREATE TABLE customs_declarations (
  id INTEGER PRIMARY KEY AUTOINCREMENT, raw_text TEXT, unmatched_text TEXT,
  declaration_title TEXT, company_name TEXT, company_address TEXT,
  transport_type TEXT, vehicle_plate TEXT, line_type TEXT, party_no TEXT,
  pallet_count INT, product_name TEXT, product_variety TEXT,
  gross_kg REAL, net_kg REAL, crate_count INT, crate_type TEXT,
  exit_depot TEXT, contact_person TEXT, buyer_name TEXT, brand TEXT,
  status TEXT DEFAULT 'beyan_acildi', analysis_note TEXT,
  sample_taken_at TEXT, analysis_result_at TEXT, loading_record_id INT,
  hks_durum TEXT, hks_firma_id TEXT, hks_urun_id TEXT, hks_urun_ad TEXT,
  hks_ulke_id TEXT, hks_ulke_ad TEXT, note TEXT, sample_gross_kg REAL, sample_net_kg REAL, sample_crate_type TEXT, sample_crate_count INTEGER, tractor_plate TEXT, sender_company_name TEXT, driver_name TEXT, driver_phone TEXT,
  created_by INT, updated_by INT, created_at TEXT DEFAULT '2026-10-20 10:00',
  updated_at TEXT, deleted_at TEXT)");
db()->exec("CREATE TABLE beyan_hks_bildirim (
  id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT, hks_firma_id TEXT,
  hks_firma_ad TEXT, taslak_id TEXT, gonderim_id TEXT, durum TEXT,
  urun_id TEXT, urun_ad TEXT, ulke_id TEXT, ulke_ad TEXT, plaka TEXT,
  kg REAL, fiyat REAL, hata_metni TEXT, created_by INT,
  created_at TEXT DEFAULT '2026-10-20 10:00', updated_at TEXT)");
db()->exec("CREATE TABLE hks_eslesme (id INTEGER PRIMARY KEY AUTOINCREMENT,
  tip TEXT, kaynak_norm TEXT, hks_id TEXT, hks_ad TEXT, kullanim INT, updated_at TEXT)");
db()->exec("CREATE TABLE hks_kv (anahtar TEXT PRIMARY KEY, deger TEXT)");
db()->exec("CREATE TABLE hks_firmalar (id TEXT PRIMARY KEY, ad TEXT, vergi_no TEXT)");
db()->exec("CREATE TABLE hks_gonderilenler (id TEXT PRIMARY KEY, zaman TEXT, firma_id TEXT, urun_ad TEXT, fiyat REAL)");
db()->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT,
  type TEXT DEFAULT 'yukleme', tarih TEXT, firma TEXT, parti_no TEXT, alici TEXT,
  ulasim TEXT, gumruk TEXT, urun TEXT, durum TEXT, locked_at TEXT,
  urun_sahibi_id INT, on_plaka TEXT, arka_plaka TEXT, gidecek_ulke TEXT)");
db()->exec("CREATE TABLE material_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, type TEXT, is_active INT DEFAULT 1, color TEXT)");
db()->exec("CREATE TABLE cost_sheets (id INTEGER PRIMARY KEY AUTOINCREMENT, record_id INT, sheet_no TEXT, sale_unit_price REAL, currency_code TEXT, currency_rate REAL, deleted_at TEXT)");
db()->exec("CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, action TEXT, module TEXT, record_id INT, old_values TEXT, new_values TEXT, ip TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
db()->prepare("INSERT INTO hks_kv (anahtar, deger) VALUES ('listeler_cache', ?)")
   ->execute([json_encode([
        'zaman'   => '2026-10-20T10:00:00+03:00',
        'urunler' => [['id' => '101', 'ad' => 'Nar'], ['id' => '202', 'ad' => 'Biber Salçalık (Kapya)'], ['id' => '303', 'ad' => 'Limon'],
                      ['id' => '10', 'ad' => 'Kayısı'], ['id' => '11', 'ad' => 'Kiraz']],
        'ulkeler' => [['id' => '20', 'ad' => 'Rusya']],
        'sifatlar' => [['id' => '7', 'ad' => 'İhracat']],
        'bildirimTurleri' => [['id' => '5', 'ad' => 'Satış']],
        'isletmeTurleri' => [['id' => '3', 'ad' => 'Yurt Dışı']],
   ], JSON_UNESCAPED_UNICODE)]);
db()->exec("INSERT INTO hks_firmalar (id,ad,vergi_no) VALUES ('f1','TEST FİRMA','1234567890')");

// ── Test yardımcıları ─────────────────────────────────────────────────────
$fail = 0;
$say = 0;
function ok(string $ad, bool $c, string $ipucu = ''): void {
    global $fail, $say;
    $say++;
    if (!$c) $fail++;
    printf("%-78s %s%s\n", $ad, $c ? 'OK' : '*** FAIL', $c ? '' : "\n    → " . $ipucu);
}
class SmokeCikis extends RuntimeException {}
function smoke_hdr(string $h, bool $replace = true, int $code = 0): void { $GLOBALS['__SMOKE_HDR'][] = $h; }
function kaynak_hazirla(string $script): string {
    global $ROOT;
    $src = (string)file_get_contents($ROOT . '/' . $script);
    $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth)\.php';\s*$/m", '', $src);
    $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
    $src = str_replace("__DIR__ . '/_beyan_form.php'", var_export($ROOT . '/_beyan_form.php', true), $src);
    $src = preg_replace('/\bheader\(/', 'smoke_hdr(', $src);
    $src = preg_replace('/\bexit;/', "throw new SmokeCikis('exit');", $src);
    // Sayfa içinde tanımlı işlevler (beyan_parse.php) ikinci include'da çakışmasın: her çalıştırmada yeniden adlandır
    static $n = 0;
    $n++;
    if (preg_match_all('/^function\s+([a-z_0-9]+)\s*\(/mi', $src, $fm)) {
        foreach (array_unique($fm[1]) as $fn) $src = preg_replace('/\b' . preg_quote($fn, '/') . '\s*\(/', $fn . '_r' . $n . '(', $src);
        foreach (array_unique($fm[1]) as $fn) $src = str_replace("'" . $fn . "'", "'" . $fn . '_r' . $n . "'", $src);
    }
    return $src;
}
/** Sayfayı GET ya da POST ile çalıştırır. Dönüş: html + hdr (yönlendirmeler). */
function sayfa(string $script, string $yontem, array $post = [], array $get = [], ?string $govde = null): array {
    $tmp = sys_get_temp_dir() . '/beyan_kalem_ui_' . getmypid() . '_' . md5($script) . '.php';
    $src = kaynak_hazirla($script);
    if ($govde !== null) $src = str_replace("file_get_contents('php://input')", '$GLOBALS[\'__GOVDE\']', $src);
    file_put_contents($tmp, $src);
    $GLOBALS['__SMOKE_HDR'] = [];
    $GLOBALS['__GOVDE'] = $govde;
    $_GET = $get;
    $_POST = $yontem === 'POST' ? (['csrf' => csrf_token()] + $post) : [];
    $_SERVER['REQUEST_METHOD'] = $yontem;
    ob_start();
    try { include $tmp; }
    catch (SmokeCikis $e) { /* yönlendirme / exit */ }
    catch (Throwable $e) { ob_end_clean(); @unlink($tmp); $_SERVER['REQUEST_METHOD'] = 'GET'; return ['html' => '__HATA__' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), 'hdr' => $GLOBALS['__SMOKE_HDR']]; }
    $html = (string)ob_get_clean();
    @unlink($tmp);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    return ['html' => $html, 'hdr' => $GLOBALS['__SMOKE_HDR']];
}
function hatasiz(string $h): bool {
    return strncmp($h, '__HATA__', 8) !== 0 && stripos($h, 'Warning:') === false && stripos($h, 'Notice:') === false
        && stripos($h, 'Deprecated:') === false && stripos($h, 'Fatal error') === false;
}
function satir(int $id): array { return db()->query('SELECT * FROM customs_declarations WHERE id=' . $id)->fetch() ?: []; }
function kalem_say(int $id): int {
    try { return (int)db()->query('SELECT COUNT(*) FROM customs_declaration_items WHERE declaration_id=' . $id)->fetchColumn(); }
    catch (Throwable $e) { return -1; }
}
function kalem_satirlari(int $id): array {
    return db()->query('SELECT * FROM customs_declaration_items WHERE declaration_id=' . $id . ' ORDER BY sira')->fetchAll();
}
function son_beyan_id(): int { return (int)db()->query('SELECT MAX(id) FROM customs_declarations')->fetchColumn(); }
function beyan_say(): int { return (int)db()->query('SELECT COUNT(*) FROM customs_declarations')->fetchColumn(); }
function son_audit(string $action): ?array {
    $r = db()->query("SELECT * FROM audit_log WHERE action=" . db()->quote($action) . " ORDER BY id DESC LIMIT 1")->fetch();
    return $r ?: null;
}
function etiket_dengesi(string $html): array {
    $acik = $kapali = [];
    preg_match_all('/<(\/?)(div|table|tbody|thead|tr|td|th|form|dl|section|template|select)\b/i', $html, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) { $t = strtolower($m[2]); if ($m[1] === '/') $kapali[$t] = ($kapali[$t] ?? 0) + 1; else $acik[$t] = ($acik[$t] ?? 0) + 1; }
    $bozuk = [];
    foreach ($acik as $t => $n) if (($kapali[$t] ?? 0) !== $n) $bozuk[] = "$t: $n açık, " . ($kapali[$t] ?? 0) . " kapalı";
    return $bozuk;
}

// Örnek WhatsApp mesajı (kişisel isim YOK) — 3 kalem; toplam: palet 26 / kasa 2800 / brüt 17212 / net 15018
$MESAJ = "Yeni beyan\nLTD PROGRESI\nGÜRCİSTAN/KARAYOLU\n\n61-285 parti\n\n4 PALET  NAR HİCAZ\nBÜRÜT      : 3.716\nNET           : 3.328\nTAHTA      : 576 KASA\n\n"
       . "2 PALET  NAR HİCAZ\nBÜRÜT      : 1.866\nNET           : 1.730\nPLASTİK     : 288 KASA\n\n"
       . "20 PALET  KAPYA BİBER\nBÜRÜT      : 11.630\nNET           : 9.960\nPLASTİK     : 1.936 KASA\n                                   ALICI: LTD PROGRESI\nİLGİLİ: ANIL BEY\nÇıkış : RENOVA\n";

// Form POST'u: 1. ürün ana alanlarda, diğerleri items[N]
function kalemli_post(array $ek = null): array {
    $ek = $ek ?? [
        1 => ['product_name' => 'nar', 'product_variety' => 'hicaz', 'pallet_count' => '2', 'crate_count' => '288', 'crate_type' => 'plastik', 'gross_kg' => '1.866', 'net_kg' => '1.730'],
        2 => ['product_name' => 'kapya biber', 'product_variety' => '', 'pallet_count' => '20', 'crate_count' => '1.936', 'crate_type' => 'plastik', 'gross_kg' => '11.630', 'net_kg' => '9.960'],
    ];
    return [
        'party_no' => '61-285', 'status' => 'beyan_acildi', 'bk_alan' => '1',
        'product_name' => 'nar', 'product_variety' => 'hicaz', 'pallet_count' => '4', 'crate_count' => '576',
        'crate_type' => 'tahta', 'gross_kg' => '3.716', 'net_kg' => '3.328', 'brand' => 'ASYA',
        'items' => $ek,
    ];
}

// =========================================================================
echo "=== 1. Kalem tablosu YOKKEN: arayüz çizilmez, POST eskisi gibi ===\n";
$r = sayfa('beyan_create.php', 'GET');
ok('[yok] oluşturma formu render edildi', hatasiz($r['html']), substr($r['html'], 0, 300));
ok('[yok] "Ürün ekle" / data-bk2 / bk_alan / beyan_kalem.js YOK',
   strpos($r['html'], 'data-bk2') === false && strpos($r['html'], 'bk_alan') === false
   && strpos($r['html'], 'Ürün ekle') === false && strpos($r['html'], 'beyan_kalem.js') === false);
$once = beyan_say();
$r = sayfa('beyan_create.php', 'POST', kalemli_post());   // tablo yok: items/bk_alan yok sayılır
ok('[yok] items gönderilse bile TEK ürün kaydedilir (yönlendirme + tek satır)',
   hatasiz($r['html']) && $r['hdr'] !== [] && beyan_say() === $once + 1);
$id_yok = son_beyan_id();
$s = satir($id_yok);
ok('[yok] kayıt eski gibi: ana alanlar 1. ürünün kendisi (4 palet, NAR, HİCAZ, 3716/3328)',
   $s['product_name'] === 'NAR' && (int)$s['pallet_count'] === 4 && (float)$s['gross_kg'] === 3716.0 && (float)$s['net_kg'] === 3328.0 && kalem_say($id_yok) === -1,
   json_encode($s));
$r = sayfa('beyan_edit.php', 'GET', [], ['id' => (string)$id_yok]);
ok('[yok] düzenleme formunda da arayüz yok', hatasiz($r['html']) && strpos($r['html'], 'data-bk2') === false);

$r = sayfa('beyan_parse.php', 'POST', ['text' => $MESAJ]);
$j4 = json_decode($r['html'], true);
ok('[yok] Metni Ayrıştır: kalem tablosu YOKKEN `kalemler`/`items` eklenmez (eski ayrıştırma)', is_array($j4) && ($j4['ok'] ?? false) === true && !isset($j4['kalemler']) && !isset(($j4['parsed'] ?? [])['items']), substr($r['html'], 0, 200));

// =========================================================================
echo "\n=== 2. Migrate (YALNIZ test DB) → arayüz çizilir ===\n";
$mig = beyan_kalem_migrate(db());
ok('[migrate] tablo + kalem_id kolonu kuruldu', beyan_kalem_hazir(db()) === true && array_column($mig, 'durum') !== []);
$r = sayfa('beyan_create.php', 'GET');
$h = $r['html'];
ok('[form] oluşturma formu render edildi, PHP uyarısı yok', hatasiz($h), substr($h, 0, 300));
ok('[form] "＋ Ürün ekle" düğmesi + bk_alan işareti + JS (defer, yalnız bu sayfada)',
   strpos($h, 'data-bk2-ekle') !== false && strpos($h, '＋ Ürün ekle') !== false
   && preg_match('/<input type="hidden" name="bk_alan" value="1">/', $h) === 1
   && preg_match('/<script src="assets\/beyan_kalem\.js\?v=\d+" defer><\/script>/', $h) === 1);
ok('[form] ilk ürün MEVCUT alan adlarıyla kalır (product_name/hks_urun_id/pallet_count/gross_kg…)',
   preg_match('/name="product_name"/', $h) === 1 && preg_match('/<select[^>]*name="hks_urun_id"/', $h) === 1
   && preg_match('/name="pallet_count"/', $h) === 1 && preg_match('/name="crate_type"/', $h) === 1 && preg_match('/name="net_kg"/', $h) === 1);
ok('[form] yeni beyanda ek blok yok; toplam şeridi gizli; 1. ürün başlığı gizli',
   substr_count($h, 'data-bk2-blok') === 1 /* yalnız şablon içinde */ && preg_match('/data-bk2-toplam[^>]*hidden/', $h) === 1 && preg_match('/data-bk2-ilk hidden/', $h) === 1);
ok('[form] JS şablonu: items[__N__][...] alanları + Kaldır düğmesi + HKS seçimi',
   preg_match('/<template data-bk2-sablon>.*?name="items\[__N__\]\[product_name\]".*?name="items\[__N__\]\[hks_urun_id\]".*?name="items\[__N__\]\[net_kg\]".*?data-bk2-kaldir.*?<\/template>/s', $h) === 1
   || preg_match('/<template data-bk2-sablon>.*?data-bk2-kaldir.*?name="items\[__N__\]\[product_name\]".*?name="items\[__N__\]\[hks_urun_id\]".*?name="items\[__N__\]\[net_kg\]".*?<\/template>/s', $h) === 1);
ok('[form] toplam şeridi dört alan (palet/kasa/brüt/net)',
   preg_match('/data-bk2-t="pallet_count".*data-bk2-t="crate_count".*data-bk2-t="gross_kg".*data-bk2-t="net_kg"/s', $h) === 1);
ok('[form] HTML etiket dengesi', empty(etiket_dengesi($h)), implode(' | ', etiket_dengesi($h)));
ok('[form] ek blok girdileri büyük harf/öneri/inputmode kurallarına uyar (ASCII/e-posta alanı yok)',
   preg_match('/items\[__N__\]\[gross_kg\]"[^>]*inputmode="decimal"/', $h) === 1 && preg_match('/items\[__N__\]\[pallet_count\]"[^>]*inputmode="numeric"/', $h) === 1
   && preg_match('/items\[__N__\]\[product_name\]"[^>]*data-uppercase="tr"/', $h) === 1);

// =========================================================================
echo "\n=== 3. Oluştur: örnek mesajın 3 kalemi ===\n";
$once = beyan_say();
$r = sayfa('beyan_create.php', 'POST', kalemli_post());
ok('[oluştur] başarılı (yönlendirme beyan_view)', hatasiz($r['html']) && $r['hdr'] !== [] && str_contains($r['hdr'][0], 'beyan_view.php?id='), substr($r['html'], 0, 400));
$id3 = son_beyan_id();
ok('[oluştur] tek beyan satırı + 3 kalem satırı', beyan_say() === $once + 1 && kalem_say($id3) === 3);
$s = satir($id3);
ok('[oluştur] ana satır TOPLAM: palet 26 / kasa 2800 / brüt 17212 / net 15018 (eklenti ekran görüntüsüyle birebir)',
   (int)$s['pallet_count'] === 26 && (int)$s['crate_count'] === 2800 && (float)$s['gross_kg'] === 17212.0 && (float)$s['net_kg'] === 15018.0, json_encode($s));
ok('[oluştur] ana satır özeti: ürün "NAR + KAPYA BİBER", çeşit "HİCAZ", kasa cinsi "TAHTA + PLASTİK", HKS ürün NULL',
   $s['product_name'] === 'NAR + KAPYA BİBER' && $s['product_variety'] === 'HİCAZ' && $s['crate_type'] === 'TAHTA + PLASTİK'
   && $s['hks_urun_id'] === null && $s['hks_urun_ad'] === null, json_encode($s));
$k = kalem_satirlari($id3);
ok('[oluştur] kalem#1 = 1. blok (NAR/HİCAZ/4/576/TAHTA/3716/3328), büyük harf', $k[0]['product_name'] === 'NAR' && $k[0]['product_variety'] === 'HİCAZ'
   && (int)$k[0]['pallet_count'] === 4 && (int)$k[0]['crate_count'] === 576 && $k[0]['crate_type'] === 'TAHTA' && (float)$k[0]['gross_kg'] === 3716.0 && (float)$k[0]['net_kg'] === 3328.0 && (int)$k[0]['sira'] === 1, json_encode($k[0]));
ok('[oluştur] kalem#2 (items[1]) ve kalem#3 (items[2], "1.936" = 1936 kasa, Türkçe binlik)', (int)$k[1]['crate_count'] === 288 && $k[1]['crate_type'] === 'PLASTİK' && (int)$k[2]['crate_count'] === 1936
   && $k[2]['product_name'] === 'KAPYA BİBER' && (float)$k[2]['net_kg'] === 9960.0, json_encode([$k[1], $k[2]]));
ok('[oluştur] HKS ürünü SUNUCUDA çözüldü: NAR→101 (tam ad), KAPYA BİBER→202 (benzer ad)', $k[0]['hks_urun_id'] === '101' && $k[1]['hks_urun_id'] === '101' && $k[2]['hks_urun_id'] === '202'
   && $k[2]['hks_urun_ad'] === 'Biber Salçalık (Kapya)', json_encode(array_column($k, 'hks_urun_id')));
ok('[oluştur] marka (beyan düzeyi) ana satırda kaldı', $s['brand'] === 'ASYA');
$au = son_audit('beyan_create');
$yeni = json_decode((string)($au['new_values'] ?? ''), true) ?: [];
ok('[oluştur] audit: kalem_sayisi=3 + kalem özeti (kişisel veri yok)', ($yeni['kalem_sayisi'] ?? 0) === 3 && count($yeni['kalemler'] ?? []) === 3
   && ($yeni['kalemler'][2]['urun'] ?? '') === 'KAPYA BİBER' && !str_contains((string)($au['new_values'] ?? ''), 'driver'), (string)($au['new_values'] ?? ''));
$gelen = db()->query('SELECT COUNT(*) FROM hks_eslesme WHERE tip="urun"')->fetchColumn();
ok('[oluştur] otomatik eşleşen ürünler ÖĞRENİLMEZ (zehirli öğrenme yok)', (int)$gelen === 0);

// Elle HKS seçimi (ek blokta, otomatik eşleşmeyen ad): doğrulanır + öğrenilir; katalog dışı id reddedilir
$r = sayfa('beyan_create.php', 'POST', kalemli_post([1 => ['product_name' => 'ozel urun', 'hks_urun_id' => '303', 'pallet_count' => '1', 'net_kg' => '100', 'gross_kg' => '120']]));
$id_elle = son_beyan_id();
$ke = kalem_satirlari($id_elle);
ok('[hks] ek blokta elle seçilen HKS ürünü (Limon) kalemde saklanır', count($ke) === 2 && $ke[1]['hks_urun_id'] === '303' && $ke[1]['hks_urun_ad'] === 'Limon', json_encode($ke));
ok('[hks] elle seçim ÖĞRENİLDİ (hks_eslesme urun)', (int)db()->query('SELECT COUNT(*) FROM hks_eslesme WHERE tip="urun"')->fetchColumn() === 1);
$once = beyan_say();
$r = sayfa('beyan_create.php', 'POST', kalemli_post([1 => ['product_name' => 'ozel urun', 'hks_urun_id' => '99999', 'pallet_count' => '1']]));
ok('[hks] katalogda olmayan HKS id (uydurma) REDDEDİLİR; beyan yazılmaz', beyan_say() === $once && $r['hdr'] === []
   && str_contains($r['html'], 'HKS ürün kataloğunda olmayan'), substr($r['html'], 0, 200));

// =========================================================================
echo "\n=== 4. Hata: beyan satırı YAZILMAZ, form + ek bloklar korunur ===\n";
$once = beyan_say();
$kalem_once = (int)db()->query('SELECT COUNT(*) FROM customs_declaration_items')->fetchColumn();
$r = sayfa('beyan_create.php', 'POST', kalemli_post([
    1 => ['product_name' => 'nar', 'pallet_count' => '2', 'gross_kg' => '100', 'net_kg' => '200'],   // net > brüt
    2 => ['product_name' => 'limon', 'pallet_count' => '3'],
]));
$h = $r['html'];
ok('[hata] kalem hatası gösterilir ("2. ürün: Net KG, Brüt KG…"), yönlendirme yok', str_contains($h, '2. ürün: Net KG, Brüt KG değerinden büyük olamaz.') && $r['hdr'] === []);
ok('[hata] beyan satırı + kalem satırı YAZILMADI', beyan_say() === $once && (int)db()->query('SELECT COUNT(*) FROM customs_declaration_items')->fetchColumn() === $kalem_once);
ok('[hata] form yeniden çizildi: 2 ek blok (sunucu çizimi) + değerler korunur',
   preg_match_all('/<div class="bk2-blok" data-bk2-blok>/', $h) === 3 /* 2 ek + şablon */
   && preg_match('/name="items\[1\]\[net_kg\]"[^>]*value="200"/', $h) === 1 && preg_match('/name="items\[2\]\[product_name\]"[^>]*value="limon"/', $h) === 1
   && preg_match('/data-bk2-toplam(?![^>]*hidden)/', $h) === 1 && preg_match('/data-bk2-ilk(?! hidden)/', $h) === 1 && hatasiz($h));
ok('[hata] HTML etiket dengesi', empty(etiket_dengesi($h)), implode(' | ', etiket_dengesi($h)));
$r = sayfa('beyan_create.php', 'POST', kalemli_post(array_fill(1, 21, ['product_name' => 'nar', 'pallet_count' => '1'])));
ok('[hata] en fazla 20 ürün', str_contains($r['html'], 'En fazla 20 ürün') && $r['hdr'] === []);
// Birinci kalem hatası ana doğrulamayla ÇİFT gösterilmez
$r = sayfa('beyan_create.php', 'POST', ['net_kg' => '5', 'gross_kg' => '1'] + kalemli_post([1 => ['product_name' => 'limon', 'pallet_count' => '1']]));
ok('[hata] 1. ürün hatası tek kez gösterilir', substr_count($r['html'], 'Net KG, Brüt KG değerinden büyük olamaz.') === 1, (string)substr_count($r['html'], 'Net KG, Brüt KG değerinden büyük olamaz.'));

// Boş ek bloklar = eski tek ürün yolu
$once = beyan_say();
$r = sayfa('beyan_create.php', 'POST', kalemli_post([1 => ['product_name' => '', 'net_kg' => ''], 2 => []]));
$id_tek = son_beyan_id();
ok('[boş] boş ek bloklar atılır; beyan TEK ürünlü kaydedilir (kalem satırı yok)', beyan_say() === $once + 1 && kalem_say($id_tek) === 0
   && satir($id_tek)['product_name'] === 'NAR' && (int)satir($id_tek)['pallet_count'] === 4);
$r = sayfa('beyan_create.php', 'POST', ['bk_alan' => '1', 'party_no' => 'ESKI-1', 'product_name' => 'kayisi', 'status' => 'beyan_acildi', 'pallet_count' => '3']);
$id_eski = son_beyan_id();
ok('[eski] items HİÇ gönderilmeyen POST = eski davranış (tek ürün)', $r['hdr'] !== [] && kalem_say($id_eski) === 0 && satir($id_eski)['product_name'] === 'KAYİSİ', 'hdr=' . json_encode($r['hdr']) . ' ürün=' . (satir($id_eski)['product_name'] ?? '?') . ' ' . substr(strip_tags($r['html']), 0, 200));

// =========================================================================
echo "\n=== 5. Düzenleme ===\n";
$r = sayfa('beyan_edit.php', 'GET', [], ['id' => (string)$id3]);
$h = $r['html'];
ok('[düzenle] kalemli beyan formu render edildi', hatasiz($h), substr($h, 0, 300));
ok('[düzenle] 1. blok = kalem#1 (palet 4, brüt 3.716,000) — ana satırın TOPLAMI (26 / 17212) 1. blokta GÖSTERİLMEZ',
   preg_match('/name="pallet_count"[^>]*value="4"/', $h) === 1 && preg_match('/name="gross_kg"[^>]*value="3\.716,000"/', $h) === 1
   && preg_match('/name="product_name"[^>]*value="NAR"/', $h) === 1 && preg_match('/name="pallet_count"[^>]*value="26"/', $h) !== 1
   && preg_match('/name="gross_kg"[^>]*value="17\.212/', $h) !== 1);
ok('[düzenle] 2 ek blok sunucuda çizildi (kalem#2 ve #3 değerleriyle) + toplam şeridi görünür + "1. Ürün" başlığı',
   preg_match('/name="items\[1\]\[crate_count\]"[^>]*value="288"/', $h) === 1 && preg_match('/name="items\[2\]\[product_name\]"[^>]*value="KAPYA BİBER"/', $h) === 1
   && preg_match('/name="items\[2\]\[net_kg\]"[^>]*value="9\.960,000"/', $h) === 1
   && preg_match('/data-bk2-toplam(?![^>]*hidden)/', $h) === 1 && preg_match('/data-bk2-ilk(?! hidden)/', $h) === 1);
ok('[düzenle] ek blokta HKS ürün kutusu: kalem#3 KAPYA BİBER otomatik eşleşti → kilitli (disabled) + 202 seçili',
   preg_match('/<select[^>]*name="items\[2\]\[hks_urun_id\]"[^>]*data-hks-kilit="1" disabled>.*?<option value="202" selected>Biber Salçalık \(Kapya\)<\/option>/s', $h) === 1);
ok('[düzenle] HTML etiket dengesi', empty(etiket_dengesi($h)), implode(' | ', etiket_dengesi($h)));
ok('[düzenle] edit_token kalem özetini içerir (tablo satırı değişince değişir)', preg_match('/name="edit_token" value="([0-9a-f]{64})"/', $h, $tk) === 1);
$tok0 = $tk[1] ?? '';

// (a) ek bloğun net kg'ını değiştir → toplam güncellenir
$post = kalemli_post([
    1 => ['product_name' => 'nar', 'product_variety' => 'hicaz', 'pallet_count' => '2', 'crate_count' => '288', 'crate_type' => 'plastik', 'gross_kg' => '1.866', 'net_kg' => '1.800'],
    2 => ['product_name' => 'kapya biber', 'pallet_count' => '20', 'crate_count' => '1.936', 'crate_type' => 'plastik', 'gross_kg' => '11.630', 'net_kg' => '9.960'],
]) + ['edit_token' => $tok0, 'brand' => 'ASYA'];
$r = sayfa('beyan_edit.php', 'POST', $post, ['id' => (string)$id3]);
$s = satir($id3);
ok('[düzenle] güncelleme başarılı; kalem sayısı 3; ana satır toplamı yeniden hesaplandı (net 15088)', hatasiz($r['html']) && $r['hdr'] !== [] && kalem_say($id3) === 3
   && (float)$s['net_kg'] === 15088.0 && (int)$s['pallet_count'] === 26, substr($r['html'], 0, 300) . json_encode($s));
$r = sayfa('beyan_edit.php', 'POST', $post, ['id' => (string)$id3]);   // aynı eski belirteç → eşzamanlı düzenleme koruması
ok('[düzenle] eski belirteçle ikinci kayıt REDDEDİLİR (kalem değişikliği belirteci değiştirdi)', $r['hdr'] === [] && str_contains($r['html'], 'başka bir işlemle değiştirildi'));

// (b) bir ek bloğu kaldır → 2 kalemli
$tok = beyan_edit_token(satir($id3));
$post2 = kalemli_post([1 => ['product_name' => 'nar', 'product_variety' => 'hicaz', 'pallet_count' => '2', 'crate_count' => '288', 'crate_type' => 'plastik', 'gross_kg' => '1.866', 'net_kg' => '1.800']]) + ['edit_token' => $tok];
$r = sayfa('beyan_edit.php', 'POST', $post2, ['id' => (string)$id3]);
$s = satir($id3);
ok('[düzenle] bir ek blok kaldırıldı → 2 kalem, ana satır toplamı (palet 6 / brüt 5582 / net 5128)', $r['hdr'] !== [] && kalem_say($id3) === 2 && (int)$s['pallet_count'] === 6
   && (float)$s['gross_kg'] === 5582.0 && (float)$s['net_kg'] === 5128.0 && $s['product_name'] === 'NAR', json_encode($s));

// (c) tüm ek blokları kaldır → tek ürün: tablo satırları silinir, ana satır = kalem#1 (toplam DEĞİL)
$tok = beyan_edit_token(satir($id3));
$post3 = kalemli_post([]) + ['edit_token' => $tok];
$r = sayfa('beyan_edit.php', 'POST', $post3, ['id' => (string)$id3]);
$s = satir($id3);
ok('[düzenle] tüm ek bloklar kaldırıldı → TEK ürün: kalem satırları silindi, ana satır = 1. blok', $r['hdr'] !== [] && kalem_say($id3) === 0
   && (int)$s['pallet_count'] === 4 && (float)$s['net_kg'] === 3328.0 && $s['product_name'] === 'NAR' && $s['hks_urun_id'] === '101', json_encode($s));
$gf = sayfa('beyan_edit.php', 'GET', [], ['id' => (string)$id3])['html'];
ok('[düzenle] tek ürüne inen beyanda ek blok kalmaz', substr_count($gf, 'data-bk2-blok') === 1 /* şablon */ && preg_match('/data-bk2-toplam[^>]*hidden/', $gf) === 1);

// (d) tek ürünlü beyana ek blok ekle → kalemli olur
$tok = beyan_edit_token(satir($id3));
$r = sayfa('beyan_edit.php', 'POST', kalemli_post() + ['edit_token' => $tok], ['id' => (string)$id3]);
ok('[düzenle] tek ürünlü beyana ek bloklar eklendi → kalemli (3 kalem, toplam net 15018)', $r['hdr'] !== [] && kalem_say($id3) === 3 && (float)satir($id3)['net_kg'] === 15018.0);
$au = son_audit('beyan_update');
$yeni = json_decode((string)($au['new_values'] ?? ''), true) ?: [];
ok('[düzenle] audit beyan_update: kalem_sayisi + kalem özeti', ($yeni['kalem_sayisi'] ?? 0) === 3 && count($yeni['kalemler'] ?? []) === 3, (string)($au['new_values'] ?? ''));

// (e) kalemli beyan + bk_alan işareti yok (eski/önbellekli form) → reddedilir, kalemler bozulmaz
$tok = beyan_edit_token(satir($id3));
$p = kalemli_post([]) + ['edit_token' => $tok];
unset($p['bk_alan']);
$r = sayfa('beyan_edit.php', 'POST', $p, ['id' => (string)$id3]);
ok('[düzenle] kalemli beyan işaretsiz POST ile EZİLEMEZ (hata + kalemler aynı)', $r['hdr'] === [] && kalem_say($id3) === 3 && str_contains($r['html'], 'birden çok ürün'));

// (f) hata: kalemler korunur, hiçbir şey yazılmaz (kilit altında doğrulama beyan satırından ÖNCE)
$tok = beyan_edit_token(satir($id3));
$onceNet = (float)satir($id3)['net_kg'];
$r = sayfa('beyan_edit.php', 'POST', kalemli_post([1 => ['product_name' => 'nar', 'gross_kg' => '1', 'net_kg' => '9']]) + ['edit_token' => $tok], ['id' => (string)$id3]);
ok('[düzenle] hatalı ek kalemde güncelleme YAPILMAZ (ana satır ve kalemler aynı)', $r['hdr'] === [] && kalem_say($id3) === 3 && (float)satir($id3)['net_kg'] === $onceNet && str_contains($r['html'], '2. ürün: Net KG'));
ok('[düzenle] hata sonrası form ek bloğu hatalı değerle yeniden çizer', preg_match('/name="items\[1\]\[net_kg\]"[^>]*value="9"/', $r['html']) === 1);

// =========================================================================
echo "\n=== 6. Metni Ayrıştır (beyan_parse.php) ===\n";
$r = sayfa('beyan_parse.php', 'POST', ['text' => $MESAJ]);
$j = json_decode($r['html'], true);
ok('[parse] JSON cevap ok', is_array($j) && ($j['ok'] ?? false) === true, substr($r['html'], 0, 300));
$kal = $j['kalemler'] ?? [];
ok('[parse] cevapta `kalemler`: 3 kalem (NAR/HİCAZ, NAR/HİCAZ, KAPYA BİBER)', count($kal) === 3 && $kal[0]['product_name'] === 'NAR' && $kal[0]['product_variety'] === 'HİCAZ'
   && $kal[2]['product_name'] === 'KAPYA BİBER' && $kal[2]['product_variety'] === '', json_encode($kal, JSON_UNESCAPED_UNICODE));
$topP = $topK = $topB = $topN = 0;
foreach ($kal as $x) { $topP += $x['pallet_count']; $topK += $x['crate_count']; $topB += $x['gross_kg']; $topN += $x['net_kg']; }
ok('[parse] kalemlerden toplam: palet 26 / kasa 2800 / brüt 17212 / net 15018', [$topP, $topK, $topB, $topN] === [26, 2800, 17212, 15018], json_encode([$topP, $topK, $topB, $topN]));
$p = $j['parsed'] ?? [];
ok('[parse] parsed alanları kalem#1: NAR/HİCAZ/4/576/TAHTA/3716/3328 + parsed.items = kalan 2 kalem',
   ($p['product_name'] ?? '') === 'NAR' && ($p['pallet_count'] ?? 0) === 4 && ($p['crate_count'] ?? 0) === 576 && ($p['crate_type'] ?? '') === 'TAHTA'
   && ($p['gross_kg'] ?? 0) == 3716 && ($p['net_kg'] ?? 0) == 3328 && count($p['items'] ?? []) === 2, json_encode($p, JSON_UNESCAPED_UNICODE));
ok('[parse] diğer alanlar korunur (parti 61-285, taşıma KARAYOLU, alıcı, çıkış)', ($p['party_no'] ?? '') === '61-285' && ($p['transport_type'] ?? '') === 'KARAYOLU'
   && ($p['buyer_name'] ?? '') !== '' && stripos((string)($p['exit_depot'] ?? ''), 'RENOVA') !== false, json_encode($p, JSON_UNESCAPED_UNICODE));
ok('[parse] kalem satırları "eşleşmeyen metin"e düşmez (BÜRÜT/NET/<cins> : N KASA/N PALET)', !preg_match('/B[ÜU]R[ÜU]T|\bNET\b|KASA|PALET/u', (string)($j['unmatched'] ?? '')), (string)($j['unmatched'] ?? ''));
$r = sayfa('beyan_parse.php', 'POST', ['text' => "Yeni beyan\nLTD ORNEK\nKARAYOLU\n10-5 parti\n26 PALET KAYISI MİKADO\nBRÜT: 24.200\nNET: 22.400\nPLASTİK KASA: 2.662\n"]);
$j2 = json_decode($r['html'], true);
ok('[parse] tek ürünlü mesaj: `kalemler` YOK, parsed.items YOK (eski ayrıştırıcı)', is_array($j2) && !isset($j2['kalemler']) && !isset(($j2['parsed'] ?? [])['items']) && ($j2['parsed']['pallet_count'] ?? 0) === 26);
// iki beyan + her birinde kalemler
$r = sayfa('beyan_parse.php', 'POST', ['text' => $MESAJ . "\nYeni beyan\nLTD ORNEK\n3 PALET LİMON\nBRÜT: 100\nNET: 90\n"]);
$j3 = json_decode($r['html'], true);
ok('[parse] çoklu beyan: kalemli olanın declarations[0].kalemler = 3; tek ürünlü olanda kalemler yok',
   ($j3['count'] ?? 0) === 2 && count($j3['declarations'][0]['kalemler'] ?? []) === 3 && !isset($j3['declarations'][1]['kalemler']) && !isset($j3['parsed']), substr($r['html'], 0, 300));

// =========================================================================
echo "\n=== 7. Kopyala (Taslak Oluştur) ===\n";
db()->prepare("UPDATE customs_declarations SET vehicle_plate='34ABC123', hks_firma_id='f1', hks_ulke_id='20', hks_ulke_ad='Rusya' WHERE id=?")->execute([$id3]);
$once = beyan_say();
$r = sayfa('beyan_kopyala.php', 'POST', ['id' => (string)$id3]);
$idk = son_beyan_id();
$sk = satir($idk);
ok('[kopya] kalemli beyan kopyalandı (yönlendirme beyan_edit)', hatasiz($r['html']) && $r['hdr'] !== [] && str_contains($r['hdr'][0], 'beyan_edit.php?id=' . $idk) && beyan_say() === $once + 1);
ok('[kopya] kalemler de kopyalandı (3 satır, aynı değerler) ve ana satır toplamı', kalem_say($idk) === 3 && array_column(kalem_satirlari($idk), 'product_name') === array_column(kalem_satirlari($id3), 'product_name')
   && (float)$sk['net_kg'] === 15018.0 && (int)$sk['pallet_count'] === 26 && $sk['product_name'] === 'NAR + KAPYA BİBER' && $sk['status'] === 'taslak');
ok('[kopya] HKS bağı/plaka KOPYALANMAZ kuralı sürer (plaka boş, bildirim izi yok); firma/ülke eşleştirmesi kopyalanır',
   $sk['vehicle_plate'] === null && $sk['hks_firma_id'] === 'f1' && $sk['hks_ulke_id'] === '20'
   && (int)db()->query('SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id=' . $idk)->fetchColumn() === 0);
$r = sayfa('beyan_kopyala.php', 'POST', ['id' => (string)$id_tek]);
$idk2 = son_beyan_id();
ok('[kopya] tek ürünlü beyanın kopyası eskisi gibi (kalem satırı yok)', $r['hdr'] !== [] && kalem_say($idk2) === 0 && satir($idk2)['product_name'] === 'NAR');

// =========================================================================
echo "\n=== 8. Toplu kayıt (beyan_bulk_save.php) ===\n";
$ek2 = array_slice($kal, 1);
$govde = json_encode(['csrf' => csrf_token(), 'request_id' => 'kalem_toplu_test_000001', 'declarations' => [
    ['party_no' => 'TOPLU-1', 'status' => 'beyan_acildi'] + $kal[0] + ['items' => $ek2],
    ['party_no' => 'TOPLU-2', 'status' => 'beyan_acildi', 'product_name' => 'LİMON', 'pallet_count' => 3, 'gross_kg' => 100, 'net_kg' => 90],
]], JSON_UNESCAPED_UNICODE);
$once = beyan_say();
$r = sayfa('beyan_bulk_save.php', 'POST', [], [], $govde);
$jb = json_decode($r['html'], true);
ok('[toplu] 2 beyan eklendi', is_array($jb) && ($jb['ok'] ?? false) === true && ($jb['created'] ?? 0) === 2 && beyan_say() === $once + 2, substr($r['html'], 0, 300));
[$b1, $b2] = $jb['ids'] ?? [0, 0];
ok('[toplu] kalemli satırın kalemleri yazıldı (3 kalem, toplam net 15018, HKS ürünleri çözüldü)', kalem_say((int)$b1) === 3 && (float)satir((int)$b1)['net_kg'] === 15018.0
   && array_column(kalem_satirlari((int)$b1), 'hks_urun_id') === ['101', '101', '202']);
ok('[toplu] tek ürünlü satır eskisi gibi (kalem satırı yok)', kalem_say((int)$b2) === 0 && satir((int)$b2)['product_name'] === 'LİMON');
$govde = json_encode(['csrf' => csrf_token(), 'request_id' => 'kalem_toplu_test_000002', 'declarations' => [
    ['party_no' => 'TOPLU-3', 'status' => 'beyan_acildi'] + $kal[0] + ['items' => [['product_name' => 'nar', 'gross_kg' => 1, 'net_kg' => 5]]],
]], JSON_UNESCAPED_UNICODE);
$once = beyan_say();
$r = sayfa('beyan_bulk_save.php', 'POST', [], [], $govde);
ok('[toplu] hatalı kalem satırı 422 + satır hatası, hiçbir beyan yazılmaz', beyan_say() === $once && str_contains($r['html'], 'ürün') && str_contains($r['html'], '"ok":false'), substr($r['html'], 0, 300));

// =========================================================================
echo "\n=== 9. Yetki ===\n";
$PERMS = ['beyan.read', 'beyan.create', 'beyan.edit', 'beyan.permissions.detailed'];   // hks.read/hks.write YOK
$r = sayfa('beyan_create.php', 'GET');
ok('[yetki] hks.read yoksa ek blok şablonunda HKS ürün kutusu YOK; ürün ekle yine var', hatasiz($r['html']) && strpos($r['html'], 'data-bk2-ekle') !== false
   && strpos($r['html'], 'items[__N__][hks_urun_id]') === false);
$once = beyan_say();
$r = sayfa('beyan_create.php', 'POST', kalemli_post([1 => ['product_name' => 'nar', 'hks_urun_id' => '303', 'pallet_count' => '2', 'net_kg' => '10', 'gross_kg' => '12']]));
$idy = son_beyan_id();
$ky = kalem_satirlari($idy);
ok('[yetki] hks.write yokken POST ile gönderilen HKS id yok sayılır (kalem NAR için sunucu otomatik eşleşmesi: 101 — 303 DEĞİL)', beyan_say() === $once + 1 && count($ky) === 2 && $ky[1]['hks_urun_id'] !== '303', json_encode($ky));
// v644 denetim bulgusu: ad otomatik eşleşmiyorsa istemcinin gönderdiği (katalogda GEÇERLİ) id hks.write'sız kabul EDİLMEMELİ
$once = beyan_say();
$r = sayfa('beyan_create.php', 'POST', kalemli_post([1 => ['product_name' => 'ozel urun', 'hks_urun_id' => '303', 'pallet_count' => '1', 'net_kg' => '100', 'gross_kg' => '120']]));
$idy2 = son_beyan_id();
$ky2 = kalem_satirlari($idy2);
ok('[yetki] hks.write yokken otomatik eşleşmeyen ürüne POST ile verilen GEÇERLİ katalog id (303) YAZILMAZ', beyan_say() === $once + 1 && count($ky2) === 2 && trim((string)($ky2[1]['hks_urun_id'] ?? '')) === '', json_encode($ky2));
$PERMS = ['beyan.read', 'beyan.edit', 'beyan.permissions.detailed'];   // beyan.create YOK
$r = sayfa('beyan_create.php', 'GET');
ok('[yetki] create yetkisi yokken oluşturma sayfası açılmaz (kapı değişmedi)', str_contains($r['html'], '__HATA__') && str_contains($r['html'], 'forbidden'));
$PERMS = ['beyan.read', 'beyan.write', 'beyan.delete', 'records.write', 'maliyet.read', 'ui.beyan.metin_ayristir', 'ui.beyan.taslak_olustur'];

// =========================================================================
echo "\n=== 10. Statik ===\n";
$css = (string)file_get_contents($ROOT . '/assets/style.css');
$js = (string)file_get_contents($ROOT . '/assets/beyan_kalem.js');
ok('[css] .bk2-* bloğu: açık + koyu tema + <768px + yazdırmada gizli', strpos($css, '.bk2-blok') !== false && strpos($css, 'html[data-theme="dark"] .bk2-blok') !== false
   && preg_match('/@media \(max-width: 767px\) \{\s*\.bk2-blok \{/', $css) === 1 && strpos($css, '@media print { .bk2 { display: none !important; } }') !== false);
ok('[css] yalnız .bk2-* öneki eklendi (v644 bloğu başlığı var)', strpos($css, 'v644 — KALEMLİ BEYAN ("＋ Ürün ekle"): YALNIZ .bk2-*') !== false);
ok('[js] app.js\'e dokunulmadı: beyan_kalem.js ayrı dosya, yalnız _beyan_form.php yükler',
   strpos((string)file_get_contents($ROOT . '/_beyan_form.php'), 'assets/beyan_kalem.js') !== false
   && strpos((string)file_get_contents($ROOT . '/assets/app.js'), 'beyan_kalem') === false);
ok('[js] HKS ürün aynası app.js ile aynı kurallar (urunBenzer / otomatik) + fetch tabanlı öneri', strpos($js, 'bb_urun_benzer() aynası') !== false && strpos($js, 'api_beyan_urun_esle.php') !== false);
ok('[js] ayrıştırma entegrasyonu: beyan_parse.php cevabındaki `kalemler` dinlenir', strpos($js, "beyan_parse.php") !== false && strpos($js, 'kalemler') !== false);
ok('[kaynak] audit değerlerine kişisel veri girmez (şoför/telefon yok)', !preg_match('/audit_log_event\([^;]*driver_/s', (string)file_get_contents($ROOT . '/beyan_create.php') . (string)file_get_contents($ROOT . '/beyan_edit.php')));
ok('[kaynak] hiçbir yerde kalem tablosuna doğrudan SELECT/INSERT yok (yalnız config/beyan_kalem.php)',
   !preg_match('/customs_declaration_items/', (string)file_get_contents($ROOT . '/_beyan_form.php') . file_get_contents($ROOT . '/beyan_create.php') . file_get_contents($ROOT . '/beyan_edit.php')
      . file_get_contents($ROOT . '/beyan_parse.php') . file_get_contents($ROOT . '/beyan_kopyala.php') . file_get_contents($ROOT . '/beyan_bulk_save.php') . file_get_contents($ROOT . '/config/beyan_kalem_ui.php')));
ok('[kaynak] ham mb_strtoupper/strtoupper yok (Türkçe BÜYÜK HARF çekirdeği tr_buyuk/tr_upper)', !preg_match('/\bmb_strtoupper\(|\bstrtoupper\(/', (string)file_get_contents($ROOT . '/config/beyan_kalem_ui.php')));

echo "\n" . ($fail === 0 ? "TUM TESTLER GECTI ($say)" : "$fail / $say BASARISIZ") . "\n";
exit($fail === 0 ? 0 : 1);
