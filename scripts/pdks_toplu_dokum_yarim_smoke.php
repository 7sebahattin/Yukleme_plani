<?php
declare(strict_types=1);
// =========================================================
// scripts/pdks_toplu_dokum_yarim_smoke.php — v661 Çavuş Toplu Döküm: YARIM GÜN sütunu + İlk Giriş / Son Çıkış /
// Eksik Çıkış ve XLSX «Çavuş Kodu» sütunlarının kaldırılması (sahip kararı).
//
// GERÇEK rapor fonksiyonu (dosya tabanlı SQLite) + gerçek sayfalar ALT SÜREÇTE: ekran, yazdırma, XLSX,
// kart dökümü detayı (+yazdırma). Kural: Yarım sayısı = TEK sınıflandırıcının etkin_sinif 'yarim' dediği
// çıkışlı, yevmiyesiz, sistem tipi dönemler — Mesai Özeti «Yarım» ile AYNI. Toplam İşçi yarımları İÇERİR.
//   php scripts/pdks_toplu_dokum_yarim_smoke.php
// =========================================================
if (PHP_SAPI !== 'cli') exit(1);
error_reporting(E_ALL);
$ROOT = dirname(__DIR__);
require_once $ROOT . '/vendor/autoload.php';

$pass = 0; $fail = 0;
function okc(string $name, bool $value, string $detay = ''): void {
    global $pass, $fail;
    if ($value) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detay !== '' ? " :: $detay" : '') . "\n"; }
}

$dbDosya = sys_get_temp_dir() . '/td_yarim_' . getmypid() . '.sqlite';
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
require_once $ROOT . '/config/pdks_faz8j.php';
require_once $ROOT . '/config/pdks_cari.php';
require_once $ROOT . '/config/pdks_rapor.php';

// MySQL DDL → SQLite çevirici (pdks_toplu_dokum_servis_smoke.php ile aynı kasıtlı kopya)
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
$db->prepare("INSERT INTO worker_types (code,name) VALUES ('KADIN','Kadın'), ('ERKEK','Erkek'), (?, ?)")->execute([PDKS_GUNLUK_RAMPACI_KOD, PDKS_GUNLUK_RAMPACI_AD]);
$tip = [];
foreach ($db->query("SELECT id, code FROM worker_types")->fetchAll() as $t) $tip[$t['code']] = (int)$t['id'];
$db->exec("CREATE TABLE foremen (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, name TEXT, normal_work_minutes INTEGER NOT NULL DEFAULT 540, is_active INTEGER DEFAULT 1)");
$db->exec("CREATE TABLE worker_cards (id INTEGER PRIMARY KEY AUTOINCREMENT, card_no TEXT, uid_decimal TEXT, canonical_uid TEXT, worker_type_id INTEGER NULL, status TEXT DEFAULT 'available')");
$db->exec("CREATE TABLE daily_work_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, foreman_id INTEGER, foreman_name_snapshot TEXT, foreman_code_snapshot TEXT, normal_work_minutes_snapshot INTEGER NOT NULL DEFAULT 540, work_date TEXT, depo TEXT, status TEXT, notes TEXT)");
$db->exec("CREATE TABLE daily_worker_card_events (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, worker_card_id INTEGER, event_type TEXT, source TEXT)");
$db->exec("CREATE TABLE daily_worker_work_periods (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, worker_card_id INTEGER, worker_type_id_snapshot INTEGER, worker_type_name_snapshot TEXT, entry_time TEXT, exit_time TEXT, declared_attendance_class TEXT DEFAULT 'tam', approved_attendance_class TEXT, approved_by_user_id INTEGER, approved_at TEXT, overtime_approved INTEGER, overtime_approved_by_user_id INTEGER, overtime_approved_at TEXT, overtime_approved_hours INTEGER, exit_event_id INTEGER, status TEXT DEFAULT 'closed', source TEXT, is_voided INTEGER NOT NULL DEFAULT 0, voided_at TEXT, voided_by_user_id INTEGER, void_reason TEXT)");
$db->exec("CREATE TABLE foreman_worker_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, is_active INTEGER DEFAULT 1, foreman_id INTEGER, worker_type_id INTEGER, daily_rate TEXT, half_day_rate TEXT, overtime_mode TEXT, overtime_rate TEXT, currency TEXT, valid_from TEXT, valid_to TEXT, created_by_user_id INTEGER)");
$db->exec("CREATE TABLE foreman_daily_entitlements (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, foreman_id INTEGER, foreman_name_snapshot TEXT, foreman_code_snapshot TEXT, work_date TEXT, depo TEXT, status TEXT, currency TEXT, total_amount TEXT, needs_recalculation INTEGER DEFAULT 0, calculated_at TEXT, calculated_by_user_id INTEGER, finalized_at TEXT, finalized_by_user_id INTEGER, missing_exit_ack INTEGER, notes TEXT, updated_at TEXT)");
$db->exec("CREATE TABLE foreman_daily_entitlement_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, entitlement_id INTEGER, work_period_id INTEGER, worker_type_id INTEGER, worker_type_code_snapshot TEXT, worker_type_name_snapshot TEXT, attendance_class_snapshot TEXT, worker_count INTEGER, unit_rate TEXT, overtime_hours INTEGER, overtime_mode_snapshot TEXT, overtime_unit_rate TEXT, overtime_total TEXT, line_total TEXT)");
$db->exec("CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, module TEXT, record_id INTEGER, old_values TEXT, new_values TEXT, ip TEXT, user_agent TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, display_name TEXT, is_active INTEGER DEFAULT 1)");
$db->exec("INSERT INTO users (id, username, display_name) VALUES (1, 'test', 'Test')");
$db->exec("INSERT INTO foremen (id,code,name) VALUES (1,'C1','Çavuş 1'), (2,'C2','Çavuş 2')");
ddlKur($db, pdks_faz8b_cavus_ucret_tablolar());
ddlKur($db, pdks_cari_tablolar());
pdks_yevmiye_kolon_migrate($db);

