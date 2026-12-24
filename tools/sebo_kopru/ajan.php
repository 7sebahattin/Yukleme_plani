<?php
// =========================================================
// tools/sebo_kopru/ajan.php — SEBO köprü ajanı (komut satırı; Windows'ta SEBO Köprü programı php-win.exe ile PENCERESİZ başlatır)
//
//   php ajan.php                 sürekli çalış (tek kopya; DUR bayrağı ya da site "dur" komutu yönetir)
//   php ajan.php --bir-kez       tek tur çalış ve çık
//   php ajan.php --dene          Firebird bağlantısını + site imzasını dene (veri göndermez, yalnız nabız)
//   php ajan.php --durdur        çalışan ajanı durdur (DUR bayrağı bırakır; ≤ 2 sn içinde çıkar)
//   php ajan.php --durum         çalışıyor mu, son günlük satırları
//   --ayar=YOL                   ayar dosyası (varsayılan: SEBO_KOPRU_AYAR ya da %LOCALAPPDATA%\SeboKopru\ayar.php)
// Çıkış kodları: 0 tamam · 2 ayar eksik/hatalı · 3 Firebird/site hatası · 4 zaten çalışıyor.
// =========================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/kopru_lib.php';

$secenek = getopt('', ['ayar:', 'bir-kez', 'dene', 'durdur', 'durum', 'yardim']);
if (isset($secenek['yardim'])) {
    echo "Kullanım: php ajan.php [--ayar=YOL] [--bir-kez | --dene | --durdur | --durum]\n";
    exit(0);
}
$ayarDosyasi = (string)($secenek['ayar'] ?? ajan_varsayilan_ayar());
$veriKlasoru = dirname($ayarDosyasi);
$yaz = static function (string $m): void { fwrite(STDOUT, $m . PHP_EOL); };

// --- yalnız yerel dosya işlemleri (ayar gerekmez) ---------------------------
if (isset($secenek['durdur'])) {
    @file_put_contents($veriKlasoru . DIRECTORY_SEPARATOR . 'DUR', date('c'));
    $yaz('Durdurma bayrağı bırakıldı; ajan en geç birkaç saniye içinde kapanır.');
    exit(0);
}
if (isset($secenek['durum'])) {
    $pid = @file_get_contents($veriKlasoru . DIRECTORY_SEPARATOR . 'ajan.pid');
    $k = @fopen($veriKlasoru . DIRECTORY_SEPARATOR . 'ajan.kilit', 'c');
    $calisiyor = $k && !flock($k, LOCK_EX | LOCK_NB);
    $yaz($calisiyor ? 'Ajan ÇALIŞIYOR (pid ' . trim((string)$pid) . ').' : 'Ajan çalışmıyor.');
    $log = @file($veriKlasoru . DIRECTORY_SEPARATOR . 'ajan.log', FILE_IGNORE_NEW_LINES) ?: [];
    foreach (array_slice($log, -15) as $s) $yaz('  ' . $s);
    exit(0);
}

try {
    $ayar = ajan_ayar_yukle($ayarDosyasi);
} catch (SeboHata $e) {
    fwrite(STDERR, 'Ayar: ' . $e->getMessage() . PHP_EOL);
    if (is_dir($veriKlasoru)) ajan_logcu($veriKlasoru)('Ayar hatası: ' . $e->getMessage());   // penceresiz çalışmada görünsün
    exit(2);
}
$log = ajan_logcu($ayar['veri_klasoru']);
$durum = new AjanDurum($ayar['veri_klasoru'] . DIRECTORY_SEPARATOR . 'durum.json');
$okuyucu = new SeboPdoOkuyucu($ayar['fb']);
// Faz 3: yazıcı (modül başına: palet fişi / araç yükleme) yalnız sitede gönderim açık + hedef veritabanı adı bu ajanın FDB adıyla aynı + kuyrukta iş varsa açılır.
$dbAdi = SeboPaletYazici::dbAdi($ayar['fb']);
$ajan = new KopruAjani($ayar['anahtar'], $okuyucu, ajan_http_gonderici($ayar['site_url'], $ayar['ca_dosyasi']), $durum, null, $log,
    $dbAdi, static fn(string $modul = 'palet_fisi'): SeboYazici => ajan_yazici($modul, $ayar['fb']));

