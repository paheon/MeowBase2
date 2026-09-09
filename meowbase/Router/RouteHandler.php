<?php
/**
 * RouteHandler.php - Bound route: match path/method then walk $link
 *
 * One instance is one route. match() is subclass-only. handle() matches
 * $relUrl (or the request path), writes $this->routeInfo, then first-non-SKIP
 * among $link. Does not instantiate Controller.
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
use Paheon\MeowBase2\Tools\Url;

abstract class RouteHandler implements RouteHandlerInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected MeowBase $meow;
    protected string $hookPath;
    protected Url $URL;
    /** @var list<RouteHandlerInterface|MiddlewareInterface> */
    protected array $link = [];
    /** @var string|list<string> '*' or uppercase method names */
    protected string|array $methods;
    protected array $routeInfo = [];

    public function __construct(
        MeowBase $meow,
        string $hookPath,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null,
        string|array $methods = '*'
    ) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'meow', 'hookPath', 'URL', 'link', 'methods', 'routeInfo',
        ]);
        $this->meow = $meow;
        $this->useException = true;
        $this->hookPath = $this->normalizePath($hookPath);
        $this->URL = new Url($this->hookPath);
        $this->link = $this->normalizeLink($link);
        $this->methods = $this->normalizeMethods($methods);
    }

    public function __tostring(): string {
        return $this->hookPath;
    }

    abstract public function match(string $path): ?array;

    public function handle(string $relUrl = ''): int|array {
        $path = $relUrl === ''
            ? $this->normalizePath($this->meow->request->getPath())
            : $this->normalizePath($relUrl);
        $params = $this->match($path);
        if ($params === null) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        if (!$this->methodAllowed()) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        $nextRel = $this->remainingPath($params);
        $this->routeInfo = [
            'handler' => get_class($this),
            'hookPath' => $this->hookPath,
            'httpMethod' => (string) ($this->meow->request->info['Method'] ?? ''),
            'params' => $params,
            'relUrl' => $path,
            'nextRelUrl' => $nextRel,
        ];
        return $this->walkLink($nextRel);
    }

    /**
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
                $this->lastError = 'RouteHandler: $link array element is not a RouteHandler or Middleware';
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

    /**
     * @param string|list<string> $methods
     * @return string|list<string>
     */
    private function normalizeMethods(string|array $methods): string|array {
        if (is_string($methods)) {
            if ($methods === '*') {
                return '*';
            }
            $methods = [$methods];
        }
        if ($methods === []) {
            $this->lastError = 'RouteHandler: methods list is empty';
            $this->throwException($this->lastError);
            return '*';
        }
        $out = [];
        foreach ($methods as $m) {
            $out[] = strtoupper((string) $m);
        }
        return $out;
    }

    private function methodAllowed(): bool {
        if ($this->methods === '*') {
            return true;
        }
        $method = strtoupper((string) ($this->meow->request->info['Method'] ?? ''));
        return in_array($method, $this->methods, true);
    }
}
