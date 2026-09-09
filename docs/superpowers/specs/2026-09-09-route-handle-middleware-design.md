# RouteHandler `handle` + Middleware + remainder `$relUrl`

## Goal

Change routing so a hop **matches** (RouteHandler) or **filters** (Middleware), then either forwards the **remaining path** to `$link` or returns `int` / a result array. Neither RouteHandler nor Middleware instantiates a `Controller`. Router builds the Controller from `controller` (class name); MeowBase calls `method`. Each hop has its own `$this->routeInfo`. A successful return’s `routeInfo` list **includes `$this->routeInfo`** (this hop) then the child’s `routeInfo`.

## Locked decisions

- Rename `handleRoute()` → `handle(string $relUrl = ''): int|array`.
- `$link` type: `RouteHandlerInterface|MiddlewareInterface|array|null`.
  - `array` is an ordered collection of RouteHandler and/or Middleware instances.
  - `null` or `[]` means this hop is last and must not call another hop.
- `$dispatch` is **removed**.
- Built-in RouteHandler **hit + no next hops** → `ROUTE_EXP_SKIP` (Router tries the next **top-level** hop).
- Router may register a RouteHandler **or** Middleware as a top-level hop and always calls `handle()` with the default `$relUrl` (`""`).
- `RouteHandler::__construct`: `$methods` is the **last** parameter.
- Success `array` shape (not `[Class => method]`):

```php
[
    'controller' => ProdController::class,  // class-string, not an instance
    'method'     => 'sendHTML',
    'routeInfo'  => [ /* $this->routeInfo, then child hops’ $this->routeInfo */ ],
]
```

- `int` remains `ROUTE_EXP_*` (`SKIP` continues; any other int is terminal).
- Missing/non-public action → `ROUTE_EXP_ERROR`. Empty/omitted `method` → `"run"`.
- Remainder is a **string** `$relUrl`.
- Each hop has `$this->routeInfo`. Returned `'routeInfo'` **includes `$this->routeInfo`**: `array_merge([$this->routeInfo], $child['routeInfo'])`.
- No built-in `DispatchMiddleware`. An app Middleware `handle()` returns the success array (or an int).

## `$link` as one hop or a list

Normalize at construct:

| Given `$link` | Next hops |
| --- | --- |
| `null` | none |
| `[]` | none |
| one RouteHandler or Middleware | `[ that hop ]` |
| `array` of hops | that list, in order |

Each element of an array `$link` must be `RouteHandlerInterface` or `MiddlewareInterface`. Anything else throws at construct.

**Walk:** after this hop is ready to forward, call each next hop in order with the same `$nextRel` (RouteHandler) or `$relUrl` (Middleware):

- `ROUTE_EXP_SKIP` → try the following sibling.
- other `int` → return it immediately (terminal).
- success `array` → prepend **`$this->routeInfo`** onto `$result['routeInfo']` and return.

If every sibling SKIP (or there are no next hops): return `ROUTE_EXP_SKIP`.

Same rule as Router’s top-level list: first non-SKIP wins. The array is **alternatives**, not “run every hop”.

Example: Prefix `/en` with `$link` = `[Prefix /sales, Prefix /blog]`. Request `/en/sales/prod` → remaining `/sales/prod` → Prefix `/sales` wins; Prefix `/blog` is not called.

## Architecture

```text
Router::route()
  foreach registered hops:
    $result = $hop->handle()
    SKIP  → next registered hop
    other int → terminal (RouteException)
    array → new $result['controller']($meow); setRouteInfo($result['routeInfo']); stop

RouteHandler::handle($relUrl)
  snapshot not required on Router.routeInfo (result carries routeInfo)
  path = ($relUrl === "") ? request getPath() : $relUrl
  path = normalizePath(path)
  match miss or HTTP method miss → SKIP
  hit → write $this->routeInfo; nextRel = remaining path
  return firstNonSkip(next hops, nextRel);
    on success array: routeInfo = array_merge([$this->routeInfo], $result['routeInfo'])

Middleware::handle($relUrl)
  write $this->routeInfo when this hop contributes
  default: firstNonSkip(next hops, same $relUrl);
    on success: routeInfo = array_merge([$this->routeInfo], $result['routeInfo'])
  subclass may return success array / int instead of forwarding
```

Example: request `/en/sales/prod`

```text
Prefix /en
  $link = Prefix /sales
    $link = Exact /prod
      $link = App Middleware
        sets $this->routeInfo; returns [
          'controller' => ProdController::class,
          'method' => 'sendHTML',
          'routeInfo' => [ $this->routeInfo ],
        ]
      Exact: array_merge([$this->routeInfo], child)
    Prefix /sales: array_merge([$this->routeInfo], child)
  Prefix /en: array_merge([$this->routeInfo], child)
```

Returned `routeInfo` is `[ $prefixEn->routeInfo, $prefixSales->routeInfo, $exact->routeInfo, $mw->routeInfo ]` (outermost first). Each element **is that hop’s `$this->routeInfo`**:

