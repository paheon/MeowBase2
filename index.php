<?php
/**
* index.php - MeowBase2 Framework Web Entry Point
* 
* The web entry point to run the MeowBase2 Framework application.
* 
* @author Vincent Leung <meow@paheon.com>
* @version 1.0.0
* @license MIT
*/
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;

$prgStartTime = microtime(true);

/*
// Skip full bootstrap for browser incidental requests (e.g. favicon via front controller)
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$routeQuery = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q'], '/') : '';
if ($requestPath === '/favicon.ico' || $routeQuery === 'favicon.ico') {
    http_response_code(404);
    exit;
}
*/

// Autoloader //
require_once(__DIR__.'/vendor/autoload.php');
echo "index.php: Create MeowBase container<br>\n";
$container = new Container();
echo "index.php: Container created<br>\n";
$meowbase = $container->get(MeowBase::class);
echo "get cache object<br>\n";
$meowbase->profiler->record("CacheFactory start registration", "CacheFactory");
CacheFactory::registerContainerBindings($container);
$meowbase->profiler->record("CacheFactory end registration", "CacheFactory");
$cache = $container->get(Cache::class);
$meowbase->profiler->record("CacheFactory get cache object", "CacheFactory");
//$cachedDB = CachedDBFactory::createFromConfig($container->get(Config::class));

echo "index.php: MeowBase created\n";
//var_dump($meowbase->config->data);
echo "<br><br>\n";
echo $meowbase->profiler->report();

