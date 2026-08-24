# Task 3 Report: Wire FileQueueTransport with API key encryption

## Status: DONE

## Summary

Wired `QueueTransportApiKey` into `FileQueueTransport`: envelope `data` is sealed on write and opened on receive. Decrypt failures quarantine the JSON into `failed-<channel>/`, set `lastError` via ErrorCtrl, and throw — callers never get `_enc` payloads.

## TDD Evidence

### RED (Step 2)

Command:
```
vendor/bin/phpunit tests/FileQueueApiKeyTest.php
```

Result: **FAIL** (expected — `setApiKey` missing)

```
Error: Call to undefined method Paheon\MeowBase2\Queue\Transport\FileQueueTransport::setApiKey()
ERRORS! Tests: 2, Assertions: 0, Errors: 2.
```

### GREEN (Step 4)

Command:
```
vendor/bin/phpunit tests/FileQueueApiKeyTest.php tests/QueueTest.php
```

Result: **PASS**

```
OK (26 tests, 83 assertions)
Time: 00:00.266, Memory: 10.00 MB
PHP 8.2.29 / PHPUnit 11.5.56
```

## Files Changed

| File | Action |
|------|--------|
| `meowbase/Queue/Transport/FileQueueTransport.php` | Modified |
| `tests/FileQueueApiKeyTest.php` | Created |

## Implementation Notes

- **Trait:** `use QueueTransportApiKey;` on `FileQueueTransport`.
- **`writeJson`:** seals via `sealEnvelopeArray($envelope->toArray())` before encode; `json_encode` failure routes through ErrorCtrl.
- **`loadEnvelopeFromPath`:** `readJson` → `openEnvelopeArray`; on open failure rename to `failed-<channel>/<id>.json`, rethrow; then `createFromArray` or ErrorCtrl throw.
- **`receive` / `receiveById`:** all former `createFromArray($this->readJson(...))` paths use `loadEnvelopeFromPath`.
- **`nack` / `fail`:** already call `writeJson` (re-seal on rewrite).
- **Empty default `apiKey`:** plaintext path unchanged — existing `QueueTest` File cases still pass.
- **Out of scope:** AbstractKeyed / Socket not wired.

## Test Coverage

| Test | Behavior verified |
|------|-------------------|
| `testRoundTripWithApiKey` | receive returns plaintext; on-disk processing JSON has `data._enc === 'v1'` |
| `testHardCutPreventsReceive` | key change after dispatch → `RuntimeException` on receive |
| Existing `QueueTest` | File transport with empty default key still OK |

## Self-Review

### Strengths
- Matches brief; decrypt-failure quarantine implemented.
- Existing File tests green with empty key (seal/open no-op).
- Recursive temp cleanup copied from `QueueTest::removeDirectory`.

### Concerns (minor)
- **`receiveById` peeks pending** with `loadEnvelopeFromPath`: decrypt failure on a pending peek also moves that file to `failed-<channel>/` and throws (broader than “after processing” wording, but consistent quarantine).
- **No dedicated assert** that hard-cut leaves the file under `failed-request/` (behavior present; test only expects exception).

### Out of scope (later tasks)
- AbstractKeyed / Socket apiKey wiring
- Config-driven `apiKey` from queue settings

## Commits

None — per governance (do not commit).

## Commands for Verification

```bash
vendor/bin/phpunit tests/FileQueueApiKeyTest.php tests/QueueTest.php
```
