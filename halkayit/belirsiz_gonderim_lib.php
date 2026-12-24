<?php
// =============================================================================
// HKS PANEL - BELİRSİZ GÖNDERİM (v417)
//
// SORUN: taslak_gonder'de hks_bildirim_kaydet() istisna fırlatırsa (zaman aşımı,
// ağ kopması; CURL 60 sn) HKS'in bildirimi ALIP ALMADIĞI BİLİNMEZ. Taslak geri
// konur ama kalıcı hiçbir iz kalmazdı; kullanıcı aynı taslağa tekrar "Gönder" derse
// MÜKERRER künye + rüsum oluşabilirdi.
//
// ÇÖZÜM (migration YOK): belirsiz kalan gönderim için hks_kv'de plaka+gün anahtarlı
// bir İŞARET tutulur. İşaretli plakanın tekrar gönderiminde, GERÇEK gönderimden
// ÖNCE HKS'e salt okunur sorulur (hks_toplu_kunye): Gönderilenler'de olmayan künye
// varsa gönderim 409 ile DURDURULUR; sorgu yapılamazsa da durdurulur (fail-closed).
// Bilinçli geçiş: kayıtlı işaret id'siyle birebir eşleşen açık onay + audit.
//
// BU DOSYA HİÇBİR YAZMA/GÖNDERİM YOLU DEĞİLDİR:
//   • HKS'e kendisi hiçbir şey göndermez (sorgu çağıran tarafından enjekte edilir),
//   • taslak / Gönderilenler tablolarına yazmaz; yalnız hks_kv_yaz / hks_kv_sil,
//   • çıktı basmaz, exit etmez (test doğrudan require eder).
// Gönderimin TEK yolu hks_bildirim_kaydet() olarak kalır, yeniden deneme YOKTUR.
//
// Anahtar-başına-kayıt: tek liste anahtarı REPLACE yarışında kayıp güncelleme yapardı.
// Anahtar (<= 60 karakter): bg_<firma md5[8]>_<taslak+plaka md5[12]>_<YYYYMMDD> (v699; eski kayıtlarda
// ikinci parça plaka|belge md5'idir, önek listesiyle okunmaya devam eder).
//
// v699 — İŞARET TASLAĞA AİTTİR: taslak durduğu sürece SÜRESİZ geçerlidir ve yalnız o taslak
// sonuçlanınca (başarılı gönderim · "Gönderildi say" · elle kapatma) silinir; Düzenle'de yeni
// taslağa taşınır. AYNI plakalı başka taslaklar da ek güvenlik olarak kontrol edilir, ama yalnız
// işaret gününü izleyen günün sonuna kadar. Taslak SİLİNİRSE işarete silinme günü yazılır ve süre
// o günden sayılır (silinip yeniden açılan taslak bu yolla yakalanır).
// İşarette TC / doğum tarihi / cep / şifre YOKTUR; hata metninden uzun rakam
// dizileri de temizlenir.
//
// Bağımlılıklar (api.php / db.php): hks_kv_oku, hks_kv_yaz, hks_kv_sil, hks_kv_onekli.
// Test bunların taklidini tanımlar. Dosya taslak_lib / tekrar_gonder_lib'i require ETMEZ.
// =============================================================================

const HKS_BELIRSIZ_ONEK = 'bg_';

// Plaka (norm) ya da — plaka yoksa — 'B' + belge no. Eşleşme kuralı Gönderilenler
// karşılaştırmasıyla aynıdır: plaka doluysa belge no'ya bakılmaz.
function hks_belirsiz_plaka_anahtari($plaka, $belgeNo): string {
  $p = preg_replace('/[^0-9A-Z]/', '', strtoupper(trim((string)$plaka)));
  if ($p !== '') return $p;
  $b = preg_replace('/[^0-9A-Z]/', '', strtoupper(trim((string)$belgeNo)));
  return $b === '' ? '' : 'B' . $b;
}

function hks_belirsiz_firma_onek($firmaId): string {
  return HKS_BELIRSIZ_ONEK . substr(md5((string)$firmaId), 0, 8) . '_';
}

