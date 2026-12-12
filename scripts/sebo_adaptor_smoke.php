<?php
// =========================================================
// scripts/sebo_adaptor_smoke.php — SEBO Firebird adaptörü Faz 0 çevrimdışı testi (Firebird GEREKMEZ)
//   php scripts/sebo_adaptor_smoke.php     → çıkış kodu 0 = hepsi geçti
// Kapsam: salt-okunur SQL bekçisi · ayar okuma (sır maskesi, repo içi yol reddi) · ISC hata kategorileri + mesaj temizliği ·
//         karakter seti (tahmin yok) · detay bağ kolonu çözümü (FK / ayar / belirsiz) · 11726 doğrulama mantığı (test ikamesiyle) ·
//         yön ayrımı + durum modeli + idempotency · gönderim kanalı KAPALI · statik değişmezler (yazma yolu yok, db.php'ye dokunulmadı,
//         hiçbir sayfa require etmiyor, .gitignore FDB/sır kalıpları).
// Gerçek SEBO verisi kullanmaz; değerler sahibin verdiği 11726 kabul değerleridir.
// =========================================================
declare(strict_types=1);

$ROOT = dirname(__DIR__);
require_once $ROOT . '/config/sebo_firebird.php';
require_once $ROOT . '/config/sebo_senkron.php';

$gecen = 0; $kalan = 0;
function ok(bool $kosul, string $ad): void
{
    global $gecen, $kalan;
    if ($kosul) { $gecen++; echo "  ✓ $ad\n"; } else { $kalan++; echo "  ✗ $ad\n"; }
}
function hata_kategori(callable $f): ?string
{
    try { $f(); } catch (SeboHata $e) { return $e->kategori; }
    return null;
}

// ---------------------------------------------------------------- bekçi
echo "Salt-okunur bekçisi\n";
$izinli = [
    'SELECT REF, BELGE_NO FROM IHRACATPALET WHERE BELGE_NO = ?',
    "SELECT TRIM(RDB\$CHARACTER_SET_NAME) AS C, RDB\$GET_CONTEXT('SYSTEM', 'ENGINE_VERSION') AS M FROM RDB\$DATABASE",
    'SELECT A.REF FROM IHRACATPALET A JOIN IHRACATPALETDETAY D ON D.REF = A.REF',
    "SELECT REF FROM CARIKART WHERE UNVAN = 'INSERT INTO X'",          // dize içindeki sözcük sayılmaz
];
foreach ($izinli as $s) ok(hata_kategori(static fn() => SeboSqlBekcisi::dogrula($s)) === null, 'izinli: ' . substr($s, 0, 60));
$yasak = [
    'INSERT INTO IHRACATPALET (REF) VALUES (1)',
    'UPDATE IHRACATPALET SET ADET = 1',
    'DELETE FROM IHRACATPALET',
    'SELECT 1 FROM IHRACATPALET; DELETE FROM IHRACATPALET',
    'SELECT GEN_ID(GEN_IHRACATPALET, 1) FROM RDB$DATABASE',            // üreteç ilerletir
    'SELECT NEXT VALUE FOR GEN_X FROM RDB$DATABASE',
    'SELECT * FROM IHRACATPALET WITH LOCK',
    'SELECT * FROM IHRACATPALET FOR UPDATE',
    'SELECT * FROM SP_PALET_KAYDET(1)',                                // seçilebilir prosedür
    'SELECT * FROM USERS',                                             // sözleşme dışı tablo
    'EXECUTE PROCEDURE SP_X',
    'SELECT * FROM IHRACATPALET -- yorum',
    "SELECT RDB\$SET_CONTEXT('USER_SESSION','A','1') FROM RDB\$DATABASE",
    'SELECT * FROM "IhracatPalet"',
    'MERGE INTO IHRACATPALET USING RDB$DATABASE ON 1=1 WHEN MATCHED THEN DELETE',
    'WITH X AS (SELECT 1 AS A FROM RDB$DATABASE) UPDATE IHRACATPALET SET ADET = 0',
];
foreach ($yasak as $s) ok(hata_kategori(static fn() => SeboSqlBekcisi::dogrula($s)) === SeboHata::BEKCI, 'reddedildi: ' . substr($s, 0, 60));

