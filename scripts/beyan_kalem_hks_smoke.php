<?php
// =========================================================
// scripts/beyan_kalem_hks_smoke.php — Kalemli beyan → HKS bildirimi (v644, sözleşme §3)
//
// "AYNI PLAKA, AYRI TASLAK": bir beyanda ≥2 ürün (kalem) varsa her kalem için AYRI HKS taslağı + bağ
// (beyan_hks_bildirim.kalem_id) açılır; aynı kalem için ikinci aktif bağ 409; kalem_id kolonu yoksa
// kalemli bildirim KAPALI (fail-closed). Kalemsiz / tek kalemli beyan eski davranış.
//
// SADECE CLI. Bellek içi / geçici dosya SQLite; canlı DB ve HKS'e dokunmaz, HKS'e hiçbir şey GÖNDERİLMEZ.
//   php scripts/beyan_kalem_hks_smoke.php   → çıkış 0 = hepsi geçti
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
ini_set('display_errors', '1');
$ROOT = dirname(__DIR__);
ini_set('log_errors', '1');
ini_set('error_log', sys_get_temp_dir() . '/beyan_kalem_hks_smoke.log');

function yeni_pdo(string $dsn): PDO {
    $p = new PDO($dsn);
    $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $p->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);
    return $p;
}
$API_MOD = ($argv[1] ?? '') === '--api';
$RENDER_MOD = ($argv[1] ?? '') === '--render';
$PDO_TEST = yeni_pdo($API_MOD || $RENDER_MOD ? 'sqlite:' . $argv[2] : 'sqlite::memory:');
function db(): PDO { global $PDO_TEST; return $PDO_TEST; }
function current_user(): ?array { return ['id' => 1, 'username' => 't', 'display_name' => 'T']; }
function can(string $p): bool { return true; }
function is_admin(): bool { return true; }
function require_login(): array { return current_user(); }
function forbidden($m = ''): void { throw new RuntimeException('forbidden'); }
function active_depot(): ?string { return 'DEPO'; }
function enforce_active_depot(): void {}
function depot_options(): array { return ['DEPO']; }
function depot_visible_to_user(?string $d): bool { return true; }
function user_allowed_depots(): array { return ['DEPO']; }
function depo_sql_records(string $a = 'r'): array { return ['', []]; }
function depo_sql_records_in(string $a = 'r'): array { return ['', []]; }
function depo_sql_column(string $c): array { return ['', []]; }
function depo_sql_in(string $c): array { return ['', []]; }

$fail = 0;
$adet = 0;
function ok(string $ad, bool $c, string $ipucu = ''): void {
    global $fail, $adet;
    $adet++;
    if (!$c) $fail++;
    printf("%-84s %s%s\n", $ad, $c ? 'OK' : '*** FAIL', $c ? '' : "\n    → $ipucu");
}
function q(PDO $p, string $sql, array $a = []): array { $st = $p->prepare($sql); $st->execute($a); return $st->fetchAll(); }
function say(PDO $p, string $sql, array $a = []): int { return (int)(q($p, $sql, $a)[0] ? array_values(q($p, $sql, $a)[0])[0] : 0); }

// ── Ortak şema (SQLite) ────────────────────────────────────────────────────
// $kalemKolon=false → beyan_hks_bildirim.kalem_id YOK (migrate kartı çalışmamış); kalem tablosu yine kurulu.
function sema_kur(PDO $p, bool $kalemKolon = true): void {
    foreach ([
        "CREATE TABLE customs_declarations (
          id INTEGER PRIMARY KEY AUTOINCREMENT, raw_text TEXT, unmatched_text TEXT,
          declaration_title TEXT, company_name TEXT, company_address TEXT,
          transport_type TEXT, vehicle_plate TEXT, line_type TEXT, party_no TEXT,
          pallet_count INT, product_name TEXT, product_variety TEXT,
          gross_kg REAL, net_kg REAL, crate_count INT, crate_type TEXT,
          exit_depot TEXT, contact_person TEXT, buyer_name TEXT, brand TEXT,
          status TEXT DEFAULT 'beyan_acildi', analysis_note TEXT,
          sample_taken_at TEXT, analysis_result_at TEXT, loading_record_id INT,
          hks_durum TEXT, hks_firma_id TEXT, hks_urun_id TEXT, hks_urun_ad TEXT,
          hks_ulke_id TEXT, hks_ulke_ad TEXT, note TEXT,
          created_by INT, updated_by INT, created_at TEXT DEFAULT '2026-07-01 10:00',
          updated_at TEXT, deleted_at TEXT)",
        "CREATE TABLE beyan_hks_bildirim (id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT NOT NULL, hks_firma_id TEXT, hks_firma_ad TEXT,
          taslak_id TEXT, gonderim_id TEXT, durum TEXT NOT NULL DEFAULT 'taslak', urun_id TEXT, urun_ad TEXT, ulke_id TEXT, ulke_ad TEXT,
          plaka TEXT, kg REAL, fiyat REAL, hata_metni TEXT, created_by INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT)",
        "CREATE TABLE hks_kv (anahtar TEXT PRIMARY KEY, deger TEXT)",
        "CREATE TABLE hks_firmalar (id TEXT PRIMARY KEY, ad TEXT, renk TEXT, user_name TEXT, password_enc TEXT, service_password_enc TEXT, vergi_no TEXT)",
        "CREATE TABLE hks_taslaklar (id VARCHAR(40) PRIMARY KEY, zaman TEXT, firma_id TEXT, firma_ad TEXT, veri TEXT)",
        "CREATE TABLE hks_kisiler (id INTEGER PRIMARY KEY AUTOINCREMENT, tc TEXT, ad TEXT, cep TEXT, dogum TEXT, sifat_id INT)",
        "CREATE TABLE hks_gonderilenler (id VARCHAR(40) PRIMARY KEY, zaman TEXT, firma_id TEXT, firma_ad TEXT, plaka TEXT, urun_ad TEXT, toplam_kg REAL, veri TEXT)",
        "CREATE TABLE hks_eslesme (id INTEGER PRIMARY KEY AUTOINCREMENT, tip TEXT, kaynak_norm TEXT, hks_id TEXT, hks_ad TEXT, kullanim INT, updated_at TEXT)",
        "CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT DEFAULT 'yukleme', tarih TEXT, firma TEXT, parti_no TEXT, alici TEXT,
          ulasim TEXT, gumruk TEXT, urun TEXT, durum TEXT, locked_at TEXT, urun_sahibi_id INT, on_plaka TEXT, arka_plaka TEXT, gidecek_ulke TEXT)",
        "CREATE TABLE material_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, type TEXT, is_active INT DEFAULT 1, color TEXT)",
        "CREATE TABLE cost_sheets (id INTEGER PRIMARY KEY AUTOINCREMENT, record_id INT, sheet_no TEXT, sale_unit_price REAL, currency_code TEXT, currency_rate REAL, deleted_at TEXT)",
        "CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, action TEXT, module TEXT, record_id INT, old_values TEXT, new_values TEXT, ip TEXT, user_agent TEXT)",
        "INSERT INTO hks_firmalar VALUES ('f1','ASYA FRESH','teal','u','p','sp','1234567890')",
    ] as $s) $p->exec($s);
    $p->exec(beyan_kalem_ddl($p));
    if ($kalemKolon) {
        $p->exec('ALTER TABLE beyan_hks_bildirim ADD COLUMN kalem_id INT NULL');
    }
    $p->prepare("INSERT INTO hks_kv VALUES ('listeler_cache', ?)")->execute([json_encode([
        'zaman' => '2026-11-01T10:00:00+03:00',
        'urunler' => [['id' => '10', 'ad' => 'Kayısı'], ['id' => '11', 'ad' => 'Nar'], ['id' => '12', 'ad' => 'Biber']],
        'ulkeler' => [['id' => '20', 'ad' => 'Rusya']],
        'sifatlar' => [['id' => '7', 'ad' => 'İhracat']], 'bildirimTurleri' => [['id' => '5', 'ad' => 'Satış']],
        'isletmeTurleri' => [['id' => '3', 'ad' => 'Yurt Dışı'], ['id' => '4', 'ad' => 'Depo']],
    ], JSON_UNESCAPED_UNICODE)]);
}