$day = date('Y-m-d', strtotime('-3 days')); $ay = substr($day, 0, 7);
function oturum(int $sid, int $fid, string $gun): void {
    global $db;
    $db->prepare("INSERT INTO daily_work_sessions (id,foreman_id,foreman_name_snapshot,foreman_code_snapshot,work_date,depo,status) VALUES (?,?,?,?,?,?,'closed')")
       ->execute([$sid, $fid, 'Çavuş ' . $fid, 'C' . $fid, $gun, 'Depo A']);
}
function donem(int $sid, string $kod, string $ad, string $gun, string $giris = '08:00', ?string $cikis = '17:00', ?string $onay = null): int {
    global $db, $tip;
    static $kart = 0; $kart++;
    $db->prepare("INSERT INTO worker_cards (id,card_no) VALUES (?,?)")->execute([$kart, 'K' . $kart]);
    $db->prepare("INSERT INTO daily_worker_work_periods (session_id,worker_card_id,worker_type_id_snapshot,worker_type_name_snapshot,entry_time,exit_time,declared_attendance_class,approved_attendance_class,status) VALUES (?,?,?,?,?,?,'auto',?,?)")
       ->execute([$sid, $kart, $tip[$kod], $ad, "$gun $giris:00", $cikis === null ? null : "$gun $cikis:00", $onay, $cikis === null ? 'open' : 'closed']);
    return (int)$db->lastInsertId();
}
// S1 (Çavuş 1): 2 Kadın Tam · Kadın Yarım 08–13 · Kadın Yarım 08–10 (<3 sa, ücret 0 ama Yarım) · Erkek Yarım 08–13
//   · Erkek onaylı Yarım ama 08–17 (süre Tam eşiğinde → otomatik Tam, SAYILMAZ) · Kadın onaylı Yarım çıkışsız (SAYILMAZ)
//   · iptal Kadın Yarım (SAYILMAZ) → Yarım 3 (Kadın 2 · Erkek 1), Toplam İşçi 7
oturum(1, 1, $day);
donem(1, 'KADIN', 'Kadın', $day); donem(1, 'KADIN', 'Kadın', $day);
donem(1, 'KADIN', 'Kadın', $day, '08:00', '13:00', 'yarim');
donem(1, 'KADIN', 'Kadın', $day, '08:00', '10:00', 'yarim');
donem(1, 'ERKEK', 'Erkek', $day, '08:00', '13:00', 'yarim');
donem(1, 'ERKEK', 'Erkek', $day, '08:00', '17:00', 'yarim');
donem(1, 'KADIN', 'Kadın', $day, '08:00', null, 'yarim');
$kIptal = donem(1, 'KADIN', 'Kadın', $day, '08:00', '13:00', 'yarim');
$db->prepare("UPDATE daily_worker_work_periods SET is_voided = 1, void_reason = 'test' WHERE id = ?")->execute([$kIptal]);
// S2 (Çavuş 2): 1 Kadın Tam — yarımsız
oturum(2, 2, $day); donem(2, 'KADIN', 'Kadın', $day);
// Yarımsız ay
oturum(90, 2, '2020-05-05'); donem(90, 'KADIN', 'Kadın', '2020-05-05');

