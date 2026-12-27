<?php
// =========================================================
// config/fatura_alis_liste.php — v750: Alış Faturaları'nın ikiz görünümü (1. aşama): tam genişlik tek liste + fatura penceresi.
//   Liste: 26 sütun, süzgeç şeridi (Başlangıç Tarihi · Belge No · Getir), altta seçili satırın Açıklama / Belge Ödemesi şeridi ve T.Kayıt.
//   Pencere: üç kutu başlık, satır tablosu (İsk 1-2-3, Rüsum, KDV, Tevkifat, Brüt / Net), toplamlar, durum çubuğu.
//   İki kaynak TEK listede: bizim belgeler (fatura_belgeler) + köprü aynası (config/fatura_sebo_alis.php). Kaynak ekranda ayrıştırılmaz
//   (kullanıcı kuralı 2026-12-24: "Ref" yazılır, SEBO ayrımı gösterilmez). Bizde açılmış ayna faturası bir kez (bizim belge olarak) görünür.
// SALT OKUNUR: hiçbir tabloya yazmaz. Yalnız alis_faturalari.php ve fatura_cikti.php yükler; diğer fatura sayfaları değişmez.
// Tutarlar kuruş (tam sayı) taşınır; para birimleri ASLA birbirine eklenmez; alış ile iade toplamları ayrı tutulur; iptaller toplama girmez.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/fatura_sebo_alis.php';

const FAL_SAYFA_BOYU = 200;
const FAL_ISLEM_AD = ['EKLE' => 'Eklendi', 'EKLENDI' => 'Eklendi', 'DEGISTI' => 'Değişti', 'DUZELT' => 'Değişti', 'IPTAL' => 'İptal', 'SIL' => 'Silindi'];

/**
 * Liste sütunları (ekran, yazdırma ve Excel aynı sırayı kullanır). tel: telefonda kartta görünür.
 * @return array<string,array{ad:string,tip:string,tel?:bool,sinif?:string}> tip: metin|tarih|zaman|tutar|sayi
 */
function fal_kolonlar(): array
{
    return [
        'tarih' => ['ad' => 'Tarih', 'tip' => 'tarih', 'tel' => true],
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
        'belge_odemesi' => ['ad' => 'Belge Ödemesi', 'tip' => 'tutar'],
        'e_profil' => ['ad' => 'e-Profil', 'tip' => 'metin'],
        'e_belgetipi' => ['ad' => 'e-Belge Tipi', 'tip' => 'metin'],
        'ref' => ['ad' => 'Ref', 'tip' => 'sayi'],
        'vade' => ['ad' => 'Vade', 'tip' => 'tarih'],
        'sube' => ['ad' => 'Şube', 'tip' => 'metin'],
        'islem' => ['ad' => 'İşlem', 'tip' => 'metin'],
        'kullanici' => ['ad' => 'Kullanıcı', 'tip' => 'metin'],
        'zaman' => ['ad' => 'İşlem Zamanı', 'tip' => 'zaman'],
    ];
}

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

// ── Veri ────────────────────────────────────────────────────────────────────

/** Köprü bağ tablosu okunabilir mi (ayna bu kullanıcıya açık + bağ kurulu)? */
function fal_bag_var(PDO $pdo): bool
{
    return fsa_kullanilir($pdo) && function_exists('stok_giris_sebo_bag_hazir') && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_alis_fatura_bag');
}

