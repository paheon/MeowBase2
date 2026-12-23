<?php
/**
 * JsonViewTest.php - PHPUnit tests for JSON view encoding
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
use Paheon\MeowBase2\View\JsonView;
use PHPUnit\Framework\TestCase;

final class JsonViewTest extends TestCase {

    public function testRenderEncodesAssignedAndCallData(): void {
        $container = new Container();
        $meow = new MeowBase($container, $container->get(Config::class), [], false);
        $view = new JsonView($meow);
        $view->assign('ok', true);

        self::assertSame('{"ok":true,"n":2}', $view->render(['n' => 2]));
    }
}
