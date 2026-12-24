@echo off
rem Production update: maintenance on -> pull -> packages -> front-end build
rem -> migrate -> caches -> restart php workers -> maintenance off.
rem Run from an elevated (administrator) command prompt.
rem Keep this file ASCII-only with CRLF line endings; cmd.exe misparses UTF-8 text.

if "%~1"=="--run" goto :run

rem Only one update at a time: the lock file stays open (and locked) while the block below runs.
rem The work runs from a temp copy because git pull may replace this file, which cmd.exe reads as it goes.
rem Keep everything inside the block: cmd.exe has already read it when the pull happens.
set "PENNA_ROOT=%~dp0.."
9>"%~dp0..\storage\framework\deploy.lock" (
    copy /y "%~f0" "%TEMP%\penna-update.bat" >nul && call "%TEMP%\penna-update.bat" --run && exit /b 0
    exit /b 1
)
echo.
echo Another update is already running. Nothing was changed.
exit /b 2

:run
cd /d "%PENNA_ROOT%" || exit /b 1
set "PATH=G:\php\php-8.4.27;G:\php;C:\Program Files\nodejs;%PATH%"

php artisan down --retry=30 || goto :error
git pull --ff-only || goto :up_error
call composer install --no-dev --optimize-autoloader --no-interaction || goto :up_error
call npm ci --no-audit --no-fund || goto :up_error
call npm run build || goto :up_error
php artisan migrate --force || goto :up_error
php artisan posts:prune-images || goto :up_error
php artisan optimize || goto :up_error
php artisan filament:optimize || goto :up_error
rem Restart-Service waits until each worker is running (nssm restart can report START_PENDING as a failure).
powershell -NoProfile -Command "Restart-Service penna-php-1, penna-php-2 -ErrorAction Stop" || goto :up_error
php artisan up || goto :error
echo.
echo Update finished.
exit /b 0

:up_error
php artisan up
:error
echo.
echo Update failed. Check the messages above.
exit /b 1