// ---------------------------------------------------------------- ayar
echo "Ayar (sırlar repoda değil)\n";
ok(hata_kategori(static fn() => sebo_ayar_yukle([])) === SeboHata::AYAR, 'ortam boş → AYAR (ortam eksik)');
$ortam = ['SEBO_FB_HOST' => '10.0.0.5', 'SEBO_FB_DB' => 'D:\\SEBO\\DATA\\SEBO.FDB', 'SEBO_FB_USER' => 'OKUYUCU', 'SEBO_FB_PASS' => 'Gizli-Parola-123'];
$ay = sebo_ayar_yukle($ortam);
ok($ay['port'] === '3050' && $ay['charset'] === 'UTF8', 'varsayılan port 3050 + UTF8');
$dsn = sebo_dsn($ay);
ok($dsn === 'firebird:dbname=10.0.0.5/3050:D:\\SEBO\\DATA\\SEBO.FDB;charset=UTF8', 'sunucu DSN biçimi');
ok(!str_contains($dsn, 'Gizli-Parola-123') && !str_contains($dsn, 'OKUYUCU'), 'DSN parola/kullanıcı içermez');
$oz = json_encode(sebo_ayar_ozet($ay), JSON_UNESCAPED_UNICODE);
ok(!str_contains($oz, 'Gizli-Parola-123') && !str_contains($oz, 'OKUYUCU') && !str_contains($oz, 'D:\\\\SEBO'), 'özet: parola yok, kullanıcı maskeli, yol kısaltılmış');
ok(sebo_dsn(sebo_ayar_yukle(['SEBO_FB_DB' => '/veri/sebo_kopya.fdb', 'SEBO_FB_USER' => 'SYSDBA', 'SEBO_FB_ROLE' => 'SEBO_OKU']))
    === 'firebird:dbname=/veri/sebo_kopya.fdb;charset=UTF8;role=SEBO_OKU', 'yerel/gömülü DSN + rol');
ok(hata_kategori(static fn() => sebo_ayar_yukle(['SEBO_FB_DB' => $GLOBALS['ROOT'] . '/storage/sebo.fdb', 'SEBO_FB_USER' => 'U'])) === SeboHata::AYAR,
    'repo içindeki FDB yolu reddedilir');
ok(hata_kategori(static fn() => sebo_ayar_yukle(['SEBO_FB_DB' => 'x.fdb;role=Y', 'SEBO_FB_USER' => 'U'])) === SeboHata::AYAR, 'DSN enjeksiyonu (;) reddedilir');
ok(hata_kategori(static fn() => sebo_ayar_yukle(['SEBO_FB_DB' => 'x', 'SEBO_FB_USER' => 'U', 'SEBO_FB_PORT' => '99999'])) === SeboHata::AYAR, 'geçersiz port');
ok(hata_kategori(static fn() => sebo_ayar_yukle(['SEBO_FB_DB' => 'x', 'SEBO_FB_USER' => 'U', 'SEBO_PALET_DETAY_BAG' => 'A B'])) === SeboHata::AYAR, 'geçersiz bağ kolonu adı');
// SEBO_CONFIG: repo dışı dosya kabul, repo içi red
$gec = sys_get_temp_dir() . '/sebo_cfg_' . getmypid() . '.php';
file_put_contents($gec, "<?php return ['db' => '/veri/s.fdb', 'user' => 'OKUYUCU', 'pass' => 'p', 'kaynak_charset' => 'WIN1254'];");
$ay2 = sebo_ayar_yukle(['SEBO_CONFIG' => $gec, 'SEBO_FB_USER' => 'ORTAM_USER']);
ok($ay2['db'] === '/veri/s.fdb' && $ay2['user'] === 'ORTAM_USER' && $ay2['kaynak_charset'] === 'WIN1254', 'SEBO_CONFIG okunur; ortam değişkeni öncelikli');
@unlink($gec);
ok(hata_kategori(static fn() => sebo_ayar_yukle(['SEBO_CONFIG' => __FILE__])) === SeboHata::AYAR, 'repo içindeki SEBO_CONFIG reddedilir');

