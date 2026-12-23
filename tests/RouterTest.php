<?php
/**
 * RouterTest.php - PHPUnit tests for Router
 *
 * Covers first-match handlers, cache hit/miss, and RouteException fallbacks.
 * route() returns {controller (class-string), action, routeInfo}.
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
use Paheon\MeowBase2\Controller\ExceptionController;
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
        $meow->cache = $meow->container->get(Cache::class);
        $meow->router->cacheEnable = false;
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

    /** @param array{controller: class-string, action: string, routeInfo: array}|null $got */
    private function assertRouteRecipe(?array $got, string $controller, string $action = 'run'): void {
        self::assertIsArray($got);
        self::assertSame($controller, $got['controller']);
        self::assertSame($action, $got['action']);
        self::assertIsArray($got['routeInfo']);
    }

    public function testConstructAppliesCacheConfig(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false, 'cacheExpire' => 120]);

        self::assertFalse($router->cacheEnable);
        self::assertSame(120, $router->cacheExpire);

        $nested = new Router($meow, [
            'Router' => ['cacheEnable' => false, 'cacheExpire' => 3600],
        ]);
        self::assertFalse($nested->cacheEnable);
        self::assertSame(3600, $nested->cacheExpire);
    }

    public function testRouteReturnsControllerClassFromExactHandler(): void {
        $meow = $this->createMeow('/login', 'GET');
        $router = $meow->router;
        $router->register(new ExactRouteHandler($meow, '/login', $this->leaf($meow), 'GET'));
        $got = $router->route();
        $this->assertRouteRecipe($got, RouterTestController::class, 'run');
        self::assertNull($meow->controller);
        self::assertSame('run', $router->action);
        self::assertSame('/login', $router->routeInfo[0]['hookPath']);
    }

    public function testSkipContinuesToLaterHandler(): void {
        $meow = $this->createMeow('/users', 'POST');
        $router = $meow->router;
        $router->register(new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'GET'));
        $router->register(new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'POST'));
        $got = $router->route();
        $this->assertRouteRecipe($got, RouterTestController::class, 'run');
        self::assertSame('/users', $router->routeInfo[0]['hookPath']);
        self::assertSame('run', $router->action);
    }

    public function testNonSkipIntIsTerminal(): void {
        $meow = $this->createMeow('/old-blog');
        $router = $meow->router;
        $intLeaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return RouteException::ROUTE_EXP_REDIRECT;
            }
        };
        $router->register(new ExactRouteHandler($meow, '/old-blog', $intLeaf));
        $router->register(new PrefixRouteHandler($meow, '/', $this->leaf($meow)));
        $got = $router->route();
        $this->assertRouteRecipe($got, ExceptionController::class, 'redirect');
        self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $router->expCode);
    }

    public function testTopLevelMiddlewareReturnsArray(): void {
        $meow = $this->createMeow('/any');
        $router = $meow->router;
        $router->register($this->leaf($meow));
        $got = $router->route();
        $this->assertRouteRecipe($got, RouterTestController::class, 'run');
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
        $meow->router->register(new ExactRouteHandler($meow, '/gone', $bad));
        $got = $meow->router->route();
        $this->assertRouteRecipe($got, ExceptionController::class, 'error');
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
        $meow->router->register(new ExactRouteHandler($meow, '/abstract-ctrl', $bad));
        $got = $meow->router->route();
        $this->assertRouteRecipe($got, ExceptionController::class, 'error');
        self::assertSame(RouteException::ROUTE_EXP_ERROR, $meow->router->expCode);
        self::assertSame('error', $meow->router->action);
    }

    public function testRateLimitIsTerminal(): void {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/limited';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], true);
        $router = new Router($meow, ['cacheEnable' => false]);
        $intLeaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return RouteException::ROUTE_EXP_RATE_LIMIT;
            }
        };
        $router->register(new ExactRouteHandler($meow, '/limited', $intLeaf));
        $router->register(new PrefixRouteHandler($meow, '/', $this->leaf($meow)));
        $got = $router->route();
        $this->assertRouteRecipe($got, ExceptionController::class, 'rateLimit');
        self::assertSame(RouteException::ROUTE_EXP_RATE_LIMIT, $router->expCode);
        self::assertSame(5, RouteException::ROUTE_EXP_RATE_LIMIT);

        $direct = (new RouteException($meow))->rateLimit([['hookPath' => '/limited']]);
        self::assertSame('rateLimit', $direct['method'] ?? null);

        $response = (new ExceptionController($meow))->rateLimit();
        self::assertSame(429, $response->statusCode);
        self::assertSame('Too Many Requests', $response->statusCodeMessage);
    }

    public function testNoHandlersIsNotFound(): void {
        $meow = $this->createMeow('/nowhere');
        $router = new Router($meow, ['cacheEnable' => false]);
        $got = $router->route();
        $this->assertRouteRecipe($got, ExceptionController::class, 'notFound');
        self::assertSame(RouteException::ROUTE_EXP_NOT_FOUND, $router->expCode);
    }

    public function testLoadControllerFromCacheReturnsNullWhenDisabled(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false]);
        self::assertNull($router->loadControllerFromCache());
    }
}
