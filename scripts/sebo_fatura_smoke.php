<?php
// =========================================================
// scripts/sebo_fatura_smoke.php — SEBO İHRACAT FATURASI + MALİYET aynası testi (Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (3 tablo, migrate kartı) · 2 ajan uçtan uca (sahte SEBO fatura kaynağı: tam okuma, maliyet + satır, artımlı GUNCE 'İF',
//   yarıda kesilme, SEBO'da silinme, tam_bitti sayım güvenliği, doğrulama) · 3 denetim (SEBO toplam kuralları, gerçek SEBO
//   anomalisi ✗, yükleme bağı) · 4 liste/toplam (döviz ayrı, maliyet + TL tutar tek) · 5 yetki kapıları (yönetici açık ·
//   ilgisiz izinli rol kapalı · yalnız yeni anahtarlı rol açık · maliyet içerik anahtarı ayrı, varsayılan kapalı) · 6 statik.
//   Gerçek SEBO kopyasıyla doğrulama (2026-12-14): 468 fatura / 877 satır; ✗ yalnız SEBO'daki 5 maliyet anomalisi.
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
ok('kurulum öncesi sebo_fatura_hazir false', !sebo_fatura_hazir($db));
$r = sebo_kopru_migrate($db);
ok('migrate: 3 fatura ayna tablosu oluşturuldu', count(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu' && str_starts_with($x['tablo'], 'sebo_ihracat_fatura'))) === 3, json_encode(array_column($r, 'tablo')));
ok('sebo_fatura_hazir true; DDL ALTER / FOREIGN KEY / DROP yok', sebo_fatura_hazir($db) && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_fatura_tablolar())));
ok('migrate.php kartı fatura aynasını gösterir', str_contains((string)file_get_contents($ROOT . '/migrate.php'), 'sebo_fatura_hazir($pdo)'));
$anahtar = sebo_kopru_anahtar_uret($db, 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
// SEBO kartları (kart çözümü için): cari 90, stok 5 (ürün), 41 (kasa), 60 (nakliye hizmeti), ambalaj 7, palet 2
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('M090', 'ÖRNEK İHRACAT MÜŞTERİSİ', 'musteri', 1)");
$yerelCari = (int)$db->lastInsertId();

echo "\n=== 2. Ajan uçtan uca (sahte SEBO fatura kaynağı) ===\n";
final class SahteFatura implements SeboKartKaynagi, SeboFaturaKaynagi
{
    public array $kart = [];
    public array $bas = [];
    public array $det = [];
    public array $mal = [];
    public array $gunce = [];
    public int $tamOkuma = 0;
    public function kartHam(string $tur): array { return $this->kart[$tur] ?? []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->gunce ? max(array_column($this->gunce, 'REF')) : 0; }
    public function faturaGunce(int $sonra, int $limit): array
    {
        $o = array_values(array_filter($this->gunce, static fn(array $g): bool => $g['REF'] > $sonra));
        usort($o, static fn(array $a, array $b): int => $a['REF'] <=> $b['REF']);
        return array_slice($o, 0, $limit);
    }
    public function faturaBasliklarAralik(int $sonra, int $limit): array
    {
        if ($sonra === 0) $this->tamOkuma++;
        ksort($this->bas);
        return array_slice(array_values(array_filter($this->bas, static fn(array $b): bool => $b['REF'] > $sonra)), 0, $limit);
    }
    public function faturaBasliklarRef(array $refler): array
    {
        $o = [];
        foreach ($refler as $r) if (isset($this->bas[$r])) $o[] = $this->bas[$r];
        return $o;
    }
    public function faturaDetaylar(array $b): array { return array_values(array_filter($this->det, static fn(array $d): bool => in_array((int)$d['BAG'], $b, true))); }
    public function faturaMaliyetler(array $b): array { return array_values(array_filter($this->mal, static fn(array $d): bool => in_array((int)$d['BAG'], $b, true))); }
}
$bugun = date('Y-m-d');
$fk = new SahteFatura();
$fk->kart = [
    'cari' => [['REF' => 90, 'KODU' => 'M090', 'ADI' => 'ÖRNEK İHRACAT MÜŞTERİSİ', 'TIP_REF' => 1, 'PASIF' => 0]],
    'stok' => [['REF' => 5, 'KODU' => 'AYVA', 'ADI' => 'AYVA K-7 İHRACAT', 'TIP_REF' => 1, 'PASIF' => 0], ['REF' => 41, 'KODU' => 'KASA', 'ADI' => 'PLASTİK KASA 30X50', 'TIP_REF' => 2, 'PASIF' => 0],
               ['REF' => 60, 'KODU' => 'NAK', 'ADI' => 'NAKLİYE', 'TIP_REF' => 3, 'PASIF' => 0]],
    'ambalaj' => [['REF' => 7, 'ADI' => '11-12 AYAK PLASTİK KASA', 'AGIRLIK' => '0.5', 'PASIF' => 0]],
    'palet' => [['REF' => 2, 'ADI' => '100X120 PALET', 'AGIRLIK' => '18.00', 'PASIF' => 0]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']],
];
$fbas = static fn(int $ref, int $belge, array $v, string $act = 'Eklendi   ', int $dov = 1, string $dk = 'TL  ', string $kur = '1.0000', string $kdvOran = '1') => [
    'REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $belge, 'FATURA_NO' => 0, 'CARI_REF' => 90, 'PALET' => $v['palet'], 'ADET' => $v['adet'], 'DARALI' => $v['darali'],
    'DARA' => $v['dara'], 'SAFI' => $v['safi'], 'FIRE' => $v['fire'], 'NET' => $v['safi'] - $v['fire'], 'TUTAR' => $v['tutar'], 'MALIYET_TUTAR' => $v['maliyet'],
    'DOV_REF' => $dov, 'DOV_KODU' => $dk, 'DOV_KURU' => $kur, 'GONDERIM_SEKLI' => 1, 'TESLIM_KODU' => 'YOK', 'TESLIM_YERI' => 'TİFLİS    ', 'CIKIS_YERI' => 'SARP      ',
    'ACIKLAMA' => 'ÖRNEK AÇIKLAMA' . str_repeat(' ', 30), 'SUBE_REF' => 1, 'AVANS' => '0.0000', 'GCB_NO' => '', 'GONDERICI' => 'GÜRCİSTAN', 'TAKIP_NO' => '61-286 PARTİ',
    'KDV_ORANI' => $kdvOran, 'KDV_TUTARI' => round($v['tutar'] * (float)$kdvOran / 100, 2), 'USER_NAME' => 'SEBOKUL1  ', 'USER_ACT' => $act, 'USER_TIME' => $bugun . ' 20:57:00'];
$fdet = static fn(int $ref, int $bag, int $no, array $v, int $yuk = 508) => ['REF' => $ref, 'BAG' => $bag, 'SATIR_NO' => $no, 'STOK_REF' => 5, 'AMBALAJ_REF' => 7,
    'PALET' => $v[0], 'ADET' => $v[1], 'DARALI' => $v[2], 'DARA' => $v[3], 'SAFI' => $v[2] - $v[3], 'FIRE' => $v[4], 'NET' => $v[2] - $v[3] - $v[4], 'FIYAT' => '60.0000',
    'TUTAR' => ($v[2] - $v[3] - $v[4]) * 60, 'MALIYET_FIYAT' => '44.1280', 'YUKLEME_REF' => $yuk];
$fmal = static fn(int $ref, int $bag, string $g, int $tanim, int $stok, int $urun, string $miktar, string $fiyat, string $tutar) => ['REF' => $ref, 'BAG' => $bag, 'GRUBU' => $g,
    'TANIM_REF' => $tanim, 'STOK_REF' => $stok, 'URUN_REF' => $urun, 'MIKTAR' => $miktar, 'FIYAT' => $fiyat, 'TUTAR' => $tutar, 'HESAPLANAN_FIYAT' => $fiyat];
// Fatura 605 (belge 513, TL, %1 KDV): 2 satır (palet 10 = her satır yüklemenin palet sayısı → başlık EN BÜYÜK, toplam değil), 4 maliyet satırı (A/B/C/D)
$fk->bas[605] = $fbas(605, 513, ['palet' => 10, 'adet' => 600, 'darali' => 2800, 'dara' => 300, 'safi' => 2500, 'fire' => 20, 'tutar' => 148800, 'maliyet' => '9365.0000']);
$fk->det = [$fdet(1600, 605, 1, [10, 288, 1309, 136, 10]), $fdet(1601, 605, 2, [10, 312, 1491, 164, 10])];
$fk->mal = [$fmal(9001, 605, 'A', 5, 5, 5, '2480', '3.0000', '7440.0000'), $fmal(9002, 605, 'B', 7, 41, 5, '600', '2.4000', '1440.0000'),
            $fmal(9003, 605, 'C', 2, 2, 5, '10', '18.5000', '185.0000'), $fmal(9004, 605, 'D', -1, 60, -1, '1', '300.0000', '300.0000')];
// Fatura 606 (belge 514, EUR): maliyet başlığı 0 ama maliyet satırı var (gerçek SEBO'daki 5 anomalinin benzeri) → ✗ beklenir
$fk->bas[606] = $fbas(606, 514, ['palet' => 4, 'adet' => 100, 'darali' => 600, 'dara' => 50, 'safi' => 550, 'fire' => 0, 'tutar' => 33000, 'maliyet' => '0.0000'], 'Değişti   ', 3, 'ECU', '50.0000', '0');
$fk->det[] = $fdet(1602, 606, 1, [4, 100, 600, 50, 0], 0);
$fk->mal[] = $fmal(9005, 606, 'A', 5, 5, 5, '550', '2.0000', '1100.0000');
// İptal fatura 607: SEBO satırları siler
$fk->bas[607] = $fbas(607, 515, ['palet' => 0, 'adet' => 0, 'darali' => 0, 'dara' => 0, 'safi' => 0, 'fire' => 0, 'tutar' => 0, 'maliyet' => '0'], 'İptal     ');
$fk->gunce = [['REF' => 300, 'BELGE_REF' => 607, 'USER_ACT' => 'İptal     ']];

$sahteSaat = (float)time();
$durum = sys_get_temp_dir() . '/sebo_ajan_fatura_' . getmypid() . '.json';
@unlink($durum);
register_shutdown_function(static fn() => @unlink($durum));
$kesik = false;
$govdeler = [];
$tasima = static function (string $govde, array $baslik) use ($db, &$sahteSaat, &$kesik, &$govdeler): array {
    if ($kesik && str_contains($govde, '"islem":"fatura"') && !str_contains($govde, '"satirlar":[]')) return ['kod' => 0, 'govde' => ''];
    $govdeler[] = $govde;
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, (int)$sahteSaat, '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$ajan = new KopruAjani($anahtar, $fk, $tasima, new AjanDurum($durum), static function () use (&$sahteSaat): float { return $sahteSaat; });
ok('kurulumda fatura ilerleme noktası yok (null); nabız fatura_hazir döner', sebo_fatura_gunce_konum($db) === null && sebo_kopru_nabiz($db, [], '10.0.0.5')['fatura_hazir'] === true);
$t = $ajan->tur();
ok('ilk tur: fatura tam okuma 3 başlık (palet/yükleme kaynağı yok → atlanır)', ($t['ozet']['fatura'] ?? '') === 'tam 3' && ($t['ozet']['palet'] ?? '') === 'kaynak_yok', json_encode($t['ozet']));
ok('ayna: 3 fatura + 3 satır + 5 maliyet; iptal bayrağı', (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE silindi = 0') === 3 && (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_detaylari') === 3
    && (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_maliyetleri') === 5 && (int)$tek('SELECT iptal FROM sebo_ihracat_faturalari WHERE sebo_ref = 607') === 1);
$a = $sql('SELECT * FROM sebo_ihracat_faturalari WHERE sebo_ref = 605')->fetch(PDO::FETCH_ASSOC);
ok('SEBO değeri olduğu gibi (yalnız kırpma): teslim yeri, açıklama, takip no, döviz kodu', $a['teslim_yeri'] === 'TİFLİS' && $a['aciklama'] === 'ÖRNEK AÇIKLAMA' && $a['takip_no'] === '61-286 PARTİ'
    && $a['dov_kodu'] === 'TL' && (float)$a['kdv_tutari'] === 1488.0 && $a['user_name'] === 'SEBOKUL1', json_encode($a, JSON_UNESCAPED_UNICODE));
ok('maliyet satırı grubu + ortak maliyetin ürünü -1 saklanır', $tek('SELECT grubu FROM sebo_ihracat_fatura_maliyetleri WHERE sebo_ref = 9004') === 'D' && (int)$tek('SELECT urun_ref FROM sebo_ihracat_fatura_maliyetleri WHERE sebo_ref = 9004') === -1);
ok('ilerleme noktası = tam okuma öncesi GUNCE sonu (300)', sebo_fatura_gunce_konum($db) === 300 && $tek("SELECT son_uzlastirma FROM sebo_sync_state WHERE kapsam = 'fatura'") !== null);
ok('ajan fatura sayfası küçük (100 fatura/istek; gerçek kopyada en büyük gövde ~1,5 MB < sınır)', SEBO_AJAN_FATURA_SAYFA === 100 && max(array_map('strlen', $govdeler)) < SEBO_KOPRU_GOVDE_AZAMI);

$sahteSaat += 60;
$t = $ajan->tur();
ok('değişiklik yok: yeni İF kaydı yok → gönderilmez, tam okuma yapılmaz', ($t['ozet']['fatura'] ?? '') === 'degisiklik_yok' && $fk->tamOkuma === 1, json_encode($t['ozet']));

// Artımlı: 605'in bir satırı değişti + maliyet satırı eklendi, yeni fatura 608, 606 SEBO'da silindi
$fk->det[0]['FIRE'] = 15; $fk->det[0]['NET'] = 1309 - 136 - 15;
$fk->bas[605]['FIRE'] = 25; $fk->bas[605]['NET'] = 2475; $fk->bas[605]['MALIYET_TUTAR'] = '9415.0000';
$fk->mal[] = $fmal(9006, 605, 'D', -1, 60, -1, '1', '50.0000', '50.0000');
$fk->bas[608] = $fbas(608, 516, ['palet' => 1, 'adet' => 10, 'darali' => 100, 'dara' => 10, 'safi' => 90, 'fire' => 0, 'tutar' => 5400, 'maliyet' => '0'], 'Eklendi   ');
$fk->det[] = $fdet(1603, 608, 1, [1, 10, 100, 10, 0], 0);
unset($fk->bas[606]);
$fk->det = array_values(array_filter($fk->det, static fn(array $d): bool => $d['BAG'] !== 606));
$fk->gunce = array_merge($fk->gunce, [['REF' => 301, 'BELGE_REF' => 605, 'USER_ACT' => 'Değişti   '], ['REF' => 302, 'BELGE_REF' => 608, 'USER_ACT' => 'Eklendi   '],
    ['REF' => 303, 'BELGE_REF' => 606, 'USER_ACT' => 'Silindi   ']]);
$sahteSaat += 60;
$t = $ajan->tur();
ok('artımlı: yalnız GUNCE\'deki 3 belge yeniden okunur (tam okuma YOK)', ($t['ozet']['fatura'] ?? '') === 'artimli 3' && $fk->tamOkuma === 1, json_encode($t['ozet']));
ok('artımlı: satır + başlık güncellendi, maliyet satırı eklendi, yeni fatura geldi', (float)$tek('SELECT fire FROM sebo_ihracat_fatura_detaylari WHERE sebo_ref = 1600') === 15.0
    && (float)$tek('SELECT net FROM sebo_ihracat_faturalari WHERE sebo_ref = 605') === 2475.0 && (float)$tek('SELECT maliyet_tutar FROM sebo_ihracat_faturalari WHERE sebo_ref = 605') === 9415.0 && (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = 605') === 5
    && (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE sebo_ref = 608 AND silindi = 0') === 1);
ok('artımlı: SEBO\'da silinen fatura SİLİNMEZ, silindi=1; nokta 303', (int)$tek('SELECT silindi FROM sebo_ihracat_faturalari WHERE sebo_ref = 606') === 1 && sebo_fatura_gunce_konum($db) === 303);
// Yarıda kesilme: ilerleme noktası ilerlemez
$fk->bas[608]['ACIKLAMA'] = 'DEĞİŞTİ';
$fk->gunce[] = ['REF' => 304, 'BELGE_REF' => 608, 'USER_ACT' => 'Değişti   '];
$kesik = true;
$sahteSaat += 60;
$hata = null;
try { $ajan->tur(); } catch (Throwable $e) { $hata = $e; }
ok('yarıda kesilen tur: hata yükselir, nokta İLERLEMEZ (303)', $hata !== null && sebo_fatura_gunce_konum($db) === 303 && (string)$tek('SELECT aciklama FROM sebo_ihracat_faturalari WHERE sebo_ref = 608') === 'ÖRNEK AÇIKLAMA');
$kesik = false;
$sahteSaat += 60;
$t = $ajan->tur();
ok('sonraki tur aynı partiyi yeniden okur: nokta 304', ($t['ozet']['fatura'] ?? '') === 'artimli 1' && (string)$tek('SELECT aciklama FROM sebo_ihracat_faturalari WHERE sebo_ref = 608') === 'DEĞİŞTİ'
    && sebo_fatura_gunce_konum($db) === 304, json_encode($t['ozet']));
ok('ajan durumu: fatura konumu nabızla bildirildi (beyaz liste)', (function () use ($ajan, $tek, &$sahteSaat): bool { $sahteSaat += 60; $ajan->tur(); return str_contains((string)$tek('SELECT ajan_durum FROM sebo_kopru WHERE id = 1'), '"fatura_gunce":304'); })());

$istek = static function (array $veri) use ($db, $anahtar): array {
    $sayac = (int)$db->query('SELECT son_sayac FROM sebo_kopru WHERE id = 1')->fetchColumn() + 1;
    $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    return sebo_kopru_istek($db, ['x-sebo-zaman' => (string)time(), 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => sebo_kopru_imza($anahtar, time(), $sayac, $govde)], $govde, time(), '127.0.0.1');
};
$once = (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE silindi = 1');
$r = $istek(['islem' => 'fatura_tam_bitti', 'tam_kimlik' => 'Tsahte00002', 'gunce_ref' => 304, 'okunan' => 2]);
ok('tam_bitti güvenliği: okunan sayı tutmazsa 422, hiçbir fatura silindi işaretlenmez', $r['kod'] === 422 && (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE silindi = 1') === $once);
$bozuk = static fn(array $deg): int => $istek(['islem' => 'fatura', 'satirlar' => [array_merge(['ref' => 70000, 'tarih' => '2026-12-01', 'detay' => [], 'maliyet' => []], $deg)]])['kod'];
ok('doğrulama: bozuk ref / tarih / sayı / maliyet grubu / maliyet listesi 422, hiçbir şey yazılmaz', $bozuk(['ref' => 0]) === 422 && $bozuk(['tarih' => '2026-13-40']) === 422 && $bozuk(['tutar' => 'abc']) === 422
    && $bozuk(['maliyet' => [['ref' => 1, 'grubu' => '1']]]) === 422 && $bozuk(['maliyet' => 'x']) === 422 && $bozuk(['maliyet' => array_fill(0, SEBO_FATURA_MALIYET_AZAMI + 1, ['ref' => 1])]) === 422
    && $bozuk(['detay' => [['ref' => -1]]]) === 422 && (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE sebo_ref = 70000') === 0);
ok('fatura_sil: SEBO\'da olmayan ref listesi silindi=1 işaretler', $istek(['islem' => 'fatura_sil', 'refler' => [608]])['kod'] === 200 && (int)$tek('SELECT silindi FROM sebo_ihracat_faturalari WHERE sebo_ref = 608') === 1);
$sql('UPDATE sebo_ihracat_faturalari SET silindi = 0 WHERE sebo_ref = 608');

// Ajan 1.30.0 ek alanları: eski ajan (anahtar yok) kayıtlı değeri silmez; yeni ajan yazar; bozuk palet metni alınmaz
ok('eski ajan: ek alan satırı yok, detayda bilinmiyor (null)', (int)$tek('SELECT COUNT(*) FROM sebo_fatura_ek') === 0 && sebo_fatura_detay($db, 605)['baslik']['net_tutar'] === null
    && sebo_fatura_detay($db, 605)['satirlar'][0]['palet_tanimlari'] === null);
$ekOnce = $fk->bas[605];
$fk->bas[605] += ['NET_TUTAR' => '148300.0000', 'MASRAF_TUTAR' => '500.0000', 'NOTLAR' => " Kantar fişi ekte\r\n2. satır ", 'PALET_REFLERI' => [1600 => '2;12074|2;12075|', 1601 => '']];
$fk->gunce[] = ['REF' => 305, 'BELGE_REF' => 605, 'USER_ACT' => 'Değişti   '];
$sahteSaat += 60;
$ajan->tur();
$ek5 = sebo_fatura_detay($db, 605);
ok('yeni ajan: Net tutar, Masraf, Notlar ve satırın palet tanımları aynaya yazılır', (float)$ek5['baslik']['net_tutar'] === 148300.0 && (float)$ek5['baslik']['masraf_tutar'] === 500.0
    && str_starts_with($ek5['baslik']['notlar'], 'Kantar fişi ekte') && str_ends_with($ek5['baslik']['notlar'], '2. satır')
    && $ek5['satirlar'][0]['palet_tanimlari'] === [2] && $ek5['satirlar'][1]['palet_tanimlari'] === [], json_encode([$ek5['baslik']['notlar'], array_column($ek5['satirlar'], 'palet_tanimlari')], JSON_UNESCAPED_UNICODE));
$lst5 = array_values(array_filter(sebo_fatura_liste($db, sebo_fatura_suzgec(['bas' => $bugun, 'bit' => $bugun]))['satirlar'], static fn(array $r): bool => (int)$r['sebo_ref'] === 605));
ok('liste: Masraf ve Net tutar gelir', (float)($lst5[0]['masraf_tutar'] ?? 0) === 500.0 && (float)($lst5[0]['net_tutar'] ?? 0) === 148300.0);
$fk->bas[605] = $ekOnce;
$fk->gunce[] = ['REF' => 306, 'BELGE_REF' => 605, 'USER_ACT' => 'Değişti   '];
$sahteSaat += 60;
$ajan->tur();
ok('okuyucu alanı okuyamadıysa (anahtar yok) kayıtlı değer korunur', (float)sebo_fatura_detay($db, 605)['baslik']['masraf_tutar'] === 500.0);

echo "\n=== 3. Denetim (SEBO toplam kuralları) ===\n";
// Araç yükleme aynasında 508 (belge 420) bu faturaya (605) bağlı
$sql("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, plaka, ftr_ref, iptal, silindi, ozet_hash, tam_kimlik) VALUES (508, ?, 420, '07CMJ664', 605, 0, 0, '', '')", [$bugun]);
$y = sebo_fatura_detay($db, 605);
$bad = array_values(array_filter($y['denetim'], fn($d) => !$d['ok']));
ok('605: tüm kurallar ✓ (palet = EN BÜYÜK satır paleti, toplam değil; net = safi − fire; KDV; maliyet toplamı)', $bad === [] && count($y['denetim']) >= 11, json_encode($bad, JSON_UNESCAPED_UNICODE));
ok('605: maliyet grupları A/B/C/D toplamı', (function () use ($y): bool {
    $g = sebo_fatura_maliyet_gruplari($y['maliyet']);
    return array_keys($g) === ['A', 'B', 'C', 'D'] && abs($g['D']['tutar'] - 350) < 0.001 && $g['B']['ad'] === 'Ambalaj malzemesi';
})());
$fk->bas[606] = $fbas(606, 514, ['palet' => 4, 'adet' => 100, 'darali' => 600, 'dara' => 50, 'safi' => 550, 'fire' => 0, 'tutar' => 33000, 'maliyet' => '0.0000'], 'Değişti   ', 3, 'ECU', '50.0000', '0');
$fk->det[] = $fdet(1602, 606, 1, [4, 100, 600, 50, 0], 0);
$fk->gunce[] = ['REF' => 307, 'BELGE_REF' => 606, 'USER_ACT' => 'Değişti   '];
$sahteSaat += 60;
$ajan->tur();
$y6 = sebo_fatura_detay($db, 606);
$bad6 = array_column(array_filter($y6['denetim'], fn($d) => !$d['ok']), 'ad');
ok('606 (gerçek SEBO anomalisinin benzeri): yalnız "Maliyet = maliyet satırları toplamı" ✗; geri gelen fatura silindi=0', $bad6 === ['Maliyet = maliyet satırları toplamı']
    && (int)$tek('SELECT silindi FROM sebo_ihracat_faturalari WHERE sebo_ref = 606') === 0, json_encode($bad6, JSON_UNESCAPED_UNICODE));
ok('maliyet kuralı yalnız maliyet yetkisiyle listelenir ($maliyetDahil=false)', !in_array('Maliyet = maliyet satırları toplamı', array_column(sebo_fatura_denetim($y6['baslik'], $y6['satirlar'], [], false, false), 'ad'), true));
ok('iptal faturada denetim yok (SEBO satırları siler); olmayan ref null', sebo_fatura_detay($db, 607)['denetim'] === [] && sebo_fatura_detay($db, 77777) === null);
$dB = ['iptal' => 0, 'sebo_ref' => 605, 'palet' => 0, 'adet' => 0, 'darali' => 0, 'dara' => 0, 'safi' => 0, 'fire' => 0, 'net' => 0, 'tutar' => 0, 'kdv_orani' => 0, 'kdv_tutari' => 0, 'maliyet_tutar' => 0];
$dS = static fn(?int $ftr) => ['yukleme_ref' => 508, 'yk_belge_no' => 9, 'yk_ftr_ref' => $ftr, 'palet' => 0, 'adet' => 0, 'darali' => 0, 'dara' => 0, 'safi' => 0, 'fire' => 0, 'net' => 0, 'tutar' => 0];
$bag = static fn(array $d): array => array_values(array_filter($d, fn($x) => $x['ad'] === 'Araç yüklemesi bu faturaya bağlı'))[0];
ok('yükleme bağı: işareti boş (0) olan yükleme "bekliyor" (✓), başka faturaya bağlı ✗', $bag(sebo_fatura_denetim($dB, [$dS(605), $dS(0)], [], true))['ok'] === true
    && $bag(sebo_fatura_denetim($dB, [$dS(605), $dS(999)], [], true))['ok'] === false);
ok('TL Tutar = tutar × kur + KDV (kur 0/boş → 1)', sebo_fatura_tl_tutar(['tutar' => '100', 'dov_kuru' => '50', 'kdv_tutari' => '0']) === 5000.0
    && sebo_fatura_tl_tutar(['tutar' => '100', 'dov_kuru' => '0.0000', 'kdv_tutari' => '1']) === 101.0);

echo "\n=== 4. Liste ===\n";
$l = sebo_fatura_liste($db, sebo_fatura_suzgec([]));
ok('liste: varsayılan son 30 gün; iptal + silinen toplam DIŞI; maliyet + TL tutar tek toplam', $l['adet_baslik'] === 4 && $l['toplam']['fatura'] === 3
    && abs($l['toplam']['maliyet'] - 9415) < 0.01 && abs($l['toplam']['tl_tutar'] - (148800 + 1488 + 33000 * 50 + 5400 + 54)) < 0.01, json_encode($l['toplam']));
ok('liste: döviz tutarı para birimine göre AYRI (TL / ECU)', array_column($l['doviz'], 'dov_kodu') === ['ECU', 'TL'] && abs((float)$l['doviz'][1]['tutar'] - 154200) < 0.01, json_encode($l['doviz']));
ok('liste: belge no / fatura no / takip no / cari süzgeci', sebo_fatura_liste($db, sebo_fatura_suzgec(['belge' => '513']))['adet_baslik'] === 1
    && sebo_fatura_liste($db, sebo_fatura_suzgec(['takip' => '61-286']))['adet_baslik'] === 4 && sebo_fatura_liste($db, sebo_fatura_suzgec(['takip' => 'YOK1']))['adet_baslik'] === 0
    && sebo_fatura_liste($db, sebo_fatura_suzgec(['cari' => 'ÖRNEK İHRACAT']))['adet_baslik'] === 4 && sebo_fatura_liste($db, sebo_fatura_suzgec(['fatura' => '5']))['adet_baslik'] === 0);
// A1.7: Belge No ile Fatura No birlikte uygulanır (biri diğerini ezmez)
$db->exec('UPDATE sebo_ihracat_faturalari SET fatura_no = 7788 WHERE sebo_ref = 605');
ok('A1.7 liste: belge no ve fatura no birlikte uygulanır',
    sebo_fatura_liste($db, sebo_fatura_suzgec(['belge' => '513', 'fatura' => '7788']))['adet_baslik'] === 1
    && sebo_fatura_liste($db, sebo_fatura_suzgec(['belge' => '513', 'fatura' => '9999']))['adet_baslik'] === 0);
$db->exec('UPDATE sebo_ihracat_faturalari SET fatura_no = 0 WHERE sebo_ref = 605');

// Kursuz döviz faturası (SEBO boş kuru 1 yazar; gerçek kopyada RUB faturalarının hepsi): TL toplamına GİRMEZ, sayısı bildirilir.
ok('kur yok: döviz + kur 1/0/boş → kursuz; TL ya da gerçek kur → değil', sebo_fatura_kur_yok(['dov_kodu' => 'RUB', 'dov_kuru' => '1.0000'])
    && sebo_fatura_kur_yok(['dov_kodu' => 'USD', 'dov_kuru' => null]) && sebo_fatura_kur_yok(['dov_kodu' => 'ECU', 'dov_kuru' => '0'])
    && !sebo_fatura_kur_yok(['dov_kodu' => 'TL', 'dov_kuru' => '1']) && !sebo_fatura_kur_yok(['dov_kodu' => 'RUB', 'dov_kuru' => '0.6023'])
    && !sebo_fatura_kur_yok(['dov_kodu' => '', 'dov_kuru' => '1']));
$simdiT = date('Y-m-d H:i:s');
$db->prepare("INSERT INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, dov_kodu, dov_kuru, tutar, kdv_tutari, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme) VALUES (?, ?, ?, 'RUB', 1, 777000, 0, 0, 0, 'x', '', ?, ?, ?)")
    ->execute([9901, date('Y-m-d'), 9901, $simdiT, $simdiT, $simdiT]);
$lk = sebo_fatura_liste($db, sebo_fatura_suzgec([]));
ok('liste: kursuz RUB faturası TL tutara girmez, kur_yok = 1; döviz tablosunda RUB ayrı', abs($lk['toplam']['tl_tutar'] - $l['toplam']['tl_tutar']) < 0.01
    && $lk['toplam']['kur_yok'] === 1 && in_array('RUB', array_column($lk['doviz'], 'dov_kodu'), true), json_encode($lk['toplam']));
$rk = cari_t_istek(['admin' => true, 'dosya' => 'ihracat_maliyet.php']);
$rkNoMal = cari_t_istek(['admin' => false, 'perms' => ['muhasebe.sebo_ihracat_faturalari.read'], 'dosya' => 'ihracat_maliyet.php']);
ok('ekran (İhracat ve Maliyet): kursuz satırda "kur yok" rozeti + A1.2 hesap dışı notu (maliyetsiz rolde eski kursuz notu)',
    str_contains($rk['govde'], 'kur yok') && str_contains($rk['govde'], '1 faturanın kuru yok')
    && str_contains($rkNoMal['govde'], 'Kuru girilmemiş 1 döviz faturası') && !str_contains($rkNoMal['govde'], 'K/Z hesabı:'), (string)$rk['hata']);
$db->exec('DELETE FROM sebo_ihracat_faturalari WHERE sebo_ref = 9901');
ok('KDV oranı ondalıkla gösterilir (0,5 · 18 · 18,5)', sebo_fatura_oran('0.5') === '0,5' && sebo_fatura_oran('18.0000') === '18' && sebo_fatura_oran('18.5') === '18,5');
ok('cari / takip süzgecinde % ve _ joker DEĞİL', sebo_fatura_liste($db, sebo_fatura_suzgec(['takip' => '%']))['adet_baslik'] === 0
    && sebo_fatura_liste($db, sebo_fatura_suzgec(['cari' => '_']))['adet_baslik'] === 0);

echo "\n=== 5. Yetki kapıları ===\n";
sebo_esleme_kaydet($db, 'cari', '90', $yerelCari, true, '', 1);
$sayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'ihracat_maliyet.php']);   // v711: eski sayfa buraya yönlenir
$r = $sayfa(['admin' => true]);
ok('yönetici: liste açılır; tüm satır tıklanır (ref 605), cari adı, Maliyet + K/Z sütunu', $r['hata'] === null && str_contains($r['govde'], 'data-href="ihracat_maliyet.php?ref=605"')
    && str_contains($r['govde'], 'class="row-link') && str_contains($r['govde'], 'ÖRNEK İHRACAT MÜŞTERİSİ') && str_contains($r['govde'], 'Maliyet (TL)') && str_contains($r['govde'], 'K/Z (TL)'), (string)$r['hata']);
$r = $sayfa(['admin' => true, 'get' => ['ref' => '605']]);
ok('yönetici: ayrıntı — satırlar, maliyet dökümü A/B/C/D, ortak maliyet "Tüm ürünler", yükleme bağlantısı, tutarlılık ✓', $r['hata'] === null && str_contains($r['govde'], 'id="im-maliyet"')
    && str_contains($r['govde'], 'Palet Maliyetleri') && str_contains($r['govde'], 'Tüm ürünler') && (bool)preg_match('~(record_view\.php\?sebo=508|sebo_yukleme_fisleri\.php\?ref=508)~', $r['govde']) && str_contains($r['govde'], 'NAKLİYE')
    && str_contains($r['govde'], 'Toplamlar tutarlı.') && !str_contains($r['govde'], '✗'), (string)$r['hata']);
preg_match_all('~<form method="post" action="([^"]+)"~i', $r['govde'], $__fm);
ok('ayrıntıda tek yazma yolu yerel taslak ucu (Düzenle → düzeltme taslağı); SEBO aynasına form yok, Sil yok', array_unique($__fm[1]) === [] || array_values(array_unique($__fm[1])) === ['sebo_fatura_hazirla_kaydet.php']
    && !str_contains($r['govde'], '>Sil<'));
$ilgisiz = ['records.read', 'records.write', 'users.admin', 'reports.export', 'muhasebe.palet_fisleri.read', 'muhasebe.cari.read', 'muhasebe.fatura.read', 'muhasebe.satis_faturalari.read',
    'muhasebe.sebo_esleme.read', 'muhasebe.sebo_palet_fisleri.read', 'muhasebe.sebo_yukleme_fisleri.read', 'muhasebe.sebo_izleme.read', 'muhasebe.invoice_hazirla.read', 'siparis.read', 'ui.sebo.fatura_maliyet'];
ok('ilgisiz izinli rol (SEBO aynaları, Fatura, Invoice, users.admin, yalnız maliyet kutusu …): sayfa KAPALI', $yasak($sayfa(['admin' => false, 'perms' => $ilgisiz])));
$r = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_ihracat_faturalari.read'], 'get' => ['ref' => '605']]);
ok('yalnız muhasebe.sebo_ihracat_faturalari.read: ayrıntı açılır; MALİYET (sütun, döküm, maliyet fiyatı, maliyet kuralı) GİZLİ; yükleme bağlantı değil', $r['hata'] === null
    && str_contains($r['govde'], '>Satırlar') && !str_contains($r['govde'], 'id="im-maliyet"') && !str_contains($r['govde'], 'Maliyet fiyatı') && !str_contains($r['govde'], 'maliyet satırları toplamı')
    && !str_contains($r['govde'], '9.415,00') && !str_contains($r['govde'], 'K/Z (TL)') && !str_contains($r['govde'], 'sebo_yukleme_fisleri.php?ref=') && !str_contains($r['govde'], 'record_view.php?sebo='), (string)$r['hata']);
$r = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_ihracat_faturalari.read']]);
ok('yalnız Gör: listede Maliyet / K/Z sütunu yok, taslak sekmeleri yok', $r['hata'] === null && !str_contains($r['govde'], 'Maliyet (TL)') && !str_contains($r['govde'], 'K/Z (TL)') && !str_contains($r['govde'], 'sekme=taslaklar'));
$r = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_ihracat_faturalari.read', 'ui.sebo.fatura_maliyet'], 'get' => ['ref' => '605']]);
ok('Gör + İçerik › maliyet kutusu: maliyet dökümü görünür', $r['hata'] === null && str_contains($r['govde'], 'id="im-maliyet"') && str_contains($r['govde'], '9.415,00'), (string)$r['hata']);
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.sebo_yukleme_fisleri.read', 'muhasebe.fatura.read', 'muhasebe.satis_faturalari.read']);
ok('varsayılan KAPALI: eski izinlerden türetilmez (sayfa + maliyet), tohumda yok; katalogda yalnız Gör', !array_filter($genis, fn($p) => str_contains($p, 'sebo_ihracat') || str_contains($p, 'fatura_maliyet'))
    && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), "'muhasebe.sebo_ihracat") && isset(muhasebe_rol_katalog()['muhasebe.sebo_ihracat_faturalari.read'])
    && !isset(muhasebe_rol_katalog()['muhasebe.sebo_ihracat_faturalari.edit']));
$ic = role_content_flat()['ui.sebo.fatura_maliyet'] ?? null;
ok('içerik anahtarı ui.sebo.fatura_maliyet: since 0 (eski rollere açılmaz), ön koşul sayfa Gör', $ic !== null && (int)($ic['since'] ?? -1) === 0 && in_array('muhasebe.sebo_ihracat_faturalari.read', (array)($ic['gerek'] ?? []), true), json_encode($ic, JSON_UNESCAPED_UNICODE));
ok('menü: SEBO grubunda SEBO İhracat Faturaları (Araç Yüklemeleri\'nin hemen ardından)', (function (): bool {
    $s = array_keys(nav_muhasebe_gruplari()['sebo'][2]);
    $i = array_search('sebo_yukleme_fisleri.php', $s, true);
    return $i !== false && ($s[$i + 1] ?? '') === 'sebo_ihracat_faturalari.php';
})());
ok('3B ana sayfa ikonu var', is_file($ROOT . '/assets/nav-icons/3d/sebo_ihracat_faturalari.png'));

echo "\n=== 6. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['ihracat_maliyet.php', 'config/ihracat_maliyet_core.php', 'sebo_ihracat_faturalari.php', 'config/sebo_fatura_core.php'] as $f) {
    ok("$f: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($f)));
}
ok('okuyucu: NOTLAR / PALET_REFLERI (BLOB) seçilmez; GUNCE tipi parametreyle (İF)', !preg_match('/NOTLAR|PALET_REFLERI/', SEBO_FATURA_BASLIK_KOLON . SEBO_FATURA_DETAY_KOLON . SEBO_FATURA_MALIYET_KOLON)
    && SEBO_FATURA_GUNCE_TIPI === 'İF' && str_contains($kod('config/sebo_firebird.php'), '[SEBO_FATURA_GUNCE_TIPI, max(0, $sonra)]'));
foreach (['baslik' => 'SELECT ' . SEBO_FATURA_BASLIK_KOLON . ' FROM IHRACATFATURASI F WHERE F.REF > ?', 'detay' => 'SELECT ' . SEBO_FATURA_DETAY_KOLON . ' FROM IHRACATFATURADETAY WHERE BELGE_REF IN (?)',
          'maliyet' => 'SELECT ' . SEBO_FATURA_MALIYET_KOLON . ' FROM IHRACATFATURAMALIYET WHERE BELGE_REF IN (?)', 'gunce' => 'SELECT FIRST 5 REF, BELGE_REF, USER_ACT FROM GUNCE WHERE BELGE_TIPI = ? AND REF > ?'] as $ad => $q) {
    try { SeboSqlBekcisi::dogrula($q); $__ok = true; } catch (SeboHata) { $__ok = false; }
    ok("bekçi: fatura $ad sorgusunu kabul eder (DOVIZTANIM alt sorgusu dahil beyaz listede)", $__ok);
}
ok('ajan sürümü 1.35.0 (fatura aynası + alış faturası)', SEBO_AJAN_SURUM === '1.35.0');

echo "\n=== 7. İptal: aynada satırlar kalır (v779, Geri al bunlardan kurar) ===\n";
$listeOnce = sebo_fatura_liste($db, ['bas' => '2020-01-01', 'bit' => '2030-01-01', 'ara' => '', 'belge' => '', 'fatura' => '', 'cari' => '', 'takip' => '', 'silinen' => false, 'sayfa' => 1, 'doviz' => '', 'maliyetsiz' => false]);
$once = $tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = 605') . '/' . $tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = 605');
$fk->bas[605] = ['USER_ACT' => 'İptal     '] + $fk->bas[605];
$fk->det = array_values(array_filter($fk->det, static fn(array $d): bool => $d['BAG'] !== 605));
$fk->mal = array_values(array_filter($fk->mal, static fn(array $d): bool => $d['BAG'] !== 605));
$fk->gunce[] = ['REF' => 390, 'BELGE_REF' => 605, 'USER_ACT' => 'İptal     '];
$sahteSaat += 60;
$ajan->tur();
$y = sebo_fatura_detay($db, 605);
ok('SEBO iptalde satırları siler; aynada fatura iptal, satır ve maliyeti durur, denetim yok', (int)$y['baslik']['iptal'] === 1 && $once !== '0/0' && count($y['satirlar']) . '/' . count($y['maliyet']) === $once && $y['denetim'] === [], $once . ' ' . count($y['satirlar']) . '/' . count($y['maliyet']) . ' ' . $y['baslik']['iptal']);

// Test 3: İptal faturanın saklanan satır/maliyeti toplamlara, önerilere ve yükleme serbestliğine katılmaz
$listeSonra = sebo_fatura_liste($db, ['bas' => '2020-01-01', 'bit' => '2030-01-01', 'ara' => '', 'belge' => '', 'fatura' => '', 'cari' => '', 'takip' => '', 'silinen' => false, 'sayfa' => 1, 'doviz' => '', 'maliyetsiz' => false]);
ok('iptal faturanın saklanan satırları liste toplamına katılmaz (etkin fatura sayısında ve maliyette yok)', (int)$listeSonra['toplam']['fatura'] === (int)$listeOnce['toplam']['fatura'] - 1 && (float)$listeSonra['toplam']['maliyet'] < (float)$listeOnce['toplam']['maliyet'], json_encode([$listeOnce['toplam'], $listeSonra['toplam']]));
require_once $ROOT . '/config/sebo_fatura_hazirla_core.php';
$db->exec("UPDATE sebo_ihracat_fatura_detaylari SET fiyat = 999.99 WHERE belge_ref = 605");
$db->exec("UPDATE sebo_ihracat_fatura_maliyetleri SET fiyat = 888.88 WHERE belge_ref = 605");
$satisOneri = sfh_son_satis_fiyatlari($db, (int)$y['baslik']['cari_ref'], (int)$y['baslik']['dov_ref'], array_column($y['satirlar'], 'stok_ref'));
$malOneri = sfh_son_maliyet_fiyatlari($db, array_column($y['maliyet'], 'stok_ref'));
ok('iptal faturanın saklanan satır/maliyeti son satış ve maliyet önerilerine katılmaz', !in_array(999.99, $satisOneri, true) && !array_filter($malOneri, static fn(array $v): bool => (float)$v['fiyat'] === 888.88), json_encode([$satisOneri, $malOneri]));
$ykRef605 = (int)($y['satirlar'][0]['yukleme_ref'] ?? 0);
ok('sfh_yukleme_faturasi iptal faturanın yüklemesini serbest sayar', $ykRef605 > 0 && sfh_yukleme_faturasi($db, ['sebo_ref' => $ykRef605, 'ftr_ref' => 605]) === null);

// Test 7: İptal OLMAYAN faturada SEBO'da silinen satır bizde de silinmeye devam eder
$etkinRef = (int)$tek('SELECT sebo_ref FROM sebo_ihracat_faturalari WHERE silindi = 0 AND iptal = 0 LIMIT 1');
$etkinOnce = (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = ?', [$etkinRef]);
$fk->det = array_values(array_filter($fk->det, static fn(array $d): bool => (int)$d['BAG'] !== $etkinRef));
$fk->gunce[] = ['REF' => 391, 'BELGE_REF' => $etkinRef, 'USER_ACT' => 'Degişti   '];
$sahteSaat += 60;
$ajan->tur();
$etkinSonra = (int)$tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_detaylari WHERE belge_ref = ?', [$etkinRef]);
ok('iptal olmayan faturada SEBO\'da silinen satır bizde de silinir', $etkinRef > 0 && $etkinOnce > 0 && $etkinSonra === 0, "ref=$etkinRef once=$etkinOnce sonra=$etkinSonra");

siparis_test_bitir();
