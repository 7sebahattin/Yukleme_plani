<?php
// =========================================================
// scripts/kasa_ui_smoke.php — Kasa sayfaları/uçları: GERÇEK HTML/JSON üzerinde PHP düzeyi testler (Aşama 2: ön yüz)
//   php scripts/kasa_ui_smoke.php        → çıkış kodu 0 = hepsi geçti
// Her istek ALT SÜREÇTE (scripts/_kasa_istek.php) gerçek exit/header ile çalışır; DB geçici dosya SQLite + uydurma veri. Canlı DB'ye dokunmaz.
// Kapsam: şema yok (cari + kasa eksik) · yönetici değil · hiç kasa yok · dolu liste (yürüyen bakiye, süzgeç, iptal, virman, depo) · detay + kısmi yanıt ·
//         formlar/modallar · tanımlar · XSS · HTML denge + yinelenen id · kasa_cikti yazdır + xlsx/csv yetkisi + audit · kasa_kaydet JSON/PRG.
// =========================================================
ini_set('error_log', '/dev/null');
if (PHP_SAPI !== 'cli') exit(1);
$DB = sys_get_temp_dir() . '/kasa_ui_smoke_' . getmypid() . '.sqlite';
exec('php ' . escapeshellarg(__DIR__ . '/kasa_ui_e2e_setup.php') . ' ' . escapeshellarg($DB) . ' fisler', $cikti, $kod);
if ($kod !== 0) { fwrite(STDERR, "kurulum başarısız:\n" . implode("\n", $cikti) . "\n"); exit(1); }
putenv('KASA_E2E_DB=' . $DB);
require_once __DIR__ . '/_kasa_test_lib.php';
require_once $ROOT . '/config/siparis_invoice.php';
require_once $ROOT . '/config/kasa_fis_sema.php';
register_shutdown_function(static function () use ($DB): void { @unlink($DB); });
$db = db();
$IS_ADMIN = true; $UID = 1;
function say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }
function get(string $dosya, array $get = [], array $ek = []): array { return kasa_t_istek_cagri(['dosya' => $dosya, 'get' => $get] + $ek + ['depolar' => ['Merkez Depo']]); }
function post(array $p, bool $json = true, array $ek = []): array { return kasa_t_istek_cagri(['dosya' => 'kasa_kaydet.php', 'post' => $p + ['csrf' => 'test-csrf-belirteci'], 'server' => $json ? ['HTTP_X_REQUESTED_WITH' => 'fetch', 'HTTP_ACCEPT' => 'application/json'] : []] + $ek + ['depolar' => ['Merkez Depo']]); }
function js(array $r): array { $j = json_decode(trim($r['govde']), true); return is_array($j) ? $j : ['_cozulemedi' => $r['govde']]; }
function uyari_yok(array $r): bool { return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error|Uncaught)\b/', $r['govde']) && $r['hata'] === null; }
function bolge(string $h): string { $h = preg_replace('#<template\b[^>]*>.*?</template>#s', '', $h) ?? $h; $a = strpos($h, '<div class="kf-page'); if ($a === false) $a = strpos($h, '<div class="kasa'); if ($a === false) return $h; $b = strpos($h, '<script src=', $a); return $b === false ? substr($h, $a) : substr($h, $a, $b - $a); }
function html_hata(string $h): array
{
    $h = preg_replace('#<script\b[^>]*>.*?</script>#si', '<script></script>', $h) ?? $h;
    $h = preg_replace('#<!--.*?-->#s', '', $h) ?? $h;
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
}
/** Her POST formunda csrf alanı. */
function form_hata(string $h): array
{
    $hata = [];
    preg_match_all('#<form\b([^>]*)>(.*?)</form>#s', $h, $fm, PREG_SET_ORDER);
    foreach ($fm as $i => $f) if (stripos($f[1], 'method="post"') !== false && !str_contains($f[2], 'name="csrf"')) $hata[] = "form#$i csrf yok";
    return $hata;
}
$K = []; foreach ($db->query('SELECT id, ad FROM kasa_kartlar ORDER BY id')->fetchAll() as $r) $K[$r['ad']] = (int)$r['id'];
$M = $K['MERKEZ KASA']; $B = $K['ÖRNEK BANKA TL']; $D = $K['DÖVİZ KASASI']; $SUBE = $K['ŞUBE KASASI'];

