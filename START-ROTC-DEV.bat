@echo off
setlocal
Title ADSSU ROTC V2.1 - Start Development Server
pushd "%~dp0"

echo ============================================================
echo          ADSSU ROTC ATTENDANCE SYSTEM V2.1 - DEV MODE
echo ============================================================
echo.

if not exist "package.json" (
  echo ERROR: package.json was not found.
  echo This launcher must remain in the main ADSSU-ROTC-Attendance-System folder.
  echo.
  pause
  exit /b 1
)

where node >nul 2>nul
if errorlevel 1 (
  echo ERROR: Node.js was not found. Install Node.js 24 or newer, then reopen this file.
  echo.
  pause
  exit /b 1
)

echo IMPORTANT: Start Apache and MySQL in XAMPP before signing in.
echo The Vite frontend sends PHP API requests to http://localhost/rotc/api.
echo.

if not exist "node_modules\vite\bin\vite.js" (
  echo Installing frontend dependencies for the first run...
  call npm.cmd install
  if errorlevel 1 (
    echo.
    echo Dependency installation failed. Read the npm error above.
    echo.
    pause
    exit /b 1
  )
)

echo.
echo Starting ADSSU ROTC. Keep this window open while using the system.
echo Open http://localhost:5173 when Vite is ready.
echo.
call npm.cmd run dev
set "RC=%ERRORLEVEL%"
echo.
if not "%RC%"=="0" echo The development server stopped with exit code %RC%.
pause
popd
exit /b %RC%
