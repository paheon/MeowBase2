<?php
/**
 * QueueProcessPool - OS-agnostic supervisor for N independent queue worker processes
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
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
