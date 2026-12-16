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

    public function __construct() {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
    }

    public function get(string $key): mixed {
        $success = false;
        $value = apcu_fetch($key, $success);

        return $success ? $value : null;
    }

    public function set(string $key, mixed $value): void {
        if (!apcu_store($key, $value)) {
            $this->lastError = 'APCu store failed for key: ' . $key;
            $this->throwException($this->lastError, self::ERR_STORE_FAILED);
        }
    }

    public function delete(string $key): void {
        apcu_delete($key);
    }

    public function listPush(string $key, string $value): void {
        $this->withListLock($key, function () use ($key, $value): void {
            $list = $this->listGetAll($key);
            $list[] = $value;
            $this->set($key, $list);
        });
    }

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

    public function listGetAll(string $key): array {
        $list = $this->get($key);
        if (!is_array($list)) {
            return [];
        }

        return array_values(array_filter($list, static fn (mixed $v): bool => is_string($v)));
    }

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

    /** @param callable(): void $callback */
    private function withListLock(string $key, callable $callback): void {
        $this->withLock($key . ':listlock', static function () use ($callback): void {
            $callback();
        });
    }
}
