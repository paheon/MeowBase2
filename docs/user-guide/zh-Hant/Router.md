# Router — 路由處理與控制器解析

[English](../en/Router.md)

## 設計理念 (Design Philosophy)
MeowBase2 的 Router 子系統把 HTTP 請求轉成 controller **配方** `{controller, action, routeInfo}`：依序執行已註冊的 hops，直到其中一個回傳成功陣列。第一個非 SKIP 結果獲勝。`MeowBase::webRun()` 用 `routeInfo` 實例化 Controller 並呼叫對應 action。若無人配對，`RouteException::handle()` 提供後備配方（例如 404 `notFound`）。

## 運作原理及應用場景 (How it works & when to use)
當你需要將 URL 路徑映射到網頁應用程式中的 Controllers 時，請使用 `Router`。它通常與 [HTML](HTML.md) 相關組件（`Request` 和 `Response`）配合使用。如果啟動系統時啟用了 `webAccess`，`MeowBase` 就會自動實例化 `Router`。

1. 透過 `register` 註冊 hops（`RouteHandler` 或 `Middleware`）。優先使用 `Paheon\MeowBase2\Router\Handler` 下的內建 Exact／Pattern／Prefix handlers，並搭配回傳成功陣列的葉節點 `Middleware`。
2. 呼叫 `route()` 時，先套用 trusted proxies 和安全鏈。安全鏈回傳非 SKIP 就停在這裡。否則若快取開啟會查快取，再巡覽 hops 並呼叫 `handle()`（預設 `$relUrl` 為 `""`）。
3. 第一個回傳成功陣列的 hop 獲勝。`route()` 回傳 `{controller（類別名稱）, action, routeInfo}` —— **不會**實例化 Controller。
4. `MeowBase::webRun()` 執行 `new $class($meow, $routeInfo)` 與 `$controller->{$action}()`。
5. 若發生例外或沒有 hop 配對，`RouteException::handle()` 提供後備配方（`ExceptionController` + `notFound`／`error` 等）。

當 `$relUrl === ""` 時，路徑配對使用 `$meow->request->getPath()`（不是完整 URL）。巢狀 hops 收到剩餘路徑 `$relUrl`，**不會**再讀原始請求路徑。路徑未命中回傳 `ROUTE_EXP_SKIP`，後面的 hop 仍可配對。方法不符時該 hop 也回傳 `ROUTE_EXP_SKIP`；若已有 hop 配對到路徑、卻沒有一個接受這個方法，`route()` 回傳 `ROUTE_EXP_METHOD_NOT_ALLOWED`（HTTP 405）。`HEAD` **不會**因註冊 `GET` 而自動允許。

Router 也具備內建的快取機制（`cacheEnable`，`cacheExpire`），能讓被頻繁存取且不常改變的路由跳過 hop 巡覽過程。快取查詢與寫入都在 `Router::route()` **內部**完成。

## 生命週期概覽 (Lifecycle)

提早離開鏈：第一個成功陣列獲勝；`ROUTE_EXP_SKIP` 略過／交給下一個 hop；其他非 SKIP 整數 → `RouteException::handle(code)`。

