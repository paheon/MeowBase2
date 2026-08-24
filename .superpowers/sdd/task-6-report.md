## Task 6: Batch 2 — CachedDB

### Changes Made
- Created `docs/user-guide/en/CachedDB.md` and `docs/user-guide/zh-Hant/CachedDB.md`.
- Read and inventoried public APIs for `CachedDB`, `CachedDBCSV`, `CachedDBSQL`, `CachedDBFactory`, and `CachedDBInterface`.
- Cross-linked to `CsvDB.md` and `Cache.md`.
- Analyzed `000-CachedDB.php` and `CachedDBFactory` source code to document the config keys actually expected and processed by the system (i.e. `engine`, `enableCache`, `enableLog`, `enableTrace`, `csv`, `sql`).
- Ensured all 8 required sections are present and ordered correctly in both languages.

### Verification Checklist Complete
1. All 8 sections present (Config Reference last).
2. Top of file links to language counterpart (`../zh-Hant/CachedDB.md` or `../en/CachedDB.md`).
3. Every public member named in API tables exists in the mapped PHP sources.
4. Config keys match the factory implementations and documented logic.
5. Example code uses real class/method names from this repo (Medoo/CsvDB wrappers).
6. Chinese file has parallel headings; English class/method/config key names retained where useful.

### Concerns or Notes
- The default configuration block in `000-CachedDB.php` (`localDB`, `mysql`, `pgsql`) does not match what `CachedDBFactory` expects (`engine`, `csv`, `sql`). I have documented the actual configuration keys consumed by `CachedDBFactory` (`engine`, `csv`, `sql`) rather than blindly echoing `000-CachedDB.php`, to make the guide practically useful for developers.
- `CachedDB` class was documented in the API tables since it serves as a Facade for `CachedDBFactory`.

### Critical fix (Config Reference)
- Verified keys in `meowbase-data/config/CachedDB/000-CachedDB.php`: named blocks `localDB` (csv: `path`, `prefix`), `mysql`, `pgsql` (Medoo-style connection keys).
- Verified `CachedDBFactory`: `createFromConfig()` / DI expect root-level `engine`, `enableCache`, `enableLog`, `enableTrace`, `csv`, `sql`.
- Added **WARNING** and dual-shape documentation to Config Reference in both `docs/user-guide/en/CachedDB.md` and `docs/user-guide/zh-Hant/CachedDB.md` — named blocks for manual/demo use vs factory/DI root keys; examples for wrapping `CachedDB/mysql` and `CachedDB/localDB`.

### Important Findings Fixes
- Added `CachedDBSQL` and `CachedDBCSV` sub-tables under Public API Reference containing implementation-only public members (e.g. `$enableCache`, `getSQLError`, `raw`, `quote`, `action`, etc.).
- Updated Examples 1-2 to explicitly split Medoo's 3-argument style (SQL) from CSV's 4-argument style (using `null` for `$join`), referencing behavior seen in `demo.php`.