<?php
// =========================================================
// scripts/migrate_mysql_smoke.php — Gerçek MariaDB/MySQL üzerinde 2x idempotent migrasyon testi (B-10)
//   ASYA_TEST_MYSQL_DSN='mysql:host=127.0.0.1;dbname=asya_test;charset=utf8mb4' \
//   ASYA_TEST_MYSQL_USER=root ASYA_TEST_MYSQL_PASS=test \
//     php scripts/migrate_mysql_smoke.php
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }

$dsn  = (string)(getenv('ASYA_TEST_MYSQL_DSN') ?: getenv('MAIL_TEST_MYSQL_DSN') ?: '');
$user = (string)(getenv('ASYA_TEST_MYSQL_USER') ?: getenv('MAIL_TEST_MYSQL_USER') ?: 'root');
$pass = (string)(getenv('ASYA_TEST_MYSQL_PASS') !== false ? getenv('ASYA_TEST_MYSQL_PASS') : (getenv('MAIL_TEST_MYSQL_PASS') ?: ''));

if ($dsn === '') {
    echo "ATLANDI (MySQL DSN tanımlı değil; ASYA_TEST_MYSQL_DSN ayarlayın)\n";
    exit(0);
}

$ROOT = dirname(__DIR__);
$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);

// Stub db() & audit_log_event() so core modules use our MariaDB test PDO
function db(): PDO { global $pdo; return $pdo; }
function audit_log_event(string $action, string $module, $record_id = null, $old = null, $new = null): void {}
function active_depot(): ?string { return 'TEST_DEPO'; }

require_once $ROOT . '/config/cekirdek_migrate.php';
require_once $ROOT . '/config/depo_core.php';
require_once $ROOT . '/config/cari_core.php';
require_once $ROOT . '/config/stok_core.php';
require_once $ROOT . '/config/fatura_core.php';
require_once $ROOT . '/config/kasa_core.php';
require_once $ROOT . '/config/doviz_core.php';
require_once $ROOT . '/config/ceksenet_core.php';
require_once $ROOT . '/config/kullanici_tercih.php';
require_once $ROOT . '/config/ajanda_core.php';
require_once $ROOT . '/config/palet_fisleri_core.php';
require_once $ROOT . '/config/kantar_alanlari_core.php';
require_once $ROOT . '/config/muhasebe_core.php';
require_once $ROOT . '/config/edonusum_core.php';
require_once $ROOT . '/config/erp_mutabakat_core.php';
require_once $ROOT . '/config/bi_rapor_core.php';

$passCnt = 0; $failCnt = 0;
function ok(string $ad, bool $kosul, string $ipucu = ''): void {
    global $passCnt, $failCnt;
    if ($kosul) $passCnt++; else $failCnt++;
    echo sprintf("%-72s %s%s\n", $ad, $kosul ? 'OK' : '*** FAIL', $kosul ? '' : '  ' . $ipucu);
}

