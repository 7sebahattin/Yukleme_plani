<?php
// =========================================================
// config/puantaj_giris_kimlik.php — Puantaj Girişi › kişi KİMLİK bilgileri + Kişiler listesi dışa aktarımı (v620)
//
// Kişiye 4 alan: `tc` (VARCHAR(11)), `dogum_tarihi` (DATE), `cinsiyet` (VARCHAR(1): K | E), `medeni_hal` (VARCHAR(10): bekar | evli | bosanmis | dul).
// Kolonlar YALNIZ migrate.php › Puantaj Girişi kartından (pg_migrate) eklenir; dördü birden yoksa kimlik arayüzü tamamen gizlidir.
// GÖRÜNÜRLÜK: yalnız Kişiler görünümü (liste + kişi penceresi), Kişiler Excel/CSV/yazdır ve Excel güncelleme listesi.
// Puantaj ızgarası, puantaj Excel'i ve puantaj yazdırması kimlik bilgisi GÖSTERMEZ (sahip kararı: «puantaja yansıtma»).
// Kapılar (yönetici her zaman açık; diğer roller Roller › Personel Takibi › Aylık puantaj çizelgesi; VARSAYILAN KAPALI, eski izinden türetilmez):
//   pg_kimlik_can()   = attendance.monthly_timesheet.kimlik    (gör + düzenle)
//   pg_kisi_disa_can() = attendance.monthly_timesheet.kisi_disa (Kişiler: Excel indir / yazdır / güncelleme listesi; Excel ayrıca reports.export)
// Audit'e kimlik DEĞERİ yazılmaz (yalnız değişen alan adları / sayılar). Saf fonksiyonlar DB/oturum bilmez → smoke testi.
// =========================================================
declare(strict_types=1);

/** Kimlik kolonları ve DDL tanımları (sıra = ekran/Excel sırası). */
function pg_kimlik_kolonlari(): array
{
    return [
        'tc'           => 'VARCHAR(11) NULL DEFAULT NULL',
        'dogum_tarihi' => 'DATE NULL DEFAULT NULL',
        'cinsiyet'     => 'VARCHAR(1) NULL DEFAULT NULL',
        'medeni_hal'   => 'VARCHAR(10) NULL DEFAULT NULL',
    ];
}

/** Alan → görünen başlık. */
function pg_kimlik_basliklari(): array
{
    return ['tc' => 'TC Kimlik No', 'dogum_tarihi' => 'Doğum Tarihi', 'cinsiyet' => 'Cinsiyet', 'medeni_hal' => 'Medeni Hal'];
}

function pg_cinsiyetler(): array
{
    return ['K' => 'Kadın', 'E' => 'Erkek'];
}

function pg_medeni_haller(): array
{
    return ['bekar' => 'Bekâr', 'evli' => 'Evli', 'bosanmis' => 'Boşanmış', 'dul' => 'Dul'];
}

/** Serbest metin → karşılaştırma anahtarı (TR duyarsız, şapka atılır, harf/rakam dışı boşluk). */
function pg_kimlik_kat(string $s): string
{
    $s = strtr($s, ['İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's', 'Ç' => 'c', 'ç' => 'c', 'Ğ' => 'g', 'ğ' => 'g', 'Ö' => 'o', 'ö' => 'o', 'Ü' => 'u', 'ü' => 'u', 'Â' => 'a', 'â' => 'a', 'Î' => 'i', 'î' => 'i', 'Û' => 'u', 'û' => 'u']);
    $s = mb_strtolower($s, 'UTF-8');
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s) ?? '');
}

/**
 * TC Kimlik No: 11 rakam, ilk hane 0 değil, 10. ve 11. hane kontrol algoritması tutmalı. '' = yok (geçerli).
 * @return array{ok:bool,deger:string,hata:?string}
 */
