<?php
// =========================================================
// config/ana_sayfa.php — Masaüstü ana sayfa panosu (v746): tek ekrana sığan renk tonlu kümeler + üstte 6 favori kartı.
//   Kümeler/kartlar/yetki TEK kaynaktan (nav_menu_modeli) gelir; küme içi sıra kullanıcının EN ÇOK açtığından aza doğrudur.
//   Kişisel veri: kullanici_tercihleri › 'ana_sayfa.favori' (6 yuva) + 'ana_sayfa.sayac' (sayfa => açılma sayısı) + 'ana_sayfa.duzen' (elle taşınan başlıklar, v748); yeni tablo YOK.
//   Tek yazma ucu ana_sayfa_tercih.php. Telefon/tablet (<900px) eski .home-grid kartlarını görür, pano gizlidir.
// =========================================================
declare(strict_types=1);

const AS_FAVORI_ADET = 6;
const AS_SAYAC_TAVAN = 500;   // bir sayaç buna varınca hepsi yarıya iner: eski alışkanlık yeni kullanımı sonsuza dek ezmesin

/** Kullanıcının menüsünde GERÇEKTEN olan sayfalar (yetki kapısı dahil). @return array<string,true> */
function as_menu_sayfalari(array $menu): array
{
    $out = [];
    foreach ($menu['gruplar'] as $g) foreach ($g['ogeler'] as $o) $out[(string)$o['href']] = true;
    return $out;
}

/** Bir sayfa açılışını sayar. @param array<string,int> $sayac @return array<string,int> */
function as_sayac_artir(array $sayac, string $href): array
{
    $sayac[$href] = (int)($sayac[$href] ?? 0) + 1;
    if ($sayac[$href] >= AS_SAYAC_TAVAN) {
        $sayac = array_filter(array_map(static fn($n): int => intdiv((int)$n, 2), $sayac));
    }
    return $sayac;
}

/** Yuvaya sayfa koyar ('' = boşalt). Aynı sayfa iki yuvada durmaz. @param list<string> $favori @return list<string> */
function as_favori_yerlestir(array $favori, int $yuva, string $href): array
{
    $f = array_pad(array_slice(array_values($favori), 0, AS_FAVORI_ADET), AS_FAVORI_ADET, '');
    foreach ($f as $i => $x) if ($href !== '' && $x === $href) $f[$i] = '';
    if ($yuva >= 0 && $yuva < AS_FAVORI_ADET) $f[$yuva] = $href;
    return $f;
}

/** Çok kullanılandan aza; eşitlikte menü sırası korunur (usort PHP 8'de kararlı). */
function as_sirala(array $ogeler, array $sayac): array
{
    usort($ogeler, static fn(array $a, array $b): int => ($sayac[$b['href']] ?? 0) <=> ($sayac[$a['href']] ?? 0));
    return $ogeler;
}

/** İki favori yuvasının içeriğini değiştirir (sürükle-bırak). @param list<string> $favori @return list<string> */
function as_favori_tasi(array $favori, int $yuva, int $hedef): array
{
    $f = as_favori_yerlestir($favori, -1, '');
    [$f[$yuva], $f[$hedef]] = [$f[$hedef], $f[$yuva]];
    return $f;
}

/** $duzen: sütun sayısı => sütunlar => küme slug'ları; o sütun sayısı için kayıt yoksa istemci otomatik dağıtır. */
function as_pano_html(array $menu, array $favori, array $sayac, array $duzen = []): string
{
    $ton = ['siparis' => 255, 'operasyon' => 150, 'sebo' => 55, 'cari' => 290, 'kasa' => 95, 'cek_senet' => 25, 'stok' => 200,
        'fatura' => 340, 'genel_muhasebe' => 175, 'raporlar_grup' => 270, 'kullanici_konsolu' => 120, 'yonetim' => 230];
    $izinli = as_menu_sayfalari($menu);
    $fav = array_map(static fn($x): string => isset($izinli[(string)$x]) ? (string)$x : '', as_favori_yerlestir($favori, -1, ''));
    $v = static fn(string $d): string => h($d . '?v=' . (int)@filemtime(__DIR__ . '/../' . $d));

    $o = '<link rel="stylesheet" href="' . $v('assets/ana-sayfa.css') . '">' . "\n"
       . '<div class="as-pano" id="asPano" data-favori="' . h((string)json_encode($fav)) . '" data-duzen="' . h((string)json_encode((object)$duzen)) . '">' . "\n"
       . '<div class="as-arac" id="asArac" hidden><span id="asDuzenHata" role="alert"></span><button type="button" id="asOtomatik">Otomatik düzene dön</button></div>' . "\n"
       . '<section class="as-favoriler" id="asFavoriler" aria-label="Favoriler"></section>' . "\n"
       . '<div class="as-kumeler" id="asKumeler">' . "\n";
    foreach ($menu['gruplar'] as $g) {
        if (empty($g['ogeler'])) continue;
        $o .= '<section class="as-kume" data-kume="' . h((string)$g['slug']) . '" style="--as-h:' . ($ton[$g['slug']] ?? 250) . '"><h2 title="Taşımak için sürükleyin">' . h($g['ad']) . '</h2><div class="as-liste">';
        foreach (as_sirala($g['ogeler'], $sayac) as $s) {
            $ikon = nav_3d_ikon_url((string)$s['href']);
            $o .= '<a class="as-oge" href="' . h((string)$s['href']) . '"><span class="as-ikon" aria-hidden="true">'
                . ($ikon !== null ? '<img src="' . h($ikon) . '" alt="" loading="lazy" decoding="async">' : '•')
                . '</span><span class="as-yazi">' . h($s['etiket']) . '</span></a>';
        }
        $o .= "</div></section>\n";
    }
    return $o . "</div></div>\n"
        . '<div class="pm-overlay" id="asSecici" hidden><div class="pm-dialog as-secici" role="dialog" aria-modal="true" aria-labelledby="asSeciciBaslik">'
        . '<div class="pm-header"><h2 class="pm-title" id="asSeciciBaslik">Favori seç</h2><button type="button" class="pm-close" data-as-kapat aria-label="Kapat">✕</button></div>'
        . '<div class="pm-body"><input type="search" id="asAra" placeholder="Sayfa ara" aria-label="Sayfa ara" autocomplete="off">'
        . '<p class="as-hata" id="asHata" role="alert" hidden></p><div class="as-sonuc" id="asSonuc"></div></div></div></div>' . "\n"
        . '<script src="' . $v('assets/ana-sayfa.js') . '"></script>' . "\n";   // eşzamanlı: ilk çizimden önce yerleştirir
}