echo "=== 1. Şema yok ===\n";
$bos = sys_get_temp_dir() . '/kasa_ui_sema_' . getmypid() . '.sqlite';
@unlink($bos); touch($bos);
register_shutdown_function(static function () use ($bos): void { @unlink($bos); });
foreach (['kasa_fisleri.php', 'kasa_tanimlari.php', 'kasa_cikti.php'] as $f) {
    $r = get($f, ['kasa' => '1'], ['db' => $bos]);
    ok("$f: şema uyarı kartı (data-ks-sema), cari → kasa sırası migrate bağlantıları, sekme şeridi YOK", $r['kod'] === 200 && str_contains($r['govde'], 'data-ks-sema') && str_contains($r['govde'], 'data-sema-eksik="cari"') && str_contains($r['govde'], 'data-sema-eksik="kasa"')
        && strpos($r['govde'], 'data-sema-eksik="cari"') < strpos($r['govde'], 'data-sema-eksik="kasa"') && str_contains($r['govde'], 'href="migrate.php#kasa"') && !str_contains($r['govde'], 'ks-sekmeler') && uyari_yok($r), substr($r['govde'], 0, 200) . $r['hata']);
}
$r = post(['islem' => 'kart_kaydet', 'ad' => 'Deneme'], true, ['db' => $bos]);
ok('kasa_kaydet (şema yok): 503 JSON', $r['kod'] === 503 && js($r)['ok'] === false);

echo "\n=== 2. Yönetici değil ===\n";
foreach (['kasa_fisleri.php', 'kasa_tanimlari.php', 'kasa_cikti.php'] as $f) {
    $r = get($f, ['kasa' => (string)$M], ['admin' => false]);
    ok("$f: yönetici değil → forbidden, kasa verisi sızmaz", str_contains((string)$r['hata'], 'forbidden') && !str_contains($r['govde'], 'Merkez Kasa') && !str_contains($r['govde'], 'KTH-'), (string)$r['kod']);
}
$r = post(['islem' => 'hareket_ekle', 'kasa_id' => (string)$M, 'tur' => 'gider', 'tutar' => '1', 'tarih' => date('Y-m-d')], true, ['admin' => false]);
ok('yönetici değil: kasa_kaydet 403 JSON', $r['kod'] === 403 && js($r)['ok'] === false);

echo "\n=== 3. Hiç kasa yok ===\n";
$bosK = sys_get_temp_dir() . '/kasa_ui_bos_' . getmypid() . '.sqlite';
@unlink($bosK);
exec('php ' . escapeshellarg(__DIR__ . '/kasa_ui_e2e_setup.php') . ' ' . escapeshellarg($bosK) . ' bos', $c2, $k2);
register_shutdown_function(static function () use ($bosK): void { @unlink($bosK); });
$r = get('kasa_fisleri.php', [], ['db' => $bosK]);
ok('kasa yokken fiş sayfası: "İlk kasanızı ekleyin" → kasa_tanimlari.php?sekme=kasa&yeni=1, form/modal YOK', $k2 === 0 && str_contains($r['govde'], 'Henüz kasa yok') && str_contains($r['govde'], 'href="kasa_tanimlari.php?sekme=kasa&amp;yeni=1"') && !str_contains($r['govde'], 'id="ksModalForm"') && uyari_yok($r), (string)$r['hata']);
$r = get('kasa_tanimlari.php', ['yeni' => '1'], ['db' => $bosK]);
ok('tanımlar boş: "İlk kasanızı ekleyin" + yeni kasa modalı + data-yeni=kart', str_contains($r['govde'], 'İlk kasanızı ekleyin') && str_contains($r['govde'], 'id="ksModalKart"') && str_contains($r['govde'], 'data-yeni="kart"') && str_contains($r['govde'], 'value="KS-001"'));

