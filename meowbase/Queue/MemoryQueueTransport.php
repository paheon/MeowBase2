<?php
/**
 * MemoryQueueTransport - In-process FIFO queue (tests / same-process)
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use InvalidArgumentException;
use RuntimeException;

class MemoryQueueTransport implements QueueTransportInterface {

    use PropertyCtrl;

    /** @var array<string, array<string, array{envelope: QueueEnvelope, status: string}>> */
    protected array $messages = [];

    /** @var array<string, list<string>> */
    protected array $pending = [];

    /** @var array<string, list<QueueEnvelope>> */
    protected array $failed = [];

    protected bool $ready = false;

    public function __construct() {
        $this->denyWrite = array_merge($this->denyWrite, ['messages', 'pending', 'failed', 'ready']);
        $this->init();
    }

    public function init(): bool {
        foreach ([self::CHANNEL_REQUEST, self::CHANNEL_RESPONSE] as $channel) {
            $this->messages[$channel] ??= [];
            $this->pending[$channel] ??= [];
            $this->failed[$channel] ??= [];
        }
        $this->ready = true;

        return true;
    }

    public function detect(): bool {
        return $this->ready;
    }

    public function dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        if (isset($this->messages[$channel][$id])) {
            throw new RuntimeException("Duplicate queue message id on channel {$channel}: {$id}");
        }
        $this->messages[$channel][$id] = ['envelope' => $envelope, 'status' => 'pending'];
        $this->pending[$channel][] = $id;

        return $id;
    }

    public function receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        if ($this->pending[$channel] === []) {
            return null;
        }

        $id = array_shift($this->pending[$channel]);
        $this->messages[$channel][$id]['status'] = 'processing';

        return $this->messages[$channel][$id]['envelope'];
    }

    public function receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        $matchId = $this->findPendingId($channel, $id);
        if ($matchId === null) {
            return null;
        }

        $this->pending[$channel] = array_values(array_filter(
            $this->pending[$channel],
            static fn (string $pendingId): bool => $pendingId !== $matchId
        ));
        $this->messages[$channel][$matchId]['status'] = 'processing';

        return $this->messages[$channel][$matchId]['envelope'];
    }

    public function ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);
        unset($this->messages[$channel][$id]);
    }

    public function nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);

        $this->messages[$channel][$id]['envelope'] = $envelope;

        if ($requeue) {
            $this->messages[$channel][$id]['status'] = 'pending';
            $this->pending[$channel][] = $id;
            return;
        }

        $this->messages[$channel][$id]['status'] = 'failed';
        $this->failed[$channel][] = $envelope;
    }

    public function fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);

        if ($reason !== '') {
            $envelope = $envelope->withStamp('error', $reason);
        }
        if (!$envelope->hasStamp('failedAt')) {
            $envelope = $envelope->withStamp('failedAt', date('c'));
        }

        $this->messages[$channel][$id]['envelope'] = $envelope;
        $this->messages[$channel][$id]['status'] = 'failed';
        $this->failed[$channel][] = $envelope;
    }

    private function assertChannel(string $channel): string {
        if ($channel !== self::CHANNEL_REQUEST && $channel !== self::CHANNEL_RESPONSE) {
            throw new InvalidArgumentException("Invalid queue channel: {$channel}");
        }

        return $channel;
    }

    private function assertKnown(string $channel, string $id): void {
        if (!isset($this->messages[$channel][$id])) {
            throw new RuntimeException("Unknown queue message id on channel {$channel}: {$id}");
        }
    }

    private function findPendingId(string $channel, string $lookupId): ?string {
        foreach ($this->pending[$channel] as $pendingId) {
            $envelope = $this->messages[$channel][$pendingId]['envelope'];
            if ($envelope->id === $lookupId) {
                return $pendingId;
            }
            if (($envelope->stamps['correlationId'] ?? null) === $lookupId) {
                return $pendingId;
            }
        }

        return null;
    }
}
