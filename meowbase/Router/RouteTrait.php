<?php
/**
 * RouteTrait.php - Shared hop state
 *
 * Used by RouteHandler and Middleware. Holds $link and $routeInfo.
 * createRouteInfo() builds one hop record. remainingPath() reads the prefix
 * rest segment. walkLink() runs the next hop: SKIP continues, any other int
 * stops, and a success array is prepended with this hop's routeInfo.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Router\RouteExceptionInterface;

trait RouteTrait {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_INVALID_LINK = 1;

    /** @var list<RouteHandlerInterface|MiddlewareInterface> */
    protected array $link = [];

    protected array $routeInfo = [];

    /**
     * Create a route info array.
     * @param string $hookPath
     * @param string $relUrl
     * @param string $nextRelUrl
     * @param array<string, string> $params
     * @return array<string, string>
     */
    protected function createRouteInfo(string $hookPath, string $relUrl, string $nextRelUrl, array $params): array {
        return [
            'handler' => get_class($this),
            'hookPath' => $hookPath,
            'relUrl' => $relUrl,
            'nextRelUrl' => $nextRelUrl,
            'params' => $params,
        ];
    }

    /**
     * Get the remaining path from the route info.
     * @param array<string, string> $params
     */
    protected function remainingPath(array $params): string {
        if (!array_key_exists('rest', $params)) {
            return '';
        }
        $rest = (string) $params['rest'];
        return $rest === '' ? '' : '/' . $rest;
    }

    /**
     * Normalize link array to a list of RouteHandlerInterface or MiddlewareInterface.
     * @param RouteHandlerInterface|MiddlewareInterface|array|null $link
     * @return list<RouteHandlerInterface|MiddlewareInterface>
     */
    protected function normalizeLink(RouteHandlerInterface|MiddlewareInterface|array|null $link): array {
        if ($link === null) {
            return [];
        }
        if (!is_array($link)) {
            return [$link];
        }
        $out = [];
        foreach ($link as $hop) {
            if (!$hop instanceof RouteHandlerInterface && !$hop instanceof MiddlewareInterface) {
                $this->lastError = '$link array element is not a RouteHandler or Middleware';
                $this->throwException($this->lastError, self::ERR_INVALID_LINK);
                return [];
            }
            $out[] = $hop;
        }
        return $out;
    }

    /**
     * Run the next hops. SKIP continues. Any other int stops the walk.
     * A success array is returned with this hop's routeInfo in front.
     * @param string $relUrl
     * @return int|array
     */
    protected function walkLink(string $relUrl): int|array {
        foreach ($this->link as $hop) {
            $result = $hop->handle($relUrl);
            if (is_int($result)) {
                if ($result === RouteExceptionInterface::ROUTE_EXP_SKIP) {
                    continue;
                }
                return $result;
            }
            if (is_array($result)) {
                $childInfo = $result['routeInfo'] ?? [];
                if (!is_array($childInfo)) {
                    $childInfo = [];
                }
                $result['routeInfo'] = array_merge([$this->routeInfo], $childInfo);
                return $result;
            }
        }
        return RouteExceptionInterface::ROUTE_EXP_SKIP;
    }

    /**
     * Normalizes a path: empty becomes /, duplicate slashes collapse, and a trailing slash is removed except for /.
     *
     * @param string $path Raw path or hook path.
     * @return string Normalized path.
     */
    protected function normalizePath(string $path): string {
        if ($path === '') {
            $path = '/';
        }
        while (str_contains($path, '//')) {
            $path = str_replace('//', '/', $path);
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

}