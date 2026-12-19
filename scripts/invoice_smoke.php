<?php
// =========================================================
// scripts/invoice_smoke.php — Invoice Hazırla (v647): config/invoice_core.php + invoice_kaydet.php + invoice_hazirla.php
//   php scripts/invoice_smoke.php      → çıkış kodu 0 = hepsi geçti
//   INVOICE_ORNEK_PDF=<yol>            → ayrıca gerçek bir GİB e-fatura PDF'ini uçtan uca okur (repoya konmaz)
// Geçici dosya SQLite + stub auth (scripts/_stok_test_lib.php; canlı DB'ye dokunmaz).
// Kapsam: HTML beyaz liste (XSS) · parseNum aynası · payload temizleme · toplam · tablo yokken fail-soft · migrate idempotent ·
// kaydet/güncelle/aynı no onayı/liste-arama/sil + audit · e-fatura ayrıştırma (anonim segment fikstürü, tek + çok satır) · eşleştirme ·
// yazma ucu (405, CSRF, Roller anahtarları create/edit/delete, e-fatura yükleme) · sayfa (kapı, salt okunur, büyük harf istisnası) · menü/Roller.
// =========================================================
require_once __DIR__ . '/_stok_test_lib.php';
require_once dirname(__DIR__) . '/config/invoice_core.php';
$db = db();
$IS_ADMIN = true; $UID = 1;
function say(string $t, string $w = '1=1', array $p = []): int { return siparis_test_say(db(), $t, $w, $p); }
function audit_say(string $eylem): int { return say('audit_log', "module = 'invoice' AND action = ?", [$eylem]); }
function inv_post(array $post, array $ek = []): array
{
    return stok_t_istek(['dosya' => 'invoice_kaydet.php', 'post' => $post + ['csrf' => 'test-csrf-belirteci'], 'server' => ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'fetch']] + $ek);
}
function inv_payload(array $f = [], array $rows = null, array $ek = []): array
{
    $rows ??= [['no' => '1', 'pallets' => '26', 'boxes' => '4.160', 'packing' => 'PLASTIC<br>CASE', 'desc' => 'FRESH POMEGRANATE', 'gross' => '24.500 KG', 'net' => '22.500 KG', 'price' => '$0,44', 'total' => '$9.900,00']];
    return $ek + ['fields' => $f + ['invoiceNumber' => 'IHR2026000000001', 'invoiceDate' => '12.12.2026', 'exporterName' => 'Örnek Tarım A.Ş', 'buyerName' => 'Örnek Fresh Trading Co.',
        'containerNo' => 'abcu1234567', 'grandTotal' => '$9.900,00', 'buyerEmail' => 'alici@example.com'], 'rows' => $rows,
        'logoVisible' => true, 'footerVisible' => true, 'autoCalcEnabled' => true, 'partiNo' => '61-75'];
}
$FIKSTUR = json_decode((string)file_get_contents(__DIR__ . '/fixtures/invoice_efatura_segmentler.json'), true);

echo "=== 1. HTML beyaz liste / düz metin / sayı ===\n";
$x = invoice_html_temizle('A<script>alert(1)</script><img src=x onerror=alert(2)><b onclick="x()">B</b><br><span style="font-size: 11.3px; background:url(javascript:alert(3))">C</span>');
ok('script/img atılır, onclick düşer, br ve font-size kalır, url() stili düşer', $x === 'A<b>B</b><br><span style="font-size: 11.3px;">C</span>', $x);
ok('izinsiz etiket açılır (yalnız metin): <a href> → metin', invoice_html_temizle('<a href="javascript:x">Link</a> &amp; <i>i</i>') === 'Link &amp; <i>i</i>');
ok('düz metin hızlı yol (etiketsiz) aynen', invoice_html_temizle('FRESH POMEGRANATE') === 'FRESH POMEGRANATE');
ok('style ifadesi / javascript reddi', !str_contains(invoice_html_temizle('<span style="font-size:expression(alert(1))">x</span>'), 'expression'));
ok('yorum atılır', invoice_html_temizle('a<!-- gizli -->b') === 'ab');
ok('uzun alan sınırlanır', mb_strlen(invoice_html_temizle(str_repeat('<b>x</b>', 3000))) <= INVOICE_MAX_ALAN);
ok('duz_metin: br/nbsp/varlık çözülür', invoice_duz_metin('PLASTIC<br>CASE&nbsp;&amp; Co') === 'PLASTIC CASE & Co');
foreach ([['24.500 KG', 24500.0], ['$0,44', 0.44], ['$9.900,00', 9900.0], ['1,5', 1.5], ['1.5', 1.5], ['4.160', 4160.0], ['abc', null], ['0 KG', 0.0]] as [$g, $b]) {
    ok("invoice_sayi_coz('$g') = " . var_export($b, true) . ' (JS parseNum aynası)', invoice_sayi_coz($g) === $b, var_export(invoice_sayi_coz($g), true));
}
ok('tarih: 12.12.2026 → 2026-12-12; geçersiz → null', invoice_tarih_coz('12.12.2026') === '2026-12-12' && invoice_tarih_coz('31.02.2026') === null && invoice_tarih_coz('') === null);
ok('TR sayı/biçim: 22.500 → 22500, 0,4400 → 0,44, 24500 → 24.500', invoice_tr_sayi('22.500') === 22500.0 && invoice_fiyat_bicim(0.44) === '0,44' && invoice_fiyat_bicim(0.4425) === '0,4425' && invoice_tr_miktar(24500) === '24.500');

