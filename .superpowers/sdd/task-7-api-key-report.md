# Task 7 Report: User guide — Queue apiKey

## Status: DONE

## Summary

Documented per-transport `apiKey` payload encryption in English and 正體中文 Queue user guides. No PHP or config code changed.

## Files Changed

| File | Action |
|------|--------|
| `docs/user-guide/en/Queue.md` | Modified |
| `docs/user-guide/zh-Hant/Queue.md` | Modified |

## Sections Updated (both locales)

1. **Usage** — new subsection *Payload encryption (`apiKey`)* / *負載加密（`apiKey`）*: per-driver config, AES-256-GCM on `data` only, Factory `setApiKey`, runtime get/set, hard cut, Memory has no key, do not log key.
2. **Public API Reference** — `getApiKey(): string` and `setApiKey(string $apiKey): void` on `FileQueueTransport`, `ApcuQueueTransport`, `MemcachedQueueTransport`, `RedisQueueTransport`; new minimal `SocketQueueTransport` block with same two methods (verified in `QueueTransportApiKey` trait).
3. **Config Reference** — `apiKey` bullet on `file`, `shm`, `memcached`, `redis`, `socket`; explicit “no `apiKey`” on `memory`.

## Verification

- Signatures match `meowbase/Queue/Transport/QueueTransportApiKey.php`.
- Section order unchanged: Title → Design Philosophy → How it works → Usage → Examples → Common members → Public API → Config Reference.
- No invented APIs beyond existing source methods.

## Concerns

- **SocketQueueTransport** Public API entry is minimal (apiKey methods only); full transport surface still undocumented — pre-existing gap, not expanded in this task.
- **Namespace in Public API headers** still shows `Paheon\MeowBase2\Queue\…` while classes live under `Queue\Transport` — pre-existing doc inconsistency.
- No `demo.php` example for queue `apiKey`; usage note is config/runtime narrative only.

## Commits

None — per governance.
