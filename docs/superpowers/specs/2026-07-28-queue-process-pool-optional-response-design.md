# Queue Process Pool & Optional Response Design

**Date:** 2026-07-28  
**Status:** Draft (pending user review)  
**Scope:** Separate process roles (Dispatcher in main app, Receiver as background service); OS-agnostic worker process pool; optional `respondEnvelope` via `expectResponse` stamp.  
**Extends:** `2026-07-26-queue-dispatcher-receiver-design.md` (dual-channel Dispatcher / Receiver / Worker / Transport remain the core).  
**Related:** `bin/FileQueue.php` CLI receiver service.

## Problem

Today `QueueDispatcher` and `QueueReceiver` can share one process (especially with Memory transport). Production intent is different:

1. **Dispatcher** runs in the main application process.
2. **Receiver** runs as a separate background service (typically under `bin/`), with worker processes that independently listen on the request channel.
3. For throughput, the service should keep a **pool of ready worker processes** (multiple OS processes; each claims jobs via `receive()`, not via parent IPC).
4. Not every job needs a response: Dispatcher should be able to mark a request as fire-and-forget so the worker acks and returns to idle **without** writing a `respondEnvelope`. Waiting for a response on the Dispatcher side must be **optional**.

## Goals

- Keep thin extension of the existing stack (no full rewrite of roles).
- Stamp `expectResponse` is the **source of truth** for whether Receiver emits a response.
- Default `expectResponse = true` when unset (backward compatible with current round-trip tests and CLI).
- Dispatcher helpers set the stamp and may optionally wait (`ask` / `dispatchAndWait`).
- OS-agnostic **process pool** supervisor that spawns N child PHP processes.
- Each child is an **independent consumer** (`transport->receive()`); File `rename` remains the claim mechanism.
- Fire-and-forget never uses the response channel (success or failure).
- Evolve `bin/FileQueue.php` (or rename) into supervisor + `--worker` child modes.
- Config knobs for `workers` and idle sleep.

## Non-goals

- Redis (or other new) transport drivers.
- Error `respondEnvelope` protocol on handler failure.
- Parent→child IPC job handoff (supervisor does not receive jobs).
- `pcntl_fork`-only pool (rejected; Windows must work via process spawn).
- Changing envelope UUID rules.
- Making Memory transport cross-process (Memory remains in-process / unit tests only).

## Architecture

```text
Main app process                    Background service (bin)
┌─────────────────────┐             ┌──────────────────────────────────┐
│ QueueDispatcher     │             │ QueueProcessPool (supervisor)    │
│  - dispatch / ask   │             │  spawns N child PHP processes    │
│  - optional wait    │             └────────────┬─────────────────────┘
└─────────┬───────────┘                          │
          │                                      ▼
          │              shared transport        ┌─────────────────────┐
          └──────────► (File / Redis later) ◄────┤ Worker child × N    │
                         request / response      │  QueueReceiver      │
                                                 │  → QueueWorker      │
                                                 └─────────────────────┘
```

| Component | Process | Responsibility |
|-----------|---------|----------------|
| `QueueDispatcher` | Main app | Enqueue `requestEnvelope`; optional wait for `respondEnvelope` |
| `QueueProcessPool` | Bin supervisor | Start / restart / stop N children; does **not** call `receive()` |
| `QueueReceiver` + `QueueWorker` | Each child | Independent `receive` → handle → optional response → ack; then idle |
| `QueueTransportInterface` | Shared backend | Cross-process for real pools (File now); Memory for same-process tests |

Approach: **thin extension** — keep Dispatcher / Receiver / Worker / transports; add stamp + helpers + `QueueProcessPool`.

## Stamp: `expectResponse`

| Rule | Value |
|------|--------|
| Stamp name | `expectResponse` (bool) |
| When missing | Treat as `true` |
| Who reads it | `QueueReceiver` (reply assembly / skip) |
| Who writes it | `QueueDispatcher` helpers (and any caller using `dispatch` / `dispatchEnvelope` stamps) |

### Receiver behavior

**`expectResponse = true` (default)**

1. `receive(CHANNEL_REQUEST)`
2. `QueueWorker::processEnvelope` → payload on success
3. Build `respondEnvelope` (`replyTo` / `correlationId` as in 2026-07-26 design)
4. `dispatch(response, CHANNEL_RESPONSE)` then `ack(request)`
5. Idle / next job

**`expectResponse = false`**

1–2 same  
3. Skip response channel entirely  
4. `ack(request)` on success  
5. Idle immediately  

### Errors (request channel only; unchanged fail policy)

- `InvalidArgumentException` / missing handler → `fail(request)`
- Retryable errors: `nack(requeue)` while `attempts <= retry`; else `fail(request)`
- On any failure path: **do not** dispatch a response (same as today)
- When `expectResponse = false`: still no response on failure (failures visible only in request `failed` store)

