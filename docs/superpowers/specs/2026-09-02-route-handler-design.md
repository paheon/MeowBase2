# RouteHandler subclasses — Exact, Pattern, Prefix

Date: 2026-09-02  
Status: draft for user review (revised; not yet implemented)

## Goal

Ship three concrete `RouteHandler` subclasses so applications can register URL routes without writing a custom handler for every path. Matching follows a small, explicit set of rules inspired by lightweight pattern routers: `{id}`, `{id:\d+}`, `{file:.*}`, HTTP method as a shared property, first-match wins.

Keep the existing Router chain. One handler instance is one route. Register many; `Router::route()` walks them in order.

## Decisions (locked)

| Topic | Choice |
| --- | --- |
| Ownership | One handler instance = one route; first match wins |
| v1 classes | Exact + Pattern + Prefix. HTTP method is a shared property, not a fourth class. No SubRouter |
| Layers | Two layers only: abstract `RouteHandler` (shared bind + `handleRoute()`) → three concrete classes that implement `match()`. No `BoundRouteHandler` |
| Handler location | `meowbase/Router/Handler/` namespace `Paheon\MeowBase2\Router\Handler` |
| On match | Instantiate `new $controllerClass($meow)`, or return a non-SKIP `ROUTE_EXP_*` int as a terminal special |
| Method miss (path hits, verb does not) | Return `ROUTE_EXP_SKIP`; try the next handler. No 405 in v1 |
| Pass-through code | Rename `ROUTE_EXP_OK` → `ROUTE_EXP_SKIP` (`0`). No `ROUTE_EXP_OK` alias |
| Request target | Match **path only** via `$meow->request->getPath()`, not `getURL()` |
| Routing target | `Controller` (not `Model`). Align `handleRoute()` and `Router::route()` |

## Current code this design fixes

Today `Router::route()` assigns `$meow->model = $handler->handleRoute()` and only breaks on `instanceof Model`. Non-zero exception ints fall through like a miss. `RouteHandler::handleRoute()` still types `int\|Model` while `RouteHandlerInterface` already says `int\|Controller`. `MeowBase::run()` already uses `$meow->controller`.

`ROUTE_EXP_OK` (`0`) is easy to misread as “routing succeeded.” It only means “this handler does not claim the request.” Rename it to `ROUTE_EXP_SKIP` on `RouteExceptionInterface` (and all call sites: `RouteException`, `Router`, tests, user-guide). Numeric value stays `0`.

This work must make the loop honor:

| `handleRoute()` return | Router |
| --- | --- |
| `Controller` | Win; set `$meow->controller`; fire `onRouteGenModel`; stop |
| `ROUTE_EXP_SKIP` (`0`) | Not this handler; next |
| Other `ROUTE_EXP_*` int | Special match; stop; set `expCode`; fire `onRouteException`; if controller still null, `RouteException::handleException($code)` |
| Thrown `\Exception` | Same as today: set `expCode` / `lastError`, fire `onRouteException`, then `handleException` if controller still null |

If the loop ends with no controller, keep the existing not-found path (`onRouteNotFound` then `handleException(ROUTE_EXP_NOT_FOUND)`).

Keep the event name `onRouteGenModel` (do not rename in v1). Do not assign `$meow->model` from the router loop.

Router `$expCode` also starts as `ROUTE_EXP_SKIP` (`0`): no special yet. After a Controller win it stays `SKIP` (no exception). After a terminal special it becomes that code.

## Architecture

Two layers:

```text
RouteHandler  (abstract, meowbase/Router/RouteHandler.php)
    construct(meow, hookPath, dispatch, methods='*')
    handleRoute()  — normalize path, method check, match(), routeInfo, dispatch
    sitemap(): array
    abstract match(string $path): ?array
        │
        ├── Handler\ExactRouteHandler     /users
        ├── Handler\PatternRouteHandler   /users/{id}, /users/{id:\d+}, /files/{path:.*}
        └── Handler\PrefixRouteHandler    /api  →  /api and /api/...  (not /apiv2)
```

Exact and Prefix only implement `match()` (inherit the constructor). Pattern’s constructor calls `parent::__construct(...)` then compiles the regex.

