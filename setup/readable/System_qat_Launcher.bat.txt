@echo off
setlocal EnableExtensions EnableDelayedExpansion
title System_qat

:: Fast daily launcher (Desktop shortcut target).
:: Warm start: about 0.3 s. Cold start: about 1.5 s (hidden PHP server).
:: No prompts. Errors go to storage\logs\launcher.log and are shown once.

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"

set "PROJECT_DIR="
set "PHP_EXE="
set "APP_PORT="
set "XAMPP_DIR="

set "RT_FILE=%SCRIPT_DIR%\storage\app\runtime\launcher.env"
if exist "%RT_FILE%" (
    for /f "usebackq tokens=1,* delims==" %%A in ("%RT_FILE%") do set "%%A=%%B"
)

:: Look next to this file and one level up.
if "%PROJECT_DIR%"=="" (
    for %%P in ("%SCRIPT_DIR%" "%SCRIPT_DIR%\..") do (
        if exist "%%~fP\artisan" set "PROJECT_DIR=%%~fP"
    )
)
if "%PROJECT_DIR%"=="" goto :not_installed
if not exist "%PROJECT_DIR%\artisan" goto :not_installed
if "%APP_PORT%"=="" set "APP_PORT=8000"

set "HELPERS_DIR=%PROJECT_DIR%\setup\helpers"
if not exist "%HELPERS_DIR%\install_helper.ps1" set "HELPERS_DIR=%SCRIPT_DIR%\helpers"
if not exist "%HELPERS_DIR%\install_helper.ps1" goto :not_installed

:: Self repair: rebuild the runtime cache if it is missing.
if "%PHP_EXE%"=="" (
    for /f "delims=" %%P in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%PROJECT_DIR%\setup\helpers\patch_helper.ps1" -Action detect-php 2^>nul') do set "PHP_EXE=%%P"
    if not "!PHP_EXE!"=="" powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action write-runtime -ProjectDir "%PROJECT_DIR%" -PhpExe "!PHP_EXE!" -Port %APP_PORT% -XamppDir "%XAMPP_DIR%" >nul 2>&1
)

if not exist "%PROJECT_DIR%\storage\logs" mkdir "%PROJECT_DIR%\storage\logs" >nul 2>&1
if not exist "%PROJECT_DIR%\storage\app\runtime" mkdir "%PROJECT_DIR%\storage\app\runtime" >nul 2>&1
set "RT_DIR=%PROJECT_DIR%\storage\app\runtime"
set "LOG_FILE=%PROJECT_DIR%\storage\logs\launcher.log"
echo [%date% %time%] launcher start >> "%LOG_FILE%"

:: curl is a built-in Windows tool and starts in milliseconds (PowerShell needs about 1 s).
set "CURL_EXE="
if exist "%SystemRoot%\System32\curl.exe" set "CURL_EXE=%SystemRoot%\System32\curl.exe"
if "%CURL_EXE%"=="" for /f "delims=" %%C in ('where curl 2^>nul') do if not defined CURL_EXE set "CURL_EXE=%%C"

set "LAUNCH_URL=http://127.0.0.1:%APP_PORT%"

:: Background worker. It exits at once if a worker is already running.
if exist "%PROJECT_DIR%\storage\app\worker\start-hidden.vbs" (
    start "" /b wscript.exe "%PROJECT_DIR%\storage\app\worker\start-hidden.vbs"
)

:: --- 1. Is the system already running? ---
set "CODE="
call :Probe
call :IsUp
if "%IS_UP%"=="1" goto :open

:: --- 2. Start the hidden server ---
call :StartServer

:: --- 3. Wait for the first HTTP answer ---
set "ROUND=0"
goto :poll

:poll
set /a TRY=0
:poll_loop
set "CODE="
call :Probe
call :IsUp
if "%IS_UP%"=="1" goto :open
set /a TRY+=1
if !TRY! GEQ 25 goto :failed
goto :poll_loop

