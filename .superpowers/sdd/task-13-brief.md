### Task 13: Batch 4 — Queue

**Files:**
- Create: `docs/user-guide/en/Queue.md`, `docs/user-guide/zh-Hant/Queue.md`
- Read: all `meowbase/Queue/*.php`, `bin/FileQueue.php`, `meowbase-data/config/Queue/000-Queue.php`
- Cross-link: ProcessPool

**Required CLI coverage in Usage/Examples/Config:**

Document these `FileQueue.php` flags and when to use them:

| Flag | Role |
|------|------|
| `--worker` | Child receiver mode |
| `--workers=N` | Supervisor `workerMin` |
| `--workerMax=N` | Supervisor max workers |
| `--once` | Exit when queue empty |
| `--max=N` | Stop after N jobs |
| `--sleep=N` | Idle sleep seconds |

- [ ] **Step 1: Inventory public API** for all Queue classes listed in the spec.
- [ ] **Step 2: Write `en/Queue.md`** including FileQueue CLI section and full `000-Queue.php` Config Reference (`workerMin`, `workerMax`, `idleSleep`, `driverList`, etc.).
- [ ] **Step 3: Write `zh-Hant/Queue.md`**.
- [ ] **Step 4: Verification checklist**.

---
