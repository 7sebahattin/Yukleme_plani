<?php
// =========================================================
// config/ihracat_maliyet_yukleme_sec.php — "Yükleme seç" penceresi (SEBO'daki Araç Yükleme Fişleri seçicisinin karşılığı)
//   Ekle (F2) → faturası kesilmemiş araç yüklemeleri → satır seç → fatura dolu açılır.
//   Uç: ihracat_maliyet.php?secim=1&bas=&belge=&ara=  (yalnız GET, JSON; taslak hazırlama yetkisi ister)
//   Hücre metinleri Yüklemeler sekmesi, Excel ve bu pencerede ortaktır: im_yukleme_hucre().
//   İstemci: assets/ihracat-maliyet-yukleme-sec.js
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/** Yükleme sütunları: [anahtar => [etiket, sayı mı, genişlik px, xlsx tipi, xlsx toplanır mı]]. Sıra SEBO'daki seçiciye yakındır. */
function im_yukleme_kolonlar(): array
{
    return [
        'tarih'     => ['Tarih',         false, 88,  'tarih',   false],
        'belge_no'  => ['Belge No',      false, 80,  'metin',   false],
        'cari'      => ['Cari',          false, 202, 'metin',   false],
        'sofor'     => ['Şoför',         false, 128, 'metin',   false],
        'plaka'     => ['Plaka / Dorse', false, 150, 'metin',   false],
        'depo'      => ['Depo',          false, 84,  'metin',   false],
        'palet'     => ['Palet',         true,  54,  'kg',      true],
        'adet'      => ['Adet',          true,  58,  'kg',      true],
        'darali'    => ['Brüt KG',       true,  72,  'kg',      true],
        'dara'      => ['Dara KG',       true,  68,  'kg',      true],
        'safi'      => ['Net KG',        true,  72,  'kg',      true],
        'aciklama'  => ['Açıklama',      false, 140, 'metin',   false],
        'sebo_ref'  => ['Ref',           true,  56,  'tamsayi', false],
        'parti_no'  => ['Parti No',      false, 110, 'metin',   false],
        'nakliyeci' => ['Nakliyeci',     false, 150, 'metin',   false],
        'sube'      => ['Şube',          false, 92,  'metin',   false],
        'kullanici' => ['Kullanıcı',     false, 96,  'metin',   false],
        'islem_tur' => ['İşlem',         false, 84,  'metin',   false],
        'islem_zam' => ['İ. Zamanı',     false, 118, 'metin',   false],
        'bek_ref'   => ['Bİ Ref',        true,  60,  'tamsayi', false],
    ];
}

/** sebo_palet_kart_cozum() için yükleme satırındaki kart alanları. */
function im_yukleme_kart_alanlari(): array
{
    return [['cari', 'cari_ref'], ['cari', 'nakliyatci_ref'], ['depo', 'depo_ref'], ['sube', 'sube_ref']];
}

/** Bir hücrenin ham değeri (sayıda float|null, ötekilerde düz metin; tarih YYYY-MM-DD). */
function im_yukleme_hucre(string $kolon, array $r, array $c): string|float|int|null
{
    return match ($kolon) {
        'cari'      => im_kart_metin($c, 'cari', $r['cari_ref']),
        'nakliyeci' => im_kart_metin($c, 'cari', $r['nakliyatci_ref']),
        'depo'      => im_kart_metin($c, 'depo', $r['depo_ref']),
        'sube'      => im_kart_metin($c, 'sube', $r['sube_ref']),
        'plaka'     => implode(' / ', array_filter([trim((string)$r['plaka']), trim((string)$r['dorse'])], static fn(string $s): bool => $s !== '')),
        'kullanici' => trim((string)$r['user_name']),
        'sebo_ref'  => (int)$r['sebo_ref'],
        'bek_ref'   => (int)($r['bek_ref'] ?? 0) > 0 ? (int)$r['bek_ref'] : null,
        'islem_tur' => trim((string)($r['user_act'] ?? '')),
        'islem_zam' => ($iz = strtotime((string)($r['user_time'] ?? ''))) ? date('d.m.Y H:i', $iz) : '',
        'palet', 'adet', 'darali', 'dara', 'safi' => $r[$kolon] === null || $r[$kolon] === '' ? null : (float)$r[$kolon],
        default     => trim((string)($r[$kolon] ?? '')),
    };
}

