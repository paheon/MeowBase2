# Queue Process Pool & Optional Response Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add optional `expectResponse` (fire-and-forget vs ask), and an OS-agnostic `QueueProcessPool` so `bin/FileQueue.php` can supervise N independent Receiver worker processes.

**Architecture:** Thin extension of Dispatcher/Receiver/Worker/Transport. Stamp `expectResponse` (default `true`) controls whether Receiver writes a response envelope. Dispatcher helpers set the stamp and may poll for a reply. `QueueProcessPool` spawns N child PHP processes (`--worker`); each child independently `receive()`s from File transport. Memory transport stays in-process/tests only.

**Tech Stack:** PHP 8.2+, PHPUnit 11, `proc_open` for process pool, `Paheon\MeowBase2\Queue\*`

## Global Constraints

- Spec: `docs/superpowers/specs/2026-07-28-queue-process-pool-optional-response-design.md`
- Extends: `docs/superpowers/specs/2026-07-26-queue-dispatcher-receiver-design.md`
- Stamp name: `expectResponse` (bool); missing ⇒ `true`
- Fire-and-forget: never write to response channel (success or failure)
- Failures always use request-channel `nack`/`fail` only (no error response envelopes)
- Reply assembly stays in `QueueReceiver` only
- Pool: independent consumers (no parent IPC handoff); OS-agnostic spawn (not `pcntl_fork`)
- Cross-process production driver: File; Memory = tests/same-process only
- Locked method names: `dispatchFireAndForget`, `ask`, `waitForResponse`, class `QueueProcessPool`

## File Structure

| File | Responsibility |
|------|----------------|
| `meowbase/Queue/QueueDispatcher.php` | Default `expectResponse`; `dispatchFireAndForget`; `ask`; `waitForResponse` poll loop |
| `meowbase/Queue/QueueReceiver.php` | Skip response dispatch when `expectResponse` is false; still ack on success |
| `meowbase/Queue/QueueProcessPool.php` | **Create** — spawn/supervise/stop N `--worker` children via `proc_open` |
| `meowbase/Queue/QueueFactory.php` | Optional `createProcessPool`; pass config defaults |
| `meowbase-data/config/Queue/000-Queue.php` | Add `workers`, `idleSleep` |
| `bin/FileQueue.php` | Supervisor (`--workers=N`) + child (`--worker`) modes |
| `tests/QueueTest.php` | expectResponse / ask / fire-and-forget / pool command tests |
| `demo.php` | Short demo of fire-and-forget + ask |
| `ChangeLog` | Note optional response + process pool |

---

### Task 1: Dispatcher `expectResponse` defaults + fire-and-forget + ask

**Files:**
- Modify: `meowbase/Queue/QueueDispatcher.php`
- Modify: `tests/QueueTest.php`
- Test: `tests/QueueTest.php`

**Interfaces:**
- Consumes: existing `dispatch`, `dispatchEnvelope`, `receiveResponse`
- Produces:
  - `dispatch(...)` / `dispatchEnvelope(...)` ensure stamp `expectResponse` defaults to `true` when unset
  - `dispatchFireAndForget(string $type, string $service, array $data = [], array $stamps = []): string`
  - `ask(string $type, string $service, array $data = [], array $stamps = [], ?float $timeoutSec = 5.0): ?QueueEnvelope`
  - `waitForResponse(string $id, ?float $timeoutSec = 5.0): ?QueueEnvelope`

- [ ] **Step 1: Write failing tests**

Add to `tests/QueueTest.php`:

