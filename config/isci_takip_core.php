<?php
// =========================================================
// config/isci_takip_core.php — İşçi Takip modülü çekirdek iş mantığı (v664)
//
// Kapsam:
//   - Kataloglar (medeni durum, eğitim durumu, ödeme tipleri, mesai tipleri)
//   - Yetki kapıları ve çavuş veri izolasyonu (owner_user_id)
//   - Doğrulama & biçimleme (TC Kimlik mod-10/11, pasaport no, telefon, tarih, para/tutar)
//   - İşçi tipleri CRUD (it_isci_tipleri — per-çavuş izole)
//   - İşçi CRUD + toplu / Excel (ReadDataOnly) ekleme (Türkçe BÜYÜK HARF, gizlilik korumalı audit)
//   - Mesai kuralları (tam/yarim/cift/fazla) & toplu giriş
//   - Aylık puantaj ızgarası & hücre/toplu güncelleme
//   - Geçerlilik tarihli ücret motoru (işçiye özel > işçi tipine özel > tümü) & hakediş hesaplama
//   - Ödeme kaydet/iptal & kronolojik cari döküm
//   - Raporlar (gunluk, haftalik, aylik, odeme, secili, eksik_ucret)
//   - Paylaşımlı üst bar & kurulum uyarısı
//
// Kurallar:
//   - PHP 8.3 strict, MySQL/MariaDB + SQLite uyumlu positional (?) PDO sorguları.
//   - Sıfır çalışma zamanı DDL.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/isci_takip_sema.php';
require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/db_tx_helpers.php';

const IT_PUANTAJ_TOPLU_ISCI_MAX  = 500;
const IT_PUANTAJ_TOPLU_GUN_MAX   = 31;
const IT_PUANTAJ_TOPLU_HUCRE_MAX = 15500;
const IT_TOPLU_ISCI_MAX          = 200;
const IT_EXCEL_MAX_BAYT          = 2097152; // 2 MB

// ── Dahili küçük yardımcılar ──────────────────────────────────────────────

function _it_h(mixed $v): string
{
    if (function_exists('h')) {
        return h($v);
    }
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function _it_aktif_depo(): string
{
    if (function_exists('active_depot')) {
        return trim((string)(active_depot() ?? ''));
    }
    return '';
}

function _it_audit(string $action, string $module, ?int $recordId = null, ?array $old = null, ?array $new = null, ?int $actorUid = null): void
{
    if (!function_exists('audit_log_event')) {
        return;
    }
    audit_log_event($action, $module, $recordId, $old, $new, $actorUid !== null && $actorUid > 0 ? $actorUid : null);
}

function _it_oturum_baslat(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    if (!headers_sent()) {
        if (function_exists('app_session_start')) {
            app_session_start();
            return;
        }
        @session_start();
        return;
    }
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        $_SESSION = [];
    }
}

// ── Sabitler ve Kataloglar ────────────────────────────────────────────────

/** @return list<string> */
function it_medeni_durumlar(): array
{
    return ['BEKAR', 'EVLİ', 'BOŞANMIŞ', 'DUL'];
}

/** @return list<string> */
function it_egitim_durumlari(): array
{
    return ['OKUR-YAZAR', 'İLKOKUL', 'ORTAOKUL', 'LİSE', 'ÖNLİSANS', 'LİSANS', 'YÜKSEK LİSANS'];
}

/** @return array<string,string> */
function it_odeme_tipleri(): array
{
    return [
        'NAKIT'  => 'NAKİT',
        'HAVALE' => 'HAVALE / EFT',
        'AVANS'  => 'AVANS',
        'DIGER'  => 'DİĞER',
    ];
}

/** @return array<string,array{kod:string,ad:string,kisa:string}> */
function it_mesai_tipleri(): array
{
    return [
        'tam'   => ['kod' => 'X', 'ad' => 'TAM MESAİ',    'kisa' => 'TAM'],
        'yarim' => ['kod' => 'Y', 'ad' => 'YARIM MESAİ',  'kisa' => 'YARIM'],
        'cift'  => ['kod' => 'Ç', 'ad' => 'ÇİFT YEVMİYE', 'kisa' => 'ÇİFT'],
        'fazla' => ['kod' => 'F', 'ad' => 'FAZLA MESAİ',  'kisa' => 'FAZLA'],
    ];
}

// ── Yetki ve Çavuş İzolasyonu ─────────────────────────────────────────────

function isci_takip_can(string $eylem = 'read'): bool
{
    if (function_exists('can_isci_takip')) {
        return can_isci_takip($eylem);
    }
    if (!function_exists('can')) {
        return false;
    }
    if (function_exists('is_admin') && is_admin()) {
        return in_array($eylem, ['read', 'create', 'edit', 'delete'], true);
    }
    $oku = can('isci_takip.read');
    return match ($eylem) {
        'read'   => $oku,
        'create' => $oku && can('isci_takip.create'),
        'edit'   => $oku && can('isci_takip.edit'),
        'delete' => $oku && can('isci_takip.delete'),
        default  => false,
    };
}

function isci_takip_tum_cavuslar_can(): bool
{
    if (function_exists('is_admin') && is_admin()) {
        return true;
    }
    return function_exists('can') && can('isci_takip.tum_cavuslar');
}

function require_isci_takip(string $eylem = 'read'): array
{
    $user = function_exists('require_login') ? require_login() : (function_exists('current_user') ? (current_user() ?? []) : []);
    if (!isci_takip_can($eylem)) {
        if (function_exists('forbidden')) {
            forbidden('Bu işlem için İşçi Takip yetkiniz yok.');
        }
        http_response_code(403);
        exit('Erişim reddedildi.');
    }
    return $user;
}

/**
 * Çavuş seçicisi seçeneklerini döndürür:
 * isci_takip.* yetkisi olan aktif kullanıcılar + it_isciler'de kaydı olan aktif kullanıcılar + $kendiUid.
 * Her satırda aktif işçi sayısını taşır.
 *
 * @return list<array{id:int,username:string,display_name:string,ad:string,aktif_isci_say:int,toplam_isci_say:int}>
 */
function isci_takip_cavus_secenekleri(PDO $pdo, int $kendiUid): array
{
    $sayilar = [];
    if (db_table_exists($pdo, 'it_isciler')) {
        try {
            $st = $pdo->query(
                'SELECT owner_user_id, '
                . 'SUM(CASE WHEN aktif = 1 THEN 1 ELSE 0 END) AS aktif_say, '
                . 'COUNT(*) AS toplam_say '
                . 'FROM it_isciler GROUP BY owner_user_id'
            );
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $sayilar[(int)$r['owner_user_id']] = [
                    'aktif'  => (int)$r['aktif_say'],
                    'toplam' => (int)$r['toplam_say'],
                ];
            }
        } catch (Throwable $e) {
            $sayilar = [];
        }
    }

    $yetkiliUidler = [];
    if (db_table_exists($pdo, 'user_roles') && db_table_exists($pdo, 'role_permissions')) {
        try {
            $st = $pdo->query(
                "SELECT DISTINCT ur.user_id "
                . "FROM user_roles ur "
                . "JOIN role_permissions rp ON rp.role_id = ur.role_id "
                . "WHERE rp.permission LIKE 'isci_takip.%'"
            );
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                $yetkiliUidler[(int)$uid] = true;
            }
        } catch (Throwable $e) {
            $yetkiliUidler = [];
        }
    }

    $out = [];
    if (db_table_exists($pdo, 'users')) {
        try {
            $st = $pdo->prepare(
                'SELECT id, username, display_name, is_active FROM users WHERE is_active = 1 OR id = ?'
            );
            $st->execute([$kendiUid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $id = (int)$u['id'];
                $aktifMi = (int)($u['is_active'] ?? 0) === 1;
                $uygun = ($id === $kendiUid)
                    || ($aktifMi && (isset($yetkiliUidler[$id]) || isset($sayilar[$id])));
                if (!$uygun) {
                    continue;
                }
                $disp = trim((string)($u['display_name'] ?? ''));
                $uname = trim((string)($u['username'] ?? ''));
                $ad = $disp !== '' ? $disp : ($uname !== '' ? $uname : ('KULLANICI #' . $id));
                $out[] = [
                    'id'              => $id,
                    'username'        => $uname,
                    'display_name'    => $disp !== '' ? $disp : $uname,
                    'ad'              => $ad,
                    'aktif_isci_say'  => $sayilar[$id]['aktif'] ?? 0,
                    'toplam_isci_say' => $sayilar[$id]['toplam'] ?? 0,
                ];
            }
        } catch (Throwable $e) {
            $out = [];
        }
    }

    if ($out === [] && $kendiUid > 0) {
        $out[] = [
            'id'              => $kendiUid,
            'username'        => '',
            'display_name'    => 'ÇAVUŞ #' . $kendiUid,
            'ad'              => 'ÇAVUŞ #' . $kendiUid,
            'aktif_isci_say'  => $sayilar[$kendiUid]['aktif'] ?? 0,
            'toplam_isci_say' => $sayilar[$kendiUid]['toplam'] ?? 0,
        ];
    }

    usort($out, static function (array $a, array $b): int {
        $cmp = strcmp(tr_kucuk($a['ad']), tr_kucuk($b['ad']));
        return $cmp !== 0 ? $cmp : ($a['id'] <=> $b['id']);
    });

    return $out;
}

/**
 * Geçerli çavuş (owner_user_id) kapsamını çözer.
 * Normal çavuş her zaman kendi user_id'sine kilitlenir; admin / tum_cavuslar
 * geçerli aktif kullanıcılar arasında geçiş yapabilir.
 *
 * @return array{owner_uid:int,owner_ad:string,tum_yetki:bool,cavuslar:list<array<string,mixed>>}
 */
function isci_takip_owner_coz(PDO $pdo, ?int $istekUid = null): array
{
    $user = function_exists('current_user') ? current_user() : null;
    $kendiUid = (int)($user['id'] ?? 0);
    $kendiDisp = trim((string)($user['display_name'] ?? ''));
    $kendiUser = trim((string)($user['username'] ?? ''));
    $kendiAd = $kendiDisp !== '' ? $kendiDisp : ($kendiUser !== '' ? $kendiUser : ('KULLANICI #' . $kendiUid));

    $tumYetki = isci_takip_tum_cavuslar_can();
    if (!$tumYetki) {
        return [
            'owner_uid' => $kendiUid,
            'owner_ad'  => $kendiAd,
            'tum_yetki' => false,
            'cavuslar'  => [],
        ];
    }

    _it_oturum_baslat();

    if ($istekUid === null && isset($_GET['cavus_uid']) && is_scalar($_GET['cavus_uid'])) {
        $ham = trim((string)$_GET['cavus_uid']);
        if ($ham !== '' && ctype_digit($ham)) {
            $istekUid = (int)$ham;
        }
    }

    $kullaniciBul = static function (int $uid) use ($pdo): ?array {
        if ($uid <= 0 || !db_table_exists($pdo, 'users')) {
            return null;
        }
        try {
            $st = $pdo->prepare('SELECT id, username, display_name, is_active FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
            $st->execute([$uid]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return null;
            }
            $disp = trim((string)($r['display_name'] ?? ''));
            $uname = trim((string)($r['username'] ?? ''));
            return [
                'id' => (int)$r['id'],
                'ad' => $disp !== '' ? $disp : ($uname !== '' ? $uname : ('KULLANICI #' . (int)$r['id'])),
            ];
        } catch (Throwable $e) {
            return null;
        }
    };

    $seciliUid = null;
    $seciliAd = $kendiAd;

    if ($istekUid !== null && $istekUid > 0) {
        if ($istekUid === $kendiUid) {
            $seciliUid = $kendiUid;
            $seciliAd = $kendiAd;
        } else {
            $bul = $kullaniciBul($istekUid);
            if ($bul !== null) {
                $seciliUid = $bul['id'];
                $seciliAd = $bul['ad'];
            }
        }
    }

    if ($seciliUid === null && !empty($_SESSION['it_secili_cavus'])) {
        $sessUid = (int)$_SESSION['it_secili_cavus'];
        if ($sessUid === $kendiUid && $kendiUid > 0) {
            $seciliUid = $kendiUid;
            $seciliAd = $kendiAd;
        } else {
            $bul = $kullaniciBul($sessUid);
            if ($bul !== null) {
                $seciliUid = $bul['id'];
                $seciliAd = $bul['ad'];
            } else {
                unset($_SESSION['it_secili_cavus']);
            }
        }
    }

    if ($seciliUid === null) {
        $seciliUid = $kendiUid;
        $seciliAd = $kendiAd;
    }

    if ($seciliUid > 0) {
        $_SESSION['it_secili_cavus'] = $seciliUid;
    }

    $cavuslar = isci_takip_cavus_secenekleri($pdo, $kendiUid);
    if ($seciliUid > 0) {
        $varMi = false;
        foreach ($cavuslar as $c) {
            if ((int)$c['id'] === $seciliUid) {
                $varMi = true;
                $seciliAd = (string)$c['ad'];
                break;
            }
        }
        if (!$varMi) {
            $cavuslar[] = [
                'id'              => $seciliUid,
                'username'        => '',
                'display_name'    => $seciliAd,
                'ad'              => $seciliAd,
                'aktif_isci_say'  => 0,
                'toplam_isci_say' => 0,
            ];
        }
    }

    return [
        'owner_uid' => $seciliUid,
        'owner_ad'  => $seciliAd,
        'tum_yetki' => true,
        'cavuslar'  => $cavuslar,
    ];
}

function isci_takip_sayfa_hazir_mi(PDO $pdo): bool
{
    return isci_takip_hazir($pdo);
}

function isci_takip_kurulum_uyari_ciz(): void
{
    $adm = function_exists('is_admin') && is_admin();
    echo '<div class="card">';
    echo '<h2>İşçi Takip Kurulumu Bekleniyor</h2>';
    if ($adm) {
        echo '<p class="muted">İşçi Takip modülü veritabanı tabloları henüz oluşturulmamış. Kurulumu tamamlamak için Şema Migrasyon panelinden İşçi Takip kartını çalıştırın.</p>';
        echo '<p><a class="btn btn-primary" href="migrate.php#isci-takip">Şema Migrasyon › İşçi Takip</a></p>';
    } else {
        echo '<p class="muted">İşçi Takip modülü veritabanı tabloları henüz kurulmamış. Lütfen sistem yöneticinizle iletişime geçin.</p>';
    }
    echo '</div>';
}

// ── Doğrulama ve Biçimleme ────────────────────────────────────────────────

function it_tc_temizle(string $tc): string
{
    return (string)preg_replace('/[\s\x{00A0}]+/u', '', $tc);
}

/**
 * TC/YKN doğrulaması: 11 rakam, ilk hane != 0, 10. ve 11. kontrol haneleri.
 * Geçerliyse null, hatalıysa Türkçe hata mesajı döner.
 */
function it_tc_dogrula(string $tc): ?string
{
    $t = it_tc_temizle($tc);
    if ($t === '') {
        return 'TC Kimlik No zorunludur.';
    }
    if (!preg_match('/^[1-9][0-9]{10}$/', $t)) {
        return 'TC Kimlik No 11 haneli rakam olmalı ve 0 ile başlamamalıdır.';
    }
    $d = array_map('intval', str_split($t));
    $tek = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
    $cift = $d[1] + $d[3] + $d[5] + $d[7];
    $h10 = (($tek * 7 - $cift) % 10 + 10) % 10;
    $h11 = ($d[0] + $d[1] + $d[2] + $d[3] + $d[4] + $d[5] + $d[6] + $d[7] + $d[8] + $d[9]) % 10;
    if ($d[9] !== $h10 || $d[10] !== $h11) {
        return 'TC Kimlik No doğrulama haneleri geçersiz.';
    }
    return null;
}

function it_pasaport_temizle(string $p): string
{
    $s = tr_buyuk_ascii($p, false);
    $s = (string)preg_replace('/[\s\x{00A0}]+/u', '', $s);
    if (mb_strlen($s, 'UTF-8') > 40) {
        $s = mb_substr($s, 0, 40, 'UTF-8');
    }
    return $s;
}

/**
 * Pasaport No doğrulaması (isteğe bağlı: boş geçerlidir; doluysa 4..40 [A-Z0-9-]).
 * Geçerliyse null, hatalıysa Türkçe hata mesajı döner.
 */
function it_pasaport_dogrula(string $p): ?string
{
    $s = tr_buyuk_ascii($p, false);
    $s = (string)preg_replace('/[\s\x{00A0}]+/u', '', $s);
    if ($s === '') {
        return null;
    }
    if (!preg_match('/^[A-Z0-9\-]{4,40}$/', $s)) {
        return 'Pasaport No 4 ile 40 karakter arasında yalnızca harf, rakam ve tire (-) içermelidir.';
    }
    return null;
}

/**
 * İşçi kimliğini (TC veya Yabancı/Pasaport) ekranda/çıktıda tek biçimde döndürür.
 */
function it_kimlik_goster(array $isci, bool $maskele = false): string
{
    if (!empty($isci['yabanci'])) {
        $pas = trim((string)($isci['pasaport_no'] ?? ''));
        if ($pas === '') {
            return 'YABANCI';
        }
        if (!$maskele) {
            return 'PASAPORT: ' . $pas;
        }
        $len = strlen($pas);
        $maskeli = $len >= 6
            ? (str_repeat('*', $len - 4) . substr($pas, -4))
            : str_repeat('*', $len);
        return 'PASAPORT: ' . $maskeli;
    }
    $tc = trim((string)($isci['tc'] ?? ''));
    if ($tc === '') {
        return '';
    }
    if (!$maskele) {
        return $tc;
    }
    $len = strlen($tc);
    if ($len === 11) {
        return substr($tc, 0, 3) . '*****' . substr($tc, -3);
    }
    return $len >= 4 ? (str_repeat('*', $len - 4) . substr($tc, -4)) : $tc;
}

function _it_ascii_anahtar(string $s): string
{
    $s = strtr($s, [
        'İ' => 'I', 'ı' => 'I', 'i' => 'I',
        'Ş' => 'S', 'ş' => 'S',
        'Ç' => 'C', 'ç' => 'C',
        'Ğ' => 'G', 'ğ' => 'G',
        'Ö' => 'O', 'ö' => 'O',
        'Ü' => 'U', 'ü' => 'U',
        'Â' => 'A', 'â' => 'A',
        'Î' => 'I', 'î' => 'I',
        'Û' => 'U', 'û' => 'U',
    ]);
    $s = strtoupper($s);
    return (string)preg_replace('/[^A-Z0-9]+/', '', $s);
}

function _it_bool_coz(mixed $v): ?bool
{
    if (is_bool($v)) {
        return $v;
    }
    if (is_int($v) || is_float($v)) {
        if ((int)$v === 1) {
            return true;
        }
        if ((int)$v === 0) {
            return false;
        }
        return null;
    }
    if (is_string($v)) {
        $k = _it_ascii_anahtar($v);
        if ($k === '' || in_array($k, ['0', 'H', 'HAYIR', 'FALSE', 'NO', 'N', 'OFF', 'TC', 'YERLI'], true)) {
            return false;
        }
        if (in_array($k, ['1', 'E', 'EVET', 'TRUE', 'YES', 'Y', 'ON', 'YABANCI', 'X'], true)) {
            return true;
        }
        return null;
    }
    return null;
}

function _it_medeni_coz(string $ham): ?string
{
    $k = _it_ascii_anahtar($ham);
    if ($k === '') {
        return null;
    }
    $harita = [
        'BEKAR'    => 'BEKAR',
        'EVLI'     => 'EVLİ',
        'BOSANMIS' => 'BOŞANMIŞ',
        'DUL'      => 'DUL',
    ];
    return $harita[$k] ?? null;
}

function _it_egitim_coz(string $ham): ?string
{
    $k = _it_ascii_anahtar($ham);
    if ($k === '') {
        return null;
    }
    $harita = [
        'OKURYAZAR'    => 'OKUR-YAZAR',
        'ILKOKUL'      => 'İLKOKUL',
        'ORTAOKUL'     => 'ORTAOKUL',
        'LISE'         => 'LİSE',
        'ONLISANS'     => 'ÖNLİSANS',
        'LISANS'       => 'LİSANS',
        'YUKSEKLISANS' => 'YÜKSEK LİSANS',
    ];
    return $harita[$k] ?? null;
}

function it_telefon_temizle(string $tel): string
{
    return (string)preg_replace('/[^0-9]/', '', $tel);
}

function it_telefon_dogrula(string $tel): ?string
{
    $ham = trim($tel);
    if ($ham === '') {
        return 'Telefon numarası zorunludur.';
    }
    if (preg_match('/[a-zA-ZçğıöşüÇĞİÖŞÜ]/u', $ham)) {
        return 'Telefon numarası harf içeremez.';
    }
    $temiz = it_telefon_temizle($ham);
    $len = strlen($temiz);
    if ($len < 10) {
        return 'Telefon numarası en az 10 haneli olmalıdır.';
    }
    if ($len > 20) {
        return 'Telefon numarası en çok 20 haneli olabilir.';
    }
    return null;
}

function it_tarih_gecerli(string $t): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m)) {
        return false;
    }
    $y = (int)$m[1];
    $a = (int)$m[2];
    $g = (int)$m[3];
    return $y >= 1900 && $y <= 2100 && checkdate($a, $g, $y);
}

/**
 * Türkçe (1.250,50 / 1250,50) ve nokta-ondalık (1250.50) tutarları hatasız float'a çevirir.
 */
