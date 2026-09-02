# Router — 路由處理與控制器解析

[English](../en/Router.md)

## 設計理念 (Design Philosophy)
MeowBase2 的 Router 子系統負責將 HTTP 請求轉換為應用程式的 Controllers。它會依序執行已註冊的路由處理器（route handlers），直到其中一個回傳 Controller 為止。系統採用「提早離開（early-exit）」模式，只要有處理器成功配對路由，就會立即終止搜尋。如果所有處理器都無法解析該路由，系統將啟用專屬的 Exception Handler 提供預設行為（例如 404 Not Found）。

## 運作原理及應用場景 (How it works & when to use)
當你需要將 URL 路徑映射到網頁應用程式中的 Controllers 時，請使用 `Router`。它通常與 [HTML](HTML.md) 相關組件（`Request` 和 `Response`）配合使用。如果啟動系統時啟用了 `webAccess`，`MeowBase` 就會自動實例化 `Router`。

1. 透過 `registerRouteHandler` 註冊處理器（`RouteHandler`）。優先使用 `Paheon\MeowBase2\Router\Handler` 下的內建 Exact／Pattern／Prefix handlers。
2. 呼叫 `route()` 時，它會巡覽所有已註冊的處理器。
3. 第一個回傳有效 `Controller` 的處理器獲勝，停止巡覽。
4. 解析出的 `Controller` 會存放於 `$meow->controller`，供應用程式使用。
5. 若發生例外錯誤，或沒有任何處理器配對成功，`RouteException` 將會依據對應的代碼（如 `ROUTE_EXP_NOT_FOUND` 或 `ROUTE_EXP_ERROR`）提供備用的 Controllers。

路徑配對使用 `$meow->request->getPath()`（不是完整 URL）。未命中或 HTTP 方法不符 → `ROUTE_EXP_SKIP`（略過／交給下一個 handler）。v1 沒有 405。`HEAD` **不會**因註冊 `GET` 而自動允許。

Router 也具備內建的快取機制（`cacheEnable`，`cacheExpire`），能讓被頻繁存取且不常改變的路由跳過處理器的巡覽過程，提升效能。`MeowBase::run()` 會在呼叫 `route()` 前先檢查快取。

## 生命週期概覽 (Lifecycle)

提早離開鏈：第一個回傳的 `Controller` 獲勝；`ROUTE_EXP_SKIP` 略過／交給下一個 handler；其他非 SKIP 整數 → `onRouteException` → `handleException`。

```text
MeowBase::run() / 應用進入點
───────────────────────────
1. loadControllerFromCache()    （若 cacheEnable）
   → hit？  使用快取 Controller，跳過 handlers
   → miss？ 繼續

2. route()
   → 準備 RouteException（onRouteExceptionReady）
   → foreach 已註冊的 RouteHandler：
        handleRoute()
          · 回傳 Controller         → 提早離開（onRouteGenModel），停止迴圈
          · 回傳 ROUTE_EXP_SKIP     → 嘗試下一個 handler
          · 回傳其他 int            → onRouteException → RouteException::handleException(code)
          · throw Exception         → onRouteException → RouteException::handleException(code)
   → 仍無 Controller                → onRouteNotFound → handleException(ROUTE_EXP_NOT_FOUND)
   → onRouteEnd
   → saveControllerToCache(controller)

3. 應用使用 Controller（$meow->controller）
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 快取查詢 | `Router::loadControllerFromCache` | 鍵值 = `request->getURL()`；`cacheEnable` 為 false 時略過 |
| 註冊 | `registerRouteHandler` | 附加 `RouteHandler`（順序重要） |
| 配對 | 各 `handleRoute()` | 正規化路徑、呼叫 `match()`、檢查 methods；`sitemap()` 供 sitemap 列出路徑 |
| 獲勝 | 第一個回傳的 `Controller` | 提早離開；後續 handler 不會執行 |
| 略過 | `ROUTE_EXP_SKIP`（`0`） | 繼續下一個 handler（路徑未命中或方法不符） |
| 特殊 | 其他 `ROUTE_EXP_*` 整數 | 停止；`onRouteException`，若仍無 controller 則 `handleException` |
| 備援 | `RouteException` | 404／錯誤／導向／禁止／未知 → 預設 `Controller` |
| 快取寫入 | `saveControllerToCache` | 快取開啟時寫入 controller class 與 `routeInfo` |

## 使用說明 (Usage)

當 `MeowBase` 初始化時若設定 `webAccess = true`，就會建立 `Router` 實例，並存放於 `$meow->router`。優先使用內建 handlers。依預設，`RouteHandler` 實例已啟用 `$useException = true` 來處理錯誤。

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\RouteException;

$router->registerRouteHandler(new ExactRouteHandler($meow, '/login', LoginController::class, 'GET'));
$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', UserController::class, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', ApiController::class));
$controller = $meow->router->route();
```

