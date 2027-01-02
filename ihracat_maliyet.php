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
require_once __DIR__ . '/config/ihracat_maliyet_pencere.php';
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
$kartMetin = static function (array $c, string $tur, mixed $ref): string {   // kart adı düz metin (HTML'siz); kart yoksa boş
    $k = $c[$tur][(string)(int)$ref] ?? null;
    return $k === null ? '' : ($k['ad'] !== '' ? $k['ad'] : $k['kod']);
};
$satirNotu = '<p class="muted im-not">Satır K/Z, satır tutarından satır maliyeti çıkınca kalandır. KDV satıra dağılmaz; faturanın K/Z\'si Toplam\'dadır.</p>';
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
        set_flash('success', 'Fatura düzeltildi.');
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

if (($_GET['export'] ?? '') === 'xlsx' && $faturaHazir && ($ref > 0 || $taslakId > 0)) {   // Maliyetler penceresi › Excel (kayıtlı değerler)
    if (!($ref > 0 ? $faturaCan && $seboMaliyetCan : $taslakCan) || !can('reports.export')) { forbidden(); }
    if ($ref > 0 && ($y = sebo_fatura_detay($pdo, $ref)) !== null) {
        $c = sebo_palet_kart_cozum($pdo, array_merge([$y['baslik']], $y['maliyet']), sebo_fatura_kart_alanlari());
        $belge = trim((string)($y['baslik']['belge_no'] ?? ''));
        im_maliyet_xlsx(im_maliyet_kalemleri($y['maliyet'], $c), $belge !== '' ? $belge : '#' . $ref, im_kart_metin($c, 'cari', $y['baslik']['cari_ref']), (string)$y['baslik']['tarih'], 'fatura_' . $ref, ['ref' => $ref]);
    }
    if ($ref <= 0 && ($t = sfh_taslak_getir($pdo, $taslakId)) !== null) {
        [$c, $ortakAd] = im_taslak_kartlari($pdo, $t);
        im_maliyet_xlsx(im_maliyet_kalemleri($t['maliyet'], $c, $ortakAd), im_taslak_belge_no($pdo, $t['taslak']), im_kart_metin($c, 'cari', $t['taslak']['cari_ref']), (string)$t['taslak']['tarih'], 'taslak_' . $taslakId, ['taslak' => $taslakId]);
    }
}

