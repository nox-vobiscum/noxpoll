@echo off
setlocal
pushd "%~dp0.." || (
    echo FAILED: Could not change to the repository root.
    exit /b 1
)

where php >nul 2>nul || (
    echo FAILED: PHP is required for checks 1, 2, 3, 5, 6 and 7 but was not found on PATH.
    popd
    exit /b 1
)
where node >nul 2>nul || (
    echo FAILED: Node.js is required for check 4 but was not found on PATH.
    popd
    exit /b 1
)
where py >nul 2>nul || (
    echo FAILED: Python Launcher is required for checks 6 and 7 but was not found on PATH.
    popd
    exit /b 1
)

set "CHECK=php -l public/index.php"
call %CHECK%
if errorlevel 1 goto failed

set "CHECK=php -l src/info.php"
call %CHECK%
if errorlevel 1 goto failed

set "CHECK=php -l src/store.php"
call %CHECK%
if errorlevel 1 goto failed

set "CHECK=php -l public/router.php"
call %CHECK%
if errorlevel 1 goto failed

set "CHECK=node --check public/assets/app.js"
call %CHECK%
if errorlevel 1 goto failed

set "CHECK=php tests/store.php"
call %CHECK%
if errorlevel 1 goto failed

set "CHECK=py -3 tests/test_parallel_writes.py"
call %CHECK%
if errorlevel 1 goto failed

set "CHECK=py -3 tests/smoke.py"
call %CHECK%
if errorlevel 1 goto failed

echo ALL TESTS PASSED
popd
exit /b 0

:failed
set "RESULT=%ERRORLEVEL%"
echo FAILED: %CHECK% (exit code %RESULT%)
popd
exit /b %RESULT%
