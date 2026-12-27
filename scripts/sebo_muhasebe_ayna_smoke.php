<?php
// =========================================================
// scripts/sebo_muhasebe_ayna_smoke.php — SEBO muhasebe aynaları testi: STOK GİRİŞ FİŞİ · KASA FİŞİ · CARİ HAREKETLERİ
// (Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (4 tablo) · 2 ajan uçtan uca (sahte SEBO: tam okuma, artımlı GUNCE 'SG'/'KF', SEBO'da silinme; cari hareketleri yalnız
//   tam okuma + REF değişimi) · 3 güvenlik (tam_bitti sayım, boş tur, doğrulama) · 4 stok giriş denetimi · 5 kasa defteri (devir,
//   bakiye) · 6 cari bakiye + ekstre (para birimine göre) · 7 yetki kapıları + ekran · 8 statik.
//   Gerçek SEBO kopyasıyla doğrulama (2026-12-15): SG 431 fiş / 486 satır (tüm kurallar ✓) · kasa 562 · cari 2174 satır / 217 cari
//   (toplamlar Firebird ile birebir; docs/SEBO_MUHASEBE_AYNA.md).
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
ok('kurulum öncesi üç ayna hazır değil', !sebo_stok_giris_hazir($db) && !sebo_kasa_hazir($db) && !sebo_cari_hareket_hazir($db));
$r = sebo_kopru_migrate($db);
$yeni = array_column(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu'), 'tablo');
ok('migrate: 4 yeni ayna tablosu', array_intersect(['sebo_stok_giris_fisleri', 'sebo_stok_giris_detaylari', 'sebo_kasa_hareketleri', 'sebo_cari_hareketleri'], $yeni) !== []
    && count(array_intersect(['sebo_stok_giris_fisleri', 'sebo_stok_giris_detaylari', 'sebo_kasa_hareketleri', 'sebo_cari_hareketleri'], $yeni)) === 4, json_encode($yeni));
$ddl = implode("\n", sebo_stok_giris_tablolar() + sebo_kasa_tablolar() + sebo_cari_hareket_tablolar());
ok('hazır; DDL ALTER / FOREIGN KEY / DROP yok; stok giriş şeması alış şemasının eşi', sebo_stok_giris_hazir($db) && sebo_kasa_hazir($db) && sebo_cari_hareket_hazir($db)
    && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', $ddl) && str_contains($ddl, 'uq_sebosg_ref') && !str_contains($ddl, '_seboaf'));
$mg = (string)file_get_contents($ROOT . '/migrate.php');
ok('migrate.php kartı üç aynayı gösterir', str_contains($mg, 'sebo_stok_giris_hazir($pdo)') && str_contains($mg, 'sebo_kasa_hazir($pdo)') && str_contains($mg, 'sebo_cari_hareket_hazir($pdo)'));
$anahtar = sebo_kopru_anahtar_uret($db, 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('T066', 'ÖRNEK TEDARİKÇİ', 'tedarikci', 1)");
$yerelCari = (int)$db->lastInsertId();

echo "\n=== 2. Ajan uçtan uca (sahte SEBO) ===\n";
final class SahteMuhasebe implements SeboKartKaynagi, SeboStokGirisKaynagi, SeboKasaKaynagi, SeboCariHareketKaynagi
{
    public array $kart = [];
    public array $sg = [];
    public array $sgDet = [];
    public array $kasa = [];
    public array $ch = [];
    public array $gunce = [];
    public int $cariGunce = 0;
    public int $chOkuma = 0;
    public function kartHam(string $tur): array { return $this->kart[$tur] ?? []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->gunce ? max(array_column($this->gunce, 'REF')) : 0; }
    public function cariGunceSonRef(): int { return $this->cariGunce; }
    private function gun(string $tip, int $sonra, int $limit): array
    {
        $o = array_values(array_filter($this->gunce, static fn(array $g): bool => $g['T'] === $tip && $g['REF'] > $sonra));
        usort($o, static fn(array $a, array $b): int => $a['REF'] <=> $b['REF']);
        return array_slice($o, 0, $limit);
    }
    private static function aralik(array $l, int $sonra, int $limit): array
    {
        ksort($l);
        return array_slice(array_values(array_filter($l, static fn(array $b): bool => $b['REF'] > $sonra)), 0, $limit);
    }
    private static function refler(array $l, array $r): array { $o = []; foreach ($r as $x) if (isset($l[$x])) $o[] = $l[$x]; return $o; }
    public function stokGirisGunce(int $sonra, int $limit): array { return $this->gun('SG', $sonra, $limit); }
    public function stokGirisBasliklarAralik(int $sonra, int $limit): array { return self::aralik($this->sg, $sonra, $limit); }
    public function stokGirisBasliklarRef(array $refler): array { return self::refler($this->sg, $refler); }
    public function stokGirisDetaylar(array $b): array { return array_values(array_filter($this->sgDet, static fn(array $d): bool => in_array((int)$d['BAG'], $b, true))); }
    public function kasaGunce(int $sonra, int $limit): array { return $this->gun('KF', $sonra, $limit); }
    public function kasaHareketleriAralik(int $sonra, int $limit): array { return self::aralik($this->kasa, $sonra, $limit); }
    public function kasaHareketleriRef(array $refler): array { return self::refler($this->kasa, $refler); }
    public function cariHareketleriAralik(int $sonra, int $limit): array { if ($sonra === 0) $this->chOkuma++; return self::aralik($this->ch, $sonra, $limit); }
}
$bugun = date('Y-m-d');
$once40 = date('Y-m-d', strtotime('-40 days'));
$s = new SahteMuhasebe();
$s->kart = [
    'cari' => [['REF' => 66, 'KODU' => 'T066', 'ADI' => 'ÖRNEK TEDARİKÇİ', 'TIP_REF' => 2, 'PASIF' => 0], ['REF' => 70, 'KODU' => 'M070', 'ADI' => 'ÖRNEK ALICI', 'TIP_REF' => 1, 'PASIF' => 0]],
    'stok' => [['REF' => 121, 'KODU' => 'AYVA', 'ADI' => 'AYVA DÖKME', 'TIP_REF' => 1, 'PASIF' => 0]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']], 'depo' => [['REF' => 1, 'ADI' => 'ANA DEPO']],
];
$satir = static function (int $ref, int $bag, float $miktar, float $fiyat, float $ind = 0.0): array {
    $brut = round($miktar * $fiyat, 2);
    $kdv = round(($brut - $ind) * 1 / 100, 2);
    return ['REF' => $ref, 'BAG' => $bag, 'SATIR_NO' => 1, 'STOK_REF' => 121, 'MUSTAHSIL_REF' => 0, 'KAP_REF' => null, 'ADET' => '0', 'BIRIM_REF' => 2, 'BIRIM_KODU' => 'KG  ',
        'MIKTAR' => (string)$miktar, 'BRM_CARPAN' => '0', 'ILK_FIYAT' => (string)$fiyat, 'FIYAT' => (string)$fiyat, 'INDIRIM_ORANI1' => '0', 'INDIRIM_ORANI2' => '0', 'INDIRIM_ORANI3' => '0',
        'INDIRIM_TUTARI1' => (string)$ind, 'INDIRIM_TUTARI2' => '0', 'INDIRIM_TUTARI3' => '0', 'RUSUM_ORANI' => '0', 'RUSUM_TUTARI' => '0', 'KDV_ORANI' => '1', 'KDV_TUTARI' => (string)$kdv,
        'KDV_TEV_ORANI' => '0', 'KDV_TEV_TUTARI' => '0', 'BURUT_TUTAR' => (string)$brut, 'NET_TUTAR' => (string)round($brut - $ind + $kdv, 2), 'MARKA' => null, 'PARTI_NO' => null, 'ACIKLAMA' => null, 'GTN' => null];
};
$fis = static function (int $ref, int $belge, array $d, string $act = 'Eklendi   ') use ($bugun): array {
    $brut = (float)$d['BURUT_TUTAR']; $ind = (float)$d['INDIRIM_TUTARI1']; $kdv = (float)$d['KDV_TUTARI']; $net = $brut - $ind + $kdv;
    return ['REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $belge, 'SAYFA' => 1, 'CARI_REF' => 66, 'FATURA_TIPI' => 1, 'E_FATURA_REF' => null, 'E_PROFIL' => '', 'E_BELGETIPI' => '',
        'IRSALIYE_NO' => '', 'IRSALIYE_TARIHI' => $bugun, 'BURUT_TOPLAM' => $brut, 'INDIRIM_TOPLAMI' => $ind, 'ARA_TOPLAM' => $brut - $ind, 'RUSUM_TOPLAMI' => 0, 'MATRAH_TOPLAMI' => $brut - $ind,
        'KDV_TOPLAMI' => $kdv, 'KDV_TEV_TOPLAMI' => 0, 'NET_TOPLAM' => $net, 'FATURA_TOPLAMI' => $net, 'BELGE_TOPLAMI' => $net, 'ILK_TAHSILAT' => 0, 'TAHSIL_KASA_REF' => 0, 'TAHSIL_POS_REF' => 0,
        'DOVIZ_KURU' => 0, 'ACIKLAMA' => 'GİRİŞ ' . $belge . '   ', 'DEPO_REF' => 1, 'SUBE_REF' => 1, 'IADE' => 0, 'IADE_BELGE_NO' => '', 'IADE_BELGE_TARIHI' => null, 'VADE' => $bugun,
        'USER_NAME' => 'SEBOKUL1  ', 'USER_ACT' => $act, 'USER_TIME' => $bugun . ' 09:00:00'];
};
$s->sgDet = [$satir(5001, 500, 1200, 30, 100), $satir(5002, 501, 800, 25)];
$s->sg = [500 => $fis(500, 77, $s->sgDet[0]), 501 => $fis(501, 78, $s->sgDet[1])];
$kh = static fn(int $ref, string $tarih, int $belge, float $giren, float $cikan, int $tip, string $tipAd, string $act = 'Eklendi   ', int $cari = 66): array => [
    'REF' => $ref, 'TARIH' => $tarih, 'BELGE_NO' => $belge, 'BELGE_TIPI' => 'KF', 'BELGE_REF' => 1, 'KASA_REF' => 1, 'KASA_ADI' => 'MERKEZ TL KASA      ', 'CARI_REF' => $cari,
    'HAREKET_TIPI_REF' => $tip, 'HAREKET_TIPI_ADI' => $tipAd . '   ', 'GIREN' => (string)$giren, 'CIKAN' => (string)$cikan, 'VIRMAN_KASA_REF' => 0, 'TERS_REF' => 0, 'OZEL_KODU' => '',
    'ACIKLAMA' => 'ÖDEME ' . $belge . '  ', 'ACIKLAMA2' => '', 'SUBE_REF' => 1, 'ETKISIZ' => 0, 'USER_NAME' => 'SEBOKUL1', 'USER_ACT' => $act, 'USER_TIME' => $tarih . ' 10:00:00'];
$s->kasa = [10 => $kh(10, $once40, 900, 1000, 0, 1, 'GENEL'), 11 => $kh(11, $bugun, 901, 0, 300, 2, 'ŞAHIS'), 12 => $kh(12, $bugun, 902, 50, 0, 1, 'GENEL', 'İptal     ')];
$chs = static fn(int $ref, string $tip, int $belgeRef, string $tarih, float $borc, float $alacak, string $dov = '', float $kur = 0.0, int $cari = 66): array => [
    'REF' => $ref, 'BELGE_TIPI' => $tip, 'BELGE_REF' => $belgeRef, 'SATIR_REF' => 0, 'TARIH' => $tarih, 'CARI_REF' => $cari, 'BORC' => (string)$borc, 'ALACAK' => (string)$alacak,
    'ACIKLAMA' => '', 'SISTEM_ACIKLAMA' => sebo_cari_belge_ad($tip) . '   ', 'HAREKET_SINIFI' => 0, 'SUBE_REF' => 1, 'DOV_REF' => $dov === '' ? null : 2, 'DOV_KODU' => $dov === '' ? null : $dov . '  ',
    'DOV_KURU' => $dov === '' ? '0' : (string)$kur, 'DOV_BORC' => $dov === '' ? '0' : (string)$borc, 'DOV_ALACAK' => $dov === '' ? '0' : (string)$alacak];
$sgNet500 = (float)$s->sg[500]['FATURA_TOPLAMI'];
$s->ch = [1 => $chs(1, 'KF', 10, $once40, 0, 1000), 2 => $chs(2, 'SG', 500, $bugun, 0, $sgNet500), 3 => $chs(3, 'KF', 11, $bugun, 300, 0), 4 => $chs(4, 'İF', 9, $bugun, 5000, 0, 'USD', 42.5)];
$s->gunce = [['REF' => 100, 'T' => 'SG', 'BELGE_REF' => 501, 'USER_ACT' => 'Eklendi'], ['REF' => 101, 'T' => 'KF', 'BELGE_REF' => 12, 'USER_ACT' => 'İptal']];
$s->cariGunce = 101;

$sahteSaat = (float)time();
$durum = sys_get_temp_dir() . '/sebo_ajan_muh_' . getmypid() . '.json';
@unlink($durum);
register_shutdown_function(static fn() => @unlink($durum));
$govdeler = [];
$tasima = static function (string $govde, array $baslik) use ($db, &$sahteSaat, &$govdeler): array {
    $govdeler[] = $govde;
    $r = sebo_kopru_istek($db, array_change_key_case($baslik, CASE_LOWER), $govde, (int)$sahteSaat, '10.0.0.5');
    return ['kod' => $r['kod'], 'govde' => (string)json_encode($r['yanit'], JSON_UNESCAPED_UNICODE)];
};
$ajan = new KopruAjani($anahtar, $s, $tasima, new AjanDurum($durum), static function () use (&$sahteSaat): float { return $sahteSaat; });
$nb = sebo_kopru_nabiz($db, [], '10.0.0.5');
ok('nabız: üç aynanın hazır + gunce (null) alanları', $nb['stok_giris_hazir'] === true && $nb['kasa_hazir'] === true && $nb['cari_hareket_hazir'] === true
    && $nb['stok_giris_gunce'] === null && $nb['kasa_gunce'] === null && $nb['cari_hareket_gunce'] === null);
$t = $ajan->tur();
ok('ilk tur: stok giriş tam 2 · kasa tam 3 · cari hareket tam 4 (alış kaynağı yok → atlanır)', ($t['ozet']['stok_giris'] ?? '') === 'tam 2' && ($t['ozet']['kasa'] ?? '') === 'tam 3'
    && ($t['ozet']['cari_hareket'] ?? '') === 'tam 4' && ($t['ozet']['alis'] ?? '') === 'kaynak_yok', json_encode($t['ozet']));
ok('stok giriş aynası: 2 fiş + 2 satır, alış aynasına YAZILMAZ', (int)$tek('SELECT COUNT(*) FROM sebo_stok_giris_fisleri') === 2 && (int)$tek('SELECT COUNT(*) FROM sebo_stok_giris_detaylari') === 2
    && (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari') === 0 && $tek('SELECT aciklama FROM sebo_stok_giris_fisleri WHERE sebo_ref = 500') === 'GİRİŞ 77');
$k = $sql('SELECT * FROM sebo_kasa_hareketleri WHERE sebo_ref = 11')->fetch(PDO::FETCH_ASSOC);
ok('kasa aynası: kırpılmış kasa/tip adı, tutar, iptal bayrağı', $k['kasa_adi'] === 'MERKEZ TL KASA' && $k['hareket_tipi_adi'] === 'ŞAHIS' && (float)$k['cikan'] === 300.0
    && (int)$tek('SELECT iptal FROM sebo_kasa_hareketleri WHERE sebo_ref = 12') === 1, json_encode($k, JSON_UNESCAPED_UNICODE));
ok('cari hareket aynası: 4 satır, döviz adı kırpılır', (int)$tek('SELECT COUNT(*) FROM sebo_cari_hareketleri') === 4 && $tek('SELECT dov_kodu FROM sebo_cari_hareketleri WHERE sebo_ref = 4') === 'USD'
    && $tek('SELECT sistem_aciklama FROM sebo_cari_hareketleri WHERE sebo_ref = 4') === 'İhracat Faturası');
ok('ilerleme noktaları: SG/KF = tam okuma öncesi GUNCE sonu (101); cari = cari GUNCE sonu (101)', sebo_alis_gunce_konum($db, 'stok_giris') === 101 && sebo_kasa_gunce_konum($db) === 101
    && sebo_cari_hareket_gunce_konum($db) === 101 && sebo_alis_gunce_konum($db) === null);
ok('gövde sınırın altında; sayfa boyları istek azamisinin altında', max(array_map('strlen', $govdeler)) < SEBO_KOPRU_GOVDE_AZAMI && SEBO_AJAN_KASA_SAYFA <= SEBO_KASA_ISTEK_AZAMI
    && SEBO_AJAN_CARI_HAREKET_SAYFA <= SEBO_CARI_HAREKET_ISTEK_AZAMI);

$sahteSaat += 60;
$s->gunce[] = ['REF' => 102, 'T' => 'PF', 'BELGE_REF' => 1, 'USER_ACT' => 'Eklendi'];   // palet fişi: cari GUNCE değişmez
$t = $ajan->tur();
ok('değişiklik yok (yalnız palet fişi GUNCE\'si): üç ayna da okunmaz', ($t['ozet']['stok_giris'] ?? '') === 'degisiklik_yok' && ($t['ozet']['kasa'] ?? '') === 'degisiklik_yok'
    && ($t['ozet']['cari_hareket'] ?? '') === 'degisiklik_yok' && $s->chOkuma === 1, json_encode($t['ozet']));

// Artımlı: yeni SG fişi 502, kasa 11 değişti, kasa 10 SEBO'da silindi; cari satırları yeniden yazıldı (REF değişti)
$s->sgDet[] = $satir(5003, 502, 100, 10);
$s->sg[502] = $fis(502, 79, $s->sgDet[2]);
$s->kasa[11] = $kh(11, $bugun, 901, 0, 350, 2, 'ŞAHIS', 'Değişti   ');
unset($s->kasa[10]);
unset($s->ch[1], $s->ch[3]);
$s->ch[5] = $chs(5, 'KF', 11, $bugun, 350, 0);
$s->ch[6] = $chs(6, 'SG', 502, $bugun, 0, 1010);
$s->gunce = array_merge($s->gunce, [['REF' => 103, 'T' => 'SG', 'BELGE_REF' => 502, 'USER_ACT' => 'Eklendi'], ['REF' => 104, 'T' => 'KF', 'BELGE_REF' => 11, 'USER_ACT' => 'Değişti'],
    ['REF' => 105, 'T' => 'KF', 'BELGE_REF' => 10, 'USER_ACT' => 'Silindi']]);
$s->cariGunce = 105;
$sahteSaat += 60;
$t = $ajan->tur();
ok('artımlı: stok giriş 1 belge, kasa 2 belge; cari hareket yeniden TAM okunur', ($t['ozet']['stok_giris'] ?? '') === 'artimli 1' && ($t['ozet']['kasa'] ?? '') === 'artimli 2'
    && ($t['ozet']['cari_hareket'] ?? '') === 'tam 4' && $s->chOkuma === 2, json_encode($t['ozet']));
ok('kasa: değişen tutar güncellendi; SEBO\'da silinen SİLİNMEZ, silindi=1; nokta 105', (float)$tek('SELECT cikan FROM sebo_kasa_hareketleri WHERE sebo_ref = 11') === 350.0
    && (int)$tek('SELECT silindi FROM sebo_kasa_hareketleri WHERE sebo_ref = 10') === 1 && sebo_kasa_gunce_konum($db) === 105);
ok('cari: tam okumada görülmeyen eski REF\'ler (1, 3) aynadan KALKAR, yeni REF\'ler (5, 6) gelir; nokta 105',
    $db->query('SELECT sebo_ref FROM sebo_cari_hareketleri ORDER BY sebo_ref')->fetchAll(PDO::FETCH_COLUMN) == [2, 4, 5, 6] && sebo_cari_hareket_gunce_konum($db) === 105);
ok('stok giriş: yeni fiş 502 + satırı; nokta = son SG kaydı (103)', (int)$tek('SELECT COUNT(*) FROM sebo_stok_giris_detaylari WHERE belge_ref = 502') === 1 && sebo_alis_gunce_konum($db, 'stok_giris') === 103);
$sahteSaat += 60;
$ajan->tur();
$aj = (string)$tek('SELECT ajan_durum FROM sebo_kopru WHERE id = 1');
ok('ajan durumu: üç konum nabızla bildirildi (beyaz liste)', str_contains($aj, '"stok_giris_gunce":103') && str_contains($aj, '"kasa_gunce":105') && str_contains($aj, '"cari_hareket_gunce":105'), $aj);
$sahteSaat += SEBO_AJAN_TAM_ARALIK_SN + 1;
$t = $ajan->tur();
ok('günde bir: cari hareketleri GUNCE değişmese de yeniden tam okunur', ($t['ozet']['cari_hareket'] ?? '') === 'tam 4' && $s->chOkuma === 3, json_encode($t['ozet']));

echo "\n=== 3. Güvenlik ===\n";
$istek = static function (array $veri) use ($db, $anahtar): array {
    $sayac = (int)$db->query('SELECT son_sayac FROM sebo_kopru WHERE id = 1')->fetchColumn() + 1;
    $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    return sebo_kopru_istek($db, ['x-sebo-zaman' => (string)time(), 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => sebo_kopru_imza($anahtar, time(), $sayac, $govde)], $govde, time(), '127.0.0.1');
};
// v753: ödemenin bağlı olduğu belge (ILGI_BT / ILGI_REF)
$il = static fn(int $r): ?array => ($x = $db->query("SELECT ilgi_bt, ilgi_ref, borc FROM sebo_cari_hareketleri WHERE sebo_ref = $r")->fetch(PDO::FETCH_ASSOC)) ? [$x['ilgi_bt'], $x['ilgi_ref'] === null ? null : (int)$x['ilgi_ref'], (float)$x['borc']] : null;
$gon = static fn(array $s): int => $istek(['islem' => 'cari_hareket', 'tam_kimlik' => 'Tilgi000001', 'satirlar' => ajan_cari_hareket_satirlari($s)])['kod'];
$ham = $chs(91001, 'KF', 77, $bugun, 250, 0);
ok('ilgi: eski ajan / okunamayan bağ → NULL (okunmadı)', $gon([$ham]) === 200 && $il(91001) === [null, null, 250.0], json_encode($il(91001)));
ok('ilgi: bağ gelince aynı satıra yazılır; bağsız satır "" / 0', $gon([$ham + ['ILGI_BT' => 'AF ', 'ILGI_REF' => '601'], $chs(91002, 'KF', 78, $bugun, 10, 0) + ['ILGI_BT' => '', 'ILGI_REF' => 0]]) === 200 && $il(91001) === ['AF', 601, 250.0] && $il(91002) === ['', 0, 10.0], json_encode([$il(91001), $il(91002)]));
ok('ilgi: bağ okunamayan turda eski bağ silinmez, tutar güncellenir', $gon([$chs(91001, 'KF', 77, $bugun, 300, 0)]) === 200 && $il(91001) === ['AF', 601, 300.0], json_encode($il(91001)));
// Gerçek okuyucu (SQLite'a bağlı): hangi tabloda bağ kolonu varsa oradan
$p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_CASE => PDO::CASE_UPPER]);
foreach (['KASAHAREKET' => "(10, 'AF', 601), (11, '', 0), (12, 'KF', 5)", 'CARIDEKONTDETAY' => "(20, 'AF', 602)"] as $t => $v) { $p->exec("CREATE TABLE $t (REF INTEGER, ILGI_BT TEXT, ILGI_REF INTEGER)"); $p->exec("INSERT INTO $t VALUES $v"); }
$ok = new SeboPdoOkuyucu(['kaynak_charset' => '']); $bagla = static function (array $kol) use ($ok, $p): void {
    (new ReflectionProperty($ok, 'pdo'))->setValue($ok, $p);
    (new ReflectionProperty($ok, 'kolonOnbellek'))->setValue($ok, array_map(static fn(array $k): array => array_map(static fn(string $a): array => ['ad' => $a, 'tip' => 'VARCHAR', 'charset' => null, 'bos_olabilir' => true], $k), $kol)); };
$ilgi = static fn(array $r): array => array_map(static fn(array $x): string => array_key_exists('ILGI_REF', $x) ? $x['ILGI_BT'] . $x['ILGI_REF'] : '-', (new ReflectionMethod($ok, 'cariIlgiEkle'))->invoke($ok, $r));
$sat = [['REF' => 1, 'BELGE_TIPI' => 'KF', 'BELGE_REF' => 10], ['REF' => 2, 'BELGE_TIPI' => 'KF', 'BELGE_REF' => 11], ['REF' => 3, 'BELGE_TIPI' => 'KF', 'BELGE_REF' => 12], ['REF' => 4, 'BELGE_TIPI' => 'CD', 'BELGE_REF' => 10, 'SATIR_REF' => 20], ['REF' => 5, 'BELGE_TIPI' => 'AF', 'BELGE_REF' => 10]];
$uc = ['REF', 'ILGI_BT', 'ILGI_REF']; $bos = array_fill_keys(array_column(SEBO_CARI_ILGI_KAYNAK, 0), ['REF']);
$bagla(['KASAHAREKET' => $uc, 'CARIDEKONTDETAY' => $uc] + $bos);
ok('gerçek okuyucu: kasa ve dekont bağı okunur; bağsız ve kendi türünü gösteren boş', $ilgi($sat) === ['AF601', '0', '0', 'AF602', '0'], json_encode($ilgi($sat)));
$bagla($bos); $yok = $ilgi($sat); $bagla(['CEKDEKONTDETAY' => $uc, 'KASAHAREKET' => $uc] + $bos); $sat[] = ['REF' => 6, 'BELGE_TIPI' => 'CK', 'SATIR_REF' => 3];
ok('gerçek okuyucu: kolon yoksa ya da sorgu düşerse hiçbir satıra bağ konmaz (0 diye uydurulmaz)', array_unique($yok) === ['-'] && array_unique($ilgi($sat)) === ['-']);
$db->exec('DELETE FROM sebo_cari_hareketleri WHERE sebo_ref IN (91001, 91002)');
$chSay = (int)$tek('SELECT COUNT(*) FROM sebo_cari_hareketleri');
ok('cari tam_bitti: okunan sayı tutmazsa 422, hiçbir satır silinmez', $istek(['islem' => 'cari_hareket_tam_bitti', 'tam_kimlik' => 'Tsahte00009', 'gunce_ref' => 200, 'okunan' => 3])['kod'] === 422
    && (int)$tek('SELECT COUNT(*) FROM sebo_cari_hareketleri') === $chSay);
ok('cari tam_bitti: hiç satır okunmadıysa (boş tur) ayna korunur — 422', $istek(['islem' => 'cari_hareket_tam_bitti', 'tam_kimlik' => 'Tbosbos0001', 'gunce_ref' => 200, 'okunan' => 0])['kod'] === 422
    && (int)$tek('SELECT COUNT(*) FROM sebo_cari_hareketleri') === $chSay);
ok('cari_hareket: tam_kimlik zorunlu (artımlı gönderim yok)', $istek(['islem' => 'cari_hareket', 'satirlar' => []])['kod'] === 422);
$ksSil = (int)$tek('SELECT COUNT(*) FROM sebo_kasa_hareketleri WHERE silindi = 1');
ok('kasa tam_bitti: okunan sayı tutmazsa 422, silindi işaretlenmez', $istek(['islem' => 'kasa_tam_bitti', 'tam_kimlik' => 'Tsahte00010', 'gunce_ref' => 200, 'okunan' => 9])['kod'] === 422
    && (int)$tek('SELECT COUNT(*) FROM sebo_kasa_hareketleri WHERE silindi = 1') === $ksSil);
$bozuk = static fn(string $islem, array $deg): int => $istek(['islem' => $islem, 'tam_kimlik' => 'Tbozuk00001', 'satirlar' => [array_merge(['ref' => 90000, 'tarih' => '2026-12-01'], $deg)]])['kod'];
ok('doğrulama: bozuk ref / tarih / tutar 422, hiçbir şey yazılmaz', $bozuk('kasa', ['ref' => 0]) === 422 && $bozuk('kasa', ['tarih' => '2026-13-40']) === 422 && $bozuk('kasa', ['giren' => '1,5']) === 422
    && $bozuk('cari_hareket', ['borc' => 'abc']) === 422 && $bozuk('cari_hareket', ['cari_ref' => 'x']) === 422 && $bozuk('stok_giris', ['detay' => 'x']) === 422
    && (int)$tek('SELECT COUNT(*) FROM sebo_kasa_hareketleri WHERE sebo_ref = 90000') + (int)$tek('SELECT COUNT(*) FROM sebo_cari_hareketleri WHERE sebo_ref = 90000') === 0);
ok('stok_giris_sil: SEBO\'da olmayan fiş silindi=1 (alış aynasına dokunmaz)', $istek(['islem' => 'stok_giris_sil', 'refler' => [501]])['kod'] === 200
    && (int)$tek('SELECT silindi FROM sebo_stok_giris_fisleri WHERE sebo_ref = 501') === 1);
$sql('UPDATE sebo_stok_giris_fisleri SET silindi = 0 WHERE sebo_ref = 501');

echo "\n=== 4. Stok giriş denetimi ===\n";
$y = sebo_alis_detay($db, 500, 'stok_giris');
ok('500 (indirimli): SEBO toplam kuralları ✓', $y !== null && count($y['denetim']) === 12 && array_filter($y['denetim'], fn($d) => !$d['ok']) === [], json_encode($y['denetim'] ?? null, JSON_UNESCAPED_UNICODE));
ok('stok giriş ayrıntısı alış aynasında aranmaz', sebo_alis_detay($db, 500) === null);
$l = sebo_alis_liste($db, sebo_alis_suzgec([]), 'stok_giris');
ok('stok giriş listesi: 3 fiş, toplam belge toplamı', $l['adet_baslik'] === 3 && abs($l['toplam']['fatura_toplami'] - (float)$tek('SELECT SUM(fatura_toplami) FROM sebo_stok_giris_fisleri')) < 0.01);

echo "\n=== 5. Kasa defteri ===\n";
$l = sebo_kasa_liste($db, sebo_kasa_suzgec([]));
ok('varsayılan son 30 gün: 2 hareket; iptal toplam/bakiye DIŞI; silinen gizli', $l['adet'] === 2 && $l['toplam']['adet'] === 1 && $l['toplam']['cikan'] === 350.0 && $l['toplam']['giren'] === 0.0, json_encode($l['toplam']));
ok('devir: SEBO\'da silinen önceki hareket devre girmez (0); bakiye −350', $l['devir'] === 0.0 && (float)end($l['satirlar'])['bakiye'] === -350.0);
$sql('UPDATE sebo_kasa_hareketleri SET silindi = 0 WHERE sebo_ref = 10');
$l = sebo_kasa_liste($db, sebo_kasa_suzgec([]));
ok('devir = başlangıçtan önceki giren − çıkan (1000); yürüyen bakiye 650', $l['devir'] === 1000.0 && (float)end($l['satirlar'])['bakiye'] === 650.0);
$l = sebo_kasa_liste($db, sebo_kasa_suzgec(['tip' => '2']));
ok('tip / cari / belge süzgecinde bakiye YOK (yalnız toplam)', $l['bakiye_bas'] === null && $l['adet'] === 1 && sebo_kasa_liste($db, sebo_kasa_suzgec(['cari' => 'T066']))['devir'] === null
    && sebo_kasa_liste($db, sebo_kasa_suzgec(['belge' => '900']))['adet'] === 1);
ok('süzgeç seçenekleri: kasa + hareket tipi SEBO adlarıyla', sebo_kasa_secenekler($db) === ['kasa' => [1 => 'MERKEZ TL KASA'], 'tip' => [1 => 'GENEL', 2 => 'ŞAHIS']]);
ok('cari süzgecinde % ve _ joker DEĞİL', sebo_kasa_liste($db, sebo_kasa_suzgec(['cari' => '%']))['adet'] === 0);

echo "\n=== 6. Cari bakiye + ekstre ===\n";
$b = sebo_cari_bakiyeler($db, sebo_cari_bakiye_suzgec([]));
$tl = -$sgNet500 + 350 - 1010;
ok('bakiyeler: cari × para birimi ayrı (TL + USD), para birimleri TOPLANMAZ', $b['adet'] === 2 && abs($b['toplam']['TL']['borc'] - $b['toplam']['TL']['alacak'] - $tl) < 0.01
    && $b['toplam']['USD']['borc'] === 5000.0 && count($b['toplam']) === 2, json_encode($b['toplam']));
ok('bakiyeler: ad/kod araması + para birimi süzgeci', sebo_cari_bakiyeler($db, sebo_cari_bakiye_suzgec(['ara' => 'T066']))['adet'] === 2
    && sebo_cari_bakiyeler($db, sebo_cari_bakiye_suzgec(['ara' => 'YOK YOK']))['adet'] === 0 && sebo_cari_bakiyeler($db, sebo_cari_bakiye_suzgec(['pb' => 'USD']))['adet'] === 1
    && sebo_cari_bakiyeler($db, sebo_cari_bakiye_suzgec(['pb' => 'x;--']))['adet'] === 2);
$e = sebo_cari_ekstre($db, sebo_cari_ekstre_suzgec(['cari' => '66']));
ok('ekstre: TL önce, USD ayrı bölüm; yürüyen bakiye', array_keys($e) === ['TL', 'USD'] && abs((float)end($e['TL']['satirlar'])['bakiye'] - $tl) < 0.01
    && (float)$e['USD']['satirlar'][0]['bakiye'] === 5000.0);
ok('ekstre: aynadaki belge numarası eklenir (SG → fiş no, KF → kasa belge no; aynası olmayan İF → yok)',
    in_array('77', array_column($e['TL']['satirlar'], 'belge_no'), true) && in_array('901', array_column($e['TL']['satirlar'], 'belge_no'), true) && $e['USD']['satirlar'][0]['belge_no'] === null);
$e = sebo_cari_ekstre($db, sebo_cari_ekstre_suzgec(['cari' => '66', 'bas' => date('Y-m-d', strtotime('+1 day'))]));
ok('ekstre: başlangıç sonrası hareket yoksa yalnız devir', abs($e['TL']['devir'] - $tl) < 0.01 && $e['TL']['satirlar'] === [] && $e['USD']['devir'] === 5000.0);
ok('ekstre süzgeci: cari yalnız rakam', sebo_cari_ekstre_suzgec(['cari' => '66 OR 1'])['cari'] === 0 && sebo_cari_ekstre_suzgec(['cari' => ['x']])['cari'] === 0);

echo "\n=== 7. Yetki kapıları + ekran ===\n";
sebo_esleme_kaydet($db, 'cari', '66', $yerelCari, true, '', 1);
$ilgisiz = ['records.read', 'records.write', 'users.admin', 'reports.export', 'muhasebe.cari.read', 'muhasebe.kasa_fisleri.read', 'muhasebe.cari_ekstre.read', 'muhasebe.stok_giris_fisleri.read',
    'muhasebe.sebo_esleme.read', 'muhasebe.sebo_palet_fisleri.read', 'muhasebe.sebo_ihracat_faturalari.read', 'muhasebe.sebo_alis_faturalari.read', 'muhasebe.sebo_izleme.read', 'siparis.read'];
$sayfalar = [
    'sebo_stok_giris_fisleri' => [['get' => []], ['sebo_stok_giris_fisleri.php?ref=500', '>ÖRNEK TEDARİKÇİ', 'Belge Toplamı', 'tablo-kart']],
    'sebo_kasa_fisleri' => [['get' => []], ['ŞAHIS', 'Devir (', '650,00', 'sebo_cari_hareketler.php?cari=66', 'tablo-kart']],
    'sebo_cari_hareketler' => [['get' => []], ['sebo_cari_hareketler.php?cari=66', 'Toplam USD', '5.000,00 (B)', 'tablo-kart']],
];
foreach ($sayfalar as $slug => [$ek, $beklenen]) {
    $r = cari_t_istek(['dosya' => $slug . '.php', 'admin' => true] + $ek);
    $eksik = array_values(array_filter($beklenen, fn($x) => !str_contains($r['govde'], $x)));
    ok("$slug: yönetici açılır, beklenen içerik", $r['hata'] === null && $eksik === [], (string)$r['hata'] . ' eksik: ' . json_encode($eksik, JSON_UNESCAPED_UNICODE));
    ok("$slug: sayfada yazma yok (form POST yok)", !preg_match('/method="post"/i', $r['govde']));
    ok("$slug: ilgisiz izinli rol (diğer SEBO aynaları, Cari/Kasa, users.admin …) KAPALI", $yasak(cari_t_istek(['dosya' => $slug . '.php', 'admin' => false, 'perms' => $ilgisiz])));
    $r = cari_t_istek(['dosya' => $slug . '.php', 'admin' => false, 'perms' => ["muhasebe.$slug.read"]]);
    ok("$slug: yalnız muhasebe.$slug.read ile açılır", $r['hata'] === null && $r['kod'] !== 403, (string)$r['hata']);
    ok("$slug: menüde SEBO grubunda + 3B ikon + katalogda yalnız Gör", isset(nav_muhasebe_gruplari()['sebo'][2][$slug . '.php']) && is_file($ROOT . "/assets/nav-icons/3d/$slug.png")
        && isset(muhasebe_rol_katalog()["muhasebe.$slug.read"]) && !isset(muhasebe_rol_katalog()["muhasebe.$slug.edit"]));
}
$r = cari_t_istek(['dosya' => 'sebo_stok_giris_fisleri.php', 'admin' => true, 'get' => ['ref' => '500']]);
ok('stok giriş ayrıntısı: satırlar, KG tam sayı, tutarlılık ✓, fatura tipi YOK', $r['hata'] === null && str_contains($r['govde'], 'Satırlar (1)') && str_contains($r['govde'], '>1200<')
    && str_contains($r['govde'], '✓ Matrah = Ara toplam + Rüsum') && !str_contains($r['govde'], '✗') && !str_contains($r['govde'], 'Fatura tipi'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_cari_hareketler.php', 'admin' => true, 'get' => ['cari' => '66']]);
ok('ekstre ekranı: TL + USD ayrı bölüm, kasa/stok giriş belgesine bağlantı (izinle), eşleşen kart', $r['hata'] === null && str_contains($r['govde'], 'Ekstre — TL') && str_contains($r['govde'], 'Ekstre — USD')
    && str_contains($r['govde'], 'sebo_stok_giris_fisleri.php?ref=500') && str_contains($r['govde'], 'sebo_kasa_fisleri.php?belge=901') && str_contains($r['govde'], 'Kur'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_cari_hareketler.php', 'admin' => false, 'perms' => ['muhasebe.sebo_cari_hareketler.read'], 'get' => ['cari' => '66']]);
ok('yalnız cari hareketleri izni: belge numarası görünür ama diğer aynalara BAĞLANTI yok', $r['hata'] === null && str_contains($r['govde'], '>77<')
    && !str_contains($r['govde'], 'sebo_stok_giris_fisleri.php?ref=') && !str_contains($r['govde'], 'sebo_kasa_fisleri.php?belge='));
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.cari.read', 'muhasebe.kasa.read', 'muhasebe.sebo_alis_faturalari.read']);
ok('varsayılan KAPALI: eski izinlerden türetilmez, tohumda yok', !array_filter($genis, fn($p) => preg_match('/sebo_(stok_giris|kasa|cari_hareket)/', $p))
    && !preg_match("/'muhasebe\\.sebo_(stok_giris|kasa|cari_hareket)/", (string)file_get_contents($ROOT . '/config/helpers.php')));
ok('menü sırası: Alış → (Satış) → Stok Giriş → … → Kasa → … → Cari Hareketleri (v658 ek aynalar araya girer)', (function (): bool {
    $s = array_keys(nav_muhasebe_gruplari()['sebo'][2]);
    $p = static fn(string $f) => array_search($f, $s, true);
    return $p('sebo_alis_faturalari.php') !== false && $p('sebo_alis_faturalari.php') < $p('sebo_stok_giris_fisleri.php')
        && $p('sebo_stok_giris_fisleri.php') < $p('sebo_kasa_fisleri.php') && $p('sebo_kasa_fisleri.php') < $p('sebo_cari_hareketler.php')
        && $p('sebo_cari_hareketler.php') + 1 === $p('sebo_esleme.php');
})());

echo "\n=== 8. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['sebo_stok_giris_fisleri.php', 'sebo_kasa_fisleri.php', 'sebo_cari_hareketler.php', 'config/sebo_kasa_core.php', 'config/sebo_cari_hareket_core.php', 'config/sebo_alis_ui.php'] as $f) {
    ok("$f: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($f)));
}
foreach (['sebo_stok_giris_fisleri.php' => 'sebo_stok_giris_fisleri', 'sebo_kasa_fisleri.php' => 'sebo_kasa_fisleri', 'sebo_cari_hareketler.php' => 'sebo_cari_hareketler'] as $f => $slug) {
    ok("$f: kapı satırı birebir", str_contains((string)file_get_contents($ROOT . '/' . $f), "if (!muhasebe_sayfa_can('$slug')) { forbidden(); }"));
}
$sorgular = [
    'stok giriş başlık' => 'SELECT ' . SEBO_ALIS_BASLIK_KOLON . ' FROM STOKGIRISFISI F WHERE F.REF > ?',
    'stok giriş detay' => 'SELECT ' . SEBO_ALIS_DETAY_KOLON . ' FROM STOKGIRISFISIDETAY D WHERE D.BELGE_REF IN (?)',
    'kasa' => 'SELECT ' . SEBO_KASA_KOLON . ' FROM KASAHAREKET K WHERE K.REF > ?',
    'cari hareket' => 'SELECT ' . SEBO_CARI_HAREKET_KOLON . ' FROM CARIHAREKET C WHERE C.REF > ?',
    'cari gunce' => "SELECT MAX(REF) AS M FROM GUNCE WHERE BELGE_TIPI NOT IN ('PF', 'AY', 'SD', 'TR')",
];
foreach ($sorgular as $ad => $q) {
    try { SeboSqlBekcisi::dogrula($q); $__ok = true; } catch (SeboHata $e) { $__ok = false; }
    ok("bekçi: $ad sorgusunu kabul eder", $__ok);
}
foreach (['UPDATE KASAHAREKET SET GIREN = 0', 'DELETE FROM CARIHAREKET', 'UPDATE STOKGIRISFISI SET ACIKLAMA = ?'] as $q) {
    try { SeboSqlBekcisi::dogrula($q); $__ok = false; } catch (SeboHata) { $__ok = true; }
    ok("bekçi: yazma reddedilir ($q)", $__ok);
}
ok('cari GUNCE sonu palet fişi / araç yükleme / dönüşüm / transferi saymaz', SEBO_CARI_ETKISIZ_GUNCE_TIPLERI === ['PF', 'AY', 'SD', 'TR'] && SEBO_STOK_GIRIS_GUNCE_TIPI === 'SG' && SEBO_KASA_GUNCE_TIPI === 'KF');
ok('ajan sürümü 1.33.0 (stok giriş + kasa + cari hareketleri aynası)', SEBO_AJAN_SURUM === '1.33.0');

siparis_test_bitir();
