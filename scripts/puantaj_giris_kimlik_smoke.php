<?php
// =========================================================
// scripts/puantaj_giris_kimlik_smoke.php — v620 Puantaj Girişi: kişiye kimlik bilgileri (TC · doğum tarihi · cinsiyet · medeni hal),
// Kişiler ekranında Excel indir / Yazdır, Excel GÜNCELLEME LİSTESİ (ID ile güncelle, ID'siz ekle).
//
// SADECE CLI. Canlı DB'ye dokunmaz (bellek içi SQLite; gerçek sayfalar scripts/_puantaj_cizelgesi_harness.php alt sürecinde).
// Bölümler: 1) saf doğrulayıcılar · 2) yetki (kimlik / kisi_disa varsayılan KAPALI) · 3) şema/migrate · 4) gerçek sayfa: Kişiler
// (ID + kimlik sütunları, düğmeler), puantaj ızgarası/CSV/yazdırma kimlik GÖSTERMEZ · 5) yazma ucu (ekle/düzenle, izin, kolon yok,
// audit'te DEĞER yok) · 6) Kişiler Excel/CSV/yazdır · 7) güncelleme listesi + geri yükleme (ID ile güncelle) · 8) statik.
//   php scripts/puantaj_giris_kimlik_smoke.php   → çıkış kodu 0 = hepsi geçti
// Kişi adları SENTETİKTİR ("Örnek Kişi …"); TC numaraları kontrol haneleri hesaplanmış SENTETİK değerlerdir.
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
require_once $ROOT . '/config/xlsx_export.php';
xlsx_motor_yukle();

$fail = 0; $gecen = 0;
function ok(string $ad, bool $c, string $ipucu = ''): void
{
    global $fail, $gecen;
    $c ? $gecen++ : $fail++;
    printf("%-100s %s%s\n", $ad, $c ? 'OK' : '*** HATA', $c ? '' : "\n    → " . $ipucu);
}
function oku(string $f): string { global $ROOT; return (string)file_get_contents($ROOT . '/' . $f); }
/** Sentetik TC: 9 haneli gövde → 10. ve 11. kontrol haneleri hesaplanır. */
function tc_yap(string $govde9): string
{
    $d = array_map('intval', str_split($govde9));
    $h10 = ((($d[0] + $d[2] + $d[4] + $d[6] + $d[8]) * 7 - ($d[1] + $d[3] + $d[5] + $d[7])) % 10 + 10) % 10;
    $h11 = (array_sum($d) + $h10) % 10;
    return $govde9 . $h10 . $h11;
}
$TC1 = tc_yap('100000001'); $TC2 = tc_yap('200000002'); $TC3 = tc_yap('300000003');

// ───────────────────────── 1. SAF ─────────────────────────
echo "\n=== 1. Saf doğrulayıcılar ===\n";
ok('sentetik TC örneği 10000000146 geçerli; tc_yap aynı algoritma', pg_tc_dogrula('10000000146')['ok'] && tc_yap('100000001') === '10000000146');
ok('TC: boşluk / nokta / tire atılır', pg_tc_dogrula(' 100 000 001-46 ')['deger'] === '10000000146');
ok('TC: 0 ile başlayan, 10 hane, harf, kontrol hanesi yanlış → RED', !pg_tc_dogrula('01000000146')['ok'] && !pg_tc_dogrula('1000000014')['ok'] && !pg_tc_dogrula('1000000014A')['ok'] && !pg_tc_dogrula('10000000147')['ok'] && str_contains((string)pg_tc_dogrula('10000000147')['hata'], 'kontrol'));
ok("TC: '' / null → yok (geçerli, ''); dizi → RED", pg_tc_dogrula('') === ['ok' => true, 'deger' => '', 'hata' => null] && pg_tc_dogrula(null)['deger'] === '' && !pg_tc_dogrula(['x'])['ok']);
$B = '2026-12-03';
ok('doğum: GG.AA.YYYY / G.A.YYYY / GG/AA/YYYY / ISO → ISO', pg_dogum_dogrula('31.12.1990', $B)['deger'] === '1990-12-31' && pg_dogum_dogrula('1.2.1985', $B)['deger'] === '1985-02-01' && pg_dogum_dogrula('05/06/1970', $B)['deger'] === '1970-06-05' && pg_dogum_dogrula('1999-01-09', $B)['deger'] === '1999-01-09');
ok('doğum: Excel seri no (32874 = 1990-01-01) kabul; yalnız yıl (1990) RED', pg_dogum_dogrula('32874', $B)['deger'] === '1990-01-01' && pg_dogum_dogrula(32874, $B)['deger'] === '1990-01-01' && !pg_dogum_dogrula('1990', $B)['ok']);
ok('doğum: 31.02 / gelecek tarih / 1899 → RED', !pg_dogum_dogrula('31.02.1990', $B)['ok'] && !pg_dogum_dogrula('04.12.2026', $B)['ok'] && !pg_dogum_dogrula('31.12.1899', $B)['ok'] && pg_dogum_dogrula('03.12.2026', $B)['ok']);
ok('cinsiyet: Kadın/kadin/K/Bayan → K; Erkek/E/Bay → E; başka → RED', pg_cinsiyet_dogrula('Kadın')['deger'] === 'K' && pg_cinsiyet_dogrula('kadin')['deger'] === 'K' && pg_cinsiyet_dogrula('Bayan')['deger'] === 'K' && pg_cinsiyet_dogrula('ERKEK')['deger'] === 'E' && pg_cinsiyet_dogrula('Bay')['deger'] === 'E' && !pg_cinsiyet_dogrula('X')['ok']);
ok('medeni hal: Bekâr/BEKAR → bekar; Boşanmış → bosanmis; Evli; Dul; başka → RED', pg_medeni_dogrula('Bekâr')['deger'] === 'bekar' && pg_medeni_dogrula('BEKAR')['deger'] === 'bekar' && pg_medeni_dogrula('Boşanmış')['deger'] === 'bosanmis' && pg_medeni_dogrula('evli')['deger'] === 'evli' && pg_medeni_dogrula('Dul')['deger'] === 'dul' && !pg_medeni_dogrula('nişanlı')['ok']);
ok('gösterim: tarih GG.AA.YYYY, K → Kadın, bosanmis → Boşanmış, TC aynen', pg_kimlik_goster('dogum_tarihi', '1990-12-31') === '31.12.1990' && pg_kimlik_goster('cinsiyet', 'K') === 'Kadın' && pg_kimlik_goster('medeni_hal', 'bosanmis') === 'Boşanmış' && pg_kimlik_goster('tc', $TC1) === $TC1 && pg_kimlik_goster('cinsiyet', '') === '');
ok('pg_kimlik_girdi_dogrula: bilinmeyen alan RED; null → boş sonuç', !pg_kimlik_girdi_dogrula(['iban' => 'x'])['ok'] && pg_kimlik_girdi_dogrula(null) === ['ok' => true, 'hata' => null, 'deger' => []]);

