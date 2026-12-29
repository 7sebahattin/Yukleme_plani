<?php
// =========================================================
// scripts/operasyon_tanim_smoke.php — Operasyon Tanımları (v612): config/operasyon_tanim.php + operasyon_tanim_kaydet.php + ihracat_tanimlari.php
//   php scripts/operasyon_tanim_smoke.php      → çıkış kodu 0 = hepsi geçti
// Geçici dosya SQLite + stub auth (scripts/_stok_test_lib.php; canlı DB'ye dokunmaz). Kapsam: tablo yokken fail-soft (liste [] + sayfa "kurulmadı") ·
// migrate idempotent · ekle/tekil(TR-duyarsız)/düzenle/pasif/sil · listeler (yalnız aktif, sıra) · audit · yazma ucu (405, CSRF, yetki, JSON/PRG, geçersiz tür) · menü.
// =========================================================
require_once __DIR__ . '/_stok_test_lib.php';
require_once dirname(__DIR__) . '/config/operasyon_tanim.php';
require_once dirname(__DIR__) . '/config/operasyon_tanim_ui.php';
$db = db();
$IS_ADMIN = true; $UID = 1;
function say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }
function audit_say(string $eylem): int { return say('audit_log', "module = 'operasyon_tanim' AND action = ?", [$eylem]); }
function op_t_post(array $post, array $ek = []): array
{
    return stok_t_istek(['dosya' => 'operasyon_tanim_kaydet.php', 'post' => $post + ['csrf' => 'test-csrf-belirteci'], 'server' => ['REQUEST_METHOD' => 'POST'] + ($ek['server'] ?? [])] + $ek);
}
$FETCH = ['HTTP_X_REQUESTED_WITH' => 'fetch'];

echo "=== 1. Tablo yokken (fail-soft) ===\n";
ok('op_tanim_hazir() = false', !op_tanim_hazir($db));
ok('op_tanim_listesi / op_tanim_adlari tablo yokken []', op_tanim_listesi($db, 'bolge') === [] && op_tanim_listesi($db, 'bolge', false) === [] && op_tanim_adlari($db, 'plaka') === []);
ok('op_tanim_kaydet tablo yokken kurulum hatası (yazmaz)', ($r = op_tanim_kaydet($db, 'bolge', 'Akdeniz', 10, 1))['ok'] === false && str_contains((string)$r['hata'], 'kurulmamış'));
$g = stok_t_istek(['dosya' => 'ihracat_tanimlari.php']);
ok('sayfa tablo yokken hatasız: "kurulmadı" notu + migrate bağlantısı (yönetici)', $g['hata'] === null && $g['kod'] === 200 && str_contains($g['govde'], 'Operasyon Tanımları kurulmadı') && str_contains($g['govde'], 'migrate.php#operasyon-tanim'), (string)$g['hata'] . ' ' . $g['kod']);
$IS_ADMIN_ONCE = false;
$gy = stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'admin' => false, 'perms' => []]);
ok('yönetici değilse sayfa 403 (forbidden)', $gy['hata'] !== null && str_contains((string)$gy['hata'], 'forbidden'), (string)$gy['hata']);
$p0 = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'bolge', 'ad' => 'X'], ['server' => $FETCH]);
ok('yazma ucu tablo yokken 503 JSON', $p0['kod'] === 503 && str_contains($p0['govde'], 'kurulmamış'), $p0['kod'] . ' ' . $p0['govde']);

