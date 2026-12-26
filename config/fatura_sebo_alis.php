<?php
// =========================================================
// config/fatura_sebo_alis.php — v695: Fatura › Alış Faturaları içinde SEBO alış faturalarının ikizi (salt okunur).
//   Kullanıcı kararları (2026-12-21): SEBO maliyeti Fatura › Alış Faturaları'ndan çıkarır; bizdeki Alış Faturaları SEBO'nun alış
//   faturalarını da gösterir (ikiz uygulama). Etiketler bizim adlarımızdır (Ara toplam, İskonto, KDV matrahı, Genel toplam).
//   Cari alacağını ve stok girişini SEBO yazar (CARIHAREKET belge tipi 'AF'; stok belgeden hesaplanır); bu ekran cariye, stoka
//   ya da SEBO'ya HİÇBİR ŞEY yazmaz. Değişiklik şimdilik SEBO'da yapılır (köprünün SEBO'ya güncelleme yolu yok).
// Veri: köprü aynası sebo_alis_faturalari + sebo_alis_fatura_detaylari (config/sebo_alis_core.php) — SALT OKUNUR; yeni tablo YOK.
// Tür: SEBO IADE = 1 → Alış İadesi, değilse Alış (Normal). Müstahsil makbuzu SEBO'da ayrı belge değildir; satırdaki üretici gösterilir.
// Kapı: Alış Faturaları sayfası + SEBO Alış Faturaları okuma izni (sebo_alis_can; Roller, varsayılan KAPALI, yönetici her zaman).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_core.php';
require_once __DIR__ . '/sebo_alis_core.php';

const FSA_LISTE_AZAMI = 100;

/** SEBO alış faturaları bu kullanıcıya Alış Faturaları içinde gösterilir mi? (izin + ayna kurulu) */
function fsa_kullanilir(PDO $pdo): bool
{
    if (!sebo_alis_can('alis') || !fatura_sebo_depo_serbest()) return false;
    return sebo_kopru_hazir($pdo) && sebo_alis_hazir($pdo);
}

/** SEBO alış faturasının bizdeki türü. */
function fsa_tur(array $r): string
{
    return (int)($r['iade'] ?? 0) === 1 ? 'alis_iade' : 'alis';
}

/**
 * Alış Faturaları süzgecini SEBO aynasına uygular. $f: fatura_liste_suzgec biçimi (ara, tur, durum, donem, bas, bit, cari_id).
 * ara: rakamsa belge no / irsaliye no; değilse cari adı-kodu, irsaliye no, açıklama. tur: alis → iade değil, alis_iade → iade,
 * başka tür (müstahsil) → SEBO satırı yok. cari_id: bizim cari kartı → sebo_esleme (tur cari) üzerinden SEBO cari REF'leri.
 * Liste hep türsüz sayımı da verir (çipler için): tur_say['alis'|'alis_iade'].
 * @return array{satirlar:list<array<string,mixed>>,toplam_satir:int,tur_say:array<string,int>}
 */