// ───────────────────────── 2. YETKİ ─────────────────────────
echo "\n=== 2. Yetki: monthly_timesheet.kimlik / kisi_disa (varsayılan KAPALI) ===\n";
$pg = role_pdks_pages()['monthly_timesheet'];
ok('matris: actions read · edit · iban · kimlik · kisi_disa; legacy_actions yalnız read (yeni eylemler TÜREMEZ)', $pg['actions'] === ['read', 'edit', 'iban', 'kimlik', 'kisi_disa'] && ($pg['legacy_actions'] ?? null) === ['read']);
ok('katalog: attendance.monthly_timesheet.kimlik + .kisi_disa kayıtlı', isset(role_pdks_catalog()['attendance.monthly_timesheet.kimlik']) && isset(role_pdks_catalog()['attendance.monthly_timesheet.kisi_disa']));
$satir = null;
foreach (role_permission_matrix() as $grup) foreach ($grup as $rw) foreach (($rw['children'] ?? []) as $ch) if ($ch['key'] === 'attendance_monthly_timesheet') $satir = $ch;
ok('Roller satırı: kimlik + kisi_disa eylemleri etiketli (roles.php ek işlem kutusu)', ($satir['actions']['kimlik']['permission'] ?? '') === 'attendance.monthly_timesheet.kimlik' && str_starts_with((string)($satir['actions']['kimlik']['label'] ?? ''), 'Kimlik bilgileri') && ($satir['actions']['kisi_disa']['permission'] ?? '') === 'attendance.monthly_timesheet.kisi_disa' && str_starts_with((string)($satir['actions']['kisi_disa']['label'] ?? ''), 'Kişiler listesi'), json_encode($satir['actions'] ?? null, JSON_UNESCAPED_UNICODE));
$ADMIN = true; $GRANTS = [];
ok('yönetici → kimlik + kisi_disa AÇIK', pg_kimlik_can() && pg_kisi_disa_can());
$ADMIN = false;
$GRANTS = role_pdks_expand_permissions(['attendance.daily_reports', 'attendance.employees', 'users.admin', 'reports.export']);
ok('ESKİ rol (günlük rapor + personel + users.admin) → sayfa açık, kimlik / kisi_disa KAPALI', role_pdks_can('monthly_timesheet') && !pg_kimlik_can() && !pg_kisi_disa_can());
$GRANTS = role_pdks_expand_permissions(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.edit', 'attendance.monthly_timesheet.iban']);
ok('ayrıntılı rol read + edit + iban (yeni kutular yok) → kimlik / kisi_disa KAPALI', pg_iban_can() && !pg_kimlik_can() && !pg_kisi_disa_can());
$GRANTS = role_pdks_expand_permissions(['role.permissions.detailed', 'attendance.monthly_timesheet.kimlik', 'attendance.monthly_timesheet.kisi_disa']);
ok('yalnız yeni kutular (read YOK) → KAPALI (Gör şart)', !pg_kimlik_can() && !pg_kisi_disa_can());
$GRANTS = role_pdks_expand_permissions(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.kimlik']);
ok('read + kimlik → kimlik AÇIK, kisi_disa KAPALI (bağımsız kutular)', pg_kimlik_can() && !pg_kisi_disa_can());
$GRANTS = role_pdks_expand_permissions(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.kisi_disa']);
ok('read + kisi_disa → kisi_disa AÇIK, kimlik KAPALI', pg_kisi_disa_can() && !pg_kimlik_can());
$GRANTS = []; $ADMIN = false;
$tohum = oku('config/helpers.php');
ok('kurulum tohumu kimlik / kisi_disa anahtarlarını İÇERMEZ', !str_contains($tohum, 'monthly_timesheet.kimlik') && !str_contains($tohum, 'monthly_timesheet.kisi_disa'));

// ───────────────────────── 3. ŞEMA ─────────────────────────
echo "\n=== 3. Şema / migrate ===\n";
$ddl = pg_tablolar()['puantaj_giris_kisiler'];
ok('CREATE: tc VARCHAR(11) · dogum_tarihi DATE · cinsiyet VARCHAR(1) · medeni_hal VARCHAR(10) — hepsi NULL', (bool)preg_match('/`tc`\s+VARCHAR\(11\)\s+NULL/', $ddl) && (bool)preg_match('/`dogum_tarihi`\s+DATE\s+NULL/', $ddl) && (bool)preg_match('/`cinsiyet`\s+VARCHAR\(1\)\s+NULL/', $ddl) && (bool)preg_match('/`medeni_hal`\s+VARCHAR\(10\)\s+NULL/', $ddl));
$eski = new PDO('sqlite::memory:'); $eski->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$eski->exec('CREATE TABLE puantaj_giris_kisiler (id INTEGER PRIMARY KEY, ad TEXT, gorev TEXT, cavus_id INT, iban TEXT, depo TEXT, aktif INT, sira INT)');
$eski->exec('CREATE TABLE puantaj_giris_gunler (id INTEGER PRIMARY KEY, kisi_id INT, tarih TEXT, kod TEXT)');
$eski->exec("INSERT INTO puantaj_giris_kisiler (id, ad, gorev, depo, aktif, sira) VALUES (1, 'Örnek Kişi A', 'Paketçi', 'Depo A', 1, 0)");
ok('v619 şeması (kimlik yok): pg_kimlik_kolon_var false', !pg_kimlik_kolon_var($eski));
$cagri = [];
$GLOBALS['_pg_ddl_calistir'] = function (PDO $pdo, string $ad, string $d) use (&$cagri): void { $cagri[] = $d; $pdo->exec($d); };
$r1 = pg_migrate($eski); $r2 = pg_migrate($eski);
unset($GLOBALS['_pg_ddl_calistir']);
ok('pg_migrate: yalnız 4 ADD COLUMN (tc, dogum_tarihi, cinsiyet, medeni_hal); FK/DROP yok; 2. çalıştırma hepsi "var"', $cagri === ['ALTER TABLE `puantaj_giris_kisiler` ADD COLUMN `tc` VARCHAR(11) NULL DEFAULT NULL', 'ALTER TABLE `puantaj_giris_kisiler` ADD COLUMN `dogum_tarihi` DATE NULL DEFAULT NULL', 'ALTER TABLE `puantaj_giris_kisiler` ADD COLUMN `cinsiyet` VARCHAR(1) NULL DEFAULT NULL', 'ALTER TABLE `puantaj_giris_kisiler` ADD COLUMN `medeni_hal` VARCHAR(10) NULL DEFAULT NULL'] && array_column($r2, 'durum') === array_fill(0, 8, 'var') && in_array(['tablo' => 'puantaj_giris_kisiler.tc', 'durum' => 'olusturuldu', 'mesaj' => 'Kolon eklendi.'], $r1, true), json_encode([$cagri, $r1], JSON_UNESCAPED_UNICODE));
ok('migrate sonrası mevcut kişi korunur, kimlik NULL; pg_kimlik_kolon_var true', pg_kimlik_kolon_var($eski) && $eski->query('SELECT ad, tc, dogum_tarihi FROM puantaj_giris_kisiler WHERE id = 1')->fetch(PDO::FETCH_ASSOC) === ['ad' => 'Örnek Kişi A', 'tc' => null, 'dogum_tarihi' => null]);
$mig = oku('migrate.php');
ok('migrate.php kartı: kimlik kolonlarını anlatır + "✓ Kimlik bilgisi kolonları var / ✗ … eksik"', str_contains($mig, '<code>tc</code> (VARCHAR(11))') && str_contains($mig, '✓ Kimlik bilgisi kolonları var') && str_contains($mig, '✗ Kimlik bilgisi kolonları eksik'));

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
$KA = ['tc' => $TC1, 'dogum_tarihi' => '1990-12-31', 'cinsiyet' => 'K', 'medeni_hal' => 'evli'];
$GB = ['admin' => true, 'ay' => $bu, 'giris' => true, 'depo' => 'Depo A', 'allowed' => ['Depo A'],
    'foremen' => [[11, 'Örnek Çavuş 1', 1]],
    'giris_kisiler' => [
        [1, 'Örnek Kişi A', 'Paketçi', 'Depo A', 1, 0, 11, '', $KA],
        [2, 'Örnek Kişi B', '', 'Depo A', 1, 0, 0, '', []],
        [3, 'Örnek Kişi C', 'Başka depo', 'Depo B', 1, 0, 0, '', []],
        [4, 'Örnek Kişi D', 'Ayrıldı', 'Depo A', 0, 0, 0, '', ['tc' => $TC3]],
    ],
    'giris_gunler' => [[1, 2, 'X']]];
$R = ['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.edit'];
$edP = izin($R);
$kmP = izin(array_merge($R, ['attendance.monthly_timesheet.kimlik']));
$dsP = izin(array_merge($R, ['attendance.monthly_timesheet.kisi_disa']));
$K = ['ay' => $bu, 'sekme' => 'giris', 'gorunum' => 'kisiler'];

$p = sayfa_calistir('puantaj_cizelgesi.php', $K, $GB);
ok('yönetici Kişiler: rc 0, uyarı yok', $p['rc'] === 0 && uyarisiz($p), $p['err'] . substr($p['out'], 0, 200));
ok('başlık: ID · Ad Soyad · TC Kimlik No · Doğum Tarihi · Cinsiyet · Medeni Hal · Görev', (bool)preg_match('/<th scope="col" class="pk-id"[^>]*>ID<\/th>\s*<th scope="col">Ad Soyad<\/th>\s*<th scope="col">TC Kimlik No<\/th><th scope="col">Doğum Tarihi<\/th><th scope="col">Cinsiyet<\/th><th scope="col">Medeni Hal<\/th>\s*<th scope="col">Görev<\/th>/', $p['out']));
ok('satır A: ID 1, TC, 31.12.1990, Kadın, Evli; data-tc/dogum(ISO)/cinsiyet/medeni öznitelikleri', str_contains($p['out'], '<td class="pk-id" data-label="ID">1</td>') && str_contains($p['out'], '<td class="pk-tc" data-label="TC">' . $TC1 . '</td>') && str_contains($p['out'], '<td class="pk-dogum" data-label="Doğum">31.12.1990</td>') && str_contains($p['out'], '>Kadın</td>') && str_contains($p['out'], '>Evli</td>') && str_contains($p['out'], 'data-tc="' . $TC1 . '" data-dogum="1990-12-31" data-cinsiyet="K" data-medeni="evli"'));
ok('satır B (kimlik yok): dört hücre "—"; başka depo kişisi (C) görünmez', (bool)preg_match('/data-pk-satir="2".*?<td class="pk-tc" data-label="TC"><span class="pk-yok">—<\/span><\/td>/s', $p['out']) && !str_contains($p['out'], 'Örnek Kişi C'));
ok('kişi penceresi: #pgTc (11 hane, numeric) · #pgDogum (date, max bugün) · #pgCinsiyet · #pgMedeni — Ad Soyad ile Görev ARASINDA', (bool)preg_match('/id="pgAd"[^>]*>\s*<div class="pg-pen-cift">.*?id="pgTc"[^>]*maxlength="11"[^>]*inputmode="numeric".*?id="pgDogum" min="1900-01-01" max="' . date('Y-m-d') . '".*?id="pgCinsiyet".*?<option value="K">Kadın<\/option>.*?id="pgMedeni".*?<option value="bosanmis">Boşanmış<\/option>.*?<label for="pgGorev">/s', $p['out']));
ok('Kişiler üst çubuk (yönetici): Excel indir menüsü (gorunum=kisiler&csv / &xlsx) + Yazdır (yazdir?…gorunum=kisiler)', (bool)preg_match('/puantaj_cizelgesi\.php\?sekme=giris&amp;gorunum=kisiler[^"]*csv=1/', $p['out']) && (bool)preg_match('/puantaj_cizelgesi\.php\?sekme=giris&amp;gorunum=kisiler[^"]*xlsx=1/', $p['out']) && (bool)preg_match('/class="btn btn-sm btn-ghost pk-yazdir"[^>]*href="puantaj_cizelgesi_yazdir\.php\?sekme=giris&amp;gorunum=kisiler/', $p['out']));
ok('Excel penceresi: «Excel\'den ekle / güncelle»; Güncelleme listesi (guncelleme=1) + Boş şablon (sablon=1); önizlemede ID + Kimlik sütunları', str_contains($p['out'], "Excel'den ekle / güncelle") && str_contains($p['out'], 'href="puantaj_cizelgesi.php?sekme=giris&amp;guncelleme=1" data-pk-guncelleme>⬇ Güncelleme listesi') && str_contains($p['out'], 'data-pk-sablon>⬇ Boş şablon') && str_contains($p['out'], '<th scope="col">Sıra</th><th scope="col">ID</th>') && str_contains($p['out'], 'data-pk-kimlik-sut>Kimlik</th>'));

$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['admin' => false, 'perms' => array_merge($edP, ['reports.export'])]));
ok('edit rolü (yeni kutular YOK): Kişiler açılır + ID sütunu; kimlik sütunu / data-tc / #pgTc / TC değeri YOK', $p['rc'] === 0 && str_contains($p['out'], 'pk-tablo') && str_contains($p['out'], 'class="pk-id"') && !str_contains($p['out'], 'TC Kimlik') && !str_contains($p['out'], 'data-tc') && !str_contains($p['out'], 'pgTc') && !str_contains($p['out'], $TC1) && !str_contains($p['out'], 'data-pk-kimlik-sut'), substr($p['out'], 0, 200) . $p['err']);
ok('edit rolü (kisi_disa YOK): Excel indir / Yazdır / Güncelleme listesi YOK; Boş şablon VAR', !str_contains($p['out'], 'gorunum=kisiler&amp;csv') && !str_contains($p['out'], 'gorunum=kisiler&amp;xlsx') && !str_contains($p['out'], 'pk-yazdir') && !str_contains($p['out'], 'data-pk-guncelleme') && str_contains($p['out'], 'data-pk-sablon'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['admin' => false, 'perms' => $kmP]));
ok('edit + kimlik kutulu rol: kimlik sütunları + değer + #pgTc görünür', $p['rc'] === 0 && str_contains($p['out'], '<th scope="col">TC Kimlik No</th>') && str_contains($p['out'], $TC1) && str_contains($p['out'], 'id="pgTc"'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['admin' => false, 'perms' => array_merge($dsP, ['reports.export'])]));
ok('edit + kisi_disa + reports.export: Excel indir + Yazdır + Güncelleme listesi görünür (kimlik yine YOK)', str_contains($p['out'], 'gorunum=kisiler&amp;xlsx=1') && str_contains($p['out'], 'pk-yazdir') && str_contains($p['out'], 'data-pk-guncelleme') && !str_contains($p['out'], $TC1));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['admin' => false, 'perms' => $dsP]));
ok('edit + kisi_disa ama reports.export YOK: Yazdır var; Excel indir + Güncelleme listesi YOK', str_contains($p['out'], 'pk-yazdir') && !str_contains($p['out'], 'gorunum=kisiler&amp;xlsx=1') && !str_contains($p['out'], 'data-pk-guncelleme'), substr($p['out'], 0, 100));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K, array_merge($GB, ['kimlik_yok' => true]));
ok('kimlik kolonları KURULU DEĞİL (yönetici): sayfa çalışır, kimlik arayüzü tamamen gizli', $p['rc'] === 0 && uyarisiz($p) && str_contains($p['out'], 'pk-tablo') && !str_contains($p['out'], 'TC Kimlik') && !str_contains($p['out'], 'pgTc') && !str_contains($p['out'], 'data-pk-kimlik-sut'), $p['err']);
// Puantaj ızgarası / dışa aktarımı / yazdırması kimlik GÖSTERMEZ
$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris'], $GB);
ok('Puantaj ızgarası (yönetici): TC / doğum / data-tc / #pgTc / "TC Kimlik" YOK', $p['rc'] === 0 && str_contains($p['out'], 'pc-grid') && !str_contains($p['out'], $TC1) && !str_contains($p['out'], '31.12.1990') && !str_contains($p['out'], 'data-tc') && !str_contains($p['out'], 'pgTc') && !str_contains($p['out'], 'TC Kimlik'));
$p = sayfa_calistir('puantaj_cizelgesi.php', ['ay' => $bu, 'sekme' => 'giris', 'csv' => '1'], $GB);
ok('Puantaj CSV (yönetici): kimlik sütunu / değeri YOK', $p['rc'] === 0 && str_contains($p['out'], 'Ad Soyad') && !str_contains($p['out'], 'TC Kimlik') && !str_contains($p['out'], $TC1) && !str_contains($p['out'], '31.12.1990'));
$p = sayfa_calistir('puantaj_cizelgesi_yazdir.php', ['ay' => $bu, 'sekme' => 'giris'], $GB);
ok('Puantaj yazdırma (yönetici): kimlik YOK', $p['rc'] === 0 && str_contains($p['out'], 'PUANTAJ GİRİŞİ') && !str_contains($p['out'], 'KİŞİLER') && !str_contains($p['out'], $TC1) && !str_contains($p['out'], 'TC Kimlik'));

