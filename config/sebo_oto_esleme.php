<?php
// =========================================================
// config/sebo_oto_esleme.php — SEBO Eşleme › OTOMATİK EŞLEME (include-only; yalnız fonksiyon bildirir)
//
// Sahip kararı (2026-12, test ortamı): "eşleşenleri oto eşlesin, eşleşmeyenler için yeni kayıt açsın".
//   1) Eşlemesi olmayan SEBO kartı, aynı ADLI (TR harf-duyarsız) ya da aynı KODLU aktif yerel karta bağlanır.
//      Birden çok aday varsa en küçük id'li seçilir (deterministik; tahmin yok).
//   2) Aday yoksa yerel kart AÇILIR (modülün kendi yazma çekirdeğiyle) ve ona bağlanır:
//        cari    → cari_kart_kaydet() (tip: kullanıma göre müşteri / müstahsil; kod = SEBO kodu, uygun değilse otomatik)
//        stok    → stok_kart_hizli_ekle() tip ürün, birim kg
//        ambalaj → stok_kart_hizli_ekle() tip malzeme, ambalaj tipi Kasa, birim dara = SEBO ağırlığı
//        palet   → stok_kart_hizli_ekle() tip malzeme, ambalaj tipi Palet, birim dara = SEBO ağırlığı
//        şube / depo → depo_ekle()
//        kullanıcı → AÇILMAZ (oturum açan kişi = kullanıcı; yalnız eşlenir)
//   Bağ sebo_esleme_kaydet() ile yazılır (yeni kartın ilk bağı birincil olur). Her yazma kendi audit'ini yazar; ayrıca özet audit.
// Kapsam: 'kullanilan' = palet fişlerinde kullanılan kartlar (şube/depo/kullanıcı için kullanım tutulmadığından tümü);
//         'hepsi' = SEBO'daki tüm aktif kartlar (+ pasif ama kullanılanlar). SEBO'da silinmiş kart hiç işlenmez.
// Yetki ÇAĞIRANIN işi: sebo_esleme_kaydet.php `sebo_esleme_yaz_can()` + kart açma izni ($izin: cari/stok/depo → bool).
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

/** Tür → yeni kart açan modül ('cari' | 'stok' | 'depo' | null = açılmaz). */
function sebo_oto_modul(string $tur): ?string
{
    return match ($tur) {
        'cari' => 'cari',
        'stok', 'ambalaj', 'palet' => 'stok',
        'sube', 'depo' => 'depo',
        default => null,
    };
}

/** Çekirdekleri yükler (sayfa/uç çağırır; yüklü değilse modül "kullanılamaz" sayılır). */
function sebo_oto_cekirdekleri_yukle(): void
{
    if (!function_exists('cari_kart_kaydet')) require_once __DIR__ . '/cari_core.php';
    if (!function_exists('stok_kart_hizli_ekle')) require_once __DIR__ . '/stok_core.php';
    if (!function_exists('depo_ekle')) require_once __DIR__ . '/depo_core.php';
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
    if ($modul === 'depo') {
        return function_exists('depo_hazir') && depo_hazir($pdo) ? '' : 'Depo tabloları kurulmamış (Şema Migrasyon › Depolar).';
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

/** Eşleme dizini: fold(ad) / fold(kod) → en küçük aktif yerel id. */
function sebo_oto_dizin(array $secenekler): array
{
    $d = ['ad' => [], 'kod' => []];
    ksort($secenekler);
    foreach ($secenekler as $s) {
        if (!$s['aktif']) continue;
        foreach (['ad', 'kod'] as $a) {
            $f = sebo_fold((string)$s[$a]);
            if ($f !== '' && !isset($d[$a][$f])) $d[$a][$f] = (int)$s['id'];
        }
    }
    return $d;
}

function sebo_oto_bul(array $kart, array $dizin): ?int
{
    $a = sebo_fold((string)($kart['ad'] ?? ''));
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
    if ($mst && !$mus) return isset($tipler['mustahsil']) ? 'mustahsil' : (isset($tipler['tedarikci']) ? 'tedarikci' : array_key_first($tipler));
    if ($mst && $mus && isset($tipler['ikisi'])) return 'ikisi';
    return isset($tipler['musteri']) ? 'musteri' : (string)array_key_first($tipler);
}

/** Yerel kart açar. @return array{id:?int,hata:string} */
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
        $g = ['ad' => mb_substr($ad, 0, 200), 'tip' => $urun ? 'urun' : 'malzeme', 'ana_birim' => $urun ? 'kg' : 'adet'];
        if (!$urun) {
            $g['ambalaj_tip_id'] = (string)sebo_oto_ambalaj_tip_id($pdo, $tur === 'ambalaj' ? 'kasa' : 'palet');
            $kg = $kart['agirlik'] ?? null;
            $g['birim_dara_kg'] = is_numeric($kg) && (float)$kg > 0 && (float)$kg <= 1000 ? rtrim(rtrim(sprintf('%.3F', (float)$kg), '0'), '.') : '';
        }
        $r = stok_kart_hizli_ekle($pdo, $g, $uid);
        return $r['ok'] ? ['id' => (int)$r['id'], 'hata' => ''] : ['id' => null, 'hata' => (string)$r['hata']];
    }
    if ($modul === 'depo') {
        $r = depo_ekle($pdo, ['ad' => $ad]);
        return $r['ok'] ? ['id' => (int)$r['id'], 'hata' => ''] : ['id' => null, 'hata' => (string)$r['hata']];
    }
    return ['id' => null, 'hata' => 'Bu türde yeni kart açılmaz'];
}

