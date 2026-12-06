<?php
// =========================================================
// scripts/logo_bakiye_smoke.php — Logo Aktarım 5. aşama (v633): cari bakiyeleri (31.08 devir + 01.09 sonrası fiş satırları) → cari hareketleri
//   php scripts/logo_bakiye_smoke.php     → çıkış kodu 0 = hepsi geçti
// Dosya tabanlı geçici SQLite (scripts/_cari_test_lib.php). Canlı DB'ye ve gerçek Logo verisine HİÇ dokunmaz.
// Logo dosyaları burada ÜRETİLİR (Windows-1254); hesap kodları, ünvanlar ve tutarlar uydurmadır.
// Kapsam: plan (açılış toplama, birleşik cari, 420/421 dışlama, eşleşmeyen / çakışan / kartsız hesap) · aktarım (acilis + borc/alacak dekont,
//         açıklama/evrak, kaynak bağı) · mutabakat · tekrar güvenli · Logo'da fiş değişince iptal + yeniden yazma (R2 anahtarı dahil) ·
//         açılış değişimi · pasif cari · cari ekranından iptal yok (kaynakli) · audit · kapı (yönetici / yalnız Logo / yalnız cari / ikisi) · sayfa + uç.
// =========================================================
declare(strict_types=1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/logo_cari_bakiye.php';
require_once $ROOT . '/config/logo_aktarim_ui.php';

ini_set('session.save_path', sys_get_temp_dir()); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', '');
@session_start();
$pdo = db();
$UID = 1; $IS_ADMIN = true; $PERMS = [];
$FIRMA = 3; $DONEM = 2026;
$GEC = sys_get_temp_dir() . '/logo_b_' . getmypid() . '_' . bin2hex(random_bytes(3));
@mkdir($GEC, 0700, true);
register_shutdown_function(static function () use ($GEC): void { foreach (glob($GEC . '/*') ?: [] as $f) @unlink($f); @rmdir($GEC); });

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
    $utf8 .= '<!-- ' . $ad . ' -->' . "\n";   // aynı içerikli dosya "zaten yüklendi" sayılmasın (fişler aynı kalabilir)
    file_put_contents($yol, mb_convert_encoding($utf8, 'Windows-1254', 'UTF-8'));
    return logo_dosya_isle(db(), $yol, $ad, $FIRMA, $DONEM, 1);
}
/** Muhasebe fişi satırı: + borç, − alacak. */
function t_sat(string $gl, float $tutar, string $acik = '', string $fat = ''): array
{
    $r = ['GL_CODE' => $gl];
    if ($tutar >= 0) $r['DEBIT'] = number_format($tutar, 2, '.', ''); else { $r['SIGN'] = '1'; $r['CREDIT'] = number_format(-$tutar, 2, '.', ''); }
    if ($acik !== '') $r['DESCRIPTION'] = $acik;
    if ($fat !== '') $r['INVOICE_NO'] = $fat;
    return $r;
}
function t_fis(string $ref, string $no, string $tarih, string $mod, array $satirlar): array
{
    $r = ['INTERNAL_REFERENCE' => $ref, 'TYPE' => '4', 'NUMBER' => $no, 'DATE' => $tarih];
    if ($mod !== '') $r['SOURCE_MODULE'] = $mod;
    return $r + ['TRANSACTIONS' => ['TRANSACTION' => $satirlar]];
}
function t_bakiye(int $cari, bool $yalnizLogo = true): int
{
    $w = $yalnizLogo ? " AND kaynak_modul IN ('logo_acilis', 'logo_fis')" : '';
    $st = db()->prepare("SELECT COALESCE(SUM(CASE WHEN yon = 'B' THEN tutar ELSE -tutar END), 0) FROM cari_hareketler WHERE durum = 'gecerli' AND cari_id = ?$w");
    $st->execute([$cari]);
    return cari_kurus((string)$st->fetchColumn());
}
function t_say(string $w = '1=1'): int { return (int)db()->query("SELECT COUNT(*) FROM cari_hareketler WHERE $w")->fetchColumn(); }

