<?php
// scripts/ana_sayfa_pano_smoke.php — v746 masaüstü ana sayfa panosu: kullanım sırası, 6 favori, kişisellik, yetki, CSRF (gerçek index.php + ana_sayfa_tercih.php, SQLite).
//   --render <dosya> : yönetici ana sayfasını HTML'e yazar (scripts/ana_sayfa_pano_smoke.js okur).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/kullanici_tercih.php';
require_once $ROOT . '/config/ana_sayfa.php';
$PDO_TEST->exec('CREATE TABLE IF NOT EXISTS kullanici_tercihleri (user_id INT, anahtar TEXT, deger TEXT, updated_at TEXT, PRIMARY KEY (user_id, anahtar))');
$HATA_N = 0; $SAY = 0;
$t = static function (string $ad, bool $k) use (&$HATA_N, &$SAY): void { $SAY++; if (!$k) { $HATA_N++; echo "  ✗ $ad\n"; } };
$ana = static fn(array $ek = []): array => cari_t_istek($ek + ['dosya' => 'index.php', 'admin' => true, 'perms' => ['dashboard.read']]);
$uc = static fn(array $post, array $ek = []): array => cari_t_istek($ek + ['dosya' => 'ana_sayfa_tercih.php', 'admin' => true, 'perms' => ['dashboard.read'], 'post' => $post + ['csrf' => 'test-csrf-belirteci']]);

if (($argv[1] ?? '') === '--render') {
    $h = $ana(['perms' => ['dashboard.read', 'hks.access', 'users.admin', 'hizli_maliyet.read', 'attendance.daily_scan']]); if ($h['hata']) { fwrite(STDERR, $h['hata']); exit(1); }
    $g = (string)preg_replace('#"(?:\.\./)+(assets/|manifest)#', '"$1', $h['govde']);
    file_put_contents($argv[2], preg_replace('/<head>/i', '<head><base href="file://' . $ROOT . '/">', $g, 1));
    exit(0);
}

// Çekirdek
$t('sayaç artar', as_sayac_artir(['a.php' => 2], 'a.php') === ['a.php' => 3]);
$t('tavanda hepsi yarıya iner', as_sayac_artir(['a.php' => AS_SAYAC_TAVAN - 1, 'b.php' => 10], 'a.php') === ['a.php' => 250, 'b.php' => 5]);
$t('aynı sayfa iki yuvada durmaz', as_favori_yerlestir(['a.php'], 3, 'a.php') === ['', '', '', 'a.php', '', '']);
$s = as_sirala([['href' => 'a.php'], ['href' => 'b.php'], ['href' => 'c.php']], ['c.php' => 5]);
$t('çok kullanılan üstte, eşitlikte menü sırası', array_column($s, 'href') === ['c.php', 'a.php', 'b.php']);
$t('doğrulayıcı yabancı adresi atar', kt_dogrula('ana_sayfa.favori', ['https://x.y/a.php', '../a.php', 'a.php', 'a.php']) === ['', '', 'a.php', '', '', '']);
$t('71+ sayfalık sayaç bayt sınırına sığar', strlen((string)json_encode(kt_dogrula('ana_sayfa.sayac', array_combine(array_map(static fn($i) => "sebo_dovizli_cari_fisleri_$i.php", range(1, 90)), array_fill(0, 90, 499))))) <= KT_DEGER_MAX_BAYT);

// Gerçek sayfa
$h = $ana(); $g = $h['govde'];
$t('ana sayfa açılır', $h['kod'] === 200 && !$h['hata']);
$pano = substr($g, (int)strpos($g, 'id="asPano"'), (int)strpos($g, 'id="asSecici"') - (int)strpos($g, 'id="asPano"'));
preg_match_all('/class="as-oge" href="([^"]+)"/', $pano, $m); preg_match_all('/class="home-card"/', $g, $m2);
$t('pano menüdeki her sayfayı bir kez içerir', count($m[1]) > 60 && count($m[1]) === count(array_unique($m[1])) && count($m[1]) === count($m2[0]));
$sira = static function (string $g, string $a, string $b): bool { $p = strpos($g, 'class="as-oge" href="' . $a . '"'); $q = strpos($g, 'class="as-oge" href="' . $b . '"'); return $p !== false && $q !== false && $p < $q; };
$t('başta menü sırası', $sira($g, 'mail.php', 'palet_fisleri.php'));

