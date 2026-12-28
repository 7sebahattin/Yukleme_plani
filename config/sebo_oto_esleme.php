<?php
// =========================================================
// config/sebo_oto_esleme.php — SEBO Eşleme › OTOMATİK EŞLEME (include-only; yalnız fonksiyon bildirir)
//
// Sahip kararı (2026-12, test ortamı): "eşleşenleri oto eşlesin, eşleşmeyenler için yeni kayıt açsın".
//   1) Eşlemesi olmayan SEBO kartı, aynı ADLI (TR harf-duyarsız) aktif yerel karta bağlanır. Kod YALNIZ kullanıcıda
//      (kullanıcı adı) bakılır: SEBO ile bizim kod sıraları bağımsızdır, yalnız kod tutması yanlış karta bağlar (kod eşleşmesi
//      elle eşlemedeki "Öneri" olarak kalır). Birden çok aday varsa en küçük id'li seçilir (deterministik; tahmin yok).
//   2) Aday yoksa yerel kart AÇILIR (modülün kendi yazma çekirdeğiyle) ve ona bağlanır:
//        cari    → cari_kart_kaydet() (tip: kullanıma göre müşteri / müstahsil; kod = SEBO kodu, uygun değilse otomatik)
//        stok    → stok_kart_hizli_ekle() tip ürün, birim = SEBO birimi (okunmadıysa kg)
//        ambalaj → stok_kart_hizli_ekle() tip malzeme, ambalaj tipi Kasa, birim dara = SEBO ağırlığı
//        palet   → stok_kart_hizli_ekle() tip malzeme, ambalaj tipi Palet, birim dara = SEBO ağırlığı
//        şube / depo / kullanıcı → bu DÜĞMEDE açılmaz, yalnız eşlenir (karşılığı köprü çalışırken kendiliğinden açılır: sebo_ana_esleme.php)
//   Bağ sebo_esleme_kaydet() ile yazılır (yeni kartın ilk bağı birincil olur). Her yazma kendi audit'ini yazar; ayrıca özet audit.
// Kapsam: 'kullanilan' = palet fişlerinde kullanılan kartlar (şube/depo/kullanıcı için kullanım tutulmadığından tümü);
//         'hepsi' = SEBO'daki tüm aktif kartlar (+ pasif ama kullanılanlar). SEBO'da silinmiş kart hiç işlenmez.
// Kapı TEK fonksiyon sebo_oto_esle_can() = eşleme yazma + içerik anahtarı ui.sebo.oto_esle (VARSAYILAN KAPALI; yönetici açık);
// kart açma ayrıca sebo_oto_izin() (cari/stok = hizli_kart_izin). Her kart ayrı ayrı korunur: biri hata verse diğerleri sürer.
// SEBO'ya (Firebird) hiçbir şey yazmaz.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_core.php';

const SEBO_OTO_NOT = 'OTOMATİK EŞLEME';
const SEBO_OTO_AZAMI = 3000;   // bir çalıştırmada işlenecek en çok kart (tür başına)

/** @return array<string,string> kapsam → etiket */
function sebo_oto_kapsamlar(): array
{
    return ['kullanilan' => 'Kullanılan kartlar', 'hepsi' => 'Tüm aktif kartlar'];
}

/** Tür → yeni kart açan modül ('cari' | 'stok' | null = açılmaz). */
function sebo_oto_modul(string $tur): ?string
{
    return match ($tur) {
        'cari' => 'cari',
        'stok', 'ambalaj', 'palet' => 'stok',
        default => null,
    };
}

/** Çekirdekleri yükler (sayfa/uç çağırır; yüklü değilse modül "kullanılamaz" sayılır). */
function sebo_oto_cekirdekleri_yukle(): void
{
    if (!function_exists('depo_gecis_aktif')) require_once __DIR__ . '/depo_core.php';
    if (!function_exists('cari_kart_kaydet')) require_once __DIR__ . '/cari_core.php';
    if (!function_exists('stok_kart_hizli_ekle')) require_once __DIR__ . '/stok_core.php';
    if (!function_exists('kasa_hareket_ekle')) require_once __DIR__ . '/kasa_core.php';
    if (!function_exists('fatura_kaydet')) require_once __DIR__ . '/fatura_core.php';
}

