<?php
declare(strict_types=1);
// =========================================================
// config/pdks_fis.php — "Fiş Excel'i → mesai kayıtları" (v446)
//
// Kâğıt "İŞLETME İŞÇİ FİŞİ"nin dış bir yapay zekâyla Excel'e (şablon) döküldüğü dosyadan, fiş başına
// kartsız mesai kayıtları (Tam / FM-k / Yarım gruplar) + servis yazar. OCR/AI uygulamanın İÇİNDE YOK.
//
// Bu dosya: sütun tanımı (TEK kaynak) · dosya doğrulama/okuma · ayrıştırma · çavuş eşleştirme ·
// saf plan (kova/dağıtım/çıkış saatleri) · DB'li değerlendirme · yazma orkestratörü · şablon üretimi.
//
// DEĞİŞMEZLER (CLAUDE.md "Fiş Excel'i Yükle (v446)"):
//  - İKİNCİ YAZMA YOLU YOK: dönem/olay/sanal kart yazımı yalnız pdks_faz8j_toplu_ekle() (opt-in
//    coklu_grup + yazdiktan_sonra + audit_ek), servis yalnız pdks_servis_ekle(), Tam/Yarım/FM onayı
//    yalnız pdks_faz8b_degerlendirme_kaydet(), sınıf/FM hesabı yalnız pdks_faz8b_donem_siniflandir().
//  - Rastgelelik YOK (random_int/mt_rand/shuffle): dağıtım tamamen tamsayı aritmetiği, aynı girdi
//    her zaman aynı sonuç. Excel hücreleri ASLA formül olarak değerlendirilmez (getCalculatedValue YOK).
//  - Excel'den gelen serbest metin pdks_fis_metin() ile temizlenir; Ham Metin / Kontrol Notu
//    DB'ye ve audit'e YAZILMAZ.
//  - Şema/migration YOK (v463: Rampacı yevmiye kolonu kendi migrate çiftiyle — pdks_yevmiye_*, config/pdks_faz8b.php;
//    kolon yokken Rampacı yevmiyeli fiş FAIL-CLOSED), yeni yetki YOK (kapı: pdks_faz8j_yetki() = is_admin()).
// =========================================================

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

require_once __DIR__ . '/buyuk_harf.php';
require_once __DIR__ . '/pdks_faz8j.php';
require_once __DIR__ . '/pdks_faz8b.php';
require_once __DIR__ . '/pdks_servis.php';
require_once __DIR__ . '/xlsx_export.php';

if (!defined('PDKS_FIS_MAX_BAYT'))        define('PDKS_FIS_MAX_BAYT', 2097152);      // 2 MB
if (!defined('PDKS_FIS_MAX_FIS'))         define('PDKS_FIS_MAX_FIS', 150);
if (!defined('PDKS_FIS_SAYFA'))           define('PDKS_FIS_SAYFA', 'Fişler');
if (!defined('PDKS_FIS_VARSAYILAN_GIRIS')) define('PDKS_FIS_VARSAYILAN_GIRIS', '08:00');
if (!defined('PDKS_FIS_FM_KOVA_MAX'))     define('PDKS_FIS_FM_KOVA_MAX', 6);
if (!defined('PDKS_FIS_FM_KISI_UST_SAAT')) define('PDKS_FIS_FM_KISI_UST_SAAT', 3); // türetilen K için kişi başı üst
if (!defined('PDKS_FIS_TOKEN_TTL'))       define('PDKS_FIS_TOKEN_TTL', 1800);
if (!defined('PDKS_FIS_SABLON_SURUMU'))   define('PDKS_FIS_SABLON_SURUMU', 3);
if (!defined('PDKS_FIS_ETIKET'))          define('PDKS_FIS_ETIKET', '[FIS ');          // servis not öneki
if (!defined('PDKS_FIS_USTUNE_GEREKCE_MAX')) define('PDKS_FIS_USTUNE_GEREKCE_MAX', 400);   // v464: void_reason ≤ 500 (önek payı)

// =========================================================
// A. SÜTUN TANIMI (TEK KAYNAK) + KATLAMA
// =========================================================

/**
 * Şablonun "Fişler" sayfası sütunları (sıralı; harf = indeks + 1). Şablon üretimi, Açıklama sayfası,
 * başlık eşleme ve testler HEPSİ buradan beslenir.
 * tip: metin | tarih | tam | tam_yorum | saat | liste. (tam_yorum = Kadın/Erkek/Şeritçi Tam: tam sayı ya da «33,5» / Erkek'te «A+B»
 * — pdks_fis_say_parca(); Excel'de tam sayı doğrulaması KONMAZ.)
 * @return list<array{anahtar:string,baslik:string,tip:string,zorunlu:bool,genislik:int,maks:?int,liste:?array,ipucu:string,takma:list<string>}>
 */
function pdks_fis_sutunlar(): array
{
    static $s = null;
    if ($s !== null) return $s;
    $k = static function (string $anahtar, string $baslik, string $tip, bool $zorunlu, int $genislik, ?int $maks, ?array $liste, string $ipucu, array $takma = []): array {
        return compact('anahtar', 'baslik', 'tip', 'zorunlu', 'genislik', 'maks', 'liste', 'ipucu', 'takma');
    };
    $s = [
        $k('fis_no', 'Fiş No', 'metin', true, 12, 30, null, 'Fişteki numara; METİN olarak yazın, baştaki sıfırı koruyun (01410).', ['Fis No', 'Fiş Numarası', 'Fis Numarasi', 'Fiş No.']),
        $k('tarih', 'Tarih', 'tarih', true, 12, null, null, 'GG.AA.YYYY. Bugünden ÖNCE olmalı (bugünün fişi desteklenmez).', ['Fiş Tarihi', 'Fis Tarihi']),
        $k('kadin_tam', 'Kadın Tam', 'tam_yorum', false, 9, 250, null, 'Bayan sayısı. «33,5» yazılırsa 33 Tam + 1 Yarım sayılır.', ['Kadin Tam', 'Bayan Tam']),
        $k('kadin_yarim', 'Kadın Yarım', 'tam', false, 9, 250, null, 'Yarım gün çalışan kadın sayısı.', ['Kadin Yarim', 'Bayan Yarım', 'Bayan Yarim']),
        $k('erkek_tam', 'Erkek Tam', 'tam_yorum', false, 9, 250, null, 'Erkek sayısı. «12+1» yazılırsa 12 Erkek + 1 Şeritçi sayılır; «33,5» yazılırsa 33 Tam + 1 Yarım.', []),
        $k('erkek_yarim', 'Erkek Yarım', 'tam', false, 9, 250, null, 'Yarım gün çalışan erkek sayısı.', ['Erkek Yarim']),
        $k('rampaci_kisi', 'Rampacı Kişi', 'tam', false, 9, 250, null, 'Rampacı KİŞİ sayısı (fişte yevmiye adedi yoksa «Rampacı Yevmiye» ile birlikte boş bırakın).', ['Rampaci Kisi', 'Rampacı Sayısı', 'Rampaci Sayisi']),
        $k('rampaci_yevmiye', 'Rampacı Yevmiye', 'tam', false, 9, 250, null, 'Rampacıların TOPLAM yevmiye adedi (kişi sayısından az olamaz): 3 kişi 5 yevmiye → 2 kişi 2 + 1 kişi 1 yevmiye. Ödeme = yevmiye × Rampacı Tam günlük tarifesi.', ['Rampaci Yevmiye', 'Rampacı Yevmiye Adedi']),
        $k('seritci_tam', 'Şeritçi Tam', 'tam_yorum', false, 9, 250, null, 'Şeritçi sayısı (Tam gün). Erkek alanındaki «A+B» yazımından da doldurulur; «33,5» → 33 Tam + 1 Yarım.', ['Seritci Tam']),
        $k('seritci_yarim', 'Şeritçi Yarım', 'tam', false, 9, 250, null, 'Yarım gün çalışan şeritçi sayısı.', ['Seritci Yarim']),
        $k('fm1', 'FM 1 Sa (Kişi)', 'tam', false, 9, 250, null, 'Tam 1 saat fazla mesai yapan KİŞİ sayısı.', ['FM 1 Saat', 'FM 1 Sa']),
        $k('fm2', 'FM 2 Sa (Kişi)', 'tam', false, 9, 250, null, 'Tam 2 saat fazla mesai yapan KİŞİ sayısı.', ['FM 2 Saat', 'FM 2 Sa']),
        $k('fm3', 'FM 3 Sa (Kişi)', 'tam', false, 9, 250, null, 'Tam 3 saat fazla mesai yapan KİŞİ sayısı.', ['FM 3 Saat', 'FM 3 Sa']),
        $k('fm4', 'FM 4 Sa (Kişi)', 'tam', false, 9, 250, null, 'Tam 4 saat fazla mesai yapan KİŞİ sayısı.', ['FM 4 Saat', 'FM 4 Sa']),
        $k('fm5', 'FM 5 Sa (Kişi)', 'tam', false, 9, 250, null, 'Tam 5 saat fazla mesai yapan KİŞİ sayısı.', ['FM 5 Saat', 'FM 5 Sa']),
        $k('fm6', 'FM 6 Sa (Kişi)', 'tam', false, 9, 250, null, 'Tam 6 saat fazla mesai yapan KİŞİ sayısı (7+ saat desteklenmez).', ['FM 6 Saat', 'FM 6 Sa']),
        $k('fm_toplam', 'Toplam FM Saati', 'tam', false, 10, 1000, null, 'YALNIZ toplam saat biliniyorsa; sistem kişilere dağıtır. Kova sütunlarıyla birlikte doldurmayın.', ['Toplam Mesai (Saat)', 'Toplam FM', 'Toplam Mesai', 'Toplam Fazla Mesai']),
        $k('fm_kisi', 'FM Kişi Sayısı', 'tam', false, 9, 250, null, 'Toplam FM Saati için isteğe bağlı kişi sayısı (sabit FM fiyatında ZORUNLU).', ['FM Kisi Sayisi', 'FM Kişi']),
        $k('fm_tipi', 'FM Tipi', 'liste', false, 14, 40, ['Tümü', 'Kadın', 'Erkek', 'Şeritçi', 'Erkek+Şeritçi'], 'FM yapanların tipi; boşsa yükleme sayfasındaki seçenek (Şeritçi «Tümü»ne girmez).', ['FM Tipi', 'Fm Tipi']),
        $k('servis_buyuk', 'Servis Büyük', 'tam', false, 9, 99, null, 'Büyük servis adedi.', ['Servis Buyuk']),
        $k('servis_kucuk', 'Servis Küçük', 'tam', false, 9, 99, null, 'Küçük servis adedi ("1 küçük" → 1).', ['Servis Kucuk']),
        $k('giris', 'Giriş Saati', 'saat', false, 9, null, null, 'SS:DD; boşsa 08:00.', ['Giris Saati', 'Giriş']),
        $k('rev', 'Revizyon', 'tam', false, 9, 9, null, 'Boş = 0. Toplu Geri Al sonrası yeniden yüklemede +1.', ['Revizyon No']),
        $k('not', 'Palet / Not', 'metin', false, 22, 500, null, '"İşlenen Palet Adedi" alanındaki yazı (Rampa, Döküme araba…). Kayıt notuna girer.', ['Palet', 'Not', 'Palet/Not', 'Palet Not']),
        $k('ham', 'Ham Metin', 'metin', false, 30, 500, null, 'Fişteki alanların aynen yazılmış hâli (yalnız kontrol; kaydedilmez).', ['Ham']),
        $k('kontrol', 'Kontrol Notu', 'metin', false, 30, 500, null, 'Yapay zekânın belirsiz bıraktıkları (önizlemede gösterilir; kaydedilmez).', ['Kontrol']),
    ];
    return $s;
}

/** Sütun anahtarı → tanım. */
function pdks_fis_sutun(string $anahtar): ?array
{
    foreach (pdks_fis_sutunlar() as $c) if ($c['anahtar'] === $anahtar) return $c;
    return null;
}

/**
 * v463 — ESKİ şablonun (v1/v2) Rampacı sütunları. Şablondan KALKTI (yerine «Rampacı Kişi» + «Rampacı Yevmiye»); başlıkları
 * yine de tanınır ki «tanınmayan sütun yok sayıldı» uyarısına DÜŞMESİN ve DOLU gelirse net HATA verilebilsin (sessiz tip kaybı olmaz).
 * Anahtar = TR-katlı başlık (pdks_fis_fold).
 * @return array<string,array{anahtar:string,baslik:string}>
 */
function pdks_fis_eski_sutunlar(): array
{
    return [
        pdks_fis_fold('Rampacı Tam')   => ['anahtar' => 'rampaci_tam',   'baslik' => 'Rampacı Tam'],
        pdks_fis_fold('Rampacı Yarım') => ['anahtar' => 'rampaci_yarim', 'baslik' => 'Rampacı Yarım'],
    ];
}

/** Sütun başlığı (güncel + eski sütunlar); bilinmeyen anahtar → anahtarın kendisi. */
function pdks_fis_sutun_baslik(string $anahtar): string
{
    $c = pdks_fis_sutun($anahtar);
    if ($c !== null) return $c['baslik'];
    foreach (pdks_fis_eski_sutunlar() as $e) if ($e['anahtar'] === $anahtar) return $e['baslik'];
    return $anahtar;
}

/**
 * TR-katlı karşılaştırma anahtarı: küçük harf, ç→c ğ→g ı→i ö→o ş→s ü→u, harf/rakam dışı → tek boşluk, trim.
 * (Başlık eşleme, çavuş adı, fiş no + depo katlama için; kendi saf sürümü — istek_id sabitliği için
 * pdks_gunluk_depo_fold()/depo_fold()'a BAĞLI DEĞİL.)
 */
function pdks_fis_fold(string $s): string
{
    $s = strtr($s, ['İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's', 'Ğ' => 'g', 'ğ' => 'g', 'Ü' => 'u', 'ü' => 'u',
                    'Ö' => 'o', 'ö' => 'o', 'Ç' => 'c', 'ç' => 'c', 'Â' => 'a', 'â' => 'a', 'Î' => 'i', 'î' => 'i', 'Û' => 'u', 'û' => 'u']);
    $s = mb_strtolower($s, 'UTF-8');
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s) ?? '';
    return trim($s);
}

// =========================================================
// C. AYRIŞTIRMA (SAF)
// =========================================================

/**
 * Serbest metni eşleştirme için temizler (formül öneki EKLEMEZ): skaler değilse '', denetim karakterleri atılır
 * (satır sonu/sekme kalır), trim, $maks karaktere kırpılır.
 */
function pdks_fis_metin_duz($x, int $maks = 500): string
{
    if (!is_scalar($x) || is_bool($x)) return '';
    $s = is_float($x) ? rtrim(rtrim(sprintf('%.10F', $x), '0'), '.') : (string)$x;
    $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    if ($t === null) return '';   // geçersiz UTF-8
    return mb_substr(trim($t), 0, max(0, $maks), 'UTF-8');
}

/**
 * Serbest metni DB/audit/ekran için temizler: pdks_fis_metin_duz + formül/CSV enjeksiyonuna karşı ilk karakter
 * = + - @ ise başına ' eklenir (toplam $maks karakteri geçmez).
 */
function pdks_fis_metin($x, int $maks = 500): string
{
    $t = pdks_fis_metin_duz($x, $maks);
    if ($t !== '' && strpbrk($t[0], '=+-@') !== false) $t = mb_substr("'" . $t, 0, max(0, $maks), 'UTF-8');
    return $t;
}

/**
 * Tam sayı ayrıştırır. Boş/'-'/'—'/'yok' → null (hata yok). "12,0"/"12.0" → 12; "3 kişi" → 3;
 * "12,5", negatif, "12 + 1" (birden çok sayı), $maks aşımı → null + $hata.
 */
function pdks_fis_say($x, int $maks, ?string &$hata): ?int
{
    $hata = null;
    if ($x === null) return null;
    if (is_bool($x)) { $hata = 'sayı olmalı.'; return null; }
    if (is_int($x) || is_float($x)) {
        if (is_float($x) && (is_nan($x) || is_infinite($x) || floor($x) !== $x)) { $hata = '"' . pdks_fis_metin($x, 40) . '" tam sayı olmalı.'; return null; }
        $n = (int)$x;
    } elseif (is_string($x)) {
        $s = trim(str_replace("\xC2\xA0", ' ', $x));
        if ($s === '' || $s === '-' || $s === '—' || $s === '–' || mb_strtolower($s, 'UTF-8') === 'yok') return null;
        $s = preg_replace('/\s*(kişi|kisi|adet|saat|sa)\.?$/iu', '', $s) ?? $s;
        $s = trim($s);
        $g = pdks_fis_metin($x, 40);
        if (preg_match('/^\d+$/D', $s)) $n = (int)$s;
        elseif (preg_match('/^(\d+)[.,]0+$/D', $s, $m)) $n = (int)$m[1];
        elseif (preg_match('/^\d+[.,]\d+$/D', $s)) { $hata = '"' . $g . '" tam sayı olmalı.'; return null; }
        elseif (preg_match('/^-\s*\d+([.,]\d+)?$/D', $s)) { $hata = '"' . $g . '" negatif olamaz.'; return null; }
        elseif (preg_match('/^[\d.,]+\s*[eE]\s*[+-]?\d+$/D', $s)) { $hata = '"' . $g . '" geçerli bir tam sayı değil.'; return null; }
        elseif (preg_match_all('/\d+/', $s) > 1) { $hata = '"' . $g . '" tek sayı değil — Birden çok sayı var; Tam ve Yarım sayılarını ayrı sütunlara yazın.'; return null; }
        else { $hata = '"' . $g . '" sayı değil.'; return null; }
    } else {
        $hata = 'sayı olmalı.'; return null;
    }
    if ($n < 0) { $hata = 'negatif olamaz.'; return null; }
    if ($n > $maks) { $hata = $n . ' çok büyük (en çok ' . $maks . ').'; return null; }
    return $n;
}

/**
 * v456 — «Tam» sütunu hücresi (Kadın / Erkek / Şeritçi Tam): tam sayı, «.5» ondalığı ya da (YALNIZ Erkek Tam'da) «A+B».
 * SAF, tamsayı aritmetiği, rastgelelik YOK. Tahmin YOK: tanınmayan her biçim HATA (belirsiz kalan kişi sayısı para yazar).
 *  - «33,5» / «33.5» / gerçek 33.5 (KADIN, ERKEK, SERITCI) → tam=33, yarim=1 (+ uyarı). «.5» dışı ondalık → HATA.
 *  - «12+1», «12 + 1», «+2» (YALNIZ ERKEK) → tam=A, seritci=B (+ uyarı). Başka kodda «+» → HATA (Kontrol Notu'na yazılmalı).
 *  - Diğer her şey (boş, «-», «yok», «3 kişi», sayı dışı…) pdks_fis_say() davranışıdır (RAMPACI da buna girer).
 * Eski «12+1 = 12 Tam + 1 Yarım» kuralı v456'da İPTAL EDİLDİ — geri ekleme.
 * @param mixed  $x    ham hücre değeri
 * @param string $kod  'KADIN'|'ERKEK'|'SERITCI' (başka kod: «+» ve «.5» yorumlanmaz, pdks_fis_say hatası döner)
 * @return array{tam:int, yarim:int, seritci:int, hata:?string, uyari:?string}
 */
function pdks_fis_say_parca($x, int $maks, string $kod): array
{
    $son = ['tam' => 0, 'yarim' => 0, 'seritci' => 0, 'hata' => null, 'uyari' => null];
    $yorumlu = in_array($kod, ['KADIN', 'ERKEK', 'SERITCI'], true);
    $s = null;
    if ($yorumlu) {
        if (is_string($x)) {
            $s = trim(str_replace(["\xC2\xA0", '＋'], [' ', '+'], $x));
            $s = trim(preg_replace('/\s*(kişi|kisi|adet)\.?$/iu', '', $s) ?? $s);
            $g = pdks_fis_metin($x, 40);
            if (preg_match('/^(\d+)\s*\+\s*(\d+)$/D', $s, $m) || preg_match('/^()\+\s*(\d+)$/D', $s, $m)) {
                if ($kod !== 'ERKEK') {
                    $son['hata'] = '«' . $g . '» bu alanda belirsiz — «+» yalnız Erkek alanında Şeritçi anlamına gelir; Kontrol Notu\'na yazın.';
                    return $son;
                }
                $a = $m[1] === '' ? 0 : (int)$m[1]; $b = (int)$m[2];
                if (strlen($m[1]) > 6 || strlen($m[2]) > 6 || $a > $maks || $b > $maks) {
                    $son['hata'] = '«' . $g . '» çok büyük (her sayı en çok ' . $maks . ').';
                    return $son;
                }
                $son['tam'] = $a; $son['seritci'] = $b;
                if ($b > 0) $son['uyari'] = '«' . $g . '» → ' . $a . ' Erkek + ' . $b . ' Şeritçi yorumlandı.';
                return $son;
            }
            if (preg_match('/^(\d+)[.,]50?$/D', $s, $m)) {
                return pdks_fis_say_yarimli((int)$m[1], strlen($m[1]), $g, $maks, $son);
            }
        } elseif (is_float($x) && !is_nan($x) && !is_infinite($x) && $x >= 0 && abs($x * 2 - round($x * 2)) < 1e-9 && ((int)round($x * 2)) % 2 === 1) {
            return pdks_fis_say_yarimli((int)floor($x), 1, pdks_fis_metin(str_replace('.', ',', rtrim(rtrim(sprintf('%.4F', $x), '0'), '.')), 40), $maks, $son);
        }
    }
    $h = null; $n = pdks_fis_say($x, $maks, $h);
    $son['tam'] = $n ?? 0; $son['hata'] = $h;
    return $son;
}

/** «N,5» → N Tam + 1 Yarım (pdks_fis_say_parca yardımcısı; $maks tam ve toplam için ayrı ayrı denetlenir). */
function pdks_fis_say_yarimli(int $tam, int $hane, string $g, int $maks, array $son): array
{
    if ($hane > 6 || $tam > $maks || $tam + 1 > $maks) {
        $son['hata'] = '«' . $g . '» çok büyük (en çok ' . $maks . ').';
        return $son;
    }
    $son['tam'] = $tam; $son['yarim'] = 1;
    $son['uyari'] = '«' . $g . '» → ' . $tam . ' Tam + 1 Yarım yorumlandı.';
    return $son;
}

/**
 * v463 — Rampacı yevmiye dağıtımı (SAF, tamsayı aritmetiği, RASTGELELİK YOK). M yevmiye, N kişi → her kişiye M div N,
 * kalan (M mod N) kişiye +1: 3 kişi 3 yevmiye → 3×1 · 3 kişi 5 yevmiye → 2 kişi 2 + 1 kişi 1 · 2 kişi 7 yevmiye → 1 kişi 4 + 1 kişi 3.
 * Ödeme dağılıma bağlı DEĞİLDİR (toplam yevmiye × Tam tarife); dağılım yalnız kişi başına kayıt/gösterim içindir.
 * Hata: N<1 · M<N (yevmiye kişi sayısından az olamaz) · tek kişiye $kisiUst'tan fazla (OCR hatası şüphesi).
 * @return array{ok:bool, hata?:string, gruplar:list<array{yevmiye:int,adet:int}>}  (yevmiye azalan sıralı)
 */
function pdks_fis_rampaci_dagit(int $n, int $m, int $kisiUst = PDKS_YEVMIYE_UST): array
{
    if ($n < 1) return ['ok' => false, 'hata' => 'Rampacı kişi sayısı en az 1 olmalı.', 'gruplar' => []];
    if ($m < $n) return ['ok' => false, 'hata' => "Rampacı yevmiye adedi ($m) kişi sayısından ($n) az olamaz.", 'gruplar' => []];
    $base = intdiv($m, $n); $kalan = $m % $n;
    $en = $kalan > 0 ? $base + 1 : $base;
    if ($en > $kisiUst) return ['ok' => false, 'hata' => "Rampacı: tek kişiye $en yevmiye düşüyor (en çok $kisiUst) — OCR hatası şüphesi; kişi ve yevmiye sayılarını kontrol edin.", 'gruplar' => []];
    $g = [];
    if ($kalan > 0) $g[] = ['yevmiye' => $base + 1, 'adet' => $kalan];
    if ($n - $kalan > 0) $g[] = ['yevmiye' => $base, 'adet' => $n - $kalan];
    return ['ok' => true, 'gruplar' => $g];
}

/** Excel seri numarası → Y-m-d (1900 sistemi; ≥61 için kesin). */
function pdks_fis_seri_tarih(float $seri): ?string
{
    if ($seri < 30000 || $seri >= 70000) return null;
    return (new DateTimeImmutable('1899-12-30 00:00:00'))->modify('+' . (int)floor($seri) . ' days')->format('Y-m-d');
}

/** Tarih → Y-m-d. Kabul: Excel seri, d.m.Y, d/m/Y, d-m-Y, Y-m-d, d.m.y (yy→20yy). Yıl 2020–2100. Boş → null (hata yok). */
function pdks_fis_tarih($x, ?string &$hata): ?string
{
    $hata = null;
    if ($x === null) return null;
    if ($x instanceof DateTimeInterface) $x = $x->format('Y-m-d');
    $g = pdks_fis_metin($x, 40);
    $y = $mo = $d = null;
    if (is_int($x) || is_float($x) || (is_string($x) && preg_match('/^\s*\d{5}(\.\d+)?\s*$/D', $x))) {
        $t = pdks_fis_seri_tarih((float)$x);
        if ($t === null) { $hata = '"' . $g . '" geçerli bir tarih değil.'; return null; }
        [$y, $mo, $d] = array_map('intval', explode('-', $t));
    } elseif (is_string($x)) {
        $s = trim($x);
        if ($s === '') return null;
        $s = preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?Z?$/', '', $s) ?? $s;
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $s, $m)) [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        elseif (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4}|\d{2})$/D', $s, $m)) {
            [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
            if ($y < 100) $y += 2000;
        } else { $hata = '"' . $g . '" geçerli bir tarih değil (GG.AA.YYYY yazın).'; return null; }
    } else { $hata = 'geçerli bir tarih değil.'; return null; }
    if (!checkdate((int)$mo, (int)$d, (int)$y)) { $hata = '"' . $g . '" geçerli bir tarih değil.'; return null; }
    if ($y < 2020 || $y > 2100) { $hata = '"' . $g . '" 2020–2100 arasında olmalı.'; return null; }
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
}

