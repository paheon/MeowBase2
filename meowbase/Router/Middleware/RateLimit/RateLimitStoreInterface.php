<?php
/**
 * RateLimitStoreInterface.php - Counter for RateLimitMiddleware
 *
 * hit() records one request and returns how many hits fall inside the
 * current window. The middleware blocks the request when that count is
 * above the configured limit.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Middleware\RateLimit
 */
namespace Paheon\MeowBase2\Router\Middleware\RateLimit;

interface RateLimitStoreInterface {

    public function hit(string $key, int $window): int;

}
