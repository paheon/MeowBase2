### Task 19: README index

**Files:**
- Create: `docs/user-guide/README.md`

**Interfaces:**
- Consumes: all guide files from Tasks 2–18
- Produces: bilingual navigation landing page

- [ ] **Step 1: Write README** listing every guide with one-line blurb and links to both `en/` and `zh-Hant/` versions. Include pointer to design spec and note that guides mirror `meowbase/` packages (+ Core).

Example row format:

```markdown
| Group | English | 正體中文 | Summary |
|-------|---------|----------|---------|
| Core | [en](en/Core.md) | [zh-Hant](zh-Hant/Core.md) | MeowBase, Container, Config |
```

- [ ] **Step 2: Verify** every basename in the design file map appears in the table and linked files exist.

Run:

```powershell
Get-ChildItem docs/user-guide/en/*.md, docs/user-guide/zh-Hant/*.md | Select-Object Name
```

Expected: 17 files in each language directory + `README.md` at `docs/user-guide/`.

---
