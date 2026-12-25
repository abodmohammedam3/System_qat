@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - One-Click Installer

set "TOOL_VERSION=3.2.0"
set "APP_PORT=8000"
set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
if exist "%SCRIPT_DIR%\..\VERSION" set /p TOOL_VERSION=<"%SCRIPT_DIR%\..\VERSION"
if exist "%SCRIPT_DIR%\VERSION" set /p TOOL_VERSION=<"%SCRIPT_DIR%\VERSION"
set "HELPERS_DIR=%SCRIPT_DIR%\helpers"
set "LOG_FILE=%SCRIPT_DIR%\install_log.txt"
set "STEP_NAME=Initialization"

:: Default install target. Override with:  set SQ_INSTALL_DIR=D:\xampp\htdocs\System_qat
set "INSTALL_DIR=C:\xampp\htdocs\System_qat"
if not "%SQ_INSTALL_DIR%"=="" set "INSTALL_DIR=%SQ_INSTALL_DIR%"

echo ============================================================================
echo   System_qat - One-Click Installer ^& Launcher (v%TOOL_VERSION%)
echo ============================================================================
echo [%date% %time%] Installer v%TOOL_VERSION% started > "%LOG_FILE%"

if not exist "%HELPERS_DIR%\install_helper.ps1" (
    echo [FAILED] Missing helpers\install_helper.ps1
    pause
    exit /b 1
)
if not exist "%HELPERS_DIR%\db_helper.php" (
    echo [FAILED] Missing helpers\db_helper.php
    pause
    exit /b 1
)

:: --- 0. Administrator rights (XAMPP, Node.js and scheduled tasks need them) ---
net session >nul 2>&1
if errorlevel 1 (
    echo [INFO] Administrator rights are required. Accept the Windows prompt to continue.
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\elevate.ps1" -Target "%~f0"
    exit /b 0
)

:: Prevent two concurrent installer runs from clobbering install_log.txt and robocopy.
powershell -NoProfile -Command "Start-Sleep -Milliseconds 400; $c=@(Get-CimInstance Win32_Process -Filter \"Name='cmd.exe'\" -ErrorAction SilentlyContinue | Where-Object { $_.CommandLine -like '*0_install_and_run.bat*' }).Count; if($c -gt 1){exit 1}else{exit 0}" >nul 2>&1
if errorlevel 1 (
    echo [WARNING] Another instance of 0_install_and_run.bat is already running.
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

:: --- 1. Find the project that must be installed ---
set "STEP_NAME=Detect Source Project"
set "SRC_PROJECT="
for %%P in ("%SCRIPT_DIR%" "%SCRIPT_DIR%\..") do (
    if exist "%%~fP\artisan" if exist "%%~fP\composer.json" set "SRC_PROJECT=%%~fP"
)
if "%SRC_PROJECT%"=="" (
    echo.
    echo [FAILED] artisan + composer.json not found next to this installer.
    echo          Put 0_install_and_run.bat and the helpers folder inside the project.
    echo.
    pause
    exit /b 1
)
call :Log "[OK] Source project: %SRC_PROJECT%"

:: --- 2. XAMPP (PHP + MySQL) ---
set "STEP_NAME=Install XAMPP"
set "XAMPP_DIR="
for /f "tokens=1,* delims==" %%A in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action ensure-xampp -InstallerDir "%SCRIPT_DIR%\installers" -AutoDownload 2^>^&1') do (
    if /i "%%A"=="XAMPP_DIR" set "XAMPP_DIR=%%B"
    if /i "%%A"=="INSTALLING_XAMPP" echo [INFO] Installing XAMPP, this can take a few minutes...
)
if "%XAMPP_DIR%"=="" (
    call :FailStep "%STEP_NAME%" "XAMPP was not found and could not be installed. Put the XAMPP installer in setup\installers\ or install XAMPP manually, then run again." 1
    exit /b 1
)
call :Log "[OK] XAMPP: %XAMPP_DIR%"

:: Install inside the XAMPP folder of this machine unless the user chose a path.
if "%SQ_INSTALL_DIR%"=="" set "INSTALL_DIR=%XAMPP_DIR%\htdocs\System_qat"