### 內建 handlers

| 類別 | Namespace | 配對規則 |
|---|---|---|
| `ExactRouteHandler` | `Paheon\MeowBase2\Router\Handler` | 精確正規化路徑；params `[]` |
| `PatternRouteHandler` | 同上 | `{name}` → `[^/]+`，`{name:regex}` 自訂；僅具名擷取 |
| `PrefixRouteHandler` | 同上 | 前綴 `/api` 配對 `/api` 與 `/api/...`，**不**配對 `/apiv2`；params 含 `rest` |

建構子皆為：`(MeowBase $meow, string $hookPath, string|int $dispatch, string|array $methods = '*')`。

- `$dispatch`：`Controller` 類別名稱，或非 SKIP 的 `ROUTE_EXP_*` 整數（終端特殊碼）。
- `$methods`：`'*'`、單一方法字串（如 `'GET'`），或清單（如 `['GET', 'POST']`）。`HEAD` 不會因 `GET` 而自動允許 — 需要兩者時請一併列出。

### 自訂子類別

繼承 `RouteHandler`，實作 `match(string $path): ?array`（命中回傳具名參數，未命中回傳 `null`）。建構子為 `(MeowBase, hookPath, dispatch, methods='*')`。可覆寫 `handleRoute()`；`match()` 仍為抽象方法。

```php
use Paheon\MeowBase2\Router\RouteHandler;

final class HomeRouteHandler extends RouteHandler {
    public function match(string $path): ?array {
        return $path === $this->hookPath ? [] : null;
    }
}

$meow->router->registerRouteHandler(new HomeRouteHandler($meow, '/', HomeController::class));
```

## 應用例子 (Examples)

### 1. 多個 handlers（Exact、Prefix、fallthrough 404）

先註冊較具體的 handler。路徑未命中或方法不符會回傳 `ROUTE_EXP_SKIP`；若無人獲勝，由 `RouteException` 提供 404 Controller。

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;

$router = new Router($meow, ['cacheEnable' => false]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', HomeController::class, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', ApiController::class));
// 前綴 /api 不會配對 /apiv2
// 無人配對 → route() → RouteException::ROUTE_EXP_NOT_FOUND → Controller
$controller = $router->route();
```

### 2. Pattern 參數 vs `ROUTE_EXP_SKIP` 鏈

只有 `match()` 成功且 methods 允許該請求的 handler 應回傳 `Controller`；其餘回傳 `ROUTE_EXP_SKIP`（略過／交給下一個 handler）。

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;

$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', UserController::class, 'GET'));
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', HomeController::class));
// GET /users/42 → Pattern 獲勝；routeInfo['params']['id'] === '42'
// GET /other → 兩者皆 SKIP → 404 備援
// 僅註冊 GET 時對 HEAD /users/42 → SKIP（HEAD 不因 GET 而隱含）
```

### 3. 啟用快取並展示 cache hit 路徑

