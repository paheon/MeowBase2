<?php
/**
 * FileQueueTransport.php - Filesystem spool transport
 *
 * Stores envelopes as files under meow-data/spool/queue (configurable path).
 * Cross-process and OS-agnostic. Optional apiKey seals data. Pair with
 * bin/queue.php --type=file or ProcessPool workers.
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

class FileQueueTransport implements QueueTransportInterface {

    use PropertyCtrl;
    use ErrorCtrl;
    use QueueTransportApiKey;

    public const ERR_EMPTY_ROOT = 1;
    public const ERR_CREATE_DIR = 2;
    public const ERR_ACK = 3;
    public const ERR_INVALID_CHANNEL = 4;
    public const ERR_ENCODE_JSON = 5;
    public const ERR_WRITE = 6;
    public const ERR_FINALIZE = 7;
    public const ERR_INVALID_ENVELOPE = 8;
    public const ERR_READ = 9;
    public const ERR_INVALID_JSON = 10;

    protected string $rootPath;

    public function __construct(string $rootPath) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->denyWrite = array_merge($this->denyWrite, ['rootPath']);

        $root = rtrim($rootPath, "/\\");
        if ($root === '') {
            $this->lastError = 'File queue root path cannot be empty';
            $this->throwException($this->lastError, self::ERR_EMPTY_ROOT);
        }

        $this->rootPath = $root;
    }

    public function init(): bool {
        foreach ([self::CHANNEL_REQUEST, self::CHANNEL_RESPONSE] as $channel) {
            foreach (['pending', 'processing', 'failed'] as $state) {
                $dir = $this->dir($state, $channel);
                if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                    $this->exceptionClass = RuntimeException::class;
                    $this->lastError = "Cannot create queue directory: {$dir}";
                    $this->throwException($this->lastError, self::ERR_CREATE_DIR);
                }
            }
        }

        return $this->detect();
    }

    public function detect(): bool {
        foreach ([self::CHANNEL_REQUEST, self::CHANNEL_RESPONSE] as $channel) {
            foreach (['pending', 'processing', 'failed'] as $state) {
                if (!is_dir($this->dir($state, $channel))) {
                    return false;
                }
            }
        }

        return true;
    }

    public function dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $path = $this->dir('pending', $channel) . DIRECTORY_SEPARATOR . $id . '.json';
        $this->writeJson($path, $envelope);

        return $id;
    }

    public function receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        $pendingDir = $this->dir('pending', $channel);
        $files = $this->listJsonFiles($pendingDir);
        if ($files === []) {
            if ($timeoutSec !== null && $timeoutSec > 0) {
                usleep((int)(min($timeoutSec, 0.05) * 1_000_000));
                $files = $this->listJsonFiles($pendingDir);
            }
            if ($files === []) {
                return null;
            }
        }

        sort($files);
        $src = $files[0];
        $id = basename($src, '.json');
        $dest = $this->dir('processing', $channel) . DIRECTORY_SEPARATOR . $id . '.json';

        if (!@rename($src, $dest)) {
            return null;
        }

        $envelope = $this->loadEnvelopeFromPath($dest, $channel);
        if ($envelope->id !== $id) {
            $envelope = new QueueEnvelope(
                $id,
                $envelope->type,
                $envelope->service,
                $envelope->data,
                $envelope->stamps
            );
        }

        return $envelope;
    }

    public function receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope {
        $channel = $this->assertChannel($channel);
        $pendingDir = $this->dir('pending', $channel);
        $files = $this->listJsonFiles($pendingDir);
        if ($files === [] && $timeoutSec !== null && $timeoutSec > 0) {
            usleep((int)(min($timeoutSec, 0.05) * 1_000_000));
            $files = $this->listJsonFiles($pendingDir);
        }

        foreach ($files as $src) {
            $basenameId = basename($src, '.json');
            $cached = null;
            if ($basenameId !== $id) {
                // Match on cleartext metadata only — do not decrypt while scanning.
                $cached = $this->readJson($src);
                if (!$this->envelopeArrayMatchesId($cached, $id)) {
                    continue;
                }
            }

            $claimId = $basenameId;
            $dest = $this->dir('processing', $channel) . DIRECTORY_SEPARATOR . $claimId . '.json';
            if (!@rename($src, $dest)) {
                return null;
            }

            // Decrypt once after claim (reuse scan payload when already read).
            if ($cached !== null) {
                return $this->envelopeFromArrayPayload($cached, $dest, $channel);
            }

            return $this->loadEnvelopeFromPath($dest, $channel);
        }

        return null;
    }

    public function ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $path = $this->processingPath($envelope->id, $channel);
        if (is_file($path) && !@unlink($path)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot ack (delete) queue file: ' . $path;
            $this->throwException($this->lastError, self::ERR_ACK);
        }
    }

    public function nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        $src = $this->processingPath($id, $channel);

        if ($requeue) {
            $dest = $this->dir('pending', $channel) . DIRECTORY_SEPARATOR . $id . '.json';
            $this->writeJson($dest, $envelope);
            if (is_file($src)) {
                @unlink($src);
            }
            return;
        }

        $this->fail($envelope, '', $channel);
    }

    public function fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $id = $envelope->id;
        if ($reason !== '') {
            $envelope = $envelope->withStamp('error', $reason);
        }
        if (!$envelope->hasStamp('failedAt')) {
            $envelope = $envelope->withStamp('failedAt', date('c'));
        }

        $dest = $this->dir('failed', $channel) . DIRECTORY_SEPARATOR . $id . '.json';
        $this->writeJson($dest, $envelope);

        $src = $this->processingPath($id, $channel);
        if (is_file($src)) {
            @unlink($src);
        }
    }

    public function getRootPath(): string {
        return $this->rootPath;
    }

    /**
     * Read-only depth snapshot (does not claim jobs).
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
        $reachable = $this->detect();
        $pending = $this->countJsonFiles($this->dir('pending', $channel));
        $processing = $this->countJsonFiles($this->dir('processing', $channel));
        $failed = $this->countJsonFiles($this->dir('failed', $channel));

        return [
            'reachable' => $reachable,
            'pending' => $pending,
            'processing' => $processing,
            'failed' => $failed,
            'note' => $reachable ? null : 'Spool directories missing; run a worker/init first',
            'recentFailed' => $this->recentFailedSummaries($channel, $recentFailedLimit),
        ];
    }

    /** @deprecated Use channel-aware dir helpers; kept for older demos during migration */
    public function __get(string $prop): mixed {
        if ($prop === 'pendingDir') {
            return $this->dir('pending', self::CHANNEL_REQUEST);
        }
        if ($prop === 'processingDir') {
            return $this->dir('processing', self::CHANNEL_REQUEST);
        }
        if ($prop === 'failedDir') {
            return $this->dir('failed', self::CHANNEL_REQUEST);
        }

        return $this->_getProperty($prop);
    }

    private function dir(string $state, string $channel): string {
        return $this->rootPath . DIRECTORY_SEPARATOR . $state . '-' . $channel;
    }

    private function countJsonFiles(string $dir): int {
        if (!is_dir($dir)) {
            return 0;
        }

        return count($this->listJsonFiles($dir));
    }

    /**
     * @return list<array{id: string, type: string, error: string, failedAt: string}>
     */
    private function recentFailedSummaries(string $channel, int $limit): array {
        if ($limit < 1) {
            return [];
        }
        $dir = $this->dir('failed', $channel);
        if (!is_dir($dir)) {
            return [];
        }
        $files = $this->listJsonFiles($dir);
        usort($files, static fn(string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));
        $out = [];
        foreach (array_slice($files, 0, $limit) as $path) {
            try {
                $arr = $this->readJson($path);
                $id = isset($arr['id']) && is_string($arr['id']) ? $arr['id'] : basename($path, '.json');
                $type = isset($arr['type']) && is_string($arr['type']) ? $arr['type'] : '';
                $stamps = is_array($arr['stamps'] ?? null) ? $arr['stamps'] : [];
                $out[] = [
                    'id' => $id,
                    'type' => $type,
                    'error' => isset($stamps['error']) && is_string($stamps['error']) ? $stamps['error'] : '',
                    'failedAt' => isset($stamps['failedAt']) && is_string($stamps['failedAt']) ? $stamps['failedAt'] : '',
                ];
            } catch (\Throwable) {
                $out[] = [
                    'id' => basename($path, '.json'),
                    'type' => '',
                    'error' => 'unreadable failed envelope',
                    'failedAt' => '',
                ];
            }
        }

        return $out;
    }

    private function processingPath(string $id, string $channel): string {
        return $this->dir('processing', $channel) . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private function assertChannel(string $channel): string {
        if ($channel !== self::CHANNEL_REQUEST && $channel !== self::CHANNEL_RESPONSE) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = "Invalid queue channel: {$channel}";
            $this->throwException($this->lastError, self::ERR_INVALID_CHANNEL);
        }

        return $channel;
    }

    /**
     * @return list<string>
     */
    private function listJsonFiles(string $dir): array {
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [];

        return array_values(array_filter($files, 'is_file'));
    }

    private function writeJson(string $path, QueueEnvelope $envelope): void {
        $payload = $this->sealEnvelopeArray($envelope->toArray());
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot encode queue envelope JSON';
            $this->throwException($this->lastError, self::ERR_ENCODE_JSON);
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot write queue file: ' . $tmp;
            $this->throwException($this->lastError, self::ERR_WRITE);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot finalize queue file: ' . $path;
            $this->throwException($this->lastError, self::ERR_FINALIZE);
        }
    }

    private function loadEnvelopeFromPath(string $path, string $channel): QueueEnvelope {
        return $this->envelopeFromArrayPayload($this->readJson($path), $path, $channel);
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function envelopeFromArrayPayload(array $arr, string $path, string $channel): QueueEnvelope {
        try {
            $arr = $this->openEnvelopeArray($arr);
        } catch (\Throwable $e) {
            $id = basename($path, '.json');
            $failed = $this->dir('failed', $channel) . DIRECTORY_SEPARATOR . $id . '.json';
            @rename($path, $failed);
            throw $e;
        }
        $envelope = QueueEnvelope::createFromArray($arr);
        if ($envelope === null) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Invalid queue envelope at ' . $path;
            $this->throwException($this->lastError, self::ERR_INVALID_ENVELOPE);
        }
        return $envelope;
    }

    /**
     * Cleartext id / correlationId match (no decrypt).
     *
     * @param array<string, mixed> $arr
     */
    private function envelopeArrayMatchesId(array $arr, string $id): bool {
        if (isset($arr['id']) && is_string($arr['id']) && $arr['id'] === $id) {
            return true;
        }
        $stamps = $arr['stamps'] ?? null;
        if (!is_array($stamps)) {
            return false;
        }

        return ($stamps['correlationId'] ?? null) === $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array {
        $raw = file_get_contents($path);
        if ($raw === false) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot read queue file: ' . $path;
            $this->throwException($this->lastError, self::ERR_READ);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Invalid queue JSON: ' . $path;
            $this->throwException($this->lastError, self::ERR_INVALID_JSON);
        }

        return $data;
    }
}
