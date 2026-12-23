# Model — Application logic base class

[正體中文](../zh-Hant/Model.md)

## Design Philosophy

The `Model` class serves as the foundational base class for application models in MeowBase2. Routing resolves a [Controller](Router.md), not a `Model`; Controllers (and other app code) may still construct and run Models. By extending this class, developers gain automatic access to the core `MeowBase` instance, property protection via `PropertyCtrl`, and standardized error handling via `ErrorCtrl`.

## How it works & when to use

During a web request, the [Router](Router.md) returns a controller recipe. Controllers may use `Model` subclasses for rows. `Model` has no `run()`. Pass at least one `DataSource` to the constructor. `find`, `select`, `insert`, `update`, and `delete` forward to that source. `merge()` reshapes rows from one source. An empty source list throws `ERR_MISSING_SOURCE`.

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
    │  ──►  (optional) new YourModel($meow, $dataSource)
                            │
                            ├─ find / select / insert / update / delete
                            └─ Controller sets the response
```

| Step | Who | What |
|------|-----|------|
| Resolve | `Router::route()` | Return `{controller, action, routeInfo}` (see [Router](Router.md)) |
| Store | `MeowBase::webRun()` | Instantiates Controller from the recipe and calls the action |
| Model | App / Controller | `new YourModel($meow, $dataSource)`, then `find` / `select` / `insert` / `update` / `delete` |

## Usage

Create a class that extends `Paheon\MeowBase2\Model\Model` and pass a `DataSource`. Call `find` or `select` from the Controller. The Controller, not the Model, prepares the [HTML](HTML.md) response.

Register Controllers with the [Router](Router.md). `Controller::run()` may construct the Model. A controller can keep it with `setModel()` and read it with `model()`. Read the request with `request()`. A session form should call `csrfField()` and `csrfValid()`.

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\Model\Model;

class MyCustomModel extends Model {
    public function titleRow(int $id): ?array {
        return $this->find(['id' => $id]);
    }
}

$model = new MyCustomModel($meow, $dataSource);
$row = $model->titleRow(1);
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
    public function heading(): string {
        return (string) ($this->find(['id' => 1])['title'] ?? 'Page');
    }
}

final class PageController extends Controller {
    public function run(): Response {
        $model = new PageModel($this->meow, $dataSource);
        $this->meow->response->content = '<h1>' . htmlspecialchars($model->heading()) . '</h1>';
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

`$meow->response` starts as HTML. The Controller builds a JSON `Response`. Prefer `$this->json()` on the Controller so `webRun()` sends it once.

```php
use Paheon\MeowBase2\Model\Model;

final class ApiHelloModel extends Model {
    public function payload(string $path): array {
        return [
            'ok' => true,
            'message' => 'Hello API',
            'path' => $path,
        ];
    }
}
```

`TYPE_JSON_ENCODE` runs `json_encode()` on `content` during `send()`. Use `TYPE_JSON` when `content` is already a JSON string. See [HTML](HTML.md).

### 3. Using `$this->meow->log` / `$this->meow->config` inside a Model

```php
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\SysLog\SysLog;

final class ReportModel extends Model {
    public function note(): string {
        $debug = $this->meow->config->getConfigByPath('MeowBase/debug');
        $queue = $this->meow->config->getConfigByName('Queue'); // no leading slash

        $this->meow->log->sysLog(
            'ReportModel: debug=' . ($debug ? '1' : '0')
            . ' queue.driver=' . ($queue['driver'] ?? 'n/a'),
            SysLog::DEBUG
        );

        return 'driver=' . (string) ($queue['driver'] ?? 'n/a');
    }
}
```

## Common members (concise)

- `__construct($meow, $dataSource)`: Stores one or more DataSources. An empty list throws.
- `find` / `select` / `insert` / `update` / `delete`: Forward to the default source, or to the named source.

## Public API Reference

### `Paheon\MeowBase2\Model\Model`

*Uses [PropertyCtrl](Trait.md) and [ErrorCtrl](Trait.md).*

*Inherited from `ErrorCtrl`: public `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` and `$exceptionClass`. Protected `$lastError` may be readable via PropertyCtrl `__get` when applicable.*

| Method / Property | Type | Description |
| :--- | :--- | :--- |
| `__construct(MeowBase $meow, array\|DataSource\|null $dataSource = null, string $defaultSource = '')` | `void` | Stores the sources. Empty input throws `ERR_MISSING_SOURCE` when exceptions are on. |
| `getDataSource(?string $name = null)` | `DataSource` | Returns the named source, or the default. |
| `find(array $where, ?string $source = null)` | `?array` | One row from `DataSource::get`. |
| `select(?string $source = null, ?array $where = null)` | `array` | Rows from `DataSource::select`. |
| `insert(array $data, ?string $source = null)` | `bool` | Inserts one row. |
| `update(array $where, array $data, ?string $source = null)` | `int` | Updates matching rows. |
| `delete(array $where, ?string $source = null)` | `int` | Deletes matching rows. |
| `merge(string $from, callable $view, ?array $where = null)` | `array` | Calls `$view` for each matching row and keeps the array it returns. |

*(Read-only properties via `PropertyCtrl`: `$meow`, `$sources`, `$defaultSource`)*

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

There is no dedicated configuration file for `Model`. Models rely on the core `MeowBase` configuration or caller-supplied options.
