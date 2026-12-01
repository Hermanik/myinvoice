@echo off
REM ============================================================================
REM  cron-timeline-reminders.cmd - e-mail reminders of the obligations timeline
REM  Frequency: daily at 07:00
REM
REM  Sends each subscribed user at most one digest a day per supplier. Preview
REM  without sending: --dry-run [--date=YYYY-MM-DD] (see manual chapter
REM  "Harmonogram").
REM
REM  Task Scheduler:
REM    schtasks /create /tn "MyInvoice TimelineReminders" ^
REM      /tr "%~f0" /sc daily /st 07:00 /ru SYSTEM
REM ============================================================================
setlocal
set "SCRIPT_DIR=%~dp0"
set "PROJECT_ROOT=%SCRIPT_DIR%.."
if defined MYINVOICE_DATA_DIR (set "LOG_DIR=%MYINVOICE_DATA_DIR%\log\cron") else (set "LOG_DIR=%PROJECT_ROOT%\log\cron")
if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"
for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd"') do set "TODAY=%%i"
php "%PROJECT_ROOT%\api\bin\cron-timeline-reminders.php" %* >> "%LOG_DIR%\timeline-reminders-%TODAY%.log" 2>&1
exit /b %ERRORLEVEL%
