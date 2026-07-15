<?php
/**
 * QueueTransportInterface - Pluggable queue backend
 *
 * Implementations: Memory, File. Future: Redis, Doctrine, etc.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

interface QueueTransportInterface {

    /**
     * Enqueue an envelope. Uses $envelope->getId(); returns that id.
     */
    public function dispatch(QueueEnvelope $envelope): string;

    /**
     * Pull the next available envelope, or null if empty / timed out.
     *
     * @param float|null $timeoutSec Optional wait hint (Memory ignores; File may sleep briefly)
     */
    public function receive(?float $timeoutSec = null): ?QueueEnvelope;

    /**
     * Mark successfully processed (remove from transport).
     */
    public function ack(QueueEnvelope $envelope): void;

    /**
     * Mark processing failed. If $requeue, put back for another attempt.
     */
    public function nack(QueueEnvelope $envelope, bool $requeue = true): void;

    /**
     * Permanently fail (e.g. move to failed store) with optional reason.
     */
    public function fail(QueueEnvelope $envelope, string $reason = ''): void;
}
