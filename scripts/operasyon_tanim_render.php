<?php
// =========================================================
// scripts/operasyon_tanim_render.php — Operasyon Tanımları sayfasını (ihracat_tanimlari.php) TARAYICI kontrolü için GERÇEK HTML olarak basar
//   php scripts/operasyon_tanim_render.php [sekme=plaka] [--sema] [--yonetici-degil] > _test_operasyon_tanim.html
// Geçici dosya SQLite + uydurma örnek veri (canlı DB'ye dokunmaz; stub auth = admin). assets/ yolları mutlak file:// olarak yeniden yazılır.
// =========================================================
require_once __DIR__ . '/_stok_test_lib.php';
require_once dirname(__DIR__) . '/config/operasyon_tanim.php';

$bayrak = []; $get = [];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--')) { $bayrak[substr($a, 2)] = true; continue; }
    if (str_contains($a, '=')) { [$k, $v] = explode('=', $a, 2); $get[$k] = $v; }
}
$db = db();
if (!isset($bayrak['sema'])) {
    $GLOBALS['_op_tanim_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void {
        [$c, $ix] = siparis_ddl_sqlite($ddl);
        $p->exec($c);
        foreach ($ix as $x) $p->exec($x);
    };
    op_tanim_migrate($db);
    foreach ([['bolge', 'Akdeniz'], ['bolge', 'Ege'], ['plaka', '34 ABC 123'], ['plaka', '06 XYZ 789'], ['sofor', 'Örnek Şoför'], ['ulke', 'Rusya'],
        ['gumruk_kapisi', 'Mersin Limanı Gümrük Müdürlüğü ve Çok Uzun Bir Kapı Adı Taşma Denemesi İçin'], ['hat', 'Karayolu'], ['marka', 'Marka A']] as $i => [$t, $a]) {
        op_tanim_kaydet($db, $t, $a, ($i + 1) * 10, 1);
    }
    op_tanim_durum($db, (int)$db->query("SELECT id FROM operasyon_tanimlar WHERE ad = 'Ege'")->fetchColumn(), false, 1);
}
$r = stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'get' => $get, 'admin' => !isset($bayrak['yonetici-degil']), 'perms' => ['muhasebe.ihracat_tanimlari.read']]);
$html = preg_replace('#(href|src)="(?:\.\.?/)?assets/#', '$1="file://' . $ROOT . '/assets/', (string)$r['govde']);
fwrite(STDERR, 'ihracat_tanimlari.php → HTTP ' . $r['kod'] . ', ' . strlen($html) . ' bayt' . ($r['hata'] ? ' · HATA: ' . $r['hata'] : '') . "\n");
echo $html;