Custom handlers still extend `RouteHandler` and normally only implement `match()`. They may override `handleRoute()`; `match()` stays abstract so they must still provide it (return `null` if unused).

### Files and namespaces

| Path | Namespace | Role |
| --- | --- | --- |
| `meowbase/Router/RouteHandler.php` | `Paheon\MeowBase2\Router` | Abstract base: constructor, `handleRoute()`, `sitemap()`, abstract `match()` |
| `meowbase/Router/RouteHandlerInterface.php` | same | `handleRoute(): int\|Controller` and `sitemap(): array` |
| `meowbase/Router/RouteExceptionInterface.php` | same | Rename `ROUTE_EXP_OK` → `ROUTE_EXP_SKIP` |
| `meowbase/Router/Handler/ExactRouteHandler.php` | `Paheon\MeowBase2\Router\Handler` | Exact path match |
| `meowbase/Router/Handler/PatternRouteHandler.php` | same | `{name}` / `{name:regex}` compile + match |
| `meowbase/Router/Handler/PrefixRouteHandler.php` | same | Prefix match with `rest` param |
| `meowbase/Router/Router.php` | `Paheon\MeowBase2\Router` | Controller loop; terminal non-SKIP ints; `setRouteInfo()` |
| `tests/RouteHandlerTest.php` | — | New |
| `tests/RouterTest.php` | — | Align to Controller; SKIP vs special-code chain cases |

No `BoundRouteHandler.php`. PSR-4 already maps `Paheon\MeowBase2\` → `meowbase/`. No composer change.

User-guide (`docs/user-guide/en/Router.md`, zh-Hant, and Model.md examples that return the old constant) is updated in implementation.

## Construction and properties

```php
RouteHandler::__construct(
    MeowBase $meow,
    string $hookPath,
    string|int $dispatch,
    string|array $methods = '*'
)
```

This **replaces** the current `(MeowBase $meow, string $hookPath = '/')` constructor. `$dispatch` is required. `$hookPath` has no default (callers always pass a path; use `'/'` for a root Prefix catch-all).

- `$hookPath` is normalized at construct (see Path normalization) and stored on `$this->hookPath`. `Url` is built from the normalized path.
- `$dispatch` is either:
  - a `Controller` class name (including `Controller` itself), or
  - a non-zero `ROUTE_EXP_*` int (redirect, prohibited, error, unknown, or any other non-SKIP int).
- `$methods`:
  - `'*'` (string) = all HTTP methods
  - a string like `'GET'` = that method only
  - a list like `['GET', 'POST']` = any of those methods
  - compared case-insensitively against `$meow->request->info['Method']` after `strtoupper`
  - `HEAD` is **not** implied by `GET`; list `['GET', 'HEAD']` if both are needed
  - empty array is invalid at construct

Deny-write: `meow`, `hookPath`, `URL`, `dispatch`, `methods` (and Pattern’s compiled regex).

### Construct-time errors

Set `lastError` and `throwException()` (RouteHandler already sets `$useException = true`):

- `$dispatch === ROUTE_EXP_SKIP` (`0`)
- empty class name
- string `$dispatch` where `class_exists` is true but `is_a($dispatch, Controller::class, true)` is false
- empty `$methods` array
- Prefix / Exact: no extra compile
- Pattern: see Pattern compilation

If the class is not loaded yet (`class_exists` false), construction succeeds. Failure happens at match time (see Dispatch).

## Path normalization

Apply to both `hookPath` (at construct) and the request path (in `handleRoute`):

1. If the path is `''`, use `'/'`.
2. Collapse `//` to `/` (repeat until stable).
3. `rtrim($path, '/')` except keep `'/'` as root.

So `/users/` and `/users` are the same Exact. Query string is never part of the match (`getPath(false)`).

Prefix `'/'` matches every path; register it last if used as a catch-all.

## `handleRoute()` (on `RouteHandler`)

```text
path = normalize(request->getPath())
params = match(path)
if params is null          → ROUTE_EXP_SKIP
if method not allowed      → ROUTE_EXP_SKIP
write routeInfo
if dispatch is int         → return that int
if class missing / not Controller → lastError, throwException
return new $class($meow)
```

