<?php
/**
 * index.php - MeowBase2 web front controller
 *
 * Browser entry point for a MeowBase2 application. It loads Composer autoload,
 * constructs the PHP-DI Container, resolves MeowBase, assigns Cache, registers
 * RouteHandlers on Router, and calls webRun() so routing returns a controller
 * recipe, MeowBase instantiates the Controller with routeInfo, the named action
 * executes, and response->send() delivers output (events: onBefore/After Routing,
 * Controller, Response). CLI scripts should not use this file.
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
use Paheon\MeowBase2\Router\Middleware;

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

$leaf = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => Controller::class,
            'method' => 'run',
            'routeInfo' => [$this->routeInfo],
        ];
    }
};

$meow->router->register(new ExactRouteHandler($meow, '/', $leaf, 'GET'));
$meow->router->register(new ExactRouteHandler($meow, '/login', $leaf, 'GET'));
$meow->router->register(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$meow->router->register(new PrefixRouteHandler($meow, '/api', $leaf, '*'));

// Optional security chain (CORS, rate limit, body, and auth when $users is passed).
// It stays off until the application calls it. See docs/user-guide/en/Router.md.
// $meow->router->buildSecurityChain();

// Run MeowBase //
$meow->webRun();
echo "index.php: MeowBase created\n";
echo "<br><br>\n";
echo $meow->profiler->report();
