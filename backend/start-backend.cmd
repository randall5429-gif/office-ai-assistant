@echo off
rem Starts the backend on http://127.0.0.1:8000 (this PC only; D-018) and, in more windows,
rem the scheduler (company scans, reminders), the two queue workers (assistant replies, forms)
rem and the WhatsApp tunnel. Keep the windows open; close them to stop.
rem Everything (.env, the database, files) is in this folder; run setup-ai-pc.cmd once first.
setlocal
cd /d "%~dp0"
if not exist ".env" (
    echo This folder has no .env yet. Run setup-ai-pc.cmd first.
    pause
    exit /b 1
)
set "PHP="
for /f "delims=" %%p in ('where php 2^>nul') do if not defined PHP set "PHP=%%p"
if not defined PHP if exist "C:\php\php.exe" set "PHP=C:\php\php.exe"
if not defined PHP (
    echo PHP was not found. Run setup-ai-pc.cmd first.
    pause
    exit /b 1
)
rem Apply database updates from a new version (safe to run every time).
"%PHP%" artisan migrate --force
if errorlevel 1 (
    echo Database update failed; see the message above.
    pause
    exit /b 1
)
rem A company scan if one was missed while the PC was off (no-op if not due).
"%PHP%" artisan comsec:scan --if-due --reason=start
"%PHP%" artisan comsec:sync-listing --if-stale --reason=catch-up
rem The scheduler: company scans (9 am, 12 pm, 5 pm), reminders every 15 minutes.
start "Office AI - scheduler" "%PHP%" artisan schedule:work
start "Office AI - assistant queue" "%PHP%" artisan queue:work --timeout=1800 --tries=1
rem Forms filled in for many companies (fill_form) on their own queue, so chat replies do not wait.
start "Office AI - forms queue" "%PHP%" artisan queue:work --queue=forms --timeout=3600 --tries=1
rem The WhatsApp tunnel (D-031): ngrok to the fixed address in WHATSAPP_PUBLIC_URL (.env), if both are set up.
set "PUBLIC_URL="
for /f "usebackq tokens=1,* delims==" %%a in (`findstr /b /c:"WHATSAPP_PUBLIC_URL=" ".env" 2^>nul`) do set "PUBLIC_URL=%%~b"
set "NGROK="
for /f "delims=" %%n in ('where ngrok 2^>nul') do if not defined NGROK set "NGROK=%%n"
if not defined NGROK if exist "C:\ngrok\ngrok.exe" set "NGROK=C:\ngrok\ngrok.exe"
if defined PUBLIC_URL if defined NGROK (
    start "Office AI - WhatsApp tunnel" "%NGROK%" http --url=%PUBLIC_URL% 8000
) else if defined PUBLIC_URL (
    echo WHATSAPP_PUBLIC_URL is set but ngrok was not found ^(put ngrok.exe in C:\ngrok^): WhatsApp messages cannot arrive.
)
echo Backend starting on http://127.0.0.1:8000  (dashboard: http://127.0.0.1:8000/dashboard, chat: /chat)
echo Keep this window open; close it to stop.
"%PHP%" artisan serve --host=127.0.0.1 --port=8000
pause
