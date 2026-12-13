<?php
// =========================================================
// scripts/sebo_izleme_smoke.php — SEBO köprüsü Faz 4 (Palet Fişleri kabul testi ve izleme) testi
//   1 şema (açıklama tablosu yalnız migrate kartı) · 2 pilot günlük gönderim sınırı (Faz 3 ayarı) · 3 fark raporu
//   (eşit / ayna bekleniyor / aynada yok / alan farkı / SEBO'da silindi / SEBO'da iptal / yük okunamadı; gerçek ayna alımı
//   sebo_kopru_palet ile) · 4 açıklama (imzaya bağlı: fark değişince düşer; BÜYÜK HARF; audit) · 5 durum uzlaştırma
//   · 6 açık sorunlar + göstergeler + kabul ölçütü · 7 yetki kapıları (gerçek sayfa/uç alt süreçte) · 8 statik değişmezler.
// SEBO'ya / Firebird'e BAĞLANMAZ.
// =========================================================
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/_cari_test_lib.php';
require_once $ROOT . '/config/sebo_izleme_core.php';

putenv('SEBO_KOPRU_ANAHTAR');
putenv('HKS_CRED_KEY=test-ana-anahtar-0123456789abcdef');
$db = db();
cari_t_sema_kur($db);
$db->exec("CREATE TABLE stok_tanimlar (id INTEGER PRIMARY KEY AUTOINCREMENT, tur TEXT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");
$db->exec("CREATE TABLE stok_kartlar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, tip TEXT, aktif INT DEFAULT 1, ambalaj_tip_id INT NULL)");
$db->exec("CREATE TABLE depolar (id INTEGER PRIMARY KEY AUTOINCREMENT, kod TEXT, ad TEXT, aktif INT DEFAULT 1)");

$sql = static fn(string $q, array $p = []) => (function () use ($db, $q, $p) { $st = $db->prepare($q); $st->execute($p); return $st; })();
$tek = static fn(string $q, array $p = []) => $sql($q, $p)->fetchColumn();
$hata = static function (callable $f): ?string { try { $f(); return null; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } };

echo "=== 1. Şema ===\n";
ok('kurulum öncesi sebo_izleme_hazir false; rapor boş (fail-soft)', !sebo_izleme_hazir($db) && sebo_izleme_farklar($db) === [] && sebo_izleme_sorunlar($db) === []);
$GLOBALS['_sebo_ddl_calistir'] = function (PDO $p, string $ad, string $ddl): void { [$c, $ix] = siparis_ddl_sqlite($ddl); $p->exec($c); foreach ($ix as $x) $p->exec($x); };
$r = sebo_kopru_migrate($db);
ok('migrate: sebo_izleme_aciklama oluşturuldu (aynı SEBO Köprüsü kartı)', in_array('sebo_izleme_aciklama', array_column(array_filter($r, fn($x) => $x['durum'] === 'olusturuldu'), 'tablo'), true));
ok('sebo_izleme_hazir true; tablo boş', sebo_izleme_hazir($db) && (int)$tek('SELECT COUNT(*) FROM sebo_izleme_aciklama') === 0);
ok('DDL: ALTER / FOREIGN KEY / DROP / INSERT yok', !preg_match('/\b(ALTER|FOREIGN\s+KEY|DROP|INSERT)\b/i', implode("\n", sebo_izleme_tablolar())));
ok('ikinci migrate: tablo "var" (idempotent)', in_array('var', array_column(array_filter(sebo_kopru_migrate($db), fn($x) => $x['tablo'] === 'sebo_izleme_aciklama'), 'durum'), true));

echo "\n=== 2. Pilot günlük gönderim sınırı ===\n";
ok('varsayılan gunluk_sinir = 0 (sınırsız)', sebo_gonderim_ayar($db)['gunluk_sinir'] === '0');
ok('sınır: harf / negatif / 1001 reddedilir; boş = 0', $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => 'beş'], 1)) !== null && $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '-1'], 1)) !== null
    && $hata(fn() => sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '1001'], 1)) !== null && sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => ''], 1)['gunluk_sinir'] === '0');
