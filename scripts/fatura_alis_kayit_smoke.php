<?php
// scripts/fatura_alis_kayit_smoke.php — v752: Alış Faturaları'nda ekleme / düzeltme / silme (config/fatura_alis_kayit.php + fatura_alis_form.php + fatura_kaydet.php alis_kaydet / alis_sil)
//   php scripts/fatura_alis_kayit_smoke.php   → çıkış 0 = geçti. SQLite; veri fatura_ui_e2e_setup.php (uydurma).
declare(strict_types=1);
require __DIR__ . '/_fatura_test_lib.php';
$SF = ($argv[1] ?? '') === 'satis'; $A = $SF ? 'satis' : 'alis'; $RF = $SF ? 'ref' : 'sebo'; $YON = $SF ? -1 : 1;   // aynı sınama Satış Faturaları için: fatura_satis_kayit_smoke.php (v754)
$KOK = dirname(__DIR__); $tmp = sys_get_temp_dir() . '/fak_' . bin2hex(random_bytes(5)) . '.sqlite';
register_shutdown_function(static function () use ($tmp): void { if (is_file($tmp)) unlink($tmp); });
putenv('FATURA_E2E_DB=' . $tmp);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fatura_ui_e2e_setup.php') . ' ' . escapeshellarg($tmp) . ' ornek ayna' . ($SF ? ' satis' : ''), $ck, $kod);
$n = 0; $kaldi = 0;
$ok = static function (string $ad, bool $k, string $ip = '') use (&$n, &$kaldi): void { $n++; if (!$k) $kaldi++; echo ($k ? 'PASS ' : 'FAIL ') . $ad . ($k || $ip === '' ? '' : ' :: ' . mb_substr($ip, 0, 600)) . "\n"; };
$ok('kurulum', $kod === 0, implode(' ', $ck));
$d = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$q = static fn(string $s): array => $d->query($s)->fetchAll();
$istek = static function (array $o) use ($tmp, $ok): array { $r = fatura_t_istek_cagri($o + ['admin' => true, 'db' => $tmp]); if ($r['hata'] !== '' && $r['hata'] !== null || preg_match('/\b(Warning|Deprecated|Notice|Fatal error)\b: /', $r['govde'])) $ok('PHP uyarısı / hatası yok', false, $r['hata'] . $r['govde']); return $r; };
$sayfa = static fn(array $g, array $o = []): string => $istek($o + ['dosya' => $A . '_faturalari.php', 'get' => $g])['govde'];
$form = static function (array $g) use ($sayfa, $SF, $RF): array {
    if (isset($g['sebo'])) { $g[$RF] = $g['sebo']; if ($SF) unset($g['sebo']); } $h = $sayfa(['parca' => 'detay'] + $g); $x = new DOMDocument(); @$x->loadHTML('<?xml encoding="utf-8"?>' . $h); $p = new DOMXPath($x); $f = []; $s = [];
    foreach ($p->query('//form//*[@name]') as $e) {
        $ad = $e->getAttribute('name'); if ($ad === 'ftAlSekme') continue;
        if ($e->nodeName === 'select') { $o = $p->query('.//option[@selected]', $e)->item(0) ?? $p->query('.//option', $e)->item(0); $f[$ad] = $o ? $o->getAttribute('value') : ''; }
        elseif ($e->nodeName === 'textarea') $f[$ad] = $e->textContent;
        elseif ($e->getAttribute('type') !== 'checkbox' || $e->hasAttribute('checked')) $f[$ad] = $e->getAttribute('value');
    }
    foreach ($p->query('//tbody[@data-dz-govde]/tr') as $t) {
        $r = ['kart' => $t->getAttribute('data-kart'), 'eski' => $t->getAttribute('data-eski')];
        foreach ($p->query('.//*[@data-dz]', $t) as $e) $r[$e->getAttribute('data-dz')] = $e->getAttribute('value');
        if ($r['urun'] . $r['miktar'] . $r['fiyat'] !== '') $s[] = $r;
    }
    return [$f, $s, $h];
};
$yolla = static function (array $f, ?array $s = null, array $o = []) use ($istek): array {
    if ($s !== null) $f['satirlar'] = json_encode($s, JSON_UNESCAPED_UNICODE);
    $r = $istek($o + ['dosya' => 'fatura_kaydet.php', 'post' => $f, 'server' => ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json']]);
    return (json_decode($r['govde'], true) ?: ['ham' => $r['govde']]) + ['http' => $r['kod']];
};
$cift = static fn(string $h, string $dt): ?string => preg_match('#<dt>' . preg_quote($dt, '#') . '</dt><dd[^>]*>(.*?)</dd>#su', $h, $m) ? trim(strip_tags($m[1])) : null;
$listede = static fn(string $a, int $id): bool => str_contains($sayfa([]), $a . '="' . $id . '"');
$damga = static fn(string $h): array => preg_match('#data-damga="([^"]*)" data-no="[^"]*" data-adim="(\w+)"#', $h, $m) ? [$m[1], $m[2]] : ['', ''];
$kuyruk = static function () use ($d, $q): string { $o = []; foreach ($q("SELECT name FROM sqlite_master WHERE type = 'table' AND (name LIKE 'sebo_%gonderim%' OR name LIKE 'sebo_duzeltme%' OR name LIKE 'sebo_%kuyruk%')") as $t) $o[] = $t['name'] . ':' . $q('SELECT COUNT(*) n FROM ' . $t['name'])[0]['n']; return implode(',', $o); };
$ayna = static fn(): string => md5(json_encode([$q("SELECT * FROM sebo_{$A}_faturalari"), $q("SELECT * FROM sebo_{$A}_fatura_detaylari")]));
$ay0 = $ayna(); $ku0 = $kuyruk();

echo "\n=== 1. Köprüden gelen fatura ===\n";
[$f, $s, $h] = $form(['sebo' => '703', 'duzenle' => '1']);
$ok('düzenleme penceresi: form, kutular, satır, Kaydet; "SEBO" yazısı yok', ($f['islem'] ?? '') === $A . '_kaydet' && ($f['belge_no'] ?? '') === '4403' && count($s) === 1 && str_contains($h, '>Kaydet</button>') && !preg_match('/SEBO/u', strip_tags(preg_replace('#<[^>]*>#', ' ', $h))));
$ok('şoförün TC\'si için giriş yok, sayfada numarası geçmez', !preg_match('/name="[^"]*(_tc|tc_|kimlik)[^"]*"/i', $h) && str_contains($h, '<dt>Şoför TC</dt><dd><span class="ft-al-k'), substr($h, (int)strpos($h, 'Şoför TC'), 120));
$r = $yolla($f, $s);
[, , $h] = $form(['sebo' => '703']);
$ok('dokunmadan kaydet: tutarlar aynı kalır (2.850,00 + 28,50 = 2.878,50)', !empty($r['ok']) && $cift($h, 'Matrah') === '2.850,00' && $cift($h, 'KDV') === '28,50' && $cift($h, 'Fatura Toplamı') === '2.878,50', json_encode($r));
[$f, $s] = $form(['sebo' => '703', 'duzenle' => '1']); $eskiF = $f;
$s[0]['fiyat'] = '12,5'; $f['aciklama'] = 'fiyat düzeltildi';
$r = $yolla($f, $s); [, , $h] = $form(['sebo' => '703']);
$ok('fiyat 7,5 → 12,5: matrah 4.750,00 · KDV 47,50 · toplam 4.797,50; açıklama büyük harf', !empty($r['ok']) && $cift($h, 'Matrah') === '4.750,00' && $cift($h, 'KDV') === '47,50' && $cift($h, 'Fatura Toplamı') === '4.797,50' && str_contains($h, 'FİYAT DÜZELTİLDİ'), json_encode($r));
$ok('liste de düzeltilmiş hâli gösterir', str_contains($sayfa([]), '4.797,50'));
$csv = $istek(['dosya' => 'fatura_cikti.php', 'get' => ['sinif' => $A, 'bicim' => 'csv']])['govde'];
$ok('Excel / CSV de düzeltilmiş hâli yazar', str_contains($csv, '4797,50'), substr($csv, 0, 300));
$r = $yolla($eskiF, $s);
$ok('eski pencereden kaydet: reddedilir (arada değişti)', empty($r['ok']) && ($r['kod'] ?? '') === 'degisti', json_encode($r));
[$f, $s] = $form(['sebo' => '703', 'duzenle' => '1']);
$b = $f; $b['cari_ara'] = 'OLMAYAN CARİ'; $b['cari_id'] = '0'; $x = $s; $x[0]['miktar'] = 'abc'; $r = $yolla($b, $x);
$ok('hatalı cari ve miktar: 422, ilgili kutular işaretlenir, hiçbir şey yazılmaz', $r['http'] === 422 && isset($r['alanlar']['cari_ara'], $r['satir_hatalari']['0']['miktar']) && str_contains($sayfa([]), '4.797,50'), json_encode($r));
$r = $yolla($f, []);
$ok('satırsız fatura kaydedilmez', empty($r['ok']), json_encode($r));
$x = $s; $x[] = ['kart' => '', 'eski' => '', 'miktar' => '10', 'fiyat' => '100', 'kdv_oran' => '20'] + $s[0];
$r = $yolla($f, $x); [$f, $s, $h] = $form(['sebo' => '703', 'duzenle' => '1']);
$ok('satır ekle: 2 satır; ikinci satır 950,00 + %20 KDV', !empty($r['ok']) && count($s) === 2 && $cift($h, 'Fatura Toplamı') === '5.937,50', json_encode([$r, count($s), $cift($h, 'Fatura Toplamı')]));
$r = $yolla($f, [$s[1]]); [, $s, $h] = $form(['sebo' => '703', 'duzenle' => '1']);
$ok('satır sil: 1 satır kalır, toplam 1.140,00', !empty($r['ok']) && count($s) === 1 && $cift($h, 'Fatura Toplamı') === '1.140,00', json_encode($r));

$d->exec("UPDATE sebo_{$A}_fatura_detaylari SET fiyat = 9, burut_tutar = 3600, indirim_tutari1 = 180, kdv_tutari = 34.2, net_tutar = 3454.2 WHERE belge_ref = 703");
$d->exec("UPDATE sebo_{$A}_faturalari SET ozet_hash = 'yeni', burut_toplam = 3600, indirim_toplami = 180, matrah_toplami = 3420, kdv_toplami = 34.2, fatura_toplami = 3454.2 WHERE sebo_ref = 703"); $ay0 = $ayna();
[, , $h] = $form(['sebo' => '703']);
$ok('karşı tarafta sonradan değişirse o kazanır; düzeltmemiz silinmez, yeniden açılabilir', $cift($h, 'Fatura Toplamı') === '3.454,20' && str_contains($h, 'eski=1') && $q("SELECT durum FROM fatura_{$A}_kayitlari WHERE sebo_ref = 703")[0]['durum'] === 'duzeltildi', (string)$cift($h, 'Fatura Toplamı'));
[$f, $s, $h] = $form(['sebo' => '703', 'duzenle' => '1', 'eski' => '1']);
$ok('"Düzeltmemi aç": kendi satırımızla açılır ve kaydedilebilir', count($s) === 1 && $s[0]['fiyat'] === '100' && !empty($yolla($f, $s)['ok']) && $cift($form(['sebo' => '703'])[2], 'Fatura Toplamı') === '1.140,00', json_encode($s));

$r = $yolla(['islem' => $A . '_sil', 'sebo' => '703', 'damga' => 'yanlis', 'csrf' => $f['csrf']]);
$ok('Sil: eski damga reddedilir', empty($r['ok']) && $listede('data-sebo-ref', 703));
[$dm, $adim] = $damga($form(['sebo' => '703'])[2]);
$r = $yolla(['islem' => $A . '_sil', 'sebo' => '703', 'damga' => $dm, 'csrf' => $f['csrf']]); [, , $h] = $form(['sebo' => '703']);
$ok('ilk Sil iptal eder: listede kalır, Düzelt gider', $adim === 'iptal' && !empty($r['ok']) && $listede('data-sebo-ref', 703) && $damga($h)[1] === 'kaldir' && !str_contains($h, 'data-dz-ac'), json_encode($r));
$ok('iptal fatura düzenlemeye açılmaz (okuma penceresi gelir)', !str_contains($form(['sebo' => '703', 'duzenle' => '1'])[2], 'ftDzForm'));
$r = $yolla(['islem' => $A . '_sil', 'sebo' => '703', 'damga' => $damga($h)[0], 'csrf' => $f['csrf']]);
$ok('ikinci Sil listeden kaldırır; kaydımız durur', !empty($r['ok']) && !$listede('data-sebo-ref', 703) && $q("SELECT durum FROM fatura_{$A}_kayitlari WHERE sebo_ref = 703")[0]['durum'] === 'silindi', json_encode($r));
$ok('köprü tablolarına ve gönderim kuyruğuna HİÇBİR ŞEY yazılmadı', $ayna() === $ay0 && $kuyruk() === $ku0, $ku0 . ' → ' . $kuyruk());

echo "\n=== 1b. Değiştirilebilen bütün alanlar (v755) ===\n";
foreach ([['ambalaj', '91', 'K91', 'DENEME KASA'], ['sube', '92', 'S92', 'DENEME ŞUBE'], ['cari', '93', 'C93', 'DENEME ÜRETİCİ']] as [$t, $r, $ko, $a]) $d->prepare('INSERT INTO sebo_kartlar (tur, sebo_anahtar, kod, ad, pasif) VALUES (?, ?, ?, ?, 0)')->execute([$t, $r, $ko, $a]);
$ay0 = $ayna();
[$f, $s, $h] = $form(['sebo' => '709', 'duzenle' => '1']);
$bas = ['cari_sube' => '12', 'plasiyer' => '7', 'sube' => 'S92 — DENEME ŞUBE', 'fatura_tipi' => $f['fatura_tipi'], 'e_profil' => 'TEMELFATURA', 'e_belgetipi' => 'TEVKIFAT', 'seri' => 'B', 'irsaliye_no' => 'IRS1', 'irsaliye_tarihi' => '2026-01-02', 'plaka' => '01 ABC 01', 'iade_belge_no' => 'IAD1', 'iade_belge_tarihi' => '2026-01-01',
    'teslim_kodu' => 'EXW', 'gonderim_sekli' => '3', 'doviz_kuru' => '42,5', 'hks_bildirim_turu' => '197', 'hks_isyeri_id' => '555', 'hks_sifat' => '4', 'navlun' => '100', 'sigorta' => '20', 'cikis_yeri' => 'ADANA', 'teslim_yeri' => 'MERSİN', 'nakliyatci' => 'DENEME NAKLİYE', 'sofor' => 'DENEME ŞOFÖR', 'sofor_tel' => '000', 'sofor_not' => 'NOT', 'notlar' => 'UZUN NOT', 'aciklama' => 'AÇIKLAMA'];
$sat = ['urun' => $s[0]['urun'], 'miktar' => '1000', 'birim' => 'KG', 'fiyat' => '10', 'parca' => '50', 'isk1' => '', 'isk2' => '', 'isk3' => '', 'rusum_oran' => '', 'kdv_oran' => '20', 'a_kunye' => '111', 's_kunye' => '222', 'uretici' => 'C93 — DENEME ÜRETİCİ', 'kar_orani' => '12,5', 'tev_kod' => '6', 'tev_oran' => '50', 'kap' => 'K91 — DENEME KASA', 'marka' => 'MARKA', 'parti_no' => 'P1', 'aciklama' => 'SATIR NOTU'];
$ok('penceredeki her alan bir giriş kutusudur (Şoför TC dışında kesik çizgili kutu yok)', !array_diff_key($bas, $f) && !array_diff_key($sat, $s[0]) && substr_count($h, 'ft-al-k--yok') === 1, json_encode([array_keys(array_diff_key($bas, $f)), array_keys(array_diff_key($sat, $s[0])), substr_count($h, 'ft-al-k--yok')]));
$r = $yolla($bas + ['ihracat' => '1'] + $f, [$sat + $s[0]]);
[$f, $s, $h] = $form(['sebo' => '709', 'duzenle' => '1']);
$ok('başlığın bütün alanları kaydedilir ve geri gelir', !empty($r['ok']) && !($k = array_diff_assoc($bas, $f)) && ($f['ihracat'] ?? '') === '1', json_encode([$r, $k ?? null], JSON_UNESCAPED_UNICODE));
$ok('satırın bütün alanları kaydedilir ve geri gelir', !($k = array_diff_assoc($sat, $s[0] ?? [])), json_encode($k, JSON_UNESCAPED_UNICODE));
[, , $h] = $form(['sebo' => '709']);
$ok('tevkifat: 2.000 KDV, %50 → 1.000; Fatura Toplamı 12.000, Ödenecek 11.000', $cift($h, 'Fatura Toplamı') === '12.000,00' && $cift($h, 'Ödenecek Toplam') === '11.000,00' && $cift($h, 'Tevkifat Toplamı') === '1.000,00', json_encode([$cift($h, 'Fatura Toplamı'), $cift($h, 'Ödenecek Toplam'), $cift($h, 'Tevkifat Toplamı')]));
$ok('okuma penceresi yeni alanları gösterir', str_contains($h, '#12') && str_contains($h, '#7') && str_contains($h, 'DENEME KASA') && str_contains($h, 'Marka: MARKA'));
$x = $s; $x[0]['kap'] = 'OLMAYAN'; $x[0]['tev_kod'] = 'abc'; $r = $yolla(['plasiyer' => 'x', 'sube' => 'OLMAYAN'] + $f, $x);
$ok('listede olmayan kap / şube ve numara olmayan kod kaydedilmez, kutuları işaretlenir', $r['http'] === 422 && isset($r['alanlar']['plasiyer'], $r['alanlar']['sube'], $r['satir_hatalari']['0']['kap'], $r['satir_hatalari']['0']['tev_kod']), json_encode($r));
if (!$SF) { $d->exec('UPDATE sebo_alis_faturalari SET plasiyer_ref = NULL, cari_sube_ref = NULL WHERE sebo_ref = 708'); $d->exec('UPDATE sebo_alis_fatura_detaylari SET kar_orani = NULL WHERE belge_ref = 708'); }
$ay0 = $ayna();
[$f, $s] = $form(['sebo' => '708', 'duzenle' => '1']); $r = $yolla($f, $s); $k = json_decode($q("SELECT icerik FROM fatura_{$A}_kayitlari WHERE sebo_ref = 708")[0]['icerik'] ?? '[]', true);
$ok('okunmamış alan boş bırakılırsa "okunmadı" kalır, 0 yazılmaz', !empty($r['ok']) && ($k['b']['plasiyer_ref'] ?? null) === null && ($k['b']['cari_sube_ref'] ?? null) === null && !empty($k['s']) && ($k['s'][0]['kar_orani'] ?? null) === null, json_encode([$r, $k['b']['plasiyer_ref'] ?? null, $k['s'][0]['kar_orani'] ?? null]));
$ok('köprü tabloları değişmedi', $ayna() === $ay0);

echo "\n=== 2. Bizim fatura ===\n";
[$f, $s, $h] = $form(['duzenle' => 'yeni']);
$k = $q('SELECT id, kod, ad FROM stok_kartlar ORDER BY id LIMIT 1')[0]; $c = $q('SELECT id, kod, unvan FROM cari_kartlar ORDER BY id LIMIT 1')[0];
$stok = static fn(): float => (float)$q('SELECT COALESCE(SUM(miktar), 0) m FROM stok_hareketler WHERE kart_id = ' . (int)$k['id'])[0]['m']; $st0 = $stok();
$cari = static fn(): string => json_encode($q('SELECT ROUND(COALESCE(SUM(CASE WHEN yon = "B" THEN tutar ELSE -tutar END), 0), 2) b FROM cari_hareketler WHERE durum = "gecerli" AND cari_id = ' . (int)$c['id'])); $ca0 = $cari();
$ok('yeni pencere: bugünün tarihi, boş satır, "Stoğa işle" işaretli', ($f['tarih'] ?? '') === date('Y-m-d') && $s === [] && ($f['stok_etkisi'] ?? '') === '1' && !isset($f['id'], $f['sebo']) && substr_count($h, 'data-dz-satir ') >= 1);
$sa = ['kart' => '', 'eski' => '', 'urun' => $k['kod'] . ' — ' . $k['ad'], 'miktar' => '1.500', 'birim' => 'KG', 'fiyat' => '12,75', 'parca' => '60', 'isk1' => '5', 'isk2' => '2', 'isk3' => '', 'rusum_oran' => '1', 'kdv_oran' => '1', 'a_kunye' => '123', 's_kunye' => '', 'aciklama' => ''];
$r = $yolla($f, [$sa]);
$ok('zorunlu alan eksik: kaydedilmez, kutular işaretlenir', $r['http'] === 422 && isset($r['alanlar'][$SF ? 'cari_ara' : 'belge_no']), json_encode($r));
$f['cari_ara'] = $c['kod'] . ' — ' . $c['unvan']; $f['belge_no'] = 'AB123'; $f['sofor'] = 'Deneme Şoför'; $f['navlun'] = '1.250,50'; if (($f['depo'] ?? '') === '') { preg_match('#<select name="depo".*?</select>#s', $h, $m); preg_match_all('#value="([^"]+)"#', $m[0], $o); $f['depo'] = html_entity_decode($o[1][0] ?? ''); }
$r = $yolla($f, [$sa]); $id = (int)($r['id'] ?? 0);
// 1500 × 12,75 = 19.125,00 → %5, %2 → 17.805,38 (yuvarlama) → +%1 rüsum → matrah 17.983,42 civarı; ekran, belge ve elle hesap aynı olmalı.
$br = 1912500; $i1 = (int)round($br * .05); $i2 = (int)round(($br - $i1) * .02); $ara = $br - $i1 - $i2; $ru = (int)round($ara * .01); $ma = $ara + $ru; $kd = (int)round($ma * .01);
$b = $q("SELECT * FROM fatura_belgeler WHERE id = $id")[0] ?? []; [, , $h] = $form(['id' => (string)$id]);
$ok('yeni fatura: üç kademeli iskonto + rüsum + KDV elle hesapla aynı', !empty($r['ok']) && (int)round((float)$b['genel_toplam'] * 100) === $ma + $kd && $cift($h, 'Fatura Toplamı') === number_format(($ma + $kd) / 100, 2, ',', '.'), json_encode([$r, $b['genel_toplam'] ?? null, $ma + $kd, $cift($h, 'Fatura Toplamı')]));
$ok($SF ? 'stok 1.500 azaldı, cari hareket yazıldı' : 'stok 1.500 arttı, cari hareket yazıldı', abs($stok() - $st0 - 1500 * $YON) < .001 && $cari() !== $ca0);
$r2 = $yolla($f, [$sa]);
$ok('aynı istek iki kez giderse ikinci fatura açılmaz', (int)($r2['id'] ?? 0) === $id && !empty($r2['tekrar']), json_encode($r2));
[$f, $s] = $form(['id' => (string)$id, 'duzenle' => '1']);
$ok('düzenlemede bizim ek alanlar geri gelir (navlun, şoför, künye, iskonto 2, parça)', ($f['navlun'] ?? '') === '1250,5' && ($f['sofor'] ?? '') === 'DENEME ŞOFÖR' && ($s[0]['a_kunye'] ?? '') === '123' && ($s[0]['isk2'] ?? '') === '2' && ($s[0]['parca'] ?? '') === '60', json_encode([$f, $s], JSON_UNESCAPED_UNICODE));
$s[0]['miktar'] = '1000'; $r = $yolla($f, $s); $yeni = (int)($r['id'] ?? 0);
$ok('düzeltme: eski belge iptal, yenisi aynı numarayla; stok 1.000; listede yalnız yenisi', !empty($r['ok']) && $yeni !== $id && $q("SELECT durum FROM fatura_belgeler WHERE id = $id")[0]['durum'] === 'iptal' && $q("SELECT fatura_no FROM fatura_belgeler WHERE id = $yeni")[0]['fatura_no'] === 'AB123'
    && abs($stok() - $st0 - 1000 * $YON) < .001 && $listede('data-id', $yeni) && !$listede('data-id', $id), json_encode($r));
[$f, , $h] = $form(['id' => (string)$yeni, 'duzenle' => '1']);
$r = $yolla(['islem' => $A . '_sil', 'id' => (string)$yeni, 'damga' => $f['damga'], 'csrf' => $f['csrf']]); [, , $h] = $form(['id' => (string)$yeni]);
$ok('ilk Sil: iptal, stok ve cari geri döner, listede kalır', !empty($r['ok']) && abs($stok() - $st0) < .001 && $cari() === $ca0 && $listede('data-id', $yeni) && $damga($h)[1] === 'kaldir', json_encode([$r, $cari(), $ca0]));
$r = $yolla(['islem' => $A . '_sil', 'id' => (string)$yeni, 'damga' => $damga($h)[0], 'csrf' => $f['csrf']]);
$ok('ikinci Sil: listeden kalkar, belge kaydı veritabanında durur', !empty($r['ok']) && !$listede('data-id', $yeni) && count($q("SELECT id FROM fatura_belgeler WHERE id IN ($id, $yeni)")) === 2, json_encode($r));
$ok('gönderim kuyruğu hâlâ boş', $kuyruk() === $ku0, $kuyruk());

if ($SF) {
    echo "\n=== 2b. Yalnız satışta olanlar (v754) ===\n";
    [, , $h] = $form(['sebo' => '706']); preg_match_all('#<th\b[^>]*>(.*?)</th>#s', $h, $m); $bas = array_map(static fn($x) => trim(strip_tags($x)), $m[1]);
    $ok('satır sütunları karşı tarafla aynı sırada: … KDV %, Rüsum %, Brüt Tutar, A.Künye, S.Künye, Ürün Kodu, Üretici', array_slice($bas, 0, 13) === ['Ürün', 'Miktar', 'Birimi', 'Fiyat', 'Parça', 'İsk %', 'KDV %', 'Rüsum %', 'Brüt Tutar', 'A.Künye', 'S.Künye', 'Ürün Kodu', 'Üretici'], json_encode($bas, JSON_UNESCAPED_UNICODE));
    $ok('köprünün okumadığı alanlar uydurulmaz: "henüz okunmuyor" kutusu', str_contains($h, 'Kesik çizgili kutular henüz okunmuyor'));
    [$f, $s] = $form(['sebo' => '706', 'duzenle' => '1']); $s[0]['uretici'] = 'OLMAYAN ÜRETİCİ'; $r = $yolla($f, $s);
    $ok('üretici listede yoksa kaydedilmez, kutusu işaretlenir', $r['http'] === 422 && isset($r['satir_hatalari']['0']['uretici']), json_encode($r));
    $s[0]['uretici'] = '32052 — ÖRNEK TARIM ÜRÜNLERİ'; $r = $yolla($f, $s); [$f, $s, $h] = $form(['sebo' => '706', 'duzenle' => '1']);
    $ok('üretici seçilir, kaydedilir ve geri gelir', !empty($r['ok']) && str_contains($s[0]['uretici'], 'ÖRNEK TARIM ÜRÜNLERİ') && str_contains($form(['sebo' => '706'])[2], 'ÖRNEK TARIM ÜRÜNLERİ'), json_encode([$r, $s[0]['uretici'] ?? null], JSON_UNESCAPED_UNICODE));
    $s[0]['uretici'] = ''; $r = $yolla($f, $s); $ok('üretici silinebilir', !empty($r['ok']) && $form(['sebo' => '706', 'duzenle' => '1'])[1][0]['uretici'] === '', json_encode($r));
    [$f, , $h] = $form(['duzenle' => 'yeni']); $tv = $q("SELECT id FROM fatura_tanimlar WHERE tur = 'tevkifat' AND deger1 = 5 AND aktif = 1")[0]['id'] ?? 0;
    $f['cari_ara'] = $c['kod'] . ' — ' . $c['unvan']; if (($f['depo'] ?? '') === '') $f['depo'] = html_entity_decode($o[1][0] ?? '');
    $r = $yolla(['tevkifat_id' => (string)$tv, 'belge_no' => 'TEV1'] + $f, [['isk2' => '', 'rusum_oran' => '', 'kdv_oran' => '20'] + $sa]); $b = $q('SELECT * FROM fatura_belgeler WHERE id = ' . (int)($r['id'] ?? 0))[0] ?? [];
    $ok('bizim faturada tevkifat pencereden seçilir (5/10): cari tutar = toplam − KDV yarısı; düzenlemede seçili gelir', !empty($r['ok']) && abs((float)$b['cari_tutar'] - ((float)$b['genel_toplam'] - round((float)$b['kdv_toplam'] / 2, 2))) < .011 && ($form(['id' => (string)$r['id'], 'duzenle' => '1'])[0]['tevkifat_id'] ?? '') === (string)$tv, json_encode([$r, $b['cari_tutar'] ?? null, $b['genel_toplam'] ?? null, $tv]));
    [$f] = $form(['duzenle' => 'yeni']); $f['cari_ara'] = $c['kod'] . ' — ' . $c['unvan']; if (($f['depo'] ?? '') === '') $f['depo'] = html_entity_decode($o[1][0] ?? '');
    $r = $yolla($f, [$sa]); $no = $q('SELECT fatura_no FROM fatura_belgeler WHERE id = ' . (int)($r['id'] ?? 0))[0]['fatura_no'] ?? '';
    $ok('Belge No boş bırakılırsa kendi satış serimizden numara alır', !empty($r['ok']) && (bool)preg_match('/^[A-Z]{3}\d{13}$/', (string)$no), json_encode([$r, $no]));
    require_once $ROOT . '/config/sebo_kopru_sema.php'; sebo_alis_ek_migrate($d);
    $d->exec("UPDATE sebo_satis_faturalari SET plaka = '01 DENEME 01', navlun = 250.5, plasiyer_ref = 9 WHERE sebo_ref = 712"); $d->exec("UPDATE sebo_satis_fatura_detaylari SET a_kunye = 'KNY712', kar_orani = 7 WHERE belge_ref = 712");
    [, , $h] = $form(['sebo' => '712']); [$f7, $s7] = $form(['sebo' => '712', 'duzenle' => '1']);
    $ok('v755: ek kolonlar kurulup okununca satış penceresi gösterir ve düzenlemeye taşır (plaka, navlun, plasiyer, künye, K.O %)', sebo_satis_ek_hazir($d) && str_contains($h, '01 DENEME 01') && str_contains($h, '250,50') && str_contains($h, '#9') && str_contains($h, 'KNY712')
        && $f7['plaka'] === '01 DENEME 01' && $f7['plasiyer'] === '9' && $s7[0]['a_kunye'] === 'KNY712' && $s7[0]['kar_orani'] === '7', json_encode([$f7['plaka'] ?? null, $f7['navlun'] ?? null, $f7['plasiyer'] ?? null, $s7[0] ?? null], JSON_UNESCAPED_UNICODE));
    $h = $sayfa([]);
    $ok('satış listesi alış aynasını okumaz, alış belgesi göstermez', !str_contains($h, 'ALF-') && substr_count($h, 'data-sebo-ref=') === 26, (string)substr_count($h, 'data-sebo-ref='));
    $ya = $istek(['dosya' => 'fatura_cikti.php', 'get' => ['sebo' => '706', 'sinif' => 'satis']]); $yb = $istek(['dosya' => 'fatura_cikti.php', 'get' => ['sebo' => '706']]);
    $ok('yazdırma: ?sebo=REF&sinif=satis satış faturasını basar; sınıfsız istek alış aynasına bakar (yok → 404)', $ya['kod'] === 200 && str_contains($ya['govde'], 'SATIŞ FATURASI') && $yb['kod'] === 404, $ya['kod'] . '/' . $yb['kod']);
    $yl = $istek(['dosya' => 'fatura_cikti.php', 'get' => ['sinif' => 'satis', 'bicim' => 'liste']])['govde'];
    $ok('liste çıktısının başlığı Satış Faturaları', str_contains($yl, 'Satış Faturaları') && !str_contains($yl, 'Alış Faturaları'));
    $al = ['admin' => false, 'perms' => ['records.read', 'reports.export', 'muhasebe.alis_faturalari.read', 'ui.sebo.alis_fatura']];
    $r = fatura_t_istek_cagri($al + ['db' => $tmp, 'dosya' => 'fatura_cikti.php', 'get' => ['sebo' => '706', 'sinif' => 'satis']]);
    $ok('yalnız alış yetkisi olan satış faturasını yazdıramaz', str_contains((string)$r['hata'], 'forbidden') && !str_contains($r['govde'], 'ÖRNEK'), (string)$r['hata']);
    $h = $sayfa([], ['admin' => false, 'perms' => ['records.read', 'muhasebe.satis_faturalari.read']]);
    $ok('köprü faturası izni olmayan yalnız bizim belgeleri görür', !str_contains($h, 'data-sebo-ref=') && str_contains($h, 'STF-'));
}

echo "\n=== 3. Yetki ve kurulum ===\n";
$gor = ['admin' => false, 'perms' => ["muhasebe.{$A}_faturalari.read", "ui.sebo.{$A}_fatura", 'records.read']];
foreach ([[$A . '_kaydet', ['sebo' => '704']], [$A . '_kaydet', []], [$A . '_sil', ['sebo' => '704']]] as [$is, $ek]) { $r = $yolla(['islem' => $is, 'csrf' => $f['csrf']] + $ek, [], $gor); $ok("yetkisiz $is: 403" . ($ek ? '' : ' (yeni)'), $r['http'] === 403, json_encode($r)); }
$r = $yolla(['islem' => $A . '_sil', 'sebo' => '705', 'damga' => 'x', 'csrf' => 'yanlis']);
$ok('CSRF yanlışsa işlem yapılmaz', empty($r['ok']) && $q("SELECT COUNT(*) n FROM fatura_{$A}_kayitlari WHERE sebo_ref = 705")[0]['n'] == 0, json_encode($r));
$h = $sayfa(['parca' => 'dz_listeler']);
$ok('seçim listeleri: kendi stok / cari kartlarımız ve köprü kartları', str_contains($h, 'id="ftDzStok"') && str_contains($h, 'id="ftDzCari"') && str_contains($h, 'id="ftDzKStok"') && str_contains($h, htmlspecialchars($k['kod'] . ' — ' . $k['ad'])));
// v755: sütun düzeni kullanıcıya kaydedilir ve ilk çizimde sunucuda uygulanır; liste parçası tek başına gelir
$d->exec('CREATE TABLE IF NOT EXISTS kullanici_tercihleri (user_id INT NOT NULL, anahtar TEXT NOT NULL, deger TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (user_id, anahtar))');
$duzen = ['genislik' => ['cari_unvan' => 333], 'sira' => ['belge_no', 'tarih'], 'gizli' => ['seri']];
$r = $yolla(['islem' => 'tercih_kaydet', 'anahtar' => "{$A}_faturalari.tablo", 'deger' => json_encode($duzen), 'csrf' => $f['csrf']]);
$h = $sayfa([]);
$ok('sütun düzeni kaydedilir; sayfa sıra, genişlik ve gizli sütunla çizilir', !empty($r['ok']) && (bool)preg_match('#<thead.*?<th[^>]*data-col="([a-z_]+)"#s', $h, $m) && $m[1] === 'belge_no' && str_contains(html_entity_decode($h), '"genislik":{"cari_unvan":333}') && str_contains($h, '#ftAlListe [data-col="seri"]{display:none}'), json_encode($r));
$r = $yolla(['islem' => 'tercih_kaydet', 'anahtar' => 'palet_fisleri.tablo', 'deger' => '{}', 'csrf' => $f['csrf']]);
$ok('sütun ayarı ucu başka sayfanın tercihine yazamaz', empty($r['ok']) && $q("SELECT COUNT(*) n FROM kullanici_tercihleri WHERE anahtar = 'palet_fisleri.tablo'")[0]['n'] == 0, json_encode($r));
$h = $sayfa(['parca' => 'liste']);
$ok('?parca=liste yalnız listeyi verir (sayfa kabuğu ve pencere yok)', str_contains($h, 'id="ftAlListe"') && !str_contains($h, '<html') && !str_contains($h, 'id="ftAlPencere"'));
$d->exec("DROP TABLE fatura_{$A}_kayitlari");
$h = $sayfa([$RF => '705', 'duzenle' => '1']);
$ok('tablo kurulmadan: sayfa çalışır, okuma penceresi gelir, Düzelt / Sil görünmez; eksik kurulum ekranda yazar', str_contains($h, 'id="ftDetay"') && !str_contains($h, 'ftDzForm') && !str_contains($h, 'data-dz-sil') && !str_contains($h, 'data-dz="1"') && str_contains($h, 'data-dz-kurulum') && str_contains($h, 'duzenle=yeni'));
$h = $sayfa(['duzenle' => 'yeni']);
$ok('tablo kurulmadan F2: aynı pencere açılır, not görünür, Kaydet kapalıdır', str_contains($h, 'id="ftDzForm"') && str_contains($h, 'data-dz-kurulum') && (bool)preg_match('#<button type="submit"[^>]* disabled>Kaydet#', $h));
$r = $yolla(['islem' => $A . '_sil', 'sebo' => '705', 'damga' => 'x', 'csrf' => $f['csrf']]);
$ok('tablo kurulmadan kayıt isteği anlaşılır hata verir', empty($r['ok']) && ($r['kod'] ?? '') === 'kurulum', json_encode($r));

echo "\n" . ($n - $kaldi) . " geçti, $kaldi kaldı\n";
exit($kaldi > 0 ? 1 : 0);
