<?php
// =========================================================
// ihracat_maliyet.php — Operasyon › İhracat ve Maliyet (v711): SEBO "İhracat Faturası / Maliyet" ekranının ikizi. YALNIZ GET.
//   ?sekme=faturalar (varsayılan) SEBO'daki ihracat faturaları: özet kartları, süzgeç, tüm satır tıklanır (telefonda kart)
//                                 süzgeç ?bas=&bit= (varsayılan son 30 gün) · ?belge= · ?fatura= · ?cari= · ?takip= · ?doviz= · ?maliyetsiz=1 · ?silinen=1 · ?sayfa=
//   ?sekme=yuklemeler&bas=        faturası kesilmemiş araç yüklemeleri → "Fatura aç" (yerel taslak)
//   ?sekme=taslaklar              bizde bekleyen taslaklar (yeni fatura + SEBO faturasının düzeltmesi)
//   ?ref=N                        fatura: Genel / Belge / Sevk, satırlar (maliyet fiyatı, satır maliyeti, satır K/Z), satır maliyet dağılımı,
//                                 partiler, toplamlar (K/Z KDV dahil), maliyet dökümü A/B/C/D/E. "Düzenle" → düzeltme taslağı.
//   ?taslak=N                     taslak: fire, satış fiyatı/tutarı, maliyet fiyatı/tutarı (D'de miktar) düzenlenir, Kaydet.
// Eski iki sayfa buraya yönlendirir: sebo_ihracat_faturalari.php (?ref) · sebo_fatura_hazirla.php (?id → ?taslak, ?sekme).
// Yazma: sebo_fatura_hazirla_kaydet.php (TEK uç; yalnız yerel taslak tabloları). SEBO'ya ve aynaya HİÇBİR ŞEY yazılmaz.
// Kapı: im_can() = Roller › muhasebe.sebo_ihracat_faturalari.read YA DA muhasebe.sebo_fatura_hazirla.read (ikisi de VARSAYILAN KAPALI).
//   Faturalar sekmesi / ?ref: sebo_ihracat_faturalari.read · Maliyet: ui.sebo.fatura_maliyet ya da taslak yetkisi ·
//   Taslak: sebo_fatura_hazirla.read (+ create/edit/delete).
// Kurallar: config/ihracat_maliyet_core.php
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/sebo_kopru_core.php';
require_once __DIR__ . '/config/ihracat_maliyet_core.php';
require_once __DIR__ . '/config/ihracat_maliyet_ekran.php';
require_once __DIR__ . '/config/sebo_fatura_yaz.php';
$auth_user = require_login();
if (!im_can()) { forbidden(); }
header('Cache-Control: no-store');
$pdo = db();

$faturaHazir = sebo_kopru_hazir($pdo) && sebo_fatura_hazir($pdo);
$faturaCan = im_fatura_can();
$taslakCan = sfh_can() && $faturaHazir && sfh_hazir($pdo);   // taslak tabloları yoksa yalnız faturalar görünür
$maliyetCan = im_maliyet_can();
$seboMaliyetCan = sebo_fatura_maliyet_can();
$createCan = $taslakCan && sfh_islem_can('create');
$seboYazCan = $taslakCan && sfy_can() && $faturaCan && $seboMaliyetCan && sfy_acik($pdo);
$editCan = $taslakCan && sfh_islem_can('edit');
$deleteCan = $taslakCan && sfh_islem_can('delete');
$csrf = '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
$gun = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y', (int)strtotime((string)$t));
$tarihSaat = static fn(?string $t): string => ($t ?? '') === '' ? '—' : date('d.m.Y H:i', (int)strtotime((string)$t));
$para = static fn(mixed $v): string => sebo_fatura_para($v);
$ondalik = static fn(mixed $v, int $hane = 4): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, $hane, ',', '.'), '0'), ',');
$giris = static fn(mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 4, ',', ''), '0'), ',');
$kg = static fn(mixed $v): string => sebo_palet_kg($v);
$maliyetYokRozet = '<span class="sebo-rozet sebo-gecikmeli" title="Maliyeti girilmemiş">maliyet yok</span>';
$kurYokRozet = '<span class="sebo-rozet sebo-gecikmeli" title="Kur girilmemiş">kur yok</span>';
$fiyatYokRozet = '<span class="sebo-rozet sebo-gecikmeli" title="Satış fiyatı boş satır var">fiyat yok</span>';
$kz = static function (?float $v, string $durum = 'kur_yok') use ($maliyetYokRozet, $kurYokRozet, $fiyatYokRozet): string {
    if ($v === null) {
        if ($durum === 'maliyet_yok') return $maliyetYokRozet;
        if ($durum === 'fiyat_yok') return $fiyatYokRozet;
        return $kurYokRozet;
    }
    return '<span class="' . ($v < 0 ? 'im-eksi' : 'im-arti') . '">' . h(sebo_fatura_para($v)) . '</span>';
};
$kartAd = static function (array $c, string $tur, mixed $ref): string {
    if ($ref === null || $ref === '' || (int)$ref <= 0) return '<span class="muted">—</span>';
    $k = $c[$tur][(string)(int)$ref] ?? null;
    return $k === null ? '<span class="sebo-eksik" title="Kart listesinde yok">#' . (int)$ref . '</span>' : h($k['ad'] !== '' ? $k['ad'] : $k['kod']);
};
$doviz = static fn(array $r): string => (string)($r['dov_kodu'] ?? '') !== '' ? (string)$r['dov_kodu'] : ((int)($r['dov_ref'] ?? 0) > 0 ? '#' . (int)$r['dov_ref'] : '');
$no = static fn(mixed $v): string => (int)($v ?? 0) > 0 ? (string)(int)$v : '';
$eksik = '<span class="im-eksik" title="SEBO\'da var, köprü henüz getirmiyor">eksik</span>';
$kartMetin = static function (array $c, string $tur, mixed $ref): string {   // kart adı düz metin (HTML'siz); kart yoksa boş
    $k = $c[$tur][(string)(int)$ref] ?? null;
    return $k === null ? '' : ($k['ad'] !== '' ? $k['ad'] : $k['kod']);
};
$satirNotu = '<p class="muted im-not">Satır K/Z, satır tutarından satır maliyeti çıkınca kalandır. KDV ve özel maliyet satıra dağılmaz, palet maliyeti ürünün her satırına yazılır; faturanın K/Z\'si Toplam\'dadır.</p>';
$ykBagla = static function (int $ref, string $etiket): string {
    if ($ref <= 0) return h($etiket);
    if (function_exists('sebo_ye_gorebilir') && sebo_ye_gorebilir()) return '<a href="record_view.php?sebo=' . $ref . '">' . h($etiket) . '</a>';
    if (muhasebe_sayfa_can('sebo_yukleme_fisleri')) return '<a href="sebo_yukleme_fisleri.php?ref=' . $ref . '">' . h($etiket) . '</a>';
    return h($etiket);
};

$tNo = (int)($_GET['taslak'] ?? 0);   // gönderimi biten taslak çıktıdan ÖNCE sonlandırılır; yazılan düzeltmede taslak kalkar, faturaya gidilir
if ($tNo > 0 && $taslakCan && sfh_hazir($pdo) && ($eskiT = sfh_taslak_getir($pdo, $tNo)) !== null && $eskiT['taslak']['durum'] === 'gidiyor') {
    sfy_toparla($pdo, $tNo);
    if (sfh_taslak_getir($pdo, $tNo) === null) {
        set_flash('success', 'Düzeltme SEBO\'daki faturaya yazıldı.');
        header('Location: ' . im_url(['ref' => (int)$eskiT['taslak']['sebo_ref']]), true, 303);
        exit;
    }
}
$taslakId = isset($_GET['taslak']) && is_string($_GET['taslak']) && ctype_digit($_GET['taslak']) ? (int)$_GET['taslak'] : 0;
$ref = isset($_GET['ref']) && is_string($_GET['ref']) && ctype_digit($_GET['ref']) ? (int)$_GET['ref'] : 0;

