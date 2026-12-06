<?php
// =============================================================================
// HKS PANEL - SOAP İSTEMCİSİ
// HKS (Hal Kayıt Sistemi) web servisine cURL ile doğrudan bağlanır.
// Captcha yok; kimlik doğrulama UserName + Password + ServicePassword ile.
// Bu dosya, Node.js server.js'teki SOAP mantığının birebir PHP çevirisidir.
// =============================================================================

// Test ortamı kapısı (v504): APP_ORTAM test iken HKS'e HİÇBİR istek gitmez. Dosya kendi başına
// require edilebildiği için (CLI testleri) yardımcıyı burada kendisi yükler.
require_once __DIR__ . '/../config/ortam.php';

const HKS_SVC_NS = 'http://www.gtb.gov.tr//WebServices';
const HKS_NS_SC = 'http://schemas.datacontract.org/2004/07/GTB.HKS.Bildirim.ServiceContract';
const HKS_NS_MODEL = 'http://schemas.datacontract.org/2004/07/GTB.HKS.Bildirim.Model';
// Genel servisi (Iller/Ilceler/Beldeler/Depolar/Subeler/HalIciIsyeri) DTO'ları
// AYRI namespace kullanır — Bildirim.ServiceContract DEĞİL. İstek parametreleri
// (IlId, IlceId, TcKimlikVergiNo) bu namespace'te gönderilmezse sunucu 0 kabul
// edip boş liste döner. (Canlı İller yanıtından doğrulandı.)
const HKS_NS_GENEL_SC = 'http://schemas.datacontract.org/2004/07/GTB.HKS.Genel.ServiceContract';
const HKS_NS_GENEL_MODEL = 'http://schemas.datacontract.org/2004/07/GTB.HKS.Genel.Model';

// Servis endpoint'i — adres kalıbı config.php'den gelir (HKS_YENI_ENDPOINT
// bayrağı eski/yeni arasında seçim yapar; bkz. config.php'deki geçiş notu).
// Sabitler tanımlı değilse (bu dosya config.php olmadan, örn. CLI testinden
// require edilmişse) eski adrese düşülür — testler ağ çağrısı yapmaz, yalnız
// fonksiyonun tanımlı olması yeterlidir.
function hks_endpoint($servis) {
  $yeni  = defined('HKS_YENI_ENDPOINT') && HKS_YENI_ENDPOINT;
  $kalip = $yeni
    ? (defined('HKS_ENDPOINT_YENI') ? HKS_ENDPOINT_YENI : 'https://ws.gtb.gov.tr:8443/HKS%sService')
    : (defined('HKS_ENDPOINT_ESKI') ? HKS_ENDPOINT_ESKI : 'https://hks.hal.gov.tr/WebServices/%sService.svc');
  return sprintf($kalip, $servis);
}

$GLOBALS['HKS_HATA_ACIKLAMA'] = [
  'GTBGLB00000001' => 'Beklenmeyen hata oluştu (sunucu taraflı).',
  'GTBGLB00000011' => 'Kullanıcı bilgileri yanlış.',
  'GTBGLB00000012' => 'Kullanıcı belli bir süre bloklandı.',
  'GTBGLB00000013' => 'Kullanıcı bilgilerinden en az biri boş.',
  'GTBGLB00000014' => 'Servis şifresi geçici olarak iptal edilmiş.',
  'GTBGLB00000015' => 'Bu servis için yetkiniz yok.',
];

function hks_esc($s) {
  return htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

// ── Doğum tarihi (GTB 07.03 / 12.03.2025 duyuruları) ─────────────────────────
// Kayıtsız ikinci kişide TC ile birlikte doğum tarihi zorunlu hâle geldi.
// Girdi olarak HTML <input type="date"> çıktısı (YYYY-MM-DD) ya da kullanıcının
// elle yazdığı GG.AA.YYYY kabul edilir; boş/geçersiz girdide BOŞ DİZE döner ve
// çağıran taraf alanı hiç göndermez (zorunluluk denetimi ayrı yerde yapılır).
//
// KESİN BİLGİ (canlı WSDL, eski ve yeni uç — 01/02.10.2026):
//   IkinciKisiBilgileriDTO = AdSoyad, CepTel, DogumTarihi (xs:STRING), Eposta,
//   KisiSifat, TcKimlikVergiNo, YurtDisiMi — Order'sız, ALFABETİK.
//   • KONUM sabittir: CepTel ile KisiSifat arası. "Sona koymak" alanı sunucuda
//     SESSİZCE düşürür (07.09'daki "doğum tarihi girilmelidir" buydu).
//   • TİP metindir: WCF dönüştürmez, metni GTB kodu kendisi tarihe çevirir ve
//     beklediği biçim HİÇBİR YERDE yazmıyor. GTB'nin örnek isteği
//     "01.01.1980 00:00:00" kullanıyor — gün = ay olduğu için gün/ay sırasını
//     SINAMAYAN bir örnek. "Mernis'te bulunamadı" (satır HataKodu 21) sunucunun
//     ANLADIĞI tarih + TC ile kişinin bulunamadığını söyler; TC'nin ya da
//     tarihin yanlış olduğunu DEĞİL. Ayrıntı: docs/HKS_MERNIS_ILK_KAYIT_ANALIZ.md
//
// BİÇİM beyaz listeden seçilir (hks_dogum_bicimleri). Varsayılan config
// HKS_DOGUM_BICIMI; yalnız GERÇEK künye üreten, öncesinde KAYITSIZ doğrulanmış
// bir gönderim başka bir biçimi kalıcı kılabilir (hks_dogum_bicim_ogren).
// Yönetici, tek kullanımlık bir "deney biçimi" ile bir sonraki gönderimi farklı
// biçimle yaptırabilir (api.php taslak_gonder + tani.php).
function hks_dogum_bicimleri() {
  return [
    'gtb'       => 'GG.AA.YYYY 00:00:00 (GTB örneği)',
    'gtb_oglen' => 'GG.AA.YYYY 12:00:00',
    'gtb_tarih' => 'GG.AA.YYYY',
    'iso'       => 'YYYY-AA-GGT00:00:00',
    'iso_oglen' => 'YYYY-AA-GGT12:00:00',
    'iso_tarih' => 'YYYY-AA-GG',
  ];
}

function hks_dogum_bicim_gecerli($b) {
  return is_string($b) && array_key_exists($b, hks_dogum_bicimleri());
}

function hks_dogum_tarihi_xml($deger, $bicimZorla = null) {
    $s = trim((string)$deger);
    if ($s === '') return '';
    // GG.AA.YYYY veya GG/AA/YYYY → YYYY-MM-DD
    if (preg_match('/^(\d{2})[.\/](\d{2})[.\/](\d{4})$/', $s, $m)) {
        $s = $m[3] . '-' . $m[2] . '-' . $m[1];
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return '';
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return '';
    // Biçim: çağrıdan zorlanmadıysa sabitten, sabit de yoksa (CLI testleri
    // config.php'siz require edebilir) GTB biçimi. Beyaz liste dışı → GTB.
    $bicim = $bicimZorla !== null
        ? $bicimZorla
        : (defined('HKS_DOGUM_BICIMI') ? HKS_DOGUM_BICIMI : 'gtb');
    if (!hks_dogum_bicim_gecerli($bicim)) $bicim = 'gtb';
    [$y, $a, $g] = [$m[1], $m[2], $m[3]];
    switch ($bicim) {
      case 'gtb_oglen': return "$g.$a.$y 12:00:00";
      case 'gtb_tarih': return "$g.$a.$y";
      case 'iso':       return "$y-$a-{$g}T00:00:00";
      case 'iso_oglen': return "$y-$a-{$g}T12:00:00";
      case 'iso_tarih': return "$y-$a-$g";
      default:          return "$g.$a.$y 00:00:00";
    }
}

// Doğum tarihinin SINIFI — kişisel veri tutmadan teşhis kaydına yazılır.
// Gün/ay takası (en-US ayrıştırma) hipotezini ayırmak için yeterlidir.
function hks_dogum_sinifi($deger) {
  $xml = hks_dogum_tarihi_xml($deger, 'iso_tarih');
  if ($xml === '') return '';
  [, $a, $g] = array_map('intval', explode('-', $xml));
  if ($g === $a) return 'gun=ay';
  return $g > 12 ? 'gun>12' : 'gun<=12';
}

// Yürürlükteki biçim: öğrenilen (kanıtlı künyeden) → config → 'gtb'.
// Konum artık bir değişken DEĞİLDİR (her zaman alfabetik); 'konum' anahtarı
// yalnız teşhis çıktısı ve eski kayıtlarla uyum için döner.
function hks_dogum_varyant_coz($varyant = null) {
  if (is_array($varyant) && hks_dogum_bicim_gecerli($varyant['bicim'] ?? null)) {
    return ['konum' => 'alfabetik', 'bicim' => $varyant['bicim']];
  }
  $ogrenilen = hks_dogum_varyant_ogrenilen();
  if ($ogrenilen) return $ogrenilen;
  $b = defined('HKS_DOGUM_BICIMI') ? HKS_DOGUM_BICIMI : 'gtb';
  return ['konum' => 'alfabetik', 'bicim' => hks_dogum_bicim_gecerli($b) ? $b : 'gtb'];
}

// Öğrenilen biçim. hks_kv YOKSA (CLI testleri hks_soap.php'yi db.php'siz
// require eder) sessizce null döner — bu dosya DB'ye bağımlı hâle GELMEZ.
// Eski kayıtlardaki 'konum' (ör. 'son') YOK SAYILIR; yalnız 'bicim' okunur ve
// yalnız künyeyle kanıtlanmış kayıt (kanitli=true) geçerlidir. Eski merdivenin
// başarısız istekten yazdığı kayıtlar bu yüzden kendiliğinden devre dışıdır.
function hks_dogum_varyant_ogrenilen() {
  if (!function_exists('hks_kv_oku')) return null;
  try { $v = hks_kv_oku('dogum_varyant', null); }
  catch (Throwable $e) { return null; }
  if (!is_array($v) || empty($v['kanitli']) || !hks_dogum_bicim_gecerli($v['bicim'] ?? null)) return null;
  return ['konum' => 'alfabetik', 'bicim' => $v['bicim']];
}

// Bir biçimi kalıcı kılar. YALNIZ şu koşulların hepsinde çağrılmalıdır:
// gerçek künye üretildi + doğum tarihi gönderildi + kişi gönderimden hemen
// önce KAYITSIZ doğrulandı (yoksa KPS hiç sorulmamış olabilir; künye biçimin
// doğruluğunu kanıtlamaz). Bu koşullar hks_bildirim_kaydet() içinde denetlenir.
function hks_dogum_bicim_ogren($bicim, $kanit = '') {
  if (!function_exists('hks_kv_yaz') || !hks_dogum_bicim_gecerli($bicim)) return;
  try {
    hks_kv_yaz('dogum_varyant', [
      'konum' => 'alfabetik', 'bicim' => $bicim, 'kanitli' => true,
      'zaman' => date('c'), 'kanit' => (string)$kanit,
    ]);
  } catch (Throwable $e) { error_log('[hks] dogum bicimi yazilamadi: ' . $e->getMessage()); }
}

// "Doğum tarihini gönderdik ama sunucu OKUMADI" durumu.
//
// İKİ HATA İKİ AYRI ŞEYDİR, karıştırmayın:
//   • "... doğum tarihi girilmelidir"      → alan sunucuya ULAŞMADI (boş/atlandı).
//   • "Tc kimlik ... Mernis'te bulunamadı" → alan ulaştı ama TC + SUNUCUNUN
//     ANLADIĞI tarih ile kişi bulunamadı. Bu, verinin yanlış olduğu anlamına
//     GELMEZ — metin tarihe çevrilirken yanlış yorumlanmış olabilir (gün/ay).
// Teşhis ekranı bu ayrımı kullanır; otomatik yeniden gönderim YAPILMAZ.
function hks_dogum_okunmadi_mi($sonuc) {
  // GÜVENLİK KİLİDİ: tek bir satır cevabı bile dönmüşse HKS isteği İŞLEMİŞTİR
  // ve künye oluşmuş OLABİLİR — tekrar göndermek MÜKERRER bildirim ve rüsum
  // demektir. Yalnız zarf düzeyinde tümden reddedilmiş (hiç BildirimKayitCevap
  // dönmemiş, yani hiçbir şey oluşmamış) istek tekrar denenebilir.
  if (!empty($sonuc['sonuclar'])) return false;
  $m = (string)($sonuc['genelHata'] ?? '');
  if ($m === '') return false;
  $n = mb_strtolower(str_replace(['İ', 'I'], ['i', 'ı'], $m), 'UTF-8');
  if (strpos($n, 'doğum tarihi') === false && strpos($n, 'dogum tarihi') === false) return false;
  foreach (['girilmelidir', 'giriniz', 'zorunlu', 'boş olamaz', 'gönderilmelidir'] as $ip) {
    if (strpos($n, $ip) !== false) return true;
  }
  return false;
}

// Teşhis çıktısındaki kimlik bilgilerini maskeler. İstek zarfında Password /
// ServicePassword / UserName bulunur; teşhis ekranı veya günlük bunları ASLA
// göstermemelidir. (Bildirim akışı zaten yalnız <Istek> bloğunu geçirir; bu
// fonksiyon zarfın tamamının geçtiği durumlar için ikinci settir.)
function hks_istek_maskele($xml) {
  $s = (string)$xml;
  foreach (['Password', 'ServicePassword', 'UserName'] as $alan) {
    $s = preg_replace('#<' . $alan . '>.*?</' . $alan . '>#s', '<' . $alan . '>***</' . $alan . '>', $s);
  }
  return preg_replace('/\s+/', ' ', substr($s, 0, 4000));
}

// Bağlantı/HTTP hatası. Mesaj metni eskisiyle AYNI; yalnız cURL hata numarası
// ($errno) taşınır: belirsiz_gonderim_lib.php 6/7/35/60'ı "istek HKS'e hiç ulaşmadı"
// sayar, geri kalan her şey (28 zaman aşımı, 52/56, HTTP 5xx) BELİRSİZDİR.
if (!class_exists('HksAgHatasi', false)) {
  class HksAgHatasi extends Exception {
    public $errno = 0;
  }
}

// SOAP zarfını gönder, cevap gövdesini döndür
function hks_soap_cagir($servis, $metod, $icerikXml) {
  // TEST ORTAMI: canlı veritabanı kopyasında gerçek bildirim gitmesin. errno 7 = "istek hiç gitmedi":
  // belirsiz-gönderim işareti YAZILMAZ, taslak geri konur (belirsiz_gonderim_lib.php 6/7/35/60'ı böyle sayar).
  if (app_dis_gonderim_kapali()) {
    $__ex = new HksAgHatasi('Test ortamında HKS bağlantısı kapalı (APP_ORTAM=test); hiçbir istek gönderilmedi.');
    $__ex->errno = 7;
    throw $__ex;
  }
  $zarf =
    '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>' .
    $icerikXml . '</s:Body></s:Envelope>';
  $action = HKS_SVC_NS . '/I' . $servis . 'Service/' . $metod;

  $ch = curl_init(hks_endpoint($servis));
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $zarf,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_HTTPHEADER => [
      'Content-Type: text/xml; charset=utf-8',
      'SOAPAction: "' . $action . '"',
    ],
    // HKS üretim sertifikası geçerli; doğrulama açık kalsın.
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
  ]);
  $cevap = curl_exec($ch);
  if ($cevap === false) {
    $hata = curl_error($ch);
    $__errno = curl_errno($ch);
    curl_close($ch);
    $__ex = new HksAgHatasi('Bağlantı hatası: ' . $hata);
    $__ex->errno = (int)$__errno;
    throw $__ex;
  }
  $GLOBALS['HKS_SON_HAM'] = is_string($cevap) ? $cevap : '';  // teşhis: son ham (namespace'li) yanıt
  $kod = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($kod !== 200) {
    throw new HksAgHatasi('HTTP ' . $kod . ': ' . substr($cevap, 0, 800), (int)$kod);
  }
  return $cevap;
}