if (isset($secenek['dene'])) {
    try {
        $b = $okuyucu->baglantiBilgisi();
        $yaz('Firebird: TAMAM (' . ($b['motor_surumu'] ?? '?') . ', ' . ($b['db_karakter_seti'] ?? '?') . ') · veritabanı adı: ' . $dbAdi);
        $yaz('Kart sayıları: ' . implode(' · ', array_map(static fn(string $t): string => $t . ' ' . count($okuyucu->kartHam($t)), SEBO_AJAN_TURLER)));
    } catch (SeboHata $e) {
        fwrite(STDERR, 'Firebird: HATA [' . $e->kategori . '] ' . $e->getMessage() . PHP_EOL);
        exit(3);
    }
    try {
        $y = $ajan->istek(['islem' => 'nabiz', 'surum' => SEBO_AJAN_SURUM, 'durum' => ['calisma' => 'dene', 'php' => PHP_VERSION, 'db' => $dbAdi]]);
        $yaz('Site: TAMAM (imza kabul edildi; komut: ' . ($y['komut'] ?? '?') . ')');
        $g = is_array($y['gonderim'] ?? null) ? $y['gonderim'] : [];
        $yaz('SEBO\'ya gönderim: ' . (!empty($g['acik']) ? 'AÇIK (hedef ' . (string)($g['hedef_db'] ?? '') . (sebo_gonderim_db_ayni($dbAdi, (string)($g['hedef_db'] ?? '')) ? ' = bu veritabanı)' : ' ≠ bu veritabanı; YAZILMAZ)') : 'kapalı'));
    } catch (AjanSiteHatasi $e) {
        fwrite(STDERR, 'Site: HATA ' . $e->getMessage() . PHP_EOL);
        exit(3);
    }
    exit(0);
}

// --- tek kopya kilidi ---------------------------------------------------------
$kilit = fopen($ayar['veri_klasoru'] . DIRECTORY_SEPARATOR . 'ajan.kilit', 'c');
if (!$kilit || !flock($kilit, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, 'Ajan zaten çalışıyor.' . PHP_EOL);
    exit(4);
}
$pidDosyasi = $ayar['veri_klasoru'] . DIRECTORY_SEPARATOR . 'ajan.pid';
$durBayragi = $ayar['veri_klasoru'] . DIRECTORY_SEPARATOR . 'DUR';
@unlink($durBayragi);
file_put_contents($pidDosyasi, (string)getmypid());
register_shutdown_function(static function () use ($pidDosyasi): void { @unlink($pidDosyasi); });

// Programın (kopru_arayuz.ps1) Çalıştır ekranı için son turun kısa özeti (sır yok).
$canliDosyasi = $ayar['veri_klasoru'] . DIRECTORY_SEPARATOR . 'canli.json';
$canliYaz = static function (array $v) use ($canliDosyasi): void {
    $v = ['zaman' => date('Y-m-d H:i:s'), 'surum' => SEBO_AJAN_SURUM, 'pid' => getmypid()] + $v;
    $tmp = $canliDosyasi . '.tmp';
    if (@file_put_contents($tmp, (string)json_encode($v, JSON_UNESCAPED_UNICODE)) !== false && !@rename($tmp, $canliDosyasi)) {
        @unlink($canliDosyasi);
        @rename($tmp, $canliDosyasi);
    }
};

$birKez = isset($secenek['bir-kez']);
$log('Ajan başladı (sürüm ' . SEBO_AJAN_SURUM . ', ' . ($birKez ? 'tek tur' : 'sürekli') . ').');
$hataBekleme = 30;
while (true) {
    try {
        $r = $ajan->tur();
        $log('Tur: komut ' . $r['komut'] . ($r['ozet'] ? ' · ' . json_encode($r['ozet'], JSON_UNESCAPED_UNICODE) : ''));
        $bekle = $r['aralik_sn'];
        $hataBekleme = 30;
        $cikisKodu = isset($r['ozet']['hata']) ? 3 : 0;
        $canliYaz(['komut' => $r['komut'], 'hata' => isset($r['ozet']['hata']) ? 'Firebird: ' . $r['ozet']['hata'] : '', 'sonraki_sn' => $bekle]);
    } catch (AjanSiteHatasi $e) {
        $log('Site hatası: ' . $e->getMessage());
        $canliYaz(['komut' => '', 'hata' => 'Site: ' . mb_substr($e->getMessage(), 0, 200), 'sonraki_sn' => $hataBekleme]);
        $bekle = $hataBekleme;
        $hataBekleme = min(600, $hataBekleme * 2);
        $cikisKodu = 3;
    } catch (Throwable $e) {
        $log('Beklenmeyen hata: ' . get_class($e) . ' — ' . mb_substr($e->getMessage(), 0, 300));
        $canliYaz(['komut' => '', 'hata' => 'Beklenmeyen: ' . mb_substr($e->getMessage(), 0, 200), 'sonraki_sn' => $hataBekleme]);
        $bekle = $hataBekleme;
        $hataBekleme = min(600, $hataBekleme * 2);
        $cikisKodu = 3;
    }
    if ($birKez) exit($cikisKodu);
    $hizli = $cikisKodu === 0 ? $ajan->hizliAralik() : 0;
    for ($i = 1; $i <= $bekle; $i++) {
        if (is_file($durBayragi)) {
            @unlink($durBayragi);
            $log('DUR bayrağı görüldü; ajan kapandı.');
            exit(0);
        }
        sleep(1);
        // SEBO'da bir belge değiştiyse ya da sitede yeni iş varsa sıradaki turu bekleme (iki yönde birkaç saniye).
        if ($hizli > 0 && $i % $hizli === 0 && $ajan->hizliBak()) break;
    }
}