// ── Alt süreç: gerçek sayfalar ──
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
foreach (['xlsx_export', 'puantaj_cizelgesi', 'pdks_faz8j', 'pdks_faz8b_cavus_b', 'pdks_faz8e', 'print_helpers'] as $_m) $pageSrc = str_replace("__DIR__ . '/config/$_m.php'", var_export(__ROOT__ . "/config/$_m.php", true), $pageSrc);
$pageSrc = preg_replace('/^<\?php\s*$/m', '', $pageSrc, 1);
$pageSrc = preg_replace('/^declare\(strict_types=1\);\s*$/m', '', $pageSrc);
eval($pageSrc);
PHPKOD;
$ALT = str_replace('__ROOT__', var_export($ROOT, true), $ALT);
function sayfa(string $kod, string $sayfa, array $get, string $izin, string $et): array {
    global $dbDosya;
    $tmp = sys_get_temp_dir() . '/td_yr_' . $et . '_' . getmypid();
    file_put_contents("$tmp.php", $kod);
    exec('TD_DB=' . escapeshellarg($dbDosya) . ' TD_SAYFA=' . escapeshellarg($sayfa) . ' TD_GET=' . escapeshellarg(json_encode($get))
        . ' TD_IZIN=' . escapeshellarg($izin) . ' php ' . escapeshellarg("$tmp.php") . ' > ' . escapeshellarg("$tmp.out") . ' 2> ' . escapeshellarg("$tmp.err"), $_, $rc);
    $o = [$rc, (string)file_get_contents("$tmp.out"), (string)file_get_contents("$tmp.err"), "$tmp.out"];
    @unlink("$tmp.php"); @unlink("$tmp.err");
    return $o;
}
$hataYok = fn(array $o) => $o[0] === 0 && !preg_match('/Fatal|Warning|Notice|Deprecated/', $o[2] . $o[1]);
$izinF = 'attendance.management_reports,attendance.foreman_accounts,reports.export';
$izinN = 'attendance.management_reports,reports.export';
$temiz = fn(string $s) => trim(preg_replace('/\s+/', ' ', strip_tags($s)));

