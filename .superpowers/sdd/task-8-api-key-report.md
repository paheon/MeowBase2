# Task 8 Report: Full verification — Queue transport API key

## Status: PASS

## Summary

Focused PHPUnit suite for Queue transport `apiKey` completed with **no failures**. Spec coverage checklist rows all **PASS**. No commit (per brief).

## Step 1: Focused suite

**Command** (cwd: repo root):

```
vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php tests/QueueTransportApiKeyTest.php tests/FileQueueApiKeyTest.php tests/KeyedQueueTransportTest.php tests/QueueFactoryTransportTest.php tests/QueueTest.php tests/SocketQueueTransportTest.php tests/SocketQueueApiKeyTest.php
```

**Result:** exit code **0**

| Metric | Value |
|--------|-------|
| Tests | 67 |
| Assertions | 174 |
| Failures | 0 |
| Errors | 0 |
| Skipped | 3 |

**Included:** `tests/SocketQueueApiKeyTest.php` (exists).

**Skipped (env / extension availability — not failures):**

1. `QueueFactoryTransportTest::testRedisWithoutServersThrows` — No Redis client
2. `QueueFactoryTransportTest::testMemcachedWithoutExtensionThrows` — Memcached extension is loaded
3. `QueueFactoryTransportTest::testFactoryCreatesRedisWhenAvailable` — No Redis client

**Note:** PHP Warning on load of `tests/QueueTransportApiKeyTest.php` (`use RuntimeException` has no effect) — does not fail the suite.

## Step 2: Spec coverage checklist

| Spec requirement | Task | Result |
|------------------|------|--------|
| AES-256-GCM + `_enc` v1 | 1 | **PASS** — `QueueEnvelopeCrypto` + `QueueEnvelopeCryptoTest` |
| Empty key off | 1–3 | **PASS** — empty key no-op seal; encrypted + empty key fails open |
| Payload `data` only | 1–5 | **PASS** — trait seals/opens `data` only |
| Hard cut | 1, 3, 4 | **PASS** — wrong/changed key fails open (crypto + File/Keyed/Socket tests) |
| File / Keyed / Socket | 3–5 | **PASS** — File/Keyed/Socket API key + transport tests green |
| Memory excluded | 6 | **PASS** — `MemoryQueueTransport` has no apiKey/Crypto usage |
| Config + factory | 6 | **PASS** — `apiKey` in `000-Queue.php`; `QueueFactory` applies via `setApiKey`; `testFactoryAppliesFileApiKey` |
| Runtime setApiKey | 2 | **PASS** — trait `getApiKey`/`setApiKey` + `QueueTransportApiKeyTest` |
| Docs | 7 | **PASS** — en + zh-Hant Queue user guides document apiKey |
| No key logging | 7 + code review | **PASS** — no `SysLog` of apiKey in Queue sources; docs say do not log key |

## Step 3: Feature file inventory

See also: `.superpowers/sdd/task-8-api-key-file-list.txt`

### Created

| File | Role |
|------|------|
| `meowbase/Queue/QueueEnvelopeCrypto.php` | AES-256-GCM seal/open |
| `meowbase/Queue/Transport/QueueTransportApiKey.php` | Trait: get/setApiKey, seal/open envelope array |
| `tests/QueueEnvelopeCryptoTest.php` | Crypto unit tests |
| `tests/QueueTransportApiKeyTest.php` | Trait unit tests |
| `tests/FileQueueApiKeyTest.php` | File transport apiKey |
| `tests/SocketQueueApiKeyTest.php` | Socket client apiKey + broker pass-through |
| `docs/superpowers/specs/2026-08-21-queue-transport-api-key-design.md` | Design spec |
| `docs/superpowers/plans/2026-08-21-queue-transport-api-key.md` | Implementation plan |

### Modified (feature touchpoints)

| File | Role |
|------|------|
| `meowbase/Queue/Transport/FileQueueTransport.php` | Uses trait; seal on write; open on read |
| `meowbase/Queue/Transport/AbstractKeyedQueueTransport.php` | Uses trait; seal on save; open in recordToEnvelope |
| `meowbase/Queue/Transport/SocketQueueTransport.php` | Uses trait; seal outbound; open inbound |
| `meowbase/Queue/QueueFactory.php` | Applies `driverList[..]['apiKey']` via `setApiKey` |
| `meowbase-data/config/Queue/000-Queue.php` | `'apiKey' => ''` on shared drivers |
| `docs/user-guide/en/Queue.md` | apiKey docs |
| `docs/user-guide/zh-Hant/Queue.md` | apiKey docs |
| `tests/KeyedQueueTransportTest.php` | Keyed apiKey cases |
| `tests/QueueFactoryTransportTest.php` | Factory applies file apiKey |
| `tests/QueueTest.php` | Existing suite (still green) |
| `tests/SocketQueueTransportTest.php` | Existing socket suite (still green) |

### Explicitly unchanged / excluded

| File | Note |
|------|------|
| `meowbase/Queue/Transport/MemoryQueueTransport.php` | No apiKey (by design) |
| `meowbase/Queue/Transport/SocketQueueBroker.php` | Pass-through sealed envelopes (no decrypt) |

## Commits

None — per task brief / governance.

## Concerns

- Three factory tests skip when Redis client missing / Memcached extension present — expected env gating, not product failures.
- Harmless PHP warning: unused `use RuntimeException` in `tests/QueueTransportApiKeyTest.php`.

---

## Final-review Should-Fix pass (2026-08-21)

### Status: PASS

### Fixes

1. **File `receiveById` scan** (`FileQueueTransport`): Match on cleartext `id` / `stamps.correlationId` (and basename) without decrypting; decrypt once after claim. Reuses scan JSON when already read to avoid double-open. Wrong-key decoys are no longer opened/quarantined during scan.
2. **Keyed `findPendingId`** (`AbstractKeyedQueueTransport`): Cleartext metadata match only — no `recordToEnvelope` / decrypt / quarantine while scanning.
3. **Socket decrypt-fail leak** (`SocketQueueTransport`): On client open/decrypt failure after broker receive, send `fail` with the sealed wire envelope (best-effort) before rethrowing, so the message leaves `processing`.

Memory transport unchanged. Encryption semantics unchanged (handlers still never see `_enc` as business data).

### Regression tests added

- `FileQueueApiKeyTest::testReceiveByIdSkipsWrongKeyWhileScanning`
- `KeyedQueueTransportTest::testFindPendingIdSkipsWrongKeyWithoutHalting`
- `SocketQueueApiKeyTest::testDecryptFailSendsFailToBroker`

### Re-run covering suite

```
vendor/bin/phpunit tests/FileQueueApiKeyTest.php tests/KeyedQueueTransportTest.php tests/SocketQueueApiKeyTest.php tests/SocketQueueTransportTest.php tests/QueueTest.php
```

| Metric | Value |
|--------|-------|
| Tests | 53 |
| Assertions | 164 |
| Result | OK (exit 0) |
| Failures / Errors | 0 |

### Concerns

- Socket fail-on-decrypt is best-effort: if the follow-up `fail` RPC itself fails, the original decrypt exception is still thrown (message may remain in processing until manual recovery).
- No commit (per brief).