// ───────────────────────── 5. YAZMA UCU ─────────────────────────
echo "\n=== 5. Yazma ucu puantaj_giris_kaydet.php ===\n";
function giris_post(array $post, array $opt = []): array
{
    global $GB;
    $r = sayfa_calistir('puantaj_giris_kaydet.php', [], array_merge($GB, ['dump_giris' => true, 'post' => ['csrf' => 'testcsrf'] + $post], $opt));
    $r['json'] = json_decode($r['out'], true);
    $r['kimlik'] = preg_match('/GIRIS_KIMLIK: (.*)/', $r['err'], $m) ? json_decode($m[1], true) : null;
    $r['kisiler'] = preg_match('/GIRIS_KISILER: (.*)/', $r['err'], $m) ? json_decode($m[1], true) : null;
    $r['audit'] = implode("\n", preg_grep('/^AUDIT:/', explode("\n", $r['err'])));
    return $r;
}
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'gorev' => '', 'tc' => $TC2, 'dogum_tarihi' => '1985-02-01', 'cinsiyet' => 'E', 'medeni_hal' => 'bekar']);
$yid = (string)($k['json']['kisi_id'] ?? '');
ok('kisi_ekle + kimlik → ok; dört alan kaydedilir', ($k['json']['ok'] ?? false) === true && ($k['kimlik'][$yid] ?? null) === ['tc' => $TC2, 'dogum_tarihi' => '1985-02-01', 'cinsiyet' => 'E', 'medeni_hal' => 'bekar'], $k['out'] . $k['err']);
ok('kisi_ekle audit: kimlik_alanlari (yalnız ADLAR), TC / tarih DEĞERİ YOK', str_contains($k['audit'], '"kimlik_alanlari":["tc","dogum_tarihi","cinsiyet","medeni_hal"]') && !str_contains($k['audit'], $TC2) && !str_contains($k['audit'], '1985'), $k['audit']);
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'tc' => '12345678901']);
ok('kisi_ekle + hatalı TC → 400, kişi EKLENMEZ, audit yok', ($k['json']['ok'] ?? true) === false && str_contains((string)($k['json']['error'] ?? ''), 'TC') && count($k['kisiler'] ?? []) === 4 && $k['audit'] === '', $k['out']);
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'dogum_tarihi' => '2999-01-01']);
ok('kisi_ekle + gelecek doğum tarihi → 400', ($k['json']['ok'] ?? true) === false && str_contains((string)($k['json']['error'] ?? ''), 'Doğum'));
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'tc' => $TC1, 'dogum_tarihi' => '1991-01-01', 'cinsiyet' => 'K', 'medeni_hal' => 'evli']);
ok('kisi_duzenle: yalnız doğum değişir; audit kimlik_degisen ["dogum_tarihi"], değer YOK', ($k['json']['islem'] ?? '') === 'update' && $k['kimlik']['1']['dogum_tarihi'] === '1991-01-01' && $k['kimlik']['1']['tc'] === $TC1 && str_contains($k['audit'], '"kimlik_degisen":["dogum_tarihi"]') && !str_contains($k['audit'], '1991') && !str_contains($k['audit'], $TC1), $k['out'] . $k['audit']);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'tc' => $TC1, 'dogum_tarihi' => '1990-12-31', 'cinsiyet' => 'K', 'medeni_hal' => 'evli'], ['giris_kisiler' => [[1, 'ÖRNEK KİŞİ A', 'PAKETÇİ', 'Depo A', 1, 0, 11, '', $KA]]]);
ok('kisi_duzenle: aynı değerler → "degismedi", audit yok', ($k['json']['islem'] ?? '') === 'degismedi' && $k['audit'] === '');
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'tc' => '', 'cinsiyet' => '']);
ok("kisi_duzenle: tc '' + cinsiyet '' → silinir (NULL); gönderilmeyen doğum/medeni KORUNUR", ($k['json']['ok'] ?? false) === true && $k['kimlik']['1'] === ['tc' => null, 'dogum_tarihi' => '1990-12-31', 'cinsiyet' => null, 'medeni_hal' => 'evli'], json_encode($k['kimlik']['1'] ?? null));
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A2', 'gorev' => 'Paketçi']);
ok('kisi_duzenle: kimlik alanları GÖNDERİLMEZSE (ızgara penceresi) kimlik DEĞİŞMEZ', ($k['json']['ok'] ?? false) === true && $k['kimlik']['1'] === ['tc' => $TC1, 'dogum_tarihi' => '1990-12-31', 'cinsiyet' => 'K', 'medeni_hal' => 'evli']);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'medeni_hal' => 'nişanlı']);
ok('kisi_duzenle: hatalı medeni hal → 400, hiçbir alan değişmez', ($k['json']['ok'] ?? true) === false && $k['kimlik']['1']['medeni_hal'] === 'evli' && $k['audit'] === '');
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'tc' => ''], ['admin' => false, 'perms' => $edP]);
ok('kimlik izni OLMAYAN edit rolü tc alanı gönderirse → 403, TC silinmez', ($k['json']['ok'] ?? true) === false && ($k['json']['code'] ?? 0) === 403 && $k['kimlik']['1']['tc'] === $TC1, $k['out']);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A3', 'gorev' => 'Paketçi'], ['admin' => false, 'perms' => $edP]);
ok('kimlik izni OLMAYAN rol kimlik alanı OLMADAN düzenler → ok, kimlik korunur', ($k['json']['ok'] ?? false) === true && $k['kimlik']['1']['tc'] === $TC1);
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'cinsiyet' => 'Erkek'], ['admin' => false, 'perms' => $kmP]);
ok('kimlik kutulu edit rolü: kisi_ekle + cinsiyet "Erkek" → E', ($k['json']['ok'] ?? false) === true && ($k['kimlik'][(string)$k['json']['kisi_id']]['cinsiyet'] ?? null) === 'E');
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'tc' => ['x']]);
ok('tc dizi → 400 "Geçersiz kimlik bilgisi"', ($k['json']['ok'] ?? true) === false && ($k['json']['error'] ?? '') === 'Geçersiz kimlik bilgisi.');
$KY = ['kimlik_yok' => true, 'giris_kisiler' => [[1, 'Örnek Kişi A', 'Paketçi', 'Depo A', 1, 0, 11, '']]];
$k = giris_post(['action' => 'kisi_ekle', 'ad' => 'Örnek Kişi Y', 'tc' => $TC2], $KY);
ok('kimlik kolonları YOK + TC değeri → 400 "migrate.php", eklenmez', ($k['json']['ok'] ?? true) === false && str_contains((string)$k['json']['error'], 'migrate.php') && count($k['kisiler'] ?? []) === 1, $k['out']);
$k = giris_post(['action' => 'kisi_duzenle', 'kisi_id' => '1', 'ad' => 'Örnek Kişi A9', 'gorev' => 'Paketçi', 'tc' => '', 'cinsiyet' => ''], $KY);
ok("kimlik kolonları YOK + boş değerler → düzenleme yine yapılır (ok)", ($k['json']['ok'] ?? false) === true && $k['json']['islem'] === 'update', $k['out']);

