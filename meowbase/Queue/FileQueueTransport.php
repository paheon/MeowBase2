<?php
/**
 * FileQueueTransport - Directory-based queue (pending / processing / failed)
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use RuntimeException;

class FileQueueTransport implements QueueTransportInterface {

    private string $pendingDir;
    private string $processingDir;
    private string $failedDir;

    public function __construct(string $rootPath) {
        $root = rtrim($rootPath, "/\\");
        if ($root === '') {
            throw new RuntimeException('File queue root path cannot be empty');
        }

        $this->pendingDir = $root . DIRECTORY_SEPARATOR . 'pending';
        $this->processingDir = $root . DIRECTORY_SEPARATOR . 'processing';
        $this->failedDir = $root . DIRECTORY_SEPARATOR . 'failed';

        foreach ([$this->pendingDir, $this->processingDir, $this->failedDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Cannot create queue directory: {$dir}");
            }
        }
    }

    public function dispatch(QueueEnvelope $envelope): string {
        $id = $envelope->getId();
        $path = $this->pendingDir . DIRECTORY_SEPARATOR . $id . '.json';
        $this->writeJson($path, $envelope);

        return $id;
    }

    public function receive(?float $timeoutSec = null): ?QueueEnvelope {
        $files = $this->listJsonFiles($this->pendingDir);
        if ($files === []) {
            if ($timeoutSec !== null && $timeoutSec > 0) {
                usleep((int)(min($timeoutSec, 0.05) * 1_000_000));
                $files = $this->listJsonFiles($this->pendingDir);
            }
            if ($files === []) {
                return null;
            }
        }

        sort($files);
        $src = $files[0];
        $id = basename($src, '.json');
        $dest = $this->processingDir . DIRECTORY_SEPARATOR . $id . '.json';

        if (!@rename($src, $dest)) {
            // Another consumer may have claimed it
            return null;
        }

        $envelope = QueueEnvelope::fromArray($this->readJson($dest));
        if ($envelope->getId() !== $id) {
            $envelope = new QueueEnvelope(
                $id,
                $envelope->getType(),
                $envelope->getService(),
                $envelope->getData(),
                $envelope->getStamps()
            );
        }

        return $envelope;
    }

    public function ack(QueueEnvelope $envelope): void {
        $path = $this->processingPath($envelope->getId());
        if (is_file($path) && !@unlink($path)) {
            throw new RuntimeException('Cannot ack (delete) queue file: ' . $path);
        }
    }

    public function nack(QueueEnvelope $envelope, bool $requeue = true): void {
        $id = $envelope->getId();
        $src = $this->processingPath($id);

        if ($requeue) {
            $dest = $this->pendingDir . DIRECTORY_SEPARATOR . $id . '.json';
            $this->writeJson($dest, $envelope);
            if (is_file($src)) {
                @unlink($src);
            }
            return;
        }

        $this->fail($envelope);
    }

    public function fail(QueueEnvelope $envelope, string $reason = ''): void {
        $id = $envelope->getId();
        if ($reason !== '') {
            $envelope = $envelope->withStamp('error', $reason);
        }
        if (!$envelope->hasStamp('failedAt')) {
            $envelope = $envelope->withStamp('failedAt', date('c'));
        }

        $dest = $this->failedDir . DIRECTORY_SEPARATOR . $id . '.json';
        $this->writeJson($dest, $envelope);

        $src = $this->processingPath($id);
        if (is_file($src)) {
            @unlink($src);
        }
    }

    public function getPendingDir(): string {
        return $this->pendingDir;
    }

    public function getFailedDir(): string {
        return $this->failedDir;
    }

    private function processingPath(string $id): string {
        return $this->processingDir . DIRECTORY_SEPARATOR . $id . '.json';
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
