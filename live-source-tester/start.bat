@echo off
chcp 65001 >nul
title Live Source Quality Tester
cd /d "%~dp0"
where py >nul 2>nul
if %errorlevel%==0 (
    py -3 live_source_tester.py %*
) else (
    python live_source_tester.py %*
)
if %errorlevel% neq 0 (
    echo.
    echo Failed to start. Please install Python 3.8+ from https://www.python.org/downloads/
    echo Remember to tick "Add Python to PATH" during installation.
    pause
)