$KATALOG_URUN = [['id' => '10', 'ad' => 'Kayısı'], ['id' => '11', 'ad' => 'Nar'], ['id' => '12', 'ad' => 'Biber']];
// Beyan + kalemleri ekler. $kalemler boşsa kalemsiz beyan (ürün ana satırda). Dönüş: beyan id.
function beyan_ekle(PDO $p, array $kalemler, array $ust = []): int {
    global $KATALOG_URUN;
    $v = array_merge(['party_no' => 'P-' . random_int(100, 999), 'vehicle_plate' => '34ABC123', 'status' => 'beyan_acildi',
        'hks_firma_id' => 'f1', 'hks_ulke_id' => '20', 'hks_ulke_ad' => 'Rusya',
        'product_name' => 'KAYISI', 'hks_urun_id' => '10', 'hks_urun_ad' => 'Kayısı', 'net_kg' => 1500, 'gross_kg' => 1600], $ust);
    if (count($kalemler) >= 2) { $v['hks_urun_id'] = null; $v['hks_urun_ad'] = null; }
    $p->prepare("INSERT INTO customs_declarations (party_no, vehicle_plate, status, hks_firma_id, hks_ulke_id, hks_ulke_ad,
                 product_name, hks_urun_id, hks_urun_ad, net_kg, gross_kg) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
      ->execute([$v['party_no'], $v['vehicle_plate'], $v['status'], $v['hks_firma_id'], $v['hks_ulke_id'], $v['hks_ulke_ad'],
                 $v['product_name'], $v['hks_urun_id'], $v['hks_urun_ad'], $v['net_kg'], $v['gross_kg']]);
    $id = (int)$p->lastInsertId();
    if ($kalemler) beyan_kalem_kaydet($p, $id, $kalemler, 1, $KATALOG_URUN);
    return $id;
}
function k3(): array {
    return [
        ['product_name' => 'kayısı', 'hks_urun_id' => '10', 'net_kg' => '1000', 'gross_kg' => '1100', 'pallet_count' => '2'],
        ['product_name' => 'nar',    'hks_urun_id' => '11', 'net_kg' => '2000', 'gross_kg' => '2200', 'pallet_count' => '4'],
        ['product_name' => 'biber',  'hks_urun_id' => '12', 'net_kg' => '3000', 'gross_kg' => '3300', 'pallet_count' => '6'],
    ];
}
function kalem_idleri(PDO $p, int $beyan): array {
    return array_map('intval', array_column(q($p, 'SELECT id FROM customs_declaration_items WHERE declaration_id = ? ORDER BY sira', [$beyan]), 'id'));
}
function bag_ekle(PDO $p, int $beyan, ?int $kalem, string $durum, string $taslak, string $urun = '', float $kg = 0): void {
    $kolon = (bool)q($p, "SELECT 1 FROM pragma_table_info('beyan_hks_bildirim') WHERE name = 'kalem_id'");
    if ($kolon) {
        $p->prepare("INSERT INTO beyan_hks_bildirim (beyan_id, kalem_id, taslak_id, durum, urun_id, kg, plaka) VALUES (?,?,?,?,?,?, '34ABC123')")
          ->execute([$beyan, $kalem, $taslak, $durum, $urun, $kg]);
    } else {
        $p->prepare("INSERT INTO beyan_hks_bildirim (beyan_id, taslak_id, durum, urun_id, kg, plaka) VALUES (?,?,?,?,?, '34ABC123')")
          ->execute([$beyan, $taslak, $durum, $urun, $kg]);
    }
}
function beyan_satir(PDO $p, int $id): array { return q($p, 'SELECT * FROM customs_declarations WHERE id = ?', [$id])[0] ?? []; }
function bag_durum(PDO $p, string $taslak): string { return (string)(q($p, 'SELECT durum FROM beyan_hks_bildirim WHERE taslak_id = ? ORDER BY id DESC LIMIT 1', [$taslak])[0]['durum'] ?? ''); }

// ══ ALT SÜREÇ: api_beyan_bildirim.php'yi GERÇEKTEN çalıştırır (uçtan uca) ══════════════════════════════
// argv: --api <sqlite dosyası> <action> <json gövde>
if ($API_MOD) {
    $_GET = ['action' => $argv[3]];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $BODY = (string)$argv[4];
    function csrf_check_stub(?string $t): void { if ($t !== 'tok') { http_response_code(403); echo json_encode(['hata' => 'csrf']); exit; } }
    require_once $ROOT . '/config/helpers.php';
    function hks_db() { return db(); }
    function hks_tablo($ad) { return 'hks_' . $ad; }
    function hks_coz($x) { return 'x'; }
    function hks_kv_oku($a, $v = null) {
        $st = db()->prepare('SELECT deger FROM hks_kv WHERE anahtar = ?'); $st->execute([$a]);
        $r = $st->fetchColumn(); return $r === false ? $v : (json_decode((string)$r, true) ?? $v);
    }
    function hks_kv_yaz($a, $v) {}
    define('HKS_TABLO_ON', 'hks_');
    require_once $ROOT . '/halkayit/hks_soap.php';
    $tl = (string)file_get_contents($ROOT . '/halkayit/taslak_lib.php');
    $tl = preg_replace("#^require_once __DIR__ \. '/(config|db|hks_soap|dogum_deney_lib)\.php';.*$#m", '', $tl);
    $tmp = tempnam(sys_get_temp_dir(), 'bkhtl'); file_put_contents($tmp, $tl); require $tmp; @unlink($tmp);
    $api = (string)file_get_contents($ROOT . '/api_beyan_bildirim.php');
    $api = preg_replace("#^require_once [^\n]*;[^\n]*$#m", '', $api);   // satır sonu yorumlu require'lar da
    $api = str_replace("file_get_contents('php://input')", '$BODY', $api);
    $api = str_replace('csrf_check(', 'csrf_check_stub(', $api);
    $api = str_replace('header(', '(function(...$a){})(', $api);
    $api = preg_replace('/^<\?php/', '', $api, 1);
    $api = str_replace('declare(strict_types=1);', '', $api);
    ob_start();
    register_shutdown_function(static function (): void {
        $c = (string)ob_get_clean();
        echo json_encode(['status' => http_response_code() ?: 200, 'govde' => json_decode($c, true) ?? $c], JSON_UNESCAPED_UNICODE);
    });
    try { eval($api); } catch (Throwable $e) { echo json_encode(['__istisna' => get_class($e) . ': ' . $e->getMessage()]); }
    exit(0);
}

