<?php
// =========================================================
// scripts/sebo_yeni_kart_smoke.php — Palet geçişi › Eşleşmeyen fişler › ONAYLI YENİ KART (v692)
//   HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef php scripts/sebo_yeni_kart_smoke.php   → çıkış 0 = hepsi geçti
// Dosya tabanlı geçici SQLite; GERÇEK cari / stok şemaları ve yazma çekirdekleri. SEBO'ya (Firebird) dokunmaz.
// Kapsam: ön kontrol (açılır + tür/kod önizlemesi · aynı ad (pasif dahil) / aynı kod → açılmaz, öneri · adı okunmamış /
//         aynada yok → "Tam yeniden oku" · eşli · silinmiş · depo/şube açılmaz · izin yok) · açma (yalnız seçilen, bağ + not + audit,
//         aynı onayda aynı adlı ikinci kart açılmaz, 50 sınırı) · ekran (işaret kutusu, onay penceresi, Ref yazısı) ·
//         uç (CSRF, onay=1 şart, yetki, sekmeye dönüş) · SEBO'ya yazmaz.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_oto_esleme.php';
require_once $ROOT . '/config/sebo_palet_gecis.php';
sebo_oto_cekirdekleri_yukle();
require_once $ROOT . '/config/depo_core.php';

putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
$ddl = function (PDO $p, string $ad, string $d): void { [$c, $ix] = siparis_ddl_sqlite($d); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
foreach (['_cari_ddl_calistir', '_stok_ddl_calistir', '_depo_ddl_calistir', '_sebo_ddl_calistir'] as $k) $GLOBALS[$k] = $ddl;
cari_t_sema_kur($db); cari_ek_migrate($db);
stok_migrate($db); stok_ek_migrate($db); stok_ihracat_migrate($db);
depo_migrate($db); depo_onbellek_sifirla();
sebo_kopru_migrate($db);
sebo_pe_migrate($db);
$tek = static function (string $q, array $p = []) use ($db) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); };
$CSRF = 'test-csrf-belirteci';

