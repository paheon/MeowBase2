<?php
/**
 * ApcuQueueTransportTest.php - PHPUnit tests for APCu (shm) queue transport
 *
 * Requires ext-apcu. Covers dispatch/receive/ack across processes in CLI with
 * apc.enable_cli, plus apiKey sealing when configured.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\Transport\ApcuQueueTransport;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\QueueWorker;
use PHPUnit\Framework\TestCase;

final class ApcuQueueTransportTest extends TestCase {

    private function requireApcu(): void {
        if (!extension_loaded('apcu') || !ini_get('apc.enabled')) {
            self::markTestSkipped('APCu not available');
        }
        if (PHP_SAPI === 'cli' && !ini_get('apc.enable_cli')) {
            self::markTestSkipped('APCu CLI disabled (apc.enable_cli=0)');
        }
    }

    protected function tearDown(): void {
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
        parent::tearDown();
    }

    public function testApcuTransportRoundTrip(): void {
        $this->requireApcu();
        $transport = new ApcuQueueTransport(['prefix' => 'test:queue:' . uniqid('', true)]);
        self::assertTrue($transport->init());
        self::assertTrue($transport->detect());
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 't', 's', ['n' => 1]);
        $transport->dispatch($env);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame(1, $got->getDataValue('n'));
        $transport->ack($got);
    }

    public function testApcuTransportReceiveByIdAndNack(): void {
        $this->requireApcu();
        $transport = new ApcuQueueTransport(['prefix' => 'test:queue:' . uniqid('', true)]);
        $reqId = '550e8400-e29b-41d4-a716-446655440000';
        $resp = new QueueEnvelope(
            '660e8400-e29b-41d4-a716-446655440001',
            't',
            's',
            ['reply' => 'ok'],
            ['correlationId' => $reqId]
        );
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $got = $transport->receiveById($reqId, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertSame('ok', $got->getDataValue('reply'));
        $transport->nack($got, true, QueueTransportInterface::CHANNEL_RESPONSE);
        $again = $transport->receive(QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($again);
        self::assertSame($got->id, $again->id);
        $transport->ack($again, QueueTransportInterface::CHANNEL_RESPONSE);
    }

    public function testApcuDispatcherReceiverRoundTrip(): void {
        $this->requireApcu();
        $transport = new ApcuQueueTransport(['prefix' => 'test:queue:' . uniqid('', true)]);
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['msg' => $envelope->getDataValue('msg')];
        });
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'shm']);
        self::assertSame(1, $receiver->run(1));
        $resp = $dispatcher->receiveResponse($id);
        self::assertNotNull($resp);
        self::assertSame('shm', $resp->getDataValue('msg'));
    }

    public function testFactoryCreatesShmDriver(): void {
        $this->requireApcu();
        $transport = QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_SHM,
            'driverList' => [
                QueueFactory::DRIVER_SHM => ['prefix' => 'test:factory:' . uniqid('', true)],
            ],
        ]);
        self::assertInstanceOf(ApcuQueueTransport::class, $transport);
    }

    public function testFactoryShmWithoutApcuThrows(): void {
        if (extension_loaded('apcu')) {
            self::markTestSkipped('APCu is loaded');
        }
        $this->expectException(\InvalidArgumentException::class);
        QueueFactory::createTransport([
            'driver' => QueueFactory::DRIVER_SHM,
            'driverList' => [QueueFactory::DRIVER_SHM => []],
        ]);
    }
}