echo "\n=== 4. Fiş listesi (dolu, v783 SEBO düzeni) ===\n";
/** Satırın hücreleri: data-id → sütun → değer (boş sonuç = satır yok). */
function satirlar(string $h): array
{
    $o = [];
    preg_match_all('#<tr data-id="(\d+)"([^>]*)>(.*?)</tr>#s', $h, $m, PREG_SET_ORDER);
    foreach ($m as $t) { preg_match_all('/data-col="([a-z_0-9]+)"[^>]*data-val="([^"]*)"/', $t[3], $c); $o[(int)$t[1]] = array_combine($c[1], array_map(static fn($v) => html_entity_decode($v, ENT_QUOTES), $c[2])) + ['_oz' => $t[2]]; }
    return $o;
}
$BAS = ['bas' => '2020-01-01'];
$r = get('kasa_fisleri.php', ['kasa' => (string)$M] + $BAS); $h = bolge($r['govde']); $L = satirlar($h);
ok('HTTP 200, uyarı yok, kasa-fisleri.css + kasa-fisleri.js yüklenir (kasa.js yüklenmez)', $r['kod'] === 200 && uyari_yok($r) && str_contains($r['govde'], 'assets/kasa-fisleri.css?v=') && str_contains($r['govde'], 'assets/kasa-fisleri.js?v=') && !str_contains($r['govde'], 'assets/kasa.js'), (string)$r['hata']);
ok('HTML dengeli, yinelenen id yok, formlarda csrf', !($e = html_hata($h)) && !($e2 = form_hata($h)), implode('; ', $e ?: ($e2 ?? [])));
preg_match_all('#<th data-col="([a-z_0-9]+)"[^>]*>([^<]*)<#', $h, $th);
ok('23 kolon SEBO sırasında ve SEBO adlarıyla', $th[2] === ['Tarih', 'Belge No', 'Kodu', 'Ünvanı', 'İşlem Tipi', 'Giren', 'Çıkan', 'Açıklama', 'Özel Kodu', 'Cari Tipi', 'Hareket Tipi', 'M!', 'BT', 'Ref', 'İlgi', 'İ.Ref', 'T.Ç. Ref', 'MuhFişNo', 'Şube', 'x', 'İşlem', 'Kullanıcı', 'İ.Zamanı'], implode('|', $th[2]));
ok('"SEBO Ref" etiketi yok; "x" kolonu varsayılan gizli ve değersiz', !str_contains($h, 'SEBO Ref') && (bool)preg_match('/<th data-col="x"[^>]* hidden/', $h) && !array_filter(array_column($L, 'x')));
ok('köprüye kadar boş kolonlar tahmin edilmez: M!, İlgi, İ.Ref, MuhFişNo (yerel kayıtta)', !array_filter($L, static fn($s) => $s['m'] . $s['ilgi'] . $s['i_ref'] . $s['muh_fis'] !== ''));
ok('üst çubuk: F2-Ekle, Çoğalt, F3-Sil, Bul, Düzelt, Virman Fişi, Kasa Özetleri, Kasa Ekstresi, Yazdır, Excel', preg_match_all('/class="kf-tb[^"]*" data-kf="(ekle|cogalt|sil|bul|duzelt|virman|ozet|ekstre)"/', $h) === 8 && str_contains($h, 'cikti=yazdir') && str_contains($h, 'cikti=xlsx'));
ok('süzgeç: Kasa, Başlangıç Tarihi, Belge No, Getir', str_contains($h, 'name="kasa" id="kfKasa"') && str_contains($h, 'name="bas" id="kfBas"') && str_contains($h, 'name="belge" id="kfBelge"') && str_contains($h, '>Getir</button>'));
ok("Xls'den Yükle, Mail, WhatsApp, SMS düğmesi yok; \"SEBO'ya gönder\" yok", !preg_match("/Xls'den|>\s*(Mail|WhatsApp|SMS)\b|SEBO'ya/u", $h));
ok('sol liste / sağ detay YOK: eski iki sütunlu düzen kaldırıldı', !str_contains($h, 'ks-sag') && !str_contains($h, 'id="ksSol"'));
ok('kasa seçimi: görünen 3 kasa + tüm kasalar (Şube Kasası farklı depoda → görünmez)', str_contains($h, '>MERKEZ KASA</option>') && str_contains($h, '>ÖRNEK BANKA TL</option>') && str_contains($h, '>DÖVİZ KASASI</option>') && str_contains($h, '-TÜM KASALAR-') && !str_contains($h, 'ŞUBE KASASI'));
$bul = static function (string $ac) use (&$L): array { foreach ($L as $id => $s) if ($s['aciklama'] === $ac) return ['id' => $id] + $s; return []; };
$t = $bul('ÖRNEK TAHSİLAT'); $g = $bul('ARAÇ YAKITI'); $ip = $bul('HATALI GİRİŞ');
ok('tahsilat satırı: TAHSİL, Giren 1.500,00, Çıkan boş, cari kodu ve unvanı, BT KF', $t && $t['islem_tipi'] === 'TAHSİL' && $t['giren'] === '1.500,00' && $t['cikan'] === '' && $t['unvan'] === 'ÖRNEK TİCARET A.Ş.' && $t['kod'] !== '' && str_contains($t['_oz'], 'kf-satir--giris'), json_encode($t, JSON_UNESCAPED_UNICODE));
ok('gider satırı: Çıkan dolu, Giren boş', $g && $g['cikan'] === '250,00' && $g['giren'] === '' && str_contains($g['_oz'], 'kf-satir--cikis'), json_encode($g, JSON_UNESCAPED_UNICODE));
ok('iptal edilmiş fiş listede durur ve kırmızıdır (silinmez)', $ip && str_contains($ip['_oz'], 'kf-satir--iptal') && str_contains($ip['_oz'], 'data-iptal="1"'));
$vr = array_filter($L, static fn($s) => str_contains($s['_oz'], 'data-tur="KV"'));
ok('virman tek kasada tek satır, İşlem Tipi VİRMAN', count($vr) === 1 && str_contains(current($vr)['islem_tipi'], 'VİRMAN'), json_encode($vr, JSON_UNESCAPED_UNICODE));
ok('kayıt sayısı altta doğru', str_contains($h, 'id="kfToplam">' . count($L) . '<'));
$r2 = get('kasa_fisleri.php', ['kasa' => (string)$M], ['perms' => ['records.read']]);
ok('reports.export yoksa Excel basılmaz, Yazdır kalır', !str_contains($r2['govde'], 'cikti=xlsx') && str_contains($r2['govde'], 'cikti=yazdir'));
$r = get('kasa_fisleri.php', ['kasa' => '0'] + $BAS); $T = satirlar(bolge($r['govde']));
ok('-TÜM KASALAR-: öbür görünen kasaların fişleri de gelir, Şube Kasası gelmez', count($T) > count($L) && !str_contains($r['govde'], 'ŞUBE KASASI'));
$r = get('kasa_fisleri.php', ['kasa' => (string)$M, 'belge' => $t['belge_no']] + $BAS);
ok('Belge No süzgeci: yalnız o belge', array_keys(satirlar(bolge($r['govde']))) === [$t['id']]);
$r = get('kasa_fisleri.php', ['kasa' => (string)$M, 'bas' => date('Y-m-d', strtotime('+1 day'))]);
ok('Başlangıç Tarihi gelecekte → "Kayıt bulunamadı."', satirlar(bolge($r['govde'])) === [] && str_contains($r['govde'], 'Kayıt bulunamadı.'));
$r = get('kasa_fisleri.php', ['kasa' => (string)$SUBE]);
ok('başka depodaki kasa (?kasa=): kasa adı ve fişi sızmaz', !str_contains($r['govde'], 'ŞUBE KASASI') && uyari_yok($r));

