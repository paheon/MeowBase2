<?php
/**
 * RateLimitMiddlewareTest.php - Rate limit allows traffic, then returns 429 code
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
use Paheon\MeowBase2\Router\Middleware\RateLimit\FileRateLimitStore;
use Paheon\MeowBase2\Router\Middleware\RateLimit\MemoryRateLimitStore;
use Paheon\MeowBase2\Router\Middleware\RateLimitMiddleware;
use Paheon\MeowBase2\Router\RouteException;
use PHPUnit\Framework\TestCase;

final class RateLimitLeafController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

final class RateLimitMiddlewareTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    /** @var list<string> */
    private array $apcuPrefixes = [];

    private int $now = 1_000;

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
        $this->now = 1_000;
        $this->apcuPrefixes = [];
    }

    protected function tearDown(): void {
        if ($this->apcuPrefixes !== [] && function_exists('apcu_delete') && class_exists(\APCUIterator::class)) {
            foreach ($this->apcuPrefixes as $prefix) {
                apcu_delete(new \APCUIterator('#^' . preg_quote($prefix, '#') . '#'));
            }
        }
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testAllowsUntilTheLimitThenReturnsRateLimit(): void {
        $meow = $this->createMeow();
        $leaf = new class($meow) extends Middleware {
            public int $visits = 0;
            public function handle(string $relUrl = ''): int|array {
                $this->visits++;
                return [
                    'controller' => RateLimitLeafController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
        $limit = new RateLimitMiddleware($meow, $leaf, 2, 60, $this->memoryStore($meow));

        self::assertSame(RateLimitLeafController::class, $limit->handle('/api')['controller']);
        self::assertSame(RateLimitLeafController::class, $limit->handle('/api')['controller']);
        self::assertSame(RouteException::ROUTE_EXP_RATE_LIMIT, $limit->handle('/api'));
        self::assertSame(2, $leaf->visits);
    }

    public function testWindowResetAllowsTrafficAgain(): void {
        $meow = $this->createMeow();
        $store = $this->memoryStore($meow, fn (): int => $this->now);
        $leaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return [
                    'controller' => RateLimitLeafController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
        $limit = new RateLimitMiddleware($meow, $leaf, 1, 10, $store);

        self::assertIsArray($limit->handle());
        self::assertSame(RouteException::ROUTE_EXP_RATE_LIMIT, $limit->handle());
        $this->now += 10;
        self::assertIsArray($limit->handle());
    }

    public function testNamesAndKeysUseSeparateBuckets(): void {
        $meow = $this->createMeow();
        $store = $this->memoryStore($meow);
        $leaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return [
                    'controller' => RateLimitLeafController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
        $login = new RateLimitMiddleware($meow, $leaf, 1, 60, $store, null, 'login');
        $search = new RateLimitMiddleware($meow, $leaf, 1, 60, $store, null, 'search');

        self::assertIsArray($login->handle());
        self::assertSame(RouteException::ROUTE_EXP_RATE_LIMIT, $login->handle());
        self::assertIsArray($search->handle());
    }

    public function testFileStorePersistsTheCount(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-rate-' . uniqid('', true);
        $meow = $this->createMeow();
        $leaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return [
                    'controller' => RateLimitLeafController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
        $store = new FileRateLimitStore($meow, $dir);
        $first = new RateLimitMiddleware($meow, $leaf, 1, 60, $store, null, 'file');
        $second = new RateLimitMiddleware($meow, $leaf, 1, 60, $store, null, 'file');

        try {
            self::assertIsArray($first->handle());
            self::assertSame(RouteException::ROUTE_EXP_RATE_LIMIT, $second->handle());
        } finally {
            $this->removeTree($dir);
        }
    }

    public function testLimitBelowOneIsRejected(): void {
        $this->expectException(InvalidArgumentException::class);
        new RateLimitMiddleware($this->createMeow(), null, 0, 60);
    }

    public function testOmittedArgumentsUseRouterConfig(): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-rate-cfg-' . uniqid('', true);
        $meow = $this->createMeow();
        $meow->config->data['Router']['ratelimit'] = [
            'store' => 'FileRateLimitStore',
            'filePath' => $dir,
            'limit' => 1,
            'window' => 60,
        ];
        $leaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return [
                    'controller' => RateLimitLeafController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
        $first = new RateLimitMiddleware($meow, $leaf);
        $second = new RateLimitMiddleware($meow, $leaf);

        try {
            self::assertIsArray($first->handle());
            self::assertSame(RouteException::ROUTE_EXP_RATE_LIMIT, $second->handle());
            self::assertDirectoryExists($dir);
        } finally {
            $this->removeTree($dir);
        }
    }

    private function memoryStore(MeowBase $meow, ?callable $now = null): MemoryRateLimitStore {
        if (!MemoryRateLimitStore::available()) {
            self::markTestSkipped('APCu not available');
        }
        $prefix = 'meow-rate-test:' . uniqid('', true) . ':';
        $this->apcuPrefixes[] = $prefix;
        $rate = $meow->config->data['Router']['ratelimit'] ?? [];
        if (!is_array($rate)) {
            $rate = [];
        }
        $rate['apcuPrefix'] = $prefix;
        $meow->config->data['Router']['ratelimit'] = $rate;
        return new MemoryRateLimitStore($meow, $now);
    }

    private function createMeow(): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/api';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], true);
    }

    private function removeTree(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
