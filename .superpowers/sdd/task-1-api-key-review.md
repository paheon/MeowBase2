# Task 1 Review: QueueEnvelopeCrypto

**Date:** 2026-08-21  
**Reviewer:** task-scoped gate (read-only)  
**Brief:** `.superpowers/sdd/task-1-api-key-brief.md`  
**Report:** `.superpowers/sdd/task-1-api-key-report.md`  
**Diff:** `.superpowers/sdd/task-1-api-key-review-pkg.txt`

---

### Spec Compliance (✅/❌/⚠️)

**✅ Pass** — implementation and tests match the Task 1 brief and the spec crypto section for this scope.

| Requirement | Verified |
|-------------|----------|
| `QueueEnvelopeCrypto::seal(array, string): array` | ✅ |
| `QueueEnvelopeCrypto::open(array, string): array` | ✅ |
| `QueueEnvelopeCrypto::isEncrypted(array): bool` | ✅ |
| Open failures throw `\RuntimeException` (transport maps later) | ✅ |
| Namespace `Paheon\MeowBase2\Queue` | ✅ |
| AES-256-GCM via OpenSSL | ✅ |
| Key derivation `hash('sha256', $apiKey, true)` | ✅ |
| Wire shape `{ _enc: 'v1', iv, tag, ct }` (base64 binary fields) | ✅ |
| Empty / trimmed-empty `apiKey` → seal/open no-op on plaintext | ✅ |
| Active key + plaintext `data` → open throws | ✅ |
| Encrypted blob + empty key → open throws | ✅ |
| Wrong key / hard cut → open throws; no usable array returned | ✅ |
| API key value never logged or embedded in exception messages | ✅ |
| Scope limited to helper + unit tests (no transport wiring) | ✅ |
| No commit (governance) | ✅ |

Review package contains exactly two new files; working-tree copies match the package byte-for-byte. PHPUnit was **not** re-run (per review instructions); static analysis corroborates the implementer's 6/6 PASS claim.

---

### Strengths

- **Brief-faithful, minimal scope** — only `meowbase/Queue/QueueEnvelopeCrypto.php` and `tests/QueueEnvelopeCryptoTest.php`; no premature transport or ErrorCtrl wiring.
- **Crypto parameters match spec** — 12-byte IV, AES-256-GCM, SHA-256 key derivation, v1 envelope marker.
- **Defensive open path** — strict base64 decode, IV length check, decrypt failure handling, and post-decrypt `is_array` guard prevent returning malformed or `_enc`-shaped business data.
- **Seal path hardening** — checks `openssl_encrypt` / tag generation failure; uses `JSON_THROW_ON_ERROR` on encode.
- **Test matrix covers all brief scenarios** — empty key, round-trip, wrong key, ciphertext without key, plaintext with active key, key rotation (hard cut).
- **Stateless static API** — easy to wire from transport trait in later tasks without hidden state.

---

### Issues (Critical / Important / Minor)

#### Critical

None.

#### Important

None.

#### Minor

1. **No test for malformed encrypted blobs** — missing/invalid `iv`/`tag`/`ct` or bad base64 is handled in code (`Invalid encrypted queue envelope data`) but not covered by tests. Acceptable for Task 1; optional follow-up when transport integration adds failure-path tests.

2. **`json_decode` without `JSON_THROW_ON_ERROR` on open** — malformed JSON after successful GCM decrypt is caught by the `is_array` check. Matches the brief reference implementation; low risk.

3. **`isEncrypted` is marker-only** — arrays with `_enc !== 'v1'` are treated as plaintext (empty key) or “not encrypted” (active key). Consistent with spec (`_enc === 'v1'`); no action required.

4. **Whitespace-only keys** — `trim()` treats whitespace-only as empty (no-op). Consistent with brief; not explicitly tested.

5. **PHPUnit not independently re-run** — acceptance relies on report + static verification. Re-run `vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php` before merge if independent confirmation is required.

---

### Assessment (Task quality: Approved | Needs fixes)

**Approved**

Task 1 delivers a correct, spec-aligned crypto helper with the exact API and behavior contract required for downstream transport tasks. Implementation quality is solid for v1 scope; minor test gaps are non-blocking.

---

## Spec Checklist (detail)

| Spec rule (crypto section) | Implementation |
|----------------------------|----------------|
| Empty key: seal no-op | `trim($apiKey) === ''` → return `$data` |
| Empty key: open plaintext only | Return `$data` when not encrypted |
| Empty key + `_enc` present | `RuntimeException('Encrypted queue envelope data requires apiKey')` |
| Active key: require `_enc === 'v1'` | `isEncrypted()` + throw if plaintext |
| Wrong key / corrupt blob | GCM auth failure → `RuntimeException('Queue envelope data open failed')` or invalid-field throw |
| Hard cut after key change | Same as wrong key (by design) |
| Handlers must not receive `_enc` blobs | Enforced at transport layer (later tasks); helper returns plaintext array on success |
