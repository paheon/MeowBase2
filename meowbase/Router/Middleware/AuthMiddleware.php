<?php
/**
 * AuthMiddleware.php - Require a session, API key, or JWT
 *
 * Intersects an optional method list with the site list and calls
 * UserManager::authenticate(). A route list sets require to true. A failed
 * permission check returns ROUTE_EXP_PROHITBITED.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Middleware
 */
namespace Paheon\MeowBase2\Router\Middleware;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware as RouteMiddleware;
use Paheon\MeowBase2\Router\MiddlewareInterface;
use Paheon\MeowBase2\Router\RouteExceptionInterface;
use Paheon\MeowBase2\Router\RouteHandlerInterface;
use Paheon\MeowBase2\UserCtrl\UserManager;

class AuthMiddleware extends RouteMiddleware {

    protected UserManager $users;

    /** @var list<string>|null */
    protected ?array $methods;

    /** @var array<string, mixed>|null */
    protected ?array $permission;

    /**
     * Stores UserManager, optional auth methods, and an optional permission check.
     * A non-null $methods list makes authenticate() require credentials. users, methods, and permission are write-protected.
     *
     * @param list<string>|null $methods
     * @param array<string, mixed>|null $permission
     */
    public function __construct(
        MeowBase $meow,
        RouteHandlerInterface|MiddlewareInterface|array|null $link,
        UserManager $users,
        ?array $methods = null,
        ?array $permission = null
    ) {
        parent::__construct($meow, $link);
        $this->denyWrite = array_merge($this->denyWrite, ['users', 'methods', 'permission']);
        $this->users = $users;
        $this->methods = $methods;
        $this->permission = $permission;
    }

    /**
     * Authenticates the request through UserManager, then optionally checks item/permission/level.
     * A non-SKIP authenticate result is returned as-is. A failed permission check returns ROUTE_EXP_PROHITBITED.
     * On success, walks $link with $relUrl.
     *
     * @param string $relUrl Remaining path passed to the next hop.
     * @return int|array ROUTE_EXP_* code or a success array from the next hop.
     */
    public function handle(string $relUrl = ''): int|array {
        $require = $this->methods === null ? null : true;
        $code = $this->users->authenticate($this->meow->request, $this->methods, $require);
        if ($code !== RouteExceptionInterface::ROUTE_EXP_SKIP) {
            return $code;
        }
        $permission = $this->permission;
        if (is_array($permission) && isset($permission['item'], $permission['permission'])) {
            $level = $permission['level'] ?? 0;
            if (!is_int($level) && !is_string($level)) {
                $level = 0;
            }
            $allowed = $this->users->checkUserPermission(
                (string) $permission['item'],
                (string) $permission['permission'],
                $level
            );
            if (!$allowed) {
                return RouteExceptionInterface::ROUTE_EXP_PROHITBITED;
            }
        }
        return $this->walkLink($relUrl);
    }
}