// Uç: sayaç + favori
$t('GET reddedilir', cari_t_istek(['dosya' => 'ana_sayfa_tercih.php', 'admin' => true])['kod'] === 405);
$t('CSRF zorunlu', $uc(['islem' => 'say', 'href' => 'mail.php', 'csrf' => 'yanlis'])['kod'] === 403);
$uc(['islem' => 'say', 'href' => 'palet_fisleri.php']);
$g = $ana()['govde'];
$t('açılan sayfa kümesinde üste çıkar', $sira($g, 'palet_fisleri.php', 'mail.php'));
$t('telefon ızgarası menü sırasında kalır', strpos($g, 'href="mail.php" class="home-card"') < strpos($g, 'href="palet_fisleri.php" class="home-card"'));
$r = json_decode($uc(['islem' => 'favori', 'yuva' => '2', 'href' => 'beyanlar.php'])['govde'], true);
$t('favori kaydedilir', ($r['favori'][2] ?? '') === 'beyanlar.php');
$t('favori sayfada', str_contains($ana()['govde'], h('["","","beyanlar.php","","",""]')));
$t('geçersiz yuva/sayfa 400', $uc(['islem' => 'favori', 'yuva' => '6', 'href' => 'beyanlar.php'])['kod'] === 400 && $uc(['islem' => 'favori', 'yuva' => '0', 'href' => 'yok.php'])['kod'] === 400);
$t('başka kullanıcı etkilenmez', kt_oku($PDO_TEST, 2, 'ana_sayfa.favori') === null && kt_oku($PDO_TEST, 1, 'ana_sayfa.favori') !== null);
// Yetki: aynı kullanıcı yetkisini yitirirse eski favorisi çizilmez, yeni ekleyemez
$dar = ['admin' => false, 'perms' => ['dashboard.read']];
$gd = $ana($dar)['govde'];
$t('yetkisiz favori/sayfa çizilmez', !str_contains($gd, 'beyanlar.php') && str_contains($gd, 'id="asPano"'));
$t('yetkisiz sayfa favori yapılamaz', $uc(['islem' => 'favori', 'yuva' => '0', 'href' => 'users.php'], $dar)['kod'] === 400);
$t('favori kaldırılır', (json_decode($uc(['islem' => 'favori', 'yuva' => '2', 'href' => ''])['govde'], true)['favori'][2] ?? 'x') === '');
// v748: başlık sürükleme düzeni + favori yer değiştirme
$t('favori yer değiştirir', as_favori_tasi(['a.php', '', 'c.php'], 0, 2) === ['c.php', '', 'a.php', '', '', '']);
$t('düzen doğrulayıcı: tekrar/yabancı atılır, sütun sayısı tutmalı', kt_dogrula('ana_sayfa.duzen', [2 => [['kasa', 'kasa', '<b>'], []], 3 => [['stok']], 9 => [['x']]]) === [2 => [['kasa'], []]]);
$uc(['islem' => 'favori', 'yuva' => '1', 'href' => 'beyanlar.php']);
$t('favori_tasi uçta', (json_decode($uc(['islem' => 'favori_tasi', 'yuva' => '1', 'hedef' => '4'])['govde'], true)['favori'] ?? []) === ['', '', '', '', 'beyanlar.php', '']);
$t('favori_tasi geçersiz yuva 400', $uc(['islem' => 'favori_tasi', 'yuva' => '1', 'hedef' => '6'])['kod'] === 400);
$t('düzen kaydedilir', $uc(['islem' => 'duzen', 'sayi' => '3', 'sutunlar' => '[["kasa","stok"],[],["siparis"]]'])['kod'] === 200);
$uc(['islem' => 'duzen', 'sayi' => '2', 'sutunlar' => '[["cari"],["sebo"]]']);
$t('sütun sayısı başına ayrı düzen sayfada', str_contains($ana()['govde'], h('{"3":[["kasa","stok"],[],["siparis"]],"2":[["cari"],["sebo"]]}')));
$t('bozuk düzen 400, eskisi durur', $uc(['islem' => 'duzen', 'sayi' => '3', 'sutunlar' => '[["kasa"]]'])['kod'] === 400 && isset(kt_oku($PDO_TEST, 1, 'ana_sayfa.duzen')[3]));
$t('düzen CSRF ister, kişiseldir', $uc(['islem' => 'duzen', 'sayi' => '3', 'sutunlar' => '', 'csrf' => 'x'])['kod'] === 403 && kt_oku($PDO_TEST, 2, 'ana_sayfa.duzen') === null);
$uc(['islem' => 'duzen', 'sayi' => '3', 'sutunlar' => '']);
$t('otomatiğe dönüş yalnız o sütun sayısını siler', array_keys(kt_oku($PDO_TEST, 1, 'ana_sayfa.duzen')) === [2]);
// Tablo yoksa
$PDO_TEST->exec('DROP TABLE kullanici_tercihleri');
$t('tablo yokken sayfa açılır, uç 409', $ana()['kod'] === 200 && $uc(['islem' => 'favori', 'yuva' => '0', 'href' => 'mail.php'])['kod'] === 409);

echo $HATA_N ? "BAŞARISIZ: $HATA_N / $SAY\n" : "PASS ana_sayfa_pano_smoke ($SAY)\n";
exit($HATA_N ? 1 : 0);