function fsa_liste(PDO $pdo, array $f, int $limit = FSA_LISTE_AZAMI): array
{
    $w = ['h.silindi = 0']; $p = [];
    // Bizde fatura olarak açılmış SEBO faturası ikinci kez (salt okunur ikiz) listelenmez.
    if (function_exists('stok_giris_sebo_bag_hazir') && stok_giris_sebo_bag_hazir($pdo, true, 'sebo_alis_fatura_bag')) $w[] = 'NOT EXISTS (SELECT 1 FROM sebo_alis_fatura_bag b WHERE b.sebo_ref = h.sebo_ref AND b.fis_id IS NOT NULL)';
    $kac = static fn(string $s): string => '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $ara = trim((string)($f['ara'] ?? ''));
    if ($ara !== '') {
        if (ctype_digit($ara)) {
            $w[] = "(h.belge_no = ? OR h.irsaliye_no LIKE ? ESCAPE '!' OR EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND k.kod LIKE ? ESCAPE '!'))";
            array_push($p, (int)$ara, $kac($ara), $kac($ara));
        } else {
            $w[] = "(h.irsaliye_no LIKE ? ESCAPE '!' OR h.aciklama LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM sebo_kartlar k WHERE k.tur = 'cari' AND k.sebo_anahtar = CONCAT('', h.cari_ref) AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!'))
                OR EXISTS (SELECT 1 FROM sebo_alis_fatura_detaylari d JOIN sebo_kartlar k ON k.tur = 'stok' AND k.sebo_anahtar = CONCAT('', d.stok_ref)
                    WHERE d.belge_ref = h.sebo_ref AND (k.ad LIKE ? ESCAPE '!' OR k.kod LIKE ? ESCAPE '!')))";
            $d = $kac($ara);
            array_push($p, $d, $d, $d, $d, $d, $d);
        }
    }
    $durum = (string)($f['durum'] ?? 'tumu');
    if ($durum === 'gecerli') $w[] = 'h.iptal = 0';
    elseif ($durum === 'iptal') $w[] = 'h.iptal = 1';
    [$bas, $bit] = fatura_donem_araligi($f);
    if ($bas !== '') { $w[] = 'h.tarih >= ?'; $p[] = $bas; }
    if ($bit !== '') { $w[] = 'h.tarih <= ?'; $p[] = $bit; }
    $cari = (int)($f['cari_id'] ?? 0);
    if ($cari > 0) {
        $w[] = "CONCAT('', h.cari_ref) IN (SELECT e.sebo_anahtar FROM sebo_esleme e WHERE e.tur = 'cari' AND e.yerel_tablo = 'cari_kartlar' AND e.yerel_id = ?)";
        $p[] = $cari;
    }
    // Türsüz sayım (çipler): alış / alış iadesi
    $say = $pdo->prepare('SELECT h.iade, COUNT(*) FROM sebo_alis_faturalari h WHERE ' . implode(' AND ', $w) . ' GROUP BY h.iade');
    $say->execute($p);
    $turSay = ['alis' => 0, 'alis_iade' => 0];
    foreach ($say->fetchAll(PDO::FETCH_NUM) as [$iade, $n]) $turSay[(int)$iade === 1 ? 'alis_iade' : 'alis'] += (int)$n;

    $tur = (string)($f['tur'] ?? '');
    if ($tur !== '' && !isset($turSay[$tur])) return ['satirlar' => [], 'toplam_satir' => 0, 'tur_say' => $turSay];
    if ($tur === 'alis') $w[] = 'h.iade = 0';
    elseif ($tur === 'alis_iade') $w[] = 'h.iade = 1';
    $toplam = $tur === '' ? array_sum($turSay) : $turSay[$tur];
    $limit = max(1, min(FSA_LISTE_AZAMI, $limit));
    $st = $pdo->prepare('SELECT h.*, (SELECT COUNT(*) FROM sebo_alis_fatura_detaylari d WHERE d.belge_ref = h.sebo_ref) AS satir_say
        FROM sebo_alis_faturalari h WHERE ' . implode(' AND ', $w) . " ORDER BY h.tarih DESC, h.belge_no DESC, h.sebo_ref DESC LIMIT $limit");
    $st->execute($p);
    return ['satirlar' => $st->fetchAll(PDO::FETCH_ASSOC), 'toplam_satir' => $toplam, 'tur_say' => $turSay];
}

/** Alış Faturaları sayfasında SEBO faturasının adresi (süzgeç korunur). */
function fsa_url(int $ref, array $q = []): string
{
    unset($q['id'], $q['sebo']);
    return 'alis_faturalari.php?' . http_build_query(['sebo' => $ref] + $q);
}

/** Cari adı (SEBO kartı; yoksa "Cari #REF"). $c: sebo_palet_kart_cozum sonucu. */
function fsa_cari_ad(array $c, mixed $ref): string
{
    if ((int)($ref ?? 0) <= 0) return '';
    $k = $c['cari'][(string)(int)$ref] ?? null;
    return $k !== null ? ($k['ad'] !== '' ? $k['ad'] : $k['kod']) : 'Cari #' . (int)$ref;
}