echo "\n=== 2. Migrate ===\n";
$GLOBALS['_op_tanim_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void {
    [$c, $ix] = siparis_ddl_sqlite($ddl);
    $p->exec($c);
    foreach ($ix as $x) $p->exec($x);
};
ok('op_tanim_tablolar: 1 tablo, CREATE TABLE IF NOT EXISTS, ALTER/FK yok', count(op_tanim_tablolar()) === 1 && !array_filter(op_tanim_tablolar(), fn($d) => !str_starts_with($d, 'CREATE TABLE IF NOT EXISTS') || preg_match('/FOREIGN KEY|ALTER TABLE|INSERT/i', $d)));
$rap = op_tanim_migrate($db);
ok('migrate: operasyon_tanimlar oluşturuldu', count($rap) === 1 && $rap[0]['durum'] === 'olusturuldu', json_encode($rap, JSON_UNESCAPED_UNICODE));
ok('op_tanim_hazir() = true; tohum YOK (tablo boş)', op_tanim_hazir($db) && say('operasyon_tanimlar') === 0);
$rap2 = op_tanim_migrate($db);
ok('ikinci migrate idempotent ("var")', count($rap2) === 1 && $rap2[0]['durum'] === 'var');
ok('9 tür: bolge lokasyon sofor plaka ulke gumruk_kapisi hat marka urun_cesidi', array_keys(op_tanim_turleri()) === ['bolge', 'lokasyon', 'sofor', 'plaka', 'ulke', 'gumruk_kapisi', 'hat', 'marka', 'urun_cesidi']);

echo "\n=== 3. Çekirdek CRUD ===\n";
$a = op_tanim_kaydet($db, 'bolge', '  Akdeniz   Bölgesi ', 20, 1);
ok('ekle: ok + id, ad boşlukları sadeleşir', $a['ok'] === true && (int)$a['id'] > 0 && op_tanim_bul($db, (int)$a['id'])['ad'] === 'AKDENİZ BÖLGESİ');
ok('audit create', audit_say('create') === 1);
ok('aynı ad (TR-duyarsız: AKDENİZ BÖLGESİ) aynı türde reddedilir', ($r = op_tanim_kaydet($db, 'bolge', 'AKDENİZ BÖLGESİ', 5, 1))['ok'] === false && isset($r['alanlar']['ad']));
ok('aynı ad BAŞKA türde serbest', op_tanim_kaydet($db, 'lokasyon', 'Akdeniz Bölgesi', 10, 1)['ok'] === true);
ok('boş ad / 151 karakter / geçersiz sıra / geçersiz tür reddedilir', !op_tanim_kaydet($db, 'bolge', '   ', 1, 1)['ok'] && !op_tanim_kaydet($db, 'bolge', str_repeat('a', 151), 1, 1)['ok']
    && op_tanim_kaydet($db, 'bolge', str_repeat('a', 150), 99, 1)['ok'] && !op_tanim_kaydet($db, 'bolge', 'Y', -1, 1)['ok'] && !op_tanim_kaydet($db, 'bolge', 'Y', 100000, 1)['ok'] && !op_tanim_kaydet($db, 'yok', 'Y', 1, 1)['ok']);
$b = op_tanim_kaydet($db, 'bolge', 'Ege', 10, 1);
ok('liste sıraya göre (sira, ad): Ege(10) önce, Akdeniz(20)', array_slice(op_tanim_adlari($db, 'bolge'), 0, 2) === ['EGE', 'AKDENİZ BÖLGESİ'], json_encode(op_tanim_adlari($db, 'bolge'), JSON_UNESCAPED_UNICODE));
$d = op_tanim_kaydet($db, 'bolge', 'Ege Bölgesi', 15, 1, (int)$b['id']);
ok('düzenle: ad + sıra güncellenir, audit update', $d['ok'] === true && op_tanim_bul($db, (int)$b['id'])['ad'] === 'EGE BÖLGESİ' && audit_say('update') === 1);
ok('düzenle: başka kaydın adına çakışırsa reddedilir; kendi adını koruyabilir', op_tanim_kaydet($db, 'bolge', 'akdeniz bölgesi', 15, 1, (int)$b['id'])['ok'] === false && op_tanim_kaydet($db, 'bolge', 'Ege Bölgesi', 5, 1, (int)$b['id'])['ok'] === true);
ok('düzenle: olmayan id reddedilir', op_tanim_kaydet($db, 'bolge', 'Yok', 5, 1, 99999)['ok'] === false);
$ps = op_tanim_durum($db, (int)$b['id'], false, 1);
ok('pasif: ok + audit deactivate; adlar listesinden düşer, tam listede kalır', $ps['ok'] === true && audit_say('deactivate') === 1 && !in_array('EGE BÖLGESİ', op_tanim_adlari($db, 'bolge'), true)
    && in_array('EGE BÖLGESİ', array_column(op_tanim_listesi($db, 'bolge', false), 'ad'), true));
