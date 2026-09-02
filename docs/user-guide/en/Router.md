# Router — Route handlers and controller resolution

[正體中文](../zh-Hant/Router.md)

## Design Philosophy
MeowBase2's Router subsystem converts HTTP requests into application Controllers by iterating through registered route handlers until one returns a Controller. It follows an early-exit pattern where the first handler to successfully match the route wins. If no handler resolves the route, a dedicated Exception Handler kicks in to provide default behavior (e.g., 404 Not Found).

## How it works & when to use
Use `Router` to map URL paths to Controllers in your web application. Typically used in conjunction with the [HTML](HTML.md) components (`Request` and `Response`), the `Router` is automatically instantiated by `MeowBase` if `webAccess` is enabled during bootstrap.

1. Handlers (`RouteHandler`) are registered via `registerRouteHandler`. Prefer the built-in Exact / Pattern / Prefix handlers under `Paheon\MeowBase2\Router\Handler`.
2. When `route()` is called, it iterates through all registered handlers.
3. The first handler to return a valid `Controller` wins, terminating the search.
4. The resolved `Controller` is stored on `$meow->controller` and used by the application.
5. If an exception occurs, or no handler matches, `RouteException` provides fallback controllers based on codes like `ROUTE_EXP_NOT_FOUND` or `ROUTE_EXP_ERROR`.

Path matching uses `$meow->request->getPath()` (not the full URL). Miss or wrong HTTP method → `ROUTE_EXP_SKIP` (try the next handler). There is no 405 in v1. `HEAD` is **not** implied by `GET`.

The router also features built-in caching (`cacheEnable`, `cacheExpire`) to bypass the handler iteration for heavily accessed, unchanging routes. `MeowBase::run()` checks the cache before calling `route()`.

## Lifecycle

Early-exit chain: first `Controller` wins; `ROUTE_EXP_SKIP` continues; any other non-SKIP int → `onRouteException` → `handleException`.

```text
MeowBase::run() / app entry
───────────────────────────
1. loadControllerFromCache()    (if cacheEnable)
   → hit?  use cached Controller, skip handlers
   → miss? continue

2. route()
   → ensure RouteException ready (onRouteExceptionReady)
   → foreach registered RouteHandler:
        handleRoute()
          · return Controller       → early-exit (onRouteGenModel), stop loop
          · return ROUTE_EXP_SKIP   → try next handler
          · return other int        → onRouteException → RouteException::handleException(code)
          · throw Exception         → onRouteException → RouteException::handleException(code)
   → if still no Controller         → onRouteNotFound → handleException(ROUTE_EXP_NOT_FOUND)
   → onRouteEnd
   → saveControllerToCache(controller)

3. App uses Controller ($meow->controller)
```

| Step | Who | What |
|------|-----|------|
| Cache lookup | `Router::loadControllerFromCache` | Key = `request->getURL()`; skipped when `cacheEnable` is false |
| Register | `registerRouteHandler` | Append `RouteHandler` (order matters) |
| Match | each `handleRoute()` | Normalize path, call `match()`, check methods; `sitemap()` lists routes |
| Win | first `Controller` return | Early-exit; later handlers are not called |
| Skip | `ROUTE_EXP_SKIP` (`0`) | Continue to the next handler (path miss or method miss) |
| Special | other `ROUTE_EXP_*` int | Stop; `onRouteException` then `handleException` if still no controller |
| Fallback | `RouteException` | 404 / error / redirect / prohibited / unknown → default `Controller` |
| Cache store | `saveControllerToCache` | Persist resolved controller class + `routeInfo` when cache enabled |

## Usage

When `MeowBase` initializes with `webAccess = true`, it creates the `Router` instance and makes it available at `$meow->router`. Prefer the built-in handlers. By default, `RouteHandler` instances have `$useException = true` enabled for error handling.

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\RouteException;

$router->registerRouteHandler(new ExactRouteHandler($meow, '/login', LoginController::class, 'GET'));
$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', UserController::class, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', ApiController::class));
$controller = $meow->router->route();
```

### Built-in handlers

| Class | Namespace | Match rule |
|---|---|---|
| `ExactRouteHandler` | `Paheon\MeowBase2\Router\Handler` | Exact normalized path; params `[]` |
| `PatternRouteHandler` | same | `{name}` → `[^/]+`, `{name:regex}` custom; named captures only |
| `PrefixRouteHandler` | same | Prefix `/api` matches `/api` and `/api/...`, **not** `/apiv2`; params include `rest` |

Constructor for all: `(MeowBase $meow, string $hookPath, string|int $dispatch, string|array $methods = '*')`.

- `$dispatch`: a `Controller` class name, or a non-SKIP `ROUTE_EXP_*` int (terminal special).
- `$methods`: `'*'`, a single method string (e.g. `'GET'`), or a list (e.g. `['GET', 'POST']`). `HEAD` is not implied by `GET` — list both if needed.

### Custom subclass

Extend `RouteHandler`, implement `match(string $path): ?array` (return named params or `null`). Constructor is `(MeowBase, hookPath, dispatch, methods='*')`. You may override `handleRoute()`; `match()` stays abstract.

```php
use Paheon\MeowBase2\Router\RouteHandler;