// Tam eşlenmiş iki taslak (Faz 3 hazırlık kuralları)
$db->exec("INSERT INTO cari_kartlar (kod, unvan, tip, aktif) VALUES ('C00001', 'ÖRNEK MÜŞTERİ A.Ş.', 'musteri', 1), ('C00002', 'ÜRETİCİ BİR', 'tedarikci', 1)");
$cari = array_column($sql("SELECT id, kod FROM cari_kartlar")->fetchAll(), 'id', 'kod');
$db->exec("INSERT INTO stok_tanimlar (tur, kod, ad) VALUES ('ambalaj_tip', 'kasa', 'KASA'), ('ambalaj_tip', 'palet', 'PALET')");
$db->exec("INSERT INTO stok_kartlar (kod, ad, tip, aktif, ambalaj_tip_id) VALUES ('S1', 'NAR', 'urun', 1, NULL), ('S2', 'PLASTİK KASA', 'ambalaj', 1, 1), ('S3', 'İHRACAT PALETİ', 'ambalaj', 1, 2)");
$stok = array_column($sql("SELECT id, kod FROM stok_kartlar")->fetchAll(), 'id', 'kod');
$db->exec("INSERT INTO depolar (kod, ad) VALUES ('D1', 'MERKEZ')");
$depo = (int)$tek("SELECT id FROM depolar WHERE kod = 'D1'");
$seboKart = [
    'cari' => [['REF' => 102, 'KODU' => 'M102', 'ADI' => 'ÖRNEK MÜŞTERİ A.Ş.', 'TIP_REF' => 1, 'PASIF' => 0], ['REF' => 19, 'KODU' => 'U019', 'ADI' => 'ÜRETİCİ BİR', 'TIP_REF' => 2, 'PASIF' => 0]],
    'stok' => [['REF' => 17, 'KODU' => 'NAR', 'ADI' => 'NAR', 'TIP_REF' => 1, 'PASIF' => 0]],
    'ambalaj' => [['REF' => 6, 'ADI' => 'PLASTİK KASA', 'AGIRLIK' => '0.34', 'PASIF' => 0]],
    'palet' => [['REF' => 13, 'ADI' => 'İHRACAT PALETİ', 'AGIRLIK' => '15.00', 'PASIF' => 0]],
    'sube' => [['REF' => 1, 'ADI' => 'MERKEZ']],
    'kullanici' => [['USER_NAME' => 'SEBOKUL1  ']],
];
require_once $ROOT . '/tools/sebo_kopru/kopru_lib.php';
foreach ($seboKart as $tur => $ham) sebo_kopru_kartlar($db, ['tur' => $tur, 'tam' => true, 'satirlar' => ajan_kart_satirlari($tur, $ham)]);
foreach ([['cari', '102', $cari['C00001']], ['cari', '19', $cari['C00002']], ['stok', '17', $stok['S1']], ['ambalaj', '6', $stok['S2']], ['palet', '13', $stok['S3']], ['sube', '1', $depo], ['kullanici', 'SEBOKUL1', 1]] as [$t, $a, $y]) {
    sebo_esleme_kaydet($db, $t, $a, (int)$y, true, '', 1);
}
$form = static fn(string $parti): array => ['tarih' => '2026-12-13', 'parti_no' => $parti, 'cari_id' => (string)$cari['C00001'], 'palet_id' => (string)$stok['S3'], 'plt_dara' => '15',
    'sube_id' => (string)$depo, 'aciklama' => 'pilot', 'aciklama2' => '',
    'satir' => [['mustahsil_id' => (string)$cari['C00002'], 'stok_id' => (string)$stok['S1'], 'ambalaj_id' => (string)$stok['S2'], 'amb_dara' => '0.34', 'adet' => '160', 'darali' => '643', 'dara' => '69']]];
$p1 = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form('PİLOT-1')), 1);
$p2 = sebo_gonderim_fis_kaydet($db, 0, sebo_gonderim_girdi($form('PİLOT-2')), 1);
sebo_gonderim_ayar_kaydet($db, ['hedef_db' => 'ASYAFRESH_TEST.FDB', 'acik' => '1', 'gunluk_sinir' => '1'], 1);
$isP1 = sebo_gonderim_gonder($db, $p1, 1);
ok('sınır 1: ilk gönderim kuyruğa girer; bugün sayısı 1', $isP1 > 0 && sebo_gonderim_bugun_sayisi($db) === 1);
$e = (string)$hata(fn() => sebo_gonderim_gonder($db, $p2, 1));
ok('sınır doldu: ikinci fiş reddedilir, kuyruğa iş girmez, fiş taslakta kalır', str_contains($e, 'günlük gönderim sınırı doldu (1)')
    && (int)$tek('SELECT COUNT(*) FROM sebo_sync_jobs') === 1 && sebo_gonderim_fis_getir($db, $p2)['fis']['durum'] === SeboKayitDurumu::YEREL_TASLAK, $e);
sebo_gonderim_geri_al($db, $p1, 1);
ok('geri alınan (iptal) gönderim sınırdan düşer', sebo_gonderim_bugun_sayisi($db) === 0 && sebo_gonderim_gonder($db, $p2, 1) > 0);
$db->exec("UPDATE sebo_sync_jobs SET olusturma = '2000-01-01 00:00:00'");
ok('dünkü gönderim bugünün sınırını doldurmaz', sebo_gonderim_bugun_sayisi($db) === 0);
sebo_gonderim_ayar_kaydet($db, ['gunluk_sinir' => '0', 'acik' => '0'], 1);
$db->exec('DELETE FROM sebo_sync_jobs');
$db->exec('DELETE FROM sebo_gonderim_satirlari');
$db->exec('DELETE FROM sebo_gonderim_fisleri');

