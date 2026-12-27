@echo off
REM Ek dafa double-click karein: Windows har minute reminders check karega
REM (chahe browser band ho - bas Laragon / MySQL chal raha ho).
cd /d "%~dp0"
schtasks /Create /F /SC MINUTE /MO 1 /TN "ISP Billing Reminders" /TR "\"%~dp0run_reminders.bat\""
if errorlevel 1 (
  echo.
  echo Task nahi bana. Is file par right-click karke "Run as administrator" karein.
) else (
  echo.
  echo Ho gaya! Har minute WhatsApp reminders khud check honge (expiry time par exact).
  echo Band karna ho to:  schtasks /Delete /TN "ISP Billing Reminders" /F
)
pause
