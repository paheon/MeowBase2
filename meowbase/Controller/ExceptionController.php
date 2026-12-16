<?php
/**
 * ExceptionController.php - Default controller for routing exceptions
 *
 * Public action names match RouteException::$exceptionList (notFound, redirect,
 * prohibited, error, unknown, rateLimit). MeowBase::webRun() instantiates this class and
 * calls the mapped action.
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
        $lastError = "";
        if (!$this->response) {
            $this->lastError = "Response object not found";
            $this->throwException($this->lastError, self::ERR_RESPONSE_NOT_FOUND);
            return null;
        }
        $content = file_get_contents(MEOWBASE_APP_PATH . '/chunk/def-exception/404.html');
        $this->response->send([], $content, 404, 'Not Found');
        return $this->meow->response;
    }

    public function redirect(string $url = '', int $status = 302): Response {
        if ($url === '' && $this->response) {
            $this->response->send([], '', $status, 'Redirect');
            return $this->response;
        }
        return parent::redirect($url !== '' ? $url : '/', $status);
    }

    public function prohibited(): ?Response {
        if (!$this->response) return null;
        $content = file_get_contents(MEOWBASE_APP_PATH . '/chunk/def-exception/403.html');
        $this->response->send([], $content, 403, 'Forbidden');
        return $this->meow->response;
    }

    public function error(): ?Response {
        if (!$this->response) return null;
        $content = file_get_contents(MEOWBASE_APP_PATH . '/chunk/def-exception/500.html');
        $this->response->send([], $content, 500, 'Internal Server Error');
        return $this->meow->response;
    }

    public function unknown(): ?Response {
        return $this->error();
    }

    public function rateLimit(): ?Response {
        if (!$this->response) return null;
        $content = file_get_contents(MEOWBASE_APP_PATH . '/chunk/def-exception/429.html');
        $this->response->send([], $content, 429, 'Too Many Requests');
        return $this->meow->response;
    }
}
