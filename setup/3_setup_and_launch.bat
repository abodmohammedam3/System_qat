@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Smart Setup ^& Launcher

set "TOOL_VERSION=2.0.0"
set "APP_PORT=8000"
set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "HELPERS_DIR=%SCRIPT_DIR%\helpers"
set "LOG_FILE=%SCRIPT_DIR%\setup_launch_log.txt"
set "STEP_NAME=Initialization"

echo ============================================================================
echo   System_qat - Smart Setup ^& Launcher (v%TOOL_VERSION%)
echo ============================================================================
echo [%date% %time%] System_qat Setup ^& Launcher v%TOOL_VERSION% started > "%LOG_FILE%"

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
    call :FailStep "%STEP_NAME%" "artisan not found in %PROJECT_DIR%" 1
    exit /b 1
)
call :Log "[OK] Project: %PROJECT_DIR%"

:: --- 2. Detect PHP 8.2+ & Mandatory Extensions ---
set "STEP_NAME=Verify PHP and Extensions"
set "PHP_EXE="
for /f "delims=" %%P in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-php 2^>nul') do set "PHP_EXE=%%P"
if "%PHP_EXE%"=="" (
    call :FailStep "%STEP_NAME%" "PHP 8.2+ not found. Install Laragon or XAMPP with PHP 8.2+." 1
    exit /b 1
)
ver >nul
for /f "delims=" %%O in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" check-php "%PROJECT_DIR%" 2^>^&1"') do set "PHP_CHECK_OUT=%%O"
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "!PHP_CHECK_OUT!" !RC!
    exit /b 1
)
call :Log "[OK] PHP: %PHP_EXE% (!PHP_CHECK_OUT!)"

:: --- 3. Detect Composer & NPM ---
set "COMPOSER_EXE="
for /f "delims=" %%C in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir composer 2^>nul') do set "COMPOSER_EXE=%%C"
set "NPM_EXE="
for /f "delims=" %%N in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-tool -PatchDir npm 2^>nul') do set "NPM_EXE=%%N"

pushd "%PROJECT_DIR%"

:: --- 4. Setup .env Safely (Never Overwrite Existing) ---
set "STEP_NAME=Configure .env"
if not exist ".env" (
    if not exist ".env.example" (
        popd
        call :FailStep "%STEP_NAME%" "Neither .env nor .env.example found." 1
        exit /b 1
    )
    copy /y ".env.example" ".env" >nul
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "Failed to copy .env.example to .env." !RC!
        exit /b 1
    )
    set "INPUT_DB_USER=%SQ_DB_USER%"
    set "INPUT_DB_PASS=%SQ_DB_PASS%"
    if "!INPUT_DB_USER!"=="" (
        echo.
        echo [CONFIG] Initial local .env setup:
        set /p "INPUT_DB_USER=         MySQL Username [Enter for root]: "
        if "!INPUT_DB_USER!"=="" set "INPUT_DB_USER=root"
        set /p "INPUT_DB_PASS=         MySQL Password [Enter for empty]: "
    )
    "%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" init-local-env "%PROJECT_DIR%" "!INPUT_DB_USER!" "!INPUT_DB_PASS!" "%APP_PORT%" >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "Failed to configure local .env settings." !RC!
        exit /b 1
    )
    call :Log "[OK] Created and configured .env for local HTTP (%APP_PORT%)."
) else (
    call :Log "[OK] Existing .env preserved (not modified)."
)

ver >nul
for /f "tokens=1,* delims==" %%A in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" get-safe-info "%PROJECT_DIR%" 2^>nul"') do set "%%A=%%B"
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Failed to read .env safely." !RC!
    exit /b 1
)
if "%DB_DATABASE%"=="" (
    popd
    call :FailStep "%STEP_NAME%" "DB_DATABASE is empty in .env. Please set DB_DATABASE before continuing." 1
    exit /b 1
)