render_header('İhracat ve Maliyet');
// Listenin üstündeki fatura penceresinde açıldıysa (assets/ihracat-maliyet-fatura-pencere.js) menü ve üst çubuk gizlenir
echo '<script>try{if(self!==top&&parent.document.getElementById("imfDialog"))document.documentElement.classList.add("im-cercevede")}catch(e){}</script>';
echo '<link rel="stylesheet" href="assets/sebo_esleme.css?v=' . h(APP_SURUM) . '">';
echo '<link rel="stylesheet" href="assets/pencere-tasarim.css?v=' . h(APP_SURUM) . '">';
echo '<link rel="stylesheet" href="assets/ihracat_maliyet.css?v=' . h(APP_SURUM) . '">';
echo '<div class="sebo-sayfa im-sayfa pt pt-sayfa">';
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
// Fatura penceresinde SEBO'daki F2-Ekle: yükleme seçme penceresi listenin üstünde açılır (yalnız çerçevede görünür)
$ekleBtn = $createCan && $seboMaliyetCan ? '<button type="button" class="btn btn-sm im-cerceve-ekle" data-im-ekle title="Yeni fatura (F2)">+ Ekle</button>' : '';
// Toplam kartındaki maliyet satırı: tutara basınca Maliyetler penceresi açılır (kalemler sayfada durmaz)
$maliyetSatiri = static fn(string $tutar): string => '<div id="im-maliyet"><dt>Maliyet (TL)</dt><dd><button type="button" class="im-mal-ac" data-im-maliyet-ac aria-haspopup="dialog" title="Maliyetler penceresini aç">' . $tutar . '</button></dd></div>';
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
    $dugmeler = $ekleBtn;
    if ($maliyetCan) $dugmeler .= '<a class="btn btn-sm" href="#im-maliyet" data-im-maliyet-ac>Maliyetler</a>';
    $dugmeler .= im_ekran_not_dugmesi(trim((string)($b['notlar'] ?? '')) !== '');
    $dugmeler .= $yazdirMenu('ihracat_maliyet_yazdir.php?ref=' . $ref, $maliyetCan, false);
    $sdurum = $taslakCan ? sfy_durumu($pdo, $ref) : null;
    // İptal (faturanın kendisi) pencerenin ✕ düğmesinden uzakta, solda durur: yanlışlıkla basılmasın (v778)
    if ($seboYazCan && $etkin && sfh_islem_can('delete') && !($sdurum['bekliyor'] ?? false)) {
        $dugmeler .= '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form im-iptal" data-onay-baslik="' . h('Fatura ' . (trim((string)($b['belge_no'] ?? '')) ?: '#' . $ref) . ' iptal edilsin mi?') . '" data-onay="Satırları ve maliyet dökümü silinir. Sonradan Geri al ile yeniden kesilebilir, ama yeni belge numarası alır." data-onay-evet="Evet, iptal et">' . $csrf
            . '<input type="hidden" name="islem" value="sebo_iptal"><input type="hidden" name="fatura_ref" value="' . $ref . '">'
            . '<button type="submit" class="btn btn-sm btn-danger">Faturayı iptal et</button></form>';
    }
    // İptal edilmiş fatura: Geri al (yeniden keser) ya da yerine kesilen fatura
    $yerine = $gidenId = null;
    if ((int)$b['iptal'] === 1 && (int)$b['silindi'] === 0) {
        $yerine = sfy_yerine_gecen($pdo, $ref);
        $kesen = $yerine === null ? sfy_kesen_taslak($pdo, $ref) : null;
        $gidenId = $kesen !== null && sfy_bekliyor($pdo, -$kesen) ? $kesen : null;
        if ($yerine === null && $gidenId === null && $seboYazCan && sfh_islem_can('create') && !($sdurum['bekliyor'] ?? false)) {
            $dugmeler .= '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form im-geri-al" data-onay-baslik="' . h('Fatura ' . (trim((string)($b['belge_no'] ?? '')) ?: '#' . $ref) . ' geri alınsın mı?') . '" data-onay="Fatura aynı araç yüklemesinden yeniden kesilir ve yeni belge numarası alır. Bu kayıt listede İptal olarak kalır." data-onay-evet="Evet, geri al" data-onay-tur="olumlu">' . $csrf
                . '<input type="hidden" name="islem" value="geri_al"><input type="hidden" name="fatura_ref" value="' . $ref . '">'
                . '<button type="submit" class="btn btn-sm btn-primary">↶ Geri al</button></form>';
        }
    }
    if ($duzId !== null && $etkin) {
        $dugmeler .= '<a class="btn btn-sm btn-primary im-sagda" href="' . h(im_url(['taslak' => $duzId])) . '">Düzeltme taslağını aç</a>';
    } elseif ($createCan && $seboMaliyetCan && $etkin) {   // uç da maliyet içerik anahtarı ister
        $dugmeler .= '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form im-sagda">' . $csrf
            . '<input type="hidden" name="islem" value="duzelt"><input type="hidden" name="fatura_ref" value="' . $ref . '">'
            . '<button type="submit" class="btn btn-sm btn-primary">Düzenle</button></form>';
    }
    $belgeNo = trim((string)($b['belge_no'] ?? ''));
    $yukMetin = implode(' · ', array_map(static fn(int $r): string => $ykBagla($r, $ykEtiketler[$r] ?? ('Araç yüklemesi #' . $r)), $yuk));
    echo im_ekran_ust('Fatura ' . h($belgeNo !== '' ? $belgeNo : '#' . (int)$b['sebo_ref'])
            . ((int)$b['iptal'] === 1 ? ' <span class="sebo-rozet sebo-yok">İptal</span>' : '') . ((int)$b['silindi'] === 1 ? ' <span class="sebo-rozet sebo-gecikmeli">Silindi</span>' : ''),
        $yukMetin, $dugmeler . '<button type="button" class="btn btn-sm im-uc-nokta" data-im-uc-nokta aria-expanded="false" aria-label="Diğer işlemler">⋯</button>', $donBtn, true);
    if ($sdurum !== null) echo '<div class="card sebo-uyari" role="status">' . h($sdurum['metin']) . '</div>';
    if ($gidenId !== null) echo '<div class="card sebo-uyari" role="status">Fatura geri alınıyor, birkaç saniye sürer.</div>';
    if ($yerine !== null) echo '<div class="card sebo-uyari">Bu fatura geri alındı. ' . (($yn = im_fatura_belge_no($pdo, $yerine)) !== '' ? 'Yerine kesilen: <a href="' . h(im_url(['ref' => $yerine])) . '">Fatura ' . h($yn) . '</a>' : 'Yeni fatura birkaç saniye içinde listeye gelir.') . '</div>';
    if ($duzId !== null && $etkin) echo '<div class="card sebo-uyari">Bu faturanın kaydedilmeyi bekleyen bir düzeltmesi var; o tamamlanana dek fatura aşağıdaki gibidir.</div>';

    echo im_ekran_belge(
        im_ekran_alan('Cari', h($cariAd), 'im-genis im-a-cari') . im_ekran_alan('Şehir / Ülke', h(im_cari_sehir_ulke($pdo, $b['cari_ref'])), 'im-a-sehir') . im_ekran_alan('Tarih', h($gun($b['tarih'])), 'im-a-tarih') . im_ekran_alan('Fatura No (Logo)', h($no($b['fatura_no'])), 'im-a-fatura_no')
        . im_ekran_alan('Döviz', h($dv), 'im-a-doviz') . im_ekran_alan('Kur', $b['dov_kuru'] === null ? '' : h($ondalik($b['dov_kuru'])), 'im-a-dov_kuru')
        . im_ekran_alan('Gönderici', h((string)$b['gonderici']), 'im-a-gonderici im-seyrek') . im_ekran_alan('Teslim kodu', h((string)$b['teslim_kodu']), 'im-a-teslim_kodu') . im_ekran_alan('Gönderim şekli', h(im_gonderim_metin($b['gonderim_sekli'] ?? null)), 'im-a-gonderim_sekli')
        . im_ekran_alan('Çıkış yeri', h((string)$b['cikis_yeri']), 'im-a-cikis_yeri im-seyrek') . im_ekran_alan('Teslim yeri', h((string)$b['teslim_yeri']), 'im-a-teslim_yeri im-seyrek') . im_ekran_alan('Avans (Cash)', (float)($b['avans'] ?? 0) != 0.0 ? h($para($b['avans'])) : '', 'im-a-avans im-seyrek')
        . im_ekran_alan('GÇB No', h((string)$b['gcb_no']), 'im-a-gcb_no im-seyrek') . im_ekran_alan('Takip No', h((string)$b['takip_no']), 'im-a-takip_no im-seyrek') . im_ekran_alan('Açıklama', h((string)$b['aciklama']), 'im-genis im-a-aciklama im-seyrek')
        . im_ekran_alan('Şube', (int)($b['sube_ref'] ?? 0) > 0 ? $kartAd($c, 'sube', $b['sube_ref']) : '', 'im-a-sube'));

    // Satırlar
    $malToplamSatir = array_sum(array_map(static fn(array $m): float => (float)($m['tutar'] ?? 0), $mal));
    $satirMaliyetYok = $maliyetCan && (!$mal || (im_maliyet_yok($b) && $malToplamSatir == 0.0));
    $dag = ($maliyetCan && !$satirMaliyetYok) ? im_satir_dagilim($b, $y['satirlar'], $mal) : [];
    $dagGoster = $maliyetCan && !$satirMaliyetYok && $dag;
    echo '<div class="card im-satir-kart"><h3>Satırlar <span class="muted">· ' . count($y['satirlar']) . ((int)$b['iptal'] === 1 && $y['satirlar'] ? ' · iptalden önceki hâli' : '') . '</span></h3>';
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
                $serit = im_ekran_serit($d, $kartMetin($c, 'stok', $r['stok_ref']), []);
            }
            $malHucre = '';
            if ($maliyetCan) {
                $malHucre = $satirMaliyetYok
                    ? '<td class="sayi im-h-mf"><span class="muted">—</span></td><td class="sayi im-h-kz">' . (sebo_fatura_kur_yok($b) ? $kurYokRozet : $maliyetYokRozet) . '</td>'
                    : '<td class="sayi im-h-mf">' . ($d === null ? '' : h($ondalik($d['fiyat']))) . '</td><td class="sayi im-h-kz">' . ($d === null ? '' : $kz($d['kz'], 'kur_yok')) . '</td>';
            }
            echo '<tr' . ($d !== null ? ' class="im-secilir' . ($i === 0 ? ' im-secili' : '') . '" tabindex="0"' : '') . im_ekran_satir_veri($d, $kartMetin($c, 'stok', $r['stok_ref']), [], $kzMetin) . '>'
                . '<td class="im-h-urun">' . $kartAd($c, 'stok', $r['stok_ref']) . '</td><td class="im-h-amb">' . $kartAd($c, 'ambalaj', $r['ambalaj_ref']) . '</td>'
                . '<td class="sayi im-h-uc">' . h($kg($r['palet'])) . '</td><td class="sayi im-h-uc">' . h($kg($r['adet'])) . '</td>'
                . '<td class="sayi im-h-uc">' . h($kg($r['safi'])) . '</td><td class="sayi im-h-fire">' . h($kg($r['fire'])) . '</td><td class="sayi im-h-fkg"><b>' . h($kg($r['net'])) . '</b></td>'
                . '<td class="sayi im-h-fiyat">' . h($ondalik($r['fiyat'])) . '</td><td class="sayi im-h-tutar">' . h($para($r['tutar'])) . '</td>'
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
        . '<div><dt>Masraf</dt><dd>' . (($b['masraf_tutar'] ?? null) === null ? '<span class="muted">—</span>' : h($para($b['masraf_tutar'])) . ' ' . h($dv)) . '</dd></div>'
        . '<div><dt>Net tutar</dt><dd>' . (($b['net_tutar'] ?? null) === null ? '<span class="muted">—</span>' : h($para($b['net_tutar'])) . ' ' . h($dv)) . '</dd></div>'
        . '<div><dt>KDV %' . h(sebo_fatura_oran($b['kdv_orani'])) . '</dt><dd>' . h($para($b['kdv_tutari'])) . '</dd></div>'
        . '<div class="im-vurgu"><dt>Tutar (TL)</dt><dd>' . ($kurYok ? $kurYokRozet : h($para(sebo_fatura_tl_tutar($b)))) . '</dd></div>'
        . ($maliyetCan ? $maliyetSatiri(im_maliyet_yok($b) ? $maliyetYokRozet : h($para($b['maliyet_tutar'])))
            . '<div class="im-vurgu im-kz"><dt>K/Z (TL)</dt><dd>' . $kz(im_kz($b), im_kz_durum($b)) . '</dd></div>' : '')
        . '</dl>' . ($maliyetCan ? '<p class="muted im-not">K/Z = Tutar (TL, KDV dahil) − Maliyet.</p>' : '')
        . '</section></div>' . im_ekran_notlar(trim((string)($b['notlar'] ?? '')));

    // Maliyet kalemleri ve grup toplamları yalnız Maliyetler penceresinde (SEBO gibi)
    if ($maliyetCan) {
        $kalemler = im_maliyet_kalemleri($mal, $c);
        echo im_maliyet_pencere(['cari' => $cariAd, 'belge' => $belgeNo !== '' ? $belgeNo : '#' . $ref, 'ref' => (int)$b['sebo_ref'], 'kalemler' => $kalemler,
            'satirlar' => im_maliyet_satirlar_salt($kalemler, $ondalik, $para), 'para' => $para, 'kg' => $kg, 'ondalik' => $ondalik,
            'canli' => false, 'excel' => $kalemler && can('reports.export') ? im_url(['ref' => $ref, 'export' => 'xlsx']) : '']);
    }
    if ($maliyetCan && $y['denetim']) {
        $hata = array_values(array_filter($y['denetim'], static fn(array $d): bool => !$d['ok']));
        echo '<div class="card"><h3>Tutarlılık</h3>' . (!$hata ? '<p class="sebo-ok">✓ Toplamlar tutarlı.</p>'
            : '<ul class="sebo-yukleme-denetim">' . implode('', array_map(static fn(array $d): string => '<li class="sebo-hata">✗ ' . h($d['ad']) . ' <span class="muted">(' . h($d['deger']) . ')</span></li>', $hata)) . '</ul>') . '</div>';
    }
    echo im_ekran_dip(['Ref' => (string)(int)$b['sebo_ref'], 'İşlem' => (string)$b['user_act'], 'Kullanıcı' => (string)$b['user_name'], 'Tarih' => (string)$tarihSaat($b['user_time'])]);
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
    $yenFiyatRaw = $_SESSION['sfh_yenilenen_fiyat'] ?? null;
    unset($_SESSION['sfh_yenilenen_fiyat']);
    $yenFiyatSatir = is_array($yenFiyatRaw) && (int)($yenFiyatRaw['id'] ?? 0) === $taslakId && is_array($yenFiyatRaw['satirlar'] ?? null)
        ? array_flip(array_map('intval', $yenFiyatRaw['satirlar'])) : [];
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
    $tTop = im_taslak_toplam($b, $oz, $kdvOran);
    $kdvTl = $tTop['kdv_tl'];
    $tlTutar = $tTop['tl_tutar'];
    $karKdv = $tTop['kz'];
    $kzDurum = (string)($tTop['kz_durum'] ?? ($karKdv === null ? 'kur_yok' : 'var'));
    $yk = sfh_yukleme_oku($pdo, (int)$b['yukleme_ref']);
    [$c, $ortakAd] = im_taslak_kartlari($pdo, $t);
    $dv = $doviz($b);
    $duzenlenir = $editCan && $b['durum'] === 'taslak';
    // Bir faturada birden çok araç yüklemesi olabilir (SEBO gibi); tek yüklemede ekran eskisi gibidir
    $ykRefler = array_column($t['yuklemeler'], 'yukleme_ref');
    $ykCok = count($ykRefler) > 1;
    $ykEtiketler = $ykCok ? array_map(static fn(string $e): string => preg_replace('/^Araç yüklemesi /u', '', $e), im_yukleme_etiketleri($pdo, $ykRefler)) : [];
    $ykDegisir = $duzenlenir && !$duzeltme && sebo_taslak_yukleme_hazir($pdo);
    $dis = $duzenlenir ? '' : ' disabled';
    $ykBaslik = $yk === null ? 'ref ' . (int)$b['yukleme_ref'] : (string)$yk['baslik']['belge_no'] . ((string)$yk['baslik']['plaka'] !== '' ? ' · ' . (string)$yk['baslik']['plaka'] : '');
    $cariAd = (static function () use ($c, $b): string { $k = $c['cari'][(string)(int)($b['cari_ref'] ?? 0)] ?? null; return $k === null ? 'Cari #' . (int)($b['cari_ref'] ?? 0) : ($k['ad'] !== '' ? $k['ad'] : $k['kod']); })();
    $islemForm = static fn(string $islem, string $etiket, string $onay = '', string $sinif = 'btn btn-sm', string $ek = ''): string => '<form method="post" action="sebo_fatura_hazirla_kaydet.php" class="sebo-satir-form"'
        . ($onay !== '' ? ' data-onay="' . h($onay) . '"' : '') . '>' . $csrf . '<input type="hidden" name="islem" value="' . h($islem) . '"><input type="hidden" name="id" value="' . $taslakId . '">' . $ek
        . '<button type="submit" class="' . h($sinif) . '">' . h($etiket) . '</button></form>';

    $ekHazir = sebo_taslak_ek_hazir($pdo);
    $ek2Hazir = sebo_taslak_ek2_hazir($pdo);
    // Düzeltme taslağı SEBO'nun tutarlarını taşır: tutar fiyat × miktar ile çıkmıyorsa (fiyatsız, miktarı 0, yuvarlama) kaydet tutarı korusun.
    $tutarEsas = static fn(mixed $tutar, float $miktar, mixed $fiyat): string => $duzeltme && $tutar !== null
        && ($fiyat === null || abs(sfh_tutar($miktar, (float)$fiyat) - (float)$tutar) > 0.005) ? '1' : '0';
    $dugmeler = $ekleBtn . ($ykDegisir ? '<button type="button" class="btn btn-sm" data-yukleme-sec>Yükleme ekle</button>' : '')
        . '<a class="btn btn-sm" href="#im-maliyet" data-im-maliyet-ac>Maliyetler</a>'
        . ($ek2Hazir ? im_ekran_not_dugmesi(trim($gv('notlar', null, (string)$b['notlar'])) !== '') : '') . $yazdirMenu('ihracat_maliyet_yazdir.php?taslak=' . $taslakId, true, true);
    $diger = '';   // seyrek işler tek menüde
    if ($duzeltme && $faturaCan) $dugmeler .= '<a class="btn btn-sm" href="' . h(im_url(['ref' => (int)$b['sebo_ref']])) . '">Kesilmiş fatura</a>';
    if ($duzenlenir && !$duzeltme && !$yd['yok']) {
        $diger .= $islemForm('yenile', 'Yüklemeden yeniden hesapla', 'Miktarlar araç yüklemesinden ve reçetelerden yeniden hesaplanacak; fire ve fiyatlar korunur. Kaydedilmemiş değişiklikler kaybolur. Devam edilsin mi?');
        $diger .= $islemForm('fiyat_oner', 'Maliyet fiyatlarını yeniden öner', 'Tüm maliyet fiyatları güncel hesaplanan fiyata dönecek (elle girdikleriniz dahil); hesaplananı olmayan kalemler boş kalır. Satış fiyatı ve fire korunur. Devam edilsin mi?');
    }
    if ($deleteCan && ($b['durum'] === 'taslak' || ($b['durum'] === 'gonderildi' && $yd['fatura_ref'] === null))) $diger .= $islemForm('sil', 'Taslağı sil', 'Taslak kalıcı olarak silinecek. Emin misiniz?', 'btn btn-sm btn-danger');
    $sdurum = sfy_durumu($pdo, $duzeltme ? (int)$b['sebo_ref'] : -$taslakId);
    // Kaydet SEBO'ya da yazar (ayrı gönder düğmesi yok, v762); yazılamıyorsa nedeni burada görünür
    $yazabilir = $duzenlenir && sfy_kaydet_can($pdo, $b);
    $yazmaz = $yazabilir ? sfy_engel($pdo, $t, (int)($auth_user['id'] ?? 0)) : null;
    $yazNot = match (true) {
        !$duzenlenir => '',
        !$yazabilir => ' · Yalnız burada kayıtlı, SEBO\'ya yazma kapalı.',
        $yazmaz === null => '',
        $ykCok || $yd['yok'] => '',
        default => ' · Eksiği kalmayınca, kaydettiğinizde fatura açılır.',
    };
    if ($diger !== '') $dugmeler .= '<details class="im-yazdir-menu"><summary class="btn btn-sm">Diğer ▾</summary><div class="im-yazdir-liste im-diger-liste">' . $diger . '</div></details>';
    $faturaBelge = im_taslak_belge_no($pdo, $b, $yk);
    echo im_ekran_ust(($faturaBelge !== '' ? 'Fatura ' . h($faturaBelge) : 'Fatura') . ' <span class="sebo-rozet sfh-elle">' . ($duzeltme ? 'Düzeltme taslağı' : 'Taslak') . '</span>',
        ($ykCok ? count($ykRefler) . ' araç yüklemesi' : 'Araç yüklemesi ' . $ykBagla((int)$b['yukleme_ref'], $ykBaslik))
        . ($b['durum'] === 'gonderildi' ? ' · Bu taslaktan fatura açıldı.' : $yazNot),
        $dugmeler, $donBtn);

    if ($geriDegisti) {
        echo '<div class="card sebo-uyari im-cakisma-uyari" role="alert"><b>Taslak başka biri tarafından değiştirildi.</b> '
            . 'Sizin yazdıklarınız kutularda korunuyor; değişen alanların altında kayıtlı son değer gösteriliyor.'
            . '<div class="im-cakisma-dugmeler"><a class="btn btn-sm" href="' . h(im_url(['taslak' => $taslakId])) . '">Son hâli yükle</a>'
            . '<span class="muted">Üzerine yazmak isterseniz yeniden Kaydet’e basın.</span></div></div>';
    }
    $maliyetFark = $duzenlenir && !$duzeltme ? sfy_taslak_iptal_maliyet_farki($pdo, $t) : null;
    if ($sdurum !== null) echo '<div class="card sebo-uyari" role="status">' . h($sdurum['metin']) . '</div>';
    if ($maliyetFark !== null) {
        echo '<div class="card sebo-uyari im-maliyet-fark-uyari" role="alert">'
            . '<b>Maliyet silinen faturadakiyle aynı değil: ' . h($para($maliyetFark['eski'])) . ' yerine ' . h($para($maliyetFark['yeni'])) . '</b>'
            . '<span class="im-maliyet-fark-not">Fark varken SEBO\'ya yazılmaz. Maliyeti düzeltip farkı kapatın ya da onaylayıp kaydedin.</span>'
            . ($yazabilir ? '<label class="im-maliyet-onay"><input type="checkbox" name="maliyet_fark_onay" value="1" form="sfhForm"><span>Bu maliyetle kes</span></label>' : '')
            . '</div>';
    }
    $maliyetFarkYazmaz = $maliyetFark !== null && $yazmaz !== null && str_starts_with($yazmaz, 'Maliyet silinen faturadakiyle');
    if ($yazmaz !== null && !$maliyetFarkYazmaz && !$yd['yok'] && ($b['updated_at'] || $ykCok)) echo '<div class="card sebo-uyari" role="status"><b>SEBO\'ya yazılmadı.</b> ' . h($yazmaz) . '</div>';
    if ($ykCok) {
        echo '<div class="card im-yuklemeler"><b>Araç yüklemeleri</b><ul>';
        foreach ($ykRefler as $r) {
            $kopuk = in_array($r, $yd['yoklar'], true);
            echo '<li' . ($kopuk ? ' class="im-yk-kopuk"' : '') . '><span>' . $ykBagla($r, $ykEtiketler[$r]) . ($kopuk ? ' <span class="sebo-rozet sebo-yok">silinmiş ya da iptal</span>' : '') . '</span>'
                . ($ykDegisir ? $islemForm('yukleme_cikar', 'Çıkar', $ykEtiketler[$r] . ' yüklemesi bu faturadan çıkarılacak ve miktarlar yeniden hesaplanacak; kalan satırların fire ve fiyatı korunur. Kaydedilmemiş değişiklikler kaybolur. Devam edilsin mi?',
                    'btn btn-sm', '<input type="hidden" name="yukleme_ref" value="' . $r . '">') : '') . '</li>';
        }
        echo '</ul></div>';
    }
    if ($yd['yok'] && $ykCok) {
        echo '<div class="card sebo-uyari"><b>Araç yüklemelerinden biri silinmiş ya da iptal edilmiş.</b> ' . ($ykDegisir ? 'Yukarıdan o yüklemeyi çıkarabilirsiniz; ötekiler faturada kalır.' : 'Fatura bu yüklemenin eski miktarlarını taşıyor.') . '</div>';
    } elseif ($yd['yok']) {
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
    $faturaNoDb = ($b['fatura_no'] ?? null) === null || $b['fatura_no'] === '' ? '' : (string)(int)$b['fatura_no'];
    $avansDb = $giris($b['avans'] ?? null);

    echo '<form method="post" action="sebo_fatura_hazirla_kaydet.php" id="sfhForm" class="im-taslak-form"'
        . ' data-kur="' . h((string)($oz['kur'] ?? '')) . '" data-kdv="' . h((string)$kdvOran) . '" data-masraf="' . h((string)$tTop['masraf']) . '"'
        . ($geri !== null ? ' data-sfh-kirli="1"' : '') . '>' . $csrf
        . '<input type="hidden" name="islem" value="kaydet"><input type="hidden" name="id" value="' . $taslakId . '">'
        . '<input type="hidden" name="damga" value="' . h($damga) . '">';
    // Belge ve sevk alanları: çerçeveli kutu yazılır, gri kutu hesaptan / yüklemeden gelir
    $kutu = static function (string $etiket, string $alan, string $db, string $ozellik, string $sinif = '') use ($gv, $kayitliNot, $dis): string {
        return '<label class="im-alan im-a-' . $alan . (in_array($alan, IM_SEYREK_ALANLAR, true) ? ' im-seyrek' : '') . ($sinif !== '' ? ' ' . $sinif : '') . '"><span>' . h($etiket) . '</span><input name="' . $alan . '" ' . $ozellik . ' value="' . h($gv($alan, null, $db)) . '"' . $dis . '>' . $kayitliNot($alan, null, $db) . '</label>';
    };
    $ekKutu = static fn(string $etiket, string $alan, int $uz): string => $ekHazir ? $kutu($etiket, $alan, (string)($b[$alan] ?? ''), 'type="text" maxlength="' . $uz . '"') : '';
    $gonderimKutu = '';
    if ($ek2Hazir) {
        $gsDb = (string)(int)($b['gonderim_sekli'] ?? 0);
        $gsVal = $gv('gonderim_sekli', null, $gsDb);
        $gonderimKutu = '<label class="im-alan im-a-gonderim_sekli"><span>Gönderim şekli</span><select name="gonderim_sekli"' . $dis . '>';
        foreach (im_gonderim_secenekleri($pdo, (int)$gsDb) as $gsK => $gsAd) $gonderimKutu .= '<option value="' . $gsK . '"' . ((string)$gsK === $gsVal ? ' selected' : '') . '>' . h($gsAd) . '</option>';
        $gonderimKutu .= '</select>' . $kayitliNot('gonderim_sekli', null, $gsDb) . '</label>';
    }
    $dovKilitli = !$duzenlenir || sfh_taslak_doviz_kilitli($pdo, $t);
    if ($dovKilitli) {
        $dovizKutu = '<div class="im-alan im-salt im-a-doviz" title="Döviz araç yüklemesinden gelir"><span>Döviz</span><b data-sfh-doviz>' . h($dv !== '' ? $dv : '—') . '</b></div>';
    } else {
        $dovSecenek = sfh_doviz_secenekleri($pdo);
        $dovDb = (int)($b['dov_ref'] ?? 0) > 0 ? (string)(int)$b['dov_ref'] : '';
        if ($dovDb !== '' && !isset($dovSecenek[(int)$dovDb]) && $dv !== '') $dovSecenek[(int)$dovDb] = $dv;
        $dovVal = $gv('dov_ref', null, $dovDb);
        $dovizKutu = '<label class="im-alan im-a-doviz"><span>Döviz</span><select name="dov_ref" data-sfh="doviz" data-sfh-doviz' . $dis . '>'
            . '<option value="">—</option>';
        foreach ($dovSecenek as $dRef => $dKod) {
            $dovizKutu .= '<option value="' . $dRef . '" data-kod="' . h($dKod) . '"' . ((string)$dRef === $dovVal ? ' selected' : '') . '>' . h($dKod) . '</option>';
        }
        $dovizKutu .= '</select>' . $kayitliNot('dov_ref', null, $dovDb) . '</label>';
    }
    echo im_ekran_belge(
        im_ekran_alan('Cari', h($cariAd), 'im-genis im-a-cari') . im_ekran_alan('Şehir / Ülke', h(im_cari_sehir_ulke($pdo, $b['cari_ref'])), 'im-a-sehir') . $kutu('Tarih', 'tarih', (string)$b['tarih'], 'type="date" required')
        . ($ekHazir ? $kutu('Fatura No (Logo)', 'fatura_no', $faturaNoDb, 'type="text" inputmode="numeric" maxlength="18" data-buyuk-harf="hayir"') : '')
        . $dovizKutu
        . $kutu('Kur', 'dov_kuru', $giris($b['dov_kuru']), 'type="text" inputmode="decimal" data-sfh="kur"')
        . $ekKutu('Gönderici', 'gonderici', 80) . $ekKutu('Teslim kodu', 'teslim_kodu', 10) . $gonderimKutu . $ekKutu('Çıkış yeri', 'cikis_yeri', 60) . $ekKutu('Teslim yeri', 'teslim_yeri', 60)
        . ($ekHazir ? $kutu('Avans (Cash)', 'avans', $avansDb, 'type="text" inputmode="decimal" data-sfh="avans"') : '')
        . $ekKutu('GÇB No', 'gcb_no', 20) . $ekKutu('Takip No', 'takip_no', 20)
        . '<label class="im-alan im-genis im-a-aciklama im-seyrek"><span class="im-aciklama-ust">Açıklama <span class="im-sayac-metin" data-sfh-aciklama-sayac>' . $aciklamaLen . ' / ' . SFH_ACIKLAMA_SINIR . '</span></span>'
        . '<input type="text" name="aciklama" maxlength="' . $aciklamaMax . '" data-sfh-aciklama data-sfh-sinir="' . SFH_ACIKLAMA_SINIR . '" value="' . h($aciklamaVal) . '"' . $dis . '>'
        . '<span class="im-aciklama-uyari" data-sfh-aciklama-uyari' . ($aciklamaLen > SFH_ACIKLAMA_SINIR ? '' : ' hidden') . '>100 karakterden uzun (en fazla 100 karakter yazılabilir)</span>'
        . $kayitliNot('aciklama', null, $aciklamaDb) . '</label>',
        (!$ekHazir || !$ek2Hazir) && is_admin() ? '<p class="muted im-not">Taslak ek alanları için <a href="migrate.php#sebo-kopru">migrate.php › SEBO Köprüsü</a> kartını çalıştırın.</p>' : '',
        $geri !== null);

    // Satırlar: satıra ya da kutusuna dokununca altındaki maliyet şeridi o satırı gösterir (JS yazarken de günceller)
    $eksikGrup = im_satir_eksik_gruplar($t['satirlar'], $t['maliyet']);
    $serit = '';
    echo '<div class="card im-satir-kart"><h3>Satırlar <span class="muted">· ' . count($t['satirlar']) . '</span></h3>'
        . '<div class="table-wrap"><table class="data-table sebo-tablo tablo-kart sfh-satirlar im-satirlar" data-im-dagilim-tablo><thead><tr>'
        . '<th>Ürün</th><th>Ambalaj</th><th class="sayi">Palet</th><th class="sayi">Adet</th><th class="sayi">Net KG</th><th class="sayi">Fire</th><th class="sayi">Fatura KG</th>'
        . '<th class="sayi">Fiyat (<span data-sfh-doviz-etiket>' . h($dv) . '</span>)</th><th class="sayi">Tutar (<span data-sfh-doviz-etiket>' . h($dv) . '</span>)</th><th class="sayi">Maliyet fiyatı</th><th class="sayi">Satır K/Z</th><th class="im-h-dagilim"></th></tr></thead><tbody>';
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
        if ($serit === '' && $d !== null) $serit = im_ekran_serit($d, $kartMetin($c, 'stok', $s['stok_ref']), $satirEksik);
        echo '<tr class="im-secilir' . ($ilkSatirMi ? ' im-secili' : '') . '" tabindex="0" data-satir="' . $sid . '" data-no="' . (int)$s['satir_no'] . '" data-stok="' . (int)$s['stok_ref'] . '" data-amb="' . (int)$s['ambalaj_ref'] . '"' . ($ykCok ? ' data-yk="' . (int)$s['yukleme_ref'] . '"' : '') . ' data-safi="' . h((string)(float)$s['safi']) . '"' . (is_array($s['palet_tanimlari']) ? ' data-palet="' . implode('|', $s['palet_tanimlari']) . '"' : '')
            . im_ekran_satir_veri($d, $kartMetin($c, 'stok', $s['stok_ref']), $satirEksik, $kzMetin) . '>'
            . '<td class="im-h-urun">' . $kartAd($c, 'stok', $s['stok_ref']) . ($ykCok ? '<span class="im-satir-yk">' . h($ykEtiketler[(int)$s['yukleme_ref']] ?? '') . '</span>' : '') . '</td>'
            . '<td class="im-h-amb">' . $kartAd($c, 'ambalaj', $s['ambalaj_ref']) . '</td>'
            . '<td class="sayi im-h-uc">' . h($kg($s['palet'])) . '</td><td class="sayi im-h-uc">' . h($kg($s['adet'])) . '</td><td class="sayi im-h-uc">' . h($kg($s['safi'])) . '</td>'
            . '<td class="sayi im-h-giris im-h-fire"><input class="im-giris im-giris-fire" type="text" inputmode="decimal" name="fire[' . $sid . ']" data-sfh="fire" aria-label="Fire" value="' . h($gv('fire', $sid, $fireDb)) . '"' . $dis . '>' . $kayitliNot('fire', $sid, $fireDb) . '</td>'
            . '<td class="sayi im-h-fkg" data-sfh="net">' . h($kg($s['net'])) . '</td>'
            . '<td class="sayi im-h-giris im-h-fiyat"><input class="im-giris im-giris-fiyat' . (isset($yenFiyatSatir[$sid]) ? ' im-fiyat-yenilendi' : '') . '" type="text" inputmode="decimal" name="fiyat[' . $sid . ']" data-sfh="fiyat"' . (isset($yenFiyatSatir[$sid]) ? ' data-sfh-yenilendi="1"' : '') . ' aria-label="Fiyat" value="' . h($gv('fiyat', $sid, $fiyatDb)) . '"' . $dis . '>'
            . '<span class="im-kaynak-alt">' . h($kaynakEtiket) . '</span>' . $kayitliNot('fiyat', $sid, $fiyatDb) . '</td>'
            . '<td class="sayi im-h-giris im-h-tutar"><input class="im-giris im-giris-tutar" type="text" inputmode="decimal" name="tutar[' . $sid . ']" data-sfh="tutar" aria-label="Tutar" value="' . h($gv('tutar', $sid, $tutarDb)) . '"' . $dis . '>'
            . '<input type="hidden" name="tutar_elle[' . $sid . ']" data-sfh="tutar_elle" value="' . h($gv('tutar_elle', $sid, $tutarEsas($s['tutar'], (float)$s['net'], $s['fiyat']))) . '">' . $kayitliNot('tutar', $sid, $tutarDb) . '</td>'
            . '<td class="sayi im-h-mf" data-sfh="kg_maliyet_tl">' . ($d === null ? '' : h($ondalik($d['fiyat']))) . '</td>'
            . '<td class="sayi im-h-kz" data-sfh="satir_kz">' . ($d === null ? '' : $kz($s['tutar'] === null ? null : $d['kz'], $kzDur)) . '</td>'
            . im_ekran_satir_kutulari($d, $satirEksik) . '</tr>';
    }
    echo '</tbody><tfoot><tr><th colspan="2">Toplam · ' . count($t['satirlar']) . ' satır</th>'
        . '<th class="sayi">' . h($kg($b['palet'])) . '</th><th class="sayi">' . h($kg($b['adet'])) . '</th>'
        . '<th class="sayi">' . h($kg($oz['safi'])) . '</th>'
        . '<th class="sayi" data-oz="fire">' . h($kg($b['fire'])) . '</th>'
        . '<th class="sayi" data-oz="net2">' . h($kg($oz['net'])) . '</th><th></th>'
        . '<th class="sayi" data-oz="tutar2">' . h($para($oz['tutar'])) . '</th><th></th><th></th><th class="im-h-dagilim"></th></tr></tfoot></table></div>'
        . '<p class="muted im-not">Fiyat ya da tutardan birini yazın.</p>' . $serit . ($serit !== '' ? $satirNotu : '')
        . ($oz['eksik_satis'] > 0 ? '<p class="sebo-uyari-metin">⚠ ' . $oz['eksik_satis'] . ' satırın satış fiyatı boş.</p>' : '') . '</div>';

    // Maliyet kalemleri formun İÇİNDEKİ Maliyetler penceresinde durur; sayfada yalnız toplam ve fiyatsız kalem uyarısı kalır
    $kalemler = im_maliyet_kalemleri($t['maliyet'], $c, $ortakAd);
    $bosKalem = array_values(array_filter($kalemler, static fn(array $k): bool => $k['fiyat'] === null));

    // Miktarlar + Partiler (solda), Toplam (sağda; JS canlı günceller)
    $kzGoster = $kz($karKdv, $kzDurum);
    $masrafDb = $giris($b['masraf_tutar'] ?? null);
    $kdvDb = (string)(int)round($kdvOran);
    $partiler = $yk === null && !$ykCok ? [] : im_partiler_yuklemeler($pdo, $ykRefler);
    $cp = $partiler ? sebo_palet_kart_cozum($pdo, $partiler, [['stok', 'stok_ref'], ['ambalaj', 'ambalaj_ref']]) : [];
    $brut = array_sum(array_map(static fn(array $s): float => (float)($s['darali'] ?? 0), $t['satirlar']));
    echo '<div class="im-iki"><div class="im-iki-sol">' . im_ekran_miktarlar([
            'Palet' => [$kg($b['palet']), '', im_ekran_palet_notu($t['satirlar'], $b['palet'])], 'Adet' => [$kg($b['adet']), '', ''],
            'Brüt KG' => [$brut > 0 ? $kg($brut) : '', '', ''], 'Dara KG' => [$brut > 0 ? $kg($brut - (float)$oz['safi']) : '', '', ''], 'Net KG' => [$kg($oz['safi']), '', ''],
            'Fire' => [$kg($b['fire']), 'fire2', ''], 'Fatura KG' => [$kg($oz['net']), 'net', ''],
        ]) . im_ekran_partiler($partiler, $ykCok, static fn(mixed $r): string => $kartAd($cp, 'stok', $r), static fn(mixed $r): string => $kartAd($cp, 'ambalaj', $r)) . '</div>'
        . '<section class="card im-toplam-kart"><h3>Toplam</h3><dl class="im-toplam" id="sfhOzet">'
        . '<div><dt>Tutar</dt><dd data-oz="tutar">' . h($para($oz['tutar'])) . ' ' . h($dv) . '</dd></div>'
        . ($ek2Hazir
            ? '<div class="im-toplam-giris"><dt><label for="imMasraf">Masraf</label></dt><dd><input class="im-giris" id="imMasraf" type="text" inputmode="decimal" name="masraf_tutar" data-sfh="masraf" value="' . h($gv('masraf_tutar', null, $masrafDb)) . '"' . $dis . '>' . $kayitliNot('masraf_tutar', null, $masrafDb) . '</dd></div>'
                . '<div><dt>Net tutar</dt><dd data-oz="net_tutar">' . h($para($tTop['net_tutar'])) . ' ' . h($dv) . '</dd></div>'
                . '<div class="im-toplam-giris"><dt><label for="imKdv">KDV %</label> <input class="im-giris im-giris-kdv" id="imKdv" type="text" inputmode="numeric" maxlength="3" name="kdv_orani" data-sfh="kdv" value="' . h($gv('kdv_orani', null, $kdvDb)) . '"' . $dis . '>' . $kayitliNot('kdv_orani', null, $kdvDb) . '</dt>'
            : '<div><dt>KDV %' . h(sebo_fatura_oran($kdvOran)) . '</dt>')
        . '<dd data-oz="kdv">' . ($kdvTl === null ? '<span class="muted">—</span>' : h($para($kdvTl))) . '</dd></div>'
        . '<div class="im-vurgu"><dt>Tutar (TL)</dt><dd data-oz="satis_tl">' . ($tlTutar === null ? '<span class="muted">kur yok</span>' : h($para($tlTutar))) . '</dd></div>'
        . $maliyetSatiri('<span data-oz="maliyet">' . h($para($oz['maliyet'])) . '</span>')
        . '<div><dt>Kg başı maliyet</dt><dd data-oz="kg_maliyet">' . ($oz['kg_maliyet'] === null ? '—' : h($ondalik($oz['kg_maliyet'], 4))) . ' TL</dd></div>'
        . '<div class="im-vurgu im-kz"><dt>K/Z (TL)</dt><dd><span data-oz="kar">' . $kzGoster . '</span>'
        . ' <span class="sebo-rozet sebo-gecikmeli" data-sfh-eksik-rozet' . ($oz['eksik_maliyet'] > 0 ? '' : ' hidden') . '>eksik fiyat var</span></dd></div>'
        . '</dl><p class="sebo-uyari-metin im-not" data-sfh-eksik-uyari' . ($bosKalem ? '' : ' hidden') . '><a href="#im-maliyet-' . ($bosKalem[0]['id'] ?? 0) . '" data-sfh-eksik-git>' . h(im_maliyet_eksik_metin(count($bosKalem))) . '</a></p>'
        . '<p class="muted im-not">K/Z = Tutar (TL, KDV dahil) − Maliyet.</p></section></div>';

    $sonFiyat = $duzenlenir ? sfh_son_maliyet_fiyatlari($pdo, array_column($kalemler, 'stok_ref')) : [];
    echo im_maliyet_pencere(['cari' => $cariAd, 'belge' => $faturaBelge, 'ref' => $duzeltme ? (int)$b['sebo_ref'] : 0, 'kalemler' => $kalemler, 'para' => $para, 'kg' => $kg, 'ondalik' => $ondalik, 'canli' => true, 'eksik' => count($bosKalem), 'kaydet' => $duzenlenir, 'kirli' => $geri !== null,
            'sonVar' => count(array_filter($bosKalem, static fn(array $k): bool => isset($sonFiyat[$k['grubu'] . '|' . $k['stok_ref']]))),
            'not' => $duzeltme ? 'Kalemler kesilmiş faturadan kopyalandı.' : 'Ambalaj ve palet miktarları reçetelerden gelir; ürün ve ortak maliyet miktarı değiştirilebilir.',
            'excel' => can('reports.export') ? im_url(['taslak' => $taslakId, 'export' => 'xlsx']) : '',
            'satirlar' => im_maliyet_satirlar_yaz($kalemler, ['gv' => $gv, 'kayitliNot' => $kayitliNot, 'tutarEsas' => static fn(array $k): string => $tutarEsas($k['tutar'], (float)$k['miktar'], $k['fiyat']),
                'dis' => $dis, 'giris' => $giris, 'ondalik' => $ondalik, 'son' => $sonFiyat, 'gun' => $gun])]);
    if ($ek2Hazir) {
        $notDb = (string)$b['notlar'];
        echo im_ekran_notlar('', '<textarea name="notlar" rows="8" maxlength="' . SFH_EK2_ALANLAR['notlar']['uz'] . '" data-im-not aria-label="Notlar" data-buyuk-harf="hayir"' . $dis . '>' . h($gv('notlar', null, $notDb)) . '</textarea>'
            . $kayitliNot('notlar', null, $notDb) . '<p class="muted im-not">Not, taslağı kaydedince saklanır.</p>');
    }
    echo im_ekran_dip(['Ref' => $duzeltme ? (string)(int)$b['sebo_ref'] : '', 'Hazırlandı' => (string)$tarihSaat((string)$b['created_at']), 'Son düzeltme' => $b['updated_at'] ? (string)$tarihSaat((string)$b['updated_at']) : '']);
    echo '</form>';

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
    if ($ykDegisir) {
        require_once __DIR__ . '/config/ihracat_maliyet_yukleme_sec.php';
        echo '<link rel="stylesheet" href="assets/palet-fisleri.css?v=' . (int)@filemtime(__DIR__ . '/assets/palet-fisleri.css') . '">';
        echo im_yukleme_sec_pencere($csrf, true, $taslakId, $cariAd . ' · eklenebilecek araç yüklemeleri');
        echo '<script src="assets/ihracat-maliyet-yukleme-sec.js?v=' . (int)@filemtime(__DIR__ . '/assets/ihracat-maliyet-yukleme-sec.js') . '" defer></script>';
    }
    echo '<script src="assets/sebo_fatura_hazirla.js?v=' . h(APP_SURUM) . '" defer></script>';
    echo '<script src="assets/ihracat_maliyet.js?v=' . h(APP_SURUM) . '" defer></script></div>';
    render_footer();
    exit;
}
// Liste sekmeleri yukarıda render_header()'dan önce config/ihracat_maliyet_liste.php ile çalıştırılır.
echo '</div>';
render_footer();
