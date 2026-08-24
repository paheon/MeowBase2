# Router — 路由處理與模型解析

[English](../en/Router.md)

## 設計理念 (Design Philosophy)
MeowBase2 的 Router 子系統負責將 HTTP 請求轉換為應用程式的 Models。它會依序執行已註冊的路由處理器（route handlers），直到其中一個回傳 Model 為止。系統採用「提早離開（early-exit）」模式，只要有處理器成功配對路由，就會立即終止搜尋。如果所有處理器都無法解析該路由，系統將啟用專屬的 Exception Handler 提供預設行為（例如 404 Not Found）。

## 運作原理及應用場景 (How it works & when to use)
當你需要將 URL 網址映射到網頁應用程式中的特定行為和回應時，請使用 `Router`。它通常與 [HTML](HTML.md) 相關組件（`Request` 和 `Response`）配合使用。如果啟動系統時啟用了 `webAccess`，`MeowBase` 就會自動實例化 `Router`。

1. 透過 `registerRouteHandler` 註冊處理器（`RouteHandler`）。
2. 呼叫 `route()` 時，它會巡覽所有已註冊的處理器。
3. 第一個回傳有效 `Model` 的處理器獲勝，停止巡覽。
4. 解析出的 `Model` 隨後會被應用程式使用，通常用來產生 `Response`。
5. 若發生例外錯誤，或沒有任何處理器配對成功，`RouteException` 將會依據對應的代碼（如 `ROUTE_EXP_NOT_FOUND` 或 `ROUTE_EXP_ERROR`）提供備用的 Models。

Router 也具備內建的快取機制（`cacheEnable`，`cacheExpire`），能讓被頻繁存取且不常改變的路由跳過處理器的巡覽過程，提升效能。`MeowBase::run()` 會在呼叫 `route()` 前先檢查快取。

## 生命週期概覽 (Lifecycle)

提早離開鏈：第一個回傳的 `Model` 獲勝；`ROUTE_EXP_OK` 交給下一個處理器。

```text
MeowBase::run() / 應用進入點
───────────────────────────
1. getModelFromCache()          （若 cacheEnable）
   → hit？  使用快取 Model，跳過 handlers
   → miss？ 繼續

2. route()
   → 準備 RouteException（onRouteExceptionReady）
   → foreach 已註冊的 RouteHandler：
        handleRoute()
          · 回傳 Model          → 提早離開（onRouteGenModel），停止迴圈
          · 回傳 ROUTE_EXP_OK   → 嘗試下一個 handler
          · throw Exception     → onRouteException → RouteException::handleException(code)
   → 仍無 Model                 → onRouteNotFound → handleException(ROUTE_EXP_NOT_FOUND)
   → onRouteEnd
   → saveModelToCache(model)

3. 應用使用 Model（產生 Response 等）
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 快取查詢 | `Router::getModelFromCache` | 鍵值 = `request->getURL()`；`cacheEnable` 為 false 時略過 |
| 註冊 | `registerRouteHandler` | 附加 `RouteHandler`（順序重要） |
| 配對 | 各 `handleRoute()` | 比對 URL 與 `hookPath`／自訂邏輯；`sitemap()` 供 sitemap 列出路徑 |
| 獲勝 | 第一個回傳的 `Model` | 提早離開；後續 handler 不會執行 |
| 通行 | `ROUTE_EXP_OK`（`0`） | 繼續下一個 handler |
| 備援 | `RouteException` | 404／錯誤／導向／禁止／未知 → 預設 `Model` |
| 快取寫入 | `saveModelToCache` | 快取開啟時寫入 model class 與 `routeInfo` |

## 使用說明 (Usage)

當 `MeowBase` 初始化時若設定 `webAccess = true`，就會建立 `Router` 實例，並存放於 `$meow->router`。開發者必須實作繼承自抽象類別 `RouteHandler` 的子類別，以定義應用程式的路由邏輯。依預設，`RouteHandler` 實例已啟用 `$useException = true` 來處理錯誤。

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
        return RouteException::ROUTE_EXP_OK; // 交給下一個處理器
    }
}

$meow->router->registerRouteHandler(new MyHandler($meow, '/home'));
$model = $meow->router->route();
```

