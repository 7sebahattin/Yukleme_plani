<?php
// =============================================================================
// HAL KAYIT — "TEKRAR GÖNDER" KÜTÜPHANESİ (include-only)
// =============================================================================
// Gönderilenler listesindeki bir kaydı FORMA DOLU olarak yeniden açmak için
// gereken iki saf işi yapar:
//   1) hks_gonderim_kopyasi()  — gönderim anında taslağın BEYAZ LİSTELİ
//      kopyası (hks_gonderilenler.veri.kopya; migration YOK, JSON'a alan).
//   2) hks_gonderim_tohumu()   — bir gönderilenler satırından, taslakDuzenle()
//      (app.html) biçiminde bir "tohum" kurar: kopya varsa ondan, yoksa (ESKİ
//      kayıt) kolonlardan + referans kataloğundan + Kişi Havuzu'ndan.
//
// Ek (v306): hks_gonderilen_adlari() / hks_gonderilen_ulke_isimle() — Gönderilenler
// ve Taslaklar LİSTESİNDE "Ülke" metnine ad yerine TC/VKN yazılmış kayıtlarda
// (kayıtlı karşı tarafta form adı doldurmaz) adı Kişi Havuzu'ndan gösterir.
// Yalnız GÖRÜNTÜ: saklı kayıt değişmez, tohum/gönderim bu çıktıyı OKUMAZ.
//
// BU DOSYA HİÇBİR ŞEY YAZMAZ: taslak yazmanın TEK yolu hâlâ
// hks_taslak_olustur()'dur (taslak_lib.php → taslak_kaydet ucu). Tohum yalnız
// formu doldurur; kullanıcı plaka/kiloyu düzeltip "Taslağa Kaydet" der ve
// doğrulama oradan geçer. İkinci bir yazma yolu AÇMAYIN.
//
// Bağımlılıklar: kisi_havuzu_lib.php (→ hks_soap.php; saf, ağsız). Bunun
// DIŞINDA hks_tr_normalize() (taslak_lib.php) ve hks_kv_oku() (db.php)
// çağrılır; bunları çağıran api.php zaten yüklemiştir. taslak_lib.php burada
// BİLEREK require EDİLMEZ — config.php üzerinden MySQL bağlantısı ister, test
// (scripts/hks_tekrar_gonder_smoke.php) bellek içi SQLite ile çalışamazdı.
// Test gerçek hks_tr_normalize'ı kaynaktan ayıklar, hks_kv_oku'yu taklit eder.
//
// Çıktı basmaz, exit etmez, oturum/yetki okumaz; .htaccess web'e kapatır.
// =============================================================================

require_once __DIR__ . '/kisi_havuzu_lib.php';   // hks_kisi_tc_ile / hks_kisi_tablo / hks_tc_normalize

// Kopyanın şema sürümü — okuma yalnız bu sürümü tanır, gerisi ESKİ kayıt sayılır.
const HKS_KOPYA_SURUM = 1;

// ortak BEYAZ LİSTESİ (sözleşme §1a). BİLEREK DIŞARIDA kalanlar:
//   kaynak            → beyan bağı; kopyadan açılan taslak beyanı "gönderildi"
//                       saymasın / başka beyana bağlanmasın.
//   gidecekAdres      → gönderim anında işyerinden eklenir (taslak_gonder).
//   eskiTaslakId      → düzenleme izi; tekrar gönderimde eski taslak silinmez.
//   ikinciDogumTarihi / ikinciCep → KİŞİSEL VERİ; okumada Kişi Havuzu'ndan TC ile.
//   sonuç / uniqueId alanları → gönderimin sonucu, taslağın parçası değil.
function hks_kopya_ortak_anahtarlari(): array {
  return [
    'sifatId', 'bildirimTuruId', 'turAd', 'urunId', 'urunAd', 'plaka', 'belgeNo',
    'belgeTipiId', 'yurtIci', 'kayitZorunlu', 'fiyatGonder', 'fiyat', 'isletmeTuruId',
    'ikinciTc', 'ikinciSifatId', 'ikinciAd', 'hedefAdres', 'ilId', 'ilceId', 'beldeId',
    'ulkeAd', 'gidecekIsyeriId', 'gidecekIsyeriAd', 'ulkeId', 'referanssiz', 'uretSevk',
    'ikinciKayitsiz', 'malinNiteligi', 'malinKodNo', 'malinCinsiId', 'uretimSekli',
    'miktarBirimId', 'uretimIlId', 'uretimIlceId', 'uretimBeldeId', 'ithalat',
    'gelenUlkeId', 'analiz', 'planKg', 'planSorgu',
  ];
}

// Plan sorgusunun yalnız künye sorgusunu kuran alanları (api.php hks_plan_kunye_coz).
function hks_kopya_plan_sorgu_anahtarlari(): array {
  return ['urunId', 'aySayisi', 'isletmeTuruId', 'sirala', 'rusum', 'tarihSira'];
}

// Skaler mi (string/int/float/bool/null)? Dizi/nesne değerler kopyaya girmez —
// beyaz listedeki her alan formda tek bir kutuya karşılık gelir.
function hks_kopya_skaler($v): bool {
  return $v === null || is_string($v) || is_int($v) || is_float($v) || is_bool($v);
}

// v498: ortak.fiyatBekliyor / ortak.tamamlanacak bayrakları BİLEREK beyaz listede DEĞİL —
// kopya (Tekrar gönder) bayrak taşımaz; taslağı tam alanlarla yeniden kaydeder.
// Gönderilen taslağın beyaz listeli kopyası. GÖNDERİMİ ASLA BOZMAZ: her hata
// yutulur ve null döner (taslak_gonder geri alınamaz akışın ortasında çağırır).
// Dönüş: ['v' => 1, 'ortak' => [...], 'satirlar' => [['kunyeNo','miktar'], ...]] | null.
function hks_gonderim_kopyasi(array $veri): ?array {
  try {
    $kaynakOrtak = $veri['ortak'] ?? null;
    if (!is_array($kaynakOrtak)) return null;

    $ortak = [];
    foreach (hks_kopya_ortak_anahtarlari() as $k) {
      if (!array_key_exists($k, $kaynakOrtak)) continue;
      $v = $kaynakOrtak[$k];
      if ($k === 'planSorgu') {
        if (!is_array($v)) continue;
        $ps = [];
        foreach (hks_kopya_plan_sorgu_anahtarlari() as $pk) {
          if (array_key_exists($pk, $v) && hks_kopya_skaler($v[$pk])) $ps[$pk] = $v[$pk];
        }
        if ($ps) $ortak['planSorgu'] = $ps;
        continue;
      }
      if (hks_kopya_skaler($v)) $ortak[$k] = $v;
    }
    if (!$ortak) return null;

    $satirlar = [];
    foreach ((is_array($veri['satirlar'] ?? null) ? $veri['satirlar'] : []) as $s) {
      if (!is_array($s)) continue;
      $no = $s['kunyeNo'] ?? null;
      $mk = $s['miktar'] ?? null;
      if (!hks_kopya_skaler($no) || is_bool($no) || $no === null || !is_numeric($mk)) continue;
      $satirlar[] = ['kunyeNo' => (string)$no, 'miktar' => round((float)$mk, 3)];
    }
    return ['v' => HKS_KOPYA_SURUM, 'ortak' => $ortak, 'satirlar' => $satirlar];
  } catch (Throwable $e) {
    return null;
  }
}

