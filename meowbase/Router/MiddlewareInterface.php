<?php
/**
 * MiddlewareInterface.php - Route middleware contract
 *
 * handle() returns ROUTE_EXP_* or a success array
 * [controller => class-string, method => string, routeInfo => list].
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

interface MiddlewareInterface {

    public function handle(string $relUrl = ''): int|array;
}
