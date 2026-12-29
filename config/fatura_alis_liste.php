<?php
// =========================================================
// config/fatura_alis_liste.php — v750: Alış Faturaları'nın ikiz görünümü (1. aşama): tam genişlik tek liste + fatura penceresi.
//   Liste: 38 sütun (v753: ödeme sütunları ve Kalan, config/fatura_alis_odeme.php), sağ üstte araç düğmeleri, Boşluk tuşuyla seçili sütunda Bul penceresi (?k[sütun]=mod:metin), altta süzgeç çipleri, seçili satırın Açıklama / Belge Ödemesi şeridi ve T.Kayıt.
//   Pencere (kullanıcı 27.12.2026: "dümdüz olmasın"): kutulu alanlı gri başlık paneli (üç sütun), çizgili satır tablosu, Nakliye / Künyeler / Notlar sekmeleri, toplam kutuları, durum çubuğu.
//   Bilgisi henüz okunmayan alan boş gösterilmez, kesik çizgili kutuyla işaretlenir (sıfır ya da YOK diye uydurulmaz).
//   İki kaynak TEK listede: bizim belgeler (fatura_belgeler) + köprü aynası (config/fatura_sebo_alis.php). Kaynak ekranda ayrıştırılmaz
//   (kullanıcı kuralı 2026-12-24: "Ref" yazılır, SEBO ayrımı gösterilmez). Bizde açılmış ayna faturası bir kez (bizim belge olarak) görünür.
// Bu dosya hiçbir tabloya yazmaz (v752 ekleme / düzeltme / silme: config/fatura_alis_kayit.php + fatura_alis_form.php, uç fatura_kaydet.php). Yalnız alis_faturalari.php ve fatura_cikti.php yükler; diğer fatura sayfaları değişmez.
// Tutarlar kuruş (tam sayı) taşınır; para birimleri ASLA birbirine eklenmez; alış ile iade toplamları ayrı tutulur; iptaller toplama girmez.
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/fatura_alis_kayit.php';   // v752: ekleme / düzeltme / silme
require_once __DIR__ . '/fatura_alis_form.php';    // v752: düzenlenebilir pencere

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/fatura_sebo_alis.php';
require_once __DIR__ . '/fatura_alis_odeme.php';   // v753: ödemeler ve Kalan

const FAL_SAYFA_BOYU = 200;
const FAL_ISLEM_AD = ['EKLE' => 'Eklendi', 'EKLENDI' => 'Eklendi', 'DEGISTI' => 'Değişti', 'DUZELT' => 'Değişti', 'IPTAL' => 'İptal', 'SIL' => 'Silindi'];

/**
 * Liste sütunları (ekran, yazdırma ve Excel aynı sırayı kullanır). tel: telefonda kartta görünür.
 * @return array<string,array{ad:string,tip:string,tel?:bool,sinif?:string}> tip: metin|tarih|zaman|tutar|sayi
 */
function fal_kolonlar(): array
{
    if (fik('sevk')) return fal_sevk_kolonlar();
    return [
        'tarih' => ['ad' => 'Tarih', 'tip' => 'tarih', 'tel' => true],
        'seri' => ['ad' => 'Seri', 'tip' => 'metin'],
        'belge_no' => ['ad' => 'Belge No', 'tip' => 'metin', 'tel' => true],
        'sayfa' => ['ad' => 'Sayfa', 'tip' => 'sayi'],
        'fatura_tipi' => ['ad' => 'F.Tipi', 'tip' => 'metin'],
        'e_durum' => ['ad' => 'e-Durum', 'tip' => 'metin'],
        'iade' => ['ad' => 'İade', 'tip' => 'metin', 'tel' => true],
        'cari_kod' => ['ad' => 'Kodu', 'tip' => 'metin'],
        'cari_unvan' => ['ad' => 'Ünvanı', 'tip' => 'metin', 'tel' => true],
        'fatura_toplami' => ['ad' => 'Fatura Toplamı', 'tip' => 'tutar', 'tel' => true, 'sinif' => 'ft-al-top'],
        'odenecek' => ['ad' => 'Ödenecek Toplam', 'tip' => 'tutar', 'tel' => true, 'sinif' => 'ft-al-ode'],
        'brut' => ['ad' => 'Brüt', 'tip' => 'tutar'],
        'indirim' => ['ad' => 'İndirim', 'tip' => 'tutar'],
        'matrah' => ['ad' => 'Matrah', 'tip' => 'tutar'],
        'rusum' => ['ad' => 'Rüsum', 'tip' => 'tutar'],
        'kdv' => ['ad' => 'KDV', 'tip' => 'tutar'],
        'kdv_tev' => ['ad' => 'KDV Tevkifatı', 'tip' => 'tutar'],
        'net' => ['ad' => 'Net Toplam', 'tip' => 'tutar'],
        'navlun' => ['ad' => 'Navlun', 'tip' => 'tutar'],
        'sigorta' => ['ad' => 'Sigorta', 'tip' => 'tutar'],
        'belge_odemesi' => ['ad' => fik('odeme')['belge_odemesi'], 'tip' => 'tutar'],
        'toplam_odeme' => ['ad' => fik('odeme')['toplam_odeme'], 'tip' => 'tutar'],
        'nakit' => ['ad' => 'Nakit', 'tip' => 'tutar'],
        'pos' => ['ad' => 'Pos', 'tip' => 'tutar'],
        'banka' => ['ad' => 'Banka', 'tip' => 'tutar'],
        'kalan' => ['ad' => 'Kalan Tutar', 'tip' => 'tutar', 'sinif' => 'ft-al-ode'],
        'cari_sube' => ['ad' => 'Cari Şube', 'tip' => 'metin'],
        'e_profil' => ['ad' => 'e-Profil', 'tip' => 'metin'],
        'e_belgetipi' => ['ad' => 'e-Belge Tipi', 'tip' => 'metin'],
        'plasiyer' => ['ad' => 'Plasiyer', 'tip' => 'metin'],
        'muh_fis' => ['ad' => 'Muh. Fiş', 'tip' => 'metin'],
        'ihracat' => ['ad' => 'İhracat', 'tip' => 'metin'],
        'ref' => ['ad' => 'Ref', 'tip' => 'sayi'],
        'vade' => ['ad' => 'Vade', 'tip' => 'tarih'],
        'sube' => ['ad' => 'Şube', 'tip' => 'metin'],
        'islem' => ['ad' => 'İşlem', 'tip' => 'metin'],
        'kullanici' => ['ad' => 'Kullanıcı', 'tip' => 'metin'],
        'zaman' => ['ad' => 'İşlem Zamanı', 'tip' => 'zaman'],
    ];
}

/** Sevk irsaliyesinin sütunları: ödeme, vade, iade ve e-belge yoktur; faturalanma, araç ve kilo alanları vardır. */
function fal_sevk_kolonlar(): array
{
    return [
        'tarih' => ['ad' => 'Tarih', 'tip' => 'tarih', 'tel' => true],
        'seri' => ['ad' => 'Seri', 'tip' => 'metin'],
        'belge_no' => ['ad' => 'Belge No', 'tip' => 'metin', 'tel' => true],
        'fatura_durum' => ['ad' => 'Fatura Durumu', 'tip' => 'metin', 'tel' => true],
        'cari_kod' => ['ad' => 'Kodu', 'tip' => 'metin'],
        'cari_unvan' => ['ad' => 'Ünvanı', 'tip' => 'metin', 'tel' => true],
        'sevk_adresi' => ['ad' => 'Sevk Adresi', 'tip' => 'metin'],
        'plaka' => ['ad' => 'Plaka', 'tip' => 'metin', 'tel' => true],
        'sofor' => ['ad' => 'Şoför', 'tip' => 'metin'],
        'miktar' => ['ad' => 'Miktar', 'tip' => 'sayi', 'tel' => true],
        'faturalanan' => ['ad' => 'Faturalanan', 'tip' => 'sayi'],
        'kalan_miktar' => ['ad' => 'Kalan Miktar', 'tip' => 'sayi'],
        'brut_kg' => ['ad' => 'Brüt Kg', 'tip' => 'sayi'],
        'net_kg' => ['ad' => 'Net Kg', 'tip' => 'sayi'],
        'kap_adedi' => ['ad' => 'Kap', 'tip' => 'sayi'],
        'net' => ['ad' => 'Net Toplam', 'tip' => 'tutar', 'sinif' => 'ft-al-top'],
        'brut' => ['ad' => 'Brüt', 'tip' => 'tutar'],
        'indirim' => ['ad' => 'İndirim', 'tip' => 'tutar'],
        'matrah' => ['ad' => 'Matrah', 'tip' => 'tutar'],
        'kdv' => ['ad' => 'KDV', 'tip' => 'tutar'],
        'navlun' => ['ad' => 'Navlun', 'tip' => 'tutar'],
        'sigorta' => ['ad' => 'Sigorta', 'tip' => 'tutar'],
        'cari_sube' => ['ad' => 'Cari Şube', 'tip' => 'metin'],
        'plasiyer' => ['ad' => 'Plasiyer', 'tip' => 'metin'],
        'aciklama' => ['ad' => 'Açıklama', 'tip' => 'metin'],
        'sube' => ['ad' => 'Depo', 'tip' => 'metin'],
        'islem' => ['ad' => 'İşlem', 'tip' => 'metin'],
        'kullanici' => ['ad' => 'Kullanıcı', 'tip' => 'metin'],
        'zaman' => ['ad' => 'İşlem Zamanı', 'tip' => 'zaman'],
    ];
}

/** İrsaliyenin faturalanma durumu (fatura_akis_durum sonucu → okunur ad). */
const FAL_SEVK_DURUM = ['yok' => 'Faturalanmadı', 'kismi' => 'Kısmen faturalandı', 'tam' => 'Faturalandı', 'iptal' => ''];
const FAL_SEVK_SUZGEC = ['bekleyen' => 'Faturalanmadı', 'kismi' => 'Kısmen faturalandı', 'tam' => 'Faturalandı', 'tamam' => 'Faturalandı', 'acik' => 'Faturalanmadı', 'yok' => 'Faturalanmadı'];

// ── Küçük yardımcılar ───────────────────────────────────────────────────────

/** Ayna tutarı → kuruş (boş = null). */
function fal_kurus(mixed $v): ?int
{
    return $v === null || $v === '' ? null : (int)round((float)$v * 100);
}

/** Kuruş → "1.060,50" (para birimi TRY değilse sonuna eklenir; null = boş). */
function fal_para(?int $k, string $pb = 'TRY'): string
{
    return $k === null ? '' : cari_tutar_bicim($k, $pb, false) . ($pb !== 'TRY' ? ' ' . $pb : '');
}

function fal_gun(mixed $v): string
{
    return (string)($v ?? '') !== '' ? fatura_tarih_tr(substr((string)$v, 0, 10)) : '';
}

function fal_zaman(mixed $v): string
{
    $t = (string)($v ?? '') !== '' ? strtotime((string)$v) : false;
    return $t !== false && $t > 0 ? date('d.m.Y H:i', $t) : '';
}

/** Kayıt işlemi: aynadaki kod (EKLE / DEGISTI …) okunur ada çevrilir; bilinmeyen kod olduğu gibi. */
function fal_islem(mixed $v): string
{
    $v = trim((string)($v ?? ''));
    $k = strtr(mb_strtoupper($v, 'UTF-8'), ['İ' => 'I', 'Ş' => 'S', 'Ğ' => 'G', 'Ü' => 'U']);
    return FAL_ISLEM_AD[$k] ?? $v;
}

/** KG tam sayı ve ayraçsız (proje kuralı); diğer birimler 3 haneye kadar. */
function fal_miktar(float $v, string $birim): string
{
    return tr_buyuk($birim) === 'KG' ? (string)(int)round($v) : rtrim(rtrim(number_format($v, 3, ',', '.'), '0'), ',');
}

/** Köprünün açtığı belgede resmî no alanı "SEBO 4101" durur; ekranda yalnız numara gösterilir. */
function fal_fatura_no(mixed $no): string
{
    return trim((string)preg_replace('/^SEBO (\d+)(?:-\d+)?$/', '$1', trim((string)($no ?? ''))));
}

/** Eşitleme metinleri bu ekranda karşı programın adı anılmadan yazılır (kullanıcı kuralı). $s: HTML ya da düz metin. */
function fal_sade(string $s): string
{
    static $m = null;
    if ($m === null) {
        $m = [];
        foreach (["SEBO'ya yazılmayı bekliyor" => 'gönderilmeyi bekliyor', "SEBO'ya yazılamıyor" => 'gönderilemiyor', "SEBO'ya yazılamadı" => 'gönderilemedi', "SEBO'ya yazılmadı" => 'gönderilmedi',
            "SEBO'ya yazılıyor" => 'Gönderiliyor', "SEBO'ya yazıldı" => 'gönderildi', "SEBO'ya yaz" => 'Gönder', "SEBO'da iptal ediliyor" => 'İptal ediliyor', "SEBO'dan farklı" => 'Eşit değil',
            "SEBO'da değişti ama" => 'karşı tarafta değişti ama', "SEBO'da değişti" => 'Karşı tarafta değişti', "SEBO'dan kontrol edin" => 'karşı tarafı kontrol edin', "SEBO'da yok" => 'henüz gönderilmedi',
            "SEBO'daki" => 'karşı taraftaki', "SEBO'da" => 'karşı tarafta', "SEBO'ya" => 'karşı tarafa', "SEBO'dan" => 'karşı taraftan'] as $k => $v) {
            $m[$k] = $v; $m[htmlspecialchars($k, ENT_QUOTES, 'UTF-8')] = $v;
        }
    }
    return strtr($s, $m);
}

// ── Sütun süzgeci (palet fişindeki Bul penceresinin aynısı; süzme sunucuda yapılır, bütün sayfaları kapsar) ──

/** Arama biçimleri (sıra ve adlar palet fişindeki Bul penceresiyle aynı). */
const FAL_BUL_MOD = ['basla' => 'Başlayan', 'icinde' => 'İçinde geçen', 'esit' => 'Eşit Olan', 'basla_degil' => 'İle Başlamayan', 'icinde_degil' => 'İçinde Geçmeyen', 'akilli' => 'Akıllı arama',
    'bos' => 'Boş Olan', 'dolu' => 'Dolu Olan', 'esit_degil' => 'Eşit Olmayan'];

/** ?k[sütun]=mod:metin → doğrulanmış süzgeçler. @return array<string,array{mod:string,metin:string}> */
function fal_kol_coz(mixed $k): array
{
    $o = []; $kolonlar = fal_kolonlar();
    foreach (is_array($k) ? $k : [] as $kol => $v) {
        if (!is_string($v) || !isset($kolonlar[$kol]) || !str_contains($v, ':')) continue;
        [$mod, $metin] = explode(':', $v, 2);
        $metin = mb_substr(trim($metin), 0, 100);
        if (!isset(FAL_BUL_MOD[$mod])) continue;
        if (in_array($mod, ['bos', 'dolu'], true)) $metin = ''; elseif ($metin === '') continue;
        $o[$kol] = ['mod' => $mod, 'metin' => $metin];
    }
    return $o;
}

/** Karşılaştırma metni: Türkçe küçük harf, ı = i; tutarda binlik noktası yok sayılır ("1.060,50" = "1060,50" = "1060.50"). */
function fal_ara_sade(string $s, string $tip): string
{
    $s = str_replace('ı', 'i', tr_kucuk($s));
    if ($tip !== 'tutar') return $s;
    if (preg_match('/^\d+\.\d{1,2}$/', $s)) return str_replace('.', ',', $s);
    return str_replace('.', '', $s);
}