function it_tutar_coz(mixed $ham): float
{
    if (is_int($ham) || is_float($ham)) {
        return round((float)$ham, 2);
    }
    if (!is_string($ham)) {
        return 0.0;
    }
    $s = trim($ham);
    if ($s === '') {
        return 0.0;
    }
    $s = str_ireplace(['₺', '$', '€', 'TRY', 'TL'], '', $s);
    $s = (string)preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $s);

    $neg = false;
    if (str_starts_with($s, '-')) {
        $neg = true;
        $s = substr($s, 1);
    } elseif (str_starts_with($s, '+')) {
        $s = substr($s, 1);
    }
    if ($s === '' || !preg_match('/^[0-9.,]+$/', $s) || !preg_match('/[0-9]/', $s)) {
        return 0.0;
    }

    $nDot = substr_count($s, '.');
    $nComma = substr_count($s, ',');

    $gruplarGecerli = static function (array $g): bool {
        if ($g === []) {
            return false;
        }
        $ilk = (string)array_shift($g);
        if (!preg_match('/^[0-9]{1,3}$/', $ilk)) {
            return false;
        }
        foreach ($g as $parca) {
            if (!preg_match('/^[0-9]{3}$/', (string)$parca)) {
                return false;
            }
        }
        return true;
    };

    if ($nDot === 0 && $nComma === 0) {
        $val = (float)$s;
    } elseif ($nDot > 0 && $nComma > 0) {
        $decPos = max((int)strrpos($s, '.'), (int)strrpos($s, ','));
        $decSep = $s[$decPos];
        $binSep = $decSep === '.' ? ',' : '.';
        $intStr = substr($s, 0, $decPos);
        $tail = substr($s, $decPos + 1);
        if (str_contains($intStr, $decSep) || ($tail !== '' && !ctype_digit($tail))) {
            return 0.0;
        }
        if (!$gruplarGecerli(explode($binSep, $intStr))) {
            return 0.0;
        }
        $val = (float)(str_replace($binSep, '', $intStr) . '.' . ($tail === '' ? '0' : $tail));
    } else {
        $sep = $nDot > 0 ? '.' : ',';
        $parcalar = explode($sep, $s);
        if (count($parcalar) > 2) {
            if (!$gruplarGecerli($parcalar)) {
                return 0.0;
            }
            $val = (float)implode('', $parcalar);
        } else {
            [$a, $b] = $parcalar;
            if (strlen($b) === 3 && preg_match('/^[1-9][0-9]{0,2}$/', $a)) {
                $val = (float)($a . $b);
            } else {
                $val = (float)(($a === '' ? '0' : $a) . '.' . ($b === '' ? '0' : $b));
            }
        }
    }

    $sonuc = round($neg ? -$val : $val, 2);
    return abs($sonuc) < 0.005 ? 0.0 : $sonuc;
}

function it_para_fmt(float $tutar): string
{
    if (abs($tutar) < 0.005) {
        $tutar = 0.0;
    }
    return number_format($tutar, 2, ',', '.') . ' ₺';
}

// ── İşçi Tipleri CRUD (it_isci_tipleri) ────────────────────────────────────

/**
 * Çavuşa ait işçi tiplerini listeler (her tipte kullanan işçi sayısı `isci_say` dahil).
 *
 * @return list<array<string,mixed>>
 */
function it_isci_tipi_listele(PDO $pdo, int $ownerUid, bool $sadeceAktif = false): array
{
    if ($ownerUid <= 0) {
        return [];
    }
    $w = ['t.owner_user_id = ?'];
    if ($sadeceAktif) {
        $w[] = 't.aktif = 1';
    }
    $order = $sadeceAktif
        ? 't.sira ASC, t.ad ASC, t.id ASC'
        : 't.aktif DESC, t.sira ASC, t.ad ASC, t.id ASC';

    $sql = 'SELECT t.*, '
         . 'COALESCE(ic.toplam_say, 0) AS isci_say, '
         . 'COALESCE(ic.aktif_say, 0) AS aktif_isci_say, '
         . 'COALESCE(uc.ucret_say, 0) AS ucret_say '
         . 'FROM it_isci_tipleri t '
         . 'LEFT JOIN ('
         . '  SELECT isci_tipi_id, COUNT(*) AS toplam_say, SUM(CASE WHEN aktif = 1 THEN 1 ELSE 0 END) AS aktif_say '
         . '  FROM it_isciler WHERE owner_user_id = ? AND isci_tipi_id IS NOT NULL GROUP BY isci_tipi_id'
         . ') ic ON ic.isci_tipi_id = t.id '
         . 'LEFT JOIN ('
         . '  SELECT isci_tipi_id, COUNT(*) AS ucret_say '
         . '  FROM it_ucretler WHERE owner_user_id = ? AND isci_tipi_id IS NOT NULL GROUP BY isci_tipi_id'
         . ') uc ON uc.isci_tipi_id = t.id '
         . 'WHERE ' . implode(' AND ', $w) . ' '
         . 'ORDER BY ' . $order;

    $st = $pdo->prepare($sql);
    $st->execute([$ownerUid, $ownerUid, $ownerUid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['owner_user_id'] = (int)$r['owner_user_id'];
        $r['aktif'] = (int)$r['aktif'];
        $r['sira'] = (int)$r['sira'];
        $r['isci_say'] = (int)($r['isci_say'] ?? 0);
        $r['aktif_isci_say'] = (int)($r['aktif_isci_say'] ?? 0);
        $r['ucret_say'] = (int)($r['ucret_say'] ?? 0);
    }
    unset($r);
    return $rows;
}

function it_isci_tipi_getir(PDO $pdo, int $ownerUid, int $tipId): ?array
{
    if ($ownerUid <= 0 || $tipId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT t.*, '
        . '(SELECT COUNT(*) FROM it_isciler i WHERE i.owner_user_id = t.owner_user_id AND i.isci_tipi_id = t.id) AS isci_say, '
        . '(SELECT COUNT(*) FROM it_ucretler u WHERE u.owner_user_id = t.owner_user_id AND u.isci_tipi_id = t.id) AS ucret_say '
        . 'FROM it_isci_tipleri t '
        . 'WHERE t.id = ? AND t.owner_user_id = ? LIMIT 1'
    );
    $st->execute([$tipId, $ownerUid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    $r['id'] = (int)$r['id'];
    $r['owner_user_id'] = (int)$r['owner_user_id'];
    $r['aktif'] = (int)$r['aktif'];
    $r['sira'] = (int)$r['sira'];
    $r['isci_say'] = (int)($r['isci_say'] ?? 0);
    $r['ucret_say'] = (int)($r['ucret_say'] ?? 0);
    return $r;
}

/**
 * İşçi tipi ekler (id=0) veya günceller (id>0).
 *
 * @return array{ok:bool,hata:?string,id?:int,alanlar?:array<string,string>,tip?:?array<string,mixed>}
 */
function it_isci_tipi_kaydet(PDO $pdo, int $ownerUid, int $actorUid, array $veri): array
{
    if ($ownerUid <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz çavuş kapsamı.'];
    }
    $id = max(0, (int)($veri['id'] ?? 0));
    $eski = null;
    if ($id > 0) {
        $eski = it_isci_tipi_getir($pdo, $ownerUid, $id);
        if ($eski === null) {
            return ['ok' => false, 'hata' => 'İşçi tipi bulunamadı.'];
        }
    }

    $ad = tr_buyuk((string)($veri['ad'] ?? ''), false);
    if ($ad === '' || mb_strlen($ad, 'UTF-8') > 80) {
        return [
            'ok'      => false,
            'hata'    => 'İşçi tipi adı 1 ile 80 karakter arasında olmalıdır.',
            'alanlar' => ['ad' => 'İşçi tipi adı 1 ile 80 karakter arasında olmalıdır.'],
        ];
    }

    $sira = array_key_exists('sira', $veri)
        ? (int)$veri['sira']
        : ($eski !== null ? (int)$eski['sira'] : 0);
    $aktif = array_key_exists('aktif', $veri)
        ? ((_it_bool_coz($veri['aktif']) === false) ? 0 : 1)
        : ($eski !== null ? (int)$eski['aktif'] : 1);

    $dup = $pdo->prepare('SELECT id FROM it_isci_tipleri WHERE owner_user_id = ? AND ad = ? AND id <> ? LIMIT 1');
    $dup->execute([$ownerUid, $ad, $id]);
    if ($dup->fetchColumn()) {
        return [
            'ok'      => false,
            'hata'    => 'Bu işçi tipi adı zaten kayıtlı.',
            'alanlar' => ['ad' => 'Bu işçi tipi adı zaten kayıtlı.'],
        ];
    }

    $simdi = date('Y-m-d H:i:s');
    $actorDb = $actorUid > 0 ? $actorUid : null;

    try {
        if ($id === 0) {
            $st = $pdo->prepare(
                'INSERT INTO it_isci_tipleri (owner_user_id, ad, aktif, sira, created_by, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$ownerUid, $ad, $aktif, $sira, $actorDb, $simdi, $simdi]);
            $yeniId = (int)$pdo->lastInsertId();
            _it_audit('create', 'isci_takip_isci_tipi', $yeniId, null, [
                'owner_user_id' => $ownerUid,
                'ad'            => $ad,
                'aktif'         => $aktif,
                'sira'          => $sira,
            ], $actorUid);
            return [
                'ok'   => true,
                'hata' => null,
                'id'   => $yeniId,
                'tip'  => it_isci_tipi_getir($pdo, $ownerUid, $yeniId),
            ];
        }

        $st = $pdo->prepare(
            'UPDATE it_isci_tipleri SET ad = ?, aktif = ?, sira = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?'
        );
        $st->execute([$ad, $aktif, $sira, $simdi, $id, $ownerUid]);
        _it_audit('update', 'isci_takip_isci_tipi', $id, [
            'owner_user_id' => $ownerUid,
            'ad'            => (string)$eski['ad'],
            'aktif'         => (int)$eski['aktif'],
            'sira'          => (int)$eski['sira'],
        ], [
            'owner_user_id' => $ownerUid,
            'ad'            => $ad,
            'aktif'         => $aktif,
            'sira'          => $sira,
        ], $actorUid);
        return [
            'ok'   => true,
            'hata' => null,
            'id'   => $id,
            'tip'  => it_isci_tipi_getir($pdo, $ownerUid, $id),
        ];
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            return [
                'ok'      => false,
                'hata'    => 'Bu işçi tipi adı zaten kayıtlı.',
                'alanlar' => ['ad' => 'Bu işçi tipi adı zaten kayıtlı.'],
            ];
        }
        error_log('[it_isci_tipi_kaydet] ' . $e->getMessage());
        return ['ok' => false, 'hata' => 'İşçi tipi kaydedilirken bir veritabanı hatası oluştu.'];
    }
}

/**
 * İşçi tipini siler (herhangi bir işçi veya ücret tanımında kullanılıyorsa silmeyi engeller).
 *
 * @return array{ok:bool,hata:?string,id?:int}
 */
function it_isci_tipi_sil(PDO $pdo, int $ownerUid, int $actorUid, int $tipId): array
{
    if ($ownerUid <= 0 || $tipId <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz işçi tipi.'];
    }

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $tipId): array {
        $lock = db_for_update($pdo);
        $st = $pdo->prepare("SELECT * FROM it_isci_tipleri WHERE id = ? AND owner_user_id = ? LIMIT 1$lock");
        $st->execute([$tipId, $ownerUid]);
        $eski = $st->fetch(PDO::FETCH_ASSOC);
        if (!$eski) {
            return ['ok' => false, 'hata' => 'İşçi tipi bulunamadı.'];
        }

        $stI = $pdo->prepare('SELECT COUNT(*) FROM it_isciler WHERE owner_user_id = ? AND isci_tipi_id = ?');
        $stI->execute([$ownerUid, $tipId]);
        $isciSay = (int)$stI->fetchColumn();
        if ($isciSay > 0) {
            return [
                'ok'   => false,
                'hata' => "Bu işçi tipine bağlı {$isciSay} işçi bulunduğu için silinemez; bunun yerine pasif yapabilirsiniz.",
            ];
        }

        $stU = $pdo->prepare('SELECT COUNT(*) FROM it_ucretler WHERE owner_user_id = ? AND isci_tipi_id = ?');
        $stU->execute([$ownerUid, $tipId]);
        $ucretSay = (int)$stU->fetchColumn();
        if ($ucretSay > 0) {
            return [
                'ok'   => false,
                'hata' => "Bu işçi tipine tanımlı {$ucretSay} ücret kaydı bulunduğu için silinemez; bunun yerine pasif yapabilirsiniz.",
            ];
        }

        $pdo->prepare('DELETE FROM it_isci_tipleri WHERE id = ? AND owner_user_id = ?')->execute([$tipId, $ownerUid]);

        _it_audit('delete', 'isci_takip_isci_tipi', $tipId, [
            'owner_user_id' => $ownerUid,
            'ad'            => (string)$eski['ad'],
            'aktif'         => (int)$eski['aktif'],
            'sira'          => (int)$eski['sira'],
        ], null, $actorUid);

        return ['ok' => true, 'hata' => null, 'id' => $tipId];
    });
}

// ── İşçi CRUD (it_isciler) ────────────────────────────────────────────────

/**
 * @param array{q?:string,aktif?:string|int,isci_tipi_id?:string|int,yabanci?:string|int} $filtre
 * @return list<array<string,mixed>>
 */
function it_isci_listele(PDO $pdo, int $ownerUid, array $filtre = []): array
{
    if ($ownerUid <= 0) {
        return [];
    }
    $w = ['i.owner_user_id = ?'];
    $p = [$ownerUid];

    $aktif = (string)($filtre['aktif'] ?? 'tumu');
    if ($aktif === '1') {
        $w[] = 'i.aktif = 1';
    } elseif ($aktif === '0') {
        $w[] = 'i.aktif = 0';
    }

    $tipFiltre = $filtre['isci_tipi_id'] ?? null;
    if ($tipFiltre !== null && $tipFiltre !== '' && (string)$tipFiltre !== 'tumu') {
        $tipStr = trim((string)$tipFiltre);
        if ($tipStr === 'yok' || $tipStr === 'tipsiz') {
            $w[] = 'i.isci_tipi_id IS NULL';
        } elseif (ctype_digit($tipStr) && (int)$tipStr > 0) {
            $w[] = 'i.isci_tipi_id = ?';
            $p[] = (int)$tipStr;
        }
    }

    $yabanciFiltre = (string)($filtre['yabanci'] ?? 'tumu');
    if ($yabanciFiltre === '1') {
        $w[] = 'i.yabanci = 1';
    } elseif ($yabanciFiltre === '0') {
        $w[] = 'i.yabanci = 0';
    }

    $q = trim((string)($filtre['q'] ?? ''));
    if ($q !== '') {
        $w[] = tr_arama_like(['i.ad_soyad', 'i.tc', 'i.pasaport_no', 'i.telefon', 'i.aciklama', 't.ad'], $q, $p);
    }

    $sql = 'SELECT i.*, COALESCE(t.ad, \'\') AS isci_tipi_ad '
         . 'FROM it_isciler i '
         . 'LEFT JOIN it_isci_tipleri t ON t.id = i.isci_tipi_id AND t.owner_user_id = i.owner_user_id '
         . 'WHERE ' . implode(' AND ', $w) . ' '
         . 'ORDER BY i.aktif DESC, i.ad_soyad ASC, i.id ASC';
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['owner_user_id'] = (int)$r['owner_user_id'];
        $r['aktif'] = (int)$r['aktif'];
        $r['yabanci'] = (int)($r['yabanci'] ?? 0);
        $r['tc'] = ($r['tc'] !== null && $r['tc'] !== '') ? (string)$r['tc'] : null;
        $r['pasaport_no'] = ($r['pasaport_no'] !== null && $r['pasaport_no'] !== '') ? (string)$r['pasaport_no'] : null;
        $r['isci_tipi_id'] = ($r['isci_tipi_id'] !== null && (int)$r['isci_tipi_id'] > 0) ? (int)$r['isci_tipi_id'] : null;
        $r['isci_tipi_ad'] = (string)($r['isci_tipi_ad'] ?? '');
    }
    unset($r);
    return $rows;
}

