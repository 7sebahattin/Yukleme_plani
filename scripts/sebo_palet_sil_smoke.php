<?php
// =========================================================
// scripts/sebo_palet_sil_smoke.php — Palet Fişleri'nde iki adımlı Sil (v755), SEBO'daki gibi:
//   1. Sil = SEBO'da İptal; fiş listede KIRMIZI kalır (sayfa yenilense de) · 2. Sil = SEBO'dan da silinir, kayıt 30 gün çöp kutusunda.
//   GERÇEK palet_fisleri.php (alt süreç) → kuyruk → köprü uçları (gonderim_al / rezerv / sonuc) → GERÇEK SeboPaletDuzeltYazici →
//   SAHTE SEBO (SQLite; SEBO'nun İptal tetikleyicisi taklit edilir) → ayna (palet / palet_sil) → eşleştirici.
//   Firebird GEREKMEZ (gerçek Firebird ile uçtan uca: sebo_palet_duzelt_e2e_smoke.php). SEBO'ya bağlanmaz; veri uydurma.
//   php scripts/sebo_palet_sil_smoke.php → çıkış kodu 0 = hepsi geçti
//   Tarayıcı: STOK_E2E_DB=<dosya> PSIL_E2E=1 verilirse örnek veriyi kurar, test çalıştırmaz; stdin'den satır satır komut alır
//   (tur · ajan <sürüm> · cok) ve her birine tek satır JSON yazar (scripts/palet_fisleri_sil_smoke.js kullanır).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_stok_test_lib.php';
require_once $ROOT . '/config/palet_fisleri_core.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';
putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();

function pfs_istek(array $spec): array
{
    global $STOK_T_DB, $ROOT;
    $spec += ['dosya' => 'palet_fisleri.php', 'get' => [], 'post' => [], 'server' => [], 'admin' => true, 'perms' => [], 'uid' => 1, 'db' => $STOK_T_DB];
    $c = (string)shell_exec('PF_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_palet_fisleri_istek.php') . ' 2>&1');
    $p = strrpos($c, "\n@@STOK@@");
    $r = $p === false ? null : json_decode(substr($c, $p + 9), true);
    return is_array($r) ? ['govde' => substr($c, 0, $p) . $r['govde']] + $r : ['govde' => $c, 'kod' => 0, 'hata' => 'çözülemedi'];
}
function pfs_post(array $p, array $ek = []): array
{
    $r = pfs_istek(['post' => $p + ['csrf' => 'test-csrf-belirteci'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json']] + $ek);
    $j = json_decode(trim($r['govde']), true);
    return is_array($j) ? $j : ['ok' => false, 'error' => 'çözülemedi: ' . mb_substr($r['govde'], 0, 500) . ' ' . $r['hata']];
}
$sql = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st; };
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$hata = static function (callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } };
$liste = static fn(array $get = []): string => pfs_istek(['get' => $get + ['baslangic' => '2026-12-01']])['govde'];

// --- Site veritabanı (sebo_palet_duzelt_e2e_smoke ile aynı kurulum) ---
$db->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'yukleme', tarih TEXT, firma TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '', urun TEXT NOT NULL DEFAULT '', durum TEXT NOT NULL DEFAULT '', locked_at TEXT NULL, locked_by INTEGER NULL)");
$db->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_record_id INTEGER NOT NULL, palet_no TEXT DEFAULT '', kasa_adeti INTEGER DEFAULT 0, size TEXT DEFAULT '',
    brut_kg REAL DEFAULT 0, dara_kg REAL DEFAULT 0, net_kg REAL DEFAULT 0, kasa_cinsi_id INTEGER NULL, palet_tipi_id INTEGER NULL, urun_cinsi TEXT DEFAULT '', depo TEXT DEFAULT '', sira_no INTEGER DEFAULT 0,
    islendi INTEGER DEFAULT 0, aciklama1 TEXT NULL, aciklama2 TEXT NULL, mustahsil_id INT NULL, mustahsil_ad TEXT NULL)");