function pg_tc_dogrula($v): array
{
    if ($v === null) return ['ok' => true, 'deger' => '', 'hata' => null];
    if (is_int($v)) $v = (string)$v;
    if (!is_string($v)) return ['ok' => false, 'deger' => '', 'hata' => 'Geçersiz TC kimlik no.'];
    $t = (string)preg_replace('/[\s\x{00A0}\.\-]+/u', '', $v);
    if ($t === '') return ['ok' => true, 'deger' => '', 'hata' => null];
    if (!preg_match('/^[1-9][0-9]{10}$/', $t)) return ['ok' => false, 'deger' => '', 'hata' => 'TC kimlik no 11 rakam olmalı ve 0 ile başlamamalıdır.'];
    $d = array_map('intval', str_split($t));
    $tek = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
    $cift = $d[1] + $d[3] + $d[5] + $d[7];
    $h10 = (($tek * 7 - $cift) % 10 + 10) % 10;
    $h11 = (array_sum(array_slice($d, 0, 10))) % 10;
    if ($d[9] !== $h10 || $d[10] !== $h11) return ['ok' => false, 'deger' => '', 'hata' => 'TC kimlik no kontrol haneleri tutmuyor; numarayı kontrol edin.'];
    return ['ok' => true, 'deger' => $t, 'hata' => null];
}

/**
 * Doğum tarihi: YYYY-MM-DD · GG.AA.YYYY · GG/AA/YYYY · GG-AA-YYYY (gün/ay tek haneli olabilir) ya da Excel gün seri no (5 haneli tam sayı; 1899-12-30 tabanlı).
 * Aralık 1900-01-01 … bugün. Saklama 'YYYY-MM-DD'; '' = yok (geçerli).
 * @return array{ok:bool,deger:string,hata:?string}
 */
function pg_dogum_dogrula($v, ?string $bugun = null): array
{
    if ($v === null) return ['ok' => true, 'deger' => '', 'hata' => null];
    if (is_int($v) || is_float($v)) $v = (string)$v;
    if (!is_string($v)) return ['ok' => false, 'deger' => '', 'hata' => 'Geçersiz doğum tarihi.'];
    $s = trim($v);
    if ($s === '') return ['ok' => true, 'deger' => '', 'hata' => null];
    $y = $m = $d = 0;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T]00:00(?::00)?)?$/', $s, $x)) { $y = (int)$x[1]; $m = (int)$x[2]; $d = (int)$x[3]; }
    elseif (preg_match('/^(\d{1,2})[\.\/\-](\d{1,2})[\.\/\-](\d{4})(?: 00:00(?::00)?)?$/', $s, $x)) { $d = (int)$x[1]; $m = (int)$x[2]; $y = (int)$x[3]; }
    elseif (preg_match('/^\d{5}(?:\.0+)?$/', $s)) {   // Excel gün seri no (tarih hücresi; 5 hane = 1927-05-18 sonrası — «1990» gibi yalnız yıl RED)
        $n = (int)$s;
        $t = (new DateTimeImmutable('1899-12-30'))->modify('+' . $n . ' days');
        $y = (int)$t->format('Y'); $m = (int)$t->format('n'); $d = (int)$t->format('j');
    } else {
        return ['ok' => false, 'deger' => '', 'hata' => 'Doğum tarihi anlaşılamadı (ör. 31.12.1990).'];
    }
    if (!checkdate($m, $d, $y)) return ['ok' => false, 'deger' => '', 'hata' => 'Doğum tarihi geçerli bir gün değil.'];
    $iso = sprintf('%04d-%02d-%02d', $y, $m, $d);
    $bugun = $bugun ?? date('Y-m-d');
    if ($iso < '1900-01-01' || $iso > $bugun) return ['ok' => false, 'deger' => '', 'hata' => 'Doğum tarihi 1900 ile bugün arasında olmalıdır.'];
    return ['ok' => true, 'deger' => $iso, 'hata' => null];
}