```php
[
    ['handler' => PrefixRouteHandler::class, 'hookPath' => '/en', 'params' => ['rest' => 'sales/prod'], 'relUrl' => '/en/sales/prod', 'nextRelUrl' => '/sales/prod'],
    ['handler' => PrefixRouteHandler::class, 'hookPath' => '/sales', 'params' => ['rest' => 'prod'], 'relUrl' => '/sales/prod', 'nextRelUrl' => '/prod'],
    ['handler' => ExactRouteHandler::class, 'hookPath' => '/prod', 'params' => [], 'relUrl' => '/prod', 'nextRelUrl' => ''],
    ['handler' => AppMiddleware::class, 'relUrl' => ''],
]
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

Do **not** merge the two interfaces. `RouteHandler` implements `RouteHandlerInterface` only. `Middleware` implements `MiddlewareInterface` only.

### Link type (shared)

```php
/** @param RouteHandlerInterface|MiddlewareInterface|list<RouteHandlerInterface|MiddlewareInterface>|null $link */
```

PHP parameter type: `RouteHandlerInterface|MiddlewareInterface|array|null`.

### `Middleware` (abstract)

File: `meowbase/Router/Middleware.php`

```php
public function __construct(
    MeowBase $meow,
    RouteHandlerInterface|MiddlewareInterface|array|null $link = null
)
```

- Deny-write: `meow`, `link` (normalized **list**), `routeInfo`.
- `useException = true`.
- `protected array $routeInfo = []`. On a successful contribution, set `$this->routeInfo` to this hop’s entry (`handler`, `relUrl`, …).
- Default `handle()`: first non-SKIP among `$this->link` with the same `$relUrl`; if none, `ROUTE_EXP_SKIP` (do not put this hop in the returned list).
- On success array from a child: `$result['routeInfo'] = array_merge([$this->routeInfo], $result['routeInfo']); return $result;`
- Leaf subclass that returns a success array without forwarding: `'routeInfo' => [$this->routeInfo]` (after writing `$this->routeInfo`).
- Subclasses may override `handle()` to return a success array, a non-SKIP int, or to check then walk `$this->link`.

No HTTP `$methods` on Middleware.

### `RouteHandler`

```php
public function __construct(
    MeowBase $meow,
    string $hookPath,
    RouteHandlerInterface|MiddlewareInterface|array|null $link = null,
    string|array $methods = '*'
)
```

- No `$dispatch`.
- Deny-write includes `routeInfo`. `protected array $routeInfo = []`.
- On **hit**, set `$this->routeInfo` to this hop’s entry before walking `$link`.
- Empty `$methods` list still throws.
- `$methods` last: `new ExactRouteHandler($meow, '/login')`; with methods and no link: `new ExactRouteHandler($meow, '/login', null, 'GET')`.
- Keep `normalizePath`, HTTP method check; `HEAD` is **not** implied by `GET`.
- Path source: `$this->meow->request->getPath()` only when `$relUrl === ""`. Never `getURL()`.
- On success from a child: `$result['routeInfo'] = array_merge([$this->routeInfo], $result['routeInfo']); return $result;`

`PatternRouteHandler` constructor uses the same arity/order, forwards `$link` / `$methods`, then compiles.

Exact / Pattern / Prefix `match()` is unchanged (Prefix `rest` has no leading slash).

Hops write **`$this->routeInfo`**, not `$meow->router->routeInfo`. Only Router copies the returned list onto `$router->routeInfo` from a successful result.

## Remainder `$relUrl`

After a **hit**, `$nextRel` from the matched (normalized) path and `match()` params:

| Matcher | Next `$relUrl` |
| --- | --- |
| Prefix, `params['rest'] === ''` | `""` |
| Prefix, `rest` non-empty | `'/' . rest` (e.g. `/sales/prod`) |
| Exact | `""` |
| Pattern (full match of current path) | `""` |

Incoming non-empty `$relUrl` is normalized like hook path (collapse `//`, trim trailing slash except root). `""` means “use request path” only at the top of `handle()`, not “treat as `/`”. After Prefix consumes `/en` from `/en`, next is `""`.

Every sibling in an array `$link` receives that **same** `$nextRel`.

Middleware does not recompute remainder; it passes `$relUrl` through.

## Return values

### `int`

`RouteExceptionInterface` constants. `ROUTE_EXP_SKIP` (0) continues. Any other int is **terminal** for `Router::route()`. `handle()` must not return a `Controller` instance.

SKIP cases:

- Path miss, method miss.
- Hit (or Middleware default) and no next hops, or every next hop SKIP.
- Child returns SKIP and no later sibling succeeds.

### Success `array`

Required keys: `controller`, `method`, `routeInfo`.

- `controller`: string class name of a `Controller` subclass (not an object).
- `method`: string action name. `""` → `"run"`.
- `routeInfo`: list of hop entries, **outermost first**. Each element **is that hop’s `$this->routeInfo`** (do not build a parallel structure). Assemble with `array_merge([$this->routeInfo], $child['routeInfo'])`. A leaf uses `[$this->routeInfo]`.

RouteHandler `$this->routeInfo` includes at least `handler`, `hookPath`, HTTP `httpMethod` (request verb; do not name this `method` — that key is the controller action on the **result**), `params`, `relUrl`, `nextRelUrl`. Middleware `$this->routeInfo` includes at least `handler`, `relUrl`.

