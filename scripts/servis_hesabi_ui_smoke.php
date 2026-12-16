<?php
declare(strict_types=1);
// =========================================================
// scripts/servis_hesabi_ui_smoke.php — v662 Servis Hesabı: üstte ÇAVUŞ TOPLAMLARI, gün gün renkli
// Günlük Döküm tablosu (tablo-kart), açık temada okunur kutular ve XLSX (Çavuş Toplu Döküm deseni).
// Gerçek sayfa ALT SÜREÇTE (dosya tabanlı SQLite; canlı DB'ye dokunmaz).
//   php scripts/servis_hesabi_ui_smoke.php        (SH_DUMP=<dosya> ekran HTML'ini Playwright için yazar)
// =========================================================
if (PHP_SAPI !== 'cli') exit(1);
error_reporting(E_ALL);
$ROOT = dirname(__DIR__);
require_once $ROOT . '/vendor/autoload.php';
$pass = 0; $fail = 0;
function t(string $n, bool $v, string $d = ''): void { global $pass, $fail; if ($v) { $pass++; echo "PASS $n\n"; } else { $fail++; echo "FAIL $n" . ($d !== '' ? " :: $d" : '') . "\n"; } }

$dbDosya = sys_get_temp_dir() . '/sh_ui_' . getmypid() . '.sqlite';
@unlink($dbDosya);
$db = new PDO('sqlite:' . $dbDosya);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
function db(): PDO { global $db; return $db; }
function is_admin(): bool { return true; }
function can(string $p): bool { return true; }
function audit_log_event(...$a): void {}
require_once $ROOT . '/config/pdks_gunluk.php';
require_once $ROOT . '/config/pdks_hakedis.php';
require_once $ROOT . '/config/pdks_servis_hesap.php';

