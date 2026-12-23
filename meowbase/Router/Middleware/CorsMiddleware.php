<?php
/**
 * CorsMiddleware.php - Allow listed origins and answer CORS preflight
 *
 * An empty origin list returns SKIP and writes no CORS headers. A listed
 * Origin is echoed with Vary. OPTIONS then stops the chain with
 * ROUTE_EXP_PREFLIGHT. Any other Origin returns ROUTE_EXP_PROHITBITED.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Middleware
 */
namespace Paheon\MeowBase2\Router\Middleware;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware as RouteMiddleware;
use Paheon\MeowBase2\Router\RouteExceptionInterface;

class CorsMiddleware extends RouteMiddleware {

    /** @var list<string> */
    protected array $origins;

    /** @var list<string> */
    protected array $methods;

    /** @var list<string> */
    protected array $headers;

    /**
     * Stores the allowed CORS origins, methods, and headers. Does not take a next-hop link.
     * Those lists are write-protected after construction.
     *
     * @param list<string> $origins
     * @param list<string> $methods
     * @param list<string> $headers
     */
    public function __construct(MeowBase $meow, array $origins, array $methods, array $headers) {
        parent::__construct($meow);
        $this->denyWrite = array_merge($this->denyWrite, ['origins', 'methods', 'headers']);
        $this->origins = array_values($origins);
        $this->methods = array_values($methods);
        $this->headers = array_values($headers);
    }

    /**
     * Applies CORS rules for the current Origin and method.
     * An empty origin list returns SKIP with no headers. A disallowed Origin returns PROHIBITED.
     * Allowed OPTIONS writes preflight headers and returns PREFLIGHT. Other allowed requests write Allow-Origin and SKIP.
     *
     * @param string $relUrl Unused remaining path.
     * @return int ROUTE_EXP_SKIP, ROUTE_EXP_PROHITBITED, or ROUTE_EXP_PREFLIGHT.
     */
    public function handle(string $relUrl = ''): int|array {
        if ($this->origins === []) {
            return RouteExceptionInterface::ROUTE_EXP_SKIP;
        }

        $origin = $this->requestOrigin();
        $allowed = $origin !== '' && in_array($origin, $this->origins, true);
        if ($origin !== '' && !$allowed) {
            return RouteExceptionInterface::ROUTE_EXP_PROHITBITED;
        }

        $method = $this->requestMethod();
        if ($method === 'OPTIONS') {
            if (!$allowed) {
                return RouteExceptionInterface::ROUTE_EXP_PROHITBITED;
            }
            $this->writeCorsHeaders($origin, true);
            return RouteExceptionInterface::ROUTE_EXP_PREFLIGHT;
        }

        if ($allowed) {
            $this->writeCorsHeaders($origin, false);
        }
        return RouteExceptionInterface::ROUTE_EXP_SKIP;
    }

    /**
     * Reads Origin from the Request info map, then from HTTP_ORIGIN.
     *
     * @return string Trimmed Origin header, or an empty string when absent.
     */
    private function requestOrigin(): string {
        $request = $this->meow->request ?? null;
        $origin = '';
        if ($request !== null) {
            $origin = trim((string) ($request->info['Origin'] ?? ''));
        }
        if ($origin === '') {
            $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        }
        return $origin;
    }

    /**
     * Reads the HTTP method from the Request info map, then from REQUEST_METHOD, uppercased.
     *
     * @return string Uppercase method name, or empty when unknown.
     */
    private function requestMethod(): string {
        $request = $this->meow->request ?? null;
        $method = '';
        if ($request !== null) {
            $method = trim((string) ($request->info['Method'] ?? ''));
        }
        if ($method === '') {
            $method = trim((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
        }
        return strtoupper($method);
    }

    /**
     * Writes Access-Control-Allow-Origin and Vary: Origin onto the MeowBase Response.
     * Preflight also sets Allow-Methods and Allow-Headers. Does nothing when Response is missing. Does not send headers yet.
     *
     * @param string $origin Allowed Origin value to echo.
     * @param bool $preflight True to include method and header allow lists.
     */
    private function writeCorsHeaders(string $origin, bool $preflight): void {
        $response = $this->meow->response ?? null;
        if ($response === null) {
            return;
        }
        $header = $response->header;
        $header['Access-Control-Allow-Origin'] = $origin;
        $header['Vary'] = 'Origin';
        if ($preflight) {
            $header['Access-Control-Allow-Methods'] = implode(', ', $this->methods);
            $header['Access-Control-Allow-Headers'] = implode(', ', $this->headers);
        }
        $response->header = $header;
    }
}
