@echo off
REM Double-clickable wrapper for website.ps1, which builds and uploads the three websites.
REM
REM A .ps1 opens in an editor when double-clicked, so this runs it instead.
REM -ExecutionPolicy Bypass, because an unsigned or downloaded script is otherwise refused,
REM and the pause at the end so the window does not vanish with the result still in it.
REM
REM Arguments pass straight through, so `website.cmd -Website presets -Action status` works.
REM From a terminal that is already open, call website.ps1 directly and skip the pause.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0website.ps1" %*
echo.
pause
