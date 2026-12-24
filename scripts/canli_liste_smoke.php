<?php
// =========================================================
// scripts/canli_liste_smoke.php — Canlı liste ucu (v707): pf_canli_yanit + sayfa bağlantıları (statik). SADECE CLI, DB'ye dokunmaz.
//   İstemci: canli_liste_smoke.js · gerçek sayfa: palet_fisleri_v612_smoke.js
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$KOK = dirname(__DIR__);
$g = 0; $k = 0;
function ok(string $ad, bool $c): void { global $g, $k; $c ? $g++ : $k++; echo ($c ? 'PASS ' : 'FAIL ') . $ad . "\n"; }
$h = (string)file_get_contents($KOK . '/config/helpers.php');
$b = strpos($h, 'function pf_canli_yanit');
$fn = substr($h, $b, strpos($h, "\n}\n", $b) + 2 - $b);
$cagir = static function (string $html, string $alt, ?string $canli, string $metod = 'GET', string $depo = '') use ($fn): string {
    $kod = $fn . ' $_SERVER["REQUEST_METHOD"] = ' . var_export($metod, true) . '; $_GET = ' . ($canli === null ? '[]' : var_export(['canli' => $canli, 'canli_depo' => $depo], true)) . '; echo "IZ:" . pf_canli_yanit(' . var_export($html, true) . ', ' . var_export($alt, true) . ');';
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($kod));
};
$nit = substr($cagir('<tr>Ş</tr>', '/ 1', null), 3); $iz = substr($nit, 15, 32);
ok('normal sayfa isteğinde yalnız iz döner', $nit === 'data-canli-iz="' . $iz . '" data-canli-depo=""' && ctype_xdigit($iz));
ok('POST isteğinde uç çalışmaz', $cagir('<tr>Ş</tr>', '/ 1', 'x', 'POST') === 'IZ:' . $nit);
ok('iz aynıysa kısa yanıt', $cagir('<tr>Ş</tr>', '/ 1', $iz) === '{"ok":true,"ayni":true}');
$j = json_decode($cagir('<tr>Ş</tr>', '/ 1', 'eski'), true);
ok('iz farklıysa satırlar', ($j['iz'] ?? '') === $iz && ($j['html'] ?? '') === '<tr>Ş</tr>' && ($j['alt'] ?? '') === '/ 1');
ok('yalnız kayıt sayısı / sayfa bağlantısı değişse de iz değişir', !str_contains($cagir('<tr>Ş</tr>', '/ 2', null), $iz));
ok('sayfa başka depoyla açılmışsa satır verilmez', $cagir('<tr>Ş</tr>', '/ 1', 'x', 'GET', 'ESKİ DEPO') === '{"ok":true,"depo_degisti":true}');
foreach (['palet_fisleri.php' => ['pf_satirlar', "muhasebe_sayfa_can('palet_fisleri')"], 'records.php' => ['rec_govde', "muhasebe_sayfa_can('arac_yukleme_fisleri')"]] as $d => [$v, $kapi]) {
    $s = (string)file_get_contents($KOK . '/' . $d);
    $u = strpos($s, 'pf_canli_yanit($' . $v);
    ok("$d: uç giriş ve sayfa kapısından SONRA, başlık basılmadan ÖNCE", $u !== false && strpos($s, 'require_login()') < $u && strpos($s, $kapi) !== false && strpos($s, $kapi) < $u && $u < strpos($s, 'render_header('));
    ok("$d: canli-liste.js sayfa betiğinden önce yüklenir, iz basılır", strpos($s, 'assets/canli-liste.js') < strrpos($s, $d === 'records.php' ? 'assets/records-liste.js' : 'assets/palet-fisleri.js') && str_contains($s, '<?= $' . $v . '_canli ?>'));
}
echo "\n$g geçti, $k kaldı\n";
exit($k ? 1 : 0);