set "PHP_EXE=%XAMPP_DIR%\php\php.exe"
if not exist "%PHP_EXE%" (
    call :FailStep "%STEP_NAME%" "php.exe not found in %XAMPP_DIR%\php" 1
    exit /b 1
)

:: --- 3. PHP extensions ---
set "STEP_NAME=Prepare PHP"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action prepare-php -PhpExe "%PHP_EXE%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "PHP extensions could not be enabled. See %LOG_FILE%" !RC!
    exit /b 1
)
for /f "delims=" %%O in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" check-php "%SRC_PROJECT%" 2^>^&1"') do set "PHP_VER_OUT=%%O"
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "!PHP_VER_OUT! Install XAMPP with PHP 8.2 or newer." !RC!
    exit /b 1
)
call :Log "[OK] PHP: !PHP_VER_OUT!"

:: --- 4-5. Composer/Node are needed ONLY when the package does not include vendor/build ---
set "COMPOSER_EXE="
set "NPM_EXE="
set "NEED_COMPOSER=0"
set "NEED_NODE=0"
if not exist "%SRC_PROJECT%\vendor\autoload.php" set "NEED_COMPOSER=1"
if not exist "%SRC_PROJECT%\public\build\manifest.json" set "NEED_NODE=1"

if "%NEED_COMPOSER%"=="1" goto :composer_needed
call :Log "[OK] Bundled vendor\autoload.php found. Composer is not required."
goto :composer_done
:composer_needed
set "STEP_NAME=Install Composer"
for /f "tokens=1,* delims==" %%A in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action ensure-composer -PhpExe "%PHP_EXE%" 2^>^&1') do (
    if /i "%%A"=="COMPOSER_EXE" set "COMPOSER_EXE=%%B"
)
if "%COMPOSER_EXE%"=="" (
    call :FailStep "%STEP_NAME%" "vendor\autoload.php is missing and Composer could not be installed (offline package must include vendor)." 1
    exit /b 1
)
call :Log "[OK] Composer: %COMPOSER_EXE%"
:composer_done

if "%NEED_NODE%"=="1" goto :node_needed
call :Log "[OK] Bundled public\build\manifest.json found. Node.js is not required."
goto :node_done
:node_needed
set "STEP_NAME=Install Node.js"
for /f "tokens=1,* delims==" %%A in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action ensure-node 2^>^&1') do (
    if /i "%%A"=="NPM_EXE" set "NPM_EXE=%%B"
)
if "%NPM_EXE%"=="" (
    echo [WARNING] Node.js is not available. Frontend build will be skipped.
    call :Log "[WARNING] Node.js not available."
) else (
    call :Log "[OK] Node/NPM: %NPM_EXE%"
)
:node_done

:: --- 6. Copy the project to the install path ---
set "STEP_NAME=Place Project Files"
if /i "%SRC_PROJECT%"=="%INSTALL_DIR%" (
    set "PROJECT_DIR=%INSTALL_DIR%"
    call :Log "[OK] Project already installed at %PROJECT_DIR%"
) else (
    if exist "%INSTALL_DIR%\artisan" if exist "%INSTALL_DIR%\.env" (
        call :FailStep "%STEP_NAME%" "An existing System_qat installation was detected at %INSTALL_DIR%. Installation stopped to protect existing files and DATA. Use System_qat_Launcher.bat to run it, or the update tools to update it." 2
        exit /b 2
    )
    echo [INFO] Copying project to %INSTALL_DIR% ...
    if not exist "%INSTALL_DIR%\" mkdir "%INSTALL_DIR%" >nul 2>&1
    robocopy "%SRC_PROJECT%" "%INSTALL_DIR%" /E /COPY:DAT /R:2 /W:2 /NP /NFL /NDL /XF *.log *.sql *.sqlite *.zip *.exe .env .env.testing .env.backup* .env.production .env.local update_token.txt .patch_base.txt .phpunit.result.cache fixed.md AI_ACCEPTANCE_TEST_PLAN.md CLIENT_DELIVERY_AND_UPDATE_GUIDE.md WORKFLOW_GUIDE.md /XD .git node_modules tests scripts .freebuff .cloud-attachments .phpunit.cache setup\dist_updates setup\patch setup\keys setup\tests setup\readable storage\backups storage\logs storage\diagnostics storage\app\runtime storage\app\worker storage\app\private storage\app\public bootstrap\cache storage\framework\cache storage\framework\sessions storage\framework\views public\storage >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! GEQ 8 (
        call :FailStep "%STEP_NAME%" "Copy to %INSTALL_DIR% failed (robocopy code !RC!)." !RC!
        exit /b 1
    )
    set "PROJECT_DIR=%INSTALL_DIR%"
    call :Log "[OK] Project copied to !PROJECT_DIR!"
)
if not exist "%PROJECT_DIR%\artisan" (
    call :FailStep "%STEP_NAME%" "artisan missing in %PROJECT_DIR%" 1
    exit /b 1
)
for %%D in ("storage\logs" "storage\framework\cache\data" "storage\framework\sessions" "storage\framework\views" "storage\app\private" "storage\app\public" "storage\app\runtime" "bootstrap\cache") do (
    if not exist "%PROJECT_DIR%\%%~D\" mkdir "%PROJECT_DIR%\%%~D" >nul 2>&1
)

