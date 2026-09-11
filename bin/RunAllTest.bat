@echo off
setlocal

REM Project root is the parent of this script's directory (bin\).
cd /d "%~dp0.."

if not exist "vendor\bin\phpunit" (
    echo [ERROR] PHPUnit not found at vendor\bin\phpunit
    echo Please run composer install first.
    exit /b 1
)

echo Running ProfilerTest, ProfilerFileTest and ConfigTest...
php "vendor\bin\phpunit" --configuration "phpunit.xml" --filter "ProfilerTest|ProfilerFileTest|ConfigTest"
set TEST_EXIT_CODE=%ERRORLEVEL%

if not "%TEST_EXIT_CODE%"=="0" (
    echo.
    echo [FAIL] One or more tests failed. Exit code: %TEST_EXIT_CODE%
    exit /b %TEST_EXIT_CODE%
)

echo.
echo [PASS] All selected tests passed.
exit /b 0
