@echo off
setlocal
Title ADSSU ROTC V2.1 - Build and Install to XAMPP
pushd "%~dp0"

echo ============================================================
echo    ADSSU ROTC ATTENDANCE SYSTEM V2.1 - XAMPP INSTALLER
echo ============================================================
echo.

if not exist "package.json" (
  echo ERROR: package.json is missing.
  echo Run this installer from the main ADSSU-ROTC-Attendance-System folder.
  echo.
  pause
  exit /b 1
)
if not exist "source-react\src\App.jsx" (
  echo ERROR: React frontend source is missing.
  echo Extract the complete project ZIP again.
  echo.
  pause
  exit /b 1
)
if not exist "rotc\api\auth.php" (
  echo ERROR: PHP backend is missing from rotc\api.
  echo Extract the complete project ZIP again.
  echo.
  pause
  exit /b 1
)

where node >nul 2>nul
if errorlevel 1 (
  echo ERROR: Node.js was not found. Install Node.js 24 or newer, then reopen this installer.
  echo.
  pause
  exit /b 1
)

if not exist "node_modules\vite\bin\vite.js" (
  echo Installing React frontend dependencies...
  call npm.cmd install
  if errorlevel 1 goto :npm_fail
)

echo.
echo Building the current React frontend into the rotc deployment folder...
call npm.cmd run build
if errorlevel 1 goto :build_fail

set "HTDOCS=C:\xampp\htdocs"
if not exist "%HTDOCS%" (
  echo Default XAMPP folder was not found at C:\xampp\htdocs.
  echo.
  set /p "HTDOCS=Enter your XAMPP htdocs folder path: "
)
if not exist "%HTDOCS%" (
  echo ERROR: The folder "%HTDOCS%" does not exist.
  echo Install XAMPP or enter the correct htdocs folder, then run again.
  echo.
  pause
  exit /b 1
)

set "DEST=%HTDOCS%\rotc"
if not exist "%DEST%" mkdir "%DEST%"
echo.
echo Copying the rebuilt system to:
echo %DEST%
echo Existing uploaded cadet photos and extra destination files are preserved.
echo.
robocopy "%~dp0rotc" "%DEST%" /E /COPY:DAT /R:2 /W:1 /NP
set "RC=%ERRORLEVEL%"
if %RC% GEQ 8 (
  echo.
  echo ERROR: Copy failed with Robocopy code %RC%.
  echo Close files using the app and check folder permissions.
  echo.
  pause
  exit /b %RC%
)

if not exist "%DEST%\index.html" goto :verify_fail
if not exist "%DEST%\api\auth.php" goto :verify_fail
if not exist "%DEST%\api\photo.php" goto :verify_fail
if not exist "%DEST%\adssu-rotc-logo-export.png" goto :verify_fail
if not exist "%DEST%\assets\index-*.js" goto :verify_fail

echo.
echo ============================================================
echo INSTALLATION COMPLETE
echo ============================================================
echo App folder:  %DEST%
echo Main page:   http://localhost/rotc/
echo.
echo NEXT STEPS:
echo 1. Start Apache and MySQL in XAMPP Control Panel.
echo 2. For a NEW database only, import database.sql in phpMyAdmin.
echo 3. Open http://localhost/rotc/ or run OPEN-ROTC.bat.
echo.
echo NEVER import database.sql over an existing database with real records.
echo Back up MySQL and preserve uploads\cadet-photos before upgrades.
echo.
pause
popd
exit /b 0

:npm_fail
echo.
echo ERROR: npm dependency installation failed. Read the npm output above.
echo Check internet access and confirm Node.js 24 or newer is installed.
echo No files were copied to XAMPP.
echo.
pause
popd
exit /b 1

:build_fail
echo.
echo ERROR: React build failed. Read the build output above.
echo No files were copied to XAMPP.
echo.
pause
popd
exit /b 1

:verify_fail
echo.
echo ERROR: The copy completed but required files are missing from %DEST%.
echo Check folder permissions and confirm that the build completed.
echo.
pause
popd
exit /b 1
