<?php
/**
 * run_socket_broker.php - Launch a SocketQueueBroker for tests
 *
 * CLI fixture: php run_socket_broker.php <listen> starts SocketQueueBroker::run() so
 * SocketQueueTransportTest can connect.
 *
 * Usage:
 *   php tests/fixtures/run_socket_broker.php <listen>
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Paheon\MeowBase2\Queue\Transport\SocketQueueBroker;

$listen = $argv[1] ?? '';
if ($listen === '') {
    fwrite(STDERR, "Usage: php run_socket_broker.php <listen>\n");
    exit(1);
}

(new SocketQueueBroker($listen))->run();