echo "=== 1. Şema + kartlar ===\n";
cari_t_sema_kur($pdo); cari_ek_migrate($pdo);
$GLOBALS['_logo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
logo_aktarim_migrate($pdo);
$kart = static function (string $kod, string $unvan, string $tip): int {
    $r = cari_kart_kaydet(db(), ['kod' => $kod, 'unvan' => $unvan, 'tip' => $tip, 'para_birimi' => 'TRY', 'aktif' => '1'], 1);
    if (empty($r['ok'])) throw new RuntimeException('kart: ' . (string)$r['hata']);
    return (int)$r['id'];
};
$A = $kart('C90001', 'DENEME TİCARET', 'ikisi');
$B = $kart('C90002', 'ÖRNEK TARIM', 'tedarikci');
$C = $kart('C90003', 'BİRİNCİ ALICI', 'musteri');
$D = $kart('C90004', 'İKİNCİ ALICI', 'musteri');
$E = $kart('C90005', 'KONKORDATO HESABI', 'diger');
ok('ön koşul: 5 cari kart', $A && $B && $C && $D && $E);

$cariXml = [
    ['INTERNAL_REFERENCE' => '1', 'CODE' => '120.01.001', 'TITLE' => 'DENEME TİCARET'],
    ['INTERNAL_REFERENCE' => '2', 'CODE' => '320.KONK.001', 'GL_CODE' => '320.01.005', 'TITLE' => 'DENEME TİCARET'],   // aynı cari (birleşik), muhasebe kodu GL_CODE'dan
    ['INTERNAL_REFERENCE' => '3', 'CODE' => '320.01.002', 'TITLE' => 'ÖRNEK TARIM'],
    ['INTERNAL_REFERENCE' => '4', 'CODE' => '320.01.009', 'TITLE' => 'BAĞLANMAMIŞ SATICI'],                             // bizde cariye bağlı değil
    ['INTERNAL_REFERENCE' => '5', 'CODE' => '120.01.003', 'TITLE' => 'BİRİNCİ ALICI'],
    ['INTERNAL_REFERENCE' => '6', 'CODE' => '120.01.004', 'GL_CODE' => '120.01.003', 'TITLE' => 'İKİNCİ ALICI'],       // aynı muhasebe kodu → farklı cari = çakışma
    ['INTERNAL_REFERENCE' => '7', 'CODE' => '420.01.001', 'TITLE' => 'KONKORDATO HESABI'],                             // 420 → asla gelmez
];
$y = t_yukle('cari.xml', t_xml('AR_APS', 'AR_AP', $cariXml));
ok('cari.xml yüklendi (7 kart)', count($y) === 1 && !empty($y[0]['ok']) && $y[0]['kayit'] === 7, json_encode($y, JSON_UNESCAPED_UNICODE));
foreach ([1 => $A, 2 => $A, 3 => $B, 5 => $C, 6 => $D, 7 => $E] as $ref => $hedef) {
    logo_eslesme_yaz($pdo, $FIRMA, 'cari', ['ref' => $ref, 'kod' => 'X' . $ref, 'hedef_tablo' => 'cari_kartlar', 'hedef_id' => $hedef, 'durum' => 'aktarildi', 'birincil' => 1], 1);
}

echo "\n=== 2. Muhasebe fişleri ===\n";
$V3 = static fn(float $t): array => t_fis('1003', 'M0003', '01.09.2026', '2', [t_sat('120.01.001', $t, 'SATIŞ FATURASI', 'FT001'), t_sat('600.01', -$t)]);
$V2 = static fn(float $t): array => t_fis('1002', 'M0002', '31.08.2026', '3', [t_sat('120.01.001', -$t, 'TAHSİLAT'), t_sat('100.01', $t)]);
$fisler = static fn(float $v2, float $v3, bool $v6 = false): array => array_merge([
    t_fis('1001', 'M0001', '01.01.2026', '', [t_sat('120.01.001', 1000), t_sat('320.01.005', -300), t_sat('320.01.002', -500), t_sat('320.01.009', -70),
        t_sat('120.01.003', 40), t_sat('420.01.001', -999), t_sat('320.99.999', -10), t_sat('100.01', 879)]),
    $V2($v2), $V3($v3),
    t_fis('1004', 'M0004', '15.09.2026', '', [t_sat('320.01.002', 500), t_sat('421.01.001', -500)]),                        // konkordato aktarımı (elle mahsup)
    t_fis('1005', 'M0005', '20.09.2026', '4', [t_sat('320.01.005', -0.01, 'BANKA MASRAFI'), t_sat('320.01.009', 70), t_sat('320.99.999', 10), t_sat('102.01', -79.99)]),
], $v6 ? [t_fis('1006', 'M0006', '05.10.2026', '2', [t_sat('320.01.002', -100, 'ALIŞ FATURASI'), t_sat('153.01', 100)])] : []);
$y = t_yukle('masraffisleri.xml', t_xml('GL_VOUCHERS', 'GL_VOUCHER', $fisler(200, 250.50)));
ok('muhasebe fişleri yüklendi (5 fiş)', count($y) === 1 && !empty($y[0]['ok']) && $y[0]['kayit'] === 5, json_encode($y, JSON_UNESCAPED_UNICODE));

echo "\n=== 3. Plan (yazmaz) ===\n";
$P = logo_bakiye_plan($pdo, $FIRMA, $DONEM);
$z = $P['ozet'];
ok('plan DB\'ye yazmaz', t_say() === 0);
ok('cari 2 (A birleşik + B); 420 / çakışan / bağlanmamış dışarıda', $z['cari'] === 2 && isset($P['tara']['logo'][$A], $P['tara']['logo'][$B]) && !isset($P['tara']['logo'][$E]) && !isset($P['tara']['logo'][$C]), json_encode($z));
ok('açılış: A = 1000 − 300 − 200 = 500 borç · B = 500 alacak', $P['tara']['acilis'][$A] === 50000 && $P['tara']['acilis'][$B] === -50000 && $z['acilis'] === 2 && $z['acilis_borc'] === 50000 && $z['acilis_alacak'] === 50000);
ok('01.09 sonrası: 3 fiş, 3 satır (satış, konkordato aktarımı, 0,01 masraf); 420/421 satırı yok', $z['fis'] === 3 && $z['satir'] === 3
    && !array_filter($P['tara']['satirlar'], static fn(array $s): bool => str_starts_with($s['gl'], '42')));
ok('bekleyen 5 (2 açılış + 3 satır), zaten 0', $z['yeni'] === 5 && $z['zaten'] === 0);
ok('bağlanmamış hesap 1 (bakiye 0) · çakışan 1 · kartsız alt hesap 1 (devir −10, bugün 0)', $z['eslesmemis'] === 1 && $z['eslesmemis_bakiye'] === 0 && $z['cakisan'] === 1
    && $z['kartsiz'] === 1 && $z['kartsiz_acilis'] === -1000 && $z['kartsiz_bakiye'] === 0, json_encode($z));
ok('Logo güncel bakiye: A = 750,49 borç · B = 0', $P['tara']['logo'][$A] === 75049 && $P['tara']['logo'][$B] === 0);
$is = []; foreach ($P['isler'] as $x) $is[$x['tur'] . ':' . $x['cari_id'] . ':' . $x['kurus']] = $x;
ok('iş: A açılış B 500 · B açılış A 500 · A borç dekont 250,50 · B borç dekont 500 · A alacak dekont 0,01', isset($is['acilis:' . $A . ':50000'], $is['acilis:' . $B . ':50000'], $is['borc_dekont:' . $A . ':25050'], $is['borc_dekont:' . $B . ':50000'], $is['alacak_dekont:' . $A . ':1'])
    && $is['acilis:' . $A . ':50000']['yon'] === 'B' && $is['acilis:' . $B . ':50000']['yon'] === 'A', json_encode(array_keys($is)));
$s3 = $is['borc_dekont:' . $A . ':25050'];
ok('satır: tarih fiş tarihi, evrak Logo fiş no, açıklama + belge no; boş açıklama → LOGO MUHASEBE FİŞİ', $s3['tarih'] === '2026-09-01' && $s3['evrak'] === 'M0003' && $s3['aciklama'] === 'SATIŞ FATURASI (BELGE: FT001)'
    && $is['borc_dekont:' . $B . ':50000']['aciklama'] === 'LOGO MUHASEBE FİŞİ M0004' && $is['acilis:' . $A . ':50000']['tarih'] === '2026-08-31');
ok('istek anahtarları ≤ 40 ve kalıba uygun', !array_filter($P['isler'], static fn(array $x): bool => strlen($x['ik']) > 40 || !preg_match('/^[A-Za-z0-9_-]+$/', $x['ik'])));

echo "\n=== 4. Sayfa önizleme ===\n";
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'bakiye']]);
$b = $r['govde'];
if (($cik = getenv('LOGO_BAKIYE_HTML')) !== false && $cik !== '') file_put_contents($cik, $b);
ok('Cari bakiye sekmesi: 200, sekme bağlantısı, bakiye_aktar formu + zorunlu onay kutusu', $r['hata'] === null && $r['kod'] === 200 && str_contains($b, 'sekme=bakiye') && str_contains($b, 'value="bakiye_aktar"')
    && str_contains($b, 'name="onay" value="1" required'), (string)$r['hata']);
