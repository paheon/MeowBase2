# Task 1 Report: Driver type resolution + CLI runner API

**Date:** 2026-08-17  
**Status:** Complete  
**Task brief:** `.superpowers/sdd/task-1-cli-type-brief.md`

---

## Summary

Implemented centralized queue driver type resolution via `QueueFactory::resolveDriverType()` (ErrorCtrl, `apcu`→`shm` alias) and extended `QueueCliRunner` with `resolveCliDriver()`, optional config fallback (`$allowConfigDriverDefault`), `--type`/`--broker` getopt parsing, supervisor `--type=` propagation to child workers, and socket broker mode ported from `bin/SocketQueue.php`.

---

## TDD steps

### Step 1 — Failing tests

Created `tests/QueueCliTypeTest.php` with:

- `testResolveDriverTypeAcceptsKnownDrivers` / `testResolveDriverTypeRejectsUnknown` (exact plan code)
- `testResolveCliDriverForcedWins`, `testResolveCliDriverTypeFromOptions`, `testResolveCliDriverConfigWhenAllowed`, `testResolveCliDriverThrowsWhenMissing`

### Step 2 — Confirm FAIL

```
php vendor/phpunit/phpunit/phpunit tests/QueueCliTypeTest.php
→ 4 errors, 2 failures (methods undefined)
```

### Step 3 — `QueueFactory`

- Added `use ErrorCtrl`
- Added `resolveDriverType(string $type): string` per plan (InvalidArgumentException via ErrorCtrl)
- Wired `createTransport()` to call `resolveDriverType()` before match; removed raw `default => throw`

### Step 4 — `QueueCliRunner`

- Added `use ErrorCtrl`
- Added `resolveCliDriver(?string $forcedDriver, array $options, array $queueConfig, bool $allowConfigDriverDefault = false): string`
- Extended `run()` with 6th param `$allowConfigDriverDefault = false`
- Empty/`''` `$forcedDriver` → resolve from `--type` or config (when allowed)
- getopt now includes `'type::', 'broker'`
- Supervisor worker args include `'--type=' . $queueConfig['driver']`
- Added `runBroker()` — logic from `bin/SocketQueue.php` (broker only when `--broker` and driver is socket; rejects broker with non-socket driver)

### Step 5 — Verify PASS

```
php vendor/phpunit/phpunit/phpunit tests/QueueCliTypeTest.php
→ OK (6 tests, 9 assertions)

php vendor/phpunit/phpunit/phpunit tests/QueueTest.php
→ OK (24 tests, 77 assertions)

php vendor/phpunit/phpunit/phpunit tests/QueueFactoryTransportTest.php
→ OK (8 tests, 10 assertions, 3 skipped)
```

### Step 6 — Commit

Skipped (per governance).

---

## Files changed

| File | Change |
|------|--------|
| `meowbase/Queue/QueueFactory.php` | ErrorCtrl, `resolveDriverType`, `createTransport` uses it |
| `meowbase/Queue/QueueCliRunner.php` | ErrorCtrl, `resolveCliDriver`, broker mode, `--type` propagation |
| `tests/QueueCliTypeTest.php` | New — 6 tests |

---

## Self-review

| Check | Result |
|-------|--------|
| `apcu` alias maps to `DRIVER_SHM` | Pass |
| Unknown types throw `InvalidArgumentException` | Pass |
| Forced driver > `--type` > config (when allowed) | Pass |
| Missing type throws when `allowConfigDriverDefault=false` | Pass |
| Supervisor passes `--type=` to children | Pass |
| Broker loop ported; `SocketQueue.php` untouched | Pass |
| Exception types preserved for existing tests | Pass |
| No git commit | Pass |
| Scope limited to Task 1 files | Pass |

**Notes:**

- `QueueTest.php` ProcessPool assertions did not need updates (they test ProcessPool directly, not QueueCliRunner supervisor args).
- Task 2 will add `bin/queue.php` / `bin/smtpQueue.php` and pass `$allowConfigDriverDefault=true` from smtpQueue.

---

## Commits

None.

---

## Concerns

None blocking. Broker mode is integrated but not covered by unit tests in this task (requires live socket broker); existing `SocketQueueBrokerPersistenceTest` / transport tests remain the safety net.
