<?php
/**
 * RequestConstraintMiddleware.php - Reject oversized or non-JSON bodies
 *
 * Content-Length above $maxBytes returns ROUTE_EXP_PAYLOAD_TOO_LARGE.
 * When $requireJson is true, POST, PUT, and PATCH must send
 * application/json. Other methods return ROUTE_EXP_SKIP.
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

class RequestConstraintMiddleware extends RouteMiddleware {

    protected int $maxBytes;
    protected bool $requireJson;

    /**
     * Stores the maximum Content-Length and whether POST/PUT/PATCH must send application/json.
     * maxBytes and requireJson are write-protected.
     *
     * @param MeowBase $meow Framework hub.
     * @param int $maxBytes Maximum allowed Content-Length; default 1 MiB.
     * @param bool $requireJson True to reject non-JSON bodies on POST, PUT, and PATCH.
     */
    public function __construct(MeowBase $meow, int $maxBytes = 1048576, bool $requireJson = false) {
        parent::__construct($meow);
        $this->denyWrite = array_merge($this->denyWrite, ['maxBytes', 'requireJson']);
        $this->maxBytes = $maxBytes;
        $this->requireJson = $requireJson;
    }

    /**
     * Rejects bodies whose Content-Length exceeds maxBytes with ROUTE_EXP_PAYLOAD_TOO_LARGE.
     * When requireJson is true, POST, PUT, and PATCH without application/json return ROUTE_EXP_UNSUPPORTED_MEDIA.
     * Otherwise returns ROUTE_EXP_SKIP so routing continues. Does not walk $link.
     *
     * @param string $relUrl Unused remaining path.
     * @return int A ROUTE_EXP_* code.
     */
    public function handle(string $relUrl = ''): int|array {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > $this->maxBytes) {
            return RouteExceptionInterface::ROUTE_EXP_PAYLOAD_TOO_LARGE;
        }
        if (!$this->requireJson) {
            return RouteExceptionInterface::ROUTE_EXP_SKIP;
        }

        $method = $this->requestMethod();
        if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            return RouteExceptionInterface::ROUTE_EXP_SKIP;
        }
        if ($this->mediaType() !== 'application/json') {
            return RouteExceptionInterface::ROUTE_EXP_UNSUPPORTED_MEDIA;
        }
        return RouteExceptionInterface::ROUTE_EXP_SKIP;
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
     * Returns the lowercase media type from CONTENT_TYPE, falling back to the Request Content-Type header.
     * Parameters after a semicolon are stripped.
     *
     * @return string Media type such as application/json, or empty when missing.
     */
    private function mediaType(): string {
        $raw = trim((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if ($raw === '') {
            $request = $this->meow->request ?? null;
            if ($request !== null) {
                $raw = trim((string) ($request->info['Content-Type'] ?? ''));
            }
        }
        $media = explode(';', $raw, 2)[0];
        return strtolower(trim($media));
    }
}
