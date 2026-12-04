@echo off
title Vehicle Maintenance Tracking System - Mailpit Email Server
echo ====================================================================
echo Starting Mailpit Local Email Testing Server...
echo   SMTP Server: 127.0.0.1:1025
echo   Web Inbox:   http://localhost:8025
echo ====================================================================

where mailpit >nul 2>nul
if %errorlevel% equ 0 (
    echo Found local Mailpit binary. Starting Mailpit...
    mailpit --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025
    goto :eof
)

if exist "%~dp0bin\mailpit.exe" (
    echo Found bundled bin\mailpit.exe. Starting Mailpit...
    "%~dp0bin\mailpit.exe" --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025
    goto :eof
)

where docker >nul 2>nul
if %errorlevel% equ 0 (
    echo Starting Mailpit via Docker Compose...
    docker compose -f "%~dp0docker-compose.mailpit.yml" up -d
    if %errorlevel% equ 0 (
        echo.
        echo Mailpit is running! Open http://localhost:8025 in your browser.
    ) else (
        echo.
        echo Docker failed to start Mailpit. Make sure Docker Desktop is running,
        echo or install Mailpit locally: winget install Axllent.Mailpit
    )
    pause
    goto :eof
)

echo Mailpit is not installed yet. Install it using either:
echo   1) winget install Axllent.Mailpit
echo   2) Docker: docker compose -f docker-compose.mailpit.yml up -d
pause
