<?php
/**
 * RateLimitMiddleware.php - Stop a route when the request rate is too high
 *
 * Each client key has a fixed window. hit() counts the request. While the
 * count stays within $limit, handle() walks $link. Above $limit it returns
 * ROUTE_EXP_RATE_LIMIT and the router answers with HTTP 429.
 *
 * The default key is the middleware name plus the client IP. Pass $key to
 * choose another bucket, and $name to keep two limiters from sharing a count.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Middleware
 */
namespace Paheon\MeowBase2\Router\Middleware;

use InvalidArgumentException;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware as RouteMiddleware;
use Paheon\MeowBase2\Router\Middleware\RateLimit\FileRateLimitStore;
use Paheon\MeowBase2\Router\Middleware\RateLimit\MemoryRateLimitStore;
use Paheon\MeowBase2\Router\Middleware\RateLimit\RateLimitStoreInterface;
use Paheon\MeowBase2\Router\MiddlewareInterface;
use Paheon\MeowBase2\Router\RouteExceptionInterface;
use Paheon\MeowBase2\Router\RouteHandlerInterface;

class RateLimitMiddleware extends RouteMiddleware {

    public const ERR_LIMIT = 2;
    public const ERR_WINDOW = 3;
    public const ERR_STORE = 4;

    protected int $limit;
    protected int $window;
    protected string $name;
    protected RateLimitStoreInterface $store;

    /** @var null|callable(MeowBase, string): string */
    protected mixed $keyResolver;

    /**
     * @param null|callable(MeowBase, string): string $key
     */
    public function __construct(
        MeowBase $meow,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null,
        ?int $limit = null,
        ?int $window = null,
        ?RateLimitStoreInterface $store = null,
        ?callable $key = null,
        string $name = 'rate-limit'
    ) {
        parent::__construct($meow, $link);
        $this->denyWrite = array_merge($this->denyWrite, ['limit', 'window', 'name', 'store', 'keyResolver']);
        $this->exceptionClass = InvalidArgumentException::class;

        // Load default limit and window from config //
        $config = $meow->config->data['Router']['ratelimit'] ?? [
            'store' => 'file',
            'limit' => 60,
            'window' => 3,
        ];

        // Load default limit from config //
        if ($limit === null) {
            $limit = $config['limit'];
        } 
        if ($limit < 1) {
            $this->lastError = 'Rate limit must be at least 1';
            $this->throwException($this->lastError, self::ERR_LIMIT);
        }      
        $this->limit = $limit;

        // Load default window from config //
        if ($window === null) {
            $window = $config['window'];
        }
        if ($window < 1) {
            $this->lastError = 'Rate limit window must be at least 1 second';
            $this->throwException($this->lastError, self::ERR_WINDOW);
        }
        $this->window = $window;

        // Load default store from config //
        if ($store === null) {
            $storeName = strtolower((string) ($config['store'] ?? 'file'));
            if ($storeName === 'file' || $storeName === 'fileratelimitstore') {
                $store = new FileRateLimitStore($meow);
            } elseif ($storeName === 'memory' || $storeName === 'apcu' || $storeName === 'memoryratelimitstore') {
                $store = new MemoryRateLimitStore($meow);
            } else {
                $this->lastError = 'Invalid rate limit store: ' . $storeName;
                $this->throwException($this->lastError, self::ERR_STORE);
            }
        }
        if ($store === null || !$store instanceof RateLimitStoreInterface) {
            $this->lastError = 'Invalid rate limit store: ' . ($store ? get_class($store) : 'null');
            $this->throwException($this->lastError, self::ERR_STORE);
        }
        $this->store = $store;

        // Load default name from config //
        $this->name = $name;
        $this->keyResolver = $key;
    }

    // Handle the request //
    public function handle(string $relUrl = ''): int|array {
        $count = $this->store->hit($this->clientKey($relUrl), $this->window);
        $this->routeInfo = $this->createRouteInfo('', $relUrl, $relUrl, []);
        if ($count > $this->limit) {
            $response = $this->meow->response ?? null;
            if ($response !== null) {
                $header = $response->header;
                $header['Retry-After'] = (string) $this->window;
                $response->header = $header;
            }
            return RouteExceptionInterface::ROUTE_EXP_RATE_LIMIT;
        }
        return $this->walkLink($relUrl);
    }

    private function clientKey(string $relUrl): string {
        if ($this->keyResolver !== null) {
            return (string) ($this->keyResolver)($this->meow, $relUrl);
        }
        $request = $this->meow->request ?? null;
        $ip = '';
        if ($request !== null) {
            $ip = trim((string) ($request->info['Remote-Ip'] ?? ''));
        }
        if ($ip === '') {
            $ip = '0.0.0.0';
        }
        return $this->name . '|' . $ip;
    }
}