$db->exec("CREATE TABLE foremen (id INTEGER PRIMARY KEY, name TEXT, is_active INT DEFAULT 1)");
$db->exec("CREATE TABLE foreman_service_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, foreman_id INT, big_rate TEXT, small_rate TEXT, currency TEXT DEFAULT 'TRY', valid_from TEXT, valid_to TEXT, is_active INT DEFAULT 1)");
$db->exec("CREATE TABLE daily_session_services (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INT, foreman_id INT, work_date TEXT, depo TEXT DEFAULT '', service_type TEXT, quantity INT, is_voided INT DEFAULT 0)");
$db->exec("CREATE TABLE servis_odemeleri (id INTEGER PRIMARY KEY AUTOINCREMENT, payment_date TEXT, amount TEXT, currency TEXT, payment_method TEXT, reference_no TEXT, description TEXT, depo TEXT DEFAULT '', status TEXT DEFAULT 'valid', created_by_user_id INT, created_at TEXT, cancelled_at TEXT, cancelled_by_user_id INT, cancellation_reason TEXT)");
$db->exec("INSERT INTO foremen (id,name) VALUES (1,'ÇAVUŞ A'),(2,'ÇAVUŞ B')");
$db->exec("INSERT INTO foreman_service_rates (foreman_id,big_rate,small_rate,valid_from) VALUES (1,'500.00','250.00','2026-01-01')");
// 3 gün; 1. ve 2. gün iki çavuş (aynı gün aynı ton); Çavuş B fiyatsız
$db->exec("INSERT INTO daily_session_services (session_id,foreman_id,work_date,depo,service_type,quantity) VALUES
 (10,1,'2026-11-01','Depo A','BUYUK',1),(11,2,'2026-11-01','Depo A','KUCUK',2),
 (12,1,'2026-11-02','Depo A','BUYUK',1),(13,2,'2026-11-02','Depo A','KUCUK',3),(13,2,'2026-11-02','Depo A','BUYUK',1),
 (14,1,'2026-11-03','Depo A','KUCUK',4)");

echo "=== 1. Çekirdek: pdks_servis_hesap_cavus_ozet ===\n";
$sat = pdks_servis_hesap_satirlari('2026-11-01', '2026-11-30', 'Depo A', null, $db);
$co = pdks_servis_hesap_cavus_ozet($sat);
t('1a) iki çavuş satırı, ada göre sıralı', array_column($co, 'cavus') === ['ÇAVUŞ A', 'ÇAVUŞ B'], json_encode($co, JSON_UNESCAPED_UNICODE));
t('1b) Çavuş A: 3 gün · Büyük 2 · Küçük 4 · 2000,00', $co[0]['gun'] === 3 && $co[0]['buyuk'] === 2 && $co[0]['kucuk'] === 4 && $co[0]['tutar_kurus'] === 200000);
t('1c) Çavuş B: 2 gün · Büyük 1 · Küçük 5 · fiyatsız 2 gün', $co[1]['gun'] === 2 && $co[1]['buyuk'] === 1 && $co[1]['kucuk'] === 5 && $co[1]['fiyatsiz_gun'] === 2 && $co[1]['tutar_kurus'] === 0);
$oz = pdks_servis_hesap_ozet($sat);
t('1d) toplamlar dönem özetiyle aynı (3 / 9)', array_sum(array_column($co, 'buyuk')) === $oz['TRY']['buyuk'] && array_sum(array_column($co, 'kucuk')) === $oz['TRY']['kucuk'] && $oz['TRY']['kucuk'] === 9);
$sx = $sat; $sx[0]['hakedis_eski'] = true;
$cx = pdks_servis_hesap_cavus_ozet($sx);
t('1e) çavuşa ödenmiş (hakedis_eski) gün adet/tutara girmez, eski_kurus\'ta durur', $cx[0]['gun'] === 2 && $cx[0]['buyuk'] === 1 && $cx[0]['eski_kurus'] === 50000);
t('1f) boş girdi → []', pdks_servis_hesap_cavus_ozet([]) === []);

$ALT = <<<'PHPKOD'
<?php
declare(strict_types=1);
$db = new PDO('sqlite:' . getenv('SH_DB'));
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$_izinler = array_filter(explode(',', (string)getenv('SH_IZIN')));
function db(): PDO { global $db; return $db; }
function current_user(): ?array { return ['id' => 1, 'username' => 'test']; }
function can(string $p): bool { global $_izinler; return in_array($p, $_izinler, true); }
function require_perm(string $p): void { if (!can($p)) forbidden(); }
function is_admin(): bool { return false; }
function active_depot(): ?string { return 'Depo A'; }
function audit_log_event(...$a): void {}
function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function render_flash(): void {}
function forbidden($m = ''): void { http_response_code(403); exit('forbidden'); }
function base_url(): string { return '/'; }
function require_login(): array { return current_user(); }
function render_header($t, $p = false): void { echo "HEADER\n"; }
function render_footer($p = false): void { echo "FOOTER\n"; }
require_once __ROOT__ . '/config/pdks_gunluk.php';
require_once __ROOT__ . '/config/pdks_hakedis.php';
require_once __ROOT__ . '/config/pdks_servis_hesap.php';
$_GET = json_decode((string)getenv('SH_GET'), true) ?: [];
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/servis_hesabi.php';
$src = file_get_contents(__ROOT__ . '/servis_hesabi.php');
$src = preg_replace('/^\s*require_once __DIR__ \. \'\/config\/(db|pdks_gunluk|pdks_hakedis|pdks_servis_hesap|auth|pdks_cari)\.php\';.*$/m', '', $src);
$src = str_replace("__DIR__ . '/config/xlsx_export.php'", var_export(__ROOT__ . '/config/xlsx_export.php', true), $src);
$src = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $src);
$src = str_replace(["require_pdks_cari('accounts');", 'pdks_gunluk_sayfa_kapisi($pdo);'], '', $src);   // kapılar başka testlerde
$src = preg_replace('/^<\?php\s*$/m', '', $src, 1);
$src = preg_replace('/^declare\(strict_types=1\);\s*$/m', '', $src);
eval($src);
PHPKOD;
$ALT = str_replace('__ROOT__', var_export($ROOT, true), $ALT);
function sayfa(string $kod, array $get, string $izin, string $et): array {
    global $dbDosya;
    $tmp = sys_get_temp_dir() . '/sh_ui_' . $et . '_' . getmypid();
    file_put_contents("$tmp.php", $kod);
    exec('SH_DB=' . escapeshellarg($dbDosya) . ' SH_GET=' . escapeshellarg(json_encode($get)) . ' SH_IZIN=' . escapeshellarg($izin)
        . ' php ' . escapeshellarg("$tmp.php") . ' > ' . escapeshellarg("$tmp.out") . ' 2> ' . escapeshellarg("$tmp.err"), $_, $rc);
    $o = [$rc, (string)file_get_contents("$tmp.out"), (string)file_get_contents("$tmp.err"), "$tmp.out"];
    @unlink("$tmp.php"); @unlink("$tmp.err");
    return $o;
}
$hataYok = fn(array $o) => $o[0] === 0 && !preg_match('/Fatal|Warning|Notice|Deprecated/', $o[2] . $o[1]);

