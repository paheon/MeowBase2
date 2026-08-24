<?php
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueCliRunner;
use Paheon\MeowBase2\Queue\QueueFactory;
use PHPUnit\Framework\TestCase;

final class QueueCliTypeTest extends TestCase {

    public function testResolveDriverTypeAcceptsKnownDrivers(): void {
        self::assertSame(QueueFactory::DRIVER_FILE, QueueFactory::resolveDriverType('file'));
        self::assertSame(QueueFactory::DRIVER_SHM, QueueFactory::resolveDriverType('shm'));
        self::assertSame(QueueFactory::DRIVER_SHM, QueueFactory::resolveDriverType('apcu'));
        self::assertSame(QueueFactory::DRIVER_REDIS, QueueFactory::resolveDriverType('redis'));
    }

    public function testResolveDriverTypeRejectsUnknown(): void {
        $this->expectException(InvalidArgumentException::class);
        QueueFactory::resolveDriverType('nope');
    }

    public function testResolveCliDriverForcedWins(): void {
        self::assertSame(
            QueueFactory::DRIVER_FILE,
            QueueCliRunner::resolveCliDriver('file', ['type' => 'redis'], ['driver' => 'memory'])
        );
    }

    public function testResolveCliDriverTypeFromOptions(): void {
        self::assertSame(
            QueueFactory::DRIVER_REDIS,
            QueueCliRunner::resolveCliDriver('', ['type' => 'redis'], ['driver' => 'memory'])
        );
    }

    public function testResolveCliDriverConfigWhenAllowed(): void {
        self::assertSame(
            QueueFactory::DRIVER_FILE,
            QueueCliRunner::resolveCliDriver('', [], ['driver' => 'file'], true)
        );
    }

    public function testResolveCliDriverThrowsWhenMissing(): void {
        $this->expectException(InvalidArgumentException::class);
        QueueCliRunner::resolveCliDriver('', [], ['driver' => 'file'], false);
    }
}
