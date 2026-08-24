<?php
/**
 * QueueDispatcherEventsTest.php - PHPUnit tests for QueueDispatcher non-blocking replies
 *
 * Covers onResponse / onAnyResponse / tick, timeouts, and waitForNotify via
 * FakeNotifyQueueTransport.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

require_once __DIR__ . '/FakeNotifyQueueTransport.php';

use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class QueueDispatcherEventsTest extends TestCase {

    public function testOnResponseTickFiresAndAcks(): void {
        [$dispatcher, $receiver] = $this->echoPair();
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'hi']);
        $got = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$got): void {
            $got = $e;
        });
        self::assertSame(1, $receiver->run(1));
        self::assertSame(1, $dispatcher->tick(0.0));
        self::assertNotNull($got);
        self::assertSame('hi', $got->getDataValue('msg'));
        self::assertNull($dispatcher->receiveResponse($id));
    }

    public function testOnAnyResponseObservesWithoutSecondConsume(): void {
        [$dispatcher, $receiver] = $this->echoPair();
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'any']);
        $fromId = null;
        $fromAny = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$fromId): void {
            $fromId = $e;
        });
        $dispatcher->onAnyResponse(static function (QueueEnvelope $e) use (&$fromAny): void {
            $fromAny = $e;
        });
        $receiver->run(1);
        $dispatcher->tick(0.0);
        self::assertSame($fromId, $fromAny);
        self::assertSame('any', $fromAny?->getDataValue('msg'));
        self::assertNull($dispatcher->receiveResponse($id));
    }

    public function testOnResponseTimeoutCallsOnTimeout(): void {
        $dispatcher = new QueueDispatcher(new MemoryQueueTransport());
        $id = $dispatcher->dispatch('demo.echo', 'svc', []);
        $fired = false;
        $timedOut = null;
        $dispatcher->onResponse(
            $id,
            static function () use (&$fired): void {
                $fired = true;
            },
            0.05,
            static function (string $timedOutId) use (&$timedOut): void {
                $timedOut = $timedOutId;
            }
        );
        usleep(80_000);
        self::assertSame(0, $dispatcher->tick(0.0));
        self::assertFalse($fired);
        self::assertSame($id, $timedOut);
    }

    public function testWaitForResponseLateSubscribe(): void {
        [$dispatcher, $receiver] = $this->echoPair();
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'late']);
        $receiver->run(1);
        $resp = $dispatcher->waitForResponse($id, 0.2);
        self::assertNotNull($resp);
        self::assertSame('late', $resp->getDataValue('msg'));
    }

    public function testOnResponseReplaceDropsPreviousWithoutTimeout(): void {
        [$dispatcher, $receiver] = $this->echoPair();
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'rep']);
        $first = false;
        $second = false;
        $timeoutCalled = false;
        $dispatcher->onResponse(
            $id,
            static function () use (&$first): void {
                $first = true;
            },
            5.0,
            static function () use (&$timeoutCalled): void {
                $timeoutCalled = true;
            }
        );
        $dispatcher->onResponse($id, static function () use (&$second): void {
            $second = true;
        });
        $receiver->run(1);
        $dispatcher->tick(0.0);
        self::assertFalse($first);
        self::assertTrue($second);
        self::assertFalse($timeoutCalled);
    }

    public function testPerIdThrowSkipsCatchAll(): void {
        [$dispatcher, $receiver] = $this->echoPair();
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'x']);
        $any = false;
        $dispatcher->onResponse($id, static function (): void {
            throw new RuntimeException('handler-boom');
        });
        $dispatcher->onAnyResponse(static function () use (&$any): void {
            $any = true;
        });
        $receiver->run(1);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('handler-boom');
        try {
            $dispatcher->tick(0.0);
        } finally {
            self::assertFalse($any);
        }
    }

    public function testTickWithNoPendingReturnsZero(): void {
        $dispatcher = new QueueDispatcher(new MemoryQueueTransport());
        $dispatcher->onAnyResponse(static function (): void {});
        self::assertSame(0, $dispatcher->tick(0.2));
    }

    public function testOffResponseRemovesPending(): void {
        [$dispatcher, $receiver] = $this->echoPair();
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'off']);
        $fired = false;
        $hid = $dispatcher->onResponse($id, static function () use (&$fired): void {
            $fired = true;
        });
        self::assertTrue($dispatcher->offResponse($hid));
        $receiver->run(1);
        self::assertSame(0, $dispatcher->tick(0.0));
        self::assertFalse($fired);
    }

    public function testTickPollFirstSkipsNotifyWhenAlreadyQueued(): void {
        $transport = new FakeNotifyQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $receiver = new QueueReceiver($transport, new QueueWorker($transport));
        $receiver->registerHandler('demo.echo', static fn (QueueEnvelope $e): array => [
            'msg' => $e->getDataValue('msg'),
        ]);

        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'n']);
        $got = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$got): void {
            $got = $e;
        });
        $receiver->run(1);
        self::assertSame(1, $dispatcher->tick(0.05));
        self::assertNotNull($got);
        self::assertSame(0, $transport->waitForNotifyCalls);
    }

    public function testTickWaitForNotifyThenReceiveById(): void {
        $transport = new FakeNotifyQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'wake']);
        $got = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$got): void {
            $got = $e;
        });
        $transport->nextNotifyId = $id;
        $transport->onWaitForNotify = static function () use ($transport, $id): void {
            $resp = new QueueEnvelope($id, 'demo.echo', 'svc', ['msg' => 'wake'], ['replyTo' => $id]);
            $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        };
        self::assertSame(1, $dispatcher->tick(0.2));
        self::assertSame('wake', $got?->getDataValue('msg'));
        self::assertSame(1, $transport->waitForNotifyCalls);
    }

    public function testSupportsNotifyFalseUsesPoll(): void {
        $transport = new FakeNotifyQueueTransport();
        $transport->notifyEnabled = false;
        $dispatcher = new QueueDispatcher($transport);
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'p']);
        $resp = new QueueEnvelope($id, 'demo.echo', 'svc', ['msg' => 'p'], ['replyTo' => $id]);
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $got = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$got): void {
            $got = $e;
        });
        $dispatcher->tick(0.0);
        self::assertSame('p', $got?->getDataValue('msg'));
        self::assertSame(0, $transport->waitForNotifyCalls);
    }

    public function testWaitForNotifyFailureFallsBackToPoll(): void {
        $transport = new FakeNotifyQueueTransport();
        $transport->waitForNotifyShouldThrow = true;
        $dispatcher = new QueueDispatcher($transport);
        $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'fb']);
        $got = null;
        $dispatcher->onResponse($id, static function (QueueEnvelope $e) use (&$got): void {
            $got = $e;
        });
        self::assertSame(0, $dispatcher->tick(0.05));
        self::assertNull($got);
        $resp = new QueueEnvelope($id, 'demo.echo', 'svc', ['msg' => 'fb'], ['replyTo' => $id]);
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $transport->waitForNotifyShouldThrow = true;
        self::assertSame(1, $dispatcher->tick(0.05));
        self::assertSame('fb', $got?->getDataValue('msg'));
    }

    /**
     * @return array{0: QueueDispatcher, 1: QueueReceiver}
     */
    private function echoPair(): array {
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $receiver = new QueueReceiver($transport, new QueueWorker($transport));
        $receiver->registerHandler('demo.echo', static fn (QueueEnvelope $e): array => [
            'msg' => $e->getDataValue('msg'),
        ]);

        return [$dispatcher, $receiver];
    }
}