$db->exec('CREATE TABLE pallet_materials (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_pallet_id INTEGER NOT NULL, material_id INTEGER NOT NULL, quantity REAL NOT NULL DEFAULT 0, total_dara_kg REAL NOT NULL DEFAULT 0)');
stok_t_sema_kur($db);
$O = stok_t_ornek_veri($db);
palet_fisleri_migrate($db);
try { $db->exec('ALTER TABLE customs_declarations ADD COLUMN loading_record_id INT NULL'); } catch (PDOException) {}
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
sebo_pe_migrate($db);
$KASA = (int)$O['kart']["Kasa 6'lı Plastik"]; $PALET = (int)$O['kart']['Euro Palet'];
$URUN = (int)$tek("SELECT id FROM stok_kartlar WHERE tip = 'urun' ORDER BY id LIMIT 1");
$MUS = (int)$tek("SELECT id FROM cari_kartlar WHERE tip = 'musteri' ORDER BY id LIMIT 1");
$URT = (int)$tek("SELECT id FROM cari_kartlar WHERE tip = 'tedarikci' ORDER BY id LIMIT 1");
$db->exec("CREATE TABLE IF NOT EXISTS depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, ad_anahtar TEXT, aktif INT DEFAULT 1, created_at TEXT)");
$DEPO = (int)$tek("SELECT id FROM depolar ORDER BY id LIMIT 1");
if ($DEPO === 0) { $db->exec("INSERT INTO depolar (kod, ad, ad_anahtar, created_at) VALUES ('D1', 'Merkez Depo', 'merkez depo', '2026-12-01 00:00:00')"); $DEPO = (int)$db->lastInsertId(); }
foreach ([['cari', 11, $MUS, null], ['cari', 12, $URT, null], ['stok', 21, $URUN, null], ['palet', 31, $PALET, 25], ['ambalaj', 41, $KASA, 1.8], ['sube', 51, $DEPO, null]] as [$t, $ref, $yid, $ag]) {
    $sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, agirlik) VALUES (?, ?, ?, '', ?, ?)", [$t, (string)$ref, $ref, 'SEBO ' . $ref, $ag]);
    $sql('INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES (?, ?, ?, ?, 1)', [$t, (string)$ref, ['cari' => 'cari_kartlar', 'sube' => 'depolar'][$t] ?? 'stok_kartlar', $yid]);
}
$sql("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES ('kullanici', 'SEBOKUL1', NULL, '', 'SEBOKUL1')");
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'SEBOKUL1', 'users', 1, 1)");
sebo_pe_ayar_yaz($db, 'palet_esleme_acik', '1', 1);
sebo_kopru_anahtar_uret($db, 1);
$ajanSurum = static fn(string $s) => $sql("UPDATE sebo_kopru SET ajan_surum = ?, ajan_durum = ? WHERE id = 1", [$s, '{"db":"SEBO_DENEME.FDB"}']);
$ajanSurum(SEBO_AJAN_SURUM);
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'SEBO_DENEME.FDB', 'duzeltme_acik' => '1'], 1);

// --- Sahte SEBO (SQLite): SEBO'nun İptal tetikleyicisi detayları siler ---
final class SahteSebo extends PDO
{
    public function prepare(string $q, array $o = []): PDOStatement|false
    {
        $q = str_replace([' WITH LOCK', 'GEN_ID(GEN_GUNCE_ID, 0)', ' FROM RDB$DATABASE'], ['', '999999', ''], $q);
        return parent::prepare($q, $o);
    }
}
$fb = new SahteSebo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$fb->exec("CREATE TABLE IHRACATPALET (REF INTEGER PRIMARY KEY, TARIH TEXT, BELGE_NO INT, PARTI_NO TEXT, CARI_REF INT, PALET_REF INT, PLT_DARA REAL, ACIKLAMA TEXT, YUKLEME_REF INT, SUBE_REF INT,
    USER_NAME TEXT, USER_ACT TEXT, USER_TIME TEXT, TRN_SUBE_REF INT, ACIKLAMA2 TEXT)");
$fb->exec('CREATE TABLE IHRACATPALETDETAY (REF INTEGER PRIMARY KEY, BELGE_REF INT, CARI_REF INT, STOK_REF INT, AMBALAJ_REF INT, AMB_DARA REAL, ADET INT, DARALI REAL, DARA REAL, SAFI REAL)');
$fb->exec('CREATE TABLE IHRACATYUKLEMEDETAY (REF INTEGER PRIMARY KEY, BELGE_REF INT, PALETFISI_REF INT)');
$fb->exec('CREATE TABLE GUNCE (REF INTEGER PRIMARY KEY AUTOINCREMENT, BELGE_TIPI TEXT, BELGE_REF INT, USER_NAME TEXT, USER_ACT TEXT, USER_TIME TEXT)');
$fb->exec("CREATE TRIGGER IHRACATPALET_AU0 AFTER UPDATE ON IHRACATPALET WHEN NEW.USER_ACT = 'İptal' BEGIN DELETE FROM IHRACATPALETDETAY WHERE BELGE_REF = OLD.REF; END");
$fis = static function (int $ref, ?string $yuk = null) use ($fb): void {
    $fb->exec("INSERT INTO IHRACATPALET VALUES ($ref, '2026-12-18', " . (1000 + $ref) . ", 'P-$ref', 11, 31, 25, '375-430', " . ($yuk ?? 'NULL') . ", 51, 'SEBOKUL2', 'Eklendi', '2026-12-18 10:00:00', NULL, NULL)");
    $fb->exec('INSERT INTO IHRACATPALETDETAY VALUES (' . ($ref * 10) . ", $ref, 12, 21, 41, 1.8, 60, 900, 133, 767)");
};
foreach ([201, 202, 203, 204] as $r) $fis($r);
$fbSatir = static fn(int $ref): ?array => ($x = $fb->query("SELECT * FROM IHRACATPALET WHERE REF = $ref")->fetch()) === false ? null : $x;
$fbDetay = static fn(int $ref): array => $fb->query("SELECT * FROM IHRACATPALETDETAY WHERE BELGE_REF = $ref")->fetchAll();
$yazici = new SeboPaletDuzeltYazici(['db' => '/x/SEBO_DENEME.FDB', 'user' => '', 'pass' => '']);
(new ReflectionProperty(SeboYaziciTaban::class, 'pdo'))->setValue($yazici, $fb);