/** Cinsiyet: K/Kadın/Bayan · E/Erkek/Bay (TR duyarsız). '' = yok. @return array{ok:bool,deger:string,hata:?string} */
function pg_cinsiyet_dogrula($v): array
{
    if ($v === null) return ['ok' => true, 'deger' => '', 'hata' => null];
    if (!is_string($v)) return ['ok' => false, 'deger' => '', 'hata' => 'Geçersiz cinsiyet.'];
    $k = pg_kimlik_kat($v);
    if ($k === '') return ['ok' => true, 'deger' => '', 'hata' => null];
    if (in_array($k, ['k', 'kadin', 'bayan', 'kiz', 'f', 'female'], true)) return ['ok' => true, 'deger' => 'K', 'hata' => null];
    if (in_array($k, ['e', 'erkek', 'bay', 'm', 'male'], true)) return ['ok' => true, 'deger' => 'E', 'hata' => null];
    return ['ok' => false, 'deger' => '', 'hata' => 'Cinsiyet Kadın ya da Erkek olmalıdır.'];
}

/** Medeni hal: Bekâr · Evli · Boşanmış · Dul (TR duyarsız; kodlar da kabul). '' = yok. @return array{ok:bool,deger:string,hata:?string} */
function pg_medeni_dogrula($v): array
{
    if ($v === null) return ['ok' => true, 'deger' => '', 'hata' => null];
    if (!is_string($v)) return ['ok' => false, 'deger' => '', 'hata' => 'Geçersiz medeni hal.'];
    $k = pg_kimlik_kat($v);
    if ($k === '') return ['ok' => true, 'deger' => '', 'hata' => null];
    $es = ['bekar' => 'bekar', 'evli' => 'evli', 'bosanmis' => 'bosanmis', 'bosanmis kisi' => 'bosanmis', 'dul' => 'dul', 'single' => 'bekar', 'married' => 'evli'];
    if (isset($es[$k])) return ['ok' => true, 'deger' => $es[$k], 'hata' => null];
    return ['ok' => false, 'deger' => '', 'hata' => 'Medeni hal Bekâr, Evli, Boşanmış ya da Dul olmalıdır.'];
}

/** Tek alan doğrulayıcı (alan adı beyaz listede değilse hata). */
function pg_kimlik_alan_dogrula(string $alan, $v, ?string $bugun = null): array
{
    return match ($alan) {
        'tc' => pg_tc_dogrula($v),
        'dogum_tarihi' => pg_dogum_dogrula($v, $bugun),
        'cinsiyet' => pg_cinsiyet_dogrula($v),
        'medeni_hal' => pg_medeni_dogrula($v),
        default => ['ok' => false, 'deger' => '', 'hata' => 'Geçersiz alan.'],
    };
}

/** Saklanan değer → ekranda görünen ('1990-02-01' → '01.02.1990', 'K' → 'Kadın', 'evli' → 'Evli'). */
function pg_kimlik_goster(string $alan, ?string $deger): string
{
    $d = (string)$deger;
    if ($d === '') return '';
    return match ($alan) {
        'dogum_tarihi' => preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) ? $m[3] . '.' . $m[2] . '.' . $m[1] : '',
        'cinsiyet' => pg_cinsiyetler()[$d] ?? '',
        'medeni_hal' => pg_medeni_haller()[$d] ?? '',
        default => $d,
    };
}

// ── Kolon + kapı ────────────────────────────────────────────

