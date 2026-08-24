# Task 3 Review: Wire FileQueueTransport with API key

**Date:** 2026-08-21  
**Reviewer:** task-scoped gate (read-only)  
**Brief:** `.superpowers/sdd/task-3-api-key-brief.md`  
**Report:** `.superpowers/sdd/task-3-api-key-report.md`  
**Diff:** `.superpowers/sdd/task-3-api-key-review-pkg.txt`

---

### Spec Compliance (✅/❌/⚠️)

**✅ Pass** — File transport wires `QueueTransportApiKey` correctly; seal-on-write / open-on-read / decrypt-fail quarantine match the brief and design-spec File integration rules for this scope.

| Requirement | Verified |
|-------------|----------|
| `use QueueTransportApiKey` on `FileQueueTransport` | ✅ |
| Seal only via trait (`sealEnvelopeArray` in `writeJson`) | ✅ |
| Empty default `apiKey` = off (plaintext path; `QueueTest` still green) | ✅ |
| Disk JSON has `data._enc === 'v1'` when key set | ✅ (round-trip test) |
| `receive` returns plaintext `data` (no `_enc` delivered) | ✅ |
| Hard cut: key change → `RuntimeException`, no usable envelope | ✅ |
| Decrypt fail → move to `failed-<channel>/`, then throw (no delivery) | ✅ (`loadEnvelopeFromPath`) |
| `lastError` set via ErrorCtrl before throw (from `openEnvelopeArray`) | ✅ |
| All former `createFromArray($this->readJson(...))` paths use `loadEnvelopeFromPath` | ✅ (`receive`, `receiveById` ×2) |
| `nack` / `fail` rewrite via `writeJson` (re-seal) | ✅ |
| Never log `apiKey` | ✅ (no logging in File transport or test) |
| Scope: File + `FileQueueApiKeyTest` only (no AbstractKeyed / Socket / Factory) | ✅ |
| No commit (governance) | ✅ |

Review package contains exactly the two brief files; working-tree copies **match** the package. Independent re-run: `vendor/bin/phpunit tests/FileQueueApiKeyTest.php tests/QueueTest.php` → **OK (26 tests, 83 assertions)** — corroborates the report.

---

### Strengths

- **Brief-faithful wiring** — trait on the class; `writeJson` seals the serialized array only (caller `QueueEnvelope` in-memory `data` unchanged); open before `createFromArray`.
- **Decrypt-failure quarantine is concrete** — catch around `openEnvelopeArray`, `@rename` into `failed-<channel>/<id>.json`, rethrow; callers never receive `_enc` payloads.
- **Central helper** — `loadEnvelopeFromPath` keeps receive paths consistent and matches brief Step 3 (“everywhere File currently does createFromArray(readJson)”).
- **Backward compatible** — empty key leaves existing File tests green; no factory/config churn in this task.
- **TDD evidence** — RED (`setApiKey` missing) → GREEN documented; independently re-verified PASS.
- **Security hygiene** — no `SysLog` / `error_log` / key-bearing messages in File changes; crypto errors stay in trait/crypto layers.

---

### Issues (Critical / Important / Minor)

#### Critical

None.

#### Important

None.

#### Minor

1. **`receiveById` peeks pending via `loadEnvelopeFromPath`** — decrypt failure on a pending peek also quarantines to `failed-<channel>/` and throws (broader than the brief’s “after moved to processing” wording). Still required by brief Step 3 (“use `loadEnvelopeFromPath` everywhere”), and still prevents delivery. Noted in the implementer self-review; acceptable for Task 3.

2. **Hard-cut test does not assert quarantine location** — `testHardCutPreventsReceive` only expects `RuntimeException`. Behavior to move into `failed-request/` is implemented but unasserted. Optional follow-up assert would harden the File-specific failure rule.

3. **`createFromArray` null after successful open is not quarantined** — invalid envelope shape after decrypt leaves the file in place (processing after `receive`, or pending on peek) and throws. Matches brief (quarantine only for `openEnvelopeArray` failure); pre-existing create-from-array failure style. Low risk.

4. **Quarantine `@rename` failure is silent** — if move to `failed-*` fails, the exception still propagates (no delivery), but the JSON may remain under `processing-*` / `pending-*`. Operator recovery still possible; edge case only.

5. **Double open on successful `receiveById` claim** — pending peek opens, then processing path opens again. Correct (disk stays ciphertext); small extra CPU only.

6. **Design-spec “minimum” matrix partially deferred** — empty-key plaintext File round-trip is covered indirectly by `QueueTest`; ciphertext-with-empty-key and plaintext-with-active-key are covered at crypto/trait layers, not re-tested on File. Acceptable for Task 3 brief scope.

---

### Assessment (Task quality: Approved | Needs fixes)

**Approved**

Task 3 correctly wires File queue encryption through `QueueTransportApiKey`, preserves empty-key compatibility, and enforces hard-cut / decrypt-fail without delivering sealed payloads. Quarantine-to-`failed-<channel>` plus ErrorCtrl throw meets the File decrypt-failure rule. Minor test and edge-case notes are non-blocking; no Critical or Important defects for this scope.

---

## Spec Checklist (detail)

| Spec / brief rule | Implementation |
|-------------------|----------------|
| Seal before persist JSON | `writeJson` → `sealEnvelopeArray($envelope->toArray())` |
| Open after read, before `createFromArray` | `loadEnvelopeFromPath` |
| Empty key disables encryption | Trait default `''`; existing File tests PASS |
| Hard cut / wrong key → no usable envelope | `openEnvelopeArray` → ErrorCtrl throw; catch quarantines file |
| Handlers never get `_enc` as business data | Open must succeed before envelope construction |
| File decrypt fail → `failed-<channel>/` then throw | `@rename` then `throw $e` |
| Do not log API key | No logging added |
| AbstractKeyed / Socket / Factory | Out of scope (later tasks) |
| Commit | None (per governance) |
