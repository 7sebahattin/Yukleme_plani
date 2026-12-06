<?php
// =========================================================
// scripts/siparis_odeme_yukle_smoke.php — v635 «Belge yükle» ile gelen OGL ödeme avizosu / debit note
//   php scripts/siparis_odeme_yukle_smoke.php   → çıkış kodu 0 = tüm testler geçti
//
// Eskiden avizo elle yüklenince içerikten tanınmıyor, «Tanınmayan» satırı olarak «Eşleşmemiş / hatalı belgeler»de kalıyor ve
// ÖDEMEYE YAZILMIYORDU. Artık siparis_odeme_belge_yukle() önce bakar: avizo → siparis_odemeler, debit → hks_kv siparis_debit_*;
// siparis_belgeler'e satır AÇILMAZ, sevkiyata bağlanmaz. Yetkisizde açıklamalı hata, hiçbir şey yazılmaz.
// Harness: _siparis_mail_test_lib.php (bellek içi SQLite, SENTETİK fixture; gerçek OGL belgesi YOK).
// =========================================================
require_once __DIR__ . '/_siparis_mail_test_lib.php';
require_once $ROOT . '/config/siparis_debit.php';

$db = db();
smt_kur($db);
smt_parse_kancasi_kur();
$say = static fn(string $s): int => (int)$db->query($s)->fetchColumn();
$dosya = static function (string $etiket, string $ad = 'Asya Fresh avizo.pdf'): array {
    $t = tempnam(sys_get_temp_dir(), 'sipody');
    file_put_contents($t, smt_pdf($etiket));
    return ['name' => $ad, 'type' => 'application/pdf', 'tmp_name' => $t, 'error' => UPLOAD_ERR_OK, 'size' => filesize($t)];
};
$yetkiVer = static function (bool $var): void {
    $GLOBALS['IS_ADMIN'] = $var;
    $GLOBALS['PERMS'] = $var ? ['reports.export', 'hesap.pay', 'siparis.read', 'siparis.write'] : ['siparis.read', 'siparis.write'];
};

echo "=== A. Kapı ===\n";
$yetkiVer(true);
ok('yönetici + Cari Döküm (reports.export) → ödeme belgesi yükleme yetkisi var', siparis_odeme_belge_yetkili());
$yetkiVer(false);
ok('yalnız sipariş yazma yetkisi → yok (ödemelere yazamaz)', !siparis_odeme_belge_yetkili());
$GLOBALS['PERMS'] = ['hesap.pay', 'siparis.write'];
ok('hesap.pay var ama reports.export yok → yok (kesinti girişiyle aynı kapı)', !siparis_odeme_belge_yetkili());

