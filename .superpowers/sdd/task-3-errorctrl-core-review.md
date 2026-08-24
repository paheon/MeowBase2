# Task 3 Review: ErrorCtrl migration — core Queue classes

**Date:** 2026-08-17  
**Reviewer:** SDD review (read-only)  
**Brief:** `.superpowers/sdd/task-3-errorctrl-core-brief.md`  
**Report:** `.superpowers/sdd/task-3-errorctrl-core-report.md`

---

## Verdict

| Dimension | Result |
|-----------|--------|
| **Spec** | ✅ |
| **Quality** | **Approved** |

---

## Verification Summary

Independent checks performed against the brief and report claims. PHPUnit was **not re-run** in this read-only review; test pass/fail is taken from the task report and corroborated by static analysis of exception types and existing test expectations.

### Core classes — no raw `throw new`

| File | `throw new` remaining | ErrorCtrl | Notes |
|------|----------------------|-----------|-------|
| `QueueDispatcher.php` | None | ✅ trait + ctor config | 1 site: `ensureReady()` |
| `QueueWorker.php` | None | ✅ trait + ctor config | 4 sites: `registerHandler`, `dispatchToHandler` ×3 |
| `QueueFactory.php` | None | ✅ trait + static helper | `createProcessPool()` missing-SysLog; `resolveDriverType()` (Task 1, same pattern) |
| `QueueReceiver.php` | None | N/A (no throws) | Correctly skipped |
| `QueueProcessPool.php` | None | N/A (no throws) | Deprecated wrapper; correctly skipped |

### ErrorCtrl pattern compliance

All migrated throw paths follow the brief pattern:

1. `use ErrorCtrl` on the class (or `new self()` helper for static methods)
2. `$this->exceptionClass = …::class` and `$this->useException = true` before throw
3. `$this->lastError = '…'` then `$this->throwException($this->lastError, $code)`

**QueueDispatcher** — `RuntimeException`, code `1`, message `'Transport not detected'` (unchanged from prior `throw new RuntimeException(...)`).

**QueueWorker** — `InvalidArgumentException`, codes `1`–`4`, messages byte-identical to pre-migration throws:

- `'Handler type cannot be empty'`
- `"No handler registered for type \"{$type}\" and no container for service fallback"`
- `"No handler for type \"{$type}\" and service \"{$serviceId}\" is not in the container"`
- `"Service \"{$serviceId}\" must implement " . QueueEnvelopeHandlerInterface::class`

**QueueFactory::createProcessPool()** — `InvalidArgumentException`, code `2`, message `'SysLog is required to create ProcessPool'` (unchanged).

Static helper pattern in `QueueFactory::resolveDriverType()` and `createProcessPool()` matches Task 1 / `QueueEnvelope` bootstrap style.

### Exception types preserved

| Path | Before | After | Match |
|------|--------|-------|-------|
| Transport not detected | `RuntimeException` | `RuntimeException` via ErrorCtrl | ✅ |
| Worker handler errors | `InvalidArgumentException` | `InvalidArgumentException` via ErrorCtrl | ✅ |
| ProcessPool missing SysLog | `InvalidArgumentException` | `InvalidArgumentException` via ErrorCtrl | ✅ |

Git diff confirms only the throw mechanism changed; exception class and message strings are equivalent. Error codes were absent on the old `RuntimeException` path and are now `1` — no test asserts exception codes on these paths.

### `processEnvelope` handler behavior unchanged

`QueueWorker::processEnvelope()` still wraps `dispatchToHandler()` in `catch (Throwable $e)`:

- `InvalidArgumentException` → `transport->fail()` (e.g. `testMissingHandlerProducesNoResponse`)
- Other throwables → nack/retry then fail per stamp policy (e.g. `testRetryThenFail`)

Handler-thrown `RuntimeException` inside registered callables is unaffected (still caught as Throwable, not ErrorCtrl).

### Transport/* deferred to Task 4

Search confirms **many** raw `throw new` remain under `meowbase/Queue/Transport/` (File, Memory, Redis, Memcached, Socket, Apcu, AbstractKeyed, stores, protocol, broker, snapshot). **None** of the Task 3 core files were incorrectly migrated in Transport. ✅

Out-of-scope note: `QueueEnvelope::__unserialize()` still has one raw `throw new InvalidArgumentException(...)` (pre-existing reference-class edge case; not in Task 3 file list).

### Verify command (from report, not re-run)

```
php vendor/phpunit/phpunit/phpunit tests/QueueTest.php tests/QueueDispatcherEventsTest.php tests/QueueCliTypeTest.php
```

Report: **PASS** — 42 tests, 121 assertions.

### No commit constraint

Task report states no commit was created. ✅

---

## Findings

### Critical

None.

### Important

None.

### Minor

1. **Unreachable `return` after `throwException()`** — Migrated paths include `return` / `return null` after `throwException()` (e.g. `QueueWorker::dispatchToHandler`). Harmless when `useException` is true; consistent with `QueueEnvelope` style.

2. **Direct test gaps for migrated paths** — No PHPUnit test explicitly asserts:
   - `QueueWorker::registerHandler('')`
   - `QueueFactory::createProcessPool(..., log: null)`
   - `QueueDispatcher` with transport where `detect()` is false  
   Behavior is covered indirectly (`testMissingHandlerProducesNoResponse` exercises ErrorCtrl-thrown `InvalidArgumentException` through `processEnvelope`). Optional follow-up: add targeted `expectException` tests in a later task.

3. **PHPUnit not independently re-run** — Read-only review relied on report + static/git-diff verification. Re-run the verify command before merge if independent confirmation is required.

---

## Spec Checklist

| Requirement | Status |
|-------------|--------|
| Migrate `QueueDispatcher` throws to ErrorCtrl | ✅ |
| Migrate `QueueWorker` throws to ErrorCtrl | ✅ |
| Migrate remaining `QueueFactory` throws (post–Task 1) | ✅ |
| `QueueReceiver` / `QueueProcessPool` — only if throws | ✅ skipped (no throws) |
| Match `QueueEnvelope` ErrorCtrl pattern | ✅ |
| Preserve exception types for PHPUnit | ✅ |
| Do not migrate `Transport/*` (Task 4) | ✅ |
| Do not break `processEnvelope` nack/fail/retry | ✅ |
| Do not commit | ✅ |

---

## Quality Notes

- Scope is tight: only core Queue classes touched for ErrorCtrl; Transport left intact.
- Exception class selection is correct (`RuntimeException` for infrastructure readiness, `InvalidArgumentException` for handler/config validation).
- Static factory helper pattern avoids awkward trait use on static methods without changing public API.
- Report self-review aligns with independent file/grep/diff verification.

**Quality: Approved** — ready to proceed to Task 4 (Transport ErrorCtrl migration).
