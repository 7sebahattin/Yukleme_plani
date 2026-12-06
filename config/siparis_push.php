<?php
// =========================================================
// config/siparis_push.php — OGL Siparişler 🔔 Chrome (Web Push) bildirimleri (v634; include-only, çıktı basmaz)
//
// Akış: mail taraması 🔔 akışına (siparis_bildirimler) olay yazar → cron (siparis_push_cron) yeni olay görünce abone
// tarayıcılara YÜKSÜZ (içeriksiz) bir "uyandırma" itmesi yollar → tarayıcının Service Worker'ı (sw.js 'push') oturum
// çereziyle siparis_push.php?olaylar=1'den KULLANICIYA GÖRÜNEN olayları çeker ve Chrome bildirimi gösterir.
// Ek program / sunucu / kütüphane YOK: itme servisi tarayıcının kendisininkidir (Chrome = Google FCM, ücretsiz); PHP yalnız
// VAPID (ES256 JWT, openssl) imzalı boş bir POST atar. İçerik şifreleme (RFC 8291) gerekmez çünkü gövde boştur.
//
// Değişmezler (değiştirmeden önce oku):
//  • ŞEMA YOK: hks_kv `siparis_push_vapid` (anahtar çifti + site kökeni), `siparis_push_abonelik` (≤ 100 abonelik),
//    `siparis_push_durum` (son itilen olay seq). Abonelik kaydında yalnız uç adresi + uid + görünürlük bayrakları.
//  • İtme gövdesi BOŞ: kişisel/ticari veri itme servisine (Google) GİTMEZ; içerik yalnız oturumlu istekle siteden alınır.
//  • Uç adresi YALNIZ bilinen itme servislerine (siparis_push_uc_gecerli): sunucu keyfi adrese istek atmaz (SSRF).
//  • Kapı: siparis_push_kapi() = OGL okuma + içerik anahtarı ui.siparis.push_bildirim (VARSAYILAN KAPALI; yönetici açık).
//  • 404/410 dönen abonelik silinir; ilk çalıştırmada geçmiş olaylar için itme YAPILMAZ (seq bugüne ayarlanır).
// =========================================================
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/ortam.php';   // test ortamı kapısı (v504)
require_once __DIR__ . '/siparis_mail.php';   // siparis_mail_kv_* + siparis_bildirim_*

const SIPARIS_PUSH_KV_VAPID = 'siparis_push_vapid';
const SIPARIS_PUSH_KV_ABONE = 'siparis_push_abonelik';
const SIPARIS_PUSH_KV_DURUM = 'siparis_push_durum';
const SIPARIS_PUSH_MAX_ABONE = 100;
const SIPARIS_PUSH_TTL = 86400;            // itme servisi tarayıcı kapalıyken en çok 1 gün saklar

/** Kapı: OGL Siparişler okuma + "Chrome bildirimleri" içerik anahtarı (yönetici her zaman). Sayfa düğmesi + uç AYNI kapı. */
function siparis_push_kapi(): bool
{
    if (!function_exists('icerik_can') || !icerik_can('siparis.push_bildirim')) return false;
    if (function_exists('is_admin') && is_admin()) return true;
    return function_exists('role_ogl_can') && role_ogl_can('', 'read');
}

/** base64url (dolgusuz). */
function siparis_push_b64u(string $b): string
{
    return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
}

function siparis_push_b64u_coz(string $s): string
{
    return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
}

/**
 * VAPID anahtar çifti (P-256). Yoksa ve $olustur ise üretip hks_kv'ye yazar.
 * @return array{pem:string,pub:string,koken:string}|null  pub = ham 65 baytlık noktanın base64url'si (applicationServerKey)
 */
