<?php
/**
 * response-cli-send.php - CLI check that Response::send() works without a Request
 *
 * Used by ResponseTest. Exits 0 when send() succeeds and MeowBase has no Request.
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$container = new Container();
$meow = new MeowBase($container, $container->get(Config::class), [], false);
$response = new Response($meow);
$response->content = 'cli-safe';
$response->statusCodeMessage = 'OK';

if ($response->send() && $meow->request === null) {
    exit(0);
}
exit(1);
