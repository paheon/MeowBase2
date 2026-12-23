# Core — Framework Initialization and Dependencies

[正體中文](../zh-Hant/Core.md)

## Design Philosophy

The Core group forms the foundation of the MeowBase2 framework. It is designed to be lightweight, modular, and explicit about its dependencies. Instead of relying on global state or singletons, MeowBase2 uses a dependency injection container to manage object lifecycles. The `MeowBase` class acts as the central hub, orchestrating the initialization of configuration, logging, profiling, and routing, while `Config` manages application settings loaded from the file system.

## How it works & when to use

- **Container**: Powered by PHP-DI, it manages the instantiation of services. It supports both shared instances (singletons) and transient bindings (new instance every time). It automatically registers default factories for core components.
- **Config**: Scans the `meow-data/config/` directory, merges all PHP configuration files, and caches the result for fast access. It provides path-based dot-notation-like access (using slashes) to configuration values.
- **MeowBase**: The main application entry point. When instantiated, it initializes the `Config`, sets up the `SysLog` and `Profiler`, and (in non-CLI environments) prepares the HTTP request/response lifecycle objects (`Request`, `Router`, `Response`). Calling `webRun()` executes routing to a controller recipe, instantiates the `Controller` with `routeInfo`, then `$controller->{$action}()` and `response->send()`.

You will interact with these classes during the bootstrap phase of your application (usually in `index.php` or a CLI script) and when you need to access configuration values or core services throughout your app.

## Lifecycle

Request path of `MeowBase::webRun()` (web / `webAccess = true`):

```text
MeowBase::webRun()
────────────────
1. optional ob_start()          (MeowBase config: outputBuffer)
2. triggerEvent("onBeforeRouting")
3. $info = Router::route()      (cache lookup is inside route())
4. triggerEvent("onAfterRouting")
5. triggerEvent("onBeforeController")
   new $info['controller']($meow, $info['routeInfo'])
   $this->response = $this->controller->{$info['action']}()
6. triggerEvent("onAfterController")
7. triggerEvent("onBeforeResponse")
   SecurityHeaders::apply()
   $this->response->send()
8. triggerEvent("onAfterResponse")
9. ob_end_flush() if a buffer is active
```

| Step | Who | What |
|------|-----|------|
| Buffer | `MeowBase::webRun()` | Start output buffering when `outputBuffer` is enabled |
| Before route | Event `onBeforeRouting` | App hooks (auth, locale, …) before routing |
| Resolve controller | `Router::route()` | Cache hit or hop walk → `{controller, action, routeInfo}` |
| After route | Event `onAfterRouting` | Post-routing hooks |
| Run controller | `MeowBase::webRun()` | Instantiates Controller with `routeInfo`, calls `$controller->{$action}()` |
| Send response | `MeowBase::webRun()` | `SecurityHeaders::apply()`, then the single `$meow->response->send()` (events `onBeforeResponse` / `onAfterResponse`) |
| Flush | `MeowBase::webRun()` | End/flush the output buffer |

**Bootstrap (constructor)** happens before `webRun()`: `Config::initialize()` + `loadConfig()`, `Container::invalidateServiceEntries()`, resolve `SysLog` and `Profiler`. If `webAccess` is true (default when not CLI), also create `Request`, `Router`, and `Response`. With `webAccess = false` (typical CLI), those HTTP objects stay `null` and you usually do **not** call `webRun()`.

**Before the constructor** the process loads Composer and builds `Container`. Construction registers Config, MeowBase, Profiler, and SysLog. Cache, CachedDB, Mail, and Queue factories stay unloaded until the first `get()` or `make()` of that service. `has()` still reports those services as present. A definition passed to `new Container([...])` is kept and the matching factory file is not loaded for that id. On this XAMPP PHP, OPcache is commented out (`zend_extension=opcache` in `php.ini`), so files that do load are parsed on every request. A cold CLI run, measured before this deferral, spent about 136 ms in `vendor/autoload.php` and another 144 ms in `new Container()` before `MeowBase::__construct` ran. Enabling OPcache for Apache (`zend_extension=opcache` and `opcache.enable=1`) keeps the compiled files in the server process. `opcache.enable_cli=1` does not speed the next `php.exe` by itself, because that cache dies with the process. Config loading is not the slow part: `MeowBase` calls `loadConfig(true)` unless `localConfig['checkUpdate']` is set, so a newer PHP config file rebuilds `MeowBase.conf`. Pass `checkUpdate` false to keep the serialized cache even when a PHP file is newer.