/** Saat → HH:MM. Kabul: Excel kesri, H, HH, H:MM, HH:MM, HH:MM:SS, HH.MM (iki haneli dakika), HHMM. "8,5" belirsiz → hata. */
function pdks_fis_saat($x, ?string &$hata): ?string
{
    $hata = null;
    if ($x === null) return null;
    if ($x instanceof DateTimeInterface) $x = $x->format('H:i');
    $g = pdks_fis_metin($x, 20);
    $sa = $dk = null;
    if (is_float($x) || is_int($x)) {
        $f = (float)$x;
        if ($f < 0) { $hata = '"' . $g . '" geçerli bir saat değil.'; return null; }
        if (is_float($x) && $f < 1.0 || ($f >= 1.0 && floor($f) !== $f)) {
            $kesir = $f - floor($f);
            $topDk = (int)round($kesir * 1440);
            if ($topDk >= 1440) { $hata = '"' . $g . '" geçerli bir saat değil.'; return null; }
            [$sa, $dk] = [intdiv($topDk, 60), $topDk % 60];
        } else { [$sa, $dk] = [(int)$f, 0]; }
    } elseif (is_string($x)) {
        $s = trim($x);
        if ($s === '') return null;
        if (preg_match('/^(\d{1,2})[:.](\d{2})(:\d{2})?$/D', $s, $m)) [$sa, $dk] = [(int)$m[1], (int)$m[2]];
        elseif (preg_match('/^0[.,]\d{3,}$/D', $s)) {
            $topDk = (int)round((float)str_replace(',', '.', $s) * 1440);
            if ($topDk >= 1440) { $hata = '"' . $g . '" geçerli bir saat değil.'; return null; }
            [$sa, $dk] = [intdiv($topDk, 60), $topDk % 60];
        }
        elseif (preg_match('/^(\d{2})(\d{2})$/D', $s, $m)) [$sa, $dk] = [(int)$m[1], (int)$m[2]];
        elseif (preg_match('/^\d{1,2}$/D', $s)) [$sa, $dk] = [(int)$s, 0];
        elseif (preg_match('/^\d{1,2}[.,]\d$/D', $s)) { $hata = '"' . $g . '" belirsiz — SS:DD yazın (örn. 08:30).'; return null; }
        else { $hata = '"' . $g . '" geçerli bir saat değil (SS:DD yazın).'; return null; }
    } else { $hata = 'geçerli bir saat değil.'; return null; }
    if ($sa < 0 || $sa > 23 || $dk < 0 || $dk > 59) { $hata = '"' . $g . '" geçerli bir saat değil (00:00–23:59).'; return null; }
    return sprintf('%02d:%02d', $sa, $dk);
}

/** Fiş no normalizasyonu: boşluklar atılır, büyük harf, yalnız [A-Z0-9._/-], 1–30 karakter; aksi null. Baştaki sıfır KORUNUR. */
function pdks_fis_fisno_norm(string $s): ?string
{
    $s = preg_replace('/\s+/u', '', trim($s)) ?? '';
    $s = mb_strtoupper($s, 'UTF-8');
    return preg_match('/^[A-Z0-9._\/-]{1,30}$/D', $s) ? $s : null;
}

// =========================================================
// E. SAF PLAN YARDIMCILARI
// =========================================================

/**
 * Fişin kimlikleri — tekillik = depo + fiş no + revizyon (tarih ve çavuş HARİÇ: OCR hatasıyla düzeltilmiş
 * aynı fiş "yeni" sayılıp çift yazılmasın). 32 küçük hex (pdks_faz8j_istek_id kalıbı).
 * @return array{fis:string, servis:string}
 */
function pdks_fis_istek_idleri(string $depo, string $fisNo, int $rev): array
{
    $no = pdks_fis_fisno_norm($fisNo) ?? mb_strtoupper(preg_replace('/\s+/u', '', trim($fisNo)) ?? '', 'UTF-8');
    $govde = pdks_fis_fold($depo) . '|' . $no . '|r' . $rev;
    return [
        'fis' => substr(hash('sha256', 'fis|' . $govde), 0, 32),
        'servis' => substr(hash('sha256', 'fis-servis|' . $govde), 0, 32),
    ];
}

/** Yarım gün süresi (dk): Tam'ın yarısı, 30 dk'ya aşağı yuvarlı, en az 30. 540 → 270. */
function pdks_fis_yarim_dk(int $tamDk): int
{
    return max(30, intdiv(intdiv($tamDk, 2), 30) * 30);
}

/**
 * Yalnız TOPLAM FM saatinden kişi başı saatleri üretir (tamamen aritmetik, RASTGELE YOK):
 * K verilmemişse cap = min(kisiUstSaat, kmaxSis) ve K = ceil(H/cap); verilmişse cap = kmaxSis.
 * q = H div K, r = H mod K → r kişi (q+1) sa, K−r kişi q sa (azalan sıralı).
 * $kmaxSis: kişi başı en çok FM saati (çift yevmiye / 24 sa sınırı); $havuz: FM'ye girebilecek Tam kişi sayısı.
 * @return array{ok:bool, hata?:string, saatler?:int[], k?:int}
 */
function pdks_fis_fm_toplam_dagit(int $h, ?int $k, int $kisiUstSaat, int $kmaxSis = 15, ?int $havuz = null): array
{
    if ($h < 1) return ['ok' => false, 'hata' => 'Toplam FM saati en az 1 olmalı.'];
    if ($kmaxSis < 1) return ['ok' => false, 'hata' => 'Bu çavuşun süre/çift yevmiye eşikleri FM verilmesine izin vermiyor.'];
    if ($k === null) {
        $cap = max(1, min($kisiUstSaat, $kmaxSis));
        $k = (int)ceil($h / $cap);
    } else {
        $cap = $kmaxSis;
        if ($k < 1) return ['ok' => false, 'hata' => 'FM kişi sayısı en az 1 olmalı.'];
    }
    if ($k > $h) return ['ok' => false, 'hata' => "FM'ye giren her kişi en az 1 saat yapar; kişi sayısı (K=$k) toplam saati (H=$h) aşamaz."];
    if ($havuz !== null && $k > $havuz) return ['ok' => false, 'hata' => "FM kişi sayısı ($k) Tam kişi sayısını ($havuz) aşıyor — FM kova sütunlarını doldurun."];
    if ($h > $k * $cap) return ['ok' => false, 'hata' => "$k kişi × en çok $cap sa = " . ($k * $cap) . " < $h; kişi sayısını artırın ya da FM kova sütunlarını doldurun."];
    $q = intdiv($h, $k); $r = $h % $k;
    $saatler = array_merge(array_fill(0, $r, $q + 1), array_fill(0, $k - $r, $q));
    return ['ok' => true, 'saatler' => $saatler, 'k' => $k];
}

/**
 * FM'ye giren kişileri (saat listesi) tip havuzlarına (Tam kişi sayısı ağırlıklı) dağıtır — tamsayı aritmetiği,
 * en büyük kalan yöntemi, eşitlikte sabit tip sırası KADIN < ERKEK < RAMPACI < SERITCI; kişi→tip: kalan kotası en büyük,
 * eşitlikte o ana kadar atanan saat toplamı küçük, sonra tip sırası.
 * @param int[] $saatler kişi başı saat; @param array<string,int> $havuz KOD → Tam kişi sayısı
 * @return array{kota:array<string,int>, dagilim:array<string,array<int,int>>, saat:array<string,int>}
 */
function pdks_fis_fm_tip_dagit(array $saatler, array $havuz): array
{
    $sira = ['KADIN' => 0, 'ERKEK' => 1, 'RAMPACI' => 2, 'SERITCI' => 3];
    $havuz = array_filter(array_map('intval', $havuz), fn($w) => $w > 0);
    $tipler = array_keys($havuz);
    usort($tipler, fn($a, $b) => ($sira[$a] ?? 99) <=> ($sira[$b] ?? 99) ?: strcmp($a, $b));
    $saatler = array_values(array_map('intval', $saatler));
    rsort($saatler, SORT_NUMERIC);
    $K = count($saatler); $W = array_sum($havuz);
    $kota = []; $kalan = [];
    foreach ($tipler as $t) { $kota[$t] = $W > 0 ? intdiv($K * $havuz[$t], $W) : 0; $kalan[$t] = $W > 0 ? ($K * $havuz[$t]) % $W : 0; }
    $eksik = $K - array_sum($kota);
    $siraTip = $tipler;
    usort($siraTip, fn($a, $b) => $kalan[$b] <=> $kalan[$a] ?: ($sira[$a] ?? 99) <=> ($sira[$b] ?? 99) ?: strcmp($a, $b));
    foreach ($siraTip as $t) {
        if ($eksik > 0 && $kota[$t] < $havuz[$t]) { $kota[$t]++; $eksik--; }
    }
    $kalanKota = $kota; $atanan = array_fill_keys($tipler, 0);
    $dagilim = array_fill_keys($tipler, []);
    foreach ($saatler as $s) {
        $en = null;
        foreach ($tipler as $t) {
            if ($kalanKota[$t] < 1) continue;
            if ($en === null || $kalanKota[$t] > $kalanKota[$en] || ($kalanKota[$t] === $kalanKota[$en] && $atanan[$t] < $atanan[$en])) $en = $t;
        }
        if ($en === null) break;
        $kalanKota[$en]--; $atanan[$en] += $s;
        $dagilim[$en][$s] = ($dagilim[$en][$s] ?? 0) + 1;
    }
    foreach ($dagilim as $t => &$d) krsort($d, SORT_NUMERIC);
    unset($d);
    $dagilim = array_filter($dagilim, fn($d) => $d !== []);
    return ['kota' => $kota, 'dagilim' => $dagilim, 'saat' => $atanan];
}

// =========================================================
// D. ÇAVUŞ EŞLEŞTİRME + NORMALİZASYON
// =========================================================

/** foremen tümü (tek sorgu), aktifler önce. @return list<array{id:int,code:string,name:string,is_active:int}> */
function pdks_fis_cavuslar(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, code, name, is_active FROM foremen ORDER BY is_active DESC, name') as $r) {
        $out[] = ['id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'], 'is_active' => (int)$r['is_active']];
    }
    return $out;
}

/**
 * Sistem işçi tipi kodları (sıra SABİT: dağıtım ve grup sırası bunu izler). v455: sert-kodlu liste yerine tip kayıt
 * defterinin politika listesi (KADIN, ERKEK, RAMPACI, SERITCI) — yeni sistem tipi eklenince burası ayrışmaz.
 */
function pdks_fis_tip_kodlari(): array { return pdks_gunluk_desteklenen_tip_kodlari(); }

/**
 * v455 — FM havuzunun VARSAYILANI («Tümü» / FM Tipi boş): Şeritçi HARİÇ. Şeritçi'nin FM fiyatı diğer tiplerden
 * farklı olabilir; varsayılan havuza girse fiyat-nötr denetimi kullanıcıyı gereksiz hataya düşürürdü. Şeritçi FM'ye
 * yalnız «FM Tipi» hücresinde açıkça yazılırsa girer.
 * @return string[]
 */
function pdks_fis_fm_varsayilan_kodlar(): array
{
    return array_values(array_diff(pdks_fis_tip_kodlari(), [PDKS_GUNLUK_SERITCI_KOD]));
}

/** Sistem tipi kodu → Türkçe harfli görünen ad (hata/uyarı metinleri için). */
function pdks_fis_tip_adi(string $kod): string
{
    static $ad = ['KADIN' => 'Kadın', 'ERKEK' => 'Erkek', 'RAMPACI' => 'Rampacı', 'SERITCI' => 'Şeritçi'];
    return $ad[$kod] ?? ucfirst(mb_strtolower($kod, 'UTF-8'));
}

/** FM tipi hücresi → kod listesi (null = boş). Tanınmazsa false; Rampacı içeren değer 'rampaci' (Rampacı yevmiyelidir, FM yapmaz). */
function pdks_fis_fm_tipi_coz($v)
{
    $f = pdks_fis_fold(pdks_fis_metin_duz($v, 60));
    if ($f === '') return null;
    $varsayilan = pdks_fis_fm_varsayilan_kodlar();   // v455: «Tümü» Şeritçi'yi KAPSAMAZ
    $harita = ['tumu' => $varsayilan, 'hepsi' => $varsayilan, 'tum' => $varsayilan,
               'kadin' => ['KADIN'], 'bayan' => ['KADIN'], 'erkek' => ['ERKEK'], 'seritci' => ['SERITCI'],
               'rampaci' => 'rampaci', 'erkek rampaci' => 'rampaci', 'erkek ve rampaci' => 'rampaci', 'rampaci erkek' => 'rampaci',
               'erkek seritci' => ['ERKEK', 'SERITCI'], 'erkek ve seritci' => ['ERKEK', 'SERITCI'], 'seritci erkek' => ['ERKEK', 'SERITCI']];
    return $harita[$f] ?? false;
}

/**
 * pdks_fis_oku() çıktısını fiş modellerine çevirir (SAF). Hata biçimi: "Satır {n}, «{Başlık}»: {mesaj}".
 * Hücre tipleri: s (metin) · n (sayı) · b · e (boş) · f (değeri olmayan formül → hata) · fc (önbellekli formül → uyarı).
 * @return array{fisler:list<array>, genel_hatalar:string[]}
 */
function pdks_fis_normalize(array $oku, array $cavus): array
{
    // Depo / Çavuş dosyada DEĞİL, yükleme ekranında seçilir: $cavus = seçilen çavuş satırı (pdks_fis_cavuslar()).
    // Dosyadaki TÜM fişler bu çavuşa aittir.
    $cavusSabit = ['id' => (int)($cavus['id'] ?? 0), 'kod' => (string)($cavus['code'] ?? ''), 'ad' => (string)($cavus['name'] ?? ''), 'yontem' => 'secim'];
    if ($cavusSabit['id'] < 1) return ['fisler' => [], 'genel_hatalar' => ['Çavuş seçilmedi.']];
    $satirlar = array_values($oku['satirlar'] ?? []);
    if (!$satirlar) return ['fisler' => [], 'genel_hatalar' => ['Dosyada okunacak fiş satırı bulunamadı.']];
    if (count($satirlar) > PDKS_FIS_MAX_FIS) {
        return ['fisler' => [], 'genel_hatalar' => ['En çok ' . PDKS_FIS_MAX_FIS . ' fiş yüklenebilir (dosyada ' . count($satirlar) . ' satır var); dosyayı bölün.']];
    }
    $bugun = date('Y-m-d');
    $baslik = [];
    foreach (pdks_fis_sutunlar() as $c) $baslik[$c['anahtar']] = $c['baslik'];
    foreach (pdks_fis_eski_sutunlar() as $e) $baslik[$e['anahtar']] = $e['baslik'];   // v463: eski Rampacı sütunları (hata başlığı)
    $fisler = [];
    foreach ($satirlar as $sat) {
        $n = (int)($sat['satir'] ?? 0);
        $hu = is_array($sat['hucreler'] ?? null) ? $sat['hucreler'] : [];
        $dolu = false;
        foreach ($hu as $c) { $v = $c['v'] ?? null; if ($v !== null && trim((string)(is_scalar($v) ? $v : 'x')) !== '') { $dolu = true; break; } }
        if (!$dolu) continue;
        $hatalar = []; $uyarilar = [];
        $H = fn(string $a, string $m) => "Satır $n, «" . ($baslik[$a] ?? $a) . "»: $m";
        // Hücre değeri (formül kuralı burada)
        $al = function (string $a) use ($hu, &$hatalar, &$uyarilar, $H) {
            $c = $hu[$a] ?? null;
            if (!is_array($c)) return null;
            $t = (string)($c['t'] ?? 's');
            if ($t === 'f') { $hatalar[] = $H($a, 'Formül yerine değer yazın.'); return null; }
            if ($t === 'fc') $uyarilar[] = $H($a, 'formül önbellek değeriyle okundu — kontrol edin.');
            return $c['v'] ?? null;
        };
        $say = function (string $a, int $maks) use ($al, &$hatalar, $H): ?int {
            $v = $al($a);
            $h = null; $r = pdks_fis_say($v, $maks, $h);
            if ($h !== null) $hatalar[] = $H($a, $h);
            return $r;
        };

        // Fiş No
        $ham = $hu['fis_no'] ?? null; $fisNo = '';
        $fisNoHamSayi = false;
        $fv = $al('fis_no');
        if (is_int($fv) || is_float($fv)) {
            $fisNoHamSayi = true;
            $fisNo = (string)(is_float($fv) && floor($fv) === $fv ? (int)$fv : $fv);
            $uyarilar[] = $H('fis_no', 'sayı olarak gelmiş; baştaki sıfır kaybolmuş olabilir (örn. 01410) — METİN olarak yazın.');
        } else {
            $fisNo = pdks_fis_metin_duz($fv, 60);
        }
        $fisNoN = null;
        if ($fisNo === '') $hatalar[] = $H('fis_no', 'Fiş No boş.');
        else {
            $fisNoN = pdks_fis_fisno_norm($fisNo);
            if ($fisNoN === null) $hatalar[] = $H('fis_no', '"' . pdks_fis_metin_duz($fisNo, 40) . '" geçersiz (harf, rakam ve . _ / - ; en çok 30 karakter).');
            elseif (str_starts_with($fisNoN, 'ORNEK-')) $hatalar[] = $H('fis_no', 'Örnek satırı silinmemiş (ORNEK- ile başlayan Fiş No).');
        }

        // Tarih
        $tarih = null; $th = null;
        $tv = $al('tarih');
        $tarih = pdks_fis_tarih($tv, $th);
        if ($th !== null) $hatalar[] = $H('tarih', $th);
        elseif ($tarih === null) $hatalar[] = $H('tarih', 'Tarih boş.');
        elseif ($tarih >= $bugun) $hatalar[] = $H('tarih', 'bugün veya gelecek tarihli fişler desteklenmez.');

        // Çavuş: seçilen çavuş (pasifse uyarı; gerçek ret toplu_onizle'den gelir)
        $cv = $cavusSabit;
        if (empty($cavus['is_active'])) {
            $cv['uyari'] = 'Çavuş pasif — yeni mesai açılamaz, mesai varsa eklenir.';
            $uyarilar[] = "Satır $n: " . $cv['uyari'];
        }

        // Sayılar
        // v456: KADIN / ERKEK / SERITCI «Tam» hücresi pdks_fis_say_parca() ile okunur («33,5» → 33 Tam + 1 Yarım; YALNIZ Erkek'te
        // «A+B» → A Erkek + B Şeritçi). RAMPACI eski davranış (tam sayı). Aynı kişi iki yoldan SAYILMAZ: «.5» ile aynı tipin Yarım
        // sütunu birlikte doluysa ya da Erkek «+B» ile «Şeritçi Tam» birlikte doluysa HATA (tahmin/toplama yok).
        $sy = []; $parca = [];
        $kayit = pdks_gunluk_tip_kayit();
        foreach (pdks_fis_tip_kodlari() as $KOD) {
            $on = (string)($kayit[$KOD]['sutun'] ?? '');
            if ($KOD === 'RAMPACI') {
                // v463 — RAMPACI: saat bazlı Tam/Yarım DEĞİL, «Rampacı Kişi» + «Rampacı Yevmiye». Eski «Rampacı Tam/Yarım» sütunları
                // DOLUYSA net HATA (sessiz tip kaybı olmasın); 0/boş sessiz. «+» ve «.5» bu sütunlarda pdks_fis_say hatasıdır (tahmin yok).
                foreach (pdks_fis_eski_sutunlar() as $e) {
                    $ev = $al($e['anahtar']);
                    $eh = null; $en = pdks_fis_say($ev, 250, $eh);
                    if ($eh !== null || (int)$en > 0) {
                        $hatalar[] = $H($e['anahtar'], '«Rampacı Tam/Yarım» eski şablona aittir — yeni şablonu indirip «' . $baslik['rampaci_kisi'] . '» ve «' . $baslik['rampaci_yevmiye'] . '» kullanın.');
                        break;
                    }
                }
                $h0 = count($hatalar);
                $rk = $say('rampaci_kisi', 250); $ry = $say('rampaci_yevmiye', 250);
                $rkV = $rk ?? 0; $ryV = $ry ?? 0;
                if (count($hatalar) === $h0) {
                    if ($rkV > 0 && $ryV < 1) $hatalar[] = $H('rampaci_yevmiye', 'Rampacı yevmiye adedi yok («' . $baslik['rampaci_kisi'] . '» = ' . $rkV . '). Fişte yevmiye adedi yazmıyorsa iki sütunu da boş bırakın (Kontrol Notu\'na yazın).');
                    elseif ($ryV > 0 && $rkV < 1) $hatalar[] = $H('rampaci_kisi', 'Rampacı kişi sayısı yok («' . $baslik['rampaci_yevmiye'] . '» = ' . $ryV . '). İki sütunu birlikte doldurun.');
                    elseif ($rkV > 0) {
                        $dg = pdks_fis_rampaci_dagit($rkV, $ryV);
                        if (!$dg['ok']) $hatalar[] = $H('rampaci_yevmiye', (string)$dg['hata']);
                    }
                }
                $sy[$KOD] = ['tam' => 0, 'yarim' => 0, 'kisi' => $rkV, 'yevmiye' => $ryV];
                continue;
            }
            if ($on === '' || pdks_fis_sutun($on . '_tam') === null) { $sy[$KOD] = ['tam' => 0, 'yarim' => 0]; continue; }
            $yarimSut = $say($on . '_yarim', 250) ?? 0;
            if (in_array($KOD, ['KADIN', 'ERKEK', 'SERITCI'], true)) {
                $r = pdks_fis_say_parca($al($on . '_tam'), 250, $KOD);
                if ($r['hata'] !== null) $hatalar[] = $H($on . '_tam', $r['hata']);
                elseif ($r['uyari'] !== null) $uyarilar[] = $H($on . '_tam', $r['uyari']);
                if ($r['hata'] === null && $r['yarim'] > 0 && $yarimSut > 0) {
                    $hatalar[] = $H($on . '_tam', 'Ondalık («.5») yazımı ile «' . $baslik[$on . '_yarim'] . '» sütunu birlikte kullanılamaz (aynı kişi iki kez sayılırdı); yalnız birini yazın.');
                }
            } else {
                $r = ['tam' => $say($on . '_tam', 250) ?? 0, 'yarim' => 0, 'seritci' => 0, 'hata' => null, 'uyari' => null];
            }
            $parca[$KOD] = $r;
            $sy[$KOD] = ['tam' => $r['tam'], 'yarim' => $r['yarim'] + $yarimSut];
        }
        // Erkek «+B» → Şeritçi Tam'a eklenir; «Şeritçi Tam» sütunu da doluysa çift sayım olur → HATA.
        $erkekPlus = (int)($parca['ERKEK']['seritci'] ?? 0);
        if ($erkekPlus > 0 && isset($sy['SERITCI'])) {
            $sTamDolu = (int)($parca['SERITCI']['tam'] ?? 0) + (int)($parca['SERITCI']['yarim'] ?? 0) > 0;
            if ($sTamDolu) $hatalar[] = $H('erkek_tam', 'Şeritçi hem «Erkek Tam» içindeki «+' . $erkekPlus . '» yazımından hem de «' . $baslik['seritci_tam'] . '» sütunundan geliyor (çift sayım); yalnız birini kullanın.');
            $sy['SERITCI']['tam'] += $erkekPlus;
            if ($sy['SERITCI']['tam'] > 250) $hatalar[] = $H('seritci_tam', $sy['SERITCI']['tam'] . ' çok büyük (en çok 250).');
        }
        $kova = [];
        for ($k = 1; $k <= PDKS_FIS_FM_KOVA_MAX; $k++) $kova[$k] = $say('fm' . $k, 250) ?? 0;
        $fmToplam = $say('fm_toplam', 1000);
        $fmKisi = $say('fm_kisi', 250);
        $ft = pdks_fis_fm_tipi_coz($al('fm_tipi'));
        if ($ft === 'rampaci') { $hatalar[] = $H('fm_tipi', 'Rampacı yevmiyelidir, FM yapmaz («' . pdks_fis_metin_duz($hu['fm_tipi']['v'] ?? '', 40) . '»). FM Tipi: Tümü, Kadın, Erkek, Şeritçi ya da Erkek+Şeritçi.'); $ft = null; }
        elseif ($ft === false) { $hatalar[] = $H('fm_tipi', '"' . pdks_fis_metin_duz($hu['fm_tipi']['v'] ?? '', 40) . '" tanınmadı (Tümü, Kadın, Erkek, Şeritçi, Erkek+Şeritçi).'); $ft = null; }
        $maksSv = defined('PDKS_SERVIS_MAX_ADET') ? (int)PDKS_SERVIS_MAX_ADET : 99;
        $servis = ['buyuk' => $say('servis_buyuk', $maksSv) ?? 0, 'kucuk' => $say('servis_kucuk', $maksSv) ?? 0];

        // Giriş + revizyon
        $gh = null; $giris = pdks_fis_saat($al('giris'), $gh);
        if ($gh !== null) $hatalar[] = $H('giris', $gh);
        $girisVars = $giris === null;
        if ($giris === null) $giris = PDKS_FIS_VARSAYILAN_GIRIS;
        $rev = $say('rev', 9) ?? 0;

        // v456 — Ham Metin dedektörü (YALNIZ uyarı, engel DEĞİL, hiçbir şey yazmaz/düzeltmez): Ham Metin «Erkek A + B» gösteriyor ama
        // «Erkek Yarım» dolu ve Şeritçi boş → yapay zekâ ESKİ komutla («B = Yarım») doldurmuş olabilir; yeni kuralda «+B» Şeritçi'dir.
        $ham500 = pdks_fis_metin($al('ham'), 500);
        $eskiSupheli = false;
        if ($ham500 !== '' && preg_match('/erkek[^|;\n]{0,40}?(\d+)\s*[+＋]\s*(\d+)/iu', $ham500) === 1
            && (int)($sy['ERKEK']['yarim'] ?? 0) > 0 && (int)($sy['SERITCI']['tam'] ?? 0) === 0) {
            $eskiSupheli = true;
            $uyarilar[] = $H('ham', 'Ham Metin «Erkek A + B» gösteriyor ama «' . $baslik['erkek_yarim'] . '» dolu — yeni kuralda «+B» Şeritçi\'dir («Erkek Tam» hücresine «A+B» yazılmalı). Yapay zekâyı yeni komutla yeniden çalıştırın; kayıt varsayılan olarak SEÇİLİ gelmez.');
        }

        $fisler[] = [
            'satir' => $n, 'fis_no' => $fisNoN ?? $fisNo, 'fis_no_ham_sayi' => $fisNoHamSayi, 'tarih' => $tarih,
            'cavus' => $cv, 'say' => $sy, 'fm_kova' => $kova, 'fm_toplam' => $fmToplam, 'fm_kisi' => $fmKisi, 'fm_tipi' => $ft,
            'servis' => $servis, 'giris' => $giris, 'giris_varsayilan' => $girisVars, 'rev' => $rev,
            'not' => pdks_fis_metin($al('not'), 500), 'ham' => $ham500, 'kontrol' => pdks_fis_metin($al('kontrol'), 500),
            'cakisma_dosya' => false, 'cakisma_sira' => 0, 'eski_yorum_supheli' => $eskiSupheli, 'hatalar' => $hatalar, 'uyarilar' => $uyarilar,
        ];
    }
    // Dosya düzeyi: aynı Fiş No
    $noSatirlar = [];
    foreach ($fisler as $i => $f) if ($f['fis_no'] !== '') $noSatirlar[$f['fis_no']][] = $i;
    foreach ($noSatirlar as $no => $idx) {
        if (count($idx) < 2) continue;
        $satirNolari = implode(', ', array_map(fn($i) => $fisler[$i]['satir'], $idx));
        foreach ($idx as $i) $fisler[$i]['hatalar'][] = "Fiş $no: aynı Fiş No dosyada birden çok satırda (satır $satirNolari).";
    }
    // Aynı çavuş + gün birden çok fiş
    $cg = [];
    foreach ($fisler as $i => $f) if ($f['cavus']['id'] !== null && $f['tarih'] !== null) $cg[$f['cavus']['id'] . '|' . $f['tarih']][] = $i;
    foreach ($cg as $idx) {
        if (count($idx) < 2) continue;
        $satirNolari = implode(', ', array_map(fn($i) => $fisler[$i]['satir'], $idx));
        foreach ($idx as $sira => $i) {
            $fisler[$i]['cakisma_dosya'] = true; $fisler[$i]['cakisma_sira'] = $sira;
            $fisler[$i]['uyarilar'][] = "Aynı dosyada aynı çavuş + gün için " . count($idx) . " fiş var (satır $satirNolari); birden çok fiş aynı mesaiye eklenir.";
        }
    }
    return ['fisler' => $fisler, 'genel_hatalar' => []];
}

