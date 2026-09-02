<?php
/**
 * PrefixRouteHandler.php - Match a path prefix without swallowing /apiv2
 *
 * /api matches /api and /api/... . rest is the remainder without a leading slash.
 * Prefix / matches every path.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Handler
 */
namespace Paheon\MeowBase2\Router\Handler;

use Paheon\MeowBase2\Router\RouteHandler;

class PrefixRouteHandler extends RouteHandler {

    public function match(string $path): ?array {
        $prefix = $this->hookPath;
        if ($path === $prefix) {
            return ['rest' => ''];
        }
        if ($prefix === '/') {
            return ['rest' => ltrim($path, '/')];
        }
        $slashPrefix = $prefix . '/';
        if (str_starts_with($path, $slashPrefix)) {
            return ['rest' => substr($path, strlen($slashPrefix))];
        }
        return null;
    }
}
