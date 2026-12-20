@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Uninstall

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "HELPERS_DIR=%SCRIPT_DIR%\helpers"

net session >nul 2>&1
if errorlevel 1 (
    echo [INFO] Administrator rights are required to uninstall System_qat.
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\elevate.ps1" -Target "%~f0"
    exit /b 0
)

for %%P in ("%SCRIPT_DIR%\..") do set "PROJECT_DIR=%%~fP"
if not exist "%PROJECT_DIR%\artisan" (
    echo [FAILED] Could not locate System_qat project root from %SCRIPT_DIR%
    pause
    exit /b 1
)

echo ============================================================================
echo   System_qat - Uninstall
echo   Folder: %PROJECT_DIR%
echo ============================================================================
echo.
echo This will:
echo   1. Stop the System_qat local server and background worker.
echo   2. Remove the Windows Scheduled Tasks (Queue Worker ^& Scheduler).
echo   3. Remove the Desktop shortcut.
echo   4. Delete the System_qat folder: %PROJECT_DIR%
echo   (XAMPP itself will NOT be removed.)
echo.
set /p "CONFIRM=Type YES to proceed with uninstall: "
if /i not "%CONFIRM%"=="YES" (
    echo [CANCELLED] Uninstall aborted.
    pause
    exit /b 0
)

echo.
echo [1/4] Stopping System_qat server and background workers...
if exist "%HELPERS_DIR%\launcher.ps1" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\launcher.ps1" -Action stop -ProjectDir "%PROJECT_DIR%" -NoUI >nul 2>&1
)
powershell -NoProfile -Command "$p='%PROJECT_DIR%'.ToLowerInvariant(); Get-CimInstance Win32_Process -Filter \"Name='php.exe'\" -ErrorAction SilentlyContinue | Where-Object { $_.CommandLine -and $_.CommandLine.ToLowerInvariant().Replace('/','\').Contains($p) } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }" >nul 2>&1

echo [2/4] Removing background worker and scheduler tasks...
schtasks /end /tn "LaravelQueueWorker_ERP_Q" >nul 2>&1
schtasks /delete /tn "LaravelQueueWorker_ERP_Q" /f >nul 2>&1
schtasks /delete /tn "LaravelScheduler_ERP_Q" /f >nul 2>&1

echo [3/4] Removing Desktop shortcuts...
powershell -NoProfile -Command "foreach($d in @([Environment]::GetFolderPath('CommonDesktopDirectory'),[Environment]::GetFolderPath('Desktop'))){if($d){$p=Join-Path $d 'System_qat.lnk'; if(Test-Path -LiteralPath $p){Remove-Item -LiteralPath $p -Force -ErrorAction SilentlyContinue}}}"

echo [4/4] Database option...
set /p "DROP_DB=Do you ALSO want to DELETE the MySQL database? [y/N]: "
if /i "%DROP_DB%"=="y" (
    set "PHP_EXE=C:\xampp\php\php.exe"
    if exist "!PHP_EXE!" if exist "%HELPERS_DIR%\db_helper.php" (
        for /f "tokens=1,* delims==" %%A in ('""!PHP_EXE!" "%HELPERS_DIR%\db_helper.php" get-safe-info "%PROJECT_DIR%" 2^>nul"') do set "%%A=%%B"
        if not "!DB_DATABASE!"=="" (
            echo [INFO] Dropping database !DB_DATABASE! ...
            "!PHP_EXE!" -r "$env=[]; foreach(@file('%PROJECT_DIR%\.env',FILE_IGNORE_NEW_LINES)?:[] as $l){$l=trim($l);if($l===''||$l[0]==='#')continue;$p=strpos($l,'=');if($p!==false)$env[trim(substr($l,0,$p))]=trim(substr($l,$p+1),\" \t\\\"'\");}; $h=$env['DB_HOST']??'127.0.0.1'; $pt=$env['DB_PORT']??'3306'; $u=$env['DB_USERNAME']??'root'; $pw=$env['DB_PASSWORD']??''; $db=$env['DB_DATABASE']??''; if(preg_match('/^[a-zA-Z0-9_]+$/',$db)){$pdo=new PDO(\"mysql:host=$h;port=$pt\",$u,$pw); $pdo->exec(\"DROP DATABASE IF EXISTS `$db`\"); echo \"DROPPED\n\";}" 2>nul
        )
    )
)

echo.
echo [INFO] Removing %PROJECT_DIR% ...
cd /d "%TEMP%"
start "" /min powershell -NoProfile -WindowStyle Hidden -Command "Start-Sleep -Seconds 2; Remove-Item -LiteralPath '%PROJECT_DIR%' -Recurse -Force -ErrorAction SilentlyContinue"
echo [OK] System_qat uninstall completed.
echo      Note: XAMPP (C:\xampp) is kept intact. To remove XAMPP too, run C:\xampp\uninstall.exe.
exit /b 0

