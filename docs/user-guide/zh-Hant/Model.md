# Model — 應用程式邏輯基底類別

[English](../en/Model.md)

## 設計理念 (Design Philosophy)

`Model` 類別是 MeowBase2 中所有應用程式模型的基礎基底類別。它為由 `Router` 解析並在 `MeowBase` 請求生命週期中執行的模型提供了一個標準結構。透過繼承此類別，開發者可以自動存取核心的 `MeowBase` 實例，並透過 `PropertyCtrl` 獲得屬性保護，以及透過 `ErrorCtrl` 獲得標準化的錯誤處理。

## 運作原理及應用場景 (How it works & when to use)

在 Web 請求期間，[Router](Router.md) 會迭代已註冊的 `RouteHandler`，直到其中一個返回 `Model`（或其子類別）的實例。一旦解析完成，`MeowBase::run()` 會將模型儲存在 `$meow->model`，但**不會自動呼叫** `model->run()` — 該呼叫目前在 `MeowBase::run()` 中被註解掉：

```php
//$this->response = $this->model->run();
```

您的應用程式必須明確呼叫 `$meow->model->run()`，例如透過附加到 `onBeforeRunModel` 事件的事件監聽器。在框架端的呼叫被取消註解之前，情況都是如此。

預設的 `run()` 方法僅會在 `MeowBase` 實例上觸發 `onModelRunBegin` 和 `onModelRunEnd` 事件，允許您掛鉤 (hook) 到模型的生命週期中。

**何時使用：**
- 作為您應用程式所有控制器或業務邏輯模型的基底類別。
- 當您需要一種標準化的方式來處理由 `Router` 解析的請求時。

## 生命週期概覽 (Lifecycle)

Model 在 Web 請求路徑中的位置：

```text
HTTP request
    │
    ▼
MeowBase::run()
    │  onBeforeRouting
    ▼
Router::getModelFromCache() / route()
    │  回傳 Model 子類別
    ▼
onBeforeRunModel  ──►  (應用程式) $meow->model->run()
                            │
                            ├─ onModelRunBegin
                            ├─ 子類別業務邏輯
                            ├─ 設定 $meow->response 內容
                            ├─ （可選）$meow->response->send()
                            └─ onModelRunEnd
    │
    ▼
onBeforeResponse / onAfterProcessResponse
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 解析 | `Router` / `RouteHandler` | 比對 URL；回傳 `Model`（或其子類別） |
| 存放 | `MeowBase::run()` | 指派給 `$meow->model`（可選快取） |
| 呼叫 | 應用程式經 `onBeforeRunModel` | 呼叫 `$meow->model->run()` — 框架**不會**自動呼叫 |
| 開始／結束 | `Model::run()` | 觸發 `onModelRunBegin` / `onModelRunEnd`（請用 `parent::run()` 保留） |
| 輸出 | Model 或 `onBeforeResponse` | 設定 `$meow->response` 內容並 `send()` |

## 使用說明 (Usage)

您應該建立自己的模型類別並繼承 `Paheon\MeowBase2\Model\Model`。您的自訂模型通常會覆寫 `run()` 方法來執行特定的業務邏輯、與資料庫互動，並使用 [HTML](HTML.md) 元件準備回應。請呼叫 `parent::run()`，以保留預設的生命週期事件。

由於 `MeowBase::run()` 不會自動呼叫 `model->run()`，您需要自行串接 — 例如：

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

        // ... 您的業務邏輯 ...

        $this->meow->response->content = "Hello from MyCustomModel";
        $this->meow->response->send();
    }
}
```

## 應用例子 (Examples)

### 1. 自訂 Model + RouteHandler + 事件串接（端到端）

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
        return RouteException::ROUTE_EXP_OK; // 交給下一個 handler
    }
}

$meow->router->registerRouteHandler(new PageRouteHandler($meow, '/page'));

$meow->registerEvent('onBeforeRunModel', static function (MeowBase $meow): void {
    $meow->model?->run();
});

$meow->run();
```

### 2. 透過 Response 回傳 JSON 的 Model

`$meow->response` 預設以 HTML 建構，且在 `MeowBase` 上為唯讀。請在模型中建立 JSON `Response` 並 `send()`：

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

`TYPE_JSON_ENCODE` 會在 `send()` 時對 `content` 執行 `json_encode()`。若 `content` 已是 JSON 字串，請用 `TYPE_JSON`。詳見 [HTML](HTML.md)。

### 3. 在 Model 內使用 `$this->meow->log` / `$this->meow->config`

```php
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\SysLog\SysLog;

final class ReportModel extends Model {
    public function run(): void {
        parent::run();

        $debug = $this->meow->config->getConfigByPath('MeowBase/debug');
        $queue = $this->meow->config->getConfigByName('Queue'); // 沒有前導斜線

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

## 常用 members（精簡） (Common members (concise))

- `__construct($meow)`: 使用 `MeowBase` 實例初始化模型。
- `run()`: 主要的執行方法。觸發 `onModelRunBegin` 和 `onModelRunEnd`。

## Public API Reference

### `Paheon\MeowBase2\Model\Model`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：公開成員為 `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` 與 `$exceptionClass`。受保護的 `$lastError` 在適用時可經 PropertyCtrl `__get` 讀取。*

| 方法 / 屬性 | 型別 | 描述 |
| :--- | :--- | :--- |
| `__construct(MeowBase $meow)` | `void` | 初始化模型並儲存 `MeowBase` 實例。 |
| `run()` | `void` | 執行模型邏輯。預設情況下，它會在 `MeowBase` 實例上觸發 `onModelRunBegin` 和 `onModelRunEnd` 事件。 |

*(透過 `PropertyCtrl` 的唯讀屬性：`$meow`)*

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | 繼承的成員 |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

`Model` 沒有專用的設定檔。模型依賴於核心的 `MeowBase` 設定或呼叫者提供的選項。
