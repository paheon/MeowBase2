<?php
/**
 * QueueResponseNotifierInterface - Optional wake-up for pending Dispatcher responses
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

interface QueueResponseNotifierInterface {

    public function supportsNotify(): bool;

    /**
     * Block up to $timeoutSec until one of $ids is likely ready on the response channel.
     * Must not claim or ack the envelope. Returns that lookup id, or null.
     *
     * @param list<string> $ids
     */
    public function waitForNotify(array $ids, float $timeoutSec): ?string;
}
