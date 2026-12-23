<?php
/**
 * ApcuQueueStore.php - APCu implementation of QueueKeyStoreInterface
 *
 * Shared-memory lists and locks for AbstractKeyedQueueTransport. CLI workers
 * require apc.enable_cli=1. Same machine only.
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

class ApcuQueueStore implements QueueKeyStoreInterface {

    use ErrorCtrl;

    public const ERR_STORE_FAILED = 1;
    public const ERR_LOCK_TIMEOUT = 2;

    /**
     * Enable exceptions for APCu store and lock failures.
     */
    public function __construct() {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
    }

    /**
     * Fetch a key from APCu. Returns null when the key is missing.
     */
    public function get(string $key): mixed {
        $success = false;
        $value = apcu_fetch($key, $success);

        return $success ? $value : null;
    }

    /**
     * Store a value in APCu. Throws when apcu_store fails.
     */
    public function set(string $key, mixed $value): void {
        if (!apcu_store($key, $value)) {
            $this->lastError = 'APCu store failed for key: ' . $key;
            $this->throwException($this->lastError, self::ERR_STORE_FAILED);
        }
    }

    /**
     * Delete a key from APCu.
     */
    public function delete(string $key): void {
        apcu_delete($key);
    }

    /**
     * Append a string to the tail of an APCu list key under a per-list lock.
     */
    public function listPush(string $key, string $value): void {
        $this->withListLock($key, function () use ($key, $value): void {
            $list = $this->listGetAll($key);
            $list[] = $value;
            $this->set($key, $list);
        });
    }

    /**
     * Remove and return the head of an APCu list under a per-list lock.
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
     * Remove the first occurrence of a value from an APCu list under a per-list lock.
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
     * Return all string members of an APCu list, or an empty list when missing.
     */
    public function listGetAll(string $key): array {
        $list = $this->get($key);
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter($list, static fn (mixed $v): bool => is_string($v)));
    }

    /**
     * Acquire an APCu add-lock with a random token, run the callback, then
     * delete the lock only if the token still matches. Throws on lock timeout.
     */
    public function withLock(string $lockKey, callable $callback, int $ttlSec = 3): mixed {
        $token = bin2hex(random_bytes(8));
        $deadline = microtime(true) + max(1, $ttlSec);
        $acquired = false;

        while (microtime(true) < $deadline) {
            if (apcu_add($lockKey, $token, max(1, $ttlSec))) {
                $acquired = true;
                break;
            }
            usleep(1000);
        }

        if (!$acquired) {
            $this->lastError = 'APCu lock timeout: ' . $lockKey;
            $this->throwException($this->lastError, self::ERR_LOCK_TIMEOUT);
        }

        try {
            return $callback();
        } finally {
            $current = $this->get($lockKey);
            if ($current === $token) {
                $this->delete($lockKey);
            }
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
}
