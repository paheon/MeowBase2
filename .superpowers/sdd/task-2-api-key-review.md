# Task 2 Review: QueueTransportApiKey

**Date:** 2026-08-21  
**Reviewer:** task-scoped gate (read-only)  
**Brief:** `.superpowers/sdd/task-2-api-key-brief.md`  
**Report:** `.superpowers/sdd/task-2-api-key-report.md`  
**Diff:** `.superpowers/sdd/task-2-api-key-review-pkg.txt`

---

### Spec Compliance (✅/❌/⚠️)

**✅ Pass** — implementation and tests match the Task 2 brief and the design-spec runtime API / ErrorCtrl contract for this scope.

| Requirement | Verified |
|-------------|----------|
| `getApiKey(): string` | ✅ |
| `setApiKey(string $apiKey): void` (trim on set) | ✅ |
| `protected sealEnvelopeArray(array): array` | ✅ |
| `protected openEnvelopeArray(array): array` | ✅ |
| Delegates `data` seal/open to `QueueEnvelopeCrypto` | ✅ |
| Only `data` field mutated; envelope metadata preserved | ✅ (test asserts `type` unchanged) |
| Open failures routed through host `ErrorCtrl` (`lastError`, `exceptionClass`, `throwException`) | ✅ |
| Non-array `data` on open → `lastError` + `throwException` | ✅ (code path; not exercised by test) |
| Crypto `RuntimeException` from `open` caught and re-thrown via `ErrorCtrl` | ✅ |
| API key value never logged | ✅ (no logging in trait) |
| API key not embedded in exception messages (messages from `QueueEnvelopeCrypto`) | ✅ |
| Host must `use ErrorCtrl` (documented implicitly via brief/tests) | ✅ |
| Namespace `Paheon\MeowBase2\Queue\Transport` | ✅ |
| Test file `tests/QueueTransportApiKeyTest.php` with anonymous stub | ✅ |
| Scope limited to trait + unit tests (no transport wiring) | ✅ |
| No commit (governance) | ✅ |

Review package contains exactly two new files; working-tree copies match the package content. PHPUnit was **not** re-run (per review instructions); static analysis corroborates the implementer's 8/13 PASS claim (`QueueTransportApiKeyTest` + `QueueEnvelopeCryptoTest`).

---

### Strengths

- **Brief-faithful, minimal scope** — trait matches the reference implementation in the brief line-for-line; no premature File/Socket/Factory wiring.
- **Clean separation** — trait owns key storage and envelope-array helpers; crypto stays in Task 1 `QueueEnvelopeCrypto`.
- **ErrorCtrl integration on open** — crypto failures and malformed `data` shape map to `lastError` + `throwException`, matching transport conventions and design-spec decrypt/mismatch guidance.
- **Isolation test pattern** — anonymous class combining `ErrorCtrl` + trait validates behavior without transport dependencies.
- **Security hygiene** — no `SysLog`/logging calls; exception messages propagate from crypto helper (generic, no key leakage per Task 1 review).
- **TDD evidence documented** — RED (trait not found) → GREEN (8 tests) in report is credible and matches expected workflow.

---

### Issues (Critical / Important / Minor)

#### Critical

None.

#### Important

None.

#### Minor

1. **Trait-level test gaps vs design-spec minimums** — brief requires only two tests; design spec additionally lists empty-key plaintext round-trip and ciphertext-with-empty-key failure. Those behaviors are inherited from `QueueEnvelopeCrypto` (covered in Task 1) but not re-validated through the trait wrapper. Acceptable for Task 2; optional follow-up when wiring transports or extending trait tests.

2. **Non-array `data` on open untested** — `openEnvelopeArray` sets `lastError = 'Queue envelope data must be an array'` before `throwException`, but no test asserts message or `lastError`. Low risk (brief-defined behavior).

3. **Non-array `data` on seal silently coerced to `[]`** — per brief reference; may mask bad input until a peer opens. Documented in report; consistent with brief, not a defect.

4. **`sealEnvelopeArray` does not catch seal failures** — `QueueEnvelopeCrypto::seal` can throw (`JSON_THROW_ON_ERROR`, OpenSSL failure). Exceptions bubble raw rather than via `ErrorCtrl`. Matches brief reference; design spec emphasizes decrypt/mismatch on open. Acceptable for v1.

5. **`exceptionClass` forced to `RuntimeException` on open errors** — overrides host-configured exception class for failure paths. Matches brief reference; transports will likely standardize on `RuntimeException` anyway.

6. **`$apiKey` property collision risk** — trait declares `protected string $apiKey`; a host class with the same property would conflict at compose time. Acceptable until transport layout is finalized (noted in report).

7. **PHPUnit not independently re-run** — acceptance relies on report + static verification. Re-run `vendor/bin/phpunit tests/QueueTransportApiKeyTest.php tests/QueueEnvelopeCryptoTest.php` before merge if independent confirmation is required.

8. **PHPUnit import notice** — `use RuntimeException;` in test file may trigger PHP 8.2 "non-compound name" warning (harmless; same as brief sample).

---

### Assessment (Task quality: Approved | Needs fixes)

**Approved**

Task 2 delivers the exact trait API and ErrorCtrl open-failure contract required for downstream transport integration. Implementation matches the brief verbatim; code quality is appropriate for a thin mixin. Minor test and edge-case notes are non-blocking for Task 2 scope.

---

## Spec Checklist (detail)

| Spec rule (runtime API / open behavior) | Implementation |
|----------------------------------------|----------------|
| `getApiKey` / `setApiKey` on shared transport | Trait public methods; key trimmed on set |
| `setApiKey` empty disables encryption | Empty stored key → `QueueEnvelopeCrypto` no-op on seal/open |
| Seal operates on envelope array; only `data` encrypted | `sealEnvelopeArray` replaces `data` via `QueueEnvelopeCrypto::seal` |
| Open decrypts `data`; metadata untouched | `openEnvelopeArray` replaces `data` via `QueueEnvelopeCrypto::open` |
| Wrong key / hard cut → ErrorCtrl failure | Caught `RuntimeException` → `lastError` + `throwException` |
| Ciphertext without key / plaintext with active key | Delegated to `QueueEnvelopeCrypto::open` (Task 1); trait passes through |
| Handlers must not receive `_enc` blobs | Enforced after successful `open`; trait returns plaintext `data` on success |
| Do not log API key | No logging in trait |
| Factory / transport wiring | Out of scope (later tasks) |
