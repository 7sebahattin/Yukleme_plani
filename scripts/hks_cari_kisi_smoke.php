<?php
// =========================================================
// scripts/hks_cari_kisi_smoke.php — Hal Bildirimi "Kişi Seç" = CARİ liste (v621): halkayit/cari_kisi_lib.php + api.php uçları
//   php scripts/hks_cari_kisi_smoke.php     → çıkış kodu 0 = hepsi geçti
// Bellek içi SQLite (siparis harness'i: stub auth + GERÇEK helpers/role/cari çekirdeği). Canlı DB'ye ve ağa dokunmaz.
// Kimlikler algoritmayla ÜRETİLMİŞ sentetik değerlerdir (gerçek kişi/firma değil); ad/telefon örnekleri uydurmadır.
// Kapsam: kimlik seçimi (VKN/TC/öncelik/2222222222/eski 11 haneli vergi_no/geçersiz) · liste (pasif + personel hariç,
//   uygunsuz sayısı, havuzdan sıfat/cep/doğum, VKN'de doğum boş) · izin kapısı (yönetici / hks tam izinli rol KAPALI /
//   ui.hks.cari_ekle / cari.create / hizli_kart.create / cari.edit) · yeni kart (tip varsayılanı, eksikli → hizli, tekillik 409
//   + maskeli TCKN, 2222222222 / personel / geçersiz tip reddi) · düzenleme (diğer alanlar KORUNUR, telefon biçimi korunur,
//   kimlik değişimi 422, havuz sıfat/doğum, audit'te kişisel değer yok) · api.php / .htaccess / Roller statik kuralları.
// =========================================================
require_once __DIR__ . '/_siparis_test_lib.php';
require_once $ROOT . '/config/cari_core.php';          // lib'in function_exists korumalı require'ı çift yüklemeyi atlamalı
require_once $ROOT . '/halkayit/cari_kisi_lib.php';

$pdo = db();
siparis_test_diger_tablolar($pdo);   // users + audit_log
$UID = 1; $IS_ADMIN = true; $PERMS = [];
$GLOBALS['_cari_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
function say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }
function t_tckn(string $d9): string
{
    $d = array_map('intval', str_split($d9));
    $d10 = ((($d[0] + $d[2] + $d[4] + $d[6] + $d[8]) * 7 - ($d[1] + $d[3] + $d[5] + $d[7])) % 10 + 10) % 10;
    return $d9 . $d10 . ((array_sum($d) + $d10) % 10);
}
function t_vkn(string $d9): string
{
    $d = array_map('intval', str_split($d9)); $top = 0;
    for ($i = 0; $i < 9; $i++) { $t = ($d[$i] + 9 - $i) % 10; $p = ($t * (2 ** (9 - $i))) % 9; if ($t !== 0 && $p === 0) $p = 9; $top += $p; }
    return $d9 . ((10 - $top % 10) % 10);
}
function t_bozuk(string $s): string { return substr($s, 0, -1) . ((((int)substr($s, -1)) + 1) % 10); }
function rol(array $perms, bool $admin = false): void { $GLOBALS['PERMS'] = $perms; $GLOBALS['IS_ADMIN'] = $admin; }
function kart(int $id): array { return cari_kart_oku(db(), $id) ?? []; }
function havuz(string $tc): ?array { return hks_kisi_tc_ile(db(), $tc); }

// ── Şema + sentetik veri ──
$bos = new PDO('sqlite::memory:'); $bos->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
cari_migrate($pdo);
cari_ek_migrate($pdo);
$pdo->exec('CREATE TABLE hks_kv (anahtar VARCHAR(60) PRIMARY KEY, deger MEDIUMTEXT)');
hks_kisi_tablo_hazirla($pdo);
$pdo->prepare('INSERT INTO hks_kv (anahtar, deger) VALUES (?, ?)')->execute(['listeler_cache', json_encode(['sifatlar' => [['id' => 5, 'ad' => 'Üretici'], ['id' => 7, 'ad' => 'İhracat'], ['id' => 9, 'ad' => 'Tüccar (Hal İçi)']]])]);