The security chain is not part of construction. Call `$meow->router->buildSecurityChain($users)` after bootstrap when the request should pass CORS, rate limit, body checks, and optional authentication. See [Router](Router.md).

## Usage

1. **Initialize the Container**: Create a new `Container` instance. This automatically registers default definitions.
2. **Retrieve Config**: Get the `Config` instance from the container (or let `MeowBase` resolve it).
3. **Instantiate MeowBase**: `new MeowBase($container, $config)` or `$container->get(MeowBase::class)`. Pass `webAccess: false` for CLI scripts that should skip Request/Router/Response.
4. **Register MeowBase** (if constructed manually): `$container->set(MeowBase::class, $meow)` so other services can resolve it.
5. **Register route handlers**: Prefer Exact / Pattern / Prefix with a leaf `Middleware` that returns `{controller, method, routeInfo}`, or a custom `RouteHandler` that implements `match()`.
6. **Run the Application** (web): Call `$meow->webRun()` to start the request lifecycle.

Config section keys for `getConfigByName()` have **no leading slash** — e.g. `'Queue'`, `'Cache'`, `'MeowBase'`.

## Examples

### 1. Full `index.php` bootstrap + route handler

Web entry: build Container → MeowBase → register a route handler → `webRun()`.

```php
require __DIR__ . '/vendor/autoload.php';

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;

$container = new Container();
$config = $container->get(Config::class);
$meow = new MeowBase($container, $config); // webAccess defaults to true when not CLI
$container->set(MeowBase::class, $meow);
CacheFactory::registerContainerBindings($container);
$meow->cache = $container->get(Cache::class);

final class HomeController extends Controller {
    public function run(): Response {
        $this->meow->response->content = '<h1>Hello MeowBase</h1>';
        return $this->meow->response;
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
$meow->router->register(new ExactRouteHandler($meow, '/', $leaf));

$meow->webRun();
```

### 2. CLI MeowBase with `webAccess = false`

No Request / Router / Response. Use Container + Config + SysLog / Profiler without `webRun()`.

```php
require __DIR__ . '/vendor/autoload.php';

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$config = $container->get(Config::class);
$meow = new MeowBase($container, $config, [], false); // force CLI-style: no HTTP objects
$container->set(MeowBase::class, $meow);

// $meow->request / router / response are null
$meow->log->sysLog('CLI job started', \Paheon\MeowBase2\SysLog\SysLog::DEBUG);
$meow->profiler->record('cli.job.begin', 'App');

// Do background work here (Queue worker, batch import, …)
// Do not call $meow->webRun() — it expects a Router.
```

### 3. Reading config + resolving SysLog from the container

```php
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\SysLog\SysLog;

$container = new Container();
$config = $container->get(Config::class);
// If Config was not yet loaded via MeowBase, initialize + load:
$config->initialize();
$config->loadConfig();

// Top-level section name — no leading slash
$queueConfig = $config->getConfigByName('Queue');
$cacheConfig = $config->getConfigByName('Cache');
$debug = $config->getConfigByPath('MeowBase/debug');

$log = $container->get(SysLog::class);
$log->sysLog('Queue driver: ' . ($queueConfig['driver'] ?? 'n/a'), SysLog::DEBUG);

// Same logger after MeowBase bootstrap: $meow->log
```

### 4. `clearAllCache()` after deploy

Clears items tagged `MEOWBASE2` and `MEOW_ROUTER` (route controller cache, etc.).

```php
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$meow = new MeowBase($container, $container->get(Config::class), [], false);

$ok = $meow->clearAllCache();
if ($ok) {
    $meow->log->sysLog('Deploy: all MeowBase/Router cache cleared', \Paheon\MeowBase2\SysLog\SysLog::DEBUG);
}
```

## Common members (concise)

- **MeowBase**: `webRun()`, `clearAllCache()`, `getCache()`, `$config`, `$container`, `$log`, `$profiler`, `$action`
- **Container**: `get()`, `singleton()`, `bind()`
- **Config**: `getConfigByPath()`, `setConfigByPath()`, `getConfigByName()`, `$data`

## Public API Reference

### `MeowBase`

