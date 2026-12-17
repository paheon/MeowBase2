<?php
/**
 * Controller.php - MVC controller base
 *
 * Holds the routed request, an optional Model, and a View. Action methods
 * return a Response. render() fills that response from the view. json() and
 * redirect() set the response type. run() fires onControllerRunBegin /
 * onControllerRunEnd and renders an empty view.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Controller
 */
namespace Paheon\MeowBase2\Controller;

use InvalidArgumentException;
use Paheon\MeowBase2\HTML\Request;
use ReflectionProperty;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\View\View;
use Paheon\MeowBase2\View\ViewInterface;

class Controller implements ControllerInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_MODEL_NAME = 1;
    public const ERR_MODEL_NOT_FOUND = 2;
    public const ERR_RESPONSE_NOT_FOUND = 3;

    protected MeowBase $meow;

    /** @var array<int|string, mixed> */
    protected array $routeInfo = [];
    protected array $model = [];
    protected ?Request $request = null;
    protected ?Response $response = null;
    protected ?ViewInterface $view = null;

    /**
     * @param array<int|string, mixed> $routeInfo Hop list from Router::route()
     */
    public function __construct(MeowBase $meow, array $routeInfo = []) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'routeInfo', 'model', 'view', 'request', 'response']);
        $this->meow = $meow;
        $this->routeInfo = $routeInfo;
        $this->request = $meow->request;
        $this->response = $meow->response;
        $this->exceptionClass = InvalidArgumentException::class;
    }

    public function param(string $name, mixed $default = null): mixed {
        $hops = $this->routeInfo;
        if (isset($hops['params']) && is_array($hops['params'])) {
            $hops = [$hops];
        }
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $hop = $hops[$i] ?? null;
            if (!is_array($hop)) {
                continue;
            }
            $params = $hop['params'] ?? null;
            if (is_array($params) && array_key_exists($name, $params)) {
                return $params[$name];
            }
        }
        return $default;
    }

    /**
     * Add a model to the controller
     * @param Model|array $model
     * @param string $name
     */
    public function addModel(Model|array $model, string $name = ''): void {
        $lastError = "";
        if (is_array($model)) {
            $this->model = array_merge($this->model, $model);
        } else {
            if ($name) {
                $this->model[$name] = $model;
            } else {
                $this->lastError = "Model name is required for single model";
                $this->throwException($this->lastError, self::ERR_MODEL_NAME);
            }
        }
    }

    /**
     * Delete a model from the controller
     * @param Model $model
     */
    public function delModel(Model|string $model): void {
        $lastError = "";
        if (is_string($model)) {
            if (isset($this->model[$model])) {
                unset($this->model[$model]);
            } else {
                $this->lastError = "Model '$model' not found";
                $this->throwException($this->lastError, self::ERR_MODEL_NOT_FOUND);
            }
        } else {
            $name = array_search($model, $this->model);
            if ($delModel !== false) {
                unset($this->model[$name]);
            } else {
                $this->lastError = "Model is not existing in the controller";
                $this->throwException($this->lastError, self::ERR_MODEL_NOT_FOUND);
            }
        }
    }

    /**
     * Set the view for the controller
     * @param View|ViewInterface $view
     */
    public function setView(ViewInterface $view): void {
        $this->view = $view;
    }

    public function view(): ViewInterface {
        return $this->view ??= new View($this->meow);
    }

    /**
     * Default action used by a route that names Controller::run.
     * Fires the controller events and renders the view with no template.
     */
    public function run(): Response {
        $this->meow->triggerEvent('onControllerRunBegin', $this);
        $response = $this->render();
        $this->meow->triggerEvent('onControllerRunEnd', $this);
        return $response;
    }

    protected function response(): Response {
        if (!$this->response instanceof Response) {
            $this->response = $this->meow->response instanceof Response
                ? $this->meow->response
                : new Response($this->meow);
        }
        return $this->response;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(array $data = [], ?string $template = null): Response {
        $body = $this->view()->render($data, $template);
        $response = $this->response();
        if ($body !== null) {
            $this->assignContent($response, $body);
        }
        return $response;
    }

    public function json(mixed $data, int $status = 200): Response {
        $response = $this->response();
        $response->outputType = Response::TYPE_JSON_ENCODE;
        $response->statusCode = $status;
        $this->assignContent($response, $data);
        return $response;
    }

    public function redirect(string $url, int $status = 302): Response {
        $response = $this->response();
        $response->outputType = Response::TYPE_REDIRECT;
        $response->statusCode = $status;
        $this->assignContent($response, $url);
        return $response;
    }

    protected function assignContent(Response $response, mixed $content): void {
        $property = new ReflectionProperty(Response::class, 'content');
        $property->setValue($response, $content);
    }

}
