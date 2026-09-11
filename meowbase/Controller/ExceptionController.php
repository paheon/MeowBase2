<?php
/**
 * ExceptionController.php - Default controller for routing exceptions
 *
 * Public action names match RouteException::$exceptionList (notFound, redirect,
 * prohibited, error, unknown). MeowBase::webRun() instantiates this class and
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

    public function run(): ?Response {
        // Dummp response for interface compatibility //
        return $this->meow->response;
    }

    public function notFound(): ?Response {
        $content = file_get_contents(MEOWBASE_APP_PATH . 'chunk/def-exception/404.html');
        $this->meow->response->send([], $content, 404, 'Not Found');
        return $this->meow->response;
    }

    public function redirect(): ?Response {
        $content = file_get_contents(MEOWBASE_APP_PATH . 'chunk/def-exception/302.html');
        $this->meow->response->send([], $content, 302, 'Redirect');
        return $this->meow->response;
    }

    public function prohibited(): ?Response {
        $content = file_get_contents(MEOWBASE_APP_PATH . 'chunk/def-exception/403.html');
        $this->meow->response->send([], $content, 403, 'Forbidden');
        return $this->meow->response;
    }

    public function error(): ?Response {
        $content = file_get_contents(MEOWBASE_APP_PATH . 'chunk/def-exception/500.html');
        $this->meow->response->send([], $content, 500, 'Internal Server Error');
        return $this->meow->response;
    }

    public function unknown(): ?Response {
        return $this->error();
    }
}