// Teşhis: en son SOAP çağrısının ham (namespace'li) yanıtı — kırpılmış.
function hks_son_ham($limit = 3500) {
  $h = $GLOBALS['HKS_SON_HAM'] ?? '';
  return preg_replace('/\s+/', ' ', substr((string)$h, 0, $limit));
}
// Teşhis: son yanıttaki tüm xmlns URI'lerini (benzersiz) listeler — namespace tespiti için.
function hks_ns_listesi() {
  $h = $GLOBALS['HKS_SON_HAM'] ?? '';
  preg_match_all('/xmlns(?::[A-Za-z0-9_]+)?="([^"]+)"/', (string)$h, $m);
  return array_values(array_unique($m[1]));
}
// Teşhis: son yanıtın ilk ~1200 karakterini XML etiketleri GÖRÜNÜR biçimde döndürür
// (< ve > yerine ‹ › konur — böylece tarayıcı innerHTML'de etiketleri yutmaz).
function hks_son_ham_gorunur($limit = 1600) {
  $h = preg_replace('/\s+/', ' ', substr((string)($GLOBALS['HKS_SON_HAM'] ?? ''), 0, $limit));
  return strtr($h, ['<' => '‹', '>' => '›']);
}

// Namespace öneklerini soy: <a:KunyeNo> -> <KunyeNo>
function hks_sadelestir($xml) {
  return preg_replace('/<(\/?)[A-Za-z0-9_]+:/', '<$1', $xml);
}
function hks_deger($xml, $etiket) {
  if (preg_match('/<' . $etiket . '(?:\s[^>]*)?>([\s\S]*?)<\/' . $etiket . '>/', $xml, $m)) {
    return $m[1];
  }
  return null;
}
function hks_bloklar($xml, $etiket) {
  preg_match_all('/<' . $etiket . '(?:\s[^>]*)?>([\s\S]*?)<\/' . $etiket . '>/', $xml, $m);
  return $m[1];
}
function hks_islem_kontrol($xml) {
  $kod = hks_deger($xml, 'IslemKodu');
  if ($kod === 'GTBWSRV0000001') return null;
  $hatalar = [];
  foreach (hks_bloklar($xml, 'ErrorModel') as $b) {
    $mesaj = trim((string)hks_deger($b, 'Mesaj'));
    $aciklama = isset($GLOBALS['HKS_HATA_ACIKLAMA'][$mesaj]) ? $GLOBALS['HKS_HATA_ACIKLAMA'][$mesaj] : null;
    $hatalar[] = $aciklama ? ($mesaj . ' — ' . $aciklama) : ($mesaj ?: ('Hata kodu: ' . hks_deger($b, 'HataKodu')));
  }
  return count($hatalar) ? implode(' | ', $hatalar) : ('İşlem başarısız (' . ($kod ?: 'kod yok') . ')');
}

// Ortak istek zarfı: Istek + Password + ServicePassword + UserName (şema sırası)
function hks_taban_istek($zarfAdi, $istekXml, $cfg) {
  return '<' . $zarfAdi . ' xmlns="' . HKS_SVC_NS . '">' .
    $istekXml .
    '<Password>' . hks_esc($cfg['password']) . '</Password>' .
    '<ServicePassword>' . hks_esc($cfg['servicePassword']) . '</ServicePassword>' .
    '<UserName>' . hks_esc($cfg['userName']) . '</UserName>' .
    '</' . $zarfAdi . '>';
}

// Ad/Id listesi döndüren basit servisler
function hks_liste_getir($servis, $metod, $zarfAdi, $dtoEtiket, $adAlani, $cfg) {
  $xml = hks_soap_cagir($servis, $metod, hks_taban_istek($zarfAdi, '<Istek/>', $cfg));
  $duz = hks_sadelestir($xml);
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($metod . ': ' . $hata);
  $sonuc = [];
  foreach (hks_bloklar($duz, $dtoEtiket) as $b) {
    $ad = trim((string)hks_deger($b, $adAlani));
    if ($ad !== '') {
      $sonuc[] = ['id' => (int)hks_deger($b, 'Id'), 'ad' => $ad];
    }
  }
  return $sonuc;
}

// Tüm referans listeleri
function hks_tum_listeler($cfg) {
  return [
    'zaman' => date('c'),
    'urunler' => hks_liste_getir('Urun', 'UrunServiceUrunler', 'BaseRequestMessageOf_UrunlerIstek', 'UrunDTO', 'UrunAdi', $cfg),
    'ulkeler' => hks_liste_getir('Genel', 'GenelServisUlkeler', 'BaseRequestMessageOf_UlkelerIstek', 'UlkeDTO', 'UlkeAdi', $cfg),
    'isletmeTurleri' => hks_liste_getir('Genel', 'GenelServisIsletmeTurleri', 'BaseRequestMessageOf_IsletmeTurleriIstek', 'IsletmeTuruDTO', 'IsletmeTuruAdi', $cfg),
    'sifatlar' => hks_liste_getir('Bildirim', 'BildirimServisSifatListesi', 'BaseRequestMessageOf_SifatIstek', 'SifatDTO', 'SifatAdi', $cfg),
    'bildirimTurleri' => hks_liste_getir('Bildirim', 'BildirimServisBildirimTurleri', 'BaseRequestMessageOf_BildirimTurleriIstek', 'BildirimTuruDTO', 'BildirimTuruAdi', $cfg),
    'belgeTipleri' => hks_liste_getir('Bildirim', 'BildirimServisBelgeTipleriListesi', 'BaseRequestMessageOf_BelgeTipleriIstek', 'BelgeTipiDTO', 'BelgeTipiAdi', $cfg),
  ];
}

// ── Referanssız bildirim için ürün referansları (Satın Alım akışı) ────────
// HKS'te Satın Alım REFERANSSIZ bildirimdir: künye seçilmez, malın tam tanımı
// girilir. docx (BildirimMalBilgileriDTO) şu yardımcı servisleri işaret eder:
//   MalinNiteligi → UrunServiceMalinNiteligi
//   MalinKodNo    → UrunServiceUrunler        (zaten 'urunler' olarak var)
//   UretimSekli   → UrunServiceUretimSekilleri
//   MalinCinsiId  → UrunServiceUrunCinsleri
//   MiktarBirimId → UrunServiceUrunBirimleri
// Zarf/DTO adları mevcut desenden türetildi; KESİN DEĞİL. Bu yüzden her servis
// TEK TEK denenir — biri hata verse de diğerleri döner, hata metni raporlanır.
function hks_urun_listeleri($cfg) {
  $tanim = [
    'nitelikler'    => ['UrunServiceMalinNiteligi',    'BaseRequestMessageOf_MalinNiteligiIstek',   'MalinNiteligiDTO',  'MalinNiteligiAdi'],
    'uretimSekli'   => ['UrunServiceUretimSekilleri',  'BaseRequestMessageOf_UretimSekilleriIstek', 'UretimSekliDTO',    'UretimSekliAdi'],
    // DİKKAT: alan adı UrunBirimAdi (UrunBirim*i*Adi DEĞİL) — canlı yanıttan doğrulandı.
    'birimler'      => ['UrunServiceUrunBirimleri',    'BaseRequestMessageOf_UrunBirimleriIstek',   'UrunBirimiDTO',     'UrunBirimAdi'],
  ];
  $sonuc = ['zaman' => date('c'), 'hatalar' => []];
  foreach ($tanim as $anahtar => [$metod, $zarf, $dto, $adAlani]) {
    try {
      $sonuc[$anahtar] = hks_liste_getir('Urun', $metod, $zarf, $dto, $adAlani, $cfg);
      // Teşhis: DTO'nun TÜM alanlarını görmek için ilk bloğu ham olarak da ver
      // (UrunCinsiDTO'da hangi üst-kimlik alanı var — ürün/tür — bunu gösterir).
      $__h = hks_son_ham(4000);
      if (preg_match('/<[a-z]:' . $dto . '>.*?<\/[a-z]:' . $dto . '>/s', $__h, $__m)) {
        $sonuc['ornek'][$anahtar] = strtr($__m[0], ['<' => '‹', '>' => '›']);
      }
      if (!count($sonuc[$anahtar])) {
        $sonuc['hatalar'][$anahtar] = 'Boş liste döndü. HAM: ' . substr($__h, 0, 700);
      }
    } catch (Throwable $e) {
      $sonuc[$anahtar] = [];
      $sonuc['hatalar'][$anahtar] = $e->getMessage();
    }
  }
  return $sonuc;
}

// Ürün cinsleri — ÜRÜNE BAĞLIDIR (istek UrunId alır). DTO: UrunCinsiAdi, Id,
// UretimSekliId, UrunId, UrunKodu, Ithalmi. Aynı cins adı her ÜRETİM ŞEKLİ için
// ayrı kayıt olarak döner (Geleneksel/Organik/İyi Tarım) — bu yüzden seçim
// yapılırken üretim şekline göre de süzülmelidir.
// docx kuralı: İthalat işlemlerinde yalnız Ithalmi=true olan cinsler, ithalat
// dışı işlemlerde yalnız Ithalmi=false olanlar kullanılabilir.
function hks_urun_cinsleri($cfg, $urunId, &$ham = null) {
  $istek = '<Istek xmlns:a="' . HKS_NS_SC . '"><a:UrunId>' . (int)$urunId . '</a:UrunId></Istek>';
  $xml = hks_soap_cagir('Urun', 'UrunServiceUrunCinsleri',
    hks_taban_istek('BaseRequestMessageOf_UrunCinsleriIstek', $istek, $cfg));
  $duz  = hks_sadelestir($xml);
  $ham  = preg_replace('/\s+/', ' ', substr($duz, 0, 1200));
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception('UrunCinsleri: ' . $hata . ' || HAM: ' . $ham);

  $sonuc = [];
  foreach (hks_bloklar($duz, 'UrunCinsiDTO') as $b) {
    $ad = trim((string)hks_deger($b, 'UrunCinsiAdi'));
    if ($ad === '') continue;
    $ith = (string)hks_deger($b, 'Ithalmi');
    $sonuc[] = [
      'id'            => (int)hks_deger($b, 'Id'),
      'ad'            => $ad,
      'uretimSekliId' => (int)hks_deger($b, 'UretimSekliId'),
      'urunId'        => (int)hks_deger($b, 'UrunId'),
      'urunKodu'      => trim((string)hks_deger($b, 'UrunKodu')),
      'ithal'         => (stripos($ith, 'true') !== false),
    ];
  }
  return $sonuc;
}

