<?php
// =========================================================
// scripts/logo_stok_smoke.php — Logo Aktarım 4. aşama (v632): dönemde faturalarda kullanılan malzeme kartları → stok kartları
//   php scripts/logo_stok_smoke.php     → çıkış kodu 0 = hepsi geçti
// Dosya tabanlı geçici SQLite (scripts/_cari_test_lib.php; stok şeması stok_migrate ile). Canlı DB'ye ve gerçek Logo verisine HİÇ dokunmaz.
// Logo dosyaları burada ÜRETİLİR (Windows-1254); kart adları/kodları uydurmadır.
// Kapsam: stok şeması yoksa kurulum notu · kullanım taraması (yalnız TYPE=0 satırları, satış + satınalma) · plan (tip, birim,
//         KDV, GTİP, İngilizce ad, kod çakışması, aynı adlı karta bağlama, birimi tanınmayan) · aktarım (stok_kart_kaydet + defter) ·
//         tekrar güvenli · Diğer grubu varsayılan seçilmez · audit · kapı · sayfa + uç.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/logo_stok.php';
require_once $ROOT . '/config/logo_aktarim_ui.php';

ini_set('session.save_path', sys_get_temp_dir()); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', '');
@session_start();
$pdo = db();
$UID = 1; $IS_ADMIN = true; $PERMS = [];
$FIRMA = 3; $DONEM = 2026;
$GEC = sys_get_temp_dir() . '/logo_s_' . getmypid() . '_' . bin2hex(random_bytes(3));
@mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });

/** Basit XML yazıcı: değer dizi ise iç içe; list<array> ise aynı etiket tekrarlanır. */
function t_el(string $etiket, mixed $v, string $girinti = '  '): string
{
    if (is_array($v) && array_is_list($v)) return implode('', array_map(static fn(mixed $x): string => t_el($etiket, $x, $girinti), $v));
    if (is_array($v)) {
        $o = "$girinti<$etiket>\n";
        foreach ($v as $k => $x) $o .= t_el((string)$k, $x, $girinti . '  ');
        return $o . "$girinti</$etiket>\n";
    }
    return "$girinti<$etiket>" . htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</$etiket>\n";
}
function t_xml(string $kok, string $etiket, array $kayitlar): string
{
    return "<?xml version=\"1.0\" encoding=\"ISO-8859-9\"?>\n<$kok>\n" . t_el($etiket, $kayitlar) . "</$kok>\n";
}
function t_yukle(string $ad, string $utf8): array
{
    global $GEC, $FIRMA, $DONEM;
    $yol = $GEC . '/' . $ad;
    file_put_contents($yol, mb_convert_encoding($utf8, 'Windows-1254', 'UTF-8'));
    return logo_dosya_isle(db(), $yol, $ad, $FIRMA, $DONEM, 1);
}
function esl(int $ref): ?array
{
    $st = db()->prepare("SELECT * FROM logo_eslesme WHERE tur = 'malzeme' AND logo_ref = ?");
    $st->execute([$ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}
function kk(int $ref): ?array { $e = esl($ref); return ($e && $e['hedef_id']) ? stok_kart_oku(db(), (int)$e['hedef_id']) : null; }

echo "=== 1. Şema ===\n";
cari_t_sema_kur($pdo); cari_ek_migrate($pdo);
$GLOBALS['_logo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
logo_aktarim_migrate($pdo);
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'stok']]);
ok('stok şeması yokken Stok kartları sekmesi: 200 + "Stok modülü kurulu değil" (form yok)', $r['hata'] === null && $r['kod'] === 200 && str_contains($r['govde'], 'Stok modülü kurulu değil') && !str_contains($r['govde'], 'stok_aktar'), (string)$r['hata']);
$GLOBALS['_stok_ddl_calistir'] = $GLOBALS['_logo_ddl_calistir'];
stok_migrate($pdo); stok_ek_migrate($pdo); stok_ihracat_migrate($pdo);
ok('stok + ek + ihracat şeması hazır', stok_hazir($pdo) && stok_ek_hazir($pdo) && stok_ihracat_hazir($pdo));
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'stok']]);
ok('veri yokken: yükleme notu', $r['hata'] === null && str_contains($r['govde'], 'Hazırlık alanında Logo malzeme kartı yok'));

