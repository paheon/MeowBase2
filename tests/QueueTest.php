<?php
/**
 * QueueTest.php - PHPUnit tests for queue envelope, dispatcher, receiver, and worker
 *
 * In-memory end-to-end: UUID envelopes, fireAndForget vs ask/waitForResponse, handler
 * return payloads, and expectResponse=false skipping replies.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class QueueTest extends TestCase {

    private string $tempDir = '';

    public function testEnvelopeRoundTripIncludesId(): void {
        $id = '550e8400-e29b-41d4-a716-446655440000';
        $env = new QueueEnvelope($id, 't', 's', ['a' => 1], ['retry' => 2]);
        $copy = QueueEnvelope::createFromArray($env->toArray());
        self::assertNotNull($copy);
        self::assertSame($id, $copy->id);
        self::assertSame('t', $copy->type);
        self::assertSame(1, $copy->getDataValue('a'));
        self::assertSame(2, $copy->stamps['retry']);
    }

    public function testEnvelopeAcceptsMixedCaseUuid(): void {
        $id = '550E8400-E29B-41D4-A716-446655440000';
        $env = new QueueEnvelope($id, 't', 's');
        self::assertSame($id, $env->id);
    }

    public function testEnvelopeRejectsEmptyId(): void {
        $this->expectException(InvalidArgumentException::class);
        new QueueEnvelope('  ', 't', 's');
    }

    public function testEnvelopeRejectsNonUuidId(): void {
        $this->expectException(InvalidArgumentException::class);
        new QueueEnvelope('../x', 't', 's');
    }

    public function testEnvelopeRejectsWrongVersion(): void {
        $this->expectException(InvalidArgumentException::class);
        new QueueEnvelope('550e8400-e29b-61d4-a716-446655440000', 't', 's');
    }

    public function testEnvelopeRejectsWrongVariant(): void {
        $this->expectException(InvalidArgumentException::class);
        new QueueEnvelope('550e8400-e29b-41d4-c716-446655440000', 't', 's');
    }

    protected function tearDown(): void {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function testMemoryRequestAndResponseChannelsAreIndependent(): void {
        $t = new MemoryQueueTransport();
        self::assertTrue($t->init());
        $req = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 'echo', 'svc', ['n' => 1]);
        $t->dispatch($req, QueueTransportInterface::CHANNEL_REQUEST);
        $got = $t->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        $resp = new QueueEnvelope($got->id, 'echo', 'svc', ['n' => 2], ['replyTo' => $got->id]);
        $t->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $t->ack($got, QueueTransportInterface::CHANNEL_REQUEST);
        $out = $t->receiveById($got->id, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($out);
        self::assertSame(2, $out->getDataValue('n'));
    }

    public function testMemoryReceiveByIdMatchesCorrelationId(): void {
        $t = new MemoryQueueTransport();
        $t->init();
        $corr = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        $resp = new QueueEnvelope(
            '11111111-1111-4111-8111-111111111111',
            'echo',
            'svc',
            ['ok' => true],
            ['correlationId' => $corr]
        );
        $t->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $out = $t->receiveById($corr, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($out);
        self::assertSame('11111111-1111-4111-8111-111111111111', $out->id);
    }

    public function testDispatchDefaultsExpectResponseTrue(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'x']);
        $req = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($req);
        self::assertSame($id, $req->id);
        self::assertTrue($req->stamps['expectResponse'] ?? false);
    }

    public function testDispatchFireAndForgetSetsExpectResponseFalse(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $id = $dispatcher->fireAndForget('demo.echo', 'svc', ['msg' => 'x']);
        $req = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($req);
        self::assertSame($id, $req->id);
        self::assertFalse($req->stamps['expectResponse'] ?? true);
    }

    public function testAskReturnsResponseAfterReceiverRuns(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static fn (QueueEnvelope $e): array => [
            'msg' => $e->getDataValue('msg'),
        ]);

        $stamps = ['expectResponse' => true];
        $id = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'hi'], $stamps);
        $receiver->run(1);
        $resp = $dispatcher->waitForResponse($id, 0.2);
        self::assertNotNull($resp);
        self::assertSame('hi', $resp->getDataValue('msg'));
    }

    public function testWaitForResponseTimesOut(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $id = $dispatcher->dispatch('demo.echo', 'svc', []);
        self::assertNull($dispatcher->waitForResponse($id, 0.05));
    }

    public function testFireAndForgetProducesNoResponseEnvelope(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $called = false;
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $e) use (&$called): array {
            $called = true;
            return ['msg' => $e->getDataValue('msg')];
        });

        $id = $dispatcher->fireAndForget('demo.echo', 'unused', ['msg' => 'bye']);
        self::assertSame(1, $receiver->run(1));
        self::assertTrue($called);
        self::assertNull($dispatcher->receiveResponse($id));
        self::assertSame([], $transport->pending[QueueTransportInterface::CHANNEL_RESPONSE] ?? []);
    }

    public function testFireAndForgetFailureStillNoResponse(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $receiver = new QueueReceiver($transport, new QueueWorker($transport));
        $receiver->registerHandler('job.fail', static function (): array {
            throw new RuntimeException('boom');
        });
        $id = $dispatcher->fireAndForget('job.fail', 'x', [], ['retry' => 0]);
        $receiver->run(1);
        self::assertNull($dispatcher->receiveResponse($id));
        self::assertCount(1, $transport->failed[QueueTransportInterface::CHANNEL_REQUEST]);
    }

    public function testProcessPoolBuildWorkerCommandIncludesWorkerFlag(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-qpool-' . uniqid('', true);
        mkdir($dir, 0777, true);
        $log = new \Paheon\MeowBase2\SysLog\SysLog($dir, \Paheon\MeowBase2\SysLog\SysLog::DEBUG, ['filename' => 't.log']);
        $log->backTrace = false;
        $pool = new ProcessPool(
            $log,
            PHP_BINARY,
            'C:\\app\\bin\\queue.php',
            2,
            10,
            ['--sleep=1', '--max=0']
        );
        self::assertSame(2, $pool->workerMin);
        self::assertSame(10, $pool->workerMax);
        $cmd = $pool->buildWorkerCommand();
        self::assertSame(PHP_BINARY, $cmd[0]);
        self::assertSame('C:\\app\\bin\\queue.php', $cmd[1]);
        self::assertContains(ProcessPool::DEFAULT_WORKER_FLAG, $cmd);
        self::assertContains('--sleep=1', $cmd);
        self::assertContains('--max=0', $cmd);
        @unlink($dir . DIRECTORY_SEPARATOR . 't.log');
        @rmdir($dir);
    }

    public function testFactoryCreateProcessPoolUsesConfigWorkers(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-qpool2-' . uniqid('', true);
        mkdir($dir, 0777, true);
        $log = new \Paheon\MeowBase2\SysLog\SysLog($dir, \Paheon\MeowBase2\SysLog\SysLog::DEBUG, ['filename' => 't.log']);
        $log->backTrace = false;
        $pool = QueueFactory::createProcessPool(
            ['driver' => 'apcu', 'workerMin' => 3, 'workerMax' => 7, 'idleSleep' => 2],
            __FILE__,
            PHP_BINARY,
            $log
        );
        self::assertSame(3, $pool->workerMin);
        self::assertSame(7, $pool->workerMax);
        $cmd = $pool->buildWorkerCommand();
        self::assertContains(ProcessPool::DEFAULT_WORKER_FLAG, $cmd);
        self::assertContains('--sleep=2', $cmd);
        self::assertContains('--type=shm', $cmd);
        @unlink($dir . DIRECTORY_SEPARATOR . 't.log');
        @rmdir($dir);
    }

    public function testDispatcherReceiverRoundTripSameId(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $e): array {
            return ['msg' => $e->getDataValue('msg')];
        });
        $id = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'hello']);
        self::assertSame(1, $receiver->run(1));
        $resp = $dispatcher->receiveResponse($id);
        self::assertNotNull($resp);
        self::assertSame($id, $resp->id);
        self::assertSame('hello', $resp->getDataValue('msg'));
        self::assertSame($id, $resp->stamps['replyTo'] ?? null);
    }

    public function testDispatcherReceiverCorrelationId(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static fn (): array => ['ok' => 1]);
        $corr = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        $id = $dispatcher->dispatch('demo.echo', 'svc', [], ['correlationId' => $corr]);
        $receiver->run(1);
        $resp = $dispatcher->receiveResponse($corr);
        self::assertNotNull($resp);
        self::assertNotSame($id, $resp->id);
        self::assertSame($corr, $resp->stamps['correlationId'] ?? null);
    }

    public function testMissingHandlerProducesNoResponse(): void {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $receiver = new QueueReceiver($transport, new QueueWorker($transport));
        $id = $dispatcher->dispatch('no.handler', 'missing', [], ['retry' => 5]);
        $receiver->run(1);
        self::assertNull($dispatcher->receiveResponse($id));
        self::assertCount(1, $transport->failed[QueueTransportInterface::CHANNEL_REQUEST]);
    }

    public function testTypeHandlerPreferredOverContainerService(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport, $this->containerWithHandler('svc', false));
        $receiver = new QueueReceiver($transport, $worker);
        $fromType = false;
        $receiver->registerHandler('job.x', static function (QueueEnvelope $envelope) use (&$fromType): array {
            $fromType = true;
            return [];
        });
        $transport->dispatch(new QueueEnvelope('11111111-1111-4111-8111-111111111111', 'job.x', 'svc', ['v' => 1]));
        $receiver->run(1);
        self::assertTrue($fromType);
    }

    public function testContainerServiceFallback(): void {
        $transport = new MemoryQueueTransport();
        $handler = new class implements QueueEnvelopeHandlerInterface {
            public bool $called = false;
            public function handle(QueueEnvelope $envelope): ?array {
                $this->called = true;
                return [];
            }
        };
        $container = new class($handler) implements ContainerInterface {
            public function __construct(private object $handler) {}
            public function get(string $id): mixed { return $this->handler; }
            public function has(string $id): bool { return $id === 'demo.service'; }
        };
        $worker = new QueueWorker($transport, $container);
        $receiver = new QueueReceiver($transport, $worker);
        $transport->dispatch(new QueueEnvelope('22222222-2222-4222-8222-222222222222', 'unknown.type', 'demo.service', []));
        $receiver->run(1);
        self::assertTrue($handler->called);
    }

    public function testRetryThenFail(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $tries = 0;
        $receiver->registerHandler('job.fail', static function (QueueEnvelope $envelope) use (&$tries): array {
            $tries++;
            throw new RuntimeException('boom');
        });
        $dispatcher = new QueueDispatcher($transport);
        $id = $dispatcher->dispatch('job.fail', 'x', [], ['retry' => 2]);
        self::assertSame(1, $receiver->run(1));
        self::assertCount(1, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
        self::assertSame(1, $receiver->run(1));
        self::assertCount(1, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
        self::assertSame(1, $receiver->run(1));
        self::assertCount(0, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
        self::assertSame(3, $tries);
        $failed = $transport->failed[QueueTransportInterface::CHANNEL_REQUEST];
        self::assertCount(1, $failed);
        self::assertSame(3, (int)$failed[0]->stamps['attempts']);
        self::assertNotNull($failed[0]->stamps['error'] ?? null);
        self::assertNull($dispatcher->receiveResponse($id));
    }

    public function testFileTransportInitCreatesChannelDirsAndRoundTrip(): void {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-queue-' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
        $t = new FileQueueTransport($this->tempDir);
        self::assertFalse($t->detect());
        self::assertTrue($t->init());
        self::assertTrue($t->detect());
        $id = '550e8400-e29b-41d4-a716-446655440000';
        $t->dispatch(new QueueEnvelope($id, 't', 's', ['k' => 'z']), QueueTransportInterface::CHANNEL_REQUEST);
        $env = $t->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($env);
        $t->dispatch(new QueueEnvelope($id, 't', 's', ['k' => 'z'], ['replyTo' => $id]), QueueTransportInterface::CHANNEL_RESPONSE);
        $t->ack($env, QueueTransportInterface::CHANNEL_REQUEST);
        $resp = $t->receiveById($id, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($resp);
        self::assertSame('z', $resp->getDataValue('k'));
    }

    public function testFileTransportRoundTripAndFailDir(): void {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-queue-' . uniqid('', true);
        $transport = new FileQueueTransport($this->tempDir);
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('file.ok', static function (QueueEnvelope $envelope): array {
            self::assertSame('z', $envelope->getDataValue('k'));
            return ['k' => $envelope->getDataValue('k')];
        });
        $id = $dispatcher->dispatch('file.ok', 'svc', ['k' => 'z']);
        self::assertSame(1, $receiver->run());
        self::assertSame([], glob($transport->pendingDir . DIRECTORY_SEPARATOR . '*.json') ?: []);
        $resp = $dispatcher->receiveResponse($id);
        self::assertNotNull($resp);
        self::assertSame('z', $resp->getDataValue('k'));
        $receiver->registerHandler('file.bad', static function (QueueEnvelope $envelope): array {
            throw new RuntimeException('nope');
        });
        $dispatcher->dispatch('file.bad', 'svc', [], ['retry' => 0]);
        $receiver->run(1);
        $failedFiles = glob($transport->failedDir . DIRECTORY_SEPARATOR . '*.json') ?: [];
        self::assertCount(1, $failedFiles);
    }

    private function containerWithHandler(string $id, bool $calledExpected): ContainerInterface {
        $handler = new class($calledExpected) implements QueueEnvelopeHandlerInterface {
            public function __construct(private bool $shouldNotRun) {}
            public function handle(QueueEnvelope $envelope): ?array {
                if ($this->shouldNotRun === false) {
                    TestCase::fail('Container service should not be called when type handler exists');
                }
                return [];
            }
        };
        return new class($id, $handler) implements ContainerInterface {
            public function __construct(private string $id, private object $handler) {}
            public function get(string $id): mixed { return $this->handler; }
            public function has(string $id): bool { return $id === $this->id; }
        };
    }

    private function removeDirectory(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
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
