<?php
/**
 * SysLogFactoryTest.php - PHPUnit tests for SysLogFactory
 *
 * Covers Config mapping and container definition for SysLog.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\SysLog\SysLogFactory;
use PHPUnit\Framework\TestCase;

final class SysLogFactoryTest extends TestCase {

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

    public function testGetLogSettingsReturnsLogSection(): void {
        $config = new Config();
        $config->data = [
            'Log' => [
                'path' => '/tmp/x',
                'level' => SysLog::INFO,
            ],
        ];

        $settings = $config->getConfigByName('Log');
        self::assertSame('/tmp/x', $settings['path'] ?? null);
        self::assertSame(SysLog::INFO, $settings['level'] ?? null);
    }

    public function testGetLogSettingsReturnsEmptyWhenMissing(): void {
        $config = new Config();
        $config->data = [
            'Log' => [],
        ];

        self::assertSame([], $config->getConfigByName('Log'));
    }

    public function testCreateFromConfigAppliesConstructorAndProperties(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-syslog-test-' . uniqid('', true);
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        $config = new Config();
        $config->data = [
            'Log' => [
                'path' => $dir,
                'level' => SysLog::WARNING,
                'option' => ['filename' => 'unit-test.log'],
                'enable' => false,
                'stack' => true,
                'depth' => 3,
            ],
        ];

        $log = SysLogFactory::createFromConfig($config);

        self::assertInstanceOf(SysLog::class, $log);
        self::assertFalse($log->enable);
        self::assertTrue($log->stack);
        self::assertSame(3, $log->depth);
        self::assertSame(SysLog::WARNING, $log->getThreshold());
    }
}
