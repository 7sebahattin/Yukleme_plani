<?php
// =========================================================
// config/sebo_kopru_core.php — SEBO köprüsü Faz 1 çekirdeği (include-only; yalnız fonksiyon bildirir)
//
// 1) Köprü ucu (sebo_kopru.php) için imzalı istek işleyici: nabız · kartlar · kullanım · hata · tam_bitti
//    + Faz 2 palet · palet_sil · palet_tam_bitti (config/sebo_palet_core.php)
//    + araç yükleme aynası yukleme · yukleme_sil · yukleme_tam_bitti (config/sebo_yukleme_core.php)
//    + Faz 3 gonderim_al · gonderim_rezerv · gonderim_sonuc (config/sebo_gonderim_core.php; gönderim anahtarı VARSAYILAN KAPALI).
//    Kimlik: paylaşılan anahtarla HMAC (sebo_kopru_imza, config/sebo_senkron.php) + zaman penceresi + artan sayaç.
//    Anahtar DB'de TUTULMAZ: DB'de yalnız tuz; anahtar = HMAC(sunucu ana anahtarı HKS_CRED_KEY, tuz). Ya da sunucu
//    yapılandırmasında (config/local.php / ortam) SEBO_KOPRU_ANAHTAR sabiti (≥ 32 karakter) — o varsa o geçerlidir.
// 2) Eşleme: SEBO kartı → yerel kart (sebo_esleme). Öneri gösterilir, insan kaydeder; toplu otomatik eşleme ayrı: config/sebo_oto_esleme.php (v659).
// 3) Rapor: tür başına toplam / kullanılan / eşleşen / kullanılan ama eşleşmeyen (gönderime kapalı).
// SEBO verisi SEBO'daki gibi saklanır (büyük harf dönüşümü YOK — sahip kararı 6); insanın yazdığı not tr_buyuk() ile.
// Firebird'e BAĞLANMAZ, SEBO'ya hiçbir şey yazmaz (config/sebo_firebird.php'yi yüklemez — sitede Firebird yok).
// Yazan fonksiyonlar yetki KONTROL ETMEZ (uçların işi: sebo_esleme_kaydet.php); eşleme yazanlar audit_log_event yazar.
// =========================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/sebo_kopru_sema.php';
require_once __DIR__ . '/sebo_senkron.php';
require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/sebo_palet_core.php';   // Faz 2: palet fişi aynası (palet · palet_sil · palet_tam_bitti)
require_once __DIR__ . '/sebo_yukleme_core.php'; // Araç yükleme aynası (yukleme · yukleme_sil · yukleme_tam_bitti)
require_once __DIR__ . '/sebo_fatura_core.php';  // İhracat faturası aynası (fatura · fatura_sil · fatura_tam_bitti)
require_once __DIR__ . '/sebo_alis_core.php';    // Alış faturası + stok giriş fişi aynası (alis · stok_giris · *_sil · *_tam_bitti)
require_once __DIR__ . '/sebo_kasa_core.php';    // Kasa fişi aynası (kasa · kasa_sil · kasa_tam_bitti)
require_once __DIR__ . '/sebo_cari_hareket_core.php'; // Cari hareketleri aynası (cari_hareket · cari_hareket_tam_bitti; yalnız tam okuma)
require_once __DIR__ . '/sebo_ek_ayna_core.php'; // Ek aynalar: çek · dövizli fiş · stok dönüşüm · transfer (ek_ayna · ek_ayna_bitti; imzayla tam okuma)
require_once __DIR__ . '/sebo_maliyet_core.php'; // Maliyet tanımları aynası (maliyet: reçeteler + ortak tanımlar + güncel fiyatlar)
require_once __DIR__ . '/sebo_gonderim_core.php'; // Faz 3: SEBO'ya gönderim kuyruğu (gonderim_al · gonderim_rezerv · gonderim_sonuc)
require_once __DIR__ . '/sebo_duzeltme_core.php'; // v701: SEBO'daki var olan kaydı düzeltme
require_once __DIR__ . '/sebo_palet_duzelt_kuyruk.php'; // v705: Palet Fişleri'nde Düzelt / Sil → SEBO
require_once __DIR__ . '/sebo_palet_yeni.php'; // v706: Palet Fişleri'nde Ekle / Çoğalt → SEBO
require_once __DIR__ . '/sebo_kart_yaz.php'; // v710: cari ve stok kartları iki yönlü
require_once __DIR__ . '/sebo_stok_giris.php'; // v712: Stok Giriş Fişleri iki yönlü
require_once __DIR__ . '/sebo_yukleme_gonderim_core.php'; // araç yükleme gönderimi (taslak + hazırlık; kuyruk/köprü ucu sebo_gonderim_core ile ortak)

const SEBO_KOPRU_GOVDE_AZAMI = 4_000_000;
const SEBO_KOPRU_SATIR_AZAMI = 5000;
const SEBO_KOPRU_ARALIK_SN = 60;           // ajanın çalışırken tur aralığı (sn)
const SEBO_KOPRU_HIZLI_SN = 5;              // turlar arasında hızlı bakış (ajan 1.16.0: SEBO günlüğü / site kuyruğu ilerlediyse hemen tur)
const SEBO_KOPRU_ARALIK_DUR_SN = 120;      // durdurulmuşken yalnız nabız aralığı (sn)

// ---------------------------------------------------------------------------
// Kapılar (TEK yer; sayfa, yazma ucu ve menü aynı kapıyı çağırır)
// ---------------------------------------------------------------------------

/** Sayfa: yönetici ya da Roller'de muhasebe.sebo_esleme.read (varsayılan KAPALI). */
function sebo_esleme_can(): bool
{
    return function_exists('muhasebe_sayfa_can') && muhasebe_sayfa_can('sebo_esleme');
}

/** Eşleme kaydet / kaldır: yönetici ya da muhasebe.sebo_esleme.edit (+ read). */
function sebo_esleme_yaz_can(): bool
{
    return function_exists('muhasebe_sayfa_islem_can') && muhasebe_sayfa_islem_can('sebo_esleme', 'edit');
}

/** Köprüyü çalıştır/durdur, tam okuma iste, anahtar üret, ajan paketi: YALNIZ yönetici (sahip: "sadece ben açıp kapatabilmeliyim"). */
function sebo_kopru_yonet_can(): bool
{
    return function_exists('is_admin') && is_admin();
}

// ---------------------------------------------------------------------------
// Anahtar
// ---------------------------------------------------------------------------

function sebo_kopru_local_yukle(): void
{
    if ((!defined('SEBO_KOPRU_ANAHTAR') || !defined('HKS_CRED_KEY')) && is_file(__DIR__ . '/local.php')) {
        require_once __DIR__ . '/local.php';
    }
}

/** Sunucu yapılandırmasındaki sabit anahtar (varsa, ≥ 32 karakter) ya da ''. */
function sebo_kopru_sabit_anahtar(): string
{
    sebo_kopru_local_yukle();
    $v = defined('SEBO_KOPRU_ANAHTAR') ? (string)constant('SEBO_KOPRU_ANAHTAR') : (string)(getenv('SEBO_KOPRU_ANAHTAR') ?: '');
    return strlen($v) >= 32 ? $v : '';
}

/** Türetme için sunucu ana anahtarı (HKS_CRED_KEY, ≥ 16 karakter) ya da ''. */
function sebo_kopru_usta(): string
{
    sebo_kopru_local_yukle();
    if (defined('HKS_CRED_KEY') && is_string(HKS_CRED_KEY) && strlen(HKS_CRED_KEY) >= 16) return HKS_CRED_KEY;
    $v = (string)(getenv('HKS_CRED_KEY') ?: '');
    return strlen($v) >= 16 ? $v : '';
}

