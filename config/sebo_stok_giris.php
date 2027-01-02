<?php
// =========================================================
// config/sebo_stok_giris.php — Stok fişleri ↔ SEBO, iki yönlü eşitleme motoru (include-only). Modüller (SEBO_STOK_FIS):
//   stok_giris (v712) — Stok Giriş Fişleri ↔ SEBO stok giriş fişi · transfer (v714) — Transfer Fişleri ↔ SEBO transfer fişi
//   kasa (v719) — Kasa Fişleri'ndeki tahsilat / ödeme / gelir / gider ↔ SEBO kasa tahsil / tediye fişi (kayıt stok_fisler'de değil kasa_hareketler'dedir)
//   alis_fatura · satis_fatura — Alış / Satış Faturaları ↔ SEBO alış / satış faturası (kayıt fatura_belgeler'dedir; alan çevirisi config/sebo_fatura_belge.php)
//   dovizli (v720) — Cari Fişler'deki tahsilat / ödeme ↔ SEBO dövizli cari fişi · dekont (v720) — Cari Dekontlar'daki borç / alacak dekontu ve virman ↔ SEBO cari dekontu (kayıt cari_hareketler'dedir)
//   Ortak akış bu dosyadadır; alan çevirileri: transfer config/sebo_transfer.php (sebo_tr_*) · kasa config/sebo_kasa_fis.php (sebo_kf_*) · cari config/sebo_cari_fis.php (sebo_cf_*).
//
// SEBO → biz: ayna her değiştiğinde ve köprü nabzında sebo_sg_tetik çalışır. Yeni fiş stok_fis_kaydet ile açılır
//   (stok girişinde cari alacak dekontu dahil), SEBO'da düzeltilen fişin eski sürümü iptal edilip yenisi yazılır (defter INSERT-only), iptal / silinen iptal olur.
//   Kart eşlemesi eksik ya da bizde karşılığı olmayan alan varsa fiş AÇILMAZ; nedeni ekranda "Bekleyen SEBO fişleri"nde görünür, eşlenince kendiliğinden gelir.
// Biz → SEBO: bu ekranlarda kaydedilen fiş (sebo_sg_sonra) ve iptal (sebo_sg_iptal) kuyruğa girer → ajan SeboStokGirisYazici (1.20.0) / SeboTransferYazici (1.21.0).
//   SEBO'daki fişin iptali bizde ancak SEBO onaylayınca işlenir; yani iki taraf ayrı düşmez.
// Kilitler: yönetici anahtarı `stok_giris_oto` / `transfer_oto` + `duzeltme_acik` + hedef veritabanı adı + başlangıç tarihi · içerik izni ui.sebo.stok_giris / ui.sebo.transfer (VARSAYILAN KAPALI).
// SEBO'da cari hareketi tetikleyici yazar (CARIHAREKET'e doğrudan yazılmaz). Test: php scripts/sebo_stok_giris_e2e_smoke.php · php scripts/sebo_transfer_e2e_smoke.php
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/stok_giris_sebo_sema.php';
require_once __DIR__ . '/sebo_duzeltme_core.php';
require_once __DIR__ . '/sebo_oto_esleme.php';
require_once __DIR__ . '/sebo_palet_esleme.php';
require_once __DIR__ . '/sebo_ek_ayna_core.php';
require_once __DIR__ . '/sebo_transfer.php';
require_once __DIR__ . '/sebo_kasa_fis.php';
require_once __DIR__ . '/kasa_fis_sema.php';   // v783: Hareket Tipi, Özel Kodu, Açıklama-2
require_once __DIR__ . '/sebo_cari_fis.php';
require_once __DIR__ . '/sebo_alis_core.php';
require_once __DIR__ . '/sebo_fatura_belge.php';

/**
 * Eşitlenen fiş modülleri: `tur` = stok_fisler.tur (kasa: türler SEBO_KF_TURLER) · `bag` / `ayna` / `detay` tablolar · `oto` + `bas` gönderim ayarları · `on` = istek anahtarı ön eki.
 * `defter` = bizdeki kaydın yeri (stok: stok_fisler · kasa: kasa_hareketler · cari: cari_hareketler) · `ek` = ayna bir ek ayna modülüyse adı (sebo_ek_ayna_moduller), değilse null.
 * `canli` / `silindi`: ayna satırı (takma ad h) SEBO'da geçerli mi / silindi mi (ek ayna silinen satırı tutmaz; bkz. sebo_sg_sira).
 */
const SEBO_STOK_FIS = [
    'stok_giris' => ['tur' => 'giris', 'ad' => 'stok giriş fişi', 'sayfa' => 'stok_giris_fisleri.php', 'bag' => 'sebo_stok_giris_bag', 'ayna' => 'sebo_stok_giris_fisleri', 'detay' => 'sebo_stok_giris_detaylari',
        'oto' => 'stok_giris_oto', 'bas' => 'stok_giris_bas', 'izin' => 'sebo.stok_giris', 'ajan' => '1.20.0', 'on' => 'SG', 'defter' => 'stok', 'ek' => null, 'canli' => 'h.iptal = 0 AND h.silindi = 0', 'silindi' => 'h.silindi'],
    'transfer' => ['tur' => 'transfer', 'ad' => 'transfer fişi', 'sayfa' => 'transfer_fisleri.php', 'bag' => 'sebo_transfer_bag', 'ayna' => 'sebo_transfer_fisleri', 'detay' => 'sebo_transfer_detaylari',
        'oto' => 'transfer_oto', 'bas' => 'transfer_bas', 'izin' => 'sebo.transfer', 'ajan' => '1.21.0', 'on' => 'TR', 'defter' => 'stok', 'ek' => 'transfer', 'canli' => SEBO_EK_IPTAL_DEGIL_SQL, 'silindi' => '0'],
    'kasa' => ['tur' => 'kasa', 'ad' => 'kasa fişi', 'sayfa' => 'kasa_fisleri.php', 'bag' => 'sebo_kasa_bag', 'ayna' => 'sebo_kasa_hareketleri', 'detay' => null,
        'oto' => 'kasa_oto', 'bas' => 'kasa_bas', 'izin' => 'sebo.kasa', 'ajan' => '1.23.0', 'on' => 'KF', 'defter' => 'kasa', 'ek' => null, 'canli' => 'h.iptal = 0 AND h.silindi = 0 AND h.etkisiz = 0', 'silindi' => 'h.silindi'],
    'dovizli' => ['tur' => 'dovizli', 'ad' => 'dövizli cari fişi', 'sayfa' => 'cari_fisler.php', 'bag' => 'sebo_dovizli_bag', 'ayna' => 'sebo_dovizli_fisler', 'detay' => null,
        'oto' => 'dovizli_oto', 'bas' => 'dovizli_bas', 'izin' => 'sebo.dovizli', 'ajan' => '1.24.0', 'on' => 'DC', 'defter' => 'cari', 'ek' => 'dovizli_fis',
        'canli' => SEBO_EK_IPTAL_DEGIL_SQL . ' AND COALESCE(h.etkisiz, 0) = 0', 'silindi' => '0'],
    'dekont' => ['tur' => 'dekont', 'ad' => 'cari dekontu', 'sayfa' => 'cari_dekontlar.php', 'bag' => 'sebo_dekont_bag', 'ayna' => 'sebo_cari_dekontlari', 'detay' => 'sebo_cari_dekont_detaylari',
        'oto' => 'dekont_oto', 'bas' => 'dekont_bas', 'izin' => 'sebo.dekont', 'ajan' => '1.24.0', 'on' => 'CD', 'defter' => 'cari', 'ek' => 'cari_dekont', 'canli' => SEBO_EK_IPTAL_DEGIL_SQL, 'silindi' => '0'],
    'alis_fatura' => ['tur' => 'alis', 'ad' => 'alış faturası', 'sayfa' => 'alis_faturalari.php', 'bag' => 'sebo_alis_fatura_bag', 'ayna' => 'sebo_alis_faturalari', 'detay' => 'sebo_alis_fatura_detaylari',
        'oto' => 'alis_fatura_oto', 'bas' => 'alis_fatura_bas', 'izin' => 'sebo.alis_fatura', 'ajan' => '1.28.0', 'on' => 'AF', 'defter' => 'fatura', 'ek' => null, 'canli' => 'h.iptal = 0 AND h.silindi = 0 AND h.iade = 0', 'silindi' => 'h.silindi'],
    'satis_fatura' => ['tur' => 'satis', 'ad' => 'satış faturası', 'sayfa' => 'satis_faturalari.php', 'bag' => 'sebo_satis_fatura_bag', 'ayna' => 'sebo_satis_faturalari', 'detay' => 'sebo_satis_fatura_detaylari',
        'oto' => 'satis_fatura_oto', 'bas' => 'satis_fatura_bas', 'izin' => 'sebo.satis_fatura', 'ajan' => '1.28.0', 'on' => 'SF', 'defter' => 'fatura', 'ek' => null, 'canli' => 'h.iptal = 0 AND h.silindi = 0 AND h.iade = 0', 'silindi' => 'h.silindi'],
];
const SEBO_SG_TUR_AZAMI = 40;      // bir köprü isteğinde en çok bu kadar fiş işlenir; kalanı sonraki istekte
const SEBO_SG_TUR_SN = 8;
const SEBO_SG_BEKLEME_SN = 30;     // eşlemesi eksik fiş bu aralıkla yeniden denenir
const SEBO_SG_BIRIM = ['adet' => 1, 'kg' => 2, 'm' => 3];   // SEBO BIRIMLER.REF

/** Fiş türünün eşitleme modülü (null = SEBO ile eşitlenmeyen tür). */
function sebo_sg_modul(string $tur): ?string
{
    if (in_array($tur, SEBO_KF_TURLER, true)) return 'kasa';
    foreach (SEBO_STOK_FIS as $m => $t) if ($t['tur'] === $tur) return $m;
    return null;
}

/** Fiş kaydının eşitleme modülü (cari satırlarının türleri kasa / stok türleriyle karışmasın: sebo_cf_oku satırı `defter` = cari taşır). */
function sebo_sg_fis_modul(?array $f): ?string
{
    if ($f === null) return null;
    return ($f['defter'] ?? '') === 'cari' ? sebo_cf_modul((string)$f['tur']) : sebo_sg_modul((string)$f['tur']);
}

/** Bizdeki fiş. $eslenen = yalnız SEBO ile eşitlenebilen kayıtlar (kaynak belgeye bağlı, açılış … değil). @return array<string,mixed>|null */
function sebo_sg_fis(PDO $pdo, string $defter, int $id, bool $eslenen = true): ?array
{
    return match ($defter) {
        'kasa' => $eslenen ? sebo_kf_oku($pdo, $id) : kasa_hareket_oku($pdo, $id),
        'cari' => sebo_cf_oku($pdo, $id),
        'fatura' => fatura_ham($pdo, $id),
        default => stok_fis_ham($pdo, $id),
    };
}

/** Bizdeki fişi iptal eder (yetki ve SEBO tarafı çağırandadır). @return array{ok:bool,hata:?string} */
function sebo_sg_fis_kapa(PDO $pdo, string $defter, int $id, string $neden, int $uid): array
{
    return match ($defter) {
        'kasa' => kasa_hareket_iptal($pdo, $id, $neden, $uid),
        'cari' => cari_hareket_iptal($pdo, $id, $neden, $uid),
        'fatura' => fatura_iptal($pdo, $id, $neden, $uid, true),
        default => stok_fis_iptal($pdo, $id, $neden, $uid, null, true),
    };
}

/** Bu kullanıcı bu fişi SEBO'ya yazdırabilir mi? (VARSAYILAN KAPALI) */
function sebo_sg_can(string $m): bool
{
    return function_exists('icerik_can') && icerik_can(SEBO_STOK_FIS[$m]['izin']);
}