/** Sol listede bir SEBO alış faturası satırı (yerel satırla aynı görünüm; "SEBO" rozeti). */
function fsa_liste_satiri(array $r, array $c, bool $secili, array $q): string
{
    $ref = (int)$r['sebo_ref'];
    $iptal = (int)$r['iptal'] === 1;
    $tur = fsa_tur($r);
    $alt = array_filter([fatura_tarih_tr((string)$r['tarih']), fsa_cari_ad($c, $r['cari_ref'] ?? null),
        (string)($r['irsaliye_no'] ?? '') !== '' ? 'İrs. ' . $r['irsaliye_no'] : '', (int)$r['satir_say'] > 0 ? (int)$r['satir_say'] . ' satır' : ''], static fn($x) => $x !== '');
    return '<li><a class="ft-satir' . ($iptal ? ' ft-satir--iptal' : '') . '" href="' . h(fsa_url($ref, $q)) . '" data-sebo-ref="' . $ref . '" data-tur="' . $tur . '"' . ($secili ? ' aria-current="true"' : '') . '>'
        . '<span class="ft-satir-ust"><span class="ft-no">' . h((string)($r['belge_no'] ?? '')) . '</span> ' . fatura_tur_rozet($tur) . ' <span class="ft-rozet ft-rozet--sebo" title="SEBO\'daki alış faturası (salt okunur)">SEBO</span></span>'
        . '<span class="ft-satir-alt">' . h(implode(' · ', $alt)) . '</span>'
        . '<span class="ft-satir-sag"><b class="ft-tutar">' . h(sebo_alis_para($r['fatura_toplami'])) . ' TL</b>' . ($iptal ? '<span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '') . '</span></a></li>';
}

/** Sol listeye karışacak SEBO satırları: [[tarih, html], …] (liste tarihe göre yerel belgelerle birleştirilir). */
function fsa_liste_ogeleri(PDO $pdo, array $L, ?int $seciliRef, array $q): array
{
    if (!$L['satirlar']) return [];
    $c = sebo_palet_kart_cozum($pdo, $L['satirlar'], [['cari', 'cari_ref']]);
    $o = [];
    foreach ($L['satirlar'] as $r) $o[] = [(string)$r['tarih'], fsa_liste_satiri($r, $c, $seciliRef !== null && (int)$r['sebo_ref'] === $seciliRef, $q)];
    return $o;
}

/** Satırın iskonto oranları "10+5" biçiminde (sıfırlar atlanır). */
function fsa_isk_oran(array $r): string
{
    $o = [];
    foreach (['indirim_orani1', 'indirim_orani2', 'indirim_orani3'] as $k) if ((float)($r[$k] ?? 0) != 0.0) $o[] = sebo_alis_oran($r[$k]);
    return implode('+', $o);
}

/** Satır tutarı, KDV hariç (bizdeki "Tutar"): Brüt − İskonto + Rüsum. */
function fsa_satir_tutar(array $r): float
{
    return round((float)($r['burut_tutar'] ?? 0) - sebo_alis_satir_indirim($r) + (float)($r['rusum_tutari'] ?? 0), 2);
}

/**
 * Sağ panel: SEBO alış faturası bizim fatura görünümümüzde. SEBO adları bizim adlara çevrilir:
 * Brüt → Ara toplam · İndirim → İskonto · Matrah → KDV matrahı · Fatura toplamı → Genel toplam.
 */
function fsa_detay_html(PDO $pdo, int $ref, array $q = []): string
{
    $y = sebo_alis_detay($pdo, $ref, 'alis');
    $geri = 'alis_faturalari.php' . ($q ? '?' . http_build_query(array_diff_key($q, ['sebo' => 1, 'id' => 1])) : '');
    if ($y === null) {
        return '<section class="ft-detay" id="ftDetay" aria-label="Belge detayı"><div class="ft-detay-bos"><p>Bu SEBO alış faturası aynada yok.</p>'
            . '<p><a class="btn" href="' . h($geri) . '">← Liste</a></p></div></section>';
    }
    $b = $y['baslik'];
    $tur = fsa_tur($b);
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar']), sebo_alis_kart_alanlari());
    $kart = static function (string $t, mixed $r) use ($c): array {
        if ($r === null || $r === '' || (int)$r <= 0) return ['kod' => '', 'ad' => ''];
        $k = $c[$t][(string)(int)$r] ?? null;
        return $k === null ? ['kod' => '', 'ad' => '#' . (int)$r] : ['kod' => (string)$k['kod'], 'ad' => (string)($k['ad'] !== '' ? $k['ad'] : $k['kod'])];
    };
    $para = static fn(mixed $v): string => sebo_alis_para($v);
    // KG ekranda tam sayı ve ayraçsız (proje kuralı); diğer birimler 3 haneye kadar.
    $miktar = static fn(mixed $v, string $birim = ''): string => $v === null || $v === '' ? ''
        : (mb_strtoupper($birim) === 'KG' ? (string)(int)round((float)$v) : rtrim(rtrim(number_format((float)$v, 3, ',', '.'), '0'), ','));
    $fiyat = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, ',', '.'), '0'), ',');
    $iptal = (int)$b['iptal'] === 1;
    $silindi = (int)$b['silindi'] === 1;

    // Satırlar (bizim başlıklar: # · Kod · Ürün / hizmet · Miktar · B.fiyat · İsk % · KDV · Tutar)
    $tr = ''; $kartlar = '';
    foreach ($y['satirlar'] as $n => $r) {
        $s = $kart('stok', $r['stok_ref']);
        $must = (int)($r['mustahsil_ref'] ?? 0) > 0 ? $kart('cari', $r['mustahsil_ref'])['ad'] : '';
        $ek = array_filter([$must !== '' ? 'Üretici: ' . $must : '', (string)($r['parti_no'] ?? '') !== '' ? 'Parti ' . $r['parti_no'] : '', (string)($r['aciklama'] ?? '')], static fn($x) => $x !== '');
        $birim = (string)($r['birim_kodu'] ?? '');
        $isk = fsa_isk_oran($r);
        $tutar = fsa_satir_tutar($r);
        $tr .= '<tr><td class="ft-sayi">' . ($n + 1) . '</td><td>' . h($s['kod']) . '</td><td>' . h($s['ad']) . ($ek ? '<small class="ft-ipucu"> · ' . h(implode(' · ', $ek)) . '</small>' : '') . '</td>'
            . '<td class="ft-sayi">' . h($miktar($r['miktar'], $birim)) . ($birim !== '' ? ' <small>' . h($birim) . '</small>' : '') . '</td>'
            . '<td class="ft-sayi">' . h($fiyat($r['fiyat'])) . '</td><td class="ft-sayi">' . h($isk) . '</td><td class="ft-sayi">%' . h(sebo_alis_oran($r['kdv_orani'])) . '</td>'
            . '<td class="ft-sayi">' . h($para($tutar)) . '</td></tr>';
        $kartlar .= '<article class="ft-hk"><div class="ft-hk-ust"><span><b>' . h($s['ad']) . '</b>' . ($s['kod'] !== '' ? ' · ' . h($s['kod']) : '') . '</span>'
            . '<span class="ft-miktar">' . h($miktar($r['miktar'], $birim)) . ' ' . h($birim) . '</span></div><div class="ft-hk-alt"><span>' . h($fiyat($r['fiyat'])) . ($isk !== '' ? ' · İsk %' . h($isk) : '')
            . ' · KDV %' . h(sebo_alis_oran($r['kdv_orani'])) . ' · <b>' . h($para($tutar)) . ' TL</b></span>' . ($ek ? '<span>' . h(implode(' · ', $ek)) . '</span>' : '') . '</div></article>';
    }
    $th = '<th scope="col" class="ft-sayi">#</th><th scope="col">Kod</th><th scope="col">Ürün / hizmet</th><th scope="col" class="ft-sayi">Miktar</th>'
        . '<th scope="col" class="ft-sayi">B.fiyat (TL)</th><th scope="col" class="ft-sayi">İsk %</th><th scope="col" class="ft-sayi">KDV</th><th scope="col" class="ft-sayi">Tutar</th>';
    $satirH = '<h3 class="ft-bolum-baslik">Satırlar <small>' . count($y['satirlar']) . '</small></h3>'
        . (!$y['satirlar'] ? '<p class="ft-ipucu">' . ($iptal ? 'İptal edilen faturanın satırları SEBO\'da silinir.' : 'Satır yok.') . '</p>'
            : '<div class="ft-dtablo-kaydir table-wrap"><table class="data-table ft-tablo ft-dtablo"><caption class="ft-sr">Fatura satırları</caption><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table></div>'
            . '<div class="ft-hk-liste">' . $kartlar . '</div>');

    // Toplamlar (bizim adlarla; sıfır olan rüsum / tevkifat / belge ödemesi gösterilmez)
    $top = [['Ara toplam', $b['burut_toplam']], ['İskonto', $b['indirim_toplami']]];
    if ((float)($b['rusum_toplami'] ?? 0) != 0.0) $top[] = ['Rüsum', $b['rusum_toplami']];
    $top[] = ['KDV matrahı', $b['matrah_toplami']];
    $top[] = ['KDV', $b['kdv_toplami']];
    if ((float)($b['kdv_tev_toplami'] ?? 0) != 0.0) $top[] = ['Tevkifat', -(float)$b['kdv_tev_toplami']];
    $topH = '<dl class="ft-dl ft-sebo-toplam">';
    foreach ($top as [$ad, $v]) $topH .= '<div><dt>' . h($ad) . '</dt><dd>' . h($para($v)) . ' TL</dd></div>';
    $topH .= '<div><dt><b>Genel toplam</b></dt><dd><b>' . h($para($b['fatura_toplami'])) . ' TL</b></dd></div>';
    if ($b['belge_toplami'] !== null && abs((float)$b['belge_toplami'] - (float)($b['fatura_toplami'] ?? 0)) >= 0.01) $topH .= '<div><dt>Ödenecek</dt><dd>' . h($para($b['belge_toplami'])) . ' TL</dd></div>';
    if ((float)($b['ilk_tahsilat'] ?? 0) != 0.0) $topH .= '<div><dt>Belge ödemesi</dt><dd>' . h($para($b['ilk_tahsilat'])) . ' TL</dd></div>';
    $topH .= '</dl>';

    // Tutarlılık (SEBO toplam kuralları; ayrıntı SEBO ekranında)
    $den = $y['denetim'];
    $bozuk = array_values(array_filter($den, static fn(array $d): bool => !$d['ok']));
    $denH = !$den ? '' : ($bozuk
        ? '<p class="ft-bilgi-kutu" role="note"><b>Tutarlılık:</b> ' . count($bozuk) . ' kural tutmuyor (' . h(implode(', ', array_column($bozuk, 'ad'))) . ').</p>'
        : '<p class="ft-ipucu">Tutarlılık: SEBO\'nun ' . count($den) . ' toplam kuralının hepsi tutuyor.</p>');

    // Diğer bilgiler
    $tarih = static fn(mixed $v): string => (string)($v ?? '') !== '' ? fatura_tarih_tr(substr((string)$v, 0, 10)) : '';
    $birles = static fn(array $p): string => implode(' · ', array_filter(array_map(static fn($x): string => trim((string)$x), $p), static fn(string $x): bool => $x !== ''));
    $zaman = (string)($b['user_time'] ?? '') !== '' ? strtotime((string)$b['user_time']) : false;
    $ek = [
        'Vade' => $tarih($b['vade'] ?? null),
        'İrsaliye' => $birles([$b['irsaliye_no'] ?? '', $tarih($b['irsaliye_tarihi'] ?? null)]),
        'Fatura tipi' => sebo_alis_tip_ad($b['fatura_tipi'] ?? null),
        'İade edilen belge' => $birles([$b['iade_belge_no'] ?? '', $tarih($b['iade_belge_tarihi'] ?? null)]),
        'Depo' => (int)($b['depo_ref'] ?? 0) > 0 ? $kart('depo', $b['depo_ref'])['ad'] : '',
        'Şube' => (int)($b['sube_ref'] ?? 0) > 0 ? $kart('sube', $b['sube_ref'])['ad'] : '',
        'SEBO kaydı' => $birles([$b['user_name'] ?? '', $b['user_act'] ?? '', $zaman !== false && $zaman > 0 ? date('d.m.Y H:i', $zaman) : '']),
        'SEBO Ref' => (string)$ref,
    ];
    $dl = [];
    foreach ($ek as $ad => $v) if ($v !== '') $dl[] = '<div><dt>' . h($ad) . '</dt><dd>' . h($v) . '</dd></div>';
    $diger = $dl ? '<h3 class="ft-bolum-baslik">Diğer bilgiler</h3><dl class="ft-dl">' . implode('', $dl) . '</dl>' : '';

    $bag = ['<a href="sebo_alis_faturalari.php?ref=' . $ref . '">SEBO ayrıntısı ve tutarlılık</a>'];
    if (function_exists('sebo_cari_hareket_hazir') && sebo_cari_hareket_hazir($pdo) && muhasebe_sayfa_can('sebo_cari_hareketler') && (int)($b['cari_ref'] ?? 0) > 0) {
        $bag[] = '<a href="sebo_cari_hareketler.php?cari=' . (int)$b['cari_ref'] . '">Cari ekstre (SEBO)</a>';
    }
    $bagH = '<p class="ft-baglar"><b>Bağlantılar:</b> ' . implode(' · ', $bag) . '</p>';

    $cariAd = fsa_cari_ad($c, $b['cari_ref'] ?? null);
    $meta = '<span>' . h(fatura_tarih_tr((string)$b['tarih'])) . '</span><span>Cari: ' . h($cariAd !== '' ? $cariAd : '—') . '</span><span>TL</span>';
    $serit = $silindi ? '<div class="ft-iptal-serit" role="note"><b>SEBO\'da silindi.</b> Kayıt yalnız geçmiş için görünür.</div>'
        : ($iptal ? '<div class="ft-iptal-serit" role="note"><b>SEBO\'da iptal edildi.</b></div>' : '');
    $bilgi = '<p class="ft-bilgi-kutu">Bu fatura SEBO\'da kesildi. Cari alacağını ve stok girişini SEBO yazar; burada cariye ya da stoka hareket yazılmaz.'
        . ' Değişiklik şimdilik SEBO\'da yapılır.</p>';
    return '<section class="ft-detay" id="ftDetay" data-sebo-ref="' . $ref . '" data-tur="' . $tur . '" data-durum="' . ($iptal ? 'iptal' : 'gecerli') . '" aria-label="Belge detayı"><div class="ft-detay-kart">'
        . '<a class="ft-geri" href="' . h($geri) . '"><span aria-hidden="true">&#8592;</span> Liste</a>'
        . '<header class="ft-baslik"><div class="ft-baslik-satir"><h2 class="ft-unvan">' . h((string)($b['belge_no'] ?? '')) . '</h2><span class="ft-baslik-rozet">' . fatura_tur_rozet($tur)
        . ' <span class="ft-rozet ft-rozet--sebo">SEBO</span>' . ($iptal ? ' <span class="ft-rozet ft-rozet--iptal">İPTAL</span>' : '') . '</span></div>'
        . '<div class="ft-meta">' . $meta . '</div></header>'
        . $serit
        . '<div class="ft-detay-icerik">' . $satirH . $topH . $denH . $diger . $bagH
        . ((string)($b['aciklama'] ?? '') !== '' ? '<p class="ft-notlar"><b>Açıklama:</b> ' . h((string)$b['aciklama']) . '</p>' : '')
        . $bilgi . '</div></div></section>';
}
