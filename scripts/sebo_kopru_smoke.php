<?php
// =========================================================
// scripts/sebo_kopru_smoke.php — SEBO köprüsü Faz 1 + Faz 2 testi (Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (migrate, idempotent, ajan DUR başlar) · 2 anahtar (DB'de tutulmaz, türetme, sabit) ·
//   3 imzalı uç (imza / zaman / yeniden oynatma / boyut) · 4 ajan uçtan uca (sahte SEBO kaynağı: dur/çalış, tam/fark,
//   silinme, SEBO değeri olduğu gibi, Firebird hatası) · 5 eşleme kuralları (birincil, devretme, pasif, öneri, rapor) ·
//   6 yetki kapıları (gerçek sayfa/uç alt süreçte: yönetici açık · ilgisiz izinli rol kapalı · yalnız yeni anahtarlı rol açık;
//   köprü yönetimi yalnız yönetici) · 8 Faz 2 palet fişi aynası (tam/artımlı GUNCE okuma, yarıda kesilme, silinme,
//   uzlaştırma, doğrulama, liste/toplam, sayfa yetki kapısı) · 9 araç yükleme aynası (aynı desen: tam/artımlı GUNCE 'AY',
//   kesinti, silinme, tutarlılık denetimi, palet fişi bağı, kişisel veri okunmaz, liste/ayrıntı, sayfa kapısı) · 7 statik değişmezler (Firebird'e yazma yolu yok, sitede adaptör yok, sır dosyaları gitignore).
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
ok('51 tablo (Faz 1: 5 + Faz 2 ayna: 2 + Faz 3 gönderim: 3 + Faz 4 açıklama: 1 + araç yükleme aynası: 2 + v682 araç yükleme ek alanları: 1 + araç yükleme gönderimi: 2 + ihracat faturası aynası: 3 + maliyet tanımları aynası: 3 + fatura hazırlama taslakları: 3 + alış faturası aynası: 2 + stok giriş fişi aynası: 2 + kasa fişi aynası: 1 + cari hareketleri aynası: 1 + v658 satış faturası aynası: 2 + ek aynalar (çek 2, dövizli fiş 1, stok dönüşüm 2, transfer 2): 7 + cari dekont aynası: 2 + v694 ihracat faturası GİB işareti: 1 + v701 kayıt düzeltme: 1 + v738 taslak ek alanları: 1 + v743 fatura ek alanları: 1 + v743 taslak ek alanları (KDV, masraf, not): 1 + v747 taslağın araç yüklemeleri: 1 + v754 satış faturası düzeltme kayıtları: 1 + sevk irsaliyesi düzeltme kayıtları: 1) oluşturuldu + durum satırı tohumu', count(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu' && !str_starts_with($x['tablo'], 'ek kolonlar: '))) === 51 && in_array('tohum', array_column($r, 'durum'), true));
ok('sebo_kopru_hazir true', sebo_kopru_hazir($db));
require_once $ROOT . '/config/sebo_ana_esleme.php';
sebo_ana_ac_kapat($db, false, 1);   // bu test ELLE eşlemeyi sınar; kendiliğinden açma scripts/sebo_ana_esleme_smoke.php'de
ok('ajan DURDURULMUŞ başlar, tam okuma istenmiş', $tek('SELECT durum_istek FROM sebo_kopru WHERE id = 1') === 'dur' && (int)$tek('SELECT tam_iste FROM sebo_kopru WHERE id = 1') === 1);
$r2 = sebo_kopru_migrate($db);
ok('ikinci çalıştırma: hepsi "var", tohum tekrarlanmaz', array_unique(array_column($r2, 'durum')) === ['var'] && (int)$tek('SELECT COUNT(*) FROM sebo_kopru') === 1);
ok('DDL: ALTER / FOREIGN KEY / DROP yok', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_kopru_tablolar() + sebo_palet_tablolar() + sebo_gonderim_tablolar() + sebo_izleme_tablolar() + sebo_yukleme_tablolar() + sebo_fatura_tablolar())));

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
ok('çalış: tam gönderim (7 tür), aralık çalışma aralığı', $t['komut'] === 'calis' && $t['aralik_sn'] === SEBO_KOPRU_ARALIK_SN && ($t['ozet']['kart']['cari'] ?? '') === 'tam 3' && ($t['ozet']['kart']['kullanici'] ?? '') === 'tam 2', json_encode($t));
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
    && (int)$tek("SELECT COUNT(*) FROM sebo_sync_state WHERE kapsam LIKE 'kullanim:%'") === count(sebo_kart_turleri()));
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
$adlar = []; $icerik = ''; $parcalar = [];
if ($acik) { for ($i = 0; $i < $z->numFiles; $i++) { $ad = (string)$z->getNameIndex($i); $adlar[] = $ad; $parcalar[$ad] = (string)$z->getFromIndex($i); $icerik .= $parcalar[$ad]; } $z->close(); }
@unlink($zip);
sort($adlar);
$paketJson = json_decode($parcalar['SeboKopru/paket.json'] ?? '', true);
ok('yönetici: SEBO Köprü paketi zip (20 dosya: SeboKopru.vbs + program/… + v683 program/wa_dinleyici/…, paket.json site adresi + sürüm, SIR YOK)', $acik && count($adlar) === 20
    && in_array('SeboKopru/SeboKopru.vbs', $adlar, true) && in_array('SeboKopru/program/kopru_arayuz.ps1', $adlar, true) && in_array('SeboKopru/program/lib/sebo_firebird.php', $adlar, true)
    && in_array('SeboKopru/program/lib/sebo_firebird_yazici.php', $adlar, true) && in_array('SeboKopru/program/lib/sebo_gonderim_ortak.php', $adlar, true)
    && is_array($paketJson) && ($paketJson['site_url'] ?? '') === 'https://ornek.test/sebo_kopru.php' && ($paketJson['surum'] ?? '') === sebo_ajan_paket_surum()
    && !str_contains($icerik, (string)$yeni), implode(',', $adlar));
ok('paket: .vbs/.ps1/.txt CRLF; ps1 UTF-8 BOM korunur; ikon ve PHP dosyaları birebir', $acik
    && !preg_match("/(?<!\r)\n/", $parcalar['SeboKopru/SeboKopru.vbs'] ?? "\n") && !preg_match("/(?<!\r)\n/", $parcalar['SeboKopru/program/kopru_arayuz.ps1'] ?? "\n")
    && str_starts_with($parcalar['SeboKopru/program/kopru_arayuz.ps1'] ?? '', "\xEF\xBB\xBF")
    && ($parcalar['SeboKopru/program/sebo_kopru.ico'] ?? '') === file_get_contents($ROOT . '/tools/sebo_kopru/sebo_kopru.ico')
    && ($parcalar['SeboKopru/program/ajan.php'] ?? '') === file_get_contents($ROOT . '/tools/sebo_kopru/ajan.php'));
