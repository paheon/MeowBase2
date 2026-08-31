# Queue — Dispatch and consume async jobs

[正體中文](../zh-Hant/Queue.md)

## Design Philosophy

The Queue component provides a robust, decoupled architecture for asynchronous job processing and inter-process communication. It separates the concerns of message transport, dispatching, and processing. By relying on a unified `QueueEnvelope` for data exchange, it ensures consistent message structures across different transports (like memory or file-based queues). The system is designed to support both fire-and-forget background jobs and request-response patterns (RPC-style), making it versatile for various asynchronous workflows.

## How it works & when to use

The system consists of several key components:
- **QueueEnvelope**: The standard data container holding the job ID, type, service name, payload data, and metadata stamps (like retry counts or correlation IDs).
- **QueueTransportInterface**: The storage backend. `MemoryQueueTransport` is for in-process tests. `FileQueueTransport` uses the filesystem. `ApcuQueueTransport` (`shm`), `MemcachedQueueTransport`, `RedisQueueTransport`, and `SocketQueueTransport` share jobs across processes via APCu, Memcached, Redis, or a TCP/Unix socket broker.
- **QueueDispatcher**: Used by the producer to send envelopes to the queue. It can dispatch jobs asynchronously, collect replies with non-blocking `onResponse` + `tick()`, or wait for a response using `ask()` / `waitForResponse()` (same path).
- **QueueWorker**: The core processor that takes an envelope, finds the appropriate handler (either via direct registration or by resolving the service from the DI container), and executes it.
- **QueueReceiver**: A higher-level consumer that pulls jobs from the transport, passes them to the worker, and automatically routes any returned payload back to the response channel.

**When to use:**
- When you need to offload heavy processing (like sending emails or generating reports) to background workers.
- When you want to decouple microservices or components within your application.
- When you need a reliable way to communicate between a web request and a background CLI process.
- Use `MemoryQueueTransport` for unit tests or simple in-process deferral.
- Use `FileQueueTransport` combined with `php bin/queue.php --type=file` for filesystem-based background jobs.
- Use `shm` (APCu), `memcached`, `redis`, or `socket` when web Dispatchers and CLI workers must share the same queue. Configure via `driver` and `driverList` in Queue config (independent from Cache). Missing extensions, invalid DSN, or unreachable socket broker throw `InvalidArgumentException` — there is no silent fallback to `file` or `memory`.

## Lifecycle

Dual channels: `request` (jobs) and `response` (replies).

```text
Producer (Web / CLI)                         Consumer (Worker / CLI)
─────────────────────                        ─────────────────────────
1. Dispatcher::dispatch / ask / fireAndForget
   → Transport::dispatch(envelope, request)
                                              2. Receiver::run()
                                                 → Transport::receive(request)
                                                 → Worker::processEnvelope()
                                                    (type handler or Container service)
                                                 → if expectResponse:
                                                      Transport::dispatch(response, response)
                                                 → Transport::ack(request)
3. Dispatcher::onResponse / tick   (or waitForResponse / ask = one-shot + tick)
   → poll receiveById(id, 0)
   → Socket/Redis: waitForNotify(ids) if still pending
   → receiveById + ack → handler
```

| Step | Who | What |
|------|-----|------|
| Dispatch | `QueueDispatcher` | Build UUID envelope; write **request** channel |
| Claim | `QueueReceiver` | `receive()` from **request** (moves to processing) |
| Handle | `QueueWorker` | Resolve handler by `type`, or Container by `service` |
| Reply | `QueueReceiver` | On `array` return, build response (`replyTo` = request id) on **response** |
| Ack request | `QueueReceiver` | `ack()` request (remove from queue) |
| Collect | `QueueDispatcher` | `onResponse` + `tick()`, or `waitForResponse`/`ask` (same path). Socket/Redis may `waitForNotify`; other drivers poll. Catch-all `onAnyResponse` does not ack. |

`fireAndForget()` sets `expectResponse = false`: Receiver does **not** write a response; the producer does not wait.

File / APCu / Memcached / Memory poll inside `tick()`. Socket / Redis upgrade to `waitForNotify` when `supportsNotify()` is true. Notify is wake-up only; Dispatcher always `receiveById` + `ack`.

## End-to-end flow (async mail example)

The following walks through a typical **fire-and-forget** mail job — from `example/sendmail.php` (producer) to `bin/queue.php` (consumer). The envelope shape and transport API are the same for every job type.

### CLI entry

`bin/queue.php` is the single queue supervisor / worker / broker CLI. It boots `QueueCliRunner`, builds transport from config (override with `--type`, or omit `--type` to use `Config Queue.driver`), creates `QueueWorker` + `QueueReceiver`, and loops until idle or `--once` / `--max` limits.

`QueueFactory::createWorker()` reads `Queue.handler` from config and registers each type → handler class (or Container service id). The default config maps `mail.send` to `MailSendHandler`, so the same worker process handles async mail and other job types without factory code changes.

### Step-by-step (async mail)