function it_isci_getir(PDO $pdo, int $ownerUid, int $isciId): ?array
{
    if ($ownerUid <= 0 || $isciId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT i.*, COALESCE(t.ad, \'\') AS isci_tipi_ad '
        . 'FROM it_isciler i '
        . 'LEFT JOIN it_isci_tipleri t ON t.id = i.isci_tipi_id AND t.owner_user_id = i.owner_user_id '
        . 'WHERE i.id = ? AND i.owner_user_id = ? LIMIT 1'
    );
    $st->execute([$isciId, $ownerUid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    $r['id'] = (int)$r['id'];
    $r['owner_user_id'] = (int)$r['owner_user_id'];
    $r['aktif'] = (int)$r['aktif'];
    $r['yabanci'] = (int)($r['yabanci'] ?? 0);
    $r['tc'] = ($r['tc'] !== null && $r['tc'] !== '') ? (string)$r['tc'] : null;
    $r['pasaport_no'] = ($r['pasaport_no'] !== null && $r['pasaport_no'] !== '') ? (string)$r['pasaport_no'] : null;
    $r['isci_tipi_id'] = ($r['isci_tipi_id'] !== null && (int)$r['isci_tipi_id'] > 0) ? (int)$r['isci_tipi_id'] : null;
    $r['isci_tipi_ad'] = (string)($r['isci_tipi_ad'] ?? '');
    return $r;
}

/**
 * İşçi kartı ekler (id=0) veya günceller (id>0).
 * Tüm metinler Türkçe BÜYÜK HARF ile kaydedilir; audit'e tam TC/Pasaport yazılmaz.
 *
 * @return array{ok:bool,hata:?string,id?:int,alanlar?:array<string,string>,isci?:?array<string,mixed>}
 */
function it_isci_kaydet(PDO $pdo, int $ownerUid, int $actorUid, array $veri): array
{
    if ($ownerUid <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz çavuş kapsamı.'];
    }
    $id = max(0, (int)($veri['id'] ?? 0));
    $eski = null;
    if ($id > 0) {
        $eski = it_isci_getir($pdo, $ownerUid, $id);
        if ($eski === null) {
            return ['ok' => false, 'hata' => 'İşçi bulunamadı.'];
        }
    }

    $veri = tr_buyuk_alanlar(
        $veri,
        ['ad_soyad', 'medeni_durum', 'egitim_durum'],
        ['aciklama']
    );

    $yabanci = (_it_bool_coz($veri['yabanci'] ?? false) === true);
    $adSoyad = (string)($veri['ad_soyad'] ?? '');
    $telHam = (string)($veri['telefon'] ?? '');
    $medeniHam = (string)($veri['medeni_durum'] ?? '');
    $egitimHam = (string)($veri['egitim_durum'] ?? '');
    $medeni = _it_medeni_coz($medeniHam) ?? $medeniHam;
    $egitim = _it_egitim_coz($egitimHam) ?? $egitimHam;
    $aciklama = (string)($veri['aciklama'] ?? '');
    $depo = trim((string)($veri['depo'] ?? ($eski['depo'] ?? _it_aktif_depo())));
    if (mb_strlen($depo, 'UTF-8') > 120) {
        $depo = mb_substr($depo, 0, 120, 'UTF-8');
    }

    $alanlar = [];
    $tcDb = null;
    $pasaportDb = null;

    if ($yabanci) {
        $pasHam = trim((string)($veri['pasaport_no'] ?? ''));
        if ($pasHam === '' && trim((string)($veri['tc'] ?? '')) !== '') {
            $pasHam = trim((string)$veri['tc']);
        }
        $pasHata = it_pasaport_dogrula($pasHam);
        if ($pasHata !== null) {
            $alanlar['pasaport_no'] = $pasHata;
        } else {
            $pasTemiz = it_pasaport_temizle($pasHam);
            $pasaportDb = $pasTemiz === '' ? null : $pasTemiz;
        }
    } else {
        $tc = it_tc_temizle((string)($veri['tc'] ?? ''));
        $tcHata = it_tc_dogrula($tc);
        if ($tcHata !== null) {
            $alanlar['tc'] = $tcHata;
        } else {
            $tcDb = $tc;
        }
    }

    $tipIdDb = null;
    if (array_key_exists('isci_tipi_id', $veri)) {
        $hamTipId = max(0, (int)$veri['isci_tipi_id']);
        $tipIdDb = $hamTipId > 0 ? $hamTipId : null;
    } elseif ($eski !== null) {
        $tipIdDb = $eski['isci_tipi_id'] !== null ? (int)$eski['isci_tipi_id'] : null;
    }

    if ($tipIdDb !== null) {
        $tipKayit = it_isci_tipi_getir($pdo, $ownerUid, $tipIdDb);
        if ($tipKayit === null) {
            $alanlar['isci_tipi_id'] = 'Seçilen işçi tipi bulunamadı veya bu çavuşa ait değil.';
        } else {
            $eskiTipId = $eski !== null && $eski['isci_tipi_id'] !== null ? (int)$eski['isci_tipi_id'] : null;
            if ((int)$tipKayit['aktif'] !== 1 && ($eski === null || $eskiTipId !== $tipIdDb)) {
                $alanlar['isci_tipi_id'] = 'Pasif işçi tipi seçilemez.';
            }
        }
    }

    if ($adSoyad === '' || mb_strlen($adSoyad, 'UTF-8') > 150) {
        $alanlar['ad_soyad'] = 'Ad Soyad 1 ile 150 karakter arasında olmalıdır.';
    }
    $telHata = it_telefon_dogrula($telHam);
    if ($telHata !== null) {
        $alanlar['telefon'] = $telHata;
    }
    if (!in_array($medeni, it_medeni_durumlar(), true)) {
        $alanlar['medeni_durum'] = 'Geçerli bir medeni durum seçin.';
    }
    if (!in_array($egitim, it_egitim_durumlari(), true)) {
        $alanlar['egitim_durum'] = 'Geçerli bir eğitim durumu seçin.';
    }
    if (mb_strlen($aciklama, 'UTF-8') > 2000) {
        $alanlar['aciklama'] = 'Açıklama en çok 2000 karakter olabilir.';
    }

    if ($alanlar !== []) {
        return ['ok' => false, 'hata' => (string)reset($alanlar), 'alanlar' => $alanlar];
    }

    $telefon = it_telefon_temizle($telHam);
    $aciklamaDb = $aciklama === '' ? null : $aciklama;
    $aktif = array_key_exists('aktif', $veri)
        ? ((_it_bool_coz($veri['aktif']) === false) ? 0 : 1)
        : ($eski !== null ? (int)$eski['aktif'] : 1);

    if (!$yabanci && $tcDb !== null) {
        $dup = $pdo->prepare('SELECT id FROM it_isciler WHERE owner_user_id = ? AND tc = ? AND id <> ? LIMIT 1');
        $dup->execute([$ownerUid, $tcDb, $id]);
        if ($dup->fetchColumn()) {
            return [
                'ok'      => false,
                'hata'    => 'Bu TC Kimlik Numarası ile kayıtlı bir işçi zaten mevcut.',
                'alanlar' => ['tc' => 'Bu TC Kimlik Numarası zaten kayıtlı.'],
            ];
        }
    }
    if ($yabanci && $pasaportDb !== null) {
        $dupP = $pdo->prepare('SELECT id FROM it_isciler WHERE owner_user_id = ? AND pasaport_no = ? AND id <> ? LIMIT 1');
        $dupP->execute([$ownerUid, $pasaportDb, $id]);
        if ($dupP->fetchColumn()) {
            return [
                'ok'      => false,
                'hata'    => 'Bu Pasaport Numarası ile kayıtlı bir işçi zaten mevcut.',
                'alanlar' => ['pasaport_no' => 'Bu Pasaport Numarası zaten kayıtlı.'],
            ];
        }
    }

    $simdi = date('Y-m-d H:i:s');
    $actorDb = $actorUid > 0 ? $actorUid : null;
    $yabanciDb = $yabanci ? 1 : 0;
    $kimlikSon4 = !$yabanci && $tcDb !== null
        ? substr($tcDb, -4)
        : ($pasaportDb !== null ? substr($pasaportDb, -4) : '');

    try {
        if ($id === 0) {
            $st = $pdo->prepare(
                'INSERT INTO it_isciler '
                . '(owner_user_id, tc, yabanci, pasaport_no, isci_tipi_id, ad_soyad, telefon, medeni_durum, egitim_durum, aciklama, depo, aktif, created_by, updated_by, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $ownerUid, $tcDb, $yabanciDb, $pasaportDb, $tipIdDb, $adSoyad, $telefon, $medeni, $egitim,
                $aciklamaDb, $depo, $aktif, $actorDb, $actorDb, $simdi, $simdi,
            ]);
            $yeniId = (int)$pdo->lastInsertId();
            _it_audit('create', 'isci_takip_isci', $yeniId, null, [
                'owner_user_id' => $ownerUid,
                'yabanci'       => $yabanciDb,
                'kimlik_son4'   => $kimlikSon4,
                'isci_tipi_id'  => $tipIdDb,
                'medeni_durum'  => $medeni,
                'egitim_durum'  => $egitim,
                'aktif'         => $aktif,
            ], $actorUid);
            return ['ok' => true, 'hata' => null, 'id' => $yeniId, 'isci' => it_isci_getir($pdo, $ownerUid, $yeniId)];
        }

        $st = $pdo->prepare(
            'UPDATE it_isciler '
            . 'SET tc = ?, yabanci = ?, pasaport_no = ?, isci_tipi_id = ?, ad_soyad = ?, telefon = ?, medeni_durum = ?, egitim_durum = ?, aciklama = ?, depo = ?, aktif = ?, updated_by = ?, updated_at = ? '
            . 'WHERE id = ? AND owner_user_id = ?'
        );
        $st->execute([
            $tcDb, $yabanciDb, $pasaportDb, $tipIdDb, $adSoyad, $telefon, $medeni, $egitim, $aciklamaDb,
            $depo, $aktif, $actorDb, $simdi, $id, $ownerUid,
        ]);

        $eskiYabanci = !empty($eski['yabanci']) ? 1 : 0;
        $eskiKimlikSon4 = $eskiYabanci === 0
            ? substr((string)($eski['tc'] ?? ''), -4)
            : (($eski['pasaport_no'] ?? null) !== null && $eski['pasaport_no'] !== '' ? substr((string)$eski['pasaport_no'], -4) : '');

        _it_audit('update', 'isci_takip_isci', $id, [
            'owner_user_id' => $ownerUid,
            'yabanci'       => $eskiYabanci,
            'kimlik_son4'   => $eskiKimlikSon4,
            'isci_tipi_id'  => $eski['isci_tipi_id'],
            'medeni_durum'  => (string)$eski['medeni_durum'],
            'egitim_durum'  => (string)$eski['egitim_durum'],
            'aktif'         => (int)$eski['aktif'],
        ], [
            'owner_user_id' => $ownerUid,
            'yabanci'       => $yabanciDb,
            'kimlik_son4'   => $kimlikSon4,
            'isci_tipi_id'  => $tipIdDb,
            'medeni_durum'  => $medeni,
            'egitim_durum'  => $egitim,
            'aktif'         => $aktif,
        ], $actorUid);
        return ['ok' => true, 'hata' => null, 'id' => $id, 'isci' => it_isci_getir($pdo, $ownerUid, $id)];
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            return [
                'ok'      => false,
                'hata'    => 'Bu kimlik numarası ile kayıtlı bir işçi zaten mevcut.',
                'alanlar' => [$yabanci ? 'pasaport_no' : 'tc' => 'Bu kimlik numarası zaten kayıtlı.'],
            ];
        }
        error_log('[it_isci_kaydet] ' . $e->getMessage());
        return ['ok' => false, 'hata' => 'İşçi kaydedilirken bir veritabanı hatası oluştu.'];
    }
}

// ── Toplu İşçi Ekleme ve Excel Okuma (v664) ───────────────────────────────

/**
 * Toplu işçi satırlarını doğrular (DB'ye yazmaz).
 *
 * @param list<array<string,mixed>> $satirlar
 * @return array{ok:bool,hata:?string,sadece_kontrol:bool,toplam_say:int,gecerli_say:int,hatali_say:int,eklenen_say:int,satirlar:list<array<string,mixed>>}
 */
function it_isci_toplu_dogrula(PDO $pdo, int $ownerUid, array $satirlar): array
{
    return it_isci_toplu_kaydet($pdo, $ownerUid, 0, $satirlar, true);
}

/**
 * En fazla IT_TOPLU_ISCI_MAX (200) işçiyi doğrular ve ($sadeceKontrol=false ise) geçerli olanları kaydeder.
 * Hatalı satırlar atlanır ve exact hata mesajlarıyla birlikte geri döndürülür.
 *
 * @param list<array<string,mixed>> $satirlar
 * @return array{ok:bool,hata:?string,sadece_kontrol:bool,toplam_say:int,gecerli_say:int,hatali_say:int,eklenen_say:int,satirlar:list<array<string,mixed>>}
 */
function it_isci_toplu_kaydet(PDO $pdo, int $ownerUid, int $actorUid, array $satirlar, bool $sadeceKontrol = false): array
{
    $bosSonuc = static fn(string $h): array => [
        'ok'             => false,
        'hata'           => $h,
        'sadece_kontrol' => $sadeceKontrol,
        'toplam_say'     => 0,
        'gecerli_say'    => 0,
        'hatali_say'     => 0,
        'eklenen_say'    => 0,
        'satirlar'       => [],
    ];

    if ($ownerUid <= 0) {
        return $bosSonuc('Geçersiz çavuş kapsamı.');
    }

    // Tamamen boş satırları atla
    $doluSatirlar = [];
    foreach ($satirlar as $idx => $ham) {
        if (!is_array($ham)) {
            continue;
        }
        $tcS = trim((string)($ham['tc'] ?? ''));
        $pasS = trim((string)($ham['pasaport_no'] ?? ''));
        $adS = trim((string)($ham['ad_soyad'] ?? ''));
        $telS = trim((string)($ham['telefon'] ?? ''));
        $tipIdS = (int)($ham['isci_tipi_id'] ?? 0);
        $tipAdS = trim((string)($ham['isci_tipi_ad'] ?? ''));
        $medS = trim((string)($ham['medeni_durum'] ?? ''));
        $egS = trim((string)($ham['egitim_durum'] ?? ''));
        $acS = trim((string)($ham['aciklama'] ?? ''));
        $yabHam = $ham['yabanci'] ?? '';
        $yabDolu = is_string($yabHam)
            ? (trim($yabHam) !== '' && _it_bool_coz($yabHam) !== false)
            : (!empty($yabHam));

        if (
            $tcS === '' && $pasS === '' && $adS === '' && $telS === ''
            && $tipIdS <= 0 && $tipAdS === '' && $medS === '' && $egS === '' && $acS === '' && !$yabDolu
        ) {
            continue;
        }
        $doluSatirlar[] = ['ham' => $ham, 'kaynak_index' => $idx];
    }

    if ($doluSatirlar === []) {
        return $bosSonuc('Eklenecek en az bir işçi satırı girin.');
    }
    if (count($doluSatirlar) > IT_TOPLU_ISCI_MAX) {
        return $bosSonuc('Tek seferde en çok ' . IT_TOPLU_ISCI_MAX . ' işçi eklenebilir (' . count($doluSatirlar) . ' satır gönderildi).');
    }

    // Mevcut işçi tiplerini ve mevcut TC / Pasaport kayıtlarını tek sorguda yükle
    $tiplerById = [];
    $aktifTiplerByAd = [];
    $tumTiplerByAd = [];
    foreach (it_isci_tipi_listele($pdo, $ownerUid, false) as $t) {
        $tiplerById[(int)$t['id']] = $t;
        $tumTiplerByAd[(string)$t['ad']] = $t;
        if ((int)$t['aktif'] === 1) {
            $aktifTiplerByAd[(string)$t['ad']] = $t;
        }
    }

    $mevcutTc = [];
    $mevcutPasaport = [];
    $stM = $pdo->prepare('SELECT tc, pasaport_no FROM it_isciler WHERE owner_user_id = ?');
    $stM->execute([$ownerUid]);
    foreach ($stM->fetchAll(PDO::FETCH_ASSOC) as $mr) {
        if ($mr['tc'] !== null && $mr['tc'] !== '') {
            $mevcutTc[(string)$mr['tc']] = true;
        }
        if ($mr['pasaport_no'] !== null && $mr['pasaport_no'] !== '') {
            $mevcutPasaport[(string)$mr['pasaport_no']] = true;
        }
    }

    $gorulenTc = [];
    $gorulenPasaport = [];
    $hazirSatirlar = [];
    $gecerliSay = 0;
    $hataliSay = 0;

    foreach ($doluSatirlar as $siraIdx => $paket) {
        $ham = $paket['ham'];
        $satirNo = isset($ham['satir_no']) && (int)$ham['satir_no'] > 0
            ? (int)$ham['satir_no']
            : ($siraIdx + 1);

        $hatalar = [];
        $alanHatalari = [];

        // Yabancı flag çözümlemesi
        $yabCoz = array_key_exists('yabanci', $ham) ? _it_bool_coz($ham['yabanci']) : false;
        if ($yabCoz === null) {
            $alanHatalari['yabanci'] = 'Yabancı alanı E/H (veya 1/0) olmalıdır.';
            $hatalar[] = $alanHatalari['yabanci'];
            $yabanci = false;
        } else {
            $yabanci = $yabCoz;
        }

        // Kimlik (TC / Pasaport No)
        $tcRaw = trim((string)($ham['tc'] ?? ''));
        $pasRaw = trim((string)($ham['pasaport_no'] ?? ''));
        $tcTemiz = '';
        $pasTemiz = '';
        $tcDb = null;
        $pasaportDb = null;

        if ($yabanci) {
            if ($pasRaw === '' && $tcRaw !== '') {
                $pasRaw = $tcRaw;
            }
            $pasTemiz = it_pasaport_temizle($pasRaw);
            $pasHata = it_pasaport_dogrula($pasRaw);
            if ($pasHata !== null) {
                $alanHatalari['pasaport_no'] = $pasHata;
                $hatalar[] = $pasHata;
            } elseif ($pasTemiz !== '') {
                $pasaportDb = $pasTemiz;
                if (isset($mevcutPasaport[$pasaportDb])) {
                    $m = 'Bu Pasaport Numarası sistemde zaten kayıtlı.';
                    $alanHatalari['pasaport_no'] = $m;
                    $hatalar[] = $m;
                } elseif (isset($gorulenPasaport[$pasaportDb])) {
                    $m = 'Bu Pasaport Numarası listede birden fazla satırda kullanılmış (satır #' . $gorulenPasaport[$pasaportDb] . ').';
                    $alanHatalari['pasaport_no'] = $m;
                    $hatalar[] = $m;
                } else {
                    $gorulenPasaport[$pasaportDb] = $satirNo;
                }
            }
        } else {
            $tcTemiz = it_tc_temizle($tcRaw);
            $tcHata = it_tc_dogrula($tcTemiz);
            if ($tcHata !== null) {
                $alanHatalari['tc'] = $tcHata;
                $hatalar[] = $tcHata;
            } else {
                $tcDb = $tcTemiz;
                if (isset($mevcutTc[$tcDb])) {
                    $m = 'Bu TC Kimlik Numarası sistemde zaten kayıtlı.';
                    $alanHatalari['tc'] = $m;
                    $hatalar[] = $m;
                } elseif (isset($gorulenTc[$tcDb])) {
                    $m = 'Bu TC Kimlik Numarası listede birden fazla satırda kullanılmış (satır #' . $gorulenTc[$tcDb] . ').';
                    $alanHatalari['tc'] = $m;
                    $hatalar[] = $m;
                } else {
                    $gorulenTc[$tcDb] = $satirNo;
                }
            }
        }

        // Ad Soyad
        $adSoyad = tr_buyuk((string)($ham['ad_soyad'] ?? ''), false);
        if ($adSoyad === '' || mb_strlen($adSoyad, 'UTF-8') > 150) {
            $alanHatalari['ad_soyad'] = 'Ad Soyad 1 ile 150 karakter arasında olmalıdır.';
            $hatalar[] = $alanHatalari['ad_soyad'];
        }

        // Telefon
        $telHam = trim((string)($ham['telefon'] ?? ''));
        $telHata = it_telefon_dogrula($telHam);
        $telTemiz = it_telefon_temizle($telHam);
        if ($telHata !== null) {
            $alanHatalari['telefon'] = $telHata;
            $hatalar[] = $telHata;
            $telSonuc = $telHam;
        } else {
            $telSonuc = $telTemiz;
        }

        // İşçi Tipi (isci_tipi_id veya isci_tipi_ad)
        $tipIdHam = max(0, (int)($ham['isci_tipi_id'] ?? 0));
        $tipAdHam = tr_buyuk((string)($ham['isci_tipi_ad'] ?? ''), false);
        $tipIdDb = null;
        $tipAdSonuc = '';

        if ($tipIdHam > 0) {
            if (!isset($tiplerById[$tipIdHam])) {
                $m = 'Seçilen işçi tipi bulunamadı.';
                $alanHatalari['isci_tipi_id'] = $m;
                $hatalar[] = $m;
            } elseif ((int)$tiplerById[$tipIdHam]['aktif'] !== 1) {
                $m = 'Pasif işçi tipi seçilemez.';
                $alanHatalari['isci_tipi_id'] = $m;
                $hatalar[] = $m;
                $tipAdSonuc = (string)$tiplerById[$tipIdHam]['ad'];
            } else {
                $tipIdDb = $tipIdHam;
                $tipAdSonuc = (string)$tiplerById[$tipIdHam]['ad'];
            }
        } elseif ($tipAdHam !== '') {
            if (isset($aktifTiplerByAd[$tipAdHam])) {
                $tipIdDb = (int)$aktifTiplerByAd[$tipAdHam]['id'];
                $tipAdSonuc = (string)$aktifTiplerByAd[$tipAdHam]['ad'];
            } elseif (isset($tumTiplerByAd[$tipAdHam])) {
                $m = "İşçi tipi '{$tipAdHam}' pasif durumda.";
                $alanHatalari['isci_tipi_id'] = $m;
                $hatalar[] = $m;
                $tipAdSonuc = $tipAdHam;
            } else {
                $m = "İşçi tipi '{$tipAdHam}' bulunamadı.";
                $alanHatalari['isci_tipi_id'] = $m;
                $hatalar[] = $m;
                $tipAdSonuc = $tipAdHam;
            }
        }

        // Medeni Durum
        $medHam = trim((string)($ham['medeni_durum'] ?? ''));
        $medCoz = _it_medeni_coz($medHam);
        if ($medCoz === null) {
            $m = 'Geçerli bir medeni durum seçin (BEKAR, EVLİ, BOŞANMIŞ, DUL).';
            $alanHatalari['medeni_durum'] = $m;
            $hatalar[] = $m;
            $medSonuc = tr_buyuk($medHam, false);
        } else {
            $medSonuc = $medCoz;
        }

        // Eğitim Durumu
        $egHam = trim((string)($ham['egitim_durum'] ?? ''));
        $egCoz = _it_egitim_coz($egHam);
        if ($egCoz === null) {
            $m = 'Geçerli bir eğitim durumu seçin.';
            $alanHatalari['egitim_durum'] = $m;
            $hatalar[] = $m;
            $egSonuc = tr_buyuk($egHam, false);
        } else {
            $egSonuc = $egCoz;
        }

        // Açıklama
        $aciklama = tr_buyuk((string)($ham['aciklama'] ?? ''), true);
        if (mb_strlen($aciklama, 'UTF-8') > 2000) {
            $m = 'Açıklama en çok 2000 karakter olabilir.';
            $alanHatalari['aciklama'] = $m;
            $hatalar[] = $m;
        }

        $okSatir = $hatalar === [];
        if ($okSatir) {
            $gecerliSay++;
        } else {
            $hataliSay++;
        }

        $hazirSatirlar[] = [
            'satir_no'      => $satirNo,
            'ok'            => $okSatir,
            'durum'         => $okSatir ? 'gecerli' : 'hatali',
            'id'            => null,
            'hatalar'       => $hatalar,
            'alan_hatalari' => $alanHatalari,
            'yabanci'       => $yabanci ? 1 : 0,
            'tc'            => $yabanci ? '' : ($tcDb ?? $tcTemiz),
            'pasaport_no'   => $yabanci ? ($pasaportDb ?? ($pasTemiz !== '' ? $pasTemiz : $pasRaw)) : '',
            'kimlik_girdi'  => $yabanci ? ($pasaportDb ?? ($pasTemiz !== '' ? $pasTemiz : $pasRaw)) : ($tcDb ?? $tcRaw),
            'ad_soyad'      => $adSoyad,
            'telefon'       => $telSonuc,
            'isci_tipi_id'  => $tipIdDb,
            'isci_tipi_ad'  => $tipAdSonuc,
            'medeni_durum'  => $medSonuc,
            'egitim_durum'  => $egSonuc,
            'aciklama'      => $aciklama,
            '_tc_db'        => $tcDb,
            '_pas_db'       => $pasaportDb,
        ];
    }

    if ($sadeceKontrol) {
        foreach ($hazirSatirlar as &$hs) {
            unset($hs['_tc_db'], $hs['_pas_db']);
        }
        unset($hs);
        return [
            'ok'             => true,
            'hata'           => null,
            'sadece_kontrol' => true,
            'toplam_say'     => count($hazirSatirlar),
            'gecerli_say'    => $gecerliSay,
            'hatali_say'     => $hataliSay,
            'eklenen_say'    => 0,
            'satirlar'       => $hazirSatirlar,
        ];
    }

    $depo = _it_aktif_depo();
    if (mb_strlen($depo, 'UTF-8') > 120) {
        $depo = mb_substr($depo, 0, 120, 'UTF-8');
    }
    $simdi = date('Y-m-d H:i:s');
    $actorDb = $actorUid > 0 ? $actorUid : null;

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $actorDb, $depo, $simdi, &$hazirSatirlar): array {
        $ins = $pdo->prepare(
            'INSERT INTO it_isciler '
            . '(owner_user_id, tc, yabanci, pasaport_no, isci_tipi_id, ad_soyad, telefon, medeni_durum, egitim_durum, aciklama, depo, aktif, created_by, updated_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)'
        );

        $eklenenSay = 0;
        $sonHataliSay = 0;

        foreach ($hazirSatirlar as &$hs) {
            $tcDb = $hs['_tc_db'];
            $pasDb = $hs['_pas_db'];
            unset($hs['_tc_db'], $hs['_pas_db']);

            if (!$hs['ok']) {
                $hs['durum'] = 'hatali';
                $sonHataliSay++;
                continue;
            }

            try {
                $ins->execute([
                    $ownerUid,
                    $tcDb,
                    (int)$hs['yabanci'],
                    $pasDb,
                    $hs['isci_tipi_id'],
                    (string)$hs['ad_soyad'],
                    (string)$hs['telefon'],
                    (string)$hs['medeni_durum'],
                    (string)$hs['egitim_durum'],
                    $hs['aciklama'] === '' ? null : (string)$hs['aciklama'],
                    $depo,
                    $actorDb,
                    $actorDb,
                    $simdi,
                    $simdi,
                ]);
                $hs['id'] = (int)$pdo->lastInsertId();
                $hs['durum'] = 'eklendi';
                $eklenenSay++;
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') {
                    $hs['ok'] = false;
                    $hs['durum'] = 'hatali';
                    $m = 'Bu kimlik numarası sistemde zaten kayıtlı.';
                    $hs['hatalar'][] = $m;
                    $hs['alan_hatalari'][$hs['yabanci'] ? 'pasaport_no' : 'tc'] = $m;
                    $sonHataliSay++;
                    continue;
                }
                throw $e;
            }
        }
        unset($hs);

        if ($eklenenSay > 0) {
            _it_audit('bulk_create', 'isci_takip_isci', null, null, [
                'owner_user_id' => $ownerUid,
                'eklenen_say'   => $eklenenSay,
                'hatali_say'    => $sonHataliSay,
                'toplam_say'    => count($hazirSatirlar),
            ], $actorUid);
        }

        $okGenel = $eklenenSay > 0;
        $hataGenel = $okGenel ? null : 'Hiçbir satır kaydedilemedi; lütfen hatalı satırları düzeltin.';

        return [
            'ok'             => $okGenel,
            'hata'           => $hataGenel,
            'sadece_kontrol' => false,
            'toplam_say'     => count($hazirSatirlar),
            'gecerli_say'    => $eklenenSay,
            'hatali_say'     => $sonHataliSay,
            'eklenen_say'    => $eklenenSay,
            'satirlar'       => $hazirSatirlar,
        ];
    });
}

function _it_excel_baslik_normalle(string $s): string
{
    $s = strtr($s, [
        'İ' => 'I', 'ı' => 'I', 'i' => 'I',
        'Ş' => 'S', 'ş' => 'S',
        'Ç' => 'C', 'ç' => 'C',
        'Ğ' => 'G', 'ğ' => 'G',
        'Ö' => 'O', 'ö' => 'O',
        'Ü' => 'U', 'ü' => 'U',
        'Â' => 'A', 'â' => 'A',
        'Î' => 'I', 'î' => 'I',
        'Û' => 'U', 'û' => 'U',
    ]);
    $s = strtoupper($s);
    $s = (string)preg_replace('/[^A-Z0-9]+/', ' ', $s);
    return trim((string)preg_replace('/\s+/', ' ', $s));
}

