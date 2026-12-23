<?php
/**
 * QueueWorker.php - Run handlers against received envelopes
 *
 * registerHandler() maps type to a QueueEnvelopeHandlerInterface or callable.
 * run() loops receive -> processEnvelope -> respond. Handlers may also be resolved
 * from the container. Logs via SysLog. Used by QueueCliRunner single-worker and
 * ProcessPool children.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Log\LogLevel;
use Throwable;

class QueueWorker {

    use ErrorCtrl;
    use PropertyCtrl;


    public const ERR_EMPTY_TYPE = 1;
    public const ERR_NO_HANDLER = 2;
    public const ERR_SERVICE = 3;
    public const ERR_HANDLER_INTERFACE = 4;

    protected QueueTransportInterface $transport;

    /** @var array<string, QueueEnvelopeHandlerInterface|callable> */
    protected array $handlers = [];

    protected ?ContainerInterface $container = null;

    protected ?SysLog $logger = null;

    /**
     * Bind the transport, optional container and logger, and an initial handler map.
     * Transport, handlers, container, and logger are write-denied after construction.
     */
    public function __construct(
        QueueTransportInterface $transport,
        ?ContainerInterface $container = null,
        ?SysLog $logger = null,
        array $handlers = [],
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['transport', 'handlers', 'container', 'logger']);
        $this->exceptionClass = InvalidArgumentException::class;
        $this->useException = true;
        $this->transport = $transport;
        $this->container = $container;
        $this->logger = $logger;
        $this->handlers = $handlers;
    }

    /**
     * Register a handler for a job type. Empty type is rejected with an exception.
     *
     * @param QueueEnvelopeHandlerInterface|callable(QueueEnvelope):(?array) $handler
     */
    public function registerHandler(string $type, QueueEnvelopeHandlerInterface|callable $handler): void {
        $type = trim($type);
        if ($type === '') {
            $this->lastError = 'Handler type cannot be empty';
            $this->log($this->lastError, LogLevel::ERROR);
            $this->throwException($this->lastError, self::ERR_EMPTY_TYPE);
            return;
        }
        $this->handlers[$type] = $handler;
    }

    /**
     * Process jobs until empty or $maxJobs reached (0 = until empty).
     * Prefer QueueReceiver::run for request/response flows.
     *
     * @return int Number of jobs processed (attempted)
     */
    public function run(int $maxJobs = 0, ?float $timeoutSec = null): int {
        $processed = 0;
        $channel = QueueTransportInterface::CHANNEL_REQUEST;

        while ($maxJobs === 0 || $processed < $maxJobs) {
            $envelope = $this->transport->receive($channel, $timeoutSec);
            if ($envelope === null) {
                break;
            }

            $payload = $this->processEnvelope($envelope);
            if ($payload !== null) {
                $this->transport->ack($envelope, $channel);
            }
            $processed++;
        }

        return $processed;
    }

    /**
     * Increment the attempts stamp and run the handler. On success returns the
     * payload (empty array if the handler returned null). On failure this method
     * nacks with requeue when attempts are still within retry, otherwise fails
     * the job; InvalidArgumentException always fails immediately. Returns null
     * after nack/fail.
     *
     * @return array<string, mixed>|null Payload on success; null when nack/fail already applied
     */
    public function processEnvelope(QueueEnvelope $envelope): ?array {
        $attempts = (int)($envelope->stamps['attempts'] ?? 0) + 1;
        $retry = (int)($envelope->stamps['retry'] ?? 0);
        $envelope = $envelope->withStamp('attempts', $attempts);
        $channel = QueueTransportInterface::CHANNEL_REQUEST;

        try {
            $payload = $this->dispatchToHandler($envelope);

            return $payload ?? [];
        } catch (Throwable $e) {
            $this->log('Queue job failed: ' . $e->getMessage(), LogLevel::ERROR, [
                'type' => $envelope->type,
                'service' => $envelope->service,
                'attempts' => $attempts,
                'retry' => $retry,
            ]);

            if ($e instanceof InvalidArgumentException) {
                $this->transport->fail($envelope, $e->getMessage(), $channel);
                return null;
            }

            if ($attempts <= $retry) {
                $this->transport->nack($envelope, true, $channel);
                return null;
            }

            $this->transport->fail($envelope, $e->getMessage(), $channel);
            return null;
        }
    }

    /**
     * Invoke the registered handler for the envelope type, or fall back to a
     * container service named by the envelope. Throws when no handler can be found.
     *
     * @return array<string, mixed>|null
     */
    protected function dispatchToHandler(QueueEnvelope $envelope): ?array {
        $type = $envelope->type;

        if (isset($this->handlers[$type])) {
            $handler = $this->handlers[$type];
            if ($handler instanceof QueueEnvelopeHandlerInterface) {
                return $handler->handle($envelope);
            }

            return ($handler)($envelope);
        }

        if ($this->container === null) {
            $this->lastError = "No handler registered for type \"{$type}\" and no container for service fallback";
            $this->log($this->lastError, LogLevel::ERROR, ['type' => $type]);
            $this->throwException($this->lastError, self::ERR_NO_HANDLER);
            return null;
        }

        $serviceId = $envelope->service;
        if ($serviceId === '' || !$this->container->has($serviceId)) {
            $this->lastError = "No handler for type \"{$type}\" and service \"{$serviceId}\" is not in the container";
            $this->log($this->lastError, LogLevel::ERROR, ['type' => $type, 'service' => $serviceId]);
            $this->throwException($this->lastError, self::ERR_SERVICE);
            return null;
        }

        $service = $this->container->get($serviceId);
        if (!$service instanceof QueueEnvelopeHandlerInterface) {
            $this->lastError = "Service \"{$serviceId}\" must implement " . QueueEnvelopeHandlerInterface::class;
            $this->log($this->lastError, LogLevel::ERROR, ['type' => $type, 'service' => $serviceId]);
            $this->throwException($this->lastError, self::ERR_HANDLER_INTERFACE);
            return null;
        }

        return $service->handle($envelope);
    }

    /**
     * Write a log line when a SysLog instance is attached; otherwise no-op.
     *
     * @param array<string, mixed> $context
     */
    protected function log(string $message, string $level = LogLevel::DEBUG, array $context = []): void {
        if ($this->logger === null) {
            return;
        }
        $this->logger->log($level, $message, $context);
    }
}
