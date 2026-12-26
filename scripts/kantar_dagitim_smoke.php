<?php
// =========================================================
// scripts/kantar_dagitim_smoke.php — Mal Kabul: brütü gruplara kasaya / palete göre dağıtma seçimi (v728)
//   php scripts/kantar_dagitim_smoke.php      → çıkış kodu 0 = hepsi geçti
// Kapsam: kantar_grup_dist kuralı (iki seçim, elle brüt, 0 kasa / 0 palet, özel dara) · formdaki hesap (assets/kantar-dagit.js, node) ile BİREBİR eşitlik ·
// kolon YOKKEN sayfalar çalışır ve kasaya göre sayar · migrate → kaydet / düzenle / detay / rapor / stok aynı seçimi kullanır. Canlı DB'ye dokunmaz.
// =========================================================
require_once __DIR__ . '/_stok_test_lib.php';
require_once __DIR__ . '/_kantar_test_lib.php';
require_once dirname(__DIR__) . '/config/kantar_alanlari_core.php';
$db = db();
$IS_ADMIN = true; $UID = 1;
kk_kur($db);
// stok.php'nin okuduğu yükleme tabloları (boş)
$db->exec("CREATE TABLE IF NOT EXISTS loading_records (id INTEGER PRIMARY KEY, type TEXT, tarih TEXT, firma TEXT, bolge TEXT, parti_no TEXT, cikis_nedeni TEXT)");
$db->exec("CREATE TABLE IF NOT EXISTS loading_pallets (id INTEGER PRIMARY KEY, loading_record_id INT, urun_cinsi TEXT, depo TEXT, brut_kg REAL, dara_kg REAL, net_kg REAL)");

$g = static fn(string $ad, int $kasa, int $palet, float $brut = 0, float $kd = 0, float $pd = 0): array
    => ['grup_adi' => $ad, 'kasa_adedi' => $kasa, 'palet_sayisi' => $palet, 'brut_kg' => $brut, 'kasa_dara_kg' => $kd, 'palet_dara_kg' => $pd];
$brut = static fn(array $gr, float $b, string $d): array => array_map(static fn($r) => round($r['brut_kg'], 6), kantar_grup_dist($gr, $b, 0, 0, $d));

echo "=== 1. Kural ===\n";
$AB = [$g('A', 300, 2), $g('B', 100, 2)];
ok('kasaya göre: 300/100 kasa → 4000 kg = 3000 + 1000', $brut($AB, 4000, 'kasa') === [3000.0, 1000.0]);
ok('palete göre: 2/2 palet → 4000 kg = 2000 + 2000', $brut($AB, 4000, 'palet') === [2000.0, 2000.0]);
ok('seçim verilmezse kasaya göre', kantar_grup_dist($AB, 4000, 0, 0) === kantar_grup_dist($AB, 4000, 0, 0, 'kasa'));
ok('elle brüt havuzdan düşülür, kalanı seçime göre', $brut([$g('A', 300, 2, 1000), $g('B', 100, 1), $g('C', 100, 3)], 4000, 'palet') === [1000.0, 750.0, 2250.0]);
ok('palete göre seçili ama hiç palet yok → kasaya göre (kilo kaybolmaz)', $brut([$g('A', 300, 0), $g('B', 100, 0)], 4000, 'palet') === [3000.0, 1000.0]);
ok('kasaya göre seçili ama hiç kasa yok → palete göre', $brut([$g('A', 0, 1), $g('B', 0, 3)], 4000, 'kasa') === [1000.0, 3000.0]);
ok('yalnız elle brütlü grupta palet varsa: kalan gruplar kasaya göre', $brut([$g('A', 10, 5, 1000), $g('B', 100, 0), $g('C', 300, 0)], 5000, 'palet') === [1000.0, 1000.0, 3000.0]);
ok('ikisi de 0: dağıtılmaz (0 kg), etiket boş', $brut([$g('A', 0, 0)], 4000, 'kasa') === [0.0] && kantar_grup_birim([$g('A', 0, 0)], 'palet') === '' && kantar_dagitim_etiket([$g('A', 0, 0)], 'palet') === '');
ok('hepsi elle: etiket boş', kantar_dagitim_etiket([$g('A', 5, 1, 100)], 'kasa') === '');
ok('etiketler', kantar_dagitim_etiket($AB, 'kasa') === 'kasaya göre' && kantar_dagitim_etiket($AB, 'palet') === 'palete göre'
    && kantar_dagitim_etiket([$g('A', 5, 0)], 'palet') === 'kasaya göre (palet sayısı yok)' && kantar_dagitim_etiket([$g('A', 0, 5)], 'kasa') === 'palete göre (kasa sayısı yok)');
