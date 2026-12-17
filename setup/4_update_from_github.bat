@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - GitHub Update

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "ENGINE=%SCRIPT_DIR%\helpers\update_engine.ps1"

echo ============================================================================
echo   System_qat - Unified Update Engine (GitHub)
echo ============================================================================

if not exist "%ENGINE%" (
    echo [FAILED] Missing helpers\update_engine.ps1
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

set PROJ_ARGS=
if defined SQ_PROJECT_DIR set PROJ_ARGS=-ProjectDir "%SQ_PROJECT_DIR%"
powershell -NoProfile -ExecutionPolicy Bypass -File "%ENGINE%" -Action apply-github %PROJ_ARGS%
set "RC=%errorlevel%"

echo.
if "%RC%"=="0" (
    echo [OK] GitHub update completed and verified.
) else (
    echo [FAILED] GitHub update stopped with code %RC%. Read the messages above.
)
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b %RC%