$V1 = t_vkn('111111118'); $V2 = t_vkn('222222227'); $V3 = t_vkn('333333336'); $V4 = t_vkn('444444445'); $V5 = t_vkn('555555554'); $V6 = t_vkn('666666663');
$T1 = t_tckn('123456789'); $T2 = t_tckn('234567891'); $T3 = t_tckn('345678912'); $T4 = t_tckn('456789123');
$T5 = t_tckn('567891234'); $T6 = t_tckn('678912345'); $T7 = t_tckn('789123456'); $TE = t_tckn('891234567'); $T8 = t_tckn('912345678');
$grup = (int)cari_tanim_kaydet($pdo, 'grup', 'Örnek Grup', 1, 1)['id'];
$yeni = function (array $g) use ($pdo): int {
    $r = cari_kart_kaydet($pdo, $g + ['kod' => '', 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
    if (!$r['ok']) throw new RuntimeException('örnek kart: ' . $r['hata']);
    return (int)$r['id'];
};
$F1 = $yeni(['unvan' => 'Örnek İhracat A.Ş.', 'tip' => 'musteri', 'vergi_no' => $V1, 'telefon' => '0242 555 01 01', 'vergi_dairesi' => 'Örnek V.D.', 'yetkili' => 'Örnek Yetkili',
    'eposta' => 'muhasebe@ornek.test', 'adres' => 'Örnek Mah. 1. Sk. No:1', 'il' => 'Antalya', 'ulke' => 'Türkiye', 'iban' => 'TR120006400000112345678901', 'vade_gun' => '45',
    'notlar' => 'Sevkiyat öncesi peşin.', 'grup_id' => (string)$grup]);
$M1 = $yeni(['unvan' => 'Örnek Üretici Bir', 'tip' => 'mustahsil', 'tckn' => $T1, 'telefon' => '5320000001', 'dogum_tarihi' => '1970-05-06']);
$M2 = $yeni(['unvan' => 'Örnek Üretici İki', 'tip' => 'mustahsil', 'tckn' => $T2]);
$K1 = $yeni(['unvan' => 'İki Kimlikli Firma', 'tip' => 'musteri', 'vergi_no' => $V2, 'tckn' => $T3, 'telefon' => '123']);   // telefon geçersiz uzunluk → havuz cebi yoksa ''
$K2 = $yeni(['unvan' => 'İki Kimlikli Müstahsil', 'tip' => 'mustahsil', 'vergi_no' => $V3, 'tckn' => $T4]);
$Y1 = $yeni(['unvan' => 'Yurt Dışı Alıcı GmbH', 'tip' => 'musteri', 'vergi_no' => CARI_YURTDISI_VKN]);
$P1 = $yeni(['unvan' => 'Örnek Çavuş Personel', 'tip' => 'personel', 'vergi_no' => $V6]);
$PS = $yeni(['unvan' => 'Pasif Örnek Ltd.', 'tip' => 'musteri', 'vergi_no' => $V4]); cari_kart_durum($pdo, $PS, false, 1);
$G1 = $yeni(['unvan' => 'Kimliksiz Firma', 'tip' => 'tedarikci']);
// Eski veri: ek şemadan ÖNCE vergi_no'ya yazılmış 11 haneli TC + bozuk TCKN (çekirdek doğrulaması bunları artık kabul etmez → doğrudan SQL)
$ins = $pdo->prepare("INSERT INTO cari_kartlar (kod, unvan, tip, vergi_no, tckn, para_birimi, aktif, hizli, created_at, created_by) VALUES (?, ?, ?, ?, ?, 'TRY', 1, 0, '2026-01-01 00:00:00', 1)");
$ins->execute(['E0001', 'Eski Kayıt Tüccar', 'tedarikci', $TE, null]); $E1 = (int)$pdo->lastInsertId();
$ins->execute(['E0002', 'Bozuk TC Kişi', 'mustahsil', null, t_bozuk($T8)]); $G2 = (int)$pdo->lastInsertId();
$h = $pdo->prepare("INSERT INTO hks_kisiler (tc, ad, cep, dogum, sifat_id, kullanim_sayisi, olusturma) VALUES (?, ?, ?, ?, ?, 3, '2026-01-01 00:00:00')");
$h->execute([$T1, 'HAVUZ ADI BİR', '5559999999', '1960-01-01', 5]);   // cari telefon + cari doğum havuzu EZER
$h->execute([$T2, 'HAVUZ ADI İKİ', '5320000002', '1980-01-02', 9]);   // caride telefon/doğum yok → havuzdan
$h->execute([$V1, 'HAVUZ FİRMA', '', '1990-01-01', 7]);                 // VKN'de doğum ASLA dönmez
$h->execute([$TE, 'HAVUZ ESKİ', '5321112233', '1985-05-05', null]);

echo "=== 1. Kimlik seçimi ===\n";
ok('VKN (10 hane + algoritma) → vkn / vergi_no', hks_cari_kimlik(['tip' => 'musteri', 'vergi_no' => $V1]) === ['no' => $V1, 'tur' => 'vkn', 'alan' => 'vergi_no']);
ok('TC (tckn 11 hane + algoritma) → tc / tckn', hks_cari_kimlik(['tip' => 'mustahsil', 'tckn' => $T1]) === ['no' => $T1, 'tur' => 'tc', 'alan' => 'tckn']);
ok('öncelik: müstahsil → TC önce', hks_cari_kimlik(['tip' => 'mustahsil', 'vergi_no' => $V3, 'tckn' => $T4])['no'] === $T4);
ok('öncelik: diğer tipler → VKN önce', hks_cari_kimlik(['tip' => 'musteri', 'vergi_no' => $V2, 'tckn' => $T3])['no'] === $V2);
ok('2222222222 (yurt dışı) HKS karşı tarafı DEĞİL → null; TC varsa TC', hks_cari_kimlik(['tip' => 'musteri', 'vergi_no' => CARI_YURTDISI_VKN]) === null
    && hks_cari_kimlik(['tip' => 'musteri', 'vergi_no' => CARI_YURTDISI_VKN, 'tckn' => $T3])['no'] === $T3);
ok('eski veri: vergi_no\'da 11 haneli TC → tc / alan vergi_no', hks_cari_kimlik(['tip' => 'tedarikci', 'vergi_no' => $TE]) === ['no' => $TE, 'tur' => 'tc', 'alan' => 'vergi_no']);
ok('geçersiz: bozuk VKN / bozuk TC / boş / 9 hane → null', hks_cari_kimlik(['tip' => 'musteri', 'vergi_no' => t_bozuk($V1)]) === null && hks_cari_kimlik(['tip' => 'mustahsil', 'tckn' => t_bozuk($T1)]) === null
    && hks_cari_kimlik(['tip' => 'musteri']) === null && hks_cari_kimlik(['tip' => 'musteri', 'vergi_no' => '123456789']) === null);
ok('müstahsil, yalnız VKN → VKN', hks_cari_kimlik(['tip' => 'mustahsil', 'vergi_no' => $V3])['no'] === $V3);

echo "\n=== 2. Liste ===\n";
$L = hks_cari_kisi_liste($pdo);
$by = array_column($L['kisiler'], null, 'id');
ok('6 uygun kart listelenir (F1, M1, M2, K1, K2, E1)', count($L['kisiler']) === 6 && !array_diff([$F1, $M1, $M2, $K1, $K2, $E1], array_keys($by)), json_encode(array_keys($by)));
ok('uygunsuz = 3 (2222222222, kimliksiz, bozuk TC); pasif + personel sayılmaz/listelenmez', $L['uygunsuz'] === 3 && !isset($by[$PS]) && !isset($by[$P1]) && !isset($by[$Y1]) && !isset($by[$G1]) && !isset($by[$G2]), (string)$L['uygunsuz']);
$f = $by[$F1] ?? [];
ok('satır sözleşmesi: anahtarlar ve türler', array_keys($f) === ['id', 'kod', 'ad', 'tc', 'tip', 'tipAd', 'cep', 'dogum', 'sifatId', 'hizli'] && is_int($f['id']) && is_bool($f['hizli']) && $f['tipAd'] === 'MÜŞTERİ', json_encode($f, JSON_UNESCAPED_UNICODE));
ok('VKN satırı: tc = VKN, cep = cari telefon rakamları (sıfırsız, v625), doğum BOŞ (havuzda olsa da), sıfat havuzdan', $f['tc'] === $V1 && $f['cep'] === '2425550101' && $f['dogum'] === '' && $f['sifatId'] === 7);
$m1 = $by[$M1]; $m2 = $by[$M2];
ok('müstahsil: cari telefon + cari doğum havuzu ezer; sıfat havuzdan', $m1['cep'] === '5320000001' && $m1['dogum'] === '1970-05-06' && $m1['sifatId'] === 5 && $m1['tipAd'] === 'MÜSTAHSİL');
ok('caride telefon/doğum yoksa havuzdan', $m2['cep'] === '5320000002' && $m2['dogum'] === '1980-01-02' && $m2['sifatId'] === 9);
ok('geçersiz uzunlukta telefon → havuz yoksa cep boş; sıfatsız → null', $by[$K1]['cep'] === '' && $by[$K1]['sifatId'] === null && $by[$K1]['tc'] === $V2);
ok('eski 11 haneli vergi_no kartı: tc + havuz doğumu/cebi', $by[$E1]['tc'] === $TE && $by[$E1]['dogum'] === '1985-05-05' && $by[$E1]['cep'] === '5321112233');
ok('tip seçenekleri: aktif tipler, personel YOK, kod+ad', ($ts = hks_cari_tip_secenekleri($pdo)) && !in_array('personel', array_column($ts, 'kod'), true) && in_array('mustahsil', array_column($ts, 'kod'), true) && array_keys($ts[0]) === ['kod', 'ad']);
ok('şema yoksa: hks_cari_hazir false', !hks_cari_hazir($bos) && hks_cari_hazir($pdo));
$pdo2 = new PDO('sqlite::memory:'); $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); cari_migrate($pdo2); cari_ek_migrate($pdo2);
ok('havuz tablosu yoksa liste sessizce çalışır (ek bilgi boş)', hks_cari_kisi_liste($pdo2) === ['kisiler' => [], 'uygunsuz' => 0] && hks_cari_havuz_oku($pdo2) === []);

echo "\n=== 3. İzin kapısı (yeni kural: yönetici açık, diğer roller varsayılan KAPALI) ===\n";
$HKS = ['hks.access', 'hks.read', 'hks.create', 'hks.edit', 'hks.delete'];
$DET = ['role.permissions.detailed', 'role.sections.detailed', 'role.catalog.' . ROLE_CATALOG_VERSION];
rol([], true);
ok('yönetici: ekle + düzenle açık', hks_cari_kisi_izin('ekle') && hks_cari_kisi_izin('duzenle'));
ok('bilinmeyen eylem false (yönetici de)', !hks_cari_kisi_izin('sil') && !hks_cari_kisi_izin(''));
rol($HKS);
ok('hks.* tam izinli ESKİ (sürüm 0) rol: KAPALI (since=0 kendiliğinden açılmaz)', !hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(['records.write']);
ok('records.write (→ hks.access) eski rol: KAPALI', !hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(array_merge($DET, $HKS));
ok('hks.* tam izinli GÜNCEL sürüm rol: KAPALI', !hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(array_merge(['role.sections.detailed'], $HKS));
ok('hks.* tam izinli v1 rol: KAPALI', !hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(array_merge($DET, $HKS, ['ui.hks.cari_ekle']));
ok('yalnız ui.hks.cari_ekle kutulu rol: ekler, düzenleyemez', hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(array_merge($DET, $HKS, ['ui.hks.cari_duzenle']));
ok('yalnız ui.hks.cari_duzenle kutulu rol: düzenler, ekleyemez', !hks_cari_kisi_izin('ekle') && hks_cari_kisi_izin('duzenle'));
rol(['muhasebe.cari_kartlari.read', 'muhasebe.cari.create']);
ok('Cari › Ekle (muhasebe.cari.create) rolü ekleyebilir, düzenleyemez', hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(['hizli_kart.create']);
ok('Hızlı Kart Ekle (hizli_kart.create) rolü ekleyebilir', hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(['muhasebe.cari_kartlari.read', 'muhasebe.cari.edit']);
ok('Cari › Düzenle (muhasebe.cari.edit) rolü düzenleyebilir, ekleyemez', !hks_cari_kisi_izin('ekle') && hks_cari_kisi_izin('duzenle'));
rol(['muhasebe.cari.create', 'muhasebe.cari.edit']);
ok('Cari sayfa Gör izni olmadan cari.create/edit AÇMAZ', !hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol(array_merge($HKS, ['users.admin', 'siparis.read', 'siparis.write', 'beyan.read', 'beyan.write', 'stok.read', 'stok.write']));
ok('ilgisiz geniş izinli rol: KAPALI', !hks_cari_kisi_izin('ekle') && !hks_cari_kisi_izin('duzenle'));
rol($HKS);
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $T7, 'ad' => 'Yetkisiz Deneme'], 1);
ok('kaydet: yetkisiz yeni → 403 (gövdede code yok), kart açılmaz', $r['kod'] === 403 && !isset($r['code']) && say('cari_kartlar', 'tckn = ?', [$T7]) === 0, json_encode($r, JSON_UNESCAPED_UNICODE));
$r = hks_cari_kisi_kaydet($pdo, ['id' => $F1, 'tc' => $V1, 'ad' => 'Yetkisiz Düzenleme'], 1);
ok('kaydet: yetkisiz düzenleme → 403, kart değişmez', $r['kod'] === 403 && kart($F1)['unvan'] === 'ÖRNEK İHRACAT A.Ş.');
rol(array_merge($DET, $HKS, ['ui.hks.cari_ekle']));
$r = hks_cari_kisi_kaydet($pdo, ['id' => $F1, 'tc' => $V1, 'ad' => 'Ekle Kutulu Düzenleme'], 1);
ok('kaydet: yalnız ekle kutulu rol düzenleyemez → 403', $r['kod'] === 403);
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $T7, 'ad' => 'Kutulu Rol Müstahsil', 'cep' => '5320000007'], 1);
ok('kaydet: ui.hks.cari_ekle kutulu rol yeni kart açar', $r['kod'] === 200 && ($r['kisi']['tc'] ?? '') === $T7, json_encode($r, JSON_UNESCAPED_UNICODE));
rol([], true);
ok('kaydet: şema yoksa 503', hks_cari_kisi_kaydet($bos, ['tc' => $T7, 'ad' => 'X Y'], 1)['kod'] === 503);

echo "\n=== 4. Yeni kart ===\n";
$kartSay = say('cari_kartlar');
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $T5, 'ad' => '  Yeni   Müstahsil  Beş ', 'cep' => '0532 000 00 05', 'dogum' => '1975-03-04', 'sifatId' => 5], 1);
$k = $r['kisi'] ?? [];
$kk = kart((int)($k['id'] ?? 0));
ok('11 hane, tip verilmedi → müstahsil; tckn; telefon = cep; doğum caride; eksiksiz (hizli=0)', $r['kod'] === 200 && $kk['tip'] === 'mustahsil' && $kk['tckn'] === $T5 && $kk['vergi_no'] === null
    && $kk['telefon'] === '5320000005' && $kk['dogum_tarihi'] === '1975-03-04' && (int)$kk['hizli'] === 0 && $kk['unvan'] === 'YENİ MÜSTAHSİL BEŞ' && ($r['uyari'] ?? null) === null, json_encode([$r, $kk], JSON_UNESCAPED_UNICODE));
ok('dönen kisi = liste satırı biçimi (sıfat havuza yazıldı)', array_keys($k) === ['id', 'kod', 'ad', 'tc', 'tip', 'tipAd', 'cep', 'dogum', 'sifatId', 'hizli'] && $k['sifatId'] === 5 && $k['dogum'] === '1975-03-04' && $k['hizli'] === false);
$hv = havuz($T5);
ok('havuz: yeni satır sıfat 5, doğum YAZILMAZ (müstahsilde kaynak cari), kullanım 0', $hv && (int)$hv['sifat_id'] === 5 && $hv['dogum'] === null && (int)$hv['kullanim_sayisi'] === 0);
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $V5, 'ad' => 'Yeni Firma Ltd.'], 1);
$kv = kart((int)($r['kisi']['id'] ?? 0));
ok('10 hane, tip verilmedi → müşteri; vergi_no; v631: VKN\'li firma telefon/adres yok diye eksik SAYILMAZ (hizli=0, uyarı yok)', $r['kod'] === 200 && $kv['tip'] === 'musteri' && $kv['vergi_no'] === $V5 && $kv['tckn'] === null && (int)$kv['hizli'] === 0
    && $r['kisi']['hizli'] === false && ($r['uyari'] ?? null) === null, json_encode($r, JSON_UNESCAPED_UNICODE));
$T7 = t_tckn('612345678');
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $T7, 'ad' => 'Doğumsuz Müstahsil Yedi', 'cep' => '0532 000 00 07'], 1);
$M7 = (int)($r['kisi']['id'] ?? 0);
ok('v631 müstahsil doğum tarihi yok → hizli=1 + uyarı (Doğum tarihi)', $r['kod'] === 200 && kart($M7)['tip'] === 'mustahsil' && (int)kart($M7)['hizli'] === 1 && $r['kisi']['hizli'] === true
    && str_contains((string)($r['uyari'] ?? ''), 'Doğum tarihi'), json_encode($r, JSON_UNESCAPED_UNICODE));
