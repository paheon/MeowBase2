<?php
/**
 * RedisQueueTransportTest.php - PHPUnit tests for Redis queue transport
 *
 * Skipped without Redis. Covers keyed FIFO plus waitForNotify (see
 * fixtures/redis_wait_notify.php).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\RedisQueueTransport;
use PHPUnit\Framework\TestCase;

final class RedisQueueTransportTest extends TestCase {

    private function redisConfig(): array {
        return [
            'prefix' => 'test:queue:' . uniqid('', true),
            'servers' => [
                ['host' => '127.0.0.1', 'port' => 6379, 'user' => '', 'password' => '', 'dbindex' => 15, 'tls' => false, 'options' => 'timeout=1'],
            ],
            'connectionOptions' => ['timeout' => 1],
        ];
    }

    private function requireRedis(): void {
        if (!extension_loaded('redis') && !class_exists(\Predis\Client::class)) {
            self::markTestSkipped('Redis client not available');
        }
        try {
            QueueFactory::createTransport([
                'driver' => QueueFactory::DRIVER_REDIS,
                'driverList' => [QueueFactory::DRIVER_REDIS => $this->redisConfig()],
            ]);
        } catch (\Throwable $e) {
            self::markTestSkipped('Redis not reachable: ' . $e->getMessage());
        }
    }

    public function testRedisTransportRoundTrip(): void {
        $this->requireRedis();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => $this->redisConfig()],
        ]);
        self::assertInstanceOf(RedisQueueTransport::class, $transport);
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 't', 's', ['n' => 2]);
        $transport->dispatch($env);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame(2, $got->getDataValue('n'));
        $transport->ack($got);
    }

    public function testRedisTransportReceiveByIdAndNack(): void {
        $this->requireRedis();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => $this->redisConfig()],
        ]);
        $reqId = '550e8400-e29b-41d4-a716-446655440000';
        $resp = new QueueEnvelope(
            '660e8400-e29b-41d4-a716-446655440001',
            't',
            's',
            ['reply' => 'redis'],
            ['correlationId' => $reqId]
        );
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $got = $transport->receiveById($reqId, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertSame('redis', $got->getDataValue('reply'));
        $transport->nack($got, true, QueueTransportInterface::CHANNEL_RESPONSE);
        $again = $transport->receive(QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($again);
        self::assertSame($got->id, $again->id);
        $transport->ack($again, QueueTransportInterface::CHANNEL_RESPONSE);
    }

    public function testRedisDispatcherAskRoundTrip(): void {
        $this->requireRedis();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => $this->redisConfig()],
        ]);
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['msg' => $envelope->getDataValue('msg')];
        });
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'redis-ask']);
        self::assertSame(1, $receiver->run(1));
        $resp = $dispatcher->waitForResponse($id, 0.5);
        self::assertNotNull($resp);
        self::assertSame('redis-ask', $resp->getDataValue('msg'));
    }

    public function testRedisResponseDispatchLeavesEnvelopeForReceiveById(): void {
        $this->requireRedis();
        $config = $this->redisConfig();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => $config],
        ]);
        $id = '550e8400-e29b-41d4-a716-446655440030';
        $resp = new QueueEnvelope($id, 't', 's', ['msg' => 'r'], ['replyTo' => $id]);
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        if ($transport instanceof RedisQueueTransport && $transport->supportsNotify()) {
            $transport->waitForNotify([$id], 0.05);
        }
        $got = $transport->receiveById($id, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertSame('r', $got->getDataValue('msg'));
        $transport->ack($got, QueueTransportInterface::CHANNEL_RESPONSE);
    }

    public function testRedisDispatcherOnResponseTick(): void {
        $this->requireRedis();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => $this->redisConfig()],
        ]);
        $dispatcher = new QueueDispatcher($transport);
        $receiver = new QueueReceiver($transport, new QueueWorker($transport));
        $receiver->registerHandler('demo.echo', static fn (QueueEnvelope $e): array => [
            'msg' => $e->getDataValue('msg'),
        ]);
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'via-redis-evt']);
        $got = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$got): void {
            $got = $e;
        });
        self::assertSame(1, $receiver->run(1));
        $dispatcher->tick(1.0);
        self::assertSame('via-redis-evt', $got?->getDataValue('msg'));
    }

    public function testRedisWaitForNotifyGetsId(): void {
        $this->requireRedis();
        $config = $this->redisConfig();
        $writer = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => $config],
        ]);
        $waiter = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_REDIS,
            'driverList' => [QueueFactory::DRIVER_REDIS => $config],
        ]);
        self::assertInstanceOf(RedisQueueTransport::class, $waiter);
        if (!$waiter->supportsNotify()) {
            self::markTestSkipped('Redis client does not support pub/sub notify');
        }
        $id = '550e8400-e29b-41d4-a716-446655440031';
        $resp = new QueueEnvelope($id, 't', 's', ['msg' => 'r'], ['replyTo' => $id]);

        $pipes = [];
        $cmd = [
            PHP_BINARY,
            __DIR__ . '/fixtures/redis_wait_notify.php',
            json_encode($config, JSON_THROW_ON_ERROR),
            $id,
        ];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        if (!is_resource($proc)) {
            self::markTestSkipped('Cannot spawn redis wait helper');
        }
        try {
            usleep(200_000);
            $writer->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
            $out = stream_get_contents($pipes[1]);
            self::assertSame($id, trim((string)$out));
        } finally {
            if (isset($pipes[1]) && is_resource($pipes[1])) {
                fclose($pipes[1]);
            }
            if (isset($pipes[2]) && is_resource($pipes[2])) {
                fclose($pipes[2]);
            }
            proc_close($proc);
        }
    }
}