echo "\n=== 3. Fark raporu ===\n";
$yuk = sebo_gonderim_yuk_dogrula(['baslik' => ['tarih' => '2026-12-13', 'parti_no' => 'P-ŞĞİ', 'cari_ref' => 102, 'palet_ref' => 13, 'plt_dara' => '15', 'aciklama' => 'AÇIKLAMA',
    'aciklama2' => '', 'sube_ref' => 1, 'user_name' => 'SEBOKUL1', 'user_act' => 'Eklendi'],
    'detay' => [['cari_ref' => 19, 'stok_ref' => 17, 'ambalaj_ref' => 6, 'amb_dara' => '0.34', 'adet' => 160, 'darali' => '643', 'dara' => '69', 'safi' => '574']], 'belge_kapsam' => 'sube']);
$simdi = date('Y-m-d H:i:s');
$eski = date('Y-m-d H:i:s', time() - 7200);
$gonderilmis = static function (string $parti, ?int $ref, ?int $belge, string $durum, ?string $esit, mixed $y = null) use ($db, $yuk): int {
    $db->prepare('INSERT INTO sebo_gonderim_fisleri (tarih, parti_no, durum, gonderim_no, gonderim_yuku, sebo_ref, sebo_belge_no, gonderim_zamani, esitlenme_zamani, created_at) VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?)')
        ->execute(['2026-12-13', $parti, $durum, is_string($y) ? $y : json_encode($y ?? $yuk, JSON_UNESCAPED_UNICODE), $ref, $belge, $esit, $esit, date('Y-m-d H:i:s')]);
    return (int)$db->lastInsertId();
};
$aynaSatir = static fn(int $ref, int $belge, array $baslikEk = [], array $detayEk = []): array => array_replace([
    'ref' => $ref, 'tarih' => '2026-12-13', 'belge_no' => $belge, 'parti_no' => 'P-ŞĞİ   ', 'cari_ref' => 102, 'palet_ref' => 13, 'plt_dara' => '15.0000', 'aciklama' => 'AÇIKLAMA', 'aciklama2' => null,
    'yukleme_ref' => null, 'sube_ref' => 1, 'trn_sube_ref' => null, 'user_name' => 'SEBOKUL1  ', 'user_act' => 'Eklendi', 'user_time' => '2026-12-13 10:00:00',
    'detay' => [array_replace(['ref' => $ref * 10, 'cari_ref' => 19, 'stok_ref' => 17, 'ambalaj_ref' => 6, 'amb_dara' => '0.34', 'adet' => '160', 'darali' => '643.0000', 'dara' => '69.0000', 'safi' => '574.0000'], $detayEk)],
], $baslikEk);
$fEsit  = $gonderilmis('ESİT', 5001, 11801, SeboKayitDurumu::ESITLENDI, $eski);
$fBekle = $gonderilmis('BEKLE', 5002, 11802, SeboKayitDurumu::ESITLENDI, $simdi);
$fYok   = $gonderilmis('YOK', 5003, 11803, SeboKayitDurumu::ESITLENDI, $eski);
$fDeger = $gonderilmis('DEGER', 5004, 11804, SeboKayitDurumu::ESITLENDI, $eski);
$fSil   = $gonderilmis('SİL', 5005, 11805, SeboKayitDurumu::ESITLENDI, $eski);
$fIptal = $gonderilmis('İPTAL', 5006, 11806, SeboKayitDurumu::ESITLENDI, $eski);
$fYuk   = $gonderilmis('YÜK', 5007, 11807, SeboKayitDurumu::ESITLENDI, $eski, 'bozuk{');
$fTaslak = $gonderilmis('TASLAK', null, null, SeboKayitDurumu::YEREL_TASLAK, null);
$alim = sebo_kopru_palet($db, ['satirlar' => [
    $aynaSatir(5001, 11801), $aynaSatir(5004, 11804, [], ['safi' => '573.0000', 'dara' => '70.0000']), $aynaSatir(5005, 11805), $aynaSatir(5006, 11806, ['user_act' => 'İptal']),
    $aynaSatir(5007, 11807),
]]);
sebo_kopru_palet_sil($db, ['refler' => [5005]]);
ok('ayna alımı (gerçek köprü işlevi): 5 başlık, biri SEBO\'da silindi', $alim['yeni'] === 5 && (int)$tek('SELECT silindi FROM sebo_palet_fisleri WHERE sebo_ref = 5005') === 1);
$tum = []; foreach (sebo_izleme_farklar($db, true) as $f) $tum[$f['fis_id']] = $f;
$fark = []; foreach (sebo_izleme_farklar($db) as $f) $fark[$f['fis_id']] = $f;
ok('eşit fiş: CHAR dolgusu / NULL-boş / sayı biçimi fark sayılmaz; raporda yok', ($tum[$fEsit]['tur'] ?? '') === 'esit' && !isset($fark[$fEsit]), json_encode($tum[$fEsit]['farklar'] ?? null, JSON_UNESCAPED_UNICODE));
ok('yeni eşitlenen, aynada henüz yok: "bekleniyor" (fark değil)', ($tum[$fBekle]['tur'] ?? '') === 'bekleniyor' && !isset($fark[$fBekle]));
ok('süre geçti, aynada yok: "ayna_yok" farkı', ($fark[$fYok]['tur'] ?? '') === 'ayna_yok');
ok('alan farkı: DARA + SAFI satırları, tür "deger"', ($fark[$fDeger]['tur'] ?? '') === 'deger' && count($fark[$fDeger]['farklar']) === 2
    && str_contains(implode(' | ', $fark[$fDeger]['farklar']), 'SAFI: beklenen 574.0000, SEBO 573'), implode(' | ', $fark[$fDeger]['farklar'] ?? []));