:failed
if "%ROUND%"=="1" goto :give_up
set "ROUND=1"
echo [%date% %time%] first attempt failed (last code: %CODE%), running repair checks >> "%LOG_FILE%"

:: MySQL must be up before any retry.
netstat -ano -p tcp | findstr /c:":3306 " | findstr /i "LISTENING" >nul
if errorlevel 1 (
    echo [%date% %time%] mysql down, starting >> "%LOG_FILE%"
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action start-xampp-mysql -XamppDir "%XAMPP_DIR%" >> "%LOG_FILE%" 2>&1
)

:: The port may belong to another program.
netstat -ano -p tcp | findstr /c:":%APP_PORT% " | findstr /i "LISTENING" >nul
if not errorlevel 1 (
    set "NEW_PORT="
    for /f "tokens=1,* delims==" %%A in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action pick-port -Port %APP_PORT% 2^>nul') do set "NEW_PORT=%%B"
    if defined NEW_PORT if not "!NEW_PORT!"=="%APP_PORT%" (
        set "APP_PORT=!NEW_PORT!"
        set "LAUNCH_URL=http://127.0.0.1:!APP_PORT!"
        powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action write-runtime -ProjectDir "%PROJECT_DIR%" -PhpExe "%PHP_EXE%" -Port !APP_PORT! -XamppDir "%XAMPP_DIR%" >> "%LOG_FILE%" 2>&1
        echo [%date% %time%] port busy, moved to !APP_PORT! >> "%LOG_FILE%"
    )
)

call :StartServer
goto :poll

:give_up
echo [%date% %time%] no HTTP answer on port %APP_PORT% (last code: %CODE%) >> "%LOG_FILE%"
if "%SQ_NO_UI%"=="1" exit /b 1
powershell -NoProfile -Command "Add-Type -AssemblyName PresentationFramework; [System.Windows.MessageBox]::Show('System_qat could not start the local server.`n`n1. Open the XAMPP Control Panel.`n2. Start MySQL.`n3. Click the System_qat shortcut again.`n`nLog: storage\logs\launcher.log','System_qat') | Out-Null"
exit /b 1

:open
echo [%date% %time%] ready on port %APP_PORT% >> "%LOG_FILE%"
if not "%SQ_NO_UI%"=="1" start "" "%LAUNCH_URL%"
exit /b 0

:StartServer
if exist "%RT_DIR%\start-server.vbs" (
    start "" /b wscript.exe "%RT_DIR%\start-server.vbs"
) else (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action start-server -ProjectDir "%PROJECT_DIR%" -PhpExe "%PHP_EXE%" -Port %APP_PORT% >> "%LOG_FILE%" 2>&1
)
goto :eof

:Probe
if not "%CURL_EXE%"=="" (
    for /f %%C in ('""%CURL_EXE%" -s -o NUL -m 1 -w "%%{http_code}" "%LAUNCH_URL%" 2^>nul"') do set "CODE=%%C"
) else (
    for /f "tokens=1,* delims==" %%A in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action preflight -ProjectDir "%PROJECT_DIR%" -Port %APP_PORT% -Url "%LAUNCH_URL%" 2^>nul') do (
        if /i "%%A"=="SERVER" if /i "%%B"=="UP" set "CODE=200"
    )
)
goto :eof

:IsUp
set "IS_UP=0"
if "!CODE!"=="" goto :eof
if "!CODE:~0,1!"=="2" set "IS_UP=1"
if "!CODE:~0,1!"=="3" set "IS_UP=1"
goto :eof

:not_installed
if "%SQ_NO_UI%"=="1" exit /b 1
powershell -NoProfile -Command "Add-Type -AssemblyName PresentationFramework; [System.Windows.MessageBox]::Show('System_qat is not installed on this computer yet.`n`nOpen the installation folder and double-click: 0_install_and_run.bat','System_qat') | Out-Null"
exit /b 1