/** @return array<string,mixed>|null sebo_kopru tek satırı */
function sebo_kopru_satir(PDO $pdo): ?array
{
    try {
        $r = $pdo->query('SELECT * FROM sebo_kopru WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/** 'sabit' | 'turetilmis' | 'uretilmedi' (ana anahtar var, tuz yok) | 'ana_anahtar_yok' */
function sebo_kopru_anahtar_kaynak(PDO $pdo): string
{
    if (sebo_kopru_sabit_anahtar() !== '') return 'sabit';
    if (sebo_kopru_usta() === '') return 'ana_anahtar_yok';
    $tuz = (string)(sebo_kopru_satir($pdo)['anahtar_tuz'] ?? '');
    return $tuz === '' ? 'uretilmedi' : 'turetilmis';
}

/** İmza doğrulamada kullanılan anahtar ya da null (tanımlı değil). */
function sebo_kopru_anahtar(PDO $pdo): ?string
{
    $sabit = sebo_kopru_sabit_anahtar();
    if ($sabit !== '') return $sabit;
    $usta = sebo_kopru_usta();
    $tuz = (string)(sebo_kopru_satir($pdo)['anahtar_tuz'] ?? '');
    if ($usta === '' || $tuz === '') return null;
    return hash_hmac('sha256', 'sebo_kopru_anahtar_v1|' . $tuz, $usta);
}

/**
 * Yeni tuz → yeni anahtar (eskisi hemen geçersiz; sayaç sıfırlanır). Anahtarı DÖNDÜRÜR (ekranda bir kez gösterilir; DB'ye yazılmaz).
 * Sabit anahtar tanımlıysa ya da ana anahtar yoksa RuntimeException.
 */
function sebo_kopru_anahtar_uret(PDO $pdo, int $uid): string
{
    if (sebo_kopru_sabit_anahtar() !== '') throw new RuntimeException('Anahtar sunucu yapılandırmasında sabit (SEBO_KOPRU_ANAHTAR); buradan değiştirilemez.');
    if (sebo_kopru_usta() === '') throw new RuntimeException('Sunucu ana anahtarı (HKS_CRED_KEY) tanımlı değil; anahtar üretilemez.');
    $tuz = bin2hex(random_bytes(16));
    $st = $pdo->prepare('UPDATE sebo_kopru SET anahtar_tuz = ?, anahtar_tarih = ?, son_sayac = 0, updated_at = ?, updated_by = ? WHERE id = 1');
    $simdi = date('Y-m-d H:i:s');
    $st->execute([$tuz, $simdi, $simdi, $uid ?: null]);
    if ($st->rowCount() !== 1) throw new RuntimeException('Köprü durum satırı yok (migrate.php › SEBO Köprüsü kartını çalıştırın).');
    if (function_exists('audit_log_event')) audit_log_event('anahtar_uret', 'sebo_kopru', 1, null, ['anahtar_tarih' => $simdi]);
    return (string)sebo_kopru_anahtar($pdo);
}

/** Yönetici: çalış/dur isteği ve "tam yeniden oku". */
function sebo_kopru_durum_ayarla(PDO $pdo, ?string $durum, ?bool $tamIste, int $uid): void
{
    $eski = sebo_kopru_satir($pdo);
    if ($eski === null) throw new RuntimeException('Köprü durum satırı yok (migrate.php › SEBO Köprüsü kartını çalıştırın).');
    $set = []; $p = []; $yeni = [];
    if ($durum !== null) {
        if (!in_array($durum, ['calis', 'dur'], true)) throw new InvalidArgumentException('Geçersiz durum.');
        $set[] = 'durum_istek = ?'; $p[] = $durum; $yeni['durum_istek'] = $durum;
    }
    if ($tamIste !== null) { $set[] = 'tam_iste = ?'; $p[] = $tamIste ? 1 : 0; $yeni['tam_iste'] = $tamIste ? 1 : 0; }
    if (!$set) return;
    $set[] = 'updated_at = ?'; $p[] = date('Y-m-d H:i:s');
    $set[] = 'updated_by = ?'; $p[] = $uid ?: null;
    $pdo->prepare('UPDATE sebo_kopru SET ' . implode(', ', $set) . ' WHERE id = 1')->execute($p);
    if ($durum === 'calis' && ($eski['durum_istek'] ?? 'dur') !== 'calis') {
        require_once __DIR__ . '/sebo_ana_esleme.php';
        sebo_ana_calistirildi($pdo);
    }
    if (function_exists('audit_log_event')) {
        audit_log_event('durum', 'sebo_kopru', 1, array_intersect_key($eski, $yeni), $yeni);
    }
}

// ---------------------------------------------------------------------------
// Köprü ucu: imzalı istek
// ---------------------------------------------------------------------------

/**
 * Tek istek. $baslik: küçük harfli HTTP başlıkları (x-sebo-zaman, x-sebo-sayac, x-sebo-imza).
 * @return array{kod:int,yanit:array<string,mixed>}
 */
function sebo_kopru_istek(PDO $pdo, array $baslik, string $govde, ?int $simdi = null, string $ip = ''): array
{
    $simdi ??= time();
    $hata = static fn(int $kod, string $neden, string $mesaj): array => ['kod' => $kod, 'yanit' => ['ok' => false, 'hata' => $neden, 'mesaj' => $mesaj]];
    if (!sebo_kopru_hazir($pdo) || sebo_kopru_satir($pdo) === null) return $hata(503, 'kurulum', 'SEBO köprüsü tabloları kurulu değil.');
    $anahtar = sebo_kopru_anahtar($pdo);
    if ($anahtar === null) return $hata(503, 'anahtar_yok', 'Köprü anahtarı tanımlı değil.');
    if (strlen($govde) > SEBO_KOPRU_GOVDE_AZAMI) return $hata(413, 'buyuk', 'İstek gövdesi çok büyük.');
    $zaman = (string)($baslik['x-sebo-zaman'] ?? '');
    $sayac = (string)($baslik['x-sebo-sayac'] ?? '');
    $imza  = strtolower((string)($baslik['x-sebo-imza'] ?? ''));
    if (!ctype_digit($zaman) || !ctype_digit($sayac) || strlen($sayac) > 18 || !preg_match('/^[0-9a-f]{64}$/', $imza)) {
        return $hata(401, 'imza', 'İmza başlıkları eksik ya da bozuk.');
    }
    if (abs($simdi - (int)$zaman) > SEBO_KOPRU_ZAMAN_PENCERE) return $hata(401, 'zaman', 'İstek zamanı pencere dışında (saat farkı).');
    if (!hash_equals(sebo_kopru_imza($anahtar, (int)$zaman, (int)$sayac, $govde), $imza)) return $hata(401, 'imza', 'İmza geçersiz.');
    // Yeniden oynatma: sayaç kesin ARTMALI (tek satırda atomik).
    $st = $pdo->prepare('UPDATE sebo_kopru SET son_sayac = ? WHERE id = 1 AND son_sayac < ?');
    $st->execute([(int)$sayac, (int)$sayac]);
    if ($st->rowCount() !== 1) return $hata(409, 'tekrar', 'Sayaç eski (yeniden oynatma ya da ikinci ajan).');

    $veri = json_decode($govde, true);
    if (!is_array($veri)) return $hata(400, 'json', 'Gövde JSON değil.');
    $islem = (string)($veri['islem'] ?? '');
    try {
        $sonuc = match ($islem) {
            'nabiz'     => sebo_kopru_nabiz($pdo, $veri, $ip),
            'kartlar'   => sebo_kopru_kartlar($pdo, $veri),
            'kullanim'  => sebo_kopru_kullanim($pdo, $veri),
            'hata'      => sebo_kopru_hata_kaydet($pdo, $veri),
            'tam_bitti' => sebo_kopru_tam_bitti($pdo),
            'palet'           => sebo_kopru_palet($pdo, $veri),
            'palet_sil'       => sebo_kopru_palet_sil($pdo, $veri),
            'palet_tam_bitti' => sebo_kopru_palet_tam_bitti($pdo, $veri),
            'yukleme'           => sebo_kopru_yukleme($pdo, $veri),
            'yukleme_sil'       => sebo_kopru_yukleme_sil($pdo, $veri),
            'yukleme_tam_bitti' => sebo_kopru_yukleme_tam_bitti($pdo, $veri),
            'fatura'           => sebo_kopru_fatura($pdo, $veri),
            'fatura_sil'       => sebo_kopru_fatura_sil($pdo, $veri),
            'fatura_tam_bitti' => sebo_kopru_fatura_tam_bitti($pdo, $veri),
            'alis'             => sebo_kopru_alis($pdo, $veri),
            'alis_sil'         => sebo_kopru_alis_sil($pdo, $veri),
            'alis_tam_bitti'   => sebo_kopru_alis_tam_bitti($pdo, $veri),
            'stok_giris'           => sebo_kopru_alis($pdo, $veri, 'stok_giris'),
            'stok_giris_sil'       => sebo_kopru_alis_sil($pdo, $veri, 'stok_giris'),
            'stok_giris_tam_bitti' => sebo_kopru_alis_tam_bitti($pdo, $veri, 'stok_giris'),
            'satis'                => sebo_kopru_alis($pdo, $veri, 'satis'),
            'satis_sil'            => sebo_kopru_alis_sil($pdo, $veri, 'satis'),
            'satis_tam_bitti'      => sebo_kopru_alis_tam_bitti($pdo, $veri, 'satis'),
            'kasa'                 => sebo_kopru_kasa($pdo, $veri),
            'kasa_sil'             => sebo_kopru_kasa_sil($pdo, $veri),
            'kasa_tam_bitti'       => sebo_kopru_kasa_tam_bitti($pdo, $veri),
            'cari_hareket'           => sebo_kopru_cari_hareket($pdo, $veri),
            'cari_hareket_tam_bitti' => sebo_kopru_cari_hareket_tam_bitti($pdo, $veri),
            'ek_ayna'          => sebo_kopru_ek_ayna($pdo, $veri),
            'ek_ayna_bitti'    => sebo_kopru_ek_ayna_bitti($pdo, $veri),
            'maliyet'          => sebo_kopru_maliyet($pdo, $veri),
            'bekleyen'        => sebo_kopru_bekleyen($pdo),
            'gonderim_al'     => sebo_kopru_gonderim_al($pdo, $veri),
            'gonderim_rezerv' => sebo_kopru_gonderim_rezerv($pdo, $veri),
            'gonderim_sonuc'  => sebo_kopru_gonderim_sonuc($pdo, $veri),
            default     => null,
        };
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();   // yarım kalan ayna/kuyruk yazımı geri alınır
        return $hata(422, 'veri', $e->getMessage());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[sebo_kopru] ' . $islem . ': ' . $e->getMessage());
        return $hata(500, 'db', 'Sunucu veritabanı hatası (ayrıntı sunucu günlüğünde).');
    }
    if ($sonuc === null) return $hata(400, 'islem', 'Bilinmeyen işlem.');
    return ['kod' => 200, 'yanit' => ['ok' => true] + $sonuc];
}

/** Ajanın kendi bildirdiği durum: yalnız beyaz listedeki kısa alanlar saklanır. */
function sebo_kopru_ajan_durum_temizle(mixed $d): array
{
    if (!is_array($d)) return [];
    $o = [];
    foreach (['fb' => 20, 'fb_surum' => 40, 'hata_kategori' => 16, 'calisma' => 10, 'basladi' => 25, 'son_tur' => 25, 'php' => 20, 'gonderim' => 60] as $k => $uz) {
        if (isset($d[$k]) && is_scalar($d[$k])) $o[$k] = mb_substr(trim((string)$d[$k]), 0, $uz);
    }
    // Faz 3: ajanın bağlı olduğu veritabanının YALNIZ dosya adı (yol değil) — gönderim hedefiyle karşılaştırılır.
    if (isset($d['db']) && is_scalar($d['db'])) {
        $db = basename(str_replace('\\', '/', trim((string)$d['db'])));
        if (preg_match('/^[A-Za-z0-9_.\-]{1,80}$/', $db)) $o['db'] = $db;
    }
    if (isset($d['kart_say']) && is_array($d['kart_say'])) {
        foreach (array_keys(sebo_kart_turleri()) as $t) if (isset($d['kart_say'][$t]) && is_numeric($d['kart_say'][$t])) $o['kart_say'][$t] = (int)$d['kart_say'][$t];
    }
    if (isset($d['tur_ms']) && is_numeric($d['tur_ms'])) $o['tur_ms'] = (int)$d['tur_ms'];
    if (isset($d['palet_gunce']) && is_numeric($d['palet_gunce'])) $o['palet_gunce'] = (int)$d['palet_gunce'];
    if (isset($d['yukleme_gunce']) && is_numeric($d['yukleme_gunce'])) $o['yukleme_gunce'] = (int)$d['yukleme_gunce'];
    if (isset($d['fatura_gunce']) && is_numeric($d['fatura_gunce'])) $o['fatura_gunce'] = (int)$d['fatura_gunce'];
    foreach (['alis_gunce', 'stok_giris_gunce', 'satis_gunce', 'kasa_gunce', 'cari_hareket_gunce'] as $k) if (isset($d[$k]) && is_numeric($d[$k])) $o[$k] = (int)$d[$k];
    // Ajan 1.31.0: SEBO alış faturası tablolarında okunmayan kolonların yalnız ADLARI (veri değil).
    if (is_string($d['alis_okunmayan'] ?? null) && preg_match('/^[A-Z0-9_$,:| \-]{1,1500}$/', $d['alis_okunmayan'])) $o['alis_okunmayan'] = $d['alis_okunmayan'];
    return $o;
}

function sebo_kopru_nabiz(PDO $pdo, array $veri, string $ip): array
{
    $surum = (string)($veri['surum'] ?? '');
    $surum = preg_match('/^[A-Za-z0-9._-]{1,20}$/', $surum) ? $surum : '';
    $durum = json_encode(sebo_kopru_ajan_durum_temizle($veri['durum'] ?? null), JSON_UNESCAPED_UNICODE);
    require_once __DIR__ . '/sebo_ana_esleme.php';
    sebo_ana_nabiz_denetle($pdo, sebo_kopru_satir($pdo));   // haber kesilmiş miydi? (son_nabiz yazılmadan önce)
    $pdo->prepare('UPDATE sebo_kopru SET son_nabiz = ?, son_ip = ?, ajan_surum = ?, ajan_durum = ? WHERE id = 1')
        ->execute([date('Y-m-d H:i:s'), mb_substr($ip, 0, 45), $surum, $durum]);
    $r = sebo_kopru_satir($pdo) ?? [];
    $calis = ($r['durum_istek'] ?? 'dur') === 'calis';
    // Yüklenen palet fişi kilidi ara ara baştan eşitlenir (kaçan tetik olursa); kapalıysa hiçbir şey yapmaz, hata fırlatmaz.
    if ($calis && mt_rand(1, 20) === 1) sebo_ye_tetik($pdo);
    if ($calis) sebo_ana_tetik($pdo);   // SEBO ana sistem: eşleşmeyen kartın karşılığı açılır (belgelerden ÖNCE)
    if ($calis) foreach (array_keys(SEBO_STOK_FIS) as $sgModul) sebo_sg_tetik($pdo, $sgModul);   // v712 · v714: eşlemesi beklenen stok giriş ve transfer fişleri
    if ($calis) { require_once __DIR__ . '/sebo_cek.php'; sebo_ck_tetik($pdo); }   // v725: ayar sonradan açıldıysa ya da kart sonradan eşlendiyse
    if ($calis) sebo_pe_tetik($pdo);   // sırada bekleyen palet fişleri SEBO'da yeni fiş değişmese de işlenir
    return [
        'komut'     => $calis ? 'calis' : 'dur',
        'tam_iste'  => $calis && (int)($r['tam_iste'] ?? 0) === 1,
        'aralik_sn' => $calis ? SEBO_KOPRU_ARALIK_SN : SEBO_KOPRU_ARALIK_DUR_SN,
        'hizli_sn'  => $calis ? SEBO_KOPRU_HIZLI_SN : 0,
        'zaman'     => time(),
        // Faz 2: palet aynası kurulu mu + sitenin bildiği son işlenen GUNCE.REF (null = tam okuma gerekir)
        'palet_hazir' => sebo_palet_hazir($pdo),
        'palet_gunce' => sebo_palet_gunce_konum($pdo),
        // Araç yükleme aynası: aynı sözleşme (GUNCE 'AY')
        'yukleme_hazir' => sebo_yukleme_hazir($pdo),
        'yukleme_gunce' => sebo_yukleme_gunce_konum($pdo),
        // İhracat faturası aynası: aynı sözleşme (GUNCE 'İF')
        'fatura_hazir' => sebo_fatura_hazir($pdo),
        'fatura_gunce' => sebo_fatura_gunce_konum($pdo),
        // Alış faturası aynası: aynı sözleşme (GUNCE 'AF'; ajan 1.8.0+)
        'alis_hazir' => sebo_alis_hazir($pdo),
        'alis_gunce' => sebo_alis_gunce_konum($pdo),
        // Stok giriş fişi (GUNCE 'SG') + kasa fişi (GUNCE 'KF') aynaları: aynı sözleşme (ajan 1.9.0+)
        'stok_giris_hazir' => sebo_stok_giris_hazir($pdo),
        'stok_giris_gunce' => sebo_alis_gunce_konum($pdo, 'stok_giris'),
        // Satış faturası aynası (GUNCE 'SF'; ajan 1.10.0+)
        'satis_hazir' => sebo_satis_hazir($pdo),
        'satis_gunce' => sebo_alis_gunce_konum($pdo, 'satis'),
        'kasa_hazir' => sebo_kasa_hazir($pdo),
        'kasa_gunce' => sebo_kasa_gunce_konum($pdo),
        // Cari hareketleri: yalnız tam okuma; gunce = son tam okumanın başındaki GUNCE sonu (cariyi etkileyen belgeler)
        'cari_hareket_hazir' => sebo_cari_hareket_hazir($pdo),
        'cari_hareket_gunce' => sebo_cari_hareket_gunce_konum($pdo),
        // Ek aynalar (ajan 1.10.0+): modül başına {hazir, imza}; imza sitedekinden farklıysa ajan modülü baştan okur
        'ek_ayna' => sebo_ek_ayna_nabiz($pdo),
        // Maliyet tanımları aynası (ajan 1.7.0+: 15 dakikada bir tam paket)
        'maliyet_hazir' => sebo_maliyet_hazir($pdo),
        // Faz 3: gönderim anahtarı + hedef veritabanı (ajan, bağlı olduğu FDB adı bununla aynıysa gonderim_al ister)
        'gonderim'    => $calis ? sebo_gonderim_nabiz($pdo) : ['hazir' => sebo_gonderim_hazir($pdo), 'acik' => false],
    ];
}

function sebo_kopru_hata_kaydet(PDO $pdo, array $veri): array
{
    $kat = preg_match('/^[a-z_]{1,16}$/', (string)($veri['kategori'] ?? '')) ? (string)$veri['kategori'] : 'bilinmeyen';
    $msj = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($veri['mesaj'] ?? '')) ?? ''), 0, 360);
    $pdo->prepare('UPDATE sebo_kopru SET son_hata = ?, son_hata_zaman = ? WHERE id = 1')->execute(['[' . $kat . '] ' . $msj, date('Y-m-d H:i:s')]);
    require_once __DIR__ . '/sebo_ana_esleme.php';
    sebo_ana_hata_denetle($pdo, $kat);
    return [];
}