```text
Server A — Producer (Web / example/sendmail.php)
────────────────────────────────────────────────
1. Bootstrap MeowBase + Config
2. QueueFactory::createDispatcher($queueConfig)
3. buildMailEnvelopePayload() → data.email
4. QueueDispatcher::fireAndForget('mail.send', 'mailer', ['email' => …])
   → builds QueueEnvelope { type, service, data: { email: … } }
   → Transport::dispatch(envelope, request)   ← envelope lands in shared backend

Shared backend (file / Redis / Memcached / socket broker, …)
────────────────────────────────────────────────────────────
Envelope sits in the request channel until a worker claims it.

Server B — Consumer (bin/queue.php)
───────────────────────────────────
5. QueueCliRunner boots; Queue.handler config registers MailSendHandler for mail.send
6. QueueReceiver::run() loop
   → Transport::receive(request)              ← claim envelope (processing)
   → QueueWorker::processEnvelope()
   → MailSendHandler::handle($envelope)
   → Mailer::sendFromPayload() → SMTP
   → Transport::ack(request)                  ← fire-and-forget: no response channel write
```

**Socket driver only:** before step 5, run `php bin/queue.php --type=socket --broker` on a host reachable from both producer and workers. Producer and worker configs must use the same `driverList[socket][listen]` (e.g. `tcp://10.0.0.20:9630`, not `127.0.0.1` when remote).

**Redis / Memcached:** no broker process. Producer and workers connect directly to the same `servers` and `prefix` in config.

## Worker routing: from envelope to handler

When a worker claims a job, **`QueueWorker::dispatchToHandler()` routes by `envelope.type` first**, then falls back to resolving `envelope.service` from the Container. For built-in async mail, `mail.send` is registered at worker bootstrap — the `service = 'mailer'` field is **not** used for routing.

### Envelope fields (producer → transport)

| Field | Example (`mail.send`) | Role |
|-------|----------------------|------|
| `type` | `mail.send` | **Primary routing key** — lookup in `$worker->handlers` |
| `service` | `mailer` | Fallback when no type handler — Container binding id |
| `data.email` | to/from/subject/body… | Payload read by `MailSendHandler` |
| `stamps.expectResponse` | `false` | Fire-and-forget: worker acks without writing response channel |

Producer (`example/sendmail.php` or `Mailer::send()` with `async`):

```php
$dispatcher->fireAndForget(
    Mailer::QUEUE_TYPE_SEND,  // 'mail.send'
    'mailer',
    ['email' => $emailData]
);
```

`QueueDispatcher` builds a `QueueEnvelope` and writes it to the transport **request** channel.

### Worker bootstrap: register handlers

`bin/queue.php` → `QueueCliRunner::runWorker()` creates transport, worker, and receiver:

```php
$worker = QueueFactory::createWorker($queueConfig, $transport, $container, $log);
$receiver = QueueFactory::createReceiver($queueConfig, $transport, $worker);
```

`QueueFactory::createWorker()` calls `registerHandlersFromConfig()` using `Queue.handler`:

```php
// meowbase-data/config/Queue/000-Queue.php (excerpt)
'handler' => [
    Mailer::QUEUE_TYPE_SEND => MailSendHandler::class,
],
```

At runtime:

```php
$worker->registerHandler('mail.send', $container->make(MailSendHandler::class));
```

Result: `$worker->handlers['mail.send']` → `MailSendHandler` instance.

### Receive → route → execute

```text
QueueReceiver::run()
  → Transport::receive(CHANNEL_REQUEST)
  → QueueWorker::processEnvelope($envelope)
       → dispatchToHandler($envelope)
            1. if handlers[type] exists → handler->handle($envelope)
            2. else → container->get(service)->handle($envelope)
  → if expectResponse: dispatch response + ack
  → else: ack only (fire-and-forget)
```

For `mail.send`, step 1 matches immediately — **`service` is ignored**.

### `dispatchToHandler()` priority

```php
// QueueWorker (simplified)
protected function dispatchToHandler(QueueEnvelope $envelope): ?array {
    $type = $envelope->type;
    if (isset($this->handlers[$type])) {
        return $this->handlers[$type]->handle($envelope);
    }
    // Fallback: resolve envelope.service from Container
    $service = $this->container->get($envelope->service);
    return $service->handle($envelope);
}
```

| Question | Answer |
|----------|--------|
| What routes the job? | Primarily **`envelope.type`** |
| What does `service = 'mailer'` do? | Unused when `mail.send` handler is registered; for Container fallback only |
| Who registers mail handler? | `Queue.handler` in config → `QueueFactory::registerHandlersFromConfig()` |
| Who pulls from queue? | `QueueReceiver::receive()` → `QueueWorker::processEnvelope()` |
| Where does SMTP run? | `MailSendHandler::handle()` → `Mailer::sendFromPayload()` |

### `MailSendHandler` and retries

`MailSendHandler` reads `$envelope->getDataValue('email')`, builds a `Mailer` from Config, and calls `sendFromPayload()`. On success it returns `['sent' => true]`; fire-and-forget jobs are **acked** without a response envelope.

`processEnvelope()` wraps execution in try/catch:

- **`InvalidArgumentException`** (e.g. missing `data.email`) → **fail** permanently (no retry)
- **Other errors** (e.g. SMTP failure) → **nack** with requeue while `attempts <= stamps.retry`, then **fail**

### Adding custom job types

