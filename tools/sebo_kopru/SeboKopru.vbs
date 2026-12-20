' SEBO Kopru programini acar (cift tiklayin). Konsol penceresi acilmaz.
'   SeboKopru.vbs            -> sifre ekrani + Kurulum / Ayarlar / Calistir / WhatsApp
'   SeboKopru.vbs /arkaplan  -> pencere acmadan ajani ve/veya WhatsApp dinleyicisini baslatir (oturum acilisi kisayolu)
' Dosya ASCII kalmalidir; Turkce harfler T() ile uretilir.
Option Explicit
Dim fso, sh, klasor, ps1, ps, arg, rc

Function T(s)
    T = Replace(Replace(Replace(Replace(Replace(Replace(Replace(s, "{o}", ChrW(246)), "{u}", ChrW(252)), "{s}", ChrW(351)), "{i}", ChrW(305)), "{g}", ChrW(287)), "{c}", ChrW(231)), "{I}", ChrW(304))
End Function

Set fso = CreateObject("Scripting.FileSystemObject")
Set sh = CreateObject("WScript.Shell")
klasor = fso.GetParentFolderName(WScript.ScriptFullName)
ps1 = klasor & "\program\kopru_arayuz.ps1"

If Not fso.FileExists(ps1) Then
    MsgBox T("Program dosyalar{i} bulunamad{i}." & vbCrLf & vbCrLf & "Zip dosyas{i}n{i} {o}nce bir klas{o}re a{c}{i}n (sa{g} t{i}k > T{u}m{u}n{u} ay{i}kla), sonra a{c}t{i}{g}{i}n{i}z klas{o}rdeki SeboKopru dosyas{i}na {c}ift t{i}klay{i}n."), vbExclamation, T("SEBO K{o}pr{u}")
    WScript.Quit 1
End If

arg = ""
If WScript.Arguments.Count > 0 Then
    If LCase(WScript.Arguments(0)) = "/arkaplan" Then arg = " -Arkaplan"
End If

ps = sh.ExpandEnvironmentStrings("%SystemRoot%") & "\System32\WindowsPowerShell\v1.0\powershell.exe"
If Not fso.FileExists(ps) Then ps = "powershell.exe"

rc = sh.Run("""" & ps & """ -NoProfile -ExecutionPolicy Bypass -STA -WindowStyle Hidden -File """ & ps1 & """" & arg, 0, True)
If rc <> 0 And arg = "" Then
    MsgBox T("SEBO K{o}pr{u} a{c}{i}lamad{i} (PowerShell kodu " & rc & ")." & vbCrLf & vbCrLf & "Bu bilgisayarda PowerShell betikleri bir ilke ile engellenmi{s} olabilir. Sunucu y{o}neticisine dan{i}{s}{i}n."), vbCritical, T("SEBO K{o}pr{u}")
End If
