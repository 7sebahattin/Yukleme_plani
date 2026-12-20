<?php
// =========================================================
// scripts/sebo_kopru_arayuz_smoke.php — SEBO Köprü programı (tools/sebo_kopru/kopru_arayuz.ps1 + SeboKopru.vbs)
//
// 1) Statik: dosya biçimi (UTF-8 BOM, PowerShell 5.1'de olmayan işleçler yok, VBS ASCII), güvenlik kuralları
//    (sırlar DPAPI + ortam değişkeni, ayar.php'ye sır yazılmaz, şifre PBKDF2, Firebird'e yazma yolu yok).
// 2) Dinamik: pwsh bulunursa (PATH ya da SEBO_PWSH) arayüzsüz fonksiyonlar scripts/_sebo_kopru_arayuz_testi.ps1 ile
//    gerçekten çalıştırılır (PowerShell'in yazdığı ayar.php'yi ajan PHP'si okur). pwsh yoksa bu bölüm ATLANIR (söylenir).
// Çalıştır: php scripts/sebo_kopru_arayuz_smoke.php
// =========================================================
declare(strict_types=1);

$ROOT = dirname(__DIR__);
$gecti = 0; $kaldi = 0;
function ok(string $ad, bool $k, string $ek = ''): void
{
    global $gecti, $kaldi;
    if ($k) { $gecti++; echo "PASS $ad\n"; } else { $kaldi++; echo "FAIL $ad" . ($ek !== '' ? " — $ek" : '') . "\n"; }
}

$ps = (string)file_get_contents($ROOT . '/tools/sebo_kopru/kopru_arayuz.ps1');
$vbs = (string)file_get_contents($ROOT . '/tools/sebo_kopru/SeboKopru.vbs');
$govde = substr($ps, 3);

// --- biçim ---
ok('ps1 UTF-8 BOM ile başlar (Windows PowerShell 5.1 Türkçe metni doğru okusun)', str_starts_with($ps, "\xEF\xBB\xBF"));
ok('ps1 geçerli UTF-8', mb_check_encoding($ps, 'UTF-8'));
$kod = preg_replace("/'[^'\\n]*'|\"[^\"\\n]*\"|#[^\\n]*/", '', $govde);   // dize ve yorumlar dışı
ok('ps1: PowerShell 7\'ye özgü işleç yok (?? ?. && || üçlü)', !preg_match('/\?\?|\?\.|&&|\|\||\s\?\s[^:]+\s:\s/', (string)$kod));
ok('VBS yalnız ASCII', !preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $vbs));
ok('VBS: yalnız ps1\'i gizli PowerShell ile açar (-ExecutionPolicy Bypass -WindowStyle Hidden), /arkaplan → -Arkaplan',
    str_contains($vbs, '-ExecutionPolicy Bypass') && str_contains($vbs, '-WindowStyle Hidden') && str_contains($vbs, '"/arkaplan"') && str_contains($vbs, '" -Arkaplan"'));
ok('VBS: zip açılmadan çalıştırılırsa anlaşılır uyarı', str_contains($vbs, 'FileExists(ps1)') && str_contains($vbs, 'MsgBox'));

// --- güvenlik ---
ok('sırlar DPAPI (CurrentUser) ile saklanır', str_contains($ps, 'ProtectedData]::Protect') && str_contains($ps, 'DataProtectionScope]::CurrentUser'));
ok('sırlar ajana yalnız ortam değişkeniyle verilir (şifreli taşınır, süreç açılırken çözülür)',
    str_contains($ps, "\$gizli['SEBO_KOPRU_ANAHTAR'] = [string]\$a.anahtar_k") && str_contains($ps, "\$gizli['SEBO_FB_PASS'] = [string]\$a.pass_k")
    && str_contains($ps, '$psi.EnvironmentVariables[$k] = $v') && str_contains($ps, 'ProtectedData]::Unprotect'));
$phpMetni = substr($ps, (int)strpos($ps, 'function Ayar-Php-Metni'), 1400);
ok('ayar.php metninde anahtar/pass alanı yok', !preg_match("/'(anahtar|pass)'\s*=>/", $phpMetni));
ok('program şifresi PBKDF2 (Rfc2898DeriveBytes) + rastgele tuz; düz metin saklanmaz', str_contains($ps, 'Rfc2898DeriveBytes') && str_contains($ps, 'RNGCryptoServiceProvider') && !preg_match('/\$a\.sifre\s*=/', $ps));
ok('yanlış şifre sınırı (5 deneme → 30 sn bekleme)', str_contains($ps, '$Script:Yanlis -ge 5') && str_contains($ps, 'Interval = 30000'));
ok('ajan kapatma: önce DUR bayrağı, zorla kapatma yalnız onayla/kurulumda', str_contains($ps, "Join-Path \$Script:Veri 'DUR'") && str_contains($ps, 'Zorla kapatılsın mı?'));
ok('program Firebird\'e bağlanmaz/yazmaz (SQL yok; yalnız ajan.php --dene okur)', !preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|isql|gfix|gbak)\b/i', $ps));
ok('indirmeler yalnız php.net, python.org ve nodejs.org (https)', preg_match_all('#https://[^\s\'"]+#', $ps, $m) > 0
    && array_filter($m[0], static fn(string $u): bool => !str_contains($u, '[') && !preg_match('#^https://(downloads\.php\.net|www\.python\.org|asya\.scai\.tr|windows\.php\.net|nodejs\.org)/#', $u)) === [], implode(' ', $m[0] ?? []));