ok('paket sürümü = kopru_lib SEBO_AJAN_SURUM', preg_match('/^\d+\.\d+\.\d+$/', sebo_ajan_paket_surum()) === 1 && str_contains((string)file_get_contents($ROOT . '/tools/sebo_kopru/kopru_lib.php'), "const SEBO_AJAN_SURUM = '" . sebo_ajan_paket_surum() . "'"));
ok('read + edit rolü paketi indiremez (Köprü sekmesi yok)', (function () use ($rw): bool {
    $r = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => false, 'perms' => $rw, 'get' => ['sekme' => 'kopru', 'paket' => '1']]);
    return !str_starts_with((string)$r['govde'], 'PK');
})());
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'records.delete', 'reports.read', 'reports.export', 'users.admin', 'siparis.read', 'muhasebe.palet_fisleri.read', 'muhasebe.palet_fisleri.edit', 'muhasebe.cari.read']);
ok('varsayılan KAPALI: eski izinlerden türetilmez', !array_filter($genis, fn($p) => str_contains($p, 'sebo')));
ok('varsayılan KAPALI: kurulum tohumunda yok', !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), "'muhasebe.sebo_esleme"));
ok('Roller kataloğu: read + edit etiketli', isset(muhasebe_rol_katalog()['muhasebe.sebo_esleme.read']) && isset(muhasebe_rol_katalog()['muhasebe.sebo_esleme.edit']));

echo "\n=== 8. Faz 2: palet fişi aynası (sahte SEBO palet kaynağı) ===\n";
final class SahtePalet implements SeboKartKaynagi, SeboPaletKaynagi
{
    public array $bas = [];
    public array $det = [];
    public array $gunce = [];
    public int $tamOkuma = 0;
    public function __construct(private readonly SahteSebo $k) {}
    public function kartHam(string $tur): array { return $this->k->kartHam($tur); }
    public function kullanimHam(): array { return $this->k->kullanimHam(); }
    public function gunceSonRef(): int { return $this->gunce ? max(array_column($this->gunce, 'REF')) : 0; }
    public function paletGunce(int $sonra, int $limit): array
    {
        $o = array_values(array_filter($this->gunce, static fn(array $g): bool => $g['REF'] > $sonra));
        usort($o, static fn(array $a, array $b): int => $a['REF'] <=> $b['REF']);
        return array_slice($o, 0, $limit);
    }
    public function paletBasliklarAralik(int $sonra, int $limit): array
    {
        if ($sonra === 0) $this->tamOkuma++;
        ksort($this->bas);
        return array_slice(array_values(array_filter($this->bas, static fn(array $b): bool => $b['REF'] > $sonra)), 0, $limit);
    }
    public function paletBasliklarRef(array $refler): array
    {
        $o = [];
        foreach ($refler as $r) if (isset($this->bas[$r])) $o[] = $this->bas[$r];
        return $o;
    }
    public function paletDetaylar(array $b): array
    {
        return array_values(array_filter($this->det, static fn(array $d): bool => in_array((int)$d['BAG'], $b, true)));
    }
}
$bugun = date('Y-m-d');
$pk = new SahtePalet($sahte);
$baslik = static fn(int $ref, int $belge, string $act = 'Degişti  ') => ['REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $belge, 'PARTI_NO' => 'OGL-ÖRNEK-16LI  ', 'CARI_REF' => 21, 'PALET_REF' => 2,
    'PLT_DARA' => '15.0000', 'ACIKLAMA' => str_repeat(' ', 80), 'ACIKLAMA2' => 'Analiz Bekliyor   ', 'YUKLEME_REF' => null, 'SUBE_REF' => 1, 'TRN_SUBE_REF' => null,
    'USER_NAME' => 'SEBOKUL1  ', 'USER_ACT' => $act, 'USER_TIME' => $bugun . ' 21:12:36'];