function siparis_push_vapid(PDO $pdo, bool $olustur = false): ?array
{
    $v = siparis_mail_kv_oku($pdo, SIPARIS_PUSH_KV_VAPID);
    if (is_array($v) && is_string($v['pem'] ?? null) && is_string($v['pub'] ?? null) && $v['pem'] !== '') {
        return ['pem' => $v['pem'], 'pub' => $v['pub'], 'koken' => (string)($v['koken'] ?? '')];
    }
    if (!$olustur || !function_exists('openssl_pkey_new')) return null;
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if ($k === false || !openssl_pkey_export($k, $pem)) return null;
    $d = openssl_pkey_get_details($k);
    $x = str_pad((string)($d['ec']['x'] ?? ''), 32, "\0", STR_PAD_LEFT);
    $y = str_pad((string)($d['ec']['y'] ?? ''), 32, "\0", STR_PAD_LEFT);
    $v = ['pem' => (string)$pem, 'pub' => siparis_push_b64u("\x04" . $x . $y), 'koken' => ''];
    return siparis_mail_kv_yaz($pdo, SIPARIS_PUSH_KV_VAPID, $v) ? $v : null;
}

/** Site kökenini (https://alan.adi) VAPID kaydına yazar — cron'da istek yok, JWT `sub` alanı için gerekir. */
function siparis_push_koken_yaz(PDO $pdo, string $koken): void
{
    if (!preg_match('~^https://[a-z0-9.-]+(:\d+)?$~i', $koken)) return;
    $v = siparis_push_vapid($pdo);
    if ($v !== null && $v['koken'] !== $koken) siparis_mail_kv_yaz($pdo, SIPARIS_PUSH_KV_VAPID, ['pem' => $v['pem'], 'pub' => $v['pub'], 'koken' => $koken]);
}

/** Uç adresi yalnız bilinen itme servisleri (https, makul uzunluk). SSRF koruması. */
function siparis_push_uc_gecerli(string $uc): bool
{
    if (strlen($uc) > 1000 || !preg_match('~^https://([a-z0-9.-]+)(/[^\s]*)?$~i', $uc, $m)) return false;
    $host = strtolower($m[1]);
    foreach (['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'] as $h) if ($host === $h) return true;
    return (bool)preg_match('~(^|\.)notify\.windows\.com$|(^|\.)push\.apple\.com$~', $host);
}

/** @return list<array{id:string,uid:int,uc:string,odeme:bool,depo:string,t:int}> */
function siparis_push_aboneler(PDO $pdo): array
{
    $j = siparis_mail_kv_oku($pdo, SIPARIS_PUSH_KV_ABONE);
    $out = [];
    foreach ((array)($j['liste'] ?? []) as $a) {
        if (!is_array($a) || !siparis_push_uc_gecerli((string)($a['uc'] ?? ''))) continue;
        $out[] = ['id' => (string)($a['id'] ?? ''), 'uid' => (int)($a['uid'] ?? 0), 'uc' => (string)$a['uc'], 'odeme' => !empty($a['odeme']),
                  'depo' => (string)($a['depo'] ?? ''), 't' => (int)($a['t'] ?? 0)];
    }
    return $out;
}

function siparis_push_abone_id(string $uc): string
{
    return substr(hash('sha256', $uc), 0, 16);
}

/**
 * Aboneliği kaydeder/günceller (aynı uç = aynı kayıt; başka kullanıcıdan devralınabilir — tarayıcı artık onun).
 * `degisti` = yeni kayıt ya da uid/ödeme/depo değişti (yalnız o zaman audit yazılır; tarayıcının günlük yenilemesi yazmaz).
 * @return array{ok:bool,hata?:string,degisti?:bool}
 */
function siparis_push_abone_ekle(PDO $pdo, int $uid, string $uc, bool $odemeGor, string $depo, int $ts): array
{
    if (!siparis_push_uc_gecerli($uc)) return ['ok' => false, 'hata' => 'Tarayıcının bildirim adresi tanınmadı.'];
    $id = siparis_push_abone_id($uc);
    $eski = null;
    foreach (siparis_push_aboneler($pdo) as $a) if ($a['id'] === $id) $eski = $a;
    $degisti = $eski === null || (int)$eski['uid'] !== $uid || (bool)$eski['odeme'] !== $odemeGor || (string)$eski['depo'] !== $depo;
    $liste = array_values(array_filter(siparis_push_aboneler($pdo), static fn(array $a): bool => $a['id'] !== $id));
    $liste[] = ['id' => $id, 'uid' => $uid, 'uc' => $uc, 'odeme' => $odemeGor, 'depo' => $depo, 't' => $ts];
    if (count($liste) > SIPARIS_PUSH_MAX_ABONE) $liste = array_slice($liste, -SIPARIS_PUSH_MAX_ABONE);
    return siparis_mail_kv_yaz($pdo, SIPARIS_PUSH_KV_ABONE, ['liste' => $liste]) ? ['ok' => true, 'degisti' => $degisti] : ['ok' => false, 'hata' => 'Abonelik kaydedilemedi (hks_kv).'];
}