/** Köprünün okuması: sahte SEBO'daki fişler aynaya, kaybolanlar palet_sil ile; ardından eşleştirici. */
$aynala = static function () use ($db, $fb): void {
    $satirlar = []; $refler = [];
    foreach ($fb->query('SELECT * FROM IHRACATPALET ORDER BY REF')->fetchAll() as $b) {
        $refler[] = (int)$b['REF'];
        $d = array_map(static fn(array $x): array => ['ref' => $x['REF'], 'cari_ref' => $x['CARI_REF'], 'stok_ref' => $x['STOK_REF'], 'ambalaj_ref' => $x['AMBALAJ_REF'], 'amb_dara' => $x['AMB_DARA'],
            'adet' => $x['ADET'], 'darali' => $x['DARALI'], 'dara' => $x['DARA'], 'safi' => $x['SAFI']], $fb->query('SELECT * FROM IHRACATPALETDETAY WHERE BELGE_REF = ' . (int)$b['REF'])->fetchAll());
        $satirlar[] = array_change_key_case($b, CASE_LOWER) + ['detay' => $d];
    }
    sebo_kopru_palet($db, ['satirlar' => $satirlar]);
    $gitti = array_values(array_diff(array_map('intval', $db->query('SELECT sebo_ref FROM sebo_palet_fisleri WHERE silindi = 0')->fetchAll(PDO::FETCH_COLUMN)), $refler));
    if ($gitti) sebo_kopru_palet_sil($db, ['refler' => $gitti]);
    sebo_pe_isle($db, array_merge($refler, $gitti), 100, true);
};
/** Köprü turu: işleri al → gerçek yazıcı (sahte SEBO) → rezerv + sonuç → ayna. @return list<string> sonuçlar */
$tur = static function () use ($db, $yazici, $aynala): array {
    $o = [];
    foreach (sebo_kopru_gonderim_al($db, ['db' => 'SEBO_DENEME.FDB', 'moduller' => ['palet_duzelt']])['isler'] as $is) {
        $kim = ['is_id' => $is['is_id'], 'idempotency' => $is['idempotency']];
        try {
            $r = $yazici->yaz(sebo_duzeltme_yuk_dogrula('palet_duzelt', $is['yuk']), static function (int $ref, int $bn) use ($db, $kim): void { sebo_kopru_gonderim_rezerv($db, $kim + ['sebo_ref' => $ref, 'belge_no' => $bn]); });
            sebo_kopru_gonderim_sonuc($db, $kim + ['sonuc' => 'yazildi', 'sebo_ref' => $r['ref'], 'belge_no' => $r['belge_no']]);
            $o[] = 'yazildi';
        } catch (Throwable $e) {
            sebo_kopru_gonderim_sonuc($db, $kim + ['sonuc' => 'hata', 'kategori' => 'veri', 'yeniden' => false, 'mesaj' => $e->getMessage()]);
            $o[] = 'hata: ' . $e->getMessage();
        }
    }
    $aynala();
    return $o;
};
$aynala();
$bag = static fn(int $ref): string => (string)$tek('SELECT durum FROM sebo_palet_bag WHERE sebo_ref = ?', [$ref]);
$rid = static fn(int $ref): int => (int)$tek('SELECT loading_record_id FROM sebo_palet_bag WHERE sebo_ref = ?', [$ref]);
$pid = static fn(int $ref): int => (int)$tek('SELECT loading_pallet_id FROM sebo_palet_bag_satir WHERE sebo_detay_ref = ?', [$ref * 10]);
$satir = static function (string $govde, string $dataId): string {   // listedeki <tr …> başlangıcı
    return preg_match('/<tr data-id="' . preg_quote($dataId, '/') . '"[^>]*>/', $govde, $m) ? $m[0] : '';
};
$hucre = static fn(string $govde, string $dataId, string $col): string
    => preg_match('/<tr data-id="' . preg_quote($dataId, '/') . '".*?<td[^>]*data-col="' . $col . '" data-value="([^"]*)"/s', $govde, $m) ? html_entity_decode($m[1], ENT_QUOTES) : '?';

