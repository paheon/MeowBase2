<?php
/**
 * SocketQueueSnapshotTest.php - PHPUnit tests for SocketQueueSnapshot
 *
 * Covers JSON write/read of pending envelopes used by the broker.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\Transport\SocketQueueSnapshot;
use PHPUnit\Framework\TestCase;

final class SocketQueueSnapshotTest extends TestCase {

    private string $tempDir = '';

    protected function tearDown(): void {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function testExportImportRoundTrip(): void {
        $store = new MemoryQueueTransport();
        $id = '550e8400-e29b-41d4-a716-446655440000';
        $env = new QueueEnvelope($id, 'demo', 'svc', ['n' => 1]);
        $store->dispatch($env, QueueTransportInterface::CHANNEL_REQUEST);

        $snapshot = new SocketQueueSnapshot($this->tempPath('state.json'));
        $snapshot->saveFrom($store);

        $loaded = new MemoryQueueTransport();
        $snapshot->loadInto($loaded);

        self::assertSame($id, $loaded->receive(QueueTransportInterface::CHANNEL_REQUEST)?->id);
    }

    public function testProcessingBecomesPendingOnLoad(): void {
        $store = new MemoryQueueTransport();
        $id = '550e8400-e29b-41d4-a716-446655440001';
        $store->dispatch(new QueueEnvelope($id, 'demo', 'svc'), QueueTransportInterface::CHANNEL_REQUEST);
        $got = $store->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);

        $path = $this->tempPath('processing.json');
        (new SocketQueueSnapshot($path))->saveFrom($store);

        $loaded = new MemoryQueueTransport();
        (new SocketQueueSnapshot($path))->loadInto($loaded);
        $again = $loaded->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($again);
        self::assertSame($id, $again->id);
    }

    public function testMissingFileStartsEmpty(): void {
        $store = new MemoryQueueTransport();
        $snapshot = new SocketQueueSnapshot($this->tempPath('missing.json'));
        $snapshot->loadInto($store);
        self::assertNull($store->receive(QueueTransportInterface::CHANNEL_REQUEST));
    }

    public function testInvalidPersistModeThrows(): void {
        $this->expectException(\InvalidArgumentException::class);
        new SocketQueueSnapshot($this->tempPath('x.json'), 'invalid');
    }

    public function testCorruptSnapshotThrows(): void {
        $path = $this->tempPath('bad.json');
        file_put_contents($path, '{not json');
        $this->expectException(\RuntimeException::class);
        (new SocketQueueSnapshot($path))->loadInto(new MemoryQueueTransport());
    }

    public function testFromConfigDefaults(): void {
        $snapshot = SocketQueueSnapshot::fromConfig([]);
        self::assertSame(SocketQueueSnapshot::MODE_SHUTDOWN, $snapshot->getPersistMode());
        self::assertNotSame('', $snapshot->getPersistPath());
    }

    private function tempPath(string $name): string {
        if ($this->tempDir === '') {
            $this->tempDir = sys_get_temp_dir() . '/meowbase-snapshot-' . uniqid('', true);
            mkdir($this->tempDir, 0775, true);
        }

        return $this->tempDir . DIRECTORY_SEPARATOR . $name;
    }

    private function removeDirectory(string $dir): void {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