// =========================================================
// E. FM ÜCRET NÖTRLÜĞÜ + SAF PLAN + ZAMANLAMA
// =========================================================

/**
 * FM dağılımının tutarı etkileyip etkilemediği. $tipler[KOD]['oran'] = [var, fm_modu, fm_birim, para].
 * ≤1 tip → true. Hepsinin oranı var, mod aynı ∈ {hourly,fixed}, birim ve para eşitse true; oranı olmayan varsa
 * null (bilinmiyor); diğer durumda false.
 * @return array{notr:?bool, mod:?string, neden:string}
 */
function pdks_fis_fm_notr(array $baglamTipler, array $izinliKodlar): array
{
    $izinli = array_values(array_unique($izinliKodlar));
    $mod0 = isset($izinli[0]) ? ($baglamTipler[$izinli[0]]['oran']['fm_modu'] ?? null) : null;
    if (count($izinli) <= 1) return ['notr' => true, 'mod' => $mod0, 'neden' => 'Tek tip — dağılım tutarı değiştirmez.'];
    $modlar = []; $birimler = []; $paralar = [];
    foreach ($izinli as $kod) {
        $o = $baglamTipler[$kod]['oran'] ?? null;
        if (!is_array($o) || empty($o['var'])) return ['notr' => null, 'mod' => null, 'neden' => 'Fiyat tanımı eksik/belirsiz (' . $kod . ').'];
        $modlar[(string)($o['fm_modu'] ?? '')] = true;
        $birimler[sprintf('%.4F', (float)($o['fm_birim'] ?? 0))] = true;
        $paralar[(string)($o['para'] ?? '')] = true;
    }
    $mod = (string)array_key_first($modlar);
    if (count($modlar) === 1 && in_array($mod, ['hourly', 'fixed'], true) && count($birimler) === 1 && count($paralar) === 1) {
        return ['notr' => true, 'mod' => $mod, 'neden' => 'FM modu ve birim tutarı tüm tiplerde aynı.'];
    }
    return ['notr' => false, 'mod' => null, 'neden' => 'FM modu/birimi/para birimi tipler arasında farklı.'];
}

/** Grup etiketi: "Erkek · FM 2 sa" · "Rampacı · 2 yevmiye" (v463). */
function pdks_fis_grup_etiketi(array $g): string
{
    $p = $g['profil'] === 'fm' ? 'FM ' . (int)$g['fm_saat'] . ' sa' : ($g['profil'] === 'yarim' ? 'Yarım' : ($g['profil'] === 'yevmiye' ? (int)($g['yevmiye'] ?? 0) . ' yevmiye' : 'Tam'));
    return (string)($g['tip_ad'] ?? $g['kod']) . ' · ' . $p;
}

/** FM'ye giren tiplerin izinli kümesi: fişin FM Tipi, yoksa sayfa seçeneği. */
function pdks_fis_fm_izinli_kodlar(?array $fisTipi, string $secenek): array
{
    if ($fisTipi) return array_values(array_intersect(pdks_fis_tip_kodlari(), $fisTipi));
    if ($secenek === 'kadin') return ['KADIN'];
    if ($secenek === 'erkek' || $secenek === 'erkek_rampaci') return ['ERKEK'];   // eski «erkek_rampaci» token değeri = «erkek» (Rampacı FM yapmaz)
    if ($secenek === 'seritci') return ['SERITCI'];
    if ($secenek === 'erkek_seritci') return ['ERKEK', 'SERITCI'];
    return pdks_fis_fm_varsayilan_kodlar();   // v455: Şeritçi varsayılan havuza GİRMEZ
}

/**
 * Fişten kayıt planı (SAF — DB yok; eşikler $baglam'dan, o da sınıflandırıcıdan gelir). Grup sırası SABİT:
 * tip (KADIN, ERKEK, RAMPACI, SERITCI) × profil (tam, fm 1..n artan, yarim). FM kişileri Tam kişilerden düşülür; Yarım'a
 * FM verilmez. $baglam = ['tipler'=>[KOD=>['id','ad','tam_dk','fm_bas_dk','cift_dk','oran'=>[var,fm_modu,fm_birim,para]]],
 * 'fm_tip_secenegi'=>'tumu'|'kadin'|'erkek'|'seritci'|'erkek_seritci'].
 * @return array{ok:bool,hatalar:string[],uyarilar:string[],gruplar:list<array>,fm:array,servis:array,kisi_toplam:int,hash:string}
 */
function pdks_fis_plan(array $fis, array $baglam): array
{
    $hatalar = []; $uyarilar = [];
    $tipler = is_array($baglam['tipler'] ?? null) ? $baglam['tipler'] : [];
    $secenek = (string)($baglam['fm_tip_secenegi'] ?? 'tumu');
    $fmYok = ['mod' => 'yok', 'saatler' => [], 'tip_dagilim' => [], 'toplam_saat' => 0, 'kisi' => 0, 'notr' => null, 'aciklama' => ''];
    $servis = ['buyuk' => (int)($fis['servis']['buyuk'] ?? 0), 'kucuk' => (int)($fis['servis']['kucuk'] ?? 0)];
    $sonuc = function () use (&$hatalar, &$uyarilar, &$gruplar, &$fm, &$servis, &$kisiToplam, $fis, $secenek) {
        $kanon = ['g' => (string)($fis['giris'] ?? ''), 'sv' => [$servis['buyuk'], $servis['kucuk']], 'fmt' => $secenek,
                  'gr' => array_map(fn($g) => [$g['kod'], $g['profil'], $g['fm_saat'], $g['adet'], $g['sure_dk'], (int)($g['yevmiye'] ?? 0)], $gruplar),
                  'fm' => $fm['saatler'] ?? []];
        return ['ok' => $hatalar === [], 'hatalar' => $hatalar, 'uyarilar' => $uyarilar, 'gruplar' => $gruplar, 'fm' => $fm, 'servis' => $servis,
                'kisi_toplam' => $kisiToplam, 'hash' => substr(hash('sha256', json_encode($kanon, JSON_UNESCAPED_UNICODE)), 0, 16)];
    };
    $gruplar = []; $fm = $fmYok; $kisiToplam = 0;

    // 1) kişi sayıları + bağlamda tip var mı
    $sayi = [];
    $rampaciVar = false;
    foreach (pdks_fis_tip_kodlari() as $kod) {
        $t = (int)($fis['say'][$kod]['tam'] ?? 0); $y = (int)($fis['say'][$kod]['yarim'] ?? 0);
        // v463: yevmiyeli Rampacı — 'kisi' (kişi sayısı) + 'yevmiye' (toplam yevmiye adedi); Tam/Yarım değildir, FM havuzuna GİRMEZ.
        $kisi = (int)($fis['say'][$kod]['kisi'] ?? 0); $yev = (int)($fis['say'][$kod]['yevmiye'] ?? 0);
        $sayi[$kod] = ['tam' => $t, 'yarim' => $y, 'kisi' => $kisi, 'yevmiye' => $yev];
        $kisiToplam += $t + $y + $kisi;
        if ($kisi > 0) $rampaciVar = true;
        if (($t + $y + $kisi) > 0 && !isset($tipler[$kod])) $hatalar[] = pdks_fis_tip_adi($kod) . ' işçi tipi sistemde bulunamadı ya da pasif (tip tanımı yok).';
    }
    if ($kisiToplam === 0) {
        $hatalar[] = ($servis['buyuk'] + $servis['kucuk']) > 0
            ? 'Yalnız servisli fiş desteklenmez — mesaide en az bir işçi kaydı olmalı (servisi Mesai Detayı\'ndan girin).'
            : 'Boş fiş: hiç işçi sayısı girilmemiş.';
        return $sonuc();
    }
    if ($kisiToplam > PDKS_FAZ8J_TOPLU_LIMIT) {
        $hatalar[] = 'Bir fişte en çok ' . PDKS_FAZ8J_TOPLU_LIMIT . ' kişi kaydı yazılabilir (fişte: ' . $kisiToplam . ').';
        return $sonuc();
    }
    if ($rampaciVar) {
        // v463: kolon kurulmamışsa yevmiyeli Rampacı fişi FAIL-CLOSED (hata + sıfır yazım); diğer fişler etkilenmez.
        if (empty($baglam['yevmiye_hazir'])) $hatalar[] = 'Rampacı yevmiye alanı kurulmadı (migrate.php › «Rampacı yevmiye alanı») — yevmiyeli fiş yazılamaz.';
        foreach ($sayi as $kodR => $sR) {
            if ((int)$sR['kisi'] < 1) continue;
            $dR = pdks_fis_rampaci_dagit((int)$sR['kisi'], (int)$sR['yevmiye']);
            if (!$dR['ok']) $hatalar[] = (string)$dR['hata'];
        }
    }
    if ($hatalar) return $sonuc();

    // 2) FM biçimi
    $kova = []; $kovaKisi = 0; $kovaSaat = 0;
    for ($k = 1; $k <= PDKS_FIS_FM_KOVA_MAX; $k++) {
        $nk = (int)($fis['fm_kova'][$k] ?? 0);
        $kova[$k] = $nk; $kovaKisi += $nk; $kovaSaat += $nk * $k;
    }
    $H = isset($fis['fm_toplam']) ? (int)$fis['fm_toplam'] : null;
    $K = isset($fis['fm_kisi']) ? (int)$fis['fm_kisi'] : null;
    $mod = 'yok';
    if ($kovaKisi > 0) {
        $mod = 'kova';
        if ($H !== null && $H > 0 && $H !== $kovaSaat) $hatalar[] = "«Toplam FM Saati» ($H) FM kova sütunlarının toplamıyla ($kovaSaat sa) uyuşmuyor — yalnız birini doldurun.";
        elseif ($H !== null && $H > 0) $uyarilar[] = "«Toplam FM Saati» ($H) kova toplamıyla tutarlı; yok sayıldı.";
        if ($K !== null && $K > 0 && $K !== $kovaKisi) $hatalar[] = "«FM Kişi Sayısı» ($K) FM kova sütunlarındaki kişi toplamıyla ($kovaKisi) uyuşmuyor.";
    } elseif ($H !== null && $H > 0) {
        $mod = 'toplam';
    } elseif ($K !== null && $K > 0) {
        $hatalar[] = '«FM Kişi Sayısı» dolu ama «Toplam FM Saati» ve FM kova sütunları boş.';
    }

    $dagilim = []; $saatler = [];
    if ($mod !== 'yok' && !$hatalar) {
        $izinli = pdks_fis_fm_izinli_kodlar(is_array($fis['fm_tipi'] ?? null) ? $fis['fm_tipi'] : null, $secenek);
        $havuz = [];
        foreach ($izinli as $kod) if ($sayi[$kod]['tam'] > 0) $havuz[$kod] = $sayi[$kod]['tam'];
        $W = array_sum($havuz);
        if ($W < 1) {
            $adlar = implode('/', array_map('pdks_fis_tip_adi', $izinli));
            $hatalar[] = "FM için izinli tiplerde ($adlar) Tam kişi yok — «FM Tipi» sütununu kontrol edin.";
        } else {
            $nt = pdks_fis_fm_notr($tipler, array_keys($havuz));
            if ($mod === 'kova') {
                foreach ($kova as $k => $nk) for ($i = 0; $i < $nk; $i++) $saatler[] = $k;
                rsort($saatler, SORT_NUMERIC);
                if (count($saatler) > $W) $hatalar[] = 'FM\'ye giren kişi sayısı (' . count($saatler) . ') Tam kişi sayısını (' . $W . ') aşıyor.';
                elseif ($nt['notr'] === false) $hatalar[] = 'FM fiyatları tipler arasında farklı (' . $nt['neden'] . '): «FM Tipi» sütununda tek tip seçin.';
                elseif ($nt['notr'] === null) $uyarilar[] = 'FM fiyat tanımı eksik/belirsiz; tipler arası dağılım tutarı etkileyebilir (' . $nt['neden'] . ')';
            } else {
                if ($nt['notr'] !== true) {
                    $hatalar[] = 'Toplam FM dağıtımı yapılamaz: ' . $nt['neden'] . ' FM kova sütunlarını doldurun.';
                } elseif ($nt['mod'] === 'fixed' && ($K === null || $K < 1)) {
                    $hatalar[] = 'Sabit tutarlı (kişi başı) FM fiyatında «FM Kişi Sayısı» zorunludur — kişi sayısı ödemeyi değiştirir.';
                } else {
                    $kmax = 15;
                    foreach (array_keys($havuz) as $kod) {
                        $fb = (int)$tipler[$kod]['fm_bas_dk'];
                        $kmax = min($kmax, intdiv(1440 - $fb, 60));
                        if (($tipler[$kod]['cift_dk'] ?? null) !== null) $kmax = min($kmax, intdiv((int)$tipler[$kod]['cift_dk'] - $fb - 1, 60));
                    }
                    $d = pdks_fis_fm_toplam_dagit((int)$H, $K, PDKS_FIS_FM_KISI_UST_SAAT, $kmax, $W);
                    if (!$d['ok']) $hatalar[] = 'Toplam FM dağıtımı: ' . $d['hata'];
                    else $saatler = $d['saatler'];
                }
            }
            if (!$hatalar && $saatler) {
                $dd = pdks_fis_fm_tip_dagit($saatler, $havuz);
                $dagilim = $dd['dagilim'];
                foreach ($dagilim as $kod => $sk) {
                    foreach ($sk as $saat => $nKisi) {
                        $ct = $tipler[$kod]['cift_dk'] ?? null;
                        if ($ct !== null && (int)$tipler[$kod]['fm_bas_dk'] + 60 * (int)$saat >= (int)$ct) {
                            $uyarilar[] = 'Çift yevmiye eşiğine girer: ' . ($tipler[$kod]['ad'] ?? $kod) . ' · FM ' . $saat . ' sa (' . $nKisi . ' kişi) — bu kişiler çift yevmiye sayılabilir.';
                        }
                    }
                }
                $kisi = count($saatler); $topS = array_sum($saatler);
                $parcalar = [];
                $say2 = array_count_values($saatler); krsort($say2, SORT_NUMERIC);
                foreach ($say2 as $saat => $nKisi) $parcalar[] = $nKisi . '×' . $saat . ' sa';
                $fm = ['mod' => $mod, 'saatler' => $saatler, 'tip_dagilim' => $dagilim, 'toplam_saat' => $topS, 'kisi' => $kisi, 'notr' => $nt['notr'],
                       'aciklama' => $topS . ' sa → ' . $kisi . ' kişi: ' . implode(' + ', $parcalar)];
            }
        }
    }
    if ($hatalar) return $sonuc();

    // 3) gruplar (sıra sabit)
    foreach (pdks_fis_tip_kodlari() as $kod) {
        $t = $tipler[$kod] ?? null;
        if (!$t) continue;
        $fmT = array_sum($dagilim[$kod] ?? []);
        $tamSaf = $sayi[$kod]['tam'] - $fmT;
        if ($tamSaf < 0) { $hatalar[] = 'İç tutarsızlık: ' . $kod . ' FM kişisi Tam kişiyi aşıyor.'; continue; }
        $mk = static fn(string $profil, int $fmSaat, int $adet, int $sure, int $yevmiye = 0) => ['kod' => $kod, 'tip_id' => (int)$t['id'], 'tip_ad' => (string)$t['ad'],
            'profil' => $profil, 'fm_saat' => $fmSaat, 'adet' => $adet, 'sure_dk' => $sure, 'yevmiye' => $yevmiye];
        if ($tamSaf > 0) $gruplar[] = $mk('tam', 0, $tamSaf, (int)$t['tam_dk']);
        $sk = $dagilim[$kod] ?? []; ksort($sk, SORT_NUMERIC);
        foreach ($sk as $saat => $nKisi) $gruplar[] = $mk('fm', (int)$saat, (int)$nKisi, (int)$t['fm_bas_dk'] + 60 * (int)$saat);
        if ($sayi[$kod]['yarim'] > 0) $gruplar[] = $mk('yarim', 0, $sayi[$kod]['yarim'], pdks_fis_yarim_dk((int)$t['tam_dk']));
        // v463: yevmiyeli Rampacı grupları (yevmiye azalan). Süre = Tam süresi (ödemeyi ETKİLEMEZ — sınıflandırıcı yevmiyeyi ezer).
        if ($sayi[$kod]['kisi'] > 0) {
            $dR = pdks_fis_rampaci_dagit((int)$sayi[$kod]['kisi'], (int)$sayi[$kod]['yevmiye']);
            foreach ($dR['gruplar'] as $yg) $gruplar[] = $mk('yevmiye', 0, (int)$yg['adet'], (int)$t['tam_dk'], (int)$yg['yevmiye']);
        }
    }
    return $sonuc();
}

/**
 * Plana her grup için entry_clock / exit_date / exit_clock ekler (giriş + sure_dk; gece taşması ertesi gün).
 * Geçersiz giriş saati ya da 24 saati aşan süre plan hatasıdır.
 */
function pdks_fis_zamanla(array $plan, string $tarih, string $giris): array
{
    $gh = null; $g = pdks_fis_saat($giris, $gh);
    $t0 = $g !== null ? DateTimeImmutable::createFromFormat('!Y-m-d H:i', $tarih . ' ' . $g) : false;
    if ($g === null || !$t0) {
        $plan['ok'] = false;
        $plan['hatalar'][] = 'Geçersiz giriş saati ya da tarih.';
        return $plan;
    }
    foreach ($plan['gruplar'] as &$gr) {
        $c = $t0->modify('+' . (int)$gr['sure_dk'] . ' minutes');
        $gr['entry_clock'] = $g; $gr['exit_date'] = $c->format('Y-m-d'); $gr['exit_clock'] = $c->format('H:i');
        if ((int)$gr['sure_dk'] > 1440) {
            $plan['ok'] = false;
            $plan['hatalar'][] = pdks_fis_grup_etiketi($gr) . ': süre 24 saati aşıyor (' . intdiv((int)$gr['sure_dk'], 60) . ' sa ' . ((int)$gr['sure_dk'] % 60) . ' dk).';
        }
    }
    unset($gr);
    return $plan;
}

// =========================================================
// B. DOSYA DOĞRULAMA + OKUMA
// =========================================================

/**
 * Yüklenen dosyayı PhpSpreadsheet'e GİRMEDEN doğrular (siparis_dosya_dogrula örüntüsü; kopya değil, aynı denetimler):
 * UPLOAD_ERR eşleme · yükleme denetimi (varsayılan is_uploaded_file) · boyut 1..2 MB · uzantı YALNIZ .xlsx · PK imzası ·
 * finfo MIME · zip: ≤100 parça, ".." / mutlak yol yok, [Content_Types].xml + xl/workbook.xml var, makro/dış bağlantı/
 * gömülü nesne/ActiveX RED, parça ≤20 MB, toplam ≤50 MB, sıkıştırma oranı ≤200 (zip bombası). Dosya diske KALICI yazılmaz
 * (tmp_name'den okunur); yalnız sha256 audit'e girer.
 * @param callable|null $yuklemeDenetimi tmp yolunu alır, gerçek HTTP yüklemesi mi? (testler `fn() => true` verir)
 * @return array{ok:bool, hata?:string, yol?:string, sha256?:string, bayt?:int}
 */
function pdks_fis_dosya_dogrula(array $dosya, ?callable $yuklemeDenetimi = null): array
{
    $err = (int)($dosya['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        $m = match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Dosya çok büyük (en çok ' . (int)(PDKS_FIS_MAX_BAYT / 1048576) . ' MB).',
            UPLOAD_ERR_PARTIAL => 'Dosya yarım yüklendi — yeniden deneyin.',
            UPLOAD_ERR_NO_FILE => 'Dosya seçilmedi.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Sunucu dosyayı geçici olarak kaydedemedi.',
            UPLOAD_ERR_EXTENSION => 'Dosya sunucu tarafından engellendi.',
            default => 'Dosya yüklenemedi.',
        };
        return ['ok' => false, 'hata' => $m];
    }
    $tmp = (string)($dosya['tmp_name'] ?? '');
    $denetim = $yuklemeDenetimi ?? 'is_uploaded_file';
    if ($tmp === '' || !is_file($tmp) || !$denetim($tmp)) return ['ok' => false, 'hata' => 'Dosya yükleme isteğiyle gelmedi ya da okunamadı — yeniden yükleyin.'];
    $bayt = (int)@filesize($tmp);
    if ($bayt < 1) return ['ok' => false, 'hata' => 'Dosya boş.'];
    if ($bayt > PDKS_FIS_MAX_BAYT) return ['ok' => false, 'hata' => 'Dosya çok büyük (en çok ' . (int)(PDKS_FIS_MAX_BAYT / 1048576) . ' MB).'];
    $ext = strtolower(pathinfo((string)($dosya['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext !== 'xlsx') return ['ok' => false, 'hata' => 'Yalnız .xlsx kabul edilir (.xls/.xlsm/.csv değil). Excel\'de Farklı Kaydet › Excel Çalışma Kitabı (.xlsx) seçin.'];
    $bas = (string)@file_get_contents($tmp, false, null, 0, 4);
    if (strncmp($bas, "PK\x03\x04", 4) !== 0 || !class_exists('ZipArchive')) return ['ok' => false, 'hata' => 'Geçerli bir Excel (xlsx) dosyası değil.'];
    if (class_exists('finfo')) {
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream', 'application/x-zip-compressed'], true)) {
            return ['ok' => false, 'hata' => 'Dosya içeriği Excel (xlsx) ile uyuşmuyor.'];
        }
    }
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::RDONLY) !== true) return ['ok' => false, 'hata' => 'Excel dosyası açılamadı (bozuk olabilir).'];
    $sorun = null;
    if ($z->numFiles > 100) $sorun = 'Excel dosyası beklenmedik sayıda parça içeriyor.';
    else {
        $toplam = 0;
        for ($i = 0; $i < $z->numFiles && $sorun === null; $i++) {
            $st = $z->statIndex($i);
            if ($st === false) { $sorun = 'Excel dosyası okunamadı (bozuk olabilir).'; break; }
            $ad = (string)$st['name'];
            $kucuk = strtolower($ad);
            if (str_contains($ad, '..') || str_starts_with($ad, '/') || str_contains($ad, '\\')) { $sorun = 'Excel dosyası geçersiz parça yolu içeriyor.'; break; }
            if ($kucuk === 'xl/vbaproject.bin' || str_starts_with($kucuk, 'xl/externallinks/') || str_starts_with($kucuk, 'xl/embeddings/') || str_starts_with($kucuk, 'xl/activex/')) {
                $sorun = 'Makro, dış bağlantı ya da gömülü nesne içeren dosya kabul edilmez — değerleri yapıştırıp temiz bir .xlsx olarak kaydedin.'; break;
            }
            $boy = (int)$st['size']; $sik = (int)$st['comp_size'];
            if ($boy > 20 * 1048576) { $sorun = 'Excel dosyasındaki bir parça çok büyük.'; break; }
            if ($sik > 0 && $boy / $sik > 200 && $boy > 1048576) { $sorun = 'Excel dosyası olağandışı sıkıştırılmış (zip bombası şüphesi).'; break; }
            $toplam += $boy;
        }
        if ($sorun === null && $toplam > 50 * 1048576) $sorun = 'Excel dosyası açıldığında çok büyük.';
        if ($sorun === null && ($z->locateName('[Content_Types].xml') === false || $z->locateName('xl/workbook.xml') === false)) $sorun = 'Geçerli bir Excel (xlsx) dosyası değil.';
    }
    $z->close();
    if ($sorun !== null) return ['ok' => false, 'hata' => $sorun];
    return ['ok' => true, 'yol' => $tmp, 'sha256' => (string)hash_file('sha256', $tmp), 'bayt' => $bayt];
}

/**
 * "Fişler" sayfasını güvenle okur: ReadDataOnly, yalnız bu sayfa, satır/sütun okuma filtresi, formül HESAPLANMAZ
 * (getCalculatedValue ASLA çağrılmaz). Başlıkları ada göre (TR-katlı, takma adlarla) eşler — sıra bağımsız.
 * Hücre: anahtar → ['v' => ham değer, 't' => s|n|b|e|x|f|fc]; f = değeri olmayan formül, fc = önbellekli formül.
 * @return array{ok:bool, hata?:string, uyarilar:string[], satirlar:list<array{satir:int,hucreler:array<string,array{v:mixed,t:string}>}>, bilinmeyen:string[]}
 */