// 300 sıradan fiş: süzgeçsiz liste ikinci sayfaya taşar. Aynı parti (T-1) iki ayrı sayfada da vardır.
$cokFis = static function () use ($db, $tek, $sql): void {
    $ins = $db->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', '2026-12-20', 'ÖRNEK', ?, 'NAR')");
    $insP = $db->prepare('INSERT INTO loading_pallets (loading_record_id, kasa_adeti, brut_kg) VALUES (?, 1, 10)');
    $db->beginTransaction();
    for ($i = 0; $i < 300; $i++) { $ins->execute(['T-' . $i]); $insP->execute([(int)$db->lastInsertId()]); }
    $insP->execute([(int)$tek("SELECT id FROM loading_records WHERE parti_no = 'T-1'")]);
    $sql("UPDATE loading_records SET parti_no = 'T-1' WHERE parti_no = 'T-299'");
    $db->commit();
};
if (getenv('PSIL_E2E')) {
    $yaz = static function (array $x): void { echo json_encode($x, JSON_UNESCAPED_UNICODE) . "\n"; flush(); };
    $db->exec('PRAGMA busy_timeout = 8000');
    $yaz(['hazir' => true, 'pid' => [201 => $pid(201), 202 => $pid(202), 203 => $pid(203), 204 => $pid(204)], 'rid' => [201 => $rid(201), 202 => $rid(202), 203 => $rid(203), 204 => $rid(204)]]);
    while (($komut = fgets(STDIN)) !== false) {
        [$k, $deger] = explode(' ', trim($komut) . ' ', 2);
        if ($k === 'tur') $yaz(['tur' => $tur()]);
        elseif ($k === 'ajan') { $ajanSurum(trim($deger) ?: SEBO_AJAN_SURUM); $yaz(['ok' => true]); }
        elseif ($k === 'cok') { $cokFis(); $yaz(['ok' => true]); }
        else $yaz(['hata' => 'bilinmeyen komut']);
    }
    exit(0);
}

echo "=== 1. Kurulum ===\n";
ok('4 fiş SEBO aynasından geldi ve eşleşti', $bag(201) === 'eslesti' && $bag(204) === 'eslesti' && $pid(201) > 0, json_encode($db->query('SELECT sebo_ref, durum, hata_mesaji FROM sebo_palet_bag')->fetchAll(), JSON_UNESCAPED_UNICODE));

echo "\n=== 2. 1. Sil = SEBO'da İptal, satır kırmızı kalır ===\n";
$p201 = $pid(201); $r201 = $rid(201);
$j = pfs_post(['pf_action' => 'delete', 'id' => $p201]);
$g = $liste();
ok('Sil iptali kuyruğa koyar; yanıt «SEBO\'da iptal ediliyor» der', ($j['ok'] ?? false) && ($j['sebo_iptal'] ?? false) && str_contains((string)($j['islem'] ?? ''), "SEBO'da iptal ediliyor"), json_encode($j, JSON_UNESCAPED_UNICODE));
ok('sayfa yenilenince satır KIRMIZI ve listede (eskiden kayboluyordu)', str_contains($satir($g, (string)$p201), 'class="pf-row-silinecek" data-silme="iptal_bekliyor"') && str_contains($hucre($g, (string)$p201, 'islem'), "SEBO'da iptal ediliyor"),
    $satir($g, (string)$p201));
ok('SEBO\'ya yazma açıkken sayfa Sil\'i SEBO iptali olarak sunar', str_contains($g, 'id="pfTableWrap" tabindex="0" aria-label="Palet fişleri tablosu" data-sebo-iptal="1"'));
ok('diğer fiş kırmızı değil', $satir($g, (string)$pid(202)) !== '' && !str_contains($satir($g, (string)$pid(202)), 'pf-row-silinecek'));
ok('iptal beklerken ikinci Sil kuyruğa yeni iş koymaz', !(pfs_post(['pf_action' => 'kalici_sil', 'rid' => $r201])['ok'] ?? true));
$t = $tur();
ok('köprü: SEBO\'da USER_ACT = İptal, satırları SEBO tetikleyicisi sildi, kayıt durur', $t === ['yazildi'] && trim((string)$fbSatir(201)['USER_ACT']) === 'İptal' && $fbDetay(201) === [], json_encode($t, JSON_UNESCAPED_UNICODE));
ok('ayna: bağ «iptal», bizdeki palet kalktı, kayıt satırı durur, iptalden önceki hâl saklı', $bag(201) === 'iptal' && (int)$tek('SELECT COUNT(*) FROM loading_pallets WHERE loading_record_id = ?', [$r201]) === 0
    && (int)$tek('SELECT COUNT(*) FROM loading_records WHERE id = ?', [$r201]) === 1 && str_contains((string)$tek('SELECT onceki_yerel FROM sebo_palet_bag WHERE sebo_ref = 201'), '"kasa_adeti"'));
