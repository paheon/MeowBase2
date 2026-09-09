# RouteHandler `handle` + Middleware + remainder `$relUrl`

## Goal

Change routing so a hop **matches** (RouteHandler) or **filters** (Middleware), then either forwards the **remaining path** to `$link` or returns `int|array`. Neither RouteHandler nor Middleware instantiates a `Controller`. Router builds the Controller from the array; MeowBase calls the named action.

## Locked decisions

- Rename `handleRoute()` → `handle(string $relUrl = ''): int|array`.
- `$link` type: `RouteHandlerInterface|MiddlewareInterface|null`.
- `$dispatch` is **removed**.
- `$link === null` means this hop is last and must not call another hop.
- Built-in RouteHandler **hit + `$link === null`** → `ROUTE_EXP_SKIP` (Router tries the next **top-level** hop).
- Router may register a RouteHandler **or** Middleware as a top-level hop and always calls `handle()` with the default `$relUrl` (`""`).
- `RouteHandler::__construct`: `$methods` is the **last** parameter; `$link` may be `null`.
- Return `int` = `ROUTE_EXP_*`; return `array` = one pair `[ ControllerClass::class => "method" ]`.
- Missing/non-public action → `ROUTE_EXP_ERROR`. Empty/omitted method name → `"run"`.
- Remainder is a **string** `$relUrl`, not a previous RouteHandler object.
- No built-in `DispatchMiddleware`. An app Middleware `handle()` returns the `[Class => method]` array (or an int).

## Architecture

```text
Router::route()
  foreach registered hops (RouteHandler | Middleware):
    $result = $hop->handle()          // $relUrl default ""
    SKIP  → next registered hop
    other int → terminal (RouteException)
    array → new $class($meow); stop

RouteHandler::handle($relUrl)
  path = ($relUrl === "") ? request getPath() : $relUrl
  path = normalizePath(path)
  match(path) miss or HTTP method miss → SKIP (do not write routeInfo)
  hit → overlay routeInfo params; nextRel = remaining path
  if $link: return $link->handle(nextRel)
  else: SKIP and revert routeInfo snapshot   // B: not a leaf dispatcher

Middleware::handle($relUrl)
  subclass work (auth, etc.)
  if $link: return $link->handle($relUrl)   // same leftover; no path match
  else: return SKIP unless subclass returns int|array
```

Example: request `/en/sales/prod`

```text
Prefix /en  →  handle("/sales/prod")
  Prefix /sales  →  handle("/prod")
    Exact /prod  →  handle("")
      App Middleware  →  [ProdController::class => "sendHTML"]
```

Router: `new ProdController($meow)`. MeowBase: `$controller->sendHTML()`.

## Types

### `MiddlewareInterface`

File: `meowbase/Router/MiddlewareInterface.php`  
Namespace: `Paheon\MeowBase2\Router`

```php
public function handle(string $relUrl = ''): int|array;
```

### `RouteHandlerInterface`

File: `meowbase/Router/RouteHandlerInterface.php` (recreate)

```php
public function handle(string $relUrl = ''): int|array;
public function match(string $path): ?array;
```

Do **not** merge the two interfaces. `$link` is the union. `RouteHandler` implements `RouteHandlerInterface` only. `Middleware` implements `MiddlewareInterface` only.

### `Middleware` (abstract)

File: `meowbase/Router/Middleware.php`

```php
public function __construct(
    MeowBase $meow,
    RouteHandlerInterface|MiddlewareInterface|null $link = null
)
```

- Deny-write: `meow`, `link`.
- `useException = true`.
- Default `handle()`: if `$link !== null` return `$this->link->handle($relUrl)`; else return `ROUTE_EXP_SKIP`.
- Subclasses override `handle()` to return `[Class => "method"]`, a non-SKIP int, or to run checks then call `$this->link->handle($relUrl)`.

No HTTP `$methods` on Middleware.

### `RouteHandler`