function pdks_fis_oku(string $yol): array
{
    $son = ['ok' => false, 'uyarilar' => [], 'satirlar' => [], 'bilinmeyen' => []];
    xlsx_motor_yukle();
    $lim = ini_get('memory_limit');
    if ($lim !== false && $lim !== '-1' && xlsx_bayt((string)$lim) < 256 * 1048576) @ini_set('memory_limit', '256M');
    @set_time_limit(60);
    $ss = null;
    try {
        $r = IOFactory::createReader('Xlsx');
        $r->setReadDataOnly(true);
        $r->setReadEmptyCells(false);
        $ad = null;
        foreach ($r->listWorksheetNames($yol) as $sn) if (pdks_fis_fold((string)$sn) === pdks_fis_fold(PDKS_FIS_SAYFA)) { $ad = (string)$sn; break; }
        if ($ad === null) return ['hata' => '«' . PDKS_FIS_SAYFA . '» sayfası bulunamadı — şablonu indirip aynı sayfayı doldurun.'] + $son;
        $r->setLoadSheetsOnly([$ad]);
        $enSatir = 5 + PDKS_FIS_MAX_FIS + 2;     // başlık araması (5) + fiş + 1 taşma tespiti + başlık
        $r->setReadFilter(new class($enSatir) implements IReadFilter {
            public function __construct(private int $enSatir) {}
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->enSatir && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= 30;
            }
        });
        $ss = $r->load($yol);
        $ws = $ss->getSheetByName($ad) ?? $ss->getActiveSheet();
        $hucre = [];   // [satır][sütun idx] = [v, t]
        foreach ($ws->getCoordinates() as $koor) {
            $c = $ws->getCell($koor);
            [$sutunHarf, $satir] = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($koor);
            $sutun = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sutunHarf);
            $tip = $c->getDataType();
            if ($tip === DataType::TYPE_FORMULA) {
                $onbellek = $c->getOldCalculatedValue();
                $hucre[(int)$satir][$sutun] = ($onbellek !== null && $onbellek !== '' && is_scalar($onbellek)) ? [$onbellek, 'fc'] : [null, 'f'];
                continue;
            }
            $v = $c->getValue();
            if (is_object($v)) $v = method_exists($v, 'getPlainText') ? $v->getPlainText() : (string)$v;
            if ($tip === DataType::TYPE_ERROR) { $hucre[(int)$satir][$sutun] = [null, 'x']; continue; }
            if ($v === null || $v === '') { continue; }
            $hucre[(int)$satir][$sutun] = [$v, is_bool($v) ? 'b' : (is_int($v) || is_float($v) ? 'n' : 's')];
        }
        ksort($hucre);
        // Başlık satırı: ilk 5 satırda Fiş No ve Tarih başlıkları
        $eslesme = [];   // katlanmış başlık → anahtar
        foreach (pdks_fis_sutunlar() as $c) {
            $eslesme[pdks_fis_fold($c['baslik'])] = $c['anahtar'];
            foreach ($c['takma'] as $t) $eslesme[pdks_fis_fold($t)] = $c['anahtar'];
        }
        foreach (pdks_fis_eski_sutunlar() as $f => $e) $eslesme[$f] ??= $e['anahtar'];   // v463: eski Rampacı sütunları tanınır (dolu gelirse normalize HATA verir)
        $baslikSatir = null; $harita = [];
        for ($sr = 1; $sr <= 5; $sr++) {
            $bulunan = [];
            foreach ($hucre[$sr] ?? [] as $sutun => [$v, $t]) {
                $f = is_string($v) ? pdks_fis_fold($v) : '';
                if ($f !== '' && isset($eslesme[$f])) $bulunan[$eslesme[$f]] = true;
            }
            if (isset($bulunan['fis_no'], $bulunan['tarih'])) { $baslikSatir = $sr; break; }
        }
        if ($baslikSatir === null) return ['hata' => 'Başlık satırı bulunamadı (ilk 5 satırda «Fiş No» ve «Tarih» sütun başlıkları olmalı).'] + $son;
        $uyarilar = []; $bilinmeyen = []; $gorulen = [];
        foreach ($hucre[$baslikSatir] as $sutun => [$v, $t]) {
            $metin = pdks_fis_metin_duz($v, 80);
            if ($metin === '') continue;
            $a = $eslesme[pdks_fis_fold($metin)] ?? null;
            if ($a === null) { $bilinmeyen[] = $metin; $uyarilar[] = 'Tanınmayan sütun yok sayıldı: «' . $metin . '».'; continue; }
            if (isset($gorulen[$a])) return ['hata' => '«' . pdks_fis_sutun_baslik($a) . '» başlığı iki kez var — sütunları tekilleştirin.'] + $son;
            $gorulen[$a] = true; $harita[$sutun] = $a;
        }
        $satirlar = [];
        foreach ($hucre as $sr => $sutunlar) {
            if ($sr <= $baslikSatir) continue;
            $hu = []; $dolu = false;
            foreach ($harita as $sutun => $a) {
                if (!isset($sutunlar[$sutun])) continue;
                [$v, $t] = $sutunlar[$sutun];
                if (is_string($v) && trim($v) === '' && $t === 's') continue;
                $hu[$a] = ['v' => $v, 't' => $t]; $dolu = true;
            }
            if ($dolu) $satirlar[] = ['satir' => (int)$sr, 'hucreler' => $hu];
        }
        return ['ok' => true, 'uyarilar' => $uyarilar, 'satirlar' => $satirlar, 'bilinmeyen' => $bilinmeyen];
    } catch (Throwable $e) {
        error_log('[pdks_fis_oku] ' . $e->getMessage());
        return ['hata' => 'Dosya okunamadı: bozuk ya da desteklenmeyen Excel dosyası.'] + $son;
    } finally {
        if ($ss instanceof Spreadsheet) $ss->disconnectWorksheets();
    }
}

// =========================================================
// H. OCR KOMUTU + ŞABLON ÜRETİMİ
// =========================================================

/**
 * Kullanıcının fotoğraflarla birlikte dış yapay zekâya verdiği komut metni (TEK yer: Açıklama sayfası ve
 * yükleme sayfasındaki kutu bunu kullanır). "YORUM KURALLARI" bölümü sahibin cevaplarına göre güncellenecek
 * TEK yerdir. v456: «A+B» yalnız Erkek Tam'da (A Erkek + B Şeritçi), «N,5» Tam sütunlarında (N Tam + 1 Yarım); eski «12+1 = 12 Tam + 1 Yarım»
 * kuralı İPTAL. «N kişi : M yarım» yorumsuz kalır (Kontrol Notu). Kod mantığı bundan bağımsızdır (pdks_fis_say_parca).
 * v463: Rampacı «N kişi M yevmiye» → «Rampacı Kişi» + «Rampacı Yevmiye» (madde B; dağıtım pdks_fis_rampaci_dagit).
 */