echo "\n=== 5. Pencereler ===\n";
$hr = $t['id'];
$pen = static fn(array $q): array => get('kasa_fisleri.php', ['parca' => 'pencere'] + $q, ['server' => ['HTTP_X_REQUESTED_WITH' => 'fetch']]);
$r = get('kasa_fisleri.php', ['id' => (string)$hr]); $h = bolge($r['govde']);
ok('?id= bağlantısı çalışır: liste + açık pencere, belge no ve cari dolu', $r['kod'] === 200 && (bool)preg_match('/<div class="kf-ortu" id="kfPencere">/', $h) && str_contains($h, $t['belge_no']) && str_contains($h, 'ÖRNEK TİCARET A.Ş.') && !($e = html_hata($h)), implode('; ', $e ?? []));
$r = $pen(['id' => (string)$hr]); $h = $r['govde'];
ok('Kasa Fişi penceresi: kısmi yanıt, kasa_kaydet.php formu, csrf, istek_anahtari, eksiye_izin=0, 1.500,00', $r['kod'] === 200 && !str_contains($h, '<html') && str_contains($h, 'action="kasa_kaydet.php"') && str_contains($h, 'name="csrf"') && str_contains($h, 'name="istek_anahtari"') && str_contains($h, 'name="eksiye_izin" value="0"') && str_contains($h, '1.500,00') && !html_hata($h) && !form_hata($h), implode(';', html_hata($h)));
ok('pencerede SEBO kutuları: Hareket Tipi, Özel Kodu, Açıklama-2; doğrulanmamış Virman kutusu yok', str_contains($h, 'name="sebo_tip"') && str_contains($h, 'name="ozel_kodu"') && str_contains($h, 'name="aciklama2"') && !preg_match('/type="checkbox"[^>]*virman/i', $h));
ok('ek alan kartı çalışmadan pencere açılır', !kf_ek_hazir($db) && uyari_yok($r));
ok('olmayan hareketin penceresi 404', $pen(['id' => '99999'])['kod'] === 404);
$sh = kasa_hareket_ekle($db, kasa_t_hareket($SUBE, 'acilis', '10,00'), 1);   // başka depodaki kasaya hareket
ok('aktif depoda görünmeyen kasanın hareketi 404', $pen(['id' => (string)$sh['id']])['kod'] === 404);
$vm = $db->query("SELECT id FROM kasa_hareketler WHERE tur = 'virman' AND yon = 'C'")->fetchColumn();
$r = $pen(['id' => (string)$vm]);
ok('Kasa Virman Fişi penceresi: çıkan ve giren kasa', $r['kod'] === 200 && str_contains($r['govde'], 'name="hedef_kasa_id"') && str_contains($r['govde'], 'ÖRNEK BANKA TL') && !html_hata($r['govde']));
$r = $pen(['id' => (string)$ip['id']]);
ok('iptal edilmiş fiş açılır, kaydedilemez, iptal nedeni görünür', $r['kod'] === 200 && str_contains($r['govde'], 'HATALI GİRİŞ İPTALİ') && !str_contains($r['govde'], 'data-kf-kaydet'));
$r = $pen(['kopya' => (string)$hr]);
ok('Çoğalt: yeni kayıt formu (hareket_ekle), tutar dolu, belge no taşınmaz', str_contains($r['govde'], 'value="hareket_ekle"') && str_contains($r['govde'], '1.500,00') && !str_contains($r['govde'], $t['belge_no']));
$r = $pen(['tur' => 'ozet', 'kasa' => (string)$M]);
ok('Kasa Özetleri: TRY ve USD ayrı, Merkez Kasa kalanı 81.325,50, iptal sayılmaz', $r['kod'] === 200 && str_contains($r['govde'], '81.325,50') && str_contains($r['govde'], '1.000,00') && str_contains($r['govde'], 'GENEL TOPLAM') && !html_hata($r['govde']));
$r = $pen(['tur' => 'ekstre', 'kasa' => (string)$M]);
ok('Kasa Ekstresi: yürüyen bakiye 81.325,50 ile biter, iptal edilen fiş yok', $r['kod'] === 200 && str_contains($r['govde'], '81.325,50') && !str_contains($r['govde'], 'HATALI GİRİŞ') && !html_hata($r['govde']), substr($r['govde'], 0, 200));
foreach ([['yazdir', 'Kasa Fişleri'], ['xlsx', 'PK'], ['ozet', 'PK']] as [$ct, $iz]) {
    $r = get('kasa_fisleri.php', ['kasa' => (string)$M, 'cikti' => $ct] + $BAS);
    ok("?cikti=$ct çıktısı hatasız", $r['kod'] === 200 && $r['hata'] === null && ($iz === 'PK' ? str_starts_with($r['govde'], 'PK') : str_contains($r['govde'], $iz)), substr($r['govde'], 0, 120) . $r['hata']);
}
$r = get('kasa_fisleri.php', ['kasa' => (string)$M, 'cikti' => 'xlsx'], ['perms' => ['records.read']]);
ok('Excel: reports.export yoksa 403, veri yok', $r['kod'] === 403 && $r['govde'] === '');
$r = get('kasa_fisleri.php', ['parca' => 'pencere', 'id' => (string)$hr], ['admin' => false]);
ok('yönetici değil: pencere parçası da kapalı', str_contains((string)$r['hata'], 'forbidden') && !str_contains($r['govde'], 'ÖRNEK'));

