@echo off
schtasks /Create /F /SC MINUTE /MO 5 /TN "ISP Billing Invoice Automation" /TR "\"%~dp0run_invoice_automation.bat\""
if errorlevel 1 (
  echo Task Scheduler setup failed. Run this file as Administrator.
) else (
  echo Invoice automation will run every 5 minutes.
  echo PHP executable: C:\xampp\php\php.exe
  echo To remove the task: schtasks /Delete /TN "ISP Billing Invoice Automation" /F
)
pause