echo "\n=== 2. Ekran ===\n";
$o = sayfa($ALT, ['ay' => '2026-11'], 'reports.export', 'ekran');
t('2a) çalıştı, hata yok', $hataYok($o), $o[2] . substr($o[1], 0, 300));
if (getenv('SH_DUMP')) {
    $css = '<meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="file://' . $ROOT . '/assets/style.css"><link rel="stylesheet" href="file://' . $ROOT . '/assets/pdks.css"><body class="">';
    file_put_contents((string)getenv('SH_DUMP'), $css . str_replace(["HEADER\n", "FOOTER\n"], '', $o[1]) . '<script src="file://' . $ROOT . '/assets/app.js"></script>');
}
$h = $o[1];
t('2b) Çavuş Toplamları tablosu Günlük Döküm\'den ÖNCE', ($a = strpos($h, 'id="svCavusTablo"')) !== false && ($b = strpos($h, 'id="svTablo"')) !== false && $a < $b);
t('2c) çavuş satırı: ÇAVUŞ A 3 gün · 2 · 4', (bool)preg_match('~<strong>ÇAVUŞ A</strong></td>\s*<td class="sv-h-sayi">3</td>\s*<td class="sv-h-sayi"><strong>2</strong></td>\s*<td class="sv-h-sayi"><strong>4</strong></td>~', $h));
t('2d) TOPLAM satırı 5 gün · 3 · 9', (bool)preg_match('~<td>TOPLAM</td>\s*<td class="sv-h-sayi">5</td>\s*<td class="sv-h-sayi">3</td>\s*<td class="sv-h-sayi">9</td>~', $h));
t('2e) iki tablo da tablo-kart (telefonda kart)', substr_count($h, 'class="data-table tablo-kart sv-h-tablo"') === 2);
preg_match_all('~<tr class="(sv-g[01])( sv-gyeni)?">~', $h, $m);
t('2f) gün bandı: aynı gün aynı ton, gün değişince ton + üst çizgi', $m[1] === ['sv-g0', 'sv-g0', 'sv-g1', 'sv-g1', 'sv-g0'] && $m[2] === [' sv-gyeni', '', ' sv-gyeni', '', ' sv-gyeni'], json_encode($m));
t('2g) açık tema: sabit #888 / #fff zemin yok, kutu kart zeminli', !str_contains($h, 'color:#888') && !str_contains($h, 'background:#fff') && str_contains($h, '.sv-h-kutu { background:var(--card)'));
t('2h) XLSX İndir bağlantısı (reports.export)', str_contains($h, 'servis_hesabi.php?ay=2026-11&amp;xlsx=1'));
$oN = sayfa($ALT, ['ay' => '2026-11'], '', 'ekranN');
t('2i) export izni yoksa XLSX bağlantısı yok', $hataYok($oN) && !str_contains($oN[1], 'xlsx=1'));
$oB = sayfa($ALT, ['ay' => '2026-05'], 'reports.export', 'bos');
t('2j) boş ay: iki tabloda boş satır, TOPLAM yok', $hataYok($oB) && substr_count($oB[1], 'Bu dönemde servis kaydı yok.') === 2 && !str_contains($oB[1], '<td>TOPLAM</td>'));

echo "\n=== 3. XLSX ===\n";
require_once $ROOT . '/scripts/_xlsx_altsurec.php';
$x = sayfa($ALT, ['ay' => '2026-11', 'xlsx' => '1'], 'reports.export', 'xl');
t('3a) geçerli zip', $x[0] === 0 && str_starts_with($x[1], "PK\x03\x04") && !str_contains($x[2], 'Fatal'), $x[2] . substr($x[1], 0, 200));
$sh = \PhpOffice\PhpSpreadsheet\IOFactory::load($x[3])->getActiveSheet(); @unlink($x[3]);
$ham = $sh->toArray(null, false, false);
$duz = array_merge(...$ham);
t('3b) iki blok başlığı', in_array('Çavuş Toplamları', $duz, true) && in_array('Günlük Döküm', $duz, true));
$bs = xlsx_satir_bul($sh, 'Gün');
$kB = xlsx_sutun_bul($sh, $bs, 'Büyük (adet)'); $kK = xlsx_sutun_bul($sh, $bs, 'Küçük (adet)');
$satA = 0; for ($i = $bs + 1; $i < $bs + 5; $i++) if ($sh->getCell('A' . $i)->getValue() === 'ÇAVUŞ A') $satA = $i;
t('3c) Çavuş Toplamları: ÇAVUŞ A 2 / 4 (sayı)', $satA > 0 && (int)$sh->getCell($kB . $satA)->getValue() === 2 && (int)$sh->getCell($kK . $satA)->getValue() === 4 && $sh->getCell($kB . $satA)->getDataType() === 'n');
$bs2 = xlsx_satir_bul($sh, 'Tarih');
t('3d) Günlük Döküm: 5 veri satırı + Not "Fiyat yok"', $bs2 > $bs && (in_array('Fiyat yok: Büyük', $duz, true) || in_array('Fiyat yok: Küçük', $duz, true)));
$xN = sayfa($ALT, ['ay' => '2026-11', 'xlsx' => '1'], '', 'xlN');
t('3e) reports.export yoksa 403', trim($xN[1]) === 'forbidden');
@unlink($xN[3]);

echo "\n=== 4. Kaynak ===\n";
$p = (string)file_get_contents($ROOT . '/servis_hesabi.php');
t('4a) sayfada yazma SQL\'i yok, tek SELECT çavuş listesi', !preg_match('/\b(INSERT|UPDATE|DELETE)\b/', $p) && preg_match_all('/\bSELECT\b/', $p) === 1);
t('4b) XLSX kolu render_header\'dan ÖNCE + export_audit', strpos($p, "xlsx_indir(") < strpos($p, "render_header('Servis Hesabı')") && str_contains($p, "export_audit('pdks', 'servis_hesabi'"));

@unlink($dbDosya);
echo "\nSONUÇ: $pass geçti, $fail hata\n";
exit($fail ? 1 : 0);