/** Gerekli tabloların hepsi kurulu mu? */
function sebo_sg_hazir(PDO $pdo, string $m): bool
{
    if ($m === 'kasa') return sebo_kf_hazir($pdo);
    if (SEBO_STOK_FIS[$m]['defter'] === 'cari') return sebo_cf_hazir($pdo, $m);
    if (SEBO_STOK_FIS[$m]['defter'] === 'fatura') return sebo_ab_hazir($pdo, $m);
    return function_exists('stok_hazir') && stok_hazir($pdo) && stok_giris_sebo_bag_hazir($pdo, true, SEBO_STOK_FIS[$m]['bag']) && sebo_duzeltme_hazir($pdo)
        && ($m === 'transfer' ? sebo_ek_ayna_hazir($pdo, 'transfer') : stok_indirim_hazir($pdo) && sebo_stok_giris_hazir($pdo));
}

/** Eşitleme açık mı → başlangıç tarihi (Y-m-d); kapalıysa null. */
function sebo_sg_acik(PDO $pdo, string $m): ?string
{
    if (!sebo_sg_hazir($pdo, $m)) return null;
    $a = sebo_gonderim_ayar($pdo); $t = SEBO_STOK_FIS[$m];
    return $a[$t['oto']] === '1' && $a['duzeltme_acik'] === '1' && $a['hedef_db'] !== '' && $a[$t['bas']] !== '' ? $a[$t['bas']] : null;
}

// ---------------------------------------------------------------------------
// SEBO → biz
// ---------------------------------------------------------------------------

