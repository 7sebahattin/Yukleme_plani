<?php
// =========================================================
// config/sebo_fatura_hazirla_core.php — SEBO Fatura Hazırlama (adım 3; docs/SEBO_FATURA_HAZIRLAMA.md)
//   SEBO araç yüklemesinden (ayna) YEREL ihracat faturası taslağı + maliyet dökümü üretir; SEBO'ya HİÇBİR ŞEY yazmaz.
//   Kurallar SEBO'nun kendi verisinde yeniden üretildi (docs/SEBO_MALIYET_COZUMLEME.md):
//     Satır  = yükleme detayının (ürün, ambalaj) grubu (468/468) · satır Palet = yüklemenin TOPLAM palet sayısı (SEBO böyle yazar)
//              · Net = Safi − Fire · Tutar = Net × Fiyat (fiyat ya da tutar elle; tutar girilirse fiyat = tutar ÷ net, 4 hane)
//     A ürün    = ürün başına Safi kg
//     B ambalaj = satır Adet × AMBALAJSTOK reçetesi (tanım = satırın ambalajı) — (ürün, ambalaj, malzeme) başına
//     C palet   = yükleme detayının her satırı 1 palet; ürün başına PALET_REF × PALETSTOK reçetesi — (ürün, palet, malzeme) başına
//     D ortak   = pasif olmayan her ORTAKMALIYETTANIM; miktar yeri 3 → toplam Safi kg, diğerleri → 1 (tanım −1, ürün −1)
//     Tutar = Miktar × Fiyat (TL; maliyet SEBO'da hep TL)
//   Fiyat önerisi: SEBO'nun hesapladığı güncel maliyet fiyatı (> 0) → yoksa aynı kartın son SEBO faturasındaki fiyatı → yoksa 0.
//     D'de miktar yeri 3 ise SEBO hesabı = yordam sonucu ÷ toplam Safi (SEBO HESAPLANAN_FIYAT kuralı).
//   Satış fiyatı önerisi: aynı cari + ürün (+ ambalaj) + döviz için son SEBO faturasındaki fiyat; yoksa boş (elle girilir).
//   Satır kg başı maliyeti (SEBO IHRACATFATURADETAY.MALIYET_FIYAT kuralı, 319/326): ((ürün A + ürün E) ÷ ürün Safi + (satır ambalajının B'si
//     + satırın palet tanımlarının C'si; palet bağı bilinmiyorsa ürünün tüm C'si) ÷ satır Safi + D ÷ toplam Safi) ÷ kur → sfh_satir_kg().
// Kapı: muhasebe_sayfa_can('sebo_fatura_hazirla') (Gör) + muhasebe_sayfa_islem_can(…, create|edit|delete) — VARSAYILAN KAPALI.
// Tablolar yalnız migrate.php › "SEBO Köprüsü" kartı (sebo_hazirlik_tablolar). Sitede Firebird YÜKLENMEZ.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/db_tx_helpers.php';

const SFH_SAYFA = 'sebo_fatura_hazirla';
const SFH_AUDIT = 'sebo_fatura_hazirla';
// E (özel maliyet) yalnız SEBO faturasından açılan düzeltme taslağında gelir (yüklemeden hesaplanan taslakta yoktur).
const SFH_GRUPLAR = ['A' => 'Ürün', 'B' => 'Ambalaj', 'C' => 'Palet', 'D' => 'Ortak maliyet', 'E' => 'Özel maliyet'];
/** Miktarı elle yazılabilen maliyet grupları (SEBO'nun Maliyet Tablosu: ürün ve ortak açık, ambalaj ve palet kilitli). */
const SFH_MIKTAR_YAZILAN = ['A', 'D'];
const SFH_KAYNAKLAR = ['sebo' => 'Hesaplanan fiyat', 'son' => 'son fatura', 'elle' => 'elle', 'yok' => 'fiyat yok'];
const SFH_SINIR = ['satir_azami' => 200, 'maliyet_azami' => 2000, 'sayi_azami' => 1.0e12];
const SFH_ACIKLAMA_SINIR = 100;
const SFH_COK_YUKLEME_KAPALI = 'Bir faturaya birden çok yükleme eklemek için Şema Migrasyon › SEBO Köprüsü kartını bir kez çalıştırın.';
// v738: Taslak ek alanları (sebo_fatura_taslak_ek; sahip 26.12.2026 GO'su). Sınırlar ayna faturasıyla birebir aynı.
const SFH_EK_ALANLAR = [
    'fatura_no'   => ['tip' => 'tam',     'etiket' => 'Fatura No (Logo)', 'uz' => 0],
    'gcb_no'      => ['tip' => 'metin',   'etiket' => 'GÇB No',           'uz' => 20],
    'takip_no'    => ['tip' => 'metin',   'etiket' => 'Takip No',         'uz' => 20],
    'gonderici'   => ['tip' => 'metin',   'etiket' => 'Gönderici',        'uz' => 80],
    'avans'       => ['tip' => 'ondalik', 'etiket' => 'Avans',            'uz' => 0],
    'teslim_kodu' => ['tip' => 'metin',   'etiket' => 'Teslim kodu',      'uz' => 10],
    'teslim_yeri' => ['tip' => 'metin',   'etiket' => 'Teslim yeri',      'uz' => 60],
    'cikis_yeri'  => ['tip' => 'metin',   'etiket' => 'Çıkış yeri',       'uz' => 60],
];
// SEBO formunda olup taslakta olmayan alanlar (sebo_fatura_taslak_ek2). KDV % boşsa 0'dır; Net tutar = Tutar − Masraf.
const SFH_EK2_ALANLAR = [
    'kdv_orani'      => ['tip' => 'yuzde',   'etiket' => 'KDV %',          'uz' => 0],
    'gonderim_sekli' => ['tip' => 'secim',   'etiket' => 'Gönderim şekli', 'uz' => 0],
    'masraf_tutar'   => ['tip' => 'ondalik', 'etiket' => 'Masraf',         'uz' => 0],
    'notlar'         => ['tip' => 'not',     'etiket' => 'Notlar',         'uz' => 2000],
];

/** @return array<string,int|float|string|null> */
function sfh_ek_varsayilan(): array
{
    return [
        'fatura_no' => null, 'gcb_no' => '', 'takip_no' => '', 'gonderici' => '',
        'avans' => null, 'teslim_kodu' => '', 'teslim_yeri' => '', 'cikis_yeri' => '',
    ];
}

/** Taslak ek alanlarını okur; tablo yoksa ya da satır yoksa varsayılan boş dizi döner. @return array<string,int|float|string|null> */
function sfh_ek_oku(PDO $pdo, int $id, bool $kilitle = false): array
{
    $v = sfh_ek_varsayilan();
    if (!function_exists('sebo_taslak_ek_hazir') || !sebo_taslak_ek_hazir($pdo)) return $v;
    $sql = 'SELECT fatura_no, gcb_no, takip_no, gonderici, avans, teslim_kodu, teslim_yeri, cikis_yeri FROM sebo_fatura_taslak_ek WHERE taslak_id = ?' . ($kilitle ? db_for_update($pdo) : '');
    $st = $pdo->prepare($sql);
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return $v;
    return [
        'fatura_no'   => $r['fatura_no'] === null || $r['fatura_no'] === '' ? null : (int)$r['fatura_no'],
        'gcb_no'      => (string)($r['gcb_no'] ?? ''),
        'takip_no'    => (string)($r['takip_no'] ?? ''),
        'gonderici'   => (string)($r['gonderici'] ?? ''),
        'avans'       => $r['avans'] === null || $r['avans'] === '' ? null : round((float)$r['avans'], 4),
        'teslim_kodu' => (string)($r['teslim_kodu'] ?? ''),
        'teslim_yeri' => (string)($r['teslim_yeri'] ?? ''),
        'cikis_yeri'  => (string)($r['cikis_yeri'] ?? ''),
    ];
}

/** Taslak ek alanlarını yazar (işlem içinde çağrılır; MySQL ve SQLite uyumlu). */
function sfh_ek_yaz(PDO $pdo, int $id, array $ek): void
{
    if (!function_exists('sebo_taslak_ek_hazir') || !sebo_taslak_ek_hazir($pdo)) return;
    $pdo->prepare('DELETE FROM sebo_fatura_taslak_ek WHERE taslak_id = ?')->execute([$id]);
    $dolu = $ek['fatura_no'] !== null || $ek['avans'] !== null
        || $ek['gcb_no'] !== '' || $ek['takip_no'] !== '' || $ek['gonderici'] !== ''
        || $ek['teslim_kodu'] !== '' || $ek['teslim_yeri'] !== '' || $ek['cikis_yeri'] !== '';
    if (!$dolu) return;
    $pdo->prepare('INSERT INTO sebo_fatura_taslak_ek (taslak_id, fatura_no, gcb_no, takip_no, gonderici, avans, teslim_kodu, teslim_yeri, cikis_yeri, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $id, $ek['fatura_no'], $ek['gcb_no'], $ek['takip_no'], $ek['gonderici'],
        $ek['avans'], $ek['teslim_kodu'], $ek['teslim_yeri'], $ek['cikis_yeri'], date('Y-m-d H:i:s'),
    ]);
}

/** @return array{kdv_orani:?float,gonderim_sekli:?int,masraf_tutar:?float,notlar:string} */
function sfh_ek2_varsayilan(): array
{
    return ['kdv_orani' => null, 'gonderim_sekli' => null, 'masraf_tutar' => null, 'notlar' => ''];
}

/** KDV %, gönderim şekli, masraf ve notlar; tablo ya da kayıt yoksa varsayılan. @return array{kdv_orani:?float,gonderim_sekli:?int,masraf_tutar:?float,notlar:string} */
function sfh_ek2_oku(PDO $pdo, int $id, bool $kilitle = false): array
{
    if (!sebo_taslak_ek2_hazir($pdo)) return sfh_ek2_varsayilan();
    $st = $pdo->prepare('SELECT kdv_orani, gonderim_sekli, masraf_tutar, notlar FROM sebo_fatura_taslak_ek2 WHERE taslak_id = ?' . ($kilitle ? db_for_update($pdo) : ''));
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return sfh_ek2_varsayilan();
    return [
        'kdv_orani'      => $r['kdv_orani'] === null ? null : round((float)$r['kdv_orani'], 3),
        'gonderim_sekli' => $r['gonderim_sekli'] === null ? null : (int)$r['gonderim_sekli'],
        'masraf_tutar'   => $r['masraf_tutar'] === null ? null : round((float)$r['masraf_tutar'], 4),
        'notlar'         => (string)($r['notlar'] ?? ''),
    ];
}

