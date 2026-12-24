<?php
// =========================================================
// scripts/fatura_sebo_ihracat_smoke.php — v694: Satış Faturaları › İhracat içinde SEBO ihracat faturası ikizi (config/fatura_sebo_ihracat.php)
//   v711: kullanıcı kararıyla KAPATILDI — SEBO ihracat faturaları Operasyon › İhracat ve Maliyet'te (scripts/ihracat_maliyet_smoke.php). Burada kapalı olduğu sınanır.
//   php scripts/fatura_sebo_ihracat_smoke.php   → çıkış kodu 0 = hepsi geçti. Dosya tabanlı geçici SQLite; canlı DB'ye ve SEBO'ya dokunmaz.
//   1 şema (sebo_fatura_gib, migrate kartı) · 2 liste süzgeci (silinen yok, durum, arama, cari eşlemesi, dönem, joker güvenliği) ·
//   3 GİB işareti (silinen / iptal korunur, tekrar "zaten", kaldır, audit) · 4 sayfa (tarihe göre karışık liste, İhracat çipi sayısı,
//   başka türde SEBO yok, detay: bizim etiketler + maliyet A–E + Fatura No notu, kısmi detay, HTML dengesi) · 5 yetki (SEBO izni yok →
//   görünmez; maliyet izni ayrı; işaret uç kapıları) · 6 statik (SEBO aynasına, cariye, stoka yazma yok).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_fatura_test_lib.php';
require_once $ROOT . '/config/fatura_sebo_ihracat.php';
$db = db();
fatura_t_sema_kur($db);
$O = fatura_t_ornek_veri($db);
$C = $O['fatura_cari'] + $O['cari'];
// Yerel ihracat faturası (10 gün önce) — SEBO satırlarıyla tarihe göre karışık liste için (gerçek fatura_kaydet)
$ist = fatura_t_tanim($db, 'istisna', '301 — KDV 11/1-a Mal ihracatı');
$yerelIh = fatura_kaydet($db, fatura_t_istek('satis_ihracat', [['kart_id' => $O['kart']['Domates (Salkım)'], 'miktar' => '2.000', 'birim_fiyat' => '1,15', 'kdv_orani' => '0']],
    ['cari_id' => (string)$C['Örnek İhracat Ltd.'], 'tarih' => date('Y-m-d', strtotime('-10 days')), 'fatura_no' => 'IHR' . date('Y') . '000000001', 'para_birimi' => 'USD', 'kur' => '34,5678', 'istisna_id' => (string)$ist]), 1);
if (empty($yerelIh['ok'])) { fwrite(STDERR, 'yerel ihracat faturası: ' . json_encode($yerelIh, JSON_UNESCAPED_UNICODE) . "\n"); exit(1); }
$sql = static function (string $q, array $p = []) use ($db): PDOStatement { $st = $db->prepare($q); $st->execute($p); return $st; };
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$istek = static fn(array $s): array => fatura_t_istek_cagri($s + ['dosya' => 'satis_faturalari.php']);
$uyariYok = static fn(array $r): bool => !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error|Uncaught)\b/', $r['govde']) && $r['hata'] === null;
$denge = static function (string $h): array {
    $h = preg_replace('#<script\b[^>]*>.*?</script>#si', '<script></script>', $h) ?? $h;
    $h = preg_replace('#<template\b[^>]*>.*?</template>#si', '', $h) ?? $h;
    $void = ['br', 'hr', 'img', 'input', 'meta', 'link', 'source', 'wbr', 'col'];
    $st = []; $hata = [];
    preg_match_all('#<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*?)(/?)>#s', $h, $m, PREG_SET_ORDER);
    foreach ($m as $t) {
        $ad = strtolower($t[2]);
        if (in_array($ad, $void, true) || $t[4] === '/') continue;
        if ($t[1] === '/') { $son = array_pop($st); if ($son !== $ad) { $hata[] = "kapanış </$ad> beklenen <" . ($son ?? 'yok') . '>'; if (count($hata) > 3) break; } }
        else $st[] = $ad;
    }
    if ($st) $hata[] = 'kapanmamış: ' . implode(',', array_slice($st, -4));
    preg_match_all('/\sid="([^"]+)"/', $h, $ids);
    foreach (array_count_values($ids[1]) as $id => $n) if ($n > 1) $hata[] = "yinelenen id=$id";
    return $hata;
};
$bolge = static function (string $h): string { $a = strpos($h, '<div class="fatura'); if ($a === false) return $h; $b = strpos($h, '<script src=', $a); return $b === false ? substr($h, $a) : substr($h, $a, $b - $a); };