/** Satır bütün sütun süzgeçlerine uyuyor mu? $s: fal_satirlar satırı. */
function fal_kol_uyar(array $s, array $kol): bool
{
    $K = fal_kolonlar();
    foreach ($kol as $k => $f) {
        $tip = $K[$k]['tip'];
        $d = fal_ara_sade(fal_hucre($s, $k, $tip), $tip); $m = fal_ara_sade($f['metin'], $tip);
        if ($tip === 'tutar' && in_array($f['mod'], ['esit', 'esit_degil'], true) && preg_match('/^-?\d+$/', $m)) $m .= ',00';
        $genis = $k === 'belge_no' && $s['iptal'] ? $d . ' iptal' : $d;   // Belge No hücresinde İPTAL rozeti de okunur
        $ok = match ($f['mod']) {
            'basla' => str_starts_with($d, $m), 'icinde' => str_contains($genis, $m), 'esit' => $d === $m, 'basla_degil' => !str_starts_with($d, $m), 'icinde_degil' => !str_contains($genis, $m),
            'akilli' => array_filter(preg_split('/\s+/', $m) ?: [], static fn(string $w): bool => $w !== '' && !str_contains($genis, $w)) === [],
            'bos' => $d === '', 'dolu' => $d !== '', 'esit_degil' => $d !== $m, default => true,
        };
        if (!$ok) return false;
    }
    return true;
}

// ── Veri ────────────────────────────────────────────────────────────────────

/** Köprü bağ tablosu okunabilir mi (ayna bu kullanıcıya açık + bağ kurulu)? */
function fal_bag_var(PDO $pdo): bool
{
    return fik('bag') !== null && fsa_kullanilir($pdo) && function_exists('stok_giris_sebo_bag_hazir') && stok_giris_sebo_bag_hazir($pdo, true, fik('bag'));
}

/** Bizim belgelerin aynadaki karşılıkları. @return array<int,array<string,mixed>> belge id → ayna başlığı */
function fal_bagli_aynalar(PDO $pdo, array $idler): array
{
    if (!$idler || !fal_bag_var($pdo)) return [];
    $o = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $idler))), 500) as $g) {
        $st = $pdo->prepare('SELECT g.fis_id AS yerel_id, h.* FROM ' . fik('bag') . ' g JOIN ' . fik('ayna') . ' h ON h.sebo_ref = g.sebo_ref WHERE g.fis_id IN (' . implode(',', array_fill(0, count($g), '?')) . ')');
        $st->execute($g);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['yerel_id']] = $r;
    }
    return $o;
}

/** Kullanıcı adları. @return array<int,string> */
function fal_kullanicilar(PDO $pdo, array $idler): array
{
    $idler = array_values(array_unique(array_filter(array_map('intval', $idler))));
    if (!$idler) return [];
    try {
        $st = $pdo->prepare('SELECT id, username, display_name FROM users WHERE id IN (' . implode(',', array_fill(0, count($idler), '?')) . ')');
        $st->execute($idler);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['id']] = trim((string)$r['display_name']) !== '' ? (string)$r['display_name'] : (string)$r['username'];
        return $o;
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Tek liste: süzgece uyan bizim belgeler + ayna faturaları, tarih yeniden eskiye; aynı günde önce yalnız bizde olanlar, sonra belge no büyükten küçüğe.
 * Önce iki kaynağın sıralama anahtarları okunur, PHP'de birleştirilir; ayrıntı yalnız istenen sayfanın satırları için çekilir. $boy 0 = hepsi (dışa aktarım).
 * @return array{satirlar:list<array<string,mixed>>,toplam_satir:int,sayfa:int,sayfa_say:int,toplamlar:array<string,array<string,array{adet:int,matrah:int,kdv:int,fatura:int,odenecek:int}>>}
 */
function fal_liste(PDO $pdo, array $f, int $sayfa = 1, int $boy = FAL_SAYFA_BOYU): array
{
    $ayna = fsa_kullanilir($pdo);
    $bagli = fal_bag_var($pdo);
    $anahtar = [];
    $kol = $f['kol'] ?? [];

    $K = fatura_liste_kosul(fik_sinif(), $f);
    [$gw, $gp] = fak_belge_kosul($pdo);   // v752: yerini yenisi almış sürüm ve ikinci kez silinen fatura listede yok
    $bagKol = $bagli ? ', h.belge_no AS ayna_no' : ', NULL AS ayna_no';
    $bagJoin = $bagli ? ' LEFT JOIN ' . fik('bag') . ' g ON g.fis_id = b.id LEFT JOIN ' . fik('ayna') . ' h ON h.sebo_ref = g.sebo_ref' : '';
    $st = $pdo->prepare("SELECT b.id, b.tur, b.tarih, b.durum, b.para_birimi, b.net_toplam, b.kdv_toplam, b.genel_toplam, b.cari_tutar$bagKol FROM fatura_belgeler b$bagJoin WHERE {$K['where']} AND $gw");
    $st->execute(array_merge($K['p'], $gp));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $anahtar[(int)$r['id'] . 'y'] = ['kaynak' => 'yerel', 'id' => (int)$r['id'], 'gun' => substr((string)$r['tarih'], 0, 10), 'no' => $r['ayna_no'] === null ? PHP_INT_MAX : (int)$r['ayna_no'],
            'iade' => $r['tur'] === fik('tur_iade'), 'iptal' => $r['durum'] === 'iptal', 'pb' => (string)$r['para_birimi'],
            't' => [cari_kurus($r['net_toplam']), cari_kurus($r['kdv_toplam']), cari_kurus($r['genel_toplam']), cari_kurus($r['cari_tutar'])]];
    }
    if ($ayna) {
        [$dus, $ezik] = fak_liste_ek($pdo, $f);   // v752: burada düzeltilen / silinen faturalar kendi değerleriyle süzülür
        foreach (array_merge(array_filter(fsa_anahtarlar($pdo, $f), static fn(array $r): bool => !isset($dus[(int)$r['sebo_ref']])), $ezik) as $r) {
            $anahtar[(int)$r['sebo_ref'] . 'a'] = ['kaynak' => 'ayna', 'id' => (int)$r['sebo_ref'], 'gun' => substr((string)$r['tarih'], 0, 10), 'no' => (int)$r['belge_no'],
                'iade' => (int)$r['iade'] === 1, 'iptal' => (int)$r['iptal'] === 1, 'pb' => 'TRY',
                't' => [(int)fal_kurus($r['matrah_toplami']), (int)fal_kurus($r['kdv_toplami']), (int)fal_kurus($r['fatura_toplami']), (int)fal_kurus($r['belge_toplami'] ?? $r['fatura_toplami'])]];
        }
    }
    $anahtar = array_values($anahtar);
    usort($anahtar, static fn(array $a, array $b): int => [$b['gun'], $b['no'], $b['id']] <=> [$a['gun'], $a['no'], $a['id']]);
    if ($kol) {
        $uyan = [];
        foreach (fal_satirlar($pdo, $anahtar) as $s) if (fal_kol_uyar($s, $kol)) $uyan[$s['kaynak'] . $s['id']] = true;
        $anahtar = array_values(array_filter($anahtar, static fn(array $a): bool => isset($uyan[$a['kaynak'] . $a['id']])));
    }

    $top = [];
    foreach ($anahtar as $a) {
        if ($a['iptal']) continue;
        $y = $a['iade'] ? 'iade' : fik_sinif();
        $x = $top[$a['pb']][$y] ?? ['adet' => 0, 'matrah' => 0, 'kdv' => 0, 'fatura' => 0, 'odenecek' => 0];
        $top[$a['pb']][$y] = ['adet' => $x['adet'] + 1, 'matrah' => $x['matrah'] + $a['t'][0], 'kdv' => $x['kdv'] + $a['t'][1], 'fatura' => $x['fatura'] + $a['t'][2], 'odenecek' => $x['odenecek'] + $a['t'][3]];
    }
    $n = count($anahtar);
    $sayfaSay = $boy > 0 ? max(1, (int)ceil($n / $boy)) : 1;
    $sayfa = max(1, min($sayfa, $sayfaSay));
    $dilim = $boy > 0 ? array_slice($anahtar, ($sayfa - 1) * $boy, $boy) : $anahtar;
    return ['satirlar' => fal_satirlar($pdo, $dilim), 'toplam_satir' => $n, 'sayfa' => $sayfa, 'sayfa_say' => $sayfaSay, 'toplamlar' => $top];
}

/** Sayfadaki anahtarların tam satırları (sırası korunur). */
function fal_satirlar(PDO $pdo, array $anahtarlar): array
{
    $yid = []; $aid = [];
    foreach ($anahtarlar as $a) if ($a['kaynak'] === 'yerel') $yid[] = $a['id']; else $aid[] = $a['id'];
    $yerel = [];
    foreach (array_chunk($yid, 500) as $g) {
        $st = $pdo->prepare('SELECT * FROM fatura_belgeler WHERE id IN (' . implode(',', array_fill(0, count($g), '?')) . ')');
        $st->execute($g);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $yerel[(int)$r['id']] = $r;
    }
    $bag = fak_basliklar($pdo, $yerel);
    if (fik('sevk')) $yerel = fal_sevk_miktarlar($pdo, $yerel);
    $ayna = $aid ? fsa_satirlar($pdo, $aid) : [];
    foreach ($ayna ? fak_ayna_kayitlari($pdo, array_keys($ayna)) : [] as $ref => $k) if (isset($ayna[$ref])) $ayna[$ref] = fak_ez($ayna[$ref], $k);
    if (fik('odeme') !== null) { $bag = fao_ekle($pdo, $bag); $ayna = fao_ekle($pdo, $ayna); }
    $kart = $bag || $ayna ? sebo_palet_kart_cozum($pdo, [...array_values($bag), ...array_values($ayna)], sebo_alis_kart_alanlari()) : [];
    $kul = fal_kullanicilar($pdo, [...array_column($yerel, 'created_by'), ...array_column($yerel, 'iptal_by')]);
    $rozet = [];
    if ($yid && fik('modul') !== null && function_exists('sebo_sg_rozetler')) {
        $al = array_values(array_filter($yid, static fn(int $i): bool => ($yerel[$i]['tur'] ?? '') === fik('tur')));
        foreach (array_chunk($al, 500) as $g) $rozet += sebo_sg_rozetler($pdo, fik('tur'), $g);
    }
    $o = [];
    foreach ($anahtarlar as $a) {
        if ($a['kaynak'] === 'yerel') {
            if (!isset($yerel[$a['id']])) continue;
            $r = $rozet[$a['id']] ?? null;
            $o[] = fal_satir_yerel($yerel[$a['id']], $bag[$a['id']] ?? null, $kart, $kul, $r !== null && $r['sinif'] !== 'st-rozet--sebo' ? fal_ilk_buyuk(fal_sade($r['metin'])) : '');
        } elseif (isset($ayna[$a['id']])) {
            $o[] = fal_satir_ayna($ayna[$a['id']], $kart);
        }
    }
    return $o;
}

/**
 * İrsaliyelerin miktar, faturalanan ve kalan toplamları (birim bazında; farklı birimler toplanmaz) tek sorguda.
 * @return array<int,array<string,mixed>> aynı satırlar + _sevk: [miktar, faturalanan, kalan (birim → milli), akis]
 */
