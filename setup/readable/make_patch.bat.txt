@echo off
setlocal EnableExtensions EnableDelayedExpansion
chcp 65001 >nul
title System_qat - Patch Builder (Developer)

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
set "PS_FILE=%SCRIPT_DIR%\helpers\make_patch.ps1"
set "PROJECT_DIR=%SCRIPT_DIR%\.."
for %%D in ("%PROJECT_DIR%") do set "PROJECT_DIR=%%~fD"

echo ============================================================================
echo   System_qat - Patch Builder (Developer)
echo ============================================================================
echo   Project : %PROJECT_DIR%
echo.

if not exist "%PS_FILE%" (
    echo [FAILED] Missing helpers\make_patch.ps1
    goto :end
)
if not exist "%PROJECT_DIR%\artisan" (
    echo [FAILED] artisan not found in %PROJECT_DIR%
    goto :end
)

:: Last released commit is remembered in .patch_base.txt
set "LAST_BASE="
if exist "%SCRIPT_DIR%\.patch_base.txt" set /p LAST_BASE=<"%SCRIPT_DIR%\.patch_base.txt"
if "%LAST_BASE%"=="" set "LAST_BASE=(none - will compare with HEAD)"

echo   [1] All changes since the last package   (default)
echo       base = %LAST_BASE%
echo   [2] Only uncommitted changes             (base = HEAD)
echo   [3] Enter a commit, tag or branch
echo.
set "CHOICE=1"
set /p "CHOICE=Choose [1/2/3] then Enter [1]: "
if "%CHOICE%"=="" set "CHOICE=1"

set "BASE="
if "%CHOICE%"=="1" set "BASE=%LAST_BASE%"
if "%CHOICE%"=="2" set "BASE=HEAD"
if "%CHOICE%"=="3" set /p "BASE=Enter git ref: "
if "%BASE%"=="(none - will compare with HEAD)" set "BASE=HEAD"
if "%BASE%"=="" set "BASE=HEAD"

echo.
echo [INFO] Building patch from base: %BASE%
echo.

powershell -NoProfile -ExecutionPolicy Bypass -File "%PS_FILE%" -ProjectDir "%PROJECT_DIR%" -Base "%BASE%"
set "RC=%errorlevel%"

echo.
if "%RC%"=="0" (
    echo [OK] Patch zip is ready in: %SCRIPT_DIR%\dist_updates
    echo      Send that zip file to the client.
) else if "%RC%"=="3" (
    echo [INFO] Nothing changed. No zip was created.
) else (
    echo [FAILED] Patch build failed with code %RC%. Read the messages above.
)

:end
echo.
if not "%SQ_NO_PAUSE%"=="1" pause
exit /b %RC%
