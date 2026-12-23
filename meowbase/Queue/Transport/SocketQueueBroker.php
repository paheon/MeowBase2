<?php
/**
 * SocketQueueBroker.php - In-process socket queue broker
 *
 * Listens on TCP or Unix socket, multiplexes clients, and holds request/response
 * queues in memory. Optional snapshot persistMode (shutdown|mutation) and
 * persistPath JSON via SocketQueueSnapshot. Run via QueueCliRunner --broker.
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
use ReflectionClass;
use RuntimeException;
use Throwable;

class SocketQueueBroker {

    use ErrorCtrl;

    public const ERR_LISTEN = 1;
    public const ERR_LISTEN_ADDRESS = 2;
    public const ERR_UNIX_SOCKET = 3;
    public const ERR_LISTEN_FORMAT = 4;
    public const ERR_DISPATCH = 5;
    public const ERR_SUBSCRIBE = 6;
    public const ERR_RECEIVE = 7;
    public const ERR_OPERATION = 8;
    public const ERR_ENVELOPE = 9;
    public const ERR_UNKNOWN_OP = 10;

    protected MemoryQueueTransport $store;

    protected string $listen;

    protected bool $running = true;

    protected ?SocketQueueSnapshot $snapshot = null;

    /** @var callable(string): void|null */
    protected $persistErrorHandler = null;

    /**
     * @var array<int, array{socket: mixed, ids: list<string>}>
     */
    protected array $subscriptions = [];

    /**
     * Normalize the listen address and bind an in-memory store. When a snapshot
     * file exists, loads it into the store (requeueing processing jobs).
     */
    public function __construct(
        string $listen,
        ?MemoryQueueTransport $store = null,
        ?SocketQueueSnapshot $snapshot = null,
        ?callable $persistErrorHandler = null,
    ) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->listen = self::normalizeListen($listen);
        $this->store = $store ?? new MemoryQueueTransport();
        $this->snapshot = $snapshot;
        $this->persistErrorHandler = $persistErrorHandler;

        if ($this->snapshot !== null && $this->snapshot->exists()) {
            $this->snapshot->loadInto($this->store);
        }
    }

    /**
     * Build a broker from socket driver config, attaching a snapshot helper
     * from persistPath/persistMode.
     *
     * @param array<string, mixed> $socketConfig
     */
    public static function fromSocketConfig(
        string $listen,
        array $socketConfig,
        ?callable $persistErrorHandler = null,
        ?MemoryQueueTransport $store = null,
    ): self {
        $snapshot = SocketQueueSnapshot::fromConfig($socketConfig);

        return new self($listen, $store, $snapshot, $persistErrorHandler);
    }

    /**
     * Return the in-memory store that holds request and response envelopes.
     */
    public function getStore(): MemoryQueueTransport {
        return $this->store;
    }

    /**
     * Return the snapshot helper, or null when persistence is not configured.
     */
    public function getSnapshot(): ?SocketQueueSnapshot {
        return $this->snapshot;
    }

    /**
     * Return the normalized listen address (tcp:// or unix://).
     */
    public function getListen(): string {
        return $this->listen;
    }

    /**
     * Request the run() loop to exit after the current select cycle.
     */
    public function stop(): void {
        $this->running = false;
    }

    /**
     * Return the replyTo stamp when present, otherwise the envelope id.
     * Used as the notify lookup id for response-channel dispatches.
     */
    public static function responseLookupId(QueueEnvelope $envelope): string {
        $replyTo = $envelope->stamps['replyTo'] ?? null;
        if (is_string($replyTo) && $replyTo !== '') {
            return $replyTo;
        }

        return $envelope->id;
    }

    /**
     * Dispatch one protocol op against the store. Mutating ops may persist a
     * snapshot. Returns an ok/result or ok/error frame; does not throw to the caller.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function handleRequest(array $request, mixed $client = null): array {
        $correlationId = (string)($request['id'] ?? '');
        $op = (string)($request['op'] ?? '');

        try {
            $result = match ($op) {
                'ping' => ['pong' => true],
                'dispatch' => $this->opDispatch($request),
                'receive' => $this->opReceive($request),
                'receiveById' => $this->opReceiveById($request),
                'ack' => $this->opAck($request),
                'nack' => $this->opNack($request),
                'fail' => $this->opFail($request),
                'subscribe' => $this->opSubscribe($request, $client),
                default => $this->invalidArgument('Unknown socket queue op: ' . ($request['op'] ?? '')),
            };

            if ($this->isMutatingOp($op)) {
                $this->persistOnMutation();
            }

            return [
                'id' => $correlationId,
                'ok' => true,
                'result' => $result,
            ];
        } catch (Throwable $e) {
            return [
                'id' => $correlationId,
                'ok' => false,
                'error' => [
                    'code' => self::errorCode($e),
                    'message' => $e->getMessage(),
                ],
            ];
        }
    }

    /**
     * Listen, accept clients, and serve JSON-line requests until stop().
     * Closes sockets and writes a shutdown snapshot before returning.
     *
     * @return never
     */
    public function run(): void {
        $server = @stream_socket_server($this->listen, $errno, $errstr);
        if ($server === false) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = "Socket queue broker cannot listen on {$this->listen}: [{$errno}] {$errstr}";
            $this->throwException($this->lastError, self::ERR_LISTEN);
        }

        stream_set_blocking($server, false);

        /** @var list<resource> $clients */
        $clients = [];

        while ($this->running) {
            $read = [$server, ...$clients];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 1);
            if ($ready === false) {
                continue;
            }
            if ($ready === 0) {
                continue;
            }

            foreach ($read as $socket) {
                if ($socket === $server) {
                    $client = @stream_socket_accept($server);
                    if ($client !== false) {
                        stream_set_blocking($client, true);
                        $clients[] = $client;
                    }
                    continue;
                }

                $line = @fgets($socket);
                if ($line === false || $line === '') {
                    $this->removeClient($clients, $socket);
                    continue;
                }

                $request = SocketQueueProtocol::decodeLine($line);
                if ($request === null) {
                    $response = [
                        'id' => '',
                        'ok' => false,
                        'error' => ['code' => 'invalid_frame', 'message' => 'Invalid JSON frame'],
                    ];
                } else {
                    $response = $this->handleRequest($request, $socket);
                }

                @fwrite($socket, SocketQueueProtocol::encodeLine($response));
            }
        }

        foreach ($clients as $client) {
            if (is_resource($client)) {
                @fclose($client);
            }
        }
        if (is_resource($server)) {
            @fclose($server);
        }

        $this->persistOnShutdown();
    }

    /**
     * Validate and return a tcp://host:port or unix:// path listen address.
     * Unix sockets throw on Windows. Empty or malformed values throw.
     */
    public static function normalizeListen(string $listen): string {
        $listen = trim($listen);
        if ($listen === '') {
            $helper = self::newErrorController();
            $helper->exceptionClass = InvalidArgumentException::class;
            $helper->lastError = 'Socket queue listen address is required';
            $helper->throwException($helper->lastError, self::ERR_LISTEN_ADDRESS);
        }

        if (preg_match('#^tcp://[^:]+:\d+$#', $listen) === 1) {
            return $listen;
        }

        if (str_starts_with($listen, 'unix://')) {
            if (DIRECTORY_SEPARATOR === '\\') {
                $helper = self::newErrorController();
                $helper->exceptionClass = InvalidArgumentException::class;
                $helper->lastError = 'Unix domain sockets are not supported on Windows; use tcp://host:port';
                $helper->throwException($helper->lastError, self::ERR_UNIX_SOCKET);
            }

            return $listen;
        }

        $helper = self::newErrorController();
        $helper->exceptionClass = InvalidArgumentException::class;
        $helper->lastError = 'Socket queue listen must be tcp://host:port or unix:///path/to.sock, got: ' . $listen;
        $helper->throwException($helper->lastError, self::ERR_LISTEN_FORMAT);
        return $listen;
    }

    /**
     * Enqueue the request envelope on the store. Response-channel dispatches
     * emit a notify to subscribed clients.
     *
     * @param array<string, mixed> $request
     * @return array{messageId: string}
     */
    private function opDispatch(array $request): array {
        $channel = (string)($request['channel'] ?? QueueTransportInterface::CHANNEL_REQUEST);
        $envelopeData = $request['envelope'] ?? null;
        if (!is_array($envelopeData)) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'dispatch requires envelope array';
            $this->throwException($this->lastError, self::ERR_DISPATCH);
        }
        $envelope = $this->envelopeFromArray($envelopeData);
        $messageId = $this->store->dispatch($envelope, $channel);
        if ($channel === QueueTransportInterface::CHANNEL_RESPONSE) {
            $this->emitNotify(self::responseLookupId($envelope));
        }

        return ['messageId' => $messageId];
    }

    /**
     * Record the client's interest in a set of response lookup ids.
     * Returns how many non-empty string ids were stored.
     *
     * @param array<string, mixed> $request
     * @return array{subscribed: int}
     */
    private function opSubscribe(array $request, mixed $client): array {
        $ids = $request['ids'] ?? [];
        if (!is_array($ids)) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'subscribe requires ids array';
            $this->throwException($this->lastError, self::ERR_SUBSCRIBE);
        }
        $clean = [];
        foreach ($ids as $id) {
            if (is_string($id) && $id !== '') {
                $clean[] = $id;
            }
        }
        $key = $this->clientKey($client);
        if ($key !== null) {
            $this->subscriptions[$key] = ['socket' => $client, 'ids' => $clean];
        }

        return ['subscribed' => count($clean)];
    }

    /**
     * Write a notify frame to every subscribed client waiting on `$lookupId`.
     * Drops subscriptions whose socket is no longer usable.
     */
    private function emitNotify(string $lookupId): void {
        $frame = SocketQueueProtocol::encodeLine([
            'ok' => true,
            'notify' => true,
            'lookupId' => $lookupId,
        ]);
        foreach ($this->subscriptions as $key => $row) {
            if (!in_array($lookupId, $row['ids'], true)) {
                continue;
            }
            $socket = $row['socket'];
            if (!is_resource($socket) && !is_object($socket)) {
                unset($this->subscriptions[$key]);
                continue;
            }
            @fwrite($socket, $frame);
        }
    }

    /**
     * Claim the next envelope from the store on the requested channel.
     * Returns a null envelope when the channel is empty.
     *
     * @param array<string, mixed> $request
     * @return array{envelope: array<string, mixed>|null}
     */
    private function opReceive(array $request): array {
        $channel = (string)($request['channel'] ?? QueueTransportInterface::CHANNEL_REQUEST);
        $timeoutSec = isset($request['timeoutSec']) ? (float)$request['timeoutSec'] : null;
        $envelope = $this->store->receive($channel, $timeoutSec);

        return ['envelope' => $envelope?->toArray()];
    }

    /**
     * Claim a store envelope by lookupId. Throws when lookupId is empty.
     * Returns a null envelope when no match is pending.
     *
     * @param array<string, mixed> $request
     * @return array{envelope: array<string, mixed>|null}
     */
    private function opReceiveById(array $request): array {
        $channel = (string)($request['channel'] ?? QueueTransportInterface::CHANNEL_RESPONSE);
        $lookupId = (string)($request['lookupId'] ?? '');
        if ($lookupId === '') {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'receiveById requires lookupId';
            $this->throwException($this->lastError, self::ERR_RECEIVE);
        }
        $timeoutSec = isset($request['timeoutSec']) ? (float)$request['timeoutSec'] : null;
        $envelope = $this->store->receiveById($lookupId, $channel, $timeoutSec);

        return ['envelope' => $envelope?->toArray()];
    }

    /**
     * Ack the request envelope on the store, removing it after success.
     *
     * @param array<string, mixed> $request
     * @return array<string, never>
     */
    private function opAck(array $request): array {
        $channel = (string)($request['channel'] ?? QueueTransportInterface::CHANNEL_REQUEST);
        $envelope = $this->envelopeFromArray($this->requireEnvelopeArray($request));
        $this->store->ack($envelope, $channel);

        return [];
    }

    /**
     * Nack the request envelope. Requeues by default; otherwise the store marks it failed.
     *
     * @param array<string, mixed> $request
     * @return array<string, never>
     */
    private function opNack(array $request): array {
        $channel = (string)($request['channel'] ?? QueueTransportInterface::CHANNEL_REQUEST);
        $requeue = (bool)($request['requeue'] ?? true);
        $envelope = $this->envelopeFromArray($this->requireEnvelopeArray($request));
        $this->store->nack($envelope, $requeue, $channel);

        return [];
    }

    /**
     * Permanently fail the request envelope on the store with an optional reason.
     *
     * @param array<string, mixed> $request
     * @return array<string, never>
     */
    private function opFail(array $request): array {
        $channel = (string)($request['channel'] ?? QueueTransportInterface::CHANNEL_REQUEST);
        $reason = (string)($request['reason'] ?? '');
        $envelope = $this->envelopeFromArray($this->requireEnvelopeArray($request));
        $this->store->fail($envelope, $reason, $channel);

        return [];
    }

    /**
     * Return the request envelope array, or throw when it is missing or not an array.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function requireEnvelopeArray(array $request): array {
        $envelopeData = $request['envelope'] ?? null;
        if (!is_array($envelopeData)) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Operation requires envelope array';
            $this->throwException($this->lastError, self::ERR_OPERATION);
        }

        return $envelopeData;
    }

    /**
     * Rebuild a QueueEnvelope from broker payload data. Throws when the array is invalid.
     *
     * @param array<string, mixed> $data
     */
    private function envelopeFromArray(array $data): QueueEnvelope {
        $envelope = QueueEnvelope::createFromArray($data);
        if ($envelope === null) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Invalid queue envelope data';
            $this->throwException($this->lastError, self::ERR_ENVELOPE);
        }

        return $envelope;
    }

    /**
     * Return true for dispatch, ack, nack, and fail — ops that change stored queue state.
     */
    private function isMutatingOp(string $op): bool {
        return in_array($op, ['dispatch', 'ack', 'nack', 'fail'], true);
    }

    /**
     * Write a snapshot after a mutating op when persistMode is mutation.
     * Persist errors are reported to the error handler instead of failing the request.
     */
    protected function persistOnMutation(): void {
        if ($this->snapshot === null || !$this->snapshot->shouldPersistOnMutation()) {
            return;
        }

        try {
            $this->snapshot->saveFrom($this->store);
        } catch (RuntimeException $e) {
            $this->notifyPersistError('Socket queue mutation snapshot failed: ' . $e->getMessage());
        }
    }

    /**
     * Write a snapshot when the broker stops, if a snapshot helper is configured.
     * Unlike mutation persist, failures here propagate to the caller.
     */
    protected function persistOnShutdown(): void {
        if ($this->snapshot === null) {
            return;
        }

        $this->snapshot->saveFrom($this->store);
    }

    /**
     * Invoke the persist error callback when one was provided; otherwise ignore.
     */
    protected function notifyPersistError(string $message): void {
        if ($this->persistErrorHandler !== null) {
            ($this->persistErrorHandler)($message);
        }
    }

    /**
     * Map an exception to a protocol error code: invalid_argument, duplicate_id,
     * unknown_id, or runtime_error.
     */
    private static function errorCode(Throwable $e): string {
        if ($e instanceof InvalidArgumentException) {
            return 'invalid_argument';
        }
        if ($e instanceof RuntimeException && str_contains($e->getMessage(), 'Duplicate queue message id')) {
            return 'duplicate_id';
        }
        if ($e instanceof RuntimeException && str_contains($e->getMessage(), 'Unknown queue message id')) {
            return 'unknown_id';
        }

        return 'runtime_error';
    }

    /**
     * Drop subscriptions for a disconnected client, close its socket, and remove
     * it from the client list.
     *
     * @param list<resource> $clients
     * @param resource $socket
     */
    private function removeClient(array &$clients, $socket): void {
        foreach ($this->subscriptions as $key => $row) {
            if ($row['socket'] === $socket) {
                unset($this->subscriptions[$key]);
            }
        }
        if (is_resource($socket)) {
            @fclose($socket);
        }
        $clients = array_values(array_filter(
            $clients,
            static fn ($client): bool => $client !== $socket
        ));
    }

    /**
     * Return a stable integer key for a client socket or object, or null when
     * the client cannot be identified.
     */
    private function clientKey(mixed $client): ?int {
        if (is_object($client)) {
            return spl_object_id($client);
        }
        if (is_resource($client)) {
            return get_resource_id($client);
        }

        return null;
    }

    /**
     * Throw InvalidArgumentException for an unknown or invalid op.
     * The empty-array return is only reached if exceptions are disabled.
     *
     * @return array<string, mixed>
     */
    private function invalidArgument(string $message): array {
        $this->exceptionClass = InvalidArgumentException::class;
        $this->lastError = $message;
        $this->throwException($this->lastError, self::ERR_UNKNOWN_OP);

        return [];
    }

    /**
     * Create a constructor-less instance so static helpers can throw via ErrorCtrl.
     */
    private static function newErrorController(): self {
        /** @var self $helper */
        $helper = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $helper->exceptionClass = RuntimeException::class;
        $helper->useException = true;

        return $helper;
    }
}
