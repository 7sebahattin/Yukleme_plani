# scripts/_sebo_kopru_arayuz_testi.ps1 — tools/sebo_kopru/kopru_arayuz.ps1'in arayüzsüz fonksiyonlarını sınar.
# Çağıran: scripts/sebo_kopru_arayuz_smoke.php (pwsh varsa). Çıktı: her satır "PASS …" / "FAIL …".
param([string]$Veri, [string]$Php)
$ErrorActionPreference = 'Stop'
$env:SEBO_KOPRU_ARAYUZ_TEST = '1'
$env:SEBO_KOPRU_VERI = $Veri
. (Join-Path $PSScriptRoot '../tools/sebo_kopru/kopru_arayuz.ps1')

function Ok([string]$ad, [bool]$kosul, [string]$ek) { if ($kosul) { "PASS $ad" } else { "FAIL $ad $ek" } }

# --- şifre ---
$a = Ayar-Varsayilan
Sifre-Belirle $a 'Gizli-123'
Ok 'şifre: doğru şifre kabul' (Sifre-Dogru $a 'Gizli-123') ''
Ok 'şifre: yanlış şifre ret' (-not (Sifre-Dogru $a 'gizli-123')) ''
Ok 'şifre: boş özetle her şey ret' (-not (Sifre-Dogru (Ayar-Varsayilan) '')) ''
Ok 'şifre: düz metin saklanmaz, PBKDF2 tekrar ≥ 100000' (($a.sifre_ozet -ne 'Gizli-123') -and ([int]$a.sifre_tekrar -ge 100000) -and $a.sifre_tuz.Length -ge 20) ''
$b = Ayar-Varsayilan; Sifre-Belirle $b 'Gizli-123'
Ok 'şifre: her belirlemede farklı tuz' ($a.sifre_tuz -ne $b.sifre_tuz -and $a.sifre_ozet -ne $b.sifre_ozet) ''
Ok 'şifre kuralı: kısa' ((Sifre-Kurali '12345' '12345') -ne '') ''
Ok 'şifre kuralı: uyuşmuyor' ((Sifre-Kurali '123456' '123457') -ne '') ''
Ok 'şifre kuralı: geçerli' ((Sifre-Kurali '123456' '123456') -eq '') ''

# --- ayar.json gidiş-dönüş ---
$a.site_url = 'https://ornek.test/sebo_kopru.php'; $a.php_tamam = $true; $a.oto_baslat = $false; $a.db = 'D:\SEBO\DATA\ASYA.FDB'
Ayar-Yaz $a
$o = Ayar-Oku
Ok 'arayuz.json: değerler ve bool korunur' ($o.site_url -eq $a.site_url -and $o.php_tamam -eq $true -and $o.oto_baslat -eq $false -and $o.db -eq 'D:\SEBO\DATA\ASYA.FDB' -and (Sifre-Dogru $o 'Gizli-123')) ''
Ok 'arayuz.json: geçici dosya kalmaz' (-not (Test-Path (Join-Path $Veri 'arayuz.json.tmp'))) ''

