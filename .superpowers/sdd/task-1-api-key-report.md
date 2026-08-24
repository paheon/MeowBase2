# Task 1 Report: QueueEnvelopeCrypto

## Status: DONE

## Summary

Implemented `QueueEnvelopeCrypto` — a static helper for AES-256-GCM sealing/opening of queue envelope payload arrays, with empty-key no-op behavior and hard-cut key-change semantics.

## TDD Evidence

### RED (Step 2)

Command:
```
vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php
```

Result: **FAIL** — class not found (expected)

```
Tests: 6, Assertions: 1, Errors: 5, Failures: 1
Error: Class "Paheon\MeowBase2\Queue\QueueEnvelopeCrypto" not found
```

### GREEN (Step 4)

Command:
```
vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php
```

Result: **PASS**

```
OK (6 tests, 9 assertions)
Time: 00:00.106, Memory: 10.00 MB
PHP 8.2.29 / PHPUnit 11.5.56
```

## Files Changed

| File | Action |
|------|--------|
| `meowbase/Queue/QueueEnvelopeCrypto.php` | Created |
| `tests/QueueEnvelopeCryptoTest.php` | Created |

## Implementation Notes

- **Algorithm:** AES-256-GCM via OpenSSL; key derived with `hash('sha256', $apiKey, true)`.
- **Envelope format:** `{ _enc: 'v1', iv, tag, ct }` (base64-encoded binary fields).
- **Empty key:** `seal`/`open` are no-ops; plaintext pass-through.
- **Active key + plaintext:** throws `RuntimeException`.
- **Encrypted data + empty key:** throws `RuntimeException`.
- **Wrong/changed key:** GCM auth failure → `RuntimeException('Queue envelope data open failed')`.

## Test Coverage

| Test | Behavior verified |
|------|-------------------|
| `testEmptyKeySealIsNoOp` | Empty key returns data unchanged |
| `testSealOpenRoundTrip` | Seal → open round-trip; `isEncrypted` / `_enc === 'v1'` |
| `testWrongKeyFails` | Wrong key throws `RuntimeException` |
| `testCiphertextWithEmptyKeyFails` | Encrypted blob + empty key throws |
| `testPlaintextWithActiveKeyFails` | Plaintext + active key throws |
| `testHardCutAfterKeyChange` | Key rotation rejects old ciphertext |

## Self-Review

### Strengths
- Matches brief verbatim; minimal scope for Task 1.
- Uses `JSON_THROW_ON_ERROR` and strict base64 decode (`base64_decode(..., true)`).
- IV length validated (12 bytes for GCM).
- Decrypted payload type-checked (`is_array`).
- Static final class — no state, easy to wire in later transport tasks.

### Concerns (minor, acceptable for Task 1)
- **Key derivation:** SHA-256 of raw API key (per spec); not a KDF — fine for shared-secret transport keys if keys are high-entropy.
- **No AAD:** GCM used without additional authenticated data; envelope metadata (`_enc`, field names) not bound to ciphertext — acceptable for v1 per design.
- **Whitespace-only keys:** `trim()` treats whitespace-only as empty (no-op) — consistent with brief.

### Out of scope (later tasks)
- Trait wiring into File/Keyed/Socket transports
- ErrorCtrl mapping at transport layer
- Integration tests with real queue envelopes

## Commits

None — per governance override (user did not request commit).

## Commands for Verification

```bash
vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php
```
