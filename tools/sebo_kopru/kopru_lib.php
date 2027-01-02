<?php
// =========================================================
// tools/sebo_kopru/kopru_lib.php — SEBO köprü ajanı çekirdeği (Faz 1 + Faz 2: OKUR · Faz 3: KONTROLLÜ palet fişi YAZAR)
//
// SEBO ağındaki makinede çalışır: Firebird sunucusundan (yerel ağ / localhost) referans kartlarını ve palet fişlerindeki
// kullanım sayılarını SALT-OKUNUR adaptörle (config/sebo_firebird.php) okur, siteye (sebo_kopru.php) imzalı HTTPS ile gönderir.
// Faz 2: palet fişlerini (IHRACATPALET + detay) aynalar — ilk/günlük TAM okuma (REF sayfaları), arada GUNCE günlüğünden
// ARTIMLI okuma (yalnız değişen belgeler). İlerleme noktası (son GUNCE.REF) sitede tutulur; ajan nabızla öğrenir.
// Faz 3: site "gönderim açık" + hedef veritabanı adı AJANIN bağlı olduğu FDB adıyla aynıysa kuyruktaki palet fişlerini alır ve
// AYRI yazma yolu (config/sebo_firebird_yazici.php; sabit INSERT'ler, tek transaction) ile SEBO'ya yazar; REF'i commit'ten ÖNCE
// siteye bildirir, commit sonrası okuma adaptörüyle tekrar okuyup karşılaştırır. Belirsiz sonuçta yeniden YAZMAZ, REF ile arar.
// Araç yükleme (1.4.0): IHRACATYUKLEME + detay aynı desenle aynalanır (GUNCE 'AY'); gönderim turundan SONRA okunur.
// Alış faturası (1.8.0): ALISFATURASI + detay aynı desenle aynalanır (GUNCE 'AF'); ihracat faturasından sonra okunur.
// Muhasebe aynaları (1.9.0): stok giriş fişi (GUNCE 'SG', alış ile aynı satır sözleşmesi), kasa fişi (KASAHAREKET, GUNCE 'KF') ve
// cari hareketleri (CARIHAREKET; yalnız tam okuma, cariyi etkileyen belgelerin GUNCE sonu ilerleyince) belgelerden sonra okunur.
// Satış faturası + ek aynalar (1.10.0): SATISFATURASI (GUNCE 'SF', alış ile aynı satır sözleşmesi); çek dekontu, dövizli cari fiş,
// stok dönüşüm ve transfer fişleri GUNCE'ye eksik düştüğü için modülün DEĞİŞİKLİK İMZASI (sayı, en büyük REF, toplamlar) sitedekinden
// farklıysa (ya da tam istenince / günde bir) modülün tüm kümeleri okunur (ek_ayna · ek_ayna_bitti).
// Araç yükleme ek alanları (1.12.0): şoför telefonu, şoför notu ve notlar da gönderilir (şoför TC okunmaz).
// Paket 1.13.0: Köprü programına 4 · WhatsApp sekmesi ve program/wa_dinleyici/ dosyaları eklendi (ajan davranışı 1.12.0 ile aynı).
// Paket 1.14.0: WhatsApp kurulumu yarım kalmış Chrome klasörünü (chrome.exe yok) silip yeniden indirir, olmazsa bir kez daha dener (ajan davranışı aynı).
// Paket 1.15.0: WhatsApp dinleyicisi 1.2.0 (site açtıysa dinlenen gruptaki araç resmini okuyup siteye gönderir; ajan davranışı aynı).
// Dövizli cari fişi + cari dekontu (1.24.0): bizdeki Cari Fişler / Cari Dekontlar'da kaydedilen fiş SEBO'ya yazılır, iptali SEBO'da da iptal olur
// (SeboDovizliYazici, SeboCariDekontYazici); cari dekontu aynası (CARIDEKONT + CARIDEKONTDETAY) ek aynalara eklendi.
// Kasa fişi (1.23.0): bizdeki Kasa Fişleri'nde kaydedilen tahsilat / ödeme / gelir / gider SEBO'ya yazılır, iptali SEBO'da da iptal olur (SeboKasaYazici).
// Stok giriş / transfer fişi düzeltme (1.22.0): bizde düzeltilen fiş SEBO'daki aynı fişe yazılır (islem 'duzelt').
// Transfer fişi (1.21.0): bizdeki Transfer Fişleri'nde kaydedilen fiş SEBO'ya yazılır, iptali SEBO'da da iptal olur (SeboTransferYazici).
// Stok giriş fişi (1.20.0): bizdeki Stok Giriş Fişleri'nde kaydedilen fiş SEBO'ya yazılır, iptali SEBO'da da iptal olur (SeboStokGirisYazici).
// Kartlar (1.19.0): cari / stok / ambalaj / palet kartı açma ve düzeltme (SeboKartYazici); kart listesi eşitlenen alanları da taşır.
// Yükleme paletleri (1.18.0): SEBO'daki araç yüklemesine palet ekleme / çıkarma ve yükleme iptali (SeboYuklemePaletYazici).
// Palet fişsiz yükleme satırı (1.35.0): araç yüklemesinde palet fişsiz satır ekleme / düzeltme / silme; faturalı yüklemenin başlığı da değişmez.
// Satış faturası ek alanları (1.34.0): plaka, navlun, plasiyer, künye gibi 24 alan satış aynasına da okunur (site kolonları kurulduysa).
// Palet fişi silme 2. adım (1.33.0): Palet Fişleri'nde iptal edilmiş (kırmızı) fişte ikinci Sil SEBO'daki kayıt satırını da siler (islem 'sil').
// Palet fişi düzeltme / iptal (1.17.0): Palet Fişleri'nde yapılan Düzelt ve Sil SEBO'daki fişe işlenir (SeboPaletDuzeltYazici; Sil = SEBO'da İptal).
// Kayıt düzeltme + hızlı tur (1.16.0): siteden SEBO'daki kaydın izinli alanları düzeltilir (SeboDuzeltYazici; ilk tür araç yükleme başlığı).
// Turlar arasında ajan birkaç saniyede bir SEBO günlüğünün (GUNCE) sonuna ve site kuyruğuna bakar (hizliBak); biri ilerlediyse beklemeden tur atar.
// Sayaç denetimi (1.11.0): yazmadan önce SEBO üreteçleri kendi tablolarının en büyük REF'inin gerisindeyse yazmaz (SeboYaziciTaban::sayacDenetle).
// Araç yükleme gönderimi (1.5.0): ajan yazabildiği modülleri bildirir (moduller); yükleme işleri SeboYuklemeYazici ile, palet fişleri SeboPaletYazici ile yazılır.
// Site komutu "dur" ise Firebird'e hiç bağlanmaz, yalnız nabız atar.
// Durum dosyası (sayaç + satır özetleri) ajanın veri klasöründedir; anahtar/parola günlüğe yazılmaz.
// =========================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Paket kurulumunda kütüphaneler lib/ altında; depodan çalışırken config/ altında.
foreach (['sebo_firebird.php', 'sebo_senkron.php', 'sebo_gonderim_ortak.php', 'sebo_firebird_yazici.php'] as $__f) {
    $__yol = is_file(__DIR__ . '/lib/' . $__f) ? __DIR__ . '/lib/' . $__f : __DIR__ . '/../../config/' . $__f;
    require_once $__yol;
}
unset($__f, $__yol);

const SEBO_AJAN_SURUM = '1.36.0';
const SEBO_AJAN_TURLER = ['cari', 'stok', 'ambalaj', 'palet', 'sube', 'depo', 'kullanici'];
const SEBO_AJAN_TAM_ARALIK_SN = 86400;      // günde bir tam gönderim (uzlaştırma)
const SEBO_AJAN_FATURA_SAYFA = 100;         // ihracat faturası: maliyet satırları (fatura başına 80'e dek) istek gövdesini büyüttüğü için küçük sayfa
const SEBO_AJAN_ALIS_SAYFA = 250;           // alış faturası: satır başına ~30 alan; gövde ~0,6 MB'ta kalsın
const SEBO_AJAN_KASA_SAYFA = 500;           // kasa fişi: satırsız tek kayıt (~25 alan)
const SEBO_AJAN_CARI_HAREKET_SAYFA = 1000;  // cari hareketleri: tam okumada istek başına satır (~17 alan)
const SEBO_AJAN_EK_AYNA_SAYFA = 1000;       // ek aynalar (çek, dövizli fiş, stok dönüşüm, transfer): tam okumada istek başına satır
const SEBO_AJAN_PALET_SAYFA = 1000;         // Faz 2 + araç yükleme: tam okumada sayfa başına başlık (= bir istek)
const SEBO_AJAN_MALIYET_ARALIK_SN = 900;    // maliyet tanımları + güncel maliyet fiyatları: 15 dakikada bir (ve gün değişince / tam istenince)
const SEBO_AJAN_MALIYET_FIYAT_AZAMI = 3000; // fiyatı okunan en çok stok kartı (yordam çağrısı başına ~0,01 sn)
const SEBO_AJAN_GUNCE_SAYFA = 2000;         // Faz 2: artımlı turda bir kerede okunan GUNCE kaydı

/**
 * Ajan ayarı: SEBO bağlantısı (sebo_ayar_yukle — aynı dosyadan) + köprü ayarları.
 * Dosya repo DIŞINDA bir PHP dosyası: return ['site_url' => 'https://…/sebo_kopru.php', 'anahtar' => '…', 'host' => 'localhost', 'db' => 'D:\…\X.FDB', 'user' => '…', 'pass' => '…'];
 * @return array{site_url:string,anahtar:string,veri_klasoru:string,ca_dosyasi:string,fb:array<string,string>}
 */
