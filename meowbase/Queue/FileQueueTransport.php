<?php
/**
 * FileQueueTransport - Directory-based queue (pending / processing / failed per channel)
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
use RuntimeException;

class FileQueueTransport implements QueueTransportInterface {

    use PropertyCtrl;

    protected string $rootPath;

    public function __construct(string $rootPath) {
        $this->denyWrite = array_merge($this->denyWrite, ['rootPath']);

        $root = rtrim($rootPath, "/\\");
        if ($root === '') {
            throw new RuntimeException('File queue root path cannot be empty');
        }

        $this->rootPath = $root;
    }

    public function init(): bool {
        foreach ([self::CHANNEL_REQUEST, self::CHANNEL_RESPONSE] as $channel) {
            foreach (['pending', 'processing', 'failed'] as $state) {
                $dir = $this->dir($state, $channel);
                if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new RuntimeException("Cannot create queue directory: {$dir}");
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

        $envelope = QueueEnvelope::fromArray($this->readJson($dest));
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
            $envelope = QueueEnvelope::fromArray($this->readJson($src));
            $corr = $envelope->stamps['correlationId'] ?? null;
            if ($basenameId !== $id && $envelope->id !== $id && $corr !== $id) {
                continue;
            }

            $claimId = $basenameId;
            $dest = $this->dir('processing', $channel) . DIRECTORY_SEPARATOR . $claimId . '.json';
            if (!@rename($src, $dest)) {
                return null;
            }

            return QueueEnvelope::fromArray($this->readJson($dest));
        }

        return null;
    }

    public function ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void {
        $channel = $this->assertChannel($channel);
        $path = $this->processingPath($envelope->id, $channel);
        if (is_file($path) && !@unlink($path)) {
            throw new RuntimeException('Cannot ack (delete) queue file: ' . $path);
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

    private function processingPath(string $id, string $channel): string {
        return $this->dir('processing', $channel) . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private function assertChannel(string $channel): string {
        if ($channel !== self::CHANNEL_REQUEST && $channel !== self::CHANNEL_RESPONSE) {
            throw new InvalidArgumentException("Invalid queue channel: {$channel}");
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
        $json = $envelope->toJson(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Cannot write queue file: ' . $tmp);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot finalize queue file: ' . $path);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Cannot read queue file: ' . $path);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid queue JSON: ' . $path);
        }

        return $data;
    }
}