```text
MeowBase::webRun() / 應用進入點
───────────────────────────
1. route()
   → 準備 RouteException（onRouteExceptionReady）
   → applyTrustedProxies()，然後安全鏈
     · 非 SKIP？停止；handle(code)；不讀快取
   → 若 cacheEnable：loadControllerFromCache()
     · hit？  onRouteCacheHit；跳過 hops
     · miss？ foreach 已註冊 hop：
          handle()
            · 回傳成功陣列            → saveControllerToCache；停止迴圈
            · 回傳 ROUTE_EXP_SKIP     → 嘗試下一個 hop
            · 回傳其他 int            → 停止；handle(code)
   → onRouteComplete
   → 驗證配方（缺 action → ROUTE_EXP_ERROR）
   → 若 SKIP／無結果                 → handle(ROUTE_EXP_NOT_FOUND)
   → onRouteResultReady
   → 回傳 {controller, action, routeInfo}

2. MeowBase::webRun()
   new $info['controller']($meow, $info['routeInfo'])
   $controller->{$info['action']}()
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 快取查詢 | `Router::loadControllerFromCache` | 鍵值 = `METHOD` 加規範化路徑，例如 `POST /notes`。不含 query 與 host。`cacheEnable` 為 false 時略過。安全鏈回傳非 SKIP 時不會讀這份快取。 |
| 註冊 | `register` | 附加 `RouteHandler` 或 `Middleware`（順序重要） |
| 配對 | 各 `handle()` | RouteHandler：正規化路徑、`match()`、檢查 methods、寫入 `$this->routeInfo`、以剩餘 `$relUrl` 走訪 `$link`。Middleware：過濾或回傳結果 |
| 獲勝 | 第一個成功陣列 | 提早離開；Router 實例化 Controller；後續 hop 不會執行 |
| 略過 | `ROUTE_EXP_SKIP`（`0`） | 繼續下一個 hop（路徑未命中、方法不符，或命中但沒有下一個 hop） |
| 特殊 | 其他 `ROUTE_EXP_*` 整數 | 停止；`RouteException::handle(code)` |
| 備援 | `RouteException` | 404／錯誤／導向／禁止／未知 → 預設 `Controller` |
| 快取寫入 | `saveControllerToCache` | 快取開啟時寫入 controller class 與 `routeInfo` |

## 安全鏈 (Security pipeline)

`buildSecurityChain()` 要等應用程式呼叫才會啟用。它在 `route()` 開頭執行，早於路由快取和 handlers。第一個不是 `ROUTE_EXP_SKIP` 的結果就是這次路由的結果。

順序：可信客戶端 IP、CORS、速率限制、正文大小與 JSON Content-Type，若傳入 `UserManager` 再加上 `AuthMiddleware`。

```php
$meow->router->buildSecurityChain($users); // 不傳 $users 就不做認證
$recipe = $meow->router->route();
```

| 項目 | 行為 |
|---|---|
| 可信代理 | `Request::applyTrustedProxies()`。空清單會忽略 `X-Forwarded-For`。 |
| CORS | `origins` 為空時不處理 `OPTIONS`。`OPTIONS` 且來源在清單中回 204 並停止。其他已出現的來源是 403。 |
| 速率限制 | 固定窗口。HTTP 429 的 `Retry-After` 是窗口秒數。 |
| 正文 | `Content-Length` 超過 `maxBytes` 為 413。`requireJson` 檢查 `POST`、`PUT`、`PATCH`。 |
| 認證 | 見 [UserCtrl](UserCtrl.md)。路由級 `AuthMiddleware` 可以再縮小網站允許的方法。 |
| 安全頭 | `SecurityHeaders::apply()` 在 `webRun()` 唯一一次 `send()` 之前執行。 |

安全中介軟體不要把下一個安全中介軟體放進 `$link`。由路由器走這份清單。回傳 `ROUTE_EXP_SKIP` 表示繼續。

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

$router->register(new ExactRouteHandler($meow, '/login', $leaf, 'GET'));
$router->register(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->register(new PrefixRouteHandler($meow, '/api', $leaf));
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

### `match(string $path): ?array`

子類別只實作**路徑配對**。`handle()` 已正規化 `$path`，並（對 RouteHandler）檢查過 HTTP 方法。Middleware 沒有 `match()`。

回傳**型別**統一；**鍵名**不統一。

| 回傳 | 意思 |
| --- | --- |
| `null` | 未命中 → `handle()` 回 `ROUTE_EXP_SKIP` |
| `array` | 命中 → 存成 `routeInfo['params']`；再算餘徑／走訪 `$link` |

這個陣列只放**路徑參數**（`string => string`），不是 hop 的完整 `routeInfo`（`handler`、`hookPath`、`httpMethod` 等）。那些欄位由之後的 `handle()` 寫入。

內建命中形狀：

| 類別 | 命中回傳 | 例子 |
| --- | --- | --- |
| `ExactRouteHandler` | `[]`（沒有鍵） | `/users` → `[]`；`/users/1` → `null` |
| `PrefixRouteHandler` | 一定有 `'rest'`（**沒有**開頭 `/`） | `/api` → `['rest' => '']`；`/api/v1/users` → `['rest' => 'v1/users']`；`/apiv2` → `null` |
| `PatternRouteHandler` | `{name}`／`{name:regex}` 的具名捕捉 | `/users/{id}` + `/users/abc` → `['id' => 'abc']`；`/files/{path:.*}` + `/files/a/b.txt` → `['path' => 'a/b.txt']` |

`rest` 是**唯一保留鍵**。`remainingPath()` 用它算下一跳 `$relUrl`：空 rest → `""`；否則 `'/' . rest`。Exact 與 Pattern 沒有 `rest`，餘徑一律 `""`。

`handle()` 如何使用 `match()`：

```text
handle($relUrl)
  方法不符 → ROUTE_EXP_SKIP
  path = ($relUrl === "") ? request getPath() : $relUrl
  path = normalizePath(path)
  params = match(path)          // null | 字串參數關聯陣列
  params === null → ROUTE_EXP_SKIP
  nextRel = remainingPath(params)   // 只看 params['rest']
  寫入 $this->routeInfo（params 原樣放入）
  以同一個 nextRel 走訪 $link（第一個非 SKIP）
