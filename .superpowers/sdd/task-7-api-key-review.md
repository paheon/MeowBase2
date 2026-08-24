# Task 7 Review: Queue user-guide apiKey (en + zh-Hant)

**Date:** 2026-08-21  
**Reviewer:** task-scoped gate (read-only)  
**Brief:** `.superpowers/sdd/task-7-api-key-brief.md`  
**Report:** `.superpowers/sdd/task-7-api-key-report.md`  
**Global constraints:** `.superpowers/sdd/global-constraints.md`  
**Artifacts reviewed:** `docs/user-guide/en/Queue.md`, `docs/user-guide/zh-Hant/Queue.md` (cross-checked against `meowbase/Queue/Transport/*.php`, `QueueFactory.php`)

---

### Spec Compliance (✅/❌/⚠️)

**✅ Pass** — Both locales document per-transport `apiKey` in Usage, Public API, and Config Reference; content matches the brief; `getApiKey` / `setApiKey` appear only on transports that use `QueueTransportApiKey` in source.

| Requirement | en | zh-Hant | Source verified |
|-------------|----|---------|-----------------|
| Usage note: per-driver `apiKey`, empty disables | ✅ L87–93 | ✅ L87–93 | — |
| AES-256-GCM on envelope `data` only; metadata cleartext | ✅ | ✅ | `QueueEnvelopeCrypto.php` |
| Runtime `getApiKey()` / `setApiKey('...')`; hard cut | ✅ | ✅ | `QueueTransportApiKey.php` |
| `QueueFactory::createTransport()` applies config key | ✅ | ✅ | `QueueFactory.php` L96–99 |
| Memory driver: no `apiKey` | ✅ | ✅ | `MemoryQueueTransport` (no trait) |
| Do not log the key | ✅ | ✅ | — |
| Config Reference: `apiKey` on file/shm/memcached/redis/socket | ✅ L602–614 | ✅ L623–635 | — |
| Config Reference: explicit no `apiKey` on memory | ✅ | ✅ | — |
| Public API: `getApiKey(): string` / `setApiKey(string $apiKey): void` on File | ✅ L491–492 | ✅ L512–513 | `FileQueueTransport.php` L24 |
| Public API: same on Apcu (shm), Memcached, Redis (AbstractKeyed children) | ✅ L508–529 | ✅ L529–550 | `AbstractKeyedQueueTransport.php` L24 |
| Public API: same on Socket | ✅ L537–538 | ✅ L558–559 | `SocketQueueTransport.php` L22 |
| Public API: **not** on Memory | ✅ (absent) | ✅ (absent) | confirmed |
| Public API: **not** on `QueueTransportInterface` | ✅ | ✅ | interface has no apiKey methods |
| Signatures match source | ✅ | ✅ | `QueueTransportApiKey.php` L13–18 |
| Required section order preserved | ✅ | ✅ | see checklist below |
| Docs-only; no PHP changes | ✅ | ✅ | — |
| No commit (governance) | ✅ | ✅ | — |

---

### Strengths

- **Brief-complete coverage** — All six brief bullets (config semantics, crypto scope, runtime API, hard cut, memory exclusion, no logging) appear in both locales under Usage *Payload encryption (`apiKey`)* / *負載加密（`apiKey`）*.
- **Accurate API placement** — `getApiKey` / `setApiKey` documented on exactly five transports: `FileQueueTransport`, `ApcuQueueTransport`, `MemcachedQueueTransport`, `RedisQueueTransport`, `SocketQueueTransport`. Matches `QueueTransportApiKey` usage in source (`FileQueueTransport`, `AbstractKeyedQueueTransport`, `SocketQueueTransport`).
- **Signature fidelity** — Public API entries use `getApiKey(): string` and `setApiKey(string $apiKey): void`; descriptions correctly note trim behavior and hard-cut semantics aligned with `setApiKey` implementation.
- **Config Reference completeness** — Each shared driver gets an `apiKey` bullet; `memory` explicitly states no `apiKey`. Socket adds useful broker pass-through note (consistent with Task 5 design).
- **Locale parity** — en and zh-Hant apiKey sections are structurally aligned; 正體中文 keeps English identifiers (`apiKey`, `driverList`, method names) per global constraints.
- **No invented APIs** — No spurious methods on Memory, interface, or factory; factory wiring described narratively without documenting non-existent factory helpers.
- **Section order** — Mandatory guide sections remain in global-constraint order (Title → Design Philosophy → How it works → Usage → Examples → Common members → Public API → Config Reference). Extra sections (`Lifecycle`, `Queue CLI`) are pre-existing and do not reorder required blocks.

---

### Issues (Critical / Important / Minor)

#### Critical

None.

#### Important

None.

#### Minor

1. **No runnable example** — Brief asked for a Usage note plus Config Reference updates, not a new Examples subsection. Global constraints prefer `demo.php` examples when available; neither guide adds an apiKey config or runtime snippet under Examples. Acceptable for Task 7 scope; optional follow-up could add a short `driverList` + factory example.

2. **Pre-existing Public API namespace paths** — Headers use `Paheon\MeowBase2\Queue\FileQueueTransport` etc. instead of `Queue\Transport\…`. Not introduced by this task; report correctly flags as pre-existing inconsistency.

3. **Socket Public API remains minimal** — New block documents only apiKey methods; other Socket transport methods still undocumented. Pre-existing gap; scope-appropriate for Task 7.

4. **Trait not named in Public API** — Implementation lives in `QueueTransportApiKey` trait; docs list methods on concrete classes only. Matches brief (“document … only after they exist in source”) and is consistent with other transport entries; optional enhancement would cross-link trait in Inherited section (not required).

5. **Keyed transport Public API still constructor-only besides apiKey** — Apcu/Memcached/Redis inherit full `AbstractKeyedQueueTransport` surface; only constructor + apiKey documented. Pre-existing pattern; Task 7 correctly added apiKey without expanding unrelated API docs.

---

### Assessment (Task quality: Approved | Needs fixes)

**Approved**

Task 7 satisfies the brief and global documentation constraints. English and 正體中文 Queue guides document `apiKey` encryption consistently; Public API signatures match `QueueTransportApiKey`; methods are scoped to File, AbstractKeyed children, and Socket only; Memory and the transport interface correctly omit them. No Critical or Important defects for this documentation-only scope.

---

## Spec Checklist (detail)

| Brief step | Status |
|------------|--------|
| Step 1: Edit both guides (Usage + Config + Public API apiKey) | ✅ |
| Step 2: Section order matches global constraints | ✅ |
| Step 3: Commit | ✅ skipped per governance |

| Global constraint | Status |
|-------------------|--------|
| Paths `docs/user-guide/en/Queue.md` + `zh-Hant/Queue.md` | ✅ |
| Full en narrative; 正體中文 with English identifiers | ✅ |
| Public API: public methods only; signatures match source | ✅ |
| Config Reference: driver keys documented | ✅ |
| Do not invent APIs | ✅ |
| No PHP application code changes | ✅ |
