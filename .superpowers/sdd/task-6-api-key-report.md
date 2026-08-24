# Task 6 Report: QueueFactory + Config defaults for apiKey

## Status: DONE

## Summary

Wired `QueueFactory::createTransport` to apply `driverList[driver]['apiKey']` for all non-memory drivers via `setApiKey()` when the transport supports it. Added `'apiKey' => ''` defaults to each shared driver entry in `meowbase-data/config/Queue/000-Queue.php`.

## TDD Evidence

### RED (Step 2)

Command:

```
vendor/bin/phpunit tests/QueueFactoryTransportTest.php --filter testFactoryAppliesFileApiKey
```

Result: **FAIL** (expected — apiKey not applied)

```
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'from-config'
+''
```

### GREEN (Step 4)

Command:

```
vendor/bin/phpunit tests/QueueFactoryTransportTest.php
```

Result: **PASS**

```
OK, but some tests were skipped!
Tests: 9, Assertions: 11, Skipped: 3.
Time: 00:00.111, Memory: 10.00 MB
PHP 8.2.29 / PHPUnit 11.5.56
```

## Files Changed

| File | Action |
|------|--------|
| `meowbase/Queue/QueueFactory.php` | Modified |
| `meowbase-data/config/Queue/000-Queue.php` | Modified |
| `tests/QueueFactoryTransportTest.php` | Modified |

## Implementation Notes

- **Factory:** After `match` construction, for `$driver !== DRIVER_MEMORY`, read `(string)($driverList[$driver]['apiKey'] ?? '')` and call `setApiKey()` when `method_exists`.
- **Order:** create → setApiKey → init (encryption is per write/read; safe after construction).
- **Config:** `'apiKey' => ''` added to file, shm, memcached, redis, socket drivers; memory driver unchanged (no apiKey).
- **Guard:** `method_exists($transport, 'setApiKey')` keeps factory tolerant if a future driver omits the trait.

## Test Coverage

| Test | Behavior verified |
|------|-------------------|
| `testFactoryAppliesFileApiKey` | File transport receives `apiKey` from `driverList` config |
| Existing factory transport tests | unchanged; 3 skipped (env-dependent) |

## Self-Review

### Strengths

- Minimal diff; reuses existing `QueueTransportApiKey` on shared transports.
- Empty default preserves backward-compatible no-encryption behavior.
- TDD RED/GREEN captured.

### Concerns (minor)

- Only File driver covered in new test; other shared drivers rely on same factory path + trait from Tasks 3–5.
- Config `apiKey` is plaintext in PHP config — expected; secret management is deployer responsibility.

### Out of scope (Task 7)

- User-guide / docs updates for apiKey configuration.

## Commits

None — per governance (do not commit).

## Commands for Verification

```bash
vendor/bin/phpunit tests/QueueFactoryTransportTest.php
```
