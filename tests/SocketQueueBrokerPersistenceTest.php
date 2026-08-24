<?php
/**
 * SocketQueueBrokerPersistenceTest.php - PHPUnit tests for SocketQueueBroker snapshots
 *
 * Covers persistMode shutdown vs mutation and restore after restart.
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
use Paheon\MeowBase2\Queue\Transport\SocketQueueBroker;
use Paheon\MeowBase2\Queue\Transport\SocketQueueSnapshot;
use PHPUnit\Framework\TestCase;

final class SocketQueueBrokerPersistenceTest extends TestCase {

    private string $tempDir = '';

    protected function tearDown(): void {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function testMutationModePersistsAfterDispatch(): void {
        $path = $this->tempPath('mutation.json');
        $broker = SocketQueueBroker::fromSocketConfig('tcp://127.0.0.1:9630', [
            'persistMode' => SocketQueueSnapshot::MODE_MUTATION,
            'persistPath' => $path,
        ]);

        $id = '550e8400-e29b-41d4-a716-446655440000';
        $resp = $broker->handleRequest([
            'id' => '1',
            'op' => 'dispatch',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
            'envelope' => (new QueueEnvelope($id, 'demo', 'svc'))->toArray(),
        ]);
        self::assertTrue($resp['ok']);
        self::assertFileExists($path);

        $reloaded = new MemoryQueueTransport();
        (new SocketQueueSnapshot($path))->loadInto($reloaded);
        self::assertSame($id, $reloaded->receive(QueueTransportInterface::CHANNEL_REQUEST)?->id);
    }

    public function testShutdownModeDoesNotPersistUntilStop(): void {
        $path = $this->tempPath('shutdown.json');
        $broker = SocketQueueBroker::fromSocketConfig('tcp://127.0.0.1:9630', [
            'persistMode' => SocketQueueSnapshot::MODE_SHUTDOWN,
            'persistPath' => $path,
        ]);

        $broker->handleRequest([
            'id' => '1',
            'op' => 'dispatch',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
            'envelope' => (new QueueEnvelope('550e8400-e29b-41d4-a716-446655440010', 'demo', 'svc'))->toArray(),
        ]);
        self::assertFileDoesNotExist($path);

        $broker->stop();
        $reflection = new ReflectionClass($broker);
        $method = $reflection->getMethod('persistOnShutdown');
        $method->setAccessible(true);
        $method->invoke($broker);

        self::assertFileExists($path);
    }

    public function testBrokerLoadsSnapshotOnConstruct(): void {
        $path = $this->tempPath('boot.json');
        $store = new MemoryQueueTransport();
        $id = '550e8400-e29b-41d4-a716-446655440020';
        $store->dispatch(new QueueEnvelope($id, 'demo', 'svc'), QueueTransportInterface::CHANNEL_REQUEST);
        (new SocketQueueSnapshot($path))->saveFrom($store);

        $broker = SocketQueueBroker::fromSocketConfig('tcp://127.0.0.1:9630', [
            'persistPath' => $path,
        ]);
        $resp = $broker->handleRequest([
            'id' => '1',
            'op' => 'receive',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
        ]);
        self::assertTrue($resp['ok']);
        self::assertSame($id, $resp['result']['envelope']['id'] ?? null);
    }

    private function tempPath(string $name): string {
        if ($this->tempDir === '') {
            $this->tempDir = sys_get_temp_dir() . '/meowbase-broker-persist-' . uniqid('', true);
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
