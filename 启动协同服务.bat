@echo off
setlocal
set "PSEXE=%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe"
if not exist "%PSEXE%" (echo PowerShell not found & pause & exit /b 1)
cd /d "%~dp0"
"%PSEXE%" -NoProfile -ExecutionPolicy Bypass -File "start-collab.ps1"
if errorlevel 1 pause