// Güvenli tarih pencereleri — HKS "iki tarih arası en fazla 1 ay" sınırına
// (docx: "İki tarih arasındaki en fazla 1 ay gönderilmesine izin verilmiştir")
// KESİN uyumlu [baslangic, bitis] çiftleri üretir; en yeniden en eskiye sıralı.
//
// ÖNCEKİ SÜRÜM (hks_bir_ay_once) takvim ayı aritmetiği kullanıyordu: bitişin
// GÜNÜNÜ bir önceki aya taşı, ay daha kısaysa güne kırp (örn. 31 Mart → 28 Şubat).
// Bu, bitiş günü 29/30/31 olup "1 ay önce"si Şubat'a denk geldiğinde HKS'in
// kabul ettiğinden 1-3 gün DAHA UZUN bir pencere üretiyordu: 28 Şubat → 29 Mart
// gerçekte 29 gündür, ama HKS'in "1 ay" ölçütü (28 Şubat + 1 ay = 28 Mart) bunu
// aşıyor sayıyor → servis "Bitiş Tarihi, başlangıç tarihinden en fazla 1 ay
// büyük olabilir" hatasıyla reddediyordu (Şubat'ın en geç günü 28/29 olduğu için
// bu aralıkta HİÇBİR takvim-ayı-eşleşmesi bu kısıtı sağlayamaz — matematiksel
// olarak imkânsız). Sabit 27 günlük adım, en kısa ay olan Şubat'ın (28 gün)
// bile altında kalır; bu yüzden HKS hangi kesin algoritmayı kullanırsa kullansın
// üretilen pencere "1 ay" sınırını asla aşmaz. Dış sınır ($hedef) yalnızca kaç
// pencere gerektiğini belirler, HKS'e hiç gönderilmez — küçük gün oynamaları
// zararsızdır.
function hks_guvenli_pencereler($aySayisi) {
  $ay = max(1, (int)$aySayisi);
  $simdi = new DateTime();
  $hedef = (clone $simdi)->modify('-' . $ay . ' months');
  $pencereler = [];
  $bitis = $simdi;
  while ($bitis > $hedef) {
    $baslangic = (clone $bitis)->modify('-27 days');
    if ($baslangic < $hedef) $baslangic = clone $hedef;
    $pencereler[] = [$baslangic, $bitis];
    $bitis = $baslangic;
  }
  return $pencereler;
}

// Tek pencere için referans künye sorgusu.
// $baslangic/$bitis NULL ise tarih GÖNDERİLMEZ → HKS "son 50 künye" döndürür
// (docx: tarihler opsiyonel; verilirse 50 sınırı kalkar ama en fazla 1 ay aralık).
// HKS web sitesindeki künye ekranı da tarihsiz çalışır.
// Tek pencere için referans künye sorgusu. Tarih aralığı HER ZAMAN gönderilir
// (docx: iki tarih arası en fazla 1 ay) — bu yüzden çağıran taraf aylık
// pencerelere bölmek zorundadır (bkz. hks_kunyeleri_getir).
function hks_kunye_penceresi($cfg, $secenek, DateTime $baslangic, DateTime $bitis) {
  $p = ['<Istek xmlns:a="' . HKS_NS_SC . '">'];
  $p[] = '<a:BaslangicTarihi>' . $baslangic->format('Y-m-d\TH:i:s') . '</a:BaslangicTarihi>';
  $p[] = '<a:BitisTarihi>' . $bitis->format('Y-m-d\TH:i:s') . '</a:BitisTarihi>';
  $p[] = '<a:KalanMiktariSifirdanBuyukOlanlar>true</a:KalanMiktariSifirdanBuyukOlanlar>';
  // KisiSifat YALNIZ $secenek['kisiSifat'] > 0 ise gider (alfabetik: KalanMiktari… < KisiSifat < KunyeNo).
  // HKS bu filtreyle "kişi hangi sıfatla bildirim aldıysa o sıfatla referans künye kullanabilir"
  // kuralını uygular; listeden düşen künyeler o sıfatla UYUMSUZDUR (istenen davranış).
  // Anahtar yoksa/0 ise filtre gönderilmez (eski davranış, XML birebir aynı).
  if ((int)($secenek['kisiSifat'] ?? 0) > 0) $p[] = '<a:KisiSifat>' . (int)$secenek['kisiSifat'] . '</a:KisiSifat>';
  $p[] = '<a:KunyeNo>0</a:KunyeNo>';
  $p[] = '<a:MalinSahibiTcKimlikVergiNo>' . hks_esc($cfg['vergiNo']) . '</a:MalinSahibiTcKimlikVergiNo>';
  if (!empty($secenek['urunId'])) $p[] = '<a:UrunId>' . (int)$secenek['urunId'] . '</a:UrunId>';
  $p[] = '</Istek>';

  $xml = hks_soap_cagir('Bildirim', 'BildirimServisReferansKunyeler',
    hks_taban_istek('BaseRequestMessageOf_ReferansKunyeIstek', implode('', $p), $cfg));
  $duz = hks_sadelestir($xml);
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($hata);

  $sonuc = [];
  foreach (hks_bloklar($duz, 'ReferansKunyeDTO') as $b) {
    $sonuc[] = [
      'kunyeNo' => hks_deger($b, 'KunyeNo'),
      'tarih' => substr((string)hks_deger($b, 'BildirimTarihi'), 0, 10),
      'urun' => hks_deger($b, 'MalinAdi'),
      'cins' => hks_deger($b, 'MalinCinsi'),
      'tur' => hks_deger($b, 'MalinTuru'),
      'kalan' => (float)hks_deger($b, 'KalanMiktar'),
      'miktar' => (float)hks_deger($b, 'MalinMiktari'),
      'birim' => hks_deger($b, 'MiktarBirimiAd'),
      'uretici' => hks_deger($b, 'UreticiTcKimlikVergiNo'),
      // Malın GELDİĞİ yerin işletme türü / işyeri (docx: ReferansKunyeDTO'ya
      // GidecekYerTuruId + GidecekIsyeriId eklendi). İstek şemasında işyeri
      // türü FİLTRESİ yok; bu yüzden filtre yanıt üzerinden uygulanır.
      'isletmeTuruId' => (int)hks_deger($b, 'GidecekYerTuruId'),
      'isyeriId'      => (int)hks_deger($b, 'GidecekIsyeriId'),
    ];
  }
  return $sonuc;
}

// Güvenli pencereleri sırayla sorgula, birleştir (mükerrer künyeleri ayıkla).
// Tarih HER ZAMAN gönderilir (docx: pencere başına en fazla 1 ay) — bu yüzden
// geniş bir aralık için birden çok ardışık SOAP çağrısı gerekir.
function hks_kunyeleri_getir($cfg, $secenek) {
  $ay = max(1, min(60, (int)($secenek['aySayisi'] ?? 12)));  // varsayılan 1 yıl, azami 5 yıl
  $birlesik = [];
  foreach (hks_guvenli_pencereler($ay) as [$baslangic, $bitis]) {
    foreach (hks_kunye_penceresi($cfg, $secenek, $baslangic, $bitis) as $k) $birlesik[$k['kunyeNo']] = $k;
  }
  $sonuc = array_values($birlesik);

  // İşyeri türü filtresi — HKS istek şemasında böyle bir alan YOK; künyenin
  // GidecekYerTuruId'si (yanıttan) ile eşleşenler süzülür. 0/boş = tüm türler.
  $isyTur = (int)($secenek['isletmeTuruId'] ?? 0);
  if ($isyTur > 0) {
    $sonuc = array_values(array_filter($sonuc, fn($k) => (int)$k['isletmeTuruId'] === $isyTur));
  }

  // Sıralama: 'azalan' = yeni → eski (HKS sitesi varsayılanı), 'artan' = eski → yeni.
  $azalan = (($secenek['sirala'] ?? 'artan') === 'azalan');
  usort($sonuc, function ($a, $b) use ($azalan) {
    $c = strcmp((string)$a['tarih'], (string)$b['tarih']);
    return $azalan ? -$c : $c;
  });
  return $sonuc;
}

