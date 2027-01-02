<?php
// =========================================================
// cari_kartlari.php — Cari Kayıt Kartları: SEBO ikizi (Palet Fişleri liste düzeni + SEBO 8 sekmeli kart penceresi).
// YALNIZ GET; tüm yazmalar cari_kaydet.php'de.
//   ?tip=<kod> &pasif=1            üst çubuk süzgeci (tip değişince liste yenilenir)
//   ?id=N [&sekme=genel|musteri|hks|uretici|uyari|ozel|ihracat|ek]   kart penceresi açık gelir
//   ?yeni=1  yeni kart penceresi   ?kopya=N  çoğaltma penceresi
//   ?parca=detay|ekstre|kart|hks   kısmi yanıt (header/footer YOK)
//   ?cikti=yazdir|xlsx             liste yazdırma / Excel çıktısı (reports.export + export_audit)
// Kapı: muhasebe_sayfa_can('cari_kartlari') → cari_kapi('read'); tablo yoksa şema uyarı kartı.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/cari_core.php';
require_once __DIR__ . '/config/cari_ui.php';
require_once __DIR__ . '/config/cari_kart_liste.php';
require_once __DIR__ . '/config/cari_kart_pencere.php';
require_once __DIR__ . '/config/kullanici_tercih.php';
require_once __DIR__ . '/config/sebo_kart_yaz.php';   // ayrıntıdaki SEBO durum satırı
require_once __DIR__ . '/config/cari_hks.php';        // "H.K.S. Bildirim" sekmesi (salt okunur; kapı cari_hks_can)
require_once __DIR__ . '/config/hizli_kart.php';      // ortak Hızlı Ekle (yalnız cari türü)
require_once __DIR__ . '/config/hizli_kart_ui.php';
$auth_user = require_login();
if (!muhasebe_sayfa_can('cari_kartlari')) { forbidden(); }
cari_kapi('read');
cari_no_store();
$pdo = db();
cari_sayfa_kapisi($pdo);

$parca   = (string)($_GET['parca'] ?? '');
$cikti   = (string)($_GET['cikti'] ?? '');
$selId   = max(0, (int)($_GET['id'] ?? 0));
$kopyaId = max(0, (int)($_GET['kopya'] ?? 0));
$yeniAc  = (string)($_GET['yeni'] ?? '') === '1';
$sekme   = (string)($_GET['sekme'] ?? 'genel');
$gecerliSekmeler = ['genel', 'musteri', 'hks', 'uretici', 'uyari', 'ozel', 'ihracat', 'ek', 'ekstre', 'bilgiler'];
if (!in_array($sekme, $gecerliSekmeler, true)) $sekme = 'genel';

$kart  = $selId > 0 ? cari_kart_oku($pdo, $selId) : null;
$kopya = ($kart === null && $kopyaId > 0) ? cari_kart_oku($pdo, $kopyaId) : null;

// ── Liste süzgeci ──
$tipHam = (string)($_GET['tip'] ?? '');
$F = [
    'tip'    => isset(cari_tipler($pdo, true)[$tipHam]) ? $tipHam : '',
    'pasif'  => (string)($_GET['pasif'] ?? '') === '1' || (string)($_GET['durum'] ?? '') === 'pasif',
    'q'      => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
    'grup'   => mb_substr(trim((string)($_GET['grup'] ?? '')), 0, 100),
    'bakiye' => in_array((string)($_GET['bakiye'] ?? ''), ['borclu', 'alacakli', 'sifir'], true) ? (string)$_GET['bakiye'] : '',
];

// ── Yazdır / Excel çıktısı ──
if ($cikti === 'yazdir' || $cikti === 'xlsx') {
    ckl_cikti($pdo, $cikti, $F);
}