function pdks_fis_ocr_komutu(): string
{
    return <<<'KOMUT_SONU'
GÖREV: Ekteki fotoğraflarda kâğıt "İŞLETME İŞÇİ FİŞİ" ya da "İŞÇİ FİŞİ" belgeleri var (her biri ayrı bir fiş; fiş türleri için F maddesine bak; bir fotoğrafta birden çok fiş olabilir, aynı fiş iki fotoğrafta da çıkabilir). Sana verdiğim "Fis_Excel_Sablonu" dosyasının "Fişler" sayfasını doldur ve DOLU XLSX DOSYASINI indirilebilir olarak ver. Dosya üretemiyorsan, ilk satırı şablon başlıklarıyla BİREBİR aynı olan, TAB ile ayrılmış bir tablo ver.

BİÇİM KURALLARI
1. Her fiş = "Fişler" sayfasında TEK satır. 1. satırdaki başlıkları değiştirme; sütun ekleme, silme, sıra değiştirme yapma; başka sayfaya dokunma. Aynı fiş iki fotoğraftaysa tek satır yaz ve Kontrol Notu'na "iki fotoğraf" yaz.
2. HİÇBİR ŞEY UYDURMA. Okuyamadığın ya da emin olmadığın hücreyi BOŞ bırak ve "Kontrol Notu" sütununa neyin neden belirsiz olduğunu yaz (örn. "Erkek: 12 mi 17 mi okunamadı"). Üstü çizilmiş, silinmiş ya da ikinci kalemle düzeltilmiş yazı varsa onu da Kontrol Notu'na yaz.
3. "Fiş No": METİN olarak yaz, baştaki sıfırları koru (5 ya da 6 hane olabilir: 01410, 000555). Sayıya çevirme.
4. "Tarih": GG.AA.YYYY biçiminde. Fişte yılın "202" kısmı matbudur, son rakam elle yazılır ("202.6" = 2026) — bu normaldir. Gün, ay ya da yılın son rakamı okunaksızsa Tarih'i BOŞ bırak ve Kontrol Notu'na yaz; bugünden SONRAKİ bir tarih okursan da Kontrol Notu'na yaz.
5. Şablonda Depo ve Çavuş sütunu YOKTUR (yükleme ekranında seçilir); bu bilgileri Excel'e yazma. Fişteki "İşletme Adı" / "Adı Soyadı" alanı Excel'e yazılmaz (yalnız Ham Metin'e girebilir). Her dosyada yalnız TEK çavuşun fişleri olduğunu varsay; fotoğraflarda başka bir çavuşun fişi çıkarsa o satırın Kontrol Notu'na "farklı çavuş: <fişteki Çavuş Adı Soyadı>" yaz.
6. Sayı sütunlarına (Kadın/Erkek/Şeritçi Tam-Yarım, Rampacı Kişi/Yevmiye, FM..., Servis...) yalnız TAM SAYI yaz. "kişi" gibi sözcük ya da formül KULLANMA. TEK İSTİSNA: "Kadın Tam", "Erkek Tam" ve "Şeritçi Tam" hücreleri aşağıdaki YORUM KURALLARI'ndaki A maddesine göre "A+B" ya da "N,5" biçiminde olabilir. Sıfır ise boş bırakabilirsin.
7. Hiçbir hücrede formül kullanma; yalnız değer yaz.
8. "Ham Metin": fişin TAMAMINI tara; alanları AYNEN ve etiketleriyle yaz. Kâğıdın alanlarının altına/dışına yazılmış satırlar da (örn. "3 küçük servis", "1 küçük mesai", "Rampa 6 erkek") etiketli/aynen girsin. Örnek: Bayan: 8 | Erkek: 12 + 1 | Toplam Mesai: 5 kişi 2 saat | Servis: 1 küçük | Palet: Rampa
9. "Palet / Not": "İşlenen Palet Adedi" alanındaki yazıyı aynen yaz ("Rampa", "Döküme araba" gibi).
10. "Giriş Saati" ve "Revizyon": fişte yoksa BOŞ bırak.

YORUM KURALLARI
A. Bayan sayısı -> "Kadın Tam". Erkek sayısı -> "Erkek Tam". İSTİSNALAR (başka hiçbir "+" ya da ondalığı yorumlama):
   (1) Erkek alanında "A + B" ya da "+ B" yazıyorsa "Erkek Tam" hücresine OLDUĞU GİBİ yaz ("12+1" / "+2"; hücreyi kendin bölme, B'yi "Yarım" sütununa YAZMA) — sistem A'yı Erkek, B'yi Şeritçi sayar. Fişte Şeritçi için AYRI bir sayı yazıyorsa onu "Şeritçi Tam"a yaz (aynı fişte "Erkek Tam"daki "+B" ile "Şeritçi Tam"ı birlikte doldurma; çift sayılır).
   (2) Bayan ya da Erkek alanında ondalık ".5" varsa (örn. "33,5") hücreye OLDUĞU GİBİ yaz — sistem 33 Tam + 1 Yarım sayar. Aynı kişiyi ayrıca "Yarım" sütununa yazma.
   (3) "+" YALNIZ Erkek alanında kabul edilir. Bayan alanında "+" ya da ".5" dışında bir ondalık (ya da Erkek'te ".5" dışında ondalık) varsa HÜCREYİ BOŞ BIRAK, Ham Metin'e aynen yaz ve Kontrol Notu'na yaz.
   "Yarım" sütunlarını yalnız fişte AÇIKÇA "yarım" yazıyorsa doldur.
B. Rampacı: fişte "N kişi M yevmiye" (örn. "3 kişi 5 yevmiye") yazıyorsa "Rampacı Kişi" = N ve "Rampacı Yevmiye" = M yaz (ikisi de TAM SAYI; yevmiye kişi sayısından az olamaz). Sistem yevmiyeyi kişilere kendisi böler (3 kişi 5 yevmiye -> 2 kişi 2 + 1 kişi 1 yevmiye) ve ödemeyi yevmiye x Rampacı günlük ücreti olarak hesaplar; sen bölme yapma. Fişte Rampacı kişi sayısı var ama yevmiye adedi yazmıyorsa (örn. "Rampa 6 erkek") kişi başı 1 yevmiye say: "Rampacı Kişi" = 6 ve "Rampacı Yevmiye" = 6 yaz, Kontrol Notu'na "Rampacı yevmiye yazmıyor, kişi başı 1 varsayıldı" yaz. Fişte hiç Rampacı yoksa iki sütun da boş. Eski "Rampacı Tam / Rampacı Yarım" sütunları artık YOKTUR. Rampacılar Erkek sayısına DAHİL DEĞİLDİR, ayrı gelir ve ayrı hesaplanır: "Rampa N erkek" yazısındaki N kişiyi "Erkek Tam"a EKLEME ve Erkek sayısından DÜŞME. Rampacı yevmiyelidir, fazla mesai (FM) yapmaz.
C. "Toplam Mesai" (fazla mesai) alanı:
   - "Toplam Mesai" birden çok parça olabilir: "11 kişi 2 saat / 2 kişi 3 saat" -> "FM 2 Sa (Kişi)"=11 ve "FM 3 Sa (Kişi)"=2 (her parça kendi saat kovasına; aynı saat iki kez geçerse topla ve Kontrol Notu'na yaz).
   - Yalnız toplam saat varsa ("25 saat mesai tır çıktı") -> "Toplam FM Saati" = 25 ve FM kova sütunlarını (FM 1..6 Sa) BOŞ bırak. Fazla mesai ücretleri sabit olduğundan sistem saati kişilere kendisi dağıtır. Fişte fazla mesai yapan kişi sayısı da yazıyorsa "FM Kişi Sayısı"na yaz; yazmıyorsa boş bırak ve Kontrol Notu'na "FM kişi sayısı yok" yaz.
   - Fazla mesaiyi yalnız Şeritçiler yapıyorsa "FM Tipi" = Şeritçi (Erkek ve Şeritçi birlikte yapıyorsa "Erkek+Şeritçi"); aksi hâlde "FM Tipi"ni boş bırak (geçerli değerler: Tümü, Kadın, Erkek, Şeritçi, Erkek+Şeritçi).
   - "N kişi X saat" ise (örn. "5 kişi 2 saat") -> "FM X Sa (Kişi)" sütununa N.
   - "3 kişi : 1 yarım", "2 kişi : 2 yarım" gibi anlamı belirsiz yazımlarda HİÇBİR FM/Yarım sütununu doldurma; ham metne aynen yaz ve Kontrol Notu'na "Toplam Mesai yorumlanamadı" yaz.
   - Fişte fazla mesai yoksa FM sütunları boş.
D. "Servis": "1 küçük" -> Servis Küçük = 1; "2 büyük" -> Servis Büyük = 2. Küçük/Büyük yalnız "servis", "küçük", "büyük" sözcüğü içeren yazıdan çıkar. "Küçük/büyük" sözcüğü Servis satırı dışında (palet satırı, alt not) geçiyorsa servis say ama Kontrol Notu'na yaz ("1 Büyük palet satırında"). "1 küçük mesai" / "1 büyük mesai" yazımı servistir ("mesai" yanlış yazılmıştır): Servis Küçük / Büyük say ve Kontrol Notu'na yaz. Aynı türden birden çok yazı varsa topla ("3 küçük servis" + "1 küçük mesai" -> Servis Küçük = 4).
E. FM için iki yöntemden YALNIZ BİRİNİ kullan: "FM n Sa (Kişi)" kovaları ya da "Toplam FM Saati". Aynı bilgiyi ikisine birden yazma.

F. İki fiş türü: (1) "İŞLETME İŞÇİ FİŞİ" — alanlar: İşletme Adı, Çavuş Adı Soyadı, Bayan, Erkek, Toplam Mesai, Servis, İşlenen Palet Adedi. (2) "İŞÇİ FİŞİ" — alanlar: Adı Soyadı (= işletme, çavuş DEĞİL), Çalıştığı Firma, Toplam İşçilik, Toplam Mesai, Çavuş Adı Soyadı. Çavuş = HER ZAMAN "Çavuş Adı Soyadı" satırı. İkinci türde Bayan/Erkek ayrı alan yoktur: "Toplam İşçilik: 11 kişi 7 bayan 4 erkek" -> Kadın Tam 7, Erkek Tam 4 (yalnız toplam tutarlıysa; tutmuyorsa ikisini de boş bırak ve Kontrol Notu'na yaz).
G. Yanlış satıra yazılan: "Servis" ya da "İşlenen Palet Adedi" satırında "N kişi M saat" yazıyorsa (örn. "Servis: 40 kişi 1 saat"): bu fazla mesaidir ("mesai" sözcüğü yazmasa da; yanlış satıra yazılmıştır) -> ilgili FM kovasına yaz ("40 kişi 1 saat" -> "FM 1 Sa (Kişi)" = 40) ve Kontrol Notu'na "<alan> satırındaki kişi/saat mesai sayıldı" yaz. Bu satırlardaki kişi/saat yazısını Servis sütunlarına YAZMA.

BİTİŞ: Kaç fiş okuduğunu ve kaç satıra Kontrol Notu yazdığını tek cümleyle bildir.
KOMUT_SONU;
}

/**
 * Şablon çalışma kitabı: Fişler (başlık + biçimli/doğrulamalı 150 satır) · Açıklama ·
 * Örnek. Tüm metin hücreleri setCellValueExplicit(TYPE_STRING) — formül YOK. Doğrulamalar yardımcıdır; asıl güvenlik
 * sunucu okumasındadır (doğrulama yapıştırmayla atlanabilir).
 */
function pdks_fis_sablon_uret(PDO $pdo): Spreadsheet
{
    xlsx_motor_yukle();
    $sut = pdks_fis_sutunlar();
    $son = PDKS_FIS_MAX_FIS + 1;
    $metin = static fn($ws, $hucre, $v) => $ws->setCellValueExplicit($hucre, (string)$v, DataType::TYPE_STRING);

    $ss = new Spreadsheet();
    $ws = $ss->getActiveSheet();
    $ws->setTitle(PDKS_FIS_SAYFA);
    $ws->getTabColor()->setARGB('FF1F4E78');

    // ---- başlık + biçimler ----
    $sonHarf = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($sut));
    foreach ($sut as $i => $c) {
        $harf = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        $metin($ws, $harf . '1', $c['baslik']);
        $ws->getColumnDimension($harf)->setWidth((float)$c['genislik']);
        $biçim = match ($c['tip']) { 'metin', 'liste' => '@', 'tarih' => 'dd.mm.yyyy', 'saat' => 'hh:mm', 'tam_yorum' => 'General', default => '0' };
        $ws->getStyle("{$harf}2:{$harf}{$son}")->getNumberFormat()->setFormatCode($biçim);
    }
    $ws->getStyle("A1:{$sonHarf}1")->applyFromArray([
        'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => XLSX_RENK_BLOK]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
    ]);
    $ws->getRowDimension(1)->setRowHeight(34);
    $ws->freezePane('B2');

    // ---- veri doğrulamaları ----
    $dvKur = function (string $harf, DataValidation $dv) use ($ws, $son): void { $ws->setDataValidation("{$harf}2:{$harf}{$son}", $dv); };
    foreach ($sut as $i => $c) {
        $harf = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        $dv = new DataValidation();
        if ($c['tip'] === 'tam' && $c['maks'] !== null) {
            $dv->setType(DataValidation::TYPE_WHOLE)->setOperator(DataValidation::OPERATOR_BETWEEN)->setFormula1('0')->setFormula2((string)$c['maks'])
               ->setAllowBlank(true)->setShowErrorMessage(true)->setErrorStyle(DataValidation::STYLE_STOP)
               ->setErrorTitle('Geçersiz sayı')->setError('0 ile ' . $c['maks'] . ' arasında bir tam sayı girin.');
            $dvKur($harf, $dv);
        } elseif ($c['anahtar'] === 'tarih') {
            $dv->setType(DataValidation::TYPE_DATE)->setOperator(DataValidation::OPERATOR_GREATERTHANOREQUAL)->setFormula1('43831')
               ->setAllowBlank(true)->setShowErrorMessage(true)->setErrorStyle(DataValidation::STYLE_STOP)
               ->setErrorTitle('Geçersiz tarih')->setError('01.01.2020 veya sonrası bir tarih girin (GG.AA.YYYY; bugünden önce olmalı).');
            $dvKur($harf, $dv);
        } elseif ($c['anahtar'] === 'fm_tipi') {
            $dv->setType(DataValidation::TYPE_LIST)->setFormula1('"' . implode(',', $c['liste']) . '"')
               ->setAllowBlank(true)->setShowDropDown(true)->setShowErrorMessage(true)->setErrorStyle(DataValidation::STYLE_STOP)
               ->setErrorTitle('FM Tipi')->setError('Listeden seçin: ' . implode(', ', $c['liste']) . '.');
            $dvKur($harf, $dv);
        } elseif (in_array($c['anahtar'], ['giris', 'fis_no'], true) || $c['tip'] === 'tam_yorum') {
            // tam_yorum («12+1», «33,5» metin olarak yazılabilsin): STOP doğrulama KONMAZ, yalnız bilgi balonu. Asıl güvenlik sunucu okumasıdır.
            $dv->setType(DataValidation::TYPE_NONE)->setShowInputMessage(true)->setPromptTitle($c['baslik'])->setPrompt($c['ipucu']);
            $dvKur($harf, $dv);
        }
    }

    // ---- Açıklama ----
    $ac = $ss->createSheet();
    $ac->setTitle('Açıklama');
    $ac->getTabColor()->setARGB('FFB45309');
    $ac->getColumnDimension('A')->setWidth(26); $ac->getColumnDimension('B')->setWidth(11); $ac->getColumnDimension('C')->setWidth(110);
    $ar = 1;
    $satirYaz = function (string $t, bool $kalin = false, ?float $yukseklik = null) use ($ac, &$ar, $metin): void {
        $metin($ac, "A$ar", $t);
        $ac->mergeCells("A$ar:C$ar");
        $ac->getStyle("A$ar")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        if ($kalin) $ac->getStyle("A$ar")->getFont()->setBold(true)->setSize(12);
        $ac->getRowDimension($ar)->setRowHeight($yukseklik ?? max(16.0, 15.0 * (int)ceil(mb_strlen($t, 'UTF-8') / 150) + 2));
        $ar++;
    };
    $satirYaz('Fiş Excel\'i — şablon açıklaması', true);
    $satirYaz('1) Fişlerin fotoğraflarını yapay zekâya verin (aşağıdaki KOMUT metniyle) ve bu dosyanın «Fişler» sayfasını doldurmasını isteyin.');
    $satirYaz('2) Dolu dosyayı Günlük Puantaj › «📥 Fiş Excel\'i Yükle» sayfasında yükleyin, önizlemeyi kontrol edin, ardından «Yaz» deyin.');
    $satirYaz('   Depo ve Çavuş bu dosyada YOKTUR: yükleme sayfasında seçilir. Bir dosyaya yalnız TEK çavuşun fişlerini yazın; başka çavuşun fişleri için ayrı dosya hazırlayıp o çavuşu seçerek yükleyin.');
    $satirYaz('3) Hata çıkan satırları Excel\'de düzeltip AYNI dosyayı yeniden yükleyin: yazılmış fişler «zaten yüklü» diye atlanır, çiftlenmez.');
    $ar++;
    $satirYaz('Sütunlar', true);
    foreach (['Başlık', 'Zorunlu', 'Ne yazılır'] as $i => $b) { $h = ['A', 'B', 'C'][$i] . $ar; $metin($ac, $h, $b); }
    $ac->getStyle("A$ar:C$ar")->getFont()->setBold(true);
    $ar++;
    foreach ($sut as $c) {
        $zorunlu = $c['zorunlu'] ? 'Evet' : 'Hayır';
        $metin($ac, "A$ar", $c['baslik']); $metin($ac, "B$ar", $zorunlu); $metin($ac, "C$ar", $c['ipucu']);
        $ac->getStyle("C$ar")->getAlignment()->setWrapText(true);
        $ar++;
    }
    $ar++;
    $satirYaz('Sistem ne yapar', true);
    foreach ([
        'Giriş saati boşsa 08:00 alınır. Tam gün çıkışı = giriş + çavuşun normal süresi (genelde 9 sa → 17:00). N saat fazla mesai = Tam çıkışından N saat sonra. Yarım gün = Tam süresinin yarısı (9 sa → 4 sa 30 dk).',
        'FM'.'\'ye giren kişiler Tam kişilerden sayılır: Erkek Tam 12, «FM 2 Sa (Kişi)» 5 → 7 kişi Tam, 5 kişi Tam + 2 saat fazla mesai. Yarım gün çalışanlara FM verilmez.',
        '«Erkek Tam» hücresine «12+1» yazılırsa 12 Erkek + 1 Şeritçi sayılır («+2» → 0 Erkek + 2 Şeritçi). «+» YALNIZ Erkek Tam\'da geçerlidir; Kadın, Rampacı ve Şeritçi alanında «+» hata verir (tahmin yapılmaz). Eski «12+1 = 12 Tam + 1 Yarım» kuralı KALKTI: fişte Erkek Yarım istiyorsanız «Erkek Yarım» sütununa yazın.',
        '«Kadın Tam», «Erkek Tam» ve «Şeritçi Tam» hücresinde ondalık «.5» yazılırsa (örn. «33,5») 33 Tam + 1 Yarım sayılır. Başka ondalık hata verir; aynı kişiyi hem «33,5» hem «Yarım» sütununa yazmayın (hata). «Erkek Tam»daki «+B» ile «Şeritçi Tam» birlikte doluysa da hata verilir (çift sayım).',
        'Şeritçi: «Şeritçi Tam» / «Şeritçi Yarım» sütunları ya da Erkek hücresindeki «A+B». Şeritçi, «FM Tipi» boş / «Tümü» iken fazla mesaiye GİRMEZ; fazla mesaiyi şeritçiler yapıyorsa «FM Tipi» = Şeritçi ya da Erkek+Şeritçi yazın. Fişte yalnız toplam fazla mesai saati varsa «Toplam FM Saati» sütununu kullanın (kova sütunları boş); FM fiyatı seçilen tipler arasında farklıysa toplam saat yolu kapalıdır.',
        'Rampacı: «Rampacı Kişi» (kaç kişi) ve «Rampacı Yevmiye» (toplam yevmiye adedi) birlikte doldurulur, fişte yevmiye adedi yoksa kişi başı 1 yevmiye yazılır («Rampa 6 erkek» → 6 kişi 6 yevmiye) ve Kontrol Notu\'na düşülür. Rampacılar Erkek sayısına dahil değildir. Yevmiye kişilere eşit bölünür, kalan +1: 3 kişi 3 yevmiye → 3 kişi 1 yevmiye · 3 kişi 5 yevmiye → 2 kişi 2 yevmiye + 1 kişi 1 yevmiye. Ödeme = toplam yevmiye × çavuşun Rampacı Tam günlük ücreti. Yevmiyeli Rampacı fazla mesaiye GİRMEZ. Eski «Rampacı Tam / Rampacı Yarım» sütunları kalktı: dolu gelirse hata verilir. Yevmiye alanı için bir kerelik kurulum gerekir (Şema Migrasyon › «Rampacı yevmiye alanı»); kurulmadıysa yevmiyeli Rampacı fişleri yazılmaz (diğerleri yazılır).',
        '«Toplam Mesai» birden çok parçaysa («11 kişi 2 saat / 2 kişi 3 saat») her parça kendi kovasına yazılır: FM 2 Sa = 11, FM 3 Sa = 2. Rampacı yevmiyelidir, FM yapmaz; «FM Tipi» geçerli değerleri: Tümü (Kadın+Erkek), Kadın, Erkek, Şeritçi, Erkek+Şeritçi.',
        'Fazla mesai iki biçimde girilir (YALNIZ BİRİNİ seçin): «FM n Sa (Kişi)» sütunları (o kadar saat yapan kişi sayısı) ya da «Toplam FM Saati» (+ isteğe bağlı «FM Kişi Sayısı»): sistem saatleri kişilere belirli bir kuralla (rastgele değil) dağıtır. FM fiyatları tipler arasında farklıysa toplam saat yolu KAPALIDIR (kova sütunlarını doldurun).',
        'Yarım gün kayıtları «Yarım» olarak yazılır (önizlemedeki onay kutusu ile). Fazla mesai önizlemedeki onay kutusuyla onaylı yazılır.',
        'Servis Büyük/Küçük adetleri mesaiye yazılır; mesaide daha önce girilmiş servis varsa yalnız eksik fark eklenir.',
        'Aynı Fiş No + Revizyon ikinci kez yazılmaz. Yazılmış fişi düzeltmek için: Mesai Detayı › Toplu İşlemler › Geri Al, sonra bu fişin Revizyon\'unu 1 artırıp yeniden yükleyin.',
        'Yalnız bugünden ÖNCEKİ günlerin fişleri yazılır; en çok ' . PDKS_FIS_MAX_FIS . ' fiş, en çok 2 MB, yalnız .xlsx. Mesaide aktif kayıt varsa fiş durur («Mevcut kayıtlara EK yaz» kutusuyla eklenebilir).',
        'Ham Metin ve Kontrol Notu yalnız önizlemede gösterilir; veritabanına yazılmaz.',
    ] as $kural) $satirYaz('• ' . $kural);
    $ar++;
    $satirYaz('Yapay zekâya verilecek KOMUT (metni hücreye tıklayıp formül çubuğundan ya da yükleme sayfasındaki «Kopyala» düğmesiyle alın):', true);
    $metin($ac, "A$ar", pdks_fis_ocr_komutu());
    $ac->mergeCells("A$ar:C$ar");
    $ac->getStyle("A$ar")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
    $ac->getRowDimension($ar)->setRowHeight(409);
    $ar += 2;
    $satirYaz('Şablon sürümü: ' . PDKS_FIS_SABLON_SURUMU);

    // ---- Örnek ----
    $ork = $ss->createSheet();
    $ork->setTitle('Örnek');
    $ork->getTabColor()->setARGB('FF7A8794');
    foreach ($sut as $i => $c) {
        $harf = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        $metin($ork, $harf . '1', $c['baslik']);
        $ork->getColumnDimension($harf)->setWidth((float)$c['genislik']);
    }
    $ork->getStyle("A1:{$sonHarf}1")->applyFromArray([
        'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => XLSX_RENK_BLOK]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
    ]);
    $ork->getRowDimension(1)->setRowHeight(34);
    $ornek = [
        // «12+1» METİN olarak yazılır (Erkek Tam'da A Erkek + B Şeritçi); «33,5» → 33 Tam + 1 Yarım
        ['fis_no' => 'ORNEK-1', 'tarih' => '01.10.2026', 'kadin_tam' => 8, 'erkek_tam' => '12+1',
         'fm2' => 5, 'fm_tipi' => 'Erkek', 'servis_kucuk' => 1, 'giris' => '08:00', 'not' => 'Rampa', 'ham' => 'Bayan 8 | Erkek 12 + 1 | Toplam Mesai: 5 kişi 2 saat | Servis: 1 küçük | Palet: Rampa'],
        ['fis_no' => 'ORNEK-2', 'tarih' => '01.10.2026', 'kadin_tam' => 8, 'erkek_tam' => 12, 'rampaci_kisi' => 3, 'rampaci_yevmiye' => 5, 'seritci_tam' => 3, 'seritci_yarim' => 1,
         'fm_toplam' => 25, 'fm_tipi' => 'Erkek', 'servis_buyuk' => 1, 'ham' => 'Bayan 8 | Erkek 12 | Rampacı 3 kişi 5 yevmiye | Şeritçi 3 + 1 yarım | Toplam Mesai: 25 saat mesai tır çıktı | Servis: 1 büyük', 'kontrol' => 'FM kişi sayısı yok'],
        ['fis_no' => 'ORNEK-3', 'tarih' => '01.10.2026', 'kadin_tam' => 5, 'giris' => '09:00'],
        ['fis_no' => 'ORNEK-4', 'tarih' => '01.10.2026', 'kadin_tam' => '33,5', 'erkek_tam' => 4, 'ham' => 'Bayan 33,5 | Erkek 4'],
    ];
    foreach ($ornek as $ri => $o) {
        $satir = 2 + $ri;
        foreach ($sut as $i => $c) {
            if (!array_key_exists($c['anahtar'], $o)) continue;
            $v = $o[$c['anahtar']];
            $h = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1) . $satir;
            if (is_int($v)) $ork->setCellValue($h, $v);
            else $metin($ork, $h, $v);
        }
    }
    $metin($ork, 'A7', 'Bu satırlar yalnız örnektir; «Fişler» sayfasına KOPYALAMAYIN (ORNEK- ile başlayan Fiş No reddedilir).');
    $ork->getStyle('A7')->getFont()->setItalic(true)->getColor()->setARGB(XLSX_RENK_SOLUK);

    $ss->setActiveSheetIndex(0);
    return $ss;
}

// =========================================================
// F. DB'Lİ DEĞERLENDİRME (YAN ETKİSİZ)
// =========================================================

/** Sayfa seçeneklerini normalize eder (bilinmeyen anahtar atılır; bool'lar bool). */
function pdks_fis_secenek(array $in): array
{
    $fmTip = (string)($in['fm_tip'] ?? 'tumu');
    if ($fmTip === 'erkek_rampaci') $fmTip = 'erkek';   // eski token değeri: Rampacı FM yapmaz
    if (!in_array($fmTip, ['tumu', 'kadin', 'erkek', 'seritci', 'erkek_seritci'], true)) $fmTip = 'tumu';
    return [
        'fm_tip' => $fmTip,
        'onay_yarim' => !empty($in['onay_yarim']),
        'onay_fm' => !empty($in['onay_fm']),
        'ek_yaz' => !empty($in['ek_yaz']),
        // v464: mevcut FİŞ kaynaklı kayıtların ÜSTÜNE YAZ (eski kayıtlar iptal edilir, silinmez) + zorunlu gerekçe.
        'ustune_yaz' => !empty($in['ustune_yaz']),
        'ustune_gerekce' => tr_buyuk(pdks_fis_metin_duz($in['ustune_gerekce'] ?? '', PDKS_FIS_USTUNE_GEREKCE_MAX)),
    ];
}

/**
 * Çavuşun o gün için her destekli tipin eşikleri + FM fiyat bilgisi — HEPSİ sınıflandırıcıdan (sentetik prob
 * satırı; kopya mantık YOK). Dönüş pdks_fis_plan()'ın $baglam'ıdır.
 */
function pdks_fis_baglam(PDO $pdo, int $foremanId, string $tarih, int $normalDk, string $fmTipSecenegi): array
{
    $tipler = [];
    $saatHazir = pdks_faz8b_saat_kolonlari_hazir($pdo);
    foreach (pdks_gunluk_desteklenen_tip_listele($pdo) as $t) {
        $kod = (string)$t['code'];
        if (!in_array($kod, pdks_fis_tip_kodlari(), true)) continue;
        $prob = ['entry_time' => $tarih . ' 08:00:00', 'exit_time' => $tarih . ' 08:01:00', 'worker_type_id_snapshot' => (int)$t['id'],
                 '_s_foreman_id' => $foremanId, '_s_work_date' => $tarih, 'normal_work_minutes_snapshot' => $normalDk];
        $r = pdks_faz8b_donemleri_siniflandir([$prob], $pdo)[0];
        $f = $r['faz8b'];
        $o = $r['_faz8b_oran'];
        // Saat kolonları kurulu değilse sınıflandırıcı fiyat dönemini SORGULAMAZ; FM nötrlüğü için yine de oku.
        if ($o === null && !$saatHazir) $o = pdks_hakedis_oran_gecerli($foremanId, (int)$t['id'], $tarih, $pdo);
        $tipler[$kod] = [
            'id' => (int)$t['id'], 'ad' => (string)$t['name'],
            'tam_dk' => (int)$f['tam_dk'], 'fm_bas_dk' => (int)$f['fm_bas_dk'],
            'cift_dk' => $f['cift_dk'] !== null ? (int)$f['cift_dk'] : null,
            'oran' => ['var' => $o !== null, 'fm_modu' => $o !== null ? trim((string)($o['overtime_mode'] ?? '')) : null,
                       'fm_birim' => $o !== null ? (string)($o['overtime_rate'] ?? '') : null, 'para' => $o !== null ? (string)($o['currency'] ?? '') : null],
        ];
    }
    return ['tipler' => $tipler, 'fm_tip_secenegi' => $fmTipSecenegi, 'yevmiye_hazir' => pdks_yevmiye_hazir($pdo)];
}

/** Mesai varsa onun donmuş normal süresi; yoksa çavuşun o gün geçerli normal süresi. */
function pdks_fis_normal_dk(PDO $pdo, int $foremanId, string $tarih, ?array $oturum): int
{
    $snap = (int)($oturum['normal_work_minutes_snapshot'] ?? 0);
    return $snap > 0 ? $snap : pdks_cavus_sure_dk($foremanId, $tarih, $pdo);
}

/**
 * Çavuş + gün + depo mesaisinin mevcut durumu (salt okunur): aktif (iptal edilmemiş) dönem sayısı, servis toplamları
 * (hepsi ve bu fişe etiketli), kesinleşmiş hakediş. Etiket karşılaştırması PHP'de (LIKE'sız).
 * @return array{oturum:?array, aktif_donem:int, servis_toplam:array, servis_fis:array, kesin:bool}
 */
function pdks_fis_mevcut(PDO $pdo, int $foremanId, string $tarih, string $depo, string $fisNo): array
{
    $sifir = array_fill_keys(array_keys(pdks_servis_turleri()), 0);
    $st = $pdo->prepare('SELECT * FROM daily_work_sessions WHERE foreman_id = ? AND work_date = ? AND depo = ?');
    $st->execute([$foremanId, $tarih, $depo]);
    $o = $st->fetch() ?: null;
    $r = ['oturum' => $o, 'aktif_donem' => 0, 'servis_toplam' => $sifir, 'servis_fis' => $sifir, 'kesin' => false];
    if (!$o) return $r;
    $sid = (int)$o['id'];
    $q = $pdo->prepare('SELECT COUNT(*) FROM daily_worker_work_periods p WHERE p.session_id = ? AND ' . pdks_gunluk_faz8j_etkin_kosul($pdo, 'p'));
    $q->execute([$sid]);
    $r['aktif_donem'] = (int)$q->fetchColumn();
    $r['servis_toplam'] = pdks_servis_toplamlar($sid, $pdo);
    $onek = PDKS_FIS_ETIKET . $fisNo . '] ';
    foreach (pdks_servis_listele($sid, $pdo) as $s) {
        if ((int)($s['is_voided'] ?? 0) === 1) continue;
        if (str_starts_with((string)($s['note'] ?? ''), $onek) && isset($r['servis_fis'][(string)$s['service_type']])) {
            $r['servis_fis'][(string)$s['service_type']] += (int)$s['quantity'];
        }
    }
    $r['kesin'] = pdks_faz8j_entitlement($pdo, $sid) === 'final';
    return $r;
}

/**
 * Fişin yazılma durumu (audit'ten): 'tamam' (fis_yukle izi), 'yarim' (işçi kayıtları yazıldı, tamamlanma izi yok),
 * 'yeni'. geri_alindi = ilgili toplu işlem Toplu Geri Al ile geri alınmış.
 * @return array{durum:string, session_id?:int, toplu_id?:string, geri_alindi?:bool}
 */
function pdks_fis_durum(PDO $pdo, string $istekId): array
{
    $kalip = '%"istek_id":"' . $istekId . '"%';
    $st = $pdo->prepare("SELECT record_id, new_values FROM audit_log WHERE action = 'fis_yukle' AND new_values LIKE ? ORDER BY id DESC LIMIT 1");
    $st->execute([$kalip]);
    $tamam = $st->fetch();
    $sonuc = ['durum' => 'yeni'];
    if ($tamam) {
        $nv = json_decode((string)$tamam['new_values'], true) ?: [];
        $sonuc = ['durum' => 'tamam', 'session_id' => (int)$tamam['record_id'], 'toplu_id' => (string)($nv['toplu_id'] ?? '')];
    } else {
        $st = $pdo->prepare("SELECT record_id, new_values FROM audit_log WHERE module = 'daily_work_sessions' AND action = 'puantaj_toplu_ekle' AND new_values LIKE ? ORDER BY id DESC LIMIT 1");
        $st->execute([$kalip]);
        $yarim = $st->fetch();
        if (!$yarim) return $sonuc;
        $nv = json_decode((string)$yarim['new_values'], true) ?: [];
        $sonuc = ['durum' => 'yarim', 'session_id' => (int)$yarim['record_id'], 'toplu_id' => (string)($nv['toplu_id'] ?? '')];
    }
    $sonuc['geri_alindi'] = false;
    if ($sonuc['toplu_id'] !== '' && $sonuc['session_id'] > 0) {
        foreach (pdks_faz8j_toplu_listele($sonuc['session_id'], $pdo) as $t) {
            if ($t['toplu_id'] === $sonuc['toplu_id']) { $sonuc['geri_alindi'] = (bool)$t['geri_alindi']; break; }
        }
    }
    return $sonuc;
}

/**
 * Bir grubun sınıflandırıcı çıktısı ($faz8b) beklenenle uyuşuyor mu? Hata metni ya da null.
 * tam → otomatik Tam ∧ FM 0 · fm k → otomatik Tam ∧ FM k · yarım → onay bekliyor (sınıf null).
 */
function pdks_fis_sinif_beklenti_hatasi(array $faz8b, array $grup): ?string
{
    $et = pdks_fis_grup_etiketi($grup);
    $sinif = $faz8b['otomatik_sinif'] ?? null; $fm = (int)($faz8b['fazla_mesai_saat'] ?? 0);
    // v463: yevmiyeli Rampacı grubu → sınıflandırıcı yevmiyeyi tanımalı (otomatik Tam, FM 0, yevmiye = grubun yevmiyesi).
    if ($grup['profil'] === 'yevmiye') {
        $yv = (int)($faz8b['yevmiye'] ?? 0);
        if ($yv !== (int)$grup['yevmiye'] || $sinif !== 'tam' || $fm !== 0) return "$et: sınıflandırıcı yevmiye " . (int)$grup['yevmiye'] . " beklerken yevmiye $yv / " . ($sinif ?? 'Bekliyor') . " / FM $fm buldu — Rampacı yevmiye alanı etkin değil ya da kurulmamış.";
        return null;
    }
    if ($grup['profil'] === 'tam' && ($sinif !== 'tam' || $fm !== 0)) return "$et: sınıflandırıcı otomatik Tam / FM 0 beklerken " . ($sinif ?? 'Bekliyor') . " / FM $fm buldu — çavuşun süre ve fiyat ayarlarını kontrol edin.";
    if ($grup['profil'] === 'fm' && ($sinif !== 'tam' || $fm !== (int)$grup['fm_saat'])) return "$et: sınıflandırıcı otomatik Tam / FM " . (int)$grup['fm_saat'] . " beklerken " . ($sinif ?? 'Bekliyor') . " / FM $fm buldu — çavuşun süre ve fiyat ayarlarını kontrol edin.";
    if ($grup['profil'] === 'yarim' && (empty($faz8b['sinif_onayi_gerekli']) || ($faz8b['etkin_sinif'] ?? null) !== null)) return "$et: yarım gün süresi Tam eşiğinin altında kalmıyor (sınıflandırıcı " . ($faz8b['etkin_sinif'] ?? $sinif ?? '?') . " buldu) — çavuşun süre ayarını kontrol edin.";
    return null;
}

/**
 * Zamanlanmış grupları sentetik dönem satırlarıyla sınıflandırıcıdan geçirir ("önizleme = yazma" sigortasının
 * önizleme yarısı; yazma yarısı gerçek satırlarla aynı kuralı pdks_fis_sinif_beklenti_hatasi ile uygular).
 */
function pdks_fis_siniflari_dogrula(PDO $pdo, int $foremanId, string $tarih, int $normalDk, array $zamanliGruplar, array $baglam): ?string
{
    $rows = [];
    foreach ($zamanliGruplar as $g) {
        $row = ['entry_time' => $tarih . ' ' . $g['entry_clock'] . ':00', 'exit_time' => $g['exit_date'] . ' ' . $g['exit_clock'] . ':00',
                'worker_type_id_snapshot' => (int)$g['tip_id'], '_s_foreman_id' => $foremanId, '_s_work_date' => $tarih, 'normal_work_minutes_snapshot' => $normalDk];
        if ((int)($g['yevmiye'] ?? 0) > 0) $row[PDKS_YEVMIYE_KOLON] = (int)$g['yevmiye'];   // v463
        $rows[] = $row;
    }
    if (!$rows) return null;
    $sin = pdks_faz8b_donemleri_siniflandir($rows, $pdo);
    foreach ($zamanliGruplar as $i => $g) {
        if ($h = pdks_fis_sinif_beklenti_hatasi($sin[$i]['faz8b'], $g)) return $h;
    }
    return null;
}

/** Servis hedefinden yazılacak farkı hesaplar (D1): EK kapalı → hedef − tüm servis; EK açık → hedef − bu fişe etiketli. */
function pdks_fis_servis_fark(array $hedef, array $mevcut, bool $ekYaz): array
{
    $yaz = ['buyuk' => 0, 'kucuk' => 0]; $uy = [];
    foreach (['buyuk' => 'BUYUK', 'kucuk' => 'KUCUK'] as $k => $tur) {
        $h = (int)($hedef[$k] ?? 0);
        if ($h <= 0) continue;
        $m = (int)($ekYaz ? ($mevcut['servis_fis'][$tur] ?? 0) : ($mevcut['servis_toplam'][$tur] ?? 0));
        $yaz[$k] = max(0, $h - $m);
        $ad = $k === 'buyuk' ? 'Büyük' : 'Küçük';
        if ($m > $h) $uy[] = "Mesaide fişten fazla $ad servis var ($m > $h); dokunulmadı.";
        elseif ($m > 0) $uy[] = "Mesaide zaten $m $ad servis var; yalnız fark ({$yaz[$k]}) eklenecek.";
    }
    return ['yazilacak' => $yaz, 'uyarilar' => $uy];
}

/**
 * toplu_onizle/toplu_ekle girdisi. `yazdiktan_sonra` yalnız yazma yolunda eklenir (pdks_fis_yaz_fis).
 * audit_ek'te `istek_id` ANAHTARI KULLANILMAZ (özet audit'te çekirdek zaten yazıyor).
 */
function pdks_fis_toplu_girdisi(array $fis, array $plan, array $secenek, string $istekId, string $dosyaSha): array
{
    $gruplar = [];
    foreach ($plan['gruplar'] as $g) {
        $gr = ['worker_type_id' => (int)$g['tip_id'], 'entry_clock' => $g['entry_clock'], 'exit_date' => $g['exit_date'], 'exit_clock' => $g['exit_clock'],
               'kartsiz_adet' => (int)$g['adet'], 'etiket' => pdks_fis_grup_etiketi($g)];
        if ($g['profil'] === 'yevmiye') $gr['yevmiye'] = (int)$g['yevmiye'];   // v463: opt-in iç alan (HTTP ucu GEÇİRMEZ)
        $gruplar[] = $gr;
    }
    return [
        'foreman_id' => (int)$fis['cavus']['id'], 'work_date' => (string)$fis['tarih'], 'depo' => (string)(function_exists('active_depot') ? active_depot() : ''),
        'reason' => 'Fiş girişi — Fiş No ' . $fis['fis_no'] . ' (Excel)', 'note' => pdks_fis_metin((string)($fis['not'] ?? ''), 500),
        'gruplar' => $gruplar, 'istek_id' => $istekId, 'coklu_grup' => true,
        // v560: Fiş Excel'in KENDİ onay seçenekleri var (onay_fm / onay_yarim; kapalıysa dönem bekliyor kalır) — genel
        // «kayıt anında otomatik onay» burada KAPALI (yoksa bu seçenekler yok sayılırdı).
        'oto_onay' => false,
        'audit_ek' => [
            'kaynak' => 'fis_excel', 'fis_no' => (string)$fis['fis_no'], 'fis_rev' => (int)$fis['rev'], 'dosya_sha256' => $dosyaSha,
            'plan_hash' => (string)$plan['hash'], 'fm_modu' => (string)$plan['fm']['mod'], 'ek_yaz' => !empty($secenek['ek_yaz']),
            'onaylar' => ['fm' => !empty($secenek['onay_fm']), 'yarim' => !empty($secenek['onay_yarim'])],
        ],
    ];
}

/**
 * Tek fişin önizleme modeli — YAN ETKİSİZ (yazma/oturum açma/audit YOK). Yazma anında AYNI fonksiyon yeniden çağrılır
 * (istemci verisine/önizleme sonucuna güvenilmez). durum: hazir · uyari · onay · engel · hata · zaten · devam.
 */
function pdks_fis_degerlendir(PDO $pdo, array $fis, array $secenek, int $user): array
{
    $secenek = pdks_fis_secenek($secenek);
    $depo = (string)(function_exists('active_depot') ? active_depot() : '');
    $m = ['satir' => (int)($fis['satir'] ?? 0), 'fis_no' => (string)($fis['fis_no'] ?? ''), 'rev' => (int)($fis['rev'] ?? 0), 'tarih' => $fis['tarih'] ?? null,
          'cavus' => $fis['cavus'] ?? [], 'giris' => (string)($fis['giris'] ?? ''), 'not' => (string)($fis['not'] ?? ''),
          'ham' => (string)($fis['ham'] ?? ''), 'kontrol' => (string)($fis['kontrol'] ?? ''), 'durum' => 'hata', 'hatalar' => [], 'uyarilar' => array_values($fis['uyarilar'] ?? []),
          'engeller' => [], 'plan' => null, 'mevcut' => null, 'servis' => ['hedef' => ['buyuk' => 0, 'kucuk' => 0], 'yazilacak' => ['buyuk' => 0, 'kucuk' => 0]],
          'kisi' => 0, 'hash' => '', 'istek' => null, 'secilebilir' => false, 'varsayilan_secili' => false, 'yazma' => null];
    $bitir = function (string $durum) use (&$m, $fis): array {
        $m['durum'] = $durum;
        $m['secilebilir'] = !in_array($durum, ['hata', 'zaten'], true);
        $m['varsayilan_secili'] = in_array($durum, ['hazir', 'uyari', 'devam'], true);
        // v456: eski yorum şüphesi (Ham Metin «Erkek A + B» ama Yarım dolu) → kullanıcı bilinçli seçsin (uyarı normalize'da yazıldı).
        $m['eski_yorum_supheli'] = !empty($fis['eski_yorum_supheli']);
        if ($m['eski_yorum_supheli']) $m['varsayilan_secili'] = false;
        $m['uyarilar'] = array_values(array_unique($m['uyarilar']));
        return $m;
    };
    if (!empty($fis['hatalar'])) { $m['hatalar'] = array_values($fis['hatalar']); return $bitir('hata'); }
    $cid = (int)($fis['cavus']['id'] ?? 0);
    $tarih = (string)($fis['tarih'] ?? '');
    if ($cid < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $tarih)) { $m['hatalar'][] = 'Çavuş ya da tarih çözülemedi.'; return $bitir('hata'); }
    if ($tarih >= date('Y-m-d')) { $m['hatalar'][] = 'Bugün veya gelecek tarihli fişler desteklenmez.'; return $bitir('hata'); }
    if ($depo === '') { $m['hatalar'][] = 'Önce bir depo seçmelisiniz.'; return $bitir('hata'); }
    $m['servis']['hedef'] = ['buyuk' => (int)($fis['servis']['buyuk'] ?? 0), 'kucuk' => (int)($fis['servis']['kucuk'] ?? 0)];
    // v464 — ÜSTÜNE YAZ: efektif revizyon (önizleme ve yazma AYNI kuralı kullanır). Aynı dosyada aynı çavuş + gün birden çok fişte
    // YALNIZ ilk fiş üstüne yazar (sonrakiler, ilkin yeni yazdığı kayıtları iptal etmesin diye, mevcut kurallarla EK ister).
    $revEf = (int)$fis['rev']; $ustuneIste = false; $ustuneOnceki = null;
    if (!empty($secenek['ustune_yaz'])) {
        if (!empty($fis['cakisma_dosya']) && (int)($fis['cakisma_sira'] ?? 0) > 0) {
            $m['uyarilar'][] = 'Aynı dosyada aynı çavuş + gün için ilk fiş üstüne yazar; bu fiş mevcut kurallarla («Mevcut kayıtlara EK yaz») eklenir.';
        } else {
            $ustuneIste = true;
            if ($secenek['ustune_gerekce'] === '') { $m['hatalar'][] = 'Üstüne yazmak için gerekçe zorunludur.'; return $bitir('hata'); }
            $ur = pdks_fis_ustune_rev($pdo, $depo, (string)$fis['fis_no'], $revEf);
            $revEf = $ur['rev']; $ustuneOnceki = $ur['onceki'];
            $m['rev'] = $revEf;
        }
    }
    $fisEf = $fis; $fisEf['rev'] = $revEf;
    $ist = pdks_fis_istek_idleri($depo, (string)$fis['fis_no'], $revEf);
    $m['istek'] = $ist;
    $d = pdks_fis_durum($pdo, $ist['fis']);
    $m['yazma'] = $d;
    if ($d['durum'] === 'tamam') {
        $m['uyarilar'][] = !empty($d['geri_alindi'])
            ? 'Bu fiş daha önce yazılmış ve GERİ ALINMIŞ — yeniden yazmak için Revizyon\'u artırın.'
            : 'Bu fiş (Fiş No + Revizyon) daha önce yazılmış — atlanır.';
        return $bitir('zaten');
    }
    $devam = $d['durum'] === 'yarim';

    $mevcut = pdks_fis_mevcut($pdo, $cid, $tarih, $depo, (string)$fis['fis_no']);
    if ($devam && (int)($d['session_id'] ?? 0) > 0 && $mevcut['oturum'] === null) {
        $m['hatalar'][] = 'Fişin işçi kayıtları yazılmış ama mesai bulunamadı — Mesai Detayı\'nı kontrol edin.'; return $bitir('hata');
    }
    $m['mevcut'] = ['mesai' => $mevcut['oturum'] !== null, 'session_id' => $mevcut['oturum'] ? (int)$mevcut['oturum']['id'] : null, 'aktif_donem' => $mevcut['aktif_donem'],
                    'servis' => $mevcut['servis_toplam'], 'kesin' => $mevcut['kesin']];
    if ($mevcut['kesin']) {
        $m['hatalar'][] = 'Bu mesainin kesinleşmiş hakedişi var — önce hakedişi yeniden açın.'
            . (pdks_fis_odeme_var_mi($pdo, $cid) ? ' Çavuşun geçerli ödemesi varsa kesin hakediş yeniden açılamaz: bu gün bu yolla DEĞİŞTİRİLEMEZ (ek hakediş / düzeltme akışı bu sürümde yok).' : '');
        return $bitir('hata');
    }
    // v464: üstüne yaz kapsamı (salt okunur). Devam durumunda işçi kayıtları ZATEN yazılmıştır → yalnız bekleyen servis iptalleri.
    $ustune = null; $mevcutSv = $mevcut;
    if ($devam) {
        if ($mevcut['oturum'] !== null) {
            $bek = pdks_fis_servis_satirlari_idler($pdo, (int)$mevcut['oturum']['id'], pdks_fis_ustune_bekleyen_servis($pdo, (string)($d['toplu_id'] ?? '')));
            if ($bek) $mevcutSv = pdks_fis_servis_dus($mevcut, $bek);
        }
    } elseif ($ustuneIste && $mevcut['oturum'] !== null) {
        $ustune = pdks_fis_ustune_kapsam($pdo, (int)$mevcut['oturum']['id'], (int)$mevcut['aktif_donem'], (string)$fis['fis_no']);
        if ($ustune === null) $m['uyarilar'][] = 'Mesaide fiş kaynaklı (Fiş Excel) etkin kayıt yok — üstüne yazılacak bir şey bulunamadı; normal yazım kuralları geçerli.';
        else $mevcutSv = pdks_fis_servis_dus($mevcut, $ustune['servis']);
    }

    $normalDk = pdks_fis_normal_dk($pdo, $cid, $tarih, $mevcut['oturum']);
    $baglam = pdks_fis_baglam($pdo, $cid, $tarih, $normalDk, $secenek['fm_tip']);
    $plan = pdks_fis_zamanla(pdks_fis_plan($fis, $baglam), $tarih, (string)$fis['giris']);
    $m['plan'] = $plan; $m['hash'] = (string)$plan['hash']; $m['kisi'] = (int)$plan['kisi_toplam'];
    $m['uyarilar'] = array_merge($m['uyarilar'], $plan['uyarilar']);
    if (!$plan['ok']) { $m['hatalar'] = $plan['hatalar']; return $bitir('hata'); }
    if ($h = pdks_fis_siniflari_dogrula($pdo, $cid, $tarih, $normalDk, $plan['gruplar'], $baglam)) { $m['hatalar'][] = $h; return $bitir('hata'); }
    // v455 (W1.5): planda yer alan tipin o tarihte geçerli fiyatı yoksa kayıt YAZILIR ama hakediş hesaplanamaz — ENGEL DEĞİL, uyarı
    // (servis `fiyatsız` emsali). Yeni sistem tiplerinin (Şeritçi) fiyatı geçmiş tarihle sonradan girilebildiği için önceden haber verir.
    $fiyatsizTip = [];
    foreach ($plan['gruplar'] as $gr) {
        $kodG = (string)($gr['kod'] ?? '');
        if ($kodG !== '' && isset($baglam['tipler'][$kodG]) && empty($baglam['tipler'][$kodG]['oran']['var'])) $fiyatsizTip[$kodG] = (string)($baglam['tipler'][$kodG]['ad'] ?? $kodG);
    }
    foreach ($fiyatsizTip as $adG) {
        $m['uyarilar'][] = '«' . $adG . '» için ' . date('d.m.Y', (int)strtotime($tarih)) . ' tarihinde geçerli fiyat YOK — kayıt yazılır, fiyat girilene dek hakediş hesaplanamaz.';
    }

    // Servis
    $hedefSv = $m['servis']['hedef'];
    if ($hedefSv['buyuk'] + $hedefSv['kucuk'] > 0) {
        if (!pdks_servis_sema_hazir($pdo)) { $m['hatalar'][] = 'Fişte servis var ama Servis Ücreti tabloları kurulmamış (migrate.php) — fiş yazılamaz.'; return $bitir('hata'); }
        $fark = pdks_fis_servis_fark($hedefSv, $mevcutSv, $secenek['ek_yaz']);
        $m['servis']['yazilacak'] = $fark['yazilacak'];
        $m['uyarilar'] = array_merge($m['uyarilar'], $fark['uyarilar']);
        if ($fark['yazilacak']['buyuk'] + $fark['yazilacak']['kucuk'] > 0) {
            $ucret = pdks_servis_ucret_gecerli($cid, $tarih, $pdo);
            $fs = [];
            foreach (pdks_servis_turleri() as $tur => $tn) {
                $k = $tur === 'BUYUK' ? 'buyuk' : 'kucuk';
                if ($fark['yazilacak'][$k] > 0 && pdks_servis_birim_kurus($ucret, $tur) === null) $fs[] = $tn['ad'];
            }
            if ($fs) $m['uyarilar'][] = implode(' ve ', $fs) . ' servis fiyatı tanımlı değil — kayıt yazılır, fiyat girilene dek hakediş hesaplanamaz.';
        }
    }

    if ($devam) {
        $m['uyarilar'][] = 'İşçi kayıtları daha önce yazılmış; bu yükleme eksik kalan servisi/izi tamamlayacak.';
        return $bitir('devam');
    }

    // İşçi yazımı: Faz 8J önizlemesi (kapılar, mesai çözümü, kesin hakediş, pasif çavuş…)
    $girdi = pdks_fis_toplu_girdisi($fisEf, $plan, $secenek, $ist['fis'], '');
    $on = pdks_faz8j_toplu_onizle($girdi, $user, $pdo);
    $m['uyarilar'] = array_merge($m['uyarilar'], $on['uyarilar'] ?? []);
    if (empty($on['ok'])) {
        $m['hatalar'] = $on['hatalar'] ?: ['Önizleme başarısız.'];
        return $bitir('hata');
    }
    $ustuneUygula = false;
    if ($mevcut['aktif_donem'] > 0) {
        if ($ustune !== null) {
            // Fiş kaynaklı kayıtlar iptal edilip yenisi yazılır; fiş-dışı (kiosk/elle/ters/tanımlı) kayıtlara ASLA dokunulmaz.
            if ($ustune['fis_disi'] > 0 && !$secenek['ek_yaz']) {
                $m['engeller'][] = 'Mesaide fiş dışı ' . $ustune['fis_disi'] . ' aktif kayıt (kiosk/elle/ters) var; bunlara dokunulmaz. Fiş kayıtlarının üstüne yazmak için «Mevcut kayıtlara EK yaz» seçeneğini de işaretleyin.';
            } else {
                $ustuneUygula = true;
                if ($ustune['fis_disi'] > 0) $m['uyarilar'][] = 'Fiş dışı ' . $ustune['fis_disi'] . ' aktif kayıt korunuyor; yalnız fiş kaynaklı ' . $ustune['fis_aktif'] . ' kayıt iptal edilip yenisi yazılacak.';
            }
        } elseif (!$secenek['ek_yaz']) {
            $m['engeller'][] = 'Bu mesaide ' . $mevcut['aktif_donem'] . ' aktif kayıt var — önce Toplu Geri Al / Kaydı İptal Et ya da «Mevcut kayıtlara EK yaz» seçeneğini işaretleyin.';
        } else {
            $m['uyarilar'][] = 'Mesaide ' . $mevcut['aktif_donem'] . ' mevcut kayıt korunuyor; fişin kayıtları üzerine EKLENECEK.';
        }
    }
    if (!empty($fis['cakisma_dosya']) && (int)($fis['cakisma_sira'] ?? 0) > 0 && !$secenek['ek_yaz']) {
        $m['engeller'][] = 'Aynı dosyada aynı çavuş + gün için başka fiş var — bu fiş aynı mesaiye eklenir; «Mevcut kayıtlara EK yaz» gerekli.';
    }
    if ($m['engeller']) return $bitir('engel');
    if ($ustuneUygula) {
        $svIdler = array_map(static fn($x) => (int)$x['id'], $ustune['servis']);
        $svEski = array_fill_keys(array_keys(pdks_servis_turleri()), 0);
        foreach ($ustune['servis'] as $x) if (isset($svEski[(string)$x['service_type']])) $svEski[(string)$x['service_type']] += (int)$x['quantity'];
        $m['ustune'] = ['eski_toplu' => $ustune['eski_toplu'], 'eski_fisler' => $ustune['eski_fisler'], 'onceki_rev' => $ustuneOnceki, 'hedef_rev' => $revEf,
                        'eski' => $ustune['eski'], 'yeni' => pdks_fis_plan_ozeti($plan), 'servis_iptal' => $svIdler, 'servis_eski' => $svEski,
                        'fis_aktif' => $ustune['fis_aktif'], 'fis_disi' => $ustune['fis_disi'], 'gerekce' => $secenek['ustune_gerekce']];
        // «Aynı saatlerde N kartsız kayıt zaten var» uyarısı (Faz 8J) üstüne yazda yanıltıcıdır: o kayıtlar iptal edilecek. Fiş dışı kayıt kalıyorsa korunur.
        if ((int)$ustune['fis_disi'] === 0) $m['uyarilar'] = array_values(array_filter($m['uyarilar'], static fn($x) => !str_contains((string)$x, 'tekrar eklemediğinizden emin olun')));
        // Çift yevmiye bayrağı (kişi başı, Mesai Detayı › Düzenle) fişte taşınmaz: üstüne yazınca yeni dönemler bayraksız
        // yazılır. Sahip kararı: ENGEL değil, UYARI. Yalnız gösterim — hash/durum değişmez.
        $ciftEski = 0;
        foreach ((array)$ustune['eski'] as $eo) $ciftEski += (int)($eo['cift'] ?? 0);
        if ($ciftEski > 0) {
            $m['uyarilar'][] = 'Üstüne yazılan kayıtlarda ' . $ciftEski . ' kişi Çift yevmiye işaretli; fiş Çift taşımaz — yazımdan sonra Mesai Detayı › Düzenle ile yeniden işaretleyin.';
        }
        // Önizleme = yazma sigortası: iptal edilecek küme, efektif revizyon ve servis kimlikleri hash'e girer; biri değişirse fiş YAZILMAZ.
        $m['hash'] = substr(hash('sha256', $plan['hash'] . '|uy|' . json_encode([$ustune['eski_toplu'], $revEf, $svIdler])), 0, 16);
        return $bitir('ustune');
    }
    return $bitir($m['uyarilar'] ? 'uyari' : 'hazir');
}

/**
 * Fişlerin önizlemesi + özet. @return array{fisler:list<array>, ozet:array}
 */
function pdks_fis_onizle(PDO $pdo, array $fisler, array $secenek, int $user): array
{
    $sonuc = []; $oz = ['fis' => count($fisler), 'durum' => [], 'kisi' => 0, 'fm_saat' => 0, 'servis' => ['buyuk' => 0, 'kucuk' => 0]];
    foreach ($fisler as $f) {
        $m = pdks_fis_degerlendir($pdo, $f, $secenek, $user);
        $sonuc[] = $m;
        $oz['durum'][$m['durum']] = ($oz['durum'][$m['durum']] ?? 0) + 1;
        if (in_array($m['durum'], ['hazir', 'uyari', 'onay', 'engel', 'ustune'], true)) {
            $oz['kisi'] += $m['kisi'];
            $oz['fm_saat'] += (int)($m['plan']['fm']['toplam_saat'] ?? 0);
        }
        if (in_array($m['durum'], ['hazir', 'uyari', 'onay', 'engel', 'devam', 'ustune'], true)) {
            $oz['servis']['buyuk'] += $m['servis']['yazilacak']['buyuk']; $oz['servis']['kucuk'] += $m['servis']['yazilacak']['kucuk'];
        }
    }
    return ['fisler' => $sonuc, 'ozet' => $oz];
}

// =========================================================
// G. YAZMA (orkestratör) — ikinci yazma yolu YOK
// =========================================================

/**
 * pdks_faz8j_toplu_ekle'nin `yazdiktan_sonra` geri çağrısı (AYNI transaction, commit'ten ÖNCE):
 *  (i) period_ids ↔ plan grupları eşlemesi + HER dönem gerçek sınıflandırıcıdan doğrulanır
 *      (tip/giriş/çıkış + Tam/FM/Yarım beklentisi) — uyuşmazlık RuntimeException = tüm tx geri alınır;
 *  (ii) onay_yarim → Yarım grup dönemlerine 'yarim' kararı; (iii) onay_fm → FM-k grup dönemlerine k saat onayı
 *       (YALNIZ pdks_faz8b_degerlendirme_kaydet; Tam dönemlere onay çağrılmaz — otomatik Tam).
 * $sayac (ArrayObject): yazılan onay sayıları dışarıya taşınır.
 */
function pdks_fis_onay_geri_cagrisi(array $zamanliPlan, array $secenek, ArrayObject $sayac): callable
{
    $gruplar = $zamanliPlan['gruplar'];
    return function (PDO $pdo, int $sid, array $pids, array $specs, array $oturum, int $user) use ($gruplar, $secenek, $sayac): void {
        $pids = array_values($pids); $specs = array_values($specs);
        if (count($pids) !== count($specs)) throw new RuntimeException('İç tutarsızlık: dönem sayısı satır sayısına uymuyor — hiçbir şey yazılmadı.');
        $say = [];
        foreach ($specs as $i => $s) $say[(int)$s['grup']] = ($say[(int)$s['grup']] ?? 0) + 1;
        foreach ($gruplar as $gi => $g) {
            if (($say[$gi] ?? 0) !== (int)$g['adet']) throw new RuntimeException('İç tutarsızlık: ' . pdks_fis_grup_etiketi($g) . ' grubunun kayıt sayısı plana uymuyor — hiçbir şey yazılmadı.');
        }
        $tarih = (string)$oturum['work_date'];
        foreach ($pids as $i => $pid) {
            $g = $gruplar[(int)$specs[$i]['grup']] ?? null;
            if ($g === null) throw new RuntimeException('İç tutarsızlık: dönem bir plan grubuna bağlanamadı — hiçbir şey yazılmadı.');
            $d = pdks_faz8b_donem_getir((int)$pid, $pdo, $sid);
            if (!$d) throw new RuntimeException('Yazılan dönem doğrulanamadı — hiçbir şey yazılmadı.');
            if ((int)$d['worker_type_id_snapshot'] !== (int)$g['tip_id'] || (string)$d['entry_time'] !== $tarih . ' ' . $g['entry_clock'] . ':00' || (string)$d['exit_time'] !== $g['exit_date'] . ' ' . $g['exit_clock'] . ':00') {
                throw new RuntimeException('İç tutarsızlık: ' . pdks_fis_grup_etiketi($g) . ' dönemi plandaki tip/saatlerle uyuşmuyor — hiçbir şey yazılmadı.');
            }
            if ($h = pdks_fis_sinif_beklenti_hatasi($d['faz8b'], $g)) throw new RuntimeException($h . ' Hiçbir şey yazılmadı.');
            if ($g['profil'] === 'yarim' && !empty($secenek['onay_yarim'])) {
                $r = pdks_faz8b_degerlendirme_kaydet((int)$pid, 'yarim', null, $user, $pdo);
                if (empty($r['ok'])) throw new RuntimeException('Yarım gün kararı yazılamadı: ' . ($r['hata'] ?? '?') . ' Hiçbir şey yazılmadı.');
                $sayac['yarim'] = (int)$sayac['yarim'] + 1;
            } elseif ($g['profil'] === 'fm' && !empty($secenek['onay_fm'])) {
                $r = pdks_faz8b_degerlendirme_kaydet((int)$pid, null, (int)$g['fm_saat'], $user, $pdo);
                if (empty($r['ok'])) throw new RuntimeException('Fazla mesai onayı yazılamadı: ' . ($r['hata'] ?? '?') . ' Hiçbir şey yazılmadı.');
                $sayac['fm_onayli'] = (int)$sayac['fm_onayli'] + 1;
                $sayac['fm_saat'] = (int)$sayac['fm_saat'] + (int)$g['fm_saat'];
            }
        }
    };
}

/**
 * Servisi YALNIZ pdks_servis_ekle ile yazar (kendi transaction'ı var — işçi tx'inin dışında çağrılır).
 * Yazılacak fark pdks_fis_servis_fark kuralıyla. `tekrar` yanıtı BAŞARI sayılır.
 * @return array{ok:bool, hata?:string, yazilan:array{buyuk:int,kucuk:int}, fiyatsiz?:string[]}
 */
function pdks_fis_servis_yaz(PDO $pdo, array $fis, int $sid, array $mevcut, array $secenek, string $servisIstek, int $user): array
{
    $hedef = ['buyuk' => (int)($fis['servis']['buyuk'] ?? 0), 'kucuk' => (int)($fis['servis']['kucuk'] ?? 0)];
    $sifir = ['buyuk' => 0, 'kucuk' => 0];
    if ($hedef['buyuk'] + $hedef['kucuk'] < 1) return ['ok' => true, 'yazilan' => $sifir];
    $fark = pdks_fis_servis_fark($hedef, $mevcut, !empty($secenek['ek_yaz']))['yazilacak'];
    if ($fark['buyuk'] + $fark['kucuk'] < 1) return ['ok' => true, 'yazilan' => $sifir];
    $not = PDKS_FIS_ETIKET . $fis['fis_no'] . '] Fiş Excel';
    $palet = trim((string)($fis['not'] ?? ''));
    if ($palet !== '') $not .= ' · ' . $palet;
    $not = mb_substr($not, 0, 500);
    $r = pdks_servis_ekle($sid, $fark['buyuk'], $fark['kucuk'], $not, $servisIstek, $user, $pdo);
    if (!empty($r['ok'])) return ['ok' => true, 'yazilan' => $fark, 'fiyatsiz' => $r['fiyatsiz'] ?? []];
    // `tekrar` (istek_id / UNIQUE) yalnız servis GERÇEKTEN kayıtlıysa başarıdır: pdks_servis_ekle her 23000'i "tekrar" diye
    // döndürür, başka bir kısıt ihlali servisi yazılmış gibi göstermesin.
    if (!empty($r['tekrar']) && pdks_servis_istek_kayitli($pdo, $servisIstek)) return ['ok' => true, 'yazilan' => $fark, 'fiyatsiz' => []];
    return ['ok' => false, 'hata' => (string)($r['hata'] ?? 'Servis yazılamadı.'), 'yazilan' => $sifir];
}

/**
 * Tek fişi yazar: kapı → (yeniden) değerlendirme → hash karşılaştırması → işçi kayıtları (Faz 8J, tek tx, onaylar dahil) →
 * servis → `fis_yukle` tamamlanma izi. İstemci verisine/önizleme sonucuna GÜVENİLMEZ; her şey güncel DB'ye göre yeniden değerlendirilir.
 * @return array{durum:string, mesaj:string, session_id?:int, toplu_id?:string, yazilan?:array, uyarilar?:string[]}
 */
function pdks_fis_yaz_fis(PDO $pdo, array $fis, array $secenek, int $user, string $dosyaSha, ?string $beklenenHash): array
{
    $secenek = pdks_fis_secenek($secenek);
    $depo = (string)(function_exists('active_depot') ? active_depot() : '');
    $no = (string)($fis['fis_no'] ?? '');
    if ($e = pdks_faz8j_toplu_kapi($pdo, $depo)) return ['durum' => 'hata', 'mesaj' => $e];
    $m = pdks_fis_degerlendir($pdo, $fis, $secenek, $user);
    if ($m['durum'] === 'zaten') {
        return ['durum' => 'zaten_yuklu', 'mesaj' => !empty($m['yazma']['geri_alindi']) ? 'Daha önce yazılmış ve geri alınmış — yeniden yazmak için Revizyon\'u artırın.' : 'Daha önce yazılmış — atlandı.',
                'session_id' => $m['yazma']['session_id'] ?? null, 'toplu_id' => $m['yazma']['toplu_id'] ?? null];
    }
    if ($m['durum'] === 'hata') return ['durum' => 'hata', 'mesaj' => implode(' ', $m['hatalar'])];
    if ($beklenenHash !== null && $beklenenHash !== '' && !hash_equals($beklenenHash, (string)$m['hash'])) {
        return ['durum' => 'degisti', 'mesaj' => 'Önizlemeden sonra durum değişti (mesai/ayar/fiyat); yeniden önizleyin.'];
    }
    if ($m['durum'] === 'engel') return ['durum' => 'hata', 'mesaj' => implode(' ', $m['engeller'])];

    $plan = $m['plan']; $ist = $m['istek']; $cid = (int)$fis['cavus']['id']; $tarih = (string)$fis['tarih'];
    $sayac = new ArrayObject(['fm_onayli' => 0, 'yarim' => 0, 'fm_saat' => 0, 'ustune_iptal' => 0]);
    $sid = (int)($m['yazma']['session_id'] ?? 0); $topluId = (string)($m['yazma']['toplu_id'] ?? '');
    $devam = $m['durum'] === 'devam';
    $uyarilar = $m['uyarilar'];
    $ust = $m['ustune'] ?? null;                                  // v464: üstüne yaz (yalnız yeni yazımda anlamlı)
    $rev = (int)$m['rev'];                                       // efektif revizyon (üstüne yazda otomatik artar)
    $fisEf = $fis; $fisEf['rev'] = $rev;

    if (!$devam) {
        $girdi = pdks_fis_toplu_girdisi($fisEf, $plan, $secenek, $ist['fis'], $dosyaSha);
        $girdi['yazdiktan_sonra'] = pdks_fis_onay_geri_cagrisi($plan, $secenek, $sayac);
        if ($ust) {
            // Eski fiş kayıtlarını YENİ kayıtlarla AYNI transaction'da iptal et (ya hepsi ya hiçbiri); servis iptalleri commit SONRASI.
            $girdi['audit_ek']['ustune_yaz'] = ['eski_toplu' => $ust['eski_toplu'], 'onceki_rev' => $ust['onceki_rev'], 'hedef_rev' => $ust['hedef_rev'],
                                                'servis_iptal_idler' => $ust['servis_iptal']];
            $onayCb = $girdi['yazdiktan_sonra'];
            $ustCb = pdks_fis_ustune_geri_cagrisi($ust['eski_toplu'], (string)$secenek['ustune_gerekce'], $sayac);
            $girdi['yazdiktan_sonra'] = function (PDO $pdo2, int $sid2, array $pids, array $specs, array $oturum, int $user2) use ($onayCb, $ustCb): void {
                $onayCb($pdo2, $sid2, $pids, $specs, $oturum, $user2);   // önce yeni dönemler doğrulanır/onaylanır
                $ustCb($pdo2, $sid2, $pids, $specs, $oturum, $user2);    // sonra eski fiş dönemleri iptal edilir
            };
        }
        $r = pdks_faz8j_toplu_ekle($girdi, $user, $pdo);
        if (empty($r['ok'])) {
            if (!empty($r['tekrar'])) {
                // Eşzamanlı çift tıklama: diğer istek işçi kayıtlarını yazdı → servis aşamasına geç.
                $d = pdks_fis_durum($pdo, $ist['fis']);
                if ($d['durum'] === 'tamam') return ['durum' => 'zaten_yuklu', 'mesaj' => 'Eşzamanlı istek fişi zaten yazdı.', 'session_id' => $d['session_id'] ?? null, 'toplu_id' => $d['toplu_id'] ?? null];
                if ($d['durum'] !== 'yarim') return ['durum' => 'hata', 'mesaj' => implode(' ', $r['hatalar'] ?? ['Fiş yazılamadı.'])];
                $sid = (int)$d['session_id']; $topluId = (string)$d['toplu_id']; $devam = true;
            } else {
                return ['durum' => 'hata', 'mesaj' => implode(' ', $r['hatalar'] ?? ['Fiş yazılamadı.'])];
            }
        } else {
            $sid = (int)$r['session_id']; $topluId = (string)$r['toplu_id'];
        }
    }
    if ($sid < 1) return ['durum' => 'hata', 'mesaj' => 'İşçi kayıtları için mesai bulunamadı.'];

    // v464: eski fiş servislerinin iptali (commit SONRASI, idempotent; pdks_servis_iptal kendi tx'ini açar). Çökme/hata halinde
    // iptal listesi özet audit'tedir → aynı dosya yeniden yüklenince (devam) kalan iptaller tamamlanır.
    $ustAudit = null;
    if ($topluId !== '' && ($ust || $devam)) {
        $kb = pdks_faz8j_toplu_bul($pdo, $topluId);
        $ustAudit = is_array($kb['veri']['ustune_yaz'] ?? null) ? $kb['veri']['ustune_yaz'] : null;
    }
    $svIptalIdler = array_merge($ust ? $ust['servis_iptal'] : [], $devam ? pdks_fis_ustune_bekleyen_servis($pdo, $topluId) : []);
    $svIptalSayi = 0;
    if ($svIptalIdler) {
        $gerekceSv = mb_substr('Fiş üstüne yazıldı: ' . ((string)$secenek['ustune_gerekce'] !== '' ? (string)$secenek['ustune_gerekce'] : 'devam'), 0, 500);
        try {
            $ip = pdks_fis_servis_iptal_idler($pdo, $sid, $svIptalIdler, $gerekceSv, $user);
        } catch (Throwable $x) {
            error_log('[pdks_fis_yaz_fis servis_iptal] ' . get_class($x));
            $ip = ['ok' => false, 'iptal' => 0, 'hata' => 'Eski servis kayıtları iptal edilirken teknik bir hata oluştu.'];
        }
        $svIptalSayi = (int)$ip['iptal'];
        if (empty($ip['ok'])) {
            return ['durum' => 'hata', 'session_id' => $sid, 'toplu_id' => $topluId,
                    'mesaj' => 'İşçi kayıtları yazıldı (toplu işlem ' . $topluId . '), eski servis kayıtları iptal edilemedi: ' . $ip['hata'] . ' — aynı dosyayı «Üstüne yaz» ile yeniden yükleyerek tamamlayın.'];
        }
    }

    // Servis (işçi tx'inden BAĞIMSIZ transaction)
    $yazilanSv = ['buyuk' => 0, 'kucuk' => 0]; $fiyatsiz = [];
    try {
        $mev = pdks_fis_mevcut($pdo, $cid, $tarih, $depo, $no);
        $sv = pdks_fis_servis_yaz($pdo, $fis, $sid, $mev, $secenek, $ist['servis'], $user);
    } catch (Throwable $x) {
        error_log('[pdks_fis_yaz_fis servis] ' . $x->getMessage());
        $sv = ['ok' => false, 'hata' => 'Servis yazılırken teknik bir hata oluştu.', 'yazilan' => $yazilanSv];
    }
    if (empty($sv['ok'])) {
        return ['durum' => 'hata', 'session_id' => $sid, 'toplu_id' => $topluId,
                'mesaj' => 'İşçi kayıtları yazıldı (toplu işlem ' . $topluId . '), servis yazılamadı: ' . $sv['hata'] . ' — aynı dosyayı yeniden yükleyerek tamamlayın.'];
    }
    $yazilanSv = $sv['yazilan']; $fiyatsiz = $sv['fiyatsiz'] ?? [];
    if ($fiyatsiz) $uyarilar[] = implode(' ve ', $fiyatsiz) . ' servis fiyatı tanımlı değil — hakediş fiyat girilene dek hesaplanamaz.';

    // Tamamlanma izi
    $yevmiyeToplam = array_sum(array_map(fn($g) => $g['profil'] === 'yevmiye' ? (int)$g['adet'] * (int)$g['yevmiye'] : 0, $plan['gruplar']));
    $yaz = ['kisi' => (int)$plan['kisi_toplam'], 'yevmiye' => $yevmiyeToplam, 'fm_onayli' => (int)$sayac['fm_onayli'], 'fm_saat' => (int)$sayac['fm_saat'], 'yarim' => (int)$sayac['yarim'], 'servis' => $yazilanSv, 'servis_fiyatsiz' => $fiyatsiz,
             'ustune_iptal' => (int)$sayac['ustune_iptal'], 'servis_iptal' => $svIptalSayi];
    $ustIz = [];
    if ($ust) $ustIz = ['ustune_yaz' => true, 'onceki_rev' => $ust['onceki_rev'], 'degisen_toplu_idler' => $ust['eski_toplu']];
    elseif ($ustAudit) $ustIz = ['ustune_yaz' => true, 'onceki_rev' => $ustAudit['onceki_rev'] ?? null, 'degisen_toplu_idler' => (array)($ustAudit['eski_toplu'] ?? [])];
    try {
        pdks_faz8j_audit($pdo, $user, 'fis_yukle', $sid, [], $ustIz + [
            'fis_no' => $no, 'rev' => $rev, 'tarih' => $tarih, 'depo' => $depo, 'foreman_id' => $cid, 'session_id' => $sid, 'toplu_id' => $topluId,
            'istek_id' => $ist['fis'], 'servis_istek_id' => $ist['servis'], 'dosya_sha256' => $dosyaSha, 'plan_hash' => (string)$plan['hash'],
            'kisi' => (int)$plan['kisi_toplam'], 'fm_modu' => (string)$plan['fm']['mod'], 'fm_saat' => (int)($plan['fm']['toplam_saat'] ?? 0),
            'rampaci_yevmiye' => $yevmiyeToplam,
            'yarim' => array_sum(array_map(fn($g) => $g['profil'] === 'yarim' ? (int)$g['adet'] : 0, $plan['gruplar'])),
            'servis_yazilan' => $yazilanSv, 'onaylar' => ['fm' => !empty($secenek['onay_fm']), 'yarim' => !empty($secenek['onay_yarim'])],
            'ek_yaz' => !empty($secenek['ek_yaz']), 'durum' => 'tamam',
            'ustune_iptal_donem' => (int)$sayac['ustune_iptal'], 'servis_iptal_adet' => $svIptalSayi,
        ], 'daily_work_sessions');
    } catch (Throwable $x) {
        error_log('[pdks_fis_yaz_fis fis_yukle] ' . $x->getMessage());
        $uyarilar[] = 'Tamamlanma izi yazılamadı; aynı dosyayı yeniden yüklerseniz fiş "tamamlandı" olarak işaretlenir (kayıtlar çiftlenmez).';
    }
    return ['durum' => $devam ? 'devam_tamamlandi' : 'yazildi', 'session_id' => $sid, 'toplu_id' => $topluId, 'rev' => $rev, 'yazilan' => $yaz, 'uyarilar' => array_values(array_unique($uyarilar)),
            'mesaj' => ($devam ? 'Eksik kalan kısım tamamlandı' : 'Yazıldı') . ' — ' . $plan['kisi_toplam'] . ' kişi kaydı'];
}

/**
 * Seçilen fişleri dosya sırasıyla, HER BİRİ bağımsız transaction'larla yazar (biri hatalıysa diğerleri yazılır).
 * @param int[] $secilen fiş satır numaraları · @param array<int,string> $hashler satır → önizleme plan hash'i
 * @return array{sonuclar:list<array>, ozet:array}
 */
function pdks_fis_yaz(PDO $pdo, array $fisler, array $secenek, int $user, string $dosyaSha, array $secilen, array $hashler): array
{
    $secili = array_flip(array_map('intval', $secilen));
    $sonuclar = []; $oz = ['islenen' => 0, 'yazildi' => 0, 'devam_tamamlandi' => 0, 'zaten_yuklu' => 0, 'degisti' => 0, 'hata' => 0, 'kisi' => 0, 'fm_onayli' => 0, 'servis' => ['buyuk' => 0, 'kucuk' => 0]];
    foreach ($fisler as $f) {
        $satir = (int)($f['satir'] ?? 0);
        if (!isset($secili[$satir])) continue;
        try {
            $r = pdks_fis_yaz_fis($pdo, $f, $secenek, $user, $dosyaSha, isset($hashler[$satir]) ? (string)$hashler[$satir] : null);
        } catch (Throwable $x) {
            error_log('[pdks_fis_yaz] ' . $x->getMessage());
            $r = ['durum' => 'hata', 'mesaj' => 'Teknik bir hata oluştu; bu fiş yazılmadı. Tekrar deneyin.'];
        }
        $r += ['satir' => $satir, 'fis_no' => (string)($f['fis_no'] ?? ''), 'rev' => (int)($f['rev'] ?? 0)];
        $sonuclar[] = $r;
        $oz['islenen']++;
        $oz[$r['durum']] = ($oz[$r['durum']] ?? 0) + 1;
        if (in_array($r['durum'], ['yazildi', 'devam_tamamlandi'], true)) {
            $oz['kisi'] += (int)($r['yazilan']['kisi'] ?? 0); $oz['fm_onayli'] += (int)($r['yazilan']['fm_onayli'] ?? 0);
            $oz['servis']['buyuk'] += (int)($r['yazilan']['servis']['buyuk'] ?? 0); $oz['servis']['kucuk'] += (int)($r['yazilan']['servis']['kucuk'] ?? 0);
        }
    }
    return ['sonuclar' => $sonuclar, 'ozet' => $oz];
}

// =========================================================
// I. OTURUM TOKEN'I (önizleme = yazma taşıyıcısı)
// =========================================================

/** Oturumdaki mevcut kullanıcı kimliği (0 = yok). */
function pdks_fis_kullanici_id(): int
{
    $u = function_exists('current_user') ? current_user() : null;
    return (int)($u['id'] ?? 0);
}

/**
 * Normalize fiş verisini (DOSYA DEĞİL) oturuma koyar; HTML'e yalnız token gider. Kullanıcıya ve aktif depoya bağlı,
 * 30 dk geçerli, oturumda en çok 3 token. @param array $yuk ['sha','dosya_ad','fisler','secenek','hashler']
 *
 * v447: oturum BİRİNCİL, hks_kv YEDEK. Bazı sunucu oturum yapılandırmalarında yönlendirmeden hemen sonraki GET, POST'un
 * oturum yazımı bitmeden başlayıp token'ı göremiyordu ("Önizleme süresi doldu"). Yedek kayıt oturumdan bağımsızdır;
 * okuma yine kullanıcı + depo + TTL'e bağlıdır (token 128 bit rastgele, tahmin edilemez).
 */
function pdks_fis_token_olustur(array $yuk): string
{
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) @session_start();
    $t = bin2hex(random_bytes(16));
    $_SESSION['fis_yukle'] ??= [];
    $kayit = ['t' => time(), 'uid' => pdks_fis_kullanici_id(), 'depo' => (string)(function_exists('active_depot') ? active_depot() : '')] + $yuk;
    $_SESSION['fis_yukle'][$t] = $kayit;
    while (count($_SESSION['fis_yukle']) > 3) { reset($_SESSION['fis_yukle']); unset($_SESSION['fis_yukle'][key($_SESSION['fis_yukle'])]); }
    pdks_fis_kv_yaz(PDKS_FIS_KV_ONIZLE, $t, $kayit);
    return $t;
}

const PDKS_FIS_KV_ONIZLE = 'fis_yk_';   // önizleme yükü (hks_kv anahtarı = önek + 32 hex; ≤ 60 karakter)
const PDKS_FIS_KV_SONUC  = 'fis_sk_';   // yazma sonucu

/** Oturumdan bağımsız yedek (hks_kv). Her hata sessiz geçilir (tablo yok / yazılamadı → yalnız oturum). */
function pdks_fis_kv_yaz(string $onek, string $token, array $kayit): bool
{
    try {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token) || !function_exists('db')) return false;
        // "t" İLK anahtar: temizlik yalnız SUBSTR(deger,1,30) ile zamanı okur (büyük yükü çekmeden).
        $kayit = ['t' => (int)($kayit['t'] ?? time())] + $kayit;
        $j = json_encode($kayit, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($j)) return false;
        db()->prepare('REPLACE INTO hks_kv (anahtar, deger) VALUES (?, ?)')->execute([$onek . $token, $j]);
        pdks_fis_kv_temizle($onek);
        return true;
    } catch (Throwable $e) {
        error_log('[pdks_fis] yedek yazılamadı: ' . get_class($e));
        return false;
    }
}

