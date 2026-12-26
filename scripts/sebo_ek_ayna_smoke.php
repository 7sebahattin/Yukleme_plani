<?php
// =========================================================
// scripts/sebo_ek_ayna_smoke.php — SEBO v658 aynaları testi: SATIŞ FATURASI + EK AYNALAR (çek dekontu · dövizli cari fiş · stok dönüşüm · transfer)
// (Firebird GEREKMEZ; dosya tabanlı geçici SQLite)
//   1 şema (9 tablo) · 2 ajan uçtan uca (sahte SEBO: satış GUNCE 'SF'; ek aynalar imzayla tam okuma, imza aynıysa okunmaz, değişince
//   yeniden okunur, SEBO'da silinen aynadan kalkar) · 3 güvenlik (sayım, boş tur, doğrulama) · 4 çek pozisyonu · 5 dönüşüm/transfer
//   denetimi · 6 yetki kapıları + ekran · 7 cari ekstre bağlantıları · 8 statik (okuyucu SQL ↔ site sözleşmesi, bekçi).
//   Gerçek SEBO kopyasıyla doğrulama (2026-12-15): çek 36 / hareket 39 (3 ciro), dövizli fiş 43 (TL/USD/EUR/GBP toplamları birebir),
//   stok dönüşüm 18 / 124 satır (tüm kurallar ✓), transfer 2 / 8, satış faturası 11 (12 kural ✓); docs/SEBO_EK_AYNALAR.md.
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
$EK_TABLOLAR = ['sebo_cek_dekontlari', 'sebo_cek_hareketleri', 'sebo_dovizli_fisler', 'sebo_stok_donusumleri', 'sebo_stok_donusum_detaylari', 'sebo_transfer_fisleri', 'sebo_transfer_detaylari'];