/** Bizim belgelerin aynadaki karşılıkları. @return array<int,array<string,mixed>> belge id → ayna başlığı */
function fal_bagli_aynalar(PDO $pdo, array $idler): array
{
    if (!$idler || !fal_bag_var($pdo)) return [];
    $o = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $idler))), 500) as $g) {
        $st = $pdo->prepare('SELECT g.fis_id AS yerel_id, h.* FROM sebo_alis_fatura_bag g JOIN sebo_alis_faturalari h ON h.sebo_ref = g.sebo_ref WHERE g.fis_id IN (' . implode(',', array_fill(0, count($g), '?')) . ')');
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
 * @return array{satirlar:list<array<string,mixed>>,toplam_satir:int,sayfa:int,sayfa_say:int,tur_say:array<string,int>,toplamlar:array<string,array<string,array{adet:int,matrah:int,kdv:int,fatura:int,odenecek:int}>>}
 */
function fal_liste(PDO $pdo, array $f, int $sayfa = 1, int $boy = FAL_SAYFA_BOYU): array
{
    $ayna = fsa_kullanilir($pdo);
    $bagli = fal_bag_var($pdo);
    $anahtar = [];
    $turSay = array_fill_keys(fatura_sinif_turleri('alis'), 0);

    $K = fatura_liste_kosul('alis', $f);
    $bagKol = $bagli ? ', h.belge_no AS ayna_no' : ', NULL AS ayna_no';
    $bagJoin = $bagli ? ' LEFT JOIN sebo_alis_fatura_bag g ON g.fis_id = b.id LEFT JOIN sebo_alis_faturalari h ON h.sebo_ref = g.sebo_ref' : '';
    $st = $pdo->prepare("SELECT b.id, b.tur, b.tarih, b.durum, b.para_birimi, b.net_toplam, b.kdv_toplam, b.genel_toplam, b.cari_tutar$bagKol FROM fatura_belgeler b$bagJoin WHERE {$K['where']}");
    $st->execute($K['p']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $anahtar[(int)$r['id'] . 'y'] = ['kaynak' => 'yerel', 'id' => (int)$r['id'], 'gun' => substr((string)$r['tarih'], 0, 10), 'no' => $r['ayna_no'] === null ? PHP_INT_MAX : (int)$r['ayna_no'],
            'iade' => $r['tur'] === 'alis_iade', 'iptal' => $r['durum'] === 'iptal', 'pb' => (string)$r['para_birimi'],
            't' => [cari_kurus($r['net_toplam']), cari_kurus($r['kdv_toplam']), cari_kurus($r['genel_toplam']), cari_kurus($r['cari_tutar'])]];
    }
    $KT = fatura_liste_kosul('alis', ['tur' => ''] + $f);
    $st = $pdo->prepare("SELECT b.tur, COUNT(*) FROM fatura_belgeler b WHERE {$KT['where']} GROUP BY b.tur");
    $st->execute($KT['p']);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $n]) $turSay[(string)$t] = (int)$n;
    if ($ayna) {
        foreach (fsa_anahtarlar($pdo, $f) as $r) {
            $anahtar[(int)$r['sebo_ref'] . 'a'] = ['kaynak' => 'ayna', 'id' => (int)$r['sebo_ref'], 'gun' => substr((string)$r['tarih'], 0, 10), 'no' => (int)$r['belge_no'],
                'iade' => (int)$r['iade'] === 1, 'iptal' => (int)$r['iptal'] === 1, 'pb' => 'TRY',
                't' => [(int)fal_kurus($r['matrah_toplami']), (int)fal_kurus($r['kdv_toplami']), (int)fal_kurus($r['fatura_toplami']), (int)fal_kurus($r['belge_toplami'] ?? $r['fatura_toplami'])]];
        }
        foreach (fsa_tur_say($pdo, $f) as $t => $n) $turSay[$t] += $n;
    }
    $anahtar = array_values($anahtar);
    usort($anahtar, static fn(array $a, array $b): int => [$b['gun'], $b['no'], $b['id']] <=> [$a['gun'], $a['no'], $a['id']]);

    $top = [];
    foreach ($anahtar as $a) {
        if ($a['iptal']) continue;
        $y = $a['iade'] ? 'iade' : 'alis';
        $x = $top[$a['pb']][$y] ?? ['adet' => 0, 'matrah' => 0, 'kdv' => 0, 'fatura' => 0, 'odenecek' => 0];
        $top[$a['pb']][$y] = ['adet' => $x['adet'] + 1, 'matrah' => $x['matrah'] + $a['t'][0], 'kdv' => $x['kdv'] + $a['t'][1], 'fatura' => $x['fatura'] + $a['t'][2], 'odenecek' => $x['odenecek'] + $a['t'][3]];
    }
    $n = count($anahtar);
    $sayfaSay = $boy > 0 ? max(1, (int)ceil($n / $boy)) : 1;
    $sayfa = max(1, min($sayfa, $sayfaSay));
    $dilim = $boy > 0 ? array_slice($anahtar, ($sayfa - 1) * $boy, $boy) : $anahtar;
    return ['satirlar' => fal_satirlar($pdo, $dilim), 'toplam_satir' => $n, 'sayfa' => $sayfa, 'sayfa_say' => $sayfaSay, 'tur_say' => $turSay, 'toplamlar' => $top];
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
    $bag = fal_bagli_aynalar($pdo, $yid);
    $ayna = $aid ? fsa_satirlar($pdo, $aid) : [];
    $kart = $bag || $ayna ? sebo_palet_kart_cozum($pdo, [...array_values($bag), ...array_values($ayna)], sebo_alis_kart_alanlari()) : [];
    $kul = fal_kullanicilar($pdo, [...array_column($yerel, 'created_by'), ...array_column($yerel, 'iptal_by')]);
    $rozet = [];
    if ($yid && function_exists('sebo_sg_rozetler')) {
        $al = array_values(array_filter($yid, static fn(int $i): bool => ($yerel[$i]['tur'] ?? '') === 'alis'));
        foreach (array_chunk($al, 500) as $g) $rozet += sebo_sg_rozetler($pdo, 'alis', $g);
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
        'ref' => (string)(int)$h['sebo_ref'], 'vade' => substr((string)($h['vade'] ?? ''), 0, 10), 'sube' => $sube !== null ? (string)($sube['ad'] !== '' ? $sube['ad'] : $sube['kod']) : '',
        'islem' => fal_islem($h['user_act'] ?? ''), 'kullanici' => trim((string)($h['user_name'] ?? '')), 'zaman' => (string)($h['user_time'] ?? ''),
        'rusum' => fal_kurus($h['rusum_toplami'] ?? null), 'belge_odemesi' => fal_kurus($h['ilk_tahsilat'] ?? null),
    ];
}

function fal_satir_ayna(array $h, array $kart): array
{
    $c = $kart['cari'][(string)(int)($h['cari_ref'] ?? 0)] ?? null;
    $k = static fn(string $a): ?int => fal_kurus($h[$a] ?? null);
    return ['kaynak' => 'ayna', 'id' => (int)$h['sebo_ref'], 'tur' => fsa_tur($h), 'iptal' => (int)$h['iptal'] === 1, 'pb' => 'TRY', 'aciklama' => trim((string)($h['aciklama'] ?? '')), 'rozet' => '', 'uyari' => '',
        'd' => ['tarih' => substr((string)$h['tarih'], 0, 10), 'iade' => (int)$h['iade'] === 1 ? 'İade' : '', 'cari_kod' => (string)($c['kod'] ?? ''), 'cari_unvan' => fsa_cari_ad($kart, $h['cari_ref'] ?? null),
            'fatura_toplami' => $k('fatura_toplami'), 'odenecek' => $k('belge_toplami') ?? $k('fatura_toplami'), 'brut' => $k('burut_toplam'), 'indirim' => $k('indirim_toplami'), 'matrah' => $k('matrah_toplami'),
            'kdv' => $k('kdv_toplami'), 'kdv_tev' => $k('kdv_tev_toplami'), 'net' => $k('net_toplam')] + fal_ayna_alanlari($h, $kart)];
}

function fal_satir_yerel(array $b, ?array $h, array $kart, array $kul, string $rozet = ''): array
{
    $iptal = $b['durum'] === 'iptal';
    $k = static fn(string $a): int => cari_kurus($b[$a] ?? 0);
    $by = (int)(($iptal ? $b['iptal_by'] ?? 0 : 0) ?: ($b['created_by'] ?? 0));
    $d = ['tarih' => substr((string)$b['tarih'], 0, 10), 'iade' => $b['tur'] === 'alis_iade' ? 'İade' : '', 'cari_kod' => (string)$b['cari_kod'], 'cari_unvan' => (string)$b['cari_unvan'],
        'fatura_toplami' => $k('genel_toplam'), 'odenecek' => $k('cari_tutar'), 'brut' => $k('brut_toplam'), 'indirim' => $k('iskonto_toplam'), 'matrah' => $k('net_toplam'),
        'kdv' => $k('kdv_toplam'), 'kdv_tev' => $k('tevkifat_tutar'), 'net' => $k('genel_toplam')];
    $kendi = ['belge_no' => (string)$b['belge_no'], 'sayfa' => '', 'fatura_tipi' => $b['tur'] === 'alis_mustahsil' ? 'MÜSTAHSİL' : '', 'e_durum' => '', 'e_profil' => '', 'e_belgetipi' => '', 'ref' => '',
        'vade' => substr((string)($b['vade_tarihi'] ?? ''), 0, 10), 'sube' => (string)$b['depo'], 'islem' => $iptal ? 'İptal' : 'Eklendi', 'kullanici' => $kul[$by] ?? '',
        'zaman' => (string)($iptal ? $b['iptal_at'] : $b['created_at']), 'rusum' => 0, 'belge_odemesi' => 0];
    if ($h !== null) foreach (fal_ayna_alanlari($h, $kart) as $a => $v) if ($v !== '' && $v !== null) $kendi[$a] = $v;
    return ['kaynak' => 'yerel', 'id' => (int)$b['id'], 'tur' => (string)$b['tur'], 'iptal' => $iptal, 'pb' => (string)$b['para_birimi'], 'aciklama' => trim((string)($b['aciklama'] ?? '')),
        'rozet' => $rozet, 'uyari' => !$iptal ? trim((string)($b['uyari'] ?? '')) : '', 'd' => $d + $kendi];
}