echo "=== 1. Rapor fonksiyonu ===\n";
$sat = pdks_rapor_cavus_toplu_dokum($ay, null, null, true, $db);
$by = []; foreach ($sat as $x) $by[$x['session_id']] = $x;
okc('1a) S1 yarım = 3 (Kadın 2 + Erkek 1)', ($by[1]['yarim'] ?? null) === 3, json_encode([$by[1]['yarim'] ?? null, $by[1]['yarim_tipler'] ?? null]));
okc('1b) S1 tip kırılımı kadin 2 · erkek 1', ($by[1]['yarim_tipler'] ?? null) === ['kadin' => 2, 'erkek' => 1], json_encode($by[1]['yarim_tipler'] ?? null));
okc('1c) Toplam İşçi DEĞİŞMEZ (7, yarımları içerir; iptal hariç)', $by[1]['toplam_isci'] === 7);
okc('1d) S2 yarımsız: yarim 0 / tipler []', $by[2]['yarim'] === 0 && $by[2]['yarim_tipler'] === []);
$byN = []; foreach (pdks_rapor_cavus_toplu_dokum($ay, null, null, false, $db) as $x) $byN[$x['session_id']] = $x;
okc('1e) finansal olmayan: yarım adedi aynı', $byN[1]['yarim'] === 3);
$oz = pdks_faz8b_gun_mesai_ozeti([1], $db);
$ozY = 0; foreach ($oz['tanim'] as $t) $ozY += (int)$t['yarim'];
okc('1f) Mesai Özeti «Yarım» toplamı ile AYNI (3)', $ozY === 3, (string)$ozY);
okc('1g) helper: boş id → []; yarımsız oturum listede yok', pdks_rapor_yarim_oturum_toplu([], [], $db) === [] && !isset(pdks_rapor_yarim_oturum_toplu([1, 2], pdks_rapor_toplu_dokum_tip_idleri($db), $db)[2]));
$sat0 = pdks_rapor_cavus_toplu_dokum('2020-05', null, null, true, $db);
okc('1h) yarımsız ay satırı yarim 0', count($sat0) === 1 && $sat0[0]['yarim'] === 0);
okc('1i) faz8b şeması yoksa helper [] (kapı)', (function () use ($db) {
    $db->exec("ALTER TABLE foreman_daily_entitlements RENAME TO fde_x");
    try { return pdks_rapor_yarim_oturum_toplu([1], pdks_rapor_toplu_dokum_tip_idleri($db), $db) === []; }
    finally { $db->exec("ALTER TABLE fde_x RENAME TO foreman_daily_entitlements"); }
})());
okc('1j) veri alanları (ilk_giris/son_cikis/eksik_cikis) çekirdekte durur — puantaj çizelgesi kullanır', array_key_exists('eksik_cikis', $by[1]) && array_key_exists('ilk_giris', $by[1]));

echo "\n=== 2. Ekran (cavus_toplu_dokum.php) ===\n";
$o = sayfa($ALT, 'cavus_toplu_dokum.php', ['ay' => $ay], $izinF, 'ekran');
okc('2a) çalıştı, Fatal/Warning/Notice yok', $hataYok($o), $o[2] . substr($o[1], 0, 300));
okc('2b) "Yarım Gün" başlığı Toplam İşçi\'nin hemen sağında, 1. Saat\'ten önce', (bool)preg_match('~<th>Toplam İşçi</th>\s*<th class="num"[^>]*>Yarım Gün</th>\s*<th class="num ctd-fm-th">1\. Saat</th>~', $o[1]));
okc('2c) özet kutusu Yarım Gün 3', (bool)preg_match('~Yarım Gün</div>\s*<div class="val">3</div>~', $o[1]));
okc('2d) satırda 3 + kırılım "KADIN 2 · ERKEK 1"', (bool)preg_match('~ctd-yarim"><strong>3</strong><div class="muted"[^>]*>KADIN 2 · ERKEK 1</div>~', $o[1]));
okc('2e) İlk Giriş / Son Çıkış / Eksik Çıkış YOK (başlık, kutu, rozet)', !str_contains($o[1], 'İlk Giriş') && !str_contains($o[1], 'Son Çıkış') && !str_contains($o[1], 'Eksik Çıkış') && !str_contains($o[1], 'pdks-badge-eksik_cikis'));
okc('2f) son başlık Hakediş', (bool)preg_match('~<th>Hakediş</th>\s*</tr>\s*</thead>~', $o[1]));
okc('2g) alt başlık giriş/çıkış demiyor', !str_contains($o[1], 'giriş/çıkış') && str_contains($o[1], 'yarım gün'));
if (getenv('TD_DUMP')) {
    $css = '<meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="file://' . $ROOT . '/assets/style.css"><link rel="stylesheet" href="file://' . $ROOT . '/assets/pdks.css"><body class="">';
    file_put_contents((string)getenv('TD_DUMP'), $css . str_replace(["HEADER\n", "FOOTER\n"], '', $o[1]));
}
$os = sayfa($ALT, 'cavus_toplu_dokum.php', ['ay' => '2020-05'], $izinF, 'ekranS');
okc('2h) yarımsız ayda da sütun var (0 soluk)', $hataYok($os) && str_contains($os[1], '>Yarım Gün</th>') && str_contains($os[1], 'ctd-yarim"><span class="muted">0</span>'));

