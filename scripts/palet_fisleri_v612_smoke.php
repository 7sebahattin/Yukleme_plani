<?php
// =========================================================
// scripts/palet_fisleri_v612_smoke.php — Palet Fişleri v612: eski Tanımlar'dan kopuş (veri kaynakları cari/stok, yeni kolonlar, fail-soft)
//   php scripts/palet_fisleri_v612_smoke.php        → çıkış kodu 0 = hepsi geçti
// GERÇEK palet_fisleri.php alt süreçte (scripts/_stok_istek.php) çalışır; DB geçici dosya SQLite + uydurma veri (_stok_test_lib). Canlı DB'ye dokunmaz.
// Kapsam: eski tabloya INSERT yok (statik + sayım) · öneriler cari/stok'tan · migrate idempotent + ✓ koşulu · yeni kolonlara yazım ·
//   dara = adet × kasa birim darası + palet birim darası (10 × 1,8 + 25 = 43) · eski satır gösterimi (ESKİ-TANIM, salt okunur) ·
//   eski tablo YOKKEN render + kayıt · ek şema yokken palet/kasa pasif + yönetici notu · müstahsil tipi · Hızlı ekle izin kapısı.
// Tarayıcı: STOK_E2E_DB=<dosya> PF_E2E_KUR=1 verilirse yalnız örnek veriyi kurar ve çıkar (scripts/palet_fisleri_v612_smoke.js kullanır).
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_stok_test_lib.php';
require_once $ROOT . '/config/palet_fisleri_core.php';