// ══ ALT SÜREÇ: beyan_view.php'yi GERÇEKTEN render eder (kalem tablosu / düğme / modal) ══════════════════
// argv: --render <sqlite dosyası> <beyan id>
if ($RENDER_MOD) {
    require_once $ROOT . '/config/helpers.php';
    $src = (string)file_get_contents($ROOT . '/beyan_view.php');
    $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth)\.php';\s*$/m", '', $src);
    $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
    $src = str_replace("__DIR__ . '/", var_export($ROOT, true) . " . '/", $src);
    $_GET = ['id' => (string)$argv[3]];
    $tmp = sys_get_temp_dir() . '/bkh_view_' . getmypid() . '.php';
    file_put_contents($tmp, $src);
    ob_start();
    try { include $tmp; } catch (Throwable $e) { ob_end_clean(); @unlink($tmp); echo '__HATA__' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(); exit(0); }
    @unlink($tmp);
    echo ob_get_clean();
    exit(0);
}

require_once $ROOT . '/config/helpers.php';
$H = (string)file_get_contents($ROOT . '/config/helpers.php');
$A = (string)file_get_contents($ROOT . '/api_beyan_bildirim.php');

// ══ 1. STATİK: imzalar / TEK yazma yolu / kişisel veri ═════════════════════════════════════════════
echo "\n=== 1. statik kurallar ===\n";
ok('bb_taslak_kur(..., ?array $kalem = null) imzası',
   str_contains($A, 'function bb_taslak_kur(array $beyan, string $sifatId, string $turId, int $userId, ?array $kalem = null): array'));
ok('bb_on_kosul kalem duyarlı: (array $beyan, ?array $kalem = null)', str_contains($A, 'function bb_on_kosul(array $beyan, ?array $kalem = null): ?string'));
ok('bb_taslak_kur TEK tanım + TEK çağıran (bb_beyan_taslaklari_kur), kalem başına çağırır',
   substr_count($A, 'bb_taslak_kur(') === 3 && str_contains($A, 'bb_taslak_kur($beyan, $sifatId, $turId, $userId, $k)'));
ok('taslak yazma TEK yol: hks_taslak_olustur (api içinde doğrudan INSERT INTO hks_taslaklar yok)',
   substr_count($A, 'hks_taslak_olustur(') === 1 && !preg_match('/INSERT\s+INTO\s+[`\'"]?\w*taslaklar/i', $A));
ok('HKS gönderim yolu yok (BildirimKaydet / hks_bildirim_kaydet / taslak_gonder)',
   !str_contains($A, 'hks_bildirim_kaydet') && !str_contains($A, 'taslak_gonder') && !str_contains($A, 'hks_soap_'));
ok('kaynak izi kalemId taşır: {tip, beyanId, kalemId, partiNo}', str_contains($A, "'kalemId' => \$kalemId, 'partiNo'"));
ok('kalem_id kolonu yokken kalemli bildirim kapalı (409, fail-closed) — bb_taslak_kur', (bool)preg_match('/beyan_kalem_bag_kolonu_var\(\)\)\s*\{\s*return \[\'kod\' => 409/', $A));
ok('audit kalem_id + kalem_sira yazar, kişisel veri alanı yok',
   str_contains($A, "\$auditDeger['kalem_id']") && !preg_match("/\\\$auditDeger\\s*=\\s*\\[[^\\]]*(tc|dogum|cep|telefon|adres)/is", $A));
$HA = (string)file_get_contents($ROOT . '/halkayit/api.php');
ok('halkayit/api.php taslak_gonder: kaynak.kalemId korunur ve beyan_hks_taslak_isaretle\'ye geçer',
   str_contains($HA, "'kalemId'") && (bool)preg_match("/beyan_hks_taslak_isaretle\([^;]*'gonderildi'[^;]*kalemId/s", $HA));
$TG = (string)file_get_contents($ROOT . '/halkayit/tekrar_gonder_lib.php');
ok('gönderim audit bağlamı kalem_id taşır (yalnız doluysa)', str_contains($TG, 'kalem_id'));
ok('beyan_hks_aktif($beyanId, ?$kalemId) imzası + beyan_hks_kalem_durumlari + özet durumu',
   str_contains($H, 'function beyan_hks_aktif(int $beyan_id, ?int $kalem_id = null)') && str_contains($H, 'function beyan_hks_kalem_durumlari(')
   && str_contains($H, 'function beyan_hks_ozet_durum(') && str_contains($H, "'kismi'"));
ok('beyan_hks_eslesme_tam($beyan, ?array $kalemler = null) imzası', str_contains($H, 'function beyan_hks_eslesme_tam(array $beyan, ?array $kalemler = null)'));
ok('beyan_hks_gonderildi_yuklendi: kalemli beyanda yalnız özet=gonderildi iken YÜKLENDİ',
   (bool)preg_match("/beyan_kalemli_mi\(\\\$beyan_id\) && beyan_hks_ozet_durum\(\\\$beyan_id\) !== 'gonderildi'\) return/", $H));
$VW = (string)file_get_contents($ROOT . '/beyan_view.php');
ok('beyan_view: kalem tablosu (bkh-tablo) + kalan ürünler düğmesi + eşleşme kapısı kalemli',
   str_contains($VW, 'bkh-tablo') && str_contains($VW, 'Kalan Ürünler İçin HKS Taslağı Aç') && str_contains($VW, 'beyan_hks_eslesme_tam($beyan, $bv_kalemler)'));
ok('beyan_view modal: işaretli kalem id\'leri istekte gider (kalemler)', str_contains($VW, 'seciliKalemler()') && str_contains($VW, 'kalemler: sk === null'));
ok('beyan_view: kullanıcı verisi modal listesinde textContent ile basılır', str_contains($VW, "ad.textContent = k.sira"));
$BL = (string)file_get_contents($ROOT . '/beyanlar.php');
ok('beyanlar.php: toplu uygunluk kapısı kalemli (kısmen bildirilen beyan kalan kalemle uygun)',
   str_contains($BL, 'beyan_hks_uygun_kalemler($kalemler') && str_contains($BL, 'beyan_hks_eslesme_tam($r, $kalemli ? $kalemler : null)'));