/** İşlem içinde çağrılır; hepsi boşsa satır tutulmaz. */
function sfh_ek2_yaz(PDO $pdo, int $id, array $ek): void
{
    if (!sebo_taslak_ek2_hazir($pdo)) return;
    $pdo->prepare('DELETE FROM sebo_fatura_taslak_ek2 WHERE taslak_id = ?')->execute([$id]);
    if (array_intersect_key($ek, sfh_ek2_varsayilan()) === sfh_ek2_varsayilan()) return;
    $pdo->prepare('INSERT INTO sebo_fatura_taslak_ek2 (taslak_id, kdv_orani, gonderim_sekli, masraf_tutar, notlar, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, $ek['kdv_orani'], $ek['gonderim_sekli'], $ek['masraf_tutar'], $ek['notlar'], date('Y-m-d H:i:s')]);
}

/** A3.1 (K7): Taslak kullanıcı açtıktan sonra başka bir pencerede değiştiyse fırlatılır. */
final class SfhTaslakDegistiException extends RuntimeException
{
    public readonly array $guncel;
    public readonly string $kim;
    public readonly string $saat;

    public function __construct(string $mesaj, array $guncel, string $kim = '', string $saat = '')
    {
        parent::__construct($mesaj);
        $this->guncel = $guncel;
        $this->kim = $kim;
        $this->saat = $saat;
    }
}

function sfh_can(): bool { return muhasebe_sayfa_can(SFH_SAYFA); }
function sfh_islem_can(string $eylem): bool { return muhasebe_sayfa_islem_can(SFH_SAYFA, $eylem); }

/** Ekranın çalışması için gereken TÜM tablolar (köprü + yükleme + fatura + maliyet aynası + taslaklar). */
function sfh_hazir(PDO $pdo): bool
{
    return sebo_kopru_hazir($pdo) && sebo_yukleme_hazir($pdo) && sebo_fatura_hazir($pdo) && sebo_maliyet_hazir($pdo) && sebo_hazirlik_hazir($pdo);
}

/** TR/EN ondalık girdi: "1.234,56" · "1234,56" · "1234.56". Boş → null. @throws InvalidArgumentException */
function sfh_sayi(mixed $v, string $alan, bool $bosOlur = true): ?float
{
    if ($v === null || (is_string($v) && trim($v) === '')) {
        if ($bosOlur) return null;
        throw new InvalidArgumentException("$alan boş olamaz.");
    }
    if (is_int($v) || is_float($v)) $s = (string)$v;
    elseif (is_string($v)) {
        $s = str_replace([' ', "\u{00A0}"], '', trim($v));
        if (str_contains($s, ',')) $s = str_replace(['.', ','], ['', '.'], $s);
    } else throw new InvalidArgumentException("$alan sayı olmalı.");
    if (!preg_match('/^\d+(\.\d+)?$/', $s)) throw new InvalidArgumentException("$alan geçerli, eksi olmayan bir sayı olmalı.");
    $f = (float)$s;
    if ($f > SFH_SINIR['sayi_azami']) throw new InvalidArgumentException("$alan çok büyük.");
    return $f;
}

/** K2 varsayılanı: "1.250" gibi hem binlik hem ondalık okunabilecek yazımlar sorulur / sunucuda reddedilir. */
const SFH_BELIRSIZ_SAYI_SOR = true;

/** Belirsiz yazım mı? Virgül yok ve ^\d{1,3}(\.\d{3})+$ kalıbında (örn. 1.250, 15.000, 1.234.567). */
function sfh_belirsiz_sayi(string $v): bool
{
    $s = str_replace([' ', "\u{00A0}"], '', trim($v));
    if ($s === '' || str_contains($s, ',')) return false;
    return (bool)preg_match('/^\d{1,3}(\.\d{3})+$/', $s);
}

/** Yalnız kullanıcının gönderdiği metinlerde belirsiz yazımı reddeder (DB yedek değerlerine uygulanmaz). @throws InvalidArgumentException */
function sfh_belirsiz_denetle(mixed $v, string $alan): void
{
    if (!SFH_BELIRSIZ_SAYI_SOR || !is_string($v) || !sfh_belirsiz_sayi($v)) return;
    $temiz = str_replace([' ', "\u{00A0}"], '', trim($v));
    $binlik = ltrim(str_replace('.', '', $temiz), '0');
    if ($binlik === '') $binlik = '0';
    if (substr_count($temiz, '.') === 1) {
        $ondalik = rtrim(rtrim(str_replace('.', ',', $temiz), '0'), ',');
        if ($ondalik === '') $ondalik = '0';
        throw new InvalidArgumentException("$alan: \"$temiz\" iki türlü okunabilir. $binlik ya da $ondalik yazın.");
    }
    throw new InvalidArgumentException("$alan: \"$temiz\" noktasız yazın ($binlik).");
}

// ---------------------------------------------------------------------------
// Saf hesap (veritabanı yok) — testler bunları gerçek SEBO verisiyle karşılaştırır
// ---------------------------------------------------------------------------

/**
 * Yükleme detayından fatura satırları: (ürün, ambalaj) grubu, ürün REF → ambalaj REF sırasıyla (SEBO sırası). Palet = yüklemenin toplam palet sayısı.
 * @param list<array<string,mixed>> $detay sebo_yukleme_detaylari satırları (satir_no sırasıyla)
 * @return list<array{satir_no:int,stok_ref:int,ambalaj_ref:int,palet:float,adet:float,darali:float,dara:float,safi:float,fire:float,net:float}>
 */
function sfh_satirlar_hesapla(array $detay): array
{
    $g = [];
    foreach ($detay as $d) {
        $stok = (int)($d['stok_ref'] ?? 0);
        if ($stok <= 0) continue;
        $amb = max(0, (int)($d['ambalaj_ref'] ?? 0));
        $k = $stok . '|' . $amb;
        $g[$k] ??= ['stok_ref' => $stok, 'ambalaj_ref' => $amb, 'adet' => 0.0, 'darali' => 0.0, 'dara' => 0.0, 'safi' => 0.0];
        foreach (['adet', 'darali', 'dara', 'safi'] as $c) $g[$k][$c] += (float)($d[$c] ?? 0);
    }
    $palet = (float)count(array_filter($detay, static fn(array $d): bool => (int)($d['stok_ref'] ?? 0) > 0));
    // SEBO satırları ürün REF'i, sonra ambalaj REF'i sırasıyla yazar (gerçek kopyada 468/468).
    uasort($g, static fn(array $x, array $y): int => $x['stok_ref'] <=> $y['stok_ref'] ?: $x['ambalaj_ref'] <=> $y['ambalaj_ref']);
    $o = [];
    $no = 0;
    foreach ($g as $r) {
        $safi = round($r['safi'], 4);
        $o[] = ['satir_no' => ++$no, 'stok_ref' => $r['stok_ref'], 'ambalaj_ref' => $r['ambalaj_ref'], 'palet' => $palet,
            'adet' => round($r['adet'], 3), 'darali' => round($r['darali'], 4), 'dara' => round($r['dara'], 4), 'safi' => $safi, 'fire' => 0.0, 'net' => $safi];
    }
    return $o;
}

/**
 * Maliyet satırları (fiyatsız): A/B/C/D, SEBO'nun miktar kurallarıyla. Miktarı 0 olan A/B/C satırı yazılmaz.
 * @param list<array<string,mixed>> $satirlar sfh_satirlar_hesapla() çıktısı
 * @param list<array<string,mixed>> $detay    yükleme detayı (C için palet tanımı)
 * @param array{ambalaj:array<int,list<array{stok_ref:int,miktar:float}>>,palet:array<int,list<array{stok_ref:int,miktar:float}>>} $recete tanım → malzemeler
 * @param list<array<string,mixed>> $ortak    sebo_ortak_maliyet_tanimlari satırları
 * @return list<array{grubu:string,sira:int,tanim_ref:int,stok_ref:int,urun_ref:int,ortak_ref:?int,miktar_yeri:?int,miktar:float}>
 */
function sfh_maliyet_hesapla(array $satirlar, array $detay, array $recete, array $ortak): array
{
    $A = $B = $C = [];
    $urunler = [];
    $toplamSafi = 0.0;
    foreach ($satirlar as $s) {
        $u = (int)$s['stok_ref'];
        $urunler[$u] = true;
        $toplamSafi += (float)$s['safi'];
        $A[$u] = ($A[$u] ?? 0.0) + (float)$s['safi'];
        foreach ($recete['ambalaj'][(int)$s['ambalaj_ref']] ?? [] as $r) {
            $k = $u . '|' . (int)$s['ambalaj_ref'] . '|' . (int)$r['stok_ref'];
            $B[$k] = ($B[$k] ?? 0.0) + (float)$s['adet'] * (float)$r['miktar'];
        }
    }
    foreach ($detay as $d) {
        $u = (int)($d['stok_ref'] ?? 0);
        if (!isset($urunler[$u])) continue;
        $p = (int)($d['palet_ref'] ?? 0);
        foreach ($recete['palet'][$p] ?? [] as $r) {
            $k = $u . '|' . $p . '|' . (int)$r['stok_ref'];
            $C[$k] = ($C[$k] ?? 0.0) + (float)$r['miktar'];
        }
    }
    $o = [];
    $sira = 0;
    foreach ($A as $u => $m) {
        if (round($m, 4) == 0.0) continue;
        $o[] = ['grubu' => 'A', 'sira' => ++$sira, 'tanim_ref' => $u, 'stok_ref' => $u, 'urun_ref' => $u, 'ortak_ref' => null, 'miktar_yeri' => null, 'miktar' => round($m, 4)];
    }
    foreach (['B' => $B, 'C' => $C] as $grup => $liste) {
        foreach ($liste as $k => $m) {
            if (round($m, 4) == 0.0) continue;
            [$u, $t, $st] = array_map('intval', explode('|', $k));
            $o[] = ['grubu' => $grup, 'sira' => ++$sira, 'tanim_ref' => $t, 'stok_ref' => $st, 'urun_ref' => $u, 'ortak_ref' => null, 'miktar_yeri' => null, 'miktar' => round($m, 4)];
        }
    }
    foreach ($ortak as $t) {
        if ((int)($t['pasif'] ?? 0) === 1 || (int)($t['stok_ref'] ?? 0) <= 0) continue;
        $yer = $t['miktar_yeri'] === null ? null : (int)$t['miktar_yeri'];
        $o[] = ['grubu' => 'D', 'sira' => ++$sira, 'tanim_ref' => -1, 'stok_ref' => (int)$t['stok_ref'], 'urun_ref' => -1, 'ortak_ref' => (int)$t['sebo_ref'],
            'miktar_yeri' => $yer, 'miktar' => $yer === 3 ? round($toplamSafi, 4) : 1.0];
    }
    return $o;
}

/**
 * Maliyet fiyatı önerisi (v741: SEBO gibi yalnız hesaplanan fiyat yazılır; hesaplanan yoksa ürün, ambalaj ve palet BOŞ, ortak maliyet 0 gelir; son faturanın fiyatı
 * kendiliğinden yazılmaz — Maliyetler penceresinde tek dokunuşluk öneri olarak durur). $sebo: stok_ref → [maliyet_referansi, fiyat].
 * @return array{fiyat:float,hesaplanan:?float,kaynak:string}
 */
function sfh_maliyet_fiyat_oner(array $m, array $sebo, float $toplamSafi): array
{
    $hes = null;
    $f = $sebo[(int)$m['stok_ref']] ?? null;
    if ($f !== null && $f['fiyat'] !== null && in_array((int)$f['maliyet_referansi'], [1, 2, 3, 4], true)) {
        $hes = (float)$f['fiyat'];
        if ($m['grubu'] === 'D' && (int)($m['miktar_yeri'] ?? 0) === 3) $hes = $toplamSafi > 0 ? round($hes / $toplamSafi, 4) : 0.0;
        $hes = round($hes, 4);
    }
    if ($hes !== null) return ['fiyat' => $hes, 'hesaplanan' => $hes, 'kaynak' => 'sebo'];   // 0 da hesaplanmış fiyattır (SEBO 0,0000 yazar)
    return ['fiyat' => 0.0, 'hesaplanan' => null, 'kaynak' => $m['grubu'] === 'D' ? 'sebo' : 'yok'];   // SEBO'da fiyatsız ortak maliyet 0,0000, ötekiler boş gelir
}

/** Para yuvarlama (SEBO tutarları 4 hane saklar; ekranda 2 hane). */
function sfh_tutar(float $miktar, float $fiyat): float { return round($miktar * $fiyat, 2); }

/**
 * Satırların kg başı maliyeti (TL), grup grup; SEBO IHRACATFATURADETAY.MALIYET_FIYAT kuralı. TEK KAYNAK: taslak özeti, fatura ekranı, baskı.
 *   A ve E: ürünün toplamı ÷ ürünün safisi · B: satırın ambalajı ÷ satır safi · D: tümü ÷ toplam safi
 *   C: satırın palet tanımlarınınki ÷ satır safi (satır `palet_tanimlari`: list<int>; null / yok = bağ bilinmiyor → ürünün tüm C'si)
 * Çok yüklemeli faturada (v747) aynı ürün + ambalaj ya da aynı palet tanımı BAŞKA yüklemenin satırında da varsa kalem o satırlarla ortaktır: payda
 * o satırların safisini de alır (yoksa kalem iki kez sayılırdı). Tek yüklemeli faturada sonuç değişmez.
 * assets/sebo_fatura_hazirla.js toplamlar() aynı hesabı yazarken yapar.
 * @return list<array{A:float,B:float,C:float,D:float,E:float}> satır sırasıyla, yuvarlanmamış
 */
function sfh_satir_kg(array $satirlar, array $maliyet): array
{
    $urun = ['A' => [], 'E' => []];
    $tanim = ['B' => [], 'C' => []];
    $D = 0.0;
    foreach ($maliyet as $m) {
        $g = (string)$m['grubu'];
        $t = (float)($m['tutar'] ?? 0);
        $u = (int)($m['urun_ref'] ?? 0);
        $x = (int)($m['tanim_ref'] ?? 0);
        if (isset($urun[$g])) $urun[$g][$u] = ($urun[$g][$u] ?? 0.0) + $t;
        elseif (isset($tanim[$g])) $tanim[$g][$u][$x] = ($tanim[$g][$u][$x] ?? 0.0) + $t;
        elseif ($g === 'D') $D += $t;
    }
    $toplamSafi = 0.0;
    $urunSafi = [];
    foreach ($satirlar as $s) {
        $toplamSafi += (float)($s['safi'] ?? 0);
        $urunSafi[(int)$s['stok_ref']] = ($urunSafi[(int)$s['stok_ref']] ?? 0.0) + (float)($s['safi'] ?? 0);
    }
    // Kalemi paylaşan başka yükleme satırlarının safisi (tek yüklemede hep 0).
    $satirlar = array_values($satirlar);
    $cokYuk = count(array_unique(array_map(static fn(array $s): int => (int)($s['yukleme_ref'] ?? 0), $satirlar))) > 1;
    $ortakSafi = static function (int $i, callable $paylasir) use ($satirlar, $cokYuk): float {
        if (!$cokYuk) return 0.0;
        $t = 0.0;
        foreach ($satirlar as $j => $d) {
            if ($j !== $i && (int)$d['stok_ref'] === (int)$satirlar[$i]['stok_ref'] && (int)($d['yukleme_ref'] ?? 0) !== (int)($satirlar[$i]['yukleme_ref'] ?? 0) && $paylasir($d)) $t += (float)($d['safi'] ?? 0);
        }
        return $t;
    };
    $o = [];
    foreach ($satirlar as $i => $s) {
        $u = (int)$s['stok_ref'];
        $sf = (float)($s['safi'] ?? 0);
        $us = $urunSafi[$u] ?? 0.0;
        $c = $tanim['C'][$u] ?? [];
        if (is_array($s['palet_tanimlari'] ?? null)) $c = array_intersect_key($c, array_flip($s['palet_tanimlari']));
        $amb = (int)($s['ambalaj_ref'] ?? 0);
        $bPay = $sf + $ortakSafi($i, static fn(array $d): bool => (int)($d['ambalaj_ref'] ?? 0) === $amb);
        $cKg = 0.0;
        if ($sf > 0 && !$cokYuk) $cKg = array_sum($c) / $sf;
        elseif ($sf > 0) foreach ($c as $x => $t) $cKg += $t / ($sf + $ortakSafi($i, static fn(array $d): bool => !is_array($d['palet_tanimlari'] ?? null) || in_array((int)$x, $d['palet_tanimlari'], true)));
        $o[] = [
            'A' => $us > 0 ? ($urun['A'][$u] ?? 0.0) / $us : 0.0,
            'B' => $sf > 0 ? ($tanim['B'][$u][$amb] ?? 0.0) / $bPay : 0.0,
            'C' => $cKg,
            'D' => $toplamSafi > 0 ? $D / $toplamSafi : 0.0,
            'E' => $us > 0 ? ($urun['E'][$u] ?? 0.0) / $us : 0.0,
        ];
    }
    return $o;
}

/**
 * Taslak özeti: satış (döviz + TL), maliyet (TL), kâr, kg başı değerler, grup toplamları ve satır kg başı maliyeti (SEBO kuralı).
 * @return array<string,mixed>
 */
function sfh_ozet(array $taslak, array $satirlar, array $maliyet): array
{
    $kur = (float)($taslak['dov_kuru'] ?? 0);
    $kurVar = $kur > 0;
    $safi = array_sum(array_map(static fn(array $s): float => (float)$s['safi'], $satirlar));
    $net = array_sum(array_map(static fn(array $s): float => (float)$s['net'], $satirlar));
    $tutar = round(array_sum(array_map(static fn(array $s): float => (float)($s['tutar'] ?? 0), $satirlar)), 2);
    $grup = array_fill_keys(array_keys(SFH_GRUPLAR), 0.0);
    foreach ($maliyet as $m) $grup[(string)$m['grubu']] += (float)$m['tutar'];
    $maliyetTop = round(array_sum($grup), 2);
    $satirMal = [];
    $satirKg = sfh_satir_kg($satirlar, $maliyet);
    foreach (array_values($satirlar) as $i => $s) {
        $tl = array_sum($satirKg[$i]);
        $satirMal[(int)($s['id'] ?? $s['satir_no'])] = ['tl' => round($tl, 4), 'doviz' => $kurVar ? round($tl / $kur, 4) : null];
    }
    $satisTl = $kurVar ? round($tutar * $kur, 2) : null;
    $kar = $satisTl === null ? null : round($satisTl - $maliyetTop, 2);
    return [
        'safi' => round($safi, 4), 'net' => round($net, 4), 'tutar' => $tutar, 'kur' => $kurVar ? $kur : null,
        'net_tutar' => round($tutar - (float)($taslak['masraf_tutar'] ?? 0), 2),
        'satis_tl' => $satisTl, 'maliyet' => $maliyetTop, 'grup' => array_map(static fn(float $v): float => round($v, 2), $grup),
        'kar' => $kar, 'kar_orani' => $kar === null || $satisTl == 0.0 ? null : round($kar / $satisTl * 100, 2),
        'kg_maliyet' => $safi > 0 ? round($maliyetTop / $safi, 4) : null,
        'kg_satis_tl' => $satisTl !== null && $net > 0 ? round($satisTl / $net, 4) : null,
        'satir_maliyet' => $satirMal,
        'eksik_satis' => count(array_filter($satirlar, static fn(array $s): bool => $s['fiyat'] === null)),
        'fiyatsiz_satir' => count(array_filter($satirlar, static fn(array $s): bool => $s['fiyat'] === null && ($s['tutar'] ?? null) === null)),
        'eksik_maliyet' => count(array_filter($maliyet, static fn(array $m): bool => (string)($m['fiyat_kaynak'] ?? '') === 'yok')),
        'maliyet_say' => count($maliyet),
    ];
}

// ---------------------------------------------------------------------------
// Veritabanı okumaları (ayna + adım 2 tanımları)
// ---------------------------------------------------------------------------

/** @return array{ambalaj:array<int,list<array{stok_ref:int,miktar:float}>>,palet:array<int,list<array{stok_ref:int,miktar:float}>>} */
function sfh_receteler(PDO $pdo): array
{
    $o = ['ambalaj' => [], 'palet' => []];
    foreach ($pdo->query('SELECT tur, tanim_ref, stok_ref, miktar FROM sebo_maliyet_receteleri ORDER BY tur, tanim_ref, sebo_ref') as $r) {
        if (!isset($o[$r['tur']])) continue;
        $o[$r['tur']][(int)$r['tanim_ref']][] = ['stok_ref' => (int)$r['stok_ref'], 'miktar' => (float)$r['miktar']];
    }
    return $o;
}

/** @return list<array<string,mixed>> */
function sfh_ortak_tanimlar(PDO $pdo): array
{
    return $pdo->query('SELECT sebo_ref, adi, stok_ref, miktar_yeri, pasif FROM sebo_ortak_maliyet_tanimlari ORDER BY sebo_ref')->fetchAll(PDO::FETCH_ASSOC);
}

/** @param list<int> $stoklar @return array<int,array{maliyet_referansi:?int,fiyat:?float}> */
function sfh_sebo_fiyatlari(PDO $pdo, array $stoklar): array
{
    $stoklar = array_values(array_unique(array_map('intval', $stoklar)));
    if (!$stoklar) return [];
    $st = $pdo->prepare('SELECT stok_ref, maliyet_referansi, fiyat FROM sebo_maliyet_fiyatlari WHERE stok_ref IN (' . implode(',', array_fill(0, count($stoklar), '?')) . ')');
    $st->execute($stoklar);
    $o = [];
    foreach ($st as $r) $o[(int)$r['stok_ref']] = ['maliyet_referansi' => $r['maliyet_referansi'] === null ? null : (int)$r['maliyet_referansi'], 'fiyat' => $r['fiyat'] === null ? null : (float)$r['fiyat']];
    return $o;
}

/**
 * Aynı (grup, kart) için kesilmiş son SEBO faturasındaki, 0'dan büyük maliyet fiyatı ve faturanın tarihi (yalnız ekranda öneri).
 * @return array<string,array{fiyat:float,tarih:string}> "grup|stok" → fiyat + tarih
 */
function sfh_son_maliyet_fiyatlari(PDO $pdo, array $stoklar): array
{
    $stoklar = array_values(array_unique(array_map('intval', $stoklar)));
    if (!$stoklar) return [];
    $st = $pdo->prepare('SELECT m.grubu, m.stok_ref, m.fiyat, f.tarih FROM sebo_ihracat_fatura_maliyetleri m
        JOIN sebo_ihracat_faturalari f ON f.sebo_ref = m.belge_ref
        WHERE f.silindi = 0 AND f.iptal = 0 AND m.fiyat > 0 AND m.stok_ref IN (' . implode(',', array_fill(0, count($stoklar), '?')) . ')
        ORDER BY f.tarih DESC, f.sebo_ref DESC, m.sebo_ref DESC');
    $st->execute($stoklar);
    $o = [];
    foreach ($st as $r) $o[$r['grubu'] . '|' . (int)$r['stok_ref']] ??= ['fiyat' => round((float)$r['fiyat'], 4), 'tarih' => (string)$r['tarih']];
    return $o;
}

/**
 * Satış fiyatı önerisi: aynı cari + döviz + ürün (+ ambalaj önce) için son SEBO faturasındaki fiyat.
 * @return array<string,float> "stok|ambalaj" ve "stok|*" → fiyat
 */
function sfh_son_satis_fiyatlari(PDO $pdo, ?int $cari, ?int $dov, array $stoklar): array
{
    $stoklar = array_values(array_unique(array_map('intval', $stoklar)));
    if (!$stoklar || $cari === null || $cari <= 0) return [];
    $st = $pdo->prepare('SELECT d.stok_ref, d.ambalaj_ref, d.fiyat FROM sebo_ihracat_fatura_detaylari d
        JOIN sebo_ihracat_faturalari f ON f.sebo_ref = d.belge_ref
        WHERE f.silindi = 0 AND f.iptal = 0 AND f.cari_ref = ? AND ' . (($dov ?? 0) > 0 ? 'f.dov_ref = ?' : '(f.dov_ref IS NULL OR f.dov_ref = 0)') . '
          AND d.fiyat IS NOT NULL AND d.fiyat > 0 AND d.stok_ref IN (' . implode(',', array_fill(0, count($stoklar), '?')) . ')
        ORDER BY f.tarih DESC, f.sebo_ref DESC, d.sebo_ref DESC');
    $st->execute([$cari, ...(($dov ?? 0) > 0 ? [(int)$dov] : []), ...$stoklar]);
    $o = [];
    foreach ($st as $r) {
        $o[(int)$r['stok_ref'] . '|' . (int)$r['ambalaj_ref']] ??= (float)$r['fiyat'];
        $o[(int)$r['stok_ref'] . '|*'] ??= (float)$r['fiyat'];
    }
    return $o;
}

/** SEBO döviz REF'i bilinen dövizler (ref => kod). Farklı dov_ref'leri veritabanı seçer, aynı REF'te en yeni kod kalır. @return array<int,string> */
function sfh_doviz_secenekleri(PDO $pdo): array
{
    $o = [];
    foreach (['sebo_ihracat_faturalari', 'sebo_cari_hareketleri', 'sebo_dovizli_fisler'] as $tb) {
        try {
            $st = $pdo->query("SELECT t.dov_ref, t.dov_kodu FROM $tb t
                JOIN (SELECT dov_ref, MAX(sebo_ref) AS son_ref FROM $tb WHERE dov_ref > 0 AND dov_kodu <> '' GROUP BY dov_ref) s
                  ON s.dov_ref = t.dov_ref AND s.son_ref = t.sebo_ref");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ref = (int)$r['dov_ref'];
                $kod = trim((string)$r['dov_kodu']);
                if ($ref > 0 && $kod !== '' && !isset($o[$ref])) $o[$ref] = $kod;
            }
        } catch (Throwable $e) { /* isteğe bağlı ayna tablosu kurulu değilse atla */ }
    }
    ksort($o);
    return $o;
}

/** Döviz kodu: SEBO faturalarında (yoksa bilinen dövizlerde) aynı döviz REF'iyle görülen kod. */
function sfh_doviz_kodu(PDO $pdo, ?int $dovRef): string
{
    if ($dovRef === null || $dovRef <= 0) return '';
    $st = $pdo->prepare("SELECT dov_kodu FROM sebo_ihracat_faturalari WHERE dov_ref = ? AND dov_kodu <> '' ORDER BY tarih DESC, sebo_ref DESC LIMIT 1");
    $st->execute([$dovRef]);
    $kod = (string)($st->fetchColumn() ?: '');
    if ($kod !== '') return $kod;
    return sfh_doviz_secenekleri($pdo)[$dovRef] ?? '';
}

/** Carinin SEBO döviz REF'i (kart ek bilgisinden ya da SEBO cari dekont aynasındaki CARIKART.DOVIZ_REF'ten). Bilinmiyorsa null (tahmin edilmez). */
function sfh_cari_doviz(PDO $pdo, ?int $cariRef): ?int
{
    if ($cariRef === null || $cariRef <= 0) return null;
    try {
        $st = $pdo->prepare("SELECT ek FROM sebo_kartlar WHERE tur = 'cari' AND sebo_anahtar = ? LIMIT 1");
        $st->execute([(string)$cariRef]);
        $ek = json_decode((string)$st->fetchColumn(), true);
        if (is_array($ek)) {
            $r = (int)($ek['dov_ref'] ?? $ek['doviz_ref'] ?? 0);
            if ($r > 0) return $r;
        }
    } catch (Throwable $e) { /* sebo_kartlar yoksa geç */ }
    try {
        $st = $pdo->prepare('SELECT cari_dov_ref FROM sebo_cari_dekont_detaylari WHERE cari_ref = ? AND cari_dov_ref > 0 ORDER BY sebo_ref DESC LIMIT 1');
        $st->execute([$cariRef]);
        $r = (int)$st->fetchColumn();
        if ($r > 0) return $r;
    } catch (Throwable $e) { /* ek ayna tablosu yoksa geç */ }
    return null;
}

/**
 * Başlangıç kuru: TL'de boş/0 ise 1; TL dışı dövizde kur dövizle aynı kaynaktan gelmediyse ya da 1 ise (SEBO'nun boş kur yerine yazdığı 1) boş (null) kalır.
 */
function sfh_doviz_kuru_duzelt(?float $kur, string $dovKodu, bool $ayniKaynak): ?float
{
    if ($dovKodu === 'TL') return $kur !== null && $kur > 0 ? $kur : 1.0;
    if ($dovKodu !== '') {
        if (!$ayniKaynak) return null;
        if ($kur === null || $kur <= 0 || abs($kur - 1.0) < 1e-9) return null;
        return $kur;
    }
    return $kur !== null && $kur > 0 ? $kur : null;
}

/**
 * Taslağın döviz kutusu kilitli mi? (Kilidi taslaktaki dov_ref değil, KAYNAK belirler.)
 * Kilitli: taslak gönderilmiş, düzeltme taslağı, döviz yüklemelerden birinden geldi, ya da iptal edilen faturanın başlığından geldi.
 * Açık: bunların hiçbirinde döviz yoksa (elle seçilen ya da cariden gelen) taslak SEBO'ya gidene dek değiştirilebilir.
 */
function sfh_taslak_doviz_kilitli(PDO $pdo, array $t): bool
{
    $b = $t['taslak'] ?? [];
    if ((string)($b['durum'] ?? '') !== 'taslak' || (int)($b['sebo_ref'] ?? 0) > 0) return true;
    $taslakDov = (int)($b['dov_ref'] ?? 0);
    if ($taslakDov <= 0) return false;
    $ykRefler = array_values(array_unique(array_filter(array_map('intval', array_column($t['yuklemeler'] ?? [], 'yukleme_ref')), static fn(int $r): bool => $r > 0)));
    if (!$ykRefler && (int)($b['yukleme_ref'] ?? 0) > 0) $ykRefler = [(int)$b['yukleme_ref']];
    if ($ykRefler) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_yukleme_fisleri WHERE sebo_ref IN (' . implode(',', array_fill(0, count($ykRefler), '?')) . ') AND COALESCE(dov_ref, 0) > 0');
        $st->execute($ykRefler);
        if ((int)$st->fetchColumn() > 0) return true;
    }
    if (function_exists('sfy_taslak_iptal_fatura')) {
        $iptalF = sfy_taslak_iptal_fatura($pdo, $t);
        if ($iptalF !== null && (int)($iptalF['dov_ref'] ?? 0) === $taslakDov) return true;
    }
    return false;
}

/** SEBO faturası kesilmiş mi? (yükleme aynasında ftr_ref ya da fatura aynası satırında yukleme_ref.) */
function sfh_yukleme_faturasi(PDO $pdo, array $yukleme): ?int
{
    $bag = (int)($yukleme['ftr_ref'] ?? 0);
    if ($bag > 0) {   // iptal edilen faturanın bağı yükleme aynasında bir süre daha durabilir; o yükleme serbesttir
        $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_ihracat_faturalari WHERE sebo_ref = ? AND iptal = 1');
        $st->execute([$bag]);
        if ((int)$st->fetchColumn() === 0) return $bag;
    }
    $st = $pdo->prepare('SELECT d.belge_ref FROM sebo_ihracat_fatura_detaylari d JOIN sebo_ihracat_faturalari f ON f.sebo_ref = d.belge_ref
        WHERE d.yukleme_ref = ? AND f.silindi = 0 AND f.iptal = 0 LIMIT 1');
    $st->execute([(int)$yukleme['sebo_ref']]);
    $r = $st->fetchColumn();
    return $r === false ? null : (int)$r;
}

/** @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>}|null */
function sfh_yukleme_oku(PDO $pdo, int $ref): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_yukleme_fisleri WHERE sebo_ref = ?');
    $st->execute([$ref]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return null;
    $st = $pdo->prepare('SELECT * FROM sebo_yukleme_detaylari WHERE belge_ref = ? ORDER BY satir_no, sebo_ref');
    $st->execute([$ref]);
    return ['baslik' => $b, 'detay' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

const SFH_YUKLEME_LIMIT = 300;
const SFH_TASLAK_LIMIT = 500;

/**
 * Yüklemelerin varsayılan başlangıç tarihi: sezon başı (1 Ekim). Sezonun ilk haftalarında en az 60 gün geriye bakar.
 * Yükleme seç penceresi, Yüklemeler sekmesi ve sekme sayacı aynı tarihi kullanır (üç yerde aynı liste).
 */
function sfh_yukleme_bas(?string $bugun = null): string
{
    $t = strtotime($bugun ?? date('Y-m-d'));
    $yil = (int)date('Y', $t) - ((int)date('n', $t) >= 10 ? 0 : 1);
    return min($yil . '-10-01', date('Y-m-d', strtotime('-60 days', $t)));
}

/**
 * Faturası kesilmemiş araç yüklemeleri için ortak koşul.
 * Süzgeç: bas, bit, belge (belge no içinde), ara (belge_no, cari, parti_no, plaka).
 * @return array{0:list<string>,1:list<mixed>}
 */
function sfh_yukleme_kosul(array $f): array
{
    $bas = array_key_exists('bas', $f) ? (string)$f['bas'] : sfh_yukleme_bas();
    $bit = (string)($f['bit'] ?? '');
    $ara = trim((string)($f['ara'] ?? ''));
    $belge = trim((string)($f['belge'] ?? ''));
    $desenle = static fn(string $s): string => '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $w = [
        'y.silindi = 0',
        'y.iptal = 0',
        'COALESCE(y.ftr_ref, 0) <= 0',
        'NOT EXISTS (SELECT 1 FROM sebo_ihracat_fatura_detaylari d JOIN sebo_ihracat_faturalari f ON f.sebo_ref = d.belge_ref WHERE d.yukleme_ref = y.sebo_ref AND f.silindi = 0 AND f.iptal = 0)',
    ];
    $p = [];
    if (isset($f['cari_ref'])) $w[] = 'COALESCE(y.cari_ref, 0) = ' . (int)$f['cari_ref'];
    if (isset($f['dov_ref'])) {
        $dr = (int)$f['dov_ref'];
        $w[] = $dr > 0 ? "(COALESCE(y.dov_ref, 0) = $dr OR COALESCE(y.dov_ref, 0) = 0)" : 'COALESCE(y.dov_ref, 0) = 0';
    }
    if (!empty($f['taslaksiz'])) {   // faturaya eklenebilecekler: hiçbir taslakta olmayan
        $w[] = 'NOT EXISTS (SELECT 1 FROM sebo_fatura_taslaklari t WHERE t.yukleme_ref = y.sebo_ref)';
        $w[] = 'NOT EXISTS (SELECT 1 FROM sebo_fatura_taslak_yuklemeleri x JOIN sebo_fatura_taslaklari t2 ON t2.id = x.taslak_id WHERE x.yukleme_ref = y.sebo_ref)';
    }
    if ($bas !== '') { $w[] = 'y.tarih >= ?'; $p[] = $bas; }
    if ($bit !== '') { $w[] = 'y.tarih <= ?'; $p[] = $bit; }
    if ($belge !== '') { $w[] = "CONCAT('', y.belge_no) LIKE ? ESCAPE '!'"; $p[] = $desenle($belge); }
    if ((string)($f['belge_tam'] ?? '') !== '') { $w[] = 'y.belge_no = ?'; $p[] = (int)$f['belge_tam']; }
    if ($ara !== '') {
        $desen = $desenle($ara);
        $or = [];
        if (ctype_digit($ara)) {
            $or[] = 'y.belge_no = ?';
            $p[] = (int)$ara;
        } else {
            $or[] = "CONCAT('', y.belge_no) LIKE ? ESCAPE '!'";
            $p[] = $desen;
        }
        $or[] = "y.parti_no LIKE ? ESCAPE '!'";
        $or[] = "y.plaka LIKE ? ESCAPE '!'";
        $or[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', y.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
        array_push($p, $desen, $desen, $desen, $desen);
        $w[] = '(' . implode(' OR ', $or) . ')';
    }
    return [$w, $p];
}

/** Faturası kesilmemiş yükleme sayısı (sekme sayacı). */
function sfh_yukleme_say(PDO $pdo, array $f = []): int
{
    [$w, $p] = sfh_yukleme_kosul($f);
    $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_yukleme_fisleri y WHERE ' . implode(' AND ', $w));
    $st->execute($p);
    return (int)$st->fetchColumn();
}

/**
 * Faturası kesilmemiş araç yüklemeleri (en yeni üstte, en çok SFH_YUKLEME_LIMIT). Süzgeç: sfh_yukleme_kosul().
 * @return list<array<string,mixed>>
 */
function sfh_yukleme_adaylari(PDO $pdo, array $f = []): array
{
    [$w, $p] = sfh_yukleme_kosul($f);
    $sql = 'SELECT y.sebo_ref, y.tarih, y.belge_no, y.parti_no, y.cari_ref, y.nakliyatci_ref, y.sofor, y.plaka, y.dorse, y.depo_ref, y.palet, y.adet,
            y.darali, y.dara, y.safi, y.aciklama, y.sube_ref, y.user_name, y.user_act, y.user_time, y.bek_ref, y.dov_ref, y.dov_kuru
        FROM sebo_yukleme_fisleri y
        WHERE ' . implode(' AND ', $w) . '
        ORDER BY y.tarih DESC, y.sebo_ref DESC LIMIT ' . SFH_YUKLEME_LIMIT;
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $liste = $st->fetchAll(PDO::FETCH_ASSOC);
    $harita = sfh_yukleme_taslaklari($pdo, array_column($liste, 'sebo_ref'));
    foreach ($liste as &$r) $r['taslak_id'] = $harita[(int)$r['sebo_ref']] ?? null;
    unset($r);
    return $liste;
}

// ---------------------------------------------------------------------------
// Taslağın araç yüklemeleri (v747): SEBO'da fatura satırının YUKLEME_REF'i gibi, bir faturada birden çok yükleme olabilir
// ---------------------------------------------------------------------------

/**
 * Yüklemelerin açık taslakları: yalnız faturaya bağlı olanlar döner (taslağın ilk yüklemesi ya da sonradan eklenen).
 * @param list<int|string> $yuklemeRefler @return array<int,int> yukleme_ref => taslak_id
 */
function sfh_yukleme_taslaklari(PDO $pdo, array $yuklemeRefler): array
{
    $refler = array_values(array_unique(array_filter(array_map('intval', $yuklemeRefler), static fn(int $r): bool => $r > 0)));
    if (!$refler) return [];
    $ph = implode(',', array_fill(0, count($refler), '?'));
    $sorgular = ["SELECT yukleme_ref, id FROM sebo_fatura_taslaklari WHERE yukleme_ref IN ($ph)"];
    if (sebo_taslak_yukleme_hazir($pdo)) $sorgular[] = "SELECT x.yukleme_ref, x.taslak_id AS id FROM sebo_fatura_taslak_yuklemeleri x JOIN sebo_fatura_taslaklari t ON t.id = x.taslak_id WHERE x.yukleme_ref IN ($ph)";
    $o = [];
    foreach ($sorgular as $sql) {
        $st = $pdo->prepare($sql);
        $st->execute($refler);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['yukleme_ref']] ??= (int)$r['id'];
    }
    return $o;
}

/**
 * Taslağın yüklemeleri, fatura sırasıyla. Tablo ya da kayıt yoksa başlıktaki tek yükleme döner (satır aralığı null = tüm satırlar).
 * @param array<string,mixed> $taslak sebo_fatura_taslaklari satırı
 * @return non-empty-list<array{yukleme_ref:int,yukleme_hash:string,ilk:?int,son:?int}>
 */
function sfh_taslak_yuklemeleri(PDO $pdo, array $taslak): array
{
    $o = [];
    if (sebo_taslak_yukleme_hazir($pdo)) {
        $st = $pdo->prepare('SELECT yukleme_ref, yukleme_hash, ilk_satir, son_satir FROM sebo_fatura_taslak_yuklemeleri WHERE taslak_id = ? ORDER BY sira, yukleme_ref');
        $st->execute([(int)$taslak['id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[] = ['yukleme_ref' => (int)$r['yukleme_ref'], 'yukleme_hash' => (string)$r['yukleme_hash'], 'ilk' => (int)$r['ilk_satir'], 'son' => (int)$r['son_satir']];
    }
    if (count($o) > 1) return $o;
    return [['yukleme_ref' => (int)$taslak['yukleme_ref'], 'yukleme_hash' => (string)$taslak['yukleme_hash'], 'ilk' => null, 'son' => null]];
}

/** Satırlara `yukleme_ref` yazar (satir_no aralığından; aralık dışı kalan satır ilk yüklemeye sayılır). */
function sfh_satirlara_yukleme(array $satirlar, array $yuklemeler): array
{
    foreach ($satirlar as &$s) {
        $s['yukleme_ref'] = $yuklemeler[0]['yukleme_ref'];
        foreach ($yuklemeler as $y) if ($y['ilk'] !== null && (int)$s['satir_no'] >= $y['ilk'] && (int)$s['satir_no'] <= $y['son']) { $s['yukleme_ref'] = $y['yukleme_ref']; break; }
    }
    unset($s);
    return $satirlar;
}

/**
 * Taslağın yüklemelerini yazar (işlem içinde; tablo yoksa ve tek yükleme varsa hiçbir şey yapmaz).
 * @param array<int,string> $hashler yukleme_ref => ozet_hash (fatura sırasıyla)
 * @param list<array<string,mixed>> $satirlar yukleme_ref + satir_no taşıyan taslak satırları
 */
function sfh_taslak_yuklemeleri_yaz(PDO $pdo, int $id, array $hashler, array $satirlar): void
{
    if (!sebo_taslak_yukleme_hazir($pdo)) {
        if (count($hashler) > 1) throw new InvalidArgumentException(SFH_COK_YUKLEME_KAPALI);
        return;
    }
    $pdo->prepare('DELETE FROM sebo_fatura_taslak_yuklemeleri WHERE taslak_id = ?')->execute([$id]);
    $ph = implode(',', array_fill(0, count($hashler), '?'));   // taslağı kalmamış eski kayıt yeni faturayı engellemesin
    $pdo->prepare("DELETE FROM sebo_fatura_taslak_yuklemeleri WHERE yukleme_ref IN ($ph) AND NOT EXISTS (SELECT 1 FROM sebo_fatura_taslaklari t WHERE t.id = sebo_fatura_taslak_yuklemeleri.taslak_id)")->execute(array_keys($hashler));
    $st = $pdo->prepare('INSERT INTO sebo_fatura_taslak_yuklemeleri (yukleme_ref, taslak_id, sira, yukleme_hash, ilk_satir, son_satir, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $sira = 0;
    foreach ($hashler as $ref => $hash) {
        $no = array_map(static fn(array $s): int => (int)$s['satir_no'], array_filter($satirlar, static fn(array $s): bool => (int)($s['yukleme_ref'] ?? 0) === $ref));
        $st->execute([$ref, $id, ++$sira, $hash, $no ? min($no) : 0, $no ? max($no) : 0, date('Y-m-d H:i:s')]);
    }
}

/** Yüklemenin açık taslağı (yoksa null). SEBO gibi: yarım kalan fatura yeniden açılır, ikincisi yapılmaz. */
function sfh_yukleme_taslak_id(PDO $pdo, int $yuklemeRef): ?int
{
    return sfh_yukleme_taslaklari($pdo, [$yuklemeRef])[$yuklemeRef] ?? null;
}

/**
 * Taslaklar + bağlı yükleme özeti. Süzgeç: ara (araç yüklemesi belge_no, plaka, cari), durum (taslak|duzeltme|degisti|kesildi|yok).
 * Çok yüklemeli taslakta `yuklemeler` dolu gelir; durum, yüklemelerin herhangi birine göre verilir.
 * @return list<array<string,mixed>>
 */
function sfh_taslak_liste(PDO $pdo, array $f = []): array
{
    $w = [];
    $p = [];
    $ara = trim((string)($f['ara'] ?? ''));
    // Taslağın herhangi bir yüklemesi: ilk yükleme (y) ya da sonradan eklenen (yx + x.yukleme_hash).
    $cokVar = sebo_taslak_yukleme_hazir($pdo);
    $birinde = static fn(callable $k): string => '(' . $k('y', 't') . ($cokVar ? ' OR EXISTS (SELECT 1 FROM sebo_fatura_taslak_yuklemeleri x LEFT JOIN sebo_yukleme_fisleri yx ON yx.sebo_ref = x.yukleme_ref WHERE x.taslak_id = t.id AND ' . $k('yx', 'x') . ')' : '') . ')';
    if ($ara !== '') {
        $desen = '%' . strtr($ara, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $tam = ctype_digit($ara);
        $or = [$birinde(static fn(string $y): string => ($tam ? "($y.belge_no = ?" : "(CONCAT('', $y.belge_no) LIKE ? ESCAPE '!'") . " OR $y.plaka LIKE ? ESCAPE '!')")];
        array_push($p, $tam ? (int)$ara : $desen, $desen);
        if ($cokVar) array_push($p, $tam ? (int)$ara : $desen, $desen);
        $or[] = "EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', t.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))";
        array_push($p, $desen, $desen);
        $w[] = '(' . implode(' OR ', $or) . ')';
    }
    if ((string)($f['belge'] ?? '') !== '') {
        $w[] = $birinde(static fn(string $y): string => "$y.belge_no = ?");
        array_push($p, ...array_fill(0, $cokVar ? 2 : 1, (int)$f['belge']));
    }
    $durum = (string)($f['durum'] ?? '');
    $ykYok = $birinde(static fn(string $y): string => "($y.belge_no IS NULL OR COALESCE($y.silindi, 0) = 1 OR COALESCE($y.iptal, 0) = 1)");
    $ykKesildi = $birinde(static fn(string $y): string => "COALESCE($y.ftr_ref, 0) > 0");
    $ykDegisti = $birinde(static fn(string $y, string $h): string => "COALESCE($y.ozet_hash, '') <> COALESCE($h.yukleme_hash, '')");
    if ($durum === 'yok') {
        $w[] = $ykYok;
    } elseif ($durum === 'duzeltme') {
        $w[] = "NOT $ykYok AND COALESCE(t.sebo_ref, 0) > 0";
    } elseif ($durum === 'kesildi') {
        $w[] = "NOT $ykYok AND COALESCE(t.sebo_ref, 0) <= 0 AND $ykKesildi";
    } elseif ($durum === 'degisti') {
        $w[] = "NOT $ykYok AND COALESCE(t.sebo_ref, 0) <= 0 AND NOT $ykKesildi AND $ykDegisti";
    } elseif ($durum === 'taslak') {
        $w[] = "NOT $ykYok AND COALESCE(t.sebo_ref, 0) <= 0 AND NOT $ykKesildi AND NOT $ykDegisti";
    }
    $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $st = $pdo->prepare("SELECT t.*, y.belge_no AS yk_belge_no, y.plaka AS yk_plaka, y.ozet_hash AS yk_hash, y.silindi AS yk_silindi, y.iptal AS yk_iptal, y.ftr_ref AS yk_ftr_ref,
        (SELECT COUNT(*) FROM sebo_fatura_taslak_maliyetleri m WHERE m.taslak_id = t.id AND m.fiyat_kaynak = 'yok') AS eksik_maliyet,
        (SELECT COUNT(*) FROM sebo_fatura_taslak_maliyetleri m WHERE m.taslak_id = t.id) AS maliyet_say,
        (SELECT COUNT(*) FROM sebo_fatura_taslak_satirlari s WHERE s.taslak_id = t.id AND s.fiyat IS NULL AND s.tutar IS NULL) AS fiyatsiz_satir
        FROM sebo_fatura_taslaklari t LEFT JOIN sebo_yukleme_fisleri y ON y.sebo_ref = t.yukleme_ref$where
        ORDER BY t.tarih DESC, t.id DESC LIMIT " . SFH_TASLAK_LIMIT);
    $st->execute($p);
    $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
    $ek2 = [];
    if ($satirlar && sebo_taslak_ek2_hazir($pdo)) {
        foreach ($pdo->query('SELECT taslak_id, kdv_orani, masraf_tutar FROM sebo_fatura_taslak_ek2') as $r) $ek2[(int)$r['taslak_id']] = $r;
    }
    foreach ($satirlar as &$r) {
        $e = $ek2[(int)$r['id']] ?? null;
        $r['kdv_orani'] = $e === null || $e['kdv_orani'] === null ? null : (float)$e['kdv_orani'];
        $r['masraf_tutar'] = $e === null || $e['masraf_tutar'] === null ? null : (float)$e['masraf_tutar'];
    }
    unset($r);
    if ($satirlar && $cokVar) {
        $yuk = [];
        foreach ($pdo->query('SELECT x.taslak_id, x.yukleme_ref, x.yukleme_hash, yx.belge_no, yx.plaka, yx.ozet_hash, yx.silindi, yx.iptal, yx.ftr_ref
            FROM sebo_fatura_taslak_yuklemeleri x LEFT JOIN sebo_yukleme_fisleri yx ON yx.sebo_ref = x.yukleme_ref ORDER BY x.taslak_id, x.sira, x.yukleme_ref') as $y) $yuk[(int)$y['taslak_id']][] = $y;
        foreach ($satirlar as &$r) $r['yuklemeler'] = count($yuk[(int)$r['id']] ?? []) > 1 ? $yuk[(int)$r['id']] : [];
        unset($r);
    }
    return $satirlar;
}

/** Yüklemenin (ürün|ambalaj) => palet tanımları; SEBO satırın C maliyetini yalnız bunlardan sayar. Yüklemenin satırı yoksa null. @return ?array<string,list<int>> */
function sfh_yukleme_paletleri(PDO $pdo, int $yuklemeRef): ?array
{
    $st = $pdo->prepare('SELECT stok_ref, ambalaj_ref, palet_ref FROM sebo_yukleme_detaylari WHERE belge_ref = ? AND palet_ref > 0 GROUP BY stok_ref, ambalaj_ref, palet_ref ORDER BY palet_ref');
    $st->execute([$yuklemeRef]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['stok_ref'] . '|' . max(0, (int)($r['ambalaj_ref'] ?? 0))][] = (int)$r['palet_ref'];
    return $o ?: null;
}

/** @return array{taslak:array<string,mixed>,satirlar:list<array<string,mixed>>,maliyet:list<array<string,mixed>>,yuklemeler:non-empty-list<array{yukleme_ref:int,yukleme_hash:string,ilk:?int,son:?int}>}|null */
function sfh_taslak_getir(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_fatura_taslaklari WHERE id = ?');
    $st->execute([$id]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t) return null;
    $t = $t + sfh_ek_oku($pdo, $id) + sfh_ek2_oku($pdo, $id);
    $st = $pdo->prepare('SELECT * FROM sebo_fatura_taslak_satirlari WHERE taslak_id = ? ORDER BY satir_no, id');
    $st->execute([$id]);
    $s = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT * FROM sebo_fatura_taslak_maliyetleri WHERE taslak_id = ? ORDER BY grubu, sira, id');
    $st->execute([$id]);
    $m = $st->fetchAll(PDO::FETCH_ASSOC);
    $yuk = sfh_taslak_yuklemeleri($pdo, $t);
    $s = sfh_satirlara_yukleme($s, $yuk);
    $paletler = [];
    foreach ($yuk as $y) $paletler[$y['yukleme_ref']] = sfh_yukleme_paletleri($pdo, $y['yukleme_ref']);
    foreach ($s as &$r) {
        $r['fiyat'] = $r['fiyat'] === null ? null : (float)$r['fiyat'];
        $r['palet_tanimlari'] = $paletler[$r['yukleme_ref']][(int)$r['stok_ref'] . '|' . (int)$r['ambalaj_ref']] ?? null;
    }
    unset($r);
    return ['taslak' => $t, 'satirlar' => $s, 'maliyet' => $m, 'yuklemeler' => $yuk];
}

// ---------------------------------------------------------------------------
// Yazma (yalnız yerel taslak tabloları; SEBO'ya ve aynaya YAZMAZ)
// ---------------------------------------------------------------------------

/**
 * Yükleme + tanımlardan satır ve maliyet satırlarını (önerilen fiyatlarla) üretir. $eskiSatir / $eskiMaliyet verilirse
 * aynı anahtardaki fire, satış fiyatı/tutarı ve maliyet fiyatı/tutarı KORUNUR (yeniden hesapla).
 * $yk: sfh_yukleme_oku() çıktısı ya da çok yüklemeli faturada bunların listesi. Satırlar yükleme yükleme sıralanır, maliyet faturanın tamamına bir kez kurulur.
 * @return array{satirlar:list<array<string,mixed>>,maliyet:list<array<string,mixed>>}
 */
function sfh_kur(PDO $pdo, array $yk, ?array $eskiSatir = null, ?array $eskiMaliyet = null, bool $maliyetFiyatSifirla = false, ?int $dovRef = null): array
{
    if (!sebo_maliyet_durum($pdo)['var']) throw new InvalidArgumentException('Maliyet tanımları (reçeteler, ortak maliyetler, fiyatlar) henüz SEBO\'dan gelmedi: köprü programı 1.7.0 ve üstü gerekir.');
    $yukler = isset($yk['baslik']) ? [$yk] : array_values($yk);
    $b = $yukler[0]['baslik'];
    $satirlar = $detay = [];
    foreach ($yukler as $y) {
        $ys = sfh_satirlar_hesapla($y['detay']);
        if (!$ys) throw new InvalidArgumentException(count($yukler) > 1 ? 'Araç yüklemesi ' . (int)$y['baslik']['belge_no'] . ' ürünlü satır taşımıyor; faturaya eklenemez.' : 'Bu araç yüklemesinin ürünlü satırı yok; fatura taslağı hazırlanamaz.');
        foreach ($ys as $s) $satirlar[] = ['satir_no' => count($satirlar) + 1, 'yukleme_ref' => (int)$y['baslik']['sebo_ref']] + $s;
        array_push($detay, ...$y['detay']);
    }
    if (count($satirlar) > SFH_SINIR['satir_azami']) throw new InvalidArgumentException(count($yukler) > 1 ? 'Yüklemelerde çok fazla satır var.' : 'Yüklemede çok fazla satır var.');
    $maliyet = sfh_maliyet_hesapla($satirlar, $detay, sfh_receteler($pdo), sfh_ortak_tanimlar($pdo));
    if (count($maliyet) > SFH_SINIR['maliyet_azami']) throw new InvalidArgumentException('Maliyet satırı sınırı aşıldı.');
    $toplamSafi = array_sum(array_column($satirlar, 'safi'));
    $sebo = sfh_sebo_fiyatlari($pdo, array_column($maliyet, 'stok_ref'));
    $cari = $b['cari_ref'] === null ? null : (int)$b['cari_ref'];
    $dov = $dovRef !== null && $dovRef > 0 ? $dovRef : ($b['dov_ref'] !== null && (int)$b['dov_ref'] > 0 ? (int)$b['dov_ref'] : sfh_cari_doviz($pdo, $cari));
    $satis = sfh_son_satis_fiyatlari($pdo, $cari, $dov, array_column($satirlar, 'stok_ref'));
    $eskiS = [];
    foreach ($eskiSatir ?? [] as $r) $eskiS[(int)($r['yukleme_ref'] ?? $b['sebo_ref']) . '|' . (int)$r['stok_ref'] . '|' . (int)$r['ambalaj_ref']] = $r;
    foreach ($satirlar as &$s) {
        $k = $s['stok_ref'] . '|' . $s['ambalaj_ref'];
        $e = $eskiS[$s['yukleme_ref'] . '|' . $k] ?? null;
        if ($e !== null) {
            $s['fire'] = min((float)$e['fire'], $s['safi']);
            $s['net'] = round($s['safi'] - $s['fire'], 4);
            $s['fiyat'] = $e['fiyat'] === null ? null : (float)$e['fiyat'];
            $s['fiyat_kaynak'] = (string)$e['fiyat_kaynak'];
        } else {
            $f = $satis[$k] ?? $satis[$s['stok_ref'] . '|*'] ?? null;
            $s['fiyat'] = $f === null ? null : round($f, 4);
            $s['fiyat_kaynak'] = $f === null ? 'yok' : 'son';
        }
        $s['tutar'] = $s['fiyat'] === null ? null : sfh_tutar((float)$s['net'], (float)$s['fiyat']);
    }
    unset($s);
    $eskiM = [];
    $mKey = static fn(array $m): string => $m['grubu'] . '|' . (int)$m['tanim_ref'] . '|' . (int)$m['stok_ref'] . '|' . (int)$m['urun_ref'] . '|' . (int)($m['ortak_ref'] ?? 0);
    foreach ($eskiMaliyet ?? [] as $m) $eskiM[$mKey($m)] = $m;
    foreach ($maliyet as &$m) {
        $o = sfh_maliyet_fiyat_oner($m, $sebo, $toplamSafi);
        $e = $maliyetFiyatSifirla ? null : ($eskiM[$mKey($m)] ?? null);
        $m['hesaplanan_fiyat'] = $o['hesaplanan'];
        if ($e !== null && (string)$e['fiyat_kaynak'] !== 'yok') {   // boş kalem: hesaplanan fiyat bu arada çıktıysa yazılır
            $m['fiyat'] = (float)$e['fiyat'];
            $m['fiyat_kaynak'] = (string)$e['fiyat_kaynak'];
        } else {
            $m['fiyat'] = $o['fiyat'];
            $m['fiyat_kaynak'] = $o['kaynak'];
        }
        $m['tutar'] = sfh_tutar((float)$m['miktar'], (float)$m['fiyat']);
    }
    unset($m);
    return ['satirlar' => $satirlar, 'maliyet' => $maliyet];
}

/** Satır + maliyet tablolarını yeniden yazar ve başlık toplamlarını günceller (işlem içinde çağrılır). */
function sfh_yaz_icerik(PDO $pdo, int $id, array $satirlar, array $maliyet): void
{
    $pdo->prepare('DELETE FROM sebo_fatura_taslak_satirlari WHERE taslak_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM sebo_fatura_taslak_maliyetleri WHERE taslak_id = ?')->execute([$id]);
    $is = $pdo->prepare('INSERT INTO sebo_fatura_taslak_satirlari (taslak_id, satir_no, stok_ref, ambalaj_ref, palet, adet, darali, dara, safi, fire, net, fiyat, tutar, fiyat_kaynak)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($satirlar as $s) {
        $is->execute([$id, $s['satir_no'], $s['stok_ref'], $s['ambalaj_ref'], $s['palet'], $s['adet'], $s['darali'], $s['dara'], $s['safi'], $s['fire'], $s['net'],
            $s['fiyat'], $s['tutar'], $s['fiyat_kaynak']]);
    }
    $im = $pdo->prepare('INSERT INTO sebo_fatura_taslak_maliyetleri (taslak_id, grubu, sira, tanim_ref, stok_ref, urun_ref, ortak_ref, miktar_yeri, miktar, fiyat, tutar, hesaplanan_fiyat, fiyat_kaynak)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($maliyet as $m) {
        $im->execute([$id, $m['grubu'], $m['sira'], $m['tanim_ref'], $m['stok_ref'], $m['urun_ref'], $m['ortak_ref'], $m['miktar_yeri'], $m['miktar'], $m['fiyat'], $m['tutar'],
            $m['hesaplanan_fiyat'], $m['fiyat_kaynak']]);
    }
    sfh_toplamlari_yaz($pdo, $id, $satirlar, $maliyet);
}

/** Elle düzeltmeleri satır kimliklerini KORUYARAK yazar (kaydet) ve başlık toplamlarını günceller (işlem içinde çağrılır). */
function sfh_guncelle_icerik(PDO $pdo, int $id, array $satirlar, array $maliyet): void
{
    $us = $pdo->prepare('UPDATE sebo_fatura_taslak_satirlari SET fire = ?, net = ?, fiyat = ?, tutar = ?, fiyat_kaynak = ? WHERE id = ? AND taslak_id = ?');
    foreach ($satirlar as $s) $us->execute([$s['fire'], $s['net'], $s['fiyat'], $s['tutar'], $s['fiyat_kaynak'], $s['id'], $id]);
    $um = $pdo->prepare('UPDATE sebo_fatura_taslak_maliyetleri SET miktar = ?, fiyat = ?, tutar = ?, fiyat_kaynak = ? WHERE id = ? AND taslak_id = ?');
    foreach ($maliyet as $m) $um->execute([$m['miktar'], $m['fiyat'], $m['tutar'], $m['fiyat_kaynak'], $m['id'], $id]);
    sfh_toplamlari_yaz($pdo, $id, $satirlar, $maliyet);
}

/** Başlık toplamları (palet, adet, safi, fire, net, satış tutarı, maliyet tutarı). Palet: her satır kendi yüklemesinin paletini taşır → yükleme başına bir kez sayılır. */
function sfh_toplamlari_yaz(PDO $pdo, int $id, array $satirlar, array $maliyet): void
{
    $sum = static fn(array $l, string $k): float => array_sum(array_map(static fn(array $r): float => (float)($r[$k] ?? 0), $l));
    $palet = [];
    foreach ($satirlar as $s) $palet[(int)($s['yukleme_ref'] ?? 0)] ??= (float)$s['palet'];
    $pdo->prepare('UPDATE sebo_fatura_taslaklari SET palet = ?, adet = ?, safi = ?, fire = ?, net = ?, tutar = ?, maliyet_tutar = ? WHERE id = ?')->execute([
        array_sum($palet), round($sum($satirlar, 'adet'), 3), round($sum($satirlar, 'safi'), 4), round($sum($satirlar, 'fire'), 4),
        round($sum($satirlar, 'net'), 4), round($sum($satirlar, 'tutar'), 2), round($sum($maliyet, 'tutar'), 2), $id]);
}

/**
 * Yükleme faturaya girebilir mi? Aynada olmalı, silinmemiş / iptal edilmemiş, faturası kesilmemiş ve başka taslakta olmamalı.
 * @return array{baslik:array<string,mixed>,detay:list<array<string,mixed>>} sfh_yukleme_oku() çıktısı
 */
function sfh_yukleme_al(PDO $pdo, int $yuklemeRef, ?int $taslakId = null, bool $adli = false): array
{
    $yk = sfh_yukleme_oku($pdo, $yuklemeRef);
    if ($yk === null) throw new InvalidArgumentException('Araç yüklemesi aynada yok.');
    $b = $yk['baslik'];
    $ad = $adli ? 'Araç yüklemesi ' . (int)$b['belge_no'] : 'Bu araç yüklemesi';
    if ((int)$b['silindi'] === 1 || (int)$b['iptal'] === 1) throw new InvalidArgumentException($ad . ' SEBO\'da silinmiş ya da iptal edilmiş.');
    $ftr = sfh_yukleme_faturasi($pdo, $b);
    if ($ftr !== null) throw new InvalidArgumentException(($adli ? $ad . ' için fatura' : 'Bu araç yüklemesinin faturası') . ' SEBO\'da zaten kesilmiş (fatura ref ' . $ftr . ').');
    $var = sfh_yukleme_taslak_id($pdo, $yuklemeRef);
    if ($var !== null && $var !== $taslakId) throw new InvalidArgumentException($adli ? $ad . ' başka bir fatura taslağında (#' . $var . ').' : 'Bu araç yüklemesi için zaten bir taslak var.');
    return $yk;
}

/** Bir faturada tek müşteri ve tek döviz olur (SEBO fatura başlığındaki CARI_REF / DOV_REF). @param list<array{baslik:array<string,mixed>}> $yukler */
function sfh_yuklemeler_uyumlu(array $yukler, ?int $taslakDovRef = null): void
{
    $c = array_unique(array_map(static fn(array $y): int => (int)($y['baslik']['cari_ref'] ?? 0), $yukler));
    if (count($c) > 1) throw new InvalidArgumentException('Seçilen yüklemelerin müşterisi farklı; bir faturada tek müşteri olur.');
    $d = array_map(static fn(array $y): int => (int)($y['baslik']['dov_ref'] ?? 0), $yukler);
    if ($taslakDovRef !== null && $taslakDovRef > 0) $d[] = $taslakDovRef;
    $d = array_unique(array_filter($d, static fn(int $x): bool => $x > 0));
    if (count($d) > 1) throw new InvalidArgumentException('Seçilen yüklemelerin döviz türü farklı; bir faturada tek döviz olur.');
}

/** Aynı yükleme iki taslağa girerse veritabanı reddeder (anahtar çakışması). */
function sfh_yukleme_cakisti(Throwable $e): bool
{
    return $e instanceof PDOException && ((string)$e->getCode() === '23000' || str_contains(strtolower($e->getMessage()), 'unique') || str_contains(strtolower($e->getMessage()), 'duplicate'));
}

/** Yüklemeden (ya da aynı müşterinin birkaç yüklemesinden) yeni taslak. @param int|list<int> $yuklemeRef @return int taslak id */
function sfh_taslak_olustur(PDO $pdo, int|array $yuklemeRef, int $uid): int
{
    $refler = array_values(array_unique(array_map('intval', (array)$yuklemeRef)));
    if (!$refler) throw new InvalidArgumentException('Araç yüklemesi seçilmedi.');
    $cok = count($refler) > 1;
    if ($cok && !sebo_taslak_yukleme_hazir($pdo)) throw new InvalidArgumentException(SFH_COK_YUKLEME_KAPALI);
    $yukler = array_map(static fn(int $r): array => sfh_yukleme_al($pdo, $r, null, $cok), $refler);
    sfh_yuklemeler_uyumlu($yukler);
    $b = $yukler[0]['baslik'];
    $dov = null;
    $kurHam = null;
    $dovYuklemeden = false;
    foreach ($yukler as $y) {
        if ((int)($y['baslik']['dov_ref'] ?? 0) > 0) {
            $dov = (int)$y['baslik']['dov_ref'];
            $kurHam = $y['baslik']['dov_kuru'] === null ? null : (float)$y['baslik']['dov_kuru'];
            $dovYuklemeden = true;
            break;
        }
    }
    if ($dov === null) {
        $dov = sfh_cari_doviz($pdo, $b['cari_ref'] === null ? null : (int)$b['cari_ref']);
        if ($dov === null) $kurHam = $b['dov_kuru'] === null ? null : (float)$b['dov_kuru'];
    }
    $dovKodu = sfh_doviz_kodu($pdo, $dov);
    $kur = sfh_doviz_kuru_duzelt($kurHam, $dovKodu, $dovYuklemeden);
    $icerik = sfh_kur($pdo, $yukler, null, null, false, $dov);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO sebo_fatura_taslaklari (yukleme_ref, yukleme_hash, tarih, cari_ref, dov_ref, dov_kodu, dov_kuru, aciklama, durum, created_at, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$refler[0], (string)$b['ozet_hash'], date('Y-m-d'), $b['cari_ref'], $dov, $dovKodu,
            $kur, '', 'taslak', date('Y-m-d H:i:s'), $uid ?: null]);
        $id = (int)$pdo->lastInsertId();
        sfh_yaz_icerik($pdo, $id, $icerik['satirlar'], $icerik['maliyet']);
        sfh_taslak_yuklemeleri_yaz($pdo, $id, sfh_yukleme_hashleri($yukler), $icerik['satirlar']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (sfh_yukleme_cakisti($e)) throw new InvalidArgumentException($cok ? 'Seçilen yüklemelerden biri için zaten bir taslak var.' : 'Bu araç yüklemesi için zaten bir taslak var.');
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('create', SFH_AUDIT, $id, null, ['yukleme_ref' => $cok ? implode(',', $refler) : $refler[0], 'satir' => count($icerik['satirlar']), 'maliyet_satir' => count($icerik['maliyet'])]);
    return $id;
}

/** @param list<array{baslik:array<string,mixed>}> $yukler @return array<int,string> yukleme_ref => ozet_hash */
function sfh_yukleme_hashleri(array $yukler): array
{
    $o = [];
    foreach ($yukler as $y) $o[(int)$y['baslik']['sebo_ref']] = (string)$y['baslik']['ozet_hash'];
    return $o;
}

/** Taslağa yükleme ekler. @param list<int> $refler @return int eklenen sayısı */
function sfh_taslak_yukleme_ekle(PDO $pdo, int $id, array $refler, int $uid): int
{
    $refler = array_values(array_unique(array_filter(array_map('intval', $refler), static fn(int $r): bool => $r > 0)));
    if (!$refler) throw new InvalidArgumentException('Araç yüklemesi seçilmedi.');
    return sfh_taslak_yukleme_degistir($pdo, $id, static fn(array $eski): array => array_values(array_unique([...$eski, ...$refler])), $uid, 'yukleme_ekle');
}

/** Taslaktan yükleme çıkarır (son yükleme çıkarılmaz; taslak silinir). */
function sfh_taslak_yukleme_cikar(PDO $pdo, int $id, int $ref, int $uid): void
{
    sfh_taslak_yukleme_degistir($pdo, $id, static function (array $eski) use ($ref): array {
        if (!in_array($ref, $eski, true)) throw new InvalidArgumentException('Bu araç yüklemesi faturada yok; sayfayı yenileyin.');
        if (count($eski) < 2) throw new InvalidArgumentException('Faturada tek yükleme kaldı; onu çıkarmak yerine taslağı silin.');
        return array_values(array_diff($eski, [$ref]));
    }, $uid, 'yukleme_cikar');
}

/**
 * Taslağın yükleme listesini değiştirir ve içeriği yeniden kurar: kalan yüklemelerin fire ve satış fiyatı, maliyet fiyatları ve ortak maliyetin
 * elle yazılan miktarı korunur; ürün, ambalaj ve palet miktarları yeni toplamdan gelir. @return int değişen yükleme sayısı
 */
function sfh_taslak_yukleme_degistir(PDO $pdo, int $id, callable $yeniListe, int $uid, string $islem): int
{
    if (!sebo_taslak_yukleme_hazir($pdo)) throw new InvalidArgumentException(SFH_COK_YUKLEME_KAPALI);
    try {
        [$eski, $yeni] = db_tx($pdo, static function (PDO $pdo) use ($id, $yeniListe, $uid): array {
            $kilit = $pdo->prepare('SELECT id FROM sebo_fatura_taslaklari WHERE id = ?' . db_for_update($pdo));
            $kilit->execute([$id]);
            $t = $kilit->fetchColumn() === false ? null : sfh_taslak_getir($pdo, $id);
            if ($t === null) throw new InvalidArgumentException('Taslak bulunamadı.');
            if ($t['taslak']['durum'] !== 'taslak') throw new InvalidArgumentException('Bu taslak düzenlenemez.');
            if ((int)($t['taslak']['sebo_ref'] ?? 0) > 0) throw new InvalidArgumentException('Bu taslak SEBO\'daki faturadan açıldı; yüklemeleri buradan değiştirilmez.');
            $eski = array_column($t['yuklemeler'], 'yukleme_ref');
            $yeni = $yeniListe($eski);
            if ($yeni === $eski) return [$eski, $yeni];
            $yukler = array_map(static fn(int $r): array => sfh_yukleme_al($pdo, $r, $id, true), $yeni);
            $taslakDov = (int)($t['taslak']['dov_ref'] ?? 0);
            sfh_yuklemeler_uyumlu($yukler, $taslakDov > 0 ? $taslakDov : null);
            $dovGuncelle = false;
            $yeniDov = $taslakDov > 0 ? $taslakDov : null;
            $yeniDovKodu = (string)($t['taslak']['dov_kodu'] ?? '');
            $yeniKur = $t['taslak']['dov_kuru'] === null ? null : (float)$t['taslak']['dov_kuru'];
            if ($taslakDov <= 0) {
                foreach ($yukler as $y) {
                    if ((int)($y['baslik']['dov_ref'] ?? 0) > 0) {
                        $yeniDov = (int)$y['baslik']['dov_ref'];
                        $yeniDovKodu = sfh_doviz_kodu($pdo, $yeniDov);
                        $yKur = $y['baslik']['dov_kuru'] === null ? null : (float)$y['baslik']['dov_kuru'];
                        $yeniKur = sfh_doviz_kuru_duzelt($yKur, $yeniDovKodu, true);
                        $dovGuncelle = true;
                        break;
                    }
                }
            }
            $eskiM = $t['maliyet'];
            $icerik = sfh_kur($pdo, $yukler, $t['satirlar'], $eskiM, false, $yeniDov);
            $elleD = [];   // ortak maliyette toplam kg'ye bağlı olmayan miktar (1 yerine yazılan) yüklemeden gelmez, durur
            foreach ($eskiM as $m) if ($m['grubu'] === 'D' && (int)($m['miktar_yeri'] ?? 0) !== 3) $elleD[(int)$m['stok_ref'] . '|' . (int)($m['ortak_ref'] ?? 0)] = (float)$m['miktar'];
            foreach ($icerik['maliyet'] as &$m) {
                $k = (int)$m['stok_ref'] . '|' . (int)($m['ortak_ref'] ?? 0);
                if ($m['grubu'] !== 'D' || (int)($m['miktar_yeri'] ?? 0) === 3 || !isset($elleD[$k])) continue;
                $m['miktar'] = $elleD[$k];
                $m['tutar'] = sfh_tutar((float)$m['miktar'], (float)$m['fiyat']);
            }
            unset($m);
            $b = $yukler[0]['baslik'];
            if ($dovGuncelle) {
                $pdo->prepare('UPDATE sebo_fatura_taslaklari SET yukleme_ref = ?, yukleme_hash = ?, cari_ref = ?, dov_ref = ?, dov_kodu = ?, dov_kuru = ?, updated_at = ?, updated_by = ? WHERE id = ?')
                    ->execute([$yeni[0], (string)$b['ozet_hash'], $b['cari_ref'], $yeniDov, $yeniDovKodu, $yeniKur, date('Y-m-d H:i:s'), $uid ?: null, $id]);
            } else {
                $pdo->prepare('UPDATE sebo_fatura_taslaklari SET yukleme_ref = ?, yukleme_hash = ?, cari_ref = ?, updated_at = ?, updated_by = ? WHERE id = ?')
                    ->execute([$yeni[0], (string)$b['ozet_hash'], $b['cari_ref'], date('Y-m-d H:i:s'), $uid ?: null, $id]);
            }
            sfh_yaz_icerik($pdo, $id, $icerik['satirlar'], $icerik['maliyet']);
            sfh_taslak_yuklemeleri_yaz($pdo, $id, sfh_yukleme_hashleri($yukler), $icerik['satirlar']);
            return [$eski, $yeni];
        });
    } catch (PDOException $e) {
        if (sfh_yukleme_cakisti($e)) throw new InvalidArgumentException('Bu araç yüklemesi az önce başka bir fatura taslağına eklendi.');
        throw $e;
    }
    if ($eski !== $yeni && function_exists('audit_log_event')) audit_log_event('update', SFH_AUDIT, $id, ['yuklemeler' => implode(',', $eski)], ['islem' => $islem, 'yuklemeler' => implode(',', $yeni)]);
    return abs(count($yeni) - count($eski));
}

/**
 * A3.1: Taslağın içerik damgası (MySQL ve SQLite'ta birebir aynı özet; updated_at kullanılmaz).
 * Kapsam: tarih, kur, açıklama, durum, yukleme_hash + satırların (id, fire, fiyat, tutar) + maliyetlerin (id, miktar, fiyat, tutar).
 */
function sfh_taslak_damga(array $t): string
{
    $b = $t['taslak'] ?? [];
    $f4 = static fn(mixed $v): string => $v === null || $v === '' ? 'NULL' : sprintf('%.4F', round((float)$v, 4));
    $f2 = static fn(mixed $v): string => $v === null || $v === '' ? 'NULL' : sprintf('%.2F', round((float)$v, 2));

    $sat = [];
    foreach ($t['satirlar'] ?? [] as $s) {
        $sat[] = [(int)$s['id'], $f4($s['fire'] ?? 0), $f4($s['fiyat'] ?? null), $f2($s['tutar'] ?? null)];
    }
    usort($sat, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

    $mal = [];
    foreach ($t['maliyet'] ?? [] as $m) {
        $mal[] = [(int)$m['id'], $f4($m['miktar'] ?? 0), $f4($m['fiyat'] ?? 0), $f2($m['tutar'] ?? 0)];
    }
    usort($mal, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

    $ozet = [
        'tarih'        => (string)($b['tarih'] ?? ''),
        'dov_ref'      => (int)($b['dov_ref'] ?? 0),
        'dov_kuru'     => $f4($b['dov_kuru'] ?? null),
        'aciklama'     => (string)($b['aciklama'] ?? ''),
        'durum'        => (string)($b['durum'] ?? ''),
        'yukleme_hash' => (string)($b['yukleme_hash'] ?? ''),
        'fatura_no'    => ($b['fatura_no'] ?? null) === null || $b['fatura_no'] === '' ? 'NULL' : (string)(int)$b['fatura_no'],
        'gcb_no'       => (string)($b['gcb_no'] ?? ''),
        'takip_no'     => (string)($b['takip_no'] ?? ''),
        'gonderici'    => (string)($b['gonderici'] ?? ''),
        'avans'        => $f4($b['avans'] ?? null),
        'teslim_kodu'  => (string)($b['teslim_kodu'] ?? ''),
        'teslim_yeri'  => (string)($b['teslim_yeri'] ?? ''),
        'cikis_yeri'   => (string)($b['cikis_yeri'] ?? ''),
        'kdv_orani'    => $f4($b['kdv_orani'] ?? null),
        'gonderim'     => ($b['gonderim_sekli'] ?? null) === null ? 'NULL' : (string)(int)$b['gonderim_sekli'],
        'masraf'       => $f4($b['masraf_tutar'] ?? null),
        'notlar'       => (string)($b['notlar'] ?? ''),
        'satirlar'     => $sat,
        'maliyet'      => $mal,
    ];
    if (count($t['yuklemeler'] ?? []) > 1) $ozet['yuklemeler'] = array_map(static fn(array $y): array => [(int)$y['yukleme_ref'], (string)$y['yukleme_hash']], $t['yuklemeler']);   // tek yüklemede damga eskisiyle aynı
    return substr(hash('sha256', (string)json_encode($ozet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 32);
}

/**
 * Elle girilenleri doğrular (taslak + POST). Fiyat ya da tutar: `*_tutar_elle[id]` = 1 ise tutar esas alınır, fiyat = tutar ÷ miktar.
 * Maliyette fiyat (ya da esas alınan tutar) BOŞ bırakılabilir: fiyat ve tutar 0 yazılır, `bos` = true → kalem "fiyat girilmemiş" sayılır.
 * Yazılan 0 bilerek girilmiş sıfırdır (`bos` = false). Kutu hiç gelmediyse `bos` = null: kayıtlı değer ve kaynak durur.
 * A3.6: Açıklama en fazla 100 karakter; kayıtlı açıklama 100'den uzunsa değiştirilmeden kaydedilmesine izin verilir, değiştirilirse hata verir.
 * @param array<int,string>|null $dovizler SEBO döviz REF'i bilinen dövizler (ref => kod); yalnız kilitli olmayan taslakta seçime izin verilir
 * @param bool $dovKilitli true ise döviz değiştirilemez (yükleme / iptal faturadan gelmiştir)
 * @return array{baslik:array<string,mixed>,satir:array<int,array{fire:float,fiyat:?float,tutar:?float}>,maliyet:array<int,array{miktar:?float,fiyat:float,tutar:float,bos:?bool}>}
 */
function sfh_girdi(array $taslak, array $p, ?array $dovizler = null, bool $dovKilitli = true): array
{
    $tarih = sebo_palet_tarih($p['tarih'] ?? null, 'Tarih', false);
    if ($tarih === null) throw new InvalidArgumentException('Tarih boş olamaz.');
    if (array_key_exists('dov_kuru', $p)) sfh_belirsiz_denetle($p['dov_kuru'], 'Kur');
    $kur = sfh_sayi($p['dov_kuru'] ?? null, 'Kur');
    if ($kur !== null && $kur <= 0) throw new InvalidArgumentException('Kur sıfırdan büyük olmalı.');
    $eskiDovRef = (int)($taslak['taslak']['dov_ref'] ?? 0);
    $eskiDovKodu = (string)($taslak['taslak']['dov_kodu'] ?? '');
    if ($dovKilitli || !array_key_exists('dov_ref', $p)) {
        $dovRef = $eskiDovRef > 0 ? $eskiDovRef : null;
        $dovKodu = $eskiDovRef > 0 ? $eskiDovKodu : '';
    } else {
        $hamDov = trim((string)($p['dov_ref'] ?? ''));
        if ($hamDov === '') {
            $dovRef = null;
            $dovKodu = '';
        } else {
            if (!preg_match('/^\d+$/', $hamDov) || (int)$hamDov <= 0 || !isset($dovizler[(int)$hamDov])) {
                throw new InvalidArgumentException('Seçilen döviz geçersiz.');
            }
            $dovRef = (int)$hamDov;
            $dovKodu = (string)$dovizler[$dovRef];
            if ($dovKodu === 'TL' && $kur === null) $kur = 1.0;
            elseif ($dovKodu !== 'TL' && $dovRef !== $eskiDovRef && $kur !== null && abs($kur - 1.0) < 1e-9) $kur = null;
        }
    }
    $hamAciklama = trim((string)($p['aciklama'] ?? ''));
    $mevcutAciklama = (string)($taslak['taslak']['aciklama'] ?? '');
    $aciklamaBuyuk = tr_buyuk($hamAciklama);
    if ($hamAciklama === $mevcutAciklama || $aciklamaBuyuk === tr_buyuk(trim($mevcutAciklama))) {
        // Kayıtlı açıklama 100'den uzun olsa bile değiştirilmediyse kesmeden aynen bırakılır.
        $aciklama = $hamAciklama === $mevcutAciklama ? $mevcutAciklama : $aciklamaBuyuk;
    } else {
        if (mb_strlen($aciklamaBuyuk, 'UTF-8') > SFH_ACIKLAMA_SINIR) {
            throw new InvalidArgumentException('Açıklama en fazla ' . SFH_ACIKLAMA_SINIR . ' karakter olabilir.');
        }
        $aciklama = $aciklamaBuyuk;
    }
    $arr = static fn(string $k): array => is_array($p[$k] ?? null) ? $p[$k] : [];
    // Satır kimlikleri "yeniden hesapla"da değişir: başka sekmede açık kalmış eski form sessizce yok sayılmasın, reddedilsin.
    $sIdler = array_flip(array_map(static fn(array $s): int => (int)$s['id'], $taslak['satirlar']));
    $mIdler = array_flip(array_map(static fn(array $m): int => (int)$m['id'], $taslak['maliyet']));
    foreach (['fire' => $sIdler, 'fiyat' => $sIdler, 'tutar' => $sIdler, 'tutar_elle' => $sIdler, 'mfiyat' => $mIdler, 'mtutar' => $mIdler, 'mmiktar' => $mIdler, 'mtutar_elle' => $mIdler] as $k => $gecerli) {
        if (array_diff_key($arr($k), $gecerli)) throw new InvalidArgumentException('Taslak bu arada yeniden hesaplandı; sayfayı yenileyip değişiklikleri tekrar girin.');
    }
    $fire = $arr('fire'); $fiyat = $arr('fiyat'); $tutar = $arr('tutar'); $tElle = $arr('tutar_elle');
    $sat = [];
    foreach ($taslak['satirlar'] as $s) {
        $id = (int)$s['id'];
        $no = 'Satır ' . (int)$s['satir_no'];
        if (array_key_exists($id, $fire)) sfh_belirsiz_denetle($fire[$id], "$no fire");
        $f = sfh_sayi($fire[$id] ?? $s['fire'], "$no fire", false);
        if ($f > (float)$s['safi'] + 0.00001) throw new InvalidArgumentException("$no: fire safi kg'dan büyük olamaz.");
        $net = round((float)$s['safi'] - $f, 4);
        if (($tElle[$id] ?? '') === '1') {
            if (array_key_exists($id, $tutar)) sfh_belirsiz_denetle($tutar[$id], "$no tutar");
            $t = sfh_sayi($tutar[$id] ?? null, "$no tutar");
            $fy = $t === null ? null : ($net > 0 ? round($t / $net, 4) : 0.0);
            $t = $t === null ? null : round($t, 2);
        } else {
            if (array_key_exists($id, $fiyat)) sfh_belirsiz_denetle($fiyat[$id], "$no fiyat");
            $fy = sfh_sayi(array_key_exists($id, $fiyat) ? $fiyat[$id] : $s['fiyat'], "$no fiyat");
            $t = $fy === null ? null : sfh_tutar($net, $fy);
        }
        $sat[$id] = ['fire' => round($f, 4), 'net' => $net, 'fiyat' => $fy === null ? null : round($fy, 4), 'tutar' => $t];
    }
    $mf = $arr('mfiyat'); $mt = $arr('mtutar'); $mm = $arr('mmiktar'); $mElle = $arr('mtutar_elle');
    $mal = [];
    foreach ($taslak['maliyet'] as $m) {
        $id = (int)$m['id'];
        $ad = SFH_GRUPLAR[$m['grubu']] . ' maliyeti';
        // Miktar A ve D'de elle değişir (SEBO gibi); B ve C reçeteden türetilir, gelen değer yok sayılır.
        if (in_array($m['grubu'], SFH_MIKTAR_YAZILAN, true) && array_key_exists($id, $mm)) {
            sfh_belirsiz_denetle($mm[$id], "$ad miktarı");
            $miktar = sfh_sayi($mm[$id], "$ad miktarı", false);
        } else {
            $miktar = (float)$m['miktar'];
        }
        if (($mElle[$id] ?? '') === '1') {
            if (array_key_exists($id, $mt)) sfh_belirsiz_denetle($mt[$id], "$ad tutarı");
            $t = sfh_sayi($mt[$id] ?? null, "$ad tutarı");
            $bos = $t === null;
            $t = round($t ?? 0.0, 2);
            $fy = $miktar > 0 ? round($t / $miktar, 4) : 0.0;
        } else {
            if (array_key_exists($id, $mf)) sfh_belirsiz_denetle($mf[$id], "$ad fiyatı");
            $fy = sfh_sayi(array_key_exists($id, $mf) ? $mf[$id] : $m['fiyat'], "$ad fiyatı");
            $bos = array_key_exists($id, $mf) ? $fy === null : null;
            $fy = $fy ?? 0.0;
            $t = sfh_tutar($miktar, $fy);
        }
        $mal[$id] = ['miktar' => round($miktar, 4), 'fiyat' => round($fy, 4), 'tutar' => $t, 'bos' => $bos];
    }
    $ek = [];
    $mevcutB = $taslak['taslak'] ?? [];
    foreach (SFH_EK_ALANLAR + SFH_EK2_ALANLAR as $k => $tanim) {
        if (!array_key_exists($k, $p)) {
            if ($tanim['tip'] === 'not') { $ek[$k] = (string)($mevcutB[$k] ?? ''); continue; }
            $ek[$k] = $mevcutB[$k] ?? ($tanim['tip'] === 'metin' ? '' : null);
            continue;
        }
        $etiket = $tanim['etiket'];
        if ($tanim['tip'] === 'tam') {
            $ham = trim((string)$p[$k]);
            if ($ham === '') {
                $ek[$k] = null;
            } elseif (!preg_match('/^\d+$/', $ham) || strlen($ham) > 18) {
                throw new InvalidArgumentException($etiket . ' sıfır veya pozitif tam sayı olmalı.');
            } else {
                $ek[$k] = (int)$ham;
            }
        } elseif ($tanim['tip'] === 'ondalik') {
            sfh_belirsiz_denetle($p[$k], $etiket);
            $v = sfh_sayi($p[$k], $etiket, true);
            $ek[$k] = $v === null ? null : round($v, 4);
        } elseif ($tanim['tip'] === 'yuzde') {   // SEBO gibi tam sayı; boş = 0. Hiç yazılmamış yeni taslakta 0 kayıt açmaz.
            $ham = trim((string)$p[$k]);
            if ($ham !== '' && (!preg_match('/^\d{1,3}(?:[.,]0+)?$/', $ham) || (int)$ham > 100)) throw new InvalidArgumentException($etiket . ' 0 ile 100 arasında tam sayı olmalı.');
            $v = (float)(int)$ham;
            $ek[$k] = $v == 0.0 && ($mevcutB[$k] ?? null) === null && (int)($mevcutB['sebo_ref'] ?? 0) <= 0 ? null : $v;
        } elseif ($tanim['tip'] === 'secim') {
            $ham = trim((string)$p[$k]);
            if ($ham !== '' && !preg_match('/^\d{1,3}$/', $ham)) throw new InvalidArgumentException($etiket . ' geçersiz.');
            $ek[$k] = $ham === '' || ((int)$ham === 0 && ($mevcutB[$k] ?? null) === null) ? null : (int)$ham;   // seçilmemiş = 0 "Yok" (SEBO)
        } elseif ($tanim['tip'] === 'not') {   // SEBO notu yazıldığı gibi saklar (büyük harfe çevrilmez)
            $ham = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], (string)$p[$k]));
            if (mb_strlen($ham, 'UTF-8') > $tanim['uz']) throw new InvalidArgumentException($etiket . ' en fazla ' . $tanim['uz'] . ' karakter olabilir.');
            $ek[$k] = $ham;
        } else {
            $ham = trim((string)$p[$k]);
            $buyuk = $ham === '' ? '' : tr_buyuk($ham);
            if (mb_strlen($buyuk, 'UTF-8') > $tanim['uz']) {
                throw new InvalidArgumentException($etiket . ' en fazla ' . $tanim['uz'] . ' karakter olabilir.');
            }
            $ek[$k] = $buyuk;
        }
    }
    return ['baslik' => ['tarih' => $tarih, 'dov_ref' => $dovRef, 'dov_kodu' => $dovKodu, 'dov_kuru' => $kur, 'aciklama' => $aciklama], 'ek' => $ek, 'satir' => $sat, 'maliyet' => $mal];
}

/**
 * Elle düzeltmeleri kaydeder (değişen fiyat → kaynak "elle").
 * A3.1 (K7): $damga verilirse işlem (transaction) içinde taslak satırı kilitlenerek karşılaştırılır; uyuşmazsa SfhTaslakDegistiException.
 * @return list<int> döviz değişikliği yüzünden fiyatı formdan gelen fiyattan farklılaşan satır kimlikleri
 */
function sfh_taslak_kaydet(PDO $pdo, int $id, array $post, int $uid, ?string $damga = null): array
{
    [$eskiB, $yeniB, $degisen, $yenilenenSatirlar] = db_tx($pdo, static function (PDO $pdo) use ($id, $post, $uid, $damga): array {
        $stB = $pdo->prepare('SELECT * FROM sebo_fatura_taslaklari WHERE id = ?' . db_for_update($pdo));
        $stB->execute([$id]);
        $b = $stB->fetch(PDO::FETCH_ASSOC);
        if (!$b) throw new InvalidArgumentException('Taslak bulunamadı.');
        if ($b['durum'] !== 'taslak') throw new InvalidArgumentException('Bu taslak düzenlenemez.');

        $ekVar = function_exists('sebo_taslak_ek_hazir') && sebo_taslak_ek_hazir($pdo);
        $eskiEk = $ekVar ? sfh_ek_oku($pdo, $id, true) : sfh_ek_varsayilan();
        $ek2Var = sebo_taslak_ek2_hazir($pdo);
        $eskiEk += $ek2Var ? sfh_ek2_oku($pdo, $id, true) : sfh_ek2_varsayilan();
        $b = $b + $eskiEk;

        $stS = $pdo->prepare('SELECT * FROM sebo_fatura_taslak_satirlari WHERE taslak_id = ? ORDER BY satir_no, id');
        $stS->execute([$id]);
        $sRows = $stS->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sRows as &$sr) $sr['fiyat'] = $sr['fiyat'] === null ? null : (float)$sr['fiyat'];
        unset($sr);
        $stM = $pdo->prepare('SELECT * FROM sebo_fatura_taslak_maliyetleri WHERE taslak_id = ? ORDER BY grubu, sira, id');
        $stM->execute([$id]);
        $mRows = $stM->fetchAll(PDO::FETCH_ASSOC);
        $yuk = sfh_taslak_yuklemeleri($pdo, $b);
        $t = ['taslak' => $b, 'satirlar' => sfh_satirlara_yukleme($sRows, $yuk), 'maliyet' => $mRows, 'yuklemeler' => $yuk];

        // Satır kimlikleri değişmişse ("yeniden hesapla") bugünkü ret mesajı önce çalışır.
        $arr = static fn(string $k): array => is_array($post[$k] ?? null) ? $post[$k] : [];
        $sIdler = array_flip(array_map(static fn(array $s): int => (int)$s['id'], $sRows));
        $mIdler = array_flip(array_map(static fn(array $m): int => (int)$m['id'], $mRows));
        foreach (['fire' => $sIdler, 'fiyat' => $sIdler, 'tutar' => $sIdler, 'tutar_elle' => $sIdler, 'mfiyat' => $mIdler, 'mtutar' => $mIdler, 'mmiktar' => $mIdler, 'mtutar_elle' => $mIdler] as $k => $gecerli) {
            if (array_diff_key($arr($k), $gecerli)) {
                throw new InvalidArgumentException('Taslak bu arada yeniden hesaplandı; sayfayı yenileyip değişiklikleri tekrar girin.');
            }
        }

        if ($damga !== null) {
            $guncelDamga = sfh_taslak_damga($t);
            if ($damga === '' || !hash_equals($guncelDamga, $damga)) {
                $kim = '';
                $kimId = (int)($b['updated_by'] ?? $b['created_by'] ?? 0);
                if ($kimId > 0) {
                    try {
                        $su = $pdo->prepare('SELECT display_name, username FROM users WHERE id = ?');
                        $su->execute([$kimId]);
                        $ur = $su->fetch(PDO::FETCH_ASSOC);
                        if ($ur) $kim = trim((string)($ur['display_name'] ?? '')) !== '' ? trim((string)$ur['display_name']) : trim((string)($ur['username'] ?? ''));
                    } catch (Throwable $e) { /* users tablosu olmayan testlerde boş geç */ }
                }
                $zamanHam = (string)($b['updated_at'] ?? $b['created_at'] ?? '');
                $saat = $zamanHam !== '' && strtotime($zamanHam) !== false ? date('H:i', (int)strtotime($zamanHam)) : '';
                $bilgi = trim($kim . ($kim !== '' && $saat !== '' ? ', ' : '') . $saat);
                $mesaj = 'Bu taslak siz açtıktan sonra değişti' . ($bilgi !== '' ? " ($bilgi)" : '') . '. Yazdıklarınız duruyor. Yine de sizinkini kaydetmek için Kaydet\'e yeniden basın ya da son hâli yükleyin.';
                throw new SfhTaslakDegistiException($mesaj, $t, $kim, $saat);
            }
        }

        $dovKilitli = sfh_taslak_doviz_kilitli($pdo, $t);
        $g = sfh_girdi($t, $post, $dovKilitli ? null : sfh_doviz_secenekleri($pdo), $dovKilitli);
        $dovDegisti = (int)($t['taslak']['dov_ref'] ?? 0) !== (int)($g['baslik']['dov_ref'] ?? 0);
        $degisen = 0;
        $satirlar = [];
        foreach ($t['satirlar'] as $s) {
            $y = $g['satir'][(int)$s['id']];
            $fiyatDegisti = ($s['fiyat'] === null) !== ($y['fiyat'] === null) || ($y['fiyat'] !== null && abs((float)$s['fiyat'] - $y['fiyat']) > 0.00005);
            if ($fiyatDegisti || abs((float)$s['fire'] - $y['fire']) > 0.00005) $degisen++;
            $satirlar[] = ['id' => (int)$s['id'], 'satir_no' => (int)$s['satir_no'], 'yukleme_ref' => $s['yukleme_ref'], 'stok_ref' => (int)$s['stok_ref'], 'ambalaj_ref' => (int)$s['ambalaj_ref'], 'palet' => (float)$s['palet'],
                'adet' => (float)$s['adet'], 'darali' => (float)$s['darali'], 'dara' => (float)$s['dara'], 'safi' => (float)$s['safi'],
                'fire' => $y['fire'], 'net' => $y['net'], 'fiyat' => $y['fiyat'], 'tutar' => $y['tutar'],
                'fiyat_kaynak' => $fiyatDegisti ? ($y['fiyat'] === null ? 'yok' : 'elle') : (string)$s['fiyat_kaynak']];
        }
        $yenilenenSatirlar = [];
        // Döviz değişince son satış fiyatı önerileri eski dövizden kalmasın; elle yazılan (ya da SEBO'dan gelen) fiyat silinmesin.
        if ($dovDegisti) {
            $yeniSatis = sfh_son_satis_fiyatlari($pdo, $b['cari_ref'] === null ? null : (int)$b['cari_ref'], $g['baslik']['dov_ref'], array_column($satirlar, 'stok_ref'));
            foreach ($satirlar as &$s) {
                if ($s['fiyat_kaynak'] !== 'son' && $s['fiyat_kaynak'] !== 'yok') continue;
                $onceki = $s['fiyat'];
                $f = $yeniSatis[$s['stok_ref'] . '|' . $s['ambalaj_ref']] ?? $yeniSatis[$s['stok_ref'] . '|*'] ?? null;
                $yeniFiyat = $f === null ? null : round($f, 4);
                $fiyatFarkli = ($onceki === null) !== ($yeniFiyat === null) || ($yeniFiyat !== null && abs((float)$onceki - $yeniFiyat) > 0.00005);
                $s['fiyat'] = $yeniFiyat;
                $s['tutar'] = $yeniFiyat === null ? null : sfh_tutar((float)$s['net'], $yeniFiyat);
                $s['fiyat_kaynak'] = $yeniFiyat === null ? 'yok' : 'son';
                if ($fiyatFarkli) $yenilenenSatirlar[] = (int)$s['id'];
            }
            unset($s);
        }
        $maliyet = [];
        foreach ($t['maliyet'] as $m) {
            $y = $g['maliyet'][(int)$m['id']];
            $eskiBos = (string)$m['fiyat_kaynak'] === 'yok';
            $yeniBos = $y['bos'] ?? $eskiBos;
            $fiyatDegisti = $yeniBos !== $eskiBos || abs((float)$m['fiyat'] - $y['fiyat']) > 0.00005;
            if ($fiyatDegisti || abs((float)$m['miktar'] - $y['miktar']) > 0.00005) $degisen++;
            $maliyet[] = ['id' => (int)$m['id'], 'grubu' => $m['grubu'], 'sira' => (int)$m['sira'], 'tanim_ref' => (int)$m['tanim_ref'], 'stok_ref' => (int)$m['stok_ref'], 'urun_ref' => (int)$m['urun_ref'],
                'ortak_ref' => $m['ortak_ref'] === null ? null : (int)$m['ortak_ref'], 'miktar_yeri' => $m['miktar_yeri'] === null ? null : (int)$m['miktar_yeri'],
                'miktar' => $y['miktar'], 'fiyat' => $y['fiyat'], 'tutar' => $y['tutar'],
                'hesaplanan_fiyat' => $m['hesaplanan_fiyat'] === null ? null : (float)$m['hesaplanan_fiyat'], 'fiyat_kaynak' => $yeniBos ? 'yok' : ($fiyatDegisti ? 'elle' : (string)$m['fiyat_kaynak'])];
        }
        $eskiB = array_intersect_key($t['taslak'], $g['baslik']);
        $yeniB = $g['baslik'];
        $st = $pdo->prepare("UPDATE sebo_fatura_taslaklari SET tarih = ?, dov_ref = ?, dov_kodu = ?, dov_kuru = ?, aciklama = ?, updated_at = ?, updated_by = ? WHERE id = ? AND durum = 'taslak'");
        $st->execute([$g['baslik']['tarih'], $g['baslik']['dov_ref'], $g['baslik']['dov_kodu'], $g['baslik']['dov_kuru'], $g['baslik']['aciklama'], date('Y-m-d H:i:s'), $uid ?: null, $id]);
        if ($st->rowCount() !== 1) throw new InvalidArgumentException('Taslak bu arada değişti; sayfayı yenileyin.');
        sfh_guncelle_icerik($pdo, $id, $satirlar, $maliyet);
        if ($ekVar || $ek2Var) {
            if ($ekVar) sfh_ek_yaz($pdo, $id, $g['ek']);
            if ($ek2Var) sfh_ek2_yaz($pdo, $id, $g['ek']);
            foreach ($g['ek'] as $ekK => $ekV) {
                if (!(isset(SFH_EK2_ALANLAR[$ekK]) ? $ek2Var : $ekVar)) continue;
                if (($eskiEk[$ekK] ?? null) !== $ekV) {
                    $eskiB[$ekK] = $eskiEk[$ekK] ?? null;
                    $yeniB[$ekK] = $ekV;
                }
            }
        }
        return [$eskiB, $yeniB, $degisen, $yenilenenSatirlar];
    });
    if (function_exists('audit_log_event')) audit_log_event('update', SFH_AUDIT, $id, $eskiB, $yeniB + ['degisen_satir' => $degisen]);
    return $yenilenenSatirlar;
}

/**
 * Yüklemeden yeniden hesapla: miktarlar güncel yükleme + reçetelerden; fire ve elle fiyatlar korunur.
 * $fiyatSifirla = true → maliyet fiyatları güncel hesaplanan fiyata döner, hesaplananı olmayan boş kalır (satış fiyatı ve fire korunur).
 */
function sfh_taslak_yenile(PDO $pdo, int $id, int $uid, bool $fiyatSifirla = false): void
{
    $t = sfh_taslak_getir($pdo, $id);
    if ($t === null) throw new InvalidArgumentException('Taslak bulunamadı.');
    if ($t['taslak']['durum'] !== 'taslak') throw new InvalidArgumentException('Bu taslak düzenlenemez.');
    // Düzeltme taslağı SEBO'daki faturanın kopyasıdır (ihracat_maliyet_core): yüklemeden yeniden kurulursa faturanın kalemleri kaybolur.
    if ((int)($t['taslak']['sebo_ref'] ?? 0) > 0) throw new InvalidArgumentException('Bu taslak SEBO\'daki faturadan açıldı; yüklemeden yeniden hesaplanmaz. Değerleri elle düzeltin.');
    $yukler = [];
    foreach ($t['yuklemeler'] as $y) {
        $yk = sfh_yukleme_oku($pdo, $y['yukleme_ref']);
        if ($yk === null || (int)$yk['baslik']['silindi'] === 1 || (int)$yk['baslik']['iptal'] === 1) {
            throw new InvalidArgumentException(count($t['yuklemeler']) > 1 ? 'Araç yüklemesi ' . (int)($yk['baslik']['belge_no'] ?? $y['yukleme_ref']) . ' SEBO\'da yok ya da iptal edilmiş; faturadan çıkarın.' : 'Araç yüklemesi SEBO\'da yok ya da iptal edilmiş; taslağı silin.');
        }
        $yukler[] = $yk;
    }
    $taslakDov = (int)($t['taslak']['dov_ref'] ?? 0);
    if (count($yukler) > 1) sfh_yuklemeler_uyumlu($yukler, $taslakDov > 0 ? $taslakDov : null);
    $yk = $yukler[0];
    $icerik = sfh_kur($pdo, $yukler, $t['satirlar'], $t['maliyet'], $fiyatSifirla, $taslakDov > 0 ? $taslakDov : null);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE sebo_fatura_taslaklari SET yukleme_hash = ?, cari_ref = ?, updated_at = ?, updated_by = ? WHERE id = ?')
            ->execute([(string)$yk['baslik']['ozet_hash'], $yk['baslik']['cari_ref'], date('Y-m-d H:i:s'), $uid ?: null, $id]);
        sfh_yaz_icerik($pdo, $id, $icerik['satirlar'], $icerik['maliyet']);
        sfh_taslak_yuklemeleri_yaz($pdo, $id, sfh_yukleme_hashleri($yukler), $icerik['satirlar']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('update', SFH_AUDIT, $id, null, ['islem' => $fiyatSifirla ? 'fiyat_oner' : 'yenile', 'satir' => count($icerik['satirlar']), 'maliyet_satir' => count($icerik['maliyet'])]);
}

/** Taslağa bağlı kurulu yan tablolar (silinen taslağın satırı kalmasın). @return list<string> */
function sfh_taslak_ek_tablolari(PDO $pdo): array
{
    return array_keys(array_filter(['sebo_fatura_taslak_ek' => sebo_taslak_ek_hazir($pdo), 'sebo_fatura_taslak_ek2' => sebo_taslak_ek2_hazir($pdo), 'sebo_fatura_taslak_yuklemeleri' => sebo_taslak_yukleme_hazir($pdo)]));
}

function sfh_taslak_sil(PDO $pdo, int $id, int $uid): void
{
    $t = sfh_taslak_getir($pdo, $id);
    if ($t === null) throw new InvalidArgumentException('Taslak bulunamadı.');
    // Gönderilmiş taslak, SEBO'da faturası kalmadıysa (iptal) silinebilir.
    $silinir = $t['taslak']['durum'] === 'taslak' || ($t['taslak']['durum'] === 'gonderildi' && sfh_taslak_yukleme_durumu($pdo, $t['taslak'])['fatura_ref'] === null);
    if (!$silinir) throw new InvalidArgumentException('Bu taslak silinemez.');
    $tablolar = array_merge(['sebo_fatura_taslak_satirlari', 'sebo_fatura_taslak_maliyetleri'], sfh_taslak_ek_tablolari($pdo));
    $pdo->beginTransaction();
    try {
        foreach ($tablolar as $tb) $pdo->prepare("DELETE FROM $tb WHERE taslak_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM sebo_fatura_taslaklari WHERE id = ? AND durum IN ('taslak', 'gonderildi')")->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) audit_log_event('delete', SFH_AUDIT, $id, ['yukleme_ref' => count($t['yuklemeler']) > 1 ? implode(',', array_column($t['yuklemeler'], 'yukleme_ref')) : (int)$t['taslak']['yukleme_ref'], 'tutar' => $t['taslak']['tutar'], 'maliyet_tutar' => $t['taslak']['maliyet_tutar']], null);
}

/** Taslak, aynadaki yüklemeyle hâlâ aynı mı / SEBO'da faturası kesildi mi? Çok yüklemede herhangi birinin durumu sayılır. @return array{degisti:bool,yok:bool,fatura_ref:?int} */
function sfh_taslak_yukleme_durumu(PDO $pdo, array $taslak): array
{
    $o = ['degisti' => false, 'yok' => false, 'yoklar' => [], 'fatura_ref' => null];   // yoklar: silinmiş / iptal yüklemelerin ref'leri
    foreach (sfh_taslak_yuklemeleri($pdo, $taslak) as $y) {
        $yk = sfh_yukleme_oku($pdo, $y['yukleme_ref']);
        if ($yk === null) { $o['yok'] = true; $o['yoklar'][] = $y['yukleme_ref']; continue; }
        $b = $yk['baslik'];
        if ((string)$b['ozet_hash'] !== $y['yukleme_hash']) $o['degisti'] = true;
        if ((int)$b['silindi'] === 1 || (int)$b['iptal'] === 1) { $o['yok'] = true; $o['yoklar'][] = $y['yukleme_ref']; }
        $o['fatura_ref'] ??= sfh_yukleme_faturasi($pdo, $b);
    }
    return $o;
}

/**
 * SEBO'da faturası kesilmişse: taslak ↔ SEBO faturası grup toplamları (karşılaştırma; adımın kabul ölçüsü).
 * @return array{fatura:array<string,mixed>,satir:array{taslak:float,sebo:float},grup:array<string,array{taslak:float,sebo:float}>}|null
 */
function sfh_sebo_karsilastir(PDO $pdo, int $faturaRef, array $ozet): ?array
{
    $st = $pdo->prepare('SELECT sebo_ref, belge_no, tarih, tutar, maliyet_tutar, dov_kodu FROM sebo_ihracat_faturalari WHERE sebo_ref = ?');
    $st->execute([$faturaRef]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) return null;
    $st = $pdo->prepare('SELECT grubu, SUM(tutar) AS t FROM sebo_ihracat_fatura_maliyetleri WHERE belge_ref = ? GROUP BY grubu');
    $st->execute([$faturaRef]);
    $g = array_column($st->fetchAll(PDO::FETCH_ASSOC), 't', 'grubu');
    $o = [];
    foreach (array_keys(SFH_GRUPLAR) as $k) $o[$k] = ['taslak' => (float)$ozet['grup'][$k], 'sebo' => round((float)($g[$k] ?? 0), 2)];
    return ['fatura' => $f, 'satir' => ['taslak' => (float)$ozet['tutar'], 'sebo' => round((float)$f['tutar'], 2)], 'grup' => $o];
}