function ajan_ayar_yukle(string $dosya): array
{
    if ($dosya === '' || !is_file($dosya)) throw new SeboHata(SeboHata::AYAR, 'Ayar dosyası bulunamadı (SEBO Köprü programında Ayarlar sekmesini doldurup Kaydet\'e basın).');
    // Sırlar: SEBO Köprü programı (kopru_arayuz.ps1) anahtarı ve Firebird parolasını Windows'un kullanıcıya özel
    // şifreli deposunda (DPAPI) tutar ve ajanı başlatırken YALNIZ ortam değişkeniyle verir; ayar.php'de sır yoktur.
    // Ortam değişkeni doluysa dosyadakini ezer (elle yazılmış eski ayar.php'ler de çalışmaya devam eder).
    $fb = sebo_ayar_yukle(['SEBO_CONFIG' => $dosya, 'SEBO_FB_PASS' => getenv('SEBO_FB_PASS')]);   // repo içindeyse reddeder
    $d = (static fn(string $f): mixed => require $f)($dosya);
    if (!is_array($d)) throw new SeboHata(SeboHata::AYAR, 'Ayar dosyası bir dizi döndürmeli.');
    $ortamAnahtar = trim((string)(getenv('SEBO_KOPRU_ANAHTAR') ?: ''));
    if ($ortamAnahtar !== '') $d['anahtar'] = $ortamAnahtar;
    $url = trim((string)($d['site_url'] ?? ''));
    $yerelHttp = (bool)preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?/#', $url);
    if (!preg_match('#^https://[^\s/]+/\S*$#', $url) && !$yerelHttp) throw new SeboHata(SeboHata::AYAR, 'site_url https:// ile başlamalı (ör. https://asya.scai.tr/sebo_kopru.php).');
    $anahtar = trim((string)($d['anahtar'] ?? ''));
    if (strlen($anahtar) < 32) throw new SeboHata(SeboHata::AYAR, 'Köprü anahtarı eksik (sitede SEBO Eşleme › Köprü › Anahtar üret; programda Ayarlar › Köprü anahtarı).');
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
        if (array_key_exists($tur === 'cari' ? 'VTCK_NO' : 'BIRIM_REF', $r)) {   // 1.19.0: eşitlenen alanlar okundu ('tam' = boş olan gerçekten boş)
            $ek['tam'] = '1';
            foreach (['VTCK_NO' => 'vtck', 'VERGI_DAIRESI' => 'vergi_dairesi', 'GSM' => 'gsm', 'E_POSTA' => 'e_posta', 'ADRES1' => 'adres1', 'ADRES2' => 'adres2',
                      'SEHIR' => 'sehir', 'ULKE' => 'ulke', 'ILCE' => 'ilce',
                      'GTIP_NO' => 'gtip', 'KDV_ORANI' => 'kdv', 'BIRIM_REF' => 'birim_ref'] as $k => $a) {
                $v = ajan_metin($r[$k] ?? null);
                if ($v !== '') $ek[$a] = $v;
            }
        } elseif ($tur === 'ambalaj' || $tur === 'palet') {
            $ek['tam'] = '1';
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

/**
 * Faz 2: Firebird başlık + detay satırları → site sözleşmesi (küçük harf anahtarlar, CHAR boşlukları kırpılmış,
 * sayılar OLDUĞU GİBİ — dönüştürme/yuvarlama yok). @param list<array> $basliklar @param list<array> $detaylar (BAG = başlık REF)
 * @return list<array<string,mixed>>
 */
function ajan_palet_satirlari(array $basliklar, array $detaylar): array
{
    $metin = static fn(mixed $v): ?string => $v === null ? null : trim((string)$v);
    $deger = static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v;
    $grup = [];
    foreach ($detaylar as $d) {
        $grup[(int)$d['BAG']][] = [
            'ref' => (int)$d['REF'], 'cari_ref' => $deger($d['CARI_REF'] ?? null), 'stok_ref' => $deger($d['STOK_REF'] ?? null),
            'ambalaj_ref' => $deger($d['AMBALAJ_REF'] ?? null), 'amb_dara' => $deger($d['AMB_DARA'] ?? null), 'adet' => $deger($d['ADET'] ?? null),
            'darali' => $deger($d['DARALI'] ?? null), 'dara' => $deger($d['DARA'] ?? null), 'safi' => $deger($d['SAFI'] ?? null),
        ];
    }
    $o = [];
    foreach ($basliklar as $b) {
        $ref = (int)$b['REF'];
        $o[] = [
            'ref' => $ref, 'tarih' => $metin($b['TARIH'] ?? null), 'belge_no' => $deger($b['BELGE_NO'] ?? null), 'parti_no' => $metin($b['PARTI_NO'] ?? null),
            'cari_ref' => $deger($b['CARI_REF'] ?? null), 'palet_ref' => $deger($b['PALET_REF'] ?? null), 'plt_dara' => $deger($b['PLT_DARA'] ?? null),
            'aciklama' => $metin($b['ACIKLAMA'] ?? null), 'aciklama2' => $metin($b['ACIKLAMA2'] ?? null), 'yukleme_ref' => $deger($b['YUKLEME_REF'] ?? null),
            'sube_ref' => $deger($b['SUBE_REF'] ?? null), 'trn_sube_ref' => $deger($b['TRN_SUBE_REF'] ?? null), 'user_name' => $metin($b['USER_NAME'] ?? null),
            'user_act' => $metin($b['USER_ACT'] ?? null), 'user_time' => $metin($b['USER_TIME'] ?? null), 'detay' => $grup[$ref] ?? [],
        ];
    }
    return $o;
}

/**
 * Araç yükleme: Firebird başlık + detay satırları → site sözleşmesi (küçük harf anahtarlar, CHAR boşlukları kırpılmış, sayılar OLDUĞU GİBİ).
 * Şoför TC okuyucuda hiç seçilmez; 1.12.0'dan beri şoför telefonu / notu / NOTLAR gönderilir (geçersiz UTF-8 temizlenir, uzun not kırpılır).
 * @param list<array> $basliklar @param list<array> $detaylar (BAG = başlık REF)
 * @return list<array<string,mixed>>
 */
function ajan_yukleme_satirlari(array $basliklar, array $detaylar): array
{
    $metin = static fn(mixed $v): ?string => $v === null ? null : trim((string)$v);
    $deger = static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v;
    $grup = [];
    foreach ($detaylar as $d) {
        $x = ['ref' => (int)$d['REF']];
        foreach (['SATIR_NO', 'STOK_REF', 'AMBALAJ_REF', 'PALET_REF', 'PALETFISI_REF', 'ADET', 'DARALI', 'DARA', 'PLT_DARA', 'AMB_DARA', 'SAFI'] as $k) $x[strtolower($k)] = $deger($d[$k] ?? null);
        $x['aciklama'] = $metin($d['ACIKLAMA'] ?? null);
        $grup[(int)$d['BAG']][] = $x;
    }
    $o = [];
    foreach ($basliklar as $b) {
        $ref = (int)$b['REF'];
        $x = ['ref' => $ref];
        foreach (['TARIH', 'PARTI_NO', 'PLAKA', 'DORSE', 'SOFOR', 'ACIKLAMA', 'ACIKLAMA2', 'USER_NAME', 'USER_ACT', 'USER_TIME'] as $k) $x[strtolower($k)] = $metin($b[$k] ?? null);
        foreach (['BELGE_NO', 'CARI_REF', 'PALET', 'ADET', 'DARALI', 'DARA', 'SAFI', 'NAKLIYATCI_REF', 'DEPO_REF', 'DOV_REF', 'DOV_KURU', 'FTR_REF', 'SUBE_REF', 'BEK_REF'] as $k) $x[strtolower($k)] = $deger($b[$k] ?? null);
        // 1.12.0: ek alanlar (NOTLAR BLOB'dur: kaynak bozuk karakter taşıyabilir → temizlenir; site 2000 karakterde keser)
        foreach (['SOFOR_TEL' => 40, 'SOFOR_NOT' => 160, 'NOTLAR' => 2000] as $k => $uz) {
            if (!array_key_exists($k, $b)) continue;   // okuyucu okuyamadı: anahtar gönderilmez, site kayıtlı değeri korur
            $v = $b[$k];
            $x[strtolower($k)] = is_scalar($v) ? mb_substr(trim(mb_scrub((string)$v, 'UTF-8')), 0, $uz) : null;
        }
        $x['detay'] = $grup[$ref] ?? [];
        $o[] = $x;
    }
    return $o;
}

/**
 * İhracat faturası başlık + satır + maliyet satırlarını site sözleşmesine çevirir (anahtarlar küçük harf; metin kırpılır).
 * 1.30.0: net tutar, masraf, notlar ve satırların palet bağları (palet_refleri: {satır ref: metin}) yalnız okuyucu okuyabildiyse gönderilir.
 */
function ajan_fatura_satirlari(array $basliklar, array $detaylar, array $maliyetler = []): array
{
    $metin = static fn(mixed $v): ?string => $v === null ? null : trim((string)$v);
    $deger = static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v;
    $grup = [];
    foreach ($detaylar as $d) {
        $x = ['ref' => (int)$d['REF']];
        foreach (['SATIR_NO', 'STOK_REF', 'AMBALAJ_REF', 'PALET', 'ADET', 'DARALI', 'DARA', 'SAFI', 'FIRE', 'NET', 'FIYAT', 'TUTAR', 'MALIYET_FIYAT', 'YUKLEME_REF'] as $k) $x[strtolower($k)] = $deger($d[$k] ?? null);
        $grup[(int)$d['BAG']][] = $x;
    }
    $mal = [];
    foreach ($maliyetler as $m) {
        $x = ['ref' => (int)$m['REF'], 'grubu' => $metin($m['GRUBU'] ?? null)];
        foreach (['TANIM_REF', 'STOK_REF', 'URUN_REF', 'MIKTAR', 'FIYAT', 'TUTAR', 'HESAPLANAN_FIYAT'] as $k) $x[strtolower($k)] = $deger($m[$k] ?? null);
        $mal[(int)$m['BAG']][] = $x;
    }
    $o = [];
    foreach ($basliklar as $b) {
        $ref = (int)$b['REF'];
        $x = ['ref' => $ref];
        foreach (['TARIH', 'DOV_KODU', 'TESLIM_KODU', 'TESLIM_YERI', 'CIKIS_YERI', 'ACIKLAMA', 'GCB_NO', 'GONDERICI', 'TAKIP_NO', 'USER_NAME', 'USER_ACT', 'USER_TIME'] as $k) $x[strtolower($k)] = $metin($b[$k] ?? null);
        foreach (['BELGE_NO', 'FATURA_NO', 'CARI_REF', 'PALET', 'ADET', 'DARALI', 'DARA', 'SAFI', 'FIRE', 'NET', 'TUTAR', 'MALIYET_TUTAR', 'DOV_REF', 'DOV_KURU',
                  'GONDERIM_SEKLI', 'SUBE_REF', 'AVANS', 'KDV_ORANI', 'KDV_TUTARI'] as $k) $x[strtolower($k)] = $deger($b[$k] ?? null);
        foreach (['NET_TUTAR', 'MASRAF_TUTAR'] as $k) if (array_key_exists($k, $b)) $x[strtolower($k)] = $deger($b[$k]);
        if (array_key_exists('NOTLAR', $b)) $x['notlar'] = is_scalar($b['NOTLAR']) ? mb_substr(trim(mb_scrub((string)$b['NOTLAR'], 'UTF-8')), 0, 2000) : null;
        if (is_array($b['PALET_REFLERI'] ?? null)) {
            $p = [];
            foreach ($b['PALET_REFLERI'] as $dref => $v) $p[(string)(int)$dref] = mb_substr(preg_replace('/[^0-9;|]/', '', (string)$v) ?? '', 0, 4000);
            $x['palet_refleri'] = (object)$p;
        }
        $x['detay'] = $grup[$ref] ?? [];
        $x['maliyet'] = $mal[$ref] ?? [];
        $o[] = $x;
    }
    return $o;
}

/**
 * Alış faturası başlık + satırlarını site sözleşmesine çevirir (anahtarlar küçük harf; metin kırpılır, sayılar OLDUĞU GİBİ).
 * 1.31.0: alış faturasının ek alanları (SEBO_ALIS_EK_BASLIK / _DETAY: navlun, plaka, şoför, notlar …) yalnız okuyucu okuyabildiyse gönderilir;
 * stok giriş fişi ve satış faturası bu anahtarları hiç taşımaz. Şoförün TC'si okuyucuda hiç seçilmez.
 */
function ajan_alis_satirlari(array $basliklar, array $detaylar): array
{
    $ekAl = static function (array $r, array $alanlar): array {
        $o = [];
        foreach ($alanlar as $k => [, $uz]) if (array_key_exists($k, $r)) $o[strtolower($k)] = $uz === 0 ? (is_string($r[$k]) ? trim($r[$k]) : $r[$k]) : mb_substr(trim(mb_scrub((string)$r[$k], 'UTF-8')), 0, $uz);
        return $o;
    };
    $metin = static fn(mixed $v): ?string => $v === null ? null : trim((string)$v);
    $deger = static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v;
    $grup = [];
    foreach ($detaylar as $d) {
        $x = ['ref' => (int)$d['REF']];
        foreach (['SATIR_NO', 'STOK_REF', 'MUSTAHSIL_REF', 'KAP_REF', 'ADET', 'BIRIM_REF', 'MIKTAR', 'BRM_CARPAN', 'ILK_FIYAT', 'FIYAT',
                  'INDIRIM_ORANI1', 'INDIRIM_ORANI2', 'INDIRIM_ORANI3', 'INDIRIM_TUTARI1', 'INDIRIM_TUTARI2', 'INDIRIM_TUTARI3', 'RUSUM_ORANI', 'RUSUM_TUTARI',
                  'KDV_ORANI', 'KDV_TUTARI', 'KDV_TEV_ORANI', 'KDV_TEV_TUTARI', 'BURUT_TUTAR', 'NET_TUTAR'] as $k) $x[strtolower($k)] = $deger($d[$k] ?? null);
        foreach (['BIRIM_KODU', 'MARKA', 'PARTI_NO', 'ACIKLAMA', 'GTN'] as $k) $x[strtolower($k)] = $metin($d[$k] ?? null);
        $grup[(int)$d['BAG']][] = $x + $ekAl($d, SEBO_ALIS_EK_DETAY);
    }
    $o = [];
    foreach ($basliklar as $b) {
        $ref = (int)$b['REF'];
        $x = ['ref' => $ref] + $ekAl($b, SEBO_ALIS_EK_BASLIK);
        foreach (['TARIH', 'E_PROFIL', 'E_BELGETIPI', 'IRSALIYE_NO', 'IRSALIYE_TARIHI', 'ACIKLAMA', 'IADE_BELGE_NO', 'IADE_BELGE_TARIHI', 'VADE',
                  'USER_NAME', 'USER_ACT', 'USER_TIME'] as $k) $x[strtolower($k)] = $metin($b[$k] ?? null);
        foreach (['BELGE_NO', 'SAYFA', 'CARI_REF', 'FATURA_TIPI', 'E_FATURA_REF', 'BURUT_TOPLAM', 'INDIRIM_TOPLAMI', 'ARA_TOPLAM', 'RUSUM_TOPLAMI',
                  'MATRAH_TOPLAMI', 'KDV_TOPLAMI', 'KDV_TEV_TOPLAMI', 'NET_TOPLAM', 'FATURA_TOPLAMI', 'BELGE_TOPLAMI', 'ILK_TAHSILAT', 'TAHSIL_KASA_REF',
                  'TAHSIL_POS_REF', 'DOVIZ_KURU', 'DEPO_REF', 'SUBE_REF', 'IADE'] as $k) $x[strtolower($k)] = $deger($b[$k] ?? null);
        $x['detay'] = $grup[$ref] ?? [];
        $o[] = $x;
    }
    return $o;
}

/**
 * Kasa hareketlerini site sözleşmesine çevirir (satırı yok; kasa adı + hareket tipi adı okuyucuda birleşir). Metin kırpılır, sayılar OLDUĞU GİBİ.
 * @param list<array<string,mixed>> $hareketler @param array $detay kullanılmaz (ortak ayna imzası)
 */
function ajan_kasa_satirlari(array $hareketler, array $detay = []): array
{
    $metin = static fn(mixed $v): ?string => $v === null ? null : trim((string)$v);
    $deger = static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v;
    $o = [];
    foreach ($hareketler as $h) {
        $x = ['ref' => (int)$h['REF']];
        foreach (['TARIH', 'BELGE_TIPI', 'KASA_ADI', 'HAREKET_TIPI_ADI', 'OZEL_KODU', 'ACIKLAMA', 'ACIKLAMA2', 'ILGI_BT', 'USER_NAME', 'USER_ACT', 'USER_TIME'] as $k) $x[strtolower($k)] = $metin($h[$k] ?? null);
        foreach (['BELGE_NO', 'BELGE_REF', 'KASA_REF', 'CARI_REF', 'HAREKET_TIPI_REF', 'MF_OLUSTUR', 'GIREN', 'CIKAN', 'VIRMAN_KASA_REF', 'TERS_REF', 'SUBE_REF', 'ETKISIZ', 'ILGI_REF', 'MH_FIS_REF', 'HAREKET_SINIFI'] as $k) $x[strtolower($k)] = $deger($h[$k] ?? null);
        $o[] = $x;
    }
    return $o;
}

/** Cari hareket satırlarını site sözleşmesine çevirir (metin kırpılır, sayılar OLDUĞU GİBİ). */
/** Ek ayna satırları: kolon adları küçük harf, metin kırpılır, ref tam sayı (site sözleşmeye göre ayrıca doğrular). */
function ajan_ek_ayna_satirlari(array $satirlar): array
{
    $o = [];
    foreach ($satirlar as $h) {
        $x = ['ref' => (int)$h['REF']];
        foreach ($h as $k => $v) {
            if ($k === 'REF') continue;
            $x[strtolower((string)$k)] = is_string($v) ? trim($v) : $v;
        }
        $o[] = $x;
    }
    return $o;
}

function ajan_cari_hareket_satirlari(array $satirlar): array
{
    $metin = static fn(mixed $v): ?string => $v === null ? null : trim((string)$v);
    $deger = static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v;
    $o = [];
    foreach ($satirlar as $h) {
        $x = ['ref' => (int)$h['REF']];
        foreach (['BELGE_TIPI', 'TARIH', 'ACIKLAMA', 'SISTEM_ACIKLAMA', 'DOV_KODU'] as $k) $x[strtolower($k)] = $metin($h[$k] ?? null);
        foreach (['BELGE_REF', 'SATIR_REF', 'CARI_REF', 'BORC', 'ALACAK', 'HAREKET_SINIFI', 'SUBE_REF', 'DOV_REF', 'DOV_KURU', 'DOV_BORC', 'DOV_ALACAK'] as $k) $x[strtolower($k)] = $deger($h[$k] ?? null);
        if (array_key_exists('ILGI_REF', $h)) $x += ['ilgi_bt' => $metin($h['ILGI_BT']), 'ilgi_ref' => (int)$h['ILGI_REF']];   // yalnız okunduysa (1.32.0)
        $o[] = $x;
    }
    return $o;
}

/**
 * Maliyet tanımları paketi (site eylemi 'maliyet'; config/sebo_maliyet_core.php). Reçeteler + ortak maliyet tanımları her zaman;
 * fiyatlar yalnız yordam güvenlik denetimi geçerse: reçete/ortak tanım kartları ∪ maliyet referansı 1..4 olan kartlar.
 * @return array{receteler:list<array>,ortak:list<array>,fiyat_durum:string,tarih:string,fiyatlar:list<array>}
 */
function ajan_maliyet_paketi(SeboMaliyetKaynagi $k, string $tarih): array
{
    $sayi = static fn(mixed $v): ?float => $v === null || !is_numeric(trim((string)$v)) ? null : round((float)$v, 4);
    $tam = static fn(mixed $v): ?int => $v === null || !is_numeric(trim((string)$v)) ? null : (int)$v;
    $receteler = [];
    $stoklar = [];
    foreach ($k->maliyetReceteleri() as $tur => $satirlar) {
        foreach ($satirlar as $r) {
            $x = ['tur' => (string)$tur, 'ref' => $tam($r['REF'] ?? null), 'tanim_ref' => $tam($r['TANIM_REF'] ?? null), 'stok_ref' => $tam($r['STOK_REF'] ?? null), 'miktar' => $sayi($r['MIKTAR'] ?? null) ?? 0.0];
            if (!$x['ref'] || !$x['tanim_ref'] || !$x['stok_ref']) continue;
            $receteler[] = $x;
            $stoklar[$x['stok_ref']] = true;
        }
    }
    $ortak = [];
    foreach ($k->ortakMaliyetTanimlari() as $r) {
        $x = ['ref' => $tam($r['REF'] ?? null), 'adi' => ajan_metin($r['ADI'] ?? ''), 'stok_ref' => $tam($r['STOK_REF'] ?? null), 'miktar_yeri' => $tam($r['MIKTAR_YERI'] ?? null),
              'pasif' => (int)($r['PASIF'] ?? 0) !== 0, 'grup_kodu' => ajan_metin($r['GRUP_KODU'] ?? ''), 'yabanci_adi' => ajan_metin($r['YABANCI_ADI'] ?? '')];
        if (!$x['ref']) continue;
        $ortak[] = $x;
        if ($x['stok_ref'] && $x['stok_ref'] > 0) $stoklar[$x['stok_ref']] = true;
    }
    $referans = [];
    foreach ($k->maliyetReferanslari() as $r) {
        $ref = $tam($r['REF'] ?? null);
        if (!$ref || $ref <= 0) continue;
        $referans[$ref] = $tam($r['MALIYET_REFERANSI'] ?? null);
        if ($referans[$ref] !== null && $referans[$ref] >= 1 && $referans[$ref] <= 4) $stoklar[$ref] = true;
    }
    $paket = ['receteler' => $receteler, 'ortak' => $ortak, 'fiyat_durum' => 'tamam', 'tarih' => $tarih, 'fiyatlar' => []];
    $d = $k->maliyetYordamiDenetle();
    if (!$d['guvenli']) {
        $paket['fiyat_durum'] = 'yordam_guvensiz';
        $paket['fiyat_neden'] = mb_substr($d['neden'], 0, 120);
        return $paket;
    }
    ksort($stoklar);
    $stoklar = array_slice(array_keys($stoklar), 0, SEBO_AJAN_MALIYET_FIYAT_AZAMI);
    foreach ($stoklar as $s) {
        $paket['fiyatlar'][] = ['stok_ref' => (int)$s, 'maliyet_referansi' => $referans[$s] ?? null, 'fiyat' => $k->maliyetFiyati((int)$s, $tarih)];
    }
    return $paket;
}

function ajan_satir_ozeti(array $s): string
{
    return sha1((string)json_encode($s, JSON_UNESCAPED_UNICODE));
}

/** Ajanın kalıcı durumu (JSON dosyası; atomik yazım). */
final class AjanDurum
{
    /** @var array{sayac:int,ozet:array<string,array<string,string>>,son_tam:array<string,int>,kullanim_ozet:string,kullanim_zaman:int} */
    public array $v = ['sayac' => 0, 'ozet' => [], 'son_tam' => [], 'kullanim_ozet' => '', 'kullanim_zaman' => 0, 'palet_son_tam' => 0, 'yukleme_son_tam' => 0, 'fatura_son_tam' => 0, 'alis_son_tam' => 0, 'stok_giris_son_tam' => 0, 'kasa_son_tam' => 0, 'cari_hareket_son_tam' => 0, 'maliyet_son' => 0, 'maliyet_gun' => ''];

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
    /** @var array<string,int> ayna modülü → bu turda ulaşılan GUNCE noktası (nabızla siteye bildirilir) */
    private array $gunceSon = [];
    /** @var (callable(string):SeboYazici)|null gönderim yazıcı fabrikası: modül ('palet_fisi' | 'arac_yukleme') → yazıcı (yalnız iş varsa bağlantı açılır) */
    private $yaziciFabrika;
    /** Hızlı bakış (1.16.0): son turun başındaki GUNCE sonu, son görülen kuyruk işi, sitenin istediği bakış aralığı (sn; 0 = kapalı) */
    private ?int $hizliGunce = null;
    private int $hizliIs = 0;
    private int $hizliSn = 0;

    public function __construct(
        #[\SensitiveParameter] private readonly string $anahtar,
        private readonly SeboKartKaynagi $kaynak,
        callable $gonderici,
        private readonly AjanDurum $durum,
        ?callable $saat = null,
        ?callable $log = null,
        private readonly string $dbAdi = '',          // bağlı FDB dosya adı (yol değil): gönderim hedefiyle karşılaştırılır
        ?callable $yaziciFabrika = null,
    ) {
        $this->yaziciFabrika = $yaziciFabrika;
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
        $nabiz = $this->istek(['islem' => 'nabiz', 'surum' => SEBO_AJAN_SURUM, 'durum' => $this->son + ['php' => PHP_VERSION, 'calisma' => 'tur', 'db' => $this->dbAdi]]);
        $komut = (string)($nabiz['komut'] ?? 'dur');
        $hizli = (int)($nabiz['hizli_sn'] ?? 0);              // eski site göndermez → hızlı bakış kapalı
        $this->hizliSn = $komut === 'calis' && $hizli > 0 ? max(3, min(60, $hizli)) : 0;
        $this->hizliIs = max($this->hizliIs, (int)($nabiz['gonderim']['son_is'] ?? 0));
        $aralik = max(15, min(3600, (int)($nabiz['aralik_sn'] ?? 120)));
        if ($komut !== 'calis') {
            ($this->log)('Site komutu: DUR — Firebird okunmadı.');
            return ['komut' => 'dur', 'aralik_sn' => $aralik, 'ozet' => []];
        }
        $tamIste = !empty($nabiz['tam_iste']);
        $ozet = [];
        // Her tur YENİ anlık görüntüyle okur (PHP 8.3 pdo_firebird bağlantısı ilk görüntüde kalır; bkz. SeboTazelenebilir).
        if ($this->kaynak instanceof SeboTazelenebilir) $this->kaynak->tazele();
        $this->hizliGunce = null;
        try {
            // Turun BAŞINDAKİ günlük sonu: tur sürerken SEBO'da yapılan değişiklik bir sonraki hızlı bakışta görülür.
            if ($this->kaynak instanceof SeboPaletKaynagi) $this->hizliGunce = $this->kaynak->gunceSonRef();
            $sayilar = [];
            foreach (SEBO_AJAN_TURLER as $t) {
                $satirlar = ajan_kart_satirlari($t, $this->kaynak->kartHam($t));
                $sayilar[$t] = count($satirlar);
                $ozet['kart'][$t] = $this->kartGonder($t, $satirlar, $tamIste);
            }
            $kul = ajan_kullanim_satirlari($this->kaynak->kullanimHam());
            $ozet['kullanim'] = $this->kullanimGonder($kul, $tamIste);
            $paletGunce = isset($nabiz['palet_gunce']) && is_numeric($nabiz['palet_gunce']) ? (int)$nabiz['palet_gunce'] : null;
            $ozet['palet'] = $this->aynaSenkron('palet', $tamIste, !empty($nabiz['palet_hazir']), $paletGunce);
            $ozet['gonderim'] = $this->gonderimTur($nabiz['gonderim'] ?? null);
            // Araç yükleme aynası gönderimden SONRA: yeni modülün bir sorunu palet aynasını ve gönderimi bekletmez.
            $yukGunce = isset($nabiz['yukleme_gunce']) && is_numeric($nabiz['yukleme_gunce']) ? (int)$nabiz['yukleme_gunce'] : null;
            $ozet['yukleme'] = $this->aynaSenkron('yukleme', $tamIste, !empty($nabiz['yukleme_hazir']), $yukGunce);
            // İhracat faturası aynası en sonda (yükleme bağı aynada önce tazelenmiş olur).
            $ftrGunce = isset($nabiz['fatura_gunce']) && is_numeric($nabiz['fatura_gunce']) ? (int)$nabiz['fatura_gunce'] : null;
            $ozet['fatura'] = $this->aynaSenkron('fatura', $tamIste, !empty($nabiz['fatura_hazir']), $ftrGunce);
            // Alış faturası aynası (1.8.0; eski site alis_hazir göndermez → kurulum_yok, hiç okunmaz).
            $alsGunce = isset($nabiz['alis_gunce']) && is_numeric($nabiz['alis_gunce']) ? (int)$nabiz['alis_gunce'] : null;
            $ozet['alis'] = $this->aynaSenkron('alis', $tamIste, !empty($nabiz['alis_hazir']), $alsGunce);
            // Muhasebe aynaları (1.9.0): stok giriş fişi (GUNCE 'SG'), kasa fişi (GUNCE 'KF'); eski site *_hazir göndermez → okunmaz.
            $sgGunce = isset($nabiz['stok_giris_gunce']) && is_numeric($nabiz['stok_giris_gunce']) ? (int)$nabiz['stok_giris_gunce'] : null;
            $ozet['stok_giris'] = $this->aynaSenkron('stok_giris', $tamIste, !empty($nabiz['stok_giris_hazir']), $sgGunce);
            $ksGunce = isset($nabiz['kasa_gunce']) && is_numeric($nabiz['kasa_gunce']) ? (int)$nabiz['kasa_gunce'] : null;
            $ozet['kasa'] = $this->aynaSenkron('kasa', $tamIste, !empty($nabiz['kasa_hazir']), $ksGunce);
            // Cari hareketleri belgelerden SONRA (ekstre bağlantıları için belge aynaları önce tazelenir).
            $chGunce = isset($nabiz['cari_hareket_gunce']) && is_numeric($nabiz['cari_hareket_gunce']) ? (int)$nabiz['cari_hareket_gunce'] : null;
            $ozet['cari_hareket'] = $this->cariHareketSenkron(!empty($nabiz['cari_hareket_hazir']), $tamIste, $chGunce);
            // Satış faturası (1.10.0; GUNCE 'SF') + ek aynalar (imzayla tam okuma; eski site ek_ayna göndermez → okunmaz).
            $sfGunce = isset($nabiz['satis_gunce']) && is_numeric($nabiz['satis_gunce']) ? (int)$nabiz['satis_gunce'] : null;
            $ozet['satis'] = $this->aynaSenkron('satis', $tamIste, !empty($nabiz['satis_hazir']), $sfGunce);
            foreach (is_array($nabiz['ek_ayna'] ?? null) ? $nabiz['ek_ayna'] : [] as $em => $ed) {
                if (!is_string($em) || !isset(SEBO_EK_AYNA_IMZA[$em]) || !is_array($ed)) continue;
                $ozet['ek_' . $em] = $this->ekAynaSenkron($em, !empty($ed['hazir']), $tamIste, is_string($ed['imza'] ?? null) ? $ed['imza'] : null);
            }
            // Maliyet tanımları + güncel maliyet fiyatları (15 dakikada bir; kendi hatası diğer modülleri durdurmaz).
            $ozet['maliyet'] = $this->maliyetSenkron(!empty($nabiz['maliyet_hazir']), $tamIste);
            $this->son = ['fb' => 'tamam', 'hata_kategori' => '', 'kart_say' => $sayilar, 'son_tur' => date('Y-m-d H:i:s'),
                          'tur_ms' => (int)round((($this->saat)() - $bas) * 1000)];
            foreach ($this->gunceSon as $m => $g) $this->son[$m . '_gunce'] = $g;
            if ($this->kaynak instanceof SeboPdoOkuyucu && ($ok = $this->kaynak->alisOkunmayanKolonlar()) !== '') $this->son['alis_okunmayan'] = mb_substr($ok, 0, 1500);
            if ($tamIste) $this->istek(['islem' => 'tam_bitti']);
        } catch (SeboHata $e) {
            $this->son = ['fb' => 'hata', 'hata_kategori' => $e->kategori, 'son_tur' => date('Y-m-d H:i:s')];
            ($this->log)('Firebird hatası [' . $e->kategori . ']: ' . $e->getMessage());
            try { $this->istek(['islem' => 'hata', 'kategori' => $e->kategori, 'mesaj' => $e->getMessage()]); } catch (AjanSiteHatasi) {}
            return ['komut' => 'calis', 'aralik_sn' => $e->yenidenDenenebilir ? $aralik : max($aralik, 600), 'ozet' => ['hata' => $e->kategori]];
        }
        return ['komut' => 'calis', 'aralik_sn' => $aralik, 'ozet' => $ozet];
    }

    /** Hızlı bakış aralığı (sn); 0 = kapalı (eski site, "Durdur" ya da son tur Firebird hatası verdi). */
    public function hizliAralik(): int
    {
        return $this->hizliGunce === null ? 0 : $this->hizliSn;
    }

    /**
     * Turlar arasında ucuz bakış (1.16.0): SEBO günlüğü ilerledi mi ya da site kuyruğuna yeni iş girdi mi? true → hemen tur atılır.
     * Aynı iş ikinci kez erken tur başlatmaz (verilemeyen iş ajanı sürekli döndürmesin). Hata → false; hatayı normal tur raporlar.
     */
    public function hizliBak(): bool
    {
        if ($this->hizliAralik() === 0) return false;
        try {
            if ($this->kaynak instanceof SeboTazelenebilir) $this->kaynak->tazele();
            /** @var SeboPaletKaynagi $k */
            $k = $this->kaynak;
            if ($k->gunceSonRef() !== $this->hizliGunce) return true;
            $is = (int)($this->istek(['islem' => 'bekleyen'])['son_is'] ?? 0);
            if ($is > $this->hizliIs) { $this->hizliIs = $is; return true; }
        } catch (SeboHata | AjanSiteHatasi) {
            $this->hizliSn = 0;   // sıradaki normal tura kadar bakma
        }
        return false;
    }

    /**
     * Cari hareketleri aynası (CARIHAREKET). SEBO'da kendi GUNCE tipi yok ve satırlar belgeyle yeniden yazılır (REF değişir): artımlı
     * okuma güvenli değildir. Tam okuma yalnız cariyi etkileyen belgelerin GUNCE sonu siteninkini geçince, site noktası bilmiyorsa,
     * istenince ya da günde bir yapılır: REF sayfalarıyla tüm satırlar + cari_hareket_tam_bitti (site görülmeyen satırları kaldırır).
     */
    private function cariHareketSenkron(bool $hazir, bool $tamIste, ?int $siteGunce): string
    {
        if (!$hazir) return 'kurulum_yok';
        if (!$this->kaynak instanceof SeboCariHareketKaynagi) return 'kaynak_yok';
        $k = $this->kaynak;
        $simdi = (int)($this->saat)();
        $gunceSon = $k->cariGunceSonRef();
        $tam = $tamIste || $siteGunce === null || $gunceSon > $siteGunce || $simdi - (int)($this->durum->v['cari_hareket_son_tam'] ?? 0) >= SEBO_AJAN_TAM_ARALIK_SN;
        if (!$tam) { $this->gunceSon['cari_hareket'] = (int)$siteGunce; return 'degisiklik_yok'; }
        $kimlik = 'T' . date('ymdHis') . bin2hex(random_bytes(4));
        $son = 0; $okunan = 0;
        while (true) {
            $b = $k->cariHareketleriAralik($son, SEBO_AJAN_CARI_HAREKET_SAYFA);
            if (!$b) break;
            $this->istek(['islem' => 'cari_hareket', 'tam_kimlik' => $kimlik, 'satirlar' => ajan_cari_hareket_satirlari($b)]);
            $okunan += count($b);
            $son = max(array_map(static fn(array $r): int => (int)$r['REF'], $b));
            if (count($b) < SEBO_AJAN_CARI_HAREKET_SAYFA) break;
        }
        $this->istek(['islem' => 'cari_hareket_tam_bitti', 'tam_kimlik' => $kimlik, 'gunce_ref' => $gunceSon, 'okunan' => $okunan]);
        $this->durum->v['cari_hareket_son_tam'] = $simdi;
        $this->durum->kaydet();
        $this->gunceSon['cari_hareket'] = $gunceSon;
        ($this->log)("Cari hareketleri: tam okuma $okunan satır (GUNCE $gunceSon).");
        return 'tam ' . $okunan;
    }

    /**
     * Ek ayna modülü (çek, dövizli fiş, stok dönüşüm, transfer): imza sitedekinden farklıysa, tam istenince ya da günde bir modülün TÜM
     * kümeleri REF sayfalarıyla okunur ve gönderilir; sonunda ek_ayna_bitti (site her kümede sayı tutarsa görülmeyenleri siler ve imzayı
     * saklar). Site isteği reddederse yalnız bu modül atlanır (imza saklanmadığı için sonraki turda yeniden denenir).
     */
    private function ekAynaSenkron(string $modul, bool $hazir, bool $tamIste, ?string $siteImza): string
    {
        if (!$hazir) return 'kurulum_yok';
        if (!$this->kaynak instanceof SeboEkAynaKaynagi) return 'kaynak_yok';
        $k = $this->kaynak;
        $simdi = (int)($this->saat)();
        $durumAnahtar = 'ek_' . $modul . '_son_tam';
        if (!$tamIste && $simdi - (int)($this->durum->v['ek_' . $modul . '_hata'] ?? 0) < 3600) return 'hata_bekliyor';   // kalıcı hatadan sonra saatte bir dene
        try {
            return $this->ekAynaOku($k, $modul, $tamIste, $siteImza, $simdi, $durumAnahtar);
        } catch (SeboHata $e) {
            // Kalıcı SEBO hatası (şema/bekçi/yetki) yalnız bu modülü atlatır; bağlantı/kilit hatası tur genel hata yoluna.
            if (SeboHata::kategoriGecici($e->kategori)) throw $e;
            ($this->log)('Ek ayna (' . $modul . ') okunamadı [' . $e->kategori . ']: ' . $e->getMessage());
            try { $this->istek(['islem' => 'hata', 'kategori' => $e->kategori, 'mesaj' => 'Ek ayna ' . $modul . ': ' . $e->getMessage()]); } catch (AjanSiteHatasi) {}
            $this->durum->v['ek_' . $modul . '_hata'] = $simdi;   // her turda yeniden denemesin
            $this->durum->kaydet();
            return 'hata:' . $e->kategori;
        }
    }

    private function ekAynaOku(SeboEkAynaKaynagi $k, string $modul, bool $tamIste, ?string $siteImza, int $simdi, string $durumAnahtar): string
    {
        $imza = $k->ekAynaImza($modul);
        if (!$tamIste && $siteImza === $imza && $simdi - (int)($this->durum->v[$durumAnahtar] ?? 0) < SEBO_AJAN_TAM_ARALIK_SN) return 'degisiklik_yok';
        $kimlik = 'T' . date('ymdHis') . bin2hex(random_bytes(4));
        $okunan = [];
        try {
            foreach (array_keys(SEBO_EK_AYNA_SQL) as $kume) {   // modülün kümeleri: adı modül adı ya da "<modül>_…" (başlık önce)
                if ($kume !== $modul && !str_starts_with($kume, $modul . '_')) continue;
                $son = 0; $okunan[$kume] = 0;
                while (true) {
                    $b = $k->ekAynaSatirlar($kume, $son, SEBO_AJAN_EK_AYNA_SAYFA);
                    if (!$b) break;
                    $this->istek(['islem' => 'ek_ayna', 'modul' => $modul, 'kume' => $kume, 'tam_kimlik' => $kimlik, 'satirlar' => ajan_ek_ayna_satirlari($b)]);
                    $okunan[$kume] += count($b);
                    $son = max(array_map(static fn(array $r): int => (int)$r['REF'], $b));
                    if (count($b) < SEBO_AJAN_EK_AYNA_SAYFA) break;
                }
            }
            $this->istek(['islem' => 'ek_ayna_bitti', 'modul' => $modul, 'tam_kimlik' => $kimlik, 'imza' => $imza, 'okunan' => $okunan]);
        } catch (AjanSiteHatasi $e) {
            if ($e->getCode() === 0 || $e->getCode() >= 500 || $e->getCode() === 401) throw $e;   // ağ / sunucu / imza: tur genel hata yoluna
            ($this->log)('Ek ayna (' . $modul . ') reddedildi: ' . $e->getMessage());
            return 'hata';
        }
        $this->durum->v[$durumAnahtar] = $simdi;
        $this->durum->kaydet();
        ($this->log)('Ek ayna (' . $modul . '): tam okuma ' . json_encode($okunan) . '.');
        return 'tam ' . array_sum($okunan);
    }

    /**
     * Maliyet tanımları paketini (reçeteler, ortak tanımlar, güncel fiyatlar) siteye TAM olarak gönderir: 15 dakikada bir, gün
     * değişince ya da tam istenince. Bağlantı dışındaki SEBO hataları (şema/bekçi/yetki) yalnız bu modülü atlatır, siteye bildirilir.
     */
    private function maliyetSenkron(bool $hazir, bool $tamIste): string
    {
        if (!$hazir) return 'kurulum_yok';
        if (!$this->kaynak instanceof SeboMaliyetKaynagi) return 'kaynak_yok';
        $simdi = (int)($this->saat)();
        $gun = date('Y-m-d', $simdi);
        $son = (int)($this->durum->v['maliyet_son'] ?? 0);
        if (!$tamIste && ($this->durum->v['maliyet_gun'] ?? '') === $gun && $simdi - $son < SEBO_AJAN_MALIYET_ARALIK_SN) return 'bekliyor';
        try {
            $paket = ajan_maliyet_paketi($this->kaynak, $gun);
        } catch (SeboHata $e) {
            if (SeboHata::kategoriGecici($e->kategori)) throw $e;   // bağlantı/kilit: tur genel hata yoluna
            ($this->log)('Maliyet tanımları okunamadı [' . $e->kategori . ']: ' . $e->getMessage());
            try { $this->istek(['islem' => 'hata', 'kategori' => $e->kategori, 'mesaj' => 'Maliyet tanımları: ' . $e->getMessage()]); } catch (AjanSiteHatasi) {}
            $this->durum->v['maliyet_son'] = $simdi;   // her turda yeniden denemesin
            $this->durum->v['maliyet_gun'] = $gun;
            $this->durum->kaydet();
            return 'hata:' . $e->kategori;
        }
        $y = $this->istek(['islem' => 'maliyet'] + $paket);
        $this->durum->v['maliyet_son'] = $simdi;
        $this->durum->v['maliyet_gun'] = $gun;
        $this->durum->kaydet();
        return 'tamam ' . (int)($y['recete'] ?? 0) . ' reçete, ' . (int)($y['ortak'] ?? 0) . ' ortak, ' . (int)($y['fiyat'] ?? 0) . ' fiyat'
            . ($paket['fiyat_durum'] !== 'tamam' ? ' (' . $paket['fiyat_durum'] . ')' : '');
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

    /**
     * Ayna modülleri: 'palet' (Faz 2; IHRACATPALET, GUNCE 'PF'), 'yukleme' (araç yükleme; IHRACATYUKLEME, GUNCE 'AY'),
     * 'fatura' (IHRACATFATURASI, GUNCE 'İF'), 'alis' (ALISFATURASI, GUNCE 'AF'), 'stok_giris' (STOKGIRISFISI, GUNCE 'SG') ve
     * 'kasa' (KASAHAREKET, GUNCE 'KF'; satırı yok) ve 'satis' (SATISFATURASI, GUNCE 'SF'; alış ile aynı satır sözleşmesi).
     * Eylem adları: <modül> · <modül>_sil · <modül>_tam_bitti. Kaynak ilgili arayüzü taşımıyorsa 'kaynak_yok'.
     * @return array{tip:string,gunce:callable,aralik:callable,ref:callable,detay:callable,satir:callable,ad:string}
     */
    private static function aynaModulu(string $modul): array
    {
        return match ($modul) {
            'palet' => ['tip' => SeboPaletKaynagi::class, 'ad' => 'Palet fişleri', 'satir' => 'ajan_palet_satirlari',
                'gunce' => static fn($k, int $s, int $l): array => $k->paletGunce($s, $l), 'aralik' => static fn($k, int $s, int $l): array => $k->paletBasliklarAralik($s, $l),
                'ref' => static fn($k, array $r): array => $k->paletBasliklarRef($r), 'detay' => static fn($k, array $r): array => $k->paletDetaylar($r)],
            'yukleme' => ['tip' => SeboYuklemeKaynagi::class, 'ad' => 'Araç yüklemeleri', 'satir' => 'ajan_yukleme_satirlari',
                'gunce' => static fn($k, int $s, int $l): array => $k->yuklemeGunce($s, $l), 'aralik' => static fn($k, int $s, int $l): array => $k->yuklemeBasliklarAralik($s, $l),
                'ref' => static fn($k, array $r): array => $k->yuklemeBasliklarRef($r), 'detay' => static fn($k, array $r): array => $k->yuklemeDetaylar($r)],
            'fatura' => ['tip' => SeboFaturaKaynagi::class, 'ad' => 'İhracat faturaları', 'satir' => 'ajan_fatura_satirlari', 'sayfa' => SEBO_AJAN_FATURA_SAYFA,
                'gunce' => static fn($k, int $s, int $l): array => $k->faturaGunce($s, $l), 'aralik' => static fn($k, int $s, int $l): array => $k->faturaBasliklarAralik($s, $l),
                'ref' => static fn($k, array $r): array => $k->faturaBasliklarRef($r), 'detay' => static fn($k, array $r): array => $k->faturaDetaylar($r),
                'ek' => static fn($k, array $r): array => $k->faturaMaliyetler($r)],
            'alis' => ['tip' => SeboAlisKaynagi::class, 'ad' => 'Alış faturaları', 'satir' => 'ajan_alis_satirlari', 'sayfa' => SEBO_AJAN_ALIS_SAYFA,
                'gunce' => static fn($k, int $s, int $l): array => $k->alisGunce($s, $l), 'aralik' => static fn($k, int $s, int $l): array => $k->alisBasliklarAralik($s, $l),
                'ref' => static fn($k, array $r): array => $k->alisBasliklarRef($r), 'detay' => static fn($k, array $r): array => $k->alisDetaylar($r)],
            'stok_giris' => ['tip' => SeboStokGirisKaynagi::class, 'ad' => 'Stok giriş fişleri', 'satir' => 'ajan_alis_satirlari', 'sayfa' => SEBO_AJAN_ALIS_SAYFA,
                'gunce' => static fn($k, int $s, int $l): array => $k->stokGirisGunce($s, $l), 'aralik' => static fn($k, int $s, int $l): array => $k->stokGirisBasliklarAralik($s, $l),
                'ref' => static fn($k, array $r): array => $k->stokGirisBasliklarRef($r), 'detay' => static fn($k, array $r): array => $k->stokGirisDetaylar($r)],
            'satis' => ['tip' => SeboSatisKaynagi::class, 'ad' => 'Satış faturaları', 'satir' => 'ajan_alis_satirlari', 'sayfa' => SEBO_AJAN_ALIS_SAYFA,
                'gunce' => static fn($k, int $s, int $l): array => $k->satisGunce($s, $l), 'aralik' => static fn($k, int $s, int $l): array => $k->satisBasliklarAralik($s, $l),
                'ref' => static fn($k, array $r): array => $k->satisBasliklarRef($r), 'detay' => static fn($k, array $r): array => $k->satisDetaylar($r)],
            'kasa' => ['tip' => SeboKasaKaynagi::class, 'ad' => 'Kasa fişleri', 'satir' => 'ajan_kasa_satirlari', 'sayfa' => SEBO_AJAN_KASA_SAYFA,
                'gunce' => static fn($k, int $s, int $l): array => $k->kasaGunce($s, $l), 'aralik' => static fn($k, int $s, int $l): array => $k->kasaHareketleriAralik($s, $l),
                'ref' => static fn($k, array $r): array => $k->kasaHareketleriRef($r), 'detay' => static fn($k, array $r): array => []],
            default => throw new InvalidArgumentException('Bilinmeyen ayna modülü: ' . $modul),
        };
    }

    /**
     * SEBO belge aynası (palet fişi / araç yükleme). Tam okuma: istenince, site ilerleme noktası bilmiyorsa (ilk kurulum) ya da günde bir.
     * Tam: önce GUNCE'nin son REF'i alınır (okuma sırasında olan değişiklik sonraki artımlı turda yakalanır), sonra tüm
     * başlıklar REF sayfalarıyla okunur ve gönderilir; sonunda okunan sayı ile <modül>_tam_bitti (site, sayılar tutarsa görülmeyenleri silindi işaretler).
     * Artımlı: GUNCE'de site noktasından sonraki kayıtların belgeleri yeniden okunur; SEBO'da olmayan = <modül>_sil.
     * İlerleme noktası her partinin SONUNDA (tüm parçalar gittikten sonra) ilerletilir: yarıda kesilirse aynı parti yeniden okunur.
     */
    private function aynaSenkron(string $modul, bool $tamIste, bool $hazir, ?int $siteGunce): string
    {
        if (!$hazir) return 'kurulum_yok';
        $m = self::aynaModulu($modul);
        if (!$this->kaynak instanceof $m['tip']) return 'kaynak_yok';
        $k = $this->kaynak;
        $satir = $m['satir'];
        $sayfa = (int)($m['sayfa'] ?? SEBO_AJAN_PALET_SAYFA);   // tam okumada sayfa / artımlı turda istek başına belge
        $ek = $m['ek'] ?? null;                                  // ek satır kümesi (fatura: maliyet satırları)
        $satirlar = static function (array $b, array $refler) use ($k, $m, $ek, $satir): array {
            $d = []; $e = [];
            foreach (array_chunk($refler, 500) as $p) {
                array_push($d, ...($m['detay'])($k, $p));
                if ($ek !== null) array_push($e, ...$ek($k, $p));
            }
            return $ek !== null ? $satir($b, $d, $e) : $satir($b, $d);
        };
        $simdi = (int)($this->saat)();
        $durumAnahtar = $modul . '_son_tam';
        $tam = $tamIste || $siteGunce === null || $simdi - (int)($this->durum->v[$durumAnahtar] ?? 0) >= SEBO_AJAN_TAM_ARALIK_SN;
        if ($tam) {
            $gunceSon = $k->gunceSonRef();
            $kimlik = 'T' . date('ymdHis') . bin2hex(random_bytes(4));
            $son = 0; $okunan = 0;
            while (true) {
                $b = ($m['aralik'])($k, $son, $sayfa);
                if (!$b) break;
                $refler = array_map(static fn(array $r): int => (int)$r['REF'], $b);
                $this->istek(['islem' => $modul, 'tam_kimlik' => $kimlik, 'satirlar' => $satirlar($b, $refler)]);
                $okunan += count($b);
                $son = max($refler);
                if (count($b) < $sayfa) break;
            }
            $this->istek(['islem' => $modul . '_tam_bitti', 'tam_kimlik' => $kimlik, 'gunce_ref' => $gunceSon, 'okunan' => $okunan]);
            $this->durum->v[$durumAnahtar] = $simdi;
            $this->durum->kaydet();
            $this->gunceSon[$modul] = $gunceSon;
            ($this->log)($m['ad'] . ": tam okuma $okunan başlık (GUNCE $gunceSon).");
            return 'tam ' . $okunan;
        }
        $konum = (int)$siteGunce;
        $islenen = 0;
        while (true) {
            $g = ($m['gunce'])($k, $konum, SEBO_AJAN_GUNCE_SAYFA);
            if (!$g) break;
            $enSon = $konum;
            $belgeler = [];
            foreach ($g as $r) { $belgeler[(int)$r['BELGE_REF']] = true; $enSon = max($enSon, (int)$r['REF']); }
            foreach (array_chunk(array_keys($belgeler), min(500, $sayfa)) as $p) {
                $b = ($m['ref'])($k, $p);
                $var = array_map(static fn(array $r): int => (int)$r['REF'], $b);
                if ($b) $this->istek(['islem' => $modul, 'satirlar' => $satirlar($b, $var)]);
                $yok = array_values(array_diff($p, $var));
                if ($yok) $this->istek(['islem' => $modul . '_sil', 'refler' => $yok]);
            }
            $this->istek(['islem' => $modul, 'satirlar' => [], 'gunce_ref' => $enSon]);   // parti bitti → ilerleme noktası
            $islenen += count($belgeler);
            $konum = $enSon;
            if (count($g) < SEBO_AJAN_GUNCE_SAYFA) break;
        }
        $this->gunceSon[$modul] = $konum;
        return $islenen ? 'artimli ' . $islenen : 'degisiklik_yok';
    }

    /**
     * Faz 3: SEBO'ya gönderim. Kilitler: site anahtarı açık + hedef_db = bağlı FDB adı (site de ayrıca denetler) + yazıcı var.
     * Her iş kendi içinde ele alınır (bir işin hatası diğerlerini ve okuma turunu durdurmaz).
     */
    /** Bu ajanın yazabildiği gönderim modülleri (okuyucu yükleme okuyabiliyorsa araç yükleme de; eski site bu alanı yok sayar). @return list<string> */
    private function gonderimModulleri(): array
    {
        $m = ['palet_fisi', 'palet_duzelt', 'kart_cari', 'kart_stok', 'kart_ambalaj', 'kart_palet'];
        if ($this->kaynak instanceof SeboYuklemeKaynagi) array_push($m, 'arac_yukleme', 'yukleme_duzelt', 'yukleme_palet');
        if ($this->kaynak instanceof SeboStokGirisKaynagi) $m[] = 'stok_giris';
        if ($this->kaynak instanceof SeboAlisKaynagi) $m[] = 'alis_fatura';
        if ($this->kaynak instanceof SeboSatisKaynagi) $m[] = 'satis_fatura';
        if ($this->kaynak instanceof SeboTransferKaynagi) $m[] = 'transfer';
        if ($this->kaynak instanceof SeboKasaKaynagi) $m[] = 'kasa';
        if ($this->kaynak instanceof SeboCariFisKaynagi) array_push($m, 'dovizli', 'dekont');
        if ($this->kaynak instanceof SeboCekKaynagi) $m[] = 'cek';
        if ($this->kaynak instanceof SeboFaturaKaynagi) $m[] = 'ihracat_fatura';
        return $m;
    }

    private function gonderimTur(mixed $g): string
    {
        // Anahtar kapalıyken de site 'kontrol' > 0 bildirebilir: sonucu belirsiz işler SEBO'da SALT OKUNARAK çözülür (yazma YOK).
        if (!is_array($g) || (empty($g['acik']) && (int)($g['kontrol'] ?? 0) <= 0)) return 'kapali';
        if ($this->yaziciFabrika === null || !$this->kaynak instanceof SeboPaletKaynagi) return 'yazici_yok';
        if (!sebo_gonderim_db_ayni($this->dbAdi, (string)($g['hedef_db'] ?? ''))) {
            ($this->log)('Gönderim: hedef veritabanı (' . (string)($g['hedef_db'] ?? '') . ') bu ajanın bağlı olduğu veritabanı (' . $this->dbAdi . ') değil — YAZILMADI.');
            return 'hedef_db_farkli';
        }
        if ((int)($g['bekleyen'] ?? 0) + (int)($g['kontrol'] ?? 0) <= 0) return 'bos';
        $y = $this->istek(['islem' => 'gonderim_al', 'db' => $this->dbAdi, 'moduller' => $this->gonderimModulleri()]);
        $isler = is_array($y['isler'] ?? null) ? $y['isler'] : [];
        if (!$isler) return 'bos' . (($y['neden'] ?? '') !== '' ? ' (' . (string)$y['neden'] . ')' : '');
        /** @var array<string,SeboYazici> $yazicilar modül başına tek bağlantı (tur sonunda kapanır) */
        $yazicilar = [];
        $say = [];
        try {
            foreach ($isler as $is) {
                if (!is_array($is)) continue;
                $modul = (string)($is['modul'] ?? 'palet_fisi');
                if (!in_array($modul, $this->gonderimModulleri(), true)) {
                    ($this->log)('Gönderim iş #' . (int)($is['is_id'] ?? 0) . ': bilinmeyen modül (' . $modul . ') — atlandı.');
                    $say['modul_yok'] = ($say['modul_yok'] ?? 0) + 1;
                    continue;
                }
                $yazicilar[$modul] ??= ($this->yaziciFabrika)($modul);
                try {
                    $s = $this->gonderimIs($yazicilar[$modul], $modul, $is);
                } catch (AjanSiteHatasi $e) {
                    // Sonuç siteye ulaşmadı (ör. commit'ten hemen sonra ağ koptu): turu ve ayna okumasını BIRAKMA, sıradaki işe geç.
                    // Site işi zaman aşımında çözer (REF ayrıldıysa belirsiz → SEBO'da aranır; yeniden YAZILMAZ).
                    ($this->log)('Gönderim iş #' . (int)($is['is_id'] ?? 0) . ': sonuç siteye bildirilemedi — ' . $e->getMessage());
                    $s = 'site_hatasi';
                }
                $say[$s] = ($say[$s] ?? 0) + 1;
            }
        } finally {
            foreach ($yazicilar as $w) $w->kapat();
        }
        ksort($say);
        return implode(' ', array_map(static fn(string $k, int $n): string => "$k $n", array_keys($say), $say));
    }

    /** SEBO'daki tek kart (düzeltme yazıcısının kolon adlarıyla) ya da null. @return array<string,mixed>|null */
    private function kartOku(string $tur, int $ref): ?array
    {
        foreach ($this->kaynak->kartHam($tur) as $r) {
            if ((int)($r['REF'] ?? 0) === $ref) return $tur === 'cari' ? $r + ['UNVANI' => $r['ADI'] ?? null] : $r;
        }
        return null;
    }

    /** Tek iş: 'yaz' (tek transaction + tekrar okuma) ya da 'kontrol' (belirsiz: REF ile ara; YAZMAZ). @return string sonuç kısaltması */
    private function gonderimIs(SeboYazici $yazici, string $modul, array $is): string
    {
        /** @var SeboPaletKaynagi $k */
        $k = $this->kaynak;
        $duzelt = isset(SEBO_DUZELTME_TANIM[$modul]);           // var olan kaydı düzeltme (1.16.0)
        $yukleme = in_array($modul, ['arac_yukleme', 'yukleme_duzelt', 'yukleme_palet'], true);
        $taban = ['is_id' => (int)($is['is_id'] ?? 0), 'idempotency' => (string)($is['idempotency'] ?? '')];
        $sonuc = function (array $v) use ($taban): void { $this->istek($taban + ['islem' => 'gonderim_sonuc'] + $v); };
        try {
            $yuk = $duzelt ? sebo_duzeltme_yuk_dogrula($modul, $is['yuk'] ?? null)
                : ($yukleme ? sebo_yukleme_yuk_dogrula($is['yuk'] ?? null) : sebo_gonderim_yuk_dogrula($is['yuk'] ?? null));
        } catch (InvalidArgumentException $e) {
            ($this->log)('Gönderim iş #' . $taban['is_id'] . ': yük reddedildi — ' . $e->getMessage());
            if (($is['mod'] ?? '') === 'kontrol') {
                // Belirsiz iş yük olmadan da çözülmeli (yoksa sonsuza dek belirsiz kalır): yalnız REF'in SEBO'da olup olmadığına bak.
                $ref = (int)($is['sebo_ref'] ?? 0);
                if ($k instanceof SeboTazelenebilir) $k->tazele();
                try {
                    $kart = sebo_kart_modul_tur($modul);
                    $b = $ref > 0 ? ($kart !== null ? array_filter([$this->kartOku($kart, $ref)]) : ($yukleme ? $k->yuklemeBasliklarRef([$ref]) : ($modul === 'stok_giris' ? $k->stokGirisBasliklarRef([$ref]) : ($modul === 'alis_fatura' ? $k->alisBasliklarRef([$ref]) : ($modul === 'satis_fatura' ? $k->satisBasliklarRef([$ref])
                        : ($modul === 'transfer' ? array_filter([$k->transferOku($ref)['baslik'] ?? null]) : ($modul === 'kasa' ? $k->kasaHareketleriRef([$ref]) : ($modul === 'dovizli' ? array_filter([$k->dovizliOku($ref)]) : ($modul === 'dekont' ? array_filter([$k->cariDekontOku($ref)['baslik'] ?? null])
                        : ($modul === 'ihracat_fatura' ? $k->faturaBasliklarRef([$ref]) : ($modul === 'cek' ? array_filter([$k->cekDekontOku($ref)['baslik'] ?? null])
                        : $k->paletBasliklarRef([$ref])))))))))))) : [];
                } catch (SeboHata $h) {
                    return 'kontrol_okunamadi';
                }
                if (!$b) { $sonuc(['sonuc' => 'yok']); return 'kontrol_yok'; }
                $sonuc(['sonuc' => 'yazildi', 'sebo_ref' => $ref, 'belge_no' => (int)($b[0]['BELGE_NO'] ?? $ref), 'farklar' => ['yük doğrulanamadı, karşılaştırılamadı: ' . $e->getMessage()]]);
                return 'kontrol_bulundu';
            }
            $sonuc(['sonuc' => 'hata', 'kategori' => 'veri', 'mesaj' => 'Ajan yükü reddetti: ' . $e->getMessage(), 'yeniden' => false]);
            return 'gecersiz';
        }
        $tekrarOku = function (int $ref, ?int $belgeNo) use ($k, $yuk, $yukleme, $duzelt, $modul): array {
            // Yazıcının commit'i okuyucunun ESKİ anlık görüntüsünde görünmez → önce tazele (yoksa yazılan kayıt "yok" sanılır).
            if ($k instanceof SeboTazelenebilir) $k->tazele();
            try {
                if (($kart = sebo_kart_modul_tur($modul)) !== null) {
                    $b = $this->kartOku($kart, $ref);
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    $f = array_filter(sebo_duzeltme_farklar($modul, $yuk, $b, 'yeni'), static fn(string $a): bool => array_key_exists(SEBO_DUZELTME_TANIM[$modul][$a][2], $b));
                    return ['var' => true, 'farklar' => array_map(static fn(string $a): string => (SEBO_KART_ETIKET[$a] ?? $a) . ' SEBO\'da farklı', array_values($f)), 'belge_no' => $belgeNo ?? $ref];
                }
                if ($modul === 'palet_duzelt') {
                    $b = $k->paletBasliklarRef([$ref])[0] ?? null;
                    // 1.33.0: silmede (2. adım) başarı = fiş artık okunmuyor; okunuyorsa silinmemiştir (kontrolde "yazılmamış" sayılır).
                    if (($yuk['islem'] ?? '') === 'sil') return ['var' => true, 'farklar' => $b === null ? [] : ["fiş SEBO'da duruyor"], 'belge_no' => $belgeNo ?? (int)$yuk['belge_no']];
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => array_map(static fn(string $a): string => "$a SEBO'da farklı", sebo_palet_duzelt_farklar($yuk, $b, $k->paletDetaylar([$ref]), 'yeni')),
                            'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'stok_giris') {
                    /** @var SeboPaletKaynagi&SeboStokGirisKaynagi $k */
                    $b = $k->stokGirisBasliklarRef([$ref])[0] ?? null;
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_stok_giris_farklar($yuk, $b, $k->stokGirisDetaylar([$ref])), 'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'alis_fatura' || $modul === 'satis_fatura') {   // başlık ve satır kolonları stok giriş fişiyle aynıdır
                    /** @var SeboPaletKaynagi&SeboAlisKaynagi&SeboSatisKaynagi $k */
                    $b = ($modul === 'alis_fatura' ? $k->alisBasliklarRef([$ref]) : $k->satisBasliklarRef([$ref]))[0] ?? null;
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_stok_giris_farklar($yuk, $b, $modul === 'alis_fatura' ? $k->alisDetaylar([$ref]) : $k->satisDetaylar([$ref])), 'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'transfer') {
                    /** @var SeboPaletKaynagi&SeboTransferKaynagi $k */
                    $t = $k->transferOku($ref);
                    if ($t === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_transfer_farklar($yuk, $t['baslik'], $t['satirlar']), 'belge_no' => (int)($t['baslik']['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'kasa') {
                    /** @var SeboPaletKaynagi&SeboKasaKaynagi $k */
                    $b = $k->kasaHareketleriRef([$ref])[0] ?? null;
                    if (($yuk['islem'] ?? '') === 'sil') return ['var' => true, 'farklar' => $b === null ? [] : ["fiş SEBO'da duruyor"], 'belge_no' => $belgeNo ?? (int)$yuk['belge_no']];
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_kasa_farklar($yuk, $b), 'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'ihracat_fatura') {
                    /** @var SeboPaletKaynagi&SeboFaturaKaynagi $k */
                    $b = $k->faturaBasliklarRef([$ref])[0] ?? null;
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    $f = [];
                    $iptal = trim((string)($b['USER_ACT'] ?? '')) === 'İptal';
                    if ($yuk['islem'] === 'iptal') { if (!$iptal) $f[] = 'fatura iptal edilmemiş'; }
                    elseif ($yuk['islem'] === 'duzelt') { if ($iptal || sebo_ihracat_fatura_farklar($yuk, $b, $k->faturaDetaylar([$ref]), $k->faturaMaliyetler([$ref]))) $f[] = 'fatura SEBO\'da farklı'; }
                    elseif ($iptal || (int)($b['CARI_REF'] ?? 0) !== $yuk['fis']['cari_ref'] || abs((float)($b['TUTAR'] ?? 0) - (float)sebo_ihracat_fatura_toplam($yuk)['tutar']) >= 0.01) $f[] = 'fatura SEBO\'da farklı';
                    return ['var' => true, 'farklar' => $f, 'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'cek') {
                    /** @var SeboPaletKaynagi&SeboCekKaynagi $k */
                    $t = $k->cekDekontOku($ref);
                    if ($t === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_cek_farklar($yuk, $t['baslik'], $t['satirlar']), 'belge_no' => (int)($t['baslik']['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'dovizli') {
                    /** @var SeboPaletKaynagi&SeboCariFisKaynagi $k */
                    $b = $k->dovizliOku($ref);
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_dovizli_farklar($yuk, $b), 'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'dekont') {
                    /** @var SeboPaletKaynagi&SeboCariFisKaynagi $k */
                    $t = $k->cariDekontOku($ref);
                    if ($t === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_dekont_farklar($yuk, $t['baslik'], $t['satirlar']), 'belge_no' => (int)($t['baslik']['BELGE_NO'] ?? 0)];
                }
                if ($modul === 'yukleme_palet') {
                    /** @var SeboPaletKaynagi&SeboYuklemeKaynagi $k */
                    $b = $k->yuklemeBasliklarRef([$ref])[0] ?? null;
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    return ['var' => true, 'farklar' => sebo_yukleme_palet_farklar($yuk, $b, $k->yuklemeDetaylar([$ref])), 'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($duzelt) {
                    /** @var SeboPaletKaynagi&SeboYuklemeKaynagi $k */
                    $b = $k->yuklemeBasliklarRef([$ref])[0] ?? null;
                    if ($b === null) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    // Okuyucunun okuyamadığı alan (ör. bozuk bayt) fark sayılmaz; yazıcı aynı transaction içinde zaten tekrar okudu.
                    $f = array_filter(sebo_duzeltme_farklar($modul, $yuk, $b, 'yeni'), static fn(string $a): bool => array_key_exists(SEBO_DUZELTME_TANIM[$modul][$a][2], $b));
                    return ['var' => true, 'farklar' => array_map(static fn(string $a): string => "$a SEBO'da farklı", array_values($f)), 'belge_no' => (int)($b['BELGE_NO'] ?? 0)];
                }
                if ($yukleme) {
                    /** @var SeboPaletKaynagi&SeboYuklemeKaynagi $k */
                    $b = $k->yuklemeBasliklarRef([$ref]);
                    if (!$b) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                    $pf = array_values(array_filter(array_map(static fn(array $d): int => (int)$d['paletfisi_ref'], $yuk['detay'])));
                    $farklar = sebo_yukleme_karsilastir($yuk, $b[0], $k->yuklemeDetaylar([$ref]), $belgeNo, $k->paletBasliklarRef($pf));
                    return ['var' => true, 'farklar' => $farklar, 'belge_no' => (int)($b[0]['BELGE_NO'] ?? 0)];
                }
                $b = $k->paletBasliklarRef([$ref]);
                if (!$b) return ['var' => false, 'farklar' => [], 'belge_no' => null];
                return ['var' => true, 'farklar' => sebo_gonderim_karsilastir($yuk, $b[0], $k->paletDetaylar([$ref]), $belgeNo), 'belge_no' => (int)($b[0]['BELGE_NO'] ?? 0)];
            } catch (SeboHata $e) {
                return ['var' => null, 'farklar' => ['tekrar okunamadı: ' . $e->getMessage()], 'belge_no' => null];
            }
        };
        $ad = sebo_kart_modul_tur($modul) !== null ? 'Kart' : ($duzelt ? 'Düzeltme' : ($yukleme ? 'Araç yükleme' : 'Gönderim'));
        if (($is['mod'] ?? '') === 'kontrol') {
            $ref = (int)($is['sebo_ref'] ?? 0);
            $o = $tekrarOku($ref, isset($is['sebo_belge_no']) ? (int)$is['sebo_belge_no'] : null);
            if ($o['var'] === null) return 'kontrol_okunamadi';   // sonraki turda yeniden kontrol
            // Düzeltmede kayıt hep vardır: yeni değerler yoksa düzeltme yazılmamıştır.
            if ($duzelt && ($yuk['islem'] ?? '') !== 'ekle' && $o['farklar']) $o = ['var' => false, 'farklar' => [], 'belge_no' => null];
            if ($o['var'] === false) { $sonuc(['sonuc' => 'yok']); ($this->log)("$ad kontrol: REF $ref SEBO'da yok (yazılmamış)."); return 'kontrol_yok'; }
            $sonuc(['sonuc' => 'yazildi', 'sebo_ref' => $ref, 'belge_no' => $o['belge_no'], 'farklar' => $o['farklar']]);
            ($this->log)("$ad kontrol: REF $ref SEBO'da bulundu" . ($o['farklar'] ? ' (fark var)' : '') . '.');
            return 'kontrol_bulundu';
        }
        try {
            $r = $yazici->yaz($yuk, function (int $ref, int $belgeNo) use ($taban): void {
                $this->istek($taban + ['islem' => 'gonderim_rezerv', 'sebo_ref' => $ref, 'belge_no' => $belgeNo]);
            });
        } catch (SeboYazmaBelirsiz $e) {
            ($this->log)("$ad iş #" . $taban['is_id'] . ': commit sonucu belirsiz (REF ' . $e->ref . ') — yeniden YAZILMAYACAK, aranacak.');
            try { $sonuc(['sonuc' => 'belirsiz', 'mesaj' => $e->getMessage()]); } catch (AjanSiteHatasi) {}
            return 'belirsiz';
        } catch (SeboHata $e) {
            ($this->log)("$ad iş #" . $taban['is_id'] . ': geri alındı [' . $e->kategori . '] ' . $e->getMessage());
            $sonuc(['sonuc' => 'hata', 'kategori' => $e->kategori, 'mesaj' => $e->getMessage(), 'yeniden' => $e->yenidenDenenebilir]);
            return 'hata';
        } catch (InvalidArgumentException $e) {
            ($this->log)("$ad iş #" . $taban['is_id'] . ': yazılmadı — ' . $e->getMessage());
            $sonuc(['sonuc' => 'hata', 'kategori' => 'veri', 'mesaj' => $e->getMessage(), 'yeniden' => false]);
            return 'hata';
        } catch (AjanSiteHatasi $e) {
            // Rezerv siteye ulaşmadı → Firebird transaction geri alındı, hiçbir şey yazılmadı. Site işi zaman aşımında yeniden kuyruğa alır.
            ($this->log)("$ad iş #" . $taban['is_id'] . ': rezerv bildirilemedi, yazılmadı — ' . $e->getMessage());
            return 'rezerv_yok';
        }
        $o = $tekrarOku($r['ref'], $r['belge_no']);
        $farklar = $o['var'] === false ? ['commit sonrası SEBO\'da bulunamadı'] : $o['farklar'];
        $sonuc(['sonuc' => 'yazildi', 'sebo_ref' => $r['ref'], 'belge_no' => $r['belge_no'], 'farklar' => $farklar]);
        ($this->log)("$ad iş #" . $taban['is_id'] . ': SEBO\'ya yazıldı — belge no ' . $r['belge_no'] . ', REF ' . $r['ref'] . ($farklar ? ' (tekrar okumada fark var)' : ' (tekrar okuma eşit)') . '.');
        return $farklar ? 'yazildi_fark' : 'yazildi';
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

/** Modülün yazıcısı (ajan ve testler AYNI fabrikayı kullanır). @param array<string,string> $fb */
function ajan_yazici(string $modul, #[\SensitiveParameter] array $fb): SeboYazici
{
    if ($modul === 'palet_duzelt') return new SeboPaletDuzeltYazici($fb);
    if ($modul === 'yukleme_palet') return new SeboYuklemePaletYazici($fb);
    if ($modul === 'stok_giris') return new SeboStokGirisYazici($fb);
    if ($modul === 'alis_fatura') return new SeboAlisYazici($fb);
    if ($modul === 'satis_fatura') return new SeboSatisYazici($fb);
    if ($modul === 'transfer') return new SeboTransferYazici($fb);
    if ($modul === 'kasa') return new SeboKasaYazici($fb);
    if ($modul === 'dovizli') return new SeboDovizliYazici($fb);
    if ($modul === 'dekont') return new SeboCariDekontYazici($fb);
    if ($modul === 'cek') return new SeboCekYazici($fb);
    if ($modul === 'ihracat_fatura') return new SeboFaturaYazici($fb);
    if (sebo_kart_modul_tur($modul) !== null) return new SeboKartYazici($fb, $modul);
    if (isset(SEBO_DUZELTME_TANIM[$modul])) return new SeboDuzeltYazici($fb, $modul);
    return $modul === 'arac_yukleme' ? new SeboYuklemeYazici($fb) : new SeboPaletYazici($fb);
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
