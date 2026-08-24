<?php
/**
 * QueueFactoryTransportTest.php - PHPUnit tests for QueueFactory transports
 *
 * Covers driver constants, createTransport per driver, and error on missing extension/DSN.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class QueueFactoryTransportTest extends TestCase {

    public function testUnsupportedDriverThrows(): void {
        $this->expectException(\InvalidArgumentException::class);
        QueueFactory::createTransport(['driver' => 'unknown']);
    }

    public function testRedisWithoutServersThrows(): void {
        if (!extension_loaded('redis') && !class_exists(\Predis\Client::class)) {
            self::markTestSkipped('No Redis client');
        }
        $this->expectException(\InvalidArgumentException::class);
        QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => ['servers' => []]],
        ]);
    }

    public function testMemcachedWithoutExtensionThrows(): void {
        if (extension_loaded('memcached')) {
            self::markTestSkipped('Memcached extension is loaded');
        }
        $this->expectException(\InvalidArgumentException::class);
        QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_MEMCACHED,
            'driverList' => [QueueFactory::DRIVER_MEMCACHED => ['servers' => [['host' => '127.0.0.1', 'port' => 11211]]]],
        ]);
    }

    public function testMemoryDriverCreatesTransport(): void {
        $transport = QueueFactory::createTransport(['driver' => QueueFactory::DRIVER_MEMORY]);
        self::assertTrue($transport->detect());
    }

    public function testDriverConstantsAreDistinct(): void {
        self::assertSame('memory', QueueFactory::DRIVER_MEMORY);
        self::assertSame('file', QueueFactory::DRIVER_FILE);
        self::assertSame('shm', QueueFactory::DRIVER_SHM);
        self::assertSame('memcached', QueueFactory::DRIVER_MEMCACHED);
        self::assertSame('redis', QueueFactory::DRIVER_REDIS);
        self::assertSame('socket', QueueFactory::DRIVER_SOCKET);
    }

    public function testSocketWithoutListenThrows(): void {
        $this->expectException(\InvalidArgumentException::class);
        QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_SOCKET,
            'driverList' => [QueueFactory::DRIVER_SOCKET => []],
        ]);
    }

    public function testFactoryCreatesMemcachedWhenAvailable(): void {
        if (!extension_loaded('memcached')) {
            self::markTestSkipped('ext-memcached not available');
        }
        try {
            $transport = QueueFactory::createTransport([
                'driver' => QueueFactory::DRIVER_MEMCACHED,
                'driverList' => [
                    QueueFactory::DRIVER_MEMCACHED => [
                        'prefix' => 'test:factory:' . uniqid('', true),
                        'servers' => [['host' => '127.0.0.1', 'port' => 11211]],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            self::markTestSkipped('Memcached not reachable: ' . $e->getMessage());
        }
        self::assertTrue($transport->detect());
    }

    public function testFactoryAppliesFileApiKey(): void {
        $dir = sys_get_temp_dir() . '/meow-q-factory-key-' . uniqid('', true);
        mkdir($dir, 0775, true);
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_FILE,
            'driverList' => [
                QueueFactory::DRIVER_FILE => [
                    'path' => $dir,
                    'apiKey' => 'from-config',
                ],
            ],
        ]);
        if (!$transport instanceof FileQueueTransport) {
            self::fail('Expected FileQueueTransport from file driver');
        }
        self::assertSame('from-config', $transport->getApiKey());
    }

    public function testFactoryCreatesRedisWhenAvailable(): void {
        if (!extension_loaded('redis') && !class_exists(\Predis\Client::class)) {
            self::markTestSkipped('No Redis client');
        }
        try {
            $transport = QueueFactory::createTransport([
                'driver' => QueueFactory::DRIVER_REDIS,
                'driverList' => [
                    QueueFactory::DRIVER_REDIS => [
                        'prefix' => 'test:factory:' . uniqid('', true),
                        'servers' => [
                            ['host' => '127.0.0.1', 'port' => 6379, 'dbindex' => 15, 'tls' => false, 'options' => 'timeout=1'],
                        ],
                        'connectionOptions' => ['timeout' => 1],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            self::markTestSkipped('Redis not reachable: ' . $e->getMessage());
        }
        self::assertTrue($transport->detect());
    }
}