ok('pencere tek kopya (Local mutex); -Arkaplan şifresiz yalnız başlatır', str_contains($ps, "'Local\\SeboKopruArayuz'") && str_contains($ps, 'if ($Arkaplan)'));
ok('test kancası yalnız fonksiyonları yükler', str_contains($ps, "if (\$env:SEBO_KOPRU_ARAYUZ_TEST -eq '1') { return }"));
ok('ajan.php ayar hatasını günlüğe yazar (penceresiz çalışmada görünür)', str_contains((string)file_get_contents($ROOT . '/tools/sebo_kopru/ajan.php'), "ajan_logcu(\$veriKlasoru)('Ayar hatası: '"));
ok('ajan.php canli.json yazar (sır yok)', (function () use ($ROOT): bool {
    $a = (string)file_get_contents($ROOT . '/tools/sebo_kopru/ajan.php');
    return str_contains($a, "'canli.json'") && !preg_match('/canliYaz\([^)]*(anahtar|pass)/', $a);
})());
ok('kopru_lib: SEBO_KOPRU_ANAHTAR / SEBO_FB_PASS ortamdan okunur', (function () use ($ROOT): bool {
    $l = (string)file_get_contents($ROOT . '/tools/sebo_kopru/kopru_lib.php');
    return str_contains($l, "getenv('SEBO_KOPRU_ANAHTAR')") && str_contains($l, "'SEBO_FB_PASS' => getenv('SEBO_FB_PASS')");
})());

// --- donma önleme (v651: pencere "Yanıt Vermiyor"da kalıyordu) ---
$fn = static function (string $ad) use ($ps): string {
    $i = strpos($ps, 'function ' . $ad . ' ');
    if ($i === false) { $i = strpos($ps, 'function ' . $ad . '('); }
    if ($i === false) { return ''; }
    $j = strpos($ps, "\n    function ", $i + 10);
    return substr($ps, $i, ($j === false ? 4000 : $j - $i));
};
$yen = $fn('Calistir-Yenile'); $bas = $fn('Baslat-Dugmesi'); $dur = $fn('Durdur-Dugmesi');
ok('Calistir-Yenile (2 sn\'de bir) dosya yolu denetlemez (Hazir-Mi çağırmaz) ve modal pencere açmaz',
    $yen !== '' && !str_contains($yen, 'Hazir-Mi') && !str_contains($yen, 'Mesaj ('), mb_substr($yen, 0, 200));
ok('Başlat ve Durdur pencereyi bekletmez (Start-Sleep / Ajan-Durdur-Bekle yok)',
    $bas !== '' && $dur !== '' && !preg_match('/Start-Sleep|Ajan-Durdur-Bekle/', $bas . $dur));
ok('Durdur bekleme durumunu zamanlayıcıya bırakır; 20 sn sonra bir kez zorla kapatmayı sorar',
    str_contains($dur, '$Script:Durdurma = @{') && str_contains($yen, 'TotalSeconds -gt 20') && str_contains($yen, 'soruldu'));
ok('zamanlayıcı yeniden girişe kapalı ve hatayı günlüğe yazar',
    str_contains($ps, 'if ($Script:Yenileniyor) { return }') && str_contains($ps, "Gunluk ('Yenileme hatası: '"));
ok('düğmeler Guvenli sarmalayıcısıyla (hata pencereyi düşürmez)',
    str_contains($ps, "Guvenli { [void](Baslat-Dugmesi) } 'Başlat'") && str_contains($ps, "Guvenli { Durdur-Dugmesi \$false } 'Durdur'") && str_contains($ps, "Guvenli { Durdur-Dugmesi \$true } 'Yeniden başlat'"));
ok('program günlüğü (arayuz.log) + ekranda göster seçeneği', str_contains($ps, "'arayuz.log'") && str_contains($ps, 'Program günlüğünü göster'));
ok('donma bekçisi: ayrı iş parçacığı + nabız zamanlayıcısı + adım işaretleri',
    str_contains($ps, '$Script:NobetIsi') && str_contains($ps, 'DONMA: pencere') && str_contains($ps, '$nabiz.Interval = 1000') && substr_count($ps, 'Asama \'') >= 6);