$db = db();
function pf_say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }
/** Alt süreçte tek istek (scripts/_palet_fisleri_istek.php). @return array{govde:string,kod:int,basliklar:list<string>,flash:?array,hata:?string} */
function pf_istek(array $spec): array
{
    global $STOK_T_DB, $ROOT;
    $spec += ['dosya' => 'palet_fisleri.php', 'get' => [], 'post' => [], 'server' => [], 'admin' => true, 'perms' => ['reports.export', 'records.read'], 'uid' => 1];
    $spec['db'] = $STOK_T_DB;
    $cmd = 'PF_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_palet_fisleri_istek.php') . ' 2>&1';
    $cikti = (string)shell_exec($cmd);
    $p = strrpos($cikti, "\n@@STOK@@");
    if ($p === false) return ['govde' => $cikti, 'kod' => 0, 'basliklar' => [], 'flash' => null, 'hata' => 'alt süreç çıktısı çözülemedi'];
    $r = json_decode(substr($cikti, $p + 9), true);
    if (!is_array($r)) return ['govde' => $cikti, 'kod' => 0, 'basliklar' => [], 'flash' => null, 'hata' => 'alt süreç JSON bozuk'];
    $r['govde'] = substr($cikti, 0, $p) . (string)$r['govde'];
    return $r;
}
function pf_get(array $get = [], array $ek = []): array { return pf_istek(['get' => $get] + $ek); }
function pf_post(array $p, array $ek = []): array
{
    return pf_istek(['post' => $p + ['csrf' => 'test-csrf-belirteci'], 'server' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json']] + $ek);
}
function pf_js(array $r): array { $j = json_decode(trim($r['govde']), true); return is_array($j) ? $j : ['_cozulemedi' => mb_substr($r['govde'], 0, 400)]; }
function pf_cfg(array $r): array
{
    if (!preg_match('#window\.PALET_FISLERI = (.*?);</script>#s', $r['govde'], $m)) return [];
    $j = json_decode($m[1], true);
    return is_array($j) ? $j : [];
}
function pf_uyari_yok(array $r): bool { return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error|Uncaught):/', $r['govde']) && $r['hata'] === null; }
function pf_adlar(array $liste): array { return array_map(static fn(array $x): string => (string)$x['name'], $liste); }

// ── Şema: loading_* (v612 öncesi canlı biçimi: palet_stok_id / kasa_stok_id YOK) + stok/cari (gerçek migrate) + eski tanımlar ──
$db->exec("CREATE TABLE loading_records (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'yukleme', tarih TEXT, firma TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '', urun TEXT NOT NULL DEFAULT '', durum TEXT NOT NULL DEFAULT '', locked_at TEXT NULL)");
$db->exec("CREATE TABLE loading_pallets (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_record_id INTEGER NOT NULL, palet_no TEXT DEFAULT '', kasa_adeti INTEGER DEFAULT 0, size TEXT DEFAULT '',
    brut_kg REAL DEFAULT 0, dara_kg REAL DEFAULT 0, net_kg REAL DEFAULT 0, kasa_cinsi_id INTEGER NULL, palet_tipi_id INTEGER NULL, urun_cinsi TEXT DEFAULT '', depo TEXT DEFAULT '', sira_no INTEGER DEFAULT 0,
    islendi INTEGER DEFAULT 0, aciklama1 TEXT NULL, aciklama2 TEXT NULL, mustahsil_id INT NULL, mustahsil_ad TEXT NULL)");
$db->exec('CREATE TABLE pallet_materials (id INTEGER PRIMARY KEY AUTOINCREMENT, loading_pallet_id INTEGER NOT NULL, material_id INTEGER NOT NULL, quantity REAL NOT NULL DEFAULT 0, total_dara_kg REAL NOT NULL DEFAULT 0)');
stok_t_sema_kur($db);
$O = stok_t_ornek_veri($db);   // Kasa 6'lı Plastik = Kasa 1,8 kg · Euro Palet = Palet 25 kg · cari: Deneme Gıda / Örnek İhracat (müşteri), Örnek Tarım (tedarikçi)
$db->exec('ALTER TABLE material_definitions ADD COLUMN unit_dara_kg REAL DEFAULT 0');   // canlı eski şemanın birim dara kolonu
$db->prepare("INSERT INTO material_definitions (type, name, is_active, unit_dara_kg) VALUES ('palet_tipi', 'ESKİ PALET', 1, 20), ('kasa_cinsi', 'ESKİ KASA', 1, 2), ('firma', 'ESKİ FİRMA', 1, 0)")->execute();
$eskiPalet = (int)$db->query("SELECT id FROM material_definitions WHERE name = 'ESKİ PALET'")->fetchColumn();
$eskiKasa = (int)$db->query("SELECT id FROM material_definitions WHERE name = 'ESKİ KASA'")->fetchColumn();
$KASA = $O['kart']["Kasa 6'lı Plastik"]; $PALET = $O['kart']['Euro Palet'];
// Eski satır (v612 öncesi Palet Fişleri / Yükleme Planı'ndan): eski tanım id'leri dolu
$db->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', ?, 'ESKİ MÜŞTERİ', 'P-ESKI', 'ESKİ ÜRÜN')")->execute([date('Y-m-d')]);
$eskiRec = (int)$db->lastInsertId();
$db->prepare("INSERT INTO loading_pallets (loading_record_id, kasa_adeti, brut_kg, dara_kg, net_kg, kasa_cinsi_id, palet_tipi_id, urun_cinsi, depo) VALUES (?, 5, 300, 30, 270, ?, ?, 'ESKİ ÜRÜN', 'Merkez Depo')")->execute([$eskiRec, $eskiKasa, $eskiPalet]);
$eskiPid = (int)$db->lastInsertId();
$mdSay = static fn(): int => pf_say('material_definitions');
$md0 = $mdSay();
if (getenv('PF_E2E_KUR')) {   // Playwright (scripts/palet_fisleri_v612_smoke.js): STOK_E2E_DB dosyasına örnek veri + v612 kolonları, test YOK
    palet_fisleri_migrate($db);
    echo "PF_E2E_KUR ok palet=$PALET kasa=$KASA\n";
    exit(0);
}

$php  = (string)file_get_contents($ROOT . '/palet_fisleri.php');
$core = (string)file_get_contents($ROOT . '/config/palet_fisleri_core.php');
$jsK  = (string)file_get_contents($ROOT . '/assets/palet-fisleri.js');

echo "=== 1) statik: eski tabloya YAZMA yok, eski okumalar tek yardımcıda ===\n";
ok('palet_fisleri.php / core / js: INSERT INTO material_definitions YOK', !preg_match('/INSERT\s+INTO\s+`?material_definitions/i', $php . $core . $jsK));
ok('palet_fisleri.php material_definitions\'a hiç değinmez (öneri de okumaz; get_definitions_by_type yok)', !str_contains($php, 'material_definitions') && !str_contains($php, 'get_definitions_by_type'));
ok('core: material_definitions YALNIZ palet_fisleri_eski_tanimlar() içinde ve ESKİ-TANIM işaretli', (function () use ($core): bool {
    $bas = strpos($core, 'function palet_fisleri_eski_tanimlar('); $son = strpos($core, 'function palet_fisleri_satir_adlari(');
    if ($bas === false || $son === false) return false;
    $disari = substr($core, 0, $bas) . substr($core, $son);
    return !preg_match('/FROM\s+material_definitions/i', $disari) && str_contains(substr($core, $bas, 200), 'ESKİ-TANIM: karantina turunda kaldırılacak');
})());
ok('sayfa palet_tipi_id / kasa_cinsi_id YAZMAZ (create INSERT + UPDATE\'lerde yok; yalnız Çoğalt birebir kopyalar)', !preg_match('/UPDATE loading_pallets SET[^"\']*(palet_tipi_id|kasa_cinsi_id)/', $php) && substr_count($php, 'kasa_cinsi_id, palet_tipi_id, urun_cinsi') === 1);

echo "=== 2) migrate.php kartı: v612 kolonları + indeksler, idempotent, ✓ koşulu ===\n";
ok('migrate öncesi kart hazır DEĞİL (yeni kolonlar yok)', !palet_fisleri_hazir($db) && !palet_fisleri_kolon_var($db, 'palet_stok_id'));
$r0 = pf_get();
$c0 = pf_cfg($r0);
ok('kolonlar yokken sayfa render olur, uyarı yok', $r0['kod'] === 200 && pf_uyari_yok($r0) && $c0 !== [], (string)$r0['hata']);
ok('kolonlar yokken palet/kasa alanı pasif + yöneticiye migrate notu', ($c0['ambalajAktif'] ?? null) === false && preg_match('/name="palet"[^>]*disabled/', $r0['govde']) === 1 && preg_match('/name="kasa"[^>]*disabled/', $r0['govde']) === 1 && str_contains($r0['govde'], 'id="pfSemaNot"') && str_contains($r0['govde'], 'Stok — Ambalaj tipi'));
$rk = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'kasa_adeti' => '4', 'brut_kg' => '200', 'dara_kg' => '0']);
ok('kolonlar yokken kayıt yapılır (palet/kasa yazılmaz)', (pf_js($rk)['ok'] ?? false) === true, json_encode(pf_js($rk), JSON_UNESCAPED_UNICODE));
$rk2 = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'X', 'urun' => 'Domates (Salkım)', 'brut_kg' => '10', 'dara_kg' => '0', 'palet_stok_id' => (string)$PALET]);
ok('kolonlar yokken palet id gönderilirse açık hata (422, migrate kartı adı)', $rk2['kod'] === 422 && str_contains((string)(pf_js($rk2)['error'] ?? ''), 'migrate.php › Palet Fişleri'));
$m1 = palet_fisleri_migrate($db);
$yeni = array_column(array_filter($m1, static fn($x) => $x['durum'] === 'olusturuldu'), 'tablo');
ok('migrate: palet_stok_id + kasa_stok_id + 3 indeks eklendi (ADD COLUMN / CREATE INDEX)', in_array('loading_pallets.palet_stok_id', $yeni, true) && in_array('loading_pallets.kasa_stok_id', $yeni, true) && in_array('loading_pallets.idx_lp_palet_stok', $yeni, true) && in_array('loading_pallets.idx_lp_kasa_stok', $yeni, true) && in_array('loading_pallets.idx_lp_mustahsil', $yeni, true), json_encode($m1, JSON_UNESCAPED_UNICODE));
$m2 = palet_fisleri_migrate($db);
ok('migrate 2. kez: hiçbir adım eklenmez, hata yok (idempotent)', !array_filter($m2, static fn($x) => $x['durum'] !== 'var'), json_encode($m2, JSON_UNESCAPED_UNICODE));
ok('kartın ✓ koşulu (palet_fisleri_hazir) yeni kolon + indeksleri de kapsar → artık hazır', palet_fisleri_hazir($db) && palet_fisleri_indeks_var($db, 'idx_lp_kasa_stok'));
ok('mevcut veri korunur (eski satırın eski id\'leri yerinde)', pf_say('loading_pallets', 'id = ? AND palet_tipi_id = ? AND kasa_cinsi_id = ? AND palet_stok_id IS NULL', [$eskiPid, $eskiPalet, $eskiKasa]) === 1);

