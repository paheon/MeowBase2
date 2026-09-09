# Router — Route handlers and controller resolution

[正體中文](../zh-Hant/Router.md)

## Design Philosophy
MeowBase2's Router subsystem converts HTTP requests into application Controllers by iterating through registered hops (RouteHandler and/or Middleware) until one returns a success array. It follows an early-exit pattern: the first non-SKIP result wins. Router instantiates the Controller from the `controller` class name; MeowBase later calls `$controller->{$router->action}()`. If no hop resolves the route, a dedicated Exception Handler kicks in to provide default behavior (e.g., 404 Not Found).

## How it works & when to use
Use `Router` to map URL paths to Controllers in your web application. Typically used in conjunction with the [HTML](HTML.md) components (`Request` and `Response`), the `Router` is automatically instantiated by `MeowBase` if `webAccess` is enabled during bootstrap.

1. Hops (`RouteHandler` or `Middleware`) are registered via `registerRouteHandler`. Prefer the built-in Exact / Pattern / Prefix handlers under `Paheon\MeowBase2\Router\Handler`, with a leaf `Middleware` that returns the success array.
2. When `route()` is called, it iterates through all registered hops and calls `handle()` (default `$relUrl` is `""`).
3. The first hop to return a success array wins, terminating the search. Router does `new $class($meow)` and sets `$router->action`.
4. The resolved `Controller` is stored on `$meow->controller` and used by the application.
5. If an exception occurs, or no hop matches, `RouteException` provides fallback controllers based on codes like `ROUTE_EXP_NOT_FOUND` or `ROUTE_EXP_ERROR`.

Path matching uses `$meow->request->getPath()` (not the full URL) when `$relUrl === ""`. Nested hops receive a remainder `$relUrl` and do **not** re-read the original request path. Miss or wrong HTTP method → `ROUTE_EXP_SKIP` (try the next hop). There is no 405 in v1. `HEAD` is **not** implied by `GET`.

The router also features built-in caching (`cacheEnable`, `cacheExpire`) to bypass the hop iteration for heavily accessed, unchanging routes. `MeowBase::run()` checks the cache before calling `route()`.

## Lifecycle

Early-exit chain: first success array wins; `ROUTE_EXP_SKIP` continues; any other non-SKIP int → `onRouteException` → `handleException`.

```text
MeowBase::run() / app entry
───────────────────────────
1. loadControllerFromCache()    (if cacheEnable)
   → hit?  use cached Controller, skip hops
   → miss? continue

2. route()
   → ensure RouteException ready (onRouteExceptionReady)
   → foreach registered hop (RouteHandler or Middleware):
        handle()
          · return success array    → new $class($meow); set action + routeInfo;
                                      onRouteGenController; stop loop
          · return ROUTE_EXP_SKIP   → try next hop
          · return other int        → onRouteException → RouteException::handleException(code)
          · throw Exception         → onRouteException → RouteException::handleException(code)
   → if still no Controller         → onRouteNotFound → handleException(ROUTE_EXP_NOT_FOUND)
   → onRouteEnd
   → saveControllerToCache(controller)

3. App uses Controller ($meow->controller)
   MeowBase calls $controller->{$router->action}()
```

| Step | Who | What |
|------|-----|------|
| Cache lookup | `Router::loadControllerFromCache` | Key = `request->getURL()`; skipped when `cacheEnable` is false |
| Register | `registerRouteHandler` | Append a `RouteHandler` or `Middleware` (order matters) |
| Match | each `handle()` | RouteHandler: normalize path, `match()`, check methods, write `$this->routeInfo`, walk `$link` with remainder `$relUrl`. Middleware: filter or return a result |
| Win | first success array | Early-exit; Router instantiates Controller; later hops are not called |
| Skip | `ROUTE_EXP_SKIP` (`0`) | Continue to the next hop (path miss, method miss, or hit with no next hop) |
| Special | other `ROUTE_EXP_*` int | Stop; `onRouteException` then `handleException` if still no controller |
| Fallback | `RouteException` | 404 / error / redirect / prohibited / unknown → default `Controller` |
| Cache store | `saveControllerToCache` | Persist resolved controller class + `routeInfo` when cache enabled |

## Usage

When `MeowBase` initializes with `webAccess = true`, it creates the `Router` instance and makes it available at `$meow->router`. Prefer the built-in handlers plus a leaf Middleware. By default, `RouteHandler` and `Middleware` instances have `$useException = true` enabled for error handling.

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteException;

$leaf = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => HomeController::class,
            'method' => 'run',
            'routeInfo' => [$this->routeInfo],
        ];
    }
};

