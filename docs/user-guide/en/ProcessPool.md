# ProcessPool — OS-agnostic supervisor for PHP worker processes

[正體中文](../zh-Hant/ProcessPool.md)

## Design Philosophy

The `ProcessPool` component acts as a lightweight, OS-agnostic supervisor for managing multiple independent PHP child processes. It is generic and not tied to any specific queue implementation. The pool assumes only that child processes are invoked with a worker flag (default `--single`) and exit with a contract exit code used for burst scaling. Optional stdout/stderr logging is available when debugging children.

## How it works & when to use

The pool operates using a standby and burst scaling algorithm:
- **Standby workers**: The pool maintains a baseline of `workerMin` long-lived standby workers. If a standby worker dies, it is immediately restarted.
- **Burst workers & scaling**: When a burst worker exits, the pool reads its **exit code**:
  - `ProcessPool::EXIT_HAD_WORK` (`0`) → expand desired workers by `+1` (up to `workerMax`).
  - Any other code (including `ProcessPool::EXIT_IDLE` = `10`) → shrink by `-1` (down to `workerMin`).
- **Burst probe**: When idling at `workerMin` with no active burst workers, the pool periodically spawns one burst probe. If that probe exits with `EXIT_HAD_WORK`, the pool scales up.
- **Child output**: Pipes are always drained so buffers cannot block children. Set `logChildOutput = true` to SysLog stdout/stderr on exit (DEBUG).

**When to use:**
- Managing a pool of background CLI workers without OS-specific supervisors.
- Variable workloads that should stay lean when idle and scale during spikes.
- `QueueCliRunner` (e.g. `bin/queue.php --type=file`) uses `ProcessPool` as the multi-worker supervisor.

**PHP binary:** Prefer `PHP_BINARY` when the supervisor itself runs under the CLI SAPI (as `QueueCliRunner` does). Under a web SAPI, `PHP_BINARY` is often `php-cgi` / Apache module and cannot run CLI worker scripts — resolve a real CLI binary (see Examples: `demoResolvePhpCliBinary` pattern).

## Lifecycle

Supervisor loop: `start` → `tick` until stop signal → `stop`.

```text
Supervisor process (CLI)
────────────────────────
1. new ProcessPool(log, phpBinary, scriptPath, workerMin, workerMax, ...)
2. start()
   → spawn workerMin standby children
      (phpBinary scriptPath --single [workerArgs])

3. loop until SIGTERM / SIGINT / Ctrl+C:
     tick()
       · reap exited children (drain pipes; optional logChildOutput)
       · EXIT_HAD_WORK (0)  → desiredWorkers +1 (≤ workerMax)
       · EXIT_IDLE (10) / other → desiredWorkers -1 (≥ workerMin)
       · at workerMin with no burst → periodic burst probe
       · spawn to match desiredWorkers
     usleep(...)

4. stop(timeout)
   → terminate remaining children
```

| Step | Who | What |
|------|-----|------|
| Construct | app / `QueueCliRunner` | Pass `SysLog`, CLI `phpBinary`, worker script, `workerMin`/`workerMax` |
| Start | `start()` | Baseline standby workers at `workerMin` |
| Reap / scale | `tick()` | Exit codes drive burst up/down; probe when idle |
| Child contract | worker script | Exit `EXIT_HAD_WORK` (0) if work done; `EXIT_IDLE` (10) if idle |
| Flag | pool | Appends `DEFAULT_WORKER_FLAG` (`--single`) so children do not nest another pool |
| Stop | `stop()` | Graceful shutdown of all children |

## Usage

```php
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$meow = $container->get(MeowBase::class);

$pool = new ProcessPool(
    $meow->log,
    PHP_BINARY,              // OK in CLI supervisor context
    __DIR__ . '/worker.php',
    1,   // workerMin
    10,  // workerMax
    ['--sleep=2'],
    ProcessPool::DEFAULT_WORKER_FLAG,
    1,      // burstMaxJobs
    false   // logChildOutput
);

$pool->start();
$stopping = false;
while (!$stopping) {
    $pool->tick();
    usleep(200_000);
}
$pool->stop();
```

## Examples

### 1. Full supervisor loop with SIGTERM / SIGINT stop

Same pattern as `QueueCliRunner` (Unix `pcntl`; Windows Ctrl handler optional).

```php
use Paheon\MeowBase2\ProcessPool\ProcessPool;

$pool = new ProcessPool(
    $meow->log,
    PHP_BINARY,
    __DIR__ . '/worker.php',
    2,   // workerMin
    8,   // workerMax
    ['--sleep=1'],
);

$stopping = false;
if (
    function_exists('pcntl_async_signals')
    && function_exists('pcntl_signal')
    && defined('SIGTERM')
    && defined('SIGINT')
) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stopping): void {
        $stopping = true;
    });
    pcntl_signal(SIGINT, static function () use (&$stopping): void {
        $stopping = true;
    });
}

$pool->start();
while (!$stopping) {
    $pool->tick();
    usleep(200_000);
}
$pool->stop();
```

### 2. Minimal `worker.php` (IDLE vs HAD_WORK)

Children must exit with the scaling contract. The pool adds `--single` automatically.

```php
<?php
// worker.php — invoked as: php worker.php --single [--once] [--max=N] ...
use Paheon\MeowBase2\ProcessPool\ProcessPool;

$processedTotal = 0;

// ... do one batch of work (or none) ...
// e.g. pull jobs, process, increment $processedTotal

exit($processedTotal > 0 ? ProcessPool::EXIT_HAD_WORK : ProcessPool::EXIT_IDLE);
```