Add entries to `Queue.handler` in config (no program changes):

```php
// meowbase-data/config/Queue/000-Queue.php
'handler' => [
    Mailer::QUEUE_TYPE_SEND => MailSendHandler::class,
    'my.job' => MyJobHandler::class,           // FQCN; resolved via Container
    'legacy.job' => 'myLegacyHandler',         // Container service id
],
```

Handlers must implement `QueueEnvelopeHandlerInterface` (or be callable). Class names are instantiated with `$container->make()` when not already bound.

For one-off tests or scripts you can still call `$receiver->registerHandler('my.job', $handler)` in code.

## Cross-server deployment

Producer and worker do **not** have to run on the same machine. What matters is that both sides talk to the **same shared backend** (and use matching `driver`, `prefix`, and `apiKey` when set).

### Driver support across servers

| Driver | Cross-server? | Requirement |
|--------|---------------|-------------|
| **socket** | Yes | Run `php bin/queue.php --type=socket --broker`; `listen` must be reachable remotely (e.g. `tcp://0.0.0.0:9630` or the broker host IP). |
| **redis** | Yes (recommended) | No broker. Both sides point `driverList[redis].servers` at the same Redis; use a distinct `dbindex` from Cache. |
| **memcached** | Yes | No broker. Both sides share the same Memcached `servers` and `prefix`. |
| **file** | Possible, not ideal | Both hosts must see the **same directory** (NFS, SMB, etc.). Local-only paths do not work across machines. |
| **shm** (APCu) | No | Same machine only. |
| **memory** | No | Same PHP process only. |

> **Important:** `--broker` is **socket-only**. Redis and Memcached workers connect to the datastore directly — they never start a MeowBase broker process.

### Architecture sketch

```text
Producer (Server A)                         Worker (Server B)
      |                                           |
      | enqueue                                   | dequeue + handler
      v                                           v
┌─────────────────────────────────────────────────────────────┐
│  Shared backend (pick one)                                   │
│  • Redis / Memcached  — TCP to central service, no broker    │
│  • Socket broker      — php bin/queue.php --type=socket      │
│                         --broker on a reachable host         │
│  • Shared filesystem  — file driver + NFS/SMB mount            │
└─────────────────────────────────────────────────────────────┘
```

### Practical recommendations

- **Multiple servers, production:** prefer **Redis** (or Memcached if already in stack).
- **No extra infra, small deployment:** **socket** broker + workers; ensure broker does not bind only to `127.0.0.1` when producers are remote.
- **Same host, multiple processes:** `file` or `shm` is enough.
- **Cross-server `file`:** only when a shared mount is already standard ops; otherwise use Redis/Memcached.

### Config example (Redis, two servers)

Both Server A (web / `sendmail.php`) and Server B (`bin/queue.php`) use the same Queue config:

```php
'driver' => QueueFactory::DRIVER_REDIS,
'driverList' => [
    QueueFactory::DRIVER_REDIS => [
        'prefix' => 'meowbase:queue',
        'servers' => [
            ['host' => '10.0.0.50', 'port' => 6379, 'dbindex' => 1],
        ],
    ],
],
```

Server B:

```bash
php bin/queue.php --type=redis --workers=2
```

The mail flow is identical to socket — only the transport changes.

## Usage

Minimal in-process example (Memory transport for tests):

```php
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;

$transport = new MemoryQueueTransport();
$dispatcher = new QueueDispatcher($transport);
$worker = new QueueWorker($transport);
$receiver = new QueueReceiver($transport, $worker);

$receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
    return ['reply' => 'Echo: ' . $envelope->getDataValue('msg')];
});

$id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'Hello Queue']);
$receiver->run(1); // one job: process → write response → ack request
$response = $dispatcher->waitForResponse($id, 1.0);
echo $response?->getDataValue('reply'); // Echo: Hello Queue
```

### Payload encryption (`apiKey`)

Shared transports (`file`, `shm`, `memcached`, `redis`, `socket`) accept an optional per-driver `apiKey` in `driverList`. An empty string disables encryption (default). When set, only envelope **`data`** is sealed with AES-256-GCM; `id`, `type`, `service`, and `stamps` stay cleartext.

`QueueFactory::createTransport()` applies `driverList[<driver>].apiKey` via `setApiKey()` when supported. At runtime use `$transport->getApiKey()` / `$transport->setApiKey('...')`. Changing the key is a **hard cut** — ciphertext already queued under the previous key cannot be decrypted and will fail on receive.

`MemoryQueueTransport` has no `apiKey`. Do not log the key.

## Examples

### 1. Full request/response lifecycle (in-process Memory)

Use for unit tests and same-process deferral. Producer and consumer share one `$transport`.

```php
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;

$transport = new MemoryQueueTransport();
$dispatcher = new QueueDispatcher($transport);
$receiver = new QueueReceiver($transport, new QueueWorker($transport));

$receiver->registerHandler('report.build', static function (QueueEnvelope $e): array {
    return ['pdf' => '/tmp/report-' . $e->getDataValue('userId') . '.pdf'];
});

$id = $dispatcher->dispatch('report.build', 'reports', ['userId' => 42]);
$receiver->run(1);
$response = $dispatcher->waitForResponse($id, 2.0);
if ($response !== null) {
    echo $response->getDataValue('pdf');
}

// ask() = dispatch + waitForResponse. In-process you still need $receiver->run()
// elsewhere; cross-process: Web only asks, CLI worker runs in another process.
```

