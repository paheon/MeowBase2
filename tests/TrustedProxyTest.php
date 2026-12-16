<?php
declare(strict_types=1);

use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\Middleware\RateLimit\MemoryRateLimitStore;
use Paheon\MeowBase2\Router\Middleware\RateLimitMiddleware;
use Paheon\MeowBase2\Router\RouteException;
use PHPUnit\Framework\TestCase;

final class TrustedProxyTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    private ?string $rateLimitDir = null;

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/api';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '10.0.0.8';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 10.0.0.8';
    }

    protected function tearDown(): void {
        if ($this->rateLimitDir !== null) {
            $this->removeTree($this->rateLimitDir);
            $this->rateLimitDir = null;
        }
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testForwardedIpIsIgnoredFromAnUntrustedPeer(): void {
        $request = new Request();
        $request->applyTrustedProxies([]);
        self::assertSame('10.0.0.8', $request->info['Remote-Ip']);
    }

    public function testForwardedIpIsUsedFromATrustedPeer(): void {
        $request = new Request();
        $request->applyTrustedProxies(['10.0.0.8']);
        self::assertSame('203.0.113.9', $request->info['Remote-Ip']);
    }

    public function testEmptyIpFallsBackForTheLimiter(): void {
        $_SERVER['REMOTE_ADDR'] = '';
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], true);
        $meow->request->applyTrustedProxies([]);
        self::assertSame('0.0.0.0', $meow->request->info['Remote-Ip']);
        $this->rateLimitDir = sys_get_temp_dir() . '/meow-rl-' . uniqid('', true);
        $meow->config->data['Router']['ratelimit']['filePath'] = $this->rateLimitDir;
        if (!MemoryRateLimitStore::available()) {
            $meow->config->data['Router']['ratelimit']['store'] = 'file';
        }
        $leaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return [
                    'controller' => self::class,
                    'method' => 'handle',
                    'routeInfo' => [],
                ];
            }
        };
        $limit = new RateLimitMiddleware($meow, $leaf, 1, 60);
        self::assertIsArray($limit->handle('/api'));
        self::assertSame(RouteException::ROUTE_EXP_RATE_LIMIT, $limit->handle('/api'));
        self::assertSame('60', $meow->response->header['Retry-After']);
    }

    private function removeTree(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
