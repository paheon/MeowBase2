<?php
/**
 * ContainerTest.php - PHPUnit tests for Container
 *
 * Covers default definitions, transient bind(), and factory-created services (MeowBase,
 * Cache, Queue).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Profiler\ProfilerFile;
use Paheon\MeowBase2\Profiler\Profiler;
use Paheon\MeowBase2\Profiler\ProfilerInterface;
use Paheon\MeowBase2\SysLog\SysLog;
use PHPUnit\Framework\TestCase;

final class ContainerTest extends TestCase {

    public function testSingletonReturnsSameInstance(): void {
        $container = new Container();

        self::assertSame($container->get(Config::class), $container->get(Config::class));
        self::assertSame($container->get(Profiler::class), $container->get(Profiler::class));
        self::assertSame($container->get(ProfilerFile::class), $container->get(ProfilerFile::class));
        self::assertSame(
            $container->get(ProfilerInterface::class),
            $container->get(ProfilerInterface::class)
        );
    }

    public function testBindReturnsNewInstanceEachGet(): void {
        $container = new Container();
        $config = $container->get(Config::class);
        $config->data = [
            'Log' => [
                'path' => sys_get_temp_dir(),
                'level' => SysLog::DEBUG,
            ],
        ];

        self::assertNotSame($container->get(SysLog::class), $container->get(SysLog::class));
    }

    public function testInvalidateProfilerEntriesForcesNewProfiler(): void {
        $container = new Container();
        $config = $container->get(Config::class);
        $config->data = ['Profiler' => ['driver' => 'memory', 'enable' => true]];

        $first = $container->get(ProfilerInterface::class);
        $container->invalidateProfilerEntries();
        $second = $container->get(ProfilerInterface::class);

        self::assertNotSame($first, $second);
    }
}
