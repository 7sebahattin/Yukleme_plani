<?php
// =========================================================
// scripts/sebo_kopru_smoke.php — SEBO köprüsü Faz 1 testi (Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (migrate, idempotent, ajan DUR başlar) · 2 anahtar (DB'de tutulmaz, türetme, sabit) ·
//   3 imzalı uç (imza / zaman / yeniden oynatma / boyut) · 4 ajan uçtan uca (sahte SEBO kaynağı: dur/çalış, tam/fark,
//   silinme, SEBO değeri olduğu gibi, Firebird hatası) · 5 eşleme kuralları (birincil, devretme, pasif, öneri, rapor) ·
//   6 yetki kapıları (gerçek sayfa/uç alt süreçte: yönetici açık · ilgisiz izinli rol kapalı · yalnız yeni anahtarlı rol açık;
//   köprü yönetimi yalnız yönetici) · 7 statik değişmezler (Firebird'e yazma yolu yok, sitede adaptör yok, sır dosyaları gitignore).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
cari_t_sema_kur($db);
$db->exec("CREATE TABLE stok_tanimlar (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");

$sql = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st; })();
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();

echo "=== 1. Şema ===\n";
ok('kurulum öncesi sebo_kopru_hazir false', !sebo_kopru_hazir($db));
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$r = sebo_kopru_migrate($db);
ok('5 tablo oluşturuldu + durum satırı tohumu', count(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu')) === 5 && in_array('tohum', array_column($r, 'durum'), true));
ok('sebo_kopru_hazir true', sebo_kopru_hazir($db));
ok('ajan DURDURULMUŞ başlar, tam okuma istenmiş', $tek('SELECT durum_istek FROM sebo_kopru WHERE id = 1') === 'dur' && (int)$tek('SELECT tam_iste FROM sebo_kopru WHERE id = 1') === 1);
$r2 = sebo_kopru_migrate($db);
ok('ikinci çalıştırma: hepsi "var", tohum tekrarlanmaz', array_unique(array_column($r2, 'durum')) === ['var'] && (int)$tek('SELECT COUNT(*) FROM sebo_kopru') === 1);
ok('DDL: ALTER / FOREIGN KEY / DROP yok', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_kopru_tablolar())));

