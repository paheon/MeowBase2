<?php
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\ExceptionController;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\RouteException;
use PHPUnit\Framework\TestCase;

final class ExceptionControllerTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testNewCodesKeepOldNumbers(): void {
        self::assertSame(5, RouteException::ROUTE_EXP_RATE_LIMIT);
        self::assertSame(6, RouteException::ROUTE_EXP_ERROR);
        self::assertSame(7, RouteException::ROUTE_EXP_UNAUTHORIZED);
        self::assertSame(8, RouteException::ROUTE_EXP_METHOD_NOT_ALLOWED);
        self::assertSame(9, RouteException::ROUTE_EXP_PAYLOAD_TOO_LARGE);
        self::assertSame(10, RouteException::ROUTE_EXP_UNSUPPORTED_MEDIA);
        self::assertSame(11, RouteException::ROUTE_EXP_PREFLIGHT);
    }

    public function testUnauthorizedJsonDoesNotSend(): void {
        $meow = $this->meow('/api/notes', 'application/json');
        $response = (new ExceptionController($meow))->unauthorized();
        self::assertNotNull($response);
        self::assertFalse($response->sendOut);
        self::assertSame(401, $response->statusCode);
        self::assertSame(Response::TYPE_JSON_ENCODE, $response->outputType);
        self::assertSame(['error' => 'unauthorized', 'status' => 401], $response->content);
    }

    public function testPreflightUnderApiHasEmptyBody(): void {
        $meow = $this->meow('/api/notes', 'application/json');
        $response = (new ExceptionController($meow))->preflight();
        self::assertNotNull($response);
        self::assertFalse($response->sendOut);
        self::assertSame(204, $response->statusCode);
        self::assertSame('', $response->content);
        self::assertNotSame(Response::TYPE_JSON_ENCODE, $response->outputType);
    }

    public function testNotFoundHtmlStaysHtml(): void {
        $meow = $this->meow('/notes', 'text/html');
        $response = (new ExceptionController($meow))->notFound();
        self::assertNotNull($response);
        self::assertFalse($response->sendOut);
        self::assertSame(404, $response->statusCode);
        self::assertIsString($response->content);
        self::assertStringContainsString('404', (string) $response->content);
    }

    private function meow(string $path, string $accept): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_ACCEPT'] = $accept;
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], true);
    }
}