:: --- 7. MySQL server must be running ---
set "STEP_NAME=Start MySQL"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action start-xampp-mysql -XamppDir "%XAMPP_DIR%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    call :FailStep "%STEP_NAME%" "MySQL did not start. Open the XAMPP Control Panel, start MySQL, then run this file again." !RC!
    exit /b 1
)
call :Log "[OK] MySQL is listening on port 3306"

:: --- 8. .env and database credentials ---
set "STEP_NAME=Configure .env"
pushd "%PROJECT_DIR%"
if errorlevel 1 (
    call :FailStep "Configure .env" "Cannot enter project folder %PROJECT_DIR%." 1
    exit /b 1
)
if not exist ".env" (
    if not exist ".env.example" (
        popd
        call :FailStep "%STEP_NAME%" "Neither .env nor .env.example found." 1
        exit /b 1
    )
    copy /y ".env.example" ".env" >nul
    "%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" init-local-env "%PROJECT_DIR%" "root" "%APP_PORT%" "" >> "%LOG_FILE%" 2>&1
    call :Log "[OK] .env created for local HTTP on port %APP_PORT%."
) else (
    call :Log "[OK] Existing .env preserved."
)

"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" test-db-server "%PROJECT_DIR%" >nul 2>&1
if errorlevel 1 (
    echo.
    echo [CONFIG] MySQL login with user "root" and an empty password failed.
    set /p "INPUT_DB_USER=         MySQL username [Enter for root]: "
    if "!INPUT_DB_USER!"=="" set "INPUT_DB_USER=root"
    set /p "INPUT_DB_PASS=         MySQL password [Enter if none]: "
    "%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" init-local-env "%PROJECT_DIR%" "!INPUT_DB_USER!" "%APP_PORT%" "!INPUT_DB_PASS!" >> "%LOG_FILE%" 2>&1
    "%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" test-db-server "%PROJECT_DIR%" >nul 2>&1
    if errorlevel 1 (
        popd
        call :FailStep "%STEP_NAME%" "Cannot log in to MySQL. Check the XAMPP MySQL user and password, then edit .env." 1
        exit /b 1
    )
)

for /f "tokens=1,* delims==" %%A in ('""%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" get-safe-info "%PROJECT_DIR%" 2^>nul"') do set "%%A=%%B"
if "%DB_DATABASE%"=="" (
    popd
    call :FailStep "%STEP_NAME%" "DB_DATABASE is empty in .env" 1
    exit /b 1
)
call :Log "[OK] Database target: %DB_DATABASE%"

:: --- 9. Composer dependencies ---
set "STEP_NAME=Composer Install"
if exist "vendor\autoload.php" (
    call :Log "[OK] vendor\autoload.php verified."
) else (
    echo [INFO] Installing PHP dependencies, this can take a few minutes...
    call "%COMPOSER_EXE%" install --optimize-autoloader --no-interaction >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "Composer install failed. See %LOG_FILE%" !RC!
        exit /b 1
    )
    call :Log "[OK] Composer dependencies installed."
)

