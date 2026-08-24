<?php
/**
 * QueueTransportInterface.php - Queue transport contract (request/response channels)
 *
 * init(), detect(), dispatch(), receive(), receiveById(), ack(), nack(), fail().
 * CHANNEL_REQUEST vs CHANNEL_RESPONSE keep RPC replies off the work queue.
 * Implemented by Memory, File, AbstractKeyedQueueTransport subclasses, and
 * SocketQueueTransport.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Queue\QueueEnvelope;

interface QueueTransportInterface {

    public const CHANNEL_REQUEST = 'request';
    public const CHANNEL_RESPONSE = 'response';

    /**
     * Create / ensure request and response channels are ready.
     */
    public function init(): bool;

    /**
     * Health check: channels exist and are usable.
     */
    public function detect(): bool;

    /**
     * Enqueue an envelope on a channel. Uses $envelope->id; returns that id.
     */
    public function dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string;

    /**
     * Pull the next available envelope on a channel, or null if empty / timed out.
     *
     * @param float|null $timeoutSec Optional wait hint (Memory ignores; File may sleep briefly)
     */
    public function receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope;

    /**
     * Claim an envelope by id or correlationId stamp on the given channel.
     *
     * @param float|null $timeoutSec Optional wait hint
     */
    public function receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope;

    /**
     * Mark successfully processed (remove from transport).
     */
    public function ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void;

    /**
     * Mark processing failed. If $requeue, put back for another attempt.
     */
    public function nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void;

    /**
     * Permanently fail (e.g. move to failed store) with optional reason.
     */
    public function fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void;
}