function sebo_kopru_tam_bitti(PDO $pdo): array
{
    $pdo->prepare('UPDATE sebo_kopru SET tam_iste = 0 WHERE id = 1')->execute();
    return [];
}

/** Kapsam durumunu yaz (sebo_sync_state; SQLite + MySQL uyumlu: önce UPDATE, yoksa INSERT). */
function sebo_kopru_state_yaz(PDO $pdo, string $kapsam, int $kayitSay, bool $tam, string $ozet): void
{
    $simdi = date('Y-m-d H:i:s');
    $st = $pdo->prepare('UPDATE sebo_sync_state SET son_damga = ?, kayit_say = ?, ozet = ?, guncelleme = ?' . ($tam ? ', son_uzlastirma = ?' : '') . ' WHERE kapsam = ?');
    $st->execute($tam ? [$simdi, $kayitSay, $ozet, $simdi, $simdi, $kapsam] : [$simdi, $kayitSay, $ozet, $simdi, $kapsam]);
    if ($st->rowCount() === 0) {
        $pdo->prepare('INSERT INTO sebo_sync_state (kapsam, son_damga, son_uzlastirma, kayit_say, ozet, guncelleme) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$kapsam, $simdi, $tam ? $simdi : null, $kayitSay, $ozet, $simdi]);
    }
}

/** Ajandan gelen kart satırını doğrular ve normalleştirir (SEBO değerleri olduğu gibi; yalnız kırpma). */
function sebo_kart_satir_normal(string $tur, mixed $s): array
{
    if (!is_array($s)) throw new InvalidArgumentException('Kart satırı nesne olmalı.');
    $metin = static function (mixed $v, int $uz, string $alan): string {
        if ($v === null) return '';
        if (!is_scalar($v)) throw new InvalidArgumentException("$alan metin olmalı.");
        $v = trim((string)$v);
        if (!mb_check_encoding($v, 'UTF-8')) throw new InvalidArgumentException("$alan geçerli UTF-8 değil.");
        return mb_substr($v, 0, $uz);
    };
    $anahtar = $metin($s['anahtar'] ?? null, 40, 'anahtar');
    if ($anahtar === '') throw new InvalidArgumentException('Kart anahtarı boş.');
    $ref = $s['ref'] ?? null;
    if ($ref !== null && !(is_int($ref) || (is_string($ref) && ctype_digit($ref)))) throw new InvalidArgumentException('ref tam sayı olmalı.');
    if ($tur !== 'kullanici' && ($ref === null || (string)$ref !== $anahtar)) throw new InvalidArgumentException('ref ile anahtar aynı olmalı.');
    $tip = $s['tip'] ?? null;
    if ($tip !== null && !is_numeric($tip)) throw new InvalidArgumentException('tip sayı olmalı.');
    $agirlik = $s['agirlik'] ?? null;
    if ($agirlik !== null && !is_numeric($agirlik)) throw new InvalidArgumentException('agirlik sayı olmalı.');
    $ek = [];
    if (isset($s['ek']) && is_array($s['ek'])) {
        foreach (['grup_kodu' => 30, 'yabanci_adi' => 60, 'stok_ref' => 12, 'ozel_kodu' => 15,
                  // Kart eşitleme alanları (ajan 1.19.0; 'tam' = bu alanların hepsi okundu, gelmeyen boştur)
                  'tam' => 1, 'vtck' => 11, 'vergi_dairesi' => 30, 'gsm' => 15, 'e_posta' => 100, 'adres1' => 80, 'adres2' => 80, 'gtip' => 30, 'kdv' => 4, 'birim_ref' => 10,
                  'sehir' => 40, 'ulke' => 40, 'ilce' => 40] as $k => $uz) {
            if (isset($s['ek'][$k]) && is_scalar($s['ek'][$k]) && trim((string)$s['ek'][$k]) !== '') $ek[$k] = $metin($s['ek'][$k], $uz, $k);
        }
    }
    ksort($ek);
    $n = [
        'sebo_anahtar' => $anahtar,
        'sebo_ref'     => $ref === null ? null : (int)$ref,
        'kod'          => $metin($s['kod'] ?? null, 40, 'kod'),
        'ad'           => $metin($s['ad'] ?? null, 160, 'ad'),
        'tip'          => $tip === null ? null : (int)$tip,
        'pasif'        => !empty($s['pasif']) ? 1 : 0,
        'agirlik'      => $agirlik === null ? null : round((float)$agirlik, 3),
        'ek'           => $ek ? json_encode($ek, JSON_UNESCAPED_UNICODE) : null,
    ];
    $n['ozet_hash'] = sha1((string)json_encode([$n['sebo_ref'], $n['kod'], $n['ad'], $n['tip'], $n['pasif'], $n['agirlik'], $n['ek']], JSON_UNESCAPED_UNICODE));
    return $n;
}

/** Kart anlık görüntüsü: upsert; tam=true ise listede olmayanlar silindi=1 (SİLİNMEZ). */
function sebo_kopru_kartlar(PDO $pdo, array $veri): array
{
    $tur = (string)($veri['tur'] ?? '');
    if (!sebo_kart_tur_gecerli($tur)) throw new InvalidArgumentException('Geçersiz kart türü.');
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($satirlar) || count($satirlar) > SEBO_KOPRU_SATIR_AZAMI) throw new InvalidArgumentException('satirlar listesi yok ya da çok uzun.');
    $tam = !empty($veri['tam']);
    $normal = [];
    foreach ($satirlar as $s) { $n = sebo_kart_satir_normal($tur, $s); $normal[$n['sebo_anahtar']] = $n; }

    $mevcut = [];
    $st = $pdo->prepare('SELECT id, sebo_anahtar, sebo_ref, ad, pasif, agirlik, ek, ozet_hash, silindi FROM sebo_kartlar WHERE tur = ?');
    $st->execute([$tur]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mevcut[(string)$r['sebo_anahtar']] = $r;

    $simdi = date('Y-m-d H:i:s');
    $yeni = $degisen = $ayni = $silinen = 0;
    $gelen = [];
    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, tip, pasif, agirlik, ek, ozet_hash, silindi, ilk_gorulme, son_gorulme, updated_at)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
    $upd = $pdo->prepare('UPDATE sebo_kartlar SET sebo_ref = ?, kod = ?, ad = ?, tip = ?, pasif = ?, agirlik = ?, ek = ?, ozet_hash = ?, silindi = 0, son_gorulme = ?, updated_at = ? WHERE id = ?');
    $gor = $pdo->prepare('UPDATE sebo_kartlar SET son_gorulme = ? WHERE id = ?');
    foreach ($normal as $k => $n) {
        $m = $mevcut[$k] ?? null;
        if ($m === null) {
            $ins->execute([$tur, $k, $n['sebo_ref'], $n['kod'], $n['ad'], $n['tip'], $n['pasif'], $n['agirlik'], $n['ek'], $n['ozet_hash'], $simdi, $simdi, $simdi]);
            $yeni++;
        } elseif ((string)$m['ozet_hash'] !== $n['ozet_hash'] || (int)$m['silindi'] === 1) {
            $upd->execute([$n['sebo_ref'], $n['kod'], $n['ad'], $n['tip'], $n['pasif'], $n['agirlik'], $n['ek'], $n['ozet_hash'], $simdi, $simdi, (int)$m['id']]);
            $degisen++;
            $gelen[] = [$m, $n];
        } else {
            $gor->execute([$simdi, (int)$m['id']]);
            $ayni++;
        }
    }
    if ($tam) {
        $sil = $pdo->prepare('UPDATE sebo_kartlar SET silindi = 1, updated_at = ? WHERE id = ?');
        foreach ($mevcut as $k => $m) {
            if (!isset($normal[$k]) && (int)$m['silindi'] === 0) { $sil->execute([$simdi, (int)$m['id']]); $silinen++; }
        }
    }
    $toplam = (int)$pdo->query("SELECT COUNT(*) FROM sebo_kartlar WHERE silindi = 0 AND tur = " . $pdo->quote($tur))->fetchColumn();
    sebo_kopru_state_yaz($pdo, 'kart:' . $tur, $toplam, $tam, "yeni $yeni · değişen $degisen · aynı $ayni · silinen $silinen");
    $pdo->commit();
    sebo_kart_gelen($pdo, $tur, $gelen);   // v710: eşli kartta SEBO'da değişen alan bizim karta (yalnız kart eşitlemesi açıksa; hata fırlatmaz)
    return ['tur' => $tur, 'yeni' => $yeni, 'degisen' => $degisen, 'ayni' => $ayni, 'silinen' => $silinen];
}

