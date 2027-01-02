<?php
// =========================================================
// scripts/sebo_alis_smoke.php — SEBO ALIŞ FATURASI aynası testi (Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (2 tablo, migrate kartı) · 2 ajan uçtan uca (sahte SEBO alış kaynağı: tam okuma, artımlı GUNCE 'AF', yarıda kesilme,
//   SEBO'da silinme, tam_bitti sayım güvenliği, doğrulama) · 3 denetim (SEBO toplam kuralları; bozuk satır ✗) · 4 liste/toplam ·
//   5 yetki kapıları (yönetici açık · ilgisiz izinli rol kapalı · yalnız yeni anahtarlı rol açık) · 6 statik.
//   Gerçek SEBO kopyasıyla doğrulama (2026-12-15): 619 fatura / 888 satır; tüm toplam kuralları ✓ (docs/SEBO_ALIS_FATURA.md).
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
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;

echo "=== 1. Şema ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
ok('kurulum öncesi sebo_alis_hazir false', !sebo_alis_hazir($db));
$r = sebo_kopru_migrate($db);
ok('migrate: 2 alış ayna tablosu oluşturuldu', count(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu' && str_starts_with($x['tablo'], 'sebo_alis_'))) === 2, json_encode(array_column($r, 'tablo')));
ok('sebo_alis_hazir true; DDL ALTER / FOREIGN KEY / DROP yok (tablo tanımı)', sebo_alis_hazir($db) && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_alis_tablolar())));
ok('migrate.php kartı alış aynasını gösterir', str_contains((string)file_get_contents($ROOT . '/migrate.php'), 'sebo_alis_hazir($pdo)'));
$ekKolonlar = array_merge(...array_map('array_keys', array_values(sebo_alis_ek_kolonlar())));
ok('v751 / v756: 24 ek kolon alış ve satış faturasında aynı; ortak tablo tanımında ve stok girişte yok; şoförün TC\'si hiçbirinde yok', count($ekKolonlar) === 24 && array_values(sebo_satis_ek_kolonlar()) === array_values(sebo_alis_ek_kolonlar()) && !preg_match('/`(sofor|plaka|navlun|notlar|nakliyatci|kar_orani)`/i', implode("\n", sebo_alis_tablolar() + sebo_stok_giris_tablolar() + sebo_satis_tablolar()))
    && !preg_match('/sofor_tc/i', implode("\n", sebo_alis_tablolar()) . implode(',', $ekKolonlar)));
$kolVar = static function (string $t, string $k) use ($db): bool { try { $db->query("SELECT $k FROM $t LIMIT 0"); return true; } catch (PDOException) { return false; } };
$r2 = sebo_kopru_migrate($db);
ok('migrate ek kolonları ekler; ikinci çalıştırmada hiçbir şey değişmez', sebo_alis_ek_hazir($db) && $kolVar('sebo_alis_faturalari', 'plaka') && !$kolVar('sebo_alis_faturalari', 'sofor_tc') && !$kolVar('sebo_stok_giris_fisleri', 'plaka') && $kolVar('sebo_satis_faturalari', 'plaka') && !$kolVar('sebo_satis_faturalari', 'sofor_tc') && sebo_satis_ek_hazir($db)
    && array_column(array_filter($r, fn($x) => str_starts_with($x['tablo'], 'ek kolonlar: ')), 'durum') === array_fill(0, 6, 'olusturuldu') && sebo_cari_ilgi_hazir($db) && sebo_kasa_ek_hazir($db) && array_unique(array_column(array_filter($r2, fn($x) => $x['durum'] !== 'atlandi'), 'durum')) === ['var'], json_encode($r2, JSON_UNESCAPED_UNICODE));
