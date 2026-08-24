# Router — Route handlers and model resolution

[正體中文](../zh-Hant/Router.md)

## Design Philosophy
MeowBase2's Router subsystem converts HTTP requests into application Models by iterating through registered route handlers until one returns a Model. It follows an early-exit pattern where the first handler to successfully match the route wins. If no handler resolves the route, a dedicated Exception Handler kicks in to provide default behavior (e.g., 404 Not Found).

## How it works & when to use
Use `Router` to map URLs to specific behaviors and responses in your web application. Typically used in conjunction with the [HTML](HTML.md) components (`Request` and `Response`), the `Router` is automatically instantiated by `MeowBase` if `webAccess` is enabled during bootstrap.

1. Handlers (`RouteHandler`) are registered via `registerRouteHandler`.
2. When `route()` is called, it iterates through all registered handlers.
3. The first handler to return a valid `Model` wins, terminating the search.
4. The resolved `Model` is then used by the application, often to generate a `Response`.
5. If an exception occurs, or no handler matches, `RouteException` provides fallback models based on codes like `ROUTE_EXP_NOT_FOUND` or `ROUTE_EXP_ERROR`.

The router also features built-in caching (`cacheEnable`, `cacheExpire`) to bypass the handler iteration for heavily accessed, unchanging routes. `MeowBase::run()` checks the cache before calling `route()`.

## Lifecycle

Early-exit chain: first `Model` wins; `ROUTE_EXP_OK` passes to the next handler.

```text
MeowBase::run() / app entry
───────────────────────────
1. getModelFromCache()          (if cacheEnable)
   → hit?  use cached Model, skip handlers
   → miss? continue

2. route()
   → ensure RouteException ready (onRouteExceptionReady)
   → foreach registered RouteHandler:
        handleRoute()
          · return Model        → early-exit (onRouteGenModel), stop loop
          · return ROUTE_EXP_OK → try next handler
          · throw Exception     → onRouteException → RouteException::handleException(code)
   → if still no Model          → onRouteNotFound → handleException(ROUTE_EXP_NOT_FOUND)
   → onRouteEnd
   → saveModelToCache(model)

3. App uses Model (Response, etc.)
```

| Step | Who | What |
|------|-----|------|
| Cache lookup | `Router::getModelFromCache` | Key = `request->getURL()`; skipped when `cacheEnable` is false |
| Register | `registerRouteHandler` | Append `RouteHandler` (order matters) |
| Match | each `handleRoute()` | Compare URL to `hookPath` / custom logic; `sitemap()` lists routes for sitemaps |
| Win | first `Model` return | Early-exit; later handlers are not called |
| Pass | `ROUTE_EXP_OK` (`0`) | Continue to the next handler |
| Fallback | `RouteException` | 404 / error / redirect / prohibited / unknown → default `Model` |
| Cache store | `saveModelToCache` | Persist resolved model class + `routeInfo` when cache enabled |

## Usage

When `MeowBase` initializes with `webAccess = true`, it creates the `Router` instance and makes it available at `$meow->router`. You must implement your own subclasses of the abstract `RouteHandler` to define your application's routing logic. By default, `RouteHandler` instances have `$useException = true` enabled for error handling.

```php
use Paheon\MeowBase2\Router\RouteHandler;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Model\Model;

class MyHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/home' => 'Home Page'];
    }

    public function handleRoute(): int|Model {
        $url = $this->meow->request->getURL();
        if ($url === $this->hookPath) {
            return new Model($this->meow);
        }
        return RouteException::ROUTE_EXP_OK; // continue to next handler
    }
}

$meow->router->registerRouteHandler(new MyHandler($meow, '/home'));
$model = $meow->router->route();
```

## Examples

### 1. Multiple handlers (Home, API, fallthrough 404)

Register specific handlers first; a catch-all that always returns `ROUTE_EXP_OK` (or no match) lets `RouteException` supply the 404 model.

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\RouteHandler;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Model\Model;