/**
 * Kullanım sayıları (palet fişlerinde geçme): verilen türlerin TÜM kullanımı yeniden yazılır.
 * Satır: {tur, anahtar, rol, say, son (YYYY-AA-GG)} — cari için rol: musteri (başlık) | mustahsil (detay).
 */
function sebo_kopru_kullanim(PDO $pdo, array $veri): array
{
    $turler = $veri['turler'] ?? null;
    $satirlar = $veri['satirlar'] ?? null;
    if (!is_array($turler) || !is_array($satirlar) || count($satirlar) > SEBO_KOPRU_SATIR_AZAMI * 2) throw new InvalidArgumentException('turler / satirlar eksik ya da çok uzun.');
    $turler = array_values(array_unique(array_map('strval', $turler)));
    foreach ($turler as $t) if (!sebo_kart_tur_gecerli($t)) throw new InvalidArgumentException('Geçersiz kart türü.');
    $top = [];
    foreach ($satirlar as $s) {
        if (!is_array($s)) throw new InvalidArgumentException('Kullanım satırı nesne olmalı.');
        $t = (string)($s['tur'] ?? ''); $k = trim((string)($s['anahtar'] ?? ''));
        $rol = (string)($s['rol'] ?? 'palet_fisi');
        $say = $s['say'] ?? null; $son = (string)($s['son'] ?? '');
        if (!in_array($t, $turler, true) || $k === '' || mb_strlen($k) > 40 || !preg_match('/^[a-z_]{1,20}$/', $rol) || !is_numeric($say) || (int)$say < 0) {
            throw new InvalidArgumentException('Kullanım satırı geçersiz.');
        }
        if ($son !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $son)) throw new InvalidArgumentException('son tarih YYYY-AA-GG olmalı.');
        $x = &$top[$t][$k];
        $x['say'] = ($x['say'] ?? 0) + (int)$say;
        $x['rol'][$rol] = ($x['rol'][$rol] ?? 0) + (int)$say;
        if ($son !== '' && ($son > ($x['son'] ?? ''))) $x['son'] = $son;
        unset($x);
    }
    $bilinmeyen = 0; $yazilan = 0;
    $pdo->beginTransaction();
    $sifirla = $pdo->prepare('UPDATE sebo_kartlar SET kullanim_say = 0, kullanim = NULL, son_kullanim = NULL WHERE tur = ?');
    $yaz = $pdo->prepare('UPDATE sebo_kartlar SET kullanim_say = ?, kullanim = ?, son_kullanim = ? WHERE tur = ? AND sebo_anahtar = ?');
    foreach ($turler as $t) {
        $sifirla->execute([$t]);
        foreach ($top[$t] ?? [] as $k => $x) {
            ksort($x['rol']);
            $yaz->execute([$x['say'], json_encode($x['rol']), ($x['son'] ?? '') ?: null, $t, (string)$k]);
            if ($yaz->rowCount() === 1) $yazilan++; else $bilinmeyen++;
        }
        sebo_kopru_state_yaz($pdo, 'kullanim:' . $t, count($top[$t] ?? []), true, 'kullanılan kart ' . count($top[$t] ?? []));
    }
    $pdo->commit();
    return ['yazilan' => $yazilan, 'bilinmeyen' => $bilinmeyen];
}

