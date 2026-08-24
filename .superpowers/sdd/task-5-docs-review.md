# Task 5 Review: Docs, demo, ChangeLog

**Date:** 2026-08-17  
**Reviewer:** SDD review (read-only)  
**Brief:** `.superpowers/sdd/task-5-docs-brief.md`  
**Report:** `.superpowers/sdd/task-5-docs-report.md`

---

## Verdict

| Dimension | Result |
|-----------|--------|
| **Spec** | ✅ |
| **Quality** | **Approved** |

---

## Verification Summary

Independent checks performed against the brief and report. PHPUnit was re-run for this review.

### Old per-driver CLI names — scoped paths

| Path | `FileQueue.php` / `ApcuQueue.php` / … / `SocketQueue.php` |
|------|-------------------------------------------------------------|
| `docs/user-guide/` (en + zh-Hant) | **0 matches** |
| `demo.php` | **0 matches** |
| `ChangeLog` (body text) | **0 matches** |
| `bin/` | **0 matches** (only `queue.php`, `smtpQueue.php` on disk) |
| `meowbase/` | **0 matches** |
| `tests/` | **0 matches** |

Brief verify command (excluding `docs/superpowers/**`, `.superpowers/**`):

```
rg "FileQueue\.php|ApcuQueue\.php|MemcachedQueue\.php|RedisQueue\.php|SocketQueue\.php" --glob "!docs/superpowers/**" --glob "!.superpowers/**"
```

**Result:** exit 1, empty output — **0 hits** (expected).

### Brief file list — content spot-check

| File | Updated for `queue.php` / `smtpQueue.php` | Notes |
|------|---------------------------------------------|-------|
| `docs/user-guide/en/Queue.md` | ✅ | Queue CLI section, driver examples, `--type` table, socket broker |
| `docs/user-guide/zh-Hant/Queue.md` | ✅ | Parallel zh-Hant CLI section and examples |
| `docs/user-guide/en/Mail.md` | ✅ | Lifecycle step 4 + Example 2: `php bin/smtpQueue.php` |
| `docs/user-guide/zh-Hant/Mail.md` | ✅ | Same lifecycle + Example 2 in zh-Hant |
| `docs/user-guide/en/ProcessPool.md` | ✅ | §3 pairing with `bin/queue.php`; `$scriptPath` example |
| `docs/user-guide/zh-Hant/ProcessPool.md` | ✅ | Parallel §3 and script path |
| `docs/user-guide/README.md` | ✅ | Queue row cites `bin/queue.php`, `bin/smtpQueue.php` |
| `demo.php` §20.9 | ✅ | Subtest title, smoke uses `bin/queue.php` + `--type=` per driver |
| `ChangeLog` | ✅ | Lines 29–30 add CLI unification + ErrorCtrl bullets |

### Example replacements (brief)

Present in user-guide Queue docs (en + zh):

```bash
php bin/queue.php --type=file --workers=2
php bin/queue.php --type=socket --broker
php bin/smtpQueue.php --type=file --workers=2
php bin/queue.php --type=apcu --workers=2
```

Mail async worker documented as `php bin/smtpQueue.php` in both locales.

### demo.php §20.9

- Subtest renamed to `20.9 bin/queue.php CLI — detect broker/worker backends`.
- Resolves `$queueScript = $binDir . '/queue.php'`; smoke runs `demoRunQueueCli($queueScript, ['--type=' . $typeArg, …])`.
- Socket broker skip hint: `php bin/queue.php --type=socket --broker`.
- Driver map: file, apcu (shm), memcached, redis, socket — matches unified CLI.

### ChangeLog

New bullets at v2.0.0 tail:

- `Queue CLI: unify bin/*Queue.php into bin/queue.php --type=…; add bin/smtpQueue.php for mail.send`
- `Queue: migrate throws to ErrorCtrl (lastError / exceptionClass / throwException)`

### Verify command (re-run)

```
php vendor/phpunit/phpunit/phpunit tests/QueueCliTypeTest.php tests/MailSendHandlerTest.php tests/MailerTest.php tests/QueueTest.php
```

**Result:** 47 tests, 149 assertions — **OK**.

### No commit constraint

Task report states no commit was created. ✅

---

## Findings

### Critical

None.

### Important

None.

### Minor

1. **ChangeLog historical entries** — Line 14 still records pre-unification per-driver CLIs (`bin/ApcuQueue, MemcachedQueue, …`). This is changelog history, not a runtime/docs reference; consistent with brief allowance for historical spec/plan naming. No action required for Task 5.

2. **README Mail row** — Queue index row was updated; Mail row summary remains generic (“Mailer send / async”). Brief did not require Mail row CLI names; optional follow-up if index parity is desired.

3. **Mail “when to use” still mentions `QueueFactory` worker registration** — Accurate for programmatic workers; CLI path is clearly documented in lifecycle and Example 2 via `smtpQueue.php`. No conflict.

---

## Spec Checklist

| Requirement | Status |
|-------------|--------|
| Replace old `bin/*Queue.php` refs in user-guide Queue (en + zh-Hant) | ✅ |
| Mail docs: async worker `php bin/smtpQueue.php` (en + zh-Hant) | ✅ |
| ProcessPool docs reference `bin/queue.php` (en + zh-Hant) | ✅ |
| README Queue row updated | ✅ |
| `demo.php` §20.9 CLI smoke → `queue.php --type=…` | ✅ |
| ChangeLog: CLI unification bullet | ✅ |
| ChangeLog: ErrorCtrl migration bullet | ✅ |
| Verify rg — no stale names outside superpowers history | ✅ |
| Required PHPUnit suite | ✅ |
| Do not commit | ✅ |

---

## Quality Notes

- Scope matches brief: documentation, demo smoke, and ChangeLog only; no code changes.
- Unified CLI UX is documented consistently across Queue, Mail, ProcessPool, and demo — `--type=` driver selection, `--single` child mode, socket `--broker` split terminal pattern.
- Bilingual guides remain aligned; en/zh-Hant Queue CLI tables and Mail Example 2 mirror each other.
- Report claims (0 rg hits, PHPUnit pass) corroborated by independent grep, disk check (`bin/` contains only `queue.php` + `smtpQueue.php`), and PHPUnit re-run.

**Quality: Approved** — Task 5 docs/demo/ChangeLog updates meet spec; safe to proceed.