echo "\n=== 2. Payload temizleme / özet / toplam ===\n";
$p = invoice_payload_temizle(inv_payload(['kotu' => 'x', 'notes' => '<script>x</script>Not'], null, ['autoCalcEnabled' => 'false', 'firma' => 'agronatural']));
ok('bilinmeyen alan atılır, notes temizlenir, bayrak bool olur', !isset($p['fields']['kotu']) && $p['fields']['notes'] === 'Not' && $p['autoCalcEnabled'] === false && $p['firma'] === 'agronatural' && !isset($p['stampVisible']));
ok('partiNo büyük harf düz metin', invoice_payload_temizle(['partiNo' => '<b>61-75 parti</b>'])['partiNo'] === '61-75 PARTİ');
ok('satır sınırı 40', count(invoice_payload_temizle(['rows' => array_fill(0, 60, ['no' => '1'])])['rows']) === INVOICE_MAX_SATIR);
$oz = invoice_ozet($p);
ok('özet: alıcı/ihracatçı Türkçe büyük, konteyner ASCII büyük, tarih ISO, toplam 9900, USD', $oz['buyer_name'] === 'ÖRNEK FRESH TRADİNG CO.' && $oz['exporter_name'] === 'ÖRNEK TARIM A.Ş'
    && $oz['container_no'] === 'ABCU1234567' && $oz['invoice_date'] === '2026-12-12' && $oz['grand_total'] === 9900.0 && $oz['currency'] === 'USD', json_encode($oz, JSON_UNESCAPED_UNICODE));
$iki = inv_payload([], [['net' => '1.000 KG', 'price' => '$0,50', 'total' => ''], ['net' => '', 'price' => '', 'total' => '$250,00']]);
ok('Oto Hesap açık: net×fiyat + elle toplam = 750', invoice_toplam_hesapla(invoice_payload_temizle($iki)) === 750.0);
ok('Oto Hesap kapalı: GRAND TOTAL alanı (1.234,56)', invoice_toplam_hesapla(invoice_payload_temizle(inv_payload(['grandTotal' => '$1.234,56'], null, ['autoCalcEnabled' => false]))) === 1234.56);
ok('para birimi € → EUR', invoice_para_birimi(invoice_payload_temizle(inv_payload(['grandTotal' => '€10,00']))) === 'EUR');

echo "\n=== 3. Tablo yokken (fail-soft) ===\n";
ok('invoice_hazir() = false', !invoice_hazir($db));
$g = stok_t_istek(['dosya' => 'invoice_hazirla.php']);
ok('sayfa tablo yokken 200 + kurulum notu + migrate bağlantısı (yönetici)', $g['hata'] === null && $g['kod'] === 200 && str_contains($g['govde'], 'henüz kurulmadı') && str_contains($g['govde'], 'migrate.php#invoice'), (string)$g['hata']);
$p0 = inv_post(['islem' => 'kaydet', 'payload' => json_encode(inv_payload())]);
ok('yazma ucu tablo yokken 503 JSON', $p0['kod'] === 503 && str_contains($p0['govde'], 'kurulmamış'), $p0['kod'] . ' ' . $p0['govde']);

echo "\n=== 4. Migrate ===\n";
$GLOBALS['_invoice_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void {
    [$c, $ix] = siparis_ddl_sqlite($ddl);
    $p->exec($c);
    foreach ($ix as $x) $p->exec($x);
};
ok('1 tablo, CREATE TABLE IF NOT EXISTS, ALTER/FK/INSERT yok', count(invoice_tablolar()) === 1 && !array_filter(invoice_tablolar(), fn($d) => !str_starts_with($d, 'CREATE TABLE IF NOT EXISTS') || preg_match('/FOREIGN KEY|ALTER TABLE|INSERT/i', $d)));
$rap = invoice_migrate($db);
ok('migrate: invoices oluşturuldu', count($rap) === 1 && $rap[0]['durum'] === 'olusturuldu', json_encode($rap, JSON_UNESCAPED_UNICODE));
ok('ikinci migrate idempotent', invoice_migrate($db)[0]['durum'] === 'var' && invoice_hazir($db) && say('invoices') === 0);
$mig = (string)file_get_contents(dirname(__DIR__) . '/migrate.php');
ok('migrate.php: invoice kartı + CSRF + invoice_migrate + audit', str_contains($mig, "mg_kart_ac('invoice')") && str_contains($mig, "=== 'invoice')") && str_contains($mig, 'invoice_migrate($pdo)') && str_contains($mig, "audit_log_event('migrate', 'invoice'"));

