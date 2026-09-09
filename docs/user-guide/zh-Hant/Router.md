# Router — 路由處理與控制器解析

[English](../en/Router.md)

## 設計理念 (Design Philosophy)
MeowBase2 的 Router 子系統負責將 HTTP 請求轉換為應用程式的 Controllers。它會依序執行已註冊的 hops（RouteHandler 及／或 Middleware），直到其中一個回傳成功陣列為止。系統採用「提早離開（early-exit）」模式，第一個非 SKIP 的結果獲勝。Router 依 `controller` 類別名稱實例化 Controller；MeowBase 稍後呼叫 `$controller->{$router->action}()`。如果所有 hops 都無法解析該路由，系統將啟用專屬的 Exception Handler 提供預設行為（例如 404 Not Found）。

## 運作原理及應用場景 (How it works & when to use)
當你需要將 URL 路徑映射到網頁應用程式中的 Controllers 時，請使用 `Router`。它通常與 [HTML](HTML.md) 相關組件（`Request` 和 `Response`）配合使用。如果啟動系統時啟用了 `webAccess`，`MeowBase` 就會自動實例化 `Router`。

1. 透過 `registerRouteHandler` 註冊 hops（`RouteHandler` 或 `Middleware`）。優先使用 `Paheon\MeowBase2\Router\Handler` 下的內建 Exact／Pattern／Prefix handlers，並搭配回傳成功陣列的葉節點 `Middleware`。
2. 呼叫 `route()` 時，它會巡覽所有已註冊的 hops 並呼叫 `handle()`（預設 `$relUrl` 為 `""`）。
3. 第一個回傳成功陣列的 hop 獲勝，停止巡覽。Router 執行 `new $class($meow)` 並設定 `$router->action`。
4. 解析出的 `Controller` 會存放於 `$meow->controller`，供應用程式使用。
5. 若發生例外錯誤，或沒有任何 hop 配對成功，`RouteException` 將會依據對應的代碼（如 `ROUTE_EXP_NOT_FOUND` 或 `ROUTE_EXP_ERROR`）提供備用的 Controllers。

當 `$relUrl === ""` 時，路徑配對使用 `$meow->request->getPath()`（不是完整 URL）。巢狀 hops 收到剩餘路徑 `$relUrl`，**不會**再讀原始請求路徑。未命中或 HTTP 方法不符 → `ROUTE_EXP_SKIP`（略過／交給下一個 hop）。v1 沒有 405。`HEAD` **不會**因註冊 `GET` 而自動允許。

Router 也具備內建的快取機制（`cacheEnable`，`cacheExpire`），能讓被頻繁存取且不常改變的路由跳過 hop 巡覽過程，提升效能。`MeowBase::run()` 會在呼叫 `route()` 前先檢查快取。

## 生命週期概覽 (Lifecycle)

提早離開鏈：第一個成功陣列獲勝；`ROUTE_EXP_SKIP` 略過／交給下一個 hop；其他非 SKIP 整數 → `onRouteException` → `handleException`。

