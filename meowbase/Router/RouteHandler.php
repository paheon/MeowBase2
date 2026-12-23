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
use Paheon\MeowBase2\Tools\Url;
use Paheon\MeowBase2\Router\RouteTrait;
use Paheon\MeowBase2\Router\RouteExceptionInterface;
use Paheon\MeowBase2\Router\RouteException;
abstract class RouteHandler implements RouteHandlerInterface {

    use RouteTrait;

    public const ERR_EMPTY_METHODS = 1;

    protected MeowBase $meow;
    protected string $hookPath;
    protected Url $URL;
    /** @var string|list<string> '*' or uppercase method names */
    protected string|array $methods;
    protected array $routeInfo = [];
    public bool $pathMatched = false;

    /**
     * Binds MeowBase, a normalized hook path, the next-hop link list, and allowed HTTP methods.
     * Enables exceptions. Methods may be '*' or a list of names, stored uppercase.
     *
     * @param MeowBase $meow Framework hub that owns the Request.
     * @param string $hookPath Path this handler matches.
     * @param RouteHandlerInterface|MiddlewareInterface|array|null $link Next hops after a match.
     * @param string|array $methods '*' or HTTP method names.
     */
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

    /**
     * Returns a short label of allowed methods and the hook path, for example "[GET,POST]:/users".
     *
     * @return string Human-readable handler identity.
     */
    public function __tostring(): string {
        return '['.implode(',', $this->methods).']:' . $this->hookPath;
    }

    /**
     * Tests whether $path matches this handler's hook and returns captured parameters.
     *
     * @param string $path Normalized path to test.
     * @return array<string, string>|null Parameter map on match, or null when the path does not match.
     */
    abstract public function match(string $path): ?array;

    /**
     * Matches the relative URL or request path and, on success, walks $link with the remaining path.
     * A disallowed method still records pathMatched when the path matches, then returns SKIP so the router can answer 405.
     * Writes $this->routeInfo on a full match. Returns SKIP when the path does not match.
     *
     * @param string $relUrl Remaining path from a parent hop; empty uses the request path.
     * @return int|array ROUTE_EXP_* code or a success array from the next hop.
     */
    public function handle(string $relUrl = ''): int|array {
        $this->pathMatched = false;
        // Skip if the method is not allowed. Remember a path match for 405.
        if (!$this->methodAllowed()) {
            $path = $relUrl === ''
                ? $this->normalizePath($this->meow->request->getPath())
                : $this->normalizePath($relUrl);
            $params = $this->match($path);
            if ($params !== null) {
                $this->pathMatched = true;
            }
            return RouteExceptionInterface::ROUTE_EXP_SKIP;
        }

        // Normalize the path and match the path. //
        $path = $relUrl === ''
            ? $this->normalizePath($this->meow->request->getPath())
            : $this->normalizePath($relUrl);
        $params = $this->match($path);
        if ($params === null) {
            return RouteExceptionInterface::ROUTE_EXP_SKIP;
        }

        // Get the remaining path. //
        $nextRel = $this->remainingPath($params);

        // Create the route info. //
        $this->routeInfo = $this->createRouteInfo($this->hookPath, $relUrl, $nextRel, $params);

        return $this->walkLink($nextRel);
    }

    /**
     * Normalizes allowed methods to '*' or a list of uppercase names.
     * An empty list sets lastError, may throw ERR_EMPTY_METHODS, and falls back to '*'.
     *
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
            $this->lastError = 'Methods list is empty';
            $this->throwException($this->lastError, self::ERR_EMPTY_METHODS);
            return '*';
        }
        $out = [];
        foreach ($methods as $m) {
            $out[] = strtoupper((string) $m);
        }
        return $out;
    }

    /**
     * Returns true when methods is '*' or the current request method is in the allowed list.
     *
     * @return bool True when this handler may match the request method.
     */
    private function methodAllowed(): bool {
        if ($this->methods === '*') {
            return true;
        }
        $method = strtoupper((string) ($this->meow->request->info['Method'] ?? ''));
        return in_array($method, $this->methods, true);
    }
}
