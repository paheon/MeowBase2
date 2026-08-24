# ProcessPool — 跨平台 PHP worker 進程池監督者

[English](../en/ProcessPool.md)

## 設計理念 (Design Philosophy)

`ProcessPool` 是輕量、跨平台的子進程監督者，不綁定特定佇列實作。契約很簡單：子進程以 worker flag（預設 `--single`）啟動，結束時用 **exit code** 回報是否有處理到工作，供 burst 擴縮使用。需要除錯時可選擇把 child 的 stdout／stderr 寫入 SysLog。

## 運作原理及應用場景 (How it works & when to use)

- **Standby workers**：維持至少 `workerMin` 個常駐 worker；死亡會立即補上。
- **Burst 擴縮**：burst worker 結束時讀 **exit code**：
  - `ProcessPool::EXIT_HAD_WORK`（`0`）→ `desiredWorkers + 1`（上限 `workerMax`）
  - 其他碼（含 `EXIT_IDLE` = `10`）→ `desiredWorkers - 1`（下限 `workerMin`）
- **Burst probe**：閒置在 `workerMin` 且沒有 burst 時，會定期開一個 probe；若回 `EXIT_HAD_WORK` 就擴張。
- **輸出**：pipe 一律會 drain，避免塞滿；`logChildOutput = true` 時才把 stdout／stderr 記到 SysLog（DEBUG）。

**應用場景：** 需要自行管理背景 CLI worker、負載起伏時自動擴縮。`QueueCliRunner`（例如 `bin/queue.php --type=file`）以 `ProcessPool` 作為多 worker 監督者。

**PHP binary：** 監督者本身在 CLI SAPI 下執行時，使用 `PHP_BINARY` 即可（與 `QueueCliRunner` 相同）。在 web SAPI 下，`PHP_BINARY` 常是 `php-cgi`／Apache 模組，無法跑 CLI worker 腳本——請先解析真正的 CLI binary（見應用例子：`demoResolvePhpCliBinary` 模式）。

## 生命週期概覽 (Lifecycle)

監督迴圈：`start` → 持續 `tick` 直到停止訊號 → `stop`。

```text
Supervisor 進程（CLI）
────────────────────────
1. new ProcessPool(log, phpBinary, scriptPath, workerMin, workerMax, ...)
2. start()
   → 啟動 workerMin 個 standby children
      (phpBinary scriptPath --single [workerArgs])

3. 迴圈直到 SIGTERM / SIGINT / Ctrl+C：
     tick()
       · 回收已結束的 children（drain pipes；可選 logChildOutput）
       · EXIT_HAD_WORK (0)  → desiredWorkers +1（≤ workerMax）
       · EXIT_IDLE (10)／其他 → desiredWorkers -1（≥ workerMin）
       · 停在 workerMin 且無 burst → 定期 burst probe
       · 補進程至 desiredWorkers
     usleep(...)

4. stop(timeout)
   → 終止剩餘 children
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 建構 | 應用／`QueueCliRunner` | 傳入 `SysLog`、CLI `phpBinary`、worker 腳本、`workerMin`／`workerMax` |
| 啟動 | `start()` | 以 `workerMin` 補齊 standby |
| 回收／擴縮 | `tick()` | 依 exit code 擴縮；閒置時 probe |
| Child 契約 | worker 腳本 | 有工作結束用 `EXIT_HAD_WORK`（0）；無工作用 `EXIT_IDLE`（10） |
| Flag | pool | 附加 `DEFAULT_WORKER_FLAG`（`--single`），避免 child 再巢狀開 pool |
| 停止 | `stop()` | 優雅關閉所有 children |

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$meow = $container->get(MeowBase::class);

$pool = new ProcessPool(
    $meow->log,
    PHP_BINARY,              // CLI 監督者情境下可用
    __DIR__ . '/worker.php',
    1,
    10,
    ['--sleep=2'],
    ProcessPool::DEFAULT_WORKER_FLAG,
    1,
    false // logChildOutput
);

$pool->start();
$stopping = false;
while (!$stopping) {
    $pool->tick();
    usleep(200_000);
}
$pool->stop();
```

## 應用例子 (Examples)

### 1. 完整監督迴圈（SIGTERM／SIGINT 停止）

與 `QueueCliRunner` 相同模式（Unix `pcntl`；Windows 可選 Ctrl handler）。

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

### 2. 最小 `worker.php`（IDLE vs HAD_WORK）

Child 必須以擴縮契約的 exit code 結束。Pool 會自動加上 `--single`。

