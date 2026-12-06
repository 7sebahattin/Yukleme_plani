<?php
// =========================================================
// scripts/puantaj_giris_iban_smoke.php — v619 Puantaj Girişi: kişiye IBAN + «gayri resmi» ibaresinin kaldırılması
//
// SADECE CLI. Canlı DB'ye dokunmaz (bellek içi SQLite; gerçek sayfalar scripts/_puantaj_cizelgesi_harness.php alt sürecinde).
// Bölümler: 1) saf IBAN doğrulama/gösterim · 2) yetki (attendance.monthly_timesheet.iban, varsayılan kapalı) · 3) şema/migrate ·
// 4) gerçek sayfa: Kişiler (sütun sırası Görev · IBAN · Bağlı çavuş), ızgara/yazdırma IBAN GÖSTERMEZ · 5) yazma ucu (ekle/düzenle/sil,
// izin, kolon yok, audit'te IBAN değeri YOK) · 6) Excel/CSV dışa aktarım (IBAN Görev ile Çavuş arasında, «gayri resmi» YOK) ·
// 7) Excel'den ekleme (IBAN sütunu, hatalı IBAN → IBAN'sız eklenir) · 8) statik: «gayri resmi» kullanıcıya görünen hiçbir yerde yok.
//   php scripts/puantaj_giris_iban_smoke.php   → çıkış kodu 0 = hepsi geçti
// =========================================================
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '1');
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI'); }
$ROOT = dirname(__DIR__);

$GRANTS = []; $ADMIN = false;
function can(string $p): bool { global $GRANTS; return in_array($p, $GRANTS, true); }
function is_admin(): bool { global $ADMIN; return $ADMIN; }
function pdks_tablo_var(PDO $pdo, string $t): bool { try { $pdo->query("SELECT 1 FROM `$t` LIMIT 0"); return true; } catch (PDOException $e) { return false; } }
require_once $ROOT . '/config/role_pdks_matrix.php';
require_once $ROOT . '/config/role_permission_matrix.php';
require_once $ROOT . '/config/puantaj_cizelgesi.php';

$fail = 0; $gecen = 0;
function ok(string $ad, bool $c, string $ipucu = ''): void
{
    global $fail, $gecen;
    $c ? $gecen++ : $fail++;
    printf("%-100s %s%s\n", $ad, $c ? 'OK' : '*** HATA', $c ? '' : "\n    → " . $ipucu);
}
function oku(string $f): string { global $ROOT; return (string)file_get_contents($ROOT . '/' . $f); }

/** Sentetik (gerçek kişiye ait OLMAYAN) IBAN: ülke + BBAN → mod-97 kontrol haneleri hesaplanır. */
function iban_yap(string $ulke, string $bban): string
{
    $d = $bban . $ulke . '00';
    $kalan = 0;
    foreach (str_split($d) as $c) {
        $n = ctype_digit($c) ? $c : (string)(ord($c) - 55);
        foreach (str_split($n) as $r) $kalan = ($kalan * 10 + (int)$r) % 97;
    }
    return $ulke . sprintf('%02d', 98 - $kalan) . $bban;
}
$IBAN1 = iban_yap('TR', '0001000000000000000001');   // 26 karakter
$IBAN2 = iban_yap('TR', '0002000000000000000002');
$IBAN_DE = iban_yap('DE', '123456780000000001');          // 22 karakter (yabancı IBAN da kabul)

