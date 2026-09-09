<?php
/**
 * MeowBase.php - Framework hub: bootstrap, events, and web lifecycle
 *
 * Central object after Container resolution. Constructor loads Config, attaches
 * SysLog and Profiler, and (when webAccess is true) creates Request, Router, and
 * Response. CLI defaults webAccess to false. run() starts output buffering, fires
 * onBeforeRouting, resolves a Controller (route cache then Router::route()), then
 * fires onAfterRouting, runs the named controller action, and response->send() (with
 * onBefore/After Controller and Response events when registered). Uses PropertyCtrl,
 * ErrorCtrl, and EventList. clearAllCache() drops MeowBase and Router cache tags.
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
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Cache\Cache;

class MeowBase {

    // Constants //
    const     CACHE_TAG = "MEOWBASE";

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
    protected   ?Model              $model = null;               // Model Object
    protected   ?Response           $response = null;            // Response Object
    //protected   ?RouteException     $routeException = null;     // Route Exception Handler Object
    //protected   HTML                $HTML;                      // HTML Object



    /**
     * @param bool|null $webAccess null = init when not CLI; true/false forces for tests
     */
    public function __construct(Container $container, Config $config, array $localConfig = [], ?bool $webAccess = null) {
        $startTime = microtime(true);

        // model stays writable — Router assigns the resolved Model during route()
        $this->denyWrite = array_merge($this->denyWrite, [ 'container', 'config', 'profiler', 'log', 'request', 'router', 'response', 'webAccess' ]);
        $this->webAccess = $webAccess ?? (PHP_SAPI != 'cli');

        // Set config //
        $this->config = $config;
        $this->config->initialize($localConfig['configName'] ?? null, $localConfig['meowDocRoot'] ?? null, $localConfig['meowDataPath'] ?? null);
        $this->config->loadConfig($localConfig['checkUpdate'] ?? false);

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
            $this->response = new Response($this);
            $this->router = new Router($this, $this->config->data['Router'] ?? []);
            //$this->HTML = $this->container->get(HTML::class);
        }

        $this->profiler->record("MeowBase constructor completed", "MeowBase");
        //$this->log->sysLog(__METHOD__." - MeowBase constructor completed", SysLog::DEBUG);
    }

    // Clear all cache //
    public function clearAllCache() : ?bool {
        $tags = [ self::CACHE_TAG, Router::CACHE_TAG ];
        $this->log->sysLog(__METHOD__." - Clearing all cache", SysLog::DEBUG);
        if ($this->cache === null) {
            $this->cache = $this->container->get(Cache::class);
        }
        return $this->cache->delItemByTag($tags);
    }

    // Run ! // 
    public function run() {
        $lastError = null;

        // Output buffer control //
        $this->profiler->record("Meow Run Begin", "MeowRun");
        $enableOutputBuffer = $this->configTree['meow']['outputBuffer'] ?? true;
        if ($enableOutputBuffer) {
            ob_start();
        }
        $this->profiler->record("Enable output buffer", "MeowRun");

        // Routing //
        if ($this->hasEvent("onBeforeRouting")) {
            $this->triggerEvent("onBeforeRouting", $this);
            $this->profiler->record("onBeforeRouting event completed", "MeowRun");
        }
        $this->controller = $this->router->loadControllerFromCache();
        if (!$this->controller) {
            $this->controller = $this->router->route();
            $this->router->saveControllerToCache($this->controller);
            $this->profiler->record("Routing completed", "MeowRun");
        }
        if ($this->hasEvent("onAfterRouting")) {
            $this->triggerEvent("onAfterRouting", $this);
            $this->profiler->record("onAfterRouting event completed", "MeowRun");
        }

        // Run Controller //
        if ($this->hasEvent("onBeforeController")) {
            $this->triggerEvent("onBeforeController", $this);
            $this->profiler->record("onBeforeController event completed", "MeowRun");
        }
        if ($this->controller) {
            $action = $this->router->action ?? 'run';
            $this->response = $this->controller->$action();
            $this->profiler->record("Run controller completed", "MeowRun");
        }
        if ($this->hasEvent("onAfterController")) {
            $this->triggerEvent("onAfterController", $this);
            $this->profiler->record("onAfterController event completed", "MeowRun");
        }

        // Process Response //
        if ($this->hasEvent("onBeforeResponse")) {
            $this->triggerEvent("onBeforeResponse", $this);
            $this->profiler->record("onBeforeResponse event completed", "MeowRun");
        }
        if ($this->response) {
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


