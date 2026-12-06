<?php
// =========================================================
// config/logo_kasa.php — Logo Aktarım 3. aşama: Logo banka hesapları + kasalar → kasa_kartlar (include-only)
//
// Kurallar (sahip kararları, 05.12.2026):
//  - Banka hesaplarının HEPSİ gelir (tip = 'banka'); Logo kasaları nakit kasa olur (tip = 'nakit'). Bakiye/hareket YOK
//    (açılış bakiyesi ayrı aşamadır). Pasif Logo kaydı pasif kart olarak gelir (kullanıcı isterse hiç almaz).
//  - Hesap grubu Logo hesap türünden: 1 vadesiz (TL) · 2 kredi (TL) · 3 döviz hesabı · 4 döviz kredi · 5 kredi kartı.
//    Kodunda / banka kodunda / açıklamasında KONK geçen hesaplar ayrı "konkordato" grubudur ve VARSAYILAN seçilmez.
//  - Kredi / döviz kredi / kredi kartı hesapları eksiye düşebilir (eksi_izin = 1); diğerleri 0.
//  - Kasa kodu Logo kodundan türetilir (Türkçe harf → ASCII, izinsiz karakter → '-'); Logo kodları tekil olmadığı için
//    çakışmada sonuna -2, -3 … eklenir. Logo kodu açıklamada da durur.
//  - Para birimi Döviz Tanımları'nda AKTİF değilse hesap ATLANIR (defter yazılmaz; tanım eklenince yeniden aktarılır).
//  - Bizde aynı IBAN'lı banka kartı varsa yeni kart açılmaz: ona bağlanır (defter "baglandi").
//  - Yazma YALNIZ kasa_kart_kaydet() ile (kasa_core); eşleme defteri logo_eslesme_yaz() ile. Tekrar çalıştırmak güvenlidir.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/logo_cari.php';
if (!function_exists('kasa_kart_kaydet')) require_once __DIR__ . '/kasa_core.php';   // test köprüsü çekirdeği başka yoldan yükleyebilir

/** Kapı (TEK yer): kasa kartlarına aktarma = Logo Aktarım işlem yetkisi + kasa yazma yetkisi. Yönetici her zaman. */
function logo_kasa_can(): bool
{
    return muhasebe_sayfa_islem_can('cari_logo_aktarim', 'create') && kasa_can('write');
}

/** Grup anahtarı → etiket (sıra = ekrandaki sıra). */
function logo_kasa_gruplari(): array
{
    return [
        'nakit'       => 'Nakit kasa',
        'vadesiz'     => 'Vadesiz hesap (TL)',
        'doviz'       => 'Döviz hesabı',
        'kredi'       => 'Kredi hesabı (TL)',
        'doviz_kredi' => 'Döviz kredi hesabı',
        'kredi_karti' => 'Kredi kartı',
        'konk'        => 'Konkordato hesabı',
    ];
}

/** Varsayılan seçili gruplar (konkordato hariç). @return list<string> */
function logo_kasa_varsayilan_gruplar(): array
{
    return array_values(array_diff(array_keys(logo_kasa_gruplari()), ['konk']));
}

/** Logo banka hesap türü (ACCOUNT_TYPE) → grup. */
function logo_kasa_grup(string $hesapTuru, bool $konk): string
{
    if ($konk) return 'konk';
    return match (trim($hesapTuru)) { '2' => 'kredi', '3' => 'doviz', '4' => 'doviz_kredi', '5' => 'kredi_karti', default => 'vadesiz' };
}

/** Kasa kodu adayı: Türkçe harf → ASCII, büyük harf, izinsiz karakter → '-', en çok 26 karakter (sonek payı). */
function logo_kasa_kod_aday(string $logoKod): string
{
    $s = strtr(trim($logoKod), ['Ç' => 'C', 'Ğ' => 'G', 'İ' => 'I', 'Ö' => 'O', 'Ş' => 'S', 'Ü' => 'U', 'ç' => 'C', 'ğ' => 'G', 'ı' => 'I', 'ö' => 'O', 'ş' => 'S', 'ü' => 'U']);
    $s = strtoupper($s);
    $s = trim((string)preg_replace('/[^A-Z0-9._-]+/', '-', $s), '-');
    $s = (string)preg_replace('/-{2,}/', '-', $s);
    return substr($s, 0, 26);
}