// ───────────────────────── 1. SAF ─────────────────────────
echo "\n=== 1. Saf: pg_iban_dogrula / pg_iban_goster ===\n";
ok('sentetik TR IBAN 26 karakter', strlen($IBAN1) === 26 && str_starts_with($IBAN1, 'TR'));
$r = pg_iban_dogrula($IBAN1);
ok('geçerli TR IBAN → ok, aynen (boşluksuz büyük harf)', $r === ['ok' => true, 'deger' => $IBAN1, 'hata' => null], json_encode($r));
$r = pg_iban_dogrula(strtolower(pg_iban_goster($IBAN1)));
ok("küçük harf + 4'lü boşluklu yazım → normalleşir", $r['ok'] && $r['deger'] === $IBAN1, json_encode($r));
$r = pg_iban_dogrula('  ' . substr($IBAN1, 0, 10) . '-' . substr($IBAN1, 10) . "\u{00A0}");
ok('tire + bölünemez boşluk + kenar boşlukları atılır', $r['ok'] && $r['deger'] === $IBAN1, json_encode($r));
$bozuk = substr($IBAN1, 0, 25) . (substr($IBAN1, 25, 1) === '1' ? '2' : '1');
$r = pg_iban_dogrula($bozuk);
ok('tek hane yanlış → kontrol hanesi tutmuyor (reddedilir)', !$r['ok'] && $r['deger'] === '' && str_contains((string)$r['hata'], 'kontrol hanesi'), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = pg_iban_dogrula(substr($IBAN1, 0, 25));
ok('TR ama 25 karakter → "26 karakter olmalıdır"', !$r['ok'] && str_contains((string)$r['hata'], '26 karakter'), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = pg_iban_dogrula($IBAN_DE);
ok('yabancı (DE, 22 karakter) geçerli IBAN kabul', $r['ok'] && $r['deger'] === $IBAN_DE);
foreach (['ABC', '12TR0000', 'TR!!' . str_repeat('1', 22), str_repeat('X', 40)] as $kotu) {
    $r = pg_iban_dogrula($kotu);
    ok("bozuk biçim reddedilir: " . substr($kotu, 0, 12), !$r['ok'] && $r['deger'] === '');
}
ok("'' ve null → IBAN yok (geçerli, deger '')", pg_iban_dogrula('') === ['ok' => true, 'deger' => '', 'hata' => null] && pg_iban_dogrula(null) === ['ok' => true, 'deger' => '', 'hata' => null] && pg_iban_dogrula('   ')['deger'] === '');
ok('metin olmayan (dizi / sayı) reddedilir', !pg_iban_dogrula(['x'])['ok'] && !pg_iban_dogrula(123)['ok']);
ok("pg_iban_goster: 4'lü gruplar, son grup kısa; '' → ''", pg_iban_goster('TR120006100519786457841326') === 'TR12 0006 1005 1978 6457 8413 26' && pg_iban_goster('') === '' && pg_iban_goster(null) === '');

// ───────────────────────── 2. YETKİ ─────────────────────────
echo "\n=== 2. Yetki: attendance.monthly_timesheet.iban (varsayılan KAPALI) ===\n";
$pg = role_pdks_pages()['monthly_timesheet'];
ok("matris: actions read · edit · iban (+ v620 kimlik · kisi_disa); iban legacy_actions'ta YOK (eski izinden türemez)", $pg['actions'] === ['read', 'edit', 'iban', 'kimlik', 'kisi_disa'] && ($pg['legacy_actions'] ?? null) === ['read'] && !in_array('iban', $pg['legacy_actions'], true));
ok('katalog: attendance.monthly_timesheet.iban kayıtlı (Roller POST doğrulaması)', isset(role_pdks_catalog()['attendance.monthly_timesheet.iban']) && isset(permission_catalog_ek_test()['attendance.monthly_timesheet.iban']));
function permission_catalog_ek_test(): array { return role_pdks_catalog(); }
$satir = null;
foreach (role_permission_matrix() as $grup) foreach ($grup as $rw) foreach (($rw['children'] ?? []) as $ch) if ($ch['key'] === 'attendance_monthly_timesheet') $satir = $ch;
ok("Roller ekranı satırı: 'iban' eylemi etiketli ('IBAN gör / düzenle …') → roles.php ek işlem kutusu olarak çizer", $satir !== null && ($satir['actions']['iban']['permission'] ?? '') === 'attendance.monthly_timesheet.iban' && str_starts_with((string)($satir['actions']['iban']['label'] ?? ''), 'IBAN gör / düzenle'), json_encode($satir['actions'] ?? null, JSON_UNESCAPED_UNICODE));
ok('Roller notu: "gayri resmi" YOK; IBAN varsayılan kapalı anlatılır', !str_contains((string)$pg['note'], 'gayri') && str_contains((string)$pg['note'], 'IBAN') && str_contains((string)$pg['note'], 'varsayılan kapalı'));
$ADMIN = true; $GRANTS = [];
ok('yönetici → pg_iban_can() AÇIK', pg_iban_can());
$ADMIN = false;
$GRANTS = role_pdks_expand_permissions(['attendance.daily_reports', 'attendance.employees']);
ok('ESKİ rol (günlük rapor + personel) → sayfa açık ama IBAN KAPALI', role_pdks_can('monthly_timesheet') && !pg_iban_can());
$GRANTS = role_pdks_expand_permissions(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.edit', 'attendance.employees.read']);
ok('ayrıntılı rol read + edit (IBAN kutusu yok) → IBAN KAPALI', role_pdks_can('monthly_timesheet', 'edit') && !pg_iban_can());
$GRANTS = role_pdks_expand_permissions(['role.permissions.detailed', 'attendance.monthly_timesheet.iban']);
ok('yalnız iban kutusu (read YOK) → IBAN KAPALI (Gör şart)', !pg_iban_can());
$GRANTS = role_pdks_expand_permissions(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.edit', 'attendance.monthly_timesheet.iban']);
ok('ayrıntılı rol read + edit + iban → IBAN AÇIK', pg_iban_can());
$GRANTS = []; $ADMIN = false;
$tohum = oku('config/helpers.php');
ok('kurulum tohumu ($all_p / $pdks_p) iban anahtarını İÇERMEZ', !str_contains($tohum, 'monthly_timesheet.iban'));

// ───────────────────────── 3. ŞEMA ─────────────────────────
echo "\n=== 3. Şema / migrate ===\n";
$ddl = pg_tablolar()['puantaj_giris_kisiler'];
ok('CREATE: `iban` VARCHAR(34) NULL (Görev\'den sonra)', (bool)preg_match('/`gorev`[^\n]*\n\s*`iban`\s+VARCHAR\(34\)\s+NULL DEFAULT NULL/', $ddl));
$eski = new PDO('sqlite::memory:'); $eski->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$eski->exec('CREATE TABLE puantaj_giris_kisiler (id INTEGER PRIMARY KEY, ad TEXT, gorev TEXT, cavus_id INT, depo TEXT, aktif INT, sira INT)');
$eski->exec('CREATE TABLE puantaj_giris_gunler (id INTEGER PRIMARY KEY, kisi_id INT, tarih TEXT, kod TEXT)');
$eski->exec("INSERT INTO puantaj_giris_kisiler (id, ad, gorev, depo, aktif, sira) VALUES (1, 'Örnek Kişi A', 'Paketçi', 'Depo A', 1, 0)");
ok('v562 şeması (iban yok): pg_iban_kolon_var false', !pg_iban_kolon_var($eski));
$cagri = [];
$GLOBALS['_pg_ddl_calistir'] = function (PDO $pdo, string $ad, string $d) use (&$cagri): void { $cagri[] = $d; $pdo->exec($d); };
$r1 = pg_migrate($eski); $r2 = pg_migrate($eski);
unset($GLOBALS['_pg_ddl_calistir']);
ok('pg_migrate: TEK "ALTER TABLE … ADD COLUMN `iban` VARCHAR(34) NULL" (tablolar + cavus_id var; ardından v620 kimlik kolonları); 2. çalıştırma hepsi "var"', ($cagri[0] ?? '') === 'ALTER TABLE `puantaj_giris_kisiler` ADD COLUMN `iban` VARCHAR(34) NULL DEFAULT NULL' && count(array_filter($cagri, fn($d) => str_contains($d, '`iban`'))) === 1 && count($cagri) === 5 && array_column($r2, 'durum') === array_fill(0, 8, 'var') && in_array(['tablo' => 'puantaj_giris_kisiler.iban', 'durum' => 'olusturuldu', 'mesaj' => 'Kolon eklendi.'], $r1, true), json_encode([$cagri, $r1], JSON_UNESCAPED_UNICODE));
ok('migrate sonrası mevcut kişi korunur, iban NULL; pg_iban_kolon_var true', pg_iban_kolon_var($eski) && $eski->query('SELECT ad, iban FROM puantaj_giris_kisiler WHERE id = 1')->fetch(PDO::FETCH_ASSOC) === ['ad' => 'Örnek Kişi A', 'iban' => null]);
$mig = oku('migrate.php');
ok('migrate.php kartı: iban kolonunu anlatır + "✓ IBAN kolonu var / ✗ IBAN kolonu eksik"; "gayri resmi" YOK', str_contains($mig, '<code>iban</code> (VARCHAR(34)') && str_contains($mig, '✓ IBAN kolonu var') && str_contains($mig, '✗ IBAN kolonu eksik') && !str_contains($mig, 'gayri resmi'));

// ───────────────────────── 4. GERÇEK SAYFA ─────────────────────────
echo "\n=== 4. Gerçek sayfa (alt süreç): Kişiler · ızgara · yazdırma ===\n";
function sayfa_calistir(string $sayfa, array $get, array $opt): array
{
    global $ROOT;
    $cmd = ['php', $ROOT . '/scripts/_puantaj_cizelgesi_harness.php', $sayfa, json_encode($get), json_encode($opt)];
    $errDosya = tempnam(sys_get_temp_dir(), 'pcze_');
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errDosya, 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $rc = proc_close($p);
    $err = (string)file_get_contents($errDosya); @unlink($errDosya);
    return ['rc' => $rc, 'out' => $out, 'err' => $err];
}
function izin(array $ham): array { return role_pdks_expand_permissions($ham); }
function uyarisiz(array $p): bool { return !preg_match('/Warning:|Notice:|Fatal|Deprecated/', $p['out'] . $p['err']); }
$bu = date('Y-m');
$GB = ['admin' => true, 'ay' => $bu, 'giris' => true, 'depo' => 'Depo A', 'allowed' => ['Depo A'],
    'foremen' => [[11, 'Örnek Çavuş 1', 1]],
    'giris_kisiler' => [[1, 'Örnek Kişi A', 'Paketçi', 'Depo A', 1, 0, 11, $IBAN1], [2, 'Örnek Kişi B', '', 'Depo A', 1, 0, 0, '']],
    'giris_gunler' => [[1, 2, 'X']]];
$edP = izin(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.edit']);
$ibP = izin(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.edit', 'attendance.monthly_timesheet.iban']);
$K = ['ay' => $bu, 'sekme' => 'giris', 'gorunum' => 'kisiler'];
$IG = pg_iban_goster($IBAN1);

$p = sayfa_calistir('puantaj_cizelgesi.php', $K, $GB);
ok('yönetici Kişiler: rc 0, uyarı yok', $p['rc'] === 0 && uyarisiz($p), $p['err'] . substr($p['out'], 0, 200));
ok('başlık sırası: Ad Soyad · [v620 kimlik] · Görev · IBAN · Bağlı çavuş · Durum', (bool)preg_match('/<th scope="col">Ad Soyad<\/th>\s*(?:<th scope="col">TC Kimlik No<\/th><th scope="col">Doğum Tarihi<\/th><th scope="col">Cinsiyet<\/th><th scope="col">Medeni Hal<\/th>\s*)?<th scope="col">Görev<\/th>\s*<th scope="col">IBAN<\/th>\s*<th scope="col">Bağlı çavuş<\/th>\s*<th scope="col">Durum<\/th>/', $p['out']));
ok("satır A: td.pk-iban 4'lü gruplu IBAN, Görev ile Bağlı çavuş arasında; data-iban özniteliği", (bool)preg_match('/<td class="pk-gorev"[^>]*>Paketçi<\/td>\s*<td class="pk-iban" data-label="IBAN">' . preg_quote($IG, '/') . '<\/td>\s*<td class="pk-cavus"/', $p['out']) && str_contains($p['out'], 'data-iban="' . $IG . '"'));
ok('satır B (IBAN yok): "—"', (bool)preg_match('/data-pk-satir="2".*?<td class="pk-iban" data-label="IBAN"><span class="pk-yok">—<\/span><\/td>/s', $p['out']));
ok('kişi penceresi: #pgIban Görev ile Bağlı çavuş arasında (isteğe bağlı), maxlength 42', (bool)preg_match('/id="pgGorev"[^>]*>\s*<label for="pgIban">IBAN <span class="pg-opsiyonel">\(isteğe bağlı\)<\/span><\/label>\s*<input type="text" id="pgIban" class="pg-iban" maxlength="42"[^>]*>\s*<label for="pgCavus">/', $p['out']));
ok('Excel\'den ekle: önizleme tablosunda IBAN sütunu (data-pk-iban-sut) + açıklamada "IBAN"', str_contains($p['out'], 'data-pk-iban-sut>IBAN</th>') && (bool)preg_match('/Sütunlar: <strong>Ad Soyad<\/strong> \(zorunlu\)[^<]*(?:<strong>[^<]*<\/strong>[^<]*)*?<strong>Görev<\/strong>, <strong>IBAN<\/strong>/', $p['out']));
ok('Kişiler: "gayri resmi / göstermelik" yazısı YOK', !str_contains($p['out'], 'gayri') && !str_contains($p['out'], 'göstermelik') && !str_contains($p['out'], 'pg-bilgi'));

$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris'], $GB);
ok('Puantaj ızgarası: IBAN HİÇBİR yerde yok (metin, data-iban, #pgIban); bilgi satırı yok', $p['rc'] === 0 && !str_contains($p['out'], substr($IBAN1, 0, 8)) && !str_contains($p['out'], substr($IG, 0, 9)) && !str_contains($p['out'], 'data-iban') && !str_contains($p['out'], 'pgIban') && !str_contains($p['out'], 'gayri') && !str_contains($p['out'], 'göstermelik'));
$p = sayfa_calistir('puantaj_cizelgesi_yazdir.php', ['ay' => $bu, 'sekme' => 'giris'], $GB);
ok('Yazdırma: IBAN yok, "gayri resmi" bilgi satırı yok', $p['rc'] === 0 && str_contains($p['out'], 'PUANTAJ GİRİŞİ') && !str_contains($p['out'], substr($IBAN1, 0, 8)) && !str_contains($p['out'], substr($IG, 0, 9)) && !str_contains($p['out'], 'gayri') && !str_contains($p['out'], 'göstermelik'));

$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['admin' => false, 'perms' => $edP]));
ok('edit rolü (IBAN kutusu YOK): Kişiler açılır ama IBAN sütunu / data-iban / #pgIban / IBAN değeri YOK', $p['rc'] === 0 && str_contains($p['out'], 'pk-tablo') && !str_contains($p['out'], '>IBAN<') && !str_contains($p['out'], 'data-iban') && !str_contains($p['out'], 'pgIban') && !str_contains($p['out'], substr($IG, 0, 9)), substr($p['out'], 0, 200));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['admin' => false, 'perms' => $ibP]));
ok('edit + IBAN kutulu rol: IBAN sütunu + değer + #pgIban görünür', $p['rc'] === 0 && str_contains($p['out'], '<th scope="col">IBAN</th>') && str_contains($p['out'], $IG) && str_contains($p['out'], 'id="pgIban"'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['iban_yok' => true, 'giris_kisiler' => [[1, 'Örnek Kişi A', 'Paketçi', 'Depo A', 1, 0, 11]]]));
ok('iban kolonu KURULU DEĞİL (yönetici): sayfa çalışır, IBAN arayüzü tamamen gizli', $p['rc'] === 0 && uyarisiz($p) && str_contains($p['out'], 'pk-tablo') && !str_contains($p['out'], '>IBAN<') && !str_contains($p['out'], 'pgIban'), $p['err']);

// ───────────────────────── 5. YAZMA UCU ─────────────────────────
echo "\n=== 5. Yazma ucu puantaj_giris_kaydet.php ===\n";
function giris_post(array $post, array $opt = []): array
{
    global $GB;
    $r = sayfa_calistir('puantaj_giris_kaydet.php', [], array_merge($GB, ['dump_giris' => true, 'post' => ['csrf' => 'testcsrf'] + $post], $opt));
    $r['json'] = json_decode($r['out'], true);
    $r['iban'] = preg_match('/GIRIS_IBAN: (.*)/', $r['err'], $m) ? json_decode($m[1], true) : null;
    $r['audit'] = implode("\n", preg_grep('/^AUDIT:/', explode("\n", $r['err'])));
    return $r;
}
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'gorev' => '', 'iban' => strtolower(pg_iban_goster($IBAN2))]);
ok('kisi_ekle + IBAN (küçük harf, boşluklu) → ok; normalleşmiş IBAN kaydedilir', ($k['json']['ok'] ?? false) === true && ($k['iban'][(string)$k['json']['kisi_id']] ?? null) === $IBAN2, $k['out'] . $k['err']);
ok("kisi_ekle audit: iban_var=1, IBAN DEĞERİ YOK", str_contains($k['audit'], '"iban_var":1') && !str_contains($k['audit'], substr($IBAN2, 4, 10)) && !str_contains($k['audit'], 'TR'), $k['audit']);
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'iban' => $bozuk]);
ok('kisi_ekle + hatalı IBAN → 400 "kontrol hanesi", kişi EKLENMEZ, audit yok', ($k['json']['ok'] ?? true) === false && str_contains((string)$k['json']['error'], 'kontrol hanesi') && count($k['iban'] ?? []) === 2 && $k['audit'] === '', $k['out']);
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'iban' => '']);
ok("kisi_ekle + boş IBAN → ok, iban NULL; audit'te iban_var yok", ($k['json']['ok'] ?? false) === true && array_key_exists((string)$k['json']['kisi_id'], $k['iban']) && $k['iban'][(string)$k['json']['kisi_id']] === null && !str_contains($k['audit'], 'iban'));
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '2', 'ad' => 'Örnek Kişi B', 'gorev' => '', 'iban' => $IBAN2]);
ok('kisi_duzenle: IBAN eklenir; audit iban_degisti + iban_var 0→1, değer YOK', ($k['json']['ok'] ?? false) === true && $k['json']['islem'] === 'update' && $k['iban']['2'] === $IBAN2 && str_contains($k['audit'], '"iban_var":0') && str_contains($k['audit'], '"iban_degisti":true') && !str_contains($k['audit'], substr($IBAN2, 4, 10)), $k['out'] . $k['audit']);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'iban' => pg_iban_goster($IBAN1)], ['giris_kisiler' => [[1, 'ÖRNEK KİŞİ A', 'PAKETÇİ', 'Depo A', 1, 0, 11, $IBAN1]]]);
ok('kisi_duzenle: aynı IBAN (boşluklu yazım) → "degismedi", audit yok', ($k['json']['islem'] ?? '') === 'degismedi' && $k['audit'] === '' && $k['iban']['1'] === $IBAN1);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'iban' => '']);
ok("kisi_duzenle: iban '' → IBAN silinir (NULL); audit iban_var 1→0", ($k['json']['ok'] ?? false) === true && $k['iban']['1'] === null && str_contains($k['audit'], '"iban_var":1') && str_contains($k['audit'], '"iban_var":0'));
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A2', 'gorev' => 'Paketçi']);
ok('kisi_duzenle: iban alanı GÖNDERİLMEZSE (ızgara penceresi) IBAN DEĞİŞMEZ', ($k['json']['ok'] ?? false) === true && $k['iban']['1'] === $IBAN1);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'iban' => 'TR00']);
ok('kisi_duzenle: hatalı IBAN → 400, hiçbir alan değişmez', ($k['json']['ok'] ?? true) === false && $k['iban']['1'] === $IBAN1 && $k['audit'] === '');
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'iban' => ''], ['admin' => false, 'perms' => $edP]);
ok('IBAN izni OLMAYAN edit rolü iban alanı gönderirse → 403, IBAN silinmez', ($k['json']['ok'] ?? true) === false && ($k['json']['code'] ?? 0) === 403 && $k['iban']['1'] === $IBAN1, $k['out']);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A3', 'gorev' => 'Paketçi'], ['admin' => false, 'perms' => $edP]);
ok('IBAN izni OLMAYAN rol iban alanı OLMADAN düzenler → ok, IBAN korunur', ($k['json']['ok'] ?? false) === true && $k['iban']['1'] === $IBAN1);
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'iban' => $IBAN2], ['admin' => false, 'perms' => $ibP]);
ok('IBAN kutulu edit rolü: kisi_ekle + IBAN → ok', ($k['json']['ok'] ?? false) === true && ($k['iban'][(string)$k['json']['kisi_id']] ?? null) === $IBAN2);
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'iban' => ['x']]);
ok('iban dizi → 400 "Geçersiz IBAN"', ($k['json']['ok'] ?? true) === false && ($k['json']['error'] ?? '') === 'Geçersiz IBAN.');
$ESKI = ['iban_yok' => true, 'giris_kisiler' => [[1, 'Örnek Kişi A', 'Paketçi', 'Depo A', 1, 0, 11]]];
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'iban' => $IBAN2], $ESKI);
ok('iban kolonu YOK + IBAN değeri → 400 "migrate.php › Puantaj Girişi", eklenmez', ($k['json']['ok'] ?? true) === false && str_contains((string)$k['json']['error'], 'migrate.php') && str_contains($k['err'], 'GIRIS_IBAN: yok'), $k['out']);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A9', 'gorev' => 'Paketçi', 'iban' => ''], $ESKI);
ok("iban kolonu YOK + iban '' → düzenleme yine yapılır (ok)", ($k['json']['ok'] ?? false) === true && $k['json']['islem'] === 'update', $k['out']);

