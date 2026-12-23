<?php
/**
 * MemcachedQueueTransport.php - Queue transport over Memcached
 *
 * AbstractKeyedQueueTransport + MemcachedQueueStore for cross-process jobs
 * when a Memcached cluster is available.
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
use RuntimeException;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;

class MemcachedQueueTransport extends AbstractKeyedQueueTransport {

    use ErrorCtrl;

    public const ERR_EXTENSION = 1;
    public const ERR_DSN = 2;

    /**
     * Require ext-memcached, build a DSN from driver config, and construct the
     * keyed transport with a MemcachedQueueStore. Throws when the extension or DSN is missing.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(array $config) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        if (!extension_loaded('memcached')) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Memcached extension (ext-memcached) is required for memcached queue driver';
            $this->throwException($this->lastError, self::ERR_EXTENSION);
        }

        $dsn = QueueDsn::buildMemcachedDsn($config);
        if ($dsn === null) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Memcached queue driver requires valid servers/dsn in driverList[memcached]';
            $this->throwException($this->lastError, self::ERR_DSN);
        }

        $connectionOptions = $config['connectionOptions'] ?? [];
        if (!is_array($connectionOptions)) {
            $connectionOptions = [];
        }

        $client = MemcachedAdapter::createConnection($dsn, $connectionOptions);
        $prefix = (string)($config['prefix'] ?? 'meowbase:queue');
        parent::__construct(new MemcachedQueueStore($client), $prefix);
    }
}
