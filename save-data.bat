@echo off
REM Saves every record, account and uploaded file into database\snapshot so that
REM the next git pull + setup-laptop.bat on another laptop gets exactly the same data.
REM Run this BEFORE you commit and push.

cd /d "%~dp0back-end"
set PHP=php
if exist "C:\xampp\php\php.exe" set PHP=C:\xampp\php\php.exe

"%PHP%" artisan etpb:data-export
if errorlevel 1 (
  echo.
  echo Saving data failed. Is MySQL running?
  pause
  exit /b 1
)

cd /d "%~dp0"
git add database/snapshot
echo.
echo Data saved and staged. Now commit and push, for example:
echo   git commit -m "Update data snapshot"
echo   git push
pause
