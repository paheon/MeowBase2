<?php
/**
 * RouteException.php - Fallback controller recipe when routing fails
 *
 * Maps routing failures (no match, handler exception) to a success-shaped array
 * {controller, method, routeInfo} so MeowBase::webRun() can instantiate
 * ExceptionController and call notFound / redirect / prohibited / error / unknown / rateLimit /
 * unauthorized / methodNotAllowed / payloadTooLarge / unsupportedMedia / preflight.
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
use Paheon\MeowBase2\Controller\ExceptionController;

class RouteException implements RouteExceptionInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected   MeowBase    $meow;

    protected   string  $controllerClass = ExceptionController::class;
    protected   int     $currentExceptionCode = self::ROUTE_EXP_SKIP;
    protected   array   $exceptionList = [
        self::ROUTE_EXP_NOT_FOUND   => "notFound",
        self::ROUTE_EXP_REDIRECT    => "redirect",
        self::ROUTE_EXP_PROHITBITED => "prohibited",
        self::ROUTE_EXP_ERROR       => "error",
        self::ROUTE_EXP_UNKNOWN     => "unknown",
        self::ROUTE_EXP_RATE_LIMIT  => "rateLimit",
        self::ROUTE_EXP_UNAUTHORIZED => "unauthorized",
        self::ROUTE_EXP_METHOD_NOT_ALLOWED => "methodNotAllowed",
        self::ROUTE_EXP_PAYLOAD_TOO_LARGE => "payloadTooLarge",
        self::ROUTE_EXP_UNSUPPORTED_MEDIA => "unsupportedMedia",
        self::ROUTE_EXP_PREFLIGHT => "preflight",
    ];

    /**
     * Stores MeowBase, the fallback controller class, and a merged exception-code-to-action map.
     * Caller-supplied $exceptionList entries override the defaults. exceptionList is write-protected.
     *
     * @param MeowBase $meow Framework hub used for logging.
     * @param string $controllerClass Controller instantiated for routing failures.
     * @param array<int, string> $exceptionList Extra or overriding code-to-action names.
     */
    public function __construct(MeowBase $meow, string $controllerClass = ExceptionController::class, array $exceptionList = []) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'exceptionList' ]);
        $this->meow = $meow;
        $this->exceptionList = $exceptionList + $this->exceptionList;
        $this->controllerClass = $controllerClass;
    }

    /**
     * Maps a ROUTE_EXP_* code to a success-shaped recipe for the exception controller and the matching action name.
     * Unknown or empty action names fall back to unknown. Logs the recipe at debug level. Always returns an array.
     *
     * @param int $exception ROUTE_EXP_* code.
     * @param array $routeInfo Hop list copied into the recipe.
     * @return array{controller: class-string, method: string, routeInfo: array}|null Recipe for MeowBase::webRun().
     */
    public function handle(int $exception, array $routeInfo = []): ?array {
        $this->lastError = "";
        $this->currentExceptionCode = $exception;
        $exceptionHandler = $this->exceptionList[$this->currentExceptionCode] ?? 'unknown';
        if (!is_string($exceptionHandler) || $exceptionHandler === '') {
            $exceptionHandler = 'unknown';
        }
        $controllerInfo = [
            'controller' => $this->controllerClass,
            'method' => $exceptionHandler,
            'routeInfo' => $routeInfo,
        ];
        $this->meow->log->sysLogContext(__METHOD__." - Exception Controller is created: ", $controllerInfo, SysLog::DEBUG);
        return $controllerInfo;
    }

    /**
     * Too many requests. ExceptionController::rateLimit() answers with HTTP 429.
     */
    public function rateLimit(array $routeInfo = []): ?array {
        return $this->handle(self::ROUTE_EXP_RATE_LIMIT, $routeInfo);
    }

}