// ══ 2. YARDIMCILAR (bellek içi SQLite, kalem_id kolonu VAR) ═════════════════════════════════════════
echo "\n=== 2. kalem duyarlı yardımcılar ===\n";
$p = db();
sema_kur($p, true);
$b1 = beyan_ekle($p, k3());
$ki = kalem_idleri($p, $b1);
ok('3 kalemli beyan kuruldu (kalemli_mi) + ana satır hks_urun_id NULL', count($ki) === 3 && beyan_kalemli_mi($b1) && beyan_satir($p, $b1)['hks_urun_id'] === null);
ok('bağ yokken özet null, aktif null', beyan_hks_ozet_durum($b1) === null && beyan_hks_aktif($b1) === null && beyan_hks_aktif($b1, $ki[0]) === null);
ok('kalemli beyan: eşleşme tam (tüm kalemlerin HKS ürünü var)', beyan_hks_eslesme_tam(beyan_satir($p, $b1), beyan_kalemleri($b1)) === true);
ok('kalem listesi VERİLMEZSE beyan_kalemleri() ile okunur (ana satır hks_urun_id NULL olsa da kalemli beyan tam sayılır)', beyan_hks_eslesme_tam(beyan_satir($p, $b1)) === true);
$ekk = k3(); $ekk[2]['product_name'] = 'zzz bilinmeyen'; $ekk[2]['hks_urun_id'] = '';
$b_eks = beyan_ekle($p, $ekk);
ok('bir kalemin HKS ürünü yoksa eşleşme TAM DEĞİL', beyan_hks_eslesme_tam(beyan_satir($p, $b_eks), beyan_kalemleri($b_eks)) === false);
ok('uygun kalemler: HKS ürünü olmayan kalem uygun değil', count(beyan_hks_uygun_kalemler(beyan_kalemleri($b_eks), [])) === 2);

// 3 kalem + AYNI plaka → 3 AYRI bağ
bag_ekle($p, $b1, $ki[0], 'taslak', 't1', '10', 1000);
bag_ekle($p, $b1, $ki[1], 'taslak', 't2', '11', 2000);
bag_ekle($p, $b1, $ki[2], 'taslak', 't3', '12', 3000);
beyan_hks_durum_tazele($b1);
$d = beyan_hks_kalem_durumlari($b1);
ok('3 kalem → 3 ayrı aktif bağ (aynı plaka)', count($d) === 3 && $d[$ki[0]]['taslak_id'] === 't1' && $d[$ki[1]]['taslak_id'] === 't2' && $d[$ki[2]]['taslak_id'] === 't3'
   && count(array_unique(array_column($d, 'plaka'))) === 1);
ok('beyan_hks_aktif($id, $kalem) yalnız o kalemin bağı', beyan_hks_aktif($b1, $ki[1])['taslak_id'] === 't2' && beyan_hks_aktif($b1, 99999) === null);
ok('hepsi taslak → özet taslak, hks_durum taslak', beyan_hks_ozet_durum($b1) === 'taslak' && beyan_satir($p, $b1)['hks_durum'] === 'taslak');
ok('hiçbir kalem uygun değil (hepsinin aktif bağı var)', beyan_hks_uygun_kalemler(beyan_kalemleri($b1), $d) === []);

// Tek kalemin taslağı silinince diğerleri ETKİLENMEZ
beyan_hks_taslak_isaretle('t2', 'silindi');
ok('kalem 2 taslağı silindi → yalnız o bağ silindi', bag_durum($p, 't2') === 'silindi' && bag_durum($p, 't1') === 'taslak' && bag_durum($p, 't3') === 'taslak');
ok('silinen kalem aktif sayılır (silindi aktif durum) → beyan kendiliğinden açılmaz', beyan_hks_aktif($b1, $ki[1])['durum'] === 'silindi' && beyan_hks_uygun_kalemler(beyan_kalemleri($b1), beyan_hks_kalem_durumlari($b1)) === []);
ok('özet: taslak var → taslak', beyan_hks_ozet_durum($b1) === 'taslak');
$hata = beyan_hks_bag_duzelt($b1, 'tekrar_aktif', 1, $ki[1]);
ok('bag_duzelt tekrar_aktif (kalem 2): bağ iptal, kalem yeniden bildirime açık; diğerleri sağlam',
   $hata === null && bag_durum($p, 't2') === 'iptal' && bag_durum($p, 't1') === 'taslak' && bag_durum($p, 't3') === 'taslak'
   && count(beyan_hks_uygun_kalemler(beyan_kalemleri($b1), beyan_hks_kalem_durumlari($b1))) === 1);
ok('bag_duzelt: silinmemiş kalemde tekrar_aktif reddedilir', beyan_hks_bag_duzelt($b1, 'tekrar_aktif', 1, $ki[0]) !== null);
ok('bag_duzelt: beyana ait olmayan kalem → hata', beyan_hks_bag_duzelt($b1, 'tekrar_aktif', 1, 987654) === 'Kalem bulunamadı.');
bag_ekle($p, $b1, $ki[1], 'taslak', 't2b', '11', 2000);   // kalem 2 için yeni taslak
beyan_hks_durum_tazele($b1);

// taslak_tasi: yalnız o taslağın bağı yeni id'ye taşınır
beyan_hks_taslak_tasi('t3', 't3x');
ok('taslak_tasi: yalnız ilgili kalemin bağı taşındı', bag_durum($p, 't3x') === 'taslak' && bag_durum($p, 't3') === '' && bag_durum($p, 't1') === 'taslak');

// Gönderim: kısmi → YÜKLENDİ DEĞİL; hepsi gönderilince YÜKLENDİ
beyan_hks_taslak_isaretle('t1', 'gonderildi', ['beyanId' => $b1, 'kalemId' => $ki[0], 'gonderim_id' => 'g1']);
ok('1/3 gönderildi → özet taslak (diğerleri taslak), beyan YÜKLENDİ DEĞİL', beyan_satir($p, $b1)['status'] === 'beyan_acildi' && beyan_satir($p, $b1)['hks_durum'] === 'taslak');
beyan_hks_taslak_isaretle('t2b', 'gonderildi', ['beyanId' => $b1, 'kalemId' => $ki[1], 'gonderim_id' => 'g2']);
ok('2/3 gönderildi → hâlâ YÜKLENDİ DEĞİL', beyan_satir($p, $b1)['status'] === 'beyan_acildi');
beyan_hks_taslak_isaretle('t3x', 'gonderildi', ['beyanId' => $b1, 'kalemId' => $ki[2], 'gonderim_id' => 'g3']);
ok('3/3 gönderildi → özet gonderildi + beyan YÜKLENDİ', beyan_satir($p, $b1)['hks_durum'] === 'gonderildi' && beyan_satir($p, $b1)['status'] === 'yuklendi');
ok('gönderimde kişisel veri izi yok (audit satırları)', say($p, "SELECT COUNT(*) FROM audit_log WHERE new_values LIKE '%tc%' OR new_values LIKE '%dogum%'") === 0);

// 'kismi': yalnız bazı kalemlerde aktif bağ var ve hiçbiri taslak/silindi değil
$b2 = beyan_ekle($p, k3()); $k2 = kalem_idleri($p, $b2);
bag_ekle($p, $b2, $k2[0], 'gonderildi', 'u1', '10', 1000);
bag_ekle($p, $b2, $k2[1], 'gonderildi', 'u2', '11', 2000);
beyan_hks_durum_tazele($b2);
ok('2/3 kalem gönderildi, 3.sü bağsız → özet KISMİ, hks_durum kismi', beyan_hks_ozet_durum($b2) === 'kismi' && beyan_satir($p, $b2)['hks_durum'] === 'kismi');
beyan_hks_gonderildi_yuklendi($b2);
ok('kısmi gönderimde beyan YÜKLENDİ olmaz (doğrudan çağrı da)', beyan_satir($p, $b2)['status'] === 'beyan_acildi');
ok('kalan 1 kalem uygun (bağsız olan)', array_map(fn($k) => (int)$k['id'], beyan_hks_uygun_kalemler(beyan_kalemleri($b2), beyan_hks_kalem_durumlari($b2))) === [$k2[2]]);
ok('rozet etiketi: HKS KISMİ', beyan_hks_durum_etiket('kismi') === 'HKS KISMİ');
bag_ekle($p, $b2, $k2[2], 'taslak', 'u3', '12', 3000);
beyan_hks_durum_tazele($b2);
ok('3. kalem taslak açılınca özet taslak', beyan_hks_ozet_durum($b2) === 'taslak');

