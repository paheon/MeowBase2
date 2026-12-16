<?php
/**
 * RequestGuardTest.php - CORS preflight and request body constraints
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware\CorsMiddleware;
use Paheon\MeowBase2\Router\Middleware\RequestConstraintMiddleware;
use Paheon\MeowBase2\Router\RouteException;
use PHPUnit\Framework\TestCase;

final class RequestGuardTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    /** @var list<string> */
    private array $allowedOrigins = ['https://app.example'];

    /** @var list<string> */
    private array $allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /** @var list<string> */
    private array $allowedHeaders = ['Authorization', 'Content-Type', 'X-Api-Key'];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testAllowedOriginPreflightReturnsPreflightAndCorsHeaders(): void {
        $meow = $this->createMeow([
            'REQUEST_METHOD' => 'OPTIONS',
            'HTTP_ORIGIN' => 'https://app.example',
        ]);
        $cors = new CorsMiddleware($meow, $this->allowedOrigins, $this->allowedMethods, $this->allowedHeaders);

        self::assertSame(RouteException::ROUTE_EXP_PREFLIGHT, $cors->handle());
        self::assertSame('https://app.example', $meow->response->header['Access-Control-Allow-Origin']);
        self::assertStringContainsString('X-Api-Key', (string) $meow->response->header['Access-Control-Allow-Headers']);
    }

    public function testDisallowedOriginPreflightIsProhibited(): void {
        $meow = $this->createMeow([
            'REQUEST_METHOD' => 'OPTIONS',
            'HTTP_ORIGIN' => 'https://evil.example',
        ]);
        $cors = new CorsMiddleware($meow, $this->allowedOrigins, $this->allowedMethods, $this->allowedHeaders);

        self::assertSame(RouteException::ROUTE_EXP_PROHITBITED, $cors->handle());
    }

    public function testEmptyOriginListSkipsOptions(): void {
        $meow = $this->createMeow([
            'REQUEST_METHOD' => 'OPTIONS',
            'HTTP_ORIGIN' => 'https://app.example',
        ]);
        $cors = new CorsMiddleware($meow, [], $this->allowedMethods, $this->allowedHeaders);

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $cors->handle());
    }

    public function testContentLengthAboveMaxIsPayloadTooLarge(): void {
        $meow = $this->createMeow([
            'REQUEST_METHOD' => 'POST',
            'CONTENT_LENGTH' => '1048577',
        ]);
        $guard = new RequestConstraintMiddleware($meow, 1048576);

        self::assertSame(RouteException::ROUTE_EXP_PAYLOAD_TOO_LARGE, $guard->handle());
    }

    public function testRequireJsonRejectsPlainTextPost(): void {
        $meow = $this->createMeow([
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'text/plain',
        ]);
        $guard = new RequestConstraintMiddleware($meow, 1048576, true);

        self::assertSame(RouteException::ROUTE_EXP_UNSUPPORTED_MEDIA, $guard->handle());
    }

    public function testRequireJsonAllowsJsonCharset(): void {
        $meow = $this->createMeow([
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json; charset=utf-8',
        ]);
        $guard = new RequestConstraintMiddleware($meow, 1048576, true);

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $guard->handle());
    }

    public function testRequireJsonSkipsGetWithoutContentType(): void {
        $meow = $this->createMeow([
            'REQUEST_METHOD' => 'GET',
        ]);
        unset($_SERVER['CONTENT_TYPE']);
        $guard = new RequestConstraintMiddleware($meow, 1048576, true);

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $guard->handle());
    }

    /** @param array<string, string> $server */
    private function createMeow(array $server): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/api';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], true);
    }
}
