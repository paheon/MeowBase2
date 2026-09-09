<?php
/**
 * Middleware.php - Optional hop after a RouteHandler match
 *
 * Does not match a path. Default handle() walks $link (first non-SKIP).
 * On success, prepends $this->routeInfo onto the child's routeInfo list.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

abstract class Middleware implements MiddlewareInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected MeowBase $meow;
    /** @var list<RouteHandlerInterface|MiddlewareInterface> */
    protected array $link = [];
    protected array $routeInfo = [];

    public function __construct(
        MeowBase $meow,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'link', 'routeInfo']);
        $this->meow = $meow;
        $this->useException = true;
        $this->link = $this->normalizeLink($link);
    }

    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = [
            'handler' => get_class($this),
            'relUrl' => $relUrl,
        ];
        return $this->walkLink($relUrl);
    }

    /**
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
                $this->lastError = 'Middleware: $link array element is not a RouteHandler or Middleware';
                $this->throwException($this->lastError);
                return [];
            }
            $out[] = $hop;
        }
        return $out;
    }

    protected function walkLink(string $relUrl): int|array {
        foreach ($this->link as $hop) {
            $result = $hop->handle($relUrl);
            if (is_int($result) && $result === RouteException::ROUTE_EXP_SKIP) {
                continue;
            }
            if (is_array($result)) {
                $childInfo = $result['routeInfo'] ?? [];
                if (!is_array($childInfo)) {
                    $childInfo = [];
                }
                $result['routeInfo'] = array_merge([$this->routeInfo], $childInfo);
                return $result;
            }
            if (is_int($result)) {
                return $result;
            }
        }
        return RouteException::ROUTE_EXP_SKIP;
    }
}