ok('uyarılar: bağlanmamış hesap + çakışan + kartsız alt hesap; liste 320.01.009', str_contains($b, 'bağlı olmayan 1 Logo cari hesabı') && str_contains($b, 'farklı carilere bağlı: 1') && str_contains($b, 'cari kartı olmayan 1 muhasebe alt hesabı') && str_contains($b, 'Cari kartı olmayan alt hesaplar (1)')
    && str_contains($b, '320.01.009'));

echo "\n=== 5. Aktarım + mutabakat ===\n";
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
ok('sonuç: yeni 5, hata 0, kalan 0', $s['ok'] && $s['yeni'] === 5 && $s['hata'] === 0 && $s['kalan'] === 0, json_encode($s, JSON_UNESCAPED_UNICODE));
ok('ledger: 2 açılış · 2 borç dekontu · 1 alacak dekontu; hepsi TRY, kaynaklı', t_say("tur = 'acilis'") === 2 && t_say("tur = 'borc_dekont'") === 2 && t_say("tur = 'alacak_dekont'") === 1
    && t_say("para_birimi = 'TRY' AND kaynak_modul IN ('logo_acilis', 'logo_fis') AND kaynak_id > 0") === 5);
ok('bakiye: A 750,49 · B 0 (konkordato aktarımı borcu düşürdü) · E (420) satırı yok', t_bakiye($A) === 75049 && t_bakiye($B) === 0 && t_say('cari_id = ' . $E) === 0);
$st = $pdo->prepare("SELECT * FROM cari_hareketler WHERE cari_id = ? AND tur = 'borc_dekont'"); $st->execute([$A]); $h = $st->fetchAll(PDO::FETCH_ASSOC)[0]; unset($st);   // imleç açık kalırsa SQLite alt süreç yazmasını kilitler
ok('satır alanları: tarih / evrak_no / açıklama / kaynak logo_fis', $h['tarih'] === '2026-09-01' && $h['evrak_no'] === 'M0003' && $h['aciklama'] === 'SATIŞ FATURASI (BELGE: FT001)' && $h['kaynak_modul'] === 'logo_fis' && str_starts_with((string)$h['belge_no'], 'BDK-2026-'));
$M = logo_bakiye_mutabakat($pdo, $FIRMA, $DONEM);
ok('mutabakat: 1 bakiyeli cari, tutan 1, tutmayan 0, fark 0', $M['ozet']['cari'] === 1 && $M['ozet']['tutan'] === 1 && $M['ozet']['tutmayan'] === 0 && $M['ozet']['fark_toplam'] === 0
    && $M['satirlar'][0]['cari_id'] === $A && $M['satirlar'][0]['logo'] === 75049 && $M['satirlar'][0]['genel'] === 75049, json_encode($M['ozet']));