function hks_belirsiz_anahtar($firmaId, $plaka, $belgeNo, string $gun, $taslakId = ''): string {
  $pk = hks_belirsiz_plaka_anahtari($plaka, $belgeNo);
  if ($pk === '') return '';
  if ((string)$taslakId !== '') $pk = 'taslak|' . $taslakId . '|' . $pk;   // plaka da girer: düzenlenip yeniden denenen taslağın eski plakası ezilmesin
  return hks_belirsiz_firma_onek($firmaId) . substr(md5($pk), 0, 12) . '_' . str_replace('-', '', $gun);
}

// Taslağı duran işaret süresiz geçerlidir ($canli = {taslakId: true}); taslağı olmayan işaret,
// silindiği (bilinmiyorsa işaretlendiği) günü izleyen günün sonuna kadar.
function hks_belirsiz_gecerli_mi($isaret, string $bugun, array $canli = []): bool {
  if (!is_array($isaret) || empty($isaret['gun']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$isaret['gun'])) return false;
  if (isset($canli[(string)($isaret['taslakId'] ?? '')])) return true;
  return hks_belirsiz_suresi_var($isaret, $bugun);
}

function hks_belirsiz_suresi_var(array $isaret, string $bugun): bool {
  return $bugun <= date('Y-m-d', strtotime((string)($isaret['silindi'] ?? $isaret['gun'] ?? '1970-01-01') . ' +1 day'));
}

// Firmanın duran taslakları {taslakId: true} (yalnız SELECT). $ek: gönderim için sahiplenilmiş
// (tablodan geçici silinmiş) taslağın id'si.
function hks_belirsiz_canli_taslaklar(PDO $db, string $tablo, $firmaId, string $ek = ''): array {
  $st = $db->prepare('SELECT id FROM ' . $tablo . ' WHERE firma_id = ?');
  $st->execute([(string)$firmaId]);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $out[(string)$id] = true;
  if ($ek !== '') $out[$ek] = true;
  return $out;
}

function hks_belirsiz_gun_oncesi(string $gun, int $n = 1): string {
  return date('Y-m-d', strtotime($gun . ' -' . $n . ' day'));
}

// Hata metninden kişisel veri olabilecek uzun rakam dizilerini temizler, kısaltır.
function hks_belirsiz_metin($s, int $uzunluk = 200): string {
  $s = is_scalar($s) ? (string)$s : '';
  if (function_exists('mb_scrub')) $s = mb_scrub($s, 'UTF-8');
  $s = preg_replace('/\d{9,}/', '***', $s);
  $s = preg_replace('/\s+/', ' ', $s);
  return function_exists('mb_substr') ? mb_substr($s, 0, $uzunluk, 'UTF-8') : substr($s, 0, $uzunluk);
}

// Makine kimliği / belge no / künye no: hks_belirsiz_metin'in uzun rakam maskesi UYGULANMAZ
// (taslak id'si 13, künye no 19 hanedir; maskelenirse eşleşmez). Yalnız güvenli karakterler kalır.
function hks_belirsiz_kimlik($s, int $uzunluk = 40): string {
  return mb_substr(preg_replace('/[^\p{L}\p{N}_.\/ \-]/u', '', is_scalar($s) ? mb_scrub((string)$s, 'UTF-8') : ''), 0, $uzunluk, 'UTF-8');
}

// "Kesin gönderilmedi" = isteğin HKS'e hiç ulaşamadığı bağlantı hataları
// (cURL 6 DNS, 7 bağlanamadı, 35 TLS el sıkışması, 60 sertifika). Başka HER ŞEY
// (28 zaman aşımı, 52/56 yanıt kesildi, HTTP 5xx, bilinmeyen) BELİRSİZ sayılır.
function hks_belirsiz_kesin_gitmedi($e): bool {
  if (!($e instanceof Throwable)) return false;
  $no = isset($e->errno) ? (int)$e->errno : 0;
  return in_array($no, [6, 7, 35, 60], true);
}