Invalid success array (missing keys, `controller` not a Controller class, `routeInfo` not a list) → treat as `ROUTE_EXP_ERROR` at Router.

Class loaded and action not a **public** method → `ROUTE_EXP_ERROR` (check at Router before `new` if `class_exists`; otherwise after construct).

## Router `routeInfo` and `action`

On success:

```php
$this->setRouteInfo($result['routeInfo']);  // accumulated list
$this->action = $result['method'] === '' ? 'run' : $result['method'];
$class = $result['controller'];
$this->meow->controller = new $class($this->meow);
```

Add deny-write `action` on Router (string, default `'run'`). Exception fallback path leaves `action` as `'run'`.

`registerRouteHandler` accepts `RouteHandlerInterface|MiddlewareInterface` (keep the method name). Top-level list is **not** required to use the `$link` array type; registration stays one hop per call, in order (same first-non-SKIP walk).

`route()` loop:

1. `$result = $hop->handle();`
2. Success array → validate; instantiate; `onRouteGenController`; break.
3. Non-SKIP int → existing `handleException` path (still returns a `Controller`).
4. SKIP → next registered hop.
5. No controller → `ROUTE_EXP_NOT_FOUND` as today.

Do not assign `$meow->model`. Do not change route cache key/payload except storing the constructed Controller.

## MeowBase

```php
$action = $this->router->action ?? 'run';
$this->response = $this->controller->$action();
```

Exception fallback controllers → `run()`. `Controller::run()` stays the default implementation.

## Files

| File | Change |
| --- | --- |
| `meowbase/Router/MiddlewareInterface.php` | Create |
| `meowbase/Router/Middleware.php` | Create; `$link` list; default first-non-SKIP |
| `meowbase/Router/RouteHandlerInterface.php` | Recreate (`handle` + `match`) |
| `meowbase/Router/RouteHandler.php` | `$link` list, `$this->routeInfo`, `handle($relUrl)`, merge `[$this->routeInfo]` |
| `meowbase/Router/Handler/PatternRouteHandler.php` | Constructor forwards `$link`, `$methods` last |
| `meowbase/Router/Handler/ExactRouteHandler.php` | Parent constructor only |
| `meowbase/Router/Handler/PrefixRouteHandler.php` | Same |
| `meowbase/Router/Router.php` | Union register; `handle()`; success array → `new` + `action` |
| `meowbase/MeowBase.php` | Call `router->action` instead of always `run()` |
| `tests/RouteHandlerTest.php` | Constructor, `handle()`, list `$link`, accumulated `routeInfo` |
| `tests/RouterTest.php` | Leaf Middleware result array; sibling list |
| `tests/MeowBaseTest.php` | Named action if needed |
| `example/demo.php` | Replace `handleRoute` / dispatch class strings |
| `docs/user-guide/en/Router.md`, `zh-Hant/Router.md` | Document new API |
| `docs/user-guide/en/Core.md`, `zh-Hant/Core.md` | MeowBase calls `action` |

PHP headers: `@author Vincent Leung <meow@paheon.com>`, `@license MIT`, `@package` matching namespace.

## Testing (required cases)

- `handle("")` uses request path; nested `handle("/sales/prod")` does not use the original full path.
- Prefix `/en` + Prefix `/sales` + Exact `/prod` + Middleware returning the success array on `/en/sales/prod`; returned `routeInfo` is `[ $en->routeInfo, $sales->routeInfo, $prod->routeInfo, $mw->routeInfo ]`.
- `$link` array: Prefix `/en` with `[Exact /wrong, Exact /prod + leaf]`; `/en/prod` hits the second sibling; first sibling SKIP does not appear in `routeInfo`.
- Hit + `$link === null` → SKIP; next top-level hop can still win.
- Path/method miss → SKIP.
- Inner list all SKIP → SKIP; later top-level hop can win.
- Empty `method` → MeowBase calls `run()`.
- Missing public action → `ROUTE_EXP_ERROR`.
- Construct rejects empty methods list and rejects `$link` array elements that are not hops.
- Pattern still compiles `{id}`, `{id:\d+}`, `{path:.*}`; bad patterns still throw at construct.
- Prefix `/api` does not match `/apiv2`; remaining `/api/v1` → nextRel `/v1`.
- Router top-level Middleware returning a success array instantiates Controller.
- No `handleRoute` in `meowbase/` or `tests/`.

## Out of scope

- Built-in class whose only job is to hold controller + method (app Middleware does that).
- Running **every** hop in a `$link` array (it is first-non-SKIP, like Router).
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
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => LoginController::class,
            'method' => 'run',
            'routeInfo' => [$this->routeInfo],
        ];
    }
};
new ExactRouteHandler($meow, '/login', $leaf, 'GET');
$handler->handle();

new PrefixRouteHandler($meow, '/en', [
    new PrefixRouteHandler($meow, '/sales', $salesLeaf),
    new PrefixRouteHandler($meow, '/blog', $blogLeaf),
]);
```
