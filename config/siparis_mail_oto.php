<?php
// =========================================================
// config/siparis_mail_oto.php — OTOMATİK (cron) mail taraması (v634; include-only, çıktı basmaz)
//
// Mail Merkezi senkronu (scripts/mail_sync_cron.php) her çalıştığında hemen ardından çağrılır: ayarlı posta kutularına GELEN
// HER MAİL — gönderici listesine BAKILMADAN — PDF içeriğinden taranır; OGL belgesi (PO / Loading List / Price Confirmation /
// ödeme avizosu / debit note) çıkarsa düğmeyle alınmışçasına içe aktarılır ve 🔔 akışına (+ Chrome bildirimi) yazılır.
// Böylece OGL'nin listede olmayan bir adresten attığı belge de kaçmaz (sahip isteği: "adresleri çoğu zaman bilemiyorum").
//
// Değişmezler (değiştirmeden önce oku):
//  • İKİNCİ YOL YOK: plan siparis_mail_plan_kur(), ek siparis_mail_ek_isle() (→ siparis_dosya_yukle_isle / avizo / debit), defter
//    audit 'siparis_mail_ek' — düğme taramasıyla AYNI. Defterde son kararı olan ek bir daha indirilmez (iki yol birbirini görür).
//  • Gönderici serbest AMA para yazan belge değil: ödeme avizosu / debit note YALNIZ Ödeme gönderen listesindeki adresten
//    işlenir; değilse defter 'adres_onay' + ❓ bildirim (Sipariş ayarları › Keşfedilen adresler'den tek tıkla onaylanır,
//    sonraki taramada işlenir). PO/LL/PC listede olmayan adresten de alınır ve bildirimde "yeni adresten" diye işaretlenir.
//  • Oturum yok: içe aktarma yolu siparis_sistem_baglami() ile açılır (yalnız CLI + web isteği yok; try/finally ile kapanır);
//    kullanıcı id = 0 (SIPARIS_MAIL_OTO_UID, "otomatik"). Depo = siparis_mail_oto_depo().
//  • Yük sınırı: çalıştırma başına ≤ SIPARIS_MAIL_OTO_TOPLAM_EK ek / ≤ SIPARIS_MAIL_OTO_TOPLAM_SN sn; kilit parça parça alınır
//    (düğmeyle sorgu arada çalışabilsin). Yeni mailler (≤ 2 gün) önce, birikmiş geçmiş sonra. Aynı ek 3 kez geçici hata verirse
//    otomatik tarama onu bırakır (düğme yine dener). Kullanıcının düğme taraması sürerken bu çalıştırma ATLANIR.
//  • Kişisel veri yok: durum kaydında yalnız sayılar; gönderen adresi YAZILMAZ.
// =========================================================
declare(strict_types=1);
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/siparis_mail.php';

const SIPARIS_MAIL_OTO_UID = 0;             // otomatik taramanın kullanıcı kimliği (audit / created_by)
const SIPARIS_MAIL_OTO_KV = 'siparis_mail_oto_durum';
const SIPARIS_MAIL_OTO_MAX_MAIL = 3000;     // pencere içindeki en yeni N aday mail
const SIPARIS_MAIL_OTO_PARCA_EK = 6;        // tek kilit tutuşunda en çok ek
const SIPARIS_MAIL_OTO_PARCA_SN = 20;       // tek kilit tutuşunun süre bütçesi
const SIPARIS_MAIL_OTO_TOPLAM_EK = 24;      // çalıştırma başına en çok indirilecek ek
const SIPARIS_MAIL_OTO_TOPLAM_SN = 100;     // çalıştırma başına süre bütçesi
const SIPARIS_MAIL_OTO_MAX_DENEME = 3;      // aynı ek bu kadar geçici hatadan sonra otomatik taramada bırakılır
const SIPARIS_MAIL_OTO_YENI_SN = 172800;    // bu kadar yeni mail (2 gün) birikmiş geçmişten ÖNCE işlenir

/** Otomatik taramanın beklediği belge türleri (ödeme tablosu kurulu değilse avizo/debit 'baska_tur' kalır, düğme sonra alır). */
function siparis_mail_oto_beklenen(PDO $pdo): array
{
    $b = ['po', 'pc', 'll'];
    if (function_exists('siparis_odeme_hazir') && siparis_odeme_hazir($pdo)) $b[] = 'odeme';
    return $b;
}