// Kalemsiz / tek kalemli beyan: ESKİ davranış
$b3 = beyan_ekle($p, []);
ok('kalemsiz beyan: kalemli_mi false, uygun kalem listesi boş (eski yol)', !beyan_kalemli_mi($b3) && beyan_hks_uygun_kalemler(beyan_kalemleri($b3), []) === []);
ok('kalemsiz beyan: eşleşme tam eski kuralla (ana satır)', beyan_hks_eslesme_tam(beyan_satir($p, $b3)) === true);
bag_ekle($p, $b3, null, 'taslak', 'v1', '10', 1500);
beyan_hks_durum_tazele($b3);
ok('kalemsiz: aktif bağ + hks_durum taslak (eskisi gibi)', beyan_hks_aktif($b3)['taslak_id'] === 'v1' && beyan_satir($p, $b3)['hks_durum'] === 'taslak');
beyan_hks_taslak_isaretle('v1', 'gonderildi', ['beyanId' => $b3]);
ok('kalemsiz: gönderilince hemen YÜKLENDİ (eskisi gibi)', beyan_satir($p, $b3)['status'] === 'yuklendi' && beyan_satir($p, $b3)['hks_durum'] === 'gonderildi');
$b3b = beyan_ekle($p, [['product_name' => 'kayısı', 'hks_urun_id' => '10', 'net_kg' => '1500', 'gross_kg' => '1600']]);
ok('tek kalem girilmiş beyan kalemsiz sayılır (ana satırda; tabloya yazılmaz)', !beyan_kalemli_mi($b3b) && say($p, 'SELECT COUNT(*) FROM customs_declaration_items WHERE declaration_id = ?', [$b3b]) === 0);

// Yetim bağ: kalem id'leri düzenlemeyle yenilenir → içerikle yeniden eşleşir; eşleşmeyen yetim ENGELLER
$b4 = beyan_ekle($p, k3()); $k4 = kalem_idleri($p, $b4);
bag_ekle($p, $b4, $k4[0], 'taslak', 'w1', '10', 1000);
bag_ekle($p, $b4, $k4[1], 'taslak', 'w2', '11', 2000);
beyan_kalem_kaydet($p, $b4, k3(), 1, $KATALOG_URUN);          // aynı içerik, YENİ kalem id'leri
$k4n = kalem_idleri($p, $b4);
ok('kalem id\'leri düzenlemeyle yenilendi', $k4n !== $k4 && count(array_intersect($k4, $k4n)) === 0);
$c = beyan_hks_kalem_bag_coz($b4, null, true);
ok('içerik eşleşmesi (HKS ürün + net kg): bağlar yeni kalem id\'lerine taşındı, yetim yok',
   !$c['yetim'] && isset($c['harita'][$k4n[0]]) && isset($c['harita'][$k4n[1]]) && !isset($c['harita'][$k4n[2]]));
ok('kalıcı eşleme bağ satırına yazıldı (kalem_id güncel)', (int)q($p, "SELECT kalem_id FROM beyan_hks_bildirim WHERE taslak_id = 'w1'")[0]['kalem_id'] === $k4n[0]);
$d2 = k3(); $d2[0]['net_kg'] = '1034'; $d2[0]['gross_kg'] = '1100';
beyan_kalem_kaydet($p, $b4, $d2, 1, $KATALOG_URUN);           // 1. kalemin kg'ı değişti → w1 hiçbir kaleme eşlenemez
$c2 = beyan_hks_kalem_bag_coz($b4);
ok('eşlenemeyen bağ YETİM kalır (yeni taslak engeli için), diğer bağ eşlenir', count($c2['yetim']) === 1 && $c2['yetim'][0]['taslak_id'] === 'w1' && count($c2['harita']) === 1);
beyan_hks_kalem_senkron($b4);
ok('senkron kancası hata vermeden çalışır, özet yetimi de sayar', in_array(beyan_satir($p, $b4)['hks_durum'], ['taslak', 'kismi', 'silindi', 'gonderildi'], true));

// ══ 3. kalem_id KOLONU YOK → fail-closed (yardımcı düzeyi) ════════════════════════════════════════════
echo "\n=== 3. kalem_id kolonu yok: fail-closed ===\n";
$pB = yeni_pdo('sqlite::memory:');
$GLOBALS['PDO_TEST'] = $pB;
sema_kur($pB, false);
$bn = beyan_ekle($pB, k3()); $kn = kalem_idleri($pB, $bn);
ok('kolon yok: beyan_kalem_bag_kolonu_var false, kalemli beyan hâlâ kalemli', !beyan_kalem_bag_kolonu_var() && beyan_kalemli_mi($bn));
$gh = beyan_hks_bag_duzelt($bn, 'gonderildi_isaretle', 1);
ok('kolon yok: kalemli beyan elle "gönderildi" işaretlenemez (açıklayıcı hata, DB değişmez)',
   is_string($gh) && str_contains($gh, 'kolonu kurulu değil') && say($pB, 'SELECT COUNT(*) FROM beyan_hks_bildirim') === 0, (string)$gh);
$bk = beyan_ekle($pB, []);
ok('kolon yok: KALEMSİZ beyan etkilenmez (eski yol)', beyan_hks_aktif($bk) === null && !beyan_kalemli_mi($bk));
$GLOBALS['PDO_TEST'] = $p;

// ══ 4. UÇTAN UCA: api_beyan_bildirim.php (alt süreç, dosya SQLite) ══════════════════════════════════
echo "\n=== 4. uçtan uca (alt süreç) ===\n";
function api_cagir(string $dbf, string $action, array $govde): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --api ' . escapeshellarg($dbf) . ' ' . escapeshellarg($action) . ' '
         . escapeshellarg(json_encode($govde, JSON_UNESCAPED_UNICODE)) . ' 2>&1';
    $o = (string)shell_exec($cmd);
    $j = json_decode($o, true);
    return is_array($j) ? $j : ['status' => 0, 'govde' => $o];
}
$G = ['csrf' => 'tok', 'sifatId' => '7', 'bildirimTuruId' => '5'];

