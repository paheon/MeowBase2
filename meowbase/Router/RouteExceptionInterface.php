<?php
/**
 * RouteExceptionInterface.php - Route exception handler contract
 *
 * handle() returns a success-shaped array {controller, method, routeInfo}.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

interface RouteExceptionInterface {

    public      const   ROUTE_EXP_SKIP            = 0;
    public      const   ROUTE_EXP_UNKNOWN         = 1;
    public      const   ROUTE_EXP_NOT_FOUND       = 2;
    public      const   ROUTE_EXP_REDIRECT        = 3;
    public      const   ROUTE_EXP_PROHITBITED     = 4;
    public      const   ROUTE_EXP_RATE_LIMIT      = 5;
    public      const   ROUTE_EXP_ERROR           = 6;
    public      const   ROUTE_EXP_UNAUTHORIZED    = 7;
    public      const   ROUTE_EXP_METHOD_NOT_ALLOWED = 8;
    public      const   ROUTE_EXP_PAYLOAD_TOO_LARGE = 9;
    public      const   ROUTE_EXP_UNSUPPORTED_MEDIA = 10;
    public      const   ROUTE_EXP_PREFLIGHT       = 11;

    /**
     * Turns a routing exception code into a controller recipe that webRun() can instantiate.
     *
     * @param int $exception ROUTE_EXP_* code.
     * @param array $routeInfo Hop list to include in the recipe.
     * @return array{controller: class-string, method: string, routeInfo: array}|null
     */
    public function handle(int $exception, array $routeInfo = []): ?array;

}
