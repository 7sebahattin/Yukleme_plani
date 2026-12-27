<?php
// scripts/sevk_irsaliye_kayit_smoke.php — Sevk İrsaliyeleri fatura ekranlarıyla aynı düzende: ekleme / düzeltme / silme, sipariş, stok ve fatura bağları (config/fatura_ikiz.php 'irsaliye')
//   php scripts/sevk_irsaliye_kayit_smoke.php   → çıkış 0 = geçti. SQLite; veri fatura_ui_e2e_setup.php (uydurma).
declare(strict_types=1);
require __DIR__ . '/_fatura_test_lib.php';
$tmp = sys_get_temp_dir() . '/sik_' . bin2hex(random_bytes(5)) . '.sqlite';
register_shutdown_function(static function () use ($tmp): void { if (is_file($tmp)) unlink($tmp); });
putenv('FATURA_E2E_DB=' . $tmp);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fatura_ui_e2e_setup.php') . ' ' . escapeshellarg($tmp) . ' ornek ayna', $ck, $kod);
$ORNEK = json_decode((string)end($ck), true) ?: [];
$n = 0; $kaldi = 0;
$ok = static function (string $ad, bool $k, mixed $ip = '') use (&$n, &$kaldi): void { $n++; if (!$k) $kaldi++; $ip = is_string($ip) ? $ip : (string)json_encode($ip, JSON_UNESCAPED_UNICODE); echo ($k ? 'PASS ' : 'FAIL ') . $ad . ($k || $ip === '' ? '' : ' :: ' . mb_substr($ip, 0, 900)) . "\n"; };
$ok('kurulum', $kod === 0 && !empty($ORNEK['irsaliye']), implode(' ', $ck));
$d = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$q = static fn(string $s): array => $d->query($s)->fetchAll();
$istek = static function (array $o) use ($tmp, $ok): array { $r = fatura_t_istek_cagri($o + ['admin' => true, 'db' => $tmp]); if ($r['hata'] !== '' && $r['hata'] !== null || preg_match('/\b(Warning|Deprecated|Notice|Fatal error)\b: /', $r['govde'])) $ok('PHP uyarısı / hatası yok', false, $r['hata'] . $r['govde']); return $r; };
$sayfa = static fn(array $g, array $o = [], string $dosya = 'sevk_irsaliyeleri.php'): string => $istek($o + ['dosya' => $dosya, 'get' => $g])['govde'];
$form = static function (array $g) use ($sayfa): array {
    $h = $sayfa(['parca' => 'detay'] + $g); $x = new DOMDocument(); @$x->loadHTML('<?xml encoding="utf-8"?>' . $h); $p = new DOMXPath($x); $f = []; $s = [];
    foreach ($p->query('//form//*[@name]') as $e) {
        $ad = $e->getAttribute('name'); if ($ad === 'ftAlSekme') continue;
        if ($e->nodeName === 'select') { $o = $p->query('.//option[@selected]', $e)->item(0) ?? $p->query('.//option', $e)->item(0); $f[$ad] = $o ? $o->getAttribute('value') : ''; }
        elseif ($e->nodeName === 'textarea') $f[$ad] = $e->textContent;
        elseif ($e->getAttribute('type') !== 'checkbox' || $e->hasAttribute('checked')) $f[$ad] = $e->getAttribute('value');
    }
    foreach ($p->query('//tbody[@data-dz-govde]/tr') as $t) {
        $r = ['kart' => $t->getAttribute('data-kart'), 'eski' => $t->getAttribute('data-eski'), 'kaynak' => $t->getAttribute('data-kaynak')];
        foreach ($p->query('.//*[@data-dz]', $t) as $e) $r[$e->getAttribute('data-dz')] = $e->getAttribute('value');
        if ($r['urun'] . $r['miktar'] !== '') $s[] = $r;
    }
    return [$f, $s, $h];
};
$yolla = static function (array $f, ?array $s = null, array $o = []) use ($istek): array {
    if ($s !== null) $f['satirlar'] = json_encode($s, JSON_UNESCAPED_UNICODE);
    $r = $istek($o + ['dosya' => 'fatura_kaydet.php', 'post' => $f, 'server' => ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json']]);
    return (json_decode($r['govde'], true) ?: ['ham' => $r['govde']]) + ['http' => $r['kod']];
};
$belge = static fn(int $id): array => $q("SELECT * FROM fatura_belgeler WHERE id = $id")[0] ?? [];
$satirlar = static fn(int $id): array => $q("SELECT * FROM fatura_satirlar WHERE belge_id = $id ORDER BY sira, id");
$damga = static fn(string $h): array => preg_match('#data-damga="([^"]*)" data-no="[^"]*" data-adim="(\w+)"#', $h, $m) ? [$m[1], $m[2]] : ['', ''];
$satirHtml = static fn(string $h, int $id): string => preg_match('#<tr\b[^>]*data-id="' . $id . '".*?</tr>#s', $h, $m) ? $m[0] : '';
$hucre = static fn(string $tr, string $k): ?string => preg_match('#<td[^>]*data-col="' . $k . '"[^>]*>(.*?)</td>#s', $tr, $m) ? trim(html_entity_decode(strip_tags($m[1]))) : null;
$kid = (int)$ORNEK['kart']['Domates (Salkım)']; $k = $q("SELECT id, kod, ad FROM stok_kartlar WHERE id = $kid")[0]; $market = (int)$ORNEK['cari']['Örnek Market A.Ş.']; $c = $q("SELECT id, kod, unvan FROM cari_kartlar WHERE id = $market")[0];
$urun = $k['kod'] . ' — ' . $k['ad']; $cariAd = $c['kod'] . ' — ' . $c['unvan'];
$stok = static fn(): float => (float)$q("SELECT COALESCE(SUM(miktar), 0) m FROM stok_hareketler WHERE kart_id = $kid")[0]['m'];
$cariSay = static fn(): int => (int)$q('SELECT COUNT(*) n FROM cari_hareketler')[0]['n'];
$sebo = static fn(): string => implode(',', array_map(static fn(array $t): string => $t['name'] . ':' . $q('SELECT COUNT(*) n FROM ' . $t['name'])[0]['n'], $q("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'sebo_%' ORDER BY name"))); $se0 = $sebo();

echo "\n=== 1. Yeni irsaliye ===\n";
[$f, $s, $h] = $form(['duzenle' => 'yeni']);
$ok('F2 aynı pencereyi açar: bugünün tarihi, boş ürün satırı, irsaliyenin alanları; ödeme, vade, tevkifat ve karşı program adı yok', ($f['islem'] ?? '') === 'irsaliye_kaydet' && ($f['tarih'] ?? '') === date('Y-m-d') && $s === [] && substr_count($h, 'data-dz-satir ') >= 1
    && !array_diff(['cari_ara', 'belge_no', 'depo', 'sevk_adresi', 'plaka', 'sofor', 'brut_kg', 'net_kg', 'kap_adedi', 'aciklama'], array_keys($f)) && !isset($f['vade'], $f['tevkifat_id'], $f['iade'], $f['irsaliye_no']) && !preg_match('/SEBO|fatura/iu', trim(strip_tags(preg_replace('#<[^>]*>#', ' ', $h)))), [array_keys($f), trim((string)preg_replace('/\s+/', ' ', strip_tags($h)))]);
$ok('satırda ürün, miktar, birim, lot, brüt / net kg, kap, fiyat, iskonto, KDV, parça ve açıklama yazılabilir', (bool)preg_match('#<tbody data-dz-govde.*?</tr>#s', $h, $m) && !array_diff(['urun', 'miktar', 'birim', 'lot', 'brut_kg', 'net_kg', 'kap_adedi', 'fiyat', 'isk1', 'isk2', 'isk3', 'kdv_oran', 'parca', 'aciklama'], preg_match_all('/data-dz="([a-z0-9_]+)"/', $m[0], $m2) ? $m2[1] : []), $m2[1] ?? []);
if (($f['depo'] ?? '') === '') $f['depo'] = 'Merkez Depo';
$sa = ['kart' => '', 'eski' => '', 'kaynak' => '', 'urun' => $urun, 'miktar' => '500', 'birim' => 'KG', 'lot' => 'L-7', 'brut_kg' => '520', 'net_kg' => '500', 'kap_adedi' => '25', 'fiyat' => '', 'isk1' => '', 'isk2' => '', 'isk3' => '', 'kdv_oran' => '', 'parca' => '', 'aciklama' => 'satır notu'];
$st0 = $stok(); $ca0 = $cariSay();
$r = $yolla($f, [$sa]);
$ok('cari boşsa kaydedilmez, kutusu işaretlenir', $r['http'] === 422 && isset($r['alanlar']['cari_ara']), $r);
$f = ['cari_ara' => $cariAd, 'belge_no' => '', 'sevk_adresi' => 'Deneme Mah. 1', 'plaka' => '00 tst 002', 'sofor' => 'Deneme Şoför', 'brut_kg' => '1.520', 'net_kg' => '1500', 'kap_adedi' => '25', 'aciklama' => 'irsaliye notu'] + $f;
$x = $sa; $x['miktar'] = 'abc'; $x['lot'] = 'L-8'; $x['net_kg'] = '1,5'; $r = $yolla($f, [$x]);
$ok('hatalı miktar ve kilo: kaydedilmez, kutuları işaretlenir', $r['http'] === 422 && isset($r['satir_hatalari']['0']['miktar'], $r['satir_hatalari']['0']['net_kg']) && $stok() === $st0, $r);
$r = $yolla($f, [$sa]); $id = (int)($r['id'] ?? 0); $b = $belge($id); $sr = $satirlar($id);
$ok('fiyatsız satırla kaydedilir; irsaliye numarası kendi serimizden gelir', !empty($r['ok']) && ($b['tur'] ?? '') === 'irsaliye' && (bool)preg_match('/^[A-Z]{3}\d{13}$/', (string)$b['fatura_no']) && count($sr) === 1 && (float)$b['genel_toplam'] === 0.0, [$r, $b]);
$ok('başlık alanları yerinde: sevk adresi, plaka, şoför, brüt 1.520 / net 1.500 kg, 25 kap, açıklama', ($b['sevk_adresi'] ?? '') === 'DENEME MAH. 1' && $b['plaka'] === '00 TST 002' && $b['sofor_adi'] === 'DENEME ŞOFÖR' && (float)$b['brut_kg'] === 1520.0 && (float)$b['net_kg'] === 1500.0 && (int)$b['kap_adedi'] === 25 && $b['aciklama'] === 'İRSALİYE NOTU', $b);
$ok('satır alanları yerinde: lot, brüt / net kg, kap, açıklama', $sr[0]['lot'] === 'L-7' && (float)$sr[0]['brut_kg'] === 520.0 && (float)$sr[0]['net_kg'] === 500.0 && (int)$sr[0]['kap_adedi'] === 25 && str_contains((string)$sr[0]['aciklama'], 'SATIR NOTU'), $sr);
$ok('stok bir kez 500 düşer; cari harekete yazılmaz', abs($stok() - $st0 + 500) < .001 && $cariSay() === $ca0, [$st0, $stok(), $cariSay() - $ca0]);
$r2 = $yolla($f, [$sa]);
$ok('aynı istek iki kez giderse ikinci irsaliye açılmaz', (int)($r2['id'] ?? 0) === $id && !empty($r2['tekrar']) && abs($stok() - $st0 + 500) < .001, $r2);

echo "\n=== 2. Liste, okuma penceresi, çıktılar ===\n";
$h = $sayfa([]); $tr = $satirHtml($h, $id);
$ok('liste satırı: 500 KG, faturalanan boş, kalan 500 KG, "Faturalanmadı", plaka, kilolar; fiyatsız tutar boş (0,00 yazmaz)', $hucre($tr, 'miktar') === '500 KG' && $hucre($tr, 'faturalanan') === '' && $hucre($tr, 'kalan_miktar') === '500 KG' && $hucre($tr, 'fatura_durum') === 'Faturalanmadı' && $hucre($tr, 'plaka') === '00 TST 002' && $hucre($tr, 'brut_kg') === '1520' && $hucre($tr, 'net') === '', $tr);
$liste = substr($h, (int)strpos($h, 'id="ftAlListe"'), 60000); $ok('listede karşı program adı geçmez; fatura belgesi listelenmez', str_contains($liste, 'IRS') && !preg_match('/SEBO/u', strip_tags(explode('<nav', $liste)[0])) && !str_contains($h, 'STF-') && !str_contains($h, 'data-sebo-ref'));
$ho = $sayfa(['id' => (string)$id, 'parca' => 'detay']);
$ok('okuma penceresi: başlık ve satır alanları, Ekle, Düzelt ve İptal düğmeleri, Faturalaştır bağlantısı', str_contains($ho, 'DENEME MAH. 1') && str_contains($ho, '00 TST 002') && str_contains($ho, 'L-7') && str_contains($ho, 'data-dz-ac') && str_contains($ho, 'data-dz-ekle') && str_contains($ho, 'data-ft-modal="iptal"') && str_contains($ho, 'satis_faturalari.php?yeni=1&amp;tur=satis&amp;kaynak=' . $id), strip_tags($ho));
$csv = $istek(['dosya' => 'fatura_cikti.php', 'get' => ['sinif' => 'irsaliye', 'bicim' => 'csv']])['govde'];
$ok('CSV: irsaliye sütunları ve satırı', str_contains($csv, 'Kalan Miktar') && str_contains($csv, '00 TST 002') && str_contains($csv, '500 KG'), substr($csv, 0, 900));
$xl = $istek(['dosya' => 'fatura_cikti.php', 'get' => ['sinif' => 'irsaliye', 'bicim' => 'xlsx']]);
$ok('Excel dosyası iner', $xl['kod'] === 200 && str_starts_with($xl['govde'], 'PK'), $xl['kod']);
$yl = $istek(['dosya' => 'fatura_cikti.php', 'get' => ['sinif' => 'irsaliye', 'bicim' => 'liste']])['govde'];
$ok('liste çıktısı: Sevk İrsaliyeleri başlığı ve satır', str_contains($yl, 'Sevk İrsaliyeleri') && str_contains($yl, '00 TST 002'), strip_tags($yl));

echo "\n=== 3. Düzeltme ===\n";
[$eskiF, $eskiS] = $form(['id' => (string)$id, 'duzenle' => '1']);   // aynı irsaliye iki pencerede açık
[$f, $s, $h] = $form(['id' => (string)$id, 'duzenle' => '1']);
$ok('kayıtlı değerler pencereye geri gelir', $f['sevk_adresi'] === 'DENEME MAH. 1' && $f['plaka'] === '00 TST 002' && $f['sofor'] === 'DENEME ŞOFÖR' && in_array($f['brut_kg'], ['1520', '1.520'], true) && $f['kap_adedi'] === '25' && $s[0]['lot'] === 'L-7' && $s[0]['net_kg'] === '500' && $s[0]['kap_adedi'] === '25' && $s[0]['fiyat'] === '' && $s[0]['aciklama'] === 'SATIR NOTU', [$f, $s]);
$no = $belge($id)['fatura_no'];
$s[0]['miktar'] = '300'; $s[0]['fiyat'] = '10'; $s[0]['kdv_oran'] = '1'; $f['plaka'] = '00 TST 003';
$r = $yolla($f, $s); $yeni = (int)($r['id'] ?? 0); $b = $belge($yeni); $h = $sayfa([]);
$ok('düzeltilir: aynı numara, stok 300 düşmüş, eski belge iptal ve listede yalnız yenisi', !empty($r['ok']) && $yeni !== $id && $b['fatura_no'] === $no && $belge($id)['durum'] === 'iptal' && abs($stok() - $st0 + 300) < .001 && $satirHtml($h, $yeni) !== '' && $satirHtml($h, $id) === '' && $b['plaka'] === '00 TST 003', [$r, $stok() - $st0]);
$ok('fiyat girilince tutar listede: 3.000,00 + %1 KDV', $hucre($satirHtml($h, $yeni), 'net') === '3.030,00' || $hucre($satirHtml($h, $yeni), 'matrah') === '3.000,00', $satirHtml($h, $yeni));
$r = $yolla($eskiF, $eskiS);
$ok('eski pencereden ikinci kayıt reddedilir', empty($r['ok']), $r);
$baska = (int)$ORNEK['satis']; $r = $yolla(['islem' => 'irsaliye_sil', 'id' => (string)$baska, 'damga' => 'x', 'csrf' => $f['csrf']]);
$ok('irsaliye ucu satış faturasını silemez', empty($r['ok']) && $belge($baska)['durum'] === 'gecerli', $r);
$r = $yolla(['islem' => 'irsaliye_sil', 'sebo' => '703', 'damga' => 'x', 'csrf' => $f['csrf']]);
$ok('irsaliye ucu köprü faturasına dokunmaz', empty($r['ok']) && $sebo() === $se0, $r);

echo "\n=== 4. Sipariş → irsaliye ===\n";
$sip = (int)$ORNEK['siparis'];
[$f, $s, $h] = $form(['duzenle' => 'yeni', 'kaynak' => (string)$sip]);
$ok('siparişteki "İrsaliye oluştur" aynı pencereyi aynı satırlarla açar', (static function () use ($sayfa, $sip): bool {
    $al = static fn(array $g): array => preg_match('#<form[^>]*id="ftDzForm".*?</form>#s', $sayfa($g), $m) ? (preg_match_all('/name="((?!istek_|csrf)[^"]+)"[^>]*?value="([^"]*)"/', $m[0], $n, PREG_SET_ORDER) ? array_map(static fn(array $x): string => $x[1] . '=' . $x[2], $n) : []) : [];
    $eski = $al(['yeni' => '1', 'tur' => 'irsaliye', 'kaynak' => (string)$sip]); $yeni = $al(['duzenle' => 'yeni', 'kaynak' => (string)$sip]);
    return count($eski) > 10 && $eski === $yeni;
})());
$ok('cari ve kalan satırlar dolu gelir (Domates 600 KG, Kasa 100)', str_contains($f['cari_ara'] ?? '', $c['unvan']) && count($s) === 2 && str_replace('.', '', $s[0]['miktar']) === '600' && $s[1]['miktar'] === '100' && (int)$s[0]['kaynak'] > 0, [$f, $s]);
if (($f['depo'] ?? '') === '') $f['depo'] = 'Merkez Depo';
$x = $s; $x[0]['miktar'] = '700'; $r = $yolla($f, $x);
$ok('siparişte kalandan fazlası kabul edilmez', empty($r['ok']) && abs($stok() - $st0 + 300) < .001, $r);
$sk = (int)$s[0]['kaynak']; $s[0]['miktar'] = '250'; $r = $yolla($f, [$s[0]]); $si = (int)($r['id'] ?? 0);
$ok('irsaliye siparişe bağlı kaydedilir; siparişin karşılananı 650 KG olur', !empty($r['ok']) && (int)$satirlar($si)[0]['kaynak_satir_id'] === $sk && str_contains($sayfa(['id' => (string)$sip], [], 'alinan_siparis_fisleri.php'), 'ft-kalan--acik">350 kg'), [$r, $satirlar($si)]);
[$f, $s] = $form(['id' => (string)$si, 'duzenle' => '1']); $s[0]['miktar'] = '600'; $r = $yolla($f, $s); $si2 = (int)($r['id'] ?? 0);
$ok('düzeltince sipariş bağı korunur, kendi miktarı kalana geri sayılır (600 KG olur)', !empty($r['ok']) && (int)$satirlar($si2)[0]['kaynak_satir_id'] === $sk && (float)$satirlar($si2)[0]['miktar'] === 600.0, [$r, $satirlar($si2)]);

echo "\n=== 5. İrsaliye → fatura ===\n";
$st1 = $stok();
$fr = fatura_kaydet($d, fatura_t_istek('satis', [['kart_id' => (string)$kid, 'miktar' => '100', 'birim_fiyat' => '10', 'kdv_orani' => '1', 'kaynak_satir_id' => (string)$satirlar($yeni)[0]['id']]], ['cari_id' => (string)$market, 'stok_etkisi' => '1']), 1); $fid = (int)($fr['id'] ?? 0);
$ok('irsaliyeden kesilen fatura stoku ikinci kez düşmez', !empty($fr['ok']) && abs($stok() - $st1) < .001, [$fr, $stok() - $st1]);
$tr = $satirHtml($h = $sayfa([]), $yeni);
$ok('liste: Kısmen faturalandı, faturalanan 100 KG, kalan 200 KG', $hucre($tr, 'fatura_durum') === 'Kısmen faturalandı' && $hucre($tr, 'faturalanan') === '100 KG' && $hucre($tr, 'kalan_miktar') === '200 KG' && !str_contains($tr, 'data-dz="1"'), $tr);
$ok('fatura durumu süzgeci: kısmi yalnız bu irsaliyeyi, bekleyen onu göstermez', $satirHtml($sayfa(['sd' => 'kismi']), $yeni) !== '' && $satirHtml($sayfa(['sd' => 'kismi']), $si2) === '' && $satirHtml($sayfa(['sd' => 'bekleyen']), $si2) !== '');
[$f, , $h] = $form(['id' => (string)$yeni, 'duzenle' => '1']);
$ok('faturalanan irsaliye düzeltmeye açılmaz, okuma penceresi gelir', !str_contains($h, 'ftDzForm') && str_contains($h, 'id="ftDetay"'), strip_tags($h));
$r = $yolla(['islem' => 'irsaliye_sil', 'id' => (string)$yeni, 'damga' => $damga($h)[0] ?: 'x', 'csrf' => $eskiF['csrf']]);
$ok('faturalanan irsaliye silinemez', empty($r['ok']) && $belge($yeni)['durum'] === 'gecerli' && abs($stok() - $st1) < .001, $r);
$ir = fatura_iptal($d, $fid, 'deneme', 1);
[$f, $s, $h] = $form(['id' => (string)$yeni, 'duzenle' => '1']);
$ok('fatura iptal edilince irsaliye yeniden düzeltilebilir', !empty($ir['ok']) && str_contains($h, 'ftDzForm') && count($s) === 1, [$ir, strip_tags($h)]);

echo "\n=== 6. İki adımlı Sil ===\n";
$st2 = $stok(); [$dm, $adim] = $damga($h);   // Sil düğmesi düzeltme penceresinde
$r = $yolla(['islem' => 'irsaliye_sil', 'id' => (string)$yeni, 'damga' => $dm, 'csrf' => $f['csrf']]); $h = $sayfa(['id' => (string)$yeni, 'parca' => 'detay']);
$ok('ilk Sil iptal eder: stok geri gelir, listede kalır', $adim === 'iptal' && !empty($r['ok']) && abs($stok() - $st2 - 300) < .001 && $satirHtml($sayfa([]), $yeni) !== '' && $damga($h)[1] === 'kaldir', [$r, $stok() - $st2]);
$r = $yolla(['islem' => 'irsaliye_sil', 'id' => (string)$yeni, 'damga' => $damga($h)[0], 'csrf' => $f['csrf']]);
$ok('ikinci Sil listeden kaldırır; belge kaydı durur', !empty($r['ok']) && $satirHtml($sayfa([]), $yeni) === '' && $belge($yeni) !== [], $r);

echo "\n=== 7. Yetki, sütun ayarı, kurulum ===\n";
$gor = ['admin' => false, 'perms' => ['muhasebe.sevk_irsaliyeleri.read', 'records.read']];
$ok('yalnız okuma yetkisi: liste açılır, Ekle yok', str_contains($h = $sayfa([], $gor), 'id="ftAlListe"') && !str_contains($h, 'data-yeni-belge'));
foreach ([['irsaliye_kaydet', []], ['irsaliye_kaydet', ['id' => (string)$si2]], ['irsaliye_sil', ['id' => (string)$si2]]] as [$is, $ek]) { $r = $yolla(['islem' => $is, 'csrf' => $f['csrf']] + $ek, [], $gor); $ok("yetkisiz $is: 403" . ($ek ? '' : ' (yeni)'), $r['http'] === 403, $r); }
$r = fatura_t_istek_cagri(['db' => $tmp, 'dosya' => 'fatura_cikti.php', 'get' => ['sinif' => 'irsaliye', 'bicim' => 'csv'], 'admin' => false, 'perms' => ['records.read', 'reports.export', 'muhasebe.alis_faturalari.read']]);
$ok('yalnız alış yetkisi olan irsaliye listesini indiremez', str_contains((string)$r['hata'], 'forbidden') && !str_contains($r['govde'], 'TST'), $r['hata']);
$r = $yolla(['islem' => 'irsaliye_sil', 'id' => (string)$si2, 'damga' => 'x', 'csrf' => 'yanlis']);
$ok('CSRF yanlışsa işlem yapılmaz', empty($r['ok']) && $belge($si2)['durum'] === 'gecerli', $r);
$r = $yolla(['islem' => 'tercih_kaydet', 'anahtar' => 'sevk_irsaliyeleri.tablo', 'deger' => json_encode(['genislik' => ['plaka' => 222], 'sira' => ['belge_no', 'tarih'], 'gizli' => ['seri']]), 'csrf' => $f['csrf']]); $h = $sayfa([]);
$ok('sütun düzeni kullanıcıya kaydedilir ve sayfa onunla çizilir', !empty($r['ok']) && (bool)preg_match('#<thead.*?<th[^>]*data-col="([a-z_]+)"#s', $h, $m) && $m[1] === 'belge_no' && str_contains(html_entity_decode($h), '"plaka":222') && str_contains($h, '#ftAlListe [data-col="seri"]{display:none}'), $r);
$ok('köprü tablolarına hiçbir şey yazılmadı', $sebo() === $se0);
$d->exec('DROP TABLE fatura_irsaliye_kayitlari');
$h = $sayfa(['id' => (string)$si2, 'duzenle' => '1']);
$ok('tablo kurulmadan: liste ve okuma penceresi çalışır, Düzelt / Sil görünmez', str_contains($h, 'id="ftDetay"') && str_contains($h, 'id="ftAlListe"') && !str_contains($h, 'ftDzForm') && !str_contains($h, 'data-dz-sil') && !str_contains($h, 'data-dz="1"'));
$ok('tablo kurulmadan: Ekle ve siparişten irsaliye bugünkü formla çalışmayı sürdürür', (bool)preg_match('#href="sevk_irsaliyeleri\.php\?yeni=1[^"]*" data-yeni-belge#', $h) && str_contains($g = $sayfa(['yeni' => '1', 'kaynak' => (string)$sip]), 'id="ftForm"') && str_contains($g, 'value="irsaliye"'));
$r = $yolla(['islem' => 'irsaliye_sil', 'id' => (string)$si2, 'damga' => 'x', 'csrf' => $f['csrf']]);
$ok('tablo kurulmadan silme isteği hiçbir şeyi değiştirmez', empty($r['ok']) && $belge($si2)['durum'] === 'gecerli', $r);

echo "\n" . ($n - $kaldi) . " geçti, $kaldi kaldı\n";
exit($kaldi > 0 ? 1 : 0);
