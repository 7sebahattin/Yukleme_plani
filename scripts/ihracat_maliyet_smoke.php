<?php
// =========================================================
// scripts/ihracat_maliyet_smoke.php — Operasyon › İhracat ve Maliyet (v711) testi (Firebird GEREKMEZ; geçici SQLite)
//   1 saf kurallar (K/Z KDV dahil, kur yok, satır maliyet dağılımı A/B/C/D, E satıra dağılmaz) · 2 düzeltme taslağı
//   (SEBO faturasından kopya, tekrar açınca aynı taslak, iptal / çok yüklemeli / yüklemesiz red, "yeniden hesapla" kapalı)
//   · 3 ekran (liste tüm satır tıklanır, fatura ekranı dağılım + maliyet + Düzenle, düzeltme editörü) · 4 yetki · 5 yönlendirme
//   · 6 statik (menü Operasyon'da, SEBO'ya / aynaya yazmaz).
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_kopru_core.php';
require_once $ROOT . '/config/ihracat_maliyet_core.php';
require_once $ROOT . '/config/ihracat_maliyet_ekran.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
if (!$CARI_T_MEVCUT) {
    cari_t_sema_kur($db);
    $db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
    $db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
}
$tek = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st->fetchColumn(); })();
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;
$yakin = static fn(mixed $a, float $b, float $e = 0.00011): bool => $a !== null && abs((float)$a - $b) < $e;

echo "=== 1. Saf kurallar ===\n";
ok('K/Z = Tutar (TL, KDV dahil) − Maliyet: TL fatura 1000 + KDV 100 − 600 = 500', im_kz(['dov_kodu' => 'TL', 'tutar' => 1000, 'kdv_tutari' => 100, 'maliyet_tutar' => 600]) === 500.0);
ok('K/Z döviz: 100 USD × 40 + KDV 0 − 1500 = 2500', im_kz(['dov_kodu' => 'USD', 'dov_kuru' => 40, 'tutar' => 100, 'kdv_tutari' => 0, 'maliyet_tutar' => 1500]) === 2500.0);
ok('K/Z: döviz faturasında kur yoksa (boş / 1) hesaplanmaz', im_kz(['dov_kodu' => 'USD', 'dov_kuru' => null, 'tutar' => 100, 'maliyet_tutar' => 1]) === null
    && im_kz(['dov_kodu' => 'EUR', 'dov_kuru' => 1, 'tutar' => 100, 'maliyet_tutar' => 1]) === null);
ok('im_kz_durum: üç durum (kur_yok öncelikli, maliyet_yok, var) ve maliyetsizde im_kz null',
    im_kz_durum(['dov_kodu' => 'USD', 'dov_kuru' => 1, 'maliyet_tutar' => 0]) === 'kur_yok'
    && im_kz_durum(['dov_kodu' => 'USD', 'dov_kuru' => null, 'maliyet_tutar' => 500]) === 'kur_yok'
    && im_kz_durum(['dov_kodu' => 'USD', 'dov_kuru' => 40, 'maliyet_tutar' => 0]) === 'maliyet_yok'
    && im_kz_durum(['dov_kodu' => 'TL', 'dov_kuru' => 1, 'maliyet_tutar' => null]) === 'maliyet_yok'
    && im_kz_durum(['dov_kodu' => 'USD', 'dov_kuru' => 40, 'maliyet_tutar' => 500]) === 'var'
    && im_kz(['dov_kodu' => 'USD', 'dov_kuru' => 40, 'tutar' => 100, 'maliyet_tutar' => 0]) === null);
ok('im_taslak_toplam: KDV dahil Tutar (TL) ve K/Z', (function (): bool {
    $tt = im_taslak_toplam(['dov_kuru' => 40, 'tutar' => 1600, 'maliyet_tutar' => 14600], null, 20.0);
    return $tt['kdv_tl'] === 320.0 && $tt['tl_tutar'] === 64320.0 && $tt['kz'] === 49720.0;
})());
ok('adres: boş değerler düşer', im_url() === 'ihracat_maliyet.php' && im_url(['ref' => 5, 'sekme' => null, 'x' => '']) === 'ihracat_maliyet.php?ref=5');
$sat = [['id' => 1, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'safi' => 1000, 'tutar' => 1100], ['id' => 2, 'stok_ref' => 5, 'ambalaj_ref' => 8, 'safi' => 500, 'tutar' => 600],
    ['id' => 3, 'stok_ref' => 6, 'ambalaj_ref' => 7, 'safi' => 500, 'tutar' => 400]];
$mal = [['grubu' => 'A', 'urun_ref' => 5, 'tutar' => 15000], ['grubu' => 'A', 'urun_ref' => 6, 'tutar' => 3000], ['grubu' => 'B', 'urun_ref' => 5, 'tanim_ref' => 7, 'tutar' => 450],
    ['grubu' => 'B', 'urun_ref' => 5, 'tanim_ref' => 8, 'tutar' => 200], ['grubu' => 'C', 'urun_ref' => 5, 'tutar' => 30], ['grubu' => 'C', 'urun_ref' => 6, 'tutar' => 10],
    ['grubu' => 'D', 'urun_ref' => -1, 'tutar' => 4000], ['grubu' => 'E', 'urun_ref' => 5, 'tutar' => 999]];
$d = im_satir_dagilim(['dov_kodu' => 'USD', 'dov_kuru' => 40], $sat, $mal);
ok('dağılım satır 1: A 15000÷1500 = 10 · B 450÷1000 · C 30÷1000 · D 4000÷2000 · E 999÷1500 → 13,146 kg/TL; maliyet 13.146; K/Z 44.000 − 13.146',
    $yakin($d[1]['A'], 10) && $yakin($d[1]['B'], 0.45) && $yakin($d[1]['C'], 0.03) && $yakin($d[1]['D'], 2) && $yakin($d[1]['E'], 0.666) && $yakin($d[1]['fiyat'], 13.146)
    && $d[1]['maliyet'] === 13146.0 && $d[1]['tutar_tl'] === 44000.0 && $d[1]['kz'] === 30854.0, json_encode($d[1]));
ok('dağılım satır 2: B ambalajına göre (200÷500); fiyat 13,126; K/Z 17.437', $yakin($d[2]['B'], 0.4) && $yakin($d[2]['C'], 0.06) && $yakin($d[2]['fiyat'], 13.126) && $d[2]['kz'] === 17437.0, json_encode($d[2]));
ok('dağılım satır 3: reçetesiz ambalaj B = 0; A 3000÷500; fiyat 8,02; K/Z 11.990; E kendi ürününe yazılır', $d[3]['B'] === 0.0 && $yakin($d[3]['A'], 6) && $yakin($d[3]['fiyat'], 8.02)
    && $d[3]['kz'] === 11990.0, json_encode($d[3]));
