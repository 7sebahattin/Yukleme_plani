<?php
// =============================================================================
// HKS PANEL - "GÖNDERİLDİ SAY" (v699) — belirsiz kalan gönderimi HKS'ten doğrulayıp kapatma
//
// Bağlantı koptuğu için sonucu bilinmeyen gönderimin künyesi HKS'te bulunduğunda yetkili kişi
// taslağı "gönderildi" sayar: taslak kapanır, Gönderilenler kaydı HKS'teki künyelerle açılır,
// belirsiz işareti kalkar, beyan/beyansız bağı sonuçlanır.
//
// HKS'E BİLDİRİM GÖNDERMEZ — yalnız salt okunur sorgu. Karar her zaman insanındır; seçilen
// künyeler onay anında HKS'ten YENİDEN doğrulanır (istemcinin gönderdiği kg/ürün kullanılmaz).
//
// Mükerrer koruması: (1) taslak DELETE ile atomik sahiplenilir (taslak_gonder ile aynı kapı);
// (2) her künye için kv'ye `bgk_<firma+künye md5>` satırı INSERT edilir — birincil anahtar aynı
// künyenin iki kayda yazılmasını DB'de engeller; (3) Gönderilenler'de olan künye aday değildir.
// Üçü ve Gönderilenler INSERT'i TEK transaction'dadır.
//
// Yetki/CSRF kapısı api.php'dedir. Bağımlılıklar: belirsiz_gonderim_lib, tekrar_gonder_lib,
// taslak_lib (hks_tr_normalize) — çağıran yükler. Çıktı basmaz, exit etmez.
// =============================================================================

const HKS_BELIRSIZ_KUNYE_ONEK = 'bgk_';
const HKS_BELIRSIZ_KG_TOLERANS = 1.0;   // yuvarlama farkı; üstü "kilo tutmuyor" sayılır

// İki kaynaktan (salt okunur) günün künyeleri: toplu künye (plaka/belge) + firmanın yaptığı
// bildirimler (KunyeTuru 1 ve 2; plaka/belge ile süzülür, rüsumu taşır). İlk kaynak hata verirse
// FIRLATIR; ikincisi hata verirse 'eksik' döner. $toplu / $yaptigim testte enjekte edilir.
function hks_belirsiz_hks_sorgula($cfg, string $gun, string $plaka, string $belgeNo,
                                  ?callable $toplu = null, ?callable $yaptigim = null): array {
  $toplu = $toplu ?: fn($g, $p, $b) => hks_toplu_kunye($cfg, $g, $p, $b);
  $yaptigim = $yaptigim ?: function (string $g, int $tur) use ($cfg) {
    $bas = new DateTime($g . ' 00:00:00'); $bit = new DateTime($g . ' 23:59:59'); $simdi = new DateTime();
    return hks_yaptigim_penceresi($cfg, $bas, $bit > $simdi ? $simdi : $bit, $tur);
  };
  $out = [];
  foreach ((array)$toplu($gun, $plaka, $belgeNo) as $r) {
    $n = hks_belirsiz_kunye_no_norm($r['kunyeNo'] ?? '');
    if ($n !== '') $out[$n] = $r;
  }
  $eksik = false;
  $aranan = hks_belirsiz_plaka_anahtari($plaka, $belgeNo);
  foreach ([1, 2] as $tur) {
    try {
      foreach ((array)$yaptigim($gun, $tur) as $r) {
        $n = hks_belirsiz_kunye_no_norm($r['kunyeNo'] ?? '');
        if ($n === '') continue;
        $r['benim'] = true;
        if (isset($out[$n])) { $out[$n] = ['rusum' => $r['rusum'] ?? null, 'benim' => true] + $out[$n]; continue; }
        $pk = hks_belirsiz_plaka_anahtari($plaka !== '' ? ($r['plaka'] ?? '') : '', $plaka !== '' ? '' : ($r['belgeNo'] ?? ''));
        if ($pk !== '' && $pk === $aranan) $out[$n] = $r;
      }
    } catch (Throwable $e) {
      $eksik = true;
      error_log('[hks_belirsiz] yapılan bildirimler (tür ' . $tur . ') okunamadı: ' . get_class($e));
    }
  }
  // Plaka sorgusu o araca BAŞKALARININ yaptığı bildirimleri de getirebilir. Kendi listemiz eksiksiz
  // okunduysa orada olmayan künye bize ait görünmüyor (false); okunamadıysa bilinmiyor (null).
  foreach ($out as &$r) $r['benim'] = $r['benim'] ?? ($eksik ? null : false);
  unset($r);
  return ['satirlar' => array_values($out), 'eksik' => $eksik];
}

