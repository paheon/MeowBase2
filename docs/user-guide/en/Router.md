# Router — Route handlers and controller resolution

[正體中文](../zh-Hant/Router.md)

## Design Philosophy
MeowBase2's Router subsystem converts HTTP requests into a controller **recipe** `{controller, action, routeInfo}` by iterating registered hops until one returns a success array. The first non-SKIP result wins. `MeowBase::webRun()` instantiates the Controller with `routeInfo` and calls the named action. If no hop resolves the route, `RouteException::handle()` supplies a fallback recipe (e.g. 404 `notFound`).

## How it works & when to use
Use `Router` to map URL paths to Controllers in your web application. Typically used in conjunction with the [HTML](HTML.md) components (`Request` and `Response`), the `Router` is automatically instantiated by `MeowBase` if `webAccess` is enabled during bootstrap.

1. Hops (`RouteHandler` or `Middleware`) are registered via `register`. Prefer the built-in Exact / Pattern / Prefix handlers under `Paheon\MeowBase2\Router\Handler`, with a leaf `Middleware` that returns the success array.
2. When `route()` is called, it applies trusted proxies and the security chain first. A non-SKIP security result stops there. Otherwise it looks up the route cache (if enabled), then iterates registered hops and calls `handle()` (default `$relUrl` is `""`).
3. The first hop to return a success array wins. `route()` returns `{controller (class-string), action, routeInfo}` — it does **not** instantiate the Controller.
4. `MeowBase::webRun()` does `new $class($meow, $routeInfo)` and `$controller->{$action}()`.
5. If an exception occurs, or no hop matches, `RouteException::handle()` provides a fallback recipe (`ExceptionController` + `notFound` / `error` / …).

Path matching uses `$meow->request->getPath()` (not the full URL) when `$relUrl === ""`. Nested hops receive a remainder `$relUrl` and do **not** re-read the original request path. A path miss returns `ROUTE_EXP_SKIP` so a later hop can match. A method miss also returns `ROUTE_EXP_SKIP` from that hop, but if some hop matched the path and none accepted the method, `route()` returns `ROUTE_EXP_METHOD_NOT_ALLOWED` (HTTP 405). `HEAD` is **not** implied by `GET`.

The router also features built-in caching (`cacheEnable`, `cacheExpire`) to bypass the hop iteration for heavily accessed, unchanging routes. Cache lookup and save happen **inside** `Router::route()`.

## Lifecycle

Early-exit chain: first success array wins; `ROUTE_EXP_SKIP` continues; any other non-SKIP int → `RouteException::handle(code)`.

```text
MeowBase::webRun() / app entry
───────────────────────────
1. route()
   → ensure RouteException ready (onRouteExceptionReady)
   → applyTrustedProxies(), then the security chain
     · non-SKIP? stop; handle(code); do not read the cache
   → loadControllerFromCache() if cacheEnable
     · hit?  onRouteCacheHit; skip hops
     · miss? foreach registered hop:
          handle()
            · return success array    → saveControllerToCache; stop loop
            · return ROUTE_EXP_SKIP   → try next hop
            · return other int        → stop; handle(code)
   → onRouteComplete
   → validate recipe (missing/non-public action → ROUTE_EXP_ERROR)
   → if SKIP / no result            → handle(ROUTE_EXP_NOT_FOUND)
   → onRouteResultReady
   → return {controller, action, routeInfo}

2. MeowBase::webRun()
   new $info['controller']($meow, $info['routeInfo'])
   $controller->{$info['action']}()
```

| Step | Who | What |
|------|-----|------|
| Cache lookup | `Router::loadControllerFromCache` | Key = `METHOD` + normalized path, for example `POST /notes`. Query and host are not part of the key. Skipped when `cacheEnable` is false. A security result other than SKIP never reads this cache. |
| Register | `register` | Append a `RouteHandler` or `Middleware` (order matters) |
| Match | each `handle()` | RouteHandler: normalize path, `match()`, check methods, write `$this->routeInfo`, walk `$link` with remainder `$relUrl`. Middleware: filter or return a result |
| Win | first success array | Early-exit; `route()` returns a class-string recipe; later hops are not called |
| Skip | `ROUTE_EXP_SKIP` (`0`) | Continue to the next hop (path miss, method miss, or hit with no next hop) |
| Special | other `ROUTE_EXP_*` int | Stop; `RouteException::handle(code)` |
| Fallback | `RouteException` | 404 / error / redirect / prohibited / unknown → `ExceptionController` action |
| Cache store | `saveControllerToCache` | Persist `{controller, method, routeInfo}` when cache enabled |

