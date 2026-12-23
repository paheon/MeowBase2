<?php
/**
 * SocketQueueSnapshot.php - Persist/restore broker queue state
 *
 * JSON snapshot of pending envelopes for SocketQueueBroker. persistMode
 * shutdown writes on exit; mutation writes after each change. Used so a broker
 * restart does not drop in-flight jobs when configured.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use JsonException;
use ReflectionClass;
use RuntimeException;

class SocketQueueSnapshot {

    use ErrorCtrl;

    public const ERR_PERSIST_PATH = 1;
    public const ERR_READ = 2;
    public const ERR_INVALID_JSON = 3;
    public const ERR_ROOT = 4;
    public const ERR_VERSION = 5;
    public const ERR_CHANNELS = 6;
    public const ERR_ENCODE = 7;
    public const ERR_CREATE_DIR = 8;
    public const ERR_WRITE_TEMP = 9;
    public const ERR_RENAME = 10;
    public const ERR_PERSIST_MODE = 11;

    public const MODE_SHUTDOWN = 'shutdown';
    public const MODE_MUTATION = 'mutation';

    public const VERSION = 1;

    protected string $persistPath;

    protected string $persistMode;

    /**
     * Bind a snapshot file path and persist mode (`shutdown` or `mutation`).
     * Empty path or unknown mode throws.
     */
    public function __construct(string $persistPath, string $persistMode = self::MODE_SHUTDOWN) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->persistPath = trim($persistPath);
        if ($this->persistPath === '') {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Socket queue persistPath is required';
            $this->throwException($this->lastError, self::ERR_PERSIST_PATH);
        }
        $this->persistMode = self::normalizePersistMode($persistMode);
    }

    /**
     * Build a snapshot helper from socket driver config, using a default persist
     * path under MEOWBASE_DATA_PATH or the system temp directory.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self {
        $defaultPath = defined('MEOWBASE_DATA_PATH')
            ? MEOWBASE_DATA_PATH . '/spool/socket-queue-state.json'
            : sys_get_temp_dir() . '/meowbase-socket-queue-state.json';

        return new self(
            (string)($config['persistPath'] ?? $defaultPath),
            (string)($config['persistMode'] ?? self::MODE_SHUTDOWN),
        );
    }

    /**
     * Return the JSON snapshot file path.
     */
    public function getPersistPath(): string {
        return $this->persistPath;
    }

    /**
     * Return the normalized persist mode (`shutdown` or `mutation`).
     */
    public function getPersistMode(): string {
        return $this->persistMode;
    }

    /**
     * Return true when persistMode is mutation, so the broker writes after each change.
     */
    public function shouldPersistOnMutation(): bool {
        return $this->persistMode === self::MODE_MUTATION;
    }

    /**
     * Return true when the snapshot file is present on disk.
     */
    public function exists(): bool {
        return is_file($this->persistPath);
    }

    /**
     * Read the snapshot JSON and import it into the memory store, requeueing
     * processing jobs. No-op when the file is missing. Throws on read, JSON,
     * version, or structure errors.
     */
    public function loadInto(MemoryQueueTransport $store): void {
        if (!is_file($this->persistPath)) {
            return;
        }

        $json = file_get_contents($this->persistPath);
        if ($json === false) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot read socket queue snapshot: ' . $this->persistPath;
            $this->throwException($this->lastError, self::ERR_READ);
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Invalid socket queue snapshot JSON: ' . $e->getMessage();
            $this->throwException($this->lastError, self::ERR_INVALID_JSON, $e);
        }

        if (!is_array($payload)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Invalid socket queue snapshot: root must be an object';
            $this->throwException($this->lastError, self::ERR_ROOT);
        }

        $version = (int)($payload['version'] ?? 0);
        if ($version !== self::VERSION) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Unsupported socket queue snapshot version: ' . $version;
            $this->throwException($this->lastError, self::ERR_VERSION);
        }

        $channels = $payload['channels'] ?? null;
        if (!is_array($channels)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Invalid socket queue snapshot: channels must be an object';
            $this->throwException($this->lastError, self::ERR_CHANNELS);
        }

        $store->importState(['channels' => $channels], true);
    }

    /**
     * Export store state and write it atomically via a temp file and rename.
     * Creates the parent directory when needed. Throws on encode or I/O failure.
     */
    public function saveFrom(MemoryQueueTransport $store): void {
        $payload = [
            'version' => self::VERSION,
            'savedAt' => date('c'),
            'channels' => $store->exportState()['channels'],
        ];

        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        } catch (JsonException $e) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot encode socket queue snapshot: ' . $e->getMessage();
            $this->throwException($this->lastError, self::ERR_ENCODE, $e);
        }

        $dir = dirname($this->persistPath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot create socket queue snapshot directory: ' . $dir;
            $this->throwException($this->lastError, self::ERR_CREATE_DIR);
        }

        $tmpPath = $this->persistPath . '.tmp';
        if (file_put_contents($tmpPath, $json) === false) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot write socket queue snapshot temp file: ' . $tmpPath;
            $this->throwException($this->lastError, self::ERR_WRITE_TEMP);
        }

        if (!@rename($tmpPath, $this->persistPath)) {
            @unlink($tmpPath);
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Cannot rename socket queue snapshot into place: ' . $this->persistPath;
            $this->throwException($this->lastError, self::ERR_RENAME);
        }
    }

    /**
     * Lowercase and validate persistMode. Returns `shutdown` or `mutation`;
     * any other value throws InvalidArgumentException.
     */
    public static function normalizePersistMode(string $mode): string {
        $mode = strtolower(trim($mode));
        if ($mode === self::MODE_SHUTDOWN || $mode === self::MODE_MUTATION) {
            return $mode;
        }

        $helper = self::newErrorController();
        $helper->exceptionClass = InvalidArgumentException::class;
        $helper->lastError = 'Socket queue persistMode must be shutdown or mutation, got: ' . $mode;
        $helper->throwException($helper->lastError, self::ERR_PERSIST_MODE);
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