echo "\n=== 6. Tanımlar ===\n";
$r = get('kasa_tanimlari.php'); $h = bolge($r['govde']);
ok('HTTP 200, uyarı yok, HTML dengeli, csrf', $r['kod'] === 200 && uyari_yok($r) && !($e = html_hata($h)) && !($e2 = form_hata($h)), implode('; ', $e ?: ($e2 ?? [])));
ok('3 sekme (Kasalar / Gelir / Gider) + sayaçlar (3 görünür kasa, 2 gelir, 6 gider)', preg_match_all('/class="ks-tanim-nav-oge"/', $h) === 3 && str_contains($h, 'Kasalar <small>3</small>') && str_contains($h, 'Gelir Kalemleri <small>2</small>') && str_contains($h, 'Gider Kalemleri <small>6</small>'));
ok('kasa kartları: bakiye, düzenle (data-kart JSON hareketli=true), Sil devre dışı (hareketli), Fişler bağlantısı', str_contains($h, 'data-ks-modal="kart" data-duzenle="1" data-kart=') && str_contains($h, '&quot;hareketli&quot;:true') && str_contains($h, 'title="Hareketi olan kasa silinemez') && str_contains($h, 'kasa_fisleri.php?kasa=' . $M));
ok('kasa modalı: tip/para birimi/depo/banka (IBAN)/eksi_izin/aktif alanları; kod önerisi KS-005', str_contains($h, 'name="iban"') && str_contains($h, 'name="eksi_izin"') && str_contains($h, 'name="para_birimi"') && str_contains($h, 'name="depo"') && str_contains($h, 'data-oneri="KS-005"'));
ok('gider paneli: kullanılan kalem (Yakıt) Sil düğmesi yok, kullanılmayan (Yemek) Sil var', (bool)preg_match('/YAKIT<small>[^<]*harekette kullanıldı/', $h) && str_contains($h, 'aria-label="YEMEK sil"') && !str_contains($h, 'aria-label="YAKIT sil"'));