## Security pipeline

`buildSecurityChain()` is off until the application calls it. The chain runs at the start of `route()`, before the route cache and the handlers. The first result other than `ROUTE_EXP_SKIP` becomes the route result.

Order: trusted client IP, CORS, rate limit, body size / JSON content type, then `AuthMiddleware` when a `UserManager` is passed.

```php
$meow->router->buildSecurityChain($users); // omit $users to skip auth
$recipe = $meow->router->route();
```

| Piece | Behavior |
|---|---|
| Trusted proxies | `Request::applyTrustedProxies()`. An empty list ignores `X-Forwarded-For`. |
| CORS | Empty `origins` does not handle `OPTIONS`. A listed origin on `OPTIONS` returns 204 and stops. Any other present origin is 403. |
| Rate limit | Fixed window. HTTP 429 sets `Retry-After` to the window in seconds. |
| Body | `Content-Length` above `maxBytes` is 413. `requireJson` checks `POST`, `PUT`, and `PATCH`. |
| Auth | See [UserCtrl](UserCtrl.md). A route-level `AuthMiddleware` can narrow the site method list. |
| Headers | `SecurityHeaders::apply()` runs in `webRun()` immediately before the single `send()`. |

A security middleware must not link to the next security middleware. The router walks the list. Returning `ROUTE_EXP_SKIP` continues.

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

