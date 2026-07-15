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

use RuntimeException;

class MemoryQueueTransport implements QueueTransportInterface {

    /** @var array<string, array{envelope: QueueEnvelope, status: string}> */
    private array $messages = [];

    /** @var list<string> */
    private array $pending = [];

    /** @var list<string> */
    private array $failed = [];

    public function dispatch(QueueEnvelope $envelope): string {
        $id = $envelope->getId();
        if (isset($this->messages[$id])) {
            throw new RuntimeException("Duplicate queue message id: {$id}");
        }
        $this->messages[$id] = ['envelope' => $envelope, 'status' => 'pending'];
        $this->pending[] = $id;

        return $id;
    }

    public function receive(?float $timeoutSec = null): ?QueueEnvelope {
        if ($this->pending === []) {
            return null;
        }

        $id = array_shift($this->pending);
        $this->messages[$id]['status'] = 'processing';

        return $this->messages[$id]['envelope'];
    }

    public function ack(QueueEnvelope $envelope): void {
        $id = $envelope->getId();
        $this->assertKnown($id);
        unset($this->messages[$id]);
    }

    public function nack(QueueEnvelope $envelope, bool $requeue = true): void {
        $id = $envelope->getId();
        $this->assertKnown($id);

        $this->messages[$id]['envelope'] = $envelope;

        if ($requeue) {
            $this->messages[$id]['status'] = 'pending';
            $this->pending[] = $id;
            return;
        }

        $this->messages[$id]['status'] = 'failed';
        $this->failed[] = $id;
    }

    public function fail(QueueEnvelope $envelope, string $reason = ''): void {
        $id = $envelope->getId();
        $this->assertKnown($id);

        if ($reason !== '') {
            $envelope = $envelope->withStamp('error', $reason);
        }
        if (!$envelope->hasStamp('failedAt')) {
            $envelope = $envelope->withStamp('failedAt', date('c'));
        }

        $this->messages[$id]['envelope'] = $envelope;
        $this->messages[$id]['status'] = 'failed';
        $this->failed[] = $id;
    }

    /**
     * @return list<QueueEnvelope>
     */
    public function getFailed(): array {
        $out = [];
        foreach ($this->failed as $id) {
            if (isset($this->messages[$id])) {
                $out[] = $this->messages[$id]['envelope'];
            }
        }

        return $out;
    }

    public function pendingCount(): int {
        return count($this->pending);
    }

    private function assertKnown(string $id): void {
        if (!isset($this->messages[$id])) {
            throw new RuntimeException("Unknown queue message id: {$id}");
        }
    }
}