`MeowBase::run()` 會在巡覽 handlers 前先查快取。`cacheEnable` 開啟且命中時，會跳過 `route()`。

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;

// 設定：meowbase-data/config/Router/000-Router.php
// 'cacheEnable' => true, 'cacheExpire' => 604800

$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', HomeController::class));

// 第一次請求（與 MeowBase::run 相同模式）：
$controller = $router->loadControllerFromCache(); // miss → null
if ($controller === null) {
    $controller = $router->route(); // 執行 handlers；結束時 saveControllerToCache
}

// 之後相同 request URL（快取鍵值 = getURL()）：
$cached = $router->loadControllerFromCache(); // hit → Controller；跳過 handler 巡覽
```

除錯或易變路由可關閉快取：

```php
$router = new Router($meow, ['cacheEnable' => false]);
// loadControllerFromCache() 一律回傳 null
```

### 4. 自訂 `RouteException`／備援行為

`RouteException` 將代碼對應到方法名稱或 callable。預設回傳普通 `Controller`。可在建構子覆寫對應表，或在 `onRouteNotFound`／`onRouteException` 監聽器中先設定 `$meow->controller`。

```php
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Controller\Controller;

// A) 自訂對應表 — callable 會收到 RouteException 實例
$ex = new RouteException($meow, [
    RouteException::ROUTE_EXP_NOT_FOUND => static function (RouteException $e): Controller {
        return new Controller($e->meow); // 你的 404 Controller 子類別
    },
    RouteException::ROUTE_EXP_ERROR => 'error', // 保留內建方法名稱
]);
$notFound = $ex->handleException(RouteException::ROUTE_EXP_NOT_FOUND);

// B) Handler 回傳終端特殊整數（或丟出例外）→ onRouteException → handleException
$router->registerRouteHandler(
    new ExactRouteHandler($meow, '/api/secure', RouteException::ROUTE_EXP_PROHITBITED, 'GET')
);

