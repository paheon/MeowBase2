#!/usr/bin/env bash
set -euo pipefail

# Resolve the project root from this script's location, not from the caller cwd.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
cd "$ROOT"

if [[ ! -f "$ROOT/phpunit.xml" ]]; then
    echo "[ERROR] phpunit.xml not found at $ROOT/phpunit.xml"
    exit 1
fi
if [[ ! -d "$ROOT/meow-data" ]]; then
    echo "[ERROR] meow-data not found at $ROOT/meow-data"
    exit 1
fi
if ! command -v php >/dev/null 2>&1; then
    echo "[ERROR] php was not found on PATH"
    exit 1
fi
if [[ ! -f "$ROOT/vendor/bin/phpunit" ]]; then
    echo "[ERROR] PHPUnit not found at $ROOT/vendor/bin/phpunit"
    echo "Please run composer install first."
    exit 1
fi

echo "Project root: $ROOT"
echo "Running ProfilerTest, ProfilerFileTest and ConfigTest..."
set +e
php "$ROOT/vendor/bin/phpunit" --configuration "$ROOT/phpunit.xml" --filter "ProfilerTest|ProfilerFileTest|ConfigTest" "$@"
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
