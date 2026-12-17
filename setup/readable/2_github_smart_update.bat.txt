@echo off
setlocal EnableExtensions
chcp 65001 >nul
title System_qat - GitHub Update (Unified Engine)

echo ============================================================================
echo   System_qat - GitHub Update (unified engine, no Git required)
echo ============================================================================
echo   This tool now uses the same unified update engine as 4_update_from_github.bat.
echo.

call "%~dp04_update_from_github.bat"
exit /b %errorlevel%
