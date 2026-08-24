# Task 5 Report: Batch 2 — Cache (en + zh-Hant)

**Date:** 2026-08-07  
**Status:** Written — **review: Needs fixes**  
**Commits:** None (per global constraints)

---

## Deliverables

| File | Status |
|------|--------|
| `docs/user-guide/en/Cache.md` | Created (171 lines) |
| `docs/user-guide/zh-Hant/Cache.md` | Created (171 lines) |

---

## Review summary

| Item | Result |
|------|--------|
| **Spec (`2026-08-07-user-guide-design.md`)** | ❌ |
| **Approval** | **Needs fixes** |

Review package: `.superpowers/sdd/task-5-review-pkg.md`

---

## Verification checklist

| # | Check | Result |
|---|-------|--------|
| 1 | All 8 sections present (Config Reference last) | ✅ both |
| 2 | Language counterpart links at top | ✅ both |
| 3 | Public API table members exist in `Cache.php` / `CacheFactory.php` | ✅ |
| 4 | Config keys match `000-Cache.php` | ✅ (top-level + adapterList; optional redis cluster keys under-documented) |
| 5 | Examples use real, correct methods | ❌ see Critical |
| 6 | zh-Hant parallel headings; English identifiers retained | ✅ |

---

## Critical (must fix)

| Issue | Guide location | Source |
|-------|----------------|--------|
| Example calls `isHit()` with no key after `findItem()` — always gets `null`, never reads cache | `en/Cache.md:44`, `zh-Hant/Cache.md:44` | `Cache.php:168-169`; `demo.php:1307` |
| Common members / API text imply no-key `isHit()` checks active item | `en/Cache.md:88`, `:120`; `zh-Hant/Cache.md:88`, `:120` | `Cache.php:168-177` |

---

## Important (should fix)

| Issue | Guide location | Source |
|-------|----------------|--------|
| No cross-link to CachedDB | both guides (Usage / Design) | spec §4 |
| `getKey()` labeled “raw key” | `en/Cache.md:110`, `zh-Hant/Cache.md:110` | `Cache.php:66-68` |
| Redis/Memcached DSN failure → filesystem fallback not mentioned | Usage or Config Reference | `CacheFactory.php:84-87`, `:119-120`, `:150-151` |
| Redis `dbindex` / `redis_cluster` / `redis_sentinel` config keys omitted | `en/Cache.md:167-170` | `CacheFactory.php:295-315` |
| PropertyCtrl inherited public API not noted (optional; parity with Core) | Public API section | `Cache.php:21`, `Trait/PropertyCtrl.php` |

---

## Notes

- Prior self-review (“API mapping aligns perfectly”) was incorrect for `isHit()` semantics; tests and `demo.php` consistently pass `$key`.
- Structure, config table, and factory wiring documentation are otherwise solid.

---

## Next steps

Apply Critical fixes in both languages, then Important items, and re-run this checklist before marking Approved.

---

## DONE Summary
- **Critical 1:** Fixed `isHit()` to `isHit($key)` in examples and updated Common members / API wording to clarify it requires a key and automatically loads the item.
- **Important 2:** Added cross-link to `CachedDB.md` in the "When to use" / "應用場景" sections.
- **Important 3:** Updated `getKey()` description to state it returns the hashed/safe key, not the raw key.
- **Important 4:** Added a note in the Config Reference section about the factory falling back to the `files` adapter if Redis/Memcached DSN building fails.
- **Important 5:** Added `dbindex`, `redis_cluster`, and `redis_sentinel` to the Redis Config Reference.
- **Important 6:** Added a note in the "When to use" / "應用場景" section mentioning the inheritance from `PropertyCtrl` to prevent dynamic property creation.
- **Verification:** Verified all changes against `Cache.php` and `CacheFactory.php`. No commits were made.