$aynala();   // köprü aynı iptali yeniden okusa da
$g = $liste();
$iptalId = 'i' . $r201 . '-' . $p201;
ok('yeniden okumadan sonra da listede kırmızı «İptal» satırı, değerler iptalden önceki', str_contains($satir($g, $iptalId), 'data-silme="iptal"') && $hucre($g, $iptalId, 'islem') === 'İptal'
    && $hucre($g, $iptalId, 'kasa_adeti') === '60' && (float)$hucre($g, $iptalId, 'brut_kg') === 900.0 && $hucre($g, $iptalId, 'sebo_ref') === '201' && $hucre($g, $iptalId, 'belge_no') === '1201', $satir($g, $iptalId));
ok('sayaç İptal satırını sayar', preg_match('/id="pfCount"[^>]*>\s*4\s*</', $g) === 1 || str_contains($g, '>4<'), mb_substr((string)strstr($g, 'pfCount'), 0, 80));
$csv = pfs_istek(['get' => ['baslangic' => '2026-12-01', 'export' => 'csv'], 'perms' => ['reports.export']])['govde'];
ok('iptal edilen fiş Excel / CSV\'ye girmez (stokta yok), diğerleri girer', !str_contains($csv, 'P-201') && str_contains($csv, 'P-202'), bin2hex(mb_substr($csv, 0, 120)));
ok('İptal satırı düzeltilemez / çoğaltılamaz (sunucu da bulamaz)', !(pfs_post(['pf_action' => 'duplicate', 'id' => $p201])['ok'] ?? true));

echo "\n=== 3. 2. Sil = SEBO'dan silinir, kayıt çöp kutusuna ===\n";
$ajanSurum('1.32.0');
$j = pfs_post(['pf_action' => 'kalici_sil', 'rid' => $r201]);
$g = $liste();
ok('eski köprüde neden sayfada hazır: Sil penceresi kırmızı satırda açılır açılmaz yazar', preg_match('/id="pfTableWrap"[^>]*data-sil-engel="[^"]*1\.33\.0[^"]*1\.32\.0[^"]*"/', $g) === 1 && str_contains($g, 'id="pfSilHata" role="alert"'), mb_substr((string)strstr($g, 'id="pfTableWrap"'), 0, 300));
ok('eski köprüde ikinci Sil açık mesajla durur, iş açılmaz', !($j['ok'] ?? true) && str_contains((string)($j['error'] ?? ''), '1.33.0'), json_encode($j, JSON_UNESCAPED_UNICODE));
$ajanSurum(SEBO_AJAN_SURUM);
ok('güncel köprüde engel yazısı yok', !str_contains($liste(), 'data-sil-engel'));
$sql("UPDATE loading_records SET locked_at = '2026-12-20 10:00:00', locked_by = 1 WHERE id = ?", [$r201]);
$jk = pfs_post(['pf_action' => 'kalici_sil', 'rid' => $r201]);
ok('elle kilitlenmiş iptal fiş için ikinci Sil açık mesajla durur', mb_stripos((string)($jk['error'] ?? ''), 'kilit') !== false, json_encode($jk, JSON_UNESCAPED_UNICODE));
$sql('UPDATE loading_records SET locked_at = NULL, locked_by = NULL WHERE id = ?', [$r201]);
$rol = ['muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.edit', 'muhasebe.palet_fisleri.create'];
ok('silme yetkisi olmayan rol ikinci Sil yapamaz', !(pfs_post(['pf_action' => 'kalici_sil', 'rid' => $r201], ['admin' => false, 'perms' => $rol])['ok'] ?? true));
$j = pfs_post(['pf_action' => 'kalici_sil', 'rid' => $r201]);
$g = $liste();
ok('ikinci Sil kuyruğa «sil» işi koyar; satır kırmızı «SEBO\'dan siliniyor»', ($j['ok'] ?? false) && str_contains($satir($g, $iptalId), 'data-silme="sil_bekliyor"') && str_contains($hucre($g, $iptalId, 'islem'), "SEBO'dan siliniyor")
    && str_starts_with((string)$tek("SELECT gonderim_yuku FROM sebo_duzeltmeler ORDER BY id DESC LIMIT 1"), '{"islem":"sil"'), json_encode($j, JSON_UNESCAPED_UNICODE));