$eskiDb = new PDO('sqlite::memory:'); $eskiDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);   // canlıdaki durum: tablolar var, kolonlar yok, içinde kayıt var
foreach (sebo_alis_tablolar() + sebo_satis_tablolar() + sebo_cari_hareket_tablolar() + sebo_kasa_tablolar() as $ad => $ddl) ($GLOBALS['_sebo_ddl_calistir'])($eskiDb, $ad, $ddl);
$eskiDb->exec("INSERT INTO sebo_alis_faturalari (sebo_ref, belge_no, aciklama, son_gorulme, degisme) VALUES (7, 70, 'DURSUN', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
ok('canlıdaki tabloya kolon ekleme: kurulmadan hazır değil; eklenince eski kayıt durur, yeni alanı boş (okunmadı)', !sebo_alis_ek_hazir($eskiDb) && array_column(sebo_alis_ek_migrate($eskiDb), 'mesaj') === ['20 kolon eklendi.', '4 kolon eklendi.', '20 kolon eklendi.', '4 kolon eklendi.', '2 kolon eklendi.', '5 kolon eklendi.'] && sebo_alis_ek_hazir($eskiDb) && sebo_kasa_ek_hazir($eskiDb)
    && $eskiDb->query('SELECT aciklama, plaka FROM sebo_alis_faturalari')->fetch(PDO::FETCH_NUM) === ['DURSUN', null] && array_column(sebo_alis_ek_migrate($eskiDb), 'durum') === array_fill(0, 6, 'var'));
$anahtar = sebo_kopru_anahtar_uret($db, 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('T066', 'ÖRNEK TEDARİKÇİ', 'tedarikci', 1)");
$yerelCari = (int)$db->lastInsertId();

echo "\n=== 2. Ajan uçtan uca (sahte SEBO alış kaynağı) ===\n";
final class SahteAlis implements SeboKartKaynagi, SeboAlisKaynagi
{
    public array $kart = [];
    public array $bas = [];
    public array $det = [];
    public array $gunce = [];
    public int $tamOkuma = 0;
    public function kartHam(string $tur): array { return $this->kart[$tur] ?? []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->gunce ? max(array_column($this->gunce, 'REF')) : 0; }
    public function alisGunce(int $sonra, int $limit): array
    {
        $o = array_values(array_filter($this->gunce, static fn(array $g): bool => $g['REF'] > $sonra));
        usort($o, static fn(array $a, array $b): int => $a['REF'] <=> $b['REF']);
        return array_slice($o, 0, $limit);
    }
    public function alisBasliklarAralik(int $sonra, int $limit): array
    {
        if ($sonra === 0) $this->tamOkuma++;
        ksort($this->bas);
        return array_slice(array_values(array_filter($this->bas, static fn(array $b): bool => $b['REF'] > $sonra)), 0, $limit);
    }
    public function alisBasliklarRef(array $refler): array
    {
        $o = [];
        foreach ($refler as $r) if (isset($this->bas[$r])) $o[] = $this->bas[$r];
        return $o;
    }
    public function alisDetaylar(array $b): array { return array_values(array_filter($this->det, static fn(array $d): bool => in_array((int)$d['BAG'], $b, true))); }
}
$bugun = date('Y-m-d');
$ak = new SahteAlis();
$ak->kart = [
    'cari' => [['REF' => 66, 'KODU' => 'T066', 'ADI' => 'ÖRNEK TEDARİKÇİ', 'TIP_REF' => 2, 'PASIF' => 0], ['REF' => 67, 'KODU' => 'M007', 'ADI' => 'ÖRNEK MÜSTAHSİL', 'TIP_REF' => 3, 'PASIF' => 0]],
    'stok' => [['REF' => 121, 'KODU' => 'AYVA', 'ADI' => 'AYVA DÖKME', 'TIP_REF' => 1, 'PASIF' => 0], ['REF' => 159, 'KODU' => 'NAK', 'ADI' => 'NAKLİYE HİZMETİ', 'TIP_REF' => 3, 'PASIF' => 0]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']],
    'depo' => [['REF' => 1, 'ADI' => 'ANA DEPO']],
];
/** Satır: SEBO kuralıyla tutarlı (brüt = miktar × fiyat; KDV = (brüt − indirim + rüsum) × oran; net = brüt − indirim + rüsum + KDV − tevkifat). */
$adet = static function (int $ref, int $bag, int $no, int $stok, float $miktar, float $fiyat, float $kdvOran, float $ind = 0.0, int $birim = 2, string $kod = 'KG') {
    $brut = round($miktar * $fiyat, 2);
    $kdv = round(($brut - $ind) * $kdvOran / 100, 2);
    return ['REF' => $ref, 'BAG' => $bag, 'SATIR_NO' => $no, 'STOK_REF' => $stok, 'MUSTAHSIL_REF' => 0, 'KAP_REF' => null, 'ADET' => '0.00', 'BIRIM_REF' => $birim,
        'BIRIM_KODU' => $kod . '    ', 'MIKTAR' => (string)$miktar, 'BRM_CARPAN' => '0.00', 'ILK_FIYAT' => (string)$fiyat, 'FIYAT' => (string)$fiyat,
        'INDIRIM_ORANI1' => '0', 'INDIRIM_ORANI2' => '0', 'INDIRIM_ORANI3' => '0', 'INDIRIM_TUTARI1' => (string)$ind, 'INDIRIM_TUTARI2' => '0', 'INDIRIM_TUTARI3' => '0',
        'RUSUM_ORANI' => '0', 'RUSUM_TUTARI' => '0', 'KDV_ORANI' => (string)$kdvOran, 'KDV_TUTARI' => (string)$kdv, 'KDV_TEV_ORANI' => '0', 'KDV_TEV_TUTARI' => '0',
        'BURUT_TUTAR' => (string)$brut, 'NET_TUTAR' => (string)round($brut - $ind + $kdv, 2), 'MARKA' => null, 'PARTI_NO' => null, 'ACIKLAMA' => null, 'GTN' => null];
};
/** Başlık: toplamları satırlardan kurar (SEBO'nun yaptığı gibi). */
$abas = static function (int $ref, int $belge, array $satirlar, string $act = 'Eklendi   ', int $tip = 1, int $iade = 0) use ($bugun): array {
    $t = static fn(string $k): float => round(array_sum(array_map(static fn(array $d): float => (float)$d[$k], $satirlar)), 2);
    $ind = $t('INDIRIM_TUTARI1') + $t('INDIRIM_TUTARI2') + $t('INDIRIM_TUTARI3');
    $ara = $t('BURUT_TUTAR') - $ind;
    $net = $ara + $t('KDV_TUTARI');
    return ['REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $belge, 'SAYFA' => 1, 'CARI_REF' => 66, 'FATURA_TIPI' => $tip, 'E_FATURA_REF' => null,
        'E_PROFIL' => $tip === 2 ? 'TICARIFATURA                  ' : '', 'E_BELGETIPI' => $tip === 2 ? 'SATIS' : '', 'IRSALIYE_NO' => '   ', 'IRSALIYE_TARIHI' => $bugun,
        'BURUT_TOPLAM' => $t('BURUT_TUTAR'), 'INDIRIM_TOPLAMI' => $ind, 'ARA_TOPLAM' => $ara, 'RUSUM_TOPLAMI' => '0.0000', 'MATRAH_TOPLAMI' => $ara,
        'KDV_TOPLAMI' => $t('KDV_TUTARI'), 'KDV_TEV_TOPLAMI' => '0.0000', 'NET_TOPLAM' => $net, 'FATURA_TOPLAMI' => $net, 'BELGE_TOPLAMI' => $net,
        'ILK_TAHSILAT' => '0.0000', 'TAHSIL_KASA_REF' => 0, 'TAHSIL_POS_REF' => 0, 'DOVIZ_KURU' => '0.0000', 'ACIKLAMA' => '2382' . str_repeat(' ', 40),
        'DEPO_REF' => 1, 'SUBE_REF' => 1, 'IADE' => $iade, 'IADE_BELGE_NO' => '', 'IADE_BELGE_TARIHI' => null, 'VADE' => $bugun,
        'USER_NAME' => 'SEBOKUL1  ', 'USER_ACT' => $act, 'USER_TIME' => $bugun . ' 10:33:39'];
};
$ak->det = [$adet(1430, 987, 1, 121, 8404, 90, 1), $adet(1431, 987, 2, 159, 1, 15279.15, 0, 0.0, 1, 'ADET')];
$ak->bas[987] = $abas(987, 630, [$ak->det[0], $ak->det[1]]);
$ak->det[] = $adet(1432, 988, 1, 121, 1000, 50, 20, 500.0);
$ak->bas[988] = $abas(988, 631, [$ak->det[2]], 'Değişti   ', 2);
$ak->bas[989] = $abas(989, 632, [], 'İptal     ');
$ak->gunce = [['REF' => 400, 'BELGE_REF' => 989, 'USER_ACT' => 'İptal     ']];

$sahteSaat = (float)time();
$durum = sys_get_temp_dir() . '/sebo_ajan_alis_' . getmypid() . '.json';
@unlink($durum);
register_shutdown_function(static fn() => @unlink($durum));
$kesik = false;
$govdeler = [];
$tasima = static function (string $govde, array $baslik) use ($db, &$sahteSaat, &$kesik, &$govdeler): array {
    if ($kesik && str_contains($govde, '"islem":"alis"') && !str_contains($govde, '"satirlar":[]')) return ['kod' => 0, 'govde' => ''];
    $govdeler[] = $govde;
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, (int)$sahteSaat, '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$ajan = new KopruAjani($anahtar, $ak, $tasima, new AjanDurum($durum), static function () use (&$sahteSaat): float { return $sahteSaat; });
$nb = sebo_kopru_nabiz($db, [], '10.0.0.5');
ok('kurulumda alış ilerleme noktası yok (null); nabız alis_hazir döner', sebo_alis_gunce_konum($db) === null && $nb['alis_hazir'] === true && array_key_exists('alis_gunce', $nb));
$t = $ajan->tur();
ok('ilk tur: alış tam okuma 3 başlık (ihracat faturası kaynağı yok → atlanır)', ($t['ozet']['alis'] ?? '') === 'tam 3' && ($t['ozet']['fatura'] ?? '') === 'kaynak_yok', json_encode($t['ozet']));
ok('ayna: 3 fatura + 3 satır; iptal bayrağı', (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari WHERE silindi = 0') === 3 && (int)$tek('SELECT COUNT(*) FROM sebo_alis_fatura_detaylari') === 3
    && (int)$tek('SELECT iptal FROM sebo_alis_faturalari WHERE sebo_ref = 989') === 1);
$a = $sql('SELECT * FROM sebo_alis_faturalari WHERE sebo_ref = 987')->fetch(PDO::FETCH_ASSOC);
ok('SEBO değeri olduğu gibi (yalnız kırpma): açıklama, kullanıcı, tutarlar, tip, vade', $a['aciklama'] === '2382' && $a['user_name'] === 'SEBOKUL1' && $a['irsaliye_no'] === ''
    && abs((float)$a['fatura_toplami'] - (756360 + 7563.6 + 15279.15)) < 0.001 && (int)$a['fatura_tipi'] === 1 && $a['vade'] === $bugun, json_encode($a, JSON_UNESCAPED_UNICODE));
$d = $sql('SELECT * FROM sebo_alis_fatura_detaylari WHERE sebo_ref = 1431')->fetch(PDO::FETCH_ASSOC);
ok('satır: birim kodu kırpılır, kap_ref boş kalır, tutarlar', $d['birim_kodu'] === 'ADET' && $d['kap_ref'] === null && (float)$d['burut_tutar'] === 15279.15 && (int)$d['satir_no'] === 2);
ok('e-fatura profili saklanır (tip 2)', $tek('SELECT e_profil FROM sebo_alis_faturalari WHERE sebo_ref = 988') === 'TICARIFATURA');
ok('ilerleme noktası = tam okuma öncesi GUNCE sonu (400)', sebo_alis_gunce_konum($db) === 400 && $tek("SELECT son_uzlastirma FROM sebo_sync_state WHERE kapsam = 'alis'") !== null);
ok('ajan alış sayfası 250 fatura/istek; gövde sınırın altında', SEBO_AJAN_ALIS_SAYFA === 250 && SEBO_AJAN_ALIS_SAYFA <= SEBO_ALIS_ISTEK_AZAMI && max(array_map('strlen', $govdeler)) < SEBO_KOPRU_GOVDE_AZAMI);

$sahteSaat += 60;
$t = $ajan->tur();
ok('değişiklik yok: yeni AF kaydı yok → gönderilmez, tam okuma yapılmaz', ($t['ozet']['alis'] ?? '') === 'degisiklik_yok' && $ak->tamOkuma === 1, json_encode($t['ozet']));

// Artımlı: 987'nin satırı değişti, yeni fatura 990 (iade), 988 SEBO'da silindi
$ak->det[0] = $adet(1430, 987, 1, 121, 8500, 90, 1);
$ak->bas[987] = $abas(987, 630, [$ak->det[0], $ak->det[1]], 'Değişti   ');
$ak->det[] = $adet(1433, 990, 1, 121, 100, 40, 1);
$ak->bas[990] = $abas(990, 633, [$ak->det[3]], 'Eklendi   ', 1, 1);
unset($ak->bas[988]);
$ak->det = array_values(array_filter($ak->det, static fn(array $x): bool => $x['BAG'] !== 988));
$ak->gunce = array_merge($ak->gunce, [['REF' => 401, 'BELGE_REF' => 987, 'USER_ACT' => 'Değişti   '], ['REF' => 402, 'BELGE_REF' => 990, 'USER_ACT' => 'Eklendi   '],
    ['REF' => 403, 'BELGE_REF' => 988, 'USER_ACT' => 'Silindi   ']]);
$sahteSaat += 60;
$t = $ajan->tur();
ok('artımlı: yalnız GUNCE\'deki 3 belge yeniden okunur (tam okuma YOK)', ($t['ozet']['alis'] ?? '') === 'artimli 3' && $ak->tamOkuma === 1, json_encode($t['ozet']));
ok('artımlı: satır + başlık güncellendi, yeni iade faturası geldi', (float)$tek('SELECT miktar FROM sebo_alis_fatura_detaylari WHERE sebo_ref = 1430') === 8500.0
    && (int)$tek('SELECT iade FROM sebo_alis_faturalari WHERE sebo_ref = 990') === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_alis_fatura_detaylari WHERE belge_ref = 987') === 2);
ok('artımlı: SEBO\'da silinen fatura SİLİNMEZ, silindi=1; satırı korunur; nokta 403', (int)$tek('SELECT silindi FROM sebo_alis_faturalari WHERE sebo_ref = 988') === 1
    && (int)$tek('SELECT COUNT(*) FROM sebo_alis_fatura_detaylari WHERE belge_ref = 988') === 1 && sebo_alis_gunce_konum($db) === 403);
// Yarıda kesilme: ilerleme noktası ilerlemez
$ak->bas[990]['ACIKLAMA'] = 'DEĞİŞTİ';
$ak->gunce[] = ['REF' => 404, 'BELGE_REF' => 990, 'USER_ACT' => 'Değişti   '];
$kesik = true;
$sahteSaat += 60;
$hata = null;
try { $ajan->tur(); } catch (Throwable $e) { $hata = $e; }
ok('yarıda kesilen tur: hata yükselir, nokta İLERLEMEZ (403)', $hata !== null && sebo_alis_gunce_konum($db) === 403 && (string)$tek('SELECT aciklama FROM sebo_alis_faturalari WHERE sebo_ref = 990') === '2382');
$kesik = false;
$sahteSaat += 60;
$t = $ajan->tur();
ok('sonraki tur aynı partiyi yeniden okur: nokta 404', ($t['ozet']['alis'] ?? '') === 'artimli 1' && (string)$tek('SELECT aciklama FROM sebo_alis_faturalari WHERE sebo_ref = 990') === 'DEĞİŞTİ'
    && sebo_alis_gunce_konum($db) === 404, json_encode($t['ozet']));
ok('ajan durumu: alış konumu nabızla bildirildi (beyaz liste)', (function () use ($ajan, $tek, &$sahteSaat): bool { $sahteSaat += 60; $ajan->tur(); return str_contains((string)$tek('SELECT ajan_durum FROM sebo_kopru WHERE id = 1'), '"alis_gunce":404'); })());

$istek = static function (array $veri) use ($db, $anahtar): array {
    $sayac = (int)$db->query('SELECT son_sayac FROM sebo_kopru WHERE id = 1')->fetchColumn() + 1;
    $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    return sebo_kopru_istek($db, ['x-sebo-zaman' => (string)time(), 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => sebo_kopru_imza($anahtar, time(), $sayac, $govde)], $govde, time(), '127.0.0.1');
};
$once = (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari WHERE silindi = 1');
$r = $istek(['islem' => 'alis_tam_bitti', 'tam_kimlik' => 'Tsahte00002', 'gunce_ref' => 404, 'okunan' => 2]);
ok('tam_bitti güvenliği: okunan sayı tutmazsa 422, hiçbir fatura silindi işaretlenmez', $r['kod'] === 422 && (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari WHERE silindi = 1') === $once);
$bozuk = static fn(array $deg): int => $istek(['islem' => 'alis', 'satirlar' => [array_merge(['ref' => 70000, 'tarih' => '2026-12-01', 'detay' => []], $deg)]])['kod'];
ok('doğrulama: bozuk ref / tarih / vade / sayı / detay 422, hiçbir şey yazılmaz', $bozuk(['ref' => 0]) === 422 && $bozuk(['tarih' => '2026-13-40']) === 422 && $bozuk(['vade' => '2026-02-30']) === 422
    && $bozuk(['net_toplam' => 'abc']) === 422 && $bozuk(['detay' => 'x']) === 422 && $bozuk(['detay' => [['ref' => -1]]]) === 422
    && $bozuk(['detay' => [['ref' => 5, 'fiyat' => '1,5']]]) === 422 && $bozuk(['detay' => array_fill(0, SEBO_ALIS_DETAY_AZAMI + 1, ['ref' => 1])]) === 422
    && (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari WHERE sebo_ref = 70000') === 0);
ok('alis_sil: SEBO\'da olmayan ref listesi silindi=1 işaretler', $istek(['islem' => 'alis_sil', 'refler' => [990]])['kod'] === 200 && (int)$tek('SELECT silindi FROM sebo_alis_faturalari WHERE sebo_ref = 990') === 1);
$sql('UPDATE sebo_alis_faturalari SET silindi = 0 WHERE sebo_ref = 990');
ok('aynı içerik yeniden gelirse "aynı" sayılır (yazılmaz)', ($istek(['islem' => 'alis', 'satirlar' => ajan_alis_satirlari([$ak->bas[987]], [$ak->det[0], $ak->det[1]])])['yanit']['ayni'] ?? -1) === 1);

echo "\n=== 2b. Sonradan okunan alanlar (v751; ajan 1.31.0) ===\n";
$oku = static fn(string $k, int $ref = 987, string $t = 'sebo_alis_faturalari') => $tek("SELECT $k FROM $t WHERE sebo_ref = ?", [$ref]);
$gonder = static fn(array $bas, array $det): array => $istek(['islem' => 'alis', 'satirlar' => ajan_alis_satirlari([$bas], $det)])['yanit'];
$bas987 = $ak->bas[987]; $det987 = [$ak->det[0], $ak->det[1]];
ok('eski köprü (alanı göndermiyor): kolonlar boş kalır', $oku('plaka') === null && $oku('navlun') === null && $oku('kar_orani', 1430, 'sebo_alis_fatura_detaylari') === null);
$ozet = $oku('ozet_hash');
$ekB = ['PLAKA' => ' 34 AB 123 ', 'SOFOR' => 'ÖRNEK ŞOFÖR', 'SOFOR_TC' => '11111111111', 'NAVLUN' => '1250.5000', 'SIGORTA' => 0, 'PLASIYER_REF' => 4, 'HKS_BILDIRIM_TURU' => '195', 'TESLIM_KODU' => '', 'NOTLAR' => "BİR\nİKİ"];
$satirlar = ajan_alis_satirlari([$bas987 + $ekB], [$det987[0] + ['KAR_ORANI' => '12.50', 'A_KUNYE' => '1111'], $det987[1]]);
ok('ajan yalnız okuyabildiği alanı gönderir; şoförün TC\'sini hiç göndermez', $satirlar[0]['plaka'] === '34 AB 123' && !array_key_exists('seri', $satirlar[0]) && !array_key_exists('sofor_tc', $satirlar[0]) && !str_contains((string)json_encode($satirlar), '11111111111')
    && $satirlar[0]['detay'][0]['kar_orani'] === '12.50' && !array_key_exists('kar_orani', $satirlar[0]['detay'][1]));
$y1 = $gonder($bas987 + $ekB, [$det987[0] + ['KAR_ORANI' => '12.50', 'A_KUNYE' => '1111'], $det987[1]]);
ok('yeni köprü: aynı fatura ek alanıyla yeniden yazılır; boş gelen "okundu, boş" olur, gelmeyen boş kalır', ($y1['degisen'] ?? 0) === 1 && $oku('plaka') === '34 AB 123' && $oku('sofor') === 'ÖRNEK ŞOFÖR' && (float)$oku('navlun') === 1250.5 && (int)$oku('plasiyer_ref') === 4 && (int)$oku('hks_bildirim_turu') === 195
    && $oku('teslim_kodu') === '' && $oku('sigorta') !== null && (float)$oku('sigorta') === 0.0 && $oku('notlar') === "BİR\nİKİ" && $oku('seri') === null && $oku('ozet_hash') !== $ozet, json_encode($y1));
ok('satırın ek alanı kendi satırına yazılır', (float)$oku('kar_orani', 1430, 'sebo_alis_fatura_detaylari') === 12.5 && $oku('a_kunye', 1430, 'sebo_alis_fatura_detaylari') === '1111' && $oku('kar_orani', 1431, 'sebo_alis_fatura_detaylari') === null);
ok('aynı içerik ikinci kez gelirse yazılmaz', ($gonder($bas987 + $ekB, [$det987[0] + ['KAR_ORANI' => '12.50', 'A_KUNYE' => '1111'], $det987[1]])['ayni'] ?? 0) === 1);
$gonder(['ACIKLAMA' => 'YENİ'] + $bas987, $det987);
ok('alan bir turda okunamazsa kayıtlı değer korunur (başlık ve satır)', $oku('aciklama') === 'YENİ' && $oku('plaka') === '34 AB 123' && $oku('a_kunye', 1430, 'sebo_alis_fatura_detaylari') === '1111');
$bz = ajan_alis_satirlari([['ACIKLAMA' => 'BOZUK'] + $bas987], $det987); $bz[0] += ['navlun' => 'abc', 'plasiyer_ref' => 'x', 'plaka' => '06 CD 456', 'sofor_tc' => '1', 'iptal_sebebi' => 'y'];
$by = $istek(['islem' => 'alis', 'satirlar' => $bz]);
ok('bozuk ek değer faturayı durdurmaz: o alan atlanır, diğerleri yazılır; tanınmayan alan alınmaz', $by['kod'] === 200 && $oku('aciklama') === 'BOZUK' && $oku('plaka') === '06 CD 456' && (float)$oku('navlun') === 1250.5 && (int)$oku('plasiyer_ref') === 4);
ok('site doğrulaması: uzun metin kolon boyuna kırpılır ya da atlanır', mb_strlen((string)(sebo_alis_ek_normal(['plaka' => str_repeat('A', 60)], ['plaka' => 'VARCHAR(20) NULL'])['plaka'] ?? '')) <= 20);
$bs = $istek(['islem' => 'satis', 'satirlar' => [['ref' => 72000] + $satirlar[0]]]);
ok('v756: satış faturası ek alanıyla yazılır (plaka, navlun, not; satırda K.O % ve künye); alış aynasına dokunmaz', $bs['kod'] === 200 && ($sr = $db->query('SELECT plaka, navlun, plasiyer_ref, seri FROM sebo_satis_faturalari WHERE sebo_ref = 72000')->fetch(PDO::FETCH_ASSOC)) && $sr['plaka'] === '34 AB 123' && (float)$sr['navlun'] === 1250.5 && (int)$sr['plasiyer_ref'] === 4 && $sr['seri'] === null
    && (int)$tek("SELECT COUNT(*) FROM sebo_satis_fatura_detaylari WHERE belge_ref = 72000 AND kar_orani = 12.5 AND a_kunye = '1111'") === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari WHERE sebo_ref = 72000') === 0, json_encode([$bs, $sr ?? null]));
$sql('DELETE FROM sebo_satis_faturalari WHERE sebo_ref = 72000'); $sql('DELETE FROM sebo_satis_fatura_detaylari WHERE belge_ref = 72000');
$gonder($bas987 + $ekB, [$det987[0] + ['KAR_ORANI' => '12.50', 'A_KUNYE' => '1111'], $det987[1]]);
ok('stok giriş fişi ek alan taşısa da kaydedilir, alanlar yok sayılır', $istek(['islem' => 'stok_giris', 'satirlar' => [['ref' => 71000] + $satirlar[0]]])['kod'] === 200 && (int)$tek('SELECT COUNT(*) FROM sebo_stok_giris_fisleri WHERE sebo_ref = 71000') === 1);
$sql('DELETE FROM sebo_stok_giris_fisleri WHERE sebo_ref = 71000'); $sql('DELETE FROM sebo_stok_giris_detaylari WHERE belge_ref = 71000');
$gonder($bas987, $det987);
$ad = static fn(string $v): array => sebo_kopru_ajan_durum_temizle(['alis_okunmayan' => $v]);
ok('nabız: okunmayan kolonların yalnız adı alınır; başka metin (değer, işaret) atılır', ($ad('ALISFATURASI: X_NO, Y | ALISFATURADETAY: -')['alis_okunmayan'] ?? '') !== '' && !isset($ad('<b>x</b>')['alis_okunmayan']) && !isset($ad('ad soyad')['alis_okunmayan']));

echo "\n=== 3. Denetim (SEBO toplam kuralları) ===\n";
$y = sebo_alis_detay($db, 987);
$bad = array_values(array_filter($y['denetim'], fn($d) => !$d['ok']));
ok('987: tüm kurallar ✓ (satır toplamları, ara toplam, matrah, net, fatura toplamı, satır brüt + KDV)', $bad === [] && count($y['denetim']) === 12, json_encode($bad, JSON_UNESCAPED_UNICODE));
ok('988 (indirimli, %20 KDV): tüm kurallar ✓', array_filter(sebo_alis_detay($db, 988)['denetim'], fn($d) => !$d['ok']) === []);
$b = $y['baslik']; $s = $y['satirlar'];
$b['kdv_toplami'] = (float)$b['kdv_toplami'] + 1;
$s[0]['burut_tutar'] = (float)$s[0]['burut_tutar'] + 5;
$adlar = array_column(array_filter(sebo_alis_denetim($b, $s), fn($d) => !$d['ok']), 'ad');
ok('bozuk KDV başlığı + satır brüt farkı ✗ olarak yakalanır', in_array('KDV = satır toplamı', $adlar, true) && in_array('Satırda Brüt = Miktar × Fiyat', $adlar, true)
    && in_array('Net = Matrah + KDV', $adlar, true), json_encode($adlar, JSON_UNESCAPED_UNICODE));
$tb = array_merge($y['baslik'], ['kdv_tev_toplami' => '100', 'net_toplam' => (float)$y['baslik']['net_toplam'] - 100, 'fatura_toplami' => (float)$y['baslik']['net_toplam'] - 100]);
$net = array_values(array_filter(sebo_alis_denetim($tb, $y['satirlar']), fn($d) => str_starts_with($d['ad'], 'Net = Matrah')))[0];
ok('tevkifatlı fatura: Net = Matrah + KDV − tevkifat da kabul edilir', $net['ok'] === true && str_contains($net['ad'], 'tevkifat'));
ok('iptal faturada denetim yok (SEBO satırları siler); olmayan ref null', sebo_alis_detay($db, 989)['denetim'] === [] && sebo_alis_detay($db, 77777) === null);
ok('F.Tipi adı: 1 KAĞIT · 2 E-FATURA · bilinmeyen TİP n · boş', sebo_alis_tip_ad(1) === 'KAĞIT' && sebo_alis_tip_ad('2') === 'E-FATURA' && sebo_alis_tip_ad(7) === 'TİP 7' && sebo_alis_tip_ad(null) === '');

echo "\n=== 4. Liste ===\n";
$l = sebo_alis_liste($db, sebo_alis_suzgec([]));
$f987 = (float)$tek('SELECT fatura_toplami FROM sebo_alis_faturalari WHERE sebo_ref = 987');
$f990 = (float)$tek('SELECT fatura_toplami FROM sebo_alis_faturalari WHERE sebo_ref = 990');
ok('liste: varsayılan son 30 gün; iptal + silinen toplam DIŞI; iade sayılır', $l['adet_baslik'] === 3 && $l['toplam']['fatura'] === 2 && $l['toplam']['iade'] === 1
    && abs($l['toplam']['fatura_toplami'] - ($f987 + $f990)) < 0.01, json_encode($l['toplam']));
ok('liste: silinenler kutusuyla SEBO\'da silinen de listelenir', sebo_alis_liste($db, sebo_alis_suzgec(['silinen' => '1']))['adet_baslik'] === 4);
ok('liste: belge no / cari (ad + kod) / tip süzgeci', sebo_alis_liste($db, sebo_alis_suzgec(['belge' => '630']))['adet_baslik'] === 1
    && sebo_alis_liste($db, sebo_alis_suzgec(['cari' => 'ÖRNEK TEDARİKÇİ']))['adet_baslik'] === 3 && sebo_alis_liste($db, sebo_alis_suzgec(['cari' => 'T066']))['adet_baslik'] === 3
    && sebo_alis_liste($db, sebo_alis_suzgec(['tip' => '2', 'silinen' => '1']))['adet_baslik'] === 1 && sebo_alis_liste($db, sebo_alis_suzgec(['tip' => 'x']))['adet_baslik'] === 3);
ok('cari süzgecinde % ve _ joker DEĞİL', sebo_alis_liste($db, sebo_alis_suzgec(['cari' => '%']))['adet_baslik'] === 0 && sebo_alis_liste($db, sebo_alis_suzgec(['cari' => '_']))['adet_baslik'] === 0);
ok('eski tarih aralığında fatura yok', sebo_alis_liste($db, sebo_alis_suzgec(['bas' => '2020-01-01', 'bit' => '2020-01-31']))['adet_baslik'] === 0);

echo "\n=== 5. Yetki kapıları + ekran ===\n";
sebo_esleme_kaydet($db, 'cari', '66', $yerelCari, true, '', 1);
$sayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'sebo_alis_faturalari.php']);
$r = $sayfa(['admin' => true]);
ok('yönetici: liste açılır; belge 630 bağlantısı, Kodu + Ünvanı + eşleşen kart, F.Tipi, İade rozeti', $r['hata'] === null && str_contains($r['govde'], 'sebo_alis_faturalari.php?ref=987')
    && str_contains($r['govde'], '>T066<') && str_contains($r['govde'], '↳ ÖRNEK TEDARİKÇİ') && str_contains($r['govde'], '>KAĞIT<') && str_contains($r['govde'], '>İade<')
    && str_contains($r['govde'], 'Ödenecek Toplam') && str_contains($r['govde'], 'SEBO Eşleme →') && str_contains($r['govde'], 'tablo-kart'), (string)$r['hata']);
$r = $sayfa(['admin' => true, 'get' => ['ref' => '987']]);
ok('yönetici: ayrıntı — satırlar (stok, KG tam sayı, birim), tutarlılık ✓, depo/şube', $r['hata'] === null && str_contains($r['govde'], 'Satırlar (2)') && str_contains($r['govde'], 'AYVA DÖKME')
    && str_contains($r['govde'], '>8500<') && str_contains($r['govde'], '>ADET<') && str_contains($r['govde'], '✓ Matrah = Ara toplam + Rüsum') && !str_contains($r['govde'], '✗')
    && str_contains($r['govde'], 'ANA DEPO') && str_contains($r['govde'], 'Belge ödemesi'), (string)$r['hata']);
ok('sayfada yazma yok: form POST / düzenle / sil yok', !preg_match('/method="post"/i', $r['govde']) && !str_contains($r['govde'], 'Sil<'));
$r = $sayfa(['admin' => true, 'get' => ['ref' => '989']]);
ok('iptal fatura ayrıntısı: satırların SEBO\'da silindiği söylenir', $r['hata'] === null && str_contains($r['govde'], 'İptal edilen belgenin satırları SEBO\'da silinir'));
$r = $sayfa(['admin' => true, 'get' => ['ref' => '55555']]);
ok('olmayan kayıt: "aynada yok" mesajı', $r['hata'] === null && str_contains($r['govde'], 'Bu SEBO kaydı aynada yok'));
$ilgisiz = ['records.read', 'records.write', 'users.admin', 'reports.export', 'muhasebe.palet_fisleri.read', 'muhasebe.cari.read', 'muhasebe.fatura.read', 'muhasebe.alis_faturalari.read',
    'muhasebe.sebo_esleme.read', 'muhasebe.sebo_palet_fisleri.read', 'muhasebe.sebo_yukleme_fisleri.read', 'muhasebe.sebo_ihracat_faturalari.read', 'muhasebe.sebo_fatura_hazirla.read',
    'muhasebe.sebo_izleme.read', 'siparis.read', 'ui.sebo.fatura_maliyet'];
ok('ilgisiz izinli rol (SEBO aynaları, Alış Faturaları, users.admin …): sayfa KAPALI', $yasak($sayfa(['admin' => false, 'perms' => $ilgisiz])));
$r = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_alis_faturalari.read'], 'get' => ['ref' => '987']]);
ok('yalnız muhasebe.sebo_alis_faturalari.read: ayrıntı açılır', $r['hata'] === null && str_contains($r['govde'], 'Satırlar (2)'), (string)$r['hata']);
$r = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_alis_faturalari.read']]);
ok('yalnız Gör: liste açılır, SEBO Eşleme bağlantısı yok', $r['hata'] === null && str_contains($r['govde'], 'sebo_alis_faturalari.php?ref=987') && !str_contains($r['govde'], 'SEBO Eşleme →'));
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.sebo_ihracat_faturalari.read', 'muhasebe.fatura.read', 'muhasebe.alis_faturalari.read']);
ok('varsayılan KAPALI: eski izinlerden türetilmez, tohumda yok; katalogda yalnız Gör', !array_filter($genis, fn($p) => str_contains($p, 'sebo_alis'))
    && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), "'muhasebe.sebo_alis") && isset(muhasebe_rol_katalog()['muhasebe.sebo_alis_faturalari.read'])
    && !isset(muhasebe_rol_katalog()['muhasebe.sebo_alis_faturalari.edit']));
ok('menü: SEBO grubunda SEBO Alış Faturaları (Fatura Hazırlama\'nın hemen ardından)', (function (): bool {
    $s = array_keys(nav_muhasebe_gruplari()['sebo'][2]);
    $i = array_search('sebo_fatura_hazirla.php', $s, true);
    return $i !== false && ($s[$i + 1] ?? '') === 'sebo_alis_faturalari.php';
})());
ok('3B ana sayfa ikonu var', is_file($ROOT . '/assets/nav-icons/3d/sebo_alis_faturalari.png'));

echo "\n=== 6. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['sebo_alis_faturalari.php', 'config/sebo_alis_core.php'] as $f) {
    ok("$f: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($f)));
}
ok('okuyucu: şoförün TC\'si hiçbir sorguda yok; ek kolonlar yalnız alış ve satış faturasında, ortak listede değil', !preg_match('/SOFOR_TC/', json_encode([SEBO_ALIS_EK_BASLIK, SEBO_ALIS_EK_DETAY]) . SEBO_ALIS_BASLIK_KOLON) && substr_count($kod('config/sebo_firebird.php'), 'SOFOR_TC') === 1
    && preg_match_all('/, .ALIS[A-Z]+., SEBO_ALIS_EK_/', $kod('config/sebo_firebird.php')) === 3 && preg_match_all('/, .SATIS[A-Z]+., SEBO_ALIS_EK_/', $kod('config/sebo_firebird.php')) === 3 && array_map('strtolower', array_keys(SEBO_ALIS_EK_DETAY)) === array_keys(sebo_alis_ek_kolonlar()['sebo_alis_fatura_detaylari'])
    && array_diff(array_map('strtolower', array_keys(SEBO_ALIS_EK_BASLIK)), array_keys(sebo_alis_ek_kolonlar()['sebo_alis_faturalari'])) === []);
/** Gerçek okuyucu, Firebird yerine bellekteki SQLite'a bağlanır: hangi kolon varsa o okunur. */
$okuyucu = static function (array $basKol, array $detKol) use ($abas, $adet): array {
    $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_CASE => PDO::CASE_UPPER]);
    preg_match_all('/F\.([A-Z0-9_]+)/', SEBO_ALIS_BASLIK_KOLON, $fb); preg_match_all('/\bD\.([A-Z0-9_]+)/', SEBO_ALIS_DETAY_KOLON, $fd);
    $tab = ['ALISFATURASI' => array_unique(array_merge($fb[1], array_keys($basKol))), 'ALISFATURADETAY' => array_unique(array_merge($fd[1], array_keys($detKol)))];
    foreach ($tab as $t => $k) $p->exec("CREATE TABLE $t (" . implode(',', $k) . ')');
    $p->exec('CREATE TABLE BIRIMLER (REF, KODU, ADI)');
    $koy = static function (string $t, array $v) use ($p): void { $p->prepare("INSERT INTO $t (" . implode(',', array_keys($v)) . ') VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')')->execute(array_values($v)); };
    $koy('ALISFATURASI', ['REF' => 5, 'BELGE_NO' => 50] + $basKol); $koy('ALISFATURADETAY', ['REF' => 51, 'BELGE_REF' => 5, 'SATIR_NO' => 1] + $detKol);
    $o = new SeboPdoOkuyucu(['kaynak_charset' => '']);
    (new ReflectionProperty($o, 'pdo'))->setValue($o, $p);
    (new ReflectionProperty($o, 'kolonOnbellek'))->setValue($o, array_map(static fn(array $k): array => array_map(static fn(string $a): array => ['ad' => $a, 'tip' => 'VARCHAR', 'charset' => null, 'bos_olabilir' => true], array_values($k)), $tab));
    return [$o, $p];
};
[$o, $p] = $okuyucu(['PLAKA' => '34 AB 123  ', 'NAVLUN' => null, 'SOFOR_TC' => '11111111111', 'BELGE_SERI' => 'AB', 'NOTLAR' => 'UZUN NOT', 'SOFOR' => null, 'YENI_ALAN' => 'x'], ['KAR_ORANI' => 5, 'ALIS_KUNYE' => '99']);
$b = $o->alisBasliklarRef([5])[0]; $x = $o->alisDetaylar([5])[0];
ok('gerçek okuyucu: tabloda olan kolonu okur, başka adla duranı bulur (BELGE_SERI, ALIS_KUNYE); olmayanı hiç koymaz', trim((string)$b['PLAKA']) === '34 AB 123' && $b['SERI'] === 'AB' && $b['NOTLAR'] === 'UZUN NOT' && !array_key_exists('SIGORTA', $b) && !array_key_exists('SOFOR_TC', $b)
    && (float)$x['KAR_ORANI'] === 5.0 && $x['A_KUNYE'] === '99' && !array_key_exists('S_KUNYE', $x), json_encode([$b, $x], JSON_UNESCAPED_UNICODE));
ok('gerçek okuyucu: SEBO\'da boş olan sayı 0, metin "" gelir ("okundu, boş")', $b['NAVLUN'] === 0 && $b['SOFOR'] === '');
ok('okunmayan kolon listesi yalnız ad taşır; TC kolonu ve okunanlar listede yok', $o->alisOkunmayanKolonlar() === 'ALISFATURASI: YENI_ALAN | ALISFATURADETAY: -' && isset($ad($o->alisOkunmayanKolonlar())['alis_okunmayan']), $o->alisOkunmayanKolonlar());
$p->exec('CREATE TABLE SATISFATURASI AS SELECT * FROM ALISFATURASI'); $p->exec('CREATE TABLE SATISFATURADETAY AS SELECT * FROM ALISFATURADETAY');
$kb = new ReflectionProperty($o, 'kolonOnbellek'); $kv = $kb->getValue($o); $kb->setValue($o, $kv + ['SATISFATURASI' => $kv['ALISFATURASI'], 'SATISFATURADETAY' => $kv['ALISFATURADETAY']]);
$sb = $o->satisBasliklarRef([5])[0]; $sx = $o->satisDetaylar([5])[0];
ok('v756: gerçek okuyucu satış faturasında da aynı ek alanları okur; TC yok', trim((string)$sb['PLAKA']) === '34 AB 123' && $sb['NOTLAR'] === 'UZUN NOT' && $sb['SERI'] === 'AB' && !array_key_exists('SOFOR_TC', $sb) && (float)$sx['KAR_ORANI'] === 5.0 && $sx['A_KUNYE'] === '99', json_encode([$sb, $sx], JSON_UNESCAPED_UNICODE));
$kb->setValue($o, $kv);
(new ReflectionProperty($o, 'kolonOnbellek'))->setValue($o, array_map(static fn(array $k): array => array_merge($k, [['ad' => 'TESLIM_YERI', 'tip' => 'VARCHAR', 'charset' => null, 'bos_olabilir' => true]]), (new ReflectionProperty($o, 'kolonOnbellek'))->getValue($o)));
$b = $o->alisBasliklarRef([5]);
ok('ek alan sorgusu düşerse fatura yine okunur, ek alan anahtarı konmaz', count($b) === 1 && (int)$b[0]['BELGE_NO'] === 50 && !array_key_exists('PLAKA', $b[0]));
ok('ortak kolon listesinde şoför / plaka / TC / not / NOTLAR yok; GUNCE tipi parametreyle (AF)', !preg_match('/SOFOR|PLAKA|NOTLAR|NAKLIYATCI/', SEBO_ALIS_BASLIK_KOLON . SEBO_ALIS_DETAY_KOLON)
    && SEBO_ALIS_GUNCE_TIPI === 'AF' && str_contains($kod('config/sebo_firebird.php'), '[SEBO_ALIS_GUNCE_TIPI, max(0, $sonra)]'));
foreach (['baslik' => 'SELECT ' . SEBO_ALIS_BASLIK_KOLON . ' FROM ALISFATURASI F WHERE F.REF > ?', 'detay' => 'SELECT ' . SEBO_ALIS_DETAY_KOLON . ' FROM ALISFATURADETAY D WHERE D.BELGE_REF IN (?)',
          'gunce' => 'SELECT FIRST 5 REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = ? AND REF > ?'] as $ad => $q) {
    try { SeboSqlBekcisi::dogrula($q); $__ok = true; } catch (SeboHata) { $__ok = false; }
    ok("bekçi: alış $ad sorgusunu kabul eder (BIRIMLER alt sorgusu dahil beyaz listede)", $__ok);
}
try { SeboSqlBekcisi::dogrula('UPDATE ALISFATURASI SET ACIKLAMA = ? WHERE REF = ?'); $__ok = false; } catch (SeboHata) { $__ok = true; }
ok('bekçi: ALISFATURASI\'na yazma sorgusunu reddeder', $__ok);
ok('ajan sürümü 1.36.0 (alış faturası ek alanları)', SEBO_AJAN_SURUM === '1.36.0');

siparis_test_bitir();
