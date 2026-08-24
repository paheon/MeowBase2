# Task 5 Report: Wire SocketQueueTransport with API key encryption

## Status: DONE

## Summary

Wired `QueueTransportApiKey` into `SocketQueueTransport`: outbound `envelope` payloads are sealed before wire send; inbound envelopes are opened in `envelopeFromResult` before `createFromArray`. Socket broker remains unchanged pass-through (stores/returns sealed `data` as-is).

## TDD Evidence

### RED (Step 2)

Command:
```
vendor/bin/phpunit tests/SocketQueueApiKeyTest.php
```

Result: **FAIL** (expected — `setApiKey` missing)

```
Error: Call to undefined method Paheon\MeowBase2\Queue\Transport\SocketQueueTransport::setApiKey()
ERRORS! Tests: 3, Assertions: 0, Errors: 3.
```

### GREEN (Step 4)

Command:
```
vendor/bin/phpunit tests/SocketQueueApiKeyTest.php tests/SocketQueueTransportTest.php tests/SocketQueueBrokerPersistenceTest.php tests/SocketQueueSnapshotTest.php
```

Result: **PASS**

```
OK (23 tests, 59 assertions)
Time: 00:07.424, Memory: 10.00 MB
PHP 8.2.29 / PHPUnit 11.5.56
```

## Files Changed

| File | Action |
|------|--------|
| `meowbase/Queue/Transport/SocketQueueTransport.php` | Modified |
| `tests/SocketQueueApiKeyTest.php` | Created |

## Implementation Notes

- **Trait:** `use QueueTransportApiKey;` on `SocketQueueTransport`.
- **Write paths:** `dispatch` / `ack` / `nack` / `fail` seal via `sealEnvelopeArray($envelope->toArray())` before `call()`.
- **`envelopeFromResult`:** `openEnvelopeArray($data)` then `QueueEnvelope::createFromArray`.
- **Broker:** not modified — sealed `_enc` payloads pass through Memory backend unchanged.
- **Empty default `apiKey`:** seal/open no-op — existing Socket suite still green.

## Test Coverage

| Test | Behavior verified |
|------|-------------------|
| `testRoundTripWithApiKey` | real broker process; same key dispatch→receive returns plaintext |
| `testWrongKeyOnReceiveFails` | writer/reader different keys → `RuntimeException` on receive |
| `testBrokerStoresSealedDataPassThrough` | sealed `_enc` on outbound frame; broker returns sealed data unchanged |
| Existing Socket transport/broker/snapshot | empty-key path OK |

## Self-Review

### Strengths
- Matches brief; broker decrypt left untouched.
- Real TCP broker helpers reused from `SocketQueueTransportTest`.
- Empty-key path keeps prior Socket suite green.

### Concerns (minor)
- **Decrypt failure on receive** leaves sealed message in broker processing (no File-style quarantine) — client throws; message may need manual fail/ack with matching key.
- **`testBrokerStoresSealedDataPassThrough`** uses a thin `call()` test double for outbound seal assert; round-trip coverage still uses real broker process.

### Out of scope (later tasks)
- Factory / config-driven `apiKey` from queue settings

## Commits

None — per governance (do not commit).

## Commands for Verification

```bash
vendor/bin/phpunit tests/SocketQueueApiKeyTest.php tests/SocketQueueTransportTest.php tests/SocketQueueBrokerPersistenceTest.php tests/SocketQueueSnapshotTest.php
```
