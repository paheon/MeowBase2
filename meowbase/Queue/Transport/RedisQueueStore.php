<?php
/**
 * RedisQueueStore.php - Redis implementation of QueueKeyStoreInterface
 *
 * ext-redis or Predis lists/locks for RedisQueueTransport. Use a distinct
 * prefix/dbindex from Cache.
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
use Predis\ClientInterface as PredisClientInterface;
use Relay\Cluster as RelayCluster;
use Relay\Relay;
use RuntimeException;

class RedisQueueStore implements QueueKeyStoreInterface {

    use ErrorCtrl;

    public const ERR_SET_FAILED = 1;
    public const ERR_LOCK_TIMEOUT = 2;
    public const ERR_JSON_ENCODE = 3;

    private \Redis|\RedisArray|\RedisCluster|Relay|RelayCluster|PredisClientInterface $client;

    public function __construct(\Redis|\RedisArray|\RedisCluster|Relay|RelayCluster|PredisClientInterface $client) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $this->client = $client;
    }

    public function getClient(): \Redis|\RedisArray|\RedisCluster|Relay|RelayCluster|PredisClientInterface {
        return $this->client;
    }

    public function publish(string $channel, string $message): void {
        $this->client->publish($channel, $message);
    }

    public function get(string $key): mixed {
        $value = $this->client->get($key);
        if ($value === false || $value === null) {
            return null;
        }
        if (!is_string($value)) {
            return $value;
        }

        return $this->decodeStoredValue($value);
    }

    public function set(string $key, mixed $value): void {
        $stored = $this->encodeStoredValue($value);
        if ($this->client->set($key, $stored) === false) {
            $this->lastError = 'Redis set failed for key: ' . $key;
            $this->throwException($this->lastError, self::ERR_SET_FAILED);
        }
    }

    public function delete(string $key): void {
        $this->client->del($key);
    }

    public function listPush(string $key, string $value): void {
        $this->client->rPush($key, $value);
    }

    public function listShift(string $key): ?string {
        $value = $this->client->lPop($key);
        if ($value === false || $value === null) {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    public function listRemove(string $key, string $value): bool {
        $removed = $this->client->lRem($key, $value, 1);

        return is_int($removed) ? $removed > 0 : (bool)$removed;
    }

    public function listGetAll(string $key): array {
        $values = $this->client->lRange($key, 0, -1);
        if (!is_array($values)) {
            return [];
        }

        return array_values(array_filter($values, static fn (mixed $v): bool => is_string($v)));
    }

    public function withLock(string $lockKey, callable $callback, int $ttlSec = 3): mixed {
        $token = bin2hex(random_bytes(8));
        $deadline = microtime(true) + max(1, $ttlSec);
        $acquired = false;

        while (microtime(true) < $deadline) {
            if ($this->acquireLock($lockKey, $token, max(1, $ttlSec))) {
                $acquired = true;
                break;
            }
            usleep(1000);
        }

        if (!$acquired) {
            $this->lastError = 'Redis lock timeout: ' . $lockKey;
            $this->throwException($this->lastError, self::ERR_LOCK_TIMEOUT);
        }

        try {
            return $callback();
        } finally {
            $current = $this->client->get($lockKey);
            if ($current === $token) {
                $this->client->del($lockKey);
            }
        }
    }

    private function acquireLock(string $lockKey, string $token, int $ttlSec): bool {
        $result = $this->client->set($lockKey, $token, ['NX', 'EX' => $ttlSec]);

        return $result === true || $result === 'OK';
    }

    private function encodeStoredValue(mixed $value): string {
        if (is_array($value)) {
            try {
                return json_encode($value, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $this->lastError = 'Redis JSON encode failed: ' . $e->getMessage();
                $this->throwException($this->lastError, self::ERR_JSON_ENCODE, $e);
            }
        }

        return (string)$value;
    }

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