// Bildirim kayıt XML'i (100 künyeye kadar tek istekte)
// İki mod:
//  • YURT DIŞI (mevcut/varsayılan): IkinciKisi.YurtDisiMi=true, GidecekUlkeId,
//    MalinSatisFiyat gönderilir. (Satış + yurt dışı ihracat)
//  • YURT İÇİ ($ortak['yurtIci']): IkinciKisi (KisiSifat+TcKimlikVergiNo+YurtDisiMi=false),
//    GidecekIsyeriId (işletme türüne göre depo/şube/hal içi), Sevk Etme'de fiyat YOK.
// DataContract alan sırası her karmaşık tipte ALFABETİK (case-sensitive).
function hks_bildirim_xml($satirlar, $ortak, $varyant = null) {
  $yurtIci = !empty($ortak['yurtIci']);
  // $varyant: ['bicim' => ...] — DogumTarihi biçimi. null → yürürlükteki
  // (öğrenilen ya da config). Yalnız hks_bildirim_kaydet() verir (deney biçimi).
  $vy = hks_dogum_varyant_coz($varyant);
  // Fiyat gönderilsin mi? Yurt dışı (mevcut) → her zaman. Yurt içi → frontend'in
  // 'fiyatGonder' bayrağı (Sevk Etme=false, yurt içi Satış=true). Geriye dönük:
  // bayrak yoksa (mevcut export) fiyat gönderilir.
  $fiyatGonder = $yurtIci ? !empty($ortak['fiyatGonder']) : true;

  $kayitlar = [];
  foreach ($satirlar as $i => $s) {
    $uid = 'HKSPHP-' . time() . '-' . $i . '-' . bin2hex(random_bytes(3));

    // — Mal bilgileri —
    // REFERANSSIZ ($ortak['referanssiz']): malın TAM tanımı zorunlu (docx
    // "Referanssız Bildirimlerde": MalinKodNo, UrunCinsi, UretimSekli,
    // UretimIl/Ilce/BeldeId boş olamaz; İthalat sıfatında GelenUlkeId de).
    // REFERANSLI: künye zaten malı tanımlar → miktar (+ Satış/Satın Alım'da fiyat).
    // DataContract alfabetik sıra korunur.
    if (!empty($ortak['referanssiz'])) {
      $m = [];
      $m[] = '<b:AnalizeGonderilecekMi>' . (!empty($ortak['analiz']) ? 'true' : 'false') . '</b:AnalizeGonderilecekMi>';
      if (!empty($ortak['gelenUlkeId'])) $m[] = '<b:GelenUlkeId>' . (int)$ortak['gelenUlkeId'] . '</b:GelenUlkeId>';
      $m[] = '<b:MalinCinsiId>' . (int)$ortak['malinCinsiId'] . '</b:MalinCinsiId>';
      $m[] = '<b:MalinKodNo>' . (int)$ortak['malinKodNo'] . '</b:MalinKodNo>';
      $m[] = '<b:MalinMiktari>' . (float)$s['miktar'] . '</b:MalinMiktari>';
      $m[] = '<b:MalinNiteligi>' . (int)$ortak['malinNiteligi'] . '</b:MalinNiteligi>';
      if ($fiyatGonder) $m[] = '<b:MalinSatisFiyat>' . (float)($ortak['fiyat'] ?? 0) . '</b:MalinSatisFiyat>';
      $m[] = '<b:MiktarBirimId>' . (int)$ortak['miktarBirimId'] . '</b:MiktarBirimId>';
      $m[] = '<b:UretimBeldeId>' . (int)$ortak['uretimBeldeId'] . '</b:UretimBeldeId>';
      $m[] = '<b:UretimIlId>' . (int)$ortak['uretimIlId'] . '</b:UretimIlId>';
      $m[] = '<b:UretimIlceId>' . (int)$ortak['uretimIlceId'] . '</b:UretimIlceId>';
      $m[] = '<b:UretimSekli>' . (int)$ortak['uretimSekli'] . '</b:UretimSekli>';
      $mal = implode('', $m);
    } else {
      $mal = '<b:MalinMiktari>' . (float)$s['miktar'] . '</b:MalinMiktari>';
      if ($fiyatGonder) $mal .= '<b:MalinSatisFiyat>' . (float)($ortak['fiyat'] ?? 0) . '</b:MalinSatisFiyat>';
    }

    // — İkinci kişi (b: alfabetik: AdSoyad, CepTel, DogumTarihi, Eposta,
    //   KisiSifat, TcKimlikVergiNo, YurtDisiMi) —
    // Kılavuz 0.1.14: karşı taraf GTB'de KAYITLI değilse "Eposta" hariç tüm
    // bilgileri gönderilmelidir (AdSoyad + CepTel).
    // GTB 12.03.2025 duyurusu: KPS sorgulamalarında TC ile birlikte DOĞUM TARİHİ
    // zorunlu hâle geldi — "Sistemde kayıtlı olmayan kişi bildirimleri için T.C.
    // kimlik numarası ve doğum tarihi bilgilerinin girilmesi gerekmektedir."
    // `DogumTarihi` YALNIZ DOLUYSA gönderilir: böylece kayıtlı ikinci kişili ve
    // yurt dışı akışlar (alan hiç doldurulmaz) BİREBİR eskisi gibi kalır.
    // CepTel yalnız RAKAM ve 0'SIZ 10 hane gider (v625: HKS baştaki 0'ı kabul
    // etmiyor) — kullanıcı "0532 123 45 67" yazmış olabilir → "5321234567".
    if ($yurtIci) {
      $cep = hks_cep_normalize($ortak['ikinciCep'] ?? '');
      $ik = [];
      if (!empty($ortak['ikinciAd']))  $ik[] = '<b:AdSoyad>' . hks_esc(trim($ortak['ikinciAd'])) . '</b:AdSoyad>';
      if ($cep !== '')                 $ik[] = '<b:CepTel>' . $cep . '</b:CepTel>';
      // DogumTarihi ALFABETİK konumda (CepTel ile KisiSifat arası) — canlı
      // WSDL'de alan xs:string ve Order'sız; başka konum sunucuda SESSİZCE
      // düşer. Biçim $vy['bicim'] (beyaz liste) — bkz. hks_dogum_tarihi_xml.
      $dt = hks_dogum_tarihi_xml($ortak['ikinciDogumTarihi'] ?? '', $vy['bicim']);
      if ($dt !== '') $ik[] = '<b:DogumTarihi>' . hks_esc($dt) . '</b:DogumTarihi>';
      $ik[] = '<b:KisiSifat>' . (int)$ortak['ikinciSifatId'] . '</b:KisiSifat>';
        // TC/VKN yalnız RAKAM gider. Kirli değer (boşluk/nokta/tire) KPS'te kişiyi
      // buldurmaz; arayüz temizliyor ama SON SÖZ sunucudadır (eski taslaklar,
      // önbellekten sunulan eski app.html, doğrudan API çağrısı).
      $ik[] = '<b:TcKimlikVergiNo>' . hks_esc(hks_tc_normalize($ortak['ikinciTc'])) . '</b:TcKimlikVergiNo>';
      $ik[] = '<b:YurtDisiMi>false</b:YurtDisiMi>';
      $ikinci = implode('', $ik);
    } else {
      $ikinci = '<b:YurtDisiMi>true</b:YurtDisiMi>';
    }

    // — Gidecek yer (b: alfabetik) —
    $gidecek = [];
    if (!empty($ortak['plaka']))      $gidecek[] = '<b:AracPlakaNo>' . hks_esc($ortak['plaka']) . '</b:AracPlakaNo>';
    if (!empty($ortak['belgeNo']))    $gidecek[] = '<b:BelgeNo>' . hks_esc($ortak['belgeNo']) . '</b:BelgeNo>';
    if (!empty($ortak['belgeTipiId'])) $gidecek[] = '<b:BelgeTipi>' . (int)$ortak['belgeTipiId'] . '</b:BelgeTipi>';
    if ($yurtIci && !empty($ortak['hedefAdres'])) {
      // Kılavuz 0.1.14: "İkinci kişi kayıtlı değilse GidecekYerIlId/IlceId/
      // BeldeId '0' olamaz." KAYITSIZ ikinci kişinin HER yurt içi türünde
      // (yurt içi Satış'ta kayıtsız alıcı VE Üreticiden Sevk Alım'da kayıtsız
      // üretici — bu tür zaten yalnız kayıtsız üretici içindir) geçerlidir.
      // Bu dal `$ortak['hedefAdres']` bayrağına göre GENEL çalışır; hangi
      // bildirim türünün bu bayrağı ne zaman set ettiği app.html'de belirlenir
      // (P1 düzeltmesi — bkz. app.html turDegisti/btnMalTaslak).
      // Alfabetik: GidecekYerBeldeId, GidecekYerIlId, GidecekYerIlceId, GidecekYerIsletmeTuruId
      $gidecek[] = '<b:GidecekYerBeldeId>' . (int)$ortak['beldeId'] . '</b:GidecekYerBeldeId>';
      $gidecek[] = '<b:GidecekYerIlId>' . (int)$ortak['ilId'] . '</b:GidecekYerIlId>';
      $gidecek[] = '<b:GidecekYerIlceId>' . (int)$ortak['ilceId'] . '</b:GidecekYerIlceId>';
      $gidecek[] = '<b:GidecekYerIsletmeTuruId>' . (int)$ortak['isletmeTuruId'] . '</b:GidecekYerIsletmeTuruId>';
    } elseif ($yurtIci) {
      // Kılavuz 0.1.14: "İkinci kişi kayıtlı ise GidecekIsyeriId..." — kayıtlı
      // alıcı (yurt içi Satış) / Sevk Etme / Satın Alım (mal bize geldiği için
      // kendi işyerimiz). Üreticiden Sevk Alım BU DALA GİRMEZ — o tür yalnız
      // kayıtsız üretici içindir, dolayısıyla her zaman yukarıdaki adres dalını
      // kullanır (hedefAdres=true, app.html tarafından set edilir).
      $gidecek[] = '<b:GidecekIsyeriId>' . (int)$ortak['gidecekIsyeriId'] . '</b:GidecekIsyeriId>';
      // KAYITSIZ ikinci kişide (Satın Alım) kılavuz 0.1.14 1189-1193: gidecek
      // yer İl/İlçe/Belde "0 olamaz". GTB'nin resmi 195 (Satın Alım) örneği
      // işyeriyle BİRLİKTE gönderiyor. Değerler işyerinin kendi kaydından gelir
      // ve api.php taslak_gonder'de, kişi gönderimden hemen önce KAYITSIZ
      // doğrulanınca $ortak['gidecekAdres']'e konur — kayıtlı kişide hiç eklenmez.
      // WSDL sırası: GidecekIsyeriId < GidecekUlkeId < GidecekYerBeldeId <
      // GidecekYerIlId < GidecekYerIlceId < GidecekYerIsletmeTuruId.
      $ga = $ortak['gidecekAdres'] ?? null;
      if (is_array($ga) && (int)($ga['ilId'] ?? 0) > 0 && (int)($ga['ilceId'] ?? 0) > 0 && (int)($ga['beldeId'] ?? 0) > 0) {
        $gidecek[] = '<b:GidecekYerBeldeId>' . (int)$ga['beldeId'] . '</b:GidecekYerBeldeId>';
        $gidecek[] = '<b:GidecekYerIlId>' . (int)$ga['ilId'] . '</b:GidecekYerIlId>';
        $gidecek[] = '<b:GidecekYerIlceId>' . (int)$ga['ilceId'] . '</b:GidecekYerIlceId>';
      }
      $gidecek[] = '<b:GidecekYerIsletmeTuruId>' . (int)$ortak['isletmeTuruId'] . '</b:GidecekYerIsletmeTuruId>';
    } else {
      $gidecek[] = '<b:GidecekUlkeId>' . (int)$ortak['ulkeId'] . '</b:GidecekUlkeId>';
      $gidecek[] = '<b:GidecekYerIsletmeTuruId>' . (int)$ortak['isletmeTuruId'] . '</b:GidecekYerIsletmeTuruId>';
    }

    $kayitlar[] = '<a:BildirimKayitIstek>' .
      '<a:BildirimMalBilgileri>' . $mal . '</a:BildirimMalBilgileri>' .
      '<a:BildirimTuru>' . (int)$ortak['bildirimTuruId'] . '</a:BildirimTuru>' .
      '<a:BildirimciBilgileri><b:KisiSifat>' . (int)$ortak['sifatId'] . '</b:KisiSifat></a:BildirimciBilgileri>' .
      '<a:IkinciKisiBilgileri>' . $ikinci . '</a:IkinciKisiBilgileri>' .
      '<a:MalinGidecekYerBilgileri>' . implode('', $gidecek) . '</a:MalinGidecekYerBilgileri>' .
      // Referanssız bildirimlerde "0" gönderilir (docx).
      '<a:ReferansBildirimKunyeNo>' .
        (!empty($ortak['referanssiz']) ? '0' : preg_replace('/\D/', '', (string)$s['kunyeNo'])) .
      '</a:ReferansBildirimKunyeNo>' .
      '<a:UniqueId>' . $uid . '</a:UniqueId>' .
      '</a:BildirimKayitIstek>';
  }
  return '<Istek xmlns:a="' . HKS_NS_SC . '" xmlns:b="' . HKS_NS_MODEL . '">' . implode('', $kayitlar) . '</Istek>';
}

// TEK GÖNDERİM — bir varyantla bir kez BildirimKaydet çağırır.
// Doğrudan ÇAĞIRMAYIN: dışarıya açık yol hks_bildirim_kaydet()'tir (öğrenme
// kuralları ve teşhis orada). İkinci bir gönderim yolu açmak, iki yolun ayrışması ve
// ayrışan tarafın sessizce hatalı bildirim göndermesi demektir.
function hks_bildirim_kaydet_tek($cfg, $satirlar, $ortak, $varyant = null) {
  $istekXml = hks_bildirim_xml($satirlar, $ortak, $varyant);
  $xml = hks_soap_cagir('Bildirim', 'BildirimServisBildirimKaydet',
    hks_taban_istek('BaseRequestMessageOf_ListOf_BildirimKayitIstek', $istekXml, $cfg));
  $duz = hks_sadelestir($xml);
  $genelHata = hks_islem_kontrol($duz);

  $sonuclar = [];
  foreach (hks_bloklar($duz, 'BildirimKayitCevap') as $b) {
    $sonuclar[] = [
      'yeniKunyeNo' => hks_deger($b, 'YeniKunyeNo'),
      'hataKodu' => (int)hks_deger($b, 'HataKodu'),
      'mesaj' => hks_deger($b, 'Mesaj'),
      'miktar' => (float)hks_deger($b, 'MalinMiktari'),
      'rusum' => (float)hks_deger($b, 'RusumMiktari'),
      'kayitTarihi' => hks_deger($b, 'KayitTarihi'),
      'uniqueId' => hks_deger($b, 'UniqueId'),
    ];
  }

  // TEŞHİS: hata varsa ham (şifresiz) yanıtı da döndür — kök nedeni görmek için.
  // ($duz namespace'siz yanıttır; şifreler yalnızca İSTEK'te bulunur, yanıtta değil.)
  $hataVar = $genelHata !== null || count(array_filter($sonuclar, fn($s) => (int)$s['hataKodu'] !== 0)) > 0;
  $ham = $hataVar ? preg_replace('/\s+/', ' ', substr($duz, 0, 1500)) : '';

  // TEŞHİS — İSTEK TARAFI. Şimdiye kadar YALNIZ yanıt görülebiliyordu; bir alanın
  // (ör. DogumTarihi) tele gerçekten çıkıp çıkmadığı GÖRÜLEMİYORDU. "Mernis'te
  // bulunamadı" hatasında asıl soru budur: doğum tarihi gönderildi mi, hangi
  // biçimde, sunucu onu okudu mu? Alan yoksa/atlandıysa KPS yalnız TC ile
  // sorgulanır ve tam olarak bu hata döner.
  // GÜVENLİK: $istekXml YALNIZCA <Istek> bloğudur; Password/ServicePassword/
  // UserName bu bloğun DIŞINDA, hks_taban_istek() tarafından eklenir — yani
  // buradan şifre sızmaz. hks_istek_maskele() ileride zarfın tamamı geçilirse
  // diye savunma amaçlı ikinci bir settir.
  // Başarıda da döner: "neden geçti?" sorusu ancak teldeki istekle cevaplanır
  // (05.09 yanılgısı başarılı isteğin hiç görülmemesinden çıktı). Yalnız
  // ekranda gösterilir, kalıcı kayda YAZILMAZ (kişisel veri içerir).
  $hamIstek = hks_istek_maskele($istekXml);

  return ['genelHata' => $genelHata, 'sonuclar' => $sonuclar, 'ham' => $ham, 'hamIstek' => $hamIstek];
}

// GÖNDERİM (dışarıya açık tek yol). TEK SOAP çağrısı — otomatik yeniden
// deneme YOKTUR (eski konum/biçim merdiveni kaldırıldı: konum WSDL'le sabit,
// biçim ise yalnız yöneticinin bilinçli, tek kullanımlık deneyiyle değişir).
//
// $secenek:
//   'bicim'          → bu gönderim için DogumTarihi biçimi (beyaz liste). Yoksa
//                      yürürlükteki biçim (öğrenilen → config).
//   'kayitsizDogrulandi' → (bilgi) kişi gönderimden hemen önce KAYITSIZ bulundu;
//                      yalnız teşhis kaydı için. Biçim OTOMATİK ÖĞRENİLMEZ: sitede
//                      yeni Sorgula'lanmış kişide yanlış biçim de künye üretir ve
//                      kalıcı yanlış ayar yazardı. Kalıcı yapmak yöneticinin elle
//                      işlemidir (halkayit/dogum_deney.php → hks_dogum_bicim_ogren).
// Dönüşe teşhis alanları eklenir: dogumVaryant, dogumTel (teldeki metin),
// dogumDeneyGecti (deney biçimiyle künye çıktı).
function hks_bildirim_kaydet($cfg, $satirlar, $ortak, $secenek = []) {
  $v = hks_dogum_varyant_coz(isset($secenek['bicim']) ? ['bicim' => $secenek['bicim']] : null);
  $dogumTel = hks_dogum_tarihi_xml($ortak['ikinciDogumTarihi'] ?? '', $v['bicim']);

  @set_time_limit(120);
  $sonuc = hks_bildirim_kaydet_tek($cfg, $satirlar, $ortak, $v);

  $kunyeVar = false;
  foreach ($sonuc['sonuclar'] as $r) {
    if ((string)$r['yeniKunyeNo'] !== '' && (string)$r['yeniKunyeNo'] !== '0' && !(int)$r['hataKodu']) { $kunyeVar = true; break; }
  }
  $deneyGecti = $kunyeVar && $dogumTel !== '' && isset($secenek['bicim']);

  $sonuc['dogumVaryant'] = $v;
  $sonuc['dogumTel'] = $dogumTel;
  $sonuc['dogumDeneyGecti'] = $deneyGecti;
  return $sonuc;
}