echo "\n=== 2. Anahtar ===\n";
ok('kaynak: uretilmedi (ana anahtar var, tuz yok)', sebo_kopru_anahtar_kaynak($db) === 'uretilmedi');
$istek = static function (array $veri, ?string $anahtar, ?int $sayac = null, ?int $zaman = null, ?string $govde = null) use ($db): array {
    $sayac ??= (int)$db->query('SELECT son_sayac FROM sebo_kopru WHERE id = 1')->fetchColumn() + 1;
    $zaman ??= time();
    $govde ??= (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    $imza = $anahtar === null ? str_repeat('0', 64) : sebo_kopru_imza($anahtar, $zaman, $sayac, $govde);
    return sebo_kopru_istek($db, ['x-sebo-zaman' => (string)$zaman, 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => $imza], $govde, time(), '127.0.0.1');
};
ok('anahtar yokken uç 503 anahtar_yok', $istek(['islem' => 'nabiz'], null)['kod'] === 503 && $istek(['islem' => 'nabiz'], null)['yanit']['hata'] === 'anahtar_yok');
$anahtar = sebo_kopru_anahtar_uret($db, 1);
ok('anahtar üretildi (64 hex), kaynak turetilmis', (bool)preg_match('/^[0-9a-f]{64}$/', $anahtar) && sebo_kopru_anahtar_kaynak($db) === 'turetilmis');
$satir = sebo_kopru_satir($db);
ok('anahtar DB\'de TUTULMAZ (yalnız tuz)', !str_contains(json_encode($satir), $anahtar) && strlen((string)$satir['anahtar_tuz']) === 32);
ok('audit: anahtar_uret kaydı DEĞER içermez', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_kopru' AND action = 'anahtar_uret'") === 1
    && !str_contains((string)$tek("SELECT new_values FROM audit_log WHERE action = 'anahtar_uret'"), $anahtar));
putenv('HKS_CRED_KEY=baska-ana-anahtar-0123456789abcdef');
ok('ana anahtar değişince türetilen anahtar değişir', sebo_kopru_anahtar($db) !== $anahtar);
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
ok('aynı ana anahtar + tuz → aynı anahtar', sebo_kopru_anahtar($db) === $anahtar);
putenv('SEBO_KOPRU_ANAHTAR=' . str_repeat('s', 40));
$hata = null; try { sebo_kopru_anahtar_uret($db, 1); } catch (RuntimeException $e) { $hata = $e->getMessage(); }
ok('sabit anahtar tanımlıysa kaynak sabit ve üretim reddedilir', sebo_kopru_anahtar_kaynak($db) === 'sabit' && sebo_kopru_anahtar($db) === str_repeat('s', 40) && $hata !== null);
putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY');
ok('ana anahtar yoksa kaynak ana_anahtar_yok, anahtar null', sebo_kopru_anahtar_kaynak($db) === 'ana_anahtar_yok' && sebo_kopru_anahtar($db) === null);
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');

echo "\n=== 3. İmzalı uç ===\n";
$r = $istek(['islem' => 'nabiz', 'surum' => '1.0.0', 'durum' => ['fb' => 'tamam', 'parola' => 'GİZLİ', 'kart_say' => ['cari' => 3]]], $anahtar, 5000);
ok('geçerli nabız 200, komut dur (yönetici çalıştırmadı), tam_iste false', $r['kod'] === 200 && $r['yanit']['komut'] === 'dur' && $r['yanit']['tam_iste'] === false && $r['yanit']['aralik_sn'] === SEBO_KOPRU_ARALIK_DUR_SN);
$satir = sebo_kopru_satir($db);
ok('nabız kaydedildi; ajan durumu yalnız beyaz listedeki alanlar (parola alanı atıldı)', $satir['son_nabiz'] !== null && $satir['ajan_surum'] === '1.0.0' && !str_contains((string)$satir['ajan_durum'], 'GİZLİ') && str_contains((string)$satir['ajan_durum'], '"cari":3'));
ok('aynı sayaç → 409 tekrar (yeniden oynatma)', $istek(['islem' => 'nabiz'], $anahtar, 5000)['kod'] === 409);
ok('küçük sayaç → 409', $istek(['islem' => 'nabiz'], $anahtar, 4999)['kod'] === 409);
$once = (int)$tek('SELECT son_sayac FROM sebo_kopru WHERE id = 1');
ok('yanlış anahtar → 401 imza; sayaç İLERLEMEZ', $istek(['islem' => 'nabiz'], str_repeat('x', 64), 9_000_000)['yanit']['hata'] === 'imza' && (int)$tek('SELECT son_sayac FROM sebo_kopru WHERE id = 1') === $once);
ok('zaman penceresi dışı → 401 zaman', $istek(['islem' => 'nabiz'], $anahtar, 6000, time() - SEBO_KOPRU_ZAMAN_PENCERE - 5)['yanit']['hata'] === 'zaman');
ok('gövde değişirse imza tutmaz', (function () use ($db, $anahtar): bool {
    $z = time(); $g = '{"islem":"nabiz"}';
    $r = sebo_kopru_istek($db, ['x-sebo-zaman' => (string)$z, 'x-sebo-sayac' => '7000', 'x-sebo-imza' => sebo_kopru_imza($anahtar, $z, 7000, $g)], '{"islem":"tam_bitti"}', $z);
    return $r['kod'] === 401;
})());
ok('başlık eksik → 401', sebo_kopru_istek($db, [], '{}', time())['kod'] === 401);
ok('JSON olmayan gövde → 400 json', $istek([], $anahtar, null, null, 'bozuk')['yanit']['hata'] === 'json');
ok('bilinmeyen işlem → 400 islem', $istek(['islem' => 'sil_hepsini'], $anahtar)['yanit']['hata'] === 'islem');
ok('çok büyük gövde → 413', $istek([], $anahtar, null, null, str_repeat('a', SEBO_KOPRU_GOVDE_AZAMI + 1))['kod'] === 413);
ok('geçersiz kart türü → 422', $istek(['islem' => 'kartlar', 'tur' => 'fatura', 'satirlar' => []], $anahtar)['kod'] === 422);
ok('bozuk kart satırı (ref ≠ anahtar) → 422', $istek(['islem' => 'kartlar', 'tur' => 'cari', 'satirlar' => [['anahtar' => '5', 'ref' => 6]]], $anahtar)['kod'] === 422);
ok('geçersiz UTF-8 ad → 422', $istek([], $anahtar, null, null, '{"islem":"kartlar","tur":"cari","satirlar":[{"anahtar":"5","ref":5,"ad":"' . "\xC3" . '"}]}')['kod'] !== 200);

echo "\n=== 4. Ajan uçtan uca (sahte SEBO kaynağı) ===\n";
final class SahteSebo implements SeboKartKaynagi
{
    public int $cagri = 0;
    public ?SeboHata $hata = null;
    public array $kart = [];
    public array $kul = [];
    public function kartHam(string $tur): array { $this->cagri++; if ($this->hata) throw $this->hata; return $this->kart[$tur] ?? []; }
    public function kullanimHam(): array { $this->cagri++; return $this->kul; }
}
$sahte = new SahteSebo();
$sahte->kart = [
    'cari' => [['REF' => 21, 'KODU' => 'M001      ', 'ADI' => 'ÖRNEK MÜŞTERİ A.Ş.   ', 'TIP_REF' => 1, 'PASIF' => 0, 'GRUP_KODU' => '  ', 'OZEL_KODU' => null],
               ['REF' => 22, 'KODU' => 'U001', 'ADI' => 'ÜRETİCİ BİR', 'TIP_REF' => 2, 'PASIF' => 0],
               ['REF' => 23, 'KODU' => 'U002', 'ADI' => 'Üretici Karışık Yazım', 'TIP_REF' => 2, 'PASIF' => 1]],
    'stok' => [['REF' => 5, 'KODU' => 'NAR', 'ADI' => 'NAR', 'TIP_REF' => 1, 'PASIF' => 0]],
    'ambalaj' => [['REF' => 7, 'ADI' => 'PLASTİK KASA 30X50', 'AGIRLIK' => '1.80', 'STOK_REF' => null, 'PASIF' => 0, 'GRUP_KODU' => 'K', 'YABANCI_ADI' => 'CRATE']],
    'palet' => [['REF' => 2, 'ADI' => '100X120 İHRACAT PALETİ', 'AGIRLIK' => '18.00', 'PASIF' => 0]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']],
    'kullanici' => [['USER_NAME' => 'SEBOKUL1  ', 'SAY' => 40], ['USER_NAME' => 'SEBOKUL2', 'SAY' => 3]],
];
$sahte->kul = [
    ['TUR' => 'cari', 'ROL' => 'musteri', 'REF' => 21, 'SAY' => 12, 'SON' => '2026-12-10'],
    ['TUR' => 'cari', 'ROL' => 'mustahsil', 'REF' => 21, 'SAY' => 2, 'SON' => '2026-12-11'],
    ['TUR' => 'cari', 'ROL' => 'mustahsil', 'REF' => 22, 'SAY' => 9, 'SON' => '2026-12-09'],
    ['TUR' => 'stok', 'ROL' => 'palet_fisi', 'REF' => 5, 'SAY' => 14, 'SON' => '2026-12-11'],
    ['TUR' => 'ambalaj', 'ROL' => 'palet_fisi', 'REF' => 7, 'SAY' => 14, 'SON' => '2026-12-11'],
    ['TUR' => 'palet', 'ROL' => 'palet_fisi', 'REF' => 2, 'SAY' => 14, 'SON' => '2026-12-11'],
    ['TUR' => 'sube', 'ROL' => 'palet_fisi', 'REF' => 1, 'SAY' => 14, 'SON' => '2026-12-11'],
    ['TUR' => 'kullanici', 'ROL' => 'palet_fisi', 'REF' => 'SEBOKUL1  ', 'SAY' => 14, 'SON' => '2026-12-11'],
    ['TUR' => 'cari', 'ROL' => 'musteri', 'REF' => 999, 'SAY' => 1, 'SON' => '2026-12-01'],   // SEBO'da kartı olmayan ref
];
$durumDosyasi = sys_get_temp_dir() . '/sebo_ajan_durum_' . getmypid() . '.json';
@unlink($durumDosyasi);
register_shutdown_function(static fn() => @unlink($durumDosyasi));
$sahteSaat = (float)time();
$tasima = static function (string $govde, array $baslik) use ($db, &$sahteSaat): array {
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, (int)$sahteSaat, '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$ajan = new KopruAjani($anahtar, $sahte, $tasima, new AjanDurum($durumDosyasi), static function () use (&$sahteSaat): float { return $sahteSaat; });
$t = $ajan->tur();
ok('site DUR derken ajan Firebird\'i OKUMAZ (kaynak çağrısı 0)', $t['komut'] === 'dur' && $sahte->cagri === 0);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
ok('audit: durum değişikliği kaydı', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_kopru' AND action = 'durum'") === 1);
$sahteSaat += 1;
$t = $ajan->tur();
ok('çalış: tam gönderim (6 tür), aralık çalışma aralığı', $t['komut'] === 'calis' && $t['aralik_sn'] === SEBO_KOPRU_ARALIK_SN && ($t['ozet']['kart']['cari'] ?? '') === 'tam 3' && ($t['ozet']['kart']['kullanici'] ?? '') === 'tam 2', json_encode($t));
ok('sebo_kartlar: 3 cari + 1 stok + 1 ambalaj + 1 palet + 1 şube + 2 kullanıcı', (int)$tek('SELECT COUNT(*) FROM sebo_kartlar') === 9);
ok('SEBO değeri OLDUĞU GİBİ (yalnız kırpma; büyük harf dönüşümü YOK)', $tek("SELECT ad FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='23'") === 'Üretici Karışık Yazım'
    && $tek("SELECT kod FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='21'") === 'M001' && $tek("SELECT ad FROM sebo_kartlar WHERE tur='kullanici' AND sebo_anahtar='SEBOKUL1'") === 'SEBOKUL1');
ok('ambalaj: ağırlık + ek (grup kodu, yabancı adı)', (float)$tek("SELECT agirlik FROM sebo_kartlar WHERE tur='ambalaj'") === 1.8 && str_contains((string)$tek("SELECT ek FROM sebo_kartlar WHERE tur='ambalaj'"), 'CRATE'));
ok('pasif bayrağı', (int)$tek("SELECT pasif FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='23'") === 1);
ok('kullanım: cari 21 = müşteri 12 + müstahsil 2 = 14, son = en geç tarih', (int)$tek("SELECT kullanim_say FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='21'") === 14
    && $tek("SELECT son_kullanim FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='21'") === '2026-12-11'
    && json_decode((string)$tek("SELECT kullanim FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='21'"), true) === ['mustahsil' => 2, 'musteri' => 12]);
ok('kullanım: kullanıcı adı kırpılarak eşleşti; kartı olmayan ref yazılmadı', (int)$tek("SELECT kullanim_say FROM sebo_kartlar WHERE tur='kullanici' AND sebo_anahtar='SEBOKUL1'") === 14
    && (int)$tek("SELECT COUNT(*) FROM sebo_kartlar WHERE sebo_anahtar='999'") === 0);
ok('tam okuma bitti → tam_iste 0; sebo_sync_state kart:/kullanim: kapsamları', (int)$tek('SELECT tam_iste FROM sebo_kopru WHERE id = 1') === 0
    && (int)$tek("SELECT kayit_say FROM sebo_sync_state WHERE kapsam = 'kart:cari'") === 3 && $tek("SELECT son_uzlastirma FROM sebo_sync_state WHERE kapsam = 'kart:cari'") !== null
    && (int)$tek("SELECT COUNT(*) FROM sebo_sync_state WHERE kapsam LIKE 'kullanim:%'") === 6);
$sahteSaat += 60;
$t = $ajan->tur();
ok('değişiklik yoksa hiçbir kart/kullanım gönderilmez', ($t['ozet']['kart']['cari'] ?? '') === 'degisiklik_yok' && ($t['ozet']['kullanim'] ?? '') === 'degisiklik_yok', json_encode($t));
$sahte->kart['stok'][0]['ADI'] = 'NAR (YENİ AD)';
$sahte->kart['stok'][] = ['REF' => 6, 'KODU' => 'LIMON', 'ADI' => 'LİMON', 'TIP_REF' => 1, 'PASIF' => 0];
$sahteSaat += 60;
$t = $ajan->tur();
ok('değişen + yeni stok kartı FARK olarak (2 satır) gider', ($t['ozet']['kart']['stok'] ?? '') === 'fark 2' && $tek("SELECT ad FROM sebo_kartlar WHERE tur='stok' AND sebo_anahtar='5'") === 'NAR (YENİ AD)');
array_pop($sahte->kart['cari']);
$sahteSaat += 60;
$t = $ajan->tur();
ok('SEBO\'da kaybolan kart → tam gönderim, satır SİLİNMEZ, silindi=1', ($t['ozet']['kart']['cari'] ?? '') === 'tam 2' && (int)$tek("SELECT silindi FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='23'") === 1);
$sahte->kart['cari'][] = ['REF' => 23, 'KODU' => 'U002', 'ADI' => 'Üretici Karışık Yazım', 'TIP_REF' => 2, 'PASIF' => 1];
$sahteSaat += 60;
$ajan->tur();
ok('geri gelen kart silindi=0 olur', (int)$tek("SELECT silindi FROM sebo_kartlar WHERE tur='cari' AND sebo_anahtar='23'") === 0);
$d = json_decode((string)file_get_contents($durumDosyasi), true);
ok('ajan durum dosyası: sayaç sitedeki son sayaçla aynı (kesin artan), anahtar YOK', (int)$d['sayac'] === (int)$tek('SELECT son_sayac FROM sebo_kopru WHERE id = 1') && !str_contains((string)file_get_contents($durumDosyasi), $anahtar));
$sahte->hata = new SeboHata(SeboHata::BAGLANTI, 'Firebird sunucusuna bağlanılamadı.', 335544721, true);
$sahteSaat += 60;
$t = $ajan->tur();
ok('Firebird hatası: tur çökmez, hata siteye bildirilir', ($t['ozet']['hata'] ?? '') === SeboHata::BAGLANTI && str_contains((string)$tek('SELECT son_hata FROM sebo_kopru WHERE id = 1'), 'bağlanılamadı'));
$sahte->hata = null;
sebo_kopru_durum_ayarla($db, null, true, 1);
$sahteSaat += 60;
$t = $ajan->tur();
ok('yönetici "tam yeniden oku" → tüm türler tam gider', ($t['ozet']['kart']['stok'] ?? '') === 'tam 2' && (int)$tek('SELECT tam_iste FROM sebo_kopru WHERE id = 1') === 0);
$ikinci = new KopruAjani($anahtar, $sahte, $tasima, new AjanDurum(sys_get_temp_dir() . '/sebo_ajan_ikinci_' . getmypid() . '.json'), static fn(): float => 1.0);
$hata = null; try { $ikinci->istek(['islem' => 'nabiz']); } catch (AjanSiteHatasi $e) { $hata = $e; }
@unlink(sys_get_temp_dir() . '/sebo_ajan_ikinci_' . getmypid() . '.json');
ok('ikinci (eski sayaçlı / saat kaymış) ajan reddedilir', $hata !== null && in_array($hata->neden, ['tekrar', 'zaman'], true));
ok('ajan_kart_satirlari: REF\'siz satır atlanır, CHAR dolgusu kırpılır', count(ajan_kart_satirlari('cari', [['REF' => null, 'ADI' => 'X'], ['REF' => '8', 'KODU' => 'A  ', 'ADI' => ' B ']])) === 1
    && ajan_kart_satirlari('cari', [['REF' => '8', 'KODU' => 'A  ', 'ADI' => ' B ']])[0]['kod'] === 'A');

echo "\n=== 5. Eşleme kuralları ===\n";
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('C00001', 'ÖRNEK MÜŞTERİ A.Ş.', 'musteri', 1), ('C00002', 'ÜRETİCİ BİR', 'tedarikci', 1), ('C00003', 'PASİF CARİ', 'musteri', 0), ('C00004', 'ÜRETİCİ BİR', 'tedarikci', 1)");
$cari = array_column($sql("SELECT id, kod FROM cari_kartlar WHERE kod LIKE 'C0000%'")->fetchAll(), 'id', 'kod');
$db->exec("INSERT INTO stok_tanimlar (tur, kod, ad) VALUES ('ambalaj_tip', 'kasa', 'KASA'), ('ambalaj_tip', 'palet', 'PALET')");
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip, aktif, ambalaj_tip_id) VALUES ('S1', 'NAR', 'urun', 1, NULL), ('S2', 'PLASTİK KASA 30X50', 'ambalaj', 1, 1), ('S3', 'İHRACAT PALETİ', 'ambalaj', 1, 2)");
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('D1', 'MERKEZ')");
ok('yerel seçenekler türe göre süzülür (ürün / kasa / palet ayrı)', array_column(sebo_yerel_secenekler($db, 'stok'), 'ad') === ['NAR'] && array_column(sebo_yerel_secenekler($db, 'ambalaj'), 'ad') === ['PLASTİK KASA 30X50'] && array_column(sebo_yerel_secenekler($db, 'palet'), 'ad') === ['İHRACAT PALETİ']);
$liste = sebo_esleme_liste($db, 'cari', 'hepsi');
$oneri = array_column($liste, 'oneri', 'sebo_anahtar');
ok('öneri: tam ad eşleşmesi gösterilir; aynı adlı iki aday varsa öneri YOK; hiçbir şey kaydedilmez', $oneri['21'] === (int)$cari['C00001'] && $oneri['22'] === null && (int)$tek('SELECT COUNT(*) FROM sebo_esleme') === 0);
ok('süzgeç: kullanılan-eşleşmemiş = kullanılan 2 cari (21, 22)', array_column(sebo_esleme_liste($db, 'cari', 'kullanilan_eslesmemis'), 'sebo_anahtar') === ['21', '22']);
$r = sebo_esleme_kaydet($db, 'cari', '22', (int)$cari['C00002'], false, 'sebo adı düzensiz', 1);
ok('ilk bağ otomatik birincil; not Türkçe BÜYÜK HARF', (int)$r['yeni']['birincil'] === 1 && $r['yeni']['notu'] === 'SEBO ADI DÜZENSİZ' && $r['yeni']['yerel_tablo'] === 'cari_kartlar');
$r = sebo_esleme_kaydet($db, 'cari', '23', (int)$cari['C00002'], false, '', 1);
ok('aynı yerel karta ikinci SEBO kartı → birincil DEĞİL', (int)$r['yeni']['birincil'] === 0);
sebo_esleme_kaydet($db, 'cari', '23', (int)$cari['C00002'], true, '', 1);
ok('birincil=true → diğerinin birincilliği kalkar (tek birincil)', (int)$tek("SELECT birincil FROM sebo_esleme WHERE sebo_anahtar='22'") === 0 && (int)$tek("SELECT COUNT(*) FROM sebo_esleme WHERE tur='cari' AND yerel_id=? AND birincil=1", [(int)$cari['C00002']]) === 1);
sebo_esleme_kaldir($db, 'cari', '23', 1);
ok('birincil kaldırılınca kalan bağ birincil olur (devretme)', (int)$tek("SELECT birincil FROM sebo_esleme WHERE sebo_anahtar='22'") === 1);
$hatalar = [];
foreach ([['cari', '21', 99999], ['cari', '21', (int)$cari['C00003']], ['cari', '404', (int)$cari['C00001']], ['fatura', '1', 1], ['stok', '5', (int)$cari['C00001'] + 100]] as [$tt, $aa, $yy]) {
    try { sebo_esleme_kaydet($db, $tt, $aa, $yy, false, '', 1); $hatalar[] = 'kabul'; } catch (InvalidArgumentException $e) { $hatalar[] = 'red'; }
}
ok('reddedilir: olmayan yerel kart · pasif karta yeni bağ · olmayan SEBO kartı · geçersiz tür · türe uymayan kart', $hatalar === ['red', 'red', 'red', 'red', 'red']);
sebo_esleme_kaydet($db, 'kullanici', 'SEBOKUL1', 2, false, '', 1);
sebo_esleme_kaydet($db, 'ambalaj', '7', (int)$tek("SELECT id FROM stok_kartlar WHERE kod='S2'"), false, '', 1);
ok('kullanıcı ve ambalaj eşlemesi (users / stok_kartlar)', $tek("SELECT yerel_tablo FROM sebo_esleme WHERE tur='kullanici'") === 'users' && $tek("SELECT yerel_tablo FROM sebo_esleme WHERE tur='ambalaj'") === 'stok_kartlar');
$oz = sebo_esleme_ozet($db);
ok('rapor: cari 3 kart · 2 kullanılan · 1 eşleşen · 1 kullanılan-eşleşmeyen', $oz['cari'] === ['toplam' => 3, 'kullanilan' => 2, 'eslesen' => 1, 'kullanilan_eslesmeyen' => 1, 'silinmis' => 0], json_encode($oz['cari']));
ok('audit: eşleme create/update/delete kayıtları (module sebo_esleme)', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_esleme' AND action='create'") === 4
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_esleme' AND action='update'") === 1 && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_esleme' AND action='delete'") === 1);
ok('SEBO\'dan yeniden gelen kart eşlemeyi BOZMAZ', (function () use ($istek, $anahtar, $tek): bool {
    $istek(['islem' => 'kartlar', 'tur' => 'cari', 'tam' => true, 'satirlar' => [['anahtar' => '22', 'ref' => 22, 'kod' => 'U001', 'ad' => 'ÜRETİCİ BİR (DÜZELDİ)'], ['anahtar' => '21', 'ref' => 21, 'kod' => 'M001', 'ad' => 'ÖRNEK MÜŞTERİ A.Ş.'], ['anahtar' => '23', 'ref' => 23, 'ad' => 'X']]], $anahtar);
    return (int)$tek("SELECT COUNT(*) FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='22'") === 1;
})());

echo "\n=== 6. Yetki kapıları (gerçek sayfa / uç, alt süreç) ===\n";
$CSRF = 'test-csrf-belirteci';
$sayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'sebo_esleme.php']);
$kaydet = static fn(array $post, array $s = []) => cari_t_istek($s + ['dosya' => 'sebo_esleme_kaydet.php', 'post' => $post + ['csrf' => $CSRF]]);
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;
$r = $sayfa(['admin' => true]);
ok('yönetici: sayfa açılır, Özet + Köprü sekmesi görünür', $r['hata'] === null && str_contains($r['govde'], 'Eşleşme raporu') && str_contains($r['govde'], 'sekme=kopru'), (string)$r['hata']);
$ilgisiz = ['records.read', 'records.write', 'users.admin', 'reports.export', 'muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.edit', 'muhasebe.cari_logo_aktarim.read', 'muhasebe.cari.read', 'muhasebe.cari.edit', 'muhasebe.stok_kartlari.read', 'siparis.read'];
ok('ilgisiz izinli rol (users.admin, cari, palet fişleri, …): sayfa KAPALI', $yasak($sayfa(['admin' => false, 'perms' => $ilgisiz])));
ok('ilgisiz izinli rol: kaydet ucu KAPALI', $yasak($kaydet(['islem' => 'esle', 'tur' => 'cari', 'anahtar' => '21', 'yerel_id' => (string)$cari['C00001']], ['admin' => false, 'perms' => $ilgisiz])));
$r = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_esleme.read'], 'get' => ['sekme' => 'cari', 'suzgec' => 'hepsi']]);
ok('yalnız muhasebe.sebo_esleme.read: liste açılır, eşle formu YOK, Köprü sekmesi YOK', $r['hata'] === null && str_contains($r['govde'], 'ÖRNEK MÜŞTERİ') && !str_contains($r['govde'], 'sebo-esle-form') && !str_contains($r['govde'], 'sekme=kopru'), (string)$r['hata']);
ok('yalnız read: eşle POST reddedilir', $yasak($kaydet(['islem' => 'esle', 'tur' => 'cari', 'anahtar' => '21', 'yerel_id' => (string)$cari['C00001']], ['admin' => false, 'perms' => ['muhasebe.sebo_esleme.read']])));
$rw = ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit'];
$r = $sayfa(['admin' => false, 'perms' => $rw, 'get' => ['sekme' => 'cari', 'suzgec' => 'hepsi']]);
ok('read + edit: eşle formu + datalist + öneri onay düğmesi görünür', str_contains($r['govde'], 'sebo-esle-form') && str_contains($r['govde'], 'id="seboYerel"') && str_contains($r['govde'], 'Öneriyi onayla'));
$r = $kaydet(['islem' => 'esle', 'tur' => 'cari', 'anahtar' => '21', 'yerel' => 'C00001 — ÖRNEK MÜŞTERİ A.Ş. #' . $cari['C00001'], 'suzgec' => 'hepsi'], ['admin' => false, 'perms' => $rw]);
ok('read + edit: datalist değeriyle (#id) eşle → başarı + 303 geri', $r['hata'] === null && ($r['flash']['type'] ?? '') === 'success' && (int)$tek("SELECT yerel_id FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='21'") === (int)$cari['C00001']
    && (bool)array_filter($r['basliklar'], fn($h) => str_contains($h, 'sebo_esleme.php?sekme=cari&suzgec=hepsi')), json_encode($r['flash']) . $r['hata']);
ok('read + edit: köprü ÇALIŞ/DUR reddedilir (yalnız yönetici)', $yasak($kaydet(['islem' => 'kopru_dur'], ['admin' => false, 'perms' => $rw])) && $tek('SELECT durum_istek FROM sebo_kopru WHERE id = 1') === 'calis');
ok('read + edit: anahtar üretimi reddedilir', $yasak($kaydet(['islem' => 'anahtar_uret'], ['admin' => false, 'perms' => $rw])));
ok('read + edit: Köprü sekmesi açılmaz (özet gösterilir)', !str_contains($sayfa(['admin' => false, 'perms' => $rw, 'get' => ['sekme' => 'kopru']])['govde'], 'Ajan paketi'));
$r = $kaydet(['islem' => 'kopru_dur'], ['admin' => true]);
ok('yönetici: DUR komutu', ($r['flash']['type'] ?? '') === 'success' && $tek('SELECT durum_istek FROM sebo_kopru WHERE id = 1') === 'dur');
$sid = 'sebotest' . getmypid();
$r = $kaydet(['islem' => 'anahtar_uret'], ['admin' => true, 'sid' => $sid]);
$yeni = sebo_kopru_anahtar($db);
$r1 = $sayfa(['admin' => true, 'sid' => $sid, 'get' => ['sekme' => 'kopru']]);
$r2 = $sayfa(['admin' => true, 'sid' => $sid, 'get' => ['sekme' => 'kopru']]);
ok('yönetici: yeni anahtar YALNIZ bir kez gösterilir, eski anahtar geçersiz', $yeni !== $anahtar && str_contains($r1['govde'], (string)$yeni) && !str_contains($r2['govde'], (string)$yeni)
    && $istek(['islem' => 'nabiz'], $anahtar)['yanit']['hata'] === 'imza');
ok('CSRF belirteci yoksa yazma yok', (function () use ($tek): bool {
    $r = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'post' => ['islem' => 'kopru_calis'], 'admin' => true]);
    return $r['kod'] === 403 && $tek('SELECT durum_istek FROM sebo_kopru WHERE id = 1') === 'dur';
})());
ok('kaydet ucuna GET → 405', cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true])['kod'] === 405);
$zip = sys_get_temp_dir() . '/sebo_paket_' . getmypid() . '.zip';
$r = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['sekme' => 'kopru', 'paket' => '1'], 'server' => ['HTTPS' => 'on', 'HTTP_HOST' => 'ornek.test', 'SCRIPT_NAME' => '/sebo_esleme.php'], 'govde_dosya' => $zip]);
$z = new ZipArchive();
$acik = is_file($zip) && $z->open($zip) === true;
$adlar = []; $icerik = '';
if ($acik) { for ($i = 0; $i < $z->numFiles; $i++) { $adlar[] = $z->getNameIndex($i); $icerik .= (string)$z->getFromIndex($i); } $z->close(); }
@unlink($zip);
sort($adlar);
ok('yönetici: ajan paketi zip (10 dosya, site adresi ayar örneğinde, SIR YOK)', $acik && count($adlar) === 10 && in_array('SeboKopru/lib/sebo_firebird.php', $adlar, true) && in_array('SeboKopru/baslat.vbs', $adlar, true)
    && str_contains($icerik, "'https://ornek.test/sebo_kopru.php'") && !str_contains($icerik, (string)$yeni), implode(',', $adlar));
