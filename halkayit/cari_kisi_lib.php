<?php
// =============================================================================
// HAL KAYIT — "KİŞİ SEÇ" = CARİ LİSTE (v621) KÜTÜPHANESİ (include-only; .htaccess'te kapalı)
// =============================================================================
// Bildirim ekranındaki Alıcı / Satıcı Seç penceresi karşı tarafı artık Kişi Havuzu'ndan
// değil doğrudan CARİ KARTLARDAN listeler (tek kaynak; tek seferlik aktarım ekranı kalktı).
//   · Kaynak: cari_kartlar (aktif, tip <> personel — personel kişisel veridir, HKS karşı tarafı değildir).
//   · HKS kimliği kartın vergi_no / tckn alanından seçilir (hks_cari_kimlik); kimliği eksik ya da
//     geçersiz kart listeye GİRMEZ, yalnız sayılır (uygunsuz).
//   · Kişi Havuzu (hks_kisiler) HKS EK BİLGİ deposu olarak kalır: sıfat + müstahsil olmayan TC
//     kişinin doğum tarihi (+ cari telefonu yoksa cep). Gönderimde güncellenmeye devam eder
//     (hks_kisi_upsert); eski kisiler/kisi_kaydet/kisi_sil uçları yerinde.
//   · Yeni kart / düzenleme YALNIZ cari_kart_kaydet() ile (cari çekirdeği; tekillik + audit orada).
//     Düzenlemede kartın TÜM mevcut alanları korunur (cari_kart_kaydet eksik alanı NULL yapar);
//     yalnız ünvan, telefon, doğum tarihi (müstahsil) değişir. Kimlik buradan DEĞİŞMEZ.
//   · Cari + havuz yazımı tek transaction (cari_tx).
// Kapı TEK fonksiyon: hks_cari_kisi_izin() — Roller içerik anahtarı (ui.hks.cari_ekle /
// ui.hks.cari_duzenle; yöneticiye açık, diğer rollerde VARSAYILAN KAPALI) VEYA Cari modülünün
// kendi izni (Hızlı Kart Ekle / Cari › Düzenle). api.php ayrıca Hal Bildirimi Ekle/Düzenle ister.
// Çıktı basmaz / exit etmez — test doğrudan require eder (scripts/hks_cari_kisi_smoke.php).
// =============================================================================
declare(strict_types=1);

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

require_once __DIR__ . '/kisi_havuzu_lib.php';   // havuz tablo adları, cep/doğum/sıfat normalize, sıfat kataloğu, TC maskeleme
// Çift yükleme koruması: aynı dosya başka yoldan (test harness'i / sayfa) yüklenmiş olabilir.
if (!function_exists('cari_hazir')) require_once __DIR__ . '/../config/cari_core.php';   // + cari_ek_sema.php
if (!function_exists('hizli_kart_izin')) require_once __DIR__ . '/../config/hizli_kart.php';

// Pencerede en çok bu kadar cari kart döner; arama/süzgeç istemcide yapılır.
const HKS_CARI_LISTE_LIMIT = 5000;

/** Cari tabloları + v611 ek şeması (tip tanımları, tckn, doğum tarihi, hızlı bayrağı) kurulu mu? */
function hks_cari_hazir(PDO $pdo): bool {
  return cari_hazir($pdo) && cari_ek_hazir($pdo);
}

/**
 * Kartın HKS kimliği. VKN: vergi_no 10 hane + GİB algoritması, yurt dışı standart VKN (2222222222) HARİÇ.
 * TC: tckn 11 hane + algoritma; yoksa eski veride vergi_no'ya yazılmış 11 haneli TC (alan 'vergi_no').
 * Öncelik: müstahsil → TC, sonra VKN; diğer tipler → VKN, sonra TC. Uygun değilse null.
 * @return array{no:string,tur:string,alan:string}|null
 */