/**
 * Otomatik taramanın sevkiyat/belge deposu: (1) tek aktif depo varsa o (bugünkü durum: Merkez), (2) yoksa en son düğme
 * taramasının deposu, (3) hiçbiri yoksa '' (atanmamış = her depoda görünür). İleride çok depo olunca ayarlanabilir yapılacak.
 */
function siparis_mail_oto_depo(PDO $pdo): string
{
    try {
        if (function_exists('depo_gecis_aktif') && function_exists('depo_aktif_adlar') && depo_gecis_aktif($pdo)) {
            $adlar = array_values(array_filter(array_map('strval', depo_aktif_adlar($pdo)), static fn(string $d): bool => trim($d) !== ''));
        } else {
            $st = $pdo->query("SELECT name FROM material_definitions WHERE type = 'depo' AND is_active = 1");
            $adlar = array_values(array_filter(array_map('strval', $st ? $st->fetchAll(PDO::FETCH_COLUMN) : []), static fn(string $d): bool => trim($d) !== ''));
        }
        if (count($adlar) === 1) return $adlar[0];
    } catch (Throwable $e) { /* depo tablosu yok → son taramaya düş */ }
    $enYeni = null;
    foreach (array_keys(siparis_mail_turleri()) as $t) {
        $s = siparis_mail_son($pdo, $t);
        if ($s !== null && ($enYeni === null || (int)($s['bitis'] ?? 0) > (int)($enYeni['bitis'] ?? 0))) $enYeni = $s;
    }
    return $enYeni !== null ? (string)($enYeni['depo'] ?? '') : '';
}

/** Ayarlı VE aktif posta kutuları (ayar sırası korunur). Kullanıcı ataması aranmaz (sistem taraması). @return list<int> */
function siparis_mail_oto_hesaplar(PDO $pdo, array $ayar): array
{
    $aktif = array_column(siparis_mail_hesaplar($pdo), 'id');
    return array_values(array_filter(array_map('intval', (array)$ayar['hesaplar']), static fn(int $i): bool => in_array($i, $aktif, true)));
}

/** Ayardaki TÜM gönderen adresleri (tekil, küçük harf). @return list<string> */
function siparis_mail_oto_bilinen(array $ayar): array
{
    $l = [];
    foreach ((array)($ayar['gonderen'] ?? []) as $liste) foreach ((array)$liste as $a) $l[strtolower(trim((string)$a))] = true;
    unset($l['']);
    return array_keys($l);
}

/** Son çalıştırma durumu (siparisler.php / ayarlar kartı). */
function siparis_mail_oto_durum(PDO $pdo): ?array
{
    return siparis_mail_kv_oku($pdo, SIPARIS_MAIL_OTO_KV);
}

/**
 * Otomatik taramayı çalıştırır (cron). Çıktı basmaz.
 * $opt: simdi ('Y-m-d H:i:s'), istemci (mail_ek_hazirla test kancası), saat (callable(): float), toplam_ek, toplam_sn
 * @return array{ok:bool,durum:string,mesaj:string,sayac:array,kalan:int,bildirim:int}
 */
