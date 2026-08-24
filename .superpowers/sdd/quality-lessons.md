# Quality lessons for MeowBase2 user-guide implementers

Apply on every guide task:

1. Inventory public members from PHP source BEFORE writing. Never invent methods (e.g. getLastError).
2. Trait inheritance: only list real public members from traits the class `use`s; link Trait.md; protected props via PropertyCtrl __get may be noted as access pattern, not as public methods.
3. Config: document shipped file keys AND factory expected keys; if they differ, add an explicit WARNING (see SysLog Log vs SysLog, CachedDB dual-shape).
4. Examples must match demo.php / tests call patterns (argument order matters — e.g. CachedDB CSV vs SQL).
5. Implementation subclasses need their own API tables if they add public members beyond an interface (CachedDBCSV/SQL pattern).
6. Document important side effects (file writes, currGroup updates, queues not auto-cleared, etc.).
7. Exactly 8 sections; Config Reference last; language counterpart link at top.
8. Do NOT git commit.

9. ErrorCtrl public API is ONLY throwException + $exceptionClass. NEVER invent getLastError(). $lastError is protected; note via PropertyCtrl __get if needed.