ok('beklerken ikinci kez basılırsa yeni iş açılmaz', str_contains((string)(pfs_post(['pf_action' => 'kalici_sil', 'rid' => $r201])['error'] ?? ''), 'siliniyor'));
$t = $tur();
ok('köprü: SEBO\'da fiş satırı silindi (SEBO\'nun 2. silmesi)', $t === ['yazildi'] && $fbSatir(201) === null, json_encode($t, JSON_UNESCAPED_UNICODE));
ok('bizde kayıt çöp kutusunda (iptalden önceki değerlerle), bağ «silindi», listeden kalktı', $bag(201) === 'silindi' && (int)$tek('SELECT COUNT(*) FROM loading_records WHERE id = ?', [$r201]) === 0
    && str_contains((string)$tek('SELECT veri FROM sebo_palet_cop WHERE sebo_ref = 201'), '"kasa_adeti":60') && !str_contains($liste(), 'data-id="' . $iptalId . '"'),
    (string)$tek('SELECT veri FROM sebo_palet_cop WHERE sebo_ref = 201'));
ok('diğer fişlere dokunulmadı', $fbSatir(202) !== null && count($fbDetay(202)) === 1 && $bag(202) === 'eslesti');

echo "\n=== 4. SEBO reddederse ekranda görünür ===\n";
pfs_post(['pf_action' => 'delete', 'id' => $pid(202)]);
$p202 = $pid(202); $r202 = $rid(202);
$tur();
pfs_post(['pf_action' => 'delete', 'id' => $pid(203)]);
$tur();
$fb->exec('UPDATE IHRACATPALET SET YUKLEME_REF = 901 WHERE REF = 203');   // iptalden sonra SEBO'da araca alındı — ayna biliyorsa site baştan reddeder
$aynala();
$j3 = pfs_post(['pf_action' => 'kalici_sil', 'rid' => $rid(203)]);
ok('aynada araca yüklenmiş görünen iptal fiş için ikinci Sil baştan açık mesajla durur', !($j3['ok'] ?? true) && str_contains((string)($j3['error'] ?? ''), 'araca yüklenmiş'), json_encode($j3, JSON_UNESCAPED_UNICODE));
$j = pfs_post(['pf_action' => 'kalici_sil', 'rid' => $r202]);
$fb->exec('UPDATE IHRACATPALET SET YUKLEME_REF = 901 WHERE REF = 202');   // iş kuyruktayken SEBO'da araca alındı (SEBO DB'si engellemez)
$t = $tur();
$g = $liste();
$id202 = 'i' . $r202 . '-' . $p202;
ok('SEBO silmezse fiş SEBO\'da kalır, satır yine kırmızı «İptal» (silinebilir), sebep ekranda', ($j['ok'] ?? false) && str_starts_with($t[0] ?? '', 'hata') && $fbSatir(202) !== null
    && str_contains($satir($g, $id202), 'data-silme="iptal"') && str_contains($g, 'kalıcı silme') && str_contains($g, 'araca yüklenmiş'), json_encode([$j, $t], JSON_UNESCAPED_UNICODE));

echo "\n=== 5. Yazıcı ===\n";
$fis(301);
$yuk = static fn(int $ref): array => ['islem' => 'sil', 'hedef_ref' => $ref, 'belge_no' => 1000 + $ref, 'user_name' => 'SEBOKUL1', 'degisen' => [], 'satirlar' => [], 'detay' => []];
ok('iptal edilmemiş fiş SİLİNMEZ', str_contains($hata(fn() => $yazici->yaz($yuk(301), static function (): void {})), 'iptal edilmemiş') && $fbSatir(301) !== null && count($fbDetay(301)) === 1);
$fb->exec("UPDATE IHRACATPALET SET USER_ACT = 'İptal' WHERE REF = 301");
ok('site rezervi almazsa silinmez', $hata(fn() => $yazici->yaz($yuk(301), static function (): void { throw new RuntimeException('ağ koptu'); })) === 'ağ koptu' && $fbSatir(301) !== null);
$fb->exec('INSERT INTO IHRACATYUKLEMEDETAY VALUES (1, 900, 301)');
ok('araç yüklemesinde kullanılan fiş silinmez', str_contains($hata(fn() => $yazici->yaz($yuk(301), static function (): void {})), 'araca yüklenmiş') && $fbSatir(301) !== null);
$fb->exec('DELETE FROM IHRACATYUKLEMEDETAY');
ok('SEBO\'da zaten yoksa iş tamam sayılır', ($yazici->yaz($yuk(999), static function (): void {})['ref'] ?? 0) === 999);
ok('silme yükünde alan / satır olamaz', str_contains($hata(fn() => sebo_duzeltme_yuk_dogrula('palet_duzelt', ['degisen' => ['aciklama' => ['eski' => 'A', 'yeni' => 'B']]] + $yuk(301))), 'Silme yükünde'));
ok('eski / yeni karşılaştırması: iptal edilmiş fişte çakışma yok, silinmemişse fark', sebo_palet_duzelt_farklar($yuk(301), ['USER_ACT' => 'İptal'], [], 'eski') === []
    && sebo_palet_duzelt_farklar($yuk(301), ['USER_ACT' => 'İptal'], [], 'yeni') !== []);

