@echo off
REM Double-clickable wrapper for build.ps1.
REM
REM A .ps1 opens in an editor when double-clicked, so this runs it instead.
REM -ExecutionPolicy Bypass, because an unsigned or downloaded script is otherwise refused,
REM and the pause at the end so the window does not vanish with the result still in it.
REM
REM Arguments pass straight through, so `build.cmd -Target deb` works. From a terminal that
REM is already open, call build.ps1 directly and skip the pause.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0build.ps1" %*
echo.
pause
