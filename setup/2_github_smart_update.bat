@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Smart GitHub Updater

set "TOOL_VERSION=2.0.0"
set "APPROVED_BRANCH=update"
set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "HELPERS_DIR=%SCRIPT_DIR%\helpers"
if exist "%SCRIPT_DIR%\update_config.ini" for /f "usebackq tokens=1,2 delims==" %%A in ("%SCRIPT_DIR%\update_config.ini") do if /i "%%A"=="Branch" set "APPROVED_BRANCH=%%B"
if "%APPROVED_BRANCH%"=="" set "APPROVED_BRANCH=update"
set "LOG_FILE=%TEMP%\system_qat_github_update.log"
set "STEP_NAME=Initialization"

echo ============================================================================
echo   System_qat - Smart GitHub Updater (v%TOOL_VERSION%)
echo   Approved Branch: %APPROVED_BRANCH%
echo ============================================================================
echo [%date% %time%] System_qat GitHub Updater v%TOOL_VERSION% started > "%LOG_FILE%"

if not exist "%HELPERS_DIR%\db_helper.php" (
    call :FailStep "Helper Check" "Missing helpers\db_helper.php" 1
    exit /b 1
)
if not exist "%HELPERS_DIR%\patch_helper.ps1" (
    call :FailStep "Helper Check" "Missing helpers\patch_helper.ps1" 1
    exit /b 1
)

:: --- 1. Detect Project Root ---
set "STEP_NAME=Detect Project Root"
set "PROJECT_DIR="
for %%P in ("%SCRIPT_DIR%" "%SCRIPT_DIR%\..") do (
    if exist "%%~fP\artisan" if exist "%%~fP\composer.json" set "PROJECT_DIR=%%~fP"
)
if "%PROJECT_DIR%"=="" (
    for /f "delims=" %%R in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-project 2^>nul') do set "PROJECT_DIR=%%R"
)
if "%PROJECT_DIR%"=="" (
    echo [INFO] Could not auto-detect System_qat folder.
    set /p "PROJECT_DIR=Drag & drop System_qat project folder here and press Enter: "
    set "PROJECT_DIR=!PROJECT_DIR:"=!"
)
if not exist "%PROJECT_DIR%\artisan" (
    call :FailStep "%STEP_NAME%" "Invalid Laravel project folder: %PROJECT_DIR%" 1
    exit /b 1
)
call :Log "[OK] Project: %PROJECT_DIR%"

:: --- 2. Detect Required Tools ---
set "STEP_NAME=Detect Tools"
set "PHP_EXE="
for /f "delims=" %%P in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-php 2^>nul') do set "PHP_EXE=%%P"
if "%PHP_EXE%"=="" (
    call :FailStep "%STEP_NAME%" "PHP 8.2+ not found." 1
    exit /b 1
)
ver >nul
for /f "delims=" %%O in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" check-php "%PROJECT_DIR%" 2^>^&1"') do set "PHP_VER_OUT=%%O"
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "!PHP_VER_OUT!" !RC!
    exit /b 1
)
call :Log "[OK] PHP: %PHP_EXE% (!PHP_VER_OUT!)"

set "GIT_EXE="
for /f "delims=" %%G in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir git 2^>nul') do set "GIT_EXE=%%G"
if "%GIT_EXE%"=="" (
    call :FailStep "%STEP_NAME%" "Git is not installed." 1
    exit /b 1
)
for /f "delims=" %%V in ('"%GIT_EXE%" --version 2^>nul') do set "GIT_VER=%%V"
call :Log "[OK] Git: %GIT_EXE% (%GIT_VER%)"

set "MYSQLDUMP_EXE="
for /f "delims=" %%M in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir mysqldump 2^>nul') do set "MYSQLDUMP_EXE=%%M"
if "%MYSQLDUMP_EXE%"=="" (
    call :FailStep "%STEP_NAME%" "mysqldump.exe not found. Mandatory DB backup cannot run." 1
    exit /b 1
)
call :Log "[OK] mysqldump: %MYSQLDUMP_EXE%"

set "COMPOSER_EXE="
for /f "delims=" %%C in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir composer 2^>nul') do set "COMPOSER_EXE=%%C"

set "NPM_EXE="
for /f "delims=" %%N in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir npm 2^>nul') do set "NPM_EXE=%%N"

pushd "%PROJECT_DIR%"

:: --- 3. Verify Git Repo & Approved Branch ---
set "STEP_NAME=Verify Git Branch"
if not exist ".git\" (
    popd
    call :FailStep "%STEP_NAME%" "Not a Git repository (.git missing)." 1
    exit /b 1
)
set "CUR_BRANCH="
for /f "delims=" %%B in ('"%GIT_EXE%" rev-parse --abbrev-ref HEAD 2^>nul') do set "CUR_BRANCH=%%B"
if /i not "%CUR_BRANCH%"=="%APPROVED_BRANCH%" (
    popd
    call :FailStep "%STEP_NAME%" "Current branch is '%CUR_BRANCH%'. Only '%APPROVED_BRANCH%' is allowed. No auto-checkout performed." 1
    exit /b 1
)
call :Log "[OK] Active branch verified: %CUR_BRANCH%"