// Bizde önceden olan kartlar: biri Logo koduyla çakışan kodlu (farklı ad), biri Logo kartıyla AYNI adlı ürün
$cak = stok_kart_kaydet($pdo, ['kod' => '153.02.01', 'ad' => 'ELLE AÇILMIŞ KART', 'tip' => 'malzeme', 'ana_birim' => 'adet', 'kdv_orani' => '20'], 1);
$ayni = stok_kart_kaydet($pdo, ['kod' => 'URN-1', 'ad' => 'Taze Örnek Meyve', 'tip' => 'urun', 'ana_birim' => 'kg', 'kdv_orani' => '1'], 1);
ok('ön koşul: iki elle kart', $cak['ok'] && $ayni['ok'], json_encode([$cak, $ayni], JSON_UNESCAPED_UNICODE));

echo "\n=== 2. Yükleme ===\n";
$I = static fn(string $ref, string $kod, string $ad, string $birim, array $ek = []): array => array_merge(['INTERNAL_REFERENCE' => $ref, 'CARD_TYPE' => '1', 'CODE' => $kod, 'NAME' => $ad, 'UNITSET_CODE' => $birim], $ek);
$kartlar = [
    $I('1', '153.01.01', 'TAZE DENEME MEYVE (FRESH TEST FRUIT)', 'KG', ['VAT' => '1', 'GTIPCODE' => '0809.29.00.00.00', 'NAME3' => 'ÇEŞİT A']),   // ürün, GTİP noktasız, İngilizce ad
    $I('2', '153.01.02', 'TAZE  İKİNCİ MEYVE / FRESH SECOND', 'KG', ['VAT' => '1', 'GTIPCODE' => '08.06.10.10.00.00.99']),               // GTİP > 12 hane → boş; '/' sonrası İngilizce
    $I('3', '153.01.03', 'DONDURULMUŞ DENEME', 'KG'),                                                                                      // GTİP'siz 153.01 → ürün; KDV yok → %1
    $I('4', '153.02.01', 'DENEME KASA', 'AD', ['SELVAT' => '20']),                                                                         // bizde dolu kod → -2; KDV SELVAT'tan
    $I('5', '153.02.02', 'DENEME KOLİ', 'PK', ['VAT' => '20']),
    $I('6', '153.02.03', 'DENEME ŞERİT', 'XYZ', ['VAT' => '20']),                                                                         // birim tanınmaz → atlanır
    $I('7', '150.01.01', 'BAHÇE GİDERİ', 'LİTRE', ['VAT' => '20']),                                                                       // diğer
    $I('8', '153.01.09', 'TAZE ÖRNEK MEYVE', 'KG', ['VAT' => '1', 'GTIPCODE' => '0808.40.00.00.00']),                                    // bizdeki aynı adlı ürüne bağlanır
    $I('9', '153.02.99', 'KULLANILMAYAN KART', 'AD', ['VAT' => '20']),                                                                    // faturada yok → gelmez
    $I('10', '254.01.001', 'SABİT KIYMET', 'AD', ['CARD_TYPE' => '4', 'VAT' => '20']),                                                    // faturada yok → gelmez
];
$T = static fn(string $tip, string $kod): array => ['TYPE' => $tip, 'MASTER_CODE' => $kod];
$satis = [['INTERNAL_REFERENCE' => '101', 'TYPE' => '8', 'NUMBER' => 'S1', 'DATE' => '10.09.2026', 'TRANSACTIONS' => ['TRANSACTION' => [$T('0', '153.01.01'), $T('0', '153.01.02'), $T('4', '153.02.99')]]]];   // TYPE 4 (hizmet) sayılmaz
$alis = [
    ['INTERNAL_REFERENCE' => '201', 'TYPE' => '1', 'NUMBER' => 'A1', 'DATE' => '11.09.2026', 'TRANSACTIONS' => ['TRANSACTION' => [$T('0', '153.01.03'), $T('0', '153.02.01'), $T('0', '153.02.02'), $T('0', '153.02.03')]]],
    ['INTERNAL_REFERENCE' => '202', 'TYPE' => '1', 'NUMBER' => 'A2', 'DATE' => '12.09.2026', 'TRANSACTIONS' => ['TRANSACTION' => [$T('0', '150.01.01'), $T('0', '153.01.09'), $T('0', '153.01.01'), $T('0', 'YOK.KOD')]]],
];
$y = array_merge(t_yukle('malzeme.xml', t_xml('ITEMS', 'ITEM', $kartlar)), t_yukle('satis.xml', t_xml('SALES_INVOICES', 'INVOICE', $satis)), t_yukle('alis.xml', t_xml('PURCHASE_INVOICES', 'INVOICE', $alis)));
ok('3 dosya yüklendi (malzeme 10 · satış 1 · alış 2)', count(array_filter($y, static fn(array $r): bool => !empty($r['ok']))) === 3 && array_sum(array_column($y, 'kayit')) === 13, json_encode($y, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Kullanım + plan (yazmaz) ===\n";
$K = logo_stok_kullanilan($pdo, $FIRMA, $DONEM);
ok('kullanım: yalnız TYPE=0 satırları; 153.01.01 iki faturada (2); hizmet satırı sayılmaz', ($K['153.01.01'] ?? 0) === 2 && !isset($K['153.02.99']) && count($K) === 9, json_encode($K));
$aSay = (int)$pdo->query('SELECT COUNT(*) FROM stok_kartlar')->fetchColumn();
$P = logo_stok_plan($pdo, $FIRMA, $DONEM);
$S = []; foreach ($P['satirlar'] as $s) $S[$s['ref']] = $s;
ok('plan: 8 kart (kullanılmayan 2 gelmez · kartsız kod 1), DB değişmez', count($P['satirlar']) === 8 && $P['ozet']['kullanilmayan'] === 2 && $P['ozet']['kartsiz_kod'] === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM stok_kartlar')->fetchColumn() === $aSay, json_encode($P['ozet'], JSON_UNESCAPED_UNICODE));
ok('tip: 153.01 / GTİP → urun · 153.02 → malzeme · diğer → diger', $S[1]['grup'] === 'urun' && $S[3]['grup'] === 'urun' && $S[4]['grup'] === 'malzeme' && $S[7]['grup'] === 'diger' && $S[8]['grup'] === 'urun');
ok('birim: KG→kg · AD→adet · PK→paket · LİTRE→lt · XYZ → birim_yok', $S[1]['g']['ana_birim'] === 'kg' && $S[4]['g']['ana_birim'] === 'adet' && $S[5]['g']['ana_birim'] === 'paket' && $S[7]['g']['ana_birim'] === 'lt'
    && $S[6]['durum'] === 'birim_yok' && $P['ozet']['birim_yok'] === ['XYZ' => 1]);
ok('KDV: VAT · SELVAT yedeği · ürün varsayılanı %1', $S[1]['g']['kdv_orani'] === '1' && $S[4]['g']['kdv_orani'] === '20' && $S[3]['g']['kdv_orani'] === '1');
ok('GTİP rakamlara iner; 12 haneyi aşan boş kalır', $S[1]['g']['gtip'] === '080929000000' && $S[2]['g']['gtip'] === '' && $S[2]['gtip_atlandi'] === true);
ok('İngilizce ad: parantez içi · "/" sonrası · yoksa boş', $S[1]['g']['ingilizce_ad'] === 'FRESH TEST FRUIT' && $S[2]['g']['ingilizce_ad'] === 'FRESH SECOND' && $S[3]['g']['ingilizce_ad'] === '');
ok('kod: Logo kodu; bizde dolu → -2; ad boşlukları tekleşir; notlarda LOGO kodu + NAME3', $S[1]['g']['kod'] === '153.01.01' && $S[4]['g']['kod'] === '153.02.01-2' && $S[2]['g']['ad'] === 'TAZE İKİNCİ MEYVE / FRESH SECOND'
    && $S[1]['g']['notlar'] === 'LOGO 153.01.01 · ÇEŞİT A');
ok('aynı adlı ürün → bağlanacak (kod verilmez)', $S[8]['bagla'] === (int)$ayni['id'] && !isset($S[8]['g']['kod']) && $P['ozet']['grup']['urun']['bagla'] === 1);
ok('varsayılan gruplar Diğer\'i içermez', logo_stok_varsayilan_gruplar() === ['urun', 'malzeme']);

echo "\n=== 4. Sayfa önizleme ===\n";
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'stok']]);
$b = $r['govde'];
ok('Stok kartları sekmesi: 200, sekme bağlantısı, stok_aktar formu, birim uyarısı, kart listesi', $r['hata'] === null && $r['kod'] === 200 && str_contains($b, 'sekme=stok') && str_contains($b, 'value="stok_aktar"')
    && str_contains($b, 'Birimi tanınmayan kart: XYZ (1)') && str_contains($b, 'Kart listesi (8)') && str_contains($b, 'Bağlanacak (#' . (int)$ayni['id'] . ')'), (string)$r['hata']);