Method is read from `$this->meow->request->info['Method']` (empty method vs a restricted list = miss → `ROUTE_EXP_SKIP`).

### `routeInfo` on hit

`$routeInfo` is on Router’s deny-write list, so handlers must not assign it through `__set`. `RouteHandler::handleRoute()` calls a new `Router::setRouteInfo(array $info): void` **before** instantiate/return:

| Key | Value |
| --- | --- |
| `handler` | `get_class($this)` |
| `hookPath` | normalized hook path (pattern string for Pattern, not the compiled regex) |
| `method` | request method string |
| `params` | array from `match()` (`[]` for Exact) |
| `dispatch` | the constructor `$dispatch` (class name or int) |

`routeInfo` is not written on miss (`ROUTE_EXP_SKIP`).

`sitemap()` returns `[ $this->hookPath => $this->dispatch ]`.

## `match(string $path): ?array`

`$path` is already normalized. Return named params on hit, or `null` on miss. Public so tests can call it without a Request. Abstract on `RouteHandler`.

### ExactRouteHandler

Hit when `$path === $this->hookPath`. Params: `[]`.

### PatternRouteHandler

Compile **once** at construct from `hookPath`.

Token syntax:

| Token | Regex |
| --- | --- |
| `{id}` | `(?P<id>[^/]+)` |
| `{id:\d+}` | `(?P<id>\d+)` |
| `{file:.*}` | `(?P<file>.*)` |

Rules:

- Param names must match `^[A-Za-z_][A-Za-z0-9_]*$`.
- Duplicate names in one pattern → construct error.
- `{id:}` (empty custom regex) → construct error.
- Unmatched `{` / leftover `}` after parse → construct error.
- Literal segments are `preg_quote`d. Custom regex is inserted as-is (no extra wrapping).
- Compiled form: `#^` + pieces + `$#`. No `u` flag.
- If `preg_match` of the compiled pattern against `''` returns `false` (compile failure, e.g. `#` inside custom regex), construct error.
- Custom regex cannot contain `}` (parser stops at first `}`).
- `.` in `{file:.*}` matches slashes; `{id}` does not.

On match, return only **named** captures (integer capture indexes discarded). Values are strings.

### PrefixRouteHandler

Let `$prefix = $this->hookPath`.

- `$path === $prefix` → `['rest' => '']`
- `$prefix === '/'` → `['rest' => ltrim($path, '/')]` (root is a catch-all; rest of `/` is `''`)
- `$path` starts with `$prefix . '/'` → `['rest' => substr($path, strlen($prefix) + 1)]`
- otherwise miss

`/api` matches `/api` and `/api/v1` (`rest` = `v1`). It does **not** match `/apiv2`.

Register Exact and Pattern routes **before** a Prefix catch-all.

## Dispatch

After a successful match + method check:

- **Int** (not `ROUTE_EXP_SKIP`): return it. Router treats it as a terminal special. Typical use:

  ```php
  new ExactRouteHandler($meow, '/old-blog', RouteException::ROUTE_EXP_REDIRECT);
  new PrefixRouteHandler($meow, '/admin', RouteException::ROUTE_EXP_PROHITBITED);
  ```

- **String class:** if `!class_exists($class)` or `!is_a($class, Controller::class, true)`, set `lastError` and `throwException`. Do **not** return `ROUTE_EXP_SKIP` (that would hide a misconfigured route). Otherwise `return new $class($this->meow)`.

Constructor args of the Controller are only `(MeowBase $meow)`. Params live on `router->routeInfo['params']`, not on the constructor.

## Error handling (runtime)

- Path miss or method miss: `ROUTE_EXP_SKIP` only. Never 405 in v1.
- Planned specials: **return** the `ROUTE_EXP_*` int. Throw only for unexpected failures (bad dispatch class, bugs).
- Returned non-SKIP int: Router stops, sets `expCode`, fires `onRouteException`, then `handleException` if `$meow->controller` is still null. Apps can assign a controller in that event to skip the default.
- Thrown exceptions: keep the existing catch path.
- Keep the `ROUTE_EXP_PROHITBITED` spelling (existing constant). Do not add a corrected alias in v1.
- Do not keep `ROUTE_EXP_OK`.

