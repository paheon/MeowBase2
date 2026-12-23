<?php
/**
 * ProcessPool.php - OS-agnostic PHP child-process supervisor
 *
 * Generic pool: children are launched with a worker flag (default --single) and
 * report load via exit codes. Keeps workerMin standby workers; EXIT_HAD_WORK (0)
 * grows toward workerMax, EXIT_IDLE (10) shrinks. Idle pools periodically probe
 * with one burst worker. Pipes are always drained; logChildOutput can log
 * stdout/stderr on exit. Does not embed a queue implementation.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\ProcessPool
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\ProcessPool;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Syslog\Syslog;
use InvalidArgumentException;
use RuntimeException;

class ProcessPool {
    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_REQUIRED = 1;
    public const ERR_INVALID_MODE = 2;
    public const ERR_SPAWN = 3;

    public const DEFAULT_WORKER_FLAG = '--single';

    /** Child processed at least one job — scale burst up. */
    public const EXIT_HAD_WORK = 0;

    /** Child found no work — scale burst down. */
    public const EXIT_IDLE = 10;

    private const MODE_STANDBY = 'standby';
    private const MODE_BURST = 'burst';

    protected Syslog $log;
    protected string $phpBinary;
    protected string $scriptPath;
    protected string $workerFlag;
    protected int $workerMin;
    protected int $workerMax;
    /** @var list<string> */
    protected array $workerArgs;
    protected int $burstMaxJobs;
    protected bool $logChildOutput;

    /** @var list<array{mode: string, process: resource, pipes: array<int, resource>, command: list<string>}> */
    protected array $children = [];

    protected int $desiredWorkers;

    /**
     * Stores worker launch settings, clamps min/max counts, and enables RuntimeException on errors.
     * Throws InvalidArgumentException when phpBinary, scriptPath, or workerFlag is empty.
     *
     * @param list<string> $workerArgs Base CLI args passed to each worker.
     *     - Standby workers get these args as-is.
     *     - Burst workers will auto-add `--once` and `--max=<burstMaxJobs>`
     *       if they are missing in $workerArgs.
     * @param bool $logChildOutput When true, drain and SysLog child stdout/stderr on exit.
     */
    public function __construct(
        Syslog $log,
        string $phpBinary,
        string $scriptPath,
        int $workerMin = 1,
        int $workerMax = 10,
        array $workerArgs = [],
        string $workerFlag = self::DEFAULT_WORKER_FLAG,
        int $burstMaxJobs = 1,
        bool $logChildOutput = false,
    ) {
        $this->useException = true;
        $this->exceptionClass = RuntimeException::class;
        $this->denyWrite = array_merge($this->denyWrite, [
            'log',
            'phpBinary',
            'scriptPath',
            'workerFlag',
            'workerMin',
            'workerMax',
            'workerArgs',
            'burstMaxJobs',
            'logChildOutput',
            'children',
            'desiredWorkers',
        ]);

        $this->log = $log;
        $this->phpBinary = trim($phpBinary);
        $this->scriptPath = trim($scriptPath);
        $this->workerFlag = trim($workerFlag);
        $this->workerMin = max(1, $workerMin);
        $this->workerMax = max($this->workerMin, $workerMax);
        $this->workerArgs = array_values($workerArgs);
        $this->burstMaxJobs = max(1, $burstMaxJobs);
        $this->logChildOutput = $logChildOutput;
        $this->desiredWorkers = $this->workerMin;

        if (!$this->phpBinary || !$this->scriptPath || !$this->workerFlag) {
            $this->lastError = 'phpBinary, scriptPath, workerFlag are required';
            $this->exceptionClass = InvalidArgumentException::class;
            $this->throwException($this->lastError, self::ERR_REQUIRED);
        }
    }

    /**
     * Returns true when $exitCode equals EXIT_HAD_WORK (0), meaning the child processed at least one job.
     */
    public static function exitCodeMeansHadWork(int $exitCode): bool {
        return $exitCode === self::EXIT_HAD_WORK;
    }

    /**
     * Backward-compatible alias.
     */
    public function getWorkers(): int {
        return $this->desiredWorkers;
    }

    /**
     * Returns the standby-mode argv used to launch a worker: php binary, script, worker flag, then workerArgs.
     *
     * @return list<string>
     */
    public function buildWorkerCommand(): array {
        return $this->buildWorkerCommandForMode(self::MODE_STANDBY);
    }

    /**
     * Blocking supervise loop pattern:
     * - call start()
     * - then call tick() periodically
     * - call stop() when done
     */
    public function start(): void {
        $this->log->sysLogContext(__METHOD__." - Starting the process pool", [
            'workerMin' => $this->workerMin,
            'workerMax' => $this->workerMax,
            'workerArgs' => $this->workerArgs,
            'workerFlag' => $this->workerFlag,
            'burstMaxJobs' => $this->burstMaxJobs,
            'logChildOutput' => $this->logChildOutput,
        ], Syslog::DEBUG);
        $this->desiredWorkers = $this->workerMin;
        while (count($this->children) < $this->workerMin) {
            $this->spawnOne(self::MODE_STANDBY);
        }
        $this->log->sysLogContext(__METHOD__." - Successfully started the process pool", [
            'desiredWorkers' => $this->desiredWorkers,
            'children' => $this->children,
        ], Syslog::DEBUG);
    }

    /**
     * Reaps exited children, restores standby workers to workerMin, then spawns burst workers up to the target count.
     * When the pool is idle at workerMin and workerMax is higher, temporarily raises the target by one as a probe.
     */
    public function tick(): void {
        //$this->log->sysLogContext(__METHOD__." - Tick the process pool", ['children' => $this->children], Syslog::DEBUG);
        $this->reapExited(true);

        $aliveTotal = count($this->children);
        $aliveStandby = 0;
        $aliveBurst = 0;
        foreach ($this->children as $child) {
            if ($child['mode'] === self::MODE_STANDBY) {
                $aliveStandby++;
            } elseif ($child['mode'] === self::MODE_BURST) {
                $aliveBurst++;
            }
        }

        while ($aliveStandby < $this->workerMin) {
            $this->spawnOne(self::MODE_STANDBY);
            $aliveTotal++;
            $aliveStandby++;
        }

        $targetTotal = $this->clampDesiredToBounds();

        if ($aliveBurst === 0 && $targetTotal === $this->workerMin && $this->workerMax > $this->workerMin) {
            $targetTotal = $this->workerMin + 1;
        }

        while ($aliveTotal < $targetTotal) {
            $this->spawnOne(self::MODE_BURST);
            $aliveTotal++;
        }
        $this->log->sysLogContext(__METHOD__." - Successfully ticked the process pool", [
            'aliveTotal' => $aliveTotal,
            'aliveStandby' => $aliveStandby,
            'aliveBurst' => $aliveBurst,
            'targetTotal' => $targetTotal,
        ], Syslog::DEBUG);
    }

    /**
     * Sends SIGTERM to every child, waits up to $timeoutSec while reaping, then SIGKILLs leftovers and closes pipes.
     * Clears the children list when finished.
     */
    public function stop(int $timeoutSec = 5): void {
        $this->log->sysLogContext(__METHOD__." - Stopping the process pool", ['children' => $this->children], Syslog::DEBUG);

        foreach ($this->children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process']);
            }
        }

        $deadline = microtime(true) + max(0, $timeoutSec);
        while ($this->children !== [] && microtime(true) < $deadline) {
            $this->reapExited(false);
            usleep(50_000);
        }

        foreach ($this->children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process'], 9);
                $this->drainChildPipes($child['pipes']);
                foreach ($child['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($child['process']);
            }
        }
        $this->children = [];

        $this->log->sysLog(__METHOD__." - Successfully stopped the process pool", Syslog::DEBUG);
    }

    /**
     * Returns true when at least one child process is still tracked.
     */
    public function hasChildren(): bool {
        return $this->children !== [];
    }

    /**
     * Builds the worker argv for $mode. Burst mode adds --once and --max=burstMaxJobs when those flags are missing.
     * Throws InvalidArgumentException for an unknown mode.
     *
     * @return list<string>
     */
    protected function buildWorkerCommandForMode(string $mode): array {
        $args = $this->workerArgs;
        if ($mode === self::MODE_BURST) {
            if (!in_array('--once', $args, true)) {
                $args[] = '--once';
            }
            $hasMax = false;
            foreach ($args as $arg) {
                if (str_starts_with($arg, '--max=')) {
                    $hasMax = true;
                    break;
                }
            }
            if (!$hasMax) {
                $args[] = '--max=' . $this->burstMaxJobs;
            }
        } elseif ($mode !== self::MODE_STANDBY) {
            $this->lastError = 'Invalid mode: ' . $mode;
            $this->exceptionClass = InvalidArgumentException::class;
            $this->throwException($this->lastError, self::ERR_INVALID_MODE);
        }

        return array_merge(
            [$this->phpBinary, $this->scriptPath, $this->workerFlag],
            $args
        );
    }

    /**
     * Clamps desiredWorkers into [workerMin, workerMax] and returns the clamped value.
     */
    protected function clampDesiredToBounds(): int {
        if ($this->desiredWorkers < $this->workerMin) {
            $this->desiredWorkers = $this->workerMin;
        }
        if ($this->desiredWorkers > $this->workerMax) {
            $this->desiredWorkers = $this->workerMax;
        }

        return $this->desiredWorkers;
    }

    /**
     * Starts one worker in $mode with piped stdio, sets pipes non-blocking, and appends the child to the pool.
     * Throws RuntimeException when proc_open fails.
     *
     * @throws RuntimeException
     */
    protected function spawnOne(string $mode): void {
        $command = $this->buildWorkerCommandForMode($mode);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $this->log->sysLogContext(__METHOD__." - Spawning a worker", ['command' => $command], Syslog::DEBUG);

        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            $this->lastError = 'Failed to spawn worker: ' . implode(' ', $command);
            $this->exceptionClass = RuntimeException::class;
            $this->throwException($this->lastError, self::ERR_SPAWN);
            return;
        }

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                stream_set_blocking($pipe, false);
            }
        }

        $child = [
            'mode' => $mode,
            'process' => $process,
            'pipes' => $pipes,
            'command' => $command,
        ];
        $this->children[] = $child;
        $this->log->sysLogContext(__METHOD__." - Successfully spawned a worker", $child, Syslog::DEBUG);
    }

    /**
     * Closes finished children, drains their pipes, and optionally scales desiredWorkers from burst exit codes.
     * EXIT_HAD_WORK grows the pool toward workerMax; any other burst exit shrinks it toward workerMin.
     *
     * @param bool $adjustDesired Whether to adjust desired worker count based on burst exits.
     */
    protected function reapExited(bool $adjustDesired): void {
        $alive = [];

        foreach ($this->children as $child) {
            $status = proc_get_status($child['process']);
            if (!empty($status['running'])) {
                $alive[] = $child;
                continue;
            }

            // First status call after exit has the real exitcode; later calls may return -1.
            $exitCode = (int)($status['exitcode'] ?? -1);
            $output = $this->drainChildPipes($child['pipes']);

            foreach ($child['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            $closeCode = proc_close($child['process']);
            if ($exitCode < 0) {
                $exitCode = $closeCode;
            }

            if ($this->logChildOutput && ($output['stdout'] !== '' || $output['stderr'] !== '')) {
                $this->log->sysLogContext(__METHOD__." - Worker output", [
                    'mode' => $child['mode'],
                    'exitCode' => $exitCode,
                    'stdout' => $output['stdout'],
                    'stderr' => $output['stderr'],
                    'command' => $child['command'],
                ], Syslog::DEBUG);
            }

            $this->log->sysLogContext(__METHOD__." - Closed a worker", [
                'mode' => $child['mode'],
                'exitCode' => $exitCode,
                'hadWork' => self::exitCodeMeansHadWork($exitCode),
            ], Syslog::DEBUG);

            if ($adjustDesired && $child['mode'] === self::MODE_BURST) {
                if (self::exitCodeMeansHadWork($exitCode)) {
                    $this->desiredWorkers = min($this->workerMax, $this->desiredWorkers + 1);
                } else {
                    $this->desiredWorkers = max($this->workerMin, $this->desiredWorkers - 1);
                }
            }
        }

        $this->children = $alive;
        $this->log->sysLogContext(__METHOD__." - Successfully reaped exited children", [
            'children' => $this->children,
            'desiredWorkers' => $this->desiredWorkers,
        ], Syslog::DEBUG);
    }

    /**
     * Drain stdout/stderr so pipe buffers cannot block children.
     *
     * @param array<int, resource> $pipes
     * @return array{stdout: string, stderr: string}
     */
    protected function drainChildPipes(array $pipes): array {
        $stdout = '';
        $stderr = '';

        foreach ($pipes as $idx => $pipe) {
            if (!is_resource($pipe)) {
                continue;
            }

            $prev = stream_get_meta_data($pipe);
            stream_set_blocking($pipe, true);
            $contents = stream_get_contents($pipe);
            stream_set_blocking($pipe, (bool)($prev['blocked'] ?? false));

            if (!is_string($contents)) {
                $contents = '';
            }

            if ($idx === 1) {
                $stdout .= $contents;
            } elseif ($idx === 2) {
                $stderr .= $contents;
            }
        }

        return ['stdout' => $stdout, 'stderr' => $stderr];
    }
}