if ($faturaHazir && ($faturaCan || $taslakCan) && $ref <= 0 && $taslakId <= 0) {
    require_once __DIR__ . '/config/ihracat_maliyet_liste.php';
    im_liste_calistir($pdo, [
        'auth_user'       => $auth_user,
        'faturaCan'       => $faturaCan,
        'taslakCan'       => $taslakCan,
        'seboMaliyetCan'  => $seboMaliyetCan,
        'createCan'       => $createCan,
        'csrf'            => $csrf,
        'gun'             => $gun,
        'tarihSaat'       => $tarihSaat,
        'para'            => $para,
        'kg'              => $kg,
        'kz'              => $kz,
        'maliyetYokRozet' => $maliyetYokRozet,
        'kurYokRozet'     => $kurYokRozet,
        'kartAd'          => $kartAd,
        'doviz'           => $doviz,
        'no'              => $no,
        'ykBagla'         => $ykBagla,
    ]);
}

render_header('İhracat ve Maliyet');
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<link rel="stylesheet" href="assets/ihracat_maliyet.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa im-sayfa">';
render_flash();

if (!$faturaHazir || (!$faturaCan && !$taslakCan)) {
    echo '<div class="sebo-baslik"><h1>İhracat ve Maliyet</h1></div>';
    echo '<div class="card"><h2>Kurulum gerekli</h2><p>İhracat faturası aynası ya da taslak tabloları kurulmamış. Yönetici: Şema Migrasyon › <b>SEBO Köprüsü</b> kartı.</p>'
        . (is_admin() ? '<p><a class="btn btn-primary" href="migrate.php#sebo-kopru">Şema Migrasyon › SEBO Köprüsü</a></p>' : '') . '</div></div>';
    render_footer();
    exit;
}