function hks_cari_kimlik(array $kart): ?array {
  $vn = (string)preg_replace('/\s+/', '', (string)($kart['vergi_no'] ?? ''));
  $tc = (string)preg_replace('/\s+/', '', (string)($kart['tckn'] ?? ''));
  $vkn = (preg_match('/^\d{10}$/', $vn) && $vn !== CARI_YURTDISI_VKN && cari_vkn_gecerli($vn))
    ? ['no' => $vn, 'tur' => 'vkn', 'alan' => 'vergi_no'] : null;
  $tcA = null;
  if (preg_match('/^\d{11}$/', $tc) && cari_tckn_gecerli($tc)) $tcA = ['no' => $tc, 'tur' => 'tc', 'alan' => 'tckn'];
  elseif (preg_match('/^\d{11}$/', $vn) && cari_tckn_gecerli($vn)) $tcA = ['no' => $vn, 'tur' => 'tc', 'alan' => 'vergi_no'];
  return (string)($kart['tip'] ?? '') === 'mustahsil' ? ($tcA ?? $vkn) : ($vkn ?? $tcA);
}

/**
 * Kişi Havuzu ek bilgileri: tc → ['cep','dogum','sifat_id']. Tablo / kolon yoksa sessizce boş (ya da sıfatsız).
 * $tc verilirse yalnız o kişi okunur.
 * @return array<string,array{cep:string,dogum:string,sifat_id:?int}>
 */
function hks_cari_havuz_oku(PDO $pdo, ?string $tc = null): array {
  $t = hks_kisi_tablo();
  $nerede = $tc !== null ? ' WHERE tc = ?' : '';
  $st = null;
  foreach (['tc, cep, dogum, sifat_id', 'tc, cep, dogum'] as $kolon) {   // v282 tablosunda sifat_id yoksa sıfatsız oku
    try { $st = $pdo->prepare("SELECT $kolon FROM $t$nerede"); $st->execute($tc !== null ? [$tc] : []); break; }
    catch (PDOException $e) { $st = null; }
  }
  if ($st === null) return [];
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $out[(string)$r['tc']] = [
      'cep'      => (string)($r['cep'] ?? ''),
      'dogum'    => ($d = (string)($r['dogum'] ?? '')) !== '' ? substr($d, 0, 10) : '',
      'sifat_id' => isset($r['sifat_id']) && (int)$r['sifat_id'] > 0 ? (int)$r['sifat_id'] : null,
    ];
  }
  return $out;
}

/**
 * Cari kart → pencere satırı (JSON sözleşmesi). Uygun değilse null.
 * @param array<string,array> $havuz hks_cari_havuz_oku() çıktısı
 * @param array<string,string> $tipAd cari_tipler($pdo, true)
 */
function hks_cari_kisi_satir(array $kart, array $havuz, array $tipAd): ?array {
  $kim = hks_cari_kimlik($kart);
  if ($kim === null) return null;
  $h = $havuz[$kim['no']] ?? null;
  $tel = hks_cep_normalize($kart['telefon'] ?? '');   // v625: 0'sız 10 hane
  $cep = hks_cep_gecerli($tel) ? $tel : hks_cep_normalize($h['cep'] ?? '');
  $dogum = '';
  if ($kim['tur'] === 'tc') {
    $cd = (string)($kart['dogum_tarihi'] ?? '');
    $dogum = $cd !== '' ? substr($cd, 0, 10) : (string)($h['dogum'] ?? '');
  }
  $tip = (string)($kart['tip'] ?? '');
  return [
    'id'      => (int)$kart['id'],
    'kod'     => (string)($kart['kod'] ?? ''),
    'ad'      => (string)($kart['unvan'] ?? ''),
    'tc'      => $kim['no'],
    'tip'     => $tip,
    'tipAd'   => (string)($tipAd[$tip] ?? $tip),
    'cep'     => $cep,
    'dogum'   => $dogum,
    'sifatId' => $h['sifat_id'] ?? null,
    'hizli'   => cari_kart_vurgu_eksik($kart) !== [],   // v631: «eksik bilgili» = Cari Kartları'ndaki sarı kuralın aynısı
  ];
}

const HKS_CARI_KOLONLAR = 'id, kod, unvan, tip, vergi_no, tckn, telefon, dogum_tarihi, hizli, aktif';

/**
 * Pencere listesi: aktif, personel olmayan ve HKS kimliği geçerli cari kartlar (en çok HKS_CARI_LISTE_LIMIT).
 * @return array{kisiler:list<array>,uygunsuz:int}
 */