ok('palet bağı bilinmiyorsa C ürünün TÜMÜ ÷ satır safi (aynı ürünün iki ambalaj satırına da yazılır)', $yakin($d[1]['C'], 30 / 1000) && $yakin($d[2]['C'], 30 / 500));
$satP = $sat;
$satP[0]['palet_tanimlari'] = [2]; $satP[1]['palet_tanimlari'] = [3]; $satP[2]['palet_tanimlari'] = [];
$malP = [['grubu' => 'C', 'urun_ref' => 5, 'tanim_ref' => 2, 'tutar' => 30], ['grubu' => 'C', 'urun_ref' => 5, 'tanim_ref' => 3, 'tutar' => 50], ['grubu' => 'C', 'urun_ref' => 6, 'tanim_ref' => 2, 'tutar' => 10]];
$dp = im_satir_dagilim(['dov_kodu' => 'TL', 'dov_kuru' => 1], $satP, $malP);
ok('SEBO kuralı: satırın palet tanımları biliniyorsa C yalnız o tanımlardan (PALET_REFLERI)', $yakin($dp[1]['C'], 30 / 1000) && $yakin($dp[2]['C'], 50 / 500) && $dp[3]['C'] === 0.0, json_encode($dp));
$satE = [['id' => 1, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'palet_tanimlari' => [2]], ['id' => 2, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'palet_tanimlari' => null], ['id' => 3, 'stok_ref' => 5, 'ambalaj_ref' => 7, 'palet_tanimlari' => [9]]];
$eg = im_satir_eksik_gruplar($satE, [['grubu' => 'C', 'urun_ref' => 5, 'tanim_ref' => 2, 'fiyat_kaynak' => 'yok'], ['grubu' => 'E', 'urun_ref' => 5, 'tanim_ref' => 1, 'fiyat_kaynak' => 'yok']]);
ok('fiyatsız kalem işareti aynı kuralı izler: C palet tanımına, E ürüne', array_values($eg) === [['c', 'e'], ['c', 'e'], ['e']], json_encode($eg));
$dk = im_satir_dagilim(['dov_kodu' => 'USD', 'dov_kuru' => null], $sat, $mal);
ok('dağılım: kur yoksa satır TL tutarı ve K/Z boş, maliyet yine hesaplanır', $dk[1]['tutar_tl'] === null && $dk[1]['kz'] === null && $dk[1]['maliyet'] === 13146.0);

