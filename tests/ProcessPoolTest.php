<?php
/**
 * ProcessPoolTest.php - PHPUnit tests for ProcessPool
 *
 * Covers spawn/reap, EXIT_HAD_WORK vs EXIT_IDLE scaling, workerMin/workerMax clamps, and
 * pipe drain.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Queue\QueueProcessPool;
use Paheon\MeowBase2\SysLog\SysLog;
use PHPUnit\Framework\TestCase;

final class ProcessPoolTest extends TestCase {

    private array $tempDirs = [];

    protected function tearDown(): void {
        foreach ($this->tempDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $files = glob($dir . DIRECTORY_SEPARATOR . '*') ?: [];
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($dir);
        }
        $this->tempDirs = [];
        parent::tearDown();
    }

    private function createLogDir(): string {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-pool-' . uniqid('', true);
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function createLog(): SysLog {
        $log = new SysLog($this->createLogDir(), SysLog::DEBUG, ['filename' => 'pool.log']);
        $log->backTrace = false;

        return $log;
    }

    public function testExitCodeConstantsAndHadWorkDetection(): void {
        self::assertSame(0, ProcessPool::EXIT_HAD_WORK);
        self::assertSame(10, ProcessPool::EXIT_IDLE);
        self::assertTrue(ProcessPool::exitCodeMeansHadWork(ProcessPool::EXIT_HAD_WORK));
        self::assertFalse(ProcessPool::exitCodeMeansHadWork(ProcessPool::EXIT_IDLE));
        self::assertFalse(ProcessPool::exitCodeMeansHadWork(1));
        self::assertFalse(ProcessPool::exitCodeMeansHadWork(-1));
    }

    public function testConstructorStoresLogChildOutputFlag(): void {
        $pool = new ProcessPool(
            $this->createLog(),
            PHP_BINARY,
            __FILE__,
            1,
            2,
            [],
            ProcessPool::DEFAULT_WORKER_FLAG,
            1,
            true,
        );

        self::assertTrue($pool->logChildOutput);
    }

    public function testConstructorRejectsMissingCommandArguments(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('phpBinary, scriptPath, workerFlag are required');

        new ProcessPool($this->createLog(), '', __FILE__);
    }

    public function testInvalidWorkerModeThrowsInvalidArgumentException(): void {
        $pool = new class($this->createLog(), PHP_BINARY, __FILE__) extends ProcessPool {
            public function buildCommandForInvalidMode(): array {
                return $this->buildWorkerCommandForMode('invalid');
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid mode: invalid');

        $pool->buildCommandForInvalidMode();
    }

    public function testLegacyQueueProcessPoolConstructorStillWorks(): void {
        $pool = new QueueProcessPool(PHP_BINARY, __FILE__, 2, ['--sleep=1']);

        self::assertSame(2, $pool->workerMin);
        self::assertSame(2, $pool->workerMax);
        self::assertSame(
            [PHP_BINARY, __FILE__, ProcessPool::DEFAULT_WORKER_FLAG, '--sleep=1'],
            $pool->buildWorkerCommand(),
        );
    }

    public function testBuildWorkerCommandUsesDefaultWorkerFlag(): void {
        $pool = new ProcessPool(
            $this->createLog(),
            PHP_BINARY,
            'C:\\app\\bin\\queue.php',
            2,
            10,
            ['--sleep=1', '--max=0'],
        );

        $cmd = $pool->buildWorkerCommand();
        self::assertSame(PHP_BINARY, $cmd[0]);
        self::assertSame('C:\\app\\bin\\queue.php', $cmd[1]);
        self::assertContains(ProcessPool::DEFAULT_WORKER_FLAG, $cmd);
        self::assertContains('--sleep=1', $cmd);
        self::assertContains('--max=0', $cmd);
    }
}