## 應用例子 (Examples)

### 1. 多個 handlers（Home、API、fallthrough 404）

先註冊較具體的 handler；若無人配對（或皆回傳 `ROUTE_EXP_OK`），由 `RouteException` 提供 404 Model。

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
            return new Model($this->meow); // 提早離開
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
// 無人配對 → route() → RouteException::ROUTE_EXP_NOT_FOUND → Model
$model = $router->route();
```

### 2. hookPath 配對 vs `ROUTE_EXP_OK` 鏈

只有 `hookPath`（或自訂條件）相符的 handler 應回傳 `Model`；其餘必須回傳 `ROUTE_EXP_OK`，讓鏈繼續往下。

```php
final class BlogHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/blog' => 'Blog'];
    }

    public function handleRoute(): int|Model {
        // 建議與建構子設定的 $this->hookPath 比對
        if ($this->meow->request->getURL() === $this->hookPath) {
            return new Model($this->meow);
        }
        return RouteException::ROUTE_EXP_OK; // 交給下一個已註冊的 handler
    }
}

$router->registerRouteHandler(new BlogHandler($meow, '/blog'));
$router->registerRouteHandler(new HomeHandler($meow, '/'));
// 請求 /blog → BlogHandler 獲勝；HomeHandler 不會執行
// 請求 /other → 兩者皆 ROUTE_EXP_OK → 404 備援
```

### 3. 啟用快取並展示 cache hit 路徑

`MeowBase::run()` 會在巡覽 handlers 前先查快取。`cacheEnable` 開啟且命中時，會跳過 `route()`。

```php
use Paheon\MeowBase2\Router\Router;

// 設定：meowbase-data/config/Router/000-Router.php
// 'cacheEnable' => true, 'cacheExpire' => 604800

$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->registerRouteHandler(new HomeHandler($meow, '/'));

// 第一次請求（與 MeowBase::run 相同模式）：
$model = $router->getModelFromCache(); // miss → null
if ($model === null) {
    $model = $router->route();         // 執行 handlers；結束時 saveModelToCache
}

// 之後相同 request URL：
$cached = $router->getModelFromCache(); // hit → Model；跳過 handler 巡覽
if ($cached !== null) {
    $meow->model = $cached;
}
```

除錯或易變路由可關閉快取：

```php
$router = new Router($meow, ['cacheEnable' => false]);
// getModelFromCache() 一律回傳 null
```

### 4. 自訂 `RouteException`／備援行為

`RouteException` 將代碼對應到方法名稱或 callable。預設回傳普通 `Model`。可在建構子覆寫對應表，或在 `onRouteNotFound`／`onRouteException` 監聽器中先設定 `$meow->model`。

```php
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Model\Model;

// A) 自訂對應表 — callable 會收到 RouteException 實例
$ex = new RouteException($meow, [
    RouteException::ROUTE_EXP_NOT_FOUND => static function (RouteException $e): Model {
        return new Model($e->meow); // 你的 404 Model 子類別
    },
    RouteException::ROUTE_EXP_ERROR => 'error', // 保留內建方法名稱
]);
$notFound = $ex->handleException(RouteException::ROUTE_EXP_NOT_FOUND);

// B) Handler 丟出例外 → route() 捕捉、觸發 onRouteException，再 handleException(code)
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