Reply construction stays in **`QueueReceiver` only** (not `QueueWorker`). `QueueWorker::run` remains a low-level single-consumer helper; production path is Receiver inside a pool child.

## QueueDispatcher API

| Method | Stamp | Wait |
|--------|-------|------|
| `dispatch(...)` / `dispatchEnvelope(...)` | Ensure `expectResponse` defaults to `true` if unset; also keep `retry` / `attempts` defaults | No — returns request id |
| Fire-and-forget helper (e.g. `dispatchFireAndForget(...)` or explicit `expectResponse: false`) | Sets `expectResponse = false` | No — returns request id |
| `ask(...)` / `dispatchAndWait(...)` | Sets `expectResponse = true` | Yes — `receiveResponse($id, $timeout)`; returns envelope or `null` on timeout |
| `receiveResponse($id, $timeout)` | — | Manual wait for “dispatch then wait later” |

Semantics:

- Waiting is always optional on the Dispatcher side.
- Worker / Receiver behavior is driven only by the stamp, not by whether a caller is currently waiting.

Exact PHP signatures (named vs separate methods) are an implementation detail so long as the table above holds.

## QueueProcessPool & CLI

### Pool

- Config: `workers` (N ≥ 1, default `1`), idle sleep, optional max jobs per child, restart-on-exit.
- Spawn N child PHP processes via OS-agnostic process APIs (`proc_open` or equivalent).
- Each child runs **worker mode** of the same bin entry (e.g. `--worker`).
- Parent: start children, watch exit codes, restart crashed workers, graceful shutdown (stop children on SIGTERM / Ctrl+C).
- Parent does **not** claim jobs from the transport.

### Child

- Build File (or configured cross-process) transport + `QueueReceiver` + `QueueWorker`.
- Loop: `receiver->run(1)` (or small batch); on empty queue, sleep; honor `--once` / `--max`.
- Honor `expectResponse` when building or skipping `respondEnvelope`.

### CLI (`bin/FileQueue.php`, optionally rename to `bin/QueueReceiver.php`)

| Mode | Behavior |
|------|----------|
| Default / `--workers=N` | Supervisor pool |
| `--worker` | Single child receiver loop |
| `--once`, `--max`, `--sleep` | Batch / idle controls (keep current flags) |

Force a cross-process driver for this service (File). Memory is invalid for multi-worker production use.

### Config (`meowbase-data/config/Queue/000-Queue.php`)

Add (names may match factory conventions):

```php
'workers' => 1,
'idleSleep' => 1,
```

Factory may expose pool creation helpers if useful; Container bindings for Dispatcher / Receiver / Worker stay as today.

## Correlation & transports

Unchanged from `2026-07-26-queue-dispatcher-receiver-design.md`:

- Default: response `id` === request `id`
- Optional `correlationId` → new response id; `receiveById` matches id or stamp
- `replyTo` = request id on responses

File transport claim via `rename` supports concurrent independent consumers. Memory transport remains for unit tests / same-process demos only.

## Testing

| Case | Expected |
|------|----------|
| Default stamp missing | Treated as `expectResponse = true`; existing round-trip still passes |
| Fire-and-forget | After Receiver `run`, response channel has no matching envelope; request acked |
| `ask` / `dispatchAndWait` | Returns handler payload; timeout → `null` |
| Failure + `expectResponse = false` | Request `fail`/`nack` only; no response envelope |
| Failure + `expectResponse = true` | Same as today: no success response; request failed/nacked |
| Pool config / CLI parsing | Workers count and `--worker` mode interpreted correctly (unit-level; long-lived daemon optional) |
| File dual claim | Two receives claim different pending jobs (rename semantics) |

## Files likely touched

- `meowbase/Queue/QueueDispatcher.php`
- `meowbase/Queue/QueueReceiver.php`
- `meowbase/Queue/QueueFactory.php`
- New: `meowbase/Queue/QueueProcessPool.php` (name flexible)
- `meowbase-data/config/Queue/000-Queue.php`
- `bin/FileQueue.php` (or rename)
- `tests/QueueTest.php` (+ small pool-related tests if practical)

## Migration notes

- Existing callers of `dispatch` + `receiveResponse` keep working (default expects response).
- Callers that want fire-and-forget must set stamp or use the new helper.
- Production File queue should run the bin supervisor with `workers >= 1`, not rely on in-request Receiver loops inside the web process (except tests / demos).

## Out of scope follow-ups

- Redis transport
- Error response envelopes
- Supervisor IPC handoff of envelopes to children
- Extracting a shared UUID helper from Dispatcher
