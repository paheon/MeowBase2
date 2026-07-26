<?php
/**
 * QueueDispatcher - Dispatch request envelopes and receive responses
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use RuntimeException;

class QueueDispatcher {

    use PropertyCtrl;

    protected QueueTransportInterface $transport;

    protected int $defaultRetry = 0;

    public function __construct(QueueTransportInterface $transport, int $defaultRetry = 0) {
        $this->denyWrite = array_merge($this->denyWrite, ['transport']);
        $this->transport = $transport;
        $this->defaultRetry = max(0, $defaultRetry);
    }

    public function setDefaultRetry(int $defaultRetry): void {
        $this->defaultRetry = max(0, $defaultRetry);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stamps
     */
    public function dispatch(string $type, string $service, array $data = [], array $stamps = []): string {
        if (!array_key_exists('retry', $stamps)) {
            $stamps['retry'] = $this->defaultRetry;
        }
        if (!array_key_exists('attempts', $stamps)) {
            $stamps['attempts'] = 0;
        }

        $this->ensureReady();
        $envelope = new QueueEnvelope($this->genID(), $type, $service, $data, $stamps);

        return $this->transport->dispatch($envelope, QueueTransportInterface::CHANNEL_REQUEST);
    }

    public function dispatchEnvelope(QueueEnvelope $envelope): string {
        if (!$envelope->hasStamp('retry')) {
            $envelope = $envelope->withStamp('retry', $this->defaultRetry);
        }
        if (!$envelope->hasStamp('attempts')) {
            $envelope = $envelope->withStamp('attempts', 0);
        }

        $this->ensureReady();

        return $this->transport->dispatch($envelope, QueueTransportInterface::CHANNEL_REQUEST);
    }

    public function receiveResponse(string $id, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = QueueTransportInterface::CHANNEL_RESPONSE;
        $envelope = $this->transport->receiveById($id, $channel, $timeoutSec);
        if ($envelope === null) {
            return null;
        }
        $this->transport->ack($envelope, $channel);

        return $envelope;
    }

    protected function ensureReady(): void {
        $this->transport->init();
        if (!$this->transport->detect()) {
            throw new RuntimeException('Transport not detected');
        }
    }

    /** Generate an RFC 4122 version 4 UUID. */
    protected function genID(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