function pdks_fis_kv_oku(string $onek, string $token): ?array
{
    try {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token) || !function_exists('db')) return null;
        $st = db()->prepare('SELECT deger FROM hks_kv WHERE anahtar = ?');
        $st->execute([$onek . $token]);
        $j = $st->fetchColumn();
        $v = is_string($j) ? json_decode($j, true) : null;
        return is_array($v) ? $v : null;
    } catch (Throwable $e) {
        return null;
    }
}

function pdks_fis_kv_sil(string $onek, string $token): void
{
    try {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token) || !function_exists('db')) return;
        db()->prepare('DELETE FROM hks_kv WHERE anahtar = ?')->execute([$onek . $token]);
    } catch (Throwable $e) {
    }
}

/** 2 saatten eski yedek kayıtları siler (anahtarlar önek + token; zaman JSON başındaki "t"). */
function pdks_fis_kv_temizle(string $onek): void
{
    try {
        $st = db()->prepare('SELECT anahtar, SUBSTR(deger, 1, 30) FROM hks_kv WHERE anahtar LIKE ?');
        $st->execute([$onek . '%']);
        $eski = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) {
            if (strncmp((string)$r[0], $onek, strlen($onek)) !== 0) continue;
            if (!preg_match('/"t":(\d+)/', (string)$r[1], $m) || time() - (int)$m[1] > 7200) $eski[] = (string)$r[0];
        }
        foreach ($eski as $k) db()->prepare('DELETE FROM hks_kv WHERE anahtar = ?')->execute([$k]);
    } catch (Throwable $e) {
    }
}