:: --- 10. Frontend assets ---
set "STEP_NAME=Frontend Build"
if exist "public\build\manifest.json" (
    call :Log "[OK] public\build\manifest.json verified."
) else (
    if "%NPM_EXE%"=="" (
        popd
        call :FailStep "%STEP_NAME%" "public\build\manifest.json is missing and Node.js is not available." 1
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
        call :FailStep "%STEP_NAME%" "npm install failed. See %LOG_FILE%" !RC!
        exit /b 1
    )
    call "%NPM_EXE%" run build >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "npm run build failed. See %LOG_FILE%" !RC!
        exit /b 1
    )
    if not exist "public\build\manifest.json" (
        popd
        call :FailStep "%STEP_NAME%" "public\build\manifest.json was not created." 1
        exit /b 1
    )
    call :Log "[OK] Frontend assets built."
)

:: --- 11. APP_KEY ---
set "STEP_NAME=Generate APP_KEY"
if "%HAS_APP_KEY%"=="0" (
    "%PHP_EXE%" "%PROJECT_DIR%\artisan" key:generate --force >nul 2>>"%LOG_FILE%"
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "artisan key:generate failed." !RC!
        exit /b 1
    )
    call :Log "[OK] APP_KEY generated."
) else (
    call :Log "[OK] Existing APP_KEY preserved."
)

:: --- 12. Database structure and first data ---
set "STEP_NAME=Create Database"
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" inspect-db "%PROJECT_DIR%" > "%TEMP%\sq_db_state.txt" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Cannot inspect database '%DB_DATABASE%'. Check .env and MySQL." !RC!
    exit /b 1
)
for /f "usebackq tokens=1,* delims==" %%A in ("%TEMP%\sq_db_state.txt") do set "%%A=%%B"
call :Log "[INFO] DB_STATE=%DB_STATE% TABLE_COUNT=%TABLE_COUNT%"

if "%DB_STATE%"=="NOT_EXISTS" (
    "%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" create-db "%PROJECT_DIR%" >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "Create Database" "Cannot create '%DB_DATABASE%'. Create it in phpMyAdmin and run again." !RC!
        exit /b 1
    )
    set "DB_STATE=EMPTY"
    call :Log "[OK] Database '%DB_DATABASE%' created."
)

set "STEP_NAME=Run Migrations"
echo [INFO] Running migrations...
"%PHP_EXE%" "%PROJECT_DIR%\artisan" migrate --force >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "migrations failed. See %LOG_FILE%" !RC!
    exit /b 1
)
call :Log "[OK] Migrations completed."

set "NEEDS_SEED=0"
if "%DB_STATE%"=="EMPTY" set "NEEDS_SEED=1"
set "SEED_CHECK_OUT=%TEMP%\sq_needs_seed.txt"
"%PHP_EXE%" "%HELPERS_DIR%\db_helper.php" needs-seed "%PROJECT_DIR%" > "%SEED_CHECK_OUT%" 2>> "%LOG_FILE%"
set "RC=!errorlevel!"
if !RC! equ 0 (
    for /f "usebackq tokens=1,* delims==" %%A in ("%SEED_CHECK_OUT%") do if /i "%%A"=="NEEDS_SEED" set "NEEDS_SEED=%%B"
) else (
    call :Log "[WARNING] needs-seed check returned code !RC!; falling back to NEEDS_SEED=!NEEDS_SEED!."
)
if exist "%SEED_CHECK_OUT%" del /q "%SEED_CHECK_OUT%" >nul 2>&1

if "%NEEDS_SEED%"=="1" (
    set "STEP_NAME=Seed Initial Data"
    echo [INFO] Seeding chart of accounts, roles, and screens...
    echo [INFO] Admin account will be created via browser first-time setup at /setup.
    "%PHP_EXE%" "%PROJECT_DIR%\artisan" db:seed --force >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "db:seed failed. See %LOG_FILE%" !RC!
        exit /b 1
    )
    echo.
    echo [INFO] Last lines of the seeder output:
    powershell -NoProfile -Command "Get-Content -LiteralPath '%LOG_FILE%' -Tail 12"
    call :Log "[OK] Seeders completed."
) else (
    call :Log "[OK] Existing chart of accounts and roles detected; seeders skipped."
)