final class HomeHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/' => 'Home'];
    }

    public function handleRoute(): int|Model {
        if ($this->meow->request->getURL() === $this->hookPath) {
            return new Model($this->meow); // early-exit
        }
        return RouteException::ROUTE_EXP_OK;
    }
}

final class ApiHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/api' => 'API'];
    }

    public function handleRoute(): int|Model {
        if (str_starts_with($this->meow->request->getURL(), $this->hookPath)) {
            return new Model($this->meow);
        }
        return RouteException::ROUTE_EXP_OK;
    }
}

$router = new Router($meow, ['cacheEnable' => false]);
$router->registerRouteHandler(new HomeHandler($meow, '/'));
$router->registerRouteHandler(new ApiHandler($meow, '/api'));
// No handler matches → route() → RouteException::ROUTE_EXP_NOT_FOUND → Model
$model = $router->route();
```

### 2. hookPath match vs `ROUTE_EXP_OK` chain

Only the handler whose `hookPath` (or custom check) matches should return a `Model`; others must return `ROUTE_EXP_OK` so the chain continues.

```php
final class BlogHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/blog' => 'Blog'];
    }

    public function handleRoute(): int|Model {
        // Prefer comparing against $this->hookPath (set in the constructor)
        if ($this->meow->request->getURL() === $this->hookPath) {
            return new Model($this->meow);
        }
        return RouteException::ROUTE_EXP_OK; // pass to next registered handler
    }
}

$router->registerRouteHandler(new BlogHandler($meow, '/blog'));
$router->registerRouteHandler(new HomeHandler($meow, '/'));
// Request /blog → BlogHandler wins; HomeHandler never runs
// Request /other → both return ROUTE_EXP_OK → 404 fallback
```

### 3. Enable cache and show cache-hit path

`MeowBase::run()` looks up the cache before iterating handlers. With `cacheEnable`, a hit skips `route()`.

```php
use Paheon\MeowBase2\Router\Router;

// Config: meowbase-data/config/Router/000-Router.php
// 'cacheEnable' => true, 'cacheExpire' => 604800

$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->registerRouteHandler(new HomeHandler($meow, '/'));

// First request (same pattern as MeowBase::run):
$model = $router->getModelFromCache(); // miss → null
if ($model === null) {
    $model = $router->route();         // handlers run; saveModelToCache at end
}

// Later request with same request URL:
$cached = $router->getModelFromCache(); // hit → Model; skip handler iteration
if ($cached !== null) {
    $meow->model = $cached;
}
```

Disable cache for volatile routes or while debugging:

```php
$router = new Router($meow, ['cacheEnable' => false]);
// getModelFromCache() always returns null
```

### 4. Custom `RouteException` / fallback behavior

`RouteException` maps codes to method names or callables. Defaults return a plain `Model`. Override via the constructor map, or set `$meow->model` in an `onRouteNotFound` / `onRouteException` listener before the default handler runs.

```php
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Model\Model;

// A) Custom map — callables receive the RouteException instance
$ex = new RouteException($meow, [
    RouteException::ROUTE_EXP_NOT_FOUND => static function (RouteException $e): Model {
        return new Model($e->meow); // your 404 Model subclass
    },
    RouteException::ROUTE_EXP_ERROR => 'error', // keep built-in method name
]);
$notFound = $ex->handleException(RouteException::ROUTE_EXP_NOT_FOUND);

// B) Handler throws → route() catches, fires onRouteException, then handleException(code)
final class StrictApiHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/api/secure' => 'Secure'];
    }

    public function handleRoute(): int|Model {
        if ($this->meow->request->getURL() !== $this->hookPath) {
            return RouteException::ROUTE_EXP_OK;
        }
        throw new \RuntimeException('Forbidden', RouteException::ROUTE_EXP_PROHITBITED);
    }
}