```text
MeowBase::run() / 應用進入點
───────────────────────────
1. loadControllerFromCache()    （若 cacheEnable）
   → hit？  使用快取 Controller，跳過 hops
   → miss？ 繼續

2. route()
   → 準備 RouteException（onRouteExceptionReady）
   → foreach 已註冊的 hop（RouteHandler 或 Middleware）：
        handle()
          · 回傳成功陣列            → new $class($meow)；設定 action 與 routeInfo；
                                      onRouteGenController；停止迴圈
          · 回傳 ROUTE_EXP_SKIP     → 嘗試下一個 hop
          · 回傳其他 int            → onRouteException → RouteException::handleException(code)
          · throw Exception         → onRouteException → RouteException::handleException(code)
   → 仍無 Controller                → onRouteNotFound → handleException(ROUTE_EXP_NOT_FOUND)
   → onRouteEnd
   → saveControllerToCache(controller)

3. 應用使用 Controller（$meow->controller）
   MeowBase 呼叫 $controller->{$router->action}()
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 快取查詢 | `Router::loadControllerFromCache` | 鍵值 = `request->getURL()`；`cacheEnable` 為 false 時略過 |
| 註冊 | `registerRouteHandler` | 附加 `RouteHandler` 或 `Middleware`（順序重要） |
| 配對 | 各 `handle()` | RouteHandler：正規化路徑、`match()`、檢查 methods、寫入 `$this->routeInfo`、以剩餘 `$relUrl` 走訪 `$link`。Middleware：過濾或回傳結果 |
| 獲勝 | 第一個成功陣列 | 提早離開；Router 實例化 Controller；後續 hop 不會執行 |
| 略過 | `ROUTE_EXP_SKIP`（`0`） | 繼續下一個 hop（路徑未命中、方法不符，或命中但沒有下一個 hop） |
| 特殊 | 其他 `ROUTE_EXP_*` 整數 | 停止；`onRouteException`，若仍無 controller 則 `handleException` |
| 備援 | `RouteException` | 404／錯誤／導向／禁止／未知 → 預設 `Controller` |
| 快取寫入 | `saveControllerToCache` | 快取開啟時寫入 controller class 與 `routeInfo` |

## 使用說明 (Usage)

當 `MeowBase` 初始化時若設定 `webAccess = true`，就會建立 `Router` 實例，並存放於 `$meow->router`。優先使用內建 handlers 搭配葉節點 Middleware。依預設，`RouteHandler` 與 `Middleware` 實例已啟用 `$useException = true` 來處理錯誤。

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteException;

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

$router->registerRouteHandler(new ExactRouteHandler($meow, '/login', $leaf, 'GET'));
$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', $leaf));
$controller = $meow->router->route();
```

### 內建 handlers

| 類別 | Namespace | 配對規則 |
|---|---|---|
| `ExactRouteHandler` | `Paheon\MeowBase2\Router\Handler` | 精確正規化路徑；params `[]` |
| `PatternRouteHandler` | 同上 | `{name}` → `[^/]+`，`{name:regex}` 自訂；僅具名擷取 |
| `PrefixRouteHandler` | 同上 | 前綴 `/api` 配對 `/api` 與 `/api/...`，**不**配對 `/apiv2`；params 含 `rest` |

建構子皆為：`(MeowBase $meow, string $hookPath, RouteHandlerInterface|MiddlewareInterface|array|null $link = null, string|array $methods = '*')`。`$methods` 在最後。

- `$link`：下一個 hop、依序的替代清單（第一個非 SKIP 獲勝），或 `null`／`[]`（此 hop 為最後一節）。命中且沒有下一個 hop → `ROUTE_EXP_SKIP`（Router 嘗試下一個**頂層** hop）。
- `$methods`：`'*'`、單一方法字串（如 `'GET'`），或清單（如 `['GET', 'POST']`）。`HEAD` 不會因 `GET` 而自動允許 — 需要兩者時請一併列出。有 methods 但沒有 link：`new ExactRouteHandler($meow, '/login', null, 'GET')`。

### 剩餘路徑 `$relUrl`

**命中**後，下一個 hop 收到剩餘路徑字串（不是解析後的路徑物件）：

| 配對器 | 下一個 `$relUrl` |
| --- | --- |
| Prefix，`params['rest'] === ''` | `""` |
| Prefix，`rest` 非空 | `'/' . rest`（例如 `/sales/prod`） |
| Exact | `""` |
| Pattern（完整配對當前路徑） | `""` |

`handle()` 開頭 `$relUrl === ""` 代表「使用 `$meow->request->getPath()`」。巢狀 hops 傳入非空剩餘路徑，不會再讀原始請求路徑。傳入的非空 `$relUrl` 會像 hook path 一樣正規化（合併 `//`，去掉尾斜線，根路徑除外）。Middleware 不重新計算剩餘路徑；它轉送同一個 `$relUrl`。

### `$link` 為單一 hop 或清單

| 傳入的 `$link` | 下一個 hops |
| --- | --- |
| `null` | 無 |
| `[]` | 無 |
| 一個 RouteHandler 或 Middleware | `[ 該 hop ]` |
| hops 陣列 | 該清單，依序 |

陣列每個元素必須是 RouteHandler 或 Middleware（其他型別會在建構時丟出例外）。此 hop 準備轉送後，兄弟 hops 收到**同一個** `$nextRel`。`ROUTE_EXP_SKIP` 嘗試下一個兄弟；其他 int 為終端；成功陣列會把 **`$this->routeInfo`** 前置到 `$result['routeInfo']` 再回傳。陣列是**替代項**，不是「每個 hop 都跑」。

