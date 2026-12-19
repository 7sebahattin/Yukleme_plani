<?php
// =========================================================
// scripts/mail_v2_sema_smoke.php — Mail Merkezi Webmail (v2) şeması (config/mail_v2_sema.php)
//   php scripts/mail_v2_sema_smoke.php   → çıkış kodu 0 = tüm testler geçti
// Bellek içi SQLite (MAIL_TEST_MYSQL_DSN verilirse gerçek MySQL). Canlı DB'ye HİÇ dokunmaz.
// Denetler: önkoşul, idempotent migrate (GERÇEK mail_v2_migrate akışı), mail_v2_hazir önce/sonra,
// sahip ataması (ekleyen → yönetici → ilk kullanıcı), eski INSERT'lerin bozulmaması, statik DDL kuralları
// (ROW_FORMAT=DYNAMIC, indeks ≤ 767 bayt), şemanın yalnız migrate.php'den kurulması.
// =========================================================
require_once __DIR__ . '/_mail_test_lib.php';
require_once $ROOT . '/config/mail_v2_sema.php';

$db = db();
mail_test_diger_tablolar($db);
$mysql = mail_test_mysql();

echo "=== 1. Önkoşul: temel mail tabloları yokken ===\n";
ok('temel tablolar yokken mail_v2_hazir=false', mail_v2_hazir($db) === false);
$r = mail_v2_migrate($db);
ok('temel tablolar yokken migrate TEK hata satırı döner, hiçbir şey kurmaz', count($r) === 1 && $r[0]['durum'] === 'hata'
    && str_contains($r[0]['mesaj'], 'Mail Merkezi — Tablolar') && !mail_tablo_var($db, 'mail_folders'));
$bos = new PDO('sqlite::memory:');
$bos->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
ok('boş veritabanında mail_v2_hazir istisna atmaz → false', mail_v2_hazir($bos) === false);

echo "\n=== 2. Temel şema var, v2 yok (eski kurulum) ===\n";
mail_test_sema_kur($db);
ok('temel mail şeması hazır', mail_sema_hazir($db) === true);
ok('v2 kurulmadan mail_v2_hazir=false', mail_v2_hazir($db) === false);
ok('v2 kurulmadan mail_v2_kolon_var=false', mail_v2_kolon_var($db, 'mail_accounts', 'owner_user_id') === false);
// rol tabloları: kullanıcı 2 aktif yönetici (is_admin() ile aynı kaynak: user_roles ⨝ roles.slug='admin')
if ($mysql) { $db->exec('DROP TABLE IF EXISTS user_roles'); $db->exec('DROP TABLE IF EXISTS roles'); }
$db->exec('CREATE TABLE roles (id INT PRIMARY KEY, slug VARCHAR(40))');
$db->exec('CREATE TABLE user_roles (user_id INT, role_id INT)');
$db->exec("INSERT INTO roles (id, slug) VALUES (1, 'admin'), (2, 'operator')");
$db->exec('INSERT INTO user_roles (user_id, role_id) VALUES (3, 2), (2, 1)');
$hesapEkle = function (string $email, ?int $ekleyen) use ($db): int {
    $st = $db->prepare('INSERT INTO mail_accounts (label, email, imap_host, imap_user, smtp_host, smtp_user, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?)');   // eski (v1) INSERT: v2 kolonu yok
    $st->execute(['H', $email, 'imap.ornek.test', 'u', 'smtp.ornek.test', 'u', $ekleyen]);
    return (int)$db->lastInsertId();
};
$hA = $hesapEkle('a@ornek.test', 3);
$hB = $hesapEkle('b@ornek.test', null);

echo "\n=== 3. İlk migrate (gerçek akış) ===\n";
$r = mail_test_v2_kur($db);
$say = fn(array $r, string $d) => count(array_filter($r, fn($x) => $x['durum'] === $d));
$kolonSay = array_sum(array_map('count', mail_v2_kolonlar()));
$beklenen = count(mail_v2_tablolar()) + $kolonSay + count(mail_v2_indeksler()) + 1;
ok("rapor satır sayısı = tablo + kolon + indeks + sahip ($beklenen)", count($r) === $beklenen, (string)count($r));
ok('hata yok', $say($r, 'hata') === 0, json_encode(array_values(array_filter($r, fn($x) => $x['durum'] === 'hata')), JSON_UNESCAPED_UNICODE));
ok('2 tablo + tüm kolonlar + indeksler oluşturuldu', $say($r, 'olusturuldu') === $beklenen - 1, (string)$say($r, 'olusturuldu'));
ok('sahip adımı "guncellendi" (ekleyene 1, yöneticiye 1)', $say($r, 'guncellendi') === 1
    && (function () use ($r) { foreach ($r as $x) if ($x['durum'] === 'guncellendi') return str_contains($x['mesaj'], '1 hesap ekleyenine') && str_contains($x['mesaj'], 'yöneticiye (#2)'); return false; })());
