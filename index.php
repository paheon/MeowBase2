<?php
/**
 * index.php - MeowBase2 web front controller
 *
 * Browser entry point for a MeowBase2 application. It loads Composer autoload,
 * constructs the PHP-DI Container, resolves MeowBase, assigns Cache, creates
 * RouteHandlers via the container, registers them on Router, and calls run()
 * so routing resolves a Controller, controller->run() executes, and
 * response->send() delivers output (events: onBefore/After Routing, Controller,
 * Response). CLI scripts should not use this file.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;

$prgStartTime = microtime(true);

// Autoloader //
require_once(__DIR__.'/vendor/autoload.php');


// Create container //
$container = new Container();
$meow = $container->get(MeowBase::class);

// Register CacheFactory and get cache object //
$meow->profiler->record("CacheFactory start registration", "CacheFactory");
CacheFactory::registerContainerBindings($container);
$meow->cache = $container->get(Cache::class);
$meow->profiler->record("CacheFactory get cache object", "CacheFactory");
//$cachedDB = CachedDBFactory::createFromConfig($container->get(Config::class));

// Create all RouteHandlers via the container (MeowBase is autowired) and register them //
$routeHandlers = [
    $container->make(ExactRouteHandler::class, [
        'hookPath' => '/',
        'dispatch' => Controller::class,
        'methods' => 'GET',
    ]),
    $container->make(ExactRouteHandler::class, [
        'hookPath' => '/login',
        'dispatch' => Controller::class,
        'methods' => 'GET',
    ]),
    $container->make(PatternRouteHandler::class, [
        'hookPath' => '/users/{id:\d+}',
        'dispatch' => Controller::class,
        'methods' => 'GET',
    ]),
    $container->make(PrefixRouteHandler::class, [
        'hookPath' => '/api',
        'dispatch' => Controller::class,
        'methods' => '*',
    ]),
];
foreach ($routeHandlers as $handler) {
    $meow->router->registerRouteHandler($handler);
}

// Run MeowBase //
$meow->run();
echo "index.php: MeowBase created\n";
//var_dump($meowbase->config->data);
echo "<br><br>\n";
echo $meow->profiler->report();
