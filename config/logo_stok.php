<?php
// =========================================================
// config/logo_stok.php — Logo Aktarım 4. aşama: Logo malzeme kartları → stok_kartlar (include-only)
//
// Kurallar (sahip kararı: "sadece 2026 kart"):
//  - Yalnız dönemin FATURALARINDA kullanılan malzeme kartları gelir: satış / satınalma / ihracat kayıtlı faturalar ve vade farkı
//    faturalarının malzeme satırları (TRANSACTION TYPE = 0, MASTER_CODE). Kullanılmayan kart (sabit kıymet kartları dahil) gelmez.
//  - Kart tipi: GTİP'li ya da 153.01 kodlu = Ürün · 153.02 kodlu = Malzeme (ambalaj) · diğerleri = Diğer (gider/yatırım kalemi;
//    VARSAYILAN seçilmez). Yalnız kart açılır: miktar/maliyet/hareket YOK.
//  - Kod = Logo kodu (stok kodu kuralına uymayan karakter '-'); bizde dolu kodla çakışırsa -2, -3 … Logo kodu notlarda da durur.
//  - Birim Logo birim setinden (KG→kg, AD→adet, PK→paket, MTR→m, LT→lt …); karşılığı yoksa kart ATLANIR (birim_yok).
//  - KDV Logo'dan (VAT, yoksa satış/iade KDV'si); hiçbiri yoksa ürün %1, diğerleri %20.
//  - Ürün kartında GTİP (yalnız rakamlar, ≤12) ve İngilizce ad (addaki parantez / "/" sonrası) — ihracat şeması kuruluysa.
//  - Bizde AYNI ADLI (Türkçe harf duyarsız) ve aynı tipte TEK kart varsa yeni kart açılmaz: ona bağlanır (defter "baglandi").
//  - Yazma YALNIZ stok_kart_kaydet() ile (stok_core); eşleme defteri logo_eslesme_yaz() ile. Tekrar çalıştırmak güvenlidir.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/logo_cari.php';
if (!function_exists('stok_kart_kaydet')) require_once __DIR__ . '/stok_core.php';   // test köprüsü çekirdeği başka yoldan yükleyebilir

/** Kapı (TEK yer): stok kartlarına aktarma = Logo Aktarım işlem yetkisi + stok yazma yetkisi. Yönetici her zaman. */
function logo_stok_can(): bool
{
    return muhasebe_sayfa_islem_can('cari_logo_aktarim', 'create') && stok_can('write');
}

/** Grup (= kart tipi) → etiket. */
function logo_stok_gruplari(): array
{
    return ['urun' => 'Ürün (meyve / sebze)', 'malzeme' => 'Malzeme (ambalaj vb.)', 'diger' => 'Diğer (gider / yatırım kalemi)'];
}

/** @return list<string> */
function logo_stok_varsayilan_gruplar(): array { return ['urun', 'malzeme']; }

/** Kullanımın sayıldığı fatura türleri (hazırlık alanı). @return list<string> */
function logo_stok_fatura_turleri(): array { return ['satis_fatura', 'alis_fatura', 'ihr_satis_fatura', 'ihr_alis_fatura', 'vade_farki']; }

/** Logo birim seti kodu → stok birimi (yoksa null). */
function logo_stok_birim(string $logo): ?string
{
    $k = strtr(tr_buyuk(trim($logo)), ['İ' => 'I']);
    return match ($k) {
        'KG', 'KGM', 'KILO' => 'kg',
        'AD', 'ADET', 'ADT', 'C62', 'NIU' => 'adet',
        'PK', 'PAKET', 'PA' => 'paket',
        'MT', 'MTR', 'M', 'METRE' => 'm',
        'LT', 'LITRE', 'LTR', 'L' => 'lt',
        'KOLI', 'KL' => 'koli',
        'KASA' => 'kasa',
        'PALET', 'PLT' => 'palet',
        'RL', 'RULO' => 'rulo',
        'TOP' => 'top',
        'SET' => 'set',
        default => null,
    };
}

/** Kart tipi: GTİP'li ya da 153.01 = urun · 153.02 = malzeme · diğer = diger. */
function logo_stok_tip(string $kod, string $gtip): string
{
    if ($gtip !== '' || str_starts_with($kod, '153.01')) return 'urun';
    if (str_starts_with($kod, '153.02')) return 'malzeme';
    return 'diger';
}

/** GTİP: yalnız rakamlar; 1–12 hane değilse null. */
function logo_stok_gtip(string $ham): ?string
{
    $d = (string)preg_replace('/\D+/', '', $ham);
    return preg_match('/^\d{1,12}$/', $d) ? $d : null;
}

