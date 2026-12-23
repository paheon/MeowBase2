<?php
/**
 * ExceptionController.php - Default controller for routing exceptions
 *
 * Public action names match RouteException::$exceptionList (notFound, redirect,
 * prohibited, error, unknown, rateLimit, unauthorized, methodNotAllowed,
 * payloadTooLarge, unsupportedMedia, preflight). MeowBase::webRun() instantiates
 * this class and calls the mapped action. Each action fills the response and
 * returns it. Actions do not call send().
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Controller
 */
namespace Paheon\MeowBase2\Controller;

use Paheon\MeowBase2\HTML\Response;

class ExceptionController extends Controller {

    /**
     * Prepares a 404 Not Found response, using JSON or the 404.html chunk when available.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function notFound(): ?Response {
        return $this->prepare(404, 'Not Found', 'not_found', '404.html');
    }

    /**
     * Redirects to $url, or prepares a 302 response with an empty body when $url is empty.
     *
     * @param string $url Target URL; empty skips the Location redirect.
     * @param int $status HTTP redirect status used when $url is non-empty.
     * @return Response The filled response; does not send it.
     */
    public function redirect(string $url = '', int $status = 302): Response {
        if ($url === '') {
            return $this->prepare(302, 'Redirect', 'redirect', '');
        }
        return parent::redirect($url, $status);
    }

    /**
     * Prepares a 403 Forbidden response, using JSON or the 403.html chunk when available.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function prohibited(): ?Response {
        return $this->prepare(403, 'Forbidden', 'forbidden', '403.html');
    }

    /**
     * Prepares a 500 Internal Server Error response, using JSON or the 500.html chunk when available.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function error(): ?Response {
        return $this->prepare(500, 'Internal Server Error', 'error', '500.html');
    }

    /**
     * Handles an unrecognized routing exception by delegating to error() (HTTP 500).
     *
     * @return Response|null The filled response; does not send it.
     */
    public function unknown(): ?Response {
        return $this->error();
    }

    /**
     * Prepares a 429 Too Many Requests response and sets Retry-After from the Router rate-limit window when missing.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function rateLimit(): ?Response {
        $response = $this->prepare(429, 'Too Many Requests', 'too_many_requests', '429.html');
        $window = (string) ($this->meow->config->data['Router']['ratelimit']['window'] ?? 3);
        $header = $response->header;
        if (!isset($header['Retry-After'])) {
            $header['Retry-After'] = $window;
            $response->header = $header;
        }
        return $response;
    }

    /**
     * Prepares a 401 Unauthorized response, using JSON or the 401.html chunk when available.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function unauthorized(): ?Response {
        return $this->prepare(401, 'Unauthorized', 'unauthorized', '401.html');
    }

    /**
     * Prepares a 405 Method Not Allowed response, using JSON or the 405.html chunk when available.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function methodNotAllowed(): ?Response {
        return $this->prepare(405, 'Method Not Allowed', 'method_not_allowed', '405.html');
    }

    /**
     * Prepares a 413 Payload Too Large response, using JSON or the 413.html chunk when available.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function payloadTooLarge(): ?Response {
        return $this->prepare(413, 'Payload Too Large', 'payload_too_large', '413.html');
    }

    /**
     * Prepares a 415 Unsupported Media Type response, using JSON or the 415.html chunk when available.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function unsupportedMedia(): ?Response {
        return $this->prepare(415, 'Unsupported Media Type', 'unsupported_media', '415.html');
    }

    /**
     * Prepares a 204 No Content response with an empty body, used for CORS preflight.
     *
     * @return Response|null The filled response; does not send it.
     */
    public function preflight(): ?Response {
        return $this->prepare(204, 'No Content', 'preflight', '');
    }

    /**
     * Fills the shared Response with status, reason, and either JSON, an HTML chunk, or an empty 204 body.
     * Throws RuntimeException when the Response object is missing. Does not send the response.
     *
     * @param int $status HTTP status code.
     * @param string $reason Status reason phrase.
     * @param string $error Machine-readable error key used in JSON bodies.
     * @param string $htmlFile Filename under chunk/def-exception/, or empty to skip the file.
     * @return Response The filled response.
     */
    protected function prepare(int $status, string $reason, string $error, string $htmlFile): Response {
        $response = $this->response;
        if ($response === null) {
            $this->lastError = 'Response object not found';
            $this->throwException($this->lastError, self::ERR_RESPONSE_NOT_FOUND);
            throw new \RuntimeException($this->lastError, self::ERR_RESPONSE_NOT_FOUND);
        }
        $response->statusCode = $status;
        $response->statusCodeMessage = $reason;
        if ($status === 204) {
            $this->assignContent($response, '');
            return $response;
        }
        if ($this->wantsJson()) {
            $response->outputType = Response::TYPE_JSON_ENCODE;
            $this->assignContent($response, ['error' => $error, 'status' => $status]);
            return $response;
        }
        $body = '';
        if ($htmlFile !== '') {
            $file = MEOWBASE_APP_PATH . '/chunk/def-exception/' . $htmlFile;
            $loaded = is_file($file) ? file_get_contents($file) : false;
            $body = $loaded === false ? '' : $loaded;
        }
        $this->assignContent($response, $body);
        return $response;
    }

    /**
     * Returns true when the request path is under the configured API prefix or Accept includes application/json.
     *
     * @return bool True when the exception body should be JSON.
     */
    private function wantsJson(): bool {
        $request = $this->meow->request;
        $path = $request !== null ? $request->getPath() : '';
        $prefix = (string) ($this->meow->config->data['Router']['apiPrefix'] ?? '/api');
        $prefix = rtrim($prefix, '/');
        if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
            return true;
        }
        $accept = (string) ($request !== null ? ($request->info['Accept'] ?? '') : '');
        return str_contains($accept, 'application/json');
    }
}