echo "\n=== 5. Çekirdek kaydet / güncelle / liste / sil ===\n";
$k = invoice_kaydet($db, inv_payload(), 1);
$id1 = (int)($k['id'] ?? 0);
ok('kaydet: ok + id + audit create', $k['ok'] && $id1 > 0 && audit_say('create') === 1, json_encode($k, JSON_UNESCAPED_UNICODE));
$r = invoice_getir($db, $id1);
ok('getir: özet sütunları + payload (satır, partiNo) geri gelir', $r && $r['invoice_number'] === 'IHR2026000000001' && $r['invoice_date'] === '2026-12-12' && $r['parti_no'] === '61-75'
    && (float)$r['grand_total'] === 9900.0 && $r['payload']['rows'][0]['packing'] === 'PLASTIC<br>CASE' && $r['payload']['fields']['buyerEmail'] === 'alici@example.com' && (int)$r['created_by'] === 1);
$d = invoice_kaydet($db, inv_payload(['buyerName' => 'Başka Alıcı']), 1);
ok('aynı fatura no (onaysız) → yazmaz, ayni_no döner', !$d['ok'] && ($d['ayni_no'] ?? 0) === $id1 && say('invoices') === 1);
$d2 = invoice_kaydet($db, inv_payload(['buyerName' => 'Başka Alıcı']), 1, 0, true);
$id2 = (int)$d2['id'];
ok('aynı no + onay → ikinci kayıt', $d2['ok'] && $id2 > $id1 && say('invoices') === 2);
$u = invoice_kaydet($db, inv_payload(['invoiceNumber' => 'IHR2026000000002', 'containerNo' => 'XYZU7654321']), 2, $id2);
ok('güncelle: aynı id, özet değişir, updated_by, audit update', $u['ok'] && (int)$u['id'] === $id2 && invoice_getir($db, $id2)['container_no'] === 'XYZU7654321'
    && (int)invoice_getir($db, $id2)['updated_by'] === 2 && audit_say('update') === 1);
