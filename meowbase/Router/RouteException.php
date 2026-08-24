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
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Model\ModelExceptionPageNotFound;
use Paheon\MeowBase2\SysLog\SysLog;

class RouteException {

    use PropertyCtrl;
    use ErrorCtrl;

    public      const   ROUTE_EXP_OK              = 0;
    public      const   ROUTE_EXP_UNKNOWN         = 1;
    public      const   ROUTE_EXP_NOT_FOUND       = 2;
    public      const   ROUTE_EXP_REDIRECT        = 3;
    public      const   ROUTE_EXP_PROHITBITED     = 4;
    public      const   ROUTE_EXP_ERROR           = 5;

    protected   int     $currentExceptionCode = self::ROUTE_EXP_OK;
    protected   MeowBase    $meow;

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

    public function handleException(int $exception): ?Model {
        $this->lastError = "";
        $this->currentExceptionCode = $exception;
        $exceptionHandler = $this->exceptionList[$this->currentExceptionCode] ?? self::ROUTE_EXP_UNKNOWN;

        $model = null;
        $expHandlerFound = false;
        if (is_string($exceptionHandler) && method_exists($this, $exceptionHandler)) {
            // Call exception handler method directly //
            $model = call_user_func_array([$this, $exceptionHandler], []);
            $expHandlerFound = true;
        } else if (is_callable($exceptionHandler)) {
            // Call exception handler function //
            $model = call_user_func_array($exceptionHandler, [ "exception" => $this ]);
            $expHandlerFound = true;
        } 

        // Exception not found! //
        if (!$expHandlerFound) {
            $this->lastError = "Exception handler for exception code:$exception not found!";
            $this->meow->log->sysLogContext(__METHOD__." - ".$this->lastError, [ $exception => $exceptionHandler ], SysLog::WARNING);  
            $this->meow->throwException($this->lastError, 1);
        }
        return $model;
    }

    public function notFound(): ?Model {
        //$model =new ModelExceptionPageNotFound($this->meow);
        $model = new Model($this->meow);
        return $model;
    }

    public function redirect(): ?Model {
        $model = new Model($this->meow);
        return $model;
    }

    public function prohibited(): ?Model {
        $model = new Model($this->meow);
        return $model;
    }

    public function error(): ?Model {
        $model = new Model($this->meow);
        return $model;
    }

    public function unknown(): ?Model {
        $model = new Model($this->meow);
        return $model;
    }

}