ok('sıfatsız + doğumsuz VKN: havuza boş satır AÇILMAZ', havuz($V5) === null);
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $T6, 'ad' => 'Şahıs Tüccar Altı', 'tip' => 'tedarikci', 'cep' => '5320000006', 'dogum' => '1977-07-07', 'sifatId' => 9], 1);
$kt = kart((int)($r['kisi']['id'] ?? 0)); $C6 = (int)($r['kisi']['id'] ?? 0);
ok('TC + tip tedarikci: doğum caride DEĞİL havuzda; satır doğumu havuzdan', $r['kod'] === 200 && $kt['tip'] === 'tedarikci' && $kt['dogum_tarihi'] === null && (havuz($T6)['dogum'] ?? '') === '1977-07-07' && $r['kisi']['dogum'] === '1977-07-07' && $r['kisi']['tipAd'] === 'TEDARİKÇİ');
ok('yeni kartlar listede', isset(array_column(hks_cari_kisi_liste($pdo)['kisiler'], null, 'tc')[$T5]));
$kartSay = say('cari_kartlar');
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $T1, 'ad' => 'Aynı TC Deneme'], 1);
ok('tekillik: aynı TC → 409, mesajda kart kodu·ünvan + MASKELİ TCKN (tam TC yok)', $r['kod'] === 409 && str_contains($r['hata'], cari_tckn_maske($T1)) && !str_contains($r['hata'], $T1) && str_contains($r['hata'], 'ÖRNEK ÜRETİCİ BİR'), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $TE, 'ad' => 'Eski TC Deneme'], 1);
ok('tekillik: eski veride vergi_no\'daki aynı TC de 409', $r['kod'] === 409 && str_contains($r['hata'], 'E0001'));
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $V1, 'ad' => 'Aynı VKN Deneme'], 1);
ok('tekillik: aynı VKN → 409 (Bu vergi no ...)', $r['kod'] === 409 && str_contains($r['hata'], 'vergi no'));
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $V4, 'ad' => 'Pasif VKN Deneme'], 1);
ok('tekillik: pasif karttaki VKN de 409', $r['kod'] === 409);
ok('2222222222 → 422', hks_cari_kisi_kaydet($pdo, ['tc' => CARI_YURTDISI_VKN, 'ad' => 'Yurt Dışı'], 1)['kod'] === 422);
ok('bozuk VKN / bozuk TC / 9 hane → 422', hks_cari_kisi_kaydet($pdo, ['tc' => t_bozuk($V6), 'ad' => 'Bozuk VKN'], 1)['kod'] === 422
    && hks_cari_kisi_kaydet($pdo, ['tc' => t_bozuk($T8), 'ad' => 'Bozuk TC'], 1)['kod'] === 422 && hks_cari_kisi_kaydet($pdo, ['tc' => '123456789', 'ad' => 'Kısa No'], 1)['kod'] === 422);