// ---------------------------------------------------------------------------
// Eşleme
// ---------------------------------------------------------------------------

/** TR harf-duyarsız, boşluk sade karşılaştırma anahtarı (öneri için). */
function sebo_fold(string $s): string
{
    static $map = ['İ' => 'i', 'I' => 'i', 'Ş' => 's', 'Ğ' => 'g', 'Ü' => 'u', 'Ö' => 'o', 'Ç' => 'c', 'ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c'];
    $s = mb_strtolower(strtr($s, $map), 'UTF-8');
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
}

/**
 * Tür için seçilebilir yerel kartlar. Tablo yoksa []. @return array<int,array{id:int,kod:string,ad:string,aktif:bool}>
 */
function sebo_yerel_secenekler(PDO $pdo, string $tur, ?int $tekId = null, int $sinir = 5000): array
{
    $sql = match ($tur) {
        'cari'      => 'SELECT id, kod, unvan AS ad, aktif FROM cari_kartlar ORDER BY unvan, id',
        'stok'      => "SELECT id, kod, ad, aktif FROM stok_kartlar WHERE tip = 'urun' ORDER BY ad, id",
        'ambalaj'   => "SELECT k.id, k.kod, k.ad, k.aktif FROM stok_kartlar k JOIN stok_tanimlar t ON t.id = k.ambalaj_tip_id AND t.tur = 'ambalaj_tip' WHERE t.kod = 'kasa' AND k.tip <> 'urun' ORDER BY k.ad, k.id",
        'palet'     => "SELECT k.id, k.kod, k.ad, k.aktif FROM stok_kartlar k JOIN stok_tanimlar t ON t.id = k.ambalaj_tip_id AND t.tur = 'ambalaj_tip' WHERE t.kod = 'palet' AND k.tip <> 'urun' ORDER BY k.ad, k.id",
        'sube', 'depo' => 'SELECT id, kod, ad, aktif FROM depolar ORDER BY ad, id',
        'kullanici' => 'SELECT id, username AS kod, display_name AS ad, is_active AS aktif FROM users ORDER BY display_name, username, id',
        default     => null,
    };
    if ($sql === null) return [];
    try {
        $o = [];
        if ($tekId !== null) {   // tek kart: sıralı listenin 5000 sınırına takılmadan doğrudan id ile (eşleme kaydı + otomatik eşleme)
            $st = $pdo->prepare('SELECT * FROM (' . $sql . ') x WHERE x.id = ?');
            $st->execute([$tekId]);
            $satirlar = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $satirlar = $pdo->query($sql . ' LIMIT ' . max(1, $sinir))->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($satirlar as $r) {
            $ad = trim((string)($r['ad'] ?? ''));
            $o[(int)$r['id']] = ['id' => (int)$r['id'], 'kod' => trim((string)($r['kod'] ?? '')), 'ad' => $ad !== '' ? $ad : trim((string)($r['kod'] ?? '')), 'aktif' => (int)($r['aktif'] ?? 1) === 1];
        }
        return $o;
    } catch (PDOException $e) {
        return [];
    }
}

/** Yerel kart seçenekleri için öneri dizini: fold(ad) ve fold(kod) → id (birden çok aday varsa öneri YOK). */
function sebo_oneri_dizini(array $secenekler): array
{
    $ad = []; $kod = [];
    $ekle = static function (array &$d, string $k, int $id): void {
        if ($k === '') return;
        $d[$k] = isset($d[$k]) && $d[$k] !== $id ? 0 : $id;   // 0 = belirsiz (birden çok aday)
    };
    foreach ($secenekler as $s) {
        if (!$s['aktif']) continue;
        $ekle($ad, sebo_fold($s['ad']), $s['id']);
        $ekle($kod, sebo_fold($s['kod']), $s['id']);
    }
    return ['ad' => $ad, 'kod' => $kod];
}

/** Bir SEBO kartı için öneri (kaydedilmez): tam ad eşleşmesi, yoksa kod eşleşmesi; belirsizse null. */
function sebo_oneri(array $kart, array $dizin): ?int
{
    $a = sebo_fold((string)$kart['ad']);
    if ($a !== '' && !empty($dizin['ad'][$a])) return (int)$dizin['ad'][$a];
    $k = sebo_fold((string)$kart['kod']);
    if ($k !== '' && !empty($dizin['kod'][$k])) return (int)$dizin['kod'][$k];
    return null;
}

/** @return array<string,mixed>|null */
function sebo_esleme_getir(PDO $pdo, string $tur, string $anahtar): ?array
{
    $st = $pdo->prepare('SELECT * FROM sebo_esleme WHERE tur = ? AND sebo_anahtar = ?');
    $st->execute([$tur, $anahtar]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * SEBO kartını yerel karta bağlar (varsa bağı değiştirir). Aynı yerel karta bağlı ilk SEBO kartı otomatik birincil olur;
 * $birincil=true ise o yerel kartın diğer bağlarının birincilliği kalkar.
 * @return array{eski:?array,yeni:array}
 */
/** SEBO'da kart tablosundan silinmiş ama ayna fişlerinde geçen yetim REF mi? */
function sebo_kart_yetim_var(PDO $pdo, string $tur, string $anahtar): bool
{
    if ($tur === 'kullanici' || !ctype_digit($anahtar) || (int)$anahtar <= 0) return false;
    $ref = (int)$anahtar;
    try {
        if ($tur === 'cari') {
            $st = $pdo->prepare('SELECT 1 FROM sebo_palet_fisleri WHERE cari_ref = ? LIMIT 1');
            $st->execute([$ref]);
            if ($st->fetchColumn() !== false) return true;
            $st2 = $pdo->prepare('SELECT 1 FROM sebo_palet_detaylari WHERE cari_ref = ? LIMIT 1');
            $st2->execute([$ref]);
            if ($st2->fetchColumn() !== false) return true;
        }
        $st3 = $pdo->prepare("SELECT hata_alanlari FROM sebo_palet_bag WHERE durum = 'eslesmedi'");
        $st3->execute();
        foreach ($st3->fetchAll(PDO::FETCH_COLUMN) as $j) {
            foreach ((array)json_decode((string)$j, true) as $x) {
                if (($x['tur'] ?? '') === $tur && (int)($x['sebo_ref'] ?? 0) === $ref) return true;
            }
        }
    } catch (PDOException) {
        return false;
    }
    return false;
}

/** $pasifOlur: pasif yerel kart da kabul (yalnız kendiliğinden eşleme; SEBO'da pasif / silinmiş kartın karşılığı). */
function sebo_esleme_kaydet(PDO $pdo, string $tur, string $anahtar, int $yerelId, bool $birincil, string $notu, int $uid, bool $pasifOlur = false): array
{
    if (!sebo_kart_tur_gecerli($tur)) throw new InvalidArgumentException('Geçersiz tür.');
    $anahtar = trim($anahtar);
    $st = $pdo->prepare('SELECT id FROM sebo_kartlar WHERE tur = ? AND sebo_anahtar = ?');
    $st->execute([$tur, $anahtar]);
    if ($st->fetchColumn() === false && !sebo_kart_yetim_var($pdo, $tur, $anahtar)) {
        throw new InvalidArgumentException('SEBO kartı bulunamadı.');
    }
    $secenek = sebo_yerel_secenekler($pdo, $tur, $yerelId)[$yerelId] ?? null;
    if ($secenek === null) throw new InvalidArgumentException('Seçilen yerel kart bulunamadı ya da bu türe uygun değil.');
    $eski = sebo_esleme_getir($pdo, $tur, $anahtar);
    if (!$pasifOlur && !$secenek['aktif'] && (int)($eski['yerel_id'] ?? 0) !== $yerelId) throw new InvalidArgumentException('Pasif yerel karta yeni eşleme yapılamaz.');
    $notu = mb_substr(trim(tr_buyuk($notu)), 0, 255);
    $yerelTablo = sebo_kart_turleri()[$tur][2];
    $simdi = date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $digerSt = $pdo->prepare('SELECT COUNT(*) FROM sebo_esleme WHERE tur = ? AND yerel_id = ? AND sebo_anahtar <> ? AND birincil = 1');
        $digerSt->execute([$tur, $yerelId, $anahtar]);
        $digerBirincil = (int)$digerSt->fetchColumn() > 0;
        $birincilOl = $birincil || !$digerBirincil;
        if ($birincilOl && $digerBirincil) {
            $pdo->prepare('UPDATE sebo_esleme SET birincil = 0, updated_at = ?, updated_by = ? WHERE tur = ? AND yerel_id = ? AND sebo_anahtar <> ?')
                ->execute([$simdi, $uid ?: null, $tur, $yerelId, $anahtar]);
        }
        if ($eski === null) {
            $pdo->prepare('INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil, notu, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$tur, $anahtar, $yerelTablo, $yerelId, $birincilOl ? 1 : 0, $notu !== '' ? $notu : null, $simdi, $uid ?: null]);
        } else {
            $pdo->prepare('UPDATE sebo_esleme SET yerel_tablo = ?, yerel_id = ?, birincil = ?, notu = ?, updated_at = ?, updated_by = ? WHERE id = ?')
                ->execute([$yerelTablo, $yerelId, $birincilOl ? 1 : 0, $notu !== '' ? $notu : null, $simdi, $uid ?: null, (int)$eski['id']]);
            if ((int)$eski['yerel_id'] !== $yerelId && (int)$eski['birincil'] === 1) sebo_esleme_birincil_devret($pdo, $tur, (int)$eski['yerel_id'], $uid);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $yeni = sebo_esleme_getir($pdo, $tur, $anahtar) ?? [];
    if (function_exists('audit_log_event')) {
        audit_log_event($eski === null ? 'create' : 'update', 'sebo_esleme', (int)($yeni['id'] ?? 0),
            $eski === null ? null : ['tur' => $tur, 'sebo_anahtar' => $anahtar, 'yerel_id' => (int)$eski['yerel_id'], 'birincil' => (int)$eski['birincil']],
            ['tur' => $tur, 'sebo_anahtar' => $anahtar, 'yerel_tablo' => $yerelTablo, 'yerel_id' => $yerelId, 'birincil' => (int)($yeni['birincil'] ?? 0)]);
    }
    return ['eski' => $eski, 'yeni' => $yeni];
}

/** Yerel kartın birincil bağı kalmadıysa en eski bağı birincil yapar (deterministik kural; tahmin değil). */
function sebo_esleme_birincil_devret(PDO $pdo, string $tur, int $yerelId, int $uid): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM sebo_esleme WHERE tur = ? AND yerel_id = ? AND birincil = 1');
    $st->execute([$tur, $yerelId]);
    if ((int)$st->fetchColumn() > 0) return;
    $st = $pdo->prepare('SELECT id FROM sebo_esleme WHERE tur = ? AND yerel_id = ? ORDER BY id LIMIT 1');
    $st->execute([$tur, $yerelId]);
    $id = $st->fetchColumn();
    if ($id !== false) $pdo->prepare('UPDATE sebo_esleme SET birincil = 1, updated_at = ?, updated_by = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $uid ?: null, (int)$id]);
}

/** Eşlemeyi kaldırır. @return array|null kaldırılan satır */
function sebo_esleme_kaldir(PDO $pdo, string $tur, string $anahtar, int $uid): ?array
{
    if (!sebo_kart_tur_gecerli($tur)) throw new InvalidArgumentException('Geçersiz tür.');
    $eski = sebo_esleme_getir($pdo, $tur, trim($anahtar));
    if ($eski === null) return null;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM sebo_esleme WHERE id = ?')->execute([(int)$eski['id']]);
        if ((int)$eski['birincil'] === 1) sebo_esleme_birincil_devret($pdo, $tur, (int)$eski['yerel_id'], $uid);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    if (function_exists('audit_log_event')) {
        audit_log_event('delete', 'sebo_esleme', (int)$eski['id'], ['tur' => $tur, 'sebo_anahtar' => (string)$eski['sebo_anahtar'], 'yerel_id' => (int)$eski['yerel_id'], 'birincil' => (int)$eski['birincil']], null);
    }
    return $eski;
}

// ---------------------------------------------------------------------------
// Liste + rapor
// ---------------------------------------------------------------------------

function sebo_esleme_suzgecleri(): array
{
    return ['kullanilan_eslesmemis' => 'Kullanılan, eşleşmemiş', 'eslesmemis' => 'Eşleşmemiş', 'eslesmis' => 'Eşleşmiş', 'kendiliginden' => 'Kendiliğinden açılan / eşlenen', 'hepsi' => 'Tümü'];
}

/**
 * Tür listesi: SEBO kartı + eşlemesi + yerel kart adı + öneri. Kullanım sırasına göre (çok kullanılan önce).
 * @return list<array<string,mixed>>
 */
function sebo_esleme_liste(PDO $pdo, string $tur, string $suzgec = 'hepsi', string $q = ''): array
{
    if (!sebo_kart_tur_gecerli($tur)) return [];
    $st = $pdo->prepare('SELECT k.*, e.yerel_id, e.birincil, e.notu, e.updated_at AS e_updated_at, e.created_at AS e_created_at
                         FROM sebo_kartlar k LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar
                         WHERE k.tur = ? ORDER BY k.silindi, k.kullanim_say DESC, k.ad, k.sebo_anahtar');
    $st->execute([$tur]);
    $secenek = sebo_yerel_secenekler($pdo, $tur);
    $dizin = sebo_oneri_dizini($secenek);
    $qf = sebo_fold($q);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $esli = $r['yerel_id'] !== null;
        $kul = (int)$r['kullanim_say'] > 0;
        if ($suzgec === 'eslesmemis' && $esli) continue;
        if ($suzgec === 'eslesmis' && !$esli) continue;
        if ($suzgec === 'kendiliginden' && !str_starts_with((string)($r['notu'] ?? ''), 'KENDİLİĞİNDEN')) continue;   // sebo_ana_esleme.php notları
        if ($suzgec === 'kullanilan_eslesmemis' && ($esli || !$kul)) continue;
        $y = $esli ? ($secenek[(int)$r['yerel_id']] ?? null) : null;
        if ($qf !== '' && !str_contains(sebo_fold($r['ad'] . ' ' . $r['kod'] . ' ' . $r['sebo_anahtar'] . ' ' . ($y['ad'] ?? '') . ' ' . ($y['kod'] ?? '')), $qf)) continue;
        $r['yerel'] = $y;
        $r['yerel_kayip'] = $esli && $y === null;     // bağlı yerel kart silinmiş/türü değişmiş
        $r['oneri'] = $esli ? null : sebo_oneri($r, $dizin);
        $r['kullanim_rol'] = json_decode((string)($r['kullanim'] ?? ''), true) ?: [];
        $r['ek_dizi'] = json_decode((string)($r['ek'] ?? ''), true) ?: [];
        $o[] = $r;
    }
    return $o;
}

/** @return array<string,array{toplam:int,kullanilan:int,eslesen:int,kullanilan_eslesmeyen:int,silinmis:int}> */
function sebo_esleme_ozet(PDO $pdo): array
{
    $o = [];
    foreach (array_keys(sebo_kart_turleri()) as $t) $o[$t] = ['toplam' => 0, 'kullanilan' => 0, 'eslesen' => 0, 'kullanilan_eslesmeyen' => 0, 'silinmis' => 0];
    try {
        $rows = $pdo->query('SELECT k.tur, k.silindi, k.kullanim_say, e.id AS eid FROM sebo_kartlar k LEFT JOIN sebo_esleme e ON e.tur = k.tur AND e.sebo_anahtar = k.sebo_anahtar')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $o;
    }
    foreach ($rows as $r) {
        $t = (string)$r['tur'];
        if (!isset($o[$t])) continue;
        if ((int)$r['silindi'] === 1) { $o[$t]['silinmis']++; continue; }
        $o[$t]['toplam']++;
        $kul = (int)$r['kullanim_say'] > 0;
        if ($kul) $o[$t]['kullanilan']++;
        if ($r['eid'] !== null) $o[$t]['eslesen']++;
        elseif ($kul) $o[$t]['kullanilan_eslesmeyen']++;
    }
    return $o;
}

/** Köprünün okuma kapsamları ('oto:' satırları kendiliğinden eşlemenin durumudur, burada yok). @return array<string,array<string,mixed>> kapsam → satır */
function sebo_sync_state_hepsi(PDO $pdo): array
{
    try {
        $o = [];
        foreach ($pdo->query("SELECT * FROM sebo_sync_state WHERE kapsam NOT LIKE 'oto:%' ORDER BY kapsam")->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['kapsam']] = $r;
        return $o;
    } catch (PDOException $e) {
        return [];
    }
}

/** Nabız yaşına göre ajan durumu: 'cevrimici' (≤ 3 aralık) | 'gecikmeli' | 'yok'. */
function sebo_kopru_ajan_canli(?array $satir, ?int $simdi = null): string
{
    $n = (string)($satir['son_nabiz'] ?? '');
    if ($n === '') return 'yok';
    $yas = ($simdi ?? time()) - (int)strtotime($n);
    $aralik = ($satir['durum_istek'] ?? 'dur') === 'calis' ? SEBO_KOPRU_ARALIK_SN : SEBO_KOPRU_ARALIK_DUR_SN;
    return $yas <= 3 * $aralik + 30 ? 'cevrimici' : 'gecikmeli';
}

// ---------------------------------------------------------------------------
// Ajan paketi (yönetici indirir; SIR İÇERMEZ — anahtar ve Firebird parolası SEBO Köprü programına girilir,
// Windows DPAPI ile kullanıcıya özel şifreli saklanır). Kullanıcı yalnız SeboKopru.vbs'ye çift tıklar.
// ---------------------------------------------------------------------------

/** @return array<string,string> zip içi yol → depodaki dosya (paket.json ayrıca üretilir) */
function sebo_ajan_paket_dosyalari(): array
{
    $k = dirname(__DIR__);
    $d = [
        'SeboKopru/SeboKopru.vbs'                 => $k . '/tools/sebo_kopru/SeboKopru.vbs',
        'SeboKopru/BENIOKU.txt'                   => $k . '/tools/sebo_kopru/BENIOKU.md',
        'SeboKopru/program/kopru_arayuz.ps1'      => $k . '/tools/sebo_kopru/kopru_arayuz.ps1',
        'SeboKopru/program/sebo_kopru.ico'        => $k . '/tools/sebo_kopru/sebo_kopru.ico',
        'SeboKopru/program/ajan.php'              => $k . '/tools/sebo_kopru/ajan.php',
        'SeboKopru/program/kopru_lib.php'         => $k . '/tools/sebo_kopru/kopru_lib.php',
        'SeboKopru/program/lib/sebo_firebird.php' => $k . '/config/sebo_firebird.php',
        'SeboKopru/program/lib/sebo_senkron.php'  => $k . '/config/sebo_senkron.php',
        'SeboKopru/program/lib/sebo_gonderim_ortak.php'  => $k . '/config/sebo_gonderim_ortak.php',    // Faz 3
        'SeboKopru/program/lib/sebo_firebird_yazici.php' => $k . '/config/sebo_firebird_yazici.php',   // Faz 3 (yazma yolu)
    ];
    // v683: WhatsApp dinleyicisi (Köprü programının "4 · WhatsApp" sekmesi kurar; node_modules / ayar.json / oturum PAKETE GİRMEZ).
    $wa = $k . '/tools/wa_dinleyici';
    $lib = glob($wa . '/lib/*.js') ?: [];
    sort($lib);
    foreach (array_merge(['dinleyici.js', 'package.json', 'ayar.ornek.json', 'BENIOKU.md'], array_map(static fn(string $y): string => 'lib/' . basename($y), $lib)) as $f) {
        $d['SeboKopru/program/wa_dinleyici/' . $f] = $wa . '/' . $f;
    }
    return $d;
}

/** Ajan sürümü (kopru_lib.php'deki SEBO_AJAN_SURUM; dosya yalnız CLI'da yüklenebildiği için metinden okunur). */
function sebo_ajan_paket_surum(): string
{
    $m = [];
    $t = (string)@file_get_contents(dirname(__DIR__) . '/tools/sebo_kopru/kopru_lib.php');
    return preg_match("/const SEBO_AJAN_SURUM = '([0-9.]+)'/", $t, $m) ? $m[1] : '0.0.0';
}

/** Paketi geçici bir zip dosyasına yazar ve yolunu döndürür (çağıran gönderip siler). */
function sebo_ajan_paket_olustur(string $siteUrl): string
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('Sunucuda ZipArchive yok.');
    $yol = tempnam(sys_get_temp_dir(), 'sebo_ajan_');
    $z = new ZipArchive();
    if ($yol === false || $z->open($yol, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Zip oluşturulamadı.');
    foreach (sebo_ajan_paket_dosyalari() as $ic => $dis) {
        if (!is_file($dis)) { $z->close(); @unlink($yol); throw new RuntimeException('Paket dosyası eksik: ' . basename($dis)); }
        $icerik = (string)file_get_contents($dis);
        // Windows betikleri/metni CRLF (WSH ve Not Defteri için); PHP ve ikon olduğu gibi.
        if (preg_match('/\.(vbs|ps1|txt)$/', $ic)) $icerik = preg_replace("/\r?\n/", "\r\n", $icerik);
        $z->addFromString($ic, $icerik);
    }
    $z->addFromString('SeboKopru/paket.json', (string)json_encode(
        ['surum' => sebo_ajan_paket_surum(), 'site_url' => $siteUrl, 'olusturma' => date('Y-m-d H:i:s')],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    ));
    $z->close();
    return $yol;
}

/** İstekteki site adresinden köprü ucu URL'si (yalnız https ve geçerli host; değilse ''). */
function sebo_kopru_uc_url(array $server): string
{
    $host = strtolower((string)($server['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host)) return '';
    $https = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') || strtolower((string)($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    if (!$https) return '';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($server['SCRIPT_NAME'] ?? '/'))), '/');
    return 'https://' . $host . $dir . '/sebo_kopru.php';
}