$pk->bas = [12073 => $baslik(12073, 11726), 12074 => $baslik(12074, 11727), 12075 => $baslik(12075, 11728, 'İptal     ')];
$pk->det = [
    ['REF' => 12110, 'BAG' => 12073, 'CARI_REF' => 22, 'STOK_REF' => 5, 'AMBALAJ_REF' => 7, 'AMB_DARA' => '0.34', 'ADET' => 160, 'DARALI' => '643.0000', 'DARA' => '69.0000', 'SAFI' => '574.0000'],
    ['REF' => 12111, 'BAG' => 12074, 'CARI_REF' => 22, 'STOK_REF' => 5, 'AMBALAJ_REF' => 7, 'AMB_DARA' => '0.34', 'ADET' => 100, 'DARALI' => '450.5000', 'DARA' => '49.0000', 'SAFI' => '401.5000'],
];
$pk->gunce = [['REF' => 100, 'BELGE_REF' => 12075, 'USER_ACT' => 'İptal     ']];
$durum2 = sys_get_temp_dir() . '/sebo_ajan_palet_' . getmypid() . '.json';
@unlink($durum2);
register_shutdown_function(static fn() => @unlink($durum2));
$kesik = false;   // true iken içerikli 'palet' istekleri ağ hatası gibi düşer
$tasima2 = static function (string $govde, array $baslik) use ($db, &$sahteSaat, &$kesik): array {
    if ($kesik && str_contains($govde, '"islem":"palet"') && !str_contains($govde, '"satirlar":[]')) return ['kod' => 0, 'govde' => ''];
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, (int)$sahteSaat, '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
sebo_kopru_durum_ayarla($db, 'calis', false, 1);
$sahteSaat += 60;
$ajan2 = new KopruAjani((string)$yeni, $pk, $tasima2, new AjanDurum($durum2), static function () use (&$sahteSaat): float { return $sahteSaat; });
ok('kurulumda ilerleme noktası yok (null) → ajan TAM okur', sebo_palet_gunce_konum($db) === null);
$t = $ajan2->tur();
ok('ilk tur: tam okuma 3 başlık', ($t['ozet']['palet'] ?? '') === 'tam 3', json_encode($t['ozet']));
ok('ayna: 3 başlık + 2 detay; iptal bayrağı (SEBO "İptal")', (int)$tek('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 0') === 3 && (int)$tek('SELECT COUNT(*) FROM sebo_palet_detaylari') === 2
    && (int)$tek('SELECT iptal FROM sebo_palet_fisleri WHERE sebo_ref = 12075') === 1 && (int)$tek('SELECT iptal FROM sebo_palet_fisleri WHERE sebo_ref = 12073') === 0);
$a = $sql('SELECT h.sebo_ref, h.belge_no, h.parti_no, h.plt_dara, h.aciklama, h.aciklama2, h.user_name, d.sebo_ref AS dref, d.adet, d.darali, d.dara, d.safi, d.amb_dara FROM sebo_palet_fisleri h JOIN sebo_palet_detaylari d ON d.belge_ref = h.sebo_ref WHERE h.belge_no = 11726')->fetch(PDO::FETCH_ASSOC);
ok('11726 bire bir: REF 12073 · detay 12110 · 160 / 643 / 69 / 574', (int)$a['sebo_ref'] === 12073 && (int)$a['dref'] === 12110 && (float)$a['adet'] === 160.0 && (float)$a['darali'] === 643.0 && (float)$a['dara'] === 69.0 && (float)$a['safi'] === 574.0, json_encode($a));
ok('SEBO değeri olduğu gibi (yalnız kırpma): parti, açıklama, kullanıcı; ondalık kayıpsız', $a['parti_no'] === 'OGL-ÖRNEK-16LI' && $a['aciklama'] === '' && $a['aciklama2'] === 'Analiz Bekliyor' && $a['user_name'] === 'SEBOKUL1'
    && (float)$a['plt_dara'] === 15.0 && (float)$a['amb_dara'] === 0.34);
ok('ilerleme noktası = tam okuma ÖNCESİ GUNCE sonu (100); son uzlaştırma yazıldı', sebo_palet_gunce_konum($db) === 100 && $tek("SELECT son_uzlastirma FROM sebo_sync_state WHERE kapsam = 'palet'") !== null);
$sahteSaat += 60;
$t = $ajan2->tur();
ok('değişiklik yok: GUNCE\'de yeni kayıt yok → hiçbir şey gönderilmez, tam okuma yapılmaz', ($t['ozet']['palet'] ?? '') === 'degisiklik_yok' && $pk->tamOkuma === 1, json_encode($t['ozet']));
$pk->det[1]['SAFI'] = '391.5000'; $pk->det[1]['DARA'] = '59.0000';
$pk->bas[12076] = $baslik(12076, 11729, 'Eklendi   ');
$pk->det[] = ['REF' => 12113, 'BAG' => 12076, 'CARI_REF' => 22, 'STOK_REF' => 6, 'AMBALAJ_REF' => 7, 'AMB_DARA' => '0.34', 'ADET' => 50, 'DARALI' => '220.0000', 'DARA' => '17.0000', 'SAFI' => '203.0000'];
unset($pk->bas[12073]);
$pk->det = array_values(array_filter($pk->det, static fn(array $d): bool => $d['BAG'] !== 12073));
array_push($pk->gunce, ['REF' => 101, 'BELGE_REF' => 12074, 'USER_ACT' => 'Degişti'], ['REF' => 102, 'BELGE_REF' => 12076, 'USER_ACT' => 'Eklendi'], ['REF' => 103, 'BELGE_REF' => 12073, 'USER_ACT' => 'Silindi']);
$sahteSaat += 60;
$t = $ajan2->tur();
ok('artımlı: yalnız GUNCE\'deki 3 belge yeniden okunur (tam okuma YOK)', ($t['ozet']['palet'] ?? '') === 'artimli 3' && $pk->tamOkuma === 1, json_encode($t['ozet']));
ok('artımlı: değişen detay güncellendi, yeni fiş eklendi', (float)$tek('SELECT safi FROM sebo_palet_detaylari WHERE sebo_ref = 12111') === 391.5 && (int)$tek('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE sebo_ref = 12076 AND silindi = 0') === 1);
ok('artımlı: SEBO\'da silinen fiş SİLİNMEZ, silindi=1 (geçmiş görünür)', (int)$tek('SELECT silindi FROM sebo_palet_fisleri WHERE sebo_ref = 12073') === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_palet_detaylari WHERE belge_ref = 12073') === 1);
ok('ilerleme noktası 103', sebo_palet_gunce_konum($db) === 103);
foreach ($pk->det as &$__d) if ($__d['REF'] === 12111) $__d['SAFI'] = '381.5000';
unset($__d);
$pk->gunce[] = ['REF' => 104, 'BELGE_REF' => 12074, 'USER_ACT' => 'Degişti'];
$kesik = true;
$sahteSaat += 60;
$hata = null; try { $ajan2->tur(); } catch (AjanSiteHatasi $e) { $hata = $e; }
ok('yarıda kesilen tur: hata yükselir, ilerleme noktası İLERLEMEZ (103), ayna eski değerde', $hata !== null && sebo_palet_gunce_konum($db) === 103 && (float)$tek('SELECT safi FROM sebo_palet_detaylari WHERE sebo_ref = 12111') === 391.5);
$kesik = false;
$sahteSaat += 60;
$t = $ajan2->tur();
ok('sonraki tur aynı partiyi yeniden okur: güncellendi, nokta 104', ($t['ozet']['palet'] ?? '') === 'artimli 1' && (float)$tek('SELECT safi FROM sebo_palet_detaylari WHERE sebo_ref = 12111') === 381.5 && sebo_palet_gunce_konum($db) === 104, json_encode($t['ozet']) . ' ' . $tek('SELECT safi FROM sebo_palet_detaylari WHERE sebo_ref = 12111') . ' ' . sebo_palet_gunce_konum($db));
$once = (int)$tek('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 1');
$r = $istek(['islem' => 'palet_tam_bitti', 'tam_kimlik' => 'Tsahte00001', 'gunce_ref' => 104, 'okunan' => 3], (string)$yeni);
ok('tam_bitti güvenliği: okunan sayı tutmazsa 422, HİÇBİR fiş silindi işaretlenmez', $r['kod'] === 422 && (int)$tek('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE silindi = 1') === $once);
$bozuk = static fn(array $deg): int => $istek(['islem' => 'palet', 'satirlar' => [array_merge(['ref' => 50000, 'tarih' => '2026-12-01', 'detay' => []], $deg)]], (string)$yeni)['kod'];
ok('doğrulama: bozuk tarih / sayı olmayan adet / negatif ref / UTF-8 dışı metin → 422', $bozuk(['tarih' => '01.12.2026']) === 422 && $bozuk(['detay' => [['ref' => 1, 'adet' => 'çok']]]) === 422
    && $bozuk(['ref' => -5]) === 422 && $bozuk(['parti_no' => "\xC3"]) !== 200 && (int)$tek('SELECT COUNT(*) FROM sebo_palet_fisleri WHERE sebo_ref = 50000') === 0);
$pk->bas[12073] = $baslik(12073, 11726);
$pk->det[] = ['REF' => 12110, 'BAG' => 12073, 'CARI_REF' => 22, 'STOK_REF' => 5, 'AMBALAJ_REF' => 7, 'AMB_DARA' => '0.34', 'ADET' => 160, 'DARALI' => '643.0000', 'DARA' => '69.0000', 'SAFI' => '574.0000'];
unset($pk->bas[12075]);   // GUNCE'ye yazılmayan silme: yalnız günlük tam okuma (uzlaştırma) yakalar
$sahteSaat += SEBO_AJAN_TAM_ARALIK_SN + 1;
$t = $ajan2->tur();
ok('günlük tam okuma (uzlaştırma): geri gelen fiş silindi=0, günlüğe düşmeyen silme yakalanır', ($t['ozet']['palet'] ?? '') === 'tam 3' && (int)$tek('SELECT silindi FROM sebo_palet_fisleri WHERE sebo_ref = 12073') === 0
    && (int)$tek('SELECT silindi FROM sebo_palet_fisleri WHERE sebo_ref = 12075') === 1, json_encode($t['ozet']));
ok('ajan durumu: palet konumu siteye nabızla bildirildi (beyaz liste)', (function () use ($ajan2, $tek, &$sahteSaat): bool { $sahteSaat += 60; $ajan2->tur(); return str_contains((string)$tek('SELECT ajan_durum FROM sebo_kopru WHERE id = 1'), '"palet_gunce":104'); })());

$l = sebo_palet_liste($db, sebo_palet_suzgec(['belge' => '11726']));
ok('liste: belge no süzgeci tarih süzgecini geçersiz kılar; detay satırı başına bir satır', $l['adet_baslik'] === 1 && count($l['satirlar']) === 1 && (int)$l['satirlar'][0]['d_ref'] === 12110);
$l = sebo_palet_liste($db, sebo_palet_suzgec([]));
ok('liste: varsayılan son 7 gün; toplamlar iptal + silinen HARİÇ (643+450.5+220)', $l['adet_baslik'] === 3 && abs($l['toplam']['darali'] - 1313.5) < 0.001 && (int)$l['toplam']['satir'] === 3, json_encode($l['toplam']));
$l = sebo_palet_liste($db, sebo_palet_suzgec(['silinen' => '1']));
ok('liste: "SEBO\'da silinenler" kutusu silinen fişi de gösterir', $l['adet_baslik'] === 4);
$c = sebo_palet_kart_cozum($db, sebo_palet_liste($db, sebo_palet_suzgec(['belge' => '11726']))['satirlar']);
ok('kart çözümü: SEBO adı + bizim eşleşen kart; eşlenmeyen null', $c['cari']['21']['eslesen'] === 'ÖRNEK MÜŞTERİ A.Ş.' && $c['cari']['22']['eslesen'] === 'ÜRETİCİ BİR' && $c['palet']['2']['eslesen'] === null
    && $c['ambalaj']['7']['eslesen'] === 'PLASTİK KASA 30X50' && $c['kullanici']['SEBOKUL1']['ad'] === 'SEBOKUL1', json_encode($c, JSON_UNESCAPED_UNICODE));
ok('KG ekranda tam sayı, ayraçsız', sebo_palet_kg('450.5') === '451' && sebo_palet_kg('1313.5000') === '1314' && sebo_palet_kg(null) === '');

$psayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'sebo_palet_fisleri.php']);
$r = $psayfa(['admin' => true, 'get' => ['belge' => '11726']]);
ok('yönetici: sayfa açılır; 11726 satırı (574, 643), SEBO adı + eşleşen kart, eşlenmemiş rozeti', $r['hata'] === null && str_contains($r['govde'], '<b>574</b>') && str_contains($r['govde'], '643')
    && str_contains($r['govde'], '↳ ÖRNEK MÜŞTERİ A.Ş.') && str_contains($r['govde'], 'eşlenmemiş') && str_contains($r['govde'], 'SEBO Eşleme →'), (string)$r['hata']);