ok('personel tipi → 422', hks_cari_kisi_kaydet($pdo, ['tc' => $T8, 'ad' => 'Personel Deneme', 'tip' => 'personel'], 1)['kod'] === 422);
ok('geçersiz tip → 422', hks_cari_kisi_kaydet($pdo, ['tc' => $T8, 'ad' => 'Tip Deneme', 'tip' => 'yok_boyle'], 1)['kod'] === 422);
ok('ad < 2 karakter → 422', hks_cari_kisi_kaydet($pdo, ['tc' => $T8, 'ad' => ' A '], 1)['kod'] === 422);
ok('geçersiz cep → 400 · gelecek doğum → 400 · katalogda olmayan sıfat → 400', hks_cari_kisi_kaydet($pdo, ['tc' => $T8, 'ad' => 'Cep Deneme', 'cep' => '123'], 1)['kod'] === 400
    && hks_cari_kisi_kaydet($pdo, ['tc' => $T8, 'ad' => 'Doğum Deneme', 'dogum' => '2999-01-01'], 1)['kod'] === 400
    && hks_cari_kisi_kaydet($pdo, ['tc' => $T8, 'ad' => 'Sıfat Deneme', 'sifatId' => 99], 1)['kod'] === 400);
ok('reddedilen girdiler kart AÇMADI', say('cari_kartlar') === $kartSay);
$pdo->exec("UPDATE cari_tanimlar SET aktif = 0 WHERE tur = 'tip' AND kod = 'mustahsil'"); cari_tipler_onbellek_sifirla();
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $T8, 'ad' => 'Müstahsil Tipi Pasif'], 1);
ok('müstahsil tipi pasifken 11 hane → müşteri', $r['kod'] === 200 && kart((int)$r['kisi']['id'])['tip'] === 'musteri', json_encode($r, JSON_UNESCAPED_UNICODE));
ok('pasif tip açıkça seçilemez → 422', hks_cari_kisi_kaydet($pdo, ['tc' => t_tckn('135792468'), 'ad' => 'Pasif Tip', 'tip' => 'mustahsil'], 1)['kod'] === 422);
$pdo->exec("UPDATE cari_tanimlar SET aktif = 1 WHERE tur = 'tip' AND kod = 'mustahsil'"); cari_tipler_onbellek_sifirla();

// Kural denetimi bulgusu: havuzda kaydı olup caride kartı olmayan kişi "Yeni Cari" ile açılınca boş form havuz bilgisini SİLMEMELİ
$TH1 = t_tckn('246813571'); $TH2 = t_tckn('975318642');
$h->execute([$TH1, 'HAVUZDA ESKİ TÜCCAR', '5327770001', '1966-06-06', 7]);
$h->execute([$TH2, 'HAVUZDA ESKİ ÜRETİCİ', '5327770002', '1955-05-05', 5]);
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $TH1, 'ad' => 'Havuzdan Gelen Tüccar', 'tip' => 'tedarikci', 'cep' => '5327770001', 'dogum' => '', 'sifatId' => null], 1);
ok('yeni kart (havuzda kayıtlı TC, boş sıfat/doğum): havuz sıfatı ve doğumu KORUNUR, satır onları gösterir', $r['kod'] === 200 && (int)havuz($TH1)['sifat_id'] === 7
    && havuz($TH1)['dogum'] === '1966-06-06' && $r['kisi']['sifatId'] === 7 && $r['kisi']['dogum'] === '1966-06-06', json_encode([$r, havuz($TH1)], JSON_UNESCAPED_UNICODE));
