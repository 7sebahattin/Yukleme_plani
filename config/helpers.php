<?php
// =========================================================
// config/helpers.php
// Görüntü yardımcıları, biçimleme, CSRF, flash, DB sorguları
// db.php tarafından require edilir.
// =========================================================

declare(strict_types=1);
require_once __DIR__ . '/role_permission_matrix.php';

// Uygulama sürüm damgası — sidebar altında gösterilir (Hal Bildirimi paneli
// PANEL_SURUM'u ile aynı amaç: sunucudaki dosyanın güncel olup olmadığını
// gözle doğrulamak). sw.js'teki CACHE_NAME sayısıyla EŞLENİR — anlamlı bir
// değişiklik yapıp SW cache'i artırdığınızda BU DEĞERİ DE aynı sayıya çekin.
if (!defined('APP_SURUM')) {
    define('APP_SURUM', 'v716');
}

require_once __DIR__ . '/db_tx_helpers.php';
require_once __DIR__ . '/cache_export_helpers.php';
require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/ops_topbar.php';

// --- HTML kaçışı ---
function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// --- Sayı parse (virgül/nokta tolere) ---
function num($v): float {
    if ($v === null || $v === '') return 0.0;
    $s = str_replace([' ', "\xc2\xa0"], '', (string)$v);
    // Türkçe format: nokta=binler ayırıcı, virgül=ondalık (ör. "1.234,560")
    // is_numeric kısa yolu kullanılmaz: "40.960" → is_numeric=true → 40.96 (yanlış!)
    if (str_contains($s, ',')) {
        $s = str_replace('.', '', $s); // binler noktasını sil
        $s = str_replace(',', '.', $s); // ondalık virgülü → nokta
    } else {
        $s = str_replace('.', '', $s); // nokta her zaman binler ayracıdır (ör. "40.960" → 40960)
    }
    return is_numeric($s) ? (float)$s : 0.0;
}

function intval_safe($v): int {
    if ($v === null || $v === '') return 0;
    if (is_numeric($v)) return (int)$v;
    return (int)preg_replace('/[^0-9-]/', '', (string)$v);
}

// Edit formları için: DB değerini num()-uyumlu Türkçe formata çevirir.
// Türkçe: nokta=binler ayracı, virgül=ondalık → "24.300" veya "24.300,50"
// num("24.300") = 24300, num("24.300,50") = 24300.5  — doğru parse edilir.
// Sıfır/null → '' döner (input boş kalır).
function fmt_edit_num($v, int $decimals = 0): string
{
    if ($v === null || $v === '') return '';
    $f = (float)$v;
    if (abs($f) < 0.000001) return '';
    return number_format($f, $decimals, ',', '.');
}

// --- Güvenli PHP oturumu (PHPSESSID) ---
function app_session_start(): void {
    if (session_status() !== PHP_SESSION_NONE) return;
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        $secure = function_exists('is_https')
            ? is_https()
            : ((!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
                || (($_SERVER['SERVER_PORT'] ?? '') === '443')
                || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_start();
}

function app_session_regenerate(): void {
    app_session_start();
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        session_regenerate_id(true);
    }
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}

// --- Kantar / etiket görseli doğrulama (yalnız raster JPEG/PNG/WebP + finfo; SVG/HTML ret) ---
function kantar_foto_dogrula(string $raw, int $maxBytes = 12582912): ?array {
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > $maxBytes) return null;
    if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=\s]+)$#', $raw, $m)) {
        return null;
    }
    $bin = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
    if ($bin === false || $bin === '') return null;
    $allowed = ['image/jpeg', 'image/png', 'image/webp'];
    $detected = $m[1];
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $real = (string)$fi->buffer($bin);
        if (!in_array($real, $allowed, true)) return null;
        $detected = $real;
    }
    return [
        'mime' => $detected,
        'raw'  => $bin,
        'data' => 'data:' . $detected . ';base64,' . base64_encode($bin),
    ];
}

// --- CSRF ---
function csrf_token(): string {
    app_session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function is_json_request(): bool {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') return true;
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) return true;
    if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) return true;
    return false;
}

function csrf_check(?string $token): void {
    app_session_start();
    // Geçerli token → sorun yok
    if (!empty($_SESSION['csrf']) && is_string($token) && hash_equals($_SESSION['csrf'], $token)) {
        return;
    }

    // CSRF başarısız. JSON/AJAX isteklerde düzgün JSON hata dön.
    $wants_json = is_json_request();
    if (!$wants_json) {
        // Çoğu fetch çağrısı Accept/X-Requested-With göndermez; ama JSON endpoint'ler
        // csrf_check'ten önce JSON yanıt başlığı set eder — bunu güvenilir sinyal kabul et.
        foreach (headers_list() as $h) {
            if (stripos($h, 'content-type:') === 0 && stripos($h, 'application/json') !== false) {
                $wants_json = true;
                break;
            }
        }
    }

    http_response_code(403);
    if ($wants_json) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'    => false,
            'error' => 'Güvenlik doğrulaması başarısız.',
            'code'  => 403,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    die('Güvenlik doğrulaması başarısız (CSRF).');
}

// --- Tarih biçimleme ---
function fmt_date(?string $d): string {
    if (!$d) return '';
    $ts = strtotime($d);
    if (!$ts) return h($d);
    return date('d.m.Y', $ts);
}

function fmt_datetime(?string $d): string {
    if (!$d) return '';
    $ts = strtotime($d);
    if (!$ts) return h($d);
    return date('d.m.Y H:i', $ts);
}

// --- Kg biçimle: tam sayıya yuvarla, nokta binlik ayraç (toplam kg için) ---
function fmt_kg($v): string {
    return number_format((int)round((float)$v), 0, '', '.');
}

// --- Birim dara kg: ondalıklı, gereksiz sıfır yok, virgül ondalık ayraç ---
function fmt_unit_kg($v): string {
    $s = rtrim(rtrim(number_format((float)$v, 3, ',', '.'), '0'), ',');
    return $s === '' ? '0' : $s;
}

function fmt_money($v): string {
    return number_format((float)$v, 2, ',', '.');
}

// --- Aktif tanımları çek ---
function get_definitions_by_type(string $type): array {
    $st = db()->prepare("SELECT id, name, unit_dara_kg
                         FROM material_definitions
                         WHERE type = :t AND is_active = 1
                         ORDER BY name ASC");
    $st->execute([':t' => $type]);
    return $st->fetchAll();
}

/** Aktif malzemeler + bu paletlerde kayıtlı pasif malzemeler (v700: pencerede görünmeyen pasif malzeme kaydedince silinmesin). */
function malzeme_listesi_kullanilanla(array $pallets): array {
    $liste = get_all_active_materials();
    $eksik = [];
    foreach ($pallets as $p) foreach ((array)($p['materials'] ?? []) as $m) $eksik[(int)($m['material_id'] ?? 0)] = true;
    unset($eksik[0]);
    foreach ($liste as $m) unset($eksik[(int)$m['id']]);
    if (!$eksik) return $liste;
    $st = db()->prepare('SELECT id, type, name, unit_dara_kg FROM material_definitions WHERE id IN (' . implode(',', array_fill(0, count($eksik), '?')) . ') ORDER BY type, name');
    $st->execute(array_keys($eksik));
    return array_merge($liste, $st->fetchAll());
}
function get_all_active_materials(): array {
    return db()->query("SELECT id, type, name, unit_dara_kg
                        FROM material_definitions
                        WHERE is_active = 1
                        ORDER BY type, name")->fetchAll();
}

// --- Tanım türü etiketleri (tek kaynak) ---
function definition_types(): array {
    return [
        'firma'         => 'Firma',
        'tedarikci'     => 'Tedarikçi',
        'depo'          => 'Depo',
        'cikis_nedeni'  => 'Çıkış Nedeni',
        'bolge'         => 'Bölge',
        'urun'          => 'Ürün',
        'urun_cesidi'   => 'Ürün Cinsi',
        'marka'         => 'Marka',
        'lokasyon'      => 'Lokasyon',
        'kasa_cinsi'    => 'Kasa Cinsi',
        'palet_tipi'    => 'Palet Tipi',
        'sapka'         => 'Şapka',
        'kosebent'      => 'Köşebent',
        'serit'         => 'Şerit',
        'casus'         => 'Casus',
        'kasa_etiketi'  => 'Kasa Etiketi',
        'minti'         => 'Minti',
        'kenar_kartonu' => 'Kenar Kartonu',
        'taban_kagidi'  => 'Taban Kağıdı',
        'sale'          => 'Şale',
        'viyol'         => 'Viyol',
        'kose_karton'   => 'Köşe Karton',
        'kraft_kagit'   => 'Kraft Kağıt',
        'file'          => 'File',
        'diger'         => 'Diğer',
        // ── Sevkiyat / kayıt alanı tanımları (Sprint Öneri-01) ──
        // Yükleme kaydı formundaki serbest metin alanlarının öneri havuzu.
        // MALZEME DEĞİLLER — non_material_definition_types() ile stok
        // modülünün tür listelerinden hariç tutulurlar.
        'alici'           => 'Alıcı',
        'gumruk'          => 'Gümrük',
        'nakliye_sirketi' => 'Nakliye Şirketi',
        'sofor'           => 'Şoför',
        'telefon'         => 'Telefon',
        'on_plaka'        => 'Ön Plaka',
        'arka_plaka'      => 'Arka Plaka',
        'ulasim'          => 'Ulaşım',
        'gidecek_ulke'    => 'Gideceği Ülke',
    ];
}

// ── Malzeme OLMAYAN tanım türleri — TEK KAYNAK ────────────
// Stok modülü "Malzeme Türü" listeleri bu türleri göstermemeli.
// ms_material_types(), ms_excluded_types(), malzeme_stok_import ve
// reports.php hepsi buradan beslenir; yeni bir lookup türü eklenince
// tek yerde güncellenir (önceden 4 ayrı kopya vardı).
function non_material_definition_types(): array {
    return [
        'firma', 'tedarikci', 'depo', 'bolge', 'urun', 'urun_cesidi', 'marka', 'lokasyon', 'cikis_nedeni',
        'alici', 'gumruk', 'nakliye_sirketi', 'sofor', 'telefon', 'on_plaka', 'arka_plaka', 'ulasim', 'gidecek_ulke',
    ];
}

// ── PALETE GİYDİRİLEN SARF MALZEME TÜRLERİ — TEK KAYNAK ────
// "Malzeme Ekle" listeleri (record_view toplu modal + palet modalı) ve
// api_bulk_material doğrulaması buradan beslenir.
// Hariç tutulanlar:
//   - non_material_definition_types(): lookup/ticari türler (firma, depo,
//     alıcı, telefon, şoför, plaka…) — bunlar MALZEME DEĞİL.
//   - kasa_cinsi / palet_tipi: malzeme türü olsalar da yapısaldır, kendi
//     ayrı seçim alanları var; giydirme malzemesi olarak eklenmezler.
function pallet_material_types(): array {
    $skip = array_merge(non_material_definition_types(), ['kasa_cinsi', 'palet_tipi']);
    return array_values(array_diff(array_keys(definition_types()), $skip));
}

function is_pallet_material_type(string $type): bool {
    return in_array($type, pallet_material_types(), true);
}

// Subdirectory-safe base URL (kök için '', hks/ için '../', vb.)
function base_url(): string {
    $dir   = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
    $depth = ($dir === '/' || $dir === '') ? 0 : substr_count(trim($dir, '/'), '/') + 1;
    return $depth > 0 ? str_repeat('../', $depth) : '';
}

// --- Ortak header/footer parçaları ---

/**
 * Masaüstü (≥1024px) sabit sol sidebar navigasyonu.
 * Yalnızca CSS ile desktop'ta görünür; mobil/tablet'te gizlidir.
 * Permission mantığı topbar ile aynı can()/is_admin() üzerinden çalışır.
 */
/**
 * Personel Takibi ailesine ait sayfalar — aktif-sekme vurgusu İÇİN.
 *
 * ⚠ TEK kaynak: hem masaüstü sidebar'ı hem mobil bottomnav bu listeyi
 * okur. İki yere kopyalanırsa ayrışır ve kullanıcı bir alt sayfada
 * hangi sekmenin aktif olduğunu göremez.
 *
 * Yazdırma sayfaları (*_yazdir.php) BİLEREK listede YOK — onlar
 * render_header()/render_footer() çağırmaz, kendi minimal HTML
 * iskeletini kullanır (sidebar/bottomnav zaten hiç basılmaz).
 */
function nav_ptak_sayfalari(): array {
    return [
        'personel_takip.php',
        'personel.php', 'personel_form.php', 'personel_kartlar.php', 'giris_cikis.php',
        'cavuslar.php', 'cavus_form.php', 'isci_kartlari.php', 'isci_tipleri.php',
        'gunluk_isci_giris_cikis.php', 'gunluk_isci_puantaj.php', 'gunluk_isci_puantaj_detay.php',
        'puantaj_cizelgesi.php',   // v552 Aylık Puantaj Çizelgesi (yazdır sayfası render_header çağırmaz → listede yok)
        'cavus_fiyatlari.php', 'cavus_hakedis.php', 'cavus_hakedis_detay.php',
        'cavus_odeme.php', 'cavus_cari.php', 'cavus_ekstre.php', 'raporlar.php',
        'cavus_toplu_dokum.php', 'cavus_toplu_dokum_detay.php',
        'mesai_degerlendirme.php', 'manuel_cikis.php',
        'mesai_toplu_onay.php',   // v507 Toplu Mesai Onayı
        // v503 Buçuklu Çıkışlar (çıkış dakikası :30 olanları düzeltme, yalnız yönetici)
        'bucuklu_cikislar.php',
        'servis_hesabi.php',   // v532 Servis Hesabı (servisçi cari)
        'servis_odemeleri.php',   // v533 Servisçi Ödemeleri (ayrı sayfa)
        'cavus_donem_raporu.php',
        // v507 Günlük Üretim (işlenen mal + işçi başı verim)
        'gunluk_uretim.php', 'gunluk_uretim_yukle.php',
        // v446 Fiş Excel'i Yükle
        'gunluk_fis_yukle.php',
        // v464 Fiş düzeltme: etkilenen fişler raporu + (şifreli) fiş yüklemelerini geri al
        'cavus_fis_geri_al.php', 'cavus_fis_rapor.php',
        // v468 Mesai Değerlendirme / Manuel Çıkış kayıt seçici
        'personel_kayit_sec.php',
        // v354 Ters Kart Takip
        'ters_kart.php', 'ters_kart_havuz.php', 'ters_kart_sayim.php', 'ters_kart_cikis.php', 'ters_kart_mutabakat.php',
    ];
}

/**
 * Mail Merkezi yetki kapısı — TEK KAYNAK. Sidebar, mobil alt çubuk
 * (nav_alt_izinler), first_allowed_page(), index.php kartı ve mail_* sayfa /
 * AJAX kapılarının HEPSİ bunu çağırır ("kart görünüyor, sayfa 403" olmasın).
 *
 *  read  : mail.read              (Mail Merkezi; yöneticinin eklediği TÜM aktif hesapları görür — şirket içi model 2026-12-20)
 *  reply : mail.reply  + read     (cevap / iletme taslağı yazar; göndermek için send gerekir)
 *  send  : mail.send   + read     (mail gönder / cevapla / ilet)
 *  admin : mail.admin             (hesap ekle / düzenle / kimlik bilgisi / senkron günlüğü; tüm hesaplar, pasif dahil)
 *
 * is_admin() ve mail.admin her şeyi açar (admin rolüne seed uygulanmadığı için
 * can_beyan() ile aynı kilitlenme önlemi). can() yoksa FAIL-CLOSED (can_beyan'ın
 * tersine: mail içeriği hassas veri). Hesap bazlı kapsam ayrıca
 * mail_gorunur_hesap_idleri() ile (config/mail_core.php) denetlenir: yönetici = tüm hesaplar, mail.read = tüm AKTİF hesaplar.
 */
function can_mail(string $perm): bool {
    if (!function_exists('can')) return false;
    $adm = (function_exists('is_admin') && is_admin()) || can('mail.admin');
    if ($adm) return in_array($perm, ['read', 'reply', 'send', 'admin'], true);
    $oku = can('mail.read');
    return match ($perm) {
        'read'  => $oku,
        'reply' => $oku && can('mail.reply'),
        'send'  => $oku && can('mail.send'),
        default => false,
    };
}

/**
 * Siparişler modülü (v371) yetki kapısı — TEK kaynak: sidebar, topnav, bottomnav,
 * first_allowed_page(), index kartı ve require_siparis() (config/siparis_core.php)
 * AYNI fonksiyonu çağırır. can() yoksa FAIL-CLOSED. is_admin() dört yetkiyi açar;
 * başka modülün yetkisinden (records.*, beyan.*) SESSİZ KÖPRÜ YOK. Eşleştirme
 * ('match') sayfada ayrıca can_beyan('read') ister.
 */
function can_siparis(string $perm): bool {
    if (!function_exists('can')) return false;                      // fail-closed
    if (function_exists('is_admin') && is_admin()) return in_array($perm, ['read', 'write', 'delete', 'match'], true);
    $oku = can('siparis.read');
    return match ($perm) {
        'read'   => $oku,
        'write'  => $oku && can('siparis.write'),
        'delete' => $oku && can('siparis.delete'),
        'match'  => $oku && can('siparis.match'),
        default  => false,
    };
}

/**
 * Hızlı Maliyet yetki kapısı — TEK kaynak: sayfalar (hizli_maliyet*.php), depo katmanı
 * (quick_cost_access), sidebar, topnav, bottomnav, index kartı AYNI fonksiyonu çağırır.
 * Yetkiler hizli_maliyet.read / .write / .delete AYRIDIR; eski maliyet.* izinleri Hızlı
 * Maliyet'i AÇMAZ (operator/muhasebe kendiliğinden görmez). is_admin() her zaman geçer
 * (canlı DB'de seed gerekmez). write ve delete okumayı da ister. can() yoksa FAIL-CLOSED.
 * Tablo kurulumu bu kapıdan bağımsızdır: yalnız is_admin() (config/quick_cost_schema.php).
 */
function can_hizli_maliyet(string $perm): bool {
    if (!function_exists('can')) return false;                      // fail-closed
    if (function_exists('is_admin') && is_admin()) return in_array($perm, ['read', 'write', 'delete'], true);
    $oku = can('hizli_maliyet.read');
    return match ($perm) {
        'read'   => $oku,
        'write'  => $oku && can('hizli_maliyet.write'),
        'delete' => $oku && can('hizli_maliyet.delete'),
        default  => false,
    };
}

/**
 * Personel Takibi girişi bu kullanıcıya gösterilsin mi?
 *
 * ⚠ TEK kaynak (sidebar + bottomnav). personel_takip.php'nin KENDİ kapı
 * mantığıyla aynı genişlikte: attendance.* alt-izinlerinden HERHANGİ
 * biri yeterlidir. can() DOĞRUDAN kullanılır (pdks_gunluk_can() DEĞİL) —
 * config/pdks_gunluk.php yalnız kendi sayfalarında yüklenir, sidebar ise
 * HER sayfada basılır.
 */
function nav_ptak_gorunur(): bool {
    if (!function_exists('can')) return true;
    return role_pdks_can('hub');
}

// v498 — Yükleme Bildir (beyansız yükleme) yetkisi. beyan.write bunu VERMEZ
// (beyan_expand_role_permissions listesinde yok); ayrı anahtardır ve TEK BAŞINA
// yeterlidir: Beyanlar sayfasına girer, yalnız Beyansız Yüklemeler sekmesini görür.
function can_yukleme_bildir(): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    return function_exists('can') && can('beyan.yukleme_bildir');
}

// v501 — beyansız yükleme kaydını SİLME (hatalı/fazla açılanlar). Admin her zaman;
// başka rol yalnız Roller ekranından 'beyan.yukleme_sil' verilirse. beyan.delete/write VERMEZ.
function can_yukleme_sil(): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    return function_exists('can') && can('beyan.yukleme_sil');
}

// Beyanlar sayfasına giriş kapısı (beyanlar.php, sidebar, topnav, bottomnav,
// first_allowed_page ve index.php AYNI fonksiyonu çağırır).
function beyan_sayfa_erisimi(): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    if (!function_exists('can')) return false;
    return can('beyan.read') || can('beyan.yukleme_bildir') || can('beyan.bsz.read');
}

// v504 — Beyan kart (bölüm) kapıları. Beyanlar sekmesi: İşlem Bekleyen (bek) / Kapanan (kap);
// Beyansız Yüklemeler sekmesi: Bildirim Bekleyenler (bsz_bek) / Yapılanlar (bsz_yap).
// Eski roller role_matrix_expand_permissions() ile kartlara genişler; kapı kayda bakar.
function beyan_kart_of(?string $status): string {
    return in_array((string)$status, beyan_kapali_durumlar(), true) ? 'kap' : 'bek';
}
/** Kayıt durumuna göre: sayfa Gör (beyan.read) + kartın eylemi (read|edit|delete). */
function can_beyan_kart(?string $status, string $action): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    if (!function_exists('can') || !can('beyan.read')) return false;
    return can('beyan.' . beyan_kart_of($status) . '.' . $action);
}
/** Beyansız Yüklemeler sekmesini görme kapısı (Yükleme Bildir tek başına da yeter — v498). */
function can_bsz_gor(): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    return function_exists('can') && (can('beyan.bsz.read') || can('beyan.yukleme_bildir'));
}
/** Beyansız kart eylemi: $kart 'bek'|'yap'; $action 'read'|'delete'. */
function can_bsz_kart(string $kart, string $action): bool {
    if (function_exists('is_admin') && is_admin()) return true;
    if (!function_exists('can')) return false;
    if ($action === 'read' && $kart === 'bek' && can('beyan.yukleme_bildir')) return true;   // kayıt açan, açtığı kartı görür
    return can('beyan.bsz_' . $kart . '.' . $action);
}

// Kullanıcının GERÇEKTEN açabildiği ilk sayfa (yoksa null).
//
// Neden var: giriş akışı login → depo_sec → index.php'dir ve index.php
// 'dashboard.read' ister. Bu yetkisi olmayan bir rol (ör. yalnız Personel
// Takibi) girişte 403'e düşüyordu; 403 sayfasının tek bağlantısı da yine
// index.php olduğu için kullanıcı sistemi HİÇ kullanamıyordu (mobilde
// bottomnav'daki tek düğme de oraya gider). index.php artık 403 yerine
// buradan dönen sayfaya yönlendirir.
//
// ⚠ Her satır, HEDEF SAYFANIN KENDİ kapısıyla birebir aynı koşulu taşır
// (sidebar'ınkiyle değil) — yoksa kullanıcıyı yeni bir 403'e yollarız.
// Sayfaların kapısını değiştirirken burayı da güncelle.
function first_allowed_page(): ?string {
    if (!function_exists('can')) return null;
    $adm = function_exists('is_admin') && is_admin();

    $adaylar = [
        'records.php'        => role_matrix_page_can('records','loading'),                    // records.php: records.loading.read || muhasebe_sayfa_can('arac_yukleme_fisleri')
        'beyanlar.php'       => beyan_sayfa_erisimi(),                  // beyanlar.php: beyan_sayfa_erisimi()
        'kantar.php'         => can('kantar.read'),                     // kantar.php: kantar.read || muhasebe_sayfa_can('mal_kabul_fisleri')
        'halkayit/index.php' => can('hks.access'),                      // halkayit/index.php: require_perm('hks.access')
        'reports.php'        => can('reports.read'),                    // reports.php: reports.read || muhasebe_sayfa_can('raporlar_listeler')
        'malzeme_stok.php'   => can('stok.read'),                       // require_perm('stok.read')
        'hesap.php'          => can('hesap.read') || $adm,              // hesap_can('read')
        'mail.php'           => can_mail('read'),                       // mail.php: can_mail('read')
        'cikmalar.php'       => role_matrix_page_can('records','pallet'),
        'urun_siparis.php'   => role_matrix_page_can('siparis','urun'),
        'siparisler.php'     => role_matrix_page_can('siparis','ogl'),                    // siparisler.php: require_siparis('read')
        'frugro_siparis.php' => role_matrix_page_can('siparis','frugro'),                 // frugro_siparis.php: require_siparis('read', 'frugro')
        'maliyet.php'        => can('maliyet.read') || $adm,            // can_maliyet('read')
        'hizli_maliyet.php'  => can_hizli_maliyet('read'),              // hizli_maliyet.php: can_hizli_maliyet('read')
        // ⚠ Sidebar/bottomnav ile AYNI kapı (nav_ptak_gorunur) — izin listesi
        // TEK yerde durur, üçüncü bir kopya ayrışma riski doğururdu.
        'personel_takip.php' => nav_ptak_gorunur(),
        'isci_takip.php'     => function_exists('can_isci_takip') && can_isci_takip('read'),
        'users.php'          => can('users.admin'),                     // require_perm('users.admin')
    ];
    foreach ($adaylar as $sayfa => $izinli) {
        if ($izinli) return $sayfa;
    }
    // v550: yalnız muhasebe menüsü yetkisi olan rol — sayfanın KENDİ kapısı (muhasebe_sayfa_can). Başka sayfaya
    // 302 veren sayfalar iniş sayfası olarak atlanır; doğrudan açıldığında hedef sayfa kapısı B-25 ile senkrondur.
    $yonlendiren = ['kantar_fisleri', 'mal_kabul_fisleri', 'arac_yukleme_fisleri', 'raporlar_listeler', 'ihracat_faturasi_maliyeti', 'beyanname_siparis_proforma'];
    foreach (muhasebe_rol_gruplari() as $__g) foreach ($__g['sayfalar'] as $__slug => $__b) {
        if (!in_array($__slug, $yonlendiren, true) && muhasebe_sayfa_can($__slug)) return $__slug . '.php';
    }
    return null;
}

/**
 * v558: eski Yükleme Planı / Paletleme / Mal Kabul girişleri TÜM menülerden kalktı (sidebar, mobil, tablet üst menü,
 * ana sayfa kartları; sahip kararı — eski sistem kaldırılıyor). Geçiş döneminde `arac_yukleme_fisleri.php` → `records.php`
 * ve `mal_kabul_fisleri.php` → `kantar.php` 302 yönlendirmesi yapar (okuma kapıları B-25 ile senkrondur). Eski sayfadayken
 * (nav_aktif_anahtar records/cikma/kantar) menüde SEÇİLİ görünen giriş yeni karşılığıdır: eski anahtar => yeni muhasebe fiş sayfası slug'ı.
 */
function nav_eski_esleri(): array {
    return ['records' => 'arac_yukleme_fisleri', 'cikma' => 'palet_fisleri', 'kantar' => 'mal_kabul_fisleri'];
}

/**
 * Cari İşlemler ve altındaki muhasebe grupları (v435, yer tutucu sayfalar) — TEK kaynak.
 * slug => [başlık, SVG yolu, [sayfa dosyası => [etiket, emoji]]]. Anahtar = dosya adı (.php'siz).
 */
function nav_muhasebe_gruplari(): array {
    return [
        'cari' => ['Cari İşlemler', '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6 16c.6-1.6 5.4-1.6 6 0M14 10h4M14 14h4"/>', [
            'cari_kartlari.php' => ['Cari Kayıt Kartları', '🪪'], 'cari_dekontlar.php' => ['Cari Dekontlar', '🧮'],
            'cari_fisler.php' => ['Cari Fişler', '🧾'], 'cari_tanimlari.php' => ['Cari Tanımları', '🗂️'],
            // v626: Logo Go Wings aktarımı (yönetici açık; Roller'de varsayılan kapalı; yazma ayrıca muhasebe.cari_logo_aktarim.create)
            'cari_logo_aktarim.php' => ['Logo Aktarım', '🔄']]],
        'kasa' => ['Kasa', '<rect x="3" y="7" width="18" height="12" rx="2"/><circle cx="12" cy="13" r="2.5"/><path d="M7 7V5h10v2"/>', [
            'kasa_fisleri.php' => ['Kasa Fişleri', '💵'], 'gunluk_kurlar.php' => ['Günlük Kurlar', '💹'],
            'doviz_tanimlari.php' => ['Döviz Tanımları', '💱'], 'kasa_tanimlari.php' => ['Kasa Tanımları', '🗂️']]],
        'cek_senet' => ['Çek-Senet', '<path d="M4 20l4-1 11-11-3-3L5 16l-1 4z"/><path d="M14 6l3 3"/>', [
            'cek_dekontu.php' => ['Çek Dekontu', '✒️'], 'senet_dekontu.php' => ['Senet Dekontu', '📝'],
            'cek_tanimlari.php' => ['Çek Tanımları', '🗂️']]],
        'stok' => ['Stok', '<path d="M3 8l9-5 9 5v8l-9 5-9-5V8z"/><path d="M3 8l9 5 9-5M12 13v8"/>', [
            'stok_kartlari.php' => ['Stok Kartları', '🟨'], 'stok_giris_fisleri.php' => ['Stok Giriş Fişleri', '📥'],
            'stok_cikis_fisleri.php' => ['Stok Çıkış Fişleri', '📤'], 'transfer_fisleri.php' => ['Transfer Fişleri', '🔁'],
            // v555: Stok Dönüşüm Fişleri kaldırıldı (kullanılmayacak; sayfa 410 tombstone); Kantar Fişleri menüden kalktı.
            'stok_tanimlari.php' => ['Stok Tanımları', '🗂️']]],
        'fatura' => ['Fatura', '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3z"/><path d="M9 8h6M9 12h6"/>', [
            'alis_faturalari.php' => ['Alış Faturaları', '📑'], 'satis_faturalari.php' => ['Satış Faturaları', '🧾'],
            'sevk_irsaliyeleri.php' => ['Sevk İrsaliyeleri', '🚚'], 'alinan_siparis_fisleri.php' => ['Alınan Sipariş Fişleri', '📦'],
            // v647: Invoice Hazırla (İngilizce ihracat invoice'u: A4 editör + arşiv + e-faturadan doldur; config/invoice_core.php)
            'invoice_hazirla.php' => ['Invoice Hazırla', '🌐'],
            'fatura_tanimlari.php' => ['Fatura Tanımları', '🗂️']]],
        // v587 (ERP Faz 1): Genel Muhasebe (TDHP), Yevmiye, Mizan/Mali Tablolar, e-Dönüşüm, Risk/BA-BS/Kur Farkı
        'genel_muhasebe' => ['Genel Muhasebe', '<path d="M4 5h16v14H4z"/><path d="M8 9h8M8 13h5M8 17h8"/>', [
            'muh_hesap_plani.php' => ['TDHP Hesap Planı', '📘'], 'muh_yevmiye.php' => ['Yevmiye Fişleri', '📒'],
            'muh_mali_tablolar.php' => ['Mizan & Mali Tablolar', '📈'], 'edonusum_belgeler.php' => ['e-Dönüşüm Belgeleri', '📨'],
            'muh_mutabakat.php' => ['Risk, BA/BS & Kur Farkı', '⚖️']]],
        // v609 (sahip kararı): ERP Faz 2 (erp_operasyon), Faz 3 (erp_yonetim) ve Faz 4 (erp_planlama) tamamen kaldırıldı (13 sayfa 410 tombstone).
        // v548: Araç Yükleme / Palet / Mal Kabul fişleri "Operasyon_fis" grubuna taşındı (sidebar'da Operasyon'un İÇİNDE çizilir).
        'operasyon_fis' => ['Operasyon Fişleri', '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>', [
            'arac_yukleme_fisleri.php' => ['Yükleme Planları', '🚛'], 'palet_fisleri.php' => ['Palet Fişleri', '🧱'],
            'mal_kabul_fisleri.php' => ['Mal Kabul Fişleri', '📋'],
            // v612: Operasyon Tanımları (dosya/slug `ihracat_tanimlari` SABİT; config/operasyon_tanim.php)
            'ihracat_tanimlari.php' => ['Operasyon Tanımları', '🗂️']]],
        // v654 (sahip kararı): SEBO köprüsü sayfaları Operasyon'dan çıktı, KENDİ "SEBO" grubunda (sidebar'da Operasyon'un hemen ALTINDA çizilir).
        // Yetki anahtarları aynı (muhasebe.<slug>.*); yalnız menü/Roller grubu değişti. Sıra = günlük iş akışı: izle → gönder → aynalar → kurulum.
        'sebo' => ['SEBO', '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>', [
            // Faz 4: kabul testi ve izleme — göstergeler + fark raporu (config/sebo_izleme_core.php)
            'sebo_izleme.php' => ['SEBO İzleme', '📊'],
            // Faz 3: SEBO'ya gidecek yerel palet fişi / araç yükleme taslakları + kontrollü gönderim (config/sebo_gonderim_core.php)
            'sebo_gonderim.php' => ['SEBO Gönderim', '📤'],
            // Faz 2: SEBO palet fişlerinin salt okunur ikizi (config/sebo_palet_core.php)
            'sebo_palet_fisleri.php' => ['SEBO Palet Fişleri', '📦'],
            // SEBO araç yüklemelerinin salt okunur ikizi (config/sebo_yukleme_core.php)
            'sebo_yukleme_fisleri.php' => ['SEBO Araç Yüklemeleri', '🚚'],
            // SEBO ihracat faturaları + maliyetlerinin salt okunur ikizi (config/sebo_fatura_core.php)
            // v711: bu iki giriş menüde ÇİZİLMEZ — ikisi Operasyon › İhracat ve Maliyet'te (ihracat_maliyet.php) birleşti; burada yalnız Roller yetkisi için durur.
            'sebo_ihracat_faturalari.php' => ['SEBO İhracat Faturaları', '🧾'],
            // Adım 3: SEBO araç yüklemesinden YEREL ihracat faturası + maliyet taslağı (SEBO'ya yazmaz; config/sebo_fatura_hazirla_core.php)
            'sebo_fatura_hazirla.php' => ['SEBO Fatura Hazırlama', '🧮'],
            // SEBO alış faturalarının salt okunur ikizi (config/sebo_alis_core.php)
            'sebo_alis_faturalari.php' => ['SEBO Alış Faturaları', '📥'],
            // v658: SEBO satış faturalarının salt okunur ikizi (config/sebo_alis_core.php, tur satis)
            'sebo_satis_faturalari.php' => ['SEBO Satış Faturaları', '📤'],
            // Muhasebe aynaları (v657, salt okunur): stok giriş fişleri (config/sebo_alis_core.php, tur stok_giris), kasa fişleri, cari hareketleri/ekstre
            'sebo_stok_giris_fisleri.php' => ['SEBO Stok Giriş Fişleri', '📦'],
            // v658 ek aynalar (salt okunur; config/sebo_ek_ayna_core.php): stok dönüşüm, transfer, çek dekontu, dövizli cari fiş
            'sebo_stok_donusum_fisleri.php' => ['SEBO Stok Dönüşüm Fişleri', '🔄'],
            'sebo_transfer_fisleri.php' => ['SEBO Transfer Fişleri', '🔀'],
            'sebo_kasa_fisleri.php' => ['SEBO Kasa Fişleri', '💰'],
            'sebo_cek_dekontu.php' => ['SEBO Çek Dekontu', '🏦'],
            'sebo_dovizli_cari_fisleri.php' => ['SEBO Dövizli Cari Fişleri', '💱'],
            'sebo_cari_hareketler.php' => ['SEBO Cari Hareketleri', '📒'],
            // Faz 1: SEBO kartı ↔ bizim kart eşlemesi + köprü ajanı yönetimi (config/sebo_kopru_core.php)
            'sebo_esleme.php' => ['SEBO Eşleme', '🔗']]],
        // v555: "İhracat Programı" grubu menüden kaldırıldı (sayfalar başka adlarla kullanılıyor).
        // v593 (ERP Faz 5): Yeni Raporlama & BI Merkezi + Dinamik BI Rapor Tasarımcısı (rapor_tanimlari.php)
        'raporlar_grup' => ['Raporlar', '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>', [
            'rapor_merkezi.php' => ['Raporlama & BI Merkezi', '📈'], 'rapor_tanimlari.php' => ['Dinamik BI Tasarımcısı', '🗂️'],
            'raporlar_listeler.php' => ['Raporlar-Listeler', '📊']]],
        // v548: "Kullanıcı Konsolu" → "Kullanıcı Ayarları"; Şube/Şirket Değiştirme + Mesajlar kalktı. Hesap sayfası sidebar'da bu gruba eklenir (render_desktop_sidebar).
        'kullanici_konsolu' => ['Kullanıcı Ayarları', '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-5 15-5 16 0"/>', [
            'sifre_degistirme.php' => ['Şifre Değiştirme', '🔒'], 'ajanda.php' => ['Ajanda', '📅'],
            'kullanici_tercihleri.php' => ['Kullanıcı Tercihleri', '🎛️']]],
        // v548: "Genel Uygulamalar" grubu komple kaldırıldı (Günlük Kurlar + Döviz Tanımları → Kasa).
        // v566 (sahip kararı): "Admin Konsolu" grubu kalktı; Şube/Depo Tanımları Yönetim grubuna taşındı (bkz. nav_yonetim_sayfalari()).
    ];
}

/**
 * v566: eski "Admin Konsolu" grubundan Yönetim grubuna taşınan, YALNIZ yönetici sayfaları (dosya => [etiket, emoji]).
 * Kullanıcı Tanımları / Veritabanı İşlemleri girişleri kalktı (Yönetim'de zaten Kullanıcılar / Veritabanı Yedekleri var;
 * kullanici_tanimlari.php / veritabani_islemleri.php dosyaları yerinde, yalnız 302 yönlendirmesi). Sayfa kapısı is_admin().
 */
function nav_yonetim_sayfalari(): array {
    // v574 (sahip kararı): Şube kavramı yok (sube_tanimlari.php = 410 tombstone); Tanımlar menüsü kalktı (definitions.php = 410).
    // v683 (sahip kararı): eski WhatsApp Senkron sayfası kaldırıldı (410); WhatsApp işleri WhatsApp Beyan sayfasında.
    // v689 (sahip isteği): Şema Migrasyon Paneli Yönetim grubunda (yalnız yönetici; sayfa kapısı is_admin()).
    return ['depo_tanimlari.php' => ['Depo Tanımları', '🏭'], 'migrate.php' => ['Şema Migrasyon', '🧩']];
}

/**
 * Şu anki sayfanın gezinme BÖLÜMÜ (anahtar) — masaüstü sidebar'ı ve mobil alt
 * çubuk (render_footer) AYNI fonksiyonu okur; iki ayrı kopya ayrışıyordu.
 * Dönen anahtar nav_alt_sayfalar() kaydındaki anahtarlardan biridir ('home'
 * dahil) ya da null (bölümü olmayan sayfa: stok.php, kantar_raporu.php …).
 * İSTİSNA: nav_muhasebe_gruplari() sayfalarında dönen değer dosya slug'ıdır
 * (ör. 'cari_kartlari'; .php'siz) — nav_alt_sayfalar() anahtarı DEĞİL.
 *
 * ⚠ Hal Kayıt klasöründeki index.php'nin basename'i de 'index.php'dir —
 * $a_home'daki '&& !$in_hks' bu yüzden ŞART (yoksa Ana Sayfa + Bildirim
 * birlikte aktif olur; eski alt çubuğun hatasıydı).
 */
function nav_aktif_anahtar(): ?string {
    $self   = $_SERVER['PHP_SELF'] ?? '';
    $cur    = basename($self);
    $in_hks = strpos($self, '/halkayit/') !== false;
    $cikma  = ($GLOBALS['_nav_cikma_hint'] ?? false) === true;

    // Aktif sayfa tespiti
    $a_home  = ($cur === 'index.php' || $cur === '') && !$in_hks;
    $a_yuk   = !$cikma && !$in_hks && in_array($cur, ['records.php','record_view.php','record_edit.php','record_create.php'], true);
    $a_cik   = $cikma || in_array($cur, ['cikmalar.php','cikma_create.php'], true);
    $a_kant  = in_array($cur, ['kantar.php','kantar_view.php'], true);
    $a_hks   = $in_hks;
    $a_beyan = in_array($cur, ['beyanlar.php','beyan_create.php','beyan_edit.php','beyan_view.php','beyan_delete.php'], true);
    $a_mstok = in_array($cur, ['malzeme_stok.php', 'malzeme_stok_islem.php', 'malzeme_hareketleri.php',
                               'malzeme_stok_rapor.php', 'malzeme_stok_tehis.php', 'malzeme_stok_import.php'], true);
    $a_hes   = in_array($cur, ['hesap.php','hesap_liste.php','hesap_kayit.php','hesap_muhasebe.php',
                               'hesap_sil.php','hesap_muhasebe_fis_pdf.php',
                               'hesap_personel.php'], true);
    $a_mail  = in_array($cur, ['mail.php', 'mail_hesaplar.php', 'mail_ek.php'], true);
    $a_sip   = in_array($cur, ['siparisler.php', 'siparis_view.php', 'siparis_pkl.php', 'siparis_belge.php', 'siparis_ayarlar.php', 'siparis_cari.php', 'siparis_odemeler.php', 'siparis_invoice.php', 'siparis_denge.php', 'siparis_kesinti.php'], true);
    $a_usip  = $cur === 'urun_siparis.php';   // v411: Ürün Siparişleri kendi bölümü ("Siparişler")
    $a_frg   = in_array($cur, ['frugro_siparis.php', 'frugro_view.php', 'frugro_pkl.php', 'frugro_invoice.php', 'frugro_ayarlar.php', 'frugro_mail.php'], true);   // v512: Frugro Siparişler
    $a_quick = in_array($cur, ['hizli_maliyet.php', 'hizli_maliyet_form.php'], true);
    if ($cur === 'hizli_hesapla.php') $a_quick = true;   // v478: Hızlı Hesapla da Hızlı Maliyet bölümündedir
    $a_mal   = in_array($cur, ['maliyet.php','maliyet_form.php','maliyet_view.php',
                               'maliyet_sablon.php','maliyet_alanlar.php','maliyet_ambalaj.php'], true);
    // Maliyet'in KENDİ sidebar girişi yok (Sprint Navigasyon-03) — modüle
    // Raporlar sayfasındaki karttan girilir. Bu yüzden maliyet_* sayfalarında
    // "Raporlar" vurgulu kalır; aksi hâlde sidebar'da HİÇBİR öğe aktif
    // görünmez ve kullanıcı nerede olduğunu kaybeder (Faz 9E'nin aynı derdi).
    $a_rep   = $cur === 'reports.php' || $a_mal;
    // Faz 7 (Sprint Navigasyon-01, kullanıcının açık talimatı: "Replace
    // these scattered sidebar entries with ONE primary entry"): Personel +
    // Günlük İşçi + Hakediş/Cari + Raporlama'nın TÜM alt sayfaları artık
    // TEK bir "Personel Takibi" linkine (personel_takip.php) toplanıyor —
    // aktif-sayfa vurgusu bu yüzden TEK bir $a_ptak değişkeniyle, o alt
    // sayfa kümesinin TAMAMINA karşı kontrol edilir (kullanıcı hangi alt
    // sayfada olursa olsun sidebar'da "Personel Takibi" vurgulu kalır).
    // ⚠ Faz 9E / UX kapanışı: mesai_degerlendirme.php (Faz 8B mesai
    // değerlendirme, cavus_hakedis_detay.php'nin "Mesai Değerlendir"
    // düğmesinden açılır) ve manuel_cikis.php (Faz 8E manuel çıkış formu,
    // puantaj detayından açılır) render_header()/render_footer() ÇAĞIRIR
    // (chrome'suz bir yazdırma sayfası DEĞİLDİR) ama bu listede EKSİKTİ —
    // ziyaret edildiğinde sidebar'da HİÇBİR öğe vurgulanmıyordu (yönelim
    // kaybı). Bu iki sayfa AYNI Personel Takibi ailesinin parçasıdır,
    // EKLENDİ. Yazdırma sayfaları (*_yazdir.php) BİLEREK bu listede YOK —
    // onlar render_header()'ı hiç çağırmaz, kendi minimal HTML iskeletini
    // kullanır (sidebar zaten hiç basılmaz, "aktif" kavramı geçersizdir).
    $a_ptak = in_array($cur, nav_ptak_sayfalari(), true);
    $a_itak = in_array($cur, ['isci_takip.php', 'isci_takip_mesai.php', 'isci_takip_ekle.php', 'isci_takip_liste.php', 'isci_takip_ucret.php', 'isci_takip_hakedis.php', 'isci_takip_odeme.php', 'isci_takip_cari.php', 'isci_takip_puantaj.php', 'isci_takip_rapor.php', 'isci_takip_yazdir.php'], true);
    $a_usr   = $cur === 'users.php';
    $a_rol   = $cur === 'roles.php';
    $a_aud   = $cur === 'audit.php';
    $a_bkp   = $cur === 'admin_db_backups.php';
    // Cari İşlemler (v434, yer tutucu sayfalar — kendi sidebar grubu)
    $a_cari  = null;
    foreach (nav_muhasebe_gruplari() as $__g) {
        if (isset($__g[2][$cur])) { $a_cari = substr($cur, 0, -4); break; }
    }
    if ($cur === 'sebo_yukleme_bag.php' || $cur === 'sebo_yukleme_palet.php') $a_cari = 'sebo_yukleme_fisleri';   // v676: Araç Yükleme Bağları, SEBO Araç Yüklemeleri girişinin alt sayfası
    if ($cur === 'ihracat_maliyet.php') $a_cari = 'ihracat_maliyet';           // v711: Operasyon › İhracat ve Maliyet

    // Sıra önemli değil: bayraklar birbirini dışlar ($a_yuk '!$cikma' taşır,
    // $a_home '!$in_hks' taşır).
    foreach ([
        'home' => $a_home, 'records' => $a_yuk, 'cikma' => $a_cik, 'beyan' => $a_beyan,
        'kantar' => $a_kant, 'hks' => $a_hks, 'qcost' => $a_quick, 'rapor' => $a_rep, 'mstok' => $a_mstok,
        'hesap' => $a_hes, 'mail' => $a_mail, 'siparis' => $a_sip, 'frugro' => $a_frg, 'usip' => $a_usip, 'ptak' => $a_ptak, 'users' => $a_usr,
        'roles' => $a_rol, 'audit' => $a_aud, 'backup' => $a_bkp,
        'itak' => $a_itak,
    ] as $anahtar => $aktif) {
        if ($aktif) return $anahtar;
    }
    // v566: Yönetim'e taşınan yönetici sayfaları — dosya slug'ı (muhasebe sayfalarıyla aynı sözleşme).
    if ($a_cari === null && isset(nav_yonetim_sayfalari()[$cur])) $a_cari = substr($cur, 0, -4);
    return $a_cari;
}

/**
 * Gezinme MENÜ MODELİ (v551) — masaüstü sidebar VE mobil "Diğer" sayfası AYNI kaynaktan çizer (TEK kaynak).
 * Dönen: ['home' => ?öğe, 'gruplar' => [['slug','ad','svg','aktif','ogeler'=>[öğe…]], …]]
 * öğe = ['href','ikon' (güvenilir HTML),'etiket','aktif','rozet','nav' (nav_alt_sayfalar anahtarı ya da null)].
 * KURAL: grubun 'aktif' bayrağı = içinde aktif öğe var. Çizen taraf YALNIZ aktif grubu açık basar,
 * diğerleri kapalı kalır (akordiyon) — yeni grup eklemek bu kuralı otomatik alır; ayrıca iş yapma.
 * Yeni sayfa/grup eklerken BURAYA (ya da nav_muhasebe_gruplari()'na) ekle; sidebar + mobil birlikte güncellenir.
 */
function nav_menu_modeli(string $base): array {
    $_fn   = function_exists('can');
    $p_dash  = !$_fn || can('dashboard.read');
    $p_rec   = !$_fn || role_matrix_page_can('records','loading');
    $p_cik = !$_fn || role_matrix_page_can('records','pallet');
    $p_recw  = !$_fn || can('hks.access');
    $p_kant  = !$_fn || can('kantar.read');
    $p_stok  = !$_fn || can('stok.read');
    $p_rep   = !$_fn || can('reports.read');
    $p_usr   = $_fn && can('users.admin');
    $p_adm   = function_exists('is_admin') && is_admin();
    $p_beyan = !$_fn || beyan_sayfa_erisimi() || $p_adm;
    // Hesap: yalnız kendi yetkisi. Eski "reports.read'e düş" köprüsü kaldırıldı
    // (hesap_can() ile birlikte, Sprint Rol-02) — yoksa yalnız rapor yetkisi olan
    // rol menüde Hesap'ı görüp tıklayınca 403 yiyordu.
    $p_hes   = !$_fn || can('hesap.read') || $p_adm;
    $p_mail  = can_mail('read');   // TEK kaynak — mail.php'nin kapısıyla birebir
    $p_sip   = role_matrix_page_can('siparis','ogl');
    $p_frg   = role_matrix_page_can('siparis','frugro');   // Frugro Siparişler — KENDİ sayfa izni (frugro_siparis.php: require_siparis('read', 'frugro'))
    $p_usip = role_matrix_page_can('siparis','urun'); // TEK kaynak — siparisler.php'nin kapısıyla birebir
    // PDKS (Personel/Kart) — Sprint PDKS-01 Faz 1B. can() üzerinden DOĞRUDAN
    // kontrol edilir (pdks_can() DEĞİL): config/pdks.php yalnız kendi
    // sayfalarında yüklenir, ama sidebar HER sayfada render_header() ile
    // basılır — pdks_can() burada tanımsız olurdu.
    $p_pdks  = ($_fn && (can('attendance.employees') || can('attendance.cards') || can('attendance.scan'))) || $p_adm;
    // Günlük İşçi (Sprint Günlük-İşçi-01, Faz 1) — kalıcı personel PDKS'inden
    // AYRI bir bölüm: çavuş + işçi kart havuzu. Aynı desen: can() üzerinden
    // DOĞRUDAN kontrol (pdks_gunluk_can() DEĞİL — config/pdks_gunluk.php de
    // yalnız kendi sayfalarında yüklenir).
    $p_gunluk = nav_ptak_gorunur();
    $p_itak   = function_exists('can_isci_takip') && can_isci_takip('read');

    // Aktif bölüm TEK kaynaktan: nav_aktif_anahtar() — mobil alt çubuk da aynı
    // fonksiyonu okur (eskiden iki ayrı kopya vardı ve ayrışmıştı: Hal Kayıt'ta
    // alt çubukta Ana Sayfa + Bildirim birlikte aktifti, maliyet_*'te hiçbiri).
    $ak      = nav_aktif_anahtar();
    $a_home  = $ak === 'home';
    $a_yuk   = $ak === 'records';
    $a_cik   = $ak === 'cikma';
    $a_kant  = $ak === 'kantar';
    $a_hks   = $ak === 'hks';
    $a_beyan = $ak === 'beyan';
    $a_mstok = $ak === 'mstok';
    $a_hes   = $ak === 'hesap';
    $a_mail  = $ak === 'mail';
    $a_sip   = $ak === 'siparis';
    $a_usip  = $ak === 'usip';
    $a_frg   = $ak === 'frugro';
    // Liste ve form masaüstünde aynı Hızlı Maliyet bağlantısını etkinleştirir.
    $p_quick = can_hizli_maliyet('read'); // TEK kaynak — hizli_maliyet.php'nin kapısıyla birebir
    $a_quick = $p_quick && in_array(basename($_SERVER['PHP_SELF'] ?? ''), ['hizli_maliyet.php', 'hizli_maliyet_form.php'], true);
    if ($p_quick && basename($_SERVER['PHP_SELF'] ?? '') === 'hizli_hesapla.php') $a_quick = true;   // v478
    $a_rep   = $ak === 'rapor' && !$a_quick;
    $a_ptak  = $ak === 'ptak';
    $a_itak  = $ak === 'itak';
    $a_usr   = $ak === 'users';
    $a_rol   = $ak === 'roles';
    $a_aud   = $ak === 'audit';
    $a_bkp   = $ak === 'backup';
    // Etkin sayfanın grubu (Yönetim ya da Operasyon) sunucuda AÇIK basılır.
    $a_ynt   = $a_usr || $a_rol || $a_aud || $a_bkp;


    $ge = function (string $href, string $ikon, string $etiket, bool $aktif, ?string $nav = null, int $rozet = 0) use ($base): array {
        // v581: Personel Takibi sidebar'da .sbi-personel 3B ok ikonunu korur; diğer tüm öğeler 3B PNG setini kullanır.
        if ($href !== 'personel_takip.php' && ($u3d = nav_3d_ikon_url($href, $base)) !== null) {
            $ikon = '<img src="' . h($u3d) . '" width="20" height="20" alt="" decoding="async">';
        }
        return ['href' => $href, 'ikon' => $ikon, 'etiket' => $etiket, 'aktif' => $aktif, 'rozet' => $rozet, 'nav' => $nav];
    };
    $muh = nav_muhasebe_gruplari();
    $gruplar = [];
    $ekle = function (string $slug, string $ad, string $svg, array $ogeler) use (&$gruplar): void {
        $aktif = false;
        foreach ($ogeler as $o) if ($o['aktif']) { $aktif = true; break; }
        $gruplar[] = ['slug' => $slug, 'ad' => $ad, 'svg' => $svg, 'aktif' => $aktif, 'ogeler' => $ogeler];
    };

    if ($p_beyan || $p_sip || $p_frg || $p_usip) {
        $o = [];
        // v555: Beyanlar Operasyon'dan Sipariş grubunun EN ÜSTÜNE taşındı.
        if ($p_beyan) $o[] = $ge('beyanlar.php', '🧾', 'Beyanlar', $a_beyan, 'beyan');
        if ($p_sip)  $o[] = $ge('siparisler.php', '📦', 'OGL Siparişler', $a_sip, 'siparis');
        if ($p_frg)  $o[] = $ge('frugro_siparis.php', '📦', 'Frugro Siparişler', $a_frg, 'frugro');
        if ($p_usip) $o[] = $ge('urun_siparis.php', '🛒', 'Siparişler', $a_usip, 'usip');
        $ekle('siparis', 'Sipariş', '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/>', $o);
    }

    $o = [];
    if ($p_recw)  $o[] = $ge('halkayit/index.php', '🏛', 'Hal Bildirimi', $a_hks, 'hks');
    if ($p_mail)  $o[] = $ge('mail.php', '📧', 'Mail Merkezi', $a_mail, 'mail', nav_mail_okunmamis());
    // v683: WhatsApp Veri Çek + WhatsApp Dinleyici TEK sayfa "WhatsApp Beyan" — kapı whatsapp_sayfa_can() (sayfa ile AYNI).
    if (!$_fn || whatsapp_sayfa_can()) $o[] = $ge('whatsapp_beyan_aktar.php', '💬', 'WhatsApp Beyan', in_array(basename($_SERVER['PHP_SELF'] ?? ''), ['whatsapp_beyan_aktar.php', 'whatsapp_dinleyici.php'], true));
    // v558: eski Yükleme Planı / Paletleme / Mal Kabul girişleri menüde YOK; eski sayfalarda seçili görünen giriş yeni karşılığıdır.
    $eskiAktif = isset(nav_eski_esleri()[(string)$ak]) ? [nav_eski_esleri()[(string)$ak] => true] : [];
    if (isset($muh['operasyon_fis'])) foreach ($muh['operasyon_fis'][2] as $d => [$et, $em]) {
        $slug = substr($d, 0, -4);
        if (muhasebe_sayfa_can($slug)) $o[] = $ge($d, $em, $et, $ak === $slug || isset($eskiAktif[$slug]));
        // v711: İhracat ve Maliyet, Yükleme Planları'nın hemen altında. Kapı = eski iki SEBO girişinden biri (ikisi de VARSAYILAN KAPALI).
        if ($slug === 'arac_yukleme_fisleri' && (muhasebe_sayfa_can('sebo_ihracat_faturalari') || muhasebe_sayfa_can('sebo_fatura_hazirla'))) {
            $o[] = $ge('ihracat_maliyet.php', '🧾', 'İhracat ve Maliyet', $ak === 'ihracat_maliyet');
        }
    }
    if ($p_quick) $o[] = $ge('hizli_maliyet.php', '<img src="' . h(nav_alt_ikon_url(nav_alt_sayfalar()['qcost'], $base)) . '" width="20" height="20" alt="">', 'Hızlı Maliyet', $a_quick, 'qcost');
    // ⚠ Eski detaylı Maliyet girişi burada YOK (Sprint Navigasyon-03): modüle tek giriş Raporlar sayfasındaki karttır;
    // maliyet_* sayfalarında "Raporlar" vurgulu kalır ($a_rep, nav_aktif_anahtar).
    // Personel Takibi: ikon emoji değil, dashboard kartının küçültülmüş 3B giriş/çıkış ikonu (.sbi-personel).
    if ($p_gunluk) $o[] = $ge('personel_takip.php',
        '<span class="sbi-personel" aria-hidden="true"><span class="sbi-personel-arrow sbi-personel-arrow-in"></span><span class="sbi-personel-arrow sbi-personel-arrow-out"></span></span>',
        'Personel Takibi', $a_ptak, 'ptak');
    if ($p_itak) $o[] = $ge('isci_takip.php', '👷', 'İşçi Takip', $a_itak, 'itak');
    $ekle('operasyon', 'Operasyon', '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>', $o);

    // v548: Malzeme Stok → Stok, Raporlar ("Eski Raporlar") → Raporlar, Hesap → Kullanıcı Ayarları grubuna taşındı.
    // Bu sayfalar admin olmayan rollere de açıktır → grup, yetkili bağlantısı varsa çizilir. [href, emoji, etiket, aktif, izin, nav]
    $ek = [
        'stok'              => [['malzeme_stok.php', '📦', 'Malzeme Stok', $a_mstok, $p_stok, 'mstok']],
        'raporlar_grup'     => [['reports.php', '📊', 'Eski Raporlar', $a_rep, $p_rep, 'rapor']],
        'kullanici_konsolu' => [['hesap.php', '🏦', 'Hesap', $a_hes, $p_hes, 'hesap']],
    ];
    $muhGrup = function (string $slug, string $bas, string $svgYol, array $sayfalar) use ($ge, $ek, $ak, $ekle): void {
        $o = [];
        // v550: sayfa, kendi kapısıyla (muhasebe_sayfa_can) geçiyorsa çizilir.
        foreach ($sayfalar as $d => [$et, $em]) {
            if (muhasebe_sayfa_can(substr((string)$d, 0, -4))) $o[] = $ge($d, $em, $et, $ak === substr((string)$d, 0, -4));
        }
        foreach ($ek[$slug] ?? [] as [$eh, $ei, $el, $ea, $ep, $en]) if ($ep) $o[] = $ge($eh, $ei, $el, (bool)$ea, $en);
        if ($o) $ekle($slug, $bas, $svgYol, $o);
    };
    // v654: SEBO grubu Operasyon'un HEMEN ALTINDA (izinli sayfası yoksa hiç çizilmez).
    if (isset($muh['sebo'])) {
        $sebo = $muh['sebo'];
        unset($sebo[2]['sebo_ihracat_faturalari.php'], $sebo[2]['sebo_fatura_hazirla.php']);   // v711: Operasyon › İhracat ve Maliyet'te
        $muhGrup('sebo', ...$sebo);
    }
    foreach ($muh as $slug => [$bas, $svgYol, $sayfalar]) {
        if ($slug === 'operasyon_fis' || $slug === 'sebo') continue;   // operasyon_fis: Operasyon'un İÇİNDE; sebo: yukarıda, Operasyon'un altında
        $muhGrup((string)$slug, $bas, $svgYol, $sayfalar);
    }

    // v580 (sahip kararı): Yönetim grubu EN SONDA (Kullanıcı Ayarları'ndan sonra) — sidebar, mobil "Diğer" ve ana sayfa birlikte.
    if ($p_adm || $p_usr) {
        $o = [];
        // v566: Şube / Depo Tanımları (eski Admin Konsolu) — yalnız yönetici; anahtarsız öğe (alt çubuk adayı değil).
        if ($p_adm) foreach (nav_yonetim_sayfalari() as $d => [$et, $em]) $o[] = $ge($d, $em, $et, $ak === substr($d, 0, -4));
        if ($p_usr) $o[] = $ge('users.php', '👥', 'Kullanıcılar', $a_usr, 'users');
        if ($p_usr) $o[] = $ge('roles.php', '🛡️', 'Roller', $a_rol, 'roles');
        if ($p_adm) $o[] = $ge('audit.php', '🧾', 'İşlem Geçmişi', $a_aud, 'audit');
        if ($p_adm) $o[] = $ge('admin_db_backups.php', '🗄', 'Veritabanı Yedekleri', $a_bkp, 'backup');
        $ekle('yonetim', 'Yönetim', '<path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6l8-3z"/><path d="M9 12l2 2 4-4"/>', $o);
    }

    return [
        'home'    => $p_dash ? $ge('index.php', '🏠', 'Ana Sayfa', $a_home, 'home') : null,
        'gruplar' => $gruplar,
    ];
}

/** Grup başlığı (sidebar + mobil aynı işaretleme): ikon + ad + ok. */
function nav_grup_ikon_svg(string $yol): string {
    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' . $yol . '</svg>';
}

function render_desktop_sidebar(string $base, ?array $menu = null): void {
    $m = $menu ?? nav_menu_modeli($base);
    $lnk = function (array $o) use ($base) {
        echo '<a href="' . $base . h($o['href']) . '" class="sidebar-link' . ($o['aktif'] ? ' active' : '') . '"'
           . ($o['aktif'] ? ' aria-current="page"' : '')
           . ($o['rozet'] > 0 ? ' aria-label="' . h($o['etiket']) . ', ' . $o['rozet'] . ' okunmamış"' : '') . '>'
           . '<span class="sidebar-link-icon" aria-hidden="true">' . $o['ikon'] . '</span>'
           . '<span class="sidebar-link-label">' . h($o['etiket']) . '</span>'
           . nav_rozet_html($o['rozet'], false) . '</a>';
    };
    ?>
<aside class="desktop-sidebar" aria-label="Masaüstü gezinme">
    <a href="<?= $base ?>index.php" class="sidebar-brand">
        <img src="<?= $base ?>assets/logo.jpg" class="sidebar-brand-logo" alt="">
        <span class="sidebar-brand-txt">
            <span class="sidebar-brand-name">Asya Fresh</span>
            <span class="sidebar-brand-sub">Operasyon Paneli</span>
        </span>
    </a>
    <button type="button" class="tema-dongu sidebar-tema" onclick="asyaTemaDondur()"
            title="Tema değiştir (Açık / Koyu / Sistem)" aria-label="Tema değiştir">🖥️</button>

    <?php if (function_exists('active_depot') && ($__sdp = active_depot()) !== null): ?>
    <a href="<?= $base ?>depo_sec.php?next=<?= urlencode($_SERVER['REQUEST_URI'] ?? '/') ?>"
       class="sidebar-depo" title="Depo değiştir">
        <span class="sidebar-depo-icon" aria-hidden="true">🏭</span>
        <span class="sidebar-depo-txt">
            <span class="sidebar-depo-label">Aktif Depo</span>
            <span class="sidebar-depo-name"><?= h($__sdp) ?></span>
        </span>
        <span class="sidebar-depo-caret" aria-hidden="true">▾</span>
    </a>
    <?php unset($__sdp); endif; ?>

    <nav class="sidebar-nav" data-akordiyon>
        <?php if ($m['home'] !== null) $lnk($m['home']); ?>
        <?php /* KURAL (v551): yalnız AKTİF sayfanın grubu açık basılır, diğerleri kapalı (akordiyon) — grup başına ayrı mantık YOK. */ ?>
        <?php foreach ($m['gruplar'] as $g): ?>
        <details class="sidebar-grup" data-sb-grup="<?= h($g['slug']) ?>"<?= $g['aktif'] ? ' open' : '' ?>>
        <summary class="sidebar-section"><span class="sidebar-section-ikon" aria-hidden="true"><?= nav_grup_ikon_svg($g['svg']) ?></span><span class="sidebar-section-ad"><?= h($g['ad']) ?></span><span class="sidebar-section-ok" aria-hidden="true"></span></summary>
        <?php foreach ($g['ogeler'] as $o) $lnk($o); ?>
        </details>
        <?php endforeach; ?>
        <!-- Şema Migrasyon: v689'den beri Yönetim grubunda (nav_yonetim_sayfalari). depo_tasima.php /
             firma_eslestirme.php v281'de 410 tombstone. -->
    </nav>

    <?php if (!function_exists('current_user') || current_user() === null): ?>
    <div class="sidebar-user"><span class="sidebar-surum"><?= h(APP_SURUM) ?></span></div>
    <?php endif; ?>
    <?php if (function_exists('current_user') && ($__su = current_user()) !== null): ?>
    <div class="sidebar-user">
        <div class="sidebar-user-info">
            <span class="sidebar-user-name"><?= h($__su['display_name'] ?: $__su['username']) ?></span>
            <?php if (function_exists('user_primary_role') && ($__sr = user_primary_role()) !== null): ?>
            <span class="sidebar-user-role"><?= h($__sr['label']) ?></span>
            <?php unset($__sr); endif; ?>
        </div>
        <?php if (function_exists('ekran_pin_sidebar_dugme_html')) echo ekran_pin_sidebar_dugme_html(); ?>
        <span class="sidebar-surum" title="Uygulama sürümü"><?= h(APP_SURUM) ?></span>
        <a href="<?= $base ?>logout.php" class="sidebar-user-logout" data-logout-post="1" title="Çıkış Yap" aria-label="Çıkış Yap">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        </a>
    </div>
    <?php unset($__su); endif; ?>
</aside>
    <?php
}

// =========================================================
// MOBİL ALT ÇUBUK (bottomnav) — Sprint Alt-Menü-01
// ---------------------------------------------------------
// Ana Sayfa solda sabit, "Diğer" sağda; arada kullanıma göre dolan 4 slot
// (390px altında CSS 4.'yü gizler → 3). Kullanım sayımı YALNIZ cihazda
// (localStorage) tutulur; app.js sıralamayı hesaplayıp 'asya_nav' çerezine
// yazar, sunucu bir sonraki sayfada o sırayla çizer. Sözleşme ve kurallar:
// CLAUDE.md "Mobil Alt Çubuk" bölümü.
// =========================================================

// Alt çubuk sıralama çerezi — biçim: u:<userId>;s:k1,k2,k3,k4;p:k1,k2
// (app.js encodeURIComponent ile yazar; PHP $_COOKIE'de çözülmüş okur).
if (!defined('NAV_ALT_CEREZ')) define('NAV_ALT_CEREZ', 'asya_nav');
// Sunucunun HER ZAMAN çizdiği slot sayısı (390px altında CSS 4.'yü gizler).
if (!defined('NAV_ALT_SLOT')) define('NAV_ALT_SLOT', 4);

/**
 * Mail Merkezi okunmamış rozeti (kenar çubuğu · üst menü · alt çubuk) — istek başına BİR kez, TEK sorgu.
 * Yalnız can_mail('read') iken ve mail_core.php yalnız o zaman yüklenir (mail yetkisi olmayan sayfalar ağır dosya yüklemez).
 * Kapsam mail_okunmamis_toplam() = mail_gorunur_hesap_idleri() ile aynı (yalnız AKTİF hesaplar sayılır).
 * Tablo yok / her türlü hata → 0 (rozet sayfayı ASLA bozmaz). $sifirla yalnız testler içindir.
 */
function nav_mail_okunmamis(bool $sifirla = false): int {
    static $n = null;
    if ($sifirla) $n = null;
    if ($n !== null) return $n;
    $n = 0;
    try {
        if (!function_exists('can_mail') || !can_mail('read')) return $n;
        $u = function_exists('current_user') ? current_user() : null;
        if (!$u || !isset($u['id'])) return $n;
        require_once __DIR__ . '/mail_core.php';
        $n = mail_okunmamis_toplam((int)$u['id']);
    } catch (Throwable $e) {
        $n = 0;
    }
    return $n;
}

/** Rozet metni: 1–99 olduğu gibi, üstü "99+". */
function nav_rozet_metni(int $n): string {
    return $n > 99 ? '99+' : (string)max(0, $n);
}

/**
 * Okunmamış rozeti işaretlemesi (n<=0 → ''). $okunur=true: rozet kendi başına okunur (role=img + aria-label "N okunmamış");
 * false: üstündeki bağlantının aria-label'ı sayıyı zaten taşıyor → aria-hidden.
 */
function nav_rozet_html(int $n, bool $okunur = true, string $ekSinif = '', bool $gizli = false): string {
    if ($n <= 0) return '';
    return '<span class="nav-rozet' . ($ekSinif !== '' ? ' ' . $ekSinif : '') . '"'
        . ($okunur ? ' role="img" aria-label="' . $n . ' okunmamış"' : ' aria-hidden="true"')
        . ($gizli ? ' hidden' : '') . '>' . h(nav_rozet_metni($n)) . '</span>';
}

/**
 * Alt çubuk + "Diğer" sayfasının SAYFA KAYDI. Saf veri — DB/yetki çağrısı
 * YOK (yetki kapısı nav_alt_izinler()'de). Sıra = sidebar sırası: "Diğer"
 * gruplaması ve soğuk başlangıcın kuyruğu bu sırayı izler.
 *
 *  etiket : tam ad (aria-label, "Diğer" sayfası)   kisa : çubuktaki etiket
 *  dar    : 9.5px'te bile sığmazsa yazılan hâl ('' = etiketi gizle, null = yok)
 *  renk   : aktif karo alt çizgisi / gölgesi (--c2)
 *  ikon   : TEK alan — PNG/WebP'ye geçmek yalnız bu yolu değiştirmektir.
 */
function nav_alt_sayfalar(): array {
    return [
        'home'    => ['href' => 'index.php',            'etiket' => 'Ana Sayfa',            'kisa' => 'Ana Sayfa',  'dar' => '',        'renk' => '#232d3e', 'grup' => '',          'ikon' => 'assets/nav-icons/3d/index.png'],
        'siparis' => ['href' => 'siparisler.php',       'etiket' => 'OGL Siparişler',       'kisa' => 'OGL Sipariş','dar' => 'Sipariş', 'renk' => '#b45309', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/siparisler.png'],
        'frugro'  => ['href' => 'frugro_siparis.php',   'etiket' => 'Frugro Siparişler',    'kisa' => 'Frugro',     'dar' => null,      'renk' => '#a21caf', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/frugro_siparis.png'],
        'usip'    => ['href' => 'urun_siparis.php',     'etiket' => 'Siparişler',           'kisa' => 'Siparişler', 'dar' => null,      'renk' => '#c2410c', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/urun_siparis.png'],
        'beyan'   => ['href' => 'beyanlar.php',         'etiket' => 'Beyanlar',             'kisa' => 'Beyanlar',   'dar' => null,      'renk' => '#5a2fcf', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/beyanlar.png'],
        'hks'     => ['href' => 'halkayit/index.php',   'etiket' => 'Hal Bildirimi',        'kisa' => 'Bildirim',   'dar' => null,      'renk' => '#1d3fa6', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/halkayit.png'],
        'mail'    => ['href' => 'mail.php',             'etiket' => 'Mail Merkezi',         'kisa' => 'Mail',       'dar' => null,      'renk' => '#0e7490', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/mail.png'],
        'records' => ['href' => 'records.php',          'etiket' => 'Yükleme Planı',        'kisa' => 'Plan',       'dar' => 'Plan',    'renk' => '#e0620e', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/arac_yukleme_fisleri.png'],
        'cikma'   => ['href' => 'cikmalar.php',         'etiket' => 'Paletleme',            'kisa' => 'Palet',      'dar' => 'Palet',   'renk' => '#0b6fc0', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/palet_fisleri.png'],
        'kantar'  => ['href' => 'kantar.php',           'etiket' => 'Mal Kabul',            'kisa' => 'Kabul',      'dar' => 'Kabul',   'renk' => '#12824a', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/mal_kabul_fisleri.png'],
        'rapor'   => ['href' => 'reports.php',          'etiket' => 'Eski Raporlar',        'kisa' => 'Eski Rapor', 'dar' => 'Rapor',   'renk' => '#132a66', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/reports.png'],
        'qcost'   => ['href' => 'hizli_maliyet.php',    'etiket' => 'Hızlı Maliyet',        'kisa' => 'Hızlı Maliyet', 'dar' => 'Maliyet', 'renk' => '#1d6cf0', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/hizli_maliyet.png'],
        'mstok'   => ['href' => 'malzeme_stok.php',     'etiket' => 'Malzeme Stok',         'kisa' => 'Malzeme',    'dar' => null,      'renk' => '#0c7f73', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/malzeme_stok.png'],
        'hesap'   => ['href' => 'hesap.php',            'etiket' => 'Hesap',                'kisa' => 'Hesap',      'dar' => null,      'renk' => '#d8336f', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/hesap.png'],
        'ptak'    => ['href' => 'personel_takip.php',   'etiket' => 'Personel Takibi',      'kisa' => 'Personel',   'dar' => null,      'renk' => '#0b5c34', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/ptak.svg'],
        'itak'    => ['href' => 'isci_takip.php',       'etiket' => 'İşçi Takip',           'kisa' => 'İşçi Takip', 'dar' => null,      'renk' => '#0f766e', 'grup' => 'Operasyon', 'ikon' => 'assets/nav-icons/3d/isci_takip.png'],
        'users'   => ['href' => 'users.php',            'etiket' => 'Kullanıcılar',         'kisa' => 'Kullanıcı',  'dar' => null,      'renk' => '#3d49b5', 'grup' => 'Yönetim',   'ikon' => 'assets/nav-icons/3d/users.png'],
        'roles'   => ['href' => 'roles.php',            'etiket' => 'Roller',               'kisa' => 'Roller',     'dar' => null,      'renk' => '#48566f', 'grup' => 'Yönetim',   'ikon' => 'assets/nav-icons/3d/roles.png'],
        'audit'   => ['href' => 'audit.php',            'etiket' => 'İşlem Geçmişi',        'kisa' => 'Geçmiş',     'dar' => null,      'renk' => '#b3163f', 'grup' => 'Yönetim',   'ikon' => 'assets/nav-icons/3d/audit.png'],
        'backup'  => ['href' => 'admin_db_backups.php', 'etiket' => 'Veritabanı Yedekleri', 'kisa' => 'Yedekler',   'dar' => null,      'renk' => '#3f7d0b', 'grup' => 'Yönetim',   'ikon' => 'assets/nav-icons/3d/admin_db_backups.png'],
        'more'    => ['href' => '',                     'etiket' => 'Diğer',                'kisa' => 'Diğer',      'dar' => null,      'renk' => '#6b788d', 'grup' => '',          'ikon' => 'assets/nav-icons/more.svg'],
    ];
}

/**
 * Soğuk başlangıç (çerez yok / geçersiz) ve eşit puanda öncelik sırası:
 * Yüklemeler, Bildirim, Personel, Raporlar, sonra sidebar sırası.
 */
function nav_alt_soguk_sira(): array {
    $sira = ['records', 'hks', 'ptak', 'rapor'];
    foreach (nav_alt_sayfalar() as $k => $p) {
        if ($p['grup'] !== '' && !in_array($k, $sira, true)) $sira[] = $k;
    }
    return $sira;
}

/**
 * Aday sayfaların yetki kapısı — her satır HEDEF SAYFANIN KENDİ kapısıyla
 * (ve sidebar'ın $p_* bayraklarıyla) birebir aynıdır; burada izinli olmayan
 * bir anahtar çubukta da "Diğer"de de ÇİZİLMEZ (sahte çerez yalnız izinli
 * sayfaları yeniden sıralayabilir). Fail-closed: can() yoksa hiçbiri.
 * is_admin() her çağrıda DB'ye gider — bir kez hesaplanır.
 */
function nav_alt_izinler(): array {
    $fn  = function_exists('can');
    $c   = fn(string $p): bool => $fn && can($p);
    $adm = function_exists('is_admin') && is_admin();
    // v558: records / cikma / kantar (eski Yükleme Planı / Paletleme / Mal Kabul) aday DEĞİL — menülerden kalktı.
    return [
        'beyan'   => beyan_sayfa_erisimi() || $adm, // beyanlar.php: beyan_sayfa_erisimi()
        'hks'     => $c('hks.access'),           // halkayit/index.php: require_perm('records.write')
        'rapor'   => $c('reports.read'),            // reports.php: require_perm('reports.read')
        'qcost'   => $fn && can_hizli_maliyet('read'), // hizli_maliyet.php: can_hizli_maliyet('read') — TEK kaynak (maliyet.* izni AÇMAZ)
        'mstok'   => $c('stok.read'),               // malzeme_stok.php: require_perm('stok.read')
        'hesap'   => $c('hesap.read') || $adm,      // hesap.php: require_hesap('read')
        'mail'    => $fn && can_mail('read'),       // mail.php: can_mail('read') — TEK kaynak
        'siparis' => $fn && role_matrix_page_can('siparis','ogl'),    // siparisler.php: require_siparis('read') — TEK kaynak
        'frugro'  => $fn && role_matrix_page_can('siparis','frugro'), // frugro_siparis.php: require_siparis('read', 'frugro') — KENDİ sayfa izni
        'usip'    => $fn && role_matrix_page_can('siparis','urun'),    // urun_siparis.php: require_siparis('read') — aynı kapı
        'ptak'    => $fn && nav_ptak_gorunur(),     // personel_takip.php — TEK kaynak
        'itak'    => function_exists('can_isci_takip') && can_isci_takip('read'), // isci_takip.php — TEK kaynak
        'users'   => $c('users.admin'),             // users.php: require_perm('users.admin')
        'roles'   => $c('users.admin'),             // roles.php: require_perm('users.admin')
        'audit'   => $adm,                          // audit.php: is_admin()
        'backup'  => $adm,                          // admin_db_backups.php: is_admin()
    ];
}

/**
 * 'asya_nav' çerezini çözer. Kullanıcı kimliği tutmazsa (aynı cihazda başka
 * hesap) YOK SAYILIR. Dönen anahtarlar henüz yetkiden GEÇMEMİŞTİR —
 * nav_alt_model() her birini beyaz liste + yetki kapısından geçirir.
 */
function nav_alt_cerez_oku(int $uid): array {
    $bos = ['s' => [], 'p' => []];
    $ham = $_COOKIE[NAV_ALT_CEREZ] ?? '';
    if (!is_string($ham) || $ham === '' || strlen($ham) > 400) return $bos;
    $u = null;
    $out = $bos;
    foreach (explode(';', $ham) as $parca) {
        $ikili = explode(':', $parca, 2);
        if (count($ikili) !== 2) continue;
        $ad = trim($ikili[0]);
        if ($ad === 'u') {
            $u = trim($ikili[1]);
        } elseif ($ad === 's' || $ad === 'p') {
            $out[$ad] = array_values(array_unique(array_filter(
                array_map('trim', explode(',', $ikili[1])),
                fn($k) => $k !== ''
            )));
        }
    }
    return $u === (string)$uid ? $out : $bos;
}

/** İkon adresi — dosya değişince önbellek kırılsın diye ?v=<filemtime>. */
function nav_alt_ikon_url(array $p, string $base): string {
    $v = @filemtime(__DIR__ . '/../' . $p['ikon']);
    return $base . $p['ikon'] . '?v=' . ($v ?: 0);
}

/**
 * v580: ana sayfa kartının 3B ikon PNG'si — assets/nav-icons/3d/<anahtar>.png?v=<filemtime>.
 * Anahtar = sayfa dosya adı (.php'siz); klasör içi sayfalarda klasör adı (halkayit/index.php → halkayit).
 * Dosya yoksa null → çağıran aynı sabit boyutlu kutuda emojiye düşer.
 */
function nav_3d_ikon_url(string $href, string $base = ''): ?string {
    $yol = (string)(parse_url($href, PHP_URL_PATH) ?? '');
    $anahtar = basename($yol, '.php');
    if ($anahtar === 'index' && str_contains($yol, '/')) $anahtar = basename(dirname($yol));
    if ($anahtar === '' || !preg_match('/^[a-z0-9_-]+$/i', $anahtar)) return null;
    // v581 (sahip kararı): Personel Takibi yeşil/kırmızı 3B ok ikonunu (ptak.svg) korur.
    $goreli = $anahtar === 'personel_takip' ? 'assets/nav-icons/ptak.svg' : 'assets/nav-icons/3d/' . $anahtar . '.png';
    $v = @filemtime(__DIR__ . '/../' . $goreli);
    return $v ? $base . $goreli . '?v=' . $v : null;
}

/**
 * $home (first_allowed_page()/'index.php' hedefi) nav_aktif_anahtar()'ın
 * ürettiği anahtarlardan hangisine karşılık gelir. dashboard.read'i olmayan
 * bir rolde Ana Sayfa index.php'ye değil başka bir sayfaya gider (ör. yalnız
 * maliyet.read → maliyet.php) — o sayfadayken Ana Sayfa'nın da aktif
 * görünmesi için nav_aktif_anahtar()'ın o sayfaya verdiği anahtarla eşlenir.
 * maliyet.php nav_alt_sayfalar()'da YOK (bilerek, bkz. CLAUDE.md) ama
 * nav_aktif_anahtar() onu 'rapor' sayar — burada da aynı istisna tutulur.
 */
function nav_alt_home_anahtar(?string $home): ?string {
    if ($home === null) return null;
    if ($home === 'index.php') return 'home';
    if ($home === 'maliyet.php') return 'rapor';
    foreach (nav_alt_sayfalar() as $k => $p) {
        if ($p['href'] === $home) return $k;
    }
    // v552: yalnız muhasebe menüsü yetkisi olan rolde Ana Sayfa ilk izinli muhasebe sayfasına gider; nav_aktif_anahtar()
    // o sayfalarda dosya slug'ını (.php'siz) döndürür → Ana Sayfa orada da aktif görünsün.
    foreach (nav_muhasebe_gruplari() as $g) {
        if (isset($g[2][$home])) return substr($home, 0, -4);
    }
    return null;
}

/**
 * Bu istek için alt çubuk modeli; çizilecek hiçbir şey yoksa null (çubuk
 * hiç basılmaz, render_header body'ye 'bn-yok' ekler → alt boşluk kalkar).
 *
 * Ana Sayfa hedefi: dashboard.read → index.php, yoksa first_allowed_page()
 * (o da null ise Ana Sayfa çizilmez) — Ana Sayfa ASLA 403 veren bir bağlantı
 * olmaz. Slot sırası: sabitlenenler (p) → çerezdeki sıra (s) → soğuk başlangıç;
 * her anahtar önce kayıtta (beyaz liste) sonra yetki kapısında aranır.
 */
function nav_alt_model(): ?array {
    $u = function_exists('current_user') ? current_user() : null;
    if (!$u || !isset($u['id'])) return null;
    $uid = (int)$u['id'];

    $izin = nav_alt_izinler();
    $home = (function_exists('can') && can('dashboard.read')) ? 'index.php' : first_allowed_page();
    $K    = nav_alt_sayfalar();
    // Ana Sayfa'nın hedeflediği sayfayla aynı href'e sahip aday İKİNCİ bir
    // slot olarak çizilmez (ör. yalnız hesap.read'i olan role Ana Sayfa
    // zaten hesap.php'ye gider) — aynı sayfaya giden iki öğe + iki "aktif"
    // olurdu.
    $izinli  = fn($k): bool => is_string($k) && !empty($izin[$k]) && (!isset($K[$k]) || $home === null || $K[$k]['href'] !== $home);
    $adaylar = array_values(array_filter(array_keys($izin), $izinli));

    $cerez  = nav_alt_cerez_oku($uid);
    $sabit  = array_slice(array_values(array_filter($cerez['p'], $izinli)), 0, NAV_ALT_SLOT);
    $slotlar = [];
    foreach (array_merge($sabit, $cerez['s'], nav_alt_soguk_sira()) as $k) {
        if (count($slotlar) >= NAV_ALT_SLOT) break;
        if ($izinli($k) && !in_array($k, $slotlar, true)) $slotlar[] = $k;
    }
    if ($home === null && !$slotlar) return null;

    $soguk = array_values(array_filter(nav_alt_soguk_sira(), $izinli));
    $aktif = nav_aktif_anahtar();
    return [
        'uid'     => $uid,
        'home'    => $home,
        'slotlar' => $slotlar,
        'sabit'   => $sabit,
        'adaylar' => $adaylar,
        'soguk'   => $soguk,
        'aktif'   => $aktif,
        // Ana Sayfa dashboard.read olmayan bir rolde index.php'den başka bir
        // sayfaya gidebilir (bkz. nav_alt_home_anahtar) — o sayfadayken de
        // Ana Sayfa aktif görünsün.
        // null === null eşleşmesi Ana Sayfa'yı alakasız bir sayfada aktif
        // göstermesin (hedef kayıtta yoksa aktiflik hiç olmaz).
        'home_aktif' => $home !== null && nav_alt_home_anahtar($home) !== null
                        && nav_alt_home_anahtar($home) === $aktif,
    ];
}

/**
 * "Diğer" sayfasının grupları (v552) — masaüstü sidebar ile AYNI model (nav_menu_modeli): aynı grup adı/sırası/öğe adı.
 * Dönen: nav_menu_modeli()['gruplar'] biçimi; her öğeye 'aday' (bool) eklenir = nav_alt_sayfalar() anahtarı var VE
 * $m['adaylar']'da (pin'lenebilir, MEVCUT .bn-tile işaretlemesi); değilse pin'siz sade bağlantı (muhasebe sayfaları vb.).
 * Ana Sayfa'nın hedefiyle aynı sayfaya giden aday-olmayan öğe çizilmez (dokta Ana Sayfa zaten oraya gider) ve boş kalan grup düşer.
 * Saf fonksiyon: DB/yetki çağrısı yok (yetki nav_menu_modeli()'nde).
 */
function nav_alt_sheet_gruplari(array $menu, array $m): array {
    $out = [];
    foreach ($menu['gruplar'] as $g) {
        $ogeler = [];
        foreach ($g['ogeler'] as $o) {
            $aday = $o['nav'] !== null && in_array($o['nav'], $m['adaylar'], true);
            if (!$aday && $m['home'] !== null && $o['href'] === $m['home']) continue;
            $o['aday'] = $aday;
            $ogeler[] = $o;
        }
        if ($ogeler) { $g['ogeler'] = $ogeler; $out[] = $g; }
    }
    return $out;
}

/** Alt çubuk + "Diğer" sayfası HTML'i (render_footer çağırır). */
function nav_alt_ciz(array $m, string $base): void {
    $K       = nav_alt_sayfalar();
    $aktif   = $m['aktif'];
    $slotlar = $m['slotlar'];
    $digerSay = count($m['adaylar']);
    // v552: "Diğer" sayfası sidebar ile AYNI modelden çizilir (grup adı/sırası/öğe adı). Model aktif bölümü çizim
    // anında okur (render_footer'daki geç ipucu da yansısın) — bu yüzden burada taze hesaplanır.
    $sheetGruplar = nav_alt_sheet_gruplari(nav_menu_modeli($base), $m);
    // Dokta yeri olmayan (anahtarsız: muhasebe sayfaları) öğe varsa sheet de "Diğer" düğmesi de ŞART — yoksa o sayfalara mobilde ulaşılamaz.
    $sheetEk = false;
    foreach ($sheetGruplar as $__g) foreach ($__g['ogeler'] as $__o) if (!$__o['aday']) { $sheetEk = true; break 2; }
    // "Diğer" yalnız slotlara sığmayan sayfa varsa: >4 her genişlikte, tam 4
    // ise yalnız dar ekranda (orada 4. slot gizli, o sayfa Diğer'e düşer).
    $digerVar = $digerSay > NAV_ALT_SLOT - 1 || $sheetEk;
    $digerDar = $digerSay === NAV_ALT_SLOT && !$sheetEk;
    // Güncel sayfa slotlarda değilse "Diğer" onun ikonunu alır ve aktif olur.
    // (Dar ekranda 4. slottaki sayfa için aynısını app.js yapar.)
    $digerAktif = $digerVar && $aktif !== null && $aktif !== 'home'
        && in_array($aktif, $m['adaylar'], true) && !in_array($aktif, $slotlar, true);

    $etiket = function (array $p): string {
        return '<span class="bn-label" data-kisa="' . h($p['kisa']) . '"'
            . ($p['dar'] !== null ? ' data-xs="' . h($p['dar']) . '"' : '') . '>' . h($p['kisa']) . '</span>';
    };
    // Mail Merkezi okunmamış rozeti (yalnız mail adayı; istek başına TEK sorgu — nav_mail_okunmamis()).
    // İşaretleme SUNUCUDA basılır; app.js yalnız "Diğer"in rozetini göster/gizle yapar, yeni işaretleme üretmez.
    $mailN = in_array('mail', $m['adaylar'], true) ? nav_mail_okunmamis() : 0;
    $oge = function (string $k, string $href, string $sinif, bool $akt, bool $gizli) use ($K, $base, $etiket, $mailN): string {
        $p = $K[$k];
        $rz = $k === 'mail' ? $mailN : 0;
        return '<a href="' . h($href) . '" class="bn-item' . $sinif . ($akt ? ' is-active' : '') . '"'
            . ' data-nav="' . h($k) . '" style="--c2:' . h($p['renk']) . '" aria-label="' . h($p['etiket']) . ($rz > 0 ? ', ' . $rz . ' okunmamış' : '') . '"'
            . ($akt ? ' aria-current="page"' : '') . ($gizli ? ' hidden' : '') . '>'
            . '<span class="ni-wrap"><img class="ni" src="' . h(nav_alt_ikon_url($p, $base)) . '" width="42" height="42" alt="" decoding="async"'
            . ($gizli ? ' loading="lazy"' : '') . '>' . nav_rozet_html($rz, false) . '</span>'
            . $etiket($p) . '</a>';
    };

    echo '<nav class="bottomnav" id="bottomnav" aria-label="Ana gezinme"'
        . ' data-uid="' . (int)$m['uid'] . '" data-aktif="' . h((string)$aktif) . '"'
        . ' data-soguk="' . h(implode(',', $m['soguk'])) . '" data-sabit="' . h(implode(',', $m['sabit'])) . '">'
        . '<div class="bn-dock">';
    if ($m['home'] !== null) {
        echo $oge('home', $base . $m['home'], ' bn-home', !empty($m['home_aktif']), false)
            . '<span class="bn-sep" aria-hidden="true"></span>';
    }
    // Slotlar önce (sırasıyla), kalan izinli sayfalar gizli — app.js yeniden
    // sıralarken yeni işaretleme üretmez, bu öğeleri yer değiştirir/gösterir.
    $sira = array_merge($slotlar, array_values(array_diff($m['adaylar'], $slotlar)));
    foreach ($sira as $i => $k) {
        $slot = $i < count($slotlar);
        $sinif = ' bn-slot' . ($slot && $i === NAV_ALT_SLOT - 1 ? ' bn-4' : '');
        echo $oge($k, $base . $K[$k]['href'], $sinif, $slot && $aktif === $k, !$slot);
    }
    if ($digerVar) {
        $dk = $digerAktif ? $aktif : 'more';
        $more = nav_alt_ikon_url($K['more'], $base);
        echo '<button type="button" class="bn-item bn-more' . ($digerDar ? ' bn-more-dar' : '') . ($digerAktif ? ' is-active' : '') . '"'
            . ' id="bnMore" aria-haspopup="dialog" aria-expanded="false" aria-controls="bnSheet"'
            . ' aria-label="Diğer sayfalar' . ($digerAktif ? ', şu an: ' . h($K[$dk]['etiket']) . ($aktif === 'mail' && $mailN > 0 ? ', ' . $mailN . ' okunmamış' : '') : '') . '"'
            . ($digerAktif ? ' aria-current="page"' : '') . ' style="--c2:' . h($K[$dk]['renk']) . '">'
            . '<span class="ni-wrap"><img class="ni" src="' . h(nav_alt_ikon_url($K[$dk], $base)) . '" width="42" height="42" alt="" decoding="async">'
            . '<span class="more-badge" aria-hidden="true"' . ($digerAktif ? '' : ' hidden') . '>'
            . '<img src="' . h($more) . '" width="18" height="18" alt="" decoding="async"></span>'
            // Mail "Diğer"in güncel öğesi olduğunda (sunucuda ya da dar ekranda app.js ile) okunmamış rozetini taşır.
            . nav_rozet_html($mailN, false, 'nav-rozet-more', !($digerAktif && $aktif === 'mail')) . '</span>'
            . $etiket($K[$dk]) . '</button>';
    }
    echo '</div></nav>';

    if (!$digerVar) return;

    // ── "Diğer" alt sayfası: sidebar ile AYNI gruplar, AKORDİYON (v551 KURAL) — yalnız aktif grup `open`, diğerleri kapalı ──
    $depo = function_exists('active_depot') ? active_depot() : null;
    $pin  = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 4h6l-1 5 3 3H7l3-3z"/><path d="M12 12v8"/></svg>';
    echo '<div class="bn-sheet-ovl" id="bnSheetOvl" hidden>'
        . '<section class="bn-sheet" id="bnSheet" role="dialog" aria-modal="true" aria-labelledby="bnSheetTitle">'
        . '<div class="bn-sheet-handle" aria-hidden="true"></div>'
        . '<div class="bn-sheet-head"><h2 id="bnSheetTitle">Tüm sayfalar</h2>'
        . '<button type="button" class="bn-edit-btn" id="bnPinBtn" aria-pressed="false">Sabitle</button>'
        . '<button type="button" class="bn-x-btn" id="bnSheetClose" aria-label="Kapat">✕</button></div>';
    if ($depo !== null) {
        echo '<div><span class="bn-depo-chip"><i aria-hidden="true"></i>' . h($depo) . '</span></div>';
    }
    echo '<div class="bn-gruplar" data-akordiyon>';
    $acildi = false;   // birden çok grup aktif görünse bile YALNIZ ilki açık (akordiyon)
    foreach ($sheetGruplar as $g) {
        $ac = $g['aktif'] && !$acildi;
        if ($ac) $acildi = true;
        echo '<details class="bn-grup" data-sb-grup="' . h($g['slug']) . '"' . ($ac ? ' open' : '') . '>'
            . '<summary class="bn-grup-sum"><span class="bn-grup-ikon" aria-hidden="true">' . nav_grup_ikon_svg($g['svg']) . '</span>'
            . '<span class="bn-grup-ad">' . h($g['ad']) . '</span><span class="bn-grup-ok" aria-hidden="true"></span></summary>'
            . '<div class="bn-sheet-grid">';
        foreach ($g['ogeler'] as $o) {
            $cur = (bool)$o['aktif'];
            if (!$o['aday']) {
                // Anahtarsız öğe: pin'siz, data-nav'sız sade bağlantı (app.js'in Sabitle/slot kodu `.bn-tile[data-nav]` + `.bn-tile .go` arar → görmezden gelir)
                echo '<a class="bn-tile bn-tile-link' . ($cur ? ' is-current' : '') . '" href="' . h($base . $o['href']) . '"' . ($cur ? ' aria-current="page"' : '')
                    . ($o['rozet'] > 0 ? ' aria-label="' . h($o['etiket']) . ', ' . (int)$o['rozet'] . ' okunmamış"' : '') . '>'
                    . '<span class="bn-emoji" aria-hidden="true">' . $o['ikon'] . '</span>'
                    . '<span class="bn-tile-ad">' . h($o['etiket']) . '</span></a>';
                continue;
            }
            $k = $o['nav'];
            $p = $K[$k];
            $cls = ($cur ? ' is-current' : '') . (in_array($k, $slotlar, true) ? ' in-bar' : '')
                 . (in_array($k, $m['sabit'], true) ? ' pinned' : '');
            echo '<div class="bn-tile' . $cls . '" data-nav="' . h($k) . '">'
                . '<a class="go" href="' . h($base . $p['href']) . '"' . ($cur ? ' aria-current="page"' : '')
                . ($k === 'mail' && $mailN > 0 ? ' aria-label="' . h($p['etiket']) . ', ' . $mailN . ' okunmamış"' : '') . '>'
                . '<img src="' . h(nav_alt_ikon_url($p, $base)) . '" width="50" height="50" alt="" decoding="async" loading="lazy">'
                . '<span>' . h($o['etiket']) . '</span>'
                . ($k === 'mail' ? nav_rozet_html($mailN, false, 'nav-rozet-tile') : '') . '</a>'
                . '<span class="bn-pin-badge" aria-hidden="true">' . $pin . '</span></div>';
        }
        echo '</div></details>';
    }
    echo '</div>';
    echo '<p class="bn-sheet-msg" id="bnSheetMsg" role="status" aria-live="polite"></p>'
        . '<p class="bn-sheet-foot" id="bnSheetFoot">Alt menüdeki slotlar en çok açtığınız sayfalarla kendiliğinden dolar. '
        . '"Sabitle" ile bir sayfayı kalıcı olarak alt menüye alabilirsiniz.</p>'
        . '</section></div>';
}

function render_header(string $title, bool $print_mode = false): void {
    $token = csrf_token();
    $cur   = basename($_SERVER['PHP_SELF'] ?? '');
    $base  = base_url();
    ?><!doctype html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= h($token) ?>">
    <meta name="theme-color" content="#1d6cf0">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Asya Fresh">
    <link rel="manifest" href="<?= $base ?>manifest.json?v=<?= (int)@filemtime(__DIR__ . '/../manifest.json') ?>">
    <link rel="apple-touch-icon" href="<?= $base ?>assets/apple-touch-icon.png">
    <link rel="icon" type="image/png" href="<?= $base ?>assets/icon-192.png">
    <title><?= h($title) ?> · Asya Fresh</title>
    <script>
    /* Tema (Açık/Koyu/Sistem) — CSS yüklenmeden ÖNCE uygulanır (beyaz parlama olmaz).
       localStorage 'asya_tema' ∈ acik|koyu|sistem. halkayit iframe'i aynı anahtarı
       okur; storage olayı ile tüm sekmeler/iframe'ler anında senkron değişir. */
    (function () {
        function oku() { try { return localStorage.getItem('asya_tema') || 'sistem'; } catch (e) { return 'sistem'; } }
        function uygula() {
            var t = oku();
            var koyu = t === 'koyu' || (t === 'sistem' && window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches);
            document.documentElement.setAttribute('data-theme', koyu ? 'dark' : 'light');
            var m = document.querySelector('meta[name="theme-color"]');
            if (m) m.setAttribute('content', koyu ? '#10151c' : '#1d6cf0');
            /* Seçici butonlarının aktif durumu */
            document.querySelectorAll('[data-tema]').forEach(function (b) {
                b.classList.toggle('aktif', b.getAttribute('data-tema') === t);
            });
            document.querySelectorAll('.tema-dongu').forEach(function (d) {
                d.textContent = t === 'acik' ? '☀️' : (t === 'koyu' ? '🌙' : '🖥️');
            });
        }
        window.asyaTemaSec = function (t) {
            try { localStorage.setItem('asya_tema', t); } catch (e) {}
            uygula();
        };
        window.asyaTemaDondur = function () {
            var sira = ['sistem', 'acik', 'koyu'];
            window.asyaTemaSec(sira[(sira.indexOf(oku()) + 1) % 3]);
        };
        uygula();
        try {
            matchMedia('(prefers-color-scheme: dark)').addEventListener('change', uygula);
            window.addEventListener('storage', function (e) { if (e.key === 'asya_tema') uygula(); });
            document.addEventListener('DOMContentLoaded', uygula); /* butonlar DOM'a gelince durumları işle */
        } catch (e) {}
    })();
    </script>
    <link rel="stylesheet" href="<?= $base ?>assets/style.css?v=<?= filemtime(__DIR__ . '/../assets/style.css') ?>">
<?php if (!$print_mode && function_exists('render_ops_topbar_css')) render_ops_topbar_css($base); ?>
</head>
<?php
    // Aktif depo rengi: CSS değişkeni olarak body'ye enjekte edilir.
    // Sidebar, topbar rozeti ve bottomnav bu değişkeni kullanarak depo değişince renk değiştirir.
    $__body_style = '';
    if (!$print_mode && function_exists('active_depot') && ($__hdp = active_depot()) !== null) {
        $__dc = depot_color($__hdp);
        $__body_style = ' style="--depot-accent:' . h($__dc)
            . ';--depot-accent-rgb:' . h(color_rgb_triplet($__dc))
            . ';--depot-accent-text:' . h(color_readable_text($__dc)) . ';"';
    }
?>
<?php
    // Mobil alt çubuk modeli bir kez hesaplanır (render_footer aynısını çizer).
    // Çizilecek hiçbir şey yoksa (Ana Sayfa hedefi de izinli sayfa da yok)
    // body 'bn-yok' alır: --bn-h 0 olur, alt boşluk kalkar.
    $GLOBALS['_nav_alt_model'] = $print_mode ? null : nav_alt_model();
    $__body_cls = $print_mode ? 'print-mode' : ($GLOBALS['_nav_alt_model'] === null ? 'bn-yok' : '');
    // Test ortamı bağlamsal masaüstü topbar (canlı asya.scai.tr etkilenmez)
    $__ops_menu = null;
    $__ops_grup = null;
    if (!$print_mode && function_exists('ops_topbar_test_ortami_mi') && ops_topbar_test_ortami_mi()) {
        $__ops_menu = nav_menu_modeli($base);
        $__ops_grup = ops_topbar_hazirla($base, $__ops_menu);
        if ($__ops_grup !== null) $__body_cls = trim($__body_cls . ' has-ops-topbar');
    }
    // v454 / Faz 1 B-17: sunucu kilitliyse içerik ilk çizimde gizli gelir (kilit penceresi app.js ile açılır; yalnız masaüstü).
    $__ek_kilitli = function_exists('ekran_kilit_oturum_kilitli_mi')
        ? ekran_kilit_oturum_kilitli_mi()
        : (function_exists('ekran_kilitli_mi') && ekran_kilitli_mi());
    if (!$print_mode && current_user() !== null && $__ek_kilitli) $__body_cls = trim($__body_cls . ' ekran-kilitli');
    // v455: PIN artık yok/pasifse (ör. yönetici sıfırladı) pencere olmayacağı için içerik gizli KALMAZ
    if (str_contains($__body_cls, 'ekran-kilitli') && ekran_pin_durum_otomatik(current_user()) !== 'var') $__body_cls = trim(str_replace('ekran-kilitli', '', $__body_cls));
?>
<body class="<?= $__body_cls ?>"<?= $__body_style ?>>
<?php if (!$print_mode): ?>
<header class="topbar">
    <div class="topbar-inner">
        <?php if (function_exists('active_depot') && ($__adp = active_depot()) !== null): ?>
        <a href="<?= $base ?>depo_sec.php?next=<?= urlencode($_SERVER['REQUEST_URI'] ?? '/') ?>"
           class="brand brand-depot" title="Depo değiştir" aria-label="Aktif depo: <?= h($__adp) ?>. Depo değiştirmek için dokunun.">
            <span class="brand-depot-icon" aria-hidden="true">🏭</span>
            <span class="brand-text"><?= h($__adp) ?></span>
            <span class="brand-depot-caret" aria-hidden="true">▾</span>
        </a>
        <?php else: ?>
        <a href="<?= $base ?>index.php" class="brand">
            <img src="<?= $base ?>assets/logo.jpg" class="brand-logo" alt="">
            <span class="brand-text">Asya Fresh</span>
        </a>
        <?php endif; ?>
        <?php
        $_nav_rec   = !function_exists('can') || can('records.read');
        $_nav_rep   = !function_exists('can') || can('reports.read');
        $_nav_stok  = !function_exists('can') || can('stok.read');
        $_nav_users = function_exists('can') && can('users.admin');
        ?>
        <nav class="topnav">
            <?php if (!function_exists('can') || can('dashboard.read')): ?>
            <a href="<?= $base ?>index.php" <?= $cur === 'index.php' ? 'class="active"' : '' ?>>Ana Sayfa</a>
            <?php endif; ?>
            <?php if (role_matrix_page_can('siparis','ogl')): ?>
            <a href="<?= $base ?>siparisler.php" <?= nav_aktif_anahtar() === 'siparis' ? 'class="active"' : '' ?>>OGL Siparişler</a>
            <?php endif; ?>
            <?php if (role_matrix_page_can('siparis','frugro')): ?>
            <a href="<?= $base ?>frugro_siparis.php" <?= nav_aktif_anahtar() === 'frugro' ? 'class="active"' : '' ?>>Frugro Siparişler</a>
            <?php endif; ?>
            <?php if (role_matrix_page_can('siparis','urun')): ?>
            <a href="<?= $base ?>urun_siparis.php" <?= nav_aktif_anahtar() === 'usip' ? 'class="active"' : '' ?>>Siparişler</a>
            <?php endif; ?>
            <?php if (!function_exists('can') || beyan_sayfa_erisimi()): ?>
            <a href="<?= $base ?>beyanlar.php" <?= in_array($cur, ['beyanlar.php','beyan_create.php','beyan_edit.php','beyan_view.php'], true) ? 'class="active"' : '' ?>>Beyanlar</a>
            <?php endif; ?>
            <?php if (can_mail('read')): ?>
            <?php $__tm = nav_mail_okunmamis(); ?>
            <a href="<?= $base ?>mail.php" <?= in_array($cur, ['mail.php', 'mail_hesaplar.php', 'mail_ek.php'], true) ? 'class="active"' : '' ?><?= $__tm > 0 ? ' aria-label="Mail, ' . $__tm . ' okunmamış"' : '' ?>>Mail<?= nav_rozet_html($__tm, false) ?></a>
            <?php endif; ?>
            <?php if ($_nav_rep): ?>
            <a href="<?= $base ?>reports.php" <?= $cur === 'reports.php' ? 'class="active"' : '' ?>>Eski Raporlar</a>
            <?php endif; ?>
            <?php if ($_nav_stok): ?>
            <a href="<?= $base ?>stok.php" <?= $cur === 'stok.php' ? 'class="active"' : '' ?>>Ürün Stok</a>
            <a href="<?= $base ?>malzeme_stok.php" <?= $cur === 'malzeme_stok.php' ? 'class="active"' : '' ?>>Malzeme Stok</a>
            <?php endif; ?>
            <?php if (function_exists('can_isci_takip') && can_isci_takip('read')): ?>
            <a href="<?= $base ?>isci_takip.php" <?= nav_aktif_anahtar() === 'itak' ? 'class="active"' : '' ?>>İşçi Takip</a>
            <?php endif; ?>
            <?php if ($_nav_users): ?>
            <a href="<?= $base ?>users.php" <?= $cur === 'users.php' ? 'class="active"' : '' ?>>Kullanıcılar</a>
            <a href="<?= $base ?>roles.php" <?= $cur === 'roles.php' ? 'class="active"' : '' ?>>Roller</a>
            <?php endif; ?>
        </nav>
        <?php if (function_exists('current_user') && ($__ctu = current_user()) !== null): ?>
        <div class="topnav-user-wrap">
            <div class="topnav-user-info">
                <span class="topnav-user-name"><?= h($__ctu['display_name'] ?: $__ctu['username']) ?></span>
                <?php if (function_exists('user_primary_role') && ($__pr = user_primary_role()) !== null): ?>
                <span class="topnav-user-role"><?= h($__pr['label']) ?></span>
                <?php unset($__pr); endif; ?>
            </div>
            <button type="button" class="tema-dongu" id="temaDongu" onclick="asyaTemaDondur()"
                    title="Tema değiştir (Açık / Koyu / Sistem)" aria-label="Tema değiştir">🖥️</button>
            <a href="<?= $base ?>logout.php" class="topnav-logout" data-logout-post="1" title="Çıkış Yap" aria-label="Çıkış Yap"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg></a>
        </div>
        <?php unset($__ctu); endif; ?>
        <?php unset($__adp); ?>
    </div>
</header>
<?php render_desktop_sidebar($base, $__ops_menu); ?>
<?php if ($__ops_grup !== null && function_exists('render_ops_topbar')) render_ops_topbar($base, $__ops_grup); ?>
<?php unset($__ops_menu, $__ops_grup); ?>
<?php endif; ?>
<main class="container">
<?php
    // PWA service worker kaydı (sadece kök seviyesinde)
    if (!$print_mode && $base === ''): ?>
<script>
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js').catch(function(){});
}
</script>
<?php endif;
}

function render_footer(bool $print_mode = false): void {
    if (!$print_mode) {
        $base = base_url();
        // render_header() modeli hesapladı; çağrılmadıysa burada hesaplanır.
        $m = array_key_exists('_nav_alt_model', $GLOBALS) ? $GLOBALS['_nav_alt_model'] : nav_alt_model();
        // Aktif bölüm çizim anında yeniden okunur: sayfa gövdesinde sonradan
        // kurulan ipucu ($GLOBALS['_nav_cikma_hint']) da yansısın.
        if ($m !== null) $m['aktif'] = nav_aktif_anahtar();
        echo '</main>';
        // Alt çubuk: aktif bölüm sidebar ile AYNI kaynaktan (nav_aktif_anahtar),
        // Personel Takibi ailesi dahil (nav_ptak_sayfalari). Kayıt/kapı/çerez
        // sözleşmesi nav_alt_sayfalar() / nav_alt_izinler() / nav_alt_model().
        if ($m !== null) nav_alt_ciz($m, $base);

        if (function_exists('ekran_kilit_html')) echo ekran_kilit_html(current_user());
        echo '<script src="' . base_url() . 'assets/app.js?v=' . filemtime(__DIR__ . '/../assets/app.js') . '"></script></body></html>';
    } else {
        echo '</main></body></html>';
    }
}

// --- Flash mesaj ---
function set_flash(string $type, string $msg): void {
    app_session_start();
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}
function get_flash(): ?array {
    app_session_start();
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}
function render_flash(): void {
    $f = get_flash();
    if ($f) {
        $role = ($f['type'] ?? '') === 'error' ? 'alert' : 'status';
        echo '<div class="flash flash-' . h($f['type']) . '" role="' . $role . '" aria-live="polite">' . h($f['msg']) . '</div>';
    }
}

// --- Şema yardımcı: kolon var mı? (request başına cache'li) ---
if (!function_exists('db_has_column')):
function db_has_column(string $table, string $column): bool {
    static $cache = [];
    $key = $table . '::' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $pdo = db();
        $tbl = str_replace('`', '', $table);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $rows = $pdo->query("PRAGMA table_info(`$tbl`)")->fetchAll(PDO::FETCH_ASSOC);
            $cols = array_map(static fn(array $r): string => (string)($r['name'] ?? ''), $rows);
        } else {
            // NOT: "SHOW COLUMNS ... LIKE ?" native prepared statement'ta (EMULATE_PREPARES=false)
            // güvenilir çalışmaz → tüm kolonları çekip PHP'de kontrol et.
            $cols = $pdo->query("SHOW COLUMNS FROM `$tbl`")->fetchAll(PDO::FETCH_COLUMN);
        }
        $cache[$key] = in_array($column, $cols, true);
    } catch (PDOException $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}
endif;

// --- Kendi kendini onaran kolon kontrolü (genel amaçlı) ---
// config/db.php'deki auto-migration paylaşımlı sunucularda (web DB kullanıcısının
// ALTER yetkisi yoksa) sessizce başarısız olabilir — bu durumda ilgili alan hiç
// kaydedilmeden işlem "başarılı" görünürdü. Burada bir kez daha denenir; hâlâ
// yoksa çağıran taraf kullanıcıyı açıkça uyarabilsin diye false döner.
// (definitions.php'deki ensure_depot_color_column()/ensure_max_pallet_column()
// ile aynı desen — birden fazla dosyadan çağrılan kolonlar için burada, tek
// dosyaya özel olanlar kendi dosyasında kalabilir.)
if (!function_exists('ensure_column')):
function ensure_column(string $table, string $column, string $alterSql): bool {
    if (db_has_column($table, $column)) return true;
    try {
        db()->exec($alterSql);
    } catch (Throwable $e) { /* yetki yoksa aşağıda kullanıcıya bildirilir */ }
    try {
        $pdo = db();
        $tbl = str_replace('`', '', $table);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $rows = $pdo->query("PRAGMA table_info(`$tbl`)")->fetchAll(PDO::FETCH_ASSOC);
            $cols = array_map(static fn(array $r): string => (string)($r['name'] ?? ''), $rows);
        } else {
            $cols = $pdo->query("SHOW COLUMNS FROM `$tbl`")->fetchAll(PDO::FETCH_COLUMN);
        }
        return in_array($column, $cols, true);
    } catch (Throwable $e) { return false; }
}
endif;

// --- Çekirdek şema migrasyonu (B-01: artık her istekte OTOMATİK çalışmaz; yalnız migrate.php › Çekirdek Şema kartından çağrılır) ---
function cekirdek_helpers_migrate(?PDO $pdo = null): array {
    $rapor = [];
    try {
        $pdo = $pdo ?? db();
        // 1) loading_records.type kolonu
        try {
            $pdo->query("SELECT 1 FROM `loading_records` LIMIT 0");
            $has = $pdo->query("SHOW COLUMNS FROM `loading_records` LIKE 'type'")->fetchColumn();
            if (!$has) {
                $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `type` VARCHAR(20) NOT NULL DEFAULT 'yukleme'");
            }
            $has_durum = $pdo->query("SHOW COLUMNS FROM `loading_records` LIKE 'durum'")->fetchColumn();
            if (!$has_durum) {
                $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `durum` VARCHAR(20) NOT NULL DEFAULT ''");
            }
            $has_upd = $pdo->query("SHOW COLUMNS FROM `loading_records` LIKE 'updated_at'")->fetchColumn();
            if (!$has_upd) {
                $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP");
            }
            $has_cn = $pdo->query("SHOW COLUMNS FROM `loading_records` LIKE 'cikis_nedeni'")->fetchColumn();
            if (!$has_cn) {
                $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `cikis_nedeni` VARCHAR(80) NOT NULL DEFAULT ''");
            }
        } catch (PDOException $e) {
            error_log('[migration] loading_records temel kolonlar: ' . $e->getMessage());
        }

        // Sprint 34/36: marka (brand) — KENDİ try bloğunda (önceki ALTER hatası bunu atlamasın)
        try {
            $has_brand = $pdo->query("SHOW COLUMNS FROM `loading_records` LIKE 'brand'")->fetchColumn();
            if (!$has_brand) {
                $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `brand` VARCHAR(20) NULL");
            }
        } catch (PDOException $e) {
            error_log('[migration] brand kolonu eklenemedi (ALTER yetkisi?): ' . $e->getMessage());
        }

        // Sprint ÜrünSahibi-01: urun_sahibi_id — ayrı try bloğu
        try {
            $has_us = $pdo->query("SHOW COLUMNS FROM `loading_records` LIKE 'urun_sahibi_id'")->fetchColumn();
            if (!$has_us) {
                $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `urun_sahibi_id` INT NULL DEFAULT NULL");
            }
        } catch (PDOException $e) {
            error_log('[migration] urun_sahibi_id kolonu eklenemedi: ' . $e->getMessage());
        }

        // Etiket fotoğrafı (base64) — cihazlar arası görünsün diye DB'de saklanır
        try {
            $has_ef = $pdo->query("SHOW COLUMNS FROM `loading_records` LIKE 'etiket_foto'")->fetchColumn();
            if (!$has_ef) {
                $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `etiket_foto` MEDIUMTEXT NULL");
            }
        } catch (PDOException $e) {
            error_log('[migration] etiket_foto kolonu eklenemedi (ALTER yetkisi?): ' . $e->getMessage());
        }

        // Sprint 36: sarf (kasa/palet dışı) tanımlarda dara artık kullanılmıyor → sıfırla (idempotent)
        try {
            $pdo->exec("UPDATE `material_definitions` SET unit_dara_kg = 0
                        WHERE unit_dara_kg <> 0 AND type NOT IN ('kasa_cinsi','palet_tipi')");
        } catch (PDOException $e) {}

        // 2) Kantar tabloları
        $pdo->exec("CREATE TABLE IF NOT EXISTS `kantar_fisleri` (
            `id`           INT AUTO_INCREMENT PRIMARY KEY,
            `fis_no`       VARCHAR(50)  NOT NULL DEFAULT '',
            `giris_tarih`  VARCHAR(40)  NOT NULL DEFAULT '',
            `cikis_tarih`  VARCHAR(40)  NOT NULL DEFAULT '',
            `plaka`        VARCHAR(30)  NOT NULL DEFAULT '',
            `firma_adi`    VARCHAR(120) NOT NULL DEFAULT '',
            `malin_cinsi`  VARCHAR(200) NOT NULL DEFAULT '',
            `geldigi_yer`  VARCHAR(200) NOT NULL DEFAULT '',
            `gittigi_yer`  VARCHAR(100) NOT NULL DEFAULT '',
            `aciklama`     TEXT,
            `operator_adi` VARCHAR(100) NOT NULL DEFAULT '',
            `tartim1`      DECIMAL(12,3) NOT NULL DEFAULT 0,
            `alibi1`       VARCHAR(30)  NOT NULL DEFAULT '',
            `tartim2`      DECIMAL(12,3) NOT NULL DEFAULT 0,
            `alibi2`       VARCHAR(30)  NOT NULL DEFAULT '',
            `net_kg`       DECIMAL(12,3) NOT NULL DEFAULT 0,
            `toplam_palet` INT          NOT NULL DEFAULT 0,
            `kasa_dara`    DECIMAL(10,3) NOT NULL DEFAULT 0,
            `palet_dara`   DECIMAL(10,3) NOT NULL DEFAULT 0,
            `created_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at`   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `kantar_gruplar` (
            `id`           INT AUTO_INCREMENT PRIMARY KEY,
            `fis_id`       INT NOT NULL,
            `sira`         INT NOT NULL DEFAULT 0,
            `grup_adi`     VARCHAR(100) NOT NULL DEFAULT '',
            `palet_sayisi` INT NOT NULL DEFAULT 0,
            `kasa_adedi`   INT NOT NULL DEFAULT 0,
            FOREIGN KEY (`fis_id`) REFERENCES `kantar_fisleri`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 3) kantar_fisleri yeni kolonlar
        $kf_cols = $pdo->query("SHOW COLUMNS FROM `kantar_fisleri`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('aciklama2',    $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `aciklama2`    TEXT");
        if (!in_array('palet_sayisi', $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `palet_sayisi` INT NOT NULL DEFAULT 0");
        if (!in_array('kasa_cinsi',   $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `kasa_cinsi`   VARCHAR(200) NOT NULL DEFAULT ''");
        if (!in_array('kasa_sayisi',  $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `kasa_sayisi`  INT NOT NULL DEFAULT 0");
        if (!in_array('palet_cinsi',  $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `palet_cinsi`  VARCHAR(200) NOT NULL DEFAULT ''");
        if (!in_array('foto_data',    $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `foto_data`    MEDIUMTEXT NULL DEFAULT NULL");
        // depo + parti_no: stok eşleştirme için
        if (!in_array('depo',     $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `depo`     VARCHAR(150) NOT NULL DEFAULT ''");
        if (!in_array('parti_no', $kf_cols)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `parti_no` VARCHAR(80)  NOT NULL DEFAULT ''");

        // kantar_gruplar yeni kolonlar (per-grup dara) — ayrı try/catch: üst catch'e düşmesini engeller
        try {
            $kg_cols = $pdo->query("SHOW COLUMNS FROM `kantar_gruplar`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('kasa_dara_kg',  $kg_cols)) $pdo->exec("ALTER TABLE `kantar_gruplar` ADD COLUMN `kasa_dara_kg`  DECIMAL(10,3) NOT NULL DEFAULT 0");
            if (!in_array('palet_dara_kg', $kg_cols)) $pdo->exec("ALTER TABLE `kantar_gruplar` ADD COLUMN `palet_dara_kg` DECIMAL(10,3) NOT NULL DEFAULT 0");
            if (!in_array('brut_kg',       $kg_cols)) $pdo->exec("ALTER TABLE `kantar_gruplar` ADD COLUMN `brut_kg`       DECIMAL(12,3) NOT NULL DEFAULT 0");
        } catch (PDOException $e) {}

        // loading_pallets.islendi — palet başına işlendi işareti
        try {
            $lp_cols = $pdo->query("SHOW COLUMNS FROM `loading_pallets`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('islendi', $lp_cols)) {
                $pdo->exec("ALTER TABLE `loading_pallets` ADD COLUMN `islendi` TINYINT(1) NOT NULL DEFAULT 0");
            }
        } catch (PDOException $e) {}

        // kantar_kasa_palet_satir — çok-tip kasa/palet desteği
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `kantar_kasa_palet_satir` (
                `id`            INT AUTO_INCREMENT PRIMARY KEY,
                `fis_id`        INT NOT NULL,
                `tip`           VARCHAR(10) NOT NULL DEFAULT 'kasa',
                `cinsi`         VARCHAR(150) NOT NULL DEFAULT '',
                `sayisi`        INT NOT NULL DEFAULT 0,
                `birim_dara_kg` DECIMAL(10,3) NOT NULL DEFAULT 0,
                INDEX `idx_kps_fis` (`fis_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (PDOException $e) {}
        try {
            $kf_cols2 = $pdo->query("SHOW COLUMNS FROM `kantar_fisleri`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('kasa_dara_total',  $kf_cols2)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `kasa_dara_total`  DECIMAL(12,3) NOT NULL DEFAULT 0");
            if (!in_array('palet_dara_total', $kf_cols2)) $pdo->exec("ALTER TABLE `kantar_fisleri` ADD COLUMN `palet_dara_total` DECIMAL(12,3) NOT NULL DEFAULT 0");
        } catch (PDOException $e) {}

        // 4) Depo/Ürün tanımlarını normalize et + loading_pallets.depo normalize
        try {
            $norm = function(string $s): string {
                return preg_replace('/\s+/', '', strtolower(strtr($s,
                    ['İ'=>'i','Ş'=>'s','Ç'=>'c','Ğ'=>'g','Ü'=>'u','Ö'=>'o','ı'=>'i','ş'=>'s','ç'=>'c','ğ'=>'g','ü'=>'u','ö'=>'o']
                )));
            };
            foreach ($pdo->query("SELECT id, name FROM material_definitions WHERE type='depo'")->fetchAll() as $dr) {
                if ($norm($dr['name']) === 'cihat') {
                    $pdo->prepare("UPDATE material_definitions SET name='Karaman Cihat' WHERE id=?")->execute([$dr['id']]);
                }
            }
            // Remove exact duplicates keeping first
            $depo_rows = $pdo->query("SELECT id, name FROM material_definitions WHERE type='depo' ORDER BY id")->fetchAll();
            $seen = [];
            foreach ($depo_rows as $dr) {
                $k = $norm($dr['name']);
                if (isset($seen[$k])) {
                    try { $pdo->prepare("DELETE FROM material_definitions WHERE id=?")->execute([$dr['id']]); } catch(Exception $e2) {}
                } else { $seen[$k] = true; }
            }
            foreach ($pdo->query("SELECT id, name FROM material_definitions WHERE type='urun'")->fetchAll() as $ur) {
                if ($norm($ur['name']) === 'kayisi') {
                    $pdo->prepare("UPDATE material_definitions SET name='Kayısı' WHERE id=?")->execute([$ur['id']]);
                }
            }
            $urun_rows = $pdo->query("SELECT id, name FROM material_definitions WHERE type='urun' ORDER BY id")->fetchAll();
            $seen2 = [];
            foreach ($urun_rows as $ur) {
                $k = $norm($ur['name']);
                if (isset($seen2[$k])) {
                    try { $pdo->prepare("DELETE FROM material_definitions WHERE id=?")->execute([$ur['id']]); } catch(Exception $e2) {}
                } else { $seen2[$k] = true; }
            }
            // loading_pallets.depo normalize (Cihat / CİHAT → Karaman Cihat)
            foreach (['Cihat','CİHAT','CIHAT','cihat','cİhat'] as $old_depo) {
                $pdo->prepare("UPDATE loading_pallets SET depo='Karaman Cihat' WHERE depo=?")->execute([$old_depo]);
            }
        } catch(PDOException $e) {}

        // 5) dev_notes tablosu
        $pdo->exec("CREATE TABLE IF NOT EXISTS `dev_notes` (
            `id`         INT AUTO_INCREMENT PRIMARY KEY,
            `page_url`   VARCHAR(255) NOT NULL DEFAULT '',
            `page_name`  VARCHAR(100) NOT NULL DEFAULT '',
            `note`       TEXT NOT NULL,
            `done`       TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 6) Stok sorgu indeksleri (idempotent)
        try {
            $idx_checks = [
                ['kantar_fisleri', 'idx_kf_firma',      "ALTER TABLE `kantar_fisleri` ADD INDEX `idx_kf_firma`      (`firma_adi`)"],
                ['kantar_fisleri', 'idx_kf_malin',      "ALTER TABLE `kantar_fisleri` ADD INDEX `idx_kf_malin`      (`malin_cinsi`(100))"],
                ['kantar_fisleri', 'idx_kf_tarih',      "ALTER TABLE `kantar_fisleri` ADD INDEX `idx_kf_tarih`      (`giris_tarih`)"],
                ['kantar_fisleri', 'idx_kf_depo',       "ALTER TABLE `kantar_fisleri` ADD INDEX `idx_kf_depo`       (`depo`(80))"],
                ['kantar_fisleri', 'idx_kf_parti_no',   "ALTER TABLE `kantar_fisleri` ADD INDEX `idx_kf_parti_no`   (`parti_no`(40))"],
                ['loading_records','idx_lr_type',       "ALTER TABLE `loading_records` ADD INDEX `idx_lr_type`       (`type`)"],
                ['loading_pallets','idx_lp_depo',       "ALTER TABLE `loading_pallets` ADD INDEX `idx_lp_depo`       (`depo`(80))"],
                ['loading_pallets','idx_lp_urun_cinsi', "ALTER TABLE `loading_pallets` ADD INDEX `idx_lp_urun_cinsi` (`urun_cinsi`(80))"],
            ];
            foreach ($idx_checks as [$tbl, $key, $alter]) {
                $st = $pdo->prepare("SHOW INDEX FROM `$tbl` WHERE Key_name = ?");
                $st->execute([$key]);
                if ($st->rowCount() === 0) {
                    try { $pdo->exec($alter); } catch (PDOException $ie) {}
                }
            }
        } catch (PDOException $e) {}

        // 7) Hesap modülü tabloları
        $pdo->exec("CREATE TABLE IF NOT EXISTS `account_transactions` (
            `id`                     INT AUTO_INCREMENT PRIMARY KEY,
            `user_id`                INT NULL,
            `created_by`             INT NULL,
            `transaction_date`       DATE NOT NULL,
            `transaction_time`       TIME NOT NULL DEFAULT '00:00:00',
            `type`                   ENUM('gelir','gider','havale','nakit') NOT NULL,
            `category`               VARCHAR(100) NOT NULL DEFAULT '',
            `amount`                 DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `currency`               VARCHAR(5) NOT NULL DEFAULT 'TRY',
            `payment_method`         VARCHAR(30) NOT NULL DEFAULT 'nakit',
            `person_company`         VARCHAR(200) NOT NULL DEFAULT '',
            `description`            TEXT NULL,
            `document_no`            VARCHAR(100) NOT NULL DEFAULT '',
            `has_invoice`            TINYINT(1) NOT NULL DEFAULT 0,
            `is_for_company`         TINYINT(1) NOT NULL DEFAULT 1,
            `is_given_to_accountant` TINYINT(1) NOT NULL DEFAULT 0,
            `status`                 VARCHAR(20) NOT NULL DEFAULT 'submitted',
            `submitted_at`           DATETIME NULL,
            `reviewed_by`            INT NULL,
            `reviewed_at`            DATETIME NULL,
            `review_note`            VARCHAR(500) NOT NULL DEFAULT '',
            `paid_at`                DATETIME NULL,
            `depo`                   VARCHAR(150) NOT NULL DEFAULT '',
            `notes`                  TEXT NULL,
            `has_files`              TINYINT(1) NOT NULL DEFAULT 0,
            `created_at`             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`             TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_date` (`transaction_date`),
            INDEX `idx_type` (`type`),
            INDEX `idx_accountant` (`is_given_to_accountant`),
            INDEX `idx_at_user` (`user_id`),
            INDEX `idx_at_status` (`status`),
            INDEX `idx_at_depo` (`depo`(80))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `account_files` (
            `id`             INT AUTO_INCREMENT PRIMARY KEY,
            `transaction_id` INT NOT NULL,
            `file_name`      VARCHAR(255) NOT NULL,
            `original_name`  VARCHAR(255) NOT NULL DEFAULT '',
            `file_type`      VARCHAR(50) NOT NULL DEFAULT '',
            `file_size`      INT NOT NULL DEFAULT 0,
            `uploaded_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_tid` (`transaction_id`),
            CONSTRAINT `fk_af_tid` FOREIGN KEY (`transaction_id`)
                REFERENCES `account_transactions`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 8) Malzeme stok hareketleri
        $pdo->exec("CREATE TABLE IF NOT EXISTS `material_stock_movements` (
            `id`               INT AUTO_INCREMENT PRIMARY KEY,
            `movement_date`    DATE NOT NULL,
            `movement_type`    ENUM('giris','sevk','kullanim','duzeltme') NOT NULL DEFAULT 'giris',
            `material_id`      INT NULL,
            `material_name`    VARCHAR(200) NOT NULL DEFAULT '',
            `material_type`    VARCHAR(50)  NOT NULL DEFAULT '',
            `depo`             VARCHAR(150) NOT NULL DEFAULT '',
            `quantity`         DECIMAL(12,3) NOT NULL DEFAULT 0,
            `unit`             VARCHAR(20)  NOT NULL DEFAULT 'adet',
            `unit_dara_kg`     DECIMAL(10,3) NOT NULL DEFAULT 0,
            `total_dara_kg`    DECIMAL(12,3) NOT NULL DEFAULT 0,
            `source_type`      VARCHAR(30)  NOT NULL DEFAULT '',
            `source_id`        INT NULL,
            `source_detail_id` INT NULL,
            `belge_no`         VARCHAR(100) NOT NULL DEFAULT '',
            `firma`            VARCHAR(200) NOT NULL DEFAULT '',
            `note`             TEXT NULL,
            `created_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`       TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_msm_date`    (`movement_date`),
            INDEX `idx_msm_type`    (`movement_type`),
            INDEX `idx_msm_mat`     (`material_id`),
            INDEX `idx_msm_matname` (`material_name`(100)),
            INDEX `idx_msm_mattype` (`material_type`(30)),
            INDEX `idx_msm_depo`    (`depo`(80)),
            INDEX `idx_msm_source`  (`source_type`, `source_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // 9) Stok sayım tablosu
        $pdo->exec("CREATE TABLE IF NOT EXISTS `stock_counts` (
            `id`         INT AUTO_INCREMENT PRIMARY KEY,
            `count_date` DATE NOT NULL,
            `firma`      VARCHAR(150) NOT NULL DEFAULT '',
            `urun`       VARCHAR(150) NOT NULL DEFAULT '',
            `depo`       VARCHAR(150) NOT NULL DEFAULT '',
            `parti_no`   VARCHAR(80)  NOT NULL DEFAULT '',
            `system_kg`  DECIMAL(12,3) NOT NULL DEFAULT 0,
            `counted_kg` DECIMAL(12,3) NOT NULL DEFAULT 0,
            `diff_kg`    DECIMAL(12,3) NOT NULL DEFAULT 0,
            `note`       TEXT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_sc_date`    (`count_date`),
            INDEX `idx_sc_firma`   (`firma`(80)),
            INDEX `idx_sc_urun`    (`urun`(80)),
            INDEX `idx_sc_depo`    (`depo`(80)),
            INDEX `idx_sc_parti`   (`parti_no`(40))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // 10) Auth tabloları: users + user_sessions
        $pdo->exec("CREATE TABLE IF NOT EXISTS `users` (
            `id`            INT AUTO_INCREMENT PRIMARY KEY,
            `username`      VARCHAR(60)  NOT NULL,
            `email`         VARCHAR(120) NULL DEFAULT NULL,
            `password_hash` VARCHAR(255) NOT NULL,
            `display_name`  VARCHAR(100) NOT NULL DEFAULT '',
            `is_active`     TINYINT(1)  NOT NULL DEFAULT 1,
            `created_at`    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`    DATETIME    NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            `last_login_at` DATETIME    NULL DEFAULT NULL,
            UNIQUE KEY `uq_users_username` (`username`),
            INDEX `idx_users_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `user_sessions` (
            `token`        CHAR(64)     NOT NULL,
            `user_id`      INT          NOT NULL,
            `ip`           VARCHAR(45)  NOT NULL DEFAULT '',
            `user_agent`   VARCHAR(500) NOT NULL DEFAULT '',
            `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `expires_at`   DATETIME     NOT NULL,
            `last_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`token`),
            INDEX `idx_us_user_id` (`user_id`),
            INDEX `idx_us_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // 11) Rol tabloları + yetki seed + admin garantisi
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `roles` (
                `id`         INT AUTO_INCREMENT PRIMARY KEY,
                `slug`       VARCHAR(40) NOT NULL,
                `label`      VARCHAR(80) NOT NULL DEFAULT '',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_roles_slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS `role_permissions` (
                `role_id`    INT NOT NULL,
                `permission` VARCHAR(80) NOT NULL,
                PRIMARY KEY (`role_id`, `permission`),
                INDEX `idx_rp_perm` (`permission`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS `user_roles` (
                `user_id`    INT NOT NULL,
                `role_id`    INT NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`, `role_id`),
                INDEX `idx_ur_role` (`role_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Rol seed (idempotent)
            $ins_r = $pdo->prepare("INSERT IGNORE INTO `roles` (slug, label) VALUES (?, ?)");
            foreach ([
                ['admin',    'Sistem Yöneticisi'],
                ['operator', 'Operatör'],
                ['viewer',   'Görüntüleyici'],
                ['muhasebe', 'Muhasebe'],
                // Sprint PDKS-01: personel/puantaj sorumlusu. Yalnız attendance.*
                // yetkileri alır; operasyon (records/kantar/stok) yetkisi YOKTUR.
                ['ik',       'İnsan Kaynakları'],
            ] as [$rs, $rl]) { $ins_r->execute([$rs, $rl]); }

            // Rol ID haritası
            $rids = $pdo->query("SELECT slug, id FROM `roles`")->fetchAll(PDO::FETCH_KEY_PAIR);

            // Yetki tanımları
            // PDKS (Personel Devam Kontrol) yetkileri — Sprint PDKS-01, Faz 1.
            // Katalog ŞİMDİ seed edilir; modül arayüzü Faz 1B/2'de gelir. Yetkiler
            // yalnız admin + yeni 'ik' rolüne verilir (en az yetki). 'attendance.scan'
            // Faz 2'nin API ucu içindir ve 'guvenlik' rolü Faz 2'de açılacaktır —
            // şimdiden rol açmak, kullanılmayan bir giriş hesabı yaratmak olurdu.
            // Sprint Günlük-İşçi-01, Faz 1: çavuş/işçi-kart-havuzu yönetimi.
            // Kasıtlı olarak yalnız İKİ yetki (kullanıcının açık talimatı:
            // "do not over-fragment permissions") — daha ince kırılım Faz 2'nin
            // gerçek ihtiyacı ortaya çıkınca eklenir.
            // Sprint Günlük-İşçi-02, Faz 2: seri Giriş/Çıkış taraması — TEK yeni
            // yetki (attendance.daily_scan). Hakediş/ödeme yetkisi YOK — o
            // kapsam dışı (kullanıcının açık talimatı).
            // Sprint Günlük-İşçi-04, Faz 3: günlük puantaj RAPORLARI — TEK yeni
            // yetki (attendance.daily_reports). Taramayı yapan operator/güvenlik
            // BUNU almaz (görev talimatı: "Do NOT automatically give full
            // historical reporting" — bkz. 'operator' rol listesi, bilerek
            // dokunulmadı) — yalnız admin + ik + muhasebe.
            // Sprint Günlük-İşçi-05, Faz 4: hakediş — İKİ yeni yetki:
            // attendance.foreman_rates (ticari günlük ücret yönetimi) ve
            // attendance.entitlements (hakediş görüntüleme/hesaplama).
            // pdks_hakedis_can() KESİNLEŞTİRMEYİ bu İKİSİNİN KESİŞİMİNE bağlar
            // (bkz. config/pdks_hakedis.php) — bu yüzden 'ik' rolü yalnız
            // attendance.entitlements alır (attendance.foreman_rates ALMAZ):
            // hakedişi GÖREBİLİR/taslak hesaplayabilir ama KESİNLEŞTİREMEZ ve
            // ticari oranları YÖNETEMEZ (görev talimatı: "ik... should NOT
            // automatically manage commercial rates"). operator/güvenlik
            // İKİSİNİ de ALMAZ — tarama ekranında fiyat/hakediş GÖSTERİLMEZ
            // (görev talimatı: "Do not expose prices or hakediş amounts on
            // the security scanning screen.").
            // Sprint Günlük-İşçi-06, Faz 5: cari hesap/ödeme — İKİ yeni yetki:
            // attendance.foreman_accounts (bakiye/ekstre GÖRÜNTÜLEME) ve
            // attendance.foreman_payments (ödeme KAYDI/İPTALİ). 'ik' BİLEREK
            // İKİSİNİ de ALMAZ — görev talimatı yalnız "ik: NO payment
            // management by default" diyor, hesap görüntülemeyi AÇIKÇA
            // İSTEMİYOR; belirsizlikte EN AZ yetki verilir (Faz 4'teki
            // "ik attendance.foreman_rates almaz" kararıyla AYNI temkinli
            // ilke). operator İKİSİNİ de ALMAZ (aynı gerekçe — fiyat/hakediş
            // GİBİ bakiye/ödeme de tarama ekranında GÖSTERİLMEZ).
            $pdks_p = ['attendance.read','attendance.scan','attendance.manual','attendance.correct',
                       'attendance.report','attendance.employees','attendance.cards',
                       'attendance.devices','attendance.admin',
                       'attendance.foremen','attendance.worker_cards','attendance.daily_scan',
                       'attendance.daily_reports','attendance.foreman_rates','attendance.entitlements',
                       'attendance.foreman_accounts','attendance.foreman_payments',
                       'attendance.management_reports'];
            $all_p = array_merge(['dashboard.read','records.read','records.write','records.delete','records.lock','records.unlock','kantar.read','kantar.write','kantar.delete','stok.read','stok.write','defs.read','defs.write','defs.admin','reports.read','reports.export','users.read','users.write','users.admin','beyan.read','beyan.write','beyan.delete','beyan.yukleme_bildir','beyan.yukleme_sil','maliyet.read','maliyet.write','maliyet.delete','maliyet.unlock','maliyet.admin','hesap.read','hesap.write','hesap.delete','hesap.approve','hesap.pay','hesap.admin','mail.read','mail.reply','mail.send','mail.admin','siparis.read','siparis.write','siparis.delete','siparis.match','uretim.read','uretim.write','uretim.delete','hizli_maliyet.read','hizli_maliyet.write','hizli_maliyet.delete'], $pdks_p);
            $rp_map = [
                'admin'    => $all_p,
                // Sprint Günlük-İşçi-03 düzeltmesi #2 (kullanıcının açık
                // talimatı): attendance.daily_scan admin+ik'te KALMAMALI —
                // depoda taramayı asıl yapacak GÜVENLİK/operasyon personeli
                // 'operator' rolündedir. Repoda AYRI bir 'guvenlik' rolü
                // YOK (yalnız config/pdks.php'nin eski bir yorumunda Faz 2
                // TODO'su olarak anılıyordu, HİÇ oluşturulmadı) — kullanıcı
                // "yoksa sessizce icat etme" dedi, bu yüzden YENİ bir rol
                // AÇILMADI; en yakın MEVCUT operasyonel rol olan 'operator'a
                // YALNIZ bu tek izin eklendi. Çavuş/kart YÖNETİMİ
                // (attendance.foremen/worker_cards) veya muhasebe/admin
                // izinleri BİLEREK verilmedi — güvenlik yalnız taramayı
                // yapabilmeli.
                'operator' => ['dashboard.read','records.read','records.write','records.lock','kantar.read','kantar.write','stok.read','stok.write','defs.read','reports.read','reports.export','beyan.read','beyan.write','maliyet.read','maliyet.write','hesap.read','hesap.write','attendance.daily_scan','siparis.read','siparis.write','siparis.match'],
                'viewer'   => ['dashboard.read','records.read','kantar.read','stok.read','defs.read','reports.read','beyan.read','hesap.read','siparis.read'],
                // Muhasebe rolü Hesap modülünün asıl kullanıcısı: kendi sayfasına
                // girebilmesi için hesap.write + onay/ödeme yetkileri şart.
                'muhasebe' => ['dashboard.read','records.read','stok.read','reports.read','reports.export','beyan.read','maliyet.read','maliyet.write','hesap.read','hesap.write','hesap.approve','hesap.pay','siparis.read','attendance.daily_reports','attendance.foreman_rates','attendance.entitlements','attendance.foreman_accounts','attendance.foreman_payments','attendance.management_reports'],
                // PDKS: personel kartoteksi ve kart zimmetini yöneten rol.
                // attendance.scan BİLEREK YOK — o yalnız kapı cihazının yetkisidir
                // ve Faz 2'de 'guvenlik' rolüne verilecektir.
                // Faz 6 (kullanıcının açık talimatı: "ik = YES if operational
                // reporting is appropriate"): attendance.management_reports
                // EKLENDİ — 'ik' Yönetim Raporları SAYFASINI açabilir, ama
                // attendance.foreman_accounts HÂLÂ ALMADIĞI (Faz 5'in "ik: NO
                // payment management by default" kararı, değişmedi) için
                // sayfanın finansal BÖLÜMLERİ (hakediş/ödeme/bakiye/cari
                // sıralaması) kendisine GÖRÜNMEZ — bkz. raporlar.php'nin
                // bölüm-seviyesi pdks_rapor_can('financial') kapısı.
                'ik'       => ['dashboard.read','attendance.read','attendance.manual','attendance.correct',
                               'attendance.report','attendance.employees','attendance.cards',
                               'attendance.foremen','attendance.worker_cards','attendance.daily_scan',
                               'attendance.daily_reports','attendance.entitlements','attendance.management_reports'],
            ];
            // ⚠ Seed YALNIZ yetkisi HİÇ OLMAYAN role uygulanır (ilk kurulum ya da
            // yarım kalmış migrasyon). Bu blok HER istekte çalışır (dosyanın
            // başındaki IIFE); koşulsuz INSERT IGNORE, roles.php'den kaldırılan
            // bir yetkiyi bir sonraki sayfa açılışında SESSİZCE geri yazıyordu —
            // yani sistem rollerinin yetkisi hiç düzenlenemiyordu. Yetki kaynağı
            // artık roles.php'dir; burası yalnız boş rolü tohumlar.
            // SONUÇ: ileride seed listesine YENİ bir yetki eklersen mevcut
            // kurulumlardaki rollere KENDİLİĞİNDEN inmez — roles.php'den elle ver.
            $ins_p  = $pdo->prepare("INSERT IGNORE INTO `role_permissions` (role_id, permission) VALUES (?, ?)");
            $st_rpc = $pdo->prepare("SELECT COUNT(*) FROM `role_permissions` WHERE role_id = ?");
            foreach ($rp_map as $slug => $perms) {
                $rid = (int)($rids[$slug] ?? 0);
                if (!$rid) continue;
                $st_rpc->execute([$rid]);
                if ((int)$st_rpc->fetchColumn() > 0) continue;   // admin düzenlemesi korunur
                foreach ($perms as $p) { $ins_p->execute([$rid, $p]); }
            }

            // Admin garantisi: hiç admin rolü atanmamışsa ilk aktif kullanıcıya ver
            $admin_rid = (int)($rids['admin'] ?? 0);
            if ($admin_rid > 0) {
                $st_ha = $pdo->prepare("SELECT COUNT(*) FROM `user_roles` WHERE role_id = ?");
                $st_ha->execute([$admin_rid]);
                if ((int)$st_ha->fetchColumn() === 0) {
                    $fu = $pdo->query("SELECT id FROM `users` WHERE is_active=1 ORDER BY id ASC LIMIT 1")->fetchColumn();
                    if ($fu) {
                        $pdo->prepare("INSERT IGNORE INTO `user_roles` (user_id, role_id) VALUES (?, ?)")
                            ->execute([(int)$fu, $admin_rid]);
                    }
                }
            }
        } catch (PDOException $e) {}

        // 11b) Depo sorumluluğu — user_depolar (kullanıcı → depo ataması)
        // Yeni tablo; mevcut veriye dokunmaz. Atama YOKSA kullanıcı kısıtsızdır (her şeyi görür).
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `user_depolar` (
                `user_id`    INT NOT NULL,
                `depo`       VARCHAR(100) NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`, `depo`),
                INDEX `idx_ud_user` (`user_id`),
                INDEX `idx_ud_depo` (`depo`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (PDOException $e) { error_log('[migration user_depolar] ' . $e->getMessage()); }

        // 12) Audit log tablosu
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `audit_log` (
                `id`         BIGINT AUTO_INCREMENT PRIMARY KEY,
                `user_id`    INT NULL,
                `action`     VARCHAR(40) NOT NULL,
                `module`     VARCHAR(40) NOT NULL,
                `record_id`  INT NULL,
                `old_values` LONGTEXT NULL,
                `new_values` LONGTEXT NULL,
                `ip`         VARCHAR(45) NULL,
                `user_agent` VARCHAR(255) NULL,
                `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                INDEX `idx_al_uid`     (`user_id`),
                INDEX `idx_al_mod_rid` (`module`, `record_id`),
                INDEX `idx_al_action`  (`action`),
                INDEX `idx_al_ts`      (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (PDOException $e) {}

        // 13) Kayıt kilitleme kolonları
        try {
            $lr_cols = $pdo->query("SHOW COLUMNS FROM `loading_records`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('locked_at',       $lr_cols)) $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `locked_at`       DATETIME NULL DEFAULT NULL");
            if (!in_array('locked_by',       $lr_cols)) $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `locked_by`       INT NULL DEFAULT NULL");
            if (!in_array('unlocked_at',     $lr_cols)) $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `unlocked_at`     DATETIME NULL DEFAULT NULL");
            if (!in_array('unlocked_by',     $lr_cols)) $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `unlocked_by`     INT NULL DEFAULT NULL");
            if (!in_array('revision_reason', $lr_cols)) $pdo->exec("ALTER TABLE `loading_records` ADD COLUMN `revision_reason` TEXT NULL DEFAULT NULL");
            $st_idx = $pdo->prepare("SHOW INDEX FROM `loading_records` WHERE Key_name = 'idx_lr_locked'");
            $st_idx->execute();
            if ($st_idx->rowCount() === 0) {
                try { $pdo->exec("ALTER TABLE `loading_records` ADD INDEX `idx_lr_locked` (`locked_at`)"); } catch (PDOException $ie) {}
            }
        } catch (PDOException $e) {}

        // Sprint Beyan-01: customs_declarations tablosu (idempotent)
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `customs_declarations` (
                `id`                 INT AUTO_INCREMENT PRIMARY KEY,
                `raw_text`           LONGTEXT NULL,
                `unmatched_text`     LONGTEXT NULL,
                `declaration_title`  VARCHAR(100) NULL,
                `company_name`       VARCHAR(255) NULL,
                `company_address`    TEXT NULL,
                `transport_type`     VARCHAR(100) NULL,
                `line_type`          VARCHAR(100) NULL,
                `party_no`           VARCHAR(100) NULL,
                `pallet_count`       INT NULL,
                `product_name`       VARCHAR(150) NULL,
                `product_variety`    VARCHAR(150) NULL,
                `gross_kg`           DECIMAL(12,3) NULL,
                `net_kg`             DECIMAL(12,3) NULL,
                `crate_count`        INT NULL,
                `crate_type`         VARCHAR(100) NULL,
                `exit_depot`         VARCHAR(150) NULL,
                `contact_person`     VARCHAR(150) NULL,
                `buyer_name`         VARCHAR(150) NULL,
                `brand`              VARCHAR(50) NULL,
                `status`             VARCHAR(50) NOT NULL DEFAULT 'beyan_acildi',
                `analysis_note`      TEXT NULL,
                `sample_taken_at`    DATETIME NULL,
                `analysis_result_at` DATETIME NULL,
                `loading_record_id`  INT NULL,
                `created_by`         INT NULL,
                `updated_by`         INT NULL,
                `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`         DATETIME NULL,
                `deleted_at`         DATETIME NULL,
                INDEX `idx_cd_status`  (`status`),
                INDEX `idx_cd_created` (`created_at`),
                INDEX `idx_cd_party`   (`party_no`),
                INDEX `idx_cd_buyer`   (`buyer_name`(80)),
                INDEX `idx_cd_product` (`product_name`(80)),
                INDEX `idx_cd_depot`   (`exit_depot`(80)),
                INDEX `idx_cd_deleted` (`deleted_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            error_log('[Beyan-01 MIGRATION] customs_declarations: ' . $e->getMessage());
        }

        // Sprint Beyan-Bildirim-01: Beyan ↔ Hal Kayıt (HKS) köprüsü (idempotent)
        // Mevcut tabloya TEK dokunuş: iki nullable kolon. hks_* tablolarına
        // (halkayit modülünün kendi şeması) HİÇ dokunulmaz.
        try {
            $cd_cols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM `customs_declarations`") as $c) $cd_cols[] = $c['Field'];

            // Araç plakası: HKS bildiriminin zorunlu alanı (plaka VEYA belge no).
            // Beyan bunu hiç taşımıyordu; "Bildirim Yap" butonunun kapısı budur.
            if (!in_array('vehicle_plate', $cd_cols, true)) {
                $pdo->exec("ALTER TABLE `customs_declarations`
                            ADD COLUMN `vehicle_plate` VARCHAR(30) NULL DEFAULT NULL AFTER `transport_type`");
            }
            // Liste ekranındaki rozet için DENORMALİZE durum. Tek doğruluk
            // kaynağı `beyan_hks_bildirim` tablosudur; bu kolon yalnız kopyadır
            // (beyan_hks_durum_tazele() yazar).
            if (!in_array('hks_durum', $cd_cols, true)) {
                $pdo->exec("ALTER TABLE `customs_declarations`
                            ADD COLUMN `hks_durum` VARCHAR(20) NULL DEFAULT NULL");
            }

            // Serbest NOT (v332, sahip GO verdi): formun altındaki "Not" alanı.
            // Tek nullable TEXT kolon — mevcut veriye dokunmaz.
            if (!in_array('note', $cd_cols, true)) {
                $pdo->exec("ALTER TABLE `customs_declarations` ADD COLUMN `note` TEXT NULL DEFAULT NULL");
            }

            // v343 (sahip GO verdi): Çekici plaka + serbest gönderici firma adı. Yalnız nullable ADD COLUMN.
            foreach (['tractor_plate' => 'VARCHAR(20)', 'sender_company_name' => 'VARCHAR(150)'] as $_sc => $_st) {
                if (!in_array($_sc, $cd_cols, true)) {
                    $pdo->exec("ALTER TABLE `customs_declarations` ADD COLUMN `$_sc` $_st NULL DEFAULT NULL");
                }
            }

            // v356 (sahip GO verdi): Şoför adı + telefonu. Yalnız nullable ADD COLUMN.
            foreach (['driver_name' => 'VARCHAR(150)', 'driver_phone' => 'VARCHAR(40)'] as $_sc => $_st) {
                if (!in_array($_sc, $cd_cols, true)) {
                    $pdo->exec("ALTER TABLE `customs_declarations` ADD COLUMN `$_sc` $_st NULL DEFAULT NULL");
                }
            }

            // NUMUNE (v334, sahip GO verdi): Not'un üstündeki Numune bölümü; WhatsApp metnine girer.
            // Yalnız nullable ADD COLUMN — mevcut veriye dokunmaz.
            foreach (['sample_gross_kg' => 'DECIMAL(12,3)', 'sample_net_kg' => 'DECIMAL(12,3)',
                      'sample_crate_type' => 'VARCHAR(100)', 'sample_crate_count' => 'INT'] as $_sc => $_st) {
                if (!in_array($_sc, $cd_cols, true)) {
                    $pdo->exec("ALTER TABLE `customs_declarations` ADD COLUMN `$_sc` $_st NULL DEFAULT NULL");
                }
            }

            // KALICI EŞLEŞTİRME ALANLARI (beyan formunda doldurulur).
            // Bunlar beyanın DEĞİŞMEYEN kimlik bilgileridir: hangi HKS firması,
            // HKS kataloğundaki hangi ürün, hangi ülke. Her bildirimde yeniden
            // seçtirmek yerine beyanla birlikte bir kez girilir; bildirim
            // ekranında yalnız işlem anına ait veri (birim fiyat) kalır.
            foreach ([
                'hks_firma_id' => "VARCHAR(40) NULL DEFAULT NULL",
                'hks_urun_id'  => "VARCHAR(40) NULL DEFAULT NULL",
                'hks_urun_ad'  => "VARCHAR(150) NULL DEFAULT NULL",
                'hks_ulke_id'  => "VARCHAR(40) NULL DEFAULT NULL",
                'hks_ulke_ad'  => "VARCHAR(150) NULL DEFAULT NULL",
            ] as $kol => $tip) {
                if (!in_array($kol, $cd_cols, true)) {
                    $pdo->exec("ALTER TABLE `customs_declarations` ADD COLUMN `$kol` $tip");
                }
            }

            // Bağ tablosu — bir beyanın HKS bildirim geçmişi.
            // Neden tablo (kolon değil): başarısız denemeler (stok yetersiz,
            // Mernis hatası) kaydedilmeli ve iptal sonrası yeni deneme
            // yapılabilmeli. "Her ürün için 1 kez bildirim" kuralı, aktif
            // (taslak|gonderildi) satır varlığı ile kod tarafında uygulanır —
            // UNIQUE index kullanılamaz, çünkü iptal/hata satırları tekrarlanır.
            $pdo->exec("CREATE TABLE IF NOT EXISTS `beyan_hks_bildirim` (
                `id`            INT AUTO_INCREMENT PRIMARY KEY,
                `beyan_id`      INT NOT NULL,
                `hks_firma_id`  VARCHAR(40) NULL,
                `hks_firma_ad`  VARCHAR(200) NULL,
                `taslak_id`     VARCHAR(40) NULL,
                `gonderim_id`   VARCHAR(40) NULL,
                `durum`         VARCHAR(20) NOT NULL DEFAULT 'taslak',
                `urun_id`       VARCHAR(40) NULL,
                `urun_ad`       VARCHAR(150) NULL,
                `ulke_id`       VARCHAR(40) NULL,
                `ulke_ad`       VARCHAR(150) NULL,
                `plaka`         VARCHAR(30) NULL,
                `kg`            DECIMAL(12,3) NULL,
                `fiyat`         DECIMAL(12,4) NULL,
                `hata_metni`    TEXT NULL,
                `created_by`    INT NULL,
                `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`    DATETIME NULL,
                INDEX `idx_bhb_beyan`  (`beyan_id`),
                INDEX `idx_bhb_taslak` (`taslak_id`),
                INDEX `idx_bhb_durum`  (`durum`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Öğrenme tablosu — serbest metin ("KAYISI") ile HKS katalog id'si
            // arasındaki eşleme. Kullanıcı bir kez seçer, sonraki beyanlarda
            // otomatik gelir. KARAR MERCİİ DEĞİLDİR: modal her zaman seçili
            // değeri gösterir ve kullanıcı değiştirebilir.
            $pdo->exec("CREATE TABLE IF NOT EXISTS `hks_eslesme` (
                `id`          INT AUTO_INCREMENT PRIMARY KEY,
                `tip`         VARCHAR(20)  NOT NULL,
                `kaynak_norm` VARCHAR(190) NOT NULL,
                `hks_id`      VARCHAR(40)  NOT NULL,
                `hks_ad`      VARCHAR(200) NULL,
                `kullanim`    INT NOT NULL DEFAULT 1,
                `updated_at`  DATETIME NULL,
                UNIQUE KEY `uq_hks_eslesme` (`tip`, `kaynak_norm`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            error_log('[Beyan-Bildirim-01 MIGRATION] ' . $e->getMessage());
        }

    } catch (PDOException $e) {
        $rapor[] = ['adim' => 'cekirdek_helpers', 'durum' => 'hata', 'mesaj' => $e->getMessage()];
    }
    return $rapor;
}

function _audit_sanitize(array $data): array {
    static $blocked = ['password', 'password_hash', 'token', 'csrf', 'cookie', 'foto_data', 'session', 'asya_session', 'http_cookie'];
    // v455 (yalnız ekleme): PIN/hash/şifre alanları da audit'e girmez
    foreach (array_keys($data) as $__ak) {
        if (in_array(strtolower((string)$__ak), ['pin', 'pin_hash', 'sifre'], true)) unset($data[$__ak]);
    }
    $out = [];
    foreach ($data as $k => $v) {
        if (in_array(strtolower((string)$k), $blocked, true)) continue;
        if (is_string($v) && strlen($v) > 1000) $v = substr($v, 0, 1000) . '…';
        $out[$k] = $v;
    }
    return $out;
}

function audit_log_event(
    string $action,
    string $module,
    ?int $record_id = null,
    ?array $old_values = null,
    ?array $new_values = null,
    ?int $explicit_user_id = null
): void {
    try {
        if ($explicit_user_id !== null) {
            $user_id = $explicit_user_id;
        } else {
            $user    = function_exists('current_user') ? current_user() : null;
            $user_id = $user ? (int)$user['id'] : null;
        }
        $ip       = $_SERVER['REMOTE_ADDR'] ?? null;
        $ua       = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
        $old_json = $old_values !== null ? json_encode(_audit_sanitize($old_values), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $new_json = $new_values !== null ? json_encode(_audit_sanitize($new_values), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        db()->prepare(
            "INSERT INTO audit_log (user_id, action, module, record_id, old_values, new_values, ip, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([$user_id, $action, $module, $record_id, $old_json, $new_json, $ip, $ua]);
    } catch (PDOException $e) {
        error_log('audit_log_event failed: ' . $e->getMessage());
    }
}

// --- Bir kaydın özet toplamlarını çek ---
function record_totals(int $record_id): array {
    $st = db()->prepare("SELECT
            COUNT(*) AS palet_count,
            COALESCE(SUM(kasa_adeti),0) AS toplam_kasa,
            COALESCE(SUM(brut_kg),0)   AS toplam_brut,
            COALESCE(SUM(dara_kg),0)   AS toplam_dara,
            COALESCE(SUM(net_kg),0)    AS toplam_net
        FROM loading_pallets
        WHERE loading_record_id = :id");
    $st->execute([':id' => $record_id]);
    return $st->fetch() ?: [
        'palet_count'  => 0,
        'toplam_kasa'  => 0,
        'toplam_brut'  => 0,
        'toplam_dara'  => 0,
        'toplam_net'   => 0,
    ];
}

// ── Metin Normalleştirme ──────────────────────────────────
// Baş/son boşluk sil, çoklu boşluğu teke düşür, title case uygula.
// Türkçe karakterleri bozmaz; tamamen büyük/küçük yapmaz.
function normalize_text(string $v): string {
    $v = trim($v);
    if ($v === '') return '';
    $v = preg_replace('/\s+/u', ' ', $v);
    return mb_convert_case($v, MB_CASE_TITLE, 'UTF-8');
}

// Turkish-safe title case — avoids U+0307 combining dot that MB_CASE_TITLE produces for İ.
// Correctly handles i→İ and ı→I at word boundaries.
function normalize_text_v2(string $v): string {
    $v = trim($v);
    if ($v === '') return '';
    $v = preg_replace('/\s+/u', ' ', $v);
    $v = str_replace(['I', 'İ'], ['ı', 'i'], $v);
    $v = mb_strtolower($v, 'UTF-8');
    $words = explode(' ', $v);
    $words = array_map(function(string $w): string {
        if ($w === '') return '';
        $first = mb_substr($w, 0, 1, 'UTF-8');
        $rest  = mb_substr($w, 1, null, 'UTF-8');
        if ($first === 'i') return 'İ' . $rest;
        if ($first === 'ı') return 'I' . $rest;
        return mb_strtoupper($first, 'UTF-8') . $rest;
    }, $words);
    return implode(' ', $words);
}

// ── Türkçe Büyük Harf ────────────────────────────────────
// i→İ ve ı→I dahil tüm Türkçe karakterleri doğru büyütür.
// Boşlukları normalize eder; null → '' döner.
function tr_upper(?string $value): string
{
    if ($value === null) return '';
    $value = trim($value);
    if ($value === '') return '';
    $value = preg_replace('/\s+/u', ' ', $value);
    $value = str_replace(['i', 'ı'], ['İ', 'I'], $value);
    return mb_strtoupper($value, 'UTF-8');
}

// ── Depo Rengi (Sprint Depo-02) ───────────────────────────
// Her depoya görsel bir renk atanır: admin definitions.php'den elle
// seçebilir (material_definitions.color); seçilmemişse isimden türetilen
// sabit bir palet rengi kullanılır (aynı depo her zaman aynı rengi alır).
function depot_color_palette(): array {
    return ['#2563eb', '#dc2626', '#16a34a', '#d97706', '#7c3aed', '#0891b2',
            '#db2777', '#65a30d', '#ea580c', '#0d9488', '#4f46e5', '#be123c'];
}

function depot_color(string $name): string {
    static $cache = [];
    if (isset($cache[$name])) return $cache[$name];
    $stored = null;
    if (function_exists('depo_gecis_aktif') && depo_gecis_aktif(db())) {
        $stored = depo_renk(db(), $name);   // v574: yeni sistem — renk `depolar.renk`
    } else try {
        $st = db()->prepare("SELECT color FROM material_definitions WHERE type='depo' AND name = ? LIMIT 1");
        $st->execute([$name]);
        $stored = $st->fetchColumn() ?: null;
    } catch (Throwable $e) { /* kolon henüz yoksa — otomatik palete düş */ }

    if (is_string($stored) && preg_match('/^#[0-9a-fA-F]{6}$/', $stored)) {
        return $cache[$name] = $stored;
    }
    $palette = depot_color_palette();
    $idx = crc32($name) % count($palette);
    return $cache[$name] = $palette[$idx];
}

// Verilen hex rengin üzerine beyaz mı koyu mu yazı okunur? (WCAG basit luminans)
function color_readable_text(string $hex): string {
    $hex = ltrim($hex, '#');
    if (strlen($hex) !== 6) return '#ffffff';
    $r = hexdec(substr($hex, 0, 2)); $g = hexdec(substr($hex, 2, 2)); $b = hexdec(substr($hex, 4, 2));
    $lum = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
    return $lum > 0.6 ? '#111827' : '#ffffff';
}

// Hex rengi "r, g, b" formatına çevirir — CSS rgba(var(--x), alpha) kalıbı için.
// color-mix() gibi yeni CSS fonksiyonlarına gerek kalmadan eski tarayıcılarda da çalışır.
function color_rgb_triplet(string $hex): string {
    $hex = ltrim($hex, '#');
    if (strlen($hex) !== 6) return '29,108,240';
    return hexdec(substr($hex, 0, 2)) . ',' . hexdec(substr($hex, 2, 2)) . ',' . hexdec(substr($hex, 4, 2));
}

function normalize_firma(string $v): string { return tr_upper($v); }
function normalize_urun(string $v): string  { return tr_upper($v); }
function normalize_depo(string $v): string  { return tr_upper($v); }

// ── Depo adı → veri yayma / eşitleme ─────────────────────
// Depo tanımı adı değişince (veya yalnızca büyük/küçük harf farkı oluşunca)
// tüm depo kolonlarını canonical (tanımdaki) yazıma çeker. TR-duyarsız eşleşme
// PHP tarafında yapılır — MySQL collation belirsizliğine takılmaz.
// $old boş verilirse yalnız casing eşitlemesi yapar; doluysa gerçek A→B rename.
// Dönen: güncellenen toplam satır sayısı.
function sync_depot_name_in_data(string $canonical, string $old = ''): int {
    $canon = trim($canonical);
    if ($canon === '') return 0;
    $fold = function (string $s): string {
        $s = strtr($s, ['İ'=>'i','I'=>'i','Ş'=>'s','Ğ'=>'g','Ü'=>'u','Ö'=>'o','Ç'=>'c',
                        'ı'=>'i','ş'=>'s','ğ'=>'g','ü'=>'u','ö'=>'o','ç'=>'c']);
        return mb_strtolower(trim($s), 'UTF-8');
    };
    // Hangi eski yazımlar canonical'a çekilecek? casing varyantları + (varsa) eski ad
    $targets = [$fold($canon)];
    if ($old !== '') $targets[] = $fold($old);

    $pdo = db();
    $cols = [
        ['loading_pallets',          'depo'],
        ['kantar_fisleri',           'depo'],
        ['material_stock_movements', 'depo'],
        ['stock_counts',             'depo'],
        ['customs_declarations',     'exit_depot'],
        ['siparis_sevkiyatlar',      'depo'],
        ['siparis_belgeler',         'depo'],
    ];
    $total = 0;
    foreach ($cols as [$t, $c]) {
        try {
            $vals = $pdo->query("SELECT DISTINCT `$c` FROM `$t` WHERE `$c` IS NOT NULL AND `$c` <> ''")
                ->fetchAll(PDO::FETCH_COLUMN);
            foreach ($vals as $v) {
                $v = (string)$v;
                if ($v !== $canon && in_array($fold($v), $targets, true)) {
                    $st = $pdo->prepare("UPDATE `$t` SET `$c` = ? WHERE `$c` = ?");
                    $st->execute([$canon, $v]);
                    $total += $st->rowCount();
                }
            }
        } catch (PDOException $e) { /* tablo/kolon yok — sessiz geç */ }
    }
    return $total;
}

// ── Tanım Tablosuna Otomatik Ekle ────────────────────────
// Case-insensitive kontrol; aynı isim iki kez eklenmez.
// type: 'firma' | 'depo' | 'urun'
function ensure_definition(string $type, string $name): void {
    $name = tr_upper($name);
    if ($name === '') return;
    // v574: yeni depo sistemi açıksa eski formlar `material_definitions`'a depo SESSİZCE EKLEYEMEZ (eski/yeni karışmasın);
    // depo yalnız Yönetim › Depo Tanımları'ndan açılır.
    if ($type === 'depo' && function_exists('depo_gecis_aktif') && depo_gecis_aktif(db())) return;
    try {
        $pdo = db();
        $st  = $pdo->prepare("SELECT name FROM material_definitions WHERE type = ?");
        $st->execute([$type]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
            if (tr_upper($n) === $name) return;
        }
        $pdo->prepare(
            "INSERT INTO material_definitions (type, name, unit_dara_kg, is_active) VALUES (?, ?, 0, 1)"
        )->execute([$type, $name]);
    } catch (PDOException $e) {}
}

/**
 * Mal Kabul fişinin tarihi formda yalnız GÜN olarak girilir (yyyy-mm-dd); kayıtta eski biçim (yyyy-mm-ddTHH:MM) korunur ki
 * rapor/stok gibi okuyucular bozulmasın. Gün değişmediyse eski kaydın saati kalır; yeni günse bugünse şimdiki saat, değilse 00:00.
 * Geçersiz/boş girdi '' döner (çağıran "tarih zorunludur" hatası verir).
 */
function kantar_tarih_birlestir(string $girdi, string $eski = ''): string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($girdi), $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return '';
    $gun = $m[1] . '-' . $m[2] . '-' . $m[3];
    if (preg_match('/^' . preg_quote($gun, '/') . '[T ](\d{2}:\d{2})/', trim($eski), $e)) return $gun . 'T' . $e[1];
    return $gun === date('Y-m-d') ? date('Y-m-d\TH:i') : $gun . 'T00:00';
}

// ═══════════════════════════════════════════════════════════
// ÖNERİLİ SERBEST METİN ALANLARI (Sprint Öneri-01)
// Yükleme kaydı formunda yazarken öneri sunulan, eşleşme yoksa
// "+ ekle" ile tanımlara kaydedilen alanlar.
// ═══════════════════════════════════════════════════════════

// form alanı => [tanım tipi, etiket, en fazla karakter, TR-büyük harf mi]
// 'max' = min(loading_records kolon uzunluğu, material_definitions.name=150)
function record_suggest_fields(): array {
    return [
        'alici'           => ['type' => 'alici',           'label' => 'alıcı',           'max' => 150, 'upper' => true],
        'gumruk'          => ['type' => 'gumruk',          'label' => 'gümrük',          'max' => 150, 'upper' => true],
        'nakliye_sirketi' => ['type' => 'nakliye_sirketi', 'label' => 'nakliye şirketi', 'max' => 150, 'upper' => true],
        'sofor_adi'       => ['type' => 'sofor',           'label' => 'şoför',           'max' => 150, 'upper' => true],
        'telefon'         => ['type' => 'telefon',         'label' => 'telefon',         'max' => 40,  'upper' => false],
        'on_plaka'        => ['type' => 'on_plaka',        'label' => 'ön plaka',        'max' => 30,  'upper' => true],
        'arka_plaka'      => ['type' => 'arka_plaka',      'label' => 'arka plaka',      'max' => 30,  'upper' => true],
        'ulasim'          => ['type' => 'ulasim',          'label' => 'ulaşım',          'max' => 100, 'upper' => true],
        'gidecek_ulke'    => ['type' => 'gidecek_ulke',    'label' => 'gideceği ülke',    'max' => 100, 'upper' => true],
        'urun_cesidi'     => ['type' => 'urun_cesidi',     'label' => 'cinsi',            'max' => 150, 'upper' => true],
        // DİKKAT: loading_records.brand VARCHAR(20) — tanım adı 150'ye kadar
        // olabilir ama kayda 20'den fazlası yazılamaz, o yüzden sınır 20.
        'brand'           => ['type' => 'marka',           'label' => 'marka',           'max' => 20,  'upper' => true],
    ];
}

// Alan değerini kanonik hâle getirir: boşluk sadeleştir, (telefon hariç)
// TR-büyük harfe çevir, kolon uzunluğuna göre kırp.
function normalize_suggest_value(string $field, string $raw): string {
    $meta = record_suggest_fields()[$field] ?? null;
    if ($meta === null) return '';
    $v = trim(str_replace("\xc2\xa0", ' ', $raw));
    $v = (string)preg_replace('/\s+/u', ' ', $v);
    if ($v === '') return '';
    $v = $meta['upper'] ? tr_upper($v) : $v;
    return mb_substr($v, 0, $meta['max'], 'UTF-8');
}

// Anlamlı bir değer mi? En az bir harf veya rakam içermeli —
// "-", "...", "??" gibi çöp tanımların oluşmasını engeller.
function suggest_value_is_meaningful(string $v): bool {
    return $v !== '' && (bool)preg_match('/[\p{L}\p{N}]/u', $v);
}

// ── Mevcut ürün listesi (tanımlar + ürün stok kartları + kantar) ──
// Yükleme Planları formunda "Ürün" alanı için tek kaynak:
//   1) material_definitions (type='urun', is_active=1)
//   2) stok_kartlar (tip='urun', aktif=1)
//   3) kantar_fisleri (aktif depo kapsamındaki malin_cinsi değerleri)
// TR-büyük harfe normalize edilir, tekilleştirilir ve Türkçe alfabetik sıralanır.
function mevcut_urun_listesi(): array {
    $seen = [];
    $add = static function ($raw) use (&$seen): void {
        $u = tr_upper(trim((string)$raw));
        if ($u !== '') {
            $seen[$u] = $u;
        }
    };

    try {
        foreach (get_definitions_by_type('urun') as $d) {
            $add($d['name'] ?? '');
        }
    } catch (Throwable $e) {
        // material_definitions yoksa / erişilemezse devam
    }

    try {
        $rows = db()->query("SELECT ad FROM stok_kartlar WHERE tip = 'urun' AND aktif = 1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $ad) {
            $add($ad);
        }
    } catch (Throwable $e) {
        // stok_kartlar tablosu henüz kurulmamış olabilir
    }

    try {
        $where = "malin_cinsi IS NOT NULL AND TRIM(malin_cinsi) <> ''";
        $params = [];
        if (function_exists('depo_sql_in')) {
            [$dsql, $dparams] = depo_sql_in('depo');
            if ($dsql !== '') {
                $where .= " AND $dsql";
                $params = $dparams;
            }
        }
        $st = db()->prepare("SELECT DISTINCT malin_cinsi FROM kantar_fisleri WHERE $where");
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $mc) {
            $add($mc);
        }
    } catch (Throwable $e) {
        // kantar_fisleri tablosu henüz yoksa sessiz geç
    }

    $list = array_values($seen);
    if (class_exists('Collator')) {
        $col = new Collator('tr_TR');
        usort($list, static fn(string $a, string $b): int => (int)$col->compare($a, $b) ?: strcmp($a, $b));
    } else {
        usort($list, static fn(string $a, string $b): int => strcoll($a, $b) ?: strcmp($a, $b));
    }
    return $list;
}

// ── loading_records metin kolonlarının uzunluk sınırları ───
// INSERT/UPDATE öncesi kırpma için. Strict mode'da uzun değer hata
// verir, strict değilse SESSİZCE kırpılır — ikisi de istenmez.
function loading_record_text_limits(): array {
    return [
        'firma' => 150, 'bolge' => 150, 'parti_no' => 80, 'gumruk' => 150,
        'sofor_adi' => 150, 'fatura_no' => 80, 'casus_no' => 80,
        'on_plaka' => 30, 'arka_plaka' => 30, 'nakliye_sirketi' => 150,
        'telefon' => 40, 'ulasim' => 100, 'gidecek_ulke' => 100, 'alici' => 150, 'urun' => 150, 'urun_cesidi' => 150,
        'etiket' => 255, 'cikis_nedeni' => 100, 'brand' => 20,
    ];
}

// ── Marka doğrulama (TR-duyarlı) ──────────────────────────
// brand serbest metin kutusu oldu; tanımlarda olmayan değer sessizce
// NULL'lanmasın diye çağıran taraf hata gösterebilsin.
// strtoupper() ASCII'dir: "cihat karaköse" → "CIHAT KARAKöSE" olur ve
// "CİHAT KARAKÖSE" ile EŞLEŞMEZ. Bu yüzden tr_upper ile karşılaştırılır.
// Döner: [kanonik_ad|null, gecerli_mi]  (boş değer → [null, true])
function resolve_brand_value(string $raw): array {
    $v = tr_upper($raw);
    if ($v === '') return [null, true];
    try {
        $names = db()->query("SELECT name FROM material_definitions
                              WHERE type='marka' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        $names = ['ASYA', 'URAL', 'URAS', 'AGRO'];
    }
    foreach ($names as $n) {
        if (tr_upper((string)$n) === $v) return [mb_substr((string)$n, 0, 20, 'UTF-8'), true];
    }
    return [null, false];   // tanımlarda yok → çağıran hata üretmeli
}

// ── Şoför → telefon eşlemesi ──────────────────────────────
// Şoför adı seçilince telefonu otomatik dolsun diye. Her şoför için EN SON
// kullanılan telefon alınır. Aktif depo kapsamı + son 24 ay ile sınırlı
// (record_suggest_lists ile aynı kurallar).
function record_sofor_phone_map(): array {
    $map = [];
    try {
        if (!function_exists('depo_sql_records_in')) return [];
        foreach (['sofor_adi', 'telefon'] as $c) {
            if (function_exists('db_has_column') && !db_has_column('loading_records', $c)) return [];
        }
        [$depo_sql, $params] = depo_sql_records_in('loading_records');
        $sql = "SELECT sofor_adi, telefon FROM loading_records
                WHERE sofor_adi <> '' AND telefon <> ''
                  AND (tarih IS NULL OR tarih >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH))"
             . ($depo_sql !== '' ? " AND $depo_sql" : '')
             . " ORDER BY tarih ASC, id ASC";   // sonraki satır öncekini ezer → en güncel kalır
        $st = db()->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(string)$r['sofor_adi']] = (string)$r['telefon'];
        }
    } catch (Throwable $e) {
        error_log('[record_sofor_phone_map] ' . $e->getMessage());
    }
    return $map;
}

// Kayıt dizisindeki metin alanlarını kolon uzunluğuna göre kırpar.
function clamp_loading_record_fields(array $record): array {
    foreach (loading_record_text_limits() as $col => $len) {
        if (!array_key_exists($col, $record)) continue;
        if (!is_string($record[$col])) continue;
        if (mb_strlen($record[$col], 'UTF-8') > $len) {
            $record[$col] = mb_substr($record[$col], 0, $len, 'UTF-8');
        }
    }
    return $record;
}

// ── Öneri havuzu ──────────────────────────────────────────
// Her alan için: tanımlar (material_definitions) ∪ geçmiş kayıtlardaki
// mevcut değerler. Böylece özellik ilk günden dolu listeyle çalışır.
// Geçmiş değerler AKTİF DEPO kapsamıyla süzülür (depo izolasyonu).
function record_suggest_lists(): array {
    $fields = record_suggest_fields();
    $out = [];
    foreach ($fields as $f => $m) $out[$f] = [];

    // 1) Tanımlar
    try {
        $types = array_column($fields, 'type');
        $ph = implode(',', array_fill(0, count($types), '?'));
        $st = db()->prepare("SELECT type, name FROM material_definitions
                             WHERE type IN ($ph) AND is_active = 1");
        $st->execute($types);
        $byType = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byType[$r['type']][] = (string)$r['name'];
        }
        foreach ($fields as $f => $m) {
            if (!empty($byType[$m['type']])) $out[$f] = $byType[$m['type']];
        }
    } catch (Throwable $e) {
        error_log('[record_suggest_lists] tanımlar: ' . $e->getMessage());
    }

    // 2) Geçmiş kayıtlar (aktif depo kapsamında)
    try {
        // depo_sql_records_in() config/auth.php'de tanımlı. Bu dosya auth.php
        // olmadan yüklenirse depo süzgeci UYGULANAMAZ — o durumda geçmiş
        // değerleri hiç okumayız (başka deponun verisi sızmasın).
        if (!function_exists('depo_sql_records_in')) {
            throw new RuntimeException('depo_sql_records_in yok — geçmiş öneriler atlandı');
        }
        [$depo_sql, $depo_params] = depo_sql_records_in('loading_records');
        // Yalnız SON 24 AY: form her açılışta çalışan bir sorgu, tablo
        // büyüdükçe maliyeti sabit kalsın. Eski alıcı/şoför zaten öneri
        // olarak anlamlı değil; kalıcı olması gerekenler tanıma eklenir.
        $recent = " AND (tarih IS NULL OR tarih >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH))";
        $parts = [];
        $params = [];
        foreach ($fields as $f => $m) {
            // Eski veritabanında olmayan kolon (ör. ulasim) TÜM sorguyu
            // düşürmesin — o alanı listeden çıkar, diğerleri çalışsın.
            if (function_exists('db_has_column') && !db_has_column('loading_records', $f)) continue;
            $w = "`$f` <> ''" . $recent . ($depo_sql !== '' ? " AND $depo_sql" : '');
            $parts[] = "SELECT '" . $f . "' AS k, `$f` AS v FROM loading_records WHERE $w";
            foreach ($depo_params as $dp) $params[] = $dp;
        }
        if (empty($parts)) throw new RuntimeException('öneri kolonu yok');
        $st = db()->prepare(implode(' UNION ', $parts));
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['k']][] = (string)$r['v'];
        }
    } catch (Throwable $e) {
        error_log('[record_suggest_lists] geçmiş: ' . $e->getMessage());
    }

    // 3) TR-duyarsız tekilleştir + sırala
    foreach ($out as $f => $vals) {
        $seen = [];
        $uniq = [];
        foreach ($vals as $v) {
            $v = trim($v);
            if ($v === '') continue;
            $key = function_exists('depo_fold') ? depo_fold($v) : mb_strtolower($v, 'UTF-8');
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $uniq[] = $v;
        }
        usort($uniq, fn($a, $b) => strcoll($a, $b) ?: strcmp($a, $b));
        $out[$f] = $uniq;
    }
    return $out;
}

// ── Palet Satırı Validasyonu ──────────────────────────────
// $computed: compute_pallet_row() çıktıları dizisi
// Döner: hata mesajları dizisi (boş ise sorun yok)
function validate_pallet_rows(array $computed, bool $require_urun_cinsi = false): array {
    $errs = [];
    if (empty($computed)) {
        $errs[] = 'En az bir palet satırı girilmelidir.';
        return $errs;
    }
    foreach ($computed as $i => $p) {
        $n = $i + 1;
        if (trim((string)($p['depo'] ?? '')) === '') {
            $errs[] = $n . '. paletin deposu zorunludur.';
        }
        if ((float)($p['net_kg'] ?? 0) <= 0) {
            $errs[] = $n . '. paletin net KG değeri sıfırdan büyük olmalıdır (brüt > dara).';
        }
        if (empty($p['kasa_cinsi_id'])) {
            $errs[] = $n . '. paletin kasa cinsi seçilmelidir.';
        }
        if (empty($p['palet_tipi_id'])) {
            $errs[] = $n . '. paletin palet tipi seçilmelidir.';
        }
        if ($require_urun_cinsi && trim((string)($p['urun_cinsi'] ?? '')) === '') {
            $errs[] = $n . '. paletin ürün cinsi zorunludur.';
        }
    }
    return $errs;
}

// ── Malzeme hesaplama bazı: kasa mı, palet mi? ──────────────
// 'kasa'  → effective_qty = quantity × kasa_adeti
// 'palet' → effective_qty = quantity
// KURAL (tek-çarpım): kasa-bazlı tüm malzemeler DB'ye HAM (girilen) adet olarak yazılır;
// kasa_adeti ile çarpım YALNIZCA burada (görüntü/stok/excel hesabında) bir kez yapılır.
// Böylece ekle→düzenle döngüsünde çift çarpım/balon (ör. 8→896→100352) oluşamaz.
function material_calc_basis(string $type, string $name): string {
    // kasa_etiketi/viyol gibi türler kendi ismiyle (ör. "30X50 SİYAH 12") tanımlanır,
    // isimde "kasa"/"viyol" geçmez — bu yüzden tür doğrudan kontrol edilir.
    if ($type === 'kasa_etiketi' || $type === 'viyol') return 'kasa'; // ham sakla, çarpımı burada yap (tek nokta)

    // İsim normalizasyonu (tr_norm benzeri, helpers.php içi)
    $n = mb_strtolower($name, 'UTF-8');
    $n = str_replace("\xCC\x87", '', $n); // combining dot above (İ → i)
    $n = strtr($n, ['ı' => 'i', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o']);
    $n = str_replace([' ', '-', '.', ',', '_'], '', $n);

    // Kasa bazlı: her kasa için hesaplanır
    $kasa_kw = ['kenarkartonu', 'kenarkart', 'kenarkagidi', 'kenarkagit', 'tabankagidi', 'tabankagit', 'sale', 'kasaetiketi'];
    foreach ($kasa_kw as $kw) {
        if (str_contains($n, $kw)) return 'kasa';
    }
    return 'palet';
}

// ── Malzeme Stok: Yükleme/Çıkma hareketlerini senkronize et ──
// Yükleme/çıkma kaydı kaydedildikten/güncellendikten sonra çağrılır.
// Kaynaklar → material_stock_movements (idempotent sync):
//   A) loading_pallets.kasa_cinsi_id  (kasa kullanımı, quantity = kasa_adeti)
//   B) loading_pallets.palet_tipi_id  (palet kullanımı, quantity = 1)
//   C) pallet_materials               (sarf malzeme kullanımı)
// Yön: type='yukleme' → 'kullanim' (stoktan düş) · type='cikma' → 'giris' (stoğa dön).
// Yalnızca source_type='loading' + source_id=loading_record_id hareketleri silinip
// yeniden yazılır; manuel hareketlere dokunulmaz.
function sync_malzeme_kullanim(int $loading_record_id): void {
    try {
        $pdo = db();
        // material_stock_movements tablosu yoksa çık
        $pdo->query("SELECT 1 FROM `material_stock_movements` LIMIT 0");

        // Kayıt türü → hareket yönü
        $lr_st = $pdo->prepare("SELECT type, tarih FROM loading_records WHERE id=? LIMIT 1");
        $lr_st->execute([$loading_record_id]);
        $lr = $lr_st->fetch();
        if (!$lr) return;
        $is_cikma = (($lr['type'] ?? 'yukleme') === 'cikma');

        // Sprint 36: Çıkma kayıtları artık stok hareketi ÜRETMEZ.
        // Daha önce oluşmuş otomatik (loading kaynaklı) hareketleri temizle ve çık.
        if ($is_cikma) {
            try {
                $pdo->prepare("DELETE FROM material_stock_movements WHERE source_type='loading' AND source_id=?")
                    ->execute([$loading_record_id]);
            } catch (PDOException $e) {}
            return;
        }

        $mv_type  = 'kullanim';
        $lr_tarih = $lr['tarih'] ?: date('Y-m-d');

        // Okunabilir açıklamalar (yalnız yükleme)
        $note_kasa  = 'Yükleme kasa kullanımı';
        $note_palet = 'Yükleme palet kullanımı';
        $note_sarf  = 'Yükleme malzeme kullanımı';

        // A+B) Kasa & palet — loading_pallets + tanım LEFT JOIN (pasif tanım da dahil)
        $pal_st = $pdo->prepare("
            SELECT lp.id AS pallet_id, lp.depo, lp.kasa_adeti,
                   lp.kasa_cinsi_id, kc.name AS kasa_name, kc.type AS kasa_type, kc.unit_dara_kg AS kasa_dara,
                   lp.palet_tipi_id, pt.name AS palet_name, pt.type AS palet_type, pt.unit_dara_kg AS palet_dara
            FROM loading_pallets lp
            LEFT JOIN material_definitions kc ON kc.id = lp.kasa_cinsi_id
            LEFT JOIN material_definitions pt ON pt.id = lp.palet_tipi_id
            WHERE lp.loading_record_id = ?
            ORDER BY lp.id
        ");
        $pal_st->execute([$loading_record_id]);
        $pallets = $pal_st->fetchAll();

        // C) Sarf malzeme — pallet_materials + kasa_adeti (effective_qty hesabı için)
        $mat_st = $pdo->prepare("
            SELECT pm.loading_pallet_id, pm.material_id, pm.quantity, pm.total_dara_kg,
                   md.name AS mat_name, md.type AS mat_type, md.unit_dara_kg,
                   lp.depo, lp.kasa_adeti
            FROM pallet_materials pm
            JOIN material_definitions md ON md.id = pm.material_id
            JOIN loading_pallets lp ON lp.id = pm.loading_pallet_id
            WHERE lp.loading_record_id = ?
            ORDER BY pm.loading_pallet_id, pm.id
        ");
        $mat_st->execute([$loading_record_id]);
        $materials = $mat_st->fetchAll();

        $pdo->beginTransaction();
        try {
            // Sadece bu kayda ait otomatik hareketleri temizle (idempotent)
            $pdo->prepare(
                "DELETE FROM material_stock_movements WHERE source_type='loading' AND source_id=?"
            )->execute([$loading_record_id]);

            $ins = $pdo->prepare("
                INSERT INTO material_stock_movements
                    (movement_date, movement_type, material_id, material_name, material_type,
                     depo, quantity, unit, unit_dara_kg, total_dara_kg,
                     source_type, source_id, source_detail_id, note)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'adet', ?, ?, 'loading', ?, ?, ?)
            ");

            foreach ($pallets as $p) {
                // A) Kasa kullanımı — kasa_cinsi_id dolu ve kasa_adeti > 0
                $kasa_qty = (float)$p['kasa_adeti'];
                if (!empty($p['kasa_cinsi_id']) && $kasa_qty > 0) {
                    $kasa_dara = (float)($p['kasa_dara'] ?? 0);
                    $ins->execute([
                        $lr_tarih, $mv_type,
                        (int)$p['kasa_cinsi_id'], $p['kasa_name'] ?? '', $p['kasa_type'] ?? 'kasa_cinsi',
                        $p['depo'], $kasa_qty,
                        $kasa_dara, round($kasa_qty * $kasa_dara, 3),
                        $loading_record_id, $p['pallet_id'], $note_kasa,
                    ]);
                }
                // B) Palet kullanımı — palet adedi kolonu yok; her loading_pallets satırı = 1 palet
                if (!empty($p['palet_tipi_id'])) {
                    $palet_dara = (float)($p['palet_dara'] ?? 0);
                    $ins->execute([
                        $lr_tarih, $mv_type,
                        (int)$p['palet_tipi_id'], $p['palet_name'] ?? '', $p['palet_type'] ?? 'palet_tipi',
                        $p['depo'], 1,
                        $palet_dara, round($palet_dara, 3),
                        $loading_record_id, $p['pallet_id'], $note_palet,
                    ]);
                }
            }

            // C) Sarf malzeme kullanımı — kasa bazlı malzemeler kasa_adeti ile çarpılır
            foreach ($materials as $r) {
                if ((float)$r['quantity'] <= 0) continue;
                $basis   = material_calc_basis($r['mat_type'], $r['mat_name']);
                $eff_qty = ($basis === 'kasa')
                    ? round((float)$r['quantity'] * (int)($r['kasa_adeti'] ?? 0), 3)
                    : (float)$r['quantity'];
                if ($eff_qty <= 0) continue;
                $ins->execute([
                    $lr_tarih, $mv_type,
                    $r['material_id'], $r['mat_name'], $r['mat_type'],
                    $r['depo'], $eff_qty,
                    $r['unit_dara_kg'], $r['total_dara_kg'],
                    $loading_record_id, $r['loading_pallet_id'], $note_sarf,
                ]);
            }

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
        }
    } catch (PDOException $e) {}
}

// ── Kantar Hesaplama ─────────────────────────────────────
// Tek kaynak: kantar_view.php ve kantar_raporu.php ortak kullanır.

function kantar_calc(array $fis): array {
    $t1   = (float)($fis['tartim1'] ?? 0);
    $t2   = (float)($fis['tartim2'] ?? 0);
    $brut = max(0.0, $t1 - $t2);
    $ks   = (int)($fis['kasa_sayisi']  ?? 0);
    $ps   = (int)($fis['palet_sayisi'] ?? 0);
    $kdt  = (float)($fis['kasa_dara_total']  ?? 0);
    $pdt  = (float)($fis['palet_dara_total'] ?? 0);
    $kdu  = (float)($fis['kasa_dara']  ?? 0);
    $pdu  = (float)($fis['palet_dara'] ?? 0);
    $dara = ($kdt > 0 || $pdt > 0) ? $kdt + $pdt : $ks * $kdu + $ps * $pdu;
    $net  = max(0.0, $brut - $dara);
    return [
        'brut'      => $brut,
        'dara'      => $dara,
        'net'       => $net,
        'eff_kdu'   => ($kdt > 0 && $ks > 0) ? $kdt / $ks : $kdu,
        'eff_pdu'   => ($pdt > 0 && $ps > 0) ? $pdt / $ps : $pdu,
        'kasa_say'  => $ks,
        'palet_say' => $ps,
    ];
}

function kantar_grup_dist(array $gruplar, float $brut, float $eff_kdu, float $eff_pdu): array {
    $manual_sum  = 0.0;
    $auto_weight = 0;
    foreach ($gruplar as $g) {
        $gb = (float)($g['brut_kg'] ?? 0);
        if ($gb > 0) $manual_sum  += $gb;
        else         $auto_weight += (int)$g['kasa_adedi'] + (int)$g['palet_sayisi'];
    }
    $auto_pool = max(0.0, $brut - $manual_sum);
    $per_unit  = $auto_weight > 0 ? $auto_pool / $auto_weight : 0.0;
    $rows = [];
    foreach ($gruplar as $g) {
        $gp    = (int)$g['palet_sayisi'];
        $gk    = (int)$g['kasa_adedi'];
        $gb    = (float)($g['brut_kg'] ?? 0);
        $gbrut = $gb > 0 ? $gb : (($gp + $gk) * $per_unit);
        $gkd   = (float)($g['kasa_dara_kg']  ?? 0) ?: $eff_kdu;
        $gpd   = (float)($g['palet_dara_kg'] ?? 0) ?: $eff_pdu;
        $gdara = $gp * $gpd + $gk * $gkd;
        $gnet  = max(0.0, $gbrut - $gdara);
        $rows[] = [
            'firma'     => $g['grup_adi'] ?: '—',
            'palet'     => $gp,
            'kasa'      => $gk,
            'brut_kg'   => $gbrut,
            'dara_kg'   => $gdara,
            'net_kg'    => $gnet,
            'is_manual' => $gb > 0,
        ];
    }
    return $rows;
}

// ── İzin Verilen Çıkış Nedenleri ─────────────────────────
// Çıkış nedenleri — Tanımlar'dan yönetilir (type='cikis_nedeni').
// db.php ilk açılışta eski sabit listeyi tanım olarak seed eder.
// Tanım tablosu yoksa/boşsa eski sabit listeye düşer (fail-safe).
function cikis_nedeni_listesi(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $rows = db()->query(
            "SELECT name FROM material_definitions WHERE type='cikis_nedeni' AND is_active=1 ORDER BY id"
        )->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($rows)) return $cache = $rows;
    } catch (Throwable $e) { /* tanım tablosu yok — fallback */ }
    return $cache = ['ÇIKMA', 'KÜÇÜK BOY (2.)', 'MEYSU', 'FİRE', 'KÖTÜ ÜRÜN', 'ÇÜRÜK', 'ISKARTA', 'NUMUNE', 'İÇ KULLANIM', 'DÜZELTME', 'DİĞER'];
}

// ── Beyan Modülü Yardımcıları (Sprint Beyan-01) ──────────

function beyan_statuses(): array {
    return [
        'taslak'          => ['label' => 'TASLAK',          'css' => 'taslak'],
        'beyan_acildi'    => ['label' => 'AÇILDI',          'css' => 'beyan_acildi'],
        'numune_bekliyor' => ['label' => 'NUMUNE',          'css' => 'numune_bekliyor'],
        'analiz_bekliyor' => ['label' => 'ANALİZ',          'css' => 'analiz_bekliyor'],
        'temiz'           => ['label' => 'TEMİZ',           'css' => 'temiz'],
        'red'             => ['label' => 'RED',             'css' => 'red'],
        'iptal'           => ['label' => 'İPTAL',           'css' => 'iptal'],
        'yukleme_olustu'  => ['label' => 'YÜKLEME OLUŞTU', 'css' => 'yukleme_olustu'],
        'yuklendi'        => ['label' => 'YÜKLENDİ',       'css' => 'yuklendi'],
    ];
}

// Beyan "kapandı" sayılan durumlar: yüklendi (iş tamamlandı) ya da iptal/red
// (artık işlem gerekmez). Geriye kalan HER durum "yüklenmeyen" bölümünde işlem
// bekler — beyanlar.php sayfayı bu listeyle iki bölüme ayırır. Yeni bir durum
// eklerken burayı da gözden geçir: listede olmayan durum ÜST bölüme düşer.
function beyan_kapali_durumlar(): array {
    return ['yuklendi', 'iptal', 'red'];
}

function beyan_badge_html(string $status): string {
    $statuses = beyan_statuses();
    $s = $statuses[$status] ?? ['label' => $status, 'css' => 'taslak'];
    return '<span class="beyan-badge beyan-badge-' . h($s['css']) . '">' . h($s['label']) . '</span>';
}

// Hızlı durum şeridinin GÖRSEL sırası (beyan_view.php). Ana akış soldan sağa,
// "olumsuz" çıkışlar (red/iptal) en sonda: hem doğal okunur hem de yanlışlıkla
// dokunma riski azalır. beyan_statuses() sırası DEĞİL — orada `iptal` akışın
// ortasında duruyor. Listede olmayan bir durum SONA eklenir: yeni bir durum
// bu listeye yazılmayı unutunca şeritten sessizce kaybolmaz.
function beyan_durum_akis_sirasi(): array {
    $akis = ['taslak', 'beyan_acildi', 'numune_bekliyor', 'analiz_bekliyor',
             'temiz', 'yukleme_olustu', 'yuklendi', 'red', 'iptal'];
    $tum  = array_keys(beyan_statuses());
    return array_merge(array_values(array_intersect($akis, $tum)),
                       array_values(array_diff($tum, $akis)));
}

// Akıştaki BİR SONRAKİ durum(lar). Hızlı şerit artık tüm durumları gösterdiği
// için bu yalnız "önerilen ilerleme"yi işaretler; kapı DEĞİLDİR.
function beyan_next_statuses(string $current): array {
    $map = [
        'taslak'          => ['beyan_acildi', 'iptal'],
        'beyan_acildi'    => ['numune_bekliyor', 'analiz_bekliyor', 'iptal'],
        'numune_bekliyor' => ['analiz_bekliyor', 'iptal'],
        'analiz_bekliyor' => ['temiz', 'red', 'iptal'],
        'temiz'           => ['yukleme_olustu', 'iptal'],
        'red'             => ['iptal'],
        'iptal'           => [],
        'yukleme_olustu'  => ['yuklendi'],
        'yuklendi'        => [],
    ];
    return $map[$current] ?? [];
}

require_once __DIR__ . '/beyan_permissions.php';
require_once __DIR__ . '/beyan_kalem.php';       // v644: kalemli beyan (customs_declaration_items; tablo yoksa eski davranış)
require_once __DIR__ . '/beyan_kalem_ui.php';    // v644: kalemli beyan form/kayıt yardımcıları (Ürün ekle arayüzü)
require_once __DIR__ . '/ekran_kilit.php';   // v454: masaüstü ekran kilidi (render_footer/header kullanır)
function can_beyan(string $perm): bool {
    if (!function_exists('can')) return false;
    if (function_exists('is_admin') && is_admin()) return true;
    if (!can('beyan.read')) return false;
    if (str_ends_with($perm, '.write') && !can_beyan(substr($perm, 0, -6) . '.read')) return false;
    if (can('beyan.' . $perm)) return true;
    // Isolated callers that stub can() still retain legacy behavior.
    if (!function_exists('user_permissions') && !can('beyan.permissions.detailed')) {
        $expanded = beyan_expand_role_permissions(array_filter(['beyan.read', 'beyan.write'], 'can'));
        return in_array('beyan.' . $perm, $expanded, true);
    }
    return false;
}

/** v683: WhatsApp Beyan › Mesajlar sekmesi (inceleme kuyruğu + taslak onayı) — beyan okuma izni. */
function whatsapp_mesaj_can(): bool {
    return can_beyan('read');
}
/** v683: WhatsApp Beyan sayfasının TEK kapısı (sayfa + menü/ana sayfa kartı): Mesajlar ya da Dinleyici sekmesinden biri açık. */
function whatsapp_sayfa_can(): bool {
    return whatsapp_mesaj_can() || (function_exists('wa_dinleyici_can') && wa_dinleyici_can('read'));
}

// `beyansiz_yukleme` tablosu kurulu mu? (migrate.php kartı kurar.) Hata → false.
function beyansiz_tablo_var(): bool {
    static $var = null;
    if ($var !== null) return $var;
    try {
        db()->query("SELECT 1 FROM beyansiz_yukleme LIMIT 1");
        $var = true;
    } catch (Throwable $e) {
        $var = false;
    }
    return $var;
}

// ── Sayı normalize: zaten sayı ise dokunma (parser JSON'undan gelen float
//    "." round-trip'inde num() tarafından binlik sanılıp bozulmasın). ──
function beyan_num_or_null($v): ?float {
    if ($v === null || $v === '') return null;
    if (is_int($v) || is_float($v)) {
        $n = (float)$v;
    } else {
        $s = trim((string)$v);
        if ($s === '') return null;
        // Virgül açık ondalıktır; nokta yalnız üçlü gruplarda binliktir.
        // Parser JSON sayıları bu biçim yorumundan geçmez.
        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,3})?$/D', $s)) {
            $s = str_replace('.', '', $s);
        } elseif (!preg_match('/^\d+(?:[.,]\d{1,3})?$/D', $s)) {
            throw new InvalidArgumentException('Pozitif sayı girin; KG için en fazla 3 ondalık kullanın.');
        }
        $n = (float)str_replace(',', '.', $s);
    }
    if (!is_finite($n) || $n < 0 || $n > 999999999.999 || abs($n - round($n, 3)) > 0.0000001) {
        throw new InvalidArgumentException('Sayı 0–999999999,999 arasında ve en fazla 3 ondalıklı olmalıdır.');
    }
    return round($n, 3);
}
function beyan_int_or_null($v): ?int {
    $n = beyan_num_or_null($v);
    if ($n === null) return null;
    if ($n !== floor($n)) throw new InvalidArgumentException('Adet tam sayı olmalıdır.');
    return (int)$n;
}

function beyan_edit_kg($v): string {
    return $v === null || $v === '' ? '' : number_format((float)$v, 3, ',', '.');
}

// Tekli ve toplu kaydın ortak sayı/tarih ve çapraz alan kontrolleri.
function beyan_veri_dogrula(array $data): array {
    $values = [];
    $errors = [];
    foreach (beyan_suggest_fields() as $field => $meta) {
        if (!array_key_exists($field, $data)) continue;
        $values[$field] = beyan_suggest_normalize($field, (string)$data[$field]);
        if (mb_strlen($values[$field], 'UTF-8') > $meta['max']) {
            $errors[] = $meta['label'] . ': en fazla ' . $meta['max'] . ' karakter olabilir.';
        }
    }
    foreach (['gross_kg' => 'Brüt KG', 'net_kg' => 'Net KG', 'pallet_count' => 'Palet adedi', 'crate_count' => 'Kasa adedi'] as $k => $label) {
        try {
            $values[$k] = in_array($k, ['pallet_count', 'crate_count'], true)
                ? beyan_int_or_null($data[$k] ?? null) : beyan_num_or_null($data[$k] ?? null);
        } catch (InvalidArgumentException $e) {
            $values[$k] = null;
            $errors[] = $label . ': ' . $e->getMessage();
        }
    }
    // Numune yükü (v334): yalnız alan gönderildiyse işlenir (toplu kayıt/durum şeridi etkilenmez).
    foreach (['sample_gross_kg' => 'Numune brüt KG', 'sample_net_kg' => 'Numune net KG', 'sample_crate_count' => 'Numune kasa adedi'] as $k => $label) {
        if (!array_key_exists($k, $data)) continue;
        try {
            $values[$k] = $k === 'sample_crate_count'
                ? beyan_int_or_null($data[$k]) : beyan_num_or_null($data[$k]);
        } catch (InvalidArgumentException $e) {
            $values[$k] = null;
            $errors[] = $label . ': ' . $e->getMessage();
        }
    }
    // Şoför telefonu (v356): yalnız alan gönderildiyse işlenir (toplu kayıt/durum şeridi etkilenmez).
    if (array_key_exists('driver_phone', $data)) {
        $values['driver_phone'] = beyan_telefon_normalize((string)$data['driver_phone']);
        $rakam = strlen((string)preg_replace('/\D+/', '', $values['driver_phone']));
        if ($values['driver_phone'] !== '' && ($rakam < 7 || $rakam > 15)) {
            $errors[] = 'Şoför telefonu 7–15 haneli olmalıdır.';
        }
    }
    if (($values['sample_net_kg'] ?? null) !== null && ($values['sample_gross_kg'] ?? null) !== null
        && $values['sample_net_kg'] > $values['sample_gross_kg']) {
        $errors[] = 'Numune net KG, numune brüt KG değerinden büyük olamaz.';
    }
    foreach (['sample_taken_at' => 'Numune tarihi', 'analysis_result_at' => 'Analiz sonucu tarihi'] as $k => $label) {
        $s = trim((string)($data[$k] ?? ''));
        $values[$k] = null;
        if ($s === '') continue;
        $normalized = str_replace('T', ' ', $s);
        if (strlen($normalized) === 16) $normalized .= ':00';
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized);
        if (!$dt || $dt->format('Y-m-d H:i:s') !== $normalized) {
            $errors[] = $label . ': geçerli bir tarih ve saat girin.';
        } else {
            $values[$k] = $normalized;
        }
    }
    $status = (string)($data['status'] ?? 'beyan_acildi');
    if (in_array($status, ['temiz', 'red'], true) && $values['analysis_result_at'] === null && trim((string)($data['analysis_result_at'] ?? '')) === '') {
        $values['analysis_result_at'] = date('Y-m-d H:i:s');
    }
    if ($values['net_kg'] !== null && $values['gross_kg'] !== null && $values['net_kg'] > $values['gross_kg']) {
        $errors[] = 'Net KG, Brüt KG değerinden büyük olamaz.';
    }
    if ($values['sample_taken_at'] !== null && $values['analysis_result_at'] !== null && $values['analysis_result_at'] < $values['sample_taken_at']) {
        $errors[] = 'Analiz sonucu tarihi numune tarihinden önce olamaz.';
    }
    if (!array_key_exists($status, beyan_statuses())) $errors[] = 'Geçerli bir beyan durumu seçin.';
    if ($status === 'red' && trim((string)($data['analysis_note'] ?? '')) === '') $errors[] = '"Red" durumu için analiz notu zorunludur.';
    if (trim((string)($data['raw_text'] ?? '')) === '' && trim((string)($data['party_no'] ?? '')) === '' && trim((string)($data['product_name'] ?? '')) === '') {
        $errors[] = 'En az bir alan dolu olmalıdır: WhatsApp metni, Parti No veya Ürün Adı.';
    }
    return ['values' => $values, 'errors' => $errors];
}

// updated_at saniye hassasiyetinde olduğundan tüm satırın özeti de gerekir.
// Kayıt kilit altında tekrar okunarak kontrol edilir; migration gerektirmez.
function beyan_edit_token(array $row, ?PDO $pdo = null): string {
    // v644: kalemli beyanda kalem özeti de belirtece girer. Kalemsiz beyan / tablo yok → eklenmez,
    // belirteç ESKİSİYLE BİREBİR AYNI kalır (açık formlar bozulmaz).
    if (function_exists('beyan_kalem_ozet_digest')) {
        try { $kalem_ozet = beyan_kalem_ozet_digest($row, $pdo); } catch (Throwable $e) { $kalem_ozet = ''; }
        if ($kalem_ozet !== '') $row['__kalemler'] = $kalem_ozet;
    }
    ksort($row);
    return hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function beyan_duzenleme_kilitle(PDO $pdo, int $id, string $token): array {
    $pdo->beginTransaction();
    try {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $st = $pdo->prepare('SELECT * FROM customs_declarations WHERE id = ? AND deleted_at IS NULL' . $lock);
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $token === '' || !hash_equals(beyan_edit_token($row), $token)) {
            throw new InvalidArgumentException('Bu beyan başka bir işlemle değiştirildi. Değişikliklerinizi kopyalayıp sayfayı yenileyin; güncel kayıt üzerine yeniden uygulayın.');
        }
        return $row;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// Liste/detay durum işlemi güncel satırı kilitler ve yalnız bu dört alanı yazar.
function beyan_durum_kaydet(PDO $pdo, int $id, string $status, array $post, int $user_id): array {
    $pdo->beginTransaction();
    try {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $st = $pdo->prepare('SELECT * FROM customs_declarations WHERE id = ? AND deleted_at IS NULL' . $lock);
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new InvalidArgumentException('Beyan bulunamadı veya silinmiş.');
        $new = ['status' => $status, 'product_name' => 'durum'];
        foreach (['analysis_note', 'sample_taken_at', 'analysis_result_at'] as $key) {
            $new[$key] = array_key_exists($key, $post) ? trim((string)$post[$key]) : ($row[$key] ?? null);
        }
        $checked = beyan_veri_dogrula($new);
        if ($checked['errors']) throw new InvalidArgumentException(implode(' ', $checked['errors']));
        unset($new['product_name']);
        $new['sample_taken_at'] = $checked['values']['sample_taken_at'];
        $new['analysis_result_at'] = $checked['values']['analysis_result_at'];
        $st = $pdo->prepare('UPDATE customs_declarations SET status = ?, analysis_note = ?, sample_taken_at = ?, analysis_result_at = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND deleted_at IS NULL');
        $st->execute([$status, $new['analysis_note'] ?: null, $new['sample_taken_at'], $new['analysis_result_at'], $user_id, $id]);
        $pdo->commit();
        return ['old' => array_intersect_key($row, $new), 'new' => $new];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// ── Tek bir beyanı DB'ye ekler, yeni id döner (toplu içe aktarma için ortak yol). ──
// $data: parser/JSON veya düzenlenmiş önizleme alanları (string ya da sayı).
function beyan_insert(array $data, int $user_id): int {
    $checked = beyan_veri_dogrula($data);
    if ($checked['errors']) throw new InvalidArgumentException(implode(' ', $checked['errors']));
    $str_fields = [
        'raw_text', 'unmatched_text', 'declaration_title', 'company_name', 'company_address',
        'transport_type', 'line_type', 'party_no', 'product_name', 'product_variety',
        'crate_type', 'exit_depot', 'contact_person', 'buyer_name', 'brand', 'analysis_note',
    ];
    $f = [];
    foreach ($str_fields as $k) $f[$k] = trim((string)($data[$k] ?? ''));
    foreach (beyan_suggest_fields() as $k => $meta) $f[$k] = $checked['values'][$k] ?? '';

    // Büyük harf — seçili metin alanları (raw_text / unmatched / not hariç)
    foreach (['declaration_title', 'company_name', 'company_address', 'transport_type',
              'line_type', 'party_no', 'product_name', 'product_variety', 'crate_type',
              'exit_depot', 'contact_person', 'buyer_name', 'brand'] as $k) {
        if ($f[$k] !== '') $f[$k] = tr_upper($f[$k]);
    }

    $gross_kg  = $checked['values']['gross_kg'];
    $net_kg    = $checked['values']['net_kg'];
    $pallet_ct = $checked['values']['pallet_count'];
    $crate_ct  = $checked['values']['crate_count'];

    $status = (string)($data['status'] ?? 'beyan_acildi');
    if (!in_array($status, array_keys(beyan_statuses()), true)) $status = 'beyan_acildi';

    $st = db()->prepare("INSERT INTO customs_declarations
        (raw_text, unmatched_text, declaration_title, company_name, company_address,
         transport_type, vehicle_plate, line_type, party_no, pallet_count, product_name, product_variety,
         gross_kg, net_kg, crate_count, crate_type, exit_depot, contact_person,
         buyer_name, brand, status, analysis_note, sample_taken_at, analysis_result_at,
         created_by, updated_by, created_at, updated_at)
        VALUES
        (?, ?, ?, ?, ?,
         ?, ?, ?, ?, ?, ?, ?,
         ?, ?, ?, ?, ?, ?,
         ?, ?, ?, ?, ?, ?,
         ?, ?, NOW(), NOW())");

    $st->execute([
        $f['raw_text']          ?: null,
        $f['unmatched_text']    ?: null,
        $f['declaration_title'] ?: null,
        $f['company_name']      ?: null,
        $f['company_address']   ?: null,
        $f['transport_type']    ?: null,
        beyan_plaka_normalize((string)($data['vehicle_plate'] ?? '')) ?: null,
        $f['line_type']         ?: null,
        $f['party_no']          ?: null,
        $pallet_ct,
        $f['product_name']      ?: null,
        $f['product_variety']   ?: null,
        $gross_kg,
        $net_kg,
        $crate_ct,
        $f['crate_type']        ?: null,
        $f['exit_depot']        ?: null,
        $f['contact_person']    ?: null,
        $f['buyer_name']        ?: null,
        $f['brand']             ?: null,
        $status,
        $f['analysis_note']     ?: null,
        $checked['values']['sample_taken_at'],
        $checked['values']['analysis_result_at'] ?? (in_array($status, ['temiz', 'red'], true) ? date('Y-m-d H:i:s') : null),
        $user_id,
        $user_id,
    ]);

    return (int)db()->lastInsertId();
}

// =============================================================================
// BEYAN ↔ HAL KAYIT (HKS) KÖPRÜSÜ — Sprint Beyan-Bildirim-01
// =============================================================================
// Bu yardımcılar YALNIZCA panel tarafındaki bağ/eşleme tablolarına dokunur.
// hks_taslaklar / hks_gonderilenler tablolarına buradan HİÇ yazılmaz — orası
// halkayit modülünün alanıdır ve tek yazma yolu halkayit/taslak_lib.php'dir.

// Beyanın bildirim yapılabilir sayıldığı durumlar. `red`/`iptal`/`taslak`
// dışlanır: reddedilmiş ya da iptal edilmiş bir parti için geri alınamaz,
// rüsum doğuran bildirim gönderilmemelidir.
function beyan_hks_uygun_durumlar(): array {
    return ['beyan_acildi', 'numune_bekliyor', 'analiz_bekliyor', 'temiz', 'yukleme_olustu', 'yuklendi'];
}

// Aktif bildirim = taslak bekliyor ya da gönderilmiş. "Her ürün için 1 kez
// bildirim" kuralının kapısı budur (1 beyan = 1 ürün olduğundan 1 beyan = 1
// aktif bildirim). İptal/hata satırları aktif SAYILMAZ, yeniden denenebilir.
//
// `silindi`: beyana bağlı taslak Hal Kayıt ekranından SİLİNDİ. Kullanıcı
// kararıyla "taslağa atılan beyan bildirimi yapılmış sayılır" — silinen
// taslak beyanı KENDİLİĞİNDEN yeniden bildirime AÇMAZ (eskiden `iptal`e
// çekiliyordu ve Hal Kayıt'ta düzenlenip gönderilen taslaklar beyanı "uygun"
// gösteriyordu → mükerrer, rüsum doğuran bildirim riski). Yeniden açmak
// beyan_edit.php'deki "Tekrar Aktif Et" ile, bilinçli ve audit'li yapılır.
// Kapı ÜÇ+ yerde SQL ile uygulanır — listeyi değiştirirken
// beyan_hks_aktif_durumlar_sql()'i kullanan her yer kendiliğinden güncellenir.
function beyan_hks_aktif_durumlar(): array {
    return ['taslak', 'gonderildi', 'silindi'];
}

// SQL `IN (...)` için sabit liste — değerler kod sabitidir, kullanıcı verisi değil.
function beyan_hks_aktif_durumlar_sql(): string {
    return "'" . implode("','", beyan_hks_aktif_durumlar()) . "'";
}

// v644 — $kalem_id verilirse (kalemli beyan) yalnız O KALEMİN aktif bağı döner (çözümlenmiş
// harita: beyan_hks_kalem_durumlari). null = eski davranış: beyanın herhangi bir aktif bağı (en sonuncusu).
function beyan_hks_aktif(int $beyan_id, ?int $kalem_id = null): ?array {
    if ($kalem_id !== null && $kalem_id > 0) {
        return beyan_hks_kalem_durumlari($beyan_id)[$kalem_id] ?? null;
    }
    try {
        $st = db()->prepare("SELECT * FROM beyan_hks_bildirim
                             WHERE beyan_id = ? AND durum IN (" . beyan_hks_aktif_durumlar_sql() . ")
                             ORDER BY id DESC LIMIT 1");
        $st->execute([$beyan_id]);
        return $st->fetch() ?: null;
    } catch (PDOException $e) { return null; }   // tablo yoksa özellik pasif
}

// ── v644 — KALEMLİ BEYAN: bağ ↔ kalem çözümü ───────────────────────────────────────────────
// Kalemli beyan = customs_declaration_items'ta ≥2 satır (config/beyan_kalem.php). Her kalem için AYRI
// taslak/bağ (beyan_hks_bildirim.kalem_id) açılır; aynı kalem için ikinci AKTİF bağ açılmaz (mükerrer
// rüsum koruması kalem başına), aynı beyanın farklı kalemleri aynı plakayla ayrı taslak olabilir.
//
// YETİM BAĞ: beyan_kalem_kaydet() kalem satırlarını yeniden yazdığı için kalem id'leri beyan düzenlenince
// DEĞİŞİR; kalem_id'si geçerli kalemlerden birine uymayan (ya da NULL olan) aktif bağ "yetim" sayılır.
// Yetim bağ İÇERİKLE (HKS ürün id + net kg) TEK bir boş kaleme eşlenebiliyorsa o kaleme atanır
// (belirsizse atanmaz). Eşlenemeyen yetim bağ YENİ taslağı ENGELLER (fail-closed: mükerrer rüsum).
// $kalici=true → eşleme bağ satırına kalem_id olarak yazılır (kolon varsa).
// Dönüş: harita [kalem_id => en son aktif bağ] (kalemsiz/tek kalemli beyanda: [0 => en son aktif bağ]),
// yetim [bağ satırları], kalemler.
function beyan_hks_kalem_bag_coz(int $beyan_id, ?array $kalemler = null, bool $kalici = false): array {
    $kalemler ??= beyan_kalemleri($beyan_id);
    $sonuc = ['harita' => [], 'yetim' => [], 'kalemler' => $kalemler];
    try {
        $st = db()->prepare("SELECT * FROM beyan_hks_bildirim
                             WHERE beyan_id = ? AND durum IN (" . beyan_hks_aktif_durumlar_sql() . ")
                             ORDER BY id ASC");
        $st->execute([$beyan_id]);
        $satirlar = $st->fetchAll();
    } catch (PDOException $e) { return $sonuc; }
    if (!$satirlar) return $sonuc;
    if (count($kalemler) < 2) {
        $sonuc['harita'] = [0 => $satirlar[count($satirlar) - 1]];
        return $sonuc;
    }
    $kalemIds = [];
    foreach ($kalemler as $k) $kalemIds[(int)($k['id'] ?? 0)] = true;
    $yetim = [];
    foreach ($satirlar as $r) {
        $kid = (int)($r['kalem_id'] ?? 0);
        if ($kid > 0 && isset($kalemIds[$kid])) $sonuc['harita'][$kid] = $r;   // ASC → sonuncu kazanır
        else $yetim[] = $r;
    }
    foreach ($yetim as $r) {
        $aday = [];
        foreach ($kalemler as $k) {
            $kid = (int)($k['id'] ?? 0);
            if ($kid <= 0 || isset($sonuc['harita'][$kid])) continue;
            if (trim((string)$k['hks_urun_id']) !== '' && trim((string)$k['hks_urun_id']) === trim((string)($r['urun_id'] ?? ''))
                && $k['net_kg'] !== null && abs((float)$k['net_kg'] - (float)($r['kg'] ?? 0)) < 0.0005) $aday[] = $kid;
        }
        if (count($aday) === 1) {
            $r['kalem_id'] = $aday[0];
            $sonuc['harita'][$aday[0]] = $r;
            if ($kalici) {
                try { db()->prepare("UPDATE beyan_hks_bildirim SET kalem_id = ? WHERE id = ?")->execute([$aday[0], (int)$r['id']]); }
                catch (PDOException $e) { /* kolon yok: bellek içi eşleme yeter */ }
            }
        } else {
            $sonuc['yetim'][] = $r;
        }
    }
    return $sonuc;
}

// kalem_id → son aktif bağ (yalnız aktif bağı olan kalemler). Kalemsiz/tek kalemli beyanda [0 => bağ].
function beyan_hks_kalem_durumlari(int $beyan_id, ?array $kalemler = null): array {
    return beyan_hks_kalem_bag_coz($beyan_id, $kalemler)['harita'];
}

// Kalem listesine hiçbir kalemle eşlenemeyen aktif bağlar (varsa yeni taslak açılmaz).
function beyan_hks_kalem_yetimler(int $beyan_id, ?array $kalemler = null): array {
    return beyan_hks_kalem_bag_coz($beyan_id, $kalemler)['yetim'];
}

// Beyan kalemleri DEĞİŞTİKTEN sonra (beyan_edit / Chrome köprüsü: beyan_kalem_kaydet'in ardından) çağrılır:
// yetim kalan bağları içerikle yeni kalem id'lerine KALICI eşler ve rozet özetini tazeler. Hata yutar.
function beyan_hks_kalem_senkron(int $beyan_id): void {
    try {
        beyan_hks_kalem_bag_coz($beyan_id, null, true);
        beyan_hks_durum_tazele($beyan_id);
    } catch (Throwable $e) {
        error_log('[beyan-hks] kalem senkron: ' . get_class($e));
    }
}

// Beyanın HKS durum ÖZETİ (hks_durum rozeti). Kalemsiz/tek kalemli: en son aktif bağın durumu (eskisi gibi).
// Kalemli: her kalem 'gonderildi' → 'gonderildi'; herhangi biri 'taslak' → 'taslak'; (taslak yok) herhangi
// biri 'silindi' → 'silindi'; bazı kalemlerde aktif bağ yok → 'kismi'. Hiç aktif bağ yok → null.
function beyan_hks_ozet_durum(int $beyan_id, ?array $kalemler = null): ?string {
    $c = beyan_hks_kalem_bag_coz($beyan_id, $kalemler);
    if (count($c['kalemler']) < 2) return $c['harita'][0]['durum'] ?? null;
    $tum = array_merge(array_values($c['harita']), $c['yetim']);
    if (!$tum) return null;
    $gonderilen = 0;
    foreach ($c['kalemler'] as $k) {
        if (($c['harita'][(int)$k['id']]['durum'] ?? '') === 'gonderildi') $gonderilen++;
    }
    if ($gonderilen === count($c['kalemler'])) return 'gonderildi';
    $durumlar = array_column($tum, 'durum');
    if (in_array('taslak', $durumlar, true)) return 'taslak';
    if (in_array('silindi', $durumlar, true)) return 'silindi';
    return 'kismi';
}

function beyan_hks_gecmis(int $beyan_id): array {
    try {
        $st = db()->prepare("SELECT * FROM beyan_hks_bildirim WHERE beyan_id = ? ORDER BY id DESC");
        $st->execute([$beyan_id]);
        return $st->fetchAll();
    } catch (PDOException $e) { return []; }
}

// Liste ekranındaki rozet için denormalize kolonu tazeler. Bağ tablosu tek
// doğruluk kaynağıdır; bu yalnız kopyadır, hata verirse akış durmaz.
function beyan_hks_durum_tazele(int $beyan_id): void {
    try {
        // v644: kalemli beyanda özet (gonderildi / taslak / silindi / kismi) — bkz. beyan_hks_ozet_durum()
        $st = db()->prepare("UPDATE customs_declarations SET hks_durum = ? WHERE id = ?");
        $st->execute([beyan_hks_ozet_durum($beyan_id), $beyan_id]);
    } catch (PDOException $e) {}
}

// "HKS GÖNDERİLDİ" olan beyan otomatik "YÜKLENDİ" olur (v390, sahip kararı): bildirim
// HKS'e gitti = sevkiyat yapıldı. Yalnız bekleyen durumlar taşınır; zaten kapalı
// (yüklendi/iptal/red) beyana DOKUNULMAZ — iptal/red'i sessizce ezmek yanlış olur.
// Hata yutar (HKS gönderim akışını asla kesmez); tek kaynak, iki çağıran:
// beyan_hks_taslak_isaretle('gonderildi') ve beyan_hks_bag_duzelt('gonderildi_isaretle').
function beyan_hks_gonderildi_yuklendi(int $beyan_id): void {
    if ($beyan_id <= 0) return;
    try {
        // v644: kalemli beyan YALNIZ tüm kalemler gönderilince YÜKLENDİ olur (kısmi gönderimde değil).
        if (beyan_kalemli_mi($beyan_id) && beyan_hks_ozet_durum($beyan_id) !== 'gonderildi') return;
        $st = db()->prepare("SELECT status FROM customs_declarations WHERE id = ? AND deleted_at IS NULL");
        $st->execute([$beyan_id]);
        $eski = $st->fetchColumn();
        if ($eski === false || in_array((string)$eski, beyan_kapali_durumlar(), true)) return;
        $user = function_exists('current_user') ? current_user() : null;
        $uid  = (int)($user['id'] ?? 0);
        db()->prepare("UPDATE customs_declarations SET status = 'yuklendi', updated_by = ?, updated_at = CURRENT_TIMESTAMP
                       WHERE id = ? AND deleted_at IS NULL")
            ->execute([$uid > 0 ? $uid : null, $beyan_id]);
        audit_log_event('beyan_status_change', 'declarations', $beyan_id,
            ['status' => (string)$eski], ['status' => 'yuklendi', 'otomatik' => 'hks_gonderildi']);
    } catch (Throwable $e) {
        error_log('[beyan-hks] otomatik yuklendi yapilamadi: ' . $e->getMessage());
    }
}

function beyan_hks_durum_etiket(?string $durum): string {
    return [
        'taslak'     => 'HKS TASLAK',
        'gonderildi' => 'HKS GÖNDERİLDİ',
        'hata'       => 'HKS HATA',
        'iptal'      => 'HKS İPTAL',
        'silindi'    => 'HKS TASLAK SİLİNDİ',
        'kismi'      => 'HKS KISMİ',   // v644: kalemli beyanda yalnız bazı kalemler bildirilmiş
    ][$durum ?? ''] ?? '';
}

// Türkçe büyük/küçük harf duyarsız normalize — halkayit/taslak_lib.php'deki
// hks_tr_normalize() ve app.html'deki trNorm() ile AYNI dönüşüm olmalıdır
// (PHP'nin mb_strtolower'ı İ→i, I→ı ayrımını yapmaz).
function hks_eslesme_norm(string $s): string {
    $s = str_replace(['İ', 'I'], ['i', 'ı'], trim($s));
    return mb_strtolower($s, 'UTF-8');
}

// Öğrenilmiş eşlemeyi okur. Bulunamazsa null — modal o zaman boş seçim gösterir.
function hks_eslesme_bul(string $tip, string $kaynak): ?array {
    $norm = hks_eslesme_norm($kaynak);
    if ($norm === '') return null;
    try {
        $st = db()->prepare("SELECT hks_id, hks_ad FROM hks_eslesme WHERE tip = ? AND kaynak_norm = ?");
        $st->execute([$tip, $norm]);
        return $st->fetch() ?: null;
    } catch (PDOException $e) { return null; }
}

// Kullanıcının modalde yaptığı seçimi öğrenir. Yazamazsa sessizce geçer —
// eşleme bir KOLAYLIKTIR, bildirimin doğruluğuna etki etmez.
function hks_eslesme_yaz(string $tip, string $kaynak, string $hks_id, string $hks_ad): void {
    $norm = hks_eslesme_norm($kaynak);
    if ($norm === '' || $hks_id === '') return;
    // TAŞINABİLİR upsert — `ON DUPLICATE KEY UPDATE` MySQL'e özgüdür ve
    // testlerdeki SQLite'ta sessizce başarısız oluyordu (öğrenme hiç
    // doğrulanamıyordu). Önce UPDATE, tutmazsa INSERT; yarışta INSERT
    // benzersiz anahtardan patlarsa tekrar UPDATE denenir.
    try {
        $up = db()->prepare("UPDATE hks_eslesme
                             SET hks_id = ?, hks_ad = ?, kullanim = kullanim + 1, updated_at = NOW()
                             WHERE tip = ? AND kaynak_norm = ?");
        $up->execute([$hks_id, $hks_ad, $tip, $norm]);
        if ($up->rowCount() > 0) return;

        try {
            db()->prepare("INSERT INTO hks_eslesme (tip, kaynak_norm, hks_id, hks_ad, kullanim, updated_at)
                           VALUES (?,?,?,?,1,NOW())")
               ->execute([$tip, $norm, $hks_id, $hks_ad]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') throw $e;   // yalnız çakışmada
            $up->execute([$hks_id, $hks_ad, $tip, $norm]);
        }
    } catch (PDOException $e) {}
}

// Bir HKS taslağının akıbetini bağ tablosuna işler. halkayit/api.php içinden
// çağrılır (gönderim başarılı → 'gonderildi', taslak silindi → 'iptal').
// SESSİZ ve HATA YUTAR: köprü tablosundaki bir sorun, geri alınamaz HKS
// gönderim akışını ASLA kesmemelidir.
//
// `$ek['beyanId']` (taslağın `ortak.kaynak.beyanId` izi) YEDEK yoldur: taslak
// id'si bağla tutmazsa (ör. bağ kurulmadan önce Hal Kayıt'ta düzenlenmiş eski
// bir taslak) YALNIZ gönderimde, beyanın aktif bağı yoksa en son bağ satırı
// sonuçlandırılır. Silmede yedek yol KULLANILMAZ — başka bir taslağın bağını
// yanlışlıkla kapatmasın.
function beyan_hks_taslak_isaretle(string $taslak_id, string $durum, array $ek = []): void {
    if ($taslak_id === '') return;
    beyan_hks_taslak_isaretle_beyan($taslak_id, $durum, $ek);
    // v498: beyansız yükleme kaydı AYRI ve BAĞIMSIZ güncellenir — beyan bağı
    // bulunmasa (return) bile çalışır. Tablo yoksa sessiz geçer.
    beyansiz_taslak_isaretle($taslak_id, $durum, $ek);
}

function beyan_hks_taslak_isaretle_beyan(string $taslak_id, string $durum, array $ek): void {
    try {
        $st = db()->prepare("SELECT id, beyan_id FROM beyan_hks_bildirim
                             WHERE taslak_id = ? AND durum = 'taslak' ORDER BY id DESC LIMIT 1");
        $st->execute([$taslak_id]);
        $row = $st->fetch();
        $beyanId = (int)($ek['beyanId'] ?? 0);
        $kalemId = (int)($ek['kalemId'] ?? 0);   // v644: ortak.kaynak.kalemId (kalemli beyan)
        if (!$row && $durum === 'gonderildi' && $beyanId > 0) {
            if ($kalemId > 0) {
                // Kalemli beyan: yedek yol kalemId ile eşleşir (beyanın başka kalemine dokunmaz).
                $ak = beyan_hks_aktif($beyanId, $kalemId);
                if ($ak && $ak['durum'] === 'gonderildi') return;
                $st = db()->prepare("SELECT id, beyan_id FROM beyan_hks_bildirim
                                     WHERE beyan_id = ? AND kalem_id = ? ORDER BY id DESC LIMIT 1");
                $st->execute([$beyanId, $kalemId]);
            } elseif (beyan_kalemli_mi($beyanId)) {
                return;   // kalemli beyanda kaynak.beyanId yedek yolu KULLANILMAZ (yanlış kalemi sonuçlandırırdı)
            } else {
                $ak = beyan_hks_aktif($beyanId);
                if ($ak && $ak['durum'] === 'gonderildi') return;   // zaten sonuçlanmış
                $st = db()->prepare("SELECT id, beyan_id FROM beyan_hks_bildirim
                                     WHERE beyan_id = ? ORDER BY id DESC LIMIT 1");
                $st->execute([$beyanId]);
            }
            $row = $st->fetch();
        }
        if (!$row) return;
        $up = db()->prepare("UPDATE beyan_hks_bildirim
                             SET durum = ?, gonderim_id = ?, hata_metni = ?, updated_at = NOW()
                             WHERE id = ?");
        $up->execute([$durum, $ek['gonderim_id'] ?? null, $ek['hata_metni'] ?? null, (int)$row['id']]);
        beyan_hks_durum_tazele((int)$row['beyan_id']);
        if ($durum === 'gonderildi') beyan_hks_gonderildi_yuklendi((int)$row['beyan_id']);
    } catch (PDOException $e) {
        error_log('[beyan-hks] bag guncellenemedi: ' . $e->getMessage());
    }
}

// v498 — beyansiz_yukleme satırının akıbeti. taslak_id eşleşirse o satır;
// yalnız GÖNDERİMDE ve eşleşme yoksa `$ek['beyansizId']` yedeği (yalnız hâlâ
// durum='taslak' olan satır). Sonuç 'gonderildi' | 'silindi' (diğer değer yok sayılır).
function beyansiz_taslak_isaretle(string $taslak_id, string $durum, array $ek = []): void {
    if ($taslak_id === '' || !in_array($durum, ['gonderildi', 'silindi'], true)) return;
    try {
        $gid = isset($ek['gonderim_id']) ? (string)$ek['gonderim_id'] : null;
        $hata = isset($ek['hata_metni']) ? (string)$ek['hata_metni'] : null;
        $up = db()->prepare("UPDATE beyansiz_yukleme
                             SET durum = ?, gonderim_id = ?, hata_metni = ?, updated_at = NOW()
                             WHERE taslak_id = ? AND durum = 'taslak'");
        $up->execute([$durum, $gid, $hata, $taslak_id]);
        if ($up->rowCount() === 0 && $durum === 'gonderildi') {
            $bid = (int)($ek['beyansizId'] ?? 0);
            if ($bid > 0) {
                db()->prepare("UPDATE beyansiz_yukleme
                               SET durum = 'gonderildi', gonderim_id = ?, hata_metni = ?, updated_at = NOW()
                               WHERE id = ? AND durum = 'taslak'")
                    ->execute([$gid, $hata, $bid]);
            }
        }
    } catch (Throwable $e) {
        // tablo yok / kolon yok → sessiz; HKS akışı asla kesilmez
    }
}

// Hal Kayıt'ta "Düzenle": SPA yeni taslağı kaydedip ESKİSİNİ siler (yeni id).
// Eskiden silme bağı `iptal`e çekiyor, yeni taslak ise beyana hiç bağlanmıyordu
// → gönderilse bile beyan "bildirim yapılmadı" görünüyordu. Bağ silmeden ÖNCE
// yeni taslağa taşınır; ardından gelen silme artık eşleşecek bağ bulamaz.
// Hata yutar — köprü sorunu HKS akışını kesmez.
function beyan_hks_taslak_tasi(string $eski_id, string $yeni_id): void {
    if ($eski_id === '' || $yeni_id === '' || $eski_id === $yeni_id) return;
    try {
        db()->prepare("UPDATE beyan_hks_bildirim SET taslak_id = ?, updated_at = NOW()
                       WHERE taslak_id = ? AND durum = 'taslak'")
            ->execute([$yeni_id, $eski_id]);
    } catch (PDOException $e) {
        error_log('[beyan-hks] bag tasinamadi: ' . $e->getMessage());
    }
    // v498: beyansız yükleme satırı da yeni taslak id'sine taşınır (ayrı UPDATE).
    try {
        db()->prepare("UPDATE beyansiz_yukleme SET taslak_id = ?, updated_at = NOW()
                       WHERE taslak_id = ? AND durum = 'taslak'")
            ->execute([$yeni_id, $eski_id]);
    } catch (Throwable $e) {}
}

// Beyanın bildirim bağına yapılabilecek ELLE düzeltmeler (beyan_edit.php).
// 'gonderildi_isaretle' → aktif bağ yokken beyanı "bildirildi" sayar (HKS'e
//   başka yoldan / bağ kopmuş bir taslakla gönderilmiş beyanlar için).
// 'tekrar_aktif'        → yalnız `silindi` bağı `iptal`e çeker; beyan yeniden
//   "Bildirim Yap"a açılır. `gonderildi` ve `taslak` bilerek açılamaz:
//   gönderilmiş bildirim geri alınamaz, bekleyen taslak Hal Kayıt'tan silinir.
// Dönüş: hata mesajı ya da null (başarı). Audit çağıran sayfadadır.
//
// v644 KAPSAM (kalemli beyan, ≥2 kalem): işlem KALEM BAŞINA çalışır. $kalem_id verilirse yalnız o kalem;
// null ise 'tekrar_aktif' = beyanın TÜM silinmiş kalem bağlarını, 'gonderildi_isaretle' = aktif bağı
// OLMAYAN tüm kalemleri kapsar. Kalem bağ kolonu (kalem_id) kurulu değilse kalemli işaretleme reddedilir.
function beyan_hks_bag_duzelt(int $beyan_id, string $islem, int $user_id, ?int $kalem_id = null): ?string {
    $kalemler = beyan_kalemleri($beyan_id);
    if (count($kalemler) >= 2) return beyan_hks_bag_duzelt_kalemli($beyan_id, $islem, $user_id, $kalem_id, $kalemler);
    $aktif = beyan_hks_aktif($beyan_id);
    try {
        if ($islem === 'tekrar_aktif') {
            if (!$aktif || $aktif['durum'] !== 'silindi') {
                return 'Yalnız taslağı silinmiş bildirim tekrar aktif edilebilir.';
            }
            db()->prepare("UPDATE beyan_hks_bildirim SET durum = 'iptal', hata_metni = ?, updated_at = NOW()
                           WHERE id = ?")
                ->execute(['Tekrar aktif edildi (beyan düzenleme ekranından).', (int)$aktif['id']]);
        } elseif ($islem === 'gonderildi_isaretle') {
            if ($aktif) return 'Bu beyanın zaten aktif bir bildirimi var.';
            $b = db()->prepare("SELECT * FROM customs_declarations WHERE id = ?");
            $b->execute([$beyan_id]);
            $beyan = $b->fetch();
            if (!$beyan) return 'Beyan bulunamadı.';
            $son = beyan_hks_gecmis($beyan_id)[0] ?? null;
            $gid = beyan_hks_gonderim_bul($beyan, $son);
            $not = 'Elle "gönderildi" olarak işaretlendi.' . ($gid ? '' : ' (Eşleşen HKS gönderimi bulunamadı.)');
            if ($son) {
                db()->prepare("UPDATE beyan_hks_bildirim SET durum = 'gonderildi', gonderim_id = ?,
                                      hata_metni = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$gid, $not, (int)$son['id']]);
            } else {
                db()->prepare("INSERT INTO beyan_hks_bildirim
                    (beyan_id, hks_firma_id, gonderim_id, durum, urun_id, urun_ad, ulke_id, ulke_ad,
                     plaka, kg, hata_metni, created_by, created_at)
                    VALUES (?,?,?,'gonderildi',?,?,?,?,?,?,?,?,NOW())")
                    ->execute([$beyan_id, $beyan['hks_firma_id'] ?: null, $gid,
                        $beyan['hks_urun_id'] ?: null, $beyan['hks_urun_ad'] ?: null,
                        $beyan['hks_ulke_id'] ?: null, $beyan['hks_ulke_ad'] ?: null,
                        $beyan['vehicle_plate'] ?: null, $beyan['net_kg'], $not, $user_id ?: null]);
            }
        } else {
            return 'Geçersiz işlem.';
        }
    } catch (PDOException $e) {
        return 'Bildirim bağı güncellenemedi.';
    }
    beyan_hks_durum_tazele($beyan_id);
    if ($islem === 'gonderildi_isaretle') beyan_hks_gonderildi_yuklendi($beyan_id);
    return null;
}

// v644 — beyan_hks_bag_duzelt'in kalemli beyan dalı (bkz. KAPSAM notu).
function beyan_hks_bag_duzelt_kalemli(int $beyan_id, string $islem, int $user_id, ?int $kalem_id, array $kalemler): ?string {
    $kalemIds = array_map(fn($k) => (int)$k['id'], $kalemler);
    if ($kalem_id !== null && !in_array($kalem_id, $kalemIds, true)) return 'Kalem bulunamadı.';
    $c = beyan_hks_kalem_bag_coz($beyan_id, $kalemler, true);
    $hedefler = $kalem_id !== null ? [$kalem_id] : $kalemIds;
    try {
        if ($islem === 'tekrar_aktif') {
            $n = 0;
            $up = db()->prepare("UPDATE beyan_hks_bildirim SET durum = 'iptal', hata_metni = ?, updated_at = NOW() WHERE id = ?");
            foreach ($hedefler as $kid) {
                $r = $c['harita'][$kid] ?? null;
                if ($r && $r['durum'] === 'silindi') {
                    $up->execute(['Tekrar aktif edildi (beyan düzenleme ekranından).', (int)$r['id']]);
                    $n++;
                }
            }
            if ($kalem_id === null) {
                foreach ($c['yetim'] as $r) {
                    if ($r['durum'] === 'silindi') {
                        $up->execute(['Tekrar aktif edildi (beyan düzenleme ekranından).', (int)$r['id']]);
                        $n++;
                    }
                }
            }
            if ($n === 0) return 'Yalnız taslağı silinmiş bildirim tekrar aktif edilebilir.';
        } elseif ($islem === 'gonderildi_isaretle') {
            if (!beyan_kalem_bag_kolonu_var()) return 'Kalem bağ kolonu kurulu değil (migrate.php › Beyan Kalemleri) — kalemli beyan elle işaretlenemez.';
            if ($c['yetim']) return 'Kalemlerle eşleşmeyen bildirim bağı var — önce beyan kalemleri ile bildirim geçmişi gözden geçirilmeli.';
            $bos = array_values(array_filter($hedefler, fn($kid) => !isset($c['harita'][$kid])));
            if (!$bos) return $kalem_id !== null ? 'Bu kalemin zaten aktif bir bildirimi var.' : 'Bu beyanın tüm kalemleri için zaten aktif bildirim var.';
            $b = db()->prepare("SELECT * FROM customs_declarations WHERE id = ?");
            $b->execute([$beyan_id]);
            $beyan = $b->fetch();
            if (!$beyan) return 'Beyan bulunamadı.';
            $son = db()->prepare("SELECT * FROM beyan_hks_bildirim WHERE beyan_id = ? AND kalem_id = ? ORDER BY id DESC LIMIT 1");
            foreach ($bos as $kid) {
                $k = null;
                foreach ($kalemler as $x) if ((int)$x['id'] === $kid) { $k = $x; break; }
                $son->execute([$beyan_id, $kid]);
                $sonSatir = $son->fetch() ?: null;
                $gid = beyan_hks_gonderim_bul($beyan, ['hks_firma_id' => $beyan['hks_firma_id'] ?? '', 'plaka' => $beyan['vehicle_plate'] ?? '',
                    'urun_ad' => $k['hks_urun_ad'] ?? '', 'created_at' => $sonSatir['created_at'] ?? ($beyan['created_at'] ?? '2000-01-01')]);
                $not = 'Elle "gönderildi" olarak işaretlendi.' . ($gid ? '' : ' (Eşleşen HKS gönderimi bulunamadı.)');
                if ($sonSatir) {
                    db()->prepare("UPDATE beyan_hks_bildirim SET durum = 'gonderildi', gonderim_id = ?, hata_metni = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([$gid, $not, (int)$sonSatir['id']]);
                } else {
                    db()->prepare("INSERT INTO beyan_hks_bildirim
                        (beyan_id, kalem_id, hks_firma_id, gonderim_id, durum, urun_id, urun_ad, ulke_id, ulke_ad,
                         plaka, kg, hata_metni, created_by, created_at)
                        VALUES (?,?,?,?,'gonderildi',?,?,?,?,?,?,?,?,NOW())")
                        ->execute([$beyan_id, $kid, $beyan['hks_firma_id'] ?: null, $gid,
                            ($k['hks_urun_id'] ?? '') ?: null, ($k['hks_urun_ad'] ?? '') ?: null,
                            $beyan['hks_ulke_id'] ?: null, $beyan['hks_ulke_ad'] ?: null,
                            $beyan['vehicle_plate'] ?: null, $k['net_kg'] ?? null, $not, $user_id ?: null]);
                }
            }
        } else {
            return 'Geçersiz işlem.';
        }
    } catch (PDOException $e) {
        return 'Bildirim bağı güncellenemedi.';
    }
    beyan_hks_durum_tazele($beyan_id);
    if ($islem === 'gonderildi_isaretle') beyan_hks_gonderildi_yuklendi($beyan_id);
    return null;
}

// Beyana karşılık gelen HKS gönderimini BİLGİ amaçlı arar: aynı firma + plaka,
// bağ kaydından (yoksa beyandan) sonra; TEK aday varsa id'si döner. Bulamazsa
// ya da birden çok aday varsa null — tahmin yazılmaz.
function beyan_hks_gonderim_bul(array $beyan, ?array $bag): ?string {
    $firma = (string)($bag['hks_firma_id'] ?? $beyan['hks_firma_id'] ?? '');
    $plaka = (string)($bag['plaka'] ?? $beyan['vehicle_plate'] ?? '');
    $urun  = (string)($bag['urun_ad'] ?? $beyan['hks_urun_ad'] ?? '');
    if ($firma === '' || $plaka === '') return null;
    $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    try {
        $st = db()->prepare("SELECT id FROM `{$on}gonderilenler`
                             WHERE firma_id = ? AND REPLACE(UPPER(plaka), ' ', '') = ?
                               AND (? = '' OR urun_ad = ?) AND zaman >= ?
                             ORDER BY zaman ASC LIMIT 2");
        $st->execute([$firma, beyan_plaka_normalize($plaka), $urun, $urun,
                      (string)($bag['created_at'] ?? $beyan['created_at'] ?? '2000-01-01')]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (string)$ids[0] : null;
    } catch (PDOException $e) { return null; }
}

// =============================================================================
// HKS KATALOĞU VE EŞLEŞTİRME YARDIMCILARI (bb_*) — Sprint Beyan-Bildirim-01
// =============================================================================
// Bunlar İKİ yerden kullanılır: beyan formları (kalıcı eşleştirme alanları) ve
// api_beyan_bildirim.php (taslak oluşturma). Bu yüzden helpers.php'de dururlar;
// halkayit modülünü yüklemeden, salt-okunur çalışırlar.
// ── Katalog listeleri (ÖNBELLEKTEN — canlı servise gidilmez) ──────────────
// "ALIM" bildirim türleri (Satın Alım / Üreticiden Sevk Alım) bu listeden
// KASITLI olarak ÇIKARILIR. Gerekçe — kozmetik değil, doğruluk:
//   • İkisi de REFERANSSIZ bildirimdir: künye kullanılmaz, malın tam tanımı
//     (nitelik, cins, üretim şekli/ili/ilçesi/beldesi...) girilir. Beyan
//     ekranından PLAN TASLAĞI yazılır — bu alanların hiçbirini taşımaz.
//   • "Üreticiden Sevk Alım"ı HKS zaten "İhracat" sıfatıyla reddediyor
//     ("İhracat Üreticiden Sevk Alım bildirimi yapamaz") — app.html de aynı
//     gerekçeyle gizliyor (URETICI_SEVK_GIZLE).
//   • Beyan akışı bir İHRACAT akışıdır (yurt dışı + ülke + fiyat); alım türü
//     seçilebilse kullanıcı ancak gönderim anında, anlaşılmaz bir hatayla
//     karşılaşırdı.
// Türlerin TÜM iş kuralları halkayit tarafında YERİNDE DURUYOR; burada yalnız
// bu ekranda seçilemiyorlar. Alım bildirimi Hal Kayıt panelinden yapılır.
function bb_alim_turu_mu(string $ad): bool {
    $n = hks_eslesme_norm($ad);
    return strpos($n, 'alım') !== false || strpos($n, 'alim') !== false;
}

// HKS katalog önbelleğini okur. `hks_kv` halkayit modülünün tablosudur ama
// AYNI veritabanındadır (halkayit/config.php DB_* sabitlerini devralır), bu
// yüzden panelin kendi db()'si ile SALT-OKUNUR okunur — beyan formları için
// halkayit/hks_soap.php'yi (1100+ satır) yüklemeye gerek kalmaz.
// Tablo öneki halkayit/config.php'deki HKS_TABLO_ON ile aynı olmalıdır; o
// dosya yüklüyse sabit kullanılır, değilse varsayılan 'hks_' geçerlidir.
function bb_listeler_cache(): ?array {
    $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    try {
        $st = db()->prepare("SELECT deger FROM `{$on}kv` WHERE anahtar = 'listeler_cache'");
        $st->execute();
        $ham = $st->fetchColumn();
        if ($ham === false) return null;
        $j = json_decode((string)$ham, true);
        return is_array($j) ? $j : null;
    } catch (PDOException $e) { return null; }   // tablo yoksa özellik pasif
}

function bb_katalog(): array {
    $cache = bb_listeler_cache();
    if (!is_array($cache) || empty($cache['urunler'])) return [];
    $sade = fn($l) => array_map(
        fn($x) => ['id' => (string)($x['id'] ?? ''), 'ad' => (string)($x['ad'] ?? '')],
        array_values((array)$l)
    );
    $turler = array_values(array_filter($sade($cache['bildirimTurleri'] ?? []),
        fn($x) => !bb_alim_turu_mu($x['ad'])));

    return [
        'urunler'         => $sade($cache['urunler']         ?? []),
        'ulkeler'         => $sade($cache['ulkeler']         ?? []),
        'sifatlar'        => $sade($cache['sifatlar']        ?? []),
        'bildirimTurleri' => $turler,
        'isletmeTurleri'  => $sade($cache['isletmeTurleri']  ?? []),
        'zaman'           => (string)($cache['zaman'] ?? ''),
    ];
}

// Varsayılan sıfat / bildirim türü — app.html'deki kuralın AYNASI
// (bkz. listeleriUygula: sıfat "İhracat", tür "Satış").
// "Son kullanılan"dan okunmaz: hks_kv'deki `sonlar_<firmaId>` kaydı yalnız
// plaka/ülke/ürün/karşı taraf tutar, sıfat ve tür orada YOKTUR. Kural tabanlı
// varsayılan hem deterministiktir hem de kullanıcının Hal Kayıt ekranında
// gördüğü seçimle birebir aynıdır.
function bb_varsayilanlar(array $katalog): array {
    $ihracat = '';
    foreach ($katalog['sifatlar'] as $x) {
        if (strpos(hks_eslesme_norm($x['ad']), 'ihracat') !== false) { $ihracat = $x['id']; break; }
    }
    // "Satış" — içinde satış/satis geçen ama alım/alim GEÇMEYEN tür.
    // (Alım türleri zaten listeden çıkarıldı; koşul yine de app.html ile
    // birebir tutuluyor ki iki taraf ayrışmasın.)
    $satis = '';
    foreach ($katalog['bildirimTurleri'] as $x) {
        $n = hks_eslesme_norm($x['ad']);
        $satisMi = (strpos($n, 'satış') !== false || strpos($n, 'satis') !== false)
                   && strpos($n, 'alım') === false && strpos($n, 'alim') === false;
        if ($satisMi) { $satis = $x['id']; break; }
    }
    return ['sifatId' => $ihracat, 'bildirimTuruId' => $satis];
}

// Son kullanılan HKS firması — birden fazla firma varsa her seferinde
// seçtirmemek için. Yalnızca bir KOLAYLIKTIR: kullanıcı modalde değiştirebilir
// ve seçim her zaman açıkça görünür.
const BB_SON_FIRMA_KEY = 'beyan_bildirim_son_firma';
function bb_son_firma(): string {
    $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    try {
        $st = db()->prepare("SELECT deger FROM `{$on}kv` WHERE anahtar = ?");
        $st->execute([BB_SON_FIRMA_KEY]);
        $ham = $st->fetchColumn();
        $v = $ham === false ? '' : json_decode((string)$ham, true);
        return is_string($v) ? $v : '';
    } catch (PDOException $e) { return ''; }
}
function bb_son_firma_yaz(string $firmaId): void {
    if ($firmaId === '') return;
    $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    try {
        $st = db()->prepare("REPLACE INTO `{$on}kv` (anahtar, deger) VALUES (?, ?)");
        $st->execute([BB_SON_FIRMA_KEY, json_encode($firmaId, JSON_UNESCAPED_UNICODE)]);
    } catch (PDOException $e) {}
}

// Serbest metni katalogda arar: önce öğrenilmiş eşleme, sonra TAM ad eşleşmesi.
// KISMİ (substring) eşleşme KASITLI OLARAK YAPILMAZ — "Üretici" ile "Üretici
// Birliği" farklı kayıtlardır ve yanlış tahmin geri alınamaz bir bildirime
// dönüşür. Bulunamazsa kullanıcı modalde kendisi seçer.
// $ogrenilenAra=false → `hks_eslesme` SORGUSU YAPILMAZ. Ham metin taraması
// onlarca aday üretir ve o adaylar zaten hiç ÖĞRENİLMEZ; her biri için sorgu
// açmak sayfa başına düzinelerce gereksiz sorgu demekti.
function bb_tahmin(string $tip, string $metin, array $liste, bool $ogrenilenAra = true): array {
    $metin = trim($metin);
    if ($metin === '') return ['id' => '', 'ad' => '', 'kaynak' => 'yok'];

    if ($ogrenilenAra) {
        $ogrenilen = hks_eslesme_bul($tip, $metin);
        if ($ogrenilen) {
            return ['id' => (string)$ogrenilen['hks_id'], 'ad' => (string)$ogrenilen['hks_ad'], 'kaynak' => 'ogrenilen'];
        }
    }
    $norm = hks_eslesme_norm($metin);
    foreach ($liste as $x) {
        if (hks_eslesme_norm((string)$x['ad']) === $norm) {
            return ['id' => (string)$x['id'], 'ad' => (string)$x['ad'], 'kaynak' => 'katalog'];
        }
    }

    // ÜLKE: katalog Türkçe, beyan metni İngilizce. Olgusal ad karşılığı
    // tablosundan Türkçe ad(lar)ı bulup KATALOGDA tam ad eşleşmesi aranır —
    // id yine katalogdan gelir, tablodan DEĞİL.
    if ($tip === 'ulke') {
        foreach (bb_ulke_karsiligi($metin) as $trAd) {
            $trNorm = hks_eslesme_norm($trAd);
            foreach ($liste as $x) {
                if (hks_eslesme_norm((string)$x['ad']) === $trNorm) {
                    return ['id' => (string)$x['id'], 'ad' => (string)$x['ad'], 'kaynak' => 'ad_karsiligi'];
                }
            }
        }
    }
    // ÜRÜN: elle yazılan kısa ad ("Kapya") katalogdaki uzun adla ("Biber Salçalık (Kapya)")
    // eşleşsin. Yalnız TEK aday kalırsa seçilir (v343); belirsizse boş.
    if ($tip === 'urun') {
        $b = bb_urun_benzer($metin, $liste);
        if ($b) return ['id' => (string)$b['id'], 'ad' => (string)$b['ad'], 'kaynak' => 'benzer'];
    }
    return ['id' => '', 'ad' => '', 'kaynak' => 'yok'];
}

// Benzer ürün adı: sorgunun TÜM sözcükleri (≥3 harf, TR-duyarsız, noktalama ayrıcı) katalog adının
// sözcüklerinden biriyle AYNI ya da onun öneki ise aday sayılır. En az fazla sözcüğü olan aday kazanır;
// beraberlikte (belirsiz) null döner — id uydurulmaz. Bildirim yine taslağa düşer, kullanıcı görür.
function bb_urun_benzer(string $metin, array $liste): ?array {
    $tok = function (string $x): array {
        $x = hks_eslesme_norm($x);
        $x = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $x);
        return array_values(array_filter(explode(' ', (string)$x), fn($t) => $t !== ''));
    };
    $q = array_values(array_filter($tok($metin), fn($t) => mb_strlen($t, 'UTF-8') >= 3));
    if (!$q) return null;
    $adaylar = [];
    foreach ($liste as $x) {
        $ct = $tok((string)$x['ad']);
        if (!$ct) continue;
        $tamam = true;
        foreach ($q as $qt) {
            $bulundu = false;
            foreach ($ct as $c) {
                if ($c === $qt || (mb_strlen($qt, 'UTF-8') >= 4 && str_starts_with($c, $qt))) { $bulundu = true; break; }
            }
            if (!$bulundu) { $tamam = false; break; }
        }
        if ($tamam) $adaylar[] = ['x' => $x, 'fazla' => count($ct) - count($q)];
    }
    if (!$adaylar) return null;
    usort($adaylar, fn($a, $b) => $a['fazla'] <=> $b['fazla']);
    if (count($adaylar) > 1 && $adaylar[0]['fazla'] === $adaylar[1]['fazla']) return null;
    return $adaylar[0]['x'];
}


// Beyana bağlı yükleme planı — ülke ve (plaka boşsa) plaka için ikincil kaynak.
function bb_bagli_plan(array $beyan): ?array {
    if (empty($beyan['loading_record_id'])) return null;
    $st = db()->prepare("SELECT id, parti_no, on_plaka, arka_plaka, gidecek_ulke, alici, urun
                         FROM loading_records WHERE id = ?");
    $st->execute([(int)$beyan['loading_record_id']]);
    return $st->fetch() ?: null;
}

// ── ÜLKE ADI KÖPRÜSÜ (yabancı ad → Türkçe karşılık) ──────────────────────
// HKS kataloğu TÜRKÇEDİR ("Rusya"); beyan metni ise gümrük evrakından
// geldiği için İNGİLİZCEDİR ("RUSSIA", "RUSSIAN FEDERATION"). İkisi tam ad
// eşleşmesiyle hiç karşılaşmıyordu.
//
// Bu bir TAHMİN DEĞİL, olgusal bir ad karşılığı tablosudur: "Russia" ile
// "Rusya" aynı ülkenin iki dildeki adıdır. Bulanık/parçalı eşleştirme
// (edit-distance, alt-dize) BİLEREK YOK — "Niger/Nigeria" gibi çiftlerde
// sessizce yanlış ülke seçtirirdi.
//
// Tablo Türkçe ADLARI döndürür, HKS id'si DEĞİL — id her zaman canlı
// katalogdan, tam ad eşleşmesiyle bulunur. Katalog farklı bir yazım
// kullanıyorsa (ör. "Rusya Federasyonu") her karşılık için birden çok
// Türkçe aday verilir ve sırayla denenir. Katalogda hiçbiri yoksa eşleşme
// OLMAZ — uydurma id üretilmez.
function bb_ulke_adi_karsiliklari(): array {
    return [
        'russia' => ['Rusya', 'Rusya Federasyonu'],
        'russian federation' => ['Rusya', 'Rusya Federasyonu'],
        'rossiya' => ['Rusya', 'Rusya Federasyonu'],
        'ukraine' => ['Ukrayna'], 'ukraina' => ['Ukrayna'],
        'belarus' => ['Belarus', 'Beyaz Rusya'],
        'kazakhstan' => ['Kazakistan'], 'kazakstan' => ['Kazakistan'],
        'georgia' => ['Gürcistan'], 'gruziya' => ['Gürcistan'],
        'azerbaijan' => ['Azerbaycan'],
        'moldova' => ['Moldova'], 'republic of moldova' => ['Moldova'],
        'uzbekistan' => ['Özbekistan'], 'turkmenistan' => ['Türkmenistan'],
        'kyrgyzstan' => ['Kırgızistan'], 'tajikistan' => ['Tacikistan'],
        'romania' => ['Romanya'], 'bulgaria' => ['Bulgaristan'],
        'greece' => ['Yunanistan'], 'serbia' => ['Sırbistan'],
        'croatia' => ['Hırvatistan'], 'slovenia' => ['Slovenya'],
        'bosnia and herzegovina' => ['Bosna Hersek'], 'kosovo' => ['Kosova'],
        'albania' => ['Arnavutluk'], 'north macedonia' => ['Kuzey Makedonya', 'Makedonya'],
        'macedonia' => ['Makedonya', 'Kuzey Makedonya'], 'montenegro' => ['Karadağ'],
        'hungary' => ['Macaristan'], 'poland' => ['Polonya'],
        'czechia' => ['Çekya', 'Çek Cumhuriyeti'], 'czech republic' => ['Çek Cumhuriyeti', 'Çekya'],
        'slovakia' => ['Slovakya'], 'austria' => ['Avusturya'],
        'germany' => ['Almanya'], 'deutschland' => ['Almanya'],
        'netherlands' => ['Hollanda'], 'holland' => ['Hollanda'],
        'belgium' => ['Belçika'], 'france' => ['Fransa'], 'italy' => ['İtalya'],
        'spain' => ['İspanya'], 'portugal' => ['Portekiz'],
        'united kingdom' => ['Birleşik Krallık', 'İngiltere'],
        'great britain' => ['Birleşik Krallık', 'İngiltere'], 'england' => ['İngiltere', 'Birleşik Krallık'],
        'ireland' => ['İrlanda'], 'switzerland' => ['İsviçre'],
        'sweden' => ['İsveç'], 'norway' => ['Norveç'], 'denmark' => ['Danimarka'],
        'finland' => ['Finlandiya'], 'lithuania' => ['Litvanya'],
        'latvia' => ['Letonya'], 'estonia' => ['Estonya'],
        'saudi arabia' => ['Suudi Arabistan'],
        'united arab emirates' => ['Birleşik Arap Emirlikleri'], 'uae' => ['Birleşik Arap Emirlikleri'],
        'qatar' => ['Katar'], 'kuwait' => ['Kuveyt'], 'bahrain' => ['Bahreyn'],
        'oman' => ['Umman'], 'iraq' => ['Irak'], 'jordan' => ['Ürdün'],
        'lebanon' => ['Lübnan'], 'israel' => ['İsrail'], 'egypt' => ['Mısır'],
        'libya' => ['Libya'], 'morocco' => ['Fas'], 'tunisia' => ['Tunus'],
        'algeria' => ['Cezayir'], 'iran' => ['İran'],
        'united states' => ['Amerika Birleşik Devletleri', 'ABD'],
        'united states of america' => ['Amerika Birleşik Devletleri', 'ABD'],
        'usa' => ['Amerika Birleşik Devletleri', 'ABD'],
        'canada' => ['Kanada'], 'china' => ['Çin'], 'india' => ['Hindistan'],
        'mongolia' => ['Moğolistan'], 'turkiye' => ['Türkiye'], 'turkey' => ['Türkiye'],
    ];
}

// YABANCI ad normalizasyonu — hks_eslesme_norm() BURADA KULLANILAMAZ:
// o, Türkçe metin için ASCII "I" harfini "ı" (noktasız) yapar. İngilizce
// "RUSSIAN" böylece "russıan" olur ve tablodaki "russian" ile HİÇ eşleşmez.
// (Aynı tuzak projede daha önce de yaşandı — bkz. api.php'deki "İhracat" notu.)
// Burada hem "İ" hem "I" NOKTALI "i"ye katlanır.
function bb_ulke_ad_norm(string $s): string {
    $s = str_replace(['İ', 'I'], ['i', 'i'], trim($s));
    $s = mb_strtolower($s, 'UTF-8');
    $s = str_replace(['.', ',', '"', "'"], ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

// Metnin Türkçe ülke adı karşılıkları (0..n). Eşleşme TAM addır; parçalı
// arama yapılmaz.
function bb_ulke_karsiligi(string $metin): array {
    $norm = bb_ulke_ad_norm($metin);
    if ($norm === '') return [];
    return bb_ulke_adi_karsiliklari()[$norm] ?? [];
}

// Şirket adresinin ilk virgülden önceki parçası. Bu formatta (WhatsApp beyan
// metni) orası ÜLKEDİR: "RUSSIA, 108811, G.MOSKVA, ...". Kısa ve tekrar eden
// bir anahtar olduğu için öğrenmeye çok uygundur — bir kez seçilince o ülkeye
// giden tüm müşterilerde çalışır.
// Yalnız harf/boşluk/nokta/tire ve <=30 karakter kabul edilir; "Kievskoe
// Shosse 23km" gibi bir sokak satırı anahtar olmasın. Uymazsa BOŞ döner.
function bb_adres_ulke_parcasi(string $adres): string {
    $adres = trim($adres);
    if ($adres === '') return '';
    $ilk = trim(explode(',', str_replace(["\r", "\n"], ',', $adres))[0]);
    if ($ilk === '' || mb_strlen($ilk, 'UTF-8') > 30) return '';
    return preg_match('/^[\p{L}\s\.\-]+$/u', $ilk) ? $ilk : '';
}

// Ülke eşlemesini ÖĞREN — beyan kaydedilirken çağrılır (beyan_create/edit).
// bb_ulke_adaylari ile AYNI yapısal kaynakları kullanır; 'gecmis' adayı
// öğrenilmez (o zaten başka bir kaydın türevidir). Serbest metin TARANMAZ.
function beyan_hks_ulke_ogren(array $f, string $ulkeId, string $ulkeAd): void {
    if ($ulkeId === '') return;
    foreach ([
        (string)($f['buyer_name']      ?? ''),
        (string)($f['company_name']    ?? ''),
        bb_adres_ulke_parcasi((string)($f['company_address'] ?? '')),
    ] as $anahtar) {
        if (trim($anahtar) !== '') hks_eslesme_yaz('ulke', $anahtar, $ulkeId, $ulkeAd);
    }
}

// ── ÜLKE ADAYLARI ─────────────────────────────────────────────────────────
// Beyanda ülke alanı YOKTUR. Üç ipucu vardır, güvenilirlik sırasıyla:
//   1. plan   — bağlı yükleme planının "gidecek ülke"si. Operasyonun kendi
//               alanı; en güvenilir olan budur.
//   2. alici  — beyandaki alıcı adı ("... KRASNODAR"). Ülke DEĞİLDİR; yalnız
//               öğrenilmiş eşleme ya da tam ad denkliğiyle çözülür, tahmin
//               yürütülmez.
//   3. gecmis — aynı alıcıya yapılmış EN SON yükleme planının gidecek ülkesi.
//               Henüz hiçbir eşleme öğrenilmemişken (ilk kurulum) tek çalışan
//               kaynak budur; öğrenme birikince 1 ve 2 zaten devreye girer.
// DİKKAT: hiçbiri "ülkeyi tahmin etmez" — hepsi bb_tahmin()'e verilen bir
// ARAMA METNİDİR, eşleşme yine tam ad ya da öğrenilmiş kayıt üzerinden olur.
// Bulunamazsa alan boş kalır ve kullanıcı seçer; yanlış ülke geri alınamaz bir
// bildirime dönüşeceği için burada asla varsayım yapılmaz.
function bb_ulke_adaylari(array $beyan, ?array $plan): array {
    $adaylar = [];
    $ekle = function (string $metin, string $kaynak) use (&$adaylar) {
        $metin = trim($metin);
        if ($metin === '') return;
        foreach ($adaylar as $a) if (hks_eslesme_norm($a['metin']) === hks_eslesme_norm($metin)) return;
        $adaylar[] = ['metin' => $metin, 'kaynak' => $kaynak];
    };

    if ($plan) $ekle((string)($plan['gidecek_ulke'] ?? ''), 'plan');

    // WhatsApp beyan metninin şirket bloğu ülkeyi TAŞIR. Örnek:
    //   LLC "ZAPADNYE VOROTA"                        → company_name
    //   RUSSIA, 108811, G.MOSKVA, ...                → company_address
    // Adresin İLK virgülden önceki parçası bu formatta ülkedir ve KISA,
    // TEKRAR EDEN bir anahtardır ("RUSSIA") — bir kez öğrenilince o ülkeye
    // giden TÜM müşterilerde çalışır. Şirket adı ise müşteri bazında sabittir.
    // İkisi de YAPISAL alandır; serbest metin satırları TARANMAZ — "Yeni Beyan"
    // gibi her beyanda geçen bir satır öğrenilseydi tüm beyanlara yanlış ülke
    // ön-dolardı.
    $ekle((string)($beyan['company_name'] ?? ''), 'sirket');

    $ekle(bb_adres_ulke_parcasi((string)($beyan['company_address'] ?? '')), 'adres');

    $alici = trim((string)($beyan['buyer_name'] ?? ''));
    $ekle($alici, 'alici');

    // HAM METİN TARAMASI — yalnız ARAMA için, öğrenme için DEĞİL.
    // Örnekteki "RUSSIAN FEDERATION" satırı hiçbir yapısal alana düşmüyor
    // (parser onu eşleşmeyen satırlara atıyor), ama ülkeyi açıkça söylüyor.
    // Tarama artık güvenli: bir parçanın ülkeye dönüşmesi için ya katalogda
    // TAM ad eşleşmesi ya da kanonik ad karşılığı tablosunda karşılığı olması
    // gerekir. "Yeni Beyan" / "ASYA" gibi satırlar ikisinde de yoktur, yanlış
    // pozitif üretemezler. Bu parçalar ÖĞRENİLMEZ (bkz. beyan_hks_ulke_ogren):
    // uzun bir adres satırı anahtar olarak işe yaramaz.
    $metin = trim((string)($beyan['unmatched_text'] ?? '')) . "\n"
           . trim((string)($beyan['raw_text'] ?? ''));
    if (trim($metin) !== '') {
        $sayac = 0;
        foreach (preg_split('/[\r\n,]+/u', $metin) as $parca) {
            if ($sayac >= 60) break;                     // işi sınırla
            $parca = trim($parca);
            if ($parca === '' || mb_strlen($parca, 'UTF-8') > 30) continue;
            if (!preg_match('/^[\p{L}\s\.\-]+$/u', $parca)) continue;   // rakam içerenler elenir
            $sayac++;
            $ekle($parca, 'metin');
        }
    }

    // Aynı alıcıya yapılmış en son yükleme planı — yalnız ülkesi dolu olanlar.
    if ($alici !== '') {
        try {
            $st = db()->prepare("SELECT gidecek_ulke FROM loading_records
                                 WHERE alici = ? AND COALESCE(gidecek_ulke, '') <> ''
                                 ORDER BY id DESC LIMIT 1");
            $st->execute([$alici]);
            $g = (string)($st->fetchColumn() ?: '');
            $ekle($g, 'gecmis');
        } catch (PDOException $e) {}
    }
    return $adaylar;
}

// Adayları sırayla dener; İLK çözülen kazanır. Hangi ipucunun işe yaradığı
// `kaynak`/`kaynakMetin` ile döner — kullanıcı ekranda neden o ülkenin seçili
// geldiğini görebilmelidir.
function bb_ulke_tahmin(array $adaylar, array $ulkeler): array {
    foreach ($adaylar as $a) {
        // 'metin' adayları öğrenilmez → onlar için öğrenme sorgusu da açılmaz.
        $t = bb_tahmin('ulke', $a['metin'], $ulkeler, $a['kaynak'] !== 'metin');
        if ($t['id'] !== '') {
            return $t + ['ipucu' => $a['kaynak'], 'kaynakMetin' => $a['metin']];
        }
    }
    return ['id' => '', 'ad' => '', 'kaynak' => 'yok', 'ipucu' => '', 'kaynakMetin' => ''];
}


// ── BEYAN FORMU: "Hal Bildirim Bilgileri" bölümü ─────────────────────────
// beyan_create.php ve beyan_edit.php'nin ORTAK parçası — iki formun ayrışmaması
// için tek yerde durur. Katalog boşsa (Hal Kayıt'ta "Listeleri Güncelle"
// yapılmamışsa) alanlar çizilmez, yerine yönlendirme yazılır: uydurma id
// gönderilmesindense özellik pasif kalır (fail-closed).
//
// $f: form değerleri (hks_firma_id / hks_urun_id / hks_ulke_id)
// $beyan: mevcut beyan satırı (yeni kayıtta null) — ön-doldurma ipuçları için
function beyan_hks_form_bolumu(array $f, ?array $beyan = null, bool $show_plate = true, string $bolum = 'urun'): void {
    // $bolum: 'urun' = Ürün ve Miktarlar kartında Ürün Adı'nın yanındaki "HKS Ürün Adı" alanı (v347; sekme KALDIRILDI)
    //         'sevkiyat' = Parti/Sevkiyat kartına gömülen alanlar (Gönderici Firma + Ülke; çerçevesiz)
    // $show_plate: eski imza için korunur — plaka artık Parti/Sevkiyat kartında ("Dorse Plaka").
    $katalog = bb_katalog();
    $sevk = $bolum === 'sevkiyat';

    // Firma listesi — aynı veritabanındaki hks_firmalar, salt-okunur.
    $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    $firmalar = [];
    try {
        foreach (db()->query("SELECT id, ad FROM `{$on}firmalar` ORDER BY ad") as $r) {
            $firmalar[] = ['id' => (string)$r['id'], 'ad' => (string)$r['ad']];
        }
    } catch (PDOException $e) {}

    $firma_sec = (string)($f['hks_firma_id'] ?? '');
    if ($firma_sec === '' && trim((string)($f['sender_company_name'] ?? '')) === '') $firma_sec = bb_son_firma();

    // Gönderici Firma: HKS firmalarından seçilir (datalist) ama listede olmayan ad da yazılabilir.
    // Tam ad eşleşirse sunucu hks_firma_id'yi kendisi çözer (beyan_gonderici_coz).
    if ($sevk) {
        $gname = trim((string)($f['sender_company_name'] ?? ''));
        // v485: "son kullanılan firma" Gönderici'yi DOLDURMAZ (eski beyan kaydı hariç: kayıtlı hks_firma_id adı getirir).
        $gid = (string)($f['hks_firma_id'] ?? '');
        if ($gname === '' && $gid !== '') {
            foreach ($firmalar as $x) if ($x['id'] === $gid) { $gname = $x['ad']; break; }
        }
        $gzorunlu = ($beyan === null);   // yeni beyanda seçim zorunlu
        echo '<div class="form-group" data-ic="bina">'
           . '<label class="form-label" for="bf_sender_company_name">Gönderici Firma' . ($gzorunlu ? ' *' : '') . '</label>'
           . '<input type="text" id="bf_sender_company_name" name="sender_company_name" class="form-control" maxlength="150"'
           . ' list="bfGondericiListe" autocomplete="off"' . ($gzorunlu ? ' required' : '') . ' value="' . h($gname) . '">'
           . '<datalist id="bfGondericiListe">';
        foreach ($firmalar as $x) echo '<option value="' . h($x['ad']) . '"></option>';
        echo '</datalist></div>';
    }

    if (!$katalog) {
        return;
    }

    // ── Ön-doldurma: yalnız alan BOŞSA öneri yapılır; kullanıcının kaydettiği
    //    değer ASLA ezilmez (öneri bir kolaylıktır, karar mercii değildir).
    $urun_sec = (string)($f['hks_urun_id'] ?? '');
    $ulke_sec = (string)($f['hks_ulke_id'] ?? '');
    $urun_not = '';
    // HKS Ürün Adı alanı (v349): KİLİT yalnız deterministik eşleşmede (katalog tam ad / benzer ad) —
    // öğrenilen eşleşme KİLİTLEMEZ (yanlış öğrenilmiş "ACUR→KABAK" alanı kalıcı kilitlemişti).
    // Eşleşme yoksa alan açık: önce kayıtlı seçim, yoksa öğrenilen öneri. Sunucu kayıtta aynı kuralı uygular.
    $urun_kilit = true;
    $urun_serbest = false;
    $pn = trim((string)($f['product_name'] ?? ($beyan['product_name'] ?? '')));
    if ($pn === '') {
        $urun_sec = '';
    } else {
        $t = beyan_hks_urun_otomatik($pn, $katalog['urunler']);
        if ($t['id'] !== '') { $urun_sec = $t['id']; }
        else {
            $urun_kilit = false; $urun_serbest = true;
            if ($urun_sec === '') { $o = hks_eslesme_bul('urun', $pn); if ($o) $urun_sec = (string)$o['hks_id']; }
        }
    }
    if ($ulke_sec === '' && $beyan) {
        $t = bb_ulke_tahmin(bb_ulke_adaylari($beyan, bb_bagli_plan($beyan)), $katalog['ulkeler']);
        if ($t['id'] !== '') $ulke_sec = $t['id'];
    }

    // Uzun listeler YAZARAK ARANABİLİR olur (Hal Kayıt'taki "İhracat Yapılan
    // Ülke" kutusunun aynısı — app.js `data-aramali`). Kısa listelerde arama
    // kutusu fayda yerine fazladan tıklama getirir; eşik halkayit/app.html'in
    // kendi gerekçesiyle aynıdır ("kısa listeler bilerek dışarıda").
    $sec = function (string $ad, string $etiket, array $liste, string $secili, string $not,
                     string $aramaIpucu = '', string $ikon = '', bool $kilit = false, bool $pasif = false, bool $serbest = false) {
        $aramali = $aramaIpucu !== '' && count($liste) > 10;
        echo '<div class="form-group"' . ($ikon !== '' ? ' data-ic="' . h($ikon) . '"' : '') . '>'
           . '<label class="form-label">' . h($etiket);
        if ($not !== '') echo ' <span class="beyan-hks-rozet beyan-hks-rozet-ok">' . h($not) . '</span>';
        echo '</label><select name="' . h($ad) . '" class="form-control"'
           . ($kilit ? ' data-hks-kilit="1" disabled' : '') . ($serbest ? ' data-hks-serbest="1"' : '') . ($pasif ? ' disabled' : '')
           . ($aramali ? ' data-aramali="' . h($aramaIpucu) . '"' : '') . '>';
        echo '<option value="">— seçilmedi —</option>';
        $has_selected = $secili === '';
        foreach ($liste as $x) {
            if ((string)$x['id'] === $secili) $has_selected = true;
            echo '<option value="' . h((string)$x['id']) . '"'
               . ((string)$x['id'] === $secili ? ' selected' : '') . '>'
               . h((string)$x['ad']) . '</option>';
        }
        if (!$has_selected) {
            echo '<option value="' . h($secili) . '" selected data-katalog-disi>Mevcut seçim (katalogda bulunamadı): ' . h($secili) . '</option>';
        }
        echo '</select>';
        // Kilitli select disabled olduğundan POST'a girmez; değeri SUNUCU ürün adından yeniden çözer
        // (beyan_hks_urun_post_coz). İşaret alanı, alanın formda olduğunu bildirir.
        if ($ad === 'hks_urun_id') echo '<input type="hidden" name="hks_urun_alan" value="1">';
        echo '</div>';
    };

    if ($sevk) {
        $sec('hks_ulke_id', 'Ülke', $katalog['ulkeler'], $ulke_sec, '', 'Ülke yazın veya listeden seçin', 'kure');
        return;
    }
    $sec('hks_urun_id', 'HKS Ürün Adı', $katalog['urunler'], $urun_sec, $urun_not, 'Ürün yazın veya listeden seçin', 'paket', $urun_kilit, !$show_plate && !$urun_kilit, $urun_serbest && $show_plate);
}

// Ürün adı → HKS ürünü, YALNIZ deterministik yollar (katalog tam ad, benzer ad). Öğrenilen eşleşme
// dahil DEĞİL: alanı kilitleyen karar budur ve yanlış öğrenilmiş bir satır kalıcı kilit yaratmamalı (v349).
function beyan_hks_urun_otomatik(string $ad, array $urunler): array {
    $ad = trim($ad);
    if ($ad === '' || !$urunler) return ['id' => '', 'ad' => '', 'kaynak' => 'yok'];
    return bb_tahmin('urun', $ad, $urunler, false);
}

// Kayıtta HKS ürününü SUNUCU belirler (v349). Formda alan varsa (hks_urun_alan):
//  • ürün adı otomatik eşleşiyorsa → o id (gönderilen değer yok sayılır; kilitli alan),
//  • ürün adı boşsa → boş,
//  • eşleşme yoksa → kullanıcının açık alandan seçtiği değer (gönderilmediyse boş).
// Dönüş: [güncellenmiş post, 'elle' = kullanıcı açık alandan seçti mi (yalnız o zaman öğrenilir)].
function beyan_hks_urun_post_coz(array $post, string $product_name): array {
    if (!array_key_exists('hks_urun_alan', $post)) return [$post, array_key_exists('hks_urun_id', $post)];
    $katalog = bb_katalog();
    if (!$katalog) return [$post, false];
    $pn = trim($product_name);
    if ($pn === '') { $post['hks_urun_id'] = ''; return [$post, false]; }
    $t = beyan_hks_urun_otomatik($pn, $katalog['urunler']);
    if ($t['id'] !== '') { $post['hks_urun_id'] = $t['id']; return [$post, false]; }
    $post['hks_urun_id'] = trim((string)($post['hks_urun_id'] ?? ''));
    return [$post, $post['hks_urun_id'] !== ''];
}

// Gönderici Firma adı → HKS firma id (TR-duyarsız TAM ad eşleşmesi). Eşleşmezse '' (serbest ad).
// Eşleşirse ad, HKS'teki resmi yazımla döner.
function beyan_gonderici_coz(string $ad): array {
    $ad = mb_substr(trim($ad), 0, 150, 'UTF-8');
    if ($ad === '') return ['id' => '', 'ad' => ''];
    $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    $norm = hks_eslesme_norm($ad);
    try {
        foreach (db()->query("SELECT id, ad FROM `{$on}firmalar`") as $r) {
            if (hks_eslesme_norm((string)$r['ad']) === $norm) return ['id' => (string)$r['id'], 'ad' => (string)$r['ad']];
        }
    } catch (PDOException $e) {}
    return ['id' => '', 'ad' => $ad];
}

// Form POST'undan eşleştirme alanlarını okur; id'leri KATALOĞA karşı doğrular
// ve adlarını çözer. Katalog kesintisinde mevcut değerler korunur;
// doğrulanamayan yeni seçim anlaşılır bir hata verir.
// Dönüş: ['firma_id','urun_id','urun_ad','ulke_id','ulke_ad']
function beyan_hks_form_oku(array $post, array $existing = []): array {
    return beyan_hks_secimleri_coz($post, $existing, bb_katalog());
}

// Gönderilmeyen alan korunur; gönderilen boş değer bilinçli temizlemedir.
function beyan_hks_secimleri_coz(array $post, array $existing, array $katalog): array {
    $result = [];
    foreach (['firma', 'urun', 'ulke'] as $tip) {
        $key = 'hks_' . $tip . '_id';
        $old = (string)($existing[$key] ?? '');
        $id = array_key_exists($key, $post) ? trim((string)$post[$key]) : $old;
        $result[$tip . '_id'] = $id !== '' ? $id : null;
        if ($tip === 'firma') continue;
        $name = (string)($existing['hks_' . $tip . '_ad'] ?? '');
        if ($id === '') {
            $name = '';
        } else {
            $found = false;
            foreach (($katalog[$tip === 'urun' ? 'urunler' : 'ulkeler'] ?? []) as $row) {
                if ((string)$row['id'] === $id) { $name = (string)$row['ad']; $found = true; break; }
            }
            if (!$found && $id !== $old) {
                throw new InvalidArgumentException('HKS ' . ($tip === 'urun' ? 'ürün' : 'ülke') . ' seçimi doğrulanamadı. Katalogları güncelleyip yeniden seçin.');
            }
        }
        $result[$tip . '_ad'] = $name !== '' ? $name : null;
    }
    return $result;
}

// HKS firma id → ad haritası (tek sorgu). Tablo yoksa/firma silinmişse eksik
// kalır; çağıran id'yi ya da boşu gösterir. Liste + önizleme ortak kullanır.
function beyan_hks_firma_adlari(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn($x) => $x !== '')));
    if (!$ids) return [];
    $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    $out = [];
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = db()->prepare("SELECT id, ad FROM `{$on}firmalar` WHERE id IN ($ph)");
        $st->execute($ids);
        foreach ($st->fetchAll() as $r) $out[(string)$r['id']] = (string)$r['ad'];
    } catch (PDOException $e) {}
    return $out;
}

// Eksik HKS eşleştirmesini (firma / ürün / ülke) beyan verisinden TAHMİN eder.
// YALNIZ BOŞ alanları doldurur — kullanıcının seçtiği değer ASLA ezilmez.
// Kaynaklar formdaki ön-doldurmayla aynıdır (bb_tahmin / bb_ulke_tahmin /
// bb_son_firma); bulunamayan alan boş kalır, id UYDURULMAZ. Yazmaz — çağıran
// sonucu kaydeder. Dönüş: değerler + `eksik` (hâlâ boş olanların etiketleri).
function beyan_hks_otomatik_eslestir(array $beyan): array {
    $katalog = bb_katalog();
    $r = [
        'firma_id' => trim((string)($beyan['hks_firma_id'] ?? '')),
        'urun_id'  => trim((string)($beyan['hks_urun_id']  ?? '')),
        'urun_ad'  => trim((string)($beyan['hks_urun_ad']  ?? '')),
        'ulke_id'  => trim((string)($beyan['hks_ulke_id']  ?? '')),
        'ulke_ad'  => trim((string)($beyan['hks_ulke_ad']  ?? '')),
        'eksik'    => [], 'katalogYok' => !$katalog, 'degisen' => [],
        // v644: kalemli beyanda ürün KALEM başına eşlenir (ana satır hks_urun_id NULL kalır):
        // kalem_urunleri = [kalem id => ['id','ad']] — yazma çağıranda (beyan_kalem_kaydet).
        'kalemli'  => false, 'kalem_urunleri' => [], 'kalem_eksik' => [],
    ];
    $kalemler = beyan_kalemleri($beyan);
    $r['kalemli'] = count($kalemler) >= 2;
    if ($katalog) {
        if ($r['kalemli']) {
            foreach ($kalemler as $k) {
                if (trim((string)$k['hks_urun_id']) !== '') continue;
                $t = bb_tahmin('urun', (string)$k['product_name'], $katalog['urunler']);
                if ($t['id'] !== '') {
                    $r['kalem_urunleri'][(int)$k['id']] = ['id' => $t['id'], 'ad' => $t['ad']];
                    $r['degisen'][] = 'Ürün (' . (int)$k['sira'] . '. kalem)';
                } else {
                    $r['kalem_eksik'][] = (int)$k['sira'];
                }
            }
        } elseif ($r['urun_id'] === '') {
            $t = bb_tahmin('urun', (string)($beyan['product_name'] ?? ''), $katalog['urunler']);
            if ($t['id'] !== '') { $r['urun_id'] = $t['id']; $r['urun_ad'] = $t['ad']; $r['degisen'][] = 'Ürün'; }
        }
        if ($r['ulke_id'] === '') {
            $t = bb_ulke_tahmin(bb_ulke_adaylari($beyan, bb_bagli_plan($beyan)), $katalog['ulkeler']);
            if ($t['id'] !== '') { $r['ulke_id'] = $t['id']; $r['ulke_ad'] = $t['ad']; $r['degisen'][] = 'Ülke'; }
        }
    }
    if ($r['firma_id'] === '') {
        $on = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
        $firmalar = [];
        try { foreach (db()->query("SELECT id FROM `{$on}firmalar`") as $x) $firmalar[] = (string)$x['id']; }
        catch (PDOException $e) {}
        $son = bb_son_firma();
        if ($son !== '' && in_array($son, $firmalar, true)) $r['firma_id'] = $son;
        elseif (count($firmalar) === 1) $r['firma_id'] = $firmalar[0];
        if ($r['firma_id'] !== '') $r['degisen'][] = 'Firma';
    }
    if ($r['firma_id'] === '') $r['eksik'][] = 'HKS firması';
    if ($r['kalemli']) {
        if (!$katalog) {
            foreach ($kalemler as $k) if (trim((string)$k['hks_urun_id']) === '') $r['kalem_eksik'][] = (int)$k['sira'];
        }
        foreach ($r['kalem_eksik'] as $sira) $r['eksik'][] = 'HKS ürünü (' . $sira . '. kalem)';
    } elseif ($r['urun_id'] === '') $r['eksik'][] = 'HKS ürünü';
    if ($r['ulke_id']  === '') $r['eksik'][] = 'ülke';
    return $r;
}

// Eşleştirme tamam mı? Bildirim butonunun kapılarından biri.
// Araç plakası — BOŞLUKSUZ ve büyük harf. HKS plakayı boşluksuz bekler
// (halkayit/app.html oPlaka davranışı). İstemcideki `data-nospace` bir
// kolaylıktır; TEK doğruluk kaynağı burasıdır — JS kapalıysa, otomatik
// doldurmada veya yapıştırmada da aynı sonucu verir.
function beyan_plaka_normalize(?string $p): string {
    $p = preg_replace('/\s+/u', '', (string)$p);
    return mb_strtoupper(trim($p), 'UTF-8');
}

// Şoför telefonu (v356): serbest biçim; yalnız rakam ve + ( ) - . boşluk kalır,
// ardışık boşluk teklenir, en çok 40 karakter. Saf — DB/oturum yok. Büyük harf
// dönüşümü anlamsız olduğundan öneri listesine girmez.
function beyan_telefon_normalize(?string $t): string {
    $t = (string)preg_replace('/[^0-9+().\-\s]/u', '', (string)$t);
    $t = (string)preg_replace('/\s+/u', ' ', $t);
    return mb_substr(trim($t), 0, 40, 'UTF-8');
}

// Aynı dorse plakalı (≥2 satır) beyanlara grup no (ilk görülme sırasıyla 0,1,2…); tek başına olan /
// plakası boş satır null. Satır sırasıyla dizi döner. Yazdırma (v359) ve beyan listesi (v365) AYNI kuralı kullanır.
function beyan_plaka_grup_listesi(array $rows): array {
    $anahtarlar = [];
    foreach ($rows as $r) {
        $a = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim((string)($r['vehicle_plate'] ?? '')), 'UTF-8'));
        $anahtarlar[] = (string)$a;
    }
    $adetler = array_count_values(array_filter($anahtarlar, static fn($a) => $a !== ''));
    $grupNo = [];
    $satirGrup = [];
    foreach ($anahtarlar as $a) {
        if ($a === '' || ($adetler[$a] ?? 0) < 2) { $satirGrup[] = null; continue; }
        if (!isset($grupNo[$a])) $grupNo[$a] = count($grupNo);
        $satirGrup[] = $grupNo[$a];
    }
    return $satirGrup;
}

// v644: kalemli beyanın kısa kalem özeti — "NAR HİCAZ 4P · KAPYA BİBER 20P" (saf; ≥2 kalem değilse '').
// P = palet. Palet yoksa yalnız ad. Hücre HAM metindir (kaçışlama istemcide).
function beyan_kalem_kisa_ozet(array $kalemler): string {
    if (count($kalemler) < 2) return '';
    $parca = [];
    foreach ($kalemler as $k) {
        $ad = trim(trim((string)($k['product_name'] ?? '')) . ' ' . trim((string)($k['product_variety'] ?? '')));
        $p = ($k['pallet_count'] ?? null) !== null && (int)$k['pallet_count'] > 0 ? (int)$k['pallet_count'] . 'P' : '';
        $x = trim($ad . ($p !== '' ? ' ' . $p : ''));
        if ($x !== '') $parca[] = $x;
    }
    return implode(' · ', $parca);
}

// "İşlem Bekleyen Beyanlar" kartının Yazdır / PDF Gönder verisi (v357). Saf — DB/oturum yok
// (yetki kararı can_beyan() ile). Ekranda görünen tablo sütunları (tek Plaka, Ülke ve Durum hariç) + Şoför Adı / Telefonu + Çekici / Dorse Plaka; aynı dorse plakalı satırlara `satir_grup`.
// Satırlar zaten beyan_redact_fields()'den geçmiş gelir; yetkisi olmayan sütun hiç eklenmez.
// Hücreler HAM metindir — kaçışlama istemcide (assets/beyan_yazdir.js).
// 't' = 'sayi' (sağa hizalı, toplanır) | 'metin'.
function beyan_bekleyen_yazdir_veri(array $rows, array $firma_adlari = [], string $depo = '', string $aranan = '', array $kalemler = []): array {
    $iletisim = can_beyan('contact.read');
    $hks      = can_beyan('hks.read');
    $kolonlar = [
        ['k' => 'tarih',   'l' => 'Tarih',       't' => 'metin'],
        ['k' => 'parti',   'l' => 'Parti No',    't' => 'metin'],
        ['k' => 'urun',    'l' => 'Ürün / Çeşit', 't' => 'metin'],
        ['k' => 'palet',   'l' => 'Palet',       't' => 'sayi'],
        ['k' => 'kasa',    'l' => 'Kasa',        't' => 'sayi'],
        ['k' => 'brut',    'l' => 'Brüt KG',     't' => 'sayi'],
        ['k' => 'net',     'l' => 'Net KG',      't' => 'sayi'],
    ];
    if ($iletisim) $kolonlar[] = ['k' => 'alici', 'l' => 'Alıcı', 't' => 'metin'];
    $kolonlar[] = ['k' => 'marka', 'l' => 'Marka',       't' => 'metin'];
    $kolonlar[] = ['k' => 'depo',  'l' => 'Çıkış Depo',  't' => 'metin'];
    // v359: yazdırmada Ülke ve Durum sütunları YOK (ekran listesinde kalır).
    if ($hks) $kolonlar[] = ['k' => 'firma', 'l' => 'HKS Firma', 't' => 'metin'];
    if ($iletisim) {
        $kolonlar[] = ['k' => 'sofor',   'l' => 'Şoför Adı',     't' => 'metin'];
        $kolonlar[] = ['k' => 'telefon', 'l' => 'Şoför Telefonu', 't' => 'metin'];
    }
    // v358: yazdırmada tek "Plaka" sütunu yok — şoförün yanında giriş formundaki iki plaka (Çekici + Dorse).
    $kolonlar[] = ['k' => 'cekici', 'l' => 'Çekici Plaka', 't' => 'metin'];
    $kolonlar[] = ['k' => 'dorse',  'l' => 'Dorse Plaka',  't' => 'metin'];

    $sayi = static fn($v): string => $v === null || $v === '' ? '' : number_format((int)round((float)$v), 0, '', '.');
    $satirlar = [];
    $top = ['palet' => 0, 'kasa' => 0, 'brut' => 0.0, 'net' => 0.0];
    foreach ($rows as $r) {
        $fid = (string)($r['hks_firma_id'] ?? '');
        $hucre = [
            'tarih'   => fmt_datetime((string)($r['created_at'] ?? '')),
            'parti'   => trim((string)($r['party_no'] ?? '')),
            'urun'    => beyan_kalem_kisa_ozet((array)($kalemler[(int)($r['id'] ?? 0)] ?? []))
                         ?: trim(trim((string)($r['product_name'] ?? '')) . ' ' . trim((string)($r['product_variety'] ?? ''))),
            'palet'   => $sayi($r['pallet_count'] ?? null),
            'kasa'    => $sayi($r['crate_count'] ?? null),
            'brut'    => $sayi($r['gross_kg'] ?? null),
            'net'     => $sayi($r['net_kg'] ?? null),
            'alici'   => trim((string)($r['buyer_name'] ?? '')),
            'marka'   => trim((string)($r['brand'] ?? '')),
            'depo'    => trim((string)($r['exit_depot'] ?? '')),
            'firma'   => $fid === '' ? '' : (string)($firma_adlari[$fid] ?? ''),
            'sofor'   => trim((string)($r['driver_name'] ?? '')),
            'telefon' => trim((string)($r['driver_phone'] ?? '')),
            'cekici'  => trim((string)($r['tractor_plate'] ?? '')),
            'dorse'   => trim((string)($r['vehicle_plate'] ?? '')),
        ];
        $top['palet'] += (int)($r['pallet_count'] ?? 0);
        $top['kasa']  += (int)($r['crate_count'] ?? 0);
        $top['brut']  += (float)($r['gross_kg'] ?? 0);
        $top['net']   += (float)($r['net_kg'] ?? 0);
        $satir = [];
        foreach ($kolonlar as $k) $satir[] = $hucre[$k['k']];
        $satirlar[] = $satir;
    }
    $toplam = [];
    foreach ($kolonlar as $k) {
        $toplam[] = isset($top[$k['k']]) ? number_format((int)round($top[$k['k']]), 0, '', '.') : '';
    }
    // v359: aynı dorse plakalı (≥2 satır) beyanların Parti No'su aynı renkte — grup no: beyan_plaka_grup_listesi()
    $satirGrup = beyan_plaka_grup_listesi($rows);
    return [
        'baslik'   => 'İşlem Bekleyen Beyanlar',
        'tarih'    => date('d.m.Y H:i'),
        'depo'     => $depo,
        'aranan'   => $aranan,
        'dosya'    => 'Bekleyen Beyanlar ' . date('Y-m-d'),
        'adet'     => count($satirlar),
        'kolonlar' => $kolonlar,
        'satirlar' => $satirlar,
        'satir_grup' => $satirGrup,
        'toplam'   => $toplam,
    ];
}

// v644: kalemli beyanda (≥2 kalem) HER kalemin hks_urun_id'si + firma + ülke dolu olmalı. $kalemler verilmezse
// beyan_kalemleri() ile okunur (liste sayfaları beyan_kalemleri_toplu() çıktısını geçirip N+1'den kaçınır).
function beyan_hks_eslesme_tam(array $beyan, ?array $kalemler = null): bool {
    if (trim((string)($beyan['hks_firma_id'] ?? '')) === '' || trim((string)($beyan['hks_ulke_id'] ?? '')) === '') return false;
    $kalemler ??= beyan_kalemleri($beyan);
    if (count($kalemler) >= 2) {
        foreach ($kalemler as $k) if (trim((string)($k['hks_urun_id'] ?? '')) === '') return false;
        return true;
    }
    return trim((string)($beyan['hks_urun_id'] ?? '')) !== '';
}

// v644: bildirime AÇILABİLİR kalemler — kalem net KG > 0, HKS ürünü dolu, aktif bağı yok. $durumlar = kalem_id → aktif bağ
// (beyan_hks_kalem_durumlari). Kalemsiz/tek kalemli beyanda [] döner (eski kapı geçerli). Saf (DB yok).
function beyan_hks_uygun_kalemler(array $kalemler, array $durumlar): array {
    if (count($kalemler) < 2) return [];
    $out = [];
    foreach ($kalemler as $k) {
        $kid = (int)($k['id'] ?? 0);
        if ($kid <= 0 || isset($durumlar[$kid])) continue;
        if ((float)($k['net_kg'] ?? 0) <= 0 || trim((string)($k['hks_urun_id'] ?? '')) === '') continue;
        $out[] = $k;
    }
    return $out;
}

// Yurt dışı (ihracat) işletme türünün katalog id'si. app.html'deki
// `oto.isletmeTuruId` atamasının aynası — beyan akışı bir İHRACAT akışıdır ve
// bu değer taslağa zorunlu alan olarak gider. Katalogda karşılığı yoksa BOŞ
// döner; id UYDURULMAZ, çağıran fail-closed davranır.
function bb_yurtdisi_isletme_turu(array $katalog): string {
    foreach (($katalog['isletmeTurleri'] ?? []) as $x) {
        $n = hks_eslesme_norm((string)$x['ad']);
        if (strpos($n, 'yurt dışı') !== false || strpos($n, 'yurt disi') !== false
            || strpos($n, 'yurtdışı') !== false) {
            return (string)$x['id'];
        }
    }
    return '';
}

// Beyan önerileri: mevcut KV üzerinde ayrı ad alanı. DDL / HKS servisi yok.
// TEMİZ BAŞLANGIÇ (v331, sahip kararı): öneri listeleri bu tarihten ÖNCE
// oluşan veriyi göstermez — geçmiş beyanlar, eski +ekle tanımları ve genel
// tanım havuzu (material_definitions) dışarıda. Yalnız bu andan sonra
// girilen beyanlar/tanımlar önerilir. HKS ürün KATALOĞU (resmî liste) kalır:
// ürün adı → HKS ürün id eşlemesi ona dayanır. Tarihi değiştirmek tek satır.
const BEYAN_ONERI_BASLANGIC = '2026-10-12 00:00:00';
function beyan_suggest_fields(): array {
    return [
        'buyer_name' => ['type'=>'alici','label'=>'Alıcı','max'=>150],
        'exit_depot' => ['type'=>'depo','label'=>'Çıkış Depo','max'=>150],
        'transport_type' => ['type'=>'ulasim','label'=>'Nakliye Türü','max'=>100],
        'line_type' => ['type'=>'','label'=>'Hat / Güzergah','max'=>100],
        'product_name' => ['type'=>'urun','label'=>'Ürün Adı','max'=>150],
        'product_variety' => ['type'=>'','label'=>'Ürün Çeşidi','max'=>150],
        'brand' => ['type'=>'marka','label'=>'Marka','max'=>50],
        'crate_type' => ['type'=>'kasa_cinsi','label'=>'Kasa Cinsi','max'=>100],
        'company_name' => ['type'=>'gumruk','label'=>'Gümrük Adı','max'=>255],
        'company_address' => ['type'=>'','label'=>'Gümrük Adresi','max'=>2000],
        'contact_person' => ['type'=>'','label'=>'İlgili Kişi','max'=>150],
        // v356: Şoför Adı — beyan önerisi (KV beyan_defs_driver_name). Yükleme kaydındaki
        // material_definitions 'sofor' tipiyle KARIŞTIRILMAZ (type bilerek boş).
        'driver_name' => ['type'=>'','label'=>'Şoför Adı','max'=>150],
    ];
}
function beyan_suggest_normalize(string $field, string $raw): string {
    if (!isset(beyan_suggest_fields()[$field])) return '';
    return tr_upper(trim((string)preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $raw))));
}
function beyan_suggest_key(string $raw): string {
    $v = tr_upper(trim((string)preg_replace('/\s+/u', ' ', $raw)));
    return strtr($v, ['İ'=>'I','Ç'=>'C','Ğ'=>'G','Ö'=>'O','Ş'=>'S','Ü'=>'U','Â'=>'A','Î'=>'I','Û'=>'U']);
}
function beyan_suggest_kv_table(): string {
    $prefix = defined('HKS_TABLO_ON') ? HKS_TABLO_ON : 'hks_';
    if (!preg_match('/^[a-zA-Z0-9_]+$/D', $prefix)) throw new RuntimeException('Geçersiz KV tablo adı.');
    return $prefix . 'kv';
}
function beyan_suggest_read(PDO $pdo, string $field): array {
    $st = $pdo->prepare('SELECT deger FROM `' . beyan_suggest_kv_table() . '` WHERE anahtar = ?');
    $st->execute(['beyan_defs_' . $field]);
    $rows = json_decode((string)$st->fetchColumn(), true);
    return is_array($rows) ? $rows : [];
}
// Öneriden "silinen" değerler (v344): form önerilerinde görünmez; yalnız açık "+ ekle" ile geri gelir.
// KV anahtarı beyan_defs_hidden = {alan: {normalize_anahtar: zaman}}. Beyan KAYITLARINA dokunmaz.
function beyan_suggest_hidden_read(PDO $pdo): array {
    $st = $pdo->prepare('SELECT deger FROM `' . beyan_suggest_kv_table() . '` WHERE anahtar = ?');
    $st->execute(['beyan_defs_hidden']);
    $h = json_decode((string)$st->fetchColumn(), true);
    return is_array($h) ? $h : [];
}
function beyan_suggest_hidden_write(PDO $pdo, array $h): void {
    $pdo->prepare('REPLACE INTO `' . beyan_suggest_kv_table() . '` (anahtar, deger) VALUES (?, ?)')
        ->execute(['beyan_defs_hidden', json_encode($h, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
}
function beyan_suggest_hide(PDO $pdo, string $field, string $raw): string {
    $meta = beyan_suggest_fields()[$field] ?? null;
    if (!$meta) throw new InvalidArgumentException('Bu alan için öneri silinemez.');
    $name = beyan_suggest_normalize($field, $raw);
    if ($name === '') throw new InvalidArgumentException('Silinecek değer boş.');
    $key = beyan_suggest_key($name);
    if ($field === 'product_name') {
        // HKS kataloğu resmî listedir — buradan silinmez.
        try {
            foreach ((bb_katalog()['urunler'] ?? []) as $row) {
                if (beyan_suggest_key((string)($row['ad'] ?? '')) === $key) throw new InvalidArgumentException('HKS katalog ürünü öneriden silinemez.');
            }
        } catch (InvalidArgumentException $e) { throw $e; } catch (Throwable $e) {}
    }
    $table = beyan_suggest_kv_table();
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $pdo->beginTransaction();
    try {
        $pdo->exec(($sqlite ? "INSERT OR IGNORE" : "INSERT IGNORE") . " INTO `$table` (anahtar,deger) VALUES ('beyan_defs_lock','{}')");
        $pdo->query("SELECT deger FROM `$table` WHERE anahtar='beyan_defs_lock'" . ($sqlite ? '' : ' FOR UPDATE'))->fetchColumn();
        $rows = beyan_suggest_read($pdo, $field);
        if (isset($rows[$key])) {
            unset($rows[$key]);
            $pdo->prepare("REPLACE INTO `$table` (anahtar, deger) VALUES (?, ?)")
                ->execute(['beyan_defs_' . $field, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
        $h = beyan_suggest_hidden_read($pdo);
        $h[$field][$key] = date('Y-m-d H:i:s');
        beyan_suggest_hidden_write($pdo, $h);
        $pdo->commit();
        return $name;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function beyan_suggest_form_data(): array {
    $fields = beyan_suggest_fields();
    try { $hidden = beyan_suggest_hidden_read(db()); } catch (Throwable $e) { $hidden = []; }
    $sets = array_fill_keys(array_keys($fields), []);
    $companies = [];
    $products = [];
    $add = static function(string $field, string $name, bool $katalog = false) use (&$sets, $fields, &$hidden): string {
        $name = beyan_suggest_normalize($field, $name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > $fields[$field]['max']) return '';
        $key = beyan_suggest_key($name);
        if (!$katalog && isset($hidden[$field][$key])) return '';   // öneriden silinmiş
        if (!isset($sets[$field][$key])) $sets[$field][$key] = $name;
        return $sets[$field][$key];
    };
    // Katalog öncelikli; belirsiz (aynı ad, farklı ID) ürün otomatik bağlanmaz.
    try {
        $ids = [];
        foreach ((bb_katalog()['urunler'] ?? []) as $row) {
            $name = $add('product_name', (string)($row['ad'] ?? ''), true);
            if ($name !== '' && (string)($row['id'] ?? '') !== '') $ids[$name][(string)$row['id']] = true;
        }
        foreach ($ids as $name => $set) if (count($set) === 1) $products[$name] = ['urun_id'=>(string)array_key_first($set)];
    } catch (Throwable $e) { /* Yerel katalog eksik: serbest metin çalışır. */ }
    try {
        $cols = implode(', ', array_keys($fields));
        $history = db()->query("SELECT $cols FROM customs_declarations WHERE deleted_at IS NULL AND created_at >= " . db()->quote(BEYAN_ONERI_BASLANGIC) . " ORDER BY id DESC LIMIT 2000")->fetchAll(PDO::FETCH_ASSOC);
        foreach (array_reverse($history) as $row) {
            foreach ($fields as $field => $meta) {
                $v = (string)($row[$field] ?? '');
                // v644: kalemli beyanın ana satırı "NAR + KAPYA BİBER" gibi ÖZET taşır; öneri listesine girmez.
                if (in_array($field, ['product_name', 'product_variety', 'crate_type'], true) && strpos($v, ' + ') !== false) continue;
                $add($field, $v);
            }
            $name = $add('company_name', (string)($row['company_name'] ?? ''));
            $address = beyan_suggest_normalize('company_address', (string)($row['company_address'] ?? ''));
            if ($name !== '' && $address !== '' && mb_strlen($address, 'UTF-8') <= 2000) $companies[$name] = $address;
        }
    } catch (Throwable $e) { /* Eski/eksik kurulum: diğer kaynaklar kullanılabilir. */ }
    foreach ($fields as $field => $meta) {
        try {
            foreach (beyan_suggest_read(db(), $field) as $row) {
                if (!is_array($row)) continue;
                // Zaman damgasız (eski) tanımlar temiz başlangıçta görünmez.
                if ((string)($row['added_at'] ?? '') < BEYAN_ONERI_BASLANGIC) continue;
                $name = $add($field, (string)($row['name'] ?? ''));
                if ($field === 'company_name' && $name !== '' && !empty($row['address'])) $companies[$name] = (string)$row['address'];
            }
        } catch (Throwable $e) { /* KV yoksa öneri ve kayıt formu yine açılır. */ }
    }
    foreach (array_keys($companies) as $cn) if (isset($hidden['company_name'][beyan_suggest_key($cn)])) unset($companies[$cn]);
    // v361: Şoför Adı → Şoför Telefonu bağı. Geçmiş beyanlardan (temiz başlangıçtan sonra) her şoförün EN SON
    // telefonu; form şoför seçilince/yazılınca telefonu kendiliğinden doldurur (assets/app.js, companies emsali).
    // Ayrı sorgu: driver_phone kolonu yoksa (eski kurulum) öneri listeleri etkilenmez.
    $drivers = [];
    try {
        $rows = db()->query("SELECT driver_name, driver_phone FROM customs_declarations
                             WHERE deleted_at IS NULL AND created_at >= " . db()->quote(BEYAN_ONERI_BASLANGIC) . "
                               AND driver_name IS NOT NULL AND driver_name <> '' AND driver_phone IS NOT NULL AND driver_phone <> ''
                             ORDER BY id DESC LIMIT 2000")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {   // yeniden eskiye: ilk görülen = en son telefon
            $dn = beyan_suggest_normalize('driver_name', (string)($row['driver_name'] ?? ''));
            $dp = beyan_telefon_normalize((string)($row['driver_phone'] ?? ''));
            if ($dn === '' || $dp === '' || isset($drivers[$dn])) continue;
            if (isset($hidden['driver_name'][beyan_suggest_key($dn)])) continue;   // öneriden silinmiş şoför
            $drivers[$dn] = $dp;
        }
    } catch (Throwable $e) { /* Telefon bağı yoksa şoför adı yine serbest yazılır. */ }
    $values = [];
    foreach ($sets as $field => $set) { $values[$field] = array_values($set); sort($values[$field], SORT_NATURAL); }
    return ['values'=>$values, 'companies'=>$companies, 'products'=>$products, 'drivers'=>$drivers];
}
// Yalnız açık +ekle isteğinde çağrılır; form kaydetmek tanım oluşturmaz.
function beyan_suggest_save(PDO $pdo, string $field, string $raw, string $company = '', string $address = ''): array {
    $meta = beyan_suggest_fields()[$field] ?? null;
    if (!$meta) throw new InvalidArgumentException('Bu alan için tanım eklenemez.');
    $name = beyan_suggest_normalize($field, $raw);
    if (!preg_match('/[\p{L}\p{N}]/u', $name)) throw new InvalidArgumentException('Geçerli bir ' . $meta['label'] . ' girin.');
    if (mb_strlen($name, 'UTF-8') > $meta['max']) throw new InvalidArgumentException('En fazla ' . $meta['max'] . ' karakter olabilir.');
    $company = beyan_suggest_normalize('company_name', $company);
    $address = beyan_suggest_normalize('company_address', $address);
    if (mb_strlen($company, 'UTF-8') > 255 || mb_strlen($address, 'UTF-8') > 2000) throw new InvalidArgumentException('Gümrük adı veya adresi çok uzun.');
    if ($field === 'company_address' && $company === '') throw new InvalidArgumentException('Önce Gümrük Adı girin.');
    $data = beyan_suggest_form_data();
    foreach ($data['values'][$field] as $known) {
        if (beyan_suggest_key($known) === beyan_suggest_key($name)) { $name = $known; break; }
    }
    foreach ($data['values']['company_name'] as $known) {
        if (beyan_suggest_key($known) === beyan_suggest_key($company)) { $company = $known; break; }
    }
    if ($field === 'product_name' && isset($data['products'][$name])) {
        return ['ok'=>true, 'name'=>$name, 'urun_id'=>$data['products'][$name]['urun_id']];
    }
    $pdo->beginTransaction();
    try {
        // Ortak sabit satır kilidi, aynı anda eklenen normalize eşlerin yarışını önler.
        $table = beyan_suggest_kv_table();
        $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $sqlite ? "INSERT OR IGNORE INTO `$table` (anahtar,deger) VALUES ('beyan_defs_lock','{}')"
            : "INSERT IGNORE INTO `$table` (anahtar,deger) VALUES ('beyan_defs_lock','{}')";
        $pdo->exec($sql);
        $pdo->query("SELECT deger FROM `$table` WHERE anahtar='beyan_defs_lock'" . ($sqlite ? '' : ' FOR UPDATE'))->fetchColumn();
        $write = static function(string $f, string $n, ?string $a = null) use ($pdo, $table): string {
            $rows = beyan_suggest_read($pdo, $f);
            $key = beyan_suggest_key($n);
            $hid = beyan_suggest_hidden_read($pdo);   // açık "+ ekle" silinmiş öneriyi geri getirir
            if (isset($hid[$f][$key])) { unset($hid[$f][$key]); beyan_suggest_hidden_write($pdo, $hid); }
            $entry = $rows[$key] ?? ['name'=>$n];
            if (empty($entry['added_at']) || (string)$entry['added_at'] < BEYAN_ONERI_BASLANGIC) $entry['added_at'] = date('Y-m-d H:i:s');
            if ($a !== null && $a !== '') $entry['address'] = $a;
            $rows[$key] = $entry;
            $pdo->prepare("REPLACE INTO `$table` (anahtar, deger) VALUES (?, ?)")->execute(['beyan_defs_' . $f, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            return (string)$entry['name'];
        };
        $name = $write($field, $name, $field === 'company_name' ? $address : null);
        if ($field === 'company_address') $write('company_name', $company, $name);
        $result = ['ok'=>true, 'name'=>$name];
        if ($field === 'company_address') $result['address'] = $name;
        if ($field === 'company_name') {
            $saved = beyan_suggest_read($pdo, 'company_name');
            $result['address'] = (string)($saved[beyan_suggest_key($name)]['address'] ?? '');
        }
        $pdo->commit();
        return $result;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

// ── Beyan → WhatsApp metni (v333) ────────────────────────
// Sisteme girilen beyan verisini WhatsApp'ta yapıştırılacak biçime çevirir
// (*kalın* + simgeler). Saf fonksiyon: DB/oturum YOK. Boş alan/bölüm atlanır.
// Ayrıştırıcının (beyan_parse.php) giriş biçimi DEĞİŞMEDİ; bu onun çıkış karşılığıdır.
function beyan_whatsapp_ayrac(): string { return '━━━━━━━━━━━━━━━━'; }

function beyan_whatsapp_temizle($v): string {
    // WhatsApp biçim karakterleri değerin içinde yazımı bozmasın.
    $v = str_replace(['*', '_', '~', '`'], ['', ' ', '', ''], (string)$v);
    return trim((string)preg_replace('/\s+/u', ' ', $v));
}

// Ham metinden numune bilgisi: "NUMUNE" satırından sonraki ~4 satırda
// "N tahta kasa", "X kg brüt", "Y kg net". Bulunamazsa null.
function beyan_whatsapp_numune(array $b): ?array {
    // Önce formdaki Numune alanları (v334); hiçbiri doluysa ham metin aranmaz.
    $kolon = ['kasa' => ($b['sample_crate_count'] ?? null) !== null && (int)$b['sample_crate_count'] > 0 ? (int)$b['sample_crate_count'] : null,
              'cins' => trim((string)($b['sample_crate_type'] ?? '')),
              'brut' => ($b['sample_gross_kg'] ?? null) !== null && (float)$b['sample_gross_kg'] > 0 ? fmt_unit_kg($b['sample_gross_kg']) : null,
              'net'  => ($b['sample_net_kg'] ?? null) !== null && (float)$b['sample_net_kg'] > 0 ? fmt_unit_kg($b['sample_net_kg']) : null];
    if ($kolon['kasa'] !== null || $kolon['cins'] !== '' || $kolon['brut'] !== null || $kolon['net'] !== null) {
        return $kolon;
    }
    $metin = (string)($b['unmatched_text'] ?? '') . "\n" . (string)($b['raw_text'] ?? '');
    $satirlar = preg_split('/\R/u', $metin) ?: [];
    $n = count($satirlar);
    for ($i = 0; $i < $n; $i++) {
        if (!preg_match('/numune/iu', $satirlar[$i])) continue;
        $blok = implode("\n", array_slice($satirlar, $i, 5));
        $kasa = $brut = $net = null;
        if (preg_match('/(\d+)\s*(?:adet\s*)?(?:tahta\s*)?kasa/iu', $blok, $m)) $kasa = (int)$m[1];
        if (preg_match('/(\d[\d.,]*)[ \t]*kg[ \t]*br[uü]t/iu', $blok, $m) || preg_match('/br[uü]t[ \t]*[:\-]?[ \t]*(\d[\d.,]*)/iu', $blok, $m)) $brut = $m[1];
        if (preg_match('/(\d[\d.,]*)[ \t]*kg[ \t]*net/iu', $blok, $m) || preg_match('/\bnet[ \t]*[:\-]?[ \t]*(\d[\d.,]*)/iu', $blok, $m)) $net = $m[1];
        if ($kasa === null && !$brut && !$net) continue;
        return ['kasa' => $kasa, 'cins' => 'Tahta Kasa', 'brut' => $brut ?: null, 'net' => $net ?: null];
    }
    return null;
}

// "TAHTA KASA" → "Tahta Kasa" (Türkçe i/ı kurallı).
function beyan_whatsapp_baslik_yazim(string $v): string {
    if ($v === '') return '';
    $v = str_replace(['İ', 'I'], ['i', 'ı'], $v);
    $out = [];
    foreach (explode(' ', mb_strtolower($v, 'UTF-8')) as $w) {
        if ($w === '') continue;
        $ilk = mb_substr($w, 0, 1, 'UTF-8');
        $ilk = $ilk === 'i' ? 'İ' : ($ilk === 'ı' ? 'I' : mb_strtoupper($ilk, 'UTF-8'));
        $out[] = $ilk . mb_substr($w, 1, null, 'UTF-8');
    }
    return implode(' ', $out);
}

// v644 — kalemli beyanda ürün/miktar bölümü (saf). Her kalem: ÜRÜN N + MİKTAR + brüt/net/kasa; sonda TOPLAM.
// Kalem alanları beyan_kalemleri() çıktısıdır (beyan_kalem_toplam toplamı üretir). Tek kalemde ÇAĞRILMAZ.
function beyan_whatsapp_kalem_satirlari(array $kalemler, array $b): array {
    $t = 'beyan_whatsapp_temizle';
    $s = [];
    $n = 0;
    foreach ($kalemler as $k) {
        $ad = trim($t($k['product_name'] ?? '') . ' ' . $t($k['product_variety'] ?? ''));
        $y = [];
        if (($k['gross_kg'] ?? null) !== null && (float)$k['gross_kg'] > 0) $y[] = '▪️ *BRÜT:* ' . fmt_kg($k['gross_kg']) . ' KG';
        if (($k['net_kg'] ?? null) !== null && (float)$k['net_kg'] > 0) $y[] = '▪️ *NET:* ' . fmt_kg($k['net_kg']) . ' KG';
        if (($k['crate_count'] ?? null) !== null && (int)$k['crate_count'] > 0) {
            $kt = $t($k['crate_type'] ?? '');
            $y[] = '▪️ *' . ($kt !== '' ? tr_upper($kt) : 'KASA') . ':* ' . number_format((int)$k['crate_count'], 0, '', '.') . ' ADET';
        }
        $palet = ($k['pallet_count'] ?? null) !== null && (int)$k['pallet_count'] > 0;
        if ($ad === '' && !$palet && !$y) continue;
        $n++;
        if ($s) $s[] = '';
        $s[] = '🍎 *ÜRÜN ' . $n . ':* ' . ($ad !== '' ? $ad : '—');
        if ($palet) $s[] = '🚚 *MİKTAR:* ' . (int)$k['pallet_count'] . ' PALET';
        array_push($s, ...$y);
    }
    if ($n < 2) return [];
    // Toplam — kalemlerden (ana satır da aynı toplamı taşır)
    $top = beyan_kalem_toplam($kalemler);
    $y = [];
    if (($top['pallet_count'] ?? null) !== null && (int)$top['pallet_count'] > 0) $y[] = '🚚 *MİKTAR:* ' . (int)$top['pallet_count'] . ' PALET';
    if (($top['gross_kg'] ?? null) !== null && (float)$top['gross_kg'] > 0) $y[] = '▪️ *BRÜT:* ' . fmt_kg($top['gross_kg']) . ' KG';
    if (($top['net_kg'] ?? null) !== null && (float)$top['net_kg'] > 0) $y[] = '▪️ *NET:* ' . fmt_kg($top['net_kg']) . ' KG';
    if (($top['crate_count'] ?? null) !== null && (int)$top['crate_count'] > 0) $y[] = '▪️ *KASA:* ' . number_format((int)$top['crate_count'], 0, '', '.') . ' ADET';
    if ($y) { $s[] = ''; $s[] = '⚖️ *TOPLAM*'; array_push($s, ...$y); }
    return $s;
}

function beyan_whatsapp_metin(array $b, ?array $kalemler = null): string {
    $t = 'beyan_whatsapp_temizle';
    $bol = [];   // bölümler; aralarına ayraç konur

    // 1) Başlık + firma + adres (adres için ikon/başlık yok)
    $s = ['📝 *YENİ BEYAN*'];
    $firma = $t($b['company_name'] ?? '');
    $adres = trim((string)($b['company_address'] ?? ''));
    if ($firma !== '' || $adres !== '') $s[] = '';
    if ($firma !== '') $s[] = '🏢 *' . $firma . '*';
    if ($adres !== '') {
        $adres = trim((string)preg_replace('/\s+/u', ' ', str_replace(["\r", "\n"], ' ', $adres)), " ,;");
        if (preg_match('/^([^:\d]{2,40}):\s*(.+)$/u', $adres, $m)) $adres = $m[2];
        $parca = array_values(array_filter(array_map($t, explode(',', $adres)), fn($x) => $x !== ''));
        if ($parca) {
            $satir = array_map(fn($c) => implode(', ', $c), array_chunk($parca, 2));
            $son = count($satir) - 1;
            foreach ($satir as $i => $ln) $s[] = $ln . ($i < $son ? ',' : '');
        }
    }
    $bol[] = implode("\n", $s);

    // 2) Taşıma
    $s = [];
    if (($v = $t($b['transport_type'] ?? '')) !== '') $s[] = '🚛 *' . $v . '*';
    if (($v = $t($b['line_type'] ?? '')) !== '') $s[] = '🌿 *' . $v . '*';
    if ($s) $bol[] = implode("\n", $s);

    // 3) Parti / ürün / yük
    $s = [];
    if (($v = $t($b['party_no'] ?? '')) !== '') { $s[] = '📦 *PARTİ NO:* ' . $v; $s[] = ''; }
    // v644: kalemli beyan (≥2 kalem) → kalem kalem + TOPLAM; tek kalem/kalemsiz → aşağıdaki eski çıktı BİREBİR
    $kalem_s = ($kalemler !== null && count($kalemler) >= 2) ? beyan_whatsapp_kalem_satirlari($kalemler, $b) : [];
    if ($kalem_s) {
        array_push($s, ...$kalem_s);
    } else {
        $urun = trim($t($b['product_name'] ?? '') . ' ' . $t($b['product_variety'] ?? ''));
        if ($urun !== '') $s[] = '🍎 *ÜRÜN:* ' . $urun;
        if (($b['pallet_count'] ?? null) !== null && (int)$b['pallet_count'] > 0) $s[] = '🚚 *MİKTAR:* ' . (int)$b['pallet_count'] . ' PALET';
        $y = [];
        if (($b['gross_kg'] ?? null) !== null && (float)$b['gross_kg'] > 0) $y[] = '▪️ *BRÜT:* ' . fmt_kg($b['gross_kg']) . ' KG';
        if (($b['net_kg'] ?? null) !== null && (float)$b['net_kg'] > 0) $y[] = '▪️ *NET:* ' . fmt_kg($b['net_kg']) . ' KG';
        if (($b['crate_count'] ?? null) !== null && (int)$b['crate_count'] > 0) {
            $kt = $t($b['crate_type'] ?? '');
            $y[] = '▪️ *' . ($kt !== '' ? tr_upper($kt) : 'KASA') . ':* ' . number_format((int)$b['crate_count'], 0, '', '.') . ' ADET';
        }
        if ($y) { if ($s) $s[] = ''; $s[] = '⚖️ *YÜK BİLGİLERİ*'; array_push($s, ...$y); }
    }
    if ($s) $bol[] = implode("\n", $s);

    // 4) Numune (ham metinden; ayrı kolon yok)
    if ($nu = beyan_whatsapp_numune($b)) {
        $s = ['🧪 *NUMUNE*'];
        $cins = beyan_whatsapp_baslik_yazim($t($nu['cins'] ?? ''));
        if ($nu['kasa'] !== null || $cins !== '') $s[] = trim('📦 ' . ($nu['kasa'] !== null ? $nu['kasa'] . ' ' : '') . $cins);
        if ($nu['brut']) $s[] = '⚖️ Brüt: ' . $t($nu['brut']) . ' KG';
        if ($nu['net'])  $s[] = '⚖️ Net: ' . $t($nu['net']) . ' KG';
        $bol[] = implode("\n", $s);
    }

    // 5) Çıkış / ilgili / alıcı / marka
    $s = [];
    foreach ([['exit_depot', '🏭', 'ÇIKIŞ'], ['contact_person', '👤', 'İLGİLİ'], ['buyer_name', '🤝', 'ALICI'], ['brand', '🏷️', 'MARKA']] as [$k, $ic, $et]) {
        if (($v = $t($b[$k] ?? '')) !== '') $s[] = $ic . ' *' . $et . ':* ' . tr_upper($v);
    }
    if ($s) $bol[] = implode("\n", $s);

    // 6) Önemli not
    $not = trim((string)($b['note'] ?? ''));
    if ($not !== '') {
        $s = ['🚨 *ÖNEMLİ NOT* 🚨', ''];
        foreach (preg_split('/\R/u', $not) as $ln) {
            if (($ln = $t($ln)) !== '') $s[] = '⚠️ *' . tr_upper($ln) . '*';
        }
        if (count($s) > 2) $bol[] = implode("\n", $s);
    }

    return implode("\n\n" . beyan_whatsapp_ayrac() . "\n\n", $bol);
}

/**
 * v707 canlı liste ucu (assets/canli-liste.js): `?canli=<iz>` isteğinde satırların izi aynıysa kısa yanıt, değiştiyse satır HTML'i JSON döner ve çıkar.
 * Sayfanın kendi kapıları, süzgeci ve depo kısıtı aynen geçerlidir (çağrı sorgudan SONRA yapılır). $alt = kayıt sayısı + sayfa bağlantıları.
 * Sayfa başka depoyla açılmışsa satır verilmez (başlık eski depoda kalırdı). @return string sayfa kabına basılacak nitelikler
 */
function pf_canli_yanit(string $html, string $alt): string
{
    $iz = md5($alt . '|' . $html);
    $depo = function_exists('active_depot') ? (string)active_depot() : '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !isset($_GET['canli'])) return 'data-canli-iz="' . $iz . '" data-canli-depo="' . htmlspecialchars($depo, ENT_QUOTES, 'UTF-8') . '"';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $al = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
    echo json_encode(match (true) {
        $al('canli_depo') !== $depo => ['ok' => true, 'depo_degisti' => true],
        hash_equals($iz, $al('canli')) => ['ok' => true, 'ayni' => true],
        default => ['ok' => true, 'iz' => $iz, 'alt' => $alt, 'html' => $html],
    },
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Palet Fişleri / Yükleme Planları: sayfa kutusunun yüksekliğini ilk çizimden
 * önce ayarlar. <section class="pf-page"> açılış etiketinin hemen ardına basılır;
 * tablo HTML'i daha okunmadan çalıştığı için ilk görüntü son yükseklikle gelir,
 * altta boşluk açılıp sonra kartlar aşağı kaymaz. Hesap, JS'teki fitPage ile
 * aynıdır (fitPage sonra pencere boyutu değişince yeniden ölçer).
 */
function pf_sayfa_ilk_boy(string $id): string
{
    $id = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    return "<script>(function(p){if(!p)return;try{var t=p.getBoundingClientRect().top+window.scrollY;"
        . "if(window.innerWidth<768){var q=document.createElement('div');"
        . "q.style.cssText='position:fixed;left:-9999px;bottom:0;height:0;padding-bottom:calc(var(--bn-h, 0px) + env(safe-area-inset-bottom, 0px))';"
        . "document.body.appendChild(q);var a=parseFloat(getComputedStyle(q).paddingBottom)||0;q.remove();"
        . "p.style.height=Math.max(240,window.innerHeight-t-a-8)+'px';}"
        . "else{p.style.height=Math.max(320,window.innerHeight-t-12)+'px';}}catch(e){}})(document.getElementById('" . $id . "'));</script>";
}
