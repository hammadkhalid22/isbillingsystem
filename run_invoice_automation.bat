@echo off
cd /d "%~dp0"
"C:\xampp\php\php.exe" automation_runner.php >> invoice_automation.log 2>&1