ok('sayfada yazma yok: form POST / düzenle / sil düğmesi yok', !preg_match('/method="post"/i', $r['govde']) && !str_contains($r['govde'], 'Sil<'));
$ilgisiz2 = array_merge($ilgisiz, ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit', 'muhasebe.palet_fisleri.create', 'muhasebe.arac_yukleme_fisleri.read']);
ok('ilgisiz izinli rol (SEBO Eşleme, Palet Fişleri, users.admin …): sayfa KAPALI', $yasak($psayfa(['admin' => false, 'perms' => $ilgisiz2])));
$r = $psayfa(['admin' => false, 'perms' => ['muhasebe.sebo_palet_fisleri.read'], 'get' => ['belge' => '11726']]);
ok('yalnız muhasebe.sebo_palet_fisleri.read: sayfa açılır; SEBO Eşleme bağlantısı YOK', $r['hata'] === null && str_contains($r['govde'], '<b>574</b>') && !str_contains($r['govde'], 'SEBO Eşleme →'), (string)$r['hata']);
ok('varsayılan KAPALI: eski izinlerden türetilmez, tohumda yok; katalogda yalnız Gör', !array_filter($genis, fn($p) => str_contains($p, 'sebo_palet')) && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), "'muhasebe.sebo_palet")
    && isset(muhasebe_rol_katalog()['muhasebe.sebo_palet_fisleri.read']) && !isset(muhasebe_rol_katalog()['muhasebe.sebo_palet_fisleri.edit']));
ok('menü: SEBO grubunda SEBO Palet Fişleri', isset(nav_muhasebe_gruplari()['sebo'][2]['sebo_palet_fisleri.php']));

echo "\n=== 9. Araç yükleme aynası (sahte SEBO yükleme kaynağı) ===\n";
final class SahteYukleme implements SeboKartKaynagi, SeboPaletKaynagi, SeboYuklemeKaynagi
{
    public array $bas = [];
    public array $det = [];
    public array $gunce = [];
    public int $tamOkuma = 0;
    public function __construct(private readonly SahtePalet $p) {}
    public function kartHam(string $tur): array { return $this->p->kartHam($tur); }
    public function kullanimHam(): array { return $this->p->kullanimHam(); }
    public function gunceSonRef(): int { return max($this->p->gunceSonRef(), $this->gunce ? max(array_column($this->gunce, 'REF')) : 0); }
    public function paletGunce(int $s, int $l): array { return $this->p->paletGunce($s, $l); }
    public function paletBasliklarAralik(int $s, int $l): array { return $this->p->paletBasliklarAralik($s, $l); }
    public function paletBasliklarRef(array $r): array { return $this->p->paletBasliklarRef($r); }
    public function paletDetaylar(array $b): array { return $this->p->paletDetaylar($b); }
    public function yuklemeGunce(int $sonra, int $limit): array
    {
        $o = array_values(array_filter($this->gunce, static fn(array $g): bool => $g['REF'] > $sonra));
        usort($o, static fn(array $a, array $b): int => $a['REF'] <=> $b['REF']);
        return array_slice($o, 0, $limit);
    }
    public function yuklemeBasliklarAralik(int $sonra, int $limit): array
    {
        if ($sonra === 0) $this->tamOkuma++;
        ksort($this->bas);
        return array_slice(array_values(array_filter($this->bas, static fn(array $b): bool => $b['REF'] > $sonra)), 0, $limit);
    }
    public function yuklemeBasliklarRef(array $refler): array
    {
        $o = [];
        foreach ($refler as $r) if (isset($this->bas[$r])) $o[] = $this->bas[$r];
        return $o;
    }
    public function yuklemeDetaylar(array $b): array
    {
        return array_values(array_filter($this->det, static fn(array $d): bool => in_array((int)$d['BAG'], $b, true)));
    }
}
$yk = new SahteYukleme($pk);
$ybas = static fn(int $ref, int $belge, array $top, string $act = 'Eklendi   ') => ['REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $belge, 'PARTI_NO' => '02-02          ', 'CARI_REF' => 21,
    'PALET' => $top[0], 'ADET' => $top[1], 'DARALI' => $top[2], 'DARA' => $top[3], 'SAFI' => $top[4], 'NAKLIYATCI_REF' => 0, 'PLAKA' => '34ABC123            ', 'DORSE' => '34DRS99             ',
    'SOFOR' => 'ÖRNEK ŞOFÖR         ', 'ACIKLAMA' => 'GÜRCİSTAN - KARAYOLU' . str_repeat(' ', 40), 'ACIKLAMA2' => '', 'DEPO_REF' => 1, 'DOV_REF' => null, 'DOV_KURU' => '0.0000',
    'FTR_REF' => null, 'SUBE_REF' => 1, 'BEK_REF' => null, 'USER_NAME' => 'SEBOKUL1  ', 'USER_ACT' => $act, 'USER_TIME' => $bugun . ' 11:11:36'];
$ydet = static fn(int $ref, int $bag, int $no, int $pf, array $v) => ['REF' => $ref, 'BAG' => $bag, 'SATIR_NO' => $no, 'STOK_REF' => 5, 'AMBALAJ_REF' => 7, 'PALET_REF' => 2,
    'PALETFISI_REF' => $pf, 'ADET' => $v[0], 'DARALI' => $v[1], 'DARA' => $v[2], 'PLT_DARA' => '13.0000', 'AMB_DARA' => '0.5000', 'SAFI' => $v[1] - $v[2], 'ACIKLAMA' => null];
