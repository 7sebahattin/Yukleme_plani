<?php
// =========================================================
// scripts/sebo_oto_esleme_smoke.php — SEBO Eşleme › Otomatik eşleme (config/sebo_oto_esleme.php)
//   HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef php scripts/sebo_oto_esleme_smoke.php   → çıkış 0 = hepsi geçti
// Dosya tabanlı geçici SQLite; GERÇEK cari / stok / depo şemaları ve yazma çekirdekleri. SEBO'ya (Firebird) dokunmaz.
// Kapsam: önizleme yazmaz · aynı ad/kod → mevcut karta bağ (belirsizde en küçük id) · yoksa kart açılır (cari tip, stok tip/birim,
//         ambalaj/palet tipi + dara) · yalnız kod tutan karta bağlanmaz · şube/depo açılmaz · aynı adlı ikinci SEBO kartı yeni karta bağlanır (çift kart yok) · kullanıcı açılmaz ·
//         kapsam kullanılan/hepsi · silinmiş SEBO kartı işlenmez · ikinci çalıştırma boş · izin yoksa kart açılmaz ama eşler ·
//         sayfa + uç kapıları, CSRF, audit.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_oto_esleme.php';
sebo_oto_cekirdekleri_yukle();
require_once $ROOT . '/config/depo_core.php';   // yalnız test: yerel depo kurulumu (çekirdek depo açmaz)

putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
$ddl = function (PDO $p, string $ad, string $d): void { [$c, $ix] = siparis_ddl_sqlite($d); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
foreach (['_cari_ddl_calistir', '_stok_ddl_calistir', '_depo_ddl_calistir', '_sebo_ddl_calistir'] as $k) $GLOBALS[$k] = $ddl;
cari_t_sema_kur($db); cari_ek_migrate($db);
stok_migrate($db); stok_ek_migrate($db); stok_ihracat_migrate($db);
depo_migrate($db); depo_onbellek_sifirla();
sebo_kopru_migrate($db);
$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };

