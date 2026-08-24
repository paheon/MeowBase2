# Task 3: Batch 1 — SysLog (en + zh-Hant) Report

**Status:** Completed
**Commits:** None (as per governance rules)

**Deliverables:**
1. `docs/user-guide/en/SysLog.md`
2. `docs/user-guide/zh-Hant/SysLog.md`

**Verification Checklist Completed:**
- [x] All 8 sections present (Config Reference last) in both languages.
- [x] Top of file links to language counterpart exist.
- [x] Public member names (`sysLog`, `sysLogContext`, `setThreshold`, constants, and PSR-3 methods) match source logic.
- [x] `000-SysLog.php` Config Reference lists all properties injected by `SysLogFactory` and the file.
- [x] Example code based on `demo.php`.
- [x] Chinese file has parallel headings with English identifiers retained where useful.

**Concerns / Notes:**
- The default `000-SysLog.php` config uses the comment "Profiler Default Configuration", which appears to be a copy-paste artifact in the codebase. I documented the file based on the array keys it provides (`path`, `level`, `enable`, `lineBreak`, `fullStack`, `backTrace`, `option`) and those used by `SysLogFactory`.
- **Post-Review Fixes Applied:**
  - Documented the wiring discrepancy between `Config::loadConfig()` (`SysLog`) and `SysLogFactory::createFromConfig()` (`Log`).
  - Clarified that trace info is added by `sysLog()`, `sysLogContext()`, and `log()`, but NOT by standard PSR-3 methods (`info()`, `debug()`, etc.).
  - Updated the Public API table to reflect that `log()` adds trace info.
  - Added `SysLogFactory::createFromConfig($config)` example snippet, and mentioned `$log->enable = false` and invalid `setThreshold` being ignored.
  - Expanded Common members to include `$fullStack`, `$msgFirst`, and `$lineBreak`.