ok('yeniden aktif: audit activate', op_tanim_durum($db, (int)$b['id'], true, 1)['ok'] === true && audit_say('activate') === 1 && in_array('EGE BÖLGESİ', op_tanim_adlari($db, 'bolge'), true));
ok('durum: olmayan id reddedilir', op_tanim_durum($db, 99999, true, 1)['ok'] === false);
$say0 = say('operasyon_tanimlar');
ok('sil: ok + audit delete + satır gider', op_tanim_sil($db, (int)$b['id'], 1)['ok'] === true && audit_say('delete') === 1 && say('operasyon_tanimlar') === $say0 - 1 && op_tanim_bul($db, (int)$b['id']) === null);
ok('sil: olmayan id reddedilir', op_tanim_sil($db, 99999, 1)['ok'] === false);
// v612 kural denetimi: şoför adı / plaka audit'e değer olarak yazılmaz
$sf = op_tanim_kaydet($db, 'sofor', 'Örnek Şoför Deneme', 1, 1);
$pl = op_tanim_kaydet($db, 'plaka', '99 ZZZ 999', 1, 1);
op_tanim_kaydet($db, 'sofor', 'Örnek Şoför Düzelt', 1, 1, (int)$sf['id']);
op_tanim_durum($db, (int)$sf['id'], false, 1);
op_tanim_sil($db, (int)$pl['id'], 1);
$aud = json_encode($db->query("SELECT old_values, new_values FROM audit_log WHERE module = 'operasyon_tanim'")->fetchAll(), JSON_UNESCAPED_UNICODE);
ok('audit: şoför adı ve plaka değeri yazılmaz (create/update/durum/delete)', $sf['ok'] && $pl['ok'] && !str_contains($aud, 'ÖRNEK ŞOFÖR') && !str_contains($aud, '99 ZZZ 999') && str_contains($aud, 'karakter]'), $aud);
ok('audit: bölge adı yazılmaya devam eder (kişisel veri değil)', str_contains($aud, 'BÖLGESİ'));
ok('geçersiz tür için op_tanim_listesi []', op_tanim_listesi($db, 'xx') === []);
ok('created_by / created_at damgalanır', (int)$db->query("SELECT created_by FROM operasyon_tanimlar WHERE ad = 'AKDENİZ BÖLGESİ' AND tur='bolge'")->fetchColumn() === 1);