echo "=== 3) öneriler cari/stok kartlarından ===\n";
$r = pf_get();
$c = pf_cfg($r);
$L = $c['listeler'] ?? [];
ok('sayfa render, uyarı yok, ambalaj alanları etkin', $r['kod'] === 200 && pf_uyari_yok($r) && ($c['ambalajAktif'] ?? false) === true && preg_match('/name="palet"[^>]*disabled/', $r['govde']) === 0 && !str_contains($r['govde'], 'id="pfSemaNot"'), (string)$r['hata']);
ok('müşteri = aktif cari, tip musteri/ikisi (tedarikçi + eski tanım YOK)', in_array('DENEME GIDA A.Ş.', pf_adlar($L['firma'] ?? []), true) && in_array('ÖRNEK İHRACAT LTD.', pf_adlar($L['firma'] ?? []), true) && !in_array('ÖRNEK TARIM LTD.', pf_adlar($L['firma'] ?? []), true) && !in_array('ESKİ FİRMA', pf_adlar($L['firma'] ?? []), true) && !in_array('Firma Örnek', pf_adlar($L['firma'] ?? []), true));
ok('ürün = aktif stok kartı tip urun (pasif / malzeme / eski tanım YOK)', in_array('DOMATES (SALKIM)', pf_adlar($L['urun'] ?? []), true) && !in_array('LİMON (YERLİ)', pf_adlar($L['urun'] ?? []), true) && !in_array("KASA 6'LI PLASTİK", pf_adlar($L['urun'] ?? []), true) && !in_array('Kayısı', pf_adlar($L['urun'] ?? []), true));
ok('palet = ambalaj tipi kodu palet (birim dara 25)', pf_adlar($L['palet'] ?? []) === ['EURO PALET'] && (float)($L['palet'][0]['unit'] ?? 0) === 25.0 && (int)$L['palet'][0]['id'] === $PALET);
ok('kasa = ambalaj tipi kodu kasa (birim dara 1,8)', pf_adlar($L['kasa'] ?? []) === ["KASA 6'LI PLASTİK"] && abs((float)($L['kasa'][0]['unit'] ?? 0) - 1.8) < 1e-9);
ok('ambalaj tipi id\'leri istemciye (hızlı eklenen kartın tipi denetlenir)', (int)($c['ambalajTip']['palet'] ?? 0) > 0 && (int)($c['ambalajTip']['kasa'] ?? 0) > 0 && $c['ambalajTip']['palet'] !== $c['ambalajTip']['kasa']);
ok('müstahsil tipi: cari ek şema + mustahsil tipi var → mustahsil', ($c['mustahsilTip'] ?? '') === 'mustahsil');
ok('yönetici: ortak Hızlı ekle penceresi bir kez basılır (cari + stok bölümleri), sayfa betiğinden SONRA', substr_count($r['govde'], 'id="hkModal"') === 1 && str_contains($r['govde'], 'data-hk-bolum="cari"') && str_contains($r['govde'], 'data-hk-bolum="stok"') && strpos($r['govde'], 'assets/palet-fisleri.js') < strpos($r['govde'], 'assets/hizli_kart.js'));
// v614: ürün kartının ambalajı olmaz — eski/yanlış veride ambalaj tipi Kasa olan ÜRÜN kartı listeye girmez, seçilemez
$__dom = (int)$O['kart']['Domates (Salkım)'];
$db->prepare('UPDATE stok_kartlar SET ambalaj_tip_id = ?, birim_dara_kg = 1 WHERE id = ?')->execute([(int)$c['ambalajTip']['kasa'], $__dom]);
ok('v614: ambalaj tipi Kasa olan ÜRÜN kartı kasa listesine girmez, kayıtta reddedilir', !in_array('DOMATES (SALKIM)', pf_adlar(palet_fisleri_ambalaj_listesi($db, 'kasa')), true) && palet_fisleri_ambalaj_kart($db, $__dom, 'kasa') === null && palet_fisleri_ambalaj_kart($db, $__dom, 'kasa', $__dom) !== null);
$db->prepare('UPDATE stok_kartlar SET ambalaj_tip_id = NULL, birim_dara_kg = NULL WHERE id = ?')->execute([$__dom]);
$ra = pf_get(['musteri_ara' => 'hracat']);   // SQLite LIKE yalnız ASCII'de harf-duyarsız (MySQL ci her harfte)
ok('musteri_ara: cari müşterilerde arar (tedarikçi dönmez)', pf_adlar(pf_js($ra)['items'] ?? []) === ['ÖRNEK İHRACAT LTD.'] && pf_adlar(pf_js(pf_get(['musteri_ara' => 'tarım']))['items'] ?? ['x']) === []);