// C) 以事件覆寫（MeowBase EventList）
$meow->registerEvent('onRouteNotFound', static function (array $args): void {
    /** @var MeowBase $m */
    $m = $args['caller'];
    $m->model = new Model($m); // 已設定時會跳過預設 notFound()
});
```

預設代碼：`ROUTE_EXP_OK`、`ROUTE_EXP_UNKNOWN`、`ROUTE_EXP_NOT_FOUND`、`ROUTE_EXP_REDIRECT`、`ROUTE_EXP_PROHITBITED`、`ROUTE_EXP_ERROR`。方法：`notFound()`、`redirect()`、`prohibited()`、`error()`、`unknown()`。

## 常用 members（精簡）

- `route()`: 巡覽處理器陣列，找出並回傳配對的 `Model`。
- `registerRouteHandler()`: 將自訂的路由處理器加入清單中。
- `handleRoute()`: 路由處理器必須實作的抽象方法，用來檢查目前 URL 並回傳 `Model` 或通行代碼。

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：公開成員為 `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` 與 `$exceptionClass`。受保護的 `$lastError` 在適用時可經 PropertyCtrl `__get` 讀取。*

*可用常數: `CACHE_TAG = "ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | 初始化路由並設定快取選項。 |
| `registerRouteHandler`| `registerRouteHandler(RouteHandler $handler): int` | 註冊路由處理器並回傳其序號。 |
| `clearCache` | `clearCache(): ?bool` | 清除路由快取。**原始碼警告：** 此方法在原始碼中可能存在錯誤，因為它呼叫了 `$this->cache` 而非 `$this->meow->cache`。 |
| `getModelFromCache` | `getModelFromCache(): ?Model` | 如果快取存在，取得當前請求所對應的 Model。快取鍵值是透過 `$this->meow->request->getURL()` 產生的。 |
| `saveModelToCache` | `saveModelToCache(Model\|String $model): ?bool` | 將解析出來的 Model 儲存到快取中。此方法會在 `route()` 結束時自動被呼叫。 |
| `route` | `route(): Model` | 執行路由解析程序。**副作用：** 觸發 MeowBase 事件（`onRouteExceptionReady`, `onRouteGenModel`, `onRouteException`, `onRouteNotFound`, `onRouteEnd`）；在結束時呼叫 `saveModelToCache`。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$expCode`, `$cacheEnable`, `$cacheExpire`)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：在建構子中預設將 `$useException` 設為 `true`。*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath = '/')` | 以指定的 hook path 初始化路由處理器。 |
| `__tostring` | `__tostring(): string` | 回傳 `$hookPath`。 |
| `sitemap` | `abstract sitemap(): array` | 抽象方法，回傳供 sitemap 產生的路由陣列。 |
| `handleRoute` | `abstract handleRoute(): int\|Model` | 抽象方法，評估路由。回傳 `Model` 以停止路由解析，或回傳整數以放行。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$hookPath`, `$URL`)*

### `Paheon\MeowBase2\Router\RouteException`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $exceptionList = [])` | 為異常代碼初始化自訂備用處理器。 |
| `handleException` | `handleException(int $exception): ?Model` | 根據指定的異常代碼，回傳預設的 `Model`。 |
| `notFound` | `notFound(): ?Model` | 處理 `ROUTE_EXP_NOT_FOUND` 的方法。 |
| `redirect` | `redirect(): ?Model` | 處理 `ROUTE_EXP_REDIRECT` 的方法。 |
| `prohibited` | `prohibited(): ?Model` | 處理 `ROUTE_EXP_PROHITBITED` 的方法。 |
| `error` | `error(): ?Model` | 處理 `ROUTE_EXP_ERROR` 的方法。 |
| `unknown` | `unknown(): ?Model` | 處理 `ROUTE_EXP_UNKNOWN` 的方法。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$exceptionList`, `$currentExceptionCode`)*

*(可用常數: `ROUTE_EXP_OK`, `ROUTE_EXP_UNKNOWN`, `ROUTE_EXP_NOT_FOUND`, `ROUTE_EXP_REDIRECT`, `ROUTE_EXP_PROHITBITED`, `ROUTE_EXP_ERROR`)*

## Config Reference

**檔案：** `config/Router/000-Router.php`

**WARNING（警告）：** 設定檔頂部的註解提到了 `enable` 與 `routes`，但實際的設定陣列與 `Router` 建構子都是預期接收 `cacheEnable` 及 `cacheExpire`。以下列出的是實際生效的設定鍵值。

| Key | Type | Default | Description |
|---|---|---|---|
| `cacheEnable` | `bool` | `true` | 控制 Router 是否將 Model 儲存並讀取自快取中。 |
| `cacheExpire` | `int` | `604800` | 快取的有效時間，單位為秒（預設為 7 天）。 |
