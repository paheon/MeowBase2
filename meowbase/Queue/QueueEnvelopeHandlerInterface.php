<?php
/**
 * QueueEnvelopeHandlerInterface.php - Worker handler contract
 *
 * handle(QueueEnvelope): ?array. Return an array to send as a response envelope
 * when expectResponse is true; return null for fire-and-forget. MailSendHandler
 * is the built-in mail.send implementation.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

interface QueueEnvelopeHandlerInterface {
    /**
     * Process one request envelope. Return a response payload array, or null
     * which workers treat as an empty successful payload.
     *
     * @return array<string, mixed>|null Response payload; null treated as empty array on success
     */
    public function handle(QueueEnvelope $envelope): ?array;
}