// İşareti yazar. Aynı anahtar varsa ilk id/zaman KORUNUR (tekrarlayan belirsizlik
// yeni işaret açmaz). Döner: kayıt ya da plaka/belge yoksa null.
function hks_belirsiz_isaretle($firmaId, $taslakId, $plaka, $belgeNo, $toplamKg, $hata,
                               string $neden = 'istisna', ?string $gun = null, ?string $simdi = null, array $gonderen = []): ?array {
  $gun = $gun ?: date('Y-m-d');
  $anahtar = hks_belirsiz_anahtar($firmaId, $plaka, $belgeNo, $gun, $taslakId);
  if ($anahtar === '') return null;
  $onceki = hks_kv_oku($anahtar, null);
  $kayit = [
    'id' => (is_array($onceki) && !empty($onceki['id'])) ? (string)$onceki['id'] : 'bg' . bin2hex(random_bytes(6)),
    'anahtar' => $anahtar,
    'pk' => hks_belirsiz_plaka_anahtari($plaka, $belgeNo),
    'taslakId' => hks_belirsiz_kimlik($taslakId),
    'plaka' => hks_belirsiz_metin($plaka, 20),
    'belgeNo' => hks_belirsiz_kimlik($belgeNo, 60),
    'gun' => $gun,
    'zaman' => (is_array($onceki) && !empty($onceki['zaman'])) ? (string)$onceki['zaman'] : ($simdi ?: date('Y-m-d H:i:s')),
    'kg' => round((float)$toplamKg, 3),
    'neden' => hks_belirsiz_metin($neden, 20),
    'hata' => hks_belirsiz_metin($hata, 200),
    'gonderen' => ['id' => (int)($gonderen['id'] ?? 0), 'ad' => hks_belirsiz_metin($gonderen['ad'] ?? '', 150)],
  ];
  hks_kv_yaz($anahtar, $kayit);
  return $kayit;
}

// Taslak satırından ($t: id, veri JSON) işaret kurar (api.php catch + shutdown yolu).
function hks_belirsiz_isaretle_taslaktan(array $t, string $neden, $hata, ?string $gun = null, array $gonderen = []): ?array {
  $veri = json_decode((string)($t['veri'] ?? ''), true);
  $ortak = is_array($veri['ortak'] ?? null) ? $veri['ortak'] : [];
  $kg = 0.0;
  foreach ((array)($veri['satirlar'] ?? []) as $s) $kg += (float)($s['miktar'] ?? 0);
  if ($kg <= 0) $kg = (float)($ortak['planKg'] ?? 0);
  return hks_belirsiz_isaretle($t['firma_id'] ?? '', $t['id'] ?? '', $ortak['plaka'] ?? '', $ortak['belgeNo'] ?? '',
    $kg, $hata, $neden, $gun, null, $gonderen);
}

// Firmanın tüm geçerli işaretleri (SALT OKUNUR — süresi dolanları yalnız atlar).
function hks_belirsiz_liste_firma($firmaId, string $bugun, array $canli = []): array {
  $out = [];
  foreach (hks_kv_onekli(hks_belirsiz_firma_onek($firmaId)) as $k) {
    if (hks_belirsiz_gecerli_mi($k, $bugun, $canli)) $out[] = $k;
  }
  return $out;
}

// İşaret bu taslağın KENDİSİNE mi ait? Kendi taslakId'si ya da taslağı SİLİNMİŞ aynı plakalı işaret.
// Satırın tabloda görünmemesi yetmez: gönderim sürerken taslak geçici olarak tablodan çıkar.
// v699 öncesi işaretlerde taslakId maskeliydi ('t***'): sahibi bilinemez, eskisi gibi plakaya bakılır.
function hks_belirsiz_kendi_mi(array $isaret, string $taslakId): bool {
  $sahip = (string)($isaret['taslakId'] ?? '');
  return $sahip === $taslakId || !empty($isaret['silindi']) || strpos($sahip, '*') !== false;
}

// Taslak silindi → işaretlerine silinme günü yazılır (süre bu günden işler).
function hks_belirsiz_taslak_silindi($firmaId, string $taslakId, string $bugun): void {
  if ($taslakId === '') return;
  foreach (hks_kv_onekli(hks_belirsiz_firma_onek($firmaId)) as $anahtar => $k) {
    if (is_array($k) && (string)($k['taslakId'] ?? '') === $taslakId) hks_kv_yaz((string)$anahtar, ['silindi' => $bugun] + $k);
  }
}