echo "\n=== 3. Yazdırma ===\n";
$o = sayfa($ALT, 'cavus_toplu_dokum_yazdir.php', ['ay' => $ay], $izinF, 'yaz');
okc('3a) çalıştı, hata yok', $hataYok($o), $o[2] . substr($o[1], 0, 300));
okc('3b) başlık + kırılım', (bool)preg_match('~<th>Toplam İşçi</th>\s*<th>Yarım Gün</th>\s*<th>1\. Saat</th>~', $o[1]) && str_contains($o[1], '<small>KADIN 2 · ERKEK 1</small>'));
okc('3c) tfoot: Toplam İşçi 8 → Yarım 3', (bool)preg_match('~<tfoot>.*?<td class="num">8</td>\s*<td class="num">3</td>~s', $o[1]));
okc('3d) özet kutusu Yarım Gün 3, Eksik Çıkış kutusu yok', str_contains($o[1], '<div class="psb-label">Yarım Gün</div><div class="psb-value">3</div>') && !str_contains($o[1], 'Eksik Çıkış'));
okc('3e) İlk Giriş / Son Çıkış sütunları yok', !str_contains($o[1], 'İlk Giriş') && !str_contains($o[1], 'Son Çıkış'));
okc('3f) tfoot hücre sayısı = başlık sayısı', (function () use ($o) {
    if (!preg_match('~<thead>(.*?)</thead>~s', $o[1], $th) || !preg_match('~<tfoot>(.*?)</tfoot>~s', $o[1], $tf)) return false;
    $n = substr_count($th[1], '<th');
    $m = 0; preg_match_all('~<td(?: colspan="(\d+)")?~', $tf[1], $mm, PREG_SET_ORDER); foreach ($mm as $x) $m += isset($x[1]) && $x[1] !== '' ? (int)$x[1] : 1;
    return $n === $m;
})());

echo "\n=== 4. XLSX ===\n";
require_once $ROOT . '/scripts/_xlsx_altsurec.php';
$o = sayfa($ALT, 'cavus_toplu_dokum.php', ['ay' => $ay, 'xlsx' => '1'], $izinF, 'xl');
okc('4a) geçerli zip', $o[0] === 0 && str_starts_with($o[1], "PK\x03\x04") && !str_contains($o[2], 'Fatal'), $o[2] . substr($o[1], 0, 200));
$k = \PhpOffice\PhpSpreadsheet\IOFactory::load($o[3]); @unlink($o[3]); $sh = $k->getActiveSheet();
$bs = xlsx_satir_bul($sh, 'Tarih');
$kY = xlsx_sutun_bul($sh, $bs, 'Yarım Gün (kişi)'); $kT = xlsx_sutun_bul($sh, $bs, 'Toplam İşçi'); $kC = xlsx_sutun_bul($sh, $bs, 'Çavuş');
okc('4b) "Yarım Gün (kişi)" Toplam İşçi\'nin hemen sağında', $kY !== '' && $kT !== '' && ord($kY) === ord($kT) + 1, "$kT/$kY");
okc('4c) Çavuş Kodu / İlk Giriş / Son Çıkış / Eksik Çıkış sütunları YOK', xlsx_sutun_bul($sh, $bs, 'Çavuş Kodu') === '' && xlsx_sutun_bul($sh, $bs, 'İlk Giriş') === ''
    && xlsx_sutun_bul($sh, $bs, 'Son Çıkış') === '' && xlsx_sutun_bul($sh, $bs, 'Eksik Çıkış') === '');