// ── Eski kayıt yardımcıları (saf) ───────────────────────────────────────────

// Ad karşılaştırma anahtarı: trim + iç boşlukları teke indir + hks_tr_normalize
// (Türkçe İ/I). Kişi Havuzu adları zaten tek boşlukla saklanır
// (hks_kisi_dogrula); bulanık/parçalı eşleşme YOK — yalnız TAM eşitlik.
function hks_tekrar_ad_anahtari($s): string {
  return hks_tr_normalize(trim((string)preg_replace('/\s+/u', ' ', (string)$s)));
}

// Katalog listesinde ($liste = [['id','ad'], ...]) adı TAM eşleşen TEK kaydı bulur.
// Hiç ya da birden çok eşleşme → null (id ASLA uydurulmaz).
function hks_katalog_tek_eslesme($liste, $ad): ?array {
  $hedef = hks_tekrar_ad_anahtari($ad);
  if ($hedef === '' || !is_array($liste)) return null;
  $bulunan = null;
  foreach ($liste as $x) {
    if (!is_array($x) || !isset($x['id'], $x['ad'])) continue;
    if (hks_tekrar_ad_anahtari($x['ad']) !== $hedef) continue;
    if ($bulunan !== null) return null;   // birden çok → belirsiz
    $bulunan = ['id' => $x['id'], 'ad' => (string)$x['ad']];
  }
  return $bulunan;
}

// Kişi Havuzu'nda AD ile TAM ve TEK eşleşme (eski kayıtta yalnız ad elimizde).
// Aynı adda iki kişi varsa null — yanlış kişinin TC'siyle bildirim kurulmasın.
// Türkçe büyük/küçük harf (İ/ı) SQL harmanlamasına bırakılamayacağı için
// karşılaştırma PHP'de yapılır; havuz küçüktür (liste ucu da 2000 ile sınırlı).
function hks_kisi_ad_ile_tek(PDO $db, string $ad): ?array {
  $hedef = hks_tekrar_ad_anahtari($ad);
  if ($hedef === '') return null;
  $bulunan = null;
  $st = $db->query('SELECT * FROM ' . hks_kisi_tablo() . " WHERE ad <> ''");
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if (hks_tekrar_ad_anahtari($r['ad'] ?? '') !== $hedef) continue;
    if ($bulunan !== null) return null;   // birden çok → belirsiz
    $bulunan = $r;
  }
  return $bulunan;
}

// Eski kaydın türünü çözer: önce yapısal bildirim_turu kodu (P3), yoksa
// ulke_ad'a gömülü yön öneki. Dönüş: ['tur' => katalog adı, 'yurtIci', 'referanssiz',
// 'uretSevk', 'sevk', 'karsi' => önekten sonraki ham metin | null].
// 'Yurt içi → ' öneki hem Sevk Etme hem yurt içi Satış'ta kullanılır; kod yoksa
// ayrım fiyattan yapılır (Sevk Etme fiyatsızdır → kayıtta fiyat 0) — aynı kural
// hks_bildirim_turu_kodu()'nda (fiyatGonder) da var.
function hks_eski_tur_coz(array $row): array {
  $ulke = (string)($row['ulke_ad'] ?? '');
  $onekler = [
    'Üreticiden Sevk Alım ← ' => 'URETICIDEN_SEVK_ALIM',
    'Satın Alım ← '           => 'SATIN_ALIM',
    'Yurt içi → '             => 'YURT_ICI',
  ];
  $onekKod = null; $karsi = null;
  foreach ($onekler as $onek => $kod) {
    if (strncmp($ulke, $onek, strlen($onek)) === 0) {
      $onekKod = $kod;
      $karsi = trim(substr($ulke, strlen($onek)));
      break;
    }
  }
  $kod = trim((string)($row['bildirim_turu'] ?? ''));
  if ($kod === '') {
    $kod = $onekKod ?? 'SATIS';
    if ($kod === 'YURT_ICI') $kod = (float)($row['fiyat'] ?? 0) > 0 ? 'SATIS' : 'SEVK_ETME';
  }
  switch ($kod) {
    case 'URETICIDEN_SEVK_ALIM':
      return ['tur' => 'Üreticiden Sevk Alım', 'yurtIci' => true, 'referanssiz' => true, 'uretSevk' => true, 'sevk' => false, 'karsi' => $karsi];
    case 'SATIN_ALIM':
      return ['tur' => 'Satın Alım', 'yurtIci' => true, 'referanssiz' => true, 'uretSevk' => false, 'sevk' => false, 'karsi' => $karsi];
    case 'SEVK_ETME':
      return ['tur' => 'Sevk Etme', 'yurtIci' => true, 'referanssiz' => false, 'uretSevk' => false, 'sevk' => true, 'karsi' => $karsi];
    default:
      // SATIS: yurt içi Satış ('Yurt içi → ' önekli) ya da yurt dışı (ihracat).
      $yurtIci = $onekKod === 'YURT_ICI';
      return ['tur' => 'Satış', 'yurtIci' => $yurtIci, 'referanssiz' => false, 'uretSevk' => false, 'sevk' => false,
              'karsi' => $yurtIci ? $karsi : null];
  }
}

// " (İl/İlçe)" son eki — Üreticiden Sevk Alım ve kayıtsız alıcılı yurt içi
// Satış'ta app.html ulkeAd'a ekler. Yalnız "/" içeren parantez atılır.
function hks_eski_adres_eki_at(string $s): string {
  return trim((string)preg_replace('#\s*\([^()/]*/[^()]*\)\s*$#u', '', $s));
}

