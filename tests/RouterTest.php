<?php
/**
 * RouterTest.php - PHPUnit tests for Router
 *
 * Covers first-match handlers, cache hit/miss, and RouteException fallbacks.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\Router;
use PHPUnit\Framework\TestCase;

final class RouterTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

abstract class RouterAbstractTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

final class RouterTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    private function createMeow(string $path = '/users', string $method = 'GET', bool $web = true): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], $web);
        // Router::route() may save at end when cacheEnable is true; avoid null cache.
        $meow->cache = $meow->container->get(Cache::class);
        return $meow;
    }

    private function leaf(MeowBase $meow): Middleware {
        return new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => RouterTestController::class,
                    'method' => 'run',
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
    }

    public function testSetRouteInfoWritesDenyWriteProperty(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false]);
        $info = ['handler' => 'x', 'params' => ['id' => '1']];
        $router->setRouteInfo($info);
        self::assertSame($info, $router->routeInfo);
    }

    public function testConstructAppliesCacheConfig(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false, 'cacheExpire' => 120]);

        self::assertFalse($router->cacheEnable);
        self::assertSame(120, $router->cacheExpire);
    }

    public function testRouteReturnsControllerFromExactHandler(): void {
        $meow = $this->createMeow('/login', 'GET');
        $router = $meow->router;
        $router->registerRouteHandler(new ExactRouteHandler($meow, '/login', $this->leaf($meow), 'GET'));
        $got = $router->route();
        self::assertInstanceOf(RouterTestController::class, $got);
        self::assertSame($got, $meow->controller);
        self::assertNull($meow->model);
        self::assertSame('run', $router->action);
        self::assertSame('/login', $router->routeInfo[0]['hookPath']);
    }

    public function testSkipContinuesToLaterHandler(): void {
        $meow = $this->createMeow('/users', 'POST');
        $router = $meow->router;
        $router->registerRouteHandler(new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'GET'));
        $router->registerRouteHandler(new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'POST'));
        $got = $router->route();
        self::assertInstanceOf(RouterTestController::class, $got);
        self::assertSame('POST', $router->routeInfo[0]['httpMethod']);
    }

    public function testNonSkipIntIsTerminal(): void {
        $meow = $this->createMeow('/old-blog');
        $router = $meow->router;
        $intLeaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return RouteException::ROUTE_EXP_REDIRECT;
            }
        };
        $router->registerRouteHandler(new ExactRouteHandler($meow, '/old-blog', $intLeaf));
        $router->registerRouteHandler(new PrefixRouteHandler($meow, '/', $this->leaf($meow)));
        $got = $router->route();
        self::assertInstanceOf(Controller::class, $got);
        self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $router->expCode);
    }

    public function testTopLevelMiddlewareReturnsArray(): void {
        $meow = $this->createMeow('/any');
        $router = $meow->router;
        $router->registerRouteHandler($this->leaf($meow));
        $got = $router->route();
        self::assertInstanceOf(RouterTestController::class, $got);
    }

    public function testMissingPublicActionIsError(): void {
        $meow = $this->createMeow('/gone');
        $bad = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => RouterTestController::class,
                    'method' => 'notAPublicAction',
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
        $meow->router->registerRouteHandler(new ExactRouteHandler($meow, '/gone', $bad));
        $got = $meow->router->route();
        self::assertInstanceOf(Controller::class, $got);
        self::assertSame(RouteException::ROUTE_EXP_ERROR, $meow->router->expCode);
    }

    public function testNonInstantiableControllerIsError(): void {
        $meow = $this->createMeow('/abstract-ctrl');
        $bad = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => RouterAbstractTestController::class,
                    'method' => 'run',
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
        $meow->router->registerRouteHandler(new ExactRouteHandler($meow, '/abstract-ctrl', $bad));
        $got = $meow->router->route();
        self::assertInstanceOf(Controller::class, $got);
        self::assertNotInstanceOf(RouterAbstractTestController::class, $got);
        self::assertSame(RouteException::ROUTE_EXP_ERROR, $meow->router->expCode);
        self::assertSame('run', $meow->router->action);
    }

    public function testLoadControllerFromCacheReturnsNullWhenDisabled(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false]);
        self::assertNull($router->loadControllerFromCache());
    }
}
