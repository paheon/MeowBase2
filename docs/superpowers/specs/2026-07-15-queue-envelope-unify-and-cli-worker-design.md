# QueueEnvelope Unify + File Queue CLI Worker Design

**Date:** 2026-07-15  
**Status:** Approved (awaiting implementation plan)  
**Supersedes (partially):** `2026-07-14-queue-dispatch-consume-design.md` — merge `QueueOrder` into `QueueEnvelope`; add CLI worker. Stamp rules and transport layout from that doc remain unless noted.

## Goal

1. Merge `QueueOrder` and `QueueEnvelope` into a single `QueueEnvelope` used by every Queue type for data exchange.
2. Add `bin/FileQueue.php` — a MeowBase CLI entry that runs a background file-queue worker consuming envelopes.

## Decisions

| Topic | Choice |
|-------|--------|
| Merge shape | Flatten: `id` + `type` + `service` + `data` + `stamps` on `QueueEnvelope` |
| Handler | Rename to `QueueEnvelopeHandlerInterface::handle(QueueEnvelope): void` |
| Envelope `id` | Required non-empty; **QueueManager** generates before transport dispatch |
| CLI idle behavior | Default daemon (sleep + poll); `--once` / `--max=` for batch |
| Compatibility shim | None — delete `QueueOrder` / old handler interface |

## Core model: `QueueEnvelope`

Sole exchange type across Manager, transports, Worker, and handlers.

| Field | Role |
|-------|------|
| `id` | Required, non-empty string |
| `type` | Handler type key |
| `service` | Container service id fallback |
| `data` | Payload `array` |
| `stamps` | Metadata (`retry`, `attempts`, `error`, `failedAt`, …) |

API (carry forward from `QueueOrder`): getters, `withStamp`, `withData`, `toArray` / `fromArray`, JSON helpers, `JsonSerializable`. Serialization includes `id` (field name `id`, not `_id`).

Delete: `QueueOrder.php`, `QueueOrderHandlerInterface.php`.

## Manager / Transport / Worker

```text
dispatch(type, service, data, stamps)
  → Manager: default retry/attempts stamps, generate id, build QueueEnvelope
  → Transport::dispatch(QueueEnvelope): persist by envelope id; return id

Worker::run / processEnvelope
  → Transport::receive → QueueEnvelope
  → increment attempts stamp
  → resolve handler (type map, then Container service)
  → ack | nack(requeue) | fail
```

### Signature changes

- `QueueTransportInterface::dispatch(QueueEnvelope $envelope): string` — returns `$envelope->getId()`
- `MemoryQueueTransport` / `FileQueueTransport` store and load `QueueEnvelope` only
- File JSON = `QueueEnvelope::toArray()` under `pending` / `processing` / `failed`
- `QueueManager::dispatchEnvelope(QueueEnvelope)` replaces `dispatchOrder`; `dispatch(...)` still builds envelope + id
- Handlers / callables: `QueueEnvelopeHandlerInterface|callable(QueueEnvelope):void`

### Stamp / failure rules (unchanged)

- `retry` (int, default from config): max retries after first failure
- `attempts` incremented by Worker before each handle
- On failure: if `attempts <= retry` → `nack(requeue)`; else → `fail` with `error` / `failedAt`
- Missing / invalid handler → permanent `fail` (no retry)

### Handler resolution (unchanged logic)

1. Registered handler for `type`
2. Else `Container::get(service)` must implement `QueueEnvelopeHandlerInterface`
3. Else fail

## CLI: `bin/FileQueue.php`

Bootstrap: autoload → `Container` → `MeowBase` → Queue factory bindings → `QueueWorker`.

| Flag | Behavior |
|------|----------|
| (default) | Daemon: loop forever; when empty, sleep `--sleep` seconds then poll |
| `--once` | Process until empty (or `--max`), then exit |
| `--max=N` | Cap jobs this run (`0` = unlimited) |
| `--sleep=N` | Idle sleep seconds for daemon (default `1`) |

Examples:

```bash
php bin/FileQueue.php
php bin/FileQueue.php --once --max=100
```

Constraints:

- CLI SAPI only
- Always use the file transport (script is FileQueue-specific; build via `QueueFactory` with `driver=file`, using config `path` / defaults)
- One process / one worker loop (no multi-process fork in v1)
- Log start / stop / errors via SysLog

## Testing & docs

- Update `tests/QueueTest.php` for Envelope-only APIs and renamed handler interface
- This spec documents the merge + CLI; update the 2026-07-14 design note as superseded where it still describes dual types

## Out of scope

Delay / priority stamps, Redis/Doctrine transports, multi-worker file locking beyond rename, process forking / systemd unit files.
