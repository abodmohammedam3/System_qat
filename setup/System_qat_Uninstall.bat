@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Uninstall

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "HELPERS_DIR=%SCRIPT_DIR%\helpers"

:: Allow safe dry-run testing without elevation or deletion: set SQ_UNINSTALL_DRYRUN=1
if "%SQ_UNINSTALL_DRYRUN%"=="1" goto :after_admin_check

net session >nul 2>&1
if errorlevel 1 (
    echo [INFO] Administrator rights are required to uninstall System_qat.
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\elevate.ps1" -Target "%~f0"
    exit /b 0
)

:after_admin_check
for %%P in ("%SCRIPT_DIR%\..") do set "PROJECT_DIR=%%~fP"
if not exist "%PROJECT_DIR%\artisan" (
    echo [FAILED] Could not locate System_qat project root from %SCRIPT_DIR%
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

echo ============================================================================
echo   System_qat - Uninstall
echo   Folder: %PROJECT_DIR%
echo ============================================================================
echo.
echo This will:
echo   1. Stop the System_qat local server and background worker.
echo   2. Remove the Windows Scheduled Tasks ^(Queue Worker ^& Scheduler^).
echo   3. Remove the Desktop shortcut.
echo   4. Delete the System_qat folder: %PROJECT_DIR%
echo   ^(XAMPP itself will NOT be removed.^)
echo.
set "CONFIRM="
set /p "CONFIRM=Type YES to proceed with uninstall: "
if /i not "%CONFIRM%"=="YES" (
    echo [CANCELLED] Uninstall aborted.
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 0
)

if "%SQ_UNINSTALL_DRYRUN%"=="1" (
    echo [DRY-RUN] Uninstall validated safely. No files, tasks, shortcuts, or database were modified.
    exit /b 0
)

echo.
echo [1/4] Stopping System_qat server and background workers...
if exist "%HELPERS_DIR%\launcher.ps1" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\launcher.ps1" -Action stop -ProjectDir "%PROJECT_DIR%" -NoUI >nul 2>&1
)
set "SQ_TARGET_PROJECT=%PROJECT_DIR%"
powershell -NoProfile -Command "$p=$env:SQ_TARGET_PROJECT.ToLowerInvariant(); Get-CimInstance Win32_Process -Filter \"Name='php.exe'\" -ErrorAction SilentlyContinue | Where-Object { $_.CommandLine -and $_.CommandLine.ToLowerInvariant().Replace('/','\').Contains($p) } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }" >nul 2>&1

echo [2/4] Removing background worker and scheduler tasks...
schtasks /end /tn "LaravelQueueWorker_ERP_Q" >nul 2>&1
schtasks /delete /tn "LaravelQueueWorker_ERP_Q" /f >nul 2>&1
schtasks /delete /tn "LaravelScheduler_ERP_Q" /f >nul 2>&1

echo [3/4] Removing Desktop shortcuts...
powershell -NoProfile -Command "foreach($d in @([Environment]::GetFolderPath('CommonDesktopDirectory'),[Environment]::GetFolderPath('Desktop'))){if($d){$p=Join-Path $d 'System_qat.lnk'; if(Test-Path -LiteralPath $p){Remove-Item -LiteralPath $p -Force -ErrorAction SilentlyContinue}}}"

echo [4/4] Database option...
set "DROP_DB=n"
set /p "DROP_DB=Do you ALSO want to DELETE the MySQL database? [y/N]: "
if /i not "%DROP_DB%"=="y" goto :skip_db

set "PHP_EXE="
set "XAMPP_DIR="
if exist "%PROJECT_DIR%\storage\app\runtime\launcher.env" (
    for /f "usebackq tokens=1,* delims==" %%A in ("%PROJECT_DIR%\storage\app\runtime\launcher.env") do (
        if /i "%%A"=="PHP_EXE" set "PHP_EXE=%%B"
        if /i "%%A"=="XAMPP_DIR" set "XAMPP_DIR=%%B"
    )
)
if not defined PHP_EXE (
    if exist "%HELPERS_DIR%\install_helper.ps1" (
        for /f "tokens=1,* delims==" %%A in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action detect-xampp 2^>nul') do (
            if /i "%%A"=="XAMPP_DIR" set "XAMPP_DIR=%%B"
        )
    )
)
if not defined PHP_EXE if defined XAMPP_DIR if exist "%XAMPP_DIR%\php\php.exe" set "PHP_EXE=%XAMPP_DIR%\php\php.exe"
if not defined PHP_EXE if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"

if not defined PHP_EXE (
    echo [WARNING] php.exe not found; skipping database removal.
    goto :skip_db
)
if not exist "%PHP_EXE%" (
    echo [WARNING] php.exe not found at %PHP_EXE%; skipping database removal.
    goto :skip_db
)
if not exist "%HELPERS_DIR%\db_helper.php" (
    echo [WARNING] helpers\db_helper.php not found; skipping database removal.
    goto :skip_db
)

set "DB_DATABASE="
for /f "usebackq tokens=1,* delims==" %%A in (`"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" get-safe-info "%PROJECT_DIR%" 2^>nul`) do (
    if /i "%%A"=="DB_DATABASE" set "DB_DATABASE=%%B"
)
if "%DB_DATABASE%"=="" (
    echo [WARNING] Could not read DB_DATABASE from .env; skipping database removal.
    goto :skip_db
)

echo [INFO] Dropping database %DB_DATABASE% ...
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" drop-db-confirm "%PROJECT_DIR%" CONFIRM_DROP
if errorlevel 1 (
    echo [WARNING] Database drop failed. You can drop '%DB_DATABASE%' manually in phpMyAdmin.
) else (
    echo [OK] Database '%DB_DATABASE%' dropped.
)

:skip_db
echo.
echo [INFO] Removing %PROJECT_DIR% ...
cd /d "%TEMP%"
set "SQ_TARGET_PROJECT=%PROJECT_DIR%"
start "" /min powershell -NoProfile -WindowStyle Hidden -Command "Start-Sleep -Seconds 2; if ($env:SQ_TARGET_PROJECT -and (Test-Path -LiteralPath $env:SQ_TARGET_PROJECT)) { Remove-Item -LiteralPath $env:SQ_TARGET_PROJECT -Recurse -Force -ErrorAction SilentlyContinue }"
echo [OK] System_qat uninstall started and will finish in a moment.
echo      Note: XAMPP is kept intact.
exit /b 0
