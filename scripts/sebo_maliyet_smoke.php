<?php
// =========================================================
// scripts/sebo_maliyet_smoke.php — SEBO MALİYET TANIMLARI aynası testi (adım 2; Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (3 tablo, migrate kartı) · 2 bekçi (yalnız MALIYETFIYATIGETIR çağrılabilir; yordam kaynağı yazma denetimi) ·
//   3 ajan uçtan uca (sahte SEBO maliyet kaynağı: ilk paket, 15 dk bekleme, gün değişimi, tam istek, reçete değişimi,
//   yordam güvensiz → eski fiyatlar korunur, şema hatası yalnız bu modülü atlatır) · 4 site doğrulaması (geçersiz paket 422,
//   hiçbir şey yazılmaz) · 5 statik.
//   Gerçek SEBO kopyasıyla doğrulama (2026-12-14): yordam + 2 alt yordam (POKU, STOKHAREKETLERI) güvenli; 41 ambalaj + 56 palet
//   reçete satırı, 9 ortak tanım, 118 maliyet referansı; fiyatlar SEBO'nun HESAPLANAN_FIYAT'ıyla aynı (docs/SEBO_MALIYET_COZUMLEME.md).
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
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$sql = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st; })();
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();

echo "=== 1. Şema ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
ok('kurulum öncesi sebo_maliyet_hazir false', !sebo_maliyet_hazir($db));
$r = sebo_kopru_migrate($db);
$yeni = array_column(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu'), 'tablo');
ok('migrate: 3 maliyet tanımı tablosu oluşturuldu', !array_diff(['sebo_maliyet_receteleri', 'sebo_ortak_maliyet_tanimlari', 'sebo_maliyet_fiyatlari'], $yeni), json_encode($yeni));
ok('sebo_maliyet_hazir true; DDL ALTER / FOREIGN KEY / DROP yok', sebo_maliyet_hazir($db) && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_maliyet_tablolar())));
ok('migrate.php kartı maliyet tanımları aynasını gösterir', str_contains((string)file_get_contents($ROOT . '/migrate.php'), 'sebo_maliyet_hazir($pdo)'));
ok('nabız maliyet_hazir döner', sebo_kopru_nabiz($db, [], '10.0.0.5')['maliyet_hazir'] === true);

echo "\n=== 2. Bekçi + yordam güvenlik denetimi ===\n";
$bekci = static function (string $q): bool { try { SeboSqlBekcisi::dogrula($q); return true; } catch (SeboHata) { return false; } };
ok('izinli: maliyet fiyatı yordamı + 3 reçete/ortak tablosu + yordam denetimi sorguları', $bekci('SELECT MALIYETFIYATI FROM MALIYETFIYATIGETIR(?, 0, ?, 0)')
    && $bekci('SELECT REF, TANIM_REF, STOK_REF, MIKTAR FROM AMBALAJSTOK ORDER BY REF') && $bekci('SELECT REF, TANIM_REF, STOK_REF, MIKTAR FROM PALETSTOK ORDER BY REF')
    && $bekci('SELECT REF, ADI, STOK_REF, MIKTAR_YERI, PASIF, GRUP_KODU, YABANCI_ADI FROM ORTAKMALIYETTANIM ORDER BY REF')
    && $bekci('SELECT RDB$PROCEDURE_SOURCE AS KAYNAK FROM RDB$PROCEDURES WHERE RDB$PROCEDURE_NAME = ?')
    && $bekci('SELECT DISTINCT RDB$DEPENDED_ON_NAME AS AD FROM RDB$DEPENDENCIES WHERE RDB$DEPENDENT_NAME = ? AND RDB$DEPENDED_ON_TYPE = 5'));
