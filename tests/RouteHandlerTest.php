<?php
/**
 * RouteHandlerTest.php - Exact/Pattern/Prefix handle + remainder $relUrl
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
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteHandler;
use PHPUnit\Framework\TestCase;

final class RouteHandlerTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }

    public function sendHTML(): Response {
        $this->meow->response->content = 'html';
        return $this->meow->response;
    }
}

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

    private function createMeow(string $path = '/users', string $method = 'GET'): MeowBase {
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

    private function leaf(MeowBase $meow, string $method = 'sendHTML'): Middleware {
        return new class($meow, $method) extends Middleware {
            public function __construct(MeowBase $meow, private string $action = 'sendHTML') {
                parent::__construct($meow);
            }
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => RouteHandlerTestController::class,
                    'method' => $this->action,
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
    }

    public function testConstructRejectsEmptyMethods(): void {
        $this->expectException(\Exception::class);
        new ExactRouteHandler($this->createMeow(), '/x', null, []);
    }

    public function testConstructRejectsInvalidLinkArrayElement(): void {
        $this->expectException(\Exception::class);
        new ExactRouteHandler($this->createMeow(), '/x', [new \stdClass()]);
    }

    public function testHookPathTrailingSlashNormalized(): void {
        $h = new ExactRouteHandler($this->createMeow(), '/users/');
        self::assertSame('/users', $h->hookPath);
    }

    public function testMatchMissReturnsSkip(): void {
        $meow = $this->createMeow('/other');
        $h = new ExactRouteHandler($meow, '/users', $this->leaf($meow));
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handle());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testMethodMissReturnsSkip(): void {
        $meow = $this->createMeow('/users', 'POST');
        $h = new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'GET');
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handle());
    }

    public function testHitWithNullLinkReturnsSkip(): void {
        $meow = $this->createMeow('/users');
        $h = new ExactRouteHandler($meow, '/users');
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handle());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testHandleEmptyUsesRequestPath(): void {
        $meow = $this->createMeow('/users');
        $h = new ExactRouteHandler($meow, '/users', $this->leaf($meow));
        $result = $h->handle();
        self::assertIsArray($result);
        self::assertSame(RouteHandlerTestController::class, $result['controller']);
        self::assertSame('/users', $result['routeInfo'][0]['relUrl']);
    }

    public function testNestedRemainderEnSalesProd(): void {
        $meow = $this->createMeow('/en/sales/prod');
        $leaf = $this->leaf($meow);
        $prod = new ExactRouteHandler($meow, '/prod', $leaf);
        $sales = new PrefixRouteHandler($meow, '/sales', $prod);
        $en = new PrefixRouteHandler($meow, '/en', $sales);
        $result = $en->handle();
        self::assertIsArray($result);
        self::assertSame('sendHTML', $result['method']);
        self::assertCount(4, $result['routeInfo']);
        self::assertSame($en->routeInfo, $result['routeInfo'][0]);
        self::assertSame('/sales/prod', $result['routeInfo'][0]['nextRelUrl']);
        self::assertSame($sales->routeInfo, $result['routeInfo'][1]);
        self::assertSame('/prod', $result['routeInfo'][1]['nextRelUrl']);
        self::assertSame($prod->routeInfo, $result['routeInfo'][2]);
        self::assertSame('', $result['routeInfo'][2]['nextRelUrl']);
        self::assertSame($leaf->routeInfo, $result['routeInfo'][3]);
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testLinkArraySecondSiblingWins(): void {
        $meow = $this->createMeow('/en/prod');
        $wrong = new ExactRouteHandler($meow, '/wrong', $this->leaf($meow));
        $prod = new ExactRouteHandler($meow, '/prod', $this->leaf($meow));
        $en = new PrefixRouteHandler($meow, '/en', [$wrong, $prod]);
        $result = $en->handle();
        self::assertIsArray($result);
        self::assertSame('/prod', $result['routeInfo'][1]['hookPath']);
        self::assertSame('/wrong', $wrong->hookPath);
    }

    public function testExactHitAndMiss(): void {
        $h = new ExactRouteHandler($this->createMeow(), '/users');
        self::assertSame([], $h->match('/users'));
        self::assertNull($h->match('/users/1'));
    }

    public function testPatternIdAndDigitsAndFile(): void {
        $meow = $this->createMeow();
        $id = new PatternRouteHandler($meow, '/users/{id}');
        self::assertSame(['id' => 'abc'], $id->match('/users/abc'));
        self::assertNull($id->match('/users/a/b'));
        $digits = new PatternRouteHandler($meow, '/users/{id:\d+}');
        self::assertSame(['id' => '12'], $digits->match('/users/12'));
        self::assertNull($digits->match('/users/ab'));
        $file = new PatternRouteHandler($meow, '/files/{path:.*}');
        self::assertSame(['path' => 'a/b.txt'], $file->match('/files/a/b.txt'));
    }

    public function testPatternConstructRejectsEmptyRegex(): void {
        $this->expectException(\Exception::class);
        new PatternRouteHandler($this->createMeow(), '/x/{id:}');
    }

    public function testPatternConstructRejectsUnmatchedBrace(): void {
        $this->expectException(\Exception::class);
        new PatternRouteHandler($this->createMeow(), '/x/{id');
    }

    public function testPrefixApiNotApiv2(): void {
        $h = new PrefixRouteHandler($this->createMeow(), '/api');
        self::assertSame(['rest' => ''], $h->match('/api'));
        self::assertSame(['rest' => 'v1'], $h->match('/api/v1'));
        self::assertSame(['rest' => 'v1/users'], $h->match('/api/v1/users'));
        self::assertNull($h->match('/apiv2'));
    }

    public function testPrefixRootCatchAll(): void {
        $h = new PrefixRouteHandler($this->createMeow(), '/');
        self::assertSame(['rest' => ''], $h->match('/'));
        self::assertSame(['rest' => 'users/1'], $h->match('/users/1'));
    }

    public function testNestedHandleDoesNotUseOriginalRequestPath(): void {
        $meow = $this->createMeow('/en/sales/prod');
        $h = new ExactRouteHandler($meow, '/prod', $this->leaf($meow));
        $result = $h->handle('/prod');
        self::assertIsArray($result);
        self::assertSame('/prod', $result['routeInfo'][0]['relUrl']);
    }
}
