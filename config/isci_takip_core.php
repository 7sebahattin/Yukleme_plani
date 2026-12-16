<?php
// =========================================================
// config/isci_takip_core.php — İşçi Takip modülü çekirdek iş mantığı
//
// Kapsam:
//   - Kataloglar (medeni durum, eğitim durumu, ödeme tipleri, mesai tipleri)
//   - Yetki kapıları ve çavuş veri izolasyonu (owner_user_id)
//   - Doğrulama & biçimleme (TC Kimlik mod-10/11, telefon, tarih, para/tutar)
//   - İşçi CRUD (Türkçe BÜYÜK HARF, TC gizliliği korunmuş audit)
//   - Mesai kuralları (tam/yarim/cift/fazla) & toplu giriş
//   - Aylık puantaj ızgarası & hücre/toplu güncelleme
//   - Geçerlilik tarihli ücret motoru & hakediş hesaplama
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

// ── İşçi CRUD (it_isciler) ────────────────────────────────────────────────

/**
 * @param array{q?:string,aktif?:string|int} $filtre
 * @return list<array<string,mixed>>
 */
function it_isci_listele(PDO $pdo, int $ownerUid, array $filtre = []): array
{
    if ($ownerUid <= 0) {
        return [];
    }
    $w = ['owner_user_id = ?'];
    $p = [$ownerUid];

    $aktif = (string)($filtre['aktif'] ?? 'tumu');
    if ($aktif === '1') {
        $w[] = 'aktif = 1';
    } elseif ($aktif === '0') {
        $w[] = 'aktif = 0';
    }

    $q = trim((string)($filtre['q'] ?? ''));
    if ($q !== '') {
        $w[] = tr_arama_like(['ad_soyad', 'tc', 'telefon', 'aciklama'], $q, $p);
    }

    $sql = 'SELECT * FROM it_isciler WHERE ' . implode(' AND ', $w) . ' ORDER BY aktif DESC, ad_soyad ASC, id ASC';
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['owner_user_id'] = (int)$r['owner_user_id'];
        $r['aktif'] = (int)$r['aktif'];
    }
    unset($r);
    return $rows;
}