:: --- 5. Install Composer Dependencies if vendor missing ---
set "STEP_NAME=Composer Dependencies"
if not exist "vendor\autoload.php" (
    if "%COMPOSER_EXE%"=="" if not exist "composer.phar" (
        popd
        call :FailStep "%STEP_NAME%" "vendor\autoload.php missing and Composer not found." 1
        exit /b 1
    )
    echo [INFO] Installing PHP dependencies...
    if not "%COMPOSER_EXE%"=="" (
        call "%COMPOSER_EXE%" install --optimize-autoloader --no-dev --no-interaction >> "%LOG_FILE%" 2>&1
    ) else (
        "%PHP_EXE%" composer.phar install --optimize-autoloader --no-dev --no-interaction >> "%LOG_FILE%" 2>&1
    )
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "Composer install failed." !RC!
        exit /b 1
    )
    if not exist "vendor\autoload.php" (
        popd
        call :FailStep "%STEP_NAME%" "vendor\autoload.php still missing after Composer install." 1
        exit /b 1
    )
    call :Log "[OK] Composer dependencies installed."
) else (
    call :Log "[OK] vendor\autoload.php verified."
)

:: --- 6. Build Frontend Assets if manifest.json missing ---
set "STEP_NAME=Frontend Vite Build"
if not exist "public\build\manifest.json" (
    if "%NPM_EXE%"=="" (
        popd
        call :FailStep "%STEP_NAME%" "public\build\manifest.json missing and Node/NPM not found." 1
        exit /b 1
    )
    echo [INFO] Building frontend assets...
    if exist "package-lock.json" (
        call "%NPM_EXE%" ci >> "%LOG_FILE%" 2>&1
    ) else (
        call "%NPM_EXE%" install >> "%LOG_FILE%" 2>&1
    )
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "npm ci/install failed." !RC!
        exit /b 1
    )
    call "%NPM_EXE%" run build >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "npm run build failed." !RC!
        exit /b 1
    )
    if not exist "public\build\manifest.json" (
        popd
        call :FailStep "%STEP_NAME%" "public\build\manifest.json not created after build." 1
        exit /b 1
    )
    call :Log "[OK] Vite assets built successfully."
) else (
    call :Log "[OK] public\build\manifest.json verified."
)

:: --- 7. Generate APP_KEY ONLY if empty ---
set "STEP_NAME=Generate APP_KEY"
if "%HAS_APP_KEY%"=="0" (
    echo [INFO] Generating APP_KEY...
    "%PHP_EXE%" artisan key:generate --force >nul 2>>"%LOG_FILE%"
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "artisan key:generate failed." !RC!
        exit /b 1
    )
    call :Log "[OK] APP_KEY generated (value not logged)."
) else (
    call :Log "[OK] Existing APP_KEY preserved."
)

:: --- 8. Verify MySQL Service & Real Connection ---
set "STEP_NAME=Verify MySQL Connection"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action ensure-mysql-service -Port %DB_PORT% >> "%LOG_FILE%" 2>&1
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" test-db-server "%PROJECT_DIR%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Cannot connect to MySQL (%DB_HOST%:%DB_PORT%). Check MySQL service & .env credentials." !RC!
    exit /b 1
)
call :Log "[OK] MySQL server connection verified."

:: --- 9. Inspect Database State (Fresh vs Existing) ---
set "STEP_NAME=Inspect Database State"
ver >nul
for /f "tokens=1,* delims==" %%A in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" inspect-db "%PROJECT_DIR%" 2^>nul"') do set "%%A=%%B"
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Failed to inspect database '%DB_DATABASE%'." !RC!
    exit /b 1
)
call :Log "[INFO] DB_STATE=%DB_STATE% | TABLE_COUNT=%TABLE_COUNT% | HAS_MIGRATIONS=%HAS_MIGRATIONS%"

if "%DB_STATE%"=="NOT_EXISTS" (
    echo [INFO] Database '%DB_DATABASE%' does not exist. Attempting to create ^(utf8mb4^)...
    "%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" create-db "%PROJECT_DIR%" >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "Create Database" "Failed to create '%DB_DATABASE%'. Create it manually or grant CREATE privilege." !RC!
        exit /b 1
    )
    call :Log "[OK] Created database '%DB_DATABASE%'."
    set "DB_STATE=EMPTY"
)

