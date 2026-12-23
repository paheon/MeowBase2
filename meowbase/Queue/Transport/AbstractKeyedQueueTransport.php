<?php
/**
 * AbstractKeyedQueueTransport.php - Pending-list transport over a key store
 *
 * Shared dispatch/receive/ack/nack/fail for APCu, Memcached, and Redis.
 * Messages live as JSON records; pending lists plus locks provide cross-process
 * FIFO. receiveById() is used for RPC responses. Decrypt failures are
 * quarantined rather than crashing the worker.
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
use Paheon\MeowBase2\Trait\PropertyCtrl;
use InvalidArgumentException;
use RuntimeException;

class AbstractKeyedQueueTransport implements QueueTransportInterface {

    use PropertyCtrl;
    use ErrorCtrl;
    use QueueTransportApiKey;

    public const ERR_DUPLICATE_ID = 1;
    public const ERR_INVALID_CHANNEL = 2;
    public const ERR_UNKNOWN_ID = 3;

    protected QueueKeyStoreInterface $store;

    protected string $prefix;

    protected bool $ready = false;

    /**
     * Bind the key store and key prefix, write-deny those fields, and mark ready via init().
     */
    public function __construct(QueueKeyStoreInterface $store, string $prefix = 'meowbase:queue') {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->denyWrite = array_merge($this->denyWrite, ['store', 'prefix', 'ready']);
        $this->store = $store;
        $this->prefix = $prefix;
        $this->init();
    }

    /**
     * Mark the keyed transport ready. Does not create remote keys.
     */
    public function init(): bool {
        $this->ready = true;

        return true;
    }

    /**
     * Return true after init() has marked the transport ready.
     */
    public function detect(): bool {
        return $this->ready;
    }

    /**
     * Persist a sealed pending record and push the id onto the pending list.
     * Indexes correlationId when present. Throws on duplicate id. Returns the envelope id.
     */
    public function dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        if ($this->loadRecord($channel, $id) !== null) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = "Duplicate queue message id on channel {$channel}: {$id}";
            $this->throwException($this->lastError, self::ERR_DUPLICATE_ID);
        }

        $this->saveRecord($channel, $id, [
            'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
            'status' => 'pending',
        ]);
        $this->store->listPush($this->pendingKey($channel), $id);

        $correlationId = $envelope->stamps['correlationId'] ?? null;
        if (is_string($correlationId) && $correlationId !== '') {
            $this->store->set($this->corrKey($channel, $correlationId), $id);
        }

        return $id;
    }

    /**
     * Under the channel lock, shift the next pending id, mark it processing,
     * and decrypt the envelope. Polls until `$timeoutSec` when the queue is empty.
     * Returns null when nothing is claimed.
     */
    public function receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        $deadline = $timeoutSec !== null && $timeoutSec > 0 ? microtime(true) + $timeoutSec : null;

        do {
            $envelope = $this->store->withLock($this->lockKey($channel), function () use ($channel): ?QueueEnvelope {
                $id = $this->store->listShift($this->pendingKey($channel));
                if ($id === null) {
                    return null;
                }

                $record = $this->loadRecord($channel, $id);
                if ($record === null) {
                    return null;
                }

                $record['status'] = 'processing';
                $this->saveRecord($channel, $id, $record);

                return $this->recordToEnvelope($record, $channel);
            });

            if ($envelope !== null) {
                return $envelope;
            }

            if ($deadline === null || microtime(true) >= $deadline) {
                break;
            }

            usleep(10_000);
        } while (true);

        return null;
    }

    /**
     * Under the channel lock, claim a pending message by id or correlation index,
     * mark it processing, and decrypt. Polls until timeout. Returns null when unmatched.
     */
    public function receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        $deadline = $timeoutSec !== null && $timeoutSec > 0 ? microtime(true) + $timeoutSec : null;

        do {
            $envelope = $this->store->withLock($this->lockKey($channel), function () use ($channel, $id): ?QueueEnvelope {
                $matchId = $this->store->get($this->corrKey($channel, $id));
                if (is_string($matchId) && $matchId !== '') {
                    // corr index hit
                } else {
                    $matchId = $this->findPendingId($channel, $id);
                }

                if ($matchId === null) {
                    return null;
                }

                if (!$this->store->listRemove($this->pendingKey($channel), $matchId)) {
                    return null;
                }

                $record = $this->loadRecord($channel, $matchId);
                if ($record === null) {
                    return null;
                }

                $record['status'] = 'processing';
                $this->saveRecord($channel, $matchId, $record);

                return $this->recordToEnvelope($record, $channel);
            });

            if ($envelope !== null) {
                return $envelope;
            }

            if ($deadline === null || microtime(true) >= $deadline) {
                break;
            }

            usleep(10_000);
        } while (true);

        return null;
    }

    /**
     * Delete the message record and any correlation index after successful processing.
     */
    public function ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);
        $this->deleteMessage($channel, $id, $envelope);
    }

    /**
     * Re-seal and save the envelope. When requeue is true, push the id back onto
     * pending; otherwise mark failed and push onto the failed list.
     */
    public function nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);

        if ($requeue) {
            $this->saveRecord($channel, $id, [
                'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
                'status' => 'pending',
            ]);
            $this->store->listPush($this->pendingKey($channel), $id);
            return;
        }

        $this->saveRecord($channel, $id, [
            'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
            'status' => 'failed',
        ]);
        $this->store->listPush($this->failedKey($channel), $id);
    }

    /**
     * Stamp error and failedAt when needed, save a sealed failed record, and
     * push the id onto the failed list.
     */
    public function fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);

        if ($reason !== '') {
            $envelope = $envelope->withStamp('error', $reason);
        }
        if (!$envelope->hasStamp('failedAt')) {
            $envelope = $envelope->withStamp('failedAt', date('c'));
        }

        $this->saveRecord($channel, $id, [
            'envelope' => $this->sealEnvelopeArray($envelope->toArray()),
            'status' => 'failed',
        ]);
        $this->store->listPush($this->failedKey($channel), $id);
    }

    /**
     * Read-only depth snapshot (does not claim jobs).
     * Processing depth is N/A: claims leave the pending list without a separate processing list.
     *
     * @return array{
     *   reachable: bool,
     *   pending: int|null,
     *   processing: int|null,
     *   failed: int|null,
     *   note: string|null,
     *   recentFailed: list<array{id: string, type: string, error: string, failedAt: string}>
     * }
     */
    public function inspect(string $channel = self::CHANNEL_REQUEST, int $recentFailedLimit = 5): array {
        $channel = $this->assertChannel($channel);
        $pendingIds = $this->store->listGetAll($this->pendingKey($channel));
        $failedIds = $this->store->listGetAll($this->failedKey($channel));
        $recent = [];
        if ($recentFailedLimit > 0) {
            foreach (array_slice(array_reverse($failedIds), 0, $recentFailedLimit) as $id) {
                $record = $this->loadRecord($channel, $id);
                $payload = is_array($record['envelope'] ?? null) ? $record['envelope'] : [];
                $stamps = is_array($payload['stamps'] ?? null) ? $payload['stamps'] : [];
                $recent[] = [
                    'id' => isset($payload['id']) && is_string($payload['id']) ? $payload['id'] : (string)$id,
                    'type' => isset($payload['type']) && is_string($payload['type']) ? $payload['type'] : '',
                    'error' => isset($stamps['error']) && is_string($stamps['error']) ? $stamps['error'] : '',
                    'failedAt' => isset($stamps['failedAt']) && is_string($stamps['failedAt']) ? $stamps['failedAt'] : '',
                ];
            }
        }

        return [
            'reachable' => $this->detect(),
            'pending' => count($pendingIds),
            'processing' => null,
            'failed' => count($failedIds),
            'note' => 'processing count N/A for keyed transports',
            'recentFailed' => $recent,
        ];
    }

    /**
     * Build the store key for the channel's pending id list.
     */
    protected function pendingKey(string $channel): string {
        return "{$this->prefix}:{$channel}:pending";
    }

    /**
     * Build the store key for one message record on a channel.
     */
    protected function msgKey(string $channel, string $id): string {
        return "{$this->prefix}:{$channel}:msg:{$id}";
    }

    /**
     * Build the store key for the channel's failed id list.
     */
    protected function failedKey(string $channel): string {
        return "{$this->prefix}:{$channel}:failed";
    }

    /**
     * Build the store key that maps a correlation id to a message id.
     */
    protected function corrKey(string $channel, string $correlationId): string {
        return "{$this->prefix}:{$channel}:corr:{$correlationId}";
    }

    /**
     * Build the store key used to lock receive/claim on a channel.
     */
    protected function lockKey(string $channel): string {
        return "{$this->prefix}:{$channel}:lock";
    }

    /**
     * Load a message record from the store. Returns null when missing or malformed.
     *
     * @return array{envelope: array<string, mixed>, status: string}|null
     */
    protected function loadRecord(string $channel, string $id): ?array {
        $record = $this->store->get($this->msgKey($channel, $id));
        if (!is_array($record) || !isset($record['envelope'], $record['status'])) {
            return null;
        }

        return $record;
    }

    /**
     * Persist a message record (sealed envelope plus status) under the message key.
     *
     * @param array{envelope: array<string, mixed>, status: string} $record
     */
    protected function saveRecord(string $channel, string $id, array $record): void {
        $this->store->set($this->msgKey($channel, $id), $record);
    }

    /**
     * Decrypt a stored record and rebuild the envelope. On decrypt failure,
     * quarantines the message as failed and rethrows.
     *
     * @param array{envelope: array<string, mixed>, status: string} $record
     */
    protected function recordToEnvelope(array $record, string $channel = self::CHANNEL_REQUEST): ?QueueEnvelope {
        $payload = $record['envelope'] ?? null;
        if (!is_array($payload)) {
            return null;
        }

        $id = isset($payload['id']) && is_string($payload['id']) ? $payload['id'] : '';
        try {
            $payload = $this->openEnvelopeArray($payload);
        } catch (\Throwable $e) {
            if ($id !== '') {
                $this->quarantineDecryptFailure($channel, $id, $record, $e->getMessage());
            }
            throw $e;
        }

        return QueueEnvelope::createFromArray($payload);
    }

    /**
     * Mark a claimed message failed after decrypt error, move it off the pending
     * list onto the failed list, and drop its correlation index. Leaves payload
     * sealed so the failed record stays as stored.
     *
     * @param array{envelope: array<string, mixed>, status: string} $record
     */
    protected function quarantineDecryptFailure(string $channel, string $id, array $record, string $reason): void {
        $envelopeArr = $record['envelope'] ?? [];
        if (!is_array($envelopeArr)) {
            $envelopeArr = [];
        }
        $stamps = $envelopeArr['stamps'] ?? [];
        if (!is_array($stamps)) {
            $stamps = [];
        }
        if ($reason !== '') {
            $stamps['error'] = $reason;
        }
        if (!isset($stamps['failedAt'])) {
            $stamps['failedAt'] = date('c');
        }
        $envelopeArr['stamps'] = $stamps;

        $this->saveRecord($channel, $id, [
            'envelope' => $envelopeArr,
            'status' => 'failed',
        ]);
        $this->store->listRemove($this->pendingKey($channel), $id);
        $this->store->listPush($this->failedKey($channel), $id);

        $correlationId = $stamps['correlationId'] ?? null;
        if (is_string($correlationId) && $correlationId !== '') {
            $this->store->delete($this->corrKey($channel, $correlationId));
        }
    }

    /**
     * Delete the message record and, when present, the correlation-id index key.
     */
    protected function deleteMessage(string $channel, string $id, QueueEnvelope $envelope): void {
        $this->store->delete($this->msgKey($channel, $id));
        $correlationId = $envelope->stamps['correlationId'] ?? null;
        if (is_string($correlationId) && $correlationId !== '') {
            $this->store->delete($this->corrKey($channel, $correlationId));
        }
    }

    /**
     * Scan the pending list for a message whose cleartext id or correlationId
     * matches `$lookupId`. Does not decrypt. Returns null when unmatched.
     */
    protected function findPendingId(string $channel, string $lookupId): ?string {
        foreach ($this->store->listGetAll($this->pendingKey($channel)) as $pendingId) {
            $record = $this->loadRecord($channel, $pendingId);
            if ($record === null) {
                continue;
            }
            // Cleartext metadata only — do not decrypt/quarantine while scanning.
            $payload = $record['envelope'] ?? null;
            if (!is_array($payload)) {
                continue;
            }
            if (isset($payload['id']) && is_string($payload['id']) && $payload['id'] === $lookupId) {
                return $pendingId;
            }
            $stamps = $payload['stamps'] ?? null;
            if (is_array($stamps) && ($stamps['correlationId'] ?? null) === $lookupId) {
                return $pendingId;
            }
        }

        return null;
    }

    /**
     * Return the channel when it is request or response; otherwise throw.
     */
    protected function assertChannel(string $channel): string {
        if ($channel !== self::CHANNEL_REQUEST && $channel !== self::CHANNEL_RESPONSE) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = "Invalid queue channel: {$channel}";
            $this->throwException($this->lastError, self::ERR_INVALID_CHANNEL);
        }

        return $channel;
    }

    /**
     * Throw when no message record exists for the id on the channel.
     */
    protected function assertKnown(string $channel, string $id): void {
        if ($this->loadRecord($channel, $id) === null) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = "Unknown queue message id on channel {$channel}: {$id}";
            $this->throwException($this->lastError, self::ERR_UNKNOWN_ID);
        }
    }
}
