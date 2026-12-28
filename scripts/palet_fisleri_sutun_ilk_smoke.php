<?php
// =========================================================
// scripts/palet_fisleri_sutun_ilk_smoke.php — v722/v764: kayıtlı sütun düzeni sunucuda uygulanır (config/kullanici_tercih.php yardımcıları)
//   php scripts/palet_fisleri_sutun_ilk_smoke.php   → çıkış 0 = geçti. Tarayıcı karşılığı: palet_fisleri_sutun_ilk_smoke.js
// =========================================================
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/kullanici_tercih.php';
$gecti = 0; $kaldi = 0;
function ok(string $ad, bool $k): void { global $gecti, $kaldi; $k ? $gecti++ : $kaldi++; echo ($k ? 'PASS ' : 'FAIL ') . $ad . "\n"; }

$m = ['a', 'b', 'c', 'd'];
$d = kt_tablo_duzen($m, ['sira' => ['c', 'yok', 'a'], 'gizli' => ['b', 'yok'], 'genislik' => ['a' => 90, 'yok' => 50]]);
ok('kayıtlı sıra önce, sonradan eklenen sütunlar varsayılan sırayla sonda, sayfada olmayan atlanır', $d['sira'] === ['c', 'a', 'b', 'd']);
ok('gizli ve genişlik yalnız var olan sütunlar için', $d['gizli'] === ['b'] && $d['genislik'] === ['a' => 90]);
ok('tercih yoksa varsayılan düzen', kt_tablo_duzen($m, null) === ['sira' => $m, 'gizli' => [], 'genislik' => []]);
ok('hepsi gizli kayıtlıysa hiçbiri gizlenmez', kt_tablo_duzen($m, ['gizli' => $m])['gizli'] === []);

$h = static fn(string $c, string $x): string => '<td class="pf-cell" data-col="' . $c . '" data-value="' . $x . '">' . $x . '</td>';
$satir = static fn(string $id, array $s): string => "\n  <tr data-id=\"$id\" title=\"x\">" . implode('', array_map(fn($c) => $h($c, $c . $id . ' &lt;/td&gt; $1 \\2'), $s)) . "</tr>";
$html = $satir('1', $m) . $satir('2', $m) . "\n";
ok('satır hücreleri sıraya dizilir, içerik ve satır öznitelikleri aynen kalır', kt_satir_sirala($html, 'td', $m, $d['sira']) === $satir('1', $d['sira']) . $satir('2', $d['sira']) . "\n");
ok('sıra aynıysa HTML bayt bayt aynı', kt_satir_sirala($html, 'td', $m, $m) === $html);
ok('boş liste (kayıt yok) sorunsuz', kt_satir_sirala("\n  ", 'td', $m, $d['sira']) === "\n  ");
ok('bir satır bile uymazsa null (başlık/gövde kaymaz)', kt_satir_sirala($satir('1', $m) . $satir('2', ['a', 'b', 'c']), 'td', $m, $d['sira']) === null && kt_satir_sirala($satir('1', ['b', 'a', 'c', 'd']), 'td', $m, $d['sira']) === null);
$b = kt_genislik_betigi('pfTable', $d, ['a' => 80]);
ok('genişlik betiği: yalnız doğrulanmış değerler, tek <script>', str_contains($b, '{"a":90},{"a":80},{"b":1}') && substr_count($b, '<script>') === 1 && substr_count($b, '</script>') === 1);
ok('boş değerler nesne olarak basılır ({}), dizi değil', str_contains(kt_genislik_betigi('pfTable', kt_tablo_duzen($m, null), []), '{},{},{}'));
// v764: Yükleme Planları (records.php) — yeni sütun varsayılan komşusunun yanına, ▸ sütunu sabit
ok('v764: kayıtta olmayan sütun varsayılan solundaki sütunun sağına girer', kt_tablo_duzen($m, ['sira' => ['d', 'a']], true)['sira'] === ['d', 'a', 'b', 'c'] && kt_tablo_duzen($m, ['sira' => ['c', 'b']], true)['sira'] === ['a', 'c', 'd', 'b']);
ok('v764: aynı kural sıralı tabloya yeniden uygulanınca sıra değişmez (sayfa betiği oynatmaz)', (static function () use ($m): bool {
    foreach ([['d'], ['b'], ['c', 'a'], ['d', 'b'], ['d', 'c', 'b', 'a'], ['b', 'd', 'a'], []] as $s) { $x = kt_tablo_duzen($m, ['sira' => $s], true)['sira']; if (kt_tablo_duzen($x, ['sira' => $s], true)['sira'] !== $x) return false; }
    return true;
})());
$s = kt_genislik_betigi('recTable', $d, ['_detay' => 34, 'a' => 80], '', '_detay');
ok('v764: sabit sütun ölçeğe girmez, hep kendi genişliğinde', str_contains($s, '(t.parentNode.clientWidth-58)/(s-34)') && str_contains($s, '{"a":90,"_detay":34}') && str_contains($b, '(t.parentNode.clientWidth-24)/s)'));
$r = (string)file_get_contents(dirname(__DIR__) . '/records.php');
ok('v764: Yükleme Planları da kayıtlı düzenle gelir; canlı izi sıralamadan ÖNCE üretilir', ($i = strpos($r, '= pf_canli_yanit(')) !== false && $i < strpos($r, "kt_satir_sirala(\$rec_govde, 'td'") && str_contains($r, "kt_genislik_betigi('recTable'") && str_contains($r, 'id="recGizliStil"'));
$p = (string)file_get_contents(dirname(__DIR__) . '/palet_fisleri.php');
ok('canlı yanıt izi varsayılan sırayla (sıralamadan ÖNCE) üretilir', strpos($p, '= pf_canli_yanit(') < strpos($p, '= kt_satir_sirala('));
$t = microtime(true); $buyuk = str_repeat($satir('1', $m), 5000); kt_satir_sirala($buyuk, 'td', $m, $d['sira']);
echo sprintf("bilgi: 5000 satır × 4 sütun %.1f ms\n", (microtime(true) - $t) * 1000);
echo "\n$gecti geçti, $kaldi kaldı\n";
exit($kaldi ? 1 : 0);