$r = hks_cari_kisi_kaydet($pdo, ['tc' => $TH2, 'ad' => 'Havuzdan Gelen Üretici', 'cep' => '5327770002'], 1);
ok('yeni müstahsil kart (doğum boş): cari doğum havuzdan dolar; havuz sıfatı korunur', $r['kod'] === 200 && kart((int)$r['kisi']['id'])['tip'] === 'mustahsil'
    && kart((int)$r['kisi']['id'])['dogum_tarihi'] === '1955-05-05' && (int)havuz($TH2)['sifat_id'] === 5 && $r['kisi']['dogum'] === '1955-05-05', json_encode($r, JSON_UNESCAPED_UNICODE));
$r = hks_cari_kisi_kaydet($pdo, ['tc' => t_tckn('864297531'), 'ad' => 'Havuzsuz Yeni', 'tip' => 'tedarikci', 'sifatId' => 9, 'dogum' => '1990-09-09'], 1);
ok('yeni kart: formda DOLU sıfat/doğum havuza yazılır', $r['kod'] === 200 && $r['kisi']['sifatId'] === 9 && $r['kisi']['dogum'] === '1990-09-09');

echo "\n=== 5. Düzenleme ===\n";
$once = kart($F1);
$satir = array_column(hks_cari_kisi_liste($pdo)['kisiler'], null, 'id')[$F1];
$r = hks_cari_kisi_kaydet($pdo, ['id' => $F1, 'tc' => $V1, 'ad' => 'Örnek İhracat Yeni Ünvan A.Ş.', 'cep' => $satir['cep'], 'dogum' => '', 'sifatId' => 9, 'tip' => 'personel'], 1);
$sonra = kart($F1);
$korunan = ['kod', 'tip', 'grup_id', 'vergi_dairesi', 'vergi_no', 'yetkili', 'telefon', 'eposta', 'adres', 'il', 'ulke', 'iban', 'para_birimi', 'vade_gun', 'notlar', 'aktif', 'tckn', 'dogum_tarihi', 'hizli'];
$bozulan = array_values(array_filter($korunan, static fn(string $a): bool => (string)($once[$a] ?? '') !== (string)($sonra[$a] ?? '')));
ok('yalnız ünvan değişti; diğer TÜM alanlar korundu (telefon biçimi "0242 555 01 01" dahil; tip girdisi yok sayıldı)', $r['kod'] === 200 && $sonra['unvan'] === 'ÖRNEK İHRACAT YENİ ÜNVAN A.Ş.' && $bozulan === [] && $sonra['telefon'] === '0242 555 01 01', json_encode([$r, $bozulan], JSON_UNESCAPED_UNICODE));
ok('havuz: VKN sıfatı 7 → 9; doğum DOKUNULMADI (VKN)', (int)havuz($V1)['sifat_id'] === 9 && havuz($V1)['dogum'] === '1990-01-01' && $r['kisi']['sifatId'] === 9 && $r['kisi']['dogum'] === '');
$au = $pdo->query("SELECT new_values FROM audit_log WHERE module = 'hks_kisi' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('havuz audit hks_kisi: ad + maskeli TC + sifat_degisti/dogum_degisti bayrakları', ($j = json_decode((string)$au, true)) && array_keys($j) === ['ad', 'tc', 'sifat_degisti', 'dogum_degisti'] && $j['sifat_degisti'] === true && $j['dogum_degisti'] === false && $j['tc'] === hks_kisi_tc_maskele($V1), (string)$au);
$r = hks_cari_kisi_kaydet($pdo, ['id' => $F1, 'tc' => $V1, 'ad' => 'Örnek İhracat Yeni Ünvan A.Ş.', 'cep' => '5321234567', 'sifatId' => 9], 1);
ok('cep değişince telefon = yeni cep; diğerleri yine korunur', $r['kod'] === 200 && kart($F1)['telefon'] === '5321234567' && kart($F1)['iban'] === $once['iban'] && kart($F1)['notlar'] === $once['notlar'] && (int)kart($F1)['grup_id'] === $grup);
$auSay = say('audit_log');
$r = hks_cari_kisi_kaydet($pdo, ['id' => $F1, 'tc' => $V1, 'ad' => 'Örnek İhracat Yeni Ünvan A.Ş.', 'cep' => '5321234567', 'sifatId' => 9], 1);
ok('değişiklik yoksa 200 ve audit YAZILMAZ', $r['kod'] === 200 && say('audit_log') === $auSay);
$r = hks_cari_kisi_kaydet($pdo, ['id' => $F1, 'tc' => $V2, 'ad' => 'Kimlik Değişimi'], 1);
ok('kimlik değişimi → 422 "Kimlik buradan değiştirilemez", kart değişmez', $r['kod'] === 422 && str_contains($r['hata'], 'Kimlik buradan değiştirilemez') && kart($F1)['vergi_no'] === $V1 && kart($F1)['unvan'] === 'ÖRNEK İHRACAT YENİ ÜNVAN A.Ş.');
ok('olmayan kart → 404', hks_cari_kisi_kaydet($pdo, ['id' => 999999, 'tc' => $V1, 'ad' => 'Yok Kart'], 1)['kod'] === 404);
ok('pasif kart → 409 · personel kart → 409 · kimliksiz kart → 409', hks_cari_kisi_kaydet($pdo, ['id' => $PS, 'tc' => $V4, 'ad' => 'Pasif'], 1)['kod'] === 409
    && hks_cari_kisi_kaydet($pdo, ['id' => $P1, 'tc' => $V6, 'ad' => 'Personel'], 1)['kod'] === 409 && hks_cari_kisi_kaydet($pdo, ['id' => $G1, 'tc' => '', 'ad' => 'Kimliksiz'], 1)['kod'] === 409);
$r = hks_cari_kisi_kaydet($pdo, ['id' => $M2, 'tc' => $T2, 'ad' => 'Örnek Üretici İki', 'cep' => '5320000002', 'dogum' => '1981-02-03', 'sifatId' => 9], 1);
ok('müstahsil: doğum CARİYE yazılır, havuz doğumu DEĞİŞMEZ; telefon havuz cebi ile aynı girildi → cari telefon boş kalır', $r['kod'] === 200 && kart($M2)['dogum_tarihi'] === '1981-02-03'
    && havuz($T2)['dogum'] === '1980-01-02' && (string)kart($M2)['telefon'] === '' && $r['kisi']['dogum'] === '1981-02-03', json_encode($r, JSON_UNESCAPED_UNICODE));
$r = hks_cari_kisi_kaydet($pdo, ['id' => $C6, 'tc' => $T6, 'ad' => 'Şahıs Tüccar Altı', 'cep' => '5320000006', 'dogum' => '1978-08-08', 'sifatId' => ''], 1);
ok('müstahsil olmayan TC: doğum HAVUZA; boş sıfat = NULL (form otoritedir); cari doğum NULL kalır', $r['kod'] === 200 && havuz($T6)['dogum'] === '1978-08-08' && havuz($T6)['sifat_id'] === null && kart($C6)['dogum_tarihi'] === null && $r['kisi']['sifatId'] === null);
$r = hks_cari_kisi_kaydet($pdo, ['id' => $E1, 'tc' => $TE, 'ad' => 'Eski Kayıt Tüccar', 'cep' => '5321112233', 'dogum' => '1985-05-05', 'sifatId' => 9], 1);
ok('eski 11 haneli vergi_no kartı düzenlenebilir (biçim yeniden sorulmaz); vergi_no korunur', $r['kod'] === 200 && kart($E1)['vergi_no'] === $TE && (int)havuz($TE)['sifat_id'] === 9, json_encode($r, JSON_UNESCAPED_UNICODE));
$hz = (int)array_column(hks_cari_kisi_liste($pdo)['kisiler'], null, 'tc')[$T7]['id'];
$r = hks_cari_kisi_kaydet($pdo, ['id' => $hz, 'tc' => $T7, 'ad' => 'Doğumsuz Müstahsil Yedi', 'cep' => '5320000007', 'dogum' => '1979-07-07'], 1);
ok('hızlı (eksik) müstahsil: doğum tarihi girilince eksik kalmaz → hizli=0', $r['kod'] === 200 && (int)kart($hz)['hizli'] === 0 && $r['kisi']['hizli'] === false, json_encode($r, JSON_UNESCAPED_UNICODE));
rol(['muhasebe.cari_kartlari.read', 'muhasebe.cari.edit']);
$r = hks_cari_kisi_kaydet($pdo, ['id' => $K1, 'tc' => $V2, 'ad' => 'İki Kimlikli Firma Düzeltildi', 'cep' => '', 'sifatId' => 7], 1);
ok('Cari › Düzenle izinli rol düzenler; tckn (ikinci kimlik) korunur', $r['kod'] === 200 && kart($K1)['tckn'] === $T3 && kart($K1)['unvan'] === 'İKİ KİMLİKLİ FİRMA DÜZELTİLDİ' && kart($K1)['telefon'] === '123', json_encode($r, JSON_UNESCAPED_UNICODE));
rol([], true);
$tum = implode(' ', $pdo->query("SELECT COALESCE(old_values,'') || ' ' || COALESCE(new_values,'') FROM audit_log WHERE module IN ('cari', 'hks_kisi')")->fetchAll(PDO::FETCH_COLUMN));
$sizan = array_values(array_filter([$T1, $T2, $T5, $T6, $T7, $TE, $V1, $V5, '1975-03-04', '1977-07-07', '1978-08-08', '1981-02-03', '05320000005', '5321234567', '5320000006', '5320000055'], static fn(string $x): bool => str_contains($tum, $x)));
ok('audit (cari + hks_kisi): TC / VKN / doğum / cep DEĞERİ yok', $sizan === [] && say('audit_log', "module = 'hks_kisi'") >= 3, json_encode($sizan));

echo "\n=== 6. Transaction ===\n";
$kartSay = say('cari_kartlar');
$pdo->exec('ALTER TABLE hks_kisiler RENAME TO hks_kisiler_yedek');
$pdo->exec("CREATE TABLE hks_kisiler (id INTEGER PRIMARY KEY AUTOINCREMENT, tc VARCHAR(11) NOT NULL UNIQUE, ad VARCHAR(200) NOT NULL DEFAULT '', cep VARCHAR(20) NOT NULL DEFAULT '', dogum DATE NULL, sifat_id INT NULL,
    kullanim_sayisi INT NOT NULL DEFAULT 0, son_kullanim DATETIME NULL, olusturma DATETIME NOT NULL, guncelleme DATETIME NULL, olusturan_id INT NULL, CHECK (sifat_id IS NULL OR sifat_id < 6))");
$hata = null;
try { hks_cari_kisi_kaydet($pdo, ['tc' => t_tckn('246813579'), 'ad' => 'Geri Alınacak Kişi', 'sifatId' => 9], 1); } catch (Throwable $e) { $hata = $e; }
ok('havuz yazımı patlarsa cari kart da GERİ ALINIR (tek transaction)', $hata !== null && say('cari_kartlar') === $kartSay && !$pdo->inTransaction());
$pdo->exec('DROP TABLE hks_kisiler'); $pdo->exec('ALTER TABLE hks_kisiler_yedek RENAME TO hks_kisiler');

echo "\n=== 7. api.php / .htaccess / kütüphane (statik) ===\n";
$api = (string)file_get_contents($ROOT . '/halkayit/api.php');
$lib = (string)file_get_contents($ROOT . '/halkayit/cari_kisi_lib.php');
$ht = (string)file_get_contents($ROOT . '/halkayit/.htaccess');
preg_match('/^function hks_csrf_muaf_eylemler\(\): array \{.*?^\}/ms', $api, $m1);
preg_match('/^function hks_eylem_sinifi\(.*?^\}/ms', $api, $m2);
preg_match('/^function hks_eylem_icerigi\(.*?^\}/ms', $api, $m3);
eval(($m1[0] ?? '') . "\n" . ($m2[0] ?? '') . "\n" . ($m3[0] ?? ''));
ok('api: cari_kisiler CSRF muaf (salt okunur); cari_kisi_kaydet muaf DEĞİL', in_array('cari_kisiler', hks_csrf_muaf_eylemler(), true) && !in_array('cari_kisi_kaydet', hks_csrf_muaf_eylemler(), true));
ok('api: eylem sınıfı cari_kisiler=read · cari_kisi_kaydet yeni=create / id>0=edit', hks_eylem_sinifi('cari_kisiler', []) === 'read' && hks_eylem_sinifi('cari_kisi_kaydet', []) === 'create' && hks_eylem_sinifi('cari_kisi_kaydet', ['id' => 4]) === 'edit');
ok('api: içerik kapısı haritada YOK (kapı lib\'de)', hks_eylem_icerigi('cari_kisiler', []) === null && hks_eylem_icerigi('cari_kisi_kaydet', ['id' => 4]) === null);
ok('api: require_once cari_kisi_lib.php; iki case var', str_contains($api, "require_once __DIR__ . '/cari_kisi_lib.php';") && str_contains($api, "    case 'cari_kisiler': {") && str_contains($api, "    case 'cari_kisi_kaydet': {"));
$gov = substr($api, (int)strpos($api, "    case 'cari_kisiler': {"), (int)strpos($api, "    case 'cari_kisi_kaydet': {") - (int)strpos($api, "    case 'cari_kisiler': {"));
ok('api cari_kisiler: şema yoksa sema:false + mesaj; izin bayrakları role_hks_can && hks_cari_kisi_izin; tipler', str_contains($gov, "'sema' => false") && str_contains($gov, "'mesaj' =>") && str_contains($gov, "'tipler' =>")
    && str_contains($gov, "role_hks_can('create') && hks_cari_kisi_izin('ekle')") && str_contains($gov, "role_hks_can('edit') && hks_cari_kisi_izin('duzenle')") && !preg_match('/\b(INSERT|UPDATE|DELETE)\b|audit_log_event|_kaydet\(/', $gov));
$gk = substr($api, (int)strpos($api, "    case 'cari_kisi_kaydet': {"), 900);
ok('api cari_kisi_kaydet: hks_cari_kisi_kaydet + {tamam, kisi, uyari?}; hata gövdesinde code YOK', str_contains($gk, 'hks_cari_kisi_kaydet($db, $g,') && str_contains($gk, "['tamam' => true, 'kisi' => \$sonuc['kisi']]") && str_contains($gk, "hks_json_cikti(['hata' => \$sonuc['hata']], \$sonuc['kod'])") && !str_contains($gk, "'code'"));
ok('api: eski kisiler / kisi_kaydet / kisi_sil uçları YERİNDE', str_contains($api, "    case 'kisiler': {") && str_contains($api, "    case 'kisi_kaydet': {") && str_contains($api, "    case 'kisi_sil': {"));
ok('.htaccess: cari_kisi_lib iki FilesMatch listesinde kapalı', preg_match_all('/FilesMatch "\^\([^"]*\|cari_kisi_lib(\||\))/', $ht) === 2);
ok('lib: doğrudan erişim 404 koruması + function_exists korumalı çekirdek yükleme', str_contains($lib, "realpath((string)(\$_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }")
    && str_contains($lib, "if (!function_exists('cari_hazir')) require_once") && str_contains($lib, "if (!function_exists('hizli_kart_izin')) require_once"));
$libKod = (string)preg_replace(['#/\*.*?\*/#s', '#(^|[^:\'"])//[^\n]*#'], ['', '$1'], $lib);
ok('lib: 404 koruması dışında echo / print / exit / header YOK', !preg_match('/\b(echo|print)\b|\bheader\(/', $libKod) && substr_count($libKod, 'exit') === 1);
ok('lib: cari_kartlar\'a doğrudan SQL yazmaz (yalnız cari_kart_kaydet); fonksiyon öneki hks_cari_', !preg_match('/(INSERT\s+INTO|UPDATE)\s+cari_/i', $libKod) && str_contains($libKod, 'cari_kart_kaydet($pdo')
    && !array_filter(preg_match_all('/^function (\w+)/m', $lib, $fm) ? $fm[1] : ['x'], static fn(string $f): bool => !str_starts_with($f, 'hks_cari_')));

echo "\n=== 8. Roller (yeni kural: yöneticiye açık, diğer roller VARSAYILAN KAPALI) ===\n";
$flat = role_content_flat();
ok('ui.hks.cari_ekle: dugme, gerek hks.create, since 0', ($flat['ui.hks.cari_ekle']['tur'] ?? '') === 'dugme' && ($flat['ui.hks.cari_ekle']['gerek'] ?? []) === ['hks.create'] && ($flat['ui.hks.cari_ekle']['since'] ?? -1) === 0 && $flat['ui.hks.cari_ekle']['salt'] === false);
ok('ui.hks.cari_duzenle: dugme, gerek hks.edit, since 0', ($flat['ui.hks.cari_duzenle']['tur'] ?? '') === 'dugme' && ($flat['ui.hks.cari_duzenle']['gerek'] ?? []) === ['hks.edit'] && ($flat['ui.hks.cari_duzenle']['since'] ?? -1) === 0);
ok('ROLE_CATALOG_VERSION artırılmadı (3); ui.hks.kisi_havuzu yerinde', ROLE_CATALOG_VERSION === 3 && isset($flat['ui.hks.kisi_havuzu']));
foreach ([[], ['role.sections.detailed'], ['role.catalog.' . ROLE_CATALOG_VERSION]] as $isaret) {
    $x = role_matrix_expand_permissions(array_merge($isaret, $HKS, ['records.write']));
    ok('genişletme hiçbir sürümde kendiliğinden vermez (' . (implode(',', $isaret) ?: 'işaretsiz') . ')', !in_array('ui.hks.cari_ekle', $x, true) && !in_array('ui.hks.cari_duzenle', $x, true));
}
$seed = (string)file_get_contents($ROOT . '/config/helpers.php') . (string)file_get_contents($ROOT . '/config/auth.php') . (string)file_get_contents($ROOT . '/config/role_permission_matrix.php') . (string)file_get_contents($ROOT . '/config/role_pdks_matrix.php');
ok('tohumda / türetmede / legacy_actions\'ta anahtar YOK', !str_contains($seed, 'cari_ekle') && !str_contains($seed, 'cari_duzenle'));
ok('permission_catalog etiketi var (Roller POST beyaz listesi)', isset(role_matrix_catalog_additions()['ui.hks.cari_ekle'], role_matrix_catalog_additions()['ui.hks.cari_duzenle']));
ok('v615 aktarım izni Roller\'den kalktı', !isset(role_matrix_catalog_additions()['cari_aktarim.create']) && !str_contains((string)file_get_contents($ROOT . '/config/role_permission_matrix.php'), 'cari_aktarim'));

echo "\n=== 9. v638: Gönderilenler/Gelen Cari ad çözümleme + yurt içi Cari zorunluluğu ===\n";
require_once $ROOT . '/halkayit/tekrar_gonder_lib.php';
$V_YOK = t_vkn('777777772');
$V_HVZ = t_vkn('888888881');
$pdo->prepare("INSERT INTO hks_kisiler (tc, ad, cep, kullanim_sayisi, olusturma) VALUES (?, ?, '', 1, '2026-01-01 00:00:00')")->execute([$V_HVZ, 'Yalnız Havuz Firması']);

// 9a. hks_gonderilen_adlari + hks_gelen_kisi_adlari (Cari öncelikli, Havuz yedek)
$adMap = hks_gonderilen_adlari($pdo, [
    "Yurt içi → $V5",                              // YALNIZ cari_kartlar'da (hks_kisiler'de YOK!)
    "Satın Alım ← $T5",                            // YALNIZ cari_kartlar.tckn'de (havuzda da var; cari kazanmalı)
    "Yurt içi → $V1",                              // hem caride hem havuzda → cari (güncel ünvan) havuzu ezer
    "Satın Alım ← $TE",                            // eski veri: 11 hane vergi_no
    "Yurt içi → $V_HVZ",                           // yalnız hks_kisiler'de → havuz yedek
    "Yurt içi → $V4",                              // pasif cari kart → geçmiş kayıtta yine adı görünür
    "Yurt içi → $V6",                              // personel cari kart → HARİÇ (kişisel veri sızmaz)
    'Yurt içi → ' . CARI_YURTDISI_VKN,             // 2222222222 → HARİÇ
    "Yurt içi → $V_YOK",                           // hiçbir yerde yok
    'Rusya',                                       // ihracat ülke adı
]);
ok('yalnız caride olan VKN (havuzda yok) → cari ünvanı çözülür', ($adMap[$V5] ?? '') === 'YENİ FİRMA LTD.'
    && hks_gonderilen_ulke_isimle("Yurt içi → $V5", $adMap) === 'Yurt içi → YENİ FİRMA LTD.', json_encode($adMap, JSON_UNESCAPED_UNICODE));
ok('carideki güncel ünvan havuzdaki eski adı EZER', ($adMap[$V1] ?? '') === 'ÖRNEK İHRACAT YENİ ÜNVAN A.Ş.', json_encode($adMap[$V1] ?? null, JSON_UNESCAPED_UNICODE));
ok('TCKN (tckn) + eski 11 haneli vergi_no → cari ünvanı', ($adMap[$T5] ?? '') === 'YENİ MÜSTAHSİL BEŞ' && ($adMap[$TE] ?? '') === 'ESKİ KAYIT TÜCCAR');
ok('caride yoksa havuz yedek olarak çalışır', ($adMap[$V_HVZ] ?? '') === 'Yalnız Havuz Firması');
ok('pasif cari kart geçmiş gönderimde yine görünür', ($adMap[$V4] ?? '') === 'PASİF ÖRNEK LTD.');
ok('personel + 2222222222 + kayıtsız VKN haritaya GİRMEZ', !isset($adMap[$V6], $adMap[CARI_YURTDISI_VKN], $adMap[$V_YOK]));

$gelenMap = hks_gelen_kisi_adlari($pdo, [$V5, $V1, $V_HVZ, $V6, $V_YOK]);
ok('gelen_sorgu (hks_gelen_kisi_adlari) da Cari + Havuz birleştirir', ($gelenMap[$V5] ?? '') === 'YENİ FİRMA LTD.'
    && ($gelenMap[$V1] ?? '') === 'ÖRNEK İHRACAT YENİ ÜNVAN A.Ş.' && ($gelenMap[$V_HVZ] ?? '') === 'Yalnız Havuz Firması' && !isset($gelenMap[$V6], $gelenMap[$V_YOK]));

// 9b. Eksik kolon (tckn yok) + havuz tablosu yok senaryoları
$pdoEski = new PDO('sqlite::memory:');
$pdoEski->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdoEski->exec("CREATE TABLE cari_kartlar (id INTEGER PRIMARY KEY, unvan TEXT, tip TEXT, vergi_no TEXT, aktif INTEGER)");
$pdoEski->prepare("INSERT INTO cari_kartlar VALUES (1, 'Eski Şema Ltd.', 'musteri', ?, 1)")->execute([$V5]);
ok('tckn kolonu ve hks_kisiler tablosu yokken de vergi_no üzerinden cari ünvanı çözülür',
    hks_gonderilen_adlari($pdoEski, ["Yurt içi → $V5"]) === [$V5 => 'Eski Şema Ltd.']);

// 9c. hks_cari_tc_bul + hks_cari_karsi_taraf_kontrol
$cbV = hks_cari_tc_bul($pdo, $V5);
$cbT = hks_cari_tc_bul($pdo, $T5);
$cbE = hks_cari_tc_bul($pdo, $TE);
ok('hks_cari_tc_bul: VKN / TCKN / eski 11 hane vergi_no bulur; personel & 2222222222 & yok → null',
    ($cbV['ad'] ?? '') === 'YENİ FİRMA LTD.' && ($cbV['aktif'] ?? false) === true
    && ($cbT['ad'] ?? '') === 'YENİ MÜSTAHSİL BEŞ' && ($cbE['ad'] ?? '') === 'ESKİ KAYIT TÜCCAR'
    && hks_cari_tc_bul($pdo, $V6, true) === null && hks_cari_tc_bul($pdo, CARI_YURTDISI_VKN, true) === null && hks_cari_tc_bul($pdo, $V_YOK, true) === null);
ok('hks_cari_tc_bul: pasif kart varsayılan null, pasifDahil=true ile aktif=false döner',
    hks_cari_tc_bul($pdo, $V4) === null && ($cp = hks_cari_tc_bul($pdo, $V4, true)) !== null && $cp['aktif'] === false);

ok('karsi_taraf_kontrol: yurt dışı serbest', hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => false, 'ikinciTc' => $V_YOK])['ok'] === true);
ok('karsi_taraf_kontrol: tamamlanacak taslak serbest', hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'tamamlanacak' => true, 'ikinciTc' => $V_YOK])['ok'] === true);
ok('karsi_taraf_kontrol: Cari şeması yoksa serbest', hks_cari_karsi_taraf_kontrol($bos, ['yurtIci' => true, 'ikinciTc' => $V_YOK])['ok'] === true);
ok('karsi_taraf_kontrol: aktif Cari VKN → geçer ve cari bilgisini döner', ($kc = hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'ikinciTc' => $V5]))['ok'] === true && ($kc['cari']['ad'] ?? '') === 'YENİ FİRMA LTD.');
ok('karsi_taraf_kontrol: Caride olmayan çıplak VKN → 422 RED', ($kr = hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'ikinciTc' => $V_YOK]))['ok'] === false && $kr['kod'] === 422 && str_contains($kr['hata'], 'Cari listesinde kayıtlı değil'), json_encode($kr, JSON_UNESCAPED_UNICODE));
ok('karsi_taraf_kontrol: yalnız havuzda olan ama Caride olmayan VKN → 422 RED', ($kh = hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'ikinciTc' => $V_HVZ]))['ok'] === false && $kh['kod'] === 422);
ok('karsi_taraf_kontrol: pasif Cari kart → 422 RED', ($kp = hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'ikinciTc' => $V4]))['ok'] === false && $kp['kod'] === 422 && str_contains($kp['hata'], 'pasif'));
ok('karsi_taraf_kontrol: 2222222222 → 422 RED', ($ky = hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'ikinciTc' => CARI_YURTDISI_VKN]))['ok'] === false && $ky['kod'] === 422);
ok('karsi_taraf_kontrol: geçersiz biçim TC (9 hane / bozuk algoritma) → biçim hatasını hks_bildirim_dogrula\'ya bırakır',
    hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'ikinciTc' => '123456789'])['ok'] === true
    && hks_cari_karsi_taraf_kontrol($pdo, ['yurtIci' => true, 'ikinciTc' => t_bozuk($T8)])['ok'] === true);