// ---------------------------------------------------------------- hata modeli
echo "Hata modeli\n";
ok(sebo_isc_kategori(335544721) === [SeboHata::BAGLANTI, true], 'ağ hatası → bağlantı, tekrar denenebilir');
ok(sebo_isc_kategori(335544344) === [SeboHata::BAGLANTI, false], 'dosya açılamadı → bağlantı, tekrar DENENMEZ');
ok(sebo_isc_kategori(335544472)[0] === SeboHata::KIMLIK, 'kullanıcı/parola → kimlik');
ok(sebo_isc_kategori(335544352)[0] === SeboHata::YETKI, 'no permission → yetki');
ok(sebo_isc_kategori(335544345) === [SeboHata::KILIT, true], 'kilit çatışması → tekrar denenebilir');
ok(sebo_isc_kategori(335544565)[0] === SeboHata::KARAKTER, 'transliterate → karakter');
ok(sebo_isc_kategori(335544765)[0] === SeboHata::YAZMA && sebo_isc_kategori(335544361)[0] === SeboHata::YAZMA, 'salt-okunur DB/tx ihlali → yazma');
ok(sebo_isc_kategori(null) === [SeboHata::BILINMEYEN, false], 'bilinmeyen kod');
$pe = new PDOException('SQLSTATE[HY000] [335544472] Your user name and password are not defined. OKUYUCU / Gizli-Parola-123 at D:\\SEBO\\DATA\\SEBO.FDB');
$sh = sebo_pdo_hatasi($pe, $ay, 'baglanti');
ok($sh->kategori === SeboHata::KIMLIK && $sh->iscKodu === 335544472, 'PDOException → kimlik + ISC kodu');
ok(!str_contains($sh->getMessage(), 'Gizli-Parola-123') && !str_contains($sh->getMessage(), 'OKUYUCU') && str_contains($sh->getMessage(), '…/SEBO.FDB'),
    'mesajdan parola/kullanıcı/tam yol ayıklandı');
ok($sh->getPrevious() === null, 'ham sürücü istisnası zincirlenmez (yığın izi sızmaz)');
$pe2 = new PDOException('SQLSTATE[HY000]: General error: -817 attempted update on read-only database');
$pe2->errorInfo = ['HY000', -817, 'attempted update on read-only database'];
$s2 = sebo_pdo_hatasi($pe2, [], 'sorgu');
ok($s2->kategori === SeboHata::YAZMA && $s2->sqlKodu === -817 && $s2->iscKodu === null, 'deyim hatası: errorInfo[1] SQLCODE (-817) → yazma');
ok(sebo_sqlcode_kategori(-204, 'Table unknown')[0] === SeboHata::SEMA && sebo_sqlcode_kategori(-206, 'Column unknown')[0] === SeboHata::SEMA, 'SQLCODE -204/-206 → şema');
ok(sebo_sqlcode_kategori(-802, 'arithmetic exception ... Cannot transliterate character between character sets')[0] === SeboHata::KARAKTER, 'SQLCODE -802 + transliterate → karakter');
ok(sebo_sqlcode_kategori(-802, 'string right truncation')[0] === SeboHata::SORGU, 'SQLCODE -802 kesilme → sorgu');
ok(sebo_sqlcode_kategori(-901, 'lock conflict on no wait transaction') === [SeboHata::KILIT, true], 'lock conflict → kilit, tekrar denenebilir');
ok(sebo_sqlcode_kategori(-902, 'Your user name and password are not defined')[0] === SeboHata::KIMLIK, 'SQLCODE -902 + parola → kimlik');
ok(sebo_sqlcode_kategori(-902, 'Error reading data from the connection') === [SeboHata::BAGLANTI, true], 'SQLCODE -902 ağ → bağlantı, tekrar');
ok(sebo_sqlcode_kategori(-551, 'no permission for SELECT access')[0] === SeboHata::YETKI, 'SQLCODE -551 → yetki');

// ---------------------------------------------------------------- karakter seti
echo "Karakter seti\n";
$win = iconv('UTF-8', 'CP1254', 'ŞİĞÜÖÇ ışığı');
ok(sebo_metin_utf8('ŞİĞ', '') === 'ŞİĞ', 'geçerli UTF-8 olduğu gibi kalır');
ok(sebo_metin_utf8($win, 'WIN1254') === 'ŞİĞÜÖÇ ışığı', 'NONE kolon + WIN1254 kaynak → doğru UTF-8');
ok(hata_kategori(static fn() => sebo_metin_utf8($win, '')) === SeboHata::KARAKTER, 'kaynak verilmemişse TAHMİN yok → karakter hatası');
ok(sebo_satir_utf8(['A' => $win, 'N' => 5], 'WIN1254') === ['A' => 'ŞİĞÜÖÇ ışığı', 'N' => 5], 'satır dönüşümü sayılara dokunmaz');

