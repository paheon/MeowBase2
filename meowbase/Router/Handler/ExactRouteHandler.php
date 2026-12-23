<?php
/**
 * ExactRouteHandler.php - Match one normalized path
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Handler
 */
namespace Paheon\MeowBase2\Router\Handler;

use Paheon\MeowBase2\Router\RouteHandler;

class ExactRouteHandler extends RouteHandler {
    /**
     * Returns an empty parameter list when $path equals the normalized hook path; otherwise null.
     *
     * @param string $path Normalized request or remaining path.
     * @return array Empty array on match, or null when the path differs.
     */
    public function match(string $path): ?array {
        return $path === $this->hookPath ? [] : null;
    }
}
