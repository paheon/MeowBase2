<?php
/**
 * 000-Cache.php - Cache configuration (merged into Config::$data['Cache'])
 *
 * Default CacheFactory settings: enable, lifeTime, adapter, siteID, and
 * adapterList for files, array, memcached, and redis. The files adapter stores
 * items under meowbase-data/cache/data. Array is per-request (optional LRU via
 * maxItems). Memcached/Redis DSNs follow Symfony Cache adapters. siteID is applied
 * as a tag so environments do not share entries. Missing extensions throw; there
 * is no silent fallback.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\Cache\Cache;

return [
    'enable' => true,
    'lifeTime' => Cache::DEF_LIFETIME,
    'adapter' => Cache::ADAPTER_MEMCACHED,
    'siteID' => 'meowbase2',
    'adapterList' => [
        Cache::ADAPTER_FILES => [
            'namespace' => 'meowbase2',
            'path' => MEOWBASE_DATA_PATH . '/cache/data',
        ],
        Cache::ADAPTER_ARRAY => [
            'defaultLifetime' => Cache::DEF_LIFETIME,
            'storeSerialized' => true,
            'maxLifetime' => Cache::DEF_MAX_LIFETIME,
            'maxItems' => 0,
        ],
        Cache::ADAPTER_MEMCACHED => [
            'namespace' => 'meowbase2',
            // Single server example DSN: memcached://127.0.0.1:11211?weight=50
            // SASL example: memcached://user:pass@127.0.0.1:11211
            // Socket example: memcached:///var/run/memcached.sock?weight=20
            // Multi-host combined DSN (set useCombinedDsn => true):
            // memcached:?host[127.0.0.1:11211]&host[127.0.0.1:11212]
            'useCombinedDsn' => false,
            'servers' => [
                [
                    'host' => '127.0.0.1',
                    'port' => 11211,
                    'user' => '',
                    'password' => '',
                    'weight' => null,
                    // Query string params only (no leading "?"), e.g. retry_timeout=10
                    'options' => '',
                ],
            ],
            // Passed to MemcachedAdapter::createConnection($dsn, $connectionOptions)
            'connectionOptions' => [
                // 'libketama_compatible' => true,
                // 'serializer' => 'php',
                // 'no_block' => true,
                // 'connect_timeout' => 1000,
                // 'retry_timeout' => 0,
            ],
        ],
        Cache::ADAPTER_REDIS => [
            'namespace' => 'meowbase2',
            // Single server example DSN: redis://127.0.0.1:6379/0?timeout=30
            // TLS example: rediss://user:pass@redis.example.com:6380/0
            // Socket example: redis://pass@/var/run/redis.sock
            // Multi-host / cluster example:
            // redis:?host[127.0.0.1:6379]&host[127.0.0.1:6380]&redis_cluster=1
            'servers' => [
                [
                    'host' => '127.0.0.1',
                    'port' => 6379,
                    'user' => '',
                    'password' => '',
                    'dbindex' => 0,
                    'tls' => false,
                    // Query string params only (no leading "?"), e.g. timeout=30
                    'options' => 'timeout=30',
                ],
            ],
            // Passed to RedisAdapter::createConnection($dsn, $connectionOptions)
            'connectionOptions' => [
                // 'class' => \Redis::class,
                // 'lazy' => true,
                // 'timeout' => 30,
                // 'read_timeout' => 0,
                // 'redis_cluster' => false,
                // 'redis_sentinel' => 'mymaster',
                // 'dbindex' => 0,
            ],
        ],
    ],
];
