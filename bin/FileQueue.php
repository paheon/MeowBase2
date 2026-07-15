<?php
/**
 * FileQueue.php - MeowBase2 file-queue CLI worker
 *
 * Usage:
 *   php bin/FileQueue.php
 *   php bin/FileQueue.php --once --max=100
 *   php bin/FileQueue.php --sleep=2
 *
 * Flags:
 *   --once       Exit when the queue is empty (batch mode)
 *   --max=N      Stop after N jobs (0 = unlimited)
 *   --sleep=N    Seconds to sleep when idle in daemon mode (default 1)
 *
 * Handler resolution:
 *   The type-handler map is empty by design because registrations are local to
 *   this process. Jobs therefore use the Container service fallback: each
 *   envelope "service" must name a container binding that implements
 *   QueueEnvelopeHandlerInterface. Applications that customize this script may
 *   register type handlers on $manager before the worker loop starts.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\SysLog\SysLog;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FileQueue.php must be run from the CLI\n");
    exit(1);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['once', 'max::', 'sleep::']);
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

// Build a dedicated file-transport worker.
$transport = QueueFactory::createTransport($queueConfig);
$manager = QueueFactory::createManager($queueConfig, $transport);
$worker = QueueFactory::createWorker($queueConfig, $transport, $container, $log);
$worker->useHandlersFrom($manager);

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

    $processed = $worker->run($limit);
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
