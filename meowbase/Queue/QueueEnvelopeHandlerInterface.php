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
    public function handle(QueueEnvelope $envelope): void;
}