function _it_excel_hucre_metin(mixed $v, bool $cokSatir = false): string
{
    if (is_bool($v) || !is_scalar($v)) {
        return '';
    }
    if (is_float($v)) {
        $v = (floor($v) === $v && abs($v) < 1e15)
            ? (string)(int)$v
            : rtrim(rtrim(sprintf('%.10F', $v), '0'), '.');
    }
    $s = (string)$v;
    $s = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    if (!$cokSatir) {
        $s = str_replace(["\r", "\n", "\t"], ' ', $s);
        $s = (string)preg_replace('/\s+/u', ' ', $s);
    } else {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
    }
    return trim($s);
}

/**
 * Yüklenen .xlsx / .xls / .csv dosyasını önizleme / kontrol için bellekte okur (diske kaydetmez).
 *
 * @return array{ok:bool,hata:?string,dosya_adi?:string,sutunlar?:list<string>,toplam_say?:int,gecerli_say?:int,hatali_say?:int,eklenen_say?:int,satirlar?:list<array<string,mixed>>}
 */
function it_isci_excel_oku(PDO $pdo, int $ownerUid, string $tmpPath, string $dosyaAdi): array
{
    $bosHata = static fn(string $h): array => [
        'ok'             => false,
        'hata'           => $h,
        'sadece_kontrol' => true,
        'toplam_say'     => 0,
        'gecerli_say'    => 0,
        'hatali_say'     => 0,
        'eklenen_say'    => 0,
        'satirlar'       => [],
    ];

    if ($ownerUid <= 0) {
        return $bosHata('Geçersiz çavuş kapsamı.');
    }
    if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
        return $bosHata('Yüklenen dosya okunamadı.');
    }
    $bayt = (int)@filesize($tmpPath);
    if ($bayt < 1) {
        return $bosHata('Yüklenen dosya boş.');
    }
    if ($bayt > IT_EXCEL_MAX_BAYT) {
        return $bosHata('Dosya çok büyük (en çok 2 MB).');
    }

    $ext = strtolower(pathinfo($dosyaAdi, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
        return $bosHata('Yalnızca .xlsx, .xls veya .csv dosyaları kabul edilir.');
    }

    if ($ext === 'csv') {
        $bas = (string)@file_get_contents($tmpPath, false, null, 0, 4096);
        if (str_contains($bas, "\0") || strncmp($bas, "PK\x03\x04", 4) === 0) {
            return $bosHata('Dosya içeriği geçerli bir CSV değil.');
        }
    } elseif ($ext === 'xlsx') {
        $bas = (string)@file_get_contents($tmpPath, false, null, 0, 4);
        if (strncmp($bas, "PK\x03\x04", 4) !== 0 || !class_exists('ZipArchive')) {
            return $bosHata('Geçerli bir Excel (.xlsx) dosyası değil.');
        }
        $z = new ZipArchive();
        if ($z->open($tmpPath, ZipArchive::RDONLY) !== true) {
            return $bosHata('Excel dosyası açılamadı (bozuk olabilir).');
        }
        $sorun = null;
        if ($z->numFiles > 100) {
            $sorun = 'Excel dosyası beklenmedik sayıda parça içeriyor.';
        } else {
            $toplam = 0;
            for ($i = 0; $i < $z->numFiles; $i++) {
                $st = $z->statIndex($i);
                if ($st === false) {
                    $sorun = 'Excel dosyası okunamadı.';
                    break;
                }
                $ad = (string)$st['name'];
                $kucuk = strtolower($ad);
                if (str_contains($ad, '..') || str_starts_with($ad, '/') || str_contains($ad, '\\')) {
                    $sorun = 'Excel dosyası geçersiz parça yolu içeriyor.';
                    break;
                }
                if (
                    $kucuk === 'xl/vbaproject.bin'
                    || str_starts_with($kucuk, 'xl/externallinks/')
                    || str_starts_with($kucuk, 'xl/embeddings/')
                    || str_starts_with($kucuk, 'xl/activex/')
                ) {
                    $sorun = 'Makro, dış bağlantı ya da gömülü nesne içeren Excel dosyası kabul edilmez.';
                    break;
                }
                $boy = (int)$st['size'];
                $sik = (int)$st['comp_size'];
                if ($boy > 20 * 1048576) {
                    $sorun = 'Excel dosyasındaki bir parça çok büyük.';
                    break;
                }
                if ($sik > 0 && $boy / $sik > 200 && $boy > 1048576) {
                    $sorun = 'Excel dosyası olağandışı sıkıştırılmış (zip bombası şüphesi).';
                    break;
                }
                $toplam += $boy;
            }
            if ($sorun === null && $toplam > 50 * 1048576) {
                $sorun = 'Excel dosyası açıldığında çok büyük.';
            }
            if ($sorun === null && ($z->locateName('[Content_Types].xml') === false || $z->locateName('xl/workbook.xml') === false)) {
                $sorun = 'Geçerli bir Excel (.xlsx) dosyası değil.';
            }
        }
        $z->close();
        if ($sorun !== null) {
            return $bosHata($sorun);
        }
    } else {
        // .xls (OLE2 BIFF8)
        $bas = (string)@file_get_contents($tmpPath, false, null, 0, 8);
        if ($bas !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return $bosHata('Geçerli bir Excel (.xls) dosyası değil.');
        }
    }

    require_once __DIR__ . '/xlsx_export.php';
    xlsx_motor_yukle();
    $lim = ini_get('memory_limit');
    if ($lim !== false && $lim !== '-1' && xlsx_bayt((string)$lim) < 256 * 1048576) {
        @ini_set('memory_limit', '256M');
    }
    @set_time_limit(60);

    $maxSutun = 20;
    $maxSatir = IT_TOPLU_ISCI_MAX + 30;
    $ss = null;
    $hamSatirlar = [];

    try {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($tmpPath);
        $beklenen = match ($ext) {
            'xlsx'  => \PhpOffice\PhpSpreadsheet\Reader\Xlsx::class,
            'xls'   => \PhpOffice\PhpSpreadsheet\Reader\Xls::class,
            default => \PhpOffice\PhpSpreadsheet\Reader\Csv::class,
        };
        if (!($reader instanceof $beklenen)) {
            return $bosHata('Dosya içeriği uzantısıyla uyuşmuyor.');
        }

        $reader->setReadDataOnly(true);

        if ($reader instanceof \PhpOffice\PhpSpreadsheet\Reader\Csv) {
            $rawCsv = (string)@file_get_contents($tmpPath);
            if ($rawCsv !== '' && !mb_check_encoding($rawCsv, 'UTF-8')) {
                $reader->setInputEncoding('Windows-1254');
            }
        } else {
            if (method_exists($reader, 'setReadEmptyCells')) {
                $reader->setReadEmptyCells(false);
            }
            if (method_exists($reader, 'listWorksheetNames')) {
                $sayfalar = $reader->listWorksheetNames($tmpPath);
                if (!$sayfalar) {
                    return $bosHata('Excel dosyasında sayfa bulunamadı.');
                }
                if (method_exists($reader, 'setLoadSheetsOnly')) {
                    $reader->setLoadSheetsOnly([(string)$sayfalar[0]]);
                }
            }
            if (method_exists($reader, 'setReadFilter')) {
                $reader->setReadFilter(new class($maxSatir, $maxSutun) implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
                    public function __construct(private int $maxSatir, private int $maxSutun) {}
                    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                    {
                        return $row <= $this->maxSatir
                            && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= $this->maxSutun;
                    }
                });
            }
        }

        $ss = $reader->load($tmpPath);
        $ws = $ss->getActiveSheet();

        $hucreMap = [];
        foreach ($ws->getCoordinates() as $koor) {
            $c = $ws->getCell($koor);
            [$harf, $satirNo] = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($koor);
            $satirIdx = (int)$satirNo;
            $sutunIdx = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($harf) - 1;
            if ($satirIdx < 1 || $satirIdx > $maxSatir || $sutunIdx < 0 || $sutunIdx >= $maxSutun) {
                continue;
            }
            if ($c->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA) {
                // Güvenlik: formül kesinlikle çalıştırılmaz; yalnız dosyada önbelleklenmiş değer okunur
                $onbellek = $c->getOldCalculatedValue();
                $deger = ($onbellek !== null && is_scalar($onbellek)) ? _it_excel_hucre_metin($onbellek, true) : '';
            } else {
                $v = $c->getValue();
                if (is_object($v)) {
                    $v = method_exists($v, 'getPlainText') ? $v->getPlainText() : '';
                }
                $deger = _it_excel_hucre_metin($v, true);
            }
            if ($deger !== '') {
                $hucreMap[$satirIdx][$sutunIdx] = $deger;
            }
        }

        ksort($hucreMap);
        foreach ($hucreMap as $satirIdx => $sutunlar) {
            $maxCol = max(array_keys($sutunlar));
            $rowArr = [];
            for ($j = 0; $j <= $maxCol; $j++) {
                $rowArr[$j] = $sutunlar[$j] ?? '';
            }
            if (implode('', $rowArr) === '') {
                continue;
            }
            $hamSatirlar[] = ['excel_satir' => $satirIdx, 'hucreler' => $rowArr];
        }
    } catch (Throwable $e) {
        error_log('[it_isci_excel_oku] ' . $e->getMessage());
        return $bosHata('Excel dosyası okunamadı (bozuk veya desteklenmeyen biçim).');
    } finally {
        if ($ss !== null) {
            $ss->disconnectWorksheets();
        }
    }

    if ($hamSatirlar === []) {
        return $bosHata('Dosyada okunabilir veri bulunamadı.');
    }

    $baslikEslesme = [
        'yabanci'      => ['YABANCI', 'YABANCI MI', 'UYRUK', 'YABANCI UYRUK', 'YABANCI UYRUKLU'],
        'tc'           => ['TC', 'TC NO', 'TCKN', 'TC KIMLIK', 'TC KIMLIK NO', 'TC KIMLIK NUMARASI', 'T C KIMLIK NO', 'KIMLIK', 'KIMLIK NO', 'TC PASAPORT', 'TC PASAPORT NO', 'TC VEYA PASAPORT', 'TC YADA PASAPORT', 'TC PASAPORT NUMARASI'],
        'pasaport_no'  => ['PASAPORT', 'PASAPORT NO', 'PASAPORT NUMARASI', 'PASSPORT', 'PASSPORT NO'],
        'ad_soyad'     => ['AD SOYAD', 'ADI SOYADI', 'AD SOYADI', 'ADSOYAD', 'AD', 'ADI', 'ISIM', 'ISIM SOYISIM', 'ISIM SOYAD', 'ISCI', 'ISCI ADI', 'PERSONEL', 'PERSONEL ADI', 'NAME', 'FULL NAME'],
        'telefon'      => ['TELEFON', 'TEL', 'TEL NO', 'TELEFON NO', 'TELEFON NUMARASI', 'CEP', 'CEP TELEFONU', 'GSM', 'PHONE'],
        'isci_tipi_ad' => ['ISCI TIPI', 'ISCI TIP', 'TIP', 'TIPI', 'GOREV', 'GOREVI', 'UNVAN', 'POZISYON', 'BRANS', 'MESLEK', 'KATEGORI'],
        'medeni_durum' => ['MEDENI DURUM', 'MEDENI DURUMU', 'MEDENI HAL', 'MEDENI HALI', 'MEDENI'],
        'egitim_durum' => ['EGITIM DURUMU', 'EGITIM DURUM', 'EGITIM', 'OGRENIM', 'OGRENIM DURUMU', 'MEZUNIYET'],
        'aciklama'     => ['ACIKLAMA', 'NOT', 'NOTLAR', 'EK BILGI', 'DETAY'],
    ];
    $baslikHarita = [];
    foreach ($baslikEslesme as $alan => $takmaAdlar) {
        foreach ($takmaAdlar as $ta) {
            $baslikHarita[$ta] ??= $alan;
        }
    }

    $baslikIdx = -1;
    $sutunHarita = [];
    $taramaSinir = min(count($hamSatirlar), 10);
    for ($i = 0; $i < $taramaSinir; $i++) {
        $aday = [];
        foreach ($hamSatirlar[$i]['hucreler'] as $colIdx => $hucreMetin) {
            $norm = _it_excel_baslik_normalle((string)$hucreMetin);
            if ($norm === '' || !isset($baslikHarita[$norm])) {
                continue;
            }
            $alan = $baslikHarita[$norm];
            if (!isset($aday[$alan])) {
                $aday[$alan] = (int)$colIdx;
            }
        }
        if (isset($aday['ad_soyad']) && count($aday) >= 2) {
            $baslikIdx = $i;
            $sutunHarita = $aday;
            break;
        }
    }

    if ($baslikIdx < 0) {
        return $bosHata('Geçerli sütun başlıkları bulunamadı (Ad Soyad, Telefon, TC / Pasaport No vb.).');
    }

    $veriSatirlari = [];
    for ($i = $baslikIdx + 1, $n = count($hamSatirlar); $i < $n; $i++) {
        $huc = $hamSatirlar[$i]['hucreler'];
        $rowObj = ['satir_no' => (int)$hamSatirlar[$i]['excel_satir']];
        $dolu = false;
        foreach ($sutunHarita as $alan => $colIdx) {
            $val = isset($huc[$colIdx]) ? (string)$huc[$colIdx] : '';
            if ($alan !== 'aciklama') {
                $val = str_replace("\n", ' ', $val);
            }
            $val = trim($val);
            $rowObj[$alan] = $val;
            if ($val !== '') {
                $dolu = true;
            }
        }
        if (!$dolu) {
            continue;
        }
        // YABANCI sütunu yoksa ve yalnızca PASAPORT NO sütunu doldurulmuşsa otomatik yabancı say
        if (!isset($sutunHarita['yabanci']) && trim((string)($rowObj['pasaport_no'] ?? '')) !== '' && trim((string)($rowObj['tc'] ?? '')) === '') {
            $rowObj['yabanci'] = 1;
        }
        $veriSatirlari[] = $rowObj;
        if (count($veriSatirlari) > IT_TOPLU_ISCI_MAX) {
            return $bosHata('Excel dosyasında en çok ' . IT_TOPLU_ISCI_MAX . ' işçi satırı olabilir.');
        }
    }

    if ($veriSatirlari === []) {
        return $bosHata('Excel dosyasında başlık dışında işçi satırı bulunamadı.');
    }

    $sonuc = it_isci_toplu_kaydet($pdo, $ownerUid, 0, $veriSatirlari, true);
    $sonuc['dosya_adi'] = basename($dosyaAdi);
    $sonuc['sutunlar'] = array_keys($sutunHarita);
    return $sonuc;
}

/**
 * @return array{ok:bool,hata:?string,id?:int,aktif?:int}
 */
function it_isci_durum_degistir(PDO $pdo, int $ownerUid, int $actorUid, int $isciId, int $aktif): array
{
    $yeniAktif = $aktif === 1 ? 1 : 0;
    $eski = it_isci_getir($pdo, $ownerUid, $isciId);
    if ($eski === null) {
        return ['ok' => false, 'hata' => 'İşçi bulunamadı.'];
    }
    if ((int)$eski['aktif'] === $yeniAktif) {
        return ['ok' => true, 'hata' => null, 'id' => $isciId, 'aktif' => $yeniAktif];
    }
    $simdi = date('Y-m-d H:i:s');
    $st = $pdo->prepare('UPDATE it_isciler SET aktif = ?, updated_by = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?');
    $st->execute([$yeniAktif, $actorUid > 0 ? $actorUid : null, $simdi, $isciId, $ownerUid]);
    _it_audit($yeniAktif === 1 ? 'activate' : 'deactivate', 'isci_takip_isci', $isciId, [
        'owner_user_id' => $ownerUid,
        'aktif'         => (int)$eski['aktif'],
    ], [
        'owner_user_id' => $ownerUid,
        'aktif'         => $yeniAktif,
    ], $actorUid);
    return ['ok' => true, 'hata' => null, 'id' => $isciId, 'aktif' => $yeniAktif];
}

// ── Mesai Kuralları ve İşlemleri (it_mesailer) ────────────────────────────

function it_mesai_kod_olustur(string $gunTipi, int $fazlaSaat): string
{
    $g = match ($gunTipi) {
        'tam'   => 'X',
        'yarim' => 'Y',
        'cift'  => 'Ç',
        default => '',
    };
    $f = $fazlaSaat > 0 ? ('F' . $fazlaSaat) : '';
    if ($g !== '' && $f !== '') {
        return $g . '+' . $f;
    }
    return $g !== '' ? $g : $f;
}

/** @return array<int,array<string,mixed>> [isci_id => row] */
function it_mesai_gun_haritasi(PDO $pdo, int $ownerUid, string $tarih): array
{
    if ($ownerUid <= 0 || !it_tarih_gecerli($tarih)) {
        return [];
    }
    $st = $pdo->prepare('SELECT * FROM it_mesailer WHERE owner_user_id = ? AND tarih = ? ORDER BY isci_id ASC');
    $st->execute([$ownerUid, $tarih]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $iid = (int)$r['isci_id'];
        $r['id'] = (int)$r['id'];
        $r['owner_user_id'] = (int)$r['owner_user_id'];
        $r['isci_id'] = $iid;
        $r['fazla_saat'] = (int)$r['fazla_saat'];
        $r['kod'] = it_mesai_kod_olustur((string)$r['gun_tipi'], (int)$r['fazla_saat']);
        $out[$iid] = $r;
    }
    return $out;
}

/**
 * Mesai ekleme iş kuralı denetimi.
 * Engellenen durumda Türkçe neden mesajı, izinliyse null döner.
 */
function it_mesai_kural_denetle(?array $mevcut, string $tip, int $fazlaSaat = 0): ?string
{
    $g = (string)($mevcut['gun_tipi'] ?? '');
    $f = (int)($mevcut['fazla_saat'] ?? 0);

    return match ($tip) {
        'tam' => match (true) {
            $g === 'tam'   => 'Bu tarihte zaten Tam Mesai girilmiş.',
            $g === 'cift'  => 'Bu tarihte zaten Çift Yevmiye (2x Tam) girilmiş.',
            $g === 'yarim' => 'Bu tarihte Yarım Mesai var; aynı güne Tam Mesai girilemez.',
            default        => null,
        },
        'yarim' => match (true) {
            $g === 'yarim'                => 'Bu tarihte zaten Yarım Mesai girilmiş.',
            $g === 'tam' || $g === 'cift' => 'Bu tarihte Tam Mesai / Çift Yevmiye var; aynı güne Yarım Mesai girilemez.',
            default                       => null,
        },
        'cift' => match (true) {
            $g === 'cift' => 'Bu tarihte zaten Çift Yevmiye girilmiş.',
            $g !== 'tam'  => 'Çift Yevmiye için önce Tam Mesai girilmiş olmalıdır.',
            default       => null,
        },
        'fazla' => match (true) {
            $fazlaSaat < 1 || $fazlaSaat > 7 => 'Fazla mesai saati 1 ile 7 arasında olmalıdır.',
            $f > 0                           => "Bu tarihte zaten Fazla Mesai (F{$f}) girilmiş.",
            default                          => null,
        },
        default => 'Geçersiz mesai tipi.',
    };
}

/**
 * Seçilen işçilere belirli bir tarihte toplu mesai ekler.
 *
 * $otoTam (yalnız 'fazla' tipinde anlamlı): true ise o gün günlük kaydı (Tam/Yarım/Çift) OLMAYAN işçiye
 * Fazla Mesai ile birlikte Tam Mesai (X) da otomatik eklenir; günlük kaydı olana dokunulmaz.
 * false (varsayılan) = yalnız fazla saat yazılır (eski davranış). Mesai Girişi ekranı, "Sadece fazla
 * mesai gir" kutusu İŞARETLİ DEĞİLSE true gönderir.
 *
 * @param list<int|string> $isciIds
 * @return array{ok:bool,hata:?string,tarih?:string,tip?:string,eklenen:list<array<string,mixed>>,engellenen:list<array{isci_id:int,ad_soyad:string,neden:string}>}
 */