`RouteException::handleException` is used as-is (including its current unknown-code fallback). Out of scope to rewrite that class except renaming the constant and keeping Controller return types (already Controller).

## Testing

`tests/RouteHandlerTest.php` plus updates to `tests/RouterTest.php`.

Use `new MeowBase($container, $config, [], true)` (the third argument is `$localConfig` array, not `webAccess`). Stub `$_SERVER['REQUEST_URI']` / `REQUEST_METHOD` before constructing MeowBase when `handleRoute()` needs a Request. Call `match()` directly for path-only cases.

Anonymous `RouteHandler` test doubles must pass `$dispatch` and implement `match()`.

Must cover:

- Exact hit / miss; `/users/` ≡ `/users`
- Pattern `{id}`, `{id:\d+}`, `{file:.*}`; digit constraint miss
- Prefix `/api` hits `/api` and `/api/v1`, misses `/apiv2`
- Prefix `/` catch-all (if used, last in chain)
- Method `GET` vs `POST` → `ROUTE_EXP_SKIP` so a later POST handler can win
- `$dispatch` = `ROUTE_EXP_REDIRECT` / `ROUTE_EXP_PROHITBITED` → Router stops and `handleException`
- Full chain: Exact + Pattern + Prefix catch-all
- `sitemap()` shape `[ hookPath => dispatch ]`
- Construct rejects `$dispatch = ROUTE_EXP_SKIP`
- Construct rejects empty pattern regex / unmatched `{`
- `routeInfo` keys on hit; not written on miss
- Router loop: Controller win; `ROUTE_EXP_SKIP` continues; non-SKIP int is terminal
- Existing `RouterTest` first-match case updated from Model to Controller
- `ROUTE_EXP_OK` is gone (no constant, no remaining references in framework PHP)

## Examples

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\RouteException;

$router->registerRouteHandler(new ExactRouteHandler($meow, '/login', LoginController::class, 'GET'));
$router->registerRouteHandler(new ExactRouteHandler($meow, '/old-blog', RouteException::ROUTE_EXP_REDIRECT));
$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\\d+}', UserController::class, 'GET'));
$router->registerRouteHandler(new PatternRouteHandler($meow, '/files/{path:.*}', FileController::class, ['GET', 'HEAD']));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/admin', RouteException::ROUTE_EXP_PROHITBITED));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', ApiController::class));
```

## Out of scope (v1)

- SubRouter / nested routers
- HTTP 405
- Decorator / table / FastRoute tree API
- Query-string matching
- `HEAD` implied by `GET`
- Renaming `onRouteGenModel` or `ROUTE_EXP_PROHITBITED`
- Keeping `ROUTE_EXP_OK` as a deprecated alias
- Rewriting router cache key/payload beyond what `route()` already calls (`saveControllerToCache` stays; cache still uses request URL as key)

## Implementation notes for Router.php

Minimal loop change (conceptual):

```php
$this->meow->controller = null;
$this->expCode = RouteException::ROUTE_EXP_SKIP;
try {
    foreach ($this->routeHandlerList as $handler) {
        $result = $handler->handleRoute();
        if ($result instanceof Controller) {
            $this->meow->controller = $result;
            $this->meow->triggerEvent('onRouteGenModel', $this->meow, ['router' => $this]);
            break;
        }
        if (is_int($result) && $result !== RouteException::ROUTE_EXP_SKIP) {
            $this->expCode = $result;
            $this->meow->triggerEvent('onRouteException', $this->meow, ['router' => $this]);
            if ($this->meow->controller === null) {
                $this->meow->controller = $this->routeException->handleException($this->expCode);
            }
            break;
        }
    }
} catch (\Exception $exp) {
    // existing catch body, assigning $meow->controller
}
```

Do not treat `0` as a Controller. Do not continue the loop after a non-SKIP int.

Add:

```php
public function setRouteInfo(array $info): void {
    $this->routeInfo = $info;
}
```

Custom `RouteHandler` subclasses may call the same method if they extract params.
