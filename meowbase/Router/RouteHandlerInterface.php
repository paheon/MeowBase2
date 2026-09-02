<?php
/**
 * RouteHandlerInterface.php - Route handler contract
 *
 * handleRoute() returns a Controller on match, ROUTE_EXP_SKIP to continue,
 * or another ROUTE_EXP_* as a terminal special. sitemap() lists hookPath => dispatch.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Controller\Controller;

interface RouteHandlerInterface {

    public function handleRoute(): int|Controller;

    public function sitemap(): array;
}
