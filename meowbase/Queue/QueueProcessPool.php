<?php
/**
 * QueueProcessPool.php - Deprecated alias of ProcessPool
 *
 * Compatibility subclass of Paheon\MeowBase2\ProcessPool\ProcessPool.
 * New code should construct ProcessPool directly. Kept so older queue CLI wiring
 * and tests still resolve the old class name.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\SysLog\SysLog;

/**
 * @deprecated Use {@see ProcessPool} instead.
 */
class QueueProcessPool extends ProcessPool {
    /**
     * Legacy constructor: fixed worker count (workerMin == workerMax).
     *
     * @param list<string> $workerArgs
     * @param SysLog|null $log Optional logger for compatibility callers.
     */
    public function __construct(
        string $phpBinary,
        string $scriptPath,
        int $workers = 1,
        array $workerArgs = [],
        ?SysLog $log = null,
    ) {
        if ($log === null) {
            $log = new SysLog(sys_get_temp_dir(), SysLog::DEBUG, ['filename' => 'queue-process-pool.log']);
            $log->enable = false;
            $log->backTrace = false;
        }

        parent::__construct(
            $log,
            $phpBinary,
            $scriptPath,
            $workers,
            $workers,
            $workerArgs
        );
    }

    /**
     * Legacy signature: `$restart` is ignored (generic pool has automatic burst scaling).
     */
    public function tick(bool $restart = true): void {
        parent::tick();
    }

    /**
     * Legacy signature.
     *
     * Note: `$restart` is ignored in this compatibility wrapper.
     */
    public function supervise(bool $restart = true, ?float $idlePollSec = 0.2): void {
        $this->start();
        while ($this->hasChildren()) {
            $this->tick();
            usleep((int)(max(0.05, $idlePollSec ?? 0.2) * 1_000_000));
        }
    }
}

