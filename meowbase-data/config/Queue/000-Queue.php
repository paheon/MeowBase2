<?php
/**
 * Queue configuration (merged into Config::$data['Queue']).
 *
 * driver: memory | file | shm | memcached | redis | socket
 *
 * - memory: in-process arrays (tests / same-process only)
 * - file: filesystem spool (cross-process; FileQueue CLI)
 * - shm: APCu shared memory (same machine; requires ext-apcu; CLI workers need apc.enable_cli=1)
 * - memcached: requires ext-memcached; DSN shape matches Symfony MemcachedAdapter
 * - redis: requires ext-redis or predis/predis; DSN shape matches Symfony RedisAdapter
 * - socket: TCP/Unix broker; optional JSON snapshot via persistMode/persistPath
 *
 * Queue driverList is independent from Cache config. Use a distinct prefix / Redis dbindex from Cache.
 * Missing extension or invalid DSN throws InvalidArgumentException (no silent fallback to file/memory).
 */

use Paheon\MeowBase2\Queue\QueueFactory;

return [
    'enable' => true,
    'driver' => QueueFactory::DRIVER_MEMORY,
    'defaultRetry' => 0,
    'workerMin' => 1,
    'workerMax' => 10,
    // Backward-compatible alias (maps to workerMin).
    'workers' => 1,
    'idleSleep' => 1,
    'driverList' => [
        QueueFactory::DRIVER_MEMORY => [],
        QueueFactory::DRIVER_FILE => [
            'path' => MEOWBASE_DATA_PATH . '/spool/queue',
            'apiKey' => '',
        ],
        QueueFactory::DRIVER_SHM => [
            'prefix' => 'meowbase:queue',
            'apiKey' => '',
        ],
        QueueFactory::DRIVER_MEMCACHED => [
            'prefix' => 'meowbase:queue',
            'apiKey' => '',
            'useCombinedDsn' => false,
            'servers' => [
                [
                    'host' => '127.0.0.1',
                    'port' => 11211,
                    'user' => '',
                    'password' => '',
                    'weight' => null,
                    'options' => '',
                ],
            ],
            'connectionOptions' => [],
        ],
        QueueFactory::DRIVER_REDIS => [
            'prefix' => 'meowbase:queue',
            'apiKey' => '',
            'servers' => [
                [
                    'host' => '127.0.0.1',
                    'port' => 6379,
                    'user' => '',
                    'password' => '',
                    'dbindex' => 1,
                    'tls' => false,
                    'options' => 'timeout=30',
                ],
            ],
            'connectionOptions' => [],
        ],
        QueueFactory::DRIVER_SOCKET => [
            'listen' => 'tcp://127.0.0.1:9630',
            'apiKey' => '',
            'timeoutSec' => 5.0,
            'persistMode' => 'shutdown', // shutdown | mutation
            'persistPath' => MEOWBASE_DATA_PATH . '/spool/socket-queue-state.json',
        ],
    ],
];
