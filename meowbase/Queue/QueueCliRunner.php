<?php
/**
 * QueueCliRunner.php - Shared CLI for queue workers and socket broker
 *
 * Entry used by bin/queue.php. Parses getopt flags
 * (--type, --once, --max, --sleep, --single, --workers, --workerMax, --broker).
 * Resolves driver (--type optional; falls back to Config Queue.driver), then either
 * runs SocketQueueBroker, a ProcessPool of --single children, or a single
 * QueueWorker loop. Exits with ProcessPool codes (had-work vs idle) so the pool
 * can scale.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Queue\Transport\SocketQueueBroker;
use Paheon\MeowBase2\Queue\Transport\SocketQueueSnapshot;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;

class QueueCliRunner {

    use ErrorCtrl;

    public const ERR_CLI = 1;

    /**
     * Choose the CLI driver from a forced name, `--type`, or optionally Config
     * Queue.driver. Writes to STDERR and exits 1 when no candidate is available.
     * Returns the normalized driver type.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $queueConfig
     */
    public static function resolveCliDriver(
        ?string $forcedDriver,
        array $options,
        array $queueConfig,
        bool $allowConfigDriverDefault = false,
    ): string {
        $runner = new self();
        $runner->exceptionClass = InvalidArgumentException::class;
        $runner->useException = true;

        $fromOpt = isset($options['type']) ? (string)$options['type'] : '';
        $candidate = $forcedDriver !== null && $forcedDriver !== ''
            ? $forcedDriver
            : ($fromOpt !== ''
                ? $fromOpt
                : ($allowConfigDriverDefault ? (string)($queueConfig['driver'] ?? '') : ''));

        if ($candidate === '') {
            $runner->lastError = 'Queue CLI requires --type=file|shm|apcu|memcached|redis|socket|memory or Config Queue.driver';
            fwrite(STDERR, $runner->lastError . PHP_EOL);
            $runner->throwException($runner->lastError, self::ERR_CLI);
            exit(1);
        }

        return QueueFactory::resolveDriverType($candidate);
    }

    /**
     * CLI entry: refuse web SAPI, parse flags, resolve the driver, then run the
     * socket broker, a ProcessPool supervisor, or a single worker loop. Always exits.
     *
     * @return never
     */
    public static function run(
        MeowBase $meow,
        string $forcedDriver,
        string $scriptPath,
        string $logPrefix,
        bool $allowConfigDriverDefault = false,
    ): void {
        if ($meow->webAccess) {
            fwrite(STDERR, basename($scriptPath) . " must be run from the CLI\n");
            exit(1);
        }

        /** @var Config $config */
        $config = $meow->config;
        /** @var Container $container */
        $container = $meow->container;
        /** @var SysLog $log */
        $log = $meow->log;

        $options = getopt('', ['once', 'max::', 'sleep::', 'single', 'workers::', 'workerMax::', 'type::', 'broker']);
        $isSingle = array_key_exists('single', $options);
        $once = array_key_exists('once', $options);
        $maxJobs = max(0, (int)($options['max'] ?? 0));
        $sleepSec = max(1, (int)($options['sleep'] ?? 1));

        $queueConfig = $config->getConfigByName('Queue');
        if ($queueConfig === []) {
            $queueConfig = (array)($config->data['Queue'] ?? []);
        }

        $driver = self::resolveCliDriver($forcedDriver, $options, $queueConfig, $allowConfigDriverDefault);
        $queueConfig['driver'] = $driver;

        $log->sysLogContext(__METHOD__." - Execute {$logPrefix} with options", [
            'once' => $once,
            'max' => $maxJobs,
            'sleep' => $sleepSec,
            'single' => $isSingle,
            'workers' => $options['workers'] ?? null,
            'workerMax' => $options['workerMax'] ?? null,
            'driver' => $driver,
            'broker' => array_key_exists('broker', $options),
        ], SysLog::DEBUG);

        $log->sysLogContext(__METHOD__." - QueueConfig:", $queueConfig, SysLog::DEBUG);

        if (array_key_exists('broker', $options)) {
            if ($driver !== QueueFactory::DRIVER_SOCKET) {
                $runner = new self();
                $runner->exceptionClass = InvalidArgumentException::class;
                $runner->useException = true;
                $runner->lastError = 'Queue CLI --broker is only valid with --type=socket';
                $runner->throwException($runner->lastError, self::ERR_CLI);
                $log->sysLog(__METHOD__." - ".$runner->lastError, SysLog::ERROR);
                fwrite(STDERR, $runner->lastError . PHP_EOL);
                exit(1);
            }
            self::runBroker($queueConfig, $log, $logPrefix);
        }

        if (!$isSingle) {
            self::runSupervisor($queueConfig, $scriptPath, $logPrefix, $log, $options, $once, $maxJobs, $sleepSec);
        }

        self::runWorker($queueConfig, $container, $logPrefix, $log, $once, $maxJobs, $sleepSec);
    }

    /**
     * Start SocketQueueBroker on the configured listen address, install stop
     * signals, and persist snapshot on shutdown. Exits 0 on clean stop, 1 on failure.
     *
     * @param array<string, mixed> $queueConfig
     * @return never
     */
    private static function runBroker(array $queueConfig, SysLog $log, string $logPrefix): void {
        $socketConfig = (array)($queueConfig['driverList'][QueueFactory::DRIVER_SOCKET] ?? []);
        $listen = (string)($socketConfig['listen'] ?? 'tcp://127.0.0.1:9630');

        $log->sysLogContext(__METHOD__." - {$logPrefix} broker starting", [
            'listen' => $listen,
            'persistMode' => $socketConfig['persistMode'] ?? SocketQueueSnapshot::MODE_SHUTDOWN,
            'persistPath' => $socketConfig['persistPath'] ?? null,
        ], SysLog::INFO);

        $broker = SocketQueueBroker::fromSocketConfig(
            $listen,
            $socketConfig,
            static function (string $message) use ($log): void {
                $log->sysLog(__METHOD__." - ".$message, SysLog::ERROR);
            },
        );
        if (
            function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal')
            && defined('SIGTERM')
            && defined('SIGINT')
        ) {
            pcntl_async_signals(true);
            /** @noinspection PhpUndefinedFunctionInspection, PhpUndefinedConstantInspection */
            pcntl_signal(SIGTERM, static function () use ($broker, $log, $logPrefix): void {
                $broker->stop();
                $log->sysLog(__METHOD__." - {$logPrefix} broker stopping", SysLog::INFO);
            });
            /** @noinspection PhpUndefinedFunctionInspection, PhpUndefinedConstantInspection */
            pcntl_signal(SIGINT, static function () use ($broker, $log, $logPrefix): void {
                $broker->stop();
                $log->sysLog(__METHOD__." - {$logPrefix} broker stopping", SysLog::INFO);
            });
        }

        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(static function () use ($broker, $log, $logPrefix): void {
                $broker->stop();
                $log->sysLog(__METHOD__." - {$logPrefix} broker stopping", SysLog::INFO);
                exit(0);
            });
        }

        try {
            $broker->run();
        } catch (\Throwable $e) {
            $log->sysLog(__METHOD__." - {$logPrefix} broker shutdown snapshot failed: " . $e->getMessage(), SysLog::ERROR);
            exit(1);
        }
        $log->sysLog(__METHOD__." - {$logPrefix} broker stopped", SysLog::INFO);
        exit(0);
    }

    /**
     * Run a ProcessPool of `--single` worker children until SIGTERM/SIGINT.
     * Scales between workerMin and workerMax. Always exits 0 after stop.
     *
     * @param array<string, mixed> $queueConfig
     * @param array<string, mixed> $options
     * @return never
     */
    private static function runSupervisor(
        array $queueConfig,
        string $scriptPath,
        string $logPrefix,
        SysLog $log,
        array $options,
        bool $once,
        int $maxJobs,
        int $sleepSec,
    ): void {
        $log->sysLog(__METHOD__." - Enter {$logPrefix} supervisor mode", Syslog::DEBUG);

        $workerMin = max(1, (int)($options['workers'] ?? ($queueConfig['workerMin'] ?? ($queueConfig['workers'] ?? 1))));
        $workerMax = max($workerMin, (int)($options['workerMax'] ?? ($queueConfig['workerMax'] ?? 10)));
        $queueConfig['workerMin'] = $workerMin;
        $queueConfig['workerMax'] = $workerMax;

        $sleepSec = max(0, (int)($queueConfig['idleSleep'] ?? $sleepSec));

        $workerArgs = [
            '--type=' . $queueConfig['driver'],
            '--sleep=' . $sleepSec,
        ];
        if ($once) {
            $workerArgs[] = '--once';
        }
        if ($maxJobs > 0) {
            $workerArgs[] = '--max=' . $maxJobs;
        }

        $pool = new ProcessPool($log, PHP_BINARY, $scriptPath, $workerMin, $workerMax, $workerArgs);
        $log->sysLogContext(__METHOD__." - {$logPrefix} supervisor started", [
            'workerMin' => $workerMin,
            'workerMax' => $workerMax,
            'sleep' => $sleepSec,
            'driver' => $queueConfig['driver'],
        ], Syslog::DEBUG);

        $stopping = false;
        if (
            function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal')
            && defined('SIGTERM')
            && defined('SIGINT')
        ) {
            pcntl_async_signals(true);
            /** @noinspection PhpUndefinedFunctionInspection, PhpUndefinedConstantInspection */
            pcntl_signal(SIGTERM, static function () use (&$stopping): void {
                $stopping = true;
            });
            /** @noinspection PhpUndefinedFunctionInspection, PhpUndefinedConstantInspection */
            pcntl_signal(SIGINT, static function () use (&$stopping): void {
                $stopping = true;
            });
        }

        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(static function () use ($pool, $log, $logPrefix): void {
                $pool->stop();
                $log->sysLog(__METHOD__." - {$logPrefix} supervisor stopped", Syslog::DEBUG);
                exit(0);
            });
        }

        $pool->start();
        while (!$stopping) {
            $pool->tick();
            usleep(200_000);
        }
        $pool->stop();
        $log->sysLog(__METHOD__." - {$logPrefix} supervisor stopped", Syslog::DEBUG);
        exit(0);
    }

    /**
     * Bootstrap transport, worker, and receiver, then consume request jobs.
     * Honors `--once`, `--max`, and idle sleep. Exits with ProcessPool had-work
     * vs idle codes so a supervisor can scale.
     *
     * @param array<string, mixed> $queueConfig
     * @return never
     */
    private static function runWorker(
        array $queueConfig,
        Container $container,
        string $logPrefix,
        SysLog $log,
        bool $once,
        int $maxJobs,
        int $sleepSec,
    ): void {
        try {
            $transport = QueueFactory::createTransport($queueConfig);
            $worker = QueueFactory::createWorker($queueConfig, $transport, $container, $log);
            $receiver = QueueFactory::createReceiver($queueConfig, $transport, $worker);
        } catch (\Throwable $e) {
            $log->sysLog(__METHOD__." - {$logPrefix} worker bootstrap failed: " . $e->getMessage(), SysLog::ERROR);
            fwrite(STDERR, "{$logPrefix} worker bootstrap failed: {$e->getMessage()}" . PHP_EOL);
            exit(1);
        }

        
        $log->sysLogContext(__METHOD__." - {$logPrefix} worker started", [
            'once' => $once,
            'max' => $maxJobs,
            'sleep' => $sleepSec,
            'driver' => $queueConfig['driver'],
        ], SysLog::DEBUG);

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

            try {
                $processed = $receiver->run($limit);
            } catch (\Throwable $e) {
                $log->sysLog(__METHOD__." - {$logPrefix} worker loop failed: " . $e->getMessage(), SysLog::ERROR);
                fwrite(STDERR, "{$logPrefix} worker loop failed: {$e->getMessage()}" . PHP_EOL);
                exit(1);
            }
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

        $log->sysLog(__METHOD__." - {$logPrefix} worker stopped, processed total: {$processedTotal}", Syslog::DEBUG);
        exit($processedTotal > 0 ? ProcessPool::EXIT_HAD_WORK : ProcessPool::EXIT_IDLE);
    }
}
