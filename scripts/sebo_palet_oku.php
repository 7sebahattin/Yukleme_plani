<?php
// =========================================================
// scripts/sebo_palet_oku.php — SEBO Firebird'den palet fişini SALT-OKUNUR okur (Faz 0; yön: SEBO → Yukleme_plani)
//
//   php scripts/sebo_palet_oku.php --belge=11726 --dogrula   # 11726 kabul kontrolü (REF 12073 / 12110 / 160 / 643 / 69 / 574)
//   php scripts/sebo_palet_oku.php --belge=11726             # başlık + detay dökümü
//   php scripts/sebo_palet_oku.php --sema                    # bağlantı bilgisi + okuma sözleşmesindeki tabloların kolon/tetikleyicileri
//   php scripts/sebo_palet_oku.php --kesif --belge=11726     # detay→başlık bağ kolonu şemada yoksa adayları SAYAR (tahmin etmez)
//   --json  makine okunur çıktı
//
// Bağlantı: ortam değişkenleri (SEBO_FB_*) ya da repo DIŞINDAKİ SEBO_CONFIG dosyası — bkz. docs/SEBO_FAZ0_TEKNIK.md.
// Çıkış kodu: 0 = tamam · 1 = doğrulama farkı · 2 = ortam eksik (ayar / sürücü) · 3 = bağlantı / sorgu hatası
// Firebird'e DML/DDL çalıştırmaz; MySQL'e bağlanmaz.
// =========================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/sebo_firebird.php';

/** Sahibin verdiği 11726 kabul değerleri (docs/SEBO_FIREBIRD_YOL_HARITASI.md, Faz 0/Faz 2). */
const SEBO_11726_BEKLENEN = [
    'baslik_ref' => '12073',
    'detaylar'   => ['12110' => ['ADET' => 160, 'DARALI' => 643, 'DARA' => 69, 'SAFI' => 574]],
];

$opt = getopt('', ['belge:', 'dogrula', 'sema', 'kesif', 'json', 'yardim']);
if (isset($opt['yardim'])) { echo preg_replace('/^\/\/ ?/m', '', implode("\n", array_slice(file(__FILE__, FILE_IGNORE_NEW_LINES), 2, 11))), "\n"; exit(0); }
$json  = isset($opt['json']);
$belge = (string)($opt['belge'] ?? '11726');