echo "\n=== 6. Tekrar + cari ekranı ===\n";
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
ok('tekrar: yeni 0, zaten 5, satır sayısı aynı', $s['yeni'] === 0 && $s['zaten'] === 5 && t_say() === 5, json_encode($s, JSON_UNESCAPED_UNICODE));
$r = cari_hareket_iptal($pdo, (int)$h['id'], 'ELLE İPTAL DENEMESİ', 1);
ok('cari ekranından Logo satırı iptal edilemez (kod kaynakli)', empty($r['ok']) && ($r['kod'] ?? '') === 'kaynakli', json_encode($r, JSON_UNESCAPED_UNICODE));

echo "\n=== 7. Logo'da fiş değişti ===\n";
t_yukle('masraffisleri2.xml', t_xml('GL_VOUCHERS', 'GL_VOUCHER', $fisler(200, 260.50)));
$z = logo_bakiye_plan($pdo, $FIRMA, $DONEM)['ozet'];
ok('plan: değişen fiş 1, bekleyen 1', $z['iptal_fis'] === 1 && $z['yeni'] === 1 && $z['iptal_acilis'] === 0, json_encode($z));
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
ok('aktar: eski satır iptal 1, yeni 1; A = 760,49', $s['iptal'] === 1 && $s['yeni'] === 1 && t_bakiye($A) === 76049 && t_say("durum = 'iptal'") === 1, json_encode($s, JSON_UNESCAPED_UNICODE));
t_yukle('masraffisleri3.xml', t_xml('GL_VOUCHERS', 'GL_VOUCHER', $fisler(200, 250.50)));
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
$ik = (string)$pdo->query("SELECT istek_anahtari FROM cari_hareketler WHERE durum = 'gecerli' AND tur = 'borc_dekont' AND cari_id = $A")->fetchColumn();
ok('eski içeriğe dönüş: iptal edilmiş anahtar yeniden kullanılmaz (…R2), A = 750,49', $s['iptal'] === 1 && $s['yeni'] === 1 && str_ends_with($ik, 'R2') && t_bakiye($A) === 75049, json_encode([$s, $ik]));
t_yukle('masraffisleri4.xml', t_xml('GL_VOUCHERS', 'GL_VOUCHER', $fisler(250, 250.50)));
$z = logo_bakiye_plan($pdo, $FIRMA, $DONEM)['ozet'];
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
ok('31.08 öncesi fiş değişti: açılış iptal + yeni (A açılış 450), A = 700,49', $z['iptal_acilis'] === 1 && $s['iptal'] === 1 && $s['yeni'] === 1 && t_bakiye($A) === 70049
    && t_say("durum = 'gecerli' AND tur = 'acilis' AND cari_id = $A") === 1, json_encode([$z, $s]));