// C) App-level override via event (MeowBase EventList)
$meow->registerEvent('onRouteNotFound', static function (array $args): void {
    /** @var MeowBase $m */
    $m = $args['caller'];
    $m->model = new Model($m); // skips default notFound() when already set
});
```

Default codes: `ROUTE_EXP_OK`, `ROUTE_EXP_UNKNOWN`, `ROUTE_EXP_NOT_FOUND`, `ROUTE_EXP_REDIRECT`, `ROUTE_EXP_PROHITBITED`, `ROUTE_EXP_ERROR`. Methods: `notFound()`, `redirect()`, `prohibited()`, `error()`, `unknown()`.

## Common members (concise)

- `route()`: Iterates handlers to find the winning `Model`.
- `registerRouteHandler()`: Adds a custom handler to the list.
- `handleRoute()`: The abstract method your handler must implement to check the current URL and return a `Model` or continue.

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: public `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` and `$exceptionClass`. Protected `$lastError` may be readable via PropertyCtrl `__get` when applicable.*

*Constants available: `CACHE_TAG = "ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | Initializes the router and cache settings. |
| `registerRouteHandler`| `registerRouteHandler(RouteHandler $handler): int` | Registers a route handler and returns its serial number. |
| `clearCache` | `clearCache(): ?bool` | Clears the router cache. **Source Warning:** This method is likely broken/miswired in the source code as it attempts to call `$this->cache` instead of `$this->meow->cache`. |
| `getModelFromCache` | `getModelFromCache(): ?Model` | Retrieves the model for the current request from cache if available. The cache key is generated via `$this->meow->request->getURL()`. |
| `saveModelToCache` | `saveModelToCache(Model\|String $model): ?bool` | Saves the resolved model into cache. This is called automatically at the end of `route()`. |
| `route` | `route(): Model` | Executes the routing process. **Side Effects:** Triggers MeowBase events (`onRouteExceptionReady`, `onRouteGenModel`, `onRouteException`, `onRouteNotFound`, `onRouteEnd`); calls `saveModelToCache` at the end. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$expCode`, `$cacheEnable`, `$cacheExpire`)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: Sets `$useException = true` by default in the constructor.*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath = '/')` | Initializes the route handler with a specific hook path. |
| `__tostring` | `__tostring(): string` | Returns the `$hookPath`. |
| `sitemap` | `abstract sitemap(): array` | Abstract method to return an array of routes for sitemap generation. |
| `handleRoute` | `abstract handleRoute(): int\|Model` | Abstract method to evaluate the route. Return a `Model` to stop routing, or an integer to pass. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$hookPath`, `$URL`)*

### `Paheon\MeowBase2\Router\RouteException`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $exceptionList = [])` | Initializes custom fallback handlers for exception codes. |
| `handleException` | `handleException(int $exception): ?Model` | Returns a default `Model` based on the specified exception code. |
| `notFound` | `notFound(): ?Model` | Handler for `ROUTE_EXP_NOT_FOUND`. |
| `redirect` | `redirect(): ?Model` | Handler for `ROUTE_EXP_REDIRECT`. |
| `prohibited` | `prohibited(): ?Model` | Handler for `ROUTE_EXP_PROHITBITED`. |
| `error` | `error(): ?Model` | Handler for `ROUTE_EXP_ERROR`. |
| `unknown` | `unknown(): ?Model` | Handler for `ROUTE_EXP_UNKNOWN`. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$exceptionList`, `$currentExceptionCode`)*

*(Constants available: `ROUTE_EXP_OK`, `ROUTE_EXP_UNKNOWN`, `ROUTE_EXP_NOT_FOUND`, `ROUTE_EXP_REDIRECT`, `ROUTE_EXP_PROHITBITED`, `ROUTE_EXP_ERROR`)*

## Config Reference

**File:** `config/Router/000-Router.php`

**WARNING:** The config file header comment mentions `enable` and `routes`, but the actual configuration array and the `Router` constructor expect `cacheEnable` and `cacheExpire`. The values below reflect the active keys.

| Key | Type | Default | Description |
|---|---|---|---|
| `cacheEnable` | `bool` | `true` | Controls whether the router checks and saves models in the cache. |
| `cacheExpire` | `int` | `604800` | Cache duration in seconds (default is 7 days). |
