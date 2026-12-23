<?php
/**
 * web-page.php - Sample simple HTML page
 *
 * One GET route renders a short HTML page. Start it with:
 *   php -S 127.0.0.1:8081 example/web-page.php
 * Then open http://127.0.0.1:8081/
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$container = new Container();
$meow = $container->get(MeowBase::class);

/**
 * Renders one HTML page for the simple web-page example.
 */
final class ExamplePageController extends Controller {

    /**
     * Writes a short HTML body onto the response.
     *
     * @return Response HTML response. webRun() sends it.
     */
    public function index(): Response {
        $response = $this->response();
        $response->content = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>MeowBase2 page</title></head><body><main><h1>Hello from a MeowBase2 page</h1><p>This example registers one GET route and returns HTML.</p></main></body></html>';
        return $response;
    }
}

$leaf = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => ExamplePageController::class,
            'method' => 'index',
            'routeInfo' => [$this->routeInfo],
        ];
    }
};

$meow->router->cacheEnable = false;
$meow->router->register(new ExactRouteHandler($meow, '/', $leaf, 'GET'));
$meow->webRun();