/** Aboneliği siler. $uid verilirse yalnız o kullanıcının kaydı silinir. */
function siparis_push_abone_sil(PDO $pdo, string $uc, ?int $uid = null): bool
{
    $id = siparis_push_abone_id($uc);
    $once = siparis_push_aboneler($pdo);
    $liste = array_values(array_filter($once, static fn(array $a): bool => !($a['id'] === $id && ($uid === null || $a['uid'] === $uid))));
    if (count($liste) === count($once)) return false;
    return siparis_mail_kv_yaz($pdo, SIPARIS_PUSH_KV_ABONE, ['liste' => $liste]);
}

/** DER (openssl_sign çıktısı) ECDSA imzası → JWS ham R||S (64 bayt). */
function siparis_push_der_ham(string $der): ?string
{
    $o = 0;
    $oku = static function () use ($der, &$o): ?string {
        if (($der[$o] ?? '') !== "\x02") return null;
        $n = ord($der[$o + 1] ?? "\0");
        $v = substr($der, $o + 2, $n);
        $o += 2 + $n;
        return str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
    };
    if (($der[0] ?? '') !== "\x30") return null;
    $o = ord($der[1] ?? "\0") & 0x80 ? 2 + (ord($der[1]) & 0x7f) : 2;
    $r = $oku(); $s = $oku();
    return ($r !== null && $s !== null && strlen($r) === 32 && strlen($s) === 32) ? $r . $s : null;
}