ok('artık mail_v2_hazir=true', mail_v2_hazir($db) === true);
ok('temel şema hâlâ hazır (OGL/Frugro "Mailden al" etkilenmez)', mail_sema_hazir($db) === true);
foreach (mail_v2_kolonlar() as $t => $kl) foreach (array_keys($kl) as $k) {
    if (!mail_v2_kolon_var($db, $t, $k)) ok("kolon var: $t.$k", false);
}
ok('tüm yeni kolonlar okunabiliyor', true);
foreach (mail_v2_indeksler() as $ix => [$t]) ok("indeks var: $t › $ix", mail_v2_indeks_var($db, $t, $ix));
ok('sahip: ekleyeni olan hesap → ekleyen (#3)', (int)$db->query("SELECT owner_user_id FROM mail_accounts WHERE id = $hA")->fetchColumn() === 3);
ok('sahip: ekleyeni olmayan hesap → en küçük id\'li aktif yönetici (#2)', (int)$db->query("SELECT owner_user_id FROM mail_accounts WHERE id = $hB")->fetchColumn() === 2);
ok('varsayılanlar: siparis_tara=0, imza NULL', $db->query("SELECT siparis_tara FROM mail_accounts WHERE id = $hA")->fetchColumn() == 0
    && $db->query("SELECT signature FROM mail_accounts WHERE id = $hA")->fetchColumn() === null);
ok('mail_account_users tablosu SİLİNMEDİ', mail_tablo_var($db, 'mail_account_users'));

echo "\n=== 4. İkinci migrate: idempotent ===\n";
$r2 = mail_test_v2_kur($db);
ok('ikinci koşuda hepsi "var" (hiçbir şey yeniden kurulmaz)', count($r2) === $beklenen && $say($r2, 'var') === $beklenen, json_encode(array_column($r2, 'durum')));
ok('sahipler değişmedi', (int)$db->query("SELECT owner_user_id FROM mail_accounts WHERE id = $hB")->fetchColumn() === 2);

echo "\n=== 5. Eski INSERT'ler bozulmaz + yeni tablolar ===\n";
$hC = $hesapEkle('c@ornek.test', null);
ok('v1 INSERT v2 kolonlarıyla çalışır (owner NULL, siparis_tara 0)', $db->query("SELECT owner_user_id FROM mail_accounts WHERE id = $hC")->fetchColumn() === null);
$db->exec("INSERT INTO mail_messages (account_id, folder, uidvalidity, uid, message_id_hash, received_at) VALUES ($hA, 'INBOX', 1, 1, '" . sha1('m1') . "', '2026-12-01 10:00:00')");
ok('v1 mail_messages INSERT: deleted_at NULL, flagged 0', $db->query('SELECT deleted_at FROM mail_messages')->fetchColumn() === null && $db->query('SELECT flagged FROM mail_messages')->fetchColumn() == 0);
$db->exec("INSERT INTO mail_outbox (account_id, idempotency_key, to_addr, subject) VALUES ($hA, 'k1', 'x@ornek.test', 'Konu')");
$oid = (int)$db->lastInsertId();
ok('v1 mail_outbox INSERT: to_addrs/kind NULL', $db->query("SELECT kind FROM mail_outbox WHERE id = $oid")->fetchColumn() === null);
$db->prepare('INSERT INTO mail_outbox_ekler (outbox_id, dosya_adi, mime, boyut) VALUES (?, ?, ?, ?)')->execute([$oid, 'a.pdf', 'application/pdf', 10]);
ok('mail_outbox_ekler INSERT çalışır', (int)$db->query('SELECT COUNT(*) FROM mail_outbox_ekler')->fetchColumn() === 1);
$kl = $db->prepare('INSERT INTO mail_folders (account_id, name, name_hash, role) VALUES (?, ?, ?, ?)');
$kl->execute([$hA, 'Arşiv', mail_v2_klasor_hash('Arşiv'), 'archive']);
$kl->execute([$hA, 'arşiv', mail_v2_klasor_hash('arşiv'), 'custom']);
ok('klasör adı harf duyarlı benzersiz (Arşiv / arşiv ikisi de kaydedilir)', (int)$db->query('SELECT COUNT(*) FROM mail_folders')->fetchColumn() === 2);
$cift = false;
try { $kl->execute([$hA, 'Arşiv', mail_v2_klasor_hash('Arşiv'), 'custom']); } catch (PDOException $e) { $cift = true; }
ok('aynı hesapta aynı klasör adı ikinci kez eklenemez (UNIQUE account_id+name_hash)', $cift);
ok('varsayılan rol custom, sync_enabled 1', $db->query("SELECT role FROM mail_folders WHERE name_hash = '" . sha1('arşiv') . "'")->fetchColumn() === 'custom'
    && $db->query('SELECT MIN(sync_enabled) FROM mail_folders')->fetchColumn() == 1);