```php
new PrefixRouteHandler($meow, '/en', [
    new PrefixRouteHandler($meow, '/sales', $salesLeaf),
    new PrefixRouteHandler($meow, '/blog', $blogLeaf),
]);
```

請求 `/en/sales/prod` → 剩餘 `/sales/prod` → Prefix `/sales` 獲勝；Prefix `/blog` 不會被呼叫。

### 成功陣列

`handle()` 回傳 `int`（`ROUTE_EXP_*`）或：

```php
[
    'controller' => ProdController::class,  // 類別名稱字串，不是實例
    'method'     => 'sendHTML',            // "" → "run"
    'routeInfo'  => [ /* 此 hop 的 $this->routeInfo，然後子 hops */ ],
]
```

`$router->routeInfo` 即該累積清單（最外層在前）。每個 hop 項目**就是**該 hop 的 `$this->routeInfo`。RouteHandler 項目包含 `handler`、`hookPath`、`httpMethod`（請求動詞 — 不要叫 `method`；結果陣列上的 `method` 才是 controller action）、`params`、`relUrl`、`nextRelUrl`。Middleware 項目至少包含 `handler`、`relUrl`。

### 自訂子類別

繼承 `RouteHandler`，實作 `match(string $path): ?array`（命中回傳具名參數，未命中回傳 `null`）。建構子為 `(MeowBase, hookPath, $link = null, methods='*')`。可覆寫 `handle()`；`match()` 仍為抽象方法。葉節點 Middleware 回傳成功陣列 — RouteHandler 不會實例化 Controller。

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteHandler;

