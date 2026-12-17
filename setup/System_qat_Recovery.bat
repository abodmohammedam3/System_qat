@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Recovery Tool

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "REC=%SCRIPT_DIR%\helpers\recovery.ps1"
set "BM=%SCRIPT_DIR%\helpers\backup_manager.ps1"

if not exist "%REC%" (
    echo [FAILED] Missing helpers\recovery.ps1
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

if not "%~1"=="" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%REC%" %*
    set "RC=%errorlevel%"
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b !RC!
)

:menu
echo ============================================================================
echo   System_qat - Recovery Tool
echo ============================================================================
echo   1. Status and health check
echo   2. Safe repair (folders, storage link, caches)
echo   3. List backups
echo   4. Restore latest backup - FILES ONLY
echo   5. Restore latest backup - FILES + DATABASE (destructive, asks confirmation)
echo   6. Create diagnostics report
echo   0. Exit
echo.
set "CHOICE="
set /p "CHOICE=Choose then press Enter: "
if "%CHOICE%"=="1" goto status
if "%CHOICE%"=="2" goto repair
if "%CHOICE%"=="3" goto list
if "%CHOICE%"=="4" goto restorefiles
if "%CHOICE%"=="5" goto restoreall
if "%CHOICE%"=="6" goto diag
if "%CHOICE%"=="0" exit /b 0
goto menu

:status
powershell -NoProfile -ExecutionPolicy Bypass -File "%REC%" -Action status
goto done

:repair
powershell -NoProfile -ExecutionPolicy Bypass -File "%REC%" -Action repair
goto done

:list
powershell -NoProfile -ExecutionPolicy Bypass -File "%BM%" -Action list
goto done

:restorefiles
powershell -NoProfile -ExecutionPolicy Bypass -File "%REC%" -Action restore-latest
goto done

:restoreall
echo.
echo WARNING: Restoring the database replaces current data and discards transactions made after the backup.
set "CONFIRM="
set /p "CONFIRM=Type YES to restore files AND database, or anything else to cancel: "
if /i not "%CONFIRM%"=="YES" (
    echo Cancelled.
    goto done
)
powershell -NoProfile -ExecutionPolicy Bypass -File "%REC%" -Action restore-latest -RestoreFiles -RestoreDatabase -ConfirmDatabaseRestore
goto done

:diag
if exist "%SCRIPT_DIR%\helpers\diagnostics.ps1" powershell -NoProfile -ExecutionPolicy Bypass -File "%SCRIPT_DIR%\helpers\diagnostics.ps1"
goto done

:done
echo.
if not "%SQ_NO_PAUSE%"=="1" pause
goto menu
