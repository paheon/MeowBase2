<?php
/**
 * RedisQueueTransport.php - Queue transport over Redis with notify
 *
 * AbstractKeyedQueueTransport + RedisQueueStore. Implements
 * QueueResponseNotifierInterface so ask()/waitForResponse can wait on pub/sub
 * or equivalent instead of only polling.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Cache\Adapter\RedisAdapter;

class RedisQueueTransport extends AbstractKeyedQueueTransport implements QueueResponseNotifierInterface {

    use ErrorCtrl;

    public const ERR_EXTENSION = 1;
    public const ERR_DSN = 2;

    protected string $dsn = '';

    /** @var array<string, mixed> */
    protected array $connectionOptions = [];

    /** @param array<string, mixed> $config */
    public function __construct(array $config) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        if (!extension_loaded('redis') && !extension_loaded('relay') && !class_exists(\Predis\Client::class)) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Redis queue driver requires ext-redis, ext-relay, or predis/predis';
            $this->throwException($this->lastError, self::ERR_EXTENSION);
        }

        $dsn = QueueDsn::buildRedisDsn($config);
        if ($dsn === null) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'Redis queue driver requires valid servers/dsn in driverList[redis]';
            $this->throwException($this->lastError, self::ERR_DSN);
        }

        $connectionOptions = $config['connectionOptions'] ?? [];
        if (!is_array($connectionOptions)) {
            $connectionOptions = [];
        }

        $this->dsn = $dsn;
        $this->connectionOptions = $connectionOptions;
        $client = RedisAdapter::createConnection($dsn, $connectionOptions);
        $prefix = (string)($config['prefix'] ?? 'meowbase:queue');
        parent::__construct(new RedisQueueStore($client), $prefix);
        $this->denyWrite = array_merge($this->denyWrite, ['dsn', 'connectionOptions']);
    }

    public function dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string {
        $id = parent::dispatch($envelope, $channel);
        if ($channel === self::CHANNEL_RESPONSE) {
            $lookupId = $envelope->stamps['replyTo'] ?? $envelope->id;
            if (!is_string($lookupId) || $lookupId === '') {
                $lookupId = $envelope->id;
            }
            $store = $this->store;
            if ($store instanceof RedisQueueStore) {
                try {
                    $store->publish($this->notifyChannel(), $lookupId);
                } catch (\Throwable) {
                    // wake-up is optional
                }
            }
        }

        return $id;
    }

    public function supportsNotify(): bool {
        return $this->store instanceof RedisQueueStore
            && $this->store->getClient() instanceof \Redis;
    }

    public function waitForNotify(array $ids, float $timeoutSec): ?string {
        if (!$this->supportsNotify() || $ids === []) {
            return null;
        }
        $client = RedisAdapter::createConnection($this->dsn, $this->connectionOptions);
        if (!$client instanceof \Redis) {
            return null;
        }
        $timeoutSec = max(0.05, $timeoutSec);
        $client->setOption(\Redis::OPT_READ_TIMEOUT, $timeoutSec);
        $got = null;
        try {
            $client->subscribe([$this->notifyChannel()], static function (\Redis $redis, string $channel, string $message) use ($ids, &$got): void {
                if (in_array($message, $ids, true)) {
                    $got = $message;
                    $redis->unsubscribe([$channel]);
                }
            });
        } catch (\RedisException) {
            return $got;
        } finally {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        return $got;
    }

    protected function notifyChannel(): string {
        return $this->prefix . ':response:notify';
    }
}