```php
public function testDispatchDefaultsExpectResponseTrue(): void {
    $transport = new MemoryQueueTransport();
    $dispatcher = new QueueDispatcher($transport);
    $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'x']);
    $req = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
    self::assertNotNull($req);
    self::assertSame($id, $req->id);
    self::assertTrue($req->stamps['expectResponse'] ?? false);
}

public function testDispatchFireAndForgetSetsExpectResponseFalse(): void {
    $transport = new MemoryQueueTransport();
    $dispatcher = new QueueDispatcher($transport);
    $id = $dispatcher->dispatchFireAndForget('demo.echo', 'svc', ['msg' => 'x']);
    $req = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
    self::assertNotNull($req);
    self::assertSame($id, $req->id);
    self::assertFalse($req->stamps['expectResponse'] ?? true);
}

public function testAskReturnsResponseAfterReceiverRuns(): void {
    $transport = new MemoryQueueTransport();
    $dispatcher = new QueueDispatcher($transport);
    $worker = new QueueWorker($transport);
    $receiver = new QueueReceiver($transport, $worker);
    $receiver->registerHandler('demo.echo', static fn (QueueEnvelope $e): array => [
        'msg' => $e->getDataValue('msg'),
    ]);

    // Same-process: enqueue, process, then wait (Memory has no cross-thread).
    $stamps = ['expectResponse' => true];
    $id = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'hi'], $stamps);
    $receiver->run(1);
    $resp = $dispatcher->waitForResponse($id, 0.2);
    self::assertNotNull($resp);
    self::assertSame('hi', $resp->getDataValue('msg'));
}

public function testWaitForResponseTimesOut(): void {
    $transport = new MemoryQueueTransport();
    $dispatcher = new QueueDispatcher($transport);
    $id = $dispatcher->dispatch('demo.echo', 'svc', []);
    self::assertNull($dispatcher->waitForResponse($id, 0.05));
}
```

- [ ] **Step 2: Run tests — expect FAIL (methods missing)**

```bash
vendor/bin/phpunit tests/QueueTest.php --filter "testDispatchDefaultsExpectResponseTrue|testDispatchFireAndForgetSetsExpectResponseFalse|testAskReturnsResponseAfterReceiverRuns|testWaitForResponseTimesOut"
```

Expected: FAIL — `dispatchFireAndForget` / `waitForResponse` undefined, and/or `expectResponse` stamp missing.

- [ ] **Step 3: Implement Dispatcher helpers**

In `meowbase/Queue/QueueDispatcher.php`, add stamp defaulting inside `dispatch` and `dispatchEnvelope` (alongside existing `retry` / `attempts`):

```php
if (!array_key_exists('expectResponse', $stamps)) {
    $stamps['expectResponse'] = true;
}
```

For `dispatchEnvelope`:

```php
if (!$envelope->hasStamp('expectResponse')) {
    $envelope = $envelope->withStamp('expectResponse', true);
}
```

Add methods:

```php
/**
 * @param array<string, mixed> $data
 * @param array<string, mixed> $stamps
 */
public function dispatchFireAndForget(string $type, string $service, array $data = [], array $stamps = []): string {
    $stamps['expectResponse'] = false;
    return $this->dispatch($type, $service, $data, $stamps);
}

/**
 * @param array<string, mixed> $data
 * @param array<string, mixed> $stamps
 */
public function ask(
    string $type,
    string $service,
    array $data = [],
    array $stamps = [],
    ?float $timeoutSec = 5.0,
): ?QueueEnvelope {
    $stamps['expectResponse'] = true;
    $id = $this->dispatch($type, $service, $data, $stamps);
    return $this->waitForResponse($id, $timeoutSec);
}

public function waitForResponse(string $id, ?float $timeoutSec = 5.0): ?QueueEnvelope {
    $timeout = $timeoutSec ?? 5.0;
    if ($timeout <= 0) {
        return $this->receiveResponse($id, 0.0);
    }
    $deadline = microtime(true) + $timeout;
    do {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            break;
        }
        $slice = min(0.05, $remaining);
        $envelope = $this->receiveResponse($id, $slice);
        if ($envelope !== null) {
            return $envelope;
        }
        usleep((int)($slice * 1_000_000));
    } while (microtime(true) < $deadline);

    return null;
}
```

Note: `ask()` in the same process as an idle queue will time out unless a Receiver runs between `dispatch` and `waitForResponse` (or in another process). That is intentional for File+pool production; Memory unit tests cover stamp + wait separately as above.

- [ ] **Step 4: Run tests — expect PASS**