ok('SEBO\'da silinen: "sebo_silindi"', ($fark[$fSil]['tur'] ?? '') === 'sebo_silindi');
ok('SEBO\'da iptal (USER_ACT İptal): "sebo_iptal"', ($fark[$fIptal]['tur'] ?? '') === 'sebo_iptal' && str_contains($fark[$fIptal]['farklar'][0], 'iptal'));
ok('yük okunamadı: "yuk"', ($fark[$fYuk]['tur'] ?? '') === 'yuk');
ok('SEBO\'ya gitmemiş taslak raporda yok; toplam 5 fark, hepsi açıklanmamış', !isset($tum[$fTaslak]) && count($fark) === 5 && !array_filter($fark, fn($f) => $f['aciklama'] !== null));
ok('belge no farkı da yakalanır (aynada başka belge no)', (function () use ($db, $aynaSatir, $fEsit): bool {
    sebo_kopru_palet($db, ['satirlar' => [$aynaSatir(5001, 11899)]]);
    foreach (sebo_izleme_farklar($db) as $f) if ($f['fis_id'] === $fEsit) { $ok = str_contains(implode(' ', $f['farklar']), 'BELGE_NO'); sebo_kopru_palet($db, ['satirlar' => [$aynaSatir(5001, 11801)]]); return $ok; }
    return false;
})());
ok('imza: aynı fark → aynı imza; farklı fark → farklı imza', sebo_izleme_imza('deger', ['a']) === sebo_izleme_imza('deger', ['a']) && sebo_izleme_imza('deger', ['a']) !== sebo_izleme_imza('deger', ['b'])
    && preg_match('/^[0-9a-f]{40}$/', $fark[$fDeger]['imza']) === 1);

echo "\n=== 4. Açıklama ===\n";
$imzaD = $fark[$fDeger]['imza'];
ok('açıklama: yanlış imza / bilinmeyen fiş / farkı olmayan fiş reddedilir', $hata(fn() => sebo_izleme_aciklama_kaydet($db, $fDeger, str_repeat('0', 40), 'X', 1)) !== null
    && $hata(fn() => sebo_izleme_aciklama_kaydet($db, $fDeger, 'kısa', 'X', 1)) !== null && $hata(fn() => sebo_izleme_aciklama_kaydet($db, 99999, $imzaD, 'X', 1)) !== null
    && $hata(fn() => sebo_izleme_aciklama_kaydet($db, $fEsit, sebo_izleme_imza('esit', []), 'X', 1)) !== null);
ok('açıklama: 401 karakter reddedilir; boş + kayıtsız reddedilir', $hata(fn() => sebo_izleme_aciklama_kaydet($db, $fDeger, $imzaD, str_repeat('a', 401), 1)) !== null
    && $hata(fn() => sebo_izleme_aciklama_kaydet($db, $fDeger, $imzaD, '   ', 1)) !== null);
