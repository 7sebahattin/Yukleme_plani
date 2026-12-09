<?php
// =========================================================
// scripts/beyan_kalem_cikti_smoke.php — Kalemli beyan ÇIKTILARI (v644)
//
// SADECE CLI. Bellek içi SQLite + stub'lanmış auth; gerçek DB/HKS yok, migrate gerçek DB'de ÇALIŞMAZ.
// Kapsam: WhatsApp metni (kalemli / tek kalem / kalemsiz), beyan_view Ürün Bilgileri kartı render,
// liste özeti ("N ürün" rozeti, N+1 YOK), yazdırma verisi (kısa kalem özeti, toplamlar ana satırdan).
//
//   php scripts/beyan_kalem_cikti_smoke.php   → çıkış kodu 0 = geçti
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__);
require_once $ROOT . '/config/role_permission_matrix.php';
ini_set('log_errors', '1');
ini_set('error_log', sys_get_temp_dir() . '/beyan_kalem_cikti_smoke.log');

// Ürün tablosuna giden "declaration_id IN" okumalarını sayan PDO (N+1 denetimi).
class SayanPDO extends PDO {
    public int $kalemOkuma = 0;
    #[\ReturnTypeWillChange]
    public function prepare(string $q, array $o = []) {
        if (stripos($q, 'FROM customs_declaration_items') !== false && stripos($q, 'IN (') !== false) $this->kalemOkuma++;
        return parent::prepare($q, $o);
    }
}
$PDO_TEST = new SayanPDO('sqlite::memory:');
$PDO_TEST->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$PDO_TEST->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$PDO_TEST->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);
function db(): PDO { global $PDO_TEST; return $PDO_TEST; }

$PERMS = ['beyan.read', 'beyan.write', 'beyan.delete', 'records.write', 'maliyet.read'];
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
  created_by INT, updated_by INT, created_at TEXT DEFAULT '2026-12-01 10:00',
  updated_at TEXT, deleted_at TEXT)");
db()->exec("CREATE TABLE beyan_hks_bildirim (
  id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT, hks_firma_id TEXT,
  hks_firma_ad TEXT, taslak_id TEXT, gonderim_id TEXT, durum TEXT,
  urun_id TEXT, urun_ad TEXT, ulke_id TEXT, ulke_ad TEXT, plaka TEXT,
  kg REAL, fiyat REAL, hata_metni TEXT, created_by INT,
  created_at TEXT DEFAULT '2026-12-02 10:00', updated_at TEXT)");
db()->exec("CREATE TABLE hks_eslesme (id INTEGER PRIMARY KEY AUTOINCREMENT, tip TEXT, kaynak_norm TEXT, hks_id TEXT, hks_ad TEXT, kullanim INT, updated_at TEXT)");
db()->exec("CREATE TABLE hks_kv (anahtar TEXT PRIMARY KEY, deger TEXT)");
db()->exec("CREATE TABLE hks_firmalar (id TEXT PRIMARY KEY, ad TEXT, vergi_no TEXT)");
db()->exec("CREATE TABLE hks_gonderilenler (id TEXT PRIMARY KEY, zaman TEXT, firma_id TEXT, urun_ad TEXT, fiyat REAL)");
db()->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT DEFAULT 'yukleme', tarih TEXT, firma TEXT, parti_no TEXT, alici TEXT, ulasim TEXT, gumruk TEXT, urun TEXT, durum TEXT, locked_at TEXT, urun_sahibi_id INT, on_plaka TEXT, arka_plaka TEXT, gidecek_ulke TEXT)");
db()->exec("CREATE TABLE material_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, type TEXT, is_active INT DEFAULT 1, color TEXT)");
db()->exec("CREATE TABLE cost_sheets (id INTEGER PRIMARY KEY AUTOINCREMENT, record_id INT, sheet_no TEXT, sale_unit_price REAL, currency_code TEXT, currency_rate REAL, deleted_at TEXT)");
db()->exec("CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT, entity TEXT, entity_id INT, old_values TEXT, new_values TEXT, user_id INT, created_at TEXT)");
db()->exec(beyan_kalem_ddl(db()));   // yalnız bellek içi SQLite

