@echo off
REM Laragon ka PHP dhoond kar reminders chalata hai. Task Scheduler isay har minute chalayega.
cd /d "%~dp0"
set PHPEXE=
for /d %%D in (C:\laragon\bin\php\php-*) do set PHPEXE=%%D\php.exe
if "%PHPEXE%"=="" set PHPEXE=php
"%PHPEXE%" cron.php >> reminders.log 2>&1