:: --- 4. Verify Clean Working Tree (No Auto-Stash) ---
set "STEP_NAME=Verify Clean Working Tree"
set "IS_DIRTY=0"
for /f "delims=" %%S in ('"%GIT_EXE%" status --porcelain 2^>nul') do (
    set "_ST_LINE=%%S"
    if /i not "!_ST_LINE:~3!"=="storage/backups/" if /i not "!_ST_LINE:~3!"=="setup/setup_launch_log.txt" if /i not "!_ST_LINE:~3!"=="setup/patch_update_log.txt" (
        if "!IS_DIRTY!"=="0" (
            echo [ERROR] Local modifications or untracked files detected:
            set "IS_DIRTY=1"
        )
        echo         %%S
        echo [%date% %time%] DIRTY: %%S >> "%LOG_FILE%"
    )
)
if "%IS_DIRTY%"=="1" (
    popd
    call :FailStep "%STEP_NAME%" "Working tree is not clean. Save or back up local changes manually before updating." 1
    exit /b 1
)
call :Log "[OK] Working tree is clean."

:: --- 5. Fetch from GitHub ---
set "STEP_NAME=Git Fetch"
echo [INFO] Fetching origin/%APPROVED_BRANCH%...
"%GIT_EXE%" fetch origin "%APPROVED_BRANCH%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Failed to fetch from GitHub (check internet or credentials)." !RC!
    exit /b 1
)

for /f "delims=" %%H in ('"%GIT_EXE%" rev-parse HEAD 2^>nul') do set "LOCAL_HASH=%%H"
for /f "delims=" %%H in ('"%GIT_EXE%" rev-parse origin/%APPROVED_BRANCH% 2^>nul') do set "REMOTE_HASH=%%H"
call :Log "[INFO] Local HEAD: %LOCAL_HASH% | Remote: %REMOTE_HASH%"

if "%LOCAL_HASH%"=="%REMOTE_HASH%" (
    popd
    echo.
    echo ============================================================================
    echo   System is already up to date ^(%APPROVED_BRANCH% @ %LOCAL_HASH%^).
    echo ============================================================================
    call :Log "[OK] Already up to date. No update steps needed."
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 0
)

:: --- 6. Verify Fast-Forward Only ---
set "STEP_NAME=Verify Fast-Forward"
"%GIT_EXE%" merge-base --is-ancestor "%LOCAL_HASH%" "%REMOTE_HASH%" >nul 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Local branch has diverged from origin/%APPROVED_BRANCH%. Fast-forward impossible." !RC!
    exit /b 1
)
call :Log "[OK] Fast-forward update verified."

:: --- 7. Analyze Changed Files ---
set "STEP_NAME=Analyze Changed Files"
set "NEED_COMPOSER=0"
set "NEED_NPM=0"
for /f "delims=" %%F in ('"%GIT_EXE%" diff --name-only %LOCAL_HASH% %REMOTE_HASH%') do (
    echo [%date% %time%] CHANGED: %%F >> "%LOG_FILE%"
    echo %%F | findstr /i /r "^composer\.json$ ^composer\.lock$" >nul && set "NEED_COMPOSER=1"
    echo %%F | findstr /i /r "^package\.json$ ^package-lock\.json$ ^vite\.config\. ^resources/js/ ^resources/css/ ^resources/sass/" >nul && set "NEED_NPM=1"
)

if "%NEED_COMPOSER%"=="1" if "%COMPOSER_EXE%"=="" if not exist "%PROJECT_DIR%\composer.phar" (
    popd
    call :FailStep "%STEP_NAME%" "Composer update required by incoming changes, but Composer was not found." 1
    exit /b 1
)
if "%NEED_NPM%"=="1" if "%NPM_EXE%"=="" (
    popd
    call :FailStep "%STEP_NAME%" "Frontend rebuild required by incoming changes, but NPM was not found." 1
    exit /b 1
)

:: --- 8. Mandatory Database Backup ---
set "STEP_NAME=Database Backup"
for /f "delims=" %%T in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmmss" 2^>nul') do set "STAMP=%%T"
if "%STAMP%"=="" set "STAMP=%RANDOM%_%RANDOM%"
set "OP_ID=git_%STAMP%_%RANDOM%"
set "BACKUP_ROOT=%PROJECT_DIR%\storage\backups\auto_update\%OP_ID%"
mkdir "%BACKUP_ROOT%" 2>nul
set "DB_BACKUP_FILE=%BACKUP_ROOT%\database_before.sql"

echo [INFO] Creating mandatory database backup...
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" backup-db "%PROJECT_DIR%" "%MYSQLDUMP_EXE%" "%DB_BACKUP_FILE%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Database backup failed. Aborting before code update." !RC!
    exit /b 1
)
call :Log "[OK] Database backup verified: %DB_BACKUP_FILE%"