function it_mesai_toplu_ekle(PDO $pdo, int $ownerUid, int $actorUid, string $tarih, string $tip, array $isciIds, int $fazlaSaat = 0, bool $otoTam = false): array
{
    $bosHata = static fn(string $h): array => [
        'ok'         => false,
        'hata'       => $h,
        'eklenen'    => [],
        'engellenen' => [],
    ];

    if ($ownerUid <= 0) {
        return $bosHata('Geçersiz çavuş kapsamı.');
    }
    if (!it_tarih_gecerli($tarih)) {
        return $bosHata('Geçersiz tarih.');
    }
    if (!in_array($tip, ['tam', 'yarim', 'cift', 'fazla'], true)) {
        return $bosHata('Geçersiz mesai tipi.');
    }
    if ($tip === 'fazla' && ($fazlaSaat < 1 || $fazlaSaat > 7)) {
        return $bosHata('Fazla mesai saati 1 ile 7 arasında olmalıdır.');
    }

    $idler = [];
    foreach ($isciIds as $raw) {
        $id = (int)$raw;
        if ($id > 0) {
            $idler[$id] = $id;
        }
    }
    $idler = array_values($idler);
    if ($idler === []) {
        return $bosHata('En az bir işçi seçilmelidir.');
    }

    $depo = _it_aktif_depo();
    $actorDb = $actorUid > 0 ? $actorUid : null;
    $simdi = date('Y-m-d H:i:s');

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $actorDb, $tarih, $tip, $idler, $fazlaSaat, $otoTam, $depo, $simdi): array {
        $isciler = [];
        foreach (array_chunk($idler, 200) as $parca) {
            $yer = implode(',', array_fill(0, count($parca), '?'));
            $st = $pdo->prepare("SELECT id, ad_soyad, aktif, depo FROM it_isciler WHERE owner_user_id = ? AND id IN ($yer)");
            $st->execute(array_merge([$ownerUid], $parca));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $isciler[(int)$r['id']] = $r;
            }
        }

        $aktifIdler = [];
        $engellenen = [];
        foreach ($idler as $iid) {
            if (!isset($isciler[$iid])) {
                $engellenen[] = ['isci_id' => $iid, 'ad_soyad' => '', 'neden' => 'İşçi bulunamadı veya bu çavuşa ait değil.'];
                continue;
            }
            if ((int)$isciler[$iid]['aktif'] !== 1) {
                $engellenen[] = ['isci_id' => $iid, 'ad_soyad' => (string)$isciler[$iid]['ad_soyad'], 'neden' => 'Pasif işçiye mesai girilemez.'];
                continue;
            }
            $aktifIdler[] = $iid;
        }

        $mevcutHarita = [];
        if ($aktifIdler !== []) {
            $lock = db_for_update($pdo);
            foreach (array_chunk($aktifIdler, 200) as $parca) {
                $yer = implode(',', array_fill(0, count($parca), '?'));
                $st = $pdo->prepare(
                    "SELECT * FROM it_mesailer WHERE owner_user_id = ? AND tarih = ? AND isci_id IN ($yer)$lock"
                );
                $st->execute(array_merge([$ownerUid, $tarih], $parca));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $mevcutHarita[(int)$r['isci_id']] = $r;
                }
            }
        }

        $eklenen = [];
        $ins = $pdo->prepare(
            'INSERT INTO it_mesailer '
            . '(owner_user_id, isci_id, tarih, gun_tipi, fazla_saat, notlar, depo, created_by, updated_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)'
        );
        $upd = $pdo->prepare(
            'UPDATE it_mesailer SET gun_tipi = ?, fazla_saat = ?, updated_by = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?'
        );

        foreach ($aktifIdler as $iid) {
            $mevcut = $mevcutHarita[$iid] ?? null;
            $neden = it_mesai_kural_denetle($mevcut, $tip, $fazlaSaat);
            if ($neden !== null) {
                $engellenen[] = [
                    'isci_id'  => $iid,
                    'ad_soyad' => (string)$isciler[$iid]['ad_soyad'],
                    'neden'    => $neden,
                ];
                continue;
            }

            $mevcutGun = (string)($mevcut['gun_tipi'] ?? '');
            $otoTamEklendi = $tip === 'fazla' && $otoTam && $mevcutGun === '';
            $yeniGunTipi = $tip === 'fazla' ? ($otoTamEklendi ? 'tam' : $mevcutGun) : $tip;
            $yeniFazla = $tip === 'fazla' ? $fazlaSaat : (int)($mevcut['fazla_saat'] ?? 0);
            $isciDepo = $depo !== '' ? $depo : (string)($isciler[$iid]['depo'] ?? '');

            if ($mevcut !== null) {
                $upd->execute([$yeniGunTipi, $yeniFazla, $actorDb, $simdi, (int)$mevcut['id'], $ownerUid]);
            } else {
                $ins->execute([
                    $ownerUid, $iid, $tarih, $yeniGunTipi, $yeniFazla,
                    $isciDepo, $actorDb, $actorDb, $simdi, $simdi,
                ]);
            }

            $eklenen[] = [
                'isci_id'    => $iid,
                'ad_soyad'   => (string)$isciler[$iid]['ad_soyad'],
                'gun_tipi'   => $yeniGunTipi,
                'fazla_saat' => $yeniFazla,
                'kod'        => it_mesai_kod_olustur($yeniGunTipi, $yeniFazla),
                'oto_tam'    => $otoTamEklendi,
            ];
        }

        if ($eklenen !== []) {
            _it_audit('create', 'isci_takip_mesai', null, null, [
                'owner_user_id'  => $ownerUid,
                'tarih'          => $tarih,
                'tip'            => $tip,
                'fazla_saat'     => $tip === 'fazla' ? $fazlaSaat : 0,
                'sadece_fazla'   => $tip === 'fazla' && !$otoTam,
                'oto_tam_say'    => count(array_filter($eklenen, static fn(array $e): bool => !empty($e['oto_tam']))),
                'eklenen_say'    => count($eklenen),
                'engellenen_say' => count($engellenen),
            ], $actorUid);
        }

        return [
            'ok'         => true,
            'hata'       => null,
            'tarih'      => $tarih,
            'tip'        => $tip,
            'eklenen'    => $eklenen,
            'engellenen' => $engellenen,
        ];
    });
}

/**
 * Mesai kaydını veya yalnız bir parçasını ('tumu' | 'gun' | 'fazla') siler.
 *
 * @return array{ok:bool,hata:?string,isci_id?:int,tarih?:string,parca?:string}
 */
function it_mesai_sil(PDO $pdo, int $ownerUid, int $actorUid, int $isciId, string $tarih, string $parca = 'tumu'): array
{
    if ($ownerUid <= 0 || $isciId <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz işçi.'];
    }
    if (!it_tarih_gecerli($tarih)) {
        return ['ok' => false, 'hata' => 'Geçersiz tarih.'];
    }
    if (!in_array($parca, ['tumu', 'gun', 'fazla'], true)) {
        return ['ok' => false, 'hata' => 'Geçersiz silme parçası.'];
    }

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $isciId, $tarih, $parca): array {
        $lock = db_for_update($pdo);
        $st = $pdo->prepare("SELECT * FROM it_mesailer WHERE owner_user_id = ? AND isci_id = ? AND tarih = ? LIMIT 1$lock");
        $st->execute([$ownerUid, $isciId, $tarih]);
        $mevcut = $st->fetch(PDO::FETCH_ASSOC);
        if (!$mevcut) {
            return ['ok' => false, 'hata' => 'Mesai kaydı bulunamadı.'];
        }

        $mid = (int)$mevcut['id'];
        $eskiG = (string)$mevcut['gun_tipi'];
        $eskiF = (int)$mevcut['fazla_saat'];
        $simdi = date('Y-m-d H:i:s');
        $actorDb = $actorUid > 0 ? $actorUid : null;

        if ($parca === 'tumu' || ($parca === 'gun' && $eskiF <= 0) || ($parca === 'fazla' && $eskiG === '')) {
            $pdo->prepare('DELETE FROM it_mesailer WHERE id = ? AND owner_user_id = ?')->execute([$mid, $ownerUid]);
        } elseif ($parca === 'gun') {
            $pdo->prepare('UPDATE it_mesailer SET gun_tipi = ?, updated_by = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?')
                ->execute(['', $actorDb, $simdi, $mid, $ownerUid]);
        } else {
            $pdo->prepare('UPDATE it_mesailer SET fazla_saat = 0, updated_by = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?')
                ->execute([$actorDb, $simdi, $mid, $ownerUid]);
        }

        _it_audit('delete', 'isci_takip_mesai', $mid, [
            'owner_user_id' => $ownerUid,
            'isci_id'       => $isciId,
            'tarih'         => $tarih,
            'gun_tipi'      => $eskiG,
            'fazla_saat'    => $eskiF,
        ], [
            'parca' => $parca,
        ], $actorUid);

        return ['ok' => true, 'hata' => null, 'isci_id' => $isciId, 'tarih' => $tarih, 'parca' => $parca];
    });
}

/**
 * Aylık puantaj hücre düzenleyicisi: tek bir hücreyi doğrudan (gun_tipi, fazla_saat) olarak kaydeder veya siler.
 *
 * @return array{ok:bool,hata:?string,islem?:string,isci_id?:int,tarih?:string,gun_tipi?:string,fazla_saat?:int,kod?:string}
 */
function it_puantaj_hucre_kaydet(
    PDO $pdo,
    int $ownerUid,
    int $actorUid,
    int $isciId,
    string $tarih,
    string $gunTipi,
    int $fazlaSaat,
    bool $zorlaGuncelle = true,
    ?string $notlar = null
): array {
    if ($ownerUid <= 0 || $isciId <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz işçi.'];
    }
    if (!it_tarih_gecerli($tarih)) {
        return ['ok' => false, 'hata' => 'Geçersiz tarih.'];
    }
    if (!in_array($gunTipi, ['', 'tam', 'yarim', 'cift'], true)) {
        return ['ok' => false, 'hata' => 'Geçersiz gün tipi.'];
    }
    if ($fazlaSaat < 0 || $fazlaSaat > 7) {
        return ['ok' => false, 'hata' => 'Fazla mesai saati 0 ile 7 arasında olmalıdır.'];
    }

    $isci = it_isci_getir($pdo, $ownerUid, $isciId);
    if ($isci === null) {
        return ['ok' => false, 'hata' => 'İşçi bulunamadı.'];
    }
    if ((int)$isci['aktif'] !== 1 && ($gunTipi !== '' || $fazlaSaat > 0)) {
        return ['ok' => false, 'hata' => 'Pasif işçiye mesai girilemez.'];
    }

    $notTemiz = null;
    if ($notlar !== null) {
        $n = tr_buyuk($notlar, false);
        if (mb_strlen($n, 'UTF-8') > 255) {
            $n = mb_substr($n, 0, 255, 'UTF-8');
        }
        $notTemiz = $n === '' ? null : $n;
    }

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $isci, $isciId, $tarih, $gunTipi, $fazlaSaat, $zorlaGuncelle, $notlar, $notTemiz): array {
        $lock = db_for_update($pdo);
        $st = $pdo->prepare("SELECT * FROM it_mesailer WHERE owner_user_id = ? AND isci_id = ? AND tarih = ? LIMIT 1$lock");
        $st->execute([$ownerUid, $isciId, $tarih]);
        $mevcut = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($gunTipi === '' && $fazlaSaat === 0) {
            if ($mevcut === null) {
                return ['ok' => true, 'hata' => null, 'islem' => 'degismedi', 'isci_id' => $isciId, 'tarih' => $tarih, 'gun_tipi' => '', 'fazla_saat' => 0, 'kod' => ''];
            }
            $pdo->prepare('DELETE FROM it_mesailer WHERE id = ? AND owner_user_id = ?')->execute([(int)$mevcut['id'], $ownerUid]);
            _it_audit('delete', 'isci_takip_mesai', (int)$mevcut['id'], [
                'owner_user_id' => $ownerUid,
                'isci_id'       => $isciId,
                'tarih'         => $tarih,
                'gun_tipi'      => (string)$mevcut['gun_tipi'],
                'fazla_saat'    => (int)$mevcut['fazla_saat'],
            ], null, $actorUid);
            return ['ok' => true, 'hata' => null, 'islem' => 'delete', 'isci_id' => $isciId, 'tarih' => $tarih, 'gun_tipi' => '', 'fazla_saat' => 0, 'kod' => ''];
        }

        if (!$zorlaGuncelle && $mevcut !== null) {
            $eskiG = (string)$mevcut['gun_tipi'];
            $eskiF = (int)$mevcut['fazla_saat'];
            if ($gunTipi !== '' && $gunTipi !== $eskiG) {
                $neden = it_mesai_kural_denetle(['gun_tipi' => $eskiG, 'fazla_saat' => $eskiF], $gunTipi, $fazlaSaat);
                if ($neden !== null) {
                    return ['ok' => false, 'hata' => $neden];
                }
            }
            if ($fazlaSaat > 0 && $eskiF > 0 && $fazlaSaat !== $eskiF) {
                return ['ok' => false, 'hata' => "Bu tarihte zaten Fazla Mesai (F{$eskiF}) girilmiş."];
            }
        }

        $simdi = date('Y-m-d H:i:s');
        $actorDb = $actorUid > 0 ? $actorUid : null;
        $kod = it_mesai_kod_olustur($gunTipi, $fazlaSaat);

        if ($mevcut !== null) {
            $yeniNot = $notlar !== null ? $notTemiz : ($mevcut['notlar'] !== null ? (string)$mevcut['notlar'] : null);
            if (
                (string)$mevcut['gun_tipi'] === $gunTipi
                && (int)$mevcut['fazla_saat'] === $fazlaSaat
                && $yeniNot === ($mevcut['notlar'] !== null ? (string)$mevcut['notlar'] : null)
            ) {
                return ['ok' => true, 'hata' => null, 'islem' => 'degismedi', 'isci_id' => $isciId, 'tarih' => $tarih, 'gun_tipi' => $gunTipi, 'fazla_saat' => $fazlaSaat, 'kod' => $kod];
            }
            $pdo->prepare(
                'UPDATE it_mesailer SET gun_tipi = ?, fazla_saat = ?, notlar = ?, updated_by = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?'
            )->execute([$gunTipi, $fazlaSaat, $yeniNot, $actorDb, $simdi, (int)$mevcut['id'], $ownerUid]);

            _it_audit('update', 'isci_takip_mesai', (int)$mevcut['id'], [
                'owner_user_id' => $ownerUid,
                'isci_id'       => $isciId,
                'tarih'         => $tarih,
                'gun_tipi'      => (string)$mevcut['gun_tipi'],
                'fazla_saat'    => (int)$mevcut['fazla_saat'],
            ], [
                'owner_user_id' => $ownerUid,
                'isci_id'       => $isciId,
                'tarih'         => $tarih,
                'gun_tipi'      => $gunTipi,
                'fazla_saat'    => $fazlaSaat,
            ], $actorUid);
            return ['ok' => true, 'hata' => null, 'islem' => 'update', 'isci_id' => $isciId, 'tarih' => $tarih, 'gun_tipi' => $gunTipi, 'fazla_saat' => $fazlaSaat, 'kod' => $kod];
        }

        $depo = _it_aktif_depo();
        if ($depo === '') {
            $depo = (string)($isci['depo'] ?? '');
        }
        $pdo->prepare(
            'INSERT INTO it_mesailer '
            . '(owner_user_id, isci_id, tarih, gun_tipi, fazla_saat, notlar, depo, created_by, updated_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$ownerUid, $isciId, $tarih, $gunTipi, $fazlaSaat, $notTemiz, $depo, $actorDb, $actorDb, $simdi, $simdi]);
        $yeniId = (int)$pdo->lastInsertId();

        _it_audit('create', 'isci_takip_mesai', $yeniId, null, [
            'owner_user_id' => $ownerUid,
            'isci_id'       => $isciId,
            'tarih'         => $tarih,
            'gun_tipi'      => $gunTipi,
            'fazla_saat'    => $fazlaSaat,
        ], $actorUid);

        return ['ok' => true, 'hata' => null, 'islem' => 'create', 'isci_id' => $isciId, 'tarih' => $tarih, 'gun_tipi' => $gunTipi, 'fazla_saat' => $fazlaSaat, 'kod' => $kod];
    });
}

/**
 * Aylık puantajda çoklu işçi × çoklu gün toplu uygulama ('tam'|'yarim'|'cift'|'fazla'|'temizle').
 * Maksimum 500 işçi × 31 gün = 15.500 hücre.
 *
 * @param list<int|string> $isciIds
 * @param list<string> $tarihler
 * @return array{ok:bool,hata:?string,yazilan:int,atlanan:int,degismedi:int,pasif_atlanan:int,engellenen:list<array<string,mixed>>,degisim:list<array<string,mixed>>}
 */
function it_puantaj_toplu_uygula(
    PDO $pdo,
    int $ownerUid,
    int $actorUid,
    array $isciIds,
    array $tarihler,
    string $tip,
    int $fazlaSaat = 0,
    bool $ustuneYaz = false
): array {
    $hata = static fn(string $m): array => [
        'ok'            => false,
        'hata'          => $m,
        'yazilan'       => 0,
        'atlanan'       => 0,
        'degismedi'     => 0,
        'pasif_atlanan' => 0,
        'engellenen'    => [],
        'degisim'       => [],
    ];

    if ($ownerUid <= 0) {
        return $hata('Geçersiz çavuş kapsamı.');
    }
    if (!in_array($tip, ['tam', 'yarim', 'cift', 'fazla', 'temizle'], true)) {
        return $hata('Geçersiz işlem tipi.');
    }
    if ($tip === 'fazla' && ($fazlaSaat < 1 || $fazlaSaat > 7)) {
        return $hata('Fazla mesai saati 1 ile 7 arasında olmalıdır.');
    }

    $idler = [];
    foreach ($isciIds as $raw) {
        $id = (int)$raw;
        if ($id > 0) {
            $idler[$id] = $id;
        }
    }
    $idler = array_values($idler);
    if ($idler === []) {
        return $hata('En az bir işçi seçin.');
    }
    if (count($idler) > IT_PUANTAJ_TOPLU_ISCI_MAX) {
        return $hata('Tek seferde en çok ' . IT_PUANTAJ_TOPLU_ISCI_MAX . ' işçi seçilebilir.');
    }

    $gunSet = [];
    foreach ($tarihler as $t) {
        $tStr = trim((string)$t);
        if (!it_tarih_gecerli($tStr)) {
            return $hata('Seçilen günlerden biri geçersiz.');
        }
        $gunSet[$tStr] = $tStr;
    }
    $gunler = array_values($gunSet);
    sort($gunler);
    if ($gunler === []) {
        return $hata('En az bir gün seçin.');
    }
    if (count($gunler) > IT_PUANTAJ_TOPLU_GUN_MAX) {
        return $hata('Tek seferde en çok ' . IT_PUANTAJ_TOPLU_GUN_MAX . ' gün seçilebilir.');
    }

    if (count($idler) * count($gunler) > IT_PUANTAJ_TOPLU_HUCRE_MAX) {
        return $hata('Seçim çok büyük (en çok ' . IT_PUANTAJ_TOPLU_HUCRE_MAX . ' hücre).');
    }

    $depo = _it_aktif_depo();
    $actorDb = $actorUid > 0 ? $actorUid : null;
    $simdi = date('Y-m-d H:i:s');

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $actorDb, $idler, $gunler, $tip, $fazlaSaat, $ustuneYaz, $depo, $simdi): array {
        $isciler = [];
        foreach (array_chunk($idler, 200) as $parca) {
            $yer = implode(',', array_fill(0, count($parca), '?'));
            $st = $pdo->prepare("SELECT id, ad_soyad, aktif, depo FROM it_isciler WHERE owner_user_id = ? AND id IN ($yer)");
            $st->execute(array_merge([$ownerUid], $parca));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $isciler[(int)$r['id']] = $r;
            }
        }

        $islemIdler = [];
        $pasifAtlanan = 0;
        foreach ($idler as $iid) {
            if (!isset($isciler[$iid])) {
                continue;
            }
            if ($tip !== 'temizle' && (int)$isciler[$iid]['aktif'] !== 1) {
                $pasifAtlanan++;
                continue;
            }
            $islemIdler[] = $iid;
        }

        if ($islemIdler === []) {
            $neden = $pasifAtlanan > 0 ? 'Seçilen işçilerin tamamı pasif.' : 'Seçilen işçiler bulunamadı.';
            return [
                'ok'            => false,
                'hata'          => $neden,
                'yazilan'       => 0,
                'atlanan'       => 0,
                'degismedi'     => 0,
                'pasif_atlanan' => $pasifAtlanan,
                'engellenen'    => [],
                'degisim'       => [],
            ];
        }

        $mevcutMap = [];
        $gunYer = implode(',', array_fill(0, count($gunler), '?'));
        $lock = db_for_update($pdo);
        foreach (array_chunk($islemIdler, 200) as $parca) {
            $isciYer = implode(',', array_fill(0, count($parca), '?'));
            $st = $pdo->prepare(
                "SELECT * FROM it_mesailer WHERE owner_user_id = ? AND isci_id IN ($isciYer) AND tarih IN ($gunYer)$lock"
            );
            $st->execute(array_merge([$ownerUid], $parca, $gunler));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $mevcutMap[(int)$r['isci_id']][substr((string)$r['tarih'], 0, 10)] = $r;
            }
        }

        $ins = $pdo->prepare(
            'INSERT INTO it_mesailer '
            . '(owner_user_id, isci_id, tarih, gun_tipi, fazla_saat, notlar, depo, created_by, updated_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)'
        );
        $upd = $pdo->prepare(
            'UPDATE it_mesailer SET gun_tipi = ?, fazla_saat = ?, updated_by = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?'
        );
        $del = $pdo->prepare('DELETE FROM it_mesailer WHERE id = ? AND owner_user_id = ?');

        $yazilan = 0;
        $atlanan = 0;
        $degismedi = 0;
        $engellenen = [];
        $degisim = [];

        foreach ($islemIdler as $iid) {
            $isciDepo = $depo !== '' ? $depo : (string)($isciler[$iid]['depo'] ?? '');
            foreach ($gunler as $t) {
                $mevcut = $mevcutMap[$iid][$t] ?? null;

                if ($tip === 'temizle') {
                    if ($mevcut === null) {
                        $degismedi++;
                        continue;
                    }
                    $del->execute([(int)$mevcut['id'], $ownerUid]);
                    $yazilan++;
                    $degisim[] = ['isci_id' => $iid, 'tarih' => $t, 'gun_tipi' => '', 'fazla_saat' => 0, 'kod' => ''];
                    continue;
                }

                $mevcutG = (string)($mevcut['gun_tipi'] ?? '');
                $mevcutF = (int)($mevcut['fazla_saat'] ?? 0);

                if (!$ustuneYaz) {
                    $neden = it_mesai_kural_denetle($mevcut, $tip, $fazlaSaat);
                    if ($neden !== null) {
                        $atlanan++;
                        if (count($engellenen) < 50) {
                            $engellenen[] = [
                                'isci_id'  => $iid,
                                'ad_soyad' => (string)$isciler[$iid]['ad_soyad'],
                                'tarih'    => $t,
                                'neden'    => $neden,
                            ];
                        }
                        continue;
                    }
                }

                $yeniG = $tip === 'fazla' ? $mevcutG : $tip;
                $yeniF = $tip === 'fazla' ? $fazlaSaat : $mevcutF;

                if ($mevcut !== null && $yeniG === $mevcutG && $yeniF === $mevcutF) {
                    $degismedi++;
                    continue;
                }

                if ($mevcut !== null) {
                    $upd->execute([$yeniG, $yeniF, $actorDb, $simdi, (int)$mevcut['id'], $ownerUid]);
                } else {
                    $ins->execute([$ownerUid, $iid, $t, $yeniG, $yeniF, $isciDepo, $actorDb, $actorDb, $simdi, $simdi]);
                }

                $yazilan++;
                $degisim[] = [
                    'isci_id'    => $iid,
                    'tarih'      => $t,
                    'gun_tipi'   => $yeniG,
                    'fazla_saat' => $yeniF,
                    'kod'        => it_mesai_kod_olustur($yeniG, $yeniF),
                ];
            }
        }

        if ($yazilan > 0) {
            _it_audit('update', 'isci_takip_puantaj', null, null, [
                'owner_user_id' => $ownerUid,
                'tip'           => $tip,
                'fazla_saat'    => $tip === 'fazla' ? $fazlaSaat : 0,
                'ustune_yaz'    => $ustuneYaz ? 1 : 0,
                'yazilan'       => $yazilan,
                'atlanan'       => $atlanan,
                'pasif_atlanan' => $pasifAtlanan,
            ], $actorUid);
        }

        return [
            'ok'            => true,
            'hata'          => null,
            'yazilan'       => $yazilan,
            'atlanan'       => $atlanan,
            'degismedi'     => $degismedi,
            'pasif_atlanan' => $pasifAtlanan,
            'engellenen'    => $engellenen,
            'degisim'       => $degisim,
        ];
    });
}

