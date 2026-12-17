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

    public function notFound(): ?Response {
        return $this->prepare(404, 'Not Found', 'not_found', '404.html');
    }

    public function redirect(string $url = '', int $status = 302): Response {
        if ($url === '') {
            return $this->prepare(302, 'Redirect', 'redirect', '');
        }
        return parent::redirect($url, $status);
    }

    public function prohibited(): ?Response {
        return $this->prepare(403, 'Forbidden', 'forbidden', '403.html');
    }

    public function error(): ?Response {
        return $this->prepare(500, 'Internal Server Error', 'error', '500.html');
    }

    public function unknown(): ?Response {
        return $this->error();
    }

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

    public function unauthorized(): ?Response {
        return $this->prepare(401, 'Unauthorized', 'unauthorized', '401.html');
    }

    public function methodNotAllowed(): ?Response {
        return $this->prepare(405, 'Method Not Allowed', 'method_not_allowed', '405.html');
    }

    public function payloadTooLarge(): ?Response {
        return $this->prepare(413, 'Payload Too Large', 'payload_too_large', '413.html');
    }

    public function unsupportedMedia(): ?Response {
        return $this->prepare(415, 'Unsupported Media Type', 'unsupported_media', '415.html');
    }

    public function preflight(): ?Response {
        return $this->prepare(204, 'No Content', 'preflight', '');
    }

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