// ── Listede karşı taraf adı (v306) ──────────────────────────────────────────

// app.html ulkeAd'ı şöyle yazar: '<önek>' + (ad || TC/VKN) [+ ' (İl/İlçe)'].
// Kayıtlı karşı tarafta ad boş kaldığından metne YALNIZ 10/11 haneli numara
// düşer. Kalıp tam o durumu yakalar: önek + numara + ops. parantezli adres eki.
const HKS_ULKE_AD_KALIBI = '/^(Üreticiden Sevk Alım ← |Satın Alım ← |Yurt içi → )(\d{10,11})(\s*\([^()]*\))?$/u';

// Metindeki karşı taraf numarası (yalnız numara düşmüşse), yoksa null.
function hks_gonderilen_ulke_tc($ulkeAd): ?string {
  return preg_match(HKS_ULKE_AD_KALIBI, trim((string)$ulkeAd), $m) ? $m[2] : null;
}

// Numara yerine adı koyar: önek ve adres eki AYNEN korunur. Havuzda adı yoksa
// (ya da metin zaten ad taşıyorsa) metin DEĞİŞMEZ. $tcAd = [tc => ad].
function hks_gonderilen_ulke_isimle($ulkeAd, array $tcAd): string {
  $ham = (string)$ulkeAd;
  if (!preg_match(HKS_ULKE_AD_KALIBI, trim($ham), $m)) return $ham;
  $ad = trim((string)preg_replace('/\s+/u', ' ', (string)($tcAd[$m[2]] ?? '')));
  if ($ad === '') return $ham;
  return $m[1] . $ad . ($m[3] ?? '');
}

// Verilen TC/VKN listesi için [tc => ad] haritası (adı boş olanlar yok).
// Kaynak sırası (v638):
//   1) Kişi Havuzu (hks_kisiler) — eski / caride olmayan kayıtlar için yedek.
//   2) Cari Kartlar (cari_kartlar) — v621'den beri "Kişi Seç"in tek kaynağı;
//      unvan varsa havuzu EZER. personel tipi ve yurt dışı standart VKN
//      (2222222222) hariç tutulur; aktif kart pasif karttan önceliklidir.
// İki kaynak birbirinden bağımsız try/catch içindedir: tablo ya da ek kolon
// (tckn) yoksa sessizce atlanır, liste ucu adlandırma yüzünden ASLA çökmez.
function hks_tc_ad_haritasi(PDO $db, array $tcler): array {
  $aranan = [];
  foreach ($tcler as $tc) {
    $tc = trim((string)$tc);
    if ($tc !== '') $aranan[$tc] = true;
  }
  if (!$aranan) return [];
  // Anahtarlar sayısal diziyse PHP int'e çevirir — sorguya HEP metin olarak ver
  // (tc/vergi_no/tckn metindir; başı sıfırlı numara sayısal karşılaştırmayla yanlış eşleşirdi).
  $liste = array_map('strval', array_keys($aranan));
  $harita = [];

  // 1) Kişi Havuzu (yedek)
  try {
    foreach (array_chunk($liste, 200) as $parca) {
      $yer = implode(',', array_fill(0, count($parca), '?'));
      $st = $db->prepare('SELECT tc, ad FROM ' . hks_kisi_tablo() . " WHERE ad <> '' AND tc IN ($yer)");
      $st->execute($parca);
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ad = trim((string)($r['ad'] ?? ''));
        if ($ad !== '') $harita[(string)$r['tc']] = $ad;
      }
    }
  } catch (Throwable $e) { /* havuz okunamadı — cari yine denenir */ }

  // 2) Cari Kartlar (birincil kaynak; unvan havuzu ezer)
  $cariAd = [];
  try {
    foreach (array_chunk($liste, 200) as $parca) {
      $yer = implode(',', array_fill(0, count($parca), '?'));
      $rows = null;
      try {
        $st = $db->prepare("SELECT unvan, vergi_no, tckn FROM cari_kartlar WHERE unvan <> '' AND (tip IS NULL OR tip <> 'personel') AND (vergi_no IN ($yer) OR tckn IN ($yer)) ORDER BY aktif DESC, id ASC");
        $st->execute(array_merge($parca, $parca));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
      } catch (PDOException $e) {
        // v611 ek şeması (tckn kolonu) henüz kurulmamış olabilir → yalnız vergi_no
        $st = $db->prepare("SELECT unvan, vergi_no FROM cari_kartlar WHERE unvan <> '' AND (tip IS NULL OR tip <> 'personel') AND vergi_no IN ($yer) ORDER BY aktif DESC, id ASC");
        $st->execute($parca);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
      }
      foreach ($rows as $r) {
        $unvan = trim((string)($r['unvan'] ?? ''));
        if ($unvan === '') continue;
        $vn = (string)preg_replace('/\s+/', '', (string)($r['vergi_no'] ?? ''));
        if ($vn !== '' && $vn !== '2222222222' && isset($aranan[$vn]) && !isset($cariAd[$vn])) {
          $cariAd[$vn] = $unvan;
        }
        $tcK = (string)preg_replace('/\s+/', '', (string)($r['tckn'] ?? ''));
        if ($tcK !== '' && isset($aranan[$tcK]) && !isset($cariAd[$tcK])) {
          $cariAd[$tcK] = $unvan;
        }
      }
    }
  } catch (Throwable $e) { /* cari tablosu yoksa sessizce havuz sonucu döner */ }

  foreach ($cariAd as $k => $v) $harita[(string)$k] = $v;
  return $harita;
}

// Verilen ulkeAd metinlerindeki numaralar için Cari + Kişi Havuzu'ndan [tc => ad]
// haritası (adı boş olanlar yok). Parça parça sorgu; hata YUTULUR.
function hks_gonderilen_adlari(PDO $db, array $ulkeAdlari): array {
  $tcler = [];
  foreach ($ulkeAdlari as $u) {
    $tc = hks_gonderilen_ulke_tc($u);
    if ($tc !== null) $tcler[$tc] = true;
  }
  if (!$tcler) return [];
  return hks_tc_ad_haritasi($db, array_map('strval', array_keys($tcler)));
}

