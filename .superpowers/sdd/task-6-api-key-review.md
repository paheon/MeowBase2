# Task 6 Review: QueueFactory + Config defaults for apiKey

**Date:** 2026-08-21  
**Reviewer:** task-scoped gate (read-only)  
**Brief:** `.superpowers/sdd/task-6-api-key-brief.md`  
**Report:** `.superpowers/sdd/task-6-api-key-report.md`  
**Diff:** working-tree files (no review package)

---

### Spec Compliance (✅/❌/⚠️)

**✅ Pass** — `QueueFactory::createTransport` applies per-driver `apiKey` from config for all non-memory drivers; config defaults added; memory unchanged.

| Requirement | Verified |
|-------------|----------|
| Non-memory drivers get `setApiKey` from `driverList[driver]['apiKey']` | ✅ (`QueueFactory.php` L96–101) |
| Memory driver excluded from apiKey wiring | ✅ (`$driver !== self::DRIVER_MEMORY` guard) |
| Default `apiKey` is `''` when missing | ✅ `(string)($driverList[$driver]['apiKey'] ?? '')` |
| `method_exists($transport, 'setApiKey')` guard | ✅ |
| Order: create → setApiKey → init | ✅ (setApiKey L96–101, init L102) |
| Config: `'apiKey' => ''` on shared drivers (file, shm, memcached, redis, socket) | ✅ (`000-Queue.php` L33, L37, L41, L57, L73) |
| Memory config entry unchanged (no apiKey key) | ✅ (`DRIVER_MEMORY => []`) |
| Test `testFactoryAppliesFileApiKey` matches brief | ✅ |
| Never log `apiKey` | ✅ (no logging of key in factory path; SysLog usage elsewhere unrelated) |
| No commit (governance) | ✅ |

Independent re-run:

```
vendor/bin/phpunit tests/QueueFactoryTransportTest.php
→ OK, but some tests were skipped! (9 tests, 11 assertions, 3 skipped)
```

---

### Strengths

- **Brief-faithful implementation** — factory block matches the brief snippet exactly; minimal, focused diff.
- **Design-spec alignment** — wiring matches `2026-08-21-queue-transport-api-key-design.md` Factory section: read config key, call `setApiKey` for non-memory drivers, empty default preserves backward compatibility.
- **Defensive guard** — `method_exists` keeps factory tolerant if a future non-memory driver omits the trait without breaking construction.
- **Correct init order** — `setApiKey` runs after `match` construction and before `init()`, consistent with brief rationale (encryption is per write/read).
- **Config completeness** — all five shared drivers document `apiKey => ''`; memory left as empty array per non-goal.
- **TDD evidence** — report documents RED (empty key vs `from-config`) → GREEN; independently re-verified PASS.
- **Container path covered implicitly** — `createTransportFromConfig` delegates to `createTransport`, so DI singletons pick up config keys without extra wiring.

---

### Issues (Critical / Important / Minor)

#### Critical

None.

#### Important

None.

#### Minor

1. **Single-driver test coverage** — `testFactoryAppliesFileApiKey` exercises only File; shm/memcached/redis/socket rely on the same factory branch plus Tasks 3–5 trait wiring. Acceptable for Task 6 brief scope; optional follow-up could add one parameterized test or a lightweight `method_exists` + `getApiKey` smoke for another driver.

2. **No explicit memory negative test** — brief does not require it; memory transport lacks `QueueTransportApiKey`, and the factory guard prevents apiKey application. Low risk; a one-liner asserting memory transport has no `getApiKey` would be belt-and-suspenders only.

3. **Missing-key default not asserted** — factory coalesces to `''`, but no test verifies `createTransport` without `apiKey` in `driverList` yields empty key on File transport. Behavior is straightforward; optional regression test.

4. **Plaintext config storage** — `apiKey` lives in PHP config as plaintext. Expected per design; secret management remains deployer responsibility (Task 7 docs out of scope).

5. **Test temp dir cleanup** — `testFactoryAppliesFileApiKey` creates a temp directory without teardown. Pre-existing pattern in queue tests; no functional impact.

---

### Assessment (Task quality: Approved | Needs fixes)

**Approved**

Task 6 correctly wires factory and config defaults: non-memory transports receive `setApiKey` from `driverList`, memory is unchanged, defaults are empty string, and the brief-specified test passes. No logging of keys; no Critical or Important defects for this scope.

---

## Spec Checklist (detail)

| Brief step | Status |
|------------|--------|
| Step 1: failing test (`testFactoryAppliesFileApiKey`) | ✅ |
| Step 2: RED evidence (empty vs `from-config`) | ✅ (report corroborated) |
| Step 3: factory apiKey block + config defaults | ✅ |
| Step 4: `QueueFactoryTransportTest` PASS | ✅ (re-run) |
| Step 5: commit | ✅ skipped per governance |
