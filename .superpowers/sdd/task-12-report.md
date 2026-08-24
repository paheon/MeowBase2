# Task 12 Report

**Status:** Completed
**Commits:** None (as requested)
**Verify:**
- Read `quality-lessons.md`.
- Inventoried public members of `meowbase/Model/Model.php` (`__construct` and `run`).
- Did not invent `getLastError`.
- Used exactly 8 `##` sections (counting `# Title` as 1 and 7 `##` sections, matching other guides).
- Merged traits into Public API Reference as `####`.
- Explicitly stated no dedicated config.
- Matched `demo.php` usage (returning `new Model($this->meow)` from `RouteHandler`).
- Cross-linked `Router` and `HTML`.
- Created `docs/user-guide/en/Model.md` and `docs/user-guide/zh-Hant/Model.md`.
**Concerns:** None.
**Report Path:** `.superpowers/sdd/task-12-report.md`

---

## Fix pass (Critical + Important)

**Status:** Completed  
**Commits:** None (as requested)

**Fixes applied (en + zh-Hant `Model.md`):**

1. **Critical:** Documented that `MeowBase::run()` does **not** auto-invoke `model->run()` (line commented out in source); app must call `$meow->model->run()` explicitly, e.g. via `onBeforeRunModel` listener.
2. **Important:** Moved `$lastError` note from PropertyCtrl trait row to ErrorCtrl class footnote (Router pattern); no `getLastError` invented.
3. **Usage:** Subclass example now uses `parent::run()`; Examples section aligned with `DemoEchoRouteHandler` from `demo.php`.