// Yükleme 900 (belge 511): 2 satır, biri palet fişi 12074'e bağlı (palet fişi de 900'e işaretli), biri bağsız.
$pk->bas[12074]['YUKLEME_REF'] = 900;
$yk->bas = [900 => $ybas(900, 511, [2, 140, 1003, 92, 911]), 901 => $ybas(901, 512, [0, 0, 0, 0, 0], 'İptal     ')];
$yk->det = [$ydet(8075, 900, 1, 12074, [100, 450, 49]), $ydet(8076, 900, 2, 0, [40, 553, 43])];
$yk->gunce = [['REF' => 200, 'BELGE_REF' => 901, 'USER_ACT' => 'İptal     ']];
$durum3 = sys_get_temp_dir() . '/sebo_ajan_yukleme_' . getmypid() . '.json';
@unlink($durum3);
register_shutdown_function(static fn() => @unlink($durum3));
$ykesik = false;
$tasima3 = static function (string $govde, array $baslik) use ($db, &$sahteSaat, &$ykesik): array {
    if ($ykesik && str_contains($govde, '"islem":"yukleme"') && !str_contains($govde, '"satirlar":[]')) return ['kod' => 0, 'govde' => ''];
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, (int)$sahteSaat, '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$sahteSaat += 60;
$ajan3 = new KopruAjani((string)$yeni, $yk, $tasima3, new AjanDurum($durum3), static function () use (&$sahteSaat): float { return $sahteSaat; });
ok('kurulumda yükleme ilerleme noktası yok (null); nabız yukleme_hazir döner', sebo_yukleme_gunce_konum($db) === null && sebo_kopru_nabiz($db, [], '10.0.0.5')['yukleme_hazir'] === true);
$t = $ajan3->tur();
ok('ilk tur: yükleme tam okuma 2 başlık (palet aynası da çalışır)', ($t['ozet']['yukleme'] ?? '') === 'tam 2' && str_starts_with((string)($t['ozet']['palet'] ?? ''), 'tam'), json_encode($t['ozet']));
ok('ayna: 2 yükleme + 2 satır; iptal bayrağı', (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE silindi = 0') === 2 && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_detaylari') === 2
    && (int)$tek('SELECT iptal FROM sebo_yukleme_fisleri WHERE sebo_ref = 901') === 1 && (int)$tek('SELECT iptal FROM sebo_yukleme_fisleri WHERE sebo_ref = 900') === 0);
$a = $sql('SELECT * FROM sebo_yukleme_fisleri WHERE sebo_ref = 900')->fetch(PDO::FETCH_ASSOC);
ok('başlık SEBO değeri olduğu gibi (yalnız kırpma): parti, plaka, şoför, açıklama, toplamlar', $a['parti_no'] === '02-02' && $a['plaka'] === '34ABC123' && $a['dorse'] === '34DRS99' && $a['sofor'] === 'ÖRNEK ŞOFÖR'
    && $a['aciklama'] === 'GÜRCİSTAN - KARAYOLU' && (float)$a['safi'] === 911.0 && (float)$a['palet'] === 2.0 && (int)$a['nakliyatci_ref'] === 0 && $a['user_name'] === 'SEBOKUL1', json_encode($a, JSON_UNESCAPED_UNICODE));
ok('ayna tablosunda şoför TC / telefon / not kolonu YOK', !array_intersect(['sofor_tc', 'sofor_tel', 'sofor_not', 'notlar'], array_keys($a)));
$d = $sql('SELECT * FROM sebo_yukleme_detaylari WHERE sebo_ref = 8075')->fetch(PDO::FETCH_ASSOC);
ok('satır: palet fişi bağı, satır no, birim daralar kayıpsız', (int)$d['paletfisi_ref'] === 12074 && (int)$d['satir_no'] === 1 && (float)$d['plt_dara'] === 13.0 && (float)$d['amb_dara'] === 0.5 && (float)$d['safi'] === 401.0);
ok('ilerleme noktası = tam okuma ÖNCESİ GUNCE sonu (palet + yükleme günlüğünün en büyüğü 200)', sebo_yukleme_gunce_konum($db) === 200 && $tek("SELECT son_uzlastirma FROM sebo_sync_state WHERE kapsam = 'yukleme'") !== null);
$y = sebo_yukleme_detay($db, 900);
ok('ayrıntı: tutarlılık denetimi hepsi ✓ (palet = satır, toplamlar, palet fişi aynada ve bu yüklemeye işaretli)', $y !== null && count($y['denetim']) === 7 && !array_filter($y['denetim'], fn($x) => !$x['ok']), json_encode($y['denetim'] ?? null, JSON_UNESCAPED_UNICODE));
$dnB = ['iptal' => 0, 'sebo_ref' => 77, 'palet' => 3, 'adet' => 0, 'darali' => 0, 'dara' => 0, 'safi' => 0];
$dnS = static fn(?int $y): array => ['paletfisi_ref' => 1, 'pf_belge_no' => 9, 'pf_yukleme_ref' => $y, 'adet' => 0, 'darali' => 0, 'dara' => 0, 'safi' => 0];
$dnSon = static fn(array $s) => end($s);
$d1 = $dnSon(sebo_yukleme_denetim($dnB, [$dnS(77), $dnS(0), $dnS(null)], true));
$d2 = $dnSon(sebo_yukleme_denetim($dnB, [$dnS(77), $dnS(0), $dnS(78)], true));
ok('denetim: palet aynasına henüz yansımamış işaret (0) hata DEĞİL, "bekliyor" notu; başka yüklemeye işaret hata', $d1['ok'] === true && str_contains($d1['deger'], '2 fişin işareti')
    && $d2['ok'] === false && str_contains($d2['deger'], '1 fiş başka yüklemeye'), json_encode([$d1, $d2], JSON_UNESCAPED_UNICODE));
ok('ayrıntı: bağlı satırda aynadaki palet fişi belge no (11727), bağsız satırda null', (int)$y['satirlar'][0]['pf_belge_no'] === 11727 && $y['satirlar'][1]['pf_belge_no'] === null);
ok('ayrıntı: iptal yüklemede denetim yok (SEBO satırları siler)', sebo_yukleme_detay($db, 901)['denetim'] === [] && sebo_yukleme_detay($db, 77777) === null);
$sahteSaat += 60;
$t = $ajan3->tur();
ok('değişiklik yok: yeni AY kaydı yok → gönderilmez, tam okuma yapılmaz', ($t['ozet']['yukleme'] ?? '') === 'degisiklik_yok' && $yk->tamOkuma === 1, json_encode($t['ozet']));
// SEBO'da: 900'ün satırı değişir (toplam da), 902 eklenir, 901 silinir.
$yk->det[1] = $ydet(8076, 900, 2, 0, [40, 560, 43]);
$yk->bas[900] = $ybas(900, 511, [2, 140, 1010, 92, 918], 'Degişti   ');
$yk->bas[902] = $ybas(902, 513, [1, 50, 220, 17, 203]);
$yk->det[] = $ydet(8077, 902, 1, 0, [50, 220, 17]);
unset($yk->bas[901]);
array_push($yk->gunce, ['REF' => 201, 'BELGE_REF' => 900, 'USER_ACT' => 'Degişti'], ['REF' => 202, 'BELGE_REF' => 902, 'USER_ACT' => 'Eklendi'], ['REF' => 203, 'BELGE_REF' => 901, 'USER_ACT' => 'Silindi']);
$sahteSaat += 60;
$t = $ajan3->tur();
ok('artımlı: yalnız GUNCE\'deki 3 belge yeniden okunur (tam okuma YOK)', ($t['ozet']['yukleme'] ?? '') === 'artimli 3' && $yk->tamOkuma === 1, json_encode($t['ozet']));
ok('artımlı: değişen satır + başlık güncellendi, yeni yükleme eklendi', (float)$tek('SELECT darali FROM sebo_yukleme_detaylari WHERE sebo_ref = 8076') === 560.0
    && (float)$tek('SELECT safi FROM sebo_yukleme_fisleri WHERE sebo_ref = 900') === 918.0 && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE sebo_ref = 902 AND silindi = 0') === 1);
ok('artımlı: SEBO\'da silinen yükleme SİLİNMEZ, silindi=1; nokta 203', (int)$tek('SELECT silindi FROM sebo_yukleme_fisleri WHERE sebo_ref = 901') === 1 && sebo_yukleme_gunce_konum($db) === 203);
$yk->bas[902] = $ybas(902, 513, [1, 50, 221, 17, 204], 'Degişti   ');
$yk->gunce[] = ['REF' => 204, 'BELGE_REF' => 902, 'USER_ACT' => 'Degişti'];
$ykesik = true;
$sahteSaat += 60;
$hata = null; try { $ajan3->tur(); } catch (AjanSiteHatasi $e) { $hata = $e; }
ok('yarıda kesilen tur: hata yükselir, nokta İLERLEMEZ (203), ayna eski değerde', $hata !== null && sebo_yukleme_gunce_konum($db) === 203 && (float)$tek('SELECT safi FROM sebo_yukleme_fisleri WHERE sebo_ref = 902') === 203.0);
$ykesik = false;
$sahteSaat += 60;
$t = $ajan3->tur();
ok('sonraki tur aynı partiyi yeniden okur: nokta 204', ($t['ozet']['yukleme'] ?? '') === 'artimli 1' && (float)$tek('SELECT safi FROM sebo_yukleme_fisleri WHERE sebo_ref = 902') === 204.0 && sebo_yukleme_gunce_konum($db) === 204, json_encode($t['ozet']));
$y = sebo_yukleme_detay($db, 902);
ok('tutarlılık denetimi farkı yakalar (başlık safi 204, satır 203)', (bool)array_filter($y['denetim'], fn($x) => !$x['ok'] && str_starts_with($x['ad'], 'Safi')));
$once = (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE silindi = 1');
$r = $istek(['islem' => 'yukleme_tam_bitti', 'tam_kimlik' => 'Tsahte00002', 'gunce_ref' => 204, 'okunan' => 2], (string)$yeni);
ok('tam_bitti güvenliği: okunan sayı tutmazsa 422, hiçbir yükleme silindi işaretlenmez', $r['kod'] === 422 && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE silindi = 1') === $once);
$ybozuk = static fn(array $deg): int => $istek(['islem' => 'yukleme', 'satirlar' => [array_merge(['ref' => 60000, 'tarih' => '2026-12-01', 'detay' => []], $deg)]], (string)$yeni)['kod'];
ok('doğrulama: bozuk tarih / sayı olmayan safi / negatif satır ref / UTF-8 dışı plaka → 422', $ybozuk(['tarih' => '01.12.2026']) === 422 && $ybozuk(['safi' => 'çok']) === 422
    && $ybozuk(['detay' => [['ref' => -1]]]) === 422 && $ybozuk(['plaka' => "\xC3"]) !== 200 && (int)$tek('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE sebo_ref = 60000') === 0);
ok('ajan durumu: yükleme konumu nabızla bildirildi (beyaz liste)', (function () use ($ajan3, $tek, &$sahteSaat): bool { $sahteSaat += 60; $ajan3->tur(); return str_contains((string)$tek('SELECT ajan_durum FROM sebo_kopru WHERE id = 1'), '"yukleme_gunce":204'); })());

$l = sebo_yukleme_liste($db, sebo_yukleme_suzgec(['belge' => '511']));
ok('liste: belge no süzgeci; satır + palet fişi bağlı satır sayısı', $l['adet_baslik'] === 1 && (int)$l['satirlar'][0]['satir_say'] === 2 && (int)$l['satirlar'][0]['bagli_say'] === 1);
$l = sebo_yukleme_liste($db, sebo_yukleme_suzgec([]));
ok('liste: varsayılan son 30 gün; toplamlar iptal + silinen HARİÇ (918 + 204)', $l['adet_baslik'] === 2 && abs($l['toplam']['safi'] - 1122) < 0.001 && $l['toplam']['yukleme'] === 2, json_encode($l['toplam']));
ok('liste: plaka süzgeci (dorse dahil) ve "silinenler" kutusu', sebo_yukleme_liste($db, sebo_yukleme_suzgec(['plaka' => 'DRS99']))['adet_baslik'] === 2
    && sebo_yukleme_liste($db, sebo_yukleme_suzgec(['plaka' => 'YOK1']))['adet_baslik'] === 0 && sebo_yukleme_liste($db, sebo_yukleme_suzgec(['silinen' => '1']))['adet_baslik'] === 3);
ok('liste: cari süzgeci SEBO adıyla (müşteri)', sebo_yukleme_liste($db, sebo_yukleme_suzgec(['cari' => 'ÖRNEK MÜŞTERİ']))['adet_baslik'] === 2);

$ysayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'sebo_yukleme_fisleri.php']);
$r = $ysayfa(['admin' => true]);
ok('yönetici: liste açılır; belge 511 bağlantısı, müşteri + eşleşen kart, bağ 1 / 2', $r['hata'] === null && str_contains($r['govde'], 'sebo_yukleme_fisleri.php?ref=900') && str_contains($r['govde'], '↳ ÖRNEK MÜŞTERİ A.Ş.')
    && str_contains($r['govde'], '1 / 2') && str_contains($r['govde'], 'SEBO Eşleme →'), (string)$r['hata']);
$r = $ysayfa(['admin' => true, 'get' => ['ref' => '900']]);
ok('yönetici: ayrıntı — satırlar, palet fişi 11727 bağlantısı, bağsız satır, tutarlılık ✓', $r['hata'] === null && str_contains($r['govde'], 'sebo_palet_fisleri.php?belge=11727') && str_contains($r['govde'], 'bağsız')
    && str_contains($r['govde'], '✓ Safi = satır toplamı') && !str_contains($r['govde'], '✗'), (string)$r['hata']);
ok('sayfada yazma yok: form POST / düzenle / sil yok', !preg_match('/method="post"/i', $r['govde']) && !str_contains($r['govde'], 'Sil<'));
$ilgisiz3 = array_merge($ilgisiz2, ['muhasebe.sebo_palet_fisleri.read', 'muhasebe.sebo_gonderim.read', 'muhasebe.sebo_izleme.read', 'records.read']);
ok('ilgisiz izinli rol (SEBO Palet Fişleri, Araç Yükleme Fişleri, users.admin …): sayfa KAPALI', $yasak($ysayfa(['admin' => false, 'perms' => $ilgisiz3])));
$r = $ysayfa(['admin' => false, 'perms' => ['muhasebe.sebo_yukleme_fisleri.read'], 'get' => ['ref' => '900']]);
ok('yalnız muhasebe.sebo_yukleme_fisleri.read: ayrıntı açılır; palet fişi bağlantı DEĞİL düz metin, SEBO Eşleme yok', $r['hata'] === null && str_contains($r['govde'], '11727')
    && !str_contains($r['govde'], 'sebo_palet_fisleri.php?belge=') && !str_contains($ysayfa(['admin' => false, 'perms' => ['muhasebe.sebo_yukleme_fisleri.read']])['govde'], 'SEBO Eşleme →'), (string)$r['hata']);
$genis2 = role_matrix_expand_permissions(['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.arac_yukleme_fisleri.read', 'muhasebe.sebo_palet_fisleri.read']);
ok('varsayılan KAPALI: eski izinlerden türetilmez, tohumda yok; katalogda yalnız Gör', !array_filter($genis2, fn($p) => str_contains($p, 'sebo_yukleme')) && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), "'muhasebe.sebo_yukleme")
    && isset(muhasebe_rol_katalog()['muhasebe.sebo_yukleme_fisleri.read']) && !isset(muhasebe_rol_katalog()['muhasebe.sebo_yukleme_fisleri.edit']));
