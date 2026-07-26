<?php

declare(strict_types=1);

use Paheon\MeowBase2\Queue\FileQueueTransport;
use Paheon\MeowBase2\Queue\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;
use Paheon\MeowBase2\Queue\QueueManager;
use Paheon\MeowBase2\Queue\QueueTransportInterface;
use Paheon\MeowBase2\Queue\QueueWorker;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class QueueTest extends TestCase {

    private string $tempDir = '';

    public function testEnvelopeRoundTripIncludesId(): void {
        $id = '550e8400-e29b-41d4-a716-446655440000';
        $env = new QueueEnvelope($id, 't', 's', ['a' => 1], ['retry' => 2]);
        $copy = QueueEnvelope::fromArray($env->toArray());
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

    public function testMemoryDispatchAndConsumeWithTypeHandler(): void {
        $transport = new MemoryQueueTransport();
        $manager = new QueueManager($transport);
        $worker = new QueueWorker($transport);
        $seen = [];
        $worker->registerHandler('demo.echo', static function (QueueEnvelope $envelope) use (&$seen): array {
            $seen[] = $envelope->getDataValue('msg');
            return [];
        });
        $manager->dispatch('demo.echo', 'unused', ['msg' => 'hello']);
        $processed = $worker->run();
        self::assertSame(1, $processed);
        self::assertSame(['hello'], $seen);
        self::assertCount(0, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
    }

    public function testTypeHandlerPreferredOverContainerService(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport, $this->containerWithHandler('svc', false));
        $fromType = false;
        $worker->registerHandler('job.x', static function (QueueEnvelope $envelope) use (&$fromType): array {
            $fromType = true;
            return [];
        });
        $transport->dispatch(new QueueEnvelope('11111111-1111-4111-8111-111111111111', 'job.x', 'svc', ['v' => 1]));
        $worker->run(1);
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
        $transport->dispatch(new QueueEnvelope('22222222-2222-4222-8222-222222222222', 'unknown.type', 'demo.service', []));
        $worker->run(1);
        self::assertTrue($handler->called);
    }

    public function testRetryThenFail(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport);
        $tries = 0;
        $worker->registerHandler('job.fail', static function (QueueEnvelope $envelope) use (&$tries): array {
            $tries++;
            throw new RuntimeException('boom');
        });
        $manager = new QueueManager($transport);
        $manager->dispatch('job.fail', 'x', [], ['retry' => 2]);
        self::assertSame(1, $worker->run(1));
        self::assertCount(1, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
        self::assertSame(1, $worker->run(1));
        self::assertCount(1, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
        self::assertSame(1, $worker->run(1));
        self::assertCount(0, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
        self::assertSame(3, $tries);
        $failed = $transport->failed[QueueTransportInterface::CHANNEL_REQUEST];
        self::assertCount(1, $failed);
        self::assertSame(3, (int)$failed[0]->stamps['attempts']);
        self::assertNotNull($failed[0]->stamps['error'] ?? null);
    }

    public function testMissingHandlerGoesToFailedWithoutRetry(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport);
        $transport->dispatch(new QueueEnvelope('33333333-3333-4333-8333-333333333333', 'no.handler', 'missing', [], ['retry' => 5]));
        $worker->run(1);
        self::assertCount(0, $transport->pending[QueueTransportInterface::CHANNEL_REQUEST]);
        self::assertCount(1, $transport->failed[QueueTransportInterface::CHANNEL_REQUEST]);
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
        $manager = new QueueManager($transport);
        $worker = new QueueWorker($transport);
        $worker->registerHandler('file.ok', static function (QueueEnvelope $envelope): array {
            self::assertSame('z', $envelope->getDataValue('k'));
            return [];
        });
        $manager->dispatch('file.ok', 'svc', ['k' => 'z']);
        self::assertSame(1, $worker->run());
        self::assertSame([], glob($transport->pendingDir . DIRECTORY_SEPARATOR . '*.json') ?: []);
        $worker->registerHandler('file.bad', static function (QueueEnvelope $envelope): array {
            throw new RuntimeException('nope');
        });
        $manager->dispatch('file.bad', 'svc', [], ['retry' => 0]);
        $worker->run(1);
        $failedFiles = glob($transport->failedDir . DIRECTORY_SEPARATOR . '*.json') ?: [];
        self::assertCount(1, $failedFiles);
    }

    public function testManagerSharesHandlersWithWorker(): void {
        $transport = new MemoryQueueTransport();
        $manager = new QueueManager($transport);
        $called = false;
        $manager->registerHandler('shared', static function (QueueEnvelope $envelope) use (&$called): array {
            $called = true;
            return [];
        });
        $worker = new QueueWorker($transport);
        $worker->useHandlersFrom($manager);
        $manager->dispatch('shared', 'svc');
        $worker->run(1);
        self::assertTrue($called);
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
