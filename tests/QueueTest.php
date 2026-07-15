<?php

declare(strict_types=1);

use InvalidArgumentException;
use Paheon\MeowBase2\Queue\FileQueueTransport;
use Paheon\MeowBase2\Queue\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;
use Paheon\MeowBase2\Queue\QueueManager;
use Paheon\MeowBase2\Queue\QueueOrder;
use Paheon\MeowBase2\Queue\QueueOrderHandlerInterface;
use Paheon\MeowBase2\Queue\QueueWorker;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class QueueTest extends TestCase {

    private string $tempDir = '';

    public function testEnvelopeRoundTripIncludesId(): void {
        $env = new QueueEnvelope('id-1', 't', 's', ['a' => 1], ['retry' => 2]);
        $copy = QueueEnvelope::fromArray($env->toArray());
        self::assertSame('id-1', $copy->getId());
        self::assertSame('t', $copy->getType());
        self::assertSame(1, $copy->getDataValue('a'));
        self::assertSame(2, $copy->getStamp('retry'));
    }

    public function testEnvelopeRejectsEmptyId(): void {
        $this->expectException(InvalidArgumentException::class);
        new QueueEnvelope('  ', 't', 's');
    }

    protected function tearDown(): void {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function testMemoryDispatchAndConsumeWithTypeHandler(): void {
        $transport = new MemoryQueueTransport();
        $manager = new QueueManager($transport);
        $worker = new QueueWorker($transport);

        $seen = [];
        $worker->registerHandler('demo.echo', static function (QueueOrder $order) use (&$seen): void {
            $seen[] = $order->getDataValue('msg');
        });

        $manager->dispatch('demo.echo', 'unused', ['msg' => 'hello']);
        $processed = $worker->run();

        self::assertSame(1, $processed);
        self::assertSame(['hello'], $seen);
        self::assertSame(0, $transport->pendingCount());
    }

    public function testTypeHandlerPreferredOverContainerService(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport, $this->containerWithHandler('svc', false));

        $fromType = false;
        $worker->registerHandler('job.x', static function () use (&$fromType): void {
            $fromType = true;
        });

        $transport->dispatch(new QueueOrder('job.x', 'svc', ['v' => 1]));
        $worker->run(1);

        self::assertTrue($fromType);
    }

    public function testContainerServiceFallback(): void {
        $transport = new MemoryQueueTransport();
        $handler = new class implements QueueOrderHandlerInterface {
            public bool $called = false;
            public function handle(QueueOrder $order): void {
                $this->called = true;
            }
        };

        $container = new class($handler) implements ContainerInterface {
            public function __construct(private object $handler) {}
            public function get(string $id): mixed {
                return $this->handler;
            }
            public function has(string $id): bool {
                return $id === 'demo.service';
            }
        };

        $worker = new QueueWorker($transport, $container);
        $transport->dispatch(new QueueOrder('unknown.type', 'demo.service', []));
        $worker->run(1);

        self::assertTrue($handler->called);
    }

    public function testRetryThenFail(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport);
        $tries = 0;

        $worker->registerHandler('job.fail', static function () use (&$tries): void {
            $tries++;
            throw new RuntimeException('boom');
        });

        $manager = new QueueManager($transport);
        $manager->dispatch('job.fail', 'x', [], ['retry' => 2]);

        // attempt 1 fail → requeue, 2 fail → requeue, 3 fail → failed
        self::assertSame(1, $worker->run(1));
        self::assertSame(1, $transport->pendingCount());
        self::assertSame(1, $worker->run(1));
        self::assertSame(1, $transport->pendingCount());
        self::assertSame(1, $worker->run(1));
        self::assertSame(0, $transport->pendingCount());
        self::assertSame(3, $tries);

        $failed = $transport->getFailed();
        self::assertCount(1, $failed);
        self::assertSame(3, (int)$failed[0]->getOrder()->getStamp('attempts'));
        self::assertNotNull($failed[0]->getOrder()->getStamp('error'));
    }

    public function testMissingHandlerGoesToFailedWithoutRetry(): void {
        $transport = new MemoryQueueTransport();
        $worker = new QueueWorker($transport);

        $transport->dispatch(new QueueOrder('no.handler', 'missing', [], ['retry' => 5]));
        $worker->run(1);

        self::assertSame(0, $transport->pendingCount());
        self::assertCount(1, $transport->getFailed());
    }

    public function testFileTransportRoundTripAndFailDir(): void {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-queue-' . uniqid('', true);
        $transport = new FileQueueTransport($this->tempDir);
        $manager = new QueueManager($transport);
        $worker = new QueueWorker($transport);

        $worker->registerHandler('file.ok', static function (QueueOrder $order): void {
            self::assertSame('z', $order->getDataValue('k'));
        });

        $manager->dispatch('file.ok', 'svc', ['k' => 'z']);
        self::assertSame(1, $worker->run());
        self::assertSame([], glob($transport->getPendingDir() . DIRECTORY_SEPARATOR . '*.json') ?: []);

        $worker->registerHandler('file.bad', static function (): void {
            throw new RuntimeException('nope');
        });
        $manager->dispatch('file.bad', 'svc', [], ['retry' => 0]);
        $worker->run(1);

        $failedFiles = glob($transport->getFailedDir() . DIRECTORY_SEPARATOR . '*.json') ?: [];
        self::assertCount(1, $failedFiles);
    }

    public function testManagerSharesHandlersWithWorker(): void {
        $transport = new MemoryQueueTransport();
        $manager = new QueueManager($transport);
        $called = false;
        $manager->registerHandler('shared', static function () use (&$called): void {
            $called = true;
        });

        $worker = new QueueWorker($transport);
        $worker->useHandlersFrom($manager);
        $manager->dispatch('shared', 'svc');
        $worker->run(1);

        self::assertTrue($called);
    }

    /**
     * @return ContainerInterface
     */
    private function containerWithHandler(string $id, bool $calledExpected): ContainerInterface {
        $handler = new class($calledExpected) implements QueueOrderHandlerInterface {
            public function __construct(private bool $shouldNotRun) {}
            public function handle(QueueOrder $order): void {
                if ($this->shouldNotRun === false) {
                    TestCase::fail('Container service should not be called when type handler exists');
                }
            }
        };

        return new class($id, $handler) implements ContainerInterface {
            public function __construct(private string $id, private object $handler) {}
            public function get(string $id): mixed {
                return $this->handler;
            }
            public function has(string $id): bool {
                return $id === $this->id;
            }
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