```

自訂 `match()` 可回傳任何 `string => string` 關聯陣列。只有這跳要剝前綴並往下傳時才放 `rest`。不要從 `match()` 回傳 Controller、成功陣列 `{controller, method, routeInfo}`，或 `ROUTE_EXP_*` 整數 — 那些屬於 `handle()`。

```php
final class LocaleRouteHandler extends RouteHandler {
    public function match(string $path): ?array {
        // /en/sales → ['lang' => 'en', 'rest' => 'sales']
        if (preg_match('#^/(en|zh)(?:/(.*))?$#', $path, $m) !== 1) {
            return null;
        }
        return ['lang' => $m[1], 'rest' => $m[2] ?? ''];
    }
}
```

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

### `handle()` 回傳值

`RouteHandler::handle()` 與 `Middleware::handle()` 共用同一種結果型別：`int|array`。**不可**回傳 `Controller` 實例。只有 Router 會執行 `new $class($meow)`。

#### `int` — `ROUTE_EXP_*`

`ROUTE_EXP_SKIP`（`0`）繼續（下一個兄弟，再下一個頂層 hop）。其他 int 對 `Router::route()` 都是**終端**（`RouteException::handle`）。

SKIP 情況：

- 路徑未命中（`match()` 回 `null`）或 HTTP 方法不符。
- 命中（或 Middleware 預設）但沒有下一個 hop，或每個下一個 hop 都 SKIP。
- 子 hop 回 SKIP 且沒有後續兄弟獲勝。

#### 成功 `array`

必填鍵：`controller`、`method`、`routeInfo`。

```php
[
    'controller' => ProdController::class,  // 類別名稱字串，不是實例
    'method'     => 'sendHTML',            // "" → "run"
    'routeInfo'  => [ /* 此 hop 的 $this->routeInfo，然後子 hops */ ],
]
```

- `controller`：`Controller` 子類別的類別名稱字串。
- `method`：action 名稱。空字串 → `"run"`。
- `routeInfo`：hop 項目清單，**最外層在前**。用 `array_merge([$this->routeInfo], $child['routeInfo'])` 組裝。葉節點在寫入 `$this->routeInfo` 後用 `[$this->routeInfo]`。

`$router->routeInfo` 即該累積清單。每個元素**就是**該 hop 的 `$this->routeInfo`。RouteHandler 項目包含 `handler`、`hookPath`、`httpMethod`（請求動詞 — 不要叫 `method`；結果陣列上的 `method` 才是 controller action）、`params`（即 `match()` 的陣列）、`relUrl`、`nextRelUrl`。Middleware 項目至少包含 `handler`、`relUrl`。

無效成功陣列（缺鍵、`controller` 不是 Controller 類別、`routeInfo` 不是清單）或缺少／非 public 的 action → Router 視為 `ROUTE_EXP_ERROR`。

### 自訂子類別

繼承 `RouteHandler`，依上文實作 `match(string $path): ?array`（`null` 或參數陣列）。建構子為 `(MeowBase, hookPath, $link = null, methods='*')`。可覆寫 `handle()`；`match()` 仍為抽象方法。葉節點 Middleware 回傳成功陣列 — RouteHandler 不會實例化 Controller。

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

$meow->router->register(new HomeRouteHandler($meow, '/', $leaf));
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
$router->register(new ExactRouteHandler($meow, '/', $leaf, 'GET'));
$router->register(new PrefixRouteHandler($meow, '/api', $leaf));
// 前綴 /api 不會配對 /apiv2
// 無人配對 → route() → RouteException::ROUTE_EXP_NOT_FOUND → Controller
$controller = $router->route();
```