| Method / Property | Description |
| :--- | :--- |
| `__construct(Container $container, Config $config, array $localConfig = [], ?bool $webAccess = null)` | Initializes the framework, config, profiler, logger, and web objects. |
| `clearAllCache(): ?bool` | Clears all cache tagged with `MEOWBASE2` and `MEOW_ROUTER`. |
| `webRun(): void` | Routes, instantiates the Controller with `routeInfo`, calls `$controller->{$action}()`, applies security headers, then `response->send()` once. |
| `getCache(): ?Cache` | Lazy-inits `$cache` from the container when it is still null. |
| `$devMode` (bool) | Development mode flag (accessible via magic getter). |
| `$webAccess` (bool) | Web access flag (accessible via magic getter). |
| `$container` (Container) | The DI container instance (accessible via magic getter). |
| `$config` (Config) | The configuration instance (accessible via magic getter). |
| `$profiler` (ProfilerInterface) | The profiler instance (accessible via magic getter). |
| `$log` (SysLog) | The system logger instance (accessible via magic getter). |
| `$cache` (?Cache) | The cache instance (accessible via magic getter). |
| `$request` (?Request) | The HTTP request instance (accessible via magic getter). |
| `$router` (?Router) | The router instance (accessible via magic getter). |
| `$controller` (?Controller) | The resolved controller instance (accessible via magic getter). |
| `$action` (?string) | Controller action method name set by `webRun()`. |
| `$response` (?Response) | The HTTP response instance (accessible via magic getter). |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |
| `EventList` | `registerEvent(string $event, callable $callback): int`<br>`triggerEvent(string $event, mixed $caller = null, array $args = []): ?array`<br>`unregisterEvent(string $event, int $handlerID = 0): bool` |


### `Container`

| Method | Description |
| :--- | :--- |
| `__construct(array $extraDefinitions = [])` | Creates the container and registers default definitions. |
| `singleton(string $abstract, mixed $concrete = null): void` | Registers a shared instance (first `get()` builds and caches). |
| `bind(string $abstract, mixed $concrete = null): void` | Registers a transient binding (each `get()` resolves a new instance). |
| `get(string $id): mixed` | Retrieves an entry from the container. |
| `static getDefinitions(): array` | Returns the default definitions for core services. |
| `invalidateCacheEntries(): void` | Clears cached `Cache` and `CachedDB` singletons. |
| `invalidateServiceEntries(): void` | Clears profiler and cache singleton caches after config reload. |
| `invalidateProfilerEntries(): void` | Clears cached profiler singletons. |
| `getContainer(): self` | Returns the container instance itself. |

### `Config`

| Method / Property | Description |
| :--- | :--- |
| `__construct()` | Initializes the config object and sets write protections. |
| `initialize(?string $configName = null, ?string $meowDocRoot = null, ?string $meowDataPath = null, ?string $meowAppPath = null): void` | Sets up paths and constants for configuration loading. |
| `loadConfig(bool $checkUpdate = false): array|null` | Loads and merges configuration. `false` uses the cache even when the PHP files are newer. |
| `getConfigByName(string $name): array` | Retrieves a top-level configuration array by its name. |
| `getConfigByPath(string $path): mixed` | Retrieves a configuration value using a slash-separated path (e.g., `MeowBase/debug`). |
| `setConfigByPath(string $path, mixed $value): bool` | Sets a configuration value using a slash-separated path. |
| `$data` (array) | Public property holding the fully loaded configuration array. |
| `$meowDataPath` (string) | Path to the `meow-data` directory (accessible via magic getter). |
| `$meowAppPath` (string) | Path to the `meow-app` directory (accessible via magic getter). |
| `$configPath` (string) | Path to the configuration directory (accessible via magic getter). |
| `$configName` (string) | Name of the configuration environment (accessible via magic getter). |
| `$configFileName` (string) | Path to the cached configuration file (accessible via magic getter). |
| `$initialized` (bool) | Whether the config has been initialized (accessible via magic getter). |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |


## Config Reference

The Core group relies on the `meow-data/config/MeowBase/000-MeowBase.php` file.

When `Config->loadConfig()` is called, it scans `meow-data/config/`, merges all PHP files within each subfolder into a single array, and caches the result in `meow-data/cache/config/`.

### `000-MeowBase.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `debug` | bool | `true` | Enables or disables debug mode for the system. |
| `timeZone` | string | `"Asia/Hong_Kong"` | Sets the default timezone for the application. |
| `sessionName` | string | `"meow"` | Defines the name of the session cookie. |
| `outputBuffer` | bool | `true` | Controls whether `MeowBase->webRun()` uses output buffering (`ob_start()`). |
| `htmlHeaderFlush` | bool | `true` | Determines if the output buffer should be flushed after headers are set. |
| `htmlHeaders` | array | `[...]` | Defines default HTTP headers to be sent with responses (e.g., `Connection`, `X-Powered-By`, `X-Frame-Options`). |
