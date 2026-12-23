<?php
/**
 * QueueResponseNotifierInterface.php - Optional wait-for-id notification
 *
 * supportsNotify() and waitForNotify(ids, timeout). Socket and Redis transports
 * implement this so QueueDispatcher::ask() can block on a push instead of polling
 * receiveById().
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

interface QueueResponseNotifierInterface {

    /**
     * Return true when this transport can wait for a push notification instead of polling.
     */
    public function supportsNotify(): bool;

    /**
     * Block up to $timeoutSec until one of $ids is likely ready on the response channel.
     * Must not claim or ack the envelope. Returns that lookup id, or null.
     *
     * @param list<string> $ids
     */
    public function waitForNotify(array $ids, float $timeoutSec): ?string;
}