// 9d. api.php + app.html statik bağlam kontrolleri
$tk = substr($api, (int)strpos($api, "    case 'taslak_kaydet': {"), (int)strpos($api, "    case 'taslak_kopya_firmaya': {") - (int)strpos($api, "    case 'taslak_kaydet': {"));
$kkU = substr($api, (int)strpos($api, "    case 'kayitli_kisi': {"), 1600);
$app = (string)file_get_contents($ROOT . '/halkayit/app.html');
ok('api taslak_kaydet: hks_cari_karsi_taraf_kontrol + ulkeAd isimlendirme var',
    str_contains($tk, 'hks_cari_karsi_taraf_kontrol($db, $g[\'ortak\'])') && str_contains($tk, 'hks_gonderilen_ulke_isimle($g[\'ortak\'][\'ulkeAd\']'));
ok('api kayitli_kisi: cariSema + cari (hks_cari_tc_bul) döner',
    str_contains($kkU, 'hks_cari_tc_bul($db, $tc, true)') && str_contains($kkU, "'cariSema'") && str_contains($kkU, "'cari'"));
ok('app.html: ikCariKontrol + ikCariDurumCiz + kisiHizliCariAc bağlı; yasak sınıf/id adı yok',
    str_contains($app, 'function ikCariKontrol(tc)') && str_contains($app, 'if (!ikCariKontrol(tc)) return null;')
    && str_contains($app, 'if (!ikCariKontrol(tc)) return;') && str_contains($app, 'ikCariDurumCiz(tc);')
    && str_contains($app, 'async function kisiHizliCariAc(')
    && !preg_match('/class="[^"]*\bkisi-ad\b|\'kisi-ad\b|id="kfAd/', $app));

siparis_test_bitir();
