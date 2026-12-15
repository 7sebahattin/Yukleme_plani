<?php
// =========================================================
// config/sebo_ek_ayna_ui.php — SEBO EK AYNALAR EKRANI (include-only; yalnız fonksiyon bildirir)
// Dört sayfa (sebo_cek_dekontu · sebo_dovizli_cari_fisleri · sebo_stok_donusum_fisleri · sebo_transfer_fisleri) kendi kapısından,
// başlığından ve kurulum denetiminden geçtikten sonra sebo_ek_ayna_ekran($pdo, $modul) çağırır. Salt okunur: düzenleme/silme YOK. YALNIZ GET.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_ek_ayna_core.php';
require_once __DIR__ . '/sebo_alis_core.php';   // sebo_alis_para

/** Sayfa gövdesi (.sebo-sayfa kabının İÇİ): durum, süzgeç, liste ya da ?ref= ayrıntısı. */
function sebo_ek_ayna_ekran(PDO $pdo, string $modul): void
{
    $m = sebo_ek_ayna_moduller()[$modul];
    $url = $m['sayfa'] . '.php';
    $tarihSaat = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
    $gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
    $para = static fn(mixed $v): string => sebo_alis_para($v);
    $paraSifirsiz = static fn(mixed $v): string => (float)($v ?? 0) != 0.0 ? sebo_alis_para($v) : '';
    $ondalik = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, ',', '.'), '0'), ',');
    $kg = static fn(mixed $v): string => $v === null || $v === '' ? '' : number_format((float)$v, 0, ',', '.');
    $cariEkstreCan = muhasebe_sayfa_can('sebo_cari_hareketler');
    /** SEBO kart adı (+ kod); 0 / boş = —. Cari ise ve yetki varsa SEBO cari ekstresine bağlantı. */
    $kart = static function (array $c, string $tur, mixed $ref, bool $kod = false) use ($cariEkstreCan): string {
        if ($ref === null || $ref === '' || (int)$ref <= 0) return '<span class="muted">—</span>';
        $k = $c[$tur][(string)(int)$ref] ?? null;
        if ($k === null) return '<span class="sebo-eksik" title="SEBO kart listesinde yok">#' . (int)$ref . '</span>';
        $ad = h($k['ad'] !== '' ? $k['ad'] : $k['kod']);
        if ($tur === 'cari' && $cariEkstreCan) $ad = '<a href="sebo_cari_hareketler.php?cari=' . (int)$ref . '">' . $ad . '</a>';
        return ($kod && $k['kod'] !== '' ? '<code>' . h($k['kod']) . '</code> ' : '') . $ad;
    };
    $rozet = static fn(array $r): string => sebo_ek_iptal($r) ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '';
    $kullanici = static fn(array $r): string => h(trim((string)($r['user_name'] ?? '')));

    $durum = sebo_ek_ayna_durum($pdo, $modul);
    $kapBas = '<div class="card sebo-palet-durum"><span>Aynada <b>' . $durum['kayit'] . '</b> kayıt</span><span>Son tam okuma: ' . h($tarihSaat($durum['son_tam'])) . '</span></div>';
    if ($durum['son_tam'] === null) {
        $kapBas .= '<div class="card sebo-uyari">Köprü ajanı bu kayıtları henüz okumadı. Okuma, köprü programı 1.10.0 ya da üstü çalıştığında otomatik yapılır; '
            . 'SEBO\'da kayıt değiştikçe (ve günde bir) yeniden okunur.</div>';
    }

    // ---------------------------------------------------------------- Ayrıntı (çek / stok dönüşüm / transfer)
    $ref = isset($_GET['ref']) && is_string($_GET['ref']) && ctype_digit($_GET['ref']) ? (int)$_GET['ref'] : 0;
    if ($ref > 0 && $modul !== 'dovizli_fis') {
        echo '<p><a href="' . h($url) . '">← ' . h($m['ad']) . ' listesi</a></p>';
        if ($modul === 'cek') {
            $y = sebo_cek_detay($pdo, $ref);
            if ($y === null) { echo '<div class="card"><p>Bu SEBO kaydı aynada yok.</p></div>'; return; }
            $b = $y['baslik'];
            $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['hareketler']), [['cari', 'cari_ref'], ['sube', 'sube_ref']]);
            $alinan = (float)$b['giren'] > 0;
            echo '<div class="card sebo-yukleme-baslik"><h2>Çek ' . h((string)$b['evrak_no']) . $rozet($b) . '</h2><dl class="sebo-yukleme-bilgi">'
                . '<div><dt>Tür</dt><dd>' . ($alinan ? 'Alınan (müşteri çeki)' : 'Verilen (kendi / ciro çeki)') . '</dd></div>'
                . '<div><dt>Tutar</dt><dd><b>' . h($para($alinan ? $b['giren'] : $b['cikan'])) . '</b> TL</dd></div>'
                . '<div><dt>Vade</dt><dd>' . h($gun($b['vade'])) . '</dd></div>'
                . '<div><dt>Pozisyon</dt><dd>' . h(sebo_cek_pozisyon_ad($b['pozisyon'])) . '</dd></div>'
                . '<div><dt>' . ($alinan ? 'Alındığı cari' : 'Verildiği cari') . '</dt><dd>' . $kart($c, 'cari', $b['cari_ref'], true) . '</dd></div>'
                . '<div><dt>Dekont tarihi / no</dt><dd>' . h($gun($b['tarih'])) . ' · ' . h((string)$b['belge_no']) . '</dd></div>'
                . '<div><dt>Açıklama</dt><dd>' . h(trim(implode(' · ', array_filter([(string)$b['aciklama'], (string)$b['aciklama2']])))) . '</dd></div>'
                . '<div><dt>Kullanıcı</dt><dd>' . $kullanici($b) . ' · ' . h(trim((string)$b['user_act'])) . '<br><span class="muted">' . h($tarihSaat($b['user_time'])) . '</span></dd></div>'
                . '<div><dt>SEBO Ref</dt><dd><code>' . (int)$b['sebo_ref'] . '</code></dd></div>'
                . '</dl></div>';
            echo '<div class="card"><h3>Hareketler (' . count($y['hareketler']) . ')</h3>';
            if (!$y['hareketler']) { echo '<p class="muted">Hareket yok.</p></div>'; return; }
            echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Tarih</th><th>İşlem</th><th>Cari</th><th>Açıklama</th><th>Kullanıcı</th></tr></thead><tbody>';
            foreach ($y['hareketler'] as $r) {
                $islem = (int)$r['ilkdekont'] === 1 ? 'PORTFÖYE GİRİŞ' : sebo_cek_pozisyon_ad($r['islem_tipi']);
                echo '<tr><td>' . h($gun($r['tarih'])) . '</td><td>' . h($islem) . '</td><td>' . $kart($c, 'cari', $r['cari_ref'], true) . '</td>'
                    . '<td>' . h((string)$r['aciklama']) . '</td><td>' . $kullanici($r) . '</td></tr>';
            }
            echo '</tbody></table></div></div>';
            return;
        }
        $y = sebo_ek_belge_detay($pdo, $modul, $ref);
        if ($y === null) { echo '<div class="card"><p>Bu SEBO kaydı aynada yok.</p></div>'; return; }
        $b = $y['baslik'];
        $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar']),
            [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['sube', 'sube_ref'], ['depo', 'gonderen_depo_ref'], ['depo', 'alan_depo_ref']]);
        echo '<div class="card sebo-yukleme-baslik"><h2>' . h($m['ad']) . ' ' . h((string)($b['belge_no'] ?? '')) . $rozet($b) . '</h2><dl class="sebo-yukleme-bilgi">'
            . '<div><dt>Tarih</dt><dd>' . h($gun($b['tarih'])) . '</dd></div>';
        if ($modul === 'stok_donusum') {
            echo '<div><dt>Girdi ürün</dt><dd>' . $kart($c, 'stok', $b['stok_ref']) . '</dd></div>'
                . '<div><dt>Cari</dt><dd>' . $kart($c, 'cari', $b['cari_ref'], true) . '</dd></div>'
                . '<div><dt>Adet</dt><dd>' . h($kg($b['adet'])) . '</dd></div>'
                . '<div><dt>Daralı / Dara</dt><dd>' . h($kg($b['darali'])) . ' / ' . h($kg($b['dara'])) . ' kg</dd></div>'
                . '<div><dt>Safi</dt><dd><b>' . h($kg($b['safi'])) . '</b> kg</dd></div>'
                . '<div><dt>Fiyat</dt><dd>' . h($ondalik($b['fiyat'])) . '</dd></div>'
                . '<div><dt>Tutar</dt><dd><b>' . h($para($b['tutar'])) . '</b> TL</dd></div>';
        } else {
            echo '<div><dt>Gönderen depo</dt><dd>' . $kart($c, 'depo', $b['gonderen_depo_ref']) . '</dd></div>'
                . '<div><dt>Alan depo</dt><dd>' . $kart($c, 'depo', $b['alan_depo_ref']) . '</dd></div>'
                . '<div><dt>Belge toplamı</dt><dd>' . h($para($b['belge_toplami'])) . ' TL</dd></div>';
        }
        echo '<div><dt>Açıklama</dt><dd>' . h(trim(implode(' · ', array_filter([(string)$b['aciklama'], (string)($b['aciklama2'] ?? '')])))) . '</dd></div>'
            . '<div><dt>Kullanıcı</dt><dd>' . $kullanici($b) . ' · ' . h(trim((string)$b['user_act'])) . '<br><span class="muted">' . h($tarihSaat($b['user_time'])) . '</span></dd></div>'
            . '<div><dt>SEBO Ref</dt><dd><code>' . (int)$b['sebo_ref'] . '</code></dd></div></dl></div>';
        if ($y['denetim']) {
            echo '<div class="card"><h3>Tutarlılık (SEBO kuralı aynada)</h3><ul class="sebo-yukleme-denetim">';
            foreach ($y['denetim'] as $dn) {
                echo '<li class="' . ($dn['ok'] ? 'sebo-ok' : 'sebo-hata') . '">' . ($dn['ok'] ? '✓ ' : '✗ ') . h($dn['ad']) . ' <span class="muted">(' . h($dn['deger']) . ')</span></li>';
            }
            echo '</ul></div>';
        }
        echo '<div class="card"><h3>' . ($modul === 'stok_donusum' ? 'Çıktı ürünler' : 'Satırlar') . ' (' . count($y['satirlar']) . ')</h3>';
        if (!$y['satirlar']) {
            echo '<p class="muted">' . (sebo_ek_iptal($b) ? 'İptal edilen belgenin satırları SEBO\'da silinir.' : 'Satır yok.') . '</p></div>';
            return;
        }
        if ($modul === 'stok_donusum') {
            echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Ürün</th><th>Ambalaj</th><th class="sayi">Adet</th>'
                . '<th class="sayi">Daralı kg</th><th class="sayi">Dara kg</th><th class="sayi">Safi kg</th><th class="sayi">Fiyat</th><th class="sayi">Tutar</th></tr></thead><tbody>';
            foreach ($y['satirlar'] as $r) {
                echo '<tr><td>' . $kart($c, 'stok', $r['stok_ref']) . '</td><td>' . $kart($c, 'ambalaj', $r['ambalaj_ref']) . '</td><td class="sayi">' . h($kg($r['adet'])) . '</td>'
                    . '<td class="sayi">' . h($kg($r['darali'])) . '</td><td class="sayi">' . h($kg($r['dara'])) . '</td><td class="sayi"><b>' . h($kg($r['safi'])) . '</b></td>'
                    . '<td class="sayi">' . h($ondalik($r['fiyat'])) . '</td><td class="sayi">' . h($para($r['tutar'])) . '</td></tr>';
            }
            $top = static fn(string $k): float => array_sum(array_map(static fn(array $r): float => (float)($r[$k] ?? 0), $y['satirlar']));
            echo '</tbody><tfoot><tr><th colspan="2">Satır toplamı</th><th class="sayi">' . h($kg($top('adet'))) . '</th><th class="sayi">' . h($kg($top('darali'))) . '</th>'
                . '<th class="sayi">' . h($kg($top('dara'))) . '</th><th class="sayi">' . h($kg($top('safi'))) . '</th><th></th><th class="sayi">' . h($para($top('tutar'))) . '</th></tr></tfoot></table></div></div>';
            return;
        }
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Ürün</th><th class="sayi">#</th><th class="sayi">Miktar</th><th class="sayi">Adet</th>'
            . '<th class="sayi">Fiyat</th><th class="sayi">Tutar</th><th>Parti / Açıklama</th></tr></thead><tbody>';
        foreach ($y['satirlar'] as $r) {
            echo '<tr><td>' . $kart($c, 'stok', $r['stok_ref']) . '</td><td class="sayi">' . h((string)($r['satir_no'] ?? '')) . '</td><td class="sayi"><b>' . h($kg($r['miktar'])) . '</b></td>'
                . '<td class="sayi">' . h($paraSifirsiz($r['adet']) === '' ? '' : $kg($r['adet'])) . '</td><td class="sayi">' . h($ondalik($r['fiyat'])) . '</td>'
                . '<td class="sayi">' . h($paraSifirsiz($r['net_tutar'])) . '</td><td>' . h(trim(implode(' · ', array_filter([(string)$r['parti_no'], (string)$r['aciklama']])))) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
        return;
    }

    // ---------------------------------------------------------------- Liste
    echo $kapBas;
    $f = sebo_ek_suzgec($_GET, $modul === 'cek' ? null : 365);
    $sonuc = match ($modul) {
        'cek' => sebo_cek_liste($pdo, $f),
        'dovizli_fis' => sebo_dovizli_liste($pdo, $f),
        default => sebo_ek_belge_liste($pdo, $modul, $f),
    };
    $durumSec = match ($modul) {
        'cek' => ['' => 'Tümü', 'portfoy' => 'Portföyde', 'kapali' => 'Tahsil / ciro / iade', 'alinan' => 'Alınan çekler', 'verilen' => 'Verilen çekler'],
        'dovizli_fis' => ['' => 'Tümü'] + array_combine($sonuc['pbler'], $sonuc['pbler']),
        default => null,
    };
    $secHtml = '';
    if ($durumSec !== null) {
        foreach ($durumSec as $k => $ad) $secHtml .= '<option value="' . h((string)$k) . '"' . ($f['durum'] === (string)$k ? ' selected' : '') . '>' . h($ad) . '</option>';
    }
    echo '<form method="get" class="card sebo-suzgec sebo-palet-suzgec">'
        . '<label>Başlangıç <input type="date" name="bas" value="' . h($f['bas']) . '"></label>'
        . '<label>Bitiş <input type="date" name="bit" value="' . h($f['bit']) . '"></label>'
        . '<label>Belge no <input type="text" name="belge" value="' . h($f['belge']) . '" inputmode="numeric" maxlength="9" data-buyuk-harf="hayir"></label>'
        . '<label>' . ($modul === 'cek' ? 'Cari / çek no' : ($modul === 'transfer' ? 'Açıklama' : 'Cari / açıklama')) . ' <input type="search" name="ara" value="' . h($f['ara']) . '" maxlength="60"></label>'
        . ($durumSec !== null ? '<label>' . ($modul === 'cek' ? 'Durum' : 'Para birimi') . ' <select name="durum">' . $secHtml . '</select></label>' : '')
        . '<button class="btn btn-primary" type="submit">Getir</button></form>';

    $l = $sonuc;
    $sayfaSay = max(1, (int)ceil($l['adet'] / SEBO_EK_AYNA_SAYFA));
    $sayfaYazi = $sayfaSay > 1 ? ' · sayfa ' . $f['sayfa'] . ' / ' . $sayfaSay : '';
    $c = sebo_palet_kart_cozum($pdo, $l['satirlar'], [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['depo', 'gonderen_depo_ref'], ['depo', 'alan_depo_ref']]);
    echo '<div class="card">';
    if ($modul === 'cek') {
        $t = $l['toplam'];
        echo '<p class="muted sebo-palet-ozet">' . $l['adet'] . ' çek' . $sayfaYazi . ' · alınan <b>' . h($para($t['alinan'])) . '</b> (portföyde ' . h($para($t['portfoy_alinan'])) . ')'
            . ' · verilen <b>' . h($para($t['verilen'])) . '</b> (portföyde ' . h($para($t['portfoy_verilen'])) . ') TL</p>';
    } elseif ($modul === 'dovizli_fis') {
        $parca = [];
        foreach ($l['toplam'] as $pb => $t) $parca[] = '<b>' . h($pb) . '</b> giren ' . h($para($t['giren'])) . ($t['cikan'] != 0.0 ? ' · çıkan ' . h($para($t['cikan'])) : '');
        echo '<p class="muted sebo-palet-ozet">' . $l['adet'] . ' fiş' . $sayfaYazi . ($parca ? ' · ' . implode(' · ', $parca) : '') . '</p>';
    } elseif ($modul === 'stok_donusum') {
        $t = $l['toplam'];
        echo '<p class="muted sebo-palet-ozet">' . $l['adet'] . ' fiş' . $sayfaYazi . ' · girdi <b>' . h($kg($t['safi'] ?? 0)) . '</b> kg · ' . h($kg($t['adet'] ?? 0)) . ' adet · tutar <b>' . h($para($t['tutar'] ?? 0)) . '</b> TL</p>';
    } else {
        $t = $l['toplam'];
        echo '<p class="muted sebo-palet-ozet">' . $l['adet'] . ' fiş' . $sayfaYazi . ' · taşınan miktar <b>' . h($kg($t['miktar'] ?? 0)) . '</b></p>';
    }
    if (!$l['satirlar']) {
        echo '<p class="muted">Bu süzgeçte kayıt yok. Tarih aralığını genişletin ya da belge numarasıyla arayın.</p></div>';
    } else {
        $bag = static fn(array $r, string $metin): string => '<a href="' . h($url) . '?ref=' . (int)$r['sebo_ref'] . '">' . h($metin !== '' ? $metin : '#' . (int)$r['sebo_ref']) . '</a>';
        $sinif = static fn(array $r): string => sebo_ek_iptal($r) ? ' class="sebo-iptal"' : '';
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sebo-alis-tablo"><thead><tr>';
        if ($modul === 'cek') {
            echo '<th>Vade</th><th>Çek No</th><th>Tür</th><th>Cari</th><th class="sayi">Tutar</th><th>Pozisyon</th><th>Dekont</th><th>Açıklama</th><th>Kullanıcı</th></tr></thead><tbody>';
            foreach ($l['satirlar'] as $r) {
                $alinan = (float)$r['giren'] > 0;
                $poz = $r['pozisyon'] === null ? '<span class="sebo-rozet sebo-cevrimici">PORTFÖYDE</span>' : '<span class="sebo-rozet">' . h(sebo_cek_pozisyon_ad($r['pozisyon'])) . '</span>';
                echo '<tr' . $sinif($r) . '><td>' . h($gun($r['vade'])) . '</td><td>' . $bag($r, (string)$r['evrak_no']) . $rozet($r) . '</td><td>' . ($alinan ? 'Alınan' : 'Verilen') . '</td>'
                    . '<td class="sebo-unvan">' . $kart($c, 'cari', $r['cari_ref'], true) . '</td><td class="sayi"><b>' . h($para($alinan ? $r['giren'] : $r['cikan'])) . '</b></td>'
                    . '<td>' . $poz . '</td><td>' . h($gun($r['tarih'])) . ' · ' . h((string)$r['belge_no']) . '</td><td>' . h((string)$r['aciklama']) . '</td><td>' . $kullanici($r) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        } elseif ($modul === 'dovizli_fis') {
            echo '<th>Tarih</th><th class="sayi">Belge No</th><th>Cari</th><th>Açıklama</th><th>Para Birimi</th><th class="sayi">Giren (cari alacak)</th>'
                . '<th class="sayi">Çıkan (cari borç)</th><th class="sayi">Kur</th><th>Kullanıcı</th></tr></thead><tbody>';
            foreach ($l['satirlar'] as $r) {
                $ek = (int)$r['etkisiz'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">Etkisiz</span>' : '';
                echo '<tr' . $sinif($r) . '><td>' . h($gun($r['tarih'])) . '</td><td class="sayi">' . h((string)$r['belge_no']) . $rozet($r) . $ek . '</td>'
                    . '<td class="sebo-unvan">' . $kart($c, 'cari', $r['cari_ref'], true) . '</td><td>' . h(trim(implode(' · ', array_filter([(string)$r['aciklama'], (string)$r['aciklama2']])))) . '</td>'
                    . '<td>' . h((string)$r['pb']) . '</td><td class="sayi">' . h($paraSifirsiz($r['giren'])) . '</td><td class="sayi">' . h($paraSifirsiz($r['cikan'])) . '</td>'
                    . '<td class="sayi">' . ((float)$r['dov_kuru'] != 1.0 ? h($ondalik($r['dov_kuru'])) : '') . '</td><td>' . $kullanici($r) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        } elseif ($modul === 'stok_donusum') {
            echo '<th>Tarih</th><th class="sayi">Belge No</th><th>Girdi Ürün</th><th>Cari</th><th class="sayi">Adet</th><th class="sayi">Safi kg</th><th class="sayi">Fiyat</th>'
                . '<th class="sayi">Tutar</th><th class="sayi">Çıktı Satırı</th><th>Kullanıcı</th></tr></thead><tbody>';
            foreach ($l['satirlar'] as $r) {
                echo '<tr' . $sinif($r) . '><td>' . h($gun($r['tarih'])) . '</td><td class="sayi">' . $bag($r, (string)$r['belge_no']) . $rozet($r) . '</td>'
                    . '<td>' . $kart($c, 'stok', $r['stok_ref']) . '</td><td class="sebo-unvan">' . $kart($c, 'cari', $r['cari_ref'], true) . '</td>'
                    . '<td class="sayi">' . h($kg($r['adet'])) . '</td><td class="sayi"><b>' . h($kg($r['safi'])) . '</b></td><td class="sayi">' . h($ondalik($r['fiyat'])) . '</td>'
                    . '<td class="sayi">' . h($para($r['tutar'])) . '</td><td class="sayi">' . (int)$r['satir_say'] . '</td><td>' . $kullanici($r) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        } else {
            echo '<th>Tarih</th><th class="sayi">Belge No</th><th>Gönderen Depo</th><th>Alan Depo</th><th class="sayi">Satır</th><th class="sayi">Miktar</th>'
                . '<th class="sayi">Tutar</th><th>Açıklama</th><th>Kullanıcı</th></tr></thead><tbody>';
            foreach ($l['satirlar'] as $r) {
                echo '<tr' . $sinif($r) . '><td>' . h($gun($r['tarih'])) . '</td><td class="sayi">' . $bag($r, (string)$r['belge_no']) . $rozet($r) . '</td>'
                    . '<td>' . $kart($c, 'depo', $r['gonderen_depo_ref']) . '</td><td>' . $kart($c, 'depo', $r['alan_depo_ref']) . '</td>'
                    . '<td class="sayi">' . (int)$r['satir_say'] . '</td><td class="sayi"><b>' . h($kg($r['miktar_toplam'])) . '</b></td>'
                    . '<td class="sayi">' . h($paraSifirsiz($r['belge_toplami'])) . '</td><td>' . h((string)$r['aciklama']) . '</td><td>' . $kullanici($r) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($sayfaSay > 1) {
            $q = static fn(int $s): string => $url . '?' . http_build_query(array_filter(['bas' => $f['bas'], 'bit' => $f['bit'], 'belge' => $f['belge'], 'ara' => $f['ara'],
                'durum' => $f['durum'], 'sayfa' => $s], static fn($v) => $v !== null && $v !== '') + (array_key_exists('bas', $_GET) && $f['bas'] === '' ? ['bas' => ''] : []));
            echo '<nav class="sebo-sayfalama" aria-label="Sayfalar">'
                . ($f['sayfa'] > 1 ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] - 1)) . '">← Önceki</a>' : '')
                . ($f['sayfa'] < $sayfaSay ? '<a class="btn btn-sm" href="' . h($q($f['sayfa'] + 1)) . '">Sonraki →</a>' : '') . '</nav>';
        }
        echo '</div>';
    }
    echo '<p class="muted">' . match ($modul) {
        'cek' => 'Pozisyon SEBO kuralıyla bulunur: çekin ilk dekontu dışındaki EN SON hareketi (tahsil, ciro, iade…); hareket yoksa çek portföydedir. Toplamlar iptal edilen çekleri kapsamaz (TL).',
        'dovizli_fis' => 'Tutarlar belgenin para biriminde (SEBO dövizli fişte kuru çoğunlukla 1 tutar); bu yüzden toplamlar para birimine göre ayrıdır. Giren = carinin alacağı, çıkan = carinin borcu. Toplamlar iptal ve etkisiz fişleri kapsamaz.',
        'stok_donusum' => 'Stok dönüşüm: girdi ürün (başlık) çıktı ürünlere (satırlar) ayrılır; SEBO kuralı başlık adet / safi / tutarının satır toplamlarına eşit olmasıdır. Toplamlar iptal edilenleri kapsamaz.',
        default => 'Transfer fişi depodan depoya taşımadır; SEBO çoğunlukla fiyatsız tutar (tutar 0). Miktar satırlardan toplanır; iptal edilen fişler toplama girmez.',
    } . '</p>';
}
