<?php
/**
 * Queue configuration (merged into Config::$data['Queue']).
 *
 * driver: memory | file
 * Future drivers (redis, doctrine, …) can be added via QueueFactory.
 */

use Paheon\MeowBase2\Queue\QueueFactory;

return [
    'enable' => true,
    'driver' => QueueFactory::DRIVER_MEMORY,
    'defaultRetry' => 0,
    'workers' => 1,
    'idleSleep' => 1,
    'driverList' => [
        QueueFactory::DRIVER_MEMORY => [],
        QueueFactory::DRIVER_FILE => [
            'path' => MEOWBASE_DATA_PATH . '/queue',
        ],
        // Placeholder for future transports:
        // QueueFactory::DRIVER_REDIS => [ 'dsn' => 'redis://127.0.0.1:6379' ],
    ],
];
