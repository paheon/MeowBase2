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
     * @param array<int|string, mixed> $routeInfo Hop list from Router::route()
     */
    public function __construct(MeowBase $meow, array $routeInfo = []);

    public function param(string $name, mixed $default = null): mixed;

    public function addModel(Model|array $model, string $name = ''): void;

    public function delModel(Model $model): void;

    public function setView(ViewInterface $view): void;

    public function view(): ViewInterface;

    /**
     * @param array<string, mixed> $data
     */
    public function render(array $data = [], ?string $template = null): Response;

    public function json(mixed $data, int $status = 200): Response;

    public function redirect(string $url, int $status = 302): Response;

}
