<?php
/**
 * 000-Queue.php - Queue configuration (merged into Config::$data['Queue'])
 *
 * QueueFactory defaults: enable, driver, defaultRetry, workerMin/workerMax
 * (and legacy workers alias), idleSleep, handler (type => class/service),
 * and per-driver driverList.
 * Drivers: memory (in-process tests), file (filesystem spool), shm (APCu; CLI
 * needs apc.enable_cli=1), memcached, redis, socket (TCP/Unix broker with optional
 * JSON snapshot persistMode/persistPath). Queue prefixes/db indexes must stay
 * distinct from Cache. Optional apiKey seals envelope data with AES-256-GCM.
 * Missing extension or invalid DSN throws InvalidArgumentException - no silent
 * fallback to file/memory.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\Mail\MailSendHandler;
use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\Queue\QueueFactory;

return [
    'enable' => true,
    'driver' => QueueFactory::DRIVER_SOCKET,
    'handler' => [
        Mailer::QUEUE_TYPE_SEND => MailSendHandler::class,
    ],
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