### 2. Non-blocking onResponse + tick

Register handlers, then drain replies without blocking the producer on `waitForResponse()`. File / APCu / Memcached / Memory poll inside `tick()`; Socket / Redis use `waitForNotify` when `supportsNotify()` is true.

```php
$id = $dispatcher->dispatch('report.build', 'reports', ['userId' => 42]);
$dispatcher->onAnyResponse(static function (QueueEnvelope $resp): void {
    // metrics / log only — does not consume
});
$dispatcher->onResponse(
    $id,
    static function (QueueEnvelope $resp): void {
        echo $resp->getDataValue('pdf');
    },
    5.0,
    static function (string $timedOutId): void {
        echo "timeout $timedOutId";
    }
);
$receiver->run(1);
$dispatcher->tick(0.05);
// waitForResponse()/ask() still work; they register a one-shot and loop tick()
```

### 3. Fire-and-forget (background mail / no reply)

```php
$dispatcher->fireAndForget('mail.send', 'mailer', [
    'to' => 'user@example.com',
    'subject' => 'Welcome',
]);
// expectResponse=false → Receiver does not write the response channel
$receiver->run(1);
```

### 4. File transport: Web dispatches, CLI worker consumes

**Config** in `meowbase-data/config/Queue/000-Queue.php`:

```php
'driver' => QueueFactory::DRIVER_FILE,
'driverList' => [
    QueueFactory::DRIVER_FILE => [
        'path' => MEOWBASE_DATA_PATH . '/spool/queue',
    ],
],
```

**Producer (web / app):**

```php
use Paheon\MeowBase2\Queue\QueueFactory;

$queueConfig = $meow->config->data['Queue'];
$queueConfig['driver'] = QueueFactory::DRIVER_FILE;
$transport = QueueFactory::createTransport($queueConfig);
$dispatcher = QueueFactory::createDispatcher($queueConfig, $transport);

$id = $dispatcher->dispatch('image.resize', 'media', ['path' => '/uploads/a.jpg']);
$response = $dispatcher->waitForResponse($id, 30.0);

$dispatcher->fireAndForget('image.resize', 'media', ['path' => '/uploads/b.jpg']);
```

**Consumer (CLI)** — built-in script forces the `file` driver and runs `QueueReceiver`:

```bash
php bin/queue.php --type=file --workers=2
php bin/queue.php --type=file --single --once --max=100
```

Custom worker with a type handler (default CLI bins rely on Container `service` bindings):

```php
$transport = QueueFactory::createTransport($queueConfig);
$worker = QueueFactory::createWorker($queueConfig, $transport, $container, $log);
$receiver = QueueFactory::createReceiver($queueConfig, $transport, $worker);
$receiver->registerHandler('image.resize', static function (QueueEnvelope $e): array {
    return ['ok' => true, 'path' => $e->getDataValue('path')];
});
while (true) {
    if ($receiver->run(1) === 0) {
        sleep(1);
    }
}
```

### 5. Cross-process sharing: shm / Memcached / Redis

Same API as File; only change `driver`.

```php
$queueConfig['driver'] = QueueFactory::DRIVER_SHM;        // APCu; CLI needs apc.enable_cli=1
// $queueConfig['driver'] = QueueFactory::DRIVER_MEMCACHED;
// $queueConfig['driver'] = QueueFactory::DRIVER_REDIS;

$transport = QueueFactory::createTransport($queueConfig);
$dispatcher = new QueueDispatcher($transport);

$id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'via-shared']);
// Other terminal: php bin/queue.php --type=apcu --single  (or --type=memcached / redis)
$response = $dispatcher->waitForResponse($id, 10.0);
```

```bash
php bin/queue.php --type=apcu --workers=2
php bin/queue.php --type=memcached --single --once
php bin/queue.php --type=redis --workers=4
```

Missing extensions or bad DSN throw `InvalidArgumentException` — no silent fallback to memory/file.

### 6. Socket broker: start broker, then dispatch / consume

```bash
# Terminal 1 — broker (RAM; optional persistMode snapshot on shutdown/mutation)
php bin/queue.php --type=socket --broker

# Terminal 2 — workers
php bin/queue.php --type=socket --workers=4
```

```php
$queueConfig['driver'] = QueueFactory::DRIVER_SOCKET;
// driverList.socket.listen must match the broker, e.g. tcp://127.0.0.1:9630
$transport = QueueFactory::createTransport($queueConfig);
$dispatcher = new QueueDispatcher($transport);

$id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'socket']);
$response = $dispatcher->waitForResponse($id, 5.0);
```

If the broker is down, `init()` / `detect()` fail.

### 7. Split ask: Web waits; worker only processes

Across processes, `ask()` blocks until timeout — keep workers running.

```php
// Web
$id = $dispatcher->dispatch('order.total', 'billing', ['orderId' => 99]);
$reply = $dispatcher->waitForResponse($id, 15.0);
$total = $reply?->getDataValue('total');
```

Worker handler:

```php
$receiver->registerHandler('order.total', static function (QueueEnvelope $e): array {
    return ['total' => 199.0, 'currency' => 'HKD'];
});
```

Inside Receiver: `receive(request)` → `processEnvelope` → `dispatch(response)` (with `replyTo`) → `ack(request)`. The Dispatcher then fetches the **same request id** from the response channel (unless you set a custom `correlationId`).

### 8. Container-resolved handler (no type registration)

Default `bin/queue.php` workers resolve handlers from `Queue.handler` in config. The shipped default registers `mail.send` → `MailSendHandler`. Envelope jobs with no matching type can still fall back to Container `service` bindings that implement `QueueEnvelopeHandlerInterface`.

```php
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;

final class MailSendHandler implements QueueEnvelopeHandlerInterface {
    public function handle(QueueEnvelope $envelope): ?array {
        return ['sent' => true];
    }
}

$container->set('mailer', new MailSendHandler());
$dispatcher->dispatch('mail.send', 'mailer', ['to' => 'a@b.c']);
```
## Queue CLI

All queue drivers share the same supervisor / worker UX via `QueueCliRunner`. Use `bin/queue.php` for every job type, including `mail.send` async delivery (`MailSendHandler` is registered automatically).

| `--type` | Driver | Notes |
|----------|--------|-------|
| `file` | `file` | Filesystem spool |
| `apcu` or `shm` | `shm` | Requires `ext-apcu`; CLI needs `apc.enable_cli=1` |
| `memcached` | `memcached` | Requires `ext-memcached` |
| `redis` | `redis` | Requires `ext-redis` or Predis |
| `socket` | `socket` | `--broker` starts the in-memory broker; otherwise supervisor/worker |
| `memory` | `memory` | In-process tests only |

> **Important:** `--broker` is **Socket-only** (`--type=socket`). Redis does **not** use a broker process; Redis workers connect directly to Redis and may use pub/sub notify inside `tick()`.

| Flag | Role | When to use |
|------|------|-------------|
| `--single` | Child receiver mode | Run a single `QueueReceiver` loop without nesting a process pool. |
| `--workers=N` | Supervisor `workerMin` | Start a supervisor pool with `N` child processes (overrides config `workerMin`). |
| `--workerMax=N` | Supervisor max workers | Set the maximum number of child processes for the supervisor pool. |
| `--once` | Exit when queue empty | Batch mode (with `--single`): process all pending jobs then exit. |
| `--max=N` | Stop after N jobs | With `--single`: limit the worker to exactly `N` jobs before exiting. |
| `--sleep=N` | Idle sleep seconds | Worker mode: seconds to sleep when idle (default 1). Supervisor mode: config `idleSleep` takes precedence when set. |

**Socket broker ops (Socket only):**
```bash
# Terminal 1: start broker (uses driverList[socket][listen], default tcp://127.0.0.1:9630)
php bin/queue.php --type=socket --broker

# Terminal 2: workers (set config driver => socket with the same listen address)
php bin/queue.php --type=socket --workers=4
```

> Redis worker startup does not need `--broker`:
> `php bin/queue.php --type=redis --workers=2`

**Socket broker persistence** (broker-only; runtime is always RAM):

| Key | Default | Meaning |
|-----|---------|---------|
| `persistMode` | `shutdown` | `shutdown`: save on graceful broker stop. `mutation`: save after each `dispatch` / `ack` / `nack` / `fail`. |
| `persistPath` | `{MEOWBASE_DATA}/spool/socket-queue-state.json` | JSON snapshot file (atomic write). |

On broker start, an existing snapshot is loaded. Messages that were `processing` are requeued to `pending`. Kill -9 / crash may lose data since the last successful save.

**Examples:**
```bash
php bin/queue.php --type=file
php bin/queue.php --type=file --workers=4
php bin/queue.php --type=file --single --once --max=100
php bin/queue.php --type=redis --workers=2
php bin/queue.php --type=file --workers=2
```

## Common members (concise)

- **QueueDispatcher**: `dispatch()`, `fireAndForget()`, `ask()`, `onResponse()`, `onAnyResponse()`, `tick()`
- **QueueReceiver**: `registerHandler()`, `run()`
- **QueueWorker**: `registerHandler()`, `run()`, `processEnvelope()`
- **QueueEnvelope**: `getDataValue()`, `hasStamp()`, `withStamp()`, `toArray()`, `createFromArray()`, `createFromJson()`
- **QueueFactory**: `createTransport()`, `createDispatcher()`, `createWorker()`, `createReceiver()`

## Public API Reference

