<?php
// =========================================================
// config/kasa_ui.php — Kasa render yardımcıları (include-only; yalnız fonksiyon bildirir)
//
// v783: Kasa Fişleri ekranı config/kasa_fis_liste.php + config/kasa_fis_pencere.php'dedir (sınıf öneki kf-); burası ona yalnız kapı açar.
// Sayfalar (kasa_fisleri / kasa_tanimlari / kasa_cikti) veriyi config/kasa_core.php'den okur, işaretlemeyi BURADAN alır.
// Sınıf öneki `ks-`, kök `.kasa#kasa`, ID/data-* kancaları `ks*` (assets/kasa.js sözleşmesi). Burada SORGU YAZILMAZ (yalnız kasa_core
// okuyucuları + cari_core okuyucuları), hiçbir yazma yoktur. HTML'e giren HER dinamik değer h() ile kaçışlanır.
// Para kuruş tam sayıdır; para birimleri ASLA toplanmaz (her biri ayrı satır/rozet).
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

// ── Varlıklar / ortak parçalar ──────────────────────────────────────────────

function kasa_assets(): void
{
    echo '<link rel="stylesheet" href="assets/kasa.css?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/kasa.css') . '">' . "\n";
}

/** Kasa Fişleri görünüşü: pencere tasarımından SONRA yüklenir. */
function kasa_fis_css(): void
{
    echo '<link rel="stylesheet" href="assets/kasa-fisleri.css?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/kasa-fisleri.css') . '">' . "\n";
}

function kasa_scripts(string $dosya = 'kasa.js'): void
{
    echo '<script src="assets/doviz_oto.js?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/doviz_oto.js') . '"></script>' . "\n";
    echo '<script src="assets/' . $dosya . '?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/' . $dosya) . '"></script>' . "\n";
}

/** Üst sekme şeridi. $aktif: fisler|tanimlar */
function kasa_ust_menu(string $aktif): string
{
    $s = ['fisler' => ['kasa_fisleri.php', 'Kasa Fişleri'], 'tanimlar' => ['kasa_tanimlari.php', 'Kasa Tanımları']];
    $o = '<nav class="ks-sekmeler" aria-label="Kasa">';
    foreach ($s as $k => [$url, $ad]) $o .= '<a class="ks-sekme" href="' . h($url) . '"' . ($k === $aktif ? ' aria-current="page"' : '') . '>' . h($ad) . '</a>';
    return $o . '<a class="ks-sekme ks-sekme--dis" href="cari_kartlari.php">Cari İşlemler</a></nav>';
}

/**
 * Şema yok kartı (sekme şeridi YOK). $eksik: kasa_eksik_semalar() — sıra: Cari önce, Kasa sonra.
 * @param list<array{ad:string,kart:string}> $eksik
 */
function kasa_sema_uyari(array $eksik): string
{
    $lnk = '';
    foreach ($eksik as $e) $lnk .= '<a class="btn btn-primary" data-sema-eksik="' . h($e['kart']) . '" href="migrate.php#' . h($e['kart']) . '">Şema Migrasyon &rsaquo; ' . h($e['ad']) . '</a> ';
    return '<div class="kasa"><div class="ks-uyari" data-ks-sema role="alert"><span class="ks-uyari-ikon" aria-hidden="true">&#9888;</span><div>'
        . '<h2>Kasa tabloları kurulmamış</h2>'
        . '<p>Kasa modülünün veritabanı tabloları bu sunucuda henüz oluşturulmadı. Yönetici: Şema Migrasyon sayfasında önce <b>Cari İşlemler</b>, ardından <b>Kasa</b> kartını çalıştırın.</p>'
        . '<div class="ks-uyari-eylem">' . $lnk . '</div></div></div></div>';
}

function kasa_bos(string $baslik, string $ack, string $eylem = '', string $etiket = 'h2'): string
{
    return '<div class="ks-bos"><' . $etiket . '>' . h($baslik) . '</' . $etiket . '><p>' . h($ack) . '</p>'
        . ($eylem !== '' ? '<div class="ks-bos-eylem">' . $eylem . '</div>' : '') . '</div>';
}