ok('read + edit rolü paketi indiremez (Köprü sekmesi yok)', (function () use ($rw): bool {
    $r = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => false, 'perms' => $rw, 'get' => ['sekme' => 'kopru', 'paket' => '1']]);
    return !str_starts_with((string)$r['govde'], 'PK');
})());
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'records.delete', 'reports.read', 'reports.export', 'users.admin', 'siparis.read', 'muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.edit', 'muhasebe.cari.read']);
ok('varsayılan KAPALI: eski izinlerden türetilmez', !array_filter($genis, fn($p) => str_contains($p, 'sebo')));
ok('varsayılan KAPALI: kurulum tohumunda yok', !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), "'muhasebe.sebo_esleme"));
ok('Roller kataloğu: read + edit etiketli', isset(muhasebe_rol_katalog()['muhasebe.sebo_esleme.read']) && isset(muhasebe_rol_katalog()['muhasebe.sebo_esleme.edit']));

echo "\n=== 7. Statik değişmezler ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['sebo_kopru.php', 'sebo_esleme.php', 'sebo_esleme_kaydet.php', 'config/sebo_kopru_core.php', 'config/sebo_kopru_sema.php'] as $f) {
    ok("$f: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($f)));
}
$uc = $kod('sebo_kopru.php');
ok('sebo_kopru.php: yalnız POST, oturum/require_login yok, tek işleyici sebo_kopru_istek', str_contains($uc, "!== 'POST'") && !str_contains($uc, 'require_login') && !str_contains($uc, 'session_start') && str_contains($uc, 'sebo_kopru_istek('));
$ajanKod = $kod('tools/sebo_kopru/kopru_lib.php') . $kod('tools/sebo_kopru/ajan.php');
ok('ajan: Firebird\'e yazma yolu yok (exec/beginTransaction/DML metni yok)', !preg_match('/->(exec|beginTransaction|commit)\s*\(/', $ajanKod) && !preg_match('/\b(INSERT\s+INTO|UPDATE\s+[A-Z_]+\s+SET|DELETE\s+FROM)\b/i', $ajanKod));
ok('ajan: yalnız CLI', str_contains($kod('tools/sebo_kopru/kopru_lib.php'), "PHP_SAPI !== 'cli'") && str_contains($kod('tools/sebo_kopru/ajan.php'), "PHP_SAPI !== 'cli'"));
ok('ajan: host boşsa (canlı FDB dosyasını doğrudan açma) reddeder', str_contains($kod('tools/sebo_kopru/kopru_lib.php'), "\$fb['host'] === ''"));
ok('baslat.vbs penceresiz (Run …, 0, False + php-win.exe)', str_contains((string)file_get_contents($ROOT . '/tools/sebo_kopru/baslat.vbs'), ', 0, False') && str_contains((string)file_get_contents($ROOT . '/tools/sebo_kopru/baslat.vbs'), 'php-win.exe'));
$gi = (string)file_get_contents($ROOT . '/.gitignore');
foreach (['tools/sebo_kopru/ayar.php', 'tools/sebo_kopru/durum.json', 'tools/sebo_kopru/php/'] as $k) ok(".gitignore: $k", str_contains($gi, $k));
ok('tools/ web\'e kapalı (.htaccess)', str_contains((string)file_get_contents($ROOT . '/tools/.htaccess'), 'Require all denied'));
foreach (sebo_ajan_paket_dosyalari() as $ic => $dis) ok("paket dosyası var: $ic", is_file($dis));
ok('sw.js: sebo_*.php önbelleğe alınmaz', str_contains((string)file_get_contents($ROOT . '/sw.js'), '/\/sebo_[a-z_]*\.php(\/|$)/'));
ok('imza sözleşmesi tek yerde (sebo_senkron.php); ajan ve site aynı fonksiyonu kullanır', str_contains($kod('config/sebo_senkron.php'), 'function sebo_kopru_imza(') && str_contains($ajanKod, 'sebo_kopru_imza(') && str_contains($kod('config/sebo_kopru_core.php'), 'sebo_kopru_imza('));

siparis_test_bitir();