final class HomeRouteHandler extends RouteHandler {
    public function match(string $path): ?array {
        return $path === $this->hookPath ? [] : null;
    }
}

$meow->router->registerRouteHandler(new HomeRouteHandler($meow, '/', HomeController::class));
```

## Examples

### 1. Multiple handlers (Exact, Prefix, fallthrough 404)

Register specific handlers first. Path miss or method miss returns `ROUTE_EXP_SKIP`; if nobody wins, `RouteException` supplies the 404 controller.

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;

$router = new Router($meow, ['cacheEnable' => false]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', HomeController::class, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', ApiController::class));
// Prefix /api does not match /apiv2
// No handler matches → route() → RouteException::ROUTE_EXP_NOT_FOUND → Controller
$controller = $router->route();
```

### 2. Pattern params vs `ROUTE_EXP_SKIP` chain

Only the handler whose `match()` succeeds and whose methods allow the request should return a `Controller`; others return `ROUTE_EXP_SKIP` so the chain continues.

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;

$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', UserController::class, 'GET'));
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', HomeController::class));
// GET /users/42 → Pattern wins; routeInfo['params']['id'] === '42'
// GET /other → both SKIP → 404 fallback
// HEAD /users/42 with methods 'GET' only → SKIP (HEAD not implied by GET)
```

### 3. Enable cache and show cache-hit path

`MeowBase::run()` looks up the cache before iterating handlers. With `cacheEnable`, a hit skips `route()`.

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;

// Config: meowbase-data/config/Router/000-Router.php
// 'cacheEnable' => true, 'cacheExpire' => 604800

$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', HomeController::class));

// First request (same pattern as MeowBase::run):
$controller = $router->loadControllerFromCache(); // miss → null
if ($controller === null) {
    $controller = $router->route(); // handlers run; saveControllerToCache at end
}

// Later request with same request URL (cache key = getURL()):
$cached = $router->loadControllerFromCache(); // hit → Controller; skip handler iteration
```

Disable cache for volatile routes or while debugging:

```php
$router = new Router($meow, ['cacheEnable' => false]);
// loadControllerFromCache() always returns null
```

### 4. Custom `RouteException` / fallback behavior

`RouteException` maps codes to method names or callables. Defaults return a plain `Controller`. Override via the constructor map, or set `$meow->controller` in an `onRouteNotFound` / `onRouteException` listener before the default handler runs.

```php
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Controller\Controller;

// A) Custom map — callables receive the RouteException instance
$ex = new RouteException($meow, [
    RouteException::ROUTE_EXP_NOT_FOUND => static function (RouteException $e): Controller {
        return new Controller($e->meow); // your 404 Controller subclass
    },
    RouteException::ROUTE_EXP_ERROR => 'error', // keep built-in method name
]);
$notFound = $ex->handleException(RouteException::ROUTE_EXP_NOT_FOUND);

// B) Handler returns a terminal special int (or throws) → onRouteException → handleException
$router->registerRouteHandler(
    new ExactRouteHandler($meow, '/api/secure', RouteException::ROUTE_EXP_PROHITBITED, 'GET')
);

// C) App-level override via event (MeowBase EventList)
$meow->registerEvent('onRouteNotFound', static function (array $args): void {
    /** @var MeowBase $m */
    $m = $args['caller'];
    $m->controller = new Controller($m); // skips default notFound() when already set
});
```

Default codes: `ROUTE_EXP_SKIP`, `ROUTE_EXP_UNKNOWN`, `ROUTE_EXP_NOT_FOUND`, `ROUTE_EXP_REDIRECT`, `ROUTE_EXP_PROHITBITED`, `ROUTE_EXP_ERROR`. Methods: `notFound()`, `redirect()`, `prohibited()`, `error()`, `unknown()`.

## Common members (concise)