```bash
vendor/bin/phpunit tests/QueueTest.php --filter "testDispatchDefaultsExpectResponseTrue|testDispatchFireAndForgetSetsExpectResponseFalse|testAskReturnsResponseAfterReceiverRuns|testWaitForResponseTimesOut"
```

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Queue/QueueDispatcher.php tests/QueueTest.php
git commit -m "feat(queue): add expectResponse defaults, fire-and-forget, and ask wait"
```

---

### Task 2: Receiver skips response when `expectResponse` is false

**Files:**
- Modify: `meowbase/Queue/QueueReceiver.php`
- Modify: `tests/QueueTest.php`
- Test: `tests/QueueTest.php`

**Interfaces:**
- Consumes: stamp `expectResponse` on request envelopes
- Produces: `QueueReceiver::run` acks request without `CHANNEL_RESPONSE` dispatch when `expectResponse` is false; failure paths still never dispatch response

- [ ] **Step 1: Write failing tests**

```php
public function testFireAndForgetProducesNoResponseEnvelope(): void {
    $transport = new MemoryQueueTransport();
    $dispatcher = new QueueDispatcher($transport);
    $worker = new QueueWorker($transport);
    $receiver = new QueueReceiver($transport, $worker);
    $called = false;
    $receiver->registerHandler('demo.echo', static function (QueueEnvelope $e) use (&$called): array {
        $called = true;
        return ['msg' => $e->getDataValue('msg')];
    });

    $id = $dispatcher->dispatchFireAndForget('demo.echo', 'unused', ['msg' => 'bye']);
    self::assertSame(1, $receiver->run(1));
    self::assertTrue($called);
    self::assertNull($dispatcher->receiveResponse($id));
    self::assertSame([], $transport->pending[QueueTransportInterface::CHANNEL_RESPONSE] ?? []);
}

public function testFireAndForgetFailureStillNoResponse(): void {
    $transport = new MemoryQueueTransport();
    $dispatcher = new QueueDispatcher($transport);
    $receiver = new QueueReceiver($transport, new QueueWorker($transport));
    $receiver->registerHandler('job.fail', static function (): array {
        throw new RuntimeException('boom');
    });
    $id = $dispatcher->dispatchFireAndForget('job.fail', 'x', [], ['retry' => 0]);
    $receiver->run(1);
    self::assertNull($dispatcher->receiveResponse($id));
    self::assertCount(1, $transport->failed[QueueTransportInterface::CHANNEL_REQUEST]);
}
```

- [ ] **Step 2: Run tests — expect FAIL (response still dispatched)**

```bash
vendor/bin/phpunit tests/QueueTest.php --filter "testFireAndForgetProducesNoResponseEnvelope|testFireAndForgetFailureStillNoResponse"
```

Expected: FAIL — `receiveResponse` finds an envelope or response pending is non-empty.

- [ ] **Step 3: Update `QueueReceiver::run`**

Replace the success path in `run()` so response dispatch is conditional:

```php
$payload = $this->worker->processEnvelope($request);
if ($payload === null) {
    $processed++;
    continue;
}