:: --- 9. Enter Maintenance Mode ---
set "STEP_NAME=Enter Maintenance Mode"
"%PHP_EXE%" artisan down --retry=30 >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "artisan down failed." !RC!
    exit /b 1
)

:: --- 10. Fast-Forward Pull ---
set "STEP_NAME=Apply Git Fast-Forward"
echo [INFO] Applying fast-forward update...
"%GIT_EXE%" merge --ff-only "origin/%APPROVED_BRANCH%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    "%PHP_EXE%" artisan up >> "%LOG_FILE%" 2>&1
    popd
    call :FailStep "%STEP_NAME%" "git merge --ff-only failed." !RC!
    exit /b 1
)
call :Log "[OK] Code updated to %REMOTE_HASH%"

:: --- 11. Composer Install if Needed ---
if "%NEED_COMPOSER%"=="1" (
    set "STEP_NAME=Composer Install"
    echo [INFO] Installing updated PHP dependencies...
    if not "%COMPOSER_EXE%"=="" (
        call "%COMPOSER_EXE%" install --no-dev --prefer-dist --optimize-autoloader --no-interaction >> "%LOG_FILE%" 2>&1
    ) else (
        "%PHP_EXE%" "%PROJECT_DIR%\composer.phar" install --no-dev --prefer-dist --optimize-autoloader --no-interaction >> "%LOG_FILE%" 2>&1
    )
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "Composer install failed. App left in maintenance mode." !RC!
        exit /b 1
    )
    call :Log "[OK] Composer dependencies updated."
)

:: --- 12. NPM Build if Needed ---
if "%NEED_NPM%"=="1" (
    set "STEP_NAME=Frontend Vite Build"
    echo [INFO] Building frontend assets...
    if exist "package-lock.json" (
        call "%NPM_EXE%" ci >> "%LOG_FILE%" 2>&1
    ) else (
        call "%NPM_EXE%" install >> "%LOG_FILE%" 2>&1
    )
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "npm ci/install failed. App left in maintenance mode." !RC!
        exit /b 1
    )
    call "%NPM_EXE%" run build >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "npm run build failed. App left in maintenance mode." !RC!
        exit /b 1
    )
    if not exist "public\build\manifest.json" (
        popd
        call :FailStep "%STEP_NAME%" "public\build\manifest.json missing after build." 1
        exit /b 1
    )
    call :Log "[OK] Frontend assets built."
)

:: --- 13. Run Migrations ---
set "STEP_NAME=Database Migration"
echo [INFO] Running migrations...
"%PHP_EXE%" artisan migrate --force >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Migration failed. App left in maintenance mode. Backup: %BACKUP_ROOT%" !RC!
    exit /b 1
)
call :Log "[OK] Migrations completed."

:: --- 14. Clear & Rebuild Caches ---
set "STEP_NAME=Laravel Cache Refresh"
for %%C in ("optimize:clear" "config:cache" "route:cache" "view:cache") do (
    "%PHP_EXE%" artisan %%~C >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "artisan %%~C failed. App left in maintenance mode." !RC!
        exit /b 1
    )
)
call :Log "[OK] Caches refreshed."

:: --- 15. Health Check & Exit Maintenance Mode ---
set "STEP_NAME=Post-Update Health Check"
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" health-check "%PROJECT_DIR%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Health check failed. App left in maintenance mode." !RC!
    exit /b 1
)

set "STEP_NAME=Exit Maintenance Mode"
"%PHP_EXE%" artisan up >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "artisan up failed." !RC!
    exit /b 1
)
popd

copy /y "%LOG_FILE%" "%BACKUP_ROOT%\operation.log" >nul 2>&1

echo.
echo ============================================================================
echo   SUCCESS: GitHub update (%APPROVED_BRANCH%) completed!
echo   New Commit   : %REMOTE_HASH%
echo   Backup Path  : %BACKUP_ROOT%
echo   Log File     : %LOG_FILE%
echo ============================================================================
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b 0

:Log
set "_LOG_MSG=%~1"
echo !_LOG_MSG!
echo [%date% %time%] !_LOG_MSG! >> "%LOG_FILE%"
goto :eof

:FailStep
set "F_STEP=%~1"
set "F_MSG=%~2"
set "F_CODE=%~3"
echo.
echo ============================================================================
echo [FAILED] Step      : !F_STEP!
echo          Reason    : !F_MSG!
echo          Exit Code : !F_CODE!
echo          Log File  : %LOG_FILE%
if not "%BACKUP_ROOT%"=="" echo          Backup    : %BACKUP_ROOT%
echo ============================================================================
echo [%date% %time%] [FAILED] Step=!F_STEP! ExitCode=!F_CODE! Reason=!F_MSG! >> "%LOG_FILE%"
if not "%BACKUP_ROOT%"=="" copy /y "%LOG_FILE%" "%BACKUP_ROOT%\operation.log" >nul 2>&1
if not "%SQ_NO_PAUSE%"=="1" pause
goto :eof