ok('menü: SEBO grubunda SEBO Araç Yüklemeleri', isset(nav_muhasebe_gruplari()['sebo'][2]['sebo_yukleme_fisleri.php']));
$okuKod2 = (string)file_get_contents($ROOT . '/config/sebo_firebird.php');
ok('okuyucu (1.12.0): şoför TC hiç seçilmez; şoför telefonu / notu / NOTLAR ana sorguda değil (ayrı, hata-toleranslı sorgu)', !preg_match('/SOFOR_TC|SOFOR_TEL|SOFOR_NOT|NOTLAR/', SEBO_YUKLEME_BASLIK_KOLON . SEBO_YUKLEME_DETAY_KOLON)
    && str_contains($okuKod2, "BELGE_TIPI = 'AY'") && str_contains($okuKod2, "['SOFOR_TEL, SOFOR_NOT, NOTLAR', 'SOFOR_TEL, SOFOR_NOT']") && str_contains($okuKod2, 'catch (Throwable $e)'));
foreach (['SOFOR_TEL, SOFOR_NOT, NOTLAR', 'SOFOR_TEL, SOFOR_NOT'] as $__k) {
    try { SeboSqlBekcisi::dogrula("SELECT REF, $__k FROM IHRACATYUKLEME WHERE REF IN (?, ?)"); $__ok = true; } catch (SeboHata) { $__ok = false; }
    ok("bekçi: ek alan sorgusunu kabul eder ($__k)", $__ok);
}
$__rtf = "{\\rtf1\\ansi\\ansicpg1254\\deff0{\\fonttbl{\\f0\\fnil\\fcharset162 Tahoma;}}{\\colortbl ;\\red0\\green0\\blue0;}\r\n{\\*\\generator Msftedit 5.41;}\\viewkind4\\uc1\\pard\\lang1055\\f0\\fs16 G\\'fcmr\\'fckte bekle\\par \\'d6NEML\\'dd: so\\u287?uk tut\\par\r\n}";
ok('not: RTF düz metne iner (font/renk tablosu, \\\'xx, \\u, \\par)', sebo_not_metni($__rtf, 'WIN1254') === "Gümrükte bekle\nÖNEMLİ: soğuk tut", var_export(sebo_not_metni($__rtf, 'WIN1254'), true));
ok('not: WIN1254 bayt metni çevrilir, çevrilemeyen bayt düşer, istisna yok', sebo_not_metni("D\xFC\xFEk \x81 bayt", 'WIN1254') !== null && str_starts_with((string)sebo_not_metni("D\xFC\xFEk \x81 bayt", 'WIN1254'), 'Düşk')
    && sebo_not_metni("\xFF\xFE\x00bozuk", '') !== 'x');