/** Pencere satırları (HTML). Kart adları çözülmüş gelir; taslağı olan satır doğrudan o taslağa gider. */
function im_yukleme_sec_satirlar(array $liste, array $c, callable $gun, callable $kg): string
{
    $kolonlar = im_yukleme_kolonlar();
    $o = '';
    foreach ($liste as $r) {
        $ref = (int)$r['sebo_ref'];
        $tid = (int)($r['taslak_id'] ?? 0);
        $o .= '<tr class="imys-satir" data-ref="' . $ref . '"' . ($tid > 0 ? ' data-taslak="' . h(im_url(['taslak' => $tid])) . '"' : '') . '>';
        foreach ($kolonlar as $k => [$ad, $sayi]) {
            $v = im_yukleme_hucre($k, $r, $c);
            $metin = $k === 'tarih' ? $gun($v) : ($sayi && $k !== 'sebo_ref' && $k !== 'bek_ref' ? $kg($v) : (string)$v);
            $ek = $k === 'cari' && $tid > 0 ? ' <span class="imys-yarim">yarım kaldı</span>' : '';
            $o .= '<td data-col="' . $k . '"' . ($sayi ? ' class="pf-num"' : '') . '>' . h($metin) . $ek . '</td>';
        }
        $o .= '</tr>';
    }
    return $o;
}

/** ?secim=1 yanıtı (JSON) ve çıkış. SEBO gibi eski üstte, en yeni altta gelir; sınır aşılırsa en yeniler kalır. */
function im_yukleme_sec_yanit(PDO $pdo, bool $yetki, callable $gun, callable $kg): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $al = static fn(string $k, int $n): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, $n) : '';
    if (!$yetki) {
        http_response_code(403);
        $y = ['ok' => false, 'mesaj' => 'Fatura açma yetkiniz yok.'];
    } elseif (!sebo_maliyet_durum($pdo)['var']) {
        $y = ['ok' => false, 'mesaj' => 'Maliyet tanımları henüz gelmedi. Gelene kadar fatura açılamaz.'];
    } else {
        $liste = array_reverse(sfh_yukleme_adaylari($pdo, ['bas' => im_tarih_param($al('bas', 10)), 'belge' => $al('belge', 20), 'ara' => $al('ara', 80)]));
        $c = sebo_palet_kart_cozum($pdo, $liste, im_yukleme_kart_alanlari());
        $y = ['ok' => true, 'say' => count($liste), 'sinir' => count($liste) >= SFH_YUKLEME_LIMIT ? SFH_YUKLEME_LIMIT : 0,
            'html' => im_yukleme_sec_satirlar($liste, $c, $gun, $kg)];
    }
    echo json_encode($y, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Pencerenin kendisi (boş; satırlar açılınca gelir). $csrf: gizli CSRF alanı HTML'i. */
function im_yukleme_sec_pencere(string $csrf): string
{
    $bas = '';
    foreach (im_yukleme_kolonlar() as $k => [$ad, $sayi]) {
        $bas .= '<th scope="col" data-col="' . $k . '"' . ($sayi ? ' class="pf-num"' : '') . '>' . h($ad) . '</th>';
    }
    return '<dialog class="pf-dialog imys-dialog" id="imysDialog" aria-labelledby="imysBaslik">'
        . '<div class="pf-dialog-head"><div><h2 id="imysBaslik">Yükleme seç</h2><p id="imysAlt">Faturası kesilmemiş araç yüklemeleri</p></div>'
        . '<button type="button" class="pf-close" data-imys="kapat" aria-label="Kapat">×</button></div>'
        . '<form class="imys-suz" id="imysSuz" autocomplete="off">'
        . '<label class="imys-bas">Başlangıç<input type="date" name="bas" value="' . h(sfh_yukleme_bas()) . '"></label>'
        . '<label class="imys-belge">Belge No<input type="text" name="belge" inputmode="numeric" maxlength="20" data-buyuk-harf="hayir"></label>'
        . '<label class="imys-ara">Ara<input type="search" name="ara" maxlength="80" placeholder="Cari, parti, plaka"></label>'
        . '<button type="submit" class="pf-getir">Getir</button></form>'
        . '<div class="imys-kap" id="imysKap" tabindex="0" role="region" aria-label="Faturası kesilmemiş yüklemeler">'
        . '<table class="pf-table imys-tablo"><thead><tr>' . $bas . '</tr></thead><tbody id="imysGovde"></tbody></table>'
        . '<div class="imys-bos" id="imysBos" role="status" aria-live="polite">Yükleniyor…</div></div>'
        . '<div class="pf-dialog-foot"><span class="imys-say" id="imysSay"></span>'
        . '<button type="button" class="btn btn-ghost" data-imys="kapat">Kapat</button>'
        . '<button type="button" class="btn btn-primary" id="imysSec" disabled>Seç</button></div>'
        . '<form method="post" action="sebo_fatura_hazirla_kaydet.php" id="imysForm" hidden>' . $csrf
        . '<input type="hidden" name="islem" value="olustur"><input type="hidden" name="yukleme_ref" value=""></form>'
        . '</dialog>';
}