ok('v652: sır çözme (DPAPI) ve süreç açılışı pencere iş parçacığında DEĞİL (Surec-Arkada); her adım süresiyle günlüğe',
    str_contains($bas, 'Surec-Arkada (Ajan-Tanimi') && !str_contains($bas, 'Ajan-Baslat') && str_contains($fn('Php-Calistir'), 'Surec-Arkada')
    && !str_contains($fn('Php-Calistir'), 'Process]::Start') && str_contains($ps, "sırlar çözüldü (' + \$sw.ElapsedMilliseconds") && str_contains($yen, 'Surec-Bitti $bi'));
ok('v652: Arka plana al başlatmanın bitmesini pencereyi dondurmadan bekler (DoEvents)',
    str_contains($ps, 'function Baslatma-Bekle') && str_contains($ps, '[Windows.Forms.Application]::DoEvents()') && str_contains($ps, 'Baslatma-Bekle 60'));
ok('ağdaki Firebird istemcisi yerel klasöre kopyalanır', str_contains($ps, 'function Fbclient-Yerellestir') && substr_count($ps, 'Fbclient-Yerellestir $') >= 2);

// --- v683: 4 · WhatsApp sekmesi (dinleyici; SEBO ajanından bağımsız) ---
ok('v683: "4 · WhatsApp" sekmesi + Kur/güncelle, Başlat/Durdur/Yeniden başlat', str_contains($ps, "'  4 · WhatsApp  '") && str_contains($ps, "'Kur / güncelle'") && str_contains($ps, 'function Wa-Baslat-Dugmesi') && str_contains($ps, 'function Wa-Durdur-Dugmesi'));
ok('v683: dinleyici anahtarı DPAPI ile saklanır, sürece şifreli verilir (düz ortamda yok)', str_contains($ps, '$yeni.wa_anahtar_k = Gizle $an') && str_contains($ps, 'gizli = @{ WA_DINLEYICI_ANAHTAR = [string]$a.wa_anahtar_k }') && !preg_match('/WA_DINLEYICI_ANAHTAR\s*=\s*\(?Ac\b/', $ps));
ok('v683: Node.js zip SHA-256 (SHASUMS256.txt) ile doğrulanır, LTS seçilir', str_contains($ps, "SHASUMS256.txt") && str_contains($ps, 'SHA256]::Create()') && str_contains($ps, "https://nodejs.org/dist/index.json"));
ok('v683: Node/dinleyici/oturum Veri altında; güncellemede silinen program\\ klasörüne KURULMAZ', str_contains($ps, "\$Script:NodeDir  = Join-Path \$Script:Veri 'node'") && str_contains($ps, "\$Script:WaDir    = Join-Path \$Script:Veri 'wa'") && str_contains($ps, 'calisma = $Script:WaDir'));
ok('v683: eşitleme node_modules / veri / chrome klasörlerini silmez (yalnız lib yenilenir)', (function () use ($fn): bool { $f = $fn('Wa-Program-Esitle'); return $f !== '' && !preg_match("/Remove-Item[^\n]*(node_modules|'veri'|'chrome')/", $f) && str_contains($f, "Join-Path \$Script:WaDir 'lib'"); })());
ok('v683: durdurma = wa.dur bayrağı; zorla kapatmada yalnız Veri\\wa\\chrome altındaki Chrome kapanır', str_contains($ps, "Wa-Dosya 'wa.dur'") && str_contains($ps, 'function Wa-Chrome-Temizle') && str_contains($ps, '$y.StartsWith($c, [StringComparison]::OrdinalIgnoreCase)'));
ok('v683: -Arkaplan ajanı ve dinleyiciyi AYRI ayarla başlatır; açılış kısayolu ikisinden biri işaretliyse', str_contains($ps, '$a.oto_baslat -and -not (Hazir-Mi $a)') && str_contains($ps, '$a.wa_oto -and -not (Wa-Hazir-Mi $a)') && str_contains($ps, 'if ($a.oto_baslat -or $a.wa_oto) { Kisayol-Yaz $oto'));
ok('v683: şifre sıfırlamada dinleyici durur, anahtarı silinir (adres/oto korunur)', str_contains($ps, '[void](Wa-Durdur-Bekle 10 $true)') && str_contains($ps, "'oto_baslat', 'wa_site', 'wa_oto')"));
ok('v684 (paket 1.14.0): yarım kalmış Chrome klasörü (chrome.exe yok) silinip yeniden indirilir, başarısızsa bir kez daha denenir; silme yalnız Veri\\wa\\chrome', str_contains($ps, 'Yarım kalmış Chrome klasörü bulundu') && str_contains($ps, "\$cDir = Join-Path \$WaDir 'chrome'")
    && substr_count($ps, "Npm 'exec --no -- puppeteer browsers install chrome'") === 2 && !preg_match('/Remove-Item -LiteralPath (?!\$cDir|\$NodeDir|\$gecici)[^\n]*chrome/i', $ps) && str_contains($ps, 'İkinci deneme de başarısız'));
