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
     * Stores MeowBase, the routed hop list, and the current Request and Response.
     * Marks those properties write-protected and uses InvalidArgumentException for ErrorCtrl.
     *
     * @param array<int|string, mixed> $routeInfo Hop list from Router::route()
     */
    public function __construct(MeowBase $meow, array $routeInfo = []) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'routeInfo', 'model', 'view', 'request', 'response']);
        $this->meow = $meow;
        $this->routeInfo = $routeInfo;
        $this->request = $meow->request;
        $this->response = $meow->response;
        $this->exceptionClass = InvalidArgumentException::class;
        $this->useException = true;
    }

    /**
     * Returns a named route parameter from the hop list, searching from the last hop backward.
     * A single hop stored as an associative array with a params key is treated as a one-element list.
     *
     * @param string $name Parameter name captured by the route.
     * @param mixed $default Value returned when no hop has that parameter.
     * @return mixed The parameter value, or $default.
     */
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
     * Returns the Request bound to this controller, or null in a CLI process.
     *
     * @return Request|null The current request.
     */
    public function request(): ?Request {
        return $this->request;
    }

    /**
     * Stores one model under $name. The default name is "default".
     *
     * @param Model $model Model to keep on this controller.
     * @param string $name Key used by model().
     */
    public function setModel(Model $model, string $name = 'default'): void {
        $this->addModel($model, $name);
    }

    /**
     * Returns a model previously stored with setModel() or addModel().
     * A null name returns the only stored model, or the model named "default".
     *
     * @param string|null $name Model key, or null to pick the single model or "default".
     * @return Model The stored model.
     */
    public function model(?string $name = null): Model {
        if ($name === null) {
            if (count($this->model) === 1) {
                $only = reset($this->model);
                if ($only instanceof Model) {
                    return $only;
                }
            }
            $name = 'default';
        }
        $model = $this->model[$name] ?? null;
        if (!$model instanceof Model) {
            $this->lastError = 'Model is not set';
            $this->throwException($this->lastError, self::ERR_MODEL_NOT_FOUND);
        }
        return $model;
    }

    /**
     * Returns the session CSRF token, creating one when the session has none.
     *
     * @return string Token to place in a form or a request header.
     */
    public function csrfToken(): string {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $token = $_SESSION['meow_csrf'] ?? '';
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $_SESSION['meow_csrf'] = $token;
        }
        return $token;
    }

    /**
     * Returns a hidden input that submits the CSRF token as _csrf.
     *
     * @return string HTML for one hidden field.
     */
    public function csrfField(): string {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars($this->csrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    }

    /**
     * Returns true when the posted _csrf field, or the X-CSRF-Token header, matches the session token.
     *
     * @return bool True when the submitted token matches.
     */
    public function csrfValid(): bool {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $session = $_SESSION['meow_csrf'] ?? '';
        $sent = $_POST['_csrf'] ?? '';
        if ((!is_string($sent) || $sent === '') && $this->request !== null) {
            $header = $this->request->info['X-CSRF-Token'] ?? $this->request->info['x-csrf-token'] ?? '';
            $sent = is_string($header) ? $header : '';
        }
        return is_string($session) && $session !== '' && is_string($sent) && hash_equals($session, $sent);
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
            $name = array_search($model, $this->model, true);
            if ($name !== false) {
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

    /**
     * Returns the current view, creating a default PHP View bound to MeowBase when none is set.
     *
     * @return ViewInterface The view used by render().
     */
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

    /**
     * Returns the controller Response, falling back to MeowBase's response or a new Response.
     * Stores the chosen object on $this->response.
     *
     * @return Response The response that actions should fill.
     */
    protected function response(): Response {
        if (!$this->response instanceof Response) {
            $this->response = $this->meow->response instanceof Response
                ? $this->meow->response
                : new Response($this->meow);
        }
        return $this->response;
    }

    /**
     * Renders the view with $data and an optional template name, then writes a non-null body onto the Response.
     * Returns that Response without sending it.
     *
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

    /**
     * Sets the Response to JSON-encode $data, applies the HTTP status, and returns the Response without sending.
     *
     * @param mixed $data Payload stored as the response body; send() will json_encode it.
     * @param int $status HTTP status code.
     * @return Response The mutated response.
     */
    public function json(mixed $data, int $status = 200): Response {
        $response = $this->response();
        $response->outputType = Response::TYPE_JSON_ENCODE;
        $response->statusCode = $status;
        $this->assignContent($response, $data);
        return $response;
    }

    /**
     * Sets the Response to a redirect toward $url with the given status and returns it without sending.
     *
     * @param string $url Target URL stored as the response body for the Location header.
     * @param int $status HTTP redirect status; defaults to 302.
     * @return Response The mutated response.
     */
    public function redirect(string $url, int $status = 302): Response {
        $response = $this->response();
        $response->outputType = Response::TYPE_REDIRECT;
        $response->statusCode = $status;
        $this->assignContent($response, $url);
        return $response;
    }

    // content is protected. Set it here so json(), redirect(), and render() share one write.
    /**
     * Writes $content onto the protected Response::$content property via reflection.
     *
     * @param Response $response Response whose body is replaced.
     * @param mixed $content New body value.
     */
    protected function assignContent(Response $response, mixed $content): void {
        $property = new ReflectionProperty(Response::class, 'content');
        $property->setValue($response, $content);
    }

}
