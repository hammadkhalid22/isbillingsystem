@echo off
setlocal
rem The dot avoids ending the quoted PowerShell argument with a backslash.
set "APP_ROOT=%~dp0."
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0wa-bridge\setup-windows.ps1" -AppRoot "%APP_ROOT%"
if errorlevel 1 (
  echo.
  echo WhatsApp bridge setup did not complete. Read the message above.
  pause
)
endlocal
