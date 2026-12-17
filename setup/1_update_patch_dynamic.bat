@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Local Update Package

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "ENGINE=%SCRIPT_DIR%\helpers\update_engine.ps1"

echo ============================================================================
echo   System_qat - Unified Update Engine (local ZIP package)
echo ============================================================================
echo   Package : %SCRIPT_DIR%
echo.

if not exist "%ENGINE%" (
    echo [FAILED] Missing helpers\update_engine.ps1 inside the package.
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)
if not exist "%SCRIPT_DIR%\update_manifest.json" (
    echo [FAILED] update_manifest.json is missing in this package.
    echo          Rebuild the update package on the developer machine with setup\make_patch.bat
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

set PROJ_ARGS=
if defined SQ_PROJECT_DIR set PROJ_ARGS=-ProjectDir "%SQ_PROJECT_DIR%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%ENGINE%" -Action apply-package -PackageDir "%SCRIPT_DIR%" %PROJ_ARGS%
set "RC=%errorlevel%"

echo.
if "%RC%"=="0" (
    echo [OK] Update package applied and verified.
) else (
    echo [FAILED] Update stopped with code %RC%. Nothing unsafe was left behind; read the messages above.
)
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b %RC%
