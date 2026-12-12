<?php
// =========================================================
// tools/sebo_kopru/kopru_lib.php — SEBO köprü ajanı çekirdeği (Faz 1: YALNIZ OKUR)
//
// SEBO ağındaki makinede çalışır: Firebird sunucusundan (yerel ağ / localhost) referans kartlarını ve palet fişlerindeki
// kullanım sayılarını SALT-OKUNUR adaptörle (config/sebo_firebird.php) okur, siteye (sebo_kopru.php) imzalı HTTPS ile gönderir.
// Firebird'e YAZMAZ; site komutu "dur" ise Firebird'e hiç bağlanmaz, yalnız nabız atar.
// Durum dosyası (sayaç + satır özetleri) ajanın veri klasöründedir; anahtar/parola günlüğe yazılmaz.
// =========================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Paket kurulumunda kütüphaneler lib/ altında; depodan çalışırken config/ altında.
foreach (['sebo_firebird.php', 'sebo_senkron.php'] as $__f) {
    $__yol = is_file(__DIR__ . '/lib/' . $__f) ? __DIR__ . '/lib/' . $__f : __DIR__ . '/../../config/' . $__f;
    require_once $__yol;
}
unset($__f, $__yol);

const SEBO_AJAN_SURUM = '1.0.0';
const SEBO_AJAN_TURLER = ['cari', 'stok', 'ambalaj', 'palet', 'sube', 'kullanici'];
const SEBO_AJAN_TAM_ARALIK_SN = 86400;      // günde bir tam gönderim (uzlaştırma)

/**
 * Ajan ayarı: SEBO bağlantısı (sebo_ayar_yukle — aynı dosyadan) + köprü ayarları.
 * Dosya repo DIŞINDA bir PHP dosyası: return ['site_url' => 'https://…/sebo_kopru.php', 'anahtar' => '…', 'host' => 'localhost', 'db' => 'D:\…\X.FDB', 'user' => '…', 'pass' => '…'];
 * @return array{site_url:string,anahtar:string,veri_klasoru:string,ca_dosyasi:string,fb:array<string,string>}
 */
function ajan_ayar_yukle(string $dosya): array
{
    if ($dosya === '' || !is_file($dosya)) throw new SeboHata(SeboHata::AYAR, 'Ayar dosyası bulunamadı (ayar.ornek.php → ayar.php olarak kopyalayıp doldurun).');
    $fb = sebo_ayar_yukle(['SEBO_CONFIG' => $dosya]);   // repo içindeyse reddeder
    $d = (static fn(string $f): mixed => require $f)($dosya);
    $url = trim((string)($d['site_url'] ?? ''));
    $yerelHttp = (bool)preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?/#', $url);
    if (!preg_match('#^https://[^\s/]+/\S*$#', $url) && !$yerelHttp) throw new SeboHata(SeboHata::AYAR, 'site_url https:// ile başlamalı (ör. https://asya.scai.tr/sebo_kopru.php).');
    $anahtar = trim((string)($d['anahtar'] ?? ''));
    if (strlen($anahtar) < 32) throw new SeboHata(SeboHata::AYAR, 'anahtar eksik (SEBO Eşleme › Köprü sekmesinde üretilen anahtarı yapıştırın).');
    if ($fb['host'] === '' && empty($d['gomulu_izin'])) {
        throw new SeboHata(SeboHata::AYAR, 'host boş: canlı FDB dosyası doğrudan açılmaz; Firebird sunucusu üzerinden bağlanın (host = localhost ya da sunucu adı).');
    }
    $veri = trim((string)($d['veri_klasoru'] ?? '')) ?: dirname($dosya);
    if (!is_dir($veri) && !@mkdir($veri, 0700, true)) throw new SeboHata(SeboHata::AYAR, 'veri_klasoru oluşturulamadı.');
    return ['site_url' => $url, 'anahtar' => $anahtar, 'veri_klasoru' => $veri, 'ca_dosyasi' => trim((string)($d['ca_dosyasi'] ?? '')), 'fb' => $fb];
}

/** Varsayılan ayar dosyası: SEBO_KOPRU_AYAR → %LOCALAPPDATA%\SeboKopru\ayar.php → ~/.sebo_kopru/ayar.php */
function ajan_varsayilan_ayar(): string
{
    $e = (string)(getenv('SEBO_KOPRU_AYAR') ?: '');
    if ($e !== '') return $e;
    $la = (string)(getenv('LOCALAPPDATA') ?: '');
    if ($la !== '') return $la . DIRECTORY_SEPARATOR . 'SeboKopru' . DIRECTORY_SEPARATOR . 'ayar.php';
    return rtrim((string)(getenv('HOME') ?: sys_get_temp_dir()), '/') . '/.sebo_kopru/ayar.php';
}