ok('açıkla: eklendi, metin Türkçe BÜYÜK HARF, audit sebo_fark_aciklama', sebo_izleme_aciklama_kaydet($db, $fDeger, $imzaD, "sebo'da dara elle düzeltildi", 1) === 'eklendi'
    && $tek('SELECT aciklama FROM sebo_izleme_aciklama WHERE fis_id = ?', [$fDeger]) === "SEBO'DA DARA ELLE DÜZELTİLDİ"
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_izleme' AND action = 'sebo_fark_aciklama' AND record_id = ?", [$fDeger]) === 1);
$fk = []; foreach (sebo_izleme_farklar($db) as $f) $fk[$f['fis_id']] = $f;
ok('raporda açıklanmış görünür', ($fk[$fDeger]['aciklama']['aciklama'] ?? '') === "SEBO'DA DARA ELLE DÜZELTİLDİ");
ok('güncelle: aynı satır güncellenir (yeni satır yok)', sebo_izleme_aciklama_kaydet($db, $fDeger, $imzaD, 'ikinci açıklama', 1) === 'guncellendi' && (int)$tek('SELECT COUNT(*) FROM sebo_izleme_aciklama') === 1);
sebo_kopru_palet($db, ['satirlar' => [$aynaSatir(5004, 11804, [], ['safi' => '572.0000', 'dara' => '71.0000'])]]);
$fk = []; foreach (sebo_izleme_farklar($db) as $f) $fk[$f['fis_id']] = $f;
ok('fark DEĞİŞİNCE (SEBO\'da yeniden düzeltildi) eski açıklama geçmez; eski imzayla açıklama reddedilir', $fk[$fDeger]['aciklama'] === null && $fk[$fDeger]['imza'] !== $imzaD
    && str_contains((string)$hata(fn() => sebo_izleme_aciklama_kaydet($db, $fDeger, $imzaD, 'eski', 1)), 'artık güncel değil'));
$imzaD2 = $fk[$fDeger]['imza'];
sebo_izleme_aciklama_kaydet($db, $fDeger, $imzaD2, 'geçici', 1);
ok('boş açıklama = kaldır; audit sebo_fark_aciklama_sil', sebo_izleme_aciklama_kaydet($db, $fDeger, $imzaD2, '', 1) === 'silindi'
    && (int)$tek("SELECT COUNT(*) FROM audit_log WHERE action = 'sebo_fark_aciklama_sil'") === 1);

echo "\n=== 5. Durum uzlaştırma ===\n";
$u = sebo_izleme_uzlastir($db, 1);
ok('SEBO\'da silinen eşitlenmiş fiş → sebo_silindi (tek); alan farkında durum DEĞİŞMEZ', $u === ['silindi' => 1, 'geri' => 0]
    && sebo_gonderim_fis_getir($db, $fSil)['fis']['durum'] === SeboKayitDurumu::SEBO_SILINDI && sebo_gonderim_fis_getir($db, $fDeger)['fis']['durum'] === SeboKayitDurumu::ESITLENDI
    && sebo_gonderim_fis_getir($db, $fIptal)['fis']['durum'] === SeboKayitDurumu::ESITLENDI);
ok('audit: sebo_uzlastir', (int)$tek("SELECT COUNT(*) FROM audit_log WHERE module = 'sebo_izleme' AND action = 'sebo_uzlastir' AND record_id = ?", [$fSil]) === 1);
ok('ikinci uzlaştırma bir şey değiştirmez (idempotent)', sebo_izleme_uzlastir($db, 1) === ['silindi' => 0, 'geri' => 0]);
sebo_kopru_palet($db, ['satirlar' => [$aynaSatir(5005, 11805)]]);   // SEBO'da geri geldi (tam turda yeniden görüldü)
ok('fiş SEBO\'da yeniden görülüp eşitse → esitlendi', sebo_izleme_uzlastir($db, 1) === ['silindi' => 0, 'geri' => 1] && sebo_gonderim_fis_getir($db, $fSil)['fis']['durum'] === SeboKayitDurumu::ESITLENDI);

echo "\n=== 6. Açık sorunlar + göstergeler + kabul ölçütü ===\n";
$fInc = $gonderilmis('İNCELE', 5010, 11810, SeboKayitDurumu::INCELEME_GEREKLI, $eski);
$fTaze = $gonderilmis('TAZE', null, null, SeboKayitDurumu::GONDERILIYOR, $simdi);
$fTakili = $gonderilmis('TAKILI', null, null, SeboKayitDurumu::GONDERILIYOR, $eski);
$db->exec("INSERT INTO sebo_palet_fisleri (sebo_ref, tarih, belge_no, parti_no, ozet_hash, ilk_gorulme) VALUES (5010, '2026-12-13', 11810, 'P-ŞĞİ', 'x', '$simdi')");
$sor = array_column(sebo_izleme_sorunlar($db), null, 'fis_id');
ok('sorunlar: inceleme gerekli + takılı gönderim var; süren (taze) gönderim sorun DEĞİL', isset($sor[$fInc], $sor[$fTakili]) && !isset($sor[$fTaze]) && count($sor) === 2, json_encode(array_keys($sor)));
$t = date('Y-m-d H:i:s');
$db->exec("INSERT INTO sebo_sync_jobs (yon, modul, yerel_id, idempotency, durum, deneme, olusturma, guncelleme) VALUES
  ('mysql_to_sebo', 'palet_fisi', $fEsit, 'palet_fisi:$fEsit:a', 'basarili', 1, '" . date('Y-m-d H:i:s', time() - 120) . "', '$t'),
  ('mysql_to_sebo', 'palet_fisi', $fDeger, 'palet_fisi:$fDeger:b', 'basarili', 2, '" . date('Y-m-d H:i:s', time() - 60) . "', '$t'),
  ('mysql_to_sebo', 'palet_fisi', $fYok, 'palet_fisi:$fYok:c', 'kalici_hata', 5, '$t', '$t'),
  ('mysql_to_sebo', 'palet_fisi', $fBekle, 'palet_fisi:$fBekle:d', 'iptal', 0, '$t', '$t'),
  ('mysql_to_sebo', 'palet_fisi', $fBekle, 'palet_fisi:$fBekle:e', 'basarili', 1, '2000-01-01 00:00:00', '2000-01-01 00:01:00'),
  ('sebo_to_mysql', 'palet_fisi', NULL, 'baska:yon', 'basarili', 1, '$t', '$t')");
$g = sebo_izleme_gostergeler($db, 7);
ok('gösterge: dönemdeki gönderim işleri (yön/modül/dönem süzgeci): 4 iş · 2 başarılı · 1 kalıcı · 1 iptal', $g['gonderim']['is_toplam'] === 4 && $g['gonderim']['is_durum']['basarili'] === 2
    && $g['gonderim']['is_durum']['kalici_hata'] === 1 && $g['gonderim']['is_durum']['iptal'] === 1, json_encode($g['gonderim']['is_durum']));
ok('gösterge: başarı oranı %66,7 (başarılı ÷ biten), tekrarlı iş 2, ortalama süre 90 sn', abs((float)$g['gonderim']['basari_orani'] - 66.7) < 0.01 && $g['gonderim']['tekrarli'] === 2
    && $g['gonderim']['ort_sure_sn'] === 90, json_encode([$g['gonderim']['basari_orani'], $g['gonderim']['tekrarli'], $g['gonderim']['ort_sure_sn']]));
ok('gösterge: fiş durumları sayılır (eşitlendi 7, inceleme 1, gönderiliyor 2)', $g['gonderim']['fis_durum'][SeboKayitDurumu::ESITLENDI] === 7 && $g['gonderim']['fis_durum'][SeboKayitDurumu::INCELEME_GEREKLI] === 1
    && $g['gonderim']['fis_durum'][SeboKayitDurumu::GONDERILIYOR] === 2, json_encode($g['gonderim']['fis_durum']));
ok('gösterge: ayna sayıları + dönemde yeni', $g['okuma']['aktif'] === 6 && $g['okuma']['silinen'] === 0 && $g['okuma']['donem_yeni'] === 6, json_encode($g['okuma']));
ok('gösterge: fark 5 (ayna_yok, deger ×2 — incelemedeki fişin aynası da farklı —, iptal, yuk) açık; sorun 2; kabul KARŞILANMIYOR', $g['fark'] === ['toplam' => 5, 'acik' => 5, 'aciklanmis' => 0] && $g['sorun'] === 2
    && $g['kabul']['karsilaniyor'] === false && str_contains($g['kabul']['neden'], '5 açıklanmamış fark'), json_encode([$g['fark'], $g['kabul']], JSON_UNESCAPED_UNICODE));
ok('gösterge: ajan hiç bağlanmadı, durdurulmuş', $g['kopru']['canli'] === 'yok' && $g['kopru']['calis'] === false && $g['kopru']['son_nabiz'] === null);
ok('dönem 1 gün dışındaki iş sayılmaz; bilinmeyen dönem → 7', sebo_izleme_gostergeler($db, 1)['gonderim']['is_toplam'] === 4 && sebo_izleme_donem('5') === 7 && sebo_izleme_donem('30') === 30);
foreach (sebo_izleme_farklar($db) as $f) sebo_izleme_aciklama_kaydet($db, $f['fis_id'], $f['imza'], 'pilot sırasında incelendi', 1);
$g = sebo_izleme_gostergeler($db, 7);
ok('tüm farklar açıklandı ama açık sorun var → yine karşılanmıyor', $g['fark']['acik'] === 0 && $g['fark']['aciklanmis'] === 5 && !$g['kabul']['karsilaniyor'] && str_contains($g['kabul']['neden'], '2 açık sorun'));
sebo_gonderim_incelendi($db, $fInc, 1);
$db->prepare('UPDATE sebo_gonderim_fisleri SET durum = ? WHERE id IN (?, ?)')->execute([SeboKayitDurumu::YEREL_TASLAK, $fTaze, $fTakili]);
$g = sebo_izleme_gostergeler($db, 7);
ok('fark sıfır/açıklanmış + açık sorun yok → kabul ölçütü KARŞILANIYOR', $g['kabul']['karsilaniyor'] === true && $g['sorun'] === 0, json_encode($g['kabul'], JSON_UNESCAPED_UNICODE));

echo "\n=== 7. Yetki kapıları ===\n";
$CSRF = 'test-csrf-belirteci';
$yasak = static fn(array $r): bool => str_contains((string)$r['hata'], 'forbidden') || str_contains((string)($r['flash']['msg'] ?? ''), 'forbidden') || $r['kod'] === 403;
$sayfa = static fn(array $s) => cari_t_istek($s + ['dosya' => 'sebo_izleme.php']);
$uc = static fn(array $post, array $s = []) => cari_t_istek($s + ['dosya' => 'sebo_izleme_kaydet.php', 'post' => $post + ['csrf' => $CSRF]]);
// Yeni bir açık fark: alan farkı (fark değişti → açıklama düşer)
sebo_kopru_palet($db, ['satirlar' => [$aynaSatir(5004, 11804, [], ['safi' => '571.0000', 'dara' => '72.0000'])]]);
$acikF = null; foreach (sebo_izleme_farklar($db) as $f) if ($f['fis_id'] === $fDeger) $acikF = $f;
$r = $sayfa(['admin' => true, 'get' => ['gun' => '30']]);
ok('yönetici: sayfa açılır (kabul, köprü, gönderim, fark raporu, sorunlar, son işler; açıkla formu)', $r['hata'] === null && str_contains($r['govde'], 'SEBO İzleme') && str_contains($r['govde'], 'Kabul ölçütü')
    && str_contains($r['govde'], 'Fark raporu') && str_contains($r['govde'], 'Son gönderim işleri') && str_contains($r['govde'], 'name="imza" value="' . $acikF['imza'] . '"')
    && str_contains($r['govde'], 'value="uzlastir"') && str_contains($r['govde'], 'Son 30 gün'), (string)$r['hata']);
$ilgisiz = ['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.sebo_esleme.read', 'muhasebe.sebo_esleme.edit', 'muhasebe.sebo_palet_fisleri.read',
            'muhasebe.sebo_gonderim.read', 'muhasebe.sebo_gonderim.create', 'muhasebe.sebo_gonderim.edit', 'muhasebe.sebo_gonderim.delete', 'ui.sebo.gonder', 'muhasebe.palet_fisleri.read'];
ok('ilgisiz izinli rol (SEBO Gönderim/Eşleme/Palet Fişleri, ui.sebo.gonder, users.admin …): sayfa KAPALI', $yasak($sayfa(['admin' => false, 'perms' => $ilgisiz])));
ok('ilgisiz izinli rol: uç KAPALI', $yasak($uc(['islem' => 'uzlastir'], ['admin' => false, 'perms' => $ilgisiz])));
$okur = ['muhasebe.sebo_izleme.read'];
$r = $sayfa(['admin' => false, 'perms' => $okur]);
ok('yalnız read: rapor açılır; açıkla / uzlaştır formu YOK; SEBO Gönderim bağlantısı yok', $r['hata'] === null && str_contains($r['govde'], 'Fark raporu') && !str_contains($r['govde'], 'name="aciklama"')
    && !str_contains($r['govde'], 'value="uzlastir"') && !str_contains($r['govde'], 'href="sebo_gonderim.php'), (string)$r['hata']);
ok('yalnız read: açıklama / uzlaştır uçları 403', $yasak($uc(['islem' => 'aciklama', 'fis_id' => (string)$fDeger, 'imza' => $acikF['imza'], 'aciklama' => 'x'], ['admin' => false, 'perms' => $okur]))
    && $yasak($uc(['islem' => 'uzlastir'], ['admin' => false, 'perms' => $okur])));
ok('yalnız edit (sayfa read yok): 403', $yasak($uc(['islem' => 'uzlastir'], ['admin' => false, 'perms' => ['muhasebe.sebo_izleme.edit']])));
$yazar = ['muhasebe.sebo_izleme.read', 'muhasebe.sebo_izleme.edit'];
$r = $uc(['islem' => 'aciklama', 'fis_id' => (string)$fDeger, 'imza' => $acikF['imza'], 'aciklama' => 'rol testi', 'gun' => '30'], ['admin' => false, 'perms' => $yazar]);
ok('read + edit: farkı açıklar (303 + başarı), metin BÜYÜK HARF', $r['hata'] === null && ($r['flash']['type'] ?? '') === 'success'
    && $tek('SELECT aciklama FROM sebo_izleme_aciklama WHERE fis_id = ? AND imza = ?', [$fDeger, $acikF['imza']]) === 'ROL TESTİ', json_encode([$r['hata'], $r['flash']]));
$r = $uc(['islem' => 'aciklama', 'fis_id' => (string)$fDeger, 'imza' => str_repeat('a', 40), 'aciklama' => 'x'], ['admin' => false, 'perms' => $yazar]);
ok('read + edit: güncel olmayan imza → hata mesajı (yazılmaz)', ($r['flash']['type'] ?? '') === 'error' && str_contains((string)($r['flash']['msg'] ?? ''), 'güncel değil'), json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
$r = $uc(['islem' => 'uzlastir'], ['admin' => false, 'perms' => $yazar]);
ok('read + edit: uzlaştır çalışır', ($r['flash']['type'] ?? '') === 'success' && str_contains((string)($r['flash']['msg'] ?? ''), 'Uzlaştırma'), json_encode($r['flash'], JSON_UNESCAPED_UNICODE));
ok('uç: GET → 405', cari_t_istek(['dosya' => 'sebo_izleme_kaydet.php', 'admin' => true])['kod'] === 405);
$r = cari_t_istek(['dosya' => 'sebo_izleme_kaydet.php', 'admin' => true, 'post' => ['islem' => 'uzlastir']]);
ok('uç: CSRF belirteci yoksa reddedilir', $r['kod'] === 403 || str_contains((string)$r['hata'], 'csrf') || str_contains((string)$r['govde'], 'CSRF'));
$genis = role_matrix_expand_permissions(['records.read', 'records.write', 'reports.read', 'reports.export', 'users.admin', 'muhasebe.sebo_gonderim.read', 'muhasebe.sebo_gonderim.edit', 'muhasebe.sebo_esleme.read']);
$helpers = (string)file_get_contents($ROOT . '/config/helpers.php');
ok('VARSAYILAN KAPALI: eski izinlerden türetilmez, kurulum tohumunda yok', !array_filter($genis, fn($p) => str_contains($p, 'sebo_izleme')) && !str_contains($helpers, "'muhasebe.sebo_izleme"));
ok('Roller: sebo_izleme yalnız Gör + Düzenle (ekle/sil yok); katalogda', muhasebe_sayfa_islem_eylemleri('sebo_izleme') === ['edit'] && isset(muhasebe_rol_katalog()['muhasebe.sebo_izleme.read'])
    && isset(muhasebe_rol_katalog()['muhasebe.sebo_izleme.edit']) && !isset(muhasebe_rol_katalog()['muhasebe.sebo_izleme.create']) && !isset(muhasebe_rol_katalog()['muhasebe.sebo_izleme.delete']));
ok('menü: Operasyon Fişleri grubunda SEBO İzleme; 3B ikon var', isset(nav_muhasebe_gruplari()['operasyon_fis'][2]['sebo_izleme.php']) && is_file($ROOT . '/assets/nav-icons/3d/sebo_izleme.png'));

echo "\n=== 8. Statik değişmezler ===\n";
$kod = static fn(string $f): string => (string)preg_replace(['~//[^\n]*~', '~/\*.*?\*/~s'], '', (string)file_get_contents($ROOT . '/' . $f));
foreach (['sebo_izleme.php', 'sebo_izleme_kaydet.php', 'config/sebo_izleme_core.php'] as $f) {
    ok("$f: Firebird adaptörünü yüklemez (sitede Firebird yok)", !preg_match('~(require|include)(_once)?[^;]*sebo_firebird~', $kod($f)) && !preg_match('~SeboPdoOkuyucu|sebo_dsn\s*\(~', $kod($f)));
}
$sayfaKod = $kod('sebo_izleme.php');
$ucKod = $kod('sebo_izleme_kaydet.php');
$cekKod = $kod('config/sebo_izleme_core.php');
ok('sayfa: yalnız GET ($_POST yok), kapı muhasebe_sayfa_can(\'sebo_izleme\')', !str_contains($sayfaKod, '$_POST') && str_contains($sayfaKod, "if (!muhasebe_sayfa_can('sebo_izleme')) { forbidden(); }"));
ok('uç: POST + csrf_check kapılardan ve yazmadan ÖNCE; aynı sayfa kapısı + sebo_izleme_yaz_can', strpos($ucKod, "!== 'POST'") < strpos($ucKod, 'csrf_check(') && strpos($ucKod, 'csrf_check(') < strpos($ucKod, "muhasebe_sayfa_can('sebo_izleme')")
    && strpos($ucKod, "muhasebe_sayfa_can('sebo_izleme')") < strpos($ucKod, 'sebo_izleme_yaz_can()') && strpos($ucKod, 'sebo_izleme_yaz_can()') < strpos($ucKod, 'sebo_izleme_aciklama_kaydet('));
ok('çekirdek: yazım yalnız açıklama tablosu + fiş durumu (sebo_gonderim_durum_yaz); ayna / kuyruk / kart tablolarına YAZMAZ',
    preg_match_all('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?([a-z_]+)/i', $cekKod, $m) > 0 && array_unique($m[2]) === ['sebo_izleme_aciklama'] && str_contains($cekKod, 'sebo_gonderim_durum_yaz('));
ok('çekirdek: yazanlar audit_log_event çağırır; açıklama tr_buyuk ile', substr_count($cekKod, "audit_log_event('sebo_") === 3 && str_contains($cekKod, 'tr_buyuk('));
ok('sw.js: sebo_izleme*.php önbelleğe alınmaz (sebo_ deseni)', str_contains((string)file_get_contents($ROOT . '/sw.js'), '/\/sebo_[a-z_]*\.php(\/|$)/'));
ok('migrate.php: Faz 4 durum satırı (✓/✗)', str_contains((string)file_get_contents($ROOT . '/migrate.php'), 'sebo_izleme_hazir($pdo)'));

siparis_test_bitir();