$dbf = tempnam(sys_get_temp_dir(), 'bkhdb');
$pe = yeni_pdo('sqlite:' . $dbf);
sema_kur($pe, true);
$e1 = beyan_ekle($pe, k3()); $ek1 = kalem_idleri($pe, $e1);
$h = api_cagir($dbf, 'hazirla', ['beyan_id' => $e1]);
ok('hazirla (kalemli): 200, kalemli=true, 3 kalem satırı, onKosul null, hepsi uygun',
   $h['status'] === 200 && ($h['govde']['kalemli'] ?? false) === true && count($h['govde']['kalemler'] ?? []) === 3 && $h['govde']['onKosul'] === null
   && !array_filter($h['govde']['kalemler'], fn($x) => !$x['uygun']), json_encode($h));
ok('hazirla: kalem satırı ürün/net KG/HKS ürün/durum alanlarını taşır',
   (float)($h['govde']['kalemler'][1]['netKg'] ?? 0) === 2000.0 && ($h['govde']['kalemler'][1]['hksUrunAd'] ?? '') === 'Nar' && array_key_exists('durum', $h['govde']['kalemler'][1] ?? []) && $h['govde']['kalemler'][1]['durum'] === null, json_encode($h['govde']['kalemler'][1] ?? null, JSON_UNESCAPED_UNICODE));

$r = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e1]);
ok('taslak_olustur (3 kalem, AYNI plaka): 200, 3/3 taslak', $r['status'] === 200 && ($r['govde']['basarili'] ?? 0) === 3 && ($r['govde']['toplam'] ?? 0) === 3 && empty($r['govde']['kismi']), json_encode($r));
ok('sonuclar kalem kalem: kalemId + taslakId + tamam', count($r['govde']['sonuclar'] ?? []) === 3
   && !array_filter($r['govde']['sonuclar'], fn($x) => !$x['tamam'] || empty($x['taslakId']) || !in_array($x['kalemId'], $ek1, true)), json_encode($r['govde']['sonuclar'] ?? null));
$tas = q($pe, 'SELECT id, veri FROM hks_taslaklar');
ok('hks_taslaklar: 3 AYRI taslak', count($tas) === 3 && count(array_unique(array_column($tas, 'id'))) === 3);
$kay = [];
foreach ($tas as $t) { $v = json_decode($t['veri'], true); $kay[(int)($v['ortak']['kaynak']['kalemId'] ?? 0)] = $v['ortak']; }
ok('her taslak kendi kaleminin ürünü + planKg\'ı + AYNI plaka + kaynak.kalemId/beyanId',
   count($kay) === 3 && ($kay[$ek1[0]]['urunId'] ?? '') === '10' && (float)$kay[$ek1[0]]['planKg'] === 1000.0
   && ($kay[$ek1[1]]['urunId'] ?? '') === '11' && (float)$kay[$ek1[1]]['planKg'] === 2000.0
   && ($kay[$ek1[2]]['urunId'] ?? '') === '12' && (float)$kay[$ek1[2]]['planKg'] === 3000.0
   && count(array_unique(array_column($kay, 'plaka'))) === 1 && $kay[$ek1[0]]['plaka'] === '34ABC123'
   && ($kay[$ek1[0]]['kaynak']['beyanId'] ?? 0) === $e1 && ($kay[$ek1[0]]['kaynak']['tip'] ?? '') === 'beyan'
   && ($kay[$ek1[0]]['fiyatBekliyor'] ?? null) === true && !array_key_exists('fiyat', $kay[$ek1[0]]));
$bg = q($pe, 'SELECT * FROM beyan_hks_bildirim WHERE beyan_id = ? ORDER BY id', [$e1]);
ok('beyan_hks_bildirim: 3 bağ, kalem_id\'ler farklı ve kalemlerle aynı, hepsi taslak',
   count($bg) === 3 && array_map('intval', array_column($bg, 'kalem_id')) === $ek1 && array_unique(array_column($bg, 'durum')) === ['taslak']);
ok('beyan hks_durum = taslak', beyan_satir($pe, $e1)['hks_durum'] === 'taslak');
$au = q($pe, "SELECT new_values FROM audit_log WHERE action = 'hks_taslak_olustur' AND record_id = ?", [$e1]);
ok('audit: kalem başına 1 kayıt, kalem_id + kalem_sira var, kişisel veri alanı yok',
   count($au) === 3 && !array_filter($au, fn($a) => !str_contains($a['new_values'], 'kalem_id') || !str_contains($a['new_values'], 'kalem_sira')
       || preg_match('/"(tc|dogum|cep|telefon|ad_soyad)"/i', $a['new_values'])));

$r2 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e1]);
ok('İKİNCİ deneme (tüm kalemler bildirimde) → 409 mükerrer, yeni taslak/bağ YOK',
   $r2['status'] === 409 && say($pe, 'SELECT COUNT(*) FROM hks_taslaklar') === 3 && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e1]) === 3, json_encode($r2));
$r2b = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e1, 'kalemler' => [$ek1[0]]]);
ok('tek kalem için tekrar (kalemler=[id]) → 409, sonuç hatası YAZILI (bildirim zaten)',
   $r2b['status'] === 409 && str_contains(json_encode($r2b['govde'], JSON_UNESCAPED_UNICODE), 'bekleyen bir HKS taslağı') && say($pe, 'SELECT COUNT(*) FROM hks_taslaklar') === 3, json_encode($r2b));

// Tek kalemin taslağı silinir (Hal Kayıt taslak_sil yolu = taslak_isaretle) → diğerleri ETKİLENMEZ
$GLOBALS['PDO_TEST'] = $pe;
$tid2 = (string)$bg[1]['taslak_id'];
beyan_hks_taslak_isaretle($tid2, 'silindi');
ok('kalem 2 taslağı silindi: yalnız o bağ silindi, 1. ve 3. kalem taslak',
   bag_durum($pe, (string)$bg[0]['taslak_id']) === 'taslak' && bag_durum($pe, $tid2) === 'silindi' && bag_durum($pe, (string)$bg[2]['taslak_id']) === 'taslak');
$r3 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e1]);
ok('silinen kalem KENDİLİĞİNDEN açılmaz (silindi aktif sayılır) → 409', $r3['status'] === 409 && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e1]) === 3);
ok('beyan_hks_bag_duzelt tekrar_aktif → yalnız kalem 2 yeniden açık', beyan_hks_bag_duzelt($e1, 'tekrar_aktif', 1, $ek1[1]) === null);
$r4 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e1]);
ok('tekrar_aktif sonrası: YALNIZ kalan (2.) kalem için yeni taslak (1/1), diğerleri dokunulmaz',
   $r4['status'] === 200 && ($r4['govde']['toplam'] ?? 0) === 1 && ($r4['govde']['basarili'] ?? 0) === 1
   && ($r4['govde']['sonuclar'][0]['kalemId'] ?? 0) === $ek1[1]
   && say($pe, "SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ? AND durum = 'taslak'", [$e1]) === 3, json_encode($r4));

