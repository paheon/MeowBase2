<?php
/**
 * RouteExceptionSkipTest.php - ROUTE_EXP_SKIP replaces ROUTE_EXP_OK
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteExceptionInterface;
use PHPUnit\Framework\TestCase;

final class RouteExceptionSkipTest extends TestCase {

    public function testSkipIsZero(): void {
        self::assertSame(0, RouteException::ROUTE_EXP_SKIP);
        self::assertSame(0, RouteExceptionInterface::ROUTE_EXP_SKIP);
    }

    public function testOkConstantIsGone(): void {
        self::assertFalse(defined(RouteExceptionInterface::class . '::ROUTE_EXP_OK'));
        self::assertFalse(defined(RouteException::class . '::ROUTE_EXP_OK'));
    }
}
