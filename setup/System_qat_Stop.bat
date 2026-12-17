@echo off
setlocal EnableExtensions
chcp 65001 >nul
title System_qat - Stop

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
if not exist "%SCRIPT_DIR%\helpers\launcher.ps1" (
    echo [FAILED] Missing helpers\launcher.ps1
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

powershell -NoProfile -ExecutionPolicy Bypass -File "%SCRIPT_DIR%\helpers\launcher.ps1" -Action stop
set "RC=%errorlevel%"
echo.
if "%RC%"=="0" (
    echo [OK] System_qat local server stopped. The shared MySQL service was left running.
) else (
    echo [FAILED] Stop finished with code %RC%.
)
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b %RC%