```php
<?php
// worker.php — 啟動命令：php worker.php --single [--once] [--max=N] ...
use Paheon\MeowBase2\ProcessPool\ProcessPool;

$processedTotal = 0;

// ... 處理一批工作（或沒有）...
// 例如領取 jobs、處理、遞增 $processedTotal

exit($processedTotal > 0 ? ProcessPool::EXIT_HAD_WORK : ProcessPool::EXIT_IDLE);
```

- `EXIT_HAD_WORK`（`0`）→ pool 擴張（burst）。
- `EXIT_IDLE`（`10`）→ pool 向 `workerMin` 收縮。

### 3. 搭配 `bin/queue.php`／Queue workers

`QueueCliRunner` 建立 `ProcessPool`，並以 `--single` 重跑同一腳本作為 child。以 `--type=…` 選擇 queue driver：

```bash
# 監督者：ProcessPool 以 --single 啟動 children
php bin/queue.php --type=file --workers=2 --workerMax=8

# 直接單一 worker（不巢狀 pool）
php bin/queue.php --type=file --single --once --max=100
```

等價手動接線：

```php
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Queue\QueueFactory;

$scriptPath = dirname(__DIR__) . '/bin/queue.php';
$workerMin = (int)($queueConfig['workerMin'] ?? 1);
$workerMax = (int)($queueConfig['workerMax'] ?? 10);
$sleepSec = (int)($queueConfig['idleSleep'] ?? 1);

$pool = new ProcessPool(
    $meow->log,
    PHP_BINARY,           // QueueCliRunner 一律用 PHP_BINARY（CLI-only bins）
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

或經 factory：`QueueFactory::createProcessPool($queueConfig, $scriptPath, PHP_BINARY, $log, $logChildOutput)`。

若從 **web** 請求啟動 workers（少見），且 `PHP_BINARY` 是 `php-cgi`，不可直接傳入——先解析 CLI binary（`demo.php` 的模式）：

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

### 4. `logChildOutput` 除錯

Pipe 一律會 drain，避免 child 因緩衝塞滿而卡住。設 `logChildOutput = true` 時，child 結束會把 stdout／stderr 以 DEBUG 寫入 SysLog。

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
    true // logChildOutput — 回收時 SysLog DEBUG 記錄 stdout／stderr
);

$command = $pool->buildWorkerCommand();
// 例如 ['php', '/path/to/worker.php', '--single', ...]
```

## 常用 members（精簡）

- `start()` / `tick()` / `stop()` / `hasChildren()` / `buildWorkerCommand()`
- `EXIT_HAD_WORK` / `EXIT_IDLE`
- `logChildOutput`

## Public API Reference

### `Paheon\MeowBase2\ProcessPool\ProcessPool`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `DEFAULT_WORKER_FLAG` | 預設 child flag（`--single`）。 |
| `const` | `EXIT_HAD_WORK` | Exit code `0` — 有處理到工作，擴張。 |
| `const` | `EXIT_IDLE` | Exit code `10` — 無工作，收縮。 |
| `method` | `exitCodeMeansHadWork(int $exitCode): bool` | 是否為 `EXIT_HAD_WORK`。 |
| `method` | `__construct(SysLog $log, string $phpBinary, string $scriptPath, int $workerMin = 1, int $workerMax = 10, array $workerArgs = [], string $workerFlag = self::DEFAULT_WORKER_FLAG, int $burstMaxJobs = 1, bool $logChildOutput = false)` | 初始化進程池。 |
| `method` | `getWorkers(): int` | 目前 desired worker 數別名。 |
| `method` | `buildWorkerCommand(): array` | Standby worker 命令。 |
| `method` | `start(): void` | 啟動並補齊 standby。 |
| `method` | `tick(): void` | 回收、擴縮、補進程。 |
| `method` | `stop(int $timeoutSec = 5): void` | 停止所有 child。 |
| `method` | `hasChildren(): bool` | 是否仍有 child。 |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get`, `__set`, `massGetter`, `massSetter`, `getElemByPath`, `setElemByPath`, `isTrue` |
| `ErrorCtrl` | `throwException(...)`, `$exceptionClass` |

## Config Reference

`ProcessPool` 沒有專用設定檔。

作為 file-queue 監督者時，`workerMin`／`workerMax`／`idleSleep` 通常來自 [Queue 設定](Queue.md#config-reference)。建構時傳入 `SysLog`，以及可選的 `logChildOutput`（或 `QueueFactory::createProcessPool($queueConfig, $scriptPath, $phpBinary, $log, $logChildOutput)`）。