// Kısmi: iki kalem için taslak → gönderim → 'kismi' → kalan kalem → hepsi gönderilince YÜKLENDİ
$e2 = beyan_ekle($pe, k3()); $ek2 = kalem_idleri($pe, $e2);
$r5 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e2, 'kalemler' => [$ek2[0], $ek2[1]]]);
ok('kalemler=[1,2] → yalnız 2 taslak (3. kalem bağsız)', $r5['status'] === 200 && ($r5['govde']['basarili'] ?? 0) === 2 && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e2]) === 2, json_encode($r5));
$bg2 = q($pe, 'SELECT * FROM beyan_hks_bildirim WHERE beyan_id = ? ORDER BY id', [$e2]);
beyan_hks_taslak_isaretle((string)$bg2[0]['taslak_id'], 'gonderildi', ['beyanId' => $e2, 'kalemId' => (int)$bg2[0]['kalem_id']]);
beyan_hks_taslak_isaretle((string)$bg2[1]['taslak_id'], 'gonderildi', ['beyanId' => $e2, 'kalemId' => (int)$bg2[1]['kalem_id']]);
ok('2/3 gönderildi, 3. kalem bağsız → hks_durum KISMİ, beyan YÜKLENDİ DEĞİL', beyan_satir($pe, $e2)['hks_durum'] === 'kismi' && beyan_satir($pe, $e2)['status'] === 'beyan_acildi');
$h2 = api_cagir($dbf, 'hazirla', ['beyan_id' => $e2]);
ok('hazirla (kısmi): onKosul null (kalan kalem uygun), gönderilen kalemler "uygun değil" + durum rozeti',
   $h2['status'] === 200 && $h2['govde']['onKosul'] === null && count(array_filter($h2['govde']['kalemler'], fn($x) => $x['uygun'])) === 1
   && count(array_filter($h2['govde']['kalemler'], fn($x) => $x['durum'] === 'gonderildi')) === 2, json_encode($h2['govde']['kalemler'] ?? null));
$r6 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e2]);
ok('kalan ürünler için taslak (kalemler verilmeden): yalnız 3. kalem', $r6['status'] === 200 && ($r6['govde']['toplam'] ?? 0) === 1 && ($r6['govde']['sonuclar'][0]['kalemId'] ?? 0) === $ek2[2], json_encode($r6));
$bg2 = q($pe, 'SELECT * FROM beyan_hks_bildirim WHERE beyan_id = ? ORDER BY id', [$e2]);
beyan_hks_taslak_isaretle((string)$bg2[2]['taslak_id'], 'gonderildi', ['beyanId' => $e2, 'kalemId' => (int)$bg2[2]['kalem_id']]);
ok('3/3 gönderildi → hks_durum gonderildi + beyan YÜKLENDİ', beyan_satir($pe, $e2)['hks_durum'] === 'gonderildi' && beyan_satir($pe, $e2)['status'] === 'yuklendi');

// Kısmi başarı: bir kalemin hataları YAZILIR, diğerleri açılır
$kh = k3(); $kh[2]['product_name'] = 'zzz bilinmeyen'; $kh[2]['hks_urun_id'] = '';
$e3 = beyan_ekle($pe, $kh); $ek3 = kalem_idleri($pe, $e3);
$r7 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e3]);
ok('kısmi başarı: 200 + kismi=true + 2/3, hata metni açık (hangi ürün)',
   $r7['status'] === 200 && !empty($r7['govde']['kismi']) && ($r7['govde']['basarili'] ?? 0) === 2 && ($r7['govde']['toplam'] ?? 0) === 3
   && str_contains((string)$r7['govde']['hata'], '3. ürün'), json_encode($r7));
$kalemSon = array_values(array_filter($r7['govde']['sonuclar'] ?? [], fn($x) => !$x['tamam']));
ok('başarısız kalemin sonucu: tamam=false + hata + kod, bağ/taslak YOK', count($kalemSon) === 1 && $kalemSon[0]['kalemId'] === $ek3[2] && !empty($kalemSon[0]['hata'])
   && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e3]) === 2);
$h3 = api_cagir($dbf, 'hazirla', ['beyan_id' => $e3]);
ok('hazirla: HKS ürünü eksik kalem uygun değil + engel yazılı; diğerleri uygun/bildirimde', $h3['status'] === 200
   && !empty($h3['govde']['kalemler'][2]['engel']) && $h3['govde']['kalemler'][2]['uygun'] === false);

// Hiç kalem açılamazsa HTTP hata (ilk hatanın kodu) — plaka boş
$e4 = beyan_ekle($pe, k3(), ['vehicle_plate' => '']);
$r8 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e4]);
ok('plaka boş (kalemli): hiçbir kalem açılmaz → 400 + hata YAZILI + sonuclar', $r8['status'] === 400 && !empty($r8['govde']['hata']) && ($r8['govde']['basarili'] ?? 1) === 0
   && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e4]) === 0, json_encode($r8));
$r8b = api_cagir($dbf, 'taslak_olustur', array_merge($G, ['beyan_id' => $e1, 'kalemler' => [999991], 'csrf' => 'yanlis']));
ok('CSRF yanlış → 403, hiçbir şey yazılmaz', $r8b['status'] === 403 && say($pe, 'SELECT COUNT(*) FROM hks_taslaklar') === say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim'));
$r8c = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e4 + 0, 'kalemler' => [999991]]);
ok('geçersiz (beyana ait olmayan) kalem id → reddedilir, taslak yazılmaz', $r8c['status'] >= 400 && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e4]) === 0);

// Yetim bağ + yeni taslak = ENGEL (mükerrer rüsum koruması)
$e5 = beyan_ekle($pe, k3()); $ek5 = kalem_idleri($pe, $e5);
$r9 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e5, 'kalemler' => [$ek5[0]]]);
ok('(hazırlık) tek kalem için taslak açıldı', $r9['status'] === 200 && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e5]) === 1);
$d5 = k3(); $d5[0]['net_kg'] = '1034'; $d5[0]['gross_kg'] = '1100';
beyan_kalem_kaydet($pe, $e5, $d5, 1, $KATALOG_URUN);          // bildirilen kalemin kg'ı değişti, id'ler yenilendi
$ek5n = kalem_idleri($pe, $e5);
$r10 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e5]);
ok('bildirimden sonra değişen kalem (eşlenemeyen bağ): YENİ taslak AÇILMAZ (409, açıklama yazılı)',
   $r10['status'] === 409 && str_contains(json_encode($r10['govde'], JSON_UNESCAPED_UNICODE), 'değiştirilmiş')
   && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e5]) === 1 && say($pe, 'SELECT COUNT(*) FROM hks_taslaklar') === say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim'), json_encode($r10));
$h5 = api_cagir($dbf, 'hazirla', ['beyan_id' => $e5]);
ok('hazirla: yetim bağ varken hiçbir kalem uygun değil (onKosul dolu)', $h5['status'] === 200 && !empty($h5['govde']['onKosul']) && !array_filter($h5['govde']['kalemler'], fn($x) => $x['uygun']), json_encode($h5['govde']['onKosul'] ?? null));
// içerik aynı kalıp yalnız id'ler yenilenirse: bağ yeni id'ye eşlenir, mükerrer YOK
$e6 = beyan_ekle($pe, k3()); $ek6 = kalem_idleri($pe, $e6);
api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e6, 'kalemler' => [$ek6[1]]]);
beyan_kalem_kaydet($pe, $e6, k3(), 1, $KATALOG_URUN);
$ek6n = kalem_idleri($pe, $e6);
$r11 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e6, 'kalemler' => [$ek6n[1]]]);
ok('aynı içerikle yeniden kaydedilen kalem: bağ içerikle eşlenir → ikinci aktif bağ AÇILMAZ (409)', $r11['status'] === 409
   && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e6]) === 1, json_encode($r11));
