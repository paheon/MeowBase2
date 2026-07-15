<?php
/**
 * QueueManager - Dispatch envelopes onto a transport
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use InvalidArgumentException;

class QueueManager {

    use PropertyCtrl;

    protected QueueTransportInterface $transport;

    /** @var array<string, QueueEnvelopeHandlerInterface|callable> */
    protected array $handlers = [];

    protected int $defaultRetry = 0;

    public function __construct(QueueTransportInterface $transport, int $defaultRetry = 0) {
        $this->denyWrite = array_merge($this->denyWrite, ['transport', 'handlers']);
        $this->transport = $transport;
        $this->defaultRetry = max(0, $defaultRetry);
    }

    public function getTransport(): QueueTransportInterface {
        return $this->transport;
    }

    /**
     * @param QueueEnvelopeHandlerInterface|callable(QueueEnvelope):void $handler
     */
    public function registerHandler(string $type, QueueEnvelopeHandlerInterface|callable $handler): void {
        $type = trim($type);
        if ($type === '') {
            throw new InvalidArgumentException('Handler type cannot be empty');
        }
        $this->handlers[$type] = $handler;
    }

    /**
     * @return array<string, QueueEnvelopeHandlerInterface|callable>
     */
    public function getHandlers(): array {
        return $this->handlers;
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

        $envelope = new QueueEnvelope($this->generateId(), $type, $service, $data, $stamps);

        return $this->transport->dispatch($envelope);
    }

    public function dispatchEnvelope(QueueEnvelope $envelope): string {
        if (!$envelope->hasStamp('retry')) {
            $envelope = $envelope->withStamp('retry', $this->defaultRetry);
        }
        if (!$envelope->hasStamp('attempts')) {
            $envelope = $envelope->withStamp('attempts', 0);
        }

        return $this->transport->dispatch($envelope);
    }

    protected function generateId(): string {
        return date('YmdHis') . '-' . bin2hex(random_bytes(8));
    }
}