// Gelen bildirimler (v432): TC/VKN listesi için Cari + Kişi Havuzu'ndan [tc => ad]
// (adı boş olanlar yok). Parça parça sorgu, hata YUTULUR.
function hks_gelen_kisi_adlari(PDO $db, array $tcler): array {
  return hks_tc_ad_haritasi($db, $tcler);
}

// ── Gönderilen toplamı: yalnız BAŞARILI satırlar (v308) ─────────────────────

// Bir sonuç satırı başarılı mı? api.php taslak_gonder'deki ölçütle AYNI:
// künye no dolu, '0' değil, hata kodu yok.
function hks_sonuc_basarili_mi($s): bool {
  if (!is_array($s)) return false;
  $no = (string)($s['yeniKunyeNo'] ?? '');
  return $no !== '' && $no !== '0' && empty($s['hataKodu']);
}

// Başarılı satırların [kg, adet]'i. Kg, sonucun kendi miktarından; o yoksa (0)
// ve sonuç sayısı gönderilen satır sayısına eşitse aynı sıradaki gönderilen
// satırdan. Hiç başarılı satır yoksa ya da kg bulunamazsa kg = null (çağıran
// kayıtlı değerle devam eder) — hatalı satırlar toplama ASLA girmez.
function hks_basarili_ozet(array $sonuclar, array $satirlar = []): array {
  $kg = 0.0; $adet = 0;
  $esit = count($sonuclar) === count($satirlar);
  foreach (array_values($sonuclar) as $i => $s) {
    if (!hks_sonuc_basarili_mi($s)) continue;
    $adet++;
    $m = (float)($s['miktar'] ?? 0);
    if ($m <= 0 && $esit) $m = (float)($satirlar[$i]['miktar'] ?? 0);
    $kg += $m;
  }
  return [$kg > 0 ? round($kg, 3) : null, $adet];
}

// LİSTE için: kayıtlı toplam/adet, hatalı satır içeren ESKİ kayıtlarda da doğru
// görünsün (kayıtlar tüm satırları topluyordu). Hata yoksa kayıt AYNEN döner;
// veri/ sonuç yoksa ya da başarılı kg çıkmıyorsa kayıtlı değerler korunur.
// Yalnız görüntü — DB'deki satır değişmez.
function hks_gonderilen_gercek_toplam(array $veri, float $kayitliKg, int $kayitliAdet): array {
  $sonuclar = is_array($veri['sonuclar'] ?? null) ? $veri['sonuclar'] : [];
  if (!$sonuclar) return [$kayitliKg, $kayitliAdet];
  $hataVar = false;
  foreach ($sonuclar as $s) if (!hks_sonuc_basarili_mi($s)) { $hataVar = true; break; }
  if (!$hataVar) return [$kayitliKg, $kayitliAdet];
  [$kg, $adet] = hks_basarili_ozet($sonuclar);
  if ($kg === null) return [$kayitliKg, $kayitliAdet];
  return [$kg, $adet];
}

// ── Tohum ───────────────────────────────────────────────────────────────────

// Bir hks_gonderilenler satırından taslakDuzenle() biçiminde tohum kurar.
// HİÇBİR ŞEY YAZMAZ. Firma izolasyonu ve hedef firmanın varlığı ÇAĞIRANDA
// (api.php gonderilen_tohum) denetlenir; $hedefFirmaId yalnız bilgi amaçlıdır,
// karar $firmaDegisti'dir.
// Dönüş: ['tohum' => ['satirlar' => [...], 'ortak' => [...]],
//         'kaynak' => 'kopya'|'eski', 'plana' => bool, 'notlar' => [string, ...]]
function hks_gonderim_tohumu(PDO $db, array $row, ?string $hedefFirmaId = null, bool $firmaDegisti = false): array {
  $notlar = [];
  $plana = false;

  $veri = json_decode((string)($row['veri'] ?? ''), true);
  $ham = is_array($veri) ? ($veri['kopya'] ?? null) : null;
  // Saklı kopya YENİDEN beyaz listeden geçirilir: DB'deki veri eski/bozuk ya da
  // elle değiştirilmiş olabilir; forma yalnız tanınan alanlar gitsin.
  $kopya = (is_array($ham) && (int)($ham['v'] ?? 0) === HKS_KOPYA_SURUM) ? hks_gonderim_kopyasi($ham) : null;

  if ($kopya !== null) {
    $kaynak = 'kopya';
    $ortak = $kopya['ortak'];
    $satirlar = $kopya['satirlar'];
    // Referanslı + künye satırlı: o künyeler kullanıldı (kalanı düştü) — aynı
    // künyelerle tekrar göndermek stok hatası verir. Plan taslağına çevrilir;
    // künyeler gönderim anında canlı stoktan seçilir (hks_plan_kunye_coz).
    if (empty($ortak['referanssiz']) && $satirlar) {
      $toplam = 0.0;
      foreach ($satirlar as $s) $toplam += (float)$s['miktar'];
      $satirlar = [];
      unset($ortak['planKg'], $ortak['planSorgu']);
      $urunId = $ortak['urunId'] ?? '';
      if ($urunId !== '' && $urunId !== null && (string)$urunId !== '0' && round($toplam, 3) > 0) {
        $ortak['planKg'] = round($toplam, 3);
        $ortak['planSorgu'] = ['urunId' => $urunId, 'aySayisi' => 12, 'isletmeTuruId' => 0, 'sirala' => 'azalan'];
        $plana = true;
        $notlar[] = 'Önceki künyeler kullanıldığı için plan taslağı olarak açıldı — künyeler gönderimde stoktan seçilir.';
      } else {
        $notlar[] = 'Ürün seçip künyeleri yeniden getirin.';
      }
    }
    // Plan kopyası (satır yok, planKg > 0) ve referanssız tek satır ('0') olduğu gibi kalır.
  } else {
    $kaynak = 'eski';
    [$ortak, $satirlar, $plana, $eskiNotlar] = hks_eski_tohum_kur($db, $row);
    $notlar = array_merge($notlar, $eskiNotlar);
  }

  // Kişisel veri kopyada YOK — karşı taraf TC'si varsa Kişi Havuzu'ndan doldurulur
  // (yalnız doluysa). Havuz yoksa/okunamazsa sessizce atlanır: alanlar formda girilir.
  $tc = hks_tc_normalize($ortak['ikinciTc'] ?? '');
  if ($tc !== '') {
    try {
      $kisi = hks_kisi_tc_ile($db, $tc);
      if ($kisi) {
        $dogum = substr(trim((string)($kisi['dogum'] ?? '')), 0, 10);
        if ($dogum !== '') $ortak['ikinciDogumTarihi'] = $dogum;
        $cep = trim((string)($kisi['cep'] ?? ''));
        if ($cep !== '') $ortak['ikinciCep'] = $cep;
      }
    } catch (Throwable $e) { /* havuz okunamadı — form elle doldurulur */ }
  }

  // Firma değişti: bildirimci sıfatı ve gidecek işyeri FİRMAYA ÖZGÜDÜR (başka
  // firmanın işyeri id'siyle bildirim kurulamaz) → boşaltılır, yeniden seçilir.
  if ($firmaDegisti) {
    unset($ortak['sifatId'], $ortak['gidecekIsyeriId'], $ortak['gidecekIsyeriAd']);
    $notlar[] = 'Firma değişti: bildirimci sıfatı ve işyeri/depo yeniden seçilmeli.';
  }

  return [
    'tohum'  => ['satirlar' => array_values($satirlar), 'ortak' => $ortak],
    'kaynak' => $kaynak,
    'plana'  => $plana,
    'notlar' => array_values($notlar),
  ];
}

