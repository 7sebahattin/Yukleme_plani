@echo off
rem SEBO Kopru ajani: --durum
set PHP=%~dp0php\php.exe
if not exist "%PHP%" set PHP=php
set AYAR=
if exist "%~dp0ayar.php" set AYAR=--ayar="%~dp0ayar.php"
"%PHP%" "%~dp0ajan.php" --durum %AYAR%
pause