ok('v684 (paket 1.14.0): npm her zaman çıkış kodunu, süresini ve çıktısını (yoksa "(çıktı yok)") günlüğe yazar; zaman aşımı da yazılır', str_contains($ps, "Yaz ('npm bitti: çıkış kodu ' + \$p.ExitCode") && str_contains($ps, "Yaz '(çıktı yok)'") && str_contains($ps, "dakikada bitmedi, durduruldu."));
ok('v684 (paket 1.14.0): indirme olmazsa bilgisayardaki Chrome/Edge kullanılır (WA_DINLEYICI_CHROME yalnız kendi Chrome yokken); ikisi de yoksa açık hata', str_contains($ps, 'function Wa-Sistem-Tarayici') && str_contains($ps, "Microsoft\\Edge\\Application\\msedge.exe") && str_contains($ps, "Google\\Chrome\\Application\\chrome.exe")
    && str_contains($ps, 'if (-not (Wa-Kendi-Chrome-Var)) { $st = Wa-Sistem-Tarayici; if ($st) { $ortam.WA_DINLEYICI_CHROME = $st } }') && str_contains($ps, 'bilgisayardaki tarayıcı kullanılacak') && str_contains($ps, 'bilgisayarda Chrome/Edge bulunamadı')
    && str_contains((string)file_get_contents($ROOT . '/tools/wa_dinleyici/dinleyici.js'), 'process.env.WA_DINLEYICI_CHROME'));
ok('v684: zorla durdurmada yalnız kendi chrome klasörümüzdeki ya da bizim oturum klasörümüzü (veri\\oturum) kullanan Chrome/Edge süreçleri kapanır (kullanıcının kendi pencerelerine dokunulmaz)', (function () use ($fn): bool { $f = $fn('Wa-Chrome-Temizle'); return $f !== '' && str_contains($f, "Join-Path \$Script:WaDir 'chrome'") && str_contains($f, 'StartsWith($c')
    && str_contains($f, "Join-Path (Join-Path \$Script:WaDir 'veri') 'oturum'") && str_contains($f, "Name='msedge.exe'") && str_contains($f, '$_.CommandLine.IndexOf($o') && !preg_match('/Stop-Process -Name/i', $f); })());
ok('v683: paket dinleyici dosyalarını taşır (program/wa_dinleyici)', (function () use ($ROOT): bool {
    require_once $ROOT . '/config/sebo_kopru_core.php';
    $d = sebo_ajan_paket_dosyalari();
    return isset($d['SeboKopru/program/wa_dinleyici/dinleyici.js'], $d['SeboKopru/program/wa_dinleyici/package.json'], $d['SeboKopru/program/wa_dinleyici/lib/site.js']) && !preg_grep('#node_modules|ayar\.json$|/veri/#', array_keys($d));
})());

// --- dinamik (pwsh) ---
$pwsh = (string)(getenv('SEBO_PWSH') ?: '');
if ($pwsh === '') { $w = trim((string)shell_exec('command -v pwsh 2>/dev/null')); if ($w !== '') $pwsh = $w; }
if ($pwsh === '' || !is_executable($pwsh)) {
    echo "SKIP dinamik PowerShell testleri: pwsh bulunamadı (SEBO_PWSH=/yol/pwsh ile çalıştırın)\n";
} else {
    $veri = sys_get_temp_dir() . '/sebo_arayuz_' . getmypid();
    @mkdir($veri, 0700, true);
    $cmd = escapeshellarg($pwsh) . ' -NoProfile -NonInteractive -File ' . escapeshellarg(__DIR__ . '/_sebo_kopru_arayuz_testi.ps1')
        . ' -Veri ' . escapeshellarg($veri) . ' -Php ' . escapeshellarg(PHP_BINARY) . ' 2>&1';
    $cikti = (string)shell_exec($cmd);
    $sayi = 0;
    foreach (preg_split('/\r?\n/', $cikti) as $s) {
        if (str_starts_with($s, 'PASS ')) { ok('[ps] ' . substr($s, 5), true); $sayi++; }
        elseif (str_starts_with($s, 'FAIL ')) { ok('[ps] ' . substr($s, 5), false); $sayi++; }
    }
    ok('PowerShell testleri çalıştı (≥ 57 kontrol)', $sayi >= 57, $sayi . ' kontrol; çıktı: ' . mb_substr($cikti, 0, 800));
    exec('rm -rf ' . escapeshellarg($veri));
}

echo "\n$gecti geçti, $kaldi kaldı\n";
exit($kaldi > 0 ? 1 : 0);
