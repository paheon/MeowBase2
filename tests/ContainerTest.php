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

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Mail\MailBox;
use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\Profiler\ProfilerFile;
use Paheon\MeowBase2\Profiler\Profiler;
use Paheon\MeowBase2\Profiler\ProfilerInterface;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\SysLog\SysLog;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeferredFactoriesStayUnloadedUntilResolved(): void {
        $container = new Container();

        self::assertFalse(class_exists(\Paheon\MeowBase2\Cache\CacheFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\CachedDB\CachedDBFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Mail\MailerFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Mail\MailBoxFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Queue\QueueFactory::class, false));
        self::assertTrue(class_exists(\Paheon\MeowBase2\Profiler\ProfilerFactory::class, false));
        self::assertTrue(class_exists(\Paheon\MeowBase2\SysLog\SysLogFactory::class, false));

        self::assertTrue($container->has(Cache::class));
        self::assertTrue($container->has(CachedDBInterface::class));
        self::assertTrue($container->has(Mailer::class));
        self::assertTrue($container->has(MailBox::class));
        self::assertTrue($container->has(QueueTransportInterface::class));
        self::assertTrue($container->has(QueueDispatcher::class));
        self::assertTrue($container->has(QueueWorker::class));
        self::assertTrue($container->has(QueueReceiver::class));

        self::assertFalse(class_exists(\Paheon\MeowBase2\Cache\CacheFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Queue\QueueFactory::class, false));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testGetCacheDoesNotLoadMailOrQueueFactories(): void {
        $container = new Container();
        $config = $container->get(Config::class);
        $config->data = [
            'Cache' => [
                'enable' => true,
                'adapter' => Cache::ADAPTER_ARRAY,
                'lifeTime' => 60,
                'adapterList' => [
                    Cache::ADAPTER_ARRAY => [
                        'defaultLifetime' => 60,
                        'storeSerialized' => false,
                        'maxLifetime' => 0,
                        'maxItems' => 0,
                    ],
                ],
            ],
        ];

        $cache = $container->get(Cache::class);

        self::assertInstanceOf(Cache::class, $cache);
        self::assertTrue(class_exists(\Paheon\MeowBase2\Cache\CacheFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Queue\QueueFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Mail\MailerFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Mail\MailBoxFactory::class, false));
        self::assertFalse(class_exists(\Paheon\MeowBase2\CachedDB\CachedDBFactory::class, false));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConstructorDefinitionOverridesLazyCache(): void {
        $sentinel = new \stdClass();
        $container = new Container([
            Cache::class => $sentinel,
        ]);

        self::assertSame($sentinel, $container->get(Cache::class));
        self::assertFalse(class_exists(\Paheon\MeowBase2\Cache\CacheFactory::class, false));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testQueueOverrideKeepsTheOtherQueueServices(): void {
        $sentinel = new \stdClass();
        $container = new Container([
            QueueDispatcher::class => $sentinel,
        ]);

        self::assertSame($sentinel, $container->get(QueueDispatcher::class));
        self::assertInstanceOf(
            QueueTransportInterface::class,
            $container->get(QueueTransportInterface::class)
        );
        self::assertSame($sentinel, $container->get(QueueDispatcher::class));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMailerGetLoadsTheQueueFactory(): void {
        $container = new Container();
        $config = $container->get(Config::class);
        $config->data = [
            'Queue' => ['driver' => 'memory'],
            'Mail' => [
                'Mailer' => [
                    'mode' => Mailer::MODE_MAIL,
                    'spoolPath' => sys_get_temp_dir(),
                ],
            ],
        ];

        self::assertFalse(class_exists(\Paheon\MeowBase2\Queue\QueueFactory::class, false));

        $mailer = $container->get(Mailer::class);

        self::assertInstanceOf(Mailer::class, $mailer);
        self::assertTrue(class_exists(\Paheon\MeowBase2\Mail\MailerFactory::class, false));
        self::assertTrue(class_exists(\Paheon\MeowBase2\Queue\QueueFactory::class, false));
    }
}
