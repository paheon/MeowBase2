<?php
/**
 * RouteHandlerInterface.php - Route handler contract
 *
 * handle() returns ROUTE_EXP_* or a success array. match() is path-only.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

interface RouteHandlerInterface {

    public function handle(string $relUrl = ''): int|array;

    public function match(string $path): ?array;
}