### `Paheon\MeowBase2\Queue\QueueFactory`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `DRIVER_MEMORY` | Memory driver identifier (`memory`). |
| `const` | `DRIVER_FILE` | File driver identifier (`file`). |
| `const` | `DRIVER_SHM` | APCu shared-memory driver identifier (`shm`). |
| `const` | `DRIVER_MEMCACHED` | Memcached driver identifier (`memcached`). |
| `const` | `DRIVER_REDIS` | Redis driver identifier (`redis`). |
| `const` | `DRIVER_SOCKET` | Socket broker client driver identifier (`socket`). |
| `method` | `static createTransport(array $queueConfig): QueueTransportInterface` | Creates a transport instance based on config. |
| `method` | `static createDispatcher(array $queueConfig, ?QueueTransportInterface $transport = null): QueueDispatcher` | Creates a dispatcher instance. |
| `method` | `static createWorker(array $queueConfig, ?QueueTransportInterface $transport = null, ?ContainerInterface $container = null, ?SysLog $logger = null, array $handlers = []): QueueWorker` | Creates a worker instance. |
| `method` | `static registerHandlersFromConfig(QueueWorker $worker, array $queueConfig, ?ContainerInterface $container = null): void` | Registers handlers from `Queue.handler` config. |
| `method` | `static createReceiver(array $queueConfig, ?QueueTransportInterface $transport = null, ?QueueWorker $worker = null, ?ContainerInterface $container = null, ?SysLog $logger = null): QueueReceiver` | Creates a receiver instance. |
| `method` | `static createTransportFromConfig(Config $config): QueueTransportInterface` | Creates a transport using the global Config object. |
| `method` | `static createDispatcherFromConfig(Config $config, QueueTransportInterface $transport): QueueDispatcher` | Creates a dispatcher using the global Config object. |
| `method` | `static createWorkerFromConfig(Config $config, QueueTransportInterface $transport, ContainerInterface $container, ?SysLog $logger = null): QueueWorker` | Creates a worker using the global Config object. |
| `method` | `static createReceiverFromConfig(Config $config, QueueTransportInterface $transport, QueueWorker $worker): QueueReceiver` | Creates a receiver using the global Config object. |
| `method` | `static createProcessPool(array $queueConfig, string $scriptPath, ?string $phpBinary = null): ProcessPool` | Creates a ProcessPool instance based on queue config. |
| `method` | `static registerContainerBindings(Container $container): void` | Registers default queue service bindings in the DI container. |
| `method` | `static getDefinitionsFromContainer(): array` | Returns DI container definitions for queue services. |

### `Paheon\MeowBase2\Queue\QueueEnvelope`

Implements `\JsonSerializable`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(string $id, string $type, string $service, array $data = [], array $stamps = [])` | Initializes a new envelope. Validates UUID via ErrorCtrl. Sets `$isValid` on success. |
| `prop` | `$isValid` (bool, read-only) | Whether the envelope passed UUID validation. |
| `method` | `getDataValue(string $key, mixed $default = null): mixed` | Safely retrieves a value from the payload data. Returns `$default` when `!$isValid`. |
| `method` | `hasStamp(string $name): bool` | Checks if a specific metadata stamp exists. |
| `method` | `withStamp(string $name, mixed $value): self` | Returns a new envelope instance with the added/updated stamp. |
| `method` | `withData(array $data): self` | Returns a new envelope instance with replaced payload data. |
| `method` | `toArray(): array` | Converts the envelope to an array. |
| `method` | `fromArray(array $payload): ?self` | Instance deserializer (ErrorCtrl-aware). Prefer `createFromArray()` from transports. |
| `method` | `static createFromArray(array $payload): ?self` | Static entry for deserializing an array payload (uses ErrorCtrl; throws by default). |
| `method` | `toJson(int $flags = 0): false\|string` | Serializes the envelope to JSON. On encode failure, sets `$lastError` and uses ErrorCtrl. |
| `method` | `fromJson(string $json): ?self` | Instance deserializer from JSON (ErrorCtrl-aware). Prefer `createFromJson()`. |
| `method` | `static createFromJson(string $json): ?self` | Static entry for deserializing a JSON string. |
| `method` | `jsonSerialize(): array` | Returns data for JSON serialization. |
| `method` | `__serialize(): array` | Serializes the object for PHP `serialize()`. |
| `method` | `__unserialize(array $data): void` | Unserializes the object from PHP `unserialize()`. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string)<br>`$useException` (bool)<br>`$lastError` (string) |

### `Paheon\MeowBase2\Queue\QueueDispatcher`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(QueueTransportInterface $transport, int $defaultRetry = 0)` | Initializes the dispatcher. |
| `method` | `setDefaultRetry(int $defaultRetry): void` | Sets the default retry count for dispatched envelopes. |
| `method` | `dispatch(string $type, string $service, array $data = [], array $stamps = []): string` | Creates and dispatches a new envelope. Returns the job ID. |
| `method` | `dispatchEnvelope(QueueEnvelope $envelope): string` | Dispatches an existing envelope instance. Returns the job ID. |
| `method` | `fireAndForget(string $type, string $service, array $data = [], array $stamps = []): string` | Dispatches a job without expecting a response. |
| `method` | `ask(string $type, string $service, array $data = [], array $stamps = [], ?float $timeoutSec = 5.0): ?QueueEnvelope` | Dispatches a job and waits synchronously for a response (dispatch + `waitForResponse`). |
| `method` | `waitForResponse(string $id, ?float $timeoutSec = 5.0): ?QueueEnvelope` | Registers a one-shot handler and loops `tick()`. Timeout `<= 0` is one non-blocking poll. |
| `method` | `onResponse(string $id, callable $handler, ?float $timeoutSec = null, ?callable $onTimeout = null): int` | Registers a per-id response handler. A later `onResponse` for the same id replaces the previous without calling `$onTimeout`. |
| `method` | `onAnyResponse(callable $handler): int` | Registers a catch-all observer. Does not consume or `ack` the envelope. |
| `method` | `offResponse(int $handlerId): bool` | Removes a pending per-id or catch-all handler. |
| `method` | `tick(?float $timeoutSec = 0.0): int` | Polls pending replies (`receiveById` first). Socket/Redis may then `waitForNotify` when `supportsNotify()` is true; other drivers poll. Returns how many handlers fired. |
| `method` | `receiveResponse(string $id, ?float $timeoutSec = null): ?QueueEnvelope` | Attempts to receive a response envelope by ID once. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueReceiver`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(QueueTransportInterface $transport, QueueWorker $worker)` | Initializes the receiver. |
| `method` | `registerHandler(string $type, QueueEnvelopeHandlerInterface\|callable $handler): void` | Registers a handler for a specific job type. |
| `method` | `run(int $maxJobs = 0, ?float $timeoutSec = null): int` | Processes request jobs and dispatches responses. Returns number of jobs processed. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueWorker`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(QueueTransportInterface $transport, ?ContainerInterface $container = null, ?SysLog $logger = null, array $handlers = [])` | Initializes the worker. |
| `method` | `registerHandler(string $type, QueueEnvelopeHandlerInterface\|callable $handler): void` | Registers a handler for a specific job type. |
| `method` | `run(int $maxJobs = 0, ?float $timeoutSec = null): int` | Processes jobs without dispatching responses. Returns number of jobs processed. |
| `method` | `processEnvelope(QueueEnvelope $envelope): ?array` | Executes the appropriate handler for an envelope. Returns the payload or null on failure. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueProcessPool`

*Note: This class is deprecated. Use [`ProcessPool`](ProcessPool.md) instead.*

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(string $phpBinary, string $scriptPath, int $workers = 1, array $workerArgs = [])` | Legacy constructor for fixed worker count. |
| `method` | `tick(bool $restart = true): void` | Legacy signature. `$restart` is ignored. |
| `method` | `supervise(bool $restart = true, ?float $idlePollSec = 0.2): void` | Legacy signature. Blocks and supervises workers. |

