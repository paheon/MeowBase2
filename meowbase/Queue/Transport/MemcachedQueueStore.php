<?php
/**
 * MemcachedQueueStore.php - Memcached implementation of QueueKeyStoreInterface
 *
 * ext-memcached backed get/set/list/lock used by MemcachedQueueTransport.
 * DSN/servers come from Queue driverList, independent of Cache config.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use JsonException;
use Memcached;
use RuntimeException;

class MemcachedQueueStore implements QueueKeyStoreInterface {

    use ErrorCtrl;

    public const ERR_SET_FAILED = 1;
    public const ERR_LOCK_TIMEOUT = 2;
    public const ERR_JSON_ENCODE = 3;

    private Memcached $client;

    /**
     * Wrap a Memcached client and enable exceptions on store failures.
     */
    public function __construct(Memcached $client) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->client = $client;
    }

    /**
     * Fetch a key. Returns null when missing. JSON object/array strings are decoded.
     */
    public function get(string $key): mixed {
        $value = $this->client->get($key);
        if ($this->client->getResultCode() === Memcached::RES_NOTFOUND) {
            return null;
        }
        if (!is_string($value)) {
            return $value;
        }

        return $this->decodeStoredValue($value);
    }

    /**
     * Store a value, JSON-encoding arrays. Throws when Memcached set fails.
     */
    public function set(string $key, mixed $value): void {
        $stored = $this->encodeStoredValue($value);
        if (!$this->client->set($key, $stored)) {
            $this->lastError = 'Memcached set failed for key: ' . $key;
            $this->throwException($this->lastError, self::ERR_SET_FAILED);
        }
    }

    /**
     * Delete a key from Memcached. Missing keys are ignored by the client.
     */
    public function delete(string $key): void {
        $this->client->delete($key);
    }

    /**
     * Append a string to the tail of a list key under a per-list lock.
     */
    public function listPush(string $key, string $value): void {
        $this->withListLock($key, function () use ($key, $value): void {
            $list = $this->listGetAll($key);
            $list[] = $value;
            $this->set($key, $list);
        });
    }

    /**
     * Remove and return the head of a list key under a per-list lock.
     * Returns null when the list is empty or missing.
     */
    public function listShift(string $key): ?string {
        $shifted = null;
        $this->withListLock($key, function () use ($key, &$shifted): void {
            $list = $this->listGetAll($key);
            if ($list === []) {
                $shifted = null;

                return;
            }
            $shifted = array_shift($list);
            if ($list === []) {
                $this->delete($key);
            } else {
                $this->set($key, $list);
            }
        });

        return is_string($shifted) ? $shifted : null;
    }

    /**
     * Remove the first occurrence of a value from a list key under a per-list lock.
     * Returns true when the value was present.
     */
    public function listRemove(string $key, string $value): bool {
        $removed = false;
        $this->withListLock($key, function () use ($key, $value, &$removed): void {
            $list = $this->listGetAll($key);
            $idx = array_search($value, $list, true);
            if ($idx === false) {
                $removed = false;

                return;
            }
            unset($list[$idx]);
            $list = array_values($list);
            $removed = true;
            if ($list === []) {
                $this->delete($key);
            } else {
                $this->set($key, $list);
            }
        });

        return $removed;
    }

    /**
     * Return all string members of a list key, or an empty list when missing.
     */
    public function listGetAll(string $key): array {
        $list = $this->get($key);
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter($list, static fn (mixed $v): bool => is_string($v)));
    }

    /**
     * Acquire a Memcached add-lock, run the callback, then delete the lock.
     * Retries until ttlSec (minimum 1). Throws on lock timeout.
     */
    public function withLock(string $lockKey, callable $callback, int $ttlSec = 3): mixed {
        $deadline = microtime(true) + max(1, $ttlSec);
        $acquired = false;

        while (microtime(true) < $deadline) {
            if ($this->client->add($lockKey, '1', max(1, $ttlSec))) {
                $acquired = true;
                break;
            }
            usleep(1000);
        }

        if (!$acquired) {
            $this->lastError = 'Memcached lock timeout: ' . $lockKey;
            $this->throwException($this->lastError, self::ERR_LOCK_TIMEOUT);
        }

        try {
            return $callback();
        } finally {
            $this->client->delete($lockKey);
        }
    }

    /**
     * Run a list mutation while holding `{key}:listlock`.
     *
     * @param callable(): void $callback
     */
    private function withListLock(string $key, callable $callback): void {
        $this->withLock($key . ':listlock', static function () use ($callback): void {
            $callback();
        });
    }

    /**
     * JSON-encode arrays for Memcached storage; other values are cast to string.
     * Throws when JSON encoding fails.
     */
    private function encodeStoredValue(mixed $value): string {
        if (is_array($value)) {
            try {
                return json_encode($value, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $this->lastError = 'Memcached JSON encode failed: ' . $e->getMessage();
                $this->throwException($this->lastError, self::ERR_JSON_ENCODE, $e);
            }
        }

        return (string)$value;
    }

    /**
     * Decode JSON object/array strings back to arrays. Non-JSON strings are returned as-is.
     */
    private function decodeStoredValue(string $value): mixed {
        if ($value === '' || ($value[0] !== '{' && $value[0] !== '[')) {
            return $value;
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $value;
        }

        return is_array($decoded) ? $decoded : $value;
    }
}