ok('grup kutuları: Ürün + Malzeme işaretli, Diğer işaretsiz', str_contains($b, 'value="urun" aria-label="Ürün (meyve / sebze) aktar" checked') && str_contains($b, 'value="malzeme" aria-label="Malzeme (ambalaj vb.) aktar" checked')
    && str_contains($b, 'value="diger" aria-label="Diğer (gider / yatırım kalemi) aktar">'));

echo "\n=== 5. Aktarım ===\n";
$s = logo_stok_aktar($pdo, $FIRMA, $DONEM, 1, logo_stok_varsayilan_gruplar());
ok('sonuç: yeni 5 · bağlanan 1 · birim atlanan 1 · seçilmeyen (Diğer) 1 · hata 0', $s['ok'] && $s['yeni'] === 5 && $s['bagla'] === 1 && $s['atlanan_birim'] === 1 && $s['atlanan_secim'] === 1 && $s['hata'] === 0, json_encode($s, JSON_UNESCAPED_UNICODE));
$k1 = kk(1); $k2 = kk(2); $k4 = kk(4);
ok('kart: ürün — kod/ad (büyük harf)/tip/birim/KDV/GTİP/İngilizce/not/aktif, hızlı değil', $k1 && $k1['kod'] === '153.01.01' && $k1['ad'] === 'TAZE DENEME MEYVE (FRESH TEST FRUIT)' && $k1['tip'] === 'urun' && $k1['ana_birim'] === 'kg'
    && (int)$k1['kdv_orani'] === 1 && $k1['gtip'] === '080929000000' && $k1['ingilizce_ad'] === 'FRESH TEST FRUIT' && str_contains((string)$k1['notlar'], 'LOGO 153.01.01') && (int)$k1['aktif'] === 1 && (int)$k1['hizli'] === 0,
    json_encode($k1, JSON_UNESCAPED_UNICODE));
