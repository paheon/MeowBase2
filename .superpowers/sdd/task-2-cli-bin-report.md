# Task 2 Report: bin/queue.php + smtpQueue; delete old scripts

**Date:** 2026-08-17  
**Status:** Complete  
**Task brief:** `.superpowers/sdd/task-2-cli-bin-brief.md`

---

## Summary

Added unified queue CLI entrypoints (`bin/queue.php`, `bin/smtpQueue.php`), deleted five per-driver bin scripts, and updated test path assertions from `FileQueue.php` to `queue.php`.

---

## Deliverables

### Created

| File | Behavior |
|------|----------|
| `bin/queue.php` | `QueueCliRunner::run(..., '', __FILE__, 'Queue', false)` — requires `--type` |
| `bin/smtpQueue.php` | `QueueCliRunner::run(..., '', __FILE__, 'SmtpQueue', true)` — defaults to Config `Queue.driver` |

### Deleted

- `bin/FileQueue.php`
- `bin/ApcuQueue.php`
- `bin/MemcachedQueue.php`
- `bin/RedisQueue.php`
- `bin/SocketQueue.php`

### Updated tests

- `tests/QueueTest.php` — ProcessPool command path → `queue.php`
- `tests/ProcessPoolTest.php` — same

---

## Verify

```
php -l bin/queue.php
→ No syntax errors detected

php -l bin/smtpQueue.php
→ No syntax errors detected

php bin/queue.php 2>&1
→ InvalidArgumentException: Queue CLI requires --type=… (exit 255)

php vendor/phpunit/phpunit/phpunit tests/QueueCliTypeTest.php tests/QueueTest.php tests/ProcessPoolTest.php
→ OK (33 tests, 98 assertions)
```

---

## Self-review

| Check | Result |
|-------|--------|
| `queue.php` passes `allowConfigDriverDefault=false` | Pass |
| `smtpQueue.php` passes `allowConfigDriverDefault=true` | Pass |
| No MailSendHandler re-registration in bin scripts | Pass |
| All five old `bin/*Queue.php` removed (no thin wrappers) | Pass |
| Test path strings updated to `queue.php` | Pass |
| Smoke: missing `--type` → non-zero exit | Pass |
| PHPUnit verify suite green | Pass |
| No git commit | Pass |
| Scope limited to Task 2 files | Pass |

---

## Commits

None.

---

## Concerns

- **Out of scope (later tasks):** `demo.php`, user-guide docs, and ChangeLog still reference `FileQueue.php` — not updated per Task 2 brief.
- **smtpQueue smoke not run:** Brief only required `queue.php` smoke; `smtpQueue.php` relies on Task 1 config-fallback path (covered by `QueueCliTypeTest::testResolveCliDriverConfigWhenAllowed`).