echo "\n=== 6. Sayfalama ===\n";
// 2. sayfaya düşen İptal satırı bir kez ve doğru sayfada görünür
$cokFis();
$s1 = $liste(); $s2 = $liste(['sayfa' => '2']);
ok('İptal satırı (eski kayıt no) yalnız son sayfada', !str_contains($s1, 'data-id="' . $id202 . '"') && substr_count($s2, 'data-id="' . $id202 . '"') === 1);

echo "\n=== 7. Bul / toplam / yazdır bütün sayfaları kapsar ===\n";
$bulunan = static fn(string $govde): array => preg_match_all('/<tr data-id="([^"]+)"/', $govde, $m) ? $m[1] : [];
$b1 = $liste(['k' => ['parti_no' => 'basla:T-5']]);   // T-5, T-50 … T-59: süzgeçsiz listede ikinci sayfaya düşen kayıtlar
ok('Bul ikinci sayfadaki fişleri de bulur (eskiden yalnız ekrandaki 250 fişte arıyordu)', count($bulunan($b1)) === 11 && !str_contains($b1, 'class="pf-sayfalama"') && preg_match('/id="pfCount">11</', $b1) === 1, (string)count($bulunan($b1)));
ok('süzgeç tarih formunda ve göstergede korunur', str_contains($b1, 'name="k[parti_no]" value="basla:T-5"') && str_contains($b1, '"suz":{"parti_no":{"mod":"basla","metin":"T-5"}}'));
$b2 = $liste(['k' => ['parti_no' => 'icinde:T-']]);
ok('süzülen liste de 250 fişten sonra sayfalanır; sayfa bağlantısı süzgeci taşır', count($bulunan($b2)) === 250 && str_contains($b2, '/ 301') && str_contains(html_entity_decode($b2), 'k%5Bparti_no%5D=icinde%3AT-&sayfa=2')
    && count($bulunan($liste(['k' => ['parti_no' => 'icinde:T-'], 'sayfa' => '2']))) === 51, mb_substr((string)strstr($b2, 'pfCount'), 0, 400));
