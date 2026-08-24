# Task 2 Report: QueueTransportApiKey

## Status: DONE

## Summary

Implemented `QueueTransportApiKey` — a transport mixin that stores a trimmed API key and delegates envelope `data` seal/open to `QueueEnvelopeCrypto`, mapping crypto failures through host `ErrorCtrl`.

## TDD Evidence

### RED (Step 2)

Command:
```
vendor/bin/phpunit tests/QueueTransportApiKeyTest.php
```

Result: **FAIL** — trait not found (expected)

```
Fatal error: Trait "Paheon\MeowBase2\Queue\Transport\QueueTransportApiKey" not found
```

### GREEN (Step 4)

Command:
```
vendor/bin/phpunit tests/QueueTransportApiKeyTest.php tests/QueueEnvelopeCryptoTest.php
```

Result: **PASS**

```
OK (8 tests, 13 assertions)
Time: 00:00.026, Memory: 10.00 MB
PHP 8.2.29 / PHPUnit 11.5.56
```

## Files Changed

| File | Action |
|------|--------|
| `meowbase/Queue/Transport/QueueTransportApiKey.php` | Created |
| `tests/QueueTransportApiKeyTest.php` | Created |

## Implementation Notes

- **Public API:** `getApiKey()` / `setApiKey(string)` — key trimmed on set.
- **Protected helpers:** `sealEnvelopeArray()` / `openEnvelopeArray()` operate on full envelope arrays; only `data` is encrypted.
- **Non-array `data` on open:** sets `lastError`, throws via `ErrorCtrl::throwException`.
- **Crypto errors:** caught `RuntimeException` from `QueueEnvelopeCrypto::open`, re-thrown through `ErrorCtrl`.
- **Host requirement:** consuming class must `use ErrorCtrl` (provides `$lastError`, `$exceptionClass`, `throwException`).
- **Out of scope:** no wiring into File/Socket/Keyed transports (later tasks).

## Test Coverage

| Test | Behavior verified |
|------|-------------------|
| `testSetGetAndSealOpenViaTrait` | set/get round-trip; seal→open preserves payload and envelope fields |
| `testOpenWrongKeyThrows` | key change after seal throws `RuntimeException` |

## Self-Review

### Strengths
- Matches brief verbatim; minimal scope for Task 2.
- Reuses Task 1 `QueueEnvelopeCrypto` without modification.
- Anonymous-class stub test validates trait in isolation without transport dependencies.
- Error paths route through `ErrorCtrl` per transport conventions.

### Concerns (minor, acceptable for Task 2)
- **Non-array `data` on seal:** coerced to `[]` rather than error — per brief; may mask bad input until open on another side.
- **Trait property collision:** `$apiKey` could conflict if host already defines it — acceptable until transport wiring clarifies layout.
- **PHPUnit warning:** `use RuntimeException` in test file triggers harmless "non-compound name" notice on PHP 8.2 — same as brief sample.

### Out of scope (later tasks)
- Integrate trait into File/Keyed/Socket transports
- Config-driven `apiKey` from queue settings
- End-to-end queue dispatch/consume with encrypted envelopes

## Commits

None — per governance override (user did not request commit).

## Commands for Verification

```bash
vendor/bin/phpunit tests/QueueTransportApiKeyTest.php tests/QueueEnvelopeCryptoTest.php
```
