@echo off
rem Installs Python and PyMuPDF on the AI PC, for rebuilding PDF forms in Word (D-037).
rem Run once (double-click). If it installs Python, close this window and run it again.
setlocal
where py >nul 2>nul
if errorlevel 1 (
    echo Installing Python from python.org with winget...
    winget install --id Python.Python.3.12 -e --silent --accept-package-agreements --accept-source-agreements
    echo.
    echo Python is installed. Close this window and run install-pdf-tools.cmd again to finish.
    pause
    exit /b 0
)
echo Installing PyMuPDF...
py -3 -m pip install --upgrade pymupdf
py -3 -c "import pymupdf; print('PyMuPDF', pymupdf.VersionBind, 'is ready.')"
if errorlevel 1 (
    echo PyMuPDF could not be loaded; see the messages above.
) else (
    echo Done. Restart start-backend.cmd so the assistant can use it.
)
pause
