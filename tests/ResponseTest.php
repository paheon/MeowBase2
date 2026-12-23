<?php
/**
 * ResponseTest.php - PHPUnit tests for Response
 *
 * Covers HTML/JSON/file/redirect headers and body without sending to a real client where
 * possible.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase {

    private function createMeow(): MeowBase {
        $container = new Container();
        $config = $container->get(Config::class);

        return new MeowBase($container, $config, [], false);
    }

    public function testDefaultHtmlResponseProperties(): void {
        $meow = $this->createMeow();
        $response = new Response($meow);

        self::assertSame(Response::TYPE_HTML, $response->outputType);
        self::assertSame('text/html', $response->contentType);
        $filter = new \ReflectionMethod(Response::class, 'filterHTML');
        $filter->invoke($response);
        self::assertSame('text/html; charset=utf-8', $response->header['Content-Type'] ?? null);
        self::assertSame(200, $response->statusCode);
        self::assertFalse($response->sendOut);
        self::assertIsArray($response->header);
    }

    public function testJsonTypeAndWritableContentWithoutSend(): void {
        $meow = $this->createMeow();
        $response = new Response($meow, Response::TYPE_JSON);

        self::assertSame(Response::TYPE_JSON, $response->outputType);
        self::assertSame('application/json', $response->contentType);

        $payload = ['ok' => true, 'n' => 1];
        $response->content = $payload;
        $response->statusCode = 201;
        $response->header = array_merge($response->header ?? [], ['X-Demo' => '1']);

        self::assertSame($payload, $response->content);
        self::assertSame(201, $response->statusCode);
        self::assertSame('1', $response->header['X-Demo'] ?? null);
        self::assertFalse($response->sendOut);
    }

    public function testSendWithCustomStatusDoesNotNeedARequest(): void {
        $script = __DIR__ . '/fixtures/response-cli-send.php';
        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script), $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertContains('cli-safe', $output);
    }
}
