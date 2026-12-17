@echo off
setlocal EnableExtensions
title System_qat - Restart

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
if not exist "%SCRIPT_DIR%\helpers\launcher.ps1" (
    echo [FAILED] Missing helpers\launcher.ps1
    if not "%SQ_NO_PAUSE%"=="1" pause
    exit /b 1
)

powershell -NoProfile -ExecutionPolicy Bypass -File "%SCRIPT_DIR%\helpers\launcher.ps1" -Action restart
exit /b %errorlevel%