echo "\n=== 2. Şema + ayna verisi ===\n";
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
sebo_kopru_migrate($db);
ok('ayna + taslak tabloları hazır', sebo_fatura_hazir($db) && sfh_hazir($db));
$simdi = date('Y-m-d H:i:s');
$bugun = date('Y-m-d');
$kart = $db->prepare("INSERT INTO sebo_kartlar (tur, sebo_anahtar, sebo_ref, kod, ad, ozet_hash, ilk_gorulme) VALUES (?, ?, ?, ?, ?, 'x', ?)");
foreach ([['cari', 90, 'M090', 'ÖRNEK İHRACAT MÜŞTERİSİ'], ['stok', 5, 'AYVA', 'AYVA K-7 İHRACAT'], ['stok', 6, 'ELMA', 'ELMA STARKING'], ['stok', 41, 'KASA', 'PLASTİK KASA 30X50'],
          ['stok', 42, 'PLT', 'PALET TAHTASI'], ['stok', 60, 'NAK', 'NAKLİYE'], ['ambalaj', 7, 'A7', '11-12 AYAK PLASTİK KASA'], ['palet', 2, 'P2', '100X120 PALET']] as [$t, $r, $k, $a]) {
    $kart->execute([$t, (string)$r, $r, $k, $a, $simdi]);
}
$yk = $db->prepare("INSERT INTO sebo_yukleme_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, palet, adet, darali, dara, safi, plaka, dov_ref, dov_kuru, ftr_ref, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, '', 90, 2, 150, 1580, 80, 1500, ?, 2, 40, ?, 0, 0, ?, '', ?, ?, ?)");
$ykd = $db->prepare("INSERT INTO sebo_yukleme_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet_ref, adet, darali, dara, safi) VALUES (?, ?, ?, ?, 7, 2, ?, ?, ?, ?)");
foreach ([700, 701, 702] as $y) {
    $yk->execute([$y, $bugun, 'AY-' . $y, '06 TST ' . $y, 800, 'h' . $y, $simdi, $simdi, $simdi]);
    $ykd->execute([$y * 10 + 1, $y, 1, 5, 100, 1050, 50, 1000]);
    $ykd->execute([$y * 10 + 2, $y, 2, 6, 50, 530, 30, 500]);
}
$f = $db->prepare("INSERT INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, kdv_orani, kdv_tutari, safi, net, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, 90, 2, 'USD', 40, ?, ?, 0, 0, 1500, 1500, ?, 0, 'x', '', ?, ?, ?)");
$fd = $db->prepare("INSERT INTO sebo_ihracat_fatura_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet, adet, safi, net, fiyat, tutar, yukleme_ref) VALUES (?, ?, ?, ?, 7, 1, ?, ?, ?, ?, ?, ?)");
$fm = $db->prepare("INSERT INTO sebo_ihracat_fatura_maliyetleri (sebo_ref, belge_ref, grubu, tanim_ref, stok_ref, urun_ref, miktar, fiyat, tutar) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
// 800: yükleme 700'ün faturası (normal) · 801: iki yükleme (700 + 701) · 802: iptal · 803: yükleme 702 (düzenle düğmesi)
foreach ([[800, 0, [700, 700]], [801, 0, [700, 701]], [802, 1, [701, 701]], [803, 0, [702, 702]]] as [$ref, $iptal, $yukler]) {
    $f->execute([$ref, $bugun, 'IF-' . $ref, 1600, 14600, $iptal, $simdi, $simdi, $simdi]);
    $fd->execute([$ref * 10 + 1, $ref, 1, 5, 100, 1000, 1000, 1.1, 1100, $yukler[0]]);
    $fd->execute([$ref * 10 + 2, $ref, 2, 6, 50, 500, 500, 1.0, 500, $yukler[1]]);
    $fm->execute([$ref * 10 + 1, $ref, 'A', 5, 5, 5, 1000, 10, 10000]);
    $fm->execute([$ref * 10 + 2, $ref, 'A', 6, 6, 6, 500, 6, 3000]);
    $fm->execute([$ref * 10 + 3, $ref, 'B', 7, 41, 5, 100, 2.5, 250]);
    $fm->execute([$ref * 10 + 4, $ref, 'C', 2, 42, 5, 1, 350, 350]);
    $fm->execute([$ref * 10 + 5, $ref, 'D', -1, 60, -1, 1, 1000, 1000]);
}
$yk->execute([703, $bugun, 'AY-703', '06 TST 703', null, 'h703', $simdi, $simdi, $simdi]);
$ykd->execute([7031, 703, 1, 5, 100, 1050, 50, 1000]);
$f->execute([804, $bugun, 'IF-804', 1234.57, 10500, 0, $simdi, $simdi, $simdi]);
$fd->execute([8041, 804, 1, 5, 100, 1000, 1000, null, 1234.57, 703]);   // SEBO'da fiyatsız satır (yalnız tutar)
$fm->execute([8041, 804, 'A', 5, 5, 5, 1000, 10, 10000]);
$fm->execute([8042, 804, 'E', 0, 60, 0, 0, 0, 500]);                       // miktarı 0, tutarı 500 olan özel maliyet
$aynaSay = static fn(): string => $tek('SELECT COUNT(*) FROM sebo_ihracat_faturalari') . '/' . $tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_detaylari') . '/' . $tek('SELECT COUNT(*) FROM sebo_ihracat_fatura_maliyetleri');
$aynaOnce = $aynaSay();
ok('ayna: 5 fatura, 9 satır, 22 maliyet satırı', $aynaOnce === '5/9/22', $aynaOnce);

echo "\n=== 3. Düzeltme taslağı ===\n";
$uc = static fn(array $post, array $s = []) => cari_t_istek($s + ['dosya' => 'sebo_fatura_hazirla_kaydet.php', 'post' => $post + ['csrf' => 'test-csrf-belirteci']]);
$sayfa = static fn(array $s = []) => cari_t_istek($s + ['dosya' => 'ihracat_maliyet.php']);
ok('düzeltme taslağı yokken id boş', im_duzeltme_taslak_id($db, 800) === null);
$r = $uc(['islem' => 'duzelt', 'fatura_ref' => '800']);
$tid = (int)im_duzeltme_taslak_id($db, 800);
ok('Düzenle (fatura 800): 303 → ihracat_maliyet.php?taslak=N', $tid > 0 && in_array('Location: ihracat_maliyet.php?taslak=' . $tid, $r['basliklar'], true), json_encode($r['basliklar']) . (string)$r['hata']);
$t = sfh_taslak_getir($db, $tid);
ok('taslak SEBO faturasının kopyası: yükleme 700, sebo_ref 800, kur 40, 2 satır, 5 maliyet satırı, kaynak "sebo"', (int)$t['taslak']['yukleme_ref'] === 700 && (int)$t['taslak']['sebo_ref'] === 800
    && (float)$t['taslak']['dov_kuru'] === 40.0 && count($t['satirlar']) === 2 && count($t['maliyet']) === 5 && $t['satirlar'][0]['fiyat_kaynak'] === 'sebo'
    && (float)$t['satirlar'][0]['tutar'] === 1100.0 && (float)$t['taslak']['maliyet_tutar'] === 14600.0, json_encode($t['taslak']));
ok('ikinci Düzenle aynı taslağı açar (yeni taslak yok)', im_duzeltme_olustur($db, 800, 1) === $tid && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari') === 1);
$red = static function (callable $f): string { try { $f(); return ''; } catch (InvalidArgumentException $e) { return $e->getMessage(); } };
$db->exec('ALTER TABLE sebo_fatura_taslak_yuklemeleri RENAME TO sakli_tyk');
ok('çok yüklemeli fatura (801), tablo kurulmadan reddedilir (v747)', str_contains($red(fn() => im_duzeltme_olustur($db, 801, 1)), 'birden çok'));
ok('iptal fatura (802) reddedilir', str_contains($red(fn() => im_duzeltme_olustur($db, 802, 1)), 'iptal'));
ok('aynada olmayan fatura reddedilir', str_contains($red(fn() => im_duzeltme_olustur($db, 999, 1)), 'aynada yok'));
$r = $uc(['islem' => 'duzelt', 'fatura_ref' => '801']);
ok('kaydet ucu: red mesajı + faturaya geri döner', ($r['flash']['type'] ?? '') === 'error' && in_array('Location: ihracat_maliyet.php?ref=801', $r['basliklar'], true), json_encode($r['basliklar']));
$db->exec('ALTER TABLE sakli_tyk RENAME TO sebo_fatura_taslak_yuklemeleri');
ok('düzeltme taslağında "yüklemeden yeniden hesapla" kapalı', str_contains($red(fn() => sfh_taslak_yenile($db, $tid, 1)), 'yeniden hesaplanmaz'));
$r = $uc(['islem' => 'yenile', 'id' => (string)$tid]);
ok('kaydet ucu: yenile düzeltme taslağında hata verir, taslak değişmez', ($r['flash']['type'] ?? '') === 'error' && count(sfh_taslak_getir($db, $tid)['maliyet']) === 5);
// Değiştirmeden kaydet: SEBO'nun tutarları korunur (fiyatsız satır, miktarı 0 kalem, yuvarlama)
$r = $uc(['islem' => 'duzelt', 'fatura_ref' => '804']);
$tid4 = (int)im_duzeltme_taslak_id($db, 804);
$form = static function (string $html): array {
    preg_match('~<form[^>]*id="sfhForm".*?</form>~s', $html, $m);
    $post = [];
    foreach (preg_match_all('~<input\b[^>]*>~', $m[0] ?? '', $ii) ? $ii[0] : [] as $tag) {
        if (!preg_match('~\bname="([^"]+)"~', $tag, $n) || str_contains($tag, ' disabled')) continue;
        $v = preg_match('~\bvalue="([^"]*)"~', $tag, $vv) ? html_entity_decode($vv[1], ENT_QUOTES) : '';
        if (preg_match('~^([a-z_]+)\[(\d+)\]$~', $n[1], $k)) $post[$k[1]][$k[2]] = $v; else $post[$n[1]] = $v;
    }
    return $post;
};
$post = $form($sayfa(['get' => ['taslak' => (string)$tid4]])['govde']);
ok('düzeltme editörü: fiyatsız satırda ve miktarı 0 kalemde "tutar esas" işaretli', $tid4 > 0 && in_array('1', $post['tutar_elle'] ?? [], true) && in_array('1', $post['mtutar_elle'] ?? [], true),
    json_encode(['t' => $post['tutar_elle'] ?? null, 'm' => $post['mtutar_elle'] ?? null]));
$r = $uc(['islem' => 'kaydet'] + $post);
$t4 = sfh_taslak_getir($db, $tid4);
ok('değiştirmeden kaydet: satır tutarı 1.234,57 ve maliyet 10.500 korunur', ($r['flash']['type'] ?? '') === 'success' && (float)$t4['satirlar'][0]['tutar'] === 1234.57
    && (float)$t4['taslak']['maliyet_tutar'] === 10500.0, json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . json_encode($t4['taslak']['maliyet_tutar']));
ok('SEBO aynasına dokunulmadı', $aynaSay() === $aynaOnce);

echo "\n=== 4. Ekran ===\n";
$r = $sayfa([]);
ok('liste: tüm satır tıklanır (row-link + data-href), Belge No bağlantısı da var, K/Z sütunu', $r['hata'] === null && str_contains($r['govde'], 'data-href="ihracat_maliyet.php?ref=800"')
    && str_contains($r['govde'], 'class="row-link') && str_contains($r['govde'], 'K/Z (TL)') && str_contains($r['govde'], 'IF-803'), (string)$r['hata']);
ok('liste: sekmeler Faturalar / Faturası kesilmemiş yüklemeler / Taslaklar + "F2 - Ekle"', str_contains($r['govde'], '>Faturalar') && str_contains($r['govde'], 'Faturası kesilmemiş yüklemeler')
    && str_contains($r['govde'], 'sekme=taslaklar') && str_contains($r['govde'], 'F2 - Ekle'));
$durumKontrol = sebo_fatura_durum($db);
ok('A1.6: sekme sayısı iptali saymaz (gecerli=4, aktif=5) ve ipucu gösterir', $durumKontrol['aktif'] === 5 && $durumKontrol['gecerli'] === 4
    && str_contains($r['govde'], 'title="Tüm tarihler, iptal ve silinen hariç">4<'));
$r = $sayfa(['get' => ['ref' => '803']]);
ok('fatura 803: Düzenle formu (islem=duzelt), maliyet kartı, satır dağılım kartı, yükleme bağlantısı, tutarlılık', $r['hata'] === null
    && str_contains($r['govde'], 'name="islem" value="duzelt"') && str_contains($r['govde'], 'name="fatura_ref" value="803"') && str_contains($r['govde'], 'id="im-maliyet"')
    && str_contains($r['govde'], 'data-im-dagilim') && str_contains($r['govde'], 'record_view.php?sebo=702') && str_contains($r['govde'], '>Tutarlılık<'), (string)$r['hata']);
ok('fatura 803: satırlar seçilebilir (data-im-a … ), ilk satır A = 10', str_contains($r['govde'], 'class="im-secilir') && (bool)preg_match('~data-im-a="10"~', $r['govde']));
ok('v740 fatura 803: tek fatura ekranı düzeni (Belge, şerit, Satır K/Z = 1100 × 40 − 11.266,70 = 32.733,30, Miktarlar, Partiler, Toplam)', str_contains($r['govde'], 'data-im-belge')
    && str_contains($r['govde'], 'class="im-serit"') && str_contains($r['govde'], 'data-im-kz="32.733,30"') && str_contains($r['govde'], '<h3>Miktarlar</h3>')
    && str_contains($r['govde'], '<h3>Partiler') && str_contains($r['govde'], '<h3>Toplam</h3>') && !str_contains($r['govde'], 'im-yerlesim'));
ok('fatura 803: K/Z KDV dahil = 1600 × 40 − 14.600 = 49.400,00', str_contains($r['govde'], '49.400,00'));
$r = $sayfa(['get' => ['ref' => '800']]);
ok('fatura 800: taslağı varsa "Düzeltme taslağını aç"', str_contains($r['govde'], 'Düzeltme taslağını aç') && str_contains($r['govde'], 'ihracat_maliyet.php?taslak=' . $tid));
$r = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('v740 düzeltme editörü aynı düzende: başlıkta fatura no, Belge, şerit, Satır K/Z, Miktarlar, Partiler; seyrek işler Diğer menüsünde', str_contains($r['govde'], '<h1>Fatura IF-800 ')
    && str_contains($r['govde'], 'data-im-belge') && str_contains($r['govde'], 'class="im-serit"') && str_contains($r['govde'], 'data-sfh="satir_kz"')
    && str_contains($r['govde'], '<h3>Miktarlar</h3>') && str_contains($r['govde'], '<h3>Partiler') && (bool)preg_match('~im-diger-liste">.*?Taslağı sil~s', $r['govde']) && !str_contains($r['govde'], 'im-yerlesim'));
ok('düzeltme editörü: rozet, SEBO\'daki fatura bağlantısı, yeniden hesapla düğmesi yok, Kaydet var', $r['hata'] === null && str_contains($r['govde'], 'Düzeltme taslağı')
    && str_contains($r['govde'], 'ihracat_maliyet.php?ref=800') && !str_contains($r['govde'], 'Yüklemeden yeniden hesapla') && str_contains($r['govde'], '>Kaydet<'), (string)$r['hata']);
$r = $sayfa(['get' => ['sekme' => 'taslaklar']]);
ok('Taslaklar: düzeltme taslağı satırı tıklanır', str_contains($r['govde'], 'data-href="ihracat_maliyet.php?taslak=' . $tid . '"'));

echo "\n=== 4b. Aşama 1: Sayılar (A1.1–A1.7) ===\n";
require_once $ROOT . '/config/sebo_fatura_yaz.php';
// A1.1 + A1.2: maliyetsiz (805), kursuz + maliyetli (806), hem kursuz hem maliyetsiz (807)
$fA1 = $db->prepare("INSERT INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, kdv_orani, kdv_tutari, safi, net, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, 90, 2, ?, ?, ?, ?, ?, ?, 1000, 1000, 0, 0, 'x', '', ?, ?, ?)");
$fA1->execute([805, $bugun, 805, 'USD', 40, 1000, 0, 0, 0, $simdi, $simdi, $simdi]);          // maliyeti yok (TL 40.000)
$fd->execute([8051, 805, 1, 5, 100, 1000, 1000, 1.0, 1000, 700]);
$fA1->execute([806, $bugun, 806, 'RUB', 1, 50000, 14600, 0, 0, $simdi, $simdi, $simdi]);      // kuru yok, maliyeti 14.600
$fA1->execute([807, $bugun, 807, 'RUB', 1, 20000, 0, 0, 0, $simdi, $simdi, $simdi]);          // hem kuru yok hem maliyeti yok (yalnız kur_yok grubunda)
$la1 = sebo_fatura_liste($db, sebo_fatura_suzgec([]));
$ta1 = $la1['toplam'];
ok('A1.2 dört denklem (normal + maliyetsiz + kursuz + hem kursuz hem maliyetsiz)',
    $ta1['kz'] === round($ta1['kz_tutar'] - $ta1['kz_maliyet'], 2)
    && $ta1['tl_tutar'] === round($ta1['kz_tutar'] + $ta1['maliyetsiz_tutar'], 2)
    && $ta1['maliyet'] === round($ta1['kz_maliyet'] + $ta1['kur_yok_maliyet'], 2)
    && $ta1['fatura'] === $ta1['kz_fatura'] + $ta1['maliyetsiz'] + $ta1['kur_yok']
    && $ta1['kz_fatura'] === 4 && $ta1['maliyetsiz'] === 1 && $ta1['kur_yok'] === 2
    && $ta1['maliyetsiz_tutar'] === 40000.0 && $ta1['kur_yok_maliyet'] === 14600.0, json_encode($ta1));
$rListA1 = $sayfa([]);
ok('A1.1+A1.2 ekran: maliyetsiz fatura listede "maliyet yok", Maliyet kartı kz_maliyet, K/Z açıklama satırı ve Maliyeti yok bağlantısı',
    str_contains($rListA1['govde'], '>maliyet yok<')
    && str_contains($rListA1['govde'], 'K/Z hesabı: ')
    && str_contains($rListA1['govde'], '1 faturanın maliyeti yok</a> (tutarı 40.000,00)')
    && str_contains($rListA1['govde'], '2 faturanın kuru yok (maliyeti 14.600,00)')
    && str_contains($rListA1['govde'], 'maliyetsiz=1')
    && str_contains($rListA1['govde'], 'Maliyet (TL)') && str_contains($rListA1['govde'], 'data-sum="maliyet">54.300,00</strong>'), (string)$rListA1['hata']);
$rDet805 = $sayfa(['get' => ['ref' => '805']]);
ok('A1.1 fatura içi: maliyetsiz faturada Maliyet, K/Z ve Satırlar "maliyet yok" gösterir (yeşil kâr yok)',
    str_contains($rDet805['govde'], '>maliyet yok<') && !str_contains($rDet805['govde'], 'im-arti') && !str_contains($rDet805['govde'], 'data-im-dagilim>'));
$rNoMal = $sayfa(['admin' => false, 'perms' => ['muhasebe.sebo_ihracat_faturalari.read']]);
ok('A1.2 yetki: maliyet yetkisi olmayan K/Z açıklama satırını görmez, yalnız kursuz notunu görür',
    !str_contains($rNoMal['govde'], 'K/Z hesabı:') && !str_contains($rNoMal['govde'], 'Hesap dışı:') && !str_contains($rNoMal['govde'], 'maliyet yok')
    && str_contains($rNoMal['govde'], 'Kuru girilmemiş 2 döviz faturası'));
$rBelgeA1 = $sayfa(['get' => ['belge' => '805']]);
ok('A1.7: Belge No ile aramada tarih aralığı uygulanmadı uyarısı görünür', str_contains($rBelgeA1['govde'], 'Belge No ile aranıyor, tarih aralığı uygulanmadı.'));
// KDV oranı SEBO gibi: taslağa yazılan > düzeltilen faturanınki > 0 (carinin son faturasından tahmin edilmez) + liste ile editör K/Z eşitliği + A1.5 eksik fiyat
$db->exec('UPDATE sebo_ihracat_faturalari SET kdv_orani = 20, kdv_tutari = 320 WHERE sebo_ref = 800');
$db->exec('UPDATE sebo_ihracat_faturalari SET kdv_orani = 10, kdv_tutari = 2000 WHERE sebo_ref = 807');
$kFatura = im_taslak_kdv($db, ['sebo_ref' => 800, 'cari_ref' => 90]);
$kYeni = im_taslak_kdv($db, ['sebo_ref' => 0, 'cari_ref' => 90]);
$kYazili = im_taslak_kdv($db, ['sebo_ref' => 800, 'cari_ref' => 90, 'kdv_orani' => 1]);
ok('KDV: düzeltmede faturanınki (%20), yeni taslakta %0, yazılan (%1) hepsinden önce; gönderim aynı oranı kullanır',
    $kFatura === ['oran' => 20.0, 'kaynak' => 'yazili'] && $kYeni === ['oran' => 0.0, 'kaynak' => 'yok'] && $kYazili === ['oran' => 1.0, 'kaynak' => 'yazili']
    && sfy_kdv_orani($db, ['sebo_ref' => 800, 'cari_ref' => 90]) === 20 && sfy_kdv_orani($db, ['sebo_ref' => 0, 'cari_ref' => 90]) === 0
    && sfy_kdv_orani($db, ['sebo_ref' => 800, 'cari_ref' => 90, 'kdv_orani' => 1]) === 1, json_encode([$kFatura, $kYeni, $kYazili]));
// Taslak $tid (fatura 800 düzeltmesi: tutar 1600, kur 40, KDV %20 → 320, TL 64.320 − maliyet 14.600 = 49.720,00)
// Eksik maliyet fiyatı satırı işareti (A1.5): 1 maliyet kalemini 'yok' yapıp editör ve listede doğrula
$db->exec('UPDATE sebo_fatura_taslak_ek2 SET kdv_orani = 20 WHERE taslak_id = ' . $tid);   // düzeltme %0 iken açılmıştı
$ilkMalId = (int)$tek('SELECT id FROM sebo_fatura_taslak_maliyetleri WHERE taslak_id = ? ORDER BY id LIMIT 1', [$tid]);
$db->prepare("UPDATE sebo_fatura_taslak_maliyetleri SET fiyat_kaynak = 'yok' WHERE id = ?")->execute([$ilkMalId]);
$rTasList = $sayfa(['get' => ['sekme' => 'taslaklar']]);
$rTasDet = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('A1.3+A1.5: taslak listesi ile taslak içi K/Z aynı (49.720,00), eski dipnotlar kalktı, eksik fiyat rozeti ve satır işareti var',
    str_contains($rTasList['govde'], '49.720,00') && str_contains($rTasDet['govde'], '49.720,00')
    && str_contains($rTasDet['govde'], 'data-kdv="20"') && (bool)preg_match('~name="kdv_orani" data-sfh="kdv" value="20"~', $rTasDet['govde'])
    && !str_contains($rTasList['govde'], "KDV'siz gösterilir") && !str_contains($rTasDet['govde'], 'fatura kesilince belli olur')
    && str_contains($rTasList['govde'], '>eksik fiyat<')
    && str_contains($rTasDet['govde'], 'im-eksik-satir') && str_contains($rTasDet['govde'], '<tr id="im-maliyet-' . $ilkMalId . '" class="im-eksik-satir"')
    && str_contains($rTasDet['govde'], '⚠ 1 maliyet kaleminin fiyatı girilmemiş.') && str_contains($rTasDet['govde'], '<span data-sfh-eksik-say>1 fiyat eksik</span>'));
// Yeni taslakta KDV % kutusu 0 ile açılır
$db->prepare('UPDATE sebo_fatura_taslaklari SET sebo_ref = NULL WHERE id = ?')->execute([$tid]);
$db->exec('UPDATE sebo_fatura_taslak_ek2 SET kdv_orani = 0 WHERE taslak_id = ' . $tid);
$ek2Yedek = $db->query('SELECT * FROM sebo_fatura_taslak_ek2 WHERE taslak_id = ' . $tid)->fetch(PDO::FETCH_ASSOC);
$db->exec('DELETE FROM sebo_fatura_taslak_ek2 WHERE taslak_id = ' . $tid);
$rTasSon = $sayfa(['get' => ['taslak' => (string)$tid]]);
ok('yeni taslakta KDV % kutusu 0 ile açılır (son faturadan tahmin yok)', str_contains($rTasSon['govde'], 'data-kdv="0"')
    && (bool)preg_match('~name="kdv_orani" data-sfh="kdv" value="0"~', $rTasSon['govde']) && !str_contains($rTasSon['govde'], 'tahmini'));
if ($ek2Yedek) $db->prepare('INSERT INTO sebo_fatura_taslak_ek2 (' . implode(',', array_keys($ek2Yedek)) . ') VALUES (' . implode(',', array_fill(0, count($ek2Yedek), '?')) . ')')->execute(array_values($ek2Yedek));
$db->prepare('UPDATE sebo_fatura_taslaklari SET sebo_ref = 800, cari_ref = 90 WHERE id = ?')->execute([$tid]);
$db->prepare("UPDATE sebo_fatura_taslak_maliyetleri SET fiyat_kaynak = 'sebo' WHERE id = ?")->execute([$ilkMalId]);
$db->exec('UPDATE sebo_ihracat_faturalari SET kdv_orani = 0, kdv_tutari = 0 WHERE sebo_ref = 800');
$db->exec('DELETE FROM sebo_ihracat_fatura_detaylari WHERE belge_ref IN (805, 806, 807)');
$db->exec('DELETE FROM sebo_ihracat_faturalari WHERE sebo_ref IN (805, 806, 807)');

// Ek 1: Maliyet kalemi yoksa "maliyet yok", satış fiyatı boşsa "fiyat yok" (editör + liste aynı, toplam K/Z'ye girmez, kaydetme engellenmez)
$ek1Satir = sfh_taslak_getir($db, $tid);
$ilkSatId = (int)$ek1Satir['satirlar'][0]['id'];
$eskiSatFiyat = $ek1Satir['satirlar'][0]['fiyat'];
$eskiSatTutar = $ek1Satir['satirlar'][0]['tutar'];
$db->prepare('UPDATE sebo_fatura_taslak_satirlari SET fiyat = NULL, tutar = NULL WHERE id = ?')->execute([$ilkSatId]);
$rFiyatYokDet = $sayfa(['get' => ['taslak' => (string)$tid]]);
$rFiyatYokLst = $sayfa(['get' => ['sekme' => 'taslaklar']]);
ok('Ek 1 satış fiyatı boş: editör ve listede "fiyat yok", toplam K/Z kartına girmez',
    str_contains($rFiyatYokDet['govde'], 'data-oz="kar"><span class="sebo-rozet sebo-gecikmeli" title="Satış fiyatı boş satır var">fiyat yok</span>')
    && !str_contains($rFiyatYokDet['govde'], '49.400,00')
    && str_contains($rFiyatYokLst['govde'], '>fiyat yok<') && str_contains($rFiyatYokLst['govde'], 'data-kz-durum="fiyat_yok"')
    && !str_contains($rFiyatYokLst['govde'], '49.400,00')
    && str_contains($rFiyatYokLst['govde'], 'Satış fiyatı boş 1 taslak K/Z toplamına girmedi.'));
$rEk1Kaydet = $uc([
    'islem' => 'kaydet', 'id' => (string)$tid, 'damga' => sfh_taslak_damga(sfh_taslak_getir($db, $tid)),
    'tarih' => (string)$ek1Satir['taslak']['tarih'], 'dov_kuru' => '40', 'aciklama' => (string)$ek1Satir['taslak']['aciklama'],
    'fire' => [$ilkSatId => '0'], 'fiyat' => [$ilkSatId => ''], 'tutar' => [$ilkSatId => ''], 'tutar_elle' => [$ilkSatId => '0'],
]);
ok('Ek 1 satış fiyatı boşken kaydetme engellenmez', ($rEk1Kaydet['flash']['type'] ?? '') === 'success', (string)($rEk1Kaydet['flash']['msg'] ?? ''));
$db->prepare('UPDATE sebo_fatura_taslak_satirlari SET fiyat = ?, tutar = ? WHERE id = ?')->execute([$eskiSatFiyat, $eskiSatTutar, $ilkSatId]);
// Maliyet kalemi olmayan taslak (geçici kopya)
$db->prepare("INSERT INTO sebo_fatura_taslaklari (yukleme_ref, yukleme_hash, tarih, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, net, aciklama, durum, created_at)
    VALUES (701, 'hx', ?, 90, 2, 'USD', 40, 1600, 0, 1000, '', 'taslak', ?)")->execute([$bugun, $simdi]);
$tidMalYok = (int)$db->lastInsertId();
$db->prepare("INSERT INTO sebo_fatura_taslak_satirlari (taslak_id, satir_no, stok_ref, ambalaj_ref, palet, adet, darali, dara, safi, fire, net, fiyat, tutar, fiyat_kaynak)
    VALUES (?, 1, 5, 7, 1, 100, 1050, 50, 1000, 0, 1000, 1.6, 1600, 'elle')")->execute([$tidMalYok]);
$rMalYokDet = $sayfa(['get' => ['taslak' => (string)$tidMalYok]]);
$rMalYokLst = $sayfa(['get' => ['sekme' => 'taslaklar']]);
ok('Ek 1 maliyet kalemi yok: editör ve listede "maliyet yok", toplam K/Z kartına girmez',
    str_contains($rMalYokDet['govde'], 'data-oz="kar"><span class="sebo-rozet sebo-gecikmeli" title="Maliyeti girilmemiş">maliyet yok</span>')
    && str_contains($rMalYokLst['govde'], 'data-record-id="t' . $tidMalYok . '"')
    && str_contains($rMalYokLst['govde'], 'data-kz-durum="maliyet_yok"')
    && !str_contains($rMalYokLst['govde'], '113.400,00')
    && str_contains($rMalYokLst['govde'], 'Maliyeti olmayan 1 taslak K/Z toplamına girmedi.'));
$rEk1MalKaydet = $uc([
    'islem' => 'kaydet', 'id' => (string)$tidMalYok, 'damga' => sfh_taslak_damga(sfh_taslak_getir($db, $tidMalYok)),
    'tarih' => $bugun, 'dov_kuru' => '40', 'aciklama' => 'MALIYETSIZ',
]);
ok('Ek 1 maliyet kalemi yokken kaydetme engellenmez', ($rEk1MalKaydet['flash']['type'] ?? '') === 'success', (string)($rEk1MalKaydet['flash']['msg'] ?? ''));
$db->prepare('DELETE FROM sebo_fatura_taslak_satirlari WHERE taslak_id = ?')->execute([$tidMalYok]);
$db->prepare('DELETE FROM sebo_fatura_taslaklari WHERE id = ?')->execute([$tidMalYok]);

echo "\n=== 5. Yetki ===\n";
ok('izinsiz kullanıcı: sayfa KAPALI', $yasak($sayfa(['admin' => false, 'perms' => ['records.read', 'muhasebe.fatura.read', 'muhasebe.satis_faturalari.read']])));
$okur = ['muhasebe.sebo_ihracat_faturalari.read'];
$r = $sayfa(['admin' => false, 'perms' => $okur, 'get' => ['ref' => '803']]);
ok('yalnız SEBO faturası Gör: fatura açılır; maliyet, K/Z, Düzenle yok', $r['hata'] === null && str_contains($r['govde'], 'IF-803') && !str_contains($r['govde'], 'id="im-maliyet"')
    && !str_contains($r['govde'], 'value="duzelt"') && !str_contains($r['govde'], 'id="immDialog"') && !str_contains($r['govde'], '49.400,00'), (string)$r['hata']);
$xl = static fn(array $get, array $s = []) => $sayfa($s + ['get' => $get + ['export' => 'xlsx']]);
$xo = [];
foreach (['fatura' => ['ref' => '803'], 'taslak' => ['taslak' => (string)$tid]] as $k => $get) {
    $dosya = sys_get_temp_dir() . "/im_maliyet_{$k}_" . getmypid() . '.xlsx';
    $x = $xl($get, ['govde_dosya' => $dosya]);
    require_once $ROOT . '/vendor/autoload.php';
    $xo[$k] = is_file($dosya) ? json_encode(\PhpOffice\PhpSpreadsheet\IOFactory::load($dosya)->getActiveSheet()->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : 'dosya yok: ' . mb_substr($x['govde'], 0, 300) . $x['hata'];
    @unlink($dosya);
}
ok('v741 Maliyetler › Excel: fatura ve taslak dökümü iner (başlık, cari, grup, toplam)', str_contains($xo['fatura'], 'Maliyet Dökümü · Fatura IF-803') && str_contains($xo['fatura'], 'A · Ürün')
    && str_contains($xo['fatura'], 'Toplam maliyet (TL)') && str_contains($xo['taslak'], 'Maliyet Dökümü') && str_contains($xo['taslak'], 'Hesaplanan'), mb_substr($xo['fatura'] . $xo['taslak'], 0, 900));
ok('v741 Excel: maliyet içerik anahtarı ya da dışa aktarma yetkisi yoksa KAPALI', $yasak($xl(['ref' => '803'], ['admin' => false, 'perms' => [...$okur, 'reports.export']]))
    && $yasak($xl(['ref' => '803'], ['admin' => false, 'perms' => [...$okur, 'ui.sebo.fatura_maliyet']])) && $yasak($xl(['taslak' => (string)$tid], ['admin' => false, 'perms' => [...$okur, 'reports.export']])));
ok('yalnız SEBO faturası Gör: taslak sekmeleri yok, taslak KAPALI, Düzenle ucu KAPALI', !str_contains($sayfa(['admin' => false, 'perms' => $okur])['govde'], 'sekme=taslaklar')
    && $yasak($sayfa(['admin' => false, 'perms' => $okur, 'get' => ['taslak' => (string)$tid]])) && $yasak($uc(['islem' => 'duzelt', 'fatura_ref' => '803'], ['admin' => false, 'perms' => $okur])));
$ikili = ['muhasebe.sebo_ihracat_faturalari.read', 'muhasebe.sebo_fatura_hazirla.read', 'muhasebe.sebo_fatura_hazirla.create'];
$r = $sayfa(['admin' => false, 'perms' => $ikili, 'get' => ['ref' => '803']]);
ok('fatura Gör + taslak yetkisi, maliyet içerik anahtarı YOK: SEBO faturasında maliyet / K/Z / Düzenle görünmez', $r['hata'] === null && !str_contains($r['govde'], 'id="im-maliyet"')
    && !str_contains($r['govde'], '49.400,00') && !str_contains($r['govde'], 'Maliyet fiyatı') && !str_contains($r['govde'], 'value="duzelt"'), (string)$r['hata']);
ok('… Düzenle ucu da KAPALI (taslak faturanın maliyetini kopyalar)', $yasak($uc(['islem' => 'duzelt', 'fatura_ref' => '803'], ['admin' => false, 'perms' => $ikili])) && im_duzeltme_taslak_id($db, 803) === null);
ok('maliyet içerik anahtarı yoksa ?maliyetsiz=1 süzgeci yok sayılır', str_contains($sayfa(['admin' => false, 'perms' => $okur, 'get' => ['maliyetsiz' => '1']])['govde'], 'IF-803'));
$r = $uc(['islem' => 'duzelt', 'fatura_ref' => '803'], ['admin' => false, 'perms' => [...$ikili, 'ui.sebo.fatura_maliyet']]);
ok('fatura Gör + maliyet + taslak Ekle: Düzenle çalışır', im_duzeltme_taslak_id($db, 803) !== null, json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
$tOkur = ['muhasebe.sebo_fatura_hazirla.read', 'muhasebe.sebo_fatura_hazirla.create'];
ok('yalnız taslak yetkisi: Düzenle ucu SEBO faturası Gör ister (KAPALI)', $yasak($uc(['islem' => 'duzelt', 'fatura_ref' => '804'], ['admin' => false, 'perms' => $tOkur])));
ok('yalnız taslak yetkisi: fatura ekranı KAPALI, taslak sekmesi açık', $yasak($sayfa(['admin' => false, 'perms' => $tOkur, 'get' => ['ref' => '803']]))
    && str_contains($sayfa(['admin' => false, 'perms' => $tOkur, 'get' => ['sekme' => 'taslaklar']])['govde'], 'ihracat_maliyet.php?taslak=' . $tid));

echo "\n=== 5b. Aşama 4: Bağlantılar, baskı ve yazılar ===\n";
// A4.1: Fatura Ref bağlantısı yetkiliye çıkar, yetkisize düz yazı kalır (Araç Yükleme Fişleri detay)
$db->exec("UPDATE sebo_yukleme_fisleri SET ftr_ref = 800 WHERE sebo_ref = 700");
$rYkYetkili = cari_t_istek(['dosya' => 'sebo_yukleme_fisleri.php', 'get' => ['ref' => '700'], 'admin' => false, 'perms' => ['muhasebe.sebo_yukleme_fisleri.read', 'muhasebe.sebo_ihracat_faturalari.read']]);
$rYkYetkisiz = cari_t_istek(['dosya' => 'sebo_yukleme_fisleri.php', 'get' => ['ref' => '700'], 'admin' => false, 'perms' => ['muhasebe.sebo_yukleme_fisleri.read']]);
ok('A4.1 Araç Yükleme Fişleri detay: Fatura Ref bağlantısı yetkiliye çıkar, yetkisize düz yazı kalır',
    str_contains($rYkYetkili['govde'], 'href="ihracat_maliyet.php?ref=800"')
    && !str_contains($rYkYetkisiz['govde'], 'href="ihracat_maliyet.php?ref=800"'),
    (string)$rYkYetkili['hata']);

// A4.2: İki yüklemeli faturada (ref=801: 700 ve 701) iki araç bağlantısı belge no + plaka ile ve Partiler ikisinden de gelir
$db->exec("UPDATE sebo_yukleme_fisleri SET belge_no = 7000, plaka = '34 AAA 700' WHERE sebo_ref = 700");
$db->exec("UPDATE sebo_yukleme_fisleri SET belge_no = 7001, plaka = '34 BBB 701' WHERE sebo_ref = 701");
$db->prepare("INSERT OR REPLACE INTO sebo_palet_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, ?, 90, 0, 0, 'p', '', ?, ?, ?)")
    ->execute([9700, $bugun, 9700, 'PRT-700', $simdi, $simdi, $simdi]);
$db->prepare("INSERT OR REPLACE INTO sebo_palet_fisleri (sebo_ref, tarih, belge_no, parti_no, cari_ref, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (?, ?, ?, ?, 90, 0, 0, 'p', '', ?, ?, ?)")
    ->execute([9701, $bugun, 9701, 'PRT-701', $simdi, $simdi, $simdi]);
$db->prepare("INSERT OR REPLACE INTO sebo_yukleme_detaylari (sebo_ref, belge_ref, satir_no, stok_ref, ambalaj_ref, palet_ref, adet, darali, dara, safi, paletfisi_ref)
    VALUES (70011, 700, 1, 5, 7, 1, 100, 1050, 50, 1000, 9700), (70111, 701, 1, 5, 7, 1, 100, 1050, 50, 1000, 9701)")->execute();
$r801 = $sayfa(['get' => ['ref' => '801']]);
ok('A4.2 iki yüklemeli fatura (801): iki araç bağlantısı belge no + plaka ile ve Partiler iki yüklemeden de gelir',
    str_contains($r801['govde'], 'Araç yüklemesi 7000 · 34 AAA 700')
    && str_contains($r801['govde'], 'Araç yüklemesi 7001 · 34 BBB 701')
    && str_contains($r801['govde'], 'PRT-700') && str_contains($r801['govde'], 'PRT-701')
    && str_contains($r801['govde'], '<th>Yükleme</th>')
    && str_contains($r801['govde'], 'data-im-geri="liste"'), (string)$r801['hata']);

// A4.4: Yazdırma sayfası (ihracat_maliyet_yazdir.php) — yetki, ?maliyet=1 sızıntısız, TASLAK, girişsiz engel
$yazdir = static fn(array $ek = []): array => cari_t_istek($ek + ['dosya' => 'ihracat_maliyet_yazdir.php']);
$rPrYetkisizMal = $yazdir(['admin' => false, 'perms' => $okur, 'get' => ['ref' => '803', 'maliyet' => '1']]);
ok('A4.4 yazdırma: maliyet yetkisi olmayan ?maliyet=1 yazsa bile maliyet dökümü ve K/Z görmez',
    $rPrYetkisizMal['kod'] === 200 && str_contains($rPrYetkisizMal['govde'], 'IF-803')
    && !str_contains($rPrYetkisizMal['govde'], 'id="im-pr-maliyet"')
    && !str_contains($rPrYetkisizMal['govde'], '49.400,00')
    && !str_contains($rPrYetkisizMal['govde'], '14.600,00')
    && !str_contains($rPrYetkisizMal['govde'], 'Fatura + maliyet dökümü'), (string)$rPrYetkisizMal['hata']);
$rPrFatura = $yazdir(['get' => ['ref' => '803']]);
$rPrMal = $yazdir(['get' => ['ref' => '803', 'maliyet' => '1']]);
$rPrTaslak = $yazdir(['get' => ['taslak' => (string)$tid]]);
ok('A4.4 yazdırma: Fatura modunda maliyet yok, ?maliyet=1 modunda maliyet + K/Z var, taslakta TASLAK damgası var, "eksik" kutusu yok',
    $rPrFatura['kod'] === 200 && !str_contains($rPrFatura['govde'], 'id="im-pr-maliyet"') && !str_contains($rPrFatura['govde'], 'im-eksik')
    && $rPrMal['kod'] === 200 && str_contains($rPrMal['govde'], 'id="im-pr-maliyet"') && str_contains($rPrMal['govde'], '49.400,00')
    && $rPrTaslak['kod'] === 200 && str_contains($rPrTaslak['govde'], '>TASLAK<'));
ok('A4.4 yazdırma: izinsiz kullanıcı 403 alır ve sayfa require_login() ile korunur',
    $yasak($yazdir(['admin' => false, 'perms' => ['records.read'], 'get' => ['ref' => '803']]))
    && str_contains((string)file_get_contents($ROOT . '/ihracat_maliyet_yazdir.php'), '$auth_user = require_login();'));

// A4.4 damgalar: iptal=1 (802) → İPTAL, silindi=1 (805) → SİLİNDİ, geçerli (803) → damga yok (iki çıktıda da)
$rPr802F = $yazdir(['get' => ['ref' => '802']]);
$rPr802M = $yazdir(['get' => ['ref' => '802', 'maliyet' => '1']]);
$db->prepare("INSERT OR REPLACE INTO sebo_ihracat_faturalari (sebo_ref, tarih, belge_no, cari_ref, dov_ref, dov_kodu, dov_kuru, tutar, maliyet_tutar, kdv_orani, kdv_tutari, safi, net, iptal, silindi, ozet_hash, tam_kimlik, ilk_gorulme, son_gorulme, degisme)
    VALUES (805, ?, 'IF-805', 90, 2, 'USD', 40, 1000, 5000, 0, 0, 1000, 1000, 0, 1, 'x', '', ?, ?, ?)")->execute([$bugun, $simdi, $simdi, $simdi]);
$rPr805F = $yazdir(['get' => ['ref' => '805']]);
$rPr805M = $yazdir(['get' => ['ref' => '805', 'maliyet' => '1']]);
ok('A4.4 yazdırma damgaları: iptal 802 iki çıktıda İPTAL, silinmiş 805 iki çıktıda SİLİNDİ, geçerli 803 damgasız',
    $rPr802F['kod'] === 200 && str_contains($rPr802F['govde'], '>İPTAL<') && !str_contains($rPr802F['govde'], '>SİLİNDİ<')
    && $rPr802M['kod'] === 200 && str_contains($rPr802M['govde'], '>İPTAL<') && !str_contains($rPr802M['govde'], '>SİLİNDİ<')
    && $rPr805F['kod'] === 200 && str_contains($rPr805F['govde'], '>SİLİNDİ<') && !str_contains($rPr805F['govde'], '>İPTAL<')
    && $rPr805M['kod'] === 200 && str_contains($rPr805M['govde'], '>SİLİNDİ<') && !str_contains($rPr805M['govde'], '>İPTAL<')
    && !str_contains($rPrFatura['govde'], '>İPTAL<') && !str_contains($rPrFatura['govde'], '>SİLİNDİ<') && !str_contains($rPrFatura['govde'], '>TASLAK<')
    && !str_contains($rPrMal['govde'], '>İPTAL<') && !str_contains($rPrMal['govde'], '>SİLİNDİ<') && !str_contains($rPrMal['govde'], '>TASLAK<'));

// A4.5: "SEBO" yazıları temizliği
$r803A45 = $sayfa(['get' => ['ref' => '803']]);
$rTasA45 = $sayfa(['get' => ['taslak' => (string)$tid]]);
$imKaynak = (string)file_get_contents($ROOT . '/ihracat_maliyet.php');
ok('A4.5 yazılar: "Toplamlar tutarlı", "Hesaplanan fiyat", "Kesilmiş fatura" görünür, eski SEBO ifadeleri kalktı',
    str_contains($imKaynak, 'Toplamlar tutarlı.')
    && !str_contains($imKaynak, 'SEBO toplam kuralları')
    && !str_contains($r803A45['govde'], 'SEBO toplam kuralları')
    && str_contains($rTasA45['govde'], 'Hesaplanan fiyat') && !str_contains($rTasA45['govde'], 'SEBO hesabı')
    && str_contains($rTasA45['govde'], 'Kesilmiş fatura') && !str_contains($rTasA45['govde'], 'SEBO\'daki fatura'));

echo "\n=== 6. Yönlendirme ===\n";
$r = cari_t_istek(['dosya' => 'sebo_ihracat_faturalari.php', 'get' => ['ref' => '800']]);
ok('eski SEBO İhracat Faturaları ?ref=800 → ihracat_maliyet.php?ref=800 (302)', $r['kod'] === 302 && in_array('Location: ihracat_maliyet.php?ref=800', $r['basliklar'], true), json_encode($r['basliklar']));
$r = cari_t_istek(['dosya' => 'sebo_fatura_hazirla.php', 'get' => ['sekme' => 'yuklemeler']]);
ok('eski Fatura Hazırlama ?sekme=yuklemeler → aynı sekme', in_array('Location: ihracat_maliyet.php?sekme=yuklemeler', $r['basliklar'], true), json_encode($r['basliklar']));

echo "\n=== 6b. Çoğalt: seçili faturanın bilgileri yeni faturaya ===\n";
$db->prepare("INSERT INTO sebo_sync_state (kapsam, son_ref, son_damga, ozet, guncelleme) VALUES ('maliyet', 1, ?, '{}', ?)")->execute([$simdi, $simdi]);
foreach ([765, 766] as $y) {
    $yk->execute([$y, $bugun, 'AY-' . $y, '06 TST ' . $y, null, 'h' . $y, $simdi, $simdi, $simdi]);
    $ykd->execute([$y * 10 + 1, $y, 1, 5, 200, 2100, 100, 2000]);
}
$f->execute([865, $bugun, 'IF-865', 1600, 14600, 0, $simdi, $simdi, $simdi]);
$fd->execute([8651, 865, 1, 5, 100, 1000, 1000, 1.3, 1300, null]);
$db->exec("UPDATE sebo_ihracat_faturalari SET gonderici = 'ÖRNEK GÖNDERİCİ', teslim_kodu = 'CPT', teslim_yeri = 'MOSKOVA', takip_no = 'TKP-865', fatura_no = 7865, avans = 50 WHERE sebo_ref = 865");
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => '765', 'fatura_ref' => '865']);
$cid = (int)$tek('SELECT id FROM sebo_fatura_taslaklari WHERE yukleme_ref = 765');
$ct = $cid > 0 ? sfh_taslak_getir($db, $cid) : null;
$ek = $cid > 0 ? sfh_ek_oku($db, $cid) : [];
ok('Çoğalt: yeni fatura açılır; miktar yüklemeden, fiyat seçili faturadan, toplam uyar', $ct !== null && ($r['flash']['type'] ?? '') === 'success' && str_contains((string)$r['flash']['msg'], 'çoğaltıldı')
    && in_array('Location: ihracat_maliyet.php?taslak=' . $cid, $r['basliklar'], true) && (int)$ct['taslak']['sebo_ref'] === 0
    && (float)$ct['satirlar'][0]['net'] === 2000.0 && (float)$ct['satirlar'][0]['fiyat'] === 1.3 && (float)$ct['satirlar'][0]['tutar'] === 2600.0 && (float)$ct['taslak']['tutar'] === 2600.0,
    json_encode([$r['flash'], $r['hata'], $ct['satirlar'][0] ?? null], JSON_UNESCAPED_UNICODE));
ok('Çoğalt: gönderici ve teslim bilgileri gelir; Fatura No, Takip No ve avans GELMEZ', ($ek['gonderici'] ?? '') === 'ÖRNEK GÖNDERİCİ' && $ek['teslim_kodu'] === 'CPT' && $ek['teslim_yeri'] === 'MOSKOVA'
    && $ek['fatura_no'] === null && $ek['takip_no'] === '' && $ek['avans'] === null, json_encode($ek, JSON_UNESCAPED_UNICODE));
$r = $uc(['islem' => 'olustur', 'yukleme_ref' => '766', 'fatura_ref' => '999']);
ok('Çoğalt: olmayan fatura reddedilir, yarım taslak kalmaz', ($r['flash']['type'] ?? '') === 'error' && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE yukleme_ref = 766') === 0);
ok('Çoğalt: SEBO faturasını görme yetkisi olmayan kullanamaz', $yasak($uc(['islem' => 'olustur', 'yukleme_ref' => '766', 'fatura_ref' => '865'], ['admin' => false, 'perms' => $tOkur]))
    && (int)$tek('SELECT COUNT(*) FROM sebo_fatura_taslaklari WHERE yukleme_ref = 766') === 0);

echo "\n=== 7. Statik ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
$h = (string)file_get_contents($ROOT . '/config/helpers.php');
ok('menü: Operasyon\'da Araç Yükleme Fişleri\'nin ardından "İhracat ve Maliyet"; 3B ikon var', str_contains($h, "\$ge('ihracat_maliyet.php', '🧾', 'İhracat ve Maliyet'")
    && str_contains($h, "if (\$slug === 'arac_yukleme_fisleri' && (muhasebe_sayfa_can('sebo_ihracat_faturalari') || muhasebe_sayfa_can('sebo_fatura_hazirla')))") && is_file($ROOT . '/assets/nav-icons/3d/ihracat_maliyet.png'));
ok('sayfa yalnız GET (POST / CSRF yok); tek yazma ucu kaydet ucu', !str_contains($kod('ihracat_maliyet.php'), '$_POST') && !str_contains($kod('ihracat_maliyet.php'), 'csrf_check')
    && !preg_match('~action="(?!sebo_fatura_hazirla_kaydet\.php)[^"]+"\s~', (string)preg_replace('~<form method="get"[^>]*>~', '', $kod('ihracat_maliyet.php'))));
preg_match_all('~\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?([a-z_]+)~i', $kod('config/ihracat_maliyet_core.php'), $yz);
ok('çekirdek yalnız taslak tablosuna yazar (ayna / SEBO / kuyruk YOK)', !array_diff(array_unique($yz[1]), ['sebo_fatura_taslaklari', 'sebo_fatura_taslak_satirlari']) && !str_contains($kod('config/ihracat_maliyet_core.php'), 'sebo_sync_jobs'), json_encode($yz[1]));
ok('Firebird adaptörü yüklenmez', !preg_match('~sebo_firebird|SeboPdoOkuyucu~', $kod('ihracat_maliyet.php') . $kod('config/ihracat_maliyet_core.php')));
ok('Satış Faturaları\'nda SEBO satırı kapalı (FSI_SATISTA_GOSTER = false)', defined('FSI_SATISTA_GOSTER') || str_contains((string)file_get_contents($ROOT . '/config/fatura_sebo_ihracat.php'), 'const FSI_SATISTA_GOSTER = false;'));

siparis_test_bitir();