// ================================================================ Fatura (SEBO'daki)
$yazdirMenu = static function (string $tabanUrl, bool $maliyetSec, bool $taslakMi = false): string {
    $sec = '<a href="' . h($tabanUrl) . '" target="_blank" rel="noopener" data-im-yazdir-link>Fatura</a>';
    if ($maliyetSec) {
        $sec .= '<a href="' . h($tabanUrl . '&maliyet=1') . '" target="_blank" rel="noopener" data-im-yazdir-link>Fatura + maliyet dökümü</a>';
    }
    if ($taslakMi) {
        $sec .= '<p class="im-yazdir-not" data-im-yazdir-kirli-not hidden>Kaydedilmiş hâli yazdırılır.</p>';
    }
    return '<details class="im-yazdir-menu"><summary class="btn btn-sm">Yazdır ▾</summary><div class="im-yazdir-liste" role="menu">' . $sec . '</div></details>';
};
if ($ref > 0) {
    if (!$faturaCan) { forbidden(); }
    $maliyetCan = $seboMaliyetCan;   // SEBO faturasının maliyeti yalnız İçerik › maliyet anahtarıyla (taslak yetkisi yetmez)
    $y = sebo_fatura_detay($pdo, $ref);
    $donBtn = '<a class="btn btn-sm" href="' . h(im_url()) . '" data-im-geri="liste">Listeye dön</a>';
    if ($y === null) {
        echo '<div class="card"><p>Bu fatura aynada yok.</p><p>' . $donBtn . '</p></div></div>';
        render_footer();
        exit;
    }
    $b = $y['baslik'];
    $dv = $doviz($b);
    $mal = $maliyetCan ? $y['maliyet'] : [];
    $c = sebo_palet_kart_cozum($pdo, array_merge([$b], $y['satirlar'], $mal), sebo_fatura_kart_alanlari());
    $yuk = im_fatura_yuklemeleri($pdo, $ref);
    $ykEtiketler = im_yukleme_etiketleri($pdo, $yuk);
    $duzId = $taslakCan ? im_duzeltme_taslak_id($pdo, $ref) : null;
    $etkin = (int)$b['silindi'] === 0 && (int)$b['iptal'] === 0;
    $cariAd = (static function () use ($c, $b): string {
        $k = $c['cari'][(string)(int)($b['cari_ref'] ?? 0)] ?? null;
        return $k === null ? 'Cari #' . (int)($b['cari_ref'] ?? 0) : ($k['ad'] !== '' ? $k['ad'] : $k['kod']);
    })();

    // Başlık + düğmeler
    $dugmeler = '';
    if ($maliyetCan) $dugmeler .= '<a class="btn btn-sm" href="#im-maliyet">Maliyetler</a>';
    $dugmeler .= $yazdirMenu('ihracat_maliyet_yazdir.php?ref=' . $ref, $maliyetCan, false);
    if ($duzId !== null) {
        $dugmeler .= '<a class="btn btn-sm btn-primary" href="' . h(im_url(['taslak' => $duzId])) . '">Düzeltme taslağını aç</a>';
    } elseif ($createCan && $seboMaliyetCan && $etkin) {   // uç da maliyet içerik anahtarı ister
        $dugmeler .= '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form">' . $csrf
            . '<input type="hidden" name="islem" value="duzelt"><input type="hidden" name="fatura_ref" value="' . $ref . '">'
            . '<button type="submit" class="btn btn-sm btn-primary">Düzenle</button></form>';
    }
    $sdurum = $taslakCan ? sfy_durumu($pdo, $ref) : null;
    if ($seboYazCan && $etkin && sfh_islem_can('delete') && !($sdurum['bekliyor'] ?? false)) {
        $dugmeler .= '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form" data-onay="Bu fatura SEBO\'da İPTAL edilecek; satırları ve maliyet dökümü SEBO\'da silinir. Devam edilsin mi?">' . $csrf
            . '<input type="hidden" name="islem" value="sebo_iptal"><input type="hidden" name="fatura_ref" value="' . $ref . '">'
            . '<button type="submit" class="btn btn-sm btn-danger">SEBO\'da iptal et</button></form>';
    }
    $belgeNo = trim((string)($b['belge_no'] ?? ''));
    $yukMetin = implode(' · ', array_map(static fn(int $r): string => $ykBagla($r, $ykEtiketler[$r] ?? ('Araç yüklemesi #' . $r)), $yuk));
    echo im_ekran_ust('Fatura ' . h($belgeNo !== '' ? $belgeNo : '#' . (int)$b['sebo_ref'])
            . ((int)$b['iptal'] === 1 ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '') . ((int)$b['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">Silindi</span>' : ''),
        ($yukMetin !== '' ? $yukMetin . ' · ' : '') . h(trim((string)$b['user_act']) !== '' ? trim((string)$b['user_act']) : 'İşlem') . ' ' . h((string)$b['user_name']) . ' ' . h($tarihSaat($b['user_time'])),
        $dugmeler . $donBtn);
    if ($sdurum !== null) echo '<div class="card sebo-uyari" role="status">' . h($sdurum['metin']) . '</div>';
    if ($duzId !== null) echo '<div class="card sebo-uyari">Bu faturanın bizde bir düzeltme taslağı var. Taslaktan “SEBO\'ya gönder” denene dek kesilmiş fatura aşağıdaki gibidir.</div>';

    echo im_ekran_belge($cariAd, $gun($b['tarih']),
        im_ekran_alan('Cari', h($cariAd), 'im-genis') . im_ekran_alan('Tarih', h($gun($b['tarih']))) . im_ekran_alan('Fatura No (Logo)', h($no($b['fatura_no'])))
        . im_ekran_alan('Döviz', h($dv)) . im_ekran_alan('Kur', $b['dov_kuru'] === null ? '' : h($ondalik($b['dov_kuru'])))
        . im_ekran_alan('Gönderici', h((string)$b['gonderici'])) . im_ekran_alan('Teslim kodu', h((string)$b['teslim_kodu'])) . im_ekran_alan('Gönderim şekli', h(im_gonderim_metin($b['gonderim_sekli'] ?? null)))
        . im_ekran_alan('Çıkış yeri', h((string)$b['cikis_yeri'])) . im_ekran_alan('Teslim yeri', h((string)$b['teslim_yeri'])) . im_ekran_alan('Avans (Cash)', (float)($b['avans'] ?? 0) != 0.0 ? h($para($b['avans'])) : '')
        . im_ekran_alan('GÇB No', h((string)$b['gcb_no'])) . im_ekran_alan('Takip No', h((string)$b['takip_no'])) . im_ekran_alan('Açıklama', h((string)$b['aciklama']), 'im-genis')
        . im_ekran_alan('Şehir / Ülke', $eksik) . im_ekran_alan('Şube', (int)($b['sube_ref'] ?? 0) > 0 ? $kartAd($c, 'sube', $b['sube_ref']) : '') . im_ekran_alan('Ref', (string)(int)$b['sebo_ref']));

    // Satırlar
    $malToplamSatir = array_sum(array_map(static fn(array $m): float => (float)($m['tutar'] ?? 0), $mal));
    $satirMaliyetYok = $maliyetCan && (!$mal || (im_maliyet_yok($b) && $malToplamSatir == 0.0));
    $dag = ($maliyetCan && !$satirMaliyetYok) ? im_satir_dagilim($b, $y['satirlar'], $mal) : [];
    $dagGoster = $maliyetCan && !$satirMaliyetYok && $dag;
    echo '<div class="card"><h3>Satırlar <span class="muted">· ' . count($y['satirlar']) . '</span></h3>';
    if (!$y['satirlar']) {
        echo '<p class="muted">' . ((int)$b['iptal'] === 1 ? 'İptal edilen faturanın satırları silinir.' : 'Satır yok.') . '</p></div>';
    } else {
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart im-satirlar" data-im-dagilim-tablo><thead><tr>'
            . '<th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Net KG</th>'
            . '<th class="sayi">Fire</th><th class="sayi">Fatura KG</th><th class="sayi">Fiyat (' . h($dv) . ')</th><th class="sayi">Tutar (' . h($dv) . ')</th>'
            . ($maliyetCan ? '<th class="sayi">Maliyet fiyatı</th><th class="sayi">Satır K/Z</th>' : '') . ($dagGoster ? '<th class="im-h-dagilim"></th>' : '') . '</tr></thead><tbody>';
        $serit = '';
        foreach ($y['satirlar'] as $i => $r) {
            $d = $dagGoster ? ($dag[im_satir_anahtar($r)] ?? null) : null;
            $kzMetin = $d === null ? '' : ($d['kz'] === null ? 'kur yok' : $para($d['kz']));
            if ($i === 0 && $d !== null) {
                $eTop = array_sum(array_map(static fn(array $m): float => $m['grubu'] === 'E' ? (float)$m['tutar'] : 0.0, $mal));
                $serit = im_ekran_serit($d, $kartMetin($c, 'stok', $r['stok_ref']), [], $eTop);
            }
            $malHucre = '';
            if ($maliyetCan) {
                $malHucre = $satirMaliyetYok
                    ? '<td class="sayi"><span class="muted">—</span></td><td class="sayi">' . (sebo_fatura_kur_yok($b) ? $kurYokRozet : $maliyetYokRozet) . '</td>'
                    : '<td class="sayi">' . ($d === null ? '' : h($ondalik($d['fiyat']))) . '</td><td class="sayi">' . ($d === null ? '' : $kz($d['kz'], 'kur_yok')) . '</td>';
            }
            echo '<tr' . ($d !== null ? ' class="im-secilir' . ($i === 0 ? ' im-secili' : '') . '" tabindex="0"' : '') . im_ekran_satir_veri($d, $kartMetin($c, 'stok', $r['stok_ref']), [], $kzMetin) . '>'
                . '<td>' . $kartAd($c, 'stok', $r['stok_ref']) . '</td><td>' . $kartAd($c, 'ambalaj', $r['ambalaj_ref']) . '</td>'
                . '<td class="sayi im-h-uc">' . h($kg($r['palet'])) . '</td><td class="sayi im-h-uc">' . h($kg($r['adet'])) . '</td>'
                . '<td class="sayi im-h-uc">' . h($kg($r['safi'])) . '</td><td class="sayi">' . h($kg($r['fire'])) . '</td><td class="sayi"><b>' . h($kg($r['net'])) . '</b></td>'
                . '<td class="sayi">' . h($ondalik($r['fiyat'])) . '</td><td class="sayi">' . h($para($r['tutar'])) . '</td>'
                . $malHucre . ($dagGoster ? im_ekran_satir_kutulari($d, []) : '') . '</tr>';
        }
        echo '</tbody><tfoot><tr><th colspan="2">Toplam</th><th class="sayi">' . h($kg($b['palet'])) . '</th><th class="sayi">' . h($kg($b['adet'])) . '</th>'
            . '<th class="sayi">' . h($kg($b['safi'])) . '</th><th class="sayi">' . h($kg($b['fire'])) . '</th><th class="sayi">' . h($kg($b['net'])) . '</th>'
            . '<th></th><th class="sayi">' . h($para($b['tutar'])) . '</th>'
            . ($maliyetCan ? '<th></th><th></th>' : '') . ($dagGoster ? '<th class="im-h-dagilim"></th>' : '') . '</tr></tfoot></table></div>'
            . $serit . ($dagGoster ? $satirNotu : '') . '</div>';
    }

    // Miktarlar + Partiler (solda), Toplam (sağda)
    $partiler = $yuk ? im_partiler_yuklemeler($pdo, $yuk) : [];
    $cp = $partiler ? sebo_palet_kart_cozum($pdo, $partiler, [['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref']]) : [];
    $kurYok = sebo_fatura_kur_yok($b);
    echo '<div class="im-iki"><div class="im-iki-sol">' . im_ekran_miktarlar([
            'Palet' => [$kg($b['palet']), '', im_ekran_palet_notu($y['satirlar'], $b['palet'])], 'Adet' => [$kg($b['adet']), '', ''],
            'Brüt KG' => [$kg($b['darali']), '', ''], 'Dara KG' => [$kg($b['dara']), '', ''], 'Net KG' => [$kg($b['safi']), '', ''],
            'Fire' => [$kg($b['fire']), '', ''], 'Fatura KG' => [$kg($b['net']), '', ''],
        ]) . im_ekran_partiler($partiler, count($yuk) > 1, static fn(mixed $r): string => $kartAd($cp, 'stok', $r), static fn(mixed $r): string => $kartAd($cp, 'ambalaj', $r)) . '</div>'
        . '<section class="card im-toplam-kart"><h3>Toplam</h3><dl class="im-toplam">'
        . '<div><dt>Tutar</dt><dd>' . h($para($b['tutar'])) . ' ' . h($dv) . '</dd></div>'
        . '<div class="im-baskida-yok"><dt>Masraf</dt><dd>' . $eksik . '</dd></div>'
        . '<div><dt>KDV %' . h(sebo_fatura_oran($b['kdv_orani'])) . '</dt><dd>' . h($para($b['kdv_tutari'])) . '</dd></div>'
        . '<div class="im-vurgu"><dt>Tutar (TL)</dt><dd>' . ($kurYok ? $kurYokRozet : h($para(sebo_fatura_tl_tutar($b)))) . '</dd></div>'
        . ($maliyetCan ? '<div><dt>Maliyet (TL)</dt><dd>' . (im_maliyet_yok($b) ? $maliyetYokRozet : h($para($b['maliyet_tutar']))) . '</dd></div>'
            . '<div class="im-vurgu im-kz"><dt>K/Z (TL)</dt><dd>' . $kz(im_kz($b), im_kz_durum($b)) . '</dd></div>' : '')
        . '</dl>' . ($maliyetCan ? '<p class="muted im-not">K/Z = Tutar (TL, KDV dahil) − Maliyet.</p>' : '')
        . '<p class="muted im-not im-baskida-yok"><span class="im-eksik">eksik</span> yazan kutular henüz gelmiyor.</p></section></div>';

    // Maliyet dökümü
    if ($maliyetCan) {
        $gruplar = sebo_fatura_maliyet_gruplari($mal);
        echo '<div class="card" id="im-maliyet"><h3>Maliyet <span class="muted">(TL · kalemleri görmek için gruba dokunun)</span></h3>';
        if (!$gruplar) {
            echo '<p class="muted">Bu faturada maliyet satırı yok.</p>';
        } else {
            echo '<ul class="sebo-fatura-mozet">';
            foreach ($gruplar as $g) echo '<li><span>' . h($g['ad']) . '</span><b>' . h($para($g['tutar'])) . '</b></li>';
            echo '<li class="sebo-fatura-mtoplam"><span>Toplam</span><b>' . h($para(array_sum(array_column($gruplar, 'tutar')))) . '</b></li></ul>';
            foreach ($gruplar as $kod => $g) {
                $tanimTur = match ($kod) { 'B' => 'ambalaj', 'C' => 'palet', default => '' };
                echo '<details class="sebo-fatura-grup"><summary>' . h($kod . ' · ' . $g['ad']) . ' <span class="muted">· ' . count($g['satirlar']) . ' kalem · ' . h($para($g['tutar'])) . ' TL</span></summary>'
                    . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr>'
                    . '<th>Kalem</th><th>Ürün</th>' . ($tanimTur !== '' ? '<th>' . ($tanimTur === 'ambalaj' ? 'Ambalaj' : 'Palet') . '</th>' : '')
                    . '<th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi">Tutar</th><th class="sayi">Hesaplanan fiyat</th></tr></thead><tbody>';
                foreach ($g['satirlar'] as $m) {
                    echo '<tr><td>' . $kartAd($c, 'stok', $m['stok_ref']) . '</td>'
                        . '<td>' . ((int)($m['urun_ref'] ?? 0) > 0 ? $kartAd($c, 'stok', $m['urun_ref']) : '<span class="muted">Tüm ürünler</span>') . '</td>'
                        . ($tanimTur !== '' ? '<td>' . $kartAd($c, $tanimTur, $m['tanim_ref']) . '</td>' : '')
                        . '<td class="sayi">' . h($ondalik($m['miktar'])) . '</td><td class="sayi">' . h($ondalik($m['fiyat'])) . '</td><td class="sayi">' . h($para($m['tutar'])) . '</td>'
                        . '<td class="sayi">' . ($m['hesaplanan_fiyat'] === null ? '<span class="muted">—</span>' : h($ondalik($m['hesaplanan_fiyat']))) . '</td></tr>';
                }
                echo '</tbody></table></div></details>';
            }
        }
        echo '</div>';
    }
    if ($maliyetCan && $y['denetim']) {
        $hata = array_values(array_filter($y['denetim'], static fn(array $d): bool => !$d['ok']));
        echo '<div class="card"><h3>Tutarlılık</h3>' . (!$hata ? '<p class="sebo-ok">✓ Toplamlar tutarlı.</p>'
            : '<ul class="sebo-yukleme-denetim">' . implode('', array_map(static fn(array $d): string => '<li class="sebo-hata">✗ ' . h($d['ad']) . ' <span class="muted">(' . h($d['deger']) . ')</span></li>', $hata)) . '</ul>') . '</div>';
    }
    echo '<script src="assets/ihracat_maliyet.js?v=' . h(APP_SURUM) . '" defer></script></div>';
    render_footer();
    exit;
}

// ================================================================ Taslak (bizde)
if ($taslakId > 0) {
    if (!$taslakCan) { forbidden(); }
    $t = sfh_taslak_getir($pdo, $taslakId);
    $donBtn = '<a class="btn btn-sm" href="' . h(im_url(['sekme' => 'taslaklar'])) . '" data-im-geri="taslaklar">Listeye dön</a>';
    if ($t === null) {
        echo '<div class="card"><p>Taslak bulunamadı (silinmiş olabilir).</p><p>' . $donBtn . '</p></div></div>';
        render_footer();
        exit;
    }
    app_session_start();
    $geriRaw = $_SESSION['sfh_girdi'] ?? null;
    unset($_SESSION['sfh_girdi']);
    $geriGecerli = is_array($geriRaw) && (int)($geriRaw['id'] ?? 0) === $taslakId && is_array($geriRaw['g'] ?? null);
    $geri = $geriGecerli ? $geriRaw['g'] : null;
    $geriDegisti = $geriGecerli && !empty($geriRaw['degisti']);
    $gv = static function (string $alan, mixed $id2, string $varsayilan) use ($geri): string {
        if ($geri === null) return $varsayilan;
        $v = $id2 === null ? ($geri[$alan] ?? null) : (is_array($geri[$alan] ?? null) ? ($geri[$alan][$id2] ?? null) : null);
        return is_string($v) ? $v : $varsayilan;
    };
    $kayitliNot = static function (string $alan, mixed $id2, string $kayitli) use ($geriDegisti, $gv): string {
        if (!$geriDegisti) return '';
        $yazilan = $gv($alan, $id2, $kayitli);
        if (trim($yazilan) === trim($kayitli)) return '';
        return '<span class="im-kayitli-not">kayıtlı: ' . h($kayitli === '' ? 'boş' : $kayitli) . '</span>';
    };
    $b = $t['taslak'];
    $damga = sfh_taslak_damga($t);
    $duzeltme = (int)($b['sebo_ref'] ?? 0) > 0;
    $yd = sfh_taslak_yukleme_durumu($pdo, $b);
    $oz = sfh_ozet($b, $t['satirlar'], $t['maliyet']);
    $dag = im_satir_dagilim($b, $t['satirlar'], $t['maliyet']);
    $kdvBilgi = im_taslak_kdv($pdo, $b);
    $kdvOran = $kdvBilgi['oran'];
    $kdvEtiket = match ($kdvBilgi['kaynak']) {
        'fatura' => 'KDV %' . sebo_fatura_oran($kdvOran),
        'son'    => 'KDV %' . sebo_fatura_oran($kdvOran) . ' (tahmini, son faturadan)',
        default  => 'KDV %' . sebo_fatura_oran($kdvOran) . ' (bu cariye daha önce fatura yok)',
    };
    $tTop = im_taslak_toplam($b, $oz, $kdvOran);
    $kdvTl = $tTop['kdv_tl'];
    $tlTutar = $tTop['tl_tutar'];
    $karKdv = $tTop['kz'];
    $kzDurum = (string)($tTop['kz_durum'] ?? ($karKdv === null ? 'kur_yok' : 'var'));
    $yk = sfh_yukleme_oku($pdo, (int)$b['yukleme_ref']);
    $kartSatir = [['cari_ref' => $b['cari_ref']]];
    foreach ($t['satirlar'] as $s) $kartSatir[] = ['stok_ref' => $s['stok_ref'], 'ambalaj_ref' => $s['ambalaj_ref']];
    foreach ($t['maliyet'] as $m) {
        $kartSatir[] = ['stok_ref' => $m['stok_ref'], 'urun_ref' => $m['urun_ref']] + ($m['grubu'] === 'B' ? ['ambalaj_ref' => $m['tanim_ref']] : []) + ($m['grubu'] === 'C' ? ['palet_ref' => $m['tanim_ref']] : []);
    }
    $c = sebo_palet_kart_cozum($pdo, $kartSatir, [['cari', 'cari_ref'], ['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref'], ['stok', 'urun_ref'], ['palet', 'palet_ref']]);
    $ortakAd = [];
    foreach (sfh_ortak_tanimlar($pdo) as $o) $ortakAd[(int)$o['sebo_ref']] = (string)$o['adi'];
    $dv = $doviz($b);
    $duzenlenir = $editCan && $b['durum'] === 'taslak';
    $dis = $duzenlenir ? '' : ' disabled';
    $ykBaslik = $yk === null ? 'ref ' . (int)$b['yukleme_ref'] : (string)$yk['baslik']['belge_no'] . ((string)$yk['baslik']['plaka'] !== '' ? ' · ' . (string)$yk['baslik']['plaka'] : '');
    $cariAd = (static function () use ($c, $b): string { $k = $c['cari'][(string)(int)($b['cari_ref'] ?? 0)] ?? null; return $k === null ? 'Cari #' . (int)($b['cari_ref'] ?? 0) : ($k['ad'] !== '' ? $k['ad'] : $k['kod']); })();
    $islemForm = static fn(string $islem, string $etiket, string $onay = '', string $sinif = 'btn btn-sm'): string => '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form"'
        . ($onay !== '' ? ' data-onay="' . h($onay) . '"' : '') . '>' . $csrf . '<input type="hidden" name="islem" value="' . h($islem) . '"><input type="hidden" name="id" value="' . $taslakId . '">'
        . '<button type="submit" class="' . h($sinif) . '">' . h($etiket) . '</button></form>';

    // Düzeltme taslağı SEBO'nun tutarlarını taşır: tutar fiyat × miktar ile çıkmıyorsa (fiyatsız, miktarı 0, yuvarlama) kaydet tutarı korusun.
    $tutarEsas = static fn(mixed $tutar, float $miktar, mixed $fiyat): string => $duzeltme && $tutar !== null
        && ($fiyat === null || abs(sfh_tutar($miktar, (float)$fiyat) - (float)$tutar) > 0.005) ? '1' : '0';
    $dugmeler = '<a class="btn btn-sm" href="#im-maliyet">Maliyetler</a>' . $yazdirMenu('ihracat_maliyet_yazdir.php?taslak=' . $taslakId, true, true);
    $diger = '';   // seyrek işler tek menüde
    if ($duzeltme && $faturaCan) $dugmeler .= '<a class="btn btn-sm" href="' . h(im_url(['ref' => (int)$b['sebo_ref']])) . '">Kesilmiş fatura</a>';
    if ($duzenlenir && !$duzeltme && !$yd['yok']) {
        $diger .= $islemForm('yenile', 'Yüklemeden yeniden hesapla', 'Miktarlar araç yüklemesinden ve reçetelerden yeniden hesaplanacak; fire ve fiyatlar korunur. Kaydedilmemiş değişiklikler kaybolur. Devam edilsin mi?');
        $diger .= $islemForm('fiyat_oner', 'Maliyet fiyatlarını yeniden öner', 'Tüm maliyet fiyatları güncel öneriye dönecek (elle girdikleriniz dahil). Satış fiyatı ve fire korunur. Devam edilsin mi?');
    }
    if ($deleteCan && ($b['durum'] === 'taslak' || ($b['durum'] === 'gonderildi' && $yd['fatura_ref'] === null))) $diger .= $islemForm('sil', 'Taslağı sil', 'Taslak kalıcı olarak silinecek. Emin misiniz?', 'btn btn-sm btn-danger');
    $sdurum = sfy_durumu($pdo, $duzeltme ? (int)$b['sebo_ref'] : -$taslakId);
    if ($seboYazCan && $b['durum'] === 'taslak' && !$yd['yok'] && sfh_islem_can('create') && (!$duzeltme || $editCan)) {
        $ekNot = ' Fatura No, GÇB No, Takip No, Gönderici, Avans ve teslim bilgileri şimdilik SEBO\'ya gitmez.';
        $dugmeler .= $islemForm('sebo_gonder', 'SEBO\'ya gönder', ($duzeltme ? 'Taslağın KAYDEDİLMİŞ hâli SEBO\'daki faturanın üzerine yazılacak.' : 'Taslağın KAYDEDİLMİŞ hâli SEBO\'da yeni ihracat faturası olarak açılacak (KDV %' . sfy_kdv_orani($pdo, $b) . ').') . $ekNot . ' Devam edilsin mi?');
    }
    if ($diger !== '') $dugmeler .= '<details class="im-yazdir-menu"><summary class="btn btn-sm">Diğer ▾</summary><div class="im-yazdir-liste im-diger-liste">' . $diger . '</div></details>';
    $faturaBelge = $duzeltme ? im_fatura_belge_no($pdo, (int)$b['sebo_ref']) : (string)($yk['baslik']['belge_no'] ?? '');
    echo im_ekran_ust(($faturaBelge !== '' ? 'Fatura ' . h($faturaBelge) : 'Fatura') . ' <span class="sebo-rozet sfh-elle">' . ($duzeltme ? 'Düzeltme taslağı' : 'Taslak') . '</span>',
        'Araç yüklemesi ' . $ykBagla((int)$b['yukleme_ref'], $ykBaslik) . ' · Hazırlandı ' . h($tarihSaat((string)$b['created_at']))
        . ($b['updated_at'] ? ' · Son düzeltme ' . h($tarihSaat((string)$b['updated_at'])) : '')
        . ($b['durum'] === 'gonderildi' ? ' · Bu taslaktan SEBO\'da fatura açıldı.' : ($seboYazCan ? ' · Kaydedip “SEBO\'ya gönder” deyince SEBO\'ya yazılır.' : '')),
        $dugmeler . $donBtn);

    if ($geriDegisti) {
        echo '<div class="card sebo-uyari im-cakisma-uyari" role="alert"><b>Taslak başka biri tarafından değiştirildi.</b> '
            . 'Sizin yazdıklarınız kutularda korunuyor; değişen alanların altında kayıtlı son değer gösteriliyor.'
            . '<div class="im-cakisma-dugmeler"><a class="btn btn-sm" href="' . h(im_url(['taslak' => $taslakId])) . '">Son hâli yükle</a>'
            . '<span class="muted">Üzerine yazmak isterseniz yeniden Kaydet’e basın.</span></div></div>';
    }
    if ($sdurum !== null) echo '<div class="card sebo-uyari" role="status">' . h($sdurum['metin']) . '</div>';
    if ($yd['yok']) {
        echo '<div class="card sebo-uyari"><b>Araç yüklemesi silinmiş ya da iptal edilmiş.</b> Bu taslak artık bir yüklemeye dayanmıyor; silebilirsiniz.</div>';
    } elseif ($yd['degisti'] && !$duzeltme) {
        echo '<div class="card sebo-uyari"><b>Araç yüklemesi değişti.</b> Miktarları güncellemek için Diğer menüsünden “Yüklemeden yeniden hesapla”yı seçin (fire ve elle girdiğiniz fiyatlar korunur).</div>';
    } elseif ($yd['degisti'] && $duzeltme) {
        echo '<div class="card sebo-uyari"><b>Araç yüklemesi faturadan sonra değişti.</b> Bu düzeltme taslağı faturadaki miktarlarla açıldı.</div>';
    }
    $kars = $yd['fatura_ref'] !== null ? sfh_sebo_karsilastir($pdo, (int)$yd['fatura_ref'], $oz) : null;
    if ($kars !== null) {
        $fl = $faturaCan ? '<a href="' . h(im_url(['ref' => (int)$kars['fatura']['sebo_ref']])) . '">' . h((string)$kars['fatura']['belge_no']) . '</a>' : h((string)$kars['fatura']['belge_no']);
        echo '<details class="card im-kars"' . ($duzeltme ? '' : ' open') . '><summary><b>' . ($duzeltme ? 'Taslak ile kesilmiş fatura' : 'Bu yüklemenin faturası kesildi') . '</b> <span class="muted">· fatura ' . $fl . ' · ' . h($gun($kars['fatura']['tarih'])) . '</span></summary>'
            . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart"><thead><tr><th>Kalem</th><th class="sayi">Taslak</th><th class="sayi">Fatura</th><th class="sayi">Fark</th></tr></thead><tbody>';
        $satirK = ['Satış tutarı (' . $dv . ')' => $kars['satir']];
        foreach (SFH_GRUPLAR as $g => $ad) if ($g !== 'E' || $kars['grup'][$g]['taslak'] != 0.0 || $kars['grup'][$g]['sebo'] != 0.0) $satirK[$g . ' · ' . $ad . ' (TL)'] = $kars['grup'][$g];
        foreach ($satirK as $ad => $v) {
            $fark = round($v['taslak'] - $v['sebo'], 2);
            echo '<tr><td>' . h($ad) . '</td><td class="sayi">' . h($para($v['taslak'])) . '</td><td class="sayi">' . h($para($v['sebo'])) . '</td>'
                . '<td class="sayi">' . (abs($fark) < 0.01 ? '<span class="sebo-rozet sebo-cevrimici">aynı</span>' : h($para($fark))) . '</td></tr>';
        }
        echo '</tbody></table></div></details>';
    }

    $aciklamaDb = (string)$b['aciklama'];
    $aciklamaVal = $gv('aciklama', null, $aciklamaDb);
    $aciklamaMax = max(SFH_ACIKLAMA_SINIR, mb_strlen($aciklamaDb, 'UTF-8'));
    $aciklamaLen = mb_strlen($aciklamaVal, 'UTF-8');
    $ekHazir = sebo_taslak_ek_hazir($pdo);
    $faturaNoDb = ($b['fatura_no'] ?? null) === null || $b['fatura_no'] === '' ? '' : (string)(int)$b['fatura_no'];
    $avansDb = $giris($b['avans'] ?? null);

    echo '<form method="post" action="sebo_fatura_hazirla_kaydet.php" id="sfhForm" class="im-taslak-form"'
        . ' data-kur="' . h((string)($oz['kur'] ?? '')) . '" data-kdv="' . h((string)$kdvOran) . '"'
        . ($geri !== null ? ' data-sfh-kirli="1"' : '') . '>' . $csrf
        . '<input type="hidden" name="islem" value="kaydet"><input type="hidden" name="id" value="' . $taslakId . '">'
        . '<input type="hidden" name="damga" value="' . h($damga) . '">';
    // Belge ve sevk alanları: çerçeveli kutu yazılır, gri kutu hesaptan / yüklemeden gelir
    $kutu = static function (string $etiket, string $alan, string $db, string $ozellik, string $sinif = '') use ($gv, $kayitliNot, $dis): string {
        return '<label class="im-alan' . ($sinif !== '' ? ' ' . $sinif : '') . '"><span>' . h($etiket) . '</span><input name="' . $alan . '" ' . $ozellik . ' value="' . h($gv($alan, null, $db)) . '"' . $dis . '>' . $kayitliNot($alan, null, $db) . '</label>';
    };
    $ekKutu = static fn(string $etiket, string $alan, int $uz): string => $ekHazir ? $kutu($etiket, $alan, (string)($b[$alan] ?? ''), 'type="text" maxlength="' . $uz . '"') : '';
    echo im_ekran_belge($cariAd, $gun((string)$b['tarih']),
        im_ekran_alan('Cari', h($cariAd), 'im-genis') . $kutu('Tarih', 'tarih', (string)$b['tarih'], 'type="date" required')
        . ($ekHazir ? $kutu('Fatura No (Logo)', 'fatura_no', $faturaNoDb, 'type="text" inputmode="numeric" maxlength="18" data-buyuk-harf="hayir"') : '')
        . '<div class="im-alan im-salt" title="Döviz araç yüklemesinden gelir"><span>Döviz</span><b data-sfh-doviz>' . h($dv !== '' ? $dv : '—') . '</b></div>'
        . $kutu('Kur', 'dov_kuru', $giris($b['dov_kuru']), 'type="text" inputmode="decimal" data-sfh="kur"')
        . $ekKutu('Gönderici', 'gonderici', 80) . $ekKutu('Teslim kodu', 'teslim_kodu', 10) . $ekKutu('Çıkış yeri', 'cikis_yeri', 60) . $ekKutu('Teslim yeri', 'teslim_yeri', 60)
        . ($ekHazir ? $kutu('Avans (Cash)', 'avans', $avansDb, 'type="text" inputmode="decimal" data-sfh="avans"') : '')
        . $ekKutu('GÇB No', 'gcb_no', 20) . $ekKutu('Takip No', 'takip_no', 20)
        . '<label class="im-alan im-genis"><span class="im-aciklama-ust">Açıklama <span class="im-sayac-metin" data-sfh-aciklama-sayac>' . $aciklamaLen . ' / ' . SFH_ACIKLAMA_SINIR . '</span></span>'
        . '<input type="text" name="aciklama" maxlength="' . $aciklamaMax . '" data-sfh-aciklama data-sfh-sinir="' . SFH_ACIKLAMA_SINIR . '" value="' . h($aciklamaVal) . '"' . $dis . '>'
        . '<span class="im-aciklama-uyari" data-sfh-aciklama-uyari' . ($aciklamaLen > SFH_ACIKLAMA_SINIR ? '' : ' hidden') . '>100 karakterden uzun (en fazla 100 karakter yazılabilir)</span>'
        . $kayitliNot('aciklama', null, $aciklamaDb) . '</label>'
        . im_ekran_alan('Ref', $duzeltme ? (string)(int)$b['sebo_ref'] : ''),
        !$ekHazir && is_admin() ? '<p class="muted im-not">Taslak ek alanları için <a href="migrate.php#sebo-kopru">migrate.php › SEBO Köprüsü</a> kartını çalıştırın.</p>' : '',
        $geri !== null);

    // Satırlar: satıra ya da kutusuna dokununca altındaki maliyet şeridi o satırı gösterir (JS yazarken de günceller)
    $eksikGrup = im_satir_eksik_gruplar($t['satirlar'], $t['maliyet']);
    $serit = '';
    echo '<div class="card"><h3>Satırlar <span class="muted">· fiyat ya da tutardan birini yazın</span></h3>'
        . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-satirlar im-satirlar" data-im-dagilim-tablo><thead><tr>'
        . '<th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Net KG</th><th class="sayi">Fire</th><th class="sayi">Fatura KG</th>'
        . '<th class="sayi">Fiyat (' . h($dv) . ')</th><th class="sayi">Tutar (' . h($dv) . ')</th><th class="sayi">Maliyet fiyatı</th><th class="sayi">Satır K/Z</th><th class="im-h-dagilim"></th></tr></thead><tbody>';
    foreach ($t['satirlar'] as $sIx => $s) {
        $ilkSatirMi = $sIx === 0;
        $sid = (int)$s['id'];
        $d = $dag[$sid] ?? null;
        $kaynak = (string)$s['fiyat_kaynak'];
        $kaynakEtiket = SFH_KAYNAKLAR[$kaynak] ?? ($kaynak === '' ? '—' : $kaynak);
        $fireDb = $giris($s['fire']);
        $fiyatDb = $giris($s['fiyat']);
        $tutarDb = $s['tutar'] === null ? '' : number_format((float)$s['tutar'], 2, ',', '');
        $satirEksik = $eksikGrup[$sid] ?? [];
        $kzDur = $s['tutar'] === null ? 'fiyat_yok' : 'kur_yok';
        $kzMetin = $d === null ? '' : ($d['kz'] === null || $s['tutar'] === null ? ($s['tutar'] === null ? 'fiyat yok' : 'kur yok') : $para($d['kz']));
        if ($serit === '' && $d !== null) $serit = im_ekran_serit($d, $kartMetin($c, 'stok', $s['stok_ref']), $satirEksik, (float)($oz['grup']['E'] ?? 0));
        echo '<tr class="im-secilir' . ($ilkSatirMi ? ' im-secili' : '') . '" tabindex="0" data-satir="' . $sid . '" data-no="' . (int)$s['satir_no'] . '" data-stok="' . (int)$s['stok_ref'] . '" data-amb="' . (int)$s['ambalaj_ref'] . '" data-safi="' . h((string)(float)$s['safi']) . '"'
            . im_ekran_satir_veri($d, $kartMetin($c, 'stok', $s['stok_ref']), $satirEksik, $kzMetin) . '>'
            . '<td class="im-h-urun">' . $kartAd($c, 'stok', $s['stok_ref']) . '</td>'
            . '<td class="im-h-amb">' . $kartAd($c, 'ambalaj', $s['ambalaj_ref']) . '</td>'
            . '<td class="sayi im-h-uc">' . h($kg($s['palet'])) . '</td><td class="sayi im-h-uc">' . h($kg($s['adet'])) . '</td><td class="sayi im-h-uc">' . h($kg($s['safi'])) . '</td>'
            . '<td class="sayi im-h-giris im-h-fire"><input class="im-giris im-giris-fire" type="text" inputmode="decimal" name="fire[' . $sid . ']" data-sfh="fire" aria-label="Fire" value="' . h($gv('fire', $sid, $fireDb)) . '"' . $dis . '>' . $kayitliNot('fire', $sid, $fireDb) . '</td>'
            . '<td class="sayi im-h-fkg" data-sfh="net">' . h($kg($s['net'])) . '</td>'
            . '<td class="sayi im-h-giris im-h-fiyat"><input class="im-giris im-giris-fiyat" type="text" inputmode="decimal" name="fiyat[' . $sid . ']" data-sfh="fiyat" aria-label="Fiyat" value="' . h($gv('fiyat', $sid, $fiyatDb)) . '"' . $dis . '>'
            . '<span class="im-kaynak-alt">' . h($kaynakEtiket) . '</span>' . $kayitliNot('fiyat', $sid, $fiyatDb) . '</td>'
            . '<td class="sayi im-h-giris im-h-tutar"><input class="im-giris im-giris-tutar" type="text" inputmode="decimal" name="tutar[' . $sid . ']" data-sfh="tutar" aria-label="Tutar" value="' . h($gv('tutar', $sid, $tutarDb)) . '"' . $dis . '>'
            . '<input type="hidden" name="tutar_elle[' . $sid . ']" data-sfh="tutar_elle" value="' . h($gv('tutar_elle', $sid, $tutarEsas($s['tutar'], (float)$s['net'], $s['fiyat']))) . '">' . $kayitliNot('tutar', $sid, $tutarDb) . '</td>'
            . '<td class="sayi" data-sfh="kg_maliyet_tl">' . ($d === null ? '' : h($ondalik($d['fiyat']))) . '</td>'
            . '<td class="sayi" data-sfh="satir_kz">' . ($d === null ? '' : $kz($s['tutar'] === null ? null : $d['kz'], $kzDur)) . '</td>'
            . im_ekran_satir_kutulari($d, $satirEksik) . '</tr>';
    }
    echo '</tbody><tfoot><tr><th colspan="2">Toplam · ' . count($t['satirlar']) . ' satır</th>'
        . '<th class="sayi">' . h($kg($b['palet'])) . '</th><th class="sayi">' . h($kg($b['adet'])) . '</th>'
        . '<th class="sayi">' . h($kg($oz['safi'])) . '</th>'
        . '<th class="sayi" data-oz="fire">' . h($kg($b['fire'])) . '</th>'
        . '<th class="sayi" data-oz="net2">' . h($kg($oz['net'])) . '</th><th></th>'
        . '<th class="sayi" data-oz="tutar2">' . h($para($oz['tutar'])) . '</th><th></th><th></th><th class="im-h-dagilim"></th></tr></tfoot></table></div>'
        . $serit . ($serit !== '' ? $satirNotu : '')
        . ($oz['eksik_satis'] > 0 ? '<p class="sebo-uyari-metin">⚠ ' . $oz['eksik_satis'] . ' satırın satış fiyatı boş.</p>' : '') . '</div>';

    // Miktarlar + Partiler (solda), Toplam (sağda; JS canlı günceller)
    $kzGoster = $kz($karKdv, $kzDurum);
    $partiler = $yk === null ? [] : im_partiler_yuklemeler($pdo, [(int)$b['yukleme_ref']]);
    $cp = $partiler ? sebo_palet_kart_cozum($pdo, $partiler, [['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref']]) : [];
    $brut = array_sum(array_map(static fn(array $s): float => (float)($s['darali'] ?? 0), $t['satirlar']));
    echo '<div class="im-iki"><div class="im-iki-sol">' . im_ekran_miktarlar([
            'Palet' => [$kg($b['palet']), '', im_ekran_palet_notu($t['satirlar'], $b['palet'])], 'Adet' => [$kg($b['adet']), '', ''],
            'Brüt KG' => [$brut > 0 ? $kg($brut) : '', '', ''], 'Dara KG' => [$brut > 0 ? $kg($brut - (float)$oz['safi']) : '', '', ''], 'Net KG' => [$kg($oz['safi']), '', ''],
            'Fire' => [$kg($b['fire']), 'fire2', ''], 'Fatura KG' => [$kg($oz['net']), 'net', ''],
        ]) . im_ekran_partiler($partiler, false, static fn(mixed $r): string => $kartAd($cp, 'stok', $r), static fn(mixed $r): string => $kartAd($cp, 'ambalaj', $r)) . '</div>'
        . '<section class="card im-toplam-kart"><h3>Toplam</h3><dl class="im-toplam" id="sfhOzet">'
        . '<div><dt>Tutar</dt><dd data-oz="tutar">' . h($para($oz['tutar'])) . ' ' . h($dv) . '</dd></div>'
        . '<div><dt>' . h($kdvEtiket) . '</dt><dd data-oz="kdv">' . ($kdvTl === null ? '<span class="muted">—</span>' : h($para($kdvTl))) . '</dd></div>'
        . '<div class="im-vurgu"><dt>Tutar (TL)</dt><dd data-oz="satis_tl">' . ($tlTutar === null ? '<span class="muted">kur yok</span>' : h($para($tlTutar))) . '</dd></div>'
        . '<div><dt>Maliyet (TL)</dt><dd data-oz="maliyet">' . h($para($oz['maliyet'])) . '</dd></div>'
        . '<div><dt>Kg başı maliyet</dt><dd data-oz="kg_maliyet">' . ($oz['kg_maliyet'] === null ? '—' : h($ondalik($oz['kg_maliyet'], 4))) . ' TL</dd></div>'
        . '<div class="im-vurgu im-kz"><dt>K/Z (TL)</dt><dd><span data-oz="kar">' . $kzGoster . '</span>'
        . ($oz['eksik_maliyet'] > 0 ? ' <span class="sebo-rozet sebo-gecikmeli" data-sfh-eksik-rozet>eksik fiyat var</span>' : '') . '</dd></div>'
        . '</dl><p class="muted im-not">K/Z = Tutar (TL, KDV dahil) − Maliyet.</p></section></div>';

    // Maliyet
    $ilkEksikMid = null;
    foreach ($t['maliyet'] as $m) {
        if ((string)$m['fiyat_kaynak'] === 'yok') { $ilkEksikMid = (int)$m['id']; break; }
    }
    $eksikUyariHtml = '';
    if ($oz['eksik_maliyet'] > 0) {
        $uyariYazi = '⚠ ' . $oz['eksik_maliyet'] . ' maliyet kaleminin fiyatı bulunamadı (0 yazıldı); kontrol edin.';
        $eksikUyariHtml = '<p class="sebo-uyari-metin" data-sfh-eksik-uyari>'
            . ($ilkEksikMid !== null ? '<a href="#im-maliyet-' . $ilkEksikMid . '" data-sfh-eksik-git>' . h($uyariYazi) . '</a>' : h($uyariYazi))
            . '</p>';
    }
    echo '<div class="card" id="im-maliyet"><h3>Maliyet <span class="muted">(TL)</span></h3><p class="muted">'
        . ($duzeltme ? 'Kalemler kesilmiş faturadan kopyalandı. Fiyat ya da tutardan birini yazın.' : 'Miktarlar reçetelerden gelir (ortak maliyette miktar değiştirilebilir). Fiyat önerisi: hesaplanan güncel maliyet fiyatı, yoksa aynı kalemin son faturadaki fiyatı. Fiyat ya da tutardan birini yazın.')
        . '</p>' . $eksikUyariHtml;
    $gruplu = [];
    foreach ($t['maliyet'] as $m) $gruplu[$m['grubu']][] = $m;
    foreach (SFH_GRUPLAR as $g => $gAd) {
        $liste = $gruplu[$g] ?? [];
        if ($g === 'E' && !$liste) continue;
        $grupEksik = false;
        foreach ($liste as $m) {
            if ((string)$m['fiyat_kaynak'] === 'yok') { $grupEksik = true; break; }
        }
        echo '<details class="sebo-fatura-grup" open data-grup="' . h($g) . '"' . ($grupEksik ? ' data-eksik-grup="1"' : '') . '><summary>' . h($g . ' · ' . $gAd) . ' — <span data-oz="grup_' . h($g) . '">' . h($para($oz['grup'][$g] ?? 0)) . '</span> TL <span class="muted">(' . count($liste) . ' kalem)</span></summary>';
        if (!$liste) {
            echo '<p class="muted">' . ($g === 'B' ? 'Bu ambalajların reçetesi yok.' : ($g === 'C' ? 'Bu paletlerin reçetesi yok.' : 'Kalem yok.')) . '</p></details>';
            continue;
        }
        echo '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-maliyet"><thead><tr><th>Kalem</th>'
            . ($g === 'D' ? '<th>Miktar yeri</th>' : '<th>Ürün</th>') . ($g === 'B' ? '<th>Ambalaj</th>' : ($g === 'C' ? '<th>Palet</th>' : ''))
            . '<th class="sayi">Miktar</th><th class="sayi">Fiyat</th><th class="sayi">Tutar</th><th class="sayi">Hesaplanan fiyat</th><th>Fiyat kaynağı</th></tr></thead><tbody>';
        foreach ($liste as $m) {
            $mid = (int)$m['id'];
            $kalem = $g === 'D' && $m['ortak_ref'] !== null ? h($ortakAd[(int)$m['ortak_ref']] ?? ('ortak #' . (int)$m['ortak_ref'])) . '<br><span class="muted">' . $kartAd($c, 'stok', $m['stok_ref']) . '</span>' : $kartAd($c, 'stok', $m['stok_ref']);
            $yer = match ((int)($m['miktar_yeri'] ?? 0)) { 3 => 'kg başı (toplam net KG)', 1, 6 => 'sevkiyat başı', default => '—' };
            $kaynak = (string)$m['fiyat_kaynak'];
            $eksikFiyat = $kaynak === 'yok';
            $mmiktarDb = $giris($m['miktar']);
            $mfiyatDb = $giris($m['fiyat']);
            $mtutarDb = number_format((float)$m['tutar'], 2, ',', '');
            echo '<tr id="im-maliyet-' . $mid . '"' . ($eksikFiyat ? ' class="im-eksik-satir" data-eksik-fiyat="1"' : '')
                . ' data-maliyet="' . $mid . '" data-grup="' . h($g) . '" data-urun="' . (int)$m['urun_ref'] . '" data-tanim="' . (int)$m['tanim_ref'] . '"><td>' . $kalem . '</td>'
                . ($g === 'D' ? '<td>' . h($yer) . '</td>' : '<td>' . ((int)$m['urun_ref'] > 0 ? $kartAd($c, 'stok', $m['urun_ref']) : '<span class="muted">Tüm ürünler</span>') . '</td>')
                . ($g === 'B' ? '<td>' . $kartAd($c, 'ambalaj', $m['tanim_ref']) . '</td>' : ($g === 'C' ? '<td>' . $kartAd($c, 'palet', $m['tanim_ref']) . '</td>' : ''))
                . '<td class="sayi">' . ($g === 'D'
                    ? '<input class="im-giris im-giris-miktar" type="text" inputmode="decimal" name="mmiktar[' . $mid . ']" data-sfh="mmiktar" aria-label="Miktar" value="' . h($gv('mmiktar', $mid, $mmiktarDb)) . '"' . $dis . '>' . $kayitliNot('mmiktar', $mid, $mmiktarDb)
                    : '<span data-sfh="mmiktar_metin" data-deger="' . h((string)(float)$m['miktar']) . '">' . h($ondalik($m['miktar'])) . '</span>') . '</td>'
                . '<td class="sayi"><input class="im-giris im-giris-fiyat" type="text" inputmode="decimal" name="mfiyat[' . $mid . ']" data-sfh="mfiyat" aria-label="Fiyat" value="' . h($gv('mfiyat', $mid, $mfiyatDb)) . '"' . $dis . '>'
                . ($eksikFiyat ? '<span class="im-fiyat-uyari" data-sfh="fiyat_uyari">fiyat girilmedi</span>' : '') . $kayitliNot('mfiyat', $mid, $mfiyatDb) . '</td>'
                . '<td class="sayi"><input class="im-giris im-giris-tutar" type="text" inputmode="decimal" name="mtutar[' . $mid . ']" data-sfh="mtutar" aria-label="Tutar" value="' . h($gv('mtutar', $mid, $mtutarDb)) . '"' . $dis . '>'
                . '<input type="hidden" name="mtutar_elle[' . $mid . ']" data-sfh="mtutar_elle" value="' . h($gv('mtutar_elle', $mid, $tutarEsas($m['tutar'], (float)$m['miktar'], $m['fiyat']))) . '">' . $kayitliNot('mtutar', $mid, $mtutarDb) . '</td>'
                . '<td class="sayi">' . ($m['hesaplanan_fiyat'] === null ? '<span class="muted">—</span>' : h($ondalik($m['hesaplanan_fiyat']))) . '</td>'
                . '<td><span class="sebo-rozet">' . h(SFH_KAYNAKLAR[$kaynak] ?? ($kaynak === '' ? '—' : $kaynak)) . '</span></td></tr>';
        }
        echo '</tbody></table></div></details>';
    }
    echo '</div></form>';

    // A3.3: Tek sabit alt şerit (tutar TL, maliyet, K/Z, kaydedilmedi göstergesi, Kaydet F10)
    echo '<div class="im-taslak-bar" id="imTaslakBar" role="region" aria-label="Taslak özeti ve kayıt">'
        . '<div class="im-taslak-bar-ozet">'
        . '<div class="im-bar-kalem"><span>Tutar (TL)</span><strong data-oz="satis_tl">' . ($tlTutar === null ? '<span class="muted">kur yok</span>' : h($para($tlTutar))) . '</strong></div>'
        . '<div class="im-bar-kalem"><span>Maliyet (TL)</span><strong data-oz="maliyet">' . h($para($oz['maliyet'])) . '</strong></div>'
        . '<div class="im-bar-kalem"><span>K/Z (TL)</span><strong data-oz="kar">' . $kzGoster . '</strong></div>'
        . '</div><div class="im-taslak-bar-aksiyon">'
        . '<span class="sebo-rozet sebo-gecikmeli im-kirli-rozet" data-sfh-durum' . ($geri !== null ? '' : ' hidden') . '>Kaydedilmedi</span>'
        . ($duzenlenir ? '<button type="submit" form="sfhForm" class="btn btn-primary im-bar-kaydet" data-sfh-kaydet><span>Kaydet</span> <kbd>F10</kbd></button>' : '')
        . '</div></div>';
    echo '<script src="assets/sebo_fatura_hazirla.js?v=' . h(APP_SURUM) . '" defer></script>';
    echo '<script src="assets/ihracat_maliyet.js?v=' . h(APP_SURUM) . '" defer></script></div>';
    render_footer();
    exit;
}
// Liste sekmeleri yukarıda render_header()'dan önce config/ihracat_maliyet_liste.php ile çalıştırılır.
echo '</div>';
render_footer();
