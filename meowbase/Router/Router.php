<?php
/**
 * Router.php - First-match HTTP router to a Controller recipe
 *
 * Security hops run first. A non-SKIP result skips the route cache and handlers.
 * Otherwise the route cache is checked, then registered RouteHandler / Middleware
 * hops until one returns a success array (early exit). A path match with the
 * wrong method is METHOD_NOT_ALLOWED. Returns {controller (class-string), action,
 * routeInfo}. MeowBase::webRun() instantiates the Controller. On miss or invalid
 * result, RouteException::handle() supplies a fallback recipe.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware\AuthMiddleware;
use Paheon\MeowBase2\Router\Middleware\CorsMiddleware;
use Paheon\MeowBase2\Router\Middleware\RateLimitMiddleware;
use Paheon\MeowBase2\Router\Middleware\RequestConstraintMiddleware;
use Paheon\MeowBase2\Router\MiddlewareInterface;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteExceptionInterface;
use Paheon\MeowBase2\Router\RouteHandlerInterface;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\UserCtrl\UserManager;

class Router {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_INVALID_CACHE = 3;
    public const ERR_INVALID_CONTROLLER = 4;
    public const ERR_CACHE_SAVE = 5;
    public const ERR_EXCEPTION_HANDLER = 6;
    public const ERR_EXCEPTION_CONTROLLER = 7;

    const       CACHE_TAG = "MEOW_ROUTER";

    protected   MeowBase        $meow;                      // MeowBase Object

    // Route Handler List //
    protected   int             $routeHandlerSerial = 0;    // Route Handler Serial
    protected   array           $routeHandlerList = [];     // Route Hanlder List
    protected   ?RouteException $routeException = null;     // Route Exception Handler
    protected   array           $routeInfo = [];            // Route Information which extracted by route handler
    protected   ?Controller     $controller = null;         // Reserved; MeowBase instantiates
    protected   string          $action = '';               // Controller action method
    protected   bool            $cacheEnable;               // Cache Enable Flag
    protected   int             $cacheExpire;               // Cache Expire Time (in seconds)
    protected   int             $expCode = RouteException::ROUTE_EXP_SKIP; // Exception Code

    /** @var list<MiddlewareInterface> */
    protected array $securityChain = [];

    // Constructor //
    /**
     * Stores MeowBase and reads cacheEnable (default true) and cacheExpire (default 604800 seconds) from $config.
     * A top-level key wins. Otherwise the inner Router key from 000-Router.php is used.
     * Does not register handlers or build the security chain.
     *
     * @param MeowBase $meow Framework hub that owns Request, Cache, and Config.
     * @param array<string, mixed> $config Router settings, typically Config Router.
     */
    public function __construct(MeowBase $meow, array $config = []) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'routeHandlerSerial', 'routeHandlerList', 'routeException', 'routeInfo', 'controller','action', 'expCode' ]);
        $this->meow = $meow;
        $nested = is_array($config['Router'] ?? null) ? $config['Router'] : [];
        $this->cacheEnable = (bool) ($config['cacheEnable'] ?? $nested['cacheEnable'] ?? true);
        $this->cacheExpire = (int) ($config['cacheExpire'] ?? $nested['cacheExpire'] ?? 604800);
    }

    // Register Route Handler //
    /**
     * Appends a route handler or middleware hop to the first-match handler list and returns its serial id.
     *
     * @param RouteHandlerInterface|MiddlewareInterface $handler Hop invoked by walkHandlers().
     * @return int Serial assigned to this registration.
     */
    public function register(RouteHandlerInterface|MiddlewareInterface $handler): int {
        // Add handler to list //
        $this->routeHandlerList[$this->routeHandlerSerial] = $handler;
        return $this->routeHandlerSerial++;
    }

    /**
     * Appends middleware to the security chain that route() runs before cache and handlers.
     *
     * @param MiddlewareInterface $middleware Security hop; a non-SKIP result stops routing.
     */
    public function registerSecurity(MiddlewareInterface $middleware): void {
        $this->securityChain[] = $middleware;
    }

    /**
     * Replaces the security chain with CORS, rate limit, and request-constraint middleware from Router config.
     * When $users is provided, also appends AuthMiddleware. Existing security hops are discarded.
     *
     * @param UserManager|null $users When set, AuthMiddleware is appended. Config auth.require still decides whether a missing credential is skipped.
     */
    public function buildSecurityChain(?UserManager $users = null): void {
        $this->securityChain = [];
        $routerConfig = $this->meow->config->data['Router'] ?? [];
        if (!is_array($routerConfig)) {
            $routerConfig = [];
        }
        $cors = is_array($routerConfig['cors'] ?? null) ? $routerConfig['cors'] : [];
        $this->registerSecurity(new CorsMiddleware(
            $this->meow,
            $this->securityStringList($cors['origins'] ?? null, []),
            $this->securityStringList($cors['methods'] ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS']),
            $this->securityStringList($cors['headers'] ?? null, ['Authorization', 'Content-Type', 'X-Api-Key'])
        ));
        $this->registerSecurity(new RateLimitMiddleware($this->meow));
        $body = is_array($routerConfig['body'] ?? null) ? $routerConfig['body'] : [];
        $maxBytes = array_key_exists('maxBytes', $body) ? (int) $body['maxBytes'] : 1048576;
        $requireJson = array_key_exists('requireJson', $body) ? (bool) $body['requireJson'] : false;
        $this->registerSecurity(new RequestConstraintMiddleware($this->meow, $maxBytes, $requireJson));
        if ($users !== null) {
            $this->registerSecurity(new AuthMiddleware($this->meow, null, $users, null));
        }
    }

    /**
     * Converts a config value into a list of strings, or returns $default when $value is not an array.
     * Non-scalar items are skipped.
     *
     * @param list<string> $default
     * @return list<string>
     */
    private function securityStringList(mixed $value, array $default): array {
        if (!is_array($value)) {
            return $default;
        }
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $out[] = (string) $item;
            }
        }
        return $out;
    }

    /**
     * Builds the route-cache key as uppercase HTTP method, a space, and the normalized request path.
     *
     * @return string Cache key such as "GET /users".
     */
    public function cacheKey(): string {
        $method = strtoupper((string) ($this->meow->request->info['Method'] ?? 'GET'));
        $path = $this->normalizeRequestPath();
        return $method . ' ' . $path;
    }

    /**
     * Returns the request path with empty treated as /, duplicate slashes collapsed, and a trailing slash removed except for /.
     *
     * @return string Normalized path used in the cache key.
     */
    private function normalizeRequestPath(): string {
        $path = $this->meow->request->getPath();
        if ($path === '') {
            return '/';
        }
        while (str_contains($path, '//')) {
            $path = str_replace('//', '/', $path);
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    // Clear router cache //
    /**
     * Deletes cache items tagged with the Router cache tag.
     * Resolves Cache onto MeowBase when it has not been loaded yet.
     *
     * @return bool|null Result of the cache backend delete-by-tag call.
     */
    public function clearCache() : ?bool {
        if ($this->meow->cache === null) {
            $this->meow->cache = $this->meow->container->get(Cache::class);
        }
        return $this->meow->cache->delItemByTag([ self::CACHE_TAG ]);
    }

    // Get Controller recipe from cache //
    /**
     * Looks up a cached controller recipe for the current method and path.
     * Returns null on cache disable, miss, or invalid payload. Invalid hits log a warning and may throw ERR_INVALID_CACHE.
     * Accepts legacy keys modelClass and action as well as controller and method.
     *
     * @return array{controller: string, method: string, routeInfo: array}|null Cached recipe, or null.
     */
    public function loadControllerFromCache() : ?array {
        $lastError = "";

        // Check cache enable //
        if (!$this->cacheEnable) {
            $lastError = "Router cache disabled!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::DEBUG);
            return null;
        }

        // Lazy-init cache (same as MeowBase::clearAllCache) //
        if ($this->meow->cache === null) {
            $this->meow->cache = $this->meow->container->get(Cache::class);
        }

        $cacheKey = $this->cacheKey();
        if ($this->meow->cache->isHit($cacheKey)) {
            $this->meow->log->sysLog(__METHOD__." - Router cache hit!", SysLog::DEBUG);
            $cacheData = $this->meow->cache->get();
            if (is_array($cacheData)) {
                $class = $cacheData['controller'] ?? $cacheData['modelClass'] ?? null;
                $method = $cacheData['method'] ?? $cacheData['action'] ?? 'run';
                $routeInfo = $cacheData['routeInfo'] ?? [];
                if (is_string($class) && is_string($method) && is_array($routeInfo)) {
                    return [
                        'controller' => $class,
                        'method' => $method,
                        'routeInfo' => $routeInfo,
                    ];
                }
                $lastError = "Invalid cache data detected!";
                $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
                $this->meow->throwException($lastError, self::ERR_INVALID_CACHE);
                return null;
            }
            $lastError = "Invalid cache data detected!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
            $this->meow->throwException($lastError, self::ERR_INVALID_CACHE);
            return null;
        }

        $lastError = "Router cache miss!";
        $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::DEBUG);
        return null;
    }

    // Save controller recipe to cache
    /**
     * Writes a successful routing result into the cache under the current cache key, tagged and with cacheExpire TTL.
     * Returns null when caching is disabled or the recipe is invalid; false when save() fails; true on success.
     * Invalid recipes and save failures log a warning and may throw.
     *
     * @param array<string, mixed> $result Success array from a handler, with controller, method, and routeInfo.
     * @return bool|null True when stored; false on save failure; null when skipped or invalid.
     */
    public function saveControllerToCache(array $result) : ?bool {

        if (!$this->cacheEnable) {
            $lastError = "Router cache disabled!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::DEBUG);
            return null;
        }

        // Lazy-init cache (same as MeowBase::clearAllCache) //
        if ($this->meow->cache === null) {
            $this->meow->cache = $this->meow->container->get(Cache::class);
        }

        $className = $result['controller'] ?? null;
        $method = $result['method'] ?? $this->action;
        $routeInfo = $result['routeInfo'] ?? $this->routeInfo;
        if (!is_string($className) || $className === '' || !is_string($method) || !is_array($routeInfo)) {
            $lastError = "Invalid controller detected!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
            $this->meow->throwException($lastError, self::ERR_INVALID_CONTROLLER);
            return null;
        }

        $data = [
            "controller" => $className,
            "method" => $method,
            "routeInfo" => $routeInfo,
            "action" => $method,
        ];

        $this->meow->cache->set($data);
        $this->meow->cache->tag(self::CACHE_TAG);
        $this->meow->cache->expiresAfter($this->cacheExpire);

        if (!$this->meow->cache->save()) {
            $lastError = "Failed to save data to cache!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
            $this->meow->throwException($lastError, self::ERR_CACHE_SAVE);
            return false;
        }
        return true;
    }

    /**
     * Resolves the current request to a controller class, action, and hop list.
     * Applies trusted proxies, runs the security chain, then cache or registered handlers.
     * Integer exception codes are mapped through RouteException. Fires routing events and records profiler marks.
     * Returns null when the exception handler cannot produce a valid controller recipe.
     *
     * @return array{controller: class-string, action: string, routeInfo: array}|null
     */
    public function route() : ?array {
        $this->lastError = "";

        // onRouteBegin Event //
        $this->meow->profiler->record("Route Begin", "Router");

        // Load route exception handler //
        if (is_null($this->routeException)) {
            $this->routeException = new RouteException($this->meow);
            if (!$this->routeException instanceof RouteException) {
                $this->lastError = "Cannot create the default route exception handler!";
                $this->meow->log->sysLog(__METHOD__ . ' - ' . $this->lastError, SysLog::WARNING);
                $this->meow->throwException($this->lastError, self::ERR_EXCEPTION_HANDLER);
                return null;
            }
        }
        $this->meow->profiler->record("Exception handler ready", "Router");

        // Trigger onRouteExceptionReady event //
        if ($this->meow->triggerEvent("onRouteExceptionReady", $this->meow, [ "router" => $this ])) {
            $this->meow->profiler->record("onRouteExceptionReady event completed", "Router");
        }

        // Initialize router //
        $this->meow->controller = null;
        $this->controller = null;
        $this->action = '';
        $this->expCode = RouteExceptionInterface::ROUTE_EXP_SKIP;

        $trusted = $this->meow->config->data['Router']['trustedProxies'] ?? [];
        if (!is_array($trusted)) {
            $trusted = [];
        }
        $this->meow->request->applyTrustedProxies(array_values(array_map('strval', $trusted)));

        $security = $this->runSecurityChain();
        if ($security !== RouteExceptionInterface::ROUTE_EXP_SKIP) {
            $result = $security;
        } else {
            $result = $this->loadControllerFromCache();
            if ($result) {
                if ($this->meow->triggerEvent("onRouteCacheHit", $this->meow, [ "router" => $this ])) {
                    $this->meow->profiler->record("onRouteCacheHit completed", "Router");
                }
            } else {
                $result = $this->walkHandlers();
            }
        }
        $this->meow->profiler->record("Routing completed", "Router");
        if ($this->meow->triggerEvent('onRouteComplete', $this->meow, ['router' => $this])) {
            $this->meow->profiler->record("onRouteComplete event completed", "Router");
        }

        $class = null;

        // Object Controller from result //
        if (is_array($result)) {

            // Get controller from result //
            $class = $this->getControllerFromResult($result);
            if ($class === null) {

                // Set error exception code and get exception controller //
                $this->meow->log->sysLog(__METHOD__ . ' - Cannot extract controller from routing result: ' . $this->lastError, SysLog::WARNING);
                $result = RouteExceptionInterface::ROUTE_EXP_ERROR;
            }
        }

        if ($result === null || (is_int($result) && $result === RouteExceptionInterface::ROUTE_EXP_SKIP)) {
            $result = RouteExceptionInterface::ROUTE_EXP_NOT_FOUND;
        }

        // Handle exception code //
        if (is_int($result)) {
            $this->expCode = $result;
            $expResult = $this->routeException->handle($this->expCode, is_array($this->routeInfo) ? $this->routeInfo : []);
            $class = is_array($expResult) ? $this->getControllerFromResult($expResult) : null;
            if ($class === null) {
                $this->lastError = "Cannot extract controller from exception handler: " . $this->lastError;
                $this->meow->log->sysLog(__METHOD__ . ' - ' . $this->lastError, SysLog::ERROR);
                $this->meow->throwException($this->lastError, self::ERR_EXCEPTION_CONTROLLER);
                return null;
            }
        }

        $routeResult = [
            "controller" => $class,
            "action" => $this->action,
            "routeInfo" => $this->routeInfo,
        ];
        $this->meow->profiler->record("Controller preparation completed", "Router");
        if ($this->meow->triggerEvent('onRouteResultReady', $this->meow, ['router' => $this])) {
            $this->meow->profiler->record("onRouteResultReady event completed", "Router");
        }
        return $routeResult;
    }

    /**
     * Runs each security middleware in order and returns the first non-SKIP integer result.
     * Returns ROUTE_EXP_SKIP when every hop skips, so routing may continue.
     *
     * @return int A ROUTE_EXP_* code.
     */
    private function runSecurityChain(): int {
        foreach ($this->securityChain as $middleware) {
            $result = $middleware->handle();
            if (is_int($result) && $result !== RouteExceptionInterface::ROUTE_EXP_SKIP) {
                return $result;
            }
        }
        return RouteExceptionInterface::ROUTE_EXP_SKIP;
    }

    /**
     * Invokes registered handlers until one returns a non-SKIP result.
     * A success array is saved to the route cache. If every hop skips but a RouteHandler matched the path, returns METHOD_NOT_ALLOWED.
     *
     * @return int|array<string, mixed>|null Handler result, METHOD_NOT_ALLOWED, or the last SKIP/null.
     */
    private function walkHandlers(): int|array|null {
        $pathMatched = false;
        $result = null;
        foreach ($this->routeHandlerList as $handler) {
            $result = $handler->handle();
            if ($handler instanceof RouteHandler && $handler->pathMatched) {
                $pathMatched = true;
            }
            if (is_int($result) && $result === RouteExceptionInterface::ROUTE_EXP_SKIP) {
                continue;
            }
            if (is_array($result)) {
                $this->saveControllerToCache($result);
            }
            return $result;
        }
        if (($result === null || $result === RouteExceptionInterface::ROUTE_EXP_SKIP) && $pathMatched) {
            return RouteExceptionInterface::ROUTE_EXP_METHOD_NOT_ALLOWED;
        }
        return $result;
    }

    /**
     * Validates a success array and stores the action name and routeInfo on this Router.
     * The class must be an instantiable Controller subclass with a public non-static action method.
     * An empty method name becomes run. Returns null and sets lastError when validation fails.
     *
     * @return class-string|null Controller class name, or null when the recipe is invalid.
     */
    private function getControllerFromResult(array $result): ?string {
        $this->lastError = "";
        $class = $result['controller'] ?? null;
        $method = $result['method'] ?? null;
        $info = $result['routeInfo'] ?? null;
        if (!is_string($class) || !is_string($method) || !is_array($info)) {
            $this->lastError = 'Invalid handle() success array';
            return null;
        }
        if ($method === '') {
            $method = 'run';
        }
        if (!class_exists($class) || !is_a($class, Controller::class, true)) {
            $this->lastError = "Class '$class' is not a Controller!";
            return null;
        }
        $ref = new \ReflectionClass($class);
        if (!$ref->isInstantiable()) {
            $this->lastError = "Class '$class' is not a Controller!";
            return null;
        }
        if (!$ref->hasMethod($method) || !$ref->getMethod($method)->isPublic() || $ref->getMethod($method)->isStatic()) {
            $this->lastError = 'Missing public action method: ' . $class . '::' . $method;
            return null;
        }

        $this->action = $method;
        $this->routeInfo = $info;
        return $class;
    }

}