$router->registerRouteHandler(new ExactRouteHandler($meow, '/login', $leaf, 'GET'));
$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', $leaf));
$controller = $meow->router->route();
```

### Built-in handlers

| Class | Namespace | Match rule |
|---|---|---|
| `ExactRouteHandler` | `Paheon\MeowBase2\Router\Handler` | Exact normalized path; params `[]` |
| `PatternRouteHandler` | same | `{name}` → `[^/]+`, `{name:regex}` custom; named captures only |
| `PrefixRouteHandler` | same | Prefix `/api` matches `/api` and `/api/...`, **not** `/apiv2`; params include `rest` |

Constructor for all: `(MeowBase $meow, string $hookPath, RouteHandlerInterface|MiddlewareInterface|array|null $link = null, string|array $methods = '*')`. `$methods` is last.

- `$link`: one next hop, an ordered list of alternatives (first non-SKIP wins), or `null` / `[]` (this hop is last). Hit + no next hops → `ROUTE_EXP_SKIP` (Router tries the next **top-level** hop).
- `$methods`: `'*'`, a single method string (e.g. `'GET'`), or a list (e.g. `['GET', 'POST']`). `HEAD` is not implied by `GET` — list both if needed. With methods and no link: `new ExactRouteHandler($meow, '/login', null, 'GET')`.

### Remainder `$relUrl`

After a **hit**, the next hop receives a remainder string (not a parsed path object):

| Matcher | Next `$relUrl` |
| --- | --- |
| Prefix, `params['rest'] === ''` | `""` |
| Prefix, `rest` non-empty | `'/' . rest` (e.g. `/sales/prod`) |
| Exact | `""` |
| Pattern (full match of current path) | `""` |

`$relUrl === ""` at the start of `handle()` means “use `$meow->request->getPath()`”. Nested hops pass a non-empty remainder and do not re-read the original request path. Incoming non-empty `$relUrl` is normalized like hook path (collapse `//`, trim trailing slash except root). Middleware does not recompute remainder; it forwards the same `$relUrl`.

### `$link` as one hop or a list

| Given `$link` | Next hops |
| --- | --- |
| `null` | none |
| `[]` | none |
| one RouteHandler or Middleware | `[ that hop ]` |
| `array` of hops | that list, in order |

Each array element must be a RouteHandler or Middleware (anything else throws at construct). After this hop is ready to forward, siblings receive the **same** `$nextRel`. `ROUTE_EXP_SKIP` tries the following sibling; any other int is terminal; a success array prepends **`$this->routeInfo`** onto `$result['routeInfo']` and returns. The array is **alternatives**, not “run every hop”.

```php
new PrefixRouteHandler($meow, '/en', [
    new PrefixRouteHandler($meow, '/sales', $salesLeaf),
    new PrefixRouteHandler($meow, '/blog', $blogLeaf),
]);
```

Request `/en/sales/prod` → remaining `/sales/prod` → Prefix `/sales` wins; Prefix `/blog` is not called.

### Success array

`handle()` returns `int` (`ROUTE_EXP_*`) or:

```php
[
    'controller' => ProdController::class,  // class-string, not an instance
    'method'     => 'sendHTML',            // "" → "run"
    'routeInfo'  => [ /* this hop’s $this->routeInfo, then child hops */ ],
]
```

`$router->routeInfo` is that accumulated list (outermost first). Each hop entry **is** that hop’s `$this->routeInfo`. RouteHandler entries include `handler`, `hookPath`, `httpMethod` (request verb — not `method`; `method` on the **result** is the controller action), `params`, `relUrl`, `nextRelUrl`. Middleware entries include at least `handler`, `relUrl`.

### Custom subclass

Extend `RouteHandler`, implement `match(string $path): ?array` (return named params or `null`). Constructor is `(MeowBase, hookPath, $link = null, methods='*')`. You may override `handle()`; `match()` stays abstract. A leaf Middleware returns the success array — RouteHandler does not instantiate a Controller.

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteHandler;

final class HomeRouteHandler extends RouteHandler {
    public function match(string $path): ?array {
        return $path === $this->hookPath ? [] : null;
    }
}

$leaf = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => HomeController::class,
            'method' => 'run',
            'routeInfo' => [$this->routeInfo],
        ];
    }
};

$meow->router->registerRouteHandler(new HomeRouteHandler($meow, '/', $leaf));
// Or: new ExactRouteHandler($meow, '/', $leaf)
```

## Examples

### 1. Multiple handlers (Exact, Prefix, fallthrough 404)

Register specific handlers first. Path miss or method miss returns `ROUTE_EXP_SKIP`; if nobody wins, `RouteException` supplies the 404 controller.

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;

$router = new Router($meow, ['cacheEnable' => false]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', $leaf, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', $leaf));
// Prefix /api does not match /apiv2
// No handler matches → route() → RouteException::ROUTE_EXP_NOT_FOUND → Controller
$controller = $router->route();
```

### 2. Pattern params vs `ROUTE_EXP_SKIP` chain

Only the hop whose `match()` succeeds and whose methods allow the request should return a success array; others return `ROUTE_EXP_SKIP` so the chain continues.

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;