:: --- 13. Storage link and caches ---
set "STEP_NAME=Storage Link and Caches"
if not exist "public\storage" (
    "%PHP_EXE%" "%PROJECT_DIR%\artisan" storage:link >> "%LOG_FILE%" 2>&1
)
for %%C in ("optimize:clear" "config:cache" "route:cache" "view:cache") do (
    "%PHP_EXE%" "%PROJECT_DIR%\artisan" %%~C >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        popd
        call :FailStep "%STEP_NAME%" "artisan %%~C failed. See %LOG_FILE%" !RC!
        exit /b 1
    )
)
call :Log "[OK] Storage link and caches ready."

:: --- 14. Queue worker and scheduler ---
set "STEP_NAME=Install Worker Tasks"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action install-worker-tasks -ProjectDir "%PROJECT_DIR%" -PhpExe "%PHP_EXE%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    echo [WARNING] Worker tasks were not installed (code !RC!). Backups will not run in the background.
    call :Log "[WARNING] Worker tasks failed with code !RC!."
) else (
    call :Log "[OK] Queue worker and scheduler tasks registered."
)

:: --- 15. Runtime cache for the fast launcher ---
set "STEP_NAME=Write Runtime Settings"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action write-runtime -ProjectDir "%PROJECT_DIR%" -PhpExe "%PHP_EXE%" -Port %APP_PORT% -XamppDir "%XAMPP_DIR%" >> "%LOG_FILE%" 2>&1
set "RC=!errorlevel!"
if !RC! neq 0 (
    popd
    call :FailStep "%STEP_NAME%" "Cannot write storage\app\runtime. Check folder permissions." !RC!
    exit /b 1
)
set "APP_VERSION=%TOOL_VERSION%"
if exist "%SRC_PROJECT%\VERSION" set /p APP_VERSION=<"%SRC_PROJECT%\VERSION"
if "%APP_VERSION%"=="" set "APP_VERSION=%TOOL_VERSION%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action write-version -ProjectDir "%PROJECT_DIR%" -Version "%APP_VERSION%" -Build "1" -SourceRef "one-click-installer" >> "%LOG_FILE%" 2>&1

:: --- 16. Desktop shortcut ---
set "STEP_NAME=Create Desktop Shortcut"
set "LAUNCHER=%PROJECT_DIR%\setup\System_qat_Launcher.bat"
if not exist "%LAUNCHER%" (
    echo [WARNING] setup\System_qat_Launcher.bat is missing in the installed copy. Shortcut skipped.
    call :Log "[WARNING] Launcher missing at %LAUNCHER%"
) else (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\install_helper.ps1" -Action create-shortcut -ProjectDir "%PROJECT_DIR%" -LauncherPath "%LAUNCHER%" >> "%LOG_FILE%" 2>&1
    set "RC=!errorlevel!"
    if !RC! neq 0 (
        echo [WARNING] Desktop shortcut could not be created.
        call :Log "[WARNING] Shortcut failed with code !RC!."
    ) else (
        call :Log "[OK] Desktop shortcut created."
    )
)

popd

echo.
echo ============================================================================
echo   INSTALLATION COMPLETE
echo   Folder   : %PROJECT_DIR%
echo   Shortcut : Desktop \ System_qat
echo   Log File : %LOG_FILE%
echo ============================================================================
echo [INFO] Starting the system now...
echo.

call "%PROJECT_DIR%\setup\System_qat_Launcher.bat"
set "LAUNCH_RC=%errorlevel%"
if %LAUNCH_RC% neq 0 (
    echo.
    echo [WARNING] Installation finished, but the launcher returned code %LAUNCH_RC%.
    echo           Check %PROJECT_DIR%\storage\logs\launcher.log or use the Desktop shortcut.
    call :Log "[WARNING] Launcher exited with code %LAUNCH_RC%."
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b %LAUNCH_RC%
)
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
echo.
if not "%SQ_NO_PAUSE%"=="1" pause
goto :eof