echo "\n=== 4. Yazma ucu (operasyon_tanim_kaydet.php) ===\n";
$g405 = stok_t_istek(['dosya' => 'operasyon_tanim_kaydet.php', 'server' => ['REQUEST_METHOD' => 'GET']]);
ok('GET → 405 + Allow: POST', $g405['kod'] === 405 && in_array('Allow: POST', $g405['basliklar'], true));
$gc = stok_t_istek(['dosya' => 'operasyon_tanim_kaydet.php', 'post' => ['islem' => 'tanim_kaydet', 'tur' => 'ulke', 'ad' => 'Rusya', 'csrf' => 'yanlis'], 'server' => ['REQUEST_METHOD' => 'POST'] + $FETCH]);
ok('CSRF yanlış → 403 JSON, yazılmaz', $gc['kod'] === 403 && say('operasyon_tanimlar', "tur='ulke'") === 0, $gc['kod'] . ' ' . $gc['govde']);
$gy2 = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'ulke', 'ad' => 'Rusya'], ['server' => $FETCH, 'admin' => false, 'perms' => []]);
ok('yönetici değilse 403 JSON, yazılmaz', $gy2['kod'] === 403 && say('operasyon_tanimlar', "tur='ulke'") === 0, $gy2['kod'] . ' ' . $gy2['govde']);
$gy3 = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'ulke', 'ad' => 'Rusya'], ['server' => $FETCH, 'admin' => false, 'perms' => ['muhasebe.ihracat_tanimlari.read']]);
ok('yalnız sayfa-görüntüle yetkisi yazamaz (Roller işlem anahtarı gerekir)', $gy3['kod'] === 403 && say('operasyon_tanimlar', "tur='ulke'") === 0);
$pj = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'ulke', 'ad' => 'Rusya', 'sira' => '10', 'geri' => 'ihracat_tanimlari.php?sekme=ulke'], ['server' => $FETCH]);
$j = json_decode(substr($pj['govde'], (int)strpos($pj['govde'], '{"ok"')), true);
ok('JSON ekle: ok + id + yonlendir', $pj['kod'] === 200 && ($j['ok'] ?? false) === true && (int)($j['id'] ?? 0) > 0 && ($j['yonlendir'] ?? '') === 'ihracat_tanimlari.php?sekme=ulke', $pj['govde']);
$pt = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'ulke', 'ad' => 'RUSYA', 'sira' => '10'], ['server' => $FETCH]);
ok('JSON tekrar ad → 422 + alanlar.ad', $pt['kod'] === 422 && str_contains($pt['govde'], '"alanlar":{"ad"'), $pt['kod'] . ' ' . $pt['govde']);
$pg = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'sacma', 'ad' => 'Z']);
ok('geçersiz tür → PRG 303 + flash error, yazılmaz', $pg['kod'] === 303 && in_array('Location: ihracat_tanimlari.php', $pg['basliklar'], true) && ($pg['flash']['type'] ?? $pg['flash'][0]['type'] ?? '') !== '' , json_encode([$pg['kod'], $pg['basliklar'], $pg['flash']], JSON_UNESCAPED_UNICODE));
$pd = op_t_post(['islem' => 'tanim_durum', 'id' => (string)$j['id'], 'aktif' => '0'], ['server' => $FETCH]);
ok('JSON durum: aktif gelmezse pasif', $pd['kod'] === 200 && (int)$db->query('SELECT aktif FROM operasyon_tanimlar WHERE id = ' . (int)$j['id'])->fetchColumn() === 0, $pd['govde']);
$pe = op_t_post(['islem' => 'tanim_kaydet', 'id' => (string)$j['id'], 'tur' => 'ulke', 'ad' => 'Rusya Federasyonu', 'sira' => '30'], ['server' => $FETCH]);
ok('JSON düzenle: ad güncellenir', $pe['kod'] === 200 && op_tanim_bul($db, (int)$j['id'])['ad'] === 'RUSYA FEDERASYONU');
$pk = op_t_post(['islem' => 'tanim_sil', 'id' => (string)$j['id'], 'geri' => 'https://kotu.example/x'], ['server' => $FETCH]);
$jk = json_decode(substr($pk['govde'], (int)strpos($pk['govde'], '{"ok"')), true);
ok('JSON sil: satır gider; dış adres geri → ihracat_tanimlari.php', $pk['kod'] === 200 && op_tanim_bul($db, (int)$j['id']) === null && ($jk['yonlendir'] ?? '') === 'ihracat_tanimlari.php', $pk['govde']);
$pb = op_t_post(['islem' => 'bilinmeyen'], ['server' => $FETCH]);
ok('bilinmeyen işlem → 422', $pb['kod'] === 422);
// v613: Roller › Operasyon Tanımları — işlem başına anahtar (create / edit / delete), sayfa okuma izniyle birlikte
$R = 'muhasebe.ihracat_tanimlari.';
$gx = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'ulke', 'ad' => 'Mısır'], ['server' => $FETCH, 'admin' => false, 'perms' => [$R . 'create']]);
ok('v613: create anahtarı tek başına (okuma izni yok) → 403', $gx['kod'] === 403 && say('operasyon_tanimlar', "tur='ulke' AND ad='MISIR'") === 0, $gx['kod'] . ' ' . $gx['govde']);
$gc1 = op_t_post(['islem' => 'tanim_kaydet', 'tur' => 'ulke', 'ad' => 'Mısır'], ['server' => $FETCH, 'admin' => false, 'perms' => [$R . 'read', $R . 'create']]);
$jc1 = json_decode(substr($gc1['govde'], (int)strpos($gc1['govde'], '{"ok"')), true); $rid = (int)($jc1['id'] ?? 0);
ok('v613: read + create → ekler (yönetici değil)', $gc1['kod'] === 200 && $rid > 0, $gc1['kod'] . ' ' . $gc1['govde']);
$ge1 = op_t_post(['islem' => 'tanim_kaydet', 'id' => (string)$rid, 'tur' => 'ulke', 'ad' => 'Mısır Arap C.'], ['server' => $FETCH, 'admin' => false, 'perms' => [$R . 'read', $R . 'create']]);
ok('v613: create anahtarı düzenleyemez (id ile kaydet = edit) → 403', $ge1['kod'] === 403 && op_tanim_bul($db, $rid)['ad'] === 'MISIR', $ge1['kod'] . ' ' . $ge1['govde']);
$gd1 = op_t_post(['islem' => 'tanim_durum', 'id' => (string)$rid, 'aktif' => '0'], ['server' => $FETCH, 'admin' => false, 'perms' => [$R . 'read', $R . 'create', $R . 'delete']]);
ok('v613: edit anahtarı yoksa aktif/pasif yapılamaz → 403', $gd1['kod'] === 403 && (int)op_tanim_bul($db, $rid)['aktif'] === 1, $gd1['kod'] . ' ' . $gd1['govde']);
$ge2 = op_t_post(['islem' => 'tanim_kaydet', 'id' => (string)$rid, 'tur' => 'ulke', 'ad' => 'Mısır Arap C.'], ['server' => $FETCH, 'admin' => false, 'perms' => [$R . 'read', $R . 'edit']]);
ok('v613: read + edit → düzenler', $ge2['kod'] === 200 && op_tanim_bul($db, $rid)['ad'] === 'MISIR ARAP C.', $ge2['kod'] . ' ' . $ge2['govde']);
$gs1 = op_t_post(['islem' => 'tanim_sil', 'id' => (string)$rid], ['server' => $FETCH, 'admin' => false, 'perms' => [$R . 'read', $R . 'create', $R . 'edit']]);
ok('v613: delete anahtarı yoksa silemez → 403', $gs1['kod'] === 403 && op_tanim_bul($db, $rid) !== null);
$gs2 = op_t_post(['islem' => 'tanim_sil', 'id' => (string)$rid], ['server' => $FETCH, 'admin' => false, 'perms' => [$R . 'read', $R . 'delete']]);
ok('v613: read + delete → siler', $gs2['kod'] === 200 && op_tanim_bul($db, $rid) === null, $gs2['kod'] . ' ' . $gs2['govde']);
foreach (['ihracat_tanimlari.php?sekme=plaka' => 'ihracat_tanimlari.php?sekme=plaka', 'stok_kartlari.php' => 'ihracat_tanimlari.php', '//kotu.example/' => 'ihracat_tanimlari.php', "ihracat_tanimlari.php\r\nX: 1" => 'ihracat_tanimlari.php'] as $gi => $bek) {
    ok('op_tanim_geri_guvenli(' . json_encode($gi) . ") = $bek", op_tanim_geri_guvenli($gi) === $bek);
}