/** VAPID JWT (ES256): aud = uç adresinin kökeni, exp = +12 sa, sub = site kökeni. */
function siparis_push_jwt(array $vapid, string $uc, int $ts): ?string
{
    if (!preg_match('~^(https://[^/]+)~i', $uc, $m)) return null;
    $bas = siparis_push_b64u((string)json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $sub = $vapid['koken'] !== '' ? $vapid['koken'] : 'https://localhost';
    $yuk = siparis_push_b64u((string)json_encode(['aud' => $m[1], 'exp' => $ts + 43200, 'sub' => $sub], JSON_UNESCAPED_SLASHES));
    $k = openssl_pkey_get_private($vapid['pem']);
    if ($k === false || !openssl_sign($bas . '.' . $yuk, $der, $k, OPENSSL_ALGO_SHA256)) return null;
    $ham = siparis_push_der_ham((string)$der);
    return $ham === null ? null : $bas . '.' . $yuk . '.' . siparis_push_b64u($ham);
}

/**
 * Tek aboneye yüksüz itme. $http: callable(string $url, list<string> $basliklar): int (HTTP kodu; 0 = ağ hatası) — test kancası.
 * @return int HTTP kodu
 */
function siparis_push_gonder(array $vapid, string $uc, int $ts, ?callable $http = null): int
{
    $jwt = siparis_push_jwt($vapid, $uc, $ts);
    if ($jwt === null) return 0;
    $basliklar = ['TTL: ' . SIPARIS_PUSH_TTL, 'Urgency: high', 'Content-Length: 0', 'Authorization: vapid t=' . $jwt . ', k=' . $vapid['pub']];
    if ($http !== null) return (int)$http($uc, $basliklar);
    if (app_dis_gonderim_kapali()) return 0;   // test ortamı: bildirim ağa çıkmaz
    if (!function_exists('curl_init')) return 0;
    $c = curl_init($uc);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_HTTPHEADER => $basliklar, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
    curl_exec($c);
    $kod = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return $kod;
}

/** Olay bu aboneye görünür mü (abone olurkenki bayraklarla; asıl süzgeç olayları çeken uçtadır). */
function siparis_push_olay_uygun(array $olay, array $abone): bool
{
    if ((string)($olay['tur'] ?? '') === 'odeme') return $abone['odeme'];
    return siparis_bildirim_depo_uygun((string)($olay['depo'] ?? ''), $abone['depo']);
}

/**
 * Cron: 🔔 akışında son itmeden sonra yeni olay varsa ilgili abonelere itme yollar.
 * $opt: simdi (int ts), http (test kancası)
 * @return list<string> cron satırları
 */
function siparis_push_cron(PDO $pdo, array $opt = []): array
{
    $ts = (int)($opt['simdi'] ?? time());
    try {
        $akis = siparis_mail_kv_oku($pdo, SIPARIS_BILDIRIM_KV) ?? [];
    } catch (Throwable $e) {
        return [];
    }
    $seq = (int)($akis['seq'] ?? 0);
    $durum = siparis_mail_kv_oku($pdo, SIPARIS_PUSH_KV_DURUM);
    if ($durum === null) {   // ilk çalıştırma: geçmiş olaylar için itme yok
        siparis_mail_kv_yaz($pdo, SIPARIS_PUSH_KV_DURUM, ['seq' => $seq, 'zaman' => $ts]);
        return [];
    }
    $son = (int)($durum['seq'] ?? 0);
    if ($seq <= $son) return [];
    $yeni = array_values(array_filter((array)($akis['liste'] ?? []), static fn($b): bool => is_array($b) && (int)($b['id'] ?? 0) > $son));
    $aboneler = siparis_push_aboneler($pdo);
    $vapid = siparis_push_vapid($pdo);
    $gonderilen = 0; $silinen = []; $hata = 0;
    if ($aboneler && $vapid !== null) {
        foreach ($aboneler as $a) {
            $uygun = false;
            foreach ($yeni as $o) if (siparis_push_olay_uygun($o, $a)) { $uygun = true; break; }
            if (!$uygun) continue;
            $kod = siparis_push_gonder($vapid, $a['uc'], $ts, $opt['http'] ?? null);
            if ($kod >= 200 && $kod < 300) $gonderilen++;
            elseif ($kod === 404 || $kod === 410) $silinen[] = $a['uc'];
            else $hata++;
        }
        foreach ($silinen as $uc) siparis_push_abone_sil($pdo, $uc);
    }
    siparis_mail_kv_yaz($pdo, SIPARIS_PUSH_KV_DURUM, ['seq' => $seq, 'zaman' => $ts, 'gonderilen' => $gonderilen, 'hata' => $hata]);
    if (!$aboneler) return [];
    return [($hata > 0 ? 'FAIL' : 'OK') . ' siparis-push: ' . count($yeni) . ' yeni olay · ' . $gonderilen . ' tarayıcıya bildirim'
        . ($silinen ? ' · ' . count($silinen) . ' geçersiz abonelik silindi' : '') . ($hata > 0 ? ' · ' . $hata . ' gönderilemedi' : '')];
}

/**
 * Service Worker'ın çektiği olaylar: bu kullanıcıya görünen, id > $son olan en çok 5 olay (en yeni önce).
 * $son = 0 (cihazda kayıt yok) → yalnız son 30 dakikanın olayları (eski olaylar bildirim olarak çıkmaz).
 * @return array{olaylar:list<array>,en_son:int}
 */
function siparis_push_olaylar(PDO $pdo, string $aktifDepo, bool $odemeGor, int $son, int $ts): array
{
    $liste = siparis_bildirim_liste($pdo, $aktifDepo, $odemeGor, 100);
    $enSon = $liste ? (int)$liste[0]['id'] : $son;
    $sinir = $ts - 1800;
    $out = [];
    foreach ($liste as $b) {
        if ($son > 0 ? (int)$b['id'] <= $son : ((strtotime((string)$b['t']) ?: 0) < $sinir)) continue;
        $out[] = $b;
        if (count($out) >= 5) break;
    }
    return ['olaylar' => $out, 'en_son' => max($enSon, $son)];
}
