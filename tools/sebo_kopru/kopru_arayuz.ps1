# =========================================================
# tools/sebo_kopru/kopru_arayuz.ps1 — SEBO Köprü programı (Windows; yönetici hakkı GEREKMEZ)
#
# SeboKopru.vbs bu betiği penceresiz PowerShell ile açar. Akış:
#   ilk açılış  → şifre belirle → (program %LOCALAPPDATA%\SeboKopru\uygulama'ya kurulur, masaüstü kısayolu)
#   sonraki     → şifre sor → 1 Kurulum (PHP + Firebird istemcisi) · 2 Ayarlar · 3 Çalıştır · 4 WhatsApp
#   "Arka plana al" → pencere kapanır, ajan (php-win.exe, penceresiz) çalışmaya devam eder;
#   kısayola yeniden basınca şifre sorulur, ajan durdurulup yeniden başlatılabilir.
#   -Arkaplan   → pencere açmadan ajanı ve/veya WhatsApp dinleyicisini başlatır (oturum açılışı kısayolu için).
#   4 WhatsApp  → (v683) WhatsApp dinleyicisi: Node.js + whatsapp-web.js'i bu klasöre kurar, penceresiz çalıştırır;
#                 SEBO ajanından bağımsızdır (biri durmadan diğeri çalışır).
#
# Sırlar (köprü anahtarı + Firebird parolası) Windows DPAPI ile YALNIZ bu Windows kullanıcısı için şifreli
# saklanır (arayuz.json); ayar.php'ye yazılmaz, ajana başlatılırken ortam değişkeniyle verilir. Program şifresi
# PBKDF2 özeti olarak tutulur. Program Firebird'e YAZMAZ; ajan yalnız Faz 3 gönderiminde (site anahtarı açık + hedef db adı = bağlı FDB) yazar.
# PowerShell 5.1 uyumlu yazılmıştır (?? / üçlü işleç YOK). Dosya UTF-8 BOM'lu kalmalıdır.
# =========================================================
param([switch]$Arkaplan)

$ErrorActionPreference = 'Stop'

# --- yollar -----------------------------------------------------------------
$Script:Kaynak   = Split-Path -Parent $PSScriptRoot           # paketin kökü (SeboKopru.vbs + paket.json)
$Script:Veri     = $env:SEBO_KOPRU_VERI
if (-not $Script:Veri) { $Script:Veri = Join-Path $env:LOCALAPPDATA 'SeboKopru' }
$Script:Uygulama = Join-Path $Script:Veri 'uygulama'
$Script:PhpDir   = Join-Path $Script:Veri 'php'
$Script:NodeDir  = Join-Path $Script:Veri 'node'                 # v683: WhatsApp dinleyicisinin Node.js'i
$Script:WaDir    = Join-Path $Script:Veri 'wa'                   # v683: dinleyici + node_modules + oturum (güncellemede silinmez)
$Script:AyarJson = Join-Path $Script:Veri 'arayuz.json'
$Script:AyarPhp  = Join-Path $Script:Veri 'ayar.php'
$Script:Entropi  = [Text.Encoding]::UTF8.GetBytes('SeboKopru/arayuz/1')
$Script:PhpUrl   = 'https://downloads.php.net/~windows/releases/latest/php-8.3-nts-Win32-vs16-{0}-latest.zip'
$Script:VcUrl    = 'https://www.python.org/ftp/python/3.12.8/python-3.12.8-embed-{0}.zip'
$Script:SifreTekrar = 150000

# =========================================================
# Saf yardımcılar (arayüzsüz; scripts/sebo_kopru_arayuz_smoke.ps1 sınar)
# =========================================================

function Ayar-Varsayilan {
    return @{
        surum = 1; sifre_tuz = ''; sifre_ozet = ''; sifre_tekrar = $Script:SifreTekrar
        site_url = ''; anahtar_k = ''; host = 'localhost'; port = '3050'; db = ''; user = ''; pass_k = ''
        fb_istemci = ''; php_mimari = ''; php_surum = ''; php_tamam = $false
        masaustu = $true; oto_baslat = $false
        wa_site = ''; wa_anahtar_k = ''; wa_oto = $false
    }
}

function Ayar-Oku {
    $a = Ayar-Varsayilan
    if (Test-Path -LiteralPath $Script:AyarJson) {
        try {
            $j = [IO.File]::ReadAllText($Script:AyarJson, [Text.Encoding]::UTF8) | ConvertFrom-Json
            foreach ($p in $j.PSObject.Properties) { $a[$p.Name] = $p.Value }
        } catch { }
    }
    return $a
}

function Ayar-Yaz([hashtable]$a) {
    if (-not (Test-Path -LiteralPath $Script:Veri)) { [void](New-Item -ItemType Directory -Path $Script:Veri -Force) }
    $json = $a | ConvertTo-Json -Depth 4
    $tmp = $Script:AyarJson + '.tmp'
    [IO.File]::WriteAllText($tmp, $json, (New-Object Text.UTF8Encoding $false))
    Move-Item -LiteralPath $tmp -Destination $Script:AyarJson -Force
}

function Sifre-Ozet([string]$sifre, [string]$tuzB64, [int]$tekrar) {
    $k = New-Object Security.Cryptography.Rfc2898DeriveBytes($sifre, [Convert]::FromBase64String($tuzB64), $tekrar)
    try { return [Convert]::ToBase64String($k.GetBytes(32)) } finally { $k.Dispose() }
}

function Sifre-Belirle([hashtable]$a, [string]$sifre) {
    $tuz = New-Object byte[] 16
    $rng = New-Object Security.Cryptography.RNGCryptoServiceProvider
    $rng.GetBytes($tuz); $rng.Dispose()
    $a.sifre_tuz = [Convert]::ToBase64String($tuz)
    $a.sifre_tekrar = $Script:SifreTekrar
    $a.sifre_ozet = Sifre-Ozet $sifre $a.sifre_tuz $Script:SifreTekrar
}

function Sifre-Dogru([hashtable]$a, [string]$sifre) {
    if (-not $a.sifre_ozet -or -not $a.sifre_tuz) { return $false }
    $o = Sifre-Ozet $sifre $a.sifre_tuz ([int]$a.sifre_tekrar)
    if ($o.Length -ne $a.sifre_ozet.Length) { return $false }
    $fark = 0
    for ($i = 0; $i -lt $o.Length; $i++) { $fark = $fark -bor ([int][char]$o[$i] -bxor [int][char]$a.sifre_ozet[$i]) }
    return ($fark -eq 0)
}

function Sifre-Kurali([string]$s1, [string]$s2) {
    if ($s1.Length -lt 6) { return 'Şifre en az 6 karakter olmalı.' }
    if ($s1 -ne $s2) { return 'İki şifre aynı değil.' }
    return ''
}

function Gizle([string]$duz) {
    if (-not $duz) { return '' }
    Add-Type -AssemblyName System.Security
    $b = [Security.Cryptography.ProtectedData]::Protect([Text.Encoding]::UTF8.GetBytes($duz), $Script:Entropi, [Security.Cryptography.DataProtectionScope]::CurrentUser)
    return [Convert]::ToBase64String($b)
}

function Ac([string]$gizli) {
    if (-not $gizli) { return '' }
    Add-Type -AssemblyName System.Security
    $b = [Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($gizli), $Script:Entropi, [Security.Cryptography.DataProtectionScope]::CurrentUser)
    return [Text.Encoding]::UTF8.GetString($b)
}