// C) 以事件覆寫（MeowBase EventList）
$meow->registerEvent('onRouteNotFound', static function (array $args): void {
    /** @var MeowBase $m */
    $m = $args['caller'];
    $m->controller = new Controller($m); // 已設定時會跳過預設 notFound()
});
```

預設代碼：`ROUTE_EXP_SKIP`、`ROUTE_EXP_UNKNOWN`、`ROUTE_EXP_NOT_FOUND`、`ROUTE_EXP_REDIRECT`、`ROUTE_EXP_PROHITBITED`、`ROUTE_EXP_ERROR`。方法：`notFound()`、`redirect()`、`prohibited()`、`error()`、`unknown()`。

## 常用 members（精簡）

- `route()`: 巡覽處理器陣列，找出並回傳配對的 `Controller`。
- `registerRouteHandler()`: 將路由處理器加入清單中。
- `handleRoute()`: 在 handler 上 — 配對路徑／方法並回傳 `Controller` 或 `ROUTE_EXP_SKIP`（或其他整數）。
- `match()`: `RouteHandler` 上的抽象方法；由子類別／自訂 handler 實作。

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：公開成員為 `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` 與 `$exceptionClass`。受保護的 `$lastError` 在適用時可經 PropertyCtrl `__get` 讀取。*

*可用常數: `CACHE_TAG = "ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | 初始化路由並設定快取選項。 |
| `registerRouteHandler`| `registerRouteHandler(RouteHandler $handler): int` | 註冊路由處理器並回傳其序號。 |
| `setRouteInfo` | `setRouteInfo(array $info): void` | 在成功配對時寫入 `routeInfo`（由 `handleRoute()` 呼叫）。 |
| `clearCache` | `clearCache(): ?bool` | 清除路由快取。**原始碼警告：** 此方法在原始碼中可能存在錯誤，因為它呼叫了 `$this->cache` 而非 `$this->meow->cache`。 |
| `loadControllerFromCache` | `loadControllerFromCache(): ?Controller` | 如果快取存在，取得當前請求所對應的 Controller。快取鍵值是透過 `$this->meow->request->getURL()` 產生的。 |
| `saveControllerToCache` | `saveControllerToCache(Controller\|String $controller): ?bool` | 將解析出來的 Controller 儲存到快取中。此方法會在 `route()` 結束時自動被呼叫。 |
| `route` | `route(): Controller` | 執行路由解析程序。**副作用：** 觸發 MeowBase 事件（`onRouteExceptionReady`, `onRouteGenModel`, `onRouteException`, `onRouteNotFound`, `onRouteEnd`）；在結束時呼叫 `saveControllerToCache`。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$expCode`, `$cacheEnable`, `$cacheExpire`)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：在建構子中預設將 `$useException` 設為 `true`。*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath, string\|int $dispatch, string\|array $methods = '*')` | 綁定路由：路徑、dispatch（Controller 類別或非 SKIP 整數）、允許的 methods。 |
| `__tostring` | `__tostring(): string` | 回傳 `$hookPath`。 |
| `sitemap` | `sitemap(): array` | 回傳 `[ $hookPath => $dispatch ]`。 |
| `match` | `abstract match(string $path): ?array` | 命中回傳具名參數，未命中回傳 `null`。 |
| `handleRoute` | `handleRoute(): int\|Controller` | 正規化路徑、match、檢查 method、寫入 `routeInfo`、實例化 Controller 或回傳整數。路徑／方法未命中 → `ROUTE_EXP_SKIP`。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$hookPath`, `$URL`, `$dispatch`, `$methods`)*

### 內建：`Paheon\MeowBase2\Router\Handler\*`

| 類別 | `match()` 行為 |
|---|---|
| `ExactRouteHandler` | `$path === $hookPath` → `[]` |
| `PatternRouteHandler` | 編譯後的 `{name}`／`{name:regex}`；具名擷取 |
| `PrefixRouteHandler` | 前綴配對含邊界（`/api` ≠ `/apiv2`）；`['rest' => …]` |

### `Paheon\MeowBase2\Router\RouteException`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $exceptionList = [])` | 為異常代碼初始化自訂備用處理器。 |
| `handleException` | `handleException(int $exception): ?Controller` | 根據指定的異常代碼，回傳預設的 `Controller`。 |
| `notFound` | `notFound(): ?Controller` | 處理 `ROUTE_EXP_NOT_FOUND` 的方法。 |
| `redirect` | `redirect(): ?Controller` | 處理 `ROUTE_EXP_REDIRECT` 的方法。 |
| `prohibited` | `prohibited(): ?Controller` | 處理 `ROUTE_EXP_PROHITBITED` 的方法。 |
| `error` | `error(): ?Controller` | 處理 `ROUTE_EXP_ERROR` 的方法。 |
| `unknown` | `unknown(): ?Controller` | 處理 `ROUTE_EXP_UNKNOWN` 的方法。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$exceptionList`, `$currentExceptionCode`)*

*(可用常數: `ROUTE_EXP_SKIP`, `ROUTE_EXP_UNKNOWN`, `ROUTE_EXP_NOT_FOUND`, `ROUTE_EXP_REDIRECT`, `ROUTE_EXP_PROHITBITED`, `ROUTE_EXP_ERROR`)*

## Config Reference

**檔案：** `config/Router/000-Router.php`

**WARNING（警告）：** 設定檔頂部的註解提到了 `enable` 與 `routes`，但實際的設定陣列與 `Router` 建構子都是預期接收 `cacheEnable` 及 `cacheExpire`。以下列出的是實際生效的設定鍵值。

| Key | Type | Default | Description |
|---|---|---|---|
| `cacheEnable` | `bool` | `true` | 控制 Router 是否將 Controller 儲存並讀取自快取中。 |
| `cacheExpire` | `int` | `604800` | 快取的有效時間，單位為秒（預設為 7 天）。 |
