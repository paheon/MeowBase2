# Task 4 Review: Wire AbstractKeyedQueueTransport with API key

**Date:** 2026-08-21  
**Reviewer:** task-scoped gate (read-only)  
**Brief:** `.superpowers/sdd/task-4-api-key-brief.md`  
**Report:** `.superpowers/sdd/task-4-api-key-report.md`  
**Diff:** `.superpowers/sdd/task-4-api-key-review-pkg.txt` *(missing — reviewed working-tree files directly)*

---

### Spec Compliance (✅/❌/⚠️)

**✅ Pass** — `AbstractKeyedQueueTransport` wires `QueueTransportApiKey` correctly; seal-on-write / open-on-read / decrypt-fail quarantine match the brief and design-spec AbstractKeyed integration rules for this scope.

| Requirement | Verified |
|-------------|----------|
| `use QueueTransportApiKey` on `AbstractKeyedQueueTransport` | ✅ |
| Seal on dispatch / nack / fail save paths (`sealEnvelopeArray`) | ✅ |
| Open in `recordToEnvelope` before `createFromArray` | ✅ |
| Wrong key / decrypt fail → no envelope returned to caller | ✅ (throws `RuntimeException`) |
| Decrypt fail → quarantine using cleartext `envelope.id`, move to `failed` | ✅ (`quarantineDecryptFailure`) |
| ErrorCtrl: `lastError` set in trait `openEnvelopeArray`; rethrow from `recordToEnvelope` | ✅ |
| Empty default `apiKey` = off (existing Keyed suite unchanged) | ✅ |
| Store record has `data._enc === 'v1'` when key set | ✅ (`testApiKeyEncryptsStoredData`) |
| Wrong-key test: shared store + same prefix, two transport instances | ✅ |
| Never log `apiKey` | ✅ (no logging in transport changes) |
| Scope: AbstractKeyed + `KeyedQueueTransportTest` only (no Socket / Factory) | ✅ |
| No commit (governance) | ✅ |

Review package file was not present at the stated path; inspection used working-tree `meowbase/Queue/Transport/AbstractKeyedQueueTransport.php` and `tests/KeyedQueueTransportTest.php`. Independent re-run:

```
vendor/bin/phpunit tests/KeyedQueueTransportTest.php tests/ApcuQueueTransportTest.php tests/MemcachedQueueTransportTest.php tests/RedisQueueTransportTest.php
→ OK, but some tests were skipped! (24 tests, 44 assertions, 7 skipped)

vendor/bin/phpunit tests/KeyedQueueTransportTest.php --filter testApiKey
→ OK (2 tests, 5 assertions)
```

---

### Strengths

- **Brief-faithful wiring** — trait on the class; all three envelope write paths (`dispatch`, `nack` both branches, `fail`) seal via `sealEnvelopeArray($envelope->toArray())`; open centralized in `recordToEnvelope`.
- **Decrypt-failure quarantine is concrete** — cleartext `id` read before `openEnvelopeArray`; on failure `quarantineDecryptFailure` stamps `error`/`failedAt`, sets status `failed`, removes from pending, pushes failed list, drops corr index; then rethrows. Callers never receive `_enc` payloads.
- **Keyed-specific failure handling** — quarantine preserves sealed `data` (cannot re-seal after failed open) while still surfacing failure metadata in stamps; appropriate for store-backed records vs File rename.
- **Backward compatible** — empty key leaves prior Keyed tests green; Apcu/Memcached/Redis inherit behavior through `AbstractKeyedQueueTransport` with no duplicate wiring.
- **TDD evidence** — RED (`setApiKey` missing) → GREEN documented; independently re-verified PASS.
- **Security hygiene** — no `SysLog` / `error_log` / key-bearing messages; crypto/trait error strings do not embed `apiKey`.

---

### Issues (Critical / Important / Minor)

#### Critical

None.

#### Important

None.

#### Minor

1. **`findPendingId` decrypt failure during `receiveById` scan** — opening each pending record while searching can quarantine and throw on the first bad ciphertext, even if that id is not the lookup target (same trade-off as File peek quarantine; noted in implementer self-review). Still prevents delivery of `_enc` data; acceptable for Task 4.

2. **Wrong-key / quarantine tests do not assert failed-list placement** — `testApiKeyWrongKeyOnReceiveFails` only expects `RuntimeException`. `quarantineDecryptFailure` behavior (failed list, `status === 'failed'`, sealed payload retained) is implemented but unasserted. Optional follow-up would harden the keyed decrypt-failure rule.

3. **Missing cleartext `id` edge case** — if `envelope.id` is absent before open, quarantine is skipped and the record may remain in `processing` after a decrypt error. Normal envelopes always carry cleartext `id`; tampered records only. Low risk.

4. **`receive` sets `processing` before open** — on decrypt failure, quarantine overwrites to `failed`; brief ordering is satisfied. Brief window where status is `processing` is corrected in the same locked callback.

5. **Review package absent** — `task-4-api-key-review-pkg.txt` not found; gate review relied on direct file read + PHPUnit. Recommend adding the package for audit parity with Tasks 1–3.

6. **Design-spec “minimum” matrix partially deferred** — empty-key keyed round-trip covered by existing tests; ciphertext-with-empty-key and plaintext-with-active-key covered at crypto/trait layers, not re-tested on AbstractKeyed. Acceptable for Task 4 brief scope.

---

### Assessment (Task quality: Approved | Needs fixes)

**Approved**

Task 4 correctly wires keyed queue encryption through `QueueTransportApiKey`, seals on all envelope save paths, opens in `recordToEnvelope`, and enforces hard-cut / decrypt-fail without delivering sealed payloads. Quarantine-to-failed plus ErrorCtrl rethrow meets the keyed decrypt-failure rule. Minor test and edge-case notes are non-blocking; no Critical or Important defects for this scope.

---

## Spec Checklist (detail)

| Brief step | Status |
|------------|--------|
| Step 1: failing tests (`testApiKeyEncryptsStoredData`, `testApiKeyWrongKeyOnReceiveFails`) | ✅ |
| Step 2: RED evidence | ✅ (report corroborated) |
| Step 3: trait + seal save paths + `recordToEnvelope` open/quarantine | ✅ |
| Step 4: full keyed backend suite PASS/skip | ✅ (re-run) |
| Step 5: commit | ✅ skipped per governance |