db()->prepare("INSERT INTO hks_kv (anahtar, deger) VALUES ('listeler_cache', ?)")
   ->execute([json_encode([
        'zaman'   => '2026-12-01T10:00:00+03:00',
        'urunler' => [['id' => '101', 'ad' => 'Nar'], ['id' => '202', 'ad' => 'Biber Salçalık (Kapya)'], ['id' => '10', 'ad' => 'Kayısı']],
        'ulkeler' => [['id' => '20', 'ad' => 'Gürcistan']],
        'sifatlar' => [['id' => '7', 'ad' => 'İhracat']],
        'bildirimTurleri' => [['id' => '5', 'ad' => 'Satış']],
        'isletmeTurleri' => [['id' => '3', 'ad' => 'Yurt Dışı']],
   ], JSON_UNESCAPED_UNICODE)]);

$F = 0; $N = 0;
function ok(string $ad, bool $d, string $ek = ''): void {
    global $F, $N; $N++;
    if (!$d) $F++;
    printf("%-78s %s%s\n", $ad, $d ? 'OK' : '*** FAIL', (!$d && $ek !== '') ? '  :: ' . $ek : '');
}

function render_beyan(int $id): string {
    global $ROOT;
    static $tmp = null;
    if ($tmp === null) {
        $src = (string)file_get_contents($ROOT . '/beyan_view.php');
        $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth)\.php';\s*$/m", '', $src);
        $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
        $tmp = sys_get_temp_dir() . '/beyan_kalem_cikti_view_' . getmypid() . '.php';
        file_put_contents($tmp, $src);
        register_shutdown_function(static function () use ($tmp): void { if (is_file($tmp)) unlink($tmp); });
    }
    $_GET = ['id' => (string)$id];
    ob_start();
    try { include $tmp; }
    catch (Throwable $e) { ob_end_clean(); return '__HATA__' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(); }
    return (string)ob_get_clean();
}

function render_liste(): string {
    global $ROOT;
    global $q, $f_status, $f_urun, $f_marka, $f_depo, $tarih_bas, $tarih_bit, $page, $bek_q, $bek_page;
    static $tmp = null;
    if ($tmp === null) {
        $src = (string)file_get_contents($ROOT . '/beyanlar.php');
        $src = preg_replace("/^\s*require_once __DIR__ \. '\/config\/(db|auth)\.php';\s*$/m", '', $src);
        $src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
        $src = str_replace('const BEYAN_PER_PAGE = 50;', "defined('BEYAN_PER_PAGE') || define('BEYAN_PER_PAGE', 50);", $src);
        $src = str_replace("__DIR__ . '/", var_export($ROOT, true) . " . '/", $src);
        $a = strpos($src, 'function valid_date_beyan');
        $b = strpos($src, "defined('BEYAN_PER_PAGE')");
        $src = substr($src, 0, $a) . "if (!function_exists('beyan_url')) {\n" . substr($src, $a, $b - $a) . "\n}\n" . substr($src, $b);
        $tmp = sys_get_temp_dir() . '/beyan_kalem_cikti_liste_' . getmypid() . '.php';
        file_put_contents($tmp, $src);
        register_shutdown_function(static function () use ($tmp): void { if (is_file($tmp)) unlink($tmp); });
    }
    $_GET = [];
    ob_start();
    try { include $tmp; }
    catch (Throwable $e) { ob_end_clean(); return '__HATA__' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(); }
    return (string)ob_get_clean();
}