# --- PHP dizesi + ayar.php ---
Ok 'Php-Dize: ters bölü ve tek tırnak kaçışı' ((Php-Dize "D:\a'b\") -eq "'D:\\a\'b\\'") (Php-Dize "D:\a'b\")
$ret = $false; try { [void](Php-Dize "a`nb") } catch { $ret = $true }
Ok 'Php-Dize: satır sonu reddedilir (ayar.php''ye kod sızmaz)' $ret ''
$ayar = Ayar-Varsayilan
$ayar.site_url = 'https://ornek.test/sebo_kopru.php'; $ayar.host = 'localhost'; $ayar.port = '3050'
$ayar.db = "D:\SEBO\DATA\O'NEIL\ASYA.FDB"; $ayar.user = 'SYSDBA'; $ayar.anahtar_k = 'x'; $ayar.pass_k = 'y'
Ayar-Php-Yaz $ayar
$metin = [IO.File]::ReadAllText($Script:AyarPhp)
Ok 'ayar.php: sır alanı yok (anahtar/pass yazılmaz)' (-not ($metin -match "'anahtar'|'pass'")) ''
Ok 'ayar.php: BOM yok, <?php ile başlar' ($metin.StartsWith('<?php')) ''
if ($Php) {
    $env:SEBO_KOPRU_ANAHTAR = ('k' * 40)
    $env:SEBO_FB_PASS = 'masterkey-ornek'
    $kod = 'require $argv[1]; $a = ajan_ayar_yukle($argv[2]); echo json_encode([$a["site_url"], $a["anahtar"], $a["fb"]["db"], $a["fb"]["user"], $a["fb"]["pass"], $a["fb"]["host"], $a["veri_klasoru"]]);'
    $lib = Join-Path $PSScriptRoot '../tools/sebo_kopru/kopru_lib.php'
    $cikti = & $Php -r $kod $lib $Script:AyarPhp 2>&1 | Out-String
    $j = $null; try { $j = $cikti | ConvertFrom-Json } catch { }
    Ok 'ajan ayar.php''yi okur; anahtar ve parola ortam değişkeninden gelir' ($null -ne $j -and $j[0] -eq 'https://ornek.test/sebo_kopru.php' -and $j[1] -eq ('k' * 40) -and $j[2] -eq "D:\SEBO\DATA\O'NEIL\ASYA.FDB" -and $j[3] -eq 'SYSDBA' -and $j[4] -eq 'masterkey-ornek' -and $j[5] -eq 'localhost' -and $j[6] -eq $Veri) $cikti
    Remove-Item Env:SEBO_KOPRU_ANAHTAR
    $cikti = & $Php -r $kod $lib $Script:AyarPhp 2>&1 | Out-String
    Ok 'ajan: ortamda anahtar yoksa açık hata (anahtar eksik)' ($cikti -match 'anahtar') $cikti
    Remove-Item Env:SEBO_FB_PASS
}

# --- ayar denetimi ---
$g = Ayar-Varsayilan
$g.site_url = 'https://ornek.test/sebo_kopru.php'; $g.anahtar_k = 'x'; $g.db = 'D:\SEBO\A.FDB'; $g.user = 'SYSDBA'; $g.pass_k = 'y'
Ok 'Ayar-Denetle: tam ayar geçerli' ((Ayar-Denetle $g) -eq '') (Ayar-Denetle $g)
$h = $g.Clone(); $h.site_url = 'http://ornek.test/x'; Ok 'Ayar-Denetle: http reddedilir' ((Ayar-Denetle $h) -match 'https') ''
$h = $g.Clone(); $h.db = '\\SUNUCU\SEBO\A.FDB'; Ok 'Ayar-Denetle: ağ yolu reddedilir' ((Ayar-Denetle $h) -match 'ağ yolu') ''
$h = $g.Clone(); $h.port = '70000'; Ok 'Ayar-Denetle: port aralığı' ((Ayar-Denetle $h) -match 'Port') ''
$h = $g.Clone(); $h.db = 'D:\A;B.FDB'; Ok 'Ayar-Denetle: ; reddedilir' ((Ayar-Denetle $h) -ne '') ''
$h = $g.Clone(); $h.pass_k = ''; Ok 'Ayar-Denetle: parola zorunlu' ((Ayar-Denetle $h) -match 'parola') ''
$h = $g.Clone(); $h.anahtar_k = ''; Ok 'Ayar-Denetle: anahtar zorunlu' ((Ayar-Denetle $h) -match 'anahtar') ''
Ok 'Anahtar-Bicimi: kısa ret' ((Anahtar-Bicimi 'abc') -eq '') ''
Ok 'Anahtar-Bicimi: boşluklu ret' ((Anahtar-Bicimi ('a' * 20 + ' ' + 'b' * 20)) -eq '') ''
Ok 'Anahtar-Bicimi: kenar boşluğu kırpılır' ((Anahtar-Bicimi ('  ' + 'a' * 40 + ' ')) -eq ('a' * 40)) ''

# --- DLL mimarisi (sentetik PE) ---
function Sahte-Pe([int]$makine) {
    $b = New-Object byte[] 128
    $b[0] = 0x4D; $b[1] = 0x5A; $b[0x3C] = 0x40
    $b[0x40] = 0x50; $b[0x41] = 0x45
    $b[0x44] = [byte]($makine -band 0xFF); $b[0x45] = [byte](($makine -shr 8) -band 0xFF)
    $f = Join-Path $Veri ('pe_' + $makine + '.dll'); [IO.File]::WriteAllBytes($f, $b); return $f
}
Ok 'Dll-Mimari: x64' ((Dll-Mimari (Sahte-Pe 0x8664)) -eq 'x64') ''
Ok 'Dll-Mimari: x86' ((Dll-Mimari (Sahte-Pe 0x14C)) -eq 'x86') ''
Ok 'Dll-Mimari: tanınmayan makine' ((Dll-Mimari (Sahte-Pe 0xAA64)) -eq '') ''
$bozuk = Join-Path $Veri 'bozuk.dll'; [IO.File]::WriteAllText($bozuk, 'merhaba')
Ok 'Dll-Mimari: PE olmayan dosya' ((Dll-Mimari $bozuk) -eq '') ''
Ok 'Dll-Mimari: olmayan dosya' ((Dll-Mimari (Join-Path $Veri 'yok.dll')) -eq '') ''

# --- PHP denetimi çıktıları ---
$cik = "PHP Warning:  PHP Startup: Unable to load dynamic library 'pdo_firebird'`r`n8.3.29`r`n64`r`ncore`r`ncurl`r`nopenssl`r`nmbstring`r`n"
$e = Php-Eksik-Eklentiler $cik
Ok 'Php-Eksik-Eklentiler: pdo_firebird eksik bulunur' ($e.Count -eq 1 -and $e[0] -eq 'pdo_firebird') ($e -join ',')
Ok 'Php-Eksik-Eklentiler: tamam' ((Php-Eksik-Eklentiler "pdo_firebird`ncurl`nopenssl`nmbstring").Count -eq 0) ''
Ok 'Php-Surum-Satiri: uyarı satırları atlanır' ((Php-Surum-Satiri $cik) -eq '8.3.29') (Php-Surum-Satiri $cik)
$ini = Php-Ini-Metni 'C:\X\php'
Ok 'php.ini: dört eklenti + mutlak ext yolu' ($ini -match 'extension=pdo_firebird' -and $ini -match 'extension=curl' -and $ini -match 'extension=openssl' -and $ini -match 'extension=mbstring' -and $ini -match 'extension_dir = "C:\\X\\php[\\/]ext"') $ini

# --- paket sürümü / site ---
$pk = Join-Path $Veri 'paket'; [void](New-Item -ItemType Directory -Path $pk -Force)
[IO.File]::WriteAllText((Join-Path $pk 'paket.json'), '{"surum":"1.2.0","site_url":"https://ornek.test/sebo_kopru.php"}')
Ok 'Paket-Surum / Paket-Site' ((Paket-Surum $pk) -eq [version]'1.2.0' -and (Paket-Site $pk) -eq 'https://ornek.test/sebo_kopru.php' -and $null -eq (Paket-Surum (Join-Path $Veri 'yok'))) ''
Ok 'sürüm karşılaştırma: eski paket yeniyi ezmez' ([version]'1.1.9' -lt [version]'1.2.0' -and [version]'1.10.0' -gt [version]'1.9.0') ''

# --- canlı durum metni ---
$c = Canli-Metni ([pscustomobject]@{ zaman = '2026-12-13 10:00:00'; komut = 'dur'; hata = ''; sonraki_sn = 120 })
Ok 'Canli-Metni: DUR → sitede Çalıştır yönlendirmesi' ($c[0] -match 'Çalıştır' -and $c[1] -match '120 sn') ($c -join ' | ')
$c = Canli-Metni ([pscustomobject]@{ zaman = 'z'; komut = 'calis'; hata = 'Firebird: baglanti'; sonraki_sn = 30 })
Ok 'Canli-Metni: ÇALIŞ + hata' ($c[0] -match 'ÇALIŞ' -and $c[1] -match 'HATA') ($c -join ' | ')
Ok 'Canli-Metni: bilinmiyor' ((Canli-Metni $null)[0] -match 'bilinmiyor') ''

# --- günlük kuyruğu / ajan pid ---
$log = Join-Path $Veri 'ajan.log'
[IO.File]::WriteAllText($log, ((1..300 | ForEach-Object { "satir $_" }) -join "`n") + "`n")
$k = Dosya-Kuyruk $log 5
Ok 'Dosya-Kuyruk: son 5 satır' (($k -split "`r`n").Count -eq 5 -and $k.EndsWith('satir 300')) $k
Ok 'Ajan-Pid: pid dosyası yok → 0' ((Ajan-Pid) -eq 0) ''
[IO.File]::WriteAllText((Join-Path $Veri 'ajan.pid'), [string]$PID)
Ok 'Ajan-Pid: php olmayan işlem sayılmaz' ((Ajan-Pid) -eq 0) ''
[IO.File]::WriteAllText((Join-Path $Veri 'ajan.pid'), 'abc')
Ok 'Ajan-Pid: bozuk pid → 0' ((Ajan-Pid) -eq 0) ''
Ok 'Ayni-Klasor: sondaki ayraç ve büyük/küçük harf' (Ayni-Klasor ($Veri + '/') $Veri) ''

# --- hazır mı ---
$hz = Hazir-Mi $g
Ok 'Hazir-Mi: PHP yokken açık neden' ($hz -match 'PHP') $hz

# --- program günlüğü / ağ yolu / donma bekçisi (v651) ---
Gunluk 'deneme satırı'
$al = Join-Path $Veri 'arayuz.log'
Ok 'Gunluk: arayuz.log yazılır' ((Test-Path $al) -and ([IO.File]::ReadAllText($al) -match 'deneme satırı')) ''
Ok 'Ag-Yolu-Mu: UNC yolu ağdır' (Ag-Yolu-Mu '\\sunucu\pay\fbclient.dll') ''
Ok 'Ag-Yolu-Mu: yerel yol ağ değildir' (-not (Ag-Yolu-Mu (Join-Path $Veri 'fbclient.dll')) -and -not (Ag-Yolu-Mu '')) ''
$yerel = Join-Path $Veri 'fbclient.dll'
Ok 'Fbclient-Yerellestir: yerel yol aynen döner' ((Fbclient-Yerellestir $yerel) -eq $yerel) ''
Asama 'test adımı'
Ok 'Asama: adım ve nabız güncellenir' ($Script:Nobet.asama -eq 'test adımı' -and ([DateTime]::UtcNow.Ticks - $Script:Nobet.zaman) -lt 50000000) ''
# Bekçi: nabız 6 sn'den eskiyse DONMA satırı yazar (ayrı iş parçacığında)
$nb = [hashtable]::Synchronized(@{ zaman = [DateTime]::UtcNow.AddSeconds(-30).Ticks; asama = 'Başlat: php-win.exe açılıyor'; bitti = $false; dosya = (Join-Path $Veri 'nobet.log') })
$ps = [powershell]::Create(); [void]$ps.AddScript($Script:NobetIsi).AddArgument($nb); $h = $ps.BeginInvoke()
$t0 = Get-Date
while (((Get-Date) - $t0).TotalSeconds -lt 6 -and -not (Test-Path $nb.dosya)) { Start-Sleep -Milliseconds 200 }
$nb.bitti = $true; [void]$ps.EndInvoke($h); $ps.Dispose()
$nm = ''; if (Test-Path $nb.dosya) { $nm = [IO.File]::ReadAllText($nb.dosya) }
Ok 'Bekçi: donmada son adım günlüğe yazılır' ($nm -match 'DONMA' -and $nm -match 'php-win\.exe açılıyor') $nm

# --- v652: süreç açılışı arka plan iş parçacığında (sır çözme + Process.Start pencereyi dondurmaz) ---
$Script:A = Ayar-Varsayilan
$T = Surec-Tanimi 'x' 'y' $Script:A $true $false
Ok 'Surec-Tanimi: sırlar ŞİFRELİ taşınır, ayar yolu ve PHPRC ortamda' ($T.gizli.ContainsKey('SEBO_KOPRU_ANAHTAR') -and $T.gizli.ContainsKey('SEBO_FB_PASS') -and $T.env.PHPRC -eq $Script:PhpDir -and $T.env.SEBO_KOPRU_AYAR -eq $Script:AyarPhp) ''
$T2 = Surec-Tanimi 'x' 'y' $Script:A $false $true
Ok 'Surec-Tanimi: sırsız PHP denetiminde sır yok' ($T2.gizli.Count -eq 0 -and -not $T2.env.ContainsKey('SEBO_KOPRU_AYAR')) ''
$pw = (Get-Process -Id $PID).Path
$T3 = @{ dosya = $pw; arg = '-NoProfile -Command "[Console]::Out.Write($env:SEBO_DENE); exit 3"'; calisma = $Veri; env = @{ SEBO_DENE = 'merhaba' }; gizli = @{}; entropi = $null; yonlendir = $true; log = (Join-Path $Veri 'arayuz.log') }
$is = Surec-Arkada $T3
$t0 = Get-Date
while (-not (Surec-Bitti $is) -and ((Get-Date) - $t0).TotalSeconds -lt 30) { Start-Sleep -Milliseconds 100 }
$ok3 = $false
if ($is.S.surec) { $is.S.surec.WaitForExit(30000) | Out-Null; $ok3 = ($is.S.surec.ExitCode -eq 3 -and $is.S.o.Result -eq 'merhaba') }
Ok 'Surec-Arkada: ayrı iş parçacığında açar, ortam + çıktı + çıkış kodu doğru' $ok3 ($is.S.hata + ' ' + $is.S.asama)
$is = Surec-Arkada (@{ dosya = (Join-Path $Veri 'yok.exe'); arg = ''; calisma = ''; env = @{}; gizli = @{}; entropi = $null; yonlendir = $false; log = (Join-Path $Veri 'arayuz.log') })
$t0 = Get-Date
while (-not (Surec-Bitti $is) -and ((Get-Date) - $t0).TotalSeconds -lt 30) { Start-Sleep -Milliseconds 100 }
Ok 'Surec-Arkada: açılamayan süreçte hata + adım döner (pencere çökmez)' ($is.S.bitti -and $is.S.hata -ne '' -and $is.S.asama -match 'işlem açılıyor') $is.S.hata
Ok 'Surec-Arkada: adımlar arayuz.log''a yazılır' ([IO.File]::ReadAllText((Join-Path $Veri 'arayuz.log')) -match 'Başlat: işlem açıldı \(işlem \d+') ''

# --- v683: WhatsApp dinleyicisi (4 · WhatsApp sekmesi) ---
Ok 'Wa-Site-Turet: köprü adresinden dinleyici ucu' ((Wa-Site-Turet 'https://ornek.test/alt/sebo_kopru.php') -eq 'https://ornek.test/alt/api_whatsapp_dinleyici.php') (Wa-Site-Turet 'https://ornek.test/alt/sebo_kopru.php')
Ok 'Wa-Site-Turet: kök adres + http reddi' ((Wa-Site-Turet 'https://ornek.test/') -eq 'https://ornek.test/api_whatsapp_dinleyici.php' -and (Wa-Site-Turet 'http://ornek.test/sebo_kopru.php') -eq '' -and (Wa-Site-Turet '') -eq '') ''
$w = Ayar-Varsayilan
Ok 'Ayar-Varsayilan: WhatsApp alanları (oto kapalı)' ($w.ContainsKey('wa_site') -and $w.ContainsKey('wa_anahtar_k') -and $w.wa_oto -eq $false) ''
$w.wa_site = 'https://ornek.test/api_whatsapp_dinleyici.php'; $w.wa_anahtar_k = 'sifreli-deger'
Ok 'Wa-Denetle: tam ayar geçerli' ((Wa-Denetle $w) -eq '') (Wa-Denetle $w)
$h = $w.Clone(); $h.wa_site = 'https://ornek.test/sebo_kopru.php'; Ok 'Wa-Denetle: yanlış uç reddedilir' ((Wa-Denetle $h) -match 'api_whatsapp_dinleyici') ''
$h = $w.Clone(); $h.wa_anahtar_k = ''; Ok 'Wa-Denetle: anahtar zorunlu' ((Wa-Denetle $h) -match 'anahtar') ''
Ok 'Wa-Hazir-Mi: Node.js yokken açık neden' ((Wa-Hazir-Mi $w) -match 'Node') (Wa-Hazir-Mi $w)
$T = Wa-Tanimi $w
Ok 'Wa-Tanimi: anahtar ŞİFRELİ (gizli), düz ortamda yok; dosya yolları Veri altında' ($T.gizli.WA_DINLEYICI_ANAHTAR -eq 'sifreli-deger' -and -not $T.env.ContainsKey('WA_DINLEYICI_ANAHTAR') -and $T.env.WA_DINLEYICI_SITE -eq $w.wa_site -and $T.env.WA_DINLEYICI_PID -eq (Join-Path $Veri 'wa.pid') -and $T.env.WA_DINLEYICI_DUR -eq (Join-Path $Veri 'wa.dur') -and $T.env.WA_DINLEYICI_DURUM -eq (Join-Path $Veri 'wa_durum.json') -and $T.env.WA_DINLEYICI_LOG -eq (Join-Path $Veri 'wa.log')) ''
Ok 'Wa-Tanimi: node.exe Veri\node, çalışma klasörü Veri\wa (güncellemede silinen program\ DEĞİL), Chrome Veri\wa\chrome' ($T.dosya -eq (Join-Path $Script:NodeDir 'node.exe') -and $T.calisma -eq $Script:WaDir -and $T.env.PUPPETEER_CACHE_DIR -eq (Join-Path $Script:WaDir 'chrome') -and $T.env.WA_DINLEYICI_VERI -eq (Join-Path $Script:WaDir 'veri') -and $T.yonlendir -eq $false) ''
Ok 'Wa-Pid: pid dosyası yok → 0' ((Wa-Pid) -eq 0) ''
[IO.File]::WriteAllText((Join-Path $Veri 'wa.pid'), [string]$PID)
Ok 'Wa-Pid: node olmayan işlem sayılmaz' ((Wa-Pid) -eq 0) ''
Remove-Item (Join-Path $Veri 'wa.pid')
Ok 'Wa-Durdur-Bekle: çalışmıyorsa hemen döner' (Wa-Durdur-Bekle 1 $false) ''
$d = Wa-Durum-Metni ([pscustomobject]@{ istemci = 'HAZIR'; numara = '905550000000'; komut = 'calis'; dinlenen = 2; kuyruk = 0; zaman = 'z' })
Ok 'Wa-Durum-Metni: bağlı + işliyor' ($d[0] -match 'bağlı' -and $d[1] -match 'İŞLİYOR' -and $d[1] -match 'grup 2') ($d -join ' | ')
$d = Wa-Durum-Metni ([pscustomobject]@{ istemci = 'QR_BEKLIYOR'; komut = 'dur'; dinlenen = 0; kuyruk = 3; zaman = 'z' })
Ok 'Wa-Durum-Metni: QR → sitede okut, DURDURULMUŞ' ($d[0] -match 'QR' -and $d[0] -match 'Dinleyici' -and $d[1] -match 'DURDURULMUŞ') ($d -join ' | ')
Ok 'Wa-Durum-Metni: durum dosyası yok' ((Wa-Durum-Metni $null)[0] -match 'başlıyor') ''
$liste = '[{"version":"v25.1.0","lts":false},{"version":"v24.12.0","lts":"Krypton"},{"version":"v22.20.0","lts":"Jod"}]' | ConvertFrom-Json
Ok 'Node-Lts-Sec: en yeni LTS seçilir (LTS olmayan atlanır)' ((Node-Lts-Sec $liste) -eq 'v24.12.0') (Node-Lts-Sec $liste)
Ok 'Node-Lts-Sec: LTS yok → boş' ((Node-Lts-Sec ('[{"version":"v25.1.0","lts":false}]' | ConvertFrom-Json)) -eq '') ''
# Program eşitleme: paketteki dinleyici Veri\wa'ya kopyalanır; node_modules / veri / chrome korunur.
$Script:Uygulama = Join-Path $Veri 'uyg'
$src = Join-Path $Script:Uygulama 'program/wa_dinleyici'
[void](New-Item -ItemType Directory -Path (Join-Path $src 'lib') -Force)
Copy-Item -Path (Join-Path $PSScriptRoot '../tools/wa_dinleyici/*') -Destination $src -Recurse -Force
Ok 'Wa-Kaynak: kurulu uygulamadaki dinleyici bulunur' ((Wa-Kaynak) -eq $src) (Wa-Kaynak)
Ok 'Wa-Program-Esitle: ilk kurulumda npm install gerekir' ((Wa-Program-Esitle) -eq $true) ''
Ok 'Wa-Program-Esitle: dinleyici.js + lib kopyalandı' ((Test-Path (Join-Path $Script:WaDir 'dinleyici.js')) -and (Test-Path (Join-Path $Script:WaDir 'lib/site.js'))) ''
[void](New-Item -ItemType Directory -Path (Join-Path $Script:WaDir 'node_modules/whatsapp-web.js') -Force)
[void](New-Item -ItemType Directory -Path (Join-Path $Script:WaDir 'veri/oturum') -Force)
[IO.File]::WriteAllText((Join-Path $Script:WaDir 'veri/oturum/x'), 'oturum')
Ok 'Wa-Guncelleme: aynı sürümde güncelleme yok' ((Wa-Guncelleme) -eq '') (Wa-Guncelleme)
$pj = Join-Path $src 'package.json'
[IO.File]::WriteAllText($pj, ([IO.File]::ReadAllText($pj) -replace '"version": "[^"]+"', '"version": "9.9.9"'))
[IO.File]::WriteAllText((Join-Path $Script:WaDir 'lib/eski_dosya.js'), 'eski')
Ok 'Wa-Guncelleme: paketteki yeni sürüm bildirilir' ((Wa-Guncelleme) -eq '9.9.9') (Wa-Guncelleme)
Ok 'Wa-Program-Esitle: yalnız sürüm değişti → npm install gerekmez' ((Wa-Program-Esitle) -eq $false) ''
Ok 'Wa-Program-Esitle: oturum ve node_modules korunur, eski lib dosyası silinir' ((Test-Path (Join-Path $Script:WaDir 'veri/oturum/x')) -and (Test-Path (Join-Path $Script:WaDir 'node_modules/whatsapp-web.js')) -and -not (Test-Path (Join-Path $Script:WaDir 'lib/eski_dosya.js'))) ''
[IO.File]::WriteAllText($pj, ([IO.File]::ReadAllText($pj) -replace '"whatsapp-web.js": "[^"]+"', '"whatsapp-web.js": "9.9.9"'))
Ok 'Wa-Program-Esitle: bağımlılık değişti → npm install gerekir' ((Wa-Program-Esitle) -eq $true) ''
Ok 'Wa-Kendi-Chrome-Var: Chrome yokken false' (-not (Wa-Kendi-Chrome-Var)) ''
