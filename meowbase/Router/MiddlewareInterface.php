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
    /**
     * Runs this middleware and returns a ROUTE_EXP_* code or a success array.
     *
     * @param string $relUrl Remaining path from the parent hop.
     * @return int|array Exception code or [controller => class-string, method => string, routeInfo => list].
     */
    public function handle(string $relUrl = ''): int|array;
}
