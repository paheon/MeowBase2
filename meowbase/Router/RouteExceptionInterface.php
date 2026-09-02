<?php
/**
 * RouteExceptionInterface.php - Route exception handler contract
 *
 * handle(RouteException): ?Controller. Return a Controller for the route exception.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Controller\Controller;

interface RouteExceptionInterface {

    public      const   ROUTE_EXP_SKIP            = 0;
    public      const   ROUTE_EXP_UNKNOWN         = 1;
    public      const   ROUTE_EXP_NOT_FOUND       = 2;
    public      const   ROUTE_EXP_REDIRECT        = 3;
    public      const   ROUTE_EXP_PROHITBITED     = 4;
    public      const   ROUTE_EXP_ERROR           = 5;

    /**
     * @return Controller|null Controller for the route exception
     */
    public function handleException(int $exception): ?Controller;

}
