# Task 4 Report: Wire AbstractKeyedQueueTransport with API key encryption

## Status: DONE

## Summary

Wired `QueueTransportApiKey` into `AbstractKeyedQueueTransport`: envelope `data` is sealed on dispatch/nack/fail writes and opened in `recordToEnvelope`. Decrypt failures quarantine the store record to `failed` (cleartext `id` + reason stamps) then rethrow — callers never get `_enc` payloads.

## TDD Evidence

### RED (Step 2)

Command:
```
vendor/bin/phpunit tests/KeyedQueueTransportTest.php --filter "testApiKey"
```

Result: **FAIL** (expected — `setApiKey` missing)

```
Error: Call to undefined method Paheon\MeowBase2\Queue\Transport\AbstractKeyedQueueTransport::setApiKey()
ERRORS! Tests: 2, Assertions: 0, Errors: 2.
```

### GREEN (Step 4)

Command:
```
vendor/bin/phpunit tests/KeyedQueueTransportTest.php tests/ApcuQueueTransportTest.php tests/MemcachedQueueTransportTest.php tests/RedisQueueTransportTest.php
```

Result: **PASS** (backend extension tests skipped as available)

```
OK, but some tests were skipped!
Tests: 24, Assertions: 44, Skipped: 7.
Time: 00:00.232, Memory: 10.00 MB
PHP 8.2.29 / PHPUnit 11.5.56
```

## Files Changed

| File | Action |
|------|--------|
| `meowbase/Queue/Transport/AbstractKeyedQueueTransport.php` | Modified |
| `tests/KeyedQueueTransportTest.php` | Modified |

## Implementation Notes

- **Trait:** `use QueueTransportApiKey;` on `AbstractKeyedQueueTransport`.
- **Write paths:** `dispatch` / `nack` / `fail` seal via `sealEnvelopeArray($envelope->toArray())` before `saveRecord`.
- **`recordToEnvelope($record, $channel)`:** opens via `openEnvelopeArray`; on failure reads cleartext `envelope.id`, calls `quarantineDecryptFailure`, rethrows.
- **`quarantineDecryptFailure`:** keeps sealed envelope payload, stamps `error`/`failedAt`, sets status `failed`, removes from pending list, pushes failed list, drops corr index if present.
- **Empty default `apiKey`:** seal/open no-op — existing Keyed tests unchanged.
- **Out of scope:** Socket / Factory not wired; File left untouched.

## Test Coverage

| Test | Behavior verified |
|------|-------------------|
| `testApiKeyEncryptsStoredData` | receive returns plaintext; store `msgKey` has `data._enc === 'v1'` |
| `testApiKeyWrongKeyOnReceiveFails` | two transports, shared store+prefix, wrong key → `RuntimeException` |
| Existing Keyed + Apcu/Memcached/Redis | empty key path / skips OK |

## Self-Review

### Strengths
- Matches brief; wrong-key uses shared `InMemoryQueueKeyStore` + same prefix.
- Decrypt quarantine mirrors File’s “do not return ciphertext” rule for keyed stores.
- Empty-key path keeps prior Keyed suite green.

### Concerns (minor)
- **`findPendingId` decrypt failure** quarantines and throws while scanning pending (same trade-off as File peek quarantine).
- **Quarantine keeps sealed `data`** and only adds stamps — cannot re-seal plaintext after failed open (intentional).

### Out of scope (later tasks)
- Socket / Factory apiKey wiring
- Config-driven `apiKey` from queue settings

## Commits

None — per governance (do not commit).

## Commands for Verification

```bash
vendor/bin/phpunit tests/KeyedQueueTransportTest.php tests/ApcuQueueTransportTest.php tests/MemcachedQueueTransportTest.php tests/RedisQueueTransportTest.php
```
