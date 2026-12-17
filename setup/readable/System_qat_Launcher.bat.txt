@echo off
setlocal EnableExtensions
title System_qat

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "LAUNCHER=%SCRIPT_DIR%\helpers\launcher.ps1"

if not exist "%LAUNCHER%" (
    if not "%SQ_NO_UI%"=="1" powershell -NoProfile -Command "Add-Type -AssemblyName PresentationFramework; [System.Windows.MessageBox]::Show('System_qat helper files are missing. Reinstall the system or restore setup\helpers.','System_qat') | Out-Null"
    exit /b 1
)

if /i "%~1"=="stop" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%LAUNCHER%" -Action stop
    exit /b %errorlevel%
)
if /i "%~1"=="status" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%LAUNCHER%" -Action status
    exit /b %errorlevel%
)
if /i "%~1"=="restart" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%LAUNCHER%" -Action restart %2 %3 %4
    exit /b %errorlevel%
)

powershell -NoProfile -ExecutionPolicy Bypass -File "%LAUNCHER%" -Action start %1 %2 %3 %4
exit /b %errorlevel%
