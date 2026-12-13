@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Dynamic Patch Updater

set "TOOL_VERSION=2.0.0"
set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "HELPERS_DIR=%SCRIPT_DIR%\helpers"
set "PATCH_DIR=%SCRIPT_DIR%\patch"
set "LOG_FILE=%SCRIPT_DIR%\patch_update_log.txt"
set "IN_MAINTENANCE=0"
set "STEP_NAME=Initialization"

echo ============================================================================
echo   System_qat - Dynamic Patch Updater (v%TOOL_VERSION%)
echo ============================================================================
echo [%date% %time%] System_qat Patch Updater v%TOOL_VERSION% started > "%LOG_FILE%"

if not exist "%HELPERS_DIR%\db_helper.php" (
    call :FailStep "Helper Check" "Missing helpers\db_helper.php" 1
    exit /b 1
)
if not exist "%HELPERS_DIR%\patch_helper.ps1" (
    call :FailStep "Helper Check" "Missing helpers\patch_helper.ps1" 1
    exit /b 1
)

:: --- 1. Validate patch directory ---
set "STEP_NAME=Validate Patch Directory"
if not exist "%PATCH_DIR%\" (
    call :FailStep "%STEP_NAME%" "Patch folder not found: %PATCH_DIR%" 1
    exit /b 1
)

:: --- 2. Detect Project Root ---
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
    call :FailStep "%STEP_NAME%" "artisan not found in %PROJECT_DIR%" 1
    exit /b 1
)
if not exist "%PROJECT_DIR%\composer.json" (
    call :FailStep "%STEP_NAME%" "composer.json not found in %PROJECT_DIR%" 1
    exit /b 1
)
if not exist "%PROJECT_DIR%\vendor\autoload.php" (
    call :FailStep "%STEP_NAME%" "vendor\autoload.php missing. Run 3_setup_and_launch.bat first." 1
    exit /b 1
)
call :Log "[OK] Project: %PROJECT_DIR%"

:: --- 3. Detect PHP 8.2+ & Verify Extensions ---
set "STEP_NAME=Detect and Verify PHP"
set "PHP_EXE="
for /f "delims=" %%P in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-php 2^>nul') do set "PHP_EXE=%%P"
if "%PHP_EXE%"=="" (
    call :FailStep "%STEP_NAME%" "PHP 8.2+ not found on this machine." 1
    exit /b 1
)
ver >nul
for /f "delims=" %%O in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" check-php "%PROJECT_DIR%" 2^>^&1"') do (
    set "PHP_CHECK_OUT=%%O"
)
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "!PHP_CHECK_OUT!" !RC!
    exit /b 1
)
call :Log "[OK] PHP: %PHP_EXE% (!PHP_CHECK_OUT!)"

:: --- 4. Detect mysqldump ---
set "STEP_NAME=Detect mysqldump"
set "MYSQLDUMP_EXE="
for /f "delims=" %%M in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir mysqldump 2^>nul') do set "MYSQLDUMP_EXE=%%M"
if "%MYSQLDUMP_EXE%"=="" (
    call :FailStep "%STEP_NAME%" "mysqldump.exe not found. Cannot guarantee safe database backup." 1
    exit /b 1
)
call :Log "[OK] mysqldump: %MYSQLDUMP_EXE%"

:: --- 5. Read safe .env metadata ---
set "STEP_NAME=Read .env Configuration"
if not exist "%PROJECT_DIR%\.env" (
    call :FailStep "%STEP_NAME%" ".env file is missing in %PROJECT_DIR%" 1
    exit /b 1
)
ver >nul
for /f "tokens=1,* delims==" %%A in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" get-safe-info "%PROJECT_DIR%" 2^>nul"') do (
    set "%%A=%%B"
)
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "Failed to parse .env via db_helper.php" !RC!
    exit /b 1
)
if "%DB_DATABASE%"=="" (
    call :FailStep "%STEP_NAME%" "DB_DATABASE is empty in .env" 1
    exit /b 1
)
if "%APP_URL%"=="" set "APP_URL=http://127.0.0.1:8000"
call :Log "[OK] Database target: %DB_DATABASE% on %DB_HOST%:%DB_PORT%"

:: --- 6. Unique Operation ID & Backup Folder ---
for /f "delims=" %%T in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmmss" 2^>nul') do set "STAMP=%%T"
if "%STAMP%"=="" set "STAMP=%RANDOM%_%RANDOM%"
set "OP_ID=patch_%STAMP%_%RANDOM%"
set "BACKUP_ROOT=%PROJECT_DIR%\storage\backups\auto_update\%OP_ID%"
mkdir "%BACKUP_ROOT%" 2>nul
if not exist "%BACKUP_ROOT%\" (
    call :FailStep "Create Backup Folder" "Cannot create %BACKUP_ROOT%" 1
    exit /b 1
)