// ---------------------------------------------------------------- test ikamesi + 11726
echo "Palet fişi okuma + 11726 doğrulama (test ikamesi)\n";
final class TestSeboOkuyucu implements SeboOkumaAdaptoru
{
    public array $cagrilar = [];
    public function __construct(public ?string $fk, public array $basliklar, public array $detaylar, public array $detayKolon = ['REF', 'FIS_REF', 'ADET']) {}
    public function baglantiBilgisi(): array { return ['motor_surumu' => 'test']; }
    public function tabloKolonlari(string $tablo): array { return array_map(static fn($k) => ['ad' => $k, 'tip' => 'INTEGER', 'charset' => null, 'bos_olabilir' => true], $this->detayKolon); }
    public function tabloTetikleyicileri(string $tablo): array { return []; }
    public function yabanciAnahtarKolonu(string $cocuk, string $ebeveyn): ?string { return $this->fk; }
    public function paletFisleri(string $belgeNo): array { $this->cagrilar[] = "baslik:$belgeNo"; return $this->basliklar[$belgeNo] ?? []; }
    public function paletFisiDetaylari(string $bagKolon, string $baslikRef): array { $this->cagrilar[] = "detay:$bagKolon=$baslikRef"; return $this->detaylar[$baslikRef] ?? []; }
    public function satirSay(string $tablo, string $kolon, string $deger): int { return 0; }
}
$beklenen = ['baslik_ref' => '12073', 'detaylar' => ['12110' => ['ADET' => 160, 'DARALI' => 643, 'DARA' => 69, 'SAFI' => 574]]];
$b11726 = ['11726' => [['REF' => 12073, 'BELGE_NO' => 11726]]];
$d11726 = ['12073' => [['REF' => 12110, 'ADET' => 160, 'DARALI' => '643.00', 'DARA' => '69.000', 'SAFI' => 574.0]]];

$t = new TestSeboOkuyucu('FIS_REF', $b11726, $d11726);
$fis = sebo_palet_fisi_oku($t, '11726');
ok($fis['bag'] === ['kolon' => 'FIS_REF', 'kaynak' => 'sema_fk'], 'bağ kolonu şemadaki FK\'den');
ok($t->cagrilar === ['baslik:11726', 'detay:FIS_REF=12073'], 'okuma sırası: başlık → detay(REF)');
$d = sebo_palet_dogrula($fis, $beklenen);
ok(count($d) === 7 && !in_array(false, array_column($d, 'ok'), true), '11726: 7 kontrolün hepsi geçer (NUMERIC "643.00" == 643)');

$t2 = new TestSeboOkuyucu(null, $b11726, $d11726);
ok(hata_kategori(static fn() => sebo_palet_fisi_oku($t2, '11726')) === SeboHata::SEMA, 'FK yok + ayar yok + BELGE_REF yok → TAHMİN yok (sema hatası)');
ok(sebo_palet_fisi_oku($t2, '11726', 'fis_ref')['bag'] === ['kolon' => 'FIS_REF', 'kaynak' => 'ayar'], 'FK yok → açık ayar kolonu kullanılır');
ok(hata_kategori(static fn() => sebo_palet_fisi_oku($t2, '11726', 'OLMAYAN')) === SeboHata::SEMA, 'ayar kolonu tabloda yoksa red');
$t4 = new TestSeboOkuyucu(null, $b11726, $d11726, ['REF', 'BELGE_REF', 'ADET']);
ok(sebo_palet_fisi_oku($t4, '11726')['bag'] === ['kolon' => 'BELGE_REF', 'kaynak' => 'dogrulanmis_sozlesme'],
    'FK yok + ayar yok + BELGE_REF var → SEBO tetikleyicisinden doğrulanmış sözleşme');
