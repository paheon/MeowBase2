<?php
/**
 * redis_wait_notify.php - Redis waitForNotify helper for tests
 *
 * CLI fixture: builds a Redis transport from JSON config argv and prints waitForNotify()
 * for a given envelope id.
 *
 * Usage:
 *   php tests/fixtures/redis_wait_notify.php <json-config> <envelope-id>
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Paheon\MeowBase2\Queue\QueueFactory;

$config = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
$id = $argv[2] ?? '';
$waiter = QueueFactory::createTransport([
    'driver' => QueueFactory::DRIVER_REDIS,
    'driverList' => [QueueFactory::DRIVER_REDIS => $config],
]);
echo $waiter->waitForNotify([$id], 3.0) ?? '';
