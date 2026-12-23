<?php
/**
 * api.php - Sample JSON API front controller
 *
 * Serves GET /api/health and POST /api/echo. Start it with:
 *   php -S 127.0.0.1:8083 example/api.php
 * Then call:
 *   php example/api-client.php http://127.0.0.1:8083
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\App\Controller\ApiController;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$container = new Container();
$meow = $container->get(MeowBase::class);

$leaf = static function (MeowBase $meow, string $method) {
    return new class($meow, $method) extends Middleware {
        public function __construct(MeowBase $meow, private string $method) {
            parent::__construct($meow);
        }

        public function handle(string $relUrl = ''): int|array {
            $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
            return [
                'controller' => ApiController::class,
                'method' => $this->method,
                'routeInfo' => [$this->routeInfo],
            ];
        }
    };
};

$meow->router->cacheEnable = false;
$meow->router->buildSecurityChain();
$meow->router->register(new ExactRouteHandler($meow, '/api/health', $leaf($meow, 'health'), 'GET'));
$meow->router->register(new ExactRouteHandler($meow, '/api/echo', $leaf($meow, 'echoBody'), 'POST'));
$meow->webRun();