$d = kantar_grup_dist([$g('A', 100, 2, 0, 2.0, 0), $g('B', 100, 2)], 4000, 1.5, 25);
ok('özel dara: biri doluysa öteki 0 sayılır (100×2 + 2×0); genel dara diğerinde (100×1,5 + 2×25)', $d[0]['dara_kg'] === 200.0 && $d[1]['dara_kg'] === 200.0 && $d[0]['net_kg'] === 1800.0, json_encode($d));
ok('tanınmayan / boş / eksik seçim = kasa', kantar_dagitim([]) === 'kasa' && kantar_dagitim(['grup_dagitim' => '']) === 'kasa' && kantar_dagitim(['grup_dagitim' => 'x']) === 'kasa' && kantar_dagitim(['grup_dagitim' => 'palet']) === 'palet');

echo "\n=== 2. Formdaki hesap = sunucudaki hesap ===\n";
if (trim((string)shell_exec('command -v node')) === '') {
    echo "node yok — ATLANDI\n";
} else {
    mt_srand(728);
    $ornek = [];
    for ($i = 0; $i < 400; $i++) {
        $gr = [];
        for ($k = mt_rand(1, 5); $k > 0; $k--) {
            $gr[] = $g('G' . $k, mt_rand(0, 2) ? mt_rand(1, 700) : 0, mt_rand(0, 2) ? mt_rand(1, 20) : 0, mt_rand(0, 4) ? 0 : mt_rand(1, 90000) / 10,
                mt_rand(0, 3) ? 0 : mt_rand(1, 3000) / 1000, mt_rand(0, 3) ? 0 : mt_rand(1, 300) / 10);
        }
        $ornek[] = ['g' => $gr, 'brut' => mt_rand(0, 300000) / 10, 'kdu' => mt_rand(0, 3000) / 1000, 'pdu' => mt_rand(0, 300) / 10, 'd' => mt_rand(0, 1) ? 'palet' : 'kasa'];
    }
    $php = array_map(static fn($o) => ['birim' => kantar_grup_birim($o['g'], $o['d']),
        's' => array_map(static fn($r) => [$r['brut_kg'], $r['dara_kg'], $r['net_kg'], $r['is_manual']], kantar_grup_dist($o['g'], $o['brut'], $o['kdu'], $o['pdu'], $o['d']))], $ornek);
    $giris = tempnam(sys_get_temp_dir(), 'kd');
    file_put_contents($giris, json_encode($ornek, JSON_PRESERVE_ZERO_FRACTION));
    $kod = 'const K=require(process.argv[1]),o=JSON.parse(require("fs").readFileSync(process.argv[2],"utf8"));console.log(JSON.stringify(o.map(x=>{const r=K.hesapla(x.g.map(g=>({palet:g.palet_sayisi,kasa:g.kasa_adedi,brut:g.brut_kg,kasaDara:g.kasa_dara_kg,paletDara:g.palet_dara_kg})),x.brut,x.kdu,x.pdu,x.d);return{birim:r.birim,s:r.satirlar.map(s=>[s.brut,s.dara,s.net,s.elle])}})))';
    $js = json_decode((string)shell_exec('node -e ' . escapeshellarg($kod) . ' ' . escapeshellarg($ROOT . '/assets/kantar-dagit.js') . ' ' . escapeshellarg($giris) . ' 2>&1'), true);
    @unlink($giris);
    $fark = null;
    foreach ($php as $i => $p) if (!isset($js[$i]) || $js[$i] != $p) { $fark = $i; break; }
    ok('400 rastgele fiş: brüt / dara / net / dağıtım birebir aynı', is_array($js) && count($js) === 400 && $fark === null, json_encode([$ornek[$fark ?? 0], $php[$fark ?? 0], $js[$fark ?? 0] ?? null]));
}