echo "\n=== B. Sipariş belgesi / PDF olmayan → olağan yol (null) ===\n";
$yetkiVer(true);
ok('PO PDF → null (siparis_dosya_yukle_isle devam eder)', siparis_odeme_belge_yukle($db, $dosya('po-x', 'po.pdf'), 1, true, 'copy') === null);
ok('tanınmayan PDF → null', siparis_odeme_belge_yukle($db, $dosya('bilinmiyor-x', 'x.pdf'), 1, true, 'copy') === null);
$t = tempnam(sys_get_temp_dir(), 'sipody'); file_put_contents($t, "PK\x03\x04 xlsx");
ok('PDF olmayan dosya (xlsx) ayrıştırılmadan null', siparis_odeme_belge_yukle($db, ['name' => 'p.xlsx', 'tmp_name' => $t, 'error' => 0, 'size' => 9], 1, true, 'copy') === null);
ok('yükleme hatası olan dosya → null', siparis_odeme_belge_yukle($db, ['name' => 'a.pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0], 1, true, 'copy') === null);

echo "\n=== C. Yetkisiz avizo → açıklamalı hata, hiçbir şey yazılmaz ===\n";
$od0 = $say('SELECT COUNT(*) FROM siparis_odemeler'); $b0 = $say('SELECT COUNT(*) FROM siparis_belgeler');
$r = siparis_odeme_belge_yukle($db, $dosya('odeme-y'), 7, false, 'copy');
ok('durum hata, tür odeme, mesaj «sipariş belgesi değildir» + yetki', is_array($r) && $r['durum'] === 'hata' && $r['tur'] === 'odeme' && str_contains((string)$r['hata'], 'sipariş belgesi değildir') && str_contains((string)$r['hata'], 'ödeme yetkisi'), json_encode($r));
ok('ödeme ve belge satırı yazılmadı', $say('SELECT COUNT(*) FROM siparis_odemeler') === $od0 && $say('SELECT COUNT(*) FROM siparis_belgeler') === $b0);
ok('sonuç metni hatayı gösterir', str_contains(sipui_sonuc_metni($r), 'sip-hata-metin'));

echo "\n=== D. Yetkili avizo → Ödemeler ===\n";
$r = siparis_odeme_belge_yukle($db, $dosya('odeme-y'), 7, true, 'copy');
ok('durum islendi, tür odeme, avizo', is_array($r) && $r['durum'] === 'islendi' && $r['tur'] === 'odeme' && $r['odeme_tur'] === 'avizo', json_encode($r));
ok('siparis_odemeler\'e yazıldı; siparis_belgeler\'e satır AÇILMADI', $say('SELECT COUNT(*) FROM siparis_odemeler') === $od0 + 1 && $say('SELECT COUNT(*) FROM siparis_belgeler') === $b0);
$o = $db->query('SELECT aciklama FROM siparis_odemeler ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
$akv = json_decode((string)$db->query("SELECT deger FROM hks_kv WHERE anahtar LIKE 'siparis_odeme_aviz_%' ORDER BY anahtar DESC LIMIT 1")->fetchColumn(), true) ?: [];
ok('avizo kaydı kaynak=elle; parca/hesap_id alanları yerinde (yoruma kaymadı)', ($akv['kaynak'] ?? '') === 'elle' && array_key_exists('parca', $akv) && array_key_exists('hesap_id', $akv), json_encode(array_intersect_key($akv, array_flip(['kaynak', 'parca', 'hesap_id', 'mail_id']))));
ok('açıklama «elle yüklendi» (mailden değil)', str_contains((string)($o['aciklama'] ?? ''), 'elle yüklendi') && !str_contains((string)$o['aciklama'], 'mailden'), json_encode($o));
$html = sipui_sonuc_metni($r);
ok('sonuç metni: ödeme mesajı + Ödemeler bağlantısı + «sevkiyata bağlanmaz»', str_contains($html, 'siparis_odemeler.php') && str_contains($html, 'sevkiyata bağlanmaz') && !str_contains($html, 'sip-hata-metin'), $html);
ok('tür rozeti «Ödeme avizosu» (Tanınmayan değil)', str_contains(sipui_yukleme_sonuc_html([$r]), 'sip-tur--odeme'));
$r2 = siparis_odeme_belge_yukle($db, $dosya('odeme-y', 'kopya.pdf'), 7, true, 'copy');
ok('aynı avizo tekrar yüklenince «zaten», ikinci ödeme yazılmaz', is_array($r2) && $r2['durum'] === 'zaten' && $say('SELECT COUNT(*) FROM siparis_odemeler') === $od0 + 1, json_encode($r2));
$r3 = siparis_odeme_belge_yukle($db, $dosya('odeme-gelecek'), 7, true, 'copy');
ok('reddedilen avizo (gelecek tarih) → hata, yazılmaz', is_array($r3) && $r3['durum'] === 'hata' && $say('SELECT COUNT(*) FROM siparis_odemeler') === $od0 + 1, json_encode($r3));

echo "\n=== E. Yetkili debit note → OGL kesintileri ===\n";
$k0 = $say("SELECT COUNT(*) FROM hks_kv WHERE anahtar LIKE 'siparis_debit_%'");
$r = siparis_odeme_belge_yukle($db, $dosya('debit-y', 'debit.pdf'), 7, true, 'copy');
ok('debit: durum islendi, odeme_tur debit', is_array($r) && $r['durum'] === 'islendi' && $r['odeme_tur'] === 'debit', json_encode($r));
ok('debit kesinti kayıtları hks_kv\'ye yazıldı, siparis_belgeler değişmedi', $say("SELECT COUNT(*) FROM hks_kv WHERE anahtar LIKE 'siparis_debit_%'") > $k0 && $say('SELECT COUNT(*) FROM siparis_belgeler') === $b0);
$kv = json_decode((string)$db->query("SELECT deger FROM hks_kv WHERE anahtar LIKE 'siparis_debit_%' ORDER BY anahtar LIMIT 1")->fetchColumn(), true) ?: [];
ok('debit PDF\'i saklandı (dosya alanı dolu)', !empty($kv['dosya']), json_encode($kv));
$r = siparis_odeme_belge_yukle($db, $dosya('debit-y', 'debit2.pdf'), 7, false, 'copy');
ok('yetkisiz debit → hata (kesinti belgesi)', is_array($r) && $r['durum'] === 'hata' && str_contains((string)$r['hata'], 'kesinti belgesi'), json_encode($r));

echo "\n=== F. Uçlar (statik) ===\n";
$yk = (string)file_get_contents($ROOT . '/siparis_yukle.php');
ok('siparis_yukle.php: ödeme belgesi yolu siparis_dosya_yukle_isle\'den ÖNCE, kapı siparis_odeme_belge_yetkili()',
    ($p1 = strpos($yk, 'siparis_odeme_belge_yukle(')) !== false && ($p2 = strpos($yk, 'siparis_dosya_yukle_isle($pdo')) !== false && $p1 < $p2 && str_contains($yk, '$odemeYetkili = siparis_odeme_belge_yetkili()'));
$kd = (string)file_get_contents($ROOT . '/siparis_kaydet.php');
ok('siparis_kaydet.php yeniden_isle: Tanınmayan satırı ödeme belgesiyse Ödemeler\'e, satırı yalnız silme yetkilisi kaldırır',
    str_contains($kd, "\$islem === 'yeniden_isle' && (string)\$b['tur'] === 'bilinmiyor'") && str_contains($kd, 'siparis_odeme_belge_yetkili()') && str_contains($kd, "\$silebilir = can_siparis('delete')"));
ok('siparisler.php: Tanınmayan satırında «Yeniden işle Ödemeler\'e aktarır» ipucu', str_contains((string)file_get_contents($ROOT . '/siparisler.php'), 'Yeniden işle» Ödemeler'));

siparis_test_bitir();
