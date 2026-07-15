# Queue Dispatch / Consume Design

> **Superseded in part by** [2026-07-15-queue-envelope-unify-and-cli-worker-design.md](./2026-07-15-queue-envelope-unify-and-cli-worker-design.md): use unified `QueueEnvelope` (no `QueueOrder`) and `bin/FileQueue.php` CLI worker.

**Date:** 2026-07-14  
**Status:** Approved (implement & iterate)

## Goal

Provide a MeowBase2 queue with `QueueOrder` as envelope, `QueueManager` for dispatch, `QueueWorker` for consume, backed by a pluggable `QueueTransportInterface` (Memory + File first; Redis/Doctrine later).

## Decisions

- Approach: thin Manager / Worker + Transport abstraction
- Handler resolution: type map first, then Container `service` fallback (`QueueOrderHandlerInterface`)
- Failure: stamp-based retry (`retry`, `attempts`); exhausted → fail store
- YAGNI for v1: delay, priority, distributed lock, CLI commands, Redis/Doctrine transports

## Components

| Component | Role |
|-----------|------|
| `QueueOrder` | Existing envelope: type, service, data, stamps |
| `QueueOrderHandlerInterface` | `handle(QueueOrder): void` |
| `QueueEnvelope` | Transport message id + `QueueOrder` |
| `QueueTransportInterface` | `dispatch`, `receive`, `ack`, `nack`, `fail` |
| `MemoryQueueTransport` | In-process FIFO |
| `FileQueueTransport` | `pending` / `processing` / `failed` directories |
| `QueueManager` | Dispatch + handler registration |
| `QueueWorker` | Consume loop, dispatch handlers, retry/fail |
| `QueueFactory` + config | DI wiring, driver selection |

## Stamp rules

- `retry` (int, default 0): max retries after first failure (i.e. max attempts = retry + 1 for success path; first handle increments attempts to 1)
- `attempts` (int): incremented by Worker before each handle
- On failure: if `attempts <= retry` → nack(requeue); else → fail with `error` / `failedAt` stamps
- Missing handler → permanent fail (no retry)

## Handler resolution

1. If `type` has registered handler → call it
2. Else `Container::get(service)` must implement `QueueOrderHandlerInterface`
3. Else fail

## File layout

`{path}/pending|processing|failed/*.json` — JSON = `QueueOrder::toArray()` plus optional `_id`.

## Out of scope (v1)

Delay stamps, priority, multi-worker file locking beyond rename, Redis/Doctrine classes.