if "%DB_STATE%"=="EMPTY" (
    echo.
    echo [CONFIRM] Database '%DB_DATABASE%' is empty ^(Fresh Installation^).
    echo           Running Seeders will insert initial system roles/admin account.
    set /p "RUN_SEED=Run migrations WITH Seeders? (Y/N): "
    if /i "!RUN_SEED!"=="Y" (
        set "STEP_NAME=Fresh Migrate and Seed"
        "%PHP_EXE%" artisan migrate --force >> "%LOG_FILE%" 2>&1
        set "RC=!errorlevel!"
        if !RC! neq 0 (
            popd
            call :FailStep "!STEP_NAME!" "Migration failed." !RC!
            exit /b 1
        )
        echo.
        echo [INFO] Running Seeders ^(save the generated admin password below if displayed^):
        "%PHP_EXE%" artisan db:seed --force
        set "RC=!errorlevel!"
    ) else (
        set "STEP_NAME=Fresh Migrate Only"
        "%PHP_EXE%" artisan migrate --force >> "%LOG_FILE%" 2>&1
        set "RC=!errorlevel!"
    )
    if !RC! neq 0 (
        popd
        call :FailStep "!STEP_NAME!" "Migration failed." !RC!
        exit /b 1
    )
    call :Log "[OK] !STEP_NAME! completed."
) else (
    echo [INFO] Existing database detected ^(%TABLE_COUNT% tables^). Seeders DISABLED for safety.
    set "STEP_NAME=Existing DB Migration"
    "%PHP_EXE%" artisan migrate --force >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "Pending migration failed on existing database." !RC!
        exit /b 1
    )
    call :Log "[OK] Pending migrations applied (seeders skipped)."
)

:: --- 10. Storage Link & Cache Optimization ---
set "STEP_NAME=Storage Link & Caches"
if not exist "public\storage" (
    "%PHP_EXE%" artisan storage:link >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "artisan storage:link failed." !RC!
        exit /b 1
    )
)
for %%C in ("optimize:clear" "config:cache" "route:cache" "view:cache") do (
    "%PHP_EXE%" artisan %%~C >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "artisan %%~C failed." !RC!
        exit /b 1
    )
)
call :Log "[OK] Storage link & caches verified."

:: --- 11. Check Port Availability & Start Development Server ---
set "STEP_NAME=Start Local Server"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action check-port-free -Port %APP_PORT% >nul 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Port %APP_PORT% is already in use by another application! Free port %APP_PORT% or change APP_PORT." !RC!
    exit /b 1
)

echo [INFO] Starting Laravel development server (artisan serve) on port %APP_PORT%...
echo [NOTE] artisan serve is for local use, not a permanent Windows service.
start "System_qat Server (%APP_PORT%)" /min cmd /c "cd /d "%PROJECT_DIR%" && "%PHP_EXE%" artisan serve --host=127.0.0.1 --port=%APP_PORT%"
timeout /t 3 /nobreak >nul

:: --- 12. Real HTTP Health Check Before Opening Browser ---
set "STEP_NAME=HTTP Health Check"
set "LAUNCH_URL=http://127.0.0.1:%APP_PORT%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action http-health-check -Url "%LAUNCH_URL%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Server did not respond with HTTP 2xx/3xx at %LAUNCH_URL%." !RC!
    exit /b 1
)
call :Log "[OK] HTTP health check passed at %LAUNCH_URL%"

popd
if not "%SQ_NO_OPEN_BROWSER%"=="1" start "" "%LAUNCH_URL%"

echo.
echo ============================================================================
echo   SUCCESS: System_qat is running and verified at %LAUNCH_URL%
echo   Log File: %LOG_FILE%
echo   Note: To enable automatic background backups, run:
echo         setup\worker\install-backup-worker.bat (as Administrator)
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
echo ============================================================================
echo [%date% %time%] [FAILED] Step=!F_STEP! ExitCode=!F_CODE! Reason=!F_MSG! >> "%LOG_FILE%"
if not "%SQ_NO_PAUSE%"=="1" pause
goto :eof
