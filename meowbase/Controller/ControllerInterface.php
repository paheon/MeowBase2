<?php
/**
 * ControllerInterface.php - Controller interface
 *
 * 
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\CachedDB
 */
namespace Paheon\MeowBase2\Controller;

interface ControllerInterface {

    public function run(): Response;

    public function registerModel(array|Model $model): void;

    public function registerView(array|View $view): void;

    public function registerEvent(string $event, callable $callback): void;

    public function registerEvent(string $event, callable $callback): void;
}