// ── Kısmi yanıtlar (pencere içeriği, ekstre, kart JSON, HKS) ──
if ($parca !== '') {
    if ($parca === 'detay' && ($yeniAc || $kopya !== null)) {
        echo ckp_pencere_html($pdo, null, $kopya, $sekme, $_GET);
        exit;
    }
    if ($kart === null) {
        http_response_code(404);
        if ($parca === 'kart') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'hata' => 'Cari kart bulunamadı.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo '<div class="flash flash-error" role="alert">Cari kart bulunamadı.</div>';
        exit;
    }
    if ($parca === 'kart') {
        header('Content-Type: application/json; charset=utf-8');
        $j = cari_kart_json($kart);
        if (cari_sebo_ek_hazir($pdo)) $j['sebo_ek'] = cari_sebo_ek_oku($pdo, (int)$kart['id']);
        echo json_encode(['ok' => true, 'kart' => $j], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($parca === 'hks') {
        if (!cari_hks_can()) {
            http_response_code(403);
            echo '<div class="flash flash-error" role="alert">HKS Bildirim sekmesi için yetkiniz yok.</div>';
            exit;
        }
        echo cari_hks_panel_html($pdo, $kart);
        exit;
    }
    if ($parca === 'ekstre') {
        $E = cari_ekstre_durum($pdo, $kart, $_GET);
        echo cari_ekstre_panel_html($pdo, $kart, $E);
        exit;
    }
    if ($parca === 'detay') {
        echo ckp_pencere_html($pdo, $kart, null, $sekme, $_GET);
        exit;
    }
    http_response_code(400);
    exit;
}

// ── Liste ve başlangıç verileri ──
$L = ckl_satirlar($pdo, $F);
$tumAktif = cari_kart_listesi($pdo, ['aktif' => 1])['satirlar'];
$odeme = array_map(static fn(array $t): string => (string)$t['ad'], cari_tanim_listesi($pdo, 'odeme_sekli', true));
$uid = (int)($auth_user['id'] ?? 0);
$tercih = kt_oku($pdo, $uid, 'cari_kartlari.tablo') ?? [];

$hkSecenek = hizli_kart_secenekler($pdo, ['cari']);
$hkDugme = hizli_kart_dugme_html('cari', ['git' => 'cari_kartlari.php?id={id}', 'sinif' => 'ck-tb'], $pdo);

// Başlangıçta pencere açıksa içeriği sunucudan bas (açılışta kayma / bekleme yok)
$acikPencereHtml = '';
$acikPencereBaslik = 'Cari Kayıt Kartı';
if ($kart !== null) {
    $acikPencereHtml = ckp_pencere_html($pdo, $kart, null, $sekme, $_GET);
    $acikPencereBaslik = 'Cari Kayıt Kartı — ' . (string)$kart['kod'] . ' · ' . (string)$kart['unvan'];
} elseif ($yeniAc || $kopya !== null) {
    $acikPencereHtml = ckp_pencere_html($pdo, null, $kopya, $sekme, $_GET);
    $acikPencereBaslik = $kopya !== null ? 'Cari Kayıt Kartı — Çoğalt' : 'Cari Kayıt Kartı — Yeni';
}

render_header('Cari Kayıt Kartları');
cari_assets();
require __DIR__ . '/config/cari_pencere_css.php';
echo '<link rel="stylesheet" href="assets/cari-kartlari.css?v=' . (int)@filemtime(__DIR__ . '/assets/cari-kartlari.css') . '">' . "\n";
render_flash();
$geriUrl = 'cari_kartlari.php' . ($kart !== null ? '?id=' . (int)$kart['id'] : '');
$ekModallar = cari_modal_hareket(['geri' => $geriUrl, 'tur' => 'tahsilat', 'kilitli' => null, 'odeme' => $odeme])
    . cari_modal_iptal($geriUrl)
    . cari_json_script('crCariVeri', cari_veri_dizisi($tumAktif));
echo ckl_sayfa_html($pdo, $L, $F, $kart !== null ? (int)$kart['id'] : null, $hkDugme, $tercih, $acikPencereHtml, $acikPencereBaslik, $ekModallar);
cari_scripts();
echo '<script src="assets/cari-kartlari.js?v=' . (int)@filemtime(__DIR__ . '/assets/cari-kartlari.js') . '"></script>' . "\n";
echo hizli_kart_bilesen_html($hkSecenek);
render_footer();
