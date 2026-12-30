@echo off
rem Prepares and runs the program behind "Link by QR code" in WhatsApp, Connections. Keep the window open.
cd /d "%~dp0whatsapp-bridge"
if not exist node_modules call npm ci --omit=dev --no-audit --no-fund || goto failed
call npm run setup --silent || goto failed
call npm start --silent
exit /b %errorlevel%
:failed
echo The WhatsApp link service could not be prepared. Read the message above.
pause
exit /b 1
