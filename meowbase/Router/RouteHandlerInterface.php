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

    /**
     * Attempts to handle the remaining URL and returns a ROUTE_EXP_* code or a success array.
     *
     * @param string $relUrl Remaining path; empty means the current request path.
     * @return int|array Exception code or {controller, method, routeInfo}.
     */
    public function handle(string $relUrl = ''): int|array;

    /**
     * Tests $path against this handler and returns captured parameters on a match.
     *
     * @param string $path Normalized path.
     * @return array<string, string>|null Parameters, or null when the path does not match.
     */
    public function match(string $path): ?array;
}
