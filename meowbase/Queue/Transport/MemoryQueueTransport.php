<?php
/**
 * MemoryQueueTransport.php - In-process array transport
 *
 * Request and response channels in PHP arrays. For tests and same-process
 * demos only - not visible to other PHP processes. Optional apiKey still seals
 * payloads in memory for crypto tests.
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

class MemoryQueueTransport implements QueueTransportInterface {

    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_DUPLICATE_ID = 1;
    public const ERR_INVALID_CHANNEL = 2;
    public const ERR_UNKNOWN_ID = 3;
    public const ERR_SNAPSHOT_CHANNELS = 4;
    public const ERR_SNAPSHOT_ENVELOPE = 5;
    public const ERR_FAILED_ENVELOPE = 6;

    /** @var array<string, array<string, array{envelope: QueueEnvelope, status: string}>> */
    protected array $messages = [];

    /** @var array<string, list<string>> */
    protected array $pending = [];

    /** @var array<string, list<QueueEnvelope>> */
    protected array $failed = [];

    protected bool $ready = false;

    /**
     * Enable exceptions, write-deny queue state, and initialize empty request
     * and response channels in this process.
     */
    public function __construct() {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->denyWrite = array_merge($this->denyWrite, ['messages', 'pending', 'failed', 'ready']);
        $this->init();
    }

    /**
     * Ensure request and response channel arrays exist and mark the transport ready.
     */
    public function init(): bool {
        foreach ([self::CHANNEL_REQUEST, self::CHANNEL_RESPONSE] as $channel) {
            $this->messages[$channel] ??= [];
            $this->pending[$channel] ??= [];
            $this->failed[$channel] ??= [];
        }
        $this->ready = true;

        return true;
    }

    /**
     * Return true after init() has prepared the in-memory channels.
     */
    public function detect(): bool {
        return $this->ready;
    }

    /**
     * Store the envelope as pending on the channel. Throws on duplicate id.
     * Returns the envelope id.
     */
    public function dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        if (isset($this->messages[$channel][$id])) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = "Duplicate queue message id on channel {$channel}: {$id}";
            $this->throwException($this->lastError, self::ERR_DUPLICATE_ID);
        }
        $this->messages[$channel][$id] = ['envelope' => $envelope, 'status' => 'pending'];
        $this->pending[$channel][] = $id;

        return $id;
    }

    /**
     * Claim the next pending envelope (FIFO) and mark it processing. Timeout is
     * ignored. Returns null when the channel is empty.
     */
    public function receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        if ($this->pending[$channel] === []) {
            return null;
        }

        $id = array_shift($this->pending[$channel]);
        $this->messages[$channel][$id]['status'] = 'processing';

        return $this->messages[$channel][$id]['envelope'];
    }

    /**
     * Claim a pending envelope whose id or correlationId stamp matches `$id`.
     * Timeout is ignored. Returns null when no match is pending.
     */
    public function receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        $matchId = $this->findPendingId($channel, $id);
        if ($matchId === null) {
            return null;
        }

        $this->pending[$channel] = array_values(array_filter(
            $this->pending[$channel],
            static fn (string $pendingId): bool => $pendingId !== $matchId
        ));
        $this->messages[$channel][$matchId]['status'] = 'processing';

        return $this->messages[$channel][$matchId]['envelope'];
    }

    /**
     * Remove a known message from the channel after successful processing.
     */
    public function ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);
        unset($this->messages[$channel][$id]);
    }

    /**
     * Replace the stored envelope. When requeue is true, put the id back on the
     * pending list; otherwise mark failed and append to the failed list.
     */
    public function nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $this->assertKnown($channel, $id);

        $this->messages[$channel][$id]['envelope'] = $envelope;

        if ($requeue) {
            $this->messages[$channel][$id]['status'] = 'pending';
            $this->pending[$channel][] = $id;
            return;
        }

        $this->messages[$channel][$id]['status'] = 'failed';
        $this->failed[$channel][] = $envelope;
    }

    /**
     * Stamp error and failedAt when needed, mark the message failed, and append
     * it to the failed list. Throws when the id is unknown.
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

        $this->messages[$channel][$id]['envelope'] = $envelope;
        $this->messages[$channel][$id]['status'] = 'failed';
        $this->failed[$channel][] = $envelope;
    }

    /**
     * Return the channel when it is request or response; otherwise throw.
     */
    private function assertChannel(string $channel): string {
        if ($channel !== self::CHANNEL_REQUEST && $channel !== self::CHANNEL_RESPONSE) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = "Invalid queue channel: {$channel}";
            $this->throwException($this->lastError, self::ERR_INVALID_CHANNEL);
        }

        return $channel;
    }

    /**
     * Throw when the message id is not stored on the channel.
     */
    private function assertKnown(string $channel, string $id): void {
        if (!isset($this->messages[$channel][$id])) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = "Unknown queue message id on channel {$channel}: {$id}";
            $this->throwException($this->lastError, self::ERR_UNKNOWN_ID);
        }
    }

    /**
     * Find a pending message id whose envelope id or correlationId stamp equals
     * `$lookupId`. Returns null when none match.
     */
    private function findPendingId(string $channel, string $lookupId): ?string {
        foreach ($this->pending[$channel] as $pendingId) {
            $envelope = $this->messages[$channel][$pendingId]['envelope'];
            if ($envelope->id === $lookupId) {
                return $pendingId;
            }
            if (($envelope->stamps['correlationId'] ?? null) === $lookupId) {
                return $pendingId;
            }
        }

        return null;
    }

    /**
     * Read-only depth snapshot for the current process only.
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
        $pending = count($this->pending[$channel] ?? []);
        $processing = 0;
        foreach ($this->messages[$channel] ?? [] as $entry) {
            if (($entry['status'] ?? '') === 'processing') {
                $processing++;
            }
        }
        $failedList = $this->failed[$channel] ?? [];
        $recent = [];
        if ($recentFailedLimit > 0) {
            foreach (array_slice(array_reverse($failedList), 0, $recentFailedLimit) as $envelope) {
                $recent[] = [
                    'id' => $envelope->id,
                    'type' => $envelope->type,
                    'error' => (string)($envelope->stamps['error'] ?? ''),
                    'failedAt' => (string)($envelope->stamps['failedAt'] ?? ''),
                ];
            }
        }

        return [
            'reachable' => $this->detect(),
            'pending' => $pending,
            'processing' => $processing,
            'failed' => count($failedList),
            'note' => 'memory transport is in-process only',
            'recentFailed' => $recent,
        ];
    }

    /**
     * Serialize both channels' pending ids, message records, and failed envelopes
     * for snapshot persist. Does not mutate queue state.
     *
     * @return array{channels: array<string, array{pending: list<string>, messages: array<string, array{status: string, envelope: array<string, mixed>}>, failed: list<array<string, mixed>>}>}
     */
    public function exportState(): array {
        $channels = [];
        foreach ([self::CHANNEL_REQUEST, self::CHANNEL_RESPONSE] as $channel) {
            $messages = [];
            foreach ($this->messages[$channel] ?? [] as $id => $entry) {
                $messages[$id] = [
                    'status' => $entry['status'],
                    'envelope' => $entry['envelope']->toArray(),
                ];
            }
            $failed = [];
            foreach ($this->failed[$channel] ?? [] as $envelope) {
                $failed[] = $envelope->toArray();
            }
            $channels[$channel] = [
                'pending' => array_values($this->pending[$channel] ?? []),
                'messages' => $messages,
                'failed' => $failed,
            ];
        }

        return ['channels' => $channels];
    }

    /**
     * Replace in-memory queue state from a snapshot. When `$requeueProcessing`
     * is true, processing messages become pending and are added to the pending
     * list if missing. Throws on invalid snapshot envelopes.
     *
     * @param array{channels?: array<string, array{pending?: list<string>, messages?: array<string, array{status?: string, envelope?: array<string, mixed>}>, failed?: list<array<string, mixed>>}>} $state
     */
    public function importState(array $state, bool $requeueProcessing = false): void {
        $this->init();
        $this->messages = [];
        $this->pending = [];
        $this->failed = [];

        $channels = $state['channels'] ?? [];
        if (!is_array($channels)) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Invalid memory queue snapshot: channels must be an array';
            $this->throwException($this->lastError, self::ERR_SNAPSHOT_CHANNELS);
        }

        foreach ([self::CHANNEL_REQUEST, self::CHANNEL_RESPONSE] as $channel) {
            $channelState = $channels[$channel] ?? [];
            if (!is_array($channelState)) {
                $channelState = [];
            }

            $this->messages[$channel] = [];
            $this->pending[$channel] = [];
            $this->failed[$channel] = [];

            $rawMessages = $channelState['messages'] ?? [];
            if (!is_array($rawMessages)) {
                $rawMessages = [];
            }

            foreach ($rawMessages as $id => $entry) {
                if (!is_string($id) || !is_array($entry)) {
                    continue;
                }
                $envelopeData = $entry['envelope'] ?? null;
                if (!is_array($envelopeData)) {
                    continue;
                }
                $envelope = QueueEnvelope::createFromArray($envelopeData);
                if ($envelope === null) {
                    $this->exceptionClass = InvalidArgumentException::class;
                    $this->lastError = "Invalid envelope in snapshot for channel {$channel}, id {$id}";
                    $this->throwException($this->lastError, self::ERR_SNAPSHOT_ENVELOPE);
                }
                $status = (string)($entry['status'] ?? 'pending');
                if ($requeueProcessing && $status === 'processing') {
                    $status = 'pending';
                }
                $this->messages[$channel][$id] = [
                    'envelope' => $envelope,
                    'status' => $status,
                ];
            }

            $pending = $channelState['pending'] ?? [];
            if (!is_array($pending)) {
                $pending = [];
            }
            $channelMessages = $this->messages[$channel];
            $this->pending[$channel] = array_values(array_filter(
                $pending,
                static fn (mixed $id): bool => is_string($id) && isset($channelMessages[$id])
            ));

            if ($requeueProcessing) {
                foreach ($this->messages[$channel] as $id => $entry) {
                    if ($entry['status'] !== 'pending') {
                        continue;
                    }
                    if (!in_array($id, $this->pending[$channel], true)) {
                        $this->pending[$channel][] = $id;
                    }
                }
            }

            $rawFailed = $channelState['failed'] ?? [];
            if (!is_array($rawFailed)) {
                $rawFailed = [];
            }
            foreach ($rawFailed as $envelopeData) {
                if (!is_array($envelopeData)) {
                    continue;
                }
                $envelope = QueueEnvelope::createFromArray($envelopeData);
                if ($envelope === null) {
                    $this->exceptionClass = InvalidArgumentException::class;
                    $this->lastError = "Invalid failed envelope in snapshot for channel {$channel}";
                    $this->throwException($this->lastError, self::ERR_FAILED_ENVELOPE);
                }
                $this->failed[$channel][] = $envelope;
            }
        }
    }
}
