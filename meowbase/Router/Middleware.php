<?php
/**
 * Middleware.php - Optional hop after a RouteHandler match
 *
 * Does not match a path. Subclasses implement handle(). Use walkLink() to
 * walk $link (SKIP continues; other ints are terminal). On a success array,
 * walkLink() prepends $this->routeInfo onto the child's routeInfo list.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\RouteTrait;
use Paheon\MeowBase2\Router\RouteException;

abstract class Middleware implements MiddlewareInterface {

    use RouteTrait;

    protected MeowBase $meow;
    protected array $routeInfo = [];

    public function __construct(
        MeowBase $meow,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'link', 'routeInfo']);
        $this->meow = $meow;
        $this->useException = true;
        $this->link = $this->normalizeLink($link);
    }

    abstract public function handle(string $relUrl = ''): int|array;

}
