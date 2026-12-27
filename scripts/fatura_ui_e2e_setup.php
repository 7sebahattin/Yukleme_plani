<?php
// =========================================================
// scripts/fatura_ui_e2e_setup.php — scripts/fatura_ui_smoke.js / fatura_ui_render.php için KALICI dosya SQLite hazırlar (canlı DB'ye HİÇ dokunmaz).
//   php scripts/fatura_ui_e2e_setup.php <db-yolu> [ornek|bos|sema] [cok|ayna] [satis] [salt]   (cok: + Deneme Gıda için 40 sipariş — uzun kaynak listesi · ayna: + köprü aynasında 27 alış faturası; satis: aynı 27 fatura satış aynasında, satış aynasında olmayan ek alanlar yazılmaz; salt: kayıt tablosu yok)
//   ornek = şema + uydurma örnek veri (fatura_t_ornek_veri) + GERÇEK fatura_kaydet ile örnek belgeler:
//           sipariş (Domates 1.000 kg + Kasa 100) → irsaliye (Domates 400 kg) · satış (2 satır) · alış · İhracat USD
//   bos   = şema + örnek kart/cari, belge YOK · sema = tablo YOK (uyarı kartı senaryosu)
// Çıktı: "hazir <mod>" + JSON {siparis, irsaliye, satis, alis, ihracat, cari{…}, kart{…}}
// =========================================================
$yol = (string)($argv[1] ?? '');
if ($yol === '') { fwrite(STDERR, "Kullanım: php scripts/fatura_ui_e2e_setup.php <db-yolu> [ornek|bos|sema]\n"); exit(2); }
putenv('FATURA_E2E_DB=' . $yol);
require_once __DIR__ . '/_fatura_test_lib.php';
$mod = (string)($argv[2] ?? 'ornek');
$db = db();
$R = [];
if ($mod !== 'sema') {
    fatura_t_sema_kur($db);
    $O = fatura_t_ornek_veri($db);
    $K = $O['kart']; $C = $O['fatura_cari'] + $O['cari'];
    $R['kart'] = $K; $R['cari'] = $C;
    if ($mod === 'ornek') {
        $kaydet = static function (string $tur, array $sat, array $ek) use ($db): array {
            $r = fatura_kaydet($db, fatura_t_istek($tur, $sat, $ek), 1);
            if (empty($r['ok'])) throw new RuntimeException("örnek $tur: " . ($r['hata'] ?? '?') . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));
            return $r;
        };
        $dom = $K['Domates (Salkım)']; $kasa = $K["Kasa 6'lı Plastik"];
        $market = $C['Örnek Market A.Ş.'];
        $sp = $kaydet('siparis', [['kart_id' => $dom, 'miktar' => '1.000', 'birim_fiyat' => '12,50', 'kdv_orani' => '1'], ['kart_id' => $kasa, 'miktar' => '100', 'birim_fiyat' => '2,00', 'kdv_orani' => '20']],
            ['cari_id' => (string)$market, 'fatura_no' => 'MS-1001', 'termin_tarihi' => date('Y-m-d', strtotime('+7 days'))]);
        $R['siparis'] = $sp['id'];
        $ss = fatura_oku($db, (int)$sp['id'])['satirlar'];
        $ir = $kaydet('irsaliye', [['kart_id' => $dom, 'miktar' => '400', 'birim_fiyat' => '12,50', 'kdv_orani' => '1', 'kaynak_satir_id' => (string)$ss[0]['id']]],
            ['cari_id' => (string)$market, 'plaka' => '00 TST 001']);
        $R['irsaliye'] = $ir['id'];
        $st = $kaydet('satis', [['kart_id' => $dom, 'miktar' => '1.250', 'birim_fiyat' => '12,3456', 'iskonto' => '2,5', 'kdv_orani' => '1'], ['urun_adi' => 'Nakliye hizmeti', 'birim' => 'adet', 'miktar' => '3', 'birim_fiyat' => '0,3333', 'kdv_orani' => '20']],
            ['cari_id' => (string)$market, 'odeme_sekli' => '']);
        $R['satis'] = $st['id'];
        $al = $kaydet('alis', [['kart_id' => $dom, 'miktar' => '500', 'birim_fiyat' => '9,00', 'kdv_orani' => '1']], ['cari_id' => (string)$C['Örnek Tarım Ltd.'], 'fatura_no' => 'TED-2026-77', 'stok_etkisi' => '1']);
        $R['alis'] = $al['id'];
        $ist = fatura_t_tanim($db, 'istisna', '301 — KDV 11/1-a Mal ihracatı');
        $ih = $kaydet('satis_ihracat', [['kart_id' => $dom, 'miktar' => '2.000', 'birim_fiyat' => '1,15', 'kdv_orani' => '0']], ['cari_id' => (string)$C['Örnek İhracat Ltd.'], 'fatura_no' => 'IHR' . date('Y') . '000000001', 'para_birimi' => 'USD', 'kur' => '34,5678', 'istisna_id' => (string)$ist]);
        $R['ihracat'] = $ih['id'];
        if (in_array('ayna', array_slice($argv, 3), true)) {   // Alış Faturaları ikiz listesi (fatura_alis_liste_smoke.js): uydurma köprü aynası
            require_once $ROOT . '/config/fatura_sebo_alis.php';
            $GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
            sebo_kopru_migrate($db);
            $sf = in_array('satis', array_slice($argv, 3), true); $AY = $sf ? 'satis' : 'alis'; $ekVar = !$sf;   // v754
            if (in_array('salt', array_slice($argv, 3), true)) $db->exec("DROP TABLE fatura_{$AY}_kayitlari");   // v752 kurulumu yapılmamış durum: pencere salt okunur
            $ekle = static function (string $t, array $v) use ($db): void { $db->prepare("INSERT INTO $t (" . implode(',', array_keys($v)) . ') VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')')->execute(array_values($v)); };
            $kart = static fn(string $tur, int $ref, string $kod, string $ad) => $ekle('sebo_kartlar', ['tur' => $tur, 'sebo_anahtar' => (string)$ref, 'sebo_ref' => $ref, 'kod' => $kod, 'ad' => $ad]);
            foreach (['ÖRNEK AMBALAJ SANAYİ VE TİCARET LTD. ŞTİ.', 'DENEME PLASTİK A.Ş.', 'ÖRNEK TARIM ÜRÜNLERİ', 'KURGU NAKLİYAT', 'ÖRNEK KAĞIT VE KARTON'] as $i => $ad) $kart('cari', 50 + $i, '3205' . $i, $ad);
            foreach ([['AYVA', 'AYVA DÖKME', 'KG'], ['KASA30', 'PLASTİK KASA 30X50', 'ADET'], ['ETIKET', 'KOLİ ETİKETİ', 'ADET'], ['KAPYA', 'KAPYA BİBER', 'KG']] as $i => [$kod, $ad]) $kart('stok', 5 + $i, $kod, $ad);
            $kart('sube', 3, 'MRK', 'MERKEZ');
            $simdi = date('Y-m-d H:i:s');
            for ($i = 1; $i <= 27; $i++) {
                $iptal = $i === 4 ? 1 : 0; $iade = $i === 7 ? 1 : 0; $n = $iptal ? 0 : 1 + $i % 3; $brut = $isk = $kdv = 0.0;
                for ($j = 0; $j < $n; $j++) {
                    $m = 100 * ($i % 5 + 1) * ($j + 1); $f = 4.5 + $j + $i % 4; $o = $j === 0 ? 5 : 0; $k = $j === 1 ? 20 : 1;
                    $b = round($m * $f, 2); $is = round($b * $o / 100, 2); $kd = round(($b - $is) * $k / 100, 2); $brut += $b; $isk += $is; $kdv += $kd;
                    $ekle("sebo_{$AY}_fatura_detaylari", ['sebo_ref' => (700 + $i) * 10 + $j, 'belge_ref' => 700 + $i, 'satir_no' => $j + 1, 'stok_ref' => 5 + ($i + $j) % 4, 'birim_ref' => 1, 'birim_kodu' => ($i + $j) % 4 === 0 || ($i + $j) % 4 === 3 ? 'KG' : 'ADET',
                        'miktar' => $m, 'fiyat' => $f, 'burut_tutar' => $b, 'indirim_orani1' => $o, 'indirim_tutari1' => $is, 'kdv_orani' => $k, 'kdv_tutari' => $kd, 'net_tutar' => round($b - $is + $kd, 2)] + ($ekVar && $i % 2 ? ['kar_orani' => 5 + $j, 'kdv_tev_ref' => 0, 'a_kunye' => '100000000000000000' . $j, 's_kunye' => ''] : []));
                }
                $mat = round($brut - $isk, 2); $net = round($mat + $kdv, 2);
                $ekle("sebo_{$AY}_faturalari", ['sebo_ref' => 700 + $i, 'belge_no' => 4400 + $i, 'tarih' => date('Y-m-d', strtotime('-' . intdiv($i, 2) . ' days')), 'cari_ref' => 50 + $i % 5, 'fatura_tipi' => 1, 'irsaliye_no' => 'IRS-' . (900 + $i),
                    'burut_toplam' => $brut, 'indirim_toplami' => $isk, 'ara_toplam' => $mat, 'matrah_toplami' => $mat, 'kdv_toplami' => $kdv, 'net_toplam' => $net, 'fatura_toplami' => $net, 'belge_toplami' => $net, 'ilk_tahsilat' => $i % 6 === 0 ? 1000 : 0,
                    'vade' => date('Y-m-d', strtotime('+30 days')), 'sube_ref' => 3, 'aciklama' => $i % 2 ? 'ÖRNEK AÇIKLAMA ' . $i : '', 'iade' => $iade, 'iptal' => $iptal, 'silindi' => 0, 'son_gorulme' => $simdi, 'degisme' => $simdi]
                    + ($ekVar && $i % 2 ? ['cari_sube_ref' => 0, 'plasiyer_ref' => 2, 'mh_fis_ref' => 5000 + $i, 'hks_bildirim_turu' => 195, 'hks_isyeri_id' => 12345, 'hks_sifat' => 5, 'hks_ihracat' => 0, 'gonderim_sekli' => 0, 'teslim_kodu' => 'YOK', 'navlun' => 12500.5, 'sigorta' => 0,
                        'plaka' => '34 ABC 123 / 34 DEF 45', 'sofor' => 'ÖRNEK ŞOFÖR', 'sofor_tel' => '0500 000 00 00', 'sofor_not' => 'KAPI 2', 'nakliyatci' => 'KURGU NAKLİYAT', 'seri' => 'AB', 'cikis_yeri' => 'DENEME İLÇESİ', 'teslim_yeri' => 'MERKEZ DEPO', 'notlar' => "BİRİNCİ SATIR\nİKİNCİ SATIR"] : []));
            }
            // Bağlı ödemeler (v753): 703 bankadan 1.000 kısmen, 705 nakit tamamı; kalanlar ödenmemiş
            foreach ([[703, 2, 'ÖRNEK BANKASI TL', 1000.0], [705, 1, 'MERKEZ TL KASA', null]] as $i => [$ref, $kasa, $ad, $t]) {
                $t ??= (float)$db->query("SELECT net_toplam FROM sebo_{$AY}_faturalari WHERE sebo_ref = $ref")->fetchColumn();
                $ekle('sebo_kasa_hareketleri', ['sebo_ref' => 8000 + $i, 'belge_tipi' => 'KF', 'kasa_ref' => $kasa, 'kasa_adi' => $ad, 'hareket_tipi_adi' => $sf ? 'TAHSİLAT' : 'ÖDEME', $sf ? 'giren' : 'cikan' => $t]);
                $ekle('sebo_cari_hareketleri', ['sebo_ref' => 8100 + $i, 'belge_tipi' => 'KF', 'belge_ref' => 8000 + $i, $sf ? 'alacak' : 'borc' => $t, 'ilgi_bt' => $sf ? 'SF' : 'AF', 'ilgi_ref' => $ref]);
            }
        }
        if (in_array('cok', array_slice($argv, 3), true)) {   // uzun kaynak listesi (modal kaydırma testi): 40 sipariş
            $dg = $C['Deneme Gıda A.Ş.'];
            for ($i = 1; $i <= 40; $i++) $kaydet('siparis', [['kart_id' => $kasa, 'miktar' => (string)(10 + $i), 'birim_fiyat' => '2,00', 'kdv_orani' => '20']], ['cari_id' => (string)$dg, 'fatura_no' => 'DG-' . $i]);
        }
    }
}
$db->exec('CREATE TABLE IF NOT EXISTS kullanici_tercihleri (user_id INT NOT NULL, anahtar TEXT NOT NULL, deger TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (user_id, anahtar))');   // v756: sütun düzeni
echo "hazir $mod\n" . json_encode($R, JSON_UNESCAPED_UNICODE) . "\n";