// ───────────────────────── 6. KİŞİLER DIŞA AKTARIM / YAZDIR ─────────────────────────
echo "\n=== 6. Kişiler Excel / CSV / yazdır ===\n";
function csv_oku(string $out): array
{
    $ic = substr($out, 0, 3) === "\xEF\xBB\xBF" ? substr($out, 3) : $out;
    return array_map(fn($s) => str_getcsv($s, ';', '"', '\\'), preg_split('/\r?\n/', trim($ic)));
}
$p = sayfa_calistir('puantaj_cizelgesi.php', $K + ['csv' => '1'], $GB);
$c = csv_oku($p['out']);
ok('Kişiler CSV (yönetici): BOM; başlık ID · Ad Soyad · TC · Doğum · Cinsiyet · Medeni · Görev · IBAN · Çavuş · Durum · Gün Kaydı', $p['rc'] === 0 && str_starts_with($p['out'], "\xEF\xBB\xBF") && $c[0] === ['ID', 'Ad Soyad', 'TC Kimlik No', 'Doğum Tarihi', 'Cinsiyet', 'Medeni Hal', 'Görev', 'IBAN', 'Çavuş', 'Durum', 'Gün Kaydı'], json_encode($c[0] ?? null, JSON_UNESCAPED_UNICODE) . $p['err']);
$satA = null; foreach ($c as $r) if (($r[0] ?? '') === '1') $satA = $r;
ok('Kişiler CSV satır A: 1 · Örnek Kişi A · TC · 31.12.1990 · Kadın · Evli · Paketçi · Örnek Çavuş 1 · Aktif · 1; pasif D dahil, Depo B kişisi YOK', $satA === ['1', 'Örnek Kişi A', $TC1, '31.12.1990', 'Kadın', 'Evli', 'Paketçi', '', 'Örnek Çavuş 1', 'Aktif', '1'] && count($c) === 4 && !str_contains($p['out'], 'Örnek Kişi C') && str_contains($p['out'], 'Pasif'), json_encode($c, JSON_UNESCAPED_UNICODE));
ok('Kişiler CSV audit: export_audit (puantaj_giris_kisiler, csv); kişi adı / TC YOK', str_contains($p['err'], 'puantaj_giris_kisiler') && !preg_match('/AUDIT:.*(' . $TC1 . '|Örnek Kişi)/u', $p['err']), $p['err']);
$p = sayfa_calistir('puantaj_cizelgesi.php', $K + ['csv' => '1', 'durum' => 'aktif'], $GB);
ok('Kişiler CSV süzgeç: durum=aktif → pasif D YOK', $p['rc'] === 0 && !str_contains($p['out'], 'Örnek Kişi D') && str_contains($p['out'], 'Örnek Kişi B'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K + ['csv' => '1'], array_merge($GB, ['giris_kisiler' => [[1, '=HYPERLINK("http://x")', '+görev', 'Depo A', 1, 0, 0, '', []]]]));
ok("Kişiler CSV: formül gibi başlayan metne ' öneki (enjeksiyon koruması)", str_contains($p['out'], "'=HYPERLINK") && str_contains($p['out'], "'+görev"), substr($p['out'], 0, 300));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K + ['csv' => '1'], array_merge($GB, ['admin' => false, 'perms' => array_merge($dsP, ['reports.export'])]));
$c = csv_oku($p['out']);
ok('Kişiler CSV (kisi_disa, kimlik YOK): kimlik sütunu / TC YOK', $p['rc'] === 0 && $c[0] === ['ID', 'Ad Soyad', 'Görev', 'Çavuş', 'Durum', 'Gün Kaydı'] && !str_contains($p['out'], $TC1), json_encode($c[0] ?? null, JSON_UNESCAPED_UNICODE));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K + ['csv' => '1'], array_merge($GB, ['admin' => false, 'perms' => array_merge($kmP, ['reports.export'])]));
ok('Kişiler CSV (kimlik var, kisi_disa YOK) → 403', $p['rc'] !== 0 && str_contains($p['out'] . $p['err'], 'Kişiler listesini dışa aktarma yetkiniz yok') && !str_contains($p['out'], $TC1));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K + ['csv' => '1'], array_merge($GB, ['admin' => false, 'perms' => $dsP]));
ok('Kişiler CSV (kisi_disa var, reports.export YOK) → 403', $p['rc'] !== 0 && !str_contains($p['out'], 'Ad Soyad'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $K + ['xlsx' => '1'], $GB);
$xl = null;
if (str_starts_with($p['out'], 'PK')) {
    $tmp = tempnam(sys_get_temp_dir(), 'pgkm_') . '.xlsx'; file_put_contents($tmp, $p['out']);
    $ws = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet(); @unlink($tmp);
    $xl = ['a1' => (string)$ws->getCell('A1')->getValue(), 'bas' => [], 'a' => []];
    for ($r = 1; $r <= 8; $r++) {
        if ((string)$ws->getCell([1, $r])->getValue() === 'ID') for ($j = 1; $j <= 10; $j++) $xl['bas'][] = (string)$ws->getCell([$j, $r])->getValue();
        if ((string)$ws->getCell([2, $r])->getValue() === 'Örnek Kişi A') for ($j = 1; $j <= 6; $j++) $xl['a'][] = (string)$ws->getCell([$j, $r])->getFormattedValue();
    }
}
ok('Kişiler XLSX: başlık "Puantaj Girişi — Kişiler"; sütunlar CSV ile aynı; TC METİN (baştaki sıfır/bilimsel gösterim yok), tarih 31.12.1990', $xl !== null && $xl['a1'] === 'Puantaj Girişi — Kişiler' && $xl['bas'] === ['ID', 'Ad Soyad', 'TC Kimlik No', 'Doğum Tarihi', 'Cinsiyet', 'Medeni Hal', 'Görev', 'IBAN', 'Çavuş', 'Durum'] && ($xl['a'][2] ?? '') === $TC1 && ($xl['a'][3] ?? '') === '31.12.1990', json_encode($xl, JSON_UNESCAPED_UNICODE) . substr($p['out'], 0, 100));
$p = sayfa_calistir('puantaj_cizelgesi_yazdir.php', $K, $GB);
ok('Kişiler yazdır (yönetici): "PUANTAJ GİRİŞİ — KİŞİLER"; ID/TC/Kadın; pasif dahil; Depo B YOK; toplam 3 kişi', $p['rc'] === 0 && uyarisiz($p) && str_contains($p['out'], 'PUANTAJ GİRİŞİ — KİŞİLER') && str_contains($p['out'], '<td class="pcy-k-tc">' . $TC1 . '</td>') && str_contains($p['out'], 'Kadın') && str_contains($p['out'], 'Örnek Kişi D') && !str_contains($p['out'], 'Örnek Kişi C') && str_contains($p['out'], 'Toplam 3 kişi') && !str_contains($p['out'], 'pcy-tablo'), $p['err'] . substr($p['out'], 0, 300));
$p = sayfa_calistir('puantaj_cizelgesi_yazdir.php', $K + ['q' => 'kişi b'], $GB);
ok('Kişiler yazdır: arama süzgeci (q) uygulanır → yalnız B', str_contains($p['out'], 'Örnek Kişi B') && !str_contains($p['out'], 'Örnek Kişi A<') && str_contains($p['out'], 'Toplam 1 kişi'));
$p = sayfa_calistir('puantaj_cizelgesi_yazdir.php', $K, array_merge($GB, ['admin' => false, 'perms' => $dsP]));
ok('Kişiler yazdır (kisi_disa, kimlik YOK): açılır, TC YOK', $p['rc'] === 0 && str_contains($p['out'], 'KİŞİLER') && !str_contains($p['out'], $TC1) && !str_contains($p['out'], 'TC Kimlik'));
$p = sayfa_calistir('puantaj_cizelgesi_yazdir.php', $K, array_merge($GB, ['admin' => false, 'perms' => $kmP]));
ok('Kişiler yazdır (kisi_disa YOK) → forbidden', $p['rc'] !== 0 && str_contains($p['out'] . $p['err'], 'yazdırma yetkiniz yok') && !str_contains($p['out'], $TC1));

// ───────────────────────── 7. GÜNCELLEME LİSTESİ ─────────────────────────
echo "\n=== 7. Excel güncelleme listesi (ID) + geri yükleme ===\n";
$G = ['sekme' => 'giris', 'guncelleme' => '1'];
$p = sayfa_calistir('puantaj_cizelgesi.php', $G, $GB);
$gl = null; $GLDOSYA = tempnam(sys_get_temp_dir(), 'pggl_') . '.xlsx';
if (str_starts_with($p['out'], 'PK')) {
    file_put_contents($GLDOSYA, $p['out']);
    $ss = \PhpOffice\PhpSpreadsheet\IOFactory::load($GLDOSYA);
    $ws = $ss->getSheet(0);
    $gl = ['sayfalar' => $ss->getSheetNames(), 'satirlar' => []];
    for ($r = 1; $r <= 6; $r++) { $s = []; for ($j = 1; $j <= 8; $j++) $s[] = (string)$ws->getCell([$j, $r])->getValue(); if (implode('', $s) !== '') $gl['satirlar'][] = $s; }
    $gl['tip'] = $ws->getCell('C2')->getDataType();
}
ok('güncelleme listesi (yönetici): xlsx; sayfalar [Kişiler, Açıklama]; başlık ID · Ad Soyad · TC · Doğum · Cinsiyet · Medeni · Görev · IBAN?/Çavuş', $gl !== null && $gl['sayfalar'] === ['Kişiler', 'Açıklama'] && array_slice($gl['satirlar'][0], 0, 7) === ['ID', 'Ad Soyad', 'TC Kimlik No', 'Doğum Tarihi', 'Cinsiyet', 'Medeni Hal', 'Görev'], json_encode($gl, JSON_UNESCAPED_UNICODE) . substr($p['out'], 0, 200) . $p['err']);
ok('güncelleme listesi: YALNIZ AKTİF + görünür depo kişileri (A, B; pasif D ve Depo B kişisi YOK); A: 1 · TC (metin) · 31.12.1990 · Kadın · Evli', $gl !== null && count($gl['satirlar']) === 3 && array_slice($gl['satirlar'][1], 0, 7) === ['1', 'Örnek Kişi A', $TC1, '31.12.1990', 'Kadın', 'Evli', 'Paketçi'] && $gl['satirlar'][2][0] === '2' && $gl['tip'] === 's', json_encode($gl, JSON_UNESCAPED_UNICODE));
ok('güncelleme listesi audit: export_audit puantaj_giris_guncelleme_listesi; kişi adı / TC YOK', str_contains($p['err'], 'puantaj_giris_guncelleme_listesi') && !preg_match('/AUDIT:.*(' . $TC1 . '|Örnek Kişi)/u', $p['err']));
$p = sayfa_calistir('puantaj_cizelgesi.php', $G, array_merge($GB, ['admin' => false, 'perms' => array_merge($edP, ['reports.export'])]));
ok('güncelleme listesi: kisi_disa YOK → forbidden', $p['rc'] !== 0 && !str_starts_with($p['out'], 'PK'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $G, array_merge($GB, ['admin' => false, 'perms' => $dsP]));
ok('güncelleme listesi: reports.export YOK → forbidden', $p['rc'] !== 0 && !str_starts_with($p['out'], 'PK'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $G, array_merge($GB, ['admin' => false, 'perms' => izin(['role.permissions.detailed', 'attendance.monthly_timesheet.read', 'attendance.monthly_timesheet.kisi_disa']) + ['x' => 'reports.export']]));
ok('güncelleme listesi: edit (Düzenle) YOK → forbidden', $p['rc'] !== 0 && !str_starts_with($p['out'], 'PK'));
$p = sayfa_calistir('puantaj_cizelgesi.php', $G, array_merge($GB, ['admin' => false, 'perms' => array_merge($dsP, ['reports.export'])]));
$glk = null;
if (str_starts_with($p['out'], 'PK')) { $t = tempnam(sys_get_temp_dir(), 'pggk_') . '.xlsx'; file_put_contents($t, $p['out']); $w = \PhpOffice\PhpSpreadsheet\IOFactory::load($t)->getSheet(0); @unlink($t); $glk = []; for ($j = 1; $j <= 6; $j++) $glk[] = (string)$w->getCell([$j, 1])->getValue(); }
ok('güncelleme listesi (kisi_disa + export, kimlik YOK): kimlik sütunları YOK (ID · Ad Soyad · Görev · Çavuş)', $glk !== null && array_slice($glk, 0, 4) === ['ID', 'Ad Soyad', 'Görev', 'Çavuş'] && !in_array('TC Kimlik No', $glk, true), json_encode($glk, JSON_UNESCAPED_UNICODE));

// Geri yükleme: güncelleme listesini düzenle → önizle → ekle
function giris_dosya_post(string $eylem, string $yol, string $ad, array $opt = []): array
{
    return giris_post(['action' => $eylem], array_merge($opt, ['files' => ['dosya' => ['name' => $ad, 'tmp_name' => $yol]]]));
}
$duz = null;
if (is_file($GLDOSYA) && filesize($GLDOSYA) > 0) {
    $ss = \PhpOffice\PhpSpreadsheet\IOFactory::load($GLDOSYA);
    $ws = $ss->getSheet(0);
    $T = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
    $ws->setCellValueExplicit('D2', '01.01.1991', $T);          // A: doğum değişir
    $ws->setCellValueExplicit('F2', '', $T);                    // A: medeni hal temizlenir
    $ws->setCellValueExplicit('C3', $TC2, $T);                  // B: TC eklenir
    $ws->setCellValueExplicit('E3', 'Erkek', $T);               // B: cinsiyet eklenir
    $ws->setCellValueExplicit('B4', 'Örnek Kişi Yeni', $T);     // ID'siz satır → YENİ kişi
    $ws->setCellValueExplicit('C4', $TC3, $T);
    $ws->setCellValueExplicit('A5', '999', $T);                 // bilinmeyen ID → atlanır (eklenmez)
    $ws->setCellValueExplicit('B5', 'Örnek Kişi Hayalet', $T);
    $ws->setCellValueExplicit('A6', '3', $T);                   // başka depo kişisinin ID'si → atlanır
    $ws->setCellValueExplicit('B6', 'Örnek Kişi C2', $T);
    $duz = tempnam(sys_get_temp_dir(), 'pgdz_') . '.xlsx';
    \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($ss, 'Xlsx')->save($duz);
}
$on = $duz ? giris_dosya_post('excel_onizle', $duz, 'liste.xlsx') : ['json' => null, 'out' => 'dosya yok'];
$oz = $on['json']['ozet'] ?? [];
ok('önizleme: toplam 5 · yeni 1 · güncellenecek 2 · ID bulunamadı 2 · kimlik hatalı 0', ($on['json']['ok'] ?? false) === true && ($oz['toplam'] ?? 0) === 5 && ($oz['gecerli'] ?? 0) === 1 && ($oz['guncelle'] ?? 0) === 2 && ($oz['id_yok'] ?? 0) === 2 && ($oz['kimlik_hatali'] ?? -1) === 0, $on['out'] . ($on['err'] ?? ''));
$ilk = $on['json']['ilk'] ?? [];
ok('önizleme satırları: A guncelle (doğum tarihi, medeni hal), B guncelle (TC, cinsiyet), yeni gecerli, 999 id_yok, 3 id_yok; KAYDETMEZ', array_column($ilk, 'durum') === ['guncelle', 'guncelle', 'gecerli', 'id_yok', 'id_yok'] && ($ilk[0]['degisen'] ?? []) === ['doğum tarihi', 'medeni hal'] && ($ilk[1]['degisen'] ?? []) === ['TC', 'cinsiyet'] && ($ilk[0]['id'] ?? 0) === 1 && ($ilk[3]['id_ham'] ?? '') === '999' && count($on['kisiler'] ?? []) === 4, json_encode($ilk, JSON_UNESCAPED_UNICODE));
$ek = $duz ? giris_dosya_post('excel_ekle', $duz, 'liste.xlsx') : ['json' => null, 'out' => 'dosya yok', 'kimlik' => [], 'kisiler' => [], 'audit' => ''];
ok('excel_ekle: eklenen 1, guncellenen 2, atlanan 2', ($ek['json']['ok'] ?? false) === true && ($ek['json']['eklenen'] ?? 0) === 1 && ($ek['json']['guncellenen'] ?? 0) === 2 && ($ek['json']['atlanan'] ?? 0) === 2, $ek['out']);
ok('A güncellendi: doğum 1991-01-01, medeni hal NULL (boş hücre = temizle), TC + cinsiyet aynı', ($ek['kimlik']['1'] ?? null) === ['tc' => $TC1, 'dogum_tarihi' => '1991-01-01', 'cinsiyet' => 'K', 'medeni_hal' => null], json_encode($ek['kimlik'] ?? null));
ok('B güncellendi: TC + cinsiyet E; ad/görev aynı', ($ek['kimlik']['2']['tc'] ?? null) === $TC2 && ($ek['kimlik']['2']['cinsiyet'] ?? null) === 'E');
$adlar = array_column($ek['kisiler'] ?? [], 'ad', 'id');
ok('yeni kişi eklendi (TC ile); 999 ve başka depo ID\'si EKLENMEDİ; Depo B kişisi (3) DEĞİŞMEDİ', in_array('ÖRNEK KİŞİ YENİ', $adlar, true) && !in_array('ÖRNEK KİŞİ HAYALET', $adlar, true) && !in_array('ÖRNEK KİŞİ C2', $adlar, true) && ($adlar[3] ?? '') === 'Örnek Kişi C' && count($adlar) === 5 && ($ek['kimlik'][(string)array_search('ÖRNEK KİŞİ YENİ', $adlar, true)]['tc'] ?? null) === $TC3, json_encode($adlar, JSON_UNESCAPED_UNICODE));
ok('excel_ekle audit: TEK özet (update; guncellenen 2, eklenen 1, kimlik_yazilan 3); ad / TC / tarih YOK', substr_count($ek['audit'], 'AUDIT:') === 1 && str_contains($ek['audit'], '["update","puantaj_giris"') && str_contains($ek['audit'], '"eklenen":1') && str_contains($ek['audit'], '"guncellenen":2') && str_contains($ek['audit'], '"kimlik_yazilan":3') && !preg_match('/Örnek|' . $TC1 . '|' . $TC2 . '|1991/u', $ek['audit']), $ek['audit']);
// Aynı dosya kimlik izni OLMAYAN kişiler-yetkili rolle: kimlik sütunları OKUNMAZ (değişmez)
$ek2 = $duz ? giris_dosya_post('excel_ekle', $duz, 'liste.xlsx', ['admin' => false, 'perms' => $edP]) : ['json' => null, 'kimlik' => []];
ok('kimlik izni YOK: aynı dosya → kimlik sütunları yok sayılır; A/B "değişiklik yok", yalnız yeni kişi eklenir (TC\'siz)', ($ek2['json']['ok'] ?? false) === true && ($ek2['json']['guncellenen'] ?? -1) === 0 && ($ek2['json']['eklenen'] ?? 0) === 1 && ($ek2['kimlik']['1'] ?? null) === $KA && ($ek2['kimlik']['2'] ?? null) === ['tc' => null, 'dogum_tarihi' => null, 'cinsiyet' => null, 'medeni_hal' => null] && ($ek2['kimlik'][(string)max(array_keys($ek2['kimlik'] ?? [0 => 0]))] ?? null) === ['tc' => null, 'dogum_tarihi' => null, 'cinsiyet' => null, 'medeni_hal' => null], ($ek2['out'] ?? '') . json_encode($ek2['kimlik'] ?? null));
@unlink($GLDOSYA); if ($duz) @unlink($duz);
// Saf: dosyada OLMAYAN sütun dokunulmaz; hatalı değer eski değeri korur
$mevcut = [1 => ['id' => 1, 'ad' => 'Örnek Kişi A', 'gorev' => 'Paketçi', 'aktif' => 1, 'cavus_id' => null, 'iban' => '', 'tc' => $TC1, 'dogum_tarihi' => '1990-12-31', 'cinsiyet' => 'K', 'medeni_hal' => 'evli']];
$cz = pge_satirlari_coz([['ID', 'Ad Soyad', 'Medeni Hal'], ['1', 'Örnek Kişi A', 'Dul']], ['örnek kişi a'], null, false, true, $mevcut, '2026-12-03');
ok('saf: yalnız "Medeni Hal" sütunu olan dosya → yalnız medeni_hal güncellenir (görev/TC/doğum dokunulmaz)', ($cz['satirlar'][0]['durum'] ?? '') === 'guncelle' && ($cz['satirlar'][0]['yeni'] ?? null) === ['medeni_hal' => 'dul'], json_encode($cz['satirlar'][0] ?? null, JSON_UNESCAPED_UNICODE));
$cz = pge_satirlari_coz([['ID', 'Ad Soyad', 'TC Kimlik No', 'Doğum Tarihi'], ['1', 'Örnek Kişi A', '12345678901', '1990']], [], null, false, true, $mevcut, '2026-12-03');
ok('saf: hatalı TC + yalnız yıl → kimlik_hatali [tc, dogum_tarihi], ESKİ değerler korunur → "degismedi"', ($cz['satirlar'][0]['durum'] ?? '') === 'degismedi' && ($cz['satirlar'][0]['kimlik_hatali'] ?? []) === ['tc', 'dogum_tarihi'] && $cz['ozet']['kimlik_hatali'] === 1);
$cz = pge_satirlari_coz([['ID', 'Ad Soyad'], ['1', 'Örnek Kişi A'], ['1', 'Örnek Kişi A'], ['abc', 'Örnek Kişi Z']], [], null, false, true, $mevcut);
ok('saf: aynı ID iki kez → ikincisi "Dosyada tekrar"; sayısal olmayan ID → id_yok (asla eklenmez)', array_column($cz['satirlar'], 'durum') === ['degismedi', 'mukerrer_dosya', 'id_yok']);
$cz = pge_satirlari_coz([['ID', 'Ad Soyad'], ['1', 'Örnek Kişi A']], [], null, false, true, null);
ok('saf: mevcut kişi listesi verilmezse (eski çağrı) ID sütunu yok sayılır → ad "geçerli" (mükerrer denetimi ayrı)', ($cz['satirlar'][0]['durum'] ?? '') === 'gecerli');
$ss = pge_guncelleme_listesi_uret([['id' => 7, 'ad' => '=HYPERLINK("x")', 'gorev' => '', 'aktif' => 1, 'cavus' => '', 'iban' => '', 'tc' => '', 'dogum_tarihi' => '', 'cinsiyet' => '', 'medeni_hal' => ''], ['id' => 8, 'ad' => 'Örnek Pasif', 'gorev' => '', 'aktif' => 0]], false, false, true);
$w = $ss->getSheet(0);
ok("saf: güncelleme listesi formül metnini DÜZ METİN yazar (hesaplanmaz), pasif kişiyi atlar; cinsiyet/medeni hal açılır listeli", $w->getCell('B2')->getDataType() === 's' && $w->getCell('B2')->getValue() === '=HYPERLINK("x")' && (string)$w->getCell('A3')->getValue() === '' && isset($w->getDataValidationCollection()['E2:E302']) && $w->getDataValidationCollection()['E2:E302']->getType() === 'list' && isset($w->getDataValidationCollection()['F2:F302']));
$ss = pge_sablon_uret(true, true, true);
$w = $ss->getSheet(0); $bas = []; for ($j = 1; $j <= 9; $j++) $bas[] = (string)$w->getCell([$j, 1])->getValue();
ok('saf: boş şablon (çavuş + IBAN + kimlik): Ad Soyad · TC · Doğum · Cinsiyet · Medeni · Görev · IBAN · Çavuş; ID YOK', array_slice($bas, 0, 8) === ['Ad Soyad', 'TC Kimlik No', 'Doğum Tarihi', 'Cinsiyet', 'Medeni Hal', 'Görev', 'IBAN', 'Çavuş'] && !in_array('ID', $bas, true), json_encode($bas, JSON_UNESCAPED_UNICODE));

// ───────────────────────── 8. STATİK ─────────────────────────
echo "\n=== 8. Statik ===\n";
$js = oku('assets/puantaj_giris.js');
ok('JS: kimlik öğeleri varsa gönderilir (yoksa hiç gönderilmez → değişmez); düzenlemede değerler dolar; TC istemcide 11 hane kontrolü', str_contains($js, "document.getElementById('pgTc')") && str_contains($js, 'if (kimlik[k]) alanlar[k] = kimlik[k].value;') && str_contains($js, '/^[1-9][0-9]{10}$/'));
$kjs = oku('assets/puantaj_giris_kisiler.js');
ok("Kişiler JS: data-tc/dogum/cinsiyet/medeni pencereye taşınır; önizleme ID + Kimlik + 'Güncellenecek' / 'ID bulunamadı'; düğme 'Kaydet (n ekle, m güncelle)'", str_contains($kjs, "tc: tr.getAttribute('data-tc')") && str_contains($kjs, "dogum: tr.getAttribute('data-dogum')") && str_contains($kjs, 'data-pk-kimlik-sut') && str_contains($kjs, "guncelle: ['Güncellenecek'") && str_contains($kjs, "id_yok: ['ID bulunamadı'") && str_contains($kjs, "' güncelle'"));
ok('JS: innerHTML kullanımı YOK', !preg_match('/\.innerHTML\b/', $kjs . $js));
$css = oku('assets/puantaj_cizelgesi.css');
ok('CSS: <768px kartta TC/Doğum/Cinsiyet/Medeni grid alanları, ID sütunu gizli + adın yanında #ID (::after attr(data-no)); pencere kaydırılabilir', str_contains($css, '"c tc dogum" "c cins medeni"') && str_contains($css, '.pk-tablo td.pk-id { display: none; }') && str_contains($css, 'content: " " attr(data-no)') && str_contains($css, '.pg-pen { max-height: 90vh; overflow-y: auto; }'));
ok('sınıf / kimlik / data-* adlarında reklam süzgeci parçası yok (pk-tc, pk-dogum, data-no …)',  !preg_match('/\b(class|id|data-[a-z-]*)="[a-zA-Z0-9 _#-]*\b(ad|ads|advert|sponsor|banner)\b[a-zA-Z0-9 _#-]*"/', oku('config/puantaj_giris_kisiler_ui.php') . oku('config/puantaj_giris_ui.php')));
$ui = oku('config/puantaj_giris_ui.php');
ok('pg_ekran_pencereler: kimlik parametresi varsayılan false (ızgara çağrısı kimlik alanı ÇİZMEZ)', str_contains($ui, 'function pg_ekran_pencereler(?array $cavuslar = null, bool $iban = false, bool $kimlik = false)') && !preg_match('/pg_ekran_pencereler\([^)]*true/', oku('config/puantaj_giris_ui.php') . oku('puantaj_cizelgesi.php')));
$kaydet = oku('puantaj_giris_kaydet.php');
ok('yazma ucu: kimlik alanı gönderildiyse pg_kimlik_can() zorunlu (403); SQL yok', str_contains($kaydet, "if (!pg_kimlik_can()) pg_json(['ok' => false, 'error' => 'Kimlik bilgileri için yetkiniz yok.'") && !preg_match('/\b(INSERT|UPDATE|DELETE|SELECT)\s/', $kaydet));
$lib = oku('config/puantaj_cizelgesi.php') . oku('config/puantaj_giris.php');
ok('puantaj ızgarası / dışa aktarımı (pg_disa_baslik / pg_xlsx_sayfa) kimlik başlığı içermez', !preg_match("/function pg_disa_baslik.*?TC Kimlik/s", $lib));
ok('CLAUDE.md: v620 notu', str_contains(oku('CLAUDE.md'), 'v620 (sahip kararı, GO verildi)'));

echo "\n----------------------------------------------\nGeçen: $gecen   Kalan: $fail\n";
exit($fail === 0 ? 0 : 1);
