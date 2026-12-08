@echo off
rem First-time setup of the backend on the AI PC. Safe to run again.
rem
rem Everything is in this folder:
rem   .env                       keys, passwords and settings
rem   database\database.sqlite   the database
rem   storage\                   logs, uploaded and drafted files, chat logs
rem Back up the whole folder; it is everything the system knows apart from ComSec.
setlocal
cd /d "%~dp0"

call :find_php || goto :end

for %%d in ("storage\app\private" "storage\app\public" "storage\framework\cache\data" "storage\framework\sessions" "storage\framework\views" "storage\logs") do (
    if not exist "%%~d" mkdir "%%~d" || goto :failed
)
if not exist ".env" (
    copy .env.example .env >nul || goto :failed
    echo Created .env from .env.example: fill in the keys and passwords ^(see README.md^).
)
findstr /r /c:"^APP_KEY=base64:" ".env" >nul || ("%PHP%" artisan key:generate --force || goto :failed)
if not exist "database\database.sqlite" type nul > "database\database.sqlite"
"%PHP%" artisan migrate --force || goto :failed

echo.
echo Backend is set up in %~dp0
echo Check .env has the Claude API key, the Gmail App Password and the ComSec database password.
echo Then start the backend with start-backend.cmd
goto :end

:find_php
set "PHP="
for /f "delims=" %%p in ('where php 2^>nul') do if not defined PHP set "PHP=%%p"
if not defined PHP if exist "C:\php\php.exe" set "PHP=C:\php\php.exe"
if not defined PHP (
    echo PHP was not found. Install PHP 8.3 or newer in C:\php, then run this again.
    exit /b 1
)
"%PHP%" -v >nul 2>nul || (
    echo "%PHP%" did not start. If Windows reported VCRUNTIME140.dll missing, install the
    echo Microsoft Visual C++ Redistributable x64 ^(2015-2022^) from Microsoft, then run this again.
    exit /b 1
)
echo Using PHP: %PHP%
exit /b 0

:failed
echo.
echo Setup stopped with an error ^(see above^).

:end
pause