echo "\n=== 5. Sayfa (tablo kurulu) ===\n";
op_tanim_kaydet($db, 'plaka', '34 ABC 123', 10, 1);
$ps = stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'get' => ['sekme' => 'plaka']]);
ok('sayfa hatasız; 9 sekme; seçili sekme Plaka; yazma formları (yönetici)', $ps['hata'] === null && $ps['kod'] === 200 && substr_count($ps['govde'], 'role="tab"') === 9 && str_contains($ps['govde'], 'id="opTabplaka"') && preg_match('/id="opTabplaka"[^>]*aria-selected="true"/', $ps['govde']) === 1
    && str_contains($ps['govde'], 'action="operasyon_tanim_kaydet.php"') && str_contains($ps['govde'], '34 ABC 123'), (string)$ps['hata']);
ok('başlık "Operasyon Tanımları"; stok.css/js yüklenir; kök .stok.pt#stok (v776 pencere tasarımı)', str_contains($ps['govde'], '<h1>Operasyon Tanımları</h1>') && str_contains($ps['govde'], 'assets/stok.css') && str_contains($ps['govde'], 'assets/stok.js') && str_contains($ps['govde'], 'class="stok pt" id="stok"'));
ok('csrf alanı her forma basılır; Sil onaylı (data-onay)', str_contains($ps['govde'], 'name="csrf"') && str_contains($ps['govde'], 'data-onay='));
$ps2 = stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'admin' => false, 'perms' => ['muhasebe.ihracat_tanimlari.read']]);
ok('okuma yetkili yönetici-olmayan: sayfa açılır, yazma formu YOK, Aktif/Pasif rozeti var', $ps2['hata'] === null && $ps2['kod'] === 200 && !str_contains($ps2['govde'], 'operasyon_tanim_kaydet.php') && str_contains($ps2['govde'], 'st-rozet'), (string)$ps2['hata']);
$ps3 = stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'get' => ['sekme' => 'plaka'], 'admin' => false, 'perms' => ['muhasebe.ihracat_tanimlari.read', 'muhasebe.ihracat_tanimlari.create']]);
ok('v613: read + create → Ekle formu var, Düzenle/Sil/aktif anahtarı YOK, rozet var', $ps3['hata'] === null && str_contains($ps3['govde'], 'class="st-tanim-ekle"') && !str_contains($ps3['govde'], 'data-tanim-duzen') && !str_contains($ps3['govde'], 'value="tanim_sil"') && !str_contains($ps3['govde'], 'value="tanim_durum"') && str_contains($ps3['govde'], 'st-rozet'), (string)$ps3['hata']);
$ps4 = stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'get' => ['sekme' => 'plaka'], 'admin' => false, 'perms' => ['muhasebe.ihracat_tanimlari.read', 'muhasebe.ihracat_tanimlari.edit', 'muhasebe.ihracat_tanimlari.delete']]);
ok('v613: read + edit + delete → Ekle formu YOK, Düzenle + aktif + Sil var', $ps4['hata'] === null && !str_contains($ps4['govde'], 'class="st-tanim-ekle"') && str_contains($ps4['govde'], 'data-tanim-duzen') && str_contains($ps4['govde'], 'value="tanim_sil"') && str_contains($ps4['govde'], 'value="tanim_durum"'), (string)$ps4['hata']);
ok('geçersiz ?sekme → ilk sekme (Bölge)', preg_match('/id="opTabbolge"[^>]*aria-selected="true"/', stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'get' => ['sekme' => 'x"><b']])['govde']) === 1);
$xss = op_tanim_kaydet($db, 'marka', '<script>alert(1)</script>', 1, 1);
ok('HTML kaçışlanır (ad içinde <script>)', $xss['ok'] && !str_contains(stok_t_istek(['dosya' => 'ihracat_tanimlari.php', 'get' => ['sekme' => 'marka']])['govde'], '<script>alert(1)</script>'));