- `route()`: Iterates handlers to find the winning `Controller`.
- `registerRouteHandler()`: Adds a handler to the list.
- `handleRoute()`: On the handler — match path/method and return a `Controller` or `ROUTE_EXP_SKIP` (or another int).
- `match()`: Abstract on `RouteHandler`; implement in subclasses / custom handlers.

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: public `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` and `$exceptionClass`. Protected `$lastError` may be readable via PropertyCtrl `__get` when applicable.*

*Constants available: `CACHE_TAG = "ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | Initializes the router and cache settings. |
| `registerRouteHandler`| `registerRouteHandler(RouteHandler $handler): int` | Registers a route handler and returns its serial number. |
| `setRouteInfo` | `setRouteInfo(array $info): void` | Writes `routeInfo` on a successful match (called from `handleRoute()`). |
| `clearCache` | `clearCache(): ?bool` | Clears the router cache. **Source Warning:** This method is likely broken/miswired in the source code as it attempts to call `$this->cache` instead of `$this->meow->cache`. |
| `loadControllerFromCache` | `loadControllerFromCache(): ?Controller` | Retrieves the controller for the current request from cache if available. The cache key is generated via `$this->meow->request->getURL()`. |
| `saveControllerToCache` | `saveControllerToCache(Controller\|String $controller): ?bool` | Saves the resolved controller into cache. This is called automatically at the end of `route()`. |
| `route` | `route(): Controller` | Executes the routing process. **Side Effects:** Triggers MeowBase events (`onRouteExceptionReady`, `onRouteGenModel`, `onRouteException`, `onRouteNotFound`, `onRouteEnd`); calls `saveControllerToCache` at the end. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$expCode`, `$cacheEnable`, `$cacheExpire`)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: Sets `$useException = true` by default in the constructor.*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath, string\|int $dispatch, string\|array $methods = '*')` | Bound route: path, dispatch (Controller class or non-SKIP int), and allowed methods. |
| `__tostring` | `__tostring(): string` | Returns the `$hookPath`. |
| `sitemap` | `sitemap(): array` | Returns `[ $hookPath => $dispatch ]`. |
| `match` | `abstract match(string $path): ?array` | Return named params on hit, or `null` on miss. |
| `handleRoute` | `handleRoute(): int\|Controller` | Normalize path, match, check method, write `routeInfo`, instantiate Controller or return int. Path/method miss → `ROUTE_EXP_SKIP`. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$hookPath`, `$URL`, `$dispatch`, `$methods`)*

### Built-in: `Paheon\MeowBase2\Router\Handler\*`

| Class | `match()` behavior |
|---|---|
| `ExactRouteHandler` | `$path === $hookPath` → `[]` |
| `PatternRouteHandler` | Compiled `{name}` / `{name:regex}` pattern; named captures |
| `PrefixRouteHandler` | Prefix match with boundary (`/api` ≠ `/apiv2`); `['rest' => …]` |

### `Paheon\MeowBase2\Router\RouteException`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $exceptionList = [])` | Initializes custom fallback handlers for exception codes. |
| `handleException` | `handleException(int $exception): ?Controller` | Returns a default `Controller` based on the specified exception code. |
| `notFound` | `notFound(): ?Controller` | Handler for `ROUTE_EXP_NOT_FOUND`. |
| `redirect` | `redirect(): ?Controller` | Handler for `ROUTE_EXP_REDIRECT`. |
| `prohibited` | `prohibited(): ?Controller` | Handler for `ROUTE_EXP_PROHITBITED`. |
| `error` | `error(): ?Controller` | Handler for `ROUTE_EXP_ERROR`. |
| `unknown` | `unknown(): ?Controller` | Handler for `ROUTE_EXP_UNKNOWN`. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$exceptionList`, `$currentExceptionCode`)*

*(Constants available: `ROUTE_EXP_SKIP`, `ROUTE_EXP_UNKNOWN`, `ROUTE_EXP_NOT_FOUND`, `ROUTE_EXP_REDIRECT`, `ROUTE_EXP_PROHITBITED`, `ROUTE_EXP_ERROR`)*

## Config Reference

**File:** `config/Router/000-Router.php`

**WARNING:** The config file header comment mentions `enable` and `routes`, but the actual configuration array and the `Router` constructor expect `cacheEnable` and `cacheExpire`. The values below reflect the active keys.

| Key | Type | Default | Description |
|---|---|---|---|
| `cacheEnable` | `bool` | `true` | Controls whether the router checks and saves controllers in the cache. |
| `cacheExpire` | `int` | `604800` | Cache duration in seconds (default is 7 days). |