```php
public function __construct(
    MeowBase $meow,
    string $hookPath,
    RouteHandlerInterface|MiddlewareInterface|null $link = null,
    string|array $methods = '*'
)
```

- No `$dispatch`. Remove `assertDispatch` rules that required a Controller class / forbade SKIP dispatch.
- Empty `$methods` list still throws (unchanged).
- `$methods` last so `new ExactRouteHandler($meow, '/login')` works. To pass methods without a link: `new ExactRouteHandler($meow, '/login', null, 'GET')`.
- Keep `normalizePath`, HTTP method check, `HEAD` is **not** implied by `GET`.
- Path source: `$this->meow->request->getPath()` only when `$relUrl === ""`. Never `getURL()`.

`PatternRouteHandler` constructor must use the same arity/order and forward `$link` / `$methods` to `parent::__construct`, then compile.

Exact / Pattern / Prefix `match()` behavior is unchanged (Prefix still sets `rest` without a leading slash).

## Remainder `$relUrl`

After a **hit**, compute `$nextRel` from the path that was matched (already normalized) and `match()` params:

| Matcher | Next `$relUrl` |
| --- | --- |
| Prefix, `params['rest'] === ''` | `""` |
| Prefix, `rest` non-empty | `'/' . rest` (e.g. `/sales/prod`) |
| Exact | `""` |
| Pattern (anchored full match of current path) | `""` |

Incoming `$relUrl` is normalized the same way as today’s hook path (collapse `//`, trim trailing slash except root). `""` is not normalized to `/` before “use request path”; only a non-empty `$relUrl` or the request path is normalized. After Prefix consumes `/en` from `/en`, next is `""`.

Middleware never recomputes remainder; it passes `$relUrl` through.

## Return values

### `int`

Same constants as `RouteExceptionInterface`. `ROUTE_EXP_SKIP` (0) continues. Any other int is **terminal** for `Router::route()` (existing `handleException` path). `handle()` must not return `Controller`.

SKIP cases:

- Path miss, method miss.
- RouteHandler hit and `$link === null`.
- Middleware default `handle()` and `$link === null`.
- Linked hop returns SKIP (bubbles to Router).

### `array`

Exactly one pair: string class name => string method name.

```php
[ ProdController::class => 'sendHTML' ]
```

- Method `""` → treat as `"run"`.
- Not exactly one pair, non-string key/value, class missing, or class not a `Controller` subclass → `ROUTE_EXP_ERROR`.
- Class loaded (or after `new`) and action is not a **public** method → `ROUTE_EXP_ERROR`. Prefer checking at Router when the array is received; if `class_exists` is true, fail before `new`. If the class is not loaded yet, fail after autoload / construct if the method is still missing.

## `routeInfo`

HTTP verb stays `'method'` (e.g. `GET`). Controller method is `'action'` (e.g. `sendHTML`). Do not overload `'method'` for both.

On a RouteHandler **hit** that will call `$link`, overlay:

- `handler` — `get_class($this)`
- `hookPath`
- `method` — request HTTP method
- `params` — previous params overlaid with this `match()` array (`rest` from this hop wins)
- `relUrl` — the path this hop matched
- `nextRelUrl` — string passed to `$link`

When a hop returns an **array**, Router also sets `dispatch` to that array and `action` to the method name (default `run`).

**Snapshot:** at the start of `RouteHandler::handle` and `Middleware::handle`, copy `routeInfo`. If this call returns `ROUTE_EXP_SKIP`, restore that snapshot so a failed or non-terminal hop does not leak into the next top-level hop. Terminal int/array keep the written `routeInfo`.

Miss (path/method) does not write `routeInfo` (restore snapshot; typically unchanged).

## Router

`registerRouteHandler` accepts `RouteHandlerInterface|MiddlewareInterface` (keep the method name). Return serial as today.

`route()` loop:

1. `$result = $hop->handle();` (no arguments).
2. `is_array($result)` → validate; `new $class($meow)`; `$meow->controller = …`; `onRouteGenController`; break.
3. `is_int($result) && $result !== SKIP` → existing terminal exception path (`handleException` still returns a `Controller`).
4. SKIP → next registered hop.
5. If no controller after the loop → `ROUTE_EXP_NOT_FOUND` as today.

Do not assign `$meow->model`. Do not change cache payload/key except that the object stored is still a Controller instance after Router constructs it.

## MeowBase

After routing, if `$this->controller` is set:

```php
$action = $this->router->routeInfo['action'] ?? 'run';
$this->response = $this->controller->$action();
```

Exception fallback controllers have no `action` → `run()`. `Controller::run()` stays the default implementation.

## Files

| File | Change |
| --- | --- |
| `meowbase/Router/MiddlewareInterface.php` | Create |
| `meowbase/Router/Middleware.php` | Create |
| `meowbase/Router/RouteHandlerInterface.php` | Recreate (`handle` + `match`) |
| `meowbase/Router/RouteHandler.php` | `$link`, no `$dispatch`, `handle($relUrl)`, remainder, snapshot |
| `meowbase/Router/Handler/PatternRouteHandler.php` | Constructor forwards `$link`, `$methods` last |
| `meowbase/Router/Handler/ExactRouteHandler.php` | No logic change beyond parent constructor |
| `meowbase/Router/Handler/PrefixRouteHandler.php` | Same |
| `meowbase/Router/Router.php` | Union register; `handle()`; array → `new $class` |
| `meowbase/MeowBase.php` | Call `action` instead of always `run()` |
| `tests/RouteHandlerTest.php` | New constructor, `handle()`, chains, SKIP on null link |
| `tests/RouterTest.php` | Leaf Middleware returns array; remainder chain |
| `tests/MeowBaseTest.php` | Named action if needed |
| `example/demo.php` | Replace `handleRoute` / dispatch class strings |
| `docs/user-guide/en/Router.md`, `zh-Hant/Router.md` | Document new API |
| `docs/user-guide/en/Core.md`, `zh-Hant/Core.md` | MeowBase calls `action` |

PHP headers: `@author Vincent Leung <meow@paheon.com>`, `@license MIT`, `@package` matching namespace.

## Testing (required cases)

- `handle("")` uses request path; nested `handle("/sales/prod")` does not use the original full path.
- Prefix `/en` + Prefix `/sales` + Exact `/prod` + Middleware returning `[Controller::class => 'sendHTML']` on `/en/sales/prod`.
- Hit + `$link === null` → SKIP; next top-level hop can still win.
- Path/method miss → SKIP; `routeInfo` unchanged.
- Chain inner miss → SKIP; `routeInfo` restored; later top-level hop can win.
- Array with empty method → MeowBase calls `run()`.
- Missing public action → `ROUTE_EXP_ERROR` (Router exception path).
- Construct rejects empty methods list.
- Pattern still compiles `{id}`, `{id:\d+}`, `{path:.*}`; bad patterns still throw at construct.
- Prefix `/api` does not match `/apiv2`; remaining `/api/v1` → nextRel `/v1`.
- Router top-level Middleware `handle()` that returns an array instantiates Controller.
- Do not call `handleRoute` anywhere in `meowbase/` or `tests/`.

## Out of scope

- Built-in class whose only job is to hold `[Class => method]` (app Middleware does that).
- `sitemap()`.
- Changing `ROUTE_EXP_*` values or `ROUTE_EXP_PROHITBITED` spelling.
- Changing route cache key/payload shape beyond storing the constructed Controller.
- 405 on method miss (still SKIP).

## Migration

Before:

```php
new ExactRouteHandler($meow, '/login', LoginController::class, 'GET');
$handler->handleRoute();
```

After:

```php
$leaf = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        return [LoginController::class => 'run'];
    }
};
new ExactRouteHandler($meow, '/login', $leaf, 'GET');
$handler->handle();
```