/** İçerik özeti: SEBO'da içerik değişmeden yeniden kaydedilen fiş yeni sürüm açmasın. Ayna satırı ve gönderdiğimiz yük AYNI alanlardan hesaplanır. */
function sebo_sg_icerik(string $m, array $b, array $satirlar): string
{
    if ($m === 'transfer') return sebo_tr_icerik($b, $satirlar);
    if ($m === 'kasa') return sebo_kf_icerik($b);
    if (SEBO_STOK_FIS[$m]['defter'] === 'cari') return sebo_cf_icerik($m, $b, $satirlar);
    if (SEBO_STOK_FIS[$m]['defter'] === 'fatura') return sebo_ab_icerik($b, $satirlar);
    $n = static fn(mixed $v, int $o): string => number_format((float)($v ?? 0), $o, '.', '');
    $h = [substr((string)$b['tarih'], 0, 10), (int)$b['cari_ref'], (int)$b['sube_ref'], trim((string)$b['irsaliye_no']), trim((string)$b['aciklama']), $n($b['fatura_toplami'], 2)];
    foreach ($satirlar as $s) {
        $h[] = [(int)$s['stok_ref'], $n($s['miktar'], 2), $n($s['fiyat'], 4), $n($s['indirim_orani1'], 2), (int)$s['kdv_orani'], $n($s['net_tutar'], 2), trim((string)$s['parti_no']), trim((string)$s['aciklama'])];
    }
    return sha1((string)json_encode($h, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Aynadaki fişin satırları, satır no sırasıyla. @return list<array<string,mixed>> */
function sebo_sg_ayna_satirlar(PDO $pdo, string $m, int $ref): array
{
    if (SEBO_STOK_FIS[$m]['detay'] === null) return [];   // kasa fişi tek satırdır
    $st = $pdo->prepare('SELECT * FROM ' . SEBO_STOK_FIS[$m]['detay'] . ' WHERE belge_ref = ? ORDER BY satir_no, sebo_ref');
    $st->execute([$ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Ayna başlığının seçilen kolonları; iptal / silindi her modülde aynı adla gelir. */
function sebo_sg_kolonlar(string $m): string
{
    return SEBO_STOK_FIS[$m]['ek'] !== null ? 'h.*, CASE WHEN ' . SEBO_STOK_FIS[$m]['canli'] . ' THEN 0 ELSE 1 END AS iptal, 0 AS silindi' : 'h.*';
}

/** @return array<string,mixed>|null SEBO fiş başlığı (ayna) */
function sebo_sg_ayna(PDO $pdo, string $m, int $ref): ?array
{
    $st = $pdo->prepare('SELECT ' . sebo_sg_kolonlar($m) . ' FROM ' . SEBO_STOK_FIS[$m]['ayna'] . ' h WHERE h.sebo_ref = ?');
    $st->execute([$ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
}

/** @param array<string,mixed> $alan */
function sebo_sg_bag_yaz(PDO $pdo, string $m, int $id, array $alan): void
{
    $alan['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE ' . SEBO_STOK_FIS[$m]['bag'] . ' SET ' . implode(' = ?, ', array_keys($alan)) . ' = ? WHERE id = ?')->execute([...array_values($alan), $id]);
}

/** Bizdeki fişin bağı. @return array<string,mixed>|null */
function sebo_sg_bag(PDO $pdo, string $m, int $fisId): ?array
{
    $st = $pdo->prepare('SELECT * FROM ' . SEBO_STOK_FIS[$m]['bag'] . ' WHERE fis_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$fisId]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
}

/** Kart eşlemelerini okuyup tek tek veren işlev; eşlenmemiş kartta nedenini söyler. @param array<string,array<string,true>> $anahtarlar */
function sebo_sg_kart_bul(PDO $pdo, array $anahtarlar): callable
{
    $k = sebo_pe_kartlar($pdo, $anahtarlar);
    return static function (string $tur, int $ref, string $ad) use ($k): array {
        $r = $k[$tur][(string)$ref] ?? null;
        if (($r['id'] ?? null) === null) throw new InvalidArgumentException("$ad eşlenmemiş: " . (trim((string)($r['sebo_ad'] ?? '')) !== '' ? trim((string)$r['sebo_ad']) : 'SEBO kartı ' . $ref) . '.');
        return $r;
    };
}

/** SEBO belgesinin yazılabileceği depolar (pasif dahil: SEBO'da kapanmış şubenin eski belgesi de açılır). @return list<string> */
function sebo_sg_depo_adlar(PDO $pdo): array
{
    return array_map(static fn(array $d): string => (string)$d['ad'], depo_hepsi($pdo));
}

/** Miktar metni: 12.50 → "12,5" · 12.00 → "12". */
function sebo_sg_miktar(mixed $v): string
{
    return rtrim(rtrim(number_format((float)($v ?? 0), 2, ',', ''), '0'), ',');
}

/**
 * SEBO stok giriş fişini stok_fis_kaydet girdisine çevirir (transfer: sebo_tr_cevir).
 * @param array<string,mixed>|null $eski bizdeki önceki sürüm (giriş nedeni SEBO'da yoktur, korunur)
 * @return array{0:array<string,mixed>,1:array<string,mixed>} [girdi, iç seçenekler] @throws InvalidArgumentException fişin neden açılamadığı
 */
function sebo_sg_cevir(PDO $pdo, array $b, array $satirlar, ?array $eski): array
{
    if (!$satirlar) throw new InvalidArgumentException('Fişin satırı yok.');
    if ((int)$b['iade'] === 1) throw new InvalidArgumentException('İade fişi; bizdeki stok giriş fişinde karşılığı yok.');
    foreach (['rusum_toplami' => 'Rüsum', 'kdv_tev_toplami' => 'KDV tevkifatı', 'ilk_tahsilat' => 'Fiş üzerinden ödeme'] as $k => $ad) {
        if (abs((float)($b[$k] ?? 0)) >= 0.005) throw new InvalidArgumentException("$ad var; bizdeki stok giriş fişinde karşılığı yok.");
    }
    $stokRef = [];
    foreach ($satirlar as $s) $stokRef[(string)(int)$s['stok_ref']] = true;
    $bul = sebo_sg_kart_bul($pdo, ['cari' => [(string)(int)$b['cari_ref'] => true], 'sube' => [(string)(int)$b['sube_ref'] => true], 'stok' => $stokRef]);
    $cari = $bul('cari', (int)$b['cari_ref'], 'Cari');
    $sube = $bul('sube', (int)$b['sube_ref'], 'Şube');
    $st = $pdo->prepare("SELECT id FROM stok_tanimlar WHERE tur = 'giris_neden' AND aktif = 1 AND (kod = 'alis' OR id = ?) ORDER BY CASE WHEN id = ? THEN 0 ELSE 1 END LIMIT 1");
    $st->execute([(int)($eski['neden_id'] ?? 0), (int)($eski['neden_id'] ?? 0)]);
    $neden = (int)$st->fetchColumn();
    if ($neden <= 0) throw new InvalidArgumentException('Stok Tanımları\'nda "Alış" giriş nedeni pasif.');
    $birimler = $pdo->query('SELECT id, ana_birim FROM stok_kartlar')->fetchAll(PDO::FETCH_KEY_PAIR);
    $sayi = static fn(mixed $v, int $o): string => str_replace('.', ',', number_format((float)($v ?? 0), $o, '.', ''));
    $kurus = static fn(float $v): int => (int)round(round($v, 4) * 100);
    $g = []; $tutar = []; $toplam = 0; $buyuk = 0;
    foreach (array_values($satirlar) as $i => $s) {
        $no = $i + 1;
        $kart = $bul('stok', (int)$s['stok_ref'], 'Stok kartı');
        $birim = (string)($birimler[$kart['id']] ?? '');
        if ((SEBO_SG_BIRIM[$birim] ?? 0) !== (int)$s['birim_ref']) throw new InvalidArgumentException("Satır $no: SEBO birimi (" . (trim((string)$s['birim_kodu']) ?: '—') . ") bizdeki kartın birimiyle ($birim) aynı değil: " . $kart['ad'] . '.');
        if (abs((float)$s['indirim_tutari2']) >= 0.005 || abs((float)$s['indirim_tutari3']) >= 0.005) throw new InvalidArgumentException("Satır $no: ikinci indirim var; bizde tek indirim tutulur.");
        $fiyatli = (float)$s['fiyat'] > 0;
        $kdv = $kurus((float)$s['kdv_tutari']);
        $t = $kurus((float)$s['net_tutar'] - (float)$s['kdv_tutari']);
        if (!$fiyatli && ($t !== 0 || $kdv !== 0)) throw new InvalidArgumentException("Satır $no: fiyatı 0 ama tutarı var.");
        $g[] = ['kart_id' => (string)$kart['id'], 'miktar' => sebo_sg_miktar($s['miktar']), 'birim_fiyat' => $fiyatli ? $sayi($s['fiyat'], 4) : '',
            'indirim_orani' => $fiyatli ? sebo_sg_miktar($s['indirim_orani1']) : '', 'kdv_orani' => $fiyatli ? (string)(int)$s['kdv_orani'] : '', 'lot' => (string)$s['parti_no'], 'satir_aciklama' => (string)$s['aciklama']];
        if ($fiyatli) { $tutar[$i] = [$t, $kdv]; $toplam += $t + $kdv; if ($t > ($tutar[$buyuk][0] ?? -1)) $buyuk = $i; }
    }
    // SEBO 4 ondalıkla toplar, cariye 2 ondalık yazar: yuvarlama farkı en büyük satıra (varsa KDV'sine) verilir ki fiş ve cari toplamı kuruşu kuruşuna aynı olsun.
    $fark = $kurus((float)$b['fatura_toplami']) - $toplam;
    if (abs($fark) > count($satirlar)) throw new InvalidArgumentException('Fişin genel toplamı satırların toplamını tutmuyor.');
    if ($fark !== 0) $tutar[$buyuk][$tutar[$buyuk][1] + $fark > 0 ? 1 : 0] += $fark;
    return [['tur' => 'giris', 'tarih' => substr((string)$b['tarih'], 0, 10), 'depo' => $sube['ad'], 'neden_id' => $neden, 'cari_id' => (string)$cari['id'], 'para_birimi' => 'TRY',
        'evrak_no' => (string)$b['irsaliye_no'], 'aciklama' => (string)$b['aciklama'], 'satir' => $g], ['depolar' => sebo_sg_depo_adlar($pdo), 'tutar' => $tutar]];
}

/** Bağ satırı (yoksa açılır). @return array<string,mixed> */
function sebo_sg_bag_ac(PDO $pdo, string $m, int $ref): array
{
    $bag = SEBO_STOK_FIS[$m]['bag'];
    $st = $pdo->prepare("SELECT * FROM $bag WHERE sebo_ref = ?");
    $st->execute([$ref]);
    if ($r = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null) return $r;
    $pdo->prepare("INSERT INTO $bag (sebo_ref, durum, created_at) VALUES (?, 'bekliyor', ?)")->execute([$ref, date('Y-m-d H:i:s')]);
    $st->execute([$ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC)[0];
}

/** Bir SEBO fişini bizdeki fişle eşitler (çağıran kilidi tutar). SEBO'da kesilmiş belgede pasif kart kabul edilir. */
function sebo_sg_esitle(PDO $pdo, string $m, array $b): void
{
    muhasebe_dis_belge_ile(static fn() => sebo_sg_esitle_ic($pdo, $m, $b));
}

function sebo_sg_esitle_ic(PDO $pdo, string $m, array $b): void
{
    $ref = (int)$b['sebo_ref'];
    $bag = sebo_sg_bag_ac($pdo, $m, $ref);
    if ($bag['durum'] === 'duzelt' && sebo_sg_acik_is($pdo, $m, (int)$bag['fis_id'], $ref) !== null) return;   // düzeltmemiz yolda: sonucu gelince bakılır
    $damga = ['ayna_hash' => (string)$b['ozet_hash'], 'ayna_silindi' => (int)$b['silindi'], 'belge_no' => $b['belge_no'] !== null ? (int)$b['belge_no'] : null];
    $defter = SEBO_STOK_FIS[$m]['defter'];
    $eski = $bag['fis_id'] !== null ? sebo_sg_fis($pdo, $defter, (int)$bag['fis_id'], false) : null;
    $canli = $eski !== null && $eski['durum'] === 'gecerli';
    $kapa = static function (string $neden) use ($pdo, $eski, $defter): void {
        $s = sebo_sg_fis_kapa($pdo, $defter, (int)$eski['id'], $neden, 0);
        if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
    };
    $pdo->beginTransaction();
    try {
        if ((int)$b['silindi'] === 1 || (int)$b['iptal'] === 1) {
            if ($canli) $kapa((int)$b['silindi'] === 1 ? 'SEBO\'da silindi' : 'SEBO\'da iptal edildi');
            sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['durum' => 'iptal', 'neden' => ''] + $damga);
            if ($m === 'kasa' && (int)$b['silindi'] === 1 && $bag['fis_id'] !== null && empty(kf_ek_oku($pdo, (int)$bag['fis_id'])['silindi_at'])) {
                kf_ek_yaz($pdo, (int)$bag['fis_id'], ['silindi_at' => date('Y-m-d H:i:s'), 'silindi_by' => 0], 0);
            }
        } else {
            $satirlar = sebo_sg_ayna_satirlar($pdo, $m, $ref);
            $icerik = sebo_sg_icerik($m, $b, $satirlar);
            if (!$canli || $bag['icerik'] !== $icerik) {
                if ($eski !== null && !$canli && $bag['durum'] === 'esit' && $bag['icerik'] === $icerik) {
                    // Bizde iptal edildi (eşitleme kapalıyken), SEBO'da değişmedi: kendiliğinden geri açılmaz.
                } else {
                    [$g, $ic] = match ($m) {
                        'kasa' => [sebo_kf_cevir($pdo, $b, $eski), []],
                        'dovizli' => [sebo_cf_dovizli_cevir($pdo, $b), []],
                        'dekont' => [sebo_cf_dekont_cevir($pdo, $b, $satirlar), []],
                        'transfer' => sebo_tr_cevir($pdo, $b, $satirlar, $eski),
                        'alis_fatura', 'satis_fatura' => sebo_ab_cevir($pdo, $m, $b, $satirlar, $eski),
                        default => sebo_sg_cevir($pdo, $b, $satirlar, $eski),
                    };
                    if ($canli) $kapa(STOK_FIS_ESKI_SURUM);
                    $eskiNo = $defter === 'kasa' && $canli ? (string)$eski['belge_no'] : null;
                    $surum = (int)$bag['surum'] + 1;
                    $g += ['istek_anahtari' => SEBO_STOK_FIS[$m]['on'] . "$ref-$surum"];
                    $kul = sebo_sg_yerel_kullanici($pdo, (string)$b['user_name']);
                    $elle = $m === 'kasa' && $eski === null && $g['tur'] === 'virman' ? sebo_kf_elle_virman($pdo, $g) : 0;
                    $s = $elle > 0 ? ['ok' => true, 'id' => $elle] : match ($defter) {
                        'kasa' => $g['tur'] === 'virman' ? kasa_virman_ekle($pdo, $g, $kul, $eskiNo) : kasa_hareket_ekle($pdo, $g, $kul, null, $eskiNo),
                        'fatura' => fatura_kaydet($pdo, $g, $kul, $ic),
                        'cari' => $g['tur'] === 'virman' ? cari_virman_ekle($pdo, $g, $kul) : cari_hareket_ekle($pdo, $g, $kul),
                        default => stok_fis_kaydet($pdo, $g, $kul, null, $ic, $eski['fis_no'] ?? null),
                    };
                    if (empty($s['ok'])) throw new InvalidArgumentException((string)$s['hata']);
                    $damga += ['fis_id' => (int)$s['id'], 'surum' => $surum];
                    if ($m === 'kasa' && $eski !== null) kf_ek_tasi($pdo, kf_ek_sahibi($eski), (int)$s['id'], [], 0);   // bizde girilen Özel Kodu yeni sürüme geçer; SEBO'dan gelen aşağıda üstüne yazılır
                }
            }
            sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['durum' => 'esit', 'icerik' => $icerik, 'neden' => ''] + $damga);
            if ($m === 'kasa') kf_ek_aynadan($pdo, (int)($damga['fis_id'] ?? $bag['fis_id']), $b);   // yerinde; fiş yeniden açılmaz
        }
        $pdo->commit();
    } catch (InvalidArgumentException $e) {
        $pdo->rollBack();
        sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['durum' => 'bekliyor', 'neden' => mb_substr($e->getMessage(), 0, 300)] + $damga);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** SEBO kullanıcı adının bizdeki karşılığı (yoksa 0). */
function sebo_sg_yerel_kullanici(PDO $pdo, string $ad): int
{
    if (trim($ad) === '') return 0;
    $st = $pdo->prepare("SELECT yerel_id FROM sebo_esleme WHERE tur = 'kullanici' AND sebo_anahtar = ?");
    $st->execute([trim($ad)]);
    return (int)$st->fetchColumn();
}

/** İşlenecek SEBO fişleri: önce yeni / değişenler, sonra en uzun süredir bekleyenler (eşlemesi eksik olanlar kuyruğu tıkamasın). @return list<array<string,mixed>> */
function sebo_sg_sira(PDO $pdo, string $m, string $bas): array
{
    $t = SEBO_STOK_FIS[$m];
    $st = $pdo->prepare('SELECT ' . sebo_sg_kolonlar($m) . " FROM {$t['ayna']} h LEFT JOIN {$t['bag']} b ON b.sebo_ref = h.sebo_ref
        WHERE (b.id IS NULL AND h.tarih >= ? AND {$t['canli']})
           OR (b.id IS NOT NULL AND h.ozet_hash <> '' AND (b.ayna_hash <> h.ozet_hash OR b.ayna_silindi <> {$t['silindi']}))
           OR (b.durum = 'bekliyor' AND h.tarih >= ? AND (b.updated_at IS NULL OR b.updated_at < ?))
        ORDER BY CASE WHEN b.durum = 'bekliyor' THEN 1 ELSE 0 END, b.updated_at, h.tarih, h.sebo_ref LIMIT " . SEBO_SG_TUR_AZAMI);
    $st->execute([$bas, $bas, date('Y-m-d H:i:s', time() - SEBO_SG_BEKLEME_SN)]);
    $o = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($t['ek'] !== null) {   // SEBO'da silinen fiş ek aynadan tümüyle kalkar; bizim yazıp henüz okumadığımız fiş (ayna_hash boş) silinmiş sayılmaz
        $o = array_merge($pdo->query("SELECT b.sebo_ref, b.belge_no, b.ayna_hash AS ozet_hash, 0 AS iptal, 1 AS silindi FROM {$t['bag']} b
            WHERE b.sebo_ref IS NOT NULL AND b.ayna_hash <> '' AND b.durum <> 'iptal' AND NOT EXISTS (SELECT 1 FROM {$t['ayna']} h WHERE h.sebo_ref = b.sebo_ref) ORDER BY b.id LIMIT " . SEBO_SG_TUR_AZAMI)->fetchAll(PDO::FETCH_ASSOC), $o);
    }
    return $o;
}

/** Ayna bütün mü? Ek aynada başlık ve satırlar ayrı isteklerle gelir: yarım kalan okuma işlenmez (yoksa satırsız ya da eski satırlı fiş açılırdı). */
function sebo_sg_ayna_butun(PDO $pdo, string $m): bool
{
    $t = SEBO_STOK_FIS[$m];
    if ($t['ek'] === null) return true;
    $k = sebo_ek_ayna_kimlik($pdo, $t['ek']);
    if ($k === null) return false;
    $st = $pdo->prepare("SELECT COUNT(*) FROM {$t['ayna']} WHERE tam_kimlik <> ?");
    $st->execute([$k]);
    return (int)$st->fetchColumn() === 0;
}

/**
 * Başlığı aynı kalıp yalnız satırı değişen fişleri yeniden eşitlemeye bırakır (ek ayna özeti başlığa aittir). Aynanın bütün olduğu tam okuma
 * bitince çalışır; işaretlenen bağı sebo_sg_sira alır.
 */
function sebo_sg_satir_farklari(PDO $pdo, string $m): void
{
    if (SEBO_STOK_FIS[$m]['detay'] === null || !sebo_sg_hazir($pdo, $m)) return;
    ['bag' => $bag, 'ayna' => $ayna, 'detay' => $detay] = SEBO_STOK_FIS[$m];
    $kosul = "FROM $bag b JOIN $ayna h ON h.sebo_ref = b.sebo_ref AND h.ozet_hash = b.ayna_hash";
    $satirlar = [];
    foreach ($pdo->query("SELECT d.* $kosul JOIN $detay d ON d.belge_ref = h.sebo_ref WHERE b.durum = 'esit' ORDER BY d.belge_ref, d.satir_no, d.sebo_ref")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $satirlar[(int)$d['belge_ref']][] = $d;
    }
    $isaretle = $pdo->prepare("UPDATE $bag SET ayna_hash = 'satir' WHERE id = ? AND durum = 'esit'");
    foreach ($pdo->query("SELECT h.*, b.id AS bag_id, b.icerik AS bag_icerik $kosul WHERE b.durum = 'esit'")->fetchAll(PDO::FETCH_ASSOC) as $h) {
        if (sebo_sg_icerik($m, $h, $satirlar[(int)$h['sebo_ref']] ?? []) !== (string)$h['bag_icerik']) $isaretle->execute([(int)$h['bag_id']]);
    }
}

/** Bekleyen SEBO fişlerini işler (ayna yazımı ve nabızdan çağrılır); hiçbir zaman hata fırlatmaz. @return int işlenen fiş */
function sebo_sg_tetik(PDO $pdo, string $m): int
{
    $n = 0; $kilit = false;
    try {
        if ($pdo->inTransaction() || sebo_gonderim_ayar($pdo)[SEBO_STOK_FIS[$m]['oto']] !== '1') return 0;
        sebo_oto_cekirdekleri_yukle();   // köprü ucu cari / stok çekirdeğini kendisi yüklemez
        if (($bas = sebo_sg_acik($pdo, $m)) === null || !sebo_sg_ayna_butun($pdo, $m)) return 0;
        $isler = sebo_sg_sira($pdo, $m, $bas);
        if (!$isler || (SEBO_STOK_FIS[$m]['defter'] === 'stok' && !stok_depo_gecis_acik($pdo))) return 0;
        if (!($kilit = sebo_sg_kilit($pdo, 0))) return 0;
        $isler = sebo_sg_sira($pdo, $m, $bas);   // kilide kadar başka istek işlemiş olabilir
        $son = microtime(true) + SEBO_SG_TUR_SN;
        foreach ($isler as $b) {
            if (microtime(true) > $son) break;
            try { sebo_sg_esitle($pdo, $m, $b); $n++; } catch (Throwable $e) { error_log("[sebo_sg] $m fiş " . (int)$b['sebo_ref'] . ': ' . $e->getMessage()); }
        }
    } catch (Throwable $e) {
        error_log('[sebo_sg_tetik] ' . $e->getMessage());
    } finally {
        if ($kilit) sebo_sg_kilit_birak($pdo);
    }
    return $n;
}

// ---------------------------------------------------------------------------
// Biz → SEBO
// ---------------------------------------------------------------------------

/** Yazma işini kuyruğa koyar. @return int sebo_duzeltmeler.id */
function sebo_sg_kuyruk(PDO $pdo, string $m, int $hedef, array $yuk, int $uid): int
{
    $yuk = sebo_duzeltme_yuk_dogrula($m, $yuk);
    $simdi = date('Y-m-d H:i:s');
    return stok_tx($pdo, static function () use ($pdo, $m, $hedef, $yuk, $uid, $simdi): int {
        $pdo->prepare('UPDATE sebo_gonderim_ayar SET deger = deger WHERE anahtar = ?')->execute([SEBO_STOK_FIS[$m]['oto'] ?? $m . '_oto']);   // aynı anda iki istek sıraya girsin
        if (sebo_duzeltme_acik_satirlar($pdo, $m, [$hedef])) throw new InvalidArgumentException('Bu fişin önceki işlemi henüz tamamlanmadı; birkaç saniye sonra yeniden deneyin.');
        $pdo->prepare('INSERT INTO sebo_duzeltmeler (modul, hedef_ref, durum, gonderim_no, gonderim_yuku, gonderen_id, gonderim_zamani, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([$m, $hedef, SeboKayitDurumu::GONDERIM_BEKLIYOR, json_encode($yuk, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $uid ?: null, $simdi, $simdi]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, isteyen_user_id, olusturma, guncelleme) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([SeboYon::GONDERIM, $m, $id, sebo_idempotency_anahtari($m, $id, $yuk), SeboIsDurumu::KUYRUKTA, $uid ?: null, $simdi, $simdi]);
        $pdo->prepare('UPDATE sebo_duzeltmeler SET son_is_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $id]);
        audit_log_event('sebo_duzelt', 'sebo_duzeltme', $id, null, ['tur' => $m, 'islem' => $yuk['islem'], 'hedef' => $hedef]);
        return $id;
    });
}

/** Ortak engeller. @return string SEBO kullanıcı adı @throws InvalidArgumentException */
function sebo_sg_yazan(PDO $pdo, string $m, int $uid): string
{
    if (!sebo_sg_can($m)) throw new InvalidArgumentException('SEBO\'ya ' . SEBO_STOK_FIS[$m]['ad'] . ' yazma izniniz yok.');
    $kul = sebo_gonderim_kullanici($pdo, $uid);
    if ($kul === null) throw new InvalidArgumentException('kullanıcınızın SEBO karşılığı yok (SEBO Eşleme › Kullanıcı sekmesinde eşleyin).');
    return $kul;
}

/** Bizdeki kartın SEBO REF'i: $koru'daki (bkz. sebo_sg_koru), yoksa birincil eşleme. @throws InvalidArgumentException eşlenmemiş */
function sebo_sg_sebo_ref(PDO $pdo, string $tur, int $id, string $ad, array $koru = []): int
{
    static $on = [];
    if (isset($koru[$tur][$id])) return $koru[$tur][$id];
    $r = ($on[spl_object_id($pdo) . $tur] ??= sebo_gonderim_secenekler($pdo, $tur))[$id] ?? null;
    if ($r === null || $r['sebo_ref'] === null) throw new InvalidArgumentException("$ad SEBO'da eşlenmemiş (SEBO Eşleme).");
    return (int)$r['sebo_ref'];
}

/** Aktif deponun kimliği (yoksa 0). */
function sebo_sg_depo_id(PDO $pdo, string $ad): int
{
    foreach ($pdo->query('SELECT id, ad FROM depolar WHERE aktif = 1')->fetchAll(PDO::FETCH_ASSOC) as $d) if (depo_fold((string)$d['ad']) === depo_fold($ad)) return (int)$d['id'];
    return 0;
}

/** Satır metni: boşluklar tek, en çok $n karakter (SEBO kolon boyu). */
function sebo_sg_kes(mixed $v, int $n): string
{
    return trim(mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$v)), 0, $n));
}

/** Satırın birimi ve miktarı SEBO'ya yazılabiliyor mu? @return array{0:int,1:string} [BIRIM_REF, 2 ondalıklı miktar] @throws InvalidArgumentException */
function sebo_sg_satir_miktar(array $s, int $no): array
{
    $birim = SEBO_SG_BIRIM[(string)$s['ana_birim']] ?? null;
    if ($birim === null) throw new InvalidArgumentException("satır $no: \"" . $s['ana_birim'] . '" birimi SEBO\'da yok (kg, adet ya da m olmalı).');
    if ($s['milli'] % 10 !== 0) throw new InvalidArgumentException("satır $no: SEBO miktarı en çok 2 ondalık tutar.");
    return [$birim, number_format($s['milli'] / 1000, 2, '.', '')];
}

/** Bizdeki giriş fişinden SEBO yükü (transfer: sebo_tr_yuk; $koru: bkz. sebo_sg_koru). @throws InvalidArgumentException fişin neden yazılamadığı */
function sebo_sg_yuk(PDO $pdo, array $f, string $kul, array $koru = []): array
{
    if ($f['cari_id'] === null) throw new InvalidArgumentException('cari seçilmemiş; SEBO stok giriş fişi cari ister.');
    if ($f['para_birimi'] !== 'TRY') throw new InvalidArgumentException('SEBO stok giriş fişi yalnız TL tutar.');
    $cari = sebo_sg_sebo_ref($pdo, 'cari', (int)$f['cari_id'], 'cari (' . ($f['cari']['unvan'] ?? '') . ')', $koru);
    $sube = sebo_sg_sebo_ref($pdo, 'sube', sebo_sg_depo_id($pdo, (string)$f['depo']), 'depo (' . $f['depo'] . ')', $koru);
    $st = $pdo->prepare('SELECT depo_ref FROM sebo_stok_giris_fisleri WHERE depo_ref > 0 ORDER BY CASE WHEN sube_ref = ? THEN 0 ELSE 1 END, sebo_ref DESC LIMIT 1');
    $st->execute([$sube]);
    $depoRef = (int)$st->fetchColumn();
    if ($depoRef <= 0) throw new InvalidArgumentException('SEBO deposu bilinmiyor; SEBO\'da en az bir stok giriş fişi olmalı.');
    $p = static fn(int $kurus): string => number_format($kurus / 100, 4, '.', '');
    $o = []; $T = ['brut' => 0, 'ara' => 0, 'kdv' => 0];
    foreach ($f['satirlar'] as $i => $s) {
        [$birim, $miktar] = sebo_sg_satir_miktar($s, $i + 1);
        $f4 = (int)round((float)($s['birim_fiyat'] ?? 0) * 10000);
        $net = cari_kurus($s['tutar'] ?? 0); $kdv = cari_kurus($s['kdv_tutar'] ?? 0);
        $brut = max($net, stok_satir_tutar($s['milli'], $f4));
        $T['brut'] += $brut; $T['ara'] += $net; $T['kdv'] += $kdv;
        $o[] = ['satir_no' => $i + 1, 'stok_ref' => sebo_sg_sebo_ref($pdo, 'stok', (int)$s['kart_id'], 'stok kartı (' . $s['ad'] . ')', ['stok' => ($koru['satir'][$i] ?? []) + ($koru['stok'] ?? [])]), 'birim_ref' => $birim, 'miktar' => $miktar,
            'fiyat' => number_format($f4 / 10000, 4, '.', ''), 'indirim_orani1' => number_format((float)($s['indirim_orani'] ?? 0), 2, '.', ''), 'indirim_tutari1' => $p($brut - $net),
            'kdv_orani' => (int)($s['kdv_orani'] ?? 0), 'kdv_tutari' => $p($kdv), 'burut_tutar' => $p($brut), 'net_tutar' => $p($net + $kdv),
            'parti_no' => sebo_sg_kes($s['lot'] ?? '', 15), 'aciklama' => sebo_sg_kes($s['aciklama'] ?? '', 60)];
    }
    $a = sebo_gonderim_ayar($pdo);
    return ['islem' => 'ekle', 'hedef_ref' => -(int)$f['id'], 'user_name' => $kul, 'user_act' => $a['user_act'], 'belge_kapsam' => $a['belge_kapsam'],
        'fis' => ['tarih' => substr((string)$f['tarih'], 0, 10), 'cari_ref' => $cari, 'depo_ref' => $depoRef, 'sube_ref' => $sube, 'irsaliye_no' => sebo_sg_kes($f['evrak_no'] ?? '', 50), 'aciklama' => sebo_sg_kes($f['aciklama'] ?? '', 100),
            'burut_toplam' => $p($T['brut']), 'indirim_toplami' => $p($T['brut'] - $T['ara']), 'ara_toplam' => $p($T['ara']), 'kdv_toplami' => $p($T['kdv']), 'fatura_toplami' => $p($T['ara'] + $T['kdv'])],
        'satirlar' => $o];
}

/**
 * SEBO'daki fişin kullandığı kartlar: bizdeki kart id → SEBO REF. Bizdeki bir karta birden çok SEBO kartı eşlenebilir; düzeltmede değişmeyen
 * cari / depo / stok SEBO'daki kendi kartında kalsın. 'satir' = satır sırasına göre stok kartı. @return array<string,array<int,mixed>>
 */
function sebo_sg_koru(PDO $pdo, string $m, array $b, array $satirlar): array
{
    $ref = ['stok' => array_map(static fn(array $s): int => (int)$s['stok_ref'], $satirlar)] + ($m === 'transfer'
        ? ['depo' => [(int)$b['gonderen_depo_ref'], (int)$b['alan_depo_ref']], 'sube' => [(int)$b['gonderen_sube_ref'], (int)$b['alan_sube_ref']]]
        : ['cari' => [(int)$b['cari_ref']], 'sube' => [(int)($b['sube_ref'] ?? 0)]]);
    $k = sebo_pe_kartlar($pdo, array_map(static fn(array $l): array => array_fill_keys(array_map('strval', array_filter($l)), true), $ref));
    $o = ['satir' => []];
    foreach ($ref as $tur => $l) foreach ($l as $i => $r) {
        if (($id = $k[$tur][(string)$r]['id'] ?? null) === null) continue;
        $o[$tur][(int)$id] ??= $r;
        if ($tur === 'stok') $o['satir'][$i] = [(int)$id => $r];
    }
    return $o;
}

/** SEBO'daki fişe bizdeki hâlini yazacak yük. @return array{0:array<string,mixed>,1:string} [yük, aynanın içerik özeti] @throws InvalidArgumentException */
function sebo_sg_duzelt_yuk(PDO $pdo, string $m, array $bag, array $f, int $uid, int $kasaTip = 0): array
{
    $ref = (int)$bag['sebo_ref'];
    $b = sebo_sg_ayna($pdo, $m, $ref);
    if ($b !== null && ((int)$b['silindi'] === 1 || (int)$b['iptal'] === 1)) throw new InvalidArgumentException('fiş iptal edilmiş.');
    if ($b === null || (string)$b['ozet_hash'] === '' || !sebo_sg_ayna_butun($pdo, $m)) throw new InvalidArgumentException('fişin son hâli SEBO\'dan okunuyor. Birkaç saniye sonra yeniden deneyin.');
    if ((int)($b['e_fatura_ref'] ?? 0) > 0) throw new InvalidArgumentException('fiş SEBO\'da faturaya dönüştürülmüş.');
    $satirlar = sebo_sg_ayna_satirlar($pdo, $m, $ref);
    $ayna = sebo_sg_icerik($m, $b, $satirlar);
    if ($bag['durum'] === 'esit' && $bag['icerik'] !== $ayna) throw new InvalidArgumentException('fiş bu arada SEBO\'da değişti; güncel hâli birkaç saniye içinde buraya gelir.');
    $kul = sebo_sg_yazan($pdo, $m, $uid);
    $koru = sebo_sg_koru($pdo, $m, $b, $satirlar);
    if ($m === 'transfer') {
        $y = sebo_tr_yuk($pdo, $f, $kul, $koru);
        foreach (['gonderen', 'alan'] as $k) if ($y['fis'][$k . '_depo_ref'] === (int)$b[$k . '_depo_ref'] && (int)$b[$k . '_sube_ref'] > 0) $y['fis'][$k . '_sube_ref'] = (int)$b[$k . '_sube_ref'];
        $y['fis']['sube_ref'] = (int)$b['sube_ref'];   // belge no bu şubenin sayacındandır
    } elseif ($m === 'kasa') {
        $y = sebo_kf_yuk($pdo, $f, $kul, $kasaTip > 0 ? $kasaTip : (int)$b['hareket_tipi_ref'], $koru);
        if ((int)$b['sube_ref'] > 0) $y['fis']['sube_ref'] = (int)$b['sube_ref'];
        if ($y['fis']['virman_kasa_ref'] > 0 && $kasaTip <= 0 && (int)$b['hareket_tipi_ref'] > 0) $y['fis']['hareket_tipi_ref'] = (int)$b['hareket_tipi_ref'];
    } else {
        $y = sebo_sg_yuk($pdo, $f, $kul, $koru);
        if ($y['fis']['sube_ref'] !== (int)$b['sube_ref']) throw new InvalidArgumentException('SEBO\'da fişin deposu (şubesi) değiştirilemez, belge numarası o şubenindir. Fişi iptal edip yeni depoda yeniden girin.');
        if ((int)$b['depo_ref'] > 0) $y['fis']['depo_ref'] = (int)$b['depo_ref'];
    }
    return [['islem' => 'duzelt', 'hedef_ref' => $ref, 'belge_no' => (int)$b['belge_no'], 'eski' => ['fis' => $b, 'satirlar' => $satirlar]] + $y, $ayna];
}

/** SEBO'daki fişin bağını bizdeki $f sürümüne taşır; içerik SEBO'dakinden farklıysa düzeltmeyi kuyruğa koyar. @throws InvalidArgumentException */
function sebo_sg_duzelt_kuyruk(PDO $pdo, string $m, array $bag, array $f, int $uid, int $kasaTip = 0): void
{
    if ($m === 'kasa' && $kasaTip === 0) {   // yazılamamış denemede seçilen hareket tipi "Yeniden dene"de kaybolmasın
        foreach (sebo_duzeltme_acik_satirlar($pdo, $m, [(int)$bag['sebo_ref']]) as $r) {
            $tip = (int)($r['yuk']['fis']['hareket_tipi_ref'] ?? 0);
            if ($tip > 0 && $tip !== (int)($r['yuk']['eski']['fis']['hareket_tipi_ref'] ?? 0)) $kasaTip = $tip;
        }
    }
    [$yuk, $ayna] = sebo_sg_duzelt_yuk($pdo, $m, $bag, $f, $uid, $kasaTip);
    $icerik = sebo_sg_icerik($m, $yuk['fis'], $yuk['satirlar']);
    if ($m === 'kasa') {   // hareket tipi ve özel kodu özete girmez; yalnız biri değişse bile SEBO'ya gider
        $tipDeg = (int)$yuk['fis']['hareket_tipi_ref'] !== (int)($yuk['eski']['fis']['hareket_tipi_ref'] ?? 0);
        $ozelDeg = trim((string)($yuk['fis']['ozel_kodu'] ?? '')) !== trim((string)($yuk['eski']['fis']['ozel_kodu'] ?? ''));
        if ($tipDeg || $ozelDeg) $ayna = '';
    }
    if ($icerik !== $ayna) sebo_sg_kuyruk($pdo, $m, (int)$bag['sebo_ref'], $yuk, $uid);   // aynıysa yalnız SEBO'da olmayan alan (evrak no, neden) değişmiştir
    sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['fis_id' => (int)$f['id'], 'durum' => $icerik !== $ayna ? 'duzelt' : 'esit', 'icerik' => $icerik, 'neden' => '']);
}

/** Kuyrukta bekleyen işi geri çeker; ajan işi almışsa false. */
function sebo_sg_geri_cek(PDO $pdo, string $m, array $is, string $mesaj): bool
{
    $st = $pdo->prepare('UPDATE sebo_sync_jobs SET durum = ?, guncelleme = ? WHERE id = ? AND durum IN (?, ?)');
    $st->execute([SeboIsDurumu::IPTAL, date('Y-m-d H:i:s'), (int)$is['son_is_id'], SeboIsDurumu::KUYRUKTA, SeboIsDurumu::TEKRAR_DENE]);
    if ($st->rowCount() !== 1) return false;
    sebo_gonderim_durum_yaz($pdo, (int)$is['id'], [(string)$is['durum'], SeboKayitDurumu::YEREL_TASLAK], ['son_mesaj' => $mesaj], $m);
    return true;
}

/** Eşitleme kilidi (MySQL): SEBO'dan gelen değişiklik ile kullanıcının düzeltmesi aynı anda işlenmesin. */
function sebo_sg_kilit(PDO $pdo, int $sn): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || (int)$pdo->query("SELECT GET_LOCK('asya_sebo_stok_giris', $sn)")->fetchColumn() === 1;
}

function sebo_sg_kilit_birak(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
    try { $pdo->query("SELECT RELEASE_LOCK('asya_sebo_stok_giris')")->fetchColumn(); } catch (Throwable) { /* bağlantı kapanınca düşer */ }
}

/**
 * Düzelt (stok_kaydet.php fis_duzelt): bizdeki yeni sürüm ile SEBO işi TEK transaction'da açılır; SEBO'ya yazılamayacak düzeltme hiç yapılmaz.
 * Eşitleme kapalıysa yalnız bizde düzeltilir ve fişte söylenir. @return array<string,mixed> stok_fis_duzelt dönüşü
 */
function sebo_sg_duzelt(PDO $pdo, int $fisId, array $g, int $uid): array
{
    $m = sebo_sg_modul((string)(stok_fis_ham($pdo, $fisId)['tur'] ?? ''));
    if ($m === null || !sebo_sg_hazir($pdo, $m)) return stok_fis_duzelt($pdo, $fisId, $g, $uid);
    if (!sebo_sg_kilit($pdo, 5)) return stok_hata('SEBO eşitlemesi sürüyor; birkaç saniye sonra yeniden deneyin.');
    try {
        $yeniFis = sebo_sg_bag($pdo, $m, $fisId) === null;
        $s = stok_fis_duzelt($pdo, $fisId, $g, $uid, $yeniFis ? null : static function (int $eski, int $yeni) use ($pdo, $m, $uid, &$yeniFis): void {
            try {
                $yeniFis = sebo_sg_bag_tasi($pdo, $m, $eski, $yeni, $uid);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('Fiş SEBO\'da da var ve orada düzeltilemiyor, bu yüzden burada da değişmedi: ' . $e->getMessage());
            }
        });
    } finally {
        sebo_sg_kilit_birak($pdo);
    }
    if (!$yeniFis || empty($s['ok']) || (string)(stok_fis_ham($pdo, (int)$s['id'])['tarih'] ?? '') < (string)sebo_sg_acik($pdo, $m)) return $s;
    return sebo_sg_sonra($pdo, $s, $uid);
}

/**
 * Kasa Düzelt (kasa_kaydet.php hareket_duzelt): sebo_sg_duzelt'in kasa eşi. @return array<string,mixed> kasa_hareket_duzelt dönüşü
 */
function sebo_sg_kasa_duzelt(PDO $pdo, int $id, array $g, int $uid, int $kasaTip = 0): array
{
    $ekTasi = static function (int $eski, int $yeni) use ($pdo, $g, $uid): void { kf_ek_tasi($pdo, $eski, $yeni, $g, $uid); };
    if (!sebo_sg_hazir($pdo, 'kasa')) return kasa_hareket_duzelt($pdo, $id, $g, $uid, $ekTasi);
    if (!sebo_sg_kilit($pdo, 5)) return kasa_hata('SEBO eşitlemesi sürüyor; birkaç saniye sonra yeniden deneyin.');
    try {
        $f = sebo_kf_oku($pdo, $id);
        $yeniFis = $f === null || sebo_sg_bag($pdo, 'kasa', (int)$f['id']) === null;
        $s = kasa_hareket_duzelt($pdo, $id, $g, $uid, static function (int $eski, int $yeni) use ($pdo, $uid, $kasaTip, $ekTasi, &$yeniFis): void {
            $ekTasi($eski, $yeni);   // SEBO yükü yeni sürümün ek alanlarını okur
            if ($yeniFis) return;
            try {
                $yeniFis = sebo_sg_bag_tasi($pdo, 'kasa', $eski, $yeni, $uid, $kasaTip);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('Fiş SEBO\'da da var ve orada düzeltilemiyor, bu yüzden burada da değişmedi: ' . $e->getMessage());
            }
        });
    } finally {
        sebo_sg_kilit_birak($pdo);
    }
    if (!$yeniFis || empty($s['ok']) || (string)(kasa_hareket_oku($pdo, (int)$s['id'])['tarih'] ?? '') < (string)sebo_sg_acik($pdo, 'kasa')) return $s;
    return sebo_sg_sonra($pdo, $s, $uid, 'kasa', $kasaTip);
}

/** Eski sürümün SEBO bağını yeni sürüme taşır. @return bool true = fiş SEBO'da henüz yok, yeni fiş olarak gönderilecek @throws InvalidArgumentException */
function sebo_sg_bag_tasi(PDO $pdo, string $m, int $eski, int $yeni, int $uid, int $kasaTip = 0): bool
{
    $bag = sebo_sg_bag($pdo, $m, $eski);
    $is = sebo_sg_acik_is($pdo, $m, $eski, $bag['sebo_ref'] !== null ? (int)$bag['sebo_ref'] : null);
    if ($is !== null && $is['yuk']['islem'] === 'iptal') throw new InvalidArgumentException('fiş zaten iptal ediliyor.');
    if ($is !== null && !sebo_sg_geri_cek($pdo, $m, $is, 'Fiş bizde yeniden düzeltildi.')) throw new InvalidArgumentException('fiş şu anda kaydediliyor. Birkaç saniye sonra yeniden deneyin.');
    if ($bag['durum'] === 'gidiyor') {
        sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['fis_id' => $yeni, 'sebo_ref' => null]);
        return true;
    }
    if (sebo_sg_acik($pdo, $m) === null) {
        sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['fis_id' => $yeni, 'durum' => 'farkli', 'icerik' => '']);
        return false;
    }
    if ($bag['durum'] === 'bekliyor') throw new InvalidArgumentException('SEBO\'daki değişiklik buraya henüz alınamadı (' . $bag['neden'] . ')');
    sebo_sg_duzelt_kuyruk($pdo, $m, $bag, $m === 'kasa' ? sebo_kf_oku($pdo, $yeni) : stok_fis_oku($pdo, $yeni), $uid, $kasaTip);
    return false;
}

/** Yazılamayan düzeltmeden vazgeç: bizdeki fiş SEBO'daki hâline döner. @throws InvalidArgumentException */
function sebo_sg_sebo_hali(PDO $pdo, string $m, int $fisId): void
{
    $bag = sebo_sg_bag($pdo, $m, $fisId);
    if ($bag === null || !in_array($bag['durum'], ['duzelt', 'farkli'], true) || sebo_sg_acik_is($pdo, $m, $fisId, (int)$bag['sebo_ref']) !== null) throw new InvalidArgumentException('fişin SEBO\'dan farkı yok ya da düzeltmesi yazılmayı bekliyor.');
    if (sebo_sg_acik($pdo, $m) === null) throw new InvalidArgumentException('eşitleme kapalı.');
    sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['durum' => 'bekliyor', 'icerik' => '', 'ayna_hash' => '-']);
    sebo_sg_tetik($pdo, $m);
}

/** Fiş SEBO'ya yazılmayı bekliyor / yazılıyor mu? (yeni fiş işi −fiş id; düzeltme ve iptal işi SEBO REF ile durur) @return array<string,mixed>|null */
function sebo_sg_acik_is(PDO $pdo, string $m, int $fisId, ?int $ref): ?array
{
    return sebo_duzeltme_acik_satirlar($pdo, $m, $ref ? [-$fisId, $ref] : [-$fisId])[0] ?? null;
}

/** Bizdeki fişi SEBO'ya yazmak üzere kuyruğa koyar. @throws InvalidArgumentException kullanıcıya gösterilecek neden */
function sebo_sg_gonder(PDO $pdo, int $fisId, int $uid, string $defter = 'stok', int $kasaTip = 0, int $belgeRef = 0): void
{
    $f = $defter === 'stok' ? stok_fis_oku($pdo, $fisId) : sebo_sg_fis($pdo, $defter, $fisId);
    $m = sebo_sg_fis_modul($f);
    if ($m === null || ($bas = sebo_sg_acik($pdo, $m)) === null) throw new InvalidArgumentException('eşitleme kapalı.');
    if ($f['durum'] !== 'gecerli') throw new InvalidArgumentException('fiş iptal edilmiş.');
    if ($defter === 'stok' && ($f['kaynak_modul'] ?? '') === 'fatura') throw new InvalidArgumentException('faturanın stok fişi SEBO\'ya ayrıca yazılmaz; SEBO\'da stoğu fatura işler.');
    $fisId = (int)$f['id'];   // virmanın hangi satırından gelinirse gelinsin bağ kaynak satırdadır
    $bag = sebo_sg_bag($pdo, $m, $fisId);
    if ($bag !== null && in_array($bag['durum'], ['duzelt', 'farkli'], true)) {
        if (sebo_sg_acik_is($pdo, $m, $fisId, (int)$bag['sebo_ref']) !== null) throw new InvalidArgumentException('düzeltme zaten yazılmayı bekliyor.');
        stok_tx($pdo, static function () use ($pdo, $m, $bag, $f, $uid): void { sebo_sg_duzelt_kuyruk($pdo, $m, $bag, $f, $uid); });
        return;
    }
    if ((string)$f['tarih'] < $bas) throw new InvalidArgumentException('tarihi eşitleme başlangıcından (' . date('d.m.Y', (int)strtotime($bas)) . ') önce.');
    if ($bag !== null && $bag['durum'] !== 'gidiyor') throw new InvalidArgumentException('fiş zaten SEBO\'da.');
    $kul = sebo_sg_yazan($pdo, $m, $uid);
    $yuk = match ($m) { 'transfer' => sebo_tr_yuk($pdo, $f, $kul), 'kasa' => sebo_kf_yuk($pdo, $f, $kul, $kasaTip, [], $belgeRef), 'dovizli' => sebo_cf_dovizli_yuk($pdo, $f, $kul), 'dekont' => sebo_cf_dekont_yuk($pdo, $f, $kul), 'alis_fatura', 'satis_fatura' => sebo_ab_yuk($pdo, $m, $f, $kul), default => sebo_sg_yuk($pdo, $f, $kul) };
    $pdo->beginTransaction();
    try {
        sebo_sg_kuyruk($pdo, $m, -$fisId, $yuk, $uid);
        $icerik = sebo_sg_icerik($m, $yuk['fis'], $yuk['satirlar']);
        if ($bag === null) {
            $pdo->prepare('INSERT INTO ' . SEBO_STOK_FIS[$m]['bag'] . " (fis_id, durum, icerik, created_at, updated_at) VALUES (?, 'gidiyor', ?, ?, ?)")->execute([$fisId, $icerik, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        } else sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['sebo_ref' => null, 'icerik' => $icerik]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * stok_kaydet.php fis_kaydet / kasa_kaydet.php hareket_ekle / cari_kaydet.php hareket_ekle, virman_ekle sonrası: fişi SEBO'ya yollar; gidemiyorsa nedenini yanıttaki uyarıya ekler. Fiş kaydı her durumda geçerlidir.
 * $defter: $s'nin defteri (kasa: SEBO kasasıyla eşlenmemiş kasanın hareketi sessizce bizde kalır); $kasaTip: seçilen SEBO hareket tipi.
 */
function sebo_sg_sonra(PDO $pdo, array $s, int $uid, string $defter = 'stok', int $kasaTip = 0, int $belgeRef = 0): array
{
    if (empty($s['ok']) || !empty($s['tekrar'])) return $s;
    try {
        $f = sebo_sg_fis($pdo, $defter, (int)$s['id']);
        $m = sebo_sg_fis_modul($f);
        if ($m === null || ($defter === 'stok' && ($f['kaynak_modul'] ?? '') === 'fatura') || sebo_sg_acik($pdo, $m) === null || ($defter === 'kasa' && !sebo_kf_kasa_esli($pdo, $f))) return $s;
        sebo_sg_gonder($pdo, (int)$s['id'], $uid, $defter, $kasaTip, $belgeRef);
    } catch (InvalidArgumentException $e) {
        $s['uyari'] = implode(' · ', array_filter([(string)($s['uyari'] ?? ''), 'SEBO\'ya yazılmadı: ' . $e->getMessage()]));
    } catch (Throwable $e) {
        error_log('[sebo_sg_sonra] ' . $e->getMessage());
        $s['uyari'] = implode(' · ', array_filter([(string)($s['uyari'] ?? ''), 'SEBO\'ya yazılamadı; fişi açıp "Yeniden dene" düğmesini kullanın.']));
    }
    return $s;
}

/**
 * İptal: fiş SEBO'daysa önce SEBO'da iptal edilir, bizdeki fiş SEBO onaylayınca iptal olur (sebo_sg_sonuc).
 * @return array<string,mixed>|null null = SEBO ile ilgisi yok; çağıran stok_fis_iptal / kasa_hareket_iptal / cari_hareket_iptal ile sürdürür
 */
function sebo_sg_iptal(PDO $pdo, int $fisId, string $neden, int $uid, string $defter = 'stok'): ?array
{
    $f = sebo_sg_fis($pdo, $defter, $fisId);
    $m = sebo_sg_fis_modul($f);
    if ($m === null) return null;
    $fisId = (int)$f['id'];
    if (!sebo_sg_hazir($pdo, $m) || ($bag = sebo_sg_bag($pdo, $m, $fisId)) === null || $bag['durum'] === 'iptal') return null;
    if ($f['durum'] !== 'gecerli' || !match ($defter) { 'kasa' => sebo_kf_gorunur($pdo, $f), 'cari' => true, 'fatura' => fatura_gorunur($f) && !fatura_bagli_belgeler($pdo, $fisId), default => stok_fis_gorunur($f) } || mb_strlen(trim($neden)) < 3 || mb_strlen($neden) > 500) return null;   // olağan hata mesajı
    $ref = $bag['sebo_ref'] !== null ? (int)$bag['sebo_ref'] : null;
    $is = sebo_sg_acik_is($pdo, $m, $fisId, $ref);
    if ($is !== null && $is['yuk']['islem'] === 'iptal') return stok_hata('Bu fiş zaten iptal ediliyor.');
    if ($is !== null && !sebo_sg_geri_cek($pdo, $m, $is, 'Fiş bizde iptal edildi.')) return stok_hata('Fiş şu anda kaydediliyor; birkaç saniye sonra yeniden deneyin.');
    if ($bag['durum'] === 'gidiyor') {   // SEBO'da henüz yok (iş geri çekildi ya da yazılamamıştı): yalnız bizde iptal
        sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['durum' => 'iptal', 'sebo_ref' => null]);
        return null;
    }
    if (sebo_sg_acik($pdo, $m) === null) return null;   // eşitleme kapalı: yalnız bizde
    $b = $ref !== null ? sebo_sg_ayna($pdo, $m, $ref) : null;
    if ($b === null) return stok_hata('Fiş SEBO\'ya yeni yazıldı; SEBO\'dan okunması bekleniyor. Birkaç saniye sonra yeniden deneyin.');
    if ((int)$b['silindi'] === 1 || (int)$b['iptal'] === 1) return null;
    if ((string)$b['ozet_hash'] === '') return stok_hata('Fişin son hâli SEBO\'dan okunuyor. Birkaç saniye sonra yeniden deneyin.');
    try {
        $ne = match ($m) {
            'transfer' => ['gonderen_depo_ref' => (int)$b['gonderen_depo_ref'], 'alan_depo_ref' => (int)$b['alan_depo_ref']],
            'kasa' => ['cari_ref' => (int)$b['cari_ref'], 'giren' => $b['giren'], 'cikan' => $b['cikan'], 'virman_kasa_ref' => (int)($b['virman_kasa_ref'] ?? 0)],
            'dovizli' => ['cari_ref' => (int)$b['cari_ref'], 'dov_ref' => (int)$b['dov_ref'], 'dov_giren' => $b['dov_giren'], 'dov_cikan' => $b['dov_cikan']],
            'dekont' => ['borc' => $b['borc'], 'alacak' => $b['alacak']],
            default => ['cari_ref' => (int)$b['cari_ref'], 'fatura_toplami' => number_format((float)$b['fatura_toplami'], 4, '.', '')],
        };
        sebo_sg_kuyruk($pdo, $m, $ref, ['islem' => 'iptal', 'hedef_ref' => $ref, 'belge_no' => (int)$b['belge_no'], 'user_name' => sebo_sg_yazan($pdo, $m, $uid),
            'satir_say' => count(sebo_sg_ayna_satirlar($pdo, $m, $ref)), 'neden' => tr_buyuk($neden)] + $ne, $uid);
    } catch (InvalidArgumentException $e) {
        return stok_hata('Fiş iptal edilmedi: ' . $e->getMessage());
    }
    return ['ok' => true, 'hata' => null, 'id' => $fisId, ($no = $defter === 'stok' ? 'fis_no' : 'belge_no') => (string)$f[$no], 'uyari' => null, 'mesaj' => 'Fiş iptal ediliyor, birkaç saniye sürer'];
}

/**
 * v787: İkinci Sil (kasa) — SEBO'da iptal edilmiş fişin KASAHAREKET satırını silme işini kuyruğa koyar (ajan 1.36.0).
 * SEBO onaylayınca sebo_sg_sonuc() fişi yerelde listeden kaldırır (kasa_hareket_ek.silindi_at); defter satırı ve geçmişi durur.
 * @return array<string,mixed>
 */
function sebo_sg_kasa_sil(PDO $pdo, int $fisId, int $uid): array
{
    $f = sebo_kf_oku($pdo, $fisId);
    if ($f === null) return kasa_hata('Hareket bulunamadı.');
    $fisId = (int)$f['id'];
    if ($f['durum'] !== 'iptal') return kasa_hata('Fiş önce iptal edilir; ikinci Sil iptal edilmiş fişi siler.');
    $bag = sebo_sg_bag($pdo, 'kasa', $fisId);
    if ($bag === null || $bag['sebo_ref'] === null) return kasa_hata('Fişin SEBO bağı yok.');
    $ref = (int)$bag['sebo_ref'];
    if (sebo_sg_acik($pdo, 'kasa') === null) return kasa_hata('Bu fiş SEBO\'da iptal edilmiş; kalıcı silmek için SEBO eşitlemesi açık olmalı (ya da SEBO programından silin).');
    $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
    if ($s !== '' && version_compare($s, SEBO_KASA_EK_AJAN, '<')) {
        return kasa_hata('Kalıcı silme için köprü programı ' . SEBO_KASA_EK_AJAN . ' ya da yenisi gerekli (şu an ' . $s . '). Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi kurmalı.');
    }
    $is = sebo_sg_acik_is($pdo, 'kasa', $fisId, $ref);
    if ($is !== null) {
        return kasa_hata(($is['yuk']['islem'] ?? '') === 'sil' ? 'Bu fiş zaten siliniyor; birkaç saniye sürer.' : 'Bu fişin önceki işlemi henüz tamamlanmadı; birkaç saniye sonra yeniden deneyin.');
    }
    $b = sebo_sg_ayna($pdo, 'kasa', $ref);
    if ($b === null || (int)$b['silindi'] === 1) {
        kf_ek_yaz($pdo, $fisId, ['silindi_at' => date('Y-m-d H:i:s'), 'silindi_by' => $uid], $uid);
        return ['ok' => true, 'hata' => null, 'id' => $fisId, 'belge_no' => (string)$f['belge_no'], 'mesaj' => 'Fiş listeden kaldırıldı'];
    }
    if ((int)$b['iptal'] !== 1) return kasa_hata('Fişin iptali SEBO\'da henüz tamamlanmadı; birkaç saniye sonra yeniden deneyin.');
    if ((int)($b['mh_fis_ref'] ?? 0) > 0) return kasa_hata('Fiş SEBO\'da muhasebeleştirilmiş; silinemez.');
    if ((int)($b['ters_ref'] ?? 0) > 0) return kasa_hata('Fişin SEBO\'da ters kaydı var; silinemez.');
    $tip = trim((string)($b['belge_tipi'] ?? ''));
    $ilgi = trim((string)($b['ilgi_bt'] ?? ''));
    if ($ilgi !== '' && $ilgi !== $tip) return kasa_hata('Fiş SEBO\'da başka bir belgeye bağlı (' . $ilgi . '); oradan silinmeli.');
    if ((int)($b['etkisiz'] ?? 0) !== 0) return kasa_hata('Virmanın karşı satırı doğrudan silinemez.');
    try {
        sebo_sg_kuyruk($pdo, 'kasa', $ref, ['islem' => 'sil', 'hedef_ref' => $ref, 'belge_no' => (int)$b['belge_no'], 'user_name' => sebo_sg_yazan($pdo, 'kasa', $uid)], $uid);
    } catch (InvalidArgumentException $e) {
        return kasa_hata('Fiş silinemedi: ' . $e->getMessage());
    }
    return ['ok' => true, 'hata' => null, 'id' => $fisId, 'belge_no' => (string)$f['belge_no'], 'uyari' => null, 'mesaj' => 'Fiş SEBO\'dan siliniyor, birkaç saniye sürer'];
}

/** Ajan REF ayırdı (commit'ten önce): ayna fişi okuyunca ikinci fiş açılmasın. */
function sebo_sg_rezerv(PDO $pdo, string $m, int $did, int $ref, int $belgeNo): void
{
    $h = (int)($pdo->query('SELECT hedef_ref FROM sebo_duzeltmeler WHERE id = ' . $did)->fetchColumn() ?: 0);
    if ($h < 0) $pdo->prepare('UPDATE ' . SEBO_STOK_FIS[$m]['bag'] . " SET sebo_ref = ?, belge_no = ? WHERE fis_id = ? AND durum = 'gidiyor'")->execute([$ref, $belgeNo, -$h]);
}

/** Ajan sonucu işlendikten sonra. Hata fırlatmaz: SEBO'ya yazılmış iş geri alınamaz; ayna aynı sonuca götürür. */
function sebo_sg_sonuc(PDO $pdo, string $m, int $did): void
{
    try {
        $r = sebo_gonderim_kayit_satir($pdo, $m, $did);
        $y = $r !== null ? json_decode((string)$r['gonderim_yuku'], true) : null;
        if (!is_array($y) || !in_array($r['durum'], [SeboKayitDurumu::ESITLENDI, SeboKayitDurumu::INCELEME_GEREKLI], true)) return;
        if ($y['islem'] === 'sil' && $m === 'kasa') {
            if ($r['durum'] !== SeboKayitDurumu::ESITLENDI) return;
            $ref = (int)$r['hedef_ref'];
            $simdi = date('Y-m-d H:i:s');
            $pdo->prepare("UPDATE sebo_kasa_hareketleri SET silindi = 1, degisme = ?, ozet_hash = '' WHERE sebo_ref = ? OR (belge_tipi = 'KV' AND etkisiz = 1 AND belge_ref = ?)")->execute([$simdi, $ref, $ref]);
            $st = $pdo->prepare('SELECT * FROM sebo_kasa_bag WHERE sebo_ref = ?');
            $st->execute([$ref]);
            $bag = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
            if ($bag !== null && $bag['fis_id'] !== null) {
                sebo_sg_bag_yaz($pdo, 'kasa', (int)$bag['id'], ['durum' => 'iptal', 'ayna_silindi' => 1, 'neden' => '']);
                if (function_exists('kf_ek_yaz')) kf_ek_yaz($pdo, (int)$bag['fis_id'], ['silindi_at' => $simdi, 'silindi_by' => (int)$r['gonderen_id']], (int)$r['gonderen_id']);
                if (function_exists('audit_log_event')) audit_log_event('delete', 'kasa', (int)$bag['fis_id'], null, ['kayit' => 'hareket', 'sebo_ref' => $ref, 'listeden_kaldirildi' => true], (int)$r['gonderen_id']);
            }
            return;
        }
        if ($y['islem'] !== 'iptal') {
            $ref = $y['islem'] === 'ekle' ? (int)$r['sebo_ref'] : (int)$r['hedef_ref'];
            $pdo->prepare('UPDATE ' . SEBO_STOK_FIS[$m]['bag'] . " SET durum = 'esit', updated_at = ? WHERE sebo_ref = ? AND durum = ?")
                ->execute([date('Y-m-d H:i:s'), $ref, $y['islem'] === 'ekle' ? 'gidiyor' : 'duzelt']);
            if ($m === 'kasa' && $r['durum'] === SeboKayitDurumu::ESITLENDI && function_exists('kf_ek_ozel_sebo_hazir') && kf_ek_ozel_sebo_hazir($pdo)) {
                $st = $pdo->prepare('SELECT fis_id FROM sebo_kasa_bag WHERE sebo_ref = ?');
                $st->execute([$ref]);
                $fid = (int)($st->fetchColumn() ?: 0);
                if ($fid > 0) kf_ek_yaz($pdo, $fid, ['ozel_kodu_sebo' => trim((string)($y['fis']['ozel_kodu'] ?? '')) !== '' ? 1 : 0], 0);
            }
            return;
        }
        if ($r['durum'] !== SeboKayitDurumu::ESITLENDI) return;
        sebo_oto_cekirdekleri_yukle();
        $st = $pdo->prepare('SELECT * FROM ' . SEBO_STOK_FIS[$m]['bag'] . ' WHERE sebo_ref = ?');
        $st->execute([(int)$r['hedef_ref']]);
        $bag = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
        if ($bag === null || $bag['fis_id'] === null) return;
        $s = sebo_sg_fis_kapa($pdo, SEBO_STOK_FIS[$m]['defter'], (int)$bag['fis_id'], (string)$y['neden'], (int)$r['gonderen_id']);
        if (!empty($s['ok']) || ($s['kod'] ?? '') === 'zaten_iptal') sebo_sg_bag_yaz($pdo, $m, (int)$bag['id'], ['durum' => 'iptal', 'neden' => '']);
    } catch (Throwable $e) {
        error_log('[sebo_sg_sonuc] ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Ekran (Stok Giriş · Transfer · Kasa · Cari fişleri)
// ---------------------------------------------------------------------------

/** Liste rozetleri. @param list<int> $idler @return array<int,array{sinif:string,metin:string}> */
function sebo_sg_rozetler(PDO $pdo, string $tur, array $idler): array
{
    $m = sebo_sg_modul($tur);
    if (!$idler || $m === null || !sebo_sg_hazir($pdo, $m)) return [];
    $in = implode(',', array_fill(0, count($idler), '?'));
    $st = $pdo->prepare("SELECT fis_id, sebo_ref, durum, belge_no FROM " . SEBO_STOK_FIS[$m]['bag'] . " WHERE fis_id IN ($in)");
    $st->execute(array_values($idler));
    $o = [];
    $r = $st->fetchAll(PDO::FETCH_ASSOC);
    $acik = array_column(sebo_duzeltme_acik_satirlar($pdo, $m, [...array_map(static fn(int $i): int => -$i, array_values($idler)), ...array_map('intval', array_filter(array_column($r, 'sebo_ref')))]), 'yuk', 'hedef_ref');
    foreach ($r as $b) {
        $fid = (int)$b['fis_id'];
        if (isset($acik[-$fid])) $o[$fid] = ['sinif' => 'st-rozet--yon', 'metin' => 'Kaydediliyor'];
        elseif ($b['sebo_ref'] !== null && isset($acik[(int)$b['sebo_ref']])) $o[$fid] = ['sinif' => 'st-rozet--yon', 'metin' => match ($acik[(int)$b['sebo_ref']]['islem'] ?? '') { 'sil' => 'Siliniyor', 'iptal' => 'İptal ediliyor', default => 'Kaydediliyor' }];
        elseif ($b['durum'] === 'farkli') $o[$fid] = ['sinif' => 'st-rozet--uyari', 'metin' => 'SEBO\'dan farklı'];
        elseif ($b['durum'] === 'gidiyor' || $b['durum'] === 'duzelt') $o[$fid] = ['sinif' => 'st-rozet--uyari', 'metin' => 'SEBO\'ya yazılamadı'];
        elseif ($b['durum'] === 'bekliyor') $o[$fid] = ['sinif' => 'st-rozet--uyari', 'metin' => 'SEBO\'da değişti'];
        elseif ($b['belge_no'] !== null) $o[$fid] = ['sinif' => 'st-rozet--sebo', 'metin' => 'SEBO ' . (int)$b['belge_no']];
    }
    return $o;
}

/** Bekleyen belge sayısı (liste en çok 200 satır gösterir). */
function sebo_sg_bekleyen_say(PDO $pdo, string $m): int
{
    $t = SEBO_STOK_FIS[$m];
    return (int)$pdo->query("SELECT COUNT(*) FROM {$t['bag']} b JOIN {$t['ayna']} h ON h.sebo_ref = b.sebo_ref WHERE b.durum = 'bekliyor'")->fetchColumn();
}

/** SEBO'da olup bizde açılamayan (ya da güncellenemeyen) fişler; `ozet` = fişi tanıtan metin. @return list<array{belge_no:mixed,tarih:string,neden:string,ozet:string}> */
function sebo_sg_bekleyenler(PDO $pdo, string $m): array
{
    if (sebo_sg_acik($pdo, $m) === null) return [];
    $t = SEBO_STOK_FIS[$m];
    $cari = "LEFT JOIN sebo_kartlar k ON k.tur = 'cari' AND k.sebo_ref = h.cari_ref";
    [$kol, $kart] = match ($m) {
        'transfer' => ['k.ad AS gonderen, a.ad AS alan', "LEFT JOIN sebo_kartlar k ON k.tur = 'depo' AND k.sebo_ref = h.gonderen_depo_ref LEFT JOIN sebo_kartlar a ON a.tur = 'depo' AND a.sebo_ref = h.alan_depo_ref"],
        'kasa' => ["h.giren, h.cikan, CASE WHEN h.virman_kasa_ref > 0 THEN 'Virman' ELSE k.ad END AS cari", $cari],
        'dovizli' => ['h.dov_giren AS giren, h.dov_cikan AS cikan, h.dov_ref, k.ad AS cari', $cari],
        'dekont' => ['h.borc, h.alacak, h.aciklama', ''],
        default => ['h.fatura_toplami, k.ad AS cari', $cari],
    };
    $l = $pdo->query("SELECT h.sebo_ref, h.belge_no, h.tarih, b.neden, $kol FROM {$t['bag']} b JOIN {$t['ayna']} h ON h.sebo_ref = b.sebo_ref $kart
        WHERE b.durum = 'bekliyor' ORDER BY h.tarih DESC, h.sebo_ref DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($l as &$r) {
        $pb = $m === 'dovizli' ? (SEBO_CF_DOVIZ[(int)$r['dov_ref']] ?? '') : 'TRY';
        $para = static fn(mixed $v): string => cari_tutar_bicim(cari_kurus($v), $pb);
        $r['ozet'] = match ($m) {
            'transfer' => (trim((string)$r['gonderen']) ?: '?') . ' → ' . (trim((string)$r['alan']) ?: '?'),
            'kasa', 'dovizli' => ltrim(trim((string)$r['cari']) . ' · ', ' ·') . ((float)$r['giren'] > 0 ? 'Tahsil ' : 'Tediye ') . $para((float)$r['giren'] > 0 ? $r['giren'] : $r['cikan']),
            'dekont' => ltrim(trim((string)$r['aciklama']) . ' · ', ' ·') . $para(max((float)$r['borc'], (float)$r['alacak'])),
            default => ltrim(trim((string)$r['cari']) . ' · ', ' ·') . $para($r['fatura_toplami']),
        };
    }
    unset($r);
    return $l;
}

/** Fişin SEBO durumu; null = gösterilecek bir şey yok. @return array{tur:string,metin:string,neden?:string,gonder?:string,geri?:bool,tamam?:int}|null */
function sebo_sg_durumu(PDO $pdo, array $f): ?array
{
    $m = sebo_sg_fis_modul($f);
    if ($m === null || !sebo_sg_hazir($pdo, $m) || (SEBO_STOK_FIS[$m]['defter'] !== 'stok' ? !empty($f['kaynak_modul']) : ($f['kaynak_modul'] ?? '') === 'fatura')) return null;
    if ($m === 'kasa' && ($f = sebo_kf_oku($pdo, (int)$f['id'])) === null) return null;   // virmanda bağ kaynak satırdadır
    $id = (int)$f['id']; $t = SEBO_STOK_FIS[$m];
    $bag = sebo_sg_bag($pdo, $m, $id);
    $acik = sebo_sg_acik($pdo, $m);
    if ($bag === null) {
        if ($f['durum'] === 'iptal' || $acik === null || (string)$f['tarih'] < $acik || ($m === 'kasa' && !sebo_kf_kasa_esli($pdo, $f))) return null;
        return ['tur' => 'info', 'metin' => 'Bu fiş SEBO ile eşitlenmedi.', 'gonder' => 'Yeniden dene'];
    }
    $ref = $bag['sebo_ref'] !== null ? (int)$bag['sebo_ref'] : null;
    if (($is = sebo_sg_acik_is($pdo, $m, $id, $ref)) !== null) {
        [$ne, $enAz] = match ($is['yuk']['islem']) { 'sil' => ['Fişin silinmesi', SEBO_KASA_EK_AJAN], 'iptal' => ['Fişin iptali', $t['ajan']], 'duzelt' => ['Düzeltme', SEBO_STOK_FIS_DUZELT_AJAN], default => ['Fiş', $t['ajan']] };
        if ($m === 'kasa' && ($ka = sebo_kasa_gereken_ajan($is['yuk'])) !== '') $enAz = $ka;
        $s = trim((string)$pdo->query('SELECT ajan_surum FROM sebo_kopru WHERE id = 1')->fetchColumn());
        if ($s !== '' && version_compare($s, $enAz, '<')) {
            return ['tur' => 'error', 'metin' => "$ne SEBO'ya yazılamıyor: köprü programı eski. Yönetici SEBO Eşleme › Köprü sekmesinden yeni paketi ($enAz" . ') kurunca kendiliğinden yazılır.'];
        }
        return ['tur' => 'info', 'metin' => match ($is['yuk']['islem']) { 'sil' => 'Fiş SEBO\'dan siliniyor, birkaç saniye sürer.', 'iptal' => 'Fiş iptal ediliyor, birkaç saniye sürer.', default => "$ne kaydediliyor, birkaç saniye sürer." }];
    }
    $st = $pdo->prepare('SELECT * FROM sebo_duzeltmeler WHERE modul = ? AND hedef_ref IN (?, ?) AND durum <> ? ORDER BY id DESC LIMIT 1');
    $st->execute([$m, -$id, $ref ?? 0, SeboKayitDurumu::YEREL_TASLAK]);
    $r = $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
    $hata = $r !== null && in_array($r['durum'], [SeboKayitDurumu::GONDERIM_HATASI, SeboKayitDurumu::INCELEME_GEREKLI], true);
    $neden = $hata ? trim((string)preg_replace('/^SEBO\'ya yazılamadı \(geri alındı\):\s*/u', '', (string)$r['son_mesaj'])) : '';
    $islem = $hata ? (string)(json_decode((string)$r['gonderim_yuku'], true)['islem'] ?? '') : '';
    if ($bag['durum'] === 'iptal') {
        if ($islem === 'sil') return ['tur' => 'error', 'metin' => 'Fiş SEBO\'dan silinemedi.', 'neden' => $neden, 'tamam' => (int)$r['id']];
        return $bag['belge_no'] !== null && $ref !== null ? ['tur' => 'ok', 'metin' => 'SEBO belge no: ' . (int)$bag['belge_no'] . ' (iptal)'] : null;
    }
    if ($bag['durum'] === 'gidiyor') return ['tur' => 'error', 'metin' => 'Fiş SEBO\'ya yazılamadı; yalnız burada duruyor.', 'neden' => $neden, 'gonder' => 'Yeniden dene'];
    if ($bag['durum'] === 'bekliyor') return ['tur' => 'error', 'metin' => 'Fiş SEBO\'da değişti ama buraya işlenemedi; burada eski hâli duruyor.', 'neden' => (string)$bag['neden']];
    $elle = $acik !== null ? ['geri' => true] : [];
    if ($bag['durum'] === 'duzelt') return ['tur' => 'error', 'metin' => 'Düzeltme SEBO\'ya yazılamadı; SEBO\'da fişin eski hâli duruyor.', 'neden' => $neden] + ($elle ? ['gonder' => 'Yeniden dene'] + $elle : []);
    if ($bag['durum'] === 'farkli') return ['tur' => 'error', 'metin' => 'Fiş eşitleme kapalıyken burada düzeltildi; SEBO\'da eski hâli duruyor.'] + ($elle ? ['gonder' => 'Yeniden dene'] + $elle : []);
    if ($islem === 'duzelt' && $r['durum'] === SeboKayitDurumu::GONDERIM_HATASI) return ['tur' => 'error', 'metin' => 'Düzeltmeniz SEBO\'ya yazılmadı; burada fişin SEBO\'daki hâli duruyor.', 'neden' => $neden, 'tamam' => (int)$r['id']];
    if ($islem === 'iptal') return ['tur' => 'error', 'metin' => 'Fişin iptali SEBO\'ya yazılamadı; fiş iki tarafta da geçerli.', 'neden' => $neden, 'tamam' => (int)$r['id']];
    if ($hata) return ['tur' => 'error', 'metin' => 'Fiş SEBO\'ya yazıldı ama SEBO\'da farklı görünüyor; SEBO\'dan kontrol edin.', 'neden' => $neden, 'tamam' => (int)$r['id']];
    $b = $ref !== null ? sebo_sg_ayna($pdo, $m, $ref) : null;
    $p = ['SEBO belge no: ' . (int)$bag['belge_no']];
    if ($b !== null) {
        if (!empty($b['vade']) && substr((string)$b['vade'], 0, 10) !== substr((string)$b['tarih'], 0, 10)) $p[] = 'Vade: ' . date('d.m.Y', (int)strtotime((string)$b['vade']));
        if ($m === 'kasa' && trim((string)$b['hareket_tipi_adi']) !== '') $p[] = 'Hareket tipi: ' . trim((string)$b['hareket_tipi_adi']);
        $adet = array_sum(array_map(static fn(array $s): float => (float)($s['adet'] ?? 0), sebo_sg_ayna_satirlar($pdo, $m, $ref)));
        if ($adet > 0) $p[] = 'Adet: ' . number_format($adet, 0, ',', '.');
        if (trim((string)$b['user_name']) !== '') $p[] = 'SEBO kullanıcısı: ' . trim((string)$b['user_name']);
    }
    return ['tur' => 'ok', 'metin' => implode(' · ', $p)];
}

/** Fiş ayrıntısındaki SEBO satırı + düğmeler (sebo_stok_giris_kaydet.php · sebo_kasa_fis_kaydet.php · sebo_cari_fis_kaydet.php). */
function sebo_sg_durum_html(PDO $pdo, array $f): string
{
    try {
        $d = sebo_sg_durumu($pdo, $f);
    } catch (Throwable $e) {
        error_log('[sebo_sg] durum: ' . $e->getMessage());
        return '';
    }
    if ($d === null) return '';
    $m = (string)sebo_sg_fis_modul($f);
    if ($d['tur'] === 'ok') return '<p class="sebo-kart-kod">' . h($d['metin']) . '</p>';
    $dugme = '';
    [$uc, $yazar] = match (SEBO_STOK_FIS[$m]['defter']) {
        'kasa' => ['sebo_kasa_fis_kaydet.php', static fn(): bool => kasa_can('create')],
        'cari' => ['sebo_cari_fis_kaydet.php', static fn(): bool => cari_can('create')],
        'fatura' => ['sebo_fatura_belge_kaydet.php', static fn(): bool => fatura_can('create')],
        default => ['sebo_stok_giris_kaydet.php', static fn(): bool => stok_can('create')],
    };
    if (sebo_sg_can($m) && $yazar()) {
        $form = static fn(string $islem, string $etiket): string => '<form method="post" action="' . $uc . '"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="' . $islem . '">'
            . (SEBO_STOK_FIS[$m]['defter'] === 'cari' ? '<input type="hidden" name="geri" value="' . h(SEBO_STOK_FIS[$m]['sayfa'] . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')) . '">' : '')
            . '<input type="hidden" name="id" value="' . (int)$f['id'] . '"><input type="hidden" name="duzeltme" value="' . (int)($d['tamam'] ?? 0) . '"><button type="submit" class="btn btn-sm">' . h($etiket) . '</button></form>';
        if (isset($d['gonder'])) $dugme .= $form('gonder', $d['gonder']);
        if (isset($d['geri']) && SEBO_STOK_FIS[$m]['defter'] === 'stok' && stok_can('delete')) $dugme .= $form('sebo_hali', 'SEBO\'daki hâline dön');
        if (isset($d['tamam'])) $dugme .= $form('tamam', 'Tamam');
    }
    return '<div class="sebo-kart-durum' . ($d['tur'] === 'error' ? ' sebo-kart-durum--hata' : '') . '" role="status"><p><b>' . h($d['metin']) . '</b></p>'
        . (($d['neden'] ?? '') !== '' ? '<p>Neden: ' . h($d['neden']) . '</p>' : '')
        . ($dugme !== '' ? '<div class="sebo-kart-durum-islem">' . $dugme . '</div>' : '') . '</div>';
}

/** Listenin üstündeki "Bekleyen SEBO fişleri" bölümü. */
function sebo_sg_bekleyen_html(PDO $pdo, string $tur): string
{
    if (($m = sebo_sg_modul($tur)) === null) return '';
    try { $l = sebo_sg_bekleyenler($pdo, $m); } catch (Throwable $e) { error_log('[sebo_sg] bekleyen: ' . $e->getMessage()); return ''; }
    if (!$l) return '';
    $n = max(count($l), sebo_sg_bekleyen_say($pdo, $m));
    $o = '';
    foreach ($l as $r) {
        $o .= '<li><b>SEBO ' . (int)$r['belge_no'] . '</b> · ' . h(date('d.m.Y', (int)strtotime((string)$r['tarih']))) . ' · ' . h($r['ozet']) . '<small>' . h((string)$r['neden']) . '</small></li>';
    }
    return '<details class="' . ['stok' => 'st', 'kasa' => 'ks', 'cari' => 'cari', 'fatura' => 'ft'][SEBO_STOK_FIS[$m]['defter']] . '-sebo-bekleyen"><summary>Buraya alınamayan SEBO ' . (SEBO_STOK_FIS[$m]['defter'] === 'fatura' ? 'faturası' : 'fişi') . ': ' . $n . '</summary><p>Eksik kart <a href="sebo_esleme.php">SEBO Eşleme</a>\'de kendiliğinden açılır, fiş ardından gelir. Kalanların nedeni altında yazar' . ($n > count($l) ? '; en yeni ' . count($l) . ' kayıt gösteriliyor' : '') . '.</p><ul>' . $o . '</ul></details>';
}