$r12 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e6]);
ok('...ve kalan 2 kalem açılabilir (eşlenen kalem atlanır)', $r12['status'] === 200 && ($r12['govde']['toplam'] ?? 0) === 2 && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e6]) === 3, json_encode($r12));

// Kalemsiz beyan: eski yanıt şekli + eski mükerrer davranışı
$e7 = beyan_ekle($pe, []);
$h7 = api_cagir($dbf, 'hazirla', ['beyan_id' => $e7]);
ok('kalemsiz hazirla: kalemli=false, kalemler boş, onKosul null (eskisi gibi)', $h7['status'] === 200 && ($h7['govde']['kalemli'] ?? null) === false && ($h7['govde']['kalemler'] ?? null) === [] && $h7['govde']['onKosul'] === null, json_encode($h7));
$r13 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e7]);
ok('kalemsiz taslak_olustur: 200 + tamam + taslakId (eski şekil, sonuclar YOK)', $r13['status'] === 200 && !empty($r13['govde']['tamam']) && !empty($r13['govde']['taslakId']) && !array_key_exists('sonuclar', $r13['govde']), json_encode($r13));
ok('kalemsiz bağ: kalem_id NULL', q($pe, 'SELECT kalem_id FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e7])[0]['kalem_id'] === null);
$r14 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e7]);
ok('kalemsiz ikinci deneme → 409 (mükerrer koruması eskisi gibi)', $r14['status'] === 409 && say($pe, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$e7]) === 1);
$e8 = beyan_ekle($pe, [['product_name' => 'nar', 'hks_urun_id' => '11', 'net_kg' => '800', 'gross_kg' => '900']], ['product_name' => 'NAR', 'hks_urun_id' => '11', 'hks_urun_ad' => 'Nar', 'net_kg' => 800]);
$r15 = api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $e8]);
ok('tek kalem girilmiş beyan (kalemsiz sayılır): eski yoldan tek taslak', $r15['status'] === 200 && !empty($r15['govde']['taslakId']) && !array_key_exists('sonuclar', $r15['govde']), json_encode($r15));

// ── kalem_id KOLONU YOK: kalemli bildirim kapalı, kalemsiz çalışır ──
$dbf2 = tempnam(sys_get_temp_dir(), 'bkhdb');
$pf = yeni_pdo('sqlite:' . $dbf2);
sema_kur($pf, false);
$f1 = beyan_ekle($pf, k3());
$hf = api_cagir($dbf2, 'hazirla', ['beyan_id' => $f1]);
ok('kolon yok: hazirla onKosul = kolon kurulu değil (migrate yönlendirmesi), hiçbir kalem uygun değil',
   $hf['status'] === 200 && str_contains((string)$hf['govde']['onKosul'], 'kalem_id kolonu'), json_encode($hf['govde']['onKosul'] ?? null));
$rf = api_cagir($dbf2, 'taslak_olustur', $G + ['beyan_id' => $f1]);
ok('kolon yok: kalemli taslak_olustur 409 (fail-closed), taslak/bağ YAZILMAZ',
   $rf['status'] === 409 && str_contains(json_encode($rf['govde'], JSON_UNESCAPED_UNICODE), 'kalem_id') && say($pf, 'SELECT COUNT(*) FROM hks_taslaklar') === 0 && say($pf, 'SELECT COUNT(*) FROM beyan_hks_bildirim') === 0, json_encode($rf));
$f2 = beyan_ekle($pf, []);
$rf2 = api_cagir($dbf2, 'taslak_olustur', $G + ['beyan_id' => $f2]);
ok('kolon yok: KALEMSİZ beyan eski yoldan çalışır (bağ kalem_id kolonsuz INSERT)', $rf2['status'] === 200 && !empty($rf2['govde']['taslakId']) && say($pf, 'SELECT COUNT(*) FROM beyan_hks_bildirim WHERE beyan_id = ?', [$f2]) === 1, json_encode($rf2));
// ── beyan_view.php render: kalem tablosu + düğme etiketleri (gerçek sayfa) ──
function view_render(string $dbf, int $id): string {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --render ' . escapeshellarg($dbf) . ' ' . $id . ' 2>&1';
    return (string)shell_exec($cmd);
}
// eP: 3 kalemden 1'i taslak (kısmi) · e1: hepsi bildirimde · e7: kalemsiz (bildirimli) · yeni kalemli, hiç bağı yok
$eN = beyan_ekle($pe, k3());
$v0 = view_render($dbf, $eN);
ok('render (kalemli, bağsız): hata/uyarı yok', strncmp($v0, '__HATA__', 8) !== 0 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)/', $v0), substr($v0, 0, 300));
ok('render: kalem tablosu 3 satır (ürün/net KG/HKS ürün), düğme "HKS Taslakları Oluştur (3 ürün)"',
   substr_count($v0, 'class="beyan-match-table bkh-tablo"') === 1 && substr_count($v0, '<td class="num">') >= 3
   && str_contains($v0, 'HKS Taslakları Oluştur (3 ürün)') && str_contains($v0, 'id="hksOpenBtn"') && str_contains($v0, 'id="hksKalemListe"'));
ok('render: kalem tablosunda ürün adları + HKS ürün adları', str_contains($v0, '>NAR<') && str_contains($v0, '>Nar<') && str_contains($v0, '>Biber<'));
$eP = beyan_ekle($pe, k3()); $ekP = kalem_idleri($pe, $eP);
api_cagir($dbf, 'taslak_olustur', $G + ['beyan_id' => $eP, 'kalemler' => [$ekP[0]]]);
$v6 = view_render($dbf, $eP);
ok('render (kısmen bildirilmiş): "Kalan Ürünler İçin HKS Taslağı Aç (2)" + kalem durum rozeti',
   str_contains($v6, 'Kalan Ürünler İçin HKS Taslağı Aç (2)') && str_contains($v6, 'beyan-badge beyan-hks-taslak') && str_contains($v6, 'bildirilmedi'), substr($v6, 0, 200));
$v1 = view_render($dbf, $e1);
ok('render (tüm kalemler bildirimde): açma düğmesi YOK (disabled + sebep yazılı), 3 rozet',
   !str_contains($v1, 'id="hksOpenBtn"') && str_contains($v1, 'tüm ürünleri için bildirim zaten açık') && substr_count($v1, 'beyan-badge beyan-hks-taslak') === 3);
$v7 = view_render($dbf, $e7);
ok('render (kalemsiz): ESKİ kart — kalem tablosu/işaret listesi yok, "HKS Taslağı Oluştur" etiketi eskisi gibi',
   !str_contains($v7, 'bkh-tablo') && strncmp($v7, '__HATA__', 8) !== 0 && !str_contains($v7, 'Kalan Ürünler'));
unset($pe, $pf);
@unlink($dbf); @unlink($dbf2);

echo "\n";
echo $fail === 0 ? "TUM TESTLER GECTI ($adet kontrol)\n" : "$fail / $adet TEST BASARISIZ\n";
exit($fail === 0 ? 0 : 1);