// ───────────────────────── 6. DIŞA AKTARIM ─────────────────────────
echo "\n=== 6. Excel / CSV dışa aktarım ===\n";
function csv_oku(string $out): array
{
    $ic = substr($out, 0, 3) === "\xEF\xBB\xBF" ? substr($out, 3) : $out;
    return array_map(fn($s) => str_getcsv($s, ';', '"', '\\'), preg_split('/\r?\n/', trim($ic)));
}
$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris', 'csv' => '1'], $GB);
$c = csv_oku($p['out']);
ok('CSV (yönetici): başlık Ad Soyad · Görev · IBAN · Çavuş · 1 …', $p['rc'] === 0 && array_slice($c[0], 0, 4) === ['Ad Soyad', 'Görev', 'IBAN', 'Çavuş'], json_encode($c[0] ?? null, JSON_UNESCAPED_UNICODE));
ok("CSV satır A: IBAN 4'lü gruplu, Çavuş adı; B: IBAN boş", $c[1][0] === 'Örnek Kişi A' && $c[1][2] === $IG && $c[1][3] === 'Örnek Çavuş 1' && $c[2][0] === 'Örnek Kişi B' && $c[2][2] === '', json_encode(array_slice($c, 1, 2), JSON_UNESCAPED_UNICODE));
ok('CSV toplam satırları sütun sayısı başlıkla aynı ("O gün çalışan", "GENEL TOPLAM")', count($c[3]) === count($c[0]) && $c[3][0] === 'O gün çalışan' && count($c[4]) === count($c[0]) && str_starts_with($c[4][0], 'GENEL TOPLAM'));
ok('CSV: "gayri resmi" YOK', !str_contains($p['out'], 'gayri') && !str_contains($p['out'], 'göstermelik'));
$exp = array_merge($edP, ['reports.export']);
$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris', 'csv' => '1'], array_merge($GB, ['admin' => false, 'perms' => $exp]));
$c = csv_oku($p['out']);
ok('CSV (IBAN izni YOK): IBAN sütunu ve değeri YOK (Ad Soyad · Görev · Çavuş)', $p['rc'] === 0 && array_slice($c[0], 0, 3) === ['Ad Soyad', 'Görev', 'Çavuş'] && !in_array('IBAN', $c[0], true) && !str_contains($p['out'], substr($IG, 0, 9)), json_encode($c[0] ?? null, JSON_UNESCAPED_UNICODE));
$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris', 'csv' => '1'], array_merge($GB, ['admin' => false, 'perms' => array_merge($ibP, ['reports.export'])]));
ok('CSV (IBAN kutulu rol): IBAN sütunu var', in_array('IBAN', csv_oku($p['out'])[0], true) && str_contains($p['out'], $IG));
$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris', 'csv' => '1'], array_merge($GB, $ESKI));
ok('CSV (iban kolonu YOK): IBAN sütunu yok, hata yok', $p['rc'] === 0 && !in_array('IBAN', csv_oku($p['out'])[0], true));
// XLSX: gerçek dosya üret + geri oku
$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris', 'xlsx' => '1'], $GB);
$xl = null;
if (str_starts_with($p['out'], 'PK')) {
    require_once $ROOT . '/config/xlsx_export.php';
    xlsx_motor_yukle();
    $tmp = tempnam(sys_get_temp_dir(), 'pgib_') . '.xlsx';
    file_put_contents($tmp, $p['out']);
    $ws = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet();
    @unlink($tmp);
    $xl = ['a1' => (string)$ws->getCell('A1')->getValue(), 'a2' => (string)$ws->getCell('A2')->getValue(), 'bas' => [], 'satirA' => []];
    for ($r = 1; $r <= 8; $r++) {
        if ((string)$ws->getCell([1, $r])->getValue() === 'Ad Soyad') { for ($j = 1; $j <= 4; $j++) $xl['bas'][] = (string)$ws->getCell([$j, $r])->getValue(); }
        if ((string)$ws->getCell([1, $r])->getValue() === 'Örnek Kişi A') { for ($j = 1; $j <= 4; $j++) $xl['satirA'][] = (string)$ws->getCell([$j, $r])->getValue(); }
    }
}
ok('XLSX: başlık "Puantaj Girişi — <ay>" ("gayri resmi" YOK); açıklama satırında "gayri resmi / göstermeliktir" YOK', $xl !== null && str_starts_with($xl['a1'], 'Puantaj Girişi — ') && !str_contains($xl['a1'] . $xl['a2'], 'gayri') && !str_contains($xl['a2'], 'göstermelik'), json_encode($xl, JSON_UNESCAPED_UNICODE) . substr($p['out'], 0, 100));
ok('XLSX: sütunlar Ad Soyad · Görev · IBAN · Çavuş; A satırında gruplu IBAN', $xl !== null && $xl['bas'] === ['Ad Soyad', 'Görev', 'IBAN', 'Çavuş'] && ($xl['satirA'][2] ?? '') === $IG && ($xl['satirA'][3] ?? '') === 'Örnek Çavuş 1', json_encode($xl, JSON_UNESCAPED_UNICODE));
$tg = pg_tablo_kur('2026-11', [['id' => 1, 'ad' => 'Örnek Kişi A', 'gorev' => '', 'aktif' => 1, 'iban' => $IBAN1]], []);
ok("saf: iban_goster YOKKEN dışa aktarım başlığında IBAN yok (çağıran açmadıkça kapalı)", !in_array('IBAN', pg_disa_baslik($tg), true) && count(pg_disa_satirlar($tg)[0]) === count(pg_disa_baslik($tg)));
$tg['iban_goster'] = true;
ok("saf: iban_goster → başlıkta IBAN (Görev'den hemen sonra), satırda gruplu değer, toplam satırları hizalı", pg_disa_baslik($tg)[2] === 'IBAN' && pg_disa_satirlar($tg)[0][2] === pg_iban_goster($IBAN1) && count(pg_disa_satirlar($tg)[1]) === count(pg_disa_baslik($tg)) && pg_xlsx_sayfa($tg)['sutunlar'][2]['baslik'] === 'IBAN');

