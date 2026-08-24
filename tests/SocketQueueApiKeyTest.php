<?php
/**
 * SocketQueueApiKeyTest.php - PHPUnit tests for socket transport apiKey
 *
 * Covers sealed payloads through broker + client when apiKey is set.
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
use Paheon\MeowBase2\Queue\Transport\SocketQueueTransport;
use PHPUnit\Framework\TestCase;

final class SocketQueueApiKeyTest extends TestCase {

    private mixed $brokerProc = null;

    protected function tearDown(): void {
        $this->stopBrokerProc();
        parent::tearDown();
    }

    public function testRoundTripWithApiKey(): void {
        $listen = $this->startBrokerProc();
        if ($listen === null) {
            self::markTestSkipped('Cannot start socket broker process');
        }

        $client = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $client->init();
        $client->setApiKey('sock-secret');

        $id = '550e8400-e29b-41d4-a716-446655440030';
        $client->dispatch(new QueueEnvelope($id, 'echo', 'svc', ['secret' => 'payload']));
        $got = $client->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame('payload', $got->getDataValue('secret'));
    }

    public function testWrongKeyOnReceiveFails(): void {
        $listen = $this->startBrokerProc();
        if ($listen === null) {
            self::markTestSkipped('Cannot start socket broker process');
        }

        $writer = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $reader = new SocketQueueTransport(['listen' => $listen, 'timeoutSec' => 3.0]);
        $writer->init();
        $reader->init();
        $writer->setApiKey('sock-secret');
        $reader->setApiKey('wrong-secret');

        $id = '550e8400-e29b-41d4-a716-446655440031';
        $writer->dispatch(new QueueEnvelope($id, 'echo', 'svc', ['x' => 1]));

        $this->expectException(\RuntimeException::class);
        $reader->receive(QueueTransportInterface::CHANNEL_REQUEST);
    }

    public function testDecryptFailSendsFailToBroker(): void {
        $id = '550e8400-e29b-41d4-a716-446655440033';
        $sealed = [
            'id' => $id,
            'type' => 'echo',
            'service' => 'svc',
            'data' => [
                '_enc' => 'v1',
                'iv' => base64_encode(str_repeat("\0", 12)),
                'tag' => base64_encode(str_repeat("\0", 16)),
                'ct' => base64_encode('not-real'),
            ],
            'stamps' => [],
        ];

        $client = new class (['listen' => 'tcp://127.0.0.1:9631'], $sealed) extends SocketQueueTransport {
            /** @var list<array<string, mixed>> */
            public array $sent = [];

            /** @var array<string, mixed> */
            private array $sealedEnvelope;

            /** @param array<string, mixed> $config */
            /** @param array<string, mixed> $sealedEnvelope */
            public function __construct(array $config, array $sealedEnvelope) {
                parent::__construct($config);
                $this->sealedEnvelope = $sealedEnvelope;
            }

            protected function call(array $request): array {
                $this->sent[] = $request;
                if (($request['op'] ?? '') === 'ping') {
                    return ['pong' => true];
                }
                if (($request['op'] ?? '') === 'receive') {
                    return ['envelope' => $this->sealedEnvelope];
                }

                return [];
            }
        };
        $client->setApiKey('sock-secret');

        $threw = false;
        try {
            $client->receive(QueueTransportInterface::CHANNEL_REQUEST);
        } catch (\RuntimeException) {
            $threw = true;
        }
        self::assertTrue($threw);

        $fail = null;
        foreach ($client->sent as $req) {
            if (($req['op'] ?? '') === 'fail') {
                $fail = $req;
                break;
            }
        }
        self::assertIsArray($fail);
        self::assertSame($id, $fail['envelope']['id'] ?? null);
        self::assertSame(QueueTransportInterface::CHANNEL_REQUEST, $fail['channel'] ?? null);
    }

    public function testBrokerStoresSealedDataPassThrough(): void {
        $backend = new MemoryQueueTransport();
        $broker = new SocketQueueBroker('tcp://127.0.0.1:9630', $backend);

        $client = new class (['listen' => 'tcp://127.0.0.1:9630']) extends SocketQueueTransport {
            /** @var list<array<string, mixed>> */
            public array $sent = [];

            protected function call(array $request): array {
                $this->sent[] = $request;
                if (($request['op'] ?? '') === 'ping') {
                    return ['pong' => true];
                }

                return [];
            }
        };
        $client->setApiKey('sock-secret');
        $id = '550e8400-e29b-41d4-a716-446655440032';
        $client->dispatch(new QueueEnvelope($id, 'echo', 'svc', ['secret' => 'payload']));

        self::assertNotEmpty($client->sent);
        $dispatch = null;
        foreach ($client->sent as $req) {
            if (($req['op'] ?? '') === 'dispatch') {
                $dispatch = $req;
                break;
            }
        }
        self::assertIsArray($dispatch);
        self::assertSame('v1', $dispatch['envelope']['data']['_enc'] ?? null);
        self::assertArrayNotHasKey('secret', $dispatch['envelope']['data']);

        // Broker remains pass-through: stores sealed envelope as-is.
        $broker->handleRequest([
            'id' => '1',
            'op' => 'dispatch',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
            'envelope' => $dispatch['envelope'],
        ]);
        $receive = $broker->handleRequest([
            'id' => '2',
            'op' => 'receive',
            'channel' => QueueTransportInterface::CHANNEL_REQUEST,
        ]);
        self::assertTrue($receive['ok']);
        self::assertSame('v1', $receive['result']['envelope']['data']['_enc'] ?? null);
        self::assertArrayNotHasKey('secret', $receive['result']['envelope']['data']);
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