/** <script type=application/json> içine güvenli JSON (</script> kaçışı). */
function kasa_json_script(string $id, mixed $v): string
{
    return '<script type="application/json" id="' . h($id) . '">' . json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
}

function kasa_json_attr(mixed $v): string
{
    return h((string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function kasa_tarih_tr(string $d): string
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) ? $m[3] . '.' . $m[2] . '.' . $m[1] : $d;
}

/** "1.234,56 ₺" */
function kasa_para(int $kurus, string $pb): string { return cari_tutar_bicim($kurus, $pb); }

/** Bakiye metni (eksi → kırmızı sınıf). */
function kasa_bakiye_html(int $kurus, string $pb, string $sinif = ''): string
{
    return '<span class="ks-tutar' . ($kurus < 0 ? ' ks-eksi' : '') . ($sinif !== '' ? ' ' . $sinif : '') . '">' . h(kasa_para($kurus, $pb)) . '</span>';
}

function kasa_tip_rozet(string $tip): string
{
    return '<span class="ks-rozet ks-rozet--tip">' . ($tip === 'banka' ? '&#127974; ' : '&#128181; ') . h(kasa_tipler()[$tip] ?? $tip) . '</span>';
}

// ── Süzgeç ──────────────────────────────────────────────────────────────────

// ── Sol sütun: kasa kartları ────────────────────────────────────────────────

// ── Fiş listesi ─────────────────────────────────────────────────────────────

/** Satır açıklaması: ana metin + ikincil metin. @return array{0:string,1:string} */
function kasa_satir_aciklama(array $r): array
{
    $tur = (string)$r['tur'];
    if ($tur === 'virman') {
        $k = (string)($r['karsi_kasa_ad'] ?? '');
        if ($k === '') return [(string)$r['aciklama'] !== '' ? (string)$r['aciklama'] : 'Virman', ''];   // defter satırlarında karşı kasa adı yoktur
        return [$r['yon'] === 'C' ? '→ ' . $k : '← ' . $k, (string)$r['aciklama']];
    }
    if (!empty($r['cari_unvan'])) return [(string)$r['cari_unvan'], (string)$r['aciklama']];
    if (!empty($r['kalem_ad'])) return [(string)$r['kalem_ad'], (string)$r['aciklama']];
    return [(string)$r['aciklama'] !== '' ? (string)$r['aciklama'] : (kasa_tur_bilgi($tur, true)['etiket'] ?? $tur), ''];
}

// ── Detay (modal içeriği; ?parca=detay) ─────────────────────────────────────

/** Hareketi okur; kasa aktif depoda görünmüyorsa null. */
function kasa_hareket_gorunur_oku(PDO $pdo, int $id): ?array
{
    $h = kasa_hareket_oku($pdo, $id);
    if ($h === null) return null;
    $kasa = kasa_kart_oku($pdo, (int)$h['kasa_id']);
    return $kasa !== null && kasa_gorunur($kasa) ? $h : null;
}

/** Liste kendiliğinden yenilensin mi? (yalnız SEBO eşitlemesi açıkken) */
function kasa_canli(PDO $pdo): bool
{
    return function_exists('sebo_sg_acik') && sebo_sg_acik($pdo, 'kasa') !== null;
}

// ── Modallar ────────────────────────────────────────────────────────────────

// ── Fiş sayfası gövdesi ─────────────────────────────────────────────────────

/** ?parca=pencere|canli kısmi yanıtı ve ?cikti=yazdir|xlsx|ozet (header/footer YOK). Yanıt verildiyse true (çağıran exit eder). */
function kasa_parca(PDO $pdo): bool { return kfl_parca($pdo); }

/** Kasa Fişleri gövdesi: 23 sütunlu liste + pencereler (config/kasa_fis_liste.php, config/kasa_fis_pencere.php). */
function kasa_fisleri_govde(PDO $pdo): string { return kfl_ekran($pdo); }

// ── Tanımlar ────────────────────────────────────────────────────────────────

/** Kart düzenleme verisi (düğmenin data-kart özniteliği). */
function kasa_kart_json(array $k): array
{
    return ['id' => (int)$k['id'], 'kod' => (string)$k['kod'], 'ad' => (string)$k['ad'], 'tip' => (string)$k['tip'], 'para_birimi' => (string)$k['para_birimi'], 'depo' => (string)$k['depo'],
        'banka_adi' => (string)($k['banka_adi'] ?? ''), 'sube' => (string)($k['sube'] ?? ''), 'iban' => (string)($k['iban'] ?? ''), 'eksi_izin' => (int)$k['eksi_izin'], 'aciklama' => (string)($k['aciklama'] ?? ''),
        'aktif' => (int)$k['aktif'], 'hareketli' => (int)$k['hareket_say'] > 0];
}

/** Kasa kartı modalı (#ksModalKart). */
function kasa_modal_kart(string $kodOneri): string
{
    $tipOpt = ''; foreach (kasa_tipler() as $v => $ad) $tipOpt .= '<option value="' . h($v) . '">' . h($ad) . '</option>';
    $pbOpt = ''; foreach (cari_para_birimleri() as $p) $pbOpt .= '<option value="' . h($p) . '">' . h($p) . '</option>';
    $depoOpt = '<option value="">Tüm depolar</option>';
    foreach (depot_options() as $d) if (depot_visible_to_user((string)$d)) $depoOpt .= '<option value="' . h($d) . '">' . h($d) . '</option>';
    return '<div class="pm-overlay" id="ksModalKart" hidden><div class="pm-dialog pt ks-dialog ks-dialog--genis ks-dialog--uzun" role="dialog" aria-modal="true" aria-labelledby="ksKartBaslik">'
        . '<div class="pm-header"><span class="ks-tutamac" aria-hidden="true"></span><h2 class="pm-title" id="ksKartBaslik">Yeni kasa</h2><button type="button" class="pm-close" data-ks-kapat aria-label="Kapat">&#10005;</button></div>'
        . '<form method="post" action="kasa_kaydet.php" data-ks-ajax data-ok="Kasa kaydedildi" novalidate>'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="islem" value="kart_kaydet"><input type="hidden" name="id" value=""><input type="hidden" name="geri" value="kasa_tanimlari.php?sekme=kasa">'
        . '<div class="pm-body"><div class="flash flash-error ks-form-hata" role="alert" hidden></div>'
        . '<fieldset class="ks-bolum"><legend>Temel</legend><div class="ks-form-grid">'
        . '<label class="pm-label ks-span2"><span>Ad <b class="ks-zorunlu" aria-hidden="true">*</b></span><input type="text" name="ad" maxlength="150" required autocomplete="off" data-ilk-odak></label>'
        . '<label class="pm-label"><span>Kasa kodu</span><input type="text" name="kod" maxlength="30" value="' . h($kodOneri) . '" data-oneri="' . h($kodOneri) . '" autocomplete="off" style="text-transform:uppercase"><span class="ks-ipucu">Boş bırakılırsa otomatik verilir</span></label>'
        . '<label class="pm-label"><span>Tip</span><select name="tip" data-ks-tip>' . $tipOpt . '</select></label>'
        . '<label class="pm-label"><span>Para birimi</span><select name="para_birimi">' . $pbOpt . '</select><span class="ks-ipucu" data-pb-kilit hidden>Hareketli kasada değiştirilemez</span></label>'
        . '<label class="pm-label"><span>Depo</span><select name="depo">' . $depoOpt . '</select><span class="ks-ipucu">Boş = tüm depolarda görünür</span></label>'
        . '</div></fieldset>'
        . '<fieldset class="ks-bolum ks-banka" data-banka hidden><legend>Banka</legend><div class="ks-form-grid">'
        . '<label class="pm-label"><span>Banka adı</span><input type="text" name="banka_adi" maxlength="100" autocomplete="off"></label>'
        . '<label class="pm-label"><span>Şube</span><input type="text" name="sube" maxlength="100" autocomplete="off"></label>'
        . '<label class="pm-label ks-span2"><span>IBAN <small class="ks-ipucu">isteğe bağlı</small></span><input type="text" name="iban" maxlength="40" autocomplete="off" spellcheck="false" placeholder="TR00 0000 0000 0000 0000 0000 00" style="text-transform:uppercase"></label>'
        . '</div></fieldset>'
        . '<fieldset class="ks-bolum"><legend>Diğer</legend><div class="ks-form-grid">'
        . '<label class="ks-onay ks-span2"><input type="checkbox" name="eksi_izin" value="1"><span>Eksi bakiyeye izin ver (uyarı/engel çıkmaz)</span></label>'
        . '<label class="ks-onay ks-span2"><input type="checkbox" name="aktif" value="1" checked><span>Aktif (pasif kasa yeni hareket almaz)</span></label>'
        . '<label class="pm-label ks-span2"><span>Açıklama</span><textarea name="aciklama" rows="2" maxlength="500"></textarea></label>'
        . '</div></fieldset></div>'
        . '<div class="pm-footer"><span class="ks-klavye">Ctrl+Enter kaydeder · Esc kapatır</span><button type="button" class="btn" data-ks-kapat>Vazgeç</button><button type="submit" class="btn btn-primary">Kaydet</button></div>'
        . '</form></div></div>';
}

/** Kasa kartı listesi paneli (Tanımlar › Kasalar). */
function kasa_tanim_kasa_panel(PDO $pdo, bool $gizli, bool $yaz): string
{
    $kartlar = kasa_kart_listesi($pdo)['satirlar'];
    $csrf = h(csrf_token());
    $h = '<section class="ks-tanim-govde" id="ksPanelKasa" role="tabpanel" aria-labelledby="ksTabKasa"' . ($gizli ? ' hidden' : '') . '><div class="ks-panel-ust"><div><h2>Kasa ve banka hesapları</h2>'
        . '<p>Banka hesabı da bir kasa kartıdır (tip: Banka Hesabı). Hareketi olan kasanın para birimi değişmez, kasa silinmez; pasifleştirilir.</p></div>'
        . ($yaz ? '<button type="button" class="btn btn-primary" data-ks-modal="kart">+ Yeni kasa</button>' : '') . '</div>';
    if (!$kartlar) return $h . kasa_bos('İlk kasanızı ekleyin', 'Nakit kasa ya da banka hesabı tanımlayın; hareketler bu kartlara işlenir.', $yaz ? '<button type="button" class="btn btn-primary" data-ks-modal="kart">İlk kasanızı ekleyin</button>' : '', 'h3') . '</section>';
    $h .= '<ul class="ks-kk-liste">';
    foreach ($kartlar as $k) {
        $id = (int)$k['id']; $pasif = (int)$k['aktif'] !== 1; $pb = (string)$k['para_birimi']; $hareketli = (int)$k['hareket_say'] > 0;
        $alt = array_filter([(string)$k['kod'], $k['tip'] === 'banka' ? trim((string)($k['banka_adi'] ?? '') . ' ' . (string)($k['sube'] ?? '')) : '', $k['tip'] === 'banka' ? (string)($k['iban'] ?? '') : '',
            (string)$k['depo'] !== '' ? $k['depo'] : 'Tüm depolar', $hareketli ? (int)$k['hareket_say'] . ' hareket' : 'hareket yok'], static fn($x) => $x !== '');
        $h .= '<li class="ks-kk' . ($pasif ? ' ks-kk--pasif' : '') . '" data-id="' . $id . '"><div class="ks-kk-bas"><div class="ks-kk-ad">' . h($k['ad']) . '</div><div class="ks-kk-roz">' . kasa_tip_rozet((string)$k['tip']) . '<span class="ks-rozet">' . h($pb) . '</span>'
            . ($pasif ? '<span class="ks-rozet ks-rozet--pasif">Pasif</span>' : '') . ((int)$k['eksi_izin'] === 1 ? '<span class="ks-rozet ks-rozet--uyari">Eksiye izinli</span>' : '') . '</div></div>'
            . '<div class="ks-kk-alt">' . h(implode(' · ', $alt)) . '</div><div class="ks-kk-bak"><span class="ks-bakiye-ad">Bakiye</span>' . kasa_bakiye_html((int)$k['bakiye'], $pb) . '</div><div class="ks-kk-eylem">'
            . '<a class="btn btn-sm" href="' . h('kasa_fisleri.php?kasa=' . $id) . '">Fişler</a>';
        if ($yaz) {
            $h .= '<button type="button" class="btn btn-sm" data-ks-modal="kart" data-duzenle="1" data-kart="' . kasa_json_attr(kasa_kart_json($k)) . '">Düzenle</button>'
                . '<form method="post" action="kasa_kaydet.php" data-ks-ajax data-ok="' . ($pasif ? 'Kasa aktifleştirildi' : 'Kasa pasifleştirildi') . '" class="ks-icerik"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="kart_durum">'
                . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="aktif" value="' . ($pasif ? '1' : '0') . '"><input type="hidden" name="geri" value="kasa_tanimlari.php?sekme=kasa">'
                . '<button type="submit" class="btn btn-sm" data-ks-islem="kart_durum">' . ($pasif ? 'Aktifleştir' : 'Pasifleştir') . '</button></form>'
                . ($hareketli
                    ? '<button type="button" class="btn btn-sm ks-tehlike" disabled title="Hareketi olan kasa silinemez; pasifleştirin">Sil</button>'
                    : '<form method="post" action="kasa_kaydet.php" data-ks-ajax data-ok="Kasa silindi" data-onay="Bu kasa kalıcı olarak silinecek. Emin misiniz?" class="ks-icerik"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="kart_sil">'
                      . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="geri" value="kasa_tanimlari.php?sekme=kasa"><button type="submit" class="btn btn-sm ks-tehlike" data-ks-islem="kart_sil">Sil</button></form>');
        }
        $h .= '</div></li>';
    }
    return $h . '</ul></section>';
}

/** Gelir / gider kalemi paneli. @param array<int,array>|null $cariler id → cari kartı (null = kaleme cari bağlanamıyor: kolon kurulmamış) */
function kasa_tanim_panel(PDO $pdo, string $tur, string $panelId, string $tabId, bool $gizli, bool $yaz, ?array $cariler = null): string
{
    $cariAlan = static fn(string $deger): string => $cariler === null ? '' : '<label class="pm-label ks-tanim-cari"><span>Cari <small class="ks-ipucu">isteğe bağlı</small></span><input type="text" name="cari_ara" list="ksKalemCari" value="' . h($deger) . '" placeholder="Kod ya da unvan" autocomplete="off" spellcheck="false"></label>';
    $liste = kasa_tanim_listesi($pdo, $tur);
    $csrf = h(csrf_token());
    $geri = 'kasa_tanimlari.php?sekme=' . $tur;
    $max = 0; foreach ($liste as $t) $max = max($max, (int)$t['sira']);
    $baslik = ['gelir' => 'Gelir Kalemleri', 'gider' => 'Gider Kalemleri'][$tur];
    $ack = ['gelir' => 'Gelir fişinde seçilir (faiz geliri, diğer gelir…). Kullanılan kalem silinemez, pasifleştirilir.', 'gider' => 'Gider fişinde seçilir (yakıt, yemek, nakliye…). Kullanılan kalem silinemez, pasifleştirilir.'][$tur];
    $h = '<section class="ks-tanim-govde" id="' . $panelId . '" role="tabpanel" aria-labelledby="' . $tabId . '"' . ($gizli ? ' hidden' : '') . '><h2>' . h($baslik) . '</h2><p>' . h($ack) . '</p>';
    if ($cariler !== null) $h .= '<p>Kaleme bağlanan cari SEBO eşitlemesinde kullanılır: bu kalemle girilen fiş SEBO\'ya o cariyle yazılır, SEBO\'da o cariye kesilen fiş burada bu kalemde açılır. Aynı cari birden çok kaleme bağlanırsa SEBO\'dan gelen fiş sırada ilk kaleme yazılır.</p>';
    if ($yaz) {
        $h .= '<form class="ks-tanim-ekle" method="post" action="kasa_kaydet.php" data-ks-ajax data-ok="Tanım eklendi" novalidate><input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="islem" value="tanim_kaydet"><input type="hidden" name="tur" value="' . h($tur) . '"><input type="hidden" name="geri" value="' . h($geri) . '">'
            . '<label class="pm-label"><span>Yeni ' . h(mb_strtolower(kasa_tanim_turleri()[$tur])) . '</span><input type="text" name="ad" maxlength="100" autocomplete="off" required></label>' . $cariAlan('')
            . '<label class="pm-label ks-tanim-sira"><span>Sıra</span><input type="number" name="sira" value="' . ($max + 10) . '" min="0" max="99999" inputmode="numeric"></label>'
            . '<button type="submit" class="btn btn-primary">+ Ekle</button></form>';
    }
    if (!$liste) return $h . kasa_bos('Henüz kalem yok', 'Yukarıdan ilk kalemi ekleyin.', '', 'h3') . '</section>';
    $h .= '<ul class="ks-tanim-liste">';
    foreach ($liste as $t) {
        $id = (int)$t['id']; $aktif = (int)$t['aktif'] === 1; $kul = (int)$t['kullanim'];
        $cari = $cariler !== null && !empty($t['cari_id']) ? ($cariler[(int)$t['cari_id']] ?? null) : null;
        $cariAd = $cari !== null ? $cari['kod'] . ' — ' . $cari['unvan'] : '';
        $alt = 'Sıra ' . (int)$t['sira'] . ($kul > 0 ? ' · ' . $kul . ' harekette kullanıldı' : '') . ($cariAd !== '' ? ' · Cari: ' . $cariAd : '');
        $h .= '<li class="ks-tanim-satir' . ($aktif ? '' : ' ks-tanim-satir--pasif') . '" data-id="' . $id . '"><div class="ks-tanim-ad">' . h($t['ad']) . '<small>' . h($alt) . '</small></div><div class="ks-tanim-eylem">';
        if ($yaz) {
            $h .= '<form method="post" action="kasa_kaydet.php" data-ks-ajax data-ok="Tanım güncellendi" class="ks-icerik"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="tanim_durum">'
                . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="geri" value="' . h($geri) . '">'
                . '<label class="ks-aktif"><input type="checkbox" role="switch" data-id="' . $id . '" name="aktif" value="1"' . ($aktif ? ' checked' : '') . ' aria-label="' . h($t['ad']) . ' aktif"><span>Aktif</span></label>'
                . '<noscript><button type="submit" class="btn btn-sm">Uygula</button></noscript></form>'
                . '<button type="button" class="btn btn-sm" data-tanim-duzen aria-label="' . h($t['ad']) . ' düzenle">Düzenle</button>';
            if ($kul === 0) {
                $h .= '<form method="post" action="kasa_kaydet.php" data-ks-ajax data-ok="Tanım silindi" data-onay="Bu kalem silinecek. Emin misiniz?" class="ks-icerik"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="tanim_sil">'
                    . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="geri" value="' . h($geri) . '"><button type="submit" class="btn btn-sm ks-tehlike" aria-label="' . h($t['ad']) . ' sil">Sil</button></form>';
            }
        } else {
            $h .= '<span class="ks-rozet ' . ($aktif ? 'ks-rozet--aktif' : 'ks-rozet--pasif') . '">' . ($aktif ? 'Aktif' : 'Pasif') . '</span>';
        }
        $h .= '</div></li>';
        if ($yaz) {
            $h .= '<li class="ks-tanim-satir ks-tanim-satir--duzen" hidden><form method="post" action="kasa_kaydet.php" data-ks-ajax data-ok="Tanım güncellendi" class="ks-tanim-duzen-form" novalidate>'
                . '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="islem" value="tanim_kaydet"><input type="hidden" name="tur" value="' . h($tur) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="geri" value="' . h($geri) . '">'
                . '<label class="pm-label"><span>Ad</span><input type="text" name="ad" value="' . h($t['ad']) . '" maxlength="100" required></label>' . $cariAlan($cariAd)
                . '<label class="pm-label ks-tanim-sira"><span>Sıra</span><input type="number" name="sira" value="' . (int)$t['sira'] . '" min="0" max="99999" inputmode="numeric"></label>'
                . '<div class="ks-tanim-eylem"><button type="button" class="btn" data-tanim-vazgec>Vazgeç</button><button type="submit" class="btn btn-primary">Kaydet</button></div></form></li>';
        }
    }
    return $h . '</ul></section>';
}

/** Tanımlar sayfası gövdesi. ?sekme=kasa|gelir|gider · ?yeni=1 (kasa sekmesinde yeni kasa modalı açık) */
function kasa_tanimlari_govde(PDO $pdo): string
{
    $yaz = kasa_can('tanim');
    $sekme = (string)($_GET['sekme'] ?? 'kasa');
    if (!in_array($sekme, ['kasa', 'gelir', 'gider'], true)) $sekme = 'kasa';
    $sek = ['kasa' => ['ksTabKasa', 'ksPanelKasa', 'Kasalar'], 'gelir' => ['ksTabGelir', 'ksPanelGelir', 'Gelir Kalemleri'], 'gider' => ['ksTabGider', 'ksPanelGider', 'Gider Kalemleri']];
    $nav = ''; $paneller = '';
    $cariler = kasa_tanim_cari_hazir($pdo) ? array_column(cari_kart_listesi($pdo, [])['satirlar'], null, 'id') : null;
    $dl = '';
    foreach ($yaz ? (array)$cariler : [] as $c) if ((int)$c['aktif'] === 1) $dl .= '<option value="' . h($c['kod'] . ' — ' . $c['unvan']) . '"></option>';
    foreach ($sek as $k => [$tab, $panel, $ad]) {
        $say = $k === 'kasa' ? count(kasa_kart_listesi($pdo)['satirlar']) : count(kasa_tanim_listesi($pdo, $k));
        $nav .= '<a class="ks-tanim-nav-oge" role="tab" id="' . $tab . '" href="kasa_tanimlari.php?sekme=' . $k . '" data-sekme="' . $k . '" aria-selected="' . ($sekme === $k ? 'true' : 'false') . '" aria-controls="' . $panel . '">' . h($ad) . ' <small>' . $say . '</small></a>';
        $paneller .= $k === 'kasa' ? kasa_tanim_kasa_panel($pdo, $sekme !== $k, $yaz) : kasa_tanim_panel($pdo, $k, $panel, $tab, $sekme !== $k, kasa_can('tanim'), $cariler);
    }
    $yeni = $yaz && $sekme === 'kasa' && ($_GET['yeni'] ?? '') === '1';
    return '<div class="kasa pt" id="kasa" data-sayfa="tanim"' . ($yeni ? ' data-yeni="kart"' : '') . '>' . kasa_ust_menu('tanimlar') . '<div class="ks-ustsatir"><h1>Kasa Tanımları</h1></div><div class="ks-tanim">'
        . '<div class="ks-tanim-nav" role="tablist" aria-label="Tanım türleri">' . $nav . '</div><div class="ks-tanim-icerik">' . $paneller . '</div></div>'
        . '<p class="ks-bilgi-kutu">Para birimi başına bakiye tutulur; farklı para birimleri birbirine eklenmez. Kasa hareketleri silinmez, düzeltme iptal + yeni kayıtla yapılır.</p>'
        . ($yaz ? kasa_modal_kart(kasa_kod_oner($pdo)) : '') . ($dl !== '' ? '<datalist id="ksKalemCari">' . $dl . '</datalist>' : '') . '</div>';
}

// ── Kasa defteri çıktısı (kasa_cikti.php) ───────────────────────────────────

/**
 * A4 dikey kasa defteri gövdesi (siyah-beyaz). $d: kasa_defter() sonucu; $firma: siparis_inv_ihracatci().
 * @param array{kasa:array,pb:string,bas:string,bit:string,devir:int,satirlar:list<array>,donem_giris:int,donem_cikis:int,kapanis:int} $d
 */
function kasa_defter_yazdir_html(array $d, array $firma): string
{
    $pb = $d['pb']; $k = $d['kasa'];
    $donem = ($d['bas'] !== '' ? kasa_tarih_tr($d['bas']) : 'başlangıç') . ' – ' . ($d['bit'] !== '' ? kasa_tarih_tr($d['bit']) : kasa_tarih_tr(date('Y-m-d')));
    $trs = '<tr class="kasa-yz-devir"><td colspan="5">DEVİR (dönem başı bakiye)</td><td class="ks-sayi"></td><td class="ks-sayi"></td><td class="ks-sayi">' . h(kasa_para($d['devir'], $pb)) . '</td></tr>';
    foreach ($d['satirlar'] as $r) {
        [$ana, $alt] = kasa_satir_aciklama($r);
        $trs .= '<tr><td class="ks-tar">' . h(kasa_tarih_tr((string)$r['tarih'])) . '</td><td>' . h($r['belge_no']) . '</td><td>' . h(kasa_tur_bilgi((string)$r['tur'], true)['etiket'] ?? (string)$r['tur']) . '</td>'
            . '<td>' . h($ana) . ($alt !== '' ? '<br><small>' . h($alt) . '</small>' : '') . '</td><td>' . h((string)($r['evrak_no'] ?? '')) . '</td>'
            . '<td class="ks-sayi">' . ($r['yon'] === 'G' ? h(kasa_para((int)$r['tutar_kurus'], $pb)) : '') . '</td><td class="ks-sayi">' . ($r['yon'] === 'C' ? h(kasa_para((int)$r['tutar_kurus'], $pb)) : '') . '</td>'
            . '<td class="ks-sayi">' . h(kasa_para((int)$r['yurume'], $pb)) . '</td></tr>';
    }
    if (!$d['satirlar']) $trs .= '<tr><td colspan="8" class="kasa-yz-bos">Bu dönemde hareket yok.</td></tr>';
    $meta = array_filter([(string)$k['kod'], kasa_tipler()[$k['tip']] ?? '', $pb, $k['tip'] === 'banka' ? trim((string)($k['banka_adi'] ?? '') . ' ' . (string)($k['sube'] ?? '')) : '', $k['tip'] === 'banka' ? (string)($k['iban'] ?? '') : ''], static fn($x) => $x !== '');
    return '<div class="kasa-yz"><div class="kasa-yz-ust"><div class="kasa-yz-firma"><b>' . h($firma['unvan'] ?? '') . '</b></div>'
        . '<div class="kasa-yz-belge"><div class="kasa-yz-tur">KASA DEFTERİ</div><table><tr><th>Kasa</th><td>' . h($k['ad']) . '</td></tr><tr><th>Bilgi</th><td>' . h(implode(' · ', $meta)) . '</td></tr>'
        . '<tr><th>Dönem</th><td>' . h($donem) . '</td></tr><tr><th>Basım</th><td>' . h(date('d.m.Y H:i')) . '</td></tr></table></div></div>'
        . '<table class="kasa-yz-satir"><thead><tr><th>Tarih</th><th>Belge No</th><th>Tür</th><th>Açıklama</th><th>Evrak</th><th class="ks-sayi">Giriş</th><th class="ks-sayi">Çıkış</th><th class="ks-sayi">Bakiye</th></tr></thead><tbody>' . $trs . '</tbody></table>'
        . '<table class="kasa-yz-toplam"><tr><th>Devir</th><td data-yz="devir">' . h(kasa_para($d['devir'], $pb)) . '</td></tr><tr><th>Dönem girişi</th><td data-yz="giris">' . h(kasa_para($d['donem_giris'], $pb)) . '</td></tr>'
        . '<tr><th>Dönem çıkışı</th><td data-yz="cikis">' . h(kasa_para($d['donem_cikis'], $pb)) . '</td></tr><tr class="kasa-yz-buyuk"><th>KAPANIŞ BAKİYESİ</th><td data-yz="kapanis">' . h(kasa_para($d['kapanis'], $pb)) . '</td></tr></table>'
        . '<div class="kasa-yz-imza"><div>Hazırlayan</div><div>Kontrol / Onay</div></div>'
        . '<div class="kasa-yz-alt">İptal edilen hareketler deftere dahil değildir. Bu çıktı bilgi amaçlıdır, resmî defter değildir.</div></div>';
}