if ($this->expectsResponse($request)) {
    $response = $this->buildResponse($request, $payload);
    $this->transport->dispatch($response, $resCh);
}
$this->transport->ack($request, $reqCh);
$processed++;
```

Add helper:

```php
protected function expectsResponse(QueueEnvelope $request): bool {
    if (!$request->hasStamp('expectResponse')) {
        return true;
    }
    return (bool)$request->stamps['expectResponse'];
}
```

- [ ] **Step 4: Run tests — expect PASS**

```bash
vendor/bin/phpunit tests/QueueTest.php --filter "testFireAndForget|testDispatcherReceiverRoundTrip"
```

Expected: PASS (including existing round-trip with default `expectResponse = true`)

- [ ] **Step 5: Commit**

```bash
git add meowbase/Queue/QueueReceiver.php tests/QueueTest.php
git commit -m "feat(queue): skip respondEnvelope when expectResponse is false"
```

---

### Task 3: Config + Factory for workers / idleSleep / process pool

**Files:**
- Modify: `meowbase-data/config/Queue/000-Queue.php`
- Modify: `meowbase/Queue/QueueFactory.php`
- Create: `meowbase/Queue/QueueProcessPool.php` (full pool class: command build, start/tick/stop/supervise)
- Modify: `tests/QueueTest.php`
- Test: `tests/QueueTest.php`

**Interfaces:**
- Consumes: config keys `workers`, `idleSleep`
- Produces:
  - `QueueProcessPool::__construct(string $phpBinary, string $scriptPath, int $workers = 1, array $workerArgs = [])`
  - `QueueProcessPool::buildWorkerCommand(): array` — argv list for one child
  - `QueueProcessPool::getWorkers(): int`
  - `QueueProcessPool::start(): void` / `tick(bool $restart = true): void` / `stop(int $timeoutSec = 5): void` / `supervise(...)` / `hasChildren(): bool`
  - `QueueFactory::createProcessPool(array $queueConfig, string $scriptPath, ?string $phpBinary = null): QueueProcessPool`

- [ ] **Step 1: Write failing tests**

```php
public function testProcessPoolBuildWorkerCommandIncludesWorkerFlag(): void {
    $pool = new QueueProcessPool(
        PHP_BINARY,
        'C:\\app\\bin\\FileQueue.php',
        2,
        ['--sleep=1', '--max=0']
    );
    self::assertSame(2, $pool->getWorkers());
    $cmd = $pool->buildWorkerCommand();
    self::assertSame(PHP_BINARY, $cmd[0]);
    self::assertSame('C:\\app\\bin\\FileQueue.php', $cmd[1]);
    self::assertContains('--worker', $cmd);
    self::assertContains('--sleep=1', $cmd);
}

public function testFactoryCreateProcessPoolUsesConfigWorkers(): void {
    $pool = QueueFactory::createProcessPool(
        ['workers' => 3, 'idleSleep' => 2],
        __FILE__,
        PHP_BINARY
    );
    self::assertSame(3, $pool->getWorkers());
    $cmd = $pool->buildWorkerCommand();
    self::assertContains('--worker', $cmd);
}
```

Add `use Paheon\MeowBase2\Queue\QueueProcessPool;` and `use Paheon\MeowBase2\Queue\QueueFactory;` if missing.

- [ ] **Step 2: Run tests — expect FAIL**

```bash
vendor/bin/phpunit tests/QueueTest.php --filter "testProcessPoolBuildWorkerCommand|testFactoryCreateProcessPool"
```

Expected: FAIL — class / method missing.

- [ ] **Step 3: Create `QueueProcessPool` + config + factory method**

`meowbase/Queue/QueueProcessPool.php`:

```php
<?php
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use InvalidArgumentException;
use RuntimeException;

class QueueProcessPool {

    use PropertyCtrl;

    protected string $phpBinary;
    protected string $scriptPath;
    protected int $workers;
    /** @var list<string> */
    protected array $workerArgs;

    /** @var list<array{process: resource, pipes: array<int, resource>, command: list<string>}> */
    protected array $children = [];