foreach (['SELECT * FROM STOKHAREKETLERI(?, ?, ?, NULL, NULL, NULL)' => 'başka yordam', 'SELECT * FROM SP_PALET_KAYDET(1)' => 'yazan yordam',
          'SELECT * FROM AMBALAJSTOK (1)' => 'tablo adı yordam gibi', 'SELECT MALIYETFIYATI FROM MALIYETFIYATIGETIR' => 'yordam adı tablo gibi',
          'SELECT 1 FROM STOKKART S JOIN STOKHAREKETLERI(?, ?, ?, NULL, NULL, NULL) H ON 1 = 1' => 'JOIN ile yordam',
          'SELECT MALIYETFIYATI FROM MALIYETFIYATIGETIR(?, 0, ?, 0); DELETE FROM STOKKART' => 'ikinci deyim',
          'SELECT GEN_ID(G, 1) FROM MALIYETFIYATIGETIR(1, 0, ?, 0)' => 'üreteç'] as $q => $ad) {
    ok("reddedildi: $ad", !$bekci($q));
}
ok('yordam kaynağı: yorum ve dize içindeki sözcük sayılmaz, gerçek UPDATE/INSERT/EXECUTE STATEMENT/AUTONOMOUS yakalanır', sebo_yordam_yazma_sozcugu("begin -- update x\n /* delete y */ s = 'insert'; select 1 from t into :a; suspend; end") === ''
    && sebo_yordam_yazma_sozcugu('begin update t set a = 1; end') === 'UPDATE' && sebo_yordam_yazma_sozcugu("begin insert into t values (1); end") === 'INSERT'
    && sebo_yordam_yazma_sozcugu("begin execute statement 'x'; end") === 'EXECUTE STATEMENT' && sebo_yordam_yazma_sozcugu('begin in autonomous transaction do x = 1; end') === 'IN AUTONOMOUS'
    && sebo_yordam_yazma_sozcugu("begin x = 'açık; end") === 'kapanmamış dize' && sebo_yordam_yazma_sozcugu('begin /* açık yorum end') === 'kapanmamış yorum');
ok('çağrılabilen yordam listesi yalnız MALIYETFIYATIGETIR', SEBO_OKUNABILIR_YORDAMLAR === ['MALIYETFIYATIGETIR']);

echo "\n=== 3. Ajan uçtan uca (sahte SEBO maliyet kaynağı) ===\n";
final class SahteMaliyet implements SeboKartKaynagi, SeboMaliyetKaynagi
{
    public array $ambalaj = [];
    public array $palet = [];
    public array $ortak = [];
    public array $referans = [];
    public array $fiyat = [];
    public array $denetim = ['guvenli' => true, 'neden' => '', 'yordamlar' => ['MALIYETFIYATIGETIR']];
    public ?SeboHata $hata = null;
    public int $fiyatCagri = 0;
    public array $tarihler = [];
    public function kartHam(string $tur): array { return []; }
    public function kullanimHam(): array { return []; }
    public function maliyetReceteleri(): array { if ($this->hata) throw $this->hata; return ['ambalaj' => $this->ambalaj, 'palet' => $this->palet]; }
    public function ortakMaliyetTanimlari(): array { return $this->ortak; }
    public function maliyetReferanslari(): array { return $this->referans; }
    public function maliyetYordamiDenetle(): array { return $this->denetim; }
    public function maliyetFiyati(int $stokRef, string $tarih): ?float
    {
        if (!$this->denetim['guvenli']) throw new SeboHata(SeboHata::BEKCI, 'güvensiz');
        $this->fiyatCagri++;
        $this->tarihler[$tarih] = true;
        return $this->fiyat[$stokRef] ?? null;
    }
}
$mk = new SahteMaliyet();
// Gerçek kopyadaki yapı: ambalaj 3 = kasa + viyol + etiket; palet 6 = palet 1, şerit 0,5, köşebent 4, şapka 1; 3 ortak kalem
$mk->ambalaj = [['REF' => 6, 'TANIM_REF' => 3, 'STOK_REF' => 46, 'MIKTAR' => '1.0000'], ['REF' => 7, 'TANIM_REF' => 3, 'STOK_REF' => 21, 'MIKTAR' => '1.0000'],
                ['REF' => 8, 'TANIM_REF' => 3, 'STOK_REF' => 89, 'MIKTAR' => '1.0000']];
$mk->palet = [['REF' => 12, 'TANIM_REF' => 6, 'STOK_REF' => 28, 'MIKTAR' => '1.0000'], ['REF' => 15, 'TANIM_REF' => 6, 'STOK_REF' => 31, 'MIKTAR' => '0.5000'],
              ['REF' => 2, 'TANIM_REF' => 6, 'STOK_REF' => 32, 'MIKTAR' => '4.0000'], ['REF' => 19, 'TANIM_REF' => 6, 'STOK_REF' => 36, 'MIKTAR' => '1.0000']];
