### Task 8: Full verification

- [ ] **Step 1: Run focused suite**

```bash
vendor/bin/phpunit tests/QueueEnvelopeCryptoTest.php tests/QueueTransportApiKeyTest.php tests/FileQueueApiKeyTest.php tests/KeyedQueueTransportTest.php tests/QueueFactoryTransportTest.php tests/QueueTest.php tests/SocketQueueTransportTest.php
```

Expected: all PASS (Socket may skip if env lacks broker helpers — follow existing skip patterns)

- [ ] **Step 2: Spec coverage checklist**

| Spec requirement | Task |
|------------------|------|
| AES-256-GCM + `_enc` v1 | 1 |
| Empty key off | 1–3 |
| Payload `data` only | 1–5 |
| Hard cut | 1, 3, 4 |
| File / Keyed / Socket | 3–5 |
| Memory excluded | 6 |
| Config + factory | 6 |
| Runtime setApiKey | 2 |
| Docs | 7 |
| No key logging | 7 + code review (no `SysLog` of key) |

- [ ] **Step 3: Commit (only if user asked)** — final docs/code sync if anything left unstaged

---

## Plan self-review

1. **Spec coverage:** All approved decisions mapped to tasks 1–7; decrypt fail/skip made concrete for File (failed dir) and Keyed (fail/delete + throw).
2. **Placeholders:** Removed vague “handle errors”; concrete ErrorCtrl + file move behavior specified.
3. **Types:** `seal`/`open`/`getApiKey`/`setApiKey`/`sealEnvelopeArray`/`openEnvelopeArray` names consistent across tasks.
4. **Commits:** Gated by global “only if user asked”.

---

## Execution handoff

Plan complete and saved to `docs/superpowers/plans/2026-08-21-queue-transport-api-key.md`.

**Two execution options:**

1. **Subagent-Driven (recommended)** — fresh subagent per task, review between tasks  
2. **Inline Execution** — run tasks in this session with checkpoints  

Which approach?