### 2. Pattern 參數 vs `ROUTE_EXP_SKIP` 鏈

只有 `match()` 成功且 methods 允許該請求的 hop 應回傳成功陣列；其餘回傳 `ROUTE_EXP_SKIP`（略過／交給下一個 hop）。

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;

$router->register(new PatternRouteHandler($meow, '/users/{id:\d+}', $leaf, 'GET'));
$router->register(new ExactRouteHandler($meow, '/', $leaf));
// GET /users/42 → Pattern 獲勝；routeInfo[0]['params']['id'] === '42'
// GET /other → 兩者皆 SKIP → 404 備援
// 僅註冊 GET 時對 HEAD /users/42 → SKIP（HEAD 不因 GET 而隱含）
```

### 3. 啟用快取並展示 cache hit 路徑

快取查詢在 `Router::route()` 裡面，而且在安全鏈之後。`cacheEnable` 為 false，或安全鏈回傳非 SKIP 時，不會讀快取。命中時跳過 hops，不會跳過 `route()`。註冊的路由改過之後，呼叫 `$meow->router->clearCache()`，避免沿用舊配方。

```php
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;

// 000-Router.php 把這兩個鍵放在內層 "Router" 下面。
// 頂層沒有這兩個鍵時，Router::__construct 會讀內層。頂層鍵仍然優先。
$router = new Router($meow, [
    'cacheEnable' => true,
    'cacheExpire' => 3600,
]);
$router->register(new ExactRouteHandler($meow, '/', $leaf));

// 第一次：route() 內部 cache miss，走 hops，再 saveControllerToCache
$recipe = $router->route(); // {controller, action, routeInfo}

// 之後相同方法與路徑（快取鍵值 = "POST /notes"）：
$cached = $router->loadControllerFromCache(); // hit → 同一種配方陣列，不是 Controller 物件
```

除錯或易變路由可關閉快取：

```php
$router = new Router($meow, ['cacheEnable' => false]);
// loadControllerFromCache() 一律回傳 null
```

### 4. 自訂 `RouteException`／備援行為

`RouteException` 把代碼對應到 `ExceptionController` 的方法名稱。第二個參數是 controller 類別名，第三個參數才是代碼到方法名稱的對照。`handle()` 回傳配方陣列，不建立 Controller。

```php
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Controller\ExceptionController;

$ex = new RouteException($meow, ExceptionController::class, [
    RouteException::ROUTE_EXP_ERROR => 'error',
]);
$notFound = $ex->handle(RouteException::ROUTE_EXP_NOT_FOUND);
// ['controller' => ExceptionController::class, 'method' => 'notFound', 'routeInfo' => []]

// B) 葉節點 Middleware 回傳終端特殊整數 → RouteException::handle
$deny = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        return RouteException::ROUTE_EXP_PROHITBITED;
    }
};
$router->register(
    new ExactRouteHandler($meow, '/api/secure', $deny, 'GET')
);

