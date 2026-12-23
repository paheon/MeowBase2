<?php
/**
 * QueueStatusMonitor.php - Read-only queue / worker status collector
 *
 * Builds a snapshot for bin/queueStatus.php: config summary, OS process scan for
 * queue.php, and per-driver reachability + depth (inspect / ping /
 * socket snapshot). Never claims or consumes jobs.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\Transport\SocketQueueSnapshot;
use Paheon\MeowBase2\Queue\Transport\SocketQueueTransport;
use Throwable;

class QueueStatusMonitor {

    public const DEFAULT_INTERVAL_SEC = 2.0;

    /**
     * Collect a read-only status snapshot: config summary, queue.php processes,
     * and per-driver reachability and depth. Does not claim or consume jobs.
     *
     * @param array{type?: string, recentFailed?: int} $options
     * @return array{
     *   generatedAt: string,
     *   config: array{enable: bool, driver: string, filter: string|null},
     *   processes: list<array{pid: int, role: string, command: string}>,
     *   drivers: array<string, array<string, mixed>>
     * }
     */
    public function collect(MeowBase $meow, array $options = []): array {
        $queueConfig = is_array($meow->config->data['Queue'] ?? null)
            ? $meow->config->data['Queue']
            : [];
        $driverList = is_array($queueConfig['driverList'] ?? null)
            ? $queueConfig['driverList']
            : [];
        $defaultDriver = QueueFactory::resolveDriverType((string)($queueConfig['driver'] ?? QueueFactory::DRIVER_MEMORY));
        $filter = isset($options['type']) && (string)$options['type'] !== ''
            ? QueueFactory::resolveDriverType((string)$options['type'])
            : null;
        $recentFailed = max(0, (int)($options['recentFailed'] ?? 5));

        $driversToScan = $filter !== null
            ? [$filter => (array)($driverList[$filter] ?? [])]
            : $driverList;
        if ($driversToScan === [] && $filter !== null) {
            $driversToScan = [$filter => []];
        }
        if ($driversToScan === []) {
            $driversToScan = [$defaultDriver => (array)($driverList[$defaultDriver] ?? [])];
        }

        $drivers = [];
        foreach ($driversToScan as $name => $cfg) {
            $driver = QueueFactory::resolveDriverType((string)$name);
            $drivers[$driver] = $this->inspectDriver($driver, (array)$cfg, $queueConfig, $recentFailed);
        }

        return [
            'generatedAt' => date('c'),
            'config' => [
                'enable' => (bool)($queueConfig['enable'] ?? false),
                'driver' => $defaultDriver,
                'filter' => $filter,
            ],
            'processes' => $this->listQueueProcesses(),
            'drivers' => $drivers,
        ];
    }

    /**
     * Render a collect() report as a human-readable multi-line status listing.
     *
     * @param array<string, mixed> $report
     */
    public function formatText(array $report): string {
        $lines = [];
        $cfg = $report['config'] ?? [];
        $lines[] = 'MeowBase2 Queue Status  ' . ($report['generatedAt'] ?? '');
        $lines[] = str_repeat('-', 60);
        $lines[] = sprintf(
            'Config: enable=%s  defaultDriver=%s%s',
            !empty($cfg['enable']) ? 'true' : 'false',
            (string)($cfg['driver'] ?? ''),
            isset($cfg['filter']) && $cfg['filter'] !== null ? '  filter=' . $cfg['filter'] : ''
        );
        $lines[] = '';
        $lines[] = 'Processes (queue.php):';
        $procs = $report['processes'] ?? [];
        if ($procs === []) {
            $lines[] = '  (none detected)';
        } else {
            foreach ($procs as $p) {
                $lines[] = sprintf(
                    '  pid=%-7s %-10s %s',
                    (string)($p['pid'] ?? ''),
                    (string)($p['role'] ?? ''),
                    (string)($p['command'] ?? '')
                );
            }
        }
        $lines[] = '';
        $lines[] = 'Drivers:';
        foreach (($report['drivers'] ?? []) as $name => $info) {
            $lines[] = sprintf(
                '  [%s] reachable=%s  pending=%s  processing=%s  failed=%s',
                $name,
                !empty($info['reachable']) ? 'yes' : 'no',
                $this->fmtCount($info['pending'] ?? null),
                $this->fmtCount($info['processing'] ?? null),
                $this->fmtCount($info['failed'] ?? null)
            );
            if (!empty($info['listen'])) {
                $lines[] = '           listen=' . $info['listen'];
            }
            if (!empty($info['snapshot'])) {
                $snap = $info['snapshot'];
                $lines[] = sprintf(
                    '           snapshot=%s exists=%s size=%s mtime=%s',
                    (string)($snap['path'] ?? ''),
                    !empty($snap['exists']) ? 'yes' : 'no',
                    isset($snap['size']) ? (string)$snap['size'] : 'n/a',
                    (string)($snap['mtime'] ?? 'n/a')
                );
            }
            if (!empty($info['note'])) {
                $lines[] = '           note: ' . $info['note'];
            }
            if (!empty($info['error'])) {
                $lines[] = '           error: ' . $info['error'];
            }
            foreach (($info['recentFailed'] ?? []) as $fail) {
                $lines[] = sprintf(
                    '           failed: id=%s type=%s error=%s at=%s',
                    (string)($fail['id'] ?? ''),
                    (string)($fail['type'] ?? ''),
                    (string)($fail['error'] ?? ''),
                    (string)($fail['failedAt'] ?? '')
                );
            }
        }
        $lines[] = '';

        return implode(PHP_EOL, $lines);
    }

    /**
     * Encode a collect() report as pretty-printed JSON.
     *
     * @param array<string, mixed> $report
     */
    public function formatJson(array $report): string {
        return (string)json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * Scan OS processes for php queue.php / smtpQueue.php workers, skipping
     * queueStatus.php itself. Returns pid, guessed role, and command line.
     *
     * @return list<array{pid: int, role: string, command: string}>
     */
    public function listQueueProcesses(): array {
        $rows = PHP_OS_FAMILY === 'Windows'
            ? $this->listProcessesWindows()
            : $this->listProcessesUnix();

        $out = [];
        foreach ($rows as $row) {
            $cmd = $row['command'];
            $cmdNorm = str_replace('\\', '/', $cmd);
            if (
                !preg_match('/queue\.php|smtpQueue\.php/i', $cmdNorm)
                || !preg_match('/\bphp(?:\.exe)?\b/i', $cmdNorm)
            ) {
                continue;
            }
            // Skip the status monitor itself
            if (preg_match('/queueStatus\.php/i', $cmdNorm)) {
                continue;
            }
            $out[] = [
                'pid' => $row['pid'],
                'role' => $this->guessRole($cmdNorm),
                'command' => $cmd,
            ];
        }

        return $out;
    }

    /**
     * Probe one driver for reachability and queue depth. Memory is reported as
     * N/A from another process. Exceptions become an error field on the result.
     *
     * @param array<string, mixed> $driverConfig
     * @param array<string, mixed> $queueConfig
     * @return array<string, mixed>
     */
    private function inspectDriver(string $driver, array $driverConfig, array $queueConfig, int $recentFailed): array {
        try {
            return match ($driver) {
                QueueFactory::DRIVER_MEMORY => [
                    'reachable' => false,
                    'pending' => null,
                    'processing' => null,
                    'failed' => null,
                    'note' => 'memory is in-process only; N/A from another CLI',
                    'recentFailed' => [],
                ],
                QueueFactory::DRIVER_FILE => $this->inspectFile($driverConfig, $queueConfig, $recentFailed),
                QueueFactory::DRIVER_SOCKET => $this->inspectSocket($driverConfig, $recentFailed),
                QueueFactory::DRIVER_SHM,
                QueueFactory::DRIVER_REDIS,
                QueueFactory::DRIVER_MEMCACHED => $this->inspectKeyed($driver, $driverConfig, $queueConfig, $recentFailed),
                default => [
                    'reachable' => false,
                    'pending' => null,
                    'processing' => null,
                    'failed' => null,
                    'note' => 'unsupported driver for status',
                    'recentFailed' => [],
                ],
            };
        } catch (Throwable $e) {
            return [
                'reachable' => false,
                'pending' => null,
                'processing' => null,
                'failed' => null,
                'note' => null,
                'error' => $e->getMessage(),
                'recentFailed' => [],
            ];
        }
    }

    /**
     * Open the file transport and return inspect() counts plus the spool root path.
     * Does not claim jobs.
     *
     * @param array<string, mixed> $driverConfig
     * @param array<string, mixed> $queueConfig
     * @return array<string, mixed>
     */
    private function inspectFile(array $driverConfig, array $queueConfig, int $recentFailed): array {
        $merged = $queueConfig;
        $merged['driver'] = QueueFactory::DRIVER_FILE;
        $merged['driverList'] = [QueueFactory::DRIVER_FILE => $driverConfig];
        $transport = QueueFactory::createTransport($merged);
        if (!$transport instanceof FileQueueTransport) {
            return [
                'reachable' => false,
                'pending' => null,
                'processing' => null,
                'failed' => null,
                'note' => 'expected FileQueueTransport',
                'recentFailed' => [],
            ];
        }

        $info = $transport->inspect(QueueTransportInterface::CHANNEL_REQUEST, $recentFailed);
        $info['path'] = $transport->getRootPath();

        return $info;
    }

    /**
     * Ping the socket broker and, when a persist snapshot exists, load it into a
     * memory transport to estimate depth. Snapshot counts may lag when persistMode
     * is shutdown.
     *
     * @param array<string, mixed> $driverConfig
     * @return array<string, mixed>
     */
    private function inspectSocket(array $driverConfig, int $recentFailed): array {
        $listen = (string)($driverConfig['listen'] ?? '');
        $info = [
            'reachable' => false,
            'pending' => null,
            'processing' => null,
            'failed' => null,
            'note' => null,
            'listen' => $listen,
            'recentFailed' => [],
            'snapshot' => null,
        ];

        try {
            $transport = new SocketQueueTransport($driverConfig);
            $info['reachable'] = $transport->detect();
        } catch (Throwable $e) {
            $info['error'] = $e->getMessage();
            $info['note'] = 'broker not reachable';
        }

        try {
            $snapshot = SocketQueueSnapshot::fromConfig($driverConfig);
            $path = $snapshot->getPersistPath();
            $exists = $snapshot->exists();
            $info['snapshot'] = [
                'path' => $path,
                'exists' => $exists,
                'size' => $exists ? filesize($path) : null,
                'mtime' => $exists ? date('c', (int)filemtime($path)) : null,
            ];
            if ($exists) {
                $mem = new MemoryQueueTransport();
                $snapshot->loadInto($mem);
                $fromSnap = $mem->inspect(QueueTransportInterface::CHANNEL_REQUEST, $recentFailed);
                $info['pending'] = $fromSnap['pending'];
                $info['processing'] = $fromSnap['processing'];
                $info['failed'] = $fromSnap['failed'];
                $info['recentFailed'] = $fromSnap['recentFailed'];
                $info['note'] = ($info['reachable'] ? 'live broker up; ' : 'broker down; ')
                    . 'counts from persist snapshot (may lag when persistMode=shutdown)';
            } elseif ($info['reachable']) {
                $info['note'] = 'broker reachable; no snapshot file for depth (persistMode may be shutdown)';
            } else {
                $info['note'] = $info['note'] ?? 'broker not reachable and no snapshot';
            }
        } catch (Throwable $e) {
            $info['note'] = trim((string)($info['note'] ?? '') . ' snapshot: ' . $e->getMessage());
        }

        return $info;
    }

    /**
     * Create a keyed transport (shm/redis/memcached) and call inspect() when
     * available. Falls back to detect() only when inspect is missing.
     *
     * @param array<string, mixed> $driverConfig
     * @param array<string, mixed> $queueConfig
     * @return array<string, mixed>
     */
    private function inspectKeyed(string $driver, array $driverConfig, array $queueConfig, int $recentFailed): array {
        $merged = $queueConfig;
        $merged['driver'] = $driver;
        $merged['driverList'] = [$driver => $driverConfig];
        $transport = QueueFactory::createTransport($merged);
        if (!method_exists($transport, 'inspect')) {
            return [
                'reachable' => $transport->detect(),
                'pending' => null,
                'processing' => null,
                'failed' => null,
                'note' => 'inspect not available',
                'recentFailed' => [],
            ];
        }

        /** @var array<string, mixed> $info */
        $info = $transport->inspect(QueueTransportInterface::CHANNEL_REQUEST, $recentFailed);

        return $info;
    }

    /**
     * Infer broker, supervisor, smtp-worker, or worker from a normalized command line.
     */
    private function guessRole(string $cmdNorm): string {
        if (preg_match('/--broker\b/', $cmdNorm)) {
            return 'broker';
        }
        if (preg_match('/--workers?=/', $cmdNorm) && !preg_match('/--single\b/', $cmdNorm)) {
            return 'supervisor';
        }
        if (preg_match('/smtpQueue\.php/i', $cmdNorm)) {
            return 'smtp-worker';
        }

        return 'worker';
    }

    /**
     * List php.exe processes via PowerShell CIM. Returns empty on command failure.
     *
     * @return list<array{pid: int, command: string}>
     */
    private function listProcessesWindows(): array {
        $cmd = 'powershell -NoProfile -Command '
            . '"Get-CimInstance Win32_Process -Filter \\"name=\'php.exe\'\\" '
            . '| Select-Object ProcessId,CommandLine '
            . '| ConvertTo-Csv -NoTypeInformation"';
        $output = [];
        $code = 0;
        @exec($cmd, $output, $code);
        if ($code !== 0 || $output === []) {
            return [];
        }

        $rows = [];
        foreach ($output as $i => $line) {
            if ($i === 0) {
                continue;
            }
            $parsed = str_getcsv($line);
            if (count($parsed) < 2) {
                continue;
            }
            $pid = (int)$parsed[0];
            $command = (string)$parsed[1];
            if ($pid > 0 && $command !== '') {
                $rows[] = ['pid' => $pid, 'command' => $command];
            }
        }

        return $rows;
    }

    /**
     * List processes via `ps -eo pid=,args=`. Returns empty on command failure.
     *
     * @return list<array{pid: int, command: string}>
     */
    private function listProcessesUnix(): array {
        $output = [];
        $code = 0;
        @exec('ps -eo pid=,args=', $output, $code);
        if ($code !== 0) {
            return [];
        }
        $rows = [];
        foreach ($output as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^(\d+)\s+(.+)$/', $line, $m)) {
                continue;
            }
            $rows[] = ['pid' => (int)$m[1], 'command' => $m[2]];
        }

        return $rows;
    }

    /**
     * Format a depth count for text output, using `n/a` when the value is null.
     */
    private function fmtCount(mixed $v): string {
        if ($v === null) {
            return 'n/a';
        }

        return (string)(int)$v;
    }
}
