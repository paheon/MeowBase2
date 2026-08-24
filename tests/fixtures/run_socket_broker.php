<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Paheon\MeowBase2\Queue\Transport\SocketQueueBroker;

$listen = $argv[1] ?? '';
if ($listen === '') {
    fwrite(STDERR, "Usage: php run_socket_broker.php <listen>\n");
    exit(1);
}

(new SocketQueueBroker($listen))->run();