// Bu taslağın gönderiminde bakılacak işaretler: önce kendi işaretleri (plaka sonradan değişse de,
// süresiz), sonra aynı plaka/belgenin süresi dolmamış diğer işaretleri. 'kendi' bayrağı eklenir.
function hks_belirsiz_taslak_isaretleri(array $liste, string $taslakId, $plaka, $belgeNo, string $bugun, array $canli): array {
  $pk = hks_belirsiz_plaka_anahtari($plaka, $belgeNo);
  $kendi = []; $diger = [];
  foreach ($liste as $m) {
    if ((string)($m['taslakId'] ?? '') === $taslakId) { $kendi[] = $m + ['kendi' => true]; continue; }
    if ($pk === '' || ($m['pk'] ?? '') !== $pk || !hks_belirsiz_suresi_var($m, $bugun)) continue;
    $k = hks_belirsiz_kendi_mi($m, $taslakId);
    if ($k) $kendi[] = $m + ['kendi' => true]; else $diger[] = $m + ['kendi' => false];
  }
  $yeni = fn($a, $b) => strcmp((string)$b['zaman'], (string)$a['zaman']);
  usort($kendi, $yeni); usort($diger, $yeni);
  return array_merge($kendi, $diger);
}

// Kartta gösterilecek özet (kişisel/ayrıntılı alan yok).
function hks_belirsiz_ozet(array $m): array {
  return ['isaretId' => (string)($m['id'] ?? ''), 'gun' => (string)($m['gun'] ?? ''),
          'zaman' => (string)($m['zaman'] ?? ''), 'neden' => (string)($m['neden'] ?? ''),
          'kendi' => !empty($m['kendi'])];
}

// Kart için: taslağın işaretlerinden ilkinin (varsa kendi, en yeni) özeti.
function hks_belirsiz_taslak_icin(array $liste, string $taslakId, $plaka, $belgeNo, string $bugun, array $canli): ?array {
  $m = hks_belirsiz_taslak_isaretleri($liste, $taslakId, $plaka, $belgeNo, $bugun, $canli);
  return $m ? hks_belirsiz_ozet($m[0]) : null;
}

// Id ile işaret bul (firma listesinden). Eşleşme birebirdir.
function hks_belirsiz_id_ile(array $liste, string $id): ?array {
  if ($id === '') return null;
  foreach ($liste as $m) if ((string)($m['id'] ?? '') === $id) return $m;
  return null;
}

function hks_belirsiz_onay_gecerli(array $isaretler, $onayId): bool {
  $o = trim((string)$onayId);
  if ($o === '') return false;
  foreach ($isaretler as $m) if ((string)($m['id'] ?? '') === $o) return true;
  return false;
}

function hks_belirsiz_temizle_anahtar(string $anahtar): void {
  if ($anahtar === '') return;
  try { hks_kv_sil($anahtar); } catch (Throwable $e) { error_log('[hks_belirsiz] temizlenemedi ' . get_class($e)); }
}

// Taslak sonuçlandı: yalnız KENDİ işaretlerini siler; aynı plakalı başka DURAN taslağın işareti kalır.
function hks_belirsiz_temizle_taslak(array $taslakIsaretleri): int {
  $n = 0;
  foreach ($taslakIsaretleri as $m) {
    if (empty($m['kendi'])) continue;
    hks_belirsiz_temizle_anahtar((string)($m['anahtar'] ?? '')); $n++;
  }
  return $n;
}

// Düzenle: taslak yeni id ile yazıldı → işaretleri yeni taslağa geçer (id/gün/zaman/plaka korunur:
// HKS'e ESKİ plakayla sorulmalı). Önce yeni yazılır, sonra eski silinir.
function hks_belirsiz_tasi($firmaId, string $eskiId, string $yeniId): int {
  if ($eskiId === '' || $yeniId === '' || $eskiId === $yeniId) return 0;
  $n = 0;
  foreach (hks_kv_onekli(hks_belirsiz_firma_onek($firmaId)) as $anahtar => $k) {
    if (!is_array($k) || (string)($k['taslakId'] ?? '') !== $eskiId) continue;
    $yeni = hks_belirsiz_anahtar($firmaId, $k['plaka'] ?? '', $k['belgeNo'] ?? '', (string)($k['gun'] ?? ''), $yeniId);
    if ($yeni === '') continue;
    hks_kv_yaz($yeni, ['taslakId' => $yeniId, 'anahtar' => $yeni] + $k);
    if ($yeni !== (string)$anahtar) hks_kv_sil((string)$anahtar);
    $n++;
  }
  return $n;
}

