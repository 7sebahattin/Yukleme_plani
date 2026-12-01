<?php
// =========================================================
// scripts/cari_aktarim_smoke.php — Cari Aktarım (Hal Bildirimi kişi havuzu → cari kart) çekirdek + statik testi
//   php scripts/cari_aktarim_smoke.php     → çıkış kodu 0 = hepsi geçti
// Bellek içi SQLite (siparis harness'i). Canlı DB'ye dokunmaz. Kimlikler SENTETİK (algoritmadan üretilir).
// Kapsam: tür önerisi · durum (hazır/mevcut/geçersiz) · aktarım (firma→VKN, müstahsil→TCKN+doğum) · tekrar çalıştırma
//         çift kart açmaz · havuz tablosu DEĞİŞMEZ · parti sınırı · geçersiz tip · ek şema yok → red · audit'te kimlik yok · uç/sayfa statik kuralları.
// =========================================================
require_once __DIR__ . '/_siparis_test_lib.php';
require_once $ROOT . '/config/cari_core.php';
require_once $ROOT . '/config/cari_aktarim.php';

$pdo = db();
siparis_test_diger_tablolar($pdo);   // users + audit_log
function say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }
$UID = 1; $IS_ADMIN = true; $AKTIF_DEPO = 'DEPO1';
$GLOBALS['_cari_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };

function t_tckn(string $d9): string
{
    $d = array_map('intval', str_split($d9));
    $d10 = ((($d[0] + $d[2] + $d[4] + $d[6] + $d[8]) * 7 - ($d[1] + $d[3] + $d[5] + $d[7])) % 10 + 10) % 10;
    return $d9 . $d10 . ((array_sum($d) + $d10) % 10);
}
function t_vkn(string $d9): string
{
    $d = array_map('intval', str_split($d9));
    $top = 0;
    for ($i = 0; $i < 9; $i++) { $t = ($d[$i] + 9 - $i) % 10; $p = ($t * (2 ** (9 - $i))) % 9; if ($t !== 0 && $p === 0) $p = 9; $top += $p; }
    return $d9 . ((10 - $top % 10) % 10);
}
function t_bozuk(string $s): string { return substr($s, 0, -1) . ((((int)substr($s, -1)) + 1) % 10); }

cari_migrate($pdo);
cari_ek_migrate($pdo);
$pdo->exec("CREATE TABLE hks_kisiler (id INTEGER PRIMARY KEY AUTOINCREMENT, tc VARCHAR(11) NOT NULL UNIQUE, ad VARCHAR(200) NOT NULL DEFAULT '', cep VARCHAR(20) NOT NULL DEFAULT '', dogum DATE NULL, sifat_id INT NULL, kullanim_sayisi INT NOT NULL DEFAULT 0, son_kullanim DATETIME NULL, olusturma DATETIME NOT NULL, guncelleme DATETIME NULL, olusturan_id INT NULL)");
$pdo->exec("CREATE TABLE hks_kv (anahtar VARCHAR(100) PRIMARY KEY, deger TEXT)");
$pdo->prepare('INSERT INTO hks_kv (anahtar, deger) VALUES (?, ?)')->execute(['listeler_cache', json_encode(['sifatlar' => [['id' => 5, 'ad' => 'Üretici'], ['id' => 7, 'ad' => 'İhracat'], ['id' => 9, 'ad' => 'Tüccar (Hal İçi)']]])]);

$V1 = t_vkn('111111118'); $V2 = t_vkn('222222227'); $V3 = t_vkn('333333336'); $VB = t_bozuk(t_vkn('444444445'));
$T1 = t_tckn('123456789'); $T2 = t_tckn('234567891'); $T3 = t_tckn('345678912');
$ekle = $pdo->prepare("INSERT INTO hks_kisiler (tc, ad, cep, dogum, sifat_id, olusturma) VALUES (?, ?, ?, ?, ?, '2026-01-01 00:00:00')");
foreach ([
    [$V1, 'ÖRNEK İHRACAT A.Ş.', '', null, 7],
    [$V2, '', '', null, 7],                         // VKN'de ad opsiyonel → ünvan istenecek
    [$V3, 'MEVCUT FİRMA LTD', '', null, 7],         // caride zaten var
    [$VB, 'BOZUK VKN LTD', '', null, 7],            // GİB kontrol hanesi tutmuyor
    [$T1, 'ÖRNEK ÜRETİCİ BİR', '5320000001', '1970-05-06', 5],
    [$T2, 'ÖRNEK TÜCCAR İKİ', '5320000002', '1980-01-02', 9],   // TC ama sıfat üretici değil → firma önerisi
    [$T3, 'SIFATSIZ ÜÇ', '', null, null],
] as $r) $ekle->execute($r);
cari_kart_kaydet($pdo, ['kod' => '', 'unvan' => 'Mevcut Firma Ltd', 'tip' => 'musteri', 'para_birimi' => 'TRY', 'aktif' => '1', 'vergi_no' => $V3], $UID);
$hksOnce = json_encode($pdo->query('SELECT * FROM hks_kisiler ORDER BY id')->fetchAll());

echo "=== 1. Tür önerisi + durum ===\n";
ok('VKN → firma', cari_aktarim_tur_oner($V1, 'İhracat') === 'firma' && cari_aktarim_tur_oner($V1, '') === 'firma');
ok('TC + Üretici / sıfatsız → müstahsil', cari_aktarim_tur_oner($T1, 'Üretici') === 'mustahsil' && cari_aktarim_tur_oner($T1, '') === 'mustahsil' && cari_aktarim_tur_oner($T1, 'ÜRETİCİ') === 'mustahsil');
ok('TC + üretici olmayan sıfat → firma (şahıs firması)', cari_aktarim_tur_oner($T2, 'Tüccar (Hal İçi)') === 'firma');
$A = cari_aktarim_adaylar($pdo);
$byNo = array_column($A, null, 'no');
ok('7 aday listelenir; adsız kişi sonda', count($A) === 7 && end($A)['ad'] === '');
ok('mevcut: aynı VKN\'li cari → durum mevcut + kart kodu', $byNo[$V3]['durum'] === 'mevcut' && ($byNo[$V3]['mevcut']['kod'] ?? '') !== '');
ok('bozuk VKN → gecersiz', $byNo[$VB]['durum'] === 'gecersiz');
ok('adsız VKN → hazir + "ünvan yazın" notu', $byNo[$V2]['durum'] === 'hazir' && str_contains($byNo[$V2]['neden'], 'nvan'));
ok('sıfat adı katalogdan; tür önerisi satıra işlenir', $byNo[$T1]['sifat'] === 'Üretici' && $byNo[$T1]['tur'] === 'mustahsil' && $byNo[$T2]['tur'] === 'firma');
$Oz = cari_aktarim_ozet($A);
ok('özet: 4 firma + 2 müstahsil... (T2 firma) / hazir 5 / mevcut 1 / gecersiz 1', $Oz['toplam'] === 7 && $Oz['hazir'] === 5 && $Oz['mevcut'] === 1 && $Oz['gecersiz'] === 1 && $Oz['firma'] === 5 && $Oz['mustahsil'] === 2, json_encode($Oz));

echo "\n=== 2. Aktarım ===\n";
$id = fn(string $no): int => $byNo[$no]['hks_id'];
$kartSay0 = say('cari_kartlar');
$S = cari_aktarim_hks_isle($pdo, [
    ['id' => $id($V1), 'unvan' => '', 'tur' => 'firma'],
    ['id' => $id($V2), 'unvan' => 'Elle Yazılan Firma', 'tur' => 'firma'],
    ['id' => $id($V3), 'tur' => 'firma'],
    ['id' => $id($VB), 'tur' => 'firma'],
    ['id' => $id($T1), 'unvan' => '', 'tur' => 'mustahsil'],
    ['id' => $id($T2), 'tur' => 'firma'],
    ['id' => $id($T1), 'tur' => 'mustahsil'],      // aynı partide yinelenen satır
    ['id' => 999999, 'tur' => 'firma'],
], ['firma' => 'musteri', 'mustahsil' => 'mustahsil'], $UID);
$sn = array_column($S['sonuclar'] ?? [], 'sonuc');
ok('ok + sayılar: 4 eklendi, 1 atlandı, 3 hatalı', ($S['ok'] ?? false) && $S['eklenen'] === 4 && $S['atlanan'] === 1 && $S['hatali'] === 3, json_encode($S, JSON_UNESCAPED_UNICODE));
ok('sonuç sırası korunur', $sn === ['eklendi', 'eklendi', 'atlandi', 'hata', 'eklendi', 'eklendi', 'hata', 'hata'], json_encode($sn));
ok('cari_kartlar +4', say('cari_kartlar') === $kartSay0 + 4);
$k = fn(string $a, string $v) => $pdo->query("SELECT * FROM cari_kartlar WHERE $a = " . $pdo->quote($v))->fetch();
$kv1 = $k('vergi_no', $V1); $kv2 = $k('vergi_no', $V2); $kt1 = $k('tckn', $T1); $kt2 = $k('tckn', $T2);
ok('firma: VKN vergi_no\'ya, tip musteri, ünvan HKS adı, tckn boş', $kv1 && $kv1['tip'] === 'musteri' && $kv1['unvan'] === 'ÖRNEK İHRACAT A.Ş.' && $kv1['tckn'] === null);
ok('adsız VKN: istemcinin yazdığı ünvanla açıldı', $kv2 && $kv2['unvan'] === 'Elle Yazılan Firma');
ok('müstahsil: TC tckn\'ye, tip mustahsil, telefon + doğum tarihi', $kt1 && $kt1['tip'] === 'mustahsil' && $kt1['vergi_no'] === null && $kt1['telefon'] === '5320000001' && $kt1['dogum_tarihi'] === '1970-05-06');
ok('TC + firma türü: tckn dolu, tip musteri, doğum tarihi YAZILMAZ', $kt2 && $kt2['tip'] === 'musteri' && $kt2['dogum_tarihi'] === null);
ok('eksik kalan firma kartı hizli=1 (telefon/adres yok); eksiksiz müstahsil hizli=0', (int)$kv1['hizli'] === 1 && (int)$kt1['hizli'] === 0);
ok('not alanı kaynağı söyler', str_contains((string)$kv1['notlar'], 'Hal Bildirimi'));
ok('bozuk VKN için kart AÇILMADI', !$k('vergi_no', $VB));

echo "\n=== 3. Tekrar çalıştırma + kaynak değişmezliği ===\n";
$S2 = cari_aktarim_hks_isle($pdo, [['id' => $id($V1), 'tur' => 'firma'], ['id' => $id($T1), 'tur' => 'mustahsil']], [], $UID);
ok('ikinci çalıştırma: hepsi atlandı, yeni kart yok (varsayılan tipler boş girdiyle de çalışır)', $S2['ok'] && $S2['eklenen'] === 0 && $S2['atlanan'] === 2 && say('cari_kartlar') === $kartSay0 + 4, json_encode($S2, JSON_UNESCAPED_UNICODE));
ok('hks_kisiler HİÇ değişmedi', json_encode($pdo->query('SELECT * FROM hks_kisiler ORDER BY id')->fetchAll()) === $hksOnce);
$A2 = array_column(cari_aktarim_adaylar($pdo), null, 'no');
ok('aktarılanlar ekranda artık "mevcut"', $A2[$V1]['durum'] === 'mevcut' && $A2[$T1]['durum'] === 'mevcut' && $A2[$T3]['durum'] === 'hazir');

echo "\n=== 4. Reddedilen girdiler ===\n";
ok('boş seçim reddedilir', !cari_aktarim_hks_isle($pdo, [], [], $UID)['ok']);
ok('parti sınırı aşılınca HİÇ yazılmaz', !cari_aktarim_hks_isle($pdo, array_fill(0, CARI_AKTARIM_PARTI + 1, ['id' => $id($T3)]), [], $UID)['ok'] && say('cari_kartlar') === $kartSay0 + 4);
ok('geçersiz cari tipi reddedilir', !cari_aktarim_hks_isle($pdo, [['id' => $id($T3), 'tur' => 'mustahsil']], ['mustahsil' => 'yok_boyle'], $UID)['ok']);
$pdo->exec("UPDATE cari_tanimlar SET aktif = 0 WHERE tur = 'tip' AND kod = 'nakliyeci'"); cari_tipler_onbellek_sifirla();
ok('pasif tip seçilemez', !cari_aktarim_hks_isle($pdo, [['id' => $id($T3), 'tur' => 'firma']], ['firma' => 'nakliyeci'], $UID)['ok']);
$bos = new PDO('sqlite::memory:'); $bos->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
ok('havuz tablosu yoksa: aday listesi boş, hks_var false', cari_aktarim_adaylar($bos) === [] && !cari_aktarim_hks_var($bos));

echo "\n=== 5. Audit ===\n";
$imp = $pdo->query("SELECT new_values FROM audit_log WHERE module = 'cari' AND action = 'import'")->fetchAll(PDO::FETCH_COLUMN);
ok('her parti tek import özeti (2 başarılı çağrı)', count($imp) === 2 && str_contains($imp[0], '"eklenen":4'));
$tum = implode(' ', $pdo->query("SELECT COALESCE(new_values,'') || COALESCE(old_values,'') FROM audit_log WHERE module = 'cari'")->fetchAll(PDO::FETCH_COLUMN));
ok('audit\'te TCKN / doğum tarihi / cep DEĞERİ yok', !str_contains($tum, $T1) && !str_contains($tum, '1970-05-06') && !str_contains($tum, '5320000001'));

echo "\n=== 6. Yetki: yönetici + Roller kutusu, VARSAYILAN KAPALI ===\n";
$GLOBALS['IS_ADMIN'] = true;  $GLOBALS['PERMS'] = [];
ok('yönetici: açık', cari_aktarim_izin());
$GLOBALS['IS_ADMIN'] = false;
$GLOBALS['PERMS'] = ['muhasebe.cari_kartlari.read', 'muhasebe.cari.create', 'muhasebe.cari.edit', 'hks.access', 'hks.read', 'hks.create', 'hizli_kart.create', 'users.admin'];
ok('cari + Hal Bildirimi + hızlı kart + users.admin izinleri AÇMAZ (türetme yok)', !cari_aktarim_izin());
$GLOBALS['PERMS'] = ['cari_aktarim.create'];
ok('yalnız Roller kutusu (cari_aktarim.create) açar', cari_aktarim_izin());
$GLOBALS['IS_ADMIN'] = true; $GLOBALS['PERMS'] = [];
$rpm = (string)file_get_contents($ROOT . '/config/role_permission_matrix.php');
ok('Roller matrisinde satır + katalog etiketi var', str_contains($rpm, "\$row('cari_aktarim'") && str_contains($rpm, "'cari_aktarim.create'=>"));
$seed = (string)file_get_contents($ROOT . '/config/helpers.php') . (string)file_get_contents($ROOT . '/config/auth.php');
ok('kurulum tohumunda / auth türetmesinde cari_aktarim.create YOK', !str_contains($seed, 'cari_aktarim.create'));
ok('rol genişletme fonksiyonları türetmez (satır tanımı + etiket dışında anahtar geçmez)', substr_count($rpm, 'cari_aktarim.create') === 2);
$tan = (string)file_get_contents($ROOT . '/cari_tanimlari.php');
ok('Tanımlar giriş kutusu aynı kapıdan (cari_aktarim_izin)', str_contains($tan, 'if (cari_aktarim_izin())'));

echo "\n=== 7. Statik: uç + sayfa ===\n";
$kd = (string)file_get_contents($ROOT . '/cari_kaydet.php');
$dal = preg_match("/case 'hks_aktar':(.*?)(?=default:)/s", $kd, $m) ? $m[1] : '';
ok('cari_kaydet hks_aktar: ilk ifade cari_aktarim_kapi() + çekirdek çağrısı; cari_kapi YOK', (bool)preg_match('/^\s*\/\/[^\n]*\n\s*cari_aktarim_kapi\(\);|^\s*cari_aktarim_kapi\(\);/', $dal) && str_contains($dal, 'cari_aktarim_hks_isle(') && !str_contains($dal, 'cari_kapi('));
$sy = (string)file_get_contents($ROOT . '/cari_aktarim.php');
ok('sayfa: GET-only ($_POST yok, SQL yazma yok, csrf_check yok)', !str_contains($sy, '$_POST') && !preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM)\b/i', $sy) && !str_contains($sy, 'csrf_check('));
ok('sayfa: kapı cari_aktarim_kapi() require_login\'den hemen sonra, DB/şema kapısından ÖNCE', ($pk = strpos($sy, 'cari_aktarim_kapi();')) !== false && $pk > strpos($sy, 'require_login()') && $pk < strpos($sy, 'cari_sayfa_kapisi('));
ok('sayfa: satır girdileri ad (name) TAŞIMAZ (max_input_vars); seçim JSON tek alanda', !preg_match('/class="cak-(unvan|tur|kutu)"[^>]*name=/', $sy) && str_contains($sy, 'name="secim"'));
$ck = (string)file_get_contents($ROOT . '/config/cari_aktarim.php');
ok('çekirdek: hks_ tablolarına yazma YOK; kart yalnız cari_kart_kaydet ile', !preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+[\'"]?\s*\.?\s*(cari_aktarim_hks|hks_)/i', $ck) && !preg_match('/INSERT\s+INTO\s+cari_kartlar/i', $ck) && str_contains($ck, 'cari_kart_kaydet('));
$js = (string)file_get_contents($ROOT . '/assets/cari_aktarim.js');
ok('JS: innerHTML YOK (kullanıcı verisi textContent ile)', !str_contains($js, 'innerHTML'));
ok('sınıf/kimlik adlarında reklam süzgeci parçası yok (ad/ads/banner/sponsor)', !preg_match('/(class|id)="[^"]*\b[a-z]+-(ad|ads|advert|banner|sponsor)\b/', $sy) && !preg_match('/\.cak-(ad|ads|banner|sponsor)\b/', (string)file_get_contents($ROOT . '/assets/cari_aktarim.css')));

siparis_test_bitir();