echo "=== 1. Şema ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
ok('kurulum öncesi: GİB tablosu yok, SEBO ekranı kapalı (ayna yok)', !sebo_fatura_gib_hazir($db) && !fsi_gib_hazir($db));
$r = sebo_kopru_migrate($db);
ok('migrate: sebo_fatura_gib oluşturuldu', in_array('sebo_fatura_gib', array_column(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu'), 'tablo'), true), json_encode(array_column($r, 'tablo')));
ok('GİB tablosu hazır; DDL ALTER / FOREIGN KEY / DROP yok', sebo_fatura_gib_hazir($db) && !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP)\b/i', implode("\n", sebo_fatura_gib_tablolar())));
$mig = (string)file_get_contents($ROOT . '/migrate.php');
ok('migrate.php SEBO Köprüsü kartı GİB tablosunu gösterir', str_contains($mig, 'sebo_fatura_gib_hazir($pdo)') && str_contains($mig, '<code>sebo_fatura_gib</code>'));

// SEBO aynası (köprü ajanının yazdığı biçimde; uydurma veri)
$simdi = date('Y-m-d H:i:s'); $bugun = date('Y-m-d'); $dun = date('Y-m-d', strtotime('-1 day')); $eski = date('Y-m-d', strtotime('-40 days'));
$ekleF = static function (array $v) use ($sql, $simdi): void {
    $v += ['tarih' => date('Y-m-d'), 'cari_ref' => 90, 'dov_kodu' => 'ECU', 'dov_kuru' => 50, 'palet' => 0, 'adet' => 0, 'darali' => 0, 'dara' => 0, 'safi' => 0, 'fire' => 0, 'net' => 0,
        'tutar' => 0, 'maliyet_tutar' => 0, 'kdv_orani' => 1, 'kdv_tutari' => 0, 'fatura_no' => 0, 'takip_no' => '', 'iptal' => 0, 'silindi' => 0];
    $k = array_keys($v);
    $sql('INSERT INTO sebo_ihracat_faturalari (' . implode(',', $k) . ', ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme) VALUES (' . implode(',', array_fill(0, count($k), '?')) . ", 'x', '', ?, ?, ?)",
        [...array_values($v), $simdi, $simdi, $simdi]);
};
$ekleF(['sebo_ref' => 701, 'belge_no' => 513, 'tarih' => $bugun, 'palet' => 2, 'adet' => 100, 'darali' => 1000, 'dara' => 100, 'safi' => 900, 'fire' => 20, 'net' => 880,
    'tutar' => 1000, 'kdv_tutari' => 10, 'maliyet_tutar' => 35000, 'takip_no' => 'T-61', 'gcb_no' => 'GCB-77', 'teslim_kodu' => 'FCA', 'fatura_no' => 0, 'aciklama' => 'ÖRNEK <b>AÇIKLAMA</b>']);
$ekleF(['sebo_ref' => 702, 'belge_no' => 514, 'tarih' => $dun, 'iptal' => 1, 'tutar' => 0]);
$ekleF(['sebo_ref' => 703, 'belge_no' => 515, 'tarih' => $bugun, 'silindi' => 1, 'tutar' => 50]);
$ekleF(['sebo_ref' => 704, 'belge_no' => 516, 'tarih' => $eski, 'cari_ref' => 91, 'dov_kodu' => 'TL', 'dov_kuru' => 1, 'tutar' => 200, 'fatura_no' => 9123]);
$ekleD = static fn(array $v) => $sql('INSERT INTO sebo_ihracat_fatura_detaylari (' . implode(',', array_keys($v)) . ') VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')', array_values($v));
$ekleD(['sebo_ref' => 7011, 'belge_ref' => 701, 'satir_no' => 1, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'palet' => 2, 'adet' => 60, 'darali' => 600, 'dara' => 60, 'safi' => 540, 'fire' => 12, 'net' => 528, 'fiyat' => 1.2, 'tutar' => 633.6, 'maliyet_fiyat' => 40, 'yukleme_ref' => 0]);
$ekleD(['sebo_ref' => 7012, 'belge_ref' => 701, 'satir_no' => 2, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'palet' => 2, 'adet' => 40, 'darali' => 400, 'dara' => 40, 'safi' => 360, 'fire' => 8, 'net' => 352, 'fiyat' => 1.04, 'tutar' => 366.4, 'maliyet_fiyat' => 37.22, 'yukleme_ref' => 0]);
$ekleM = static fn(array $v) => $sql('INSERT INTO sebo_ihracat_fatura_maliyetleri (' . implode(',', array_keys($v)) . ') VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')', array_values($v));
$ekleM(['sebo_ref' => 801, 'belge_ref' => 701, 'grubu' => 'A', 'stok_ref' => 5, 'urun_ref' => 5, 'miktar' => 900, 'fiyat' => 30, 'tutar' => 27000]);
$ekleM(['sebo_ref' => 802, 'belge_ref' => 701, 'grubu' => 'B', 'stok_ref' => 41, 'urun_ref' => 5, 'miktar' => 100, 'fiyat' => 50, 'tutar' => 5000]);
$ekleM(['sebo_ref' => 803, 'belge_ref' => 701, 'grubu' => 'E', 'stok_ref' => 60, 'urun_ref' => 0, 'miktar' => 1, 'fiyat' => 3000, 'tutar' => 3000]);
$kart = static fn(string $tur, string $anahtar, string $kod, string $ad) => $sql('INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad) VALUES (?, ?, ?, ?, ?)', [$tur, $anahtar, (int)$anahtar, $kod, $ad]);
$kart('cari', '90', 'M090', 'ÖRNEK İHRACAT MÜŞTERİSİ'); $kart('cari', '91', 'M091', 'BAŞKA ALICI');
$kart('stok', '5', 'AYVA', 'AYVA K-7 İHRACAT'); $kart('stok', '41', 'KASA', 'PLASTİK KASA 30X50'); $kart('stok', '60', 'NAK', 'NAKLİYE');
$kart('ambalaj', '7', '', '11-12 AYAK PLASTİK KASA');
$yerelCari = (int)$C['Örnek İhracat Ltd.'];
$digerCari = (int)$C['Örnek Market A.Ş.'];
$sql("INSERT INTO sebo_esleme (tur, sebo_anahtar, yerel_tablo, yerel_id, birincil) VALUES ('cari', '90', 'cari_kartlar', ?, 1)", [$yerelCari]);
ok('ayna kuruldu: SEBO ihracat faturası aynası + köprü hazır', sebo_kopru_hazir($db) && sebo_fatura_hazir($db));

echo "\n=== 2. Liste süzgeci ===\n";
$ref = static fn(array $L): array => array_map('intval', array_column($L['satirlar'], 'sebo_ref'));
$F0 = ['ara' => '', 'tur' => '', 'durum' => 'tumu', 'donem' => 'tumu', 'bas' => '', 'bit' => '', 'sd' => '', 'cari_id' => 0];
$L = fsi_liste($db, $F0);
ok('varsayılan: SEBO\'da silinen (703) yok; tarih yeniden eskiye', $ref($L) === [701, 702, 704] && $L['toplam_satir'] === 3, json_encode($ref($L)));
ok('durum: geçerli → iptal yok; iptal → yalnız iptal', $ref(fsi_liste($db, ['durum' => 'gecerli'] + $F0)) === [701, 704] && $ref(fsi_liste($db, ['durum' => 'iptal'] + $F0)) === [702]);
ok('ara: belge no 513 · fatura no 9123 · takip T-61 · cari adı · GÇB no', $ref(fsi_liste($db, ['ara' => '513'] + $F0)) === [701] && $ref(fsi_liste($db, ['ara' => '9123'] + $F0)) === [704]
    && $ref(fsi_liste($db, ['ara' => 'T-61'] + $F0)) === [701] && $ref(fsi_liste($db, ['ara' => 'BAŞKA'] + $F0)) === [704] && $ref(fsi_liste($db, ['ara' => 'GCB-77'] + $F0)) === [701]);
ok('ara: % ve _ joker DEĞİL', fsi_liste($db, ['ara' => '%'] + $F0)['toplam_satir'] === 0 && fsi_liste($db, ['ara' => '_'] + $F0)['toplam_satir'] === 0);
ok('cari süzgeci: bizim cari kartı → SEBO eşlemesi (cari 90); eşlenmemiş cari → boş', $ref(fsi_liste($db, ['cari_id' => $yerelCari] + $F0)) === [701, 702]
    && fsi_liste($db, ['cari_id' => $digerCari] + $F0)['toplam_satir'] === 0);
ok('dönem: son 30 gün → 40 gün önceki fatura (704) yok; özel aralık', $ref(fsi_liste($db, ['donem' => '30g'] + $F0)) === [701, 702]
    && $ref(fsi_liste($db, ['donem' => 'ozel', 'bas' => $eski, 'bit' => $eski] + $F0)) === [704]);

echo "\n=== 3. GİB işareti ===\n";
$aud = static fn(string $a): int => (int)$tek('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$a]);
ok('işaret yok: fsi_gib_gonderildi false, fsi_gib_oku null', !fsi_gib_gonderildi($db, 701) && fsi_gib_oku($db, 701) === null);
$x = fsi_gib_isaretle($db, 703, true, 1);
ok('SEBO\'da silinen faturaya işaret konamaz', !$x['ok'] && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_gib') === 0, $x['mesaj']);
$x = fsi_gib_isaretle($db, 702, true, 1);
ok('iptal faturaya "gönderildi" konamaz', !$x['ok'] && str_contains($x['mesaj'], 'İptal'), $x['mesaj']);
ok('olmayan fatura reddedilir', !fsi_gib_isaretle($db, 99999, true, 1)['ok']);
$x = fsi_gib_isaretle($db, 701, true, 1, '  LOGO-2026-0042  ');
ok('işaret konur: gönderildi = 1, açıklama kırpılır, audit sebo_fatura_gib_isaret', $x['ok'] && fsi_gib_gonderildi($db, 701) && fsi_gib_oku($db, 701)['aciklama'] === 'LOGO-2026-0042'
    && $aud('sebo_fatura_gib_isaret') === 1, json_encode($x, JSON_UNESCAPED_UNICODE));
$x = fsi_gib_isaretle($db, 701, true, 1);
ok('tekrar işaret: "zaten", audit yazılmaz', $x['ok'] && str_contains($x['mesaj'], 'zaten') && $aud('sebo_fatura_gib_isaret') === 1);
ok('liste satırında gib = 1', (int)(array_values(array_filter(fsi_liste($db, $F0)['satirlar'], fn($r) => (int)$r['sebo_ref'] === 701))[0]['gib'] ?? 0) === 1);
$x = fsi_gib_isaretle($db, 701, false, 1);
ok('kaldır: satır silinmez, gönderildi = 0; audit sebo_fatura_gib_kaldir', $x['ok'] && !fsi_gib_gonderildi($db, 701) && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_gib WHERE sebo_ref = 701') === 1
    && $aud('sebo_fatura_gib_kaldir') === 1);
ok('kaldır: Logo notu SİLİNMEZ; audit eski notu da tutar', fsi_gib_oku($db, 701)['aciklama'] === 'LOGO-2026-0042'
    && str_contains((string)$tek("SELECT old_values FROM audit_log WHERE action = 'sebo_fatura_gib_kaldir'"), 'LOGO-2026-0042'));
fsi_gib_isaretle($db, 701, true, 1, 'LOGO-2026-0042');
// SEBO'da "sil ve aynı numarayla yeniden faturala": işaret silinen eski REF'te kalır, yeni REF onu taşır.
$ekleF(['sebo_ref' => 705, 'belge_no' => 520, 'tarih' => $eski, 'silindi' => 1, 'tutar' => 10, 'sube_ref' => 3]);
$ekleF(['sebo_ref' => 706, 'belge_no' => 520, 'tarih' => $eski, 'tutar' => 10, 'sube_ref' => 3]);
$ekleF(['sebo_ref' => 707, 'belge_no' => 520, 'tarih' => $eski, 'tutar' => 10, 'sube_ref' => 4]);
$sql("INSERT INTO sebo_fatura_gib (sebo_ref, gonderildi, isaretleyen, isaret_zamani, aciklama, updated_at) VALUES (705, 1, 1, ?, 'LOGO-520', ?)", [$simdi, $simdi]);
ok('yeniden faturalanan belge (aynı şube, aynı no) eski işareti taşır; başka şubedeki aynı no taşımaz', fsi_gib_gonderildi($db, 706) && (fsi_gib_onceki($db, 706)['aciklama'] ?? '') === 'LOGO-520'
    && !fsi_gib_gonderildi($db, 707) && fsi_gib_onceki($db, 707) === null);
$sql('DELETE FROM sebo_ihracat_faturalari WHERE sebo_ref IN (705, 706, 707)');
$sql('DELETE FROM sebo_fatura_gib WHERE sebo_ref = 705');

echo "\n=== 4. Sayfa (v711: SEBO ihracat faturaları Satış Faturaları'nda YOK — ayrı alan: Operasyon › İhracat ve Maliyet) ===\n";
$GLOBALS['IS_ADMIN'] = true;
ok('fsi_kullanilir: yönetici + ayna kurulu olsa da false (v711 kullanıcı kararı)', !fsi_kullanilir($db));
$GLOBALS['IS_ADMIN'] = false;
$r = $istek(['admin' => true]);
ok('liste (yönetici): SEBO satırı YOK, yerel belgeler var', $uyariYok($r) && str_contains($r['govde'], 'id="ftListe"') && !str_contains($r['govde'], 'data-sebo-ref='), substr((string)$r['hata'], 0, 200));
$r = $istek(['admin' => true, 'get' => ['tur' => 'satis_ihracat']]);
ok('İhracat süzgecinde de SEBO satırı yok; çip yalnız yerel belgeleri sayar', $uyariYok($r) && !str_contains($r['govde'], 'data-sebo-ref=')
    && (bool)preg_match('#tur=satis_ihracat"[^>]*>[^<]*<span class="ft-cip-say">(\d+)</span>#', $r['govde'], $m) && (int)$m[1] === (int)$tek("SELECT COUNT(*) FROM fatura_belgeler WHERE tur = 'satis_ihracat'"), $m[1] ?? '?');
$r = $istek(['admin' => true, 'get' => ['sebo' => '701']]);
// header() config dosyasından çağrılır (alt süreç yalnız sayfa dosyasındakini kaydeder) → kod 302 + boş gövde; hedef statik denetimde.
ok('eski ?sebo=701 bağlantısı → 302, sayfa çizilmez', $r['kod'] === 302 && trim($r['govde']) === '', $r['kod'] . ' ' . substr($r['govde'], 0, 120));
ok('yönlendirme hedefi ihracat_maliyet.php?ref=', str_contains((string)file_get_contents($ROOT . '/config/fatura_sebo_ihracat.php'), "header('Location: ihracat_maliyet.php?ref=' . (int)\$r, true, 302);"));
$faturaGor = ['muhasebe.satis_faturalari.read', 'muhasebe.satis_faturalari.create', 'muhasebe.satis_faturalari.edit'];
$r = $istek(['admin' => false, 'perms' => [...$faturaGor, 'muhasebe.sebo_ihracat_faturalari.read'], 'get' => ['sebo' => '701']]);
ok('SEBO Gör izni olan: ?sebo= yeni sayfaya yönlenir (302)', $r['kod'] === 302 && trim($r['govde']) === '', (string)$r['kod']);
$r = $istek(['admin' => false, 'perms' => $faturaGor, 'get' => ['sebo' => '701']]);
ok('SEBO izni yok: ?sebo= yönlenmez, SEBO faturası görünmez', $uyariYok($r) && $r['kod'] === 200 && str_contains($r['govde'], 'id="ftListe"') && !str_contains($r['govde'], 'ÖRNEK İHRACAT MÜŞTERİSİ'));
$r = $istek(['admin' => true, 'get' => ['sebo' => 'abc']]);
ok('bozuk ?sebo= yönlendirmez, sayfa hatasız', $uyariYok($r) && $r['kod'] === 200);
$r = $istek(['admin' => true, 'get' => ['id' => (string)$yerelIh['id']]]);
ok('yerel belge detayı (?id=) eskisi gibi açılır', $uyariYok($r) && str_contains($r['govde'], 'data-sayfa="detay"') && !str_contains($r['govde'], 'id="ftDetay" data-sebo-ref'));

echo "\n=== 5. GİB işaret ucu (v711: kapalı — GİB Logo'dan yapılır; tablo ve işaretler durur) ===\n";
$uc = static fn(array $s): array => fatura_t_istek_cagri($s + ['dosya' => 'sebo_fatura_gib.php', 'server' => ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json']]);
$r = fatura_t_istek_cagri(['dosya' => 'sebo_fatura_gib.php', 'admin' => true]);
ok('uç: GET → 405', $r['kod'] === 405);
$once = (int)$tek('SELECT COUNT(*) FROM sebo_fatura_gib');
$r = $uc(['admin' => true, 'post' => ['csrf' => 'test-csrf-belirteci', 'ref' => '704', 'gonderildi' => '1']]);
ok('uç: yönetici bile → 403, işaret yazılmaz', $r['kod'] === 403 && !fsi_gib_gonderildi($db, 704) && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_gib') === $once, $r['kod'] . ' ' . substr($r['govde'], 0, 200));
ok('eski işaretler silinmez (veri durur)', (int)$tek('SELECT COUNT(*) FROM sebo_fatura_gib') >= 1);

echo "\n=== 6. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
$k = $kod('config/fatura_sebo_ihracat.php') . $kod('sebo_fatura_gib.php');
preg_match_all('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?([a-z_]+)/i', $k, $yaz);
ok('yazılan tek tablo sebo_fatura_gib (SEBO aynası, cari, stok, fatura tablolarına yazma yok)', array_values(array_unique(array_map('strtolower', $yaz[1]))) === ['sebo_fatura_gib'], json_encode($yaz[1]));
ok('cari / stok çekirdeği çağrılmaz (dekont, stok fişi, fatura kaydı yok)', !preg_match('/\b(cari_dekont|cari_hareket_ekle|stok_fis_kaydet|fatura_kaydet|fatura_iptal)\s*\(/', $k));
ok('Firebird adaptörü yüklenmez', !preg_match('~sebo_firebird|SeboPdoOkuyucu~', $k));
ok('uç: CSRF ve fatura edit kapısı yazmadan önce', (function () use ($kod): bool { $u = $kod('sebo_fatura_gib.php'); $c = strpos($u, 'csrf_check('); $e = strpos($u, "fatura_kapi('edit')"); $w = strpos($u, 'fsi_gib_isaretle('); return $c !== false && $e !== false && $w !== false && $c < $w && $e < $w; })());
ok('sürüm v694 ya da sonrası (APP_SURUM = sw.js önbelleği)', preg_match("/define\\('APP_SURUM', 'v(\\d+)'\\)/", (string)file_get_contents($ROOT . '/config/helpers.php'), $sm) === 1 && (int)$sm[1] >= 694
    && str_contains((string)file_get_contents($ROOT . '/sw.js'), "'yukleme-plani-v" . $sm[1] . "'"));

siparis_test_bitir();
