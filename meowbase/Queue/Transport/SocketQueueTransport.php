<?php
/**
 * SocketQueueTransport.php - TCP/Unix client for the socket broker
 *
 * QueueTransportInterface talking JSON lines to SocketQueueBroker. Supports
 * notify (waitForNotify) for RPC. Pair with bin/queue.php --type=socket --broker
 * on the server side.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use RuntimeException;

class SocketQueueTransport implements QueueTransportInterface, QueueResponseNotifierInterface {

    use ErrorCtrl;
    use QueueTransportApiKey;


    public const ERR_LISTEN = 1;
    public const ERR_WRITE = 2;
    public const ERR_READ = 3;
    public const ERR_INVALID_FRAME = 4;
    public const ERR_DUPLICATE_ID = 5;
    public const ERR_UNKNOWN_ID = 6;
    public const ERR_REQUEST = 7;
    public const ERR_PING = 8;
    public const ERR_CONNECT = 9;
    public const ERR_INVALID_ENVELOPE = 10;

    protected string $listen;

    protected float $timeoutSec;

    /** @var resource|null */
    protected $connection = null;

    protected bool $ready = false;

    protected int $requestSeq = 0;

    /** @var list<string> */
    protected array $notifyBuffer = [];

    /**
     * Require a listen address, normalize it, and store the connect timeout
     * (minimum 0.1 seconds). Throws when listen is missing.
     *
     * @param array{listen?: string, timeoutSec?: float|int|string} $config
     */
    public function __construct(array $config) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $listen = (string)($config['listen'] ?? '');
        if ($listen === '') {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Socket queue driver requires driverList[socket][listen]';
            $this->throwException($this->lastError, self::ERR_LISTEN);
        }
        $this->listen = SocketQueueBroker::normalizeListen($listen);
        $this->timeoutSec = max(0.1, (float)($config['timeoutSec'] ?? 5.0));
    }

    /**
     * Drop any existing connection, reconnect, ping the broker, and mark ready.
     */
    public function init(): bool {
        $this->disconnect();
        $this->ensureConnected();
        $this->ping();
        $this->ready = true;

        return true;
    }

    /**
     * Return true when a ping to the broker succeeds; false on RuntimeException.
     */
    public function detect(): bool {
        try {
            $this->ping();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Send a sealed envelope to the broker on the given channel. Returns the
     * broker message id, or the envelope id when the broker omits one.
     */
    public function dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string {
        $result = $this->call([
            'op' => 'dispatch',
            'channel' => $channel,
            'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
        ]);

        return (string)($result['messageId'] ?? $envelope->id);
    }

    /**
     * Ask the broker for the next envelope on a channel. Decrypts payload data
     * and fails the claimed message if decrypt or rebuild fails. Returns null when empty.
     */
    public function receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope {
        $result = $this->call([
            'op' => 'receive',
            'channel' => $channel,
            'timeoutSec' => $timeoutSec,
        ]);

        return $this->envelopeFromResult($result, $channel);
    }

    /**
     * Ask the broker to claim a specific id or correlation id. Decrypts on success
     * and fails the claimed message if rebuild fails. Returns null when not found.
     */
    public function receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope {
        $result = $this->call([
            'op' => 'receiveById',
            'channel' => $channel,
            'lookupId' => $id,
            'timeoutSec' => $timeoutSec,
        ]);

        return $this->envelopeFromResult($result, $channel);
    }

    /**
     * Tell the broker the envelope was processed successfully so it can be removed.
     */
    public function ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void {
        $this->call([
            'op' => 'ack',
            'channel' => $channel,
            'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
        ]);
    }

    /**
     * Tell the broker processing failed. Requeues when `$requeue` is true;
     * otherwise the broker marks the job failed.
     */
    public function nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void {
        $this->call([
            'op' => 'nack',
            'channel' => $channel,
            'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
            'requeue' => $requeue,
        ]);
    }

    /**
     * Tell the broker to permanently fail the envelope with an optional reason.
     */
    public function fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void {
        $this->call([
            'op' => 'fail',
            'channel' => $channel,
            'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
            'reason' => $reason,
        ]);
    }

    /**
     * Return true when a live broker connection exists so waitForNotify can block.
     */
    public function supportsNotify(): bool {
        return is_resource($this->connection);
    }

    /**
     * Subscribe to response ids and wait up to `$timeoutSec` for a notify frame.
     * Does not claim or ack the envelope. Returns a matching lookup id, or null.
     *
     * @param list<string> $ids
     */
    public function waitForNotify(array $ids, float $timeoutSec): ?string {
        $hit = $this->takeBufferedNotify($ids);
        if ($hit !== null) {
            return $hit;
        }
        try {
            $this->call(['op' => 'subscribe', 'ids' => array_values($ids)]);
        } catch (RuntimeException) {
            return null;
        }
        $hit = $this->takeBufferedNotify($ids);
        if ($hit !== null) {
            return $hit;
        }
        if ($timeoutSec <= 0 || !is_resource($this->connection)) {
            return null;
        }
        $sec = (int)$timeoutSec;
        $usec = (int)(($timeoutSec - $sec) * 1_000_000);
        $read = [$this->connection];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, $sec, $usec);
        if ($ready === false || $ready === 0) {
            return null;
        }
        $line = $this->readLine();
        if ($line === null) {
            return null;
        }
        $decoded = SocketQueueProtocol::decodeLine($line);
        if ($decoded === null) {
            return null;
        }
        $this->ingestFrame($decoded);

        return $this->takeBufferedNotify($ids);
    }

    /**
     * Send one JSON-line request, skipping notify frames, and return the matching
     * result. Reconnects once on write failure. Throws on read, frame, or broker errors.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    protected function call(array $request): array {
        $this->requestSeq++;
        $request['id'] = (string)$this->requestSeq;

        $this->ensureConnected();
        $line = SocketQueueProtocol::encodeLine($request);

        if (@fwrite($this->connection, $line) === false) {
            $this->disconnect();
            $this->ensureConnected();
            if (@fwrite($this->connection, $line) === false) {
                $this->exceptionClass = RuntimeException::class;
                $this->lastError = 'Socket queue write failed';
                $this->throwException($this->lastError, self::ERR_WRITE);
            }
        }

        $requestId = $request['id'];
        for ($i = 0; $i < 32; $i++) {
            $responseLine = $this->readLine();
            if ($responseLine === null) {
                $this->disconnect();
                $this->exceptionClass = RuntimeException::class;
                $this->lastError = 'Socket queue read failed';
                $this->throwException($this->lastError, self::ERR_READ);
            }

            $response = SocketQueueProtocol::decodeLine($responseLine);
            if ($response === null) {
                $this->exceptionClass = RuntimeException::class;
                $this->lastError = 'Invalid socket queue response frame';
                $this->throwException($this->lastError, self::ERR_INVALID_FRAME);
            }
            if (($response['notify'] ?? false) === true) {
                $this->ingestFrame($response);
                continue;
            }
            if ((string)($response['id'] ?? '') !== $requestId) {
                continue;
            }
            if (($response['ok'] ?? false) !== true) {
                $error = is_array($response['error'] ?? null) ? $response['error'] : [];
                $message = (string)($error['message'] ?? 'Socket queue request failed');
                $code = (string)($error['code'] ?? 'runtime_error');
                if ($code === 'duplicate_id') {
                    $this->exceptionClass = RuntimeException::class;
                    $this->lastError = $message;
                    $this->throwException($this->lastError, self::ERR_DUPLICATE_ID);
                }
                if ($code === 'unknown_id') {
                    $this->exceptionClass = RuntimeException::class;
                    $this->lastError = $message;
                    $this->throwException($this->lastError, self::ERR_UNKNOWN_ID);
                }
                $this->exceptionClass = RuntimeException::class;
                $this->lastError = $message;
                $this->throwException($this->lastError, self::ERR_REQUEST);
            }

            $result = $response['result'] ?? [];

            return is_array($result) ? $result : [];
        }

        $this->exceptionClass = RuntimeException::class;
        $this->lastError = 'Socket queue read failed';
        $this->throwException($this->lastError, self::ERR_READ);
        return [];
    }

    /**
     * Send a ping op and throw when the broker does not reply with pong true.
     */
    protected function ping(): void {
        $result = $this->call(['op' => 'ping']);
        if (($result['pong'] ?? false) !== true) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Socket queue ping failed';
            $this->throwException($this->lastError, self::ERR_PING);
        }
    }

    /**
     * Open a blocking socket to the broker when none is connected. Throws on connect failure.
     */
    protected function ensureConnected(): void {
        if (is_resource($this->connection)) {
            return;
        }

        $errno = 0;
        $errstr = '';
        $connection = @stream_socket_client(
            $this->listen,
            $errno,
            $errstr,
            $this->timeoutSec,
            STREAM_CLIENT_CONNECT
        );
        if ($connection === false) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = "Cannot connect to socket queue broker at {$this->listen}: [{$errno}] {$errstr}";
            $this->throwException($this->lastError, self::ERR_CONNECT);
        }
        stream_set_blocking($connection, true);
        stream_set_timeout($connection, (int)ceil($this->timeoutSec));
        $this->connection = $connection;
    }

    /**
     * Close the broker socket if open and clear the ready flag.
     */
    protected function disconnect(): void {
        if (is_resource($this->connection)) {
            @fclose($this->connection);
        }
        $this->connection = null;
        $this->ready = false;
    }

    /**
     * Read one line from the broker socket. Returns null when disconnected or fgets fails.
     */
    protected function readLine(): ?string {
        if (!is_resource($this->connection)) {
            return null;
        }

        $line = @fgets($this->connection);

        return ($line === false) ? null : $line;
    }

    /**
     * Buffer a notify frame's lookupId, keeping at most 64 recent ids.
     *
     * @param array<string, mixed> $frame
     */
    protected function ingestFrame(array $frame): void {
        if (($frame['notify'] ?? false) !== true) {
            return;
        }
        $lookupId = $frame['lookupId'] ?? null;
        if (!is_string($lookupId) || $lookupId === '') {
            return;
        }
        $this->notifyBuffer[] = $lookupId;
        while (count($this->notifyBuffer) > 64) {
            array_shift($this->notifyBuffer);
        }
    }

    /**
     * Remove and return the first buffered notify id that is in `$ids`, or null.
     *
     * @param list<string> $ids
     */
    protected function takeBufferedNotify(array $ids): ?string {
        foreach ($this->notifyBuffer as $i => $lookupId) {
            if (in_array($lookupId, $ids, true)) {
                array_splice($this->notifyBuffer, $i, 1);

                return $lookupId;
            }
        }

        return null;
    }

    /**
     * Decrypt and rebuild an envelope from a broker result. On failure, best-effort
     * fails the already-claimed message, then rethrows. Returns null when the
     * broker sent no envelope.
     *
     * @param array<string, mixed> $result
     */
    private function envelopeFromResult(array $result, string $channel): ?QueueEnvelope {
        $data = $result['envelope'] ?? null;
        if ($data === null) {
            return null;
        }
        if (!is_array($data)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Invalid envelope in socket queue response';
            $this->throwException($this->lastError, self::ERR_INVALID_ENVELOPE);
        }

        try {
            return QueueEnvelope::createFromArray($this->openEnvelopeArray($data));
        } catch (\Throwable $e) {
            // Broker already moved the message to processing — fail it before surfacing.
            try {
                $this->call([
                    'op' => 'fail',
                    'channel' => $channel,
                    'envelope' => $data,
                    'reason' => $e->getMessage(),
                ]);
            } catch (\Throwable) {
                // Best-effort cleanup; still surface the decrypt failure.
            }
            throw $e;
        }
    }
}
