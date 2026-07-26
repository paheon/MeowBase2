<?php
/**
 * QueueWorker - Consume and handle queue envelopes
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Log\LogLevel;
use Throwable;

class QueueWorker {

    use PropertyCtrl;

    protected QueueTransportInterface $transport;

    /** @var array<string, QueueEnvelopeHandlerInterface|callable> */
    protected array $handlers = [];

    protected ?ContainerInterface $container = null;

    protected ?SysLog $logger = null;

    public function __construct(
        QueueTransportInterface $transport,
        ?ContainerInterface $container = null,
        ?SysLog $logger = null,
        array $handlers = [],
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['transport', 'handlers', 'container', 'logger']);
        $this->transport = $transport;
        $this->container = $container;
        $this->logger = $logger;
        $this->handlers = $handlers;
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
     * Share handlers registered on a manager (type map).
     */
    public function useHandlersFrom(QueueManager $manager): void {
        foreach ($manager->handlers as $type => $handler) {
            $this->handlers[$type] = $handler;
        }
    }

    /**
     * Process jobs until empty or $maxJobs reached (0 = until empty).
     *
     * @return int Number of jobs processed (attempted)
     */
    public function run(int $maxJobs = 0, ?float $timeoutSec = null): int {
        $processed = 0;

        while ($maxJobs === 0 || $processed < $maxJobs) {
            $envelope = $this->transport->receive(QueueTransportInterface::CHANNEL_REQUEST, $timeoutSec);
            if ($envelope === null) {
                break;
            }

            $this->processEnvelope($envelope);
            $processed++;
        }

        return $processed;
    }

    public function processEnvelope(QueueEnvelope $envelope): void {
        $attempts = (int)($envelope->stamps['attempts'] ?? 0) + 1;
        $retry = (int)($envelope->stamps['retry'] ?? 0);
        $envelope = $envelope->withStamp('attempts', $attempts);
        $channel = QueueTransportInterface::CHANNEL_REQUEST;

        try {
            $this->dispatchToHandler($envelope);
            $this->transport->ack($envelope, $channel);
        } catch (Throwable $e) {
            $this->log('Queue job failed: ' . $e->getMessage(), LogLevel::ERROR, [
                'type' => $envelope->type,
                'service' => $envelope->service,
                'attempts' => $attempts,
                'retry' => $retry,
            ]);

            // Permanent: missing / invalid handler
            if ($e instanceof InvalidArgumentException) {
                $this->transport->fail($envelope, $e->getMessage(), $channel);
                return;
            }

            if ($attempts <= $retry) {
                $this->transport->nack($envelope, true, $channel);
                return;
            }

            $this->transport->fail($envelope, $e->getMessage(), $channel);
        }
    }

    protected function dispatchToHandler(QueueEnvelope $envelope): void {
        $type = $envelope->type;

        if (isset($this->handlers[$type])) {
            $handler = $this->handlers[$type];
            if ($handler instanceof QueueEnvelopeHandlerInterface) {
                $handler->handle($envelope);
                return;
            }
            ($handler)($envelope);
            return;
        }

        if ($this->container === null) {
            throw new InvalidArgumentException(
                "No handler registered for type \"{$type}\" and no container for service fallback"
            );
        }

        $serviceId = $envelope->service;
        if ($serviceId === '' || !$this->container->has($serviceId)) {
            throw new InvalidArgumentException(
                "No handler for type \"{$type}\" and service \"{$serviceId}\" is not in the container"
            );
        }

        $service = $this->container->get($serviceId);
        if (!$service instanceof QueueEnvelopeHandlerInterface) {
            throw new InvalidArgumentException(
                "Service \"{$serviceId}\" must implement " . QueueEnvelopeHandlerInterface::class
            );
        }

        $service->handle($envelope);
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function log(string $message, string $level = LogLevel::DEBUG, array $context = []): void {
        if ($this->logger === null) {
            return;
        }
        $this->logger->log($level, $message, $context);
    }
}