/** Satırın penceresinin adresi (süzgeç korunur). */
function fal_url(array $s, array $q = []): string
{
    return 'alis_faturalari.php?' . http_build_query([$s['kaynak'] === 'yerel' ? 'id' : 'sebo' => $s['id']] + $q);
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

function fal_satir_html(array $s, array $q, bool $secili): string
{
    $url = fal_url($s, $q);
    $o = '<tr data-al-satir data-url="' . h($url) . '" data-tur="' . h($s['tur']) . '" data-durum="' . ($s['iptal'] ? 'iptal' : 'gecerli') . '"' . ($s['kaynak'] === 'yerel' ? ' data-id="' . $s['id'] . '"' : ' data-sebo-ref="' . $s['id'] . '"')
        . ' data-aciklama="' . h($s['aciklama']) . '" data-odeme="' . h(fal_hucre($s, 'belge_odemesi', 'tutar')) . '"' . ($s['iptal'] ? ' class="ft-al-iptal"' : '') . ' aria-selected="' . ($secili ? 'true' : 'false') . '">';
    foreach (fal_kolonlar() as $k => $x) {
        $v = h(fal_hucre($s, $k, $x['tip']));
        $sinif = trim(($x['sinif'] ?? '') . (in_array($x['tip'], ['tutar', 'sayi'], true) ? ' ft-sayi' : '') . ' ft-al-' . str_replace('_', '-', $k) . (empty($x['tel']) ? ' ft-al-genis' : ''));
        if ($k === 'belge_no') {
            $v = '<a href="' . h($url) . '">' . $v . '</a>' . ($s['iptal'] ? ' <span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '')
                . ($s['rozet'] !== '' ? ' <span class="ft-rozet ft-rozet--uyari">' . h($s['rozet']) . '</span>' : '') . ($s['uyari'] !== '' ? ' <span class="ft-rozet ft-rozet--uyari" title="' . h($s['uyari']) . '">Eksi stok</span>' : '');
        } elseif ($k === 'iade' && $v !== '') {
            $v = '<span class="ft-rozet ft-rozet--iade">' . $v . '</span>';
        }
        // Telefonda Ödenecek yalnız fatura toplamından farklıysa gösterilir.
        if ($k === 'odenecek' && $s['d']['odenecek'] === $s['d']['fatura_toplami']) $sinif .= ' ft-al-genis';
        $o .= '<td class="' . $sinif . '" data-label="' . h($x['ad']) . '"' . ($k === 'cari_unvan' ? ' title="' . $v . '"' : '') . '>' . $v . '</td>';
    }
    return $o . '</tr>';
}

/** Tür çipleri + düğmeler. Süzgeç kendi satırında DURMAZ (kullanıcı 27.12.2026: "bu satırı da kaldır"); "Süz" düğmesine basınca açılır panel. */
function fal_suzgec_html(array $F, array $turSay, array $cariler): string
{
    $sayfa = 'alis_faturalari.php';
    [$bas, $bit] = fatura_donem_araligi(fatura_liste_suzgec($F));
    $opt = static function (array $l, string $sec): string { $o = ''; foreach ($l as $v => $ad) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === $sec ? ' selected' : '') . '>' . h($ad) . '</option>'; return $o; };
    $cm = $F['cari_ara'];
    foreach ($cariler as $c) if ($c['id'] === $F['cari']) $cm = $c['kod'] . ' — ' . $c['unvan'];
    $cip = '<a class="ft-cip" href="' . h($sayfa . '?' . http_build_query(fatura_filtre_sorgu($F, ['tur' => '']))) . '"' . ($F['tur'] === '' ? ' aria-current="true"' : '') . '>Tümü <span class="ft-cip-say">' . array_sum($turSay) . '</span></a>';
    foreach (fatura_sinif_turleri('alis') as $t) $cip .= '<a class="ft-cip" href="' . h($sayfa . '?' . http_build_query(fatura_filtre_sorgu($F, ['tur' => $t]))) . '"' . ($F['tur'] === $t ? ' aria-current="true"' : '') . '>' . h(fatura_tur_kisa($t)) . ' <span class="ft-cip-say">' . (int)($turSay[$t] ?? 0) . '</span></a>';
    $etkin = count(array_diff_key(fatura_filtre_sorgu($F), ['tur' => 1]));
    $form = '<form method="get" action="' . $sayfa . '" class="ft-al-suzgec" role="search" aria-label="Alış faturası süzgeci">'
        . ($F['tur'] !== '' ? '<input type="hidden" name="tur" value="' . h($F['tur']) . '">' : '')
        . '<label class="ft-al-alan"><span>Başlangıç Tarihi</span><input type="date" name="bas" value="' . h($bas) . '"></label>'
        . '<label class="ft-al-alan"><span>Bitiş Tarihi</span><input type="date" name="bit" value="' . h($bit) . '"></label>'
        . '<label class="ft-al-alan ft-al-alan--no"><span>Belge No</span><input type="text" name="belge" value="' . h($F['belge']) . '" maxlength="60" autocomplete="off" enterkeyhint="search"></label>'
        . '<label class="ft-al-alan ft-al-alan--bul"><span>Bul</span><input type="search" id="ftArama" name="ara" value="' . h($F['ara']) . '" maxlength="100" placeholder="Cari, ürün, belge no" autocomplete="off"></label>'
        . '<label class="ft-al-alan ft-al-alan--bul"><span>Cari</span><input type="hidden" name="cari" value="' . ($F['cari'] > 0 ? (int)$F['cari'] : '') . '"><input type="search" name="cari_ara" list="ftCariListe" value="' . h($cm) . '" autocomplete="off" data-ft-cari-suz></label>'
        . '<label class="ft-al-alan"><span>Durum</span><select name="durum" data-oto-gonder>' . $opt(['tumu' => 'Tümü', 'gecerli' => 'Geçerli', 'iptal' => 'İptal'], $F['durum']) . '</select></label>'
        . '<button type="submit" class="ft-al-getir">Getir</button>'
        . ($etkin > 0 ? '<a class="ft-al-temizle" href="' . $sayfa . ($F['tur'] !== '' ? '?tur=' . h($F['tur']) : '') . '">Temizle</a>' : '') . '</form>';
    return '<div class="ft-al-arac"><div class="ft-cipler" role="group" aria-label="Belge türü">' . $cip . '</div><div class="ft-al-dugmeler">'
        . '<details class="ft-al-suz" id="ftAlSuz"><summary class="btn' . ($etkin > 0 ? ' ft-al-suz--etkin' : '') . '">Süz' . ($etkin > 0 ? ' (' . $etkin . ')' : '') . '</summary>' . $form . '</details>'
        . (fatura_can('create') ? '<a class="btn btn-primary" href="' . $sayfa . '?yeni=1' . ($F['tur'] !== '' ? '&amp;tur=' . h($F['tur']) : '') . '" data-yeni-belge>+ Yeni Alış Faturası</a>' : '') . '</div></div>';
}

/** Buraya alınamayan faturalar (yalnız depo kısıtı olmayan kullanıcıya). */
function fal_bekleyen_html(PDO $pdo): string
{
    if (!function_exists('sebo_sg_bekleyenler') || !fatura_sebo_depo_serbest()) return '';
    try { $l = sebo_sg_bekleyenler($pdo, 'alis_fatura'); } catch (Throwable $e) { error_log('[fatura_alis_liste] bekleyen: ' . $e->getMessage()); return ''; }
    if (!$l) return '';
    $o = '';
    foreach ($l as $r) $o .= '<li><b>' . (int)$r['belge_no'] . '</b> · ' . h(fal_gun($r['tarih'])) . ' · ' . h($r['ozet']) . '<small>' . h(fal_sade((string)$r['neden'])) . '</small></li>';
    return '<details class="ft-sebo-bekleyen"><summary>Kartı eşleşmediği için açılamayan fatura: ' . count($l) . '</summary><p>Kartlar <a href="sebo_esleme.php">eşleme sayfasında</a> eşlenince kendiliğinden gelir.</p><ul>' . $o . '</ul></details>';
}

/** Tek liste bölümü. $acik: penceresi açık satır (['id'=>N] ya da ['sebo'=>REF]). */
function fal_liste_html(PDO $pdo, array $F, array $cariler, array $acik = []): string
{
    $L = fal_liste($pdo, fatura_liste_suzgec($F), max(1, (int)($_GET['s'] ?? 1)));
    $q = fatura_filtre_sorgu($F, ['s' => $L['sayfa'] > 1 ? (string)$L['sayfa'] : '']);
    $th = '';
    foreach (fal_kolonlar() as $x) $th .= '<th scope="col"' . (in_array($x['tip'], ['tutar', 'sayi'], true) ? ' class="ft-sayi"' : '') . '>' . h($x['ad']) . '</th>';
    $tr = '';
    foreach ($L['satirlar'] as $s) $tr .= fal_satir_html($s, $q, ($acik[$s['kaynak'] === 'yerel' ? 'id' : 'sebo'] ?? 0) === $s['id']);
    $filtreli = fatura_filtre_sorgu($F) !== [];
    $bos = $tr !== '' ? '' : ($filtreli ? '<p class="ft-liste-bos" id="ftSonucYok">Eşleşen belge yok. <a href="alis_faturalari.php">Filtreleri temizle</a></p>'
        : '<div id="ftSonucYok">' . fatura_bos(fatura_sinif_metin('alis')['bos'], 'İlk belgeyi oluşturun; kayıtta cari dekontu ve (varsa) stok fişi otomatik yazılır.',
            fatura_can('create') ? '<a class="btn btn-primary" href="alis_faturalari.php?yeni=1">' . h(fatura_sinif_metin('alis')['yeni']) . '</a>' : '') . '</div>');
    $pbs = '';
    foreach ($L['toplamlar'] as $pb => $yonler) foreach (['alis' => 'Alış', 'iade' => 'İade'] as $y => $ad) if (isset($yonler[$y])) {
        $x = $yonler[$y];
        $pbs .= '<span class="ft-pb"><b>' . $ad . ' ' . h((string)$pb) . '</b> ' . h(cari_tutar_bicim($x['fatura'], (string)$pb, false)) . ($x['odenecek'] !== $x['fatura'] ? ' · ödenecek ' . h(cari_tutar_bicim($x['odenecek'], (string)$pb, false)) : '') . ' <small>(' . $x['adet'] . ')</small></span>';
    }
    $sayfalar = '';
    if ($L['sayfa_say'] > 1) {
        $say = static fn(int $s, string $et, bool $var): string => $var ? '<a class="btn btn-sm" href="' . h('alis_faturalari.php?' . http_build_query(fatura_filtre_sorgu($F, ['s' => $s > 1 ? (string)$s : '']))) . '">' . $et . '</a>' : '<span class="btn btn-sm" aria-disabled="true">' . $et . '</span>';
        $sayfalar = '<nav class="ft-al-sayfalar" aria-label="Sayfalar">' . $say($L['sayfa'] - 1, '&#8249; Önceki', $L['sayfa'] > 1) . '<span>' . $L['sayfa'] . ' / ' . $L['sayfa_say'] . '</span>' . $say($L['sayfa'] + 1, 'Sonraki &#8250;', $L['sayfa'] < $L['sayfa_say']) . '</nav>';
    }
    $disa = '';
    if (function_exists('can') && can('reports.export')) {
        $u = static fn(string $b): string => h('fatura_cikti.php?' . http_build_query(fatura_filtre_sorgu($F, ['sinif' => 'alis', 'bicim' => $b])));
        $disa = '<span class="ft-disa"><a href="' . $u('liste') . '" target="_blank" rel="noopener">Yazdır</a> · <a href="' . $u('xlsx') . '">XLSX</a> · <a href="' . $u('csv') . '">CSV</a></span>';
    }
    return '<div class="ft-al" id="ftListeKol">' . fal_suzgec_html($F, $L['tur_say'], $cariler) . fal_bekleyen_html($pdo)
        . '<div class="table-wrap ft-al-kaydir" tabindex="0" role="region" aria-label="Alış faturaları listesi"' . ($tr === '' ? ' hidden' : '') . '><table class="data-table tablo-kart ft-al-tablo" id="ftAlListe"><caption class="ft-sr">Alış faturaları; satıra tıklayınca fatura açılır</caption><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table></div>'
        . $bos
        . '<div class="ft-al-serit" id="ftAlSerit" aria-live="polite"><span><b>Açıklama</b> <span data-al-aciklama>—</span></span><span><b>Belge Ödemesi</b> <span data-al-odeme>—</span></span></div>'
        . '<div class="ft-al-alt"><span id="ftSayi"><b>T.Kayıt:</b> ' . $L['toplam_satir'] . '</span><span id="ftToplamPb">' . $pbs . '</span>' . $sayfalar . $disa . '</div></div>';
}

/** Fatura penceresi. $detay: ft-detay bölümü (boşsa pencere kapalı çizilir; istemci ?parca=detay ile doldurur). */
function fal_pencere_html(string $detay, array $F): string
{
    $geri = 'alis_faturalari.php';
    $q = fatura_filtre_sorgu($F, ['s' => (int)($_GET['s'] ?? 1) > 1 ? (string)(int)$_GET['s'] : '']);
    if ($q) $geri .= '?' . http_build_query($q);
    return '<div class="pm-overlay ft-al-ortu" id="ftAlPencere"' . ($detay === '' ? ' hidden' : '') . '><div class="pm-dialog ft-al-pencere" role="dialog" aria-modal="true" aria-labelledby="ftAlBaslik" tabindex="-1">'
        . '<div class="pm-header"><h2 class="pm-title" id="ftAlBaslik">Alış Faturası</h2><a class="pm-close" href="' . h($geri) . '" data-al-kapat aria-label="Kapat">&#10005;</a></div>'
        . '<div class="pm-body" data-al-govde>' . $detay . '</div></div></div>';
}

// ── Pencere içeriği (iki kaynak aynı bloklar) ───────────────────────────────

/** Başlık kutuları. $kutular: başlık → [etiket => güvenli HTML] (boş değer çizilmez). */
function fal_kutular_html(array $kutular): string
{
    $o = '';
    foreach ($kutular as $ad => $alanlar) {
        $dl = '';
        foreach ($alanlar as $et => $v) if (trim((string)$v) !== '') $dl .= '<div><dt>' . h($et) . '</dt><dd>' . $v . '</dd></div>';
        if ($dl !== '') $o .= '<section class="ft-al-kutu" aria-label="' . h($ad) . '"><dl>' . $dl . '</dl></section>';
    }
    return '<div class="ft-al-kutular">' . $o . '</div>';
}

/** @param list<array<string,mixed>> $satirlar anahtarlar: urun, ek, kod + aşağıdaki sütunlar (biçimlenmiş metin; boş = boş hücre) */
function fal_satirlar_html(array $satirlar, bool $iptal): string
{
    if (!$satirlar) return '<h3 class="ft-bolum-baslik">Satırlar <small>0</small></h3><p class="ft-ipucu">' . ($iptal ? 'İptal edilen faturanın satırları tutulmuyor.' : 'Satır yok.') . '</p>';
    $kol = ['urun' => 'Ürün', 'miktar' => 'Miktar', 'birim' => 'Birim', 'fiyat' => 'Fiyat', 'parca' => 'Parça', 'isk1' => 'İsk 1 %', 'isk2' => 'İsk 2 %', 'isk3' => 'İsk 3 %', 'rusum' => 'Rüsum', 'kdv_oran' => 'KDV %', 'kdv' => 'KDV Tutarı',
        'tevkifat' => 'Tevkifat', 'brut' => 'Brüt Tutar', 'net' => 'Net Tutar', 'tutar' => 'Tutar (KDV hariç)', 'kod' => 'Ürün Kodu'];
    $th = ''; $tr = '';
    foreach ($kol as $k => $ad) $th .= '<th scope="col"' . (in_array($k, ['urun', 'birim', 'kod'], true) ? '' : ' class="ft-sayi"') . '>' . h($ad) . '</th>';
    foreach ($satirlar as $s) {
        $tr .= '<tr>';
        foreach ($kol as $k => $ad) {
            $v = h((string)($s[$k] ?? ''));
            if ($k === 'urun') $v .= ($s['ek'] ?? '') !== '' ? '<small class="ft-ipucu">' . h((string)$s['ek']) . '</small>' : '';
            $tr .= '<td class="ft-al-h-' . $k . (in_array($k, ['urun', 'birim', 'kod'], true) ? '' : ' ft-sayi') . '" data-label="' . h($ad) . '">' . $v . '</td>';
        }
        $tr .= '</tr>';
    }
    return '<h3 class="ft-bolum-baslik">Satırlar <small>' . count($satirlar) . '</small></h3><div class="table-wrap ft-al-satirlar"><table class="data-table tablo-kart ft-al-dtablo"><caption class="ft-sr">Fatura satırları</caption><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table></div>';
}

/**
 * Toplamlar: solda parça / miktar ve iskonto dökümü + KDV kırılımı, sağda belge toplamları.
 * $sol: [etiket => metin]; $gr: KDV oranı → [matrah, kdv] kuruş; $sag: list<[etiket, kuruş|null, sınıf, sıfırsa gizle]>.
 */
function fal_toplam_html(array $sol, array $gr, array $sag, string $pb): string
{
    $s = '';
    foreach ($sol as $et => $v) if ($v !== '') $s .= '<div><dt>' . h($et) . '</dt><dd>' . h($v) . '</dd></div>';
    foreach ($gr as $oran => [$m, $k]) $s .= '<div data-kdv-grup="' . h((string)$oran) . '"><dt>KDV %' . h((string)$oran) . '</dt><dd>' . h(fal_para($k, $pb)) . ' <small>matrah ' . h(fal_para($m, $pb)) . '</small></dd></div>';
    $d = '';
    foreach ($sag as [$et, $k, $sinif, $gizle]) if ($k !== null && (!$gizle || $k !== 0)) $d .= '<div' . ($sinif !== '' ? ' class="' . $sinif . '"' : '') . '><dt>' . h($et) . '</dt><dd>' . h(fal_para($k, $pb)) . '</dd></div>';
    return '<section class="ft-al-toplam" aria-label="Toplamlar"><dl class="ft-al-tsol">' . $s . '</dl><dl class="ft-al-tsag">' . $d . '</dl></section>';
}

function fal_durum_cubugu(string $sube, string $kullanici, string $zaman, string $islem, int $satir, string $sayfa): string
{
    $o = array_filter([$sube !== '' ? '<span>Şube: ' . h($sube) . '</span>' : '', trim($kullanici . $zaman . $islem) !== '' ? '<span>' . h(trim(($kullanici !== '' ? '(' . $kullanici . ') ' : '') . $zaman . ' ' . $islem)) . '</span>' : '',
        '<span>Satır / Sayfa: (' . $satir . ') (' . h($sayfa !== '' ? $sayfa : '1') . ')</span>']);
    return '<footer class="ft-al-durum">' . implode('', $o) . '</footer>';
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
    $y = sebo_alis_detay($pdo, $ref, 'alis');
    if ($y === null || (int)($y['baslik']['silindi'] ?? 0) === 1) return null;   // silinen fatura listede de pencerede de yok
    $b = $y['baslik'];
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar']), sebo_alis_kart_alanlari());
    $s = fal_satir_ayna($b, $c);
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
            'ek' => fal_birles([(int)($r['mustahsil_ref'] ?? 0) > 0 ? 'Üretici: ' . $kart('cari', $r['mustahsil_ref'])['ad'] : '', (int)($r['kap_ref'] ?? 0) > 0 ? 'Kap: ' . $kart('ambalaj', $r['kap_ref'])['ad'] : '',
                trim((string)($r['marka'] ?? '')) !== '' ? 'Marka: ' . $r['marka'] : '', trim((string)($r['parti_no'] ?? '')) !== '' ? 'Parti ' . $r['parti_no'] : '', $r['aciklama'] ?? '']),
            'miktar' => $r['miktar'] === null ? '' : fal_miktar((float)$r['miktar'], $birim), 'birim' => $birim,
            'fiyat' => $r['fiyat'] === null || $r['fiyat'] === '' ? '' : rtrim(rtrim(number_format((float)$r['fiyat'], 4, ',', '.'), '0'), ','),
            'parca' => $sifirsiz($r['adet'] ?? null, static fn($v): string => fal_miktar((float)$v, '')),
            'isk1' => $sifirsiz($r['indirim_orani1'] ?? null, 'sebo_alis_oran'), 'isk2' => $sifirsiz($r['indirim_orani2'] ?? null, 'sebo_alis_oran'), 'isk3' => $sifirsiz($r['indirim_orani3'] ?? null, 'sebo_alis_oran'),
            'rusum' => $sifirsiz($r['rusum_tutari'] ?? null, 'sebo_alis_para'), 'kdv_oran' => $oran, 'kdv' => sebo_alis_para($r['kdv_tutari']), 'tevkifat' => $sifirsiz($r['kdv_tev_tutari'] ?? null, 'sebo_alis_para'),
            'brut' => sebo_alis_para($r['burut_tutar']), 'net' => sebo_alis_para($r['net_tutar']), 'tutar' => fal_para($tutar)];
    }
    ksort($gr);
    $ek = fal_cari_ek($pdo, $b['cari_ref'] ?? null);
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
    return ['s' => $s, 'cari_ek' => $ek, 'kutular' => $kutular, 'satirlar' => $sat, 'gr' => $gr,
        'sol' => ['Parça' => $parca != 0.0 ? fal_miktar($parca, '') : '', 'Miktar' => fal_miktar_toplam($mik), 'İsk 1' => $isk[0] ? fal_para($isk[0]) : '', 'İsk 2' => $isk[1] ? fal_para($isk[1]) : '', 'İsk 3' => $isk[2] ? fal_para($isk[2]) : ''],
        'sag' => [['Brüt Toplam', $d['brut'], '', false], ['İskonto', $d['indirim'], '', false], ['Rüsum', $d['rusum'], '', false], ['Matrah', $d['matrah'], '', false], ['KDV', $d['kdv'], '', false], ['Tevkifat', $d['kdv_tev'], '', true],
            ['Fatura Toplamı', $d['fatura_toplami'], 'ft-al-t-fatura', false], ['Ödenecek Toplam', $d['odenecek'], 'ft-al-t-ode', false], ['Belge Ödemesi', $d['belge_odemesi'], '', true]],
        'bozuk' => array_column(array_filter($y['denetim'], static fn(array $x): bool => !$x['ok']), 'ad')];
}

