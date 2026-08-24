<?php
/**
 * SocketQueueTransportTest.php - PHPUnit tests for SocketQueueTransport
 *
 * Uses fixtures/run_socket_broker.php; covers dispatch/receive/notify over TCP/Unix.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\Transport\SocketQueueBroker;
use Paheon\MeowBase2\Queue\Transport\SocketQueueProtocol;
use Paheon\MeowBase2\Queue\Transport\SocketQueueTransport;
use PHPUnit\Framework\TestCase;

final class SocketQueueTransportTest extends TestCase {

    private mixed $brokerProc = null;

    protected function tearDown(): void {
        $this->stopBrokerProc();
        parent::tearDown();
    }

    public function testProtocolRoundTrip(): void {
        $line = SocketQueueProtocol::encodeLine(['id' => '1', 'op' => 'ping']);
        self::assertSame('{"id":"1","op":"ping"}' . "\n", $line);
        $decoded = SocketQueueProtocol::decodeLine($line);
        self::assertSame(['id' => '1', 'op' => 'ping'], $decoded);
    }

    public function testNormalizeListenRejectsEmpty(): void {
        $this->expectException(\InvalidArgumentException::class);
        SocketQueueBroker::normalizeListen('');
    }

    public function testNormalizeListenAcceptsTcp(): void {
        self::assertSame('tcp://127.0.0.1:9630', SocketQueueBroker::normalizeListen('tcp://127.0.0.1:9630'));
    }

    public function testBrokerHandleRequestPing(): void {
        $broker = new SocketQueueBroker('tcp://127.0.0.1:9630', new MemoryQueueTransport());
        $resp = $broker->handleRequest(['id' => '1', 'op' => 'ping']);
        self::assertTrue($resp['ok']);
        self::assertTrue($resp['result']['pong']);
    }

    public function testBrokerDispatchReceiveAck(): void {
        $broker = new SocketQueueBroker('tcp://127.0.0.1:9630', new MemoryQueueTransport());
        $id = '550e8400-e29b-41d4-a716-446655440000';
        $env = new QueueEnvelope($id, 'demo', 'svc', ['n' => 1]);

        $dispatch = $broker->handleRequest([
            'id' => '1',
            'op' => 'dispatch',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
            'envelope' => $env->toArray(),
        ]);
        self::assertTrue($dispatch['ok']);
        self::assertSame($id, $dispatch['result']['messageId']);

        $receive = $broker->handleRequest([
            'id' => '2',
            'op' => 'receive',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
        ]);
        self::assertTrue($receive['ok']);
        self::assertNotNull($receive['result']['envelope']);
        self::assertSame($id, $receive['result']['envelope']['id']);

        $ack = $broker->handleRequest([
            'id' => '3',
            'op' => 'ack',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
            'envelope' => $receive['result']['envelope'],
        ]);
        self::assertTrue($ack['ok']);
    }

    public function testBrokerDuplicateIdReturnsErrorCode(): void {
        $broker = new SocketQueueBroker('tcp://127.0.0.1:9630', new MemoryQueueTransport());
        $id = '550e8400-e29b-41d4-a716-446655440000';
        $env = new QueueEnvelope($id, 'demo', 'svc');
        $broker->handleRequest([
            'id' => '1',
            'op' => 'dispatch',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
            'envelope' => $env->toArray(),
        ]);
        $resp = $broker->handleRequest([
            'id' => '2',
            'op' => 'dispatch',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
            'envelope' => $env->toArray(),
        ]);
        self::assertFalse($resp['ok']);
        self::assertSame('duplicate_id', $resp['error']['code']);
    }

    public function testTransportRequiresListen(): void {
        $this->expectException(\InvalidArgumentException::class);
        new SocketQueueTransport([]);
    }

    public function testSocketClientRoundTripOverTcp(): void {
        $listen = $this->startBrokerProc();
        if ($listen === null) {
            self::markTestSkipped('Cannot start socket broker process');
        }

        $transport = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        self::assertTrue($transport->init());
        self::assertTrue($transport->detect());

        $id = '550e8400-e29b-41d4-a716-446655440010';
        $req = new QueueEnvelope($id, 'echo', 'svc', ['msg' => 'hi']);
        self::assertSame($id, $transport->dispatch($req, QueueTransportInterface::CHANNEL_REQUEST));

        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame('hi', $got->getDataValue('msg'));

        $resp = new QueueEnvelope($got->id, 'echo', 'svc', ['reply' => 'pong'], ['replyTo' => $got->id]);
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $transport->ack($got, QueueTransportInterface::CHANNEL_REQUEST);

        $out = $transport->receiveById($got->id, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($out);
        self::assertSame('pong', $out->getDataValue('reply'));
    }

    public function testDispatcherAskOverSocketBroker(): void {
        $listen = $this->startBrokerProc();
        if ($listen === null) {
            self::markTestSkipped('Cannot start socket broker process');
        }

        $producer = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $consumer = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $producer->init();
        $consumer->init();

        $dispatcher = new QueueDispatcher($producer);
        $worker = new QueueWorker($consumer);
        $receiver = new QueueReceiver($consumer, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['reply' => 'Echo: ' . $envelope->getDataValue('msg')];
        });

        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'Socket']);
        self::assertSame(1, $receiver->run(1));

        $response = $dispatcher->waitForResponse($id, 3.0);
        self::assertNotNull($response);
        self::assertSame('Echo: Socket', $response->getDataValue('reply'));
    }

    public function testWaitForNotifyAfterResponseDispatch(): void {
        $listen = $this->startBrokerProc();
        if ($listen === null) {
            self::markTestSkipped('Cannot start socket broker process');
        }

        $waiter = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $writer = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $waiter->init();
        $writer->init();
        self::assertTrue($waiter->supportsNotify());

        $id = '550e8400-e29b-41d4-a716-446655440020';
        $resp = new QueueEnvelope($id, 'echo', 'svc', ['reply' => 'n'], ['replyTo' => $id]);

        $started = microtime(true);
        // Writer in this process after waiter is blocked — use a second sequence:
        // 1) subscribe via waitForNotify in a short timeout with no message → null
        self::assertNull($waiter->waitForNotify([$id], 0.15));
        $writer->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertSame($id, $waiter->waitForNotify([$id], 1.0));
        self::assertLessThan(2.0, microtime(true) - $started);
        $claimed = $waiter->receiveById($id, QueueTransportInterface::CHANNEL_RESPONSE, 0.0);
        self::assertNotNull($claimed);
        self::assertSame('n', $claimed->getDataValue('reply'));
    }

    public function testDispatcherTickOverSocketNotify(): void {
        $listen = $this->startBrokerProc();
        if ($listen === null) {
            self::markTestSkipped('Cannot start socket broker process');
        }
        $producer = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $consumer = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $producer->init();
        $consumer->init();
        $dispatcher = new QueueDispatcher($producer);
        $receiver = new QueueReceiver($consumer, new QueueWorker($consumer));
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['reply' => $envelope->getDataValue('msg')];
        });
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'sock']);
        $got = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$got): void {
            $got = $e;
        });
        self::assertSame(1, $receiver->run(1));
        $dispatcher->tick(2.0);
        self::assertSame('sock', $got?->getDataValue('reply'));
    }

    private function startBrokerProc(): ?string {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            return null;
        }
        $listen = stream_socket_get_name($server, false);
        fclose($server);
        if (!is_string($listen) || $listen === '') {
            return null;
        }
        if (!str_starts_with($listen, 'tcp://') && !str_starts_with($listen, 'unix://')) {
            $listen = 'tcp://' . $listen;
        }

        $script = __DIR__ . '/fixtures/run_socket_broker.php';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, $script, $listen], $descriptors, $pipes, dirname(__DIR__, 1));
        if (!is_resource($proc)) {
            return null;
        }
        $this->brokerProc = $proc;
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        usleep(300_000);

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $test = @stream_socket_client($listen, $errno, $errstr, 0.2);
            if ($test !== false) {
                fclose($test);

                return $listen;
            }
            usleep(50_000);
        }

        $this->stopBrokerProc();

        return null;
    }

    private function stopBrokerProc(): void {
        if ($this->brokerProc !== null && is_resource($this->brokerProc)) {
            proc_terminate($this->brokerProc);
            proc_close($this->brokerProc);
        }
        $this->brokerProc = null;
    }
}