$router->register(new ExactRouteHandler($meow, '/login', $leaf, 'GET'));
$router->register(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->register(new PrefixRouteHandler($meow, '/api', $leaf));
$recipe = $meow->router->route();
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

### `match(string $path): ?array`

Subclasses implement **path matching only**. `handle()` already normalized `$path` and (for RouteHandler) checked HTTP methods. Middleware has no `match()`.

The return type is unified; the **keys** are not.

| Return | Meaning |
| --- | --- |
| `null` | Miss → `handle()` returns `ROUTE_EXP_SKIP` |
| `array` | Hit → stored as `routeInfo['params']`; then remainder / `$link` walk |

That array is **path params** (`string => string`) only — not the hop’s full `routeInfo` (`handler`, `hookPath`, `httpMethod`, …). Those fields are written later in `handle()`.

Built-in hit shapes:

| Class | Hit return | Example |
| --- | --- | --- |
| `ExactRouteHandler` | `[]` (no keys) | `/users` → `[]`; `/users/1` → `null` |
| `PrefixRouteHandler` | always `'rest'` (**no** leading `/`) | `/api` → `['rest' => '']`; `/api/v1/users` → `['rest' => 'v1/users']`; `/apiv2` → `null` |
| `PatternRouteHandler` | named captures from `{name}` / `{name:regex}` | `/users/{id}` + `/users/abc` → `['id' => 'abc']`; `/files/{path:.*}` + `/files/a/b.txt` → `['path' => 'a/b.txt']` |

`rest` is the **only reserved key**. `remainingPath()` uses it to compute the next hop’s `$relUrl`: empty rest → `""`; otherwise `'/' . rest`. Exact and Pattern have no `rest`, so leftover is always `""`.

How `handle()` uses `match()`:

```text
handle($relUrl)
  method miss → ROUTE_EXP_SKIP
  path = ($relUrl === "") ? request getPath() : $relUrl
  path = normalizePath(path)
  params = match(path)          // null | assoc array of string params
  params === null → ROUTE_EXP_SKIP
  nextRel = remainingPath(params)   // only looks at params['rest']
  write $this->routeInfo (includes params as-is)
  walk $link with the same nextRel (first non-SKIP)
```

A custom `match()` may return any assoc array of string params. Include `rest` only if this hop peels a prefix and should forward a remainder. Do not return a Controller, a success `{controller, method, routeInfo}` array, or a `ROUTE_EXP_*` int from `match()` — those belong on `handle()`.

```php
final class LocaleRouteHandler extends RouteHandler {
    public function match(string $path): ?array {
        // /en/sales → ['lang' => 'en', 'rest' => 'sales']
        if (preg_match('#^/(en|zh)(?:/(.*))?$#', $path, $m) !== 1) {
            return null;
        }
        return ['lang' => $m[1], 'rest' => $m[2] ?? ''];
    }
}
```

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

### `handle()` return values

`RouteHandler::handle()` and `Middleware::handle()` share the same result type: `int|array`. They must **not** return a `Controller` instance. `MeowBase::webRun()` is the place that does `new $class($meow, $routeInfo)`.

#### `int` — `ROUTE_EXP_*`

`ROUTE_EXP_SKIP` (`0`) continues (next sibling, then next top-level hop). Any other int is **terminal** for `Router::route()` (`RouteException::handle`).

SKIP cases:

- Path miss (`match()` returned `null`) or HTTP method miss.
- Hit (or Middleware default) with no next hops, or every next hop SKIP.
- A child returns SKIP and no later sibling succeeds.

#### Success `array`

Required keys: `controller`, `method`, `routeInfo`.

```php
[
    'controller' => ProdController::class,  // class-string, not an instance
    'method'     => 'sendHTML',            // "" → "run"
    'routeInfo'  => [ /* this hop’s $this->routeInfo, then child hops */ ],
]
```

- `controller`: string class name of a `Controller` subclass.
- `method`: action name. Empty → `"run"`.
- `routeInfo`: list of hop entries, **outermost first**. Assemble with `array_merge([$this->routeInfo], $child['routeInfo'])`. A leaf uses `[$this->routeInfo]` after writing `$this->routeInfo`.

`$router->routeInfo` is that accumulated list. Each element **is** that hop’s `$this->routeInfo`. RouteHandler entries include `handler`, `hookPath`, `params` (the `match()` array), `relUrl`, `nextRelUrl`. Middleware entries include at least `handler`, `relUrl`. The hop result’s `method` is the controller action; do not confuse it with the HTTP verb.

Invalid success array (missing keys, `controller` not a Controller class, `routeInfo` not a list) or a missing/non-public action → `ROUTE_EXP_ERROR` at Router.

### Custom subclass

Extend `RouteHandler`, implement `match(string $path): ?array` as above (`null` or a params array). Constructor is `(MeowBase, hookPath, $link = null, methods='*')`. You may override `handle()`; `match()` stays abstract. A leaf Middleware returns the success array — RouteHandler does not instantiate a Controller.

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

$meow->router->register(new HomeRouteHandler($meow, '/', $leaf));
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
$router->register(new ExactRouteHandler($meow, '/', $leaf, 'GET'));
$router->register(new PrefixRouteHandler($meow, '/api', $leaf));
// Prefix /api does not match /apiv2
// No handler matches → route() → RouteException::ROUTE_EXP_NOT_FOUND → Controller
$controller = $router->route();
```

### 2. Pattern params vs `ROUTE_EXP_SKIP` chain

Only the hop whose `match()` succeeds and whose methods allow the request should return a success array; others return `ROUTE_EXP_SKIP` so the chain continues.

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;

$router->register(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->register(new ExactRouteHandler($meow, '/', $leaf));
// GET /users/42 → Pattern wins; routeInfo[0]['params']['id'] === '42'
// GET /other → both SKIP → 404 fallback
// HEAD /users/42 with methods 'GET' only → SKIP (HEAD not implied by GET)
```

### 3. Enable cache and show cache-hit path

Cache lookup and save happen **inside** `Router::route()`. With `cacheEnable`, a hit skips hop iteration. After the registered routes change, call `$meow->router->clearCache()` so an old recipe is not reused.

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;

// Config: meow-data/config/Router/000-Router.php
// cacheEnable and cacheExpire sit under an inner "Router" key.
// Router::__construct reads that inner key. A top-level key still wins.
// 'cacheEnable' => true, 'cacheExpire' => 3600

$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->register(new ExactRouteHandler($meow, '/', $leaf));

// First request: miss → hops run → saveControllerToCache
$recipe = $router->route();

// Later request with the same method and path (cache key = "POST /notes"):
$recipe = $router->route(); // onRouteCacheHit; hops skipped
```

Disable cache for volatile routes or while debugging:

```php
$router = new Router($meow, ['cacheEnable' => false]);
// loadControllerFromCache() always returns null
```

### 4. Custom `RouteException` / fallback behavior

`RouteException::handle()` returns a success-shaped array `{controller, method, routeInfo}`. Defaults use `ExceptionController` actions `notFound`, `redirect`, `prohibited`, `error`, `unknown`. Override the controller class or the code→action map in the constructor.

```php
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Controller\ExceptionController;

$ex = new RouteException($meow, ExceptionController::class, [
    RouteException::ROUTE_EXP_ERROR => 'error',
]);
$notFound = $ex->handle(RouteException::ROUTE_EXP_NOT_FOUND);
// ['controller' => ExceptionController::class, 'method' => 'notFound', 'routeInfo' => []]

$deny = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        return RouteException::ROUTE_EXP_PROHITBITED;
    }
};
$router->register(
    new ExactRouteHandler($meow, '/api/secure', $deny, 'GET')
);
```

Default codes: `ROUTE_EXP_SKIP` 0, `ROUTE_EXP_UNKNOWN` 1, `ROUTE_EXP_NOT_FOUND` 2, `ROUTE_EXP_REDIRECT` 3, `ROUTE_EXP_PROHITBITED` 4, `ROUTE_EXP_RATE_LIMIT` 5, `ROUTE_EXP_ERROR` 6, `ROUTE_EXP_UNAUTHORIZED` 7, `ROUTE_EXP_METHOD_NOT_ALLOWED` 8, `ROUTE_EXP_PAYLOAD_TOO_LARGE` 9, `ROUTE_EXP_UNSUPPORTED_MEDIA` 10, `ROUTE_EXP_PREFLIGHT` 11. Actions on `ExceptionController` prepare the response and return; they do not call `send()`. `webRun()` applies `SecurityHeaders`, then sends once.

## Common members (concise)

- `route()`: Iterates hops (and cache); returns `{controller, action, routeInfo}` without instantiating.
- `register()`: Adds a RouteHandler or Middleware to the list.
- `handle()`: On a hop — match/filter and return `ROUTE_EXP_*` or a success array (`controller`, `method`, `routeInfo`). Never a `Controller` instance.
- `match()`: Abstract on `RouteHandler`; `null` = miss, `array` = path params. Prefix uses reserved key `rest`.

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: public `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` and `$exceptionClass`. Protected `$lastError` may be readable via PropertyCtrl `__get` when applicable.*

*Constants available: `CACHE_TAG = "MEOW_ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | Initializes the router and cache settings. |
| `register`| `register(RouteHandlerInterface\|MiddlewareInterface $handler): int` | Registers a hop and returns its serial number. |
| `clearCache` | `clearCache(): ?bool` | Clears items tagged `MEOW_ROUTER`. |
| `loadControllerFromCache` | `loadControllerFromCache(): ?array` | Recipe `{controller, method, routeInfo}` or null. Key = uppercase method, a space, and the normalized path. |
| `saveControllerToCache` | `saveControllerToCache(array $result): ?bool` | Saves a success-shaped array. Called from `route()` on a hop win. |
| `route` | `route(): ?array` | `{controller, action, routeInfo}`. Events: `onRouteExceptionReady`, `onRouteCacheHit`, `onRouteComplete`, `onRouteResultReady`. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$controller`, `$action`, `$expCode`. `$cacheEnable` and `$cacheExpire` are writable.)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: Sets `$useException = true` by default in the constructor.*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath, RouteHandlerInterface\|MiddlewareInterface\|array\|null $link = null, string\|array $methods = '*')` | Bound route: path, next hop(s), and allowed methods. `$methods` last. |
| `__tostring` | `__tostring(): string` | Returns `[methods]:hookPath`. |
| `match` | `abstract match(string $path): ?array` | Path only. `null` = miss; `array` = path params (`string => string`). Exact `[]`; Prefix `['rest' => …]` (no leading `/`); Pattern named captures. Reserved key `rest` drives remainder. |
| `handle` | `handle(string $relUrl = ''): int\|array` | Normalize path (`""` = request `getPath()`), `match()`, check method, write `$this->routeInfo`, walk `$link` with remainder. Returns `ROUTE_EXP_*` or `{controller, method, routeInfo}`. Path/method miss or hit with no next hop → `ROUTE_EXP_SKIP`. Never a `Controller` instance. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$hookPath`, `$URL`, `$link`, `$methods`, `$routeInfo`)*

### `Paheon\MeowBase2\Router\Middleware` (Abstract)

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).* No HTTP `$methods`. Constructor: `__construct(MeowBase $meow, RouteHandlerInterface|MiddlewareInterface|array|null $link = null)`.

`handle()` is abstract. Subclasses typically return a success array (`'routeInfo' => [$this->routeInfo]` after writing `$this->routeInfo`), a terminal int, or `walkLink($relUrl)` (SKIP continues; other ints are terminal; success prepends `$this->routeInfo`). Empty `$link` → `ROUTE_EXP_SKIP`.

*(Read-only properties via `PropertyCtrl`: `$meow`, `$routeInfo`. `$link` is writable.)*

### Built-in: `Paheon\MeowBase2\Router\Handler\*`

| Class | `match()` behavior |
|---|---|
| `ExactRouteHandler` | `$path === $hookPath` → `[]`; else `null` |
| `PatternRouteHandler` | Compiled `{name}` / `{name:regex}`; named captures only (e.g. `['id' => '42']`); else `null` |
| `PrefixRouteHandler` | Prefix with boundary (`/api` ≠ `/apiv2`); `['rest' => '']` or `['rest' => 'v1/users']` (no leading `/`); else `null` |

### `Paheon\MeowBase2\Router\RouteException`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $controllerClass = ExceptionController::class, array $exceptionList = [])` | Fallback controller class and code→action map. |
| `handle` | `handle(int $exception, array $routeInfo = []): ?array` | Returns `{controller, method, routeInfo}` for the code. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$exceptionList`. `$currentExceptionCode` is writable.)*

*(Constants available: `ROUTE_EXP_SKIP` through `ROUTE_EXP_PREFLIGHT`, codes 0–11. `ROUTE_EXP_RATE_LIMIT` stays 5. `ROUTE_EXP_ERROR` stays 6.)*

## Config Reference

**File:** `config/Router/000-Router.php`

`cacheEnable` and `cacheExpire` in this file sit under an inner `Router` key. `Router::__construct` reads that inner key when the top-level array does not already set those flags. The file's `cacheExpire` is 3600. A top-level key passed to `new Router()` still wins. The other keys below are siblings of `ratelimit` and are read as `data['Router'][...]`.

| Key | Type | Default | Description |
|---|---|---|---|
| `Router.cacheEnable` | `bool` | constructor default `true` | Nested under the inner `Router` key. The constructor reads it unless a top-level `cacheEnable` is present. |
| `Router.cacheExpire` | `int` | constructor default `604800`; this file uses `3600` | Same nesting as `cacheEnable`. Seconds. |
| `trustedProxies` | `list<string>` | `[]` | Exact peer IPs allowed to supply a forwarded client address. Empty keeps `REMOTE_ADDR`. |
| `ratelimit` | `array` | file store, limit 60, window 3 | Defaults for `RateLimitMiddleware` when limit, window, or store are omitted. |
| `apiPrefix` | `string` | `/api` | Paths under this prefix get a JSON error body. `/apiv2` does not match. |
| `cors.origins` | `list<string>` | `[]` | Empty: no CORS headers, and `OPTIONS` keeps routing. A match echoes that origin, never `*`. |
| `cors.methods` / `cors.headers` | `list<string>` | GET…OPTIONS / Authorization, Content-Type, X-Api-Key | Sent on a matching preflight. |
| `body.maxBytes` | `int` | `1048576` | `Content-Length` above this is HTTP 413. The rest of the body is not read. |
| `body.requireJson` | `bool` | `false` | When true, `POST`, `PUT`, and `PATCH` must be `application/json`, with an optional charset. |
| `securityHeaders` | `array` | nosniff, DENY, no-referrer, `hsts` false | Applied by `webRun()` immediately before `send()`. `hsts` true sets `max-age=31536000`. |