// İşyerinin İl/İlçe/Belde'si — kayıtsız ikinci kişili Satın Alım'da gidecek
// yer adresi için (kılavuz 1189-1193). Salt-okunur Genel servis çağrısıdır;
// işyerinin türü taslakta saklanmadığı için üç liste sırayla denenir ve ilk
// eşleşen kullanılır. Bulunamazsa / adres eksikse null (çağıran adres eklemez).
function hks_isyeri_adres_bul($cfg, $isyeriId, $tcVkn) {
  $isyeriId = (int)$isyeriId;
  if ($isyeriId <= 0 || trim((string)$tcVkn) === '') return null;
  foreach (['depo', 'sube', 'halici'] as $tur) {
    try { $liste = hks_isyerleri($cfg, $tur, $tcVkn); }
    catch (Throwable $e) { continue; }
    foreach ($liste as $w) {
      if ((int)$w['id'] !== $isyeriId) continue;
      if ($w['ilId'] > 0 && $w['ilceId'] > 0 && $w['beldeId'] > 0) {
        return ['ilId' => $w['ilId'], 'ilceId' => $w['ilceId'], 'beldeId' => $w['beldeId'], 'tur' => $tur];
      }
      return null;   // işyeri bulundu ama adresi eksik
    }
  }
  return null;
}

// ── Stok Özeti ────────────────────────────────────────────────────────────
// HKS'te ayrı bir "stok" web servisi yoktur. Sitedeki "Stok Sorgulama" raporu,
// firmaya YAPILAN bildirimlerin (gelen mal = referans künyeler) kalan miktar > 0
// olanlarının ürün / cins / tür bazında toplamıdır.
//
// Kaynak: BildirimServisBildirimciyeYapilanBildirimListesi — firmaya yapılan
// (gelen) bildirimleri KalanMiktariSifirdanBuyukOlanlar=true + tarih aralığı ile
// getirir. UrunId GEREKTİRMEZ (ReferansKunyeler ister). Dönen BildirimSorguDTO
// alanları: KalanMiktar, MalinAdi, MalinCinsi, MalinTuru, MiktarBirimiAd.
// (Not: generic BildirimServisBildirimSorgu üretimde ActionNotSupported veriyor;
// bu yüzden yönlü liste metodu kullanılır. Alan sırası DataContract için alfabetik.)
// Tek aylık pencere için firmaya yapılan (gelen) künyeleri getirir.
// Bu metod da "en fazla 1 ay" kuralına tabidir; bu yüzden pencere pencere çağrılır.
function hks_stok_penceresi($cfg, DateTime $baslangic, DateTime $bitis) {
  $p = ['<Istek xmlns:a="' . HKS_NS_SC . '">'];
  // Alfabetik alan sırası (DataContract serileştirmesi):
  $p[] = '<a:BaslangicTarihi>' . $baslangic->format('Y-m-d\TH:i:s') . '</a:BaslangicTarihi>';
  $p[] = '<a:BitisTarihi>' . $bitis->format('Y-m-d\TH:i:s') . '</a:BitisTarihi>';
  $p[] = '<a:KalanMiktariSifirdanBuyukOlanlar>true</a:KalanMiktariSifirdanBuyukOlanlar>';
  $p[] = '<a:KunyeNo>0</a:KunyeNo>';        // 0 → tüm bildirimler
  $p[] = '<a:KunyeTuru>1</a:KunyeTuru>';    // ZORUNLU: 1 = referans (stok), 2 = nihai tüketim
  $p[] = '</Istek>';

  $xml = hks_soap_cagir('Bildirim', 'BildirimServisBildirimciyeYapilanBildirimListesi',
    hks_taban_istek('BaseRequestMessageOf_BildirimSorguIstek', implode('', $p), $cfg));
  $duz  = hks_sadelestir($xml);
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($hata);

  $rows = [];
  foreach (hks_bloklar($duz, 'BildirimSorguDTO') as $b) {
    $kalan = (float)hks_deger($b, 'KalanMiktar');
    if ($kalan <= 0) continue;
    $rows[] = [
      'kunyeNo' => (string)hks_deger($b, 'KunyeNo'),
      'urun'    => trim((string)hks_deger($b, 'MalinAdi')),
      'cins'    => trim((string)hks_deger($b, 'MalinCinsi')),
      'tur'     => trim((string)hks_deger($b, 'MalinTuru')),
      'birim'   => trim((string)hks_deger($b, 'MiktarBirimiAd')) ?: 'Kg',
      'kalan'   => $kalan,
    ];
  }
  return $rows;
}

function hks_stok_ozet($cfg, $aySayisi = 60) {
  $ay = max(1, min(60, (int)$aySayisi));

  // Güvenli pencereleri sırayla sorgula, künyeleri KunyeNo ile birleştir.
  $birlesik = [];
  foreach (hks_guvenli_pencereler($ay) as $i => [$baslangic, $bitis]) {
    foreach (hks_stok_penceresi($cfg, $baslangic, $bitis) as $r) {
      $k = $r['kunyeNo'] !== '' ? $r['kunyeNo'] : ('idx_' . $i . '_' . count($birlesik));
      $birlesik[$k] = $r;   // aynı künye tek kez sayılır
    }
  }

  $grup = [];
  foreach ($birlesik as $r) {
    $urun  = $r['urun']; $cins = $r['cins']; $tur = $r['tur'];
    $birim = $r['birim'] !== '' ? $r['birim'] : 'Kg';
    $anahtar = mb_strtolower($urun . '|' . $cins . '|' . $tur . '|' . $birim, 'UTF-8');
    if (!isset($grup[$anahtar])) {
      $grup[$anahtar] = ['urun' => $urun, 'cins' => $cins, 'tur' => $tur,
                         'birim' => $birim, 'kalan' => 0.0, 'kunyeAdet' => 0];
    }
    $grup[$anahtar]['kalan']     += (float)$r['kalan'];
    $grup[$anahtar]['kunyeAdet'] += 1;
  }
  $liste = array_values($grup);
  usort($liste, function ($a, $b) {
    $c = strcmp((string)$a['urun'], (string)$b['urun']);
    return $c !== 0 ? $c : strcmp((string)$a['cins'], (string)$b['cins']);
  });
  return $liste;
}

// ── Künye Detayları (fiyat / rüsum / plaka-belge — künye seçimi zenginleştirmesi) ──
// BildirimServisReferansKunyeler (künye seçimi listesinin KAYNAĞI, hks_kunye_penceresi)
// fiyat/rüsum DÖNDÜRMEZ — docx'te ReferansKunyeDTO'da bu alanlar hiç yok
// (kılavuz 0.1.14, "ReferansKunyeDTO" tablosu). Bu alanlar yalnız BildirimSorguDTO'da
// var: MalinSatisFiyati, RusumMiktari, AracPlakaNo (docx "BildirimSorguDTO" tablosu +
// değişiklik notu: "...(I) ve (II) metotları için Sifat ve AracPlakaNo eklendi").
// Generic "BildirimServisBildirimSorgu" üretimde ActionNotSupported veriyor
// (bkz. hks_stok_penceresi yorumu, satır ~465); bu yüzden AYNI kanıtlanmış yönlü
// metod (BildirimServisBildirimciyeYapilanBildirimListesi = docx'teki "(II)") kullanılır
// — firmaya YAPILAN (gelen/referans) bildirimler, künye seçimindekiyle aynı küme.
//
// Künye seçimi bu fonksiyona BAĞIMLI DEĞİLDİR: UrunId filtresi bu serviste YOK,
// bu yüzden künye LİSTESİ hâlâ hks_kunye_penceresi'nden gelir; burası yalnız
// KunyeNo ile EŞLEŞEN satırları ZENGİNLEŞTİRİR. Opsiyonel ve hataya dayanıklı —
// bir pencere başarısız olursa o pencere atlanır, diğerleri fiyatlanır (bkz.
// hks_kunye_detaylari_getir → 'kismiHata').
//
// KALAMAYAN alanlar (docx'te hiçbir DTO'da yok, servis dışı — arayüzde açıkça
// "alınamıyor" olarak işaretlenmeli, sessizce atlanmamalı):
//   · Bildirim Yöntemi          — hiçbir DTO'da böyle bir alan tanımlı değil.
//   · Malın Sahibi / Bildirimci (İSİM) — yalnız TcKimlikVergiNo var, ad yok
//     (docx notu: "MalinSahibi ve Bildirimci alanları çıkartılmıştır").
//   · Gidecek Yer İl / İlçe (yer adı) — yalnız GidecekYerTuruId + GidecekIsyeriId
//     (int kodlar) var; il/ilçe adını çözmek ayrı bir işyeri sorgu servisi ister.

// Ham (namespace soyulmuş) BildirimSorguDTO bloğundan alan çıkarımı — SAF fonksiyon,
// ağ çağrısı yapmaz; testte hks_bloklar() çıktısıyla doğrudan çağrılabilir.
function hks_bildirimsorgu_dto_ayikla($b) {
  return [
    'kunyeNo'        => (string)hks_deger($b, 'KunyeNo'),
    'fiyat'          => (float)hks_deger($b, 'MalinSatisFiyati'),
    'rusum'          => (float)hks_deger($b, 'RusumMiktari'),
    'aracPlaka'      => trim((string)hks_deger($b, 'AracPlakaNo')),
    'belgeNo'        => trim((string)hks_deger($b, 'BelgeNo')),
    'belgeTipiId'    => (int)hks_deger($b, 'BelgeTipi'),
    'bildirimTuruId' => (int)hks_deger($b, 'BildirimTuru'),
    'malinSahibiTc'  => trim((string)hks_deger($b, 'MalinSahibiTcKimlikVergiNo')),
    'bildirimciTc'   => trim((string)hks_deger($b, 'BildirimciTcKimlikVergiNo')),
    'ureticiTc'      => trim((string)hks_deger($b, 'UreticiTcKimlikVergiNo')),
    // Bildirimcinin bu bildirimde kullandığı sıfat (Depo/Tasnif kaynak kuralı, v366).
    // DOĞRULANMADI: kılavuz değişiklik notu "(I) ve (II) metotları için Sifat ...
    // eklendi" diyor ama alanın ADI ve ANLAMI (bildirimcinin mi, malın sahibinin mi
    // sıfatı) canlı yanıtta görülmedi. Bilinen aday adlardan ilk sıfır olmayan tam
    // sayı alınır; hiçbiri yoksa 0 (= bilinmiyor; arayüz öğrenilen red listesine düşer).
    'bildirimciSifatId' => hks_bildirimsorgu_sifat_id($b),
    // Kalan/miktar zaten hks_kunye_penceresi'nden gelir (KalanMiktar/MalinMiktari
    // burada da var ama çapraz doğrulama dışında kullanılmaz — tek kaynak karışıklığı
    // olmasın diye eşlemede taşınmaz).
    'tarihSaat' => (string)hks_deger($b, 'BildirimTarihi'),   // ham, kırpılmamış (saat dahil)
    'analiz'    => (stripos((string)hks_deger($b, 'AnalizStatus'), 'true') !== false),
  ];
}

// BildirimSorguDTO'dan bildirimci sıfat id'si — aday alan adlarından ilk sıfır
// olmayan tam sayı (yalnız rakamsal değer; iç içe/bozuk değer 0 sayılır).
function hks_bildirimsorgu_sifat_id($b) {
  foreach (['Sifat', 'BildirimciSifat', 'BildirimciKisiSifat', 'BildirimciSifatId'] as $etiket) {
    $v = trim((string)hks_deger($b, $etiket));
    if ($v !== '' && preg_match('/^\d+$/', $v) && (int)$v > 0) return (int)$v;
  }
  return 0;
}

// Tek aylık pencere için künye DETAY sorgusu. hks_stok_penceresi ile BİREBİR aynı
// istek şekli (aynı kanıtlanmış metod + "en fazla 1 ay" kuralı) — yalnız DTO'dan
// çıkarılan alanlar farklı (stok özeti toplamlar, burası ham satır döner).
function hks_kunye_detay_penceresi($cfg, DateTime $baslangic, DateTime $bitis) {
  $p = ['<Istek xmlns:a="' . HKS_NS_SC . '">'];
  $p[] = '<a:BaslangicTarihi>' . $baslangic->format('Y-m-d\TH:i:s') . '</a:BaslangicTarihi>';
  $p[] = '<a:BitisTarihi>' . $bitis->format('Y-m-d\TH:i:s') . '</a:BitisTarihi>';
  $p[] = '<a:KalanMiktariSifirdanBuyukOlanlar>true</a:KalanMiktariSifirdanBuyukOlanlar>';
  $p[] = '<a:KunyeNo>0</a:KunyeNo>';        // 0 → tüm bildirimler
  $p[] = '<a:KunyeTuru>1</a:KunyeTuru>';    // ZORUNLU: 1 = referans (stok), 2 = nihai tüketim
  $p[] = '</Istek>';

  $xml = hks_soap_cagir('Bildirim', 'BildirimServisBildirimciyeYapilanBildirimListesi',
    hks_taban_istek('BaseRequestMessageOf_BildirimSorguIstek', implode('', $p), $cfg));
  $duz  = hks_sadelestir($xml);
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($hata);

  $sonuc = [];
  foreach (hks_bloklar($duz, 'BildirimSorguDTO') as $b) {
    $d = hks_bildirimsorgu_dto_ayikla($b);
    if ($d['kunyeNo'] !== '') $sonuc[] = $d;
  }
  return $sonuc;
}