ok('kart: GTİP\'i atlanan ürün GTİP\'siz açıldı; malzeme -2 kodlu, GTİP/ambalaj yok', $k2 && $k2['gtip'] === null && $k4 && $k4['kod'] === '153.02.01-2' && $k4['tip'] === 'malzeme' && $k4['gtip'] === null && $k4['ambalaj_tip_id'] === null);
ok('aynı adlı → bizdeki karta bağlandı, defter baglandi / stok_kartlar', ($e = esl(8)) && (int)$e['hedef_id'] === (int)$ayni['id'] && $e['durum'] === 'baglandi' && $e['hedef_tablo'] === 'stok_kartlar' && $e['neden'] === 'tip:urun');
ok('birim yok + Diğer için defter satırı YOK', esl(6) === null && esl(7) === null);
ok('stok hareketi açılmadı (miktar yok)', (int)$pdo->query('SELECT COUNT(*) FROM stok_hareketler')->fetchColumn() === 0);

echo "\n=== 6. Tekrar + Diğer ===\n";
$n0 = (int)$pdo->query('SELECT COUNT(*) FROM stok_kartlar')->fetchColumn();
$s2 = logo_stok_aktar($pdo, $FIRMA, $DONEM, 1, logo_stok_varsayilan_gruplar());
ok('tekrar: yeni 0, zaten 6, kart sayısı aynı', $s2['yeni'] === 0 && $s2['zaten'] === 6 && (int)$pdo->query('SELECT COUNT(*) FROM stok_kartlar')->fetchColumn() === $n0, json_encode($s2, JSON_UNESCAPED_UNICODE));
$s3 = logo_stok_aktar($pdo, $FIRMA, $DONEM, 1, ['diger']);
ok('yalnız Diğer seçilince: 1 yeni (tip diger, İngilizce ad/GTİP yok)', $s3['yeni'] === 1 && ($k7 = kk(7)) && $k7['tip'] === 'diger' && $k7['ana_birim'] === 'lt' && $k7['ingilizce_ad'] === null);
ok('grup seçilmezse hiçbir şey yapılmaz', !logo_stok_aktar($pdo, $FIRMA, $DONEM, 1, [])['ok']);

