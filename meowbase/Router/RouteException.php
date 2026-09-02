<?php
/**
 * RouteException.php - Fallback models when routing fails
 *
 * Maps routing failures (no match, handler exception) to 404 or error Models
 * so the application still has something on $meow->model.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Controller\Controller;

class RouteException implements RouteExceptionInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected   MeowBase    $meow;

    protected   int     $currentExceptionCode = self::ROUTE_EXP_SKIP;
    protected   array   $exceptionList = [
        self::ROUTE_EXP_NOT_FOUND   => "notFound",
        self::ROUTE_EXP_REDIRECT    => "redirect",
        self::ROUTE_EXP_PROHITBITED => "prohibited",
        self::ROUTE_EXP_ERROR       => "error",
        self::ROUTE_EXP_UNKNOWN     => "unknown",
    ];

    public function __construct(MeowBase $meow, array $exceptionList = []) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'exceptionList' ]);
        $this->meow = $meow;
        $this->exceptionList = array_merge($this->exceptionList, $exceptionList);
    }

    public function handleException(int $exception): ?Controller {
        $this->lastError = "";
        $this->currentExceptionCode = $exception;
        $exceptionHandler = $this->exceptionList[$this->currentExceptionCode] ?? self::ROUTE_EXP_UNKNOWN;

        $controller = null;
        $expHandlerFound = false;
        if (is_string($exceptionHandler) && method_exists($this, $exceptionHandler)) {
            // Call exception handler method directly //
            $controller = call_user_func_array([$this, $exceptionHandler], []);
            $expHandlerFound = true;
        } else if (is_callable($exceptionHandler)) {
            // Call exception handler function //
            $controller = call_user_func_array($exceptionHandler, [ "exception" => $this ]);
            $expHandlerFound = true;
        } 

        // Exception not found! //
        if (!$expHandlerFound) {
            $this->lastError = "Exception handler for exception code:$exception not found!";
            $this->meow->log->sysLogContext(__METHOD__." - ".$this->lastError, [ $exception => $exceptionHandler ], SysLog::WARNING);  
            $this->meow->throwException($this->lastError, 1);
        }
        return $controller;
    }

    // Default exception controller //
    protected function notFound(): ?Controller {
        //$model =new ModelExceptionPageNotFound($this->meow);
        $controller = new Controller($this->meow);
        return $controller;
    }

    protected function redirect(): ?Controller {
        $controller = new Controller($this->meow);
        return $controller;
    }

    protected function prohibited(): ?Controller {
        $controller = new Controller($this->meow);
        return $controller;
    }

    protected function error(): ?Controller {
        $controller = new Controller($this->meow);
        return $controller;
    }

    protected function unknown(): ?Controller {
        $controller = new Controller($this->meow);
        return $controller;
    }

}