ok('mutabakat yine tutuyor', logo_bakiye_mutabakat($pdo, $FIRMA, $DONEM)['ozet']['tutmayan'] === 0);

echo "\n=== 8. Pasif cari ===\n";
$pdo->exec("UPDATE cari_kartlar SET aktif = 0 WHERE id = $B");
t_yukle('masraffisleri5.xml', t_xml('GL_VOUCHERS', 'GL_VOUCHER', $fisler(250, 250.50, true)));
$z = logo_bakiye_plan($pdo, $FIRMA, $DONEM)['ozet'];
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
$M = logo_bakiye_mutabakat($pdo, $FIRMA, $DONEM);
ok('pasif cariye satır yazılmaz: plan pasif 1, aktar yeni 0, mutabakat tutmayan 1 (B −100)', $z['pasif_satir'] === 1 && $z['pasif_cari'] === 1 && $s['yeni'] === 0 && $s['pasif'] === 1
    && $M['ozet']['tutmayan'] === 1 && $M['satirlar'][0]['cari_id'] === $B && $M['satirlar'][0]['fark'] === 10000 && !$M['satirlar'][0]['aktif'], json_encode([$z, $s, $M['ozet']]));
$pdo->exec("UPDATE cari_kartlar SET aktif = 1 WHERE id = $B");
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
ok('cari aktifleşince yeniden aktar: yeni 1, B = −100, hepsi tutuyor', $s['yeni'] === 1 && t_bakiye($B) === -10000 && logo_bakiye_mutabakat($pdo, $FIRMA, $DONEM)['ozet']['tutmayan'] === 0);

echo "\n=== 9. Parça sınırı ===\n";
$pdo->exec("DELETE FROM cari_hareketler"); $pdo->exec("DELETE FROM audit_log WHERE module = 'logo_bakiye'");   // yalnız test: sıfırdan
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1, 2);
ok('en çok 2 satır: yeni 2, kalan 4', $s['yeni'] === 2 && $s['kalan'] === 4 && str_contains($s['mesaj'], 'yeniden'), json_encode($s, JSON_UNESCAPED_UNICODE));
$s = logo_bakiye_aktar($pdo, $FIRMA, $DONEM, 1);
ok('ikinci basış: kalan 4 yazıldı, mutabakat tutuyor', $s['yeni'] === 4 && $s['kalan'] === 0 && logo_bakiye_mutabakat($pdo, $FIRMA, $DONEM)['ozet']['tutmayan'] === 0);

echo "\n=== 10. Audit ===\n";
$aud = implode("\n", $pdo->query("SELECT COALESCE(new_values, '') FROM audit_log WHERE module = 'logo_bakiye'")->fetchAll(PDO::FETCH_COLUMN));
ok('özet audit import / logo_bakiye: yalnız sayılar (ünvan yok)', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'logo_bakiye' AND action = 'import'")->fetchColumn() === 2
    && str_contains($aud, '"yeni"') && !str_contains($aud, 'DENEME') && !str_contains($aud, 'TARIM'));
