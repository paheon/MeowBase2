<?php
/**
 * QueueKeyStoreInterface.php - Key-value + list + lock store for keyed transports
 *
 * get/set/delete, listPush/listShift/listRemove/listGetAll, and withLock().
 * Implemented by InMemoryQueueKeyStore, ApcuQueueStore, MemcachedQueueStore, and
 * RedisQueueStore.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

interface QueueKeyStoreInterface {

    /**
     * Fetch a stored value by key. Returns null when the key is missing.
     */
    public function get(string $key): mixed;

    /**
     * Store a value under the given key, replacing any previous value.
     */
    public function set(string $key, mixed $value): void;

    /**
     * Remove a key from the store.
     */
    public function delete(string $key): void;

    /** Append value to tail of list key (FIFO with listShift). */
    public function listPush(string $key, string $value): void;

    /** Remove and return head of list key, or null if empty/missing. */
    public function listShift(string $key): ?string;

    /** Remove first occurrence of value from list key. Returns true if removed. */
    public function listRemove(string $key, string $value): bool;

    /**
     * Return every string member of a list key, in stored order.
     *
     * @return list<string>
     */
    public function listGetAll(string $key): array;

    /**
     * Run callback while holding lockKey (best-effort per backend).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withLock(string $lockKey, callable $callback, int $ttlSec = 3): mixed;
}