function fal_sevk_miktarlar(PDO $pdo, array $yerel): array
{
    foreach (array_chunk(array_keys($yerel), 500) as $g) {
        $st = $pdo->prepare("SELECT s.belge_id, s.birim, s.miktar, (SELECT COALESCE(SUM(t.miktar), 0) FROM fatura_satirlar t JOIN fatura_belgeler tb ON tb.id = t.belge_id AND tb.durum = 'gecerli' WHERE t.kaynak_satir_id = s.id) AS kul
            FROM fatura_satirlar s WHERE s.belge_id IN (" . implode(',', array_fill(0, count($g), '?')) . ') ORDER BY s.belge_id, s.sira, s.id');
        $st->execute($g);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $y = &$yerel[(int)$r['belge_id']]['_sevk']; $bi = tr_buyuk((string)$r['birim']); $m = stok_milli($r['miktar']); $k = min($m, stok_milli($r['kul']));
            $y['miktar'][$bi] = ($y['miktar'][$bi] ?? 0) + $m; $y['faturalanan'][$bi] = ($y['faturalanan'][$bi] ?? 0) + $k; $y['kalan'][$bi] = ($y['kalan'][$bi] ?? 0) + $m - $k;
            unset($y);
        }
    }
    foreach ($yerel as &$b) $b['_sevk']['akis'] = fatura_akis_durum($b, array_sum($b['_sevk']['miktar'] ?? []), array_sum($b['_sevk']['faturalanan'] ?? []));
    unset($b);
    return $yerel;
}

/** Birim → milli dizisinin okunur hâli; hepsi sıfırsa boş. */
function fal_milli_toplam(array $m): string
{
    return array_sum($m) > 0 ? fal_miktar_toplam(array_map(static fn(int $v): float => $v / 1000, array_filter($m))) : '';
}

/** İrsaliye satırının kendine özgü alanları. */
function fal_sevk_alanlar(array $b): array
{
    $kg = static fn(string $a): string => ($b[$a] ?? null) !== null && $b[$a] !== '' ? fal_miktar((float)$b[$a], 'KG') : '';
    $s = $b['_sevk'] ?? []; $iptal = ($b['durum'] ?? '') === 'iptal';
    return ['fatura_durum' => FAL_SEVK_DURUM[$s['akis'] ?? 'yok'] ?? '', 'sevk_adresi' => (string)($b['sevk_adresi'] ?? ''), 'plaka' => (string)($b['plaka'] ?? ''), 'sofor' => (string)($b['sofor_adi'] ?? ''),
        'miktar' => fal_milli_toplam($s['miktar'] ?? []), 'faturalanan' => $iptal ? '' : fal_milli_toplam($s['faturalanan'] ?? []), 'kalan_miktar' => $iptal ? '' : fal_milli_toplam($s['kalan'] ?? []),
        'brut_kg' => $kg('brut_kg'), 'net_kg' => $kg('net_kg'), 'kap_adedi' => (int)($b['kap_adedi'] ?? 0) > 0 ? (string)(int)$b['kap_adedi'] : '', 'aciklama' => trim((string)($b['aciklama'] ?? ''))];
}

/** İlk harf büyük (Türkçe). */
function fal_ilk_buyuk(string $s): string
{
    return $s === '' ? '' : tr_buyuk(mb_substr($s, 0, 1)) . mb_substr($s, 1);
}

/** Aynadan gelen kimlik / kayıt alanları (hem ayna satırı hem bizim bağlı belge için). */
function fal_ayna_alanlari(array $h, array $kart): array
{
    $sube = $kart['sube'][(string)(int)($h['sube_ref'] ?? 0)] ?? null;
    return [
        'belge_no' => (string)($h['belge_no'] ?? ''), 'sayfa' => (string)($h['sayfa'] ?? ''), 'fatura_tipi' => sebo_alis_tip_ad($h['fatura_tipi'] ?? null),
        'e_durum' => (int)($h['e_fatura_ref'] ?? 0) > 0 ? 'e-belge bağlı' : '', 'e_profil' => (string)($h['e_profil'] ?? ''), 'e_belgetipi' => (string)($h['e_belgetipi'] ?? ''),
        'ref' => (int)($h['sebo_ref'] ?? 0) > 0 ? (string)(int)$h['sebo_ref'] : '', 'vade' => substr((string)($h['vade'] ?? ''), 0, 10), 'sube' => $sube !== null ? (string)($sube['ad'] !== '' ? $sube['ad'] : $sube['kod']) : '',
        'islem' => fal_islem($h['user_act'] ?? ''), 'kullanici' => trim((string)($h['user_name'] ?? '')), 'zaman' => (string)($h['user_time'] ?? ''),
        'rusum' => fal_kurus($h['rusum_toplami'] ?? null), 'belge_odemesi' => fal_kurus($h['ilk_tahsilat'] ?? null),
        'seri' => $h['seri'] ?? null, 'navlun' => fal_kurus($h['navlun'] ?? null), 'sigorta' => fal_kurus($h['sigorta'] ?? null),
        'cari_sube' => fal_ref_metin($h['cari_sube_ref'] ?? null), 'plasiyer' => fal_ref_metin($h['plasiyer_ref'] ?? null), 'muh_fis' => fal_ref_metin($h['mh_fis_ref'] ?? null),
        'ihracat' => isset($h['hks_ihracat']) ? ((int)$h['hks_ihracat'] !== 0 ? 'İhracat' : '') : null,
    ];
}

/** Adı bizde olmayan kaydın numarası: null = henüz okunmadı (null kalır), 0 = boş, diğeri "#N". */
function fal_ref_metin(mixed $v): ?string
{
    return $v === null ? null : ((int)$v > 0 ? '#' . (int)$v : '');
}

/**
 * Penceredeki ek alanlar (v751). $h: ayna başlığı; null = yalnız bizdeki belge (alanlar boş). Okunmamış alan null kalır (kesik çizgili kutu).
 * Şoförün TC'si hiç okunmaz. Bildirim türü: 195 alış, 197 satış; tanınmayan tür numarasıyla yazılır. @return array<string,mixed>
 */
function fal_ek_alanlar(?array $h, array $kart): array
{
    $al = static function (string $k, callable $f) use ($h): mixed { return $h === null ? '' : (isset($h[$k]) ? $f($h[$k]) : null); };
    $metin = static fn(mixed $v): string => trim((string)$v);
    $para = static fn(mixed $v): string => fal_para(fal_kurus($v));
    $no = static fn(mixed $v): string => (int)$v !== 0 ? (string)(int)$v : '';
    return ['sube' => $al('cari_sube_ref', 'fal_ref_metin'), 'seri' => $al('seri', $metin), 'teslim' => $al('teslim_kodu', $metin),
        'gonderim' => $al('gonderim_sekli', static fn(mixed $v): string => (int)$v === 0 ? 'Yok' : (string)(int)$v), 'ihracat' => $h === null ? false : (isset($h['hks_ihracat']) ? (int)$h['hks_ihracat'] !== 0 : null),
        'bildirim' => $al('hks_bildirim_turu', static fn(mixed $v): string => [195 => 'ALIŞ', 197 => 'SATIŞ'][(int)$v] ?? $no($v)), 'isyeri' => $al('hks_isyeri_id', $no), 'sifat' => $al('hks_sifat', $no),
        'navlun' => $al('navlun', $para), 'sigorta' => $al('sigorta', $para), 'cikis' => $al('cikis_yeri', $metin), 'teslim_yeri' => $al('teslim_yeri', $metin), 'plaka' => $al('plaka', $metin),
        'nakliyeci' => $al('nakliyatci', static function (mixed $v) use ($kart): string {
            $v = trim((string)$v);
            if (!preg_match('/^\d+$/', $v)) return $v;
            $c = $kart['cari'][(string)(int)$v] ?? null;   // alan cari kartının numarasını tutuyorsa adı yazılır
            return (int)$v === 0 ? '' : ($c !== null ? (string)($c['ad'] !== '' ? $c['ad'] : $c['kod']) : '#' . (int)$v);
        }),
        'sofor' => $al('sofor', $metin), 'tel' => $al('sofor_tel', $metin), 'sofor_not' => $al('sofor_not', $metin), 'notlar' => $al('notlar', $metin)];
}

/** Ayna satırının ek alanları (kâr oranı, künyeler, tevkifat kodu; okunmamış = null). */
function fal_satir_ek(array $r): array
{
    return ['kar_orani' => isset($r['kar_orani']) ? sebo_alis_oran($r['kar_orani']) : null, 'a_kunye' => isset($r['a_kunye']) ? trim((string)$r['a_kunye']) : null, 's_kunye' => isset($r['s_kunye']) ? trim((string)$r['s_kunye']) : null,
        'tev_kod' => isset($r['kdv_tev_ref']) ? ((int)$r['kdv_tev_ref'] > 0 ? '#' . (int)$r['kdv_tev_ref'] : '') : null];
}

function fal_satir_ayna(array $h, array $kart): array
{
    $c = $kart['cari'][(string)(int)($h['cari_ref'] ?? 0)] ?? null;
    $k = static fn(string $a): ?int => fal_kurus($h[$a] ?? null);
    return ['kaynak' => 'ayna', 'id' => (int)$h['sebo_ref'], 'tur' => fsa_tur($h), 'iptal' => (int)$h['iptal'] === 1, 'pb' => 'TRY', 'aciklama' => trim((string)($h['aciklama'] ?? '')), 'rozet' => '', 'uyari' => '',
        'd' => ['tarih' => substr((string)$h['tarih'], 0, 10), 'iade' => (int)$h['iade'] === 1 ? 'İade' : '', 'cari_kod' => (string)($c['kod'] ?? ''), 'cari_unvan' => fsa_cari_ad($kart, $h['cari_ref'] ?? null),
            'fatura_toplami' => $k('fatura_toplami'), 'odenecek' => $k('belge_toplami') ?? $k('fatura_toplami'), 'brut' => $k('burut_toplam'), 'indirim' => $k('indirim_toplami'), 'matrah' => $k('matrah_toplami'),
            'kdv' => $k('kdv_toplami'), 'kdv_tev' => $k('kdv_tev_toplami'), 'net' => $k('net_toplam')] + fal_ayna_alanlari($h, $kart)
            + fao_alanlar($h, $k('belge_toplami') ?? $k('fatura_toplami'), (int)$h['iptal'] === 1)];
}

function fal_satir_yerel(array $b, ?array $h, array $kart, array $kul, string $rozet = ''): array
{
    $iptal = $b['durum'] === 'iptal';
    $k = static fn(string $a): int => cari_kurus($b[$a] ?? 0);
    $by = (int)(($iptal ? $b['iptal_by'] ?? 0 : 0) ?: ($b['created_by'] ?? 0));
    $d = ['tarih' => substr((string)$b['tarih'], 0, 10), 'iade' => $b['tur'] === fik('tur_iade') ? 'İade' : '', 'cari_kod' => (string)$b['cari_kod'], 'cari_unvan' => (string)$b['cari_unvan'],
        'fatura_toplami' => $k('genel_toplam'), 'odenecek' => $k('cari_tutar'), 'brut' => $k('brut_toplam'), 'indirim' => $k('iskonto_toplam'), 'matrah' => $k('net_toplam'),
        'kdv' => $k('kdv_toplam'), 'kdv_tev' => $k('tevkifat_tutar'), 'net' => $k('genel_toplam')];
    $kendi = ['belge_no' => (string)$b['belge_no'], 'sayfa' => '', 'fatura_tipi' => $b['tur'] === fik('tur_ozel') ? fik('ozel_ad') : '', 'e_durum' => '', 'e_profil' => '', 'e_belgetipi' => '', 'ref' => '',
        'vade' => substr((string)($b['vade_tarihi'] ?? ''), 0, 10), 'sube' => (string)$b['depo'], 'islem' => $iptal ? 'İptal' : 'Eklendi', 'kullanici' => $kul[$by] ?? '',
        'zaman' => (string)($iptal ? $b['iptal_at'] : $b['created_at']), 'rusum' => 0, 'belge_odemesi' => 0,
        'seri' => '', 'navlun' => '', 'sigorta' => '', 'cari_sube' => '', 'plasiyer' => '', 'muh_fis' => '', 'ihracat' => ''];
    if ($h !== null) foreach (fal_ayna_alanlari($h, $kart) as $a => $v) if ($v !== '' && $v !== null) $kendi[$a] = $v;
    if (!empty($h['_kayit'])) foreach (['brut' => 'burut_toplam', 'indirim' => 'indirim_toplami', 'rusum' => 'rusum_toplami'] as $a => $kol) ($a === 'rusum' ? $kendi[$a] = (int)fal_kurus($h[$kol] ?? 0) : $d[$a] = (int)fal_kurus($h[$kol] ?? 0));
    if (fik('sevk')) {   // fiyatsız irsaliyenin tutarı sıfır değil boştur
        foreach (['fatura_toplami', 'odenecek', 'brut', 'indirim', 'matrah', 'kdv', 'kdv_tev', 'net'] as $a) if ($d[$a] === 0) $d[$a] = null;
        return ['kaynak' => 'yerel', 'id' => (int)$b['id'], 'tur' => (string)$b['tur'], 'iptal' => $iptal, 'pb' => (string)$b['para_birimi'], 'aciklama' => trim((string)($b['aciklama'] ?? '')), 'rozet' => '', 'akis' => (string)($b['_sevk']['akis'] ?? ''),
            'uyari' => !$iptal ? trim((string)($b['uyari'] ?? '')) : '', 'd' => fal_sevk_alanlar($b) + $d + $kendi];
    }
    return ['kaynak' => 'yerel', 'id' => (int)$b['id'], 'tur' => (string)$b['tur'], 'iptal' => $iptal, 'pb' => (string)$b['para_birimi'], 'aciklama' => trim((string)($b['aciklama'] ?? '')),
        'rozet' => $rozet, 'uyari' => !$iptal ? trim((string)($b['uyari'] ?? '')) : '', 'd' => $d + $kendi + fao_alanlar($h, $d['odenecek'], $iptal, (string)$b['para_birimi'])];
}

/** Ayna faturasının çıktı sorgusu. */
function fal_cikti_ayna(int $ref): string { return 'sebo=' . $ref . (fik_sinif() === 'alis' ? '' : '&sinif=' . fik_sinif()); }

/** Satırın penceresinin adresi (süzgeç korunur). */
function fal_url(array $s, array $q = []): string
{
    return fik('sayfa') . '?' . http_build_query([$s['kaynak'] === 'yerel' ? 'id' : fik('ref') => $s['id']] + $q);
}

/** Hücre metni (ekran ve yazdırma). */
function fal_hucre(array $s, string $k, string $tip): string
{
    $v = $s['d'][$k] ?? '';
    return match ($tip) {
        'tutar' => fal_para($v === '' ? null : $v, $s['pb']),
        'tarih' => fal_gun($v),
        'zaman' => fal_zaman($v),
        default => (string)$v,
    };
}

// ── Liste görünümü ──────────────────────────────────────────────────────────

/** Sütunların ilk açılış genişlikleri (px); kullanıcının kendi ayarı bunun önüne geçer. İlk çizim ve assets/fatura-liste-duzen.js aynı değerleri kullanır. */
function fal_varsayilan_gen(): array
{
    $ozel = ['tarih' => 88, 'seri' => 54, 'belge_no' => 92, 'sayfa' => 58, 'fatura_tipi' => 84, 'e_durum' => 96, 'iade' => 62, 'cari_kod' => 104, 'cari_unvan' => 270, 'fatura_toplami' => 126, 'odenecek' => 130,
        'e_belgetipi' => 100, 'plasiyer' => 120, 'muh_fis' => 78, 'ihracat' => 74, 'ref' => 78, 'vade' => 88, 'islem' => 84, 'kullanici' => 104, 'zaman' => 128];
    if (fik('sevk')) $ozel = ['fatura_durum' => 142, 'sevk_adresi' => 210, 'plaka' => 100, 'sofor' => 120, 'miktar' => 116, 'faturalanan' => 116, 'kalan_miktar' => 116, 'brut_kg' => 82, 'net_kg' => 82, 'kap_adedi' => 62, 'net' => 126, 'aciklama' => 190] + $ozel;
    $o = [];
    foreach (fal_kolonlar() as $k => $x) $o[$k] = $ozel[$k] ?? ($x['tip'] === 'tutar' ? 112 : 104);
    return $o;
}

/** Kullanıcının kayıtlı sütun düzeni (Palet Fişleri ile aynı depo: kullanici_tercihleri). @return array{hazir:bool,duzen:array{sira:list<string>,gizli:list<string>,genislik:array<string,int>}} */
function fal_duzen(PDO $pdo): array
{
    static $o = [];
    $anahtar = fik('tercih');
    if (isset($o[$anahtar])) return $o[$anahtar];
    require_once __DIR__ . '/kullanici_tercih.php';
    $uid = (int)((function_exists('current_user') ? current_user() : null)['id'] ?? 0);
    $hazir = $uid > 0 && kt_hazir($pdo);
    return $o[$anahtar] = ['hazir' => $hazir, 'duzen' => kt_tablo_duzen(array_keys(fal_kolonlar()), $hazir ? kt_oku($pdo, $uid, $anahtar) : null)];
}

/** Tek satır. $sira: sütunların çizim sırası. Hücre yalın çizilir (sınıf yalnız gerekince): 200 satır × 38 sütunda sayfa böyle hafif kalır; görünüm data-col ile assets/fatura-alis.css'ten gelir. */
function fal_satir_html(array $s, array $q, bool $secili, bool $duzenlenir, array $sira): string
{
    static $kol = null;
    $kol ??= fal_kolonlar();
    $url = fal_url($s, $q);
    $odeme = fik('odeme') === null ? '' : ' data-odeme="' . h(implode('|', array_map(static fn(string $k): string => fal_hucre($s, $k, 'tutar'), ['belge_odemesi', 'diger_odeme', 'toplam_odeme', 'kalan']))) . '"' . (fao_veresiye($s['d'], $s['iptal']) ? ' data-veresiye' : '');
    if (fik('sevk')) $odeme = ' data-akis="' . h($s['akis']) . '"';
    // Faturalanan irsaliye pencerede düzeltilemez (önce faturası iptal edilir)
    $acilir = $duzenlenir && $s['tur'] !== fik('tur_ozel') && !in_array($s['akis'] ?? '', ['kismi', 'tam'], true);
    $o = '<tr data-al-satir data-url="' . h($url) . '" data-tur="' . h($s['tur']) . '" data-durum="' . ($s['iptal'] ? 'iptal' : 'gecerli') . '"' . ($s['kaynak'] === 'yerel' ? ' data-id="' . $s['id'] . '"' : ' data-sebo-ref="' . $s['id'] . '"')
        . ' data-aciklama="' . h($s['aciklama']) . '"' . $odeme . ($s['iptal'] ? ' class="ft-al-iptal"' : ($acilir ? ' data-dz="1"' : '')) . ' aria-selected="' . ($secili ? 'true' : 'false') . '">';
    foreach ($sira as $k) {
        $v = h(fal_hucre($s, $k, $kol[$k]['tip']));
        $ek = '';
        if ($k === 'belge_no') {
            $v = '<a href="' . h($url) . '">' . $v . '</a>' . ($s['iptal'] ? ' <span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '')
                . ($s['rozet'] !== '' ? ' <span class="ft-rozet ft-rozet--uyari">' . h($s['rozet']) . '</span>' : '') . ($s['uyari'] !== '' ? ' <span class="ft-rozet ft-rozet--uyari" title="' . h($s['uyari']) . '">Eksi stok</span>' : '');
        } elseif ($k === 'iade' && $v !== '') {
            $v = '<span class="ft-rozet ft-rozet--iade">' . $v . '</span>';
        } elseif ($k === 'cari_unvan') {
            $ek = ' title="' . $v . '"';
        } elseif ($k === 'fatura_durum' && $v !== '') {
            $v = '<span class="ft-rozet ft-rozet--' . ['yok' => 'uyari', 'kismi' => 'kismi', 'tam' => 'tamam'][$s['akis']] . '">' . $v . '</span>';
        } elseif ($k === 'sevk_adresi' || $k === 'aciklama') {
            $ek = ' title="' . $v . '"';
        } elseif ($k === 'odenecek' && $s['d']['odenecek'] === $s['d']['fatura_toplami']) {
            $ek = ' class="ft-al-ayni"';   // telefonda Ödenecek yalnız fatura toplamından farklıysa gösterilir
        }
        $o .= '<td data-col="' . $k . '"' . $ek . '>' . $v . '</td>';
    }
    return $o . '</tr>';
}

/** Araç düğmeleri (sağ üst; palet fişindeki düğmelerin aynısı). Belge türü ve Aç düğmeleri yok (kullanıcı 27.12.2026: çift tık açıyor); eski ?tur= bağı çalışır, etkin süzgeç olarak görünür. */
function fal_arac_html(array $F): string
{
    $sayfa = fik('sayfa');
    $disa = '';
    if (function_exists('can') && can('reports.export')) {
        require_once __DIR__ . '/xlsx_export.php';
        $u = static fn(string $b): string => 'fatura_cikti.php?' . http_build_query(fatura_filtre_sorgu($F, ['sinif' => fik_sinif(), 'bicim' => $b]));
        $disa = '<a class="pf-tb" href="' . h($u('liste')) . '" target="_blank" rel="noopener" data-al-yazdir title="Ekrandaki listeyi yazdırır">⎙ Yazdır</a>' . export_menu($u('csv'), $u('xlsx'), 'Excel', 'pf-tb pf-tb-xl');
    }
    return '<div class="ft-al-arac"><div class="pf-tb-grup" role="toolbar" aria-label="' . fik('tekil') . ' araçları">' . $disa
        . '<button type="button" class="pf-tb" data-al-bul title="Seçili sütunda arar (Boşluk tuşu)">⌕ Bul</button>'
        . (fatura_can('create') ? '<a class="pf-tb pf-tb-ekle" href="' . h(faf_yeni_url(db(), $F['tur'])) . '" data-yeni-belge title="Yeni ' . h(fik('kisa')) . ' (F2)">＋ F2 - Ekle</a>' : '') . '</div></div>';
}

/** Bul penceresi: başlık = aranan sütun (değiştirilebilir). Uygulanınca sayfa ?k[sütun]=mod:metin ile yeniden gelir (assets/fatura-alis.js). */
function fal_bul_html(array $F): string
{
    $sorgu = fatura_filtre_sorgu($F);
    $kol = '';
    foreach (fal_kolonlar() as $k => $x) $kol .= '<option value="' . $k . '" data-tip="' . $x['tip'] . '"' . ($k === 'cari_unvan' ? ' selected' : '') . '>' . h($x['ad']) . '</option>';
    $mod = '';
    foreach (FAL_BUL_MOD as $m => $ad) $mod .= '<option value="' . $m . '"' . ($m === 'akilli' ? ' selected' : '') . '>' . h($ad) . '</option>';
    return '<dialog class="pf-dialog pf-bul-dialog ft-al-bul" id="ftAlBul" aria-label="Sütunda ara" data-sorgu="' . h((string)json_encode((object)$sorgu, JSON_UNESCAPED_UNICODE)) . '"><form method="dialog" autocomplete="off">'
        . '<div class="pf-bul-baslik"><select data-bul-kol aria-label="Aranacak sütun">' . $kol . '<option value="*" data-tip="metin">Her yerde (ürün dahil)</option></select></div>'
        . '<select data-bul-mod aria-label="Arama biçimi">' . $mod . '<option value="itibaren" data-yalniz="tarih" hidden disabled>Bu tarihten itibaren</option><option value="kadar" data-yalniz="tarih" hidden disabled>Bu tarihe kadar</option></select>'
        . '<input data-bul-metin type="text" maxlength="100" placeholder="Aranacak değer" aria-label="Aranacak değer" enterkeyhint="search">'
        . '<div class="pf-bul-dugme"><button type="submit" class="pf-bul-tamam" aria-label="Uygula">✔</button><button type="button" class="pf-bul-iptal" data-bul-iptal aria-label="Vazgeç">✖</button></div></form></dialog>';
}

/** Etkin süzgeçler; × ile tek tek kalkar (gerçek bağ). Eski ?ara= ?belge= ?cari= ?durum= ?donem= bağları da burada görünür. */
function fal_cipler_html(array $F, array $cariler): string
{
    $l = [];
    [$bas, $bit] = fatura_donem_araligi(fatura_liste_suzgec($F));
    if ($F['tur'] !== '') $l[] = ['Tür: ' . fatura_tur_kisa($F['tur']), ['tur' => '']];
    if ($F['belge'] !== '') $l[] = ['Belge No: ' . $F['belge'], ['belge' => '']];
    if ($F['donem'] !== 'tumu' && $F['donem'] !== 'ozel') $l[] = [fal_gun($bas) . ' – ' . fal_gun($bit), ['donem' => '']];
    if ($F['bas'] !== '') $l[] = ['Tarih: ' . fal_gun($F['bas']) . ' ve sonrası', ['bas' => ''] + ($F['bit'] === '' ? ['donem' => ''] : [])];
    if ($F['bit'] !== '') $l[] = ['Tarih: ' . fal_gun($F['bit']) . ' ve öncesi', ['bit' => ''] + ($F['bas'] === '' ? ['donem' => ''] : [])];
    if ($F['ara'] !== '') $l[] = ['Her yerde: “' . $F['ara'] . '”', ['ara' => '']];
    if ($F['cari'] > 0) { $ad = '#' . $F['cari']; foreach ($cariler as $c) if ($c['id'] === $F['cari']) $ad = $c['kod'] . ' — ' . $c['unvan']; $l[] = ['Cari: ' . $ad, ['cari' => '']]; }
    if ($F['durum'] !== 'tumu') $l[] = [$F['durum'] === 'iptal' ? 'Yalnız iptaller' : 'Yalnız geçerliler', ['durum' => '']];
    if (fik('sevk') && isset(FAL_SEVK_SUZGEC[$F['sd'] ?? ''])) $l[] = ['Fatura durumu: ' . FAL_SEVK_SUZGEC[$F['sd']], ['sd' => '']];
    foreach ($F['kol'] ?? [] as $k => $f) $l[] = [fal_kolonlar()[$k]['ad'] . ': ' . FAL_BUL_MOD[$f['mod']] . ($f['metin'] !== '' ? ' “' . $f['metin'] . '”' : ''), ['k' => fatura_filtre_sorgu(['kol' => array_diff_key($F['kol'], [$k => 1])] + $F)['k'] ?? '']];
    if (!$l) return '';
    $o = '';
    foreach ($l as [$m, $ek]) { $q = http_build_query(fatura_filtre_sorgu($F, $ek)); $o .= '<span class="pf-filtre-chip">' . h($m) . ' <a href="' . fik('sayfa') . ($q !== '' ? '?' . h($q) : '') . '" aria-label="' . h($m) . ' süzgecini kaldır" title="Süzgeci kaldır">×</a></span>'; }
    return '<span class="ft-al-suzulen" id="ftAlSuzgecler">' . $o . '</span>';
}

/** Buraya alınamayan faturalar (yalnız depo kısıtı olmayan kullanıcıya). */
function fal_bekleyen_html(PDO $pdo): string
{
    if (fik('modul') === null || !function_exists('sebo_sg_bekleyenler') || !fatura_sebo_depo_serbest()) return '';
    try { $l = sebo_sg_bekleyenler($pdo, fik('modul')); $n = max(count($l), sebo_sg_bekleyen_say($pdo, fik('modul'))); } catch (Throwable $e) { error_log('[fatura_alis_liste] bekleyen: ' . $e->getMessage()); return ''; }
    if (!$l) return '';
    $o = '';
    foreach ($l as $r) $o .= '<li><b>' . (int)$r['belge_no'] . '</b> · ' . h(fal_gun($r['tarih'])) . ' · ' . h($r['ozet']) . '<small>' . h(fal_sade((string)$r['neden'])) . '</small></li>';
    return '<details class="ft-sebo-bekleyen"><summary>Henüz açılamayan fatura: ' . $n . '</summary><p>Eksik kart ve hiç kullanılmamış kartın farklı birimi <a href="sebo_esleme.php">eşleme sayfasında</a> kendiliğinden düzeltilir, fatura ardından gelir. Kalanların nedeni altında yazar' . ($n > count($l) ? '; en yeni ' . count($l) . ' fatura gösteriliyor' : '') . '.</p><ul>' . $o . '</ul></details>';
}

/** Tek liste bölümü. $acik: penceresi açık satır (['id'=>N] ya da ['sebo'=>REF]). */
function fal_liste_html(PDO $pdo, array $F, array $cariler, array $acik = []): string
{
    $L = fal_liste($pdo, fatura_liste_suzgec($F), max(1, (int)($_GET['s'] ?? 1)));
    $q = fatura_filtre_sorgu($F, ['s' => $L['sayfa'] > 1 ? (string)$L['sayfa'] : '']);
    ['hazir' => $kayitli, 'duzen' => $duzen] = fal_duzen($pdo);
    $kol = fal_kolonlar();
    $th = '';
    foreach ($duzen['sira'] as $k) $th .= '<th scope="col" data-col="' . $k . '"' . (isset($F['kol'][$k]) ? ' data-suzulu title="Bu sütunda süzgeç var"' : '') . '>' . h($kol[$k]['ad']) . '</th>';
    $gizliStil = implode('', array_map(static fn(string $k): string => '#ftAlListe [data-col="' . $k . '"]{display:none}', $duzen['gizli']));
    $tr = '';
    $dz = faf_duzenlenir($pdo);
    foreach ($L['satirlar'] as $s) $tr .= fal_satir_html($s, $q, ($acik[$s['kaynak'] === 'yerel' ? 'id' : 'sebo'] ?? 0) === $s['id'], $dz, $duzen['sira']);
    $parcali = count($L['satirlar']) > 60 && $acik === [] && ($_GET['parca'] ?? '') !== 'liste';   // v756: ilk ekranda görünen satırlar hemen çizilir, kalanlar sayfa hazır olunca açılır (assets/fatura-alis.css .ft-al-ilk)
    $filtreli = fatura_filtre_sorgu($F) !== [];
    $bos = $tr !== '' ? '' : ($filtreli ? '<p class="ft-liste-bos" id="ftSonucYok">Eşleşen belge yok. <a href="' . fik('sayfa') . '">Filtreleri temizle</a></p>'
        : '<div id="ftSonucYok">' . fatura_bos(fatura_sinif_metin(fik_sinif())['bos'], fik('sevk') ? 'İlk belgeyi oluşturun; mal depodan irsaliyede düşer, irsaliyeden kesilen fatura stoku bir daha düşmez.' : 'İlk belgeyi oluşturun; kayıtta cari dekontu ve (varsa) stok fişi otomatik yazılır.',
            fatura_can('create') ? '<a class="btn btn-primary" href="' . h(faf_yeni_url($pdo, '')) . '">' . h(fatura_sinif_metin(fik_sinif())['yeni']) . '</a>' : '') . '</div>');
    $pbs = '';
    foreach ($L['toplamlar'] as $pb => $yonler) foreach ([fik_sinif() => fik('ad'), 'iade' => 'İade'] as $y => $ad) if (isset($yonler[$y])) {
        $x = $yonler[$y];
        if (fik('sevk') && $x['fatura'] === 0) continue;   // fiyatsız irsaliyeler: tutar toplamı yazılmaz
        $pbs .= '<span class="ft-pb"><b>' . $ad . ' ' . h((string)$pb) . '</b> ' . h(cari_tutar_bicim($x['fatura'], (string)$pb, false)) . ($x['odenecek'] !== $x['fatura'] ? ' · ödenecek ' . h(cari_tutar_bicim($x['odenecek'], (string)$pb, false)) : '') . ' <small>(' . $x['adet'] . ')</small></span>';
    }
    $sayfalar = '';
    if ($L['sayfa_say'] > 1) {
        $say = static fn(int $s, string $et, bool $var): string => $var ? '<a class="btn btn-sm" href="' . h(fik('sayfa') . '?' . http_build_query(fatura_filtre_sorgu($F, ['s' => $s > 1 ? (string)$s : '']))) . '">' . $et . '</a>' : '<span class="btn btn-sm" aria-disabled="true">' . $et . '</span>';
        $sayfalar = '<nav class="ft-al-sayfalar" aria-label="Sayfalar">' . $say($L['sayfa'] - 1, '&#8249; Önceki', $L['sayfa'] > 1) . '<span>' . $L['sayfa'] . ' / ' . $L['sayfa_say'] . '</span>' . $say($L['sayfa'] + 1, 'Sonraki &#8250;', $L['sayfa'] < $L['sayfa_say']) . '</nav>';
    }
    return '<div class="ft-al" id="ftListeKol">' . fal_arac_html($F) . fal_bekleyen_html($pdo)
        . '<div class="table-wrap ft-al-kaydir" tabindex="0" role="region" aria-label="' . fik('baslik') . ' listesi"' . ($tr === '' ? ' hidden' : '') . '><style id="ftGizliStil" media="(min-width: 768px)">' . $gizliStil . '</style><table class="data-table tablo-kart ft-al-tablo' . ($parcali ? ' ft-al-ilk' : '') . '" id="ftAlListe" data-duzen="' . h((string)json_encode(['anahtar' => fik('tercih'), 'yerel' => fik('tercih_yerel'), 'sunucu' => $kayitli, 'tercih' => ['genislik' => (object)$duzen['genislik'], 'gizli' => $duzen['gizli']], 'gen' => fal_varsayilan_gen()], JSON_UNESCAPED_UNICODE)) . '"><caption class="ft-sr">' . fik('baslik') . '; tıklayınca hücre seçilir, çift tıklayınca ' . fik_metin('fatura') . ' açılır, boşluk tuşu seçili sütunda arar, başlığa çift tıklayınca sütunlar seçilir</caption><thead><tr>' . $th . '</tr></thead>' . kt_genislik_betigi('ftAlListe', $duzen, fal_varsayilan_gen(), '(min-width: 768px)') . '<tbody>' . $tr . '</tbody></table></div>'
        . ($parcali ? '<script>window.addEventListener("load",function(){requestAnimationFrame(function(){setTimeout(function(){document.getElementById("ftAlListe").classList.remove("ft-al-ilk");},0);});});</script>' : '')
        . $bos
        . '<div class="ft-al-serit" id="ftAlSerit" aria-live="polite"><span><b>Açıklama</b> <span data-al-aciklama>—</span></span>' . implode('', array_map(static fn(string $e): string => '<span><b>' . $e . '</b> <span data-al-odeme>—</span></span>', array_values(fik('odeme') ?? []))) . (fik('odeme') !== null ? '<span class="ft-rozet ft-rozet--iptal" data-al-veresiye hidden>Veresiye</span>' : '') . '</div>'
        . '<div class="ft-al-alt"><span id="ftSayi"><b>T.Kayıt:</b> ' . $L['toplam_satir'] . '</span>' . fal_cipler_html($F, $cariler) . '<span id="ftToplamPb">' . $pbs . '</span>' . $sayfalar . '</div>' . fal_bul_html($F) . '</div>';
}

/** Fatura penceresi. $detay: ft-detay bölümü (boşsa pencere kapalı çizilir; istemci ?parca=detay ile doldurur). */
function fal_pencere_html(string $detay, array $F): string
{
    $geri = fik('sayfa');
    $q = fatura_filtre_sorgu($F, ['s' => (int)($_GET['s'] ?? 1) > 1 ? (string)(int)$_GET['s'] : '']);
    if ($q) $geri .= '?' . http_build_query($q);
    return '<div class="pm-overlay ft-al-ortu" id="ftAlPencere"' . ($detay === '' ? ' hidden' : '') . '><div class="pm-dialog ft-al-pencere pt" role="dialog" aria-modal="true" aria-labelledby="ftAlBaslik" tabindex="-1">'
        . '<div class="pm-header"><h2 class="pm-title" id="ftAlBaslik">' . fik('tekil') . '</h2><div class="mk-win-ctrl"><button type="button" class="mk-win-btn" data-pencere="kucult" title="Küçült" aria-label="Küçült">&#8211;</button><button type="button" class="mk-win-btn" data-pencere="buyut" title="Tam ekran" aria-label="Tam ekran">&#9633;</button>'
        . '<a class="pm-close" href="' . h($geri) . '" data-al-kapat aria-label="Kapat">&#10005;</a></div></div>'
        . '<div class="pm-body" data-al-govde>' . $detay . '</div>' . implode('', array_map(static fn(string $y): string => '<div class="mk-win-rh" data-dir="' . $y . '" aria-hidden="true"></div>', ['n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw'])) . '</div></div>'
        . '<div class="mk-win-dock" id="ftAlDok" hidden><button type="button" class="mk-win-dock-restore" data-pencere="ac" title="Pencereyi geri aç">' . fik('tekil') . '</button><button type="button" class="mk-win-dock-close" data-pencere="kapat" aria-label="Kapat">&#10005;</button></div>'
        . '<dialog class="pf-dialog pf-sutun-dialog" id="ftSutunDialog" aria-label="Sütunlar"><div class="pf-dialog-head"><div><h2>Sütunlar</h2></div><button type="button" class="pf-close" data-sutun="kapat" aria-label="Kapat">&#215;</button></div><div class="pf-sutun-liste"></div>'
        . '<div class="pf-dialog-foot"><button type="button" class="btn btn-ghost" data-sutun="hepsi" style="margin-right:auto">Tümünü göster</button><button type="button" class="btn btn-primary" data-sutun="kapat">Tamam</button></div></dialog>';
}

// ── Pencere içeriği (iki kaynak aynı bloklar) ───────────────────────────────

/**
 * Kutulu tek alan: etiket + bir ya da birkaç kutu (boş değer de kutusuyla çizilir; dümdüz metin değil form görünümü).
 * $deger: null = bu bilgi henüz okunmuyor (kesik çizgili kutu); metin = düz metin; ['html' => …] = güvenli HTML. $sinif: kutu sınıfı (ör. ft-al-k--sayi).
 */
function fal_alan(string $et, array $kutular, string $sinif = ''): string
{
    $o = '';
    foreach ($kutular as $k) {
        [$v, $c] = is_array($k) && array_is_list($k) ? [$k[0], ' ' . $k[1]] : [$k, ''];
        $o .= $v === null ? '<span class="ft-al-k ft-al-k--yok' . $c . '" title="Bu bilgi henüz okunmuyor"></span>'
            : '<span class="ft-al-k' . $c . '">' . (is_array($v) ? $v['html'] : nl2br(h((string)$v))) . '</span>';
    }
    return '<div class="ft-al-al' . ($sinif !== '' ? ' ' . $sinif : '') . '"><dt>' . h($et) . '</dt><dd>' . $o . '</dd></div>';
}

/**
 * Pencerenin gri başlık paneli: üç sütun kutulu alan (karşı programdaki Alış Faturası penceresinin yerleşimi).
 * $a anahtarları: kod cari_ref unvan(html) sube (carinin şubesi; belgenin şubesi durum çubuğundadır) vergi_d vergi_no adres1 adres2 ilce il aciklama belge_tipi profil tip_kodu tarih vade seri belge_no irsaliye irsaliye_t depo plaka
 * iade iade_no iade_t teslim gonderim ihracat bildirim isyeri sifat kur e_durum; değer null = henüz okunmuyor. $ek: [etiket, değer] yalnız doluysa sağ sütuna eklenir.
 */
function fal_form_html(array $a, array $ek = []): string
{
    $tik = static fn(string $et, bool|array|null $v, string $ek = ''): string => is_array($v) ? '<div class="ft-al-al ft-al-al--tik"><dt>' . $et . '</dt><dd>' . $v['html'] . '</dd></div>' : '<div class="ft-al-al ft-al-al--tik"><dt>' . $et . '</dt><dd><span class="ft-al-tik' . ($v === null ? ' ft-al-k--yok" title="Bu bilgi henüz okunmuyor' : '') . '"' . $ek . '>' . ($v ? '✓' : '') . '</span>'
        . '<span class="ft-sr">' . ($v === null ? 'henüz okunmuyor' : ($v ? 'Evet' : 'Hayır')) . '</span></dd></div>';
    if (fik('sevk')) return fal_sevk_form_html($a, $ek);
    $sutun = static fn(string $ad, string $ic): string => '<section class="ft-al-sutun" aria-label="' . $ad . '"><dl>' . $ic . '</dl></section>';
    $sol = fal_alan('Kodu', [$a['kod'], [$a['cari_ref'], 'ft-al-k--sayi']]) . fal_alan('Cari Ünvanı', [[$a['unvan'], 'ft-al-k--yaz ft-al-k--kalin']]) . fal_alan('Şubesi', [$a['sube']]) . fal_alan('Vergi D. / No', [$a['vergi_d'], $a['vergi_no']])
        . fal_alan('Adres', [$a['adres1']]) . fal_alan('', [$a['adres2']], 'ft-al-al--devam') . fal_alan('İlçe / İl', [$a['ilce'], $a['il']]) . fal_alan('Açıklama', [[$a['aciklama'], 'ft-al-k--yaz']]);
    $orta = fal_alan('Belge Tipi', [[$a['belge_tipi'], 'ft-al-k--yaz']]) . fal_alan('Profil', [[$a['profil'], 'ft-al-k--yaz']]) . fal_alan('Tip Kodu', [[$a['tip_kodu'], 'ft-al-k--yaz']])
        . fal_alan('Tarih / Vade', [[$a['tarih'], 'ft-al-k--yaz'], [$a['vade'], 'ft-al-k--yaz']]) . fal_alan('Belge No', [[$a['seri'], 'ft-al-k--dar'], [$a['belge_no'], 'ft-al-k--yaz ft-al-k--sayi ft-al-k--kalin']])
        . fal_alan('İrsaliye', [[$a['irsaliye'], 'ft-al-k--yaz'], [$a['irsaliye_t'], 'ft-al-k--yaz']]) . fal_alan('Depo', [[$a['depo'], 'ft-al-k--yaz']]) . fal_alan('Plaka', [[$a['plaka'], 'ft-al-k--yaz']]);
    $sag = '<div class="ft-al-ikili">' . $tik('İhracat', $a['ihracat']) . $tik('İade', $a['iade'], is_array($a['iade']) ? '' : ' data-iade="' . ($a['iade'] ? '1' : '0') . '"') . '</div>'
        . fal_alan('İade Belge No', [$a['iade_no']]) . fal_alan('İade Tarihi', [$a['iade_t']]) . fal_alan('Teslim Kodu', [[$a['teslim'], 'ft-al-k--yaz']]) . fal_alan('Gönderim Şekli', [[$a['gonderim'], 'ft-al-k--yaz']])
        . fal_alan('Döviz Kuru', [[$a['kur'], 'ft-al-k--yaz ft-al-k--sayi']]) . fal_alan('Bildirim', [$a['bildirim']]) . fal_alan('İşyeri ID / Sıfat', [$a['isyeri'], $a['sifat']]);
    foreach ([['e-Durum', $a['e_durum']], ...$ek] as [$et, $v]) if (is_array($v) || trim((string)$v) !== '') $sag .= fal_alan($et, [is_array($v) ? [$v, 'ft-al-k--yaz'] : $v]);
    return '<div class="ft-al-form">' . $sutun('Cari', $sol) . $sutun('Belge', $orta) . $sutun('Diğer', $sag) . '</div>';
}

/** Sevk irsaliyesinin başlık paneli: aynı kutular; belge tipi, vade, iade ve e-belge yerine sevk adresi, araç ve kilo alanları. */
function fal_sevk_form_html(array $a, array $ek = []): string
{
    $sutun = static fn(string $ad, string $ic): string => '<section class="ft-al-sutun" aria-label="' . $ad . '"><dl>' . $ic . '</dl></section>';
    $yaz = static fn(mixed $v, string $ek = ''): array => [$v, 'ft-al-k--yaz' . $ek];
    $sol = fal_alan('Kodu', [$a['kod'], [$a['cari_ref'], 'ft-al-k--sayi']]) . fal_alan('Cari Ünvanı', [$yaz($a['unvan'], ' ft-al-k--kalin')]) . fal_alan('Şubesi', [$a['sube']]) . fal_alan('Vergi D. / No', [$a['vergi_d'], $a['vergi_no']])
        . fal_alan('Adres', [$a['adres1']]) . fal_alan('İlçe / İl', [$a['ilce'], $a['il']]) . fal_alan('Açıklama', [$yaz($a['aciklama'])]);
    $orta = fal_alan('Tarih', [$yaz($a['tarih'])]) . fal_alan('Belge No', [[$a['seri'], 'ft-al-k--dar'], $yaz($a['belge_no'], ' ft-al-k--sayi ft-al-k--kalin')]) . fal_alan('Depo', [$yaz($a['depo'])])
        . fal_alan('Sevk Adresi', [$yaz($a['sevk_adresi'])]) . fal_alan('Plaka', [$yaz($a['plaka'])]) . fal_alan('Şoför', [$yaz($a['sofor'])]);
    $sag = fal_alan('Brüt / Net Kg', [$yaz($a['brut_kg'], ' ft-al-k--sayi'), $yaz($a['net_kg'], ' ft-al-k--sayi')]) . fal_alan('Kap Adedi', [$yaz($a['kap_adedi'], ' ft-al-k--sayi')])
        . fal_alan('Teslim Kodu', [$yaz($a['teslim'])]) . fal_alan('Gönderim Şekli', [$yaz($a['gonderim'])]) . fal_alan('Döviz Kuru', [$yaz($a['kur'], ' ft-al-k--sayi')]);
    foreach ($ek as [$et, $v]) if (is_array($v) || trim((string)$v) !== '') $sag .= fal_alan($et, [is_array($v) ? $yaz($v) : $v]);
    return '<div class="ft-al-form ft-al-form--sevk">' . $sutun('Cari', $sol) . $sutun('Belge', $orta) . $sutun('Diğer', $sag) . '</div>';
}

/** Satır tablosunun en az kaç satır çizdiği (kalanı boş çizgili satır; 768 altında çizilmez). */
const FAL_BOS_SATIR = 9;

/** @param list<array<string,mixed>> $satirlar anahtarlar: urun, ek, kod + aşağıdaki sütunlar (biçimlenmiş metin; boş = boş hücre) */
function fal_satirlar_html(array $satirlar, bool $iptal): string
{
    // İlk on iki sütun karşı programdaki sırada (boş künye gri hücredir); bizim ek sütunlar sağda.
    $kol = ['urun' => 'Ürün', 'miktar' => 'Miktar', 'birim' => 'Birimi', 'fiyat' => 'Fiyat', 'parca' => 'Parça', 'isk1' => 'İsk %', 'kdv_oran' => 'KDV %', 'brut' => 'Brüt Tutar', 'net' => 'Net Tutar', 'a_kunye' => 'A.Künye', 's_kunye' => 'S.Künye', 'kod' => 'Ürün Kodu',
        'isk2' => 'İsk 2 %', 'isk3' => 'İsk 3 %', 'rusum' => 'Rüsum', 'kdv' => 'KDV Tutarı', 'tevkifat' => 'Tevkifat', 'tutar' => 'Tutar (KDV hariç)'];
    if (fik('uretici')) {   // satış: Rüsum % KDV %'nin yanında, Üretici son sütun
        $x = $kol + ['rusum_oran' => 'Rüsum %', 'uretici' => 'Üretici']; $kol = [];
        foreach (['urun', 'miktar', 'birim', 'fiyat', 'parca', 'isk1', 'kdv_oran', 'rusum_oran', 'brut', 'a_kunye', 's_kunye', 'kod', 'uretici', 'net', 'isk2', 'isk3', 'rusum', 'kdv', 'tevkifat', 'tutar'] as $k) $kol[$k] = $x[$k];
    }
    if (fik('sevk')) $kol = ['urun' => 'Ürün', 'miktar' => 'Miktar', 'birim' => 'Birimi', 'lot' => 'Lot', 'brut_kg' => 'Brüt Kg', 'net_kg' => 'Net Kg', 'kap_adedi' => 'Kap', 'fiyat' => 'Fiyat', 'isk1' => 'İsk %', 'kdv_oran' => 'KDV %', 'net' => 'Net Tutar',
        'faturalanan' => 'Faturalanan', 'kalan' => 'Kalan', 'kod' => 'Ürün Kodu', 'parca' => 'Parça', 'isk2' => 'İsk 2 %', 'isk3' => 'İsk 3 %', 'kdv' => 'KDV Tutarı', 'tutar' => 'Tutar (KDV hariç)'];
    $metin = ['urun', 'birim', 'kod', 'a_kunye', 's_kunye', 'uretici', 'lot'];
    $th = ''; $tr = ''; $bos = '';
    foreach ($kol as $k => $ad) { $th .= '<th scope="col" class="ft-al-h-' . $k . (in_array($k, $metin, true) ? '' : ' ft-sayi') . '">' . h($ad) . '</th>'; $bos .= '<td class="ft-al-h-' . $k . '"></td>'; }
    foreach ($satirlar as $n => $s) {
        $tr .= '<tr data-al-kalem aria-selected="' . ($n === 0 ? 'true' : 'false') . '"';
        foreach (['kar_orani', 'tev_kod', 'a_kunye', 's_kunye', 'isk1', 'isk2', 'isk3', 'rusum_oran', 'kdv_oran', 'kdv'] as $k) $tr .= ' data-' . str_replace('_', '-', $k) . '="' . h((string)($s[$k] ?? '')) . '"';
        $tr .= '>';
        foreach ($kol as $k => $ad) {
            $v = h((string)($s[$k] ?? ''));
            if ($v === '' && !fik('sevk') && ($k === 'parca' || $k === 'isk1')) $v = $k === 'parca' ? '0' : '0,00';   // karşı programda da sıfır yazar
            if ($k === 'urun') $v .= ($s['ek'] ?? '') !== '' ? '<small class="ft-ipucu">' . h((string)$s['ek']) . '</small>' : '';
            $tr .= '<td class="ft-al-h-' . $k . (in_array($k, $metin, true) ? '' : ' ft-sayi') . '" data-label="' . h($ad) . '">' . $v . '</td>';
        }
        $tr .= '</tr>';
    }
    $not = $satirlar ? '' : '<p class="ft-ipucu ft-al-satiryok">' . ($iptal ? fik_metin('İptal edilen faturanın satırları tutulmuyor.') : 'Satır yok.') . '</p>';
    return $not . '<div class="table-wrap ft-al-satirlar"' . ($satirlar ? '' : ' hidden') . ' tabindex="0" role="region" aria-label="' . fik_metin('Fatura satırları') . '"><table class="data-table tablo-kart ft-al-dtablo"><caption class="ft-sr">' . fik_metin('Fatura satırları') . '</caption><thead><tr>' . $th . '</tr></thead><tbody>' . $tr
        . str_repeat('<tr class="ft-al-bossatir" aria-hidden="true">' . $bos . '</tr>', max(0, FAL_BOS_SATIR - count($satirlar))) . '</tbody></table></div>';
}

/** Başlığı gri şerit olan küçük değer kutuları (Parça | Miktar gibi). $l: list<[etiket, metin (null = henüz okunmuyor), data-… (isteğe bağlı)]> */
function fal_blok_html(string $ad, array $l): string
{
    $o = '';
    foreach ($l as $x) $o .= '<div><dt>' . h($x[0]) . '</dt><dd' . (isset($x[2]) ? ' data-al-' . $x[2] : '') . ($x[1] === null ? ' class="ft-al-k--yok" title="Bu bilgi henüz okunmuyor"' : (is_array($x[1]) ? ' class="ft-al-k--yaz"' : '')) . '>' . (is_array($x[1]) ? $x[1]['html'] : h((string)$x[1])) . '</dd></div>';
    return '<dl class="ft-al-blok" aria-label="' . h($ad) . '">' . $o . '</dl>';
}

/**
 * Pencerenin altı: solda Nakliye / Künyeler / Notlar sekmeleri, ortada toplam kutuları ve seçili satırın oranları, sağda belge toplamları.
 * $sol: ['parca','miktar','isk1','isk2','isk3','tevkifat'] metin; $gr: KDV oranı → [matrah, kdv] kuruş; $sag: list<[etiket, kuruş|null, sınıf, sıfırsa gizle]>;
 * $nak: fal_ek_alanlar() (null = henüz okunmuyor; Şoför TC hiç okunmaz); $ilk: ilk satır (künye sekmesi, K.O % ve tevkifat kodu ondan; satır seçilince değişir).
 */
function fal_toplam_html(array $sol, array $gr, array $sag, string $pb, array $nak = [], array $ilk = []): string
{
    $n = static fn(string $k): array => [$nak[$k] ?? null, 'ft-al-k--yaz'];
    $sifir = static fn(string $v): string => $v !== '' ? $v : '0,00';
    $kunye = static fn(string $t): ?array => is_array($ilk[$t . '_kunye'] ?? null) ? $ilk[$t . '_kunye'] : (isset($ilk[$t . '_kunye']) ? ['html' => '<span data-al-s-' . $t . '-kunye>' . h($ilk[$t . '_kunye']) . '</span>'] : null);
    $sekme = static fn(string $id, string $ad, bool $sec): string => '<input type="radio" class="ft-sr" name="ftAlSekme" id="ftAlS' . $id . '"' . ($sec ? ' checked' : '') . '><label for="ftAlS' . $id . '">' . $ad . '</label>';
    $sevk = fik('sevk');
    $sekmeler = '<div class="ft-al-sekmeler">' . $sekme('Nakliye', 'Nakliye', true) . ($sevk ? '' : $sekme('Kunye', 'Künyeler', false)) . $sekme('Not', 'Notlar', false)
        . '<div class="ft-al-sekme ft-al-sekme--nakliye"><dl><div class="ft-al-ikili">' . fal_alan('Navlun', [[$nak['navlun'] ?? null, 'ft-al-k--yaz ft-al-k--sayi']]) . fal_alan('Sigorta', [[$nak['sigorta'] ?? null, 'ft-al-k--yaz ft-al-k--sayi']]) . '</div>'
        . fal_alan('Çıkış Yeri', [$n('cikis')]) . fal_alan('Teslim Yeri', [$n('teslim_yeri')]) . '<div class="ft-al-ikili">' . fal_alan('Plaka', [$n('plaka')]) . fal_alan('Nak. Firması', [$n('nakliyeci')]) . '</div><div class="ft-al-ikili">' . fal_alan('Şoför', [$n('sofor')]) . fal_alan('Tel', [$n('tel')]) . '</div><div class="ft-al-ikili">' . fal_alan('Şoför TC', [null]) . fal_alan('Not', [$n('sofor_not')]) . '</div></dl></div>'
        . ($sevk ? '' : '<div class="ft-al-sekme ft-al-sekme--kunye"><dl>' . fal_alan('Alış Künye', [[$kunye('a'), 'ft-al-k--yaz']]) . fal_alan('Satış Künye', [[$kunye('s'), 'ft-al-k--yaz']]) . '</dl></div>')
        . '<div class="ft-al-sekme ft-al-sekme--not"><dl>' . fal_alan('Notlar', [[$nak['notlar'] ?? null, 'ft-al-k--yaz ft-al-k--buyuk']]) . '</dl></div></div>';
    $grH = '';
    foreach ($gr as $oran => [$m, $k]) $grH .= '<div data-kdv-grup="' . h((string)$oran) . '"><dt>KDV %' . h((string)$oran) . '</dt><dd>' . h(fal_para($k, $pb)) . '</dd><dd class="ft-al-matrah">matrah ' . h(fal_para($m, $pb)) . '</dd></div>';
    $orta = '<div class="ft-al-bloklar">' . fal_blok_html('Parça ve miktar', [['Parça', $sol['parca'] !== '' ? $sol['parca'] : '0', 't-parca'], ['Miktar', $sol['miktar'], 't-miktar']])
        . fal_blok_html('İskonto toplamları', [['İsk 1 Toplamı', $sifir($sol['isk1']), 't-isk1'], ['İsk 2 Toplamı', $sifir($sol['isk2']), 't-isk2'], ['İsk 3 Toplamı', $sifir($sol['isk3']), 't-isk3']])
        . fal_blok_html('Tevkifat', [['Tevkifat Kodu', $ilk['tev_kod'] ?? null, 's-tev-kod'], ['Tevkifat Toplamı', $sifir($sol['tevkifat']), 't-tevkifat']])
        . fal_blok_html('Seçili satır', [['K.O %', $ilk['kar_orani'] ?? null, 's-kar-orani'], ['İsk %', ($ilk['isk1'] ?? '') !== '' ? $ilk['isk1'] : '0', 's-isk1'], ['Rsm %', ($ilk['rusum_oran'] ?? '') !== '' ? $ilk['rusum_oran'] : '0', 's-rusum-oran'], ['KDV %', ($ilk['kdv_oran'] ?? '') !== '' ? $ilk['kdv_oran'] : '0', 's-kdv-oran'], ['Satır KDV', $sifir((string)($ilk['kdv'] ?? '')), 's-kdv']])
        . ($grH !== '' ? '<dl class="ft-al-kdvler" aria-label="KDV dökümü">' . $grH . '</dl>' : '') . '</div>';
    if ($sevk) $orta = '<div class="ft-al-bloklar">' . fal_blok_html('Parça ve miktar', [['Parça', $sol['parca'] !== '' ? $sol['parca'] : '0', 't-parca'], ['Miktar', $sol['miktar'], 't-miktar']])
        . (isset($sol['faturalanan']) ? fal_blok_html('Faturalama', [['Faturalanan', $sol['faturalanan'] !== '' ? $sol['faturalanan'] : '0'], ['Kalan', $sol['kalan'] !== '' ? $sol['kalan'] : '0']]) : '')
        . fal_blok_html('İskonto toplamları', [['İsk 1 Toplamı', $sifir($sol['isk1']), 't-isk1'], ['İsk 2 Toplamı', $sifir($sol['isk2']), 't-isk2'], ['İsk 3 Toplamı', $sifir($sol['isk3']), 't-isk3']])
        . ($grH !== '' ? '<dl class="ft-al-kdvler" aria-label="KDV dökümü">' . $grH . '</dl>' : '') . '</div>';
    $d = '';
    foreach ($sag as [$et, $k, $sinif, $gizle]) if (!$gizle || (int)$k !== 0) $d .= '<div' . ($sinif !== '' ? ' class="' . $sinif . '"' : '') . '><dt>' . h($et) . '</dt><dd' . ($k === null ? ' class="ft-al-k--yok" title="Bu bilgi henüz okunmuyor"' : '') . '>' . h(fal_para($k, $pb)) . '</dd></div>';
    return '<section class="ft-al-toplam" aria-label="Toplamlar">' . $sekmeler . $orta . '<dl class="ft-al-tsag">' . $d . '</dl></section>';
}

function fal_durum_cubugu(string $sube, string $kullanici, string $zaman, string $islem, int $satir, string $sayfa, string $ref = ''): string
{
    return '<footer class="ft-al-durum"><span class="ft-al-durum--sube">' . h($sube) . '</span><span class="ft-al-durum--kim">' . h(trim(($kullanici !== '' ? '(' . $kullanici . ') ' : '') . $zaman . ' ' . $islem)) . '</span>' . ($ref !== '' ? '<span class="ft-al-durum--ref">Ref ' . h($ref) . '</span>' : '') . '<span class="ft-al-durum--yok">Kesik çizgili kutular henüz okunmuyor</span>'
        . '<span>Satır / Sayfa: (' . $satir . ') (' . h($sayfa !== '' ? $sayfa : '1') . ')</span></footer>';
}

/** Miktar toplamı, birim bazında: "1500 KG · 100 ADET". @param array<string,float> $m */
function fal_miktar_toplam(array $m): string
{
    $o = [];
    foreach ($m as $b => $v) $o[] = trim(fal_miktar($v, (string)$b) . ' ' . $b);
    return implode(' · ', $o);
}

/** Cari kartının ek bilgileri (köprü aynası). */
function fal_cari_ek(PDO $pdo, mixed $ref): array
{
    if ((int)($ref ?? 0) <= 0) return [];
    try {
        $st = $pdo->prepare("SELECT ek FROM sebo_kartlar WHERE tur = 'cari' AND sebo_anahtar = ?");
        $st->execute([(string)(int)$ref]);
        $e = json_decode((string)$st->fetchColumn(), true);
        return is_array($e) ? array_map(static fn($x): string => is_scalar($x) ? trim((string)$x) : '', $e) : [];
    } catch (PDOException $e) {
        return [];
    }
}

function fal_birles(array $p, string $ara = ' · '): string
{
    return implode($ara, array_filter(array_map(static fn($x): string => trim((string)$x), $p), static fn(string $x): bool => $x !== ''));
}

/** Aynadaki faturanın pencere ve yazdırma için hazır parçaları (yoksa null). */
function fal_ayna_paket(PDO $pdo, int $ref): ?array
{
    $y = sebo_alis_detay($pdo, $ref, fik('tur'));
    if ($y === null || (int)($y['baslik']['silindi'] ?? 0) === 1) return null;
    $k = fak_ayna_kayitlari($pdo, [$ref])[$ref] ?? null;
    $eskiKayit = $k !== null && !fak_gecerli($y['baslik'], $k) && $k['durum'] === 'duzeltildi';   // bizdeki düzeltmeden sonra karşı taraf değişti: onunki geçerli
    $damga = fak_damga($y['baslik'], $k);
    $y = fak_detay_ez($y, $k);
    if ((int)$y['baslik']['silindi'] === 1) return null;   // silinen fatura listede de pencerede de yok
    $b = $y['baslik'];
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar']), sebo_alis_kart_alanlari());
    $s = fal_satir_ayna(fao_ekle($pdo, [$b])[0], $c);
    $kart = static function (string $t, mixed $r) use ($c): array {
        if ((int)($r ?? 0) <= 0) return ['kod' => '', 'ad' => ''];
        $k = $c[$t][(string)(int)$r] ?? null;
        return $k === null ? ['kod' => '', 'ad' => '#' . (int)$r] : ['kod' => (string)$k['kod'], 'ad' => (string)($k['ad'] !== '' ? $k['ad'] : $k['kod'])];
    };
    $sat = []; $mik = []; $parca = 0.0; $isk = [0, 0, 0]; $gr = [];
    foreach ($y['satirlar'] as $r) {
        $u = $kart('stok', $r['stok_ref']); $birim = tr_buyuk(trim((string)($r['birim_kodu'] ?? '')));
        $tutar = (int)round(((float)($r['burut_tutar'] ?? 0) - sebo_alis_satir_indirim($r) + (float)($r['rusum_tutari'] ?? 0)) * 100);
        $oran = sebo_alis_oran($r['kdv_orani']);
        if ($r['miktar'] !== null) $mik[$birim] = ($mik[$birim] ?? 0.0) + (float)$r['miktar'];
        $parca += (float)($r['adet'] ?? 0);
        foreach ([1, 2, 3] as $i) $isk[$i - 1] += (int)fal_kurus($r["indirim_tutari$i"] ?? null);
        $gr[$oran] = [($gr[$oran][0] ?? 0) + $tutar, ($gr[$oran][1] ?? 0) + (int)fal_kurus($r['kdv_tutari'])];
        $sifirsiz = static fn(mixed $v, callable $f): string => (float)($v ?? 0) != 0.0 ? $f($v) : '';
        $sat[] = ['urun' => $u['ad'], 'kod' => $u['kod'],
            'uretici' => (int)($r['mustahsil_ref'] ?? 0) > 0 ? $kart('cari', $r['mustahsil_ref'])['ad'] : '',
            'ek' => fal_birles([!fik('uretici') && (int)($r['mustahsil_ref'] ?? 0) > 0 ? 'Üretici: ' . $kart('cari', $r['mustahsil_ref'])['ad'] : '', (int)($r['kap_ref'] ?? 0) > 0 ? 'Kap: ' . $kart('ambalaj', $r['kap_ref'])['ad'] : '',
                trim((string)($r['marka'] ?? '')) !== '' ? 'Marka: ' . $r['marka'] : '', trim((string)($r['parti_no'] ?? '')) !== '' ? 'Parti ' . $r['parti_no'] : '', $r['aciklama'] ?? '']),
            'miktar' => $r['miktar'] === null ? '' : fal_miktar((float)$r['miktar'], $birim), 'birim' => $birim,
            'fiyat' => $r['fiyat'] === null || $r['fiyat'] === '' ? '' : rtrim(rtrim(number_format((float)$r['fiyat'], 4, ',', '.'), '0'), ','),
            'parca' => $sifirsiz($r['adet'] ?? null, static fn($v): string => fal_miktar((float)$v, '')),
            'isk1' => $sifirsiz($r['indirim_orani1'] ?? null, 'sebo_alis_oran'), 'isk2' => $sifirsiz($r['indirim_orani2'] ?? null, 'sebo_alis_oran'), 'isk3' => $sifirsiz($r['indirim_orani3'] ?? null, 'sebo_alis_oran'),
            'rusum_oran' => $sifirsiz($r['rusum_orani'] ?? null, 'sebo_alis_oran'), 'rusum' => $sifirsiz($r['rusum_tutari'] ?? null, 'sebo_alis_para'), 'kdv_oran' => $oran, 'kdv' => sebo_alis_para($r['kdv_tutari']), 'tevkifat' => $sifirsiz($r['kdv_tev_tutari'] ?? null, 'sebo_alis_para'),
            'brut' => sebo_alis_para($r['burut_tutar']), 'net' => sebo_alis_para($r['net_tutar']), 'tutar' => fal_para($tutar)] + fal_satir_ek($r);
    }
    ksort($gr);
    $ek = fal_cari_ek($pdo, $b['cari_ref'] ?? null);
    $E = fal_ek_alanlar($b, $c);
    $d = $s['d'];
    $kur = (float)($b['doviz_kuru'] ?? 0);
    $kutular = [
        'Cari' => ['Kodu' => h($d['cari_kod']), 'Cari Ünvanı' => h($d['cari_unvan']), 'Vergi D. / No' => h(fal_birles([$ek['vergi_dairesi'] ?? '', $ek['vtck'] ?? ''], ' / ')),
            'Adres' => h(fal_birles([$ek['adres1'] ?? '', $ek['adres2'] ?? ''], ' ')), 'İl / Ülke' => h(fal_birles([$ek['sehir'] ?? '', $ek['ulke'] ?? ''], ' / ')), 'Açıklama' => nl2br(h($s['aciklama']))],
        'Belge' => ['Belge Tipi' => h($d['fatura_tipi']), 'Tarih' => h(fal_gun($d['tarih'])), 'Vade' => h(fal_gun($d['vade'])), 'Belge No' => h($d['belge_no']),
            'İrsaliye' => h(fal_birles([$b['irsaliye_no'] ?? '', fal_gun($b['irsaliye_tarihi'] ?? '')])), 'Depo' => h($kart('depo', $b['depo_ref'] ?? null)['ad']), 'Şube' => h($d['sube'])],
        'Diğer' => ['Profil' => h($d['e_profil']), 'Tip Kodu' => h($d['e_belgetipi']), 'e-Durum' => h($d['e_durum']), 'İade' => h($d['iade'] !== '' ? 'Evet' : ''),
            'İade Belge No' => h(fal_birles([$b['iade_belge_no'] ?? '', fal_gun($b['iade_belge_tarihi'] ?? '')])), 'Döviz Kuru' => $kur > 0 && $kur !== 1.0 ? h(rtrim(rtrim(number_format($kur, 4, ',', '.'), '0'), ',')) : '', 'Ref' => (string)$ref],
    ];
    $form = ['kod' => $d['cari_kod'], 'cari_ref' => (int)($b['cari_ref'] ?? 0) > 0 ? (string)(int)$b['cari_ref'] : '', 'unvan' => $d['cari_unvan'], 'sube' => $E['sube'], 'seri' => $E['seri'], 'ilce' => $ek['ilce'] ?? null, 'vergi_d' => $ek['vergi_dairesi'] ?? '', 'vergi_no' => $ek['vtck'] ?? '', 'adres1' => $ek['adres1'] ?? '', 'adres2' => $ek['adres2'] ?? '',
        'il' => $ek['sehir'] ?? '', 'aciklama' => $s['aciklama'], 'belge_tipi' => $d['fatura_tipi'], 'profil' => $d['e_profil'], 'tip_kodu' => $d['e_belgetipi'], 'tarih' => fal_gun($d['tarih']), 'vade' => fal_gun($d['vade']),
        'belge_no' => $d['belge_no'], 'irsaliye' => (string)($b['irsaliye_no'] ?? ''), 'irsaliye_t' => fal_gun($b['irsaliye_tarihi'] ?? ''), 'depo' => $kart('depo', $b['depo_ref'] ?? null)['ad'], 'plaka' => $E['plaka'], 'ihracat' => $E['ihracat'], 'bildirim' => $E['bildirim'], 'isyeri' => $E['isyeri'], 'sifat' => $E['sifat'], 'iade' => $d['iade'] !== '',
        'iade_no' => (string)($b['iade_belge_no'] ?? ''), 'iade_t' => fal_gun($b['iade_belge_tarihi'] ?? ''), 'teslim' => $E['teslim'], 'gonderim' => $E['gonderim'], 'kur' => number_format($kur, 4, ',', '.'), 'e_durum' => $d['e_durum']];
    return ['damga' => $damga, 'eski_kayit' => $eskiKayit, 's' => $s, 'cari_ek' => $ek, 'kutular' => $kutular, 'form' => $form, 'nak' => $E, 'satirlar' => $sat, 'gr' => $gr,
        'sol' => ['Parça' => $parca != 0.0 ? fal_miktar($parca, '') : '', 'Miktar' => fal_miktar_toplam($mik), 'İsk 1' => $isk[0] ? fal_para($isk[0]) : '', 'İsk 2' => $isk[1] ? fal_para($isk[1]) : '', 'İsk 3' => $isk[2] ? fal_para($isk[2]) : ''],
        'blok' => ['parca' => $parca != 0.0 ? fal_miktar($parca, '') : '', 'miktar' => fal_miktar_toplam($mik), 'isk1' => fal_para($isk[0]), 'isk2' => fal_para($isk[1]), 'isk3' => fal_para($isk[2]), 'tevkifat' => fal_para((int)$d['kdv_tev'])],
        'sag' => [['Brüt Toplam', (int)$d['brut'], '', false], ['İskonto', (int)$d['indirim'], '', false], ['Rüsum', (int)$d['rusum'], '', false], ['Matrah', (int)$d['matrah'], '', false], ['KDV', (int)$d['kdv'], '', false], ['Tevkifat', $d['kdv_tev'], '', true],
            ['Fatura Toplamı', $d['fatura_toplami'], 'ft-al-t-fatura', false], ['Ödenecek Toplam', $d['odenecek'], 'ft-al-t-ode', false], ...fao_kutular($d)],
        'bozuk' => array_column(array_filter($y['denetim'], static fn(array $x): bool => !$x['ok']), 'ad')];
}

/** Aynadaki faturanın pencere içeriği. */
function fal_detay_ayna(PDO $pdo, int $ref, array $q = []): string
{
    $P = fal_ayna_paket($pdo, $ref);
    $geri = fik('sayfa') . ($q ? '?' . http_build_query(array_diff_key($q, [fik('ref') => 1, 'id' => 1])) : '');
    if ($P === null) return '<section class="ft-detay" id="ftDetay" aria-label="Belge detayı"><div class="ft-detay-bos"><p>Bu fatura bulunamadı.</p><p><a class="btn" href="' . h($geri) . '" data-al-kapat>Listeye dön</a></p></div></section>';
    $s = $P['s']; $d = $s['d']; $iptal = $s['iptal']; $sat = $P['satirlar'];
    $toplam = fal_toplam_html($P['blok'], $P['gr'], $P['sag'], 'TRY', $P['nak'], $sat[0] ?? []);
    $denH = $P['bozuk'] ? '<p class="ft-belge-uyari" role="note"><b>Tutarlılık:</b> ' . count($P['bozuk']) . ' kural tutmuyor (' . h(implode(', ', $P['bozuk'])) . ').</p>' : '';
    $serit = $iptal ? '<div class="ft-iptal-serit" role="note"><b>İptal edildi.</b></div>' : '';
    if ($P['eski_kayit'] && !$iptal && faf_duzenlenir($pdo)) $serit .= '<div class="ft-belge-uyari" role="note">Bu fatura sizin düzeltmenizden sonra değişti; son hâli gösteriliyor. <a href="' . h(faf_url(['sebo' => $ref, 'eski' => '1'], $q)) . '">Düzeltmemi aç</a></div>';
    $serit .= faf_neden_notu($pdo, $iptal);
    return '<section class="ft-detay" id="ftDetay" data-sebo-ref="' . $ref . '" data-tur="' . $s['tur'] . '" data-durum="' . ($iptal ? 'iptal' : 'gecerli') . '" aria-label="Belge detayı"><div class="ft-detay-kart">'
        . '<header class="ft-baslik"><div class="ft-baslik-satir"><h2 class="ft-unvan">' . h($d['belge_no']) . '</h2><span class="ft-baslik-rozet">' . fatura_tur_rozet($s['tur']) . ($iptal ? ' <span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '') . '</span></div></header>'
        . $serit . '<div class="ft-islemler" role="toolbar" aria-label="Belge işlemleri">' . faf_dugmeler($pdo, ['sebo' => $ref], $iptal, $P['damga'], (string)$d['belge_no'], $q) . '<a class="btn" href="fatura_cikti.php?' . h(fal_cikti_ayna($ref)) . '" target="_blank" rel="noopener" data-yazdir>Yazdır</a></div>'
        . '<div class="ft-detay-icerik">' . fal_form_html($P['form'], [['Plasiyer', $d['plasiyer']]]) . fal_satirlar_html($sat, $iptal) . $toplam . $denH . fal_durum_cubugu($d['sube'], $d['kullanici'], fal_zaman($d['zaman']), $d['islem'], count($sat), $d['sayfa'], $d['ref']) . '</div></div></section>';
}

/** Aynadaki faturanın A4 çıktısı (fatura_yazdir_html ile aynı şablon sınıfları). */
function fal_yazdir_ayna(PDO $pdo, int $ref, array $firma): ?string
{
    $P = fal_ayna_paket($pdo, $ref);
    if ($P === null) return null;
    $s = $P['s']; $d = $s['d']; $K = $P['kutular'];
    $sag = '';
    foreach (['Belge no' => h($d['belge_no']), 'Tarih' => $K['Belge']['Tarih'], 'Vade' => $K['Belge']['Vade'], 'İrsaliye' => $K['Belge']['İrsaliye'], 'Depo' => $K['Belge']['Depo'], 'Ref' => h($d['ref'])] as $e => $v) if ($v !== '') $sag .= '<tr><th>' . h($e) . '</th><td>' . $v . '</td></tr>';
    $kol = ['kod' => 'Kod', 'urun' => 'Ürün', 'miktar' => 'Miktar', 'birim' => 'Birim', 'fiyat' => 'B.fiyat', 'isk1' => 'İsk1%', 'isk2' => 'İsk2%', 'isk3' => 'İsk3%', 'rusum' => 'Rüsum', 'kdv_oran' => 'KDV%', 'tutar' => 'Tutar'];
    foreach (['isk1', 'isk2', 'isk3', 'rusum'] as $k) if (!array_filter(array_column($P['satirlar'], $k))) unset($kol[$k]);
    $metin = ['kod', 'urun', 'birim'];
    $th = '<th>Sıra</th>'; $tr = ''; $top = '';
    foreach ($kol as $k => $ad) $th .= '<th' . (in_array($k, $metin, true) ? '' : ' class="ft-sayi"') . '>' . h($ad) . '</th>';
    foreach ($P['satirlar'] as $n => $x) {
        $tr .= '<tr><td>' . ($n + 1) . '</td>';
        foreach ($kol as $k => $ad) $tr .= '<td' . (in_array($k, $metin, true) ? '' : ' class="ft-sayi"') . '>' . h((string)$x[$k]) . ($k === 'urun' && $x['ek'] !== '' ? '<br><small>' . h($x['ek']) . '</small>' : '') . '</td>';
        $tr .= '</tr>';
    }
    foreach ($P['sag'] as [$et, $k, $sinif, $gizle]) if ($k !== null && (!$gizle || $k !== 0)) $top .= '<tr' . ($sinif !== '' ? ' class="fatura-yz-buyuk"' : '') . '><th>' . h($et) . '</th><td class="ft-sayi">' . h(fal_para($k)) . '</td></tr>';
    return '<div class="fatura-yz">' . ($s['iptal'] ? '<div class="fatura-yz-filigran" aria-hidden="true">İPTAL</div><p class="fatura-yz-iptal"><b>İPTAL EDİLDİ</b></p>' : '')
        . '<header class="fatura-yz-ust"><div class="fatura-yz-firma"><b>' . h((string)($firma['unvan'] ?? '')) . '</b><br>' . h((string)($firma['adres'] ?? '')) . '<br>' . h((string)($firma['ilce_il'] ?? ''))
        . (!empty($firma['vergi_no']) ? '<br>' . h((string)($firma['vergi_dairesi'] ?? '')) . ' VD · VKN ' . h((string)$firma['vergi_no']) : '') . '</div>'
        . '<div class="fatura-yz-belge"><div class="fatura-yz-tur">' . ($s['tur'] === fik('tur_iade') ? fik('basim_iade') : fik('basim')) . '</div><table>' . $sag . '</table></div></header>'
        . '<div class="fatura-yz-taraf"><div class="fatura-yz-kutu"><div class="fatura-yz-et">' . ($s['tur'] === fik('tur_iade') ? fik('taraf_iade') : fik('taraf')) . '</div><b>' . h($d['cari_unvan']) . '</b>'
        . implode('', array_map(static fn(string $v): string => $v !== '' ? '<br>' . $v : '', [$K['Cari']['Adres'], $K['Cari']['İl / Ülke'], $K['Cari']['Vergi D. / No']])) . '</div></div>'
        . '<table class="fatura-yz-satir"><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table>'
        . '<div class="fatura-yz-alt-blok"><div class="fatura-yz-not">' . ($s['aciklama'] !== '' ? '<b>Açıklama:</b> ' . nl2br(h($s['aciklama'])) . '<br>' : '') . '<b>Toplam miktar:</b> ' . h($P['sol']['Miktar']) . '</div><table class="fatura-yz-toplam">' . $top . '</table></div>'
        . '<footer class="fatura-yz-alt">Bu çıktı bilgi amaçlıdır, resmî e-belge değildir.</footer></div>';
}

/** Bizim belgenin ikiz blokları (fatura_detay_html $ikiz). @return array{no:string,baslik:string,satirlar:string,toplam:string,alt:string} */
function fal_ikiz(PDO $pdo, array $b, array $kaynakBilgi): array
{
    $h = fak_basliklar($pdo, [(int)$b['id'] => $b]);
    $h = (fik('odeme') !== null ? fao_ekle($pdo, $h) : $h)[(int)$b['id']] ?? null;
    if (fik('sevk')) $b = fal_sevk_miktarlar($pdo, [(int)$b['id'] => $b])[(int)$b['id']];
    $ayna = !empty($h['_kayit']) ? ['satirlar' => $h['_satirlar']] : ($h !== null ? sebo_alis_detay($pdo, (int)$h['sebo_ref'], fik('tur')) : null);
    $kart = $h !== null ? sebo_palet_kart_cozum($pdo, array_merge([$h], $ayna['satirlar'] ?? []), sebo_alis_kart_alanlari()) : [];
    $s = fal_satir_yerel($b, $h, $kart, fal_kullanicilar($pdo, [$b['created_by'] ?? 0, $b['iptal_by'] ?? 0]));
    $d = $s['d']; $pb = $s['pb'];
    // Bağlı belgede parça / üretici / parti aynanın satırından gelir (satır sayısı ve miktarlar aynıysa; değilse gösterilmez).
    $as = $ayna['satirlar'] ?? [];
    $esit = count($as) === count($b['satirlar']);
    foreach ($as as $i => $r) if ($esit && abs((float)$r['miktar'] - $b['satirlar'][$i]['milli'] / 1000) > 0.0005) $esit = false;
    $ad = static function (string $t, mixed $r) use ($kart): string { $k = $kart[$t][(string)(int)($r ?? 0)] ?? null; return $k === null ? '' : (string)($k['ad'] !== '' ? $k['ad'] : $k['kod']); };
    $E = fal_ek_alanlar($h, $kart);
    $ilce = $h !== null ? (fal_cari_ek($pdo, $h['cari_ref'] ?? null)['ilce'] ?? null) : '';
    $sat = []; $mik = []; $parca = 0.0;
    foreach ($b['satirlar'] as $i => $x) {
        $r = $esit ? $as[$i] : [];
        $birim = tr_buyuk((string)$x['birim']);
        $mik[$birim] = ($mik[$birim] ?? 0.0) + $x['milli'] / 1000;
        $parca += (float)($r['adet'] ?? 0);
        $kb = $x['kaynak_satir_id'] !== null ? ($kaynakBilgi[(int)$x['kaynak_satir_id']] ?? null) : null;
        $sat[] = ['urun' => (string)$x['urun_adi'], 'kod' => (string)($x['kart_kod'] ?? ''),
            'uretici' => $m = $ad('cari', $r['mustahsil_ref'] ?? 0),
            'ek' => fal_birles([$x['kart_id'] === null ? 'Kartsız' : '', $kb !== null ? 'Kaynak ' . $kb['belge_no'] . ' · ' . $kb['sira'] : '', $m !== '' && !fik('uretici') ? 'Üretici: ' . $m : '', !empty($x['lot']) && !fik('sevk') ? 'Lot ' . $x['lot'] : '',
                ($m = $ad('ambalaj', $r['kap_ref'] ?? 0)) !== '' ? 'Kap: ' . $m : '', trim((string)($r['marka'] ?? '')) !== '' ? 'Marka: ' . $r['marka'] : '', trim((string)($r['parti_no'] ?? '')) !== '' ? 'Parti ' . $r['parti_no'] : '',
                !empty($x['gtip']) ? 'GTİP ' . $x['gtip'] : '', $x['aciklama'] ?? '', (int)$x['iade_milli'] > 0 ? 'İade edilen ' . fal_miktar($x['iade_milli'] / 1000, $birim) . ' ' . $birim : '']),
            'miktar' => fal_miktar($x['milli'] / 1000, $birim), 'birim' => $birim, 'fiyat' => $x['f4'] !== null ? stok_fiyat_bicim((int)$x['f4']) : '', 'parca' => (float)($r['adet'] ?? 0) != 0.0 ? fal_miktar((float)$r['adet'], '') : '',
            'isk1' => $x['iskonto_bp'] > 0 ? fatura_bp_bicim($x['iskonto_bp']) : '', 'kdv_oran' => $x['kdv_orani'] !== null ? (string)$x['kdv_orani'] : '', 'kdv' => fal_para($x['kdv_tutar_kurus'], $pb),
            'brut' => fal_para(!empty($h['_kayit']) && isset($r['burut_tutar']) ? fal_kurus($r['burut_tutar']) : $x['brut_tutar_kurus'], $pb), 'net' => $x['tutar_kurus'] === null ? '' : fal_para($x['tutar_kurus'] + (int)$x['kdv_tutar_kurus'], $pb), 'tutar' => fal_para($x['tutar_kurus'], $pb)]
            + (fik('sevk') ? ['lot' => (string)($x['lot'] ?? ''), 'brut_kg' => (float)($x['brut_kg'] ?? 0) > 0 ? fal_miktar((float)$x['brut_kg'], 'KG') : '', 'net_kg' => (float)($x['net_kg'] ?? 0) > 0 ? fal_miktar((float)$x['net_kg'], 'KG') : '',
                'kap_adedi' => (int)($x['kap_adedi'] ?? 0) > 0 ? (string)(int)$x['kap_adedi'] : '', 'faturalanan' => fal_miktar(($x['milli'] - $x['kalan_milli']) / 1000, $birim), 'kalan' => fal_miktar($x['kalan_milli'] / 1000, $birim)] : [])
            + (!empty($h['_kayit']) && $r ? fak_satir_ek($r) : []) + ($h === null ? ['kar_orani' => '', 'a_kunye' => '', 's_kunye' => '', 'tev_kod' => ''] : fal_satir_ek($r));
    }
    $t = fatura_belge_toplam($b); $gr = [];
    foreach ($t['kdv_gruplari'] as $o => $g) $gr[(string)$o] = [$g['net'], $g['kdv']];
    $kur = fatura_kur_metin($b['kur'] ?? null);
    $no = fal_fatura_no($b['fatura_no'] ?? '');
    $et = fatura_kesinti_etiketleri($b);
    $teslim = (string)($b['teslim_sekli'] ?? '');
    $kendi = static fn(string $bizde, string $ek): ?string => trim((string)($b[$bizde] ?? '')) !== '' ? (string)$b[$bizde] : $E[$ek];   // bizde yazılıysa o, değilse aynadaki
    $form = ['kod' => $d['cari_kod'], 'unvan' => ['html' => '<a href="cari_kartlari.php?id=' . (int)$b['cari_id'] . '">' . h($d['cari_unvan']) . '</a>'], 'cari_ref' => (int)($h['cari_ref'] ?? 0) > 0 ? (string)(int)$h['cari_ref'] : '', 'sube' => $E['sube'], 'seri' => $E['seri'], 'ilce' => $ilce, 'vergi_d' => (string)($b['cari_vergi_dairesi'] ?? ''), 'vergi_no' => (string)($b['cari_vergi_no'] ?? ''),
        'adres1' => (string)($b['cari_adres'] ?? ''), 'adres2' => '', 'il' => (string)($b['cari_il'] ?? ''), 'aciklama' => $s['aciklama'], 'belge_tipi' => $d['fatura_tipi'], 'profil' => $d['e_profil'], 'tip_kodu' => $d['e_belgetipi'],
        'tarih' => fal_gun($d['tarih']), 'vade' => fal_gun($d['vade']), 'belge_no' => $d['belge_no'], 'irsaliye' => (string)($h['irsaliye_no'] ?? ''), 'irsaliye_t' => fal_gun($h['irsaliye_tarihi'] ?? ''), 'depo' => (string)$b['depo'], 'plaka' => $kendi('plaka', 'plaka'), 'ihracat' => $E['ihracat'], 'bildirim' => $E['bildirim'], 'isyeri' => $E['isyeri'], 'sifat' => $E['sifat'],
        'iade' => $d['iade'] !== '', 'iade_no' => (string)($h['iade_belge_no'] ?? ''), 'iade_t' => fal_gun($h['iade_belge_tarihi'] ?? ''), 'teslim' => $teslim !== '' ? $teslim : $E['teslim'], 'gonderim' => $E['gonderim'], 'kur' => $kur !== '' ? str_replace('.', ',', $kur) : '0,0000', 'e_durum' => $d['e_durum']];
    if (fik('sevk')) $form = ['sevk_adresi' => $d['sevk_adresi'], 'sofor' => $kendi('sofor_adi', 'sofor'), 'brut_kg' => $d['brut_kg'], 'net_kg' => $d['net_kg'], 'kap_adedi' => $d['kap_adedi']] + $form;
    $ek = [[fik_metin('Fatura No'), $no !== $d['belge_no'] ? $no : ''], ['Kayıt No', $d['belge_no'] !== (string)$b['belge_no'] ? (string)$b['belge_no'] : ''], ['Para Birimi', $pb === 'TRY' ? '' : $pb], ['Ödeme Şekli', (string)($b['odeme_sekli'] ?? '')],
        ['Plasiyer', $d['plasiyer']], ['KDV İstisnası', !empty($b['istisna_kod']) ? fal_birles([$b['istisna_kod'], $b['istisna_ad'] ?? ''], ' — ') : '']];
    if (fik('sevk')) array_unshift($ek, ['Fatura Durumu', $d['fatura_durum']], ['Kaynak Sipariş', implode(', ', array_unique(array_filter(array_map(static fn(array $x): string => (string)($kaynakBilgi[(int)($x['kaynak_satir_id'] ?? 0)]['belge_no'] ?? ''), $b['satirlar']))))]);
    $nak = ['teslim_yeri' => $kendi('teslim_yeri', 'teslim_yeri'), 'plaka' => $kendi('plaka', 'plaka'), 'sofor' => $kendi('sofor_adi', 'sofor')] + $E;
    $kisk = [$t['isk'], 0, 0];
    if (!empty($h['_kayit']) && $esit) foreach ([0, 1, 2] as $i) $kisk[$i] = array_sum(array_map(static fn(array $r): int => (int)fal_kurus($r['indirim_tutari' . ($i + 1)] ?? 0), $as));
    $toplam = fal_toplam_html(['parca' => $parca != 0.0 ? fal_miktar($parca, '') : '', 'miktar' => fal_miktar_toplam($mik), 'isk1' => fal_para($kisk[0], $pb), 'isk2' => $kisk[1] ? fal_para($kisk[1], $pb) : '', 'isk3' => $kisk[2] ? fal_para($kisk[2], $pb) : '', 'tevkifat' => fal_para($t['tevkifat'], $pb)] + (fik('sevk') ? ['faturalanan' => $d['faturalanan'], 'kalan' => $d['kalan_miktar']] : []), $gr,
        fik('sevk') ? [['Brüt Toplam', !empty($h['_kayit']) ? (int)$d['brut'] : $t['brut'], '', false], ['İskonto', !empty($h['_kayit']) ? (int)$d['indirim'] : $t['isk'], '', false], ['Matrah', $t['net'], '', false], ['KDV', $t['kdv'], '', false], ['İrsaliye Toplamı', $t['genel'], 'ft-al-t-fatura', false]] :
        [['Brüt Toplam', !empty($h['_kayit']) ? (int)$d['brut'] : $t['brut'], '', false], ['İskonto', !empty($h['_kayit']) ? (int)$d['indirim'] : $t['isk'], '', false], ['Rüsum', (int)$d['rusum'], '', false], ['Matrah', $t['net'], '', false], ['KDV', $t['kdv'], '', false], ['Fatura Toplamı', $t['genel'], 'ft-al-t-fatura', false],
         [(string)($et['tevkifat_etiket'] ?? 'Tevkifat'), $t['tevkifat'], '', true], [(string)($et['stopaj_etiket'] ?? 'GV stopajı'), $t['stopaj'], '', true], [(string)($et['bagkur_etiket'] ?? 'Bağ-Kur'), $t['bagkur'], '', true],
         ['Ödenecek Toplam', $t['cari'], 'ft-al-t-ode', false], ...(fik('odeme') !== null ? fao_kutular($d) : [])], $pb, $nak, $sat[0] ?? []);
    if ($pb !== 'TRY' && $kur !== '') $toplam .= '<p class="ft-ipucu">TL karşılığı: ' . h(cari_tutar_bicim((int)round($t['genel'] * (float)$kur), 'TRY')) . '</p>';
    $iptal = $b['durum'] === 'iptal'; $k1 = ['id' => (int)$b['id']];
    $dz = !$iptal && faf_duzenlenir($pdo) && fak_belge_engel($pdo, $b) === null ? faf_ekle_dugmesi($k1, $sq = fatura_filtre_sorgu(fatura_filtre(fik_sinif()))) . '<a class="btn btn-primary" href="' . h(faf_url($k1, $sq)) . '" data-dz-ac>Düzelt</a>' : '';
    $kaldir = $iptal ? faf_sil_dugmesi($pdo, $k1, true, fak_belge_damga($b, fak_belge_kayitlari($pdo, [$k1['id']])[$k1['id']] ?? null), $d['belge_no']) : '';
    return ['duzelt' => $dz, 'not' => faf_neden_notu($pdo, $iptal, $b), 'kaldir' => $kaldir, 'no' => $d['belge_no'], 'baslik' => fal_form_html($form, $ek), 'satirlar' => fal_satirlar_html($sat, false), 'toplam' => $toplam,
        'alt' => fal_durum_cubugu($d['sube'], $d['kullanici'], fal_zaman($d['zaman']), $d['islem'], count($sat), $d['sayfa'], $d['ref'])];
}

/** Bizim belgenin pencere içeriği (yetki ve depo denetimi çağırandadır). */
function fal_detay_yerel(PDO $pdo, array $b): string
{
    $kb = fatura_kaynak_satir_bilgileri($pdo, array_filter(array_column($b['satirlar'], 'kaynak_satir_id')));
    $durum = function_exists('sebo_sg_durum_html') ? sebo_sg_durum_html($pdo, $b) : '';
    if (str_starts_with($durum, '<p class="sebo-kart-kod">')) $durum = '';   // eşit: belge no, vade, kullanıcı zaten pencerede
    return fatura_detay_html($b, $kb, fal_sade($durum), fal_ikiz($pdo, $b, $kb));
}

// ── Dışa aktarım (fatura_cikti.php) ─────────────────────────────────────────

/** Excel / CSV sütunları: ekrandaki 38 sütun + para birimi ve durum (para birimleri karışmasın diye). */
function fal_disa_kolonlar(): array
{
    return fal_kolonlar() + ['para_birimi' => ['ad' => 'Para Birimi', 'tip' => 'metin'], 'durum' => ['ad' => 'Durum', 'tip' => 'metin']];
}

/** Tek satırın dışa aktarım değeri: tutar kuruş (int|null), tarih Y-m-d, diğerleri metin. */
function fal_disa_deger(array $s, string $k): mixed
{
    return match ($k) {
        'para_birimi' => $s['pb'],
        'durum' => $s['iptal'] ? 'İptal' : 'Geçerli',
        'zaman' => fal_zaman($s['d'][$k]),
        default => $s['d'][$k] ?? '',
    };
}

/** Toplam satırları: [ad, para birimi, adet, matrah, kdv, fatura, ödenecek] (kuruş; alış ve iade ayrı, iptal dahil değil). */
function fal_toplam_satirlari(array $toplamlar): array
{
    $o = [];
    foreach ($toplamlar as $pb => $y) foreach ([fik_sinif() => fik('ad'), 'iade' => fik('iade_ad')] as $k => $ad) if (isset($y[$k])) $o[] = [$ad, (string)$pb, $y[$k]['adet'], $y[$k]['matrah'], $y[$k]['kdv'], $y[$k]['fatura'], $y[$k]['odenecek']];
    return $o;
}

/** Listenin yatay A4 çıktısı: ekrandaki sütunlar; hiçbir satırda değeri olmayan sütun yer kaplamasın diye basılmaz. */
function fal_liste_yazdir_html(array $L, string $suzgec): string
{
    $kol = array_filter(fal_kolonlar(), static function (array $x, string $k) use ($L): bool {
        foreach ($L['satirlar'] as $s) { $v = $s['d'][$k] ?? ''; if ($v !== '' && $v !== null && $v !== 0) return true; }
        return false;
    }, ARRAY_FILTER_USE_BOTH);
    $th = ''; $tr = ''; $tp = '';
    foreach ($kol as $x) $th .= '<th' . (in_array($x['tip'], ['tutar', 'sayi'], true) ? ' class="ft-sayi"' : '') . '>' . h($x['ad']) . '</th>';
    foreach ($L['satirlar'] as $s) {
        $tr .= '<tr' . ($s['iptal'] ? ' class="ft-al-yz-iptal"' : '') . '>';
        foreach ($kol as $k => $x) $tr .= '<td' . (in_array($x['tip'], ['tutar', 'sayi'], true) ? ' class="ft-sayi"' : '') . '>' . h(fal_hucre($s, $k, $x['tip'])) . ($k === 'belge_no' && $s['iptal'] ? ' (İPTAL)' : '') . '</td>';
        $tr .= '</tr>';
    }
    foreach (fal_toplam_satirlari($L['toplamlar']) as [$ad, $pb, $n, $m, $kdv, $fat, $ode]) $tp .= '<p><b>' . h($ad . ' ' . $pb) . '</b> (' . $n . ' belge): matrah ' . h(fal_para($m, $pb)) . ' · KDV ' . h(fal_para($kdv, $pb)) . ' · ' . fik_metin('fatura toplamı') . ' ' . h(fal_para($fat, $pb)) . (fik('sevk') ? '' : ' · ödenecek ' . h(fal_para($ode, $pb))) . '</p>';
    return '<div class="fatura-yz ft-al-yz"><header><b>' . fik('baslik') . '</b> <span>' . h($suzgec) . '</span> <span>T.Kayıt: ' . $L['toplam_satir'] . '</span></header>'
        . '<table class="fatura-yz-satir"><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table>' . $tp . '<footer class="fatura-yz-alt">' . fik_metin('İptal edilen faturalar') . ' toplamlara dahil değildir; para birimleri birbirine eklenmez.</footer></div>';
}

/** Süzgecin okunur özeti (çıktı başlığı). */
function fal_suzgec_metni(array $F): string
{
    [$b, $t] = $F['belge'] !== '' ? ['', ''] : fatura_donem_araligi(fatura_liste_suzgec($F));
    return fal_birles([$b !== '' || $t !== '' ? ($b !== '' ? fal_gun($b) : 'başlangıç') . ' – ' . ($t !== '' ? fal_gun($t) : 'bugün') : 'Tüm tarihler', $F['belge'] !== '' ? 'Belge No ' . $F['belge'] : '',
        $F['tur'] !== '' ? fatura_tur_kisa($F['tur']) : '', $F['ara'] !== '' ? 'Bul: ' . $F['ara'] : '',
        ...array_map(static fn(string $k, array $f): string => fal_kolonlar()[$k]['ad'] . ' ' . FAL_BUL_MOD[$f['mod']] . ($f['metin'] !== '' ? ': ' . $f['metin'] : ''), array_keys($F['kol'] ?? []), array_values($F['kol'] ?? [])), ['gecerli' => 'Geçerli', 'iptal' => 'İptal'][$F['durum']] ?? '', fik('sevk') ? FAL_SEVK_SUZGEC[$F['sd'] ?? ''] ?? '' : '']);
}
