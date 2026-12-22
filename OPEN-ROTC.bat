@echo off
setlocal
Title ADSSU ROTC V2.1 - Open Local System
set "ROTC_URL=http://localhost/rotc/"

echo Checking Apache and the ROTC project at:
echo %ROTC_URL%
echo.

powershell -NoProfile -ExecutionPolicy Bypass -Command ^
  "$ProgressPreference='SilentlyContinue'; try { $r=Invoke-WebRequest -UseBasicParsing -Uri '%ROTC_URL%' -TimeoutSec 5; if ($r.StatusCode -ge 200 -and $r.StatusCode -lt 400) { exit 0 } else { Write-Output ('Unexpected HTTP status: ' + $r.StatusCode); exit 3 } } catch { if ($_.Exception.Response) { $code=[int]$_.Exception.Response.StatusCode; Write-Output ('Apache responded, but the ROTC page returned HTTP ' + $code + '.'); exit 3 } else { Write-Output 'No response from Apache on localhost port 80.'; exit 1 } }"
set "CHECK=%ERRORLEVEL%"

if "%CHECK%"=="0" (
  echo Apache and the ROTC page are reachable.
  echo Opening the system...
  start "" "%ROTC_URL%"
  exit /b 0
)

if "%CHECK%"=="1" (
  echo.
  echo APACHE IS NOT REACHABLE.
  echo Open XAMPP Control Panel and click Start beside Apache.
  echo Check that Apache shows a green Running status.
  echo If Apache uses a custom port, edit ROTC_URL in this file.
) else (
  echo.
  echo APACHE IS RUNNING, BUT THE ROTC PAGE WAS NOT FOUND OR COULD NOT BE OPENED.
  echo Confirm these files exist:
  echo   C:\xampp\htdocs\rotc\index.html
  echo   C:\xampp\htdocs\rotc\api\auth.php
  echo   C:\xampp\htdocs\rotc\api\photo.php
  echo Run INSTALL-TO-XAMPP.bat again if those files are missing.
)
echo.
pause
exit /b 1