ok('satır auditleri cari modülünde, kaynak bağıyla', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'cari' AND action = 'create' AND new_values LIKE '%logo_fis%'")->fetchColumn() >= 3);

echo "\n=== 11. Kapı ===\n";
ok('yönetici: logo_bakiye_can açık', logo_bakiye_can());
$IS_ADMIN = false;
$PERMS = ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create'];
ok('yalnız Logo Aktarım yetkili rol: kapalı (cari hareket ekleme yok)', !logo_bakiye_can());
$PERMS = ['users.admin', 'muhasebe.cari_kartlari.read', 'muhasebe.cari.create', 'muhasebe.cari.edit'];
ok('yalnız cari yetkili rol: kapalı (Logo Aktarım işlemi yok)', !logo_bakiye_can());
$PERMS = ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.cari_kartlari.read', 'muhasebe.cari.create'];
ok('Logo Aktarım işlem + cari ekleme yetkili rol: açık', logo_bakiye_can());
$IS_ADMIN = true; $PERMS = [];

echo "\n=== 12. Uç ===\n";
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'bakiye_aktar', 'csrf' => 'test-csrf-belirteci', 'onay' => '1'], 'admin' => false,
    'perms' => ['muhasebe.cari_logo_aktarim.read', 'muhasebe.cari_logo_aktarim.create', 'muhasebe.cari_kartlari.read']]);
ok('uç: cari ekleme yetkisi olmayan rol bakiye_aktar → forbidden', str_contains((string)$r['hata'], 'forbidden'), json_encode([$r['kod'], $r['hata']]));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'bakiye_aktar', 'csrf' => 'yanlis', 'onay' => '1']]);
ok('uç: yanlış CSRF reddedilir', $r['kod'] === 403 || str_contains((string)$r['hata'], 'csrf') || str_contains($r['govde'], 'CSRF'));
$n0 = t_say();
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'bakiye_aktar', 'csrf' => 'test-csrf-belirteci']]);
ok('uç: onay kutusu yoksa yazmaz (hata mesajı)', $r['kod'] === 303 && ($r['flash']['type'] ?? $r['flash']['tip'] ?? '') === 'error' && t_say() === $n0, json_encode([$r['kod'], $r['flash']], JSON_UNESCAPED_UNICODE));
t_yukle('masraffisleri6.xml', t_xml('GL_VOUCHERS', 'GL_VOUCHER', array_merge($fisler(250, 250.50, true), [t_fis('1007', 'M0007', '10.10.2026', '3', [t_sat('120.01.001', -50.25, 'TAHSİLAT'), t_sat('100.01', 50.25)])])));
$r = cari_t_istek(['dosya' => 'cari_logo_kaydet.php', 'post' => ['islem' => 'bakiye_aktar', 'csrf' => 'test-csrf-belirteci', 'onay' => '1']]);
ok('uç: yönetici bakiye_aktar → 303 sekme=bakiye + başarı, 1 yeni satır', $r['kod'] === 303 && (bool)array_filter($r['basliklar'], static fn(string $h): bool => str_contains($h, 'sekme=bakiye'))
    && ($r['flash']['type'] ?? $r['flash']['tip'] ?? '') === 'success' && t_say() === $n0 + 1, json_encode([$r['kod'], $r['flash'], $r['hata']], JSON_UNESCAPED_UNICODE));
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'bakiye']]);
ok('sayfa: bekleyen yok → form yok, "Bütün carilerin bakiyesi Logo ile aynı."', $r['hata'] === null && !str_contains($r['govde'], 'value="bakiye_aktar"') && str_contains($r['govde'], 'Bütün carilerin bakiyesi Logo ile aynı.'));
$r = cari_t_istek(['dosya' => 'cari_logo_aktarim.php', 'get' => ['sekme' => 'bakiye', 'tumu' => '1']]);
ok('sayfa ?tumu=1: cari satırları + kart bağlantısı', $r['hata'] === null && str_contains($r['govde'], 'cari_kartlari.php?id=' . $A) && str_contains($r['govde'], 'Yalnız tutmayanları göster'));

siparis_test_bitir();
