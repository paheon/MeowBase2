<?php
/**
 * RouteHandler.php - Bound route: path/method match then Controller or special
 *
 * One instance is one route. match() is implemented by subclasses. handleRoute()
 * normalizes the request path, checks HTTP method, writes routeInfo, then
 * instantiates $dispatch or returns a non-SKIP exception int.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Controller\Controller;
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
    protected string|int $dispatch;
    /** @var string|list<string> '*' or uppercase method names */
    protected string|array $methods;

    public function __construct(
        MeowBase $meow,
        string $hookPath,
        string|int $dispatch,
        string|array $methods = '*'
    ) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'meow', 'hookPath', 'URL', 'dispatch', 'methods',
        ]);
        $this->meow = $meow;
        $this->useException = true;
        $this->hookPath = $this->normalizePath($hookPath);
        $this->URL = new Url($this->hookPath);
        $this->dispatch = $dispatch;
        $this->methods = $this->normalizeMethods($methods);
        $this->assertDispatch();
    }

    public function __tostring(): string {
        return $this->hookPath;
    }

    public function sitemap(): array {
        return [$this->hookPath => $this->dispatch];
    }

    abstract public function match(string $path): ?array;

    public function handleRoute(): int|Controller {
        $path = $this->normalizePath($this->meow->request->getPath());
        $params = $this->match($path);
        if ($params === null) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        if (!$this->methodAllowed()) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        $this->meow->router->setRouteInfo([
            'handler' => get_class($this),
            'hookPath' => $this->hookPath,
            'method' => (string) ($this->meow->request->info['Method'] ?? ''),
            'params' => $params,
            'dispatch' => $this->dispatch,
        ]);
        if (is_int($this->dispatch)) {
            return $this->dispatch;
        }
        $class = $this->dispatch;
        if (!class_exists($class) || !is_a($class, Controller::class, true)) {
            $this->lastError = 'RouteHandler: not a Controller: ' . $class;
            $this->throwException($this->lastError, RouteException::ROUTE_EXP_ERROR);
            return RouteException::ROUTE_EXP_ERROR;
        }
        return new $class($this->meow);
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

    private function assertDispatch(): void {
        if (is_int($this->dispatch)) {
            if ($this->dispatch === RouteException::ROUTE_EXP_SKIP) {
                $this->lastError = 'RouteHandler: dispatch cannot be ROUTE_EXP_SKIP';
                $this->throwException($this->lastError);
            }
            return;
        }
        if ($this->dispatch === '') {
            $this->lastError = 'RouteHandler: empty controller class';
            $this->throwException($this->lastError);
            return;
        }
        if (class_exists($this->dispatch) && !is_a($this->dispatch, Controller::class, true)) {
            $this->lastError = 'RouteHandler: not a Controller: ' . $this->dispatch;
            $this->throwException($this->lastError);
        }
    }

    private function methodAllowed(): bool {
        if ($this->methods === '*') {
            return true;
        }
        $method = strtoupper((string) ($this->meow->request->info['Method'] ?? ''));
        return in_array($method, $this->methods, true);
    }
}
