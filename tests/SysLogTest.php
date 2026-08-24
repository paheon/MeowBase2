<?php
/**
 * SysLogTest.php - PHPUnit tests for SysLog
 *
 * Covers PSR-3 methods vs sysLog tracing, thresholds, and file output.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\SysLog\SysLog;
use PHPUnit\Framework\TestCase;

final class SysLogTest extends TestCase {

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
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-syslog-' . uniqid('', true);
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function createSysLog(string $dir, string $level = SysLog::DEBUG): SysLog {
        return new SysLog($dir, $level, ['filename' => 'test.log']);
    }

    private function readLatestLog(string $dir): string {
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.log') ?: [];
        self::assertNotEmpty($files);

        return (string)file_get_contents($files[0]);
    }

    public function testSysLogWritesMessageWhenEnabled(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir);
        $log->backTrace = false;

        $log->sysLog('unit test message', SysLog::INFO);

        $content = $this->readLatestLog($dir);
        self::assertStringContainsString('unit test message', $content);
    }

    public function testSysLogDoesNothingWhenDisabled(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir);
        $log->enable = false;
        $log->backTrace = false;

        $log->sysLog('should not appear', SysLog::INFO);

        $files = glob($dir . DIRECTORY_SEPARATOR . '*.log') ?: [];
        foreach ($files as $file) {
            $content = (string)file_get_contents($file);
            self::assertStringNotContainsString('should not appear', $content);
        }
    }

    public function testSysLogContextIncludesContextArray(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir);
        $log->backTrace = false;

        $log->sysLogContext('with context', ['user' => 'meow'], SysLog::DEBUG);

        $content = $this->readLatestLog($dir);
        self::assertStringContainsString('with context', $content);
        self::assertStringContainsString('meow', $content);
    }

    public function testSetThresholdUpdatesLevel(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir, SysLog::ERROR);

        $log->setThreshold(SysLog::WARNING);

        self::assertSame(SysLog::WARNING, $log->getThreshold());
    }

    public function testSetThresholdIgnoresInvalidLevel(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir, SysLog::INFO);

        $log->setThreshold('not-a-level');

        self::assertSame(SysLog::INFO, $log->getThreshold());
    }

    public function testLevelMethodsRespectEnableFlag(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir);
        $log->enable = false;
        $log->backTrace = false;

        $log->info('silent info');
        $log->error('silent error');

        $files = glob($dir . DIRECTORY_SEPARATOR . '*.log') ?: [];
        foreach ($files as $file) {
            $content = (string)file_get_contents($file);
            self::assertStringNotContainsString('silent info', $content);
            self::assertStringNotContainsString('silent error', $content);
        }
    }

    public function testBackTraceAddsCallerInfoWhenEnabled(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir);
        $log->backTrace = true;
        $log->fullStack = false;

        $log->sysLog('traced message', SysLog::DEBUG);

        $content = $this->readLatestLog($dir);
        self::assertStringContainsString('SysLogTest.php', $content);
        self::assertStringContainsString('Line:', $content);
        self::assertStringContainsString('traced message', $content);
    }

    public function testFullStackKeepsFirstCallerFileInfo(): void {
        $dir = $this->createLogDir();
        $log = $this->createSysLog($dir);
        $log->backTrace = true;
        $log->fullStack = true;
        $log->depth = 2;

        $log->sysLog('full stack message', SysLog::INFO);

        $content = $this->readLatestLog($dir);
        self::assertStringContainsString('SysLogTest.php', $content);
        self::assertStringContainsString('Line:', $content);
        self::assertStringContainsString('Continue...', $content);
        self::assertStringContainsString('#1', $content);
        self::assertStringContainsString('full stack message', $content);
    }
}