function ajan_metin(mixed $v): string
{
    return $v === null ? '' : trim((string)$v);
}

/** Ham SEBO kart satırları → site sözleşmesi (config/sebo_kopru_core.php › sebo_kart_satir_normal). @return list<array<string,mixed>> */
function ajan_kart_satirlari(string $tur, array $ham): array
{
    $o = [];
    foreach ($ham as $r) {
        if ($tur === 'kullanici') {
            $u = ajan_metin($r['USER_NAME'] ?? '');
            if ($u === '') continue;
            $o[$u] = ['anahtar' => $u, 'ref' => null, 'kod' => $u, 'ad' => $u, 'tip' => null, 'pasif' => false, 'agirlik' => null, 'ek' => []];
            continue;
        }
        $ref = $r['REF'] ?? null;
        if ($ref === null || !ctype_digit((string)$ref)) continue;
        $ek = [];
        foreach (['GRUP_KODU' => 'grup_kodu', 'YABANCI_ADI' => 'yabanci_adi', 'OZEL_KODU' => 'ozel_kodu', 'STOK_REF' => 'stok_ref'] as $k => $a) {
            $v = ajan_metin($r[$k] ?? null);
            if ($v !== '') $ek[$a] = $v;
        }
        $o[(string)$ref] = [
            'anahtar' => (string)$ref,
            'ref'     => (int)$ref,
            'kod'     => ajan_metin($r['KODU'] ?? ''),
            'ad'      => ajan_metin($r['ADI'] ?? ''),
            'tip'     => isset($r['TIP_REF']) && is_numeric($r['TIP_REF']) ? (int)$r['TIP_REF'] : null,
            'pasif'   => (int)($r['PASIF'] ?? 0) !== 0,
            'agirlik' => isset($r['AGIRLIK']) && is_numeric($r['AGIRLIK']) ? round((float)$r['AGIRLIK'], 3) : null,
            'ek'      => $ek,
        ];
    }
    ksort($o, SORT_STRING);
    return array_values($o);
}

/** @return list<array{tur:string,anahtar:string,rol:string,say:int,son:string}> */
function ajan_kullanim_satirlari(array $ham): array
{
    $o = [];
    foreach ($ham as $r) {
        $tur = (string)($r['TUR'] ?? '');
        $k = ajan_metin($r['REF'] ?? null);
        if ($k === '' || !in_array($tur, SEBO_AJAN_TURLER, true)) continue;
        $son = substr(ajan_metin($r['SON'] ?? ''), 0, 10);
        $o[] = ['tur' => $tur, 'anahtar' => $k, 'rol' => (string)($r['ROL'] ?? 'palet_fisi'), 'say' => (int)($r['SAY'] ?? 0),
                'son' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $son) ? $son : ''];
    }
    usort($o, static fn(array $a, array $b): int => [$a['tur'], $a['rol'], $a['anahtar']] <=> [$b['tur'], $b['rol'], $b['anahtar']]);
    return $o;
}

function ajan_satir_ozeti(array $s): string
{
    return sha1((string)json_encode($s, JSON_UNESCAPED_UNICODE));
}

/** Ajanın kalıcı durumu (JSON dosyası; atomik yazım). */
final class AjanDurum
{
    /** @var array{sayac:int,ozet:array<string,array<string,string>>,son_tam:array<string,int>,kullanim_ozet:string,kullanim_zaman:int} */
    public array $v = ['sayac' => 0, 'ozet' => [], 'son_tam' => [], 'kullanim_ozet' => '', 'kullanim_zaman' => 0];

    public function __construct(private readonly string $dosya)
    {
        if (is_file($dosya)) {
            $d = json_decode((string)file_get_contents($dosya), true);
            if (is_array($d)) $this->v = array_replace($this->v, $d);
        }
    }

    public function kaydet(): void
    {
        $tmp = $this->dosya . '.tmp';
        file_put_contents($tmp, (string)json_encode($this->v, JSON_UNESCAPED_UNICODE), LOCK_EX);
        if (!@rename($tmp, $this->dosya)) { @unlink($this->dosya); rename($tmp, $this->dosya); }
    }

    /** Kesin artan sayaç (ms zamanı ya da öncekinin bir fazlası) — göndermeden ÖNCE diske yazılır. */
    public function sonrakiSayac(int $simdiMs): int
    {
        $this->v['sayac'] = max((int)$this->v['sayac'] + 1, $simdiMs);
        $this->kaydet();
        return (int)$this->v['sayac'];
    }
}

/** Siteye istek hatası (ağ / HTTP / sözleşme). */
final class AjanSiteHatasi extends RuntimeException
{
    public function __construct(string $mesaj, public readonly int $httpKod = 0, public readonly string $neden = '')
    {
        parent::__construct($mesaj);
    }
}