echo "\n=== 7. kasa_kaydet (uç) — ön yüzün gönderdiği biçim ===\n";
$ik = 'ui' . bin2hex(random_bytes(6));
$post = ['islem' => 'hareket_ekle', 'kasa_id' => (string)$M, 'tur' => 'cari_tahsilat', 'tarih' => date('Y-m-d'), 'tutar' => '100,00', 'cari_id' => (string)$db->query('SELECT MIN(id) FROM cari_kartlar')->fetchColumn(), 'aciklama' => 'UI testi', 'istek_anahtari' => $ik, 'eksiye_izin' => '0', 'geri' => 'kasa_fisleri.php'];
$r = post($post); $j = js($r);
ok('hareket_ekle JSON 200: ok, belge_no KTH-, cari_belge_no, yonlendir kasa_fisleri.php?kasa=ID', $r['kod'] === 200 && $j['ok'] === true && str_starts_with((string)$j['belge_no'], 'KTH-') && !empty($j['cari_belge_no']) && $j['yonlendir'] === 'kasa_fisleri.php?kasa=' . $M, $r['govde']);
$n0 = say('kasa_hareketler');
$r = post($post); $j = js($r);
ok('aynı istek_anahtari → tekrar=true, yeni satır YOK', $r['kod'] === 200 && $j['tekrar'] === true && say('kasa_hareketler') === $n0);
$yb = ['islem' => 'hareket_ekle', 'kasa_id' => (string)$D, 'tur' => 'gider', 'tarih' => date('Y-m-d'), 'tutar' => '5.000,00', 'kalem_id' => (string)$db->query("SELECT id FROM kasa_tanimlar WHERE ad = 'YAKIT'")->fetchColumn(), 'istek_anahtari' => 'yb' . bin2hex(random_bytes(5)), 'eksiye_izin' => '0'];
$r = post($yb); $j = js($r);
ok('yetersiz bakiye → 409, kod yetersiz_bakiye, bakiye + eksik (kuruş), kayıt yok', $r['kod'] === 409 && $j['kod'] === 'yetersiz_bakiye' && (int)$j['bakiye'] === 100000 && (int)$j['eksik'] === 400000 && say('kasa_hareketler', "istek_anahtari = ?", [$yb['istek_anahtari']]) === 0, $r['govde']);
$r = post(['eksiye_izin' => '1'] + $yb); $j = js($r);
ok('aynı istek_anahtari + eksiye_izin=1 ("Yine de kaydet") → 200 + uyari (eksiye düştü)', $r['kod'] === 200 && $j['ok'] === true && str_contains((string)$j['uyari'], 'eksiye düştü'), $r['govde']);
$r = post(['islem' => 'virman_ekle', 'kaynak_kasa_id' => (string)$M, 'hedef_kasa_id' => (string)$B, 'tarih' => date('Y-m-d'), 'tutar' => '100,00', 'istek_anahtari' => 'vm' . bin2hex(random_bytes(5)), 'eksiye_izin' => '0', 'tur' => 'virman']); $j = js($r);
ok('virman_ekle JSON 200 (KVR-), yonlendir kaynak kasa', $r['kod'] === 200 && str_starts_with((string)$j['belge_no'], 'KVR-') && $j['yonlendir'] === 'kasa_fisleri.php?kasa=' . $M, $r['govde']);
$r = post(['islem' => 'hareket_iptal', 'id' => (string)$j['id'], 'neden' => 'UI testi iptali', 'geri' => 'kasa_fisleri.php']); $j2 = js($r);
ok('hareket_iptal JSON 200 (virman iki bacak)', $r['kod'] === 200 && $j2['ok'] === true);
$r = post(['islem' => 'hareket_iptal', 'id' => (string)$hr, 'neden' => 'ab']);
ok('iptal nedeni < 3 → 422 alan hatası (neden)', $r['kod'] === 422 && isset(js($r)['alanlar']['neden']));
$r = post(['islem' => 'kart_kaydet', 'ad' => 'Test Banka', 'tip' => 'banka', 'para_birimi' => 'EUR', 'iban' => 'TR330006100519786457841326', 'aktif' => '1', 'geri' => 'kasa_tanimlari.php?sekme=kasa']); $j = js($r);
ok('kart_kaydet (banka, EUR, IBAN) JSON 200; yonlendir kasa_tanimlari.php?sekme=kasa', $r['kod'] === 200 && $j['ok'] === true && $j['yonlendir'] === 'kasa_tanimlari.php?sekme=kasa');
$r = post(['islem' => 'kart_kaydet', 'ad' => 'X', 'tip' => 'nakit', 'para_birimi' => 'TRY']);
ok('kısa ad → 422 + alanlar.ad', $r['kod'] === 422 && isset(js($r)['alanlar']['ad']));
$r = post(['islem' => 'hareket_ekle', 'kasa_id' => (string)$M, 'tur' => 'gider', 'tutar' => '1', 'tarih' => date('Y-m-d'), 'geri' => 'https://kotu.example/x'], false);
ok('klasik form: 303 + flash; geri açık yönlendirme beyaz listesinden geçmez (kasa_fisleri.php)', $r['kod'] === 303 && in_array('Location: kasa_fisleri.php', $r['basliklar'], true));

