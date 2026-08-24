# Queue Transport API Key — Should-Fix Re-Review

**Date:** 2026-08-21  
**Scope:** Re-review of the three **Minor (Should-Fix)** items from `final-api-key-review.md` only.  
**Fix source:** `task-8-api-key-report.md` (appended section) + code inspection.

---

## Spec Compliance — Should-Fix Items

| # | Original finding | Fix location | Verdict | Notes |
|---|------------------|--------------|---------|-------|
| 1 | File `receiveById` quarantine & double-open during scan | `FileQueueTransport::receiveById()` | **PASS** | Scan uses `readJson()` + `envelopeArrayMatchesId()` on cleartext `id` / `stamps.correlationId` (and basename shortcut). No `openEnvelopeArray()` during scan, so wrong-key decoys are not quarantined. After claim, decrypt runs once via `envelopeFromArrayPayload()` reusing cached scan JSON when available; basename match path uses a single `loadEnvelopeFromPath()`. |
| 2 | Keyed `findPendingId` scan quarantine | `AbstractKeyedQueueTransport::findPendingId()` | **PASS** | Scan reads `$record['envelope']` metadata only (`id`, `stamps.correlationId`). Does not call `recordToEnvelope()` / `openEnvelopeArray()`. Decrypt/quarantine remains in `recordToEnvelope()` for post-claim paths only. |
| 3 | Socket decrypt-fail leak in `processing` | `SocketQueueTransport::envelopeFromResult()` | **PASS** | On `openEnvelopeArray()` failure, client sends broker `fail` with the sealed wire envelope (`$data`) and reason, then rethrows. Applies to both `receive()` and `receiveById()` (shared helper). Matches required fail-before-throw semantics. |

**Overall Should-Fix compliance:** **3 / 3 PASS**

---

## Code Evidence (summary)

### 1. File `receiveById`

- Cleartext match helper: `envelopeArrayMatchesId()` (lines 292–302).
- Scan loop: skip decrypt when `$basenameId !== $id`; only JSON-read for metadata match (lines 127–133).
- Single decrypt after rename: reuse `$cached` or one `loadEnvelopeFromPath()` (lines 141–146).

### 2. Keyed `findPendingId`

- Inline cleartext checks on `$payload['id']` and `$payload['stamps']['correlationId']` (lines 305–316).
- Comment explicitly documents no decrypt/quarantine while scanning.

### 3. Socket decrypt-fail cleanup

- `envelopeFromResult()` try/catch around `openEnvelopeArray()` (lines 345–360).
- Best-effort `fail` RPC with sealed envelope before rethrow; nested catch swallows secondary RPC errors.

---

## Regression Tests

| Test | Covers |
|------|--------|
| `FileQueueApiKeyTest::testReceiveByIdSkipsWrongKeyWhileScanning` | Wrong-key decoy stays in `pending-response`, target received by correlationId |
| `KeyedQueueTransportTest::testFindPendingIdSkipsWrongKeyWithoutHalting` | Wrong-key decoy stays `pending`, scan completes to correct message |
| `SocketQueueApiKeyTest::testDecryptFailSendsFailToBroker` | Decrypt throws; `fail` op sent with sealed envelope id |

Task 8 re-run: 53 tests, 164 assertions, exit 0 (per fix report).

---

## Remaining Issues

### Should-Fix (from original review)

**None.** All three addressed in code and covered by regression tests.

### Residual / Optional (unchanged from prior review)

1. **Socket fail-on-decrypt is best-effort** — If the follow-up `fail` RPC fails, the decrypt exception still propagates and the message may remain in broker `processing` until manual recovery. Acceptable documented limitation; not a blocker for the Should-Fix scope.
2. **Optional:** Factory tests only assert `apiKey` on `DRIVER_FILE` (`QueueFactoryTransportTest`).
3. **Optional:** User-guide `Queue.md` has no concrete `apiKey` code demo (en + zh-Hant).

### Observations (not regressions)

- File quarantine on decrypt failure after **claim** (target message with wrong key) is intentional and unchanged.
- Encryption semantics unchanged: only `data` sealed; `id` / stamps remain cleartext for routing.

---

## Assessment

**Approved**

The Should-Fix patches fully address scan-time quarantine/double-open (File + Keyed) and broker processing leak on client decrypt failure (Socket). Regression tests validate the three scenarios. Optional items from the original review remain non-blocking.