/** Dört kimlik kolonu da var mı? (Yalnız true önbelleğe alınır; yoksa kimlik arayüzü tamamen gizlenir.) */
function pg_kimlik_kolon_var(PDO $pdo): bool
{
    static $var = [];
    $k = spl_object_id($pdo);
    if (isset($var[$k])) return true;
    try {
        $pdo->query('SELECT ' . implode(', ', array_keys(pg_kimlik_kolonlari())) . ' FROM puantaj_giris_kisiler LIMIT 0');
        return $var[$k] = true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Kimlik bilgilerini görme/düzenleme kapısı (Roller › Aylık puantaj çizelgesi › «Kimlik bilgileri»; varsayılan KAPALI). */
function pg_kimlik_can(): bool
{
    return function_exists('role_pdks_can') && role_pdks_can('monthly_timesheet', 'kimlik');
}

/** Kişiler listesini dışarı verme kapısı: Excel indir / Yazdır / Excel güncelleme listesi (varsayılan KAPALI). Excel kolları ayrıca reports.export ister. */
function pg_kisi_disa_can(): bool
{
    return function_exists('role_pdks_can') && role_pdks_can('monthly_timesheet', 'kisi_disa');
}

// ── Kişiler listesi: tek sütun tanımı (ekran tablosu · Excel/CSV · yazdır · güncelleme listesi) ──

/**
 * Sütun anahtarları sırayla: id · ad · [tc · dogum_tarihi · cinsiyet · medeni_hal] · gorev · [iban] · [cavus] (+ $durumGun: durum · gun).
 * @return list<array{k:string,baslik:string,tip:string}>
 */
function pg_kisi_sutunlar(bool $kimlik, bool $iban, bool $cavus, bool $durumGun = true): array
{
    $s = [['k' => 'id', 'baslik' => 'ID', 'tip' => 'tamsayi'], ['k' => 'ad', 'baslik' => 'Ad Soyad', 'tip' => 'metin']];
    if ($kimlik) foreach (pg_kimlik_basliklari() as $alan => $b) $s[] = ['k' => $alan, 'baslik' => $b, 'tip' => $alan === 'dogum_tarihi' ? 'tarih' : 'metin'];
    $s[] = ['k' => 'gorev', 'baslik' => 'Görev', 'tip' => 'metin'];
    if ($iban) $s[] = ['k' => 'iban', 'baslik' => 'IBAN', 'tip' => 'metin'];
    if ($cavus) $s[] = ['k' => 'cavus', 'baslik' => 'Çavuş', 'tip' => 'metin'];
    if ($durumGun) { $s[] = ['k' => 'durum', 'baslik' => 'Durum', 'tip' => 'metin']; $s[] = ['k' => 'gun', 'baslik' => 'Gün Kaydı', 'tip' => 'tamsayi']; }
    return $s;
}

/** Bir kişinin sütun değeri (gösterim biçiminde: tarih GG.AA.YYYY, IBAN 4'lü grup, cinsiyet/medeni hal adıyla). */
function pg_kisi_deger(array $k, string $anahtar)
{
    return match ($anahtar) {
        'id' => (int)$k['id'],
        'ad' => (string)$k['ad'],
        'gorev' => (string)($k['gorev'] ?? ''),
        'iban' => pg_iban_goster((string)($k['iban'] ?? '')),
        'cavus' => (string)($k['cavus'] ?? ''),
        'durum' => (int)($k['aktif'] ?? 1) === 1 ? 'Aktif' : 'Pasif',
        'gun' => (int)($k['gun'] ?? 0),
        'tc', 'dogum_tarihi', 'cinsiyet', 'medeni_hal' => pg_kimlik_goster($anahtar, (string)($k[$anahtar] ?? '')),
        default => '',
    };
}

/** Kişiler dışa aktarım satırları (ekranla AYNI süzgeç sonucu). @return list<list<int|string>> */
function pg_kisi_disa_satirlar(array $kisiler, array $sutunlar): array
{
    $out = [];
    foreach ($kisiler as $k) {
        $r = [];
        foreach ($sutunlar as $s) $r[] = pg_kisi_deger($k, $s['k']);
        $out[] = $r;
    }
    return $out;
}

/** Kişiler XLSX sayfası (xlsx_olustur biçimi). */
function pg_kisi_xlsx_sayfa(array $kisiler, array $sutunlar, string $aciklama = ''): array
{
    return [
        'ad' => 'Kişiler',
        'baslik' => 'Puantaj Girişi — Kişiler',
        'aciklama' => $aciklama,
        'sutunlar' => array_map(static fn($s) => ['baslik' => $s['baslik'], 'tip' => $s['tip']], $sutunlar),
        'satirlar' => pg_kisi_disa_satirlar($kisiler, $sutunlar),
        'toplam' => false,
    ];
}