echo "\n=== 7. Audit ===\n";
ok('özet audit: import / logo_stok (yalnız sayılar)', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'logo_stok' AND action = 'import'")->fetchColumn() >= 3);
ok('kart create auditleri (stok)', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'stok' AND action = 'create'")->fetchColumn() >= 2 + 6);

echo "\n=== 8. Kapı ===\n";
ok('yönetici: logo_stok_can açık', logo_stok_can());
$IS_ADMIN = false;
$PERMS = ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.cari.create'];
ok('yalnız Logo Aktarım (+ cari) yetkili rol: kapalı (stok yazma yok)', !logo_stok_can());
$PERMS = ['users.admin', 'muhasebe.stok_kartlari.read', 'muhasebe.stok.create', 'muhasebe.stok.edit'];
ok('yalnız stok yetkili rol: kapalı (Logo Aktarım işlemi yok)', !logo_stok_can());
$PERMS = ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.stok_kartlari.read', 'muhasebe.stok.create', 'muhasebe.stok.edit'];
ok('Logo Aktarım işlem + stok yazma yetkili rol: açık', logo_stok_can());
$IS_ADMIN = true; $PERMS = [];

echo "\n=== 9. Uç ===\n";
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'stok_aktar', 'csrf' => 'test-csrf-belirteci', 'grup' => ['urun']], 'admin' => false,
    'perms' => ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.cari_kartlari.read', 'muhasebe.cari.create']]);
ok('uç: stok yetkisi olmayan rol stok_aktar → forbidden', str_contains((string)$r['hata'], 'forbidden'), json_encode([$r['kod'], $r['hata']]));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'stok_aktar', 'csrf' => 'yanlis', 'grup' => ['urun']]]);
ok('uç: yanlış CSRF reddedilir', $r['kod'] === 403 || str_contains((string)$r['hata'], 'csrf') || str_contains($r['govde'], 'CSRF'));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'stok_aktar', 'csrf' => 'test-csrf-belirteci', 'grup' => ['urun', 'malzeme']]]);
ok('uç: yönetici stok_aktar → 303 sekme=stok + başarı', $r['kod'] === 303 && (bool)array_filter($r['basliklar'], static fn(string $h): bool => str_contains($h, 'sekme=stok'))
    && ($r['flash']['type'] ?? $r['flash']['tip'] ?? '') === 'success', json_encode([$r['kod'], $r['flash'], $r['hata']], JSON_UNESCAPED_UNICODE));
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'stok']]);
ok('sayfa: bekleyen yok (birimsiz kart hariç) → form yok, birim uyarısı durur', $r['hata'] === null && !str_contains($r['govde'], 'value="stok_aktar"') && str_contains($r['govde'], 'Birimi tanınmayan kart: XYZ (1)'));

siparis_test_bitir();
