<?php
// =========================================================
// scripts/sebo_ana_esleme_smoke.php — SEBO ana sistem: eşleşmeyenin karşılığı kendiliğinden açılır (config/sebo_ana_esleme.php)
//   php scripts/sebo_ana_esleme_smoke.php   → çıkış 0 = hepsi geçti
// Dosya tabanlı geçici SQLite; GERÇEK cari / stok / depo / fatura çekirdekleri. SEBO'ya (Firebird) dokunmaz.
// Kapsam: yedi tür · kesin ad eşleşmesi · birim SEBO'dan · pasif / silinmiş kart · adsız kart açılmaz · yönetici hesabına bağlanmaz ·
//         girişsiz kullanıcı · çift çalıştırma boş · birim düzeltme (hareketsiz / hareketli) · kopma sorusu + tek onay · kaldırılan
//         eşleme geri gelmez · açılamayan kart 1 saat sonra denenir · durdurma · dış belgede pasif kart · sayfa + uç kapıları.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_ana_esleme.php';
sebo_oto_cekirdekleri_yukle();

putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
$ddl = function (PDO $p, string $ad, string $d): void { [$c, $ix] = siparis_ddl_sqlite($d); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
foreach (['_cari_ddl_calistir', '_stok_ddl_calistir', '_depo_ddl_calistir', '_sebo_ddl_calistir'] as $k) $GLOBALS[$k] = $ddl;
cari_t_sema_kur($db); cari_ek_migrate($db);
stok_migrate($db); stok_ek_migrate($db); stok_ihracat_migrate($db);
depo_migrate($db); depo_onbellek_sifirla();
sebo_kopru_migrate($db);
$db->exec('ALTER TABLE users ADD COLUMN password_hash TEXT');
$db->exec("ALTER TABLE users ADD COLUMN email TEXT NOT NULL DEFAULT ''");
$db->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, name TEXT)');
$db->exec('CREATE TABLE user_roles (user_id INT, role_id INT)');
$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$satir = static function (string $q, array $p = []) use ($db): array { $st = $db->prepare($q); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC)[0] ?? []; };
$bag = static fn(string $tur, string $a): array => $satir('SELECT * FROM sebo_esleme WHERE tur = ? AND sebo_anahtar = ?', [$tur, $a]);
$kart = static function (string $tur, string $anahtar, string $kod, string $ad, array $a = []) use ($db): void {
    $a += ['pasif' => 0, 'silindi' => 0, 'kul' => 0, 'ek' => null, 'kg' => null, 'ilk' => date('Y-m-d H:i:s', time() - 86400)];
    $simdi = date('Y-m-d H:i:s');
    $db->prepare('INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, tip, pasif, agirlik, ek, ozet_hash, silindi, ilk_gorulme, son_gorulme, updated_at, kullanim_say) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$tur, $anahtar, ctype_digit($anahtar) ? (int)$anahtar : null, $kod, $ad, $a['pasif'], $a['kg'], $a['ek'] !== null ? json_encode($a['ek']) : null, sha1($anahtar), $a['silindi'], $a['ilk'], $simdi, $simdi, $a['kul']]);
};

echo "=== 1. Eşleşmeyen her kartın karşılığı ===\n";
$c1 = (int)cari_kart_kaydet($db, ['kod' => 'C1', 'unvan' => 'ÖRNEK MÜŞTERİ A.Ş.', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
$c2 = (int)cari_kart_kaydet($db, ['kod' => 'C2', 'unvan' => 'PASİF DURAN', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
cari_kart_durum($db, $c2, false, 1);
$d1 = (int)depo_ekle($db, ['ad' => 'MERKEZ'])['id'];
foreach ([['admin', 'Yönetici', 1], ['ayse', 'Kullanıcı 9', 1]] as [$u, $g, $x]) $db->prepare('INSERT INTO users (username, password_hash, display_name, is_active) VALUES (?, ?, ?, ?)')->execute([$u, 'x', $g, $x]);
depo_gecis_uygula($db); depo_onbellek_sifirla();
$aid = (int)$tek("SELECT id FROM users WHERE username = 'admin'");
$db->exec("INSERT INTO roles (slug, name) SELECT 'admin', 'Yönetici' WHERE NOT EXISTS (SELECT 1 FROM roles WHERE slug = 'admin')");
$db->prepare("INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE slug = 'admin' AND NOT EXISTS (SELECT 1 FROM user_roles WHERE user_id = ?)")->execute([$aid, $aid]);

$kart('cari', '1', '120.1', 'Örnek Müşteri A.Ş.');
$kart('cari', '2', '120.2', 'örnek müşteri a.ş.');                                   // SEBO'da aynı adlı ikinci kart → kendi karşılığı açılır
$kart('cari', '3', '120.3', 'Pasif Duran');                                           // bizde pasif, SEBO'da aktif → bağlanır + aktifleşir
$kart('cari', '4', '120.4', 'ESKİ MÜŞTERİ', ['pasif' => 1]);
$kart('cari', '5', '120.5', 'SİLİNMİŞ KULLANILAN', ['silindi' => 1, 'kul' => 20]);
$kart('cari', '6', '120.6', 'SİLİNMİŞ KULLANILMAYAN', ['silindi' => 1]);
$kart('cari', '345', '', '', ['kul' => 26]);                                          // adı hiç okunmamış
$kart('stok', '11', 'S11', 'DEPO İŞÇİLİK', ['ek' => ['birim_ref' => 1]]);
$kart('stok', '12', 'S12', 'NAR', ['ek' => ['birim_ref' => 2]]);
$kart('stok', '13', 'S13', 'HORTUM', ['ek' => ['birim_ref' => 3]]);
$kart('stok', '14', 'S14', 'BİRİMİ OKUNMAMIŞ');
$kart('ambalaj', '21', 'A21', 'PLASTİK KASA', ['kg' => 1.8]);
$kart('palet', '31', 'P31', 'EURO PALET', ['kg' => 25]);
$kart('sube', '41', '1', 'Merkez');
$kart('sube', '42', '2', 'YENİ ŞUBE');
$kart('depo', '51', '1', 'MERKEZ');
$kart('depo', '52', '2', 'KAPANMIŞ DEPO', ['pasif' => 1]);
$kart('kullanici', 'Admin', 'Admin', 'Admin');
$kart('kullanici', 'T-MALKABUL', 'T-MALKABUL', '');
$kart('kullanici', 'KUL2', 'KUL2', 'KULLANICI 9');
$r = sebo_ana_isle($db, 60.0);
ok('hepsi tek turda, hatasız', $r['hata'] === 0 && !$r['kalan'] && $r['eslenen'] === 5 && $r['acilan'] === 13, json_encode($r, JSON_UNESCAPED_UNICODE));
ok('aynı adlı kart: ilki mevcut karta, ikincisi kendi kartına (notunda BENZER)', (int)$bag('cari', '1')['yerel_id'] === $c1 && (int)$bag('cari', '2')['yerel_id'] !== $c1 && str_contains((string)$bag('cari', '2')['notu'], 'BENZER: C1'), json_encode($bag('cari', '2'), JSON_UNESCAPED_UNICODE));
ok('bizde pasif, SEBO\'da aktif kart: bağlanır ve aktifleşir', (int)$bag('cari', '3')['yerel_id'] === $c2 && (int)$tek('SELECT aktif FROM cari_kartlar WHERE id = ?', [$c2]) === 1);
$akt = static fn(string $tur, string $a): int => (int)$tek('SELECT aktif FROM ' . ($tur === 'cari' ? 'cari_kartlar' : ($tur === 'depo' ? 'depolar' : 'stok_kartlar')) . ' WHERE id = ?', [(int)$bag($tur, $a)['yerel_id']]);
ok('SEBO\'da pasif / silinmiş kart: karşılığı pasif açılır', $akt('cari', '4') === 0 && $akt('cari', '5') === 0 && $akt('depo', '52') === 0);
ok('silinmiş ve hiç kullanılmamış kart ile adı okunmamış kart açılmaz', !$bag('cari', '6') && !$bag('cari', '345'));
$birim = static fn(string $tur, string $a): string => (string)$tek('SELECT ana_birim FROM stok_kartlar WHERE id = ?', [(int)$bag($tur, $a)['yerel_id']]);
ok('birim SEBO\'dan: ADET / KG / M; okunmadıysa kg; kasa ve palet adet', [$birim('stok', '11'), $birim('stok', '12'), $birim('stok', '13'), $birim('stok', '14'), $birim('ambalaj', '21'), $birim('palet', '31')] === ['adet', 'kg', 'm', 'kg', 'adet', 'adet']);
ok('şube ve depo: aynı adlı depo tek kayıt, yenisi açılır', (int)$bag('sube', '41')['yerel_id'] === $d1 && (int)$bag('depo', '51')['yerel_id'] === $d1 && (string)$tek('SELECT ad FROM depolar WHERE id = ?', [(int)$bag('sube', '42')['yerel_id']]) === 'YENİ ŞUBE');
$ka = $satir('SELECT * FROM users WHERE id = ?', [(int)$bag('kullanici', 'Admin')['yerel_id']]); $kt = $satir('SELECT * FROM users WHERE id = ?', [(int)$bag('kullanici', 'T-MALKABUL')['yerel_id']]);
ok('SEBO Admin bizim yöneticiye bağlanmaz; ayrı ve girişsiz kayıt', (int)$ka['id'] !== $aid && (int)$ka['is_active'] === 0 && !password_verify('', (string)$ka['password_hash']) && !password_verify('!', (string)$ka['password_hash']) && (int)$tek('SELECT COUNT(*) FROM user_roles WHERE user_id = ?', [(int)$ka['id']]) === 0, json_encode($ka));
ok('adı olmayan SEBO kullanıcısı kullanıcı adıyla açılır', $kt['username'] === 'sebo.t.malkabul' && $kt['display_name'] === 'T-MALKABUL' && (int)$kt['is_active'] === 0, json_encode($kt));
ok('yönetici olmayan aynı adlı kullanıcıya bağlanır', $satir('SELECT * FROM users WHERE id = ?', [(int)$bag('kullanici', 'KUL2')['yerel_id']])['username'] === 'ayse');
$n = (int)$tek('SELECT COUNT(*) FROM cari_kartlar'); $r = sebo_ana_isle($db);
ok('ikinci çalıştırma hiçbir şey açmaz', $r['eslenen'] + $r['acilan'] + $r['hata'] + $r['birim'] === 0 && $n === (int)$tek('SELECT COUNT(*) FROM cari_kartlar'));
$d = sebo_ana_durum($db);
ok('bekleyen kalmadı → ikiz; adsız kart ayrı listede', $d['ikiz'] && count($d['sinif']['adsiz']) === 1 && $d['acilan'] === 13, json_encode([$d['ikiz'], $d['acilan']]));
ok('durum satırları köprü okuma listesine karışmaz', !array_filter(array_keys(sebo_sync_state_hepsi($db)), static fn($k): bool => str_starts_with((string)$k, 'oto:')));

echo "\n=== 2. Yanlış birimle açılmış eski kartlar ===\n";
$u1 = (int)stok_kart_kaydet($db, ['ad' => 'İŞÇİLİK BAYAN', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '20'], 1)['id'];
$u2 = (int)stok_kart_kaydet($db, ['ad' => 'HAREKETLİ', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1'], 1)['id'];
$kart('stok', '15', 'S15', 'İŞÇİLİK BAYAN', ['ek' => ['birim_ref' => 1]]);
$kart('stok', '16', 'S16', 'HAREKETLİ', ['ek' => ['birim_ref' => 1]]);
sebo_esleme_kaydet($db, 'stok', '15', $u1, false, 'ELLE', 1); sebo_esleme_kaydet($db, 'stok', '16', $u2, false, 'ELLE', 1);
$neden = (int)$tek("SELECT id FROM stok_tanimlar WHERE tur = 'giris_neden' AND aktif = 1 LIMIT 1");
$fis = stok_fis_kaydet($db, ['tur' => 'giris', 'tarih' => date('Y-m-d'), 'depo' => 'MERKEZ', 'neden_id' => $neden, 'cari_id' => (string)$c1, 'istek_anahtari' => 'ana-1', 'para_birimi' => 'TRY', 'satir' => [['kart_id' => (string)$u2, 'miktar' => '100', 'birim_fiyat' => '1', 'kdv_orani' => '1']]], 1, null, ['depolar' => ['MERKEZ']]);
ok('hareket yazıldı (hazırlık)', !empty($fis['ok']), json_encode($fis, JSON_UNESCAPED_UNICODE));
$r = sebo_ana_isle($db);
$ub = static fn(int $id): string => (string)$tek('SELECT ana_birim FROM stok_kartlar WHERE id = ?', [$id]);
ok('kullanılmamış kart SEBO birimine çevrilir, hareketli karta dokunulmaz', $r['birim'] === 1 && $ub($u1) === 'adet' && $ub($u2) === 'kg', json_encode([$r, $ub($u1), $ub($u2)]));
ok('hareketli kart durumda görünür', array_column(sebo_ana_durum($db)['birim'], 'id') === [$u2]);

echo "\n=== 3. Yalnız kopmadan sonra sorulur ===\n";
$db->exec("UPDATE sebo_kopru SET durum_istek = 'calis' WHERE id = 1");
$nabiz = static fn(): array => sebo_kopru_nabiz($db, ['surum' => '1.31.0', 'durum' => []], '127.0.0.1');
$nabiz();
$kart('cari', '61', '', 'NORMAL AKIŞTA AÇILAN', ['ilk' => date('Y-m-d H:i:s')]);
$nabiz();
ok('normal çalışırken yeni kart sorulmadan açılır (nabızda)', (bool)$bag('cari', '61') && sebo_ana_kopma($db) === null);
$once = date('Y-m-d H:i:s', time() - 900);
$db->prepare('UPDATE sebo_kopru SET son_nabiz = ? WHERE id = 1')->execute([$once]);
$db->prepare('INSERT INTO sebo_sync_state (kapsam, kayit_say, guncelleme) VALUES (?, 0, ?)')->execute(['kart:cari', date('Y-m-d H:i:s')]);
$nabiz();
ok('uzun süren tur kopma sayılmaz (ajan paket göndermiş)', sebo_ana_kopma($db) === null);
$db->prepare('UPDATE sebo_kopru SET son_nabiz = ? WHERE id = 1')->execute([$once]);
$db->prepare("UPDATE sebo_sync_state SET guncelleme = ? WHERE kapsam NOT LIKE 'oto:%'")->execute([$once]);
$kart('cari', '62', '', 'KOPMADAN ÖNCE BEKLEYEN', ['ilk' => date('Y-m-d H:i:s', time() - 5000)]);
$nabiz();
ok('kopma algılandı; kopmadan önceki bekleyen yine sorulmadan açılır', sebo_ana_kopma($db) !== null && (bool)$bag('cari', '62'));
$kart('cari', '63', '', 'KOPMADA AÇILAN 1', ['ilk' => date('Y-m-d H:i:s')]);
$kart('cari', '64', '', 'KOPMADA AÇILAN 2', ['ilk' => date('Y-m-d H:i:s')]);
$kart('stok', '65', '', 'NAR', ['ilk' => date('Y-m-d H:i:s')]);
$narId = (int)stok_kart_kaydet($db, ['ad' => 'LİMON', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1'], 1)['id'];
$kart('stok', '66', '', 'limon', ['ilk' => date('Y-m-d H:i:s'), 'ek' => ['birim_ref' => 2]]);
$nabiz();
ok('kopma sırasında görülen kart açılmaz, sorulur; kesin ad eşleşmesi sorulmaz', !$bag('cari', '63') && !$bag('cari', '64') && (int)($bag('stok', '66')['yerel_id'] ?? 0) === $narId && count(sebo_ana_durum($db)['sinif']['sorulur']) === 3 && !sebo_ana_durum($db)['ikiz']);
$r = sebo_ana_soru_onayla($db, 1);
ok('tek onay hepsini açar, soru kapanır', $r['acilan'] === 3 && $bag('cari', '63') && $bag('cari', '64') && $bag('stok', '65') && sebo_ana_kopma($db) === null && sebo_ana_durum($db)['ikiz'], json_encode($r));
ok('onaylayan bağda yazılı', (int)$bag('cari', '63')['created_by'] === 1);
sebo_kopru_hata_kaydet($db, ['kategori' => 'sorgu', 'mesaj' => 'x']);
ok('sorgu hatası kopma değil', sebo_ana_kopma($db) === null);
sebo_kopru_hata_kaydet($db, ['kategori' => 'baglanti', 'mesaj' => 'x']);
ok('Firebird bağlantı hatası kopma sayılır', sebo_ana_kopma($db) !== null);
$db->prepare("UPDATE sebo_sync_state SET son_uzlastirma = ? WHERE kapsam = 'oto:kopma'")->execute([date('Y-m-d H:i:s', time() - 5)]);
$nabiz();
ok('eşleşmeyen yoksa soru kendiliğinden kapanır', sebo_ana_kopma($db) === null);
$db->exec("UPDATE sebo_kopru SET durum_istek = 'dur' WHERE id = 1");
$db->prepare('UPDATE sebo_kopru SET son_nabiz = ? WHERE id = 1')->execute([$once]);
$nabiz();
ok('"Durdur" kopma değildir', sebo_ana_kopma($db) === null);

echo "\n=== 4. Kaldırılan, açılamayan, durdurulan ===\n";
$db->exec("UPDATE sebo_kopru SET durum_istek = 'calis' WHERE id = 1");
sebo_esleme_kaldir($db, 'cari', '61', 1); sebo_ana_haric($db, 'cari', '61', true);
sebo_ana_isle($db);
ok('kullanıcının kaldırdığı eşleme kendiliğinden geri gelmez', !$bag('cari', '61') && count(sebo_ana_durum($db)['sinif']['haric']) === 1);
ok('istenirse yeniden alınır ve aynı kartına bağlanır', sebo_ana_haric_temizle($db, 1) === 1 && sebo_ana_isle($db)['eslenen'] === 1 && (bool)$bag('cari', '61'));
$kart('cari', '71', '', 'X');
$r1 = sebo_ana_isle($db); $r2 = sebo_ana_isle($db);
ok('açılamayan kart nedeniyle listelenir, hemen yeniden denenmez', $r1['hata'] === 1 && $r2['hata'] === 0 && str_contains((string)sebo_ana_durum($db)['sinif']['hata'][0]['sinif_neden'], 'kısa'));
$db->prepare("UPDATE sebo_sync_state SET guncelleme = ? WHERE kapsam = 'oto:hata:cari:71'")->execute([date('Y-m-d H:i:s', time() - 7200)]);
$db->exec("UPDATE sebo_kartlar SET ad = 'XY LTD' WHERE sebo_anahtar = '71'");
ok('bir saat sonra yeniden denenir ve hata satırı silinir', sebo_ana_isle($db)['acilan'] === 1 && sebo_ana_satirlar($db, 'hata:') === []);
echo "\n=== 4b. Kesin olmayan eş, yarım kalan kart, çevrim birimi, yeniden çalıştırma ===\n";
$ck = static fn(array $g): int => (int)cari_kart_kaydet($db, $g + ['kod' => '', 'tip' => 'musteri', 'para_birimi' => 'TRY', 'aktif' => '1'], 1)['id'];
$vA = $ck(['unvan' => 'AYNI AD TİCARET', 'vergi_no' => '1111111114']);
$kart('cari', '201', '', 'Aynı Ad Ticaret', ['ek' => ['vtck' => '2222222224']]);
$i1 = $ck(['unvan' => 'İKİ EŞLİ', 'vergi_no' => '3333333339']); $i2 = $ck(['unvan' => 'İKİ EŞLİ', 'vergi_no' => '4444444444']);
$kart('cari', '202', '', 'İki Eşli', ['ek' => ['vtck' => '4444444444']]);
$b1 = $ck(['unvan' => 'BELİRSİZ']); $b2 = $ck(['unvan' => 'BELİRSİZ']);
$kart('cari', '203', '', 'Belirsiz');
sebo_ana_isle($db);
ok('vergi numarası çelişen aynı adlı cariye bağlanmaz, notunda BENZER', (int)$bag('cari', '201')['yerel_id'] !== $vA && str_contains((string)$bag('cari', '201')['notu'], 'BENZER'));
ok('iki eşten vergi numarası tutana bağlanır', (int)$bag('cari', '202')['yerel_id'] === $i2);
ok('ayırt edilemeyen iki eşte seçim yapılmaz: yeni kart', !in_array((int)$bag('cari', '203')['yerel_id'], [$b1, $b2], true) && str_contains((string)$bag('cari', '203')['notu'], 'BENZER'));
$kart('cari', '204', '', 'YARIM KALAN', ['silindi' => 1, 'kul' => 3]);
$db->exec("CREATE TRIGGER engel BEFORE INSERT ON sebo_esleme WHEN NEW.sebo_anahtar = '204' BEGIN SELECT RAISE(ABORT, 'engel'); END");
sebo_ana_isle($db);
$y = (int)$tek("SELECT id FROM cari_kartlar WHERE unvan = 'YARIM KALAN'");
$db->exec('DROP TRIGGER engel');
sebo_ana_sil($db, 'hata:cari:204');
sebo_ana_isle($db);
ok('bağı yazılamayan kart ikinci kez açılmaz ve pasifliği uygulanır', $y > 0 && (int)($bag('cari', '204')['yerel_id'] ?? 0) === $y && (int)$tek("SELECT COUNT(*) FROM cari_kartlar WHERE unvan = 'YARIM KALAN'") === 1 && (int)$tek('SELECT aktif FROM cari_kartlar WHERE id = ?', [$y]) === 0 && sebo_ana_satirlar($db, 'yarim:') === []);
$z1 = (int)stok_kart_kaydet($db, ['ad' => 'ÇEVRİMLİ BEŞ', 'tip' => 'urun', 'ana_birim' => 'kg', 'cevrim_birim' => 'adet', 'cevrim_katsayi' => '5', 'kdv_orani' => '1'], 1)['id'];
$z2 = (int)stok_kart_kaydet($db, ['ad' => 'ÇEVRİMLİ ÜÇ', 'tip' => 'urun', 'ana_birim' => 'kg', 'cevrim_birim' => 'adet', 'cevrim_katsayi' => '3', 'kdv_orani' => '1'], 1)['id'];
$kart('stok', '205', 'S205', 'ÇEVRİMLİ BEŞ', ['ek' => ['birim_ref' => 1]]); $kart('stok', '206', 'S206', 'ÇEVRİMLİ ÜÇ', ['ek' => ['birim_ref' => 1]]);
sebo_ana_isle($db);
$zk = static fn(int $id): array => array_map('strval', array_values($satir('SELECT ana_birim, cevrim_birim, cevrim_katsayi FROM stok_kartlar WHERE id = ?', [$id])));
ok('çevrim birimi SEBO birimi olan kart: çevrim yer değiştirir (5 → 0,2), sığmayan kalkar', $zk($z1)[0] === 'adet' && $zk($z1)[1] === 'kg' && (float)$zk($z1)[2] === 0.2 && $zk($z2) === ['adet', '', ''], json_encode([$zk($z1), $zk($z2)]));
$bl = array_values(array_filter(sebo_ana_durum($db)['birim'], static fn(array $b): bool => $b['id'] === $u2));
ok('birimi çevrilmeyen kart nedeniyle listelenir', str_contains($bl[0]['neden'] ?? '', 'Hareketi var'), json_encode($bl, JSON_UNESCAPED_UNICODE));
sebo_ana_kopma_ac($db, date('Y-m-d H:i:s', time() - 600), 'TEST');
$kart('cari', '207', '', 'SORULAN CARİ', ['ilk' => date('Y-m-d H:i:s')]); $kart('cari', '208', '', 'SIRADAKİ CARİ', ['ilk' => '2026-01-01 00:00:00']);
$r = sebo_ana_soru_onayla($db, 1);
ok('"Hepsini aç" yalnız sorulanları açar', $r['acilan'] === 1 && $bag('cari', '207') && !$bag('cari', '208'), json_encode($r));
sebo_ana_isle($db);
sebo_kopru_durum_ayarla($db, 'dur', null, 1);
$db->prepare('UPDATE sebo_kopru SET son_nabiz = ? WHERE id = 1')->execute([date('Y-m-d H:i:s', time() - 86400)]);
$db->prepare("UPDATE sebo_sync_state SET guncelleme = ? WHERE kapsam NOT LIKE 'oto:%'")->execute([date('Y-m-d H:i:s', time() - 86400)]);
sebo_kopru_durum_ayarla($db, 'calis', null, 1);
$nabiz();
ok('durdurulup ertesi gün çalıştırılan köprü kopma sayılmaz', sebo_ana_kopma($db) === null);
sebo_ana_ac_kapat($db, false, 1);
$kart('cari', '72', '', 'DURDURULMUŞKEN');
sebo_ana_tetik($db);
ok('durdurulmuşken açılmaz', !$bag('cari', '72') && !sebo_ana_durum($db)['ikiz']);
sebo_ana_ac_kapat($db, true, 1); sebo_ana_tetik($db);
ok('başlatınca açılır', (bool)$bag('cari', '72'));

echo "\n=== 5. SEBO'da kesilmiş belgede pasif kart ===\n";
$p1 = (int)$bag('cari', '4')['yerel_id'];
$g = static fn(string $a): array => ['tur' => 'giris', 'tarih' => date('Y-m-d'), 'depo' => 'MERKEZ', 'neden_id' => $neden, 'cari_id' => (string)$p1, 'istek_anahtari' => $a, 'para_birimi' => 'TRY', 'satir' => [['kart_id' => (string)$u2, 'miktar' => '5', 'birim_fiyat' => '1', 'kdv_orani' => '1']]];
$e = stok_fis_kaydet($db, $g('ana-2'), 1, null, ['depolar' => ['MERKEZ']]);
ok('elle girişte pasif cari yine reddedilir', empty($e['ok']) && str_contains(json_encode($e, JSON_UNESCAPED_UNICODE), 'Pasif cari'));
$s = muhasebe_dis_belge_ile(static fn(): array => stok_fis_kaydet($db, $g('ana-3'), 1, null, ['depolar' => ['MERKEZ']]));
ok('SEBO belgesinde kabul edilir, işaret kapanır', !empty($s['ok']) && !muhasebe_dis_belge(), json_encode($s, JSON_UNESCAPED_UNICODE));
try { muhasebe_dis_belge_ile(static function (): void { throw new RuntimeException('x'); }); } catch (RuntimeException) { }
ok('hata olsa da işaret kapanır', !muhasebe_dis_belge());

echo "\n=== 6. Sayfa ve uç ===\n";
$CSRF = 'test-csrf-belirteci';
$sayfa = static fn(array $a = []): array => cari_t_istek($a + ['dosya' => 'sebo_esleme.php', 'admin' => true]);
$uc = static fn(string $islem, array $a = [], array $p = []): array => cari_t_istek($a + ['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => $p + ['islem' => $islem, 'csrf' => $CSRF]]);
sebo_ana_isle($db, 30.0);
$r = $sayfa();
ok('Özet: ikiz rozeti, soru yok, adı okunamayan ve birimi farklı kart listeli', $r['kod'] === 200 && str_contains($r['govde'], 'id="ana-sistem"') && str_contains($r['govde'], 'Tam eşleşti: ikiz çalışıyor') && !str_contains($r['govde'], 'Hepsini aç') && str_contains($r['govde'], 'Cari · SEBO 345') && str_contains($r['govde'], 'HAREKETLİ: bizde kg, SEBO&#039;da adet'), ($r['hata'] ?? '') . mb_substr(strip_tags((string)strstr($r['govde'], 'id="ana-sistem"')), 0, 600));
sebo_ana_kopma_ac($db, date('Y-m-d H:i:s', time() - 600), 'TEST');

$kart('cari', '81', '', 'SORULACAK <b>KART', ['ilk' => date('Y-m-d H:i:s')]); $kart('cari', '82', '', 'SORULACAK 2', ['ilk' => date('Y-m-d H:i:s')]);
$r = $sayfa();
ok('kopma sonrası tek soru + tek düğme, ad kaçışlı', substr_count($r['govde'], 'value="ana_onay"') === 1 && str_contains($r['govde'], 'Hepsini aç (2)') && !str_contains($r['govde'], 'SORULACAK <b>'), mb_substr(strip_tags((string)strstr($r['govde'], 'id="ana-sistem"')), 0, 600));
$r = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit']]);
ok('yönetici olmayan soruyu görür, düğmeleri görmez', str_contains($r['govde'], 'Yönetici onaylar') && !str_contains($r['govde'], 'value="ana_'));
$r = $uc('ana_onay', ['admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit']]);
ok('yönetici olmayan onaylayamaz', str_contains((string)($r['flash']['msg'] ?? ''), 'Yalnız yönetici') && !$bag('cari', '81'));
$r = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'ana_onay']]);
ok('CSRF yoksa reddedilir', !$bag('cari', '81'));
$r = $uc('ana_onay');
ok('onay ucu hepsini açar', ($r['flash']['type'] ?? '') === 'success' && $bag('cari', '81') && $bag('cari', '82') && sebo_ana_kopma($db) === null, json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . $r['hata']);
$uc('kaldir', [], ['anahtar' => '82', 'tur' => 'cari']); sebo_ana_isle($db);
ok('uçtan kaldırılan eşleme geri gelmez', !$bag('cari', '82') && isset(sebo_ana_satirlar($db, 'haric:')['cari:82']));
$cid = (int)$tek("SELECT id FROM cari_kartlar WHERE unvan = 'SORULACAK 2'");
$uc('esle', [], ['anahtar' => '82', 'tur' => 'cari', 'yerel_id' => (string)$cid, 'yerel' => (string)$cid]); $yasak = isset(sebo_ana_satirlar($db, 'haric:')['cari:82']);
ok('elle eşlenince yasak kalkar', (bool)$bag('cari', '82') && !$yasak);
$uc('kaldir', [], ['anahtar' => '82', 'tur' => 'cari']);
$uc('ana_haric_temizle'); sebo_ana_isle($db);
ok('"Onları da kendiliğinden aç"', (bool)$bag('cari', '82'));
$uc('ana_kapat'); $k0 = sebo_ana_acik($db); $uc('ana_ac');
ok('durdur / başlat uçları', $k0 === false && sebo_ana_acik($db) === true);
$r = $sayfa(['get' => ['sekme' => 'cari', 'suzgec' => 'kendiliginden']]);
ok('"Kendiliğinden açılan / eşlenen" süzgeci', $r['kod'] === 200 && str_contains($r['govde'], 'ESKİ MÜŞTERİ') && !str_contains($r['govde'], 'Fatal'), $r['hata'] ?? '');
ok('işlem kaydı (audit) düştü', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_esleme' AND action = 'oto_esle'") > 0);

siparis_test_bitir();
