@echo off
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0Pasang-ADMS.ps1"
if errorlevel 1 pause