// ── Ücret Motoru (it_ucretler) ────────────────────────────────────────────

/**
 * Geçerlilik tarihli ücret tanımı ekler (tümüne, işçi tipine veya seçili işçilere).
 *
 * @return array{ok:bool,hata:?string,eklenen_say?:int,ids?:list<int>,kapsam?:string}
 */
function it_ucret_kaydet(PDO $pdo, int $ownerUid, int $actorUid, array $veri): array
{
    if ($ownerUid <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz çavuş kapsamı.'];
    }

    $veri = tr_buyuk_alanlar($veri, ['aciklama']);

    $hamKapsam = strtolower(trim((string)($veri['kapsam'] ?? '')));
    if ($hamKapsam !== '') {
        if (!in_array($hamKapsam, ['tip', 'tumu', 'isci'], true)) {
            return ['ok' => false, 'hata' => 'Geçersiz ücret kapsamı.'];
        }
        $kapsam = $hamKapsam;
    } else {
        $tumune = filter_var($veri['tumune'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($tumune) {
            $kapsam = 'tumu';
        } elseif ((int)($veri['isci_tipi_id'] ?? 0) > 0 && empty($veri['isci_ids']) && empty($veri['isci_id'])) {
            $kapsam = 'tip';
        } else {
            $kapsam = 'isci';
        }
    }

    $tarih = trim((string)($veri['gecerlilik_tarihi'] ?? ''));
    if (!it_tarih_gecerli($tarih)) {
        return ['ok' => false, 'hata' => 'Geçerli bir başlangıç (geçerlilik) tarihi girin.'];
    }

    $tam = it_tutar_coz($veri['tam_ucret'] ?? 0);
    $yarim = it_tutar_coz($veri['yarim_ucret'] ?? 0);
    $fazla = it_tutar_coz($veri['fazla_saat_ucret'] ?? 0);
    if ($tam < 0 || $yarim < 0 || $fazla < 0) {
        return ['ok' => false, 'hata' => 'Ücret değerleri negatif olamaz.'];
    }
    if ($tam <= 0.0 && $yarim <= 0.0 && $fazla <= 0.0) {
        return ['ok' => false, 'hata' => 'En az bir ücret tutarı 0\'dan büyük olmalıdır.'];
    }

    $aciklama = (string)($veri['aciklama'] ?? '');
    if (mb_strlen($aciklama, 'UTF-8') > 200) {
        return ['ok' => false, 'hata' => 'Açıklama en çok 200 karakter olabilir.'];
    }
    $aciklamaDb = $aciklama === '' ? null : $aciklama;

    $hedefTipId = null;
    $hedefIdler = [];

    if ($kapsam === 'tumu') {
        $hedefIdler = [null];
    } elseif ($kapsam === 'tip') {
        $tipId = max(0, (int)($veri['isci_tipi_id'] ?? 0));
        if ($tipId <= 0) {
            return ['ok' => false, 'hata' => 'Geçerli bir işçi tipi seçin.'];
        }
        $tipKayit = it_isci_tipi_getir($pdo, $ownerUid, $tipId);
        if ($tipKayit === null) {
            return ['ok' => false, 'hata' => 'Seçilen işçi tipi bulunamadı veya bu çavuşa ait değil.'];
        }
        $hedefTipId = $tipId;
        $hedefIdler = [null];
    } else {
        $hamIds = $veri['isci_ids'] ?? [];
        if (!is_array($hamIds) && isset($veri['isci_id']) && (int)$veri['isci_id'] > 0) {
            $hamIds = [(int)$veri['isci_id']];
        }
        $secili = [];
        if (is_array($hamIds)) {
            foreach ($hamIds as $raw) {
                $iid = (int)$raw;
                if ($iid > 0) {
                    $secili[$iid] = $iid;
                }
            }
        }
        $secili = array_values($secili);
        if ($secili === []) {
            return ['ok' => false, 'hata' => 'İşçi seçin veya kapsam olarak Tümünü / İşçi Tipini seçin.'];
        }

        $bulunan = [];
        foreach (array_chunk($secili, 200) as $parca) {
            $yer = implode(',', array_fill(0, count($parca), '?'));
            $st = $pdo->prepare("SELECT id FROM it_isciler WHERE owner_user_id = ? AND id IN ($yer)");
            $st->execute(array_merge([$ownerUid], $parca));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                $bulunan[(int)$bid] = true;
            }
        }
        foreach ($secili as $sid) {
            if (!isset($bulunan[$sid])) {
                return ['ok' => false, 'hata' => 'Seçilen işçilerden bazıları bulunamadı veya bu çavuşa ait değil.'];
            }
        }
        $hedefIdler = $secili;
    }

    $simdi = date('Y-m-d H:i:s');
    $actorDb = $actorUid > 0 ? $actorUid : null;

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $actorDb, $kapsam, $hedefTipId, $hedefIdler, $tarih, $tam, $yarim, $fazla, $aciklamaDb, $simdi): array {
        $ins = $pdo->prepare(
            'INSERT INTO it_ucretler '
            . '(owner_user_id, isci_id, isci_tipi_id, gecerlilik_tarihi, tam_ucret, yarim_ucret, fazla_saat_ucret, aciklama, created_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ids = [];
        foreach ($hedefIdler as $hid) {
            $ins->execute([
                $ownerUid,
                $hid,
                $kapsam === 'tip' ? $hedefTipId : null,
                $tarih,
                number_format($tam, 2, '.', ''),
                number_format($yarim, 2, '.', ''),
                number_format($fazla, 2, '.', ''),
                $aciklamaDb,
                $actorDb,
                $simdi,
                $simdi,
            ]);
            $ids[] = (int)$pdo->lastInsertId();
        }

        _it_audit('create', 'isci_takip_ucret', count($ids) === 1 ? $ids[0] : null, null, [
            'owner_user_id'     => $ownerUid,
            'kapsam'            => $kapsam,
            'tumune'            => $kapsam === 'tumu' ? 1 : 0,
            'isci_tipi_id'      => $kapsam === 'tip' ? $hedefTipId : null,
            'isci_say'          => $kapsam === 'isci' ? count($ids) : 0,
            'gecerlilik_tarihi' => $tarih,
            'tam_ucret'         => $tam,
            'yarim_ucret'       => $yarim,
            'fazla_saat_ucret'  => $fazla,
        ], $actorUid);

        return ['ok' => true, 'hata' => null, 'eklenen_say' => count($ids), 'ids' => $ids, 'kapsam' => $kapsam];
    });
}

/**
 * @return array{ok:bool,hata:?string,id?:int}
 */
function it_ucret_sil(PDO $pdo, int $ownerUid, int $actorUid, int $ucretId): array
{
    if ($ownerUid <= 0 || $ucretId <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz ücret kaydı.'];
    }
    $st = $pdo->prepare('SELECT * FROM it_ucretler WHERE id = ? AND owner_user_id = ? LIMIT 1');
    $st->execute([$ucretId, $ownerUid]);
    $eski = $st->fetch(PDO::FETCH_ASSOC);
    if (!$eski) {
        return ['ok' => false, 'hata' => 'Ücret tanımı bulunamadı.'];
    }

    $pdo->prepare('DELETE FROM it_ucretler WHERE id = ? AND owner_user_id = ?')->execute([$ucretId, $ownerUid]);
    _it_audit('delete', 'isci_takip_ucret', $ucretId, [
        'owner_user_id'     => $ownerUid,
        'isci_id'           => $eski['isci_id'] !== null ? (int)$eski['isci_id'] : null,
        'isci_tipi_id'      => ($eski['isci_tipi_id'] ?? null) !== null ? (int)$eski['isci_tipi_id'] : null,
        'gecerlilik_tarihi' => (string)$eski['gecerlilik_tarihi'],
        'tam_ucret'         => (float)$eski['tam_ucret'],
        'yarim_ucret'       => (float)$eski['yarim_ucret'],
        'fazla_saat_ucret'  => (float)$eski['fazla_saat_ucret'],
    ], null, $actorUid);

    return ['ok' => true, 'hata' => null, 'id' => $ucretId];
}

/** @return list<array<string,mixed>> */
function it_ucret_listele(PDO $pdo, int $ownerUid): array
{
    if ($ownerUid <= 0) {
        return [];
    }
    $st = $pdo->prepare(
        'SELECT u.*, i.ad_soyad AS isci_ad_soyad, i.aktif AS isci_aktif, '
        . 'COALESCE(t.ad, \'\') AS isci_tipi_ad, t.aktif AS isci_tipi_aktif '
        . 'FROM it_ucretler u '
        . 'LEFT JOIN it_isciler i ON i.id = u.isci_id AND i.owner_user_id = u.owner_user_id '
        . 'LEFT JOIN it_isci_tipleri t ON t.id = u.isci_tipi_id AND t.owner_user_id = u.owner_user_id '
        . 'WHERE u.owner_user_id = ? '
        . 'ORDER BY u.gecerlilik_tarihi DESC, u.id DESC'
    );
    $st->execute([$ownerUid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['owner_user_id'] = (int)$r['owner_user_id'];
        $r['isci_id'] = ($r['isci_id'] !== null && (int)$r['isci_id'] > 0) ? (int)$r['isci_id'] : null;
        $r['isci_tipi_id'] = ($r['isci_tipi_id'] !== null && (int)$r['isci_tipi_id'] > 0) ? (int)$r['isci_tipi_id'] : null;
        $r['isci_tipi_ad'] = (string)($r['isci_tipi_ad'] ?? '');
        $r['gecerlilik_tarihi'] = substr((string)$r['gecerlilik_tarihi'], 0, 10);
        $r['tam_ucret'] = round((float)$r['tam_ucret'], 2);
        $r['yarim_ucret'] = round((float)$r['yarim_ucret'], 2);
        $r['fazla_saat_ucret'] = round((float)$r['fazla_saat_ucret'], 2);

        if ($r['isci_id'] !== null) {
            $r['kapsam'] = 'isci';
            $r['kapsam_etiket'] = (string)($r['isci_ad_soyad'] ?? ('İŞÇİ #' . $r['isci_id']));
        } elseif ($r['isci_tipi_id'] !== null) {
            $r['kapsam'] = 'tip';
            $tipAd = $r['isci_tipi_ad'] !== '' ? $r['isci_tipi_ad'] : ('TİP #' . $r['isci_tipi_id']);
            $r['kapsam_etiket'] = 'TİP: ' . $tipAd;
        } else {
            $r['kapsam'] = 'tumu';
            $r['kapsam_etiket'] = 'TÜM İŞÇİLER';
        }
        $r['hedef_ad'] = $r['kapsam_etiket'];
    }
    unset($r);
    return $rows;
}

/**
 * Verilen işçi, işçi tipi ve tarih için geçerli ücret tanımını çözer:
 *   1. gecerlilik_tarihi <= $tarih ve (isci_id = $isciId | isci_tipi_id = $isciTipiId | genel)
 *   2. Daha büyük gecerlilik_tarihi kazanır.
 *   3. Aynı gecerlilik_tarihi'nde özgüllük: işçiye özel (3) > işçi tipine özel (2) > genel (1).
 *   4. Aynı tarih ve özgüllükte daha yüksek id kazanır.
 */
function it_ucret_coz(array $tumUcretler, int $isciId, string $tarih, ?int $isciTipiId = null): ?array
{
    if ($isciId <= 0 || $tarih === '') {
        return null;
    }
    $best = null;
    $bestTarih = '';
    $bestOzel = -1;
    $bestId = -1;

    foreach ($tumUcretler as $r) {
        $rIsci = ($r['isci_id'] === null || $r['isci_id'] === '' || (int)$r['isci_id'] <= 0) ? null : (int)$r['isci_id'];
        $rTip = (!isset($r['isci_tipi_id']) || $r['isci_tipi_id'] === null || $r['isci_tipi_id'] === '' || (int)$r['isci_tipi_id'] <= 0)
            ? null
            : (int)$r['isci_tipi_id'];

        if ($rIsci !== null) {
            if ($rIsci !== $isciId) {
                continue;
            }
            $rOzel = 3;
        } elseif ($rTip !== null) {
            if ($isciTipiId === null || $isciTipiId <= 0 || $rTip !== $isciTipiId) {
                continue;
            }
            $rOzel = 2;
        } else {
            $rOzel = 1;
        }

        $rTarih = substr((string)($r['gecerlilik_tarihi'] ?? ''), 0, 10);
        if ($rTarih === '' || $rTarih > $tarih) {
            continue;
        }
        $rId = (int)($r['id'] ?? 0);

        $cmp = strcmp($rTarih, $bestTarih);
        if (
            $best === null
            || $cmp > 0
            || ($cmp === 0 && $rOzel > $bestOzel)
            || ($cmp === 0 && $rOzel === $bestOzel && $rId > $bestId)
        ) {
            $best = $r;
            $bestTarih = $rTarih;
            $bestOzel = $rOzel;
            $bestId = $rId;
        }
    }

    return $best;
}

/**
 * Tek bir mesai kaydının ücret karşılığını hesaplar.
 *
 * @return array{gun_tutar:float,fazla_tutar:float,toplam:float,ucret_eksik:bool,tam_ucret:float,yarim_ucret:float,fazla_saat_ucret:float}
 */
function it_mesai_tutar(array $mesai, ?array $ucret): array
{
    if ($ucret === null) {
        return [
            'gun_tutar'        => 0.0,
            'fazla_tutar'      => 0.0,
            'toplam'           => 0.0,
            'ucret_eksik'      => true,
            'tam_ucret'        => 0.0,
            'yarim_ucret'      => 0.0,
            'fazla_saat_ucret' => 0.0,
        ];
    }

    $tamU = round((float)($ucret['tam_ucret'] ?? 0), 2);
    $yarimU = round((float)($ucret['yarim_ucret'] ?? 0), 2);
    $fazlaU = round((float)($ucret['fazla_saat_ucret'] ?? 0), 2);

    $gunTipi = (string)($mesai['gun_tipi'] ?? '');
    $fazlaSaat = max(0, (int)($mesai['fazla_saat'] ?? 0));

    $gunTutar = match ($gunTipi) {
        'tam'   => $tamU,
        'yarim' => $yarimU,
        'cift'  => round(2.0 * $tamU, 2),
        default => 0.0,
    };
    $fazlaTutar = round($fazlaSaat * $fazlaU, 2);
    $toplam = round($gunTutar + $fazlaTutar, 2);

    return [
        'gun_tutar'        => $gunTutar,
        'fazla_tutar'      => $fazlaTutar,
        'toplam'           => $toplam,
        'ucret_eksik'      => false,
        'tam_ucret'        => $tamU,
        'yarim_ucret'      => $yarimU,
        'fazla_saat_ucret' => $fazlaU,
    ];
}

// ── Hakediş, Ödeme ve Cari Döküm ──────────────────────────────────────────

/**
 * İşçi bazlı hakediş özeti ve genel toplamları hesaplar.
 * Tarih süzgeci varken hem dönem (donem_hakedis/donem_odeme/donem_net)
 * hem tüm zamanlar bakiyesi (genel_hakedis/toplam_odeme/genel_kalan_alacak) döner.
 *
 * @return array{isciler:list<array<string,mixed>>,toplamlar:array<string,mixed>,baslangic:?string,bitis:?string}
 */
function it_hakedis_ozet(PDO $pdo, int $ownerUid, ?string $baslangic = null, ?string $bitis = null, array $filtre = []): array
{
    $bas = ($baslangic !== null && it_tarih_gecerli($baslangic)) ? $baslangic : null;
    $bit = ($bitis !== null && it_tarih_gecerli($bitis)) ? $bitis : null;

    $isciler = it_isci_listele($pdo, $ownerUid, $filtre);
    if (array_key_exists('isci_ids', $filtre)) {
        $seciliSet = [];
        foreach ((array)$filtre['isci_ids'] as $rawId) {
            $sid = (int)$rawId;
            if ($sid > 0) {
                $seciliSet[$sid] = true;
            }
        }
        $isciler = array_values(array_filter(
            $isciler,
            static fn(array $w): bool => isset($seciliSet[(int)$w['id']])
        ));
    } elseif (!empty($filtre['isci_id'])) {
        $tekId = (int)$filtre['isci_id'];
        $isciler = array_values(array_filter(
            $isciler,
            static fn(array $w): bool => (int)$w['id'] === $tekId
        ));
    }

    $toplamlar = [
        'isci_say'           => count($isciler),
        'tam'                => 0,
        'yarim'              => 0,
        'cift'               => 0,
        'fazla_saat'         => 0,
        'gun_hakedis'        => 0.0,
        'fazla_hakedis'      => 0.0,
        'toplam_hakedis'     => 0.0,
        'donem_hakedis'      => 0.0,
        'ucret_eksik_gun'    => 0,
        'donem_odeme'        => 0.0,
        'donem_net'          => 0.0,
        'genel_hakedis'      => 0.0,
        'toplam_odeme'       => 0.0,
        'genel_kalan_alacak' => 0.0,
        'kalan_alacak'       => 0.0,
    ];

    if ($ownerUid <= 0 || $isciler === []) {
        return ['isciler' => [], 'toplamlar' => $toplamlar, 'baslangic' => $bas, 'bitis' => $bit];
    }

    $tumUcretler = it_ucret_listele($pdo, $ownerUid);

    $stM = $pdo->prepare('SELECT isci_id, tarih, gun_tipi, fazla_saat FROM it_mesailer WHERE owner_user_id = ? ORDER BY tarih ASC, id ASC');
    $stM->execute([$ownerUid]);
    $mesailer = $stM->fetchAll(PDO::FETCH_ASSOC);

    $stO = $pdo->prepare("SELECT isci_id, odeme_tarihi, tutar FROM it_odemeler WHERE owner_user_id = ? AND durum = 'gecerli'");
    $stO->execute([$ownerUid]);
    $odemeler = $stO->fetchAll(PDO::FETCH_ASSOC);

    $agg = [];
    foreach ($isciler as $w) {
        $iid = (int)$w['id'];
        $agg[$iid] = [
            'isci_id'            => $iid,
            'ad_soyad'           => (string)$w['ad_soyad'],
            'tc'                 => (string)($w['tc'] ?? ''),
            'yabanci'            => (int)($w['yabanci'] ?? 0),
            'pasaport_no'        => $w['pasaport_no'] ?? null,
            'isci_tipi_id'       => $w['isci_tipi_id'] ?? null,
            'isci_tipi_ad'       => (string)($w['isci_tipi_ad'] ?? ''),
            'telefon'            => (string)$w['telefon'],
            'aktif'              => (int)$w['aktif'],
            'tam'                => 0,
            'yarim'              => 0,
            'cift'               => 0,
            'fazla_saat'         => 0,
            'gun_hakedis'        => 0.0,
            'fazla_hakedis'      => 0.0,
            'toplam_hakedis'     => 0.0,
            'donem_hakedis'      => 0.0,
            'ucret_eksik_gun'    => 0,
            'donem_odeme'        => 0.0,
            'donem_net'          => 0.0,
            'genel_hakedis'      => 0.0,
            'toplam_odeme'       => 0.0,
            'genel_kalan_alacak' => 0.0,
            'kalan_alacak'       => 0.0,
        ];
    }

    foreach ($mesailer as $m) {
        $iid = (int)$m['isci_id'];
        if (!isset($agg[$iid])) {
            continue;
        }
        $t = substr((string)$m['tarih'], 0, 10);
        $g = (string)$m['gun_tipi'];
        $f = (int)$m['fazla_saat'];
        if ($g === '' && $f <= 0) {
            continue;
        }

        $tipId = $agg[$iid]['isci_tipi_id'] !== null ? (int)$agg[$iid]['isci_tipi_id'] : null;
        $ucret = it_ucret_coz($tumUcretler, $iid, $t, $tipId);
        $tutar = it_mesai_tutar($m, $ucret);

        $agg[$iid]['genel_hakedis'] = round($agg[$iid]['genel_hakedis'] + $tutar['toplam'], 2);

        $donemde = ($bas === null || $t >= $bas) && ($bit === null || $t <= $bit);
        if (!$donemde) {
            continue;
        }

        if ($g === 'tam') {
            $agg[$iid]['tam']++;
        } elseif ($g === 'yarim') {
            $agg[$iid]['yarim']++;
        } elseif ($g === 'cift') {
            $agg[$iid]['cift']++;
        }
        $agg[$iid]['fazla_saat'] += $f;
        $agg[$iid]['gun_hakedis'] = round($agg[$iid]['gun_hakedis'] + $tutar['gun_tutar'], 2);
        $agg[$iid]['fazla_hakedis'] = round($agg[$iid]['fazla_hakedis'] + $tutar['fazla_tutar'], 2);
        $agg[$iid]['toplam_hakedis'] = round($agg[$iid]['toplam_hakedis'] + $tutar['toplam'], 2);
        $agg[$iid]['donem_hakedis'] = $agg[$iid]['toplam_hakedis'];
        if ($tutar['ucret_eksik']) {
            $agg[$iid]['ucret_eksik_gun']++;
        }
    }

    foreach ($odemeler as $o) {
        $iid = (int)$o['isci_id'];
        if (!isset($agg[$iid])) {
            continue;
        }
        $t = substr((string)$o['odeme_tarihi'], 0, 10);
        $tutar = round((float)$o['tutar'], 2);
        $agg[$iid]['toplam_odeme'] = round($agg[$iid]['toplam_odeme'] + $tutar, 2);

        $donemde = ($bas === null || $t >= $bas) && ($bit === null || $t <= $bit);
        if ($donemde) {
            $agg[$iid]['donem_odeme'] = round($agg[$iid]['donem_odeme'] + $tutar, 2);
        }
    }

    $satirlar = [];
    foreach ($agg as $r) {
        $r['donem_net'] = round($r['donem_hakedis'] - $r['donem_odeme'], 2);
        $r['genel_kalan_alacak'] = round($r['genel_hakedis'] - $r['toplam_odeme'], 2);
        $r['kalan_alacak'] = $r['genel_kalan_alacak'];
        $satirlar[] = $r;

        $toplamlar['tam'] += $r['tam'];
        $toplamlar['yarim'] += $r['yarim'];
        $toplamlar['cift'] += $r['cift'];
        $toplamlar['fazla_saat'] += $r['fazla_saat'];
        $toplamlar['gun_hakedis'] = round($toplamlar['gun_hakedis'] + $r['gun_hakedis'], 2);
        $toplamlar['fazla_hakedis'] = round($toplamlar['fazla_hakedis'] + $r['fazla_hakedis'], 2);
        $toplamlar['toplam_hakedis'] = round($toplamlar['toplam_hakedis'] + $r['toplam_hakedis'], 2);
        $toplamlar['donem_hakedis'] = round($toplamlar['donem_hakedis'] + $r['donem_hakedis'], 2);
        $toplamlar['ucret_eksik_gun'] += $r['ucret_eksik_gun'];
        $toplamlar['donem_odeme'] = round($toplamlar['donem_odeme'] + $r['donem_odeme'], 2);
        $toplamlar['donem_net'] = round($toplamlar['donem_net'] + $r['donem_net'], 2);
        $toplamlar['genel_hakedis'] = round($toplamlar['genel_hakedis'] + $r['genel_hakedis'], 2);
        $toplamlar['toplam_odeme'] = round($toplamlar['toplam_odeme'] + $r['toplam_odeme'], 2);
        $toplamlar['genel_kalan_alacak'] = round($toplamlar['genel_kalan_alacak'] + $r['genel_kalan_alacak'], 2);
        $toplamlar['kalan_alacak'] = $toplamlar['genel_kalan_alacak'];
    }

    return [
        'isciler'   => $satirlar,
        'toplamlar' => $toplamlar,
        'baslangic' => $bas,
        'bitis'     => $bit,
    ];
}

/**
 * @return array{ok:bool,hata:?string,id?:int}
 */
function it_odeme_kaydet(PDO $pdo, int $ownerUid, int $actorUid, array $veri): array
{
    if ($ownerUid <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz çavuş kapsamı.'];
    }

    $veri = tr_buyuk_alanlar($veri, ['aciklama']);

    $isciId = (int)($veri['isci_id'] ?? 0);
    $isci = it_isci_getir($pdo, $ownerUid, $isciId);
    if ($isci === null) {
        return ['ok' => false, 'hata' => 'İşçi bulunamadı.'];
    }

    $tarih = trim((string)($veri['odeme_tarihi'] ?? ''));
    if (!it_tarih_gecerli($tarih)) {
        return ['ok' => false, 'hata' => 'Geçerli bir ödeme tarihi girin.'];
    }

    $tutar = round(it_tutar_coz($veri['tutar'] ?? 0), 2);
    if ($tutar <= 0.0) {
        return ['ok' => false, 'hata' => 'Ödeme tutarı 0\'dan büyük olmalıdır.'];
    }
    if ($tutar > 99999999.99) {
        return ['ok' => false, 'hata' => 'Ödeme tutarı izin verilen üst sınırı aşıyor.'];
    }

    $tip = strtoupper(trim((string)($veri['odeme_tipi'] ?? 'NAKIT')));
    if (!isset(it_odeme_tipleri()[$tip])) {
        return ['ok' => false, 'hata' => 'Geçersiz ödeme tipi.'];
    }

    $aciklama = (string)($veri['aciklama'] ?? '');
    if (mb_strlen($aciklama, 'UTF-8') > 255) {
        return ['ok' => false, 'hata' => 'Açıklama en çok 255 karakter olabilir.'];
    }
    $aciklamaDb = $aciklama === '' ? null : $aciklama;

    $depo = trim((string)($veri['depo'] ?? _it_aktif_depo()));
    if ($depo === '') {
        $depo = (string)($isci['depo'] ?? '');
    }
    if (mb_strlen($depo, 'UTF-8') > 120) {
        $depo = mb_substr($depo, 0, 120, 'UTF-8');
    }

    $simdi = date('Y-m-d H:i:s');
    $actorDb = $actorUid > 0 ? $actorUid : null;

    $st = $pdo->prepare(
        'INSERT INTO it_odemeler '
        . '(owner_user_id, isci_id, odeme_tarihi, tutar, odeme_tipi, aciklama, durum, depo, created_by, created_at, updated_at) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $st->execute([
        $ownerUid,
        $isciId,
        $tarih,
        number_format($tutar, 2, '.', ''),
        $tip,
        $aciklamaDb,
        'gecerli',
        $depo,
        $actorDb,
        $simdi,
        $simdi,
    ]);
    $yeniId = (int)$pdo->lastInsertId();

    _it_audit('create', 'isci_takip_odeme', $yeniId, null, [
        'owner_user_id' => $ownerUid,
        'isci_id'       => $isciId,
        'odeme_tarihi'  => $tarih,
        'tutar'         => $tutar,
        'odeme_tipi'    => $tip,
    ], $actorUid);

    return ['ok' => true, 'hata' => null, 'id' => $yeniId];
}