// Taslağın karşılaştırma özeti (kişisel veri yok).
function hks_belirsiz_taslak_ozeti(array $t): array {
  $veri = json_decode((string)($t['veri'] ?? ''), true);
  $o = is_array($veri['ortak'] ?? null) ? $veri['ortak'] : [];
  $kg = 0.0;
  foreach ((array)($veri['satirlar'] ?? []) as $s) $kg += (float)($s['miktar'] ?? 0);
  if ($kg <= 0) $kg = (float)($o['planKg'] ?? 0);
  return ['urun' => trim((string)($o['urunAd'] ?? '')), 'kg' => round($kg, 3),
          'plaka' => (string)($o['plaka'] ?? ''), 'belgeNo' => (string)($o['belgeNo'] ?? '')];
}

// Seçilen künyeler taslağa uyuyor mu? Dönüş: fark cümleleri (boş = uyuyor). Kg birimi olmayan
// künyede kilo karşılaştırılamaz → fark sayılır. İstemci aynası: app.html gsFarklar().
function hks_belirsiz_farklar(array $ozet, array $secilen): array {
  $f = [];
  $kg = 0.0; $birimFarkli = false; $urunFarkli = false; $yabanci = false;
  foreach ($secilen as $s) {
    $kg += (float)($s['miktar'] ?? 0);
    if (($s['benim'] ?? null) === false) $yabanci = true;
    if (hks_tr_normalize(trim((string)($s['birim'] ?? 'Kg'))) !== 'kg') $birimFarkli = true;
    if (hks_tr_normalize(trim((string)($s['urun'] ?? ''))) !== hks_tr_normalize($ozet['urun'])) $urunFarkli = true;
  }
  if ($yabanci) $f[] = 'Künyelerden biri bu firmanın yaptığı bildirimler arasında görünmüyor.';
  if ($urunFarkli) $f[] = 'Ürün taslaktakiyle aynı değil.';
  if ($birimFarkli) $f[] = 'Künyelerden birinin birimi kilogram değil.';
  elseif (abs($kg - (float)$ozet['kg']) > HKS_BELIRSIZ_KG_TOLERANS) $f[] = 'Kilo taslaktakiyle aynı değil.';
  return $f;
}

// Taslağın KENDİ işaretleri + HKS'teki aday künyeler. $hksSorgu: hks_belirsiz_kontrol sözleşmesi.
// Dönüş: ['hata','kod'] ya da ['isaretler','kontrol','ozet'].
function hks_belirsiz_adaylar(PDO $db, array $t, string $tTablo, string $gTablo, callable $hksSorgu, string $bugun): array {
  $ozet = hks_belirsiz_taslak_ozeti($t);
  $canli = hks_belirsiz_canli_taslaklar($db, $tTablo, $t['firma_id']);
  $isaretler = array_values(array_filter(hks_belirsiz_taslak_isaretleri(
    hks_belirsiz_liste_firma($t['firma_id'], $bugun, $canli), (string)$t['id'], $ozet['plaka'], $ozet['belgeNo'], $bugun, $canli),
    fn($m) => $m['kendi']));
  if (!$isaretler) return ['hata' => 'Bu taslakta sonucu belirsiz kalan bir gönderim yok. Listeyi yenileyin.', 'kod' => 409];
  $ilk = min(array_column($isaretler, 'gun'));
  $kontrol = hks_belirsiz_kontrol($isaretler, $hksSorgu,
    hks_belirsiz_bilinen_kunyeler($db, $gTablo, (string)$t['firma_id'], (string)$t['firma_ad'], $ilk, $bugun), $bugun);
  return ['isaretler' => $isaretler, 'kontrol' => $kontrol, 'ozet' => $ozet];
}