// ESKİ kayıt (kopya yok): yalnız kolonlardan kısmi kurulum. Katalog eşleşmesi
// yalnız TAM ad ile; bulunamayan alan BOŞ kalır, kullanıcı formda seçer.
// Dönüş: [$ortak, $satirlar, $plana, $notlar].
function hks_eski_tohum_kur(PDO $db, array $row): array {
  $notlar = [];
  $plana = false;
  try { $katalog = hks_kv_oku('listeler_cache', null); } catch (Throwable $e) { $katalog = null; }
  if (!is_array($katalog)) $katalog = [];

  $tur = hks_eski_tur_coz($row);
  $fiyat = (float)($row['fiyat'] ?? 0);
  // Hatalı satır içeren eski kayıtta kayıtlı toplam hatalıyı da içerir — yalnız
  // başarılı kg alınır (tekrar gönderimde yanlış kilo planlanmasın).
  $__v = json_decode((string)($row['veri'] ?? ''), true);
  [$kg] = hks_gonderilen_gercek_toplam(is_array($__v) ? $__v : [], (float)($row['toplam_kg'] ?? 0), (int)($row['adet'] ?? 0));
  $kg = round((float)$kg, 3);
  $urunAd = trim((string)($row['urun_ad'] ?? ''));

  $ortak = [
    'plaka'   => (string)($row['plaka'] ?? ''),
    'belgeNo' => (string)($row['belge_no'] ?? ''),
  ];
  $t = hks_katalog_tek_eslesme($katalog['bildirimTurleri'] ?? null, $tur['tur']);
  if ($t) { $ortak['bildirimTuruId'] = $t['id']; $ortak['turAd'] = $t['ad']; }
  if ($urunAd !== '') $ortak['urunAd'] = $urunAd;
  $urun = $urunAd !== '' ? hks_katalog_tek_eslesme($katalog['urunler'] ?? null, $urunAd) : null;

  $satirlar = [];
  if ($tur['referanssiz']) {
    // Satın Alım / Üreticiden Sevk Alım: malın adı = ürün kataloğu (sMalUrun);
    // cins / üretim yeri / birim kayıtta yok → formda seçilir.
    $ortak += ['yurtIci' => true, 'referanssiz' => true, 'kayitZorunlu' => false,
               'uretSevk' => $tur['uretSevk'], 'fiyatGonder' => true, 'fiyat' => $fiyat];
    if ($tur['uretSevk']) $ortak['hedefAdres'] = true;
    if ($urun) $ortak['malinKodNo'] = $urun['id'];
    if ($kg > 0) $satirlar = [['kunyeNo' => '0', 'miktar' => $kg]];
  } else {
    if ($tur['yurtIci']) {
      $ortak += ['yurtIci' => true, 'kayitZorunlu' => $tur['sevk'], 'fiyatGonder' => !$tur['sevk'],
                 'fiyat' => $tur['sevk'] ? 0 : $fiyat];
    } else {
      $ortak['fiyat'] = $fiyat;
      $ulkeAd = trim((string)($row['ulke_ad'] ?? ''));
      if ($ulkeAd !== '') $ortak['ulkeAd'] = $ulkeAd;
      $ulke = $ulkeAd !== '' ? hks_katalog_tek_eslesme($katalog['ulkeler'] ?? null, $ulkeAd) : null;
      if ($ulke) $ortak['ulkeId'] = $ulke['id'];
    }
    // Referanslı: eski künyeler kullanıldı → plan taslağı (künyeler gönderimde).
    if ($urun) $ortak['urunId'] = $urun['id'];
    if ($urun && $kg > 0) {
      $ortak['planKg'] = $kg;
      $ortak['planSorgu'] = ['urunId' => $urun['id'], 'aySayisi' => 12, 'isletmeTuruId' => 0, 'sirala' => 'azalan'];
      $plana = true;
      $notlar[] = 'Önceki künyeler kullanıldığı için plan taslağı olarak açıldı — künyeler gönderimde stoktan seçilir.';
    } else {
      $notlar[] = 'Ürün seçip künyeleri yeniden getirin.';
    }
  }

  // Karşı taraf (yurt içi): önekten sonraki ad. Ad boşken app.html TC'yi yazar
  // ("Satın Alım ← <TC>") → 10/11 hane rakamsa doğrudan TC. Değilse Kişi
  // Havuzu'nda AD ile TAM ve TEK eşleşme; yoksa/birden çoksa BOŞ.
  // " (İl/İlçe)" eki: Üreticiden Sevk Alım'da HEP vardır → atılır. 'Yurt içi → '
  // önekinde yalnız kayıtsız alıcıda vardır → önce tam ad, eşleşmezse eksiz ad.
  // Satın Alım'da app.html ek koymaz → yalnız tam ad.
  if ($tur['yurtIci'] && $tur['karsi'] !== null && $tur['karsi'] !== '') {
    $ad = $tur['karsi'];
    if ($tur['uretSevk'])        $adaylar = [hks_eski_adres_eki_at($ad)];
    elseif ($tur['referanssiz']) $adaylar = [$ad];
    else                         $adaylar = [$ad, hks_eski_adres_eki_at($ad)];
    $bulundu = false;
    foreach (array_unique($adaylar) as $aday) {
      if ($aday === '') continue;
      if (preg_match('/^\d{10,11}$/', $aday)) {
        $ortak['ikinciTc'] = $aday;
        $bulundu = true;
        break;
      }
      try { $kisi = hks_kisi_ad_ile_tek($db, $aday); } catch (Throwable $e) { $kisi = null; }
      if ($kisi) {
        $ortak['ikinciTc'] = (string)$kisi['tc'];
        $ortak['ikinciAd'] = (string)$kisi['ad'];
        if ((int)($kisi['sifat_id'] ?? 0) > 0) $ortak['ikinciSifatId'] = (int)$kisi['sifat_id'];
        $bulundu = true;
        break;
      }
    }
    if (!$bulundu) {
      $notlar[] = 'Karşı taraf Kişi Havuzu\'nda tek kayıtla eşleşmedi — karşı tarafı seçin.';
    }
  }

  if (!$katalog) {
    $notlar[] = 'Referans listeleri yüklü değil — tür/ürün/ülke eşleştirilemedi; listeleri güncelleyip seçin.';
  }
  $notlar[] = 'Eski kayıt: ürün cinsi, üretim yeri, işyeri gibi alanları kontrol edip seçin.';
  return [$ortak, $satirlar, $plana, $notlar];
}