/**
 * @return array{ok:bool,hata:?string,id?:int}
 */
function it_odeme_iptal(PDO $pdo, int $ownerUid, int $actorUid, int $odemeId, string $neden): array
{
    if ($ownerUid <= 0 || $odemeId <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz ödeme kaydı.'];
    }
    $nedenTemiz = tr_buyuk($neden, false);
    if ($nedenTemiz === '') {
        return ['ok' => false, 'hata' => 'İptal nedeni zorunludur.'];
    }
    if (mb_strlen($nedenTemiz, 'UTF-8') > 200) {
        $nedenTemiz = mb_substr($nedenTemiz, 0, 200, 'UTF-8');
    }

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $odemeId, $nedenTemiz): array {
        $lock = db_for_update($pdo);
        $st = $pdo->prepare("SELECT * FROM it_odemeler WHERE id = ? AND owner_user_id = ? LIMIT 1$lock");
        $st->execute([$odemeId, $ownerUid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'hata' => 'Ödeme kaydı bulunamadı.'];
        }
        if ((string)$row['durum'] !== 'gecerli') {
            return ['ok' => false, 'hata' => 'Bu ödeme zaten iptal edilmiş.'];
        }

        $simdi = date('Y-m-d H:i:s');
        $actorDb = $actorUid > 0 ? $actorUid : null;

        $pdo->prepare(
            "UPDATE it_odemeler SET durum = 'iptal', iptal_nedeni = ?, iptal_by = ?, iptal_at = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?"
        )->execute([$nedenTemiz, $actorDb, $simdi, $simdi, $odemeId, $ownerUid]);

        _it_audit('cancel', 'isci_takip_odeme', $odemeId, [
            'owner_user_id' => $ownerUid,
            'isci_id'       => (int)$row['isci_id'],
            'durum'         => 'gecerli',
            'tutar'         => round((float)$row['tutar'], 2),
        ], [
            'owner_user_id' => $ownerUid,
            'durum'         => 'iptal',
            'iptal_nedeni'  => $nedenTemiz,
        ], $actorUid);

        return ['ok' => true, 'hata' => null, 'id' => $odemeId];
    });
}

/**
 * @param array{isci_id?:int|string,isci_tipi_id?:int|string,baslangic?:?string,bitis?:?string,odeme_tipi?:string,durum?:string,q?:string} $filtre
 * @return list<array<string,mixed>>
 */
function it_odeme_listele(PDO $pdo, int $ownerUid, array $filtre = []): array
{
    if ($ownerUid <= 0) {
        return [];
    }
    $w = ['o.owner_user_id = ?'];
    $p = [$ownerUid];

    $isciId = (int)($filtre['isci_id'] ?? 0);
    if ($isciId > 0) {
        $w[] = 'o.isci_id = ?';
        $p[] = $isciId;
    }

    $tipFiltre = $filtre['isci_tipi_id'] ?? null;
    if ($tipFiltre !== null && $tipFiltre !== '' && (string)$tipFiltre !== 'tumu') {
        $tipStr = trim((string)$tipFiltre);
        if ($tipStr === 'yok' || $tipStr === 'tipsiz') {
            $w[] = 'i.isci_tipi_id IS NULL';
        } elseif (ctype_digit($tipStr) && (int)$tipStr > 0) {
            $w[] = 'i.isci_tipi_id = ?';
            $p[] = (int)$tipStr;
        }
    }

    $bas = trim((string)($filtre['baslangic'] ?? ''));
    if ($bas !== '' && it_tarih_gecerli($bas)) {
        $w[] = 'o.odeme_tarihi >= ?';
        $p[] = $bas;
    }

    $bit = trim((string)($filtre['bitis'] ?? ''));
    if ($bit !== '' && it_tarih_gecerli($bit)) {
        $w[] = 'o.odeme_tarihi <= ?';
        $p[] = $bit;
    }

    $tip = strtoupper(trim((string)($filtre['odeme_tipi'] ?? '')));
    if ($tip !== '' && isset(it_odeme_tipleri()[$tip])) {
        $w[] = 'o.odeme_tipi = ?';
        $p[] = $tip;
    }

    $durum = (string)($filtre['durum'] ?? 'tumu');
    if (in_array($durum, ['gecerli', 'iptal'], true)) {
        $w[] = 'o.durum = ?';
        $p[] = $durum;
    }

    $q = trim((string)($filtre['q'] ?? ''));
    if ($q !== '') {
        $w[] = tr_arama_like(['i.ad_soyad', 'i.tc', 'i.pasaport_no', 't.ad', 'o.aciklama', 'o.iptal_nedeni'], $q, $p);
    }

    $sql = 'SELECT o.*, i.ad_soyad AS isci_ad_soyad, i.tc AS isci_tc, '
         . 'i.yabanci AS isci_yabanci, i.pasaport_no AS isci_pasaport_no, '
         . 'i.isci_tipi_id AS isci_tipi_id, COALESCE(t.ad, \'\') AS isci_tipi_ad '
         . 'FROM it_odemeler o '
         . 'LEFT JOIN it_isciler i ON i.id = o.isci_id AND i.owner_user_id = o.owner_user_id '
         . 'LEFT JOIN it_isci_tipleri t ON t.id = i.isci_tipi_id AND t.owner_user_id = o.owner_user_id '
         . 'WHERE ' . implode(' AND ', $w) . ' '
         . 'ORDER BY o.odeme_tarihi DESC, o.id DESC';

    $st = $pdo->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $tipler = it_odeme_tipleri();

    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['owner_user_id'] = (int)$r['owner_user_id'];
        $r['isci_id'] = (int)$r['isci_id'];
        $r['isci_yabanci'] = (int)($r['isci_yabanci'] ?? 0);
        $r['yabanci'] = $r['isci_yabanci'];
        $r['isci_pasaport_no'] = ($r['isci_pasaport_no'] !== null && $r['isci_pasaport_no'] !== '') ? (string)$r['isci_pasaport_no'] : null;
        $r['pasaport_no'] = $r['isci_pasaport_no'];
        $r['isci_tipi_id'] = ($r['isci_tipi_id'] !== null && (int)$r['isci_tipi_id'] > 0) ? (int)$r['isci_tipi_id'] : null;
        $r['isci_tipi_ad'] = (string)($r['isci_tipi_ad'] ?? '');
        $r['odeme_tarihi'] = substr((string)$r['odeme_tarihi'], 0, 10);
        $r['tutar'] = round((float)$r['tutar'], 2);
        $r['odeme_tipi_ad'] = $tipler[(string)$r['odeme_tipi']] ?? (string)$r['odeme_tipi'];
    }
    unset($r);

    return $rows;
}

/**
 * Tek işçinin kronolojik cari dökümünü (devir + hareketler + özet) döndürür.
 *
 * @return ?array{isci:array<string,mixed>,baslangic:?string,bitis:?string,devir_bakiye:float,hareketler:list<array<string,mixed>>,ozet:array<string,mixed>}
 */
function it_cari_dokum(PDO $pdo, int $ownerUid, int $isciId, ?string $baslangic = null, ?string $bitis = null): ?array
{
    $isci = it_isci_getir($pdo, $ownerUid, $isciId);
    if ($isci === null) {
        return null;
    }
    $isciTipiId = $isci['isci_tipi_id'] !== null ? (int)$isci['isci_tipi_id'] : null;

    $bas = ($baslangic !== null && it_tarih_gecerli($baslangic)) ? $baslangic : null;
    $bit = ($bitis !== null && it_tarih_gecerli($bitis)) ? $bitis : null;

    $tumUcretler = it_ucret_listele($pdo, $ownerUid);

    $stM = $pdo->prepare('SELECT * FROM it_mesailer WHERE owner_user_id = ? AND isci_id = ? ORDER BY tarih ASC, id ASC');
    $stM->execute([$ownerUid, $isciId]);
    $mesailer = $stM->fetchAll(PDO::FETCH_ASSOC);

    $stO = $pdo->prepare("SELECT * FROM it_odemeler WHERE owner_user_id = ? AND isci_id = ? AND durum = 'gecerli' ORDER BY odeme_tarihi ASC, id ASC");
    $stO->execute([$ownerUid, $isciId]);
    $odemeler = $stO->fetchAll(PDO::FETCH_ASSOC);

    $devirHakedis = 0.0;
    $devirOdeme = 0.0;
    $donemHakedis = 0.0;
    $donemOdeme = 0.0;
    $tamGun = 0;
    $yarimGun = 0;
    $ciftGun = 0;
    $fazlaSaatToplam = 0;
    $ucretEksikGun = 0;

    $hareketler = [];
    $mesaiTipler = it_mesai_tipleri();
    $odemeTipler = it_odeme_tipleri();

    foreach ($mesailer as $m) {
        $t = substr((string)$m['tarih'], 0, 10);
        $g = (string)$m['gun_tipi'];
        $f = (int)$m['fazla_saat'];
        if ($g === '' && $f <= 0) {
            continue;
        }
        $ucret = it_ucret_coz($tumUcretler, $isciId, $t, $isciTipiId);
        $tutar = it_mesai_tutar($m, $ucret);

        if ($bas !== null && $t < $bas) {
            $devirHakedis = round($devirHakedis + $tutar['toplam'], 2);
            continue;
        }
        if ($bit !== null && $t > $bit) {
            continue;
        }

        if ($g === 'tam') {
            $tamGun++;
        } elseif ($g === 'yarim') {
            $yarimGun++;
        } elseif ($g === 'cift') {
            $ciftGun++;
        }
        $fazlaSaatToplam += $f;
        $donemHakedis = round($donemHakedis + $tutar['toplam'], 2);
        if ($tutar['ucret_eksik']) {
            $ucretEksikGun++;
        }

        $parcalar = [];
        if ($g !== '' && isset($mesaiTipler[$g])) {
            $parcalar[] = $mesaiTipler[$g]['ad'];
        }
        if ($f > 0) {
            $parcalar[] = $f . ' SAAT FAZLA MESAİ';
        }
        $notStr = trim((string)($m['notlar'] ?? ''));
        if ($notStr !== '') {
            $parcalar[] = $notStr;
        }

        $hareketler[] = [
            'tarih'       => $t,
            'sira_tip'    => 0,
            'kayit_id'    => (int)$m['id'],
            'tip'         => 'mesai',
            'kod'         => it_mesai_kod_olustur($g, $f),
            'aciklama'    => implode(' · ', $parcalar),
            'hakedis'     => $tutar['toplam'],
            'odeme'       => 0.0,
            'bakiye'      => 0.0,
            'ucret_eksik' => $tutar['ucret_eksik'],
        ];
    }

    foreach ($odemeler as $o) {
        $t = substr((string)$o['odeme_tarihi'], 0, 10);
        $tutar = round((float)$o['tutar'], 2);

        if ($bas !== null && $t < $bas) {
            $devirOdeme = round($devirOdeme + $tutar, 2);
            continue;
        }
        if ($bit !== null && $t > $bit) {
            continue;
        }

        $donemOdeme = round($donemOdeme + $tutar, 2);
        $tipKod = (string)$o['odeme_tipi'];
        $tipAd = $odemeTipler[$tipKod] ?? $tipKod;
        $acik = trim((string)($o['aciklama'] ?? ''));

        $hareketler[] = [
            'tarih'       => $t,
            'sira_tip'    => 1,
            'kayit_id'    => (int)$o['id'],
            'tip'         => 'odeme',
            'kod'         => $tipKod,
            'aciklama'    => $acik !== '' ? ($tipAd . ' · ' . $acik) : $tipAd,
            'hakedis'     => 0.0,
            'odeme'       => $tutar,
            'bakiye'      => 0.0,
            'ucret_eksik' => false,
        ];
    }

    usort($hareketler, static function (array $a, array $b): int {
        return strcmp($a['tarih'], $b['tarih'])
            ?: ($a['sira_tip'] <=> $b['sira_tip'])
            ?: ($a['kayit_id'] <=> $b['kayit_id']);
    });

    $devirBakiye = round($devirHakedis - $devirOdeme, 2);
    $running = $devirBakiye;
    foreach ($hareketler as &$h) {
        $running = round($running + $h['hakedis'] - $h['odeme'], 2);
        $h['bakiye'] = $running;
        unset($h['sira_tip']);
    }
    unset($h);

    $kalanAlacak = round($devirBakiye + $donemHakedis - $donemOdeme, 2);

    return [
        'isci'         => $isci,
        'baslangic'    => $bas,
        'bitis'        => $bit,
        'devir_bakiye' => $devirBakiye,
        'hareketler'   => $hareketler,
        'ozet'         => [
            'devir'           => $devirBakiye,
            'donem_hakedis'   => $donemHakedis,
            'donem_odeme'     => $donemOdeme,
            'kalan_alacak'    => $kalanAlacak,
            'tam_gun'         => $tamGun,
            'yarim_gun'       => $yarimGun,
            'cift_gun'        => $ciftGun,
            'fazla_saat'      => $fazlaSaatToplam,
            'ucret_eksik_gun' => $ucretEksikGun,
        ],
    ];
}

// ── Aylık Puantaj Izgarası ────────────────────────────────────────────────

/**
 * Aylık puantaj çizelgesi verisini üretir (it_mesailer + it_ucretler ile %100 senkron).
 *
 * @return array{ay:string,ay_baslik:string,gunler:list<array<string,mixed>>,satirlar:list<array<string,mixed>>,gun_ozet:array<string,array<string,int>>,genel:array<string,mixed>}
 */
function it_puantaj_aylik(PDO $pdo, int $ownerUid, string $ay, string $q = '', bool $pasifDahil = false, ?int $isciTipiId = null): array
{
    $ay = trim($ay);
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $ay, $m) || (int)$m[1] < 2000 || (int)$m[1] > 2100) {
        $ay = date('Y-m');
    }

    $gunAdlari = [1 => 'Pzt', 2 => 'Sal', 3 => 'Çar', 4 => 'Per', 5 => 'Cum', 6 => 'Cmt', 7 => 'Paz'];
    $ayAdlari = [
        1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
        7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
    ];
    $ayBaslik = $ayAdlari[(int)substr($ay, 5, 2)] . ' ' . substr($ay, 0, 4);

    $basDt = new DateTimeImmutable($ay . '-01');
    $gunSay = (int)$basDt->format('t');
    $sonTarih = $basDt->modify('+1 month')->format('Y-m-d');
    $bugun = date('Y-m-d');

    $gunler = [];
    $gunOzet = [];
    for ($i = 1; $i <= $gunSay; $i++) {
        $t = sprintf('%s-%02d', $ay, $i);
        $hg = (int)(new DateTimeImmutable($t))->format('N');
        $gunler[] = [
            'n'     => $i,
            'tarih' => $t,
            'hg'    => $hg,
            'ad'    => $gunAdlari[$hg],
            'hs'    => $hg >= 6,
            'bugun' => $t === $bugun,
        ];
        $gunOzet[$t] = ['calisan' => 0, 'tam' => 0, 'yarim' => 0, 'cift' => 0, 'fazla_saat' => 0];
    }

    $isciFiltre = [
        'q'     => $q,
        'aktif' => $pasifDahil ? 'tumu' : '1',
    ];
    if ($isciTipiId !== null && $isciTipiId > 0) {
        $isciFiltre['isci_tipi_id'] = $isciTipiId;
    }
    $isciler = it_isci_listele($pdo, $ownerUid, $isciFiltre);

    $genel = [
        'isci_say'        => count($isciler),
        'tam'             => 0,
        'yarim'           => 0,
        'cift'            => 0,
        'fazla_saat'      => 0,
        'toplam_hakedis'  => 0.0,
        'ucret_eksik_gun' => 0,
    ];

    if ($ownerUid <= 0 || $isciler === []) {
        return [
            'ay'        => $ay,
            'ay_baslik' => $ayBaslik,
            'gunler'    => $gunler,
            'satirlar'  => [],
            'gun_ozet'  => $gunOzet,
            'genel'     => $genel,
        ];
    }

    $tumUcretler = it_ucret_listele($pdo, $ownerUid);

    $st = $pdo->prepare(
        'SELECT * FROM it_mesailer WHERE owner_user_id = ? AND tarih >= ? AND tarih < ? ORDER BY isci_id ASC, tarih ASC'
    );
    $st->execute([$ownerUid, $ay . '-01', $sonTarih]);
    $mesaiMap = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $t = substr((string)$r['tarih'], 0, 10);
        $mesaiMap[(int)$r['isci_id']][$t] = $r;
    }

    $satirlar = [];
    foreach ($isciler as $w) {
        $iid = (int)$w['id'];
        $wTipId = $w['isci_tipi_id'] !== null ? (int)$w['isci_tipi_id'] : null;
        $hucre = [];
        $ozet = [
            'tam'             => 0,
            'yarim'           => 0,
            'cift'            => 0,
            'fazla_saat'      => 0,
            'isaretli_gun'    => 0,
            'toplam_hakedis'  => 0.0,
            'ucret_eksik_gun' => 0,
        ];

        foreach ($gunler as $gBilgi) {
            $t = $gBilgi['tarih'];
            $m = $mesaiMap[$iid][$t] ?? null;
            if ($m === null) {
                continue;
            }
            $gTip = (string)$m['gun_tipi'];
            $fSaat = (int)$m['fazla_saat'];
            if ($gTip === '' && $fSaat <= 0) {
                continue;
            }

            $ucret = it_ucret_coz($tumUcretler, $iid, $t, $wTipId);
            $tutar = it_mesai_tutar($m, $ucret);
            $kod = it_mesai_kod_olustur($gTip, $fSaat);

            $hucre[$t] = [
                'gun_tipi'    => $gTip,
                'fazla_saat'  => $fSaat,
                'kod'         => $kod,
                'tutar'       => $tutar['toplam'],
                'ucret_eksik' => $tutar['ucret_eksik'],
                'notlar'      => (string)($m['notlar'] ?? ''),
            ];

            $ozet['isaretli_gun']++;
            $gunOzet[$t]['calisan']++;
            if ($gTip === 'tam') {
                $ozet['tam']++;
                $gunOzet[$t]['tam']++;
            } elseif ($gTip === 'yarim') {
                $ozet['yarim']++;
                $gunOzet[$t]['yarim']++;
            } elseif ($gTip === 'cift') {
                $ozet['cift']++;
                $gunOzet[$t]['cift']++;
            }
            $ozet['fazla_saat'] += $fSaat;
            $gunOzet[$t]['fazla_saat'] += $fSaat;
            $ozet['toplam_hakedis'] = round($ozet['toplam_hakedis'] + $tutar['toplam'], 2);
            if ($tutar['ucret_eksik']) {
                $ozet['ucret_eksik_gun']++;
            }
        }

        $satirlar[] = [
            'id'           => $iid,
            'ad_soyad'     => (string)$w['ad_soyad'],
            'tc'           => (string)($w['tc'] ?? ''),
            'yabanci'      => (int)($w['yabanci'] ?? 0),
            'pasaport_no'  => $w['pasaport_no'] ?? null,
            'isci_tipi_id' => $wTipId,
            'isci_tipi_ad' => (string)($w['isci_tipi_ad'] ?? ''),
            'telefon'      => (string)$w['telefon'],
            'aktif'        => (int)$w['aktif'],
            'hucre'        => $hucre,
            'ozet'         => $ozet,
        ];

        $genel['tam'] += $ozet['tam'];
        $genel['yarim'] += $ozet['yarim'];
        $genel['cift'] += $ozet['cift'];
        $genel['fazla_saat'] += $ozet['fazla_saat'];
        $genel['toplam_hakedis'] = round($genel['toplam_hakedis'] + $ozet['toplam_hakedis'], 2);
        $genel['ucret_eksik_gun'] += $ozet['ucret_eksik_gun'];
    }

    return [
        'ay'        => $ay,
        'ay_baslik' => $ayBaslik,
        'gunler'    => $gunler,
        'satirlar'  => $satirlar,
        'gun_ozet'  => $gunOzet,
        'genel'     => $genel,
    ];
}