// Güvenli pencerelerle tara, KunyeNo → detay haritası döndür. Künye seçiminin
// KENDİSİ bu fonksiyona bağımlı değildir (bkz. üstteki not) — bu yüzden BEST-EFFORT:
// tek bir pencere hata verirse tüm işlem durmaz, o pencere atlanır ve 'kismiHata'
// true döner. Kısmi fiyat bilgisi, künye seçimini tamamen bloke etmekten iyidir.
function hks_kunye_detaylari_getir($cfg, $aySayisi) {
  $ay = max(1, min(60, (int)$aySayisi));
  $harita = [];
  $kismiHata = false;
  foreach (hks_guvenli_pencereler($ay) as [$baslangic, $bitis]) {
    try {
      foreach (hks_kunye_detay_penceresi($cfg, $baslangic, $bitis) as $d) {
        $harita[$d['kunyeNo']] = $d;   // aynı künye tek kez sayılır (son pencere kazanır)
      }
    } catch (Throwable $e) {
      $kismiHata = true;   // bu pencere atlandı, tarama devam eder
    }
  }
  return ['harita' => $harita, 'kismiHata' => $kismiHata];
}

// ── Toplu Künye (Bildirim Çoklu Künye Basım) ──────────────────────────────
// BildirimServisTopluKunye — bir plakaya/belgeye ait künyeleri tarih ile listeler.
// Kural: BildirimTarihi zorunlu; AracPlakaNo veya BelgeNo'dan en az biri dolu olmalı.
// Dönen TopluKunyeDTO: MalinKunyeNo, MalinAdi, MalinMiktar, MiktarBirimAd,
// Nereden, Nereye, Bildirimci, MalınSahibAdi, AracPlakaNo, KayitTarihi, BelgeNo...
function hks_toplu_kunye($cfg, $tarih, $plaka = '', $belgeNo = '') {
  $tarih   = trim((string)$tarih);
  $plaka   = trim((string)$plaka);
  $belgeNo = trim((string)$belgeNo);
  if ($tarih === '') throw new Exception('Bildirim tarihi zorunludur.');
  if ($plaka === '' && $belgeNo === '') throw new Exception('Araç plakası veya belge no girilmelidir.');

  $td = DateTime::createFromFormat('Y-m-d', substr($tarih, 0, 10)) ?: null;
  $tarihXml = $td ? $td->format('Y-m-d\T00:00:00') : $tarih;

  $p = ['<Istek xmlns:a="' . HKS_NS_SC . '">'];
  // Alfabetik alan sırası (DataContract): AracPlakaNo, BelgeNo, BildirimTarihi
  // ÖNEMLİ: string alanlar HER ZAMAN gönderilir (boşsa boş string). Alan atlanınca
  // sunucuda null gelip beklenmeyen hata (GTBGLB00000001) oluşuyor.
  $p[] = '<a:AracPlakaNo>' . hks_esc(strtoupper($plaka)) . '</a:AracPlakaNo>';
  $p[] = '<a:BelgeNo>' . hks_esc($belgeNo) . '</a:BelgeNo>';
  $p[] = '<a:BildirimTarihi>' . $tarihXml . '</a:BildirimTarihi>';
  $p[] = '</Istek>';

  $xml = hks_soap_cagir('Bildirim', 'BildirimServisTopluKunye',
    hks_taban_istek('BaseRequestMessageOf_TopluKunyeIstek', implode('', $p), $cfg));
  $duz  = hks_sadelestir($xml);
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($hata);

  $rows = [];
  foreach (hks_bloklar($duz, 'TopluKunyeDTO') as $b) {
    $malSahibi = hks_deger($b, 'MalinSahibAdi');
    if ($malSahibi === null || $malSahibi === '') $malSahibi = hks_deger($b, 'MalınSahibAdi');
    if ($malSahibi === null || $malSahibi === '') $malSahibi = hks_deger($b, 'MalinSahibiAdi');
    $rows[] = [
      'kunyeNo'    => (string)hks_deger($b, 'MalinKunyeNo'),
      'urun'       => trim((string)hks_deger($b, 'MalinAdi')),
      'miktar'     => (float)hks_deger($b, 'MalinMiktar'),
      'birim'      => trim((string)hks_deger($b, 'MiktarBirimAd')) ?: 'Kg',
      'nereden'    => trim((string)hks_deger($b, 'Nereden')),
      'nereye'     => trim((string)hks_deger($b, 'Nereye')),
      'bildirimci' => trim((string)hks_deger($b, 'Bildirimci')),
      'malSahibi'  => trim((string)$malSahibi),
      'plaka'      => trim((string)hks_deger($b, 'AracPlakaNo')),
      'belgeNo'    => trim((string)hks_deger($b, 'BelgeNo')),
      'tarih'      => substr((string)hks_deger($b, 'KayitTarihi'), 0, 10),
    ];
  }
  return $rows;
}

// ── Bildirim Sorgulama (yaptığım bildirimler) ─────────────────────────────
// BildirimServisBildirimcininYaptigiBildirimListesi — bildirimcinin YAPTIĞI
// bildirimleri tarih aralığıyla listeler (BildirimSorguIstek; 1 ay sınırına
// tabi → pencere pencere). NOT: HKS web servislerinde bildirim İPTAL metodu
// YOKTUR; iptal yalnız hks.hal.gov.tr sitesinden yapılabilir.
function hks_yaptigim_penceresi($cfg, DateTime $baslangic, DateTime $bitis) {
  $p = ['<Istek xmlns:a="' . HKS_NS_SC . '">'];
  // Alfabetik alan sırası (DataContract):
  $p[] = '<a:BaslangicTarihi>' . $baslangic->format('Y-m-d\TH:i:s') . '</a:BaslangicTarihi>';
  $p[] = '<a:BitisTarihi>' . $bitis->format('Y-m-d\TH:i:s') . '</a:BitisTarihi>';
  $p[] = '<a:KalanMiktariSifirdanBuyukOlanlar>false</a:KalanMiktariSifirdanBuyukOlanlar>';
  $p[] = '<a:KunyeNo>0</a:KunyeNo>';
  $p[] = '<a:KunyeTuru>1</a:KunyeTuru>';
  $p[] = '</Istek>';

  $xml = hks_soap_cagir('Bildirim', 'BildirimServisBildirimcininYaptigiBildirimListesi',
    hks_taban_istek('BaseRequestMessageOf_BildirimSorguIstek', implode('', $p), $cfg));
  $duz  = hks_sadelestir($xml);
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($hata);

  $rows = [];
  foreach (hks_bloklar($duz, 'BildirimSorguDTO') as $b) {
    $tarih = (string)hks_deger($b, 'BildirimTarihi');
    if ($tarih === '') $tarih = (string)hks_deger($b, 'KayitTarihi');
    $rows[] = [
      'kunyeNo' => (string)hks_deger($b, 'KunyeNo'),
      'tarih'   => substr($tarih, 0, 10),
      'urun'    => trim((string)hks_deger($b, 'MalinAdi')),
      'cins'    => trim((string)hks_deger($b, 'MalinCinsi')),
      'miktar'  => (float)hks_deger($b, 'MalinMiktari'),
      'kalan'   => (float)hks_deger($b, 'KalanMiktar'),
      'birim'   => trim((string)hks_deger($b, 'MiktarBirimiAd')) ?: 'Kg',
      'plaka'   => trim((string)hks_deger($b, 'AracPlakaNo')),
      'belgeNo' => trim((string)hks_deger($b, 'BelgeNo')),
    ];
  }
  return $rows;
}

function hks_yaptigim_bildirimler($cfg, $aySayisi = 1, &$ham = null) {
  $ay = max(1, min(36, (int)$aySayisi));
  $birlesik = [];
  foreach (hks_guvenli_pencereler($ay) as $i => [$baslangic, $bitis]) {
    foreach (hks_yaptigim_penceresi($cfg, $baslangic, $bitis) as $r) {
      $k = $r['kunyeNo'] !== '' ? $r['kunyeNo'] : ('x' . $i . '_' . count($birlesik));
      $birlesik[$k] = $r;
    }
  }
  $ham = hks_son_ham(1200);
  $sonuc = array_values($birlesik);
  usort($sonuc, function ($a, $b) { return strcmp($b['tarih'], $a['tarih']); }); // yeni → eski
  return $sonuc;
}

// ── Bana Yapılan Bildirimler (GELEN; v432) ────────────────────────────────
// BildirimServisBildirimciyeYapilanBildirimListesi — firmaya (bildirimciye)
// YAPILAN bildirimler. hks_kunye_detay_penceresi ile AYNI metod, ama o yalnız
// kalanı >0 olanları ister; burada KalanMiktariSifirdanBuyukOlanlar=false: kalanı
// 0 olanlar da gelir (gelen bildirimlerin TÜMÜ). HKS "en fazla 1 ay" kuralı →
// ≤27 günlük pencereler. Gönderen ADI yanıtta YOK (yalnız TC/VKN) — ad, Kişi
// Havuzu'ndan api.php'de eşlenir.
const HKS_GELEN_MAX_GUN = 186;     // ~6 ay (7 pencere)
const HKS_GELEN_PENCERE_GUN = 27;

// Saf: tarih aralığını doğrular. Hata → InvalidArgumentException (Türkçe mesaj).
// Bitiş bugünden ilerideyse bugüne kırpılır. Dönüş: [başlangıç 00:00, bitiş 00:00] (DateTime).
function hks_gelen_aralik_dogrula($bas, $bit, ?DateTime $bugun = null): array {
  $bugun = $bugun ? (clone $bugun) : new DateTime('today');
  $bugun->setTime(0, 0, 0);
  $coz = function ($v, $ad) {
    $v = trim((string)$v);
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? DateTime::createFromFormat('!Y-m-d', $v) : false;
    if (!$d || $d->format('Y-m-d') !== $v) throw new InvalidArgumentException($ad . ' tarihi geçersiz (YYYY-AA-GG).');
    return $d;
  };
  $b = $coz($bas, 'Başlangıç');
  $e = $coz($bit, 'Bitiş');
  if ($e > $bugun) $e = clone $bugun;
  if ($b > $e) throw new InvalidArgumentException('Başlangıç tarihi bitiş tarihinden sonra olamaz.');
  $gun = (int)$b->diff($e)->days + 1;
  if ($gun > HKS_GELEN_MAX_GUN) {
    throw new InvalidArgumentException('Tarih aralığı en çok ' . HKS_GELEN_MAX_GUN . ' gün (yaklaşık 6 ay) olabilir.');
  }
  return [$b, $e];
}

// Saf: [bas, bit] günlerini ≤27 günlük [başlangıç 00:00:00, bitiş 23:59:59] pencerelerine böler
// (bitiş günü bugünse bitiş = şimdi). Eski → yeni sıralı.
function hks_gelen_pencereler(DateTime $bas, DateTime $bit, ?DateTime $simdi = null): array {
  $simdi = $simdi ? (clone $simdi) : new DateTime();
  $son = (clone $bit)->setTime(23, 59, 59);
  if ($son > $simdi) $son = clone $simdi;
  $pen = [];
  $s = (clone $bas)->setTime(0, 0, 0);
  while ($s <= $son) {
    $e = (clone $s)->modify('+' . (HKS_GELEN_PENCERE_GUN - 1) . ' days')->setTime(23, 59, 59);
    if ($e > $son) $e = clone $son;
    $pen[] = [clone $s, $e];
    $s = (clone $e)->modify('+1 day')->setTime(0, 0, 0);
  }
  return $pen;
}

// İstek gövdesi (Istek elemanı; alan sırası alfabetik — DataContract).
function hks_gelen_istek_xml(DateTime $baslangic, DateTime $bitis): string {
  $p = ['<Istek xmlns:a="' . HKS_NS_SC . '">'];
  $p[] = '<a:BaslangicTarihi>' . $baslangic->format('Y-m-d\TH:i:s') . '</a:BaslangicTarihi>';
  $p[] = '<a:BitisTarihi>' . $bitis->format('Y-m-d\TH:i:s') . '</a:BitisTarihi>';
  $p[] = '<a:KalanMiktariSifirdanBuyukOlanlar>false</a:KalanMiktariSifirdanBuyukOlanlar>';
  $p[] = '<a:KunyeNo>0</a:KunyeNo>';
  $p[] = '<a:KunyeTuru>1</a:KunyeTuru>';
  $p[] = '</Istek>';
  return implode('', $p);
}

// Saf: sadeleştirilmiş yanıttan satırlar. Hata modeli → Exception.
function hks_gelen_yanit_ayikla(string $duz): array {
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($hata);
  $rows = [];
  foreach (hks_bloklar($duz, 'BildirimSorguDTO') as $b) {
    $d = hks_bildirimsorgu_dto_ayikla($b);
    if ($d['kunyeNo'] === '') continue;
    $ts = $d['tarihSaat'] !== '' ? $d['tarihSaat'] : (string)hks_deger($b, 'KayitTarihi');
    $rows[] = [
      'kunyeNo'       => $d['kunyeNo'],
      'tarihSaat'     => $ts,
      'tarih'         => substr($ts, 0, 10),
      'saat'          => (strlen($ts) >= 16 && $ts[10] === 'T') ? substr($ts, 11, 5) : '',
      'urun'          => trim((string)hks_deger($b, 'MalinAdi')),
      'cins'          => trim((string)hks_deger($b, 'MalinCinsi')),
      'miktar'        => (float)hks_deger($b, 'MalinMiktari'),
      'kalan'         => (float)hks_deger($b, 'KalanMiktar'),
      'birim'         => trim((string)hks_deger($b, 'MiktarBirimiAd')) ?: 'Kg',
      'plaka'         => $d['aracPlaka'],
      'belgeNo'       => $d['belgeNo'],
      'bildirimciTc'  => $d['bildirimciTc'],
      'malinSahibiTc' => $d['malinSahibiTc'],
    ];
  }
  return $rows;
}

