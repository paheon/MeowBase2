<?php
/**
 * Router.php - First-match HTTP router to a Controller
 *
 * Walks registered RouteHandler / Middleware hops until one returns a success
 * array (early exit). Instantiates the Controller and sets action. On miss or
 * throw, RouteException supplies fallback controllers (404, error).
 * Optional route cache (Config Router.cacheEnable) is checked from MeowBase::run()
 * via loadControllerFromCache() before route(). Does not execute the controller.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\Router\MiddlewareInterface;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteHandlerInterface;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\SysLog\SysLog;

class Router {

    use PropertyCtrl;
    use ErrorCtrl;

    const       CACHE_TAG = "ROUTER";

    protected   MeowBase        $meow;                      // MeowBase Object

    // Route Handler List //
    protected   int             $routeHandlerSerial = 0;    // Route Handler Serial
    protected   array           $routeHandlerList = [];     // Route Hanlder List
    protected   ?RouteException $routeException = null;     // Route Exception Handler
    protected   array           $routeInfo = [];            // Route Information which extracted by route handler
    protected   string          $action = 'run';            // Controller action method
    protected   bool            $cacheEnable;               // Cache Enable Flag
    protected   int             $cacheExpire;               // Cache Expire Time (in seconds)
    protected   int             $expCode = RouteException::ROUTE_EXP_SKIP; // Exception Code

    // Constructor //
    public function __construct(MeowBase $meow, array $config = []) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'routeHandlerSerial', 'routeHandlerList', 'routeException', 'routeInfo', 'action', 'expCode' ]);
        $this->meow = $meow;
        $this->cacheEnable = $config['cacheEnable'] ?? true;
        $this->cacheExpire = $config['cacheExpire'] ?? 604800;
    }

    // Register Route Handler //
    public function registerRouteHandler(RouteHandlerInterface|MiddlewareInterface $handler): int {
        // Add handler to list //
        $this->routeHandlerList[$this->routeHandlerSerial] = $handler;
        return $this->routeHandlerSerial++;
    }

    public function setRouteInfo(array $info): void {
        $this->routeInfo = $info;
    }

    // Clear router cache //
    public function clearCache() : ?bool {
        return $this->cache->delItemByTag([ self::CACHE_TAG ]);
    }

    // Get Controller from cache //
    public function loadControllerFromCache() : ?Controller {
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

        // Cache hit? //
        $controller = null;
        $cacheKey = $this->meow->request->getURL();
        if ($this->meow->cache->isHit($cacheKey)) {
            $this->meow->log->sysLog(__METHOD__." - Router cache hit!", SysLog::DEBUG);
            $cacheData = $this->meow->cache->get();
            if (is_array($cacheData)) {
                $modelClass = $cacheData['modelClass'] ?? null;
                $this->routeInfo = $cacheData['routeInfo'] ?? [];
                $this->action = $cacheData['action'] ?? 'run';
                if (class_exists($modelClass)) {

                    // Create controller //
                    $controller = new $modelClass($this->meow);
                    if (!$controller instanceof Controller) {
                        $lastError = "Cannot create controller from class '$modelClass'!";
                        $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
                        $this->meow->throwException($lastError, 2);
                        return null;
                    } 

                } else {
                    $lastError = "Controller class '$modelClass' not found!";
                    $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
                    $this->meow->throwException($lastError, 1);
                }
            } else {
                $lastError = "Invalid cache data detected!";
                $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
                $this->meow->throwException($lastError, 3);
            }
        } else {
            $lastError = "Router cache miss!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::DEBUG);
        }
        return $controller;
    }

    // Save controller to cache
    public function saveControllerToCache(Controller|String $controller) : ?bool {
        
        if (!$this->cacheEnable) {
            $lastError = "Router cache disabled!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::DEBUG);
            return null;
        }

        // Lazy-init cache (same as MeowBase::clearAllCache) //
        if ($this->meow->cache === null) {
            $this->meow->cache = $this->meow->container->get(Cache::class);
        }

        // Get controller class name //
        if ($controller instanceof Controller) {
            // controller is class
            $className = get_class($controller);
        } else if ($controller) {
            // controller is string 
            $className = $controller;
        } else {
            $lastError = "Invalid controller detected!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
            $this->meow->throwException($lastError, 4);
            return null;
        }

        // Prepare dataset saved in cache //
        $data = [
            "modelClass" => $className,
            "routeInfo" => $this->routeInfo,
            "action" => $this->action,
        ];

        // Prepare cache //
        $this->meow->cache->set($data);
        $this->meow->cache->expiresAfter($this->cacheExpire);

        // Save data to cache //
        if (!$this->meow->cache->save()) {
            $lastError = "Failed to save data to cache!";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, SysLog::WARNING);
            $this->meow->throwException($lastError, 5);
            return false;
        }
        return true;
    }

    public function route() : Controller {
        $this->lastError = "";

        // onRouteBegin Event //
        $this->meow->profiler->record("Route Begin", "Router");

        // Load route exception handler //
        if (is_null($this->routeException)) {
            $this->routeException = new RouteException($this->meow);
        }
        $this->meow->profiler->record("Exception handler ready", "Router");

        $this->meow->triggerEvent("onRouteExceptionReady", $this->meow, [ "router" => $this ]);
        $this->meow->profiler->record("onRouteExceptionReady event completed", "Router");

        // Calling route handler //
        $this->meow->controller = null;
        $this->expCode = RouteException::ROUTE_EXP_SKIP;
        $this->action = 'run';
        try {
            foreach ($this->routeHandlerList as $handler) {
                $result = $handler->handle();
                if (is_array($result)) {
                    $controller = $this->controllerFromResult($result);
                    if ($controller === null) {
                        $this->expCode = RouteException::ROUTE_EXP_ERROR;
                        $this->meow->triggerEvent('onRouteException', $this->meow, ['router' => $this]);
                        $this->meow->profiler->record('onRouteException event completed', 'Router');
                        if ($this->meow->controller === null) {
                            $this->meow->controller = $this->routeException->handleException($this->expCode);
                            $this->meow->log->sysLog(
                                __METHOD__ . ' - Route default exception (code: ' . $this->expCode . '): ' . $this->lastError,
                                SysLog::WARNING
                            );
                            $this->meow->profiler->record('Default exception handler completed', 'Router');
                        }
                        break;
                    }
                    $this->meow->controller = $controller;
                    $this->meow->triggerEvent('onRouteGenController', $this->meow, ['router' => $this]);
                    $this->meow->profiler->record('onRouteGenController event completed', 'Router');
                    break;
                }
                if (is_int($result) && $result !== RouteException::ROUTE_EXP_SKIP) {
                    $this->expCode = $result;
                    $this->meow->triggerEvent('onRouteException', $this->meow, ['router' => $this]);
                    $this->meow->profiler->record('onRouteException event completed', 'Router');
                    if ($this->meow->controller === null) {
                        $this->meow->controller = $this->routeException->handleException($this->expCode);
                        $this->meow->log->sysLog(
                            __METHOD__ . ' - Route default exception (code: ' . $this->expCode . '): ' . $this->lastError,
                            SysLog::WARNING
                        );
                        $this->meow->profiler->record('Default exception handler completed', 'Router');
                    }
                    break;
                }
            }
        } catch (\Throwable $exp) {
            $this->action = 'run';
            $this->expCode = $exp->getCode();
            $this->lastError = $exp->getMessage();
            $this->meow->triggerEvent('onRouteException', $this->meow, ['router' => $this]);
            $this->meow->profiler->record('onRouteException event completed', 'Router');
            if (is_null($this->meow->controller)) {
                $this->meow->controller = $this->routeException->handleException($this->expCode);
                $this->meow->log->sysLog(
                    __METHOD__ . ' - Route default exception (code: ' . $this->expCode . '): ' . $this->lastError,
                    SysLog::WARNING
                );
                $this->meow->profiler->record('Default exception handler completed', 'Router');
            }
        }

        if (!$this->meow->controller) {
            $this->expCode = RouteException::ROUTE_EXP_NOT_FOUND;
            $this->meow->triggerEvent('onRouteNotFound', $this->meow, ['router' => $this]);
            $this->meow->profiler->record('onRouteNotFound event completed', 'Router');
            if (!$this->meow->controller) {
                $this->meow->controller = $this->routeException->handleException(RouteException::ROUTE_EXP_NOT_FOUND);
                $this->meow->log->sysLog(
                    __METHOD__ . ' - Route not found exception (code: ' . $this->expCode . '): ' . $this->lastError,
                    SysLog::WARNING
                );
                $this->meow->profiler->record('Not found exception handler completed', 'Router');
            }
        }

        // onRouteEnd Event //
        $this->meow->triggerEvent("onRouteEnd", $this->meow, [ "router" => $this ]);
        $this->meow->profiler->record("onRouteEnd event completed", "Router");

        // Save model to cache //
        $this->saveControllerToCache($this->meow->controller);

        return $this->meow->controller;
    }

    private function controllerFromResult(array $result): ?Controller {
        $class = $result['controller'] ?? null;
        $method = $result['method'] ?? 'run';
        $info = $result['routeInfo'] ?? null;
        if (!is_string($class) || !is_string($method) || !is_array($info)) {
            $this->lastError = 'Router: invalid handle() success array';
            return null;
        }
        if ($method === '') {
            $method = 'run';
        }
        if (!class_exists($class) || !is_a($class, Controller::class, true)) {
            $this->lastError = 'Router: not a Controller: ' . $class;
            return null;
        }
        $ref = new \ReflectionClass($class);
        if (!$ref->isInstantiable()) {
            $this->lastError = 'Router: not a Controller: ' . $class;
            return null;
        }
        if (!$ref->hasMethod($method) || !$ref->getMethod($method)->isPublic() || $ref->getMethod($method)->isStatic()) {
            $this->lastError = 'Router: missing public action: ' . $class . '::' . $method;
            return null;
        }
        $controller = new $class($this->meow);
        $this->setRouteInfo($info);
        $this->action = $method;
        return $controller;
    }

}