/**
 * Token'ı çözer (biçim, TTL, kullanıcı + depo eşleşmesi); yoksa null. $neden (yalnız tanı): bicim | yok | sure | kullanici | depo.
 * Önce oturum, yoksa hks_kv yedeği.
 */
function pdks_fis_token_al(string $token, ?string &$neden = null): ?array
{
    $neden = null;
    if (!preg_match('/^[a-f0-9]{32}$/D', $token)) { $neden = 'bicim'; return null; }
    $v = $_SESSION['fis_yukle'][$token] ?? null;
    if (!is_array($v)) {
        $v = pdks_fis_kv_oku(PDKS_FIS_KV_ONIZLE, $token);
        if ($v === null) { $neden = 'yok'; return null; }
    }
    if (time() - (int)($v['t'] ?? 0) > PDKS_FIS_TOKEN_TTL) { pdks_fis_token_sil($token); $neden = 'sure'; return null; }
    if ((int)($v['uid'] ?? -1) !== pdks_fis_kullanici_id()) { $neden = 'kullanici'; return null; }
    if ((string)($v['depo'] ?? '') !== (string)(function_exists('active_depot') ? active_depot() : '')) { $neden = 'depo'; return null; }
    return $v;
}

/** Kullanıcıya gösterilen önizlemenin plan hash'lerini her iki yerde de saklar (yazma anında karşılaştırılır). */
function pdks_fis_token_hashler(string $token, array $hashler): void
{
    if (isset($_SESSION['fis_yukle'][$token])) $_SESSION['fis_yukle'][$token]['hashler'] = $hashler;
    $v = pdks_fis_kv_oku(PDKS_FIS_KV_ONIZLE, $token);
    if ($v !== null) { $v['hashler'] = $hashler; pdks_fis_kv_yaz(PDKS_FIS_KV_ONIZLE, $token, $v); }
}

/** Hata nedenini kullanıcıya Türkçe söyler (kişisel veri yok). */
function pdks_fis_token_hata_metni(?string $neden): string
{
    return match ($neden) {
        'sure' => 'Önizleme süresi doldu (30 dk) — dosyayı yeniden yükleyin.',
        'kullanici', 'depo' => 'Bu önizleme başka bir kullanıcı ya da depoya ait — dosyayı aktif depoda yeniden yükleyin.',
        'bicim' => 'Önizleme bağlantısı geçersiz — dosyayı yeniden yükleyin.',
        default => 'Önizleme verisi sunucuda bulunamadı (oturum kaybolmuş olabilir) — dosyayı yeniden yükleyin.',
    };
}

function pdks_fis_token_sil(string $token): void
{
    unset($_SESSION['fis_yukle'][$token]);
    pdks_fis_kv_sil(PDKS_FIS_KV_ONIZLE, $token);
}

// =========================================================
// J. DÜZELTME (v464) — üstüne yaz · fiş yüklemelerini geri al · etkilenen fişler raporu
// =========================================================
// DEĞİŞMEZLER:
//  - HARD DELETE YOK: dönem iptali yalnız pdks_faz8j_void_uygula() (üstüne yaz geri çağrısı) ya da
//    pdks_faz8j_toplu_geri_al() (sıfırla), servis iptali yalnız pdks_servis_iptal(). Bu bölümde dönem/olay/kart
//    tablolarına doğrudan yazım (INSERT/UPDATE/DELETE) YOK; test denetler.
//  - Fiş kaynaklı = Faz 8J özet audit'inde `kaynak:fis_excel` izi olan toplu işlemler. Fiş-dışı (kiosk/elle/ters/tanımlı)
//    kayıtlara ASLA dokunulmaz.
//  - Kesinleşmiş (final) hakedişi olan mesai asla değiştirilmez/iptal edilmez; "ek hakediş / düzeltme" akışı bu sürümde YOK.

/** LIKE kaçışı (ESCAPE '!'): MySQL ve SQLite'ta aynı çalışır (ters eğik çizgi kaçış sorunu yok). */
function pdks_fis_like_kac(string $s): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
}

/**
 * Bir mesaideki FİŞ KAYNAKLI toplu işlemler (audit `puantaj_toplu_ekle` + `kaynak:fis_excel`), eski → yeni.
 * `aktif` = hâlâ iptal edilmemiş dönem sayısı, `geri_alindi` = Toplu Geri Al / üstüne yaz ile geri alınmış.
 * @return list<array{toplu_id:string,fis_no:string,rev:int,period_ids:int[],aktif:int,geri_alindi:bool,created_at:string,ustune:bool}>
 */
function pdks_fis_oturum_batchleri(PDO $pdo, int $sid): array
{
    if ($sid < 1 || !pdks_gunluk_tablo_var($pdo, 'audit_log')) return [];
    $st = $pdo->prepare("SELECT new_values, created_at FROM audit_log WHERE module = 'daily_work_sessions' AND action = 'puantaj_toplu_ekle' AND record_id = ? AND new_values LIKE ? ESCAPE '!' ORDER BY id ASC");
    $st->execute([$sid, '%' . pdks_fis_like_kac('"kaynak":"fis_excel"') . '%']);
    $liste = [];
    foreach (pdks_faz8j_toplu_listele($sid, $pdo) as $t) $liste[(string)$t['toplu_id']] = $t;
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $nv = json_decode((string)$r['new_values'], true);
        if (!is_array($nv) || ($nv['kaynak'] ?? '') !== 'fis_excel') continue;
        $tid = (string)($nv['toplu_id'] ?? '');
        if ($tid === '') continue;
        $l = $liste[$tid] ?? null;
        $pids = array_values(array_filter(array_map('intval', (array)($nv['period_ids'] ?? [])), static fn($x) => $x > 0));
        $out[] = ['toplu_id' => $tid, 'fis_no' => (string)($nv['fis_no'] ?? ''), 'rev' => (int)($nv['fis_rev'] ?? 0), 'period_ids' => $pids,
                  'aktif' => $l ? (int)$l['aktif'] : count($pids), 'geri_alindi' => $l ? (bool)$l['geri_alindi'] : false,
                  'created_at' => (string)$r['created_at'], 'ustune' => !empty($nv['ustune_yaz'])];
    }
    return $out;
}

/** Etkin (aktif dönemi olan, geri alınmamış) fiş batch'leri. */
function pdks_fis_etkin_batchler(array $batchler): array
{
    return array_values(array_filter($batchler, static fn($b) => (int)$b['aktif'] > 0 && empty($b['geri_alindi'])));
}

/**
 * Aynı (depo, fiş no) için daha önce kullanılmış EN YÜKSEK revizyon (fis_yukle + fiş kaynaklı toplu ekleme izlerinden);
 * hiç iz yoksa null. LIKE yalnız ön süzgeçtir; kesin karşılaştırma JSON üzerinde yapılır.
 */
function pdks_fis_en_yuksek_rev(PDO $pdo, string $depo, string $fisNo): ?int
{
    $no = pdks_fis_fisno_norm($fisNo) ?? mb_strtoupper(preg_replace('/\s+/u', '', trim($fisNo)) ?? '', 'UTF-8');
    if ($no === '' || !pdks_gunluk_tablo_var($pdo, 'audit_log')) return null;
    $dFold = pdks_fis_fold($depo);
    $en = null;
    $kalip = '%' . pdks_fis_like_kac('"fis_no":' . json_encode($no, JSON_UNESCAPED_UNICODE)) . '%';
    $st = $pdo->prepare("SELECT action, record_id, new_values FROM audit_log WHERE module = 'daily_work_sessions' AND action IN ('fis_yukle', 'puantaj_toplu_ekle') AND new_values LIKE ? ESCAPE '!'");
    $st->execute([$kalip]);
    $sidDepo = [];
    foreach ($st->fetchAll() as $r) {
        $nv = json_decode((string)$r['new_values'], true);
        if (!is_array($nv) || (string)($nv['fis_no'] ?? '') !== $no) continue;
        if ($r['action'] === 'fis_yukle') {
            if (pdks_fis_fold((string)($nv['depo'] ?? '')) !== $dFold) continue;
            $rev = (int)($nv['rev'] ?? 0);
        } else {
            if (($nv['kaynak'] ?? '') !== 'fis_excel') continue;
            $sid = (int)$r['record_id'];
            if (!isset($sidDepo[$sid])) {
                $q = $pdo->prepare('SELECT depo FROM daily_work_sessions WHERE id = ?');
                $q->execute([$sid]);
                $sidDepo[$sid] = pdks_fis_fold((string)($q->fetchColumn() ?: ''));
            }
            if ($sidDepo[$sid] !== $dFold) continue;
            $rev = (int)($nv['fis_rev'] ?? 0);
        }
        if ($en === null || $rev > $en) $en = $rev;
    }
    return $en;
}

/**
 * Üstüne yaz için efektif revizyon. Daha önce iz yoksa Excel'deki rev aynen; iz varsa max(rev, en_yuksek + 1) —
 * AMA en yüksek revizyonun yazımı YARIM kaldıysa (işçi kayıtları yazılmış, tamamlanma izi yok) AYNI revizyon sürdürülür.
 * @return array{rev:int, devam:bool, onceki:?int}
 */
function pdks_fis_ustune_rev(PDO $pdo, string $depo, string $fisNo, int $rev): array
{
    $ey = pdks_fis_en_yuksek_rev($pdo, $depo, $fisNo);
    if ($ey === null) return ['rev' => $rev, 'devam' => false, 'onceki' => null];
    $d = pdks_fis_durum($pdo, pdks_fis_istek_idleri($depo, $fisNo, $ey)['fis']);
    if ($d['durum'] === 'yarim' && empty($d['geri_alindi']) && $ey >= $rev) return ['rev' => $ey, 'devam' => true, 'onceki' => $ey];
    return ['rev' => max($rev, $ey + 1), 'devam' => false, 'onceki' => $ey];
}

/**
 * Mesaideki aktif (iptal edilmemiş) FİŞ etiketli servis satırları. $fisNolar verilirse yalnız o fiş numaralarına
 * etiketli olanlar; null ise `[FIS …]` etiketli hepsi.
 * @return list<array>
 */
function pdks_fis_mesai_servis_fis(PDO $pdo, int $sid, ?array $fisNolar = null): array
{
    $out = [];
    foreach (pdks_servis_listele($sid, $pdo) as $s) {
        if ((int)($s['is_voided'] ?? 0) === 1) continue;
        $not = (string)($s['note'] ?? '');
        if (!str_starts_with($not, PDKS_FIS_ETIKET)) continue;
        if ($fisNolar !== null) {
            $es = false;
            foreach ($fisNolar as $no) if ($no !== '' && str_starts_with($not, PDKS_FIS_ETIKET . $no . '] ')) { $es = true; break; }
            if (!$es) continue;
        }
        $out[] = $s;
    }
    return $out;
}

/** Belirtilen servis kimliklerinden bu mesaiye ait ve HÂLÂ aktif olan satırlar. */
function pdks_fis_servis_satirlari_idler(PDO $pdo, int $sid, array $idler): array
{
    $idler = array_values(array_unique(array_filter(array_map('intval', $idler), static fn($x) => $x > 0)));
    if (!$idler || !pdks_servis_tablo_var($pdo, 'daily_session_services')) return [];
    $st = $pdo->prepare('SELECT * FROM daily_session_services WHERE session_id = ? AND is_voided = 0 AND id IN (' . implode(',', array_fill(0, count($idler), '?')) . ') ORDER BY id');
    $st->execute(array_merge([$sid], $idler));
    return $st->fetchAll();
}

/** `pdks_fis_mevcut()` çıktısından iptal edilecek (fiş etiketli) servis satırlarını düşer — önizleme/fark hesabı için. */
function pdks_fis_servis_dus(array $mevcut, array $satirlar): array
{
    foreach ($satirlar as $s) {
        $tur = (string)($s['service_type'] ?? ''); $q = (int)($s['quantity'] ?? 0);
        if (isset($mevcut['servis_toplam'][$tur])) $mevcut['servis_toplam'][$tur] = max(0, (int)$mevcut['servis_toplam'][$tur] - $q);
        if (isset($mevcut['servis_fis'][$tur])) $mevcut['servis_fis'][$tur] = max(0, (int)$mevcut['servis_fis'][$tur] - $q);
    }
    return $mevcut;
}

/** Üstüne yaz yarım kalmışsa (işçi yazıldı, servis iptali/yazımı bitmedi) o toplu işlemin kayıtlı servis iptal listesi. */
function pdks_fis_ustune_bekleyen_servis(PDO $pdo, string $topluId): array
{
    $k = pdks_faz8j_toplu_bul($pdo, $topluId);
    if (!$k) return [];
    return array_values(array_filter(array_map('intval', (array)($k['veri']['ustune_yaz']['servis_iptal_idler'] ?? [])), static fn($x) => $x > 0));
}

/**
 * Servis kimliklerini idempotent iptal eder: zaten iptal edilmiş satır atlanır (başarı sayılır); kesin hakediş vb. hata döner.
 * pdks_servis_iptal() KENDİ transaction'ını açar → işçi transaction'ının DIŞINDA (commit sonrası) çağrılır.
 * @return array{ok:bool, iptal:int, hata?:string}
 */
function pdks_fis_servis_iptal_idler(PDO $pdo, int $sid, array $idler, string $reason, int $user): array
{
    $iptal = 0; $hata = [];
    foreach (pdks_fis_servis_satirlari_idler($pdo, $sid, $idler) as $s) {
        $r = pdks_servis_iptal((int)$s['id'], $sid, $reason, $user, $pdo);
        if (!empty($r['ok'])) { $iptal++; continue; }
        if (str_contains((string)($r['hata'] ?? ''), 'zaten iptal')) continue;
        $hata[] = (string)($r['hata'] ?? 'Servis iptal edilemedi.');
    }
    return $hata ? ['ok' => false, 'iptal' => $iptal, 'hata' => implode(' ', array_unique($hata))] : ['ok' => true, 'iptal' => $iptal];
}

/** Çavuşun geçerli (iptal edilmemiş) ödemesi var mı? Tablo yoksa false. Salt okunur. */
function pdks_fis_odeme_var_mi(PDO $pdo, int $foremanId): bool
{
    if (!pdks_hakedis_tablo_var($pdo, 'foreman_payments')) return false;
    $st = $pdo->prepare("SELECT 1 FROM foreman_payments WHERE foreman_id = ? AND status = 'valid' LIMIT 1");
    $st->execute([$foremanId]);
    return (bool)$st->fetchColumn();
}

