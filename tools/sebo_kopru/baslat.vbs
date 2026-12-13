' SEBO Kopru ajanini PENCERESIZ baslatir (php-win.exe: konsol penceresi yok, gorev cubugunda gorunmez).
' Durdurmak icin: durdur.bat  |  Durum: durum.bat
Option Explicit
Dim fso, sh, klasor, php, ayar
Set fso = CreateObject("Scripting.FileSystemObject")
Set sh = CreateObject("WScript.Shell")
klasor = fso.GetParentFolderName(WScript.ScriptFullName)
php = klasor & "\php\php-win.exe"
If Not fso.FileExists(php) Then php = "php-win.exe"
ayar = ""
If fso.FileExists(klasor & "\ayar.php") Then ayar = " --ayar=""" & klasor & "\ayar.php"""
sh.CurrentDirectory = klasor
sh.Run """" & php & """ """ & klasor & "\ajan.php""" & ayar, 0, False