/** IBAN: boşluksuz büyük harf; yalnız TR + 24 hane kabul (aksi null). */
function logo_kasa_iban(string $ham): ?string
{
    $ib = strtoupper((string)preg_replace('/\s+/', '', $ham));
    return preg_match('/^TR\d{24}$/', $ib) ? $ib : null;
}

/** Bizde bu IBAN'lı banka kartı (ilk). */
function logo_kasa_iban_bul(PDO $pdo, string $iban): ?int
{
    $st = $pdo->prepare("SELECT id FROM kasa_kartlar WHERE tip = 'banka' AND iban = ? ORDER BY id LIMIT 1");
    $st->execute([$iban]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * Aktarım planı (DB'ye YAZMAZ): Logo banka hesapları + kasalar → kasa kartı girdileri.
 * @return array{satirlar:list<array>, ozet:array, var:bool}
 */
function logo_kasa_plan(PDO $pdo, int $firma, int $donem): array
{
    $pbler = cari_para_birimleri($pdo);
    $esl = [];
    $st = $pdo->prepare("SELECT tur, logo_ref, hedef_id, durum FROM logo_eslesme WHERE firma_no = ? AND tur IN ('banka_hesap', 'kasa')");
    $st->execute([$firma]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $esl[$r['tur'] . ':' . $r['logo_ref']] = ['hedef' => $r['hedef_id'] !== null ? (int)$r['hedef_id'] : null, 'durum' => (string)$r['durum']];

    $ham = static function (string $tur) use ($pdo, $firma, $donem): array {
        $st = $pdo->prepare('SELECT logo_ref, guid, kod, veri FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur = ? ORDER BY id');
        $st->execute([$firma, $donem, $tur]);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $v = json_decode((string)$r['veri'], true);
            if (is_array($v)) $o[] = ['ref' => (int)$r['logo_ref'], 'guid' => $r['guid'], 'kod' => (string)$r['kod'], 'v' => $v];
        }
        return $o;
    };
    $bankaAd = [];
    foreach ($ham('banka') as $b) $bankaAd[logo_metin($b['v']['CODE'] ?? '')] = logo_metin($b['v']['TITLE'] ?? '');

    // Kullanılmış kodlar (bizde var olanlar) — yeni kodlar bunlarla çakışmasın
    $kullanilan = [];
    foreach ($pdo->query('SELECT kod FROM kasa_kartlar')->fetchAll(PDO::FETCH_COLUMN) as $k) $kullanilan[strtoupper((string)$k)] = true;
    $kodVer = static function (string $logoKod) use (&$kullanilan): string {
        $aday = logo_kasa_kod_aday($logoKod);
        if ($aday === '') $aday = 'LOGO';
        $kod = $aday;
        for ($i = 2; isset($kullanilan[$kod]); $i++) $kod = $aday . '-' . $i;
        $kullanilan[$kod] = true;
        return $kod;
    };

    $satirlar = [];
    $ekle = static function (string $tur, array $h, string $grup, array $g, string $pbHam) use (&$satirlar, $esl, $pbler): void {
        $e = $esl[$tur . ':' . $h['ref']] ?? null;
        $durum = ($e['hedef'] ?? null) !== null ? 'zaten' : 'yeni';
        if ($durum === 'yeni' && !in_array($g['para_birimi'], $pbler, true)) $durum = 'pb_yok';
        $satirlar[] = ['tur' => $tur, 'ref' => $h['ref'], 'guid' => $h['guid'], 'kod' => $h['kod'], 'grup' => $grup, 'aktif' => (int)$g['aktif'] === 1,
            'g' => $g, 'pb_ham' => $pbHam, 'esl' => $e, 'durum' => $durum];
    };

    foreach ($ham('kasa') as $h) {
        $v = $h['v'];
        $ad = logo_metin($v['DESCRIPTION'] ?? '');
        $ekle('kasa', $h, 'nakit', [
            'tip' => 'nakit', 'ad' => mb_substr($ad !== '' ? $ad : 'KASA ' . $h['kod'], 0, 150), 'para_birimi' => 'TRY', 'depo' => '',
            'aciklama' => 'LOGO ' . $h['kod'], 'aktif' => logo_metin($v['RECORD_STATUS'] ?? '') === '1' ? 0 : 1, 'eksi_izin' => 0,
        ], '');
    }
    foreach ($ham('banka_hesap') as $h) {
        $v = $h['v'];
        $bankaKod = logo_metin($v['BANK_CODE'] ?? '');
        $aciklama = logo_metin($v['DESCRIPTION'] ?? '');
        $konk = str_contains(tr_buyuk($h['kod'] . ' ' . $bankaKod . ' ' . $aciklama), 'KONK');
        $grup = logo_kasa_grup(logo_metin($v['ACCOUNT_TYPE'] ?? ''), $konk);
        $pbHam = logo_metin($v['CURRENCY'] ?? '');
        $pb = logo_doviz_iso($pbHam) ?? ('?' . $pbHam);
        $eksi = in_array(logo_kasa_grup(logo_metin($v['ACCOUNT_TYPE'] ?? ''), false), ['kredi', 'doviz_kredi', 'kredi_karti'], true) ? 1 : 0;
        $ekle('banka_hesap', $h, $grup, [
            'tip' => 'banka', 'ad' => mb_substr($aciklama !== '' ? $aciklama : 'BANKA ' . $h['kod'], 0, 150), 'para_birimi' => $pb, 'depo' => '',
            'banka_adi' => mb_substr($bankaAd[$bankaKod] ?? $bankaKod, 0, 100), 'iban' => logo_kasa_iban(logo_metin($v['IBAN'] ?? '')),
            'aciklama' => 'LOGO ' . $h['kod'] . ' · ' . logo_kasa_gruplari()[$grup],
            'aktif' => logo_metin($v['RECORD_STATUS'] ?? '') === '1' ? 0 : 1, 'eksi_izin' => $eksi,
        ], $pbHam);
    }
    // Kod yalnız YENİ açılacak satırlara verilir (Logo sırası = id sırası; aynı veriyle her önizlemede aynı kod)
    foreach ($satirlar as &$s) if ($s['durum'] === 'yeni') $s['g']['kod'] = $kodVer($s['kod']);
    unset($s);

    $oz = ['toplam' => count($satirlar), 'grup' => [], 'pb_yok' => [], 'zaten' => 0, 'yeni' => 0];
    foreach (array_keys(logo_kasa_gruplari()) as $k) $oz['grup'][$k] = ['toplam' => 0, 'aktif' => 0, 'pasif' => 0, 'yeni' => 0, 'zaten' => 0, 'pb_yok' => 0, 'pb' => []];
    foreach ($satirlar as $s) {
        $G = &$oz['grup'][$s['grup']];
        $G['toplam']++; $G[$s['aktif'] ? 'aktif' : 'pasif']++; $G[$s['durum']]++;
        $G['pb'][$s['g']['para_birimi']] = ($G['pb'][$s['g']['para_birimi']] ?? 0) + 1;
        unset($G);
        if ($s['durum'] === 'pb_yok') $oz['pb_yok'][$s['g']['para_birimi']] = ($oz['pb_yok'][$s['g']['para_birimi']] ?? 0) + 1;
        if ($s['durum'] === 'zaten') $oz['zaten']++;
        if ($s['durum'] === 'yeni') $oz['yeni']++;
    }
    return ['satirlar' => $satirlar, 'ozet' => $oz, 'var' => $satirlar !== []];
}

/**
 * Aktar: seçili gruplardaki bekleyen satırları kasa kartı yapar. $pasifDahil false ise pasif Logo kayıtları atlanır
 * (deftere yazılmaz; sonra yeniden seçilebilir). Her satır kendi transaction'ında.
 * @param list<string> $gruplar
 * @return array{ok:bool, yeni:int, bagla:int, zaten:int, atlanan_pb:int, atlanan_secim:int, hata:int, mesaj:string, hatalar:list<string>}
 */
function logo_kasa_aktar(PDO $pdo, int $firma, int $donem, int $uid, array $gruplar, bool $pasifDahil): array
{
    $gruplar = array_values(array_intersect(array_keys(logo_kasa_gruplari()), $gruplar));
    $sonuc = ['ok' => true, 'yeni' => 0, 'bagla' => 0, 'zaten' => 0, 'atlanan_pb' => 0, 'atlanan_secim' => 0, 'hata' => 0, 'mesaj' => '', 'hatalar' => []];
    if (!$gruplar) return ['ok' => false, 'mesaj' => 'Aktarılacak grup seçilmedi.'] + $sonuc;
    $plan = logo_kasa_plan($pdo, $firma, $donem);
    if (!$plan['var']) return ['ok' => false, 'mesaj' => 'Hazırlık alanında Logo banka hesabı / kasa yok: önce banka hesapları ve kasa dosyalarını yükleyin.'] + $sonuc;

    foreach ($plan['satirlar'] as $s) {
        if ($s['durum'] === 'zaten') { $sonuc['zaten']++; continue; }
        if (!in_array($s['grup'], $gruplar, true) || (!$s['aktif'] && !$pasifDahil)) { $sonuc['atlanan_secim']++; continue; }
        if ($s['durum'] === 'pb_yok') { $sonuc['atlanan_pb']++; continue; }
        try {
            $r = kasa_tx($pdo, function () use ($pdo, $s, $firma, $uid): array {
                $g = $s['g'];
                $bagli = $g['tip'] === 'banka' && ($g['iban'] ?? null) !== null ? logo_kasa_iban_bul($pdo, (string)$g['iban']) : null;
                if ($bagli !== null) {
                    $hedef = $bagli; $durum = 'baglandi';
                } else {
                    $k = kasa_kart_kaydet($pdo, $g, $uid);
                    if (!$k['ok'] && ($k['alanlar']['kod'] ?? null) !== null) { $g['kod'] = ''; $k = kasa_kart_kaydet($pdo, $g, $uid); }   // kod çakışması → KS-xxx
                    if (!$k['ok'] && isset($k['alanlar']['iban'])) { $g['iban'] = null; $k = kasa_kart_kaydet($pdo, $g, $uid); }
                    if (!$k['ok']) return ['ok' => false, 'hata' => (string)$k['hata']];
                    $hedef = (int)$k['id']; $durum = 'aktarildi';
                }
                logo_eslesme_yaz($pdo, $firma, $s['tur'], ['ref' => $s['ref'], 'kod' => $s['kod'], 'guid' => $s['guid'], 'hedef_tablo' => 'kasa_kartlar', 'hedef_id' => $hedef,
                    'durum' => $durum, 'birincil' => 1, 'neden' => 'grup:' . $s['grup']], $uid);
                return ['ok' => true, 'durum' => $durum];
            });
        } catch (Throwable $e) {
            error_log('[logo_kasa_aktar] ' . $e->getMessage());
            $r = ['ok' => false, 'hata' => 'Beklenmeyen hata (ayrıntı sunucu günlüğünde).'];
        }
        if ($r['ok']) { $sonuc[$r['durum'] === 'baglandi' ? 'bagla' : 'yeni']++; continue; }
        $sonuc['hata']++;
        if (count($sonuc['hatalar']) < 20) $sonuc['hatalar'][] = $s['kod'] . ': ' . $r['hata'];
    }
    if (function_exists('audit_log_event')) {
        audit_log_event('import', 'logo_kasa', null, null, ['firma' => $firma, 'donem' => $donem, 'gruplar' => $gruplar, 'pasif' => $pasifDahil ? 1 : 0,
            'yeni' => $sonuc['yeni'], 'bagla' => $sonuc['bagla'], 'zaten' => $sonuc['zaten'], 'atlanan_pb' => $sonuc['atlanan_pb'], 'hata' => $sonuc['hata']]);
    }
    $sonuc['ok'] = $sonuc['hata'] === 0;
    $sonuc['mesaj'] = 'Yeni kasa/banka kartı: ' . $sonuc['yeni'] . ' · aynı IBAN\'lı karta bağlanan: ' . $sonuc['bagla'] . ' · daha önce aktarılmış: ' . $sonuc['zaten']
        . ($sonuc['atlanan_pb'] ? ' · para birimi tanımsız (atlandı): ' . $sonuc['atlanan_pb'] : '')
        . ($sonuc['atlanan_secim'] ? ' · seçilmeyen: ' . $sonuc['atlanan_secim'] : '')
        . ($sonuc['hata'] ? ' · HATA: ' . $sonuc['hata'] : '');
    return $sonuc;
}