/** Aynadaki faturanın pencere içeriği. */
function fal_detay_ayna(PDO $pdo, int $ref, array $q = []): string
{
    $P = fal_ayna_paket($pdo, $ref);
    $geri = 'alis_faturalari.php' . ($q ? '?' . http_build_query(array_diff_key($q, ['sebo' => 1, 'id' => 1])) : '');
    if ($P === null) return '<section class="ft-detay" id="ftDetay" aria-label="Belge detayı"><div class="ft-detay-bos"><p>Bu fatura bulunamadı.</p><p><a class="btn" href="' . h($geri) . '" data-al-kapat>Listeye dön</a></p></div></section>';
    $s = $P['s']; $d = $s['d']; $iptal = $s['iptal']; $sat = $P['satirlar'];
    $toplam = fal_toplam_html($P['sol'], $P['gr'], $P['sag'], 'TRY');
    $denH = $P['bozuk'] ? '<p class="ft-belge-uyari" role="note"><b>Tutarlılık:</b> ' . count($P['bozuk']) . ' kural tutmuyor (' . h(implode(', ', $P['bozuk'])) . ').</p>' : '';
    $serit = $iptal ? '<div class="ft-iptal-serit" role="note"><b>İptal edildi.</b></div>' : '';
    return '<section class="ft-detay" id="ftDetay" data-sebo-ref="' . $ref . '" data-tur="' . $s['tur'] . '" data-durum="' . ($iptal ? 'iptal' : 'gecerli') . '" aria-label="Belge detayı"><div class="ft-detay-kart">'
        . '<header class="ft-baslik"><div class="ft-baslik-satir"><h2 class="ft-unvan">' . h($d['belge_no']) . '</h2><span class="ft-baslik-rozet">' . fatura_tur_rozet($s['tur']) . ($iptal ? ' <span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '') . '</span></div></header>'
        . $serit . '<div class="ft-islemler" role="toolbar" aria-label="Belge işlemleri"><a class="btn btn-primary" href="fatura_cikti.php?sebo=' . $ref . '" target="_blank" rel="noopener" data-yazdir>Yazdır</a></div>'
        . '<div class="ft-detay-icerik">' . fal_kutular_html($P['kutular']) . fal_satirlar_html($sat, $iptal) . $toplam . $denH . fal_durum_cubugu($d['sube'], $d['kullanici'], fal_zaman($d['zaman']), $d['islem'], count($sat), $d['sayfa']) . '</div></div></section>';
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
        . '<div class="fatura-yz-belge"><div class="fatura-yz-tur">' . ($s['tur'] === 'alis_iade' ? 'ALIŞ İADE FATURASI' : 'ALIŞ FATURASI') . '</div><table>' . $sag . '</table></div></header>'
        . '<div class="fatura-yz-taraf"><div class="fatura-yz-kutu"><div class="fatura-yz-et">' . ($s['tur'] === 'alis_iade' ? 'SAYIN / ALICI' : 'SATICI') . '</div><b>' . h($d['cari_unvan']) . '</b>'
        . implode('', array_map(static fn(string $v): string => $v !== '' ? '<br>' . $v : '', [$K['Cari']['Adres'], $K['Cari']['İl / Ülke'], $K['Cari']['Vergi D. / No']])) . '</div></div>'
        . '<table class="fatura-yz-satir"><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table>'
        . '<div class="fatura-yz-alt-blok"><div class="fatura-yz-not">' . ($s['aciklama'] !== '' ? '<b>Açıklama:</b> ' . nl2br(h($s['aciklama'])) . '<br>' : '') . '<b>Toplam miktar:</b> ' . h($P['sol']['Miktar']) . '</div><table class="fatura-yz-toplam">' . $top . '</table></div>'
        . '<footer class="fatura-yz-alt">Bu çıktı bilgi amaçlıdır, resmî e-belge değildir.</footer></div>';
}

/** Bizim belgenin ikiz blokları (fatura_detay_html $ikiz). @return array{no:string,baslik:string,satirlar:string,toplam:string,alt:string} */
function fal_ikiz(PDO $pdo, array $b, array $kaynakBilgi): array
{
    $h = fal_bagli_aynalar($pdo, [(int)$b['id']])[(int)$b['id']] ?? null;
    $ayna = $h !== null ? sebo_alis_detay($pdo, (int)$h['sebo_ref'], 'alis') : null;
    $kart = $h !== null ? sebo_palet_kart_cozum($pdo, array_merge([$h], $ayna['satirlar'] ?? []), sebo_alis_kart_alanlari()) : [];
    $s = fal_satir_yerel($b, $h, $kart, fal_kullanicilar($pdo, [$b['created_by'] ?? 0, $b['iptal_by'] ?? 0]));
    $d = $s['d']; $pb = $s['pb'];
    // Bağlı belgede parça / üretici / parti aynanın satırından gelir (satır sayısı ve miktarlar aynıysa; değilse gösterilmez).
    $as = $ayna['satirlar'] ?? [];
    $esit = count($as) === count($b['satirlar']);
    foreach ($as as $i => $r) if ($esit && abs((float)$r['miktar'] - $b['satirlar'][$i]['milli'] / 1000) > 0.0005) $esit = false;
    $ad = static function (string $t, mixed $r) use ($kart): string { $k = $kart[$t][(string)(int)($r ?? 0)] ?? null; return $k === null ? '' : (string)($k['ad'] !== '' ? $k['ad'] : $k['kod']); };
    $sat = []; $mik = []; $parca = 0.0;
    foreach ($b['satirlar'] as $i => $x) {
        $r = $esit ? $as[$i] : [];
        $birim = tr_buyuk((string)$x['birim']);
        $mik[$birim] = ($mik[$birim] ?? 0.0) + $x['milli'] / 1000;
        $parca += (float)($r['adet'] ?? 0);
        $kb = $x['kaynak_satir_id'] !== null ? ($kaynakBilgi[(int)$x['kaynak_satir_id']] ?? null) : null;
        $sat[] = ['urun' => (string)$x['urun_adi'], 'kod' => (string)($x['kart_kod'] ?? ''),
            'ek' => fal_birles([$x['kart_id'] === null ? 'Kartsız' : '', $kb !== null ? 'Kaynak ' . $kb['belge_no'] . ' · ' . $kb['sira'] : '', ($m = $ad('cari', $r['mustahsil_ref'] ?? 0)) !== '' ? 'Üretici: ' . $m : '', !empty($x['lot']) ? 'Lot ' . $x['lot'] : '',
                !empty($x['gtip']) ? 'GTİP ' . $x['gtip'] : '', $x['aciklama'] ?? '', (int)$x['iade_milli'] > 0 ? 'İade edilen ' . fal_miktar($x['iade_milli'] / 1000, $birim) . ' ' . $birim : '']),
            'miktar' => fal_miktar($x['milli'] / 1000, $birim), 'birim' => $birim, 'fiyat' => $x['f4'] !== null ? stok_fiyat_bicim((int)$x['f4']) : '', 'parca' => (float)($r['adet'] ?? 0) != 0.0 ? fal_miktar((float)$r['adet'], '') : '',
            'isk1' => $x['iskonto_bp'] > 0 ? fatura_bp_bicim($x['iskonto_bp']) : '', 'kdv_oran' => $x['kdv_orani'] !== null ? (string)$x['kdv_orani'] : '', 'kdv' => fal_para($x['kdv_tutar_kurus'], $pb),
            'brut' => fal_para($x['brut_tutar_kurus'], $pb), 'net' => $x['tutar_kurus'] === null ? '' : fal_para($x['tutar_kurus'] + (int)$x['kdv_tutar_kurus'], $pb), 'tutar' => fal_para($x['tutar_kurus'], $pb)];
    }
    $t = fatura_belge_toplam($b); $gr = [];
    foreach ($t['kdv_gruplari'] as $o => $g) $gr[(string)$o] = [$g['net'], $g['kdv']];
    $kur = fatura_kur_metin($b['kur'] ?? null);
    $no = fal_fatura_no($b['fatura_no'] ?? '');
    $et = fatura_kesinti_etiketleri($b);
    $kutular = [
        'Cari' => ['Kodu' => h($d['cari_kod']), 'Cari Ünvanı' => '<a href="cari_kartlari.php?id=' . (int)$b['cari_id'] . '">' . h($d['cari_unvan']) . '</a>', 'Vergi D. / No' => h(fal_birles([$b['cari_vergi_dairesi'] ?? '', $b['cari_vergi_no'] ?? ''], ' / ')),
            'Adres' => h((string)($b['cari_adres'] ?? '')), 'İl / Ülke' => h(fal_birles([$b['cari_il'] ?? '', $b['cari_ulke'] ?? ''], ' / ')), 'Açıklama' => nl2br(h($s['aciklama']))],
        'Belge' => ['Belge Tipi' => h($d['fatura_tipi']), 'Tarih' => h(fal_gun($d['tarih'])), 'Vade' => h(fal_gun($d['vade'])), 'Belge No' => h($d['belge_no']), 'Fatura No' => $no !== $d['belge_no'] ? h($no) : '',
            'Kayıt No' => $d['belge_no'] !== (string)$b['belge_no'] ? h((string)$b['belge_no']) : '', 'İrsaliye' => $h !== null ? h(fal_birles([$h['irsaliye_no'] ?? '', fal_gun($h['irsaliye_tarihi'] ?? '')])) : '',
            'Depo' => h((string)$b['depo']), 'Şube' => $h !== null ? h($d['sube']) : '', 'Plaka' => h((string)($b['plaka'] ?? '')), 'Şoför' => h((string)($b['sofor_adi'] ?? ''))],
        'Diğer' => ['Profil' => h($d['e_profil']), 'Tip Kodu' => h($d['e_belgetipi']), 'e-Durum' => h($d['e_durum']), 'İade' => $d['iade'] !== '' ? 'Evet' : '',
            'İade Belge No' => $h !== null ? h(fal_birles([$h['iade_belge_no'] ?? '', fal_gun($h['iade_belge_tarihi'] ?? '')])) : '', 'Para Birimi' => h($pb === 'TRY' ? 'TL' : $pb), 'Döviz Kuru' => $kur !== '' ? h(str_replace('.', ',', $kur)) : '',
            'Ödeme Şekli' => h((string)($b['odeme_sekli'] ?? '')), 'KDV İstisnası' => !empty($b['istisna_kod']) ? h(fal_birles([$b['istisna_kod'], $b['istisna_ad'] ?? ''], ' — ')) : '', 'Ref' => h($d['ref'])],
    ];
    $toplam = fal_toplam_html(['Parça' => $parca != 0.0 ? fal_miktar($parca, '') : '', 'Miktar' => fal_miktar_toplam($mik), 'İsk 1' => $t['isk'] ? fal_para($t['isk'], $pb) : ''], $gr,
        [['Brüt Toplam', $t['brut'], '', false], ['İskonto', $t['isk'], '', false], ['Rüsum', (int)$d['rusum'], '', false], ['Matrah', $t['net'], '', false], ['KDV', $t['kdv'], '', false], ['Fatura Toplamı', $t['genel'], 'ft-al-t-fatura', false],
         [(string)($et['tevkifat_etiket'] ?? 'Tevkifat'), $t['tevkifat'], '', true], [(string)($et['stopaj_etiket'] ?? 'GV stopajı'), $t['stopaj'], '', true], [(string)($et['bagkur_etiket'] ?? 'Bağ-Kur'), $t['bagkur'], '', true],
         ['Ödenecek Toplam', $t['cari'], 'ft-al-t-ode', false], ['Belge Ödemesi', (int)$d['belge_odemesi'], '', true]], $pb);
    if ($pb !== 'TRY' && $kur !== '') $toplam .= '<p class="ft-ipucu">TL karşılığı: ' . h(cari_tutar_bicim((int)round($t['genel'] * (float)$kur), 'TRY')) . '</p>';
    return ['no' => $d['belge_no'], 'baslik' => fal_kutular_html($kutular), 'satirlar' => fal_satirlar_html($sat, false), 'toplam' => $toplam,
        'alt' => fal_durum_cubugu($d['sube'], $d['kullanici'], fal_zaman($d['zaman']), $d['islem'], count($sat), $d['sayfa'])];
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

/** Excel / CSV sütunları: ekrandaki 26 sütun + para birimi ve durum (para birimleri karışmasın diye). */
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
    foreach ($toplamlar as $pb => $y) foreach (['alis' => 'Alış', 'iade' => 'Alış iadesi'] as $k => $ad) if (isset($y[$k])) $o[] = [$ad, (string)$pb, $y[$k]['adet'], $y[$k]['matrah'], $y[$k]['kdv'], $y[$k]['fatura'], $y[$k]['odenecek']];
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
    foreach (fal_toplam_satirlari($L['toplamlar']) as [$ad, $pb, $n, $m, $kdv, $fat, $ode]) $tp .= '<p><b>' . h($ad . ' ' . $pb) . '</b> (' . $n . ' belge): matrah ' . h(fal_para($m, $pb)) . ' · KDV ' . h(fal_para($kdv, $pb)) . ' · fatura toplamı ' . h(fal_para($fat, $pb)) . ' · ödenecek ' . h(fal_para($ode, $pb)) . '</p>';
    return '<div class="fatura-yz ft-al-yz"><header><b>Alış Faturaları</b> <span>' . h($suzgec) . '</span> <span>T.Kayıt: ' . $L['toplam_satir'] . '</span></header>'
        . '<table class="fatura-yz-satir"><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table>' . $tp . '<footer class="fatura-yz-alt">İptal edilen faturalar toplamlara dahil değildir; para birimleri birbirine eklenmez.</footer></div>';
}

/** Süzgecin okunur özeti (çıktı başlığı). */
function fal_suzgec_metni(array $F): string
{
    [$b, $t] = $F['belge'] !== '' ? ['', ''] : fatura_donem_araligi(fatura_liste_suzgec($F));
    return fal_birles([$b !== '' || $t !== '' ? ($b !== '' ? fal_gun($b) : 'başlangıç') . ' – ' . ($t !== '' ? fal_gun($t) : 'bugün') : 'Tüm tarihler', $F['belge'] !== '' ? 'Belge No ' . $F['belge'] : '',
        $F['tur'] !== '' ? fatura_tur_kisa($F['tur']) : '', $F['ara'] !== '' ? 'Bul: ' . $F['ara'] : '', ['gecerli' => 'Geçerli', 'iptal' => 'İptal'][$F['durum']] ?? '']);
}
