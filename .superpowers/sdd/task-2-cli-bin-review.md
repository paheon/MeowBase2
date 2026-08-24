# Task 2 Review: bin/queue.php + smtpQueue; delete old scripts

**Date:** 2026-08-17  
**Reviewer:** SDD review (read-only)  
**Brief:** `.superpowers/sdd/task-2-cli-bin-brief.md`  
**Report:** `.superpowers/sdd/task-2-cli-bin-report.md`

---

## Verdict

| Dimension | Result |
|-----------|--------|
| **Spec** | ✅ |
| **Quality** | **Approved** |

---

## Verification Summary

Independent checks performed against the brief and report claims.

### Created entrypoints

| File | Expected | Verified |
|------|----------|----------|
| `bin/queue.php` | `QueueCliRunner::run(..., '', __FILE__, 'Queue', false)` | ✅ Line 27 passes `false` as 6th arg |
| `bin/smtpQueue.php` | `QueueCliRunner::run(..., '', __FILE__, 'SmtpQueue', true)` | ✅ Line 30 passes `true` as 6th arg |

Both scripts: `declare(strict_types=1)`, standard bootstrap (`vendor/autoload.php`, `Container`, `MeowBase`, `SysLog::INFO`), no handler registration logic.

### Deleted old scripts

On-disk listing of `bin/` contains **only** `queue.php` and `smtpQueue.php`.

Confirmed absent:

- `bin/FileQueue.php`
- `bin/ApcuQueue.php`
- `bin/MemcachedQueue.php`
- `bin/RedisQueue.php`
- `bin/SocketQueue.php`

No thin wrappers remain. Git shows `D bin/FileQueue.php`; the other four were untracked in the working tree, so their removal does not appear as `D` entries but they are gone from disk.

### Test path updates

| File | Change | Verified |
|------|--------|----------|
| `tests/QueueTest.php` | `FileQueue.php` → `queue.php` in ProcessPool command assertions | ✅ Lines 181, 190 |
| `tests/ProcessPoolTest.php` | Same | ✅ Lines 74, 82 |

Remaining `FileQueueTransport` references in `QueueTest.php` are transport-class tests, not bin-path assertions — correct and out of scope.

### MailSendHandler constraint

Bin scripts do **not** register `MailSendHandler`. `smtpQueue.php` documents that registration happens via `QueueFactory::createWorker`; `QueueCliRunner` (line 274) calls `QueueFactory::createWorker`, which invokes `MailerFactory::registerQueueHandlers`. ✅

### Verify commands (re-run)

```
php -l bin/queue.php          → No syntax errors
php -l bin/smtpQueue.php      → No syntax errors
php bin/queue.php 2>&1          → InvalidArgumentException (missing --type); exit 255
phpunit … QueueCliTypeTest QueueTest ProcessPoolTest → OK (33 tests, 98 assertions)
```

Additional spot-check: `php bin/smtpQueue.php --once` starts without a missing-`--type` error (config default path accepted); worker loop runs as expected.

### No commit constraint

Latest commit unchanged (`462d04b docs: mark queue process pool design approved`). Task 2 files are unstaged/untracked (`?? bin/queue.php`, `?? bin/smtpQueue.php`, `M tests/QueueTest.php`, `?? tests/ProcessPoolTest.php`, `D bin/FileQueue.php`). ✅

---

## Findings

### Critical

None.

### Important

None.

### Minor

1. **smtpQueue smoke not in brief verify list** — Report correctly notes only `queue.php` smoke was required. Config-fallback for smtpQueue is covered by `QueueCliTypeTest::testResolveCliDriverConfigWhenAllowed`; independent run confirms smtpQueue accepts missing `--type` when config default is allowed.

2. **Stale references outside Task 2 scope** — `demo.php`, `ChangeLog`, and user-guide docs still mention `FileQueue.php` / manual `MailSendHandler` registration. Brief did not require updating these; flag for a later docs/demo task.

3. **Git deletion visibility** — Only `FileQueue.php` shows as deleted in git status because the other four per-driver scripts were untracked. On-disk state is correct; no action needed for Task 2.

---

## Spec Checklist

| Requirement | Status |
|-------------|--------|
| Create `bin/queue.php` with `allowConfigDriverDefault=false` | ✅ |
| Create `bin/smtpQueue.php` with `allowConfigDriverDefault=true`, prefix `SmtpQueue` | ✅ |
| Delete five old `bin/*Queue.php` scripts (no wrappers) | ✅ |
| Update `tests/QueueTest.php` path assertions | ✅ |
| Update `tests/ProcessPoolTest.php` path assertions | ✅ |
| MailSendHandler via `QueueFactory::createWorker`, not bin scripts | ✅ |
| Do not commit | ✅ |

---

## Quality Notes

- Implementation is minimal and matches the brief verbatim — appropriate scope.
- Docblocks clearly distinguish `--type` required vs config-default behavior.
- Report self-review table aligns with independent verification.
- No unrelated PHP changes in Task 2 deliverables.

**Quality: Approved** — ready to proceed; address minor doc/demo staleness in a follow-up task if desired.
