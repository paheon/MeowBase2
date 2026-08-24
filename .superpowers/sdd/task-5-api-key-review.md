# Task 5 Review: Wire SocketQueueTransport with API key

**Date:** 2026-08-21  
**Reviewer:** task-scoped gate (read-only)  
**Brief:** `.superpowers/sdd/task-5-api-key-brief.md`  
**Report:** `.superpowers/sdd/task-5-api-key-report.md`  
**Diff:** working-tree files (no review package)

---

### Spec Compliance (✅/❌/⚠️)

**✅ Pass** — `SocketQueueTransport` wires `QueueTransportApiKey` per brief; client seals on send, opens on receive; broker remains pass-through with no decrypt logic.

| Requirement | Verified |
|-------------|----------|
| `use QueueTransportApiKey` on `SocketQueueTransport` | ✅ |
| Seal outbound `envelope` before wire send (`dispatch`, `ack`, `nack`, `fail`) | ✅ |
| Open in `envelopeFromResult` before `QueueEnvelope::createFromArray` | ✅ |
| `receive` / `receiveById` share `envelopeFromResult` open path | ✅ |
| Broker unchanged — no decrypt; stores/returns sealed `data` as-is | ✅ (`SocketQueueBroker` unmodified; `testBrokerStoresSealedDataPassThrough`) |
| Wrong key on receive → no plaintext envelope to caller | ✅ (`testWrongKeyOnReceiveFails` → `RuntimeException`) |
| ErrorCtrl: trait sets `lastError`; transport uses `throwException` | ✅ |
| Empty default `apiKey` = off (existing Socket suite unchanged) | ✅ (23 tests PASS) |
| Never log `apiKey` | ✅ (no logging; error strings omit key value) |
| Scope: Socket client + tests only (no Factory / broker changes) | ✅ |
| No commit (governance) | ✅ |

Independent re-run:

```
vendor/bin/phpunit tests/SocketQueueApiKeyTest.php tests/SocketQueueTransportTest.php tests/SocketQueueBrokerPersistenceTest.php tests/SocketQueueSnapshotTest.php
→ OK (23 tests, 59 assertions)
```

---

### Strengths

- **Brief-faithful wiring** — trait added alongside existing `ErrorCtrl`; all four envelope write ops seal via `sealEnvelopeArray($envelope->toArray())`; open centralized in private `envelopeFromResult`.
- **Broker pass-through preserved** — broker still calls `QueueEnvelope::createFromArray` on wire arrays and returns `toArray()` on receive; sealed `_enc` blobs round-trip without broker crypto. Direct `handleRequest` test confirms outbound and broker-returned frames stay sealed.
- **Real integration tests** — `testRoundTripWithApiKey` and `testWrongKeyOnReceiveFails` reuse the live broker process helper from the Socket suite; not mock-only.
- **Backward compatible** — empty key keeps prior Socket transport/broker/snapshot tests green without duplication.
- **Security hygiene** — no `SysLog` / `error_log`; crypto/trait messages (`Queue envelope data open failed`, etc.) never embed the key.
- **TDD evidence** — RED (`setApiKey` missing) → GREEN documented; independently re-verified PASS.

---

### Issues (Critical / Important / Minor)

#### Critical

None.

#### Important

None.

#### Minor

1. **Decrypt failure leaves message in broker `processing`** — on wrong-key receive, the broker/backend has already moved the item out of `pending` before the client fails `openEnvelopeArray`. Caller never gets plaintext (design-spec satisfied), but the sealed item may require manual `fail`/`ack` with the matching key. Same trade-off noted in implementer self-review; File-style quarantine is out of Task 5 scope and brief explicitly forbids broker decrypt changes. Acceptable for this task; document for operators if not already in Queue docs (Factory/docs tasks).

2. **Ack / nack / fail seal paths not explicitly tested** — all use the same `sealEnvelopeArray` helper as `dispatch`; only dispatch is asserted for `_enc` on wire. Low risk given shared trait; optional follow-up could seal-assert one lifecycle op.

3. **Socket-specific empty-key / active-key mismatch cases deferred** — ciphertext-with-empty-key and plaintext-with-active-key are covered at `QueueEnvelopeCrypto` / `QueueTransportApiKeyTest` layers, not re-run through Socket wire round-trip. Consistent with Tasks 3–4 review pattern; acceptable for Task 5 brief.

4. **`testWrongKeyOnReceiveFails` asserts exception class only** — does not assert `lastError` text or that returned envelope is null (exception prevents return). Behavior is correct; stronger assertion would aid regression detection.

5. **`testBrokerStoresSealedDataPassThrough` uses fixed listen `tcp://127.0.0.1:9630`** — broker is exercised via in-process `handleRequest`, not a bound socket, so port collision risk is low; dynamic port would be slightly cleaner.

---

### Assessment (Task quality: Approved | Needs fixes)

**Approved**

Task 5 correctly wires Socket client encryption through `QueueTransportApiKey`: seal on all outbound envelope ops, open in `envelopeFromResult`, ErrorCtrl on failure, and broker pass-through unchanged. Tests demonstrate round-trip, wrong-key failure, and sealed wire/storage shape. Minor operational and coverage notes are non-blocking; no Critical or Important defects for this scope.

---

## Spec Checklist (detail)

| Brief step | Status |
|------------|--------|
| Step 1: failing tests (`SocketQueueApiKeyTest`) | ✅ |
| Step 2: RED evidence (`setApiKey` missing) | ✅ (report corroborated) |
| Step 3: trait + seal write paths + `envelopeFromResult` open | ✅ |
| Step 4: Socket suite PASS | ✅ (re-run) |
| Step 5: commit | ✅ skipped per governance |
