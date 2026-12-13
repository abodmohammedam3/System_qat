@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - GitHub Update

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "HELPERS_DIR=%SCRIPT_DIR%\helpers"
set "PROJECT_DIR="

echo ============================================================================
echo   System_qat - GitHub Update
echo ============================================================================

if not exist "%HELPERS_DIR%\github_update.ps1" (
    echo [FAILED] Missing helpers\github_update.ps1
    goto :end
)
if not exist "%SCRIPT_DIR%\update_config.ini" (
    echo [FAILED] Missing update_config.ini
    goto :end
)

:: --- Detect the project folder (this setup folder or its parent) -----------
for %%P in ("%SCRIPT_DIR%" "%SCRIPT_DIR%\..") do (
    if exist "%%~fP\artisan" if exist "%%~fP\composer.json" set "PROJECT_DIR=%%~fP"
)
if "%PROJECT_DIR%"=="" (
    for /f "delims=" %%R in ('powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\patch_helper.ps1" -Action detect-project 2^>nul') do set "PROJECT_DIR=%%R"
)
if "%PROJECT_DIR%"=="" (
    echo [INFO] Could not find the System_qat folder automatically.
    set /p "PROJECT_DIR=Drag and drop the System_qat folder here, then press Enter: "
    set "PROJECT_DIR=!PROJECT_DIR:"=!"
)
if not exist "%PROJECT_DIR%\artisan" (
    echo [FAILED] artisan not found in: %PROJECT_DIR%
    goto :end
)
echo   Project : %PROJECT_DIR%

:: --- Show the configured branch -------------------------------------------
set "BRANCH="
for /f "usebackq tokens=1,2 delims==" %%A in ("%SCRIPT_DIR%\update_config.ini") do (
    if /i "%%A"=="Branch" set "BRANCH=%%B"
)
if "%BRANCH%"=="" set "BRANCH=update"
echo   Branch  : %BRANCH%
echo.

powershell -NoProfile -ExecutionPolicy Bypass -File "%HELPERS_DIR%\github_update.ps1" -ProjectDir "%PROJECT_DIR%"
set "RC=%errorlevel%"

echo.
if "%RC%"=="0" (
    echo [OK] Update finished. Start the system from the desktop shortcut.
) else (
    echo [FAILED] Update stopped with code %RC%.
    echo          Log: %PROJECT_DIR%\storage\logs\github_update.log
)

:end
echo.
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b %RC%
