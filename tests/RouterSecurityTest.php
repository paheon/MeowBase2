<?php
/**
 * RouterSecurityTest.php - Security chain, cache key, and 405
 *
 * Security hops run before the route cache. A path match with the wrong
 * method becomes methodNotAllowed. Cache keys are METHOD plus path.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\Controller\ExceptionController;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\MiddlewareInterface;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\Router;
use PHPUnit\Framework\TestCase;

final class RouterSecurityController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

final class RouterSecurityTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testCacheKeyIsMethodAndNormalizedPath(): void {
        $meow = $this->meow('/notes?x=1', 'text/html', 'POST');
        $router = new Router($meow, ['cacheEnable' => false]);

        self::assertSame('POST /notes', $router->cacheKey());
    }

    public function testSecurityUnauthorizedSkipsCachedRecipe(): void {
        $meow = $this->meow('/secret', 'text/html', 'GET');
        $middleware = new class implements MiddlewareInterface {
            public function handle(string $relUrl = ''): int|array {
                return RouteException::ROUTE_EXP_UNAUTHORIZED;
            }
        };
        $router = new class($meow, ['cacheEnable' => true]) extends Router {
            public int $cacheLoads = 0;

            public function loadControllerFromCache(): ?array {
                $this->cacheLoads++;
                return [
                    'controller' => RouterSecurityController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
        $router->registerSecurity($middleware);

        $got = $router->route();

        self::assertSame(0, $router->cacheLoads);
        self::assertIsArray($got);
        self::assertSame(ExceptionController::class, $got['controller']);
        self::assertSame('unauthorized', $got['action']);
        self::assertSame(RouteException::ROUTE_EXP_UNAUTHORIZED, $router->expCode);
    }

    public function testSecuritySkipRunsOnceThenUsesCachedRecipe(): void {
        $meow = $this->meow('/notes', 'text/html', 'GET');
        $middleware = new class implements MiddlewareInterface {
            public int $calls = 0;

            public function handle(string $relUrl = ''): int|array {
                $this->calls++;
                return RouteException::ROUTE_EXP_SKIP;
            }
        };
        $router = new class($meow, ['cacheEnable' => true]) extends Router {
            public function loadControllerFromCache(): ?array {
                return [
                    'controller' => RouterSecurityController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
        $router->registerSecurity($middleware);

        $got = $router->route();

        self::assertSame(1, $middleware->calls);
        self::assertIsArray($got);
        self::assertSame(RouterSecurityController::class, $got['controller']);
        self::assertSame('run', $got['action']);
    }

    public function testPostLoginUsesPostLeafAndPutIsMethodNotAllowed(): void {
        $post = $this->routeLogin('POST');
        self::assertIsArray($post);
        self::assertSame(RouterSecurityController::class, $post['controller']);
        self::assertSame('run', $post['action']);

        $put = $this->routeLogin('PUT');
        self::assertIsArray($put);
        self::assertSame(ExceptionController::class, $put['controller']);
        self::assertSame('methodNotAllowed', $put['action']);
        self::assertSame(RouteException::ROUTE_EXP_METHOD_NOT_ALLOWED, $put['expCode']);
    }

    /**
     * @return array{controller: class-string, action: string, routeInfo: array, expCode: int}|null
     */
    private function routeLogin(string $method): ?array {
        $meow = $this->meow('/login', 'text/html', $method);
        $router = new Router($meow, ['cacheEnable' => false]);
        $router->register(new ExactRouteHandler($meow, '/login', $this->leaf($meow), 'GET'));
        $router->register(new ExactRouteHandler($meow, '/login', $this->leaf($meow), 'POST'));
        $got = $router->route();
        if ($got === null) {
            return null;
        }
        $got['expCode'] = $router->expCode;
        return $got;
    }

    private function leaf(MeowBase $meow): Middleware {
        return new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return [
                    'controller' => RouterSecurityController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
    }

    private function meow(string $path, string $accept, string $method = 'GET'): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_ACCEPT'] = $accept;
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], true);
    }
}