// ── Raporlar ──────────────────────────────────────────────────────────────

/**
 * İşçi Takip raporları: gunluk | haftalik | aylik | odeme | secili | eksik_ucret
 *
 * @return array<string,mixed>
 */
function it_rapor_verisi(PDO $pdo, int $ownerUid, string $tur, array $filtre = []): array
{
    $gecerliTurler = ['gunluk', 'haftalik', 'aylik', 'odeme', 'secili', 'eksik_ucret'];
    if (!in_array($tur, $gecerliTurler, true)) {
        $tur = 'gunluk';
    }
    $bugun = date('Y-m-d');

    if ($tur === 'gunluk') {
        $tarih = isset($filtre['tarih']) && it_tarih_gecerli((string)$filtre['tarih'])
            ? (string)$filtre['tarih']
            : $bugun;
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $tarih, $tarih, $filtre);
        $tumUcretler = it_ucret_listele($pdo, $ownerUid);
        $harita = it_mesai_gun_haritasi($pdo, $ownerUid, $tarih);

        $kayitlar = [];
        foreach ($hakedis['isciler'] as $w) {
            $iid = (int)$w['isci_id'];
            if (!isset($harita[$iid])) {
                continue;
            }
            $m = $harita[$iid];
            $wTipId = $w['isci_tipi_id'] !== null ? (int)$w['isci_tipi_id'] : null;
            $ucret = it_ucret_coz($tumUcretler, $iid, $tarih, $wTipId);
            $tutar = it_mesai_tutar($m, $ucret);
            $kayitlar[] = [
                'isci_id'      => $iid,
                'ad_soyad'     => (string)$w['ad_soyad'],
                'tc'           => (string)($w['tc'] ?? ''),
                'yabanci'      => (int)($w['yabanci'] ?? 0),
                'pasaport_no'  => $w['pasaport_no'] ?? null,
                'isci_tipi_id' => $wTipId,
                'isci_tipi_ad' => (string)($w['isci_tipi_ad'] ?? ''),
                'tarih'        => $tarih,
                'gun_tipi'     => (string)$m['gun_tipi'],
                'fazla_saat'   => (int)$m['fazla_saat'],
                'kod'          => (string)$m['kod'],
                'gun_tutar'    => $tutar['gun_tutar'],
                'fazla_tutar'  => $tutar['fazla_tutar'],
                'toplam'       => $tutar['toplam'],
                'ucret_eksik'  => $tutar['ucret_eksik'],
                'notlar'       => (string)($m['notlar'] ?? ''),
            ];
        }

        return [
            'tur'       => 'gunluk',
            'baslik'    => 'Günlük Rapor',
            'baslangic' => $tarih,
            'bitis'     => $tarih,
            'satirlar'  => $hakedis['isciler'],
            'kayitlar'  => $kayitlar,
            'ozet'      => $hakedis['toplamlar'],
        ];
    }

    if ($tur === 'haftalik') {
        $bas = isset($filtre['baslangic']) && it_tarih_gecerli((string)$filtre['baslangic']) ? (string)$filtre['baslangic'] : null;
        $bit = isset($filtre['bitis']) && it_tarih_gecerli((string)$filtre['bitis']) ? (string)$filtre['bitis'] : null;
        if ($bas === null || $bit === null) {
            $ref = isset($filtre['tarih']) && it_tarih_gecerli((string)$filtre['tarih']) ? (string)$filtre['tarih'] : $bugun;
            $dt = new DateTimeImmutable($ref);
            $dow = (int)$dt->format('N');
            $bas = $dt->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
            $bit = $dt->modify('+' . (7 - $dow) . ' days')->format('Y-m-d');
        }
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, $filtre);
        $tumUcretler = it_ucret_listele($pdo, $ownerUid);

        $gunler = [];
        $cur = new DateTimeImmutable($bas);
        $end = new DateTimeImmutable($bit);
        while ($cur <= $end) {
            $tStr = $cur->format('Y-m-d');
            $gunler[$tStr] = [
                'tarih'           => $tStr,
                'calisan_say'     => 0,
                'tam'             => 0,
                'yarim'           => 0,
                'cift'            => 0,
                'fazla_saat'      => 0,
                'toplam_hakedis'  => 0.0,
                'ucret_eksik_gun' => 0,
            ];
            $cur = $cur->modify('+1 day');
        }

        $isciTipHarita = [];
        foreach ($hakedis['isciler'] as $w) {
            $isciTipHarita[(int)$w['isci_id']] = $w['isci_tipi_id'] !== null ? (int)$w['isci_tipi_id'] : null;
        }
        if ($isciTipHarita !== [] && $ownerUid > 0) {
            $st = $pdo->prepare('SELECT * FROM it_mesailer WHERE owner_user_id = ? AND tarih >= ? AND tarih <= ? ORDER BY tarih ASC');
            $st->execute([$ownerUid, $bas, $bit]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $iid = (int)$m['isci_id'];
                if (!array_key_exists($iid, $isciTipHarita)) {
                    continue;
                }
                $tStr = substr((string)$m['tarih'], 0, 10);
                if (!isset($gunler[$tStr])) {
                    continue;
                }
                $g = (string)$m['gun_tipi'];
                $f = (int)$m['fazla_saat'];
                if ($g === '' && $f <= 0) {
                    continue;
                }
                $tutar = it_mesai_tutar($m, it_ucret_coz($tumUcretler, $iid, $tStr, $isciTipHarita[$iid]));
                $gunler[$tStr]['calisan_say']++;
                if ($g === 'tam') {
                    $gunler[$tStr]['tam']++;
                } elseif ($g === 'yarim') {
                    $gunler[$tStr]['yarim']++;
                } elseif ($g === 'cift') {
                    $gunler[$tStr]['cift']++;
                }
                $gunler[$tStr]['fazla_saat'] += $f;
                $gunler[$tStr]['toplam_hakedis'] = round($gunler[$tStr]['toplam_hakedis'] + $tutar['toplam'], 2);
                if ($tutar['ucret_eksik']) {
                    $gunler[$tStr]['ucret_eksik_gun']++;
                }
            }
        }

        return [
            'tur'       => 'haftalik',
            'baslik'    => 'Haftalık Rapor',
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $hakedis['isciler'],
            'gunler'    => array_values($gunler),
            'ozet'      => $hakedis['toplamlar'],
        ];
    }

    if ($tur === 'aylik') {
        $ay = trim((string)($filtre['ay'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ay)) {
            $ay = substr($bugun, 0, 7);
        }
        $bas = $ay . '-01';
        $bit = (new DateTimeImmutable($bas))->modify('last day of this month')->format('Y-m-d');
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, $filtre);

        return [
            'tur'       => 'aylik',
            'baslik'    => 'Aylık Rapor',
            'ay'        => $ay,
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $hakedis['isciler'],
            'ozet'      => $hakedis['toplamlar'],
        ];
    }

    if ($tur === 'odeme') {
        $bas = isset($filtre['baslangic']) && it_tarih_gecerli((string)$filtre['baslangic']) ? (string)$filtre['baslangic'] : null;
        $bit = isset($filtre['bitis']) && it_tarih_gecerli((string)$filtre['bitis']) ? (string)$filtre['bitis'] : null;
        $odemeler = it_odeme_listele($pdo, $ownerUid, $filtre + ['baslangic' => $bas, 'bitis' => $bit]);

        $gecerliAdet = 0;
        $gecerliToplam = 0.0;
        $iptalAdet = 0;
        $iptalToplam = 0.0;
        $tipOzeti = [];
        foreach (it_odeme_tipleri() as $tk => $ta) {
            $tipOzeti[$tk] = ['tip' => $tk, 'ad' => $ta, 'adet' => 0, 'toplam' => 0.0];
        }

        foreach ($odemeler as $o) {
            if ((string)$o['durum'] === 'gecerli') {
                $gecerliAdet++;
                $gecerliToplam = round($gecerliToplam + (float)$o['tutar'], 2);
                $tk = (string)$o['odeme_tipi'];
                if (isset($tipOzeti[$tk])) {
                    $tipOzeti[$tk]['adet']++;
                    $tipOzeti[$tk]['toplam'] = round($tipOzeti[$tk]['toplam'] + (float)$o['tutar'], 2);
                }
            } else {
                $iptalAdet++;
                $iptalToplam = round($iptalToplam + (float)$o['tutar'], 2);
            }
        }

        return [
            'tur'       => 'odeme',
            'baslik'    => 'Ödeme Raporu',
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $odemeler,
            'odemeler'  => $odemeler,
            'tip_ozeti' => array_values($tipOzeti),
            'ozet'      => [
                'adet'           => count($odemeler),
                'gecerli_adet'   => $gecerliAdet,
                'gecerli_toplam' => $gecerliToplam,
                'iptal_adet'     => $iptalAdet,
                'iptal_toplam'   => $iptalToplam,
            ],
        ];
    }

    if ($tur === 'secili') {
        $bas = isset($filtre['baslangic']) && it_tarih_gecerli((string)$filtre['baslangic']) ? (string)$filtre['baslangic'] : null;
        $bit = isset($filtre['bitis']) && it_tarih_gecerli((string)$filtre['bitis']) ? (string)$filtre['bitis'] : null;
        $seciliIds = [];
        foreach ((array)($filtre['isci_ids'] ?? []) as $raw) {
            $id = (int)$raw;
            if ($id > 0) {
                $seciliIds[$id] = $id;
            }
        }
        $filtre['isci_ids'] = array_values($seciliIds);
        $hakedis = it_hakedis_ozet($pdo, $ownerUid, $bas, $bit, $filtre);

        return [
            'tur'       => 'secili',
            'baslik'    => 'Seçili İşçi Raporu',
            'baslangic' => $bas,
            'bitis'     => $bit,
            'satirlar'  => $hakedis['isciler'],
            'ozet'      => $hakedis['toplamlar'],
        ];
    }

    // eksik_ucret
    $bas = isset($filtre['baslangic']) && it_tarih_gecerli((string)$filtre['baslangic']) ? (string)$filtre['baslangic'] : null;
    $bit = isset($filtre['bitis']) && it_tarih_gecerli((string)$filtre['bitis']) ? (string)$filtre['bitis'] : null;
    $isciler = [];
    foreach (it_isci_listele($pdo, $ownerUid, $filtre) as $w) {
        $isciler[(int)$w['id']] = $w;
    }

    $kayitlar = [];
    $isciOzet = [];
    if ($ownerUid > 0 && $isciler !== []) {
        $tumUcretler = it_ucret_listele($pdo, $ownerUid);
        $w = ['owner_user_id = ?'];
        $p = [$ownerUid];
        if ($bas !== null) {
            $w[] = 'tarih >= ?';
            $p[] = $bas;
        }
        if ($bit !== null) {
            $w[] = 'tarih <= ?';
            $p[] = $bit;
        }
        $st = $pdo->prepare('SELECT * FROM it_mesailer WHERE ' . implode(' AND ', $w) . ' ORDER BY tarih DESC, isci_id ASC');
        $st->execute($p);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $iid = (int)$m['isci_id'];
            if (!isset($isciler[$iid])) {
                continue;
            }
            $g = (string)$m['gun_tipi'];
            $f = (int)$m['fazla_saat'];
            if ($g === '' && $f <= 0) {
                continue;
            }
            $t = substr((string)$m['tarih'], 0, 10);
            $wTipId = $isciler[$iid]['isci_tipi_id'] !== null ? (int)$isciler[$iid]['isci_tipi_id'] : null;
            if (it_ucret_coz($tumUcretler, $iid, $t, $wTipId) !== null) {
                continue;
            }
            $kod = it_mesai_kod_olustur($g, $f);
            $kayitlar[] = [
                'tarih'        => $t,
                'isci_id'      => $iid,
                'ad_soyad'     => (string)$isciler[$iid]['ad_soyad'],
                'tc'           => (string)($isciler[$iid]['tc'] ?? ''),
                'yabanci'      => (int)($isciler[$iid]['yabanci'] ?? 0),
                'pasaport_no'  => $isciler[$iid]['pasaport_no'] ?? null,
                'isci_tipi_id' => $wTipId,
                'isci_tipi_ad' => (string)($isciler[$iid]['isci_tipi_ad'] ?? ''),
                'gun_tipi'     => $g,
                'fazla_saat'   => $f,
                'kod'          => $kod,
            ];
            if (!isset($isciOzet[$iid])) {
                $isciOzet[$iid] = [
                    'isci_id'       => $iid,
                    'ad_soyad'      => (string)$isciler[$iid]['ad_soyad'],
                    'yabanci'       => (int)($isciler[$iid]['yabanci'] ?? 0),
                    'pasaport_no'   => $isciler[$iid]['pasaport_no'] ?? null,
                    'isci_tipi_id'  => $wTipId,
                    'isci_tipi_ad'  => (string)($isciler[$iid]['isci_tipi_ad'] ?? ''),
                    'eksik_gun_say' => 0,
                    'ilk_tarih'     => $t,
                    'son_tarih'     => $t,
                ];
            }
            $isciOzet[$iid]['eksik_gun_say']++;
            if ($t < $isciOzet[$iid]['ilk_tarih']) {
                $isciOzet[$iid]['ilk_tarih'] = $t;
            }
            if ($t > $isciOzet[$iid]['son_tarih']) {
                $isciOzet[$iid]['son_tarih'] = $t;
            }
        }
    }

    return [
        'tur'       => 'eksik_ucret',
        'baslik'    => 'Eksik Ücret Raporu',
        'baslangic' => $bas,
        'bitis'     => $bit,
        'satirlar'  => $kayitlar,
        'kayitlar'  => $kayitlar,
        'isci_ozet' => array_values($isciOzet),
        'ozet'      => [
            'eksik_kayit_say' => count($kayitlar),
            'etkilenen_isci'  => count($isciOzet),
        ],
    ];
}

// ── Paylaşımlı Sayfa Üst Çubuğu ──────────────────────────────────────────

/**
 * Hızlı geçiş sekmeleri (9 modül).
 *
 * @return array<string,array{etiket:string,href:string}>
 */
function isci_takip_moduller(): array
{
    return [
        'mesai'   => ['etiket' => 'Mesai Girişi',  'href' => 'isci_takip_mesai.php'],
        'ekle'    => ['etiket' => 'İşçi Ekle',     'href' => 'isci_takip_ekle.php'],
        'liste'   => ['etiket' => 'İşçi Listesi',  'href' => 'isci_takip_liste.php'],
        'ucret'   => ['etiket' => 'Ücret Girişi',  'href' => 'isci_takip_ucret.php'],
        'hakedis' => ['etiket' => 'Hakedişler',    'href' => 'isci_takip_hakedis.php'],
        'odeme'   => ['etiket' => 'Ödeme Girişi',  'href' => 'isci_takip_odeme.php'],
        'cari'    => ['etiket' => 'Cari Döküm',    'href' => 'isci_takip_cari.php'],
        'puantaj' => ['etiket' => 'Aylık Puantaj', 'href' => 'isci_takip_puantaj.php'],
        'rapor'   => ['etiket' => 'Raporlar',      'href' => 'isci_takip_rapor.php'],
    ];
}

/**
 * Alt sayfalarda ortak mobil öncelikli üst çubuk (hub dönüş linki + 9 modül çipi + çavuş seçici).
 * Reklam engelleyici çakışması olmaması için sınıf/ID/data-* adlarında reklam sözcüğü kullanılmaz.
 */
function isci_takip_ust_bar(string $aktifSayfa, string $baslik, array $ownerBilgi, string $altBaslik = ''): void
{
    static $stilBasildi = false;
    if (!$stilBasildi) {
        $stilBasildi = true;
        echo '<style>'
            . '.it-ust-bar{margin-bottom:14px}'
            . '.it-ust-sol{display:flex;align-items:center;gap:10px;flex-wrap:wrap;min-width:0}'
            . '.it-ust-baslik h1{margin:0;font-size:1.35rem;line-height:1.2}'
            . '.it-alt-baslik{margin:2px 0 0;font-size:.86rem}'
            . '.it-cavus-form{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0}'
            . '.it-cavus-etiket{font-size:.85rem;font-weight:600;color:var(--muted)}'
            . '.it-cavus-sec{min-height:38px;padding:6px 10px;border:1px solid var(--border-strong);border-radius:var(--radius-sm);background:var(--card);color:var(--text);font-size:.92rem;max-width:100%}'
            . '.it-moduller{flex-wrap:nowrap;overflow-x:auto;-webkit-overflow-scrolling:touch;padding-bottom:4px;margin-bottom:12px}'
            . '.it-moduller .pill{white-space:nowrap;flex:0 0 auto}'
            . '@media(min-width:900px){.it-moduller{flex-wrap:wrap;overflow-x:visible}}'
            . '@media(max-width:767px){.it-cavus-sec{font-size:16px;width:100%}.it-cavus-form{width:100%}}'
            . '</style>';
    }

    $moduller = isci_takip_moduller();
    $tumYetki = !empty($ownerBilgi['tum_yetki']);
    $ownerUid = (int)($ownerBilgi['owner_uid'] ?? 0);
    $ownerIsim = (string)($ownerBilgi['owner_ad'] ?? '');
    $cavuslar = is_array($ownerBilgi['cavuslar'] ?? null) ? $ownerBilgi['cavuslar'] : [];

    echo '<div class="it-ust-bar">';
    echo '<div class="page-head">';
    echo '<div class="it-ust-sol">';
    echo '<a href="isci_takip.php" class="btn btn-sm btn-geri">← İşçi Takip</a>';
    echo '<div class="it-ust-baslik">';
    echo '<h1>' . _it_h($baslik) . '</h1>';
    if ($altBaslik !== '') {
        echo '<p class="muted it-alt-baslik">' . _it_h($altBaslik) . '</p>';
    }
    echo '</div>';
    echo '</div>';

    echo '<div class="page-head-actions">';
    if ($tumYetki) {
        echo '<form method="get" class="it-cavus-form">';
        foreach ($_GET as $k => $v) {
            if (!is_string($k) || !is_scalar($v)) {
                continue;
            }
            if (in_array($k, ['cavus_uid', 'isci_id'], true)) {
                continue;
            }
            echo '<input type="hidden" name="' . _it_h($k) . '" value="' . _it_h((string)$v) . '">';
        }
        echo '<label for="itCavusSec" class="it-cavus-etiket">Çavuş:</label>';
        echo '<select id="itCavusSec" name="cavus_uid" class="it-cavus-sec" onchange="this.form.submit()">';
        foreach ($cavuslar as $c) {
            $cid = (int)($c['id'] ?? 0);
            $cad = (string)($c['ad'] ?? ('ÇAVUŞ #' . $cid));
            $csay = (int)($c['aktif_isci_say'] ?? 0);
            $secili = $cid === $ownerUid ? ' selected' : '';
            echo '<option value="' . $cid . '"' . $secili . '>' . _it_h($cad) . ' (' . $csay . ' işçi)</option>';
        }
        echo '</select>';
        echo '<noscript><button type="submit" class="btn btn-sm btn-ghost">Seç</button></noscript>';
        echo '</form>';
    } elseif ($ownerIsim !== '') {
        echo '<span class="muted">Çavuş: <strong>' . _it_h($ownerIsim) . '</strong></span>';
    }
    echo '</div>';
    echo '</div>';

    if ($aktifSayfa !== 'hub') {
        echo '<nav class="filter-pills it-moduller" aria-label="İşçi Takip modülleri">';
        foreach ($moduller as $slug => $m) {
            $aktif = ($slug === $aktifSayfa)
                || ($m['href'] === $aktifSayfa)
                || (basename((string)parse_url($m['href'], PHP_URL_PATH), '.php') === $aktifSayfa && !str_contains($m['href'], '?'));
            echo '<a href="' . _it_h($m['href']) . '" class="pill' . ($aktif ? ' active' : '') . '">' . _it_h($m['etiket']) . '</a>';
        }
        echo '</nav>';
    }
    echo '</div>';
}
