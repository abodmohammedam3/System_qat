@echo off
setlocal EnableExtensions
chcp 65001 >nul
title System_qat - Diagnostics Report

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"

echo ============================================================================
echo   System_qat - Create Diagnostics Report
echo ============================================================================
echo   Secrets are redacted automatically. Send the generated file to support.
echo.

if not exist "%SCRIPT_DIR%\helpers\diagnostics.ps1" (
    echo [FAILED] Missing helpers\diagnostics.ps1
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

powershell -NoProfile -ExecutionPolicy Bypass -File "%SCRIPT_DIR%\helpers\diagnostics.ps1"
set "RC=%errorlevel%"
echo.
if "%RC%"=="0" (
    echo [OK] Diagnostics report created under storage\diagnostics
) else (
    echo [FAILED] Could not create the diagnostics report.
)
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b %RC%