/** İngilizce ad adayı: addaki parantez içi ya da "/" sonrası (yalnız Latin harf/rakam/boşluk/.,-); yoksa null. */
function logo_stok_ingilizce(string $ad): ?string
{
    $aday = '';
    if (preg_match('/\(([^()]{3,})\)/u', $ad, $m)) $aday = $m[1];
    elseif (preg_match('#/\s*([^/]{3,})$#u', $ad, $m)) $aday = $m[1];
    $aday = trim((string)preg_replace('/\s+/u', ' ', $aday));
    $aday = strtr($aday, ['İ' => 'I', 'ı' => 'i']);   // Logo'da İngilizce metinde Türkçe İ sık görülür (NECTARİNE)
    return $aday !== '' && preg_match('/^[A-Za-z0-9 .,&\'-]{3,200}$/', $aday) ? $aday : null;
}

/** Stok kodu adayı: Logo kodu (büyük harf); stok kodu kuralına uymayan karakter → '-', en çok 26 karakter (sonek payı). */
function logo_stok_kod_aday(string $logoKod): string
{
    $s = stok_kod_normalize($logoKod);
    $s = trim((string)preg_replace('/[^A-Z0-9İĞÜŞÖÇ._-]+/u', '-', $s), '-');
    $s = (string)preg_replace('/-{2,}/', '-', $s);
    return mb_substr($s, 0, 26);
}

/**
 * Dönemin faturalarında kullanılan malzeme kodları → satır sayısı (hazırlık alanından; 500'lük sayfalarla okunur).
 * @return array<string,int>
 */
function logo_stok_kullanilan(PDO $pdo, int $firma, int $donem): array
{
    $turler = logo_stok_fatura_turleri();
    $yer = implode(', ', array_fill(0, count($turler), '?'));
    $st = $pdo->prepare("SELECT id, veri FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur IN ($yer) AND id > ? ORDER BY id LIMIT 500");
    $out = []; $sonId = 0;
    do {
        $st->execute(array_merge([$firma, $donem], $turler, [$sonId]));
        $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($satirlar as $r) {
            $sonId = (int)$r['id'];
            $v = json_decode((string)$r['veri'], true);
            if (!is_array($v)) continue;
            $tr = $v['TRANSACTIONS'] ?? [];
            if (!is_array($tr)) continue;
            if (!array_is_list($tr)) $tr = isset($tr['TRANSACTION']) ? $tr['TRANSACTION'] : [$tr];
            if (is_array($tr) && !array_is_list($tr)) $tr = [$tr];
            foreach ($tr as $t) {
                if (!is_array($t) || logo_metin($t['TYPE'] ?? '') !== '0') continue;
                $kod = logo_metin($t['MASTER_CODE'] ?? '');
                if ($kod !== '') $out[$kod] = ($out[$kod] ?? 0) + 1;
            }
        }
    } while (count($satirlar) === 500);
    return $out;
}

/**
 * Aktarım planı (DB'ye YAZMAZ): dönemde kullanılan Logo malzeme kartları → stok kartı girdileri.
 * @return array{satirlar:list<array>, ozet:array, var:bool, kart_var:bool, fatura_var:bool}
 */