// ───────────────────────── 7. EXCEL'DEN EKLEME ─────────────────────────
echo "\n=== 7. Excel'den kişi ekleme: IBAN sütunu ===\n";
$bb = pge_baslik_bul([['Ad Soyad', 'Görev', 'IBAN', 'Çavuş'], ['x']]);
ok("başlık: 'IBAN' sütunu bulunur (iban=2, cavus=3)", $bb == ['baslik' => true, 'ad' => 0, 'gorev' => 1, 'cavus' => 3, 'iban' => 2, 'bas' => 1, 'id' => -1, 'tc' => -1, 'dogum_tarihi' => -1, 'cinsiyet' => -1, 'medeni_hal' => -1], json_encode($bb));
ok("başlık: 'Iban No' / 'İBAN Numarası' de tanınır", pge_baslik_bul([['Ad', 'Iban No']])['iban'] === 1 && pge_baslik_bul([['Ad', 'İBAN Numarası']])['iban'] === 1);
$ham = [['Ad Soyad', 'Görev', 'IBAN'], ['Örnek Kişi K', 'Paketçi', pg_iban_goster($IBAN1)], ['Örnek Kişi L', '', $bozuk], ['Örnek Kişi M', '', '']];
$c = pge_satirlari_coz($ham, [], null, true);
ok('iban=true: geçerli IBAN satıra yazılır (gecerli), hatalı → IBAN\'sız ama kişi GEÇERLİ (hatali), boş → ""', array_column($c['satirlar'], 'durum') === ['gecerli', 'gecerli', 'gecerli'] && array_column($c['satirlar'], 'iban') === [$IBAN1, '', ''] && array_column($c['satirlar'], 'iban_durum') === ['gecerli', 'hatali', ''] && $c['ozet']['iban_hatali'] === 1, json_encode($c, JSON_UNESCAPED_UNICODE));
$on = pge_onizleme_yaniti($c);
ok("önizleme yanıtı: IBAN 4'lü gruplu + iban_durum", $on['ilk'][0]['iban'] === $IG && $on['ilk'][1]['iban_durum'] === 'hatali');
$c2 = pge_satirlari_coz($ham, [], null, false);
ok('iban=false (izin/kolon yok): IBAN sütunu HİÇ okunmaz', array_column($c2['satirlar'], 'iban') === ['', '', ''] && $c2['ozet']['iban_hatali'] === 0 && pge_onizleme_yaniti($c2)['ilk'][0]['iban'] === '');
$mem = new PDO('sqlite::memory:'); $mem->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$mem->exec('CREATE TABLE puantaj_giris_kisiler (id INTEGER PRIMARY KEY AUTOINCREMENT, ad TEXT NOT NULL, gorev TEXT NULL, iban TEXT NULL, cavus_id INT NULL, depo TEXT NOT NULL DEFAULT \'\', aktif INT NOT NULL DEFAULT 1, sira INT NOT NULL DEFAULT 0, created_by INT NULL, created_at TEXT, updated_at TEXT)');
$mem->exec('CREATE TABLE puantaj_giris_gunler (id INTEGER PRIMARY KEY, kisi_id INT, tarih TEXT, kod TEXT)');
$e = pge_kisileri_ekle($mem, $c['satirlar'], 'Depo A', 1);
ok('pge_kisileri_ekle: 3 kişi eklenir, IBAN yalnız geçerli satırda (iban sayacı 1)', $e === ['ok' => true, 'hata' => null, 'eklenen' => 3, 'guncellenen' => 0, 'iban' => 1, 'kimlik' => 0] && $mem->query('SELECT ad, iban FROM puantaj_giris_kisiler ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === ['ÖRNEK KİŞİ K' => $IBAN1, 'ÖRNEK KİŞİ L' => null, 'ÖRNEK KİŞİ M' => null], json_encode($e));
require_once $ROOT . '/config/xlsx_export.php';
$ss = pge_sablon_uret(true, true);
$ws = $ss->getSheetByName('Kişiler');
ok('şablon (çavuş + IBAN): başlık Ad Soyad · Görev · IBAN · Çavuş', [$ws->getCell('A1')->getValue(), $ws->getCell('B1')->getValue(), $ws->getCell('C1')->getValue(), $ws->getCell('D1')->getValue()] === ['Ad Soyad', 'Görev', 'IBAN', 'Çavuş']);
$ws = pge_sablon_uret(true, false)->getSheetByName('Kişiler');
ok('şablon (IBAN izni yok): IBAN sütunu yok (Ad Soyad · Görev · Çavuş)', [$ws->getCell('A1')->getValue(), $ws->getCell('B1')->getValue(), $ws->getCell('C1')->getValue()] === ['Ad Soyad', 'Görev', 'Çavuş']);

// ───────────────────────── 8. STATİK ─────────────────────────
echo "\n=== 8. Statik: «gayri resmi» kullanıcıya görünmez, JS/CSS ===\n";
$ui = oku('config/puantaj_giris_ui.php');
ok('PG_BILGI_METNI sabiti tanımlı DEĞİL; hiçbir sayfa kullanmıyor', !str_contains($ui, "const PG_BILGI_METNI") && !str_contains(oku('puantaj_cizelgesi.php'), 'PG_BILGI_METNI') && !str_contains(oku('puantaj_cizelgesi_yazdir.php'), 'PG_BILGI_METNI'));
ok("pg_xlsx_sayfa başlığında 'gayri' yok", !str_contains(oku('config/puantaj_giris.php'), "'Puantaj Girişi (gayri resmi)"));
$js = oku('assets/puantaj_giris.js');
ok('JS: #pgIban varsa iban gönderilir (yoksa hiç gönderilmez → değişmez); düzenlemede değer dolar', str_contains($js, "document.getElementById('pgIban')") && str_contains($js, 'if (iban) alanlar.iban = iban.value;') && str_contains($js, "iban.value = duz ? (b.iban || '') : ''"));
$kjs = oku('assets/puantaj_giris_kisiler.js');
ok("Kişiler JS: satırın data-iban'ı pencereye taşınır; önizleme IBAN sütunu + 'IBAN hatalı' çipi", str_contains($kjs, "iban: tr.getAttribute('data-iban') || ''") && str_contains($kjs, "chip(ozetKap, 'IBAN hatalı'") && str_contains($kjs, 'data-pk-iban-sut'));
$css = oku('assets/puantaj_cizelgesi.css');
ok('CSS: .pk-iban (masaüstü nowrap) + <768px kartta "IBAN: " satırı (grid-area iban); .pg-bilgi kuralı kaldırıldı', str_contains($css, '.pk-tablo td.pk-iban { white-space: nowrap;') && str_contains($css, '"c iban iban"') && str_contains($css, 'content: "IBAN: "') && !str_contains($css, '.pg-bilgi'));
$kaydet = oku('puantaj_giris_kaydet.php');
ok("yazma ucu: iban alanı gönderildiyse pg_iban_can() zorunlu (403); SQL yok", str_contains($kaydet, "if (!pg_iban_can()) pg_json(['ok' => false, 'error' => 'IBAN için yetkiniz yok.'") && !preg_match('/\b(INSERT|UPDATE|DELETE|SELECT)\s/', $kaydet));

echo "\n----------------------------------------------\nGeçen: $gecen   Kalan: $fail\n";
exit($fail === 0 ? 0 : 1);
