<?php
/**
 * FileRateLimitStore.php - Shared rate-limit counter on disk
 *
 * One JSON file per key, locked while it is updated. A fixed window starts
 * at the first hit and resets after $window seconds. The directory comes
 * from Config Router.ratelimit.filePath when the constructor omits it.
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

class FileRateLimitStore implements RateLimitStoreInterface {

    use ErrorCtrl;

    public const ERR_DIRECTORY = 1;
    public const ERR_OPEN = 2;
    public const ERR_LOCK = 3;

    private string $directory;

    /** @var null|callable(): int */
    private mixed $now;

    /**
     * Chooses the counter directory from the argument, Router.ratelimit.filePath, MEOWBASE_DATA_PATH/tmp/rate-limit, or the system temp dir.
     * Optional $now replaces time() for tests. Enables RuntimeException on failure.
     *
     * @param MeowBase $meow Framework hub used to read rate-limit config.
     * @param string|null $directory Directory for per-key JSON counters.
     * @param callable|null $now Clock returning a Unix timestamp.
     */
    public function __construct(MeowBase $meow, ?string $directory = null, ?callable $now = null) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        if ($directory === null || $directory === '') {
            $config = $meow->config->data['Router']['ratelimit'] ?? [];
            $configured = is_array($config) ? ($config['filePath'] ?? '') : '';
            if (is_string($configured) && $configured !== '') {
                $directory = $configured;
            } else {
                $directory = defined('MEOWBASE_DATA_PATH')
                    ? MEOWBASE_DATA_PATH . '/tmp/rate-limit'
                    : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-rate-limit';
            }
        }
        $this->directory = $directory;
        $this->now = $now;
    }

    /**
     * Increments the on-disk counter for $key under an exclusive flock and returns the new count.
     * Creates the directory and a SHA-256-named JSON file as needed. Resets the window when start is older than $window seconds.
     * Throws RuntimeException when the directory, file, or lock cannot be obtained.
     *
     * @param string $key Bucket identity.
     * @param int $window Window length in seconds.
     * @return int Hits in the current window, including this one.
     */
    public function hit(string $key, int $window): int {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
            $this->fail('Rate limit directory cannot be created.', self::ERR_DIRECTORY);
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        $handle = fopen($path, 'c+');
        if ($handle === false) {
            $this->fail('Rate limit counter cannot be opened.', self::ERR_OPEN);
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                $this->fail('Rate limit counter cannot be locked.', self::ERR_LOCK);
            }
            $raw = stream_get_contents($handle);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $now = $this->now === null ? time() : (int) ($this->now)();
            if (!is_array($decoded) || ($now - (int) ($decoded['start'] ?? 0)) >= $window) {
                $decoded = ['start' => $now, 'count' => 0];
            }
            $decoded['count'] = (int) $decoded['count'] + 1;
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string) json_encode($decoded));
            fflush($handle);
            flock($handle, LOCK_UN);
            return (int) $decoded['count'];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Records lastError, throws through ErrorCtrl, then throws RuntimeException. Never returns.
     *
     * @param string $message Error text.
     * @param int $code One of the ERR_* constants.
     */
    private function fail(string $message, int $code): never {
        $this->lastError = $message;
        $this->throwException($message, $code);
        throw new RuntimeException($message, $code);
    }
}
