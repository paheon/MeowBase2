<?php
/**
 * RouteHandlerTest.php - Exact/Pattern/Prefix handlers and RouteHandler bind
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
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteHandler;
use PHPUnit\Framework\TestCase;

final class RouteHandlerTest extends TestCase {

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
        return new MeowBase($container, $container->get(Config::class), [], $web);
    }

    private function exactLike(MeowBase $meow, string $hook, string|int $dispatch, string|array $methods = '*'): RouteHandler {
        return new class($meow, $hook, $dispatch, $methods) extends RouteHandler {
            public function match(string $path): ?array {
                return $path === $this->hookPath ? [] : null;
            }
        };
    }

    public function testConstructRejectsSkipDispatch(): void {
        $this->expectException(\Exception::class);
        $this->exactLike($this->createMeow(), '/x', RouteException::ROUTE_EXP_SKIP);
    }

    public function testConstructRejectsEmptyMethods(): void {
        $this->expectException(\Exception::class);
        $this->exactLike($this->createMeow(), '/x', Controller::class, []);
    }

    public function testConstructRejectsNonControllerClass(): void {
        $this->expectException(\Exception::class);
        $this->exactLike($this->createMeow(), '/x', \stdClass::class);
    }

    public function testHookPathTrailingSlashNormalized(): void {
        $h = $this->exactLike($this->createMeow(), '/users/', Controller::class);
        self::assertSame('/users', $h->hookPath);
        self::assertSame(['/users' => Controller::class], $h->sitemap());
    }

    public function testMatchMissReturnsSkip(): void {
        $meow = $this->createMeow('/other');
        $h = $this->exactLike($meow, '/users', Controller::class);
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handleRoute());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testMethodMissReturnsSkip(): void {
        $meow = $this->createMeow('/users', 'POST');
        $h = $this->exactLike($meow, '/users', Controller::class, 'GET');
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handleRoute());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testHitInstantiatesControllerAndWritesRouteInfo(): void {
        $meow = $this->createMeow('/users', 'GET');
        $h = $this->exactLike($meow, '/users', Controller::class, 'GET');
        $result = $h->handleRoute();
        self::assertInstanceOf(Controller::class, $result);
        $info = $meow->router->routeInfo;
        self::assertSame($h::class, $info['handler']);
        self::assertSame('/users', $info['hookPath']);
        self::assertSame('GET', $info['method']);
        self::assertSame([], $info['params']);
        self::assertSame(Controller::class, $info['dispatch']);
    }

    public function testHitReturnsDispatchInt(): void {
        $meow = $this->createMeow('/old');
        $h = $this->exactLike($meow, '/old', RouteException::ROUTE_EXP_REDIRECT);
        self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $h->handleRoute());
        self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $meow->router->routeInfo['dispatch']);
    }

    public function testMissingClassOnHandleThrowsErrorCode(): void {
        $meow = $this->createMeow('/gone');
        $h = $this->exactLike($meow, '/gone', 'NonExistentControllerClassXYZ');
        $this->expectException(\Exception::class);
        $this->expectExceptionCode(RouteException::ROUTE_EXP_ERROR);
        $h->handleRoute();
    }

    public function testExactHitAndMiss(): void {
        $h = new ExactRouteHandler($this->createMeow(), '/users', Controller::class);
        self::assertSame([], $h->match('/users'));
        self::assertNull($h->match('/users/1'));
    }

    public function testExactTrailingSlashEquivalent(): void {
        $h = new ExactRouteHandler($this->createMeow(), '/users/', Controller::class);
        self::assertSame([], $h->match('/users'));
        $meow = $this->createMeow('/users/');
        $h2 = new ExactRouteHandler($meow, '/users', Controller::class);
        self::assertInstanceOf(Controller::class, $h2->handleRoute());
    }

    public function testPatternIdAndDigitsAndFile(): void {
        $meow = $this->createMeow();
        $id = new PatternRouteHandler($meow, '/users/{id}', Controller::class);
        self::assertSame(['id' => 'abc'], $id->match('/users/abc'));
        self::assertNull($id->match('/users/a/b'));

        $digits = new PatternRouteHandler($meow, '/users/{id:\d+}', Controller::class);
        self::assertSame(['id' => '12'], $digits->match('/users/12'));
        self::assertNull($digits->match('/users/ab'));

        $file = new PatternRouteHandler($meow, '/files/{path:.*}', Controller::class);
        self::assertSame(['path' => 'a/b.txt'], $file->match('/files/a/b.txt'));
    }

    public function testPatternConstructRejectsEmptyRegex(): void {
        $this->expectException(\Exception::class);
        new PatternRouteHandler($this->createMeow(), '/x/{id:}', Controller::class);
    }

    public function testPatternConstructRejectsUnmatchedBrace(): void {
        $this->expectException(\Exception::class);
        new PatternRouteHandler($this->createMeow(), '/x/{id', Controller::class);
    }

    public function testPrefixApiNotApiv2(): void {
        $h = new PrefixRouteHandler($this->createMeow(), '/api', Controller::class);
        self::assertSame(['rest' => ''], $h->match('/api'));
        self::assertSame(['rest' => 'v1'], $h->match('/api/v1'));
        self::assertSame(['rest' => 'v1/users'], $h->match('/api/v1/users'));
        self::assertNull($h->match('/apiv2'));
    }

    public function testPrefixRootCatchAll(): void {
        $h = new PrefixRouteHandler($this->createMeow(), '/', Controller::class);
        self::assertSame(['rest' => ''], $h->match('/'));
        self::assertSame(['rest' => 'users/1'], $h->match('/users/1'));
    }
}