function logo_stok_plan(PDO $pdo, int $firma, int $donem): array
{
    $kullanilan = logo_stok_kullanilan($pdo, $firma, $donem);
    $esl = [];
    $st = $pdo->prepare("SELECT logo_ref, hedef_id, durum FROM logo_eslesme WHERE firma_no = ? AND tur = 'malzeme'");
    $st->execute([$firma]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $esl[(int)$r['logo_ref']] = ['hedef' => $r['hedef_id'] !== null ? (int)$r['hedef_id'] : null, 'durum' => (string)$r['durum']];

    $st = $pdo->prepare("SELECT logo_ref, guid, kod, veri FROM logo_ham WHERE firma_no = ? AND donem_no = ? AND tur = 'malzeme' ORDER BY id");
    $st->execute([$firma, $donem]);
    $kartlar = $st->fetchAll(PDO::FETCH_ASSOC);

    // Bizdeki kartlar: kod tekilliği + aynı adlı (tip) bağlama
    $kodlar = []; $adlar = [];
    foreach ($pdo->query('SELECT id, kod, ad, tip FROM stok_kartlar')->fetchAll(PDO::FETCH_ASSOC) as $k) {
        $kodlar[cari_fold((string)$k['kod'])] = true;
        $adlar[$k['tip'] . '|' . cari_fold((string)$k['ad'])][] = (int)$k['id'];
    }
    $ihracat = stok_ihracat_hazir($pdo);
    $satirlar = []; $ozet = ['logo_kart' => count($kartlar), 'kullanilmayan' => 0, 'kartsiz_kod' => 0, 'toplam' => 0, 'yeni' => 0, 'zaten' => 0, 'birim_yok' => [], 'grup' => []];
    foreach (array_keys(logo_stok_gruplari()) as $g) $ozet['grup'][$g] = ['toplam' => 0, 'yeni' => 0, 'zaten' => 0, 'bagla' => 0, 'birim_yok' => 0];
    $gorulen = [];
    foreach ($kartlar as $r) {
        $v = json_decode((string)$r['veri'], true);
        if (!is_array($v)) continue;
        $logoKod = (string)$r['kod'];
        if (!isset($kullanilan[$logoKod])) { $ozet['kullanilmayan']++; continue; }
        $gorulen[$logoKod] = true;
        $ref = (int)$r['logo_ref'];
        $gtipHam = logo_metin($v['GTIPCODE'] ?? '');
        $tip = logo_stok_tip($logoKod, $gtipHam);
        $birimHam = logo_metin($v['UNITSET_CODE'] ?? '');
        $birim = logo_stok_birim($birimHam);
        $kdvHam = '';
        foreach (['VAT', 'SELVAT', 'RETURNVAT'] as $a) { $x = logo_metin($v[$a] ?? ''); if ($x !== '') { $kdvHam = $x; break; } }
        $kdv = in_array((int)$kdvHam, stok_kdv_oranlari(), true) && preg_match('/^\d{1,2}$/', $kdvHam) ? (int)$kdvHam : ($tip === 'urun' ? 1 : 20);
        $ad = trim((string)preg_replace('/\s+/u', ' ', logo_metin($v['NAME'] ?? '')));
        if (mb_strlen($ad) < 2) $ad = 'LOGO ' . $logoKod;
        $ek = trim((string)preg_replace('/\s+/u', ' ', logo_metin($v['NAME3'] ?? '')));
        $g = ['ad' => mb_substr($ad, 0, 200), 'tip' => $tip, 'ana_birim' => $birim ?? '', 'kdv_orani' => (string)$kdv, 'grup_id' => '',
            'notlar' => 'LOGO ' . $logoKod . ($ek !== '' ? ' · ' . $ek : ''), 'aktif' => logo_metin($v['RECORD_STATUS'] ?? '') === '1' ? '0' : '1'];
        if ($ihracat && $tip === 'urun') { $g['gtip'] = logo_stok_gtip($gtipHam) ?? ''; $g['ingilizce_ad'] = logo_stok_ingilizce($ad) ?? ''; }
        $e = $esl[$ref] ?? null;
        if (($e['hedef'] ?? null) !== null) $durum = 'zaten';
        elseif ($birim === null) $durum = 'birim_yok';
        else $durum = 'yeni';
        $bagla = null;
        if ($durum === 'yeni') {
            $ayni = $adlar[$tip . '|' . cari_fold(tr_buyuk($g['ad']))] ?? [];
            if (count($ayni) === 1) $bagla = $ayni[0];
        }
        $satirlar[] = ['ref' => $ref, 'guid' => $r['guid'], 'kod' => $logoKod, 'grup' => $tip, 'g' => $g, 'birim_ham' => $birimHam,
            'kullanim' => $kullanilan[$logoKod], 'durum' => $durum, 'bagla' => $bagla, 'gtip_atlandi' => $tip === 'urun' && $gtipHam !== '' && logo_stok_gtip($gtipHam) === null];
    }
    foreach ($kullanilan as $k => $_) if (!isset($gorulen[$k])) $ozet['kartsiz_kod']++;

    // Kod yalnız yeni AÇILACAK satırlara (Logo sırası; aynı veriyle her önizlemede aynı kod)
    foreach ($satirlar as &$s) {
        if ($s['durum'] !== 'yeni' || $s['bagla'] !== null) continue;
        $aday = logo_stok_kod_aday($s['kod']);
        if ($aday === '') $aday = 'LOGO';
        $kod = $aday;
        for ($i = 2; isset($kodlar[cari_fold($kod)]); $i++) $kod = $aday . '-' . $i;
        $kodlar[cari_fold($kod)] = true;
        $s['g']['kod'] = $kod;
    }
    unset($s);

    foreach ($satirlar as $s) {
        $G = &$ozet['grup'][$s['grup']];
        $G['toplam']++; $ozet['toplam']++;
        if ($s['durum'] === 'zaten') { $G['zaten']++; $ozet['zaten']++; }
        elseif ($s['durum'] === 'birim_yok') { $G['birim_yok']++; $ozet['birim_yok'][$s['birim_ham'] !== '' ? $s['birim_ham'] : '(boş)'] = ($ozet['birim_yok'][$s['birim_ham'] !== '' ? $s['birim_ham'] : '(boş)'] ?? 0) + 1; }
        else { $G['yeni']++; $ozet['yeni']++; if ($s['bagla'] !== null) $G['bagla']++; }
        unset($G);
    }
    return ['satirlar' => $satirlar, 'ozet' => $ozet, 'var' => $satirlar !== [], 'kart_var' => $kartlar !== [], 'fatura_var' => $kullanilan !== []];
}

/**
 * Aktar: seçili gruplardaki bekleyen satırları stok kartı yapar (ya da aynı adlı karta bağlar). Her satır kendi transaction'ında.
 * @param list<string> $gruplar
 * @return array{ok:bool, yeni:int, bagla:int, zaten:int, atlanan_birim:int, atlanan_secim:int, hata:int, mesaj:string, hatalar:list<string>}
 */
function logo_stok_aktar(PDO $pdo, int $firma, int $donem, int $uid, array $gruplar): array
{
    $gruplar = array_values(array_intersect(array_keys(logo_stok_gruplari()), $gruplar));
    $sonuc = ['ok' => true, 'yeni' => 0, 'bagla' => 0, 'zaten' => 0, 'atlanan_birim' => 0, 'atlanan_secim' => 0, 'hata' => 0, 'mesaj' => '', 'hatalar' => []];
    if (!$gruplar) return ['ok' => false, 'mesaj' => 'Aktarılacak grup seçilmedi.'] + $sonuc;
    $plan = logo_stok_plan($pdo, $firma, $donem);
    if (!$plan['var']) return ['ok' => false, 'mesaj' => 'Aktarılacak malzeme kartı yok: önce malzeme kartları ve fatura dosyalarını yükleyin.'] + $sonuc;

    foreach ($plan['satirlar'] as $s) {
        if ($s['durum'] === 'zaten') { $sonuc['zaten']++; continue; }
        if (!in_array($s['grup'], $gruplar, true)) { $sonuc['atlanan_secim']++; continue; }
        if ($s['durum'] === 'birim_yok') { $sonuc['atlanan_birim']++; continue; }
        try {
            $r = stok_tx($pdo, function () use ($pdo, $s, $firma, $uid): array {
                if ($s['bagla'] !== null) {
                    $hedef = (int)$s['bagla']; $durum = 'baglandi';
                } else {
                    $g = $s['g'];
                    $k = stok_kart_kaydet($pdo, $g, $uid);
                    if (!$k['ok'] && isset($k['alanlar']['kod'])) { $g['kod'] = ''; $k = stok_kart_kaydet($pdo, $g, $uid); }   // kod sorunu → STK-xxxx
                    foreach (['gtip', 'ingilizce_ad'] as $a) {
                        if (!$k['ok'] && isset($k['alanlar'][$a])) { $g[$a] = ''; $k = stok_kart_kaydet($pdo, $g, $uid); }
                    }
                    if (!$k['ok']) return ['ok' => false, 'hata' => (string)$k['hata']];
                    $hedef = (int)$k['id']; $durum = 'aktarildi';
                }
                logo_eslesme_yaz($pdo, $firma, 'malzeme', ['ref' => $s['ref'], 'kod' => $s['kod'], 'guid' => $s['guid'], 'hedef_tablo' => 'stok_kartlar', 'hedef_id' => $hedef,
                    'durum' => $durum, 'birincil' => 1, 'neden' => 'tip:' . $s['grup']], $uid);
                return ['ok' => true, 'durum' => $durum];
            });
        } catch (Throwable $e) {
            error_log('[logo_stok_aktar] ' . $e->getMessage());
            $r = ['ok' => false, 'hata' => 'Beklenmeyen hata (ayrıntı sunucu günlüğünde).'];
        }
        if ($r['ok']) { $sonuc[$r['durum'] === 'baglandi' ? 'bagla' : 'yeni']++; continue; }
        $sonuc['hata']++;
        if (count($sonuc['hatalar']) < 20) $sonuc['hatalar'][] = $s['kod'] . ': ' . $r['hata'];
    }
    if (function_exists('audit_log_event')) {
        audit_log_event('import', 'logo_stok', null, null, ['firma' => $firma, 'donem' => $donem, 'gruplar' => $gruplar,
            'yeni' => $sonuc['yeni'], 'bagla' => $sonuc['bagla'], 'zaten' => $sonuc['zaten'], 'atlanan_birim' => $sonuc['atlanan_birim'], 'hata' => $sonuc['hata']]);
    }
    $sonuc['ok'] = $sonuc['hata'] === 0;
    $sonuc['mesaj'] = 'Yeni stok kartı: ' . $sonuc['yeni'] . ' · aynı adlı karta bağlanan: ' . $sonuc['bagla'] . ' · daha önce aktarılmış: ' . $sonuc['zaten']
        . ($sonuc['atlanan_birim'] ? ' · birimi tanınmayan (atlandı): ' . $sonuc['atlanan_birim'] : '')
        . ($sonuc['atlanan_secim'] ? ' · seçilmeyen: ' . $sonuc['atlanan_secim'] : '')
        . ($sonuc['hata'] ? ' · HATA: ' . $sonuc['hata'] : '');
    return $sonuc;
}