echo "=== 1. Şema ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
ok('kurulum öncesi satış + ek aynalar hazır değil', !sebo_satis_hazir($db) && !sebo_ek_ayna_hazir($db, 'cek') && !sebo_ek_ayna_hazir($db, 'transfer'));
$r = sebo_kopru_migrate($db);
$yeni = array_column(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu'), 'tablo');
$beklenen = array_merge(['sebo_satis_faturalari', 'sebo_satis_fatura_detaylari'], $EK_TABLOLAR);
ok('migrate: 9 yeni ayna tablosu', count(array_intersect($beklenen, $yeni)) === 9, json_encode(array_values(array_diff($beklenen, $yeni))));
$ddl = implode("\n", sebo_satis_tablolar() + sebo_ek_ayna_tablolar());
ok('hazır; DDL ALTER / FOREIGN KEY / DROP yok; satış şeması alışın eşi (kendi dizin adlarıyla)', sebo_satis_hazir($db) && array_filter(array_keys(sebo_ek_ayna_moduller()), fn($m) => !sebo_ek_ayna_hazir($db, $m)) === []
    && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', $ddl) && str_contains($ddl, 'uq_sebosf_ref') && !str_contains($ddl, '_seboaf') && str_contains($ddl, 'uq_sebock_ref') && str_contains($ddl, 'idx_sebockh_bag'));
ok('ek ayna tablosu yalnız sözleşmedeki kolonlar + sebo_ref/ozet_hash/tam_kimlik', (function () use ($db): bool {
    foreach (sebo_ek_ayna_kumeler() as $k) {
        $kol = array_column($db->query("PRAGMA table_info({$k['tablo']})")->fetchAll(PDO::FETCH_ASSOC), 'name');
        if ($kol !== array_merge(['id', 'sebo_ref'], array_keys($k['kolonlar']), ['ozet_hash', 'tam_kimlik', 'ilk_gorulme', 'son_gorulme'])) return false;
    }
    return true;
})());
$mg = (string)file_get_contents($ROOT . '/migrate.php');
ok('migrate.php kartı satış + ek aynaları gösterir', str_contains($mg, 'sebo_satis_hazir($pdo)') && str_contains($mg, 'sebo_ek_ayna_hazir($pdo'));
$anahtar = sebo_kopru_anahtar_uret($db, 1);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);

echo "\n=== 2. Ajan uçtan uca (sahte SEBO) ===\n";
class SahteEk implements SeboKartKaynagi, SeboSatisKaynagi, SeboEkAynaKaynagi
{
    public array $kart = [];
    public array $sf = [];
    public array $sfDet = [];
    public array $gunce = [];
    /** @var array<string,array<int,array<string,mixed>>> küme → REF → satır */
    public array $ek = [];
    public int $okuma = 0;
    public function kartHam(string $tur): array { return $this->kart[$tur] ?? []; }
    public function kullanimHam(): array { return []; }
    public function gunceSonRef(): int { return $this->gunce ? max(array_column($this->gunce, 'REF')) : 0; }
    public function satisGunce(int $sonra, int $limit): array
    {
        return array_slice(array_values(array_filter($this->gunce, static fn(array $g): bool => $g['T'] === 'SF' && $g['REF'] > $sonra)), 0, $limit);
    }
    public function satisBasliklarAralik(int $sonra, int $limit): array { ksort($this->sf); return array_slice(array_values(array_filter($this->sf, static fn(array $b): bool => $b['REF'] > $sonra)), 0, $limit); }
    public function satisBasliklarRef(array $refler): array { $o = []; foreach ($refler as $x) if (isset($this->sf[$x])) $o[] = $this->sf[$x]; return $o; }
    public function satisDetaylar(array $b): array { return array_values(array_filter($this->sfDet, static fn(array $d): bool => in_array((int)$d['BAG'], $b, true))); }
    public function ekAynaImza(string $modul): string
    {
        $v = [];
        foreach ($this->ek as $kume => $satir) if ($kume === $modul || str_starts_with($kume, $modul . '_')) $v[$kume] = $satir;
        return sha1($modul . json_encode($v));
    }
    public function ekAynaSatirlar(string $kume, int $sonra, int $limit): array
    {
        if ($sonra === 0) $this->okuma++;
        $l = $this->ek[$kume] ?? [];
        ksort($l);
        return array_slice(array_values(array_filter($l, static fn(array $r): bool => $r['REF'] > $sonra)), 0, $limit);
    }
}
$bugun = date('Y-m-d');
$vade30 = date('Y-m-d', strtotime('+30 days'));
$vade60 = date('Y-m-d', strtotime('+60 days'));
$s = new SahteEk();
$s->kart = [
    'cari' => [['REF' => 66, 'KODU' => 'T066', 'ADI' => 'ÖRNEK TEDARİKÇİ', 'TIP_REF' => 2, 'PASIF' => 0], ['REF' => 70, 'KODU' => 'M070', 'ADI' => 'ÖRNEK ALICI', 'TIP_REF' => 1, 'PASIF' => 0],
        ['REF' => 90, 'KODU' => 'M090', 'ADI' => 'ÖRNEK MÜŞTERİ', 'TIP_REF' => 1, 'PASIF' => 0]],
    'stok' => [['REF' => 121, 'KODU' => 'AYVA', 'ADI' => 'AYVA DÖKME', 'TIP_REF' => 1, 'PASIF' => 0], ['REF' => 122, 'KODU' => 'AYVAE', 'ADI' => 'AYVA EKSTRA', 'TIP_REF' => 1, 'PASIF' => 0]],
    'ambalaj' => [['REF' => 5, 'KODU' => 'K1', 'ADI' => 'PLASTİK KASA', 'DARA' => 1]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']], 'depo' => [['REF' => 1, 'ADI' => 'ANA DEPO'], ['REF' => 3, 'ADI' => 'SOĞUK DEPO']],
];
// Satış faturası (alış faturasıyla aynı satır sözleşmesi)
$s->sfDet = [['REF' => 7001, 'BAG' => 700, 'SATIR_NO' => 1, 'STOK_REF' => 121, 'MUSTAHSIL_REF' => 0, 'KAP_REF' => null, 'ADET' => '0', 'BIRIM_REF' => 2, 'BIRIM_KODU' => 'KG  ',
    'MIKTAR' => '1000', 'BRM_CARPAN' => '0', 'ILK_FIYAT' => '20', 'FIYAT' => '20', 'INDIRIM_ORANI1' => '0', 'INDIRIM_ORANI2' => '0', 'INDIRIM_ORANI3' => '0', 'INDIRIM_TUTARI1' => '0',
    'INDIRIM_TUTARI2' => '0', 'INDIRIM_TUTARI3' => '0', 'RUSUM_ORANI' => '0', 'RUSUM_TUTARI' => '0', 'KDV_ORANI' => '1', 'KDV_TUTARI' => '200', 'KDV_TEV_ORANI' => '0', 'KDV_TEV_TUTARI' => '0',
    'BURUT_TUTAR' => '20000', 'NET_TUTAR' => '20200', 'MARKA' => null, 'PARTI_NO' => null, 'ACIKLAMA' => null, 'GTN' => null]];
$s->sf = [700 => ['REF' => 700, 'TARIH' => $bugun, 'BELGE_NO' => 501, 'SAYFA' => 1, 'CARI_REF' => 70, 'FATURA_TIPI' => 1, 'E_FATURA_REF' => null, 'E_PROFIL' => '', 'E_BELGETIPI' => '',
    'IRSALIYE_NO' => '', 'IRSALIYE_TARIHI' => $bugun, 'BURUT_TOPLAM' => 20000, 'INDIRIM_TOPLAMI' => 0, 'ARA_TOPLAM' => 20000, 'RUSUM_TOPLAMI' => 0, 'MATRAH_TOPLAMI' => 20000,
    'KDV_TOPLAMI' => 200, 'KDV_TEV_TOPLAMI' => 0, 'NET_TOPLAM' => 20200, 'FATURA_TOPLAMI' => 20200, 'BELGE_TOPLAMI' => 20200, 'ILK_TAHSILAT' => 0, 'TAHSIL_KASA_REF' => 0, 'TAHSIL_POS_REF' => 0,
    'DOVIZ_KURU' => 0, 'ACIKLAMA' => 'YURT İÇİ SATIŞ  ', 'DEPO_REF' => 1, 'SUBE_REF' => 1, 'IADE' => 0, 'IADE_BELGE_NO' => '', 'IADE_BELGE_TARIHI' => null, 'VADE' => $bugun,
    'USER_NAME' => 'SEBOKUL1  ', 'USER_ACT' => 'Eklendi   ', 'USER_TIME' => $bugun . ' 09:00:00']];
$s->gunce = [['REF' => 300, 'T' => 'SF', 'BELGE_REF' => 700, 'USER_ACT' => 'Eklendi']];
// Ek aynalar: Firebird kolon adlarıyla (büyük harf, CHAR dolgulu)
$kul = static fn(string $act = 'Eklendi   ') => ['USER_NAME' => 'SEBOKUL1  ', 'USER_ACT' => $act, 'USER_TIME' => $bugun . ' 10:00:00'];
$cek = static fn(int $ref, int $no, int $cari, float $giren, float $cikan, string $vade, string $evrak, string $act = 'Eklendi   ') => ['REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $no,
    'BELGE_TIPI' => 'CK  ', 'CARI_REF' => $cari, 'GIREN' => (string)$giren, 'CIKAN' => (string)$cikan, 'BANKA_REF' => 0, 'VADE' => $vade, 'EVRAK_NO' => $evrak . '     ', 'SUBE_REF' => 1,
    'ACIKLAMA' => 'ÇEK ' . $evrak . '   ', 'ACIKLAMA2' => '    ', 'DEVIR' => 0] + $kul($act);
$ch = static fn(int $ref, int $belge, int $tip, int $cari, int $ilk) => ['REF' => $ref, 'BELGE_REF' => $belge, 'TARIH' => $bugun, 'ISLEM_TIPI' => $tip, 'CARI_REF' => $cari, 'KASA_REF' => null,
    'ILKDEKONT' => $ilk, 'ACIKLAMA' => '', 'SUBE_REF' => 1] + $kul();
$dc = static fn(int $ref, int $no, int $cari, float $giren, float $cikan, int $dovRef, string $dov, int $etkisiz = 0) => ['REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $no, 'BELGE_TIPI' => 'DC',
    'CARI_REF' => $cari, 'GIREN' => (string)$giren, 'CIKAN' => (string)$cikan, 'OZEL_KODU' => '   ', 'TANIM_REF' => 1, 'SUBE_REF' => 1, 'ACIKLAMA' => 'HESAP DÜZELTME   ', 'ACIKLAMA2' => '',
    'HAREKET_SINIFI' => 0, 'ETKISIZ' => $etkisiz, 'DOV_REF' => $dovRef, 'DOV_KODU' => $dov . '                     ', 'DOV_KURU' => '1.0000', 'DOV_GIREN' => (string)$giren, 'DOV_CIKAN' => (string)$cikan] + $kul();
$sd = static fn(int $ref, int $no, float $adet, float $safi, float $tutar) => ['REF' => $ref, 'TARIH' => $bugun, 'BELGE_NO' => $no, 'STOK_REF' => 121, 'CARI_REF' => 66, 'ACIKLAMA' => '', 'ACIKLAMA2' => '',
    'SUBE_REF' => 1, 'ADET' => (string)$adet, 'DARALI' => (string)$safi, 'DARA' => '0', 'SAFI' => (string)$safi, 'FIYAT' => '25', 'TUTAR' => (string)$tutar] + $kul('Degişti   ');
$sdd = static fn(int $ref, int $belge, float $adet, float $darali, float $dara, float $safi) => ['REF' => $ref, 'BELGE_REF' => $belge, 'CARI_REF' => 0, 'STOK_REF' => 122, 'AMBALAJ_REF' => 5,
    'AMB_DARA' => '1', 'ADET' => $adet, 'DARALI' => (string)$darali, 'DARA' => (string)$dara, 'SAFI' => (string)$safi, 'FIYAT' => '25', 'TUTAR' => (string)round($safi * 25, 2)];
$s->ek = [
    'cek' => [2 => $cek(2, 1, 66, 0, 2000000, $vade60, '2026914'), 5 => $cek(5, 2, 90, 10000, 0, $vade30, 'A0005'), 6 => $cek(6, 3, 90, 5000, 0, $vade30, 'A0006', 'İptal     ')],
    'cek_hareket' => [2 => $ch(2, 2, 1, 66, 1), 5 => $ch(5, 5, 1, 90, 1), 16 => $ch(16, 5, 8, 70, 0)],
    'dovizli_fis' => [1 => $dc(1, 3, 66, 27900, 0, 3, 'EUR'), 2 => $dc(2, 4, 66, 0, 100, 2, 'USD'), 3 => $dc(3, 5, 70, 50, 0, 1, 'TL', 1)],
    'stok_donusum' => [69 => $sd(69, 30, 100, 1000, 25000), 70 => $sd(70, 31, 10, 999, 2500)],
    'stok_donusum_detay' => [306 => $sdd(306, 69, 60, 610, 10, 600), 307 => $sdd(307, 69, 40, 400, 0, 400), 308 => $sdd(308, 70, 10, 100, 0, 100)],
    'transfer' => [6 => ['REF' => 6, 'TARIH' => $bugun, 'BELGE_NO' => 1, 'BELGE_TOPLAMI' => '0.0000', 'GONDEREN_SUBE_REF' => 1, 'GONDEREN_DEPO_REF' => 1, 'ALAN_SUBE_REF' => 1,
        'ALAN_DEPO_REF' => 3, 'ACIKLAMA' => '55TD785   ', 'SUBE_REF' => 1] + $kul(), 12 => ['REF' => 12, 'TARIH' => $bugun, 'BELGE_NO' => 2, 'BELGE_TOPLAMI' => '75000', 'GONDEREN_SUBE_REF' => 1,
        'GONDEREN_DEPO_REF' => 1, 'ALAN_SUBE_REF' => 1, 'ALAN_DEPO_REF' => 3, 'ACIKLAMA' => '', 'SUBE_REF' => 1] + $kul('İptal     ')],
    'transfer_detay' => [61 => ['REF' => 61, 'BELGE_REF' => 6, 'SATIR_NO' => 1, 'STOK_REF' => 121, 'ADET' => '0.00', 'MIKTAR' => '135.00', 'ILK_FIYAT' => '0', 'FIYAT' => '0', 'NET_TUTAR' => '0',
        'PARTI_NO' => null, 'ACIKLAMA' => null], 62 => ['REF' => 62, 'BELGE_REF' => 6, 'SATIR_NO' => 2, 'STOK_REF' => 122, 'ADET' => '0.00', 'MIKTAR' => '190.00', 'ILK_FIYAT' => '0', 'FIYAT' => '0',
        'NET_TUTAR' => '0', 'PARTI_NO' => 'P-7', 'ACIKLAMA' => null]],
];

$sahteSaat = (float)time();
$durum = sys_get_temp_dir() . '/sebo_ajan_ek_' . getmypid() . '.json';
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
ok('nabız: satış hazır + gunce null; ek_ayna her modül için {hazir:true, imza:null}', $nb['satis_hazir'] === true && $nb['satis_gunce'] === null
    && array_keys($nb['ek_ayna']) === ['cek', 'cari_dekont', 'dovizli_fis', 'stok_donusum', 'transfer'] && $nb['ek_ayna']['cek'] === ['hazir' => true, 'imza' => null], json_encode($nb['ek_ayna'] ?? null));
$t = $ajan->tur();
ok('ilk tur: satış tam 1 · çek tam 6 · dövizli tam 3 · dönüşüm tam 5 · transfer tam 4', ($t['ozet']['satis'] ?? '') === 'tam 1' && ($t['ozet']['ek_cek'] ?? '') === 'tam 6'
    && ($t['ozet']['ek_dovizli_fis'] ?? '') === 'tam 3' && ($t['ozet']['ek_stok_donusum'] ?? '') === 'tam 5' && ($t['ozet']['ek_transfer'] ?? '') === 'tam 4', json_encode($t['ozet']));
ok('satış aynası: fatura + satır; alış aynasına YAZILMAZ; nokta = GUNCE sonu (300)', (int)$tek('SELECT COUNT(*) FROM sebo_satis_faturalari') === 1 && (int)$tek('SELECT COUNT(*) FROM sebo_satis_fatura_detaylari') === 1
    && (int)$tek('SELECT COUNT(*) FROM sebo_alis_faturalari') === 0 && sebo_alis_gunce_konum($db, 'satis') === 300 && sebo_alis_gunce_konum($db) === null);
$c = $sql('SELECT * FROM sebo_cek_dekontlari WHERE sebo_ref = 2')->fetch(PDO::FETCH_ASSOC);
ok('çek aynası: kırpılmış evrak no / tip, tutar, vade', $c['evrak_no'] === '2026914' && $c['belge_tipi'] === 'CK' && (float)$c['cikan'] === 2000000.0 && $c['vade'] === $vade60 && $c['aciklama2'] === '', json_encode($c, JSON_UNESCAPED_UNICODE));
ok('dövizli fiş aynası: döviz adı kırpılır (EUR), etkisiz bayrağı', $tek('SELECT dov_kodu FROM sebo_dovizli_fisler WHERE sebo_ref = 1') === 'EUR' && (int)$tek('SELECT etkisiz FROM sebo_dovizli_fisler WHERE sebo_ref = 3') === 1);
ok('imzalar sitede saklandı (nabız sonraki turda iletir)', sebo_ek_ayna_imza($db, 'cek') === $s->ekAynaImza('cek') && sebo_ek_ayna_imza($db, 'transfer') === $s->ekAynaImza('transfer'));
ok('gövde sınırın altında; ajan sayfası istek azamisinin altında', max(array_map('strlen', $govdeler)) < SEBO_KOPRU_GOVDE_AZAMI && SEBO_AJAN_EK_AYNA_SAYFA <= SEBO_EK_AYNA_ISTEK_AZAMI);

$sahteSaat += 60;
$okuma = $s->okuma;
$t = $ajan->tur();
ok('ikinci tur: imza aynı → ek aynalar OKUNMAZ, satış değişmedi', ($t['ozet']['satis'] ?? '') === 'degisiklik_yok' && ($t['ozet']['ek_cek'] ?? '') === 'degisiklik_yok'
    && ($t['ozet']['ek_transfer'] ?? '') === 'degisiklik_yok' && $s->okuma === $okuma, json_encode($t['ozet']));

// Çek hareketi GUNCE'ye düşmez: yalnız imza değişir. Çek 6 SEBO'dan silindi. Dönüşüm 70 düzeltildi.
$s->ek['cek_hareket'][17] = $ch(17, 2, 3, 66, 0);   // verilen çek 2 bankadan ödendi
unset($s->ek['cek'][6]);
$s->ek['stok_donusum'][70] = $sd(70, 31, 10, 100, 2500);
$sahteSaat += 60;
$t = $ajan->tur();
ok('değişen modüller yeniden TAM okunur (çek, dönüşüm); değişmeyenler okunmaz', ($t['ozet']['ek_cek'] ?? '') === 'tam 6' && ($t['ozet']['ek_stok_donusum'] ?? '') === 'tam 5'
    && ($t['ozet']['ek_dovizli_fis'] ?? '') === 'degisiklik_yok' && ($t['ozet']['ek_transfer'] ?? '') === 'degisiklik_yok', json_encode($t['ozet']));
ok('SEBO\'da silinen çek aynadan KALKAR; yeni hareket gelir; düzeltilen dönüşüm güncellenir', (int)$tek('SELECT COUNT(*) FROM sebo_cek_dekontlari WHERE sebo_ref = 6') === 0
    && (int)$tek('SELECT COUNT(*) FROM sebo_cek_hareketleri WHERE sebo_ref = 17') === 1 && (float)$tek('SELECT safi FROM sebo_stok_donusumleri WHERE sebo_ref = 70') === 100.0);
$sahteSaat += SEBO_AJAN_TAM_ARALIK_SN + 1;
$t = $ajan->tur();
ok('günde bir: imza aynı olsa da ek aynalar yeniden tam okunur', ($t['ozet']['ek_dovizli_fis'] ?? '') === 'tam 3' && ($t['ozet']['ek_transfer'] ?? '') === 'tam 4', json_encode($t['ozet']));
$durumOzet = sebo_ek_ayna_durum($db, 'cek');
ok('ekran durumu: kayıt sayısı + son tam okuma + özet', $durumOzet['kayit'] === 2 && $durumOzet['son_tam'] !== null && str_contains($durumOzet['ozet'], 'cek_hareket 4'), json_encode($durumOzet));

echo "\n=== 3. Güvenlik ===\n";
$istek = static function (array $veri) use ($db, $anahtar): array {
    $sayac = (int)$db->query('SELECT son_sayac FROM sebo_kopru WHERE id = 1')->fetchColumn() + 1;
    $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE);
    return sebo_kopru_istek($db, ['x-sebo-zaman' => (string)time(), 'x-sebo-sayac' => (string)$sayac, 'x-sebo-imza' => sebo_kopru_imza($anahtar, time(), $sayac, $govde)], $govde, time(), '127.0.0.1');
};
$say = static fn(): int => array_sum(array_map(fn($t) => (int)$tek("SELECT COUNT(*) FROM $t"), $EK_TABLOLAR));
$once = $say();
$imzaOnce = sebo_ek_ayna_imza($db, 'cek');
$imza = str_repeat('a', 40);
ok('ek_ayna_bitti: bir kümede sayı tutmazsa 422, hiçbir satır silinmez, imza değişmez',
    $istek(['islem' => 'ek_ayna_bitti', 'modul' => 'cek', 'tam_kimlik' => 'Tsahte00001', 'imza' => $imza, 'okunan' => ['cek' => 0, 'cek_hareket' => 0]])['kod'] === 422
    && $say() === $once && sebo_ek_ayna_imza($db, 'cek') === $imzaOnce);
$istek(['islem' => 'ek_ayna', 'modul' => 'cek', 'kume' => 'cek_hareket', 'tam_kimlik' => 'Tyarim00001', 'satirlar' => [['ref' => 2, 'belge_ref' => 2, 'tarih' => $bugun, 'islem_tipi' => 1, 'ilkdekont' => 1]]]);
ok('ek_ayna_bitti: başlık kümesinden hiç satır okunmadıysa (boş tur) ayna korunur — 422',
    $istek(['islem' => 'ek_ayna_bitti', 'modul' => 'cek', 'tam_kimlik' => 'Tyarim00001', 'imza' => $imza, 'okunan' => ['cek' => 0, 'cek_hareket' => 1]])['kod'] === 422
    && (int)$tek('SELECT COUNT(*) FROM sebo_cek_dekontlari') === 2);
ok('ek_ayna_bitti: eksik küme sayısı / bozuk imza / bilinmeyen modül 422', $istek(['islem' => 'ek_ayna_bitti', 'modul' => 'cek', 'tam_kimlik' => 'Tsahte00001', 'imza' => $imza, 'okunan' => ['cek' => 2]])['kod'] === 422
    && $istek(['islem' => 'ek_ayna_bitti', 'modul' => 'cek', 'tam_kimlik' => 'Tsahte00001', 'imza' => 'XYZ', 'okunan' => ['cek' => 2, 'cek_hareket' => 4]])['kod'] === 422
    && $istek(['islem' => 'ek_ayna_bitti', 'modul' => 'kasa', 'tam_kimlik' => 'Tsahte00001', 'imza' => $imza, 'okunan' => []])['kod'] === 422);
$bozuk = static fn(string $modul, string $kume, array $deg, string $kimlik = 'Tbozuk00001'): int => $istek(['islem' => 'ek_ayna', 'modul' => $modul, 'kume' => $kume, 'tam_kimlik' => $kimlik,
    'satirlar' => [array_merge(['ref' => 90000, 'tarih' => '2026-12-01'], $deg)]])['kod'];
ok('doğrulama: bozuk ref / tarih / tutar / tam sayı / kimlik / modülde olmayan küme 422, hiçbir şey yazılmaz', $bozuk('cek', 'cek', ['ref' => 0]) === 422 && $bozuk('cek', 'cek', ['tarih' => '2026-13-40']) === 422
    && $bozuk('cek', 'cek', ['giren' => '1,5']) === 422 && $bozuk('dovizli_fis', 'dovizli_fis', ['cari_ref' => 'x']) === 422 && $bozuk('cek', 'cek', [], 'kısa') === 422
    && $bozuk('cek', 'transfer', []) === 422 && $bozuk('transfer', 'cek', []) === 422 && $istek(['islem' => 'ek_ayna', 'modul' => 'cek', 'kume' => 'cek', 'tam_kimlik' => 'Tbozuk00001'])['kod'] === 422
    && array_sum(array_map(fn($t) => (int)$tek("SELECT COUNT(*) FROM $t WHERE sebo_ref = 90000"), $EK_TABLOLAR)) === 0);
ok('metin sözleşme uzunluğunda kesilir (evrak no 20)', $istek(['islem' => 'ek_ayna', 'modul' => 'cek', 'kume' => 'cek', 'tam_kimlik' => 'Tuzun000001',
    'satirlar' => [['ref' => 90001, 'evrak_no' => str_repeat('9', 40)]]])['kod'] === 200 && $tek('SELECT evrak_no FROM sebo_cek_dekontlari WHERE sebo_ref = 90001') === str_repeat('9', 20));
// Sonraki tam okuma yarım kalan / denemede eklenen satırları temizler
$sahteSaat += 60;
$t = $ajan->tur();
ok('imza aynıyken denemede eklenen satır kalır (ajan okumaz)', ($t['ozet']['ek_cek'] ?? '') === 'degisiklik_yok' && (int)$tek('SELECT COUNT(*) FROM sebo_cek_dekontlari WHERE sebo_ref = 90001') === 1);
$sql('UPDATE sebo_kopru SET tam_iste = 1 WHERE id = 1');
$sahteSaat += 60;
$t = $ajan->tur();
ok('tam istenince ek aynalar okunur; denemede eklenen satırlar (90001) temizlenir', ($t['ozet']['ek_cek'] ?? '') === 'tam 6' && (int)$tek('SELECT COUNT(*) FROM sebo_cek_dekontlari WHERE sebo_ref = 90001') === 0
    && (int)$tek('SELECT COUNT(*) FROM sebo_cek_dekontlari') === 2, json_encode($t['ozet']));

echo "\n=== 4. Çek pozisyonu ===\n";
$l = sebo_cek_liste($db, sebo_ek_suzgec([], null));
$poz = array_column($l['satirlar'], 'pozisyon', 'sebo_ref');
ok('pozisyon = ilk dekont dışındaki EN SON hareket (çek 2: bankadan ödendi; çek 5: ciro)', (int)$poz[2] === 3 && (int)$poz[5] === 8 && sebo_cek_pozisyon_ad(null) === 'PORTFÖYDE'
    && sebo_cek_pozisyon_ad(8) === 'CİRO EDİLDİ', json_encode($poz));
ok('liste vadeye göre; alınan/verilen toplamları', array_column($l['satirlar'], 'sebo_ref') == [5, 2] && $l['toplam']['alinan'] === 10000.0 && $l['toplam']['verilen'] === 2000000.0
    && $l['toplam']['portfoy_alinan'] === 0.0, json_encode($l['toplam']));
$s->ek['cek'][8] = $cek(8, 4, 90, 750, 0, $vade30, 'A0008');
$s->ek['cek_hareket'][18] = $ch(18, 8, 1, 90, 1);
$sahteSaat += 60;
$ajan->tur();
ok('yeni çek (yalnız ilk dekont) PORTFÖYDE; durum süzgeçleri', sebo_cek_liste($db, sebo_ek_suzgec(['durum' => 'portfoy'], null))['adet'] === 1
    && sebo_cek_liste($db, sebo_ek_suzgec(['durum' => 'kapali'], null))['adet'] === 2 && sebo_cek_liste($db, sebo_ek_suzgec(['durum' => 'verilen'], null))['adet'] === 1
    && sebo_cek_liste($db, sebo_ek_suzgec(['durum' => 'alinan'], null))['toplam']['portfoy_alinan'] === 750.0);
ok('arama: cari adı / çek no; joker değil', sebo_cek_liste($db, sebo_ek_suzgec(['ara' => 'MÜŞTERİ'], null))['adet'] === 2 && sebo_cek_liste($db, sebo_ek_suzgec(['ara' => 'A0008'], null))['adet'] === 1
    && sebo_cek_liste($db, sebo_ek_suzgec(['ara' => '%'], null))['adet'] === 0);
$d = sebo_cek_detay($db, 5);
ok('çek ayrıntısı: hareketler tarih sırasıyla, pozisyon ciro', $d !== null && count($d['hareketler']) === 2 && (int)$d['baslik']['pozisyon'] === 8 && sebo_cek_detay($db, 999) === null);

// İnceleme düzeltmeleri: iptal çek listede kalır, toplama girmez; iptal kuralı SQL = PHP; durum yazımı aynı saniyede iki kez
$s->ek['cek'][9] = $cek(9, 5, 90, 999, 0, $vade30, 'A0009', 'İPTAL     ');
$s->ek['cek_hareket'][19] = $ch(19, 9, 1, 90, 1);
$sahteSaat += 60;
$ajan->tur();
$l9 = sebo_cek_liste($db, sebo_ek_suzgec(['ara' => 'A0009'], null));
ok('iptal edilen çek listede GÖRÜNÜR (üstü çizili) ama toplama girmez; büyük harf İPTAL de iptal sayılır', $l9['adet'] === 1 && $l9['toplam']['alinan'] === 0.0
    && sebo_ek_iptal($l9['satirlar'][0]) && sebo_ek_iptal(['user_act' => 'İptal Edildi']) && !sebo_ek_iptal(['user_act' => 'Değişti   ']), json_encode($l9['toplam']));
$saniye = date('Y-m-d H:i:s');
sebo_ek_ayna_durum_yaz($db, 'ek_deneme', 1, 'x', $saniye);
sebo_ek_ayna_durum_yaz($db, 'ek_deneme', 1, 'x', $saniye);
ok('durum yazımı aynı değerle iki kez: tek satır, hata yok', (int)$tek("SELECT COUNT(*) FROM sebo_sync_state WHERE kapsam = 'ek_deneme'") === 1);

// Kalıcı SEBO hatası yalnız o modülü atlatır (tur sürer); saatte bir yeniden denenir
final class HataliEk extends SahteEk
{
    public function ekAynaImza(string $modul): string
    {
        if ($modul === 'dovizli_fis') throw new SeboHata(SeboHata::SEMA, 'Column unknown HAREKET_SINIFI');
        return parent::ekAynaImza($modul);
    }
}
$h = new HataliEk();
$h->kart = $s->kart; $h->ek = $s->ek; $h->sf = $s->sf; $h->sfDet = $s->sfDet; $h->gunce = $s->gunce;
$ajanH = new KopruAjani($anahtar, $h, $tasima, new AjanDurum($durum), static function () use (&$sahteSaat): float { return $sahteSaat; });
$sahteSaat += 60;
$t = $ajanH->tur();
ok('kalıcı SEBO hatası: yalnız o modül "hata:sema", diğer ek aynalar ve tur sürer', ($t['ozet']['ek_dovizli_fis'] ?? '') === 'hata:sema' && ($t['ozet']['hata'] ?? null) === null
    && isset($t['ozet']['ek_transfer'], $t['ozet']['maliyet']), json_encode($t['ozet']));
$sahteSaat += 60;
$t = $ajanH->tur();
ok('hatadan sonra saat dolmadan yeniden denenmez', ($t['ozet']['ek_dovizli_fis'] ?? '') === 'hata_bekliyor', json_encode($t['ozet']));

echo "\n=== 5. Dövizli fiş · dönüşüm · transfer ===\n";
$l = sebo_dovizli_liste($db, sebo_ek_suzgec([]));
ok('dövizli: para birimine göre ayrı toplam; etkisiz toplam DIŞI, listede görünür; TL önce', $l['adet'] === 3 && array_keys($l['toplam']) === ['EUR', 'USD']
    && $l['toplam']['EUR']['giren'] === 27900.0 && $l['toplam']['USD']['cikan'] === 100.0 && $l['pbler'] === ['EUR', 'TL', 'USD'], json_encode($l['toplam']));
ok('dövizli: para birimi süzgeci; bozuk değer yok sayılır', sebo_dovizli_liste($db, sebo_ek_suzgec(['durum' => 'USD']))['adet'] === 1 && sebo_dovizli_liste($db, sebo_ek_suzgec(['durum' => "x'--"]))['adet'] === 3);
$y = sebo_ek_belge_detay($db, 'stok_donusum', 69);
ok('dönüşüm 69: 5 SEBO kuralı ✓ (adet/safi/tutar toplamı, safi = daralı − dara, tutar = safi × fiyat)', $y !== null && count($y['denetim']) === 5 && array_filter($y['denetim'], fn($x) => !$x['ok']) === [],
    json_encode($y['denetim'] ?? null, JSON_UNESCAPED_UNICODE));
$sql('UPDATE sebo_stok_donusum_detaylari SET tutar = 1 WHERE sebo_ref = 306');
$y = sebo_ek_belge_detay($db, 'stok_donusum', 69);
ok('bozuk satır tutarı ✗ olarak yakalanır (tutar toplamı + satır kuralı)', count(array_filter($y['denetim'], fn($x) => !$x['ok'])) === 2);
$sql('UPDATE sebo_stok_donusum_detaylari SET tutar = 15000 WHERE sebo_ref = 306');
$l = sebo_ek_belge_liste($db, 'stok_donusum', sebo_ek_suzgec([]));
ok('dönüşüm listesi: toplamlar + çıktı satırı sayısı', $l['adet'] === 2 && $l['toplam']['safi'] === 1100.0 && (int)array_column($l['satirlar'], 'satir_say', 'sebo_ref')[69] === 2, json_encode($l['toplam']));
$l = sebo_ek_belge_liste($db, 'transfer', sebo_ek_suzgec([]));
ok('transfer listesi: miktar satırlardan (325); iptal toplama girmez', $l['adet'] === 2 && $l['toplam']['miktar'] === 325.0 && $l['toplam']['belge'] === 1.0
    && (float)array_column($l['satirlar'], 'miktar_toplam', 'sebo_ref')[6] === 325.0, json_encode($l['toplam']));
$y = sebo_ek_belge_detay($db, 'transfer', 12);
ok('iptal transfer: satırsız, denetim yok', $y !== null && $y['satirlar'] === [] && $y['denetim'] === []);
ok('süzgeç: tarih/belge/arama/sayfa güvenli', sebo_ek_suzgec(['bas' => "2026-01-01' OR 1", 'belge' => '1 OR 1', 'sayfa' => '-5'])['bas'] === '' && sebo_ek_suzgec(['belge' => '1 OR 1'])['belge'] === ''
    && sebo_ek_suzgec(['sayfa' => '-5'])['sayfa'] === 1 && sebo_ek_suzgec([], null)['bas'] === '' && sebo_ek_suzgec([])['bas'] === date('Y-m-d', strtotime('-365 days')));

echo "\n=== 6. Yetki kapıları + ekran ===\n";
$ilgisiz = ['records.read', 'records.write', 'users.admin', 'reports.export', 'muhasebe.cari.read', 'muhasebe.cek_dekontu.read', 'muhasebe.cek_senet.read', 'muhasebe.dovizli_cari_fis.read',
    'muhasebe.stok_donusum_fisleri.read', 'muhasebe.transfer_fisleri.read', 'muhasebe.satis_faturalari.read', 'muhasebe.sebo_alis_faturalari.read', 'muhasebe.sebo_kasa_fisleri.read',
    'muhasebe.sebo_cari_hareketler.read', 'muhasebe.sebo_esleme.read', 'siparis.read'];
$sayfalar = [
    'sebo_satis_faturalari' => [['get' => []], ['sebo_satis_faturalari.php?ref=700', '>ÖRNEK ALICI', 'Tahsil Edilecek', 'tablo-kart']],
    'sebo_cek_dekontu' => [['get' => []], ['sebo_cek_dekontu.php?ref=5', 'CİRO EDİLDİ', 'BANKADAN TAH./ÖDE.', 'PORTFÖYDE', '2.000.000,00', 'tablo-kart']],
    'sebo_dovizli_cari_fisleri' => [['get' => []], ['<b>EUR</b> giren 27.900,00', 'Etkisiz', 'Giren (cari alacak)', 'tablo-kart']],
    'sebo_stok_donusum_fisleri' => [['get' => []], ['sebo_stok_donusum_fisleri.php?ref=69', 'AYVA DÖKME', 'Çıktı Satırı', 'tablo-kart']],
    'sebo_transfer_fisleri' => [['get' => []], ['sebo_transfer_fisleri.php?ref=6', 'SOĞUK DEPO', 'taşınan miktar <b>325</b>', 'İptal', 'tablo-kart']],
];
foreach ($sayfalar as $slug => [$ek, $beklenen]) {
    $r = cari_t_istek(['dosya' => $slug . '.php', 'admin' => true] + $ek);
    $eksik = array_values(array_filter($beklenen, fn($x) => !str_contains($r['govde'], $x)));
    ok("$slug: yönetici açılır, beklenen içerik", $r['hata'] === null && $eksik === [], (string)$r['hata'] . ' eksik: ' . json_encode($eksik, JSON_UNESCAPED_UNICODE));
    ok("$slug: sayfada yazma yok (form POST yok)", !preg_match('/method="post"/i', $r['govde']));
    ok("$slug: ilgisiz izinli rol (eski muhasebe sayfaları, diğer SEBO aynaları, users.admin …) KAPALI", $yasak(cari_t_istek(['dosya' => $slug . '.php', 'admin' => false, 'perms' => $ilgisiz])));
    $r = cari_t_istek(['dosya' => $slug . '.php', 'admin' => false, 'perms' => ["muhasebe.$slug.read"]]);
    ok("$slug: yalnız muhasebe.$slug.read ile açılır", $r['hata'] === null && $r['kod'] !== 403, (string)$r['hata']);
    ok("$slug: menüde SEBO grubunda + 3B ikon + katalogda yalnız Gör + Roller notu", isset(nav_muhasebe_gruplari()['sebo'][2][$slug . '.php']) && is_file($ROOT . "/assets/nav-icons/3d/$slug.png")
        && isset(muhasebe_rol_katalog()["muhasebe.$slug.read"]) && !isset(muhasebe_rol_katalog()["muhasebe.$slug.edit"])
        && str_contains((string)file_get_contents($ROOT . '/config/role_permission_matrix.php'), "'$slug' => 'Yalnız Gör"));
}
$r = cari_t_istek(['dosya' => 'sebo_cek_dekontu.php', 'admin' => true, 'get' => ['ref' => '5']]);
ok('çek ayrıntısı: tür, pozisyon, hareketler (portföye giriş + ciro), cari bağlantısı yok (izin yok değil: yönetici → var)', $r['hata'] === null && str_contains($r['govde'], 'Alınan (müşteri çeki)')
    && str_contains($r['govde'], 'Hareketler (2)') && str_contains($r['govde'], 'PORTFÖYE GİRİŞ') && str_contains($r['govde'], 'ÖRNEK ALICI') && str_contains($r['govde'], 'sebo_cari_hareketler.php?cari=90'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_cek_dekontu.php', 'admin' => false, 'perms' => ['muhasebe.sebo_cek_dekontu.read'], 'get' => []]);
ok('yalnız çek izni: cari ekstresine BAĞLANTI yok', $r['hata'] === null && !str_contains($r['govde'], 'sebo_cari_hareketler.php?cari='));
$r = cari_t_istek(['dosya' => 'sebo_cek_dekontu.php', 'admin' => true, 'get' => ['durum' => 'portfoy']]);
ok('çek ekranı: durum süzgeci (portföyde) yalnız portföydeki çeki listeler', $r['hata'] === null && str_contains($r['govde'], 'A0008') && !str_contains($r['govde'], '?ref=5"'));
$r = cari_t_istek(['dosya' => 'sebo_stok_donusum_fisleri.php', 'admin' => true, 'get' => ['ref' => '69']]);
ok('dönüşüm ayrıntısı: girdi + çıktı ürünler, kurallar ✓, kg tam sayı', $r['hata'] === null && str_contains($r['govde'], 'Çıktı ürünler (2)') && str_contains($r['govde'], 'AYVA EKSTRA')
    && str_contains($r['govde'], 'PLASTİK KASA') && str_contains($r['govde'], '✓ Satırda Tutar = Safi × Fiyat') && !str_contains($r['govde'], '✗') && str_contains($r['govde'], '>1.000</b> kg'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_transfer_fisleri.php', 'admin' => true, 'get' => ['ref' => '6']]);
ok('transfer ayrıntısı: gönderen/alan depo, satırlar, parti', $r['hata'] === null && str_contains($r['govde'], 'ANA DEPO') && str_contains($r['govde'], 'SOĞUK DEPO') && str_contains($r['govde'], 'Satırlar (2)')
    && str_contains($r['govde'], 'P-7'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_satis_faturalari.php', 'admin' => true, 'get' => ['ref' => '700']]);
ok('satış faturası ayrıntısı: tahsil edilecek + tutarlılık ✓', $r['hata'] === null && str_contains($r['govde'], 'Tahsil edilecek toplam') && str_contains($r['govde'], 'Belge tahsilatı')
    && !str_contains($r['govde'], '✗'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_dovizli_cari_fisleri.php', 'admin' => true, 'get' => ['ref' => '1']]);
ok('dövizli fiş: ayrıntı sayfası yok, ?ref= listeyi gösterir', $r['hata'] === null && str_contains($r['govde'], 'Giren (cari alacak)'));
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.cari.read', 'muhasebe.cek_senet.read', 'muhasebe.sebo_alis_faturalari.read']);
ok('varsayılan KAPALI: eski izinlerden türetilmez, tohumda yok', !array_filter($genis, fn($p) => preg_match('/sebo_(satis|cek|dovizli|stok_donusum|transfer)/', $p))
    && !preg_match("/'muhasebe\\.sebo_(satis|cek|dovizli|stok_donusum|transfer)/", (string)file_get_contents($ROOT . '/config/helpers.php')));

echo "\n=== 7. Cari ekstre bağlantıları ===\n";
$chs = static fn(int $ref, string $tip, int $belgeRef, int $cari, float $borc, float $alacak) => ['REF' => $ref, 'BELGE_TIPI' => $tip, 'BELGE_REF' => $belgeRef, 'SATIR_REF' => 0, 'TARIH' => $bugun,
    'CARI_REF' => $cari, 'BORC' => (string)$borc, 'ALACAK' => (string)$alacak, 'ACIKLAMA' => '', 'SISTEM_ACIKLAMA' => sebo_cari_belge_ad($tip), 'HAREKET_SINIFI' => 0, 'SUBE_REF' => 1,
    'DOV_REF' => null, 'DOV_KODU' => null, 'DOV_KURU' => '0', 'DOV_BORC' => '0', 'DOV_ALACAK' => '0'];
$rows = [$chs(1, 'CK', 2, 66, 0, 2000000), $chs(2, 'DC', 2, 66, 100, 0), $chs(3, 'SF', 700, 70, 20200, 0), $chs(4, 'CK', 5, 70, 10000, 0)];
ok('cari hareketleri yüklendi', $istek(['islem' => 'cari_hareket', 'tam_kimlik' => 'Tcari000001', 'satirlar' => ajan_cari_hareket_satirlari($rows)])['kod'] === 200
    && $istek(['islem' => 'cari_hareket_tam_bitti', 'tam_kimlik' => 'Tcari000001', 'gunce_ref' => 1, 'okunan' => 4])['kod'] === 200);
$r = cari_t_istek(['dosya' => 'sebo_cari_hareketler.php', 'admin' => true, 'get' => ['cari' => '66']]);
ok('ekstre: çek → çek ayrıntısına (?ref), dövizli fiş → listeye belge no ile (?belge)', $r['hata'] === null && str_contains($r['govde'], 'sebo_cek_dekontu.php?ref=2"')
    && str_contains($r['govde'], 'sebo_dovizli_cari_fisleri.php?belge=4"'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_cari_hareketler.php', 'admin' => true, 'get' => ['cari' => '70']]);
ok('ekstre: satış faturası → satış ayrıntısına', $r['hata'] === null && str_contains($r['govde'], 'sebo_satis_faturalari.php?ref=700"') && str_contains($r['govde'], 'sebo_cek_dekontu.php?ref=5"'));
$r = cari_t_istek(['dosya' => 'sebo_cari_hareketler.php', 'admin' => false, 'perms' => ['muhasebe.sebo_cari_hareketler.read'], 'get' => ['cari' => '70']]);
ok('yalnız cari hareketleri izni: belge no görünür, bağlantı yok', $r['hata'] === null && str_contains($r['govde'], '>501<') && !str_contains($r['govde'], 'sebo_satis_faturalari.php?ref='));

echo "\n=== 8. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
$dosyalar = ['sebo_satis_faturalari.php', 'sebo_cek_dekontu.php', 'sebo_dovizli_cari_fisleri.php', 'sebo_stok_donusum_fisleri.php', 'sebo_transfer_fisleri.php', 'config/sebo_ek_ayna_core.php', 'config/sebo_ek_ayna_ui.php'];
foreach ($dosyalar as $f) {
    ok("$f: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($f)));
}
foreach (array_slice($dosyalar, 0, 5) as $f) {
    $slug = basename($f, '.php');
    ok("$f: kapı satırı birebir", str_contains((string)file_get_contents($ROOT . '/' . $f), "if (!muhasebe_sayfa_can('$slug')) { forbidden(); }"));
}
ok('okuyucu SQL kolonları = site sözleşmesi (her küme, sırasıyla)', (function (): bool {
    if (array_keys(SEBO_EK_AYNA_SQL) !== array_keys(sebo_ek_ayna_kumeler())) return false;
    foreach (SEBO_EK_AYNA_SQL as $kume => [, $kolon]) {
        $ad = [];
        foreach (preg_split('/,\s*(?![^()]*\))/', $kolon) as $p) $ad[] = strtolower(preg_match('/\bAS\s+(\w+)$/i', trim($p), $m) ? $m[1] : (string)preg_replace('/^X\./', '', trim($p)));
        if ($ad !== array_merge(['ref'], array_keys(sebo_ek_ayna_kumeler()[$kume]['kolonlar']))) { fwrite(STDERR, "$kume: " . json_encode($ad) . "\n"); return false; }
    }
    return true;
})());
ok('imza tanımı her modül için; modül/kume adları ajan ile site arasında aynı', array_keys(SEBO_EK_AYNA_IMZA) === array_keys(sebo_ek_ayna_moduller())
    && array_merge(...array_map(fn($m) => $m['kumeler'], array_values(sebo_ek_ayna_moduller()))) === array_keys(SEBO_EK_AYNA_SQL));
$sorgular = ['satış başlık' => 'SELECT ' . SEBO_ALIS_BASLIK_KOLON . ' FROM SATISFATURASI F WHERE F.REF > ?', 'satış detay' => 'SELECT ' . SEBO_ALIS_DETAY_KOLON . ' FROM SATISFATURADETAY D WHERE D.BELGE_REF IN (?)'];
foreach (SEBO_EK_AYNA_SQL as $kume => [$tablo, $kolon]) $sorgular["ek $kume"] = "SELECT FIRST 1000 $kolon FROM $tablo X WHERE X.REF > ? ORDER BY X.REF";
foreach (SEBO_EK_AYNA_IMZA as $m => $tanim) foreach ($tanim as $i => $t) {
    $sorgular["imza $m/$i"] = count($t) === 1 ? 'SELECT COUNT(*) AS N, MAX(REF) AS M FROM GUNCE WHERE BELGE_TIPI IN (?)' : "SELECT COUNT(*) AS N, MAX(REF) AS M, {$t[1]} FROM {$t[0]}";
}
foreach ($sorgular as $ad => $q) {
    try { SeboSqlBekcisi::dogrula($q); $__ok = true; } catch (SeboHata $e) { $__ok = false; }
    ok("bekçi: $ad sorgusunu kabul eder", $__ok);
}
ok('imza ifadelerinin hepsi takma adlı (adsız SUM/MAX satır dizisinde birbirini ezer)', (function (): bool {
    foreach (SEBO_EK_AYNA_IMZA as $tanim) foreach ($tanim as $t) if (count($t) === 2) foreach (preg_split('/,\s*(?![^()]*\))/', $t[1]) as $p) if (!preg_match('/\bAS\s+A\d+$/', trim($p))) return false;
    return true;
})());
foreach (['UPDATE CEKDEKONT SET GIREN = 0', 'DELETE FROM DOVIZLIFISHAREKET', 'UPDATE TRANSFERFISI SET ACIKLAMA = ?', 'DELETE FROM SATISFATURASI'] as $q) {
    try { SeboSqlBekcisi::dogrula($q); $__ok = false; } catch (SeboHata) { $__ok = true; }
    ok("bekçi: yazma reddedilir ($q)", $__ok);
}
ok('yeni SEBO tabloları okuma sözleşmesinde', array_diff(['SATISFATURASI', 'SATISFATURADETAY', 'CEKDEKONT', 'CEKDEKONTDETAY', 'DOVIZLIFISHAREKET', 'STOKDONUSUM', 'STOKDONUSUMDETAY', 'TRANSFERFISI', 'TRANSFERFISIDETAY'], SEBO_OKUNABILIR_TABLOLAR) === []);
ok('ajan sürümü 1.27.0; satış GUNCE tipi SF', SEBO_AJAN_SURUM === '1.27.0' && SEBO_SATIS_GUNCE_TIPI === 'SF');
ok('eski ajan uyumu: nabızda ek_ayna yoksa ajan hiçbir ek aynayı okumaz', (function () use ($ROOT): bool {
    $k = (string)file_get_contents($ROOT . '/tools/sebo_kopru/kopru_lib.php');
    return str_contains($k, "is_array(\$nabiz['ek_ayna'] ?? null) ? \$nabiz['ek_ayna'] : []") && str_contains($k, "!empty(\$nabiz['satis_hazir'])");
})());

siparis_test_bitir();