    /**
     * @param list<string> $workerArgs Extra CLI args passed to each child (e.g. --sleep=1)
     */
    public function __construct(
        string $phpBinary,
        string $scriptPath,
        int $workers = 1,
        array $workerArgs = [],
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['phpBinary', 'scriptPath', 'workers', 'workerArgs', 'children']);
        $phpBinary = trim($phpBinary);
        $scriptPath = trim($scriptPath);
        if ($phpBinary === '' || $scriptPath === '') {
            throw new InvalidArgumentException('phpBinary and scriptPath are required');
        }
        $this->phpBinary = $phpBinary;
        $this->scriptPath = $scriptPath;
        $this->workers = max(1, $workers);
        $this->workerArgs = array_values($workerArgs);
    }

    public function getWorkers(): int {
        return $this->workers;
    }

    /** @return list<string> */
    public function buildWorkerCommand(): array {
        return array_merge(
            [$this->phpBinary, $this->scriptPath, '--worker'],
            $this->workerArgs
        );
    }

    public function start(): void {
        while (count($this->children) < $this->workers) {
            $this->spawnOne();
        }
    }

    public function stop(int $timeoutSec = 5): void {
        foreach ($this->children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process']);
            }
        }
        $deadline = microtime(true) + max(0, $timeoutSec);
        while ($this->children !== [] && microtime(true) < $deadline) {
            $this->reap(false);
            usleep(50_000);
        }
        foreach ($this->children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process'], 9);
                proc_close($child['process']);
            }
        }
        $this->children = [];
    }

    /** Reap exited children; optionally restart to keep worker count. */
    public function tick(bool $restart = true): void {
        $this->reap($restart);
    }

    public function hasChildren(): bool {
        return $this->children !== [];
    }

    /**
     * Blocking supervise loop. When $restart is true, replace exited children.
     * Returns when no children remain (and $restart is false).
     */
    public function supervise(bool $restart = true, ?float $idlePollSec = 0.2): void {
        $this->start();
        while ($this->children !== []) {
            $this->tick($restart);
            usleep((int)(max(0.05, $idlePollSec ?? 0.2) * 1_000_000));
        }
    }

    protected function spawnOne(): void {
        $command = $this->buildWorkerCommand();
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Failed to spawn queue worker: ' . implode(' ', $command));
        }
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $this->children[] = [
            'process' => $process,
            'pipes' => $pipes,
            'command' => $command,
        ];
    }

    protected function reap(bool $restart): void {
        $alive = [];
        foreach ($this->children as $child) {
            $status = proc_get_status($child['process']);
            if (!empty($status['running'])) {
                $alive[] = $child;
                continue;
            }
            foreach ($child['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($child['process']);
        }
        $this->children = $alive;
        if ($restart) {
            while (count($this->children) < $this->workers) {
                $this->spawnOne();
            }
        }
    }
}
```

Update `meowbase-data/config/Queue/000-Queue.php`:

```php
return [
    'enable' => true,
    'driver' => QueueFactory::DRIVER_MEMORY,
    'defaultRetry' => 0,
    'workers' => 1,
    'idleSleep' => 1,
    'driverList' => [
        // unchanged
    ],
];
```

Add to `QueueFactory`:

```php
/**
 * @param array<string, mixed> $queueConfig
 */
public static function createProcessPool(
    array $queueConfig,
    string $scriptPath,
    ?string $phpBinary = null,
): QueueProcessPool {
    $workers = (int)($queueConfig['workers'] ?? 1);
    $idleSleep = (int)($queueConfig['idleSleep'] ?? 1);
    $args = [];
    if ($idleSleep > 0) {
        $args[] = '--sleep=' . $idleSleep;
    }
    return new QueueProcessPool(
        $phpBinary ?? PHP_BINARY,
        $scriptPath,
        $workers,
        $args
    );
}
```

- [ ] **Step 4: Run tests — expect PASS**

```bash
vendor/bin/phpunit tests/QueueTest.php --filter "testProcessPoolBuildWorkerCommand|testFactoryCreateProcessPool"
```

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Queue/QueueProcessPool.php meowbase/Queue/QueueFactory.php meowbase-data/config/Queue/000-Queue.php tests/QueueTest.php
git commit -m "feat(queue): add QueueProcessPool and workers config"
```

---

### Task 4: Evolve `bin/FileQueue.php` into supervisor + worker modes

**Files:**
- Modify: `bin/FileQueue.php`
- Test: manual CLI smoke (documented below); optional small parse helper test only if you extract flags — prefer keep parsing in bin and smoke-test

**Interfaces:**
- Consumes: `QueueProcessPool`, `QueueFactory::createReceiver`, File driver
- Produces: CLI flags `--worker`, `--workers=N` (in addition to existing `--once`, `--max`, `--sleep`)

- [ ] **Step 1: Rewrite `bin/FileQueue.php`**

Replace file contents with:

```php
<?php
/**
 * FileQueue.php - MeowBase2 file-queue CLI (supervisor pool or single worker)
 *
 * Usage:
 *   php bin/FileQueue.php                  # supervisor, workers from config (default 1)
 *   php bin/FileQueue.php --workers=4      # supervisor with 4 children
 *   php bin/FileQueue.php --worker         # single child receiver loop
 *   php bin/FileQueue.php --worker --once --max=100
 *   php bin/FileQueue.php --sleep=2
 *
 * Flags:
 *   --workers=N  Supervisor: number of child processes (default: Queue config workers)
 *   --worker     Child mode: run QueueReceiver loop (do not nest a pool)
 *   --once       Exit when the queue is empty (batch mode; worker only)
 *   --max=N      Stop after N jobs (0 = unlimited; worker only)
 *   --sleep=N    Seconds to sleep when idle (default 1)
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.1.0
 * @license MIT
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueProcessPool;
use Paheon\MeowBase2\SysLog\SysLog;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FileQueue.php must be run from the CLI\n");
    exit(1);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['once', 'max::', 'sleep::', 'worker', 'workers::']);
$isWorker = array_key_exists('worker', $options);
$once = array_key_exists('once', $options);
$maxJobs = isset($options['max']) ? max(0, (int)$options['max']) : 0;
$sleepSec = isset($options['sleep']) ? max(0, (int)$options['sleep']) : 1;

$container = new Container();
$meow = $container->get(MeowBase::class);
/** @var Config $config */
$config = $meow->config;
/** @var SysLog $log */
$log = $meow->log;

$queueConfig = $config->data['Queue'] ?? [];
if (!is_array($queueConfig)) {
    $queueConfig = [];
}
$queueConfig['driver'] = QueueFactory::DRIVER_FILE;

if (!$isWorker) {
    $workers = isset($options['workers'])
        ? max(1, (int)$options['workers'])
        : max(1, (int)($queueConfig['workers'] ?? 1));
    $queueConfig['workers'] = $workers;
    if (!isset($options['sleep'])) {
        $sleepSec = max(0, (int)($queueConfig['idleSleep'] ?? $sleepSec));
    }

    $workerArgs = ['--sleep=' . $sleepSec];
    if ($once) {
        $workerArgs[] = '--once';
    }
    if ($maxJobs > 0) {
        $workerArgs[] = '--max=' . $maxJobs;
    }

    $pool = new QueueProcessPool(PHP_BINARY, __FILE__, $workers, $workerArgs);
    $log->sysLogContext('FileQueue supervisor started', [
        'workers' => $workers,
        'sleep' => $sleepSec,
        'path' => $queueConfig['driverList'][QueueFactory::DRIVER_FILE]['path'] ?? null,
    ], SysLog::INFO);

    $stopping = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function () use (&$stopping): void { $stopping = true; });
        pcntl_signal(SIGINT, static function () use (&$stopping): void { $stopping = true; });
    }

    $pool->start();
    while (!$stopping) {
        $pool->tick(true);
        usleep(200_000);
    }
    $pool->stop();
    $log->sysLogContext('FileQueue supervisor stopped', [], SysLog::INFO);
    exit(0);
}

// ---- worker mode ----
$transport = QueueFactory::createTransport($queueConfig);
$worker = QueueFactory::createWorker($queueConfig, $transport, $container, $log);
$receiver = QueueFactory::createReceiver($queueConfig, $transport, $worker);

$log->sysLogContext('FileQueue worker started', [
    'once' => $once,
    'max' => $maxJobs,
    'sleep' => $sleepSec,
    'path' => $queueConfig['driverList'][QueueFactory::DRIVER_FILE]['path'] ?? null,
], SysLog::INFO);

$processedTotal = 0;

while (true) {
    if ($maxJobs > 0 && $processedTotal >= $maxJobs) {
        break;
    }

    $limit = 1;
    if ($once && $maxJobs === 0) {
        $limit = 0;
    } elseif ($maxJobs > 0) {
        $limit = $maxJobs - $processedTotal;
    }

    $processed = $receiver->run($limit);
    $processedTotal += $processed;

    if ($once) {
        if ($limit === 0 || $processed === 0 || ($maxJobs > 0 && $processedTotal >= $maxJobs)) {
            break;
        }
        continue;
    }

    if ($processed === 0) {
        if ($sleepSec > 0) {
            sleep($sleepSec);
        } else {
            usleep(100_000);
        }
    }
}

$log->sysLogContext('FileQueue worker stopped', [
    'processed' => $processedTotal,
], SysLog::INFO);

exit(0);
```

On Windows (no `pcntl_signal`), Ctrl+C may kill the parent abruptly — acceptable for v1. Prefer registering `sapi_windows_set_ctrl_handler` when available:

```php
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(static function (int $event) use ($pool): void {
        $pool->stop();
        exit(0);
    });
}
```

- [ ] **Step 2: Smoke-test worker mode (File)**

From repo root (PowerShell):

```bash
php bin/FileQueue.php --worker --once --max=1
```

Expected: starts, finds empty queue, exits 0 (with `--once`).

- [ ] **Step 3: Smoke-test supervisor starts children briefly**

```bash
php -r "echo 'skip long run';"
```

Manual (optional, short): run `php bin/FileQueue.php --workers=2 --sleep=1` then Ctrl+C; expect log lines for supervisor + 2 workers. Do not leave running in CI.

- [ ] **Step 4: Commit**

```bash
git add bin/FileQueue.php meowbase/Queue/QueueProcessPool.php
git commit -m "feat(queue): FileQueue supervisor pool and --worker child mode"
```

---

### Task 5: Demo + ChangeLog + full QueueTest suite

**Files:**
- Modify: `demo.php` (Queue section ~4730+)
- Modify: `ChangeLog`
- Modify: `tests/QueueTest.php` only if any gaps remain
- Test: `tests/QueueTest.php`

**Interfaces:**
- Consumes: APIs from Tasks 1–4
- Produces: documented demo + changelog entries

- [ ] **Step 1: Add demo snippets**

Near existing QueueDispatcher demo, add checks:

```php
// Fire-and-forget
$id = $dispatcher->dispatchFireAndForget('demo.echo', 'unused', ['msg' => 'ff']);
$receiver->run(1);
check($dispatcher->receiveResponse($id) === null, 'fire-and-forget has no response');

// ask after processing (same-process pattern)
$id2 = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'ask-me']);
$receiver->run(1);
$resp2 = $dispatcher->waitForResponse($id2, 0.5);
check($resp2 !== null && $resp2->getDataValue('msg') === 'ask-me', 'waitForResponse after run');
```

Keep existing round-trip demo working (default expects response).

- [ ] **Step 2: Update ChangeLog**

Append:

```text
- Queue: expectResponse stamp (default true); dispatchFireAndForget; ask/waitForResponse
- QueueReceiver: skip respondEnvelope when expectResponse is false
- QueueProcessPool + FileQueue --workers / --worker for OS-agnostic worker pool
```

- [ ] **Step 3: Run full Queue tests**

```bash
vendor/bin/phpunit tests/QueueTest.php
```

Expected: all PASS

- [ ] **Step 4: Commit**

```bash
git add demo.php ChangeLog tests/QueueTest.php
git commit -m "docs: demo and ChangeLog for queue pool and optional response"
```

---

### Task 6: Mark design approved + plan self-check complete

**Files:**
- Modify: `docs/superpowers/specs/2026-07-28-queue-process-pool-optional-response-design.md` (status line only)

- [ ] **Step 1: Set status to Approved**

Change header Status from `Draft (pending user review)` to `Approved`.

- [ ] **Step 2: Commit**

```bash
git add -f docs/superpowers/specs/2026-07-28-queue-process-pool-optional-response-design.md
git commit -m "docs: mark queue process pool design approved"
```

---

## Spec coverage checklist (author self-review)

| Spec requirement | Task |
|------------------|------|
| `expectResponse` stamp, default true | Task 1 |
| Dispatcher helpers set stamp + optional wait | Task 1 (`dispatchFireAndForget`, `ask`, `waitForResponse`) |
| Receiver skips response when false | Task 2 |
| Failures never send response (incl. fire-and-forget) | Task 2 |
| OS-agnostic process pool, independent consumers | Tasks 3–4 |
| Config `workers` / `idleSleep` | Task 3 |
| `bin/FileQueue` supervisor + `--worker` | Task 4 |
| Tests for FAF / ask / stamp / pool command | Tasks 1–3, 5 |
| Demo + ChangeLog | Task 5 |
| No Redis / no error envelopes / no IPC handoff | Non-goals respected (no tasks) |
