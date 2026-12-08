@echo off
rem MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
rem A double click installs, updates or removes MuDeskClient's WebSocket service (easy-install.ps1, as administrator).
setlocal
set "MUDESK_EASY=%~dp0easy-install.ps1"
"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -Command "Start-Process -FilePath (Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe') -Verb RunAs -ArgumentList ('-NoProfile -ExecutionPolicy Bypass -File \"{0}\"' -f $env:MUDESK_EASY)"
if errorlevel 1 pause