echo "\n=== 6. Sahip yedeği: yönetici yoksa ilk kullanıcı ===\n";
$db->exec('DELETE FROM user_roles');
ok('yönetici yok → yedek sahip ilk kullanıcı (#1)', mail_v2_yedek_sahip($db) === [1, 'ilk_kullanici']);
$r3 = mail_test_v2_kur($db);
ok('3. koşu: yeni sahipsiz hesap ilk kullanıcıya atanır, rapor bunu söyler', (int)$db->query("SELECT owner_user_id FROM mail_accounts WHERE id = $hC")->fetchColumn() === 1
    && $say($r3, 'guncellendi') === 1 && $say($r3, 'olusturuldu') === 0);
ok('durum: sahipsiz hesap kalmadı (veri satırı ✓)', mail_v2_sahipsiz_sayi($db) === 0 && array_slice(mail_v2_durum($db), -1)[0]['ok'] === true);
ok('durum satırlarının hepsi ok', !in_array(false, array_column(mail_v2_durum($db), 'ok'), true));

echo "\n=== 7. Statik DDL kuralları (mail_schema_static_smoke ile aynı) ===\n";
function v2_sutun_bayt(string $tip): ?int {
    if (preg_match('/^(?:VAR)?CHAR\((\d+)\)/i', $tip, $m)) return 4 * (int)$m[1];
    if (preg_match('/^(BIGINT)/i', $tip)) return 8;
    if (preg_match('/^(INT|INTEGER)\b/i', $tip)) return 4;
    if (preg_match('/^(TINYINT)/i', $tip)) return 1;
    if (preg_match('/^(DATETIME|TIMESTAMP)/i', $tip)) return 8;
    return null;
}
$tipler = [];   // tablo → kolon → tip (temel + v2)
foreach (mail_tablolar() + mail_v2_tablolar() as $ad => $ddl) {
    preg_match_all('/^\s*`(\w+)`\s+([A-Za-z]+(?:\(\d+\))?)/m', $ddl, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) $tipler[$ad][$m[1]] = $m[2];
}
foreach (mail_v2_kolonlar() as $t => $kl) foreach ($kl as $k => $tanim) { preg_match('/^([A-Za-z]+(?:\(\d+\))?)/', $tanim, $m); $tipler[$t][$k] = $m[1]; }
$LIMIT = 767; $kontrol = 0; $kotu = [];
$olc = function (string $ad, string $def, array $kolonlar) use (&$kontrol, &$kotu, $tipler, $LIMIT): void {
    $toplam = 0;
    foreach ($kolonlar as $c) {
        $c = trim($c, " `");
        $b = isset($tipler[$ad][$c]) ? v2_sutun_bayt($tipler[$ad][$c]) : null;
        if ($b === null) { $kotu[] = "$ad: $def → '$c' indekslenemez tip"; return; }
        $toplam += $b;
    }
    $kontrol++;
    if ($toplam > $LIMIT) $kotu[] = "$ad: $def → $toplam bayt > $LIMIT";
};
foreach (mail_v2_tablolar() as $ad => $ddl) {
    preg_match_all('/(?:PRIMARY KEY|UNIQUE KEY\s+`\w+`|INDEX\s+`\w+`|KEY\s+`\w+`)\s*\(([^)]+)\)/i', $ddl, $ix);
    foreach ($ix[0] as $i => $def) $olc($ad, $def, explode(',', $ix[1][$i]));
}
foreach (mail_v2_indeksler() as $ixAd => [$t, $kolonlar]) $olc($t, $ixAd, $kolonlar);
ok("v2 indeks/anahtarları ($kontrol adet) ≤ $LIMIT bayt (utf8mb4, en kötü satır biçimi)", $kotu === [], implode(' | ', $kotu));
ok('indeks ayrıştırıcı gerçekten indeks buldu (test boş geçmesin)', $kontrol >= 5, (string)$kontrol);
$dinamik = true; foreach (mail_v2_tablolar() as $ddl) if (!str_contains($ddl, 'ROW_FORMAT=DYNAMIC') || !str_contains($ddl, 'CHARSET=utf8mb4')) $dinamik = false;
ok('her yeni tablo ROW_FORMAT=DYNAMIC + utf8mb4', $dinamik);
$guvenli = true; $kotuKol = [];
foreach (mail_v2_kolonlar() as $t => $kl) foreach ($kl as $k => $tanim) {
    if (!(preg_match('/\bDEFAULT\b/i', $tanim) || (preg_match('/\bNULL\b/i', $tanim) && !preg_match('/\bNOT NULL\b/i', $tanim)))) { $guvenli = false; $kotuKol[] = "$t.$k"; }
}
ok('her yeni kolon NULL\'lanabilir ya da DEFAULT\'lu (eski INSERT\'ler bozulmaz)', $guvenli, implode(',', $kotuKol));
ok('FK tipleri eşleşir: outbox_id/kaynak_msg_id/fwd_msg_id BIGINT (mail_outbox.id / mail_messages.id BIGINT)',
    $tipler['mail_outbox_ekler']['outbox_id'] === 'BIGINT' && $tipler['mail_outbox']['id'] === 'BIGINT'
    && $tipler['mail_outbox']['fwd_msg_id'] === 'BIGINT' && $tipler['mail_messages']['id'] === 'BIGINT');