$s1 = 0; $tp = 0;
for ($i = $bs + 1; $i < $bs + 8; $i++) { if ($sh->getCell($kC . $i)->getValue() === 'Çavuş 1') $s1 = $i; if ($sh->getCell('A' . $i)->getValue() === 'TOPLAM') $tp = $i; }
okc('4d) S1 hücresi 3 (sayı)', $s1 > 0 && $sh->getCell($kY . $s1)->getDataType() === 'n' && (int)$sh->getCell($kY . $s1)->getValue() === 3);
okc('4e) TOPLAM SUBTOTAL', $tp > 0 && str_starts_with((string)$sh->getCell($kY . $tp)->getValue(), '=SUBTOTAL(9,'));
okc('4f) "C1" kodu sayfada geçmez', !in_array('C1', array_merge(...$sh->toArray()), true));

echo "\n=== 5. Kart dökümü detayı (+yazdırma) ===\n";
$o = sayfa($ALT, 'cavus_toplu_dokum_detay.php', ['session_id' => 1, 'ay' => $ay], $izinN, 'det');
okc('5a) detay: Yarım Gün 3 kutusu', $hataYok($o) && (bool)preg_match('~Yarım Gün</div><div class="val">3</div>~', $o[1]), $o[2] . substr($o[1], 0, 200));
$o2 = sayfa($ALT, 'cavus_toplu_dokum_detay.php', ['session_id' => 2, 'ay' => $ay], $izinN, 'det2');
okc('5b) yarımsız oturumda kutu yok', $hataYok($o2) && !str_contains($o2[1], 'Yarım Gün'));
$o = sayfa($ALT, 'cavus_toplu_dokum_detay_yazdir.php', ['session_id' => 1, 'ay' => $ay], $izinN, 'detyaz');
okc('5c) detay yazdırma: Yarım Gün 3', $hataYok($o) && str_contains($o[1], '<div class="psb-label">Yarım Gün</div><div class="psb-value">3</div>'), $o[2] . substr($o[1], 0, 200));

echo "\n=== 6. Kaynak taraması ===\n";
$rk = (string)file_get_contents($ROOT . '/config/pdks_rapor.php');
foreach (['cavus_toplu_dokum.php', 'cavus_toplu_dokum_yazdir.php', 'cavus_toplu_dokum_detay.php', 'cavus_toplu_dokum_detay_yazdir.php'] as $f) {
    $kod = preg_replace('~//[^\n]*|/\*.*?\*/~s', '', (string)file_get_contents($ROOT . '/' . $f));
    okc("6a) $f: yarım hesabı/SQL yok", !preg_match('/approved_attendance_class|pdks_faz8b_donem_|etkin_sinif/', $kod));
}
okc('6b) helper tek tanım; sınıflandırıcı tek çağrı (N+1 yok)', substr_count($rk, 'function pdks_rapor_yarim_oturum_toplu') === 1
    && preg_match('/function pdks_rapor_yarim_oturum_toplu.*?\n}\n/s', $rk, $mm) === 1 && substr_count($mm[0], 'pdks_faz8b_donem_sorgu(') === 1);
okc('6c) toplu döküm helper\'ı array_column ile tek kez çağırır', preg_match('/function pdks_rapor_cavus_toplu_dokum.*?pdks_rapor_yarim_oturum_toplu\(array_column/s', $rk) === 1);

@unlink($dbDosya);
echo "\n$pass geçti, $fail kaldı\n";
exit($fail > 0 ? 1 : 0);