echo "\n=== 3. Kolon YOKKEN (migrate kartına basılmadan) ===\n";
$JSON = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
$PERMS_K = ['kantar.read', 'kantar.create', 'kantar.edit', 'reports.read', 'reports.export', 'records.read', 'stok.read'];
$istek = static fn(array $s): array => kk_istek($s + ['perms' => $PERMS_K]);
$post = static fn(array $ek = []): array => $ek + ['csrf' => 'test-csrf-belirteci', 'giris_tarih' => '2026-11-20', 'firma_adi' => 'Dağıtım Firma', 'malin_cinsi' => 'Domates (Salkım)', 'depo' => 'Merkez Depo', 'tartim1' => '4000', 'tartim2' => '0',
    'gruplar' => [['grup_adi' => 'ALFA', 'palet_sayisi' => '2', 'kasa_adedi' => '300'], ['grup_adi' => 'BETA', 'palet_sayisi' => '2', 'kasa_adedi' => '100']]];
$kaydet = static function (array $p) use ($istek, $JSON): int {
    $r = $istek(['dosya' => 'kantar_create.php', 'post' => $p, 'server' => ['REQUEST_METHOD' => 'POST'] + $JSON]);
    $j = json_decode((string)preg_replace('/^.*?(\{"ok".*)$/s', '$1', $r['govde']), true);
    if (empty($j['id'])) echo '  ! ' . $r['hata'] . ' ' . mb_substr($r['govde'], -300) . "\n";
    return (int)($j['id'] ?? 0);
};
// Metin olarak sayfa: etiketler atılır, boşluklar tekilleştirilir
$metin = static fn(string $h): string => trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)preg_replace('#<(script|style)\b.*?</\1>#s', ' ', str_replace('<', ' <', $h))))));
// Gruplandırma tablosundan firma → brüt (ekranda yazan kilo)
$detay = static function (int $id) use ($istek, $metin): array {
    $r = $istek(['dosya' => 'kantar_view.php', 'get' => ['id' => (string)$id]]);
    $t = $metin($r['govde']);
    $o = ['hata' => $r['hata'], 'metin' => $t];
    foreach (['ALFA', 'BETA'] as $f) $o[$f] = preg_match('/' . $f . ' ham giriş · MERKEZ DEPO \d+ \d+ ([\d.]+)/u', $t, $m) ? $m[1] : null;
    return $o;
};
$rapor = static function (string $firma) use ($istek, $metin): array {
    $r = $istek(['dosya' => 'kantar_raporu.php', 'get' => ['firma' => $firma, 'tarih_bas' => '2026-11-01', 'tarih_bit' => '2026-11-30']]);
    return [$r['hata'], $metin($r['govde'])];
};
ok('kolon yok', !in_array('grup_dagitim', kantar_alanlari_mevcut($db, true), true));
$r = $istek(['dosya' => 'kantar.php']);
ok('form: seçim kapalı, Kasaya göre işaretli, eksik alan notunda adı var', $r['hata'] === null && preg_match('/name="grup_dagitim" value="kasa" checked disabled/', $r['govde']) && preg_match('/name="grup_dagitim" value="palet" disabled/', $r['govde'])
    && str_contains($r['govde'], 'Kasaya / palete göre dağıtım seçimi için veritabanı güncellemesi gerekli'), (string)$r['hata']);
$id0 = $kaydet($post(['grup_dagitim' => 'palet']));
$v = $detay($id0);
ok('kayıt çalışır; detay kasaya göre (3.000 / 1.000)', $id0 > 0 && $v['hata'] === null && $v['ALFA'] === '3.000' && $v['BETA'] === '1.000' && str_contains($v['metin'], 'Brüt kasaya göre dağıtıldı'), json_encode($v, JSON_UNESCAPED_UNICODE));
[$h, $t] = $rapor('ALFA');
ok('kantar raporu kolon yokken çalışır', $h === null && str_contains($t, '3.000'), $h . ' ' . mb_substr($t, 0, 1500));
$r = $istek(['dosya' => 'stok.php', 'get' => ['firma' => 'ALFA']]);
ok('stok sayfası kolon yokken çalışır', $r['hata'] === null && str_contains($metin($r['govde']), '3.000'), $r['hata'] . ' ' . mb_substr($metin($r['govde']), 0, 1500));