$cikti = ['komut' => 'sebo_palet_oku', 'yon' => 'sebo_to_mysql (salt-okunur)'];
$bitir = static function (int $kod, array $cikti) use ($json): never {
    if ($json) echo json_encode($cikti, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit($kod);
};
$yaz = static function (string $s) use ($json): void { if (!$json) echo $s, "\n"; };

try {
    $ayar = sebo_ayar_yukle();
} catch (SeboHata $e) {
    $cikti['durum'] = 'ortam_eksik'; $cikti['hata'] = $e->getMessage();
    $yaz('ORTAM EKSİK: ' . $e->getMessage());
    $yaz('  SEBO_FB_DB + SEBO_FB_USER (+ SEBO_FB_PASS) ortam değişkenlerini ya da repo dışındaki SEBO_CONFIG dosyasını tanımlayın.');
    $bitir(2, $cikti);
}
if (!SeboPdoOkuyucu::surucuVar()) {
    $cikti['durum'] = 'ortam_eksik'; $cikti['hata'] = 'pdo_firebird yok';
    $yaz('ORTAM EKSİK: pdo_firebird eklentisi yüklü değil (Linux: php8.x-interbase · Windows: extension=pdo_firebird + fbclient.dll).');
    $bitir(2, $cikti);
}
$cikti['ayar'] = sebo_ayar_ozet($ayar);
$a = new SeboPdoOkuyucu($ayar);

try {
    $bilgi = $a->baglantiBilgisi();
    $cikti['baglanti'] = $bilgi;
    $yaz(sprintf('Bağlantı: %s · motor %s · DB karakter seti %s · bağlantı %s · kaynak %s · sürücü salt-okunur tx: %s',
        $cikti['ayar']['mod'], $bilgi['motor_surumu'], $bilgi['db_karakter_seti'] ?: '(NONE)', $bilgi['baglanti_charset'],
        $bilgi['kaynak_charset'] ?: '-', $bilgi['surucu_salt_okunur'] ? 'evet (PHP≥8.4)' : 'hayır (PHP<8.4; bekçi + salt-okunur kullanıcı/kopya)'));

    if (isset($opt['sema'])) {
        $cikti['sema'] = [];
        foreach (SEBO_OKUNABILIR_TABLOLAR as $t) {
            $kol = $a->tabloKolonlari($t);
            $cikti['sema'][$t] = ['kolonlar' => $kol, 'tetikleyiciler' => $kol ? $a->tabloTetikleyicileri($t) : []];
            $yaz("\n== $t " . ($kol ? '(' . count($kol) . ' kolon)' : '— YOK'));
            foreach ($kol as $k) $yaz(sprintf('   %-28s %-22s %-10s %s', $k['ad'], $k['tip'], $k['charset'] ?? '', $k['bos_olabilir'] ? '' : 'NOT NULL'));
            foreach ($cikti['sema'][$t]['tetikleyiciler'] as $tr) $yaz(sprintf('   ⚙ %-26s %-14s %s', $tr['ad'], $tr['tip'], $tr['aktif'] ? '' : '(pasif)'));
        }
        $fk = $a->yabanciAnahtarKolonu('IHRACATPALETDETAY', 'IHRACATPALET');
        $cikti['palet_detay_fk'] = $fk;
        $yaz("\nIHRACATPALETDETAY → IHRACATPALET yabancı anahtar: " . ($fk ?? 'şemada YOK (bkz. --kesif)'));
        $bitir(0, $cikti);
    }

    if (isset($opt['kesif'])) {
        $basliklar = $a->paletFisleri($belge);
        $cikti['basliklar'] = $basliklar;
        if (count($basliklar) !== 1) {
            $yaz("Keşif için tek başlık gerekli; BELGE_NO=$belge için " . count($basliklar) . ' başlık bulundu.');
            $bitir(1, $cikti);
        }
        $ref = (string)$basliklar[0]['REF'];
        $adaylar = [];
        foreach ($a->tabloKolonlari('IHRACATPALETDETAY') as $k) {
            if (!preg_match('/^(SMALLINT|INTEGER|BIGINT|NUMERIC\(\d+,0\))$/', $k['tip']) || $k['ad'] === 'REF') continue;
            $n = $a->satirSay('IHRACATPALETDETAY', $k['ad'], $ref);
            if ($n > 0) $adaylar[$k['ad']] = $n;
        }
        $cikti['bag_adaylari'] = $adaylar;
        $yaz("Başlık REF $ref değerini taşıyan IHRACATPALETDETAY kolonları (aday; ONAY GEREKİR):");
        foreach ($adaylar as $k => $n) $yaz("   $k → $n satır");
        if (!$adaylar) $yaz('   (aday yok)');
        $yaz('Doğru kolonu SEBO ekranı/belgesiyle teyit edip SEBO_PALET_DETAY_BAG ile verin; adaptör tahmin etmez.');
        $bitir(0, $cikti);
    }

    $fis = sebo_palet_fisi_oku($a, $belge, $ayar['palet_detay_bag']);
    $cikti['fis'] = $fis;
    $yaz("\nBELGE_NO $belge · detay bağı: {$fis['bag']['kolon']} ({$fis['bag']['kaynak']}) · " . count($fis['basliklar']) . ' başlık');
    foreach ($fis['basliklar'] as $b) {
        $yaz('  BAŞLIK ' . json_encode(array_map(static fn($v) => is_string($v) ? rtrim($v) : $v, $b), JSON_UNESCAPED_UNICODE));
        foreach ($fis['detaylar'][(string)$b['REF']] ?? [] as $d) {
            $yaz('    DETAY ' . json_encode(array_map(static fn($v) => is_string($v) ? rtrim($v) : $v, $d), JSON_UNESCAPED_UNICODE));
        }
    }

    if (isset($opt['dogrula'])) {
        if ($belge !== '11726') { $yaz('--dogrula yalnız 11726 kabul değerlerini bilir.'); $bitir(2, $cikti); }
        $sonuc = sebo_palet_dogrula($fis, SEBO_11726_BEKLENEN);
        $cikti['dogrulama'] = $sonuc;
        $hata = 0;
        $yaz("\nDoğrulama (11726):");
        foreach ($sonuc as $s) {
            $yaz(sprintf('  %s %-22s beklenen=%-8s gerçek=%s', $s['ok'] ? '✓' : '✗', $s['kontrol'], $s['beklenen'], $s['gercek']));
            if (!$s['ok']) $hata++;
        }
        $cikti['durum'] = $hata ? 'fark' : 'gecti';
        $yaz($hata ? "SONUÇ: $hata fark ✗" : 'SONUÇ: 11726 bire bir doğrulandı ✓');
        $bitir($hata ? 1 : 0, $cikti);
    }
    $cikti['durum'] = 'okundu';
    $bitir(0, $cikti);
} catch (SeboHata $e) {
    $cikti['durum'] = 'hata';
    $cikti['hata'] = ['kategori' => $e->kategori, 'isc' => $e->iscKodu, 'sqlcode' => $e->sqlKodu, 'tekrar_denenebilir' => $e->yenidenDenenebilir, 'mesaj' => $e->getMessage()];
    $yaz("HATA [{$e->kategori}" . ($e->iscKodu ? " · ISC {$e->iscKodu}" : '') . ($e->sqlKodu ? " · SQLCODE {$e->sqlKodu}" : '') . '] ' . $e->getMessage());
    $bitir(in_array($e->kategori, [SeboHata::AYAR, SeboHata::SURUCU], true) ? 2 : 3, $cikti);
}