// =============================================================================
// AYNI GÜN AYNI PLAKA UYARISI (v416) — SALT OKUNUR
// =============================================================================
// Aynı gün aynı plakaya (plaka yoksa aynı belge no'ya) ikinci bir gönderim, HKS'in
// "plaka + gün" ile çalışan Çoklu Künye / toplu künye sorgularında iki gönderimin
// künyelerini KARIŞTIRIR. Gönderim ENGELLENMEZ (aynı tırla iki müstahsilden alım
// gibi meşru durumlar var); Gönderim Onayı ve Taslaklar kartında uyarı gösterilir.
// Kapsam = AYNI FİRMA (Gönderilenler listesiyle birebir firma izolasyonu) + o gün
// (sunucu saati; gönderilenler.zaman da sunucu saatiyle yazılır).

// Plaka karşılaştırması: büyük harf, yalnız harf/rakam ("33 ncn-99" = "33NCN99").
function hks_plaka_norm($p): string {
  return preg_replace('/[^0-9A-Z]/', '', strtoupper(trim((string)$p)));
}

// $gun 'YYYY-MM-DD' (null = bugün). Döner: o gün aynı plaka/belge no ile yapılmış
// gönderimler, en yeni önce: [{id, zaman, plaka, belgeNo, ulkeAd, urunAd, toplamKg}].
// Plaka doluysa plaka, boşsa belge no karşılaştırılır; ikisi de boşsa [] döner.
function hks_bugun_ayni_plaka(PDO $db, string $tablo, string $firmaId, string $firmaAd,
                              string $plaka, string $belgeNo, ?string $gun = null): array {
  $p = hks_plaka_norm($plaka);
  $b = trim($belgeNo);
  if ($p === '' && $b === '') return [];
  $gun = $gun ?: date('Y-m-d');
  $bas = $gun . ' 00:00:00';
  $son = date('Y-m-d', strtotime($gun . ' +1 day')) . ' 00:00:00';
  $st = $db->prepare('SELECT id, zaman, plaka, belge_no, ulke_ad, urun_ad, toplam_kg FROM ' . $tablo . '
    WHERE (firma_id = ? OR (COALESCE(firma_id, \'\') = \'\' AND firma_ad = ?))
      AND zaman >= ? AND zaman < ? ORDER BY zaman DESC');
  $st->execute([$firmaId, $firmaAd, $bas, $son]);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $esit = $p !== ''
      ? hks_plaka_norm($r['plaka'] ?? '') === $p
      : (hks_plaka_norm($r['plaka'] ?? '') === '' && trim((string)($r['belge_no'] ?? '')) === $b);
    if (!$esit) continue;
    $out[] = [
      'id' => (string)$r['id'], 'zaman' => (string)$r['zaman'],
      'plaka' => (string)($r['plaka'] ?? ''), 'belgeNo' => (string)($r['belge_no'] ?? ''),
      'ulkeAd' => (string)($r['ulke_ad'] ?? ''), 'urunAd' => (string)($r['urun_ad'] ?? ''),
      'toplamKg' => (float)($r['toplam_kg'] ?? 0),
    ];
  }
  return $out;
}

// ── Gönderim audit'i (v417) ─────────────────────────────────────────────────
// taslak_gonder'in her sonuç türü (başarılı / kısmi / tam başarısız / belirsiz) ve
// gönderimden ÖNCEKİ niyet kaydı audit_log'a yazılır (module 'hks_gonderim').
// Kullanıcıyı audit_log_event kendisi ekler (current_user → audit_log.user_id).
//
// KİŞİSEL VERİ YAZILMAZ: payload BEYAZ LİSTEYLE kurulur. $sonuc / $ortak ASLA
// doğrudan audit'e geçmez (_audit_sanitize iç içe dizileri süzmez). Dışarıda
// kalanlar: ham / hamIstek (istek XML'i: TC, doğum, cep, ad), sonuclar[].mesaj ve
// genelHata metni (HKS mesajları TC içerir), gonderilenKimlik, ulkeAd (kayıtlı
// karşı tarafta TC/VKN), ikinci* alanlar. Hata için yalnız int hata kodları ve
// "genel hata var mı" bayrağı yazılır.
// HİÇBİR YAZMA YOLU DEĞİLDİR: HKS'e göndermez, tablo yazmaz; tek yazan audit_log_event
// ve o da Throwable'a karşı sarılıdır — HKS akışını ASLA kesmez.

const HKS_GONDERIM_AUDIT_MODUL = 'hks_gonderim';
const HKS_GONDERIM_AUDIT_KUNYE_LIMIT = 100;

// UTF-8'e temizler ve kısaltır (json_encode geçersiz UTF-8'de false döner).
function hks_gonderim_audit_metin($v, int $uzunluk = 150): string {
  $s = is_scalar($v) ? (string)$v : '';
  if (function_exists('mb_scrub')) $s = mb_scrub($s, 'UTF-8');
  return function_exists('mb_substr') ? mb_substr($s, 0, $uzunluk, 'UTF-8') : substr($s, 0, $uzunluk);
}

// Sonuç türü (saf): hiç künye yok + sonuç satırı da genel hata da yok = yanıt
// ayrıştırılamadı ("yanit_bos" — HKS isteği almış olabilir); hiç künye yok = tam_basarisiz;
// hepsi başarılı = basarili; aksi kismi.
function hks_gonderim_sonuc_turu(array $sonuc): string {
  $sonuclar = is_array($sonuc['sonuclar'] ?? null) ? $sonuc['sonuclar'] : [];
  $basarili = 0;
  foreach ($sonuclar as $s) if (hks_sonuc_basarili_mi($s)) $basarili++;
  if ($basarili === 0) {
    return (!$sonuclar && empty($sonuc['genelHata'])) ? 'yanit_bos' : 'tam_basarisiz';
  }
  return $basarili === count($sonuclar) ? 'basarili' : 'kismi';
}

// Gönderen kullanıcının anlık görüntüsü (hks_gonderilenler.veri.gonderen).
function hks_gonderim_gonderen($user): array {
  $u = is_array($user) ? $user : [];
  $ad = $u['display_name'] ?? '';
  if (!is_string($ad) || trim($ad) === '') $ad = $u['username'] ?? '';
  return ['id' => (int)($u['id'] ?? 0), 'ad' => hks_gonderim_audit_metin($ad, 150)];
}

// Gönderimden önce kurulan bağlam (kişisel veri içermeyen alanlar). Saf.
function hks_gonderim_audit_ctx(array $t, array $ortak, array $satirlar, bool $planMi, string $ref, string $bildirimTuru): array {
  $kg = 0.0;
  foreach ($satirlar as $s) $kg += (float)($s['miktar'] ?? 0);
  if ($kg <= 0) $kg = (float)($ortak['planKg'] ?? 0);
  $kaynak = $ortak['kaynak'] ?? null;
  return [
    'ref' => $ref,
    'firma_id' => (string)($t['firma_id'] ?? ''),
    'firma_ad' => (string)($t['firma_ad'] ?? ''),
    'plaka' => (string)($ortak['plaka'] ?? ''),
    'belge_no' => (string)($ortak['belgeNo'] ?? ''),
    'bildirim_turu' => $bildirimTuru,
    'plan' => $planMi,
    'satir_sayisi' => count($satirlar),
    'istenen_kg' => round($kg, 3),
    'beyan_id' => (is_array($kaynak) && ($kaynak['tip'] ?? '') === 'beyan') ? (int)($kaynak['beyanId'] ?? 0) : 0,
    'beyansiz_id' => (is_array($kaynak) && ($kaynak['tip'] ?? '') === 'beyansiz') ? (int)($kaynak['kayitId'] ?? 0) : 0,
    'kalem_id' => (is_array($kaynak) && ($kaynak['tip'] ?? '') === 'beyan') ? (int)($kaynak['kalemId'] ?? 0) : 0,   // v644 (yalnız kalemli beyan)
    'satirlar' => $satirlar,   // yalnız başarılı kg hesabı için okunur, payload'a girmez
  ];
}

// Beyaz listeli payload. $tur: basla | basarili | kismi | tam_basarisiz | belirsiz | yanit_bos.
function hks_gonderim_audit_payload(string $tur, array $ctx, ?array $sonuc = null): array {
  $p = [
    'gonderim_ref' => hks_gonderim_audit_metin($ctx['ref'] ?? '', 40),
    'sonuc_turu' => hks_gonderim_audit_metin($tur, 20),
    'firma_id' => hks_gonderim_audit_metin($ctx['firma_id'] ?? '', 60),
    'firma_ad' => hks_gonderim_audit_metin($ctx['firma_ad'] ?? '', 150),
    'plaka' => hks_gonderim_audit_metin($ctx['plaka'] ?? '', 30),
    'belge_no' => hks_gonderim_audit_metin($ctx['belge_no'] ?? '', 60),
    'bildirim_turu' => hks_gonderim_audit_metin($ctx['bildirim_turu'] ?? '', 30),
    'plan' => !empty($ctx['plan']),
    'satir_sayisi' => (int)($ctx['satir_sayisi'] ?? 0),
    'istenen_kg' => (float)($ctx['istenen_kg'] ?? 0),
  ];
  if (!empty($ctx['beyan_id'])) $p['beyan_id'] = (int)$ctx['beyan_id'];
  if (!empty($ctx['beyansiz_id'])) $p['beyansiz_id'] = (int)$ctx['beyansiz_id'];
  if (!empty($ctx['kalem_id'])) $p['kalem_id'] = (int)$ctx['kalem_id'];
  if ($tur === 'basla' || $sonuc === null) {
    if ($tur === 'belirsiz' && !empty($ctx['exception_sinifi'])) {
      $p['exception_sinifi'] = hks_gonderim_audit_metin($ctx['exception_sinifi'], 80);
    }
    return $p;
  }
  $sonuclar = is_array($sonuc['sonuclar'] ?? null) ? array_values($sonuc['sonuclar']) : [];
  $satirlar = is_array($ctx['satirlar'] ?? null) ? $ctx['satirlar'] : [];
  $kunyeler = []; $kodlar = []; $rusum = 0.0; $basarili = 0;
  foreach ($sonuclar as $s) {
    if (!is_array($s)) continue;
    $rusum += (float)($s['rusum'] ?? 0);
    if (hks_sonuc_basarili_mi($s)) {
      $basarili++;
      $kunyeler[] = hks_gonderim_audit_metin($s['yeniKunyeNo'] ?? '', 40);
    } elseif (!empty($s['hataKodu'])) {
      $kodlar[(int)$s['hataKodu']] = true;
    }
  }
  [$bkg, $badet] = hks_basarili_ozet($sonuclar, $satirlar);
  $p['basarili_kg'] = $bkg ?? 0.0;
  $p['basarili_adet'] = $badet;
  $p['kunye_sayisi'] = $basarili;
  $p['kunyeler'] = array_slice($kunyeler, 0, HKS_GONDERIM_AUDIT_KUNYE_LIMIT);
  $p['hata_sayisi'] = count($sonuclar) - $basarili;
  $p['hata_kodlari'] = array_keys($kodlar);
  $p['genel_hata_var'] = !empty($sonuc['genelHata']);
  $p['rusum'] = round($rusum, 2);
  if (!empty($ctx['gonderim_id'])) $p['gonderim_id'] = hks_gonderim_audit_metin($ctx['gonderim_id'], 40);
  return $p;
}

// Audit yazar; ASLA fırlatmaz (Throwable yutulur, yalnız sınıf adı loglanır).
function hks_gonderim_audit_yaz(string $action, string $tur, array $ctx, ?array $sonuc = null): void {
  try {
    if (!function_exists('audit_log_event')) return;
    audit_log_event($action, HKS_GONDERIM_AUDIT_MODUL, null, null, hks_gonderim_audit_payload($tur, $ctx, $sonuc));
  } catch (Throwable $e) {
    error_log('[hks_gonderim_audit] ' . get_class($e));
  }
}

// =============================================================================
// v526 — PARTİ NO + FATURA DURUMU (saf; SQL yok, DB'ye dokunmaz)
// =============================================================================
// Parti no taslakta `ortak.partiNo` (opsiyonel) olarak durur; HKS'e GİTMEZ
// (hks_soap.php bu alanı okumaz) ve "Tekrar gönder" kopyasına GİRMEZ (beyaz
// listede yok: yeni sevkiyat = yeni parti). Beyan/beyansız kaynaklı taslakta
// parti no BEYANDAN gelir (ortak.kaynak.partiNo) — istemci değeri yok sayılır.
// Fatura durumu Gönderilenler `veri.fatura` = {kesildi, zaman, kullanici}; kayıt
// yoksa varsayılan: yurt dışı bildirimi → kesildi (true), yurt içi → false.
const HKS_PARTI_NO_MAX = 60;

// Serbest metin → parti no: kontrol/biçim karakterleri atılır, trim, en çok 60 karakter.
function hks_parti_no_normalize($s): string {
  if (!is_string($s) && !is_int($s) && !is_float($s)) return '';
  $s = (string)$s;
  if (!mb_check_encoding($s, 'UTF-8')) $s = (string)mb_convert_encoding($s, 'UTF-8', 'UTF-8');
  $s = (string)preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $s);
  $s = trim((string)preg_replace('/\s+/u', ' ', $s));
  return trim(mb_substr($s, 0, HKS_PARTI_NO_MAX, 'UTF-8'));
}

// Taslağın kaynak tipi: 'beyan' | 'beyansiz' | '' (elle açılmış bildirim).
function hks_taslak_parti_kaynak_tipi(array $ortak): string {
  $k = $ortak['kaynak'] ?? null;
  $tip = is_array($k) ? (string)($k['tip'] ?? '') : '';
  return in_array($tip, ['beyan', 'beyansiz'], true) ? $tip : '';
}

// taslak_kaydet: istemciden gelen ortak.partiNo normalize edilir; kaynaklı taslakta
// kaynak.partiNo'ya ZORLANIR. Boşsa anahtar kaldırılır.
function hks_taslak_parti_uygula(array $ortak): array {
  $p = hks_taslak_parti_kaynak_tipi($ortak) !== ''
    ? hks_parti_no_normalize($ortak['kaynak']['partiNo'] ?? '')
    : hks_parti_no_normalize($ortak['partiNo'] ?? '');
  if ($p === '') unset($ortak['partiNo']);
  else $ortak['partiNo'] = $p;
  return $ortak;
}

// Taslağın geçerli parti no'su: ortak.partiNo, yoksa kaynak.partiNo, yoksa ''.
function hks_taslak_parti_no(array $ortak): string {
  $p = hks_parti_no_normalize($ortak['partiNo'] ?? '');
  if ($p === '' && is_array($ortak['kaynak'] ?? null)) $p = hks_parti_no_normalize($ortak['kaynak']['partiNo'] ?? '');
  return $p;
}

// Gönderim yurt dışı (ihracat) bildirimi mi? TEK karar yeri. Sıra: veri.yurtDisi
// (v526+ kayıt) → kopya.ortak.yurtIci (v305+ kayıt) → eski kayıt: hks_eski_tur_coz
// (bildirim_turu, NULL ise ulke_ad öneki; "Yurt içi →", Satın Alım, Üreticiden Sevk
// Alım, Sevk Etme = yurt içi; öneksiz Satış = ihracat).
function hks_fatura_yurtdisi_mi(array $row, array $veri): bool {
  if (array_key_exists('yurtDisi', $veri) && is_bool($veri['yurtDisi'])) return $veri['yurtDisi'];
  $kopya = $veri['kopya'] ?? null;
  if (is_array($kopya) && (int)($kopya['v'] ?? 0) === HKS_KOPYA_SURUM && is_array($kopya['ortak'] ?? null)) {
    return empty($kopya['ortak']['yurtIci']);
  }
  return !hks_eski_tur_coz($row)['yurtIci'];
}

// Sevk Etme bildirimi mi? Sevkte fatura KESİLMEZ → anahtar pasif, durum hep "kesilmedi" (v531).
// Karar bildirim_turu kolonuna (yoksa eski kayıt kuralına) dayanır: hks_eski_tur_coz()['sevk'].
function hks_fatura_sevk_mi(array $row, array $veri = []): bool {
  if (trim((string)($row['bildirim_turu'] ?? '')) === '' && is_array($veri['kopya']['ortak'] ?? null)
      && (int)($veri['kopya']['v'] ?? 0) === HKS_KOPYA_SURUM) {
    $o = $veri['kopya']['ortak'];   // kolon boşsa kopya (v305+) güvenilir bayrakları taşır
    return !empty($o['yurtIci']) && empty($o['fiyatGonder']) && empty($o['referanssiz']) && empty($o['uretSevk']);
  }
  return !empty(hks_eski_tur_coz($row)['sevk']);
}

// Fatura kesildi mi? Açık kayıt (veri.fatura.kesildi) varsa o; yoksa varsayılan.
function hks_fatura_kesildi_mi(array $row, array $veri): bool {
  if (hks_fatura_sevk_mi($row, $veri)) return false;   // Sevk Etme'de fatura kesilmez (v531)
  $f = $veri['fatura'] ?? null;
  if (is_array($f) && array_key_exists('kesildi', $f) && is_bool($f['kesildi'])) return $f['kesildi'];
  return hks_fatura_yurtdisi_mi($row, $veri);
}

// veri JSON'una fatura durumunu işler; diğer anahtarlar KORUNUR. Kullanıcı yalnız {id, ad}.
function hks_fatura_veri_isle(array $veri, bool $kesildi, $kullanici, string $zaman): array {
  $veri['fatura'] = ['kesildi' => $kesildi, 'zaman' => $zaman, 'kullanici' => hks_gonderim_gonderen($kullanici)];
  return $veri;
}
