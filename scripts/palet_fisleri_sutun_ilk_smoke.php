<?php
// =========================================================
// scripts/palet_fisleri_sutun_ilk_smoke.php — v722: kayıtlı sütun düzeni sunucuda uygulanır (config/kullanici_tercih.php yardımcıları)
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
$p = (string)file_get_contents(dirname(__DIR__) . '/palet_fisleri.php');
ok('canlı yanıt izi varsayılan sırayla (sıralamadan ÖNCE) üretilir', strpos($p, '= pf_canli_yanit(') < strpos($p, '= kt_satir_sirala('));
$t = microtime(true); $buyuk = str_repeat($satir('1', $m), 5000); kt_satir_sirala($buyuk, 'td', $m, $d['sira']);
echo sprintf("bilgi: 5000 satır × 4 sütun %.1f ms\n", (microtime(true) - $t) * 1000);
echo "\n$gecti geçti, $kaldi kaldı\n";
exit($kaldi ? 1 : 0);
