@echo off
setlocal EnableExtensions

REM Resolve the project root from this script's location, not from the caller cwd.
set "ROOT=%~dp0.."
for %%I in ("%ROOT%") do set "ROOT=%%~fI"

if not exist "%ROOT%\phpunit.xml" (
    echo [ERROR] phpunit.xml not found at "%ROOT%\phpunit.xml"
    exit /b 1
)
if not exist "%ROOT%\meow-data\" (
    echo [ERROR] meow-data not found at "%ROOT%\meow-data"
    exit /b 1
)

cd /d "%ROOT%"
if errorlevel 1 (
    echo [ERROR] Cannot change to project root: "%ROOT%"
    exit /b 1
)

where php >nul 2>&1
if errorlevel 1 (
    echo [ERROR] php was not found on PATH
    exit /b 1
)

set "PHPUNIT="
if exist "%ROOT%\vendor\bin\phpunit" set "PHPUNIT=%ROOT%\vendor\bin\phpunit"
if not defined PHPUNIT if exist "%ROOT%\vendor\bin\phpunit.bat" set "PHPUNIT=%ROOT%\vendor\bin\phpunit.bat"
if not defined PHPUNIT (
    echo [ERROR] PHPUnit not found under "%ROOT%\vendor\bin"
    echo Please run composer install first.
    exit /b 1
)

echo Project root: %ROOT%
echo Running ProfilerTest, ProfilerFileTest and ConfigTest...
if /I "%PHPUNIT:~-4%"==".bat" (
    call "%PHPUNIT%" --configuration "%ROOT%\phpunit.xml" --filter "ProfilerTest|ProfilerFileTest|ConfigTest" %*
) else (
    php "%PHPUNIT%" --configuration "%ROOT%\phpunit.xml" --filter "ProfilerTest|ProfilerFileTest|ConfigTest" %*
)
set TEST_EXIT_CODE=%ERRORLEVEL%

if not "%TEST_EXIT_CODE%"=="0" (
    echo.
    echo [FAIL] One or more tests failed. Exit code: %TEST_EXIT_CODE%
    exit /b %TEST_EXIT_CODE%
)

echo.
echo [PASS] All selected tests passed.
exit /b 0