function hks_cari_kisi_liste(PDO $pdo): array {
  $havuz = hks_cari_havuz_oku($pdo);
  $tipAd = cari_tipler($pdo, true);
  $st = $pdo->query('SELECT ' . HKS_CARI_KOLONLAR . " FROM cari_kartlar WHERE aktif = 1 AND (tip IS NULL OR tip <> 'personel') ORDER BY unvan, id");
  $kisiler = []; $uygunsuz = 0;
  while (($k = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
    $s = hks_cari_kisi_satir($k, $havuz, $tipAd);
    if ($s === null) { $uygunsuz++; continue; }
    if (count($kisiler) < HKS_CARI_LISTE_LIMIT) $kisiler[] = $s;
  }
  return ['kisiler' => $kisiler, 'uygunsuz' => $uygunsuz];
}

/**
 * TC/VKN ile cari kart bul (personel ve yurt dışı 2222222222 hariç; aktif kart öncelikli).
 * $pasifDahil = true ise pasif kart da döner (aktif=false bayrağıyla; uyarı/gösterim için).
 * @return array{id:int,kod:string,ad:string,aktif:bool}|null
 */
function hks_cari_tc_bul(PDO $pdo, string $tc, bool $pasifDahil = false): ?array {
  $no = hks_tc_normalize($tc);
  if (($n = strlen($no)) !== 10 && $n !== 11) return null;
  if ($no === CARI_YURTDISI_VKN) return null;
  if (!hks_cari_hazir($pdo)) return null;
  $aktifKosul = $pasifDahil ? '' : ' AND aktif = 1';
  if ($n === 10) {
    $st = $pdo->prepare("SELECT id, kod, unvan, aktif FROM cari_kartlar WHERE (tip IS NULL OR tip <> 'personel'){$aktifKosul} AND vergi_no = ? ORDER BY aktif DESC, id ASC LIMIT 1");
    $st->execute([$no]);
  } else {
    $st = $pdo->prepare("SELECT id, kod, unvan, aktif FROM cari_kartlar WHERE (tip IS NULL OR tip <> 'personel'){$aktifKosul} AND (tckn = ? OR vergi_no = ?) ORDER BY aktif DESC, id ASC LIMIT 1");
    $st->execute([$no, $no]);
  }
  $r = $st->fetch(PDO::FETCH_ASSOC);
  if (!$r) return null;
  return [
    'id'    => (int)$r['id'],
    'kod'   => (string)($r['kod'] ?? ''),
    'ad'    => trim((string)preg_replace('/\s+/u', ' ', (string)($r['unvan'] ?? ''))),
    'aktif' => (int)($r['aktif'] ?? 0) === 1,
  ];
}

/**
 * Yurt içi bildirim taslağında karşı tarafın Caride kayıtlı ve ünvanlı olmasını zorunlu kılar (v638).
 * Yurt dışı, eksik (tamamlanacak) taslak veya Cari şeması kurulu olmayan ortamda engel koymaz.
 * TC/VKN boş ya da biçimi geçersizse dokunmaz (asıl biçim hatası hks_bildirim_dogrula'dan dönsün).
 * @return array{ok:bool,kod?:int,hata?:string,cari?:array{id:int,kod:string,ad:string,aktif:bool}|null}
 */
function hks_cari_karsi_taraf_kontrol(PDO $pdo, array $ortak): array {
  if (empty($ortak['yurtIci']) || !empty($ortak['tamamlanacak'])) return ['ok' => true, 'cari' => null];
  if (!hks_cari_hazir($pdo)) return ['ok' => true, 'cari' => null];
  $tc = hks_tc_normalize($ortak['ikinciTc'] ?? '');
  if (!hks_kisi_tc_gecerli($tc)) return ['ok' => true, 'cari' => null];   // biçim hatasını hks_bildirim_dogrula verir
  if ($tc === CARI_YURTDISI_VKN) {
    return ['ok' => false, 'kod' => 422, 'hata' => 'Yurt dışı standart vergi no (2222222222) yurt içi Hal Bildirimi karşı tarafı olamaz.'];
  }
  $cari = hks_cari_tc_bul($pdo, $tc, true);
  if ($cari === null) {
    return ['ok' => false, 'kod' => 422,
      'hata' => 'Bu TC/VKN (' . $tc . ') Cari listesinde kayıtlı değil. Yalnız TC/VKN ile bildirim yapılamaz — önce "Kişi Seç › Yeni Cari" ile cari kartı açın.'];
  }
  if (!$cari['aktif']) {
    $etiket = trim(($cari['kod'] !== '' ? $cari['kod'] . ' · ' : '') . $cari['ad']);
    return ['ok' => false, 'kod' => 422,
      'hata' => 'Bu TC/VKN pasif bir cari kartta kayıtlı (' . $etiket . ') — Cari Kartları\'ndan aktif etmeden bildirim yapılamaz.'];
  }
  if ($cari['ad'] === '') {
    return ['ok' => false, 'kod' => 422,
      'hata' => 'Bu TC/VKN için cari kartta ünvan/ad boş — Cari Kartları\'ndan ünvanı tamamlayın.'];
  }
  return ['ok' => true, 'cari' => $cari];
}

/** Yeni kart formunun tip seçenekleri: aktif cari tipleri, personel hariç. @return list<array{kod:string,ad:string}> */
function hks_cari_tip_secenekleri(PDO $pdo): array {
  $out = [];
  foreach (cari_tipler($pdo) as $kod => $ad) if ($kod !== 'personel') $out[] = ['kod' => (string)$kod, 'ad' => (string)$ad];
  return $out;
}

/**
 * TEK kapı. 'ekle' = Roller › Hal Bildirimi › "Kişi Seç: yeni cari kart aç" (ui.hks.cari_ekle) VEYA Hızlı Kart Ekle / Cari › Ekle.
 * 'duzenle' = ui.hks.cari_duzenle VEYA Cari › Düzenle. Yönetici her zaman (icerik_can). Bilinmeyen eylem false.
 */
function hks_cari_kisi_izin(string $eylem): bool {
  $ic = static fn(string $k): bool => function_exists('icerik_can') && icerik_can($k);
  return match ($eylem) {
    'ekle'    => $ic('hks.cari_ekle') || (function_exists('hizli_kart_izin') && hizli_kart_izin('cari', 'create')),
    'duzenle' => $ic('hks.cari_duzenle') || (function_exists('cari_can') && cari_can('edit')),
    default   => false,
  };
}

/** cari_kart_kaydet hata sonucu → HTTP kodu: kimlik/kod tekilliği 409, diğer doğrulama 422. */
function hks_cari_hata_kodu(array $s): int {
  $al = (array)($s['alanlar'] ?? []);
  foreach (['vergi_no', 'tckn', 'kod'] as $a) {
    if (isset($al[$a]) && (str_contains((string)$al[$a], 'kayıtlı') || str_contains((string)$al[$a], 'kullanılıyor'))) return 409;
  }
  return str_contains((string)($s['hata'] ?? ''), 'çakışma') ? 409 : 422;
}

/**
 * Havuza HKS ek bilgisi yaz (sıfat; $dogum !== null ise doğum). Satır yoksa ve yazılacak bilgi varsa INSERT
 * (kullanim_sayisi 0). Tablo yoksa sessizce atlar. Değişiklik yoksa yazmaz.
 * $sifatBosKoru = true (YENİ kart): boş sıfat mevcut havuz sıfatını SİLMEZ — yeni kart formu sıfatsız açılır,
 * havuzda kayıtlı kişinin bilgisi kaybolmasın (düzenlemede form sıfatla dolu açılır → form otoritedir).
 * @return array{id:int,islem:string,sifat_degisti:bool,dogum_degisti:bool}|null değişiklik yoksa null
 */
function hks_cari_havuz_yaz(PDO $pdo, string $tc, string $ad, string $cep, ?string $dogum, ?int $sifat, int $uid, bool $sifatBosKoru = false): ?array {
  $t = hks_kisi_tablo();
  try { $mevcut = hks_kisi_tc_ile($pdo, $tc); } catch (PDOException $e) { return null; }   // havuz tablosu yok
  $sifatVar = hks_kisi_sifat_kolonu_var($pdo);
  $simdi = date('Y-m-d H:i:s');
  if ($mevcut === null) {
    if (($sifat === null || !$sifatVar) && ($dogum === null || $dogum === '')) return null;   // saklanacak ek bilgi yok
    $kol = ['tc', 'ad', 'cep', 'dogum', 'kullanim_sayisi', 'son_kullanim', 'olusturma', 'guncelleme', 'olusturan_id'];
    $val = [$tc, mb_substr($ad, 0, 200, 'UTF-8'), $cep, ($dogum !== null && $dogum !== '') ? $dogum : null, 0, null, $simdi, null, $uid];
    if ($sifatVar) { $kol[] = 'sifat_id'; $val[] = $sifat; }
    $pdo->prepare("INSERT INTO $t (" . implode(', ', $kol) . ') VALUES (' . implode(', ', array_fill(0, count($kol), '?')) . ')')->execute($val);
    return ['id' => (int)$pdo->lastInsertId(), 'islem' => 'create', 'sifat_degisti' => $sifat !== null, 'dogum_degisti' => $dogum !== null && $dogum !== ''];
  }
  $set = []; $par = [];
  $eskiSifat = isset($mevcut['sifat_id']) && (int)$mevcut['sifat_id'] > 0 ? (int)$mevcut['sifat_id'] : null;
  $sifatDegisti = $sifatVar && $eskiSifat !== $sifat && !($sifatBosKoru && $sifat === null);
  if ($sifatDegisti) { $set[] = 'sifat_id = ?'; $par[] = $sifat; }
  $eskiDogum = ($d = (string)($mevcut['dogum'] ?? '')) !== '' ? substr($d, 0, 10) : '';
  $dogumDegisti = $dogum !== null && $eskiDogum !== $dogum;
  if ($dogumDegisti) { $set[] = 'dogum = ?'; $par[] = $dogum !== '' ? $dogum : null; }
  if (!$set) return null;
  $set[] = 'guncelleme = ?'; $par[] = $simdi; $par[] = (int)$mevcut['id'];
  $pdo->prepare("UPDATE $t SET " . implode(', ', $set) . ' WHERE id = ?')->execute($par);
  return ['id' => (int)$mevcut['id'], 'islem' => 'update', 'sifat_degisti' => $sifatDegisti, 'dogum_degisti' => $dogumDegisti];
}

/**
 * Pencereden yeni cari kart aç ya da kartı düzenle (+ havuza sıfat / doğum).
 * Girdi: id? (cari id; yok = yeni) · tc · ad · tip? (yalnız yeni) · cep · dogum (YYYY-MM-DD|'') · sifatId (int|null).
 * @return array{kod:int,kisi?:array,uyari?:?string,hata?:string}
 */
function hks_cari_kisi_kaydet(PDO $pdo, array $g, int $uid): array {
  if (!hks_cari_hazir($pdo)) {
    return ['kod' => 503, 'hata' => 'Cari şeması kurulu değil — yönetici: Şema Migrasyon › "Cari İşlemler" ve "Cari — Tipler · TCKN/Doğum tarihi · Hızlı ekleme" kartları.'];
  }
  $id = (int)($g['id'] ?? 0);
  $yeni = $id <= 0;
  if (!hks_cari_kisi_izin($yeni ? 'ekle' : 'duzenle')) {
    return ['kod' => 403, 'hata' => $yeni ? 'Cari kart açma yetkiniz yok.' : 'Cari kart düzenleme yetkiniz yok.'];
  }

  // ── Girdi (sunucu otoritedir) ──
  $tc = hks_tc_normalize($g['tc'] ?? '');
  $ad = trim((string)preg_replace('/\s+/u', ' ', (string)($g['ad'] ?? '')));
  if (mb_strlen($ad, 'UTF-8') < 2) return ['kod' => 422, 'hata' => 'Ad / Ünvan en az 2 karakter olmalı.'];
  if (mb_strlen($ad, 'UTF-8') > 200) return ['kod' => 422, 'hata' => 'Ad / Ünvan en çok 200 karakter olabilir.'];
  $cep = hks_kisi_cep_normalize($g['cep'] ?? '');
  if ($cep === null) return ['kod' => 400, 'hata' => 'Cep telefonu başında 0 olmadan 10 haneli olmalıdır (ya da boş bırakın).'];
  $dogum = hks_kisi_dogum_normalize($g['dogum'] ?? '');
  if ($dogum === null) return ['kod' => 400, 'hata' => 'Doğum tarihi geçersiz ya da ileri bir tarih.'];
  $sifat = hks_kisi_sifat_normalize($g['sifatId'] ?? null);
  if ($sifat === null) return ['kod' => 400, 'hata' => 'Sıfat geçersiz (pozitif tamsayı olmalı).'];
  $sifat = $sifat > 0 ? $sifat : null;   // formda boş sıfat = NULL (form otoritedir)
  if ($sifat !== null) {
    try { $kat = hks_kisi_sifat_katalogu($pdo); } catch (PDOException $e) { $kat = null; }
    if ($kat !== null && !in_array($sifat, $kat, true)) return ['kod' => 400, 'hata' => 'Sıfat katalogda yok — listeleri güncelleyip yeniden seçin.'];
  }

  if ($yeni) {
    if (strlen($tc) === 10) {
      if ($tc === CARI_YURTDISI_VKN) return ['kod' => 422, 'hata' => 'Yurt dışı standart vergi no (2222222222) Hal Bildirimi karşı tarafı olamaz.'];
      if (!cari_vkn_gecerli($tc)) return ['kod' => 422, 'hata' => 'Geçerli bir vergi kimlik numarası (VKN) girin.'];
      $alan = 'vergi_no';
    } elseif (strlen($tc) === 11) {
      if (!cari_tckn_gecerli($tc)) return ['kod' => 422, 'hata' => 'TC Kimlik No geçersiz (algoritma tutmuyor) — rakamları kontrol edin.'];
      $alan = 'tckn';
    } else {
      return ['kod' => 422, 'hata' => 'TC Kimlik No 11, Vergi No 10 haneli olmalıdır.'];
    }
    $aktifTip = cari_tipler($pdo);
    $tip = trim((string)($g['tip'] ?? ''));
    if ($tip === 'personel') return ['kod' => 422, 'hata' => 'Personel tipinde cari kart buradan açılamaz.'];
    if ($tip !== '' && !isset($aktifTip[$tip])) return ['kod' => 422, 'hata' => 'Geçersiz cari tipi.'];
    if ($tip === '') $tip = ($alan === 'tckn' && isset($aktifTip['mustahsil'])) ? 'mustahsil' : 'musteri';
    // Anlaşılır tekillik mesajı (eski veride TC vergi_no'da da durabilir); cari_kart_kaydet yine son savunmadır.
    foreach ($alan === 'tckn' ? ['tckn', 'vergi_no'] : ['vergi_no'] as $a) {
      if (($c = cari_kimlik_cakisma($pdo, $a, $tc)) !== null) {
        return ['kod' => 409, 'hata' => ($alan === 'tckn' ? 'Bu TCKN (' . cari_tckn_maske($tc) . ')' : 'Bu vergi no') . ' başka bir cari kartta kayıtlı: ' . $c['kod'] . ' · ' . $c['unvan'] . '.'];
      }
    }
    $gCari = ['kod' => '', 'unvan' => $ad, 'tip' => $tip, 'para_birimi' => 'TRY', 'aktif' => '1', 'telefon' => $cep, $alan => $tc];
    $tcKisi = $alan === 'tckn';
    // Havuzda bu kişinin ek bilgisi varsa (eski Kişi Havuzu kaydı) boş form onu SİLMEZ; müstahsil kartına doğum havuzdan gelir.
    $havuzOnce = hks_cari_havuz_oku($pdo, $tc)[$tc] ?? null;
    if ($tcKisi && $dogum === '' && $havuzOnce !== null) $dogum = (string)$havuzOnce['dogum'];
    if ($tcKisi && $tip === 'mustahsil') $gCari['dogum_tarihi'] = $dogum;
    $eksikVar = cari_kart_eksik_alanlar($gCari) !== [];
    $havuzDogum = ($tcKisi && $tip !== 'mustahsil' && $dogum !== '') ? $dogum : null;
  } else {
    $kart = cari_kart_oku($pdo, $id);
    if ($kart === null) return ['kod' => 404, 'hata' => 'Cari kart bulunamadı (silinmiş olabilir).'];
    $kim = hks_cari_kimlik($kart);
    if ((int)($kart['aktif'] ?? 0) !== 1 || (string)($kart['tip'] ?? '') === 'personel' || $kim === null) {
      return ['kod' => 409, 'hata' => 'Bu cari kart pasif ya da Hal Bildirimi\'ne uygun değil — Cari Kartları\'ndan düzenleyin.'];
    }
    if ($tc !== $kim['no']) return ['kod' => 422, 'hata' => 'Kimlik buradan değiştirilemez — Cari Kartları\'ndan düzenleyin.'];
    $once = hks_cari_kisi_satir($kart, hks_cari_havuz_oku($pdo, $kim['no']), []);
    // Kartın TÜM mevcut alanları korunur (cari_kart_kaydet eksik alanı NULL yapar); yalnız ünvan/telefon/doğum değişir.
    $gCari = [];
    foreach (array_merge(CARI_KART_ALANLAR, ['tckn', 'dogum_tarihi']) as $a) $gCari[$a] = $kart[$a] ?? null;
    $gCari = array_map(static fn($v) => $v === null ? '' : (string)$v, $gCari);
    if (trim((string)preg_replace('/\s+/u', ' ', (string)$kart['unvan'])) !== $ad) $gCari['unvan'] = $ad;
    if ($cep !== (string)($once['cep'] ?? '')) $gCari['telefon'] = $cep;   // aynıysa kayıtlı biçim (boşluklu vb.) korunur
    $mustahsil = (string)$kart['tip'] === 'mustahsil';
    $tcKisi = $kim['tur'] === 'tc';
    if ($tcKisi && $mustahsil) $gCari['dogum_tarihi'] = $dogum;
    $havuzDogum = ($tcKisi && !$mustahsil) ? $dogum : null;
    $eksikVar = false;
  }

  // ── Yazma: cari + havuz tek transaction ──
  $sonuc = cari_tx($pdo, static function () use ($pdo, $gCari, $uid, $yeni, $id, $eksikVar, $tc, $ad, $cep, $havuzDogum, $sifat): array {
    $s = cari_kart_kaydet($pdo, $gCari, $uid, $yeni ? null : $id, $eksikVar);
    if (empty($s['ok'])) return ['kod' => hks_cari_hata_kodu($s), 'hata' => (string)($s['hata'] ?? 'Cari kart kaydedilemedi.')];
    $h = hks_cari_havuz_yaz($pdo, $tc, $ad, $cep, $havuzDogum, $sifat, $uid, $yeni);
    if ($h !== null) {
      audit_log_event($h['islem'], 'hks_kisi', $h['id'], null,
        ['ad' => $ad, 'tc' => hks_kisi_tc_maskele($tc), 'sifat_degisti' => $h['sifat_degisti'], 'dogum_degisti' => $h['dogum_degisti']]);
    }
    $uyari = $s['uyari'] ?? (!empty($s['eksikler']) ? 'Eksik alanlar: ' . implode(', ', $s['eksikler']) : null);
    return ['kod' => 200, 'id' => (int)$s['id'], 'uyari' => $uyari];
  });
  if ($sonuc['kod'] !== 200) return $sonuc;

  $kart = cari_kart_oku($pdo, $sonuc['id']);
  $kisi = $kart !== null ? hks_cari_kisi_satir($kart, hks_cari_havuz_oku($pdo, $tc), cari_tipler($pdo, true)) : null;
  if ($kisi === null) return ['kod' => 409, 'hata' => 'Kart kaydedildi ama Hal Bildirimi\'ne uygun görünmüyor — Cari Kartları\'ndan kontrol edin.'];
  return ['kod' => 200, 'kisi' => $kisi, 'uyari' => $sonuc['uyari']];
}