ok(sebo_palet_fisi_oku($t4, '11726', 'ADET')['bag']['kaynak'] === 'ayar', 'açık ayar doğrulanmış sözleşmeden önce gelir');
ok(hata_kategori(static fn() => sebo_palet_fisi_oku($t, '11726', 'ADET')) === SeboHata::SEMA, 'ayar FK ile çelişirse red');

$fark = sebo_palet_dogrula(sebo_palet_fisi_oku(new TestSeboOkuyucu('FIS_REF', $b11726,
    ['12073' => [['REF' => 12110, 'ADET' => 160, 'DARALI' => 643, 'DARA' => 70, 'SAFI' => 573]]]), '11726'), $beklenen);
$yanlis = array_column(array_filter($fark, static fn($x) => !$x['ok']), 'kontrol');
ok($yanlis === ['detay[12110].DARA', 'detay[12110].SAFI'], 'fark yakalanır: DARA + SAFI');
$iki = sebo_palet_dogrula(sebo_palet_fisi_oku(new TestSeboOkuyucu('FIS_REF', ['11726' => [['REF' => 12073], ['REF' => 99999]]], $d11726), '11726'), $beklenen);
ok(!$iki[0]['ok'] && !$iki[1]['ok'], 'aynı BELGE_NO iki başlık → fark (sessizce ilkini seçmez)');
$ekDetay = sebo_palet_dogrula(sebo_palet_fisi_oku(new TestSeboOkuyucu('FIS_REF', $b11726,
    ['12073' => [$d11726['12073'][0], ['REF' => 12111, 'ADET' => 1]]]), '11726'), $beklenen);
ok(!$ekDetay[2]['ok'], 'beklenmeyen ek detay satırı → fark');
ok(sebo_palet_dogrula(sebo_palet_fisi_oku(new TestSeboOkuyucu('FIS_REF', [], []), '11726'), $beklenen)[0]['gercek'] === '0', 'belge yok → başlık sayısı 0, fark');
ok(hata_kategori(static fn() => sebo_palet_fisi_oku($t, '  ')) === SeboHata::AYAR, 'boş belge no reddedilir');

// ---------------------------------------------------------------- yön + durum modeli
echo "Yön ayrımı + durum modeli\n";
ok(SeboYon::ICE_ALMA === 'sebo_to_mysql' && SeboYon::GONDERIM === 'mysql_to_sebo' && count(array_unique(SeboYon::HEPSI)) === 2, 'iki ayrı yön sabiti');
$K = SeboKayitDurumu::GECISLER;
ok(sebo_gecis_izinli($K, 'yerel_taslak', 'gonderim_bekliyor'), 'taslak → gönderim bekliyor');
ok(!sebo_gecis_izinli($K, 'yerel_taslak', 'esitlendi'), 'taslak → eşitlendi DOĞRUDAN olamaz (gönderim + tekrar okuma şart)');
ok(!sebo_gecis_izinli($K, 'gonderiliyor', 'esitlendi'), 'gönderiliyor → eşitlendi olamaz (önce doğrulanıyor)');
ok(sebo_gecis_izinli($K, 'dogrulaniyor', 'esitlendi') && sebo_gecis_izinli($K, 'dogrulaniyor', 'inceleme_gerekli'), 'tekrar okuma: eşitlendi ya da inceleme');
ok(sebo_gecis_izinli($K, 'esitlendi', 'cakisma') && !sebo_gecis_izinli($K, 'cakisma', 'gonderim_bekliyor'), 'çakışmadan otomatik gönderim yok');
ok(!sebo_gecis_izinli($K, 'esitlendi', 'yerel_taslak'), 'SEBO kaynaklı kayıt sessizce yerel taslağa dönmez');
ok(SeboKayitDurumu::GONDERILEBILIR === ['yerel_taslak', 'gonderim_hatasi'], 'yalnız taslak/hata gönderilebilir');
foreach ($K as $kaynak => $hedefler) foreach ($hedefler as $h) ok(isset($K[$h]), "kayıt durum tablosu kapalı: $kaynak → $h");
$I = SeboIsDurumu::GECISLER;
ok(!sebo_gecis_izinli($I, 'belirsiz', 'calisiyor') && !sebo_gecis_izinli($I, 'belirsiz', 'tekrar_dene'), 'belirsiz iş körlemesine yeniden ÇALIŞTIRILMAZ');
ok($I['basarili'] === [] && $I['kalici_hata'] === [] && $I['iptal'] === [], 'son durumlar kapalı');
ok(!sebo_gecis_izinli($I, 'calisiyor', 'iptal'), 'çalışan iş iptal edilemez');
ok(sebo_hata_is_durumu(true, 1) === 'tekrar_dene' && sebo_hata_is_durumu(true, 5) === 'kalici_hata' && sebo_hata_is_durumu(false, 0) === 'kalici_hata',
    'deneme sınırı + kalıcı hata');