:: --- 7. Mandatory Database Backup ---
set "STEP_NAME=Database Backup"
set "DB_BACKUP_FILE=%BACKUP_ROOT%\database_before.sql"
echo [INFO] Creating mandatory database backup...
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" backup-db "%PROJECT_DIR%" "%MYSQLDUMP_EXE%" "%DB_BACKUP_FILE%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "Database backup failed! Update aborted before touching any files." !RC!
    exit /b 1
)
call :Log "[OK] Database backup verified: %DB_BACKUP_FILE%"

:: --- 8. Security Validation & Pre-Copy File Backup ---
set "STEP_NAME=Validate Patch & Backup Target Files"
echo [INFO] Validating patch paths and backing up target files...
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action validate-and-backup-patch -ProjectDir "%PROJECT_DIR%" -PatchDir "%PATCH_DIR%" -BackupDir "%BACKUP_ROOT%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "Patch rejected (protected file, traversal, symlink, or backup failure). See log." !RC!
    exit /b 1
)
call :Log "[OK] Patch validated and existing files backed up with manifest.json"

:: --- 8b. Syntax check every patched PHP file BEFORE touching the project ---
set "STEP_NAME=Patch PHP Syntax Check"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action php-lint -PatchDir "%PATCH_DIR%" -PhpExe "%PHP_EXE%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "A patched PHP file has a syntax error. Nothing was copied." !RC!
    exit /b 1
)
call :Log "[OK] Patched PHP files pass php -l."

:: --- 8c. Refuse a Composer change that cannot be installed ---
set "STEP_NAME=Check Composer Changes"
set "NEED_COMPOSER=0"
if exist "%PATCH_DIR%\composer.lock" set "NEED_COMPOSER=1"
if exist "%PATCH_DIR%\composer.json" set "NEED_COMPOSER=1"
if "%NEED_COMPOSER%"=="1" (
    set "COMPOSER_EXE="
    for /f "delims=" %%C in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir composer 2^>nul') do set "COMPOSER_EXE=%%C"
    if "!COMPOSER_EXE!"=="" if not exist "%PROJECT_DIR%\composer.phar" (
        call :FailStep "%STEP_NAME%" "The patch changes Composer dependencies, but Composer was not found on this computer." 1
        exit /b 1
    )
    call :Log "[INFO] Patch contains Composer changes. composer install will run after the copy."
)

:: --- 9. Enter Maintenance Mode ---
set "STEP_NAME=Enter Maintenance Mode"
pushd "%PROJECT_DIR%"
"%PHP_EXE%" artisan down --retry=30 >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "artisan down failed. Aborting before file copy." !RC!
    exit /b 1
)
set "IN_MAINTENANCE=1"
call :Log "[OK] Maintenance mode enabled."

:: --- 10. Copy Patch Files via Robocopy (No /MIR, Protected Exclusions) ---
set "STEP_NAME=Copy Patch Files"
echo [INFO] Applying modified files...
robocopy "%PATCH_DIR%" "%PROJECT_DIR%" /E /COPY:DAT /R:2 /W:1 /NP /NFL /NDL /XF .env .env.* *.log /XD .git storage vendor node_modules >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! GEQ 8 (
    echo [ERROR] Robocopy failed with code !RC!. Rolling back replaced files...
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action rollback-files -ProjectDir "%PROJECT_DIR%" -BackupDir "%BACKUP_ROOT%" >> "%LOG_FILE%" 2>&1
    "%PHP_EXE%" artisan up >> "%LOG_FILE%" 2>&1
    popd
    call :FailStep "%STEP_NAME%" "Robocopy failed (code !RC!). Original files restored from backup." !RC!
    exit /b 1
)
call :Log "[OK] Patch files copied (robocopy exit code !RC!)."

