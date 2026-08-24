# Task 10 Report: Router guides

**Status:** Completed
**Commits:** None (as instructed)
**Verification:**
- [x] Inventoried `Router`, `RouteHandler`, and `RouteException` public APIs.
- [x] Checked config `meowbase-data/config/Router/000-Router.php` and noted the discrepancy in the file comment (`enable`, `routes`) versus actual used keys (`cacheEnable`, `cacheExpire`).
- [x] Cross-linked `[HTML](HTML.md)` in "How it works & when to use".
- [x] English guide created at `docs/user-guide/en/Router.md`.
- [x] Traditional Chinese guide created at `docs/user-guide/zh-Hant/Router.md`.
- [x] All 8 sections correctly populated, following shared templates and global constraints.
- [x] Example code aligns with `demo.php` usage.
- [x] Trait access correctly denoted, and no fake methods (`getLastError`) were invented.

**Concerns / Observations:**
- The configuration file `000-Router.php` contains a comment indicating `enable` and `routes` keys, but the array actually returns `cacheEnable` and `cacheExpire`, which is what the `Router` constructor uses. I added a `WARNING` block in the Config Reference section of both documentation files so users are aware of this discrepancy.
DONE

Post-fix: removed invented getLastError mentions from en/zh Router.md ErrorCtrl notes (controller).