$mk->ortak = [['REF' => 1, 'ADI' => 'GÜMRÜKLEME' . str_repeat(' ', 50), 'STOK_REF' => 91, 'MIKTAR_YERI' => 1, 'PASIF' => 0, 'GRUP_KODU' => str_repeat(' ', 30), 'YABANCI_ADI' => ''],
              ['REF' => 4, 'ADI' => 'İŞLETME GİDERİ', 'STOK_REF' => 96, 'MIKTAR_YERI' => 3, 'PASIF' => 0, 'GRUP_KODU' => '', 'YABANCI_ADI' => ''],
              ['REF' => 9, 'ADI' => 'TÜRKİYE NAKLİYE', 'STOK_REF' => 74, 'MIKTAR_YERI' => 3, 'PASIF' => 0, 'GRUP_KODU' => '', 'YABANCI_ADI' => '']];
// 152 (ürün) referans 0 → fiyat okunmaz; 500 (reçetede olmayan, referans 3) → okunur; 21 referans 2
$mk->referans = [['REF' => 21, 'MALIYET_REFERANSI' => 2], ['REF' => 28, 'MALIYET_REFERANSI' => 1], ['REF' => 152, 'MALIYET_REFERANSI' => 0], ['REF' => 500, 'MALIYET_REFERANSI' => 3],
                 ['REF' => 74, 'MALIYET_REFERANSI' => 3]];
$mk->fiyat = [21 => 24.0, 46 => 1.9, 89 => 0.45, 28 => 380.0, 31 => 94.0, 32 => 42.5, 36 => 62.4, 74 => 52865.0, 500 => 7.25];

