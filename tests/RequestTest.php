<?php
/**
 * RequestTest.php - PHPUnit tests for Request
 *
 * Covers info array fields, getPath/getURL/getQuery, with stubbed $_SERVER.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\HTML\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testParsesUrlPathAndQueryFromServer(): void {
        $_SERVER = [
            'REQUEST_SCHEME' => 'https',
            'HTTP_HOST' => 'example.com',
            'SERVER_PORT' => '443',
            'REQUEST_URI' => '/demo/path?foo=bar&n=1',
            'QUERY_STRING' => 'foo=bar&n=1',
            'REQUEST_METHOD' => 'GET',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REMOTE_ADDR' => '127.0.0.1',
        ];

        $request = new Request();

        self::assertSame('GET', $request->info['Method'] ?? null);
        self::assertSame('example.com', $request->info['Host'] ?? null);
        self::assertStringContainsString('/demo/path', $request->getURL());
        self::assertSame('/demo/path', $request->getPath());
        self::assertSame(['foo' => 'bar', 'n' => '1'], $request->getQuery());
        self::assertStringContainsString('foo=bar', $request->getURL(true));
    }

    public function testEmptyQueryReturnsEmptyArray(): void {
        $_SERVER = [
            'REQUEST_SCHEME' => 'http',
            'HTTP_HOST' => 'localhost',
            'SERVER_PORT' => '80',
            'REQUEST_URI' => '/',
            'QUERY_STRING' => '',
            'REQUEST_METHOD' => 'GET',
            'REMOTE_ADDR' => '127.0.0.1',
        ];

        $request = new Request();

        self::assertSame([], $request->getQuery());
        self::assertSame('/', $request->getPath());
    }
}
