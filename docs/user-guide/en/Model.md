# Model — Application logic base class

[正體中文](../zh-Hant/Model.md)

## Design Philosophy

The `Model` class serves as the foundational base class for all application models in MeowBase2. It provides a standard structure for models that are resolved by the `Router` and executed during the `MeowBase` request lifecycle. By extending this class, developers gain automatic access to the core `MeowBase` instance, property protection via `PropertyCtrl`, and standardized error handling via `ErrorCtrl`.

## How it works & when to use

During a web request, the [Router](Router.md) iterates through registered `RouteHandler`s until one returns an instance of a `Model` (or a subclass). Once resolved, `MeowBase::run()` stores the model on `$meow->model` but **does not automatically invoke** `model->run()` — that call is currently commented out in `MeowBase::run()`:

```php
//$this->response = $this->model->run();
```

Your application must call `$meow->model->run()` explicitly, for example by attaching a listener to the `onBeforeRunModel` event. This remains the case unless/until the framework call is uncommented.

The default `run()` method simply triggers `onModelRunBegin` and `onModelRunEnd` events on the `MeowBase` instance, allowing you to hook into the model's lifecycle.

**When to use:**
- As the base class for all your application's controllers or business logic models.
- When you need a standardized way to handle requests resolved by the `Router`.

## Lifecycle

How a Model fits into the web request path:

```text
HTTP request
    │
    ▼
MeowBase::run()
    │  onBeforeRouting
    ▼
Router::getModelFromCache() / route()
    │  returns Model subclass
    ▼
onBeforeRunModel  ──►  (app) $meow->model->run()
                            │
                            ├─ onModelRunBegin
                            ├─ subclass business logic
                            ├─ set $meow->response content
                            ├─ (optional) $meow->response->send()
                            └─ onModelRunEnd
    │
    ▼
onBeforeResponse / onAfterProcessResponse
```

| Step | Who | What |
|------|-----|------|
| Resolve | `Router` / `RouteHandler` | Match URL; return a `Model` (or subclass) |
| Store | `MeowBase::run()` | Assign to `$meow->model` (cache optional) |
| Invoke | App via `onBeforeRunModel` | Call `$meow->model->run()` — framework does **not** auto-call |
| Begin/end | `Model::run()` | Fire `onModelRunBegin` / `onModelRunEnd` (keep via `parent::run()`) |
| Output | Model or `onBeforeResponse` | Set `$meow->response` content and `send()` |

## Usage

You should create your own model classes that extend `Paheon\MeowBase2\Model\Model`. Your custom models will typically override the `run()` method to execute specific business logic, interact with the database, and prepare a response using the [HTML](HTML.md) component. Call `parent::run()` so the default lifecycle events still fire.

Because `MeowBase::run()` does not call `model->run()` automatically, wire it up yourself — for example:

```php
$meow->registerEvent('onBeforeRunModel', function ($meow) {
    $meow->model->run();
});
```

```php
use Paheon\MeowBase2\Model\Model;

class MyCustomModel extends Model {
    public function run(): void {
        parent::run();

        // ... your business logic ...

        $this->meow->response->content = "Hello from MyCustomModel";
        $this->meow->response->send();
    }
}
```

## Examples

### 1. Custom Model + RouteHandler + event wiring (end-to-end)

```php
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Router\RouteHandler;
use Paheon\MeowBase2\Router\RouteException;

final class PageModel extends Model {
    public function run(): void {
        parent::run(); // onModelRunBegin / onModelRunEnd

        $path = $this->meow->request->getPath();
        $this->meow->response->content = '<h1>Path: ' . htmlspecialchars($path) . '</h1>';
        $this->meow->response->send();
    }
}

final class PageRouteHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/page' => 'Page'];
    }

    public function handleRoute(): int|Model {
        if ($this->meow->request->getPath() === $this->hookPath) {
            return new PageModel($this->meow);
        }
        return RouteException::ROUTE_EXP_OK; // try next handler
    }
}

$meow->router->registerRouteHandler(new PageRouteHandler($meow, '/page'));

$meow->registerEvent('onBeforeRunModel', static function (MeowBase $meow): void {
    $meow->model?->run();
});

$meow->run();
```

### 2. Model that returns JSON via Response

`$meow->response` is constructed as HTML by default and is read-only on `MeowBase`. Build a JSON `Response` and `send()` it from the model:

```php
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Model\Model;

final class ApiHelloModel extends Model {
    public function run(): void {
        parent::run();

        $response = new Response($this->meow, Response::TYPE_JSON_ENCODE);
        $response->content = [
            'ok' => true,
            'message' => 'Hello API',
            'path' => $this->meow->request->getPath(),
        ];
        $response->statusCode = 200;
        $response->send();
    }
}
```

`TYPE_JSON_ENCODE` runs `json_encode()` on `content` during `send()`. Use `TYPE_JSON` when `content` is already a JSON string. See [HTML](HTML.md).

### 3. Using `$this->meow->log` / `$this->meow->config` inside a Model

```php
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\SysLog\SysLog;

final class ReportModel extends Model {
    public function run(): void {
        parent::run();

        $debug = $this->meow->config->getConfigByPath('MeowBase/debug');
        $queue = $this->meow->config->getConfigByName('Queue'); // no leading slash

        $this->meow->log->sysLog(
            'ReportModel: debug=' . ($debug ? '1' : '0')
            . ' queue.driver=' . ($queue['driver'] ?? 'n/a'),
            SysLog::DEBUG
        );

        $this->meow->response->content = '<p>Report queued with driver '
            . htmlspecialchars((string) ($queue['driver'] ?? 'n/a'))
            . '</p>';
        $this->meow->response->send();
    }
}
```

## Common members (concise)

- `__construct($meow)`: Initializes the model with the `MeowBase` instance.
- `run()`: The main execution method. Triggers `onModelRunBegin` and `onModelRunEnd`.

## Public API Reference

### `Paheon\MeowBase2\Model\Model`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: public `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` and `$exceptionClass`. Protected `$lastError` may be readable via PropertyCtrl `__get` when applicable.*

| Method / Property | Type | Description |
| :--- | :--- | :--- |
| `__construct(MeowBase $meow)` | `void` | Initializes the model and stores the `MeowBase` instance. |
| `run()` | `void` | Executes the model logic. By default, it triggers `onModelRunBegin` and `onModelRunEnd` events on the `MeowBase` instance. |

*(Read-only properties via `PropertyCtrl`: `$meow`)*

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

There is no dedicated configuration file for `Model`. Models rely on the core `MeowBase` configuration or caller-supplied options.