// Temel çekirdek tabloları oluştur (database.sql asgari taban)
$baseSql = [
    "CREATE TABLE IF NOT EXISTS loading_records (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(20) NOT NULL DEFAULT 'yukleme', durum VARCHAR(30) DEFAULT '', tarih DATE NULL, firma VARCHAR(150) DEFAULT '', parti_no VARCHAR(100) DEFAULT '', urun VARCHAR(150) DEFAULT '', created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS loading_pallets (id INT AUTO_INCREMENT PRIMARY KEY, loading_record_id INT NOT NULL, palet_no VARCHAR(50) DEFAULT '', kasa_adeti INT DEFAULT 0, size VARCHAR(50) DEFAULT '', brut_kg DOUBLE DEFAULT 0, dara_kg DOUBLE DEFAULT 0, net_kg DOUBLE DEFAULT 0, kasa_cinsi_id INT NULL, palet_tipi_id INT NULL, urun_cinsi VARCHAR(150) DEFAULT '', depo VARCHAR(150) DEFAULT '', sira_no INT DEFAULT 0, islendi TINYINT(1) DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS material_definitions (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(50) NOT NULL, name VARCHAR(150) NOT NULL, unit_dara_kg DOUBLE DEFAULT 0, is_active TINYINT(1) DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS kantar_fisleri (id INT AUTO_INCREMENT PRIMARY KEY, fis_no VARCHAR(50) NOT NULL DEFAULT '', giris_tarih DATE NULL, plaka VARCHAR(30) DEFAULT '', firma_adi VARCHAR(150) DEFAULT '', malin_cinsi VARCHAR(150) DEFAULT '', geldigi_yer VARCHAR(150) DEFAULT '', depo VARCHAR(150) DEFAULT '', palet_sayisi INT DEFAULT 0, palet_cinsi VARCHAR(100) DEFAULT '', kasa_sayisi INT DEFAULT 0, kasa_cinsi VARCHAR(100) DEFAULT '', tartim1 DOUBLE DEFAULT 0, tartim2 DOUBLE DEFAULT 0, kasa_dara DOUBLE DEFAULT 0, palet_dara DOUBLE DEFAULT 0, kasa_dara_total DOUBLE DEFAULT 0, palet_dara_total DOUBLE DEFAULT 0, aciklama TEXT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS audit_log (id BIGINT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, action VARCHAR(50) NOT NULL, module VARCHAR(60) NOT NULL, record_id INT NULL, old_values LONGTEXT NULL, new_values LONGTEXT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS account_transactions (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(20) NOT NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];
foreach ($baseSql as $sql) $pdo->exec($sql);

$adimlar = [
    'cekirdek_db_migrate'           => static fn() => cekirdek_db_migrate($pdo),
    'depo_migrate'                  => static fn() => depo_migrate($pdo),
    'cari_migrate'                  => static fn() => cari_migrate($pdo),
    'stok_migrate'                  => static fn() => stok_migrate($pdo),
    'stok_ek_migrate'               => static function () use ($pdo): void {   // v611: hata satırı da başarısızlıktır
        $h = array_filter(stok_ek_migrate($pdo), static fn($r) => $r['durum'] === 'hata');
        if ($h) throw new RuntimeException(json_encode(array_values($h), JSON_UNESCAPED_UNICODE));
    },
    'fatura_migrate'                => static fn() => fatura_migrate($pdo),
    'kasa_migrate'                  => static fn() => kasa_migrate($pdo),
    'doviz_migrate'                 => static fn() => doviz_migrate($pdo),
    'ceksenet_migrate'              => static fn() => ceksenet_migrate($pdo),
    'kt_migrate'                    => static fn() => kt_migrate($pdo),
    'ajanda_migrate'                => static fn() => ajanda_migrate($pdo),
    'palet_fisleri_migrate'         => static fn() => palet_fisleri_migrate($pdo),
    'kantar_alanlari_migrate'       => static fn() => kantar_alanlari_migrate($pdo),
    'kantar_fisno_uniq_migrate'     => static fn() => kantar_fisno_uniq_migrate($pdo),
    'cekirdek_perf_indeksler'       => static fn() => cekirdek_perf_indeksler_migrate($pdo),
    'muhasebe_migrate'              => static fn() => muhasebe_migrate($pdo),
    'edonusum_migrate'              => static fn() => edonusum_migrate($pdo),
    'erp_mutabakat_migrate'         => static fn() => erp_mutabakat_migrate($pdo),
    'bi_rapor_migrate'              => static fn() => bi_rapor_migrate($pdo),
];

// 1. tur + 2. tur (2x idempotency)
foreach ([1, 2] as $tur) {
    foreach ($adimlar as $ad => $fn) {
        $hata = null;
        try { $fn(); } catch (Throwable $e) { $hata = $e->getMessage(); }
        ok("Tur $tur — $ad hatasız tamamlandı", $hata === null, (string)$hata);
    }
}

// v611: canlıdaki v611 ÖNCESİ stok_kartlar (hizli yok, md_id + idx_stk_md var) → stok_ek_migrate MySQL yolu (DROP INDEX + DROP COLUMN)
$pdo->exec('ALTER TABLE `stok_kartlar` DROP INDEX `idx_stk_hizli`, DROP COLUMN `hizli`, ADD COLUMN `md_id` INT NULL DEFAULT NULL, ADD INDEX `idx_stk_md` (`md_id`)');
$sek = stok_ek_migrate($pdo);
$sekD = array_column($sek, 'durum', 'adim');
ok('v611 stok_ek_migrate (MariaDB, eski şema): hizli + idx_stk_hizli eklendi, md_id kaldırıldı, hata yok', ($sekD['stok_kartlar.hizli'] ?? '') === 'eklendi' && ($sekD['stok_kartlar.idx_stk_hizli'] ?? '') === 'eklendi'
    && ($sekD['stok_kartlar.md_id'] ?? '') === 'kaldirildi' && !in_array('hata', $sekD, true) && stok_ek_durum($pdo)['hazir'], json_encode($sek, JSON_UNESCAPED_UNICODE));

// v731: Mal Kabul dağıtım seçimi — kolon varsayılanı 'kasa'; stok.php'nin grup neti (100 net; A 30 kasa / 1 palet, B 10 kasa / 3 palet)
$pdo->exec("INSERT INTO kantar_fisleri (fis_no, firma_adi) VALUES ('KD-1', 'KD TEST')");
$kdId = (int)$pdo->lastInsertId();
ok("v731 kantar_fisleri.grup_dagitim varsayılanı 'kasa'", $pdo->query("SELECT grup_dagitim FROM kantar_fisleri WHERE id = $kdId")->fetchColumn() === 'kasa');
$pdo->exec("DELETE FROM kantar_fisleri WHERE id = $kdId");
$pdo->exec("CREATE TEMPORARY TABLE kd_fis (id INT, net_kg DECIMAL(10,2), kasa_dara DECIMAL(8,3), palet_dara DECIMAL(8,3), grup_dagitim VARCHAR(10))");
$pdo->exec("CREATE TEMPORARY TABLE kd_grup (fis_id INT, grup_adi VARCHAR(20), kasa_adedi INT, palet_sayisi INT, kasa_dara_kg DECIMAL(8,3), palet_dara_kg DECIMAL(8,3))");
$pdo->exec("INSERT INTO kd_grup VALUES (1, 'A', 30, 1, 0, 0), (1, 'B', 10, 3, 0, 0)");
foreach ([['kasa', true, [75.0, 25.0]], ['palet', true, [25.0, 75.0]], ['palet', false, [75.0, 25.0]]] as [$kdS, $kdVar, $kdBek]) {
    $pdo->exec('DELETE FROM kd_fis');
    $pdo->exec("INSERT INTO kd_fis VALUES (1, 100, 0, 0, '$kdS')");
    $kdNet = $pdo->query('SELECT ' . kantar_stok_grup_net_sql('kf', $kdVar) . ' AS n FROM kd_fis kf JOIN kd_grup kg ON kg.fis_id = kf.id
        CROSS JOIN (SELECT 40 AS total_kasa, 4 AS total_palet) tot ORDER BY kg.grup_adi')->fetchAll(PDO::FETCH_COLUMN);
    ok("v731 stok grup neti (MariaDB): seçim $kdS" . ($kdVar ? '' : ', kolon yok'), array_map('floatval', $kdNet) === $kdBek, json_encode($kdNet));
}

$pidx = cekirdek_perf_indeksler_durum($pdo);
ok('B-29 tüm performans composite indeksleri MariaDB üzerinde hazır', $pidx['hazir'], json_encode($pidx));
ok('Muhasebe & ERP Faz 1/5 şemaları hazır',
    cari_hazir($pdo) && stok_hazir($pdo) && fatura_hazir($pdo) && kasa_hazir($pdo) && doviz_hazir($pdo) && ceksenet_hazir($pdo)
    && muh_hazir($pdo) && edonusum_hazir($pdo) && erp_mutabakat_hazir($pdo) && bi_rapor_hazir($pdo)
);

echo "\nÖZET: $passCnt geçti, $failCnt kaldı\n";
exit($failCnt > 0 ? 1 : 0);
