#!/usr/bin/env bash
set -euo pipefail

# Project root is the parent of this script's directory (bin/).
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR/.."

if [[ ! -f "vendor/bin/phpunit" ]]; then
    echo "[ERROR] PHPUnit not found at vendor/bin/phpunit"
    echo "Please run composer install first."
    exit 1
fi

echo "Running ProfilerTest, ProfilerFileTest and ConfigTest..."
set +e
php "vendor/bin/phpunit" --configuration "phpunit.xml" --filter "ProfilerTest|ProfilerFileTest|ConfigTest"
TEST_EXIT_CODE=$?
set -e

if [[ "$TEST_EXIT_CODE" -ne 0 ]]; then
    echo
    echo "[FAIL] One or more tests failed. Exit code: $TEST_EXIT_CODE"
    exit "$TEST_EXIT_CODE"
fi

echo
echo "[PASS] All selected tests passed."
exit 0