:: --- 10b. Delete files that the patch removed or renamed ---
set "STEP_NAME=Apply Patch Deletions"
set "DELETION_LIST="
if exist "%SCRIPT_DIR%\patch_deleted.txt" set "DELETION_LIST=%SCRIPT_DIR%\patch_deleted.txt"
if "!DELETION_LIST!"=="" if exist "%PATCH_DIR%\patch_deleted.txt" set "DELETION_LIST=%PATCH_DIR%\patch_deleted.txt"
if not "!DELETION_LIST!"=="" (
    echo [INFO] Removing files listed in patch_deleted.txt...
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action apply-deletions -ProjectDir "%PROJECT_DIR%" -ListFile "!DELETION_LIST!" -BackupDir "%BACKUP_ROOT%" >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action rollback-files -ProjectDir "%PROJECT_DIR%" -BackupDir "%BACKUP_ROOT%" >> "%LOG_FILE%" 2>&1
        "%PHP_EXE%" artisan up >> "%LOG_FILE%" 2>&1
        popd
        call :FailStep "%STEP_NAME%" "Deletion list rejected (protected path or unsafe entry). Original files restored." !RC!
        exit /b 1
    )
    call :Log "[OK] Deletion list applied."
) else (
    call :Log "[INFO] No patch_deleted.txt in the patch. Nothing to delete."
)

:: --- 10c. Composer install when the patch changes dependencies ---
if "%NEED_COMPOSER%"=="1" (
    set "STEP_NAME=Composer Install"
    echo [INFO] Installing updated PHP dependencies...
    if not "!COMPOSER_EXE!"=="" (
        call "!COMPOSER_EXE!" install --no-dev --prefer-dist --optimize-autoloader --no-interaction >> "%LOG_FILE%" 2>&1
    ) else (
        "%PHP_EXE%" "%PROJECT_DIR%\composer.phar" install --no-dev --prefer-dist --optimize-autoloader --no-interaction >> "%LOG_FILE%" 2>&1
    )
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "Composer install failed. App left in maintenance mode. Backup: %BACKUP_ROOT%" !RC!
        exit /b 1
    )
    call :Log "[OK] Composer dependencies updated."
)

:: --- 11. Run Database Migrations ---
set "STEP_NAME=Database Migration"
echo [INFO] Running migrations...
"%PHP_EXE%" artisan migrate --force >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    echo.
    echo [CRITICAL] Migration failed! System remains in MAINTENANCE MODE to protect data.
    echo            DO NOT auto-restore DB blindly if transactions occurred.
    echo            Backup location: %BACKUP_ROOT%
    call :FailStep "%STEP_NAME%" "artisan migrate --force failed. App left in maintenance mode." !RC!
    exit /b 1
)
call :Log "[OK] Migrations completed."

:: --- 12. Clear & Rebuild Laravel Caches ---
set "STEP_NAME=Laravel Cache Refresh"
echo [INFO] Refreshing Laravel caches...
for %%C in ("optimize:clear" "config:cache" "route:cache" "view:cache") do (
    "%PHP_EXE%" artisan %%~C >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "artisan %%~C failed. App left in maintenance mode." !RC!
        exit /b 1
    )
)
"%PHP_EXE%" artisan queue:restart >> "%LOG_FILE%" 2>&1
call :Log "[OK] All Laravel caches refreshed and queue worker restart signalled."

:: --- 13. Post-Update Application Health Check ---
set "STEP_NAME=Post-Update Health Check"
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" health-check "%PROJECT_DIR%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Health check failed (DB or Vite manifest). App left in maintenance mode." !RC!
    exit /b 1
)
call :Log "[OK] Application health check passed."

:: --- 14. Exit Maintenance Mode ---
set "STEP_NAME=Exit Maintenance Mode"
"%PHP_EXE%" artisan up >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "artisan up failed." !RC!
    exit /b 1
)
set "IN_MAINTENANCE=0"

:: --- 14b. HTTP check (only when a local server is already running) ---
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action http-health-check -Url "%APP_URL%" >> "%LOG_FILE%" 2>&1
if errorlevel 1 (
    call :Log "[WARN] No local server answered at %APP_URL%. Start it with setup\System_qat_Launcher.bat to confirm the page loads."
) else (
    call :Log "[OK] Local server answered at %APP_URL%"
)

popd
call :Log "[OK] Maintenance mode disabled."

:: --- 14c. Record the installed version for the patch builder ---
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action write-version -ProjectDir "%PROJECT_DIR%" -Version "%TOOL_VERSION%" -SourceRef "patch:%OP_ID%" >> "%LOG_FILE%" 2>&1

copy /y "%LOG_FILE%" "%BACKUP_ROOT%\operation.log" >nul 2>&1

echo.
echo ============================================================================
echo   SUCCESS: Patch update completed and verified!
echo   Operation ID : %OP_ID%
echo   Backup Path  : %BACKUP_ROOT%
echo   Log File     : %LOG_FILE%
echo ============================================================================
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b 0

:: ============================================================================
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