echo "\n=== 6. Statik: menü / kapı / sınıf adı ===\n";
$ROOT = dirname(__DIR__);
$kod = fn(string $y): string => (string)file_get_contents($ROOT . '/' . $y);
$grp = nav_muhasebe_gruplari();
ok('menü: Operasyon Fişleri grubunda "Operasyon Tanımları" → ihracat_tanimlari.php', ($grp['operasyon_fis'][2]['ihracat_tanimlari.php'][0] ?? '') === 'Operasyon Tanımları');
require_once $ROOT . '/config/role_permission_matrix.php';
$kat = role_matrix_catalog_additions();
ok('v613: katalogda muhasebe.ihracat_tanimlari.create/edit/delete etiketli', isset($kat['muhasebe.ihracat_tanimlari.create'], $kat['muhasebe.ihracat_tanimlari.edit'], $kat['muhasebe.ihracat_tanimlari.delete']) && str_starts_with($kat['muhasebe.ihracat_tanimlari.create'], 'Operasyon Tanımları'));
$opSatir = null; foreach (role_permission_matrix() as $g) foreach ($g as $r0) foreach (($r0['children'] ?? []) as $c0) if (($c0['key'] ?? '') === 'ihracat_tanimlari') $opSatir = $c0;
ok('v613: Roller satırı Operasyon Tanımları = Gör + Ekle/Düzenle/Sil', is_array($opSatir) && array_keys($opSatir['actions']) === ['read', 'create', 'edit', 'delete'] && $opSatir['actions']['edit']['permission'] === 'muhasebe.ihracat_tanimlari.edit', json_encode(array_keys($opSatir['actions'] ?? [])));
$eskiR = role_matrix_expand_permissions(['records.read', 'records.write', 'stok.read', 'stok.write', 'reports.read', 'muhasebe.stok.create', 'muhasebe.ihracat_tanimlari.read']);
ok('v613: eski roller ihracat_tanimlari işlem anahtarlarını OTOMATİK almaz; kurulum tohumu içermez', !array_intersect(['muhasebe.ihracat_tanimlari.create', 'muhasebe.ihracat_tanimlari.edit', 'muhasebe.ihracat_tanimlari.delete'], $eskiR) && !str_contains($kod('config/helpers.php'), 'ihracat_tanimlari.create'));
ok('Roller katalog anahtarı muhasebe.ihracat_tanimlari.read başlığı "Operasyon Tanımları sayfasını görüntüle"', (muhasebe_rol_katalog()['muhasebe.ihracat_tanimlari.read'] ?? '') === 'Operasyon Tanımları sayfasını görüntüle');
$sayfa = $kod('ihracat_tanimlari.php'); $uc = $kod('operasyon_tanim_kaydet.php'); $cek = $kod('config/operasyon_tanim.php'); $ui = $kod('config/operasyon_tanim_ui.php');
ok('sayfa: require_login + muhasebe_sayfa_can(ihracat_tanimlari) kapısı, yalnız GET (\$_POST yok)', str_contains($sayfa, 'require_login()') && str_contains($sayfa, "if (!muhasebe_sayfa_can('ihracat_tanimlari')) { forbidden(); }") && !str_contains($sayfa, '$_POST'));
ok('uç: sıra 405 → require_login → csrf_check → yazma kapısı → fonksiyon', ($p1 = strpos($uc, "!== 'POST'")) !== false && ($p2 = strpos($uc, 'require_login()')) > $p1 && ($p3 = strpos($uc, 'csrf_check(')) > $p2 && ($p4 = strpos($uc, 'op_tanim_yaz_can($op_eylem)')) > $p3 && ($p5 = strpos($uc, 'op_tanim_kaydet(')) > $p4);
ok('çekirdek: her yazma audit_log_event (create/update/activate/deactivate/delete)', preg_match_all('/audit_log_event\(/', $cek) >= 4 && str_contains($cek, "'create'") && str_contains($cek, "'delete'") && str_contains($cek, "'update'") && str_contains($cek, "'activate'"));
ok('sayfa/ui doğrudan SQL yazmaz', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+`?\w+`?\s+SET|DELETE\s+FROM)\b/i', $sayfa . $ui));
ok('sınıf/kimlik/data-* adlarında ad/ads/advert/sponsor/banner parçası yok (EasyList)', !preg_match('/(class|id|data-[a-z-]+)="[^"]*\b(ad|ads|advert|sponsor|banner)\b[^"]*"/i', $ui . $sayfa));
ok('input yazı boyutu: stok.css mobil 16px kuralı sınıfları kullanılır (pm-label input)', str_contains($ui, 'pm-label') && str_contains($kod('assets/stok.css'), '16px'));
ok('migrate.php: kart operasyon-tanim + POST dalı csrf_check', str_contains($kod('migrate.php'), "mg_kart_ac('operasyon-tanim')") && (bool)preg_match("/'operasyon_tanim'\)\s*\{\s*\n\s*csrf_check/", $kod('migrate.php')));
ok('sw.js: ihracat_ ön eki muhasebe bypass regex\'inde (sayfa önbelleğe alınmaz)', preg_match('/SW_MUHASEBE_RE = \/[^\n]*\bihracat_/', $kod('sw.js')) === 1);

siparis_test_bitir();