final class HomeRouteHandler extends RouteHandler {
    public function match(string $path): ?array {
        return $path === $this->hookPath ? [] : null;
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

$meow->router->registerRouteHandler(new HomeRouteHandler($meow, '/', $leaf));
// 或：new ExactRouteHandler($meow, '/', $leaf)
```

## 應用例子 (Examples)

### 1. 多個 handlers（Exact、Prefix、fallthrough 404）

先註冊較具體的 handler。路徑未命中或方法不符會回傳 `ROUTE_EXP_SKIP`；若無人獲勝，由 `RouteException` 提供 404 Controller。

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;

$router = new Router($meow, ['cacheEnable' => false]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', $leaf, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', $leaf));
// 前綴 /api 不會配對 /apiv2
// 無人配對 → route() → RouteException::ROUTE_EXP_NOT_FOUND → Controller
$controller = $router->route();
```

### 2. Pattern 參數 vs `ROUTE_EXP_SKIP` 鏈

只有 `match()` 成功且 methods 允許該請求的 hop 應回傳成功陣列；其餘回傳 `ROUTE_EXP_SKIP`（略過／交給下一個 hop）。

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;

$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', $leaf));
// GET /users/42 → Pattern 獲勝；routeInfo[0]['params']['id'] === '42'
// GET /other → 兩者皆 SKIP → 404 備援
// 僅註冊 GET 時對 HEAD /users/42 → SKIP（HEAD 不因 GET 而隱含）
```

### 3. 啟用快取並展示 cache hit 路徑

`MeowBase::run()` 會在巡覽 hops 前先查快取。`cacheEnable` 開啟且命中時，會跳過 `route()`。

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;

// 設定：meowbase-data/config/Router/000-Router.php
// 'cacheEnable' => true, 'cacheExpire' => 604800

$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->registerRouteHandler(new ExactRouteHandler($meow, '/', $leaf));

// 第一次請求（與 MeowBase::run 相同模式）：
$controller = $router->loadControllerFromCache(); // miss → null
if ($controller === null) {
    $controller = $router->route(); // 執行 hops；結束時 saveControllerToCache
}

// 之後相同 request URL（快取鍵值 = getURL()）：
$cached = $router->loadControllerFromCache(); // hit → Controller；跳過 hop 巡覽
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
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Controller\Controller;

// A) 自訂對應表 — callable 會收到 RouteException 實例
$ex = new RouteException($meow, [
    RouteException::ROUTE_EXP_NOT_FOUND => static function (RouteException $e): Controller {
        return new Controller($e->meow); // 你的 404 Controller 子類別
    },
    RouteException::ROUTE_EXP_ERROR => 'error', // 保留內建方法名稱
]);
$notFound = $ex->handleException(RouteException::ROUTE_EXP_NOT_FOUND);

// B) 葉節點 Middleware 回傳終端特殊整數（或丟出例外）→ onRouteException → handleException
$deny = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        return RouteException::ROUTE_EXP_PROHITBITED;
    }
};
$router->registerRouteHandler(
    new ExactRouteHandler($meow, '/api/secure', $deny, 'GET')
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

- `route()`: 巡覽 hops；成功陣列時實例化 Controller 並設定 `action`。
- `registerRouteHandler()`: 將 RouteHandler 或 Middleware 加入清單中。
- `handle()`: 在 hop 上 — 配對／過濾並回傳 `ROUTE_EXP_*` 或成功陣列（`controller`、`method`、`routeInfo`）。
- `match()`: `RouteHandler` 上的抽象方法；由子類別／自訂 handler 實作。

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：公開成員為 `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` 與 `$exceptionClass`。受保護的 `$lastError` 在適用時可經 PropertyCtrl `__get` 讀取。*

*可用常數: `CACHE_TAG = "ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | 初始化路由並設定快取選項。 |
| `registerRouteHandler`| `registerRouteHandler(RouteHandlerInterface\|MiddlewareInterface $handler): int` | 註冊 hop 並回傳其序號。 |
| `setRouteInfo` | `setRouteInfo(array $info): void` | 寫入 `routeInfo`（成功時為累積的 hop 清單）。 |
| `clearCache` | `clearCache(): ?bool` | 清除路由快取。**原始碼警告：** 此方法在原始碼中可能存在錯誤，因為它呼叫了 `$this->cache` 而非 `$this->meow->cache`。 |
| `loadControllerFromCache` | `loadControllerFromCache(): ?Controller` | 如果快取存在，取得當前請求所對應的 Controller。快取鍵值是透過 `$this->meow->request->getURL()` 產生的。 |
| `saveControllerToCache` | `saveControllerToCache(Controller\|String $controller): ?bool` | 將解析出來的 Controller 儲存到快取中。此方法會在 `route()` 結束時自動被呼叫。 |
| `route` | `route(): Controller` | 執行路由解析程序。**副作用：** 觸發 MeowBase 事件（`onRouteExceptionReady`, `onRouteGenController`, `onRouteException`, `onRouteNotFound`, `onRouteEnd`）；在結束時呼叫 `saveControllerToCache`。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$action`, `$expCode`, `$cacheEnable`, `$cacheExpire`)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：在建構子中預設將 `$useException` 設為 `true`。*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath, RouteHandlerInterface\|MiddlewareInterface\|array\|null $link = null, string\|array $methods = '*')` | 綁定路由：路徑、下一個 hop、允許的 methods。`$methods` 在最後。 |
| `__tostring` | `__tostring(): string` | 回傳 `$hookPath`。 |
| `match` | `abstract match(string $path): ?array` | 命中回傳具名參數，未命中回傳 `null`。 |
| `handle` | `handle(string $relUrl = ''): int\|array` | 正規化路徑（`""` = 請求 `getPath()`）、match、檢查 method、寫入 `$this->routeInfo`、以剩餘路徑走訪 `$link`。路徑／方法未命中或命中但沒有下一個 hop → `ROUTE_EXP_SKIP`。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$hookPath`, `$URL`, `$link`, `$methods`, `$routeInfo`)*

### `Paheon\MeowBase2\Router\Middleware` (Abstract)

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。* 沒有 HTTP `$methods`。建構子：`__construct(MeowBase $meow, RouteHandlerInterface|MiddlewareInterface|array|null $link = null)`。

預設 `handle()` 以同一個 `$relUrl` 走訪 `$link`（第一個非 SKIP）。葉節點子類別回傳成功陣列（寫入 `$this->routeInfo` 後 `'routeInfo' => [$this->routeInfo]`）或終端整數。沒有下一個 hop 時預設 → `ROUTE_EXP_SKIP`（此 hop 不會加入回傳清單）。

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$link`, `$routeInfo`)*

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