echo "=== 4) kayıt: yeni kolonlara yazım, dara formülü, doğrulama ===\n";
$kasaU = (float)$L['kasa'][0]['unit']; $paletU = (float)$L['palet'][0]['unit'];
$dara = 10 * $kasaU + $paletU;   // istemci formülüyle aynı: adet × kasa birim darası + palet birim darası (tarayıcı testi ayrıca ölçer)
ok('dara = 10 × 1,8 + 25 = 43', abs($dara - 43.0) < 1e-9);
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-612', 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'palet_stok_id' => (string)$PALET, 'kasa_stok_id' => (string)$KASA, 'kasa_adeti' => '10', 'brut_kg' => '543', 'dara_kg' => (string)$dara]);
$j = pf_js($r);
$yid = (int)($j['id'] ?? 0);
ok('create ok; yanıt satırı stok kartı adlarını + birim daraları taşır', ($j['ok'] ?? false) === true && ($j['row']['palet_adi'] ?? '') === 'EURO PALET' && ($j['row']['kasa_adi'] ?? '') === "KASA 6'LI PLASTİK" && (float)($j['row']['palet_birim'] ?? 0) === 25.0 && abs((float)($j['row']['kasa_birim'] ?? 0) - 1.8) < 1e-9 && (int)($j['row']['palet_eski'] ?? 1) === 0, json_encode($j, JSON_UNESCAPED_UNICODE));
ok('DB: palet_stok_id/kasa_stok_id yazıldı, eski palet_tipi_id/kasa_cinsi_id NULL, dara 43 net 500', pf_say('loading_pallets', 'id = ? AND palet_stok_id = ? AND kasa_stok_id = ? AND palet_tipi_id IS NULL AND kasa_cinsi_id IS NULL AND ABS(dara_kg - 43) < 0.001 AND ABS(net_kg - 500) < 0.001', [$yid, $PALET, $KASA]) === 1);
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'palet_stok_id' => (string)$KASA, 'brut_kg' => '10', 'dara_kg' => '0']);
ok('palet alanına kasa kartı → 422 (ambalaj tipi Palet değil)', $r['kod'] === 422 && str_contains((string)(pf_js($r)['error'] ?? ''), 'Palet'));
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'kasa_stok_id' => (string)$O['kart']['Domates (Salkım)'], 'brut_kg' => '10', 'dara_kg' => '0']);
ok('kasa alanına ambalajsız kart → 422', $r['kod'] === 422);
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'LİSTEDE OLMAYAN ALICI', 'urun' => 'SERBEST ÜRÜN', 'brut_kg' => '10', 'dara_kg' => '0']);
ok('v613: ürün stok kartlarında yoksa 422 (listeden seçim zorunlu), kayıt açılmaz', $r['kod'] === 422 && str_contains((string)(pf_js($r)['error'] ?? ''), 'stok kartlarında tanımlı') && pf_say('loading_records', "urun = 'SERBEST ÜRÜN'") === 0, json_encode(pf_js($r), JSON_UNESCAPED_UNICODE));
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'LİSTEDE OLMAYAN ALICI', 'urun' => 'domates (salkım)', 'brut_kg' => '10', 'dara_kg' => '0']);
ok('v613: müşteri serbest metin kabul; ürün TR harf-duyarsız eşleşir, kayda kartın adı yazılır', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_records', "firma = 'LİSTEDE OLMAYAN ALICI' AND urun = 'DOMATES (SALKIM)'") === 1, json_encode(pf_js($r), JSON_UNESCAPED_UNICODE));
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Euro Palet', 'urun_stok_id' => (string)$PALET, 'brut_kg' => '10', 'dara_kg' => '0']);
ok('v613: tipi Ürün olmayan stok kartı (palet) ürün olarak seçilemez → 422', $r['kod'] === 422 && pf_say('loading_records', "urun = 'Euro Palet'") === 0);
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Uydurma Ad', 'urun_stok_id' => (string)$O['kart']['Domates (Salkım)'], 'brut_kg' => '10', 'dara_kg' => '0']);
ok('v613: urun_stok_id geçerliyse kayda kartın adı yazılır (istemci metni değil)', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_records', "urun = 'Uydurma Ad'") === 0);
$r = pf_post(['pf_action' => 'tanim_ekle', 'tur' => 'firma', 'ad' => 'YENİ FİRMA']);
ok('eski tanim_ekle işlemi yok (422 Geçersiz işlem; tanım açılmaz)', $r['kod'] === 422 && $mdSay() === $md0);
$r = pf_post(['pf_action' => 'save', 'id' => (string)$yid, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-612', 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'palet_stok_id' => (string)$PALET, 'kasa_stok_id' => '', 'kasa_adeti' => '0', 'brut_kg' => '543', 'dara_kg' => '25']);
ok('Düzelt: kasa boşaltılır → kasa_stok_id NULL, palet aynı', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_pallets', 'id = ? AND palet_stok_id = ? AND kasa_stok_id IS NULL', [$yid, $PALET]) === 1, json_encode(pf_js($r), JSON_UNESCAPED_UNICODE));
$lrid = (int)$db->query('SELECT loading_record_id FROM loading_pallets WHERE id = ' . $yid)->fetchColumn();
$db->prepare('UPDATE loading_records SET urun = ? WHERE id = ?')->execute(['ESKİ SERBEST ÜRÜN', $lrid]);
$r = pf_post(['pf_action' => 'save', 'id' => (string)$yid, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-612', 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'eski serbest ürün', 'palet_stok_id' => (string)$PALET, 'kasa_adeti' => '0', 'brut_kg' => '543', 'dara_kg' => '25']);
ok('v613: Düzelt — değişmeyen eski (listede olmayan) ürün metni aynen korunur', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_records', 'id = ? AND urun = ?', [$lrid, 'ESKİ SERBEST ÜRÜN']) === 1, json_encode(pf_js($r), JSON_UNESCAPED_UNICODE));
$r = pf_post(['pf_action' => 'save', 'id' => (string)$yid, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-612', 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'BAŞKA SERBEST', 'palet_stok_id' => (string)$PALET, 'kasa_adeti' => '0', 'brut_kg' => '543', 'dara_kg' => '25']);
ok('v613: Düzelt — ürünü listede olmayan yeni metne çevirmek 422', $r['kod'] === 422 && pf_say('loading_records', 'id = ? AND urun = ?', [$lrid, 'ESKİ SERBEST ÜRÜN']) === 1);
$db->prepare('UPDATE loading_records SET urun = ? WHERE id = ?')->execute(['DOMATES (SALKIM)', $lrid]);
$db->prepare('UPDATE stok_kartlar SET aktif = 0 WHERE id = ?')->execute([$PALET]);
$r = pf_post(['pf_action' => 'save', 'id' => (string)$yid, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-612', 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'palet_stok_id' => (string)$PALET, 'kasa_adeti' => '0', 'brut_kg' => '600', 'dara_kg' => '25']);
ok('Düzelt: kayıtlı palet kartı sonradan pasif olsa da değişmeyen seçim kabul', (pf_js($r)['ok'] ?? false) === true);
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'palet_stok_id' => (string)$PALET, 'brut_kg' => '10', 'dara_kg' => '0']);
ok('yeni kayıtta pasif palet kartı → 422', $r['kod'] === 422);
$db->prepare('UPDATE stok_kartlar SET aktif = 1 WHERE id = ?')->execute([$PALET]);
$r = pf_post(['pf_action' => 'duplicate', 'id' => (string)$yid]);
$dup = (int)(pf_js($r)['id'] ?? 0);
ok('Çoğalt: yeni kolonlar birebir kopyalanır', $dup > 0 && pf_say('loading_pallets', 'id = ? AND palet_stok_id = ? AND kasa_stok_id IS NULL', [$dup, $PALET]) === 1);
$r = pf_get();
$c = pf_cfg($r);
ok('"Son 3": palet yeni kolondan (Euro Palet recent), müşteri yükleme kaydı metninden', !empty($c['listeler']['palet'][0]['recent']) && ($c['listeler']['palet'][0]['name'] ?? '') === 'EURO PALET' && ($c['listeler']['firma'][0]['name'] ?? '') === 'DENEME GIDA A.Ş.' && !empty($c['listeler']['firma'][0]['recent']));

echo "=== 5) eski satırların gösterimi (ESKİ-TANIM, salt okunur) ===\n";
ok('eski satır: eski tanım adı gösterilir + data-palet-eski=1 + birim dara satırda', preg_match('#<tr data-id="' . $eskiPid . '"[^>]*data-palet-id="0" data-palet-birim="20" data-palet-eski="1" data-kasa-id="0" data-kasa-birim="2" data-kasa-eski="1"#', $r['govde']) === 1 && str_contains($r['govde'], '>ESKİ PALET</td>') && str_contains($r['govde'], '>ESKİ KASA</td>'));
ok('yeni satır: stok kartı adı + birim dara', preg_match('#<tr data-id="' . $yid . '"[^>]*data-palet-id="' . $PALET . '" data-palet-birim="25" data-palet-eski="0"#', $r['govde']) === 1);
$r = pf_post(['pf_action' => 'save', 'id' => (string)$eskiPid, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-ESKI', 'firma' => 'ESKİ MÜŞTERİ', 'urun' => 'ESKİ ÜRÜN', 'palet_stok_id' => '', 'kasa_stok_id' => '', 'kasa_adeti' => '6', 'brut_kg' => '300', 'dara_kg' => '32']);
ok('eski satır Düzelt (palet/kasa değişmedi): eski id\'ler yerinde, yeni kolon NULL', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_pallets', 'id = ? AND palet_tipi_id = ? AND kasa_cinsi_id = ? AND palet_stok_id IS NULL AND kasa_stok_id IS NULL AND kasa_adeti = 6', [$eskiPid, $eskiPalet, $eskiKasa]) === 1 && (pf_js($r)['row']['palet_adi'] ?? '') === 'ESKİ PALET');
$r = pf_post(['pf_action' => 'save', 'id' => (string)$eskiPid, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-ESKI', 'firma' => 'ESKİ MÜŞTERİ', 'urun' => 'ESKİ ÜRÜN', 'palet_stok_id' => (string)$PALET, 'kasa_stok_id' => '', 'kasa_adeti' => '6', 'brut_kg' => '300', 'dara_kg' => '35']);
ok('eski satıra yeni palet seçilir: palet_stok_id yazılır, eski palet_tipi_id DEĞİŞMEZ, ad stok kartından', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_pallets', 'id = ? AND palet_tipi_id = ? AND palet_stok_id = ?', [$eskiPid, $eskiPalet, $PALET]) === 1 && (pf_js($r)['row']['palet_adi'] ?? '') === 'EURO PALET' && (pf_js($r)['row']['kasa_adi'] ?? '') === 'ESKİ KASA');
ok('tüm işlemler boyunca material_definitions\'a satır eklenmedi', $mdSay() === $md0);

echo "=== 6) Hızlı ekle izin kapısı + müstahsil tipi geri düşüşü ===\n";
$r = pf_get([], ['admin' => false, 'perms' => ['muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.create']]);
ok('cari/stok oluşturma izni olmayan kullanıcı: sayfa açılır, Hızlı ekle penceresi HİÇ basılmaz, yönetici notu yok', $r['kod'] === 200 && pf_uyari_yok($r) && !str_contains($r['govde'], 'id="hkModal"') && !str_contains($r['govde'], 'id="pfSemaNot"'), (string)$r['hata']);
$r = pf_get([], ['admin' => false, 'perms' => ['muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.create', 'hizli_kart.create']]);
ok('yalnız "Hızlı Kart Ekle" (hizli_kart.create) izni: pencere basılır (ortak kapı hizli_kart_izin)', $r['kod'] === 200 && pf_uyari_yok($r) && substr_count($r['govde'], 'id="hkModal"') === 1, (string)$r['hata']);
$db->exec("UPDATE cari_tanimlar SET aktif = 0 WHERE tur = 'tip' AND kod = 'mustahsil'");
ok('mustahsil tipi pasifse yeni müstahsil kartı tipi tedarikci', (pf_cfg(pf_get())['mustahsilTip'] ?? '') === 'tedarikci');
$db->exec("UPDATE cari_tanimlar SET aktif = 1 WHERE tur = 'tip' AND kod = 'mustahsil'");

echo "=== 7) eski tablo YOKKEN (karantina sonrası) ===\n";
$db->exec('DROP TABLE material_definitions');
$r = pf_get();
$c = pf_cfg($r);
ok('eski tablo yokken sayfa render olur, uyarı yok, öneriler yine dolu', $r['kod'] === 200 && pf_uyari_yok($r) && pf_adlar($c['listeler']['palet'] ?? []) === ['EURO PALET'] && in_array('DENEME GIDA A.Ş.', pf_adlar($c['listeler']['firma'] ?? []), true), (string)$r['hata']);
ok('eski satır kırılmaz: yeni kolonu olan palet adı stok kartından, eski kasa adı boş', preg_match('#<tr data-id="' . $eskiPid . '"[^>]*data-palet-id="' . $PALET . '"[^>]*data-kasa-id="0" data-kasa-birim="0" data-kasa-eski="0"#', $r['govde']) === 1);
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Örnek İhracat Ltd.', 'urun' => 'Domates (Salkım)', 'palet_stok_id' => (string)$PALET, 'kasa_stok_id' => (string)$KASA, 'kasa_adeti' => '10', 'brut_kg' => '100', 'dara_kg' => '43']);
ok('eski tablo yokken kayıt yapılır (yeni kolonlara)', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_pallets', 'id = ? AND palet_stok_id = ? AND kasa_stok_id = ?', [(int)(pf_js($r)['id'] ?? 0), $PALET, $KASA]) === 1, json_encode(pf_js($r), JSON_UNESCAPED_UNICODE));
$r = pf_post(['pf_action' => 'save', 'id' => (string)$eskiPid, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'P-ESKI', 'firma' => 'ESKİ MÜŞTERİ', 'urun' => 'ESKİ ÜRÜN', 'palet_stok_id' => (string)$PALET, 'kasa_stok_id' => '', 'kasa_adeti' => '6', 'brut_kg' => '300', 'dara_kg' => '35']);
ok('eski tablo yokken eski satır Düzelt çalışır', (pf_js($r)['ok'] ?? false) === true);

echo "=== 8) stok ek şeması yokken (v611 öncesi stok_kartlar) ===\n";
stok_t_eski_kart_semasi($db);
$r = pf_get();
$c = pf_cfg($r);
ok('ek şema yokken sayfa render; palet/kasa pasif + yönetici notu; listeler boş', $r['kod'] === 200 && pf_uyari_yok($r) && ($c['ambalajAktif'] ?? null) === false && preg_match('/name="palet"[^>]*disabled/', $r['govde']) === 1 && str_contains($r['govde'], 'id="pfSemaNot"') && ($c['listeler']['palet'] ?? ['x']) === [] && ($c['listeler']['kasa'] ?? ['x']) === [], (string)$r['hata']);
ok('ek şema yokken ürün önerileri yine stok kartlarından (diğer alanlar çalışır)', in_array('DOMATES (SALKIM)', pf_adlar($c['listeler']['urun'] ?? []), true));
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'kasa_adeti' => '3', 'brut_kg' => '90', 'dara_kg' => '0']);
ok('ek şema yokken kayıt yapılır; palet/kasa yazılmaz', (pf_js($r)['ok'] ?? false) === true && pf_say('loading_pallets', 'id = ? AND palet_stok_id IS NULL AND kasa_stok_id IS NULL', [(int)(pf_js($r)['id'] ?? 0)]) === 1);
$r = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'X', 'urun' => 'Y', 'brut_kg' => '10', 'dara_kg' => '0', 'kasa_stok_id' => (string)$KASA]);
ok('ek şema yokken kasa id gönderilirse 422 (sessiz yazım yok)', $r['kod'] === 422);

echo "=== 9) SEBO'dan gelen paletlerde İşlem / İşlem Tarihi / Kullanıcı SEBO kaydından ===\n";
$db->exec('CREATE TABLE sebo_palet_fisleri (id INTEGER PRIMARY KEY AUTOINCREMENT, sebo_ref INTEGER NOT NULL, belge_no INTEGER NULL, plt_dara REAL NULL, yukleme_ref INTEGER NULL, trn_sube_ref INTEGER NULL, user_name TEXT NOT NULL DEFAULT \'\', user_act TEXT NOT NULL DEFAULT \'\', user_time TEXT NULL)');
$db->exec('CREATE TABLE sebo_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT NOT NULL, sebo_anahtar TEXT NOT NULL, ad TEXT NOT NULL DEFAULT \'\')');
$db->exec('CREATE TABLE sebo_palet_bag_satir (id INTEGER PRIMARY KEY AUTOINCREMENT, sebo_detay_ref INTEGER NOT NULL, sebo_ref INTEGER NOT NULL, loading_pallet_id INTEGER NOT NULL, amb_dara REAL NULL, sira INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE sebo_esleme (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT NOT NULL, sebo_anahtar TEXT NOT NULL, yerel_tablo TEXT NOT NULL, yerel_id INTEGER NOT NULL, birincil INTEGER NOT NULL DEFAULT 0)');
$db->exec("INSERT INTO users (username, display_name) VALUES ('operator1', 'Operatör Bir')");
$opId = (int)$db->lastInsertId();
$yeniPalet = static function () use ($db): int {
    $db->prepare("INSERT INTO loading_records (type, tarih, firma, parti_no, urun) VALUES ('yukleme', ?, 'SEBO MÜŞTERİ', 'SP-1', 'DOMATES (SALKIM)')")->execute([date('Y-m-d')]);
    $rid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO loading_pallets (loading_record_id, kasa_adeti, brut_kg, dara_kg, net_kg) VALUES (?, 5, 100, 10, 90)")->execute([$rid]);
    return (int)$db->lastInsertId();
};
$sp1 = $yeniPalet(); $sp2 = $yeniPalet(); $sp3 = $yeniPalet();
$db->exec("INSERT INTO sebo_palet_fisleri (sebo_ref, belge_no, plt_dara, yukleme_ref, trn_sube_ref, user_name, user_act, user_time) VALUES (9001, 12779, 25, 4501, 3, 'SEBOKUL1  ', 'Eklendi   ', '2026-12-01 09:15:00'), (9002, 12780, NULL, NULL, 7, 'OPR1', 'Düzeltildi', '2026-12-02 10:30:00'), (9003, 12781, 18.5, NULL, NULL, 'SEBOKUL1', 'Eklendi', '2026-12-03 08:00:00')");
$db->prepare('INSERT INTO sebo_palet_bag_satir (sebo_detay_ref, sebo_ref, loading_pallet_id, amb_dara) VALUES (1, 9001, ?, 0.34), (2, 9002, ?, NULL), (3, 9003, ?, 1.2)')->execute([$sp1, $sp2, $sp3]);
$db->exec("INSERT INTO sebo_kartlar (tur, sebo_anahtar, ad) VALUES ('sube', '3', 'MERKEZ DEPO'), ('cari', '7', 'BAŞKA KART')");
$db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('kullanici', 'OPR1', 'users', ?, 1)")->execute([$opId]);
// Eşleyicinin yazdığı kayıt (oturumsuz, başka eylem adı) sayfayı etkilemez; sp3'te bizde SEBO'dan sonra yapılmış bir Düzelt var
$db->prepare("INSERT INTO audit_log (user_id, action, module, record_id, new_values, created_at) VALUES (NULL, 'sebo_ekle', 'palet_fisleri', ?, '{}', '2026-12-01 09:16:00'), (1, 'update', 'palet_fisleri', ?, '{}', '2026-12-04 12:00:00')")->execute([$sp1, $sp3]);
$hucre = static function (string $html, int $pid, string $kol): ?string {
    if (!preg_match('#<tr[^>]*data-id="' . $pid . '"[^>]*>(.*?)</tr>#s', $html, $m)) return null;
    return preg_match('#data-col="' . $kol . '" data-value="([^"]*)"#', $m[1], $h) ? html_entity_decode($h[1], ENT_QUOTES, 'UTF-8') : null;
};
$r = pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day'))]);
ok('liste render, uyarı yok', $r['kod'] === 200 && pf_uyari_yok($r), (string)$r['hata']);
ok('SEBO paleti: İşlem = SEBO USER_ACT, tarih = USER_TIME, kullanıcı eşlenmemişse SEBO adı', $hucre($r['govde'], $sp1, 'islem') === 'Eklendi' && $hucre($r['govde'], $sp1, 'islem_zaman') === '01.12.2026 09:15' && $hucre($r['govde'], $sp1, 'kullanici') === 'SEBOKUL1',
    json_encode([$hucre($r['govde'], $sp1, 'islem'), $hucre($r['govde'], $sp1, 'islem_zaman'), $hucre($r['govde'], $sp1, 'kullanici')], JSON_UNESCAPED_UNICODE));
ok('SEBO kullanıcısı bizde eşlenmişse bizdeki kullanıcı adı yazılır', $hucre($r['govde'], $sp2, 'islem') === 'Düzeltildi' && $hucre($r['govde'], $sp2, 'kullanici') === 'Operatör Bir');
ok('bizde SEBO\'dan sonra yapılmış Düzelt varsa o gösterilir', $hucre($r['govde'], $sp3, 'islem') === 'Düzeltildi' && $hucre($r['govde'], $sp3, 'islem_zaman') === '04.12.2026 12:00');
ok('SEBO bağı olmayan palet etkilenmez (audit_log bilgisi aynen)', $hucre($r['govde'], $yid, 'islem') === 'Düzeltildi' && $hucre($r['govde'], $yid, 'kullanici') !== 'SEBOKUL1');
echo "=== 10) v674/v685: SEBO sütunları (Belge No = SEBO belge no, Ref, Plt.Dara, Ürün, Amb.Dara, T.Şube, Yük.Ref) ===\n";
ok('başlıklar: Belge No (SEBO) · Ref · Plt.Dara · Ürün · Amb.Dara · T.Şube · Yük.Ref · Açıklama-1/2; ayrı SEBO Belge No sütunu yok', (static function (string $h): bool {
    if (str_contains($h, 'data-col="sebo_belge_no"') || !preg_match('#<th data-col="belge_no"[^>]*>Belge No</th>#', $h)) return false;
    foreach (['sebo_ref">Ref', 'plt_dara">Palet Darası', 'urun">Ürün', 'amb_dara">Kasa Darası', 'trn_sube">Transfer Deposu', 'yukleme_ref">Yükleme Ref', 'aciklama1">Açıklama-1', 'aciklama2">Açıklama-2'] as $x) if (!str_contains($h, '<th data-col="' . $x . '</th>')) return false;
    return true;
})($r['govde']));
ok('SEBO paleti: belge no (SEBO), ref, plt.dara, amb.dara, yük.ref, ürün', $hucre($r['govde'], $sp1, 'belge_no') === '12779' && $hucre($r['govde'], $sp1, 'sebo_ref') === '9001' && (float)$hucre($r['govde'], $sp1, 'plt_dara') === 25.0
    && (float)$hucre($r['govde'], $sp1, 'amb_dara') === 0.34 && $hucre($r['govde'], $sp1, 'yukleme_ref') === '4501' && $hucre($r['govde'], $sp1, 'urun') === 'DOMATES (SALKIM)');
ok('Plt.Dara / Amb.Dara iki haneli gösterilir', preg_match('#data-col="plt_dara"[^>]*>25,00<#', $r['govde']) === 1 && preg_match('#data-col="amb_dara"[^>]*>0,34<#', $r['govde']) === 1);
ok('T.Şube = SEBO şube kartı adı; kart yoksa SEBO numarası; boşsa boş', $hucre($r['govde'], $sp1, 'trn_sube') === 'MERKEZ DEPO' && $hucre($r['govde'], $sp2, 'trn_sube') === '7' && $hucre($r['govde'], $sp3, 'trn_sube') === '');
ok('boş SEBO alanları boş kalır (Plt.Dara / Amb.Dara / Yük.Ref)', $hucre($r['govde'], $sp2, 'plt_dara') === '' && $hucre($r['govde'], $sp2, 'amb_dara') === '' && $hucre($r['govde'], $sp2, 'yukleme_ref') === '');
ok('bizde Düzelt yapılmış SEBO paletinde de SEBO alanları dolu', $hucre($r['govde'], $sp3, 'belge_no') === '12781' && (float)$hucre($r['govde'], $sp3, 'plt_dara') === 18.5);
ok('SEBO bağı olmayan paletin SEBO sütunları boş; Belge No "bekliyor" uyarı rengiyle', $hucre($r['govde'], $yid, 'belge_no') === ''
    && preg_match('#<tr[^>]*data-id="' . $yid . '"[^>]*>\s*<td class="pf-cell pf-bekliyor" data-col="belge_no" data-value="" title="İç kayıt no: \d+">bekliyor</td>#u', $r['govde']) === 1 && $hucre($r['govde'], $yid, 'sebo_ref') === '' && $hucre($r['govde'], $yid, 'trn_sube') === '');
ok('arama metninde SEBO belge no var', preg_match('#<tr[^>]*data-id="' . $sp1 . '"[^>]*data-search="[^"]*12779#', $r['govde']) === 1);
$rx = pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day')), 'export' => 'csv']);
ok('CSV: yeni sütun başlıkları + SEBO değerleri', $rx['kod'] === 200 && str_contains($rx['govde'], 'Açıklama-1;Açıklama-2;İşlem;"İşlem Tarihi";Kullanıcı;Depo;Ref;"Palet Darası";"Kasa Darası";"Transfer Deposu";"Yükleme Ref"') && str_contains($rx['govde'], ';9001;25,00;0,34;"MERKEZ DEPO";4501')
    && (bool)preg_match('/^\x{FEFF}?"Belge No";/u', (string)$rx['govde']) && (bool)preg_match('/\n12779;/', (string)$rx['govde']) && str_contains((string)$rx['govde'], "\nbekliyor;"), mb_substr((string)$rx['govde'], 0, 400));
$rj = pf_post(['pf_action' => 'save', 'id' => (string)$sp2, 'tam' => '1', 'tarih' => date('Y-m-d'), 'parti_no' => 'SP-1', 'firma' => 'SEBO MÜŞTERİ', 'urun' => 'Domates (Salkım)', 'kasa_stok_id' => '', 'palet_stok_id' => '', 'kasa_adeti' => '5', 'brut_kg' => '100', 'dara_kg' => '10']);
$js = pf_js($rj);
ok('satır yanıtı (JSON) SEBO alanlarını taşır; belge_no = SEBO belge no', ($js['row']['belge_no'] ?? '') === '12780' && ($js['row']['sebo_belge_no'] ?? '') === '12780' && ($js['row']['sebo_ref'] ?? '') === '9002' && ($js['row']['trn_sube'] ?? '') === '7' && array_key_exists('plt_dara', $js['row'] ?? []));
ok('SEBO paletinde bizde Düzelt yapılınca satır yanıtı Düzeltildi + bizim kullanıcıyı gösterir', ($js['ok'] ?? false) === true && ($js['row']['islem'] ?? '') === 'Düzeltildi' && ($js['row']['kullanici'] ?? '') !== 'Operatör Bir', json_encode($js, JSON_UNESCAPED_UNICODE));
echo "=== 10b) v685: yeni fişte Belge No = SEBO'daki son numara + 1 (yalnız tahmin, kayda yazılmaz) ===\n";
$db->exec('ALTER TABLE sebo_palet_fisleri ADD COLUMN sube_ref INTEGER NULL');
$db->exec('ALTER TABLE sebo_palet_fisleri ADD COLUMN silindi INTEGER NOT NULL DEFAULT 0');
$db->exec('UPDATE sebo_palet_fisleri SET sube_ref = 1');
// transfer fişi (T.Şube dolu) ve SEBO'da silinmiş fiş en büyük numarayı belirlemez
$db->exec("INSERT INTO sebo_palet_fisleri (sebo_ref, belge_no, sube_ref, trn_sube_ref, silindi) VALUES (9010, 13000, 1, 5, 0), (9011, 14000, 1, NULL, 1)");
$r = pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day'))]);
$c = pf_cfg($r);
ok('pencere: yeni fiş Belge No "tahmini <şubenin son SEBO no + 1>" (transfer ve silinen sayılmaz)', ($c['sonrakiBelge'] ?? '') === 'tahmini 12782' && str_contains($r['govde'], 'id="pfBelgeNo" value="tahmini 12782"'), json_encode($c['sonrakiBelge'] ?? null));
$oncekiMax = (int)$db->query('SELECT MAX(id) FROM loading_records')->fetchColumn();
$rc = pf_post(['pf_action' => 'create', 'tarih' => date('Y-m-d'), 'firma' => 'Deneme Gıda A.Ş.', 'urun' => 'Domates (Salkım)', 'kasa_adeti' => '3', 'brut_kg' => '90', 'dara_kg' => '0']);
$jc = pf_js($rc);
ok('kayıt sonrası: yeni fişin Belge No boş (SEBO verince gelir), sıradaki tahmin aynı şubeden; bizim sayaç tahmine yazılmaz', ($jc['ok'] ?? false) === true && ($jc['row']['belge_no'] ?? 'x') === '' && ($jc['next_belge'] ?? '') === 'tahmini 12782'
    && (int)($jc['row']['loading_record_id'] ?? 0) === $oncekiMax + 1, json_encode($jc, JSON_UNESCAPED_UNICODE));
$db->exec("INSERT INTO sebo_palet_fisleri (sebo_ref, belge_no, sube_ref, trn_sube_ref, silindi) VALUES (9012, 50, 2, NULL, 0)");
$c = pf_cfg(pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day'))]));
ok('birden çok SEBO şubesi var ve aktif depo eşlenmemişse tahmin yapılmaz: "bekliyor"', ($c['sonrakiBelge'] ?? '') === 'bekliyor', json_encode($c['sonrakiBelge'] ?? null));
$depoId = (int)$db->query("SELECT id FROM depolar WHERE ad = 'Merkez Depo'")->fetchColumn();
if ($depoId <= 0) { $db->exec("INSERT INTO depolar (kod, ad, ad_anahtar, created_at) VALUES ('MRK', 'Merkez Depo', 'MERKEZ DEPO', '2026-12-01 00:00:00')"); $depoId = (int)$db->lastInsertId(); }
$db->exec('ALTER TABLE sebo_kartlar ADD COLUMN sebo_ref INTEGER NULL');
$db->exec('ALTER TABLE sebo_kartlar ADD COLUMN silindi INTEGER NOT NULL DEFAULT 0');
$db->exec("INSERT INTO sebo_kartlar (tur, sebo_anahtar, ad, sebo_ref) VALUES ('sube', '2', 'İKİNCİ ŞUBE', 2)");
$db->prepare("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('sube', '2', 'depolar', ?, 1)")->execute([$depoId]);
$c = pf_cfg(pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day'))]));
ok('aktif depo SEBO şubesine eşliyse tahmin o şubenin son numarasından (diğer şubenin numarası karışmaz)', ($c['sonrakiBelge'] ?? '') === 'tahmini 51', json_encode($c['sonrakiBelge'] ?? null));
$db->exec("UPDATE sebo_esleme SET yerel_id = 999999 WHERE tur = 'sube'");
$c = pf_cfg(pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day'))]));
ok('şube eşlemesi kurulu ama aktif depo eşlenmemişse tahmin yok: "bekliyor" (başka şubenin numarası verilmez)', ($c['sonrakiBelge'] ?? '') === 'bekliyor', json_encode($c['sonrakiBelge'] ?? null));
$db->exec("CREATE TABLE sebo_gonderim_ayar (anahtar TEXT PRIMARY KEY, deger TEXT NOT NULL DEFAULT '')");
$db->exec("INSERT INTO sebo_gonderim_ayar (anahtar, deger) VALUES ('belge_kapsam', 'tum')");
$c = pf_cfg(pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day'))]));
ok('SEBO Gönderim ayarı "tüm fişler" ise tahmin şubesiz en büyük numaradan (silinen sayılmaz; yazıcının belge_max_tum kuralı)', ($c['sonrakiBelge'] ?? '') === 'tahmini 13001', json_encode($c['sonrakiBelge'] ?? null));
$db->exec('DROP TABLE sebo_gonderim_ayar');
$db->exec("DELETE FROM sebo_esleme WHERE tur = 'sube'");
$db->exec('DELETE FROM sebo_palet_fisleri WHERE sebo_ref IN (9010, 9011, 9012)');
$js6 = (string)file_get_contents($ROOT . '/assets/palet-fisleri.js');
ok('istemci: Belge No boşsa "bekliyor" + uyarı sınıfı; mesajlar bizim sayacı numara diye göstermez', str_contains($js6, "belge_no: [r.belge_no || '', r.belge_no || 'bekliyor']") && str_contains($js6, "col === 'belge_no' && !raw ? ' pf-bekliyor'")
    && str_contains($js6, "td.classList.toggle('pf-bekliyor', !d[0])") && !str_contains($js6, 'sebo_belge_no') && str_contains((string)file_get_contents($ROOT . '/assets/palet-fisleri.css'), '.pf-bekliyor{color:var(--pf-warn)'));
$db->exec('DROP TABLE sebo_palet_bag_satir');
$r = pf_get(['baslangic' => date('Y-m-d', strtotime('-1 day'))]);
ok('SEBO tabloları yokken liste yine çalışır, sütunlar boş', $r['kod'] === 200 && pf_uyari_yok($r) && $hucre($r['govde'], $sp1, 'islem') === '', (string)$r['hata']);

$g6 = $r['govde']; $css6 = (string)file_get_contents($ROOT . '/assets/palet-fisleri.css');
ok('v684: sayfa yüksekliği ilk çizimden önce verilir (section açılışının hemen ardında, tablodan önce satır içi betik); masaüstü CSS varsayılanı 100dvh-24px', (static function (string $g, string $css): bool {
    $a = strpos($g, '<section class="pf-page" id="pfPage"'); $b = strpos($g, "document.getElementById('pfPage')"); $t = strpos($g, 'id="pfTableWrap"');
    return $a !== false && $b !== false && $t !== false && $a < $b && $b < $t && str_contains($g, 'window.innerHeight-t-12')
        && (bool)preg_match('/@media\(min-width:901px\)\{\.pf-page\{height:calc\(100dvh - 24px\)\}\}/', $css);
})($g6, $css6));
ok('v685: Palet Fişi penceresi kartları alt alta — Genel · Palet ve Ambalaj (Palet + Kasa Ambalaj tek satır) · Ürün · Tartım (v704: Kasa Adeti, Brüt KG solunda) · Analiz ve Açıklama; yan yana satır kalktı', (function (string $g, string $css): bool {
    $sira = ['pf-card-genel', 'pf-card-ambalaj', 'pf-card-urun', 'pf-card-tartim', 'pf-card-not']; $onceki = -1;
    foreach ($sira as $k) { $i = strpos($g, 'class="card mk-card ' . $k); if ($i === false || $i < $onceki) return false; $onceki = $i; }
    $amb = substr($g, strpos($g, 'pf-card-ambalaj'), strpos($g, 'pf-card-urun') - strpos($g, 'pf-card-ambalaj'));
    $urn = substr($g, strpos($g, 'pf-card-urun'), strpos($g, 'pf-card-tartim') - strpos($g, 'pf-card-urun'));
    return !str_contains($g, 'pf-cards-row"') && str_contains($amb, 'name="palet"') && str_contains($amb, 'name="kasa"') && !str_contains($amb, 'name="urun"')
        && str_contains($urn, 'name="urun"') && !str_contains($urn, 'name="kasa_adeti"') && str_contains($css, '.pf-g-urun')
        && strpos($g, 'name="kasa_adeti"', strpos($g, 'pf-card-tartim')) < strpos($g, 'name="brut_kg"');
})((string)file_get_contents($ROOT . '/palet_fisleri.php'), (string)file_get_contents($ROOT . '/assets/palet-fisleri.css')));
ok('v685: Parti No geçmiş parti listesi önermez (açılır kutu yok, sunucu listeyi hazırlamaz)', (function (string $g, string $js): bool {
    return (bool)preg_match('/<input name="parti_no" maxlength="100"/', $g) && !str_contains($g, 'data-cb="parti"') && !str_contains($g, "'parti'     =>") && !str_contains($g, 'GROUP BY parti_no ORDER BY MAX(id)') && !str_contains($js, 'L().parti');
})((string)file_get_contents($ROOT . '/palet_fisleri.php'), (string)file_get_contents($ROOT . '/assets/palet-fisleri.js')));
ok('v684: Mal Kabul Fişleri (kantar.php, aynı .pf-page) da ilk boyu çizimden önce alır', (function (string $k): bool { $a = strpos($k, 'id="kfPage"'); $b = strpos($k, "pf_sayfa_ilk_boy('kfPage')"); return $a !== false && $b !== false && $a < $b; })((string)file_get_contents($ROOT . '/kantar.php')));
ok('v681: özet kartları ve alt satır tablodan önce yazılır, CSS order ile altta (yüklenirken zıplamaz)', strpos($g6, 'class="pf-bottom') !== false && strpos($g6, 'class="pf-bottom') < strpos($g6, 'id="pfTableWrap"')
    && strpos($g6, 'class="pf-foot') < strpos($g6, 'id="pfTableWrap"') && str_contains($css6, '.pf-page>.pf-table-wrap{order:1}') && str_contains($css6, '.pf-page>.pf-bottom{order:2}'));
siparis_test_bitir();
