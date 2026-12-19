<?php
declare(strict_types=1);
// =========================================================
// scripts/pdks_toplu_dokum_aralik_smoke.php — v618 Çavuş Toplu Döküm: gün aralığı (bas/bit) süzgeci.
//
// Kural: sayfa yine AYLIK açılır (ayın tamamı); Başlangıç/Bitiş günleri değiştirilebilir (aylar arası
// olabilir, ters girilirse yer değişir, en çok 366 gün). TEK kural pdks_rapor_toplu_dokum_aralik();
// rapor fonksiyonu pdks_rapor_cavus_toplu_dokum(..., $bas, $bit). Ekran, yazdırma, XLSX ve kart dökümü
// dönüş bağlantısı aynı aralığı taşır. Gerçek fonksiyonlar + gerçek sayfalar ALT SÜREÇTE (SQLite).
//   php scripts/pdks_toplu_dokum_aralik_smoke.php
// =========================================================
if (PHP_SAPI !== 'cli') exit(1);
error_reporting(E_ALL);
$ROOT = dirname(__DIR__);
require_once $ROOT . '/vendor/autoload.php';

$pass = 0; $fail = 0;
function oksv(string $name, bool $value, string $detay = ''): void {
    global $pass, $fail;
    if ($value) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detay !== '' ? " :: $detay" : '') . "\n"; }
}

$dbDosya = sys_get_temp_dir() . '/td_aralik_' . getmypid() . '.sqlite';
@unlink($dbDosya);
$db = new PDO('sqlite:' . $dbDosya);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
function db(): PDO { global $db; return $db; }
function active_depot(): ?string { return 'Depo A'; }
function is_admin(): bool { return true; }
function can(string $p): bool { return true; }
function audit_log_event(string $a, string $m, ?int $rid = null, ?array $o = null, ?array $n = null, ?int $u = null): void {}

require_once $ROOT . '/config/pdks_gunluk.php';
require_once $ROOT . '/config/pdks_hakedis.php';
require_once $ROOT . '/config/pdks_faz8b.php';
require_once $ROOT . '/config/pdks_faz8b_cavus_b.php';
require_once $ROOT . '/config/pdks_cari.php';
require_once $ROOT . '/config/pdks_rapor.php';