/** Modülün şeması hazır mı? Hazır değilse neden (kullanıcı metni), hazırsa ''. */
function sebo_oto_modul_engel(PDO $pdo, string $modul, string $tur): string
{
    if ($modul === 'cari') {
        return function_exists('cari_hazir') && cari_hazir($pdo) ? '' : 'Cari şeması kurulmamış.';
    }
    if ($modul === 'stok') {
        if (!function_exists('stok_hazir') || !stok_hazir($pdo)) return 'Stok şeması kurulmamış.';
        if (($tur === 'ambalaj' || $tur === 'palet')) {
            if (!stok_ek_hazir($pdo)) return 'Stok kartı ambalaj alanları kurulmamış (Şema Migrasyon › Stok ek alanlar).';
            if (sebo_oto_ambalaj_tip_id($pdo, $tur === 'ambalaj' ? 'kasa' : 'palet') === null) {
                return 'Stok Tanımları\'nda aktif "' . ($tur === 'ambalaj' ? 'KASA' : 'PALET') . '" ambalaj tipi yok.';
            }
        }
        return '';
    }
    return 'Bu türde yeni kart açılmaz; elle eşleyin.';
}

function sebo_oto_ambalaj_tip_id(PDO $pdo, string $kod): ?int
{
    try {
        $st = $pdo->prepare("SELECT id FROM stok_tanimlar WHERE tur = 'ambalaj_tip' AND kod = ? AND aktif = 1 ORDER BY id LIMIT 1");
        $st->execute([$kod]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    } catch (PDOException $e) {
        return null;
    }
}

/** Eşlemesi olmayan, işlenecek SEBO kartları (çok kullanılan önce). @return list<array<string,mixed>> */
function sebo_oto_adaylar(PDO $pdo, string $tur, string $kapsam): array
{
    $kul = $kapsam === 'kullanilan' && in_array($tur, ['cari', 'stok', 'ambalaj', 'palet'], true);
    $sql = 'SELECT k.* FROM sebo_kartlar k LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar
            WHERE k.tur = ? AND k.silindi = 0 AND e.id IS NULL AND ' . ($kul ? 'k.kullanim_say > 0' : '(k.pasif = 0 OR k.kullanim_say > 0)')
        . ' ORDER BY k.kullanim_say DESC, k.sebo_anahtar LIMIT ' . SEBO_OTO_AZAMI;
    $st = $pdo->prepare($sql);
    $st->execute([$tur]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Eşleme dizini: fold(ad) → en küçük aktif yerel id; $kodla (yalnız kullanıcı) fold(kod) → id. */
function sebo_oto_dizin(array $secenekler, bool $kodla): array
{
    $d = ['ad' => [], 'kod' => []];
    ksort($secenekler);
    foreach ($secenekler as $s) {
        if (!$s['aktif']) continue;
        foreach ($kodla ? ['ad', 'kod'] : ['ad'] as $a) {
            $f = sebo_fold((string)$s[$a]);
            if ($f !== '' && !isset($d[$a][$f])) $d[$a][$f] = (int)$s['id'];
        }
    }
    return $d;
}

function sebo_oto_bul(array $kart, array $dizin): ?int
{
    $a = sebo_fold(sebo_oto_ad($kart));
    if ($a !== '' && isset($dizin['ad'][$a])) return $dizin['ad'][$a];
    $k = sebo_fold((string)($kart['kod'] ?? ''));
    if ($k !== '' && isset($dizin['kod'][$k])) return $dizin['kod'][$k];
    return null;
}

/** Yeni kartın adı (SEBO adı; boşsa kodu). */
function sebo_oto_ad(array $kart): string
{
    $ad = trim((string)($kart['ad'] ?? ''));
    return $ad !== '' ? $ad : trim((string)($kart['kod'] ?? ''));
}

/** Kullanım rollerine göre cari tipi. */
function sebo_oto_cari_tip(PDO $pdo, array $kart): string
{
    $rol = json_decode((string)($kart['kullanim'] ?? ''), true) ?: [];
    $tipler = cari_tipler($pdo);
    $mus = (int)($rol['musteri'] ?? 0) > 0;
    $mst = (int)($rol['mustahsil'] ?? 0) > 0;
    $ilk = (string)(array_key_first($tipler) ?? 'musteri');
    if ($mst && !$mus) return isset($tipler['mustahsil']) ? 'mustahsil' : (isset($tipler['tedarikci']) ? 'tedarikci' : $ilk);
    if ($mst && $mus && isset($tipler['ikisi'])) return 'ikisi';
    return isset($tipler['musteri']) ? 'musteri' : $ilk;
}

/** SEBO kartının ana birimi (ek.birim_ref); okunmadıysa ya da bizde karşılığı yoksa null. */
function sebo_oto_birim(array $kart): ?string
{
    $b = (int)((json_decode((string)($kart['ek'] ?? ''), true) ?: [])['birim_ref'] ?? 0);
    return match ($b) { 1 => 'adet', 2 => 'kg', 3 => 'm', default => null };
}

/** Yerel kart açar (ana birim SEBO'dan). @return array{id:?int,hata:string} */
function sebo_oto_kart_ac(PDO $pdo, string $tur, array $kart, int $uid): array
{
    $ad = sebo_oto_ad($kart);
    if (mb_strlen($ad) < 2) return ['id' => null, 'hata' => 'SEBO adı çok kısa'];
    $modul = sebo_oto_modul($tur);
    if ($modul === 'cari') {
        $g = ['kod' => '', 'unvan' => mb_substr($ad, 0, 200), 'tip' => sebo_oto_cari_tip($pdo, $kart), 'para_birimi' => 'TRY', 'aktif' => '1'];
        $kod = cari_kod_normalize((string)($kart['kod'] ?? ''));
        $hizli = function_exists('cari_ek_hazir') && cari_ek_hazir($pdo);
        if ($kod !== '' && preg_match('/^[A-Z0-9._-]{1,30}$/', $kod)) {
            $r = cari_kart_kaydet($pdo, ['kod' => $kod] + $g, $uid, null, $hizli);
            if ($r['ok']) return ['id' => (int)$r['id'], 'hata' => ''];
        }
        $r = cari_kart_kaydet($pdo, $g, $uid, null, $hizli);
        return $r['ok'] ? ['id' => (int)$r['id'], 'hata' => ''] : ['id' => null, 'hata' => (string)$r['hata']];
    }
    if ($modul === 'stok') {
        $urun = $tur === 'stok';
        $g = ['ad' => mb_substr($ad, 0, 200), 'tip' => $urun ? 'urun' : 'malzeme', 'ana_birim' => sebo_oto_birim($kart) ?? ($urun ? 'kg' : 'adet')];
        if (!$urun) {
            $g['ambalaj_tip_id'] = (string)sebo_oto_ambalaj_tip_id($pdo, $tur === 'ambalaj' ? 'kasa' : 'palet');
            $kg = $kart['agirlik'] ?? null;
            $g['birim_dara_kg'] = is_numeric($kg) && (float)$kg > 0 && (float)$kg <= 1000 ? rtrim(rtrim(sprintf('%.3F', (float)$kg), '0'), '.') : '';
        }
        $r = stok_kart_hizli_ekle($pdo, $g, $uid);
        return $r['ok'] ? ['id' => (int)$r['id'], 'hata' => ''] : ['id' => null, 'hata' => (string)$r['hata']];
    }
    return ['id' => null, 'hata' => 'Bu türde yeni kart açılmaz'];
}

/**
 * Önizleme ($uygula=false; hiçbir şey yazmaz) ya da uygulama. $izin: ['cari'=>bool,'stok'=>bool] kart açma izni.
 * @return array{turler:array<string,array{esle:int,yeni:int,atla:int,hata:int,neden:string,hatalar:list<string>}>,toplam:array{esle:int,yeni:int,atla:int,hata:int}}
 */
function sebo_oto_esle(PDO $pdo, string $kapsam, bool $uygula, int $uid, array $izin): array
{
    if (!isset(sebo_oto_kapsamlar()[$kapsam])) throw new InvalidArgumentException('Geçersiz kapsam.');
    $sonuc = ['turler' => [], 'toplam' => ['esle' => 0, 'yeni' => 0, 'atla' => 0, 'hata' => 0]];
    foreach (array_keys(sebo_kart_turleri()) as $tur) {
        $s = ['esle' => 0, 'yeni' => 0, 'atla' => 0, 'hata' => 0, 'neden' => '', 'hatalar' => []];
        $hata = static function (array $k, string $m) use (&$s): void {
            $s['hata']++;
            if (count($s['hatalar']) < 5) $s['hatalar'][] = sebo_oto_ad($k) . ': ' . $m;
        };
        $adaylar = sebo_oto_adaylar($pdo, $tur, $kapsam);
        $modul = sebo_oto_modul($tur);
        $engel = match (true) {
            $tur === 'kullanici' => 'Kullanıcı bu düğmeyle açılmaz; köprü çalışırken girişsiz kaydı kendiliğinden açılır ya da elle eşleyin.',
            $modul === null => 'Depo bu düğmeyle açılmaz; köprü çalışırken kendiliğinden açılır ya da Depo Tanımları\'ndan açın.',
            default => sebo_oto_modul_engel($pdo, $modul, $tur),
        };
        if ($engel === '' && !($izin[$modul] ?? false)) $engel = 'Yeni kart açma yetkiniz yok.';
        $dizin = $adaylar ? sebo_oto_dizin(sebo_yerel_secenekler($pdo, $tur, null, 1_000_000), $tur === 'kullanici') : ['ad' => [], 'kod' => []];
        $sanal = -1;   // önizlemede açılacak kartın yer tutucu id'si (aynı adlı ikinci SEBO kartı onu bulsun)
        foreach ($adaylar as $k) {
            $yid = sebo_oto_bul($k, $dizin);
            $yeni = $yid === null;
            if ($yeni) {
                if ($engel !== '') { $s['atla']++; continue; }
                if (mb_strlen(sebo_oto_ad($k)) < 2) { $hata($k, 'SEBO adı çok kısa'); continue; }
            }
            if (!$uygula) {
                if ($yeni) $dizin['ad'][sebo_fold(sebo_oto_ad($k))] = $sanal--;
                $s[$yeni ? 'yeni' : 'esle']++;
                continue;
            }
            if ($yid !== null && $yid < 0) { $s['esle']++; continue; }   // olmaz (uygulamada sanal id yok); savunma
            try {
                if ($yeni) {
                    $ac = sebo_oto_kart_ac($pdo, $tur, $k, $uid);
                    if ($ac['id'] === null) { $hata($k, $ac['hata']); continue; }
                    $yid = $ac['id'];
                }
                sebo_esleme_kaydet($pdo, $tur, (string)$k['sebo_anahtar'], $yid, false, SEBO_OTO_NOT, $uid);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('[sebo_oto_esle] ' . $tur . ' ' . $k['sebo_anahtar'] . ': ' . $e->getMessage());
                $hata($k, $e instanceof InvalidArgumentException ? $e->getMessage() : 'kaydedilemedi' . ($yeni && $yid !== null ? ' (kart açıldı, eşlenemedi #' . $yid . ')' : ''));
                continue;
            }
            if ($yeni) $dizin['ad'][sebo_fold(sebo_oto_ad($k))] = $yid;   // bağ kesinleşince: aynı adlı sonraki SEBO kartı bu karta
            $s[$yeni ? 'yeni' : 'esle']++;
        }
        if ($s['atla'] > 0) $s['neden'] = $engel;
        $sonuc['turler'][$tur] = $s;
        foreach (['esle', 'yeni', 'atla', 'hata'] as $a) $sonuc['toplam'][$a] += $s[$a];
    }
    if ($uygula && function_exists('audit_log_event')) {
        audit_log_event('oto_esle', 'sebo_esleme', 0, null, ['kapsam' => $kapsam, 'toplam' => $sonuc['toplam'],
            'turler' => array_map(static fn(array $t): array => ['esle' => $t['esle'], 'yeni' => $t['yeni'], 'atla' => $t['atla'], 'hata' => $t['hata']], $sonuc['turler'])]);
    }
    return $sonuc;
}

/** Kapı (TEK fonksiyon; Özet kartı + uç): eşleme yazma + içerik anahtarı ui.sebo.oto_esle (varsayılan kapalı, yönetici açık). */
function sebo_oto_esle_can(): bool
{
    return sebo_esleme_yaz_can() && function_exists('icerik_can') && icerik_can('sebo.oto_esle');
}

/** Kart açma izinleri (TEK yer; sayfa önizlemesi ve uç aynı fonksiyonu çağırır). Çekirdekleri yükler. */
function sebo_oto_izin(): array
{
    sebo_oto_cekirdekleri_yukle();
    require_once __DIR__ . '/hizli_kart.php';
    return [
        'cari' => hizli_kart_izin('cari', 'create'),
        'stok' => hizli_kart_izin('stok', 'create'),
    ];
}

// ---------------------------------------------------------
// ONAYLI YENİ KART (sahip kararı 2026-12-21: "eşleme olmayan kartlar için yeni açılabilir ve benden onay alabilir").
// Palet geçişi › Eşleşmeyen fişler'de kullanıcı tek tek işaretler, onay penceresinde listeyi görür; YALNIZ işaretlenenler açılır.
// Kart, otomatik eşlemenin açan çekirdeğiyle (sebo_oto_kart_ac) açılır ve hemen SEBO kartına bağlanır. Aynı ADLI (stokta tüm stok
// kartları) ya da cari için aynı KODLU yerel kart (pasif dahil) varsa açılmaz: tek aktif aday "Öneri: eşle", birden çok aday
// "elle eşleyin", yalnız pasif aday "aktif edin ya da elle eşleyin" (çift kart yok). Adı okunmamış SEBO kartı açılmaz
// (önce Köprü › Tam yeniden oku). Kod yalnız caride bakılır. Şube / depo / kullanıcı açılmaz. Uç yalnız yönetici (sekme gibi). Her açılış audit'e (açan kullanıcıyla) yazılır.
// SEBO'ya (Firebird) hiçbir şey yazmaz.
// ---------------------------------------------------------
const SEBO_ONAYLI_NOT = 'ONAYLI YENİ KART';
const SEBO_ONAYLI_AZAMI = 50;   // bir onayda açılacak en çok kart

/**
 * Çift kart koruması dizini: fold(ad) / fold(kod) → [[id, aktif], …] (PASİF DAHİL, aday sırası id artan).
 * Stok türlerinde (ürün / kasa / palet) TÜM stok kartlarına bakılır (başka tipte aynı adlı kart da çift sayılır).
 */
function sebo_yeni_kart_dizin(PDO $pdo, string $tur): array
{
    $d = ['ad' => [], 'kod' => []];
    if (sebo_oto_modul($tur) === 'stok') {
        $sec = [];
        foreach ($pdo->query('SELECT id, kod, ad, aktif FROM stok_kartlar ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sec[(int)$r['id']] = ['id' => (int)$r['id'], 'kod' => trim((string)$r['kod']), 'ad' => trim((string)$r['ad']), 'aktif' => (int)$r['aktif'] === 1];
        }
    } else {
        $sec = sebo_yerel_secenekler($pdo, $tur, null, 1_000_000);
        ksort($sec);
    }
    foreach ($sec as $s) {
        foreach (['ad', 'kod'] as $a) {
            $f = sebo_fold((string)$s[$a]);
            if ($f !== '') $d[$a][$f][] = [(int)$s['id'], (bool)$s['aktif']];
        }
    }
    return $d;
}

/**
 * Çift kart adaylarından sonuç: tek aktif aday → öneri (bu türde eşlenebiliyorsa düğmeli); birden çok aktif → belirsiz (elle);
 * yalnız pasif → pasif kart (önce aktif edin ya da elle eşleyin). @param list<array{0:int,1:bool}> $adaylar
 * @return array{neden:string,benzer:?int,benzer_esle:bool}
 */
function sebo_yeni_kart_benzer(PDO $pdo, string $tur, array $adaylar, string $neye): array
{
    $aktif = array_values(array_filter($adaylar, static fn(array $x): bool => $x[1]));
    if (count($aktif) > 1) return ['neden' => 'Bizde aynı ' . $neye . ' birden çok kart var; elle eşleyin.', 'benzer' => null, 'benzer_esle' => false];
    if (count($aktif) === 1) {
        $id = (int)$aktif[0][0];
        $uygun = sebo_yerel_secenekler($pdo, $tur, $id) !== [];
        return ['neden' => 'Bizde aynı ' . $neye . ' kart var' . ($uygun ? '.' : ' (başka türde; elle eşleyin).'), 'benzer' => $id, 'benzer_esle' => $uygun];
    }
    return ['neden' => 'Bizde aynı ' . $neye . ' pasif kart var; kartı aktif edin ya da elle eşleyin.', 'benzer' => (int)$adaylar[0][0], 'benzer_esle' => false];
}

/**
 * Onaylı yeni kart ön kontrolü (Palet geçişi sayfası ve uç AYNI fonksiyonu çağırır; yalnız okur).
 * $onbellek: istek içi tür önbelleği (dizin + modül engeli). $izin: sebo_oto_izin().
 * benzer: çift kart adayı (öneri); benzer_esle: o karta bu türde tek tıkla eşlenebilir mi.
 * @return array{acilir:bool,neden:string,benzer:?int,benzer_esle:bool,kart:?array<string,mixed>,yerel_kod:string,tip_etiket:string}
 */
function sebo_yeni_kart_on(PDO $pdo, string $tur, string $anahtar, array &$onbellek, array $izin): array
{
    $o = ['acilir' => false, 'neden' => '', 'benzer' => null, 'benzer_esle' => false, 'kart' => null, 'yerel_kod' => '', 'tip_etiket' => ''];
    $modul = sebo_kart_tur_gecerli($tur) ? sebo_oto_modul($tur) : null;
    if ($modul === null) { $o['neden'] = 'Bu türde bizde yeni kart açılmaz; elle eşleyin.'; return $o; }
    if (!isset($onbellek[$tur])) {
        $engel = sebo_oto_modul_engel($pdo, $modul, $tur);
        if ($engel === '' && !($izin[$modul] ?? false)) $engel = 'Yeni kart açma yetkiniz yok.';
        $onbellek[$tur] = ['engel' => $engel, 'dizin' => $engel === '' ? sebo_yeni_kart_dizin($pdo, $tur) : ['ad' => [], 'kod' => []]];
    }
    if ($onbellek[$tur]['engel'] !== '') { $o['neden'] = $onbellek[$tur]['engel']; return $o; }
    $st = $pdo->prepare('SELECT k.*, e.id AS esleme_id FROM sebo_kartlar k LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar
        WHERE k.tur = ? AND k.sebo_anahtar = ? LIMIT 1');
    $st->execute([$tur, $anahtar]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    if ($k === false || trim((string)($k['ad'] ?? '')) === '') {
        $o['neden'] = 'SEBO kartı bizde okunmadı (adı yok). Önce Köprü › Tam yeniden oku; SEBO\'da silindiyse aşağıdan doğrudan eşleyin.';
        return $o;
    }
    $o['kart'] = $k;
    if ((int)$k['silindi'] === 1) { $o['neden'] = 'SEBO\'da silinmiş kart.'; return $o; }
    if ($k['esleme_id'] !== null) { $o['neden'] = 'Zaten eşli.'; return $o; }
    $ad = trim((string)$k['ad']);
    if (mb_strlen($ad) < 2) { $o['neden'] = 'SEBO adı çok kısa.'; return $o; }
    $dizin = $onbellek[$tur]['dizin'];
    $fa = sebo_fold($ad);
    $fk = sebo_fold((string)($k['kod'] ?? ''));
    if (isset($dizin['ad'][$fa])) return sebo_yeni_kart_benzer($pdo, $tur, $dizin['ad'][$fa], 'adlı') + $o;
    // Kod yalnız caride bakılır: SEBO kodu bizde de kod olur. Stokta kod otomatik verilir ve kod sıraları bağımsızdır.
    if ($modul === 'cari' && $fk !== '' && isset($dizin['kod'][$fk])) return sebo_yeni_kart_benzer($pdo, $tur, $dizin['kod'][$fk], 'kodlu') + $o;
    if ($modul === 'cari') {
        $kod = cari_kod_normalize((string)($k['kod'] ?? ''));
        $o['yerel_kod'] = $kod !== '' && preg_match('/^[A-Z0-9._-]{1,30}$/', $kod) ? $kod : 'otomatik';
        $tipler = cari_tipler($pdo);
        $tip = sebo_oto_cari_tip($pdo, $k);
        $o['tip_etiket'] = (string)($tipler[$tip] ?? $tip);
    } else {
        $o['yerel_kod'] = 'otomatik';
        $o['tip_etiket'] = match ($tur) { 'stok' => 'Ürün', 'ambalaj' => 'Kasa', default => 'Palet' };
    }
    $o['acilir'] = true;
    return $o;
}

/**
 * Kullanıcının onayladığı kartları açar ve SEBO kartına bağlar. Her kart ayrı korunur (biri hata verse diğerleri sürer).
 * Aynı onaydaki iki SEBO kartı aynı adı taşıyorsa ikincisi açılmaz (çift kart yok; ilki açıldıktan sonra dizine girer).
 * @param list<array{0:string,1:string}> $secim [tür, SEBO anahtarı]
 * @return array{acilan:list<array{tur:string,anahtar:string,ad:string,id:int,kod:string,kod_farkli:bool}>,hatalar:list<string>}
 */
function sebo_yeni_kart_ac_onayli(PDO $pdo, array $secim, int $uid, array $izin): array
{
    $o = ['acilan' => [], 'hatalar' => []];
    if (count($secim) > SEBO_ONAYLI_AZAMI) throw new InvalidArgumentException('Bir seferde en çok ' . SEBO_ONAYLI_AZAMI . ' kart açılabilir.');
    $onbellek = [];
    $gorulen = [];
    foreach ($secim as [$tur, $anahtar]) {
        $tur = (string)$tur;
        $anahtar = (string)$anahtar;
        if (isset($gorulen[$tur . '|' . $anahtar])) continue;
        $gorulen[$tur . '|' . $anahtar] = true;
        $on = sebo_yeni_kart_on($pdo, $tur, $anahtar, $onbellek, $izin);
        $etiket = ($on['kart'] !== null ? trim((string)$on['kart']['ad']) : '') ?: ('SEBO ' . $anahtar);
        if (!$on['acilir']) { $o['hatalar'][] = $etiket . ': ' . $on['neden']; continue; }
        $yid = null;
        try {
            $ac = sebo_oto_kart_ac($pdo, $tur, $on['kart'], $uid);
            if ($ac['id'] === null) { $o['hatalar'][] = $etiket . ': ' . $ac['hata']; continue; }
            $yid = (int)$ac['id'];
            // Kart açıldı: bağ başarısız olsa da aynı adlı (cari: aynı kodlu) ikinci kart açılmasın
            $onbellek[$tur]['dizin']['ad'][sebo_fold(trim((string)$on['kart']['ad']))][] = [$yid, true];
            $fk = sebo_fold((string)($on['kart']['kod'] ?? ''));
            if ($fk !== '') $onbellek[$tur]['dizin']['kod'][$fk][] = [$yid, true];
            $bag = sebo_esleme_kaydet($pdo, $tur, $anahtar, $yid, false, SEBO_ONAYLI_NOT, $uid);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[sebo_yeni_kart_ac_onayli] ' . $tur . ' ' . $anahtar . ': ' . $e->getMessage());
            $o['hatalar'][] = $etiket . ': ' . ($e instanceof InvalidArgumentException ? $e->getMessage() : 'kaydedilemedi')
                . ($yid !== null ? ' (kart açıldı #' . $yid . ', eşlenemedi; elle eşleyin)' : '');
            continue;
        }
        // Gerçek kod (cari: SEBO kodu kaydedilemezse çekirdek otomatik koda düşer; önizlemedekinden farklıysa bildirilir)
        $kodT = sebo_oto_modul($tur) === 'cari' ? 'cari_kartlar' : 'stok_kartlar';
        $kodSt = $pdo->prepare('SELECT kod FROM ' . $kodT . ' WHERE id = ?');
        $kodSt->execute([$yid]);
        $kod = (string)($kodSt->fetchColumn() ?: '');
        if (function_exists('audit_log_event')) {
            audit_log_event('yeni_kart_onayli', 'sebo_esleme', (int)($bag['yeni']['id'] ?? 0), null, ['tur' => $tur, 'sebo_anahtar' => $anahtar, 'ad' => $etiket,
                'yerel_tablo' => $kodT, 'yerel_id' => $yid, 'kod' => $kod, 'onaylayan' => $uid]);
        }
        $o['acilan'][] = ['tur' => $tur, 'anahtar' => $anahtar, 'ad' => $etiket, 'id' => $yid, 'kod' => $kod,
            'kod_farkli' => $on['yerel_kod'] !== 'otomatik' && $kod !== $on['yerel_kod']];
    }
    return $o;
}
