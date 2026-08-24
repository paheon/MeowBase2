# Task 1 Review: Driver type resolution + CLI runner API

**Reviewer:** task-scoped gate  
**Date:** 2026-08-17  
**Brief:** `.superpowers/sdd/task-1-cli-type-brief.md`  
**Report:** `.superpowers/sdd/task-1-cli-type-report.md`  
**Diff:** `.superpowers/sdd/task-1-cli-type-review-pkg.txt`

---

## 1. Spec compliance

**✅ Pass** — all Task 1 interfaces and behaviors are present.

| Requirement | Status |
|-------------|--------|
| `QueueFactory::resolveDriverType()` — alias `apcu`→`shm`, validate known drivers, ErrorCtrl + `InvalidArgumentException` | ✅ |
| `createTransport()` uses `resolveDriverType()` instead of raw default throw | ✅ |
| `QueueCliRunner::resolveCliDriver(..., $allowConfigDriverDefault = false)` | ✅ |
| `QueueCliRunner::run(..., $allowConfigDriverDefault = false)` — empty `$forcedDriver` resolves from `--type` / config | ✅ |
| getopt includes `type::` and `broker` | ✅ |
| Supervisor child args include `--type=` + resolved driver | ✅ |
| Socket `--broker` loop ported from `bin/SocketQueue.php`; script left intact | ✅ |
| `tests/QueueCliTypeTest.php` — plan tests + `resolveCliDriver` cases | ✅ |
| Exception types preserved via `exceptionClass` | ✅ |
| No commit | ✅ |

**Gaps:** None blocking Task 1 acceptance.

**Extras (not in Task 1 brief, acceptable as supporting work):**

- `QueueFactory::createWorker()` now calls `MailerFactory::registerQueueHandlers()` (aligns with global spec; needed before Task 2 smtpQueue).
- `QueueFactory::createProcessPool()` refactored to return `ProcessPool` with required `SysLog` (broader pool migration, not Task 1 deliverable).
- Full transport match arms for shm/memcached/redis/socket in `createTransport()` (required once `resolveDriverType` accepts those types).

---

## 2. Task quality

**Approved**

TDD sequence is documented and credible. ErrorCtrl usage matches the established pattern (helper instance, `exceptionClass`, `useException`, `lastError`, `throwException`). Resolution precedence (forced > `--type` > config when allowed) is clear and tested. Broker integration mirrors `bin/SocketQueue.php` faithfully.

Reported test results: `QueueCliTypeTest` 6/6, `QueueTest` 24/24, `QueueFactoryTransportTest` 8/8 (3 skipped).

---

## 3. Findings

### Critical

None.

### Important

1. **Scope mixing in `QueueFactory.php`** — `createProcessPool` signature/return-type change and `MailerFactory::registerQueueHandlers` are unrelated to driver-type resolution. They do not break reported tests but widen the diff and blur task boundaries. Consider splitting in a follow-up if history matters.

2. **Broker / supervisor propagation untested** — `runBroker()` and supervisor `--type=` args have no unit coverage. Acceptable for Task 1 (broker needs live socket), but Task 2 or a small CLI-oriented test should cover `--type` child arg construction.

3. **Review package incomplete** — `task-1-cli-type-review-pkg.txt` omits `QueueCliRunner.php` changes; full review required reading the working tree file directly.

### Minor

1. `testResolveDriverTypeAcceptsKnownDrivers` covers four drivers; memcached/socket/memory are validated only indirectly via `resolveDriverType` logic.

2. `resolveCliDriver` accepts `null` forced driver in signature but tests only use `''`; behavior is consistent in code.

3. `createProcessPool()` factory helper still does not pass `--type=` in worker args (only `QueueCliRunner::runSupervisor` does). Fine for Task 1; note if factory pool is used outside CLI runner paths.

---

## 4. Strengths

- Centralized driver normalization in one place (`resolveDriverType`) — good foundation for unified `bin/queue.php`.
- `allowConfigDriverDefault` cleanly separates queue.php (type required) from future smtpQueue (config default) without duplicating resolution logic.
- Error messages list valid types including `apcu` alias.
- Existing bin scripts remain compatible (hard-coded forced drivers still win).
- No commit per governance.

---

## Verdict summary

| Gate | Result |
|------|--------|
| Spec compliance | ✅ |
| Task quality | **Approved** |