echo "=== 1. Hazırlık ===\n";
ok('şemalar hazır (cari, stok + ek, depo, sebo)', cari_hazir($db) && stok_hazir($db) && stok_ek_hazir($db) && depo_hazir($db) && sebo_kopru_hazir($db));
$c1 = cari_kart_kaydet($db, ['kod' => 'C00001', 'unvan' => 'ÖRNEK MÜŞTERİ A.Ş.', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
$c2 = cari_kart_kaydet($db, ['kod' => 'C00002', 'unvan' => 'ÇİFT ADLI', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
$c3 = cari_kart_kaydet($db, ['kod' => 'C00003', 'unvan' => 'ÇİFT ADLI', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
$s1 = stok_kart_kaydet($db, ['ad' => 'NAR', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1'], 1)['id'];
$d1 = depo_ekle($db, ['ad' => 'MERKEZ'])['id'];
ok('yerel örnek kartlar açıldı', $c1 && $c2 && $c3 && $s1 && $d1);

$kart = function (string $tur, string $anahtar, string $kod, string $ad, int $kul = 0, array $rol = [], ?float $kg = null, int $silindi = 0, int $pasif = 0) use ($db): void {
    $simdi = date('Y-m-d H:i:s');
    $db->prepare('INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, tip, pasif, agirlik, ek, ozet_hash, silindi, ilk_gorulme, son_gorulme, updated_at, kullanim_say, kullanim)
                  VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$tur, $anahtar, ctype_digit($anahtar) ? (int)$anahtar : null, $kod, $ad, $pasif, $kg, sha1($anahtar), $silindi, $simdi, $simdi, $simdi, $kul, $rol ? json_encode($rol) : null]);
};
$kart('cari', '21', '120.01', 'Örnek Müşteri A.Ş.', 5, ['musteri' => 5]);
$kart('cari', '22', '120.02', 'çift adlı', 3, ['musteri' => 3]);
$kart('cari', '23', '320.05', 'Yeni Müstahsil', 4, ['mustahsil' => 4]);
$kart('cari', '24', 'X Y', 'YENİ MÜSTAHSİL', 2, ['mustahsil' => 2]);       // aynı ad, geçersiz kod → yeni açılan karta bağlanmalı
$kart('cari', '25', '120.09', 'KULLANILMAYAN CARİ', 0);
$kart('cari', '26', '120.10', 'SİLİNMİŞ CARİ', 9, ['musteri' => 9], null, 1);
$kart('cari', '27', '120.11', 'ELLE EŞLİ', 1, ['musteri' => 1]);
$kart('cari', '28', '120.12', 'İKİ ROLLÜ', 2, ['musteri' => 1, 'mustahsil' => 1]);
$kart('stok', '31', 'S31', 'Nar', 7);
$kart('stok', '32', 'S32', 'ELMA', 2);
$kart('ambalaj', '41', 'A41', 'PLASTİK KASA', 6, [], 1.8);
$kart('palet', '51', 'P51', 'EURO PALET', 6, [], 25.0);
$kart('sube', '61', '1', 'Merkez', 6);
$kart('depo', '71', '1', 'SOĞUK HAVA', 0);
$kart('cari', '29', 'C00001', 'BAŞKA FİRMA', 1, ['musteri' => 1]);   // kodu yerel C00001 ile aynı, adı farklı → bağlanmamalı
$kart('kullanici', 'SEBOKUL1', 'SEBOKUL1', 'KULLANICI 1', 5);
$kart('kullanici', 'SEBOKUL9', 'SEBOKUL9', 'YABANCI', 1);
sebo_esleme_kaydet($db, 'cari', '27', (int)$c1, false, 'ELLE', 1);
$tumIzin = ['cari' => true, 'stok' => true];

echo "\n=== 2. Önizleme ===\n";
$esSay = (int)$tek('SELECT COUNT(*) FROM sebo_esleme');
$cariSay = (int)$tek('SELECT COUNT(*) FROM cari_kartlar');
$on = sebo_oto_esle($db, 'kullanilan', false, 1, $tumIzin);
$tt = $on['turler'];
ok('önizleme hiçbir şey yazmaz', (int)$tek('SELECT COUNT(*) FROM sebo_esleme') === $esSay && (int)$tek('SELECT COUNT(*) FROM cari_kartlar') === $cariSay);
ok('önizleme cari: 2 mevcut (21, 22) + 3 yeni kart (23, 28, 29) + 24 sanal yeni karta eşlenir', $tt['cari']['esle'] === 3 && $tt['cari']['yeni'] === 3, json_encode($tt['cari']));
ok('önizleme stok 1+1 · ambalaj 0+1 · palet 0+1 · şube 1+0 · depo açılmaz (atla + neden)', [$tt['stok']['esle'], $tt['stok']['yeni'], $tt['ambalaj']['yeni'], $tt['palet']['yeni'], $tt['sube']['esle'], $tt['depo']['yeni'], $tt['depo']['atla']] === [1, 1, 1, 1, 1, 0, 1] && str_contains($tt['depo']['neden'], 'Depo Tanımları'));
ok('önizleme kullanıcı: 1 eşlenir, 1 atlanır (açılmaz) + neden', $tt['kullanici']['esle'] === 1 && $tt['kullanici']['atla'] === 1 && str_contains($tt['kullanici']['neden'], 'elle'));

echo "\n=== 3. Uygula ===\n";
$r = sebo_oto_esle($db, 'kullanilan', true, 1, $tumIzin);
ok('uygulama sonucu önizlemeyle aynı, hata yok', $r['toplam'] === $on['toplam'] && $r['toplam']['hata'] === 0, json_encode($r['toplam']) . json_encode($on['toplam']));
$yer = static fn(string $tur, string $a) => $tek('SELECT yerel_id FROM sebo_esleme WHERE tur = ? AND sebo_anahtar = ?', [$tur, $a]);
ok('aynı ad (TR harf-duyarsız) → mevcut kart; belirsizde en küçük id', (int)$yer('cari', '21') === (int)$c1 && (int)$yer('cari', '22') === (int)$c2);
$yeniC = cari_kart_oku($db, (int)$yer('cari', '23'));
ok('yeni cari: ad SEBO adı BÜYÜK HARF, kod SEBO kodu, tip müstahsil', $yeniC['unvan'] === 'YENİ MÜSTAHSİL' && $yeniC['kod'] === '320.05' && $yeniC['tip'] === 'mustahsil', json_encode($yeniC, JSON_UNESCAPED_UNICODE));
ok('aynı adlı ikinci SEBO kartı yeni karta bağlandı (çift kart açılmadı); ilk bağ birincil',
    (int)$yer('cari', '24') === (int)$yeniC['id'] && (int)$tek("SELECT COUNT(*) FROM cari_kartlar WHERE unvan = 'YENİ MÜSTAHSİL'") === 1
    && (int)$tek("SELECT birincil FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='23'") === 1 && (int)$tek("SELECT birincil FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='24'") === 0);
ok('iki rollü cari → tip "ikisi" yoksa müşteri', in_array(cari_kart_oku($db, (int)$yer('cari', '28'))['tip'], ['ikisi', 'musteri'], true));
ok('kullanılmayan (25) ve SEBO\'da silinmiş (26) işlenmedi; elle eşleme (27) değişmedi', $yer('cari', '25') === false && $yer('cari', '26') === false
    && $tek("SELECT notu FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='27'") === 'ELLE');
ok('not "OTOMATİK EŞLEME"', $tek("SELECT notu FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='21'") === SEBO_OTO_NOT);
ok('stok: "Nar" → mevcut NAR; ELMA yeni ürün kartı (kg)', (int)$yer('stok', '31') === (int)$s1 && ($k = stok_kart_oku($db, (int)$yer('stok', '32'))) && $k['tip'] === 'urun' && $k['ana_birim'] === 'kg' && $k['ad'] === 'ELMA');
$ka = stok_kart_oku($db, (int)$yer('ambalaj', '41'));
$pa = stok_kart_oku($db, (int)$yer('palet', '51'));
ok('ambalaj: malzeme + ambalaj tipi KASA + dara 1,8', $ka['tip'] === 'malzeme' && (int)$ka['ambalaj_tip_id'] === sebo_oto_ambalaj_tip_id($db, 'kasa') && abs((float)$ka['birim_dara_kg'] - 1.8) < 0.001, json_encode($ka));
ok('palet: ambalaj tipi PALET + dara 25; eşleme seçeneklerinde görünür', (int)$pa['ambalaj_tip_id'] === sebo_oto_ambalaj_tip_id($db, 'palet') && abs((float)$pa['birim_dara_kg'] - 25) < 0.001 && isset(sebo_yerel_secenekler($db, 'palet')[(int)$pa['id']]));
ok('şube "Merkez" → mevcut depo MERKEZ; depo SOĞUK HAVA AÇILMADI', (int)$yer('sube', '61') === (int)$d1 && $yer('depo', '71') === false && (int)$tek('SELECT COUNT(*) FROM depolar') === 1);
ok('yalnız kod tutan (C00001, ad farklı) karta BAĞLANMAZ; yeni kart açılır', (int)$yer('cari', '29') !== (int)$c1 && cari_kart_oku($db, (int)$yer('cari', '29'))['unvan'] === 'BAŞKA FİRMA');
ok('tek kart doğrudan id ile bulunur (liste sınırına takılmaz)', array_keys(sebo_yerel_secenekler($db, 'cari', (int)$c2)) === [(int)$c2] && sebo_yerel_secenekler($db, 'cari', 999999) === []);
ok('kullanıcı: ad eşleşen bağlandı; yabancı açılmadı', (int)$yer('kullanici', 'SEBOKUL1') === 1 && $yer('kullanici', 'SEBOKUL9') === false && (int)$tek('SELECT COUNT(*) FROM users') === 3);
ok('audit: özet "oto_esle" + kart create kayıtları', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_esleme' AND action='oto_esle'") === 1
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='cari' AND action='create'") >= 5 && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='stok' AND action='create'") >= 4);

echo "\n=== 4. Tekrar, kapsam, izin ===\n";
$r2 = sebo_oto_esle($db, 'kullanilan', true, 1, $tumIzin);
ok('ikinci çalıştırma: eşlenecek/açılacak kart yok', $r2['toplam']['esle'] === 0 && $r2['toplam']['yeni'] === 0);
$h = sebo_oto_esle($db, 'hepsi', false, 1, $tumIzin);
ok('kapsam "hepsi": kullanılmayan cari (25) de yeni açılır; silinmiş yine yok', $h['turler']['cari']['yeni'] === 1 && $h['turler']['cari']['esle'] === 0);
$kart('stok', '33', 'S33', 'AYVA', 1);
$kart('stok', '34', 'S34', 'elma', 1);
$iz = sebo_oto_esle($db, 'kullanilan', true, 1, ['cari' => false, 'stok' => false]);
ok('izin yokken: kart açılmaz (atla + neden), eşleşen yine eşlenir', $iz['turler']['stok']['atla'] === 1 && $iz['turler']['stok']['esle'] === 1 && str_contains($iz['turler']['stok']['neden'], 'yetkiniz yok')
    && $yer('stok', '33') === false && (int)$yer('stok', '34') === (int)$yer('stok', '32'));
try { sebo_oto_esle($db, 'uydurma', false, 1, $tumIzin); $ok = false; } catch (InvalidArgumentException $e) { $ok = true; }
ok('geçersiz kapsam reddedilir', $ok);

echo "\n=== 5. Sayfa + uç ===\n";
$CSRF = 'test-csrf-belirteci';
$rw = ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit', 'ui.sebo.oto_esle'];
$r = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit'], 'get' => ['oto' => 'hepsi']]);
ok('read+edit ama ui.sebo.oto_esle YOK: kart görünmez (varsayılan kapalı)', $r['hata'] === null && !str_contains($r['govde'], 'oto-esleme'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit'], 'post' => ['islem' => 'oto_esle', 'kapsam' => 'hepsi', 'csrf' => 'test-csrf-belirteci']]);
ok('read+edit ama ui.sebo.oto_esle YOK: oto_esle POST reddedilir', $r['kod'] === 403 || str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden'));
$r = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true]);
ok('önizleme yalnız istenince: ?oto yokken tablo/düğme yok, Önizle var', $r['hata'] === null && str_contains($r['govde'], 'id="oto-esleme"') && str_contains($r['govde'], '>Önizle<') && !str_contains($r['govde'], 'value="oto_esle"'));
ok('içerik kataloğu: ui.sebo.oto_esle since = 0, tohumda yok', (function () use ($ROOT): bool { foreach (role_content_catalog() as $gr) foreach ($gr as $ogeler) if (isset($ogeler['ui.sebo.oto_esle'])) return (int)($ogeler['ui.sebo.oto_esle']['since'] ?? -1) === 0 && !str_contains((string)file_get_contents($ROOT . '/config/helpers.php'), 'ui.sebo.oto_esle'); return false; })());
$r = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read']]);
ok('yalnız read: Özet açılır, otomatik eşleme kartı YOK', $r['hata'] === null && str_contains($r['govde'], 'Eşleşme raporu') && !str_contains($r['govde'], 'oto-esleme'), (string)$r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read'], 'post' => ['islem' => 'oto_esle', 'kapsam' => 'hepsi', 'csrf' => $CSRF]]);
ok('yalnız read: oto_esle POST reddedilir', $r['kod'] === 403 || str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden'), json_encode([$r['kod'], $r['hata'], $r['flash']], JSON_UNESCAPED_UNICODE));
$r = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['oto' => 'hepsi']]);
ok('yönetici: kart + önizleme tablosu + düğme (hepsi kapsamı seçili)', $r['hata'] === null && str_contains($r['govde'], 'id="oto-esleme"') && str_contains($r['govde'], 'value="hepsi" selected') && str_contains($r['govde'], 'name="islem" value="oto_esle"'), (string)$r['hata'] . substr(strip_tags($r['govde']), -1500));
$r = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'oto_esle', 'kapsam' => 'hepsi']]);
ok('CSRF yoksa yazma yok', $yer('cari', '25') === false);
$r = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => false, 'perms' => $rw, 'post' => ['islem' => 'oto_esle', 'kapsam' => 'hepsi', 'csrf' => $CSRF]]);
ok('read+edit+ui.sebo.oto_esle (cari/stok izni yok): yalnız eşler, kart açmaz; flash özet', $r['hata'] === null && $yer('cari', '25') === false && $yer('stok', '33') === false && str_contains((string)json_encode($r['flash'], JSON_UNESCAPED_UNICODE), 'Otomatik eşleme'), json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
$r = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'oto_esle', 'kapsam' => 'hepsi', 'csrf' => $CSRF]]);
ok('yönetici uç: hepsi kapsamında 25 ve 33 açılıp eşlendi; Özet\'e döner', $r['hata'] === null && $yer('cari', '25') !== false && $yer('stok', '33') !== false
    && (bool)array_filter($r['basliklar'], fn($x) => str_contains($x, 'sebo_esleme.php?sekme=ozet')), json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
ok('kaydet ucuna GET → 405', cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true])['kod'] === 405);
ok('çekirdek SEBO\'ya yazmaz (Firebird yüklenmez)', !str_contains((string)file_get_contents($ROOT . '/config/sebo_oto_esleme.php'), 'sebo_firebird'));

siparis_test_bitir();