echo "\n=== 8. XSS ===\n";
$xs = kasa_kart_kaydet($db, ['ad' => '<img src=x onerror=alert(1)>', 'tip' => 'nakit', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
$xc = cari_kart_kaydet($db, ['unvan' => '"><svg onload=alert(2)>', 'tip' => 'musteri', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
$xh = kasa_hareket_ekle($db, kasa_t_hareket((int)$xs['id'], 'acilis', '5,00', ['aciklama' => '<script>alert(3)</script>']), 1);
$xh2 = kasa_hareket_ekle($db, kasa_t_hareket((int)$xs['id'], 'cari_tahsilat', '1,00', ['cari_id' => (string)$xc['id'], 'aciklama' => '"><b onmouseover=x>']), 1);
ok('XSS kurulumu', !empty($xs['ok']) && !empty($xc['ok']) && !empty($xh['ok']) && !empty($xh2['ok']));
foreach ([['kasa_fisleri.php', ['kasa' => (string)$xs['id']]], ['kasa_fisleri.php', ['kasa' => (string)$xs['id'], 'id' => (string)$xh2['id']]], ['kasa_fisleri.php', []], ['kasa_tanimlari.php', []], ['kasa_cikti.php', ['kasa' => (string)$xs['id']]]] as [$f, $gq]) {
    $r = get($f, $gq);
    ok("XSS: $f " . json_encode($gq) . ' — kasa adı / cari unvanı / açıklama kaçışlı', !str_contains($r['govde'], '<img src=x') && !str_contains($r['govde'], '<svg onload') && !str_contains($r['govde'], '<script>alert') && !str_contains($r['govde'], '<b onmouseover') && str_contains($r['govde'], '&lt;'));
}

echo "\n=== 9. kasa_cikti (yazdır + dışa aktarım) ===\n";
$r = get('kasa_cikti.php', ['kasa' => (string)$M]); $g = $r['govde'];
ok('yazdır: A4 sayfası (print_base + kasa.css), KASA DEFTERİ, firma başlığı (siparis_inv_ihracatci), alt not, uyarı yok', $r['kod'] === 200 && str_contains($g, 'assets/print_base.css') && str_contains($g, 'assets/kasa.css') && str_contains($g, 'KASA DEFTERİ') && str_contains($g, siparis_inv_ihracatci()['unvan'])
    && str_contains($g, 'resmî defter değildir') && uyari_yok($r), (string)$r['hata']);
ok('yazdır: devir 0,00 · yürüyen bakiye · kapanış = kasa bakiyesi (data-yz)', str_contains($g, 'data-yz="devir">0,00 ₺') && str_contains($g, 'DEVİR') && str_contains($g, 'data-yz="kapanis">' . cari_tutar_bicim(kasa_bakiye($db, $M), 'TRY')));
ok('yazdır: iptalli hareket defterde YOK', !str_contains($g, 'Hatalı giriş'));
$r = get('kasa_cikti.php', ['kasa' => (string)$M, 'bas' => date('Y-m-d', strtotime('+1 day'))]);
ok('yazdır: dönem başlangıcı gelecekte → devir = tüm bakiye, hareket yok mesajı', str_contains($r['govde'], 'Bu dönemde hareket yok') && str_contains($r['govde'], 'data-yz="devir">' . cari_tutar_bicim(kasa_bakiye($db, $M), 'TRY')));
$r = get('kasa_cikti.php', ['kasa' => '99999']);
ok('olmayan kasa → 404', $r['kod'] === 404);
$r = get('kasa_cikti.php', ['kasa' => (string)$SUBE]);
ok('aktif depoda görünmeyen kasa → 404', $r['kod'] === 404);
$ao = say('audit_log', "module = 'kasa' AND action = 'export'");
$r = get('kasa_cikti.php', ['kasa' => (string)$M, 'bicim' => 'csv']);
$sat = array_values(array_filter(explode("\n", $r['govde'])));
ok('CSV: BOM + ; ayraç + başlık + DEVİR + hareket satırları + TOPLAM satırı (binlik ayraçsız 50000,00)', $r['kod'] === 200 && str_starts_with($r['govde'], "\xEF\xBB\xBF") && (bool)preg_match('/Tarih;"?Belge No"?;/', $sat[0]) && str_contains($r['govde'], 'DEVİR') && str_contains($r['govde'], 'TOPLAM TRY') && str_contains($r['govde'], '50000,00') && !str_contains($r['govde'], '50.000,00'), substr($r['govde'], 0, 300));
ok('CSV: export audit kaydı (+1, module=kasa)', say('audit_log', "module = 'kasa' AND action = 'export'") === $ao + 1);
$r = get('kasa_cikti.php', ['kasa' => (string)$M, 'bicim' => 'xlsx']);
ok('xlsx (reports.export var): 200 + PK (zip) gövde, uyarı/hata yok, audit +1 (format=xlsx)', $r['kod'] === 200 && str_starts_with($r['govde'], 'PK') && $r['hata'] === null && !preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught)\b/', substr($r['govde'], 0, 300)) && say('audit_log', "module = 'kasa' AND action = 'export'") === $ao + 2,
    substr($r['govde'], 0, 200) . (string)$r['hata']);
$ao += 1;
$r = get('kasa_cikti.php', ['kasa' => (string)$M, 'bicim' => 'xlsx'], ['perms' => ['records.read']]);
ok('xlsx: reports.export yoksa forbidden, audit artmaz', str_contains((string)$r['hata'], 'forbidden') && say('audit_log', "module = 'kasa' AND action = 'export'") === $ao + 1);
$r = get('kasa_cikti.php', ['kasa' => (string)$M, 'bicim' => 'csv'], ['perms' => ['records.read']]);
ok('csv: reports.export yoksa forbidden', str_contains((string)$r['hata'], 'forbidden'));

echo "\n=== 10. v528 denetim düzeltmeleri ===\n";
// uzun liste: tek sayfada hepsi (eski ?sayfa= bağlantısı hata vermez)
$kc = kasa_kart_kaydet($db, ['ad' => 'Çok Sayfalı Kasa', 'tip' => 'nakit', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
for ($i = 0; $i < 105; $i++) { $x = kasa_hareket_ekle($db, kasa_t_hareket((int)$kc['id'], 'acilis', (string)(10 + $i) . ',00', ['aciklama' => 'Uzun liste ' . $i]), 1); if (empty($x['ok'])) break; }
$r = get('kasa_fisleri.php', ['kasa' => (string)$kc['id'], 'sayfa' => '9999']); $h = bolge($r['govde']);
ok('105 fiş tek listede; eski ?sayfa=9999 adresi hata vermez', count(satirlar($h)) === 105 && str_contains($h, 'id="kfToplam">105<') && uyari_yok($r), (string)count(satirlar($h)));
// belirsiz tutar (uç) + CSV formül enjeksiyonu
$r = post(['islem' => 'hareket_ekle', 'kasa_id' => (string)$M, 'tur' => 'acilis', 'tutar' => '1,500', 'tarih' => date('Y-m-d')]); $j = js($r);
ok('kasa_kaydet: "1,500" → 422 + alanlar.tutar "Tutar belirsiz: 1.500 için nokta kullanın (1.500), bir buçuk için 1,50 yazın."', $r['kod'] === 422 && ($j['alanlar']['tutar'] ?? '') === 'Tutar belirsiz: 1.500 için nokta kullanın (1.500), bir buçuk için 1,50 yazın.', $r['govde']);
$fk = kasa_kart_kaydet($db, ['ad' => 'Csv Kasa', 'tip' => 'nakit', 'para_birimi' => 'TRY', 'aktif' => '1', 'eksi_izin' => '1'], 1);
$fkalem = (int)$db->query("SELECT id FROM kasa_tanimlar WHERE tur = 'gider' ORDER BY id LIMIT 1")->fetchColumn();
kasa_hareket_ekle($db, kasa_t_hareket((int)$fk['id'], 'acilis', '10,00', ['aciklama' => '@SUM(A1)', 'evrak_no' => '=1+1']), 1);
kasa_hareket_ekle($db, kasa_t_hareket((int)$fk['id'], 'gider', '25,00', ['kalem_id' => (string)$fkalem, 'aciklama' => '-1 deneme', 'evrak_no' => '+evrak', 'eksiye_izin' => '1']), 1);
$r = get('kasa_cikti.php', ['kasa' => (string)$fk['id'], 'bicim' => 'csv']); $g = $r['govde'];
ok("CSV: metin hücreleri (evrak no '=1+1' / '+evrak', açıklama '@SUM(A1)') başına ' alır; ham =1+1 hücresi YOK", str_contains($g, "'=1+1") && str_contains($g, "'@SUM(A1)") && str_contains($g, "'+EVRAK") && !preg_match('/(^|;)"?=1\+1/m', $g), $g);
ok("CSV: SAYISAL hücreler (eksi bakiye -15,00 dahil) ve tarih ' ALMAZ", str_contains($g, ';-15,00') && !str_contains($g, "'-15,00") && !str_contains($g, "'-") && preg_match('/^\d{2}\.\d{2}\.\d{4};/m', $g) === 1 && !str_contains($g, "'" . date('d.m.Y')), $g);

siparis_test_bitir();