echo "\n=== 4. Kolon eklendikten sonra ===\n";
$m1 = array_column(kantar_alanlari_migrate($db), 'durum', 'tablo'); $m2 = array_column(kantar_alanlari_migrate($db), 'durum', 'tablo');
ok('migrate ekler, ikinci basışta dokunmaz', ($m1['kantar_fisleri.grup_dagitim'] ?? '') === 'olusturuldu' && array_unique(array_values($m2)) === ['var'], json_encode([$m1, $m2]));
$secim = static fn(int $id): string => (string)$db->query("SELECT grup_dagitim FROM kantar_fisleri WHERE id = $id")->fetchColumn();
ok('eski fiş kasaya göre sayılır', $secim($id0) === 'kasa' && $detay($id0)['ALFA'] === '3.000');
$r = $istek(['dosya' => 'kantar.php']);
ok('yeni fiş: seçim açık, Kasaya göre işaretli, uyarı yok', preg_match('/name="grup_dagitim" value="kasa" checked>/', $r['govde']) && preg_match('/name="grup_dagitim" value="palet">/', $r['govde']) && !str_contains($r['govde'], 'mk-kal-uyari'));
$id1 = $kaydet($post(['grup_dagitim' => 'palet', 'giris_tarih' => '2026-11-21']));
$v = $detay($id1);
ok('palete göre kaydedilir; detay 2.000 / 2.000', $secim($id1) === 'palet' && $v['ALFA'] === '2.000' && $v['BETA'] === '2.000' && str_contains($v['metin'], 'Brüt palete göre dağıtıldı'), json_encode($v, JSON_UNESCAPED_UNICODE));
[$h, $t] = $rapor('ALFA');
ok('kantar raporu: iki fiş 3.000 + 2.000 = 5.000', $h === null && str_contains($t, '2.000') && str_contains($t, '5.000'), $h . ' ' . mb_substr($t, 0, 1500));
$r = $istek(['dosya' => 'stok.php', 'get' => ['firma' => 'ALFA']]);
ok('stok: ALFA girişi 3.000 + 2.000 = 5.000', $r['hata'] === null && str_contains($metin($r['govde']), '5.000'), $r['hata'] . ' ' . mb_substr($metin($r['govde']), 0, 1500));
ok('geçersiz seçim kasa yazılır', $secim($kaydet($post(['grup_dagitim' => 'x', 'giris_tarih' => '2026-10-01']))) === 'kasa');

$duzenle = static fn(int $id, array $p): array => $istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id], 'post' => $p, 'server' => ['REQUEST_METHOD' => 'POST']]);
$r = $istek(['dosya' => 'kantar_edit.php', 'get' => ['id' => (string)$id1]]);
ok('düzenlemede kayıtlı seçim işaretli gelir', (bool)preg_match('/name="grup_dagitim" value="palet" checked>/', $r['govde']), (string)$r['hata']);
$r = $duzenle($id1, $post(['firma_adi' => '', 'grup_dagitim' => 'kasa']));
ok('hatalı kayıtta form, yeni yapılan seçimle yeniden çizilir; kayıt değişmez', (bool)preg_match('/name="grup_dagitim" value="kasa" checked>/', $r['govde']) && $secim($id1) === 'palet', (string)$r['hata']);
$duzenle($id1, $post());
ok('seçim gelmeyen kayıt, saklı seçimi bozmaz', $secim($id1) === 'palet');
$duzenle($id1, $post(['grup_dagitim' => 'kasa']));
ok('seçim düzenlemeyle değişir', $secim($id1) === 'kasa' && $detay($id1)['ALFA'] === '3.000');

echo "\n=== 5. Statik ===\n";
foreach (['kantar_view.php' => 1, 'kantar_raporu.php' => 1, 'reports.php' => 4] as $fd => $adet) {
    $k = (string)file_get_contents($ROOT . '/' . $fd);
    ok("$fd: her dağıtım fişin seçimini kullanır ($adet yer)", substr_count($k, 'kantar_grup_dist(') === $adet && preg_match_all('/kantar_grup_dist\([^;{]*kantar_dagitim\(/', $k) === $adet);
}
$k = (string)file_get_contents($ROOT . '/stok.php');
ok('stok.php: grup neti tek yardımcıdan (6 yer)', substr_count($k, '{$grup_net_sql') === 6 && !str_contains($k, 'kasa_adedi/tot.total_kasa'));

siparis_test_bitir();