### `Paheon\MeowBase2\Queue\FileQueueTransport`

Implements `QueueTransportInterface`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(string $rootPath)` | Initializes the transport with a root directory path. |
| `method` | `init(): bool` | Creates necessary queue directories. |
| `method` | `detect(): bool` | Checks if queue directories exist. |
| `method` | `dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string` | Writes an envelope to the pending directory. |
| `method` | `receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope` | Claims an envelope by moving it to the processing directory. |
| `method` | `receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope` | Claims a specific envelope by ID or correlation ID. |
| `method` | `ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void` | Deletes the successfully processed envelope file. |
| `method` | `nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void` | Moves the envelope back to pending or fails it. |
| `method` | `fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void` | Moves the envelope to the failed directory. |
| `method` | `getApiKey(): string` | Returns the payload encryption key (empty when disabled). |
| `method` | `setApiKey(string $apiKey): void` | Sets the payload encryption key (trimmed). Changing the key is a hard cut for existing ciphertext. |
| `method` | `__get(string $prop): mixed` | Deprecated property accessor for legacy directory paths. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\ApcuQueueTransport`

Driver `shm`. Extends `AbstractKeyedQueueTransport`. Same-machine cross-process sharing via APCu.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config = [])` | Requires `ext-apcu` and `apc.enabled`. Optional `prefix` (default `meowbase:queue`). |
| `method` | `getApiKey(): string` | Returns the payload encryption key (empty when disabled). |
| `method` | `setApiKey(string $apiKey): void` | Sets the payload encryption key (trimmed). Changing the key is a hard cut for existing ciphertext. |

### `Paheon\MeowBase2\Queue\MemcachedQueueTransport`

Driver `memcached`. Extends `AbstractKeyedQueueTransport`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config)` | Requires `ext-memcached` and valid `servers` in config. Optional `prefix`, `connectionOptions`. |
| `method` | `getApiKey(): string` | Returns the payload encryption key (empty when disabled). |
| `method` | `setApiKey(string $apiKey): void` | Sets the payload encryption key (trimmed). Changing the key is a hard cut for existing ciphertext. |

### `Paheon\MeowBase2\Queue\RedisQueueTransport`

