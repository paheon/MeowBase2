### Task 1: Scaffold directories

**Files:**
- Create: `docs/user-guide/en/` (directory)
- Create: `docs/user-guide/zh-Hant/` (directory)

**Interfaces:**
- Consumes: design spec layout
- Produces: empty language directories ready for guide files

- [ ] **Step 1: Create directories**

Run (PowerShell):

```powershell
New-Item -ItemType Directory -Force -Path "docs/user-guide/en","docs/user-guide/zh-Hant"
```

Expected: both directories exist.

- [ ] **Step 2: Verify**

Run:

```powershell
Test-Path "docs/user-guide/en"; Test-Path "docs/user-guide/zh-Hant"
```

Expected: `True` / `True`.

---
