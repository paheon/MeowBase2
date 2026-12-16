<?php
/**
 * MemoryRateLimitStore.php - APCu rate-limit counter
 *
 * Counts live in APCu shared memory so workers on the same machine share one
 * window. A fixed window starts at the first hit and resets after $window
 * seconds. CLI needs apc.enable_cli=1. Prefix and lock TTL come from
 * Config Router.ratelimit.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Middleware\RateLimit
 */
namespace Paheon\MeowBase2\Router\Middleware\RateLimit;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use RuntimeException;

class MemoryRateLimitStore implements RateLimitStoreInterface {

    use ErrorCtrl;

    public const ERR_UNAVAILABLE = 1;
    public const ERR_LOCK = 2;
    public const ERR_STORE = 3;

    private string $prefix;

    private int $lockTtl;

    /** @var null|callable(): int */
    private mixed $now;

    public function __construct(MeowBase $meow, ?callable $now = null) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        $config = $meow->config->data['Router']['ratelimit'] ?? [];
        if (!is_array($config)) {
            $config = [];
        }
        $prefix = $config['apcuPrefix'] ?? 'meowbase2:ratelimit:';
        $this->prefix = is_string($prefix) && $prefix !== '' ? $prefix : 'meowbase2:ratelimit:';
        $ttl = (int) ($config['apcuLockTtl'] ?? 3);
        $this->lockTtl = $ttl >= 1 ? $ttl : 3;
        $this->now = $now;
        if (!self::available()) {
            $this->fail('APCu extension with apc.enabled is required for MemoryRateLimitStore.', self::ERR_UNAVAILABLE);
        }
    }

    public static function available(): bool {
        if (!extension_loaded('apcu') || !ini_get('apc.enabled') || !function_exists('apcu_fetch')) {
            return false;
        }
        if (PHP_SAPI === 'cli' && !ini_get('apc.enable_cli')) {
            return false;
        }
        return true;
    }

    public function hit(string $key, int $window): int {
        $storageKey = $this->prefix . hash('sha256', $key);
        $lockKey = $storageKey . ':lock';
        $token = bin2hex(random_bytes(8));
        $ttl = max(1, $this->lockTtl);
        $deadline = microtime(true) + $ttl;
        $acquired = false;
        while (microtime(true) < $deadline) {
            if (apcu_add($lockKey, $token, $ttl)) {
                $acquired = true;
                break;
            }
            usleep(1000);
        }
        if (!$acquired) {
            $this->fail('APCu rate limit lock timed out.', self::ERR_LOCK);
        }
        try {
            $found = false;
            $bucket = apcu_fetch($storageKey, $found);
            $now = $this->now === null ? time() : (int) ($this->now)();
            if (!$found || !is_array($bucket) || ($now - (int) ($bucket['start'] ?? 0)) >= $window) {
                $bucket = ['start' => $now, 'count' => 0];
            }
            $bucket['count'] = (int) $bucket['count'] + 1;
            $remaining = $window - ($now - (int) $bucket['start']);
            if (!apcu_store($storageKey, $bucket, max(1, $remaining))) {
                $this->fail('APCu rate limit counter could not be stored.', self::ERR_STORE);
            }
            return (int) $bucket['count'];
        } finally {
            $locked = false;
            $current = apcu_fetch($lockKey, $locked);
            if ($locked && $current === $token) {
                apcu_delete($lockKey);
            }
        }
    }

    private function fail(string $message, int $code): never {
        $this->lastError = $message;
        $this->throwException($message, $code);
        throw new RuntimeException($message, $code);
    }
}
