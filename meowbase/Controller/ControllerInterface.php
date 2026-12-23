<?php
/**
 * ControllerInterface.php - MVC controller contract
 *
 * A controller receives the routed request, may use a Model and a View, and
 * returns the Response that MeowBase::webRun() sends.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Controller
 */
namespace Paheon\MeowBase2\Controller;

use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\View\ViewInterface;

interface ControllerInterface {

    public const CACHE_TAG = 'meow_controller';

    /**
     * Creates a controller bound to MeowBase and the hop list produced by routing.
     *
     * @param array<int|string, mixed> $routeInfo Hop list from Router::route()
     */
    public function __construct(MeowBase $meow, array $routeInfo = []);

    /**
     * Returns a named route parameter, or $default when the name is not present.
     *
     * @param string $name Parameter name.
     * @param mixed $default Fallback value.
     * @return mixed Parameter value or $default.
     */
    public function param(string $name, mixed $default = null): mixed;

    /**
     * Returns the Request bound to this controller, or null when there is no web request.
     *
     * @return Request|null The current request.
     */
    public function request(): ?Request;

    /**
     * Stores one model under $name.
     *
     * @param Model $model Model to keep on this controller.
     * @param string $name Key used by model().
     */
    public function setModel(Model $model, string $name = 'default'): void;

    /**
     * Returns a model stored on this controller.
     *
     * @param string|null $name Model key, or null for the single model or "default".
     * @return Model The stored model.
     */
    public function model(?string $name = null): Model;

    /**
     * Registers one named Model, or merges an array of models, onto the controller.
     *
     * @param Model|array $model A Model instance or a name-to-model map.
     * @param string $name Key used when $model is a single Model.
     */
    public function addModel(Model|array $model, string $name = ''): void;

    /**
     * Removes a Model from the controller by instance.
     *
     * @param Model $model Model instance to remove.
     */
    public function delModel(Model $model): void;

    /**
     * Replaces the view used by render().
     *
     * @param ViewInterface $view View implementation.
     */
    public function setView(ViewInterface $view): void;

    /**
     * Returns the current view, creating a default when none has been set.
     *
     * @return ViewInterface The active view.
     */
    public function view(): ViewInterface;

    /**
     * Renders a template with $data and returns the filled Response without sending it.
     *
     * @param array<string, mixed> $data
     */
    public function render(array $data = [], ?string $template = null): Response;

    /**
     * Fills the Response as JSON with $data and $status, and returns it without sending.
     *
     * @param mixed $data JSON payload.
     * @param int $status HTTP status code.
     * @return Response The mutated response.
     */
    public function json(mixed $data, int $status = 200): Response;

    /**
     * Fills the Response as a redirect to $url and returns it without sending.
     *
     * @param string $url Target URL.
     * @param int $status HTTP redirect status.
     * @return Response The mutated response.
     */
    public function redirect(string $url, int $status = 302): Response;

}