```

預設代碼：`ROUTE_EXP_SKIP` 0、`ROUTE_EXP_UNKNOWN` 1、`ROUTE_EXP_NOT_FOUND` 2、`ROUTE_EXP_REDIRECT` 3、`ROUTE_EXP_PROHITBITED` 4、`ROUTE_EXP_RATE_LIMIT` 5、`ROUTE_EXP_ERROR` 6、`ROUTE_EXP_UNAUTHORIZED` 7、`ROUTE_EXP_METHOD_NOT_ALLOWED` 8、`ROUTE_EXP_PAYLOAD_TOO_LARGE` 9、`ROUTE_EXP_UNSUPPORTED_MEDIA` 10、`ROUTE_EXP_PREFLIGHT` 11。`ExceptionController` 的 action 只準備回應，不呼叫 `send()`。`webRun()` 先套用 `SecurityHeaders`，再送出一次。

## 常用 members（精簡）

- `route()`: 先走安全鏈與快取，再巡覽 hops。回傳 `{controller, action, routeInfo}`，不建立 Controller。
- `register()`: 將 RouteHandler 或 Middleware 加入清單中。
- `handle()`: 在 hop 上 — 配對／過濾並回傳 `ROUTE_EXP_*` 或成功陣列（`controller`、`method`、`routeInfo`）。永不回傳 `Controller` 實例。
- `match()`: `RouteHandler` 上的抽象方法；`null` = 未命中，`array` = 路徑參數。Prefix 使用保留鍵 `rest`。

## Public API Reference

### `Paheon\MeowBase2\Router\Router`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：公開成員為 `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` 與 `$exceptionClass`。受保護的 `$lastError` 在適用時可經 PropertyCtrl `__get` 讀取。*

*可用常數: `CACHE_TAG = "MEOW_ROUTER"`*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, array $config = [])` | 初始化路由並設定快取選項。 |
| `register`| `register(RouteHandlerInterface\|MiddlewareInterface $handler): int` | 註冊 hop 並回傳其序號。 |
| `clearCache` | `clearCache(): ?bool` | 依 tag 刪除路由快取，使用 `$this->meow->cache`。 |
| `loadControllerFromCache` | `loadControllerFromCache(): ?array` | 命中時回傳 `{controller, method, routeInfo}`。鍵值是大寫方法、空白、規範化路徑，例如 `POST /notes`。沒有 query 與 host。 |
| `saveControllerToCache` | `saveControllerToCache(array $result): ?bool` | 把成功配方寫入快取。`route()` 在 hop 回傳成功陣列時呼叫。 |
| `cacheKey` | `cacheKey(): string` | `METHOD` 加規範化路徑。 |
| `buildSecurityChain` | `buildSecurityChain(?UserManager $users = null): void` | 換掉安全鏈：CORS、速率限制、正文。有傳 `$users` 才加認證。 |
| `route` | `route(): ?array` | `{controller, action, routeInfo}`。不建立 Controller。事件：`onRouteExceptionReady`, `onRouteCacheHit`, `onRouteComplete`, `onRouteResultReady`。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$routeHandlerSerial`, `$routeHandlerList`, `$routeException`, `$routeInfo`, `$controller`, `$action`, `$expCode`。`$cacheEnable` 與 `$cacheExpire` 可寫。)*

### `Paheon\MeowBase2\Router\RouteHandler` (Abstract)

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

*繼承自 `ErrorCtrl`：在建構子中預設將 `$useException` 設為 `true`。*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $hookPath, RouteHandlerInterface\|MiddlewareInterface\|array\|null $link = null, string\|array $methods = '*')` | 綁定路由：路徑、下一個 hop、允許的 methods。`$methods` 在最後。 |
| `__tostring` | `__tostring(): string` | 回傳 `[methods]:hookPath`。 |
| `match` | `abstract match(string $path): ?array` | 只配對路徑。`null` = 未命中；`array` = 路徑參數（`string => string`）。Exact `[]`；Prefix `['rest' => …]`（無開頭 `/`）；Pattern 具名捕捉。保留鍵 `rest` 用來算餘徑。 |
| `handle` | `handle(string $relUrl = ''): int\|array` | 正規化路徑（`""` = 請求 `getPath()`）、`match()`、檢查 method、寫入 `$this->routeInfo`、以餘徑走訪 `$link`。回傳 `ROUTE_EXP_*` 或 `{controller, method, routeInfo}`。路徑／方法未命中或命中但沒有下一個 hop → `ROUTE_EXP_SKIP`。永不回傳 `Controller` 實例。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$hookPath`, `$URL`, `$link`, `$methods`, `$routeInfo`)*

### `Paheon\MeowBase2\Router\Middleware` (Abstract)

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。* 沒有 HTTP `$methods`。建構子：`__construct(MeowBase $meow, RouteHandlerInterface|MiddlewareInterface|array|null $link = null)`。

`handle()` 是抽象方法。葉節點子類別回傳成功陣列（寫入 `$this->routeInfo` 後 `'routeInfo' => [$this->routeInfo]`）或終端整數。`walkLink()` 走訪 `$link`：SKIP 繼續，其他整數停止，成功陣列會在前面加上這個 hop 的 `routeInfo`。沒有下一個 hop 時回傳 `ROUTE_EXP_SKIP`。

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$routeInfo`。`$link` 可寫。)*