// Yetim işaretleri siler: taslağı silinmişse 7 gün sonra; silindiği kayıtlı değilse 60 gün sonra
// (o an gönderilen, tabloda geçici görünmeyen taslağın işareti yanlışlıkla silinmesin).
function hks_belirsiz_temizle_eskiler($firmaId, string $bugun, array $canli = []): int {
  $n = 0;
  foreach (hks_kv_onekli(hks_belirsiz_firma_onek($firmaId)) as $anahtar => $k) {
    if (hks_belirsiz_gecerli_mi($k, $bugun, $canli)) continue;
    if (is_array($k) && (string)($k['silindi'] ?? $k['gun'] ?? '') > hks_belirsiz_gun_oncesi($bugun, empty($k['silindi']) ? 60 : 7)) continue;
    hks_belirsiz_temizle_anahtar((string)$anahtar); $n++;
  }
  return $n;
}

function hks_belirsiz_kunye_no_norm($n): string {
  return ltrim(preg_replace('/\D/', '', (string)$n), '0');
}

// Gönderilenler'de bu firmanın $gun (…$sonGun) günlerinde kayıtlı künye numaraları (SADECE SELECT).
// Plakaya bakılmaz: belirsiz denemeden SONRA kaydedilen bir künye zaten kayıtlıdır;
// ne kadar çok künye "bilinen" sayılırsa yanlış pozitif o kadar azalır, gerçek bir
// mükerrer ise (kayıtta olmayan künye) yine yakalanır.
function hks_belirsiz_bilinen_kunyeler(PDO $db, string $tablo, string $firmaId, string $firmaAd, string $gun, ?string $sonGun = null): array {
  $bas = $gun . ' 00:00:00';
  $son = date('Y-m-d', strtotime(($sonGun ?? $gun) . ' +1 day')) . ' 00:00:00';
  $st = $db->prepare('SELECT veri FROM ' . $tablo . '
    WHERE (firma_id = ? OR (COALESCE(firma_id, \'\') = \'\' AND firma_ad = ?))
      AND zaman >= ? AND zaman < ?');
  $st->execute([$firmaId, $firmaAd, $bas, $son]);
  $set = [];
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ham) {
    $v = json_decode((string)$ham, true);
    if (!is_array($v)) continue;
    foreach ((array)($v['yeniKunyeler'] ?? []) as $k) {
      $n = hks_belirsiz_kunye_no_norm($k);
      if ($n !== '') $set[$n] = true;
    }
    foreach ((array)($v['sonuclar'] ?? []) as $s) {
      $n = hks_belirsiz_kunye_no_norm(is_array($s) ? ($s['yeniKunyeNo'] ?? '') : '');
      if ($n !== '') $set[$n] = true;
    }
  }
  return array_map('strval', array_keys($set));
}

// Bilinmeyenleri ayıklar (saf). $hksKunyeler: hks_toplu_kunye satırları.
function hks_belirsiz_fazla_kunyeler(array $hksKunyeler, array $bilinenNolari): array {
  $bil = [];
  foreach ($bilinenNolari as $n) { $x = hks_belirsiz_kunye_no_norm($n); if ($x !== '') $bil[$x] = true; }
  $out = []; $gorulen = [];
  foreach ($hksKunyeler as $r) {
    if (!is_array($r)) continue;
    $n = hks_belirsiz_kunye_no_norm($r['kunyeNo'] ?? '');
    if ($n === '' || isset($bil[$n]) || isset($gorulen[$n])) continue;
    $gorulen[$n] = true;
    $out[] = [
      'kunyeNo' => hks_belirsiz_kimlik($r['kunyeNo'] ?? '', 30),
      'urun' => hks_belirsiz_metin($r['urun'] ?? '', 60),
      'miktar' => (float)($r['miktar'] ?? 0),
      'birim' => hks_belirsiz_metin($r['birim'] ?? 'Kg', 10),
      'tarih' => hks_belirsiz_metin($r['tarih'] ?? '', 10),
      'bildirimci' => hks_belirsiz_metin($r['bildirimci'] ?? '', 60),
      'rusum' => isset($r['rusum']) ? (float)$r['rusum'] : null,   // null = HKS'ten okunamadı
      'benim' => isset($r['benim']) ? (bool)$r['benim'] : null,    // firmanın kendi bildirimi mi (null = bilinmiyor)
    ];
  }
  return $out;
}

// İşaretlerin HKS'te sorulacağı [gün, plaka, belgeNo] üçlüleri: her işaretin KENDİ plakası (yoksa
// belge no'su), işaret günü + ertesi gün (gece yarısı geçişi; gelecekteki gün sorulmaz).
function hks_belirsiz_sorgu_listesi(array $isaretler, string $bugun): array {
  $out = [];
  foreach ($isaretler as $m) {
    $plaka = trim((string)($m['plaka'] ?? ''));
    $belge = $plaka !== '' ? '' : trim((string)($m['belgeNo'] ?? ''));
    $gun = (string)($m['gun'] ?? '');
    if ($gun === '' || ($plaka === '' && $belge === '')) continue;
    foreach ([$gun, date('Y-m-d', strtotime($gun . ' +1 day'))] as $x) {
      if ($x > $bugun) continue;
      $out[$x . '|' . hks_belirsiz_plaka_anahtari($plaka, $belge)] = [$x, $plaka, $belge];
    }
  }
  ksort($out);
  return array_values($out);
}

// HKS'e SALT OKUNUR sorar. $hksSorgu(gun, plaka, belgeNo) → künye satırları ya da
// ['satirlar' => [...], 'eksik' => bool] (eksik = ikinci kaynak okunamadı). api.php'de
// hks_belirsiz_hks_sorgula'yı sarar; test ağsız enjekte eder.
// Döner: ['durum' => temiz | kunye_var | kontrol_edilemedi, 'bulunan', 'hata', 'gunler', 'eksik'].
// İstisna → kontrol_edilemedi (FAIL-CLOSED). Künye görünmedi ama kaynaklardan biri eksikse de
// kontrol_edilemedi: boş sonuç "gitmedi" sayılmaz.
function hks_belirsiz_kontrol(array $isaretler, callable $hksSorgu, array $bilinenNolari, string $bugun): array {
  $sorgular = hks_belirsiz_sorgu_listesi($isaretler, $bugun);
  $gunler = array_values(array_unique(array_column($sorgular, 0)));
  $hepsi = []; $eksik = false;
  foreach ($sorgular as [$gun, $plaka, $belge]) {
    try {
      $y = $hksSorgu($gun, $plaka, $belge);
    } catch (Throwable $e) {
      return ['durum' => 'kontrol_edilemedi', 'bulunan' => [], 'gunler' => $gunler, 'eksik' => true,
              'hata' => hks_belirsiz_metin($e->getMessage(), 200)];
    }
    $y = (array)$y;
    if (array_key_exists('satirlar', $y)) { $eksik = $eksik || !empty($y['eksik']); $y = (array)$y['satirlar']; }
    foreach ($y as $r) $hepsi[] = $r;
  }
  $fazla = hks_belirsiz_fazla_kunyeler($hepsi, $bilinenNolari);
  if (!$fazla && $eksik) {
    return ['durum' => 'kontrol_edilemedi', 'bulunan' => [], 'gunler' => $gunler, 'eksik' => true,
            'hata' => 'Yaptığınız bildirimler listesi HKS\'ten alınamadı.'];
  }
  return ['durum' => $fazla ? 'kunye_var' : 'temiz', 'bulunan' => $fazla, 'hata' => '', 'gunler' => $gunler, 'eksik' => $eksik];
}

// Audit (bilinçli geçiş / elle kapatma). Kişisel veri YOK: yalnız işaret id'si, sayı,
// plakanın SON 3 karakteri. Throwable yutulur — HKS akışını kesmez.
function hks_belirsiz_audit(string $action, string $firmaId, array $isaretler, array $ek = []): void {
  try {
    if (!function_exists('audit_log_event')) return;
    $m = $isaretler[0] ?? [];
    $p = (string)($m['plaka'] ?? '');
    $payload = [
      'isaret_id' => hks_belirsiz_kimlik($m['id'] ?? '', 30),
      'firma_id' => hks_belirsiz_kimlik($firmaId, 60),
      'plaka_son3' => substr(preg_replace('/[^0-9A-Z]/', '', strtoupper($p)), -3),
      'gun' => hks_belirsiz_metin($m['gun'] ?? '', 10),
    ];
    foreach (['bulunan_sayisi', 'kontrol', 'sonuc'] as $k) {
      if (isset($ek[$k])) $payload[$k] = is_int($ek[$k]) ? $ek[$k] : hks_belirsiz_metin($ek[$k], 30);
    }
    audit_log_event($action, 'hks_belirsiz', null, null, $payload);
  } catch (Throwable $e) {
    error_log('[hks_belirsiz] audit ' . get_class($e));
  }
}