function hks_gelen_bildirim_penceresi($cfg, DateTime $baslangic, DateTime $bitis) {
  $xml = hks_soap_cagir('Bildirim', 'BildirimServisBildirimciyeYapilanBildirimListesi',
    hks_taban_istek('BaseRequestMessageOf_BildirimSorguIstek', hks_gelen_istek_xml($baslangic, $bitis), $cfg));
  return hks_gelen_yanit_ayikla(hks_sadelestir($xml));
}

// Saf: künyeNo ile tekilleştirir, yeni → eski sıralar.
function hks_gelen_birlestir(array $satirlar): array {
  $h = [];
  foreach ($satirlar as $r) $h[$r['kunyeNo']] = $r;
  $liste = array_values($h);
  usort($liste, function ($a, $b) {
    $c = strcmp($b['tarihSaat'], $a['tarihSaat']);
    return $c !== 0 ? $c : strcmp($b['kunyeNo'], $a['kunyeNo']);
  });
  return $liste;
}

// $cagir (opsiyonel, testte ağsız): function(DateTime,DateTime): array satırlar.
// Pencere hatası tüm işlemi durdurmaz → kismiHata sayacı; HİÇ pencere başarılı
// değilse son hata fırlatılır.
function hks_gelen_bildirimler($cfg, DateTime $bas, DateTime $bit, &$ham = null, ?callable $cagir = null): array {
  $pen = hks_gelen_pencereler($bas, $bit);
  if (count($pen) > 8) throw new Exception('Tarih aralığı çok geniş.');
  $cagir = $cagir ?: function ($b, $e) use ($cfg) { return hks_gelen_bildirim_penceresi($cfg, $b, $e); };
  $tum = [];
  $basarili = 0; $kismiHata = 0; $sonHata = null;
  foreach ($pen as [$b, $e]) {
    try {
      foreach ($cagir($b, $e) as $r) $tum[] = $r;
      $basarili++;
    } catch (Throwable $ex) {
      $kismiHata++; $sonHata = $ex;
    }
  }
  if ($pen && $basarili === 0 && $sonHata) throw new Exception($sonHata->getMessage());
  $ham = $tum ? null : (function_exists('hks_son_ham') ? hks_son_ham(1200) : null);
  return ['bildirimler' => hks_gelen_birlestir($tum), 'kismiHata' => $kismiHata, 'pencere' => count($pen)];
}

// ── Bildirim Etiket (2'li künye etiketleri) ───────────────────────────────
// BildirimServisBildirimEtiket — daha önce girilmiş 2'li künyeleri etiket
// formunda toplu basım için sorgular. Kural (docx): MalinSahibiTcKimlikVergiNo
// ve BildirimTarihi zorunlu; AracPlakaNo/BelgeNo'dan en az biri dolu olmalı.
function hks_etiketler($cfg, $tarih, $plaka = '', $belgeNo = '', &$ham = null) {
  $tarih   = trim((string)$tarih);
  $plaka   = trim((string)$plaka);
  $belgeNo = trim((string)$belgeNo);
  if ($tarih === '') throw new Exception('Bildirim tarihi zorunludur.');
  if ($plaka === '' && $belgeNo === '') throw new Exception('Araç plakası veya belge no girilmelidir.');

  $td = DateTime::createFromFormat('Y-m-d', substr($tarih, 0, 10)) ?: null;
  $tarihXml = $td ? $td->format('Y-m-d\T00:00:00') : $tarih;

  // Malın sahibi = sorgulayan firmanın kendisi. Boşsa servis zaten reddeder;
  // anlamsız SOAP hatası yerine burada anlaşılır mesaj verilir.
  $malinSahibi = trim((string)($cfg['vergiNo'] ?? ''));
  if ($malinSahibi === '') {
    throw new Exception('Firma vergi/TC numarası tanımlı değil — firma kartını kontrol edin.');
  }

  $p = ['<Istek xmlns:a="' . HKS_NS_SC . '">'];
  // Alfabetik: AracPlakaNo, BelgeNo, BildirimTarihi, MalinSahibi, MalinSahibiTcKimlikNo.
  // String alanlar boş da olsa gönderilir (TopluKunye'deki null-ref dersinden).
  $p[] = '<a:AracPlakaNo>' . hks_esc(strtoupper($plaka)) . '</a:AracPlakaNo>';
  $p[] = '<a:BelgeNo>' . hks_esc($belgeNo) . '</a:BelgeNo>';
  $p[] = '<a:BildirimTarihi>' . $tarihXml . '</a:BildirimTarihi>';
  // MALIN SAHİBİ ALAN ADI — kılavuz ile canlı servis ÇELİŞİYOR:
  //   • Kılavuz 0.1.14 (Bildirim Etiket Listesi Servisi): "MalinSahibiTcKimlikNo"
  //   • Canlı servis hatası: 'Bilgi alanı boş olamaz. Alan adı :
  //     "BildirimEtiketIstek.MalinSahibi"'
  // Önceki sürüm üçüncü bir ad ("MalinSahibiTcKimlikVergiNo") gönderiyordu ve
  // servis onu SESSİZCE YOKSAYIP alanı boş sayıyordu — bu da bize şunu kanıtlar:
  // tanınmayan eleman hata ÜRETMEZ, yalnız yoksayılır. Bu yüzden her iki aday ad
  // birlikte gönderilir; servis hangisini tanıyorsa onu kullanır.
  // WSDL/XSD'ye erişilip doğru ad KESİNLEŞTİĞİNDE fazlalık kaldırılmalıdır
  // (BildirimService.svc?xsd=xsd1 çıktısındaki BildirimEtiketIstek tipine bakın).
  $p[] = '<a:MalinSahibi>' . hks_esc($malinSahibi) . '</a:MalinSahibi>';
  $p[] = '<a:MalinSahibiTcKimlikNo>' . hks_esc($malinSahibi) . '</a:MalinSahibiTcKimlikNo>';
  $p[] = '</Istek>';

  $xml = hks_soap_cagir('Bildirim', 'BildirimServisBildirimEtiket',
    hks_taban_istek('BaseRequestMessageOf_BildirimEtiketIstek', implode('', $p), $cfg));
  $duz  = hks_sadelestir($xml);
  // TEŞHİS KIRPMASI — ham yanıtın işe yarayan kısmı <Sonuc> içeriğidir. Zarf +
  // namespace bildirimleri tek başına ~400 karakter tuttuğu için, baştan kırpınca
  // asıl veri (Kunyeler) ekrana hiç ulaşmıyordu.
  $sonucPos  = strpos($duz, '<Sonuc');
  $hamKaynak = $sonucPos !== false ? substr($duz, $sonucPos) : $duz;
  $ham  = preg_replace('/\s+/', ' ', substr($hamKaynak, 0, 1600));
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception('BildirimEtiket: ' . $hata . ' || HAM: ' . $ham);

  // DTO etiketi belirsiz olabilir → kılavuzdaki ad önce, bilinen alternatifler sonra.
  $bloklar = [];
  foreach (['BildirimEtiketDTO', 'EtiketDTO', 'BildirimEtiketListesiDTO'] as $dtoAd) {
    $bloklar = hks_bloklar($duz, $dtoAd);
    if (count($bloklar)) break;
  }
  // Hiç DTO çözülemediyse: "veri yok" ile "DTO adı tanınmadı" AYRI şeylerdir.
  // Kunyeler sarmalayıcısı doluyken DTO bulunamıyorsa ad yanlış demektir — bu
  // ayrımı ham teşhis metnine yazıyoruz ki bir sonraki denemede kök neden belli olsun.
  if (!count($bloklar)) {
    // DİKKAT: hks_bloklar() yalnız <X>…</X> biçimini yakalar. Servis boş listeyi
    // KENDİNİ KAPATAN etiketle döndürüyor (<Kunyeler xmlns:b="…"/>), bu yüzden
    // boşluk durumu ayrıca aranmalıdır — aksi hâlde "kayıt yok" ile "ad tanınmadı"
    // ayrımı hiç çalışmaz (ilk sürümde bu yüzden hiçbir teşhis basılmıyordu).
    $bosEtiket    = (bool)preg_match('#<Kunyeler(\s[^>]*)?/>#', $duz);
    $kunyelerBlok = hks_bloklar($duz, 'Kunyeler');
    $icerik       = trim((string)($kunyelerBlok[0] ?? ''));
    if ($bosEtiket || ($kunyelerBlok && $icerik === '')) {
      $ham = 'TEŞHİS: Servis BOŞ liste döndü — bu plaka/belge + tarih için künye '
           . 'kaydı yok (bağlantı ve alan adları doğru çalışıyor). || ' . $ham;
    } elseif ($icerik !== '') {
      $ham = 'TEŞHİS: Kunyeler DOLU ama DTO adı tanınmadı — ayrıştırma eşlemesi '
           . 'güncellenmeli. || ' . $ham;
    }
  }

  $rows = [];
  foreach ($bloklar as $b) {
    // Alan adları kılavuz 0.1.14 "BildirimEtiketDTO" tablosundan; canlı servis
    // kılavuzdan farklı/fazla alan döndürebildiği için bilinen alternatifler de
    // denenir (ilk DOLU olan kazanır).
    $ilkDolu = function (array $adlar) use ($b) {
        foreach ($adlar as $ad) {
            $v = trim((string)hks_deger($b, $ad));
            if ($v !== '') return $v;
        }
        return '';
    };
    $miktar = $ilkDolu(['MalinMiktar', 'MalinMiktari']);
    $rows[] = [
      'kunyeNo'    => $ilkDolu(['MalinKunyeNo', 'KunyeNo']),
      'urun'       => $ilkDolu(['MalinAdi']),
      'cins'       => $ilkDolu(['MalinCinsAdi', 'MalinCinsi']),
      // Kılavuzdaki BildirimEtiketDTO'da miktar/birim YOKTUR; canlı servis
      // döndürürse gösterilir, döndürmezse 0 kalır ve arayüz sütunu gizler.
      'miktar'     => (float)$miktar,
      'birim'      => $ilkDolu(['MiktarBirimAd', 'MiktarBirimiAd']) ?: 'Kg',
      'sahibi'     => $ilkDolu(['MalinSahibAdi', 'MalinSahibiAdi']),
      'uretici'    => $ilkDolu(['UreticisininAdUnvani']),
      'uretimYeri' => $ilkDolu(['UretimYeri']),
      'uretimSekli'=> $ilkDolu(['UretimSekliAdi']),
      'bildirimci' => $ilkDolu(['Bildirimci']),
      'plaka'      => $ilkDolu(['AracPlakaNo']),
      'belgeNo'    => $ilkDolu(['BelgeNo']),
      'tarih'      => substr($ilkDolu(['KayitTarihi']), 0, 10),
      'uretimTarihi' => substr($ilkDolu(['UretimTarihi']), 0, 10),
    ];
  }
  return $rows;
}

// ── Yurt İçi Adres / Kişi Referansları (Sevk Etme + yurt içi satış için) ────
// Bu servislerin tamamı SALT-OKUNUR'dur: bildirim OLUŞTURMAZ, rüsum doğurmaz.
// Yalnızca il/ilçe/belde/işyeri listeler ve TC/VKN doğrular. Bu yüzden canlı
// sistemde güvenle test edilebilir. Alan/etiket adları docx'ten türetildiği için
// KESİN değildir; her fonksiyon hata VEYA boş liste durumunda HAM yanıtı da
// döndürür ($ham referansı) — böylece doğru etiketleri görüp ayarlayabiliriz.

// Genel Ad/Id listesi (opsiyonel parametreli Istek). $istekIc boşsa <Istek/> kullanılır.
// Genel servisi istek parametreleri HKS_NS_GENEL_SC namespace'inde (a: prefix) gider.
function hks_genel_liste($servis, $metod, $zarfAdi, $istekIc, $dtoEtiket, $alanlar, $cfg, &$ham = null) {
  $istek = ($istekIc === '' || $istekIc === null)
    ? '<Istek/>'
    : ('<Istek xmlns:a="' . HKS_NS_GENEL_SC . '">' . $istekIc . '</Istek>');
  $xml = hks_soap_cagir($servis, $metod, hks_taban_istek($zarfAdi, $istek, $cfg));
  $duz = hks_sadelestir($xml);
  $ham = preg_replace('/\s+/', ' ', substr($duz, 0, 1400));
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($metod . ': ' . $hata . ' || HAM: ' . $ham);
  $sonuc = [];
  foreach (hks_bloklar($duz, $dtoEtiket) as $b) {
    $satir = [];
    foreach ($alanlar as $anahtar => $etiket) {
      $v = trim((string)hks_deger($b, $etiket));
      $satir[$anahtar] = ($anahtar === 'id') ? (int)$v : $v;
    }
    if (($satir['ad'] ?? '') !== '' || ($satir['id'] ?? 0) > 0) $sonuc[] = $satir;
  }
  return $sonuc;
}

// İller (parametresiz) → IlDTO { Id, IlAdi }
function hks_iller($cfg, &$ham = null) {
  return hks_genel_liste('Genel', 'GenelServisIller', 'BaseRequestMessageOf_IllerIstek',
    '', 'IlDTO', ['id' => 'Id', 'ad' => 'IlAdi'], $cfg, $ham);
}

// İlçeler (IlId) → IlceDTO { Id, IlceAdi }
function hks_ilceler($cfg, $ilId, &$ham = null) {
  $ic = '<a:IlId>' . (int)$ilId . '</a:IlId>';
  return hks_genel_liste('Genel', 'GenelServisIlceler', 'BaseRequestMessageOf_IlcelerIstek',
    $ic, 'IlceDTO', ['id' => 'Id', 'ad' => 'IlceAdi'], $cfg, $ham);
}