/**
 * Bir "tur": nabız → (çalış ise) kartlar → kullanım → (tam istendiyse) tam_bitti.
 * $gonderici: fn(string $govde, array<string,string> $basliklar): array{kod:int,govde:string}
 */
final class KopruAjani
{
    /** @var callable(string,array<string,string>):array{kod:int,govde:string} */
    private $gonderici;
    /** @var callable():float */
    private $saat;
    /** @var callable(string):void */
    private $log;
    /** @var array<string,mixed> */
    private array $son = ['fb' => '', 'hata_kategori' => ''];

    public function __construct(
        #[\SensitiveParameter] private readonly string $anahtar,
        private readonly SeboKartKaynagi $kaynak,
        callable $gonderici,
        private readonly AjanDurum $durum,
        ?callable $saat = null,
        ?callable $log = null,
    ) {
        $this->gonderici = $gonderici;
        $this->saat = $saat ?? static fn(): float => microtime(true);
        $this->log = $log ?? static function (string $m): void {};
    }

    /** @return array<string,mixed> site yanıtı */
    public function istek(array $veri): array
    {
        $govde = (string)json_encode($veri, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $zaman = (int)floor(($this->saat)());
        $sayac = $this->durum->sonrakiSayac((int)floor(($this->saat)() * 1000));
        $baslik = [
            'X-Sebo-Zaman' => (string)$zaman,
            'X-Sebo-Sayac' => (string)$sayac,
            'X-Sebo-Imza'  => sebo_kopru_imza($this->anahtar, $zaman, $sayac, $govde),
        ];
        $r = ($this->gonderici)($govde, $baslik);
        $y = json_decode((string)($r['govde'] ?? ''), true);
        if (($r['kod'] ?? 0) !== 200 || !is_array($y) || empty($y['ok'])) {
            $neden = is_array($y) ? (string)($y['hata'] ?? '') : '';
            $mesaj = is_array($y) ? (string)($y['mesaj'] ?? '') : 'yanıt JSON değil';
            throw new AjanSiteHatasi('Site isteği reddetti (' . ($veri['islem'] ?? '?') . ', HTTP ' . (int)($r['kod'] ?? 0) . ($neden !== '' ? ", $neden" : '') . '): ' . mb_substr($mesaj, 0, 200), (int)($r['kod'] ?? 0), $neden);
        }
        return $y;
    }

    /** @return array{komut:string,aralik_sn:int,ozet:array<string,mixed>} */
    public function tur(): array
    {
        $bas = ($this->saat)();
        $nabiz = $this->istek(['islem' => 'nabiz', 'surum' => SEBO_AJAN_SURUM, 'durum' => $this->son + ['php' => PHP_VERSION, 'calisma' => 'tur']]);
        $komut = (string)($nabiz['komut'] ?? 'dur');
        $aralik = max(15, min(3600, (int)($nabiz['aralik_sn'] ?? 120)));
        if ($komut !== 'calis') {
            ($this->log)('Site komutu: DUR — Firebird okunmadı.');
            return ['komut' => 'dur', 'aralik_sn' => $aralik, 'ozet' => []];
        }
        $tamIste = !empty($nabiz['tam_iste']);
        $ozet = [];
        try {
            $sayilar = [];
            foreach (SEBO_AJAN_TURLER as $t) {
                $satirlar = ajan_kart_satirlari($t, $this->kaynak->kartHam($t));
                $sayilar[$t] = count($satirlar);
                $ozet['kart'][$t] = $this->kartGonder($t, $satirlar, $tamIste);
            }
            $kul = ajan_kullanim_satirlari($this->kaynak->kullanimHam());
            $ozet['kullanim'] = $this->kullanimGonder($kul, $tamIste);
            $this->son = ['fb' => 'tamam', 'hata_kategori' => '', 'kart_say' => $sayilar, 'son_tur' => date('Y-m-d H:i:s'),
                          'tur_ms' => (int)round((($this->saat)() - $bas) * 1000)];
            if ($tamIste) $this->istek(['islem' => 'tam_bitti']);
        } catch (SeboHata $e) {
            $this->son = ['fb' => 'hata', 'hata_kategori' => $e->kategori, 'son_tur' => date('Y-m-d H:i:s')];
            ($this->log)('Firebird hatası [' . $e->kategori . ']: ' . $e->getMessage());
            try { $this->istek(['islem' => 'hata', 'kategori' => $e->kategori, 'mesaj' => $e->getMessage()]); } catch (AjanSiteHatasi) {}
            return ['komut' => 'calis', 'aralik_sn' => $e->yenidenDenenebilir ? $aralik : max($aralik, 600), 'ozet' => ['hata' => $e->kategori]];
        }
        return ['komut' => 'calis', 'aralik_sn' => $aralik, 'ozet' => $ozet];
    }

    /** Değişen/yeni satırları ya da (tam/ilk/silinme/günlük) tüm listeyi gönderir. */
    private function kartGonder(string $tur, array $satirlar, bool $tamIste): string
    {
        $simdi = (int)($this->saat)();
        $ozetler = [];
        foreach ($satirlar as $s) $ozetler[(string)$s['anahtar']] = ajan_satir_ozeti($s);
        $eski = $this->durum->v['ozet'][$tur] ?? null;
        $sonTam = (int)($this->durum->v['son_tam'][$tur] ?? 0);
        $silinen = is_array($eski) && array_diff_key($eski, $ozetler);
        $tam = $tamIste || !is_array($eski) || $silinen || $simdi - $sonTam >= SEBO_AJAN_TAM_ARALIK_SN;
        if ($tam) {
            $gonder = $satirlar;
        } else {
            $gonder = array_values(array_filter($satirlar, static fn(array $s): bool => ($eski[(string)$s['anahtar']] ?? '') !== $ozetler[(string)$s['anahtar']]));
            if (!$gonder) return 'degisiklik_yok';
        }
        // Tam liste tek istekte gider (silinme işareti için); 4000'i aşan (beklenmeyen) büyüklükte parçalanır ve "tam" sayılmaz.
        $parcalar = array_chunk($gonder, 4000) ?: [[]];
        foreach ($parcalar as $parca) {
            $this->istek(['islem' => 'kartlar', 'tur' => $tur, 'tam' => $tam && count($parcalar) === 1, 'satirlar' => $parca]);
        }
        $this->durum->v['ozet'][$tur] = $ozetler;
        if ($tam) $this->durum->v['son_tam'][$tur] = $simdi;
        $this->durum->kaydet();
        return ($tam ? 'tam ' : 'fark ') . count($gonder);
    }

    private function kullanimGonder(array $kul, bool $tamIste): string
    {
        $simdi = (int)($this->saat)();
        $oz = ajan_satir_ozeti($kul);
        if (!$tamIste && $oz === (string)$this->durum->v['kullanim_ozet'] && $simdi - (int)$this->durum->v['kullanim_zaman'] < SEBO_AJAN_TAM_ARALIK_SN) {
            return 'degisiklik_yok';
        }
        $this->istek(['islem' => 'kullanim', 'turler' => SEBO_AJAN_TURLER, 'satirlar' => $kul]);
        $this->durum->v['kullanim_ozet'] = $oz;
        $this->durum->v['kullanim_zaman'] = $simdi;
        $this->durum->kaydet();
        return 'gonderildi ' . count($kul);
    }
}

/** HTTPS gönderici (curl; Windows'ta sistem sertifika deposu — CURLSSLOPT_NATIVE_CA — ya da ayardaki ca_dosyasi). */
function ajan_http_gonderici(string $url, string $caDosyasi = ''): callable
{
    return static function (string $govde, array $baslik) use ($url, $caDosyasi): array {
        if (!function_exists('curl_init')) throw new AjanSiteHatasi('PHP curl eklentisi yok (php.ini: extension=curl).');
        $h = ['Content-Type: application/json', 'User-Agent: SeboKopru/' . SEBO_AJAN_SURUM];
        foreach ($baslik as $k => $v) $h[] = $k . ': ' . $v;
        $c = curl_init($url);
        $opt = [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $govde, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];
        if ($caDosyasi !== '') $opt[CURLOPT_CAINFO] = $caDosyasi;
        elseif (defined('CURLSSLOPT_NATIVE_CA') && PHP_OS_FAMILY === 'Windows') $opt[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        curl_setopt_array($c, $opt);
        $yanit = curl_exec($c);
        $kod = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $hata = curl_error($c);
        curl_close($c);
        if ($yanit === false) throw new AjanSiteHatasi('Siteye bağlanılamadı: ' . mb_substr($hata, 0, 200));
        return ['kod' => $kod, 'govde' => (string)$yanit];
    };
}

/** Günlük (≤ 1 MB, bir eski kopya). Sır yazılmaz: çağıranlar yalnız SeboHata (temizlenmiş) ve site mesajı yazar. */
function ajan_logcu(string $klasor): callable
{
    $dosya = $klasor . DIRECTORY_SEPARATOR . 'ajan.log';
    return static function (string $m) use ($dosya): void {
        if (is_file($dosya) && filesize($dosya) > 1_048_576) @rename($dosya, $dosya . '.1');
        @file_put_contents($dosya, date('Y-m-d H:i:s') . ' ' . $m . PHP_EOL, FILE_APPEND | LOCK_EX);
    };
}