/**
 * Önizleme ($uygula=false; hiçbir şey yazmaz) ya da uygulama. $izin: ['cari'=>bool,'stok'=>bool,'depo'=>bool] kart açma izni.
 * @return array{turler:array<string,array{esle:int,yeni:int,atla:int,hata:int,neden:string,hatalar:list<string>}>,toplam:array{esle:int,yeni:int,atla:int,hata:int}}
 */
function sebo_oto_esle(PDO $pdo, string $kapsam, bool $uygula, int $uid, array $izin): array
{
    if (!isset(sebo_oto_kapsamlar()[$kapsam])) throw new InvalidArgumentException('Geçersiz kapsam.');
    $sonuc = ['turler' => [], 'toplam' => ['esle' => 0, 'yeni' => 0, 'atla' => 0, 'hata' => 0]];
    foreach (array_keys(sebo_kart_turleri()) as $tur) {
        $s = ['esle' => 0, 'yeni' => 0, 'atla' => 0, 'hata' => 0, 'neden' => '', 'hatalar' => []];
        $adaylar = sebo_oto_adaylar($pdo, $tur, $kapsam);
        $modul = sebo_oto_modul($tur);
        $engel = $modul === null ? 'Kullanıcı açılmaz; eşleşmeyeni elle eşleyin.' : sebo_oto_modul_engel($pdo, $modul, $tur);
        if ($engel === '' && !($izin[$modul] ?? false)) $engel = 'Yeni kart açma yetkiniz yok.';
        $dizin = sebo_oto_dizin(sebo_yerel_secenekler($pdo, $tur));
        $sanal = -1;   // önizlemede açılacak kartın yer tutucu id'si (aynı adlı ikinci SEBO kartı onu bulsun)
        foreach ($adaylar as $k) {
            $anahtar = (string)$k['sebo_anahtar'];
            $yid = sebo_oto_bul($k, $dizin);
            $yeni = false;
            if ($yid === null) {
                if ($engel !== '') { $s['atla']++; continue; }
                if (!$uygula) {
                    $yid = $sanal--;
                } else {
                    $ac = sebo_oto_kart_ac($pdo, $tur, $k, $uid);
                    if ($ac['id'] === null) {
                        $s['hata']++;
                        if (count($s['hatalar']) < 5) $s['hatalar'][] = sebo_oto_ad($k) . ': ' . $ac['hata'];
                        continue;
                    }
                    $yid = $ac['id'];
                }
                $yeni = true;
                foreach (['ad' => sebo_oto_ad($k), 'kod' => (string)$k['kod']] as $a => $v) {
                    $f = sebo_fold($v);
                    if ($f !== '' && !isset($dizin[$a][$f])) $dizin[$a][$f] = $yid;
                }
            }
            if ($uygula && $yid > 0) {
                try {
                    sebo_esleme_kaydet($pdo, $tur, $anahtar, $yid, false, SEBO_OTO_NOT, $uid);
                } catch (InvalidArgumentException $e) {
                    $s['hata']++;
                    if (count($s['hatalar']) < 5) $s['hatalar'][] = sebo_oto_ad($k) . ': ' . $e->getMessage();
                    continue;
                }
            }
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

/** Kart açma izinleri (TEK yer; sayfa önizlemesi ve uç aynı fonksiyonu çağırır). Çekirdekleri yükler. */
function sebo_oto_izin(): array
{
    sebo_oto_cekirdekleri_yukle();
    require_once __DIR__ . '/hizli_kart.php';
    return [
        'cari' => hizli_kart_izin('cari', 'create'),
        'stok' => hizli_kart_izin('stok', 'create'),
        'depo' => function_exists('is_admin') && is_admin(),   // Depo Tanımları yalnız yönetici
    ];
}