$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', $leaf));
// GET /users/42 → Pattern wins; routeInfo[0]['params']['id'] === '42'
// GET /other → both SKIP → 404 fallback
// HEAD /users/42 with methods 'GET' only → SKIP (HEAD not implied by GET)
```

### 3. Enable cache and show cache-hit path

`MeowBase::run()` looks up the cache before iterating hops. With `cacheEnable`, a hit skips `route()`.

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;

// Config: meowbase-data/config/Router/000-Router.php
// 'cacheEnable' => true, 'cacheExpire' => 604800

$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', $leaf));

// First request (same pattern as MeowBase::run):
$controller = $router->loadControllerFromCache(); // miss → null
if ($controller === null) {
    $controller = $router->route(); // hops run; saveControllerToCache at end
}

// Later request with same request URL (cache key = getURL()):
$cached = $router->loadControllerFromCache(); // hit → Controller; skip hop iteration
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
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Controller\Controller;

// A) Custom map — callables receive the RouteException instance
$ex = new RouteException($meow, [
    RouteException::ROUTE_EXP_NOT_FOUND => static function (RouteException $e): Controller {
        return new Controller($e->meow); // your 404 Controller subclass
    },
    RouteException::ROUTE_EXP_ERROR => 'error', // keep built-in method name
]);
$notFound = $ex->handleException(RouteException::ROUTE_EXP_NOT_FOUND);

// B) Leaf Middleware returns a terminal special int (or throws) → onRouteException → handleException
$deny = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        return RouteException::ROUTE_EXP_PROHITBITED;
    }
};
$router->registerRouteHandler(
    new ExactRouteHandler($meow, '/api/secure', $deny, 'GET')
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

- `route()`: Iterates hops; on a success array, instantiates the Controller and sets `action`.
- `registerRouteHandler()`: Adds a RouteHandler or Middleware to the list.
- `handle()`: On a hop — match/filter and return `ROUTE_EXP_*` or a success array (`controller`, `method`, `routeInfo`).
- `match()`: Abstract on `RouteHandler`; implement in subclasses / custom handlers.

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: public `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` and `$exceptionClass`. Protected `$lastError` may be readable via PropertyCtrl `__get` when applicable.*

*Constants available: `CACHE_TAG = "ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | Initializes the router and cache settings. |
| `registerRouteHandler`| `registerRouteHandler(RouteHandlerInterface\|MiddlewareInterface $handler): int` | Registers a hop and returns its serial number. |
| `setRouteInfo` | `setRouteInfo(array $info): void` | Writes `routeInfo` (the accumulated hop list on success). |
| `clearCache` | `clearCache(): ?bool` | Clears the router cache. **Source Warning:** This method is likely broken/miswired in the source code as it attempts to call `$this->cache` instead of `$this->meow->cache`. |
| `loadControllerFromCache` | `loadControllerFromCache(): ?Controller` | Retrieves the controller for the current request from cache if available. The cache key is generated via `$this->meow->request->getURL()`. |
| `saveControllerToCache` | `saveControllerToCache(Controller\|String $controller): ?bool` | Saves the resolved controller into cache. This is called automatically at the end of `route()`. |
| `route` | `route(): Controller` | Executes the routing process. **Side Effects:** Triggers MeowBase events (`onRouteExceptionReady`, `onRouteGenController`, `onRouteException`, `onRouteNotFound`, `onRouteEnd`); calls `saveControllerToCache` at the end. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$action`, `$expCode`, `$cacheEnable`, `$cacheExpire`)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: Sets `$useException = true` by default in the constructor.*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath, RouteHandlerInterface\|MiddlewareInterface\|array\|null $link = null, string\|array $methods = '*')` | Bound route: path, next hop(s), and allowed methods. `$methods` last. |
| `__tostring` | `__tostring(): string` | Returns the `$hookPath`. |
| `match` | `abstract match(string $path): ?array` | Return named params on hit, or `null` on miss. |
| `handle` | `handle(string $relUrl = ''): int\|array` | Normalize path (`""` = request `getPath()`), match, check method, write `$this->routeInfo`, walk `$link` with remainder. Path/method miss or hit with no next hop → `ROUTE_EXP_SKIP`. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$hookPath`, `$URL`, `$link`, `$methods`, `$routeInfo`)*

### `Paheon\MeowBase2\Router\Middleware` (Abstract)

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).* No HTTP `$methods`. Constructor: `__construct(MeowBase $meow, RouteHandlerInterface|MiddlewareInterface|array|null $link = null)`.

Default `handle()` walks `$link` with the same `$relUrl` (first non-SKIP). A leaf subclass returns a success array (`'routeInfo' => [$this->routeInfo]` after writing `$this->routeInfo`) or a terminal int. Default with no next hops → `ROUTE_EXP_SKIP` (this hop is not added to the returned list).

*(Read-only properties via `PropertyCtrl`: `$meow`, `$link`, `$routeInfo`)*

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