/** Dönem kümesinin (YALNIZ aktif olanlar) tip bazlı özeti — sınıflandırıcıdan (kopya mantık YOK). */
function pdks_fis_donem_ozeti(PDO $pdo, array $periodIds): array
{
    $periodIds = array_values(array_unique(array_filter(array_map('intval', $periodIds), static fn($x) => $x > 0)));
    if (!$periodIds) return [];
    $o = [];
    foreach (pdks_faz8b_donem_sorgu($pdo, 'p.id IN (' . implode(',', array_fill(0, count($periodIds), '?')) . ')', $periodIds) as $r) {
        $ad = (string)($r['worker_type_name_snapshot'] ?? '?');
        $f = is_array($r['faz8b'] ?? null) ? $r['faz8b'] : [];
        $o[$ad] ??= ['kisi' => 0, 'tam' => 0, 'yarim' => 0, 'cift' => 0, 'bekliyor' => 0, 'fm_saat' => 0, 'yevmiye' => 0];
        $o[$ad]['kisi']++;
        $y = (int)($f['yevmiye'] ?? 0);
        if ($y > 0) { $o[$ad]['tam']++; $o[$ad]['yevmiye'] += $y; continue; }   // v463: yevmiyeli Rampacı
        $sn = $f['etkin_sinif'] ?? null;
        if ($sn === 'tam') $o[$ad]['tam']++;
        elseif ($sn === 'yarim') $o[$ad]['yarim']++;
        elseif ($sn === 'cift') $o[$ad]['cift']++;
        else $o[$ad]['bekliyor']++;
        $o[$ad]['fm_saat'] += pdks_faz8b_fm_goster($f);
    }
    return $o;
}

/** Plan gruplarının tip bazlı özeti (donem_ozeti ile AYNI biçim) — "YENİ" tarafı. */
function pdks_fis_plan_ozeti(array $plan): array
{
    $o = [];
    foreach (($plan['gruplar'] ?? []) as $g) {
        $ad = (string)($g['tip_ad'] ?? $g['kod'] ?? '?'); $n = (int)$g['adet'];
        $o[$ad] ??= ['kisi' => 0, 'tam' => 0, 'yarim' => 0, 'cift' => 0, 'bekliyor' => 0, 'fm_saat' => 0, 'yevmiye' => 0];
        $o[$ad]['kisi'] += $n;
        $profil = (string)($g['profil'] ?? 'tam');
        if ($profil === 'yarim') $o[$ad]['yarim'] += $n;
        else {
            $o[$ad]['tam'] += $n;
            if ($profil === 'fm') $o[$ad]['fm_saat'] += $n * (int)($g['fm_saat'] ?? 0);
            if ($profil === 'yevmiye') $o[$ad]['yevmiye'] += $n * (int)($g['yevmiye'] ?? 0);
        }
    }
    return $o;
}

/** Özet → okunur satırlar ("Erkek: 12 kişi (12 Tam)"). Kaçışsız düz metin; çağıran h() uygular. */
function pdks_fis_ozet_satirlari(array $oz): array
{
    $s = [];
    foreach ($oz as $ad => $o) {
        $p = [];
        if ($o['tam'] > 0) $p[] = $o['tam'] . ' Tam';
        if ($o['yarim'] > 0) $p[] = $o['yarim'] . ' Yarım';
        if ($o['cift'] > 0) $p[] = $o['cift'] . ' Çift';
        if ($o['bekliyor'] > 0) $p[] = $o['bekliyor'] . ' bekliyor';
        if ($o['fm_saat'] > 0) $p[] = 'FM ' . $o['fm_saat'] . ' sa';
        if ($o['yevmiye'] > 0) $p[] = $o['yevmiye'] . ' yevmiye';
        $s[] = $ad . ': ' . $o['kisi'] . ' kişi' . ($p ? ' (' . implode(', ', $p) . ')' : '');
    }
    return $s;
}

/**
 * Üstüne yaz kapsamı (SALT OKUNUR): mesaideki etkin fiş batch'leri, fiş-dışı aktif dönem sayısı, eski özet, iptal edilecek servisler.
 * Etkin fiş batch'i yoksa null.
 * @return ?array{eski_toplu:string[], eski_fisler:string[], period_ids:int[], fis_aktif:int, fis_disi:int, eski:array, servis:list<array>}
 */
function pdks_fis_ustune_kapsam(PDO $pdo, int $sid, int $aktifDonem, string $fisNo): ?array
{
    $etkin = pdks_fis_etkin_batchler(pdks_fis_oturum_batchleri($pdo, $sid));
    if (!$etkin) return null;
    $tops = array_column($etkin, 'toplu_id'); sort($tops, SORT_STRING);
    $pids = []; $aktif = 0; $nolar = [];
    foreach ($etkin as $b) {
        $pids = array_merge($pids, $b['period_ids']); $aktif += (int)$b['aktif'];
        if ($b['fis_no'] !== '') $nolar[$b['fis_no']] = true;
    }
    $nolar[$fisNo] = true;
    return ['eski_toplu' => $tops, 'eski_fisler' => array_keys($nolar), 'period_ids' => $pids, 'fis_aktif' => $aktif,
            'fis_disi' => max(0, $aktifDonem - $aktif), 'eski' => pdks_fis_donem_ozeti($pdo, $pids),
            'servis' => pdks_fis_mesai_servis_fis($pdo, $sid, array_keys($nolar))];
}

/**
 * pdks_faz8j_toplu_ekle `yazdiktan_sonra` geri çağrısı (AYNI transaction, commit'ten ÖNCE): mesai kilidi altında etkin fiş
 * batch'leri YENİDEN okunur — önizlemedeki kümeyle birebir aynı değilse RuntimeException (tüm tx geri). Eşleşirse eski
 * batch'lerin hâlâ aktif dönemleri pdks_faz8j_void_uygula ile iptal edilir (silinmez) ve her batch için tekil
 * `puantaj_toplu_geri_al` audit'i yazılır (pdks_faz8j_toplu_listele "geri alındı" gösterir). Yeni dönem kimlikleri hariç tutulur.
 */
function pdks_fis_ustune_geri_cagrisi(array $eskiToplu, string $gerekce, ArrayObject $sayac): callable
{
    $eski = array_values(array_unique(array_map('strval', $eskiToplu))); sort($eski, SORT_STRING);
    return function (PDO $pdo, int $sid, array $pids, array $specs, array $oturum, int $user) use ($eski, $gerekce, $sayac): void {
        $depo = (string)$oturum['depo'];
        $guncel = pdks_fis_etkin_batchler(pdks_fis_oturum_batchleri($pdo, $sid));
        $g = array_column($guncel, 'toplu_id'); sort($g, SORT_STRING);
        if ($g !== $eski) throw new RuntimeException('Mesaideki fiş kayıtları önizlemeden sonra değişti — hiçbir şey yazılmadı.');
        $yeni = array_flip(array_map('intval', $pids));
        $reason = mb_substr('Fiş üstüne yazıldı: ' . $gerekce, 0, 500);
        foreach ($guncel as $b) {
            $iptal = [];
            foreach ($b['period_ids'] as $pid) {
                if (isset($yeni[$pid])) continue;
                $p = pdks_faz8j_donem($pdo, $pid, $sid, $depo);
                if (!$p || (int)$p['is_voided'] === 1) continue;
                pdks_faz8j_void_uygula($pdo, $p, $pid, $sid, $reason, $user, ['toplu_id' => $b['toplu_id'], 'ustune_yaz' => true]);
                $iptal[] = $pid;
            }
            if (!$iptal) throw new RuntimeException('İç tutarsızlık: iptal edilecek eski fiş kaydı bulunamadı — hiçbir şey yazılmadı.');
            pdks_faz8j_audit($pdo, $user, 'puantaj_toplu_geri_al', $sid, [], [
                'session_id' => $sid, 'toplu_id' => $b['toplu_id'], 'period_ids' => $iptal, 'iptal_edilen' => count($iptal), 'atlanan' => 0,
                'reason' => $reason, 'voided_at' => date('Y-m-d H:i:s'), 'user_id' => $user, 'ustune_yaz' => true,
            ], 'daily_work_sessions');
            $sayac['ustune_iptal'] = (int)$sayac['ustune_iptal'] + count($iptal);
        }
    };
}

// ── (a) ÇAVUŞUN FİŞ YÜKLEMELERİNİ GERİ AL (sıfırla) ─────────────────────────

const PDKS_FIS_SIFIRLA_GUN_UST = 366;
const PDKS_FIS_KV_SIFIRLA = 'fis_zk_';       // sıfırla onay yükü (token)
const PDKS_FIS_KV_SIFIRLA_SONUC = 'fis_zs_'; // sıfırla sonucu

function pdks_fis_tarih_gecerli(string $t): bool
{
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/D', $t) && ($d = DateTimeImmutable::createFromFormat('!Y-m-d', $t)) && $d->format('Y-m-d') === $t;
}

/**
 * SALT OKUNUR: çavuşun [bas, bit] aralığındaki fiş kaynaklı kayıtlarının dökümü. Her mesai: uygun · kesin (final hakediş) ·
 * baska_depo. Yalnız fiş izi olan (etkin batch ya da `[FIS …]` etiketli aktif servis) mesailer listelenir.
 * @return array{hata:?string, mesailer:list<array>, atlanan:list<array>, toplam:array, fis_nolari:string[], odeme_var:bool, hash:string}
 */
function pdks_fis_sifirla_onizle(PDO $pdo, int $foremanId, string $bas, string $bit, string $depo): array
{
    $s = ['hata' => null, 'mesailer' => [], 'atlanan' => [], 'toplam' => ['mesai' => 0, 'donem' => 0, 'servis' => 0, 'toplu' => 0], 'fis_nolari' => [], 'odeme_var' => false, 'hash' => ''];
    if ($foremanId < 1) { $s['hata'] = 'Çavuş seçilmedi.'; return $s; }
    if (!pdks_fis_tarih_gecerli($bas) || !pdks_fis_tarih_gecerli($bit)) { $s['hata'] = 'Geçerli bir tarih aralığı girin.'; return $s; }
    if ($bas > $bit) { $s['hata'] = 'Başlangıç tarihi bitişten sonra olamaz.'; return $s; }
    if ($bit >= date('Y-m-d')) { $s['hata'] = 'Bitiş tarihi bugünden önce olmalıdır (yalnız geçmiş günler).'; return $s; }
    if ((strtotime($bit) - strtotime($bas)) / 86400 > PDKS_FIS_SIFIRLA_GUN_UST) { $s['hata'] = 'Tarih aralığı en çok ' . PDKS_FIS_SIFIRLA_GUN_UST . ' gün olabilir.'; return $s; }
    $s['odeme_var'] = pdks_fis_odeme_var_mi($pdo, $foremanId);
    $dFold = pdks_fis_fold($depo);
    $st = $pdo->prepare('SELECT id, work_date, depo FROM daily_work_sessions WHERE foreman_id = ? AND work_date BETWEEN ? AND ? ORDER BY work_date ASC, id ASC');
    $st->execute([$foremanId, $bas, $bit]);
    $nolar = []; $kimlik = [];
    foreach ($st->fetchAll() as $o) {
        $sid = (int)$o['id'];
        $etkin = pdks_fis_etkin_batchler(pdks_fis_oturum_batchleri($pdo, $sid));
        $sv = pdks_fis_mesai_servis_fis($pdo, $sid);
        if (!$etkin && !$sv) continue;
        $q = $pdo->prepare('SELECT COUNT(*) FROM daily_worker_work_periods p WHERE p.session_id = ? AND ' . pdks_gunluk_faz8j_etkin_kosul($pdo, 'p'));
        $q->execute([$sid]);
        $aktifToplam = (int)$q->fetchColumn();
        $fisAktif = array_sum(array_column($etkin, 'aktif'));
        $svAdet = array_sum(array_map(static fn($x) => (int)$x['quantity'], $sv));
        $m = ['session_id' => $sid, 'tarih' => (string)$o['work_date'], 'depo' => (string)$o['depo'],
              'fis_nolari' => array_values(array_unique(array_filter(array_column($etkin, 'fis_no'), static fn($x) => $x !== ''))),
              'toplu_idler' => array_column($etkin, 'toplu_id'), 'toplu' => count($etkin), 'donem' => (int)$fisAktif, 'servis' => $svAdet,
              'servis_idler' => array_map(static fn($x) => (int)$x['id'], $sv), 'fis_disi' => max(0, $aktifToplam - (int)$fisAktif), 'durum' => 'uygun', 'neden' => ''];
        if (pdks_fis_fold((string)$o['depo']) !== $dFold) { $m['durum'] = 'baska_depo'; $m['neden'] = 'Mesai başka depoya ait («' . (string)$o['depo'] . '») — o depoyu seçip tekrar deneyin.'; }
        elseif (pdks_faz8j_entitlement($pdo, $sid) === 'final') { $m['durum'] = 'kesin'; $m['neden'] = 'Kesinleşmiş hakediş var — bu gün DEĞİŞTİRİLEMEZ.'; }
        if ($m['durum'] !== 'uygun') { $s['atlanan'][] = $m; continue; }
        $s['mesailer'][] = $m;
        $s['toplam']['mesai']++; $s['toplam']['donem'] += $m['donem']; $s['toplam']['servis'] += $svAdet; $s['toplam']['toplu'] += $m['toplu'];
        foreach ($m['fis_nolari'] as $n) $nolar[$n] = true;
        $kimlik[] = [$sid, $m['toplu_idler'], $m['servis_idler']];
    }
    $s['fis_nolari'] = array_keys($nolar);
    $s['hash'] = substr(hash('sha256', json_encode($kimlik)), 0, 16);
    return $s;
}

/** Aynı istek kimliğiyle sıfırlama daha önce yapılmış mı? (çift gönderim koruması) */
function pdks_fis_sifirla_istek_kayitli(PDO $pdo, string $istekId): bool
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $istekId)) return false;
    $st = $pdo->prepare("SELECT 1 FROM audit_log WHERE action IN ('fis_sifirla', 'fis_sifirla_ozet') AND new_values LIKE ? LIMIT 1");
    $st->execute(['%"istek_id":"' . $istekId . '"%']);
    return (bool)$st->fetchColumn();
}

/**
 * Çavuşun fiş kaynaklı kayıtlarını aralıkta SOFT-iptal eder (dönem: pdks_faz8j_toplu_geri_al · servis: pdks_servis_iptal).
 * Her mesai/batch KENDİ transaction'ında (alt fonksiyonlar kendi tx'lerini açar) → HEP-YA-HİÇ DEĞİL: kısmi başarı raporlanır;
 * yarım kalırsa aynı işlem yeni istek kimliğiyle tekrar edilince kaldığı yerden sürer (idempotent). Kesinleşmiş hakedişli
 * ve başka depodaki mesailer atlanır. Şifre/yetki doğrulaması ÇAĞIRAN sayfadadır (sifre_onay_dogrula).
 * @return array{ok:bool, hata?:string, tekrar?:bool, mesailer:list<array>, atlanan:list<array>, ozet:array}
 */
function pdks_fis_sifirla_uygula(PDO $pdo, int $foremanId, string $bas, string $bit, string $gerekce, string $istekId, int $user, string $depo): array
{
    $sonuc = ['ok' => false, 'mesailer' => [], 'atlanan' => [], 'ozet' => ['mesai' => 0, 'donem' => 0, 'servis' => 0, 'hatali' => 0]];
    if ($e = pdks_faz8j_yetki()) return ['hata' => $e] + $sonuc;
    if (!pdks_faz8j_sema_hazir($pdo)) return ['hata' => 'Faz 8J şeması henüz hazır değil.'] + $sonuc;
    if ($e = pdks_faz8j_aktif_depo_kontrol($depo)) return ['hata' => $e] + $sonuc;
    $gerekce = tr_buyuk(pdks_fis_metin_duz($gerekce, PDKS_FIS_USTUNE_GEREKCE_MAX));
    if ($gerekce === '') return ['hata' => 'Gerekçe zorunludur.'] + $sonuc;
    if (!preg_match('/^[a-f0-9]{32}$/D', $istekId)) return ['hata' => 'Geçersiz istek anahtarı; sayfayı yenileyip tekrar deneyin.'] + $sonuc;
    if (pdks_fis_sifirla_istek_kayitli($pdo, $istekId)) return ['hata' => 'Bu işlem zaten yapılmış (tekrar gönderim).', 'tekrar' => true] + $sonuc;
    $on = pdks_fis_sifirla_onizle($pdo, $foremanId, $bas, $bit, $depo);
    if ($on['hata'] !== null) return ['hata' => $on['hata']] + $sonuc;
    $sonuc['atlanan'] = $on['atlanan'];
    $reason = mb_substr('Fiş yüklemesi geri alındı: ' . $gerekce, 0, 500);
    foreach ($on['mesailer'] as $m) {
        $sid = (int)$m['session_id'];
        $r = ['session_id' => $sid, 'tarih' => $m['tarih'], 'fis_nolari' => $m['fis_nolari'], 'iptal_donem' => 0, 'iptal_servis' => 0, 'toplu_idler' => [], 'hata' => ''];
        try {
            foreach (pdks_fis_etkin_batchler(pdks_fis_oturum_batchleri($pdo, $sid)) as $b) {
                $g = pdks_faz8j_toplu_geri_al($b['toplu_id'], $reason, $user, $pdo);
                if (!empty($g['ok'])) { $r['iptal_donem'] += (int)$g['iptal_edilen']; $r['toplu_idler'][] = $b['toplu_id']; continue; }
                if (str_contains((string)($g['hata'] ?? ''), 'zaten iptal')) continue;
                $r['hata'] = (string)($g['hata'] ?? 'Geri alınamadı.');
                break;
            }
            if ($r['hata'] === '') {
                $ids = array_map(static fn($x) => (int)$x['id'], pdks_fis_mesai_servis_fis($pdo, $sid));
                $sv = pdks_fis_servis_iptal_idler($pdo, $sid, $ids, $reason, $user);
                $r['iptal_servis'] = (int)$sv['iptal'];
                if (empty($sv['ok'])) $r['hata'] = (string)$sv['hata'];
            }
        } catch (Throwable $x) {
            error_log('[pdks_fis_sifirla_uygula] ' . get_class($x));
            $r['hata'] = 'Teknik bir hata oluştu; aynı işlemi tekrar çalıştırarak kalan kısmı tamamlayabilirsiniz.';
        }
        try {
            pdks_faz8j_audit($pdo, $user, 'fis_sifirla', $sid, [], [
                'session_id' => $sid, 'foreman_id' => $foremanId, 'tarih' => $m['tarih'], 'istek_id' => $istekId, 'toplu_idler' => $r['toplu_idler'],
                'fis_nolari' => $m['fis_nolari'], 'iptal_donem' => $r['iptal_donem'], 'iptal_servis' => $r['iptal_servis'], 'reason' => $gerekce,
                'durum' => $r['hata'] === '' ? 'tamam' : 'hata',
            ], 'daily_work_sessions');
        } catch (Throwable $x) {
            error_log('[pdks_fis_sifirla_uygula audit] ' . get_class($x));
        }
        $sonuc['mesailer'][] = $r;
        $sonuc['ozet']['mesai']++; $sonuc['ozet']['donem'] += $r['iptal_donem']; $sonuc['ozet']['servis'] += $r['iptal_servis'];
        if ($r['hata'] !== '') $sonuc['ozet']['hatali']++;
    }
    try {
        pdks_faz8j_audit($pdo, $user, 'fis_sifirla_ozet', $foremanId, [], [
            'foreman_id' => $foremanId, 'bas' => $bas, 'bit' => $bit, 'istek_id' => $istekId, 'reason' => $gerekce,
            'mesai' => $sonuc['ozet']['mesai'], 'iptal_donem' => $sonuc['ozet']['donem'], 'iptal_servis' => $sonuc['ozet']['servis'],
            'hatali' => $sonuc['ozet']['hatali'], 'atlanan' => count($on['atlanan']),
        ], 'foremen');
    } catch (Throwable $x) {
        error_log('[pdks_fis_sifirla_uygula ozet] ' . get_class($x));
    }
    $sonuc['ok'] = true;
    return $sonuc;
}

/** Sıfırla onay yükünü oturuma + hks_kv yedeğine koyar (32 hex token; kullanıcı + depo + TTL'e bağlı). */
function pdks_fis_sifirla_token_olustur(array $yuk): string
{
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) @session_start();
    $t = bin2hex(random_bytes(16));
    $kayit = ['t' => time(), 'uid' => pdks_fis_kullanici_id(), 'depo' => (string)(function_exists('active_depot') ? active_depot() : '')] + $yuk;
    $_SESSION['fis_sifirla'] ??= [];
    $_SESSION['fis_sifirla'][$t] = $kayit;
    while (count($_SESSION['fis_sifirla']) > 3) { reset($_SESSION['fis_sifirla']); unset($_SESSION['fis_sifirla'][key($_SESSION['fis_sifirla'])]); }
    pdks_fis_kv_yaz(PDKS_FIS_KV_SIFIRLA, $t, $kayit);
    return $t;
}

/** Token'ı çözer (biçim, TTL, kullanıcı + depo); yoksa null. $neden: bicim | yok | sure | kullanici | depo. */
function pdks_fis_sifirla_token_al(string $token, ?string &$neden = null): ?array
{
    $neden = null;
    if (!preg_match('/^[a-f0-9]{32}$/D', $token)) { $neden = 'bicim'; return null; }
    $v = $_SESSION['fis_sifirla'][$token] ?? null;
    if (!is_array($v)) {
        $v = pdks_fis_kv_oku(PDKS_FIS_KV_SIFIRLA, $token);
        if ($v === null) { $neden = 'yok'; return null; }
    }
    if (time() - (int)($v['t'] ?? 0) > PDKS_FIS_TOKEN_TTL) { pdks_fis_sifirla_token_sil($token); $neden = 'sure'; return null; }
    if ((int)($v['uid'] ?? -1) !== pdks_fis_kullanici_id()) { $neden = 'kullanici'; return null; }
    if ((string)($v['depo'] ?? '') !== (string)(function_exists('active_depot') ? active_depot() : '')) { $neden = 'depo'; return null; }
    return $v;
}

function pdks_fis_sifirla_token_sil(string $token): void
{
    unset($_SESSION['fis_sifirla'][$token]);
    pdks_fis_kv_sil(PDKS_FIS_KV_SIFIRLA, $token);
}

// ── ETKİLENEN FİŞLER RAPORU (salt okunur) ──────────────────────────────────

/**
 * Yazılmış fişleri (audit `fis_yukle`) tarih/çavuş/«Yarım > 0» süzgecinden geçirir; her fiş için dönem tablosundan TİP
 * KIRILIMI (Yarım kararı verilen / bekleyen dönemler tip adına göre), «Erkek Yarım > 0» ise ✱ bayrağı (eski «12+1 = Tam + Yarım»
 * yorumundan kalma olası yanlış), durum (aktif · geri alındı · kesin hakedişli). YAZMA YOK.
 * @return list<array>
 */
function pdks_fis_etkilenen_rapor(PDO $pdo, ?int $foremanId, string $bas, string $bit, bool $yalnizYarim = true, bool $geriAlinanGizle = false, int $limit = 500): array
{
    if (!pdks_gunluk_tablo_var($pdo, 'audit_log')) return [];
    $st = $pdo->query("SELECT id, record_id, new_values, created_at FROM audit_log WHERE module = 'daily_work_sessions' AND action = 'fis_yukle' ORDER BY id DESC LIMIT 5000");
    $erkekAd = (string)(pdks_gunluk_tip_kayit()['ERKEK']['ad'] ?? 'Erkek');
    $topluCache = []; $cavusCache = []; $out = [];
    foreach ($st->fetchAll() as $r) {
        $nv = json_decode((string)$r['new_values'], true);
        if (!is_array($nv)) continue;
        $tarih = (string)($nv['tarih'] ?? '');
        if ($tarih === '' || $tarih < $bas || $tarih > $bit) continue;
        $cid = (int)($nv['foreman_id'] ?? 0);
        if ($foremanId !== null && $cid !== $foremanId) continue;
        $yarim = (int)($nv['yarim'] ?? 0);
        if ($yalnizYarim && $yarim < 1) continue;
        $sid = (int)$r['record_id']; $tid = (string)($nv['toplu_id'] ?? '');
        $topluCache[$sid] ??= pdks_faz8j_toplu_listele($sid, $pdo);
        $t = null;
        foreach ($topluCache[$sid] as $x) if ($x['toplu_id'] === $tid) { $t = $x; break; }
        $geri = $t ? (bool)$t['geri_alindi'] : false;
        if ($geriAlinanGizle && $geri) continue;
        $tip = []; $erkekYarim = false;
        if ($t && $t['period_ids'] && !$geri) {
            foreach (pdks_faz8b_donem_sorgu($pdo, 'p.id IN (' . implode(',', array_fill(0, count($t['period_ids']), '?')) . ')', $t['period_ids']) as $d) {
                $f = is_array($d['faz8b'] ?? null) ? $d['faz8b'] : [];
                if (($f['etkin_sinif'] ?? null) === 'yarim' || !empty($f['sinif_onayi_gerekli'])) {
                    $ad = (string)($d['worker_type_name_snapshot'] ?? '?');
                    $tip[$ad] = ($tip[$ad] ?? 0) + 1;
                    if (pdks_gunluk_tip_kod_adindan($ad) === 'ERKEK') $erkekYarim = true;
                }
            }
        }
        if (!isset($cavusCache[$cid])) {
            $q = $pdo->prepare('SELECT code, name FROM foremen WHERE id = ?');
            $q->execute([$cid]);
            $c = $q->fetch() ?: null;
            $cavusCache[$cid] = $c ? ((string)$c['code'] . ' · ' . (string)$c['name']) : ('#' . $cid);
        }
        $durum = $geri ? 'geri' : (pdks_faz8j_entitlement($pdo, $sid) === 'final' ? 'kesin' : 'aktif');
        $out[] = ['fis_no' => (string)($nv['fis_no'] ?? ''), 'rev' => (int)($nv['rev'] ?? 0), 'tarih' => $tarih, 'cavus_id' => $cid, 'cavus' => $cavusCache[$cid],
                  'session_id' => $sid, 'toplu_id' => $tid, 'yarim' => $yarim, 'yarim_tip' => $tip, 'erkek_yarim' => $erkekYarim, 'durum' => $durum,
                  'ustune' => !empty($nv['ustune_yaz']), 'created_at' => (string)$r['created_at']];
        if (count($out) >= $limit) break;
    }
    usort($out, static fn($a, $b) => [$b['tarih'], $b['fis_no']] <=> [$a['tarih'], $a['fis_no']]);
    return $out;
}