// Taslağı "gönderildi" sayar. $istenen: seçilen künye no'ları; $aciklama: fark varsa zorunlu.
// $turKodu: hks_bildirim_turu_kodu($ortak). Dönüş: ['hata','kod'] ya da
// ['id','kunyeler','kg','rusum'(null=bilinmiyor),'farklar','ortak','isaretler'].
function hks_belirsiz_gonderildi_say(PDO $db, array $t, array $tablolar, array $istenen, string $aciklama,
                                     callable $hksSorgu, array $onaylayan, string $turKodu, ?string $simdi = null): array {
  $simdi = $simdi ?: date('Y-m-d H:i:s');
  $bugun = substr($simdi, 0, 10);
  $ist = [];
  foreach ($istenen as $k) { $n = hks_belirsiz_kunye_no_norm(is_scalar($k) ? $k : ''); if ($n !== '') $ist[$n] = true; }
  if (!$ist) return ['hata' => 'En az bir künye seçin.', 'kod' => 400];

  $a = hks_belirsiz_adaylar($db, $t, $tablolar['taslaklar'], $tablolar['gonderilenler'], $hksSorgu, $bugun);
  if (!empty($a['hata'])) return $a;
  if ($a['kontrol']['durum'] === 'kontrol_edilemedi') {
    return ['hata' => 'HKS şu an doğrulanamadı (' . $a['kontrol']['hata'] . '). Hiçbir şey değişmedi; biraz sonra tekrar deneyin.', 'kod' => 409];
  }
  $secilen = [];
  foreach ($a['kontrol']['bulunan'] as $r) {
    $n = hks_belirsiz_kunye_no_norm($r['kunyeNo']);
    if (isset($ist[$n])) $secilen[$n] = $r;
  }
  if (count($secilen) !== count($ist)) {
    return ['hata' => 'Seçilen künyelerden biri HKS\'te artık bulunamadı ya da Gönderilenler\'e zaten yazılmış. Hiçbir şey değişmedi; künyeleri yeniden sorgulayın.', 'kod' => 409];
  }
  $farklar = hks_belirsiz_farklar($a['ozet'], $secilen);
  $aciklama = tr_buyuk(hks_belirsiz_metin(trim($aciklama), 300));
  if ($farklar && mb_strlen($aciklama, 'UTF-8') < 5) {
    return ['hata' => implode(' ', $farklar) . ' Devam etmek için açıklama yazın.', 'kod' => 422];
  }

  $veri = json_decode((string)$t['veri'], true) ?: [];
  $ortak = is_array($veri['ortak'] ?? null) ? $veri['ortak'] : [];
  // Denemenin zamanı: en eski işaret. Künyenin HKS günü başka ise (gece yarısı) kayıt o güne yazılır;
  // Yazdır HKS'e kaydın günüyle sorar.
  $deneme = end($a['isaretler']);
  $zaman = (string)$deneme['zaman'];
  $kg = 0.0; $rusum = 0.0; $rusumVar = true; $sonuclar = []; $kunyeler = [];
  foreach ($secilen as $r) {
    $kg += $r['miktar'];
    if ($r['rusum'] === null) $rusumVar = false; else $rusum += $r['rusum'];
    $kunyeler[] = $r['kunyeNo'];
    $sonuclar[] = ['yeniKunyeNo' => $r['kunyeNo'], 'miktar' => $r['miktar'], 'rusum' => $r['rusum'], 'hataKodu' => 0, 'mesaj' => ''];
  }
  $kunyeGun = (string)(reset($secilen)['tarih'] ?? '');
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $kunyeGun) && $kunyeGun !== substr($zaman, 0, 10)) $zaman = $kunyeGun . ' 00:00:00';
  $kg = round($kg, 3);
  // Rastgele ek: yalnız milisaniye, aynı anda kapatılan iki taslağa AYNI id'yi verip sahte "künye yazılmış" 409'u üretiyordu.
  $gid = 'g' . round(microtime(true) * 1000) . bin2hex(random_bytes(3));
  $kayit = [
    'yeniKunyeler' => $kunyeler, 'sonuclar' => $sonuclar, 'kopya' => hks_gonderim_kopyasi($veri),
    'gonderen' => (array)($deneme['gonderen'] ?? []), 'partiNo' => hks_taslak_parti_no($ortak), 'yurtDisi' => empty($ortak['yurtIci']),
    'belirsizOnay' => ['zaman' => $simdi, 'kullanici' => $onaylayan, 'denemeZamani' => (string)$deneme['zaman'],
      'taslakId' => (string)$t['id'], 'taslakKg' => $a['ozet']['kg'], 'hksKg' => $kg, 'farklar' => $farklar,
      'aciklama' => $aciklama, 'rusumBilinmiyor' => !$rusumVar],
  ];

  $db->beginTransaction();
  try {
    // `veri` eşitliği: sorgu sürerken değişen taslak kapatılmasın.
    $d = $db->prepare('DELETE FROM ' . $tablolar['taslaklar'] . ' WHERE id = ? AND firma_id = ? AND veri = ?');
    $d->execute([$t['id'], $t['firma_id'], $t['veri']]);
    if ($d->rowCount() !== 1) {
      $db->rollBack();
      return ['hata' => 'Bu taslak şu anda gönderiliyor, değiştirilmiş ya da zaten kapatılmış. Hiçbir şey değişmedi; listeyi yenileyin.', 'kod' => 409];
    }
    $kv = $db->prepare('INSERT INTO ' . $tablolar['kv'] . ' (anahtar, deger) VALUES (?, ?)');
    foreach (array_keys($secilen) as $n) {
      $kv->execute([HKS_BELIRSIZ_KUNYE_ONEK . md5($t['firma_id'] . '|' . $n), json_encode(['gonderimId' => $gid])]);
    }
    $db->prepare('INSERT INTO ' . $tablolar['gonderilenler'] . '
      (id, zaman, firma_id, firma_ad, plaka, belge_no, ulke_ad, urun_ad, adet, toplam_kg, fiyat, rusum, hata_sayisi, genel_hata, bildirim_turu, veri)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
      ->execute([$gid, $zaman, $t['firma_id'], $t['firma_ad'], (string)($deneme['plaka'] ?: ($ortak['plaka'] ?? '')),
        $ortak['belgeNo'] ?? '', $ortak['ulkeAd'] ?? '', $ortak['urunAd'] ?? '', count($kunyeler), $kg,
        $ortak['fiyat'] ?? 0, $rusumVar ? round($rusum, 2) : null, 0, '', $turKodu, json_encode($kayit, JSON_UNESCAPED_UNICODE)]);
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    // 23000 = birincil anahtar çakışması: künye başka bir kayda az önce yazılmış.
    if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
      return ['hata' => 'Seçilen künyelerden biri başka bir kayda zaten yazılmış. Hiçbir şey değişmedi; künyeleri yeniden sorgulayın.', 'kod' => 409];
    }
    throw $e;
  }
  return ['id' => $gid, 'kunyeler' => $kunyeler, 'kg' => $kg, 'rusum' => $rusumVar ? round($rusum, 2) : null,
          'farklar' => $farklar, 'aciklama' => $aciklama, 'ortak' => $ortak, 'isaretler' => $a['isaretler'], 'ozet' => $a['ozet']];
}