ok('not: CRLF → LF, boş / null → null, 2000 karakterde kesilir', sebo_not_metni("A\r\nB", '') === "A\nB" && sebo_not_metni('', '') === null && sebo_not_metni(null, '') === null && sebo_not_metni('   ', '') === null
    && mb_strlen((string)sebo_not_metni(str_repeat('ş', 2500), '')) === 2000);
$__ay = ajan_yukleme_satirlari([['REF' => 7, 'SOFOR_TEL' => ' 0555 111 22 33 ', 'SOFOR_NOT' => "Not\xFF", 'NOTLAR' => str_repeat('n', 2100)], ['REF' => 8]], []);
ok('ajan 1.12.0: yükleme satırına sofor_tel / sofor_not / notlar eklenir (kırpılır, bozuk bayt temizlenir); okunamayan alan GÖNDERİLMEZ', $__ay[0]['sofor_tel'] === '0555 111 22 33' && mb_check_encoding((string)$__ay[0]['sofor_not'], 'UTF-8')
    && str_starts_with((string)$__ay[0]['sofor_not'], 'Not') && mb_strlen((string)$__ay[0]['notlar']) === 2000 && !array_key_exists('sofor_tel', $__ay[1]) && !array_key_exists('notlar', $__ay[1]) && !array_key_exists('sofor_tc', $__ay[0]));
ok('not: telefon / şoför notu kendi sınırında kesilir', mb_strlen((string)sebo_not_metni(str_repeat('9', 60), '', 40)) === 40);
foreach (['yukleme', 'detay'] as $__t) {
    try { SeboSqlBekcisi::dogrula('SELECT ' . ($__t === 'yukleme' ? SEBO_YUKLEME_BASLIK_KOLON . ' FROM IHRACATYUKLEME' : SEBO_YUKLEME_DETAY_KOLON . ' FROM IHRACATYUKLEMEDETAY') . ' WHERE REF > ?'); $__ok = true; } catch (SeboHata) { $__ok = false; }
    ok("bekçi: $__t sorgusunu kabul eder (beyaz listeli tablo)", $__ok);
}

