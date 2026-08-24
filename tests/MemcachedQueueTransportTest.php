<?php
/**
 * MemcachedQueueTransportTest.php - PHPUnit tests for Memcached queue transport
 *
 * Skipped without ext-memcached. Covers keyed transport behaviour against a local daemon.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\Transport\MemcachedQueueTransport;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\QueueWorker;
use PHPUnit\Framework\TestCase;

final class MemcachedQueueTransportTest extends TestCase {

    private function memcachedConfig(): array {
        return [
            'prefix' => 'test:queue:' . uniqid('', true),
            'servers' => [
                ['host' => '127.0.0.1', 'port' => 11211, 'user' => '', 'password' => '', 'options' => ''],
            ],
            'connectionOptions' => [],
        ];
    }

    private function requireMemcached(): void {
        if (!extension_loaded('memcached')) {
            self::markTestSkipped('ext-memcached not available');
        }
        try {
            QueueFactory::createTransport([
                'driver' => QueueFactory::DRIVER_MEMCACHED,
                'driverList' => [QueueFactory::DRIVER_MEMCACHED => $this->memcachedConfig()],
            ]);
        } catch (\Throwable $e) {
            self::markTestSkipped('Memcached not reachable: ' . $e->getMessage());
        }
    }

    public function testMemcachedTransportRoundTrip(): void {
        $this->requireMemcached();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_MEMCACHED,
            'driverList' => [QueueFactory::DRIVER_MEMCACHED => $this->memcachedConfig()],
        ]);
        self::assertInstanceOf(MemcachedQueueTransport::class, $transport);
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 't', 's', ['n' => 3]);
        $transport->dispatch($env);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame(3, $got->getDataValue('n'));
        $transport->ack($got);
    }

    public function testMemcachedTransportReceiveByIdAndFail(): void {
        $this->requireMemcached();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_MEMCACHED,
            'driverList' => [QueueFactory::DRIVER_MEMCACHED => $this->memcachedConfig()],
        ]);
        $reqId = '550e8400-e29b-41d4-a716-446655440000';
        $resp = new QueueEnvelope(
            '660e8400-e29b-41d4-a716-446655440001',
            't',
            's',
            ['reply' => 'mc'],
            ['correlationId' => $reqId]
        );
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $got = $transport->receiveById($reqId, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertSame('mc', $got->getDataValue('reply'));
        $transport->fail($got, 'demo-fail', QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNull($transport->receive(QueueTransportInterface::CHANNEL_RESPONSE));
    }

    public function testMemcachedDispatcherFireAndForget(): void {
        $this->requireMemcached();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_MEMCACHED,
            'driverList' => [QueueFactory::DRIVER_MEMCACHED => $this->memcachedConfig()],
        ]);
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['msg' => $envelope->getDataValue('msg')];
        });
        $id = $dispatcher->fireAndForget('demo.echo', 'svc', ['msg' => 'mc-ff']);
        self::assertSame(1, $receiver->run(1));
        self::assertNull($dispatcher->receiveResponse($id));
    }
}