// Kayıt izi. Kişisel veri YOK (TC/telefon/doğum; açıklama Gönderilenler kaydında durur, burada
// yalnız varlığı). Throwable yutulur: kayıt zaten yazıldı.
function hks_belirsiz_onay_audit(array $t, array $s): void {
  try {
    if (!function_exists('audit_log_event')) return;
    audit_log_event('hks_gonderildi_say', 'hks_belirsiz', null, null, [
      'firma_id' => hks_belirsiz_kimlik($t['firma_id'], 60), 'taslak_id' => hks_belirsiz_kimlik($t['id']),
      'gonderim_id' => $s['id'], 'isaret_idler' => array_column($s['isaretler'], 'id'),
      'kunyeler' => array_slice($s['kunyeler'], 0, 100), 'kunye_sayisi' => count($s['kunyeler']),
      'taslak_kg' => $s['ozet']['kg'], 'hks_kg' => $s['kg'], 'farklar' => $s['farklar'], 'aciklama_var' => $s['aciklama'] !== '',
      'rusum' => $s['rusum'], 'kontrol' => 'hks_dogrulandi',
    ]);
  } catch (Throwable $e) { error_log('[hks_belirsiz] onay audit ' . get_class($e)); }
}

// Bağlı beyan / beyansız kayıt gerçekten bu gönderime bağlandı mı? Köprü yardımcıları hata yuttuğu
// için ayrıca okunur. Kaynağı olmayan (elle) taslakta true.
function hks_belirsiz_bag_tamam(PDO $db, array $ortak, string $gid): bool {
  $tip = is_array($ortak['kaynak'] ?? null) ? (string)($ortak['kaynak']['tip'] ?? '') : '';
  $tablo = ['beyan' => 'beyan_hks_bildirim', 'beyansiz' => 'beyansiz_yukleme'][$tip] ?? '';
  if ($tablo === '') return true;
  try {
    $st = $db->prepare("SELECT 1 FROM $tablo WHERE gonderim_id = ? AND durum = 'gonderildi'");
    $st->execute([$gid]);
    return (bool)$st->fetchColumn();
  } catch (Throwable $e) { return false; }
}

// Gönderilenler kartı için onay izi (yoksa null).
function hks_belirsiz_onay_ozeti(array $veri): ?array {
  $o = $veri['belirsizOnay'] ?? null;
  if (!is_array($o)) return null;
  return ['zaman' => (string)($o['zaman'] ?? ''), 'onaylayan' => (string)($o['kullanici']['ad'] ?? ''),
          'denemeZamani' => (string)($o['denemeZamani'] ?? ''), 'aciklama' => (string)($o['aciklama'] ?? ''),
          'taslakKg' => (float)($o['taslakKg'] ?? 0), 'rusumBilinmiyor' => !empty($o['rusumBilinmiyor'])];
}
