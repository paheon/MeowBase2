<?php

declare(strict_types=1);

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Router;
use PHPUnit\Framework\TestCase;

final class MeowBaseTest extends TestCase {

    public function testHttpBootstrapDoesNotCircularDependOnRouter(): void {
        $container = new Container();
        $config = $container->get(\Paheon\MeowBase2\Config::class);

        $meow = new MeowBase($container, $config, true);

        self::assertInstanceOf(Request::class, $meow->request);
        self::assertInstanceOf(Router::class, $meow->router);
        self::assertInstanceOf(Response::class, $meow->response);
        self::assertNull($meow->model);
    }
}
