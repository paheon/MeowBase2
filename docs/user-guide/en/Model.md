# Model — Application logic base class

[正體中文](../zh-Hant/Model.md)

## Design Philosophy

The `Model` class serves as the foundational base class for application models in MeowBase2. Routing resolves a [Controller](Router.md), not a `Model`; Controllers (and other app code) may still construct and run Models. By extending this class, developers gain automatic access to the core `MeowBase` instance, property protection via `PropertyCtrl`, and standardized error handling via `ErrorCtrl`.

## How it works & when to use

During a web request, the [Router](Router.md) iterates through registered `RouteHandler`s until one returns a `Controller`. Controllers may use `Model` subclasses for business logic. The default `Model::run()` method simply triggers `onModelRunBegin` and `onModelRunEnd` events on the `MeowBase` instance, allowing you to hook into the model's lifecycle.

**When to use:**
- As the base class for application business-logic models used from Controllers or other services.
- When you need a standardized `MeowBase`-aware structure with `PropertyCtrl` / `ErrorCtrl`.

## Lifecycle

How a Model fits into the web request path (Router resolves Controllers; Models are optional app logic):

```text
HTTP request
    │
    ▼
MeowBase::webRun()
    │  onBeforeRouting
    ▼
Router::route()
    │  returns {controller, action, routeInfo}
    ▼
MeowBase instantiates Controller and calls the named action
    │  ──►  (optional) new YourModel($meow)->run()
                            │
                            ├─ onModelRunBegin
                            ├─ subclass business logic
                            ├─ set $meow->response content
                            └─ onModelRunEnd
```

| Step | Who | What |
|------|-----|------|
| Resolve | `Router` / `RouteHandler` | Match path; return a `Controller` (see [Router](Router.md)) |
| Store | `MeowBase::webRun()` | Instantiates Controller from the `route()` recipe (`routeInfo` + named action) |
| Model | App / Controller | Construct and call `$model->run()` when needed |
| Begin/end | `Model::run()` | Fire `onModelRunBegin` / `onModelRunEnd` (keep via `parent::run()`) |

## Usage

You should create your own model classes that extend `Paheon\MeowBase2\Model\Model`. Your custom models will typically override the `run()` method to execute specific business logic, interact with the database, and prepare a response using the [HTML](HTML.md) component. Call `parent::run()` so the default lifecycle events still fire.

Register Controllers with the [Router](Router.md) (Exact / Pattern / Prefix, or a custom `RouteHandler`). Controllers may construct and run Models from `Controller::run()`.

```php
use Paheon\MeowBase2\Model\Model;

class MyCustomModel extends Model {
    public function run(): void {
        parent::run();

        // ... your business logic ...

        $this->meow->response->content = "Hello from MyCustomModel";
    }
}
```

## Examples

### 1. Custom Model used from a Controller (routed via Exact)

```php
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;

final class PageModel extends Model {
    public function run(): void {
        parent::run(); // onModelRunBegin / onModelRunEnd

        $path = $this->meow->request->getPath();
        $this->meow->response->content = '<h1>Path: ' . htmlspecialchars($path) . '</h1>';
    }
}

final class PageController extends Controller {
    public function run(): Response {
        (new PageModel($this->meow))->run();
        return $this->meow->response;
    }
}

$leaf = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => PageController::class,
            'method' => 'run',
            'routeInfo' => [$this->routeInfo],
        ];
    }
};
$meow->router->register(new ExactRouteHandler($meow, '/page', $leaf));

$meow->webRun();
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