echo "=== 1. Hazırlık ===\n";
ok('şemalar hazır (cari, stok + ek, depo, sebo, palet eşleme)', cari_hazir($db) && stok_hazir($db) && stok_ek_hazir($db) && depo_hazir($db) && sebo_kopru_hazir($db) && sebo_pe_hazir($db));
$c1 = (int)cari_kart_kaydet($db, ['kod' => 'C00001', 'unvan' => 'MEVCUT FİRMA', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
$c2 = (int)cari_kart_kaydet($db, ['kod' => 'C00002', 'unvan' => 'PASİF FİRMA', 'tip' => 'musteri', 'para_birimi' => 'TRY', 'aktif' => '0'], 1)['id'];
$c3 = (int)cari_kart_kaydet($db, ['kod' => 'C00003', 'unvan' => 'İKİZ FİRMA', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
$c4 = (int)cari_kart_kaydet($db, ['kod' => 'C00004', 'unvan' => 'İKİZ FİRMA', 'tip' => 'musteri', 'para_birimi' => 'TRY'], 1)['id'];
$sMal = (int)stok_kart_kaydet($db, ['ad' => 'KARTON KUTU', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '1'], 1)['id'];
$sKod = (string)$tek('SELECT kod FROM stok_kartlar WHERE id = ?', [$sMal]);
ok('yerel örnek kartlar (biri pasif)', $c1 > 0 && $c2 > 0 && (int)$tek('SELECT aktif FROM cari_kartlar WHERE id = ?', [$c2]) === 0);
$kart = function (string $tur, string $anahtar, string $kod, string $ad, array $rol = [], int $silindi = 0, ?float $kg = null) use ($db): void {
    $simdi = date('Y-m-d H:i:s');
    $db->prepare('INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, tip, pasif, agirlik, ek, ozet_hash, silindi, ilk_gorulme, son_gorulme, updated_at, kullanim_say, kullanim)
                  VALUES (?, ?, ?, ?, ?, NULL, 0, ?, NULL, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$tur, $anahtar, ctype_digit($anahtar) ? (int)$anahtar : null, $kod, $ad, $kg, sha1($anahtar), $silindi, $simdi, $simdi, $simdi, array_sum($rol) ?: 1, $rol ? json_encode($rol) : null]);
};
$kart('cari', '357', 'M000083', 'ÖRNEK ALICI', ['musteri' => 20]);
$kart('cari', '358', 'T000001', 'Örnek Üretici', ['mustahsil' => 4]);
$kart('cari', '359', 'M000090', 'mevcut firma', ['musteri' => 2]);       // aynı ad (TR harf-duyarsız) → açılmaz, öneri
$kart('cari', '360', 'M000091', 'PASİF FİRMA', ['musteri' => 1]);       // aynı adlı PASİF yerel kart → açılmaz
$kart('cari', '361', 'C00001', 'BAŞKA AD', ['musteri' => 1]);           // aynı kod → açılmaz
$kart('cari', '362', 'M000092', '', ['musteri' => 1]);                  // adı okunmamış
$kart('cari', '363', 'M000093', 'SİLİNMİŞ ALICI', ['musteri' => 1], 1);
$kart('cari', '364', 'M000094', 'ELLE EŞLİ', ['musteri' => 1]);
$kart('cari', '365', 'M000095', 'ÇİFT YENİ', ['musteri' => 1]);
$kart('cari', '366', 'M000096', 'çift yeni', ['musteri' => 1]);         // aynı onayda aynı ad → ikincisi açılmaz
$kart('stok', '41', 'S41', 'AYVA', [], 0);
$kart('cari', '367', 'M000097', 'ikiz firma', ['musteri' => 1]);       // iki aktif aynı adlı yerel kart → belirsiz, düğme yok
$kart('ambalaj', '52', 'A52', 'Karton Kutu', [], 0, 0.5);              // başka tipte (malzeme) aynı adlı stok kartı → açılmaz
$kart('stok', '42', $sKod, 'İNCİR', [], 0);                            // SEBO kodu yerel stok koduyla aynı ama ad farklı → AÇILIR (kod yalnız caride)
$kart('ambalaj', '51', 'A51', 'KARTON KASA', [], 0, 1.2);
$kart('depo', '71', '1', 'SOĞUK HAVA');
sebo_esleme_kaydet($db, 'cari', '364', $c1, false, 'ELLE', 1);
$izin = ['cari' => true, 'stok' => true];

echo "\n=== 2. Ön kontrol (yalnız okur) ===\n";
$ob = [];
$on = fn(string $t, string $a, array $iz = null) => sebo_yeni_kart_on($db, $t, $a, $ob, $iz ?? $izin);
$cariSay = (int)$tek('SELECT COUNT(*) FROM cari_kartlar');
$a = $on('cari', '357');
ok('357 açılır: tür Müşteri, bizdeki kod SEBO kodu', $a['acilir'] && sebo_fold($a['tip_etiket']) === sebo_fold('Müşteri') && $a['yerel_kod'] === 'M000083', json_encode($a, JSON_UNESCAPED_UNICODE));
$a = $on('cari', '358');
ok('358 müstahsil rolü → tedarikçi/müstahsil tipi', $a['acilir'] && in_array(sebo_fold($a['tip_etiket']), [sebo_fold('Tedarikçi'), sebo_fold('Müstahsil')], true), json_encode($a, JSON_UNESCAPED_UNICODE));
$a = $on('cari', '359');
ok('aynı adlı tek aktif yerel kart → açılmaz, öneri o kart (eşlenebilir)', !$a['acilir'] && $a['benzer'] === $c1 && $a['benzer_esle'] && str_contains($a['neden'], 'aynı adlı'));
$a = $on('cari', '360');
ok('aynı adlı yalnız PASİF yerel kart → açılmaz, düğmesiz ("aktif edin")', !$a['acilir'] && $a['benzer'] === $c2 && !$a['benzer_esle'] && str_contains($a['neden'], 'aktif edin'));
$a = $on('cari', '367');
ok('iki aktif aynı adlı yerel kart → belirsiz, öneri yok ("elle eşleyin")', !$a['acilir'] && $a['benzer'] === null && str_contains($a['neden'], 'birden çok'));
$a = $on('ambalaj', '52');
ok('kasa: başka tipte aynı adlı stok kartı → açılmaz, o karta tek tıkla eşlenmez', !$a['acilir'] && $a['benzer'] === $sMal && !$a['benzer_esle'] && str_contains($a['neden'], 'başka türde'));
$a = $on('stok', '42');
ok('stok: yalnız kodu tutan yerel kart engel değil (kod otomatik verilir)', $a['acilir'], json_encode($a, JSON_UNESCAPED_UNICODE));
$a = $on('cari', '361');
ok('cari: aynı kodlu yerel kart → açılmaz', !$a['acilir'] && $a['benzer'] === $c1 && str_contains($a['neden'], 'aynı kodlu'));
$a = $on('cari', '362');
ok('adı okunmamış → "Tam yeniden oku"', !$a['acilir'] && str_contains($a['neden'], 'Tam yeniden oku'));
$a = $on('cari', '999');
ok('aynada hiç yok → "Tam yeniden oku"', !$a['acilir'] && str_contains($a['neden'], 'Tam yeniden oku') && $a['kart'] === null);
ok('silinmiş / zaten eşli → açılmaz', !$on('cari', '363')['acilir'] && $on('cari', '364')['neden'] === 'Zaten eşli.');
$a = $on('stok', '41');
ok('stok: açılır, tür Ürün, kod otomatik', $a['acilir'] && $a['tip_etiket'] === 'Ürün' && $a['yerel_kod'] === 'otomatik');
ok('ambalaj: tür Kasa', $on('ambalaj', '51')['tip_etiket'] === 'Kasa');
ok('depo açılmaz', !$on('depo', '71')['acilir'] && str_contains($on('depo', '71')['neden'], 'elle'));
$ob2 = [];
$a = sebo_yeni_kart_on($db, 'cari', '357', $ob2, ['cari' => false, 'stok' => false]);
ok('kart açma izni yoksa açılmaz', !$a['acilir'] && str_contains($a['neden'], 'yetkiniz yok'));
ok('ön kontrol hiçbir şey yazmadı', (int)$tek('SELECT COUNT(*) FROM cari_kartlar') === $cariSay && (int)$tek('SELECT COUNT(*) FROM sebo_esleme') === 1);

echo "\n=== 3. Açma (yalnız seçilen) ===\n";
$yer = static fn(string $t, string $a) => $tek('SELECT yerel_id FROM sebo_esleme WHERE tur = ? AND sebo_anahtar = ?', [$t, $a]);
$r = sebo_yeni_kart_ac_onayli($db, [['cari', '357'], ['cari', '359'], ['cari', '365'], ['cari', '366'], ['stok', '41'], ['cari', '357']], 7, $izin);
ok('açılan: 357, 365, 41 (tekrarlanan seçim bir kez)', array_column($r['acilan'], 'anahtar') === ['357', '365', '41'], json_encode($r, JSON_UNESCAPED_UNICODE));
ok('açılmayan: 359 (aynı ad) + 366 (aynı onayda aynı ad) — neden yazılı', count($r['hatalar']) === 2 && str_contains($r['hatalar'][0], 'aynı adlı') && str_contains($r['hatalar'][1], 'aynı adlı'), json_encode($r['hatalar'], JSON_UNESCAPED_UNICODE));
$k357 = cari_kart_oku($db, (int)$yer('cari', '357'));
ok('357: yeni cari, kod M000083, tip müşteri, SEBO kartına bağlı, not ONAYLI YENİ KART', $k357['kod'] === 'M000083' && $k357['tip'] === 'musteri' && $k357['unvan'] === 'ÖRNEK ALICI'
    && $tek("SELECT notu FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='357'") === SEBO_ONAYLI_NOT, json_encode($k357, JSON_UNESCAPED_UNICODE));
ok('358 seçilmediği için AÇILMADI', $yer('cari', '358') === false && (int)$tek("SELECT COUNT(*) FROM cari_kartlar WHERE unvan = 'ÖRNEK ÜRETİCİ'") === 0);
ok('ÇİFT YENİ yalnız bir kez açıldı', (int)$tek("SELECT COUNT(*) FROM cari_kartlar WHERE unvan = 'ÇİFT YENİ'") === 1 && $yer('cari', '366') === false);
ok('stok AYVA ürün kartı açıldı ve bağlandı', ($s = stok_kart_oku($db, (int)$yer('stok', '41'))) && $s['ad'] === 'AYVA' && $s['tip'] === 'urun');
ok('audit: her açılış için yeni_kart_onayli (onaylayan kullanıcı + kod; kayıt id = eşleme satırı)', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module='sebo_esleme' AND action='yeni_kart_onayli'") === 3
    && str_contains((string)$tek("SELECT new_values FROM audit_log WHERE action='yeni_kart_onayli' ORDER BY id LIMIT 1"), '"onaylayan":7')
    && str_contains((string)$tek("SELECT new_values FROM audit_log WHERE action='yeni_kart_onayli' ORDER BY id LIMIT 1"), '"kod":"M000083"')
    && (int)$tek("SELECT record_id FROM audit_log WHERE action='yeni_kart_onayli' ORDER BY id LIMIT 1") === (int)$tek("SELECT id FROM sebo_esleme WHERE tur='cari' AND sebo_anahtar='357'"));
ok('acilan: gerçek kod, önizlemeyle aynı', $r['acilan'][0]['kod'] === 'M000083' && $r['acilan'][0]['kod_farkli'] === false);
$r = sebo_yeni_kart_ac_onayli($db, [['cari', '357']], 7, $izin);
ok('ikinci deneme: zaten eşli, yeni kart açılmaz', $r['acilan'] === [] && str_contains($r['hatalar'][0], 'Zaten eşli') && (int)$tek("SELECT COUNT(*) FROM cari_kartlar WHERE unvan = 'ÖRNEK ALICI'") === 1);
try { sebo_yeni_kart_ac_onayli($db, array_fill(0, SEBO_ONAYLI_AZAMI + 1, ['cari', '358']), 7, $izin); $ok = false; } catch (InvalidArgumentException $e) { $ok = true; }
ok('bir onayda en çok ' . SEBO_ONAYLI_AZAMI . ' kart', $ok && $yer('cari', '358') === false);

echo "\n=== 4. Ekran (Palet geçişi › Eşleşmeyen fişler) ===\n";
foreach (['loading_records' => "id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT 'yukleme', tarih TEXT, firma TEXT NOT NULL DEFAULT '', parti_no TEXT NOT NULL DEFAULT '', urun TEXT NOT NULL DEFAULT '', durum TEXT NOT NULL DEFAULT '', locked_at TEXT NULL",
          'loading_pallets' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, loading_record_id INTEGER NOT NULL', 'pallet_materials' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, loading_pallet_id INTEGER NOT NULL',
          'customs_declaration_items' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, declaration_id INT NOT NULL', 'beyan_hks_bildirim' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT NOT NULL',
          'siparis_beyan' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, beyan_id INT NOT NULL', 'kantar_fisleri' => 'id INTEGER PRIMARY KEY AUTOINCREMENT', 'kantar_gruplar' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, fis_id INT NOT NULL',
          'kantar_kasa_palet_satir' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, fis_id INT NOT NULL', 'material_stock_movements' => "id INTEGER PRIMARY KEY AUTOINCREMENT, source_type TEXT NOT NULL DEFAULT '', source_id INT NULL",
          'stok_fisler_x' => 'id INTEGER PRIMARY KEY', 'database_backups' => "id INTEGER PRIMARY KEY AUTOINCREMENT, backup_date TEXT, filename TEXT NOT NULL DEFAULT '', file_path TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'success', created_at TEXT NOT NULL DEFAULT ''"] as $t => $c) {
    try { $db->exec("CREATE TABLE IF NOT EXISTS $t ($c)"); } catch (PDOException $e) { }
}
try { $db->exec('ALTER TABLE customs_declarations ADD COLUMN loading_record_id INT NULL'); } catch (PDOException $e) { }
$bag = $db->prepare("INSERT INTO sebo_palet_bag (sebo_ref, durum, hata_alanlari, hata_mesaji, kaynak_ozet, son_senkron) VALUES (?, 'eslesmedi', ?, 'kart eksik', 'x', '2026-12-21 09:00:00')");
$bag->execute([10946, json_encode([['tur' => 'cari', 'sebo_ref' => 358, 'etiket' => 'Müstahsil', 'ad' => '']])]);
$bag->execute([10947, json_encode([['tur' => 'cari', 'sebo_ref' => 359, 'etiket' => 'Müşteri', 'ad' => '']])]);
$bag->execute([10950, json_encode([['tur' => 'cari', 'sebo_ref' => 360, 'etiket' => 'Müşteri', 'ad' => '']])]);
$bag->execute([10948, json_encode([['tur' => 'cari', 'sebo_ref' => 362, 'etiket' => 'Müşteri', 'ad' => '']])]);
$bag->execute([10949, json_encode([['tur' => 'depo', 'sebo_ref' => 71, 'etiket' => 'Depo', 'ad' => '']])]);
try {
    $db->prepare("INSERT INTO sebo_palet_fisleri (sebo_ref, belge_no, tarih, parti_no, ozet_hash, son_gorulme) VALUES (10946, 10615, '2026-12-05', 'P1', 'h', '2026-12-21 09:00:00')")->execute();
} catch (PDOException $e) {
    $db->prepare("INSERT INTO sebo_palet_fisleri (sebo_ref, belge_no, tarih, parti_no) VALUES (10946, 10615, '2026-12-05', 'P1')")->execute();
}
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => true, 'get' => ['sekme' => 'palet_gecis']]);
$gv = (string)$g['govde'];
ok('sayfa açılır, Eşleşmeyen fişler kartı', $g['hata'] === null && str_contains($gv, '3 · Eşleşmeyen fişler'), (string)$g['hata'] . substr(strip_tags($gv), -800));
ok('358: "Bizde yeni kart aç" kutusu + tür + bizdeki kod; kutu onay formuna bağlı', str_contains($gv, 'value="cari|358"') && str_contains($gv, 'form="yeniKartForm"')
    && str_contains($gv, 'Bizde yeni kart aç') && str_contains($gv, 'bizdeki kod: T000001'));
ok('359 (aynı adlı aktif kart): kutu YOK; Öneri + Öneriyi onayla', !str_contains($gv, 'value="cari|359"') && str_contains($gv, 'Öneri: C00001') && str_contains($gv, 'name="yerel_id" value="' . $c1 . '"'));
ok('360 (aynı adlı PASİF kart): kutu YOK; "pasif kart var … aktif edin", ona eşle düğmesi yok', !str_contains($gv, 'value="cari|360"') && str_contains($gv, 'pasif kart var') && str_contains($gv, 'aktif edin')
    && !str_contains($gv, 'name="yerel_id" value="' . $c2 . '"'));
ok('362: kutu YOK; "Önce Köprü › Tam yeniden oku"', !str_contains($gv, 'value="cari|362"') && str_contains($gv, 'Tam yeniden oku'));
ok('depo: kutu yok', !str_contains($gv, 'value="depo|71"'));
ok('"Seçilenleri aç" onay formu: islem yeni_kart_ac, onay boş, onay penceresi', str_contains($gv, 'id="yeniKartForm"') && str_contains($gv, 'value="yeni_kart_ac"')
    && str_contains($gv, 'name="onay" value=""') && str_contains($gv, 'confirm(') && str_contains($gv, 'Seçilenleri aç'));
ok('fiş listesi: SEBO Ref "Ref 10946" yazar (Belge no 10615 ayrı)', str_contains($gv, 'Ref 10946') && str_contains($gv, '>10615<') && !str_contains($gv, 'SEBO 10946'));
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read'], 'get' => ['sekme' => 'palet_gecis']]);
ok('yalnız okuma yetkisi: kutu ve form yok', !str_contains((string)$g['govde'], 'yeniKartForm'));

echo "\n=== 5. Uç ===\n";
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'yeni_kart_ac', 'sec' => ['cari|358'], 'onay' => '1']]);
ok('CSRF yoksa kart açılmaz', $yer('cari', '358') === false);
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'yeni_kart_ac', 'sec' => ['cari|358'], 'csrf' => $CSRF]]);
ok('onay penceresi onaylanmadan (onay≠1) kart açılmaz', $yer('cari', '358') === false && str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'onaylanmadı'));
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read'], 'post' => ['islem' => 'yeni_kart_ac', 'sec' => ['cari|358'], 'onay' => '1', 'csrf' => $CSRF]]);
ok('yalnız okuma yetkisi: reddedilir', $yer('cari', '358') === false && ($p['kod'] === 403 || str_contains((string)$p['hata'], 'forbidden') || str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'yönetici')));
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit'], 'post' => ['islem' => 'yeni_kart_ac', 'sec' => ['cari|358'], 'onay' => '1', 'csrf' => $CSRF]]);
ok('eşleme yetkisi var ama yönetici değil: reddedilir (kart açılmaz)', $yer('cari', '358') === false && ($p['kod'] === 403 || str_contains((string)$p['hata'], 'forbidden') || str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'yönetici')), json_encode([$p['kod'], $p['hata'], $p['flash']], JSON_UNESCAPED_UNICODE));
$g = cari_t_istek(['dosya' => 'sebo_esleme.php', 'admin' => false, 'perms' => ['muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit'], 'get' => ['sekme' => 'palet_gecis']]);
ok('yönetici olmayan: sayfada kutu / form yok', !str_contains((string)$g['govde'], 'yeniKartForm'));
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'yeni_kart_ac', 'sec' => ['cari|358', 'kötü değer', 'cari|362'], 'onay' => '1', 'csrf' => $CSRF]]);
$fl = (string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE);
ok('yönetici + onay: 358 açıldı ve bağlandı; 362 açılmadı (neden bildirimde)', $yer('cari', '358') !== false && $yer('cari', '362') === false && str_contains($fl, '1 kart bizde açıldı') && str_contains($fl, 'Tam yeniden oku'), $fl . $p['hata']);
ok('Palet geçişi sekmesine döner', str_contains(implode("\n", $p['basliklar'] ?? []), 'sekme=palet_gecis'));
$p = cari_t_istek(['dosya' => 'sebo_esleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'yeni_kart_ac', 'onay' => '1', 'csrf' => $CSRF]]);
ok('seçim yoksa: "Açılacak kart seçilmedi"', str_contains((string)json_encode($p['flash'], JSON_UNESCAPED_UNICODE), 'seçilmedi'));
ok('kart açma çekirdeği SEBO\'ya yazmaz (Firebird yüklenmez)', !preg_match('/sebo_firebird|ibase_|fbird_/', (string)file_get_contents($ROOT . '/config/sebo_oto_esleme.php')));

siparis_test_bitir();
