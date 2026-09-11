<?php
/**
 * MeowBaseTest.php - PHPUnit tests for MeowBase
 *
 * Covers CLI vs webAccess construction and that webRun() resolves a Controller,
 * invokes the named action, and reaches the response stage without fataling.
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
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\Router;
use PHPUnit\Framework\TestCase;

/** Controller for MeowBase::webRun() test — returns existing Response. */
final class MeowBaseRunTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

final class MeowBaseActionTestController extends Controller {
    public bool $sent = false;

    public function run(): Response {
        return $this->meow->response;
    }

    public function sendHTML(): Response {
        $this->sent = true;
        return $this->meow->response;
    }
}

final class MeowBaseTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    private function runTestLeaf(MeowBase $meow): Middleware {
        return new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => MeowBaseRunTestController::class,
                    'method' => 'run',
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
    }

    private function sendHtmlLeaf(MeowBase $meow): Middleware {
        return new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => MeowBaseActionTestController::class,
                    'method' => 'sendHTML',
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
    }

    public function testHttpBootstrapDoesNotCircularDependOnRouter(): void {
        $container = new Container();
        $config = $container->get(\Paheon\MeowBase2\Config::class);

        $meow = new MeowBase($container, $config, [], true);

        self::assertInstanceOf(Request::class, $meow->request);
        self::assertInstanceOf(Router::class, $meow->router);
        self::assertInstanceOf(Response::class, $meow->response);
        self::assertNull($meow->controller);
    }

    public function testWebRunResolvesControllerAndSendsResponse(): void {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/run-ok';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], true);
        $meow->cache = $meow->container->get(Cache::class);
        $meow->router->cacheEnable = false;

        $meow->router->register(
            new ExactRouteHandler($meow, '/run-ok', $this->runTestLeaf($meow), 'GET')
        );

        $sawController = false;
        $meow->registerEvent('onAfterController', static function (array $payload) use (&$sawController): void {
            $sawController = $payload['caller']->controller instanceof MeowBaseRunTestController
                && $payload['caller']->response instanceof Response;
        });

        $meow->registerEvent('onBeforeResponse', static function (array $payload): void {
            $ref = new ReflectionProperty($payload['caller'], 'response');
            $ref->setAccessible(true);
            $ref->setValue($payload['caller'], null);
        });

        $level = ob_get_level();
        ob_start();
        $meow->webRun();
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        self::assertTrue($sawController);
        self::assertInstanceOf(MeowBaseRunTestController::class, $meow->controller);
        self::assertSame('run', $meow->action);
    }

    public function testWebRunLazyInitsCacheWhenNullAndEnabled(): void {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/run-cache-null';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], true);
        $cacheProp = new ReflectionProperty(MeowBase::class, 'cache');
        $cacheProp->setAccessible(true);
        self::assertNull($cacheProp->getValue($meow));
        self::assertTrue($meow->router->cacheEnable);

        $meow->router->register(
            new ExactRouteHandler($meow, '/run-cache-null', $this->runTestLeaf($meow), 'GET')
        );

        $meow->registerEvent('onBeforeResponse', static function (array $payload): void {
            $ref = new ReflectionProperty($payload['caller'], 'response');
            $ref->setAccessible(true);
            $ref->setValue($payload['caller'], null);
        });

        $level = ob_get_level();
        ob_start();
        $meow->webRun();
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        self::assertInstanceOf(Cache::class, $cacheProp->getValue($meow));
        self::assertInstanceOf(MeowBaseRunTestController::class, $meow->controller);
    }

    public function testWebRunCallsNamedActionNotRun(): void {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/run-action';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], true);
        $meow->cache = $meow->container->get(Cache::class);
        $meow->router->cacheEnable = false;

        $meow->router->register(
            new ExactRouteHandler($meow, '/run-action', $this->sendHtmlLeaf($meow), 'GET')
        );

        $meow->registerEvent('onBeforeResponse', static function (array $payload): void {
            $ref = new ReflectionProperty($payload['caller'], 'response');
            $ref->setAccessible(true);
            $ref->setValue($payload['caller'], null);
        });

        $level = ob_get_level();
        ob_start();
        $meow->webRun();
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        self::assertInstanceOf(MeowBaseActionTestController::class, $meow->controller);
        self::assertTrue($meow->controller->sent);
        self::assertSame('sendHTML', $meow->action);
    }

    public function testWebRunNamedActionPersistsThroughCacheHit(): void {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/run-action-cache';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], true);
        $meow->cache = $meow->container->get(Cache::class);
        $meow->cache->delItem($meow->request->getURL());
        self::assertTrue($meow->router->cacheEnable);

        $meow->router->register(
            new ExactRouteHandler($meow, '/run-action-cache', $this->sendHtmlLeaf($meow), 'GET')
        );

        $nullResponse = static function (array $payload): void {
            $ref = new ReflectionProperty($payload['caller'], 'response');
            $ref->setAccessible(true);
            $ref->setValue($payload['caller'], null);
        };
        $meow->registerEvent('onBeforeResponse', $nullResponse);

        $level = ob_get_level();
        ob_start();
        $meow->webRun();
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        self::assertTrue($meow->controller->sent);
        self::assertSame('sendHTML', $meow->router->action);
        self::assertSame('sendHTML', $meow->action);

        $container2 = new Container();
        $meow2 = new MeowBase($container2, $container2->get(Config::class), [], true);
        $meow2->cache = $meow->cache;
        self::assertTrue($meow2->router->cacheEnable);
        $meow2->registerEvent('onBeforeResponse', $nullResponse);

        ob_start();
        $meow2->webRun();
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        self::assertInstanceOf(MeowBaseActionTestController::class, $meow2->controller);
        self::assertSame('sendHTML', $meow2->router->action);
        self::assertSame('sendHTML', $meow2->action);
        self::assertTrue($meow2->controller->sent);
    }
}