echo "\n=== 7. Statik değişmezler ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['sebo_kopru.php', 'sebo_esleme.php', 'sebo_esleme_kaydet.php', 'sebo_palet_fisleri.php', 'config/sebo_kopru_core.php', 'config/sebo_kopru_sema.php', 'config/sebo_palet_core.php',
          'sebo_gonderim.php', 'sebo_gonderim_kaydet.php', 'config/sebo_gonderim_core.php', 'config/sebo_gonderim_ortak.php',
          'sebo_izleme.php', 'sebo_izleme_kaydet.php', 'config/sebo_izleme_core.php', 'sebo_yukleme_fisleri.php', 'config/sebo_yukleme_core.php'] as $f) {
    ok("$f: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($f)));
}
$uc = $kod('sebo_kopru.php');
ok('sebo_kopru.php: yalnız POST, oturum/require_login yok, tek işleyici sebo_kopru_istek', str_contains($uc, "!== 'POST'") && !str_contains($uc, 'require_login') && !str_contains($uc, 'session_start') && str_contains($uc, 'sebo_kopru_istek('));
$ajanKod = $kod('tools/sebo_kopru/kopru_lib.php') . $kod('tools/sebo_kopru/ajan.php');
ok('ajan: Firebird\'e kendi yazma yolu yok (exec/beginTransaction/DML metni yalnız sebo_firebird_yazici.php\'de)', !preg_match('/->(exec|beginTransaction|commit)\s*\(/', $ajanKod) && !preg_match('/\b(INSERT\s+INTO|UPDATE\s+[A-Z_]+\s+SET|DELETE\s+FROM)\b/i', $ajanKod));
$okuKod = $kod('config/sebo_firebird.php');
ok('okuma adaptörü (sebo_firebird.php): yazma yolu yok', !preg_match('/->(exec|beginTransaction|commit)\s*\(/', $okuKod) && !preg_match('/\b(INSERT\s+INTO|UPDATE\s+[A-Z_]+\s+SET|DELETE\s+FROM)\b/i', $okuKod));
$yazKod = $kod('config/sebo_firebird_yazici.php');
ok('yazıcı: DDL / EXECUTE yok; DELETE yalnız beş satır tablosunda, REF + BELGE_REF ile, bir de İPTAL edilmiş palet (v755) ve kasa (v787) fişlerinin kaydı; UPDATE yalnız belge no sayacı (PARAMS) + düzeltme (araç yükleme başlığı + palet fişsiz satırı (v762), palet fişi satırı + başlığı, dört kart tablosu + cari kod sayacı) + stok giriş / transfer fişi düzeltme ve iptali, kasa fişi düzeltme, kasa / dövizli cari fişi / cari dekontu / çek iptali + ihracat faturası iptali ve yükleme bağı; INSERT yalnız palet fişi, araç yükleme, dört kart tablosu, stok giriş, transfer, kasa, dövizli cari fişi, cari dekontu, çek dekontu, çek cirosu ve ihracat faturası', !preg_match('/\b(CREATE|ALTER|DROP|RECREATE|EXECUTE\s+(PROCEDURE|BLOCK)|GRANT|REVOKE)\b/i', $yazKod)
    && preg_match_all('/DELETE\s+FROM\s+[^\']*/i', $yazKod, $sl) === 7 && $sl[0] === array_merge(['DELETE FROM IHRACATPALET WHERE REF = ? AND USER_ACT = '], array_map(static fn(string $t): string => "DELETE FROM $t WHERE REF = ? AND BELGE_REF = ?", ['IHRACATYUKLEMEDETAY', 'STOKGIRISFISIDETAY', 'ALISFATURADETAY', 'SATISFATURADETAY', 'TRANSFERFISIDETAY']), ['DELETE FROM KASAHAREKET WHERE REF = ? AND USER_ACT = '])
    && SEBO_YAZMA_SQL['palet_sil'] === "DELETE FROM IHRACATPALET WHERE REF = ? AND USER_ACT = 'İptal' AND COALESCE(YUKLEME_REF, 0) = 0"
    && SEBO_YAZMA_SQL['kf_sil'] === "DELETE FROM KASAHAREKET WHERE REF = ? AND USER_ACT = 'İptal' AND COALESCE(MH_FIS_REF, 0) = 0 AND COALESCE(TERS_REF, 0) = 0 AND COALESCE(ETKISIZ, 0) = 0"
    && preg_match_all('/UPDATE\s+([A-Z_]+)\s+SET/', $yazKod, $u) === 35 && $u[1] === ['PARAMS', 'IHRACATYUKLEMEDETAY', 'IHRACATYUKLEME', 'IHRACATPALETDETAY', 'IHRACATPALET', 'IHRACATPALET', 'IHRACATYUKLEME', 'IHRACATYUKLEME', 'CARIKART', 'CARITIP', 'STOKKART', 'AMBALAJTANIM', 'PALETTANIM', 'STOKGIRISFISI', 'STOKGIRISFISIDETAY', 'STOKGIRISFISI', 'ALISFATURASI', 'ALISFATURADETAY', 'ALISFATURASI', 'SATISFATURASI', 'SATISFATURADETAY', 'SATISFATURASI', 'TRANSFERFISI', 'TRANSFERFISIDETAY', 'TRANSFERFISI', 'KASAHAREKET', 'KASAHAREKET', 'DOVIZLIFISHAREKET', 'CARIDEKONT', 'CEKDEKONT', 'IHRACATYUKLEME', 'IHRACATFATURASI', 'IHRACATFATURASI', 'IHRACATFATURADETAY', 'IHRACATFATURAMALIYET']
    && preg_match_all('/INSERT\s+INTO\s+([A-Z_]+)/i', $yazKod, $m) === 26 && array_map('strtoupper', $m[1]) === ['IHRACATPALET', 'IHRACATPALETDETAY', 'IHRACATYUKLEMEDETAY', 'IHRACATYUKLEMEDETAY', 'IHRACATYUKLEME', 'CARIKART', 'STOKKART', 'AMBALAJTANIM', 'PALETTANIM', 'STOKGIRISFISI', 'STOKGIRISFISIDETAY', 'ALISFATURASI', 'ALISFATURADETAY', 'SATISFATURASI', 'SATISFATURADETAY', 'TRANSFERFISI', 'TRANSFERFISIDETAY', 'KASAHAREKET', 'DOVIZLIFISHAREKET', 'CARIDEKONT', 'CARIDEKONTDETAY', 'CEKDEKONT', 'CEKDEKONTDETAY', 'IHRACATFATURASI', 'IHRACATFATURADETAY', 'IHRACATFATURAMALIYET']);
ok('yazıcı: SQL yalnız SEBO_YAZMA_SQL sabitinden (prepare tek yerde, dışarıdan SQL almaz)', substr_count($yazKod, '->prepare(') === 1 && str_contains($yazKod, 'SEBO_YAZMA_SQL[$ad]') && !str_contains($yazKod, '->query('));
ok('ajan: yalnız CLI', str_contains($kod('tools/sebo_kopru/kopru_lib.php'), "PHP_SAPI !== 'cli'") && str_contains($kod('tools/sebo_kopru/ajan.php'), "PHP_SAPI !== 'cli'"));
ok('ajan: host boşsa (canlı FDB dosyasını doğrudan açma) reddeder', str_contains($kod('tools/sebo_kopru/kopru_lib.php'), "\$fb['host'] === ''"));
ok('SeboKopru.vbs penceresiz (Run …, 0, True + -WindowStyle Hidden), ASCII', (function () use ($ROOT): bool {
    $v = (string)file_get_contents($ROOT . '/tools/sebo_kopru/SeboKopru.vbs');
    return str_contains($v, ', 0, True)') && str_contains($v, '-WindowStyle Hidden') && str_contains($v, 'kopru_arayuz.ps1') && !preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $v);
})());
ok('program ajanı php-win.exe ile başlatır; sırlar ortam değişkeniyle', (function () use ($ROOT): bool {
    $p = (string)file_get_contents($ROOT . '/tools/sebo_kopru/kopru_arayuz.ps1');
    return str_contains($p, "'php-win.exe'") && str_contains($p, "\$gizli['SEBO_KOPRU_ANAHTAR']") && str_contains($p, "\$gizli['SEBO_FB_PASS']") && str_contains($p, '$psi.EnvironmentVariables[$k]');
})());
$gi = (string)file_get_contents($ROOT . '/.gitignore');
foreach (['tools/sebo_kopru/ayar.php', 'tools/sebo_kopru/durum.json', 'tools/sebo_kopru/php/'] as $k) ok(".gitignore: $k", str_contains($gi, $k));
ok('tools/ web\'e kapalı (.htaccess)', str_contains((string)file_get_contents($ROOT . '/tools/.htaccess'), 'Require all denied'));
foreach (sebo_ajan_paket_dosyalari() as $ic => $dis) ok("paket dosyası var: $ic", is_file($dis));
ok('sw.js: sebo_*.php önbelleğe alınmaz', str_contains((string)file_get_contents($ROOT . '/sw.js'), '/\/sebo_[a-z_]*\.php(\/|$)/'));
ok('imza sözleşmesi tek yerde (sebo_senkron.php); ajan ve site aynı fonksiyonu kullanır', str_contains($kod('config/sebo_senkron.php'), 'function sebo_kopru_imza(') && str_contains($ajanKod, 'sebo_kopru_imza(') && str_contains($kod('config/sebo_kopru_core.php'), 'sebo_kopru_imza('));

siparis_test_bitir();