### 內建：`Paheon\MeowBase2\Router\Handler\*`

| 類別 | `match()` 行為 |
|---|---|
| `ExactRouteHandler` | `$path === $hookPath` → `[]`；否則 `null` |
| `PatternRouteHandler` | 編譯後的 `{name}`／`{name:regex}`；僅具名擷取（例如 `['id' => '42']`）；否則 `null` |
| `PrefixRouteHandler` | 前綴配對含邊界（`/api` ≠ `/apiv2`）；`['rest' => '']` 或 `['rest' => 'v1/users']`（無開頭 `/`）；否則 `null` |

### `Paheon\MeowBase2\Router\RouteException`

*使用 [PropertyCtrl](Trait.md) 與 [ErrorCtrl](Trait.md)。*

| Method / Property | Signature | Description |
|---|---|---|
| `__construct` | `__construct(MeowBase $meow, string $controllerClass = ExceptionController::class, array $exceptionList = [])` | 後備 controller 類別，以及代碼到方法名稱的對照。 |
| `handle` | `handle(int $exception, array $routeInfo = []): ?array` | 依代碼回傳 `{controller, method, routeInfo}`。方法在 `ExceptionController`，不在這個類別。 |

*(透過 `PropertyCtrl` 提供唯讀屬性: `$meow`, `$exceptionList`。`$currentExceptionCode` 可寫。)*

*(可用常數：`ROUTE_EXP_SKIP` 到 `ROUTE_EXP_PREFLIGHT`，代碼 0–11。`ROUTE_EXP_RATE_LIMIT` 維持 5。`ROUTE_EXP_ERROR` 維持 6。)*

## Config Reference

**檔案：** `config/Router/000-Router.php`

這個檔案把 `cacheEnable` 和 `cacheExpire` 放在內層 `Router` 鍵。頂層沒有這兩個鍵時，`Router::__construct` 會讀內層。檔案裡的 `cacheExpire` 是 3600。傳給 `new Router()` 的頂層鍵仍然優先。下面其他鍵和 `ratelimit` 同層，讀法是 `data['Router'][...]`。

| Key | Type | Default | Description |
|---|---|---|---|
| `Router.cacheEnable` | `bool` | 建構子預設 `true` | 寫在內層 `Router` 鍵。頂層沒有 `cacheEnable` 時，建構子會讀它。 |
| `Router.cacheExpire` | `int` | 建構子預設 `604800`；這個檔案用 `3600` | 與 `cacheEnable` 同一層。單位為秒。 |
| `trustedProxies` | `list<string>` | `[]` | 允許提供轉發客戶端位址的對端 IP，必須完全相符。空陣列維持 `REMOTE_ADDR`。 |
| `ratelimit` | `array` | 檔案儲存、上限 60、窗口 3 秒 | 未傳入上限、窗口或儲存時，`RateLimitMiddleware` 用這些預設值。 |
| `apiPrefix` | `string` | `/api` | 這個前綴下的路徑使用 JSON 錯誤正文。`/apiv2` 不算。 |
| `cors.origins` | `list<string>` | `[]` | 空陣列不寫 CORS 頭，`OPTIONS` 繼續路由。相符時回顯該來源，不用 `*`。 |
| `cors.methods` / `cors.headers` | `list<string>` | GET…OPTIONS / Authorization, Content-Type, X-Api-Key | 相符的預檢回應會帶上。 |
| `body.maxBytes` | `int` | `1048576` | `Content-Length` 超過此值回 HTTP 413，不再讀取其餘正文。 |
| `body.requireJson` | `bool` | `false` | 為 true 時，`POST`、`PUT`、`PATCH` 必須是 `application/json`，charset 可有可無。 |
| `securityHeaders` | `array` | nosniff、DENY、no-referrer、`hsts` false | `webRun()` 在唯一一次 `send()` 之前套用。`hsts` 為 true 時設定 `max-age=31536000`。 |
