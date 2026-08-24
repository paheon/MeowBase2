### Task 7: User guide (en + zh-Hant)

**Files:**
- Modify: `docs/user-guide/en/Queue.md`
- Modify: `docs/user-guide/zh-Hant/Queue.md`

**Content to add (fold into existing Config Reference + a short Usage note):**

- Per shared driver: `apiKey` string; empty disables encryption.
- Encrypts only envelope `data` (AES-256-GCM); metadata stays cleartext.
- Runtime: `$transport->setApiKey('...')` / `getApiKey()`; changing key is a hard cut (in-flight ciphertext under old key becomes unreadable).
- Memory driver: no `apiKey`.
- Do not log the key.

Update Config Reference driver list bullets for file/shm/memcached/redis/socket.

Update Public API Reference for File / keyed / Socket transports: document `getApiKey(): string` and `setApiKey(string $apiKey): void` only after they exist in source.

- [ ] **Step 1: Edit both guides** (no PHP app code in this task beyond docs)

- [ ] **Step 2: Spot-check section order** still matches global constraints (Title, Design Philosophy, How it works, Usage, Examples, Common members, Public API, Config Reference)

- [ ] **Step 3: Commit (only if user asked)**

```bash
git add docs/user-guide/en/Queue.md docs/user-guide/zh-Hant/Queue.md
git commit -m "docs(queue): document per-transport apiKey encryption"
```

---

