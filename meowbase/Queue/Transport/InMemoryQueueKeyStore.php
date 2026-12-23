<?php
/**
 * InMemoryQueueKeyStore.php - Array-backed QueueKeyStoreInterface
 *
 * Used by tests and as a reference implementation of list/lock semantics
 * without APCu, Memcached, or Redis.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use RuntimeException;

class InMemoryQueueKeyStore implements QueueKeyStoreInterface {

    use ErrorCtrl;

    public const ERR_LOCK_HELD = 1;

    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<string, true> */
    private array $locks = [];

    /**
     * Enable exceptions for lock conflicts.
     */
    public function __construct() {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
    }

    /**
     * Return the stored value for a key, or null when missing.
     */
    public function get(string $key): mixed {
        return $this->data[$key] ?? null;
    }

    /**
     * Store a value in the in-process array under the given key.
     */
    public function set(string $key, mixed $value): void {
        $this->data[$key] = $value;
    }

    /**
     * Remove a key from the in-process store.
     */
    public function delete(string $key): void {
        unset($this->data[$key]);
    }

    /**
     * Append a string to the tail of an in-memory list key.
     */
    public function listPush(string $key, string $value): void {
        $list = $this->data[$key] ?? [];
        if (!is_array($list)) {
            $list = [];
        }
        $list[] = $value;
        $this->data[$key] = $list;
    }

    /**
     * Remove and return the head of an in-memory list. Returns null when empty.
     */
    public function listShift(string $key): ?string {
        $list = $this->data[$key] ?? [];
        if (!is_array($list) || $list === []) {
            return null;
        }
        $value = array_shift($list);
        if ($list === []) {
            unset($this->data[$key]);
        } else {
            $this->data[$key] = $list;
        }

        return is_string($value) ? $value : null;
    }

    /**
     * Remove the first occurrence of a value from an in-memory list.
     * Returns true when the value was present.
     */
    public function listRemove(string $key, string $value): bool {
        $list = $this->data[$key] ?? [];
        if (!is_array($list)) {
            return false;
        }
        $idx = array_search($value, $list, true);
        if ($idx === false) {
            return false;
        }
        unset($list[$idx]);
        $list = array_values($list);
        if ($list === []) {
            unset($this->data[$key]);
        } else {
            $this->data[$key] = $list;
        }

        return true;
    }

    /**
     * Return all string members of an in-memory list, or an empty list when missing.
     */
    public function listGetAll(string $key): array {
        $list = $this->data[$key] ?? [];
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter($list, static fn (mixed $v): bool => is_string($v)));
    }

    /**
     * Run the callback while holding an in-process lock. Throws immediately if
     * the lock is already held. TTL is unused in this single-process store.
     */
    public function withLock(string $lockKey, callable $callback, int $ttlSec = 3): mixed {
        if (isset($this->locks[$lockKey])) {
            $this->lastError = 'Lock already held: ' . $lockKey;
            $this->throwException($this->lastError, self::ERR_LOCK_HELD);
        }
        $this->locks[$lockKey] = true;
        try {
            return $callback();
        } finally {
            unset($this->locks[$lockKey]);
        }
    }
}
