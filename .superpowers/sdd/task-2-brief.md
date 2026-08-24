### Task 2: Batch 1 — Core (en + zh-Hant)

**Files:**
- Create: `docs/user-guide/en/Core.md`
- Create: `docs/user-guide/zh-Hant/Core.md`
- Read: `meowbase/MeowBase.php`, `meowbase/Container.php`, `meowbase/Config.php`, `meowbase-data/config/MeowBase/000-MeowBase.php`, relevant `demo.php` sections

**Interfaces:**
- Consumes: shared skeleton + verification checklist
- Produces: Core guide pair covering `MeowBase`, `Container`, `Config`

- [ ] **Step 1: Inventory public API from source**

List every `public` property and method on `MeowBase`, `Container`, `Config` (include constructor signatures). Keep the list in working notes for the API tables.

- [ ] **Step 2: Write `docs/user-guide/en/Core.md`**

Fill all 8 sections. Config Reference must explain `000-MeowBase.php` keys and how `Config` loads/merges config directories. Examples: construct/get `MeowBase` via `Container`, read config values.

- [ ] **Step 3: Write `docs/user-guide/zh-Hant/Core.md`**

Parallel content; keep English identifiers.

- [ ] **Step 4: Run shared verification checklist for Core**

Expected: all checklist items pass.

---