Driver `redis`. Extends `AbstractKeyedQueueTransport`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config)` | Requires `ext-redis` or Predis and valid `servers`. Optional `prefix`, `connectionOptions`. |
| `method` | `getApiKey(): string` | Returns the payload encryption key (empty when disabled). |
| `method` | `setApiKey(string $apiKey): void` | Sets the payload encryption key (trimmed). Changing the key is a hard cut for existing ciphertext. |

### `Paheon\MeowBase2\Queue\SocketQueueTransport`

Driver `socket`. Socket broker client. Implements `QueueTransportInterface`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `getApiKey(): string` | Returns the payload encryption key (empty when disabled). |
| `method` | `setApiKey(string $apiKey): void` | Sets the payload encryption key (trimmed). Changing the key is a hard cut for existing ciphertext. |

### `Paheon\MeowBase2\Queue\MemoryQueueTransport`

Implements `QueueTransportInterface`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct()` | Initializes the in-memory transport. |
| `method` | `init(): bool` | Prepares in-memory arrays. |
| `method` | `detect(): bool` | Returns true if initialized. |
| `method` | `dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string` | Adds an envelope to the pending array. |
| `method` | `receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope` | Shifts an envelope from the pending array to processing. |
| `method` | `receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope` | Claims a specific envelope by ID or correlation ID. |
| `method` | `ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void` | Removes the successfully processed envelope. |
| `method` | `nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void` | Puts the envelope back to pending or fails it. |
| `method` | `fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void` | Moves the envelope to the failed array. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueTransportInterface`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `CHANNEL_REQUEST` | Request channel identifier (`request`). |
| `const` | `CHANNEL_RESPONSE` | Response channel identifier (`response`). |
| `method` | `init(): bool` | Create / ensure request and response channels are ready. |
| `method` | `detect(): bool` | Health check: channels exist and are usable. |
| `method` | `dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string` | Enqueue an envelope on a channel. |
| `method` | `receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope` | Pull the next available envelope on a channel. |
| `method` | `receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope` | Claim an envelope by ID or correlation ID. |
| `method` | `ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void` | Mark successfully processed. |
| `method` | `nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void` | Mark processing failed. |
| `method` | `fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void` | Permanently fail with optional reason. |

### `Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `handle(QueueEnvelope $envelope): ?array` | Handles the envelope and returns response payload (or null). |

## Config Reference

The Queue component relies on the `meowbase-data/config/Queue/000-Queue.php` file.

### `000-Queue.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `enable` | bool | `true` | Enables or disables the queue system. |
| `driver` | string | `QueueFactory::DRIVER_MEMORY` | Transport driver (`memory`, `file`, `shm`, `memcached`, `redis`, `socket`). |
| `defaultRetry` | int | `0` | Default number of retries for failed jobs. |
| `workerMin` | int | `1` | Minimum number of workers for the supervisor pool. |
| `workerMax` | int | `10` | Maximum number of workers for the supervisor pool. |
| `workers` | int | `1` | Backward-compatible alias (maps to `workerMin`). |
| `idleSleep` | int | `1` | Seconds to sleep when the queue is idle. |
| `handler` | array | `[]` | Job type → handler class or Container service id. See **Handler config** below. |
| `driverList` | array | `[...]` | Configuration arrays for specific drivers. |

**Handler config (`handler`):**

Map each job `type` string to a handler resolved at worker bootstrap:

| Value form | Example | Resolution |
|------------|---------|------------|
| Class name (string) | `MailSendHandler::class` | `$container->make(FQCN)` when not bound; otherwise `$container->get()` |
| Container service id (string) | `'myJobHandler'` | `$container->get('myJobHandler')` |
| Array | `['class' => MyHandler::class]` | Same as class name |
| Array | `['service' => 'myJobHandler']` | Same as service id |

Default `000-Queue.php` includes:

```php
'handler' => [
    Mailer::QUEUE_TYPE_SEND => MailSendHandler::class,
],
```

Add or remove entries to register handlers without editing `QueueFactory` or worker scripts.

**Driver List Configuration:**

- **`memory`**: Empty array `[]` (in-process only). No `apiKey`.
- **`file`**:
  - `path`: (string) Root directory for the file queue (default: `MEOWBASE_DATA_PATH . '/spool/queue'`).
  - `apiKey`: (string) Optional payload encryption key; empty disables (default `''`). Seals envelope `data` only (AES-256-GCM).
- **`shm`** (APCu):
  - `prefix`: (string) Key prefix (default: `meowbase:queue`). Requires `ext-apcu`. CLI workers need `apc.enable_cli=1`.
  - `apiKey`: (string) Optional payload encryption key; empty disables (default `''`).
- **`memcached`**: `prefix`, `servers[]`, `useCombinedDsn`, `connectionOptions` — same DSN shape as Cache Memcached adapter.
  - `apiKey`: (string) Optional payload encryption key; empty disables (default `''`).
- **`redis`**: `prefix`, `servers[]`, `connectionOptions` — same DSN shape as Cache Redis adapter. Prefer a distinct `dbindex` from Cache.
  - `apiKey`: (string) Optional payload encryption key; empty disables (default `''`).
- **`socket`**: `listen` (e.g. `tcp://127.0.0.1:9630`), `timeoutSec`, `persistMode` (`shutdown`|`mutation`), `persistPath`.
  - `apiKey`: (string) Optional payload encryption key; empty disables (default `''`). Broker stores sealed `data` pass-through; client seals/opens on wire.

**Cross-process notes:** Crashed workers may leave messages in `processing` state until ops intervene (no auto-reaper in v1). Queue drivers do not fall back silently to `file`/`memory` when misconfigured. For producer/worker on different hosts, see **Cross-server deployment** above.

**Note on Factory vs Config:**
The factory methods use `workerMin` and `workerMax` to configure the `ProcessPool`. The `workers` key is maintained for backward compatibility and acts as an alias for `workerMin`. `bin/queue.php` also accepts `--workers` (which overrides `workerMin` / `workers`) and `--workerMax`.