ok('mail_tablolar() v2 tablosu içermez (mail_sema_hazir ölçütü değişmedi)', array_intersect_key(mail_tablolar(), mail_v2_tablolar()) === []);
ok('config/mail_core.php hâlâ ALTER içermez', stripos((string)file_get_contents($ROOT . '/config/mail_core.php'), 'ALTER TABLE') === false);
$sqlListe = implode(";\n", mail_v2_sql_listesi());
ok('phpMyAdmin SQL listesi tablolar + ALTER + CREATE INDEX + sahip UPDATE içerir', substr_count($sqlListe, 'ADD COLUMN') === $kolonSay
    && substr_count($sqlListe, 'CREATE INDEX') === count(mail_v2_indeksler()) && str_contains($sqlListe, 'SET `owner_user_id` = `created_by`'));

echo "\n=== 8. Şema yalnız migrate.php'den kurulur ===\n";
$cagiran = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS)) as $f) {
    $yol = (string)$f;
    if (!str_ends_with($yol, '.php') || preg_match('#/(vendor|scripts|\.git|\.claude|node_modules)/#', $yol)) continue;
    if (str_contains((string)file_get_contents($yol), 'mail_v2_migrate(')) $cagiran[] = substr($yol, strlen($ROOT) + 1);
}
sort($cagiran);
ok('mail_v2_migrate() yalnız tanım + migrate.php', $cagiran === ['config/mail_v2_sema.php', 'migrate.php'], implode(',', $cagiran));
$mig = (string)file_get_contents($ROOT . '/migrate.php');
ok('migrate.php kartı: ne=mail_v2 POST dalı CSRF + audit', (bool)preg_match("/'mail_v2'\)\s*\{\s*\n\s*csrf_check/", $mig)
    && str_contains($mig, "audit_log_event('migrate', 'mail_v2'") && str_contains($mig, "mg_kart_ac('mail-webmail')"));
ok('config/db.php auto-migration\'ı v2\'yi kurmaz', !str_contains((string)file_get_contents($ROOT . '/config/db.php'), 'mail_v2'));

mail_test_bitir();