// ── Veri: sahip mesajındaki 3 kalem ────────────────────────────────────────
$katalog = [['id' => '101', 'ad' => 'Nar'], ['id' => '202', 'ad' => 'Biber Salçalık (Kapya)'], ['id' => '10', 'ad' => 'Kayısı']];
$K3 = [
    ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 4,  'crate_count' => 576,  'crate_type' => 'TAHTA',   'gross_kg' => 3716,  'net_kg' => 3328],
    ['product_name' => 'NAR', 'product_variety' => 'HİCAZ', 'pallet_count' => 2,  'crate_count' => 288,  'crate_type' => 'PLASTİK', 'gross_kg' => 1866,  'net_kg' => 1730],
    ['product_name' => 'KAPYA BİBER', 'product_variety' => '', 'pallet_count' => 20, 'crate_count' => 1936, 'crate_type' => 'PLASTİK', 'gross_kg' => 11630, 'net_kg' => 9960],
];
function beyan_yaz(string $parti, array $ek = []): int {
    $v = array_merge(['party_no' => $parti, 'company_name' => 'LTD PROGRESI', 'transport_type' => 'GÜRCİSTAN/KARAYOLU', 'exit_depot' => 'RENOVA',
        'buyer_name' => 'LTD PROGRESI', 'contact_person' => 'ANIL BEY', 'status' => 'beyan_acildi',
        'product_name' => 'KAYISI', 'product_variety' => 'PRICIA', 'pallet_count' => 10, 'gross_kg' => 9000, 'net_kg' => 8000,
        'crate_count' => 500, 'crate_type' => 'PLASTİK', 'vehicle_plate' => null], $ek);
    $cols = array_keys($v);
    $st = db()->prepare('INSERT INTO customs_declarations (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
    $st->execute(array_values($v));
    return (int)db()->lastInsertId();
}
$ID_TEK  = beyan_yaz('61-100');
$ID_KAL  = beyan_yaz('61-285');
beyan_kalem_kaydet(db(), $ID_KAL, $K3, 1, $katalog);
$row_kal = db()->query("SELECT * FROM customs_declarations WHERE id=$ID_KAL")->fetch();
$row_tek = db()->query("SELECT * FROM customs_declarations WHERE id=$ID_TEK")->fetch();
$kal3    = beyan_kalemleri($row_kal);

echo "=== 0. Ön koşul: ana satır toplam taşır ===\n";
ok('kalemli beyan: 3 kalem', count($kal3) === 3 && beyan_kalemli_mi($row_kal));
ok('ana satır toplamları palet 26 / kasa 2800 / brüt 17212 / net 15018',
   (int)$row_kal['pallet_count'] === 26 && (int)$row_kal['crate_count'] === 2800 && (int)$row_kal['gross_kg'] === 17212 && (int)$row_kal['net_kg'] === 15018);

echo "=== 1. WhatsApp metni ===\n";
$wa = beyan_whatsapp_metin($row_kal, $kal3);
ok('kalemli: 3 ürün bloğu', substr_count($wa, '🍎 *ÜRÜN ') === 3, $wa);
ok('kalemli: ÜRÜN 1 NAR HİCAZ + 4 PALET + TAHTA 576', str_contains($wa, "🍎 *ÜRÜN 1:* NAR HİCAZ\n🚚 *MİKTAR:* 4 PALET\n▪️ *BRÜT:* 3.716 KG\n▪️ *NET:* 3.328 KG\n▪️ *TAHTA:* 576 ADET"), $wa);
ok('kalemli: ÜRÜN 3 KAPYA BİBER + 20 PALET + PLASTİK 1.936', str_contains($wa, "🍎 *ÜRÜN 3:* KAPYA BİBER\n🚚 *MİKTAR:* 20 PALET\n▪️ *BRÜT:* 11.630 KG\n▪️ *NET:* 9.960 KG\n▪️ *PLASTİK:* 1.936 ADET"), $wa);
ok('kalemli: TOPLAM bölümü 26 palet / 17.212 / 15.018 / 2.800',
   str_contains($wa, "⚖️ *TOPLAM*\n🚚 *MİKTAR:* 26 PALET\n▪️ *BRÜT:* 17.212 KG\n▪️ *NET:* 15.018 KG\n▪️ *KASA:* 2.800 ADET"), $wa);
ok('kalemli: tek-ürün düzeni (ÜRÜN: / YÜK BİLGİLERİ) kullanılmaz', !str_contains($wa, '*ÜRÜN:*') && !str_contains($wa, 'YÜK BİLGİLERİ'));
ok('kalemli: parti no, firma, alıcı, çıkış korunur', str_contains($wa, '📦 *PARTİ NO:* 61-285') && str_contains($wa, '🏢 *LTD PROGRESI*') && str_contains($wa, '🤝 *ALICI:* LTD PROGRESI') && str_contains($wa, '🏭 *ÇIKIŞ:* RENOVA'));
ok('kalemli: kalem sırası parti no → ürünler → ayraç → çıkış', strpos($wa, 'PARTİ NO') < strpos($wa, 'ÜRÜN 1') && strpos($wa, 'TOPLAM') < strpos($wa, 'ÇIKIŞ'));
// kalemsiz / tek kalem = ESKİ çıktı birebir
$eski_tek = beyan_whatsapp_metin($row_tek);
ok('tek kalem: 2. parametre null ile aynı', beyan_whatsapp_metin($row_tek, null) === $eski_tek);
ok('tek kalem: sentetik tek kalem verilince BİREBİR aynı', beyan_whatsapp_metin($row_tek, beyan_kalemleri($row_tek)) === $eski_tek);
ok('tek kalem: boş kalem listesi ile BİREBİR aynı', beyan_whatsapp_metin($row_tek, []) === $eski_tek);
ok('tek kalem: eski düzen (ÜRÜN: KAYISI PRICIA + YÜK BİLGİLERİ)', str_contains($eski_tek, "🍎 *ÜRÜN:* KAYISI PRICIA\n🚚 *MİKTAR:* 10 PALET\n\n⚖️ *YÜK BİLGİLERİ*"));
$wa_ana = beyan_whatsapp_metin($row_kal);
ok('kalem parametresi verilmezse kalemli beyan da eski (toplam satırı) düzeniyle çıkar', !str_contains($wa_ana, 'ÜRÜN 1'));
$wa_tmz = beyan_whatsapp_metin($row_kal, [['product_name' => 'A*B_C', 'gross_kg' => 5], ['product_name' => 'D~E', 'gross_kg' => 6]]);
ok('değerlerdeki WhatsApp biçim karakterleri temizlenir', str_contains($wa_tmz, '🍎 *ÜRÜN 1:* AB C') && str_contains($wa_tmz, '🍎 *ÜRÜN 2:* DE'), $wa_tmz);
ok('boş kalemler atlanır (<2 dolu kalem → eski düzen)', beyan_whatsapp_metin($row_tek, [['product_name' => 'X', 'net_kg' => 5], ['product_name' => '']]) === $eski_tek);

echo "=== 2. Liste kısa özeti ===\n";
$oz = beyan_kalem_kisa_ozet($kal3);
ok('kısa özet "NAR HİCAZ 4P · NAR HİCAZ 2P · KAPYA BİBER 20P"', $oz === 'NAR HİCAZ 4P · NAR HİCAZ 2P · KAPYA BİBER 20P', $oz);
ok('tek kalemde özet boş', beyan_kalem_kisa_ozet(beyan_kalemleri($row_tek)) === '');
ok('palet yoksa yalnız ad', beyan_kalem_kisa_ozet([['product_name' => 'A', 'pallet_count' => null], ['product_name' => 'B', 'pallet_count' => 3]]) === 'A · B 3P');

echo "=== 3. Yazdırma verisi ===\n";
$toplu = beyan_kalemleri_toplu([$row_kal, $row_tek]);
$yz = beyan_bekleyen_yazdir_veri([$row_kal, $row_tek], [], 'DEPO', '', $toplu);
$etik = array_column($yz['kolonlar'], 'l');
$uIx = array_search('Ürün / Çeşit', $etik, true);
$pIx = array_search('Palet', $etik, true); $bIx = array_search('Brüt KG', $etik, true); $nIx = array_search('Net KG', $etik, true); $kIx = array_search('Kasa', $etik, true);
ok('kalemli satır: ürün hücresi kısa kalem özeti', $yz['satirlar'][0][$uIx] === 'NAR HİCAZ 4P · NAR HİCAZ 2P · KAPYA BİBER 20P', $yz['satirlar'][0][$uIx]);
ok('kalemli satır: toplam sütunları ana satırdan (26 / 2.800 / 17.212 / 15.018)',
   $yz['satirlar'][0][$pIx] === '26' && $yz['satirlar'][0][$kIx] === '2.800' && $yz['satirlar'][0][$bIx] === '17.212' && $yz['satirlar'][0][$nIx] === '15.018');
ok('tek kalemli satır: eski "ÜRÜN ÇEŞİT" biçimi', $yz['satirlar'][1][$uIx] === 'KAYISI PRICIA', $yz['satirlar'][1][$uIx]);
ok('TOPLAM satırı iki beyanın toplamı', (int)str_replace('.', '', $yz['toplam'][$pIx]) === 36 && (int)str_replace('.', '', $yz['toplam'][$nIx]) === 23018);
$yz_eski = beyan_bekleyen_yazdir_veri([$row_kal, $row_tek], [], 'DEPO', '');
ok('kalem parametresi verilmezse eski veri (ana satır "NAR + KAPYA BİBER" özeti)', str_contains($yz_eski['satirlar'][0][$uIx], 'NAR + KAPYA BİBER'));

echo "=== 4. beyan_view Ürün Bilgileri kartı ===\n";
$h = render_beyan($ID_KAL);
ok('kalemli render hatasız', !str_starts_with($h, '__HATA__'), substr($h, 0, 300));
ok('kalem tablosu var (bvk-tablo) + "3 ürün" rozeti', str_contains($h, 'bvk-tablo') && str_contains($h, '3 ürün'));
ok('tablo: 3 kalem satırı + TOPLAM', preg_match('~<tbody>(.*?)</tbody>~s', (string)(preg_match('~<table class="data-table bvk-tablo">(.*?)</table>~s', $h, $mt) ? $mt[1] : ''), $mb) === 1 && substr_count($mb[1], '<tr>') === 3 && str_contains($mt[1], 'TOPLAM'));
ok('tablo: kalem değerleri (HİCAZ, TAHTA 576, 3.716, 9.960, KAPYA BİBER)', str_contains($h, 'HİCAZ') && str_contains($h, '576 TAHTA') && str_contains($h, '3.716') && str_contains($h, '9.960') && str_contains($h, 'KAPYA BİBER'));
ok('toplam: 26 palet, 2.800 kasa, 17.212 brüt, 15.018 net', preg_match('~bvk-toplam.*?</tfoot>~s', $h, $mf) === 1 && str_contains($mf[0], '>26<') && str_contains($mf[0], '2.800') && str_contains($mf[0], '17.212') && str_contains($mf[0], '15.018'));
ok('mobil kartlar (mobile-only) + toplam kartı', str_contains($h, 'bvk-kartlar mobile-only') && substr_count($h, 'class="bvk-kart"') === 3 && str_contains($h, 'bvk-kart-toplam'));
ok('tablo masaüstü (pc-only), tek-ürün ızgarası kalemlide yok', str_contains($h, 'table-wrap pc-only bvk-wrap') && !str_contains($h, '<span class="lbl">Ürün Çeşidi</span>'));
ok('WhatsApp JSON kalemli metni taşır', preg_match('~<script type="application/json" id="waMetin">(.*?)</script>~s', $h, $mw) === 1 && str_contains((string)json_decode($mw[1]), 'ÜRÜN 3:'));
$h1 = render_beyan($ID_TEK);
ok('tek ürünlü render hatasız', !str_starts_with($h1, '__HATA__'), substr($h1, 0, 300));
ok('tek ürünlü: kart ESKİSİ gibi (ızgara, kalem tablosu/rozet YOK)', str_contains($h1, '<span class="lbl">Ürün Çeşidi</span>') && !str_contains($h1, 'bvk-tablo') && !str_contains($h1, 'bl-kalem-rozet'));
ok('tek ürünlü: WhatsApp metni eski çıktıyla aynı', preg_match('~<script type="application/json" id="waMetin">(.*?)</script>~s', $h1, $mw1) === 1 && json_decode($mw1[1]) === beyan_whatsapp_metin(beyan_redact_fields($row_tek)));
$PERMS_ESKI = $PERMS;
$PERMS = ['beyan.read', 'beyan.write', 'records.write', 'beyan.permissions.detailed'];   // hks.read yok
$h_r = render_beyan($ID_KAL);
ok('hks.read yoksa kalem tablosunda HKS Ürün sütunu yok', !str_starts_with($h_r, '__HATA__') && str_contains($h_r, 'bvk-tablo') && !str_contains($h_r, '<th>HKS Ürün</th>'));
$PERMS = $PERMS_ESKI;
ok('hks.read varken HKS Ürün sütunu var', str_contains($h, '<th>HKS Ürün</th>'));

echo "=== 5. Liste (beyanlar.php + _beyan_liste.php) ===\n";
db()->exec("UPDATE customs_declarations SET vehicle_plate='34ABC123' WHERE id IN ($ID_TEK)");
db()->kalemOkuma = 0;
$l = render_liste();
ok('liste render hatasız', !str_starts_with($l, '__HATA__'), substr($l, 0, 300));
ok('kalemli satırda "3 ürün" rozeti (masaüstü + mobil)', substr_count($l, 'bl-kalem-rozet') === 2 && str_contains($l, '3 ürün'));
ok('kalem kısa özeti listede', str_contains($l, 'NAR HİCAZ 4P · NAR HİCAZ 2P · KAPYA BİBER 20P'));
ok('ana satır "NAR + KAPYA BİBER" gösterilir (taşma sarmalayıcısı bl-urun-hucre içinde)', str_contains($l, 'bl-urun-hucre') && str_contains($l, 'NAR + KAPYA BİBER'));
ok('tek ürünlü satırda rozet yok (yalnız kalemli beyan işaretlenir)', substr_count($l, 'bl-kalem-rozet') === 2);
ok('N+1 YOK: kalem tablosu liste başına TEK toplu sorgu', db()->kalemOkuma === 1, (string)db()->kalemOkuma);
ok('yazdırma verisi sayfada kalem özetiyle gelir', preg_match('~id="bekleyenYazdirVeri">(.*?)</script>~s', $l, $my) === 1 && str_contains((string)$my[1], 'NAR HİCAZ 4P'));
ok('liste toplamları ana satırdan (17.212 / 15.018)', str_contains($l, '17.212') && str_contains($l, '15.018'));

echo "=== 6. Tablo yokken (migrate basılmadı) eski davranış ===\n";
db()->exec('ALTER TABLE customs_declaration_items RENAME TO customs_declaration_items_gizli');
// beyan_kalem_hazir() olumlu sonucu önbellekler; yeni PDO ile sınanamaz — yalnız saf yolları doğrula.
$tablosuz = [beyan_kalem_normalle($row_kal, null, 1)];
ok('tek sentetik kalem → WhatsApp eski düzen', beyan_whatsapp_metin($row_kal, $tablosuz) === beyan_whatsapp_metin($row_kal));
db()->exec('ALTER TABLE customs_declaration_items_gizli RENAME TO customs_declaration_items');

echo "\n$N test, $F başarısız\n";
if ($F === 0) echo "TUM TESTLER GECTI\n";
exit($F === 0 ? 0 : 1);
