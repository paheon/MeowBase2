<?php
/**
 * SecurityHeadersTest.php - Default security headers applied to the response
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
use Paheon\MeowBase2\Router\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_ACCEPT'] = 'text/html';
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testApplySetsDefaultHeadersAndOptionalHsts(): void {
        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], true);
        $defaults = [
            'enable' => true,
            'xContentTypeOptions' => 'nosniff',
            'xFrameOptions' => 'DENY',
            'referrerPolicy' => 'no-referrer',
            'hsts' => false,
        ];
        $meow->config->data['Router']['securityHeaders'] = $defaults;

        SecurityHeaders::apply($meow->response, $meow->config->data['Router']['securityHeaders']);

        self::assertSame('nosniff', $meow->response->header['X-Content-Type-Options']);
        self::assertSame('DENY', $meow->response->header['X-Frame-Options']);
        self::assertSame('no-referrer', $meow->response->header['Referrer-Policy']);
        self::assertArrayNotHasKey('Strict-Transport-Security', $meow->response->header);

        $withHsts = $defaults;
        $withHsts['hsts'] = true;
        SecurityHeaders::apply($meow->response, $withHsts);
        self::assertSame('max-age=31536000', $meow->response->header['Strict-Transport-Security']);

        $disabled = new Response($meow);
        $disabled->header = [];
        $off = $defaults;
        $off['enable'] = false;
        SecurityHeaders::apply($disabled, $off);
        self::assertArrayNotHasKey('X-Content-Type-Options', $disabled->header);
        self::assertArrayNotHasKey('X-Frame-Options', $disabled->header);
        self::assertArrayNotHasKey('Referrer-Policy', $disabled->header);
        self::assertArrayNotHasKey('Strict-Transport-Security', $disabled->header);
    }
}
