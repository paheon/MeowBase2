<?php
/**
 * index.php - MeowBase2 web front controller
 *
 * Browser entry point for the sample application. It loads Composer autoload,
 * constructs MeowBase, registers the sample HTML, notes, login, and JSON routes,
 * turns on the security chain, and calls webRun(). CLI scripts should not use
 * this file.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\App\Controller\ApiController;
use Paheon\MeowBase2\App\Controller\HomeController;
use Paheon\MeowBase2\App\Controller\LoginController;
use Paheon\MeowBase2\App\Controller\NoteController;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;

require_once __DIR__ . '/vendor/autoload.php';

$container = new Container();
$meow = $container->get(MeowBase::class);

CacheFactory::registerContainerBindings($container);
$meow->cache = $container->get(Cache::class);

/**
 * Builds a leaf hop that returns one controller class and action.
 *
 * @param MeowBase $meow Framework hub.
 * @param class-string $controller Controller class name.
 * @param string $method Action method name.
 * @return Middleware Leaf hop for a route handler.
 */
$leaf = static function (MeowBase $meow, string $controller, string $method) {
    return new class($meow, $controller, $method) extends Middleware {
        public function __construct(
            MeowBase $meow,
            private string $controller,
            private string $method
        ) {
            parent::__construct($meow);
        }

        public function handle(string $relUrl = ''): int|array {
            $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
            return [
                'controller' => $this->controller,
                'method' => $this->method,
                'routeInfo' => [$this->routeInfo],
            ];
        }
    };
};

$meow->router->buildSecurityChain();

$meow->router->register(new ExactRouteHandler($meow, '/', $leaf($meow, HomeController::class, 'index'), 'GET'));
$meow->router->register(new ExactRouteHandler($meow, '/login', $leaf($meow, LoginController::class, 'show'), 'GET'));
$meow->router->register(new ExactRouteHandler($meow, '/login', $leaf($meow, LoginController::class, 'submit'), 'POST'));
$meow->router->register(new ExactRouteHandler($meow, '/notes', $leaf($meow, NoteController::class, 'index'), 'GET'));
$meow->router->register(new ExactRouteHandler($meow, '/notes', $leaf($meow, NoteController::class, 'add'), 'POST'));
$meow->router->register(new ExactRouteHandler($meow, '/api/health', $leaf($meow, ApiController::class, 'health'), 'GET'));
$meow->router->register(new ExactRouteHandler($meow, '/api/echo', $leaf($meow, ApiController::class, 'echoBody'), 'POST'));
$meow->router->register(new ExactRouteHandler($meow, '/api/notes', $leaf($meow, NoteController::class, 'apiList'), 'GET'));
$meow->router->register(new ExactRouteHandler($meow, '/api/notes', $leaf($meow, NoteController::class, 'apiAdd'), 'POST'));

$meow->webRun();
