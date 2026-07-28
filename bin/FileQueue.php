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
 * Handler resolution:
 *   The type-handler map is empty by design because registrations are local to
 *   this process. Jobs therefore use the Container service fallback: each
 *   envelope "service" must name a container binding that implements
 *   QueueEnvelopeHandlerInterface. Applications that customize this script may
 *   register type handlers on $receiver before the loop starts.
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
        pcntl_signal(SIGTERM, static function () use (&$stopping): void {
            $stopping = true;
        });
        pcntl_signal(SIGINT, static function () use (&$stopping): void {
            $stopping = true;
        });
    }
    if (function_exists('sapi_windows_set_ctrl_handler')) {
        sapi_windows_set_ctrl_handler(static function () use ($pool, $log): void {
            $pool->stop();
            $log->sysLogContext('FileQueue supervisor stopped', [], SysLog::INFO);
            exit(0);
        });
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