- `EXIT_HAD_WORK` (`0`) → pool scales up (burst).
- `EXIT_IDLE` (`10`) → pool scales down toward `workerMin`.

### 3. Pairing with `bin/queue.php` / Queue workers

`QueueCliRunner` builds a `ProcessPool` and re-executes the same script with `--single` for each child. Pass `--type=…` to select the queue driver:

```bash
# Supervisor: ProcessPool spawns children with --single
php bin/queue.php --type=file --workers=2 --workerMax=8

# Direct single worker (no nested pool)
php bin/queue.php --type=file --single --once --max=100
```

Equivalent manual wiring:

```php
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Queue\QueueFactory;

$scriptPath = dirname(__DIR__) . '/bin/queue.php';
$workerMin = (int)($queueConfig['workerMin'] ?? 1);
$workerMax = (int)($queueConfig['workerMax'] ?? 10);
$sleepSec = (int)($queueConfig['idleSleep'] ?? 1);

$pool = new ProcessPool(
    $meow->log,
    PHP_BINARY,           // QueueCliRunner always uses PHP_BINARY (CLI-only bins)
    $scriptPath,
    $workerMin,
    $workerMax,
    ['--type=file', '--sleep=' . $sleepSec],
);

$pool->start();
while (true) {
    $pool->tick();
    usleep(200_000);
}
```

Or via factory: `QueueFactory::createProcessPool($queueConfig, $scriptPath, PHP_BINARY, $log, $logChildOutput)`.

If you spawn workers from a **web** request (unusual), do not pass raw `PHP_BINARY` when it is `php-cgi` — resolve a CLI binary first (pattern from `demo.php`):

```php
function resolvePhpCliBinary(): string {
    $candidates = [];
    if (defined('PHP_BINARY') && PHP_BINARY !== '') {
        $candidates[] = PHP_BINARY;
    }
    if (defined('PHP_BINDIR') && PHP_BINDIR !== '') {
        $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR
            . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
    }
    $candidates[] = DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';

    foreach ($candidates as $bin) {
        $base = strtolower(basename($bin));
        if (preg_match('/^(php-cgi|php-win|httpd)(\.exe)?$/', $base) === 1) {
            $sibling = dirname($bin) . DIRECTORY_SEPARATOR
                . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
            if (is_file($sibling)) {
                return $sibling;
            }
            continue;
        }
        if ($base === 'php' || $base === 'php.exe') {
            return $bin;
        }
    }
    return DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';
}

$pool = new ProcessPool($meow->log, resolvePhpCliBinary(), $scriptPath, 1, 4);
```

### 4. `logChildOutput` debugging

Pipes are always drained so children cannot block on full buffers. Set `logChildOutput = true` to SysLog stdout/stderr at DEBUG when a child exits.

```php
$pool = new ProcessPool(
    $meow->log,
    PHP_BINARY,
    __DIR__ . '/worker.php',
    1,
    5,
    [],
    ProcessPool::DEFAULT_WORKER_FLAG,
    1,
    true // logChildOutput — SysLog DEBUG with stdout/stderr on reap
);

$command = $pool->buildWorkerCommand();
// e.g. ['php', '/path/to/worker.php', '--single', ...]
```

## Common members (concise)

- `start()`, `tick()`, `stop()`, `hasChildren()`, `buildWorkerCommand()`
- `EXIT_HAD_WORK` / `EXIT_IDLE` — burst scaling exit-code contract
- `logChildOutput` — when true, log drained child stdout/stderr

## Public API Reference

### `Paheon\MeowBase2\ProcessPool\ProcessPool`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `DEFAULT_WORKER_FLAG` | Default child flag (`--single`). |
| `const` | `EXIT_HAD_WORK` | Exit code `0` — child processed work; scale up. |
| `const` | `EXIT_IDLE` | Exit code `10` — child found no work; scale down. |
| `method` | `exitCodeMeansHadWork(int $exitCode): bool` | Returns true when `$exitCode === EXIT_HAD_WORK`. |
| `method` | `__construct(SysLog $log, string $phpBinary, string $scriptPath, int $workerMin = 1, int $workerMax = 10, array $workerArgs = [], string $workerFlag = self::DEFAULT_WORKER_FLAG, int $burstMaxJobs = 1, bool $logChildOutput = false)` | Initializes the process pool. |
| `method` | `getWorkers(): int` | Alias for current desired worker count. |
| `method` | `buildWorkerCommand(): array` | Standby worker command array. |
| `method` | `start(): void` | Start pool and baseline standby workers. |
| `method` | `tick(): void` | Reap, scale, spawn as needed. |
| `method` | `stop(int $timeoutSec = 5): void` | Stop all children. |
| `method` | `hasChildren(): bool` | Whether any children are running. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get`, `__set`, `massGetter`, `massSetter`, `getElemByPath`, `setElemByPath`, `isTrue` |
| `ErrorCtrl` | `throwException(...)`, `$exceptionClass` |

## Config Reference

There is no dedicated configuration file for `ProcessPool`.

When used as the file-queue supervisor, `workerMin`, `workerMax`, and `idleSleep` typically come from the [Queue configuration](Queue.md#config-reference). Pass `SysLog` and optional `logChildOutput` at construction (or via `QueueFactory::createProcessPool($queueConfig, $scriptPath, $phpBinary, $log, $logChildOutput)`).
