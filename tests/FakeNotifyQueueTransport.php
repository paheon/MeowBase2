<?php
/**
 * FakeNotifyQueueTransport.php - Test double: MemoryQueueTransport with notify
 *
 * Records waitForNotify calls and can inject the next notify id or throw. Used by
 * QueueDispatcher event tests without a real broker.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueResponseNotifierInterface;

final class FakeNotifyQueueTransport extends MemoryQueueTransport implements QueueResponseNotifierInterface {

    public bool $notifyEnabled = true;

    public ?string $nextNotifyId = null;

    public bool $waitForNotifyShouldThrow = false;

    public int $waitForNotifyCalls = 0;

    /** @var callable|null */
    public $onWaitForNotify = null;

    public function supportsNotify(): bool {
        return $this->notifyEnabled;
    }

    public function waitForNotify(array $ids, float $timeoutSec): ?string {
        $this->waitForNotifyCalls++;
        if ($this->waitForNotifyShouldThrow) {
            throw new RuntimeException('notify-failed');
        }
        if (is_callable($this->onWaitForNotify)) {
            ($this->onWaitForNotify)();
        }
        if ($this->nextNotifyId !== null && in_array($this->nextNotifyId, $ids, true)) {
            $id = $this->nextNotifyId;
            $this->nextNotifyId = null;

            return $id;
        }
        if ($timeoutSec > 0) {
            usleep((int)(min(0.01, $timeoutSec) * 1_000_000));
        }

        return null;
    }
}
