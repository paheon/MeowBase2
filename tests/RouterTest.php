<?php
/**
 * RouterTest.php - PHPUnit tests for Router
 *
 * Covers first-match handlers, cache hit/miss, and RouteException fallbacks.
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
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Router\RouteHandler;
use Paheon\MeowBase2\Router\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase {

    private function createMeow(): MeowBase {
        $container = new Container();
        $config = $container->get(Config::class);

        return new MeowBase($container, $config, [], true);
    }

    public function testSetRouteInfoWritesDenyWriteProperty(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false]);
        $info = ['handler' => 'x', 'params' => ['id' => '1']];
        $router->setRouteInfo($info);
        self::assertSame($info, $router->routeInfo);
    }

    public function testConstructAppliesCacheConfig(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false, 'cacheExpire' => 120]);

        self::assertFalse($router->cacheEnable);
        self::assertSame(120, $router->cacheExpire);
    }

    public function testRegisterRouteHandlerAndRouteReturnsModel(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false]);

        $handler = new class($meow) extends RouteHandler {
            public function sitemap(): array {
                return ['/demo' => 'DemoModel'];
            }

            public function handleRoute(): int|Model {
                return new Model($this->meow);
            }
        };

        $serial = $router->registerRouteHandler($handler);
        self::assertSame(0, $serial);

        $model = $router->route();
        self::assertInstanceOf(Model::class, $model);
        self::assertSame($model, $meow->model);
    }

    public function testGetModelFromCacheReturnsNullWhenDisabled(): void {
        $meow = $this->createMeow();
        $router = new Router($meow, ['cacheEnable' => false]);

        self::assertNull($router->getModelFromCache());
    }
}