ok('Bul kırmızı İptal satırını da bulur', in_array($id202, $bulunan($liste(['k' => ['islem' => 'esit:İptal']])), true));
ok('uymayan süzgeç: liste boş, neden yazar', ($b0 = $liste(['k' => ['parti_no' => 'esit:YOK-1']])) !== '' && $bulunan($b0) === [] && str_contains($b0, 'Filtreye uyan kayıt yok.'));
ok('bilinmeyen sütun / biçim yok sayılır', count($bulunan($liste(['k' => ['parola' => 'esit:x', 'parti_no' => 'bozuk:x', 'firma' => 'esit:']]))) === 250);
$canli = json_decode(pfs_istek(['get' => ['baslangic' => '2026-12-01', 'canli' => '-', 'canli_depo' => 'Merkez Depo', 'k' => ['parti_no' => 'basla:T-5']]])['govde'], true);
ok('canlı yenileme aynı süzgeçle gelir', ($canli['ok'] ?? false) && count($bulunan((string)($canli['html'] ?? ''))) === 11);
$tumu = static fn(array $get): array => $bulunan((string)(json_decode(pfs_istek(['get' => $get + ['baslangic' => '2026-12-01', 'tum' => '1']])['govde'], true)['html'] ?? ''));
ok('?tum=1 listenin tamamını verir (Yazdır), süzgece uyar', count($tumu([])) === (int)$tek("SELECT COUNT(*) FROM loading_pallets") + 2 && count($tumu(['k' => ['parti_no' => 'basla:T-5']])) === 11, (string)count($tumu([])));
ok('?tum=1&parti= partinin bütün sayfalardaki fişlerini verir (alt toplamlar), benzer partileri değil', count($tumu(['parti' => 'T-1'])) === 3 && $tumu(['parti' => 'T-']) === []);
$dt = json_decode(pfs_istek(['get' => ['baslangic' => '2026-12-01', 'tum' => '1', 'canli_depo' => 'Şube Depo']])['govde'], true);
ok('?tum=1 başka sekmede değişen depoda satır vermez (Yazdır başka deponun listesini basmaz)', ($dt['ok'] ?? null) === false && str_contains((string)($dt['error'] ?? ''), 'Depo başka sekmede'));
$izOku = static fn(): string => preg_match('/data-canli-iz="([a-f0-9]+)"/', $liste(), $m) ? $m[1] : '';
$iz1 = $izOku(); $sql("UPDATE loading_pallets SET kasa_adeti = 2 WHERE loading_record_id = (SELECT id FROM loading_records WHERE parti_no = 'T-2')"); $iz2 = $izOku();
ok('öbür sayfadaki fiş değişince canlı yenileme izi değişir (alt toplam bayat kalmaz)', $iz1 !== '' && $iz1 !== $iz2 && !str_contains($liste(), 'data-value="T-2"'));
ok('yetkisiz kullanıcı ?tum=1 ile de okuyamaz', !str_contains(pfs_istek(['get' => ['tum' => '1', 'baslangic' => '2026-12-01'], 'admin' => false, 'perms' => []])['govde'], '<tr data-id'));
// Bul'un aradığı metin = hücrede görünen metin (her sütun, SEBO'ya bağlı fiş ve bizdeki fiş)
$g = $liste(['sayfa' => '2']);
$fark = [];
foreach ([(string)$pid(204), $id202] as $no) {
    preg_match('/<tr data-id="' . preg_quote($no, '/') . '".*?<\/tr>/s', $g, $m);
    preg_match_all('/<td[^>]*data-col="([^"]+)"[^>]*>([^<]*)<\/td>/', $m[0] ?? '', $h, PREG_SET_ORDER);
    if (count($h) < 20) $fark[] = "$no satırı okunamadı";
    foreach ($h as [, $kol, $metin]) {
        $metin = trim(html_entity_decode($metin, ENT_QUOTES));
        if (!in_array($no, $tumu(['k' => [$kol => $metin === '' ? 'bos:' : 'esit:' . $metin]]), true)) $fark[] = "$no $kol «{$metin}»";
    }
}
ok('Bul her sütunda hücrede görünen metni arar', $fark === [], implode(' · ', $fark));
$uy = static fn(string $kol, string $deger, string $mod, string $metin): bool => pf_bul_uyar(static fn(string $k): string => $deger, [$kol => ['mod' => $mod, 'metin' => $metin]]);
ok('sayı sütununda binlik noktası aranmayı bozmaz', $uy('brut_kg', '1.050', 'akilli', '1050') && $uy('brut_kg', '1.050', 'akilli', '1.05') && $uy('brut_kg', '1.050', 'esit', '1050') && !$uy('brut_kg', '1.050', 'esit_degil', '1050')
    && !$uy('brut_kg', '1.050', 'icinde_degil', '1050') && $uy('plt_dara', '25,00', 'esit', '25') && $uy('plt_dara', '25,00', 'akilli', '25,00') && !$uy('plt_dara', '25,50', 'akilli', '25,00') && !$uy('plt_dara', '25,50', 'icinde', ',00') && !$uy('parti_no', '1.050', 'esit', '1050'));
ok('Türkçe harf: küçük yazılan büyük kaydı bulur', $uy('firma', 'İZMİR IŞIK', 'akilli', 'ışık izmir') && !$uy('firma', 'İZMİR IŞIK', 'basla', 'ışık'));

echo "\n=== 8. Statik ===\n";
$kod = static fn(string $f): string => (string)file_get_contents($ROOT . '/' . $f);
ok('liste iptali bekleyen fişi artık gizlemiyor; Yükleme Planı gizlemeye devam ediyor', !str_contains($kod('palet_fisleri.php'), 'sebo_pdz_gizli_kayitlar') && str_contains($kod('config/yerel_yukleme.php'), 'sebo_pdz_gizli_kayitlar'));
ok('ikinci Sil yetki + CSRF + denetim kaydıyla', preg_match("/'kalici_sil'.*?pf_yetki\\('delete'\\).*?audit_log_event/s", $kod('palet_fisleri.php')) === 1 && str_contains($kod('palet_fisleri.php'), "csrf_check(\$_POST['csrf']"));
ok('SEBO silme deyimi yalnız İptal + yüklenmemiş fişi siler', str_contains(SEBO_YAZMA_SQL['palet_sil'], "USER_ACT = 'İptal'") && str_contains(SEBO_YAZMA_SQL['palet_sil'], 'YUKLEME_REF'));

siparis_test_bitir();
