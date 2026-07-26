<?php
/**
 * QueueEnvelopeHandlerInterface - Handler contract for queue envelopes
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
     * @return array<string, mixed>|null Response payload; null treated as empty array on success
     */
    public function handle(QueueEnvelope $envelope): ?array;
}