$k1 = sebo_idempotency_anahtari('palet_fisi', 42, ['ADET' => 160, 'DARA' => 69.0, 'x' => ['b' => 1, 'a' => 2]]);
$k2 = sebo_idempotency_anahtari('palet_fisi', 42, ['x' => ['a' => 2, 'b' => 1], 'DARA' => 69.0, 'ADET' => 160]);
$k3 = sebo_idempotency_anahtari('palet_fisi', 42, ['ADET' => 161, 'DARA' => 69.0, 'x' => ['b' => 1, 'a' => 2]]);
ok($k1 === $k2 && $k1 !== $k3 && str_starts_with($k1, 'palet_fisi:42:'), 'idempotency: anahtar sırası etkisiz, içerik değişince değişir');
$gk = sebo_gonderim_kanali();
ok($gk instanceof SeboGonderimKapali, 'gönderim kanalı fabrikası Faz 0\'da KAPALI döner');
$red = false;
try { $gk->gonder(['modul' => 'palet_fisi', 'yerel_id' => 1, 'idempotency' => $k1, 'kullanici_id' => 1, 'icerik' => []]); } catch (LogicException) { $red = true; }
ok($red, 'gönder() reddeder');

// ---------------------------------------------------------------- statik değişmezler
echo "Statik değişmezler\n";
$fb = (string)file_get_contents($ROOT . '/config/sebo_firebird.php');
$sk = (string)file_get_contents($ROOT . '/config/sebo_senkron.php');
$kod = static fn(string $s): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s', '~#[^\[][^\n]*~'], '', $s);
ok(!preg_match('/->(exec|beginTransaction|commit|lastInsertId)\s*\(/', $kod($fb)), 'adaptörde exec/transaction/commit çağrısı yok');
ok(substr_count($kod($fb), '->prepare(') === 1, 'adaptörde tek prepare (bekçili sec() kapısı)');
ok(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+[A-Z_]+\s+SET|DELETE\s+FROM)\b/i', $kod($fb) . $kod($sk)), 'SEBO dosyalarında DML metni yok');
ok(!preg_match('/\b(db\(\)|require[^;]*db\.php)/', $kod($fb) . $kod($sk)), 'MySQL bağlantısı (db.php) kullanılmaz');
ok(!str_contains((string)file_get_contents($ROOT . '/config/db.php'), 'sebo'), 'config/db.php SEBO içermez (değişmedi)');
$kullanan = [];
foreach (array_merge(glob($ROOT . '/*.php') ?: [], glob($ROOT . '/config/*.php') ?: [], glob($ROOT . '/halkayit/*.php') ?: []) as $f) {
    if (str_contains(basename($f), 'sebo_')) continue;
    if (preg_match('/sebo_(firebird|senkron)\.php/', (string)file_get_contents($f))) $kullanan[] = basename($f);
}
ok($kullanan === [], 'hiçbir sayfa/çekirdek SEBO adaptörünü require etmiyor (Faz 0)' . ($kullanan ? ': ' . implode(', ', $kullanan) : ''));
$gi = (string)file_get_contents($ROOT . '/.gitignore');
foreach (['*.fdb', '*.FDB', '*.fbk', '*.gdb', 'sebo.local.php', '.env.sebo'] as $kal) ok(str_contains($gi, $kal), ".gitignore: $kal");
$izli = shell_exec('cd ' . escapeshellarg($ROOT) . ' && git ls-files 2>/dev/null') ?? '';
ok(!preg_match('/\.(fdb|gdb|fbk)$/mi', $izli), 'depoda izlenen FDB/GDB/FBK dosyası yok');

echo "\nSonuç: $gecen geçti, $kalan kaldı\n";
exit($kalan === 0 ? 0 : 1);