function it_isci_getir(PDO $pdo, int $ownerUid, int $isciId): ?array
{
    if ($ownerUid <= 0 || $isciId <= 0) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM it_isciler WHERE id = ? AND owner_user_id = ? LIMIT 1');
    $st->execute([$isciId, $ownerUid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    $r['id'] = (int)$r['id'];
    $r['owner_user_id'] = (int)$r['owner_user_id'];
    $r['aktif'] = (int)$r['aktif'];
    return $r;
}

/**
 * İşçi kartı ekler (id=0) veya günceller (id>0).
 * Tüm metinler Türkçe BÜYÜK HARF ile kaydedilir; audit'e tam TC yazılmaz.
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

    $tc = it_tc_temizle((string)($veri['tc'] ?? ''));
    $adSoyad = (string)($veri['ad_soyad'] ?? '');
    $telHam = (string)($veri['telefon'] ?? '');
    $medeni = (string)($veri['medeni_durum'] ?? '');
    $egitim = (string)($veri['egitim_durum'] ?? '');
    $aciklama = (string)($veri['aciklama'] ?? '');
    $depo = trim((string)($veri['depo'] ?? ($eski['depo'] ?? _it_aktif_depo())));
    if (mb_strlen($depo, 'UTF-8') > 120) {
        $depo = mb_substr($depo, 0, 120, 'UTF-8');
    }

    $alanlar = [];
    $tcHata = it_tc_dogrula($tc);
    if ($tcHata !== null) {
        $alanlar['tc'] = $tcHata;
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
        ? (((string)$veri['aktif'] === '0' || $veri['aktif'] === 0 || $veri['aktif'] === false) ? 0 : 1)
        : ($eski !== null ? (int)$eski['aktif'] : 1);

    $dup = $pdo->prepare('SELECT id FROM it_isciler WHERE owner_user_id = ? AND tc = ? AND id <> ? LIMIT 1');
    $dup->execute([$ownerUid, $tc, $id]);
    if ($dup->fetchColumn()) {
        return [
            'ok'      => false,
            'hata'    => 'Bu TC Kimlik Numarası ile kayıtlı bir işçi zaten mevcut.',
            'alanlar' => ['tc' => 'Bu TC Kimlik Numarası zaten kayıtlı.'],
        ];
    }

    $simdi = date('Y-m-d H:i:s');
    $actorDb = $actorUid > 0 ? $actorUid : null;

    try {
        if ($id === 0) {
            $st = $pdo->prepare(
                'INSERT INTO it_isciler '
                . '(owner_user_id, tc, ad_soyad, telefon, medeni_durum, egitim_durum, aciklama, depo, aktif, created_by, updated_by, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $ownerUid, $tc, $adSoyad, $telefon, $medeni, $egitim,
                $aciklamaDb, $depo, $aktif, $actorDb, $actorDb, $simdi, $simdi,
            ]);
            $yeniId = (int)$pdo->lastInsertId();
            _it_audit('create', 'isci_takip_isci', $yeniId, null, [
                'owner_user_id' => $ownerUid,
                'tc_var'        => 1,
                'tc_son4'       => substr($tc, -4),
                'medeni_durum'  => $medeni,
                'egitim_durum'  => $egitim,
                'aktif'         => $aktif,
            ], $actorUid);
            return ['ok' => true, 'hata' => null, 'id' => $yeniId, 'isci' => it_isci_getir($pdo, $ownerUid, $yeniId)];
        }

        $st = $pdo->prepare(
            'UPDATE it_isciler '
            . 'SET tc = ?, ad_soyad = ?, telefon = ?, medeni_durum = ?, egitim_durum = ?, aciklama = ?, depo = ?, aktif = ?, updated_by = ?, updated_at = ? '
            . 'WHERE id = ? AND owner_user_id = ?'
        );
        $st->execute([
            $tc, $adSoyad, $telefon, $medeni, $egitim, $aciklamaDb,
            $depo, $aktif, $actorDb, $simdi, $id, $ownerUid,
        ]);
        _it_audit('update', 'isci_takip_isci', $id, [
            'owner_user_id' => $ownerUid,
            'tc_son4'       => substr((string)$eski['tc'], -4),
            'medeni_durum'  => (string)$eski['medeni_durum'],
            'egitim_durum'  => (string)$eski['egitim_durum'],
            'aktif'         => (int)$eski['aktif'],
        ], [
            'owner_user_id' => $ownerUid,
            'tc_son4'       => substr($tc, -4),
            'medeni_durum'  => $medeni,
            'egitim_durum'  => $egitim,
            'aktif'         => $aktif,
        ], $actorUid);
        return ['ok' => true, 'hata' => null, 'id' => $id, 'isci' => it_isci_getir($pdo, $ownerUid, $id)];
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            return [
                'ok'      => false,
                'hata'    => 'Bu TC Kimlik Numarası ile kayıtlı bir işçi zaten mevcut.',
                'alanlar' => ['tc' => 'Bu TC Kimlik Numarası zaten kayıtlı.'],
            ];
        }
        error_log('[it_isci_kaydet] ' . $e->getMessage());
        return ['ok' => false, 'hata' => 'İşçi kaydedilirken bir veritabanı hatası oluştu.'];
    }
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
 * @param list<int|string> $isciIds
 * @return array{ok:bool,hata:?string,tarih?:string,tip?:string,eklenen:list<array<string,mixed>>,engellenen:list<array{isci_id:int,ad_soyad:string,neden:string}>}
 */
function it_mesai_toplu_ekle(PDO $pdo, int $ownerUid, int $actorUid, string $tarih, string $tip, array $isciIds, int $fazlaSaat = 0): array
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

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $actorDb, $tarih, $tip, $idler, $fazlaSaat, $depo, $simdi): array {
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

            $yeniGunTipi = $tip === 'fazla' ? (string)($mevcut['gun_tipi'] ?? '') : $tip;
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
            ];
        }

        if ($eklenen !== []) {
            _it_audit('create', 'isci_takip_mesai', null, null, [
                'owner_user_id'  => $ownerUid,
                'tarih'          => $tarih,
                'tip'            => $tip,
                'fazla_saat'     => $tip === 'fazla' ? $fazlaSaat : 0,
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
 * Geçerlilik tarihli ücret tanımı ekler (tümüne veya seçili işçilere).
 *
 * @return array{ok:bool,hata:?string,eklenen_say?:int,ids?:list<int>}
 */
function it_ucret_kaydet(PDO $pdo, int $ownerUid, int $actorUid, array $veri): array
{
    if ($ownerUid <= 0) {
        return ['ok' => false, 'hata' => 'Geçersiz çavuş kapsamı.'];
    }

    $veri = tr_buyuk_alanlar($veri, ['aciklama']);

    $tumune = filter_var($veri['tumune'] ?? false, FILTER_VALIDATE_BOOLEAN);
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

    $hedefIdler = [];
    if ($tumune) {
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
            return ['ok' => false, 'hata' => 'İşçi seçin veya "Tümüne Uygula" seçeneğini işaretleyin.'];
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

    return db_tx($pdo, static function (PDO $pdo) use ($ownerUid, $actorUid, $actorDb, $tumune, $hedefIdler, $tarih, $tam, $yarim, $fazla, $aciklamaDb, $simdi): array {
        $ins = $pdo->prepare(
            'INSERT INTO it_ucretler '
            . '(owner_user_id, isci_id, gecerlilik_tarihi, tam_ucret, yarim_ucret, fazla_saat_ucret, aciklama, created_by, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ids = [];
        foreach ($hedefIdler as $hid) {
            $ins->execute([
                $ownerUid,
                $hid,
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
            'tumune'            => $tumune ? 1 : 0,
            'isci_say'          => $tumune ? 0 : count($ids),
            'gecerlilik_tarihi' => $tarih,
            'tam_ucret'         => $tam,
            'yarim_ucret'       => $yarim,
            'fazla_saat_ucret'  => $fazla,
        ], $actorUid);

        return ['ok' => true, 'hata' => null, 'eklenen_say' => count($ids), 'ids' => $ids];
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
        'SELECT u.*, i.ad_soyad AS isci_ad_soyad, i.aktif AS isci_aktif '
        . 'FROM it_ucretler u '
        . 'LEFT JOIN it_isciler i ON i.id = u.isci_id AND i.owner_user_id = u.owner_user_id '
        . 'WHERE u.owner_user_id = ? '
        . 'ORDER BY u.gecerlilik_tarihi DESC, u.id DESC'
    );
    $st->execute([$ownerUid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['owner_user_id'] = (int)$r['owner_user_id'];
        $r['isci_id'] = $r['isci_id'] !== null ? (int)$r['isci_id'] : null;
        $r['gecerlilik_tarihi'] = substr((string)$r['gecerlilik_tarihi'], 0, 10);
        $r['tam_ucret'] = round((float)$r['tam_ucret'], 2);
        $r['yarim_ucret'] = round((float)$r['yarim_ucret'], 2);
        $r['fazla_saat_ucret'] = round((float)$r['fazla_saat_ucret'], 2);
        $r['hedef_ad'] = $r['isci_id'] === null
            ? 'TÜM İŞÇİLER'
            : (string)($r['isci_ad_soyad'] ?? ('İŞÇİ #' . $r['isci_id']));
    }
    unset($r);
    return $rows;
}

/**
 * Verilen işçi ve tarih için geçerli ücret tanımını çözer:
 *   1. gecerlilik_tarihi <= $tarih ve (isci_id IS NULL veya isci_id = $isciId)
 *   2. Daha büyük gecerlilik_tarihi kazanır.
 *   3. Aynı gecerlilik_tarihi'nde işçiye özel (isci_id != null), genel (null) olanı yener.
 *   4. Aynı tarih ve özgüllükte daha yüksek id kazanır.
 */
function it_ucret_coz(array $tumUcretler, int $isciId, string $tarih): ?array
{
    if ($isciId <= 0 || $tarih === '') {
        return null;
    }
    $best = null;
    $bestTarih = '';
    $bestOzel = -1;
    $bestId = -1;

    foreach ($tumUcretler as $r) {
        $rIsci = ($r['isci_id'] === null || $r['isci_id'] === '') ? null : (int)$r['isci_id'];
        if ($rIsci !== null && $rIsci !== $isciId) {
            continue;
        }
        $rTarih = substr((string)($r['gecerlilik_tarihi'] ?? ''), 0, 10);
        if ($rTarih === '' || $rTarih > $tarih) {
            continue;
        }
        $rOzel = $rIsci !== null ? 1 : 0;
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
            'tc'                 => (string)$w['tc'],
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

        $ucret = it_ucret_coz($tumUcretler, $iid, $t);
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
 * @param array{isci_id?:int|string,baslangic?:?string,bitis?:?string,odeme_tipi?:string,durum?:string,q?:string} $filtre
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
        $w[] = tr_arama_like(['i.ad_soyad', 'o.aciklama', 'o.iptal_nedeni'], $q, $p);
    }

    $sql = 'SELECT o.*, i.ad_soyad AS isci_ad_soyad, i.tc AS isci_tc '
         . 'FROM it_odemeler o '
         . 'LEFT JOIN it_isciler i ON i.id = o.isci_id AND i.owner_user_id = o.owner_user_id '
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
        $ucret = it_ucret_coz($tumUcretler, $isciId, $t);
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
function it_puantaj_aylik(PDO $pdo, int $ownerUid, string $ay, string $q = '', bool $pasifDahil = false): array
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

    $isciler = it_isci_listele($pdo, $ownerUid, [
        'q'     => $q,
        'aktif' => $pasifDahil ? 'tumu' : '1',
    ]);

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

            $ucret = it_ucret_coz($tumUcretler, $iid, $t);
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
            'id'       => $iid,
            'ad_soyad' => (string)$w['ad_soyad'],
            'tc'       => (string)$w['tc'],
            'telefon'  => (string)$w['telefon'],
            'aktif'    => (int)$w['aktif'],
            'hucre'    => $hucre,
            'ozet'     => $ozet,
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
            $ucret = it_ucret_coz($tumUcretler, $iid, $tarih);
            $tutar = it_mesai_tutar($m, $ucret);
            $kayitlar[] = [
                'isci_id'     => $iid,
                'ad_soyad'    => (string)$w['ad_soyad'],
                'tc'          => (string)$w['tc'],
                'tarih'       => $tarih,
                'gun_tipi'    => (string)$m['gun_tipi'],
                'fazla_saat'  => (int)$m['fazla_saat'],
                'kod'         => (string)$m['kod'],
                'gun_tutar'   => $tutar['gun_tutar'],
                'fazla_tutar' => $tutar['fazla_tutar'],
                'toplam'      => $tutar['toplam'],
                'ucret_eksik' => $tutar['ucret_eksik'],
                'notlar'      => (string)($m['notlar'] ?? ''),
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

        $isciSet = [];
        foreach ($hakedis['isciler'] as $w) {
            $isciSet[(int)$w['isci_id']] = true;
        }
        if ($isciSet !== [] && $ownerUid > 0) {
            $st = $pdo->prepare('SELECT * FROM it_mesailer WHERE owner_user_id = ? AND tarih >= ? AND tarih <= ? ORDER BY tarih ASC');
            $st->execute([$ownerUid, $bas, $bit]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $iid = (int)$m['isci_id'];
                if (!isset($isciSet[$iid])) {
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
                $tutar = it_mesai_tutar($m, it_ucret_coz($tumUcretler, $iid, $tStr));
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
            if (it_ucret_coz($tumUcretler, $iid, $t) !== null) {
                continue;
            }
            $kod = it_mesai_kod_olustur($g, $f);
            $kayitlar[] = [
                'tarih'      => $t,
                'isci_id'    => $iid,
                'ad_soyad'   => (string)$isciler[$iid]['ad_soyad'],
                'tc'         => (string)$isciler[$iid]['tc'],
                'gun_tipi'   => $g,
                'fazla_saat' => $f,
                'kod'        => $kod,
            ];
            if (!isset($isciOzet[$iid])) {
                $isciOzet[$iid] = [
                    'isci_id'       => $iid,
                    'ad_soyad'      => (string)$isciler[$iid]['ad_soyad'],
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
