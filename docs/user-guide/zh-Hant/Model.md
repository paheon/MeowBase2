# Model — 應用程式邏輯基底類別

[English](../en/Model.md)

## 設計理念 (Design Philosophy)

`Model` 類別是 MeowBase2 中應用程式模型的基礎基底類別。路由解析的是 [Controller](Router.md)，不是 `Model`；Controller（及其他應用程式碼）仍可建構並執行 Model。透過繼承此類別，開發者可以自動存取核心的 `MeowBase` 實例，並透過 `PropertyCtrl` 獲得屬性保護，以及透過 `ErrorCtrl` 獲得標準化的錯誤處理。

## 運作原理及應用場景 (How it works & when to use)

在 Web 請求期間，[Router](Router.md) 回傳 controller 配方。Controller 可以用 `Model` 子類別讀列。`Model` 沒有 `run()`。建構子至少要一個 `DataSource`。`find`、`select`、`insert`、`update`、`delete` 會轉給那個來源。`merge()` 重排一個來源的列。來源清單是空的會拋出 `ERR_MISSING_SOURCE`。

**何時使用：**
- 作為由 Controller 或其他服務使用的業務邏輯模型基底類別。
- 當您需要具備 `PropertyCtrl`／`ErrorCtrl` 的標準化、可感知 `MeowBase` 的結構時。

## 生命週期概覽 (Lifecycle)

Model 在 Web 請求路徑中的位置（Router 解析 Controllers；Models 為可選的應用邏輯）：

```text
HTTP request
    │
    ▼
MeowBase::webRun()
    │  onBeforeRouting
    ▼
Router::route()
    │  回傳 {controller, action, routeInfo}
    ▼
MeowBase 實例化 Controller 並呼叫指定 action
    │  ──►  （可選）new YourModel($meow, $dataSource)
                            │
                            ├─ find / select / insert / update / delete
                            └─ Controller 設定回應
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 解析 | `Router::route()` | 回傳 `{controller, action, routeInfo}`（見 [Router](Router.md)） |
| 存放 | `MeowBase::webRun()` | 依配方實例化 Controller 並呼叫 action |
| Model | 應用程式 / Controller | `new YourModel($meow, $dataSource)`，再呼叫 `find` / `select` / `insert` / `update` / `delete` |

## 使用說明 (Usage)

建立繼承 `Paheon\MeowBase2\Model\Model` 的類別，並傳入 `DataSource`。由 Controller 呼叫 `find` 或 `select`。回應由 Controller 準備，見 [HTML](HTML.md)。

請以 [Router](Router.md) 註冊 Controllers。`Controller::run()` 可以建立 Model。Controller 可用 `setModel()` 保存它，再用 `model()` 讀回。讀取請求用 `request()`。使用 session 的表單應呼叫 `csrfField()` 和 `csrfValid()`。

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

## 應用例子 (Examples)

### 1. 由 Controller 使用的自訂 Model（經 Exact 路由）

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

### 2. 透過 Response 回傳 JSON 的 Model

`$meow->response` 一開始是 HTML。JSON 由 Controller 建立。建議用 Controller 的 `$this->json()`，讓 `webRun()` 只送出一次。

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

`TYPE_JSON_ENCODE` 會在 `send()` 時對 `content` 執行 `json_encode()`。若 `content` 已是 JSON 字串，請用 `TYPE_JSON`。詳見 [HTML](HTML.md)。

### 3. 在 Model 內使用 `$this->meow->log` / `$this->meow->config`

```php
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\SysLog\SysLog;

final class ReportModel extends Model {
    public function note(): string {
        $debug = $this->meow->config->getConfigByPath('MeowBase/debug');
        $queue = $this->meow->config->getConfigByName('Queue'); // 沒有前導斜線

        $this->meow->log->sysLog(
            'ReportModel: debug=' . ($debug ? '1' : '0')
            . ' queue.driver=' . ($queue['driver'] ?? 'n/a'),
            SysLog::DEBUG
        );

        return 'driver=' . (string) ($queue['driver'] ?? 'n/a');
    }
}
```

## 常用 members（精簡） (Common members (concise))

- `__construct($meow, $dataSource)`: 儲存一個或多個 DataSource。清單是空的會拋出例外。
- `find` / `select` / `insert` / `update` / `delete`: 轉給預設來源，或指定名稱的來源。

## Public API Reference

### `Paheon\MeowBase2\Model\Model`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：公開成員為 `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` 與 `$exceptionClass`。受保護的 `$lastError` 在適用時可經 PropertyCtrl `__get` 讀取。*

| 方法 / 屬性 | 型別 | 描述 |
| :--- | :--- | :--- |
| `__construct(MeowBase $meow, array\|DataSource\|null $dataSource = null, string $defaultSource = '')` | `void` | 儲存來源。空清單在例外開啟時拋出 `ERR_MISSING_SOURCE`。 |
| `getDataSource(?string $name = null)` | `DataSource` | 回傳指定來源，或預設來源。 |
| `find(array $where, ?string $source = null)` | `?array` | `DataSource::get` 的一列。 |
| `select(?string $source = null, ?array $where = null)` | `array` | `DataSource::select` 的列。 |
| `insert(array $data, ?string $source = null)` | `bool` | 插入一列。 |
| `update(array $where, array $data, ?string $source = null)` | `int` | 更新符合的列。 |
| `delete(array $where, ?string $source = null)` | `int` | 刪除符合的列。 |
| `merge(string $from, callable $view, ?array $where = null)` | `array` | 對每一列呼叫 `$view`，保留它回傳的陣列。 |

*(透過 `PropertyCtrl` 的唯讀屬性：`$meow`、`$sources`、`$defaultSource`)*

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | 繼承的成員 |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

`Model` 沒有專用的設定檔。模型依賴於核心的 `MeowBase` 設定或呼叫者提供的選項。
