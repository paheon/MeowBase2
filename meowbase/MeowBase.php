<?php
/**
 * MeowBase.php - Framework hub: bootstrap, events, and web lifecycle
 *
 * Central object after Container resolution. Constructor loads Config, attaches
 * SysLog and Profiler, and (when webAccess is true) creates Request, Router, and
 * Response. CLI defaults webAccess to false. webRun() starts output buffering, fires
 * onBeforeRouting, calls Router::route() (cache is inside route()), then fires
 * onAfterRouting, instantiates the Controller with routeInfo, runs the named action,
 * and response->send() (with onBefore/After Controller and Response events when
 * registered). Uses PropertyCtrl, ErrorCtrl, and EventList. clearAllCache() drops
 * MeowBase and Router cache tags.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
namespace Paheon\MeowBase2;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Profiler\ProfilerInterface;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\EventList;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\SecurityHeaders;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Cache\Cache;

class MeowBase {

    // Constants //
    const     CACHE_TAG = "MEOWBASE2";

    // traits //
    use PropertyCtrl;
    use ErrorCtrl;
    use EventList;

    // Properties //
    protected   bool                $devMode = false;            // Development Mode
    protected   bool                $webAccess = false;          // Web Access
    // Basic Objects //
    protected   Container           $container;                  // Container Object
    protected   Config              $config;                     // MeowBase Configuration
    protected   ProfilerInterface   $profiler;                   // Profiler Object
    protected   SysLog              $log;                        // System Logger Object

    protected   ?Cache              $cache = null;               // Cache Object

    // HTML related Objects (For HTML only)//
    protected   ?Request		    $request = null;	         // Request Object
    protected   ?Router             $router = null;              // Router Object
    protected   ?Controller         $controller = null;          // Controller Object
    protected   ?string             $action = null;              // Controller action method name
    protected   ?Response           $response = null;            // Response Object
    //protected   ?RouteException     $routeException = null;     // Route Exception Handler Object
    //protected   HTML                $HTML;                      // HTML Object



    /**
     * Bootstraps Config, starts a PHP session, and resolves SysLog and Profiler from the container.
     * When web access is on, also creates Request, Response, and Router. CLI starts a named session
     * and leaves those web objects unset unless $webAccess is forced true.
     *
     * @param bool|null $webAccess null = init when not CLI; true/false forces for tests
     */
    public function __construct(Container $container, Config $config, array $localConfig = [], ?bool $webAccess = null) {
        $startTime = microtime(true);

        // controller / action stay writable — webRun() assigns them after route()
        $this->denyWrite = array_merge($this->denyWrite, [ 'container', 'config', 'profiler', 'log', 'request', 'router', 'response', 'webAccess' ]);
        $this->webAccess = $webAccess ?? (PHP_SAPI != 'cli');

        // Set config //
        $this->config = $config;
        $this->config->initialize($localConfig['configName'] ?? null, $localConfig['meowDocRoot'] ?? null, $localConfig['meowDataPath'] ?? null, $localConfig['meowAppPath'] ?? null);
        $this->config->loadConfig($localConfig['checkUpdate'] ?? true);

        // CLI session //
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (PHP_SAPI == 'cli') {
                session_id($this->config->data['MeowBase']['cliSessionID'] ?? "meow20260903001");
            }
            session_start();
        }

        // Set container //
        $this->container = $container;
        $this->container->invalidateServiceEntries();

        // Set system logger //
        $this->log = $this->container->get(SysLog::class);

        // Set profiler //
        $this->profiler = $this->container->get(ProfilerInterface::class);
        $this->profiler->record("MeowBase constructor start", "MeowBase", $startTime);

        // Set Web related objects (Not for CLI) //
        // Router / Response / Model need MeowBase — must not resolve via container while
        // MeowBase is still being constructed (circular: MeowBase -> Router -> MeowBase).
        if ($this->webAccess) {
            $this->request = $this->container->get(Request::class);
            $trusted = $this->config->data['Router']['trustedProxies'] ?? [];
            if (!is_array($trusted)) {
                $trusted = [];
            }
            $this->request->applyTrustedProxies(array_values(array_map('strval', $trusted)));
            $this->response = new Response($this);
            $this->router = new Router($this, $this->config->data['Router'] ?? []);
            //$this->HTML = $this->container->get(HTML::class);
        }

        $this->profiler->record("MeowBase constructor completed", "MeowBase");
        //$this->log->sysLog(__METHOD__." - MeowBase constructor completed", SysLog::DEBUG);
    }

    // Get cache //
    /**
     * Returns the Cache service, resolving it from the container on first use.
     * Stores the instance on this object so later calls reuse the same Cache.
     *
     * @return Cache|null The shared Cache, or null if the container cannot provide one.
     */
    public function getCache() : ?Cache {
        if ($this->cache === null) {
            $this->cache = $this->container->get(Cache::class);
        }
        return $this->cache;
    }

    // Register cache object //
    /**
     * Ensures a Cache instance is stored on this object and returns it.
     * When $cache is null, resolves Cache from the container. A non-null argument is ignored
     * and is not assigned; the existing stored instance is returned.
     *
     * @param Cache|null $cache Unused when non-null; null triggers container resolution.
     * @return Cache|null The Cache currently stored on this object.
     */
    public function registerCache(?Cache $cache=null) : ?Cache {
        if ($cache === null) {
            $this->cache = $this->container->get(Cache::class);
        }
        return $this->cache;
    }

    // Clear all cache //
    /**
     * Deletes cached items tagged for MeowBase and the Router.
     * Resolves Cache from the container if it has not been loaded yet, and writes a debug log line.
     *
     * @return bool|null True when tagged items were deleted, or null/false from the cache backend.
     */
    public function clearAllCache() : ?bool {
        $tags = [ self::CACHE_TAG, Router::CACHE_TAG ];
        $this->log->sysLog(__METHOD__." - Clearing all cache", SysLog::DEBUG);
        if ($this->cache === null) {
            $this->cache = $this->container->get(Cache::class);
        }
        return $this->cache->delItemByTag($tags);
    }

    // Run ! // 
    /**
     * Runs one web request: optional output buffering, routing, controller action, then Response::send().
     * Fires onBefore/onAfter events around routing, the controller, and the response when those events exist.
     * Applies security headers before send(). Stops early if routing returns no controller recipe.
     * The controller action's return value replaces $this->response when the named method exists.
     */
    public function webRun() {
        $this->lastError = "";

        // Output buffer control //
        $this->profiler->record("Meow Run Begin", "MeowRun");
        $enableOutputBuffer = $this->config->data['MeowBase']['outputBuffer'] ?? true;
        if ($enableOutputBuffer) {
            ob_start();
        }
        $this->profiler->record("Enable output buffer", "MeowRun");

        // Routing //
        if ($this->triggerEvent("onBeforeRouting", $this)) {
            $this->profiler->record("onBeforeRouting event completed", "MeowRun");
        }
        $this->profiler->record("Routing begin", "MeowRun");
        $controllerInfo = $this->router->route();
        if (!$controllerInfo) {
            // Error occured, stop the run //
            $this->log->sysLog(__METHOD__ . ' - Error occured: system terminate!', SysLog::ERROR);
            $this->profiler->record("Error occured, stop the run", "MeowRun");
            return;
        }
        $this->profiler->record("Routing completed", "MeowRun");
        if ($this->triggerEvent("onAfterRouting", $this)) {
            $this->profiler->record("onAfterRouting event completed", "MeowRun");
        }

        // Run Controller //
        if ($this->triggerEvent("onBeforeController", $this)) {
            $this->profiler->record("onBeforeController event completed", "MeowRun");
        }
        $this->profiler->record("Controller preparation Begin", "MeowRun");
        $controller = $controllerInfo['controller'] ?? null;
        $action = $controllerInfo['action'] ?? '';
        $routeInfo = $controllerInfo['routeInfo'] ?? [];
        $this->action = is_string($action) ? $action : '';
        if (is_string($controller) && class_exists($controller)) {
            $this->controller = new $controller($this, is_array($routeInfo) ? $routeInfo : []);
            if ($this->action !== '' && method_exists($this->controller, $this->action)) {
                $this->profiler->record("Controller running begin", "MeowRun");
                $this->response = $this->controller->{$this->action}();
            }
        }
        $this->profiler->record("Controller running completed", "MeowRun");
        if ($this->triggerEvent("onAfterController", $this)) {
            $this->profiler->record("onAfterController event completed", "MeowRun");
        }

        // Process Response //
        if ($this->hasEvent("onBeforeResponse")) {
            $this->triggerEvent("onBeforeResponse", $this);
            $this->profiler->record("onBeforeResponse event completed", "MeowRun");
        }
        if ($this->response) {
            SecurityHeaders::apply(
                $this->response,
                is_array($this->config->data['Router']['securityHeaders'] ?? null)
                    ? $this->config->data['Router']['securityHeaders']
                    : []
            );
            $this->response->send();
            $this->profiler->record("Response sent", "MeowRun");
        }
        if ($this->hasEvent("onAfterResponse")) {
            $this->triggerEvent("onAfterResponse", $this);
            $this->profiler->record("onAfterResponse event completed", "MeowRun");
        }

        // End output buffer //
        if (ob_get_level() > 0) {
            ob_end_flush();
        }
        $this->profiler->record("Meow Run End, flush output buffer", "MeowRun");
    }
}    


