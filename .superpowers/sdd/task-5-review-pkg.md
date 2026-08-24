# Task 5 Review Package — Cache (en + zh-Hant)

**Reviewed:** 2026-08-07  
**Guides:** `docs/user-guide/en/Cache.md`, `docs/user-guide/zh-Hant/Cache.md`  
**Sources spot-checked:** `meowbase/Cache/Cache.php`, `meowbase/Cache/CacheFactory.php`, `meowbase-data/config/Cache/000-Cache.php`, `demo.php`, `tests/CacheTest.php`  
**Spec:** `docs/superpowers/specs/2026-08-07-user-guide-design.md`

---

## Verdict

| Item | Result |
|------|--------|
| **Spec compliance** | ❌ |
| **Approval** | **Needs fixes** |

---

## Checklist (shared template)

| # | Check | en | zh-Hant |
|---|-------|----|---------|
| 1 | All 8 sections; Config Reference last | ✅ | ✅ |
| 2 | Top language counterpart link | ✅ | ✅ |
| 3 | Named public API members exist in PHP sources | ✅ | ✅ |
| 4 | Config keys match `000-Cache.php` (top-level + adapterList) | ✅ | ✅ |
| 5 | Example code uses real, correct APIs | ❌ | ❌ |
| 6 | Parallel zh-Hant headings; English identifiers retained | ✅ | ✅ |

---

## Critical

1. **`isHit()` example is wrong — always misses cache**  
   - `docs/user-guide/en/Cache.md:44` — `if ($cache->isHit())` after `findItem($key)`  
   - `docs/user-guide/zh-Hant/Cache.md:44` — same pattern  
   - `meowbase/Cache/Cache.php:168-169` — `isHit()` returns `null` when `$key` is `null` (does **not** inspect the active item)  
   - `demo.php:1307`, `tests/CacheTest.php:68` — correct usage is `isHit($key)`  
   - **Fix:** Use `isHit($key)`, or check the `CacheItem` returned by `findItem()` (e.g. `$item?->isHit()`).

2. **Common members + API table misdescribe `isHit()`**  
   - `docs/user-guide/en/Cache.md:88` — “Checks if the active item was found” (no-key form)  
   - `docs/user-guide/en/Cache.md:120` — “loads key if provided” implies optional key checks current item  
   - `docs/user-guide/zh-Hant/Cache.md:88`, `:120` — same issues  
   - `meowbase/Cache/Cache.php:168-177` — key is **required** for a boolean result; null key → `null`  
   - **Fix:** Document that callers must pass `$key` (or use `isHitBySafeKey()`); note `null` means disabled/invalid, not a miss.

---

## Important

1. **Missing cross-link to CachedDB (spec §4 writing rules)**  
   - `docs/user-guide/en/Cache.md` — no link to `CachedDB.md`  
   - `docs/user-guide/zh-Hant/Cache.md` — same  
   - Spec calls for Cache ↔ CachedDB cross-links when helpful.

2. **`getKey()` described as “raw key”**  
   - `docs/user-guide/en/Cache.md:110`, `zh-Hant/Cache.md:110`  
   - `meowbase/Cache/Cache.php:66-68` — returns `$this->item->getKey()` (safe MD5 pool key after `safeKey()`, not the caller’s original key).

3. **Adapter fallback not documented**  
   - `meowbase/Cache/CacheFactory.php:84-87`, `:119-120`, `:150-151` — invalid/missing Redis or Memcached DSN silently falls back to filesystem adapter.  
   - Operators may believe they are on Redis/Memcached when they are on files.

4. **Incomplete Redis config reference**  
   - `meowbase/Cache/CacheFactory.php:295-315` — reads top-level `dbindex`, `redis_cluster`, `redis_sentinel` on the redis adapter block (in addition to `servers` / `connectionOptions`).  
   - Guides only list `namespace`, `servers`, `connectionOptions` (`en/Cache.md:167-170`, `zh-Hant/Cache.md:167-170`).

5. **PropertyCtrl public API omitted (inconsistent with Core / Trait guides)**  
   - `meowbase/Cache/Cache.php:21` — uses `PropertyCtrl`; public `__get` / `__set`, `massGetter`, etc. exist on the class.  
   - Not required for minimal pass, but Core guide documents inherited trait APIs; consider a short “Inherited from PropertyCtrl” note or link to `Trait.md`.

---

## What passed

- Section order and bilingual pairing match the approved template.
- Public API table entries map to real `Cache` / `CacheFactory` members (no invented methods).
- Top-level config keys and `adapterList` sub-keys align with `meowbase-data/config/Cache/000-Cache.php`.
- Examples otherwise use valid fluent methods (`findItem`, `set`, `tag`, `expiresAfter`, `save`, `delItem`, `delItemByTag`, `clearSite`, deferred `save` + `commit`).
- `clone` guidance for concurrent item state matches the active-record design.

---

## Reviewer instructions (for fix pass)

1. Fix Example 1 and Common members / API row for `isHit()` in **both** languages.  
2. Add CachedDB cross-link in Design Philosophy or Usage.  
3. Clarify `getKey()` returns the pool (hashed) key.  
4. Optionally document Redis/Memcached → filesystem fallback and extra redis config keys.