# PHP tek tırnaklı dize (\ ve ' kaçışlı). Satır sonu / denetim karakteri reddedilir.
function Php-Dize([string]$s) {
    if ($s -match '[\x00-\x1F]') { throw 'Değerde satır sonu ya da denetim karakteri olamaz.' }
    return "'" + $s.Replace('\', '\\').Replace("'", "\'") + "'"
}

# ayar.php — SIR İÇERMEZ (anahtar ve parola ajana ortam değişkeniyle verilir).
function Ayar-Php-Metni([hashtable]$a) {
    $satir = @(
        '<?php',
        '// SEBO Köprü programı yazdı — elle değiştirmeyin; programdaki Ayarlar sekmesini kullanın.',
        '// Sır (köprü anahtarı / Firebird parolası) bu dosyada YOKTUR: program ajanı başlatırken verir.',
        'return [',
        "    'site_url' => " + (Php-Dize ([string]$a.site_url)) + ',',
        "    'host'     => " + (Php-Dize ([string]$a.host)) + ',',
        "    'port'     => " + (Php-Dize ([string]$a.port)) + ',',
        "    'db'       => " + (Php-Dize ([string]$a.db)) + ',',
        "    'user'     => " + (Php-Dize ([string]$a.user)) + ',',
        "    'charset'  => 'UTF8',",
        '];'
    )
    return ($satir -join "`r`n") + "`r`n"
}

function Ayar-Php-Yaz([hashtable]$a) {
    [IO.File]::WriteAllText($Script:AyarPhp, (Ayar-Php-Metni $a), (New-Object Text.UTF8Encoding $false))
}

# Ayarlar sekmesindeki alanların denetimi: '' = geçerli, değilse kullanıcıya gösterilecek ilk hata.
function Ayar-Denetle([hashtable]$a) {
    if ($a.site_url -notmatch '^https://[^\s/]+/\S*$') { return 'Site adresi https:// ile başlamalı (ör. https://asya.scai.tr/sebo_kopru.php).' }
    if (-not $a.anahtar_k) { return 'Köprü anahtarı girilmedi (sitede SEBO Eşleme › Köprü › Anahtar üret).' }
    if (-not $a.host) { return 'Firebird sunucusu boş olamaz (aynı makinedeyse: localhost).' }
    if ($a.port -notmatch '^\d{1,5}$' -or [int]$a.port -lt 1 -or [int]$a.port -gt 65535) { return 'Port 1–65535 arasında bir sayı olmalı (genelde 3050).' }
    if (-not $a.db) { return 'Veritabanı dosyası seçilmedi.' }
    if ($a.db.StartsWith('\\')) { return 'Firebird ağ yolunu (\\sunucu\...) kabul etmez: veritabanının bulunduğu makinedeki yolu yazın (ör. D:\SEBO\DATA\ASYAFRESH.FDB) ve Firebird sunucusu alanına o makinenin adını yazın.' }
    if (($a.db + $a.host) -match '[;=]') { return 'Sunucu ve veritabanı yolu ; ya da = içeremez.' }
    if (-not $a.user) { return 'Firebird kullanıcısı boş olamaz (çoğu kurulumda SYSDBA).' }
    if (-not $a.pass_k) { return 'Firebird parolası girilmedi.' }
    return ''
}

function Anahtar-Bicimi([string]$s) {
    $s = $s.Trim()
    if ($s.Length -lt 32 -or $s -match '\s') { return '' }
    return $s
}

# DLL'in işlemci mimarisi (PE başlığı): 'x64' · 'x86' · ''
function Dll-Mimari([string]$yol) {
    try {
        $fs = [IO.File]::Open($yol, 'Open', 'Read', 'ReadWrite')
        try {
            $br = New-Object IO.BinaryReader($fs)
            $fs.Position = 0x3C
            $pe = $br.ReadInt32()
            $fs.Position = $pe
            if ($br.ReadUInt32() -ne 0x00004550) { return '' }
            $m = $br.ReadUInt16()
            if ($m -eq 0x8664) { return 'x64' }
            if ($m -eq 0x14C) { return 'x86' }
            return ''
        } finally { $fs.Close() }
    } catch { return '' }
}

function Paket-Surum([string]$kok) {
    $f = Join-Path $kok 'paket.json'
    if (-not (Test-Path -LiteralPath $f)) { return $null }
    try {
        $j = [IO.File]::ReadAllText($f, [Text.Encoding]::UTF8) | ConvertFrom-Json
        return [version]([string]$j.surum)
    } catch { return $null }
}

function Paket-Site([string]$kok) {
    $f = Join-Path $kok 'paket.json'
    if (-not (Test-Path -LiteralPath $f)) { return '' }
    try { return [string](([IO.File]::ReadAllText($f, [Text.Encoding]::UTF8) | ConvertFrom-Json).site_url) } catch { return '' }
}

function Php-Ini-Metni([string]$phpDir) {
    return (@(
        '; SEBO Köprü programı yazdı (yalnız ajan için gereken eklentiler).',
        '[PHP]',
        ('extension_dir = "' + $phpDir.TrimEnd('\') + '\ext"'),
        'extension=curl',
        'extension=mbstring',
        'extension=openssl',
        'extension=pdo_firebird',
        'memory_limit = 512M',
        'display_errors = Off',
        'log_errors = On',
        ('error_log = "' + (Join-Path $Script:Veri 'php_hata.log') + '"'),
        'default_charset = "UTF-8"',
        'date.timezone = Europe/Istanbul'
    ) -join "`r`n") + "`r`n"
}

# `php -m` çıktısında eksik eklentiler
function Php-Eksik-Eklentiler([string]$cikti) {
    $var = @{}
    foreach ($s in ($cikti -split "`r?`n")) { $var[$s.Trim().ToLowerInvariant()] = $true }
    $eksik = @()
    foreach ($e in @('pdo_firebird', 'curl', 'openssl', 'mbstring')) { if (-not $var.ContainsKey($e)) { $eksik += $e } }
    return ,$eksik
}

# `php -r` çıktısındaki sürüm satırı (başlangıç uyarıları önce gelebilir)
function Php-Surum-Satiri([string]$cikti) {
    foreach ($s in ($cikti -split "`r?`n")) { if ($s.Trim() -match '^\d+\.\d+\.\d+\S*$') { return $s.Trim() } }
    return ''
}

# Ajanın canli.json özeti → ekranda gösterilecek iki satır
function Canli-Metni($c) {
    if ($null -eq $c) { return @('Site komutu: henüz bilinmiyor (ajan ilk turunu bitirmedi).', '') }
    $komut = [string]$c.komut
    if ($komut -eq 'calis') { $k = 'Site komutu: ÇALIŞ — SEBO verisi okunuyor.' }
    elseif ($komut -eq 'dur') { $k = 'Site komutu: DURDURULMUŞ — ajan bağlı ama veri okumuyor. Sitede SEBO Eşleme › Köprü › "Çalıştır"a basın.' }
    else { $k = 'Site komutu: alınamadı.' }
    $t = 'Son tur: ' + [string]$c.zaman
    if ($c.sonraki_sn) { $t += ' · sonraki ≈ ' + [string]$c.sonraki_sn + ' sn' }
    if ($c.hata) { $t += ' · HATA: ' + [string]$c.hata }
    return @($k, $t)
}

# Programın kendi günlüğü (arayuz.log, ≤ 256 KB + bir eski kopya). Sır yazılmaz.
function Gunluk([string]$m) {
    try {
        if (-not (Test-Path -LiteralPath $Script:Veri)) { return }
        $f = Join-Path $Script:Veri 'arayuz.log'
        if ((Test-Path -LiteralPath $f) -and (Get-Item -LiteralPath $f).Length -gt 262144) { Move-Item -LiteralPath $f -Destination ($f + '.1') -Force }
        [IO.File]::AppendAllText($f, (Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' ' + $m + "`r`n", (New-Object Text.UTF8Encoding $false))
    } catch { }
}

# Donma bekçisi: arayüz iş parçacığı nabız ve "şu an ne yapıyor" bilgisini bu tabloya yazar;
# ayrı bir iş parçacığı nabız 6 sn'den uzun gelmezse arayuz.log'a son adımı yazar (pencere donsa bile).
$Script:Nobet = [hashtable]::Synchronized(@{ zaman = [DateTime]::UtcNow.Ticks; asama = 'açılış'; bitti = $false; dosya = '' })
function Asama([string]$ad) { $Script:Nobet.asama = $ad; $Script:Nobet.zaman = [DateTime]::UtcNow.Ticks }
$Script:NobetIsi = {
    param($N)
    $bildirildi = $false
    while (-not $N.bitti) {
        Start-Sleep -Milliseconds 1000
        $gecen = ([DateTime]::UtcNow.Ticks - $N.zaman) / 10000000
        if ($gecen -gt 6 -and -not $bildirildi) {
            $bildirildi = $true
            try { [IO.File]::AppendAllText($N.dosya, (Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' DONMA: pencere ' + [int]$gecen + ' sn yanıt vermiyor; son adım: ' + $N.asama + "`r`n", (New-Object Text.UTF8Encoding $false)) } catch { }
        } elseif ($gecen -le 6 -and $bildirildi) {
            $bildirildi = $false
            try { [IO.File]::AppendAllText($N.dosya, (Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' Pencere yeniden yanıt veriyor (son adım: ' + $N.asama + ").`r`n", (New-Object Text.UTF8Encoding $false)) } catch { }
        }
    }
}

# \\sunucu\pay yolu ya da ağ sürücüsü (Z:) mi? Ağ yolları yavaş/erişilemez olabilir: periyodik denetimde kullanılmaz.
function Ag-Yolu-Mu([string]$yol) {
    if (-not $yol) { return $false }
    if ($yol.StartsWith('\\')) { return $true }
    if ($yol -match '^([A-Za-z]):') {
        try { return ((New-Object IO.DriveInfo($Matches[1])).DriveType -eq [IO.DriveType]::Network) } catch { return $false }
    }
    return $false
}

# =========================================================
# Sistem yardımcıları (Windows)
# =========================================================

function Sistem32 {
    if ([Environment]::Is64BitProcess) { return (Join-Path $env:SystemRoot 'System32') }
    if ([Environment]::Is64BitOperatingSystem) { return (Join-Path $env:SystemRoot 'Sysnative') }
    return (Join-Path $env:SystemRoot 'System32')
}

function Sistem32-x86 {
    if ([Environment]::Is64BitOperatingSystem) { return (Join-Path $env:SystemRoot 'SysWOW64') }
    return (Join-Path $env:SystemRoot 'System32')
}

# Sunucudaki Firebird istemcisini (fbclient.dll) arar; 64 bit olan öne alınır.
function Fbclient-Ara {
    $kokler = New-Object System.Collections.ArrayList
    foreach ($anahtar in @('HKLM:\SOFTWARE\Firebird Project\Firebird Server\Instances', 'HKLM:\SOFTWARE\WOW6432Node\Firebird Project\Firebird Server\Instances')) {
        try { $v = (Get-ItemProperty -Path $anahtar -ErrorAction Stop).DefaultInstance; if ($v) { [void]$kokler.Add([string]$v) } } catch { }
    }
    try {
        Get-ChildItem 'HKLM:\SYSTEM\CurrentControlSet\Services' -ErrorAction Stop | Where-Object { $_.PSChildName -like 'Firebird*' } | ForEach-Object {
            $ip = [string](Get-ItemProperty -Path $_.PSPath -ErrorAction SilentlyContinue).ImagePath
            if ($ip -match '^\s*"?([^"]+\\)[^\\"]+\.exe') { [void]$kokler.Add($Matches[1]); [void]$kokler.Add((Split-Path -Parent ($Matches[1].TrimEnd('\')))) }
        }
    } catch { }
    foreach ($pf in @($env:ProgramFiles, ${env:ProgramFiles(x86)}, $env:ProgramW6432)) {
        if ($pf -and (Test-Path -LiteralPath (Join-Path $pf 'Firebird'))) {
            Get-ChildItem -LiteralPath (Join-Path $pf 'Firebird') -Directory -ErrorAction SilentlyContinue | ForEach-Object { [void]$kokler.Add($_.FullName) }
        }
    }
    $adaylar = New-Object System.Collections.ArrayList
    foreach ($k in $kokler) {
        foreach ($alt in @('', 'bin')) {
            $f = Join-Path (Join-Path $k $alt) 'fbclient.dll'
            if ((Test-Path -LiteralPath $f) -and -not ($adaylar -contains $f)) { [void]$adaylar.Add($f) }
        }
    }
    foreach ($s in @((Sistem32), (Sistem32-x86))) {
        $f = Join-Path $s 'fbclient.dll'
        if ((Test-Path -LiteralPath $f) -and -not ($adaylar -contains $f)) { [void]$adaylar.Add($f) }
    }
    $sonuc = @()
    foreach ($f in $adaylar) { $m = Dll-Mimari $f; if ($m) { $sonuc += [pscustomobject]@{ yol = $f; mimari = $m } } }
    return @($sonuc | Sort-Object @{ Expression = { if ($_.mimari -eq 'x64') { 0 } else { 1 } } })
}

# Sistemdeki VC++ çalışma kitaplığı PHP 8.3 (VS2019, 14.29+) için yeterli mi?
function Vc-Yeterli([string]$mimari) {
    $yerel = Join-Path $Script:PhpDir 'vcruntime140.dll'
    if (Test-Path -LiteralPath $yerel) { return $true }
    if ($mimari -eq 'x64') { $d = Join-Path (Sistem32) 'vcruntime140.dll' } else { $d = Join-Path (Sistem32-x86) 'vcruntime140.dll' }
    if (-not (Test-Path -LiteralPath $d)) { return $false }
    $v = [Diagnostics.FileVersionInfo]::GetVersionInfo($d)
    return ($v.FileMajorPart -gt 14 -or ($v.FileMajorPart -eq 14 -and $v.FileMinorPart -ge 29))
}

# Ağdaki Firebird istemcisini (ve yanındaki dll/manifest dosyalarını) yerel klasöre kopyalar; yerel yolu döndürür.
function Fbclient-Yerellestir([string]$yol) {
    if (-not (Ag-Yolu-Mu $yol)) { return $yol }
    $hedef = Join-Path $Script:Veri 'fbistemci'
    if (Test-Path -LiteralPath $hedef) { Remove-Item -LiteralPath $hedef -Recurse -Force }
    [void](New-Item -ItemType Directory -Path $hedef -Force)
    $kaynak = Split-Path -Parent $yol
    Get-ChildItem -LiteralPath $kaynak -File | Where-Object { $_.Extension -in @('.dll', '.manifest', '.msg', '.conf') -and $_.Length -lt 31457280 } | ForEach-Object {
        Copy-Item -LiteralPath $_.FullName -Destination $hedef -Force
    }
    Gunluk ('Firebird istemcisi ağdan yerele kopyalandı: ' + $kaynak + ' -> ' + $hedef)
    return (Join-Path $hedef 'fbclient.dll')
}

function Ajan-Pid {
    $f = Join-Path $Script:Veri 'ajan.pid'
    if (-not (Test-Path -LiteralPath $f)) { return 0 }
    $p = 0
    try { [void][int]::TryParse(([IO.File]::ReadAllText($f)).Trim(), [ref]$p) } catch { return 0 }
    if ($p -le 0) { return 0 }
    $pr = Get-Process -Id $p -ErrorAction SilentlyContinue
    if (-not $pr -or $pr.ProcessName -notlike 'php*') { return 0 }
    return $p
}

# Bir PHP sürecinin tanımı (saf): ortam değişkenleri + DPAPI ile ŞİFRELİ sırlar (çözülmez; çözme Surec-Ac'ta).
function Surec-Tanimi([string]$exe, [string]$argumanlar, [hashtable]$a, [bool]$sirGerek, [bool]$yonlendir) {
    $yol = $Script:PhpDir
    if ($a.fb_istemci) { $yol = (Split-Path -Parent $a.fb_istemci) + ';' + $yol }
    $ortam = @{ PHPRC = $Script:PhpDir; PATH = ($yol + ';' + $env:PATH) }   # PHPRC: yalnız bizim php.ini'miz
    $gizli = @{}
    if ($sirGerek) {
        $ortam['SEBO_KOPRU_AYAR'] = $Script:AyarPhp
        $gizli['SEBO_KOPRU_ANAHTAR'] = [string]$a.anahtar_k
        $gizli['SEBO_FB_PASS'] = [string]$a.pass_k
    }
    return @{
        dosya = $exe; arg = $argumanlar; calisma = (Join-Path $Script:Uygulama 'program'); env = $ortam; gizli = $gizli
        entropi = $Script:Entropi; yonlendir = $yonlendir; log = (Join-Path $Script:Veri 'arayuz.log')
    }
}

# Süreci açar: sırları çözer (DPAPI), ProcessStartInfo kurar, başlatır. Her adımı süresiyle arayuz.log'a yazar.
# $S (eşzamanlı tablo) içine: asama, surec, o/e (yönlendirilmiş çıktı görevleri), hata, bitti. Arka plan iş parçacığında da çalışır.
$Script:SurecIsi = {
    param($T, $S)
    $L = { param($m) try { [IO.File]::AppendAllText($T.log, (Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' ' + $m + "`r`n", (New-Object Text.UTF8Encoding $false)) } catch { } }
    $sw = [Diagnostics.Stopwatch]::StartNew()
    try {
        $psi = New-Object Diagnostics.ProcessStartInfo
        $psi.FileName = $T.dosya
        $psi.Arguments = $T.arg
        $psi.UseShellExecute = $false
        $psi.CreateNoWindow = $true
        if ($T.calisma -and (Test-Path -LiteralPath $T.calisma)) { $psi.WorkingDirectory = $T.calisma }
        foreach ($k in $T.env.Keys) { $psi.EnvironmentVariables[$k] = [string]$T.env[$k] }
        if ($T.gizli.Count -gt 0) {
            $S.asama = 'sırlar çözülüyor (Windows DPAPI)'
            & $L ('Başlat: sırlar çözülüyor (DPAPI)…')
            Add-Type -AssemblyName System.Security
            foreach ($k in @($T.gizli.Keys)) {
                $v = ''
                if ($T.gizli[$k]) {
                    $b = [Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($T.gizli[$k]), $T.entropi, [Security.Cryptography.DataProtectionScope]::CurrentUser)
                    $v = [Text.Encoding]::UTF8.GetString($b)
                }
                $psi.EnvironmentVariables[$k] = $v
            }
            & $L ('Başlat: sırlar çözüldü (' + $sw.ElapsedMilliseconds + ' ms).')
        }
        if ($T.yonlendir) {
            $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true
            $psi.StandardOutputEncoding = [Text.Encoding]::UTF8; $psi.StandardErrorEncoding = [Text.Encoding]::UTF8
        }
        $S.asama = 'işlem açılıyor (' + [IO.Path]::GetFileName($T.dosya) + ')'
        & $L ('Başlat: işlem açılıyor: ' + [IO.Path]::GetFileName($T.dosya))
        $p = [Diagnostics.Process]::Start($psi)
        if ($T.yonlendir) { $S.o = $p.StandardOutput.ReadToEndAsync(); $S.e = $p.StandardError.ReadToEndAsync() }
        $S.surec = $p
        & $L ('Başlat: işlem açıldı (işlem ' + $p.Id + ', ' + $sw.ElapsedMilliseconds + ' ms).')
    } catch {
        $S.hata = $_.Exception.Message
        & $L ('Başlat HATASI (' + $S.asama + '): ' + $_.Exception.Message)
    } finally {
        $S.bitti = $true
    }
}

# Eşzamanlı (pencere yokken: -Arkaplan): süreci açar ya da hata fırlatır.
function Surec-Ac([hashtable]$T) {
    $S = [hashtable]::Synchronized(@{ asama = ''; surec = $null; hata = ''; bitti = $false })
    & $Script:SurecIsi $T $S
    if ($S.hata) { throw $S.hata }
    return $S
}

# Pencere iş parçacığını bekletmeden: ayrı iş parçacığında açar. Surec-Durum ile izlenir.
function Surec-Arkada([hashtable]$T) {
    $S = [hashtable]::Synchronized(@{ asama = 'hazırlanıyor'; surec = $null; hata = ''; bitti = $false })
    $ps = [powershell]::Create()
    [void]$ps.AddScript($Script:SurecIsi).AddArgument($T).AddArgument($S)
    $h = $ps.BeginInvoke()
    return @{ ps = $ps; h = $h; S = $S; bas = Get-Date }
}

# Arka plan açılışı bittiyse iş parçacığını kapatır ve $true döner.
function Surec-Bitti([hashtable]$is) {
    if (-not $is.S.bitti) { return $false }
    if ($is.ps) { try { [void]$is.ps.EndInvoke($is.h) } catch { }; $is.ps.Dispose(); $is.ps = $null }
    return $true
}

function Hazir-Mi([hashtable]$a) {
    if (-not (Test-Path -LiteralPath (Join-Path $Script:PhpDir 'php-win.exe'))) { return 'PHP kurulmadı (1 · Kurulum).' }
    if (-not $a.php_tamam) { return 'PHP eklentileri doğrulanmadı (1 · Kurulum › Yeniden denetle).' }
    if (-not $a.fb_istemci -or -not (Test-Path -LiteralPath $a.fb_istemci)) { return 'Firebird istemcisi seçilmedi (1 · Kurulum).' }
    if (-not (Test-Path -LiteralPath (Join-Path $Script:Uygulama 'program\ajan.php'))) { return 'Program dosyaları eksik; paketi yeniden açın.' }
    $h = Ayar-Denetle $a
    if ($h) { return $h + ' (2 · Ayarlar)' }
    if (-not (Test-Path -LiteralPath $Script:AyarPhp)) { return 'Ayarlar kaydedilmedi (2 · Ayarlar).' }
    return ''
}

function Ajan-Tanimi([hashtable]$a) {
    return (Surec-Tanimi (Join-Path $Script:PhpDir 'php-win.exe') ('"' + (Join-Path $Script:Uygulama 'program\ajan.php') + '"') $a $true $false)
}

function Ajan-Baslat([hashtable]$a) {
    Gunluk 'Ajan başlatılıyor (php-win.exe).'
    return (Surec-Ac (Ajan-Tanimi $a)).surec
}

# DUR bayrağı bırakır, en çok $sn saniye bekler; kapanmazsa $zorla ise işlemi sonlandırır.
function Ajan-Durdur-Bekle([int]$sn, [bool]$zorla) {
    $p = Ajan-Pid
    if ($p -eq 0) { return $true }
    [IO.File]::WriteAllText((Join-Path $Script:Veri 'DUR'), (Get-Date).ToString('s'))
    for ($i = 0; $i -lt ($sn * 4); $i++) {
        Start-Sleep -Milliseconds 250
        if ((Ajan-Pid) -eq 0) { return $true }
    }
    if ($zorla) {
        Stop-Process -Id $p -Force -ErrorAction SilentlyContinue
        Start-Sleep -Milliseconds 500
        Remove-Item -LiteralPath (Join-Path $Script:Veri 'DUR'), (Join-Path $Script:Veri 'ajan.pid') -ErrorAction SilentlyContinue
        return ((Ajan-Pid) -eq 0)
    }
    return $false
}

function Dosya-Kuyruk([string]$yol, [int]$n) {
    if (-not (Test-Path -LiteralPath $yol)) { return '' }
    try {
        $fs = [IO.File]::Open($yol, 'Open', 'Read', 'ReadWrite, Delete')
        try {
            if ($fs.Length -gt 32768) { [void]$fs.Seek(-32768, 'End') }
            $sr = New-Object IO.StreamReader($fs, [Text.Encoding]::UTF8)
            $t = $sr.ReadToEnd()
        } finally { $fs.Close() }
    } catch { return '' }
    $sat = @($t -split "`r?`n" | Where-Object { $_ -ne '' })
    if ($sat.Count -gt $n) { $sat = $sat[($sat.Count - $n)..($sat.Count - 1)] }
    return ($sat -join "`r`n")
}

function Canli-Oku {
    $f = Join-Path $Script:Veri 'canli.json'
    if (-not (Test-Path -LiteralPath $f)) { return $null }
    try { return ([IO.File]::ReadAllText($f, [Text.Encoding]::UTF8) | ConvertFrom-Json) } catch { return $null }
}

function Kisayol-Yaz([string]$yol, [string]$arg) {
    $sh = New-Object -ComObject WScript.Shell
    $l = $sh.CreateShortcut($yol)
    $l.TargetPath = Join-Path $env:SystemRoot 'System32\wscript.exe'
    $l.Arguments = '"' + (Join-Path $Script:Uygulama 'SeboKopru.vbs') + '"' + $arg
    $l.WorkingDirectory = $Script:Uygulama
    $ico = Join-Path $Script:Uygulama 'program\sebo_kopru.ico'
    if (Test-Path -LiteralPath $ico) { $l.IconLocation = $ico + ',0' }
    $l.Description = 'SEBO Köprü'
    $l.Save()
}

function Kisayollari-Uygula([hashtable]$a) {
    $masa = Join-Path ([Environment]::GetFolderPath('Desktop')) 'SEBO Köprü.lnk'
    $bas = Join-Path ([Environment]::GetFolderPath('Programs')) 'SEBO Köprü.lnk'
    $oto = Join-Path ([Environment]::GetFolderPath('Startup')) 'SEBO Köprü (arka plan).lnk'
    try { Kisayol-Yaz $bas '' } catch { }
    if ($a.masaustu) { Kisayol-Yaz $masa '' } else { Remove-Item -LiteralPath $masa -ErrorAction SilentlyContinue }
    if ($a.oto_baslat -or $a.wa_oto) { Kisayol-Yaz $oto ' /arkaplan' } else { Remove-Item -LiteralPath $oto -ErrorAction SilentlyContinue }
}

function Ayni-Klasor([string]$x, [string]$y) {
    try { return ([IO.Path]::GetFullPath($x).TrimEnd('\', '/') -ieq [IO.Path]::GetFullPath($y).TrimEnd('\', '/')) } catch { return $false }
}

# =========================================================
# WhatsApp dinleyicisi (v683) — Node.js + whatsapp-web.js bu programın klasöründe; SEBO ajanından BAĞIMSIZ.
#   Veri\node      taşınabilir Node.js (program nodejs.org'dan indirir; yönetici hakkı gerekmez)
#   Veri\wa        dinleyici dosyaları + node_modules + oturum (veri) + Chrome (chrome); güncellemede silinmez
#   Veri\wa.log / wa.pid / wa.dur / wa_durum.json   günlük, süreç no, durdurma bayrağı, durum (dinleyici yazar)
# Anahtar (sitede WhatsApp Beyan › Ayarlar › "Anahtar üret") DPAPI ile saklanır, ortam değişkeniyle verilir.
# =========================================================

function Wa-Site-Turet([string]$siteUrl) {
    $s = ([string]$siteUrl).Trim()
    if ($s -notmatch '^https://[^\s/]+/') { return '' }
    if ($s -match '^(https://[^\s]+/)sebo_kopru\.php$') { return $Matches[1] + 'api_whatsapp_dinleyici.php' }
    if ($s -match '^(https://[^/\s]+/)') { return $Matches[1] + 'api_whatsapp_dinleyici.php' }
    return ''
}

function Wa-Denetle([hashtable]$a) {
    if ([string]$a.wa_site -notmatch '^https://[^\s/]+/\S*api_whatsapp_dinleyici\.php$') { return 'Dinleyici adresi https ile başlamalı ve api_whatsapp_dinleyici.php ile bitmeli (sitede WhatsApp Beyan › Ayarlar).' }
    if (-not $a.wa_anahtar_k) { return 'Dinleyici anahtarı girilmedi (sitede WhatsApp Beyan › Ayarlar › "Anahtar üret").' }
    return ''
}

function Wa-Dosya([string]$ad) { return (Join-Path $Script:Veri $ad) }

# Paket içindeki dinleyici dosyaları: önce kurulu uygulama, yoksa paketin açıldığı klasör.
function Wa-Kaynak {
    foreach ($k in @($Script:Uygulama, $Script:Kaynak)) {
        $d = Join-Path $k 'program\wa_dinleyici'
        if (Test-Path -LiteralPath (Join-Path $d 'dinleyici.js')) { return $d }
    }
    return ''
}

function Wa-Paket-Bilgi([string]$dizin) {
    $f = Join-Path $dizin 'package.json'
    if (-not (Test-Path -LiteralPath $f)) { return $null }
    try {
        $j = [IO.File]::ReadAllText($f, [Text.Encoding]::UTF8) | ConvertFrom-Json
        $bag = ''
        if ($j.dependencies) { $bag = (($j.dependencies.PSObject.Properties | Sort-Object Name | ForEach-Object { $_.Name + '@' + $_.Value }) -join ',') }
        return @{ surum = [string]$j.version; bagimlilik = $bag }
    } catch { return $null }
}

function Node-Exe { return (Join-Path $Script:NodeDir 'node.exe') }

# Kendi indirdiğimiz Chrome (Veri\wa\chrome altında) var mı?
function Wa-Kendi-Chrome-Var {
    $c = Join-Path $Script:WaDir 'chrome'
    if (-not (Test-Path -LiteralPath $c)) { return $false }
    return ($null -ne (Get-ChildItem -LiteralPath $c -Recurse -Filter 'chrome*' -File -ErrorAction SilentlyContinue | Where-Object { $_.Name -eq 'chrome.exe' -or $_.Name -eq 'chrome' } | Select-Object -First 1))   # chrome = test (Linux)
}

# 1.14.0: bilgisayarda kurulu Google Chrome ya da Microsoft Edge (Windows 10/11'de hep vardır) — indirme engellenirse
# dinleyici bunu kullanır (WA_DINLEYICI_CHROME → puppeteer executablePath; ayrı profil, kullanıcının tarayıcısına dokunmaz).
function Wa-Sistem-Tarayici {
    $aday = @()
    foreach ($k in @($env:ProgramFiles, ${env:ProgramFiles(x86)}, $env:LOCALAPPDATA)) {
        if ([string]::IsNullOrEmpty($k)) { continue }
        $aday += (Join-Path $k 'Google\Chrome\Application\chrome.exe')
    }
    foreach ($k in @(${env:ProgramFiles(x86)}, $env:ProgramFiles)) {
        if ([string]::IsNullOrEmpty($k)) { continue }
        $aday += (Join-Path $k 'Microsoft\Edge\Application\msedge.exe')
    }
    foreach ($y in $aday) { if (Test-Path -LiteralPath $y -PathType Leaf) { return $y } }
    return ''
}

function Wa-Chrome-Var { return ((Wa-Kendi-Chrome-Var) -or [bool](Wa-Sistem-Tarayici)) }

# '' = dinleyici başlatılabilir; değilse kullanıcıya gösterilecek ilk eksik.
function Wa-Hazir-Mi([hashtable]$a) {
    if (-not (Test-Path -LiteralPath (Node-Exe))) { return 'Node.js kurulmadı ("Kur / güncelle").' }
    if (-not (Test-Path -LiteralPath (Join-Path $Script:WaDir 'dinleyici.js'))) { return 'Dinleyici kurulmadı ("Kur / güncelle").' }
    if (-not (Test-Path -LiteralPath (Join-Path $Script:WaDir 'node_modules\whatsapp-web.js'))) { return 'whatsapp-web.js kurulmadı ("Kur / güncelle").' }
    $h = Wa-Denetle $a
    if ($h) { return $h }
    return ''
}

function Wa-Pid {
    $f = Wa-Dosya 'wa.pid'
    if (-not (Test-Path -LiteralPath $f)) { return 0 }
    $p = 0
    try { [void][int]::TryParse(([IO.File]::ReadAllText($f)).Trim(), [ref]$p) } catch { return 0 }
    if ($p -le 0) { return 0 }
    $pr = Get-Process -Id $p -ErrorAction SilentlyContinue
    if (-not $pr -or $pr.ProcessName -notlike 'node*') { return 0 }
    return $p
}

# Dinleyici sürecinin tanımı (saf): Surec-Tanimi ile aynı biçim; anahtar ŞİFRELİ kalır, Surec-Ac çözer.
function Wa-Tanimi([hashtable]$a) {
    $ortam = @{
        PATH = ($Script:NodeDir + ';' + $env:PATH)
        WA_DINLEYICI_SITE = [string]$a.wa_site
        WA_DINLEYICI_VERI = (Join-Path $Script:WaDir 'veri')
        WA_DINLEYICI_LOG = (Wa-Dosya 'wa.log')
        WA_DINLEYICI_PID = (Wa-Dosya 'wa.pid')
        WA_DINLEYICI_DUR = (Wa-Dosya 'wa.dur')
        WA_DINLEYICI_DURUM = (Wa-Dosya 'wa_durum.json')
        PUPPETEER_CACHE_DIR = (Join-Path $Script:WaDir 'chrome')
    }
    # Kendi Chrome'umuz yoksa bilgisayardaki Chrome/Edge kullanılır (indirme engellendiyse).
    if (-not (Wa-Kendi-Chrome-Var)) { $st = Wa-Sistem-Tarayici; if ($st) { $ortam.WA_DINLEYICI_CHROME = $st } }
    return @{
        dosya = (Node-Exe); arg = ('"' + (Join-Path $Script:WaDir 'dinleyici.js') + '"'); calisma = $Script:WaDir
        env = $ortam; gizli = @{ WA_DINLEYICI_ANAHTAR = [string]$a.wa_anahtar_k }
        entropi = $Script:Entropi; yonlendir = $false; log = (Join-Path $Script:Veri 'arayuz.log')
    }
}

function Wa-Baslat([hashtable]$a) {
    Remove-Item -LiteralPath (Wa-Dosya 'wa.dur') -ErrorAction SilentlyContinue
    Gunluk 'WhatsApp dinleyicisi başlatılıyor (node.exe, penceresiz).'
    return (Surec-Ac (Wa-Tanimi $a)).surec
}

# Dinleyicinin açtığı ve sahipsiz kalan Chrome'ları kapatır (yalnız Veri\wa\chrome altındakiler).
function Wa-Chrome-Temizle {
    $c = Join-Path $Script:WaDir 'chrome'
    Get-Process -Name 'chrome', 'chrome-headless-shell' -ErrorAction SilentlyContinue | Where-Object {
        $y = ''; try { $y = [string]$_.Path } catch { }
        $y -and $y.StartsWith($c, [StringComparison]::OrdinalIgnoreCase)
    } | Stop-Process -Force -ErrorAction SilentlyContinue
    # v684: dinleyici bilgisayardaki Chrome/Edge ile çalıştıysa yalnız BİZİM oturum klasörümüzü (veri\oturum) kullanan
    # tarayıcı süreçleri kapanır; kullanıcının kendi Chrome/Edge pencerelerine dokunulmaz.
    $o = Join-Path (Join-Path $Script:WaDir 'veri') 'oturum'
    try {
        Get-CimInstance Win32_Process -Filter "Name='chrome.exe' OR Name='msedge.exe'" -ErrorAction Stop | Where-Object {
            $_.CommandLine -and $_.CommandLine.IndexOf($o, [StringComparison]::OrdinalIgnoreCase) -ge 0
        } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
    } catch { }
}

# Durdurma bayrağı bırakır, en çok $sn saniye bekler; kapanmazsa $zorla ise süreci ve Chrome'u sonlandırır.
function Wa-Durdur-Bekle([int]$sn, [bool]$zorla) {
    $p = Wa-Pid
    if ($p -eq 0) { return $true }
    [IO.File]::WriteAllText((Wa-Dosya 'wa.dur'), (Get-Date).ToString('s'))
    for ($i = 0; $i -lt ($sn * 4); $i++) {
        Start-Sleep -Milliseconds 250
        if ((Wa-Pid) -eq 0) { return $true }
    }
    if ($zorla) {
        Stop-Process -Id $p -Force -ErrorAction SilentlyContinue
        Start-Sleep -Milliseconds 500
        Wa-Chrome-Temizle
        Remove-Item -LiteralPath (Wa-Dosya 'wa.dur'), (Wa-Dosya 'wa.pid'), (Wa-Dosya 'wa_durum.json') -ErrorAction SilentlyContinue
        return ((Wa-Pid) -eq 0)
    }
    return $false
}

# Dinleyici dosyalarını Veri\wa'ya kopyalar (node_modules, veri, chrome, ayar.json DOKUNULMAZ).
# Döner: $true = bağımlılıklar değişti ("npm install" gerekir), $false = yalnız betikler güncellendi.
function Wa-Program-Esitle {
    $kaynak = Wa-Kaynak
    if (-not $kaynak) { throw 'Paket içinde WhatsApp dinleyicisi yok; siteden yeni SEBO Köprü paketini indirin.' }
    $eski = Wa-Paket-Bilgi $Script:WaDir
    $yeni = Wa-Paket-Bilgi $kaynak
    if (-not (Test-Path -LiteralPath $Script:WaDir)) { [void](New-Item -ItemType Directory -Path $Script:WaDir -Force) }
    $lib = Join-Path $Script:WaDir 'lib'
    if (Test-Path -LiteralPath $lib) { Remove-Item -LiteralPath $lib -Recurse -Force }
    Get-ChildItem -LiteralPath $kaynak | ForEach-Object { Copy-Item -LiteralPath $_.FullName -Destination $Script:WaDir -Recurse -Force }
    try { Get-ChildItem -LiteralPath $Script:WaDir -File -Recurse -ErrorAction SilentlyContinue | Where-Object { $_.FullName -notlike '*\node_modules\*' } | Unblock-File -ErrorAction SilentlyContinue } catch { }
    if (-not (Test-Path -LiteralPath (Join-Path $Script:WaDir 'node_modules\whatsapp-web.js'))) { return $true }
    if ($null -eq $eski -or $null -eq $yeni) { return $true }
    return ($eski.bagimlilik -ne $yeni.bagimlilik)
}

# Güncelleme var mı: kurulu dinleyici sürümü paketteki sürümden farklıysa paketteki sürüm, değilse ''.
function Wa-Guncelleme {
    $k = Wa-Kaynak
    if (-not $k) { return '' }
    $y = Wa-Paket-Bilgi $k
    $e = Wa-Paket-Bilgi $Script:WaDir
    if ($null -eq $y -or $null -eq $e) { return '' }
    if ($y.surum -ne $e.surum) { return $y.surum }
    return ''
}

function Wa-Durum-Oku {
    $f = Wa-Dosya 'wa_durum.json'
    if (-not (Test-Path -LiteralPath $f)) { return $null }
    try { return ([IO.File]::ReadAllText($f, [Text.Encoding]::UTF8) | ConvertFrom-Json) } catch { return $null }
}

# wa_durum.json → ekrandaki iki satır (durum, ayrıntı).
function Wa-Durum-Metni($d) {
    if ($null -eq $d) { return @('WhatsApp: başlıyor…', '') }
    $ist = [string]$d.istemci
    if ($ist -eq 'HAZIR') { $k = 'WhatsApp bağlı'; if ($d.numara) { $k += ' (' + [string]$d.numara + ')' } }
    elseif ($ist -eq 'QR_BEKLIYOR') { $k = 'QR kodu okutulmayı bekliyor — sitede WhatsApp Beyan › Dinleyici sekmesindeki kodu telefonla okutun.' }
    elseif ($ist -eq 'DOGRULANDI') { $k = 'Doğrulandı, WhatsApp Web açılıyor…' }
    elseif ($ist -eq 'KOPUK' -or $ist -eq 'HATA') { $k = 'Bağlantı koptu; dinleyici kendiliğinden yeniden deniyor.' }
    else { $k = 'WhatsApp: ' + $ist }
    if ([string]$d.komut -eq 'calis') { $kt = 'Site: İŞLİYOR' } else { $kt = 'Site: DURDURULMUŞ (sitede "İşlemeyi başlat")' }
    $t = $kt + ' · dinlenen grup ' + [string]$d.dinlenen + ' · kuyruk ' + [string]$d.kuyruk + ' · son nabız ' + [string]$d.zaman
    return @($k, $t)
}

# Node.js indirme listesinden (nodejs.org/dist/index.json) en yeni LTS sürüm adı ('v22.12.0') ya da ''.
function Node-Lts-Sec($liste) {
    foreach ($s in @($liste)) {
        if ($s.lts -and [string]$s.lts -ne 'False' -and [string]$s.version -match '^v\d+\.\d+\.\d+$') { return [string]$s.version }
    }
    return ''
}

function Node-Mimari {
    $m = [string]$env:PROCESSOR_ARCHITEW6432
    if (-not $m) { $m = [string]$env:PROCESSOR_ARCHITECTURE }
    if ($m -ieq 'ARM64') { return 'arm64' }
    if ($m -ieq 'AMD64') { return 'x64' }
    return ''
}

# =========================================================
# Arka plan işleri (indirme/açma) — ayrı runspace; arayüz donmaz
# =========================================================

$Script:PhpKurIsi = {
    param($PhpZipUrl, $PhpZipDosya, $VcUrl, $VcGerek, $PhpDir, $Ini, $Durum)
    $ErrorActionPreference = 'Stop'
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    function Indir($url, $hedef, $ad) {
        $req = [Net.WebRequest]::Create($url); $req.Timeout = 60000
        $res = $req.GetResponse(); $top = [double]$res.ContentLength
        $in = $res.GetResponseStream(); $out = [IO.File]::Create($hedef)
        try {
            $buf = New-Object byte[] 65536; $say = 0
            while (($n = $in.Read($buf, 0, $buf.Length)) -gt 0) {
                $out.Write($buf, 0, $n); $say += $n
                if ($top -gt 0) { $Durum.metin = ('{0} indiriliyor… {1:N1} / {2:N1} MB' -f $ad, ($say / 1MB), ($top / 1MB)) }
                else { $Durum.metin = ('{0} indiriliyor… {1:N1} MB' -f $ad, ($say / 1MB)) }
            }
        } finally { $out.Close(); $in.Close(); $res.Close() }
    }
    $gecici = Join-Path (Split-Path -Parent $PhpDir) ('_kurulum_' + [Guid]::NewGuid().ToString('N'))   # aynı sürücü: Move-Item çalışsın
    [void](New-Item -ItemType Directory -Path $gecici)
    try {
        if ($PhpZipDosya) { $zip = $PhpZipDosya } else { $zip = Join-Path $gecici 'php.zip'; Indir $PhpZipUrl $zip 'PHP' }
        $Durum.metin = 'PHP açılıyor…'
        $acik = Join-Path $gecici 'php'
        [IO.Compression.ZipFile]::ExtractToDirectory($zip, $acik)
        if (-not (Test-Path -LiteralPath (Join-Path $acik 'php-win.exe'))) {
            $ic = Get-ChildItem -LiteralPath $acik -Directory | Where-Object { Test-Path -LiteralPath (Join-Path $_.FullName 'php-win.exe') } | Select-Object -First 1
            if (-not $ic) { throw 'Zip içinde php-win.exe yok (PHP 8.3 NTS Windows zip paketi seçilmeli).' }
            $acik = $ic.FullName
        }
        if (-not (Test-Path -LiteralPath (Join-Path $acik 'ext\php_pdo_firebird.dll'))) { throw 'Bu PHP paketinde pdo_firebird eklentisi yok.' }
        if (Test-Path -LiteralPath $PhpDir) { Remove-Item -LiteralPath $PhpDir -Recurse -Force }
        Move-Item -LiteralPath $acik -Destination $PhpDir
        [IO.File]::WriteAllText((Join-Path $PhpDir 'php.ini'), $Ini, (New-Object Text.UTF8Encoding $false))
        if ($VcGerek) {
            $vz = Join-Path $gecici 'vc.zip'
            Indir $VcUrl $vz 'VC++ çalışma kitaplığı'
            $Durum.metin = 'VC++ çalışma kitaplığı yerleştiriliyor…'
            $z = [IO.Compression.ZipFile]::OpenRead($vz)
            try {
                foreach ($e in $z.Entries) {
                    if ($e.Name -ieq 'vcruntime140.dll' -or $e.Name -ieq 'vcruntime140_1.dll') {
                        [IO.Compression.ZipFileExtensions]::ExtractToFile($e, (Join-Path $PhpDir $e.Name), $true)
                    }
                }
            } finally { $z.Dispose() }
        }
        Get-ChildItem -LiteralPath $PhpDir -Recurse -File | Unblock-File -ErrorAction SilentlyContinue
        $Durum.metin = 'PHP yerleştirildi; denetleniyor…'
    } finally {
        Remove-Item -LiteralPath $gecici -Recurse -Force -ErrorAction SilentlyContinue
    }
}

# WhatsApp dinleyicisi kurulumu (ayrı runspace): Node.js (gerekirse) → npm install (whatsapp-web.js + Chrome).
# Node zip'i nodejs.org'un SHASUMS256.txt listesiyle doğrulanır. Çıktılar wa_kurulum.log'a yazılır.
$Script:WaKurIsi = {
    param($NodeDir, $WaDir, $Mimari, $NodeGerek, $Durum, $LogDosya)
    $ErrorActionPreference = 'Stop'
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $utf8 = New-Object Text.UTF8Encoding $false
    function Yaz($m) { try { [IO.File]::AppendAllText($LogDosya, (Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' ' + $m + "`r`n", $utf8) } catch { } }
    function Metin($url) {
        $wc = New-Object Net.WebClient
        $wc.Encoding = [Text.Encoding]::UTF8
        try { return $wc.DownloadString($url) } finally { $wc.Dispose() }
    }
    function Indir($url, $hedef, $ad) {
        $req = [Net.WebRequest]::Create($url); $req.Timeout = 60000
        $res = $req.GetResponse(); $top = [double]$res.ContentLength
        $in = $res.GetResponseStream(); $out = [IO.File]::Create($hedef)
        try {
            $buf = New-Object byte[] 65536; $say = 0
            while (($n = $in.Read($buf, 0, $buf.Length)) -gt 0) {
                $out.Write($buf, 0, $n); $say += $n
                if ($top -gt 0) { $Durum.metin = ('{0} indiriliyor… {1:N1} / {2:N1} MB' -f $ad, ($say / 1MB), ($top / 1MB)) }
                else { $Durum.metin = ('{0} indiriliyor… {1:N1} MB' -f $ad, ($say / 1MB)) }
            }
        } finally { $out.Close(); $in.Close(); $res.Close() }
    }
    function Npm($argumanlar, $ad, $dakika) {
        $psi = New-Object Diagnostics.ProcessStartInfo
        $psi.FileName = Join-Path $NodeDir 'node.exe'
        $psi.Arguments = '"' + (Join-Path $NodeDir 'node_modules\npm\bin\npm-cli.js') + '" ' + $argumanlar
        $psi.WorkingDirectory = $WaDir
        $psi.UseShellExecute = $false; $psi.CreateNoWindow = $true
        $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true
        $psi.StandardOutputEncoding = [Text.Encoding]::UTF8; $psi.StandardErrorEncoding = [Text.Encoding]::UTF8
        $psi.EnvironmentVariables['PATH'] = $NodeDir + ';' + $env:PATH
        $psi.EnvironmentVariables['PUPPETEER_CACHE_DIR'] = Join-Path $WaDir 'chrome'
        $psi.EnvironmentVariables['npm_config_update_notifier'] = 'false'
        Yaz ('npm ' + $argumanlar)
        $p = [Diagnostics.Process]::Start($psi)
        $o = $p.StandardOutput.ReadToEndAsync(); $e = $p.StandardError.ReadToEndAsync()
        $bas = Get-Date
        while (-not $p.HasExited) {
            Start-Sleep -Milliseconds 500
            $Durum.metin = ('{0}… {1} sn' -f $ad, [int]((Get-Date) - $bas).TotalSeconds)
            if (((Get-Date) - $bas).TotalMinutes -gt $dakika) { try { $p.Kill() } catch { }; Yaz ($ad + ': ' + $dakika + ' dakikada bitmedi, durduruldu.'); throw ($ad + ' ' + $dakika + ' dakikada bitmedi.') }
        }
        $p.WaitForExit()
        $cikti = ([string]$o.Result + [string]$e.Result).Trim()
        if ($cikti) { Yaz $cikti } else { Yaz '(çıktı yok)' }
        Yaz ('npm bitti: çıkış kodu ' + $p.ExitCode + ', ' + [int]((Get-Date) - $bas).TotalSeconds + ' sn')
        if ($p.ExitCode -ne 0) {
            $kisa = $cikti; if ($kisa.Length -gt 500) { $kisa = $kisa.Substring($kisa.Length - 500) }
            throw ($ad + ' başarısız (kod ' + $p.ExitCode + '): ' + $kisa)
        }
    }
    function SistemTarayici {
        $aday = @()
        foreach ($k in @($env:ProgramFiles, ${env:ProgramFiles(x86)}, $env:LOCALAPPDATA)) { if (-not [string]::IsNullOrEmpty($k)) { $aday += (Join-Path $k 'Google\Chrome\Application\chrome.exe') } }
        foreach ($k in @(${env:ProgramFiles(x86)}, $env:ProgramFiles)) { if (-not [string]::IsNullOrEmpty($k)) { $aday += (Join-Path $k 'Microsoft\Edge\Application\msedge.exe') } }
        foreach ($y in $aday) { if (Test-Path -LiteralPath $y -PathType Leaf) { return $y } }
        return ''
    }
    function ChromeKlasoruYaz {
        $c = Join-Path $WaDir 'chrome'
        if (-not (Test-Path -LiteralPath $c)) { Yaz 'chrome klasörü yok.'; return }
        $d = @(Get-ChildItem -LiteralPath $c -Recurse -File -ErrorAction SilentlyContinue)
        $mb = [math]::Round((($d | Measure-Object -Property Length -Sum).Sum) / 1MB, 1)
        Yaz ('chrome klasörü: ' + $d.Count + ' dosya, ' + $mb + ' MB; chrome.exe ' + $(if ($d | Where-Object { $_.Name -eq 'chrome.exe' }) { 'VAR' } else { 'YOK' }))
    }
    function ChromeVar { $c = Join-Path $WaDir 'chrome'; return ((Test-Path -LiteralPath $c) -and $null -ne (Get-ChildItem -LiteralPath $c -Recurse -Filter 'chrome*' -File -ErrorAction SilentlyContinue | Where-Object { $_.Name -eq 'chrome.exe' -or $_.Name -eq 'chrome' } | Select-Object -First 1)) }

    Yaz '--- WhatsApp dinleyicisi kurulumu başladı ---'
    if ($NodeGerek) {
        if (-not $Mimari) { throw 'Bu Windows 32 bit görünüyor; Node.js 64 bit (x64 ya da ARM64) Windows ister.' }
        $Durum.metin = 'Node.js sürüm listesi alınıyor (nodejs.org)…'
        $liste = (Metin 'https://nodejs.org/dist/index.json') | ConvertFrom-Json
        $surum = ''
        foreach ($s in @($liste)) { if ($s.lts -and [string]$s.lts -ne 'False' -and [string]$s.version -match '^v\d+\.\d+\.\d+$') { $surum = [string]$s.version; break } }
        if (-not $surum) { throw 'nodejs.org listesinde LTS sürüm bulunamadı.' }
        $ad = 'node-' + $surum + '-win-' + $Mimari
        $kok = 'https://nodejs.org/dist/' + $surum + '/'
        $gecici = Join-Path (Split-Path -Parent $NodeDir) ('_node_' + [Guid]::NewGuid().ToString('N'))
        [void](New-Item -ItemType Directory -Path $gecici)
        try {
            $zip = Join-Path $gecici ($ad + '.zip')
            Indir ($kok + $ad + '.zip') $zip ('Node.js ' + $surum)
            $Durum.metin = 'Node.js doğrulanıyor (SHA-256)…'
            $beklenen = ''
            foreach ($sat in ((Metin ($kok + 'SHASUMS256.txt')) -split "`n")) {
                $p = $sat.Trim() -split '\s+'
                if ($p.Count -eq 2 -and $p[1] -eq ($ad + '.zip')) { $beklenen = $p[0].ToLowerInvariant() }
            }
            if (-not $beklenen) { throw ('SHASUMS256.txt içinde ' + $ad + '.zip yok.') }
            $sha = [Security.Cryptography.SHA256]::Create()
            $fs = [IO.File]::OpenRead($zip)
            try { $gercek = (-join ($sha.ComputeHash($fs) | ForEach-Object { $_.ToString('x2') })) } finally { $fs.Close(); $sha.Dispose() }
            if ($gercek -ne $beklenen) { throw 'Node.js zip doğrulanamadı (SHA-256 tutmuyor); indirme bozuk ya da değiştirilmiş.' }
            $Durum.metin = 'Node.js açılıyor…'
            [IO.Compression.ZipFile]::ExtractToDirectory($zip, $gecici)
            $acik = Join-Path $gecici $ad
            if (-not (Test-Path -LiteralPath (Join-Path $acik 'node.exe'))) { throw 'Zip içinde node.exe yok.' }
            if (Test-Path -LiteralPath $NodeDir) { Remove-Item -LiteralPath $NodeDir -Recurse -Force }
            Move-Item -LiteralPath $acik -Destination $NodeDir
            Get-ChildItem -LiteralPath $NodeDir -Recurse -File | Unblock-File -ErrorAction SilentlyContinue
            Yaz ('Node.js ' + $surum + ' (' + $Mimari + ') kuruldu.')
        } finally {
            Remove-Item -LiteralPath $gecici -Recurse -Force -ErrorAction SilentlyContinue
        }
    }
    Npm 'install --omit=dev --no-audit --no-fund --loglevel=error' 'whatsapp-web.js ve Chrome kuruluyor (birkaç dakika sürebilir)' 20
    # Yeni npm sürümleri tarayıcı indiren kurulum betiğini (puppeteer) onaysız çalıştırmaz: Chrome'u ayrıca indir.
    # 1.14.0: yarım kalmış indirme (klasör var, chrome.exe yok; ör. virüs programı sildi ya da indirme kesildi) puppeteer'ı
    # "browser folder exists but the executable is missing" hatasında takar. Yalnız kendi chrome klasörümüzü silip baştan indiririz.
    if (-not (ChromeVar)) {
        $cDir = Join-Path $WaDir 'chrome'
        if ($WaDir -and (Test-Path -LiteralPath $cDir)) {
            Yaz 'Yarım kalmış Chrome klasörü bulundu (chrome.exe yok); silinip yeniden indirilecek.'
            Remove-Item -LiteralPath $cDir -Recurse -Force -ErrorAction SilentlyContinue
        }
        try { Npm 'exec --no -- puppeteer browsers install chrome' 'Chrome indiriliyor' 15 }
        catch {
            Yaz ('Chrome indirme denemesi başarısız: ' + $_.Exception.Message)
            if ($WaDir) { Remove-Item -LiteralPath $cDir -Recurse -Force -ErrorAction SilentlyContinue }
            Yaz 'Chrome klasörü silindi, bir kez daha deneniyor…'
            try { Npm 'exec --no -- puppeteer browsers install chrome' 'Chrome yeniden indiriliyor' 15 }
            catch { Yaz ('İkinci deneme de başarısız: ' + $_.Exception.Message) }
        }
        if (-not (ChromeVar)) { ChromeKlasoruYaz }
    }
    if (-not (ChromeVar)) {
        $st = SistemTarayici
        if ($st) { Yaz ('Chrome indirilemedi; bilgisayardaki tarayıcı kullanılacak: ' + $st) }
        else { throw 'Chrome indirilemedi ve bilgisayarda Chrome/Edge bulunamadı. Olası neden: güvenlik duvarı/virüs programı indirmeyi engelliyor. Ayrıntı wa_kurulum.log''da.' }
    }
    $Durum.metin = 'Kurulum tamam.'
    Yaz '--- kurulum tamam ---'
}

# =========================================================
# Arayüz
# =========================================================

function Arayuz-Calistir {
    Add-Type -AssemblyName System.Windows.Forms, System.Drawing
    [Windows.Forms.Application]::EnableVisualStyles()
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    # Olay işleyicisinde beklenmeyen hata programı düşürmesin; kullanıcıya söylensin.
    try { [Windows.Forms.Application]::SetUnhandledExceptionMode([Windows.Forms.UnhandledExceptionMode]::CatchException) } catch { }
    [Windows.Forms.Application]::add_ThreadException({
        param($s, $ev)
        [void][Windows.Forms.MessageBox]::Show('Beklenmeyen hata: ' + $ev.Exception.Message, 'SEBO Köprü', 'OK', 'Error')
    })

    $Script:A = Ayar-Oku
    $Script:Yanlis = 0
    $Script:SonBaslatilan = $null
    $Script:Is = $null
    $Script:HazirNeden = 'denetlenmedi'
    $Script:Durdurma = $null
    $Script:BaslatIs = $null
    $Script:Yenileniyor = $false
    $Script:CalNotu = ''
    $Script:WaIs = $null
    $Script:WaBaslatIs = $null
    $Script:WaDurdurma = $null
    $Script:WaSonBaslatilan = $null
    $Script:WaNot = ''
    try { if (-not (Test-Path -LiteralPath $Script:Veri)) { [void](New-Item -ItemType Directory -Path $Script:Veri -Force) } } catch { }
    Gunluk ('Program açıldı (PowerShell ' + $PSVersionTable.PSVersion + ', ' + [Environment]::OSVersion.VersionString + ').')

    $font = New-Object Drawing.Font('Segoe UI', 10)
    $kalin = New-Object Drawing.Font('Segoe UI', 10, [Drawing.FontStyle]::Bold)
    $baslikFont = New-Object Drawing.Font('Segoe UI', 15, [Drawing.FontStyle]::Bold)
    $Script:Mavi = [Drawing.Color]::FromArgb(30, 90, 170)
    $Script:Yesil = [Drawing.Color]::FromArgb(20, 130, 60)
    $Script:Kirmizi = [Drawing.Color]::FromArgb(190, 40, 40)
    $Script:Gri = [Drawing.Color]::FromArgb(110, 110, 110)

    function Nesne([string]$tip, $ebeveyn, [int]$x, [int]$y, [int]$w, [int]$h, [string]$metin) {
        $c = New-Object ('System.Windows.Forms.' + $tip)
        $c.Location = New-Object Drawing.Point($x, $y)
        $c.Size = New-Object Drawing.Size($w, $h)
        if ($metin) { $c.Text = $metin }
        $ebeveyn.Controls.Add($c)
        return $c
    }
    function Mesaj([string]$m, [string]$tur) {
        $ikon = [Windows.Forms.MessageBoxIcon]::Information
        if ($tur -eq 'hata') { $ikon = [Windows.Forms.MessageBoxIcon]::Error }
        if ($tur -eq 'uyari') { $ikon = [Windows.Forms.MessageBoxIcon]::Warning }
        [void][Windows.Forms.MessageBox]::Show($Script:Form, $m, 'SEBO Köprü', [Windows.Forms.MessageBoxButtons]::OK, $ikon)
    }
    function Sor([string]$m, [string]$dugmeler) {
        $d = [Windows.Forms.MessageBoxButtons]::YesNo
        if ($dugmeler -eq '3') { $d = [Windows.Forms.MessageBoxButtons]::YesNoCancel }
        return [Windows.Forms.MessageBox]::Show($Script:Form, $m, 'SEBO Köprü', $d, [Windows.Forms.MessageBoxIcon]::Question)
    }

    # Olay işleyicisi sarmalayıcı: hata pencereyi düşürmez, günlüğe ve ekrana yazılır.
    function Guvenli([scriptblock]$is, [string]$ad) {
        Asama ('Düğme: ' + $ad)
        try { . $is } catch {
            Gunluk ('HATA [' + $ad + ']: ' + $_.Exception.Message + ' @ satır ' + $_.InvocationInfo.ScriptLineNumber)
            Mesaj ('Beklenmeyen hata (' + $ad + '): ' + $_.Exception.Message) 'hata'
        }
    }

    $form = New-Object Windows.Forms.Form
    $Script:Form = $form
    # Yüksek DPI (125 % / 150 %) ekranlarda denetimler yazıyla birlikte ölçeklensin (yazı kesilmesin).
    $form.SuspendLayout()
    $form.AutoScaleDimensions = New-Object Drawing.SizeF(96, 96)
    $form.AutoScaleMode = [Windows.Forms.AutoScaleMode]::Dpi
    $form.Text = 'SEBO Köprü'
    $form.ClientSize = New-Object Drawing.Size(800, 560)
    $form.StartPosition = 'CenterScreen'
    $form.FormBorderStyle = 'FixedSingle'
    $form.MaximizeBox = $false
    $form.Font = $font
    $ico = Join-Path $PSScriptRoot 'sebo_kopru.ico'
    if (Test-Path -LiteralPath $ico) { try { $form.Icon = New-Object Drawing.Icon($ico) } catch { } }

    # ---------------- Şifre belirle paneli ----------------
    $pnlYeni = Nesne 'Panel' $form 0 0 800 560 ''
    $l = Nesne 'Label' $pnlYeni 200 70 420 34 'SEBO Köprü — ilk açılış'; $l.Font = $baslikFont; $l.ForeColor = $Script:Mavi
    [void](Nesne 'Label' $pnlYeni 200 115 420 60 'Bu programı yalnız sizin açabilmeniz için bir şifre belirleyin. Program her açıldığında bu şifre sorulur.')
    [void](Nesne 'Label' $pnlYeni 200 190 140 24 'Şifre')
    $txtYeni1 = Nesne 'TextBox' $pnlYeni 345 187 250 26 ''; $txtYeni1.UseSystemPasswordChar = $true
    [void](Nesne 'Label' $pnlYeni 200 228 140 24 'Şifre (tekrar)')
    $txtYeni2 = Nesne 'TextBox' $pnlYeni 345 225 250 26 ''; $txtYeni2.UseSystemPasswordChar = $true
    $btnYeni = Nesne 'Button' $pnlYeni 345 270 250 36 'Şifreyi belirle ve devam et'
    $lblYeniHata = Nesne 'Label' $pnlYeni 200 320 420 60 ''; $lblYeniHata.ForeColor = $Script:Kirmizi

    # ---------------- Giriş paneli ----------------
    $pnlGiris = Nesne 'Panel' $form 0 0 800 560 ''
    $l = Nesne 'Label' $pnlGiris 200 90 420 34 'SEBO Köprü'; $l.Font = $baslikFont; $l.ForeColor = $Script:Mavi
    $lblGirisDurum = Nesne 'Label' $pnlGiris 200 130 420 24 ''; $lblGirisDurum.ForeColor = $Script:Gri
    [void](Nesne 'Label' $pnlGiris 200 180 140 24 'Şifre')
    $txtGiris = Nesne 'TextBox' $pnlGiris 345 177 250 26 ''; $txtGiris.UseSystemPasswordChar = $true
    $btnGiris = Nesne 'Button' $pnlGiris 345 217 250 36 'Giriş'
    $lblGirisHata = Nesne 'Label' $pnlGiris 200 265 420 44 ''; $lblGirisHata.ForeColor = $Script:Kirmizi
    $lnkUnuttum = Nesne 'LinkLabel' $pnlGiris 345 315 250 24 'Şifremi unuttum'

    # ---------------- Ana ekran ----------------
    $pnlAna = Nesne 'Panel' $form 0 0 800 560 ''
    $tabs = Nesne 'TabControl' $pnlAna 10 10 780 490 ''
    $tabKur = New-Object Windows.Forms.TabPage; $tabKur.Text = '  1 · Kurulum  '; $tabs.TabPages.Add($tabKur)
    $tabAyar = New-Object Windows.Forms.TabPage; $tabAyar.Text = '  2 · Ayarlar  '; $tabs.TabPages.Add($tabAyar)
    $tabCal = New-Object Windows.Forms.TabPage; $tabCal.Text = '  3 · Çalıştır  '; $tabs.TabPages.Add($tabCal)
    $tabWa = New-Object Windows.Forms.TabPage; $tabWa.Text = '  4 · WhatsApp  '; $tabs.TabPages.Add($tabWa)
    $btnSifreDegis = Nesne 'Button' $pnlAna 10 512 160 36 'Şifreyi değiştir'
    $lblSurum = Nesne 'Label' $pnlAna 185 520 300 24 ''; $lblSurum.ForeColor = $Script:Gri
    $btnArka = Nesne 'Button' $pnlAna 560 510 230 40 'Arka plana al  ▸'; $btnArka.Font = $kalin

    # --- 1 · Kurulum ---
    $g1 = Nesne 'GroupBox' $tabKur 12 10 745 130 'Firebird istemcisi (fbclient.dll)'
    $lblFb = Nesne 'Label' $g1 15 25 715 44 ''
    $btnFbBul = Nesne 'Button' $g1 15 80 150 34 'Otomatik bul'
    $btnFbSec = Nesne 'Button' $g1 175 80 150 34 'Dosya seç…'
    $l = Nesne 'Label' $g1 340 78 395 44 'SEBO''nun kullandığı Firebird''ün kurulum klasöründe bulunur (ör. C:\Program Files\Firebird\…\bin).'; $l.ForeColor = $Script:Gri

    $g2 = Nesne 'GroupBox' $tabKur 12 150 745 150 'PHP (ajanın çalıştığı motor — yönetici hakkı gerekmez)'
    $lblPhp = Nesne 'Label' $g2 15 25 715 44 ''
    $btnPhpKur = Nesne 'Button' $g2 15 75 150 34 'İndir ve kur'
    $btnPhpZip = Nesne 'Button' $g2 175 75 170 34 'Zip dosyasından kur…'
    $btnPhpDenetle = Nesne 'Button' $g2 355 75 150 34 'Yeniden denetle'
    $lblPhpIs = Nesne 'Label' $g2 15 117 715 24 ''; $lblPhpIs.ForeColor = $Script:Mavi

    $g3 = Nesne 'GroupBox' $tabKur 12 310 745 95 'Kısayollar'
    $chkMasa = Nesne 'CheckBox' $g3 15 25 715 26 'Masaüstüne "SEBO Köprü" kısayolu koy'
    $chkOto = Nesne 'CheckBox' $g3 15 55 715 26 'Windows oturumu açılınca ajanı arka planda kendiliğinden başlat (pencere açılmaz)'
    $btnKurIleri = Nesne 'Button' $tabKur 597 415 160 36 'İleri: Ayarlar  ▸'

    # --- 2 · Ayarlar ---
    $y = 15
    [void](Nesne 'Label' $tabAyar 15 ($y + 3) 175 24 'Site adresi')
    $txtSite = Nesne 'TextBox' $tabAyar 195 $y 555 26 ''
    $y += 40
    [void](Nesne 'Label' $tabAyar 15 ($y + 3) 175 24 'Köprü anahtarı')
    $txtAnahtar = Nesne 'TextBox' $tabAyar 195 $y 330 26 ''; $txtAnahtar.UseSystemPasswordChar = $true
    $lblAnahtarDurum = Nesne 'Label' $tabAyar 535 ($y + 3) 220 24 ''
    $y += 28
    $l = Nesne 'Label' $tabAyar 195 $y 555 22 'Sitede: SEBO Eşleme › Köprü › "Anahtar üret" ile verilen anahtarı yapıştırın.'; $l.ForeColor = $Script:Gri
    $y += 34
    [void](Nesne 'Label' $tabAyar 15 ($y + 3) 175 24 'Firebird sunucusu')
    $txtHost = Nesne 'TextBox' $tabAyar 195 $y 250 26 ''
    [void](Nesne 'Label' $tabAyar 460 ($y + 3) 45 24 'Port')
    $txtPort = Nesne 'TextBox' $tabAyar 505 $y 80 26 ''
    $l = Nesne 'Label' $tabAyar 595 ($y + 3) 160 24 '(aynı makine: localhost)'; $l.ForeColor = $Script:Gri
    $y += 40
    [void](Nesne 'Label' $tabAyar 15 ($y + 3) 175 24 'Veritabanı dosyası')
    $txtDb = Nesne 'TextBox' $tabAyar 195 $y 445 26 ''
    $btnDb = Nesne 'Button' $tabAyar 650 ($y - 2) 100 30 'Gözat…'
    $y += 40
    [void](Nesne 'Label' $tabAyar 15 ($y + 3) 175 24 'Firebird kullanıcısı')
    $txtUser = Nesne 'TextBox' $tabAyar 195 $y 250 26 ''
    $y += 40
    [void](Nesne 'Label' $tabAyar 15 ($y + 3) 175 24 'Firebird parolası')
    $txtPass = Nesne 'TextBox' $tabAyar 195 $y 250 26 ''; $txtPass.UseSystemPasswordChar = $true
    $lblPassDurum = Nesne 'Label' $tabAyar 455 ($y + 3) 300 24 ''
    $y += 28
    $l = Nesne 'Label' $tabAyar 195 $y 555 22 'Çoğu SEBO kurulumunda kullanıcı SYSDBA''dır; parolayı SEBO''yu kuran kişiden öğrenin.'; $l.ForeColor = $Script:Gri
    $y += 34
    $btnKaydet = Nesne 'Button' $tabAyar 195 $y 120 36 'Kaydet'
    $btnDene = Nesne 'Button' $tabAyar 325 $y 250 36 'Kaydet ve bağlantıyı dene'
    $y += 46
    $txtDeneSonuc = Nesne 'TextBox' $tabAyar 15 $y 735 (440 - $y) ''
    $txtDeneSonuc.Multiline = $true; $txtDeneSonuc.ReadOnly = $true; $txtDeneSonuc.ScrollBars = 'Vertical'
    $txtDeneSonuc.Font = New-Object Drawing.Font('Consolas', 9.5)

    # --- 3 · Çalıştır ---
    $lblAjan = Nesne 'Label' $tabCal 15 12 740 32 ''; $lblAjan.Font = New-Object Drawing.Font('Segoe UI', 14, [Drawing.FontStyle]::Bold)
    $lblSite = Nesne 'Label' $tabCal 15 48 740 44 ''
    $lblTur = Nesne 'Label' $tabCal 15 92 740 24 ''; $lblTur.ForeColor = $Script:Gri
    $btnBaslat = Nesne 'Button' $tabCal 15 122 150 40 '▶  Başlat'; $btnBaslat.Font = $kalin
    $btnDurdur = Nesne 'Button' $tabCal 175 122 150 40 '■  Durdur'; $btnDurdur.Font = $kalin
    $btnYeniden = Nesne 'Button' $tabCal 335 122 170 40 '↻  Yeniden başlat'
    $lblCalNot = Nesne 'Label' $tabCal 515 120 240 44 'Ajan penceresizdir. "Arka plana al" deyince bu pencere kapanır, ajan çalışmaya devam eder.'; $lblCalNot.ForeColor = $Script:Gri
    [void](Nesne 'Label' $tabCal 15 172 300 22 'Günlük (son satırlar)')
    $chkProgGunluk = Nesne 'CheckBox' $tabCal 480 170 275 24 'Program günlüğünü göster'
    $txtLog = Nesne 'TextBox' $tabCal 15 196 740 250 ''
    $txtLog.Multiline = $true; $txtLog.ReadOnly = $true; $txtLog.ScrollBars = 'Vertical'; $txtLog.WordWrap = $false
    $txtLog.Font = New-Object Drawing.Font('Consolas', 9)

    # --- 4 · WhatsApp (dinleyici; SEBO ajanından bağımsız) ---
    $g4 = Nesne 'GroupBox' $tabWa 12 8 745 100 'Kurulum (Node.js + whatsapp-web.js + Chrome — yönetici hakkı gerekmez)'
    $lblWaKur = Nesne 'Label' $g4 15 22 715 40 ''
    $btnWaKur = Nesne 'Button' $g4 15 62 170 32 'Kur / güncelle'
    $lblWaIs = Nesne 'Label' $g4 195 68 535 24 ''; $lblWaIs.ForeColor = $Script:Mavi
    $g5 = Nesne 'GroupBox' $tabWa 12 112 745 128 'Bağlantı'
    [void](Nesne 'Label' $g5 15 27 150 24 'Dinleyici adresi')
    $txtWaSite = Nesne 'TextBox' $g5 170 24 560 26 ''
    [void](Nesne 'Label' $g5 15 61 150 24 'Dinleyici anahtarı')
    $txtWaAnahtar = Nesne 'TextBox' $g5 170 58 300 26 ''; $txtWaAnahtar.UseSystemPasswordChar = $true
    $lblWaAnahtarDurum = Nesne 'Label' $g5 480 61 255 24 ''
    $btnWaKaydet = Nesne 'Button' $g5 170 90 100 30 'Kaydet'
    $chkWaOto = Nesne 'CheckBox' $g5 285 93 450 26 'Windows açılınca dinleyiciyi arka planda başlat'
    $lblWa = Nesne 'Label' $tabWa 15 248 740 28 ''; $lblWa.Font = New-Object Drawing.Font('Segoe UI', 12, [Drawing.FontStyle]::Bold)
    $lblWaDetay = Nesne 'Label' $tabWa 15 278 740 22 ''; $lblWaDetay.ForeColor = $Script:Gri
    $btnWaBaslat = Nesne 'Button' $tabWa 15 304 140 34 '▶  Başlat'; $btnWaBaslat.Font = $kalin
    $btnWaDurdur = Nesne 'Button' $tabWa 165 304 140 34 '■  Durdur'; $btnWaDurdur.Font = $kalin
    $btnWaYeniden = Nesne 'Button' $tabWa 315 304 160 34 '↻  Yeniden başlat'
    $l = Nesne 'Label' $tabWa 490 302 265 40 'Penceresizdir: "Arka plana al" ya da bu pencere kapansa da çalışır.'; $l.ForeColor = $Script:Gri
    $txtWaLog = Nesne 'TextBox' $tabWa 15 344 740 105 ''
    $txtWaLog.Multiline = $true; $txtWaLog.ReadOnly = $true; $txtWaLog.ScrollBars = 'Vertical'; $txtWaLog.WordWrap = $false
    $txtWaLog.Font = New-Object Drawing.Font('Consolas', 9)

    $timer = New-Object Windows.Forms.Timer
    $timer.Interval = 2000

    # ---------------- davranışlar ----------------

    function Goster([string]$ne) {
        $pnlYeni.Visible = ($ne -eq 'yeni'); $pnlGiris.Visible = ($ne -eq 'giris'); $pnlAna.Visible = ($ne -eq 'ana')
        if ($ne -eq 'yeni') { $form.AcceptButton = $btnYeni; $form.ActiveControl = $txtYeni1 }
        if ($ne -eq 'giris') {
            $form.AcceptButton = $btnGiris
            if ((Ajan-Pid) -gt 0) { $lblGirisDurum.Text = 'Ajan şu an arka planda ÇALIŞIYOR.' } else { $lblGirisDurum.Text = 'Ajan şu an çalışmıyor.' }
            if ((Wa-Pid) -gt 0) { $lblGirisDurum.Text += '  ·  WhatsApp dinleyicisi çalışıyor.' }
            $form.ActiveControl = $txtGiris
        }
        if ($ne -eq 'ana') { $form.AcceptButton = $null }
    }

    function Kurulum-Yenile {
        $a = $Script:A
        if ($a.fb_istemci -and (Test-Path -LiteralPath $a.fb_istemci)) {
            $lblFb.Text = '✓ ' + $a.fb_istemci + '  (' + (Dll-Mimari $a.fb_istemci) + ')'
            $lblFb.ForeColor = $Script:Yesil
        } else {
            $lblFb.Text = '✗ Seçilmedi. "Otomatik bul"a basın; bulunamazsa fbclient.dll dosyasını kendiniz seçin.'
            $lblFb.ForeColor = $Script:Kirmizi
        }
        if ((Test-Path -LiteralPath (Join-Path $Script:PhpDir 'php-win.exe')) -and $a.php_tamam) {
            $lblPhp.Text = '✓ Kurulu — PHP ' + $a.php_surum + ' (' + $a.php_mimari + '), gerekli eklentiler tamam.'
            $lblPhp.ForeColor = $Script:Yesil
        } elseif (Test-Path -LiteralPath (Join-Path $Script:PhpDir 'php-win.exe')) {
            $lblPhp.Text = '! PHP var ama eklentiler doğrulanmadı — "Yeniden denetle"ye basın.'
            $lblPhp.ForeColor = $Script:Kirmizi
        } else {
            $lblPhp.Text = '✗ Kurulu değil. Önce Firebird istemcisini bulun, sonra "İndir ve kur"a basın (≈ 35 MB, php.net).'
            $lblPhp.ForeColor = $Script:Kirmizi
        }
        $mesgul = ($null -ne $Script:Is)
        $btnPhpKur.Enabled = -not $mesgul; $btnPhpZip.Enabled = -not $mesgul; $btnPhpDenetle.Enabled = -not $mesgul
        $chkMasa.Checked = [bool]$a.masaustu; $chkOto.Checked = [bool]$a.oto_baslat
        Hazirlik-Guncelle
    }

    function Ayarlar-Doldur {
        $a = $Script:A
        $s = [string]$a.site_url
        if (-not $s) { $s = Paket-Site $Script:Kaynak }
        if (-not $s) { $s = Paket-Site $Script:Uygulama }
        $txtSite.Text = $s
        $txtAnahtar.Text = ''; $txtPass.Text = ''
        $txtHost.Text = [string]$a.host; $txtPort.Text = [string]$a.port; $txtDb.Text = [string]$a.db; $txtUser.Text = [string]$a.user
        if ($a.anahtar_k) { $lblAnahtarDurum.Text = '✓ kayıtlı (boş bırakın = aynı kalsın)'; $lblAnahtarDurum.ForeColor = $Script:Yesil } else { $lblAnahtarDurum.Text = '✗ girilmedi'; $lblAnahtarDurum.ForeColor = $Script:Kirmizi }
        if ($a.pass_k) { $lblPassDurum.Text = '✓ kayıtlı (boş bırakın = aynı kalsın)'; $lblPassDurum.ForeColor = $Script:Yesil } else { $lblPassDurum.Text = '✗ girilmedi'; $lblPassDurum.ForeColor = $Script:Kirmizi }
    }

    # Ayarlar sekmesindeki alanları kaydeder; '' = başarılı, değilse hata metni.
    function Ayarlar-Kaydet {
        $yeni = @{}
        foreach ($k in $Script:A.Keys) { $yeni[$k] = $Script:A[$k] }
        $yeni.site_url = $txtSite.Text.Trim()
        $yeni.host = $txtHost.Text.Trim(); $yeni.port = $txtPort.Text.Trim(); $yeni.db = $txtDb.Text.Trim(); $yeni.user = $txtUser.Text.Trim()
        if ($txtAnahtar.Text.Trim()) {
            $an = Anahtar-Bicimi $txtAnahtar.Text
            if (-not $an) { return 'Köprü anahtarı geçersiz görünüyor (en az 32 karakter, boşluksuz). Sitedeki anahtarı tam olarak kopyalayın.' }
            $yeni.anahtar_k = Gizle $an
        }
        if ($txtPass.Text) { $yeni.pass_k = Gizle $txtPass.Text }
        $h = Ayar-Denetle $yeni
        if ($h) { return $h }
        Ayar-Php-Yaz $yeni
        Ayar-Yaz $yeni
        $Script:A = $yeni
        Ayarlar-Doldur
        Hazirlik-Guncelle
        Gunluk 'Ayarlar kaydedildi.'
        return ''
    }

    # Hazırlık nedenini (dosya denetimleri) YALNIZ gerektiğinde hesapla; zamanlayıcı her 2 sn'de dosya denetlemez.
    function Hazirlik-Guncelle {
        Asama 'Hazırlık denetimi (dosya yolları)'
        try { $Script:HazirNeden = Hazir-Mi $Script:A } catch { $Script:HazirNeden = 'Denetlenemedi: ' + $_.Exception.Message }
    }

    function Calistir-Yenile {
        $bas = Get-Date
        $bi = $Script:BaslatIs
        if ($bi) {
            if (Surec-Bitti $bi) {
                $Script:BaslatIs = $null
                if ($bi.S.hata) {
                    $Script:CalNotu = '✗ Ajan başlatılamadı (' + $bi.S.asama + '): ' + $bi.S.hata
                } else {
                    $Script:SonBaslatilan = $bi.S.surec
                }
            } else {
                $gecen = [int]((Get-Date) - $bi.bas).TotalSeconds
                $lblAjan.Text = '●  Ajan başlatılıyor…  (' + $gecen + ' sn)'; $lblAjan.ForeColor = $Script:Gri
                if ($gecen -ge 10) { $lblSite.Text = 'Başlatma uzun sürüyor; şu an: ' + $bi.S.asama + '. Pencere donmaz; bekleyin ya da program günlüğüne bakın.' }
                else { $lblSite.Text = 'Şu an: ' + $bi.S.asama }
                if ($gecen -eq 30) { Gunluk ('Başlatma 30 sn sürdü; takılan adım: ' + $bi.S.asama) }
                $btnBaslat.Enabled = $false; $btnDurdur.Enabled = $false; $btnYeniden.Enabled = $false
                return
            }
        }
        Asama 'Yenile: ajan işlemi denetimi'
        $p = Ajan-Pid
        $d = $Script:Durdurma
        if ($d) {
            if ($p -eq 0) {
                $Script:Durdurma = $null
                Gunluk 'Ajan durdu.'
                if ($d.sonra_baslat) { [void](Baslat-Dugmesi) ; return }
            } elseif (((Get-Date) - $d.bas).TotalSeconds -gt 20 -and -not $d.soruldu) {
                $d.soruldu = $true
                if ((Sor 'Ajan 20 saniyede kapanmadı (uzun bir okuma sürüyor olabilir). Zorla kapatılsın mı? Yarım kalan okuma bir sonraki turda baştan yapılır.' '2') -eq 'Yes') {
                    Stop-Process -Id $p -Force -ErrorAction SilentlyContinue
                    Remove-Item -LiteralPath (Join-Path $Script:Veri 'DUR'), (Join-Path $Script:Veri 'ajan.pid') -ErrorAction SilentlyContinue
                    Gunluk 'Ajan zorla kapatıldı.'
                } else {
                    $Script:Durdurma = $null
                }
                return
            }
        }
        if ($Script:Durdurma) {
            $lblAjan.Text = '●  Ajan durduruluyor…'; $lblAjan.ForeColor = $Script:Gri
            $lblSite.Text = 'Ajan sürmekte olan turu bitirince kapanır (en çok birkaç saniye; uzun okumada daha uzun).'; $lblTur.Text = ''
        } elseif ($p -gt 0) {
            $Script:CalNotu = ''
            $lblAjan.Text = '●  Ajan ÇALIŞIYOR  (işlem ' + $p + ')'; $lblAjan.ForeColor = $Script:Yesil
            Asama 'Yenile: canli.json'
            $c = Canli-Metni (Canli-Oku)
            $lblSite.Text = $c[0]; $lblTur.Text = $c[1]
        } else {
            $lblAjan.Text = '●  Ajan DURDU'; $lblAjan.ForeColor = $Script:Kirmizi
            if ($Script:CalNotu) { $lblSite.Text = $Script:CalNotu }
            elseif ($Script:HazirNeden) { $lblSite.Text = 'Başlatmadan önce: ' + $Script:HazirNeden }
            else { $lblSite.Text = 'Hazır. "Başlat"a basın.' }
            $lblTur.Text = ''
        }
        $btnBaslat.Enabled = ($p -eq 0 -and -not $Script:Durdurma); $btnDurdur.Enabled = ($p -gt 0 -and -not $Script:Durdurma); $btnYeniden.Enabled = $btnDurdur.Enabled
        if ($chkProgGunluk.Checked) { $kaynak = 'arayuz.log' } else { $kaynak = 'ajan.log' }
        Asama ('Yenile: ' + $kaynak + ' okuma')
        $yeni = Dosya-Kuyruk (Join-Path $Script:Veri $kaynak) 200
        if (-not $yeni -and -not $chkProgGunluk.Checked) { $yeni = '(Ajan henüz günlük yazmadı.)' }
        if ($txtLog.Text -ne $yeni) { $txtLog.Text = $yeni; $txtLog.SelectionStart = $txtLog.Text.Length; $txtLog.ScrollToCaret() }
        # Başlatılan ajan hemen kapandıysa nedenini EKRANA yaz (zamanlayıcıda pencere açılmaz)
        $sb = $Script:SonBaslatilan
        if ($sb -and $sb.HasExited) {
            $Script:SonBaslatilan = $null
            $kod = $sb.ExitCode
            Gunluk ('Ajan süreci kapandı (kod ' + $kod + ').')
            if ($kod -eq 2) { $Script:CalNotu = '✗ Ajan ayarları okuyamadı. 2 · Ayarlar › "Kaydet ve bağlantıyı dene"ye basın.' }
            elseif ($kod -eq 4) { $Script:CalNotu = '' }
            elseif ($kod -ne 0) { $Script:CalNotu = '✗ Ajan başladıktan hemen sonra kapandı (kod ' + $kod + '). Günlüğe ve 2 · Ayarlar › "Kaydet ve bağlantıyı dene" sonucuna bakın.' }
            if ($Script:CalNotu) { $lblSite.Text = $Script:CalNotu }
        }
        $sure = ((Get-Date) - $bas).TotalMilliseconds
        if ($sure -gt 1500) { Gunluk ('Yavaş yenileme: ' + [int]$sure + ' ms') }
        Asama 'boşta'
    }

    function Baslat-Dugmesi {
        Hazirlik-Guncelle
        $h = $Script:HazirNeden
        if ($h) { Mesaj ('Ajan başlatılamaz: ' + $h) 'uyari'; return $false }
        if ((Ajan-Pid) -gt 0) { return $true }
        Remove-Item -LiteralPath (Join-Path $Script:Veri 'DUR') -ErrorAction SilentlyContinue
        if ($Script:BaslatIs) { return $true }
        $Script:CalNotu = ''
        Asama 'Başlat: arka plan iş parçacığı'
        Gunluk 'Ajan başlatılıyor (php-win.exe, arka planda).'
        $Script:BaslatIs = Surec-Arkada (Ajan-Tanimi $Script:A)
        $lblAjan.Text = '●  Ajan başlatılıyor…'; $lblAjan.ForeColor = $Script:Gri
        $btnBaslat.Enabled = $false; $btnDurdur.Enabled = $false; $btnYeniden.Enabled = $false
        Asama 'boşta'
        return $true
    }

    # "Arka plana al" gibi pencere kapanmadan önce başlatmanın bitmesini (pencereyi dondurmadan) bekler.
    function Baslatma-Bekle([int]$sn) {
        $bas = Get-Date
        while ($Script:BaslatIs -and -not $Script:BaslatIs.S.bitti -and ((Get-Date) - $bas).TotalSeconds -lt $sn) {
            [Windows.Forms.Application]::DoEvents()
            Start-Sleep -Milliseconds 100
        }
        Calistir-Yenile
        return (-not $Script:BaslatIs)
    }

    # Bekletmeden durdurur: DUR bayrağı bırakır, gerisini zamanlayıcı izler ($sonraBaslat = yeniden başlat).
    function Durdur-Dugmesi([bool]$sonraBaslat) {
        if ((Ajan-Pid) -eq 0) { if ($sonraBaslat) { [void](Baslat-Dugmesi) }; return }
        Asama 'Durdur: DUR bayrağı'
        [IO.File]::WriteAllText((Join-Path $Script:Veri 'DUR'), (Get-Date).ToString('s'))
        Gunluk 'Durdurma istendi (DUR bayrağı).'
        $Script:Durdurma = @{ bas = Get-Date; sonra_baslat = $sonraBaslat; soruldu = $false }
        Calistir-Yenile
    }

    # Paket indirilen klasörden açıldıysa programı %LOCALAPPDATA%\SeboKopru\uygulama'ya kur / güncelle.
    function Kurulum-Esitle {
        if (Ayni-Klasor $Script:Kaynak $Script:Uygulama) { return }
        if (-not (Test-Path -LiteralPath (Join-Path $Script:Kaynak 'program\ajan.php'))) { return }
        $yeniS = Paket-Surum $Script:Kaynak
        $eskiS = Paket-Surum $Script:Uygulama
        if ($eskiS -and $yeniS -and $yeniS -lt $eskiS) {
            Mesaj ('Bilgisayarda daha yeni bir sürüm (' + $eskiS + ') kurulu; bu paket (' + $yeniS + ') kurulmadı.') 'uyari'
            return
        }
        $calisiyordu = ((Ajan-Pid) -gt 0)
        if ($calisiyordu) { [void](Ajan-Durdur-Bekle 20 $true) }
        if (-not (Test-Path -LiteralPath $Script:Uygulama)) { [void](New-Item -ItemType Directory -Path $Script:Uygulama -Force) }
        $prog = Join-Path $Script:Uygulama 'program'
        if (Test-Path -LiteralPath $prog) { Remove-Item -LiteralPath $prog -Recurse -Force }
        Copy-Item -Path (Join-Path $Script:Kaynak '*') -Destination $Script:Uygulama -Recurse -Force
        Get-ChildItem -LiteralPath $Script:Uygulama -Recurse -File | Unblock-File -ErrorAction SilentlyContinue
        if (-not $Script:A.site_url) { $Script:A.site_url = Paket-Site $Script:Kaynak }
        Ayar-Yaz $Script:A
        try { Kisayollari-Uygula $Script:A } catch { }
        if ($calisiyordu -and -not (Hazir-Mi $Script:A)) { [void](Baslat-Dugmesi) }
        $waNot = Wa-Guncelle-Kurulumda
        if ($eskiS) { $ne = 'güncellendi (' + $eskiS + ' → ' + $yeniS + ')' } else { $ne = 'bilgisayarınıza kuruldu' }
        Mesaj ('SEBO Köprü ' + $ne + '.' + [Environment]::NewLine + [Environment]::NewLine + 'Bundan sonra masaüstündeki "SEBO Köprü" simgesini kullanın; indirdiğiniz zip''i ve açtığınız klasörü silebilirsiniz.' + $(if ($waNot) { [Environment]::NewLine + [Environment]::NewLine + $waNot } else { '' })) 'bilgi'
    }

    function Ana-Ekran {
        Kurulum-Esitle
        Kurulum-Yenile
        Ayarlar-Doldur
        Hazirlik-Guncelle
        Calistir-Yenile
        WaAyar-Doldur
        WaKurulum-Yenile
        $s = Paket-Surum $Script:Uygulama
        if (-not $s) { $s = Paket-Surum $Script:Kaynak }
        $lblSurum.Text = 'Sürüm ' + [string]$s
        if (-not $Script:A.php_tamam -or -not $Script:A.fb_istemci) { $tabs.SelectedTab = $tabKur }
        elseif (Ayar-Denetle $Script:A) { $tabs.SelectedTab = $tabAyar }
        else { $tabs.SelectedTab = $tabCal }
        # Yalnız WhatsApp dinleyicisi kullanılan sunucu: SEBO kurulmamışsa doğrudan 4 · WhatsApp açılır.
        if ((-not $Script:A.php_tamam -or -not $Script:A.fb_istemci) -and (Test-Path -LiteralPath (Join-Path $Script:WaDir 'node_modules\whatsapp-web.js'))) { $tabs.SelectedTab = $tabWa }
        Goster 'ana'
        $timer.Start()
    }

    # PHP'yi kendi ayarlarımızla çalıştırır (arka planda); bitince & $bitince $kod $cikti
    function Php-Calistir([string]$argumanlar, [scriptblock]$bitince, [bool]$sirGerek) {
        $is = Surec-Arkada (Surec-Tanimi (Join-Path $Script:PhpDir 'php.exe') $argumanlar $Script:A $sirGerek $true)
        $t = New-Object Windows.Forms.Timer
        $t.Interval = 300
        $t.Tag = @{ is = $is; p = $null; o = $null; e = $null; bitince = $bitince; bas = Get-Date }
        $t.Add_Tick({
            param($s, $ev)
            $d = $s.Tag
            if (-not $d.p) {
                if (-not (Surec-Bitti $d.is)) {
                    if (((Get-Date) - $d.bas).TotalSeconds -lt 120) { return }
                    $s.Stop(); $s.Dispose(); & $d.bitince (-1) ('İşlem 120 sn içinde açılamadı; takılan adım: ' + $d.is.S.asama); return
                }
                if ($d.is.S.hata) { $s.Stop(); $s.Dispose(); & $d.bitince (-1) ('İşlem açılamadı (' + $d.is.S.asama + '): ' + $d.is.S.hata); return }
                $d.p = $d.is.S.surec; $d.o = $d.is.S.o; $d.e = $d.is.S.e
            }
            $bitti = $d.p.HasExited -and $d.o.IsCompleted -and $d.e.IsCompleted
            if (-not $bitti -and ((Get-Date) - $d.bas).TotalSeconds -gt 120) { try { $d.p.Kill() } catch { }; $bitti = $true }
            if (-not $bitti) { return }
            $s.Stop()
            $cikti = ''
            if ($d.o.IsCompleted) { $cikti += $d.o.Result }
            if ($d.e.IsCompleted) { $cikti += $d.e.Result }
            $kod = -1
            if ($d.p.HasExited) { $kod = $d.p.ExitCode }
            $s.Dispose()
            & $d.bitince $kod $cikti
        })
        $t.Start()
    }

    function Php-Denetle {
        if (-not (Test-Path -LiteralPath (Join-Path $Script:PhpDir 'php.exe'))) { Kurulum-Yenile; return }
        $lblPhpIs.Text = 'PHP denetleniyor…'
        Php-Calistir '-d display_startup_errors=1 -d display_errors=stdout -r "echo PHP_VERSION, PHP_EOL, PHP_INT_SIZE * 8, PHP_EOL; foreach (get_loaded_extensions() as $e) echo strtolower($e), PHP_EOL;"' {
            param($kod, $cikti)
            $eksik = Php-Eksik-Eklentiler $cikti
            $Script:A.php_surum = Php-Surum-Satiri $cikti
            if ($cikti -match '(?m)^32\s*$') { $Script:A.php_mimari = 'x86' } else { $Script:A.php_mimari = 'x64' }
            $Script:A.php_tamam = ($kod -eq 0 -and $eksik.Count -eq 0)
            Ayar-Yaz $Script:A
            Gunluk ('PHP denetimi: kod ' + $kod + ', sürüm ' + $Script:A.php_surum + ', eksik [' + ($eksik -join ',') + ']')
            if ($Script:A.php_tamam) { $lblPhpIs.Text = 'PHP hazır.' }
            else {
                $not = ''
                if ($cikti -match 'not compatible|vcruntime') { $not = ' VC++ çalışma kitaplığı eski: "İndir ve kur"u yeniden deneyin.' }
                elseif ($eksik -contains 'pdo_firebird') {
                    $fbm = ''
                    if ($Script:A.fb_istemci) { $fbm = Dll-Mimari $Script:A.fb_istemci }
                    $not = ' pdo_firebird yüklenemedi: Firebird istemcisi (' + $fbm + ') ile PHP (' + $Script:A.php_mimari + ') aynı mimaride olmalı. Doğru fbclient.dll''i seçip "İndir ve kur"a yeniden basın.'
                }
                $lblPhpIs.Text = ''
                $metin = $cikti.Trim()
                if ($metin.Length -gt 600) { $metin = $metin.Substring(0, 600) + '…' }
                Mesaj ('PHP denetimi başarısız (kod ' + $kod + '). Eksik: ' + ($eksik -join ', ') + '.' + $not + [Environment]::NewLine + [Environment]::NewLine + $metin) 'hata'
            }
            Kurulum-Yenile
        } $false
    }

    function Php-Kur([string]$zipDosya) {
        if (-not $Script:A.fb_istemci) { Mesaj 'Önce Firebird istemcisini bulun ya da seçin: PHP onunla aynı mimaride (64/32 bit) kurulur.' 'uyari'; return }
        if ((Ajan-Pid) -gt 0) {
            if ((Sor 'PHP yeniden kurulurken ajan durdurulmalı. Durdurulsun mu?' '2') -ne 'Yes') { return }
            [void](Ajan-Durdur-Bekle 20 $true)
        }
        $mimari = Dll-Mimari $Script:A.fb_istemci
        if ($mimari -eq 'x86') { $pm = 'x86'; $vm = 'win32' } else { $pm = 'x64'; $vm = 'amd64' }
        $vcGerek = -not (Vc-Yeterli $pm)
        $durum = [hashtable]::Synchronized(@{ metin = 'Başlıyor…' })
        $ps = [powershell]::Create()
        [void]$ps.AddScript($Script:PhpKurIsi)
        [void]$ps.AddArgument(($Script:PhpUrl -f $pm)).AddArgument($zipDosya).AddArgument(($Script:VcUrl -f $vm)).AddArgument($vcGerek)
        [void]$ps.AddArgument($Script:PhpDir).AddArgument((Php-Ini-Metni $Script:PhpDir)).AddArgument($durum)
        $Script:A.php_tamam = $false
        Ayar-Yaz $Script:A
        $Script:Is = @{ ps = $ps; h = $ps.BeginInvoke(); durum = $durum }
        Kurulum-Yenile
        $t = New-Object Windows.Forms.Timer
        $t.Interval = 300
        $t.Add_Tick({
            param($s, $ev)
            $i = $Script:Is
            $lblPhpIs.Text = [string]$i.durum.metin
            if (-not $i.h.IsCompleted) { return }
            $s.Stop(); $s.Dispose()
            $hata = ''
            try { [void]$i.ps.EndInvoke($i.h) } catch { $hata = $_.Exception.Message; if ($_.Exception.InnerException) { $hata = $_.Exception.InnerException.Message } }
            if (-not $hata -and $i.ps.Streams.Error.Count -gt 0) { $hata = [string]$i.ps.Streams.Error[0] }
            $i.ps.Dispose()
            $Script:Is = $null
            if ($hata) {
                $lblPhpIs.Text = ''
                Kurulum-Yenile
                Mesaj ('PHP kurulamadı: ' + $hata + [Environment]::NewLine + [Environment]::NewLine + 'İnternet erişimi yoksa PHP 8.3 NTS zip dosyasını (windows.php.net) başka yerden indirip "Zip dosyasından kur…" ile seçebilirsiniz.') 'hata'
            } else {
                Php-Denetle
            }
        })
        $t.Start()
    }

    # ---- 4 · WhatsApp davranışları ----
    function WaKurulum-Yenile {
        $parca = @()
        $node = Node-Exe
        if (Test-Path -LiteralPath $node) {
            $v = ''; try { $v = [Diagnostics.FileVersionInfo]::GetVersionInfo($node).ProductVersion } catch { }
            $parca += ('✓ Node.js ' + $v)
        } else { $parca += '✗ Node.js yok' }
        $pb = Wa-Paket-Bilgi $Script:WaDir
        if ($null -ne $pb -and (Test-Path -LiteralPath (Join-Path $Script:WaDir 'node_modules\whatsapp-web.js'))) { $parca += ('✓ Dinleyici ' + $pb.surum) } else { $parca += '✗ Dinleyici kurulmadı' }
        if (Wa-Kendi-Chrome-Var) { $parca += '✓ Chrome' }
        elseif (Wa-Sistem-Tarayici) { $parca += ('✓ ' + $(if ((Wa-Sistem-Tarayici) -like '*msedge.exe') { 'Edge' } else { 'Chrome' }) + ' (bilgisayardaki)') }
        else { $parca += '✗ Chrome yok' }
        $t = $parca -join '   ·   '
        $g = Wa-Guncelleme
        if ($g) { $t += [Environment]::NewLine + 'Yeni dinleyici sürümü var (' + $g + '): "Kur / güncelle"ye basın.' }
        elseif ($t.Contains('✗')) { $t += [Environment]::NewLine + 'Kurmak için "Kur / güncelle"ye basın (≈ 150 MB indirilir: nodejs.org + npm + Chrome).' }
        $lblWaKur.Text = $t
        if ($t.Contains('✗')) { $lblWaKur.ForeColor = $Script:Kirmizi } else { $lblWaKur.ForeColor = $Script:Yesil }
        $btnWaKur.Enabled = ($null -eq $Script:WaIs)
        $chkWaOto.Checked = [bool]$Script:A.wa_oto
    }

    function WaAyar-Doldur {
        $s = [string]$Script:A.wa_site
        if (-not $s) { $s = Wa-Site-Turet ([string]$Script:A.site_url) }
        if (-not $s) { $s = Wa-Site-Turet (Paket-Site $Script:Uygulama) }
        $txtWaSite.Text = $s
        $txtWaAnahtar.Text = ''
        if ($Script:A.wa_anahtar_k) { $lblWaAnahtarDurum.Text = '✓ kayıtlı (boş = aynı kalsın)'; $lblWaAnahtarDurum.ForeColor = $Script:Yesil }
        else { $lblWaAnahtarDurum.Text = '✗ girilmedi'; $lblWaAnahtarDurum.ForeColor = $Script:Kirmizi }
    }

    function WaAyar-Kaydet {
        $yeni = @{}
        foreach ($k in $Script:A.Keys) { $yeni[$k] = $Script:A[$k] }
        $yeni.wa_site = $txtWaSite.Text.Trim()
        if ($txtWaAnahtar.Text.Trim()) {
            $an = Anahtar-Bicimi $txtWaAnahtar.Text
            if (-not $an) { return 'Dinleyici anahtarı geçersiz görünüyor (en az 32 karakter, boşluksuz). Sitedeki anahtarı tam olarak kopyalayın.' }
            $yeni.wa_anahtar_k = Gizle $an
        }
        $h = Wa-Denetle $yeni
        if ($h) { return $h }
        Ayar-Yaz $yeni
        $Script:A = $yeni
        WaAyar-Doldur
        Gunluk 'WhatsApp ayarları kaydedildi.'
        return ''
    }

    function Wa-Yenile {
        $bi = $Script:WaBaslatIs
        if ($bi) {
            if (Surec-Bitti $bi) {
                $Script:WaBaslatIs = $null
                if ($bi.S.hata) { $Script:WaNot = '✗ Dinleyici başlatılamadı (' + $bi.S.asama + '): ' + $bi.S.hata }
                else { $Script:WaSonBaslatilan = $bi.S.surec }
            } else {
                $lblWa.Text = '●  Dinleyici başlatılıyor…'; $lblWa.ForeColor = $Script:Gri; $lblWaDetay.Text = 'Şu an: ' + $bi.S.asama
                $btnWaBaslat.Enabled = $false; $btnWaDurdur.Enabled = $false; $btnWaYeniden.Enabled = $false
                return
            }
        }
        $p = Wa-Pid
        $d = $Script:WaDurdurma
        if ($d) {
            if ($p -eq 0) {
                $Script:WaDurdurma = $null
                Gunluk 'WhatsApp dinleyicisi durdu.'
                if ($d.sonra_baslat) { [void](Wa-Baslat-Dugmesi); return }
            } elseif (((Get-Date) - $d.bas).TotalSeconds -gt 30 -and -not $d.soruldu) {
                $d.soruldu = $true
                if ((Sor 'Dinleyici 30 saniyede kapanmadı. Zorla kapatılsın mı? (WhatsApp oturumu korunur; QR yeniden istenmez.)' '2') -eq 'Yes') {
                    [void](Wa-Durdur-Bekle 0 $true)
                    Gunluk 'WhatsApp dinleyicisi zorla kapatıldı.'
                } else { $Script:WaDurdurma = $null }
                return
            }
        }
        if ($Script:WaDurdurma) {
            $lblWa.Text = '●  Dinleyici durduruluyor…'; $lblWa.ForeColor = $Script:Gri
            $lblWaDetay.Text = 'Tarayıcı düzgün kapatılıyor (birkaç saniye).'
        } elseif ($p -gt 0) {
            $Script:WaNot = ''
            $c = Wa-Durum-Metni (Wa-Durum-Oku)
            $lblWa.Text = '●  ÇALIŞIYOR — ' + $c[0]; $lblWa.ForeColor = $Script:Yesil
            $lblWaDetay.Text = $c[1]
        } else {
            $lblWa.Text = '●  Dinleyici DURDU'; $lblWa.ForeColor = $Script:Kirmizi
            $h = Wa-Hazir-Mi $Script:A
            if ($Script:WaNot) { $lblWaDetay.Text = $Script:WaNot }
            elseif ($h) { $lblWaDetay.Text = 'Başlatmadan önce: ' + $h }
            else { $lblWaDetay.Text = 'Hazır. "Başlat"a basın.' }
        }
        $btnWaBaslat.Enabled = ($p -eq 0 -and -not $Script:WaDurdurma -and $null -eq $Script:WaIs)
        $btnWaDurdur.Enabled = ($p -gt 0 -and -not $Script:WaDurdurma)
        $btnWaYeniden.Enabled = $btnWaDurdur.Enabled
        $kaynak = Wa-Dosya 'wa.log'
        if ($Script:WaIs -or -not (Test-Path -LiteralPath $kaynak)) { $kaynak = Wa-Dosya 'wa_kurulum.log' }
        $yeni = Dosya-Kuyruk $kaynak 200
        if (-not $yeni) { $yeni = '(Henüz günlük yok.)' }
        if ($txtWaLog.Text -ne $yeni) { $txtWaLog.Text = $yeni; $txtWaLog.SelectionStart = $txtWaLog.Text.Length; $txtWaLog.ScrollToCaret() }
        $sb = $Script:WaSonBaslatilan
        if ($sb -and $sb.HasExited) {
            $Script:WaSonBaslatilan = $null
            Gunluk ('WhatsApp dinleyicisi kapandı (kod ' + $sb.ExitCode + ').')
            if ($sb.ExitCode -ne 0) { $Script:WaNot = '✗ Dinleyici başladıktan hemen sonra kapandı (kod ' + $sb.ExitCode + '). Aşağıdaki günlüğe bakın.'; $lblWaDetay.Text = $Script:WaNot }
        }
    }

    function Wa-Baslat-Dugmesi {
        $h = Wa-Hazir-Mi $Script:A
        if ($h) { Mesaj ('Dinleyici başlatılamaz: ' + $h) 'uyari'; return $false }
        if ((Wa-Pid) -gt 0 -or $Script:WaBaslatIs) { return $true }
        Remove-Item -LiteralPath (Wa-Dosya 'wa.dur') -ErrorAction SilentlyContinue
        $Script:WaNot = ''
        Gunluk 'WhatsApp dinleyicisi başlatılıyor (node.exe, penceresiz).'
        $Script:WaBaslatIs = Surec-Arkada (Wa-Tanimi $Script:A)
        Wa-Yenile
        return $true
    }

    function Wa-Durdur-Dugmesi([bool]$sonraBaslat) {
        if ((Wa-Pid) -eq 0) { if ($sonraBaslat) { [void](Wa-Baslat-Dugmesi) }; return }
        [IO.File]::WriteAllText((Wa-Dosya 'wa.dur'), (Get-Date).ToString('s'))
        Gunluk 'WhatsApp dinleyicisi için durdurma istendi.'
        $Script:WaDurdurma = @{ bas = Get-Date; sonra_baslat = $sonraBaslat; soruldu = $false }
        Wa-Yenile
    }

    function Wa-Kur {
        if ($Script:WaIs) { return }
        $calisiyordu = ((Wa-Pid) -gt 0)
        if ($calisiyordu) {
            if ((Sor 'Kurulum için dinleyici durdurulmalı (sonra yeniden başlatılır). Durdurulsun mu?' '2') -ne 'Yes') { return }
            $form.Cursor = [Windows.Forms.Cursors]::WaitCursor
            try { [void](Wa-Durdur-Bekle 30 $true) } finally { $form.Cursor = [Windows.Forms.Cursors]::Default }
        }
        try { [void](Wa-Program-Esitle) } catch { Mesaj ('Dinleyici dosyaları kopyalanamadı: ' + $_.Exception.Message) 'hata'; return }
        $nodeGerek = -not (Test-Path -LiteralPath (Node-Exe))
        $durum = [hashtable]::Synchronized(@{ metin = 'Başlıyor…' })
        $ps = [powershell]::Create()
        [void]$ps.AddScript($Script:WaKurIsi)
        [void]$ps.AddArgument($Script:NodeDir).AddArgument($Script:WaDir).AddArgument((Node-Mimari)).AddArgument($nodeGerek).AddArgument($durum).AddArgument((Wa-Dosya 'wa_kurulum.log'))
        $Script:WaIs = @{ ps = $ps; h = $ps.BeginInvoke(); durum = $durum; sonra_baslat = $calisiyordu }
        Gunluk ('WhatsApp dinleyicisi kurulumu başladı (Node.js indirilecek: ' + $nodeGerek + ').')
        WaKurulum-Yenile
        $t = New-Object Windows.Forms.Timer
        $t.Interval = 400
        $t.Add_Tick({
            param($s, $ev)
            $i = $Script:WaIs
            $lblWaIs.Text = [string]$i.durum.metin
            if (-not $i.h.IsCompleted) { return }
            $s.Stop(); $s.Dispose()
            $hata = ''
            try { [void]$i.ps.EndInvoke($i.h) } catch { $hata = $_.Exception.Message; if ($_.Exception.InnerException) { $hata = $_.Exception.InnerException.Message } }
            if (-not $hata -and $i.ps.Streams.Error.Count -gt 0) { $hata = [string]$i.ps.Streams.Error[0] }
            $i.ps.Dispose()
            $Script:WaIs = $null
            WaKurulum-Yenile
            if ($hata) {
                $lblWaIs.Text = ''
                Gunluk ('WhatsApp kurulumu başarısız: ' + $hata)
                Mesaj ('WhatsApp dinleyicisi kurulamadı: ' + $hata + [Environment]::NewLine + [Environment]::NewLine + 'Ayrıntı: ' + (Wa-Dosya 'wa_kurulum.log')) 'hata'
            } else {
                $lblWaIs.Text = 'Kurulum tamam.'
                Gunluk 'WhatsApp dinleyicisi kuruldu.'
                if ($i.sonra_baslat -or -not (Wa-Hazir-Mi $Script:A)) { [void](Wa-Baslat-Dugmesi) }
                elseif (Wa-Denetle $Script:A) { Mesaj 'Kurulum tamam. Şimdi "Bağlantı" bölümüne sitedeki dinleyici anahtarını girip Kaydet''e, sonra Başlat''a basın.' 'bilgi' }
            }
            Wa-Yenile
        })
        $t.Start()
    }

    # Program güncellendiyse (Kurulum-Esitle) kurulu dinleyicinin betiklerini de güncelle.
    function Wa-Guncelle-Kurulumda {
        if (-not (Test-Path -LiteralPath (Join-Path $Script:WaDir 'node_modules\whatsapp-web.js'))) { return '' }
        if (-not (Wa-Guncelleme)) { return '' }
        $calisiyordu = ((Wa-Pid) -gt 0)
        if ($calisiyordu) { [void](Wa-Durdur-Bekle 30 $true) }
        try { $degisti = Wa-Program-Esitle } catch { Gunluk ('WhatsApp dinleyicisi güncellenemedi: ' + $_.Exception.Message); return '' }
        if ($degisti) { return 'WhatsApp dinleyicisinin yeni sürümü yeni kitaplık istiyor: 4 · WhatsApp › "Kur / güncelle"ye basın.' }
        if ($calisiyordu) { try { [void](Wa-Baslat $Script:A) } catch { Gunluk ('WhatsApp dinleyicisi yeniden başlatılamadı: ' + $_.Exception.Message) } }
        return ''
    }

    # ---- olaylar ----
    $btnYeni.Add_Click({
        $h = Sifre-Kurali $txtYeni1.Text $txtYeni2.Text
        if ($h) { $lblYeniHata.Text = $h; return }
        Sifre-Belirle $Script:A $txtYeni1.Text
        Ayar-Yaz $Script:A
        $txtYeni1.Text = ''; $txtYeni2.Text = ''
        Ana-Ekran
    })

    $btnGiris.Add_Click({
        if (Sifre-Dogru $Script:A $txtGiris.Text) {
            $txtGiris.Text = ''; $lblGirisHata.Text = ''; $Script:Yanlis = 0
            Ana-Ekran
            return
        }
        $txtGiris.Text = ''
        $Script:Yanlis++
        if ($Script:Yanlis -ge 5) {
            $btnGiris.Enabled = $false; $txtGiris.Enabled = $false
            $lblGirisHata.Text = 'Çok fazla yanlış deneme. 30 saniye bekleyin.'
            $bt = New-Object Windows.Forms.Timer; $bt.Interval = 30000
            $bt.Add_Tick({ param($s, $ev) $s.Stop(); $s.Dispose(); $Script:Yanlis = 0; $btnGiris.Enabled = $true; $txtGiris.Enabled = $true; $lblGirisHata.Text = ''; $txtGiris.Focus() | Out-Null })
            $bt.Start()
        } else {
            $lblGirisHata.Text = 'Şifre yanlış.'
        }
    })

    $lnkUnuttum.Add_LinkClicked({
        $m = 'Şifre kurtarılamaz. Sıfırlarsanız:' + [Environment]::NewLine + '• ajan durdurulur,' + [Environment]::NewLine + '• WhatsApp dinleyicisi durdurulur,' + [Environment]::NewLine + '• kayıtlı köprü anahtarı, Firebird parolası ve dinleyici anahtarı silinir (yeniden girmeniz gerekir),' + [Environment]::NewLine + '• yeni bir program şifresi belirlersiniz.' + [Environment]::NewLine + [Environment]::NewLine + 'Sıfırlansın mı?'
        if ((Sor $m '2') -ne 'Yes') { return }
        [void](Ajan-Durdur-Bekle 10 $true)
        [void](Wa-Durdur-Bekle 10 $true)
        $eski = $Script:A
        $Script:A = Ayar-Varsayilan
        foreach ($k in @('site_url', 'host', 'port', 'db', 'user', 'fb_istemci', 'php_mimari', 'php_surum', 'php_tamam', 'masaustu', 'oto_baslat', 'wa_site', 'wa_oto')) { $Script:A[$k] = $eski[$k] }
        Ayar-Yaz $Script:A
        Remove-Item -LiteralPath $Script:AyarPhp, (Join-Path $Script:Veri 'canli.json') -ErrorAction SilentlyContinue
        Goster 'yeni'
    })

    $btnFbBul.Add_Click({
        $form.Cursor = [Windows.Forms.Cursors]::WaitCursor
        try { $adaylar = @(Fbclient-Ara) } finally { $form.Cursor = [Windows.Forms.Cursors]::Default }
        if ($adaylar.Count -eq 0) { Mesaj 'Bu bilgisayarda fbclient.dll bulunamadı. "Dosya seç…" ile kendiniz gösterin (SEBO''nun ya da Firebird''ün kurulum klasöründe olur).' 'uyari'; return }
        $Script:A.fb_istemci = Fbclient-Yerellestir $adaylar[0].yol
        Ayar-Yaz $Script:A
        Gunluk ('Firebird istemcisi: ' + $Script:A.fb_istemci)
        Kurulum-Yenile
        if ($Script:A.php_tamam -and $Script:A.php_mimari -ne $adaylar[0].mimari) { Mesaj 'Bulunan Firebird istemcisinin mimarisi kurulu PHP''den farklı; "İndir ve kur"a yeniden basın.' 'uyari' }
    })

    $btnFbSec.Add_Click({
        $d = New-Object Windows.Forms.OpenFileDialog
        $d.Title = 'fbclient.dll dosyasını seçin'
        $d.Filter = 'Firebird istemcisi (fbclient.dll)|fbclient.dll|DLL dosyaları (*.dll)|*.dll'
        if ($d.ShowDialog($form) -ne 'OK') { return }
        $m = Dll-Mimari $d.FileName
        if (-not $m) { Mesaj 'Bu dosya geçerli bir Windows DLL''i değil.' 'hata'; return }
        if ([IO.Path]::GetFileName($d.FileName) -ine 'fbclient.dll') { Mesaj 'Dosyanın adı fbclient.dll olmalı (gds32.dll ise aynı klasörde fbclient.dll arayın).' 'uyari'; return }
        $Script:A.fb_istemci = Fbclient-Yerellestir $d.FileName
        Ayar-Yaz $Script:A
        Gunluk ('Firebird istemcisi: ' + $Script:A.fb_istemci)
        Kurulum-Yenile
    })

    $btnPhpKur.Add_Click({ Php-Kur '' })
    $btnPhpZip.Add_Click({
        $d = New-Object Windows.Forms.OpenFileDialog
        $d.Title = 'PHP 8.3 NTS Windows zip paketini seçin'
        $d.Filter = 'Zip (*.zip)|*.zip'
        if ($d.ShowDialog($form) -eq 'OK') { Php-Kur $d.FileName }
    })
    $btnPhpDenetle.Add_Click({ Php-Denetle })

    $chkMasa.Add_Click({ $Script:A.masaustu = $chkMasa.Checked; Ayar-Yaz $Script:A; try { Kisayollari-Uygula $Script:A } catch { Mesaj ('Kısayol yazılamadı: ' + $_.Exception.Message) 'hata' } })
    $chkOto.Add_Click({ $Script:A.oto_baslat = $chkOto.Checked; Ayar-Yaz $Script:A; try { Kisayollari-Uygula $Script:A } catch { Mesaj ('Kısayol yazılamadı: ' + $_.Exception.Message) 'hata' } })
    $btnKurIleri.Add_Click({ $tabs.SelectedTab = $tabAyar })

    $btnDb.Add_Click({
        $d = New-Object Windows.Forms.OpenFileDialog
        $d.Title = 'SEBO veritabanı dosyasını seçin'
        $d.Filter = 'Firebird veritabanı (*.fdb;*.gdb)|*.fdb;*.gdb|Tüm dosyalar (*.*)|*.*'
        try { if ($txtDb.Text -and (Test-Path -LiteralPath (Split-Path -Parent $txtDb.Text))) { $d.InitialDirectory = Split-Path -Parent $txtDb.Text } } catch { }
        if ($d.ShowDialog($form) -eq 'OK') {
            $txtDb.Text = $d.FileName
            if ($d.FileName.StartsWith('\\')) { Mesaj 'Ağ yolu seçtiniz. Firebird ağ yolunu kabul etmez: dosyanın bulunduğu makinedeki yolu (ör. D:\SEBO\DATA\…) yazın ve "Firebird sunucusu" alanına o makinenin adını girin.' 'uyari' }
        }
    })

    $btnKaydet.Add_Click({
        $h = Ayarlar-Kaydet
        if ($h) { Mesaj $h 'uyari'; return }
        $txtDeneSonuc.Text = 'Kaydedildi. ' + (Get-Date).ToString('HH:mm:ss')
        if ((Ajan-Pid) -gt 0) { $txtDeneSonuc.Text += [Environment]::NewLine + 'Ajan çalışıyor: yeni ayarların geçmesi için 3 · Çalıştır › "Yeniden başlat"a basın.' }
    })

    $btnDene.Add_Click({
        $h = Ayarlar-Kaydet
        if ($h) { Mesaj $h 'uyari'; return }
        $h = Hazir-Mi $Script:A
        if ($h) { $txtDeneSonuc.Text = 'Denenemedi: ' + $h; return }
        $btnDene.Enabled = $false
        $txtDeneSonuc.Text = 'Kaydedildi. Bağlantı deneniyor (Firebird + site)…'
        try { Php-Calistir ('-d display_startup_errors=1 -d display_errors=stderr "' + (Join-Path $Script:Uygulama 'program\ajan.php') + '" --dene') {
            param($kod, $cikti)
            $btnDene.Enabled = $true
            $s = $cikti.Trim() + [Environment]::NewLine + [Environment]::NewLine
            if ($kod -eq 0) { $s += '✓ TAMAM — Firebird ve site bağlantısı çalışıyor. 3 · Çalıştır sekmesinden ajanı başlatabilirsiniz.' }
            else {
                $s += '✗ Sorun var (kod ' + $kod + ').'
                if ($cikti -match 'Firebird: HATA') { $s += ' Firebird sunucusu / veritabanı yolu / kullanıcı / parolayı kontrol edin.' }
                if ($cikti -match 'Site: HATA') { $s += ' Site adresini ve köprü anahtarını kontrol edin (anahtar sitede yeniden üretildiyse yenisini girin).' }
            }
            $txtDeneSonuc.Text = $s
        } $true } catch { $btnDene.Enabled = $true; $txtDeneSonuc.Text = 'Denenemedi: ' + $_.Exception.Message }
    })

    $btnBaslat.Add_Click({ Guvenli { [void](Baslat-Dugmesi) } 'Başlat' })
    $btnDurdur.Add_Click({ Guvenli { Durdur-Dugmesi $false } 'Durdur' })
    $btnYeniden.Add_Click({ Guvenli { Durdur-Dugmesi $true } 'Yeniden başlat' })
    $chkProgGunluk.Add_Click({ Guvenli { Calistir-Yenile } 'Günlük' })
    $btnWaKur.Add_Click({ Guvenli { Wa-Kur } 'WhatsApp kur' })
    $btnWaKaydet.Add_Click({
        Guvenli {
            $h = WaAyar-Kaydet
            if ($h) { Mesaj $h 'uyari'; return }
            $lblWaIs.Text = 'Kaydedildi. ' + (Get-Date).ToString('HH:mm:ss')
            if ((Wa-Pid) -gt 0) { $lblWaIs.Text += ' — yeni ayarın geçmesi için "Yeniden başlat"a basın.' }
            Wa-Yenile
        } 'WhatsApp kaydet'
    })
    $chkWaOto.Add_Click({ $Script:A.wa_oto = $chkWaOto.Checked; Ayar-Yaz $Script:A; try { Kisayollari-Uygula $Script:A } catch { Mesaj ('Kısayol yazılamadı: ' + $_.Exception.Message) 'hata' } })
    $btnWaBaslat.Add_Click({ Guvenli { [void](Wa-Baslat-Dugmesi) } 'WhatsApp başlat' })
    $btnWaDurdur.Add_Click({ Guvenli { Wa-Durdur-Dugmesi $false } 'WhatsApp durdur' })
    $btnWaYeniden.Add_Click({ Guvenli { Wa-Durdur-Dugmesi $true } 'WhatsApp yeniden başlat' })

    $tabs.Add_SelectedIndexChanged({ Guvenli { if ($tabs.SelectedTab -eq $tabCal) { Hazirlik-Guncelle; Calistir-Yenile }; if ($tabs.SelectedTab -eq $tabWa) { WaKurulum-Yenile; Wa-Yenile } } 'Sekme' })
    $timer.Add_Tick({
        $Script:Nobet.zaman = [DateTime]::UtcNow.Ticks
        if ($Script:Yenileniyor) { return }
        if (-not $pnlAna.Visible) { return }
        $ajanYenile = ($tabs.SelectedTab -eq $tabCal -or $Script:Durdurma -or $Script:BaslatIs)
        $waYenile = ($tabs.SelectedTab -eq $tabWa -or $Script:WaDurdurma -or $Script:WaBaslatIs)
        if (-not ($ajanYenile -or $waYenile)) { return }
        $Script:Yenileniyor = $true
        try { if ($ajanYenile) { Calistir-Yenile }; if ($waYenile) { Wa-Yenile } } catch { Gunluk ('Yenileme hatası: ' + $_.Exception.Message + ' @ ' + $_.InvocationInfo.ScriptLineNumber) } finally { $Script:Yenileniyor = $false }
    })

    $btnArka.Add_Click({
        # Yalnız WhatsApp dinleyicisi kullanılıyorsa (SEBO ajanı kurulmamış) sormadan kapat.
        if ((Ajan-Pid) -eq 0 -and (Hazir-Mi $Script:A) -and (Wa-Pid) -gt 0) { Gunluk 'Arka plana alındı (yalnız WhatsApp dinleyicisi çalışıyor).'; $form.Close(); return }
        if ((Ajan-Pid) -eq 0) {
            $h = Hazir-Mi $Script:A
            if (-not $h) {
                $c = Sor 'Ajan çalışmıyor. Başlatılıp arka plana alınsın mı?' '3'
                if ($c -eq 'Cancel') { return }
                if ($c -eq 'Yes') {
                    if (-not (Baslat-Dugmesi)) { return }
                    if (-not (Baslatma-Bekle 60)) { Mesaj ('Ajan 60 sn içinde başlatılamadı (şu an: ' + $Script:BaslatIs.S.asama + '). Pencere açık kalıyor; program günlüğüne bakın.') 'uyari'; return }
                    if ($Script:CalNotu) { Mesaj $Script:CalNotu 'hata'; return }
                }
            } elseif ((Sor ('Ajan çalışmıyor (' + $h + '). Program yine de kapatılsın mı?') '2') -ne 'Yes') { return }
        }
        Gunluk 'Arka plana alındı (pencere kapandı).'
        $form.Close()
    })

    $btnSifreDegis.Add_Click({
        $f = New-Object Windows.Forms.Form
        $f.SuspendLayout(); $f.AutoScaleDimensions = New-Object Drawing.SizeF(96, 96); $f.AutoScaleMode = [Windows.Forms.AutoScaleMode]::Dpi
        $f.Text = 'Şifreyi değiştir'; $f.ClientSize = New-Object Drawing.Size(420, 210); $f.StartPosition = 'CenterParent'
        $f.FormBorderStyle = 'FixedDialog'; $f.MaximizeBox = $false; $f.MinimizeBox = $false; $f.Font = $font
        [void](Nesne 'Label' $f 15 20 150 24 'Şu anki şifre'); $e0 = Nesne 'TextBox' $f 170 17 230 26 ''; $e0.UseSystemPasswordChar = $true
        [void](Nesne 'Label' $f 15 58 150 24 'Yeni şifre'); $e1 = Nesne 'TextBox' $f 170 55 230 26 ''; $e1.UseSystemPasswordChar = $true
        [void](Nesne 'Label' $f 15 96 150 24 'Yeni şifre (tekrar)'); $e2 = Nesne 'TextBox' $f 170 93 230 26 ''; $e2.UseSystemPasswordChar = $true
        $ok = Nesne 'Button' $f 170 140 110 34 'Değiştir'; $ip = Nesne 'Button' $f 290 140 110 34 'Vazgeç'
        $ip.DialogResult = 'Cancel'; $f.CancelButton = $ip; $f.AcceptButton = $ok
        $f.ResumeLayout($false)
        $ok.Add_Click({
            if (-not (Sifre-Dogru $Script:A $e0.Text)) { Mesaj 'Şu anki şifre yanlış.' 'hata'; return }
            $h = Sifre-Kurali $e1.Text $e2.Text
            if ($h) { Mesaj $h 'uyari'; return }
            Sifre-Belirle $Script:A $e1.Text
            Ayar-Yaz $Script:A
            $f.DialogResult = 'OK'
            $f.Close()
        })
        if ($f.ShowDialog($form) -eq 'OK') { Mesaj 'Şifre değiştirildi.' 'bilgi' }
        $f.Dispose()
    })

    $form.Add_FormClosing({
        param($s, $ev)
        if ($null -ne $Script:Is) {
            if ((Sor 'PHP kurulumu sürüyor. Yine de kapatılsın mı? (Kurulum yarıda kalır.)' '2') -ne 'Yes') { $ev.Cancel = $true; return }
        }
        if ($null -ne $Script:WaIs) {
            if ((Sor 'WhatsApp dinleyicisi kurulumu sürüyor. Yine de kapatılsın mı? (Kurulum yarıda kalır; "Kur / güncelle" ile yeniden denenir.)' '2') -ne 'Yes') { $ev.Cancel = $true; return }
        }
        $timer.Stop()
    })

    # Nabız: pencere iş parçacığı boştayken her saniye bekçiye "yaşıyorum" der
    $nabiz = New-Object Windows.Forms.Timer
    $nabiz.Interval = 1000
    $nabiz.Add_Tick({ $Script:Nobet.zaman = [DateTime]::UtcNow.Ticks })
    $nabiz.Start()
    $Script:Nobet.dosya = Join-Path $Script:Veri 'arayuz.log'
    $Script:Nobet.bitti = $false
    $nobetPs = $null
    try {
        if (Test-Path -LiteralPath $Script:Veri) {
            $nobetPs = [powershell]::Create()
            [void]$nobetPs.AddScript($Script:NobetIsi).AddArgument($Script:Nobet)
            [void]$nobetPs.BeginInvoke()
        }
    } catch { $nobetPs = $null }

    $form.ResumeLayout($false)
    $form.Add_Shown({ $form.Activate() })
    if ($Script:A.sifre_ozet) { Goster 'giris' } else { Goster 'yeni' }
    [void]$form.ShowDialog()
    $Script:Nobet.bitti = $true
    $nabiz.Stop()
    Gunluk 'Program penceresi kapandı.'
    $form.Dispose()
}

# =========================================================
# Giriş noktası
# =========================================================
if ($env:SEBO_KOPRU_ARAYUZ_TEST -eq '1') { return }   # testler yalnız fonksiyonları yükler

if ($Arkaplan) {
    # Oturum açılışı: pencere yok, şifre yok; işaretli olan (ajan / WhatsApp dinleyicisi) hazırsa ve çalışmıyorsa başlatılır.
    $a = $null
    try { $a = Ayar-Oku } catch { }
    if ($a) {
        try {
            if ($a.oto_baslat -and -not (Hazir-Mi $a) -and (Ajan-Pid) -eq 0) {
                Remove-Item -LiteralPath (Join-Path $Script:Veri 'DUR') -ErrorAction SilentlyContinue
                Gunluk 'Oturum açılışı: ajan arka planda başlatılıyor.'
                [void](Ajan-Baslat $a)
            }
        } catch { Gunluk ('Oturum açılışı: ajan başlatılamadı: ' + $_.Exception.Message) }
        try {
            if ($a.wa_oto -and -not (Wa-Hazir-Mi $a) -and (Wa-Pid) -eq 0) {
                Gunluk 'Oturum açılışı: WhatsApp dinleyicisi arka planda başlatılıyor.'
                [void](Wa-Baslat $a)
            }
        } catch { Gunluk ('Oturum açılışı: WhatsApp dinleyicisi başlatılamadı: ' + $_.Exception.Message) }
    }
    exit 0
}

$mutex = New-Object Threading.Mutex($false, 'Local\SeboKopruArayuz')
if (-not $mutex.WaitOne(0)) {
    Add-Type -AssemblyName System.Windows.Forms
    [void][Windows.Forms.MessageBox]::Show('SEBO Köprü penceresi zaten açık (görev çubuğuna bakın).', 'SEBO Köprü')
    exit 0
}
try {
    Arayuz-Calistir
} catch {
    try {
        Add-Type -AssemblyName System.Windows.Forms
        [void][Windows.Forms.MessageBox]::Show('Beklenmeyen hata: ' + $_.Exception.Message + [Environment]::NewLine + [Environment]::NewLine + $_.ScriptStackTrace, 'SEBO Köprü', 'OK', 'Error')
    } catch { }
} finally {
    $mutex.ReleaseMutex()
    $mutex.Dispose()
}
exit 0