$etk = invoice_kaydet($db, inv_payload(['invoiceNumber' => 'IHR2026000000777', 'containerLabel' => 'SİPARİŞ <b>NO</b><script>x</script>']), 1);
$ep = invoice_getir($db, (int)$etk['id'])['payload']['fields'] ?? [];
ok('containerLabel etiketi beyaz listeden geçip kaydedilir (script atılır, <b> kalır)', $etk['ok'] && ($ep['containerLabel'] ?? '') !== '' && str_contains($ep['containerLabel'], 'SİPARİŞ') && !str_contains($ep['containerLabel'], 'script'), $ep['containerLabel'] ?? '');
$db->exec('DELETE FROM invoices WHERE id = ' . (int)$etk['id']);
ok('olmayan id güncelle → hata', !invoice_kaydet($db, inv_payload(['invoiceNumber' => 'X1']), 1, 9999)['ok']);
ok('satırsız kayıt reddedilir', !invoice_kaydet($db, ['fields' => ['invoiceNumber' => 'Z']], 1)['ok']);
$kopya = invoice_kaydet($db, inv_payload(['invoiceNumber' => '']), 1, 0, false, $id1);
$ak = $db->query("SELECT new_values FROM audit_log WHERE module='invoice' AND action='create' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('çoğalt (kaynak_id) → audit kopya_kaynak; numarasız kayıt aynı-no kontrolüne takılmaz', $kopya['ok'] && str_contains((string)$ak, '"kopya_kaynak":' . $id1));
$l = invoice_liste($db, '');
ok('liste: 3 kayıt, kaydeden adı', count($l['satirlar']) === 3 && !$l['fazla'] && ($l['satirlar'][0]['kaydeden'] ?? '') !== '');
ok('arama: konteyner (küçük harf) / alıcı (Türkçe küçük harf) / parti / yok', count(invoice_liste($db, 'xyzu')['satirlar']) === 1 && count(invoice_liste($db, 'örnek fresh')['satirlar']) === 3
    && count(invoice_liste($db, '61-75')['satirlar']) === 3 && count(invoice_liste($db, 'yokboyle')['satirlar']) === 0);
ok('arama LIKE joker kaçışı (%)', count(invoice_liste($db, '%')['satirlar']) === 0);
$s = invoice_sil($db, (int)$kopya['id'], 1);
$as = $db->query("SELECT old_values FROM audit_log WHERE module='invoice' AND action='delete' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('sil: kalıcı + audit delete (içerik geri kurulabilir)', $s['ok'] && say('invoices') === 2 && str_contains((string)$as, 'payload_json'));
ok('olmayan kaydı sil → hata', !invoice_sil($db, 9999, 1)['ok']);

echo "\n=== 6. E-fatura ayrıştırma (anonim GİB segment fikstürü) ===\n";
$c = invoice_efatura_coz($FIKSTUR);
$A = $c['alanlar'];
ok('ok + fatura no + tarih + hasat yılı', $c['ok'] && $A['invoiceNumber'] === 'IHR2026000000001' && $A['invoiceDate'] === '12.12.2026' && $A['harvest'] === '2026');
ok('alıcı adı + adres satırları (boş Bina/Kapı kalıbı atlanır)', $A['buyerName'] === 'ORNEK FRESH TRADING CO' && $c['adres_satirlari'][0] === 'CENTRAL FRUIT MARKET NO:10-12'
    && !preg_grep('/Bina|Kap/i', $c['adres_satirlari']) && end($c['adres_satirlari']) === 'SUUDI ARABISTAN', json_encode($c['adres_satirlari'], JSON_UNESCAPED_UNICODE));
ok('teslim FOB ANTALYA · HS 8109075 (GTİP 081090750011) · IBAN USD 4lü grup · swift (XXX’siz) · toplam $9.900,00', $A['deliveryTerms'] === 'FOB ANTALYA' && $A['hsCode'] === '8109075'
    && $A['ibanUsd'] === 'TR12 0006 4000 0011 2233 4455 66' && $A['swiftCode'] === 'ISBKTRIS' && $A['grandTotal'] === '$9.900,00');
ok('parti no 61-75 · para USD · ihracatçı ünvanı', $c['parti_no'] === '61-75' && $c['para'] === 'USD' && $c['ihracatci'] === 'ÖRNEK TARIM SANAYİ VE TİCARET ANONİM ŞİRKETİ');
$beklenen = ['no' => '1', 'pallets' => '26', 'boxes' => '4.160', 'packing' => 'PLASTIC<br>CASE', 'desc' => 'FRESH POMEGRANATE', 'gross' => '24.500 KG', 'net' => '22.500 KG', 'price' => '$0,44', 'total' => '$9.900,00'];
ok('kalem: şablon JSON’uyla birebir (palet 26, koli 4.160, PLASTIC CASE, FRESH POMEGRANATE, 24.500/22.500 KG, $0,44, $9.900,00)', count($c['satirlar']) === 1 && $c['satirlar'][0] === $beklenen, json_encode($c['satirlar'], JSON_UNESCAPED_UNICODE));
ok('uyarı yok', $c['uyarilar'] === []);
// Çok satırlı e-fatura: kalem bölgesi 60 birim aşağı kopyalanır (2. kalem), toplamlar aşağı kayar
$cok = [1 => []];
foreach ($FIKSTUR[1] as $sg) {
    if ($sg['y'] >= 565 && $sg['y'] <= 620) {
        $cok[1][] = $sg;
        $t = strtr($sg['text'], ['22.500' => '10.000', '0,4400' => '0,5000', '9.900,00' => '5.000,00', '(FRESH' => '(FRESH', 'POMEGRANATE)' => 'LEMON)', 'TAZE NAR' => 'LİMON', '24500 KG' => '11000 KG', '4160' => '1000', '26' => '12']);
        if ($sg['text'] === '1') $t = '2';
        $cok[1][] = ['x' => $sg['x'], 'y' => $sg['y'] + 60, 'size' => $sg['size'], 'text' => $t];
    } elseif ($sg['y'] > 620) {
        $cok[1][] = ['y' => $sg['y'] + 60] + $sg;
    } else {
        $cok[1][] = $sg;
    }
}
$c2 = invoice_efatura_coz($cok);
ok('çok satır: 2 kalem ayrı okunur (NAR / LİMON)', count($c2['satirlar']) === 2 && $c2['satirlar'][0]['desc'] === 'FRESH POMEGRANATE' && $c2['satirlar'][1]['desc'] === 'FRESH LEMON'
    && $c2['satirlar'][1]['net'] === '10.000 KG' && $c2['satirlar'][1]['price'] === '$0,50' && $c2['satirlar'][1]['total'] === '$5.000,00' && $c2['satirlar'][1]['pallets'] === '12' && $c2['satirlar'][1]['no'] === '2',
    json_encode($c2['satirlar'], JSON_UNESCAPED_UNICODE));
// Ters y yönü (standart PDF: y yukarı artar) → aynı sonuç
$ters = [1 => array_map(fn($sg) => ['y' => 1000 - $sg['y']] + $sg, $FIKSTUR[1])];
ok('y ekseni ters PDF de aynı sonucu verir', invoice_efatura_coz($ters)['satirlar'] === $c['satirlar']);
ok('boş PDF → hata (taranmış)', !invoice_efatura_coz([1 => []])['ok']);
ok('e-fatura olmayan metin → hata', !invoice_efatura_coz([1 => [['x' => 10, 'y' => 10, 'size' => 10, 'text' => 'Merhaba dünya']]])['ok']);
$ornek = (string)getenv('INVOICE_ORNEK_PDF');
if ($ornek !== '' && is_file($ornek)) {
    $cr = invoice_efatura_oku($ornek);
    ok('gerçek PDF (INVOICE_ORNEK_PDF): fatura no + en az 1 kalem', $cr['ok'] && ($cr['alanlar']['invoiceNumber'] ?? '') !== '' && count($cr['satirlar']) >= 1, json_encode($cr, JSON_UNESCAPED_UNICODE));
}
ok('PDF olmayan dosya → okunaklı hata', ($bo = invoice_efatura_oku(__FILE__))['ok'] === false && $bo['hata'] === 'Dosya PDF değil.');

echo "\n=== 7. Eşleştirme ===\n";
$es = invoice_efatura_eslestir($db, $c);
ok('aynı fatura no kayıtlı → mevcut (#' . $id1 . ') + payload', ($es['mevcut']['id'] ?? 0) === $id1 && isset($es['mevcut']['payload']['rows']));
ok('alıcı benzer ("ORNEK FRESH TRADING CO" ~ "ÖRNEK FRESH TRADİNG CO.") → şablon = o alıcının SON faturası (#' . $id2 . ')', ($es['sablon']['neden'] ?? '') === 'alici' && ($es['sablon']['id'] ?? 0) === $id2, json_encode($es['sablon'] ?? null));
$c3 = $c; $c3['alanlar']['invoiceNumber'] = 'IHR2099000000009'; $c3['alanlar']['buyerName'] = 'TAMAMEN FARKLI ALICI LTD';
$es3 = invoice_efatura_eslestir($db, $c3);
ok('farklı no + farklı alıcı → mevcut yok; şablon yoksa ihracatçıya düşmez (kayıtlı ihracatçı farklı)', $es3['mevcut'] === null && $es3['sablon'] === null);
$c4 = $c3; $c4['ihracatci'] = 'ÖRNEK TARIM A.Ş';
ok('alıcı yok ama ihracatçı eşleşir → şablon (neden ihracatci)', (invoice_efatura_eslestir($db, $c4)['sablon']['neden'] ?? '') === 'ihracatci');

echo "\n=== 8. Yazma ucu (invoice_kaydet.php) ===\n";
$g = stok_t_istek(['dosya' => 'invoice_kaydet.php']);
ok('GET → 405', $g['kod'] === 405);
$cs = stok_t_istek(['dosya' => 'invoice_kaydet.php', 'post' => ['islem' => 'kaydet', 'csrf' => 'yanlis'], 'server' => ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'fetch']]);
ok('CSRF yanlış → 403, yazmaz', $cs['kod'] === 403 && say('invoices') === 2, $cs['kod'] . ' ' . substr($cs['govde'], 0, 200));
$k8 = inv_post(['islem' => 'kaydet', 'payload' => json_encode(inv_payload(['invoiceNumber' => 'IHR2026000000777']))]);
$j8 = json_decode($k8['govde'], true);
ok('yönetici kaydet → 200 JSON ok + id', $k8['kod'] === 200 && ($j8['ok'] ?? false) && (int)$j8['id'] > 0, $k8['govde']);
$k9 = inv_post(['islem' => 'kaydet', 'payload' => json_encode(inv_payload(['invoiceNumber' => 'IHR2026000000777']))]);
ok('aynı no → 409 + ayni_no', $k9['kod'] === 409 && (json_decode($k9['govde'], true)['ayni_no'] ?? 0) === (int)$j8['id']);
ok('bozuk payload → 422', inv_post(['islem' => 'kaydet', 'payload' => '{bozuk'])['kod'] === 422);
ok('bilinmeyen işlem → 400', inv_post(['islem' => 'yok'])['kod'] === 400);
$OKU = ['muhasebe.invoice_hazirla.read'];
ok('yalnız Gör yetkili rol: kaydet 403', inv_post(['islem' => 'kaydet', 'payload' => json_encode(inv_payload(['invoiceNumber' => 'R1']))], ['admin' => false, 'perms' => $OKU])['kod'] === 403);
ok('ilgisiz izinli rol (fatura modülü + users.admin): kaydet 403', inv_post(['islem' => 'kaydet', 'payload' => json_encode(inv_payload(['invoiceNumber' => 'R2']))],
    ['admin' => false, 'perms' => ['muhasebe.satis_faturalari.read', 'muhasebe.fatura.create', 'muhasebe.fatura.edit', 'muhasebe.fatura.delete', 'users.admin']])['kod'] === 403);
$EKLE = [...$OKU, 'muhasebe.invoice_hazirla.create'];
$kr = inv_post(['islem' => 'kaydet', 'payload' => json_encode(inv_payload(['invoiceNumber' => 'R3']))], ['admin' => false, 'perms' => $EKLE]);
$rid = (int)(json_decode($kr['govde'], true)['id'] ?? 0);
ok('Gör + Ekle: yeni kayıt 200', $kr['kod'] === 200 && $rid > 0, $kr['govde']);
ok('Gör + Ekle: güncelleme (id>0) 403 (Düzenle yok)', inv_post(['islem' => 'kaydet', 'id' => (string)$rid, 'payload' => json_encode(inv_payload(['invoiceNumber' => 'R3']))], ['admin' => false, 'perms' => $EKLE])['kod'] === 403);
ok('Gör + Düzenle: güncelleme 200', inv_post(['islem' => 'kaydet', 'id' => (string)$rid, 'payload' => json_encode(inv_payload(['invoiceNumber' => 'R3', 'containerNo' => 'NEWU0000001']))], ['admin' => false, 'perms' => [...$OKU, 'muhasebe.invoice_hazirla.edit']])['kod'] === 200
    && invoice_getir($db, $rid)['container_no'] === 'NEWU0000001');
ok('Gör + Ekle: sil 403', inv_post(['islem' => 'sil', 'id' => (string)$rid], ['admin' => false, 'perms' => $EKLE])['kod'] === 403 && invoice_getir($db, $rid) !== null);
ok('Gör + Sil: sil 200 (kalıcı)', inv_post(['islem' => 'sil', 'id' => (string)$rid], ['admin' => false, 'perms' => [...$OKU, 'muhasebe.invoice_hazirla.delete']])['kod'] === 200 && invoice_getir($db, $rid) === null);
ok('Sil yetkisi var ama Gör yok → 403', inv_post(['islem' => 'sil', 'id' => (string)$id2], ['admin' => false, 'perms' => ['muhasebe.invoice_hazirla.delete']])['kod'] === 403);
ok('efatura_oku: dosyasız → 422', inv_post(['islem' => 'efatura_oku'])['kod'] === 422);
ok('efatura_oku: yalnız Gör → 403', inv_post(['islem' => 'efatura_oku'], ['admin' => false, 'perms' => $OKU])['kod'] === 403);
// Gerçek yükleme yolu: sentetik PDF ($_FILES, scripts/_invoice_istek.php) — dosya okunur, eşleştirilir ve geçici kopya SİLİNİR (diske kaydedilmez).
require_once __DIR__ . '/_invoice_ornek_pdf.php';
function inv_yukle(string $kaynak, array $ek = []): array
{
    global $STOK_T_DB, $ROOT;
    $tmp = tempnam(sys_get_temp_dir(), 'invup');
    copy($kaynak, $tmp);
    $spec = ['dosya' => 'invoice_kaydet.php', 'post' => ['islem' => 'efatura_oku', 'csrf' => 'test-csrf-belirteci'], 'server' => ['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'fetch'],
        'files' => ['pdf' => ['name' => 'ornek.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]],
        'get' => [], 'admin' => true, 'perms' => [], 'uid' => 1];
    $spec = $ek + $spec;
    $spec['db'] = $STOK_T_DB;
    $cikti = (string)shell_exec('STOK_T_SPEC=' . escapeshellarg(base64_encode((string)json_encode($spec, JSON_UNESCAPED_UNICODE))) . ' php ' . escapeshellarg($ROOT . '/scripts/_invoice_istek.php') . ' 2>&1');
    $p = strrpos($cikti, "\n@@STOK@@");
    $r = $p === false ? ['govde' => $cikti, 'kod' => 0, 'hata' => 'çözülemedi'] : (json_decode(substr($cikti, $p + 9), true) ?: ['govde' => $cikti, 'kod' => 0]);
    clearstatcache(true, $tmp);                 // filesize() durum önbelleği is_file'ı yanıltmasın
    $r['tmp_kaldi'] = is_file($tmp);
    @unlink($tmp);
    return $r;
}
$ornekPdf = invoice_t_ornek_pdf(sys_get_temp_dir() . '/inv_ornek_' . getmypid() . '.pdf');
$au0 = audit_say('efatura_oku');
$up = inv_yukle($ornekPdf);
$uj = json_decode((string)$up['govde'], true) ?: [];
ok('efatura_oku (sentetik PDF yüklemesi): 200 + alanlar + 1 kalem', $up['kod'] === 200 && ($uj['ok'] ?? false) && ($uj['sonuc']['alanlar']['invoiceNumber'] ?? '') === 'IHR2026000000001'
    && count($uj['sonuc']['satirlar'] ?? []) === 1 && ($uj['sonuc']['satirlar'][0]['net'] ?? '') === '22.500 KG' && ($uj['sonuc']['parti_no'] ?? '') === '61-75', substr((string)$up['govde'], 0, 400));
ok('efatura_oku: mevcut (aynı no) + şablon eşleştirmesi yanıtta', ($uj['eslesme']['mevcut']['id'] ?? 0) === $id1, json_encode($uj['eslesme'] ?? null, JSON_UNESCAPED_UNICODE));
ok('efatura_oku: yüklenen geçici dosya SİLİNDİ (diske kaydedilmez)', $up['tmp_kaldi'] === false);
ok('efatura_oku: audit kaydı (değer değil özet)', audit_say('efatura_oku') === $au0 + 1);
ok('efatura_oku: yalnız Ekle yetkili rol 200', inv_yukle($ornekPdf, ['admin' => false, 'perms' => [...$OKU, 'muhasebe.invoice_hazirla.create']])['kod'] === 200);
$sahte = sys_get_temp_dir() . '/inv_sahte_' . getmypid() . '.pdf';
file_put_contents($sahte, "<html>pdf değil</html>");
ok('efatura_oku: PDF olmayan yükleme → 422', inv_yukle($sahte)['kod'] === 422);
@unlink($sahte); @unlink($ornekPdf);

echo "\n=== 9. Sayfa (invoice_hazirla.php) ===\n";
$L = stok_t_istek(['dosya' => 'invoice_hazirla.php']);
ok('liste (yönetici): 200, tablo + Yeni + E-Faturadan + Sil düğmeleri, kayıtlar', $L['hata'] === null && $L['kod'] === 200 && str_contains($L['govde'], 'id="invListe"') && str_contains($L['govde'], '?yeni=1')
    && str_contains($L['govde'], 'data-inv-ef-dosya') && str_contains($L['govde'], 'data-inv-sil=') && str_contains($L['govde'], 'IHR2026000000777'), (string)$L['hata']);
ok('liste arama ?ara=', str_contains(stok_t_istek(['dosya' => 'invoice_hazirla.php', 'get' => ['ara' => '777']])['govde'], 'IHR2026000000777')
    && !str_contains(stok_t_istek(['dosya' => 'invoice_hazirla.php', 'get' => ['ara' => 'yokboyle']])['govde'], 'IHR2026000000777'));
$E = stok_t_istek(['dosya' => 'invoice_hazirla.php', 'get' => ['id' => (string)$id1]]);
ok('editör: A4 sayfa + büyük harf istisnası + yerel görseller (base64 yok) + başlangıç JSON (payload)', $E['kod'] === 200 && str_contains($E['govde'], 'id="invoicePage" data-buyuk-harf="hayir"')
    && str_contains($E['govde'], 'assets/invoice/logo_agronatural.png') && str_contains($E['govde'], 'assets/invoice/amblem.png')
    && !str_contains($E['govde'], 'base64,') && str_contains($E['govde'], 'id="invBaslangic"') && str_contains($E['govde'], 'IHR2026000000001') && str_contains($E['govde'], 'assets/invoice.js'));
ok('editör: araç çubuğu kontrolleri (Kaydet, Yeni, PDF, Satır, Logo, Alt Bilgi, Firma, Oto Hesap, JSON, E-Fatura, Sil)', count(array_filter(['btnKaydet', 'btnYeni', 'btnYazdir', 'btnSatirEkle', 'btnLogo', 'btnFooter', 'invFirma', 'btnAutoCalc', 'btnJsonKaydet', 'jsonImportInput', 'invEfDosya', 'btnSil'], fn($b) => str_contains($E['govde'], 'id="' . $b . '"'))) === 12);
ok('başlangıç JSON </script> kaçışlı (payload içindeki etiketler)', !preg_match('#id="invBaslangic">[^<]*</(?!script)#', $E['govde']));
$Y = stok_t_istek(['dosya' => 'invoice_hazirla.php', 'get' => ['id' => (string)$id1], 'admin' => false, 'perms' => $OKU]);
ok('yalnız Gör: editör açılır ama Kaydet/Sil/E-Fatura yok, "Salt okunur"', $Y['kod'] === 200 && !str_contains($Y['govde'], 'id="btnKaydet"') && !str_contains($Y['govde'], 'id="btnSil"')
    && !str_contains($Y['govde'], 'id="invEfDosya"') && str_contains($Y['govde'], 'Salt okunur'));
$YL = stok_t_istek(['dosya' => 'invoice_hazirla.php', 'admin' => false, 'perms' => $OKU]);
ok('yalnız Gör: listede Çoğalt/Sil/Yeni yok', !str_contains($YL['govde'], '?kopya=') && !str_contains($YL['govde'], 'data-inv-sil=') && !str_contains($YL['govde'], '?yeni=1'));
$X = stok_t_istek(['dosya' => 'invoice_hazirla.php', 'admin' => false, 'perms' => ['muhasebe.satis_faturalari.read', 'muhasebe.fatura.create', 'users.admin']]);
ok('ilgisiz izinli rol: sayfa 403', $X['hata'] !== null && str_contains((string)$X['hata'], 'forbidden'), (string)$X['hata']);
$N = stok_t_istek(['dosya' => 'invoice_hazirla.php', 'get' => ['id' => '99999']]);
ok('olmayan kayıt: hata kartı + liste', str_contains($N['govde'], 'Fatura bulunamadı') && str_contains($N['govde'], 'id="invListe"'));
$K = stok_t_istek(['dosya' => 'invoice_hazirla.php', 'get' => ['kopya' => (string)$id1]]);
ok('çoğalt: editör, kayıt id 0 + kopya kaynağı', str_contains($K['govde'], '"id":0') && str_contains($K['govde'], '"kopya":' . $id1));
ok('sayfa yalnız GET ($_POST yok)', !str_contains((string)file_get_contents(dirname(__DIR__) . '/invoice_hazirla.php'), '$_POST'));

echo "\n=== 10. Menü / Roller / statik ===\n";
$gr = nav_muhasebe_gruplari();
ok('Fatura grubunda "Invoice Hazırla" (Fatura Tanımları’ndan önce)', isset($gr['fatura'][2]['invoice_hazirla.php']) && array_search('invoice_hazirla.php', array_keys($gr['fatura'][2]), true) < array_search('fatura_tanimlari.php', array_keys($gr['fatura'][2]), true));
$kat = muhasebe_rol_katalog();
ok('Roller kataloğu: read + create/edit/delete etiketli', isset($kat['muhasebe.invoice_hazirla.read'], $kat['muhasebe.invoice_hazirla.create'], $kat['muhasebe.invoice_hazirla.edit'], $kat['muhasebe.invoice_hazirla.delete']));
$helpers = (string)file_get_contents(dirname(__DIR__) . '/config/helpers.php');
ok('varsayılan kapalı: kurulum tohumunda / türetmede invoice anahtarı yok', !str_contains($helpers, "'muhasebe.invoice_hazirla") && !str_contains((string)file_get_contents(dirname(__DIR__) . '/config/role_permission_matrix.php'), 'invoice_hazirla'));
ok('kapı: yönetici açık, Gör’süz rol kapalı', (function () { global $IS_ADMIN, $PERMS; $IS_ADMIN = true; $a = invoice_can('delete'); $IS_ADMIN = false; $PERMS = ['muhasebe.fatura.create']; $b = invoice_can('read'); $PERMS = ['muhasebe.invoice_hazirla.read']; $c = invoice_can('read') && !invoice_can('create'); $IS_ADMIN = true; return $a && !$b && $c; })());
ok('3B ana sayfa ikonu var', is_file(dirname(__DIR__) . '/assets/nav-icons/3d/invoice_hazirla.png'));
ok('sw.js: invoice_* sayfaları önbelleğe alınmaz', str_contains((string)file_get_contents(dirname(__DIR__) . '/sw.js'), '|invoice_)'));
$js = (string)file_get_contents(dirname(__DIR__) . '/assets/invoice.js');
ok('JS: beforeprint/afterprint + window.print + contenteditable geçici kaldırma (şablon mantığı)', str_contains($js, "addEventListener('beforeprint'") && str_contains($js, "addEventListener('afterprint'") && str_contains($js, 'window.print()') && str_contains($js, "removeAttribute('contenteditable')"));
ok('JS: düz .toUpperCase() yok (Türkçe kural)', !str_contains($js, '.toUpperCase()'));
$css = (string)file_get_contents(dirname(__DIR__) . '/assets/invoice.css');
ok('CSS: @page A4 kenarsız + print’te yalnız fatura (atalar .inv-yol)', str_contains($css, '@page { size: A4 portrait; margin: 0; }') && str_contains($css, ':not(.inv-yol):not(#invoicePage):not(#invoicePage *)') && str_contains($css, '.desktop-sidebar'));
ok('fikstürde gerçek firma/müşteri verisi yok', !preg_match('/AGRONATURAL|AQUA|AZIZIYA|RIYADH|0091880872|gmail/i', (string)file_get_contents(__DIR__ . '/fixtures/invoice_efatura_segmentler.json')));

echo "\n$pass geçti, $fail kaldı\n";
exit($fail > 0 ? 1 : 0);