$anahtar = sebo_kopru_anahtar_uret($db, 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
$sahteSaat = (float)strtotime(date('Y-m-d') . ' 10:00:00');
$durum = sys_get_temp_dir() . '/sebo_ajan_maliyet_' . getmypid() . '.json';
@unlink($durum);
register_shutdown_function(static fn() => @unlink($durum));
$govdeler = [];
$tasima = static function (string $govde, array $baslik) use ($db, &$sahteSaat, &$govdeler): array {
    $govdeler[] = $govde;
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, (int)$sahteSaat, '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$ajan = new KopruAjani($anahtar, $mk, $tasima, new AjanDurum($durum), static function () use (&$sahteSaat): float { return $sahteSaat; });
$t = $ajan->tur();
ok('ilk tur: paket gönderildi (7 reçete, 3 ortak, 11 fiyat); diğer aynalar kaynak_yok', ($t['ozet']['maliyet'] ?? '') === 'tamam 7 reçete, 3 ortak, 11 fiyat' && ($t['ozet']['fatura'] ?? '') === 'kaynak_yok', json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
ok('reçeteler: ambalaj 3 + palet 4; şerit 0,5', (int)$tek("SELECT COUNT(*) FROM sebo_maliyet_receteleri WHERE tur = 'ambalaj' AND tanim_ref = 3") === 3
    && (int)$tek("SELECT COUNT(*) FROM sebo_maliyet_receteleri WHERE tur = 'palet' AND tanim_ref = 6") === 4 && (float)$tek("SELECT miktar FROM sebo_maliyet_receteleri WHERE tur = 'palet' AND stok_ref = 31") === 0.5);
ok('ortak tanım: ad kırpılır (SEBO değeri, büyük harf dönüşümü yok), miktar yeri saklanır', $tek('SELECT adi FROM sebo_ortak_maliyet_tanimlari WHERE sebo_ref = 1') === 'GÜMRÜKLEME'
    && (int)$tek('SELECT miktar_yeri FROM sebo_ortak_maliyet_tanimlari WHERE sebo_ref = 9') === 3 && $tek('SELECT grup_kodu FROM sebo_ortak_maliyet_tanimlari WHERE sebo_ref = 1') === '');
ok('fiyatlar: reçete + ortak kartları ve referansı 1..4 olan kart (500); referans 0 olan ürün (152) okunmaz; ortak kartın fiyatı yoksa null',
    (float)$tek('SELECT fiyat FROM sebo_maliyet_fiyatlari WHERE stok_ref = 21') === 24.0 && (int)$tek('SELECT maliyet_referansi FROM sebo_maliyet_fiyatlari WHERE stok_ref = 21') === 2
    && (float)$tek('SELECT fiyat FROM sebo_maliyet_fiyatlari WHERE stok_ref = 500') === 7.25 && $tek('SELECT COUNT(*) FROM sebo_maliyet_fiyatlari WHERE stok_ref = 152') == 0
    && $tek('SELECT fiyat FROM sebo_maliyet_fiyatlari WHERE stok_ref = 91') === null && $tek('SELECT hesap_tarihi FROM sebo_maliyet_fiyatlari WHERE stok_ref = 28') === date('Y-m-d'));
ok('fiyat bugünün tarihiyle istenir', array_keys($mk->tarihler) === [date('Y-m-d')]);
$d = sebo_maliyet_durum($db);
ok('durum: sync_state[maliyet] sayılar + fiyat durumu', $d['var'] && $d['recete'] === 7 && $d['ortak'] === 3 && $d['fiyat'] === 11 && $d['fiyat_durum'] === 'tamam' && $d['tarih'] === date('Y-m-d'), json_encode($d));

$cagri = $mk->fiyatCagri;
$sahteSaat += 120;
$t = $ajan->tur();
ok('15 dakika dolmadan tekrar okunmaz (bekliyor)', ($t['ozet']['maliyet'] ?? '') === 'bekliyor' && $mk->fiyatCagri === $cagri, json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
// Reçete değişti (etiket çıkarıldı) + fiyat değişti → 15 dk sonra tam paket yenilenir
array_pop($mk->ambalaj);
$mk->fiyat[21] = 25.5;
$sahteSaat += SEBO_AJAN_MALIYET_ARALIK_SN;
$t = $ajan->tur();
ok('15 dakika sonra yenilenir: kaldırılan reçete satırı silinir, fiyat güncellenir', str_starts_with((string)($t['ozet']['maliyet'] ?? ''), 'tamam 6 reçete')
    && (int)$tek("SELECT COUNT(*) FROM sebo_maliyet_receteleri WHERE tur = 'ambalaj'") === 2 && (float)$tek('SELECT fiyat FROM sebo_maliyet_fiyatlari WHERE stok_ref = 21') === 25.5, json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
// Tam istek bekleme süresini atlar
sebo_kopru_durum_ayarla($db, 'calis', true, 1);
$sahteSaat += 60;
$cagri = $mk->fiyatCagri;
$t = $ajan->tur();
ok('tam istenince bekleme atlanır', str_starts_with((string)($t['ozet']['maliyet'] ?? ''), 'tamam') && $mk->fiyatCagri > $cagri, json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
// Yordam güvensiz → reçeteler yenilenir, fiyatlar KORUNUR, durum işaretlenir
$mk->denetim = ['guvenli' => false, 'neden' => 'MALIYETFIYATIGETIR yordamında "UPDATE" var', 'yordamlar' => ['MALIYETFIYATIGETIR']];
$mk->palet[] = ['REF' => 40, 'TANIM_REF' => 7, 'STOK_REF' => 28, 'MIKTAR' => '1.0000'];
$sahteSaat += SEBO_AJAN_MALIYET_ARALIK_SN + 1;
$cagri = $mk->fiyatCagri;
$t = $ajan->tur();
$d = sebo_maliyet_durum($db);
ok('yordam güvensiz: fiyat okunmaz, reçeteler yenilenir, eski fiyatlar korunur, durum + neden kaydedilir', ($t['ozet']['maliyet'] ?? '') === 'tamam 7 reçete, 3 ortak, 0 fiyat (yordam_guvensiz)'
    && $mk->fiyatCagri === $cagri && (int)$tek('SELECT COUNT(*) FROM sebo_maliyet_fiyatlari') === 10 && $d['fiyat_durum'] === 'yordam_guvensiz' && str_contains($d['fiyat_neden'], 'UPDATE'),
    json_encode([$t['ozet'], $d], JSON_UNESCAPED_UNICODE));
$mk->denetim = ['guvenli' => true, 'neden' => '', 'yordamlar' => ['MALIYETFIYATIGETIR']];
// SEBO şema hatası (ör. tablo yok): yalnız maliyet modülü atlanır, tur başarılı, siteye bildirilir, her turda yeniden denenmez
$mk->hata = new SeboHata(SeboHata::SEMA, 'AMBALAJSTOK tablosu yok.');
$sahteSaat += SEBO_AJAN_MALIYET_ARALIK_SN + 1;
$t = $ajan->tur();
ok('şema hatası: maliyet "hata:sema", tur diğer modüllerle tamamlanır, son hata siteye yazılır', ($t['ozet']['maliyet'] ?? '') === 'hata:sema' && !isset($t['ozet']['hata'])
    && str_contains((string)$tek('SELECT son_hata FROM sebo_kopru WHERE id = 1'), 'Maliyet tanımları'), json_encode($t['ozet'], JSON_UNESCAPED_UNICODE));
$sahteSaat += 60;
$t = $ajan->tur();
ok('hata sonrası 15 dakika yeniden denenmez', ($t['ozet']['maliyet'] ?? '') === 'bekliyor');
// Bağlantı hatası (geçici) tur genel hata yoluna gider
$mk->hata = new SeboHata(SeboHata::BAGLANTI, 'ağ yok', null, true);
$sahteSaat += SEBO_AJAN_MALIYET_ARALIK_SN + 1;
$t = $ajan->tur();
ok('bağlantı hatası tur genel hata yoluna gider', ($t['ozet']['hata'] ?? '') === SeboHata::BAGLANTI, json_encode($t['ozet']));
$mk->hata = null;
// Gün değişince bekleme süresi dolmasa da yenilenir
$sahteSaat += SEBO_AJAN_MALIYET_ARALIK_SN + 1;
$ajan->tur();
$sahteSaat = (float)strtotime(date('Y-m-d', (int)$sahteSaat) . ' 23:59:00');
$ajan->tur();
$sahteSaat += 120;
$mk->tarihler = [];
$t = $ajan->tur();
ok('gün değişince 15 dakika dolmadan yenilenir; fiyat yeni günün tarihiyle', str_starts_with((string)($t['ozet']['maliyet'] ?? ''), 'tamam') && array_keys($mk->tarihler) === [date('Y-m-d', (int)$sahteSaat)],
    json_encode([$t['ozet'], $mk->tarihler], JSON_UNESCAPED_UNICODE));
// Kurulum yoksa ajan hiçbir şey okumaz
ok('site maliyet tabloları kurulu değilse ajan okumaz', (function () use ($anahtar, $mk, $durum): bool {
    $mk2 = clone $mk; $mk2->fiyatCagri = 0;
    $a = new KopruAjani($anahtar, $mk2, static fn() => ['kod' => 0, 'govde' => ''], new AjanDurum($durum . '.2'));
    $m = new ReflectionMethod($a, 'maliyetSenkron');
    $r = $m->invoke($a, false, true);
    @unlink($durum . '.2');
    return $r === 'kurulum_yok' && $mk2->fiyatCagri === 0;
})());

echo "\n=== 4. Site doğrulaması ===\n";
$gecerli = ['receteler' => [['tur' => 'ambalaj', 'ref' => 1, 'tanim_ref' => 3, 'stok_ref' => 21, 'miktar' => 1]], 'ortak' => [['ref' => 1, 'adi' => 'X', 'stok_ref' => 91, 'miktar_yeri' => 1]],
            'fiyat_durum' => 'tamam', 'tarih' => date('Y-m-d'), 'fiyatlar' => [['stok_ref' => 21, 'maliyet_referansi' => 2, 'fiyat' => 24]]];
$once = [(int)$tek('SELECT COUNT(*) FROM sebo_maliyet_receteleri'), (int)$tek('SELECT COUNT(*) FROM sebo_maliyet_fiyatlari')];
foreach ([
    'bilinmeyen reçete türü' => ['receteler' => [['tur' => 'kutu', 'ref' => 1, 'tanim_ref' => 3, 'stok_ref' => 21, 'miktar' => 1]]],
    'negatif miktar'         => ['receteler' => [['tur' => 'ambalaj', 'ref' => 1, 'tanim_ref' => 3, 'stok_ref' => 21, 'miktar' => -1]]],
    'tekrar eden REF'        => ['receteler' => [['tur' => 'palet', 'ref' => 1, 'tanim_ref' => 3, 'stok_ref' => 21, 'miktar' => 1], ['tur' => 'palet', 'ref' => 1, 'tanim_ref' => 4, 'stok_ref' => 22, 'miktar' => 1]]],
    'sıfır stok'             => ['receteler' => [['tur' => 'ambalaj', 'ref' => 1, 'tanim_ref' => 3, 'stok_ref' => 0, 'miktar' => 1]]],
    'geçersiz tarih'         => ['tarih' => '2026-02-30'],
    'bilinmeyen fiyat durumu'=> ['fiyat_durum' => 'belki'],
    'güvensizken fiyat'      => ['fiyat_durum' => 'yordam_guvensiz'],
    'sayı olmayan fiyat'     => ['fiyatlar' => [['stok_ref' => 21, 'maliyet_referansi' => 2, 'fiyat' => 'abc']]],
    'liste değil'            => ['ortak' => ['a' => ['ref' => 1]]],
] as $ad => $bozuk) {
    $hata = null;
    try { sebo_kopru_maliyet($db, array_replace($gecerli, $bozuk)); } catch (InvalidArgumentException $e) { $hata = $e->getMessage(); }
    ok("reddedildi: $ad", $hata !== null);
}
ok('reddedilen paketler hiçbir şey yazmadı', [(int)$tek('SELECT COUNT(*) FROM sebo_maliyet_receteleri'), (int)$tek('SELECT COUNT(*) FROM sebo_maliyet_fiyatlari')] === $once);
// İmzalı uçtan: geçersiz paket 422, transaction geri alınır
$govde = (string)json_encode(['islem' => 'maliyet'] + array_replace($gecerli, ['fiyatlar' => [['stok_ref' => -5]]]));
$zaman = (int)$sahteSaat;
$sayac = (int)($sahteSaat * 1000) + 999999;
$y = sebo_kopru_istek($db, ['x-sebo-zaman' => (string)$zaman, 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => sebo_kopru_imza($anahtar, $zaman, $sayac, $govde)], $govde, $zaman, '10.0.0.5');
ok('köprü ucu: geçersiz paket 422 (veri), açık transaction kalmaz', $y['kod'] === 422 && ($y['yanit']['hata'] ?? '') === 'veri' && !$db->inTransaction(), json_encode($y, JSON_UNESCAPED_UNICODE));
$r = sebo_kopru_maliyet($db, $gecerli);
ok('geçerli paket: tablolar tamamen yenilenir', $r['recete'] === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_maliyet_receteleri') === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_maliyet_fiyatlari') === 1);

echo "\n=== 5. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
ok('config/sebo_maliyet_core.php: Firebird adaptörünü yüklemez (sitede Firebird yok)', !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod('config/sebo_maliyet_core.php'))
    && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod('config/sebo_maliyet_core.php')));
ok('okuyucu: maliyet fiyatı yalnız denetimden sonra, sabit SQL ile', preg_match('/maliyetYordamiDenetle\(\);\s*if \(!\$d\[.guvenli.\]\) throw/', $kod('config/sebo_firebird.php')) === 1
    && str_contains($kod('config/sebo_firebird.php'), "'SELECT MALIYETFIYATI FROM MALIYETFIYATIGETIR(?, 0, ?, 0)'"));
ok('ajan kütüphanesinde SEBO\'ya yazan SQL yok (maliyet yolu)', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+[A-Z]+\s+SET|DELETE\s+FROM)\b/i', (string)preg_replace('~/\*.*?\*/~s', '', (string)file_get_contents($ROOT . '/tools/sebo_kopru/kopru_lib.php'))));
ok('ajan sürümü 1.17.0 (maliyet tanımları dahil)', SEBO_AJAN_SURUM === '1.17.0');

siparis_test_bitir();
