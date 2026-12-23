<?php
/**
 * QueueDispatcher.php - Produce jobs and collect replies
 *
 * dispatch(), fireAndForget(), ask() / waitForResponse(), and non-blocking
 * onResponse / onAnyResponse + tick(). Uses QueueTransportInterface request and
 * response channels. Transports that implement QueueResponseNotifierInterface
 * can waitForNotify() instead of polling. defaultRetry is applied to new
 * envelopes. Uses ErrorCtrl and PropertyCtrl.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Queue\Transport\QueueResponseNotifierInterface;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use RuntimeException;
use Throwable;

class QueueDispatcher {

    use ErrorCtrl;
    use PropertyCtrl;


    public const ERR_TRANSPORT = 1;

    protected QueueTransportInterface $transport;

    protected int $defaultRetry = 0;

    protected int $handlerSerial = 1;

    /**
     * @var array<string, array{handlerId: int, handler: callable, timeoutAt: ?float, onTimeout: ?callable}>
     */
    protected array $pendingResponses = [];

    /** @var array<int, callable> */
    protected array $anyResponses = [];

    /** @var array<int, string> handlerId => envelope lookup id, or '*' for catch-all */
    protected array $handlerIndex = [];

    /**
     * Bind the transport and clamp defaultRetry to zero or greater.
     * The transport property is write-denied after construction.
     */
    public function __construct(QueueTransportInterface $transport, int $defaultRetry = 0) {
        $this->denyWrite = array_merge($this->denyWrite, ['transport']);
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->transport = $transport;
        $this->defaultRetry = max(0, $defaultRetry);
    }

    /**
     * Set the retry count applied to new envelopes that omit a retry stamp.
     * Negative values are stored as 0.
     */
    public function setDefaultRetry(int $defaultRetry): void {
        $this->defaultRetry = max(0, $defaultRetry);
    }

    /**
     * Enqueue a new request envelope. Fills retry, attempts, and expectResponse
     * stamps when missing. Returns the envelope id, or empty string if the
     * transport is not ready.
     *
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
        if (!array_key_exists('expectResponse', $stamps)) {
            $stamps['expectResponse'] = true;
        }

        if (!$this->ensureReady()) {
            return '';
        }
        $envelope = new QueueEnvelope($this->genID(), $type, $service, $data, $stamps);

        return $this->transport->dispatch($envelope, QueueTransportInterface::CHANNEL_REQUEST);
    }

    /**
     * Enqueue an existing envelope on the request channel, filling retry,
     * attempts, and expectResponse stamps when missing. Returns the transport
     * message id, or empty string if the transport is not ready.
     */
    public function dispatchEnvelope(QueueEnvelope $envelope): string {
        if (!$envelope->hasStamp('retry')) {
            $envelope = $envelope->withStamp('retry', $this->defaultRetry);
        }
        if (!$envelope->hasStamp('attempts')) {
            $envelope = $envelope->withStamp('attempts', 0);
        }
        if (!$envelope->hasStamp('expectResponse')) {
            $envelope = $envelope->withStamp('expectResponse', true);
        }

        if (!$this->ensureReady()) {
            return '';
        }

        return $this->transport->dispatch($envelope, QueueTransportInterface::CHANNEL_REQUEST);
    }

    /**
     * Dispatch a request with expectResponse forced to false so workers skip the
     * response channel. Returns the envelope id.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stamps
     */
    public function fireAndForget(string $type, string $service, array $data = [], array $stamps = []): string {
        $stamps['expectResponse'] = false;
        return $this->dispatch($type, $service, $data, $stamps);
    }

    /**
     * Dispatch a request with expectResponse true and block until the matching
     * response arrives or `$timeoutSec` elapses. Returns the response envelope
     * or null on timeout.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stamps
     */
    public function ask(
        string $type,
        string $service,
        array $data = [],
        array $stamps = [],
        ?float $timeoutSec = 5.0,
    ): ?QueueEnvelope {
        $stamps['expectResponse'] = true;
        $id = $this->dispatch($type, $service, $data, $stamps);
        return $this->waitForResponse($id, $timeoutSec);
    }

    /**
     * Register a callback for one response id. Replaces any existing handler for
     * that id. Optional timeout invokes `$onTimeout` during tick(). Returns a
     * handler id that offResponse() can cancel.
     */
    public function onResponse(
        string $id,
        callable $handler,
        ?float $timeoutSec = null,
        ?callable $onTimeout = null,
    ): int {
        foreach ($this->pendingResponses as $existingId => $row) {
            if ($existingId === $id) {
                $this->dropHandler($row['handlerId'], false);
                break;
            }
        }

        $handlerId = $this->handlerSerial++;
        $timeoutAt = null;
        if ($timeoutSec !== null && $timeoutSec > 0) {
            $timeoutAt = microtime(true) + $timeoutSec;
        }
        $this->pendingResponses[$id] = [
            'handlerId' => $handlerId,
            'handler' => $handler,
            'timeoutAt' => $timeoutAt,
            'onTimeout' => $onTimeout,
        ];
        $this->handlerIndex[$handlerId] = $id;

        return $handlerId;
    }

    /**
     * Register a catch-all callback invoked for every delivered response.
     * Returns a handler id that offResponse() can cancel.
     */
    public function onAnyResponse(callable $handler): int {
        $handlerId = $this->handlerSerial++;
        $this->anyResponses[$handlerId] = $handler;
        $this->handlerIndex[$handlerId] = '*';

        return $handlerId;
    }

    /**
     * Remove a pending or catch-all handler by id. Returns false when the id is unknown.
     */
    public function offResponse(int $handlerId): bool {
        return $this->dropHandler($handlerId, false);
    }

    /**
     * Expire timed-out handlers, then try to deliver pending responses.
     * When nothing is ready and `$timeoutSec` is positive, waits on transport
     * notify if supported, otherwise sleeps briefly and polls again.
     * Returns how many handlers fired.
     */
    public function tick(?float $timeoutSec = 0.0): int {
        $this->expirePending();
        $ids = array_keys($this->pendingResponses);
        if ($ids === []) {
            return 0;
        }

        $fired = 0;
        foreach ($ids as $id) {
            if ($this->deliverOne($id)) {
                $fired++;
            }
        }
        if ($fired > 0) {
            return $fired;
        }

        $wait = $timeoutSec ?? 0.0;
        $transport = $this->transport;
        if ($wait > 0 && $transport instanceof QueueResponseNotifierInterface && $transport->supportsNotify()) {
            try {
                $notified = $transport->waitForNotify(array_keys($this->pendingResponses), $wait);
            } catch (Throwable) {
                foreach (array_keys($this->pendingResponses) as $id) {
                    if ($this->deliverOne($id)) {
                        $fired++;
                    }
                }

                return $fired;
            }
            if (is_string($notified) && $notified !== '') {
                if ($this->deliverOne($notified)) {
                    $fired++;
                }
            }

            return $fired;
        }

        if ($wait > 0) {
            $slice = min(0.05, $wait);
            usleep((int)($slice * 1_000_000));
            foreach (array_keys($this->pendingResponses) as $id) {
                if ($this->deliverOne($id)) {
                    $fired++;
                }
            }
        }

        return $fired;
    }

    /**
     * Return true when the transport can push response-ready notifications.
     */
    protected function canNotify(): bool {
        return $this->transport instanceof QueueResponseNotifierInterface
            && $this->transport->supportsNotify();
    }

    /**
     * Block until the response for `$id` is delivered or the timeout expires.
     * Registers a temporary onResponse handler and ticks until capture or deadline.
     * Returns the envelope, or null on timeout.
     */
    public function waitForResponse(string $id, ?float $timeoutSec = 5.0): ?QueueEnvelope {
        $timeout = $timeoutSec ?? 5.0;
        $captured = null;
        $handlerId = $this->onResponse(
            $id,
            static function (QueueEnvelope $envelope) use (&$captured): void {
                $captured = $envelope;
            },
            $timeout > 0 ? $timeout : null,
        );

        if ($timeout <= 0) {
            $this->tick(0.0);
            $this->offResponse($handlerId);

            return $captured;
        }

        $deadline = microtime(true) + $timeout;
        while ($captured === null && microtime(true) < $deadline) {
            if (!isset($this->pendingResponses[$id])) {
                break;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }
            $this->tick($remaining);
        }
        $this->offResponse($handlerId);

        return $captured;
    }

    /**
     * Drop pending handlers whose timeout has passed and invoke their onTimeout callbacks.
     */
    protected function expirePending(): void {
        $now = microtime(true);
        foreach ($this->pendingResponses as $id => $row) {
            if ($row['timeoutAt'] === null || $now < $row['timeoutAt']) {
                continue;
            }
            $onTimeout = $row['onTimeout'];
            $this->dropHandler($row['handlerId'], false);
            if ($onTimeout !== null) {
                $onTimeout($id);
            }
        }
    }

    /**
     * Claim one response by id, ack it, run the matching handler and catch-all
     * callbacks, then drop the handler. Returns false when no response is ready.
     */
    protected function deliverOne(string $id): bool {
        if (!isset($this->pendingResponses[$id])) {
            return false;
        }
        $channel = QueueTransportInterface::CHANNEL_RESPONSE;
        $envelope = $this->transport->receiveById($id, $channel, 0.0);
        if ($envelope === null) {
            return false;
        }
        $this->transport->ack($envelope, $channel);
        $row = $this->pendingResponses[$id];
        $this->dropHandler($row['handlerId'], false);
        ($row['handler'])($envelope);
        foreach ($this->anyResponses as $callback) {
            $callback($envelope);
        }

        return true;
    }

    /**
     * Unregister a handler. When `$runTimeout` is true, invokes the pending
     * handler's onTimeout callback. Returns false when the handler id is unknown.
     */
    protected function dropHandler(int $handlerId, bool $runTimeout): bool {
        if (!isset($this->handlerIndex[$handlerId])) {
            return false;
        }
        $key = $this->handlerIndex[$handlerId];
        unset($this->handlerIndex[$handlerId]);
        if ($key === '*') {
            unset($this->anyResponses[$handlerId]);

            return true;
        }
        $row = $this->pendingResponses[$key] ?? null;
        unset($this->pendingResponses[$key]);
        if ($runTimeout && $row !== null && $row['onTimeout'] !== null) {
            ($row['onTimeout'])($key);
        }

        return true;
    }

    /**
     * Claim a response envelope by id from the response channel and ack it.
     * Returns null when none is available within the timeout.
     */
    public function receiveResponse(string $id, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = QueueTransportInterface::CHANNEL_RESPONSE;
        $envelope = $this->transport->receiveById($id, $channel, $timeoutSec);
        if ($envelope === null) {
            return null;
        }
        $this->transport->ack($envelope, $channel);

        return $envelope;
    }

    /**
     * Initialize the transport and confirm detect(). Throws RuntimeException when
     * the transport is not usable.
     */
    protected function ensureReady(): bool {
        $this->transport->init();
        if (!$this->transport->detect()) {
            $this->lastError = 'Transport not detected';
            $this->throwException($this->lastError, self::ERR_TRANSPORT);
            return false;
        }

        return true;
    }

    /** Generate an RFC 4122 version 4 UUID. */
    protected function genID(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