function siparis_mail_oto_calistir(PDO $pdo, array $opt = []): array
{
    $simdi = (string)($opt['simdi'] ?? date('Y-m-d H:i:s'));
    $ts = strtotime($simdi) ?: time();
    $saat = isset($opt['saat']) && is_callable($opt['saat']) ? $opt['saat'] : static fn(): float => microtime(true);
    $sayac = siparis_mail_sayac_bos();
    $sonuc = static function (bool $ok, string $durum, string $mesaj, int $kalan = 0, int $bildirim = 0) use (&$sayac): array {
        return ['ok' => $ok, 'durum' => $durum, 'mesaj' => $mesaj, 'sayac' => $sayac, 'kalan' => $kalan, 'bildirim' => $bildirim];
    };

    if (!siparis_mail_hazir($pdo)) return $sonuc(true, 'kurulmadi', 'Sipariş/Mail şeması, MAIL_MASTER_KEY ya da hks_kv yok — atlandı.');
    $eski = siparis_mail_oto_durum($pdo) ?? [];
    $durumYaz = static function (array $ek) use ($pdo, $eski, $ts): void {
        siparis_mail_kv_yaz($pdo, SIPARIS_MAIL_OTO_KV, $ek + ['zaman' => $ts, 'son_alindi' => (int)($eski['son_alindi'] ?? 0), 'deneme' => (array)($eski['deneme'] ?? [])]);
    };
    $ayar = siparis_mail_ayar_oku($pdo);
    $hesapIds = siparis_mail_oto_hesaplar($pdo, $ayar);
    if (!$hesapIds) {
        $durumYaz(['durum' => 'ayarsiz', 'sayac' => $sayac, 'kalan' => 0]);
        return $sonuc(true, 'ayarsiz', (mail_hesap_v2_mi($pdo) ? 'Sipariş taramasına açık posta kutusu yok' : 'Sipariş ayarlarında posta kutusu seçilmemiş') . ' — atlandı.');
    }
    $tarama = siparis_mail_kv_oku($pdo, SIPARIS_MAIL_KV_TARAMA);
    if ($tarama !== null && $ts - (int)($tarama['guncel'] ?? 0) < SIPARIS_MAIL_KIRA_SN) {
        return $sonuc(true, 'mesgul', 'Bir kullanıcının mail sorgusu sürüyor — bu çalıştırma atlandı.');
    }

    $beklenen = siparis_mail_oto_beklenen($pdo);
    $depo = siparis_mail_oto_depo($pdo);
    $bas = date('Y-m-d 00:00:00', strtotime('-' . SIPARIS_MAIL_GUN . ' days', $ts));
    $toplamEk = max(1, (int)($opt['toplam_ek'] ?? SIPARIS_MAIL_OTO_TOPLAM_EK));
    $toplamSn = max(1, (int)($opt['toplam_sn'] ?? SIPARIS_MAIL_OTO_TOPLAM_SN));
    $deneme = array_filter((array)($eski['deneme'] ?? []), 'is_int');
    $islendi = [];          // bu çalıştırmada denenen ekler (geçici hata bu çalıştırmada tekrar denenmez)
    $alindi = 0; $bildirim = 0; $kalan = 0; $parcaSay = 0; $islenen = 0;
    $hataMesaj = '';
    $t0 = (float)$saat();
    $planOpt = [
        'odeme_gonderen' => (array)($ayar['gonderen']['odeme'] ?? []),
        'bilinen' => siparis_mail_oto_bilinen($ayar),
        'max_ek' => 100000,
        'atla' => static function (array $oge) use (&$islendi, &$deneme): bool {
            $k = (int)$oge['m'] . '|' . (string)$oge['p'];
            return isset($islendi[$k]) || (int)($deneme[$k] ?? 0) >= SIPARIS_MAIL_OTO_MAX_DENEME;
        },
    ];

    $GLOBALS['_siparis_sistem_baglami'] = true;
    try {
        while ($islenen < $toplamEk && (float)$saat() - $t0 < $toplamSn && $parcaSay++ < 50) {
            $r = siparis_mail_kilitli(function () use ($pdo, $beklenen, $hesapIds, $bas, $planOpt, $depo, $opt, $saat, $ts, $toplamEk, &$islenen, &$islendi, &$deneme, &$sayac, &$alindi, &$bildirim, &$kalan): array {
                $adaylar = siparis_mail_adaylar($pdo, $hesapIds, null, $bas, SIPARIS_MAIL_OTO_MAX_MAIL);
                $plan = siparis_mail_plan_kur($pdo, $beklenen, $adaylar, $hesapIds, $planOpt);
                // yeni mailler (≤ 2 gün) önce, birikmiş geçmiş sonra; her grup kendi içinde eskiden yeniye
                $alinma = [];
                foreach ($adaylar as $a) $alinma[(int)$a['id']] = strtotime((string)$a['received_at']) ?: 0;
                $oge = $plan['oge'];
                usort($oge, static function (array $a, array $b) use ($alinma, $ts): int {
                    $ya = $ts - ($alinma[(int)$a['m']] ?? 0) <= SIPARIS_MAIL_OTO_YENI_SN ? 0 : 1;
                    $yb = $ts - ($alinma[(int)$b['m']] ?? 0) <= SIPARIS_MAIL_OTO_YENI_SN ? 0 : 1;
                    return [$ya, $alinma[(int)$a['m']] ?? 0, (int)$a['m']] <=> [$yb, $alinma[(int)$b['m']] ?? 0, (int)$b['m']];
                });
                $kalan = count($oge);
                if (!$oge) return ['ok' => true, 'bos' => true];
                $p0 = (float)$saat();
                $satirlar = [];
                foreach ($oge as $i => $o) {
                    if ($i > 0 && ($i >= SIPARIS_MAIL_OTO_PARCA_EK || (float)$saat() - $p0 >= SIPARIS_MAIL_OTO_PARCA_SN || $islenen >= $toplamEk)) break;
                    $k = (int)$o['m'] . '|' . (string)$o['p'];
                    $islendi[$k] = true;
                    $satir = siparis_mail_ek_isle($pdo, $o, $beklenen, SIPARIS_MAIL_OTO_UID, $depo, $hesapIds, $opt);
                    if ($satir['durum'] === 'hata') $deneme[$k] = (int)($deneme[$k] ?? 0) + 1; else unset($deneme[$k]);
                    $sayac['pdf']++;
                    $sayac[siparis_mail_sayac_anahtari($satir['durum'])]++;
                    if ($satir['durum'] === 'alindi') $alindi++;
                    $satirlar[] = $satir;
                    $islenen++; $kalan--;
                }
                $og = siparis_bildirim_ogeleri('oto', $satirlar);
                if ($og && siparis_bildirim_ekle($pdo, $og, $depo, $ts)) $bildirim += count($og);
                return ['ok' => true, 'bos' => false];
            });
            if (!$r['ok']) { $hataMesaj = (string)($r['mesaj'] ?? ''); break; }   // kilit meşgul: kalanı sonraki çalıştırma alır
            if (!empty($r['bos'])) break;
        }
    } catch (Throwable $e) {
        error_log('[siparis_mail_oto] ' . get_class($e) . ': ' . (function_exists('mail_redact') ? mail_redact($e->getMessage()) : 'hata'));
        $hataMesaj = 'Otomatik tarama hata verdi; ayrıntı sunucu günlüğünde.';
    } finally {
        unset($GLOBALS['_siparis_sistem_baglami']);
    }

    // deneme sayacını yalnız hâlâ geçerli (planda olabilecek) eklerle sınırla
    if (count($deneme) > 200) $deneme = array_slice($deneme, -200, null, true);
    $durum = $hataMesaj !== '' ? 'hata' : ($kalan > 0 ? 'devam' : 'bitti');
    siparis_mail_kv_yaz($pdo, SIPARIS_MAIL_OTO_KV, [
        'zaman' => $ts, 'durum' => $durum, 'sayac' => $sayac, 'kalan' => max(0, $kalan), 'bildirim' => $bildirim, 'mesaj' => $hataMesaj,
        'son_alindi' => $alindi > 0 ? $ts : (int)($eski['son_alindi'] ?? 0), 'deneme' => $deneme,
        'birakilan' => count(array_filter($deneme, static fn(int $n): bool => $n >= SIPARIS_MAIL_OTO_MAX_DENEME)),
    ]);
    if ($islenen > 0 || $durum === 'hata') {
        siparis_audit('siparis_mail_oto', null, null, ['sayac' => $sayac, 'kalan' => max(0, $kalan), 'bildirim' => $bildirim, 'durum' => $durum,
            'sure_sn' => (int)round((float)$saat() - $t0)], SIPARIS_MAIL_OTO_UID);
    }
    return $sonuc($durum !== 'hata', $durum, $hataMesaj !== '' ? $hataMesaj : ($islenen . ' ek işlendi, ' . $alindi . ' alındı, ' . max(0, $kalan) . ' kaldı.'), max(0, $kalan), $bildirim);
}

/**
 * Cron girişi: otomatik tarama + (kuruluysa) Chrome bildirimleri. @return list<string> cron çıktı satırları (OK/SKIP/FAIL; kişisel veri yok)
 */
function siparis_mail_oto_cron(PDO $pdo): array
{
    $r = siparis_mail_oto_calistir($pdo);
    $s = $r['sayac'];
    $satirlar = [($r['ok'] ? (in_array($r['durum'], ['kurulmadi', 'ayarsiz', 'mesgul'], true) ? 'SKIP' : 'OK') : 'FAIL') . ' siparis-oto: ' . $r['mesaj']
        . ($r['durum'] === 'bitti' || $r['durum'] === 'devam' ? ' (alındı ' . $s['alindi'] . ', zaten ' . $s['zaten'] . ', atlandı ' . $s['atlandi'] . ', hata ' . $s['hata'] . ', bildirim ' . $r['bildirim'] . ')' : '')];
    if (function_exists('siparis_push_cron')) {
        foreach (siparis_push_cron($pdo) as $x) $satirlar[] = $x;
    }
    return $satirlar;
}
