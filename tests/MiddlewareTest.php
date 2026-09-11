<?php
/**
 * MiddlewareTest.php - Middleware link walk and SKIP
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
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteException;
use PHPUnit\Framework\TestCase;

final class MiddlewareTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

final class MiddlewareTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    private function createMeow(string $path = '/x', string $method = 'GET'): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], true);
    }

    public function testNullLinkReturnsSkip(): void {
        $mw = new class($this->createMeow()) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return $this->walkLink($relUrl);
            }
        };
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $mw->handle());
    }

    public function testConstructRejectsInvalidLinkArrayElement(): void {
        $this->expectException(\Exception::class);
        new class($this->createMeow(), [new \stdClass()]) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return $this->walkLink($relUrl);
            }
        };
    }

    public function testFirstNonSkipSiblingWinsAndPrependsRouteInfo(): void {
        $meow = $this->createMeow();
        $skip = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return $this->walkLink($relUrl);
            }
        };
        $leaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => MiddlewareTestController::class,
                    'method' => 'run',
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
        $outer = new class($meow, [$skip, $leaf]) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return $this->walkLink($relUrl);
            }
        };
        $result = $outer->handle('/kept');
        self::assertIsArray($result);
        self::assertSame(MiddlewareTestController::class, $result['controller']);
        self::assertSame('run', $result['method']);
        self::assertCount(2, $result['routeInfo']);
        self::assertSame($outer->routeInfo, $result['routeInfo'][0]);
        self::assertSame($leaf->routeInfo, $result['routeInfo'][1]);
        self::assertSame('/kept', $result['routeInfo'][1]['relUrl']);
    }
}