// MySQL DDL → SQLite çevirici (pdks_servis_smoke.php ile aynı kasıtlı kopya)
function pdks_ddl_sqlite(string $mysql): array {
    if (!preg_match('/CREATE TABLE IF NOT EXISTS\s+`([^`]+)`\s*\((.*)\)\s*ENGINE=/si', $mysql, $m)) throw new RuntimeException('DDL');
    $tablo = $m[1]; $govde = $m[2]; $parcalar = []; $buf = ''; $d = 0;
    for ($i = 0, $n = strlen($govde); $i < $n; $i++) {
        $c = $govde[$i];
        if ($c === '(') $d++;
        if ($c === ')') $d--;
        if ($c === ',' && $d === 0) { $parcalar[] = trim($buf); $buf = ''; continue; }
        $buf .= $c;
    }
    if (trim($buf) !== '') $parcalar[] = trim($buf);
    $kolonlar = []; $ind = [];
    $liste = fn(string $h) => preg_replace('/\s+/', ' ', trim(preg_replace('/`\s*\(\s*\d+\s*\)/', '`', $h)));
    foreach ($parcalar as $p) {
        $p = preg_replace('/\s+/', ' ', $p);
        if (preg_match('/^UNIQUE KEY `([^`]+)` \((.+)\)$/i', $p, $mm)) { $ind[] = "CREATE UNIQUE INDEX `{$mm[1]}` ON `{$tablo}` (" . $liste($mm[2]) . ")"; continue; }
        if (preg_match('/^(?:INDEX|KEY) `([^`]+)` \((.+)\)$/i', $p, $mm)) { $ind[] = "CREATE INDEX `{$mm[1]}` ON `{$tablo}` (" . $liste($mm[2]) . ")"; continue; }
        if (preg_match('/^CONSTRAINT `([^`]+)` FOREIGN KEY/i', $p)) continue;
        $p = preg_replace('/\b(?:INT|BIGINT) AUTO_INCREMENT PRIMARY KEY\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $p);
        $p = preg_replace('/\s*ON UPDATE CURRENT_TIMESTAMP\b/i', '', $p);
        $kolonlar[] = $p;
    }
    return ["CREATE TABLE `{$tablo}` (\n  " . implode(",\n  ", $kolonlar) . "\n)", $ind];
}
function ddlKur(PDO $db, array $tablolar): void {
    foreach ($tablolar as $sql) { [$c, $ix] = pdks_ddl_sqlite($sql); $db->exec($c); foreach ($ix as $x) $db->exec($x); }
}

$db->exec("CREATE TABLE worker_types (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT, is_active INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 1)");
$db->exec("INSERT INTO worker_types (code,name) VALUES ('KADIN','Kadın'), ('ERKEK','Erkek')");
$kadin = (int)$db->query("SELECT id FROM worker_types WHERE code='KADIN'")->fetchColumn();
$db->exec("CREATE TABLE foremen (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT, normal_work_minutes INTEGER NOT NULL DEFAULT 540, is_active INTEGER DEFAULT 1)");
$db->exec("CREATE TABLE worker_cards (id INTEGER PRIMARY KEY AUTOINCREMENT, card_no TEXT, uid_decimal TEXT, canonical_uid TEXT, worker_type_id INTEGER NULL, status TEXT DEFAULT 'available')");
$db->exec("CREATE TABLE daily_work_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, foreman_id INTEGER, foreman_name_snapshot TEXT, foreman_code_snapshot TEXT, normal_work_minutes_snapshot INTEGER NOT NULL DEFAULT 540, work_date TEXT, depo TEXT, status TEXT, notes TEXT)");
$db->exec("CREATE TABLE daily_worker_card_events (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, worker_card_id INTEGER, event_type TEXT, source TEXT)");
$db->exec("CREATE TABLE daily_worker_work_periods (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, worker_card_id INTEGER, worker_type_id_snapshot INTEGER, worker_type_name_snapshot TEXT, entry_time TEXT, exit_time TEXT, declared_attendance_class TEXT DEFAULT 'tam', approved_attendance_class TEXT, approved_by_user_id INTEGER, approved_at TEXT, overtime_approved INTEGER, overtime_approved_by_user_id INTEGER, overtime_approved_at TEXT, overtime_approved_hours INTEGER, exit_event_id INTEGER, status TEXT DEFAULT 'closed', source TEXT, is_voided INTEGER NOT NULL DEFAULT 0, voided_at TEXT, voided_by_user_id INTEGER, void_reason TEXT)");
$db->exec("CREATE TABLE foreman_worker_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, is_active INTEGER DEFAULT 1, foreman_id INTEGER, worker_type_id INTEGER, daily_rate TEXT, half_day_rate TEXT, overtime_mode TEXT, overtime_rate TEXT, currency TEXT, valid_from TEXT, valid_to TEXT, created_by_user_id INTEGER)");
$db->exec("CREATE TABLE foreman_daily_entitlements (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, foreman_id INTEGER, foreman_name_snapshot TEXT, foreman_code_snapshot TEXT, work_date TEXT, depo TEXT, status TEXT, currency TEXT, total_amount TEXT, needs_recalculation INTEGER DEFAULT 0, calculated_at TEXT, calculated_by_user_id INTEGER, finalized_at TEXT, finalized_by_user_id INTEGER, missing_exit_ack INTEGER, notes TEXT, updated_at TEXT)");
$db->exec("CREATE TABLE foreman_daily_entitlement_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, entitlement_id INTEGER, work_period_id INTEGER, worker_type_id INTEGER, worker_type_code_snapshot TEXT, worker_type_name_snapshot TEXT, attendance_class_snapshot TEXT, worker_count INTEGER, unit_rate TEXT, overtime_hours INTEGER, overtime_mode_snapshot TEXT, overtime_unit_rate TEXT, overtime_total TEXT, line_total TEXT)");
$db->exec("CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, module TEXT, record_id INTEGER, old_values TEXT, new_values TEXT, ip TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("CREATE TABLE foreman_payments (id INTEGER PRIMARY KEY AUTOINCREMENT, foreman_id INTEGER, currency TEXT, amount TEXT, payment_date TEXT, status TEXT DEFAULT 'valid')");
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, display_name TEXT, is_active INTEGER DEFAULT 1)");
$db->exec("INSERT INTO users (id, username, display_name) VALUES (1, 'test', 'Test')");
$db->exec("INSERT INTO foremen (id,code,name) VALUES (1,'C1','Çavuş 1'), (2,'C2','Çavuş 2'), (3,'C3','Çavuş 3')");
ddlKur($db, pdks_faz8b_cavus_ucret_tablolar());

function mesai(int $sid, int $fid, string $day, int $kisi = 1): void {
    global $db, $kadin;
    $db->prepare("INSERT INTO daily_work_sessions (id,foreman_id,foreman_name_snapshot,foreman_code_snapshot,work_date,depo,status) VALUES (?,?,?,?,?,?,'closed')")
       ->execute([$sid, $fid, 'Çavuş ' . $fid, 'C' . $fid, $day, 'Depo A']);
    for ($k = 0; $k < $kisi; $k++) {
        $kart = $sid * 100 + $k;
        $db->prepare("INSERT INTO worker_cards (id,card_no) VALUES (?,?)")->execute([$kart, 'K' . $kart]);
        $db->prepare("INSERT INTO daily_worker_work_periods (session_id,worker_card_id,worker_type_id_snapshot,worker_type_name_snapshot,entry_time,exit_time,declared_attendance_class,status) VALUES (?,?,?,?,?,?,'tam','closed')")
           ->execute([$sid, $kart, $kadin, 'Kadın', "$day 08:00:00", "$day 17:00:00"]);
    }
}
// Kasım 2026: 03 (1 kişi), 10 (2), 20 (3), 28 (4) · Ekim 2026: 30 (5) · Aralık 2026: 01 (6)
mesai(1, 1, '2026-11-03', 1); mesai(2, 2, '2026-11-10', 2); mesai(3, 1, '2026-11-20', 3);
mesai(4, 2, '2026-11-28', 4); mesai(5, 1, '2026-10-30', 5); mesai(6, 1, '2026-12-01', 6);

echo "=== 1. Aralık kuralı (pdks_rapor_toplu_dokum_aralik) ===\n";
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-11']);
oksv('1a) yalnız ay → ayın tamamı', $a['bas'] === '2026-11-01' && $a['bit'] === '2026-11-30' && $a['tam_ay'] && $a['etiket'] === '11/2026', json_encode($a));
$a = pdks_rapor_toplu_dokum_aralik([]);
oksv('1b) hiçbir şey → bu ayın tamamı', $a['ay'] === date('Y-m') && $a['bas'] === date('Y-m-01') && $a['bit'] === date('Y-m-t') && $a['tam_ay']);
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-11', 'bas' => '2026-11-10', 'bit' => '2026-11-20']);
oksv('1c) gün aralığı', $a['bas'] === '2026-11-10' && $a['bit'] === '2026-11-20' && !$a['tam_ay'] && $a['etiket'] === '10.11.2026 – 20.11.2026', json_encode($a, JSON_UNESCAPED_UNICODE));
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-11', 'bas' => '2026-11-20', 'bit' => '2026-11-10']);
oksv('1d) ters aralık yer değiştirir', $a['bas'] === '2026-11-10' && $a['bit'] === '2026-11-20');
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-10', 'bas' => '2026-10-30', 'bit' => '2026-11-10']);
oksv('1e) aylar arası aralık', $a['bas'] === '2026-10-30' && $a['bit'] === '2026-11-10' && $a['ay'] === '2026-10' && !$a['tam_ay']);
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-12', 'bas' => '2026-11-10', 'bit' => '2026-11-20']);
oksv('1f) ay değişmiş, eski günler o ayda değil → yeni ayın tamamı', $a['bas'] === '2026-12-01' && $a['bit'] === '2026-12-31' && $a['tam_ay']);
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-11', 'bas' => '2026-11-31', 'bit' => 'x']);
oksv('1g) geçersiz günler → ayın tamamı', $a['bas'] === '2026-11-01' && $a['bit'] === '2026-11-30');
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-11', 'bas' => '2026-11-15']);
oksv('1h) yalnız bas → bit ay sonu', $a['bas'] === '2026-11-15' && $a['bit'] === '2026-11-30');
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2026-11', 'bas' => '2026-11-15', 'bit' => '2026-11-15']);
oksv('1i) tek gün etiketi', $a['etiket'] === '15.11.2026');
$a = pdks_rapor_toplu_dokum_aralik(['ay' => '2024-01', 'bas' => '2024-01-01', 'bit' => '2026-11-30']);
oksv('1j) en çok 366 gün', $a['bit'] === '2024-12-31', $a['bit']);
$a = pdks_rapor_toplu_dokum_aralik(['ay' => "2026-11'; DROP", 'bas' => '<x>']);
oksv('1k) kötü girdi güvenli', $a['ay'] === date('Y-m') && pdks_rapor_gecerli_gun($a['bas']));

echo "\n=== 2. Rapor fonksiyonu ===\n";
$ids = fn(array $s) => array_map('intval', array_column($s, 'session_id'));
$s = pdks_rapor_cavus_toplu_dokum('2026-11', null, null, false, $db);
oksv('2a) aralıksız = ayın tamamı (4 oturum)', $ids($s) === [4, 3, 2, 1], json_encode($ids($s)));
$s = pdks_rapor_cavus_toplu_dokum('2026-11', null, null, false, $db, '2026-11-10', '2026-11-20');
oksv('2b) 10–20 Kasım → 2 oturum', $ids($s) === [3, 2], json_encode($ids($s)));
oksv('2c) toplam işçi aralıkta 5', array_sum(array_column($s, 'toplam_isci')) === 5);
$s = pdks_rapor_cavus_toplu_dokum('2026-10', null, null, false, $db, '2026-10-30', '2026-11-03');
oksv('2d) aylar arası 30 Eki–3 Kas → 2 oturum', $ids($s) === [1, 5], json_encode($ids($s)));
$s = pdks_rapor_cavus_toplu_dokum('2026-11', null, 1, false, $db, '2026-11-01', '2026-11-30');
oksv('2e) çavuş süzgeci aralıkla birlikte', $ids($s) === [3, 1], json_encode($ids($s)));
$s = pdks_rapor_cavus_toplu_dokum('2026-11', null, null, false, $db, '2026-11-30', '2026-11-25');
oksv('2f) ters aralık fonksiyonda da çalışır', $ids($s) === [4]);
$s = pdks_rapor_cavus_toplu_dokum('2026-11', null, null, false, $db, '2026-11-10', null);
oksv('2g) tek uç verilirse ayın tamamı', count($s) === 4);

$ALT = <<<'PHPKOD'
<?php
declare(strict_types=1);
$db = new PDO('sqlite:' . getenv('TD_DB'));
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$_izinler = array_filter(explode(',', (string)getenv('TD_IZIN')));
function db(): PDO { global $db; return $db; }
function current_user(): ?array { return ['id' => 1, 'username' => 'test']; }
function can(string $p): bool { global $_izinler; return in_array($p, $_izinler, true); }
function require_perm(string $p): void { if (!can($p)) forbidden(); }
function is_admin(): bool { return false; }
function active_depot(): ?string { return 'Depo A'; }
function audit_log_event(...$a): void {}
function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function set_flash($a, $b): void {}
function render_flash(): void {}
function forbidden($m = ''): void { http_response_code(403); exit('forbidden'); }
function base_url(): string { return '/'; }
function require_login(): array { return current_user(); }
function enforce_active_depot(): void {}
function render_header($t, $p = false): void { echo "HEADER\n"; }
function render_footer($p = false): void { echo "FOOTER\n"; }
require_once __ROOT__ . '/config/pdks_gunluk.php';
require_once __ROOT__ . '/config/pdks_hakedis.php';
require_once __ROOT__ . '/config/pdks_cari.php';
require_once __ROOT__ . '/config/pdks_rapor.php';
require_once __ROOT__ . '/config/pdks_faz8b.php';
$_GET = json_decode((string)getenv('TD_GET'), true) ?: [];
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/x.php';
$pageSrc = file_get_contents(__ROOT__ . '/' . getenv('TD_SAYFA'));
$pageSrc = preg_replace('/^\s*require_once __DIR__ \. \'\/(config\/db|config\/pdks_gunluk|config\/pdks_hakedis|config\/pdks_cari|config\/pdks_rapor|config\/auth)\.php\';.*$/m', '', $pageSrc);
$pageSrc = preg_replace('/^\s*\$auth_user = require_login\(\);\s*$/m', '$auth_user = current_user();', $pageSrc);
foreach (['xlsx_export', 'puantaj_cizelgesi', 'pdks_faz8b_cavus_b', 'pdks_faz8e', 'print_helpers'] as $_m) $pageSrc = str_replace("__DIR__ . '/config/$_m.php'", var_export(__ROOT__ . "/config/$_m.php", true), $pageSrc);
$pageSrc = preg_replace('/^<\?php\s*$/m', '', $pageSrc, 1);
$pageSrc = preg_replace('/^declare\(strict_types=1\);\s*$/m', '', $pageSrc);
eval($pageSrc);
PHPKOD;
$ALT = str_replace('__ROOT__', var_export($ROOT, true), $ALT);
function sayfa(string $kod, string $sayfa, array $get, string $izin, string $et): array {
    global $dbDosya;
    $tmp = sys_get_temp_dir() . '/td_ar_' . $et . '_' . getmypid();
    file_put_contents("$tmp.php", $kod);
    exec('TD_DB=' . escapeshellarg($dbDosya) . ' TD_SAYFA=' . escapeshellarg($sayfa) . ' TD_GET=' . escapeshellarg(json_encode($get))
        . ' TD_IZIN=' . escapeshellarg($izin) . ' php ' . escapeshellarg("$tmp.php") . ' > ' . escapeshellarg("$tmp.out") . ' 2> ' . escapeshellarg("$tmp.err"), $_, $rc);
    $o = [$rc, (string)file_get_contents("$tmp.out"), (string)file_get_contents("$tmp.err"), "$tmp.out"];
    @unlink("$tmp.php"); @unlink("$tmp.err");
    return $o;
}
$izinF = 'attendance.management_reports,attendance.foreman_accounts,reports.export';
$izinN = 'attendance.management_reports,reports.export';
$temiz = fn(string $s) => trim(preg_replace('/\s+/', ' ', strip_tags($s)));
$izinF = 'attendance.management_reports,attendance.foreman_accounts,reports.export';

echo "\n=== 3. Ekran ===\n";
$o = sayfa($ALT, 'cavus_toplu_dokum.php', ['ay' => '2026-11'], $izinF, 'ekranAy');
oksv('3a) aylık açılış: hata yok', $o[0] === 0 && !preg_match('/Fatal|Warning|Notice|Deprecated/', $o[2] . $o[1]), $o[2] . substr($o[1], 0, 300));
oksv('3b) Başlangıç/Bitiş kutuları ayın sınırlarıyla dolu', str_contains($o[1], 'name="bas" value="2026-11-01"') && str_contains($o[1], 'name="bit" value="2026-11-30"'));
oksv('3c) 4 satır, "11/2026 Özeti", Tüm ay bağlantısı yok', substr_count($o[1], 'data-href="cavus_toplu_dokum_detay.php') === 4 && str_contains($o[1], '11/2026 Özeti') && !str_contains($o[1], 'Tüm ay'));
oksv('3d) ayın tamamında Yazdır/XLSX bağlantısında gün yok', !preg_match('/_yazdir\.php\?[^"]*bas=/', $o[1]) && !preg_match('/xlsx=1[^"]*bas=|bas=[^"]*xlsx=1/', $o[1]));
$o = sayfa($ALT, 'cavus_toplu_dokum.php', ['ay' => '2026-11', 'bas' => '2026-11-10', 'bit' => '2026-11-20'], $izinF, 'ekranAr');
if (getenv('TD_DUMP')) {   // tarayıcı ölçümü için (Playwright)
    $css = '<meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="file://' . $ROOT . '/assets/style.css"><link rel="stylesheet" href="file://' . $ROOT . '/assets/pdks.css"><body class="">';
    file_put_contents((string)getenv('TD_DUMP'), $css . str_replace(["HEADER\n", "FOOTER\n"], '', $o[1]));
}
oksv('3e) aralık: hata yok', $o[0] === 0 && !preg_match('/Fatal|Warning|Notice|Deprecated/', $o[2] . $o[1]), $o[2] . substr($o[1], 0, 300));
oksv('3f) yalnız 20.11 ve 10.11 satırları', substr_count($o[1], 'data-href="cavus_toplu_dokum_detay.php') === 2 && str_contains($o[1], '20.11.2026') && str_contains($o[1], '10.11.2026') && !str_contains($o[1], '28.11.2026') && !str_contains($o[1], '03.11.2026'));
oksv('3g) özet başlığı aralık', str_contains($o[1], '10.11.2026 – 20.11.2026 Özeti'));
oksv('3h) Yazdır bağlantısı aralığı taşır', (bool)preg_match('~cavus_toplu_dokum_yazdir\.php\?ay=2026-11&amp;bas=2026-11-10&amp;bit=2026-11-20~', $o[1]));
oksv('3i) XLSX bağlantısı aralığı taşır', (bool)preg_match('~cavus_toplu_dokum\.php\?ay=2026-11&amp;bas=2026-11-10&amp;bit=2026-11-20&amp;xlsx=1~', $o[1]));
oksv('3j) satır detayı aralığı taşır', (bool)preg_match('~cavus_toplu_dokum_detay\.php\?session_id=\d+&amp;ay=2026-11&amp;bas=2026-11-10&amp;bit=2026-11-20~', $o[1]));
oksv('3k) "Tüm ay" bağlantısı var (gün yok)', (bool)preg_match('~href="cavus_toplu_dokum\.php\?ay=2026-11"[^>]*>↺ Tüm ay~', $o[1]));
oksv('3l) ay değişince günleri dolduran betik', str_contains($o[1], 'data-ctd-ay') && str_contains($o[1], "bas.value = m[1] + '-' + m[2] + '-01'"));
$o = sayfa($ALT, 'cavus_toplu_dokum.php', ['ay' => '2026-11', 'bas' => '2026-11-11', 'bit' => '2026-11-12'], $izinF, 'ekranBos');
oksv('3m) boş aralık mesajı', str_contains($o[1], 'Seçilen tarih aralığı için kayıt bulunamadı.'));

echo "\n=== 4. Yazdırma ===\n";
$o = sayfa($ALT, 'cavus_toplu_dokum_yazdir.php', ['ay' => '2026-10', 'bas' => '2026-10-30', 'bit' => '2026-11-03'], $izinF, 'yaz');
oksv('4a) hata yok', $o[0] === 0 && !preg_match('/Fatal|Warning|Notice|Deprecated/', $o[2] . $o[1]), $o[2] . substr($o[1], 0, 300));
oksv('4b) başlıkta aralık + "Aralık Özeti"', str_contains($o[1], '30.10.2026 – 03.11.2026') && str_contains($o[1], 'Aralık Özeti'));
oksv('4c) yalnız aralıktaki günler', str_contains($o[1], '30.10.2026') && str_contains($o[1], '03.11.2026') && !str_contains($o[1], '10.11.2026'));
oksv('4d) Döküme Dön aralığı taşır', str_contains($o[1], 'cavus_toplu_dokum.php?ay=2026-10&amp;bas=2026-10-30&amp;bit=2026-11-03'));

echo "\n=== 5. XLSX ===\n";
require_once $ROOT . '/scripts/_xlsx_altsurec.php';
$o = sayfa($ALT, 'cavus_toplu_dokum.php', ['ay' => '2026-11', 'bas' => '2026-11-10', 'bit' => '2026-11-20', 'xlsx' => '1'], $izinF, 'xl');
oksv('5a) geçerli zip', $o[0] === 0 && str_starts_with($o[1], "PK\x03\x04") && !str_contains($o[2], 'Fatal'), $o[2] . substr($o[1], 0, 200));
$k = \PhpOffice\PhpSpreadsheet\IOFactory::load($o[3]); @unlink($o[3]); $sh = $k->getActiveSheet();
$bs = xlsx_satir_bul($sh, 'Tarih');
$tarihler = [];
for ($i = $bs + 1; $i < $bs + 10; $i++) { $v = $sh->getCell('A' . $i)->getFormattedValue(); if ($v !== '' && $v !== 'TOPLAM') $tarihler[] = $v; }
oksv('5b) yalnız 2 veri satırı', count($tarihler) === 2, json_encode($tarihler));
$baslikMetin = '';
foreach ($sh->getRowIterator(1, $bs) as $row) foreach ($row->getCellIterator() as $c) $baslikMetin .= ' ' . $c->getFormattedValue();
oksv('5c) başlıkta aralık', str_contains($baslikMetin, '10.11.2026 – 20.11.2026'), $baslikMetin);

echo "\n=== 6. Kart dökümü dönüşü ===\n";
$o = sayfa($ALT, 'cavus_toplu_dokum_detay.php', ['session_id' => 2, 'ay' => '2026-11', 'bas' => '2026-11-10', 'bit' => '2026-11-20'], $izinF, 'det');
oksv('6a) detay: hata yok + geri bağlantısı aralığı taşır', $o[0] === 0 && !str_contains($o[2], 'Fatal') && str_contains($o[1], 'cavus_toplu_dokum.php?ay=2026-11&amp;bas=2026-11-10&amp;bit=2026-11-20'), $o[2] . substr($o[1], 0, 300));
oksv('6b) detay yazdır bağlantısı aralığı taşır', str_contains($o[1], 'cavus_toplu_dokum_detay_yazdir.php?session_id=2&amp;ay=2026-11&amp;bas=2026-11-10&amp;bit=2026-11-20'));
$o = sayfa($ALT, 'cavus_toplu_dokum_detay_yazdir.php', ['session_id' => 2, 'ay' => '2026-11', 'bas' => '2026-11-10', 'bit' => '2026-11-20'], $izinF, 'detyaz');
oksv('6c) detay yazdırma geri bağlantısı aralığı taşır', $o[0] === 0 && str_contains($o[1], 'bas=2026-11-10&amp;bit=2026-11-20'), $o[2] . substr($o[1], 0, 300));
$o = sayfa($ALT, 'cavus_toplu_dokum_detay.php', ['session_id' => 2, 'ay' => '2026-11', 'bas' => '<script>', 'bit' => '2026-11-99'], $izinF, 'detKotu');
oksv('6d) geçersiz bas/bit taşınmaz', !str_contains($o[1], 'bas=') && !str_contains($o[1], 'bit='));

@unlink($dbDosya);
echo "\n$pass geçti, $fail kaldı\n";
exit($fail === 0 ? 0 : 1);