// Beldeler (IlceId) → BeldeDTO { Id, BeldeAdi }
function hks_beldeler($cfg, $ilceId, &$ham = null) {
  $ic = '<a:IlceId>' . (int)$ilceId . '</a:IlceId>';
  return hks_genel_liste('Genel', 'GenelServisBeldeler', 'BaseRequestMessageOf_BeldelerIstek',
    $ic, 'BeldeDTO', ['id' => 'Id', 'ad' => 'BeldeAdi'], $cfg, $ham);
}

// İşyerleri: karşı tarafın TC/VKN'sine göre depo / şube / hal içi işyeri listesi.
// $tur: 'depo' | 'sube' | 'halici'. GidecekIsyeriId için kaynak liste budur.
function hks_isyerleri($cfg, $tur, $tcVkn, &$ham = null) {
  $map = [
    'depo'   => ['GenelServisDepolar',      'BaseRequestMessageOf_DepolarIstek',      'DepoDTO'],
    'sube'   => ['GenelServisSubeler',      'BaseRequestMessageOf_SubelerIstek',      'SubeDTO'],
    'halici' => ['GenelServisHalIciIsyeri', 'BaseRequestMessageOf_HalIciIsyeriIstek', 'HalIciIsyeriDTO'],
  ];
  if (!isset($map[$tur])) throw new Exception('Geçersiz işyeri türü: ' . $tur);
  [$metod, $zarf, $dto] = $map[$tur];
  // Genel servisi: parametre Genel.ServiceContract namespace'inde gönderilmeli.
  $ic = '<a:TcKimlikVergiNo>' . hks_esc(trim((string)$tcVkn)) . '</a:TcKimlikVergiNo>';
  $istek = '<Istek xmlns:a="' . HKS_NS_GENEL_SC . '">' . $ic . '</Istek>';
  $xml = hks_soap_cagir('Genel', $metod, hks_taban_istek($zarf, $istek, $cfg));
  $duz = hks_sadelestir($xml);
  $ham = preg_replace('/\s+/', ' ', substr($duz, 0, 1600));
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception($metod . ': ' . $hata . ' || HAM: ' . $ham);
  $sonuc = [];
  foreach (hks_bloklar($duz, $dto) as $b) {
    $ad = '';
    foreach (['DepoAdi','SubeAdi','IsyeriAdi','HalIciIsyeriAdi','Adi','Ad','ad'] as $et) {
      $v = trim((string)hks_deger($b, $et));
      if ($v !== '') { $ad = $v; break; }
    }
    $hi = (string)hks_deger($b, 'Halicimi');
    if ($hi === '') $hi = (string)hks_deger($b, 'HalIciMi');
    $sonuc[] = [
      'id'      => (int)hks_deger($b, 'Id'),
      'ad'      => $ad,
      'adres'   => trim((string)hks_deger($b, 'Adres')),
      'ilId'    => (int)hks_deger($b, 'IlId'),
      'ilceId'  => (int)hks_deger($b, 'IlceId'),
      'beldeId' => (int)hks_deger($b, 'BeldeId'),
      'halIci'  => (stripos($hi, 'true') !== false),
    ];
  }
  return $sonuc;
}

// ── Kayıt durumu tri-state modeli (GTB HKS Geliştirici Kılavuzu 0.1.14) ────────
// Kılavuz: "KayitliKisiSorguDTO" içinde "KayitliKisiMi" alanı yalnız "True" veya
// "False" döner; "False" ise "Sifatlari" null gelir. Bu iki değerin İKİSİ de
// KESİN bilgidir. Bunların DIŞINDAKİ her durum (satır yok, alan yok, boolean'a
// çevrilemiyor, servis hatası, ağ hatası) BELİRSİZDİR — "kayıtsız" ile KARIŞTIRILMAZ.
// P0 düzeltmesi: önceki sürüm "liste boş → kayıtsız" çıkarımı yapıyordu; bu YANLIŞTI
// ve kaldırıldı. Şimdi üç durum var: REGISTERED, NOT_REGISTERED, UNKNOWN.
const HKS_DURUM_REGISTERED = 'REGISTERED';
const HKS_DURUM_NOT_REGISTERED = 'NOT_REGISTERED';
const HKS_DURUM_UNKNOWN = 'UNKNOWN';

// "KayitliKisiMi" alanının ham metnini KESİN olarak yorumlar. Yalnız "true"/"false"
// (harf büyüklüğünden bağımsız) kabul edilir; eksik/boş/başka HERŞEY UNKNOWN'dır —
// "muhtemelen false" gibi bir TAHMİN yapılmaz.
function hks_kayitlimi_durumu($ham) {
  if ($ham === null) return HKS_DURUM_UNKNOWN;
  $v = trim((string)$ham);
  if (strcasecmp($v, 'true') === 0)  return HKS_DURUM_REGISTERED;
  if (strcasecmp($v, 'false') === 0) return HKS_DURUM_NOT_REGISTERED;
  return HKS_DURUM_UNKNOWN;
}

// Cep telefonu → HKS biçimi (v625, sahip bildirimi: HKS başında "0" olan
// numarayı KABUL ETMİYOR, 0'sız 10 hane sorunsuz). Saf, ağsız. Rakam dışı her
// şey atılır; "0090…" → "90…", 12 hane "90…" → ülke kodu atılır, 11 hane "0…" →
// baştaki 0 atılır. Sonuç normalde 10 hanedir ("5321234567"); kurala uymayan
// numara rakamlarıyla döner ve doğrulama (hks_cep_gecerli) onu reddeder.
// TEK kural yeri: gönderim (hks_bildirim_xml), doğrulama (taslak_lib), Kişi
// Havuzu ve cari listesi bunu kullanır; istemcideki ayna app.html cepRakam().
function hks_cep_normalize($s): string {
  $d = preg_replace('/\D+/', '', (string)$s);
  if (strlen($d) >= 13 && strncmp($d, '00', 2) === 0) $d = substr($d, 2);
  if (strlen($d) === 12 && strncmp($d, '90', 2) === 0) $d = substr($d, 2);
  if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
  return $d;
}

// Normalize edilmiş cep HKS'e gidebilir mi: tam 10 hane, baştaki 0 yok.
function hks_cep_gecerli($s): bool {
  $d = hks_cep_normalize($s);
  return strlen($d) === 10 && $d[0] !== '0';
}

// TC/VKN karşılaştırması — YALNIZ format normalizasyonu (boşluk/tire gibi rakam
// olmayan karakterler atılır), fuzzy eşleşme YAPILMAZ (P2: başka bir kişinin
// kaydı yanlışlıkla kullanılmasın).
function hks_tc_normalize($tc) {
  return preg_replace('/\D+/', '', (string)$tc);
}
// TC Kimlik No algoritma denetimi (resmî kural):
//   • 11 hane, ilk hane 0 olamaz
//   • 10. hane = ((1,3,5,7,9. hanelerin toplamı × 7) − (2,4,6,8. hanelerin toplamı)) mod 10
//   • 11. hane = ilk 10 hanenin toplamı mod 10
// Amaç: rakamı yanlış girilmiş / yer değiştirmiş bir TC, biçimsel olarak doğru
// görünüp MERNİS'te bulunamadığı için geri alınamaz bildirimde reddediliyordu.
// VERGİ NO (10 hane) bu algoritmaya TABİ DEĞİLDİR — çağıran taraf hane sayısına
// bakarak karar vermelidir.
function hks_tc_algoritma_gecerli($tc) {
  $tc = hks_tc_normalize($tc);
  if (strlen($tc) !== 11 || $tc[0] === '0') return false;
  $d = array_map('intval', str_split($tc));
  $tek  = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
  $cift = $d[1] + $d[3] + $d[5] + $d[7];
  if ((($tek * 7) - $cift) % 10 !== $d[9]) return false;
  if (array_sum(array_slice($d, 0, 10)) % 10 !== $d[10]) return false;
  return true;
}
function hks_tc_esit($a, $b) {
  $na = hks_tc_normalize($a);
  $nb = hks_tc_normalize($b);
  return $na !== '' && $na === $nb;
}

// Kayıtlı Kişi Sorgu (HAM): karşı tarafın (firma/şahıs) HKS'te kayıtlı olup
// olmadığını ve sahip olduğu sıfatları döndürür. Ad/soyad DÖNMEZ (elle girilir).
// İstek: TcKimlikVergiNolar = List<string> (Microsoft Arrays serileştirmesi).
// Servis hatası veya ağ hatasında İSTİSNA FIRLATIR (susturulmaz) — "hata" ile
// "kayıtsız" birbirine KARIŞMAMALI; çağıran taraf bunu UNKNOWN'a çevirmelidir
// (bkz. hks_kayit_durumu()).
function hks_kayitli_kisi_sorgu($cfg, $tcVknList, &$ham = null) {
  $arr = '';
  foreach ((array)$tcVknList as $tc) {
    // Sorgu da yalnız rakamla yapılır — aksi hâlde "kayıtlı mı" cevabı ile
    // bildirimde kullanılan değer FARKLI olur ve kapı yanlış karar verir.
    $tc = hks_tc_normalize($tc);
    if ($tc === '') continue;
    $arr .= '<c:string>' . hks_esc($tc) . '</c:string>';
  }
  $ic = '<a:TcKimlikVergiNolar xmlns:c="http://schemas.microsoft.com/2003/10/Serialization/Arrays">'
      . $arr . '</a:TcKimlikVergiNolar>';
  $istek = '<Istek xmlns:a="' . HKS_NS_SC . '">' . $ic . '</Istek>';
  $xml = hks_soap_cagir('Bildirim', 'BildirimServisKayitliKisiSorgu',
    hks_taban_istek('BaseRequestMessageOf_KayitliKisiSorguIstek', $istek, $cfg));
  $duz = hks_sadelestir($xml);
  $ham = preg_replace('/\s+/', ' ', substr($duz, 0, 1400));
  $hata = hks_islem_kontrol($duz);
  if ($hata) throw new Exception('KayitliKisiSorgu: ' . $hata . ' || HAM: ' . $ham);
  $sonuc = [];
  foreach (hks_bloklar($duz, 'KayitliKisiSorguDTO') as $b) {
    $sonuc[] = hks_kayitlikisi_dto_ayikla($b);
  }
  return $sonuc;
}

// SAF (ağsız) DTO ayrıştırıcı — hks_bildirimsorgu_dto_ayikla() ile AYNI desen.
// Önceksiz (namespace soyulmuş), sarmalayıcısız TEK "KayitliKisiSorguDTO" bloğu
// bekler. hks_kayitli_kisi_sorgu() ÜRETİMDE bunu kullanır; testler de doğrudan
// bunu çağırarak gerçek ayrıştırma kod yolunu (SOAP çağrısı OLMADAN) doğrular.
function hks_kayitlikisi_dto_ayikla($b) {
  $sifatlar = [];
  foreach (hks_bloklar($b, 'int') as $iv) {
    $n = (int)trim((string)$iv);
    if ($n > 0) $sifatlar[] = $n;
  }
  $kmRaw = hks_deger($b, 'KayitliKisiMi');
  $durum = hks_kayitlimi_durumu($kmRaw);
  return [
    'tcVkn'             => trim((string)hks_deger($b, 'TcKimlikVergiNo')),
    'durum'             => $durum,
    'kayitliMi'         => $durum === HKS_DURUM_REGISTERED,   // geriye dönük kolaylık alanı
    'sifatlar'          => $sifatlar,
    'rawKayitliKisiMi'  => $kmRaw,                            // teşhis (credential İÇERMEZ)
  ];
}

// Tek bir TC/VKN için kayıt durumunu KESİN tri-state olarak döndürür:
// REGISTERED | NOT_REGISTERED | UNKNOWN. UNKNOWN'a düşen TÜM durumlar (P0,
// kılavuz 0.1.14 uyum düzeltmesi): SOAP/ağ hatası veya IslemKodu başarısız
// (hks_kayitli_kisi_sorgu istisna fırlatır), dönen listede sorgulanan TC'ye
// eşleşen DTO YOK, veya DTO var ama "KayitliKisiMi" boolean'a çevrilemiyor.
// "Liste boş → kayıtsız" ÇIKARIMI ASLA YAPILMAZ.
// $detay: teşhis amaçlı güvenli metadata (tcVknMatched, rawKayitliKisiMi,
// sifatIds, sebep) — parola/ServicePassword/tam credential/ham SOAP body
// İÇERMEZ.
function hks_kayit_durumu($cfg, $tc, &$ham = null, &$detay = null) {
  $tc = trim((string)$tc);
  try {
    $liste = hks_kayitli_kisi_sorgu($cfg, [$tc], $ham);
  } catch (Throwable $e) {
    $detay = ['durum' => HKS_DURUM_UNKNOWN, 'sebep' => 'soap_hata', 'mesaj' => $e->getMessage()];
    return HKS_DURUM_UNKNOWN;
  }
  foreach ($liste as $row) {
    if ($row['tcVkn'] !== '' && hks_tc_esit($row['tcVkn'], $tc)) {
      $detay = [
        'durum' => $row['durum'], 'tcVknMatched' => $row['tcVkn'],
        'rawKayitliKisiMi' => $row['rawKayitliKisiMi'], 'sifatIds' => $row['sifatlar'],
      ];
      return $row['durum'];
    }
  }
  $detay = ['durum' => HKS_DURUM_UNKNOWN, 'sebep' => 'dto_bulunamadi', 'tcVknIstenen' => $tc];
  return HKS_DURUM_UNKNOWN;
}
